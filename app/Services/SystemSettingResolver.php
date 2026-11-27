<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Register;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\PlanVisitSettings;
use Illuminate\Support\Facades\DB;

class SystemSettingResolver
{
    private bool $isLoaded = false;

    /**
     * @var array<string, array<int, SystemSetting>>
     */
    private array $settingsByScope = [
        SystemSetting::SCOPE_BADANUSAHA => [],
        SystemSetting::SCOPE_DIVISION => [],
        SystemSetting::SCOPE_REGION => [],
        SystemSetting::SCOPE_CLUSTER => [],
    ];

    private ?SystemSetting $globalSetting = null;

    /**
     * Organisation path of each sales already looked up: [user id => [bu, div, region, cluster]].
     *
     * @var array<int, array{0: ?int, 1: ?int, 2: ?int, 3: ?int}>
     */
    private array $userPaths = [];

    public function resolveForModel(Outlet|Register $target): ?SystemSetting
    {
        return $this->resolveForIds(
            $target->badanusaha_id ? (int) $target->badanusaha_id : null,
            $target->divisi_id ? (int) $target->divisi_id : null,
            $target->region_id ? (int) $target->region_id : null,
            $target->cluster_id ? (int) $target->cluster_id : null,
        );
    }

    /**
     * The most specific setting row for the hierarchy. This is NOT the
     * effective value of a rule: rule values may be NULL (follow the parent);
     * use resolveFieldForIds() or the *ForIds helpers for values.
     */
    public function resolveForIds(?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): ?SystemSetting
    {
        $this->load();

        if ($clusterId && isset($this->settingsByScope[SystemSetting::SCOPE_CLUSTER][$clusterId])) {
            return $this->settingsByScope[SystemSetting::SCOPE_CLUSTER][$clusterId];
        }

        if ($regionId && isset($this->settingsByScope[SystemSetting::SCOPE_REGION][$regionId])) {
            return $this->settingsByScope[SystemSetting::SCOPE_REGION][$regionId];
        }

        if ($divisionId && isset($this->settingsByScope[SystemSetting::SCOPE_DIVISION][$divisionId])) {
            return $this->settingsByScope[SystemSetting::SCOPE_DIVISION][$divisionId];
        }

        if ($badanusahaId && isset($this->settingsByScope[SystemSetting::SCOPE_BADANUSAHA][$badanusahaId])) {
            return $this->settingsByScope[SystemSetting::SCOPE_BADANUSAHA][$badanusahaId];
        }

        return $this->globalSetting;
    }

    /**
     * Every setting that applies to the given hierarchy, least specific first
     * (global, badan usaha, division, region, cluster). Used by features that
     * merge values across levels instead of taking the most specific one.
     *
     * @return list<SystemSetting>
     */
    public function resolveChainForIds(?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): array
    {
        $this->load();

        $chain = [];

        if ($this->globalSetting) {
            $chain[] = $this->globalSetting;
        }

        foreach ([
            SystemSetting::SCOPE_BADANUSAHA => $badanusahaId,
            SystemSetting::SCOPE_DIVISION => $divisionId,
            SystemSetting::SCOPE_REGION => $regionId,
            SystemSetting::SCOPE_CLUSTER => $clusterId,
        ] as $scope => $id) {
            if ($id && isset($this->settingsByScope[$scope][$id])) {
                $chain[] = $this->settingsByScope[$scope][$id];
            }
        }

        return $chain;
    }

    /**
     * Forget the loaded settings (called after a setting is saved or deleted).
     */
    public function flush(): void
    {
        $this->isLoaded = false;
        $this->userPaths = [];
    }

