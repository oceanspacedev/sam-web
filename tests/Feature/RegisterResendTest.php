<?php

use App\Enums\ApprovalStepStatus;
use App\Enums\OutletRequestStatus;
use App\Http\Middleware\RateLimitUploads;
use App\Jobs\SendRegisterCreatedNotificationJob;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * A salesperson who gets no answer sends the same registration again. The server may have stored
 * the first one, so the resend must be recognised instead of registering the store twice.
 */
const FIRST_SEND = 'c0ffee00-0000-4000-8000-000000000001';
const OTHER_SEND = 'c0ffee00-0000-4000-8000-000000000002';

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('s3');
    Queue::fake();
    $this->withoutMiddleware(RateLimitUploads::class);

    $this->bu = BadanUsaha::create(['name' => 'BU ULANG']);
    $this->div = Division::create(['name' => 'DIV ULANG', 'badanusaha_id' => $this->bu->id]);
    $this->reg = Region::create(['name' => 'REG ULANG', 'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id]);
    $this->clus = Cluster::create(['name' => 'CLUS ULANG', 'badanusaha_id' => $this->bu->id, 'divisi_id' => $this->div->id, 'region_id' => $this->reg->id]);
    $this->role = Role::create(['name' => 'DM ULANG', 'can_access_web' => true, 'organizational_scope_level' => 'cluster']);
    $this->user = salesOfCluster($this);
});

function salesOfCluster(object $test): User
{
    $user = User::factory()->create(['role_id' => $test->role->id]);
    $user->badanUsahas()->attach($test->bu->id);
    $user->divisis()->attach($test->div->id);
    $user->regions()->attach($test->reg->id);
    $user->clusters()->attach($test->clus->id);

    return $user;
}

/** @param  array<string, mixed>  $fields */
function sendRegistration(object $test, string $endpoint, array $fields = [], ?User $sender = null): TestResponse
{
    return $test->actingAs($sender ?? $test->user, 'sanctum')->post("/api/registers/{$endpoint}", [
        'nama_outlet' => 'Toko Ulang',
        'alamat_outlet' => 'Jl. Ulang 1',
        'nama_pemilik' => 'Pemilik',
        'nomer_pemilik' => '081234567890',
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
        'video' => UploadedFile::fake()->create('video.mp4', 1024, 'video/mp4'),
        ...$fields,
    ], ['Accept' => 'application/json', 'X-App-Version' => '2.9.0']);
}

test('sending the same registration again answers as the first time and stores it once', function (string $endpoint): void {
    $first = sendRegistration($this, $endpoint, ['client_request_id' => FIRST_SEND])->assertOk();
    $files = Storage::disk('public')->allFiles();

    $again = sendRegistration($this, $endpoint, ['client_request_id' => FIRST_SEND])->assertOk();

    expect($again->json())->toBe($first->json())
        ->and(Register::count())->toBe(1)
        ->and(Storage::disk('public')->allFiles())->toBe($files);
})->with(['noos', 'leads']);

test('a resend does not announce the store a second time', function (): void {
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND])->assertOk();
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND])->assertOk();

    Queue::assertPushed(SendRegisterCreatedNotificationJob::class, 1);
});

test('a resend that arrives while the first is still being stored does not register the store twice', function (string $endpoint): void {
    // The first request commits right after the resend has looked for it.
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'client_request_id') && Register::count() === 0) {
            Register::factory()->create(['created_by_id' => $this->user->id, 'client_request_id' => FIRST_SEND]);
        }
    });

    sendRegistration($this, $endpoint, ['client_request_id' => FIRST_SEND])->assertOk();

    expect(Register::count())->toBe(1)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with(['noos', 'leads']);

test('a registration deleted in the meantime is not registered again by a late resend', function (): void {
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND])->assertOk();
    Register::sole()->delete();

    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND])->assertOk();

    expect(Register::withTrashed()->count())->toBe(1);
});

test('different registrations are all stored', function (): void {
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND])->assertOk();
    sendRegistration($this, 'noos', ['client_request_id' => OTHER_SEND])->assertOk();
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND], salesOfCluster($this))->assertOk();

    expect(Register::count())->toBe(3);
});

test('app releases that send no request id keep registering stores', function (): void {
    sendRegistration($this, 'noos')->assertOk();
    sendRegistration($this, 'noos')->assertOk();

    expect(Register::count())->toBe(2);
});

