<?php

namespace Tests\Feature;

use App\Support\CatalogColumns;
use App\Support\PlatformKpi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlatformKpiQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $this->app->forgetInstance('encrypter');
        Carbon::setTestNow('2026-12-02 12:00:00');
        CatalogColumns::forget();
        $this->createTables();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CatalogColumns::forget();
        parent::tearDown();
    }

    public function test_scalar_user_counts_are_one_query_and_keep_the_same_cohorts(): void
    {
        $this->insertUser(1, [
            'tier' => 'free',
            'created_at' => '2026-10-01 00:00:00',
            'credit_balance' => 0,
        ]);
        $this->insertUser(2, [
            'tier' => 'standard',
            'profession' => 'Architect',
            'employment_type' => 'full_time',
            'created_at' => '2026-11-30 12:00:00',
            'terms_accepted_at' => '2026-11-01 00:00:00',
            'beta_invite_code_id' => 5,
            'trial_ends_at' => '2027-01-01 00:00:00',
            'applied_promotion_id' => 9,
            'credit_balance' => 10.50,
            'last_data_backup_at' => '2026-12-01 00:00:00',
        ]);
        $this->insertUser(3, [
            'tier' => 'standard',
            'created_at' => '2026-11-20 00:00:00',
            'exclude_from_mrr' => 1,
        ]);
        $this->insertUser(4, [
            'tier' => 'standard',
            'created_at' => '2026-12-01 00:00:00',
            'exclude_from_kpis' => 1,
        ]);
        $this->insertUser(5, [
            'tier' => 'pro',
            'company_books_enabled' => 1,
            'created_at' => '2026-12-01 00:00:00',
            'credit_balance' => 99,
        ]);

        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });

        $kpi = PlatformKpi::snapshot();

        $userReads = array_values(array_filter(
            $sql,
            fn ($query) => preg_match('/from\s+"users"/i', $query) === 1
        ));
        $scalar = array_values(array_filter(
            $userReads,
            fn ($query) => ! str_contains(strtolower($query), 'group by')
        ));

        $this->assertCount(1, $scalar);
        $this->assertSame(3, $kpi['totals']['users']);
        $this->assertSame(1, $kpi['totals']['free']);
        $this->assertSame(2, $kpi['totals']['paid']);
        $this->assertSame(1, $kpi['totals']['signups_7d']);
        $this->assertSame(2, $kpi['totals']['signups_30d']);
        $this->assertSame(1, $kpi['totals']['onboarded']);
        $this->assertSame(1, $kpi['totals']['terms_accepted']);
        $this->assertSame(2, $kpi['totals']['backup_overdue']);
        $this->assertSame(1, $kpi['totals']['excluded_test_users']);
        $this->assertSame(1, $kpi['totals']['beta_users']);
        $this->assertSame(1, $kpi['access']['beta_unlocked']);
        $this->assertSame(1, $kpi['access']['on_trial']);
        $this->assertSame(0, $kpi['access']['trial_expiring_14d']);
        $this->assertSame(1, $kpi['access']['promo_applied']);
        $this->assertEquals(10.5, $kpi['access']['credit_balance']);
    }

    private function insertUser(int $id, array $overrides): void
    {
        DB::table('users')->insert(array_merge([
            'id' => $id,
            'name' => 'User '.$id,
            'email' => 'user'.$id.'@example.test',
            'password' => 'secret',
            'profession' => null,
            'employment_type' => null,
            'tier' => 'free',
            'company_books_enabled' => 0,
            'exclude_from_kpis' => 0,
            'exclude_from_mrr' => 0,
            'terms_accepted_at' => null,
            'beta_invite_code_id' => null,
            'trial_ends_at' => null,
            'applied_promotion_id' => null,
            'credit_balance' => 0,
            'last_data_backup_at' => null,
            'created_at' => '2026-10-01 00:00:00',
            'updated_at' => '2026-12-02 00:00:00',
        ], $overrides));
    }

    private function createTables(): void
    {
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('promotions');
        Schema::dropIfExists('beta_invite_codes');
        Schema::dropIfExists('users');

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('profession')->nullable();
            $table->string('employment_type')->nullable();
            $table->string('tier')->nullable();
            $table->boolean('company_books_enabled')->default(false);
            $table->boolean('exclude_from_kpis')->nullable();
            $table->boolean('exclude_from_mrr')->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->unsignedBigInteger('beta_invite_code_id')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->unsignedBigInteger('applied_promotion_id')->nullable();
            $table->decimal('credit_balance', 12, 2)->nullable();
            $table->timestamp('last_data_backup_at')->nullable();
            $table->timestamps();
        });

        Schema::create('beta_invite_codes', function ($table) {
            $table->id();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('expires_at')->nullable();
        });

        Schema::create('promotions', function ($table) {
            $table->id();
            $table->string('code');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('referrals', function ($table) {
            $table->id();
            $table->string('status');
        });
    }
}
