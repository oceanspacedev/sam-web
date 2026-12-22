<?php

use App\Http\Middleware\RateLimitUploads;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * App releases up to 2.8.2 cannot record the store video and send "-"; every later release must
 * send the file with a LEAD, a NOO, and a LEAD upgraded to NOO that has no video yet.
 */
const APP_WITHOUT_RECORDER = '2.8.2';
const APP_WITH_RECORDER = '2.8.3';

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);

    $this->bu = BadanUsaha::create(['name' => 'BU VIDEO']);
    $this->div = Division::create(['name' => 'DIV VIDEO', 'badanusaha_id' => $this->bu->id]);
    $this->reg = Region::create(['name' => 'REG VIDEO', 'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id]);
    $this->clus = Cluster::create(['name' => 'CLUS VIDEO', 'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id]);

    $role = Role::create(['name' => 'DM VIDEO', 'can_access_web' => true, 'organizational_scope_level' => 'cluster']);
    $this->user = User::factory()->create(['role_id' => $role->id]);
    $this->user->badanUsahas()->attach($this->bu->id);
    $this->user->divisis()->attach($this->div->id);
    $this->user->regions()->attach($this->reg->id);
    $this->user->clusters()->attach($this->clus->id);
});

function storeVideo(): UploadedFile
{
    return UploadedFile::fake()->create('video.mp4', 1024, 'video/mp4');
}

/** @param  array<string, mixed>  $video */
function registerStore(object $test, string $endpoint, ?string $version, array $video): TestResponse
{
    return $test->actingAs($test->user, 'sanctum')->post("/api/registers/{$endpoint}", [
        'nama_outlet' => 'Toko Video',
        'alamat_outlet' => 'Jl. Video 1',
        'nama_pemilik' => 'Pemilik',
        'nomer_pemilik' => '081234567890',
        'nomer_perwakilan' => '081234567891',
        'ktpnpwp' => '3201000000000001',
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
        'photo4' => UploadedFile::fake()->image('fotoktp.jpg'),
        ...$video,
    ], array_filter(['Accept' => 'application/json', 'X-App-Version' => $version]));
}

function storeLead(object $test, string $video): Register
{
    registerStore($test, 'leads', APP_WITHOUT_RECORDER, ['video' => '-'])->assertOk();
    $lead = Register::sole();
    $lead->update(['video' => $video]);

    return $lead;
}

/** @param  array<string, mixed>  $video */
function upgradeStoreLead(object $test, Register $lead, ?string $version, array $video = []): TestResponse
{
    return $test->actingAs($test->user, 'sanctum')->patch(
        "/api/registers/{$lead->id}/upgrade",
        ['noktp' => '3201000000000001', 'photo' => UploadedFile::fake()->image('fotoktp.jpg'), ...$video],
        array_filter(['Accept' => 'application/json', 'X-App-Version' => $version]),
    );
}

test('an app that can record video cannot register a store without one', function (string $endpoint, array $video): void {
    registerStore($this, $endpoint, APP_WITH_RECORDER, $video)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['video' => 'Video toko wajib direkam']);

    expect(Register::count())->toBe(0);
})->with(['noos', 'leads'])->with([
    'no video field' => [[]],
    'the placeholder of older apps' => [['video' => '-']],
]);

test('the video sent with a registration is stored', function (string $endpoint): void {
    registerStore($this, $endpoint, APP_WITH_RECORDER, ['video' => storeVideo()])->assertOk();

    expect(Register::sole()->video)->toStartWith('rv');
})->with(['noos', 'leads']);

test('an app that cannot record video still registers stores', function (string $endpoint, ?string $version, array $video): void {
    registerStore($this, $endpoint, $version, $video)->assertOk();

    expect(Register::sole()->video)->toBe('-');
})->with(['noos', 'leads'])->with([
    'the current release' => [APP_WITHOUT_RECORDER, ['video' => '-']],
    'a release without the version header' => [null, []],
]);

test('a lead without a video needs one to become a NOO', function (): void {
    $lead = storeLead($this, '-');

    upgradeStoreLead($this, $lead, APP_WITH_RECORDER)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['video' => 'Video toko wajib direkam']);
    expect($lead->refresh()->type)->toBe('LEAD');

    upgradeStoreLead($this, $lead, APP_WITH_RECORDER, ['video' => storeVideo()])->assertOk();
    expect($lead->refresh())->type->toBe('NOO')->video->toStartWith('rv');
});

test('a lead keeps the video it already has when it becomes a NOO', function (): void {
    $lead = storeLead($this, 'rv-lama.mp4');

    upgradeStoreLead($this, $lead, APP_WITH_RECORDER)->assertOk();

    expect($lead->refresh())->type->toBe('NOO')->video->toBe('rv-lama.mp4');
});

test('an app that cannot record video still upgrades a lead', function (): void {
    $lead = storeLead($this, '-');

    upgradeStoreLead($this, $lead, APP_WITHOUT_RECORDER)->assertOk();

    expect($lead->refresh())->type->toBe('NOO')->video->toBe('-');
});
