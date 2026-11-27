<?php

namespace Tests\Concerns;

use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\Permission;
use App\Models\PlanVisit;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use App\Models\Visit;
use Spatie\Permission\PermissionRegistrar;

/**
 * Fixtures for the weekly Plan Visit report tests.
 */
trait BuildsPlanVisitReportData
{
    /**
     * @return array{badanusaha_id: int, divisi_id: int, region_id: int, cluster_id: int}
     */
    protected function reportHierarchy(): array
    {
        $bu = BadanUsaha::factory()->create();
        $div = Division::factory()->create(['badanusaha_id' => $bu->id]);
        $reg = Region::factory()->create(['badanusaha_id' => $bu->id, 'divisi_id' => $div->id]);
        $clus = Cluster::factory()->create(['badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id]);

        return ['badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id, 'cluster_id' => $clus->id];
    }

    /**
     * A user with its own role, the given permissions and (optionally) a cluster assignment.
     *
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $role
     * @param  array<string, mixed>  $attributes
     * @param  array{badanusaha_id: int, divisi_id: int, region_id: int, cluster_id: int}|null  $org
     */
    protected function reportUser(array $permissions = [], array $role = [], array $attributes = [], ?array $org = null): User
    {
        $roleModel = Role::factory()->create($role + ['organizational_scope_level' => 'cluster', 'guard_name' => 'web']);
        $roleModel->syncPermissions(array_map(
            fn (string $name): Permission => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']),
            $permissions,
        ));

        $user = User::factory()->create($attributes + ['role_id' => $roleModel->id]);
        $user->assignRole($roleModel);

        if ($org) {
            $user->badanUsahas()->attach($org['badanusaha_id']);
            $user->divisis()->attach($org['divisi_id']);
            $user->regions()->attach($org['region_id']);
            $user->clusters()->attach($org['cluster_id']);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }

    /** A field sales: may see its own plan visits, mobile only. */
    protected function reportSales(?array $org = null, array $attributes = []): User
    {
        return $this->reportUser(
            ['ViewAny:PlanVisit'],
            ['can_access_web' => false, 'can_access_mobile' => true],
            $attributes,
            $org,
        );
    }

    /** A web user that may open the team report and export it. */
    protected function reportAdmin(string $scopeLevel = 'all', ?array $org = null, array $permissions = ['ViewAny:PlanVisit', 'View:LaporanPlanVisit', 'Export:PlanVisit']): User
    {
        return $this->reportUser(
            $permissions,
            ['can_access_web' => true, 'organizational_scope_level' => $scopeLevel],
            [],
            $org,
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function reportOutlet(?array $org = null, array $attributes = []): Outlet
    {
        return Outlet::factory()->create($attributes + ($org ?? $this->reportHierarchy()));
    }

    protected function planFor(User $sales, Outlet|Register $target, string $date, string $scope = 'daily'): PlanVisit
    {
        return PlanVisit::create([
            'user_id' => $sales->id,
            'visitable_type' => $target::class,
            'visitable_id' => $target->id,
            ...PlanVisit::schedulePayload($date, $scope),
        ]);
    }

    /**
     * A plan from before one-plan-per-week: another active plan of the target
     * may already hold the week. Stored as the migration left such rows.
     */
    protected function legacyPlanFor(User $sales, Outlet|Register $target, string $date, string $scope = 'daily'): PlanVisit
    {
        return PlanVisit::withoutEvents(fn () => PlanVisit::create([
            'user_id' => $sales->id,
            'visitable_type' => $target::class,
            'visitable_id' => $target->id,
            'legacy_week_duplicate' => true,
            ...PlanVisit::schedulePayload($date, $scope),
        ]));
    }

    protected function visitFor(User $sales, Outlet|Register $target, string $date): Visit
    {
        return Visit::factory()->create([
            'user_id' => $sales->id,
            'visitable_type' => $target::class,
            'visitable_id' => $target->id,
            'tanggal_visit' => $date,
            'tipe_visit' => 'EXTRACALL',
            'check_in_time' => $date.' 09:00:00',
        ]);
    }
}
