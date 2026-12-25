<?php

namespace App\Support;

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\Register;
use App\Models\User;
use App\Services\SystemSettingResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Weekly Plan Visit report: plan vs actual per sales, unique per dealer per week.
 *
 * Counts active plans and visits by label, once per sales and dealer
 * (visitable_type, visitable_id) in the ISO week.
 *
 * Whether LEAD/NOO count and the status/porsi thresholds are Settings >
 * System Settings rules, resolved per sales from the sales' organisation
 * (PlanVisitSettings). In the team report each row uses its own sales' rules;
 * the team summary uses the viewer's.
 */
class PlanVisitWeeklyReport
{
    private const NO_COVERAGE = ['total_activities' => 0, 'unique_outlets' => 0];

    /**
     * Report of one sales user: summary, visits per day and planned dealers not yet visited.
     *
     * @return array<string, mixed>
     */
    public function forUser(User $sales, PlanVisitReportWeek $week): array
    {
        $settings = $this->settings()->planVisitSettingsForUser($sales);
        $userIds = [(int) $sales->id];
        $counts = $this->countsPerUser($week, $userIds, $settings)->get($sales->id);
        $perDay = $this->visitsPerDay($week, $userIds, $settings)->get($sales->id, []);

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
            'summary' => [
                ...self::metrics(
                    (int) ($counts->total_plan ?? 0),
                    (int) ($counts->plan_tervisit ?? 0),
                    (int) ($counts->extracall ?? 0),
                    $settings,
                ),
                ...$this->coverage($this->range($week), $userIds, $settings)->get($sales->id, self::NO_COVERAGE),
                ...$this->breakdown($sales, $this->range($week), $userIds),
            ],
            'kunjungan_per_hari' => $days,
            'total_kunjungan' => array_sum(array_column($days, 'total')),
            'plan_belum_tervisit' => $this->unvisitedPlans($sales, $week, $settings),
        ];
    }

    /**
     * Report of every sales the viewer may see (organizational scope), one row
     * per sales that has a plan or a visit in the week.
     *
     * $onlyUserIds narrows the scope further (e.g. the team of one ASM, or
     * hand-picked sales); it never widens it: ids outside the viewer's scope
     * are dropped. null means no such filter, [] means nobody.
     *
     * @param  array<int>|null  $onlyUserIds
     * @return array<string, mixed>
     */
    public function forTeam(User $viewer, PlanVisitReportWeek $week, ?int $clusterId = null, ?int $userId = null, ?array $onlyUserIds = null): array
    {
        $resolver = $this->settings();
        $scope = $this->scopedUserIds($viewer, $clusterId, $userId, $onlyUserIds);
        $viewerSettings = $resolver->planVisitSettingsForUser($viewer);

        // Sales with the same LEAD/NOO rule share one query. Without any rule
        // below Global every sales has the Global rules.
        if ($resolver->hasPlanVisitOverrides()) {
            $settingsByUser = $resolver->planVisitSettingsForUsers($scope->pluck('users.id')->all());
            $groups = collect($settingsByUser)
                ->groupBy(fn (PlanVisitSettings $settings): int => (int) $settings->includeRegisters, preserveKeys: true)
                ->map(fn (Collection $group): array => [$group->first(), $group->keys()->map(fn ($id): int => (int) $id)->all()])
                ->values()
                ->all();
        } else {
            $settingsByUser = [];
            $groups = [[$resolver->planVisitSettingsGlobal(), $scope]];
        }

        $counts = collect();
        $perDay = collect();
        $coverage = collect();
        foreach ($groups as [$settings, $userIds]) {
            $counts = $counts->union($this->countsPerUser($week, $userIds, $settings));
            $perDay = $perDay->union($this->visitsPerDay($week, $userIds, $settings));
            $coverage = $coverage->union($this->coverage($this->range($week), $userIds, $settings));
        }

        $settingsOf = fn (int $id): PlanVisitSettings => $settingsByUser[$id] ?? $groups[0][0] ?? $resolver->planVisitSettingsGlobal();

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
            ->map(function (object $count, int|string $id) use ($users, $perDay, $days, $settingsOf, $coverage): array {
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
                    // Status and porsi colour follow this sales' own thresholds.
                    ...self::metrics((int) $count->total_plan, (int) $count->plan_tervisit, (int) $count->extracall, $settingsOf((int) $id)),
                    ...$coverage->get((int) $id, self::NO_COVERAGE),
                    'kunjungan_per_hari' => $perDayByKey,
                ];
            })
            ->sort(self::rankRows(...))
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
                    // The summary status and porsi colour are the viewer's rules.
                    $viewerSettings,
                ),
                'total_activities' => (int) $rows->sum('total_activities'),
                'unique_outlets' => $this->uniqueOutlets($this->range($week), $scope),
                ...$this->breakdown($viewer, $this->range($week), $scope, $clusterId),
            ],
            'rows' => $rows->all(),
        ];
    }

    /**
     * Team report over a run of weeks: every week is counted on its own, exactly
     * as forTeam() counts it (unique dealers per sales per week, a plan only
     * counts as visited by a visit in the same week), and the weeks are added up.
     * A dealer planned in two weeks is two plans.
     *
     * Each row keeps its weekly numbers in `per_minggu`; `weeks` holds the full
     * weekly reports (the Excel export writes one sheet per week from them).
     *
     * @param  array<int>|null  $onlyUserIds  see forTeam()
     * @return array<string, mixed>
     */
    public function forTeamPeriod(User $viewer, PlanVisitReportPeriod $period, ?int $clusterId = null, ?array $onlyUserIds = null): array
    {
        $weekReports = array_map(
            fn (PlanVisitReportWeek $week): array => $this->forTeam($viewer, $week, $clusterId, null, $onlyUserIds),
            $period->weeks(),
        );

        /** @var array<int, array<string, mixed>> $merged */
        $merged = [];

        foreach ($weekReports as $index => $report) {
            foreach ($report['rows'] as $row) {
                $id = (int) $row['user']['id'];
                $merged[$id] ??= [
                    'user' => $row['user'],
                    'atasan' => $row['atasan'],
                    'clusters' => $row['clusters'],
                    'total_plan' => 0,
                    'plan_tervisit' => 0,
                    'extracall' => 0,
                    'total_activities' => 0,
                    'kunjungan_per_hari' => array_fill_keys(array_keys($row['kunjungan_per_hari']), 0),
                    'per_minggu' => array_fill(0, count($weekReports), null),
                ];

                // The latest week wins for who the sales is and reports to.
                $merged[$id]['user'] = $row['user'];
                $merged[$id]['atasan'] = $row['atasan'];
                $merged[$id]['clusters'] = $row['clusters'];
                $merged[$id]['total_plan'] += (int) $row['total_plan'];
                $merged[$id]['plan_tervisit'] += (int) $row['plan_tervisit'];
                $merged[$id]['extracall'] += (int) $row['extracall'];
                $merged[$id]['total_activities'] += (int) $row['total_activities'];

                foreach ($row['kunjungan_per_hari'] as $day => $count) {
                    $merged[$id]['kunjungan_per_hari'][$day] = ($merged[$id]['kunjungan_per_hari'][$day] ?? 0) + (int) $count;
                }

                $merged[$id]['per_minggu'][$index] = [
                    'week' => $report['week']['week'],
                    'year' => $report['week']['year'],
                    'total_plan' => (int) $row['total_plan'],
                    'plan_tervisit' => (int) $row['plan_tervisit'],
                    'extracall' => (int) $row['extracall'],
                    'persen_plan_visit' => $row['persen_plan_visit'],
                    'status' => $row['status'],
                ];
            }
        }

        // Status and porsi colour of the summed numbers, by each sales' own rules.
        $settingsOf = $this->settingsLookup(array_keys($merged));
        $range = [$period->first()->start()->toDateString(), $period->last()->endExclusive()->toDateString()];
        $reached = $this->uniqueOutletsPerUser($range, array_keys($merged));
        $scope = $this->scopedUserIds($viewer, $clusterId, null, $onlyUserIds);

        $rows = collect($merged)
            ->map(fn (array $row, int $id): array => [
                ...$row,
                ...self::metrics($row['total_plan'], $row['plan_tervisit'], $row['extracall'], $settingsOf($id)),
                'unique_outlets' => (int) ($reached[$id] ?? 0),
                'kunjungan_per_hari' => $row['kunjungan_per_hari'],
                'per_minggu' => $row['per_minggu'],
            ])
            ->sort(self::rankRows(...))
            ->values();

        return [
            'period' => $period->toArray(),
            'timezone' => (string) config('app.timezone'),
            'current_week' => $weekReports[0]['current_week'],
            'as_of' => Carbon::now()->toIso8601String(),
            'filters' => ['cluster_id' => $clusterId, 'user_ids' => $onlyUserIds],
            'summary' => [
                'sales_count' => $rows->count(),
                ...self::metrics(
                    (int) $rows->sum('total_plan'),
                    (int) $rows->sum('plan_tervisit'),
                    (int) $rows->sum('extracall'),
                    $this->settings()->planVisitSettingsForUser($viewer),
                ),
                'total_activities' => (int) $rows->sum('total_activities'),
                'unique_outlets' => $this->uniqueOutlets($range, $scope),
                ...$this->breakdown($viewer, $range, $scope, $clusterId),
            ],
            'rows' => $rows->all(),
            'weeks' => $weekReports,
        ];
    }

    /**
     * Highest % plan visit first; sales without a plan (null) last; then by name.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function rankRows(array $a, array $b): int
    {
        $byPercent = ($b['persen_plan_visit'] ?? -1) <=> ($a['persen_plan_visit'] ?? -1);

        return $byPercent !== 0
            ? $byPercent
            : strcasecmp((string) $a['user']['nama_lengkap'], (string) $b['user']['nama_lengkap']);
    }

    /**
     * @param  array<int>  $userIds
     * @return \Closure(int): PlanVisitSettings
     */
    private function settingsLookup(array $userIds): \Closure
    {
        $resolver = $this->settings();
        $global = $resolver->planVisitSettingsGlobal();
        $byUser = $userIds !== [] && $resolver->hasPlanVisitOverrides()
            ? $resolver->planVisitSettingsForUsers($userIds)
            : [];

        return fn (int $id): PlanVisitSettings => $byUser[$id] ?? $global;
    }

    /**
     * @param  PlanVisitSettings|null  $settings  thresholds to use; null = Global level
     * @return array{total_plan: int, plan_tervisit: int, plan_tidak_tervisit: int, extracall: int, persen_plan_visit: int|null, persen_extracall: int|null, porsi_plan: int|null, porsi_color: string, status: array{key: string, label: string, color: string}|null}
     */
    public static function metrics(int $totalPlan, int $planTervisit, int $extracall, ?PlanVisitSettings $settings = null): array
    {
        $settings ??= app(SystemSettingResolver::class)->planVisitSettingsGlobal();
        $persenPlanVisit = self::percent($planTervisit, $totalPlan);
        $porsiPlan = self::percent($planTervisit, $planTervisit + $extracall);

        return [
            'total_plan' => $totalPlan,
            'plan_tervisit' => $planTervisit,
            'plan_tidak_tervisit' => max(0, $totalPlan - $planTervisit),
            'extracall' => $extracall,
            'persen_plan_visit' => $persenPlanVisit,
            'persen_extracall' => self::percent($extracall, $totalPlan),
            'porsi_plan' => $porsiPlan,
            'porsi_color' => self::porsiColorFor($porsiPlan, $settings),
            'status' => self::statusFor($persenPlanVisit, $settings),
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
     * Status of a "% plan visit" value: Tercapai, Siap-siap or Perlu perhatian,
     * by the "status" minimums of the sales' System Settings (default 90 and 70).
     * It is decided on the displayed whole number, so under the defaults a shown
     * 90% is always "Tercapai".
     *
     * `color` is the colour token (success, warning, danger), so clients never
     * hard-code the thresholds or their colours.
     *
     * @return array{key: string, label: string, color: string}|null null when there is no plan
     */
    public static function statusFor(?int $persenPlanVisit, ?PlanVisitSettings $settings = null): ?array
    {
        if ($persenPlanVisit === null) {
            return null;
        }

        return ($settings ?? app(SystemSettingResolver::class)->planVisitSettingsGlobal())->status($persenPlanVisit);
    }

    /** Colour token (success, warning, danger) of a "% plan visit" value; 'gray' without a plan. */
    public static function statusColorFor(?int $persenPlanVisit, ?PlanVisitSettings $settings = null): string
    {
        return self::statusFor($persenPlanVisit, $settings)['color'] ?? 'gray';
    }

    /**
     * Colour token of a "porsi plan" value by the "porsi" minimums of System
     * Settings (default 70 and 50), separate from the status; 'gray' without visits.
     */
    public static function porsiColorFor(?int $porsiPlan, ?PlanVisitSettings $settings = null): string
    {
        if ($porsiPlan === null) {
            return 'gray';
        }

        return ($settings ?? app(SystemSettingResolver::class)->planVisitSettingsGlobal())->porsiColor($porsiPlan);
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
    private function countsPerUser(PlanVisitReportWeek $week, array|EloquentBuilder $userIds, PlanVisitSettings $settings): Collection
    {
        $plans = $this->asDealer($this->plansInWeek($week, $userIds, $settings), 'plan_visits')
            ->selectRaw('1 as planned, 0 as planned_visit, 0 as extracall');

        $visits = $this->asDealer($this->visitsInWeek($week, $userIds, $settings), 'visits')
            ->selectRaw('0 as planned, CASE WHEN visits.tipe_visit = ? THEN 1 ELSE 0 END as planned_visit, CASE WHEN visits.tipe_visit = ? THEN 1 ELSE 0 END as extracall', ['PLANNED', 'EXTRACALL']);

        $dealers = DB::query()
            ->fromSub($plans->unionAll($visits), 'activity')
            ->selectRaw('user_id, visitable_type, visitable_id, MAX(planned) as planned, MAX(planned_visit) as planned_visit, MAX(extracall) as extracall')
            ->groupBy('user_id', 'visitable_type', 'visitable_id');

        return DB::query()
            ->fromSub($dealers, 'dealers')
            ->selectRaw('user_id, SUM(planned) as total_plan, SUM(planned * planned_visit) as plan_tervisit, SUM(extracall) as extracall')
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
    private function visitsPerDay(PlanVisitReportWeek $week, array|EloquentBuilder $userIds, PlanVisitSettings $settings): Collection
    {
        // A dealer visited twice on one day (possible through the admin form) counts once that day.
        $dealerDays = $this->visitsInWeek($week, $userIds, $settings)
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
     * Dealers with an active plan and no PLANNED visit in the week.
     * A dealer that was
     * soft-deleted keeps its name; one that no longer exists at all (force
     * deleted) is still listed, with null display fields.
     *
     * @return array<int, array{target_type: string, id: int, kode_outlet: string|null, nama_outlet: string|null, distric: string|null}>
     */
    private function unvisitedPlans(User $sales, PlanVisitReportWeek $week, PlanVisitSettings $settings): array
    {
        $userIds = [(int) $sales->id];
        $plannedVisits = $this->visitsInWeek($week, $userIds, $settings)
            ->where('visits.tipe_visit', 'PLANNED')
            ->whereColumn('visits.visitable_type', 'plan_visits.visitable_type')
            ->whereColumn('visits.visitable_id', 'plan_visits.visitable_id');

        $identities = $this->plansInWeek($week, $userIds, $settings)
            ->select('plan_visits.visitable_type', 'plan_visits.visitable_id')
            ->whereNotExists($plannedVisits)
            ->distinct()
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

    /** @param  array<int>|EloquentBuilder  $userIds */
    private function plansInWeek(PlanVisitReportWeek $week, array|EloquentBuilder $userIds, PlanVisitSettings $settings): Builder
    {
        [$start, $end] = $this->range($week);

        $query = DB::table('plan_visits')
            ->whereNull('plan_visits.deleted_at')
            ->whereNull('plan_visits.merged_at')
            ->where('plan_visits.period_start', '>=', $start)
            ->where('plan_visits.period_start', '<', $end)
            ->whereIn('plan_visits.user_id', $userIds);

        return $this->onlyCountedTargets($query, 'plan_visits', $settings);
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
    private function visitsInWeek(PlanVisitReportWeek $week, array|EloquentBuilder $userIds, PlanVisitSettings $settings): Builder
    {
        return $this->onlyCountedTargets($this->visitsBetween($this->range($week), $userIds), 'visits', $settings);
    }

    /** LEAD/NOO count as dealers unless the sales' System Settings leave them out. */
    private function onlyCountedTargets(Builder $query, string $table, PlanVisitSettings $settings): Builder
    {
        if ($settings->includeRegisters) {
            return $query;
        }

        return $query->where("{$table}.visitable_type", Outlet::class);
    }

    private function asDealer(Builder $query, string $table): Builder
    {
        $links = DB::table('registers')
            ->leftJoin('outlets', 'outlets.register_id', '=', 'registers.id')
            ->selectRaw('registers.id as register_id, MIN(COALESCE(registers.matched_outlet_id, outlets.id)) as outlet_id')
            ->groupBy('registers.id')
            ->havingRaw('MIN(COALESCE(registers.matched_outlet_id, outlets.id)) IS NOT NULL');

        return $query
            ->leftJoinSub($links, 'dealer_links', fn ($join) => $join
                ->on('dealer_links.register_id', '=', "{$table}.visitable_id")
                ->where("{$table}.visitable_type", '=', Register::class))
            ->selectRaw(
                "{$table}.user_id as user_id, CASE WHEN dealer_links.outlet_id IS NULL THEN {$table}.visitable_type ELSE ? END as visitable_type, COALESCE(dealer_links.outlet_id, {$table}.visitable_id) as visitable_id",
                [Outlet::class],
            );
    }

    /**
     * Activities (valid visits) and customers reached (distinct masters
     * actually visited) per sales, apart from plan numbers.
     *
     * @param  array{0: string, 1: string}  $range
     * @param  array<int>|EloquentBuilder  $userIds
     * @return Collection<int, array{total_activities: int, unique_outlets: int}>
     */
    private function coverage(array $range, array|EloquentBuilder $userIds, PlanVisitSettings $settings): Collection
    {
        return $this->onlyCountedTargets($this->visitsBetween($range, $userIds), 'visits', $settings)
            ->selectRaw('visits.user_id as user_id, COUNT(*) as total_activities, COUNT(DISTINCT CASE WHEN visits.visitable_type = ? THEN visits.visitable_id END) as unique_outlets', [Outlet::class])
            ->groupBy('visits.user_id')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->user_id => [
                'total_activities' => (int) $row->total_activities,
                'unique_outlets' => (int) $row->unique_outlets,
            ]]);
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @param  array<int>|EloquentBuilder  $userIds
     */
    private function uniqueOutlets(array $range, array|EloquentBuilder $userIds): int
    {
        return (int) $this->visitsBetween($range, $userIds)
            ->where('visits.visitable_type', Outlet::class)
            ->distinct()
            ->count('visits.visitable_id');
    }

    /**
     * @param  array{0: string, 1: string}  $range
     * @param  array<int>  $userIds
     * @return array<int, int>
     */
    private function uniqueOutletsPerUser(array $range, array $userIds): array
    {
        return $this->visitsBetween($range, $userIds)
            ->where('visits.visitable_type', Outlet::class)
            ->selectRaw('visits.user_id as user_id, COUNT(DISTINCT visits.visitable_id) as reached')
            ->groupBy('visits.user_id')
            ->pluck('reached', 'user_id')
            ->map(fn ($reached): int => (int) $reached)
            ->all();
    }

    /**
     * Prospects, customer growth and the points of the customers reached,
     * counted once over the whole range and scope, apart from the plan KPI.
     * An approval counts on the date of its final approval, for the sales who
     * asked, with or without visits.
     *
     * @param  array{0: string, 1: string}  $range
     * @param  array<int>|EloquentBuilder  $userIds
     * @return array{unique_prospects: int, new_outlets: int, added_details: int, active_details: int}
     */
    private function breakdown(User $viewer, array $range, array|EloquentBuilder $userIds, ?int $clusterId = null): array
    {
        $approved = DB::table('outlet_requests')
            ->where('status', OutletRequestStatus::Approved->value)
            ->where('closed_at', '>=', $range[0])
            ->where('closed_at', '<', $range[1])
            ->whereIn('requested_by_id', $userIds);

        return [
            'unique_prospects' => $this->unlinkedProspects($range, $userIds),
            'new_outlets' => $approved->clone()
                ->where('type', OutletRequestType::Noo->value)
                ->where('result->new_customer', true)
                ->count(),
            'added_details' => $approved->clone()->where('type', OutletRequestType::AddDetail->value)->count(),
            'active_details' => $this->activeDetailsReached($viewer, $range, $userIds, $clusterId),
        ];
    }

    /**
     * Registers visited in the range that are still no customer: neither
     * matched to a master nor the source of one.
     *
     * @param  array{0: string, 1: string}  $range
     * @param  array<int>|EloquentBuilder  $userIds
     */
    private function unlinkedProspects(array $range, array|EloquentBuilder $userIds): int
    {
        return (int) $this->visitsBetween($range, $userIds)
            ->where('visits.visitable_type', Register::class)
            ->whereNotExists(fn (Builder $matched) => $matched->from('registers')
                ->whereColumn('registers.id', 'visits.visitable_id')
                ->whereNotNull('registers.matched_outlet_id'))
            ->whereNotExists(fn (Builder $converted) => $converted->from('outlets')
                ->whereColumn('outlets.register_id', 'visits.visitable_id'))
            ->distinct()
            ->count('visits.visitable_id');
    }

    /**
     * Approved points active now, of the active masters visited in the range,
     * that the viewer may see (and in the cluster filter, when set).
     *
     * @param  array{0: string, 1: string}  $range
     * @param  array<int>|EloquentBuilder  $userIds
     */
    private function activeDetailsReached(User $viewer, array $range, array|EloquentBuilder $userIds, ?int $clusterId): int
    {
        $reached = $this->visitsBetween($range, $userIds)
            ->where('visits.visitable_type', Outlet::class)
            ->select('visits.visitable_id');

        $activeMasters = DB::table('outlets')
            ->select('outlets.id')
            ->whereNull('outlets.deleted_at')
            ->where('outlets.operational_status', OperationalStatus::Active->value);

        return OutletDetail::query()
            ->visibleTo($viewer)
            ->approved()
            ->where('outlet_details.operational_status', OperationalStatus::Active->value)
            ->whereIn('outlet_details.outlet_id', $reached)
            ->whereIn('outlet_details.outlet_id', $activeMasters)
            ->when($clusterId, fn (EloquentBuilder $points) => $points->where('outlet_details.cluster_id', $clusterId))
            ->count();
    }

    /**
     * @param  array{0: string, 1: string}  $range  start inclusive, end exclusive
     * @param  array<int>|EloquentBuilder  $userIds
     */
    private function visitsBetween(array $range, array|EloquentBuilder $userIds): Builder
    {
        return DB::table('visits')
            ->whereNull('visits.deleted_at')
            ->where('visits.tanggal_visit', '>=', $range[0])
            ->where('visits.tanggal_visit', '<', $range[1])
            ->whereIn('visits.user_id', $userIds);
    }

    private function settings(): SystemSettingResolver
    {
        return app(SystemSettingResolver::class);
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
     * Filters only ever narrow the scope.
     *
     * @param  array<int>|null  $onlyUserIds
     */
    private function scopedUserIds(User $viewer, ?int $clusterId, ?int $userId, ?array $onlyUserIds = null): EloquentBuilder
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

        if ($onlyUserIds !== null) {
            $onlyUserIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('users.id', array_map('intval', $onlyUserIds));
        }

        return $query;
    }
}
