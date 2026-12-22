<?php

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestStatus;
use App\Http\Middleware\RateLimitUploads;
use App\Models\ApprovalWorkflow;
use App\Models\Cluster;
use App\Models\OutletChangeArchive;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\Role;
use App\Services\OutletRequests\OutletRequestAuthority;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);

    $this->jakarta = $this->orgUnit('JKT');
    $this->bandung = $this->orgUnit('BDG', $this->jakarta['bu'], $this->jakarta['div']);
    $this->outlet = $this->customer($this->jakarta, [
        'kode_outlet' => 'SJ001', 'nama_outlet' => 'Toko Sejahtera', 'nama_pemilik_outlet' => 'PEMILIK', 'nomer_tlp_outlet' => '0800',
    ]);
    $this->sales = $this->requester([$this->jakarta]);
    $this->ar = $this->approver([$this->jakarta, $this->bandung]);
});

function submitRequest($test, $user, array $body)
{
    return $test->actingAs($user, 'sanctum')->post('/api/outlet-requests', [
        'client_request_id' => (string) Str::uuid(),
        ...$body,
    ], ['Accept' => 'application/json']);
}

test('ADD_DETAIL goes from submission to an official point, with files, history and archive', function () {
    $response = submitRequest($this, $this->sales, [
        'type' => 'ADD_DETAIL',
        'outlet_id' => $this->outlet->id,
        'reason' => 'Cabang baru',
        'payload' => json_encode([
            'name' => 'Sejahtera Solo',
            'alamat_outlet' => 'Jl. Slamet Riyadi 1',
            'distric' => 'SOLO',
            'latlong' => '-7.566,110.816',
            'region_id' => $this->jakarta['reg']->id,
            'cluster_id' => $this->jakarta['clus']->id,
        ]),
        ...$this->pointMedia(),
        'evidence' => [UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf')],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.current_role', 'AR')
        ->assertJsonPath('data.actions.can_approve', false)
        ->assertJsonPath('data.actions.can_cancel', true);

    $id = $response->json('data.id');
    expect($response->json('data.payload.poto_depan'))->toStartWith('outlet-requests/')
        ->and($response->json('data.evidence'))->toHaveCount(1)
        ->and(OutletDetail::query()->where('source_request_id', $id)->sole()->approvalStatus())->toBe(OutletRequestStatus::Pending);

    $this->actingAs($this->ar, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')
        ->assertOk()
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.actions.can_approve', true);

    $step = OutletRequest::find($id)->activeStep();
    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE', 'step_id' => $step->id])
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.result.new_customer', false);

    $point = OutletDetail::query()->where('outlet_id', $this->outlet->id)->where('name', 'Sejahtera Solo')->sole();
    expect($point->operational_status)->toBe(OperationalStatus::Active)
        ->and($point->source_request_id)->toBe($id)
        ->and($point->approvalStatus())->toBeNull()
        ->and($point->poto_depan)->toStartWith('outlet-requests/')
        ->and($this->outlet->fresh()->kode_outlet)->toBe('SJ001')
        ->and(OutletChangeArchive::query()->where('outlet_request_id', $id)->where('outlet_detail_id', $point->id)->exists())->toBeTrue();

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$id}")
        ->assertOk()
        ->assertJsonPath('data.history.0.event', 'SUBMITTED')
        ->assertJsonPath('data.history.1.event', 'APPROVED');

    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE', 'step_id' => $step->id])
        ->assertOk()
        ->assertJsonPath('data.result.outlet_detail_id', $point->id);
    expect(OutletDetail::query()->where('outlet_id', $this->outlet->id)->count())->toBe(2);
});

test('a retried submission returns the request created first', function () {
    $body = [
        'type' => 'UPDATE_PROFILE',
        'outlet_id' => $this->outlet->id,
        'client_request_id' => (string) Str::uuid(),
        'payload' => ['nomer_tlp_outlet' => '0811111111'],
    ];

    $first = $this->actingAs($this->sales, 'sanctum')->postJson('/api/outlet-requests', $body)->assertCreated();
    $this->postJson('/api/outlet-requests', $body)->assertOk()->assertJsonPath('data.id', $first->json('data.id'));

    expect(OutletRequest::query()->count())->toBe(1);
});

test('the requester cannot decide the request, and an unrelated user cannot see it', function () {
    $selfApprover = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'Approve:OutletRequest']);
    $id = submitRequest($this, $selfApprover, [
        'type' => 'UPDATE_PROFILE',
        'outlet_id' => $this->outlet->id,
        'payload' => ['nama_pemilik_outlet' => 'Pemilik Baru'],
    ])->assertCreated()->json('data.id');

    $this->actingAs($selfApprover, 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])
        ->assertForbidden();

    $outsider = $this->approver([$this->orgUnit('MDN')]);
    $this->actingAs($outsider, 'sanctum')->getJson("/api/outlet-requests/{$id}")->assertNotFound();
    $this->actingAs($outsider, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertNotFound();

    expect($this->outlet->fresh()->nama_pemilik_outlet)->not->toBe('Pemilik Baru');
});

