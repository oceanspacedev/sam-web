<?php

use App\Enums\OperationalStatus;
use App\Http\Middleware\RateLimitUploads;
use App\Http\Resources\Outlet\OutletCompactResource;
use App\Http\Resources\Outlet\OutletResource;
use App\Http\Resources\PlanVisit\PlanVisitCompactResource;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Models\OutletRequest;
use App\Models\PlanVisit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    $this->jakarta = $this->orgUnit('JKT');
    $this->bandung = $this->orgUnit('BDG', $this->jakarta['bu'], $this->jakarta['div']);
    $this->outlet = $this->customer($this->jakarta, [
        'kode_outlet' => 'SJ001',
        'nama_outlet' => 'Toko Sejahtera',
        'nama_pemilik_outlet' => 'PEMILIK',
        'nomer_tlp_outlet' => '0800',
        'poto_ktp' => 'outlets/ktp.jpg',
        'alamat_outlet' => 'Jl. Jakarta',
    ]);
    $this->primary = $this->primaryPoint($this->outlet);
    $this->branch = $this->point($this->outlet, $this->bandung, ['alamat_outlet' => 'Jl. Bandung', 'latlong' => '-6.900000,107.600000']);
    $this->bandungSales = $this->requester([$this->bandung]);
    $this->supervisor = $this->scopedUser(
        [$this->jakarta, $this->bandung],
        ['ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'Reset:Outlet', 'ResetLocation:Outlet', 'Update:Outlet'],
    );
});