    /**
     * Effective value of one rule field: the nearest level, from the most
     * specific up to Global, that sets it. Null when no level sets it.
     *
     * @return array{value: mixed, source: SystemSetting}|null
     */
    public function resolveFieldForIds(string $field, ?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): ?array
    {
        foreach (array_reverse($this->resolveChainForIds($badanusahaId, $divisionId, $regionId, $clusterId)) as $setting) {
            if ($setting->{$field} !== null) {
                return ['value' => $setting->{$field}, 'source' => $setting];
            }
        }

        return null;
    }

    /**
     * Settings above a scope (the scope's own row is left out), least specific first.
     *
     * @return list<SystemSetting>
     */
    public function parentChainFor(?string $scope, ?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): array
    {
        [$bu, $div, $reg, $clu] = match ($scope) {
            SystemSetting::SCOPE_BADANUSAHA => [null, null, null, null],
            SystemSetting::SCOPE_DIVISION => [$badanusahaId, null, null, null],
            SystemSetting::SCOPE_REGION => [$badanusahaId, $divisionId, null, null],
            SystemSetting::SCOPE_CLUSTER => [$badanusahaId, $divisionId, $regionId, null],
            default => [null, null, null, null],
        };

        if ($scope === SystemSetting::SCOPE_GLOBAL || $scope === null) {
            return [];
        }

        return $this->resolveChainForIds($bu, $div, $reg, $clu);
    }

    /**
     * What a scope inherits for a field when it does not set it itself.
     *
     * @return array{value: mixed, source: SystemSetting}|null
     */
    public function inheritedFieldFor(string $field, ?string $scope, ?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): ?array
    {
        foreach (array_reverse($this->parentChainFor($scope, $badanusahaId, $divisionId, $regionId, $clusterId)) as $setting) {
            if ($setting->{$field} !== null) {
                return ['value' => $setting->{$field}, 'source' => $setting];
            }
        }

        return null;
    }

    /**
     * Effective value for a setting row, and whether the row sets it itself.
     *
     * @return array{value: mixed, source: ?SystemSetting, isOwn: bool}
     */
    public function effectiveForSetting(SystemSetting $setting, string $field): array
    {
        if ($setting->{$field} !== null) {
            return ['value' => $setting->{$field}, 'source' => $setting, 'isOwn' => true];
        }

        $inherited = $this->inheritedFieldFor(
            $field,
            $setting->scope_level,
            $setting->badanusaha_id ? (int) $setting->badanusaha_id : null,
            $setting->division_id ? (int) $setting->division_id : null,
            $setting->region_id ? (int) $setting->region_id : null,
            $setting->cluster_id ? (int) $setting->cluster_id : null,
        );

        return ['value' => $inherited['value'] ?? null, 'source' => $inherited['source'] ?? null, 'isOwn' => false];
    }

    /**
     * "Global", "Divisi ORAIMO", ... for messages and badges.
     */
    public static function scopeLabel(?SystemSetting $setting): string
    {
        if (! $setting) {
            return 'bawaan sistem';
        }

        return match ($setting->scope_level) {
            SystemSetting::SCOPE_BADANUSAHA => 'Badan Usaha '.($setting->badanusaha?->name ?? '#'.$setting->badanusaha_id),
            SystemSetting::SCOPE_DIVISION => 'Divisi '.($setting->division?->name ?? '#'.$setting->division_id),
            SystemSetting::SCOPE_REGION => 'Region '.($setting->region?->name ?? '#'.$setting->region_id),
            SystemSetting::SCOPE_CLUSTER => 'Cluster '.($setting->cluster?->name ?? '#'.$setting->cluster_id),
            default => 'Global',
        };
    }

    public function allowsRegisterVisitForIds(?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): bool
    {
        return (bool) ($this->resolveFieldForIds('allow_register_visit', $badanusahaId, $divisionId, $regionId, $clusterId)['value'] ?? false);
    }

    public function allowsRegisterVisitForModel(Register $register): bool
    {
        return $this->allowsRegisterVisitForIds(
            $register->badanusaha_id ? (int) $register->badanusaha_id : null,
            $register->divisi_id ? (int) $register->divisi_id : null,
            $register->region_id ? (int) $register->region_id : null,
            $register->cluster_id ? (int) $register->cluster_id : null,
        );
    }