test('closing the last active point is refused and points to closing the whole outlet', function () {
    submitRequest($this, $this->sales, [
        'type' => 'CLOSE_DETAIL',
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $this->primaryPoint($this->outlet)->id,
        'reason' => 'Toko tutup',
        'payload' => ['closure_type' => 'PERMANENT'],
    ])->assertStatus(422)->assertJsonPath('data.reason', 'last_active_detail');
});

test('a whole-outlet action needs every point in scope, for requester and approver', function () {
    $this->point($this->outlet, $this->bandung);

    submitRequest($this, $this->sales, [
        'type' => 'CLOSE_OUTLET',
        'outlet_id' => $this->outlet->id,
        'reason' => 'Usaha berhenti',
        'payload' => ['closure_type' => 'PERMANENT'],
    ])->assertForbidden();

    $both = $this->requester([$this->jakarta, $this->bandung]);
    $id = submitRequest($this, $both, [
        'type' => 'CLOSE_OUTLET',
        'outlet_id' => $this->outlet->id,
        'reason' => 'Usaha berhenti',
        'payload' => ['closure_type' => 'PERMANENT'],
    ])->assertCreated()->json('data.id');

    $jakartaOnly = $this->approver([$this->jakarta]);
    $this->actingAs($jakartaOnly, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($jakartaOnly, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertNotFound();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();

    expect($this->outlet->fresh()->operational_status)->toBe(OperationalStatus::Closed)
        ->and(OutletDetail::query()->where('outlet_id', $this->outlet->id)->pluck('operational_status')->unique()->all())->toEqual([OperationalStatus::Closed])
        ->and($this->outlet->fresh()->kode_outlet)->toBe('SJ001');
});

test('moving a point checks both the current and the proposed region', function () {
    $point = $this->primaryPoint($this->outlet);
    $move = [
        'type' => 'MOVE_DETAIL',
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $point->id,
        'reason' => 'Pindah',
        'payload' => [
            'alamat_outlet' => 'Jl. Braga 1',
            'distric' => 'BANDUNG',
            'latlong' => '-6.917,107.609',
            'region_id' => $this->bandung['reg']->id,
            'cluster_id' => $this->bandung['clus']->id,
        ],
        ...$this->pointMedia(),
    ];

    submitRequest($this, $this->sales, $move)->assertForbidden();

    $both = $this->requester([$this->jakarta, $this->bandung]);
    $id = submitRequest($this, $both, $move)->assertCreated()->json('data.id');

    $this->actingAs($this->approver([$this->jakarta]), 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])
        ->assertNotFound();
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();

    $point->refresh();
    expect($point->region_id)->toBe($this->bandung['reg']->id)
        ->and($point->alamat_outlet)->toBe('Jl. Braga 1')
        ->and($point->id)->toBe($this->primaryPoint($this->outlet)->id)
        ->and(OutletChangeArchive::query()->where('outlet_request_id', $id)->value('old_values'))->not->toBeNull();
});

test('a final approval on changed data refreshes the request and asks to decide again', function () {
    $second = $this->point($this->outlet, $this->jakarta);
    $requester = $this->requester([$this->jakarta]);

    $move = submitRequest($this, $requester, [
        'type' => 'MOVE_DETAIL',
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $second->id,
        'reason' => 'Pindah',
        'payload' => ['alamat_outlet' => 'Alamat Baru', 'distric' => 'D09', 'latlong' => '-6.21,106.81'],
        ...$this->pointMedia(),
    ])->assertCreated()->json('data.id');
    $close = submitRequest($this, $requester, [
        'type' => 'CLOSE_DETAIL',
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $second->id,
        'reason' => 'Tutup',
        'payload' => ['closure_type' => 'TEMPORARY', 'reopen_on' => now()->addMonth()->toDateString()],
    ])->assertCreated()->json('data.id');

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$move}/decision", ['action' => 'APPROVE'])->assertOk();

    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$close}/decision", ['action' => 'APPROVE'])
        ->assertStatus(409)
        ->assertJsonPath('data.reason', 'stale_target');

    $refreshed = OutletRequest::find($close);
    expect($refreshed->status->value)->toBe('PENDING')
        ->and($refreshed->before['detail']['alamat_outlet'])->toBe('Alamat Baru')
        ->and($second->fresh()->operational_status)->toBe(OperationalStatus::Active);

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$close}/decision", ['action' => 'APPROVE'])->assertOk();
    expect($second->fresh()->operational_status)->toBe(OperationalStatus::TemporarilyClosed);
});

