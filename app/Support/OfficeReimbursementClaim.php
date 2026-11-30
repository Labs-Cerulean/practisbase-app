<?php

namespace App\Support;

use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanyProfile;
use App\Models\CompanySupplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cerulean Labs Limited home-office reimbursement, August–November 2026.
 * The lines, dates, and amounts are the ones printed on that sheet and its bills.
 * Input VAT is 0%. The company reimburses the 20% business share, not the household gross.
 */
class OfficeReimbursementClaim
{
    public const REFERENCE = "Reimbursement \u{2013} Office Utilities Aug\u{2013}Nov 2026";

    public const BUSINESS_USE_PERCENT = 20.0;

    public const GROSS_TOTAL = 374.28;

    public const REIMBURSABLE_TOTAL = 74.86;

    /**
     * @return list<array{label: string, gross: float, reimbursable: float}>
     */
    public static function summaries(): array
    {
        return [
            ['label' => 'ARMS (Water & Electricity)', 'gross' => 178.74, 'reimbursable' => 35.75],
            ['label' => 'Internet (GO)', 'gross' => 115.54, 'reimbursable' => 23.11],
            ['label' => 'Mobile Phone (GO Mobile)', 'gross' => 80.00, 'reimbursable' => 16.00],
        ];
    }

    /**
     * Nine bill lines. GO dates are the dates on the attached bills. ARMS is 15 October 2026,
     * which is also the date on the utilities log. The reimbursable amount is 20% of the gross bill.
     *
     * @return list<array{
     *   expense_date: string,
     *   supplier: string,
     *   supplier_vat: ?string,
     *   description: string,
     *   invoice_number: string,
     *   gross: float,
     *   reimbursable: float,
     *   note: ?string
     * }>
     */
    public static function lines(): array
    {
        return [
            self::line('2026-08-01', 'GO plc', 'MT12826209', 'GO plc — Internet (Acc: 41117188)', '103054668', 26.99, 5.40, null),
            self::line('2026-08-02', 'GO plc', 'MT12826209', 'GO plc — Mobile (79525511)', 'AT0738893', 20.00, 4.00, null),
            self::line('2026-09-01', 'GO plc', 'MT12826209', 'GO plc — Internet (Acc: 41117188)', '103573184', 26.99, 5.40, null),
            self::line('2026-09-02', 'GO plc', 'MT12826209', 'GO plc — Mobile (79525511)', 'AT0742935', 20.00, 4.00, null),
            self::line('2026-10-15', 'ARMS Ltd', null, 'ARMS Ltd (Water & Electricity)', '44224956', 178.74, 35.75, 'End of July to End of September'),
            self::line('2026-10-01', 'GO plc', 'MT12826209', 'GO plc — Internet (Acc: 41117188)', '104102900', 29.57, 5.91, null),
            self::line('2026-10-02', 'GO plc', 'MT12826209', 'GO plc — Mobile (79525511)', 'AT0746805', 20.00, 4.00, null),
            self::line('2026-11-01', 'GO plc', 'MT12826209', 'GO plc — Internet (Acc: 41117188)', '104636088', 31.99, 6.40, null),
            self::line('2026-11-02', 'GO plc', 'MT12826209', 'GO plc — Mobile (79525511)', 'AT0750676', 20.00, 4.00, null),
        ];
    }

    public static function bookedDescription(array $line): string
    {
        $text = $line['description'].'. Bill €'.number_format((float) $line['gross'], 2, '.', '').' at 20% business use';
        if (filled($line['note'] ?? null)) {
            $text .= '. '.$line['note'];
        }

        return $text;
    }

    public static function matchesSheet(string $text): bool
    {
        $haystack = mb_strtolower($text);
        foreach ([
            'home office expense reimbursement',
            '74.86',
            '44224956',
            '103054668',
            '104636088',
            'at0738893',
            'cerulean',
        ] as $needle) {
            if (! str_contains($haystack, $needle)) {
                return false;
            }
        }

        return true;
    }

