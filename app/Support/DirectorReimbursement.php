<?php

namespace App\Support;

use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanyProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One director reimbursement. The PDF holds the bill detail, so the form
 * does not ask for a supplier, a category, VAT, or extra lines.
 * The amount typed is the amount the company pays the director.
 * VAT is stored at zero. The PDF is the bill detail.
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

            $profile = CompanyProfile::where('user_id', $userId)->first();
            $periodStart = $profile && $profile->first_period_start
                ? $profile->first_period_start->format('Y-m-d')
                : CompanyBooks::INCORPORATION_DATE;

            $expense = CompanyExpense::create([
                'user_id' => $userId,
                'company_supplier_id' => null,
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
}
