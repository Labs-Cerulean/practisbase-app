<?php

namespace App\Support;

use App\Models\Client;
use App\Models\CompanyClient;
use App\Models\CompanyInvoice;
use App\Models\CompanyPayment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cheque number and the shared key for one receipt spread across several documents.
 * A new cheque stores the number. A historical join leaves the number blank.
 */
class ChequeReceipt
{
    public const RETAINED = 'retained';

    public const NOT_RETAINED = 'not_retained';

    public const MARK = 'Cheque number not retained';

    public const SQL_FILE = 'database/manual/cheque_receipt_postgresql.sql';

    public static function ready(string $table): bool
    {
        return Schema::hasColumns($table, ['cheque_number', 'cheque_number_status', 'receipt_key']);
    }

    public static function missingMessage(): string
    {
        return 'Cheque numbers are not on this database yet. Run '.self::SQL_FILE.' on the live database, then try again.';
    }

    /**
     * @return array{method: string, reference: ?string, cheque_number: ?string, cheque_number_status: ?string, receipt_key: string}
     */
    public static function prepareNew(string $table, string $method, ?string $reference, ?string $chequeNumber): array
    {
        $reference = filled($reference) ? trim($reference) : null;
        $chequeNumber = filled($chequeNumber) ? trim($chequeNumber) : null;
        $status = null;

        if ($method === 'cheque') {
            if (! self::ready($table)) {
                throw ValidationException::withMessages([
                    'cheque_number' => self::missingMessage(),
                ]);
            }
            if ($chequeNumber === null || $chequeNumber === '') {
                throw ValidationException::withMessages([
                    'cheque_number' => 'A new cheque asks for the number.',
                ]);
            }
            if (mb_strlen($chequeNumber) > 40) {
                throw ValidationException::withMessages([
                    'cheque_number' => 'A cheque number is at most 40 characters.',
                ]);
            }
            $status = self::RETAINED;
        }

        return [
            'method' => $method,
            'reference' => $reference,
            'cheque_number' => $status === self::RETAINED ? $chequeNumber : null,
            'cheque_number_status' => $status,
            'receipt_key' => (string) Str::uuid(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function sliceAttributes(
        string $table,
        string $method,
        ?string $reference,
        ?string $chequeNumber,
        ?string $status,
        string $receiptKey,
    ): array {
        $attributes = [
            'payment_method' => $method,
            'notes' => self::receiptNote($method, $reference, $chequeNumber, $status),
        ];

        if (! self::ready($table)) {
            return $attributes;
        }

        return $attributes + [
            'cheque_number' => $status === self::RETAINED ? $chequeNumber : null,
            'cheque_number_status' => $status,
            'receipt_key' => $receiptKey,
        ];
    }

    /**
     * Fields that must stay with cash when a proforma converts and the row is split.
     *
     * @return array<string, mixed>
     */
    public static function carry(string $table, object $payment): array
    {
        if (! self::ready($table)) {
            return [];
        }

        return [
            'cheque_number' => $payment->cheque_number,
            'cheque_number_status' => $payment->cheque_number_status,
            'receipt_key' => $payment->receipt_key,
        ];
    }

    public static function receiptNote(string $method, ?string $reference, ?string $chequeNumber, ?string $status): string
    {
        $note = 'Client receipt';
        if ($method === 'bank_transfer') {
            $note .= ' · bank transfer';
        } elseif ($method === 'cheque' && $status === self::RETAINED && filled($chequeNumber)) {
            $note .= ' · cheque '.$chequeNumber;
        } elseif ($method === 'cheque' && $status === self::NOT_RETAINED) {
            $note .= ' · '.self::MARK;
        } elseif ($method === 'stripe') {
            $note .= ' · stripe';
        } elseif ($method === 'other') {
            $note .= ' · other';
        }
        if (filled($reference)) {
            $note .= ' · '.$reference;
        }

        return $note;
    }

    public static function markNote(?string $existing): string
    {
        $existing = trim((string) $existing);
        if ($existing === '') {
            return self::MARK;
        }
        if (str_contains($existing, self::MARK)) {
            return $existing;
        }

        return $existing.' · '.self::MARK;
    }

    /**
     * @param  Collection<int, mixed>  $documents
     * @return array{ready: bool, payments: list<array{id: int, label: string, date: string, amount: float, locked: bool}>}
     */
    public static function listJoinable(Collection $documents, int $userId, string $table, callable $number, callable $isLocked): array
    {
        if (! self::ready($table)) {
            return ['ready' => false, 'payments' => []];
        }

        $payments = [];
        foreach ($documents as $doc) {
            $rows = $doc->relationLoaded('payments') ? $doc->payments : $doc->payments()->get();
            foreach ($rows as $payment) {
                if ((int) $payment->user_id !== $userId || $payment->is_transfer) {
                    continue;
                }
                if ((float) $payment->amount <= 0.009 || filled($payment->cheque_number_status)) {
                    continue;
                }
                $date = $payment->payment_date instanceof \DateTimeInterface
                    ? $payment->payment_date->format('Y-m-d')
                    : (string) $payment->payment_date;
                $payments[] = [
                    'id' => (int) $payment->id,
                    'label' => (string) $number($doc),
                    'date' => $date,
                    'amount' => round((float) $payment->amount, 2),
                    'locked' => (bool) $isLocked($date),
                ];
            }
        }

        usort($payments, fn (array $a, array $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return ['ready' => true, 'payments' => $payments];
    }

    /**
     * @param  list<int|string>  $rawIds
     * @return array{count: int, total: float, receipt_key: string, message: string}
     */
    public static function joinPractice(User $user, Client $client, array $rawIds): array
    {
        if ((int) $client->user_id !== (int) $user->id) {
            abort(404);
        }

        self::requireReady('payments');
        $ids = self::ids($rawIds);

        return DB::transaction(function () use ($user, $client, $ids) {
            $payments = self::lockOwned(Payment::class, $user->id, $ids);
            $documents = Invoice::where('user_id', $user->id)
                ->whereIn('id', $payments->pluck('invoice_id'))
                ->get()
                ->keyBy('id');

            foreach ($payments as $payment) {
                $document = $documents->get($payment->invoice_id);
                if (! $document || (int) $document->client_id !== (int) $client->id) {
                    abort(404);
                }
                self::assertClientCash($payment);
                self::assertNotAlreadyCheque($payment);
                $date = $payment->payment_date->format('Y-m-d');
                if ($error = FiscalYearGuard::ensureOpen($user->id, FiscalYearGuard::yearFromDate($date))) {
                    throw ValidationException::withMessages(['fiscal_error' => $error]);
                }
            }

            return self::apply($payments, $user->id);
        });
    }

    /**
     * @param  list<int|string>  $rawIds
     * @return array{count: int, total: float, receipt_key: string, message: string}
     */
    public static function joinCompany(User $user, CompanyClient $client, array $rawIds): array
    {
        if ((int) $client->user_id !== (int) $user->id) {
            abort(404);
        }

        self::requireReady('company_payments');
        $ids = self::ids($rawIds);

        return DB::transaction(function () use ($user, $client, $ids) {
            $payments = self::lockOwned(CompanyPayment::class, $user->id, $ids);
            $documents = CompanyInvoice::where('user_id', $user->id)
                ->whereIn('id', $payments->pluck('company_invoice_id'))
                ->get()
                ->keyBy('id');

            foreach ($payments as $payment) {
                $document = $documents->get($payment->company_invoice_id);
                if (! $document || (int) $document->company_client_id !== (int) $client->id) {
                    abort(404);
                }
                self::assertClientCash($payment);
                self::assertNotAlreadyCheque($payment);
                $date = $payment->payment_date->format('Y-m-d');
                if ($error = FiscalYearGuard::ensureOpen($user->id, FiscalYearGuard::yearFromDate($date))) {
                    throw ValidationException::withMessages(['fiscal_error' => $error]);
                }
                CompanyLedger::assertDateOpen($user->id, $date);
            }

            return self::apply($payments, $user->id);
        });
    }

    /**
     * @param  list<int|string>  $raw
     * @return list<int>
     */
    private static function ids(array $raw): array
    {
        $ids = [];
        foreach ($raw as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        if (count($ids) < 2) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Select the payments that were one cheque.',
            ]);
        }

        return $ids;
    }

    private static function requireReady(string $table): void
    {
        if (! self::ready($table)) {
            throw ValidationException::withMessages([
                'cheque_number' => self::missingMessage(),
            ]);
        }
    }

    /**
     * @param  class-string<Payment|CompanyPayment>  $class
     * @param  list<int>  $ids
     */
    private static function lockOwned(string $class, int $userId, array $ids): Collection
    {
        $payments = $class::query()
            ->where('user_id', $userId)
            ->whereIn('id', $ids)
            ->lockForUpdate()
            ->get();

        if ($payments->count() !== count($ids)) {
            abort(404);
        }

        return $payments;
    }

    private static function assertClientCash(object $payment): void
    {
        if ($payment->is_transfer || (float) $payment->amount <= 0) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Only amounts received from the client can be joined.',
            ]);
        }
    }