    public function defaultRegisterRadiusForIds(
        ?int $badanusahaId,
        ?int $divisionId,
        ?int $regionId,
        ?int $clusterId,
        int $fallback = 100,
    ): int {
        $radius = (int) ($this->resolveFieldForIds('default_register_radius', $badanusahaId, $divisionId, $regionId, $clusterId)['value'] ?? $fallback);

        return $radius > 0 ? $radius : $fallback;
    }

    public function planVisitMinDaysForIds(
        ?int $badanusahaId,
        ?int $divisionId,
        ?int $regionId,
        ?int $clusterId,
        int $fallback = 3,
    ): int {
        $days = (int) ($this->resolveFieldForIds('plan_visit_min_days', $badanusahaId, $divisionId, $regionId, $clusterId)['value'] ?? $fallback);

        return max(0, $days);
    }

    /**
     * Weekly plan creation deadline and report rules for a hierarchy: each field from the
     * nearest level that sets it (like H+N), else the system default.
     */
    public function planVisitSettingsForIds(?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): PlanVisitSettings
    {
        $values = [];

        foreach (SystemSetting::PLAN_VISIT_FIELDS as $field) {
            $values[$field] = $this->resolveFieldForIds($field, $badanusahaId, $divisionId, $regionId, $clusterId)['value'] ?? null;
        }

        return PlanVisitSettings::fromValues($values);
    }

    /** Global level only: for screens that are not about one sales. */
    public function planVisitSettingsGlobal(): PlanVisitSettings
    {
        return $this->planVisitSettingsForIds(null, null, null, null);
    }

    /** The rules of one sales, from the sales' own organisation (see userPaths()). */
    public function planVisitSettingsForUser(User|int|null $user): PlanVisitSettings
    {
        if ($user === null) {
            return $this->planVisitSettingsGlobal();
        }

        $id = $user instanceof User ? (int) $user->getKey() : $user;

        return $this->planVisitSettingsForIds(...$this->userPaths([$id])[$id]);
    }

    /**
     * @param  array<int>  $userIds
     * @return array<int, PlanVisitSettings> user id => rules
     */
    public function planVisitSettingsForUsers(array $userIds): array
    {
        $settings = [];

        foreach ($this->userPaths($userIds) as $id => $path) {
            $settings[$id] = $this->planVisitSettingsForIds(...$path);
        }

        return $settings;
    }

