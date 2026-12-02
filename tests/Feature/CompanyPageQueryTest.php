<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\User;
use App\Support\CatalogColumns;
use App\Support\CompanyCorporateTax;
use App\Support\CompanyLedger;
use App\Support\FiscalYearGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

class CompanyPageQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $this->app->forgetInstance('encrypter');
        Carbon::setTestNow('2026-12-02');
        $this->forgetMemos();
        $this->createBooksTables();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->forgetMemos();
        parent::tearDown();
    }

    public function test_desk_and_accounts_query_counts(): void
    {
        $user = $this->companyUser(1);
        $this->profileFor(1);
        $this->postJournal(1, '2026-10-30', '1100', '4000', 1000, 'revenue');
        $this->postJournal(1, '2026-11-02', '6000', '1000', 200, 'software');
        $this->postJournal(1, '2026-06-01', '6000', '1000', 50, 'before-incorporation');
        CompanyCorporateTax::sync(1);

        $this->forgetMemos();

        $desk = $this->measured(fn () => $this->actingAs($user)->get('/company'));
        $this->forgetMemos();
        $accounts = $this->measured(fn () => $this->actingAs($user)->get('/company/accounts'));

        $desk['response']->assertOk();
        $accounts['response']->assertOk();
        $desk['response']->assertSee('520.00');
        $accounts['response']->assertSee('800.00');
        $accounts['response']->assertSee('280.00');
        $accounts['response']->assertSee('520.00');
        $accounts['response']->assertSee('Balanced');

        $this->assertSame(1, $desk['counts']['balance']);
        $this->assertSame(1, $desk['counts']['chart']);
        $this->assertSame(30, $desk['counts']['total']);
        $this->assertSame(1, $accounts['counts']['balance']);
        $this->assertSame(1, $accounts['counts']['chart']);
        $this->assertSame(22, $accounts['counts']['total']);

        $from = '2026-07-29';
        $to = '2026-12-02';
        $directPl = CompanyLedger::profitAndLoss(1, $from, $to);
        $directBs = CompanyLedger::balanceSheet(1, $to, $from, $directPl);
        $directTb = CompanyLedger::trialBalance(1, $to, $directBs['balances']);
        $this->forgetMemos();
        $pack = CompanyLedger::financialStatements(1, $from, $to, $to, $user);
        $this->assertSame($directPl['profit_before_tax'], $pack['profit_and_loss']['profit_before_tax']);
        $this->assertSame($directPl['tax_total'], $pack['profit_and_loss']['tax_total']);
        $this->assertSame($directPl['net_profit'], $pack['profit_and_loss']['net_profit']);
        $this->assertSame($directBs['totals'], $pack['balance_sheet']['totals']);
        $this->assertSame($directBs['balanced'], $pack['balance_sheet']['balanced']);
        $this->assertSame($directBs['outside_profit'], $pack['balance_sheet']['outside_profit']);
        $this->assertSame($directTb['total_debit'], $pack['trial_balance']['total_debit']);
        $this->assertSame($directTb['total_credit'], $pack['trial_balance']['total_credit']);
        $this->assertSame($directTb['rows'], $pack['trial_balance']['rows']);
        $this->assertSame(800.0, $pack['profit_and_loss']['profit_before_tax']);
        $this->assertSame(280.0, $pack['profit_and_loss']['tax_total']);
        $this->assertSame(520.0, $pack['profit_and_loss']['net_profit']);

        $this->forgetMemos();
        $narrowPl = CompanyLedger::profitAndLoss(1, $from, '2026-11-01');
        $narrowBs = CompanyLedger::balanceSheet(1, '2026-11-01', $from, $narrowPl);
        $this->forgetMemos();
        $narrow = CompanyLedger::financialStatements(1, $from, '2026-11-01', '2026-11-01', $user);
        $this->assertSame($narrowPl['net_profit'], $narrow['profit_and_loss']['net_profit']);
        $this->assertSame($narrowBs['totals'], $narrow['balance_sheet']['totals']);
        $this->assertSame($narrowBs['outside_profit'], $narrow['balance_sheet']['outside_profit']);
        $this->assertNotSame($pack['profit_and_loss']['net_profit'], $narrow['profit_and_loss']['net_profit']);

        $this->companyUser(2);
        $this->profileFor(2);
        $other = CompanyLedger::financialStatements(2, $from, $to, $to, User::findOrFail(2));
        $this->assertSame(0.0, $other['profit_and_loss']['net_profit']);
        $this->assertSame(0.0, $other['balance_sheet']['totals']['assets']);
    }

    public function test_a_page_that_posts_tax_still_shows_the_posted_figure(): void
    {
        $user = $this->companyUser(1);
        $this->profileFor(1);
        $this->postJournal(1, '2026-10-30', '1100', '4000', 1000, 'revenue');
        $this->postJournal(1, '2026-11-02', '6000', '1000', 200, 'software');
        $this->forgetMemos();

        $accounts = $this->measured(fn () => $this->actingAs($user)->get('/company/accounts'));
        $accounts['response']->assertOk();
        $accounts['response']->assertSee('800.00');
        $accounts['response']->assertSee('280.00');
        $accounts['response']->assertSee('520.00');
        $this->assertSame(1, $accounts['counts']['chart']);
        $this->assertSame(2, $accounts['counts']['balance']);
    }

    /**
     * @param  callable(): mixed  $callback
     * @return array{response: mixed, counts: array<string, int>, sql: list<string>}
     */
    private function measured(callable $callback): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });

        $response = $callback();

        $balance = 0;
        $chart = 0;
        foreach ($sql as $query) {
            $lower = strtolower(ltrim($query));
            if (! str_starts_with($lower, 'select')) {
                continue;
            }
            if (str_contains($query, 'company_journal_lines') && str_contains($lower, 'sum(')) {
                $balance++;
            }
            if (str_contains($query, 'company_gl_accounts') && ! str_contains($query, 'company_journal_lines')) {
                $chart++;
            }
        }

        return [
            'response' => $response,
            'counts' => [
                'total' => count($sql),
                'balance' => $balance,
                'chart' => $chart,
            ],
            'sql' => $sql,
        ];
    }

    private function postJournal(int $userId, string $date, string $debit, string $credit, float $amount, string $key): void
    {
        CompanyLedger::ensureChart(User::findOrFail($userId));
        CompanyLedger::post($userId, $date, $key, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount, 'memo' => $key],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount, 'memo' => $key],
        ], 'test', null, 'test:'.$userId.':'.$key);
    }

    private function companyUser(int $id): User
    {
        DB::table('users')->insert([
            'id' => $id,
            'name' => 'Nicholas',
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
            'registered_office' => 'Flat 6B, Marigold Court, Triq Carmelo Schembri, Mosta',
            'financial_year_end_month' => 12,
            'financial_year_end_day' => 31,
            'first_period_start' => '2026-07-29',
            'first_period_end' => '2026-12-31',
            'vat_status' => 'article_10',
            'vat_filing_frequency' => 'quarterly',
            'share_capital_eur' => 1200,
        ]);
    }

    private function createBooksTables(): void
    {
        Schema::dropIfExists('company_journal_lines');
        Schema::dropIfExists('company_journal_entries');
        Schema::dropIfExists('company_books_locks');
        Schema::dropIfExists('company_gl_accounts');
        Schema::dropIfExists('company_payments');
        Schema::dropIfExists('company_clients');
        Schema::dropIfExists('company_invoices');
        Schema::dropIfExists('company_expenses');
        Schema::dropIfExists('company_profiles');
        Schema::dropIfExists('tax_rates');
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

        Schema::create('tax_rates', function ($table) {
            $table->id();
            $table->integer('year');
            $table->string('type');
            $table->json('rates_json');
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

        Schema::create('company_clients', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('company_expenses', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('expense_date');
            $table->string('category')->default('software');
            $table->text('description')->nullable();
            $table->decimal('amount', 12, 2);
            $table->decimal('vat_amount', 12, 2)->default(0);
            $table->boolean('is_reverse_charge')->default(false);
            $table->string('funded_by')->nullable();
            $table->date('reversed_at')->nullable();
            $table->date('director_refunded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('company_invoices', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_client_id')->nullable();
            $table->unsignedBigInteger('parent_document_id')->nullable();
            $table->unsignedBigInteger('linked_document_id')->nullable();
            $table->string('type');
            $table->string('status')->default('issued');
            $table->date('issue_date');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('vat_total', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('amount_paid', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('company_payments', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_invoice_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->boolean('is_transfer')->default(false);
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

    private function forgetMemos(): void
    {
        CatalogColumns::forget();

        $years = (new ReflectionClass(FiscalYearGuard::class))->getProperty('closedYears');
        $years->setAccessible(true);
        $years->setValue(null, []);

        $ledger = new ReflectionClass(CompanyLedger::class);
        foreach (['computerDepreciationSynced', 'chartReadyForUser', 'reportMemo'] as $name) {
            $property = $ledger->getProperty($name);
            $property->setAccessible(true);
            $property->setValue(null, $name === 'reportMemo' ? null : []);
        }
    }
}
