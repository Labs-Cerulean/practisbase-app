<?php

namespace App\Support;

use App\Models\CompanyBankStatementLine;
use App\Models\CompanyBooksLock;
use App\Models\CompanyDividend;
use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanyGlAccount;
use App\Models\CompanyInvoice;
use App\Models\CompanyJournalEntry;
use App\Models\CompanyJournalLine;
use App\Models\CompanyPayment;
use App\Models\CompanyPersonalReceipt;
use App\Models\CompanyProfile;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Cerulean Labs Ltd double-entry ledger.
 * Operator-only. Never used by sole-trader fiscal paths.
 */
class CompanyLedger
{
    /**
     * Journals that belong to one expense and may be deleted with it.
     * A supplier-payment batch is keyed by the payment, so it is not in this list.
     *
     * @var list<string>
     */
    public const EXPENSE_PURGE_SOURCE_TYPES = [
        'company_expense',
        'company_expense_reversal',
        'company_expense_refund',
        'company_expense_refund_reversal',
        'company_expense_depreciation',
        'company_expense_depreciation_reversal',
    ];

    /** @var array<int, true> */
    private static array $chartReadyForUser = [];

    /** @var array<int, true> */
    private static array $computerDepreciationSynced = [];

    /**
     * Set only while one desk or Accounts page is being built.
     * Holds that request's chart and its ledger balances so the page
     * does not query them again. Null everywhere else, including after the page.
     *
     * @var array{balances: array<string, array<string, float>>, accounts: array<int, Collection<int, CompanyGlAccount>>}|null
     */
    private static ?array $reportMemo = null;

