<?php

namespace App\Support;

use App\Models\BetaInviteCode;
use App\Models\Promotion;
use App\Models\Referral;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * PractisBase SaaS KPIs for the company operator login only.
 * Excludes company_books staff and users marked exclude_from_kpis (test accounts).
 * Users marked exclude_from_mrr (beta) stay in counts but are omitted from list MRR.
 */
class PlatformKpi
{
    public static function snapshot(): array
    {
        self::warmCatalog();
        $now = now();
        $day7 = $now->copy()->subDays(7);
        $day30 = $now->copy()->subDays(30);
        $day14 = $now->copy()->addDays(14);

        $users = self::endUsersQuery();
        $rollup = self::userRollup($now, $day7, $day30, $day14);
        $total = $rollup['total'];
        $free = $rollup['free'];
        $paid = max(0, $total - $free);
        $signups7 = $rollup['signups_7'];
        $signups30 = $rollup['signups_30'];
        $onboarded = $rollup['onboarded'];
        $termsAccepted = $rollup['terms_accepted'];
        $betaUnlocked = $rollup['beta_unlocked'];
        $onTrial = $rollup['on_trial'];
        $trialExpiring = $rollup['trial_expiring'];
        $promoApplied = $rollup['promo_applied'];
        $creditBalance = $rollup['credit_balance'];
        $backupOverdue = $rollup['backup_overdue'];
        $excludedCount = $rollup['excluded_test'];
        $betaCount = $rollup['beta'];

        $byTier = (clone $users)
            ->selectRaw("COALESCE(NULLIF(tier, ''), 'free') as tier_key, COUNT(*) as total")
            ->groupBy('tier_key')
            ->pluck('total', 'tier_key')
            ->all();

        $byProfession = (clone $users)
            ->selectRaw("COALESCE(NULLIF(profession, ''), 'Unset') as profession_key, COUNT(*) as total")
            ->groupBy('profession_key')
            ->orderByDesc('total')
            ->pluck('total', 'profession_key')
            ->all();

        $byTierMrr = self::mrrUsersQuery()
            ->selectRaw("COALESCE(NULLIF(tier, ''), 'free') as tier_key, COUNT(*) as total")
            ->groupBy('tier_key')
            ->pluck('total', 'tier_key')
            ->all();

        $tierCards = [];
        $listMrr = 0.0;
        foreach (TierPolicy::allTiers() as $tier) {
            $count = (int) ($byTier[$tier] ?? 0);
            $mrrCount = (int) ($byTierMrr[$tier] ?? 0);
            $unit = self::listPriceExVat($tier);
            $tierMrr = round($mrrCount * $unit, 2);
            $tierCards[] = [
                'tier' => $tier,
                'label' => TierPolicy::label($tier),
                'count' => $count,
                'mrr_count' => $mrrCount,
                'unit_price' => $unit,
                'list_mrr' => $tierMrr,
            ];
            $listMrr += $tierMrr;
        }
        foreach ($byTier as $tier => $count) {
            if (! in_array($tier, TierPolicy::allTiers(), true)) {
                $tierCards[] = [
                    'tier' => $tier,
                    'label' => $tier,
                    'count' => (int) $count,
                    'mrr_count' => (int) ($byTierMrr[$tier] ?? 0),
                    'unit_price' => 0.0,
                    'list_mrr' => 0.0,
                ];
            }
        }

        $active7 = self::activeUserCount(7);
        $active30 = self::activeUserCount(30);

        $usage = [
            'with_clients' => self::usersWithRows('clients'),
            'with_invoices' => self::usersWithRows('invoices'),
            'with_expenses' => self::usersWithRows('expenses'),
            'with_stamps' => self::usersWithRows('document_stamps'),
            'with_patients' => self::usersWithRows('patients'),
            'with_arch_projects' => self::usersWithRows('architect_projects'),
            'with_eng_projects' => self::usersWithRows('engineer_projects'),
            'with_certificates' => self::usersWithRows('certificates'),
        ];

        $volume = [
            'clients' => self::safeCount('clients'),
            'invoices' => self::safeCount('invoices', "type = 'invoice'"),
            'rfps' => self::safeCount('invoices', "type = 'rfp'"),
            'expenses' => self::safeCount('expenses'),
            'patients' => self::safeCount('patients'),
            'clinical_issued' => self::safeCount('clinical_entries', 'issued_at is not null'),
            'arch_projects' => self::safeCount('architect_projects'),
            'eng_projects' => self::safeCount('engineer_projects'),
            'certificates_stamped' => self::safeCount('certificates', 'stamped_at is not null'),
            'document_stamps' => self::safeCount('document_stamps'),
            'feedback_open' => self::safeCount('community_feedback', "status in ('open','acknowledged','in_progress')"),
        ];

        $nowSql = $now->toDateTimeString();
        $betaCodes = BetaInviteCode::query()
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN redeemed_at IS NOT NULL THEN 1 ELSE 0 END) as redeemed')
            ->selectRaw('SUM(CASE WHEN revoked_at IS NOT NULL THEN 1 ELSE 0 END) as revoked')
            ->selectRaw('SUM(CASE WHEN redeemed_at IS NULL AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?) THEN 1 ELSE 0 END) as available', [$nowSql])
            ->first();

