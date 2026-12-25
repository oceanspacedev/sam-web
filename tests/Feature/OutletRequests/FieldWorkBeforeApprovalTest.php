<?php

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestStatus;
use App\Filament\Resources\OutletRequests\Pages\ViewOutletRequest;
use App\Filament\Resources\Outlets\Pages\ViewOutlet;
use App\Filament\Resources\Outlets\RelationManagers\DetailsRelationManager;
use App\Filament\Resources\Visits\Pages\ListVisits;
use App\Http\Middleware\RateLimitUploads;
use App\Models\ApprovalRequestStep;
use App\Models\ApprovalWorkflow;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Visit;
use App\Services\OutletRequests\OutletWriter;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

const NEW_PLACE = '-6.250000,106.850000';

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);

    $this->jakarta = $this->orgUnit('JKT');
    $this->bandung = $this->orgUnit('BDG', $this->jakarta['bu'], $this->jakarta['div']);
    $this->outlet = $this->customer($this->jakarta, [
        'kode_outlet' => 'SJ001', 'nama_outlet' => 'Toko Sejahtera', 'nama_pemilik_outlet' => 'PEMILIK',
        'nomer_tlp_outlet' => '0800', 'poto_ktp' => 'outlets/ktp.jpg', 'poto_depan' => 'outlets/depan.jpg',
    ]);
    $this->primary = $this->primaryPoint($this->outlet);
    $this->sales = $this->requester([$this->jakarta]);
    $this->approver = $this->approver([$this->jakarta]);
});

function ask($test, array $body, $user = null): TestResponse
{
    return $test->actingAs($user ?? $test->sales, 'sanctum')->post('/api/outlet-requests', [
        'client_request_id' => (string) Str::uuid(),
        'outlet_id' => $test->outlet->id,
        ...$body,
    ], ['Accept' => 'application/json']);
}

function askNewPoint($test, array $payload = [], array $body = []): TestResponse
{
    return ask($test, [
        'type' => 'ADD_DETAIL',
        'payload' => [
            'name' => 'Sejahtera Dua', 'alamat_outlet' => 'Jl. Dua 2', 'distric' => 'D2', 'latlong' => NEW_PLACE,
            'region_id' => $test->jakarta['reg']->id, 'cluster_id' => $test->jakarta['clus']->id, ...$payload,
        ],
        ...$test->pointMedia(),
        ...$body,
    ]);
}

function decideAs($test, $user, int $id, string $action, ?string $reason = null): TestResponse
{
    return $test->actingAs($user, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => $action, 'reason' => $reason]);
}

function visitAt($test, OutletDetail $point, string $latlong): TestResponse
{
    return $test->actingAs($test->sales, 'sanctum')->post('/api/visit/checkin', [
        'outlet_id' => $point->outlet_id,
        'outlet_detail_id' => $point->id,
        'latlong_in' => $latlong,
        'tipe_visit' => 'EXTRACALL',
        'picture_visit' => UploadedFile::fake()->image('in.jpg'),
    ], ['Accept' => 'application/json']);
}

test('a new point can be visited as soon as it is submitted, and becomes official on approval', function () {
    $id = askNewPoint($this)->assertCreated()
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('meta.message', 'Gerai baru sudah bisa dikunjungi. Persetujuan menyusul.')
        ->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $id)->sole();

    $this->getJson("/api/outlet/{$this->outlet->id}")
        ->assertJsonPath('data.details.0.approval_status', null)
        ->assertJsonPath('data.details.1.approval_status', 'PENDING');
    $visitId = visitAt($this, $point, NEW_PLACE)->assertOk()
        ->assertJsonPath('data.outlet_detail_id', $point->id)
        ->assertJsonPath('data.approval_note', 'Gerai baru menunggu persetujuan')
        ->json('data.id');

    decideAs($this, $this->approver, $id, 'APPROVE')->assertOk()->assertJsonPath('data.outlet_detail_id', $point->id);

    expect(OutletDetail::query()->where('outlet_id', $this->outlet->id)->count())->toBe(2)
        ->and($point->fresh()->approvalStatus())->toBeNull();
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/visit/{$visitId}")
        ->assertOk()->assertJsonPath('data.approval_note', null);
});

test('the approver reads the area of a new point by name', function () {
    $id = askNewPoint($this)->assertCreated()->json('data.id');

    $this->actingAs($this->approver, 'sanctum')->getJson("/api/outlet-requests/{$id}")->assertOk()
        ->assertJsonPath('data.payload.region_id', $this->jakarta['reg']->id)
        ->assertJsonPath('data.payload.region.name', $this->jakarta['reg']->name)
        ->assertJsonPath('data.payload.cluster.name', $this->jakarta['clus']->name);
});

