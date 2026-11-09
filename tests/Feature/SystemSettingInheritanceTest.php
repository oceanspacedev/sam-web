<?php

use App\Filament\Resources\SystemSettings\Pages\ListSystemSettings;
use App\Filament\Resources\SystemSettings\SystemSettingResource;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemSettingResolver;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rule values are inherited per field: NULL follows the nearest level above.
 */
beforeEach(function () {
    $this->bu = BadanUsaha::factory()->create();
    $this->div = Division::factory()->create(['badanusaha_id' => $this->bu->id]);
    $this->reg = Region::factory()->create(['badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id]);
    $this->clus = Cluster::factory()->create(['badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id]);

    $this->global = SystemSetting::factory()->global()->create(['allow_register_visit' => false, 'plan_visit_min_days' => 3, 'default_register_radius' => 100]);
    $this->division = SystemSetting::factory()->forDivision($this->div)->create([
        'badanusaha_id' => $this->bu->id, 'allow_register_visit' => true, 'plan_visit_min_days' => 1, 'default_register_radius' => null,
    ]);

    $this->ids = [$this->bu->id, $this->div->id, $this->reg->id, $this->clus->id];
});

function settingsResolver(): SystemSettingResolver
{
    $resolver = app(SystemSettingResolver::class);
    $resolver->flush();

    return $resolver;
}

it('lets a lower level inherit each value it does not set', function () {
    SystemSetting::factory()->forRegion($this->reg)->inheriting()->create(['badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id]);

    $resolver = settingsResolver();

    expect($resolver->allowsRegisterVisitForIds(...$this->ids))->toBeTrue()
        ->and($resolver->planVisitMinDaysForIds(...$this->ids))->toBe(1)
        ->and($resolver->defaultRegisterRadiusForIds(...$this->ids))->toBe(100)
        ->and($resolver->resolveFieldForIds('default_register_radius', ...$this->ids)['source']->is($this->global))->toBeTrue();
});

it('uses an explicit lower value and falls back to system defaults without settings', function () {
    SystemSetting::factory()->forCluster($this->clus)->inheriting()->create([
        'badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id, 'region_id' => $this->reg->id, 'allow_register_visit' => false,
    ]);

    expect(settingsResolver()->allowsRegisterVisitForIds(...$this->ids))->toBeFalse();

    SystemSetting::query()->delete();
    $resolver = settingsResolver();
    expect($resolver->allowsRegisterVisitForIds(...$this->ids))->toBeFalse()
        ->and($resolver->planVisitMinDaysForIds(...$this->ids))->toBe(3)
        ->and($resolver->defaultRegisterRadiusForIds(...$this->ids))->toBe(100);
});

it('reports what a scope inherits without counting its own row', function () {
    $inherited = settingsResolver()->inheritedFieldFor('plan_visit_min_days', SystemSetting::SCOPE_DIVISION, $this->bu->id, $this->div->id, null, null);

    expect($inherited['value'])->toBe(3)
        ->and($inherited['source']->is($this->global))->toBeTrue();
});

it('sees a changed setting in the same request', function () {
    $resolver = app(SystemSettingResolver::class);
    expect($resolver->planVisitMinDaysForIds(...$this->ids))->toBe(1);

    $this->division->update(['plan_visit_min_days' => null]);

    expect(app(SystemSettingResolver::class)->planVisitMinDaysForIds(...$this->ids))->toBe(3);
});

it('fills global values with the system defaults', function () {
    SystemSetting::query()->delete();
    $global = SystemSetting::query()->create(['scope_level' => SystemSetting::SCOPE_GLOBAL]);

    expect($global->allow_register_visit)->toBeFalse()
        ->and($global->plan_visit_min_days)->toBe(3)
        ->and($global->default_register_radius)->toBe(100);
});

it('maps the form choices to stored values', function () {
    expect(SystemSettingResource::normalizeRuleData([
        'scope_level' => 'region', 'allow_register_visit' => 'inherit',
        'plan_visit_min_days' => '', 'default_register_radius' => '250',
    ]))->toBe(['scope_level' => 'region', 'allow_register_visit' => null, 'plan_visit_min_days' => null, 'default_register_radius' => 250])
        ->and(SystemSettingResource::normalizeRuleData(['scope_level' => 'region', 'allow_register_visit' => '0'])['allow_register_visit'])->toBeFalse()
        ->and(SystemSettingResource::normalizeRuleData(['allow_register_visit' => '1', 'plan_visit_min_days' => '2'], $this->global))
        ->toBe(['allow_register_visit' => true, 'plan_visit_min_days' => 2]);
});

it('edits a rule back to inherit and rejects a duplicate scope from the admin panel', function () {
    Filament::setCurrentPanel('admin');
    $permissions = collect(['ViewAny:SystemSetting', 'Create:SystemSetting', 'Update:SystemSetting', 'View:SystemSetting'])
        ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    $role = Role::factory()->create(['name' => 'SA '.uniqid(), 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);
    $admin = User::factory()->create(['role_id' => $role->id]);
    $admin->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($admin);

    Livewire::test(ListSystemSettings::class)
        ->callAction(TestAction::make('edit')->table($this->division), data: [
            'allow_register_visit' => '1',
            'plan_visit_min_days' => null,
            'default_register_radius' => 250,
        ])
        ->assertHasNoFormErrors();

    $this->division->refresh();
    expect($this->division->allow_register_visit)->toBeTrue()
        ->and($this->division->plan_visit_min_days)->toBeNull()
        ->and($this->division->default_register_radius)->toBe(250);

    Livewire::test(ListSystemSettings::class)
        ->callAction('create', data: [
            'scope_level' => SystemSetting::SCOPE_DIVISION,
            'badanusaha_id' => $this->bu->id,
            'division_id' => $this->div->id,
        ])
        ->assertHasFormErrors(['scope_level']);

    expect(SystemSetting::where('division_id', $this->div->id)->count())->toBe(1);

    // Left untouched, the visit permission keeps following the level above.
    Livewire::test(ListSystemSettings::class)
        ->mountAction('create')
        ->assertActionDataSet(['allow_register_visit' => 'inherit'])
        ->setActionData([
            'scope_level' => SystemSetting::SCOPE_REGION,
            'badanusaha_id' => $this->bu->id,
            'division_id' => $this->div->id,
            'region_id' => $this->reg->id,
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(SystemSetting::where('region_id', $this->reg->id)->first()->allow_register_visit)->toBeNull();
});
