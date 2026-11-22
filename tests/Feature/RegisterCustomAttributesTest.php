<?php

use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Region;
use App\Models\Register;
use App\Models\RegisterAttribute;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(\App\Http\Middleware\RateLimitUploads::class);

    $suffix = uniqid();
    $this->bu = BadanUsaha::create(['name' => 'BU-'.$suffix]);
    $this->div = Division::create(['name' => 'DIV-'.$suffix, 'badanusaha_id' => $this->bu->id]);
    $this->reg = Region::create(['name' => 'REG-'.$suffix, 'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id]);
    $this->clus = Cluster::create(['name' => 'CLUS-'.$suffix, 'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id]);

    $role = Role::create(['name' => 'DM-'.$suffix, 'can_access_web' => true, 'organizational_scope_level' => 'cluster']);
    $this->user = User::factory()->create(['role_id' => $role->id]);
    $this->user->badanUsahas()->attach($this->bu->id);
    $this->user->divisis()->attach($this->div->id);
    $this->user->regions()->attach($this->reg->id);
    $this->user->clusters()->attach($this->clus->id);

    $this->global = SystemSetting::create(['scope_level' => SystemSetting::SCOPE_GLOBAL]);
    $this->global->registerAttributes()->createMany([
        ['key' => 'lama_usaha', 'label' => 'Lama Usaha', 'type' => 'number', 'lead_requirement' => 'required', 'noo_requirement' => 'required', 'min_value' => 0, 'max_value' => 100, 'suffix' => 'tahun', 'sort_order' => 1],
        ['key' => 'status_bangunan', 'label' => 'Status Bangunan', 'type' => 'select', 'options' => ['Milik Pribadi', 'Sewa'], 'lead_requirement' => 'required', 'noo_requirement' => 'required', 'sort_order' => 2],
        ['key' => 'foto_npwp', 'label' => 'Foto NPWP', 'type' => 'image', 'lead_requirement' => 'optional', 'noo_requirement' => 'optional', 'sort_order' => 3],
    ]);
});

function customAttributeRegisterPayload(object $test, array $attributes = []): array
{
    return [
        'nama_outlet' => 'Outlet '.uniqid(),
        'alamat_outlet' => 'Jl. Test',
        'nama_pemilik' => 'Pemilik',
        'nomer_pemilik' => '081234567890',
        'nomer_perwakilan' => '081234567891',
        'distric' => 'D01',
        'latlong' => '-6.2,106.8',
        'oppo' => 1, 'vivo' => 1, 'samsung' => 1, 'xiaomi' => 1, 'realme' => 1, 'fl' => 1,
        'badanusaha_id' => $test->bu->id,
        'divisi_id' => $test->div->id,
        'region_id' => $test->reg->id,
        'cluster_id' => $test->clus->id,
        'photo0' => UploadedFile::fake()->image('foto-shop-sign.jpg'),
        'photo1' => UploadedFile::fake()->image('fotodepan.jpg'),
        'photo2' => UploadedFile::fake()->image('fotokanan.jpg'),
        'photo3' => UploadedFile::fake()->image('fotokiri.jpg'),
        'attributes' => $attributes,
    ];
}

test('attributes merge across the hierarchy and more specific levels override by key', function () {
    $divisionSetting = SystemSetting::create([
        'scope_level' => SystemSetting::SCOPE_DIVISION,
        'badanusaha_id' => $this->bu->id,
        'division_id' => $this->div->id,
    ]);
    $divisionSetting->registerAttributes()->createMany([
        // Override: make it optional and relabel
        ['key' => 'lama_usaha', 'label' => 'Lama Berdiri', 'type' => 'number', 'lead_requirement' => 'optional', 'noo_requirement' => 'optional', 'sort_order' => 1],
        // Hide an inherited attribute
        ['key' => 'foto_npwp', 'label' => 'Foto NPWP', 'type' => 'image', 'is_active' => false],
        // New, NOO only
        ['key' => 'omzet', 'label' => 'Omzet', 'type' => 'number', 'lead_requirement' => 'hidden', 'noo_requirement' => 'required', 'sort_order' => 5],
    ]);

    $query = http_build_query([
        'badanusaha_id' => $this->bu->id,
        'divisi_id' => $this->div->id,
        'region_id' => $this->reg->id,
        'cluster_id' => $this->clus->id,
    ]);

    $lead = $this->actingAs($this->user, 'sanctum')->getJson("/api/register-attributes?{$query}&type=LEAD");
    $lead->assertOk();
    expect(collect($lead->json('data'))->pluck('key')->all())->toBe(['lama_usaha', 'status_bangunan'])
        ->and($lead->json('data.0.label'))->toBe('Lama Berdiri')
        ->and($lead->json('data.0.is_required'))->toBeFalse()
        ->and($lead->json('data.1.options'))->toBe(['Milik Pribadi', 'Sewa']);

    $noo = $this->actingAs($this->user, 'sanctum')->getJson("/api/register-attributes?{$query}&type=NOO");
    expect(collect($noo->json('data'))->pluck('key')->all())->toBe(['lama_usaha', 'status_bangunan', 'omzet'])
        ->and($noo->json('data.2.is_required'))->toBeTrue()
        ->and($noo->json('data.2.applies_to'))->toBe('NOO');

    // A scoped user cannot read another division's definitions.
    // (Created without events: an observer attaches new organizations to existing users.)
    $otherDivision = Division::withoutEvents(fn () => BadanUsaha::withoutEvents(fn () => Division::create([
        'name' => 'DIV-other-'.uniqid(),
        'badanusaha_id' => BadanUsaha::create(['name' => 'BU-other-'.uniqid()])->id,
    ])));
    $this->user->forgetOrganizationalIdsCache();
    $this->actingAs($this->user, 'sanctum')
        ->getJson("/api/register-attributes?divisi_id={$otherDivision->id}")
        ->assertForbidden();

    // A full-access user can; another division only sees the global attributes.
    $admin = User::factory()->create(['role_id' => Role::create(['name' => 'ALL-'.uniqid(), 'can_access_web' => true, 'organizational_scope_level' => 'all'])->id]);
    $other = $this->actingAs($admin, 'sanctum')->getJson("/api/register-attributes?divisi_id={$otherDivision->id}");
    expect(collect($other->json('data'))->pluck('key')->all())->toBe(['lama_usaha', 'status_bangunan', 'foto_npwp']);
});

test('lead submission stores validated custom attributes including the optional image', function () {
    $payload = customAttributeRegisterPayload($this, [
        'lama_usaha' => '5',
        'status_bangunan' => 'Sewa',
        'foto_npwp' => UploadedFile::fake()->image('attr-foto_npwp.jpg'),
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json'])
        ->assertOk();

    $register = Register::where('nama_outlet', $payload['nama_outlet'])->firstOrFail();

    expect($register->custom_attributes['lama_usaha'])->toMatchArray(['label' => 'Lama Usaha', 'type' => 'number', 'value' => 5, 'suffix' => 'tahun'])
        ->and($register->custom_attributes['status_bangunan']['value'])->toBe('Sewa')
        ->and($register->custom_attributes['foto_npwp']['value'])->toBeString()->not->toBeEmpty();

    $detail = $this->actingAs($this->user, 'sanctum')->getJson("/api/registers/{$register->id}");
    $detail->assertOk();
    expect(collect($detail->json('data.custom_attributes'))->firstWhere('key', 'lama_usaha')['display_value'])->toBe('5 tahun');
});

test('optional image can be omitted', function () {
    $payload = customAttributeRegisterPayload($this, ['lama_usaha' => '0', 'status_bangunan' => 'Milik Pribadi']);

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json'])
        ->assertOk();

    $register = Register::where('nama_outlet', $payload['nama_outlet'])->firstOrFail();
    expect($register->custom_attributes)->not->toHaveKey('foto_npwp');
});

test('invalid or missing required attributes are rejected with field errors', function () {
    $payload = customAttributeRegisterPayload($this, ['lama_usaha' => '500', 'status_bangunan' => 'Kontrak']);

    $countBefore = Register::count();

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attributes.lama_usaha', 'attributes.status_bangunan']);

    // An app release that knows attributes but sends none: still required.
    unset($payload['attributes']);

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json', 'X-App-Version' => '2.7.0'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attributes.lama_usaha', 'attributes.status_bangunan']);

    expect(Register::count())->toBe($countBefore);
});

test('an app release without attribute support submits leads, noos and upgrades as before', function () {
    // The store release sends neither X-App-Version nor attributes[...]: it
    // cannot fill required attributes in, so they are not enforced for it.
    $lead = customAttributeRegisterPayload($this);
    unset($lead['attributes']);

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $lead, ['Accept' => 'application/json'])
        ->assertOk();
    $leadRegister = Register::where('nama_outlet', $lead['nama_outlet'])->firstOrFail();
    expect($leadRegister->custom_attributes)->toBeNull();

    $this->actingAs($this->user, 'sanctum')
        ->patch(
            "/api/registers/{$leadRegister->id}/upgrade",
            ['noktp' => '3201000000000001', 'photo' => UploadedFile::fake()->image('fotoktp.jpg')],
            ['Accept' => 'application/json'],
        )
        ->assertOk();
    expect($leadRegister->fresh()->type)->toBe('NOO');

    $noo = customAttributeRegisterPayload($this);
    unset($noo['attributes']);
    $noo['photo4'] = UploadedFile::fake()->image('fotoktp.jpg');
    $noo['ktpnpwp'] = '3201000000000002';

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/noos', $noo, ['Accept' => 'application/json'])
        ->assertOk();
    expect(Register::where('nama_outlet', $noo['nama_outlet'])->firstOrFail()->type)->toBe('NOO');

    // Sending any attribute value marks the request as attribute-aware, so
    // the other required attributes are enforced again.
    $partial = customAttributeRegisterPayload($this, ['lama_usaha' => '5']);
    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $partial, ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attributes.status_bangunan']);
});

test('registers without configured attributes keep working', function () {
    RegisterAttribute::query()->delete();

    $payload = customAttributeRegisterPayload($this);
    unset($payload['attributes']);

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json'])
        ->assertOk();

    expect(Register::where('nama_outlet', $payload['nama_outlet'])->firstOrFail()->custom_attributes)->toBeNull();
});

test('admins create register attributes inline with a system setting', function () {
    \Filament\Facades\Filament::setCurrentPanel('admin');

    $permissions = collect(['ViewAny:SystemSetting', 'Create:SystemSetting', 'Update:SystemSetting', 'View:SystemSetting'])
        ->map(fn (string $name) => \App\Models\Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    $adminRole = Role::factory()->create(['name' => 'SUPER ADMIN '.uniqid(), 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $adminRole->syncPermissions($permissions);
    $admin = User::factory()->create(['role_id' => $adminRole->id]);
    $admin->assignRole($adminRole);
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($admin);

    \Livewire\Livewire::test(\App\Filament\Resources\SystemSettings\Pages\ListSystemSettings::class)
        ->callAction('create', data: [
            'scope_level' => SystemSetting::SCOPE_DIVISION,
            'badanusaha_id' => $this->bu->id,
            'division_id' => $this->div->id,
            // Only attributes are added here: every rule follows the parent level.
            'allow_register_visit' => 'inherit',
            'plan_visit_min_days' => null,
            'default_register_radius' => null,
            'registerAttributes' => [
                ['label' => 'Status Bangunan', 'key' => 'status_bangunan', 'type' => 'select', 'lead_requirement' => 'optional', 'noo_requirement' => 'required', 'options' => ['Milik Pribadi', 'Sewa'], 'is_active' => true],
                ['label' => 'Foto NPWP', 'key' => 'foto_npwp', 'type' => 'image', 'lead_requirement' => 'hidden', 'noo_requirement' => 'optional', 'is_active' => true],
            ],
        ])
        ->assertHasNoFormErrors();

    $setting = SystemSetting::where('scope_level', SystemSetting::SCOPE_DIVISION)->where('division_id', $this->div->id)->firstOrFail();

    // Regression: a setting created only for attributes must not reset the rules it inherits.
    expect($setting->allow_register_visit)->toBeNull()
        ->and($setting->plan_visit_min_days)->toBeNull()
        ->and($setting->default_register_radius)->toBeNull();

    expect($setting->registerAttributes()->pluck('key')->all())->toBe(['status_bangunan', 'foto_npwp'])
        ->and($setting->registerAttributes()->first()->noo_requirement)->toBe('required')
        ->and($setting->registerAttributes()->first()->options)->toBe(['Milik Pribadi', 'Sewa']);
});

/**
 * LEAD is a prospect: NOO-only data is not asked. Upgrading to NOO asks for
 * what is still missing and keeps what was filled in as a LEAD.
 */
function useProspectVsCompleteAttributes(SystemSetting $global): void
{
    RegisterAttribute::query()->delete();
    $global->registerAttributes()->createMany([
        ['key' => 'brand', 'label' => 'Brand', 'type' => 'select', 'options' => ['ORAIMO', 'RAPA'], 'lead_requirement' => 'optional', 'noo_requirement' => 'required', 'sort_order' => 1],
        ['key' => 'jenis_harga', 'label' => 'Jenis Harga', 'type' => 'select', 'options' => ['DB', 'B1', 'DEALER'], 'lead_requirement' => 'hidden', 'noo_requirement' => 'required', 'sort_order' => 2],
    ]);
}

test('a lead only needs lead attributes while a noo needs the complete set', function () {
    useProspectVsCompleteAttributes($this->global);

    $lead = customAttributeRegisterPayload($this, ['jenis_harga' => 'DB']);
    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $lead, ['Accept' => 'application/json'])
        ->assertOk();
    // Hidden for LEAD: not stored even when sent.
    expect(Register::where('nama_outlet', $lead['nama_outlet'])->firstOrFail()->custom_attributes)->toBeNull();

    $noo = customAttributeRegisterPayload($this, ['brand' => 'ORAIMO']) + ['ktpnpwp' => '3201000000000001'];
    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/noos', $noo, ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attributes.jenis_harga'])
        ->assertJsonMissingValidationErrors(['attributes.brand']);
});

test('upgrading a lead asks for the missing noo attributes and keeps lead values', function () {
    useProspectVsCompleteAttributes($this->global);

    $payload = customAttributeRegisterPayload($this, ['brand' => 'RAPA']);
    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json'])
        ->assertOk();
    $lead = Register::where('nama_outlet', $payload['nama_outlet'])->firstOrFail();

    $definitions = $this->actingAs($this->user, 'sanctum')
        ->getJson("/api/register-attributes?register_id={$lead->id}&type=NOO");
    expect(collect($definitions->json('data'))->pluck('key')->all())->toBe(['brand', 'jenis_harga']);

    $upgrade = fn (array $attributes) => $this->actingAs($this->user, 'sanctum')->patch(
        "/api/registers/{$lead->id}/upgrade",
        ['noktp' => '3201000000000001', 'photo' => UploadedFile::fake()->image('fotoktp.jpg'), 'attributes' => $attributes],
        ['Accept' => 'application/json'],
    );

    $upgrade([])->assertStatus(422)
        ->assertJsonValidationErrors(['attributes.jenis_harga'])
        ->assertJsonMissingValidationErrors(['attributes.brand']);
    expect($lead->fresh()->type)->toBe('LEAD');

    $upgrade(['jenis_harga' => 'B1'])->assertOk();

    $lead->refresh();
    expect($lead->type)->toBe('NOO')
        ->and($lead->custom_attributes['brand']['value'])->toBe('RAPA')
        ->and($lead->custom_attributes['jenis_harga']['value'])->toBe('B1');
});

test('the seeder puts common attributes on global and brand and jenis harga on oraimo only', function () {
    RegisterAttribute::query()->delete();
    $oraimo = Division::create(['code' => 'ORAIMO', 'name' => 'ORAIMO', 'badanusaha_id' => $this->bu->id]);

    $this->seed(\Database\Seeders\RegisterAttributeExampleSeeder::class);

    $service = app(\App\Services\RegisterAttributeService::class);
    $otherNoo = $service->resolveForIds($this->bu->id, $this->div->id, $this->reg->id, $this->clus->id, 'NOO');
    $otherLead = $service->resolveForIds($this->bu->id, $this->div->id, $this->reg->id, $this->clus->id, 'LEAD');
    $oraimoNoo = $service->resolveForIds($this->bu->id, $oraimo->id, null, null, 'NOO');
    $oraimoLead = $service->resolveForIds($this->bu->id, $oraimo->id, null, null, 'LEAD');

    expect($otherNoo->pluck('key')->all())->toBe(['lama_usaha', 'status_kepemilikan', 'foto_npwp'])
        ->and($otherLead->pluck('key')->all())->toBe(['lama_usaha', 'status_kepemilikan'])
        ->and($otherLead->every(fn ($attribute) => ! $attribute->isRequiredFor('LEAD')))->toBeTrue()
        ->and($oraimoNoo->pluck('key')->all())->toBe(['lama_usaha', 'status_kepemilikan', 'foto_npwp', 'brand', 'jenis_harga'])
        ->and($oraimoLead->pluck('key')->all())->toBe(['lama_usaha', 'status_kepemilikan', 'brand']);

    // The ORAIMO rule only adds attributes: its rule values follow Global.
    $oraimoSetting = SystemSetting::where('division_id', $oraimo->id)->firstOrFail();
    expect($oraimoSetting->allow_register_visit)->toBeNull()
        ->and($oraimoSetting->plan_visit_min_days)->toBeNull();
});

test('number attributes accept leading zeros like the app does', function () {
    $payload = customAttributeRegisterPayload($this, ['lama_usaha' => '03', 'status_bangunan' => 'Sewa']);

    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json'])
        ->assertOk();

    expect(Register::where('nama_outlet', $payload['nama_outlet'])->firstOrFail()->custom_attributes['lama_usaha']['value'])->toBe(3);
});

test('upgrade clears a lead value sent empty and removes a replaced image', function () {
    RegisterAttribute::query()->delete();
    $this->global->registerAttributes()->createMany([
        ['key' => 'catatan', 'label' => 'Catatan', 'type' => 'text', 'lead_requirement' => 'optional', 'noo_requirement' => 'optional', 'sort_order' => 1],
        ['key' => 'foto_npwp', 'label' => 'Foto NPWP', 'type' => 'image', 'lead_requirement' => 'optional', 'noo_requirement' => 'optional', 'sort_order' => 2],
    ]);

    $payload = customAttributeRegisterPayload($this, ['catatan' => 'lama', 'foto_npwp' => UploadedFile::fake()->image('attr-foto_npwp.jpg')]);
    $this->actingAs($this->user, 'sanctum')
        ->post('/api/registers/leads', $payload, ['Accept' => 'application/json'])
        ->assertOk();
    $lead = Register::where('nama_outlet', $payload['nama_outlet'])->firstOrFail();
    $oldImage = $lead->custom_attributes['foto_npwp']['value'];
    $disk = app(\App\Services\FileUploadService::class)->disk();
    Storage::disk($disk)->assertExists($oldImage);

    $this->actingAs($this->user, 'sanctum')->patch(
        "/api/registers/{$lead->id}/upgrade",
        [
            'noktp' => '3201000000000001',
            'photo' => UploadedFile::fake()->image('fotoktp.jpg'),
            'attributes' => ['catatan' => '', 'foto_npwp' => UploadedFile::fake()->image('attr-foto_npwp.jpg')],
        ],
        ['Accept' => 'application/json'],
    )->assertOk();

    $lead->refresh();
    expect($lead->custom_attributes)->not->toHaveKey('catatan')
        ->and($lead->custom_attributes['foto_npwp']['value'])->not->toBe($oldImage);
    Storage::disk($disk)->assertMissing($oldImage);
    Storage::disk($disk)->assertExists($lead->custom_attributes['foto_npwp']['value']);
});

test('a maximum without a minimum can be saved in system settings', function () {
    \Filament\Facades\Filament::setCurrentPanel('admin');
    $permissions = collect(['ViewAny:SystemSetting', 'Create:SystemSetting'])
        ->map(fn (string $name) => \App\Models\Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    $role = Role::factory()->create(['name' => 'SA '.uniqid(), 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);
    $admin = User::factory()->create(['role_id' => $role->id]);
    $admin->assignRole($role);
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($admin);

    $create = fn (array $attribute) => \Livewire\Livewire::test(\App\Filament\Resources\SystemSettings\Pages\ListSystemSettings::class)
        ->callAction('create', data: [
            'scope_level' => SystemSetting::SCOPE_REGION,
            'badanusaha_id' => $this->bu->id,
            'division_id' => $this->div->id,
            'region_id' => $this->reg->id,
            'plan_visit_min_days' => 3,
            'default_register_radius' => 100,
            'registerAttributes' => [$attribute + ['label' => 'NPWP', 'key' => 'npwp', 'type' => 'text', 'lead_requirement' => 'hidden', 'noo_requirement' => 'optional', 'is_active' => true]],
        ]);

    $create(['max_value' => 20])->assertHasNoFormErrors();
    expect(RegisterAttribute::where('key', 'npwp')->firstOrFail()->max_value)->toBe(20);

    $create(['min_value' => 30, 'max_value' => 20])->assertHasFormErrors();
});

test('upgrade keeps stored values that no longer fit their definition and their images', function () {
    RegisterAttribute::query()->delete();
    $this->global->registerAttributes()->createMany([
        ['key' => 'status_bangunan', 'label' => 'Status Bangunan', 'type' => 'select', 'options' => ['Milik Pribadi', 'Sewa'], 'lead_requirement' => 'optional', 'noo_requirement' => 'optional', 'sort_order' => 1],
        ['key' => 'foto_toko', 'label' => 'Foto Toko', 'type' => 'text', 'lead_requirement' => 'optional', 'noo_requirement' => 'optional', 'sort_order' => 2],
    ]);

    $disk = app(\App\Services\FileUploadService::class)->disk();
    Storage::disk($disk)->put('old-foto.jpg', 'image');
    $stored = [
        'status_bangunan' => ['label' => 'Status Bangunan', 'type' => 'text', 'value' => 'Kontrak'],
        'foto_toko' => ['label' => 'Foto Toko', 'type' => 'image', 'value' => 'old-foto.jpg'],
    ];
    $lead = Register::factory()->create([
        'type' => 'LEAD',
        'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id, 'cluster_id' => $this->clus->id,
        'created_by_id' => $this->user->id, 'tm_id' => $this->user->id,
        'custom_attributes' => $stored,
    ]);

    $this->actingAs($this->user, 'sanctum')->patch(
        "/api/registers/{$lead->id}/upgrade",
        ['noktp' => '3201000000000001', 'photo' => UploadedFile::fake()->image('fotoktp.jpg')],
        ['Accept' => 'application/json', 'X-App-Version' => '2.0.0'],
    )->assertOk();

    expect($lead->refresh()->type)->toBe('NOO')
        ->and($lead->custom_attributes)->toBe($stored);
    Storage::disk($disk)->assertExists('old-foto.jpg');
});

test('upgrade requires a required attribute whose stored value no longer fits, then replaces it', function () {
    RegisterAttribute::query()->delete();
    $this->global->registerAttributes()->create(['key' => 'status_bangunan', 'label' => 'Status Bangunan', 'type' => 'select', 'options' => ['Milik Pribadi', 'Sewa'], 'lead_requirement' => 'optional', 'noo_requirement' => 'required', 'sort_order' => 1]);
    $lead = Register::factory()->create([
        'type' => 'LEAD',
        'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id, 'cluster_id' => $this->clus->id,
        'created_by_id' => $this->user->id, 'tm_id' => $this->user->id,
        'custom_attributes' => ['status_bangunan' => ['label' => 'Status Bangunan', 'type' => 'select', 'value' => 'Kontrak']],
    ]);

    $upgrade = fn (array $attributes) => $this->actingAs($this->user, 'sanctum')->patch(
        "/api/registers/{$lead->id}/upgrade",
        ['noktp' => '3201000000000001', 'photo' => UploadedFile::fake()->image('fotoktp.jpg'), 'attributes' => $attributes],
        ['Accept' => 'application/json', 'X-App-Version' => '2.0.0'],
    );

    $upgrade([])->assertStatus(422)->assertJsonValidationErrors(['attributes.status_bangunan']);
    $upgrade(['status_bangunan' => 'Sewa'])->assertOk();

    expect($lead->refresh()->custom_attributes['status_bangunan']['value'])->toBe('Sewa');
});
