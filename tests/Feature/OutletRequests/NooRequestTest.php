<?php

use App\Exceptions\Api\OutletRequestRuleException;
use App\Http\Middleware\RateLimitUploads;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Services\OutletRequests\OutletRequestEngine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    $this->withoutMiddleware(RateLimitUploads::class);

    $this->unit = $this->orgUnit('NOO');
    $this->sales = $this->scopedUser([$this->unit], ['ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'ViewAny:Register', 'View:Register', 'Create:Register']);
    $this->ar = $this->scopedUser([$this->unit], [
        'ViewAny:Outlet', 'View:Outlet', 'ViewAny:Register', 'View:Register',
        'Confirm:Register', 'Approve:Register', 'Reject:Register',
        'Approve:OutletRequest', 'ViewAny:OutletRequest',
    ]);
});

function nooRegister($test, array $overrides = []): Register
{
    return Register::create([
        'nama_outlet' => 'Toko Solo',
        'alamat_outlet' => 'Jl. Solo 1',
        'nama_pemilik_outlet' => 'Pak Budi',
        'nomer_tlp_outlet' => '0812',
        'ktp_outlet' => '3201',
        'distric' => 'SOLO',
        'latlong' => '-7.56,110.81',
        'oppo' => 0, 'vivo' => 0, 'samsung' => 0, 'xiaomi' => 0, 'realme' => 0, 'fl' => 0,
        'poto_shop_sign' => 'register/sign.jpg',
        'poto_depan' => 'register/front.jpg',
        'poto_kiri' => 'register/left.jpg',
        'poto_kanan' => 'register/right.jpg',
        'poto_ktp' => 'register/ktp.jpg',
        'video' => 'register/video.mp4',
        'created_by_id' => $test->sales->id,
        'tm_id' => $test->sales->id,
        'type' => 'NOO',
        'status' => 'PENDING',
        'badanusaha_id' => $test->unit['bu']->id,
        'divisi_id' => $test->unit['div']->id,
        'region_id' => $test->unit['reg']->id,
        'cluster_id' => $test->unit['clus']->id,
        ...$overrides,
    ]);
}

test('submitting a NOO through the API opens its request, visible on the register', function () {
    $this->actingAs($this->sales, 'sanctum')->post('/api/registers/noos', [
        'nama_outlet' => 'Toko API', 'alamat_outlet' => 'Jl. API', 'nama_pemilik' => 'Budi', 'nomer_pemilik' => '0812',
        'ktpnpwp' => '3201', 'distric' => 'D1', 'latlong' => '-6.2,106.8',
        'oppo' => 0, 'vivo' => 0, 'samsung' => 0, 'xiaomi' => 0, 'realme' => 0, 'fl' => 0,
        'badanusaha_id' => $this->unit['bu']->id, 'divisi_id' => $this->unit['div']->id,
        'region_id' => $this->unit['reg']->id, 'cluster_id' => $this->unit['clus']->id,
        'photo0' => UploadedFile::fake()->image('shopsign.jpg'),
        'photo1' => UploadedFile::fake()->image('fotodepan.jpg'),
        'photo2' => UploadedFile::fake()->image('fotokiri.jpg'),
        'photo3' => UploadedFile::fake()->image('fotokanan.jpg'),
        'photo4' => UploadedFile::fake()->image('fotoktp.jpg'),
    ], ['Accept' => 'application/json'])->assertOk();

    $register = Register::query()->where('nama_outlet', 'Toko API')->sole();
    $request = OutletRequest::query()->where('register_id', $register->id)->sole();

    expect($request->type->value)->toBe('NOO')
        ->and($request->route)->toBe(OutletRequest::ROUTE_WORKFLOW)
        ->and($request->requested_by_id)->toBe($this->sales->id);

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/registers/{$register->id}")
        ->assertOk()
        ->assertJsonPath('data.outlet_request_id', $request->id)
        ->assertJsonPath('data.outlet_request_status', 'PENDING')
        ->assertJsonPath('data.outlet_request_step', 'AR (Konfirmasi kode outlet)');
});