test('two closures of different points cannot together close the last active point', function () {
    $second = $this->point($this->outlet, $this->jakarta);
    $closeFirst = submitRequest($this, $this->sales, [
        'type' => 'CLOSE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->primaryPoint($this->outlet)->id,
        'reason' => 'Tutup', 'payload' => ['closure_type' => 'PERMANENT'],
    ])->assertCreated()->json('data.id');
    $closeSecond = submitRequest($this, $this->sales, [
        'type' => 'CLOSE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $second->id,
        'reason' => 'Tutup', 'payload' => ['closure_type' => 'PERMANENT'],
    ])->assertCreated()->json('data.id');

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$closeFirst}/decision", ['action' => 'APPROVE'])->assertOk();
    $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$closeSecond}/decision", ['action' => 'APPROVE'])
        ->assertStatus(422)
        ->assertJsonPath('data.reason', 'last_active_detail');

    expect($second->fresh()->operational_status)->toBe(OperationalStatus::Active);
});

test('a configured route runs its steps in order; revision without change keeps earlier approvals', function () {
    $asmRole = Role::create(['name' => 'ASM_'.uniqid(), 'guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'cluster']);
    $arRole = Role::create(['name' => 'AR_'.uniqid(), 'guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'cluster']);
    $workflow = ApprovalWorkflow::query()->create([
        'badanusaha_id' => $this->jakarta['bu']->id,
        'divisi_id' => $this->jakarta['div']->id,
        'request_type' => 'UPDATE_PROFILE',
        'is_active' => true,
    ]);
    $workflow->steps()->create(['position' => 1, 'role_id' => $asmRole->id]);
    $workflow->steps()->create(['position' => 2, 'role_id' => $arRole->id]);
    $asm = $this->approver([$this->jakarta], $asmRole);
    $ar = $this->approver([$this->jakarta], $arRole);

    $id = submitRequest($this, $this->sales, [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'payload' => ['nama_pemilik_outlet' => 'Budi'],
    ])->assertCreated()->assertJsonPath('data.current_role', $asmRole->name)->json('data.id');

    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertForbidden();
    $this->actingAs($asm, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])
        ->assertOk()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.current_role', $arRole->name);
    expect($this->outlet->fresh()->nama_pemilik_outlet)->not->toBe('Budi');

    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'REVISE'])->assertStatus(422);
    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'REVISE', 'reason' => 'Lampirkan KTP'])
        ->assertOk()->assertJsonPath('data.status', 'REVISION');

    $this->actingAs($this->sales, 'sanctum')->post("/api/outlet-requests/{$id}/resubmit", [
        'reason' => 'KTP dilampirkan',
        'evidence' => UploadedFile::fake()->image('ktp.jpg'),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.revision', 2)
        ->assertJsonPath('data.current_role', $arRole->name)
        ->assertJsonPath('data.steps.0.status', 'APPROVED');

    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'REVISE', 'reason' => 'Nama salah']);
    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$id}/resubmit", ['payload' => ['nama_pemilik_outlet' => 'Budi Santoso']])
        ->assertOk()
        ->assertJsonPath('data.revision', 3)
        ->assertJsonPath('data.current_role', $asmRole->name);

    $this->actingAs($asm, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();
    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
    expect($this->outlet->fresh()->nama_pemilik_outlet)->toBe('Budi Santoso');
});

