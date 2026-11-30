<?php

namespace Tests\Feature;

use App\Models\CompanyBooksLock;
use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanyGlAccount;
use App\Models\CompanyJournalEntry;
use App\Models\CompanyJournalLine;
use App\Models\CompanyProfile;
use App\Models\User;
use App\Support\CompanyLedger;
use App\Support\FiscalYearGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use Tests\TestCase;

class DirectorReimbursementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $this->app->forgetInstance('encrypter');
        Carbon::setTestNow('2026-11-30');
        config(['filesystems.tenant_disk' => 'local']);
        Storage::fake('local');
        $this->forgetGuards();
        $this->createBooksTables();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->forgetGuards();
        parent::tearDown();
    }

    public function test_a_reimbursement_posts_one_expense_and_refunds_that_amount(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->companyUser(2, 'Someone else');
        $this->profileFor(1);

        $page = $this->actingAs($user)->get('/company/expenses/director-reimbursement');
        $page->assertOk();
        $page->assertSee('Attach the PDF.');
        $page->assertSee('name="description"', false);
        $page->assertSee('name="paid_on"', false);
        $page->assertSee('name="amount"', false);
        $page->assertSee('name="_token"', false);
        $page->assertSee('id="reimbursementTotal"', false);
        $this->assertMatchesRegularExpression('/<input[^>]*name="receipt"[^>]*required/', $page->getContent());
        $page->assertDontSee('name="supplier"', false);
        $page->assertDontSee('name="category"', false);
        $page->assertDontSee('name="vat_amount"', false);
        $page->assertDontSee('lines[0]', false);
        $page->assertDontSee('44224956');
        $page->assertDontSee('€74.86');
        $page->assertDontSee('Add a line');

        $desk = $this->actingAs($user)->get('/company/expenses');
        $desk->assertOk();
        $desk->assertSee('/company/expenses/director-reimbursement', false);
        $desk->assertDontSee('/company/expenses/office-reimbursement', false);
        $desk->assertDontSee('Office reimbursement');

        $this->actingAs($user)->post('/company/expenses/director-reimbursement', [
            'description' => 'November bills',
            'paid_on' => '2026-11-20',
            'amount' => '18.50',
        ])->assertSessionHasErrors('receipt');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->actingAs($user)->post('/company/expenses/director-reimbursement', [
            'description' => 'November bills',
            'paid_on' => '2026-11-20',
            'amount' => '18.50',
            'receipt' => UploadedFile::fake()->createWithContent('bill.png', $png),
        ])->assertSessionHasErrors('receipt');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());

        $pdf = $this->miniPdf('November bills, detail is in this file');
        $this->actingAs($user)->post('/company/expenses/director-reimbursement', [
            'description' => 'November bills',
            'paid_on' => '2026-11-20',
            'amount' => '18.50',
            'supplier' => 'Should be ignored',
            'category' => 'meals',
            'vat_amount' => '9.99',
            'receipt' => UploadedFile::fake()->createWithContent('november.pdf', $pdf),
        ])->assertRedirect('/company/expenses');

        $rows = CompanyExpense::where('user_id', 1)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(0, CompanyExpense::where('user_id', 2)->count());
        $expense = $rows->first();
        $this->assertSame(1, (int) $expense->user_id);
        $this->assertSame('2026-11-20', $expense->expense_date->format('Y-m-d'));
        $this->assertSame('November bills', $expense->description);
        $this->assertSame('general', $expense->category);
        $this->assertSame('director', $expense->funded_by);
        $this->assertNull($expense->company_supplier_id);
        $this->assertSame('18.50', number_format((float) $expense->amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $expense->vat_amount, 2, '.', ''));
        $this->assertFalse((bool) $expense->is_reverse_charge);
        $this->assertSame('2026-11-20', $expense->director_refunded_at->format('Y-m-d'));
        $this->assertNotNull($expense->receipt_path);
        $this->assertStringStartsWith('tenants/1/company/receipts/', $expense->receipt_path);
        $this->assertSame(18.50, $this->amountOn($expense, '6990', 'debit'));
        $this->assertSame(0.0, $this->amountOn($expense, '1200', 'debit'));
        $this->assertSame(0.0, $this->amountOn($expense, '6080', 'debit'));
        $this->assertSame(18.50, $this->amountOn($expense, '2300', 'credit'));

        $payment = CompanyExpensePayment::where('user_id', 1)->firstOrFail();
        $this->assertSame(0, CompanyExpensePayment::where('user_id', 2)->count());
        $this->assertSame('2026-11-20', $payment->paid_on->format('Y-m-d'));
        $this->assertSame('18.50', number_format((float) $payment->amount, 2, '.', ''));
        $this->assertSame('November bills', $payment->reference);
        $this->assertSame(CompanyExpensePayment::KIND_DIRECTOR, $payment->kind);
        $this->assertSame($payment->id, $expense->company_expense_payment_id);
        $this->assertSame(18.50, $this->refundAmount(1, $payment->id, '2300', 'debit'));
        $this->assertSame(18.50, $this->refundAmount(1, $payment->id, '1000', 'credit'));
        $this->assertSame(0, CompanyJournalEntry::where('user_id', 2)->count());

        $served = $this->actingAs($user)->get('/company/expenses/'.$expense->id.'/receipt');
        $served->assertOk();
        $this->assertSame($pdf, $served->streamedContent());
    }

    public function test_another_users_reimbursement_is_not_found(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $other = $this->companyUser(2, 'Someone else');
        $this->profileFor(1);
        $this->profileFor(2);

        $pdf = $this->miniPdf('Nicholas only');
        $this->actingAs($user)->post('/company/expenses/director-reimbursement', [
            'description' => 'Nicholas only',
            'paid_on' => '2026-11-20',
            'amount' => '10.00',
            'receipt' => UploadedFile::fake()->createWithContent('nicholas.pdf', $pdf),
        ])->assertRedirect('/company/expenses');

        $expense = CompanyExpense::where('user_id', 1)->firstOrFail();
        $this->actingAs($other)->get('/company/expenses/'.$expense->id.'/receipt')->assertNotFound();
        $this->actingAs($other)->get('/company/expenses/director-reimbursement')
            ->assertOk()
            ->assertDontSee('Nicholas only');

        $this->actingAs($other)->post('/company/expenses/director-reimbursement', [
            'description' => 'Someone else',
            'paid_on' => '2026-11-21',
            'amount' => '4.00',
            'receipt' => UploadedFile::fake()->createWithContent('other.pdf', $this->miniPdf('other')),
        ])->assertRedirect('/company/expenses');

        $this->assertSame(1, CompanyExpense::where('user_id', 1)->count());
        $this->assertSame('10.00', number_format((float) CompanyExpense::where('user_id', 1)->value('amount'), 2, '.', ''));
        $this->assertSame(1, CompanyExpense::where('user_id', 2)->count());
        $this->assertSame('Someone else', CompanyExpense::where('user_id', 2)->value('description'));
        $this->assertSame(1, CompanyExpensePayment::where('user_id', 1)->count());
        $this->assertSame(1, CompanyExpensePayment::where('user_id', 2)->count());
    }

    public function test_a_closed_year_and_locked_books_refuse_the_write(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);
        $this->closeYear(1, 2026);
        $this->forgetGuards();

        $this->actingAs($user)->post('/company/expenses/director-reimbursement', $this->claim('2026-11-20'))
            ->assertSessionHasErrors('books');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());
        $this->assertSame(0, CompanyExpensePayment::where('user_id', 1)->count());

        DB::table('fiscal_years')->delete();
        $this->forgetGuards();
        CompanyBooksLock::create([
            'user_id' => 1,
            'locked_through' => '2026-11-30',
        ]);
        $this->actingAs($user)->post('/company/expenses/director-reimbursement', $this->claim('2026-11-20'))
            ->assertSessionHasErrors('books');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());
    }

    public function test_a_future_date_refuses_the_write(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);

        $this->actingAs($user)->post('/company/expenses/director-reimbursement', $this->claim('2026-12-01'))
            ->assertSessionHasErrors('paid_on');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());
        $this->assertSame(0, CompanyExpensePayment::where('user_id', 1)->count());
    }

    public function test_the_preloaded_office_sheet_is_gone_and_the_blank_form_still_posts(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);

        $old = $this->actingAs($user)->get('/company/expenses/office-reimbursement');
        $old->assertRedirect('/company/expenses/director-reimbursement');

        $page = $this->actingAs($user)->followingRedirects()->get('/company/expenses/office-reimbursement');
        $page->assertOk();
        $page->assertSee('name="description"', false);
        $page->assertSee('name="paid_on"', false);
        $page->assertSee('name="amount"', false);
        $page->assertSee('name="_token"', false);
        $this->assertMatchesRegularExpression('/<input[^>]*name="receipt"[^>]*required/', $page->getContent());
        $page->assertDontSee('name="supplier"', false);
        $page->assertDontSee('name="category"', false);
        $page->assertDontSee('name="vat_amount"', false);
        $page->assertDontSee('€74.86');
        $page->assertDontSee('€374.28');
        $page->assertDontSee('44224956');
        $page->assertDontSee('103054668');
        $page->assertDontSee('AT0750676');
        $page->assertDontSee('This page is only that sheet');
        $page->assertDontSee('Summary on the sheet');
        $page->assertDontSee('Bills on the sheet');
        $page->assertDontSee('Home office utilities');

        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-11-30',
        ])->assertRedirect('/company/expenses/director-reimbursement');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());
        $this->assertSame(0, CompanyExpensePayment::where('user_id', 1)->count());

        $this->actingAs($user)->post('/company/expenses/director-reimbursement', $this->claim('2026-11-20'))
            ->assertRedirect('/company/expenses');

        $rows = CompanyExpense::where('user_id', 1)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('18.50', number_format((float) $rows->first()->amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $rows->first()->vat_amount, 2, '.', ''));
        $this->assertSame(1, CompanyExpensePayment::where('user_id', 1)->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function claim(string $paidOn): array
    {
        return [
            'description' => 'November bills',
            'paid_on' => $paidOn,
            'amount' => '18.50',
            'receipt' => UploadedFile::fake()->createWithContent('november.pdf', $this->miniPdf('November bills')),
        ];
    }

    private function amountOn(CompanyExpense $expense, string $code, string $side): float
    {
        $entry = CompanyJournalEntry::where('user_id', $expense->user_id)
            ->where('source_key', 'company_expense:'.$expense->id.':posted')
            ->first();
        if (! $entry) {
            return 0.0;
        }
        $accountId = CompanyGlAccount::where('user_id', $expense->user_id)
            ->where('account_code', $code)
            ->value('id');
        if (! $accountId) {
            return 0.0;
        }

        return round((float) CompanyJournalLine::where('user_id', $expense->user_id)
            ->where('journal_entry_id', $entry->id)
            ->where('gl_account_id', $accountId)
            ->where('side', $side)
            ->sum('amount'), 2);
    }

    private function refundAmount(int $userId, int $paymentId, string $code, string $side): float
    {
        $entry = CompanyJournalEntry::where('user_id', $userId)
            ->where('source_key', 'company_expense_payment:'.$paymentId.':posted')
            ->first();
        if (! $entry) {
            return 0.0;
        }
        $accountId = CompanyGlAccount::where('user_id', $userId)
            ->where('account_code', $code)
            ->value('id');
        if (! $accountId) {
            return 0.0;
        }

        return round((float) CompanyJournalLine::where('user_id', $userId)
            ->where('journal_entry_id', $entry->id)
            ->where('gl_account_id', $accountId)
            ->where('side', $side)
            ->sum('amount'), 2);
    }

    private function miniPdf(string $text): string
    {
        $stream = 'BT /F1 12 Tf 20 100 Td ('.$text.') Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";

        return $pdf;
    }

    private function companyUser(int $id, string $name): User
    {
        DB::table('users')->insert([
            'id' => $id,
            'name' => $name,
            'email' => 'user'.$id.'@example.test',
            'password' => 'secret',
            'profession' => 'Company',
            'tier' => 'pro',
            'company_books_enabled' => 1,
            'must_verify_email' => 0,
            'terms_accepted_at' => '2026-07-29 00:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::findOrFail($id);
    }

    private function profileFor(int $userId): void
    {
        CompanyProfile::create([
            'user_id' => $userId,
            'legal_name' => 'Cerulean Labs Limited',
            'registration_number' => 'C 116764',
            'registered_office' => 'Flat 6B, Marigold Court, Mosta',
            'financial_year_end_month' => 12,
            'financial_year_end_day' => 31,
            'first_period_start' => '2026-07-29',
            'first_period_end' => '2026-12-31',
            'vat_status' => 'article_10',
            'vat_filing_frequency' => 'quarterly',
            'share_capital_eur' => 1200,
        ]);
    }

    private function closeYear(int $userId, int $year): void
    {
        DB::table('fiscal_years')->insert([
            'user_id' => $userId,
            'year' => $year,
            'closed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function forgetGuards(): void
    {
        $years = (new ReflectionClass(FiscalYearGuard::class))->getProperty('closedYears');
        $years->setAccessible(true);
        $years->setValue(null, []);

        $ledger = new ReflectionClass(CompanyLedger::class);
        foreach (['computerDepreciationSynced', 'chartReadyForUser'] as $name) {
            $property = $ledger->getProperty($name);
            $property->setAccessible(true);
            $property->setValue(null, []);
        }
    }

    private function createBooksTables(): void
    {
        Schema::dropIfExists('company_journal_lines');
        Schema::dropIfExists('company_journal_entries');
        Schema::dropIfExists('company_books_locks');
        Schema::dropIfExists('company_gl_accounts');
        Schema::dropIfExists('company_expenses');
        Schema::dropIfExists('company_suppliers');
        Schema::dropIfExists('company_expense_payments');
        Schema::dropIfExists('company_profiles');
        Schema::dropIfExists('fiscal_years');
        Schema::dropIfExists('users');

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('profession')->nullable();
            $table->string('tier')->nullable();
            $table->boolean('company_books_enabled')->default(false);
            $table->boolean('must_verify_email')->default(false);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('fiscal_years', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->integer('year');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('company_profiles', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('legal_name');
            $table->string('registration_number');
            $table->text('registered_office');
            $table->unsignedSmallInteger('financial_year_end_month')->default(12);
            $table->unsignedSmallInteger('financial_year_end_day')->default(31);
            $table->date('first_period_start');
            $table->date('first_period_end');
            $table->string('vat_status')->default('article_10');
            $table->string('vat_number')->nullable();
            $table->string('vat_filing_frequency')->default('quarterly');
            $table->string('bank_name')->nullable();
            $table->string('bank_iban')->nullable();
            $table->decimal('share_capital_eur', 12, 2)->default(1200);
            $table->date('share_capital_received_at')->nullable();
            $table->text('payment_instructions')->nullable();
            $table->string('logo_path')->nullable();
            $table->timestamps();
        });

        Schema::create('company_suppliers', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name');
            $table->string('vat_number')->nullable();
            $table->string('email')->nullable();
            $table->string('country')->nullable();
            $table->text('address')->nullable();
            $table->string('default_category')->nullable();
            $table->timestamps();
        });

        Schema::create('company_expense_payments', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('paid_on');
            $table->string('reference')->nullable();
            $table->string('kind')->default('director_refund');
            $table->decimal('amount', 12, 2);
            $table->string('proof_path')->nullable();
            $table->timestamps();
        });

        Schema::create('company_expenses', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_supplier_id')->nullable();
            $table->unsignedBigInteger('company_expense_payment_id')->nullable();
            $table->date('expense_date');
            $table->string('category')->default('software');
            $table->text('description');
            $table->string('supplier_invoice_number')->nullable();
            $table->decimal('amount', 12, 2);
            $table->decimal('vat_amount', 12, 2)->default(0);
            $table->boolean('is_reverse_charge')->default(false);
            $table->string('funded_by')->default('company');
            $table->date('director_refunded_at')->nullable();
            $table->string('refund_reference')->nullable();
            $table->string('receipt_path')->nullable();
            $table->boolean('is_pre_incorporation')->default(false);
            $table->date('reversed_at')->nullable();
            $table->string('reversal_note')->nullable();
            $table->timestamps();
        });

        Schema::create('company_gl_accounts', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('account_code');
            $table->string('name');
            $table->string('type');
            $table->string('balance_sheet_category')->nullable();
            $table->string('pl_group')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('company_books_locks', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->date('locked_through');
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('company_journal_entries', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('entry_date');
            $table->string('description');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_key')->nullable();
            $table->string('status')->default('posted');
            $table->timestamps();
        });

        Schema::create('company_journal_lines', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('gl_account_id');
            $table->unsignedBigInteger('company_client_id')->nullable();
            $table->string('side');
            $table->decimal('amount', 14, 2);
            $table->string('memo')->nullable();
            $table->unsignedBigInteger('bank_statement_line_id')->nullable();
            $table->timestamps();
        });
    }
}