test('AR sets code and limit in SAM Web, never through the app, then the final approval creates one master and its first point', function () {
    $register = nooRegister($this);
    $request = OutletRequest::query()->where('register_id', $register->id)->sole();

    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$request->id}/decision", ['action' => 'APPROVE', 'kode_outlet' => 'APP001', 'limit' => 7000000])
        ->assertStatus(422)->assertJsonPath('data.reason', 'code_required');
    expect($request->fresh()->payload['kode_outlet'] ?? null)->toBeNull();

    app(OutletRequestEngine::class)->setCommercialTerms($request, $this->ar, 'SL001', 1000000, approveIfNotFinal: true);
    expect($request->fresh()->status->value)->toBe('PENDING')
        ->and($request->fresh()->activeStep()->permission)->toBe('Approve:Register')
        ->and($register->fresh()->status)->toBe('CONFIRMED');

    $payload = $this->actingAs($this->ar, 'sanctum')->getJson("/api/outlet-requests/{$request->id}")->assertOk()->json('data.payload');
    expect($payload['kode_outlet'])->toBe('SL001')
        ->and($payload)->not->toHaveKey('limit');

    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$request->id}/decision", ['action' => 'APPROVE'])
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.result.new_customer', true);

    $outlet = Outlet::query()->where('register_id', $register->id)->sole();
    $point = OutletDetail::query()->where('outlet_id', $outlet->id)->sole();
    expect($outlet->kode_outlet)->toBe('SL001')
        ->and($outlet->limit)->toBe(1000000)
        ->and($point->source_register_id)->toBe($register->id)
        ->and($point->source_request_id)->toBe($request->id)
        ->and($point->latlong)->toBe('-7.56,110.81')
        ->and($register->fresh()->status)->toBe('APPROVED');
});

test('a NOO found to be an existing customer is redirected to Tambah Cabang; no new customer, the NOO links to the master', function () {
    $existing = $this->customer($this->unit, ['kode_outlet' => 'SJ001', 'nama_outlet' => 'Sejahtera Bekasi']);
    $register = nooRegister($this);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();

    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REDIRECT', 'outlet_id' => $existing->id, 'type' => 'ADD_DETAIL'])
        ->assertStatus(422);

    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REDIRECT', 'reason' => 'Pemilik sama', 'outlet_id' => $existing->id, 'type' => 'CLOSE_OUTLET'])
        ->assertStatus(422)->assertJsonPath('data.reason', 'invalid_redirect_type');

    $response = $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REDIRECT', 'reason' => 'Pemilik sama', 'outlet_id' => $existing->id, 'type' => 'ADD_DETAIL'])
        ->assertOk()
        ->assertJsonPath('data.status', 'REDIRECTED');

    $replacement = OutletRequest::query()->where('parent_request_id', $noo->id)->sole();
    expect($response->json('data.replacement_request_id'))->toBe($replacement->id)
        ->and($replacement->type->value)->toBe('ADD_DETAIL')
        ->and($replacement->register_id)->toBe($register->id)
        ->and($replacement->payload['name'])->toBe('Toko Solo')
        ->and($replacement->payload['poto_depan'])->toBe('register/front.jpg')
        ->and($register->fresh()->match_result)->toBe('REDIRECTED')
        ->and($register->fresh()->matched_outlet_id)->toBe($existing->id);

    $this->actingAs($this->sales, 'sanctum')->getJson('/api/registers/pending')->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$replacement->id}/decision", ['action' => 'APPROVE'])->assertOk();

    expect(Outlet::query()->count())->toBe(1)
        ->and(OutletDetail::query()->where('outlet_id', $existing->id)->where('source_register_id', $register->id)->exists())->toBeTrue()
        ->and($replacement->fresh()->result['new_customer'])->toBeFalse()
        ->and($existing->fresh()->kode_outlet)->toBe('SJ001');
});

test('a duplicate NOO links to the existing point and creates nothing', function () {
    $existing = $this->customer($this->unit, ['kode_outlet' => 'SJ002']);
    $register = nooRegister($this);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'DUPLICATE', 'reason' => 'Gerai sama', 'outlet_id' => $existing->id, 'outlet_detail_id' => $this->primaryPoint($existing)->id,
    ])->assertOk()->assertJsonPath('data.status', 'DUPLICATE');

    expect(Outlet::query()->count())->toBe(1)
        ->and(OutletDetail::query()->count())->toBe(1)
        ->and($register->fresh()->match_result)->toBe('DUPLICATE');
});