test('a new point needs its four store photos and a video', function () {
    ask($this, ['type' => 'ADD_DETAIL', 'payload' => [
        'name' => 'X', 'alamat_outlet' => 'Y', 'distric' => 'Z', 'latlong' => NEW_PLACE,
        'region_id' => $this->jakarta['reg']->id, 'cluster_id' => $this->jakarta['clus']->id,
    ], 'poto_depan' => UploadedFile::fake()->image('depan.jpg')])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['poto_shop_sign', 'poto_kiri', 'poto_kanan', 'video'])
        ->assertJsonMissingValidationErrors(['poto_depan']);

    expect(OutletRequest::query()->count())->toBe(0)
        ->and($this->outlet->details()->count())->toBe(1);

    $id = askNewPoint($this)->assertCreated()->json('data.id');
    expect(OutletDetail::query()->where('source_request_id', $id)->sole()->video)->toStartWith('outlet-requests/')->toEndWith('.mp4');
});

test('a new point starts with the default radius, and the radius an admin sets for it lasts', function () {
    $id = askNewPoint($this, ['radius' => 5000])->assertCreated()->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $id)->sole();
    expect($point->radius)->toBe(100);
    visitAt($this, $point, '-6.260000,106.850000')->assertStatus(400)->assertJsonPath('data.reason', 'out_of_radius');

    app(OutletWriter::class)->setRadius($point, 300, $this->approver);
    decideAs($this, $this->approver, $id, 'REVISE', 'Foto buram')->assertOk();
    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$id}/resubmit", ['payload' => ['name' => 'Sejahtera Tiga']])->assertOk();
    decideAs($this, $this->approver, $id, 'APPROVE')->assertOk();

    expect($point->fresh()->radius)->toBe(300)->and($point->fresh()->name)->toBe('Sejahtera Tiga');
});

test('a rejected new point closes, keeps its visits marked, and comes back when the request is sent again', function () {
    $id = askNewPoint($this)->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $id)->sole();
    $visitId = visitAt($this, $point, NEW_PLACE)->assertOk()->json('data.id');

    decideAs($this, $this->approver, $id, 'REJECT', 'Bukan cabang')->assertOk();

    expect($point->fresh()->operational_status)->toBe(OperationalStatus::Closed)
        ->and($point->fresh()->status_reason)->toBe('Pengajuan gerai ditolak: Bukan cabang')
        ->and(Visit::query()->findOrFail($visitId)->approvalNote())->toBe('Gerai baru ditolak');
    Visit::query()->whereKey($visitId)->update(['check_out_time' => now(), 'tanggal_visit' => today()->subDay()]);
    visitAt($this, $point, NEW_PLACE)->assertStatus(400)->assertJsonPath('data.reason', 'detail_inactive');
    ask($this, ['type' => 'REOPEN_DETAIL', 'outlet_detail_id' => $point->id, 'reason' => 'Buka'])
        ->assertStatus(422)->assertJsonPath('data.reason', 'detail_rejected');

    $again = ask($this, ['type' => 'ADD_DETAIL', 'source_request_id' => $id, 'payload' => ['alamat_outlet' => 'Jl. Dua 22']])
        ->assertCreated()->json('data.id');

    expect($point->fresh())
        ->operational_status->toBe(OperationalStatus::Active)
        ->status_reason->toBeNull()
        ->alamat_outlet->toBe('Jl. Dua 22')
        ->source_request_id->toBe($again)
        ->and($this->outlet->details()->count())->toBe(2)
        ->and(Visit::query()->findOrFail($visitId)->approvalNote())->toBe('Gerai baru menunggu persetujuan');
    visitAt($this, $point, NEW_PLACE)->assertOk();
});

test('cancelling a new point closes it, and a revision keeps it open and rewrites it', function () {
    $revised = askNewPoint($this)->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $revised)->sole();
    decideAs($this, $this->approver, $revised, 'REVISE', 'Nama salah')->assertOk();
    expect($point->fresh()->isActive())->toBeTrue();

    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$revised}/resubmit", ['payload' => ['name' => 'Sejahtera Tiga']])
        ->assertOk()->assertJsonPath('data.status', 'PENDING');
    expect($point->fresh()->name)->toBe('Sejahtera Tiga')
        ->and($this->outlet->details()->count())->toBe(2);

    decideAs($this, $this->sales, $revised, 'CANCEL')->assertOk();
    expect($point->fresh()->operational_status)->toBe(OperationalStatus::Closed);
});

