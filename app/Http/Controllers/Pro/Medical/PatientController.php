<?php

namespace App\Http\Controllers\Pro\Medical;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClinicalAttachment;
use App\Models\ClinicalEntry;
use App\Models\ClinicalLabel;
use App\Models\ClinicalLibraryDocument;
use App\Models\MedicalVault;
use App\Models\Patient;
use App\Models\PatientAction;
use App\Support\ClinicalNoteTemplates;
use App\Support\ClinicDeskSchema;
use App\Support\JournalNoteDraft;
use App\Support\MedicalVaultCrypto;
use App\Support\PatientIdentity;
use App\Support\PatientIdentitySeal;
use App\Support\TierPolicy;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PatientController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        $vault = MedicalVault::activeForUser($user->id);
        $showArchived = $request->boolean('archived');

        $archivedCount = Patient::where('user_id', $user->id)
            ->when($vault, fn ($q) => $q->where('vault_id', $vault->id))
            ->whereNotNull('archived_at')
            ->count();

        $patients = Patient::where('user_id', $user->id)
            ->when($vault, fn ($q) => $q->where('vault_id', $vault->id))
            ->when($showArchived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->with('billingClient')
            ->orderByDesc('id')
            ->get(PatientIdentitySeal::listColumns());
        PatientIdentitySeal::attachPayloads($patients, $user->id);

        $patientIds = $patients->pluck('id');
        $entryStats = collect();
        $latestEntry = collect();
        $attachmentCounts = collect();
        if ($patientIds->isNotEmpty()) {
            $entryStats = ClinicalEntry::where('user_id', $user->id)
                ->whereIn('patient_id', $patientIds)
                ->exceptJournalDrafts()
                ->whereNull('archived_at')
                ->selectRaw('patient_id, entry_type, COUNT(*) as total, MAX(entry_date) as last_seen')
                ->groupBy('patient_id', 'entry_type')
                ->get()
                ->groupBy('patient_id');

            foreach ($entryStats as $patientId => $typeRows) {
                $lastSeen = null;
                foreach ($typeRows as $typeRow) {
                    $seen = $typeRow->last_seen;
                    if ($seen && ($lastSeen === null || $seen > $lastSeen)) {
                        $lastSeen = $seen;
                    }
                }
                $latestEntry[$patientId] = $lastSeen;
            }

            $attachmentCounts = ClinicalAttachment::where('user_id', $user->id)
                ->whereIn('patient_id', $patientIds)
                ->selectRaw('patient_id, COUNT(*) as total')
                ->groupBy('patient_id')
                ->pluck('total', 'patient_id');
        }

        $clinicDeskReady = ClinicDeskSchema::ensure();
        $labels = $clinicDeskReady
            ? ClinicalLabel::where('user_id', $user->id)->orderBy('name')->get()
            : collect();
        $openByPatient = ($clinicDeskReady && $patientIds->isNotEmpty())
            ? PatientAction::where('user_id', $user->id)
                ->whereIn('patient_id', $patientIds)
                ->whereNull('done_at')
                ->get()
                ->groupBy('patient_id')
            : collect();
        $labelNames = $labels->pluck('name', 'id');

        $rows = $patients->map(function (Patient $patient) use ($key, $user, $entryStats, $attachmentCounts, $latestEntry, $openByPatient, $labelNames) {
            try {
                [$payload, $seal] = $key
                    ? PatientIdentitySeal::open($patient, $key)
                    : [['display_name' => '[Unable to decrypt]'], null];
                if ($seal) {
                    PatientIdentitySeal::persist($user->id, $patient->id, $seal);
                }
            } catch (\Throwable) {
                $payload = ['display_name' => '[Unable to decrypt]', 'date_of_birth' => null];
            }

            $byType = ($entryStats->get($patient->id) ?? collect())->pluck('total', 'entry_type');
            $openIds = (($openByPatient->get($patient->id) ?? collect()))
                ->pluck('label_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $openNames = [];
            foreach ($openIds as $labelId) {
                $labelName = $labelNames->get($labelId);
                if ($labelName) {
                    $openNames[] = $labelName;
                }
            }
            $dob = $payload['date_of_birth'] ?? null;
            $dobFormatted = '';
            if ($dob) {
                try {
                    $dobFormatted = Carbon::parse($dob)->format('d/m/Y');
                } catch (\Throwable) {
                    $dobFormatted = (string) $dob;
                }
            }

            return [
                'model' => $patient,
                'display_name' => $payload['display_name'] ?? 'Patient',
                'date_of_birth' => $dob,
                'date_of_birth_fmt' => $dobFormatted,
                'tel' => $payload['tel'] ?? '',
                'id_card' => $payload['id_card'] ?? '',
                'email' => $payload['email'] ?? '',
                'public_ref' => $patient->public_ref,
                'linked' => (bool) $patient->billing_client_id,
                'client_name' => $patient->billingClient?->name,
                'journal_count' => (int) ($byType['journal'] ?? 0),
                'prescription_count' => (int) ($byType['prescription'] ?? 0),
                'referral_count' => (int) ($byType['referral'] ?? 0),
                'certificate_count' => (int) ($byType['certificate'] ?? 0),
                'attachment_count' => (int) ($attachmentCounts[$patient->id] ?? 0),
                'last_seen' => $latestEntry[$patient->id] ?? null,
                'created_ts' => optional($patient->created_at)->timestamp ?? $patient->id,
                'open_action_ids' => $openIds,
                'open_action_names' => $openNames,
            ];
        });

        return view('pro.medical.patients-index', [
            'rows' => $rows,
            'user' => $user,
            'vault' => $vault,
            'backupOverdue' => $vault ? $vault->isBackupOverdue() : false,
            'showArchived' => $showArchived,
            'archivedCount' => $archivedCount,
            'labels' => $labels,
            'clinicDeskReady' => $clinicDeskReady,
        ]);
    }

    public function create()
    {
        $user = Auth::user();

        $clients = Client::where('user_id', $user->id)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'phone']);

        $linkedClientIds = Patient::where('user_id', $user->id)
            ->whereNotNull('billing_client_id')
            ->pluck('billing_client_id')
            ->all();

        return view('pro.medical.patients-create', [
            'clients' => $clients,
            'linkedClientIds' => $linkedClientIds,
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $vault = MedicalVault::activeForUser($user->id);
        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));

        if (! $vault || ! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $validated = $request->validate([
            'display_name' => 'required|string|max:255',
            'date_of_birth' => 'nullable|date|before_or_equal:today',
            'age' => 'nullable|string|max:20',
            'id_card' => 'nullable|string|max:64',
            'tel' => 'nullable|string|max:64',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:2000',
            'billing_client_id' => [
                'nullable',
                'integer',
                Rule::exists('clients', 'id')->where(fn ($q) => $q->where('user_id', $user->id)->whereNull('deleted_at')),
            ],
        ]);

        $billingClientId = $validated['billing_client_id'] ?? null;
        $confirmed = $request->boolean('confirm_possible_duplicate');

        try {
            return Cache::lock('patient-store:'.$user->id, 20)->block(8, function () use ($user, $vault, $key, $validated, $billingClientId, $confirmed) {
                if ($billingClientId) {
                    $alreadyLinked = Patient::where('user_id', $user->id)
                        ->where('billing_client_id', $billingClientId)
                        ->exists();

                    if ($alreadyLinked) {
                        return back()->withErrors([
                            'billing_client_id' => 'That billing client is already linked to another patient in your vault.',
                        ])->withInput();
                    }
                }

                $possible = $this->identityMatches($user->id, $key, $validated['display_name'], $validated['id_card'] ?? null);
                if ($possible !== [] && ! $confirmed) {
                    return back()->withInput()->with('possible_patient_matches', $possible)->withErrors([
                        'display_name' => 'This ID or name may already be in the vault. Open the existing chart, or confirm this is a different person.',
                    ]);
                }

                $duplicate = $this->recentDuplicatePatient($user->id, $key, $validated['display_name'], $validated['date_of_birth'] ?? null);
                if ($duplicate) {
                    return redirect('/pro/medical/patients/'.$duplicate->id)
                        ->with('success', 'That patient was just saved. Opened the existing record so a second copy was not created.');
                }

                $chart = [
                    'display_name' => $validated['display_name'],
                    'date_of_birth' => $validated['date_of_birth'] ?? null,
                    'age' => $validated['age'] ?? null,
                    'id_card' => $validated['id_card'] ?? null,
                    'tel' => $validated['tel'] ?? null,
                    'email' => $validated['email'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                ];
                $encrypted = MedicalVaultCrypto::encrypt($chart, $key);

                $patient = Patient::create(array_merge([
                    'user_id' => $user->id,
                    'vault_id' => $vault->id,
                    'public_ref' => 'PAT-'.strtoupper(Str::random(8)),
                    'billing_client_id' => $billingClientId,
                    'payload_ciphertext' => $encrypted['ciphertext'],
                    'payload_nonce' => $encrypted['nonce'],
                ], PatientIdentitySeal::attributes($chart, $key)));

                return redirect('/pro/medical/patients/'.$patient->id)
                    ->with('success', 'Patient record created in the encrypted vault.');
            });
        } catch (LockTimeoutException) {
            return back()->withErrors([
                'display_name' => 'A save is already in progress. Check the patient list before trying again.',
            ])->withInput();
        }
    }

    public function archive(Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients?archived=1')->with('success', 'Patient is already archived.');
        }

        $patient->archived_at = now();
        $patient->save();

        return redirect('/pro/medical/patients')->with(
            'success',
            'Patient archived. Notes stay with the chart. Restore them from Archived whenever you want.'
        );
    }

    public function restore(Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if (! $patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)->with('success', 'Patient is already active.');
        }

        $patient->archived_at = null;
        $patient->save();

        return redirect('/pro/medical/patients/'.$patient->id)->with(
            'success',
            'Patient restored. Their notes are back on the active list.'
        );
    }

    public function updateBillingLink(Request $request, Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this patient before changing the billing link.']);
        }

        $validated = $request->validate([
            'billing_client_id' => [
                'nullable',
                'integer',
                Rule::exists('clients', 'id')->where(fn ($q) => $q->where('user_id', $user->id)->whereNull('deleted_at')),
            ],
        ]);

        $billingClientId = $validated['billing_client_id'] ?? null;

        if ($billingClientId) {
            $alreadyLinked = Patient::where('user_id', $user->id)
                ->where('billing_client_id', $billingClientId)
                ->where('id', '!=', $patient->id)
                ->exists();

            if ($alreadyLinked) {
                return back()->withErrors([
                    'billing_client_id' => 'That billing client is already linked to another patient.',
                ]);
            }
        }

        $patient->billing_client_id = $billingClientId;
        $patient->save();

        return back()->with('success', $billingClientId
            ? 'Patient linked to billing client. Clinical data stays in the vault; invoices stay on the client.'
            : 'Billing client link removed.');
    }

    public function createBillingClient(Request $request, Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this patient before creating a billing client.']);
        }

        if ($patient->billing_client_id) {
            return back()->withErrors([
                'billing_client' => 'This patient is already linked to a billing Client.',
            ]);
        }

        if (! $user->canAddClient()) {
            return back()->withErrors([
                'billing_client' => 'Free / Practice plans allow '.TierPolicy::FREE_CLIENT_LIFETIME_CAP.' lifetime clients. Upgrade to Standard or Full Pro, or unlink/archive is not enough — deletes do not free a slot.',
            ]);
        }

        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        if (! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $validated = $request->validate([
            'type' => 'required|in:individual,company',
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'billing_address' => 'nullable|string|max:2000',
            'id_card_number' => 'nullable|string|max:100',
            'vat_number' => 'nullable|string|max:100',
            'registration_number' => 'nullable|string|max:100',
            'contact_person' => 'nullable|string|max:255',
        ]);

        $profileData = [];
        if ($validated['type'] === 'company') {
            $profileData['vat_number'] = $validated['vat_number'] ?? null;
            $profileData['registration_number'] = $validated['registration_number'] ?? null;
            $profileData['contact_person'] = $validated['contact_person'] ?? null;
        } else {
            $profileData['id_card_number'] = $validated['id_card_number'] ?? null;
        }
        $profileData = Client::billingProfileOnly($profileData);

        DB::transaction(function () use ($user, $patient, $validated, $profileData) {
            $client = Client::create([
                'user_id' => $user->id,
                'type' => $validated['type'],
                'name' => $validated['name'],
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'billing_address' => $validated['billing_address'] ?? null,
                'profile_data' => $profileData,
            ]);

            $user->increment('clients_created_count');

            $patient->billing_client_id = $client->id;
            $patient->save();
        });

        return back()->with('success', 'Billing Client created and linked. Clinical data stays in the vault; use the Client for invoices.');
    }

    public function show(Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        $payload = MedicalVaultCrypto::decrypt($patient->payload_ciphertext, $patient->payload_nonce, $key);

        $patient->load('billingClient');

        $clients = Client::where('user_id', $user->id)->orderBy('name')->get(['id', 'name']);
        $linkedClientIds = Patient::where('user_id', $user->id)
            ->whereNotNull('billing_client_id')
            ->where('id', '!=', $patient->id)
            ->pluck('billing_client_id')
            ->all();

        $attachmentsByEntry = ClinicalAttachment::where('user_id', $user->id)
            ->where('patient_id', $patient->id)
            ->orderBy('id')
            ->get()
            ->groupBy('clinical_entry_id');

        $entries = ClinicalEntry::where('user_id', $user->id)
            ->where('patient_id', $patient->id)
            ->exceptJournalDrafts()
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (ClinicalEntry $entry) use ($key, $attachmentsByEntry) {
                try {
                    $data = MedicalVaultCrypto::decrypt($entry->payload_ciphertext, $entry->payload_nonce, $key);
                } catch (\Throwable) {
                    $data = ['title' => '[Unable to decrypt]', 'body' => ''];
                }

                $attachments = ($attachmentsByEntry->get($entry->id) ?? collect())->map(function (ClinicalAttachment $attachment) use ($key) {
                    try {
                        $meta = MedicalVaultCrypto::decrypt($attachment->meta_ciphertext, $attachment->meta_nonce, $key);
                    } catch (\Throwable) {
                        $meta = ['original_name' => '[Unable to decrypt]', 'mime' => 'unknown'];
                    }

                    return [
                        'id' => $attachment->id,
                        'name' => $meta['original_name'] ?? 'Attachment',
                        'mime' => $meta['mime'] ?? 'unknown',
                        'byte_size' => $attachment->byte_size,
                    ];
                });

                return [
                    'model' => $entry,
                    'title' => $data['title'] ?? 'Entry',
                    'body' => $data['body'] ?? '',
                    'template' => $data['template'] ?? null,
                    'template_name' => $data['template_name'] ?? null,
                    'fields' => is_array($data['fields'] ?? null) ? $data['fields'] : [],
                    'field_defs' => is_array($data['field_defs'] ?? null) ? $data['field_defs'] : [],
                    'medicines' => $entry->entry_type === 'prescription'
                        ? ClinicalEntry::medicinesFromPayload($data)
                        : [],
                    'has_structured_medicines' => $entry->entry_type === 'prescription'
                        && ! empty($data['medicines'])
                        && is_array($data['medicines']),
                    'type_label' => ClinicalEntry::TYPES[$entry->entry_type] ?? $entry->entry_type,
                    'certificate_kind' => $data['certificate_kind'] ?? null,
                    'certificate_kind_label' => $entry->entry_type === 'certificate'
                        ? ClinicalEntry::certificateKindLabel($data['certificate_kind'] ?? null)
                        : null,
                    'subject_name' => $data['subject_name'] ?? null,
                    'expires_on' => $data['expires_on'] ?? null,
                    'referred_to' => $data['referred_to'] ?? null,
                    'attachments' => $attachments,
                    'is_stampable' => $entry->isStampable(),
                    'is_issued' => $entry->isIssued(),
                    'is_editable' => $entry->isEditable(),
                    'is_archived' => $entry->isArchived(),
                    'issued_at' => $entry->issued_at,
                    'issue_code' => $entry->issue_code,
                ];
            });

        $errorBag = session('errors');
        $composeNote = old('entry_type') === 'journal'
            && $errorBag
            && (
                $errorBag->has('body')
                || $errorBag->has('entry_date')
                || $errorBag->has('note_template')
                || $errorBag->has('fields')
                || $errorBag->has('attachment')
            );

        $chartFiles = [];
        foreach ($entries as $entry) {
            foreach ($entry['attachments'] as $file) {
                $chartFiles[] = [
                    'id' => $file['id'],
                    'name' => $file['name'],
                    'date' => $entry['model']->entry_date,
                    'type' => $entry['type_label'],
                ];
            }
        }

        $clinicDeskReady = ClinicDeskSchema::ensure();
        $labels = $clinicDeskReady
            ? ClinicalLabel::where('user_id', $user->id)->orderBy('name')->get()
            : collect();
        $actions = $clinicDeskReady
            ? $this->presentActions($user->id, $patient->id, $key)
            : [];
        $libraryDocuments = $clinicDeskReady
            ? $this->libraryTitles($user->id, $key)
            : [];
        $composeDraft = ($key && ! $patient->isArchived())
            ? JournalNoteDraft::present($user->id, $patient->id, $key, JournalNoteDraft::SLOT_NEW)
            : null;

        return view('pro.medical.patients-show', [
            'patient' => $patient,
            'payload' => $payload,
            'entries' => $entries,
            'chartFiles' => $chartFiles,
            'clients' => $clients,
            'linkedClientIds' => $linkedClientIds,
            'canAddClient' => $user->canAddClient(),
            'entryTypes' => ClinicalEntry::TYPES,
            'composeNote' => (bool) $composeNote,
            'noteTemplate' => ClinicalNoteTemplates::normalizeForUser(
                $user,
                old('note_template', (is_array($composeDraft) ? ($composeDraft['template'] ?? null) : null) ?: ($user->clinical_note_template ?? ClinicalNoteTemplates::GENERAL))
            ),
            'composeDraft' => $composeDraft,
            'templateCatalogue' => ClinicalNoteTemplates::catalogueForUser($user),
            'labels' => $labels,
            'actions' => $actions,
            'libraryDocuments' => $libraryDocuments,
            'clinicDeskReady' => $clinicDeskReady,
        ]);
    }

    public function matches(Request $request)
    {
        $user = Auth::user();
        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        if (! $key) {
            return response()->json(['matches' => []]);
        }

        $matches = $this->identityMatches(
            $user->id,
            $key,
            (string) $request->query('display_name', ''),
            $request->query('id_card'),
            (int) $request->query('ignore', 0)
        );

        return response()->json([
            'matches' => array_map(function (array $row) {
                $dob = $row['date_of_birth'];
                $dobFmt = '';
                if ($dob !== '') {
                    try {
                        $dobFmt = Carbon::parse($dob)->format('d M Y');
                    } catch (\Throwable) {
                        $dobFmt = $dob;
                    }
                }

                return [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'id_card' => $row['id_card'],
                    'date_of_birth' => $dobFmt,
                    'archived' => $row['archived'],
                    'reason' => $row['reason'] === 'id' ? 'Same ID card' : 'Same name',
                    'url' => '/pro/medical/patients/'.$row['id'],
                ];
            }, $matches),
        ]);
    }

    public function edit(Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this patient before editing.']);
        }

        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));
        if (! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $payload = MedicalVaultCrypto::decrypt($patient->payload_ciphertext, $patient->payload_nonce, $key);

        return view('pro.medical.patients-edit', [
            'patient' => $patient,
            'payload' => $payload,
        ]);
    }

    public function update(Request $request, Patient $patient)
    {
        $user = Auth::user();
        if ($patient->user_id !== $user->id) {
            abort(403);
        }

        if ($patient->isArchived()) {
            return redirect('/pro/medical/patients/'.$patient->id)
                ->withErrors(['archive' => 'Restore this patient before editing.']);
        }

        $vault = MedicalVault::activeForUser($user->id);
        $key = MedicalVaultCrypto::keyFromSession(session('medical_vault_key'));

        if (! $vault || ! $key) {
            return redirect('/pro/medical/vault/unlock');
        }

        $validated = $request->validate([
            'display_name' => 'required|string|max:255',
            'date_of_birth' => 'nullable|date|before_or_equal:today',
            'age' => 'nullable|string|max:20',
            'id_card' => 'nullable|string|max:64',
            'tel' => 'nullable|string|max:64',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:2000',
        ]);

        $possible = $this->identityMatches($user->id, $key, $validated['display_name'], $validated['id_card'] ?? null, $patient->id);
        if ($possible !== [] && ! $request->boolean('confirm_possible_duplicate')) {
            return back()->withInput()->with('possible_patient_matches', $possible)->withErrors([
                'display_name' => 'This ID or name may already be in the vault. Open the existing chart, or confirm this is a different person.',
            ]);
        }

        $chart = [
            'display_name' => $validated['display_name'],
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'age' => $validated['age'] ?? null,
            'id_card' => $validated['id_card'] ?? null,
            'tel' => $validated['tel'] ?? null,
            'email' => $validated['email'] ?? null,
            'address' => $validated['address'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];
        $encrypted = MedicalVaultCrypto::encrypt($chart, $key);

        $patient->payload_ciphertext = $encrypted['ciphertext'];
        $patient->payload_nonce = $encrypted['nonce'];
        foreach (PatientIdentitySeal::attributes($chart, $key) as $column => $value) {
            $patient->{$column} = $value;
        }
        $patient->save();

        return redirect('/pro/medical/patients/'.$patient->id)
            ->with('success', 'Patient record updated.');
    }

    /**
     * @return list<array{id: int, name: string, id_card: string, date_of_birth: string, archived: bool, reason: string}>
     */
    private function identityMatches(int $userId, string $key, string $name, ?string $idCard, int $ignoreId = 0): array
    {
        $normalizedName = PatientIdentity::normalizeName($name);
        $normalizedId = PatientIdentity::normalizeId($idCard);
        if (mb_strlen($normalizedName) < 3 && strlen($normalizedId) < 5) {
            return [];
        }

        $candidates = [];
        $patients = Patient::where('user_id', $userId)
            ->orderByDesc('id')
            ->get(PatientIdentitySeal::listColumns());
        PatientIdentitySeal::attachPayloads($patients, $userId);

        foreach ($patients as $existing) {
            try {
                [$payload, $seal] = PatientIdentitySeal::open($existing, $key);
                if ($seal) {
                    PatientIdentitySeal::persist($userId, $existing->id, $seal);
                }
            } catch (\Throwable) {
                continue;
            }

            $candidates[] = [
                'id' => $existing->id,
                'name' => (string) ($payload['display_name'] ?? ''),
                'id_card' => $payload['id_card'] ?? null,
                'date_of_birth' => (string) ($payload['date_of_birth'] ?? ''),
                'archived' => $existing->archived_at !== null,
            ];
        }

        return PatientIdentity::findMatches($name, $idCard, $candidates, $ignoreId);
    }

    /**
     * @return list<array{id: int, label: string, note: string, done: bool}>
     */
    private function presentActions(int $userId, int $patientId, string $key): array
    {
        return PatientAction::where('user_id', $userId)
            ->where('patient_id', $patientId)
            ->with('label')
            ->orderByDesc('id')
            ->get()
            ->map(function (PatientAction $action) use ($key) {
                $note = '';
                if ($action->note_ciphertext && $action->note_nonce) {
                    try {
                        $decoded = MedicalVaultCrypto::decrypt($action->note_ciphertext, $action->note_nonce, $key);
                        $note = trim((string) ($decoded['note'] ?? ''));
                    } catch (\Throwable) {
                        $note = '';
                    }
                }

                return [
                    'id' => $action->id,
                    'label' => $action->label?->name ?? 'Action',
                    'note' => $note,
                    'done' => $action->isDone(),
                ];
            })
            ->all();
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function libraryTitles(int $userId, string $key): array
    {
        return ClinicalLibraryDocument::where('user_id', $userId)
            ->orderByDesc('id')
            ->get()
            ->map(function (ClinicalLibraryDocument $document) use ($key) {
                $title = 'Document';
                try {
                    $payload = MedicalVaultCrypto::decrypt($document->title_ciphertext, $document->title_nonce, $key);
                    $title = trim((string) ($payload['title'] ?? '')) ?: 'Document';
                } catch (\Throwable) {
                    $title = 'Document';
                }

                return [
                    'id' => $document->id,
                    'title' => $title,
                ];
            })
            ->all();
    }

    private function recentDuplicatePatient(int $userId, string $key, string $displayName, ?string $dateOfBirth): ?Patient
    {
        $needle = mb_strtolower(trim($displayName));
        $dob = $dateOfBirth ? (string) $dateOfBirth : '';

        $recent = Patient::where('user_id', $userId)
            ->where('created_at', '>=', now()->subMinutes(2))
            ->orderByDesc('id')
            ->limit(8)
            ->get(PatientIdentitySeal::listColumns());
        PatientIdentitySeal::attachPayloads($recent, $userId);

        foreach ($recent as $existing) {
            try {
                [$payload] = PatientIdentitySeal::open($existing, $key);
            } catch (\Throwable) {
                continue;
            }

            $name = mb_strtolower(trim((string) ($payload['display_name'] ?? '')));
            $existingDob = (string) ($payload['date_of_birth'] ?? '');
            if ($name === $needle && $existingDob === $dob) {
                return $existing;
            }
        }

        return null;
    }
}
