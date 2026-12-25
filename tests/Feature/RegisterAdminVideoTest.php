<?php

use App\Filament\Resources\Registers\Pages\CreateRegister;
use App\Filament\Resources\Registers\Pages\EditRegister;
use App\Filament\Resources\Registers\Pages\ViewRegister;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use App\Support\StorageDisk;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    Storage::fake(StorageDisk::default());

    $permissions = collect(['ViewAny:Register', 'View:Register', 'Create:Register', 'Update:Register', 'Upgrade:Register'])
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
    $this->org = [
        'badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id, 'cluster_id' => $clus->id,
        'created_by_id' => $this->user->id, 'tm_id' => $this->user->id,
    ];
});

function adminVideo(int $megabytes = 30): UploadedFile
{
    return UploadedFile::fake()->create('toko.mp4', $megabytes * 1024, 'video/mp4');
}

/** @param  array<string, mixed>  $fields */
function createRegisterInAdmin(object $test, array $fields): Testable
{
    return Livewire::test(CreateRegister::class)
        ->fillForm([
            ...$test->org,
            'nama_outlet' => 'Toko Admin',
            'distric' => 'D01',
            'alamat_outlet' => 'Jalan Test',
            'nama_pemilik_outlet' => 'Pemilik',
            'nomer_tlp_outlet' => '08123',
            'latlong' => '0,0',
            'ktp_outlet' => '3201000000000001',
            'poto_shop_sign' => UploadedFile::fake()->image('sign.jpg'),
            'poto_depan' => UploadedFile::fake()->image('front.jpg'),
            'poto_kiri' => UploadedFile::fake()->image('left.jpg'),
            'poto_kanan' => UploadedFile::fake()->image('right.jpg'),
            'poto_ktp' => UploadedFile::fake()->image('ktp.jpg'),
            'oppo' => 0, 'vivo' => 0, 'realme' => 0, 'samsung' => 0, 'xiaomi' => 0, 'fl' => 0,
            'type' => 'NOO',
            ...$fields,
        ])
        ->call('create');
}

function adminRegister(object $test, string $type, string $video): Register
{
    return Register::factory()->create([...$test->org, 'type' => $type, 'video' => $video]);
}

it('does not create a register without a video', function (string $type): void {
    createRegisterInAdmin($this, ['type' => $type])->assertHasFormErrors(['video' => 'required']);

    expect(Register::count())->toBe(0);
})->with(['NOO', 'LEAD']);

it('does not create a register without the four store photos', function (string $type): void {
    $photos = ['poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan'];

    createRegisterInAdmin($this, ['type' => $type, 'video' => adminVideo(), ...array_fill_keys($photos, null)])
        ->assertHasFormErrors(array_fill_keys($photos, 'required'));

    expect(Register::count())->toBe(0);
})->with(['NOO', 'LEAD']);

it('stores a video as large as a phone records', function (string $type): void {
    createRegisterInAdmin($this, ['type' => $type, 'video' => adminVideo(45)])->assertHasNoFormErrors();

    $video = Register::sole()->video;
    expect($video)->toStartWith('rv');
    Storage::disk(StorageDisk::default())->assertExists($video);
})->with(['NOO', 'LEAD']);

it('refuses a file that is not a video, a video above 50 MB, and a photo above 12 MB', function (array $file, string $field): void {
    createRegisterInAdmin($this, ['video' => adminVideo(), ...$file])->assertHasFormErrors([$field]);

    expect(Register::count())->toBe(0);
})->with([
    'document' => fn (): array => [['video' => UploadedFile::fake()->create('toko.pdf', 100, 'application/pdf')], 'video'],
    'large video' => fn (): array => [['video' => adminVideo(51)], 'video'],
    'large photo' => fn (): array => [['poto_depan' => UploadedFile::fake()->create('depan.jpg', 13 * 1024, 'image/jpeg')], 'poto_depan'],
]);

it('still edits an old register that never had a video', function (string $type): void {
    $register = adminRegister($this, $type, '-');

    Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->fillForm(['nama_outlet' => 'Nama Baru'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($register->refresh())->nama_outlet->toBe('Nama Baru')->video->toBe('-');
})->with(['NOO', 'LEAD']);

it('keeps the stored video on an edit and does not let it be removed', function (): void {
    $register = adminRegister($this, 'NOO', 'rv-lama.mp4');
    $page = fn (): Testable => Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()]);

    $page()->fillForm(['nama_outlet' => 'Nama Baru'])->call('save')->assertHasNoFormErrors();
    $page()->set('data.video', [])->call('save')->assertHasFormErrors(['video' => 'required']);

    expect($register->refresh()->video)->toBe('rv-lama.mp4');
});

it('asks for the video when an edit turns a lead without one into a NOO', function (): void {
    $register = adminRegister($this, 'LEAD', '-');
    $page = fn (array $fields = []): Testable => Livewire::test(EditRegister::class, ['record' => $register->getRouteKey()])
        ->fillForm(['type' => 'NOO', 'ktp_outlet' => '3201000000000001', 'poto_ktp' => UploadedFile::fake()->image('ktp.jpg'), ...$fields])
        ->call('save');

    $page()->assertHasFormErrors(['video' => 'required']);
    expect($register->refresh()->type)->toBe('LEAD');

    $page(['video' => adminVideo()])->assertHasNoFormErrors();
    expect($register->refresh())->type->toBe('NOO')->video->toStartWith('rv');
});

it('asks for the video when the KTP action upgrades a lead without one', function (): void {
    $lead = adminRegister($this, 'LEAD', '-');
    $ktp = fn (): array => ['ktp_outlet' => '3201000000000001', 'poto_ktp' => UploadedFile::fake()->image('ktp.jpg')];

    Livewire::test(ViewRegister::class, ['record' => $lead->getRouteKey()])
        ->callAction('update_ktp', $ktp())
        ->assertHasActionErrors(['video' => 'required']);
    expect($lead->refresh()->type)->toBe('LEAD');

    Livewire::test(ViewRegister::class, ['record' => $lead->getRouteKey()])
        ->callAction('update_ktp', [...$ktp(), 'video' => adminVideo()])
        ->assertHasNoActionErrors();
    expect($lead->refresh())->type->toBe('NOO')->video->toStartWith('rv');
});

it('upgrades a lead that already has a video without asking again', function (): void {
    $lead = adminRegister($this, 'LEAD', 'rv-lama.mp4');

    Livewire::test(ViewRegister::class, ['record' => $lead->getRouteKey()])
        ->callAction('update_ktp', ['ktp_outlet' => '3201000000000001', 'poto_ktp' => UploadedFile::fake()->image('ktp.jpg')])
        ->assertHasNoActionErrors();

    expect($lead->refresh())->type->toBe('NOO')->video->toBe('rv-lama.mp4');
});
