<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The migration that adds `View:LaporanPlanVisit` and the report index.
 * It has already run when a test starts, so each test first puts the database
 * in the state it wants and then calls up() / down() on the migration.
 */

function planVisitReportMigration(): object
{
    return require database_path('migrations/2026_11_26_000000_add_plan_visit_report_permission_and_index.php');
}

/** As if the migration had not created its permission yet (no schema change involved). */
function forgetPlanVisitReportPermission(): void
{
    $ids = DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->pluck('id');

    DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
    DB::table('permissions')->whereIn('id', $ids)->delete();
}

/**
 * @param  array<int, string>  $permissions
 * @param  array<string, mixed>  $attributes
 */
function planVisitReportMigrationRole(array $permissions, array $attributes = []): Role
{
    $role = Role::factory()->create($attributes + ['guard_name' => 'web', 'can_access_web' => true]);

    foreach ($permissions as $name) {
        DB::table('role_has_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => Permission::withTrashed()->firstOrCreate(['name' => $name, 'guard_name' => 'web'])->id,
        ]);
    }

    return $role;
}

/** @return array<int, int> ids of the roles holding the team report permission */
function rolesWithPlanVisitReport(): array
{
    return DB::table('role_has_permissions')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('permissions.name', 'View:LaporanPlanVisit')
        ->orderBy('role_has_permissions.role_id')
        ->pluck('role_has_permissions.role_id')
        ->map(fn ($id): int => (int) $id)
        ->all();
}

test('the permission goes only to active web roles that can list both plans and visits', function (): void {
    forgetPlanVisitReportPermission();

    $reporting = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'ViewAny:Visit', 'Export:PlanVisit']);
    // A custom planner role: lists plans, but may not see visit activity.
    $planOnly = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'Create:PlanVisit']);
    $visitOnly = planVisitReportMigrationRole(['ViewAny:Visit']);
    // SALES: has both permissions for the mobile app, but no web access.
    $sales = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'ViewAny:Visit'], ['can_access_web' => false, 'can_access_mobile' => true]);
    $deletedRole = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'ViewAny:Visit']);
    $deletedRole->delete();
    $otherGuard = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'ViewAny:Visit'], ['guard_name' => 'api']);

    planVisitReportMigration()->up();

    $permission = DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->first();

    expect($permission)->not->toBeNull()
        ->and($permission->guard_name)->toBe('web')
        ->and($permission->deleted_at)->toBeNull()
        ->and(rolesWithPlanVisitReport())->toBe([$reporting->id])
        ->and([$planOnly->id, $visitOnly->id, $sales->id, $deletedRole->id, $otherGuard->id])->not->toContain(...rolesWithPlanVisitReport());
});

test('a soft-deleted source permission does not count', function (): void {
    forgetPlanVisitReportPermission();

    $role = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'ViewAny:Visit']);
    Permission::where('name', 'ViewAny:Visit')->firstOrFail()->delete();

    planVisitReportMigration()->up();

    expect(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->exists())->toBeTrue()
        ->and(rolesWithPlanVisitReport())->toBe([])
        ->and($role->exists)->toBeTrue();
});

test('rolling back removes the permission and index the migration created, and they come back', function (): void {
    $migration = planVisitReportMigration();
    $indexExists = fn (): bool => collect(Schema::getIndexes('plan_visits'))->contains('name', $migration::INDEX);

    expect(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->value('description'))->toBe($migration::MARKER)
        ->and($indexExists())->toBeTrue();

    $migration->down();

    expect(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->exists())->toBeFalse()
        ->and($indexExists())->toBeFalse();

    $migration->up();

    expect(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->exists())->toBeTrue()
        ->and($indexExists())->toBeTrue()
        ->and(collect(Schema::getIndexes('plan_visits'))->firstWhere('name', $migration::INDEX)['columns'])
        ->toBe(['period_start', 'user_id', 'visitable_type', 'visitable_id']);
});

test('a permission that was already provisioned is left alone by migrate and by rollback', function (): void {
    $migration = planVisitReportMigration();
    forgetPlanVisitReportPermission();

    // An operator created the permission and gave it to one role before the migration ran.
    $provisioned = planVisitReportMigrationRole(['View:LaporanPlanVisit']);
    // This role would qualify for the backfill, but the grants of an existing permission are not ours to change.
    $qualifying = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'ViewAny:Visit']);
    $permissionId = DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->value('id');

    try {
        $migration->up();

        expect(rolesWithPlanVisitReport())->toBe([$provisioned->id])
            ->and(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->value('description'))->toBeNull();

        $migration->down();

        expect(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->value('id'))->toBe($permissionId)
            ->and(rolesWithPlanVisitReport())->toBe([$provisioned->id]);
    } finally {
        // down() dropped the index; on MySQL that commits, so tidy up by hand and restore the migrated state.
        DB::table('role_has_permissions')->whereIn('role_id', [$provisioned->id, $qualifying->id])->delete();
        DB::table('roles')->whereIn('id', [$provisioned->id, $qualifying->id])->delete();
        forgetPlanVisitReportPermission();
        $migration->up();
    }
});

test('a soft-deleted permission of the same name is not revived or granted', function (): void {
    forgetPlanVisitReportPermission();

    $role = planVisitReportMigrationRole(['ViewAny:PlanVisit', 'ViewAny:Visit']);
    Permission::create(['name' => 'View:LaporanPlanVisit', 'guard_name' => 'web'])->delete();

    planVisitReportMigration()->up();

    expect(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->value('deleted_at'))->not->toBeNull()
        ->and(rolesWithPlanVisitReport())->toBe([])
        ->and($role->exists)->toBeTrue();
});

test('an index that already existed is not dropped by a rollback', function (): void {
    $migration = planVisitReportMigration();
    $indexExists = fn (): bool => collect(Schema::getIndexes('plan_visits'))->contains('name', $migration::INDEX);

    // Replace the migration's index by one built by hand under the same name (e.g. ahead of the release).
    $migration->down();
    Schema::table('plan_visits', function ($table) use ($migration): void {
        $table->index(['period_start', 'user_id', 'visitable_type', 'visitable_id'], $migration::INDEX);
    });

    try {
        $migration->up();
        $migration->down();

        expect($indexExists())->toBeTrue();
    } finally {
        Schema::table('plan_visits', function ($table) use ($migration): void {
            $table->dropIndex($migration::INDEX);
        });
        $migration->up();
    }

    expect($indexExists())->toBeTrue()
        ->and(DB::table('permissions')->where('name', 'View:LaporanPlanVisit')->value('description'))->toBe($migration::MARKER);
});