test('matching is limited to the same divisi and to masters the approver can see', function () {
    $otherDivision = $this->customer($this->orgUnit('OTH'), ['kode_outlet' => 'XX001']);
    $noo = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'x', 'outlet_id' => $otherDivision->id, 'type' => 'ADD_DETAIL',
    ])->assertNotFound();
});

test('a requester withdrawing a NOO turns the register back into a LEAD, and upgrading again opens a new request', function () {
    $register = nooRegister($this);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();

    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'CANCEL'])
        ->assertOk()->assertJsonPath('data.status', 'CANCELLED');
    expect($register->fresh()->type)->toBe('LEAD');

    $register->refresh()->update(['type' => 'NOO']);
    expect(OutletRequest::query()->where('register_id', $register->id)->open()->count())->toBe(1);
});

test('rejecting a NOO records the reason on the register', function () {
    $register = nooRegister($this);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REJECT', 'reason' => 'Data tidak lengkap'])->assertOk();

    expect($register->fresh()->status)->toBe('REJECTED')
        ->and($register->fresh()->keterangan)->toBe('Data tidak lengkap');
});

test('a register reviewer can reject a default NOO but cannot decide an outlet closure', function () {
    $reviewer = $this->scopedUser([$this->unit], ['Reject:Register', 'ViewAny:OutletRequest']);
    $register = nooRegister($this);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();
    $closure = app(OutletRequestEngine::class)->submit($this->sales, [
        'type' => 'CLOSE_OUTLET',
        'outlet_id' => $this->customer($this->unit)->id,
        'client_request_id' => (string) Str::uuid(),
        'reason' => 'Renovasi',
        'payload' => ['closure_type' => 'TEMPORARY'],
    ]);

    $this->actingAs($reviewer, 'sanctum')->getJson("/api/outlet-requests/{$closure->id}")
        ->assertOk()
        ->assertJsonPath('data.actions.can_approve', false)
        ->assertJsonPath('data.actions.can_reject', false);
    $this->postJson("/api/outlet-requests/{$closure->id}/decision", ['action' => 'REJECT', 'reason' => 'Perlu dokumen'])->assertForbidden();

    $rejectOnly = $this->scopedUser([$this->unit], ['Reject:Register']);
    $this->actingAs($rejectOnly, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $noo->id)
        ->assertJsonPath('data.0.actions.can_approve', false)
        ->assertJsonPath('data.0.actions.can_reject', true);

    $this->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REJECT', 'reason' => 'Perlu dokumen'])->assertOk();
    expect($register->fresh()->status)->toBe('REJECTED');
});

test('only final Register approvers inherit approval rights on outlet changes', function () {
    $migration = require database_path('migrations/2026_12_21_000100_add_outlet_request_permissions.php');
    $migration->down();
    $confirm = $this->scopedUser([$this->unit], ['Confirm:Register']);
    $reject = $this->scopedUser([$this->unit], ['Reject:Register']);
    $approve = $this->scopedUser([$this->unit], ['Approve:Register']);
    $migration->up();

    expect($approve->fresh()->can('Approve:OutletRequest'))->toBeTrue()
        ->and($confirm->fresh()->can('Approve:OutletRequest'))->toBeFalse()
        ->and($reject->fresh()->can('Approve:OutletRequest'))->toBeFalse();
});

test('a NOO confirmed before the queue existed keeps its path: the old confirmation counts and approval still checks the code', function () {
    $register = Register::withoutEvents(fn () => nooRegister($this, [
        'status' => 'CONFIRMED', 'kode_outlet' => 'OLD001', 'limit' => 500000,
        'confirmed_by_id' => $this->ar->id, 'confirmed_at' => now()->subDay(),
    ]));
    expect(OutletRequest::query()->count())->toBe(0);

    $request = app(OutletRequestEngine::class)->nooRequestFor($register);
    expect($request->route)->toBe(OutletRequest::ROUTE_LEGACY)
        ->and($request->currentSteps()->first()->status->value)->toBe('APPROVED')
        ->and($request->activeStep()->permission)->toBe('Approve:Register')
        ->and(app(OutletRequestEngine::class)->nooRequestFor($register)->id)->toBe($request->id);

    $this->customer($this->unit, ['kode_outlet' => 'old001']);
    $this->actingAs($this->ar, 'sanctum')
        ->patchJson("/api/registers/{$register->id}/approve", ['status' => 'APPROVED'])
        ->assertStatus(422)->assertJsonPath('data.reason', 'duplicate_code');
});