test('a point waiting for approval does not keep the outlet open on its own', function () {
    askNewPoint($this)->assertCreated();

    ask($this, [
        'type' => 'CLOSE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'reason' => 'Tutup', 'payload' => ['closure_type' => 'PERMANENT'],
    ])->assertStatus(422)->assertJsonPath('data.reason', 'last_active_detail');
});

test('a moved store is visited at its new address before the approval, and only there while the request stands', function () {
    $id = ask($this, [
        'type' => 'MOVE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'reason' => 'Pindah',
        'payload' => ['alamat_outlet' => 'Jl. Pindah 9', 'distric' => 'D9', 'latlong' => NEW_PLACE], ...$this->pointMedia(),
    ])->assertCreated()
        ->assertJsonPath('meta.message', 'Gerai sudah bisa dikunjungi di alamat baru. Persetujuan menyusul.')
        ->json('data.id');

    expect($this->primary->fresh()->latlong)->toBe('-6.200000,106.800000');
    $this->getJson("/api/outlet/{$this->outlet->id}")
        ->assertJsonPath('data.details.0.approval_status', null)
        ->assertJsonPath('data.details.0.proposed_locations', [['latlong' => NEW_PLACE, 'alamat_outlet' => 'Jl. Pindah 9', 'distric' => 'D9']]);
    $this->getJson("/api/outlet/{$this->outlet->id}", ['X-App-Version' => '2.8.2'])->assertJsonPath('data.radius', 0);
    $this->getJson('/api/visit/targets?search=Sejahtera&lat=-6.25&lng=106.85')
        ->assertJsonPath('data.0.latlong', NEW_PLACE)
        ->assertJsonPath('data.0.alamat', 'Jl. Pindah 9');

    visitAt($this, $this->primary, '-6.230000,106.830000')->assertStatus(400)->assertJsonPath('data.reason', 'out_of_radius');
    $visitId = visitAt($this, $this->primary, NEW_PLACE)->assertOk()
        ->assertJsonPath('data.outlet_detail_snapshot.alamat_outlet', 'Jl. Pindah 9')
        ->assertJsonPath('data.approval_note', 'Alamat baru menunggu persetujuan')
        ->json('data.id');

    decideAs($this, $this->approver, $id, 'REJECT', 'Belum pindah')->assertOk();
    $visit = Visit::query()->findOrFail($visitId);
    $visit->forceFill(['check_out_time' => now(), 'tanggal_visit' => today()->subDay()])->saveQuietly();

    expect($visit->approvalNote())->toBe('Alamat baru ditolak');
    visitAt($this, $this->primary, NEW_PLACE)->assertStatus(400)->assertJsonPath('data.reason', 'out_of_radius');
    visitAt($this, $this->primary, '-6.200000,106.800000')->assertOk()->assertJsonPath('data.approval_note', null);
});

