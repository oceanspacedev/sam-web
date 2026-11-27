<?php

namespace App\Support;

use App\Models\Outlet;
use App\Models\Register;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Weekly Plan Visit report: plan vs actual per sales, unique per dealer per week.
 *
 * A dealer is the pair (visitable_type, visitable_id). For one sales and one week:
 * - P = dealers with an active daily or weekly plan whose period starts in the week;
 * - V = dealers with an active visit (counted from check-in) dated in the week.
 *
 * Daily plans are always counted live. After the weekly cutoff, weekly plans
 * count if they were activated by the cutoff and were still active then.
 *
 * Plan Tervisit requires a counted plan linked to a PLANNED visit in the
 * week. Extracall counts dealers with an EXTRACALL visit and no realized
 * counted plan. An off-schedule visit can leave the dealer in both Extracall
 * and Plan Tidak Tervisit.
 */
class PlanVisitWeeklyReport
{
    /**
     * Report of one sales user: summary, visits per day and planned dealers not yet visited.
     *
     * @return array<string, mixed>
     */
    public function forUser(User $sales, PlanVisitReportWeek $week): array
    {
        $userIds = [(int) $sales->id];
        $counts = $this->countsPerUser($week, $userIds)->get($sales->id);
        $perDay = $this->visitsPerDay($week, $userIds)->get($sales->id, []);

        $days = array_map(fn (array $day): array => [
            'date' => $day['date'],
            'day' => $day['day'],
            'total' => (int) ($perDay[$day['date']] ?? 0),
        ], $week->days());

        return [
            ...$this->context($week),
            'user' => [
                'id' => (int) $sales->id,
                'username' => $sales->username,
                'nama_lengkap' => $sales->nama_lengkap,
            ],
            'summary' => self::metrics(
                (int) ($counts->total_plan ?? 0),
                (int) ($counts->plan_tervisit ?? 0),
                (int) ($counts->extracall ?? 0),
            ),
            'kunjungan_per_hari' => $days,
            'total_kunjungan' => array_sum(array_column($days, 'total')),
            'plan_belum_tervisit' => $this->unvisitedPlans($sales, $week),
        ];
    }

    /**
     * Report of every sales the viewer may see (organizational scope), one row
     * per sales that has a plan or a visit in the week.
     *
     * @return array<string, mixed>
     */
    public function forTeam(User $viewer, PlanVisitReportWeek $week, ?int $clusterId = null, ?int $userId = null): array
    {
        $scope = $this->scopedUserIds($viewer, $clusterId, $userId);
        $counts = $this->countsPerUser($week, $scope);
        $perDay = $this->visitsPerDay($week, $scope);

        $users = $counts->isEmpty()
            ? collect()
            : User::withTrashed()
                ->whereIn('id', $counts->keys())
                ->with(['tm:id,nama_lengkap', 'clusters:id,name'])
                ->get(['id', 'username', 'nama_lengkap', 'tm_id'])
                ->keyBy('id');

        $days = $week->days();

        $rows = $counts
            ->filter(fn (object $count, int|string $id): bool => $users->has($id))
            ->map(function (object $count, int|string $id) use ($users, $perDay, $days): array {
                /** @var User $user */
                $user = $users->get($id);
                $visits = $perDay->get($id, []);

                $perDayByKey = [];
                foreach ($days as $day) {
                    $perDayByKey[$day['key']] = (int) ($visits[$day['date']] ?? 0);
                }

                return [
                    'user' => [
                        'id' => (int) $user->id,
                        'username' => $user->username,
                        'nama_lengkap' => $user->nama_lengkap,
                    ],
                    'atasan' => $user->tm
                        ? ['id' => (int) $user->tm->id, 'nama_lengkap' => $user->tm->nama_lengkap]
                        : null,
                    'clusters' => $user->clusters
                        ->sortBy('name')
                        ->map(fn ($cluster): array => ['id' => (int) $cluster->id, 'name' => $cluster->name])
                        ->values()
                        ->all(),
                    ...self::metrics((int) $count->total_plan, (int) $count->plan_tervisit, (int) $count->extracall),
                    'kunjungan_per_hari' => $perDayByKey,
                ];
            })
            ->sort(function (array $a, array $b): int {
                // Highest % plan visit first; sales without a plan (null) last.
                $byPercent = ($b['persen_plan_visit'] ?? -1) <=> ($a['persen_plan_visit'] ?? -1);

                return $byPercent !== 0
                    ? $byPercent
                    : strcasecmp((string) $a['user']['nama_lengkap'], (string) $b['user']['nama_lengkap']);
            })
            ->values();

        return [
            ...$this->context($week),
            'filters' => ['cluster_id' => $clusterId],
            'summary' => [
                'sales_count' => $rows->count(),
                // Team totals are the sum of the per-sales rows.
                ...self::metrics(
                    (int) $rows->sum('total_plan'),
                    (int) $rows->sum('plan_tervisit'),
                    (int) $rows->sum('extracall'),
                ),
            ],
            'rows' => $rows->all(),
        ];
    }