test('direct writes cannot approve a register or bypass the queue', function () {
    $register = nooRegister($this);

    expect(fn () => $register->update(['status' => 'APPROVED']))
        ->toThrow(OutletRequestRuleException::class);
    expect(Outlet::query()->count())->toBe(0);
});

test('a redirect takes AR adjustments on top of the register data, never file paths from the caller', function () {
    $existing = $this->customer($this->unit, ['kode_outlet' => 'PD001']);
    $noo = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'Cabang', 'outlet_id' => $existing->id, 'type' => 'ADD_DETAIL',
        'payload' => ['limit' => 750000, 'poto_depan' => 'evil/elsewhere.jpg', 'name' => 'Toko Solo Baru'],
    ])->assertOk()->assertJsonPath('data.status', 'REDIRECTED');

    $replacement = OutletRequest::query()->where('parent_request_id', $noo->id)->sole();
    expect($replacement->payload)->not->toHaveKey('limit')
        ->and($replacement->payload['name'])->toBe('Toko Solo Baru')
        ->and($replacement->payload['alamat_outlet'])->toBe('Jl. Solo 1')
        ->and($replacement->payload['latlong'])->toBe('-7.56,110.81')
        ->and($replacement->payload['region_id'])->toBe($this->unit['reg']->id)
        ->and($replacement->payload['poto_depan'])->toBe('register/front.jpg');
});

test('a redirect or duplicate cannot reach a point or destination outside the approver scope', function () {
    $far = $this->orgUnit('FAR', $this->unit['bu'], $this->unit['div']);
    $existing = $this->customer($this->unit, ['kode_outlet' => 'SC001']);
    $farPoint = $this->point($existing, $far);
    $noo = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'x', 'outlet_id' => $existing->id, 'type' => 'ADD_DETAIL',
        'payload' => ['region_id' => $far['reg']->id, 'cluster_id' => $far['clus']->id],
    ])->assertForbidden();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'DUPLICATE', 'reason' => 'x', 'outlet_id' => $existing->id, 'outlet_detail_id' => $farPoint->id,
    ])->assertForbidden();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'x', 'outlet_id' => $existing->id, 'type' => 'REOPEN_OUTLET', 'outlet_detail_id' => $farPoint->id,
    ])->assertForbidden();

    expect($noo->fresh()->status->value)->toBe('PENDING');
});

test('a NOO can be redirected to reopen a closed customer at the chosen point', function () {
    $existing = $this->customer($this->unit, ['kode_outlet' => 'RO001', 'operational_status' => 'CLOSED']);
    $point = $this->primaryPoint($existing);
    $point->update(['operational_status' => 'CLOSED']);
    $noo = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'Buka lagi', 'outlet_id' => $existing->id, 'type' => 'REOPEN_OUTLET', 'outlet_detail_id' => $point->id,
    ])->assertOk();

    $replacement = OutletRequest::query()->where('parent_request_id', $noo->id)->sole();
    $this->actingAs($this->ar, 'sanctum')->getJson("/api/outlet-requests/{$replacement->id}")
        ->assertOk()
        ->assertJsonPath('data.type', 'REOPEN_OUTLET')
        ->assertJsonPath('data.payload.detail_ids', [$point->id])
        ->assertJsonPath('data.before.detail.id', $point->id)
        ->assertJsonPath('data.history.0.event', 'SUBMITTED');
});