test('a moved store is listed near its new address, however far it moved', function () {
    $far = '-6.400000,107.000000';
    ask($this, [
        'type' => 'MOVE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'reason' => 'Pindah',
        'payload' => ['alamat_outlet' => 'Jl. Jauh 1', 'distric' => 'D9', 'latlong' => $far], ...$this->pointMedia(),
    ])->assertCreated();

    foreach (['-6.4&lng=107.0' => 'Jl. Jauh 1', '-6.2&lng=106.8' => $this->primary->alamat_outlet] as $at => $address) {
        $this->getJson("/api/visit/targets?lat={$at}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.alamat', $address);
    }
});

test('a move into another area opens only for a sales who covers that area', function () {
    $mover = $this->requester([$this->jakarta, $this->bandung]);
    ask($this, [
        'type' => 'MOVE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'reason' => 'Pindah kota',
        'payload' => [
            'alamat_outlet' => 'Jl. Bandung 1', 'distric' => 'BDG', 'latlong' => NEW_PLACE,
            'region_id' => $this->bandung['reg']->id, 'cluster_id' => $this->bandung['clus']->id,
        ],
        ...$this->pointMedia(),
    ], $mover)->assertCreated();
    $proposed = fn ($user) => $this->actingAs($user, 'sanctum')->getJson("/api/outlet/{$this->outlet->id}")->json('data.details.0.proposed_locations');

    expect($proposed($this->sales))->toBe([])
        ->and($proposed($mover))->toHaveCount(1);
    visitAt($this, $this->primary, NEW_PLACE)->assertStatus(400)->assertJsonPath('data.reason', 'out_of_radius');
    $this->sales = $mover;
    $visitId = visitAt($this, $this->primary, NEW_PLACE)->assertOk()->json('data.id');

    $old = $this->scopedUser([$this->jakarta], []);
    $new = $this->scopedUser([$this->bandung], []);
    expect(Visit::query()->findOrFail($visitId))
        ->placeIsCoveredBy($old)->toBeFalse()
        ->placeIsCoveredBy($new)->toBeTrue()
        ->outlet_detail_snapshot->toMatchArray(['alamat_outlet' => 'Jl. Bandung 1', 'region' => ['id' => $this->bandung['reg']->id, 'name' => $this->bandung['reg']->name]]);
});

test('a store that moved a few doors down is visited at the address the sales stands at', function () {
    ask($this, [
        'type' => 'MOVE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'reason' => 'Pindah ruko',
        'payload' => ['alamat_outlet' => 'Ruko sebelah', 'distric' => 'D9', 'latlong' => '-6.200500,106.800000'], ...$this->pointMedia(),
    ])->assertCreated();

    visitAt($this, $this->primary, '-6.200500,106.800000')->assertOk()
        ->assertJsonPath('data.outlet_detail_snapshot.alamat_outlet', 'Ruko sebelah')
        ->assertJsonPath('data.approval_note', 'Alamat baru menunggu persetujuan');
    Visit::query()->update(['check_out_time' => now(), 'tanggal_visit' => today()->subDay()]);
    visitAt($this, $this->primary, '-6.200000,106.800000')->assertOk()->assertJsonPath('data.approval_note', null);
});

test('a moved store needs four new photos and a video of the new place', function () {
    $move = [
        'type' => 'MOVE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'reason' => 'Pindah',
        'payload' => ['alamat_outlet' => 'Jl. Pindah 9', 'distric' => 'D9', 'latlong' => NEW_PLACE],
    ];

    ask($this, [...$move, 'poto_depan' => UploadedFile::fake()->image('depan.jpg')])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['poto_shop_sign', 'poto_kiri', 'poto_kanan', 'video'])
        ->assertJsonMissingValidationErrors(['poto_depan']);
    expect(OutletRequest::query()->count())->toBe(0);

    ask($this, [...$move, 'draft' => true])->assertCreated()->assertJsonPath('data.status', 'DRAFT');
    ask($this, [...$move, ...$this->pointMedia()])->assertCreated()->assertJsonPath('data.status', 'PENDING');
});

