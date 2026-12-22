<?php

use App\Filament\Resources\Registers\Pages\CreateRegister;
use App\Filament\Resources\Registers\Pages\EditRegister;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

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

    SystemSetting::query()->delete();
    $global = SystemSetting::create(['scope_level' => SystemSetting::SCOPE_GLOBAL]);
    $global->registerAttributes()->createMany([
        ['key' => 'lama_usaha', 'label' => 'Lama Usaha', 'type' => 'number', 'lead_requirement' => 'optional', 'noo_requirement' => 'required', 'suffix' => 'tahun', 'sort_order' => 1],
        ['key' => 'status_bangunan', 'label' => 'Status Bangunan', 'type' => 'select', 'options' => ['Milik Pribadi', 'Sewa'], 'lead_requirement' => 'hidden', 'noo_requirement' => 'optional', 'sort_order' => 2],
    ]);

    $division = SystemSetting::create(['scope_level' => SystemSetting::SCOPE_DIVISION, 'badanusaha_id' => $this->bu->id, 'division_id' => $this->div->id]);
    $division->registerAttributes()->create(['key' => 'brand', 'label' => 'Brand', 'type' => 'text', 'lead_requirement' => 'optional', 'noo_requirement' => 'required', 'sort_order' => 3]);
});

function adminRegisterFormData(object $test, array $overrides = []): array
{
    return array_merge([
        'nama_outlet' => 'Outlet Test',
        'distric' => 'D01',
        'alamat_outlet' => 'Jalan Test',
        'nama_pemilik_outlet' => 'Pemilik Test',
        'nomer_tlp_outlet' => '08123',
        'latlong' => '0,0',
        'ktp_outlet' => fake()->numerify('################'),
        'poto_shop_sign' => UploadedFile::fake()->image('sign.jpg'),
        'poto_depan' => UploadedFile::fake()->image('front.jpg'),
        'poto_kiri' => UploadedFile::fake()->image('left.jpg'),
        'poto_kanan' => UploadedFile::fake()->image('right.jpg'),
        'poto_ktp' => UploadedFile::fake()->image('ktp.jpg'),
        'video' => UploadedFile::fake()->create('toko.mp4', 1024, 'video/mp4'),
        'oppo' => 0, 'vivo' => 0, 'realme' => 0, 'samsung' => 0, 'xiaomi' => 0, 'fl' => 0,
        'created_by_id' => $test->user->id,
        'type' => 'NOO',
        'badanusaha_id' => $test->bu->id,
        'divisi_id' => $test->div->id,
        'region_id' => $test->reg->id,
        'cluster_id' => $test->clus->id,
        'tm_id' => $test->user->id,
    ], $overrides);
}

it('shows the System Settings attributes for the selected hierarchy and type', function (): void {
    Livewire::test(CreateRegister::class)
        ->fillForm(['type' => 'NOO'])
        ->assertFormFieldExists('attribute_values.lama_usaha', fn ($field) => $field->isRequired())
        ->assertFormFieldExists('attribute_values.status_bangunan')
        ->assertFormFieldDoesNotExist('attribute_values.brand')
        ->fillForm(['badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id])
        ->assertFormFieldExists('attribute_values.brand', fn ($field) => $field->isRequired())
        ->fillForm(['type' => 'LEAD'])
        ->assertFormFieldExists('attribute_values.lama_usaha', fn ($field) => ! $field->isRequired())
        ->assertFormFieldDoesNotExist('attribute_values.status_bangunan');
});

it('requires and stores custom attributes when creating from the admin panel', function (): void {
    Livewire::test(CreateRegister::class)
        ->fillForm(adminRegisterFormData($this))
        ->call('create')
        ->assertHasFormErrors(['attribute_values.lama_usaha' => 'required', 'attribute_values.brand' => 'required']);

    Livewire::test(CreateRegister::class)
        ->fillForm(adminRegisterFormData($this, ['attribute_values' => ['lama_usaha' => '5', 'status_bangunan' => 'Sewa', 'brand' => 'Oppo']]))
        ->call('create')
        ->assertHasNoFormErrors();

    $register = Register::query()->latest('id')->firstOrFail();

    expect($register->custom_attributes)->toMatchArray([
        'lama_usaha' => ['label' => 'Lama Usaha', 'type' => 'number', 'value' => 5, 'suffix' => 'tahun'],
        'status_bangunan' => ['label' => 'Status Bangunan', 'type' => 'select', 'value' => 'Sewa'],
        'brand' => ['label' => 'Brand', 'type' => 'text', 'value' => 'Oppo'],
    ]);
});

it('fills and updates custom attributes on the edit form', function (): void {
    Livewire::test(CreateRegister::class)
        ->fillForm(adminRegisterFormData($this, ['attribute_values' => ['lama_usaha' => '5', 'brand' => 'Oppo']]))
        ->call('create')
        ->assertHasNoFormErrors();

    $register = Register::query()->latest('id')->firstOrFail();

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->assertFormSet(['attribute_values.lama_usaha' => 5, 'attribute_values.brand' => 'Oppo'])
        ->fillForm(['attribute_values.lama_usaha' => '7', 'attribute_values.brand' => ''])
        ->call('save')
        ->assertHasFormErrors(['attribute_values.brand' => 'required'])
        ->fillForm(['attribute_values.brand' => 'Vivo'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh()->custom_attributes['lama_usaha']['value'])->toBe(7)
        ->and($register->custom_attributes['brand']['value'])->toBe('Vivo');
});

it('rejects a non-image file in an image attribute', function (): void {
    \Illuminate\Support\Facades\Storage::fake(\App\Support\StorageDisk::default());
    SystemSetting::query()->where('scope_level', SystemSetting::SCOPE_DIVISION)->first()
        ->registerAttributes()->create(['key' => 'doc', 'label' => 'Dokumen', 'type' => 'image', 'lead_requirement' => 'optional', 'noo_requirement' => 'required', 'sort_order' => 4]);

    Livewire::test(CreateRegister::class)
        ->fillForm(adminRegisterFormData($this, ['attribute_values' => [
            'lama_usaha' => '5', 'brand' => 'Oppo',
            'doc' => [UploadedFile::fake()->createWithContent('doc.txt', 'not an image')],
        ]]))
        ->call('create')
        ->assertHasFormErrors(['attribute_values.doc']);

    expect(Register::query()->count())->toBe(0);

    Livewire::test(CreateRegister::class)
        ->fillForm(adminRegisterFormData($this, ['attribute_values' => [
            'lama_usaha' => '5', 'brand' => 'Oppo',
            'doc' => [UploadedFile::fake()->image('doc.png')],
        ]]))
        ->call('create')
        ->assertHasNoFormErrors();

    $path = Register::query()->latest('id')->first()->custom_attributes['doc']['value'];
    expect($path)->toEndWith('.png');
});