test('a malformed request id is refused', function (string $endpoint): void {
    sendRegistration($this, $endpoint, ['client_request_id' => 'bukan-uuid'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('client_request_id');
})->with(['noos', 'leads']);

test('a registration changed after a lost answer takes the place of the first one', function (string $first, string $second): void {
    sendRegistration($this, $first, ['client_request_id' => FIRST_SEND, 'nama_outlet' => 'Toko Ulnag'])->assertOk();
    $replaced = Register::sole();

    $changed = ['client_request_id' => OTHER_SEND, 'replaces_request_ids' => [FIRST_SEND], 'nama_outlet' => 'Toko Ulang', 'nomer_pemilik' => '0899'];
    sendRegistration($this, $second, $changed)->assertOk();
    sendRegistration($this, $second, $changed)->assertOk();

    $kept = Register::sole();
    expect([$kept->nama_outlet, $kept->nomer_tlp_outlet, $kept->type])->toBe(['Toko Ulang', '0899', $second === 'noos' ? 'NOO' : 'LEAD'])
        ->and($replaced->fresh()->trashed())->toBeTrue()
        ->and($replaced->outletRequests()->pluck('status')->all())->toBe($first === 'noos' ? [OutletRequestStatus::Cancelled] : [])
        ->and($kept->outletRequests()->pluck('status')->all())->toBe($second === 'noos' ? [OutletRequestStatus::Pending] : []);
})->with([
    'NOO' => ['noos', 'noos'],
    'LEAD' => ['leads', 'leads'],
    'LEAD that should be a NOO' => ['leads', 'noos'],
    'NOO that should be a LEAD' => ['noos', 'leads'],
]);

test('every earlier send is replaced, also when some never arrived', function (): void {
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND])->assertOk();
    sendRegistration($this, 'noos', ['client_request_id' => OTHER_SEND, 'replaces_request_ids' => ['c0ffee00-0000-4000-8000-000000000009', FIRST_SEND], 'nama_outlet' => 'Toko Baru'])->assertOk();

    expect(Register::sole()->nama_outlet)->toBe('Toko Baru');
});

test('a changed resend is refused once the first registration was worked with', function (Closure $handle): void {
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND])->assertOk();
    $register = Register::sole();
    $handle->call($this, $register);
    $before = $register->fresh()->getAttributes();
    $files = Storage::disk('public')->allFiles();

    sendRegistration($this, 'noos', ['client_request_id' => OTHER_SEND, 'replaces_request_ids' => [FIRST_SEND], 'nama_outlet' => 'Toko Baru'])
        ->assertStatus(409)
        ->assertJsonPath('data.reason', 'registration_handled')
        ->assertJsonPath('meta.message', 'Registrasi Toko Ulang sudah diterima dan sudah diproses, jadi perubahan terakhir tidak tersimpan. Cek di menu Register, lalu hapus draft ini.');

    expect(Register::withTrashed()->sole()->getAttributes())->toBe($before)
        ->and(Storage::disk('public')->allFiles())->toBe($files);
})->with([
    'AR filled in the code and limit' => function (Register $register): void {
        Register::withoutEvents(fn () => $register->update(['status' => 'CONFIRMED']));
    },
    'it was sent back for correction' => function (Register $register): void {
        $register->outletRequests()->sole()->forceFill(['status' => OutletRequestStatus::Revision])->save();
    },
    'a step was approved' => function (Register $register): void {
        $register->outletRequests()->sole()->allSteps()->create(['revision' => 1, 'position' => 9, 'role_name' => 'AR', 'status' => ApprovalStepStatus::Approved, 'decided_at' => now()]);
    },
    'the store was visited' => function (Register $register): void {
        Visit::factory()->create(['user_id' => $this->user->id, 'visitable_type' => Register::class, 'visitable_id' => $register->id]);
    },
]);

test('a changed resend cannot replace the registration of someone else', function (): void {
    sendRegistration($this, 'noos', ['client_request_id' => FIRST_SEND], salesOfCluster($this))->assertOk();
    sendRegistration($this, 'noos', ['client_request_id' => OTHER_SEND, 'replaces_request_ids' => [FIRST_SEND]])->assertOk();

    expect(Register::count())->toBe(2);
});

test('sending an upgrade again after the lead became a NOO succeeds without changing it', function (): void {
    sendRegistration($this, 'leads')->assertOk();
    $lead = Register::sole();
    $upgrade = fn (string $ktp): TestResponse => $this->actingAs($this->user, 'sanctum')->patch(
        "/api/registers/{$lead->id}/upgrade",
        ['noktp' => $ktp, 'photo' => UploadedFile::fake()->image('fotoktp.jpg')],
        ['Accept' => 'application/json', 'X-App-Version' => '2.9.0'],
    );

    $first = $upgrade('3201000000000009')->assertOk();
    $upgraded = $lead->refresh()->getAttributes();
    $files = Storage::disk('public')->allFiles();

    expect($upgrade('3201000000000009')->assertOk()->json())->toBe($first->json())
        ->and($lead->refresh()->getAttributes())->toBe($upgraded)
        ->and(Storage::disk('public')->allFiles())->toBe($files);

    // Another KTP is not a resend: the store is a NOO already.
    $upgrade('3201000000000010')->assertStatus(400);
    expect($lead->refresh()->ktp_outlet)->toBe('3201000000000009');
});