test('rejection and cancellation close a request without touching the outlet', function () {
    $reject = submitRequest($this, $this->sales, [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'payload' => ['nama_outlet' => 'Nama Lain'],
    ])->json('data.id');
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$reject}/decision", ['action' => 'REJECT'])->assertStatus(422);
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$reject}/decision", ['action' => 'REJECT', 'reason' => 'Tidak sesuai'])
        ->assertOk()->assertJsonPath('data.status', 'REJECTED');
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$reject}/decision", ['action' => 'APPROVE'])
        ->assertStatus(422)->assertJsonPath('data.reason', 'invalid_transition');

    $cancel = submitRequest($this, $this->sales, [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'payload' => ['nama_outlet' => 'Nama Lain'],
    ])->json('data.id');
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$cancel}/decision", ['action' => 'CANCEL'])->assertForbidden();
    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$cancel}/decision", ['action' => 'CANCEL'])
        ->assertOk()->assertJsonPath('data.status', 'CANCELLED');

    expect($this->outlet->fresh()->nama_outlet)->toBe('Toko Sejahtera');
});

test('a draft can be incomplete, is not in any inbox, and starts its route when sent', function () {
    $id = submitRequest($this, $this->sales, [
        'type' => 'ADD_DETAIL', 'outlet_id' => $this->outlet->id, 'draft' => 1, 'payload' => ['name' => 'Cabang'],
    ])->assertCreated()->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.steps', [])->json('data.id');

    $this->actingAs($this->ar, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')->assertJsonCount(0, 'data');

    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$id}/resubmit", ['payload' => ['alamat_outlet' => 'Jl. A']])
        ->assertStatus(422);
    expect($this->outlet->details()->count())->toBe(1);

    $this->actingAs($this->sales, 'sanctum')->post("/api/outlet-requests/{$id}/resubmit", ['payload' => [
        'alamat_outlet' => 'Jl. A', 'distric' => 'D1', 'latlong' => '-6.1,106.1',
        'region_id' => $this->jakarta['reg']->id, 'cluster_id' => $this->jakarta['clus']->id,
    ], ...$this->pointMedia()], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.payload.name', 'Cabang');

    $this->actingAs($this->sales, 'sanctum')->getJson('/api/outlet-requests?scope=mine&status=PENDING')
        ->assertOk()->assertJsonPath('meta.pagination.total', 1);
});

test('limits switch between one shared amount and amounts per point', function () {
    $second = $this->point($this->outlet, $this->jakarta);
    $first = $this->primaryPoint($this->outlet);

    $id = submitRequest($this, $this->sales, [
        'type' => 'UPDATE_LIMIT', 'outlet_id' => $this->outlet->id, 'reason' => 'Per titik',
        'payload' => ['limit_mode' => 'PER_DETAIL', 'detail_limits' => [$first->id => 5000000, $second->id => 2000000]],
    ])->assertCreated()->json('data.id');
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();

    expect($this->outlet->fresh()->limit_mode->value)->toBe('PER_DETAIL')
        ->and($this->outlet->fresh()->limit)->toBeNull()
        ->and($first->fresh()->limit)->toBe(5000000)
        ->and($second->fresh()->limit)->toBe(2000000);

    submitRequest($this, $this->sales, [
        'type' => 'UPDATE_LIMIT', 'outlet_id' => $this->outlet->id,
        'payload' => ['limit_mode' => 'PER_DETAIL', 'detail_limits' => [999999 => 1]],
    ])->assertStatus(422);
});

test('reopening an outlet activates only the chosen points', function () {
    $second = $this->point($this->outlet, $this->jakarta);
    $this->outlet->forceFill(['operational_status' => OperationalStatus::Closed])->saveQuietly();
    OutletDetail::query()->where('outlet_id', $this->outlet->id)->update(['operational_status' => 'CLOSED']);

    $id = submitRequest($this, $this->sales, [
        'type' => 'REOPEN_OUTLET', 'outlet_id' => $this->outlet->id, 'reason' => 'Buka lagi',
        'payload' => ['detail_ids' => [$second->id]],
    ])->assertCreated()->json('data.id');
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();

    expect($this->outlet->fresh()->operational_status)->toBe(OperationalStatus::Active)
        ->and($second->fresh()->operational_status)->toBe(OperationalStatus::Active)
        ->and($this->primaryPoint($this->outlet)->operational_status)->toBe(OperationalStatus::Closed);
});

test('NOO cannot be submitted directly and invalid input is refused', function () {
    submitRequest($this, $this->sales, ['type' => 'NOO', 'outlet_id' => $this->outlet->id])
        ->assertStatus(422)->assertJsonPath('data.reason', 'noo_from_register');
    submitRequest($this, $this->sales, ['type' => 'CHANGE_EVERYTHING', 'outlet_id' => $this->outlet->id])->assertStatus(422);
    $this->actingAs($this->sales, 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'client_request_id' => 'not-a-uuid',
    ])->assertStatus(422);
    submitRequest($this, $this->sales, [
        'type' => 'ADD_DETAIL', 'outlet_id' => $this->outlet->id,
        'payload' => ['name' => 'X', 'alamat_outlet' => 'Y', 'distric' => 'Z', 'latlong' => '-6.1,106.1',
            'region_id' => $this->jakarta['reg']->id, 'cluster_id' => $this->jakarta['clus']->id],
        'poto_depan' => UploadedFile::fake()->create('depan.pdf', 10, 'application/pdf'),
    ])->assertStatus(422);
    submitRequest($this, $this->sales, [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'payload' => ['nama_outlet' => 'Toko Sejahtera'],
    ])->assertStatus(422)->assertJsonPath('data.reason', 'no_change');

    expect(OutletRequest::query()->count())->toBe(0);
});