test('outlet show presents only accessible points, statuses and the request types the user may start', function () {
    $this->actingAs($this->bandungSales, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}")
        ->assertOk()
        ->assertJsonPath('data.operational_status', 'ACTIVE')
        ->assertJsonPath('data.limit_mode', 'SHARED')
        ->assertJsonCount(1, 'data.details')
        ->assertJsonPath('data.details.0.id', $this->branch->id)
        ->assertJsonPath('data.details.0.region.name', 'REG BDG')
        ->assertJsonPath('data.latlong', '-6.900000,107.600000')
        ->assertJsonPath('data.alamat_outlet', 'Jl. Bandung')
        ->assertJsonPath('data.region.id', $this->bandung['reg']->id)
        ->assertJsonPath('data.allowed_request_types', ['ADD_DETAIL', 'MOVE_DETAIL', 'UPDATE_DETAIL', 'CLOSE_DETAIL']);

    $this->actingAs($this->supervisor, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data.details')
        ->assertJsonPath('data.latlong', '-6.200000,106.800000')
        ->assertJsonPath('data.allowed_request_types', [
            'ADD_DETAIL', 'MOVE_DETAIL', 'UPDATE_DETAIL', 'CLOSE_DETAIL', 'CLOSE_OUTLET', 'UPDATE_PROFILE', 'UPDATE_LIMIT',
        ]);
});

test('an unfiltered eager load cannot expose another region in outlet or plan responses', function () {
    $outlet = $this->outlet->load('details');
    $request = request()->setUserResolver(fn () => $this->bandungSales);
    $plan = (new PlanVisit(['visitable_type' => Outlet::class, 'visitable_id' => $outlet->id]))
        ->setRelation('visitable', $outlet);

    $full = (new OutletResource($outlet))->preferringPoint($this->primary->id)->resolve($request);
    $compact = (new OutletCompactResource($outlet))->resolve($request);
    $planned = (new PlanVisitCompactResource($plan))->resolve($request);
    foreach ([$full, $compact, $planned['visitable']] as $data) {
        expect($data['latlong'])->toBe($this->branch->latlong)
            ->and($data['details']->collection->pluck('id')->all())->toBe([$this->branch->id]);
    }

    expect($planned['outlet']['alamat_outlet'])->toBe('Jl. Bandung')
        ->and($outlet->pointFor($this->supervisor, $this->primary->id)?->id)->toBe($this->primary->id)
        ->and($outlet->details)->toHaveCount(2);
});

test('closed points stay listed for management and reopening is offered only where it applies', function () {
    $this->branch->update(['operational_status' => OperationalStatus::TemporarilyClosed]);

    $this->actingAs($this->supervisor, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}")
        ->assertOk()
        ->assertJsonPath('data.details.1.operational_status', 'TEMPORARILY_CLOSED')
        ->assertJsonPath('data.allowed_request_types', [
            'ADD_DETAIL', 'MOVE_DETAIL', 'UPDATE_DETAIL', 'CLOSE_DETAIL', 'CLOSE_OUTLET', 'REOPEN_DETAIL', 'UPDATE_PROFILE', 'UPDATE_LIMIT',
        ]);
});

test('outlet list shows a master once with its accessible points, and filters region by point', function () {
    $this->actingAs($this->bandungSales, 'sanctum')
        ->getJson('/api/outlet?compact=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.latlong', '-6.900000,107.600000')
        ->assertJsonCount(1, 'data.0.details')
        ->assertJsonPath('data.0.details.0.name', $this->branch->name);

    $this->actingAs($this->bandungSales, 'sanctum')
        ->getJson('/api/outlet?compact=1&region_id='.$this->jakarta['reg']->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($this->supervisor, 'sanctum')
        ->getJson('/api/outlet?compact=0&region_id='.$this->bandung['reg']->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonCount(2, 'data.0.details');
});

test('legacy update of a multi-point outlet needs the point and requests only that point', function () {
    $this->actingAs($this->supervisor, 'sanctum')
        ->postJson("/api/outlet/{$this->outlet->id}", ['alamat_outlet' => 'Jl. Baru'])
        ->assertUnprocessable()
        ->assertJsonPath('data.reason', 'detail_required')
        ->assertJsonCount(2, 'data.details');

    $this->actingAs($this->supervisor, 'sanctum')
        ->postJson("/api/outlet/{$this->outlet->id}", ['alamat_outlet' => 'Jl. Baru', 'outlet_detail_id' => $this->branch->id])
        ->assertStatus(202);

    $request = OutletRequest::query()->sole();
    expect($request->type->value)->toBe('UPDATE_DETAIL')
        ->and($request->outlet_detail_id)->toBe($this->branch->id)
        ->and($this->branch->fresh()->alamat_outlet)->toBe('Jl. Bandung');
});

test('legacy update refuses a point outside the user scope and an owner change needing every point', function () {
    $this->actingAs($this->bandungSales, 'sanctum')
        ->postJson("/api/outlet/{$this->outlet->id}", ['alamat_outlet' => 'Jl. Baru', 'outlet_detail_id' => $this->primary->id])
        ->assertUnprocessable()
        ->assertJsonPath('data.reason', 'detail_required');

    $this->actingAs($this->bandungSales, 'sanctum')
        ->postJson("/api/outlet/{$this->outlet->id}", ['nama_pemilik_outlet' => 'Pemilik Lain'])
        ->assertForbidden();

    expect(OutletRequest::query()->count())->toBe(0);
});

test('reset of a multi-point outlet resets only the chosen point and never reopens it', function () {
    $this->branch->update(['operational_status' => OperationalStatus::TemporarilyClosed, 'poto_depan' => 'b-depan.jpg']);

    $this->actingAs($this->supervisor, 'sanctum')
        ->patchJson("/api/outlet/{$this->outlet->id}/reset-location")
        ->assertUnprocessable()
        ->assertJsonPath('data.reason', 'detail_required');

    $this->actingAs($this->supervisor, 'sanctum')
        ->patchJson("/api/outlet/{$this->outlet->id}/reset", ['outlet_detail_id' => $this->branch->id])
        ->assertOk();

    $branch = $this->branch->fresh();
    $archive = OutletChangeArchive::query()->sole();
    expect($branch->latlong)->toBeNull()
        ->and($branch->alamat_outlet)->toBe('-')
        ->and($branch->poto_depan)->toBeNull()
        ->and($branch->operational_status)->toBe(OperationalStatus::TemporarilyClosed)
        ->and($this->primary->fresh()->latlong)->toBe('-6.200000,106.800000')
        ->and($this->outlet->fresh()->nama_pemilik_outlet)->toBe('PEMILIK')
        ->and($this->outlet->fresh()->reset_count_yearly)->toBe(1)
        ->and($archive->outlet_detail_id)->toBe($this->branch->id)
        ->and($archive->action)->toBe(OutletChangeArchive::ACTION_RESET_DATA);

    $this->actingAs($this->supervisor, 'sanctum')
        ->patchJson("/api/outlet/{$this->outlet->id}/archives/{$archive->id}/restore")
        ->assertOk()
        ->assertJsonPath('meta.restored_from_id', $archive->id);

    $branch->refresh();
    expect($branch->latlong)->toBe('-6.900000,107.600000')
        ->and($branch->poto_depan)->toBe('b-depan.jpg')
        ->and($branch->operational_status)->toBe(OperationalStatus::TemporarilyClosed);
});

test('restore refuses a change made by an approved request', function () {
    $archive = OutletChangeArchive::query()->create([
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $this->branch->id,
        'kode_outlet' => 'SJ001',
        'action' => OutletChangeArchive::ACTION_REQUEST,
        'old_values' => ['region_id' => $this->jakarta['reg']->id, 'latlong' => '-6.1,106.1'],
        'new_values' => ['region_id' => $this->bandung['reg']->id, 'latlong' => '-6.900000,107.600000'],
        'changed_fields' => ['region_id', 'latlong'],
    ]);

    $this->actingAs($this->supervisor, 'sanctum')
        ->patchJson("/api/outlet/{$this->outlet->id}/archives/{$archive->id}/restore")
        ->assertUnprocessable()
        ->assertJsonPath('data.reason', 'archive_not_restorable');

    expect($this->branch->fresh()->latlong)->toBe('-6.900000,107.600000');
});

test('archives of points outside the user scope stay hidden', function () {
    foreach ([null, $this->branch->id] as $detailId) {
        OutletChangeArchive::query()->create([
            'outlet_id' => $this->outlet->id,
            'outlet_detail_id' => $detailId,
            'kode_outlet' => 'SJ001',
            'action' => OutletChangeArchive::ACTION_UPDATE,
            'old_values' => ['latlong' => '-6.1,106.1'],
            'new_values' => ['latlong' => '-6.2,106.2'],
            'changed_fields' => ['latlong'],
        ]);
    }

    $this->actingAs($this->bandungSales, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}/archives")
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1);

    $this->actingAs($this->supervisor, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}/archives")
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 2);
});

test('deleting an outlet needs the delete permission and every point in scope', function () {
    $this->actingAs($this->supervisor, 'sanctum')
        ->deleteJson("/api/outlet/{$this->outlet->id}")
        ->assertForbidden();

    $branchAdmin = $this->scopedUser([$this->bandung], ['ViewAny:Outlet', 'View:Outlet', 'Delete:Outlet']);
    $this->actingAs($branchAdmin, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}")
        ->assertOk()
        ->assertJsonPath('data.actions.can_delete', false);
    $this->actingAs($branchAdmin, 'sanctum')
        ->deleteJson("/api/outlet/{$this->outlet->id}")
        ->assertForbidden();
    expect($this->outlet->fresh()->trashed())->toBeFalse();

    $deleter = $this->scopedUser([$this->jakarta, $this->bandung], ['ViewAny:Outlet', 'View:Outlet', 'Delete:Outlet']);
    $this->actingAs($deleter, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}")
        ->assertJsonPath('data.actions.can_delete', true);
    $this->actingAs($deleter, 'sanctum')
        ->deleteJson("/api/outlet/{$this->outlet->id}")
        ->assertOk();

    expect($this->outlet->fresh()->trashed())->toBeTrue();
});

test('a master archive is restored only by someone who covers every point', function () {
    $archive = OutletChangeArchive::query()->create([
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => null,
        'kode_outlet' => 'SJ001',
        'action' => OutletChangeArchive::ACTION_RESET_DATA,
        'old_values' => ['nama_pemilik_outlet' => 'PEMILIK LAMA'],
        'new_values' => ['nama_pemilik_outlet' => null],
        'changed_fields' => ['nama_pemilik_outlet'],
    ]);
    $jakartaAdmin = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'Reset:Outlet']);

    $this->actingAs($jakartaAdmin, 'sanctum')
        ->patchJson("/api/outlet/{$this->outlet->id}/archives/{$archive->id}/restore")
        ->assertForbidden();
    expect($this->outlet->fresh()->nama_pemilik_outlet)->toBe('PEMILIK');

    $this->actingAs($this->supervisor, 'sanctum')
        ->patchJson("/api/outlet/{$this->outlet->id}/archives/{$archive->id}/restore")
        ->assertOk();
    expect($this->outlet->fresh()->nama_pemilik_outlet)->toBe('PEMILIK LAMA');
});

