<?php

use App\Filament\Resources\Registers\Pages\EditRegister;
use App\Filament\Resources\Registers\Pages\ViewRegister;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\RegisterAttributeService;
use App\Support\OutletChangeArchivePresenter;
use App\Support\StorageDisk;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    Storage::fake(StorageDisk::default());

    $permissions = collect(['ViewAny:Register', 'Create:Register', 'Update:Register', 'View:Register'])
        ->map(fn (string $name): Permission => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

    $role = Role::factory()->create(['name' => 'SUPER ADMIN', 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);

    $this->user = User::factory()->create(['role_id' => $role->id]);
    $this->user->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($this->user);

    $this->bu = BadanUsaha::factory()->create();
    $this->div = Division::factory()->create(['badanusaha_id' => $this->bu->id]);
    $this->reg = Region::factory()->create(['badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id]);
    $this->clus = Cluster::factory()->create(['badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id]);
    $this->clus2 = Cluster::factory()->create(['badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id]);

    SystemSetting::query()->delete();
    $this->global = SystemSetting::create(['scope_level' => SystemSetting::SCOPE_GLOBAL]);
    $this->org = ['badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id, 'cluster_id' => $this->clus->id];
});

function editAttributeRegister(object $test, array $attributes, array $extra = []): Register
{
    return Register::factory()->create([
        ...$test->org,
        'custom_attributes' => $attributes,
        'tm_id' => $test->user->id,
        'created_by_id' => $test->user->id,
        ...$extra,
    ]);
}

/*
 * An image attribute that is not in the form when the edit page opens
 * (hidden for the record's type, or inactive in its cluster) used to get its
 * stored path as a plain string. When a live change made the FileUpload
 * appear, rendering it (getUploadedFiles) and saving failed with
 * "foreach() argument must be of type array|object, string given".
 */
it('keeps a stored image usable when switching a NOO register to LEAD', function (): void {
    $this->global->registerAttributes()->create(['key' => 'foto_lead', 'label' => 'Foto Lead', 'type' => 'image', 'lead_requirement' => 'optional', 'noo_requirement' => 'hidden', 'sort_order' => 1]);
    $register = editAttributeRegister($this, ['foto_lead' => ['label' => 'Foto Lead', 'type' => 'image', 'value' => 'ra2611081149-68d6b8-abc.jpg']], ['type' => 'NOO']);

    $page = Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->set('data.type', 'LEAD');

    $files = $page->instance()->callSchemaComponentMethod('form.attribute_values.foto_lead', 'getUploadedFiles');
    expect(collect($files)->pluck('name')->all())->toBe(['ra2611081149-68d6b8-abc.jpg']);

    $page->call('save')->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['foto_lead']['value'])->toBe('ra2611081149-68d6b8-abc.jpg');
});

it('keeps a stored image usable when switching a LEAD register to NOO', function (): void {
    $this->global->registerAttributes()->create(['key' => 'foto_nota', 'label' => 'Foto Nota', 'type' => 'image', 'lead_requirement' => 'hidden', 'noo_requirement' => 'optional', 'sort_order' => 1]);
    $register = editAttributeRegister($this, ['foto_nota' => ['label' => 'Foto Nota', 'type' => 'image', 'value' => 'nota.jpg']], ['type' => 'LEAD']);

    $page = Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->set('data.type', 'NOO')
        ->fillForm(['ktp_outlet' => '1234567890123456']);

    $page->call('callSchemaComponentMethod', 'form.attribute_values.foto_nota', 'getUploadedFiles');
    $page->call('save')->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['foto_nota']['value'])->toBe('nota.jpg');
});

it('keeps a stored image usable when moving to a cluster where the attribute is active', function (): void {
    $this->global->registerAttributes()->create(['key' => 'foto_nota', 'label' => 'Foto Nota', 'type' => 'image', 'sort_order' => 1]);
    $cluster = SystemSetting::create(['scope_level' => SystemSetting::SCOPE_CLUSTER, 'badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id, 'region_id' => $this->reg->id, 'cluster_id' => $this->clus->id]);
    $cluster->registerAttributes()->create(['key' => 'foto_nota', 'label' => 'Foto Nota', 'type' => 'image', 'is_active' => false, 'sort_order' => 1]);
    $register = editAttributeRegister($this, ['foto_nota' => ['label' => 'Foto Nota', 'type' => 'image', 'value' => 'x.jpg']], ['type' => 'NOO']);

    $page = Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->set('data.cluster_id', $this->clus2->id);

    $page->call('callSchemaComponentMethod', 'form.attribute_values.foto_nota', 'getUploadedFiles');
    $page->call('save')->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['foto_nota']['value'])->toBe('x.jpg');
});

function clusterAttributeOverride(object $test, int $clusterId, array $attribute): void
{
    SystemSetting::create([
        'scope_level' => SystemSetting::SCOPE_CLUSTER,
        'badanusaha_id' => $test->bu->id,
        'division_id' => $test->div->id,
        'region_id' => $test->reg->id,
        'cluster_id' => $clusterId,
    ])->registerAttributes()->create(['key' => 'k', 'label' => 'K', 'sort_order' => 1, ...$attribute]);
}

it('keeps a stored image after moving to a cluster where the key is text and back', function (): void {
    $this->global->registerAttributes()->create(['key' => 'k', 'label' => 'K', 'type' => 'image', 'sort_order' => 1]);
    clusterAttributeOverride($this, $this->clus2->id, ['type' => 'text']);
    $register = editAttributeRegister($this, ['k' => ['label' => 'K', 'type' => 'image', 'value' => 'x.jpg']], ['type' => 'NOO']);

    $page = Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->set('data.cluster_id', $this->clus2->id)
        ->assertFormSet(['attribute_values.k' => null])
        ->set('data.cluster_id', $this->clus->id);

    $page->call('callSchemaComponentMethod', 'form.attribute_values.k', 'getUploadedFiles');
    $page->call('save')->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['k'])->toBe(['label' => 'K', 'type' => 'image', 'value' => 'x.jpg']);
});

it('leaves a stored value that does not fit an attribute appearing after a live change as stored', function (array $definition, array $entry): void {
    $this->global->registerAttributes()->create(['key' => 'k', 'label' => 'K', 'sort_order' => 1, ...$definition]);
    clusterAttributeOverride($this, $this->clus->id, ['type' => $definition['type'], 'is_active' => false]);
    $register = editAttributeRegister($this, ['k' => ['label' => 'K', ...$entry]], ['type' => 'NOO']);

    $page = Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->set('data.cluster_id', $this->clus2->id);

    $page->call('callSchemaComponentMethod', 'form.attribute_values.k', 'getUploadedFiles');
    $page->call('save')->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['k'])->toBe(['label' => 'K', ...$entry]);
})->with([
    'text under an image' => [['type' => 'image'], ['type' => 'text', 'value' => 'catatan lama']],
    'text under a number' => [['type' => 'number'], ['type' => 'text', 'value' => 'abc']],
    'out of range number' => [['type' => 'number', 'max_value' => 10], ['type' => 'number', 'value' => 99]],
    'unparseable date' => [['type' => 'date'], ['type' => 'text', 'value' => 'bukan tanggal']],
]);

it('fills a stored value once the admin moves to a cluster where it fits', function (): void {
    $this->global->registerAttributes()->create(['key' => 'k', 'label' => 'K', 'type' => 'text', 'sort_order' => 1]);
    clusterAttributeOverride($this, $this->clus->id, ['type' => 'image']);
    $register = editAttributeRegister($this, ['k' => ['label' => 'K', 'type' => 'text', 'value' => 'hello']], ['type' => 'NOO']);

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->assertFormSet(fn (array $state): bool => blank($state['attribute_values']['k'] ?? null))
        ->set('data.cluster_id', $this->clus2->id)
        ->assertFormSet(['attribute_values.k' => 'hello'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['k'])->toBe(['label' => 'K', 'type' => 'text', 'value' => 'hello']);
});

it('keeps a value typed by the admin across a live change', function (): void {
    $this->global->registerAttributes()->create(['key' => 'g_text', 'label' => 'G', 'type' => 'text', 'sort_order' => 1]);
    $register = editAttributeRegister($this, ['g_text' => ['label' => 'G', 'type' => 'text', 'value' => 'lama']], ['type' => 'NOO']);

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->fillForm(['attribute_values.g_text' => 'baru'])
        ->set('data.type', 'LEAD')
        ->set('data.type', 'NOO')
        ->assertFormSet(['attribute_values.g_text' => 'baru'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['g_text']['value'])->toBe('baru');
});

it('does not block an unrelated edit on a stored value that no longer fits, and keeps it', function (string $key, array $entry): void {
    $this->global->registerAttributes()->createMany([
        ['key' => 'a_num', 'label' => 'A', 'type' => 'number', 'min_value' => 1, 'max_value' => 10, 'sort_order' => 1],
        ['key' => 'b_sel', 'label' => 'B', 'type' => 'select', 'options' => ['X', 'Y'], 'sort_order' => 2],
        ['key' => 'f_text', 'label' => 'F', 'type' => 'text', 'max_value' => 3, 'sort_order' => 3],
    ]);
    $register = editAttributeRegister($this, [$key => ['label' => 'L', ...$entry]], ['type' => 'NOO']);

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->assertFormSet(["attribute_values.{$key}" => null])
        ->fillForm(['nama_outlet' => 'Nama Baru'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh()->nama_outlet)->toBe('Nama Baru')
        ->and($register->custom_attributes[$key])->toBe(['label' => 'L', ...$entry]);
})->with([
    'number stored as text (type changed)' => ['a_num', ['type' => 'text', 'value' => 'abc']],
    'number now out of range' => ['a_num', ['type' => 'number', 'value' => 99]],
    'select option removed' => ['b_sel', ['type' => 'select', 'value' => 'Z']],
    'select stored as boolean (type changed)' => ['b_sel', ['type' => 'boolean', 'value' => true]],
    'text now longer than max' => ['f_text', ['type' => 'text', 'value' => 'abcdef']],
]);

it('does not rewrite a stored value of another type on an unrelated save', function (string $key, array $entry): void {
    $this->global->registerAttributes()->createMany([
        ['key' => 'c_date', 'label' => 'C', 'type' => 'date', 'sort_order' => 1],
        ['key' => 'd_bool', 'label' => 'D', 'type' => 'boolean', 'sort_order' => 2],
        ['key' => 'e_img', 'label' => 'E', 'type' => 'image', 'sort_order' => 3],
    ]);
    $register = editAttributeRegister($this, [$key => ['label' => 'L', ...$entry]], ['type' => 'NOO']);

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes[$key] ?? null)->toBe(['label' => 'L', ...$entry]);
})->with([
    'date stored as boolean' => ['c_date', ['type' => 'boolean', 'value' => true]],
    'date stored as number' => ['c_date', ['type' => 'number', 'value' => 5]],
    'date stored as text' => ['c_date', ['type' => 'text', 'value' => 'abc']],
    'boolean stored as text' => ['d_bool', ['type' => 'text', 'value' => 'abc']],
    'image stored as boolean' => ['e_img', ['type' => 'boolean', 'value' => true]],
]);

it('replaces a stale stored value with a new one and clears a valid value emptied by the admin', function (): void {
    $this->global->registerAttributes()->createMany([
        ['key' => 'b_sel', 'label' => 'B', 'type' => 'select', 'options' => ['X', 'Y'], 'sort_order' => 1],
        ['key' => 'g_text', 'label' => 'G', 'type' => 'text', 'sort_order' => 2],
    ]);
    $register = editAttributeRegister($this, [
        'b_sel' => ['label' => 'B', 'type' => 'select', 'value' => 'Z'],
        'g_text' => ['label' => 'G', 'type' => 'text', 'value' => 'lama'],
    ], ['type' => 'NOO']);

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->assertFormSet(['attribute_values.g_text' => 'lama'])
        ->fillForm(['attribute_values.b_sel' => 'Y', 'attribute_values.g_text' => ''])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes)->toBe([
        'b_sel' => ['label' => 'B', 'type' => 'select', 'value' => 'Y'],
    ]);
});

it('renders edit and view pages for registers holding custom attributes', function (string $type): void {
    $this->global->registerAttributes()->createMany([
        ['key' => 'foto_nota', 'label' => 'Foto Nota', 'type' => 'image', 'sort_order' => 1],
        ['key' => 'c_date', 'label' => 'C', 'type' => 'date', 'sort_order' => 2],
        ['key' => 'd_bool', 'label' => 'D', 'type' => 'boolean', 'sort_order' => 3],
    ]);
    $register = editAttributeRegister($this, [
        'foto_nota' => ['label' => 'Foto', 'type' => 'image', 'value' => 'ra2611081149-68d6b8-abc.jpg'],
        'c_date' => ['label' => 'C', 'type' => 'date', 'value' => '2026-01-02'],
        'd_bool' => ['label' => 'D', 'type' => 'boolean', 'value' => false],
        'old_date' => ['label' => 'Old', 'type' => 'date', 'value' => 'abc'],
    ], ['type' => $type]);

    $this->get(EditRegister::getUrl(['record' => $register]))->assertOk();
    $this->get(ViewRegister::getUrl(['record' => $register]))->assertOk();

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['c_date']['value'])->toBe('2026-01-02')
        ->and($register->custom_attributes['d_bool']['value'])->toBeFalse()
        ->and($register->custom_attributes['old_date']['value'])->toBe('abc');
})->with(['NOO', 'LEAD']);

it('presents stored values of an unexpected shape as text instead of failing', function (): void {
    $items = collect(app(RegisterAttributeService::class)->present([
        'tgl_ok' => ['label' => 'Tgl', 'type' => 'date', 'value' => '2026-01-02'],
        'tgl_bad' => ['label' => 'Tgl Lama', 'type' => 'date', 'value' => 'bukan tanggal'],
        'catatan' => ['label' => 'Catatan', 'type' => 'text', 'value' => ['a', 'b']],
        'foto' => ['label' => 'Foto', 'type' => 'image', 'value' => ['x.jpg']],
        'flag' => ['label' => 'Flag', 'type' => 'boolean', 'value' => 'false'],
        'teks_bool' => ['label' => 'Teks', 'type' => 'text', 'value' => true],
    ]))->pluck('display_value', 'key');

    expect($items['tgl_ok'])->toBe('02 Jan 2026')
        ->and($items['tgl_bad'])->toBe('bukan tanggal')
        ->and($items['catatan'])->toBe('a, b')
        ->and($items['foto'])->toBe(StorageDisk::url('x.jpg'))
        ->and($items['flag'])->toBe('Tidak')
        ->and($items['teks_bool'])->toBe('Ya');

    expect(OutletChangeArchivePresenter::formatValue('custom_attributes', [
        'tgl_bad' => ['label' => 'Tgl Lama', 'type' => 'date', 'value' => 'bukan tanggal'],
    ]))->toBe('Tgl Lama: bukan tanggal');
});
