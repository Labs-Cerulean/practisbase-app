<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanySupplier;
use App\Support\CompanyBooks;
use App\Support\CompanyComputerAllowance;
use App\Support\CompanyCorrectionGuard;
use App\Support\CompanyExpenseFiles;
use App\Support\CompanyExpenseMonths;
use App\Support\CompanyLedger;
use App\Support\CompanyStoredFile;
use App\Support\DirectorReimbursement;
use App\Support\FiscalYearGuard;
use App\Support\OfficeReimbursementClaim;
use App\Support\PdfPlainText;
use App\Support\SupplierInvoiceReader;
use App\Support\TenantStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        // The list shows the wear-and-tear schedule. It does not read the ledger.
        // Due slices are posted when the computer is saved and when the accounts
        // are opened, so this read does not wait on those journal lookups.
        $year = (int) $request->input('year', $profile->first_period_end->format('Y'));
        $status = (string) $request->input('status', 'active');
        if (! in_array($status, ['active', 'owed', 'unpaid', 'company', 'reversed'], true)) {
            $status = 'active';
        }
        $search = trim((string) $request->input('q', ''));
        if (strlen($search) > 120) {
            $search = substr($search, 0, 120);
        }

        $suppliers = CompanySupplier::where('user_id', $user->id)
            ->orderBy('name')
            ->get();

        $supplierFilter = null;
        if ($request->filled('supplier')) {
            $supplierFilter = $suppliers->firstWhere('id', (int) $request->input('supplier'));
        }

        $years = CompanyExpense::where('user_id', $user->id)
            ->orderByDesc('expense_date')
            ->pluck('expense_date')
            ->map(function ($value) {
                if ($value instanceof \DateTimeInterface) {
                    return (int) $value->format('Y');
                }

                return (int) substr((string) $value, 0, 4);
            })
            ->unique()
            ->values()
            ->all();
        if (! in_array($year, $years, true)) {
            $years[] = $year;
            rsort($years);
        }

        $from = sprintf('%04d-01-01', $year);
        $to = sprintf('%04d-12-31', $year);
        $query = CompanyExpense::where('user_id', $user->id)
            ->whereBetween('expense_date', [$from, $to]);

        if ($supplierFilter) {
            $query->where('company_supplier_id', $supplierFilter->id);
        }

        if ($search !== '') {
            $like = CompanyExpenseMonths::likeTerm($search);
            $query->where(function ($inner) use ($like, $user) {
                $inner->where('description', 'ilike', $like)
                    ->orWhere('supplier_invoice_number', 'ilike', $like)
                    ->orWhereHas('supplier', function ($supplierQuery) use ($like, $user) {
                        $supplierQuery->where('user_id', $user->id)
                            ->where('name', 'ilike', $like);
                    });
            });
        }

        if ($status === 'owed') {
            $query->where('funded_by', 'director')->whereNull('director_refunded_at')->whereNull('reversed_at');
        } elseif ($status === 'unpaid') {
            $query->where('funded_by', 'payable')->whereNull('company_expense_payment_id')->whereNull('reversed_at');
        } elseif ($status === 'company') {
            $query->where('funded_by', 'company')->whereNull('reversed_at');
        } elseif ($status === 'reversed') {
            $query->whereNotNull('reversed_at');
        }

        $expenses = $query
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->get();

        $suppliersById = $suppliers->keyBy('id');
        $paymentIds = $expenses->pluck('company_expense_payment_id')->filter()->unique()->values();
        $payments = $paymentIds->isEmpty()
            ? collect()
            : CompanyExpensePayment::where('user_id', $user->id)
                ->whereIn('id', $paymentIds->all())
                ->get()
                ->keyBy('id');
        foreach ($expenses as $expense) {
            $expense->setRelation(
                'supplier',
                $expense->company_supplier_id ? $suppliersById->get($expense->company_supplier_id) : null
            );
            $expense->setRelation(
                'payment',
                $expense->company_expense_payment_id ? $payments->get($expense->company_expense_payment_id) : null
            );
        }

        $rows = [];
        foreach ($expenses as $expense) {
            $rows[] = [
                'id' => (int) $expense->id,
                'date' => $expense->expense_date->format('Y-m-d'),
                'reversed' => $expense->isReversed(),
                'cash' => $expense->cashTotal(),
                'owed' => $expense->isOwedToDirector() ? $expense->cashTotal() : 0.0,
                'unpaid' => $expense->isAwaitingSupplierPayment() ? $expense->cashTotal() : 0.0,
            ];
        }

        $months = CompanyExpenseMonths::group($rows, now()->toDateString(), $status === 'reversed');
        $counted = $status === 'reversed'
            ? $expenses
            : $expenses->filter(fn (CompanyExpense $expense) => ! $expense->isReversed());

        $owed = $counted->filter(fn (CompanyExpense $expense) => $expense->isOwedToDirector())
            ->sum(fn (CompanyExpense $expense) => $expense->cashTotal());
        $owedSuppliers = $counted->filter(fn (CompanyExpense $expense) => $expense->isAwaitingSupplierPayment())
            ->sum(fn (CompanyExpense $expense) => $expense->cashTotal());
        $cashShown = $counted->sum(fn (CompanyExpense $expense) => $expense->cashTotal());
        $reverseChargeVat = (float) $counted
            ->filter(fn (CompanyExpense $expense) => $expense->is_reverse_charge && ! $expense->isReversed())
            ->sum(fn (CompanyExpense $expense) => $expense->reverseChargeVat());

        $unassigned = $expenses->filter(fn (CompanyExpense $expense) => ! $expense->company_supplier_id && ! $expense->isReversed());
        $supplierRows = $suppliers->map(fn (CompanySupplier $supplier) => [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'vat_number' => $supplier->vat_number,
        ])->all();

        $suggestions = [];
        foreach ($unassigned as $expense) {
            $suggestions[$expense->id] = SupplierInvoiceReader::suggestSupplierId(
                (string) $expense->description,
                $supplierRows
            );
        }

        return response()->view('company.expenses-index', [
            'expensesById' => $expenses->keyBy('id'),
            'months' => $months,
            'categories' => CompanyExpense::CATEGORIES,
            'year' => $year,
            'years' => $years,
            'status' => $status,
            'search' => $search,
            'cashShown' => $cashShown,
            'invoiceCount' => $counted->count(),
            'owedToDirector' => $owed,
            'owedToSuppliers' => $owedSuppliers,
            'reverseChargeVat' => $reverseChargeVat,
            'profile' => $profile,
            'suppliers' => $suppliers,
            'supplierFilter' => $supplierFilter,
            'unassignedCount' => $unassigned->count(),
            'suggestions' => $suggestions,
            'suggestedCount' => count(array_filter($suggestions)),
            'filtersOn' => $search !== '' || $supplierFilter !== null || $status !== 'active',
            'linkedReceipts' => CompanyExpenseFiles::forExpenses((int) $user->id, $expenses),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $suppliers = CompanySupplier::where('user_id', $user->id)->orderBy('name')->get();
        $draft = $this->draftFromRequest($request);

        return view('company.expenses-create', [
            'categories' => CompanyExpense::CATEGORIES,
            'profile' => $profile,
            'canReverseCharge' => $profile->isArticle10(),
            'suppliers' => $suppliers,
            'draft' => $draft,
            'read' => $draft['read'] ?? [],
        ]);
    }

    public function intake(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);

        $request->validate([
            'invoice' => 'required|file|mimes:pdf|max:8192',
        ]);

        $binary = (string) $request->file('invoice')->get();
        $text = PdfPlainText::fromBinary($binary);

        $suppliers = CompanySupplier::where('user_id', $user->id)->orderBy('name')->get();
        $rows = $suppliers->map(fn (CompanySupplier $supplier) => [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'vat_number' => $supplier->vat_number,
        ])->all();

        $ignore = array_values(array_filter([
            (string) $profile->legal_name,
            'Cerulean Labs Limited',
            'Cerulean Labs',
            'PractisBase',
        ]));

        $read = SupplierInvoiceReader::read($text, $rows, $ignore);

        $this->forgetDraftFile();

        $token = Str::random(40);
        $dir = TenantStorage::companyReceiptsPath($user->id).'/drafts';
        $path = $request->file('invoice')->storeAs($dir, $token.'.pdf', TenantStorage::diskName());
        if (! is_string($path) || $path === '') {
            return back()->withErrors([
                'invoice' => 'The invoice could not be stored. Try the upload again.',
            ])->withInput();
        }

        session([
            'company_expense_invoice_draft' => [
                'token' => $token,
                'path' => $path,
                'original_name' => $request->file('invoice')->getClientOriginalName(),
                'read' => $read,
            ],
        ]);

        $message = $read['supplier_name']
            ? 'Invoice read. Check the supplier and the amounts, then save.'
            : 'Invoice attached. Check the details below, then save.';

        return redirect('/company/expenses/create?draft='.$token)->with('success', $message);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);

        $validated = $request->validate([
            'expense_date' => 'required|date|before_or_equal:today',
            'category' => 'required|in:'.implode(',', array_keys(CompanyExpense::CATEGORIES)),
            'description' => 'required|string|max:1000',
            'supplier_invoice_number' => 'nullable|string|max:120',
            'amount' => 'required|numeric|min:0.01',
            'vat_amount' => 'nullable|numeric|min:0',
            'is_reverse_charge' => 'sometimes|boolean',
            'funded_by' => 'required|in:company,director,payable',
            'supplier_mode' => 'required|in:existing,new',
            'company_supplier_id' => 'nullable|integer',
            'supplier_name' => 'nullable|string|max:255',
            'supplier_vat' => 'nullable|string|max:64',
            'supplier_email' => 'nullable|email|max:255',
            'supplier_country' => 'nullable|string|max:80',
            'supplier_address' => 'nullable|string|max:1000',
            'draft_token' => 'nullable|string|max:80',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:8192',
        ]);

        if ($validated['supplier_mode'] === 'existing' && empty($validated['company_supplier_id'])) {
            return back()->withErrors([
                'company_supplier_id' => 'Choose the supplier this invoice belongs to.',
            ])->withInput();
        }
        if ($validated['supplier_mode'] === 'new' && trim((string) ($validated['supplier_name'] ?? '')) === '') {
            return back()->withErrors([
                'supplier_name' => 'Enter the supplier name, or link an existing supplier.',
            ])->withInput();
        }

        $isReverseCharge = $request->boolean('is_reverse_charge');

        if ($isReverseCharge && ! $profile->isArticle10()) {
            return back()->withErrors([
                'is_reverse_charge' => 'Reverse charge only applies while the company is on Article 10 VAT.',
            ])->withInput();
        }

        if ($validated['category'] === 'meals' && $isReverseCharge) {
            return back()->withErrors([
                'is_reverse_charge' => 'VAT on a meal is blocked. It stays in the cost and is not a reverse charge.',
            ])->withInput();
        }

        $expenseDate = $validated['expense_date'];
        if (strtotime($expenseDate) > $profile->first_period_end->getTimestamp()) {
            return back()->withErrors([
                'expense_date' => 'Expense date is after the first financial period end.',
            ])->withInput();
        }

        if ($yearError = FiscalYearGuard::ensureOpen($user->id, FiscalYearGuard::yearFromDate($expenseDate))) {
            return back()->withErrors(['expense_date' => $yearError])->withInput();
        }

        try {
            CompanyLedger::assertDateOpen($user->id, $expenseDate);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $isPre = strtotime($expenseDate) < $profile->first_period_start->getTimestamp();

        $amount = round((float) $validated['amount'], 2);
        if ($isReverseCharge) {
            $vatAmount = CompanyExpense::reverseChargeVatOn($amount);
        } else {
            $vatAmount = round((float) ($validated['vat_amount'] ?? 0), 2);
        }

        if ($validated['supplier_mode'] === 'existing') {
            $supplier = CompanySupplier::where('user_id', $user->id)
                ->where('id', (int) $validated['company_supplier_id'])
                ->firstOrFail();
        } else {
            $supplier = CompanySupplier::resolveForUser($user->id, (string) $validated['supplier_name'], [
                'vat_number' => $validated['supplier_vat'] ?? null,
                'email' => $validated['supplier_email'] ?? null,
                'country' => $validated['supplier_country'] ?? null,
                'address' => $validated['supplier_address'] ?? null,
                'default_category' => $validated['category'],
            ]);
        }

        $invoiceNumber = trim((string) ($validated['supplier_invoice_number'] ?? ''));
        if ($invoiceNumber !== '') {
            $duplicate = CompanyExpense::where('user_id', $user->id)
                ->where('company_supplier_id', $supplier->id)
                ->whereNull('reversed_at')
                ->whereRaw('lower(supplier_invoice_number) = ?', [mb_strtolower($invoiceNumber)])
                ->exists();
            if ($duplicate) {
                return back()->withErrors([
                    'supplier_invoice_number' => 'This supplier invoice number is already logged.',
                ])->withInput();
            }
        }

        $receiptPath = null;
        $draft = $this->draftFromToken((string) ($validated['draft_token'] ?? ''));
        if ($request->hasFile('receipt')) {
            $stored = $request->file('receipt')->store(
                TenantStorage::companyReceiptsPath($user->id),
                TenantStorage::diskName()
            );
            if (is_string($stored) && $stored !== '') {
                $receiptPath = $stored;
                $this->forgetDraftFile();
            }
        }
        if ($receiptPath === null && $draft && filled($draft['path'] ?? null)) {
            $receiptPath = $this->promoteDraft($user->id, $draft);
        }

        $expense = CompanyExpense::create([
            'user_id' => $user->id,
            'company_supplier_id' => $supplier->id,
            'expense_date' => $expenseDate,
            'category' => $validated['category'],
            'description' => $validated['description'],
            'supplier_invoice_number' => $invoiceNumber !== '' ? $invoiceNumber : null,
            'amount' => $amount,
            'vat_amount' => $vatAmount,
            'is_reverse_charge' => $isReverseCharge,
            'funded_by' => $validated['funded_by'],
            'receipt_path' => $receiptPath,
            'is_pre_incorporation' => $isPre,
        ]);

        session()->forget('company_expense_invoice_draft');

        CompanyLedger::ensureChart($user);
        CompanyLedger::postExpense($expense);

        if ($validated['category'] === 'computer') {
            $slices = CompanyComputerAllowance::slices(
                $amount,
                $expenseDate,
                $profile->first_period_end->format('Y-m-d')
            );
            $first = (float) ($slices[0]['amount'] ?? 0);
            $msg = 'Computer logged for '.$supplier->name.'. €'.number_format($amount, 2)
                .' is on the balance sheet. €'.number_format($first, 2)
                .' is written off this year, then again on 1 January for the next three years.';
            if ($isReverseCharge) {
                $msg .= ' Supplier charged no VAT. Self-assessed 18% (€'.number_format($vatAmount, 2).') is on the VAT return and is not part of the cost being written off.';
            } elseif ($vatAmount <= 0) {
                $msg .= ' Supplier VAT is €0, so any VAT inside that amount is part of the cost being written off.';
            } else {
                $msg .= ' The VAT stays out of the amount that is written off.';
            }
        } elseif ($validated['category'] === 'meals') {
            $msg = 'Meal logged for '.$supplier->name.'. The VAT stays in the cost and is not reclaimed. The amount paid is unchanged.';
        } elseif ($validated['funded_by'] === 'payable') {
            $msg = 'Invoice logged for '.$supplier->name.'. Trade payables went up. The bank stays as it is until you record the payment.';
        } elseif ($isReverseCharge) {
            $msg = 'Expense logged for '.$supplier->name.' with reverse charge (output + input VAT €'.number_format($vatAmount, 2).').';
        } else {
            $msg = 'Expense logged for '.$supplier->name.' and posted to the ledger.';
        }

        return redirect('/company/expenses')->with('success', $msg);
    }

    public function officeReimbursement()
    {
        $user = Auth::user();
        CompanyBooks::ensureProfile($user);
        $dateMax = date('Y-m-d');
        $periodEnd = CompanyBooks::FIRST_PERIOD_END;
        if ($dateMax > $periodEnd) {
            $dateMax = $periodEnd;
        }

        return view('company.expenses-office-reimbursement', [
            'lines' => OfficeReimbursementClaim::lines(),
            'summaries' => OfficeReimbursementClaim::summaries(),
            'reference' => OfficeReimbursementClaim::REFERENCE,
            'total' => OfficeReimbursementClaim::REIMBURSABLE_TOTAL,
            'gross' => OfficeReimbursementClaim::GROSS_TOTAL,
            'dateMax' => $dateMax,
        ]);
    }

    public function storeOfficeReimbursement(Request $request)
    {
        $user = Auth::user();
        CompanyBooks::ensureProfile($user);

        $validated = $request->validate([
            'paid_on' => 'required|date|before_or_equal:today',
            'receipt' => 'nullable|file|mimes:pdf|max:8192',
        ]);

        $paidOn = date('Y-m-d', strtotime($validated['paid_on']));
        if ($request->hasFile('receipt')) {
            $binary = file_get_contents($request->file('receipt')->getRealPath());
            $text = PdfPlainText::fromBinary(is_string($binary) ? $binary : '');
            if (! OfficeReimbursementClaim::matchesSheet($text)) {
                return back()->withErrors([
                    'receipt' => 'This PDF is not the August–November 2026 office reimbursement sheet.',
                ])->withInput();
            }
        }

        $path = null;
        if ($request->hasFile('receipt')) {
            $stored = $request->file('receipt')->store(
                TenantStorage::companyReceiptsPath($user->id),
                TenantStorage::diskName()
            );
            if (! is_string($stored) || $stored === '' || CompanyStoredFile::owned($stored, TenantStorage::companyReceiptsPath($user->id)) === null) {
                if (is_string($stored) && $stored !== '') {
                    TenantStorage::disk()->delete($stored);
                }

                return back()->withErrors([
                    'receipt' => 'The PDF could not be stored.',
                ])->withInput();
            }
            $path = $stored;
        }

        try {
            $payment = OfficeReimbursementClaim::post((int) $user->id, $paidOn, $path);
        } catch (ValidationException $e) {
            if (is_string($path) && $path !== '') {
                TenantStorage::disk()->delete($path);
            }

            return back()->withErrors($e->errors())->withInput();
        }

        return redirect('/company/expenses')->with(
            'success',
            'Office reimbursement of €'.number_format((float) $payment->amount, 2).' is on the books. The director refund uses “'.$payment->reference.'”.'
        );
    }

    public function directorReimbursement()
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $dateMax = date('Y-m-d');
        $periodEnd = $profile->first_period_end
            ? $profile->first_period_end->format('Y-m-d')
            : CompanyBooks::FIRST_PERIOD_END;
        if ($dateMax > $periodEnd) {
            $dateMax = $periodEnd;
        }

        return view('company.expenses-director-reimbursement', [
            'dateMax' => $dateMax,
        ]);
    }

    public function storeDirectorReimbursement(Request $request)
    {
        $user = Auth::user();
        CompanyBooks::ensureProfile($user);

        $validated = $request->validate([
            'description' => 'required|string|max:1000',
            'paid_on' => 'required|date|before_or_equal:today',
            'amount' => 'required|numeric|min:0.01',
            'receipt' => 'required|file|mimes:pdf|max:8192',
        ], [
            'receipt.required' => 'Attach the PDF.',
        ]);

        $paidOn = date('Y-m-d', strtotime($validated['paid_on']));
        $description = trim($validated['description']);
        $amount = round((float) $validated['amount'], 2);

        try {
            DirectorReimbursement::assertWritable((int) $user->id, $paidOn);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $stored = $request->file('receipt')->store(
            TenantStorage::companyReceiptsPath($user->id),
            TenantStorage::diskName()
        );
        if (! is_string($stored) || $stored === '' || CompanyStoredFile::owned($stored, TenantStorage::companyReceiptsPath($user->id)) === null) {
            if (is_string($stored) && $stored !== '') {
                TenantStorage::disk()->delete($stored);
            }

            return back()->withErrors([
                'receipt' => 'The PDF could not be stored.',
            ])->withInput();
        }

        try {
            $payment = DirectorReimbursement::post(
                (int) $user->id,
                $paidOn,
                $description,
                $amount,
                $stored
            );
        } catch (ValidationException $e) {
            $this->deleteUnusedReceipt($stored);

            return back()->withErrors($e->errors())->withInput();
        }

        return redirect('/company/expenses')->with(
            'success',
            'Director reimbursement of €'.number_format((float) $payment->amount, 2).' is on the books. The PDF is on the expense.'
        );
    }

    public function correct(Request $request, int $expense)
    {
        $user = Auth::user();
        CompanyBooks::ensureProfile($user);

        $validated = $request->validate([
            'expense_date' => 'required|date|before_or_equal:today',
            'description' => 'required|string|max:1000',
            'category' => 'nullable|in:'.implode(',', array_keys(CompanyExpense::CATEGORIES)),
        ]);

        $model = CompanyExpense::where('user_id', $user->id)
            ->where('id', $expense)
            ->firstOrFail();

        try {
            CompanyLedger::correctExpense(
                $model,
                $validated['description'],
                date('Y-m-d', strtotime($validated['expense_date'])),
                $validated['category'] ?? null
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return back()->with('success', 'Expense corrected.');
    }

    public function assignSuggested(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $year = (int) $request->input('year', $profile->first_period_end->format('Y'));

        $suppliers = CompanySupplier::where('user_id', $user->id)->get();
        $rows = $suppliers->map(fn (CompanySupplier $supplier) => [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'vat_number' => $supplier->vat_number,
        ])->all();

        $expenses = CompanyExpense::where('user_id', $user->id)
            ->whereYear('expense_date', $year)
            ->whereNull('company_supplier_id')
            ->whereNull('reversed_at')
            ->get();

        $plan = [];
        foreach ($expenses as $expense) {
            $supplierId = SupplierInvoiceReader::suggestSupplierId((string) $expense->description, $rows);
            if (! $supplierId || ! $suppliers->firstWhere('id', $supplierId)) {
                continue;
            }
            try {
                CompanyLedger::assertDateOpen($user->id, $expense->expense_date->format('Y-m-d'));
            } catch (ValidationException $e) {
                return back()->withErrors($e->errors());
            }
            $plan[] = [$expense, $supplierId];
        }

        foreach ($plan as [$expense, $supplierId]) {
            $expense->update(['company_supplier_id' => $supplierId]);
        }
        $linked = count($plan);

        $message = $linked > 0
            ? $linked.' '.($linked === 1 ? 'expense was' : 'expenses were').' linked to the suggested supplier.'
            : 'No expenses matched a saved supplier name.';

        return back()->with('success', $message);
    }

    public function reverse(Request $request, int $expense)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $model = CompanyExpense::where('user_id', $user->id)->where('id', $expense)->firstOrFail();

        if ($model->isReversed()) {
            return back()->withErrors(['expense' => 'This expense is already reversed.']);
        }

        $validated = $request->validate([
            'reversed_at' => 'required|date|before_or_equal:today',
            'reversal_note' => 'nullable|string|max:500',
        ]);

        $reversalDate = $validated['reversed_at'];
        if ($reversalDate < $model->expense_date->format('Y-m-d')) {
            return back()->withErrors([
                'reversed_at' => 'The reversal date cannot be earlier than the expense date.',
            ])->withInput();
        }
        if (strtotime($reversalDate) > $profile->first_period_end->getTimestamp()) {
            return back()->withErrors([
                'reversed_at' => 'Reversal date is after the first financial period end.',
            ])->withInput();
        }

        $note = trim((string) ($validated['reversal_note'] ?? ''));

        try {
            $released = CompanyLedger::reverseExpense($model, $reversalDate, $note !== '' ? $note : null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $message = 'Reversed €'.number_format($model->cashTotal(), 2).' for '.$model->description.'. It no longer counts in totals. Log the correct invoice when you are ready.';
        if ($model->director_refunded_at) {
            $message .= ' The director refund was reversed as well.';
        }
        if ($model->funded_by === 'payable' && $model->company_expense_payment_id) {
            $message .= ' The supplier payment was reversed as well.';
        }
        if ($released > 0) {
            $message .= ' The bank match was released.';
        }

        return back()->with('success', $message);
    }

    public function remove(int $expense)
    {
        $user = Auth::user();
        $model = CompanyExpense::where('user_id', $user->id)->where('id', $expense)->firstOrFail();
        $description = (string) $model->description;

        try {
            CompanyLedger::purgeReversedExpense($model);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Removed '.$description.' and its reversal. Both lines are off the bank ledger.');
    }

    public function assignSupplier(Request $request, int $expense)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'company_supplier_id' => 'required|integer',
        ]);

        $model = CompanyExpense::where('user_id', $user->id)->where('id', $expense)->firstOrFail();
        if ($model->isReversed()) {
            return back()->withErrors(['expense' => 'A reversed expense stays as history. Log a new one for the corrected invoice.']);
        }
        $supplier = CompanySupplier::where('user_id', $user->id)
            ->where('id', (int) $validated['company_supplier_id'])
            ->firstOrFail();

        try {
            CompanyLedger::assertDateOpen($user->id, $model->expense_date->format('Y-m-d'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $model->update([
            'company_supplier_id' => $supplier->id,
        ]);

        return back()->with('success', 'Assigned to '.$supplier->name.'.');
    }

    public function pay(Request $request)
    {
        $user = Auth::user();
        CompanyBooks::ensureProfile($user);
        $kind = $request->input('kind') === 'supplier' ? 'supplier' : 'director';

        $openQuery = CompanyExpense::where('user_id', $user->id)
            ->with('supplier')
            ->whereNull('reversed_at')
            ->orderBy('expense_date')
            ->orderBy('id');

        if ($kind === 'supplier') {
            $openQuery->where('funded_by', 'payable')->whereNull('company_expense_payment_id');
        } else {
            $openQuery->where('funded_by', 'director')->whereNull('director_refunded_at');
        }

        $open = $openQuery->get();

        $suppliers = $open
            ->map(fn (CompanyExpense $expense) => $expense->supplier)
            ->filter()
            ->unique('id')
            ->sortBy('name')
            ->values();

        $supplierFilter = null;
        if ($request->filled('supplier')) {
            $supplierId = (int) $request->input('supplier');
            $supplierFilter = $suppliers->firstWhere('id', $supplierId)
                ?: CompanySupplier::where('user_id', $user->id)->where('id', $supplierId)->first();
        }

        $expenses = $supplierFilter
            ? $open->where('company_supplier_id', $supplierFilter->id)->values()
            : $open;

        return view('company.expenses-pay', [
            'expenses' => $expenses,
            'suppliers' => $suppliers,
            'supplierFilter' => $supplierFilter,
            'openTotal' => CompanyExpensePayment::cashTotal($expenses),
            'kind' => $kind,
        ]);
    }

    public function storePayment(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);

        $validated = $request->validate([
            'expense_ids' => 'required|array|min:1|max:200',
            'expense_ids.*' => 'integer',
            'paid_on' => 'required|date|before_or_equal:today',
            'reference' => 'nullable|string|max:120',
            'proof' => 'required|file|mimes:jpg,jpeg,png,pdf|max:8192',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['expense_ids'])));
        $paidOn = $validated['paid_on'];
        $reference = trim((string) ($validated['reference'] ?? ''));
        $reference = $reference !== '' ? $reference : null;

        $expenses = CompanyExpense::where('user_id', $user->id)
            ->whereIn('id', $ids)
            ->get();

        if ($expenses->count() !== count($ids)) {
            return back()->withErrors([
                'expense_ids' => 'One of those expenses is not on your books.',
            ])->withInput();
        }

        try {
            CompanyExpensePayment::kindFor($expenses);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['expense_ids' => $e->getMessage()])->withInput();
        }

        foreach ($expenses as $expense) {
            if ($paidOn < $expense->expense_date->format('Y-m-d')) {
                return back()->withErrors([
                    'paid_on' => 'The payment date cannot be earlier than '.$expense->expense_date->format('d M Y').' ('.$expense->description.').',
                ])->withInput();
            }
        }

        if (strtotime($paidOn) > $profile->first_period_end->getTimestamp()) {
            return back()->withErrors([
                'paid_on' => 'Payment date is after the first financial period end.',
            ])->withInput();
        }

        try {
            CompanyLedger::assertDateOpen($user->id, $paidOn);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $proofPath = $request->file('proof')->store(
            TenantStorage::companyPaymentsPath($user->id),
            TenantStorage::diskName()
        );

        try {
            $result = DB::transaction(function () use ($user, $ids, $paidOn, $reference, $proofPath) {
                $locked = CompanyExpense::where('user_id', $user->id)
                    ->whereIn('id', $ids)
                    ->lockForUpdate()
                    ->get();

                if ($locked->count() !== count($ids)) {
                    throw ValidationException::withMessages([
                        'expense_ids' => 'One of those expenses is not on your books.',
                    ]);
                }

                try {
                    $lockedKind = CompanyExpensePayment::kindFor($locked);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages([
                        'expense_ids' => $e->getMessage(),
                    ]);
                }

                $total = CompanyExpensePayment::cashTotal($locked);
                if ($total <= 0) {
                    throw ValidationException::withMessages([
                        'expense_ids' => 'The selected total must be more than zero.',
                    ]);
                }

                $payment = CompanyExpensePayment::create([
                    'user_id' => $user->id,
                    'paid_on' => $paidOn,
                    'reference' => $reference,
                    'amount' => $total,
                    'proof_path' => $proofPath,
                    'kind' => $lockedKind,
                ]);

                $update = [
                    'company_expense_payment_id' => $payment->id,
                    'updated_at' => now(),
                ];
                if ($lockedKind === CompanyExpensePayment::KIND_DIRECTOR) {
                    $update['director_refunded_at'] = $paidOn;
                    $update['refund_reference'] = $reference;
                }

                CompanyExpense::where('user_id', $user->id)
                    ->whereIn('id', $ids)
                    ->update($update);

                if ($lockedKind === CompanyExpensePayment::KIND_SUPPLIER) {
                    CompanyLedger::postSupplierPaymentBatch(
                        $user->id,
                        $paidOn,
                        $total,
                        $reference,
                        $payment->id,
                        $locked->count()
                    );
                } else {
                    CompanyLedger::postDirectorRefundBatch(
                        $user->id,
                        $paidOn,
                        $total,
                        $reference,
                        $payment->id,
                        $locked->count()
                    );
                }

                return [$total, $locked->count(), $lockedKind];
            });
        } catch (ValidationException $e) {
            TenantStorage::disk()->delete($proofPath);

            return back()->withErrors($e->errors())->withInput();
        } catch (\Throwable $e) {
            TenantStorage::disk()->delete($proofPath);
            throw $e;
        }

        $where = $result[2] === CompanyExpensePayment::KIND_SUPPLIER
            ? 'Trade payables and the bank are updated.'
            : 'The director loan and the bank are updated.';

        return redirect('/company/expenses?status='.($result[2] === CompanyExpensePayment::KIND_SUPPLIER ? 'unpaid' : 'owed'))->with(
            'success',
            'Recorded a payment of €'.number_format($result[0], 2).' covering '.$result[1].' '.($result[1] === 1 ? 'invoice' : 'invoices').'. '.$where
        );
    }

    public function paymentProof(Request $request, int $payment)
    {
        $userId = (int) Auth::id();
        $model = CompanyExpensePayment::where('user_id', $userId)
            ->where('id', $payment)
            ->firstOrFail();

        return $this->ownedFile(
            $model->proof_path,
            TenantStorage::companyPaymentsPath($userId),
            $request->boolean('download'),
            'payment-proof'
        );
    }

    public function markRefunded(Request $request, int $expense)
    {
        $user = Auth::user();
        $model = CompanyExpense::where('user_id', $user->id)->where('id', $expense)->firstOrFail();

        if ($model->isReversed()) {
            return back()->withErrors(['expense' => 'This expense is reversed, so it cannot be marked refunded.']);
        }
        if ($model->funded_by !== 'director') {
            return back()->withErrors(['expense' => 'Only director-funded costs can be marked refunded.']);
        }
        if ($model->director_refunded_at) {
            return back()->withErrors(['expense' => 'This director cost was already marked refunded.']);
        }

        $validated = $request->validate([
            'director_refunded_at' => 'required|date|before_or_equal:today',
            'refund_reference' => 'nullable|string|max:120',
        ]);

        $model->update([
            'director_refunded_at' => $validated['director_refunded_at'],
            'refund_reference' => $validated['refund_reference'] ?? null,
        ]);

        CompanyLedger::ensureChart($user);
        CompanyLedger::postDirectorRefund($model->fresh());

        return back()->with('success', 'Director refund recorded and posted.');
    }

    public function attachReceipt(Request $request, int $expense)
    {
        $user = Auth::user();
        $model = CompanyExpense::where('user_id', $user->id)->where('id', $expense)->firstOrFail();

        $request->validate([
            'receipt' => 'required|file|mimes:pdf|max:8192',
        ]);

        $date = $model->expense_date->format('Y-m-d');
        if ($date > now()->toDateString()) {
            throw ValidationException::withMessages([
                'receipt' => 'The expense date is in the future, so the file cannot be attached.',
            ]);
        }

        CompanyCorrectionGuard::assertDatesMutable((int) $user->id, [$date]);

        $stored = $request->file('receipt')->store(
            TenantStorage::companyReceiptsPath($user->id),
            TenantStorage::diskName()
        );
        if (! is_string($stored) || $stored === '' || CompanyStoredFile::owned($stored, TenantStorage::companyReceiptsPath($user->id)) === null) {
            return back()->withErrors([
                'receipt' => 'The PDF could not be stored.',
            ]);
        }

        $previous = $model->receipt_path;
        $model->update(['receipt_path' => $stored]);
        $this->deleteReplacedReceipt((int) $user->id, (int) $model->id, is_string($previous) ? $previous : null);

        return back()->with('success', 'PDF attached to '.$model->description.'.');
    }

    public function receipt(Request $request, int $expense)
    {
        $userId = (int) Auth::id();
        $model = CompanyExpense::where('user_id', $userId)->where('id', $expense)->firstOrFail();

        $key = CompanyExpenseFiles::forExpense($model);
        $stored = CompanyExpenseFiles::direct($model) === $key && $key !== null
            ? $model->receipt_path
            : $key;

        return $this->ownedFile(
            is_string($stored) ? $stored : $key,
            CompanyExpenseFiles::prefixFor($userId, $key) ?? '',
            $request->boolean('download'),
            'receipt'
        );
    }

    private function deleteUnusedReceipt(?string $path): void
    {
        if (is_string($path) && $path !== '') {
            TenantStorage::disk()->delete($path);
        }
    }

    private function ownedFile(?string $path, string $prefix, bool $download, string $name)
    {
        $safe = CompanyStoredFile::owned($path, $prefix);
        if ($safe === null) {
            abort(404);
        }

        $disk = TenantStorage::disk();
        $key = $safe;
        if (! $disk->exists($key)) {
            $raw = CompanyStoredFile::rawKey($path);
            if ($raw !== null && str_ends_with($raw, '/'.$safe) && $disk->exists($raw)) {
                $key = $raw;
            } else {
                abort(404);
            }
        }

        $extension = CompanyStoredFile::extension($safe);
        $mime = CompanyStoredFile::mime($safe);
        if ($extension === null || $mime === null) {
            abort(404);
        }

        return $disk->response($key, $name.'.'.$extension, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store',
        ], $download ? 'attachment' : 'inline');
    }

    private function deleteReplacedReceipt(int $userId, int $expenseId, ?string $previous): void
    {
        $prefix = TenantStorage::companyReceiptsPath($userId);
        $safe = CompanyStoredFile::owned($previous, $prefix);
        if ($safe === null) {
            return;
        }

        $stillUsed = CompanyExpense::where('user_id', $userId)
            ->where('id', '!=', $expenseId)
            ->where(function ($query) use ($safe, $previous) {
                $query->where('receipt_path', $safe);
                if (is_string($previous) && $previous !== $safe) {
                    $query->orWhere('receipt_path', $previous);
                }
            })
            ->exists();
        if ($stillUsed) {
            return;
        }

        $disk = TenantStorage::disk();
        if ($disk->exists($safe)) {
            $disk->delete($safe);
        }
    }

    private function draftFromRequest(Request $request): ?array
    {
        return $this->draftFromToken((string) $request->query('draft', ''));
    }

    private function draftFromToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $draft = session('company_expense_invoice_draft');
        if (! is_array($draft) || ! isset($draft['token']) || ! is_string($draft['token'])) {
            return null;
        }
        if (! hash_equals($draft['token'], $token)) {
            return null;
        }

        $user = Auth::user();
        $prefix = TenantStorage::companyReceiptsPath($user->id).'/drafts/';
        if (! isset($draft['path']) || ! is_string($draft['path']) || ! str_starts_with($draft['path'], $prefix)) {
            return null;
        }

        return $draft;
    }

    private function promoteDraft(int $userId, array $draft): ?string
    {
        $path = (string) ($draft['path'] ?? '');
        if ($path === '' || ! TenantStorage::disk()->exists($path)) {
            return null;
        }

        $final = TenantStorage::companyReceiptsPath($userId).'/'.Str::random(40).'.pdf';
        try {
            TenantStorage::disk()->move($path, $final);
        } catch (\Throwable) {
            return $path;
        }
        if (! TenantStorage::disk()->exists($final)) {
            return TenantStorage::disk()->exists($path) ? $path : null;
        }

        return $final;
    }

    private function forgetDraftFile(): void
    {
        $draft = session('company_expense_invoice_draft');
        if (! is_array($draft)) {
            return;
        }
        $path = $draft['path'] ?? null;
        $user = Auth::user();
        $prefix = TenantStorage::companyReceiptsPath($user->id).'/drafts/';
        if (is_string($path) && str_starts_with($path, $prefix) && TenantStorage::disk()->exists($path)) {
            TenantStorage::disk()->delete($path);
        }
        session()->forget('company_expense_invoice_draft');
    }
}