    /**
     * @return array{total_plan: int, plan_tervisit: int, plan_tidak_tervisit: int, extracall: int, persen_plan_visit: int|null, persen_extracall: int|null, porsi_plan: int|null, status: array{key: string, label: string, color: string}|null}
     */
    public static function metrics(int $totalPlan, int $planTervisit, int $extracall): array
    {
        $persenPlanVisit = self::percent($planTervisit, $totalPlan);

        return [
            'total_plan' => $totalPlan,
            'plan_tervisit' => $planTervisit,
            'plan_tidak_tervisit' => $totalPlan - $planTervisit,
            'extracall' => $extracall,
            'persen_plan_visit' => $persenPlanVisit,
            'persen_extracall' => self::percent($extracall, $totalPlan),
            'porsi_plan' => self::percent($planTervisit, $planTervisit + $extracall),
            'status' => self::statusFor($persenPlanVisit),
        ];
    }

    /**
     * Percentage as a whole number, rounded ONCE from the exact ratio, half up;
     * null when the denominator is zero. 5/13 is 38, 17/19 is 89, 1/8 is 13.
     *
     * Nothing rounds it again: the API, the page and the status all use this
     * number, and Excel gets the exact fraction with a 0% format, which shows
     * the same whole number. Integer arithmetic keeps a ratio that sits exactly
     * on .5 from tipping the wrong way through a floating point error.
     */
    public static function percent(int $part, int $whole): ?int
    {
        return $whole > 0 ? intdiv($part * 200 + $whole, $whole * 2) : null;
    }

    /**
     * Status of a "% plan visit" value from config plan_visit.report.status_thresholds.
     * It is decided on the displayed whole number, so a shown 90% is always "Tercapai".
     *
     * `color` is the threshold's colour token (success, warning, danger by default),
     * so clients never hard-code the thresholds or their colours.
     *
     * @return array{key: string, label: string, color: string}|null null when there is no plan
     */
    public static function statusFor(?int $persenPlanVisit): ?array
    {
        $threshold = self::thresholdFor($persenPlanVisit, 'status_thresholds');

        return $threshold
            ? ['key' => (string) $threshold['key'], 'label' => (string) $threshold['label'], 'color' => $threshold['color']]
            : null;
    }

    /** Colour token (success, warning, danger) of a "% plan visit" value; 'gray' without a plan. */
    public static function statusColorFor(?int $persenPlanVisit): string
    {
        return self::thresholdFor($persenPlanVisit, 'status_thresholds')['color'] ?? 'gray';
    }

    /**
     * Colour token of a "porsi plan" value from config plan_visit.report.porsi_thresholds,
     * which are separate from the plan visit status thresholds; 'gray' without visits.
     */
    public static function porsiColorFor(?int $porsiPlan): string
    {
        return self::thresholdFor($porsiPlan, 'porsi_thresholds')['color'] ?? 'gray';
    }

    /**
     * The first entry of config plan_visit.report.<$configKey>, highest `min` first, that $percent reaches.
     *
     * @return array{min: float, color: string, key?: string, label?: string}|null
     */
    private static function thresholdFor(?int $percent, string $configKey): ?array
    {
        if ($percent === null) {
            return null;
        }

        $thresholds = collect((array) config("plan_visit.report.{$configKey}", []))
            ->filter(fn ($threshold): bool => is_array($threshold))
            ->sortByDesc(fn (array $threshold): float => (float) ($threshold['min'] ?? 0))
            ->values();

        $match = $thresholds->first(fn (array $threshold): bool => $percent >= (float) ($threshold['min'] ?? 0))
            ?? $thresholds->last();

        if (! $match) {
            return null;
        }

        return [...$match, 'min' => (float) ($match['min'] ?? 0), 'color' => (string) ($match['color'] ?? 'gray')];
    }