    /**
     * Seed missing GL accounts in bulk (1–2 queries). Memoized per request —
     * never loop firstOrCreate (that is ~30 round-trips and times out on remote PG).
     */
    public static function ensureChart(User $user): void
    {
        if (isset(self::$chartReadyForUser[$user->id])) {
            if (self::$reportMemo !== null) {
                self::chartAccounts((int) $user->id);
            }

            return;
        }

        DirectorReimbursement::allocateOutstanding((int) $user->id, (string) $user->name);

        $definitions = CompanyChartOfAccounts::definitions();
        $codes = array_column($definitions, 'account_code');
        if (self::$reportMemo !== null) {
            $have = array_flip(self::chartAccounts((int) $user->id)->pluck('account_code')->all());
        } else {
            $existing = CompanyGlAccount::where('user_id', $user->id)
                ->whereIn('account_code', $codes)
                ->pluck('account_code')
                ->all();
            $have = array_flip($existing);
        }

        $now = now();
        $insert = [];
        foreach ($definitions as $row) {
            if (isset($have[$row['account_code']])) {
                continue;
            }
            $insert[] = [
                'user_id' => $user->id,
                'account_code' => $row['account_code'],
                'name' => $row['name'],
                'type' => $row['type'],
                'balance_sheet_category' => $row['balance_sheet_category'],
                'pl_group' => $row['pl_group'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($insert !== []) {
            CompanyGlAccount::insert($insert);
            self::forgetMemoizedChart((int) $user->id);
            if (self::$reportMemo !== null) {
                self::chartAccounts((int) $user->id);
            }
        }

        self::$chartReadyForUser[$user->id] = true;
    }

    /** Skip User::findOrFail when the chart was already seeded this request. */
    public static function ensureChartForUserId(int $userId): void
    {
        if (isset(self::$chartReadyForUser[$userId])) {
            if (self::$reportMemo !== null) {
                self::chartAccounts($userId);
            }

            return;
        }

        self::ensureChart(User::findOrFail($userId));
    }

    /**
     * Profit and loss, balance sheet, trial balance, and the corporate-tax
     * receipt for one company page. The chart is selected once. Settled books
     * read ledger balances once. A journal posted while the page is built is
     * read again, so the figures include that journal.
     *
     * @return array{
     *     profit_and_loss: array<string, mixed>,
     *     balance_sheet: array<string, mixed>,
     *     trial_balance: array<string, mixed>,
     *     company_tax: array<string, mixed>,
     *     accounts: Collection<int, CompanyGlAccount>
     * }
     */
    public static function financialStatements(int $userId, string $from, string $to, string $asOf, ?User $user = null): array
    {
        self::beginReportMemo();
        try {
            if ($user !== null && (int) $user->id === $userId) {
                self::ensureChart($user);
            } else {
                self::ensureChartForUserId($userId);
            }

            self::syncComputerDepreciation($userId);
            $companyTax = CompanyCorporateTax::sync($userId);
            $profitAndLoss = self::profitSnapshot($userId, $from, $to);
            $balanceSheet = self::balanceSheet($userId, $asOf, $from, $profitAndLoss);
            $trialBalance = self::trialBalance($userId, $asOf, $balanceSheet['balances'] ?? null);

            return [
                'profit_and_loss' => $profitAndLoss,
                'balance_sheet' => $balanceSheet,
                'trial_balance' => $trialBalance,
                'company_tax' => $companyTax,
                'accounts' => self::chartAccounts($userId),
            ];
        } finally {
            self::endReportMemo();
        }
    }

    public static function assertDateOpen(int $userId, string $date): void
    {
        $lock = CompanyBooksLock::where('user_id', $userId)->first();
        if ($lock && $date <= $lock->locked_through->format('Y-m-d')) {
            throw ValidationException::withMessages([
                'books' => 'Company books are locked through '.$lock->locked_through->format('d M Y').'. Unlock or post a reversing entry.',
            ]);
        }
    }

    public static function account(int $userId, string $code): CompanyGlAccount
    {
        if (self::$reportMemo !== null && isset(self::$reportMemo['accounts'][$userId])) {
            $cached = self::$reportMemo['accounts'][$userId]->first(
                fn (CompanyGlAccount $row) => $row->account_code === $code && $row->is_active
            );
            if ($cached) {
                return $cached;
            }
        }

        $account = CompanyGlAccount::where('user_id', $userId)
            ->where('account_code', $code)
            ->where('is_active', true)
            ->first();

        if (! $account) {
            throw new RuntimeException('Missing GL account '.$code.'. Seed the Cerulean chart of accounts.');
        }

        return $account;
    }

    /**
     * @param  list<array{account_code: string, side: string, amount: float|int|string, company_client_id?: ?int, memo?: ?string}>  $lines
     */
    public static function post(
        int $userId,
        string $entryDate,
        string $description,
        array $lines,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $sourceKey = null
    ): CompanyJournalEntry {
        self::assertDateOpen($userId, $entryDate);

        if ($sourceKey) {
            $existing = CompanyJournalEntry::where('user_id', $userId)
                ->where('source_key', $sourceKey)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $debits = 0.0;
        $credits = 0.0;
        $normalized = [];
        foreach ($lines as $line) {
            $amount = round((float) $line['amount'], 2);
            if ($amount <= 0) {
                continue;
            }
            $side = $line['side'];
            if (! in_array($side, ['debit', 'credit'], true)) {
                throw new RuntimeException('Journal line side must be debit or credit.');
            }
            if ($side === 'debit') {
                $debits += $amount;
            } else {
                $credits += $amount;
            }
            $normalized[] = [
                'account_code' => $line['account_code'],
                'side' => $side,
                'amount' => $amount,
                'company_client_id' => $line['company_client_id'] ?? null,
                'memo' => $line['memo'] ?? null,
            ];
        }

        if ($normalized === []) {
            throw new RuntimeException('Journal entry has no lines.');
        }

        if (round($debits, 2) !== round($credits, 2)) {
            throw new RuntimeException(sprintf(
                'Unbalanced journal (%s): debits %.2f != credits %.2f',
                $description,
                $debits,
                $credits
            ));
        }

        return DB::transaction(function () use ($userId, $entryDate, $description, $normalized, $sourceType, $sourceId, $sourceKey) {
            self::forgetMemoizedBalances();
            $entry = CompanyJournalEntry::create([
                'user_id' => $userId,
                'entry_date' => $entryDate,
                'description' => $description,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_key' => $sourceKey,
                'status' => 'posted',
            ]);

            foreach ($normalized as $line) {
                $account = self::account($userId, $line['account_code']);
                CompanyJournalLine::create([
                    'user_id' => $userId,
                    'journal_entry_id' => $entry->id,
                    'gl_account_id' => $account->id,
                    'company_client_id' => $line['company_client_id'],
                    'side' => $line['side'],
                    'amount' => $line['amount'],
                    'memo' => $line['memo'],
                ]);
            }

            self::attachCachedAccounts($entry);

            return $entry;
        });
    }

    public static function postInvoiceIssued(CompanyInvoice $invoice): ?CompanyJournalEntry
    {
        if ($invoice->type !== 'invoice') {
            return null;
        }

        self::ensureChart(User::findOrFail($invoice->user_id));

        $subtotal = round((float) $invoice->subtotal, 2);
        $vat = round((float) $invoice->vat_total, 2);
        $total = round((float) $invoice->total, 2);
        $lines = [
            [
                'account_code' => CompanyChartOfAccounts::AR,
                'side' => 'debit',
                'amount' => $total,
                'company_client_id' => $invoice->company_client_id,
                'memo' => $invoice->document_number,
            ],
            [
                'account_code' => CompanyChartOfAccounts::REVENUE_SAAS,
                'side' => 'credit',
                'amount' => $subtotal,
                'company_client_id' => $invoice->company_client_id,
                'memo' => $invoice->document_number,
            ],
        ];
        if ($vat > 0) {
            $lines[] = [
                'account_code' => CompanyChartOfAccounts::OUTPUT_VAT,
                'side' => 'credit',
                'amount' => $vat,
                'company_client_id' => $invoice->company_client_id,
                'memo' => $invoice->document_number,
            ];
        }

        return self::post(
            $invoice->user_id,
            optional($invoice->supply_date)->format('Y-m-d') ?: $invoice->issue_date->format('Y-m-d'),
            'Invoice '.$invoice->document_number,
            $lines,
            'company_invoice',
            $invoice->id,
            'company_invoice:'.$invoice->id.':issued'
        );
    }

    public static function postCreditNote(CompanyInvoice $credit): ?CompanyJournalEntry
    {
        if ($credit->type !== 'credit_note') {
            return null;
        }

        self::ensureChart(User::findOrFail($credit->user_id));

        $subtotal = round((float) $credit->subtotal, 2);
        $vat = round((float) $credit->vat_total, 2);
        $total = round((float) $credit->total, 2);
        $lines = [
            [
                'account_code' => CompanyChartOfAccounts::SALES_RETURNS,
                'side' => 'debit',
                'amount' => $subtotal,
                'company_client_id' => $credit->company_client_id,
                'memo' => $credit->document_number,
            ],
            [
                'account_code' => CompanyChartOfAccounts::AR,
                'side' => 'credit',
                'amount' => $total,
                'company_client_id' => $credit->company_client_id,
                'memo' => $credit->document_number,
            ],
        ];
        if ($vat > 0) {
            $lines[] = [
                'account_code' => CompanyChartOfAccounts::OUTPUT_VAT,
                'side' => 'debit',
                'amount' => $vat,
                'company_client_id' => $credit->company_client_id,
                'memo' => $credit->document_number,
            ];
        }

        return self::post(
            $credit->user_id,
            $credit->issue_date->format('Y-m-d'),
            'Credit note '.$credit->document_number,
            $lines,
            'company_credit_note',
            $credit->id,
            'company_invoice:'.$credit->id.':credit'
        );
    }

    public static function postPayment(CompanyPayment $payment, CompanyInvoice $document): ?CompanyJournalEntry
    {
        if ($payment->is_transfer) {
            return null;
        }

        self::ensureChart(User::findOrFail($payment->user_id));

        $amount = round((float) $payment->amount, 2);
        $cashCode = CompanyChartOfAccounts::cashAccountCode((string) $payment->payment_method);
        $contra = $document->type === 'rfp'
            ? CompanyChartOfAccounts::CUSTOMER_ADVANCES
            : CompanyChartOfAccounts::AR;

        return self::post(
            $payment->user_id,
            $payment->payment_date->format('Y-m-d'),
            'Receipt '.$document->document_number,
            [
                [
                    'account_code' => $cashCode,
                    'side' => 'debit',
                    'amount' => $amount,
                    'company_client_id' => $document->company_client_id,
                    'memo' => $payment->payment_method,
                ],
                [
                    'account_code' => $contra,
                    'side' => 'credit',
                    'amount' => $amount,
                    'company_client_id' => $document->company_client_id,
                    'memo' => $document->document_number,
                ],
            ],
            'company_payment',
            $payment->id,
            'company_payment:'.$payment->id.':received'
        );
    }

    /**
     * Reclassify customer advances onto AR when an RFP converts (no second bank debit).
     */
    public static function postAdvanceToReceivable(
        CompanyInvoice $invoice,
        float $amount,
        string $entryDate,
        string $sourceKey
    ): ?CompanyJournalEntry {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        self::ensureChart(User::findOrFail($invoice->user_id));

        return self::post(
            $invoice->user_id,
            $entryDate,
            'Apply advances to '.$invoice->document_number,
            [
                [
                    'account_code' => CompanyChartOfAccounts::CUSTOMER_ADVANCES,
                    'side' => 'debit',
                    'amount' => $amount,
                    'company_client_id' => $invoice->company_client_id,
                ],
                [
                    'account_code' => CompanyChartOfAccounts::AR,
                    'side' => 'credit',
                    'amount' => $amount,
                    'company_client_id' => $invoice->company_client_id,
                ],
            ],
            'company_invoice_convert',
            $invoice->id,
            $sourceKey
        );
    }

    /**
     * @return list<array{account_code: string, side: string, amount: float, memo: ?string}>
     */
    public static function expenseJournalLines(
        float $net,
        float $vat,
        bool $reverseCharge,
        string $fundedBy,
        string $category,
        string $description
    ): array {
        $net = round($net, 2);
        $vat = round(max(0, $vat), 2);
        $cash = $reverseCharge ? $net : round($net + $vat, 2);
        $blocked = CompanyExpense::blocksInputVat($category);
        $expenseCode = $category === 'computer'
            ? CompanyChartOfAccounts::COMPUTER_EQUIPMENT
            : CompanyChartOfAccounts::expenseAccountCode($category);
        $creditCode = match ($fundedBy) {
            'director' => CompanyChartOfAccounts::DIRECTOR_LOAN,
            'payable' => CompanyChartOfAccounts::TRADE_PAYABLES,
            default => CompanyChartOfAccounts::BANK,
        };
        $expenseDebit = ($blocked && ! $reverseCharge) ? round($net + $vat, 2) : $net;

        $lines = [
            [
                'account_code' => $expenseCode,
                'side' => 'debit',
                'amount' => $expenseDebit,
                'memo' => $description,
            ],
        ];

        // A meal does not debit 1200. Tenth Schedule item 3 leaves that VAT in the cost.
        if (! $blocked && $reverseCharge && $vat > 0) {
            $rcMemo = 'Reverse charge: '.$description;
            $lines[] = [
                'account_code' => CompanyChartOfAccounts::INPUT_VAT,
                'side' => 'debit',
                'amount' => $vat,
                'memo' => $rcMemo,
            ];
            $lines[] = [
                'account_code' => CompanyChartOfAccounts::OUTPUT_VAT,
                'side' => 'credit',
                'amount' => $vat,
                'memo' => $rcMemo,
            ];
        } elseif (! $blocked && $vat > 0) {
            $lines[] = [
                'account_code' => CompanyChartOfAccounts::INPUT_VAT,
                'side' => 'debit',
                'amount' => $vat,
                'memo' => $description,
            ];
        }

        $lines[] = [
            'account_code' => $creditCode,
            'side' => 'credit',
            'amount' => $cash,
            'memo' => $fundedBy,
        ];

        return $lines;
    }

    /**
     * @return list<array{account_code: string, side: string, amount: float, memo: ?string}>
     */
    public static function computerDepreciationLines(float $amount, string $description): array
    {
        $amount = round($amount, 2);

        return [
            [
                'account_code' => CompanyChartOfAccounts::DEPRECIATION,
                'side' => 'debit',
                'amount' => $amount,
                'memo' => $description,
            ],
            [
                'account_code' => CompanyChartOfAccounts::COMPUTER_EQUIPMENT,
                'side' => 'credit',
                'amount' => $amount,
                'memo' => $description,
            ],
        ];
    }

    /**
     * @return list<array{account_code: string, side: string, amount: float, memo: ?string}>
     */
    public static function directorRefundJournalLines(float $gross, ?string $reference): array
    {
        $gross = round($gross, 2);

        return [
            [
                'account_code' => CompanyChartOfAccounts::DIRECTOR_LOAN,
                'side' => 'debit',
                'amount' => $gross,
                'memo' => $reference,
            ],
            [
                'account_code' => CompanyChartOfAccounts::BANK,
                'side' => 'credit',
                'amount' => $gross,
                'memo' => $reference,
            ],
        ];
    }

    /**
     * @param  list<array{account_code: string, side: string, amount: float|int|string, memo?: ?string}>  $lines
     * @return list<array{account_code: string, side: string, amount: float|int|string, memo?: ?string}>
     */
    public static function swapSides(array $lines): array
    {
        $swapped = [];
        foreach ($lines as $line) {
            $line['side'] = $line['side'] === 'debit' ? 'credit' : 'debit';
            $swapped[] = $line;
        }

        return $swapped;
    }

    public static function postExpense(CompanyExpense $expense): CompanyJournalEntry
    {
        self::ensureChart(User::findOrFail($expense->user_id));

        $isReverseCharge = (bool) $expense->is_reverse_charge;
        $narrative = $isReverseCharge
            ? 'Expense (reverse charge): '.$expense->description
            : 'Expense: '.$expense->description;

        $entry = self::post(
            $expense->user_id,
            $expense->expense_date->format('Y-m-d'),
            $narrative,
            self::expenseJournalLines(
                (float) $expense->amount,
                (float) $expense->vat_amount,
                $isReverseCharge,
                (string) $expense->funded_by,
                (string) $expense->category,
                (string) $expense->description
            ),
            'company_expense',
            $expense->id,
            'company_expense:'.$expense->id.':posted'
        );

        if ($expense->category === 'computer') {
            self::postDueComputerDepreciation($expense, now()->toDateString());
        }

        return $entry;
    }

    /**
     * Post any computer wear-and-tear slices whose date has arrived.
     * Safe to call often: each slice has one source key.
     * Already-posted slices are one lookup for the whole user. The chart and
     * the books lock are touched only when a slice still has to be written.
     */
    public static function syncComputerDepreciation(int $userId): void
    {
        if (isset(self::$computerDepreciationSynced[$userId])) {
            return;
        }

        self::$computerDepreciationSynced[$userId] = true;

        $expenses = CompanyExpense::where('user_id', $userId)
            ->where('category', 'computer')
            ->whereNull('reversed_at')
            ->get(['id', 'user_id', 'expense_date', 'category', 'description', 'amount', 'reversed_at']);

        if ($expenses->isEmpty()) {
            return;
        }

        $profile = CompanyProfile::where('user_id', $userId)->first();
        $firstPeriodEnd = $profile && $profile->first_period_end
            ? $profile->first_period_end->format('Y-m-d')
            : CompanyBooks::FIRST_PERIOD_END;
        $asOf = now()->toDateString();
        $pending = [];

        foreach ($expenses as $expense) {
            foreach (self::dueComputerSlices($expense, $asOf, $firstPeriodEnd) as $slice) {
                $pending[self::depreciationSourceKey((int) $expense->id, (int) $slice['index'])] = $expense;
            }
        }

        if ($pending === []) {
            return;
        }

        $existing = CompanyJournalEntry::where('user_id', $userId)
            ->whereIn('source_key', array_keys($pending))
            ->pluck('source_key');

        foreach ($existing as $key) {
            unset($pending[$key]);
        }

        if ($pending === []) {
            return;
        }

        self::ensureChartForUserId($userId);

        $seen = [];
        foreach ($pending as $expense) {
            $seen[(int) $expense->id] = $expense;
        }

        foreach ($seen as $expense) {
            self::postDueComputerDepreciation($expense, $asOf, $firstPeriodEnd);
        }
    }

    public static function postDueComputerDepreciation(CompanyExpense $expense, string $asOf, ?string $firstPeriodEnd = null): void
    {
        if ($expense->category !== 'computer' || $expense->reversed_at) {
            return;
        }

        if ($firstPeriodEnd === null || $firstPeriodEnd === '') {
            $profile = CompanyProfile::where('user_id', $expense->user_id)->first();
            $firstPeriodEnd = $profile && $profile->first_period_end
                ? $profile->first_period_end->format('Y-m-d')
                : CompanyBooks::FIRST_PERIOD_END;
        }

        foreach (self::dueComputerSlices($expense, $asOf, $firstPeriodEnd) as $slice) {
            try {
                self::post(
                    (int) $expense->user_id,
                    $slice['date'],
                    'Computer wear and tear: '.$expense->description,
                    self::computerDepreciationLines($slice['amount'], (string) $expense->description),
                    'company_expense_depreciation',
                    (int) $expense->id,
                    self::depreciationSourceKey((int) $expense->id, (int) $slice['index'])
                );
            } catch (ValidationException) {
                // This year's books are locked. The slice waits until they are opened.
            }
        }
    }

    /**
     * @return list<array{index: int, date: string, amount: float}>
     */
    private static function dueComputerSlices(CompanyExpense $expense, string $asOf, string $firstPeriodEnd): array
    {
        $inService = $expense->expense_date instanceof \DateTimeInterface
            ? $expense->expense_date->format('Y-m-d')
            : (string) $expense->expense_date;

        return CompanyComputerAllowance::dueSlices(
            CompanyComputerAllowance::slices((float) $expense->amount, $inService, $firstPeriodEnd),
            $asOf
        );
    }

    private static function depreciationSourceKey(int $expenseId, int $index): string
    {
        return 'company_expense:'.$expenseId.':depreciation:'.$index;
    }

    public static function postDirectorRefund(CompanyExpense $expense): CompanyJournalEntry
    {
        self::ensureChart(User::findOrFail($expense->user_id));

        $date = optional($expense->director_refunded_at)->format('Y-m-d') ?: now()->toDateString();

        return self::post(
            $expense->user_id,
            $date,
            'Director refund: '.$expense->description,
            self::directorRefundJournalLines($expense->cashTotal(), $expense->refund_reference),
            'company_expense_refund',
            $expense->id,
            'company_expense:'.$expense->id.':director_refund'
        );
    }

    /**
     * One bank payment that refunds several director-funded expenses.
     */
    public static function postDirectorRefundBatch(
        int $userId,
        string $date,
        float $amount,
        ?string $reference,
        int $paymentId,
        int $expenseCount
    ): CompanyJournalEntry {
        self::ensureChart(User::findOrFail($userId));

        $narrative = 'Director refund: '.$expenseCount.' '.($expenseCount === 1 ? 'expense' : 'expenses');

        return self::post(
            $userId,
            $date,
            $narrative,
            self::directorRefundJournalLines($amount, $reference),
            'company_expense_payment',
            $paymentId,
            'company_expense_payment:'.$paymentId.':posted'
        );
    }

    /**
     * @return list<array{account_code: string, side: string, amount: float, memo: ?string}>
     */
    public static function supplierPaymentJournalLines(float $gross, ?string $reference): array
    {
        $gross = round($gross, 2);

        return [
            [
                'account_code' => CompanyChartOfAccounts::TRADE_PAYABLES,
                'side' => 'debit',
                'amount' => $gross,
                'memo' => $reference,
            ],
            [
                'account_code' => CompanyChartOfAccounts::BANK,
                'side' => 'credit',
                'amount' => $gross,
                'memo' => $reference,
            ],
        ];
    }

    /**
     * One bank payment that settles supplier invoices previously credited to trade payables.
     */
    public static function postSupplierPaymentBatch(
        int $userId,
        string $date,
        float $amount,
        ?string $reference,
        int $paymentId,
        int $expenseCount
    ): CompanyJournalEntry {
        self::ensureChart(User::findOrFail($userId));

        $narrative = 'Supplier payment: '.$expenseCount.' '.($expenseCount === 1 ? 'expense' : 'expenses');

        return self::post(
            $userId,
            $date,
            $narrative,
            self::supplierPaymentJournalLines($amount, $reference),
            'company_expense_payment',
            $paymentId,
            'company_expense_payment:'.$paymentId.':posted'
        );
    }

    public static function reverseComputerDepreciation(CompanyExpense $expense, string $reversalDate): void
    {
        if ($expense->category !== 'computer') {
            return;
        }

        $entries = CompanyJournalEntry::where('user_id', $expense->user_id)
            ->where('source_type', 'company_expense_depreciation')
            ->where('source_id', $expense->id)
            ->with('lines.account')
            ->get();

        foreach ($entries as $entry) {
            $lines = [];
            foreach ($entry->lines as $line) {
                $code = $line->account?->account_code;
                if (! is_string($code) || $code === '') {
                    continue;
                }
                $lines[] = [
                    'account_code' => $code,
                    'side' => $line->side,
                    'amount' => (float) $line->amount,
                    'memo' => $line->memo,
                ];
            }
            if ($lines === []) {
                continue;
            }

            self::post(
                $expense->user_id,
                $reversalDate,
                'Reversal of computer wear and tear: '.$expense->description,
                self::swapSides($lines),
                'company_expense_depreciation_reversal',
                $expense->id,
                'company_expense:'.$expense->id.':depreciation_reversal:'.$entry->id
            );
        }
    }

    /**
     * Post the opposite of the expense (and of a director refund, when one was posted).
     * Returns how many bank-statement matches were released.
     */
    public static function reverseExpense(CompanyExpense $expense, string $reversalDate, ?string $note = null): int
    {
        if ($expense->reversed_at) {
            throw ValidationException::withMessages([
                'expense' => 'This expense is already reversed.',
            ]);
        }

        self::assertDateOpen($expense->user_id, $reversalDate);
        self::ensureChart(User::findOrFail($expense->user_id));

        return DB::transaction(function () use ($expense, $reversalDate, $note) {
            $released = self::releaseExpenseBankMatches($expense);

            $isReverseCharge = (bool) $expense->is_reverse_charge;
            self::post(
                $expense->user_id,
                $reversalDate,
                'Reversal of expense: '.$expense->description,
                self::swapSides(self::expenseJournalLines(
                    (float) $expense->amount,
                    (float) $expense->vat_amount,
                    $isReverseCharge,
                    (string) $expense->funded_by,
                    (string) $expense->category,
                    (string) $expense->description
                )),
                'company_expense_reversal',
                $expense->id,
                'company_expense:'.$expense->id.':reversal'
            );

            if ($expense->director_refunded_at) {
                self::post(
                    $expense->user_id,
                    $reversalDate,
                    'Reversal of director refund: '.$expense->description,
                    self::swapSides(self::directorRefundJournalLines($expense->cashTotal(), $expense->refund_reference)),
                    'company_expense_refund_reversal',
                    $expense->id,
                    'company_expense:'.$expense->id.':director_refund_reversal'
                );
            }

            self::reverseComputerDepreciation($expense, $reversalDate);

            if ($expense->funded_by === 'payable' && $expense->company_expense_payment_id) {
                $payment = $expense->relationLoaded('payment')
                    ? $expense->payment
                    : CompanyExpensePayment::where('user_id', $expense->user_id)
                        ->where('id', $expense->company_expense_payment_id)
                        ->first();

                self::post(
                    $expense->user_id,
                    $reversalDate,
                    'Reversal of supplier payment: '.$expense->description,
                    self::swapSides(self::supplierPaymentJournalLines(
                        $expense->cashTotal(),
                        $payment?->reference
                    )),
                    'company_expense_supplier_payment_reversal',
                    $expense->id,
                    'company_expense:'.$expense->id.':supplier_payment_reversal'
                );
            }

            $expense->update([
                'reversed_at' => $reversalDate,
                'reversal_note' => $note,
            ]);

            return $released;
        });
    }

    /**
     * Why a reversed expense cannot be removed, or null when removal is allowed.
     * Removal is only for a mistake whose journals already cancel each other.
     *
     * @param  list<string>  $sourceTypes
     */
    public static function reversedExpensePurgeBlock(?string $reversedAt, ?int $paymentId, array $sourceTypes, bool $matched): ?string
    {
        if ($reversedAt === null || $reversedAt === '') {
            return 'Reverse the expense first. Removing it is only for an entry that was a mistake and already cancels itself out.';
        }

        if ($paymentId) {
            return 'This expense is tied to a supplier payment, so the reversal stays on the books.';
        }

        if ($matched) {
            return 'A line from this expense is matched to the bank statement. Unmatch it before removing the entry.';
        }

        $counts = array_count_values($sourceTypes);
        if (($counts['company_expense'] ?? 0) !== 1 || ($counts['company_expense_reversal'] ?? 0) !== 1) {
            return 'The original journal and its reversal both need to be on the books before they can be removed together.';
        }

        if (($counts['company_expense_refund'] ?? 0) !== ($counts['company_expense_refund_reversal'] ?? 0)) {
            return 'The director refund and its reversal both need to be on the books before they can be removed together.';
        }

        if (($counts['company_expense_depreciation'] ?? 0) !== ($counts['company_expense_depreciation_reversal'] ?? 0)) {
            return 'Computer wear and tear and its reversal both need to be on the books before they can be removed together.';
        }

        foreach (array_keys($counts) as $type) {
            if (in_array($type, self::EXPENSE_PURGE_SOURCE_TYPES, true)) {
                continue;
            }
            if ($type === 'company_expense_supplier_payment_reversal' || $type === 'company_expense_payment') {
                return 'This expense is tied to a supplier payment, so the reversal stays on the books.';
            }

            return 'This expense has other journal entries, so it stays on the books.';
        }

        return null;
    }

    /**
     * Every account in the set nets to zero, so deleting the set does not change the totals.
     *
     * @param  list<array{account: string, side: string, amount: float|int|string}>  $lines
     */
    public static function journalsAlreadyCancel(array $lines): bool
    {
        if ($lines === []) {
            return false;
        }

        $balances = [];
        foreach ($lines as $line) {
            $signed = ($line['side'] === 'debit' ? 1 : -1) * (float) $line['amount'];
            $account = (string) $line['account'];
            $balances[$account] = ($balances[$account] ?? 0) + $signed;
        }

        foreach ($balances as $balance) {
            if (abs($balance) >= 0.005) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $sourceTypes
     * @param  list<array{account: string, side: string, amount: float|int|string}>  $lines
     * @param  list<int|string|null>  $bankStatementLineIds
     * @param  list<int>  $statementMatchedLineIds
     */
    public static function canRemoveReversedExpense(
        ?string $reversedAt,
        ?int $paymentId,
        array $sourceTypes,
        array $lines,
        array $bankStatementLineIds,
        array $statementMatchedLineIds
    ): bool {
        $matched = false;
        foreach ($bankStatementLineIds as $id) {
            if ($id) {
                $matched = true;
                break;
            }
        }
        if (! $matched) {
            foreach ($statementMatchedLineIds as $id) {
                if ($id) {
                    $matched = true;
                    break;
                }
            }
        }

        return self::reversedExpensePurgeBlock($reversedAt, $paymentId, $sourceTypes, $matched) === null
            && self::journalsAlreadyCancel($lines);
    }

    /**
     * Delete a reversed expense and every journal that belongs to it.
     * Refuses unless the journals already cancel, so the totals do not move.
     */
    public static function purgeReversedExpense(CompanyExpense $expense): void
    {
        $userId = (int) $expense->user_id;
        $receiptPath = null;

        DB::transaction(function () use ($expense, $userId, &$receiptPath) {
            $locked = CompanyExpense::where('user_id', $userId)
                ->where('id', $expense->id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'expense' => 'This expense is no longer on your books.',
                ]);
            }

            $entries = CompanyJournalEntry::where('user_id', $userId)
                ->where('source_id', $locked->id)
                ->where('source_type', 'like', 'company_expense%')
                ->lockForUpdate()
                ->get();

            $expenseDate = $locked->expense_date instanceof \DateTimeInterface
                ? $locked->expense_date->format('Y-m-d')
                : (string) $locked->expense_date;
            self::assertDateOpen($userId, $expenseDate);

            foreach ($entries as $entry) {
                $date = $entry->entry_date instanceof \DateTimeInterface
                    ? $entry->entry_date->format('Y-m-d')
                    : (string) $entry->entry_date;
                self::assertDateOpen($userId, $date);
            }

            $entryIds = $entries->pluck('id')->all();
            $lines = $entryIds === []
                ? collect()
                : CompanyJournalLine::where('user_id', $userId)
                    ->whereIn('journal_entry_id', $entryIds)
                    ->lockForUpdate()
                    ->get();

            $matched = $lines->contains(fn (CompanyJournalLine $line) => $line->bank_statement_line_id !== null);
            if (! $matched && $lines->isNotEmpty()) {
                $matched = CompanyBankStatementLine::where('user_id', $userId)
                    ->whereIn('matched_journal_line_id', $lines->pluck('id')->all())
                    ->exists();
            }

            $reversalDate = $locked->reversed_at instanceof \DateTimeInterface
                ? $locked->reversed_at->format('Y-m-d')
                : ($locked->reversed_at ? (string) $locked->reversed_at : null);

            $block = self::reversedExpensePurgeBlock(
                $reversalDate,
                $locked->company_expense_payment_id ? (int) $locked->company_expense_payment_id : null,
                $entries->pluck('source_type')->all(),
                $matched
            );

            if ($block !== null) {
                throw ValidationException::withMessages([
                    'expense' => $block,
                ]);
            }

            $signed = [];
            foreach ($lines as $line) {
                $signed[] = [
                    'account' => (string) $line->gl_account_id,
                    'side' => (string) $line->side,
                    'amount' => (float) $line->amount,
                ];
            }

            if (! self::journalsAlreadyCancel($signed)) {
                throw ValidationException::withMessages([
                    'expense' => 'These journals do not cancel each other, so they stay on the books.',
                ]);
            }

            CompanyJournalLine::where('user_id', $userId)
                ->whereIn('journal_entry_id', $entryIds)
                ->delete();

            CompanyJournalEntry::where('user_id', $userId)
                ->whereIn('id', $entryIds)
                ->delete();

            $receiptPath = $locked->receipt_path;
            $locked->delete();
        });

        if (is_string($receiptPath) && $receiptPath !== '') {
            try {
                Storage::disk(TenantStorage::diskName())->delete($receiptPath);
            } catch (\Throwable) {
                // The books are already clear. A leftover receipt file can be removed later.
            }
        }
    }

    private static function releaseExpenseBankMatches(CompanyExpense $expense): int
    {
        $entries = CompanyJournalEntry::where('user_id', $expense->user_id)
            ->where('source_id', $expense->id)
            ->whereIn('source_type', ['company_expense', 'company_expense_refund'])
            ->get();

        if ($expense->company_expense_payment_id) {
            $paymentEntries = CompanyJournalEntry::where('user_id', $expense->user_id)
                ->where('source_type', 'company_expense_payment')
                ->where('source_id', $expense->company_expense_payment_id)
                ->get();
            $entries = $entries->concat($paymentEntries);
        }

        $released = 0;
        $statementIds = [];
        foreach ($entries as $entry) {
            $lines = CompanyJournalLine::where('user_id', $expense->user_id)
                ->where('journal_entry_id', $entry->id)
                ->whereNotNull('bank_statement_line_id')
                ->get();

            foreach ($lines as $line) {
                $statementIds[(int) $line->bank_statement_line_id] = true;
                $released++;
            }
        }

        foreach (array_keys($statementIds) as $statementId) {
            self::detachBankStatement($expense->user_id, $statementId);
        }

        foreach ($entries as $entry) {
            if ($entry->status === 'reconciled') {
                $entry->update(['status' => 'posted']);
            }
        }

        return $released;
    }

    /**
     * One match may be several bank lines, several ledger lines, or both.
     * Releasing any line in the group puts the whole group back to unmatched.
     */
    private static function detachBankStatement(int $userId, int $statementLineId): void
    {
        $statements = CompanyBankStatementLine::where('user_id', $userId)
            ->where('status', 'matched')
            ->get(['id', 'matched_journal_line_id'])
            ->map(fn (CompanyBankStatementLine $row) => [
                'id' => (int) $row->id,
                'matched_journal_line_id' => $row->matched_journal_line_id ? (int) $row->matched_journal_line_id : null,
            ])
            ->all();

        $journals = CompanyJournalLine::where('user_id', $userId)
            ->whereNotNull('bank_statement_line_id')
            ->get(['id', 'bank_statement_line_id', 'journal_entry_id']);

        $group = BankMatch::matchGroup($statementLineId, $statements, $journals->map(fn (CompanyJournalLine $row) => [
            'id' => (int) $row->id,
            'bank_statement_line_id' => (int) $row->bank_statement_line_id,
        ])->all());

        $journalIds = $group['journals'];
        $entryIds = $journals->whereIn('id', $journalIds)->pluck('journal_entry_id');

        if ($journalIds !== []) {
            CompanyJournalLine::where('user_id', $userId)
                ->whereIn('id', $journalIds)
                ->update(['bank_statement_line_id' => null]);
        }

        CompanyBankStatementLine::where('user_id', $userId)
            ->whereIn('id', $group['statements'])
            ->update([
                'status' => 'unreconciled',
                'matched_journal_line_id' => null,
            ]);

        if ($entryIds->isNotEmpty()) {
            CompanyJournalEntry::where('user_id', $userId)
                ->whereIn('id', $entryIds)
                ->where('status', 'reconciled')
                ->update(['status' => 'posted']);
        }
    }

    public static function postShareCapital(CompanyProfile $profile): ?CompanyJournalEntry
    {
        if (! $profile->share_capital_received_at) {
            return null;
        }

        self::ensureChart(User::findOrFail($profile->user_id));
        $amount = round((float) $profile->share_capital_eur, 2);
        if ($amount <= 0) {
            return null;
        }

        return self::post(
            $profile->user_id,
            $profile->share_capital_received_at->format('Y-m-d'),
            'Share capital received',
            [
                [
                    'account_code' => CompanyChartOfAccounts::BANK,
                    'side' => 'debit',
                    'amount' => $amount,
                ],
                [
                    'account_code' => CompanyChartOfAccounts::SHARE_CAPITAL,
                    'side' => 'credit',
                    'amount' => $amount,
                ],
            ],
            'company_share_capital',
            $profile->id,
            'company_profile:'.$profile->id.':share_capital'
        );
    }

    public static function postDividendDeclared(CompanyDividend $dividend): CompanyJournalEntry
    {
        self::ensureChart(User::findOrFail($dividend->user_id));
        $amount = round((float) $dividend->amount, 2);

        return self::post(
            $dividend->user_id,
            $dividend->declared_on->format('Y-m-d'),
            $dividend->description,
            [
                [
                    'account_code' => CompanyChartOfAccounts::RETAINED_EARNINGS,
                    'side' => 'debit',
                    'amount' => $amount,
                ],
                [
                    'account_code' => CompanyChartOfAccounts::DIVIDEND_PAYABLE,
                    'side' => 'credit',
                    'amount' => $amount,
                ],
            ],
            'company_dividend',
            $dividend->id,
            'company_dividend:'.$dividend->id.':declared'
        );
    }

    public static function postDividendPaid(CompanyDividend $dividend): CompanyJournalEntry
    {
        self::ensureChart(User::findOrFail($dividend->user_id));
        $amount = round((float) $dividend->amount, 2);
        $date = optional($dividend->paid_on)->format('Y-m-d') ?: now()->toDateString();

        return self::post(
            $dividend->user_id,
            $date,
            'Dividend paid: '.$dividend->description,
            [
                [
                    'account_code' => CompanyChartOfAccounts::DIVIDEND_PAYABLE,
                    'side' => 'debit',
                    'amount' => $amount,
                ],
                [
                    'account_code' => CompanyChartOfAccounts::BANK,
                    'side' => 'credit',
                    'amount' => $amount,
                ],
            ],
            'company_dividend_paid',
            $dividend->id,
            'company_dividend:'.$dividend->id.':paid'
        );
    }

    /**
     * Money that arrived in the company bank but belongs to the director personally.
     *
     * @return list<array{account_code: string, side: string, amount: float, memo: ?string}>
     */
    public static function personalFundsReceivedLines(float $amount, ?string $reference): array
    {
        $amount = round($amount, 2);

        return [
            [
                'account_code' => CompanyChartOfAccounts::BANK,
                'side' => 'debit',
                'amount' => $amount,
                'memo' => $reference,
            ],
            [
                'account_code' => CompanyChartOfAccounts::DIRECTOR_LOAN,
                'side' => 'credit',
                'amount' => $amount,
                'memo' => $reference,
            ],
        ];
    }

    /**
     * @return list<array{account_code: string, side: string, amount: float, memo: ?string}>
     */
    public static function personalFundsReturnedLines(float $amount, ?string $reference): array
    {
        return self::swapSides(self::personalFundsReceivedLines($amount, $reference));
    }

    public static function postPersonalFundsReceived(CompanyPersonalReceipt $receipt): CompanyJournalEntry
    {
        self::ensureChart(User::findOrFail($receipt->user_id));

        return self::post(
            $receipt->user_id,
            $receipt->received_on->format('Y-m-d'),
            'Personal funds received: '.$receipt->description,
            self::personalFundsReceivedLines((float) $receipt->amount, $receipt->reference),
            'company_personal_receipt',
            $receipt->id,
            'company_personal_receipt:'.$receipt->id.':received'
        );
    }

    public static function postPersonalFundsReturned(CompanyPersonalReceipt $receipt): CompanyJournalEntry
    {
        self::ensureChart(User::findOrFail($receipt->user_id));
        $date = optional($receipt->returned_on)->format('Y-m-d') ?: now()->toDateString();

        return self::post(
            $receipt->user_id,
            $date,
            'Personal funds returned: '.$receipt->description,
            self::personalFundsReturnedLines((float) $receipt->amount, $receipt->return_reference),
            'company_personal_return',
            $receipt->id,
            'company_personal_receipt:'.$receipt->id.':returned'
        );
    }

    public static function reversePersonalReceipt(CompanyPersonalReceipt $receipt, string $reversalDate, ?string $note = null): int
    {
        if ($receipt->reversed_at) {
            throw ValidationException::withMessages([
                'receipt' => 'This personal receipt is already reversed.',
            ]);
        }

        self::assertDateOpen($receipt->user_id, $reversalDate);
        self::ensureChart(User::findOrFail($receipt->user_id));

        return DB::transaction(function () use ($receipt, $reversalDate, $note) {
            $released = self::releasePersonalReceiptMatches($receipt);

            self::post(
                $receipt->user_id,
                $reversalDate,
                'Reversal of personal funds received: '.$receipt->description,
                self::swapSides(self::personalFundsReceivedLines((float) $receipt->amount, $receipt->reference)),
                'company_personal_receipt_reversal',
                $receipt->id,
                'company_personal_receipt:'.$receipt->id.':received_reversal'
            );

            if ($receipt->returned_on) {
                self::post(
                    $receipt->user_id,
                    $reversalDate,
                    'Reversal of personal funds returned: '.$receipt->description,
                    self::swapSides(self::personalFundsReturnedLines((float) $receipt->amount, $receipt->return_reference)),
                    'company_personal_return_reversal',
                    $receipt->id,
                    'company_personal_receipt:'.$receipt->id.':returned_reversal'
                );
            }

            $receipt->update([
                'reversed_at' => $reversalDate,
                'reversal_note' => $note,
            ]);

            return $released;
        });
    }

    private static function releasePersonalReceiptMatches(CompanyPersonalReceipt $receipt): int
    {
        $entries = CompanyJournalEntry::where('user_id', $receipt->user_id)
            ->where('source_id', $receipt->id)
            ->whereIn('source_type', ['company_personal_receipt', 'company_personal_return'])
            ->get();

        $released = 0;
        $statementIds = [];
        foreach ($entries as $entry) {
            $lines = CompanyJournalLine::where('user_id', $receipt->user_id)
                ->where('journal_entry_id', $entry->id)
                ->whereNotNull('bank_statement_line_id')
                ->get();

            foreach ($lines as $line) {
                $statementIds[(int) $line->bank_statement_line_id] = true;
                $released++;
            }
        }

        foreach (array_keys($statementIds) as $statementId) {
            self::detachBankStatement($receipt->user_id, $statementId);
        }

        foreach ($entries as $entry) {
            if ($entry->status === 'reconciled') {
                $entry->update(['status' => 'posted']);
            }
        }

        return $released;
    }

    /**
     * @return array<string, float> account_code => signed balance (debit positive for assets/expenses)
     */
    public static function accountBalances(int $userId, ?string $asOfDate = null, ?string $fromDate = null): array
    {
        $cached = self::memoizedBalances($userId, $asOfDate, $fromDate);
        if ($cached !== null) {
            return $cached;
        }

        if (self::$reportMemo !== null && $asOfDate && $fromDate) {
            [$period, $cumulative] = self::queryBalanceWindows($userId, $asOfDate, $fromDate);
            self::rememberBalances($userId, $asOfDate, $fromDate, $period);
            self::rememberBalances($userId, $asOfDate, null, $cumulative);

            return $period;
        }

        $balances = self::queryAccountBalances($userId, $asOfDate, $fromDate);
        self::rememberBalances($userId, $asOfDate, $fromDate, $balances);

        return $balances;
    }

    /**
     * @return array<string, float>
     */
    private static function queryAccountBalances(int $userId, ?string $asOfDate, ?string $fromDate): array
    {
        $query = CompanyJournalLine::query()
            ->selectRaw("company_gl_accounts.account_code as account_code, COALESCE(SUM(CASE WHEN company_journal_lines.side = 'debit' THEN company_journal_lines.amount ELSE -company_journal_lines.amount END), 0) as balance")
            ->join('company_journal_entries', 'company_journal_entries.id', '=', 'company_journal_lines.journal_entry_id')
            ->join('company_gl_accounts', 'company_gl_accounts.id', '=', 'company_journal_lines.gl_account_id')
            ->where('company_journal_lines.user_id', $userId)
            ->whereIn('company_journal_entries.status', ['posted', 'reconciled'])
            ->groupBy('company_gl_accounts.account_code');

        if ($asOfDate) {
            // A journal posted on the as-of day belongs in that day's figures.
            $end = strlen($asOfDate) === 10 ? $asOfDate.' 23:59:59' : $asOfDate;
            $query->where('company_journal_entries.entry_date', '<=', $end);
        }
        if ($fromDate) {
            $query->where('company_journal_entries.entry_date', '>=', $fromDate);
        }

        $balances = [];
        foreach ($query->get() as $row) {
            $balances[(string) $row->account_code] = round((float) $row->balance, 2);
        }

        return $balances;
    }

    /**
     * Period activity and the cumulative balance to the same day, in one pass.
     * The period sum uses the same dates as queryAccountBalances($userId, $asOf, $from).
     * The cumulative sum uses the same dates as queryAccountBalances($userId, $asOf).
     *
     * @return array{0: array<string, float>, 1: array<string, float>}
     */
    private static function queryBalanceWindows(int $userId, string $asOfDate, string $fromDate): array
    {
        $signed = "CASE WHEN company_journal_lines.side = 'debit' THEN company_journal_lines.amount ELSE -company_journal_lines.amount END";
        $end = strlen($asOfDate) === 10 ? $asOfDate.' 23:59:59' : $asOfDate;
        $rows = CompanyJournalLine::query()
            ->selectRaw(
                "company_gl_accounts.account_code as account_code, COALESCE(SUM({$signed}), 0) as balance_as_of, COALESCE(SUM(CASE WHEN company_journal_entries.entry_date >= ? THEN {$signed} ELSE 0 END), 0) as balance_period",
                [$fromDate]
            )
            ->join('company_journal_entries', 'company_journal_entries.id', '=', 'company_journal_lines.journal_entry_id')
            ->join('company_gl_accounts', 'company_gl_accounts.id', '=', 'company_journal_lines.gl_account_id')
            ->where('company_journal_lines.user_id', $userId)
            ->whereIn('company_journal_entries.status', ['posted', 'reconciled'])
            ->where('company_journal_entries.entry_date', '<=', $end)
            ->groupBy('company_gl_accounts.account_code')
            ->get();

        $period = [];
        $cumulative = [];
        foreach ($rows as $row) {
            $code = (string) $row->account_code;
            $cumulative[$code] = round((float) $row->balance_as_of, 2);
            $period[$code] = round((float) $row->balance_period, 2);
        }

        return [$period, $cumulative];
    }

    /**
     * @param  list<string>|null  $types
     * @return Collection<int|string, CompanyGlAccount>
     */
    private static function accountsForReport(int $userId, ?array $types = null)
    {
        if (self::$reportMemo !== null) {
            $accounts = self::chartAccounts($userId);
            if ($types === null) {
                return $accounts;
            }

            return $accounts
                ->filter(fn (CompanyGlAccount $account) => in_array($account->type, $types, true))
                ->values();
        }

        $query = CompanyGlAccount::where('user_id', $userId)->orderBy('account_code');
        if ($types !== null) {
            $query->whereIn('type', $types);
        }

        return $query->get();
    }

    /**
     * @return Collection<int, CompanyGlAccount>
     */
    private static function chartAccounts(int $userId)
    {
        if (self::$reportMemo !== null && array_key_exists($userId, self::$reportMemo['accounts'])) {
            return self::$reportMemo['accounts'][$userId];
        }

        $accounts = CompanyGlAccount::where('user_id', $userId)->orderBy('account_code')->get();
        if (self::$reportMemo !== null) {
            self::$reportMemo['accounts'][$userId] = $accounts;
        }

        return $accounts;
    }

    private static function beginReportMemo(): void
    {
        self::$reportMemo = [
            'balances' => [],
            'accounts' => [],
        ];
    }

    private static function endReportMemo(): void
    {
        self::$reportMemo = null;
    }

    private static function balanceMemoKey(int $userId, ?string $asOfDate, ?string $fromDate): string
    {
        return $userId.'|'.($asOfDate ?? '').'|'.($fromDate ?? '');
    }

    /**
     * @return array<string, float>|null
     */
    private static function memoizedBalances(int $userId, ?string $asOfDate, ?string $fromDate): ?array
    {
        if (self::$reportMemo === null) {
            return null;
        }

        $key = self::balanceMemoKey($userId, $asOfDate, $fromDate);

        return self::$reportMemo['balances'][$key] ?? null;
    }

    /**
     * @param  array<string, float>  $balances
     */
    private static function rememberBalances(int $userId, ?string $asOfDate, ?string $fromDate, array $balances): void
    {
        if (self::$reportMemo === null) {
            return;
        }

        $key = self::balanceMemoKey($userId, $asOfDate, $fromDate);
        if (! array_key_exists($key, self::$reportMemo['balances'])) {
            self::$reportMemo['balances'][$key] = $balances;
        }
    }

    private static function forgetMemoizedBalances(): void
    {
        if (self::$reportMemo === null) {
            return;
        }

        self::$reportMemo['balances'] = [];
    }

    private static function forgetMemoizedChart(int $userId): void
    {
        if (self::$reportMemo === null) {
            return;
        }

        unset(self::$reportMemo['accounts'][$userId]);
    }

    private static function attachCachedAccounts(CompanyJournalEntry $entry): void
    {
        if (self::$reportMemo === null || ! isset(self::$reportMemo['accounts'][(int) $entry->user_id])) {
            $entry->load(['lines.account']);

            return;
        }

        $entry->load(['lines']);
        $chart = self::$reportMemo['accounts'][(int) $entry->user_id]->keyBy('id');
        foreach ($entry->lines as $line) {
            $account = $chart->get($line->gl_account_id);
            if ($account) {
                $line->setRelation('account', $account);
            }
        }
    }

    /**
     * Natural balance for reporting: assets/expenses debit-positive; liability/equity/revenue credit-positive.
     */
    public static function naturalBalance(CompanyGlAccount $account, float $debitPositive): float
    {
        return in_array($account->type, ['liability', 'equity', 'revenue'], true)
            ? round(-$debitPositive, 2)
            : round($debitPositive, 2);
    }

    /**
     * @param  array<string, float>|null  $balances  Optional precomputed accountBalances($userId, $asOfDate).
     * @return array<string, mixed>
     */
    public static function trialBalance(int $userId, string $asOfDate, ?array $balances = null): array
    {
        self::ensureChartForUserId($userId);
        $balances ??= self::accountBalances($userId, $asOfDate);
        $accounts = self::accountsForReport($userId);
        $rows = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($accounts as $account) {
            $raw = round((float) ($balances[$account->account_code] ?? 0), 2);
            if (abs($raw) < 0.005) {
                continue;
            }
            $debit = $raw > 0 ? $raw : 0.0;
            $credit = $raw < 0 ? abs($raw) : 0.0;
            $totalDebit += $debit;
            $totalCredit += $credit;
            $rows[] = [
                'account_code' => $account->account_code,
                'name' => $account->name,
                'type' => $account->type,
                'debit' => $debit,
                'credit' => $credit,
            ];
        }

        return [
            'as_of' => $asOfDate,
            'rows' => $rows,
            'total_debit' => round($totalDebit, 2),
            'total_credit' => round($totalCredit, 2),
            'balanced' => abs(round($totalDebit - $totalCredit, 2)) < 0.005,
        ];
    }

    /**
     * Keep one corporate-tax provision for a financial period.
     * A locked year or a books lock is left untouched. A loss posts nothing,
     * so account 2500 cannot go negative.
     *
     * @return array{posted_amount: float, posted_date: ?string, blocked: bool, reason: ?string}
     */
    public static function syncCorporateTaxProvision(
        int $userId,
        string $periodEnd,
        string $entryDate,
        float $liability,
        string $description,
        string $memo
    ): array {
        $liability = max(0, round($liability, 2));
        $entryDate = substr($entryDate, 0, 10);
        $key = 'company_tax:'.$periodEnd.':provision';
        $entry = CompanyJournalEntry::where('user_id', $userId)
            ->where('source_key', $key)
            ->first();

        if (! $entry) {
            if ($liability < 0.005) {
                return [
                    'posted_amount' => 0.0,
                    'posted_date' => null,
                    'blocked' => false,
                    'reason' => null,
                ];
            }

            $block = self::taxMutationBlock($userId, [$entryDate]);
            if ($block !== null) {
                return [
                    'posted_amount' => 0.0,
                    'posted_date' => null,
                    'blocked' => true,
                    'reason' => $block,
                ];
            }

            try {
                self::post(
                    $userId,
                    $entryDate,
                    $description,
                    [
                        [
                            'account_code' => CompanyChartOfAccounts::CORP_TAX_EXPENSE,
                            'side' => 'debit',
                            'amount' => $liability,
                            'memo' => $memo,
                        ],
                        [
                            'account_code' => CompanyChartOfAccounts::CORP_TAX_PAYABLE,
                            'side' => 'credit',
                            'amount' => $liability,
                            'memo' => $memo,
                        ],
                    ],
                    'company_tax',
                    null,
                    $key
                );
            } catch (ValidationException $e) {
                return [
                    'posted_amount' => 0.0,
                    'posted_date' => null,
                    'blocked' => true,
                    'reason' => $e->getMessage(),
                ];
            }

            return [
                'posted_amount' => $liability,
                'posted_date' => $entryDate,
                'blocked' => false,
                'reason' => null,
            ];
        }

        self::attachCachedAccounts($entry);
        $currentAmount = self::corporateTaxProvisionAmount($entry);
        $currentDate = $entry->entry_date instanceof \DateTimeInterface
            ? $entry->entry_date->format('Y-m-d')
            : substr((string) $entry->entry_date, 0, 10);
        $amountChanged = abs($currentAmount - $liability) >= 0.005;
        $dateChanged = $currentDate !== $entryDate;

        if (! $amountChanged && ! $dateChanged) {
            return [
                'posted_amount' => $currentAmount,
                'posted_date' => $currentDate,
                'blocked' => false,
                'reason' => null,
            ];
        }

        $block = self::taxMutationBlock($userId, [$currentDate, $entryDate]);
        $lockedShape = $entry->status !== 'posted' || self::corporateTaxProvisionLocked($entry);
        if ($block !== null || $lockedShape) {
            return [
                'posted_amount' => $currentAmount,
                'posted_date' => $currentDate,
                'blocked' => $amountChanged,
                'reason' => $block ?? 'This corporate tax journal can no longer be changed.',
            ];
        }

        if ($liability < 0.005) {
            self::deleteCorporateTaxProvision($userId, $entry);

            return [
                'posted_amount' => 0.0,
                'posted_date' => null,
                'blocked' => false,
                'reason' => null,
            ];
        }

        if (! self::rewriteCorporateTaxProvision($entry, $userId, $entryDate, $liability, $description, $memo)) {
            self::deleteCorporateTaxProvision($userId, $entry);
            self::post(
                $userId,
                $entryDate,
                $description,
                [
                    [
                        'account_code' => CompanyChartOfAccounts::CORP_TAX_EXPENSE,
                        'side' => 'debit',
                        'amount' => $liability,
                        'memo' => $memo,
                    ],
                    [
                        'account_code' => CompanyChartOfAccounts::CORP_TAX_PAYABLE,
                        'side' => 'credit',
                        'amount' => $liability,
                        'memo' => $memo,
                    ],
                ],
                'company_tax',
                null,
                $key
            );
        }

        return [
            'posted_amount' => $liability,
            'posted_date' => $entryDate,
            'blocked' => false,
            'reason' => null,
        ];
    }

    /**
     * @param  list<string|\DateTimeInterface>  $dates
     */
    private static function taxMutationBlock(int $userId, array $dates): ?string
    {
        if ($error = FiscalYearGuard::ensureOpenForDates($userId, $dates)) {
            return $error;
        }

        $lock = CompanyBooksLock::where('user_id', $userId)->first();
        if (! $lock) {
            return null;
        }

        $through = $lock->locked_through->format('Y-m-d');
        foreach ($dates as $date) {
            $day = $date instanceof \DateTimeInterface
                ? $date->format('Y-m-d')
                : substr((string) $date, 0, 10);
            if ($day <= $through) {
                return 'Company books are locked through '.$lock->locked_through->format('d M Y').'.';
            }
        }

        return null;
    }

    private static function corporateTaxProvisionAmount(CompanyJournalEntry $entry): float
    {
        foreach ($entry->lines as $line) {
            if ((int) $line->user_id !== (int) $entry->user_id) {
                continue;
            }
            $code = $line->account?->account_code;
            if ($code === CompanyChartOfAccounts::CORP_TAX_EXPENSE && $line->side === 'debit') {
                return round((float) $line->amount, 2);
            }
        }

        return 0.0;
    }

    private static function corporateTaxProvisionLocked(CompanyJournalEntry $entry): bool
    {
        foreach ($entry->lines as $line) {
            if ($line->bank_statement_line_id) {
                return true;
            }
        }

        return false;
    }

    private static function deleteCorporateTaxProvision(int $userId, CompanyJournalEntry $entry): void
    {
        DB::transaction(function () use ($userId, $entry) {
            self::forgetMemoizedBalances();
            CompanyJournalLine::where('user_id', $userId)
                ->where('journal_entry_id', $entry->id)
                ->delete();
            CompanyJournalEntry::where('user_id', $userId)
                ->where('id', $entry->id)
                ->delete();
        });
    }

    private static function rewriteCorporateTaxProvision(
        CompanyJournalEntry $entry,
        int $userId,
        string $entryDate,
        float $liability,
        string $description,
        string $memo
    ): bool {
        $debit = null;
        $credit = null;
        foreach ($entry->lines as $line) {
            if ((int) $line->user_id !== $userId) {
                continue;
            }
            $code = $line->account?->account_code;
            if ($code === CompanyChartOfAccounts::CORP_TAX_EXPENSE && $line->side === 'debit') {
                $debit = $line;
            }
            if ($code === CompanyChartOfAccounts::CORP_TAX_PAYABLE && $line->side === 'credit') {
                $credit = $line;
            }
        }

        if (! $debit || ! $credit) {
            return false;
        }

        $entryId = $entry->id;
        DB::transaction(function () use ($userId, $entryId, $entryDate, $liability, $description, $memo, $debit, $credit) {
            self::forgetMemoizedBalances();
            $debit->amount = $liability;
            $debit->memo = $memo;
            $debit->save();
            $credit->amount = $liability;
            $credit->memo = $memo;
            $credit->save();
            CompanyJournalEntry::where('user_id', $userId)
                ->where('id', $entryId)
                ->update([
                    'entry_date' => $entryDate,
                    'description' => $description,
                    'updated_at' => now(),
                ]);
        });

        return true;
    }

    /**
     * Profit and loss for a date window, without posting corporate tax.
     * Tax sync calls this. profitAndLoss() posts the provision first.
     *
     * @return array<string, mixed>
     */
    public static function profitSnapshot(int $userId, string $from, string $to): array
    {
        self::ensureChartForUserId($userId);
        $balances = self::accountBalances($userId, $to, $from);
        $accounts = self::accountsForReport($userId, ['revenue', 'expense']);

        $revenue = [];
        $costOfSales = [];
        $operating = [];
        $tax = [];
        $revenueTotal = 0.0;
        $cosTotal = 0.0;
        $opexTotal = 0.0;
        $taxTotal = 0.0;

        foreach ($accounts as $account) {
            $raw = round((float) ($balances[$account->account_code] ?? 0), 2);
            $natural = self::naturalBalance($account, $raw);
            if (abs($natural) < 0.005) {
                continue;
            }
            $row = [
                'account_code' => $account->account_code,
                'name' => $account->name,
                'amount' => $natural,
            ];
            if ($account->type === 'revenue') {
                $revenue[] = $row;
                $revenueTotal += $natural;
            } elseif ($account->pl_group === 'cost_of_sales') {
                $costOfSales[] = $row;
                $cosTotal += $natural;
            } elseif ($account->pl_group === 'tax') {
                $tax[] = $row;
                $taxTotal += $natural;
            } else {
                $operating[] = $row;
                $opexTotal += $natural;
            }
        }

        $gross = round($revenueTotal - $cosTotal, 2);
        $netBeforeTax = round($gross - $opexTotal, 2);
        $net = round($netBeforeTax - $taxTotal, 2);

        return [
            'from' => $from,
            'to' => $to,
            'revenue' => $revenue,
            'cost_of_sales' => $costOfSales,
            'operating' => $operating,
            'tax' => $tax,
            'revenue_total' => round($revenueTotal, 2),
            'cost_of_sales_total' => round($cosTotal, 2),
            'gross_profit' => $gross,
            'operating_total' => round($opexTotal, 2),
            'profit_before_tax' => $netBeforeTax,
            'tax_total' => round($taxTotal, 2),
            'net_profit' => $net,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function profitAndLoss(int $userId, string $from, string $to): array
    {
        self::syncComputerDepreciation($userId);
        CompanyCorporateTax::sync($userId);

        return self::profitSnapshot($userId, $from, $to);
    }

    /**
     * @param  array<string, mixed>|null  $profitAndLoss  Pass a prior profitAndLoss() result to avoid a second P&L / balance scan.
     */
    public static function balanceSheet(int $userId, string $asOfDate, string $periodStart, ?array $profitAndLoss = null): array
    {
        self::syncComputerDepreciation($userId);
        self::ensureChartForUserId($userId);
        $balances = self::accountBalances($userId, $asOfDate);
        $accounts = self::accountsForReport($userId)->keyBy('account_code');

        $groups = [
            'non_current_assets' => [],
            'current_assets' => [],
            'capital_reserves' => [],
            'non_current_liabilities' => [],
            'current_liabilities' => [],
        ];

        foreach ($accounts as $code => $account) {
            if (! $account->balance_sheet_category) {
                continue;
            }
            $raw = round((float) ($balances[$code] ?? 0), 2);
            $natural = self::naturalBalance($account, $raw);
            if (abs($natural) < 0.005) {
                continue;
            }
            $groups[$account->balance_sheet_category][] = [
                'account_code' => $code,
                'name' => $account->name,
                'amount' => $natural,
            ];
        }

        $pl = $profitAndLoss ?? self::profitAndLoss($userId, $periodStart, $asOfDate);
        $currentEarnings = (float) $pl['net_profit'];
        if (abs($currentEarnings) >= 0.005) {
            $groups['capital_reserves'][] = [
                'account_code' => 'P&L',
                'name' => 'Current period profit / (loss)',
                'amount' => $currentEarnings,
            ];
        }

        $outside = self::profitOutsidePeriod(self::cumulativeNetProfit($accounts, $balances), $currentEarnings);
        $outsideLabel = null;
        if (abs($outside) >= 0.005) {
            $coversAsOf = ($pl['to'] ?? $asOfDate) === $asOfDate;
            $outsideLabel = $coversAsOf
                ? 'Before '.Carbon::parse($periodStart)->format('d M Y')
                : 'Outside this profit and loss';
            $groups['capital_reserves'][] = [
                'account_code' => 'P&L',
                'name' => $outsideLabel,
                'amount' => $outside,
            ];
        }

        $sum = function (array $rows): float {
            return round(array_sum(array_column($rows, 'amount')), 2);
        };

        $assets = round($sum($groups['non_current_assets']) + $sum($groups['current_assets']), 2);
        $equityLiab = round(
            $sum($groups['capital_reserves'])
            + $sum($groups['non_current_liabilities'])
            + $sum($groups['current_liabilities']),
            2
        );

        return [
            'as_of' => $asOfDate,
            'period_start' => $periodStart,
            'groups' => $groups,
            'totals' => [
                'non_current_assets' => $sum($groups['non_current_assets']),
                'current_assets' => $sum($groups['current_assets']),
                'assets' => $assets,
                'capital_reserves' => $sum($groups['capital_reserves']),
                'non_current_liabilities' => $sum($groups['non_current_liabilities']),
                'current_liabilities' => $sum($groups['current_liabilities']),
                'equity_and_liabilities' => $equityLiab,
            ],
            'balanced' => abs($assets - $equityLiab) < 0.005,
            'difference' => round($assets - $equityLiab, 2),
            'current_period_profit' => $currentEarnings,
            'outside_profit' => $outside,
            'outside_label' => $outsideLabel,
            'balances' => $balances,
        ];
    }

    /**
     * Profit in the ledger that the selected profit-and-loss window does not include.
     * Pre-incorporation expenses make this negative.
     */
    public static function profitOutsidePeriod(float $cumulativeProfit, float $periodProfit): float
    {
        return round($cumulativeProfit - $periodProfit, 2);
    }

    /**
     * @param  iterable<int, CompanyGlAccount>  $accounts
     * @param  array<string, float>  $balances  debit-positive, cumulative to the balance-sheet date
     */
    private static function cumulativeNetProfit(iterable $accounts, array $balances): float
    {
        $net = 0.0;
        foreach ($accounts as $account) {
            if (! in_array($account->type, ['revenue', 'expense'], true)) {
                continue;
            }
            $raw = round((float) ($balances[$account->account_code] ?? 0), 2);
            $natural = self::naturalBalance($account, $raw);
            $net += $account->type === 'revenue' ? $natural : -$natural;
        }

        return round($net, 2);
    }

    /**
     * Correct an expense description, date, and category, and the journals that quote them.
     * The amount, the VAT figure, who paid, and the receipt stay as posted.
     * A category change rewrites this expense's account and, for a meal, moves
     * the VAT between 1200 and the cost. Wear-and-tear slices may stay after
     * the first period end; that date is not a new trading day.
     */
    public static function correctExpense(CompanyExpense $expense, string $description, string $expenseDate, ?string $category = null): void
    {
        $description = trim($description);
        if ($description === '') {
            throw ValidationException::withMessages([
                'description' => 'Enter a description.',
            ]);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $expenseDate)) {
            throw ValidationException::withMessages([
                'expense_date' => 'Enter a valid expense date.',
            ]);
        }

        $userId = (int) $expense->user_id;

        DB::transaction(function () use ($expense, $userId, $description, $expenseDate, $category) {
            $locked = CompanyExpense::where('user_id', $userId)
                ->where('id', $expense->id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'expense' => 'This expense is no longer on your books.',
                ]);
            }

            $oldDescription = (string) $locked->description;
            $oldCategory = (string) $locked->category;
            $oldDate = $locked->expense_date instanceof \DateTimeInterface
                ? $locked->expense_date->format('Y-m-d')
                : substr((string) $locked->expense_date, 0, 10);
            $descriptionChanged = $description !== $oldDescription;
            $dateChanged = $expenseDate !== $oldDate;
            $category = $category ?? $oldCategory;
            if (! array_key_exists($category, CompanyExpense::CATEGORIES)) {
                throw ValidationException::withMessages([
                    'category' => 'Choose a category.',
                ]);
            }
            $categoryChanged = $category !== $oldCategory;

            if (! $descriptionChanged && ! $dateChanged && ! $categoryChanged) {
                return;
            }

            if ($categoryChanged && ($oldCategory === 'computer' || $category === 'computer')) {
                throw ValidationException::withMessages([
                    'category' => 'A computer stays on wear and tear. This correction changes an expense account, not the capital allowance.',
                ]);
            }

            if ($categoryChanged && $category === 'meals' && $locked->is_reverse_charge) {
                throw ValidationException::withMessages([
                    'category' => 'A meal cannot carry reverse-charge VAT. Reverse the expense and log the meal again.',
                ]);
            }

            $profile = CompanyProfile::where('user_id', $userId)->first();
            $periodEnd = $profile && $profile->first_period_end
                ? $profile->first_period_end->format('Y-m-d')
                : CompanyBooks::FIRST_PERIOD_END;
            $periodStart = $profile && $profile->first_period_start
                ? $profile->first_period_start->format('Y-m-d')
                : CompanyBooks::INCORPORATION_DATE;

            $postingMoves = $dateChanged || $categoryChanged;

            if ($postingMoves && $expenseDate > now()->toDateString()) {
                throw ValidationException::withMessages([
                    'expense_date' => 'The expense date cannot be in the future.',
                ]);
            }

            if ($postingMoves && $expenseDate > $periodEnd) {
                throw ValidationException::withMessages([
                    'expense_date' => 'Expense date is after the first financial period end.',
                ]);
            }

            if ($postingMoves && $locked->reversed_at) {
                $reversal = $locked->reversed_at instanceof \DateTimeInterface
                    ? $locked->reversed_at->format('Y-m-d')
                    : substr((string) $locked->reversed_at, 0, 10);
                if ($expenseDate > $reversal) {
                    throw ValidationException::withMessages([
                        'expense_date' => 'The expense date cannot be later than the reversal date.',
                    ]);
                }
            }

            if ($postingMoves && $locked->director_refunded_at) {
                $refunded = $locked->director_refunded_at instanceof \DateTimeInterface
                    ? $locked->director_refunded_at->format('Y-m-d')
                    : substr((string) $locked->director_refunded_at, 0, 10);
                if ($expenseDate > $refunded) {
                    throw ValidationException::withMessages([
                        'expense_date' => 'The expense date cannot be later than the director refund.',
                    ]);
                }
            }

            if ($postingMoves && $locked->company_expense_payment_id) {
                $paidOn = CompanyExpensePayment::where('user_id', $userId)
                    ->where('id', $locked->company_expense_payment_id)
                    ->value('paid_on');
                if ($paidOn) {
                    $paid = $paidOn instanceof \DateTimeInterface
                        ? $paidOn->format('Y-m-d')
                        : substr((string) $paidOn, 0, 10);
                    if ($expenseDate > $paid) {
                        throw ValidationException::withMessages([
                            'expense_date' => 'The expense date cannot be later than the supplier payment.',
                        ]);
                    }
                }
            }

            $entries = CompanyJournalEntry::where('user_id', $userId)
                ->where('source_id', $locked->id)
                ->where('source_type', 'like', 'company_expense%')
                ->lockForUpdate()
                ->get();

            $entryReplacements = [];
            $memoReplacements = [];
            if ($descriptionChanged) {
                $entryReplacements = self::expenseEntryNarrativeMap($oldDescription, $description);
                $memoReplacements = self::expenseMemoNarrativeMap($oldDescription, $description);
                foreach (array_merge(array_values($entryReplacements), array_values($memoReplacements)) as $next) {
                    if (mb_strlen($next) > 500) {
                        throw ValidationException::withMessages([
                            'description' => 'That description is too long to keep on the ledger line.',
                        ]);
                    }
                }
            }

            $depreciationDates = [];
            if ($dateChanged && $locked->category === 'computer') {
                $slices = CompanyComputerAllowance::slices((float) $locked->amount, $expenseDate, $periodEnd);
                $byIndex = [];
                foreach ($slices as $slice) {
                    $byIndex[(int) $slice['index']] = $slice['date'];
                }
                $today = now()->toDateString();
                foreach ($entries as $entry) {
                    if ($entry->source_type !== 'company_expense_depreciation') {
                        continue;
                    }
                    if (! preg_match('/:depreciation:(\d+)$/', (string) $entry->source_key, $matches)) {
                        throw ValidationException::withMessages([
                            'expense_date' => 'That date does not line up with the wear-and-tear already posted.',
                        ]);
                    }
                    $index = (int) $matches[1];
                    if (! isset($byIndex[$index])) {
                        throw ValidationException::withMessages([
                            'expense_date' => 'That date does not line up with the wear-and-tear already posted.',
                        ]);
                    }
                    $sliceDate = $byIndex[$index];
                    $current = $entry->entry_date instanceof \DateTimeInterface
                        ? $entry->entry_date->format('Y-m-d')
                        : substr((string) $entry->entry_date, 0, 10);
                    if ($sliceDate === $current) {
                        continue;
                    }
                    if ($sliceDate > $today) {
                        throw ValidationException::withMessages([
                            'expense_date' => 'That date would put wear and tear on a future day.',
                        ]);
                    }
                    $depreciationDates[$entry->id] = $sliceDate;
                }
            }

            $dates = [$oldDate];
            if ($dateChanged || $categoryChanged) {
                $dates[] = $expenseDate;
            }
            if ($categoryChanged) {
                if ($locked->reversed_at) {
                    $dates[] = $locked->reversed_at instanceof \DateTimeInterface
                        ? $locked->reversed_at->format('Y-m-d')
                        : substr((string) $locked->reversed_at, 0, 10);
                }
                if ($locked->director_refunded_at) {
                    $dates[] = $locked->director_refunded_at instanceof \DateTimeInterface
                        ? $locked->director_refunded_at->format('Y-m-d')
                        : substr((string) $locked->director_refunded_at, 0, 10);
                }
                if ($locked->company_expense_payment_id) {
                    $paidOn = CompanyExpensePayment::where('user_id', $userId)
                        ->where('id', $locked->company_expense_payment_id)
                        ->value('paid_on');
                    if ($paidOn) {
                        $dates[] = $paidOn instanceof \DateTimeInterface
                            ? $paidOn->format('Y-m-d')
                            : substr((string) $paidOn, 0, 10);
                    }
                }
                foreach ($dates as $related) {
                    if (is_string($related) && $related > now()->toDateString()) {
                        throw ValidationException::withMessages([
                            'category' => 'A payment, reversal, or director refund on this expense is dated in the future, so the category cannot change.',
                        ]);
                    }
                }
            }

            $memoSkip = [
                'company_expense_refund',
                'company_expense_refund_reversal',
                'company_expense_supplier_payment_reversal',
                'company_expense_payment',
            ];
            $entriesById = $entries->keyBy('id');
            $lines = $entries->isEmpty()
                ? collect()
                : CompanyJournalLine::where('user_id', $userId)
                    ->whereIn('journal_entry_id', $entries->pluck('id'))
                    ->lockForUpdate()
                    ->get();

            foreach ($entries as $entry) {
                $current = $entry->entry_date instanceof \DateTimeInterface
                    ? $entry->entry_date->format('Y-m-d')
                    : substr((string) $entry->entry_date, 0, 10);
                $touches = false;
                if ($descriptionChanged && isset($entryReplacements[(string) $entry->description])) {
                    $touches = true;
                }
                if ($dateChanged && $entry->source_type === 'company_expense' && $current !== $expenseDate) {
                    $touches = true;
                }
                if (isset($depreciationDates[$entry->id])) {
                    $touches = true;
                    $dates[] = $depreciationDates[$entry->id];
                }
                if ($touches) {
                    $dates[] = $current;
                }
            }

            if ($descriptionChanged) {
                foreach ($lines as $line) {
                    $entry = $entriesById->get($line->journal_entry_id);
                    if (! $entry || in_array($entry->source_type, $memoSkip, true)) {
                        continue;
                    }
                    $memo = (string) ($line->memo ?? '');
                    if (! isset($memoReplacements[$memo])) {
                        continue;
                    }
                    if ($memo === (string) $locked->funded_by && $line->side !== 'debit') {
                        continue;
                    }
                    $current = $entry->entry_date instanceof \DateTimeInterface
                        ? $entry->entry_date->format('Y-m-d')
                        : substr((string) $entry->entry_date, 0, 10);
                    $dates[] = $current;
                }
            }

            CompanyCorrectionGuard::assertDatesMutable($userId, $dates);

            $updates = [];
            if ($descriptionChanged) {
                $updates['description'] = $description;
            }
            if ($dateChanged) {
                $updates['expense_date'] = $expenseDate;
                $updates['is_pre_incorporation'] = $expenseDate < $periodStart;
            }
            if ($categoryChanged) {
                $updates['category'] = $category;
            }
            $locked->update($updates);

            foreach ($entries as $entry) {
                $entryUpdates = [];
                if ($descriptionChanged && isset($entryReplacements[(string) $entry->description])) {
                    $entryUpdates['description'] = $entryReplacements[(string) $entry->description];
                }
                if ($dateChanged && $entry->source_type === 'company_expense') {
                    $current = $entry->entry_date instanceof \DateTimeInterface
                        ? $entry->entry_date->format('Y-m-d')
                        : substr((string) $entry->entry_date, 0, 10);
                    if ($current !== $expenseDate) {
                        $entryUpdates['entry_date'] = $expenseDate;
                    }
                }
                if (isset($depreciationDates[$entry->id])) {
                    $entryUpdates['entry_date'] = $depreciationDates[$entry->id];
                }
                if ($entryUpdates !== []) {
                    $entry->update($entryUpdates);
                }
            }

            if ($descriptionChanged) {
                foreach ($lines as $line) {
                    $entry = $entriesById->get($line->journal_entry_id);
                    if (! $entry || in_array($entry->source_type, $memoSkip, true)) {
                        continue;
                    }
                    $memo = (string) ($line->memo ?? '');
                    if (! isset($memoReplacements[$memo])) {
                        continue;
                    }
                    if ($memo === (string) $locked->funded_by && $line->side !== 'debit') {
                        continue;
                    }
                    $line->update(['memo' => $memoReplacements[$memo]]);
                }
            }

            if ($categoryChanged) {
                self::ensureChartForUserId($userId);
                $posted = self::expenseJournalLines(
                    (float) $locked->amount,
                    (float) $locked->vat_amount,
                    (bool) $locked->is_reverse_charge,
                    (string) $locked->funded_by,
                    $category,
                    $description
                );
                foreach ($entries as $entry) {
                    if ($entry->source_type === 'company_expense') {
                        self::replaceJournalLines($userId, $entry, $posted);
                    } elseif ($entry->source_type === 'company_expense_reversal') {
                        self::replaceJournalLines($userId, $entry, self::swapSides($posted));
                    }
                }
            }
        });
    }

    /**
     * Replace one journal's lines. A bank match on a line whose side and amount
     * stay the same is kept, including the statement line that points at it.
     *
     * @param  list<array{account_code: string, side: string, amount: float|int|string, memo?: ?string}>  $lines
     */
    private static function replaceJournalLines(int $userId, CompanyJournalEntry $entry, array $lines): void
    {
        $existing = CompanyJournalLine::where('user_id', $userId)
            ->where('journal_entry_id', $entry->id)
            ->lockForUpdate()
            ->get();

        $bankByKey = [];
        foreach ($existing as $line) {
            if ($line->bank_statement_line_id === null) {
                continue;
            }
            $key = $line->side.'|'.number_format((float) $line->amount, 2, '.', '');
            $bankByKey[$key][] = (int) $line->bank_statement_line_id;
        }

        CompanyJournalLine::where('user_id', $userId)
            ->where('journal_entry_id', $entry->id)
            ->delete();

        foreach ($lines as $line) {
            $amount = round((float) $line['amount'], 2);
            if ($amount <= 0) {
                continue;
            }
            $side = (string) $line['side'];
            $key = $side.'|'.number_format($amount, 2, '.', '');
            $bankId = null;
            if (! empty($bankByKey[$key])) {
                $bankId = array_shift($bankByKey[$key]);
            }
            $created = CompanyJournalLine::create([
                'user_id' => $userId,
                'journal_entry_id' => $entry->id,
                'gl_account_id' => self::account($userId, (string) $line['account_code'])->id,
                'side' => $side,
                'amount' => $amount,
                'memo' => $line['memo'] ?? null,
                'bank_statement_line_id' => $bankId,
            ]);
            if ($bankId) {
                CompanyBankStatementLine::where('user_id', $userId)
                    ->where('id', $bankId)
                    ->update([
                        'matched_journal_line_id' => $created->id,
                        'status' => 'matched',
                    ]);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function expenseEntryNarrativeMap(string $from, string $to): array
    {
        $prefixes = [
            'Expense: ',
            'Expense (reverse charge): ',
            'Computer wear and tear: ',
            'Director refund: ',
            'Reversal of expense: ',
            'Reversal of director refund: ',
            'Reversal of computer wear and tear: ',
            'Reversal of supplier payment: ',
        ];
        $map = [];
        foreach ($prefixes as $prefix) {
            $map[$prefix.$from] = $prefix.$to;
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    private static function expenseMemoNarrativeMap(string $from, string $to): array
    {
        return [
            $from => $to,
            'Reverse charge: '.$from => 'Reverse charge: '.$to,
        ];
    }
}