test('a corrected request sent again after a lost answer is recognised, and its extra photo is not kept', function () {
    $noo = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REVISE', 'reason' => 'Foto kurang jelas'])->assertOk();
    $send = fn (string $id) => $this->actingAs($this->sales, 'sanctum')->post("/api/outlet-requests/{$noo->id}/resubmit", [
        'client_request_id' => $id,
        'reason' => 'Foto diganti',
        'poto_depan' => UploadedFile::fake()->image('depan.jpg'),
    ], ['Accept' => 'application/json']);

    $first = $send('c0ffee00-0000-4000-8000-000000000001')->assertOk();
    $files = Storage::disk('public')->allFiles();
    $again = $send('c0ffee00-0000-4000-8000-000000000001')->assertOk();

    expect($again->json('meta.message'))->toBe($first->json('meta.message'))
        ->and($again->json('data.revision'))->toBe($first->json('data.revision'))
        ->and(Storage::disk('public')->allFiles())->toBe($files);

    $send('c0ffee00-0000-4000-8000-000000000002')->assertUnprocessable();
});

test('a correction that is refused is not taken for the one that was sent before the request came back', function () {
    $noo = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();
    $revise = fn () => $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REVISE', 'reason' => 'GPS salah'])->assertOk();
    $send = fn (string $latlong) => $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/resubmit", [
        'client_request_id' => 'c0ffee00-0000-4000-8000-000000000001', 'reason' => 'GPS diperbaiki', 'payload' => ['latlong' => $latlong],
    ]);

    $revise();
    $send('-7.57,110.82')->assertOk()->assertJsonPath('data.status', 'PENDING');
    $revise();

    $send('di sini')->assertUnprocessable()->assertJsonValidationErrors('latlong');
    $send('-7.58,110.83')->assertOk()->assertJsonPath('data.status', 'PENDING');
});

test('a NOO correction validates its fields on the server and ignores the rest', function () {
    $register = nooRegister($this);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REVISE', 'reason' => 'GPS salah'])->assertOk();

    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/resubmit", ['payload' => ['latlong' => 'di sini']])
        ->assertStatus(422);

    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/resubmit", [
        'payload' => ['latlong' => '-7.57,110.82', 'kode_outlet' => 'SELF001', 'limit' => 99999999],
    ])->assertOk()->assertJsonPath('data.status', 'PENDING');

    expect($register->fresh()->latlong)->toBe('-7.57,110.82')
        ->and($register->fresh()->kode_outlet)->toBeNull()
        ->and($noo->fresh()->payload['kode_outlet'] ?? null)->toBeNull();
});

test('a requester does not see the data of a customer in another region their NOO was matched to', function () {
    $other = $this->orgUnit('OTHR', $this->unit['bu'], $this->unit['div']);
    $ar = $this->scopedUser([$this->unit, $other], ['ViewAny:Outlet', 'View:Outlet', 'Approve:OutletRequest', 'ViewAny:OutletRequest', 'Confirm:Register', 'Approve:Register']);
    $existing = $this->customer($other, ['kode_outlet' => 'HID001', 'nama_outlet' => 'Rahasia']);
    $noo = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();

    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'Pelanggan sama', 'outlet_id' => $existing->id, 'type' => 'UPDATE_PROFILE',
    ])->assertOk();
    $replacement = OutletRequest::query()->where('parent_request_id', $noo->id)->sole();

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$noo->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'REDIRECTED')
        ->assertJsonPath('data.outlet_id', null)
        ->assertJsonPath('data.kode_outlet', null)
        ->assertJsonCount(2, 'data.result')
        ->assertJsonPath('data.result.replacement_request_id', $replacement->id)
        ->assertJsonPath('data.result.new_customer', false)
        ->assertJsonPath('data.replacement_request_id', $replacement->id);

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$replacement->id}")
        ->assertOk()
        ->assertJsonPath('data.before', null)
        ->assertJsonPath('data.kode_outlet', null)
        ->assertJsonPath('data.nama_outlet', 'Toko Solo')
        ->assertJsonMissing(['nama_outlet' => 'Rahasia']);

    $second = OutletRequest::query()->where('register_id', nooRegister($this)->id)->sole();
    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$second->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'Cabang di wilayah sales', 'outlet_id' => $existing->id, 'type' => 'ADD_DETAIL',
    ])->assertOk();
    $branch = OutletRequest::query()->where('parent_request_id', $second->id)->sole();
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$branch->id}")
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.kode_outlet', 'HID001');
});
