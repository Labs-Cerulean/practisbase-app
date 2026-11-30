<?php

namespace Tests\Feature;

use App\Models\CompanyBankStatementLine;
use App\Models\CompanyBooksLock;
use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanyGlAccount;
use App\Models\CompanyInvoice;
use App\Models\CompanyJournalEntry;
use App\Models\CompanyJournalLine;
use App\Models\CompanyProfile;
use App\Models\Expense;
use App\Models\User;
use App\Support\CompanyLedger;
use App\Support\CompanyVatReturn;
use App\Support\ExpenseTreatment;
use App\Support\FiscalYearGuard;
use App\Support\OfficeReimbursementClaim;
use App\Support\PdfPlainText;
use App\Support\VatPeriodSummary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use ReflectionClass;
use Tests\TestCase;

class MealVatTest extends TestCase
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

    public function test_a_meal_keeps_vat_in_the_cost_and_off_input_vat(): void
    {
        $lines = CompanyLedger::expenseJournalLines(10.00, 1.80, false, 'company', 'meals', 'Client lunch');
        $this->assertSame('6080', $lines[0]['account_code']);
        $this->assertSame(11.80, $lines[0]['amount']);
        $this->assertSame('1000', $lines[1]['account_code']);
        $this->assertSame(11.80, $lines[1]['amount']);
        $this->assertCount(2, $lines);
        $this->assertFalse(collect($lines)->contains(fn ($line) => $line['account_code'] === '1200'));

        $blockedReverseCharge = CompanyLedger::expenseJournalLines(10.00, 1.80, true, 'company', 'meals', 'Client lunch');
        $this->assertSame('6080', $blockedReverseCharge[0]['account_code']);
        $this->assertSame(10.00, $blockedReverseCharge[0]['amount']);
        $this->assertSame('1000', $blockedReverseCharge[1]['account_code']);
        $this->assertSame(10.00, $blockedReverseCharge[1]['amount']);
        $this->assertCount(2, $blockedReverseCharge);

        $travel = CompanyLedger::expenseJournalLines(10.00, 1.80, false, 'director', 'travel', 'Train');
        $this->assertSame('6060', $travel[0]['account_code']);
        $this->assertSame(10.00, $travel[0]['amount']);
        $this->assertSame('1200', $travel[1]['account_code']);
        $this->assertSame(1.80, $travel[1]['amount']);
        $this->assertSame('2300', $travel[2]['account_code']);
        $this->assertSame(11.80, $travel[2]['amount']);

        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);
        $this->actingAs($user)->post('/company/expenses', [
            'expense_date' => '2026-11-13',
            'category' => 'meals',
            'description' => 'Client lunch',
            'amount' => 10,
            'vat_amount' => 1.80,
            'funded_by' => 'company',
            'supplier_mode' => 'new',
            'supplier_name' => 'Fitra',
            'is_reverse_charge' => '1',
        ])->assertSessionHasErrors('is_reverse_charge');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());

        $this->actingAs($user)->post('/company/expenses', [
            'expense_date' => '2026-11-13',
            'category' => 'meals',
            'description' => 'Client lunch',
            'amount' => 10,
            'vat_amount' => 1.80,
            'funded_by' => 'company',
            'supplier_mode' => 'new',
            'supplier_name' => 'Fitra',
        ])->assertRedirect('/company/expenses');

        $meal = CompanyExpense::where('user_id', 1)->firstOrFail();
        $this->assertSame('meals', $meal->category);
        $this->assertSame('10.00', number_format((float) $meal->amount, 2, '.', ''));
        $this->assertSame('1.80', number_format((float) $meal->vat_amount, 2, '.', ''));
        $this->assertSame(11.80, $meal->cashTotal());
        $this->assertSame(11.80, $this->amountOn($meal, '6080', 'debit'));
        $this->assertSame(0.0, $this->amountOn($meal, '1200', 'debit'));

        CompanyExpense::create([
            'user_id' => 1,
            'expense_date' => '2026-11-02',
            'category' => 'software',
            'description' => 'Cursor',
            'amount' => 20,
            'vat_amount' => 3.60,
            'funded_by' => 'company',
        ]);
        CompanyInvoice::create([
            'user_id' => 1,
            'document_number' => 'CL-RFP-1',
            'issue_date' => '2026-11-01',
            'type' => 'rfp',
            'status' => 'issued',
            'subtotal' => 100,
            'vat_total' => 0,
            'total' => 100,
        ]);

        $return = $this->vatReturn(1);
        $this->assertSame(1.80, $return['blocked_meal_vat']);
        $this->assertSame(3.60, $return['local_input_vat']);
        $this->assertSame(3.60, $return['input_vat']);
        $this->assertSame(0.0, $return['taxable_supplies']);
        $this->assertSame(1, $return['open_rfp_count']);
        $this->assertSame(100.0, $return['open_rfp_total']);

        $create = $this->actingAs($user)->get('/company/expenses/create');
        $create->assertOk();
        $create->assertSee('>Meals<', false);
        $create->assertSee('id="mealGuide"', false);

        $compliance = $this->actingAs($user)->get('/company/compliance');
        $compliance->assertOk();
        $compliance->assertSee('Meal VAT of €1.80 is blocked');

        $this->closeYear(1, 2026);
        $this->forgetGuards();
        $this->actingAs($user)->post('/company/expenses', [
            'expense_date' => '2026-11-14',
            'category' => 'meals',
            'description' => 'Another lunch',
            'amount' => 8,
            'vat_amount' => 1.44,
            'funded_by' => 'company',
            'supplier_mode' => 'existing',
            'company_supplier_id' => $meal->company_supplier_id,
        ])->assertSessionHasErrors('expense_date');
        $this->assertSame(2, CompanyExpense::where('user_id', 1)->count());
    }

    public function test_a_saved_expense_can_move_to_meals_and_back(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->companyUser(2, 'Someone else');
        $this->profileFor(1);
        $expense = CompanyExpense::create([
            'user_id' => 1,
            'expense_date' => '2026-11-13',
            'category' => 'travel',
            'description' => 'Client lunch posted as travel',
            'amount' => 10,
            'vat_amount' => 1.80,
            'funded_by' => 'director',
            'receipt_path' => 'tenants/1/company/receipts/lunch.pdf',
        ]);
        CompanyLedger::postExpense($expense);
        $credit = CompanyJournalLine::where('user_id', 1)->where('side', 'credit')->firstOrFail();
        $statement = CompanyBankStatementLine::create([
            'user_id' => 1,
            'statement_date' => '2026-11-13',
            'description' => 'LUNCH',
            'amount' => -11.80,
            'status' => 'matched',
            'matched_journal_line_id' => $credit->id,
        ]);
        $credit->update(['bank_statement_line_id' => $statement->id]);

        $this->actingAs($this->user(2))->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-11-13',
            'description' => 'Client lunch posted as travel',
            'category' => 'meals',
        ])->assertNotFound();
        $this->assertSame('travel', $expense->fresh()->category);

        $this->actingAs($user)->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-11-13',
            'description' => 'Client lunch',
            'category' => 'meals',
        ])->assertRedirect();

        $expense->refresh();
        $this->assertSame('meals', $expense->category);
        $this->assertSame('10.00', number_format((float) $expense->amount, 2, '.', ''));
        $this->assertSame('1.80', number_format((float) $expense->vat_amount, 2, '.', ''));
        $this->assertSame('director', $expense->funded_by);
        $this->assertSame('tenants/1/company/receipts/lunch.pdf', $expense->receipt_path);
        $this->assertSame(11.80, $this->amountOn($expense, '6080', 'debit'));
        $this->assertSame(0.0, $this->amountOn($expense, '1200', 'debit'));
        $this->assertSame(0.0, $this->amountOn($expense, '6060', 'debit'));
        $bank = CompanyJournalLine::where('user_id', 1)
            ->where('side', 'credit')
            ->where('bank_statement_line_id', $statement->id)
            ->firstOrFail();
        $this->assertSame(11.80, (float) $bank->amount);
        $this->assertSame('director', $bank->memo);
        $this->assertSame($bank->id, (int) $statement->fresh()->matched_journal_line_id);

        $this->actingAs($user)->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-11-13',
            'description' => 'Client lunch',
            'category' => 'office',
        ])->assertRedirect();
        $expense->refresh();
        $this->assertSame('office', $expense->category);
        $this->assertSame(10.00, $this->amountOn($expense, '6030', 'debit'));
        $this->assertSame(1.80, $this->amountOn($expense, '1200', 'debit'));
        $this->assertSame('10.00', number_format((float) $expense->amount, 2, '.', ''));
        $this->assertSame('1.80', number_format((float) $expense->vat_amount, 2, '.', ''));

        $page = $this->actingAs($user)->get('/company/expenses');
        $page->assertOk();
        $page->assertSee('Meals');
        $page->assertSee('name="category"', false);
    }

    public function test_a_category_change_is_refused_when_the_books_or_a_later_posting_cannot_move(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->profileFor(1);
        $expense = CompanyExpense::create([
            'user_id' => 1,
            'expense_date' => '2026-11-13',
            'category' => 'general',
            'description' => 'Lunch',
            'amount' => 4,
            'vat_amount' => 0.72,
            'funded_by' => 'company',
        ]);
        CompanyLedger::postExpense($expense);

        $this->actingAs($user)->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-12-01',
            'description' => 'Lunch',
            'category' => 'meals',
        ])->assertSessionHasErrors('expense_date');
        $this->assertSame('general', $expense->fresh()->category);

        $this->closeYear(1, 2026);
        $this->forgetGuards();
        $this->actingAs($user)->from('/company/expenses')->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-11-13',
            'description' => 'Lunch',
            'category' => 'meals',
        ])->assertSessionHasErrors('books');
        $this->assertSame('general', $expense->fresh()->category);
        $this->assertSame(0.72, $this->amountOn($expense, '1200', 'debit'));

        DB::table('fiscal_years')->delete();
        $this->forgetGuards();
        CompanyBooksLock::create([
            'user_id' => 1,
            'locked_through' => '2026-11-30',
        ]);
        $this->actingAs($user)->from('/company/expenses')->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-11-13',
            'description' => 'Lunch',
            'category' => 'marketing',
        ])->assertSessionHasErrors('books');
        $this->assertSame('general', $expense->fresh()->category);

        CompanyBooksLock::where('user_id', 1)->delete();
        $expense->update([
            'funded_by' => 'director',
            'director_refunded_at' => '2026-11-01',
        ]);
        $this->actingAs($user)->from('/company/expenses')->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-11-13',
            'description' => 'Lunch',
            'category' => 'meals',
        ])->assertSessionHasErrors('expense_date');
        $this->assertSame('general', $expense->fresh()->category);

        $expense->update(['director_refunded_at' => null, 'funded_by' => 'company']);
        CompanyLedger::reverseExpense($expense->fresh(), '2026-11-20', 'Wrong category');
        $this->actingAs($user)->post('/company/expenses/'.$expense->id.'/correct', [
            'expense_date' => '2026-11-13',
            'description' => 'Lunch',
            'category' => 'meals',
        ])->assertRedirect();
        $expense->refresh();
        $this->assertSame('meals', $expense->category);
        $this->assertSame('4.00', number_format((float) $expense->amount, 2, '.', ''));
        $reversal = CompanyJournalEntry::where('user_id', 1)
            ->where('source_key', 'company_expense:'.$expense->id.':reversal')
            ->firstOrFail();
        $reversalMeals = CompanyJournalLine::where('journal_entry_id', $reversal->id)
            ->where('side', 'credit')
            ->whereHas('account', fn ($q) => $q->where('user_id', 1)->where('account_code', '6080'))
            ->firstOrFail();
        $this->assertSame(4.72, (float) $reversalMeals->amount);

        $computer = CompanyExpense::create([
            'user_id' => 1,
            'expense_date' => '2026-11-02',
            'category' => 'software',
            'description' => 'Not a computer',
            'amount' => 5,
            'vat_amount' => 0,
            'funded_by' => 'company',
        ]);
        $this->actingAs($user)->from('/company/expenses')->post('/company/expenses/'.$computer->id.'/correct', [
            'expense_date' => '2026-11-02',
            'description' => 'Not a computer',
            'category' => 'computer',
        ])->assertSessionHasErrors('category');
        $this->assertSame('software', $computer->fresh()->category);
    }

    public function test_the_office_reimbursement_sheet_posts_its_lines_and_refunds_the_director(): void
    {
        $user = $this->companyUser(1, 'Nicholas');
        $this->companyUser(2, 'Someone else');
        $this->profileFor(1);

        $gross = 0.0;
        $reimbursable = 0.0;
        foreach (OfficeReimbursementClaim::lines() as $line) {
            $gross += $line['gross'];
            $reimbursable += $line['reimbursable'];
            $this->assertSame(round($line['gross'] * 0.20, 2), $line['reimbursable']);
        }
        $this->assertSame(OfficeReimbursementClaim::GROSS_TOTAL, round($gross, 2));
        $this->assertSame(OfficeReimbursementClaim::REIMBURSABLE_TOTAL, round($reimbursable, 2));
        $summary = 0.0;
        foreach (OfficeReimbursementClaim::summaries() as $row) {
            $summary += $row['reimbursable'];
        }
        $this->assertSame(74.86, round($summary, 2));

        $page = $this->actingAs($user)->get('/company/expenses/office-reimbursement');
        $page->assertOk();
        $page->assertSee('44224956');
        $page->assertSee('103054668');
        $page->assertSee('AT0750676');
        $page->assertSee('€74.86');
        $page->assertSee('GO plc — Internet (Acc: 41117188)', false);
        $page->assertSee('End of July to End of September');
        $page->assertSee(OfficeReimbursementClaim::REFERENCE);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="receipt"[^>]*required/', $page->getContent());

        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-11-01',
        ])->assertSessionHasErrors('paid_on');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());

        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-12-01',
        ])->assertSessionHasErrors('paid_on');

        Carbon::setTestNow('2026-10-31');
        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-10-31',
        ])->assertSessionHasErrors('paid_on');
        Carbon::setTestNow('2026-11-30');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());

        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-11-30',
            'receipt' => UploadedFile::fake()->createWithContent('other.pdf', $this->miniPdf('not the sheet')),
        ])->assertSessionHasErrors('receipt');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());

        $real = '/cursor/stores/bc-055428f9-9b58-46c6-99c8-8717d08bc5aa/media/cerulean-office-reimbursement-aug-nov-2026.pdf';
        $pdf = is_file($real)
            ? file_get_contents($real)
            : $this->miniPdf('HOME OFFICE EXPENSE REIMBURSEMENT Cerulean 74.86 44224956 103054668 104636088 AT0738893');
        $this->assertTrue(OfficeReimbursementClaim::matchesSheet(PdfPlainText::fromBinary($pdf)));

        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-11-30',
            'receipt' => UploadedFile::fake()->createWithContent('cerulean-office-reimbursement-aug-nov-2026.pdf', $pdf),
        ])->assertRedirect('/company/expenses');

        $rows = CompanyExpense::where('user_id', 1)->orderBy('id')->get();
        $this->assertCount(9, $rows);
        $this->assertSame(0, CompanyExpense::where('user_id', 2)->count());
        $this->assertSame(74.86, round((float) $rows->sum('amount'), 2));
        $this->assertSame(0.0, round((float) $rows->sum('vat_amount'), 2));
        $receipt = null;
        foreach (OfficeReimbursementClaim::lines() as $line) {
            $row = $rows->firstWhere('supplier_invoice_number', $line['invoice_number']);
            $this->assertNotNull($row, $line['invoice_number']);
            $this->assertSame($line['expense_date'], $row->expense_date->format('Y-m-d'));
            $this->assertSame($line['reimbursable'], (float) $row->amount);
            $this->assertSame('office', $row->category);
            $this->assertSame('director', $row->funded_by);
            $this->assertSame(1, (int) $row->user_id);
            $this->assertStringContainsString($line['description'], $row->description);
            $this->assertStringContainsString(number_format($line['gross'], 2, '.', ''), $row->description);
            $this->assertNotNull($row->receipt_path);
            $receipt = $row->receipt_path;
            $this->assertSame(0.0, $this->amountOn($row, '1200', 'debit'));
            $this->assertSame($line['reimbursable'], $this->amountOn($row, '6030', 'debit'));
        }
        $this->assertSame(1, $rows->pluck('receipt_path')->unique()->count());

        $payment = CompanyExpensePayment::where('user_id', 1)->firstOrFail();
        $this->assertSame('2026-11-30', $payment->paid_on->format('Y-m-d'));
        $this->assertSame(74.86, (float) $payment->amount);
        $this->assertSame(OfficeReimbursementClaim::REFERENCE, $payment->reference);
        $this->assertSame(CompanyExpensePayment::KIND_DIRECTOR, $payment->kind);
        $this->assertNull($payment->proof_path);
        $this->assertSame(9, CompanyExpense::where('user_id', 1)->where('company_expense_payment_id', $payment->id)->count());
        $this->assertNull(CompanyProfile::where('user_id', 1)->value('vat_number'));
        $this->assertSame('MT12826209', DB::table('company_suppliers')->where('user_id', 1)->where('name', 'GO plc')->value('vat_number'));
        $this->assertNull(DB::table('company_suppliers')->where('user_id', 1)->where('name', 'ARMS Ltd')->value('vat_number'));

        $return = $this->vatReturn(1);
        $this->assertSame(0.0, $return['local_input_vat']);
        $this->assertSame(0.0, $return['input_vat']);

        $served = $this->actingAs($user)->get('/company/expenses/'.$rows->first()->id.'/receipt');
        $served->assertOk();
        $this->assertSame($pdf, $served->streamedContent());
        $this->actingAs($this->user(2))->get('/company/expenses/'.$rows->first()->id.'/receipt')->assertNotFound();

        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-11-30',
        ])->assertSessionHasErrors('receipt');
        $this->assertSame(9, CompanyExpense::where('user_id', 1)->count());
        $this->assertSame($receipt, $rows->first()->fresh()->receipt_path);

        CompanyExpense::where('user_id', 1)->delete();
        CompanyExpensePayment::where('user_id', 1)->delete();
        $this->closeYear(1, 2026);
        $this->forgetGuards();
        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-11-30',
        ])->assertSessionHasErrors('books');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());

        DB::table('fiscal_years')->delete();
        $this->forgetGuards();
        CompanyBooksLock::create([
            'user_id' => 1,
            'locked_through' => '2026-11-30',
        ]);
        $this->actingAs($user)->post('/company/expenses/office-reimbursement', [
            'paid_on' => '2026-11-30',
        ])->assertSessionHasErrors('books');
        $this->assertSame(0, CompanyExpense::where('user_id', 1)->count());
    }

    public function test_the_sole_trader_article_10_worksheet_does_not_reclaim_meal_vat(): void
    {
        $this->companyUser(1, 'Nicholas');
        Schema::table('users', function ($table) {
            $table->string('vat_status')->nullable();
            $table->string('employment_type')->nullable();
            $table->boolean('max_ssc_paid')->default(false);
            $table->decimal('primary_salary', 12, 2)->default(0);
            $table->string('tax_computation')->nullable();
        });
        DB::table('users')->where('id', 1)->update([
            'vat_status' => 'article_10',
            'employment_type' => 'full_time',
            'tax_computation' => 'single',
        ]);
        Schema::create('expenses', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('expense_date');
            $table->string('category');
            $table->string('description');
            $table->decimal('amount', 12, 2);
            $table->decimal('vat_amount', 12, 2)->default(0);
            $table->decimal('business_use_percent', 8, 2)->nullable();
            $table->timestamps();
        });
        Schema::create('invoices', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('parent_document_id')->nullable();
            $table->string('type')->nullable();
            $table->date('issue_date')->nullable();
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('vat_total', 12, 2)->default(0);
            $table->string('invoice_number')->nullable();
            $table->timestamps();
        });
        Schema::create('tax_payments', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->integer('year');
            $table->string('payment_type');
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->timestamps();
        });
        Schema::create('capital_assets', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('purchase_date');
            $table->timestamps();
        });
        Schema::create('user_regime_segments', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('effective_from');
            $table->string('vat_status');
            $table->string('employment_type');
            $table->boolean('max_ssc_paid')->default(false);
            $table->decimal('primary_salary', 12, 2)->default(0);
            $table->string('tax_computation')->default('single');
            $table->timestamps();
        });

        Expense::create([
            'user_id' => 1,
            'expense_date' => '2026-11-13',
            'category' => 'meals',
            'description' => 'Client lunch',
            'amount' => 10,
            'vat_amount' => 1.80,
        ]);
        Expense::create([
            'user_id' => 1,
            'expense_date' => '2026-11-02',
            'category' => 'software',
            'description' => 'Cursor',
            'amount' => 20,
            'vat_amount' => 3.60,
        ]);

        $pack = VatPeriodSummary::forUser(User::findOrFail(1), 2026, null);
        $this->assertSame(3.60, $pack['input_vat']);
        $this->assertSame(1.80, $pack['blocked_meal_vat']);
        $this->assertSame(31.80, $pack['deductible_expenses']);
        $this->assertStringContainsString('1.80', $pack['lines']['Meal VAT blocked (in the cost, not reclaimed)']);
        $this->assertStringContainsString('3.60', $pack['lines']['Input VAT (reclaimable)']);

        $this->actingAs(User::findOrFail(1));
        view()->share('errors', new ViewErrorBag);
        $form = view('expenses.create', [
            'categories' => Expense::CATEGORIES,
            'user' => User::findOrFail(1),
            'capitalRates' => ExpenseTreatment::CAPITAL_RATES,
        ])->render();
        $this->assertStringContainsString('>Meals<', $form);
        $this->assertStringContainsString('VAT on a client meal or a staff meal is not reclaimable.', $form);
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

    /**
     * @return array<string, mixed>
     */
    private function vatReturn(int $userId): array
    {
        return CompanyVatReturn::build(
            $userId,
            ['key' => 'vat_first', 'label' => 'VAT', 'due' => '2027-10-15', 'hint' => ''],
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-11-30'),
            Carbon::parse('2026-08-01'),
            Carbon::parse('2027-08-31'),
            true,
            true
        );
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

    private function user(int $id): User
    {
        return User::findOrFail($id);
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

    private function createBooksTables(): void
    {
        Schema::dropIfExists('company_journal_lines');
        Schema::dropIfExists('company_bank_statement_lines');
        Schema::dropIfExists('company_journal_entries');
        Schema::dropIfExists('company_books_locks');
        Schema::dropIfExists('company_gl_accounts');
        Schema::dropIfExists('company_expenses');
        Schema::dropIfExists('company_invoices');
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

        Schema::create('company_invoices', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('document_number')->nullable();
            $table->date('issue_date');
            $table->string('type');
            $table->string('status')->default('issued');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('vat_total', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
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

        Schema::create('company_bank_statement_lines', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('statement_date');
            $table->string('description');
            $table->decimal('amount', 14, 2);
            $table->string('status')->default('unreconciled');
            $table->unsignedBigInteger('matched_journal_line_id')->nullable();
            $table->timestamps();
        });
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
}