    /** Whether any level below Global sets a weekly plan or report rule. */
    public function hasPlanVisitOverrides(): bool
    {
        $this->load();

        foreach ($this->settingsByScope as $settings) {
            foreach ($settings as $setting) {
                foreach (SystemSetting::PLAN_VISIT_FIELDS as $field) {
                    if ($setting->{$field} !== null) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Organisation path of each sales: [badan usaha, divisi, region, cluster].
     *
     * A sales is assigned to clusters, regions, divisions or badan usaha
     * (many-to-many). The most specific assignment decides, and the path above
     * it comes from that unit itself: the cluster's region, division and badan
     * usaha. With several units on that level the one with the lowest id is
     * used, so the result is stable. No assignment => Global.
     *
     * @param  array<int>  $userIds
     * @return array<int, array{0: ?int, 1: ?int, 2: ?int, 3: ?int}>
     */
    public function userPaths(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $missing = array_values(array_diff($userIds, array_keys($this->userPaths)));

        if ($missing !== []) {
            $levels = [
                // [pivot table, pivot column, unit table, columns that make the path]
                ['user_clusters', 'cluster_id', 'clusters', ['badanusaha_id', 'divisi_id', 'region_id', 'id']],
                ['user_regions', 'region_id', 'regions', ['badanusaha_id', 'divisi_id', 'id', null]],
                ['user_divisi', 'divisi_id', 'divisions', ['badanusaha_id', 'id', null, null]],
                ['user_badan_usaha', 'badanusaha_id', 'badan_usahas', ['id', null, null, null]],
            ];

            $unresolved = $missing;

            foreach ($levels as [$pivot, $pivotColumn, $unitTable, $pathColumns]) {
                if ($unresolved === []) {
                    break;
                }

                $rows = collect();
                foreach (array_chunk($unresolved, 1000) as $chunk) {
                    $rows = $rows->merge(DB::table($pivot)
                        ->join($unitTable, "{$unitTable}.id", '=', "{$pivot}.{$pivotColumn}")
                        ->whereIn("{$pivot}.user_id", $chunk)
                        ->orderBy("{$unitTable}.id")
                        ->get(array_values(array_filter([
                            "{$pivot}.user_id",
                            ...array_map(fn (?string $column) => $column ? "{$unitTable}.{$column} as path_{$column}" : null, $pathColumns),
                        ]))));
                }

                foreach ($rows as $row) {
                    $userId = (int) $row->user_id;

                    if (isset($this->userPaths[$userId])) {
                        continue; // a unit with a lower id already decided
                    }

                    $this->userPaths[$userId] = array_map(
                        fn (?string $column): ?int => $column && $row->{"path_{$column}"} ? (int) $row->{"path_{$column}"} : null,
                        $pathColumns,
                    );
                }

                $unresolved = array_values(array_diff($unresolved, array_keys($this->userPaths)));
            }

            foreach ($unresolved as $userId) {
                $this->userPaths[$userId] = [null, null, null, null];
            }
        }

        return array_intersect_key($this->userPaths, array_flip($userIds));
    }

    public function hasAnyAllowRegisterVisit(): bool
    {
        return $this->hasAnyEnabled('allow_register_visit');
    }

    private function hasAnyEnabled(string $attribute): bool
    {
        $this->load();

        if ($this->globalSetting && (bool) $this->globalSetting->{$attribute}) {
            return true;
        }

        foreach ($this->settingsByScope as $settings) {
            foreach ($settings as $setting) {
                if ((bool) $setting->{$attribute}) {
                    return true;
                }
            }
        }

        return false;
    }

    private function load(): void
    {
        if ($this->isLoaded) {
            return;
        }

        $this->isLoaded = true;
        $this->globalSetting = null;
        $this->settingsByScope = [
            SystemSetting::SCOPE_BADANUSAHA => [],
            SystemSetting::SCOPE_DIVISION => [],
            SystemSetting::SCOPE_REGION => [],
            SystemSetting::SCOPE_CLUSTER => [],
        ];

        $settings = SystemSetting::query()
            ->with(['badanusaha:id,name', 'division:id,name', 'region:id,name', 'cluster:id,name'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        foreach ($settings as $setting) {
            if ($setting->scope_level === SystemSetting::SCOPE_GLOBAL) {
                $this->globalSetting ??= $setting;

                continue;
            }

            $scopeId = $this->scopeIdForSetting($setting);
            if (! $scopeId) {
                continue;
            }

            if (! isset($this->settingsByScope[$setting->scope_level][$scopeId])) {
                $this->settingsByScope[$setting->scope_level][$scopeId] = $setting;
            }
        }
    }

    private function scopeIdForSetting(SystemSetting $setting): ?int
    {
        return match ($setting->scope_level) {
            SystemSetting::SCOPE_BADANUSAHA => $setting->badanusaha_id ? (int) $setting->badanusaha_id : null,
            SystemSetting::SCOPE_DIVISION => $setting->division_id ? (int) $setting->division_id : null,
            SystemSetting::SCOPE_REGION => $setting->region_id ? (int) $setting->region_id : null,
            SystemSetting::SCOPE_CLUSTER => $setting->cluster_id ? (int) $setting->cluster_id : null,
            default => null,
        };
    }
}
