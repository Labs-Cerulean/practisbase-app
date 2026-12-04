<?php

namespace App\Http\Controllers\Pro\Medical;

use App\Http\Controllers\Controller;
use App\Models\ClinicalAttachment;
use App\Models\ClinicalEntry;
use App\Models\MedicalVault;
use App\Models\Patient;
use App\Models\PrescriptionCatalogItem;
use App\Models\User;
use App\Support\ClinicalNoteTemplates;
use App\Support\IssueCode;
use App\Support\JournalNoteDraft;
use App\Support\MedicalVaultCrypto;
use App\Support\TenantStorage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClinicalEntryController extends Controller
{
    public function create(Patient $patient, Request $request)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this patient before adding a note or document.']);
        }

        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        if (! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $patientPayload = MedicalVaultCrypto::decrypt($patient->payload_ciphertext, $patient->payload_nonce, $key);
        $defaultType = $request->query('type');
        if (! is_string($defaultType) || ! array_key_exists($defaultType, ClinicalEntry::TYPES)) {
            $defaultType = 'journal';
        }

        if ($defaultType === 'journal') {
            return redirect('/pro/medical/patients/'.$patient->id.'#compose-note');
        }

        if (in_array($defaultType, ClinicalEntry::STAMPABLE_TYPES, true) && ! $user->hasDocumentStamp()) {
            if (! $user->canAccessDocumentStamper()) {
                return redirect('/pro/medical/patients/'.$patient->id)
                    ->withErrors(['stamp' => 'Create a stamp under Documents / Stamper before issuing clinical documents.']);
            }

            $return = '/pro/medical/patients/'.$patient->id.'/entries/create?type='.$defaultType;

            return redirect('/stamper/stamps/create?'.http_build_query([
                'setup' => 'clinical',
                'return' => $return,
            ]))->with('success', 'Set up your clinical stamp first — it prints on prescriptions, referrals, and certificates.');
        }

        $catalogue = ClinicalNoteTemplates::catalogueForUser($user);
        $defaultTemplate = ClinicalNoteTemplates::normalizeForUser(
            $user,
            old('note_template', $user->clinical_note_template ?? ClinicalNoteTemplates::GENERAL)
        );

        return view('pro.medical.entries-create', [
            'patient' => $patient,
            'patientPayload' => $patientPayload,
            'types' => ClinicalEntry::TYPES,
            'certificateKinds' => ClinicalEntry::CERTIFICATE_KINDS,
            'defaultType' => old('entry_type', $defaultType),
            'noteTemplate' => $defaultTemplate,
            'templateCatalogue' => $catalogue,
        ]);
    }

    public function store(Request $request, Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this patient before adding a note or document.']);
        }

        $vault = MedicalVault::activeForUser($user->id);
        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));

        if (! $vault || ! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $validated = $this->validateEntryPayload($request, $user);

        if (in_array($validated['entry_type'], ClinicalEntry::STAMPABLE_TYPES, true) && ! $user->hasDocumentStamp()) {
            if (! $user->canAccessDocumentStamper()) {
                return back()->withErrors(['entry_type' => 'Create a stamp before saving this document.'])->withInput();
            }

            $return = '/pro/medical/patients/'.$patient->id.'/entries/create?type='.$validated['entry_type'];

            return redirect('/stamper/stamps/create?'.http_build_query([
                'setup' => 'clinical',
                'return' => $return,
            ]))->with('success', 'Set up your clinical stamp first — then save the document.');
        }

        $payload = $this->buildEncryptedPayload($validated);

        try {
            return Cache::lock('entry-store:'.$patient->id, 20)->block(8, function () use ($request, $user, $vault, $key, $patient, $validated, $payload) {
                $duplicate = $this->recentDuplicateEntry($patient, $key, $validated['entry_type'], $payload);
                if ($duplicate) {
                    if ($validated['entry_type'] === 'journal') {
                        JournalNoteDraft::forget($user->id, $patient->id, $key, JournalNoteDraft::SLOT_NEW);
                    }

                    return redirect('/pro/medical/patients/'.$patient->id.'#tab-'.$validated['entry_type'])
                        ->with('success', 'That entry was just saved. A second copy was not created.')
                        ->with('clear_note_draft', $validated['entry_type'] === 'journal' ? $user->id.'-'.$patient->id.'-new' : null);
                }

                $encrypted = MedicalVaultCrypto::encrypt($payload, $key);

                $entry = ClinicalEntry::create([
                    'user_id' => $user->id,
                    'vault_id' => $vault->id,
                    'patient_id' => $patient->id,
                    'entry_type' => $validated['entry_type'],
                    'entry_date' => $validated['entry_date'],
                    'payload_ciphertext' => $encrypted['ciphertext'],
                    'payload_nonce' => $encrypted['nonce'],
                    'issued_at' => null,
                    'issued_by_user_id' => null,
                    'issue_code' => null,
                ]);

                if ($validated['entry_type'] === 'journal') {
                    JournalNoteDraft::forget($user->id, $patient->id, $key, JournalNoteDraft::SLOT_NEW);
                }

                if ($request->hasFile('attachment')) {
                    $this->storeAttachmentFile($request, $user->id, $vault->id, $patient->id, $entry->id, $key);
                }

                if ($validated['entry_type'] === 'prescription' && ! empty($validated['medicines'])) {
                    PrescriptionCatalogItem::rememberForUser($user->id, $validated['medicines']);
                }

                if ($request->boolean('issue_now') && $entry->isStampable()) {
                    return $this->stampAndRedirect($patient, $entry, $user);
                }

                $msg = in_array($validated['entry_type'], ClinicalEntry::STAMPABLE_TYPES, true)
                    ? 'Draft '.(ClinicalEntry::TYPES[$validated['entry_type']] ?? 'document').' saved.'
                    : 'Patient note saved.';

                return redirect('/pro/medical/patients/'.$patient->id.'#tab-'.$validated['entry_type'])
                    ->with('success', $msg)
                    ->with('clear_note_draft', $validated['entry_type'] === 'journal' ? $user->id.'-'.$patient->id.'-new' : null);
            });
        } catch (LockTimeoutException) {
            return back()->withErrors([
                'body' => 'A save is already in progress. Check this patient before trying again.',
            ])->withInput();
        }
    }

    public function archive(Patient $patient, ClinicalEntry $entry)
    {
        $user = Auth::user();
        $this->assertOwned($user->id, $patient, $entry);

        $tab = $entry->entry_type;

        if ($entry->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id.'#tab-'.$tab)
                ->with('success', 'That entry is already archived.');
        }

        $entry->archived_at = now();
        $entry->save();

        return redirect('/pro/medical/patients/'.$patient->id.'#tab-'.$tab)
            ->with('success', 'Archived. Restore it from the Archived section on this tab.');
    }

    public function restore(Patient $patient, ClinicalEntry $entry)
    {
        $user = Auth::user();
        $this->assertOwned($user->id, $patient, $entry);

        $tab = $entry->entry_type;

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore the patient first. Then you can restore individual notes.']);
        }

        if (! $entry->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id.'#tab-'.$tab)
                ->with('success', 'That entry is already active.');
        }

        $entry->archived_at = null;
        $entry->save();

        return redirect('/pro/medical/patients/'.$patient->id.'#entry-'.$entry->id)
            ->with('success', 'Entry restored.');
    }

    public function edit(Patient $patient, ClinicalEntry $entry)
    {
        $user = Auth::user();
        $this->assertOwned($user->id, $patient, $entry);

        if ($patient->isArchived() || $entry->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this before editing.']);
        }

        if (! $entry->isEditable()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['entry' => 'This document was stamped and issued. It can no longer be edited.']);
        }

        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        if (! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $payload = MedicalVaultCrypto::decrypt($entry->payload_ciphertext, $entry->payload_nonce, $key);
        $patientPayload = MedicalVaultCrypto::decrypt($patient->payload_ciphertext, $patient->payload_nonce, $key);

        $journalDraftStored = false;
        $journalDraftDate = null;
        if ($entry->entry_type === 'journal' && ! session()->has('errors')) {
            $draft = JournalNoteDraft::present(
                $user->id,
                $patient->id,
                $key,
                JournalNoteDraft::slotForEntry($entry->id),
                $entry
            );
            if (is_array($draft)) {
                $journalDraftStored = true;
                $payload['fields'] = is_array($draft['fields'] ?? null) ? $draft['fields'] : [];
                $payload['extra'] = (string) ($draft['extra'] ?? $draft['body'] ?? '');
                if (trim((string) ($draft['template'] ?? '')) !== '') {
                    $payload['template'] = $draft['template'];
                }
                $journalDraftDate = $draft['entry_date'] ?? null;
            }
        }

        $payloadTemplate = (string) ($payload['template'] ?? '');
        $noteTemplate = old('note_template');
        if ($noteTemplate === null) {
            $noteTemplate = $payloadTemplate !== ''
                ? $payloadTemplate
                : ClinicalNoteTemplates::normalizeForUser($user, $user->clinical_note_template ?? null);
        }

        $catalogue = ClinicalNoteTemplates::catalogueForUserIncluding($payloadTemplate, $user);

        return view('pro.medical.entries-edit', [
            'patient' => $patient,
            'patientPayload' => $patientPayload,
            'entry' => $entry,
            'payload' => $payload,
            'types' => ClinicalEntry::TYPES,
            'certificateKinds' => ClinicalEntry::CERTIFICATE_KINDS,
            'noteTemplate' => $noteTemplate,
            'fieldValues' => is_array($payload['fields'] ?? null) ? $payload['fields'] : [],
            'templateCatalogue' => $catalogue,
            'journalDraftStored' => $journalDraftStored,
            'journalDraftDate' => $journalDraftDate,
        ]);
    }

    public function storeJournalDraft(Request $request, Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return response()->json([
                'ok' => false,
                'stored' => false,
                'message' => 'Restore this patient before keeping a draft.',
            ], 422);
        }

        $vault = MedicalVault::activeForUser($user->id);
        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        if (! $vault || ! $key) {
            return response()->json([
                'ok' => false,
                'stored' => false,
                'message' => 'Vault is locked.',
            ], 423);
        }

        $slot = (string) $request->input('slot', JournalNoteDraft::SLOT_NEW);
        if (! $this->draftSlotAllowed($user->id, $patient->id, $slot)) {
            abort(404);
        }

        if ($request->input('entry_date') === '') {
            $request->merge(['entry_date' => null]);
        }

        $validated = $request->validate([
            'entry_date' => 'nullable|date|before_or_equal:today',
            'title' => 'nullable|string|max:255',
            'body' => 'nullable|string|max:20000',
            'note_template' => 'nullable|string|max:64',
            'fields' => 'nullable|array|max:80',
            'fields.*' => 'nullable|string|max:10000',
        ]);

        try {
            $stored = JournalNoteDraft::remember(
                $user->id,
                $vault->id,
                $patient->id,
                $key,
                $slot,
                $validated
            );
        } catch (LockTimeoutException) {
            return response()->json(['ok' => false, 'stored' => false], 409);
        }

        return response()->json(['ok' => true, 'stored' => $stored]);
    }

    private function draftSlotAllowed(int $userId, int $patientId, string $slot): bool
    {
        if ($slot === JournalNoteDraft::SLOT_NEW) {
            return true;
        }

        if (! preg_match('/^entry:(\d+)$/', $slot, $match)) {
            return false;
        }

        return ClinicalEntry::query()
            ->where('user_id', $userId)
            ->where('patient_id', $patientId)
            ->where('id', (int) $match[1])
            ->where('entry_type', 'journal')
            ->exists();
    }

    public function update(Request $request, Patient $patient, ClinicalEntry $entry)
    {
        $user = Auth::user();
        $this->assertOwned($user->id, $patient, $entry);

        if ($patient->isArchived() || $entry->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this before editing.']);
        }

        if (! $entry->isEditable()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['entry' => 'This document was stamped and issued. It can no longer be edited.']);
        }

        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        if (! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $request->merge(['entry_type' => $entry->entry_type]);
        $validated = $this->validateEntryPayload($request, $user, updating: true);
        $payload = $this->buildEncryptedPayload($validated);

        $encrypted = MedicalVaultCrypto::encrypt($payload, $key);

        $entry->entry_date = $validated['entry_date'];
        $entry->payload_ciphertext = $encrypted['ciphertext'];
        $entry->payload_nonce = $encrypted['nonce'];
        $entry->save();

        if ($entry->entry_type === 'journal') {
            JournalNoteDraft::forget($user->id, $patient->id, $key, JournalNoteDraft::slotForEntry($entry->id));
        }

        if ($request->hasFile('attachment')) {
            $vault = MedicalVault::activeForUser($user->id);
            if ($vault) {
                $this->storeAttachmentFile($request, $user->id, $vault->id, $patient->id, $entry->id, $key);
            }
        }

        if ($validated['entry_type'] === 'prescription' && ! empty($validated['medicines'])) {
            PrescriptionCatalogItem::rememberForUser($user->id, $validated['medicines']);
        }

        if ($request->boolean('issue_now') && $entry->isStampable() && $entry->isEditable()) {
            return $this->stampAndRedirect($patient, $entry, $user);
        }

        return redirect('/pro/medical/patients/'.$patient->id.'#tab-'.$entry->entry_type)
            ->with('success', 'Entry updated.')
            ->with('clear_note_draft', $entry->entry_type === 'journal' ? $user->id.'-'.$patient->id.'-'.$entry->id : null);
    }

    public function issueGetFallback(Patient $patient, ClinicalEntry $entry)
    {
        $user = Auth::user();
        $this->assertOwned($user->id, $patient, $entry);

        return redirect('/pro/medical/patients/'.$patient->id)
            ->withErrors(['entry' => 'Stamp & issue must be submitted with the button on this page (not by opening or refreshing the stamp URL). Use Stamp & issue below.']);
    }

    public function issue(Patient $patient, ClinicalEntry $entry)
    {
        $user = Auth::user();
        $this->assertOwned($user->id, $patient, $entry);

        if ($patient->isArchived() || $entry->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this before stamping.']);
        }

        if (! $entry->isStampable()) {
            return back()->withErrors(['entry' => 'Journal notes are not stamped.']);
        }

        if ($entry->isIssued()) {
            return back()->withErrors(['entry' => 'Already stamped and issued.']);
        }

        return $this->stampAndRedirect($patient, $entry, $user);
    }

    private function stampAndRedirect(Patient $patient, ClinicalEntry $entry, $user)
    {
        if (! $entry->isIssued()) {
            $entry->issued_at = now();
            $entry->issued_by_user_id = $user->id;
            $entry->issue_code = IssueCode::allocateForClinicalEntry($entry->entry_type);
            $entry->save();
        }

        $pdfUrl = '/pro/medical/patients/'.$patient->id.'/entries/'.$entry->id.'/pdf';

        return redirect('/pro/medical/patients/'.$patient->id.'#tab-'.$entry->entry_type)
            ->with('success', 'Stamped and issued as '.$entry->issue_code.'. Share when ready.')
            ->with('issued_pdf_url', $pdfUrl)
            ->with('issued_entry_id', $entry->id)
            ->with('issued_code', $entry->issue_code)
            ->with('issued_type', $entry->entry_type);
    }

    private function validateEntryPayload(Request $request, User $user, bool $updating = false): array
    {
        $type = $request->input('entry_type');
        $allowedTemplates = array_keys(ClinicalNoteTemplates::optionsForUser($user));
        $allowedTemplates[] = ClinicalNoteTemplates::GYNAE_OBS;

        $rules = [
            'entry_type' => 'required|in:'.implode(',', array_keys(ClinicalEntry::TYPES)),
            'entry_date' => 'required|date|before_or_equal:today',
            'title' => 'nullable|string|max:255',
            'body' => 'nullable|string|max:20000',
            'note_template' => ['nullable', Rule::in($allowedTemplates)],
            'fields' => 'nullable|array',
            'fields.*' => 'nullable|string|max:10000',
            'attachment' => 'nullable|file|max:'.ClinicalAttachment::MAX_KILOBYTES.'|mimetypes:'.implode(',', ClinicalAttachment::ALLOWED_MIMES),
        ];

        if ($type === 'journal') {
            $rules['title'] = 'nullable|string|max:255';
            $rules['body'] = 'nullable|string|max:20000';
        } elseif ($type !== 'prescription') {
            $rules['title'] = 'required|string|max:255';
            $rules['body'] = 'required|string|max:20000';
        }

        if ($type === 'certificate') {
            $rules['certificate_kind'] = ['required', Rule::in(array_keys(ClinicalEntry::CERTIFICATE_KINDS))];
            $rules['subject_name'] = 'nullable|string|max:255';
            $rules['expires_on'] = 'nullable|date|after_or_equal:entry_date';
        }

        if ($type === 'prescription') {
            $rules['medicines'] = 'required|array|min:1|max:40';
            $rules['medicines.*.name'] = 'nullable|string|max:255';
            $rules['medicines.*.strength'] = 'nullable|string|max:120';
            $rules['medicines.*.dose'] = 'nullable|string|max:255';
            $rules['medicines.*.quantity'] = 'nullable|string|max:120';
            $rules['medicines.*.instructions'] = 'nullable|string|max:2000';
            $rules['dispense_mode'] = 'required|in:single,repeat';
            $rules['body'] = 'nullable|string|max:20000';
            $rules['title'] = 'nullable|string|max:255';
        }

        if ($type === 'referral') {
            $rules['referred_to'] = 'nullable|string|max:255';
        }

        $validated = $request->validate($rules);

        if ($type === 'prescription') {
            $medicines = [];
            foreach ($validated['medicines'] ?? [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $medicines[] = [
                    'name' => $name,
                    'strength' => trim((string) ($row['strength'] ?? '')),
                    'dose' => trim((string) ($row['dose'] ?? '')),
                    'quantity' => trim((string) ($row['quantity'] ?? '')),
                    'instructions' => trim((string) ($row['instructions'] ?? '')),
                ];
            }

            if ($medicines === []) {
                throw ValidationException::withMessages([
                    'medicines' => 'Add at least one medicine with a name.',
                ]);
            }

            $validated['medicines'] = $medicines;
            $validated['title'] = ClinicalEntry::prescriptionSummaryTitle($medicines, $validated['title'] ?? null);
            // Per-medicine Directions/notes only — no separate bottom Notes field.
            $validated['body'] = '';
        }

        if ($type === 'journal') {
            $title = trim((string) ($validated['title'] ?? ''));
            if ($title === '') {
                $validated['title'] = 'Patient note';
            }

            $resolved = ClinicalNoteTemplates::resolveForUser($user, $validated['note_template'] ?? null);
            $fields = ClinicalNoteTemplates::extractFieldsFromDefs($resolved['fields'], $validated['fields'] ?? []);
            $extraBody = trim((string) ($validated['body'] ?? ''));
            $composed = ClinicalNoteTemplates::composeBodyFromDefs($resolved['fields'], $fields, $extraBody !== '' ? $extraBody : null);

            if ($composed === '') {
                throw ValidationException::withMessages([
                    'body' => 'Add at least one consult field or a free-text note for this patient note.',
                ]);
            }

            $validated['resolved_template'] = $resolved;
            $validated['note_template'] = $resolved['key'];
            $validated['fields'] = $fields;
            $validated['extra_body'] = $extraBody;
            $validated['body'] = $composed;
        }

        return $validated;
    }

    private function buildEncryptedPayload(array $validated): array
    {
        if ($validated['entry_type'] === 'journal') {
            return ClinicalNoteTemplates::buildPayloadFromResolved(
                $validated['resolved_template'],
                $validated['title'],
                $validated['fields'] ?? [],
                $validated['extra_body'] ?? null
            );
        }

        $payload = [
            'title' => $validated['title'],
            'body' => $validated['body'] ?? '',
        ];

        if ($validated['entry_type'] === 'certificate') {
            $payload['certificate_kind'] = $validated['certificate_kind'];
            $subject = trim((string) ($validated['subject_name'] ?? ''));
            $payload['subject_name'] = $subject !== '' ? $subject : null;
            $payload['expires_on'] = $validated['expires_on'] ?? null;
        }

        if ($validated['entry_type'] === 'referral') {
            $payload['referred_to'] = $validated['referred_to'] ?? null;
        }

        if ($validated['entry_type'] === 'prescription') {
            $payload['medicines'] = $validated['medicines'];
            $payload['dispense_mode'] = $validated['dispense_mode'] ?? 'single';
        }

        return $payload;
    }

    private function storeAttachmentFile(Request $request, int $userId, int $vaultId, int $patientId, int $entryId, string $key): void
    {
        $file = $request->file('attachment');
        if (! $file) {
            return;
        }

        $plain = file_get_contents($file->getRealPath());
        if ($plain === false) {
            return;
        }

        $encryptedFile = MedicalVaultCrypto::encryptBytes($plain, $key);
        $meta = MedicalVaultCrypto::encrypt([
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType() ?: 'application/octet-stream',
        ], $key);

        $storageDir = TenantStorage::medicalAttachmentsPath($userId, $vaultId);
        $storagePath = $storageDir.'/'.Str::uuid()->toString().'.bin';
        TenantStorage::disk()->put($storagePath, $encryptedFile['ciphertext']);

        ClinicalAttachment::create([
            'user_id' => $userId,
            'vault_id' => $vaultId,
            'patient_id' => $patientId,
            'clinical_entry_id' => $entryId,
            'meta_ciphertext' => $meta['ciphertext'],
            'meta_nonce' => $meta['nonce'],
            'file_nonce' => $encryptedFile['nonce'],
            'storage_path' => $storagePath,
            'byte_size' => strlen($encryptedFile['ciphertext']),
            'ciphertext_sha256' => hash('sha256', $encryptedFile['ciphertext']),
        ]);
    }

    private function assertOwned(int $userId, Patient $patient, ClinicalEntry $entry): void
    {
        if ($patient->user_id !== $userId || $entry->user_id !== $userId || $entry->patient_id !== $patient->id) {
            abort(403);
        }

        if ($entry->entry_type === ClinicalEntry::JOURNAL_DRAFT) {
            abort(404);
        }
    }

    private function recentDuplicateEntry(Patient $patient, string $key, string $entryType, array $payload): ?ClinicalEntry
    {
        $fingerprint = $this->payloadFingerprint($payload);

        $recent = ClinicalEntry::where('user_id', $patient->user_id)
            ->where('patient_id', $patient->id)
            ->where('entry_type', $entryType)
            ->where('created_at', '>=', now()->subMinutes(2))
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        foreach ($recent as $existing) {
            try {
                $data = MedicalVaultCrypto::decrypt($existing->payload_ciphertext, $existing->payload_nonce, $key);
            } catch (\Throwable) {
                continue;
            }

            if (! is_array($data)) {
                continue;
            }

            if (hash_equals($fingerprint, $this->payloadFingerprint($data))) {
                return $existing;
            }
        }

        return null;
    }

    private function payloadFingerprint(array $payload): string
    {
        $normalized = $this->ksortRecursive($payload);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE));
    }

    private function ksortRecursive(array $value): array
    {
        foreach ($value as $k => $item) {
            if (is_array($item)) {
                $value[$k] = $this->ksortRecursive($item);
            }
        }

        ksort($value);

        return $value;
    }
}
