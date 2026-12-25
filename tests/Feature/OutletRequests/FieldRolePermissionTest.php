<?php

use App\Filament\Resources\Roles\Pages\EditRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Visit;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

function fieldGrantMigration(): object
{
    return require database_path('migrations/2026_12_22_000200_grant_outlet_requests_to_field_roles.php');
}

function plainRole(string $name, array $permissions = [], array $attributes = []): Role
{
    $role = Role::create(['name' => $name.'_'.uniqid(), 'guard_name' => 'web', 'can_access_web' => false, 'can_access_mobile' => false, 'organizational_scope_level' => 'cluster', ...$attributes]);

    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }

    return $role;
}

test('roles whose users record visits may submit requests after the upgrade, once and without touching other roles, and a rollback takes nothing away', function () {
    Permission::firstOrCreate(['name' => 'Create:OutletRequest', 'guard_name' => 'web']);
    $sales = plainRole('SALES');
    $asm = plainRole('ASM', ['View:Outlet', 'Create:OutletRequest']);
    $office = plainRole('OFFICE');
    $outlet = $this->customer($this->orgUnit('GRT'));

    foreach ([$sales, $asm] as $role) {
        Visit::withoutEvents(fn () => Visit::factory()->create([
            'user_id' => User::factory()->create(['role_id' => $role->id])->id,
            'visitable_type' => $outlet::class,
            'visitable_id' => $outlet->id,
        ]));
    }

    $grants = fn (Role $role): int => DB::table('role_has_permissions')->where('role_id', $role->id)
        ->where('permission_id', Permission::query()->where('name', 'Create:OutletRequest')->value('id'))->count();

    fieldGrantMigration()->up();
    fieldGrantMigration()->up();
    expect([$grants($sales), $grants($asm), $grants($office)])->toBe([1, 1, 0])
        ->and($sales->fresh()->can_access_mobile)->toBeTruthy()
        ->and($office->fresh()->can_access_mobile)->toBeFalsy();

    $office->givePermissionTo('Create:OutletRequest');
    fieldGrantMigration()->down();
    expect([$grants($sales), $grants($asm), $grants($office)])->toBe([1, 1, 1]);
});

test('the role form offers both approval permissions and keeps the ones it does not show', function () {
    Filament::setCurrentPanel('admin');
    $admin = $this->scopedUser([], ['ViewAny:Role', 'View:Role', 'Update:Role'], Role::firstOrCreate(
        ['name' => 'SUPER ADMIN', 'guard_name' => 'web'],
        ['can_access_web' => true, 'organizational_scope_level' => 'all'],
    ), 'all');
    $this->actingAs($admin);
    $names = fn (Role $role): array => $role->fresh()->permissions->pluck('name')->sort()->values()->all();

    $ar = plainRole('AR', ['Approve:OutletRequest', 'ApproveAssigned:OutletRequest', 'Legacy:Unlisted'], ['can_access_web' => true]);
    Livewire::test(EditRole::class, ['record' => $ar->id])
        ->assertSee('Approve Assigned')
        ->fillForm(['name' => $ar->name])
        ->call('save')
        ->assertHasNoFormErrors();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect($names($ar))->toBe(['Approve:OutletRequest', 'ApproveAssigned:OutletRequest', 'Legacy:Unlisted']);

    $hidden = plainRole('HIDDEN', ['Create:OutletRequest']);
    Livewire::test(EditRole::class, ['record' => $hidden->id])->call('save')->assertHasNoFormErrors();
    expect($names($hidden))->toBe(['Create:OutletRequest']);
});
