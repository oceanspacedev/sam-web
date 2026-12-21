<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public const MARKER = 'created by migration 2026_12_21_000100_add_outlet_request_permissions';

    /** @var array<string, list<string>> permission => grant to roles holding any of these */
    public const GRANTS = [
        'Create:OutletRequest' => ['View:Outlet', 'ViewAny:Outlet'],
        'Approve:OutletRequest' => ['Approve:Register'],
        'ApproveAssigned:OutletRequest' => [],
        'ViewAny:OutletRequest' => ['ViewAny:Register'],
        'ViewAny:ApprovalWorkflow' => ['Update:SystemSetting'],
        'Create:ApprovalWorkflow' => ['Update:SystemSetting'],
        'Update:ApprovalWorkflow' => ['Update:SystemSetting'],
        'Delete:ApprovalWorkflow' => ['Update:SystemSetting'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        foreach (self::GRANTS as $name => $heldPermissions) {
            if (DB::table('permissions')->where('name', $name)->exists()) {
                continue;
            }

            $permissionId = DB::table('permissions')->insertGetId([
                'name' => $name,
                'guard_name' => 'web',
                'description' => self::MARKER,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $roleIds = DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->whereIn('permissions.name', $heldPermissions)
                ->whereNull('permissions.deleted_at')
                ->distinct()
                ->pluck('role_has_permissions.role_id');

            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insert([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $ids = DB::table('permissions')
            ->whereIn('name', array_keys(self::GRANTS))
            ->where('description', self::MARKER)
            ->pluck('id');

        if (Schema::hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        }

        DB::table('permissions')->whereIn('id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
