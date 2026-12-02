<?php

namespace App\Support;

use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanyProfile;
use App\Models\CompanySupplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One director reimbursement. The PDF holds the bill detail, so the form
 * does not ask for a supplier, a category, VAT, or extra lines.
 * The amount typed is the amount the company pays the director.
 * VAT is stored at zero. The PDF is the bill detail.
 * The company pays the director, so the row is allocated to the director
 * on the account. It is not allocated to a trade supplier.
 */
class DirectorReimbursement
{
    public const CATEGORY = 'general';

    /**
     * Same ceiling as the other company expense receipts (8MB).
     * Laravel's file rule counts kilobytes.
     */
    public const RECEIPT_MAX_KILOBYTES = 8192;

    public static function receiptMaxBytes(): int
    {
        return self::RECEIPT_MAX_KILOBYTES * 1024;
    }

    public static function receiptMaxLabel(): string
    {
        $megabytes = self::RECEIPT_MAX_KILOBYTES / 1024;

        return rtrim(rtrim(number_format($megabytes, 2, '.', ''), '0'), '.').'MB';
    }

    public static function receiptTooLargeMessage(): string
    {
        return 'The PDF is larger than '.self::receiptMaxLabel().'.';
    }

    public static function assertWritable(int $userId, string $paidOn): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn)) {
            throw ValidationException::withMessages([
                'paid_on' => 'Enter the date the company pays the director.',
            ]);
        }

        $today = now()->toDateString();
        if ($paidOn > $today) {
            throw ValidationException::withMessages([
                'paid_on' => 'The payment date cannot be in the future.',
            ]);
        }

        $profile = CompanyProfile::where('user_id', $userId)->first();
        $periodEnd = $profile && $profile->first_period_end
            ? $profile->first_period_end->format('Y-m-d')
            : CompanyBooks::FIRST_PERIOD_END;
        if ($paidOn > $periodEnd) {
            throw ValidationException::withMessages([
                'paid_on' => 'Payment date is after the first financial period end.',
            ]);
        }

        CompanyCorrectionGuard::assertDatesMutable($userId, [$paidOn]);
    }

    public static function post(int $userId, string $paidOn, string $description, float $amount, string $receiptPath): CompanyExpensePayment
    {
        $description = trim($description);
        $amount = round($amount, 2);
        if ($description === '') {
            throw ValidationException::withMessages([
                'description' => 'Enter a description.',
            ]);
        }
        if ($amount < 0.01) {
            throw ValidationException::withMessages([
                'amount' => 'Enter the amount the company pays the director.',
            ]);
        }
        if ($receiptPath === '') {
            throw ValidationException::withMessages([
                'receipt' => 'Attach the PDF.',
            ]);
        }

        self::assertWritable($userId, $paidOn);
        $reference = mb_substr($description, 0, 120);

        return DB::transaction(function () use ($userId, $paidOn, $description, $amount, $receiptPath, $reference) {
            self::assertWritable($userId, $paidOn);
            CompanyLedger::ensureChartForUserId($userId);
            $director = self::directorSupplier($userId);

            $profile = CompanyProfile::where('user_id', $userId)->first();
            $periodStart = $profile && $profile->first_period_start
                ? $profile->first_period_start->format('Y-m-d')
                : CompanyBooks::INCORPORATION_DATE;

            $expense = CompanyExpense::create([
                'user_id' => $userId,
                'company_supplier_id' => $director->id,
                'expense_date' => $paidOn,
                'category' => self::CATEGORY,
                'description' => $description,
                'supplier_invoice_number' => null,
                'amount' => $amount,
                'vat_amount' => 0,
                'is_reverse_charge' => false,
                'funded_by' => 'director',
                'receipt_path' => $receiptPath,
                'is_pre_incorporation' => $paidOn < $periodStart,
            ]);
            CompanyLedger::postExpense($expense);

            $locked = CompanyExpense::where('user_id', $userId)
                ->where('id', $expense->id)
                ->lockForUpdate()
                ->first();
            if (! $locked) {
                throw ValidationException::withMessages([
                    'amount' => 'The reimbursement could not be saved.',
                ]);
            }

            $total = CompanyExpensePayment::cashTotal([$locked]);
            $payment = CompanyExpensePayment::create([
                'user_id' => $userId,
                'paid_on' => $paidOn,
                'reference' => $reference,
                'amount' => $total,
                'proof_path' => null,
                'kind' => CompanyExpensePayment::KIND_DIRECTOR,
            ]);

            CompanyExpense::where('user_id', $userId)
                ->where('id', $expense->id)
                ->update([
                    'company_expense_payment_id' => $payment->id,
                    'director_refunded_at' => $paidOn,
                    'refund_reference' => $reference,
                ]);

            CompanyLedger::postDirectorRefundBatch(
                $userId,
                $paidOn,
                $total,
                $reference,
                $payment->id,
                1
            );

            return $payment;
        });
    }

    /**
     * The name shown on the expense instead of a missing trade supplier.
     * This is the director on the company account, with the spacing cleaned up.
     */
    public static function labelFor(?string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) $name) ?? '');
        if ($name === '') {
            return 'Director';
        }

        return mb_substr($name, 0, 255);
    }

    public static function partyName(CompanyExpense $expense, string $directorName): string
    {
        if ($expense->supplier && filled($expense->supplier->name)) {
            return (string) $expense->supplier->name;
        }
        if (self::isUnassignedReimbursement($expense)) {
            return self::labelFor($directorName);
        }

        return 'No supplier';
    }

    public static function warnsMissingSupplier(CompanyExpense $expense): bool
    {
        if ($expense->isReversed() || $expense->supplier || $expense->company_supplier_id) {
            return false;
        }

        return ! self::isUnassignedReimbursement($expense);
    }

    /**
     * A saved director reimbursement that still has no party on the row.
     * The payment relation must already be loaded. This does not query.
     */
    public static function isUnassignedReimbursement(CompanyExpense $expense): bool
    {
        if ($expense->company_supplier_id || ! self::shapeMatches($expense)) {
            return false;
        }
        if (! $expense->relationLoaded('payment') || ! $expense->payment) {
            return false;
        }

        return self::paymentMatches($expense, $expense->payment);
    }

    /**
     * Saved reimbursements with no party get the director the next time the
     * chart is read. Amount, VAT, date, and the director refund stay as they are.
     */
    public static function allocateOutstanding(int $userId, ?string $accountName = null): void
    {
        if (! self::schemaReady()) {
            return;
        }

        $expenses = CompanyExpense::where('user_id', $userId)
            ->whereNull('company_supplier_id')
            ->where('funded_by', 'director')
            ->where('category', self::CATEGORY)
            ->where('vat_amount', 0)
            ->where('is_reverse_charge', false)
            ->whereNotNull('director_refunded_at')
            ->whereNotNull('company_expense_payment_id')
            ->whereNotNull('receipt_path')
            ->whereNull('supplier_invoice_number')
            ->get();

        self::assign($userId, $expenses, $accountName);
    }

    /**
     * Same allocation for the rows already loaded on the expenses page.
     * Rows that are not reimbursements are left untouched, so a real missing
     * supplier still warns. Returns the director party when one was saved.
     *
     * @param  iterable<int, CompanyExpense>  $expenses
     */
    public static function allocateLoaded(int $userId, iterable $expenses, ?string $accountName = null): ?CompanySupplier
    {
        $pending = [];
        foreach ($expenses as $expense) {
            if ((int) $expense->user_id !== $userId || $expense->company_supplier_id) {
                continue;
            }
            if (! self::shapeMatches($expense)) {
                continue;
            }
            $pending[] = $expense;
        }
        if ($pending === []) {
            return null;
        }

        return self::assign($userId, $pending, $accountName);
    }

    /**
     * @param  iterable<int, CompanyExpense>  $expenses
     */
    private static function assign(int $userId, iterable $expenses, ?string $accountName): ?CompanySupplier
    {
        $pending = [];
        $paymentIds = [];
        foreach ($expenses as $expense) {
            if ((int) $expense->user_id !== $userId || $expense->company_supplier_id || ! self::shapeMatches($expense)) {
                continue;
            }
            $pending[] = $expense;
            if (! $expense->relationLoaded('payment')) {
                $paymentIds[] = (int) $expense->company_expense_payment_id;
            }
        }
        if ($pending === []) {
            return null;
        }

        $payments = $paymentIds === []
            ? collect()
            : CompanyExpensePayment::where('user_id', $userId)
                ->whereIn('id', array_values(array_unique($paymentIds)))
                ->get()
                ->keyBy('id');

        $writable = [];
        foreach ($pending as $expense) {
            $payment = $expense->relationLoaded('payment') && $expense->payment
                ? $expense->payment
                : $payments->get($expense->company_expense_payment_id);
            if (! $payment || (int) $payment->user_id !== $userId || ! self::paymentMatches($expense, $payment)) {
                continue;
            }
            $expense->setRelation('payment', $payment);
            if (! self::datesOpen($userId, $expense)) {
                continue;
            }
            $writable[] = $expense;
        }
        if ($writable === []) {
            return null;
        }

        $director = self::directorSupplier($userId, $accountName);
        $ids = array_map(fn (CompanyExpense $expense) => (int) $expense->id, $writable);

        CompanyExpense::where('user_id', $userId)
            ->whereIn('id', $ids)
            ->whereNull('company_supplier_id')
            ->update(['company_supplier_id' => $director->id]);

        foreach ($writable as $expense) {
            $expense->company_supplier_id = $director->id;
            $expense->setRelation('supplier', $director);
        }

        return $director;
    }

    private static function directorSupplier(int $userId, ?string $accountName = null): CompanySupplier
    {
        $label = $accountName === null
            ? self::labelFor((string) User::query()->whereKey($userId)->value('name'))
            : self::labelFor($accountName);

        $existing = CompanySupplier::where('user_id', $userId)
            ->whereRaw('lower(name) = ?', [mb_strtolower($label)])
            ->first();

        if ($existing && self::supplierCanHoldDirector($userId, $existing)) {
            return $existing;
        }

        if ($existing) {
            $label = self::directorLabelNotTaken($userId, $label);
        }

        return CompanySupplier::resolveForUser($userId, $label);
    }

    private static function supplierCanHoldDirector(int $userId, CompanySupplier $supplier): bool
    {
        if (filled($supplier->vat_number)) {
            return false;
        }

        $rows = CompanyExpense::where('user_id', $userId)
            ->where('company_supplier_id', $supplier->id)
            ->get(['id', 'user_id', 'funded_by', 'category', 'vat_amount', 'is_reverse_charge', 'director_refunded_at', 'company_expense_payment_id', 'receipt_path', 'supplier_invoice_number']);

        foreach ($rows as $row) {
            if (! self::shapeMatches($row)) {
                return false;
            }
        }

        return true;
    }

    private static function directorLabelNotTaken(int $userId, string $name): string
    {
        $candidate = mb_substr($name.' (director)', 0, 255);
        $taken = CompanySupplier::where('user_id', $userId)
            ->whereRaw('lower(name) = ?', [mb_strtolower($candidate)])
            ->exists();
        if ($taken) {
            $candidate = mb_substr($name.' — director reimbursement', 0, 255);
        }

        return $candidate;
    }

    private static function shapeMatches(CompanyExpense $expense): bool
    {
        return $expense->funded_by === 'director'
            && $expense->category === self::CATEGORY
            && ! $expense->is_reverse_charge
            && round((float) $expense->vat_amount, 2) === 0.0
            && $expense->director_refunded_at !== null
            && $expense->company_expense_payment_id !== null
            && filled($expense->receipt_path)
            && ! filled($expense->supplier_invoice_number);
    }

    private static function paymentMatches(CompanyExpense $expense, CompanyExpensePayment $payment): bool
    {
        if ((int) $payment->user_id !== (int) $expense->user_id) {
            return false;
        }
        if ($payment->kind !== CompanyExpensePayment::KIND_DIRECTOR || filled($payment->proof_path)) {
            return false;
        }
        if (round((float) $payment->amount, 2) !== $expense->cashTotal()) {
            return false;
        }

        $paidOn = self::dateString($payment->paid_on);
        $refunded = self::dateString($expense->director_refunded_at);
        if ($paidOn === '' || $paidOn !== $refunded) {
            return false;
        }

        $reference = mb_substr(trim((string) $expense->description), 0, 120);

        return (string) $payment->reference === $reference
            && (string) $expense->refund_reference === (string) $payment->reference;
    }

    private static function datesOpen(int $userId, CompanyExpense $expense): bool
    {
        $dates = array_filter([
            self::dateString($expense->expense_date),
            self::dateString($expense->director_refunded_at),
        ]);

        if (CatalogColumns::hasTable('fiscal_years') && FiscalYearGuard::ensureOpenForDates($userId, $dates) !== null) {
            return false;
        }

        if (! CatalogColumns::hasTable('company_books_locks')) {
            return true;
        }

        foreach ($dates as $date) {
            try {
                CompanyLedger::assertDateOpen($userId, $date);
            } catch (ValidationException) {
                return false;
            }
        }

        return true;
    }

    private static function dateString(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $value = substr((string) $value, 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
    }

    /**
     * The chart runs this before every company page, so the columns are read
     * in one catalog query rather than one query per table and column.
     */
    private static function schemaReady(): bool
    {
        CatalogColumns::load([
            'company_expenses',
            'company_suppliers',
            'company_expense_payments',
            'fiscal_years',
            'company_books_locks',
        ]);

        if (! CatalogColumns::hasTable('company_suppliers')) {
            return false;
        }

        foreach (['company_supplier_id', 'funded_by', 'company_expense_payment_id', 'director_refunded_at', 'receipt_path', 'supplier_invoice_number'] as $column) {
            if (! CatalogColumns::hasColumn('company_expenses', $column)) {
                return false;
            }
        }

        return CatalogColumns::hasColumn('company_expense_payments', 'kind')
            && CatalogColumns::hasColumn('company_expense_payments', 'proof_path');
    }
}
