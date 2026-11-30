<?php

namespace App\Models;

use App\Support\CompanyBooks;
use App\Support\CompanyComputerAllowance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyExpense extends Model
{
    public const CATEGORIES = [
        'software' => 'Software & subscriptions',
        'computer' => 'Computer equipment',
        'professional' => 'Professional fees',
        'marketing' => 'Marketing & websites',
        'office' => 'Office & admin',
        'bank' => 'Bank & formation',
        'travel' => 'Travel',
        'meals' => 'Meals',
        'general' => 'General / other',
    ];

    /** Standard Maltese VAT rate used for reverse-charge self-assessment. */
    public const REVERSE_CHARGE_RATE = 0.18;

    /**
     * Tenth Schedule item 3 blocks input VAT on client hospitality and on
     * entertainment of employees and officers. The VAT stays in the cost.
     */
    public static function blocksInputVat(string $category): bool
    {
        return $category === 'meals';
    }

    protected $fillable = [
        'user_id',
        'company_supplier_id',
        'company_expense_payment_id',
        'expense_date',
        'category',
        'description',
        'supplier_invoice_number',
        'amount',
        'vat_amount',
        'is_reverse_charge',
        'funded_by',
        'director_refunded_at',
        'refund_reference',
        'receipt_path',
        'is_pre_incorporation',
        'reversed_at',
        'reversal_note',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'director_refunded_at' => 'date',
            'reversed_at' => 'date',
            'amount' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'is_pre_incorporation' => 'boolean',
            'is_reverse_charge' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(CompanySupplier::class, 'company_supplier_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(CompanyExpensePayment::class, 'company_expense_payment_id');
    }

    /**
     * Cash paid to the supplier (reverse charge: net only — no VAT remitted to supplier).
     */
    public function cashTotal(): float
    {
        if ($this->is_reverse_charge) {
            return round((float) $this->amount, 2);
        }

        return round((float) $this->amount + (float) $this->vat_amount, 2);
    }

    /**
     * @deprecated Prefer cashTotal(); kept for existing call sites.
     */
    public function totalWithVat(): float
    {
        return $this->cashTotal();
    }

    /** Self-assessed output/input VAT on reverse-charge purchases (else 0). */
    public function reverseChargeVat(): float
    {
        if (! $this->is_reverse_charge) {
            return 0.0;
        }

        return round((float) $this->vat_amount, 2);
    }

    public static function reverseChargeVatOn(float $net): float
    {
        return round(max(0, $net) * self::REVERSE_CHARGE_RATE, 2);
    }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    public function isOwedToDirector(): bool
    {
        return ! $this->isReversed()
            && $this->funded_by === 'director'
            && $this->director_refunded_at === null;
    }

    /** Supplier invoice logged, company bank not yet charged. */
    public function isAwaitingSupplierPayment(): bool
    {
        return ! $this->isReversed()
            && $this->funded_by === 'payable'
            && $this->company_expense_payment_id === null;
    }

    /**
     * @return list<array{index: int, date: string, amount: float}>
     */
    public function computerWearAndTear(): array
    {
        if ($this->category !== 'computer') {
            return [];
        }

        $date = $this->expense_date instanceof \DateTimeInterface
            ? $this->expense_date->format('Y-m-d')
            : (string) $this->expense_date;

        return CompanyComputerAllowance::slices(
            (float) $this->amount,
            $date,
            CompanyBooks::FIRST_PERIOD_END
        );
    }

    public function fundingLabel(): string
    {
        return match ($this->funded_by) {
            'director' => 'Director-funded',
            'payable' => $this->company_expense_payment_id ? 'Paid to supplier' : 'Waiting for payment',
            default => 'Company-paid',
        };
    }
}