    private static function assertNotAlreadyCheque(object $payment): void
    {
        if (filled($payment->cheque_number_status)) {
            throw ValidationException::withMessages([
                'payment_ids' => 'Those payments are already marked as a cheque.',
            ]);
        }
    }

    /**
     * @param  Collection<int, Payment|CompanyPayment>  $payments
     * @return array{count: int, total: float, receipt_key: string, message: string}
     */
    private static function apply(Collection $payments, int $userId): array
    {
        $before = [];
        $total = 0.0;
        foreach ($payments as $payment) {
            $amount = round((float) $payment->amount, 2);
            $before[(int) $payment->id] = $amount;
            $total = round($total + $amount, 2);
        }

        $key = (string) Str::uuid();
        foreach ($payments as $payment) {
            $note = self::markNote($payment->notes);
            $payment->payment_method = 'cheque';
            $payment->cheque_number = null;
            $payment->cheque_number_status = self::NOT_RETAINED;
            $payment->receipt_key = $key;
            $payment->notes = $note;
            $payment->save();
        }

        $saved = $payments->first()->newQuery()
            ->where('user_id', $userId)
            ->whereIn('id', array_keys($before))
            ->get();

        $after = 0.0;
        foreach ($saved as $payment) {
            $amount = round((float) $payment->amount, 2);
            if (! array_key_exists((int) $payment->id, $before) || abs($amount - $before[(int) $payment->id]) > 0.001) {
                throw new \RuntimeException('Cheque join changed a payment amount.');
            }
            if ($payment->cheque_number !== null || $payment->cheque_number_status !== self::NOT_RETAINED) {
                throw new \RuntimeException('Cheque join did not keep the number blank.');
            }
            $after = round($after + $amount, 2);
        }

        if ($saved->count() !== count($before) || abs($after - $total) > 0.001) {
            throw new \RuntimeException('Cheque join changed the total.');
        }

        return [
            'count' => count($before),
            'total' => $total,
            'receipt_key' => $key,
            'message' => 'Joined '.count($before).' payments into one cheque. The number was not retained. The total is still €'.number_format($total, 2).'.',
        ];
    }
}