test('photos sent with a move fill the ones the point lacks at once, and stay in the request', function () {
    $this->primary->update(['poto_kiri' => null, 'video' => '-']);
    $move = [
        'type' => 'MOVE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'reason' => 'Pindah',
        'payload' => ['alamat_outlet' => 'Jl. Pindah 9', 'distric' => 'D9', 'latlong' => NEW_PLACE],
    ];
    $id = ask($this, [...$move, ...$this->pointMedia()])->assertCreated()->assertJsonPath('data.status', 'PENDING')->json('data.id');

    $request = OutletRequest::query()->findOrFail($id);
    $point = $this->primary->fresh();
    expect($point->poto_kiri)->toStartWith('outlet-requests/')->toBe($request->payload['poto_kiri'])
        ->and($point->video)->toBe($request->payload['video'])
        ->and($point->poto_depan)->toBe('outlets/depan.jpg')
        ->and($point->alamat_outlet)->not->toBe('Jl. Pindah 9')
        ->and($request->before['detail'])->toMatchArray(['poto_kiri' => null, 'video' => null, 'poto_depan' => 'outlets/depan.jpg']);

    ask($this, [...$move, ...$this->pointMedia()], $this->requester([$this->jakarta]))
        ->assertStatus(409)->assertJsonPath('data.reason', 'already_requested');

    decideAs($this, $this->approver, $id, 'REVISE', 'Alamat kurang lengkap')->assertOk();
    $this->actingAs($this->sales, 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/resubmit", ['payload' => ['alamat_outlet' => 'Jl. Pindah 9 Blok B']])
        ->assertOk()->assertJsonPath('data.status', 'PENDING');

    decideAs($this, $this->approver, $id, 'APPROVE')->assertOk();
    expect($this->primary->fresh())->alamat_outlet->toBe('Jl. Pindah 9 Blok B')
        ->poto_depan->toStartWith('outlet-requests/')
        ->video->toBe($request->payload['video']);
});

test('correcting a set GPS waits for approval, and visits go on at the registered place', function () {
    ask($this, ['type' => 'UPDATE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'payload' => ['latlong' => NEW_PLACE]])
        ->assertCreated()->assertJsonPath('data.status', 'PENDING');

    $this->getJson("/api/outlet/{$this->outlet->id}")->assertJsonPath('data.details.0.proposed_locations', []);
    visitAt($this, $this->primary, NEW_PLACE)->assertStatus(400)->assertJsonPath('data.reason', 'out_of_radius');
    visitAt($this, $this->primary, '-6.200000,106.800000')->assertOk()->assertJsonPath('data.approval_note', null);
});

test('a new point that still waits is not moved by a second request', function () {
    $id = askNewPoint($this)->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $id)->sole();

    ask($this, [
        'type' => 'MOVE_DETAIL', 'outlet_detail_id' => $point->id, 'reason' => 'Pindah',
        'payload' => ['alamat_outlet' => 'Jl. Pindah 9', 'distric' => 'D9', 'latlong' => '-6.300000,106.900000'],
    ])->assertStatus(422)->assertJsonPath('data.reason', 'detail_pending');

    decideAs($this, $this->sales, $id, 'CANCEL')->assertOk();
    ask($this, ['type' => 'ADD_DETAIL', 'source_request_id' => $id, 'payload' => ['alamat_outlet' => 'Jl. Pindah 9', 'latlong' => '-6.300000,106.900000']])
        ->assertCreated();
    visitAt($this, $point, '-6.300000,106.900000')->assertOk();
});

test('sending a refused point again through a draft takes over its point', function () {
    $id = askNewPoint($this)->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $id)->sole();
    $visitId = visitAt($this, $point, NEW_PLACE)->assertOk()->json('data.id');
    decideAs($this, $this->approver, $id, 'REJECT', 'Foto buram')->assertOk();

    $draft = ask($this, ['type' => 'ADD_DETAIL', 'source_request_id' => $id, 'draft' => true])->assertCreated()->json('data.id');
    expect($point->fresh()->isActive())->toBeFalse();
    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$draft}/resubmit", [])
        ->assertOk()->assertJsonPath('data.status', 'PENDING');

    expect($this->outlet->details()->count())->toBe(2)
        ->and($point->fresh()->isActive())->toBeTrue()
        ->and($point->fresh()->source_request_id)->toBe($draft)
        ->and(Visit::query()->findOrFail($visitId)->outlet_request_id)->toBe($draft);
});

test('a cancelled draft in between does not cut a refused point from its next request', function () {
    $id = askNewPoint($this)->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $id)->sole();
    visitAt($this, $point, NEW_PLACE)->assertOk();
    decideAs($this, $this->approver, $id, 'REJECT', 'Foto buram')->assertOk();
    $draft = ask($this, ['type' => 'ADD_DETAIL', 'source_request_id' => $id, 'draft' => true])->json('data.id');
    decideAs($this, $this->sales, $draft, 'CANCEL')->assertOk();

    $again = ask($this, ['type' => 'ADD_DETAIL', 'source_request_id' => $draft])->assertCreated()->json('data.id');

    expect($this->outlet->details()->count())->toBe(2)
        ->and($point->fresh()->source_request_id)->toBe($again)
        ->and(Visit::query()->sole()->outlet_request_id)->toBe($again);
});

