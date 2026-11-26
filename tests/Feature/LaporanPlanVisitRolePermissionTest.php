<?php

use App\Filament\Pages\LaporanPlanVisit;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\RoleResource;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

/*
 * Who sees the team report is decided per role by the permission
 * `View:LaporanPlanVisit`, which an admin ticks in Settings > Roles.
 */

test('the report permission can be granted and revoked per role in the role editor', function (): void {
    Filament::setCurrentPanel('admin');

    // Listed on the Pages tab of Settings > Roles, under the page's name.
    expect(RoleResource::getPageOptions())->toHaveKey('View:LaporanPlanVisit');

    $admin = $this->reportUser(
        ['ViewAny:Role', 'View:Role', 'Update:Role'],
        ['name' => 'SUPER ADMIN', 'can_access_web' => true, 'organizational_scope_level' => 'all'],
    );
    $manager = $this->reportUser(['ViewAny:PlanVisit'], ['can_access_web' => true]);
    $role = $manager->role;

    $this->actingAs($manager);
    expect(LaporanPlanVisit::canAccess())->toBeFalse();

    $this->actingAs($admin);

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['pages_tab' => ['View:LaporanPlanVisit']])
        ->call('save')
        ->assertHasNoFormErrors();

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect($role->fresh()->permissions()->pluck('name')->all())->toContain('View:LaporanPlanVisit');

    $this->actingAs($manager->fresh());
    expect(LaporanPlanVisit::canAccess())->toBeTrue();

    $this->actingAs($admin);

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->fillForm(['pages_tab' => []])
        ->call('save')
        ->assertHasNoFormErrors();

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect($role->fresh()->permissions()->pluck('name')->all())->not->toContain('View:LaporanPlanVisit');

    $this->actingAs($manager->fresh());
    expect(LaporanPlanVisit::canAccess())->toBeFalse();
});