        $promotions = Promotion::query()
            ->orderByDesc('is_active')
            ->orderBy('code')
            ->get()
            ->map(function (Promotion $p) {
                $max = $p->max_uses;
                $used = (int) $p->current_uses;

                return [
                    'code' => $p->code,
                    'label' => $p->label ?: $p->code,
                    'type' => $p->type,
                    'value' => $p->value,
                    'used' => $used,
                    'max' => $max,
                    'remaining' => $max === null ? null : max(0, (int) $max - $used),
                    'is_active' => (bool) $p->is_active,
                    'expires_at' => optional($p->expires_at)->toDateString(),
                ];
            })
            ->all();

        $referrals = [
            'pending_payment' => Referral::query()->where('status', 'pending_payment')->count(),
            'rewarded' => Referral::query()->where('status', 'rewarded')->count(),
        ];

        return [
            'generated_at' => $now,
            'totals' => [
                'users' => $total,
                'free' => $free,
                'paid' => $paid,
                'signups_7d' => $signups7,
                'signups_30d' => $signups30,
                'onboarded' => $onboarded,
                'onboarding_rate' => $total > 0 ? round(100 * $onboarded / $total, 1) : 0.0,
                'terms_accepted' => $termsAccepted,
                'active_7d' => $active7,
                'active_30d' => $active30,
                'backup_overdue' => $backupOverdue,
                'excluded_test_users' => $excludedCount,
                'beta_users' => $betaCount,
            ],
            'access' => [
                'beta_unlocked' => $betaUnlocked,
                'on_trial' => $onTrial,
                'trial_expiring_14d' => $trialExpiring,
                'promo_applied' => $promoApplied,
                'credit_balance' => $creditBalance,
                'list_mrr_ex_vat' => round($listMrr, 2),
                'list_mrr_inc_vat' => round($listMrr * (1 + ((float) TierPolicy::VAT_RATE_PERCENT / 100)), 2),
                'stripe_live' => StripeKeyMode::mode(config('services.stripe.secret')) === 'live' && ! Deployment::isStaging(),
            ],
            'tier_cards' => $tierCards,
            'by_profession' => $byProfession,
            'usage' => $usage,
            'volume' => $volume,
            'beta_codes' => [
                'total' => (int) ($betaCodes->total ?? 0),
                'redeemed' => (int) ($betaCodes->redeemed ?? 0),
                'revoked' => (int) ($betaCodes->revoked ?? 0),
                'available' => (int) ($betaCodes->available ?? 0),
            ],
            'promotions' => $promotions,
            'referrals' => $referrals,
        ];
    }

    public static function usersTable(int $perPage = 40, string $view = 'all'): LengthAwarePaginator
    {
        $view = in_array($view, ['all', 'counted', 'beta', 'test'], true) ? $view : 'all';
        self::warmCatalog();

        $activityMap = [];
        if (self::hasSessionsTable()) {
            $activityMap = DB::table('sessions')
                ->select('user_id', DB::raw('MAX(last_activity) as last_activity'))
                ->whereNotNull('user_id')
                ->groupBy('user_id')
                ->pluck('last_activity', 'user_id')
                ->all();
        }

        $query = User::query()
            ->where(function ($q) {
                $q->where('company_books_enabled', false)->orWhereNull('company_books_enabled');
            });

        if ($view === 'counted') {
            self::applyCountedScope($query);
            if (self::hasMrrColumn()) {
                $query->where(function ($q) {
                    $q->where('exclude_from_mrr', false)->orWhereNull('exclude_from_mrr');
                });
            }
        } elseif ($view === 'beta') {
            self::applyCountedScope($query);
            if (self::hasMrrColumn()) {
                $query->where('exclude_from_mrr', true);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($view === 'test') {
            if (self::hasExcludeColumn()) {
                $query->where('exclude_from_kpis', true);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        return $query
            ->with(['appliedPromotion:id,code', 'betaInviteCode:id,code,pro_package'])
            ->withCount([
                'clients',
                'invoices as invoices_count' => fn ($q) => $q->where('type', 'invoice'),
                'expenses',
            ])
            ->when(self::hasExcludeColumn(), fn ($q) => $q->orderByDesc('exclude_from_kpis'))
            ->when(self::hasMrrColumn(), fn ($q) => $q->orderByDesc('exclude_from_mrr'))
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->appends(['view' => $view])
            ->through(function (User $user) use ($activityMap) {
                $tier = TierPolicy::normalize($user->tier);
                $access = 'Free';
                if ($user->beta_invite_code_id) {
                    $access = 'Access code';
                } elseif ($user->trial_ends_at && $user->trial_ends_at > now()) {
                    $access = 'Trial';
                } elseif ($tier !== TierPolicy::TIER_FREE) {
                    $access = 'Plan selected (unbilled)';
                }

                $lastTs = $activityMap[$user->id] ?? null;
                $isTest = self::hasExcludeColumn() && (bool) $user->exclude_from_kpis;
                $isBeta = ! $isTest && self::hasMrrColumn() && (bool) $user->exclude_from_mrr;
                $cohort = $isTest ? 'test' : ($isBeta ? 'beta' : 'counted');
                $unit = self::listPriceExVat($tier);

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'tier' => $tier,
                    'tier_label' => TierPolicy::label($tier),
                    'profession' => $user->profession ?: '—',
                    'created_at' => $user->created_at,
                    'last_activity' => $lastTs
                        ? Carbon::createFromTimestamp((int) $lastTs)
                        : null,
                    'clients' => (int) $user->clients_count,
                    'invoices' => (int) $user->invoices_count,
                    'expenses' => (int) $user->expenses_count,
                    'access' => $access,
                    'promo_code' => $user->appliedPromotion?->code,
                    'beta_code' => $user->betaInviteCode?->code,
                    'credit_balance' => (float) $user->credit_balance,
                    'trial_ends_at' => $user->trial_ends_at,
                    'list_price' => ($cohort === 'counted') ? $unit : 0.0,
                    'plan_price' => $unit,
                    'backup_overdue' => ! $user->last_data_backup_at || $user->last_data_backup_at < now()->subDays(7),
                    'cohort' => $cohort,
                    'exclude_from_kpis' => $isTest,
                    'exclude_from_mrr' => $isBeta || $isTest,
                ];
            });
    }

    private static function endUsersQuery()
    {
        $q = User::query()->where(function ($q) {
            $q->where('company_books_enabled', false)->orWhereNull('company_books_enabled');
        });

        return self::applyCountedScope($q);
    }

    private static function mrrUsersQuery()
    {
        $q = self::endUsersQuery();
        if (self::hasMrrColumn()) {
            $q->where(function ($q) {
                $q->where('exclude_from_mrr', false)->orWhereNull('exclude_from_mrr');
            });
        }

        return $q;
    }

    /**
     * Every scalar user count for the platform page, in one pass.
     * Counted users, beta users, and test users share the company-books filter.
     * A missing cohort column stays at zero, the same as the separate counts did.
     *
     * @return array{
     *     total: int, free: int, signups_7: int, signups_30: int, onboarded: int,
     *     terms_accepted: int, beta_unlocked: int, on_trial: int, trial_expiring: int,
     *     promo_applied: int, credit_balance: float, backup_overdue: int,
     *     excluded_test: int, beta: int
     * }
     */
    private static function userRollup(Carbon $now, Carbon $day7, Carbon $day30, Carbon $day14): array
    {
        $pending = ProfessionStart::PLAN_PENDING;
        $freeTier = TierPolicy::TIER_FREE;
        $counted = self::hasExcludeColumn() ? 'exclude_from_kpis IS NOT TRUE' : '1 = 1';

        $query = User::query()->where(function ($q) {
            $q->where('company_books_enabled', false)->orWhereNull('company_books_enabled');
        });

        $query->selectRaw("SUM(CASE WHEN {$counted} THEN 1 ELSE 0 END) as total")
            ->selectRaw("SUM(CASE WHEN {$counted} AND (tier IS NULL OR tier = ? OR tier = ?) THEN 1 ELSE 0 END) as free_count", [$freeTier, $pending])
            ->selectRaw("SUM(CASE WHEN {$counted} AND created_at >= ? THEN 1 ELSE 0 END) as signups_7", [$day7])
            ->selectRaw("SUM(CASE WHEN {$counted} AND created_at >= ? THEN 1 ELSE 0 END) as signups_30", [$day30])
            ->selectRaw("SUM(CASE WHEN {$counted} AND profession IS NOT NULL AND profession != '' AND employment_type IS NOT NULL AND employment_type != '' AND tier IS NOT NULL AND tier != '' AND tier != ? THEN 1 ELSE 0 END) as onboarded", [$pending])
            ->selectRaw("SUM(CASE WHEN {$counted} AND terms_accepted_at IS NOT NULL THEN 1 ELSE 0 END) as terms_accepted")
            ->selectRaw("SUM(CASE WHEN {$counted} AND beta_invite_code_id IS NOT NULL THEN 1 ELSE 0 END) as beta_unlocked")
            ->selectRaw("SUM(CASE WHEN {$counted} AND trial_ends_at IS NOT NULL AND trial_ends_at > ? THEN 1 ELSE 0 END) as on_trial", [$now])
            ->selectRaw("SUM(CASE WHEN {$counted} AND trial_ends_at IS NOT NULL AND trial_ends_at > ? AND trial_ends_at <= ? THEN 1 ELSE 0 END) as trial_expiring", [$now, $day14])
            ->selectRaw("SUM(CASE WHEN {$counted} AND applied_promotion_id IS NOT NULL THEN 1 ELSE 0 END) as promo_applied")
            ->selectRaw("COALESCE(SUM(CASE WHEN {$counted} THEN credit_balance ELSE 0 END), 0) as credit_balance")
            ->selectRaw("SUM(CASE WHEN {$counted} AND (last_data_backup_at IS NULL OR last_data_backup_at < ?) THEN 1 ELSE 0 END) as backup_overdue", [$day7]);

        if (self::hasExcludeColumn()) {
            $query->selectRaw('SUM(CASE WHEN exclude_from_kpis IS TRUE THEN 1 ELSE 0 END) as excluded_test');
        }
        if (self::hasMrrColumn()) {
            $betaCounted = self::hasExcludeColumn() ? 'exclude_from_kpis IS NOT TRUE AND ' : '';
            $query->selectRaw("SUM(CASE WHEN {$betaCounted}exclude_from_mrr IS TRUE THEN 1 ELSE 0 END) as beta_users");
        }

        $row = $query->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'free' => (int) ($row->free_count ?? 0),
            'signups_7' => (int) ($row->signups_7 ?? 0),
            'signups_30' => (int) ($row->signups_30 ?? 0),
            'onboarded' => (int) ($row->onboarded ?? 0),
            'terms_accepted' => (int) ($row->terms_accepted ?? 0),
            'beta_unlocked' => (int) ($row->beta_unlocked ?? 0),
            'on_trial' => (int) ($row->on_trial ?? 0),
            'trial_expiring' => (int) ($row->trial_expiring ?? 0),
            'promo_applied' => (int) ($row->promo_applied ?? 0),
            'credit_balance' => (float) ($row->credit_balance ?? 0),
            'backup_overdue' => (int) ($row->backup_overdue ?? 0),
            'excluded_test' => (int) ($row->excluded_test ?? 0),
            'beta' => (int) ($row->beta_users ?? 0),
        ];
    }

    private static function applyCountedScope($query)
    {
        if (self::hasExcludeColumn()) {
            $query->where(function ($q) {
                $q->where('exclude_from_kpis', false)->orWhereNull('exclude_from_kpis');
            });
        }

        return $query;
    }

    private static function applyCountedUserJoin($query)
    {
        $query->where(function ($q) {
            $q->where('users.company_books_enabled', false)
                ->orWhereNull('users.company_books_enabled');
        });

        if (self::hasExcludeColumn()) {
            $query->where(function ($q) {
                $q->where('users.exclude_from_kpis', false)
                    ->orWhereNull('users.exclude_from_kpis');
            });
        }

        return $query;
    }

    private static function warmCatalog(): void
    {
        CatalogColumns::load([
            'users',
            'sessions',
            'clients',
            'invoices',
            'expenses',
            'document_stamps',
            'patients',
            'architect_projects',
            'engineer_projects',
            'certificates',
            'clinical_entries',
            'community_feedback',
        ]);
    }

    private static function hasExcludeColumn(): bool
    {
        return CatalogColumns::hasColumn('users', 'exclude_from_kpis');
    }

    private static function hasMrrColumn(): bool
    {
        return CatalogColumns::hasColumn('users', 'exclude_from_mrr');
    }

    private static function listPriceExVat(string $tier): float
    {
        $tier = TierPolicy::normalize($tier);

        return match (true) {
            $tier === TierPolicy::TIER_STANDARD => (float) TierPolicy::PRICE_STANDARD,
            str_starts_with($tier, 'practice-') => (float) TierPolicy::PRICE_PRACTICE,
            str_starts_with($tier, 'pro-') => (float) TierPolicy::PRICE_PRO,
            default => 0.0,
        };
    }

    private static function hasSessionsTable(): bool
    {
        return CatalogColumns::hasTable('sessions');
    }

    private static function activeUserCount(int $days): int
    {
        if (! self::hasSessionsTable()) {
            return 0;
        }

        $since = now()->subDays($days)->getTimestamp();

        $q = DB::table('sessions')
            ->join('users', 'users.id', '=', 'sessions.user_id')
            ->where('sessions.last_activity', '>=', $since);

        self::applyCountedUserJoin($q);

        return (int) $q->selectRaw('COUNT(DISTINCT sessions.user_id) as aggregate')->value('aggregate');
    }

    private static function usersWithRows(string $table): int
    {
        if (! CatalogColumns::hasTable($table)) {
            return 0;
        }

        $q = DB::table($table)
            ->join('users', 'users.id', '=', $table.'.user_id');

        self::applyCountedUserJoin($q);

        if (CatalogColumns::hasColumn($table, 'deleted_at')) {
            $q->whereNull($table.'.deleted_at');
        }

        return (int) $q->selectRaw('COUNT(DISTINCT '.$table.'.user_id) as aggregate')->value('aggregate');
    }

    private static function safeCount(string $table, ?string $whereSql = null): int
    {
        if (! CatalogColumns::hasTable($table)) {
            return 0;
        }

        $q = DB::table($table)
            ->join('users', 'users.id', '=', $table.'.user_id');

        self::applyCountedUserJoin($q);

        if (CatalogColumns::hasColumn($table, 'deleted_at')) {
            $q->whereNull($table.'.deleted_at');
        }

        if ($whereSql) {
            $q->whereRaw($whereSql);
        }

        return (int) $q->count();
    }
}
