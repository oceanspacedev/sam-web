<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sales roles hold no permissions at all, so the lifecycle permissions could
 * not reach them through the permissions they already had. A role whose users
 * record visits works in the field: it may submit outlet requests, and is
 * marked as a mobile role so the role form shows its permissions.
 */
return new class extends Migration
{
    private const PERMISSION = 'Create:OutletRequest';

    public function up(): void
    {
        $permissionId = $this->permissionId();

        if ($permissionId === null) {
            return;
        }

        $fieldRoles = DB::table('roles')
            ->whereNull('deleted_at')
            ->whereExists(fn ($visits) => $visits->select(DB::raw(1))
                ->from('visits')
                ->join('users', 'users.id', '=', 'visits.user_id')
                ->whereColumn('users.role_id', 'roles.id'))
            ->pluck('id');

        $holders = DB::table('role_has_permissions')->where('permission_id', $permissionId)->pluck('role_id');

        DB::table('role_has_permissions')->insert($fieldRoles->diff($holders)->map(fn ($roleId): array => [
            'permission_id' => $permissionId,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ])->values()->all());
        DB::table('roles')->whereIn('id', $fieldRoles)->update(['can_access_mobile' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Keeps the grants: a role may have been given or left with one on purpose in the role form since. */
    public function down(): void {}

    private function permissionId(): ?int
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return null;
        }

        return DB::table('permissions')->where('name', self::PERMISSION)->whereNull('deleted_at')->value('id');
    }
};
