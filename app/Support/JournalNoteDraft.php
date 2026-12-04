<?php

namespace App\Support;

use App\Models\ClinicalEntry;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * One encrypted consult draft per doctor, patient, and slot.
 * The ciphertext uses the same vault secretbox as a saved clinical note.
 * The row is not a journal note and is never selected for the patient list.
 */
class JournalNoteDraft
{
    public const SLOT_NEW = 'new';

    public static function slotForEntry(int $entryId): string
    {
        return 'entry:'.$entryId;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function remember(int $userId, int $vaultId, int $patientId, string $key, string $slot, array $input): bool
    {
        return Cache::lock(self::lockName($userId, $patientId, $slot), 15)->block(5, function () use ($userId, $vaultId, $patientId, $key, $slot, $input) {
            if (! self::hasText($input)) {
                self::deleteSlot($userId, $patientId, $key, $slot);

                return false;
            }

            $payload = [
                'draft_slot' => $slot,
                'entry_date' => self::dateString($input['entry_date'] ?? null),
                'title' => trim((string) ($input['title'] ?? '')),
                'body' => (string) ($input['body'] ?? ''),
                'extra' => trim((string) ($input['body'] ?? '')),
                'template' => trim((string) ($input['note_template'] ?? '')),
                'fields' => self::fieldMap($input['fields'] ?? []),
            ];
            $encrypted = MedicalVaultCrypto::encrypt($payload, $key);
            $existing = self::matching($userId, $patientId, $key, $slot);

            if ($existing !== []) {
                $keep = array_shift($existing);
                $keep->vault_id = $vaultId;
                $keep->entry_date = $payload['entry_date'];
                $keep->payload_ciphertext = $encrypted['ciphertext'];
                $keep->payload_nonce = $encrypted['nonce'];
                $keep->save();
                foreach ($existing as $extra) {
                    $extra->delete();
                }

                return true;
            }

            ClinicalEntry::create([
                'user_id' => $userId,
                'vault_id' => $vaultId,
                'patient_id' => $patientId,
                'entry_type' => ClinicalEntry::JOURNAL_DRAFT,
                'entry_date' => $payload['entry_date'],
                'payload_ciphertext' => $encrypted['ciphertext'],
                'payload_nonce' => $encrypted['nonce'],
                'issued_at' => null,
                'issued_by_user_id' => null,
                'issue_code' => null,
            ]);

            return true;
        });
    }

    public static function forget(int $userId, int $patientId, string $key, string $slot): void
    {
        try {
            Cache::lock(self::lockName($userId, $patientId, $slot), 15)->block(5, function () use ($userId, $patientId, $key, $slot) {
                self::deleteSlot($userId, $patientId, $key, $slot);
            });
        } catch (LockTimeoutException) {
            self::deleteSlot($userId, $patientId, $key, $slot);
        }
    }

    /**
     * Chart compose only. Returns null when nothing is stored, or when this
     * draft already matches the saved journal note, so the chart shows that
     * note. The draft row is left in the database either way.
     *
     * @return array<string, mixed>|null
     */
    public static function present(int $userId, int $patientId, string $key, string $slot, ?ClinicalEntry $saved = null): ?array
    {
        $draft = self::open($userId, $patientId, $key, $slot);
        if ($draft === null) {
            return null;
        }

        $savedPayload = self::savedPayload($userId, $patientId, $key, $slot, $saved);
        if (is_array($savedPayload) && self::sameNote($draft, $savedPayload)) {
            return null;
        }

        return $draft;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function hasText(array $input): bool
    {
        if (trim((string) ($input['body'] ?? '')) !== '') {
            return true;
        }

        foreach (self::fieldMap($input['fields'] ?? []) as $value) {
            if ($value !== '' && $value !== '1.') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function open(int $userId, int $patientId, string $key, string $slot): ?array
    {
        $rows = self::matching($userId, $patientId, $key, $slot);
        if ($rows === []) {
            return null;
        }

        try {
            $payload = MedicalVaultCrypto::decrypt($rows[0]->payload_ciphertext, $rows[0]->payload_nonce, $key);
        } catch (\Throwable) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return list<ClinicalEntry>
     */
    private static function matching(int $userId, int $patientId, string $key, string $slot): array
    {
        $matched = [];
        $rows = ClinicalEntry::query()
            ->where('user_id', $userId)
            ->where('patient_id', $patientId)
            ->where('entry_type', ClinicalEntry::JOURNAL_DRAFT)
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            try {
                $payload = MedicalVaultCrypto::decrypt($row->payload_ciphertext, $row->payload_nonce, $key);
            } catch (\Throwable) {
                continue;
            }
            if (! is_array($payload)) {
                continue;
            }
            if ((string) ($payload['draft_slot'] ?? '') === $slot) {
                $matched[] = $row;
            }
        }

        return $matched;
    }

    private static function deleteSlot(int $userId, int $patientId, string $key, string $slot): void
    {
        foreach (self::matching($userId, $patientId, $key, $slot) as $row) {
            $row->delete();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function savedPayload(int $userId, int $patientId, string $key, string $slot, ?ClinicalEntry $saved): ?array
    {
        if ($saved === null && $slot === self::SLOT_NEW) {
            $saved = ClinicalEntry::query()
                ->where('user_id', $userId)
                ->where('patient_id', $patientId)
                ->where('entry_type', 'journal')
                ->orderByDesc('id')
                ->first();
        }

        if ($saved === null || $saved->entry_type !== 'journal') {
            return null;
        }

        try {
            $payload = MedicalVaultCrypto::decrypt($saved->payload_ciphertext, $saved->payload_nonce, $key);
        } catch (\Throwable) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $saved
     */
    private static function sameNote(array $draft, array $saved): bool
    {
        $draftFields = self::normalizeFields($draft['fields'] ?? []);
        $savedFields = self::normalizeFields($saved['fields'] ?? []);
        $draftExtra = trim((string) ($draft['extra'] ?? $draft['body'] ?? ''));
        $savedExtra = trim((string) ($saved['extra'] ?? ''));
        if ($savedExtra === '' && $savedFields === []) {
            $savedExtra = trim((string) ($saved['body'] ?? ''));
        }
        $draftTemplate = trim((string) ($draft['template'] ?? ''));
        $savedTemplate = trim((string) ($saved['template'] ?? ''));

        if ($draftExtra === '' && $draftFields === []) {
            return false;
        }

        return $draftFields === $savedFields
            && $draftExtra === $savedExtra
            && $draftTemplate === $savedTemplate;
    }

    /**
     * @return array<string, string>
     */
    private static function fieldMap(mixed $fields): array
    {
        if (! is_array($fields)) {
            return [];
        }

        $out = [];
        foreach ($fields as $name => $value) {
            if (! is_string($name) && ! is_int($name)) {
                continue;
            }
            $out[(string) $name] = trim((string) $value);
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeFields(mixed $fields): array
    {
        $out = [];
        foreach (self::fieldMap($fields) as $name => $value) {
            if ($value === '' || $value === '1.') {
                continue;
            }
            $out[$name] = $value;
        }
        ksort($out);

        return $out;
    }

    private static function dateString(mixed $value): string
    {
        $today = now()->toDateString();
        $raw = trim((string) $value);
        if ($raw === '') {
            return $today;
        }

        try {
            $parsed = Carbon::parse($raw);
        } catch (\Throwable) {
            return $today;
        }

        if ($parsed->toDateString() > $today) {
            return $today;
        }

        return $parsed->toDateString();
    }

    private static function lockName(int $userId, int $patientId, string $slot): string
    {
        return 'journal-note-draft:'.$userId.':'.$patientId.':'.$slot;
    }
}