    public static function post(int $userId, string $paidOn, ?string $receiptPath): CompanyExpensePayment
    {
        self::assertWritable($userId, $paidOn);

        return DB::transaction(function () use ($userId, $paidOn, $receiptPath) {
            self::assertWritable($userId, $paidOn);
            CompanyLedger::ensureChartForUserId($userId);

            $profile = CompanyProfile::where('user_id', $userId)->first();
            $periodStart = $profile && $profile->first_period_start
                ? $profile->first_period_start->format('Y-m-d')
                : CompanyBooks::INCORPORATION_DATE;

            $suppliers = [];
            $ids = [];
            foreach (self::lines() as $line) {
                $key = mb_strtolower($line['supplier']);
                if (! isset($suppliers[$key])) {
                    $suppliers[$key] = CompanySupplier::resolveForUser($userId, $line['supplier'], [
                        'vat_number' => $line['supplier_vat'],
                        'country' => 'Malta',
                        'default_category' => 'office',
                    ]);
                }

                $expense = CompanyExpense::create([
                    'user_id' => $userId,
                    'company_supplier_id' => $suppliers[$key]->id,
                    'expense_date' => $line['expense_date'],
                    'category' => 'office',
                    'description' => self::bookedDescription($line),
                    'supplier_invoice_number' => $line['invoice_number'],
                    'amount' => $line['reimbursable'],
                    'vat_amount' => 0,
                    'is_reverse_charge' => false,
                    'funded_by' => 'director',
                    'receipt_path' => $receiptPath,
                    'is_pre_incorporation' => $line['expense_date'] < $periodStart,
                ]);
                CompanyLedger::postExpense($expense);
                $ids[] = $expense->id;
            }

            $locked = CompanyExpense::where('user_id', $userId)
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get();
            $total = CompanyExpensePayment::cashTotal($locked);
            if (round($total, 2) !== self::REIMBURSABLE_TOTAL) {
                throw ValidationException::withMessages([
                    'paid_on' => 'The reimbursement lines do not add up to €'.number_format(self::REIMBURSABLE_TOTAL, 2).'.',
                ]);
            }

            $payment = CompanyExpensePayment::create([
                'user_id' => $userId,
                'paid_on' => $paidOn,
                'reference' => self::REFERENCE,
                'amount' => $total,
                'proof_path' => null,
                'kind' => CompanyExpensePayment::KIND_DIRECTOR,
            ]);

            CompanyExpense::where('user_id', $userId)
                ->whereIn('id', $ids)
                ->update([
                    'company_expense_payment_id' => $payment->id,
                    'director_refunded_at' => $paidOn,
                    'refund_reference' => self::REFERENCE,
                ]);

            CompanyLedger::postDirectorRefundBatch(
                $userId,
                $paidOn,
                $total,
                self::REFERENCE,
                $payment->id,
                $locked->count()
            );

            return $payment;
        });
    }

    public static function assertWritable(int $userId, string $paidOn): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn)) {
            throw ValidationException::withMessages([
                'paid_on' => 'Enter the reimbursement date.',
            ]);
        }

        $today = now()->toDateString();
        if ($paidOn > $today) {
            throw ValidationException::withMessages([
                'paid_on' => 'The reimbursement date cannot be in the future.',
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

        $dates = [$paidOn];
        foreach (self::lines() as $line) {
            if ($line['expense_date'] > $today) {
                throw ValidationException::withMessages([
                    'paid_on' => 'A bill on this sheet is dated '.$line['expense_date'].', which is still in the future.',
                ]);
            }
            if ($paidOn < $line['expense_date']) {
                throw ValidationException::withMessages([
                    'paid_on' => 'The reimbursement cannot be earlier than '.$line['expense_date'].' ('.$line['description'].').',
                ]);
            }
            $dates[] = $line['expense_date'];
        }

        CompanyCorrectionGuard::assertDatesMutable($userId, $dates);

        $numbers = array_map(fn (array $line) => mb_strtolower($line['invoice_number']), self::lines());
        $placeholders = implode(',', array_fill(0, count($numbers), '?'));
        $duplicate = CompanyExpense::where('user_id', $userId)
            ->whereNull('reversed_at')
            ->whereRaw('lower(supplier_invoice_number) in ('.$placeholders.')', $numbers)
            ->value('supplier_invoice_number');
        if ($duplicate) {
            throw ValidationException::withMessages([
                'receipt' => 'Invoice '.$duplicate.' is already on your books.',
            ]);
        }
    }

    /**
     * @return array{
     *   expense_date: string,
     *   supplier: string,
     *   supplier_vat: ?string,
     *   description: string,
     *   invoice_number: string,
     *   gross: float,
     *   reimbursable: float,
     *   note: ?string
     * }
     */
    private static function line(
        string $date,
        string $supplier,
        ?string $supplierVat,
        string $description,
        string $invoiceNumber,
        float $gross,
        float $reimbursable,
        ?string $note
    ): array {
        return [
            'expense_date' => $date,
            'supplier' => $supplier,
            'supplier_vat' => $supplierVat,
            'description' => $description,
            'invoice_number' => $invoiceNumber,
            'gross' => $gross,
            'reimbursable' => $reimbursable,
            'note' => $note,
        ];
    }
}