test('a revised request saves missing data and refuses repeats like a first one', function () {
    $this->primary->update(['poto_kiri' => null]);
    $revise = function (int $id, array $body): TestResponse {
        decideAs($this, $this->approver, $id, 'REVISE', 'Perbaiki')->assertOk();

        return $this->actingAs($this->sales, 'sanctum')->post("/api/outlet-requests/{$id}/resubmit", $body, ['Accept' => 'application/json']);
    };

    $correction = ask($this, ['type' => 'UPDATE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'payload' => ['alamat_outlet' => 'Jl. Koreksi 1']])->json('data.id');
    $revise($correction, ['poto_kiri' => UploadedFile::fake()->image('kiri.jpg')])->assertOk()->assertJsonPath('data.status', 'PENDING');
    expect($this->primary->fresh()->poto_kiri)->toStartWith('outlet-requests/')
        ->and(OutletRequest::query()->findOrFail($correction)->payload)->toBe(['alamat_outlet' => 'Jl. Koreksi 1']);
    decideAs($this, $this->approver, $correction, 'APPROVE')->assertOk()->assertJsonPath('data.status', 'APPROVED');

    askNewPoint($this)->assertCreated();
    $other = askNewPoint($this, ['name' => 'Sejahtera Tiga', 'latlong' => '-6.300000,106.900000'])->json('data.id');
    $revise($other, ['payload' => ['name' => 'Sejahtera Dua', 'latlong' => NEW_PLACE]])
        ->assertStatus(409)->assertJsonPath('data.reason', 'already_requested');
});

test('missing GPS and photos are saved at once, put the outlet back in service, and open check-in', function () {
    $this->primary->update(['latlong' => null, 'poto_kiri' => '-']);
    $this->outlet->forceFill(['status_outlet' => 'UNMAINTAIN'])->saveQuietly();
    visitAt($this, $this->primary, NEW_PLACE)->assertStatus(400)->assertJsonPath('data.reason', 'detail_without_gps');

    $id = ask($this, [
        'type' => 'UPDATE_DETAIL', 'outlet_detail_id' => $this->primary->id,
        'payload' => ['latlong' => NEW_PLACE], 'poto_kiri' => UploadedFile::fake()->image('kiri.jpg'),
    ])->assertCreated()
        ->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.steps', [])
        ->assertJsonPath('meta.message', 'Data outlet tersimpan.')
        ->assertJsonPath('data.history.1.event', 'APPLIED_DIRECTLY')
        ->json('data.id');

    expect($this->primary->fresh()->latlong)->toBe(NEW_PLACE)
        ->and($this->primary->fresh()->poto_kiri)->toStartWith('outlet-requests/')
        ->and($this->outlet->fresh()->latlong)->toBe(NEW_PLACE)
        ->and($this->outlet->fresh()->status_outlet)->toBe('MAINTAIN')
        ->and(OutletChangeArchive::query()->where('outlet_request_id', $id)->where('outlet_detail_id', $this->primary->id)->exists())->toBeTrue();
    visitAt($this, $this->primary, NEW_PLACE)->assertOk()->assertJsonPath('data.approval_note', null);
});

test('a correction that fills blanks and changes set values saves the blanks and asks approval for the rest', function () {
    $this->primary->update(['poto_kiri' => null]);

    $id = ask($this, [
        'type' => 'UPDATE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'payload' => ['alamat_outlet' => 'Jl. Koreksi 1'],
        'poto_kiri' => UploadedFile::fake()->image('kiri.jpg'), 'poto_depan' => UploadedFile::fake()->image('depan.jpg'),
    ])->assertCreated()->assertJsonPath('data.status', 'PENDING')->json('data.id');
    $request = OutletRequest::query()->findOrFail($id);

    expect(array_keys($request->payload))->toEqualCanonicalizing(['alamat_outlet', 'poto_depan'])
        ->and($this->primary->fresh()->poto_kiri)->toStartWith('outlet-requests/')
        ->and($this->primary->fresh()->poto_depan)->toBe('outlets/depan.jpg')
        ->and($this->primary->fresh()->alamat_outlet)->not->toBe('Jl. Koreksi 1');

    $this->primary->update(['poto_kanan' => null]);
    ask($this, [
        'type' => 'UPDATE_DETAIL', 'outlet_detail_id' => $this->primary->id, 'payload' => ['alamat_outlet' => 'Jl. Koreksi 1'],
        'poto_kanan' => UploadedFile::fake()->image('kanan.jpg'),
    ])->assertCreated()->assertJsonPath('data.status', 'APPROVED');
    expect($this->primary->fresh()->poto_kanan)->toStartWith('outlet-requests/')
        ->and(OutletRequest::query()->undecided()->count())->toBe(1);
    decideAs($this, $this->approver, $id, 'APPROVE')->assertStatus(409);

    decideAs($this, $this->approver, $id, 'APPROVE')->assertOk();
    expect($this->primary->fresh()->alamat_outlet)->toBe('Jl. Koreksi 1')
        ->and($this->primary->fresh()->poto_depan)->toBe($request->payload['poto_depan']);
});

test('a sales of one point may complete missing owner data but not change it', function () {
    $this->point($this->outlet, $this->bandung);
    $this->outlet->forceFill(['poto_ktp' => null])->saveQuietly();
    $this->actingAs($this->sales, 'sanctum');
    expect($this->getJson("/api/outlet/{$this->outlet->id}")->json('data.allowed_request_types'))->toContain('UPDATE_PROFILE');

    ask($this, ['type' => 'UPDATE_PROFILE', 'payload' => ['nama_pemilik_outlet' => 'Orang Lain'], 'poto_ktp' => UploadedFile::fake()->image('ktp.jpg')])
        ->assertForbidden();
    ask($this, ['type' => 'UPDATE_PROFILE', 'poto_ktp' => UploadedFile::fake()->image('ktp.jpg')])
        ->assertCreated()->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.outlet_id', $this->outlet->id);

    expect($this->outlet->fresh()->poto_ktp)->toStartWith('outlet-requests/')
        ->and($this->outlet->fresh()->nama_pemilik_outlet)->toBe('PEMILIK');
    expect($this->getJson("/api/outlet/{$this->outlet->id}")->json('data.allowed_request_types'))->not->toContain('UPDATE_PROFILE');
});

test('the same request is not taken twice while the first one waits', function () {
    $first = askNewPoint($this)->json('data.id');
    askNewPoint($this, ['name' => 'sejahtera dua ', 'latlong' => '-6.250100,106.850100'])
        ->assertStatus(409)
        ->assertJsonPath('data.reason', 'already_requested')
        ->assertJsonPath('data.outlet_request_id', $first);
    askNewPoint($this, ['name' => 'Sejahtera Tiga', 'latlong' => '-6.300000,106.900000'])->assertCreated();

    $close = ['type' => 'CLOSE_DETAIL', 'outlet_detail_id' => $this->point($this->outlet, $this->jakarta)->id, 'reason' => 'Tutup', 'payload' => ['closure_type' => 'PERMANENT']];
    $closing = ask($this, $close)->assertCreated()->json('data.id');
    ask($this, $close, $this->requester([$this->jakarta]))->assertStatus(409);

    decideAs($this, $this->approver, $closing, 'REJECT', 'Masih buka')->assertOk();
    ask($this, $close)->assertCreated();
    expect($this->outlet->details()->whereNotNull('source_request_id')->count())->toBe(2);

    $clear = fn () => $this->actingAs($this->sales, 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'UPDATE_PROFILE', 'client_request_id' => (string) Str::uuid(), 'outlet_id' => $this->outlet->id,
        'reason' => 'Pemilik lama keluar', 'payload' => ['nama_pemilik_outlet' => null],
    ]);
    $clear()->assertCreated();
    $clear()->assertStatus(409);
});

test('the older app saves missing data directly and says what still waits', function () {
    $this->primary->update(['latlong' => null]);
    $this->actingAs($this->sales, 'sanctum');
    $update = fn (array $body) => $this->post("/api/outlet/{$this->outlet->id}", $body, ['Accept' => 'application/json']);

    $update(['latlong' => NEW_PLACE, 'poto_kiri' => UploadedFile::fake()->image('kiri.jpg')])
        ->assertOk()
        ->assertJsonPath('meta.message', 'Data outlet tersimpan.')
        ->assertJsonPath('data.latlong', NEW_PLACE);
    Storage::disk(config('filesystems.default') === 's3' ? 's3' : 'public')->assertExists($this->primary->fresh()->poto_kiri);

    $update(['alamat_outlet' => 'Jl. Lain 5'])->assertStatus(202);
    $update(['alamat_outlet' => 'Jl. Lain 5'])->assertStatus(409)->assertJsonPath('data.reason', 'already_requested');
    expect($this->primary->fresh()->alamat_outlet)->not->toBe('Jl. Lain 5');
});

test('a step of an office role left waiting for two days can be decided by the roles above it, and by no one else', function () {
    $role = fn (string $name, ?Role $parent = null): Role => Role::create([
        'name' => $name.'_'.uniqid(), 'guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'cluster', 'parent_role_id' => $parent?->id,
    ]);
    $rgmRole = $role('RGM');
    $officeRole = $role('AR_BU', $rgmRole);
    $officeRole->givePermissionTo(Permission::firstOrCreate(['name' => 'ApproveAssigned:OutletRequest', 'guard_name' => 'web']));
    ApprovalWorkflow::query()->create(['request_type' => 'ADD_DETAIL', 'is_active' => true])->steps()->create(['position' => 1, 'role_id' => $officeRole->id]);
    $permissions = ['ViewAny:Outlet', 'View:Outlet', 'ApproveAssigned:OutletRequest'];
    $rgm = $this->scopedUser([$this->jakarta], $permissions, $rgmRole);
    $farRgm = $this->scopedUser([$this->bandung], $permissions, $rgmRole);
    $peer = $this->scopedUser([$this->jakarta], $permissions, $role('OTHER'));
    $inbox = fn ($user) => $this->actingAs($user, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')->json('data.*.id');

    $id = askNewPoint($this)->assertJsonPath('data.current_step_label', 'Menunggu '.$officeRole->name)->json('data.id');
    expect($inbox($rgm))->toBe([]);
    decideAs($this, $rgm, $id, 'APPROVE')->assertNotFound();

    $this->travel(ApprovalRequestStep::ESCALATION_DAYS)->days();
    expect($inbox($rgm))->toBe([$id])
        ->and($inbox($farRgm))->toBe([])
        ->and($inbox($peer))->toBe([]);
    decideAs($this, $peer, $id, 'APPROVE')->assertNotFound();
    $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();
    $this->actingAs($rgm, 'sanctum')->getJson('/api/notifications')->assertJsonPath('data.0.notice', 'OVERDUE');
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$id}")
        ->assertJsonPath('data.current_step_label', 'Menunggu '.$officeRole->name.' atau atasannya');

    decideAs($this, $rgm, $id, 'APPROVE')->assertOk()->assertJsonPath('data.status', 'APPROVED');
    $this->actingAs($rgm, 'sanctum')->getJson("/api/outlet-requests/{$id}")->assertOk();
});

test('a new point whose route ends at its requester is approved at once, but not one that AR redirected', function () {
    ApprovalWorkflow::query()->create(['request_type' => 'ADD_DETAIL', 'is_active' => true])->steps()->create(['position' => 1, 'role_id' => $this->sales->role_id]);
    $id = askNewPoint($this)->assertJsonPath('data.status', 'APPROVED')->json('data.id');
    $point = OutletDetail::query()->where('source_request_id', $id)->sole();
    expect($point->approvalStatus())->toBeNull()
        ->and(OutletDetail::query()->approved()->whereKey($point->id)->exists())->toBeTrue();

    $noo = OutletRequest::query()->where('register_id', $this->pendingNoo($this->jakarta, $this->sales, ['latlong' => NEW_PLACE])->id)->sole();
    $ar = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'Approve:OutletRequest', 'Confirm:Register', 'Approve:Register']);
    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'Cabang', 'outlet_id' => $this->outlet->id, 'type' => 'ADD_DETAIL',
    ])->assertOk();
    expect($noo->fresh()->replacement->status)->toBe(OutletRequestStatus::Pending);
});

