<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\CompanyClient;
use App\Models\CompanyExpense;
use App\Models\CompanyGlAccount;
use App\Models\CompanyInvoice;
use App\Models\CompanyPayment;
use App\Support\CompanyBooks;
use App\Support\CompanyChartOfAccounts;
use App\Support\CompanyComplianceCalendar;
use App\Support\CompanyCorporateTax;
use App\Support\CompanyDeskReport;
use App\Support\CompanyLedger;
use App\Support\CompanyLiquidFunds;
use App\Support\CompanyVatReturn;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DeskController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $userId = $user->id;
        $year = (int) $profile->first_period_end->format('Y');
        $yearStart = sprintf('%04d-01-01', $year);
        $yearEnd = sprintf('%04d-12-31', $year);
        $month = (int) date('n');
        $monthStart = sprintf('%04d-%02d-01', $year, $month);
        $monthEnd = date('Y-m-t', strtotime($monthStart));

        $invoiceRows = CompanyInvoice::query()
            ->where('user_id', $userId)
            ->whereBetween('issue_date', [$yearStart, $yearEnd])
            ->selectRaw('type, COALESCE(SUM(total), 0) as total_sum, COALESCE(SUM(vat_total), 0) as vat_sum')
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        $invoiced = (float) ($invoiceRows->get('invoice')->total_sum ?? 0);
        $credits = (float) ($invoiceRows->get('credit_note')->total_sum ?? 0);
        $netBilled = $invoiced - $credits;
        $outputVat = max(0, (float) ($invoiceRows->get('invoice')->vat_sum ?? 0) - (float) ($invoiceRows->get('credit_note')->vat_sum ?? 0));

        $expenseAgg = CompanyExpense::query()
            ->where('user_id', $userId)
            ->whereNull('reversed_at')
            ->whereBetween('expense_date', [$yearStart, $yearEnd])
            ->selectRaw("COALESCE(SUM(CASE WHEN category = 'computer' THEN 0 WHEN category = 'meals' THEN amount + vat_amount ELSE amount END), 0) as amount_sum, COALESCE(SUM(CASE WHEN category = 'meals' THEN 0 ELSE vat_amount END), 0) as vat_sum, COALESCE(SUM(CASE WHEN category = 'meals' THEN 0 WHEN is_reverse_charge THEN vat_amount ELSE 0 END), 0) as rc_vat_sum")
            ->first();

        $reverseChargeVat = round((float) ($expenseAgg->rc_vat_sum ?? 0), 2);
        $outputVat = round($outputVat + $reverseChargeVat, 2);
        $inputVat = (float) ($expenseAgg->vat_sum ?? 0);
        $expensesExVat = (float) ($expenseAgg->amount_sum ?? 0);

        $collected = (float) CompanyPayment::where('user_id', $userId)
            ->where('is_transfer', false)
            ->whereBetween('payment_date', [$yearStart, $yearEnd])
            ->sum('amount');

        $openRfps = CompanyInvoice::where('user_id', $userId)
            ->where('type', 'rfp')
            ->where('status', '!=', 'converted')
            ->whereNull('parent_document_id')
            ->count();

        $owedToDirector = (float) CompanyExpense::where('user_id', $userId)
            ->where('funded_by', 'director')
            ->whereNull('reversed_at')
            ->whereNull('director_refunded_at')
            ->get(['amount', 'vat_amount', 'is_reverse_charge'])
            ->sum(fn (CompanyExpense $e) => $e->cashTotal());

        $monthRows = CompanyInvoice::query()
            ->where('user_id', $userId)
            ->whereBetween('issue_date', [$monthStart, $monthEnd])
            ->whereIn('type', ['invoice', 'credit_note'])
            ->selectRaw('type, COALESCE(SUM(total), 0) as total_sum')
            ->groupBy('type')
            ->get()
            ->keyBy('type');
        $monthBilled = (float) ($monthRows->get('invoice')->total_sum ?? 0)
            - (float) ($monthRows->get('credit_note')->total_sum ?? 0);

        $asOf = now()->toDateString();
        $periodStart = $profile->first_period_start->format('Y-m-d');
        $statements = CompanyLedger::financialStatements($userId, $periodStart, $asOf, $asOf, $user);
        $pl = $statements['profit_and_loss'];
        $bs = $statements['balance_sheet'];

        $bankAccount = $statements['accounts']->firstWhere('account_code', CompanyChartOfAccounts::BANK);
        if (! $bankAccount) {
            throw (new ModelNotFoundException)->setModel(CompanyGlAccount::class);
        }
        $bankBalance = CompanyLedger::naturalBalance(
            $bankAccount,
            (float) (($bs['balances']['1000'] ?? 0))
        );

        $natural = [];
        foreach (CompanyChartOfAccounts::definitions() as $account) {
            $raw = (float) ($bs['balances'][$account['account_code']] ?? 0);
            $natural[$account['account_code']] = in_array($account['type'], ['liability', 'equity', 'revenue'], true)
                ? round(-$raw, 2)
                : round($raw, 2);
        }
        $liquidFunds = CompanyLiquidFunds::fromNaturalBalances(
            $natural,
            $profile->shareCapitalReceived() ? (float) $profile->share_capital_eur : 0.0
        );

        $today = now()->timezone('Europe/Malta')->toDateString();
        $clientNames = CompanyClient::query()->where('user_id', $userId)->pluck('name', 'id');
        $deskDocuments = CompanyInvoice::query()
            ->where('user_id', $userId)
            ->get(['id', 'company_client_id', 'type', 'status', 'issue_date', 'total', 'amount_paid', 'linked_document_id', 'parent_document_id'])
            ->map(function (CompanyInvoice $doc) use ($clientNames) {
                $clientId = $doc->company_client_id ? (int) $doc->company_client_id : null;

                return [
                    'id' => (int) $doc->id,
                    'client_id' => $clientId,
                    'client_name' => $clientId ? (string) ($clientNames[$clientId] ?? '') : '',
                    'type' => (string) $doc->type,
                    'status' => (string) $doc->status,
                    'issue_date' => optional($doc->issue_date)->toDateString(),
                    'total' => (float) $doc->total,
                    'amount_paid' => (float) $doc->amount_paid,
                    'linked_document_id' => $doc->linked_document_id ? (int) $doc->linked_document_id : null,
                    'parent_document_id' => $doc->parent_document_id ? (int) $doc->parent_document_id : null,
                ];
            })
            ->values()
            ->all();
        $deskPayments = CompanyPayment::query()
            ->where('user_id', $userId)
            ->get(['company_invoice_id', 'amount', 'payment_date', 'is_transfer'])
            ->map(function (CompanyPayment $payment) {
                return [
                    'invoice_id' => $payment->company_invoice_id ? (int) $payment->company_invoice_id : null,
                    'amount' => (float) $payment->amount,
                    'payment_date' => optional($payment->payment_date)->toDateString(),
                    'is_transfer' => (bool) $payment->is_transfer,
                ];
            })
            ->values()
            ->all();
        $deskExpenses = CompanyExpense::query()
            ->where('user_id', $userId)
            ->get(['expense_date', 'amount', 'category', 'reversed_at'])
            ->map(function (CompanyExpense $expense) {
                return [
                    'expense_date' => optional($expense->expense_date)->toDateString(),
                    'amount' => (float) $expense->amount,
                    'category' => (string) $expense->category,
                    'reversed' => $expense->reversed_at !== null,
                ];
            })
            ->values()
            ->all();

        return view('company.desk', [
            'profile' => $profile,
            'periodLabel' => CompanyBooks::periodLabel($profile),
            'netBilled' => $netBilled,
            'collected' => $collected,
            'expensesExVat' => $expensesExVat,
            'outputVat' => $outputVat,
            'inputVat' => $inputVat,
            'reverseChargeVat' => $reverseChargeVat,
            'vatBalance' => $outputVat - $inputVat,
            'owedToDirector' => $owedToDirector,
            'openRfps' => $openRfps,
            'monthBilled' => $monthBilled,
            'year' => $year,
            'netProfit' => $pl['net_profit'],
            'booksBalanced' => $bs['balanced'],
            'bankBalance' => $bankBalance,
            'liquidFunds' => $liquidFunds,
            'complianceUpcoming' => CompanyComplianceCalendar::deskDeadlines($profile, 8),
            'assignedVat' => CompanyComplianceCalendar::assignedFiling($profile),
            'deskReport' => CompanyDeskReport::build($deskDocuments, $deskPayments, $deskExpenses, $today),
        ]);
    }

    public function compliance(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $year = (int) $request->input('year', date('Y'));
        if ($year < 2020 || $year > 2100) {
            $year = (int) date('Y');
        }

        $companyTax = CompanyCorporateTax::sync($user->id);
        $taxForYear = ((int) ($companyTax['period_year'] ?? 0) === $year)
            ? $companyTax
            : CompanyCorporateTax::forFinancialYear($user->id, $year);

        return view('company.compliance', [
            'profile' => $profile,
            'year' => $year,
            'events' => CompanyComplianceCalendar::events($profile, $year),
            'upcoming' => CompanyComplianceCalendar::upcoming($profile, 12),
            'vatReturn' => CompanyVatReturn::nextFor($profile, $user->id),
            'companyTax' => $companyTax,
            'taxForYear' => $taxForYear,
        ]);
    }

    public function vatReturnPdf()
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $vatReturn = CompanyVatReturn::nextFor($profile, $user->id);
        if (! $vatReturn) {
            return redirect('/company/compliance')->withErrors([
                'vat' => 'There is no Article 10 VAT return to prepare.',
            ]);
        }

        $pdf = Pdf::loadView('company.pdf.vat-return', [
            'profile' => $profile,
            'vatReturn' => $vatReturn,
        ]);

        return $pdf->download('vat-return-'.$vatReturn['key'].'.pdf');
    }
}