test('a requester without the capability, or outside the outlet, cannot submit', function () {
    $noCapability = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet']);
    submitRequest($this, $noCapability, [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'payload' => ['nama_outlet' => 'Baru'],
    ])->assertForbidden();

    submitRequest($this, $this->requester([$this->orgUnit('SBY')]), [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'payload' => ['nama_outlet' => 'Baru'],
    ])->assertNotFound();
});

test('a route whose role no longer exists stays stuck instead of skipping the step', function () {
    $role = Role::create(['name' => 'GONE_'.uniqid(), 'guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'cluster']);
    $workflow = ApprovalWorkflow::query()->create(['request_type' => 'UPDATE_PROFILE', 'is_active' => true]);
    $workflow->steps()->create(['position' => 1, 'role_id' => $role->id]);
    $role->delete();

    $id = submitRequest($this, $this->sales, [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'payload' => ['nama_outlet' => 'Baru'],
    ])->assertCreated()->json('data.id');

    $request = OutletRequest::find($id);
    expect($request->activeStep()->role_id)->toBeNull()
        ->and(app(OutletRequestAuthority::class)->hasEligibleDecider($request))->toBeFalse();
    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertForbidden();
});

test('a field observation is idempotent, changes nothing, and can lead to a closure request', function () {
    $point = $this->primaryPoint($this->outlet);
    $body = ['outlet_detail_id' => $point->id, 'reason' => 'Toko tutup saat dikunjungi', 'latlong' => '-6.2,106.8', 'client_request_id' => (string) Str::uuid()];

    $first = $this->actingAs($this->sales, 'sanctum')
        ->post("/api/outlet/{$this->outlet->id}/observations", [...$body, 'evidence' => UploadedFile::fake()->image('foto.jpg')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.follow_up_request', null);
    $this->postJson("/api/outlet/{$this->outlet->id}/observations", $body)->assertOk()->assertJsonPath('data.id', $first->json('data.id'));

    expect($point->fresh()->operational_status)->toBe(OperationalStatus::Active);

    $second = $this->point($this->outlet, $this->jakarta);
    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet/{$this->outlet->id}/observations", [...$body, 'outlet_detail_id' => $second->id, 'client_request_id' => (string) Str::uuid()])->assertCreated();
    $requestId = submitRequest($this, $this->sales, [
        'type' => 'CLOSE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $point->id,
        'reason' => 'Usaha berhenti', 'observation_id' => $first->json('data.id'), 'payload' => ['closure_type' => 'PERMANENT'],
    ])->assertCreated()->json('data.id');

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet/{$this->outlet->id}/observations")
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 2)
        ->assertJsonPath('data.1.follow_up_request.id', $requestId);

    $this->actingAs($this->requester([$this->orgUnit('SMG')]), 'sanctum')
        ->postJson("/api/outlet/{$this->outlet->id}/observations", [...$body, 'client_request_id' => (string) Str::uuid()])
        ->assertNotFound();
});

test('a point correction into another cluster needs that cluster: sales of one cluster are refused, a regional supervisor is not', function () {
    $clusterB = Cluster::create([
        'code' => 'CLUS_JKT_B', 'name' => 'CLUS JKT B',
        'badanusaha_id' => $this->jakarta['bu']->id, 'divisi_id' => $this->jakarta['div']->id, 'region_id' => $this->jakarta['reg']->id,
    ]);
    $point = $this->primaryPoint($this->outlet);
    $correction = fn (array $payload) => [
        'type' => 'UPDATE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $point->id,
        'reason' => 'Cluster salah', 'payload' => $payload,
    ];

    submitRequest($this, $this->sales, $correction(['region_id' => $this->jakarta['reg']->id, 'cluster_id' => $clusterB->id]))->assertForbidden();
    submitRequest($this, $this->sales, $correction(['cluster_id' => $clusterB->id]))->assertStatus(422);

    $supervisor = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest'], level: 'region');
    $id = submitRequest($this, $supervisor, $correction(['region_id' => $this->jakarta['reg']->id, 'cluster_id' => $clusterB->id]))
        ->assertCreated()
        ->assertJsonPath('data.payload.region_id', $this->jakarta['reg']->id)
        ->assertJsonPath('data.payload.cluster_id', $clusterB->id)
        ->json('data.id');

    $this->actingAs($this->approver([$this->jakarta]), 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])
        ->assertNotFound();
    $this->actingAs($this->scopedUser([$this->jakarta], ['Approve:OutletRequest', 'ViewAny:OutletRequest'], level: 'region'), 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])
        ->assertOk();
    expect($point->fresh()->cluster_id)->toBe($clusterB->id);
});
