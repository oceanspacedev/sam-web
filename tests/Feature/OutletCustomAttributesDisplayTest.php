<?php

use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Filament\Resources\Outlets\Pages\ViewOutlet;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $permissions = collect(['ViewAny:Outlet', 'View:Outlet', 'Update:Outlet'])
        ->map(fn (string $name): Permission => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

    $role = Role::factory()->create(['name' => 'SUPER ADMIN', 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);

    $this->user = User::factory()->create(['role_id' => $role->id]);
    $this->user->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($this->user);

    $bu = BadanUsaha::factory()->create();
    $div = Division::factory()->create(['badanusaha_id' => $bu->id]);
    $reg = Region::factory()->create(['badanusaha_id' => $bu->id, 'divisi_id' => $div->id]);
    $clus = Cluster::factory()->create(['badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id]);
    $this->org = ['badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id, 'cluster_id' => $clus->id];

    $this->registerAttributes = [
        'lama_usaha' => ['label' => 'Lama Usaha', 'type' => 'number', 'value' => 4, 'suffix' => 'tahun'],
        'ada_etalase' => ['label' => 'Ada Etalase', 'type' => 'boolean', 'value' => true],
        'foto_npwp' => ['label' => 'Foto NPWP', 'type' => 'image', 'value' => 'npwp.jpg'],
    ];
});

it('falls back to the source register attributes when the outlet has none', function (): void {
    $register = Register::factory()->create([...$this->org, 'custom_attributes' => $this->registerAttributes]);
    $outlet = Outlet::factory()->create([...$this->org, 'register_id' => $register->id, 'custom_attributes' => null]);

    expect($outlet->effectiveCustomAttributes())->toBe($this->registerAttributes)
        ->and(collect($outlet->presentedCustomAttributes())->pluck('display_value', 'key')->all())
        ->toMatchArray(['lama_usaha' => '4 tahun', 'ada_etalase' => 'Ya']);
});

it('prefers the outlet snapshot over the register attributes', function (): void {
    $register = Register::factory()->create([...$this->org, 'custom_attributes' => $this->registerAttributes]);
    $own = ['brand' => ['label' => 'Brand', 'type' => 'select', 'value' => 'ORAIMO']];
    $outlet = Outlet::factory()->create([...$this->org, 'register_id' => $register->id, 'custom_attributes' => $own]);

    expect($outlet->effectiveCustomAttributes())->toBe($own);
});

it('has no custom attributes without a snapshot or a register', function (): void {
    $outlet = Outlet::factory()->create([...$this->org, 'register_id' => null, 'custom_attributes' => null]);

    expect($outlet->presentedCustomAttributes())->toBe([]);
});

it('shows the register custom attributes on the outlet detail page', function (): void {
    $register = Register::factory()->create([...$this->org, 'custom_attributes' => $this->registerAttributes]);
    $outlet = Outlet::factory()->create([...$this->org, 'register_id' => $register->id]);

    Livewire::test(ViewOutlet::class, ['record' => $outlet->getRouteKey()])
        ->assertOk()
        ->assertSee('Atribut Tambahan')
        ->assertSee('Lama Usaha')
        ->assertSee('4 tahun')
        ->assertSee('Ada Etalase')
        ->assertSee('Foto NPWP');
});

it('hides the custom attribute section when there are none', function (): void {
    $outlet = Outlet::factory()->create([...$this->org, 'register_id' => null]);

    Livewire::test(ViewOutlet::class, ['record' => $outlet->getRouteKey()])
        ->assertOk()
        ->assertDontSee('Atribut Tambahan');
});

it('lists the custom attributes in the outlet table column', function (): void {
    $register = Register::factory()->create([...$this->org, 'custom_attributes' => $this->registerAttributes]);
    $outlet = Outlet::factory()->create([...$this->org, 'register_id' => $register->id]);

    Livewire::test(ListOutlets::class)
        ->loadTable()
        ->toggleAllTableColumns()
        ->assertCanSeeTableRecords([$outlet])
        ->assertTableColumnStateSet('custom_attributes', ['Lama Usaha: 4 tahun', 'Ada Etalase: Ya', 'Foto NPWP: Ada'], $outlet);
});