    /**
     * @return array{week: array<string, mixed>, timezone: string, current_week: array{week: int, year: int}, as_of: string}
     */
    private function context(PlanVisitReportWeek $week): array
    {
        $current = PlanVisitReportWeek::current();

        return [
            'week' => $week->toArray(),
            'timezone' => (string) config('app.timezone'),
            'current_week' => ['week' => $current->week(), 'year' => $current->year()],
            'as_of' => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * Unique-dealer counts per sales.
     *
     * @param  array<int>|EloquentBuilder  $userIds  user ids, or a query selecting them
     * @return Collection<int, object{user_id: int, total_plan: int, plan_tervisit: int, extracall: int}>
     */
    private function countsPerUser(PlanVisitReportWeek $week, array|EloquentBuilder $userIds): Collection
    {
        $plans = $this->planActivity($week, $userIds)
            ->selectRaw('plan_visits.user_id, plan_visits.visitable_type, plan_visits.visitable_id, 1 as planned, CASE WHEN planned_visit.id IS NULL THEN 0 ELSE 1 END as realized, 0 as extracall');

        $visits = $this->visitsInWeek($week, $userIds)
            ->selectRaw('user_id, visitable_type, visitable_id, 0 as planned, 0 as realized, CASE WHEN tipe_visit = ? THEN 1 ELSE 0 END as extracall', ['EXTRACALL']);

        $dealers = DB::query()
            ->fromSub($plans->unionAll($visits), 'activity')
            ->selectRaw('user_id, visitable_type, visitable_id, MAX(planned) as planned, MAX(realized) as realized, MAX(extracall) as extracall')
            ->groupBy('user_id', 'visitable_type', 'visitable_id');

        return DB::query()
            ->fromSub($dealers, 'dealers')
            ->selectRaw('user_id')
            ->selectRaw('SUM(planned) as total_plan')
            ->selectRaw('SUM(realized) as plan_tervisit')
            ->selectRaw('SUM(CASE WHEN realized = 0 THEN extracall ELSE 0 END) as extracall')
            ->groupBy('user_id')
            ->get()
            ->keyBy(fn (object $row): int => (int) $row->user_id);
    }

    /**
     * Distinct dealers visited per sales per day: [user_id => ['Y-m-d' => count]].
     *
     * @param  array<int>|EloquentBuilder  $userIds
     * @return Collection<int, array<string, int>>
     */
    private function visitsPerDay(PlanVisitReportWeek $week, array|EloquentBuilder $userIds): Collection
    {
        // A dealer visited twice on one day (possible through the admin form) counts once that day.
        $dealerDays = $this->visitsInWeek($week, $userIds)
            ->selectRaw('user_id, DATE(tanggal_visit) as visit_day, visitable_type, visitable_id')
            ->groupByRaw('user_id, DATE(tanggal_visit), visitable_type, visitable_id');

        return DB::query()
            ->fromSub($dealerDays, 'dealer_days')
            ->selectRaw('user_id, visit_day, COUNT(*) as dealers')
            ->groupBy('user_id', 'visit_day')
            ->get()
            ->groupBy(fn (object $row): int => (int) $row->user_id)
            ->map(fn (Collection $rows): array => $rows
                ->mapWithKeys(fn (object $row): array => [
                    Carbon::parse($row->visit_day)->toDateString() => (int) $row->dealers,
                ])
                ->all());
    }

    /**
     * Dealers with a counted plan and no matching PLANNED visit in the week.
     *
     * The list is built from the plan identities, the same ones the summary
     * counts, so it always has `plan_tidak_tervisit` items. A dealer that was
     * soft-deleted keeps its name; one that no longer exists at all (force
     * deleted) is still listed, with null display fields.
     *
     * @return array<int, array{target_type: string, id: int, kode_outlet: string|null, nama_outlet: string|null, distric: string|null}>
     */
    private function unvisitedPlans(User $sales, PlanVisitReportWeek $week): array
    {
        $identities = $this->planActivity($week, [(int) $sales->id])
            ->select('plan_visits.visitable_type', 'plan_visits.visitable_id')
            ->groupBy('plan_visits.visitable_type', 'plan_visits.visitable_id')
            ->havingRaw('COUNT(planned_visit.id) = 0')
            ->get();

        $targetTypes = [Outlet::class => 'outlet', Register::class => 'register'];
        $targets = [];

        foreach ($targetTypes as $modelClass => $targetType) {
            $ids = $identities->where('visitable_type', $modelClass)->pluck('visitable_id');

            $targets[$modelClass] = $ids->isEmpty()
                ? collect()
                : $modelClass::withTrashed()
                    ->whereIn('id', $ids)
                    ->get(['id', 'kode_outlet', 'nama_outlet', 'distric'])
                    ->keyBy('id');
        }

        return $identities
            ->map(function (object $identity) use ($targetTypes, $targets): array {
                $target = ($targets[$identity->visitable_type] ?? collect())->get($identity->visitable_id);

                return [
                    'target_type' => $targetTypes[$identity->visitable_type]
                        ?? strtolower(class_basename((string) $identity->visitable_type)),
                    'id' => (int) $identity->visitable_id,
                    'kode_outlet' => $target?->kode_outlet,
                    'nama_outlet' => $target?->nama_outlet,
                    'distric' => $target?->distric,
                ];
            })
            // By name; dealers that no longer exist have none and come last.
            ->sort(fn (array $a, array $b): int => [$a['nama_outlet'] === null, mb_strtolower((string) $a['nama_outlet']), $a['id']]
                <=> [$b['nama_outlet'] === null, mb_strtolower((string) $b['nama_outlet']), $b['id']])
            ->values()
            ->all();
    }

    /** @param array<int>|EloquentBuilder $userIds */
    private function planActivity(PlanVisitReportWeek $week, array|EloquentBuilder $userIds): Builder
    {
        $plannedVisits = $this->visitsInWeek($week, $userIds)
            ->where('visits.tipe_visit', 'PLANNED')
            ->select('visits.id', 'visits.user_id', 'visits.visitable_type', 'visits.visitable_id');

        return $this->plansInWeek($week, $userIds)
            ->leftJoinSub($plannedVisits, 'planned_visit', fn ($join) => $join
                ->on('planned_visit.id', '=', 'plan_visits.realized_visit_id')
                ->on('planned_visit.user_id', '=', 'plan_visits.user_id')
                ->on('planned_visit.visitable_type', '=', 'plan_visits.visitable_type')
                ->on('planned_visit.visitable_id', '=', 'plan_visits.visitable_id'));
    }

    /**
     * The plans of P: period starting in the week, and active now (before the
     * lock) or active at the lock moment (after it). A weekly plan starts on
     * the Monday and a daily plan on its own date, so one range catches both.
     * `schedule_week`/`schedule_year` are not used: they are wrong at year boundaries.
     *
     * After the cutoff, weekly plans use the activation and deletion
     * timestamps. A missing activation timestamp predates the cutoff.
     *
     * @param  array<int>|EloquentBuilder  $userIds
     */
    private function plansInWeek(PlanVisitReportWeek $week, array|EloquentBuilder $userIds): Builder
    {
        [$start, $end] = $this->range($week);

        $query = DB::table('plan_visits')
            ->where('plan_visits.period_start', '>=', $start)
            ->where('plan_visits.period_start', '<', $end)
            ->whereIn('plan_visits.user_id', $userIds);

        if ($week->isLocked()) {
            $lock = $week->lockAt()->format('Y-m-d H:i:s');

            $query->where(fn (Builder $plans) => $plans
                ->where(fn (Builder $daily) => $daily->where('plan_visits.schedule_scope', 'daily')
                    ->whereNull('plan_visits.deleted_at'))
                ->orWhere(fn (Builder $weekly) => $weekly->where('plan_visits.schedule_scope', 'weekly')
                    ->where(fn (Builder $q) => $q->whereNull('plan_visits.created_at')->orWhere('plan_visits.created_at', '<=', $lock))
                    ->where(fn (Builder $q) => $q->whereNull('plan_visits.deleted_at')->orWhere('plan_visits.deleted_at', '>=', $lock))));
        } else {
            $query->whereNull('plan_visits.deleted_at');
        }

        return $this->onlyCountedTargets($query, 'plan_visits');
    }

    /**
     * Active visits dated in the week. A visit counts from check-in (no check-out needed).
     *
     * A row without `check_in_time` still counts. The mobile check-in always
     * writes it; it is only empty when an admin records a visit on the web form
     * and clears the optional field. The rest of the app treats such a row as a
     * visit too (visit list and counts, plan realization), so the report does.
     *
     * @param  array<int>|EloquentBuilder  $userIds
     */
    private function visitsInWeek(PlanVisitReportWeek $week, array|EloquentBuilder $userIds): Builder
    {
        [$start, $end] = $this->range($week);

        $query = DB::table('visits')
            ->whereNull('visits.deleted_at')
            ->where('visits.tanggal_visit', '>=', $start)
            ->where('visits.tanggal_visit', '<', $end)
            ->whereIn('visits.user_id', $userIds);

        return $this->onlyCountedTargets($query, 'visits');
    }

    private function onlyCountedTargets(Builder $query, string $table): Builder
    {
        if (config('plan_visit.report.include_registers', true)) {
            return $query;
        }

        return $query->where("{$table}.visitable_type", Outlet::class);
    }

    /**
     * Monday (inclusive) and next Monday (exclusive) as date strings.
     *
     * @return array{0: string, 1: string}
     */
    private function range(PlanVisitReportWeek $week): array
    {
        return [$week->start()->toDateString(), $week->endExclusive()->toDateString()];
    }

    /**
     * Ids of the users whose numbers the viewer may see: the viewer's
     * organizational scope, narrowed by the optional cluster and user filters.
     */
    private function scopedUserIds(User $viewer, ?int $clusterId, ?int $userId): EloquentBuilder
    {
        // Sales that were deleted later keep their past weeks.
        $query = User::withTrashed()->select('users.id');

        FilamentOrganizationalScope::applyUserScope($query, $viewer);

        if ($clusterId) {
            $query->whereIn('users.id', DB::table('user_clusters')->select('user_id')->where('cluster_id', $clusterId));
        }

        if ($userId) {
            $query->where('users.id', $userId);
        }

        return $query;
    }
}
