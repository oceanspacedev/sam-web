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
use App\Support\PlanVisitSettings;
use App\Support\PlanVisitWeeklyCutoff;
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

it('resolves each weekly plan and report rule from the nearest level that sets it', function (string $field, mixed $buValue, mixed $clusterValue, string $property, mixed $expectedBu, mixed $expectedCluster) {
    SystemSetting::factory()->forBadanUsaha($this->bu)->inheriting()->create([$field => $buValue]);
    // The region row sets nothing: the cluster falls through it to the badan usaha.
    SystemSetting::factory()->forRegion($this->reg)->inheriting()->create(['badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id]);

    $resolver = settingsResolver();
    $regionOnly = [$this->bu->id, $this->div->id, $this->reg->id, null];

    expect($resolver->planVisitSettingsForIds(...$regionOnly)->{$property})->toBe($expectedBu)
        ->and($resolver->planVisitSettingsForIds(...$this->ids)->{$property})->toBe($expectedBu)
        // Global and unrelated hierarchies keep the defaults.
        ->and($resolver->planVisitSettingsGlobal()->{$property})->toBe(PlanVisitSettings::defaults()->{$property});

    SystemSetting::factory()->forCluster($this->clus)->inheriting()->create([
        'badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id, 'region_id' => $this->reg->id, $field => $clusterValue,
    ]);
    $resolver = settingsResolver();

    expect($resolver->planVisitSettingsForIds(...$this->ids)->{$property})->toBe($expectedCluster)
        ->and($resolver->planVisitSettingsForIds(...$regionOnly)->{$property})->toBe($expectedBu);
})->with([
    'cutoff day' => ['plan_cutoff_day', 3, 4, 'cutoffDay', 3, 4],
    'cutoff time' => ['plan_cutoff_time', '18:30', '09:15', 'cutoffHour', 18, 9],
    'include registers' => ['report_include_registers', false, true, 'includeRegisters', false, true],
    'status success' => ['report_status_success_min', 80, 95, 'statusSuccessMin', 80, 95],
    'status warning' => ['report_status_warning_min', 60, 50, 'statusWarningMin', 60, 50],
    'porsi success' => ['report_porsi_success_min', 75, 85, 'porsiSuccessMin', 75, 85],
    'porsi warning' => ['report_porsi_warning_min', 40, 30, 'porsiWarningMin', 40, 30],
]);

it('keeps the former config values when nothing is configured', function () {
    SystemSetting::query()->delete();
    $settings = settingsResolver()->planVisitSettingsForIds(...$this->ids);

    expect($settings)->toEqual(PlanVisitSettings::defaults())
        ->and([$settings->cutoffDay, $settings->cutoffHour, $settings->cutoffMinute])->toBe([2, 17, 0])
        ->and(PlanVisitWeeklyCutoff::label())->toBe('Rabu 17.00')
        ->and($settings->includeRegisters)->toBeTrue()
        ->and([$settings->statusSuccessMin, $settings->statusWarningMin])->toBe([90, 70])
        ->and([$settings->porsiSuccessMin, $settings->porsiWarningMin])->toBe([70, 50]);

    // An existing Global row (created before these columns) behaves the same.
    $global = SystemSetting::factory()->global()->create();
    expect($global->plan_cutoff_day)->toBe(2)
        ->and($global->plan_cutoff_time)->toBe('17:00')
        ->and($global->report_include_registers)->toBeTrue()
        ->and(settingsResolver()->planVisitSettingsForIds(...$this->ids))->toEqual(PlanVisitSettings::defaults());
});

it('resolves a sales from the sales\' own organisation, most specific assignment first', function () {
    SystemSetting::factory()->forCluster($this->clus)->inheriting()->create([
        'badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id, 'region_id' => $this->reg->id, 'plan_cutoff_day' => 4,
    ]);
    SystemSetting::factory()->forRegion($this->reg)->inheriting()->create([
        'badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id, 'plan_cutoff_day' => 3,
    ]);

    $inCluster = User::factory()->create();
    $inCluster->regions()->attach($this->reg->id);
    $inCluster->clusters()->attach($this->clus->id);
    $inRegion = User::factory()->create();
    $inRegion->regions()->attach($this->reg->id);
    $nowhere = User::factory()->create();

    $resolver = settingsResolver();

    expect($resolver->planVisitSettingsForUser($inCluster)->cutoffDay)->toBe(4)
        ->and($resolver->planVisitSettingsForUser($inRegion)->cutoffDay)->toBe(3)
        ->and($resolver->planVisitSettingsForUser($nowhere)->cutoffDay)->toBe(2)
        ->and($resolver->userPaths([$inCluster->id, $inRegion->id]))->toBe([
            $inCluster->id => [$this->bu->id, $this->div->id, $this->reg->id, $this->clus->id],
            $inRegion->id => [$this->bu->id, $this->div->id, $this->reg->id, null],
        ])
        ->and(array_map(fn (PlanVisitSettings $s) => $s->cutoffDay, $resolver->planVisitSettingsForUsers([$inCluster->id, $nowhere->id])))
        ->toBe([$inCluster->id => 4, $nowhere->id => 2]);
});

it('never lets a warning minimum pass its success minimum', function () {
    $settings = PlanVisitSettings::fromValues(['report_status_success_min' => 60, 'report_status_warning_min' => 80, 'plan_cutoff_time' => '25:00', 'plan_cutoff_day' => 9]);

    // A parent edit can meet a lower level's own warning value: the band stays, one point wide.
    expect($settings->statusSuccessMin)->toBe(60)
        ->and($settings->statusWarningMin)->toBe(59)
        ->and(PlanVisitSettings::fromValues(['report_porsi_success_min' => 50, 'report_porsi_warning_min' => 50])->porsiWarningMin)->toBe(49)
        ->and(PlanVisitSettings::fromValues(['report_status_success_min' => 0, 'report_status_warning_min' => 0])->statusSuccessMin)->toBe(1)
        ->and([$settings->cutoffDay, $settings->cutoffHour, $settings->cutoffMinute])->toBe([2, 17, 0]);
});

it('maps the weekly plan and report choices to stored values', function () {
    expect(SystemSettingResource::normalizeRuleData([
        'plan_cutoff_day' => 'inherit', 'plan_cutoff_time' => '', 'report_include_registers' => 'inherit',
        'report_status_success_min' => '', 'report_porsi_warning_min' => null,
    ]))->toBe([
        'plan_cutoff_day' => null, 'plan_cutoff_time' => null, 'report_include_registers' => null,
        'report_status_success_min' => null, 'report_porsi_warning_min' => null,
    ])
        ->and(SystemSettingResource::normalizeRuleData([
            'plan_cutoff_day' => '0', 'plan_cutoff_time' => '9.30', 'report_include_registers' => '0', 'report_status_warning_min' => '65',
        ]))->toBe([
            'plan_cutoff_day' => 0, 'plan_cutoff_time' => '09:30', 'report_include_registers' => false, 'report_status_warning_min' => 65,
        ]);
});

it('saves the weekly plan and report rules from the admin form and validates the thresholds', function () {
    Filament::setCurrentPanel('admin');
    $permissions = collect(['ViewAny:SystemSetting', 'Create:SystemSetting', 'Update:SystemSetting', 'View:SystemSetting'])
        ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    $role = Role::factory()->create(['name' => 'SA '.uniqid(), 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);
    $admin = User::factory()->create(['role_id' => $role->id]);
    $admin->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($admin);

    // Siap-siap above or equal to the inherited Tercapai (90) is refused; 89 is the highest allowed.
    foreach ([95, 90] as $warning) {
        Livewire::test(ListSystemSettings::class)
            ->callAction(TestAction::make('edit')->table($this->division), data: ['report_status_warning_min' => $warning])
            ->assertHasFormErrors(['report_status_warning_min']);
    }
    // Tercapai equal to the inherited Siap-siap (70), and an explicit equal pair, are refused too.
    Livewire::test(ListSystemSettings::class)
        ->callAction(TestAction::make('edit')->table($this->division), data: ['report_status_success_min' => 70])
        ->assertHasFormErrors(['report_status_success_min']);
    Livewire::test(ListSystemSettings::class)
        ->callAction(TestAction::make('edit')->table($this->division), data: ['report_porsi_success_min' => 60, 'report_porsi_warning_min' => 60])
        ->assertHasFormErrors(['report_porsi_success_min', 'report_porsi_warning_min']);
    Livewire::test(ListSystemSettings::class)
        ->callAction(TestAction::make('edit')->table($this->division), data: ['report_status_warning_min' => 89])
        ->assertHasNoFormErrors();
    $this->division->update(['report_status_warning_min' => null]);

    Livewire::test(ListSystemSettings::class)
        ->callAction(TestAction::make('edit')->table($this->division), data: [
            'plan_cutoff_day' => '4',
            'plan_cutoff_time' => '12:30',
            'report_include_registers' => '0',
            'report_status_success_min' => 85,
            'report_status_warning_min' => 60,
            'report_porsi_success_min' => null,
            'report_porsi_warning_min' => null,
        ])
        ->assertHasNoFormErrors();

    $this->division->refresh();
    expect($this->division->plan_cutoff_day)->toBe(4)
        ->and($this->division->plan_cutoff_time)->toBe('12:30')
        ->and($this->division->report_include_registers)->toBeFalse()
        ->and($this->division->report_status_success_min)->toBe(85)
        ->and($this->division->report_porsi_success_min)->toBeNull()
        ->and(settingsResolver()->planVisitSettingsForIds(...$this->ids)->porsiSuccessMin)->toBe(70);

    // Reopened, a stored "Tidak" shows as Tidak, not as "Ikuti level di atas".
    Livewire::test(ListSystemSettings::class)
        ->mountAction(TestAction::make('edit')->table($this->division))
        ->assertActionDataSet(['report_include_registers' => '0', 'allow_register_visit' => '1', 'plan_cutoff_day' => '4']);

    // A new lower level starts by following the level above.
    Livewire::test(ListSystemSettings::class)
        ->mountAction('create')
        ->assertActionDataSet(['plan_cutoff_day' => 'inherit', 'report_include_registers' => 'inherit']);
});

it('keeps the Ya and Tidak labels on their own values on every level', function () {
    $options = ['1' => 'Ya', '0' => 'Tidak'];

    expect(SystemSettingResource::ruleChoiceOptions($options, global: false))->toBe(['inherit' => 'Ikuti level di atas', 1 => 'Ya', 0 => 'Tidak'])
        ->and(SystemSettingResource::ruleChoiceOptions($options, global: true))->toBe([1 => 'Ya', 0 => 'Tidak'])
        ->and(SystemSettingResource::ruleChoiceOptions(PlanVisitWeeklyCutoff::DAY_LABELS, global: false)[3])->toBe('Kamis');
});

it('saves an unrelated edit of a Global row that predates the new rules', function () {
    Filament::setCurrentPanel('admin');
    $permissions = collect(['ViewAny:SystemSetting', 'Update:SystemSetting', 'View:SystemSetting'])
        ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    $role = Role::factory()->create(['name' => 'SA '.uniqid(), 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);
    $admin = User::factory()->create(['role_id' => $role->id]);
    $admin->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($admin);

    // As the migration leaves it: inserted without the model, the new columns NULL.
    SystemSetting::query()->where('scope_level', SystemSetting::SCOPE_GLOBAL)->delete();
    $id = \Illuminate\Support\Facades\DB::table('system_settings')->insertGetId([
        'scope_level' => 'global', 'allow_register_visit' => false, 'default_register_radius' => 100, 'plan_visit_min_days' => 4,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $global = SystemSetting::query()->findOrFail($id);
    expect($global->plan_cutoff_day)->toBeNull();

    Livewire::test(ListSystemSettings::class)
        ->mountAction(TestAction::make('edit')->table($global))
        ->assertActionDataSet([
            'allow_register_visit' => '0', 'plan_cutoff_day' => '2', 'plan_cutoff_time' => '17:00', 'report_include_registers' => '1',
            'report_status_success_min' => 90, 'report_porsi_warning_min' => 50,
        ])
        ->setActionData(['plan_visit_min_days' => 5])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $global->refresh();
    expect($global->plan_visit_min_days)->toBe(5)
        ->and($global->plan_cutoff_day)->toBe(2)
        ->and($global->plan_cutoff_time)->toBe('17:00')
        ->and($global->report_include_registers)->toBeTrue()
        ->and($global->report_status_success_min)->toBe(90);
});

it('shows the Global cut-off as its value, not as following a level above', function () {
    SystemSetting::query()->where('scope_level', SystemSetting::SCOPE_GLOBAL)->delete();
    $id = \Illuminate\Support\Facades\DB::table('system_settings')->insertGetId([
        'scope_level' => 'global', 'allow_register_visit' => false, 'default_register_radius' => 100, 'plan_visit_min_days' => 3,
    ]);
    $global = SystemSetting::query()->findOrFail($id);
    settingsResolver();

    expect(SystemSettingResource::cutoffColumnState($global))->toBe('Rabu 17.00 (bawaan)');

    $global->update(['plan_cutoff_day' => 3, 'plan_cutoff_time' => '12:00']);
    settingsResolver();

    expect(SystemSettingResource::cutoffColumnState($global->fresh()))->toBe('Kamis 12.00')
        // A lower level that sets nothing follows the level above.
        ->and(SystemSettingResource::cutoffColumnState($this->division))->toBeNull();
});
