<?php

namespace Tests\Feature;

use App\Models\ClinicalEntry;
use App\Support\ClinicalNoteTemplates;
use App\Support\JournalNoteDraft;
use App\Support\MedicalVaultCrypto;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class JournalNoteDraftTest extends TestCase
{
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('clinical_entries');
        Schema::create('clinical_entries', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('vault_id');
            $table->unsignedBigInteger('patient_id');
            $table->string('entry_type', 32)->default('journal');
            $table->date('entry_date');
            $table->text('payload_ciphertext');
            $table->string('payload_nonce', 64);
            $table->timestamp('issued_at')->nullable();
            $table->unsignedBigInteger('issued_by_user_id')->nullable();
            $table->string('issue_code', 32)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        $this->key = random_bytes(32);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('clinical_entries');
        parent::tearDown();
    }

    public function test_a_draft_is_one_encrypted_row_for_that_doctor_and_is_not_a_journal_note(): void
    {
        $secret = 'Sore throat since Monday, worse at night';

        $this->assertTrue(JournalNoteDraft::remember(14, 2, 19, $this->key, JournalNoteDraft::SLOT_NEW, [
            'entry_date' => '2026-12-04',
            'body' => $secret,
            'note_template' => 'general',
            'fields' => ['history' => 'Two days'],
        ]));

        $this->assertTrue(JournalNoteDraft::remember(14, 2, 19, $this->key, JournalNoteDraft::SLOT_NEW, [
            'entry_date' => '2026-12-04',
            'body' => $secret.' and a cough',
            'note_template' => 'general',
            'fields' => ['history' => 'Two days'],
        ]));

        $rows = ClinicalEntry::query()->where('user_id', 14)->where('patient_id', 19)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(ClinicalEntry::JOURNAL_DRAFT, $rows[0]->entry_type);
        $this->assertSame(14, (int) $rows[0]->user_id);
        $this->assertStringNotContainsString($secret, $rows[0]->payload_ciphertext);
        $this->assertStringNotContainsString($secret, $rows[0]->payload_nonce);

        $opened = MedicalVaultCrypto::decrypt($rows[0]->payload_ciphertext, $rows[0]->payload_nonce, $this->key);
        $this->assertSame($secret.' and a cough', $opened['extra']);
        $this->assertSame('new', $opened['draft_slot']);

        $listed = ClinicalEntry::query()->where('user_id', 14)->exceptJournalDrafts()->get();
        $this->assertCount(0, $listed);

        JournalNoteDraft::remember(8, 2, 19, $this->key, JournalNoteDraft::SLOT_NEW, [
            'body' => 'Another doctor',
        ]);

        $this->assertCount(1, ClinicalEntry::query()->where('user_id', 14)->get());
        $this->assertCount(1, ClinicalEntry::query()->where('user_id', 8)->get());

        $shown = JournalNoteDraft::present(14, 19, $this->key, JournalNoteDraft::SLOT_NEW);
        $this->assertSame($secret.' and a cough', $shown['extra'] ?? null);

        JournalNoteDraft::forget(14, 19, $this->key, JournalNoteDraft::SLOT_NEW);
        $this->assertCount(0, ClinicalEntry::query()->where('user_id', 14)->get());
        $this->assertCount(1, ClinicalEntry::query()->where('user_id', 8)->get());
    }

    public function test_a_saved_journal_note_leaves_the_encrypted_draft_row_in_place(): void
    {
        $fields = ['history' => 'Two days'];
        $resolved = [
            'key' => 'general',
            'name' => 'General',
            'fields' => [
                ['key' => 'history', 'label' => 'History', 'type' => 'text'],
            ],
        ];
        $note = ClinicalNoteTemplates::buildPayloadFromResolved($resolved, 'Patient note', $fields, 'Sore throat');
        $encrypted = MedicalVaultCrypto::encrypt($note, $this->key);

        $saved = ClinicalEntry::create([
            'user_id' => 14,
            'vault_id' => 2,
            'patient_id' => 19,
            'entry_type' => 'journal',
            'entry_date' => '2026-12-04',
            'payload_ciphertext' => $encrypted['ciphertext'],
            'payload_nonce' => $encrypted['nonce'],
        ]);

        JournalNoteDraft::remember(14, 2, 19, $this->key, JournalNoteDraft::SLOT_NEW, [
            'body' => 'Sore throat',
            'note_template' => 'general',
            'fields' => $fields,
        ]);

        $this->assertNull(JournalNoteDraft::present(14, 19, $this->key, JournalNoteDraft::SLOT_NEW));

        $drafts = ClinicalEntry::query()->where('user_id', 14)->where('entry_type', ClinicalEntry::JOURNAL_DRAFT)->get();
        $this->assertCount(1, $drafts);
        $this->assertSame(14, (int) $drafts[0]->user_id);
        $this->assertStringNotContainsString('Sore throat', $drafts[0]->payload_ciphertext);

        $onTheChart = ClinicalEntry::query()->where('user_id', 14)->exceptJournalDrafts()->get();
        $this->assertCount(1, $onTheChart);
        $this->assertSame($saved->id, $onTheChart[0]->id);
        $this->assertSame('journal', $onTheChart[0]->entry_type);
    }
}