test('a NOO redirected to a new point opens that point for the sales at once', function () {
    $register = $this->pendingNoo($this->jakarta, $this->sales, ['latlong' => NEW_PLACE]);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();
    $ar = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'Approve:OutletRequest', 'Confirm:Register', 'Approve:Register']);

    $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'Cabang', 'outlet_id' => $this->outlet->id, 'type' => 'ADD_DETAIL',
    ])->assertOk();

    $point = OutletDetail::query()->where('outlet_id', $this->outlet->id)->whereNotNull('source_request_id')->sole();
    expect($point->sourceRequest->status)->toBe(OutletRequestStatus::Pending)
        ->and($point->source_register_id)->toBe($register->id);
    visitAt($this, $point, NEW_PLACE)->assertOk();

    $twin = $this->pendingNoo($this->jakarta, $this->sales, ['latlong' => NEW_PLACE, 'nama_outlet' => $point->name]);
    $this->actingAs($ar, 'sanctum')->postJson('/api/outlet-requests/'.OutletRequest::query()->where('register_id', $twin->id)->sole()->id.'/decision', [
        'action' => 'REDIRECT', 'reason' => 'Cabang', 'outlet_id' => $this->outlet->id, 'type' => 'ADD_DETAIL',
    ])->assertStatus(409)->assertJsonPath('data.reason', 'already_requested');
});

test('the admin panel shows which points and visits still wait, and what a rejection does', function () {
    $id = askNewPoint($this)->json('data.id');
    visitAt($this, OutletDetail::query()->where('source_request_id', $id)->sole(), NEW_PLACE)->assertOk();
    $admin = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'Approve:OutletRequest', 'ViewAny:OutletRequest', 'ViewAny:Visit', 'View:Visit']);
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'web');

    Livewire::test(DetailsRelationManager::class, ['ownerRecord' => Outlet::find($this->outlet->id), 'pageClass' => ViewOutlet::class])
        ->assertSee('Menunggu Persetujuan')->assertSee('Resmi');
    Livewire::test(ListVisits::class)->call('loadTable')->assertSee('Gerai baru menunggu persetujuan');
    Livewire::test(ViewOutletRequest::class, ['record' => $id])
        ->assertSee('Kunjungan sebelum ada keputusan')
        ->mountAction('reject')
        ->assertMountedActionModalSee('tetap tercatat dengan tanda ditolak');
});
