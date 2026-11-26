<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly Plan Visit report (Laporan > Plan Visit):
 * - permission `View:LaporanPlanVisit` for the team view (web page and
 *   GET /api/planvisit/report/team);
 * - an index for "plans whose period starts in this week", which the report
 *   reads across all sales.
 *
 * Who gets the permission is decided in rolesToGrant().
 *
 * The migration only owns what it creates. The permission and the index it
 * creates carry MARKER; anything that already existed is left as it is (no
 * grants are added to a permission someone else provisioned) and is not
 * removed by a rollback.
 */
return new class extends Migration
{
    public const PERMISSION = 'View:LaporanPlanVisit';

    public const INDEX = 'plan_visits_period_user_visitable_idx';

    /** Written on the permission (description) and the index (comment) this migration creates. */
    public const MARKER = 'created by migration 2026_11_26_000000_add_plan_visit_report_permission_and_index';

    /**
     * A role gets the team report when it holds ALL of these (active, web guard).
     * The report shows plans and daily visit activity, so both are required.
     * Interim rule until the owner names the roles: change this list, or
     * rolesToGrant(), when they do.
     */
    public const GRANT_TO_ROLES_HOLDING = ['ViewAny:PlanVisit', 'ViewAny:Visit'];

    public function up(): void
    {
        $this->createIndex();
        $this->createPermission();
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            // Only the permission this migration created; its role assignments go with it.
            $permissionId = DB::table('permissions')
                ->where('name', self::PERMISSION)
                ->where('description', self::MARKER)
                ->value('id');

            if ($permissionId) {
                if (Schema::hasTable('role_has_permissions')) {
                    DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
                }

                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        }

        if ($this->ownsIndex()) {
            DB::statement($this->isMysql()
                ? 'ALTER TABLE `plan_visits` DROP INDEX `'.self::INDEX.'`'
                : 'DROP INDEX "'.self::INDEX.'"');
        }
    }

    /**
     * Web roles that get the team report: active, web guard, allowed into the
     * web panel, and holding every permission in GRANT_TO_ROLES_HOLDING.
     * Mobile-only roles such as SALES never match.
     *
     * @return Collection<int, int> role ids
     */
    private function rolesToGrant(): Collection
    {
        return DB::table('roles')
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->whereNull('roles.deleted_at')
            ->where('roles.guard_name', 'web')
            ->where('roles.can_access_web', true)
            ->whereNull('permissions.deleted_at')
            ->where('permissions.guard_name', 'web')
            ->whereIn('permissions.name', self::GRANT_TO_ROLES_HOLDING)
            ->groupBy('roles.id')
            ->havingRaw('COUNT(DISTINCT permissions.name) = ?', [count(self::GRANT_TO_ROLES_HOLDING)])
            ->pluck('roles.id');
    }

    private function createPermission(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        // `permissions.name` is unique, also across soft-deleted rows. A permission
        // that is already there (active or deleted) was provisioned by someone
        // else: its grants are theirs, so nothing is added or changed.
        if (DB::table('permissions')->where('name', self::PERMISSION)->exists()) {
            return;
        }

        $permissionId = DB::table('permissions')->insertGetId([
            'name' => self::PERMISSION,
            'guard_name' => 'web',
            'description' => self::MARKER,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($this->rolesToGrant() as $roleId) {
            DB::table('role_has_permissions')->insert([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function createIndex(): void
    {
        if ($this->indexDefinition() !== null) {
            return;
        }

        // Raw statements, because the marker is an index comment (MySQL) or a
        // comment kept in the stored CREATE INDEX statement (SQLite).
        DB::statement($this->isMysql()
            ? 'ALTER TABLE `plan_visits` ADD INDEX `'.self::INDEX.'` (`period_start`, `user_id`, `visitable_type`, `visitable_id`) COMMENT \''.self::MARKER.'\''
            : 'CREATE INDEX "'.self::INDEX.'" /* '.self::MARKER.' */ ON "plan_visits" ("period_start", "user_id", "visitable_type", "visitable_id")');
    }

    /** Whether the index exists and carries this migration's marker. */
    private function ownsIndex(): bool
    {
        return str_contains((string) $this->indexDefinition(), self::MARKER);
    }

    /**
     * The index's comment (MySQL) or stored CREATE statement (SQLite); null when there is no such index.
     */
    private function indexDefinition(): ?string
    {
        if ($this->isMysql()) {
            $rows = DB::select('SHOW INDEX FROM `plan_visits` WHERE Key_name = ?', [self::INDEX]);

            return $rows === [] ? null : (string) ($rows[0]->Index_comment ?? '');
        }

        $row = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'index' AND name = ?", [self::INDEX]);

        return $row ? (string) $row->sql : null;
    }

    private function isMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
