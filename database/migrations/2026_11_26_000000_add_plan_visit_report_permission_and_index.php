<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly Plan Visit report (Laporan > Plan Visit):
 * - permission `View:LaporanPlanVisit` for the team view (web page and
 *   GET /api/planvisit/report/team);
 * - an index for "plans whose period starts in this week", which the report
 *   reads across all sales.
 *
 * The permission is given to web roles that can already list plan visits
 * (`ViewAny:PlanVisit`): they see every plan in their scope today, so the
 * report shows them nothing new. Mobile-only roles such as SALES do not get it;
 * it can be changed per role afterwards in Settings > Roles.
 */
return new class extends Migration
{
    private const PERMISSION = 'View:LaporanPlanVisit';

    private const INDEX = 'plan_visits_period_user_visitable_idx';

    public function up(): void
    {
        if (! $this->indexExists('plan_visits', self::INDEX)) {
            Schema::table('plan_visits', function (Blueprint $table): void {
                $table->index(['period_start', 'user_id', 'visitable_type', 'visitable_id'], self::INDEX);
            });
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')
            ->where('name', self::PERMISSION)
            ->where('guard_name', 'web')
            ->value('id');

        if (! $permissionId) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => self::PERMISSION,
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! Schema::hasTable('role_has_permissions') || ! Schema::hasColumn('roles', 'can_access_web')) {
            return;
        }

        $roleIds = DB::table('roles')
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('permissions.name', 'ViewAny:PlanVisit')
            ->where('roles.can_access_web', true)
            ->distinct()
            ->pluck('roles.id');

        foreach ($roleIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            $permissionId = DB::table('permissions')
                ->where('name', self::PERMISSION)
                ->where('guard_name', 'web')
                ->value('id');

            if ($permissionId) {
                if (Schema::hasTable('role_has_permissions')) {
                    DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
                }

                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        }

        if ($this->indexExists('plan_visits', self::INDEX)) {
            Schema::table('plan_visits', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        try {
            if (DB::connection()->getDriverName() === 'sqlite') {
                foreach (DB::select("PRAGMA index_list('{$table}')") as $index) {
                    if (($index->name ?? null) === $indexName) {
                        return true;
                    }
                }

                return false;
            }

            return count(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName])) > 0;
        } catch (Throwable) {
            return false;
        }
    }
};
