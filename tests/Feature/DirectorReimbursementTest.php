<?php

namespace Tests\Feature;

use App\Models\ClinicalAttachment;
use App\Models\ClinicalLibraryDocument;
use App\Models\CompanyBooksLock;
use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanyGlAccount;
use App\Models\CompanyJournalEntry;
use App\Models\CompanyJournalLine;
use App\Models\CompanyProfile;
use App\Models\CompanySupplier;
use App\Models\User;
use App\Support\CatalogColumns;
use App\Support\CompanyLedger;
use App\Support\DirectorReimbursement;
use App\Support\FiscalYearGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use Symfony\Component\Process\Process;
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
        $page->assertSee('data-max-bytes="'.DirectorReimbursement::receiptMaxBytes().'"', false);
        $page->assertSee('data-max-label="'.DirectorReimbursement::receiptMaxLabel().'"', false);
        $page->assertSee('up to '.DirectorReimbursement::receiptMaxLabel(), false);
        $page->assertSee('id="reimbursementClientError"', false);
        $page->assertSee('The PDF is larger than ', false);
        $this->assertStringNotContainsString("setAttribute('data-pb-submitting'", $page->getContent());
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
        $director = CompanySupplier::where('user_id', 1)->where('id', $expense->company_supplier_id)->firstOrFail();
        $this->assertSame('Nicholas', $director->name);
        $this->assertNull($director->vat_number);
        $this->assertSame(0, CompanySupplier::where('user_id', 2)->count());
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

        $list = $this->actingAs($user)->get('/company/expenses');
        $list->assertOk();
        $list->assertSee('Nicholas', false);
        $list->assertSee('November bills', false);
        $list->assertDontSee('No supplier', false);
        $list->assertDontSee('not on a supplier', false);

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
        $ownSupplier = CompanySupplier::where('user_id', 1)->firstOrFail();
        $theirSupplier = CompanySupplier::where('user_id', 2)->firstOrFail();
        $this->assertSame('Nicholas', $ownSupplier->name);
        $this->assertSame('Someone else', $theirSupplier->name);
        $this->assertSame((int) $ownSupplier->id, (int) CompanyExpense::where('user_id', 1)->value('company_supplier_id'));
        $this->assertSame((int) $theirSupplier->id, (int) CompanyExpense::where('user_id', 2)->value('company_supplier_id'));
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

    public function test_a_saved_reimbursement_is_allocated_when_the_list_or_chart_is_read(): void
    {
        $user = $this->companyUser(1, '  Nicholas  ');
        $this->companyUser(2, 'Someone else');
        $this->profileFor(1);
        $this->profileFor(2);
        $this->assertSame('Nicholas', DirectorReimbursement::labelFor('  Nicholas  '));
        $this->assertSame('Director', DirectorReimbursement::labelFor('   '));

        $trade = CompanySupplier::create([
            'user_id' => 1,
            'name' => 'Google Ireland Limited',
            'vat_number' => 'IE6388047V',
        ]);
        $bare = CompanyExpense::create([
            'user_id' => 1,
            'company_supplier_id' => null,
            'expense_date' => '2026-11-18',
            'category' => 'software',
            'description' => 'Hosting with no supplier',
            'amount' => 12.00,
            'vat_amount' => 0,
            'funded_by' => 'company',
            'receipt_path' => 'tenants/1/company/receipts/hosting.pdf',
        ]);
        $saved = $this->savedReimbursement(1, 'November bills', '2026-11-20', 18.50);
        $other = $this->savedReimbursement(2, 'Other director', '2026-11-21', 4.00);
        $this->assertSame(0, CompanyJournalEntry::count());

        $page = $this->actingAs($user)->get('/company/expenses?year=2026');
        $page->assertOk();
        $page->assertSee('Nicholas', false);
        $page->assertSee('November bills', false);
        $page->assertSee('Hosting with no supplier', false);
        $page->assertSee('No supplier', false);
        $page->assertSee('1 expense is not on a supplier yet', false);
        $page->assertDontSee('Other director', false);

        $saved->refresh();
        $bare->refresh();
        $other->refresh();
        $this->assertSame('18.50', number_format((float) $saved->amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $saved->vat_amount, 2, '.', ''));
        $this->assertSame('2026-11-20', $saved->expense_date->format('Y-m-d'));
        $this->assertSame('2026-11-20', $saved->director_refunded_at->format('Y-m-d'));
        $this->assertSame('November bills', $saved->refund_reference);
        $this->assertNotSame((int) $trade->id, (int) $saved->company_supplier_id);
        $director = CompanySupplier::where('user_id', 1)->where('id', $saved->company_supplier_id)->firstOrFail();
        $this->assertSame('Nicholas', $director->name);
        $this->assertNull($director->vat_number);
        $this->assertNull($bare->company_supplier_id);
        $this->assertSame('12.00', number_format((float) $bare->amount, 2, '.', ''));
        $this->assertNull($other->company_supplier_id);
        $this->assertSame(0, CompanyJournalEntry::count());
        $this->assertSame('18.50', number_format((float) CompanyExpensePayment::where('user_id', 1)->value('amount'), 2, '.', ''));

        $again = $this->savedReimbursement(1, 'Chart read', '2026-11-22', 6.00);
        $this->forgetGuards();
        $this->actingAs($user)->get('/company/accounts/chart')->assertOk();
        $again->refresh();
        $this->assertSame((int) $director->id, (int) $again->company_supplier_id);
        $this->assertSame('6.00', number_format((float) $again->amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $again->vat_amount, 2, '.', ''));
        $this->assertSame('2026-11-22', $again->expense_date->format('Y-m-d'));
        $this->assertSame('2026-11-22', $again->director_refunded_at->format('Y-m-d'));
        $this->assertSame(0, CompanyJournalEntry::count());
        $this->assertNull($other->fresh()->company_supplier_id);
    }

    public function test_a_reimbursement_is_not_attached_to_a_trade_supplier_with_the_directors_name(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);
        $trade = CompanySupplier::create([
            'user_id' => 1,
            'name' => 'Nicholas',
            'vat_number' => 'IE6388047V',
        ]);
        CompanyExpense::create([
            'user_id' => 1,
            'company_supplier_id' => $trade->id,
            'expense_date' => '2026-11-02',
            'category' => 'software',
            'description' => 'Cursor subscription',
            'amount' => 20,
            'vat_amount' => 0,
            'funded_by' => 'company',
        ]);
        $saved = $this->savedReimbursement(1, 'November bills', '2026-11-20', 18.50);

        $page = $this->actingAs($user)->get('/company/expenses');
        $page->assertOk();
        $page->assertSee('Nicholas (director)', false);
        $page->assertSee('Cursor subscription', false);
        $page->assertDontSee('No supplier', false);

        $saved->refresh();
        $this->assertNotSame((int) $trade->id, (int) $saved->company_supplier_id);
        $director = CompanySupplier::where('user_id', 1)->where('id', $saved->company_supplier_id)->firstOrFail();
        $this->assertSame('Nicholas (director)', $director->name);
        $this->assertNull($director->vat_number);
        $this->assertSame((int) $trade->id, (int) CompanyExpense::where('user_id', 1)->where('description', 'Cursor subscription')->value('company_supplier_id'));
        $this->assertSame(0, CompanyJournalEntry::count());

        $plain = CompanySupplier::create([
            'user_id' => 1,
            'name' => 'Nicholas (director)',
        ]);
        CompanyExpense::create([
            'user_id' => 1,
            'company_supplier_id' => $plain->id,
            'expense_date' => '2026-11-03',
            'category' => 'software',
            'description' => 'A bill with no VAT number',
            'amount' => 9,
            'vat_amount' => 0,
            'funded_by' => 'company',
        ]);
        $second = $this->savedReimbursement(1, 'December bills', '2026-11-25', 7.25);
        $this->actingAs($user)->get('/company/expenses')->assertOk();
        $second->refresh();
        $this->assertNotSame((int) $plain->id, (int) $second->company_supplier_id);
        $this->assertNotSame((int) $trade->id, (int) $second->company_supplier_id);
        $kept = CompanySupplier::where('user_id', 1)->where('id', $second->company_supplier_id)->firstOrFail();
        $this->assertSame('Nicholas — director reimbursement', $kept->name);
        $this->assertNull($kept->vat_number);
        $this->assertSame('7.25', number_format((float) $second->amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $second->vat_amount, 2, '.', ''));
    }

    public function test_a_closed_year_shows_the_director_without_rewriting_the_reimbursement(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);
        $saved = $this->savedReimbursement(1, 'November bills', '2026-11-20', 18.50);
        $this->closeYear(1, 2026);
        $this->forgetGuards();

        $page = $this->actingAs($user)->get('/company/expenses');
        $page->assertOk();
        $page->assertSee('Nicholas', false);
        $page->assertSee('November bills', false);
        $page->assertDontSee('No supplier', false);
        $page->assertDontSee('not on a supplier', false);

        $saved->refresh();
        $this->assertNull($saved->company_supplier_id);
        $this->assertSame('18.50', number_format((float) $saved->amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $saved->vat_amount, 2, '.', ''));
        $this->assertSame('2026-11-20', $saved->expense_date->format('Y-m-d'));
        $this->assertSame('2026-11-20', $saved->director_refunded_at->format('Y-m-d'));
        $this->assertSame('November bills', $saved->refund_reference);
        $this->assertSame(0, CompanyJournalEntry::count());
        $this->assertSame(0, CompanySupplier::where('user_id', 1)->count());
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

    public function test_a_pdf_the_size_of_the_office_sheet_posts_with_no_vat(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);
        $bytes = 2728932;
        $this->assertGreaterThan(2 * 1024 * 1024, $bytes);
        $this->assertLessThan(DirectorReimbursement::receiptMaxBytes(), $bytes);
        $pdf = $this->pdfOfSize($bytes);

        $this->actingAs($user)->post('/company/expenses/director-reimbursement', [
            'description' => 'Office bills August to November',
            'paid_on' => '2026-11-20',
            'amount' => '74.86',
            'receipt' => UploadedFile::fake()->createWithContent('office.pdf', $pdf),
        ])->assertRedirect('/company/expenses');

        $rows = CompanyExpense::where('user_id', 1)->get();
        $this->assertCount(1, $rows);
        $expense = $rows->first();
        $this->assertSame('general', $expense->category);
        $this->assertSame('director', $expense->funded_by);
        $this->assertSame('74.86', number_format((float) $expense->amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $expense->vat_amount, 2, '.', ''));
        $this->assertSame(1, CompanyExpensePayment::where('user_id', 1)->count());
        $this->assertSame($bytes, strlen((string) Storage::disk('local')->get($expense->receipt_path)));
    }

    public function test_an_eight_megabyte_pdf_posts_and_a_larger_one_is_explained(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);
        $limit = DirectorReimbursement::receiptMaxBytes();
        $pdf = $this->pdfOfSize($limit);

        $this->actingAs($user)->post('/company/expenses/director-reimbursement', [
            'description' => 'Eight megabyte bill',
            'paid_on' => '2026-11-20',
            'amount' => '18.50',
            'receipt' => UploadedFile::fake()->createWithContent('eight.pdf', $pdf),
        ])->assertRedirect('/company/expenses');

        $this->assertSame(1, CompanyExpense::where('user_id', 1)->count());
        $expense = CompanyExpense::where('user_id', 1)->firstOrFail();
        $this->assertSame('0.00', number_format((float) $expense->vat_amount, 2, '.', ''));
        $this->assertSame('general', $expense->category);
        $this->assertSame(1, CompanyExpensePayment::where('user_id', 1)->count());
        $this->assertSame($limit, strlen((string) Storage::disk('local')->get($expense->receipt_path)));

        $page = $this->actingAs($user)->from('/company/expenses/director-reimbursement')
            ->followingRedirects()
            ->post('/company/expenses/director-reimbursement', [
                'description' => 'Too big',
                'paid_on' => '2026-11-21',
                'amount' => '9.00',
                'receipt' => UploadedFile::fake()->createWithContent('over.pdf', $this->pdfOfSize($limit + 1)),
            ]);
        $page->assertOk();
        $page->assertSee(DirectorReimbursement::receiptTooLargeMessage());

        $this->assertSame(1, CompanyExpense::where('user_id', 1)->count());
        $this->assertSame(1, CompanyExpensePayment::where('user_id', 1)->count());
        $this->assertSame('Eight megabyte bill', CompanyExpense::where('user_id', 1)->value('description'));
        $this->assertMatchesRegularExpression(
            '/<button[^>]*id="reimbursementSubmit"[^>]*>Post reimbursement<\/button>/',
            $page->getContent()
        );
    }

    public function test_php_accepts_an_eight_megabyte_pdf_without_lowering_other_uploads(): void
    {
        $this->assertSame(8192, DirectorReimbursement::RECEIPT_MAX_KILOBYTES);
        $this->assertSame('8MB', DirectorReimbursement::receiptMaxLabel());

        $kilobytes = [
            DirectorReimbursement::RECEIPT_MAX_KILOBYTES,
            ClinicalAttachment::MAX_KILOBYTES,
            ClinicalLibraryDocument::MAX_KILOBYTES,
        ];
        foreach ([
            app_path('Http/Controllers/Company/ExpenseController.php'),
            app_path('Http/Controllers/Company/PersonalReceiptController.php'),
        ] as $path) {
            preg_match_all("/'(?:receipt|invoice|proof)' => '[^'\\n]*max:(\\d+)/", file_get_contents($path), $found);
            $this->assertNotEmpty($found[1], $path);
            foreach ($found[1] as $limit) {
                $this->assertGreaterThanOrEqual(8192, (int) $limit, $path);
                $kilobytes[] = (int) $limit;
            }
        }
        foreach ([
            app_path('Http/Controllers/Pro/Engineer/DocumentController.php'),
            app_path('Http/Controllers/Pro/Architect/DocumentController.php'),
        ] as $path) {
            preg_match_all('/max:(\d+)/', file_get_contents($path), $found);
            $this->assertNotEmpty($found[1], $path);
            foreach ($found[1] as $limit) {
                $kilobytes[] = (int) $limit;
            }
        }

        $ini = file_get_contents(base_path('docker/uploads.ini'));
        $upload = $this->iniBytes($ini, 'upload_max_filesize');
        $post = $this->iniBytes($ini, 'post_max_size');
        $largest = max($kilobytes) * 1024;
        $this->assertGreaterThanOrEqual($largest, $upload);
        $this->assertGreaterThan($largest, $post);
        $this->assertGreaterThanOrEqual(DirectorReimbursement::receiptMaxBytes(), $upload);
        $docker = file_get_contents(base_path('Dockerfile'));
        $this->assertStringContainsString('docker/uploads.ini', $docker);
        $this->assertStringContainsString('/usr/local/etc/php/conf.d/uploads.ini', $docker);
    }

    public function test_an_oversized_pdf_does_not_leave_the_button_posting(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        $this->assertNotSame('', $node, 'node is required to run the reimbursement form script');

        $process = new Process([$node, base_path('tests/js/director-reimbursement-form.test.cjs')]);
        $process->setTimeout(20);
        $process->mustRun();

        $this->assertStringContainsString('reimbursement form ok', $process->getOutput());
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

    private function pdfOfSize(int $bytes): string
    {
        $pdf = $this->miniPdf('Director reimbursement');
        if (strlen($pdf) >= $bytes) {
            return $pdf;
        }

        return $pdf.str_repeat("\n", $bytes - strlen($pdf));
    }

    private function iniBytes(string $ini, string $key): int
    {
        $this->assertSame(1, preg_match('/'.$key.'\s*=\s*(\d+)\s*([KMG])?/i', $ini, $found), $key);
        $amount = (int) $found[1];
        $unit = strtoupper($found[2] ?? '');

        return match ($unit) {
            'G' => $amount * 1024 * 1024 * 1024,
            'M' => $amount * 1024 * 1024,
            'K' => $amount * 1024,
            default => $amount,
        };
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

    private function savedReimbursement(int $userId, string $description, string $paidOn, float $amount): CompanyExpense
    {
        $reference = mb_substr($description, 0, 120);
        $payment = CompanyExpensePayment::create([
            'user_id' => $userId,
            'paid_on' => $paidOn,
            'reference' => $reference,
            'amount' => $amount,
            'proof_path' => null,
            'kind' => CompanyExpensePayment::KIND_DIRECTOR,
        ]);

        return CompanyExpense::create([
            'user_id' => $userId,
            'company_supplier_id' => null,
            'company_expense_payment_id' => $payment->id,
            'expense_date' => $paidOn,
            'category' => 'general',
            'description' => $description,
            'supplier_invoice_number' => null,
            'amount' => $amount,
            'vat_amount' => 0,
            'is_reverse_charge' => false,
            'funded_by' => 'director',
            'director_refunded_at' => $paidOn,
            'refund_reference' => $reference,
            'receipt_path' => 'tenants/'.$userId.'/company/receipts/saved.pdf',
        ]);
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

        CatalogColumns::forget();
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