test('an owner change carries the new KTP and applies it to the master on approval', function () {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);
    $single = $this->customer($this->bandung, ['kode_outlet' => 'SJ002', 'nama_pemilik_outlet' => 'LAMA', 'poto_ktp' => 'ktp-lama.jpg']);

    $this->actingAs($this->bandungSales, 'sanctum')
        ->post("/api/outlet/{$single->id}", [
            'nama_pemilik_outlet' => 'Pemilik Baru',
            'poto_ktp' => UploadedFile::fake()->image('ktp.jpg'),
        ], ['Accept' => 'application/json'])
        ->assertStatus(202);

    $request = OutletRequest::query()->sole();
    expect($request->type->value)->toBe('UPDATE_PROFILE')
        ->and($request->payload['nama_pemilik_outlet'])->toBe('PEMILIK BARU')
        ->and($request->payload['poto_ktp'])->toStartWith('outlet-requests/')
        ->and($request->before['poto_ktp'])->toBe('ktp-lama.jpg');

    $ar = $this->approver([$this->bandung]);
    $this->actingAs($ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$request->id}/decision", ['action' => 'APPROVE'])
        ->assertOk()
        ->assertJsonPath('data.status', 'APPROVED');

    expect($single->fresh()->poto_ktp)->toBe($request->payload['poto_ktp'])
        ->and($single->fresh()->nama_pemilik_outlet)->toBe('PEMILIK BARU');
});
