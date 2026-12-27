<?php

use App\Filament\Resources\OutletRequests\Pages\ViewOutletRequest;
use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Filament\Resources\Outlets\RelationManagers\ChangeArchivesRelationManager;
use App\Filament\Resources\Visits\Pages\EditVisit;
use App\Filament\Resources\Visits\Pages\ListVisits;
use App\Filament\Resources\Visits\VisitResource;
use App\Models\OutletChangeArchive;
use App\Models\OutletDetail;
use App\Models\PlanVisit;
use App\Models\Visit;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

/** An approved report that turns out to be wrong can be put right in SAM Web. */
beforeEach(function (): void {
    Storage::fake('public');
    Filament::setCurrentPanel('admin');
    $this->travelTo('2026-12-23 14:00:00'); // Wednesday
    $this->unit = $this->orgUnit('FIX');
    Storage::disk('public')->put('outlets/depan.jpg', 'old photo');
    $this->outlet = $this->customer($this->unit, ['nama_outlet' => 'Toko Sinar', 'kode_outlet' => 'SNR1', 'poto_depan' => 'outlets/depan.jpg']);
    $this->point = $this->primaryPoint($this->outlet);
    $this->tm = $this->requester([$this->orgUnit('FIX_X')]);
    $this->sales = $this->requester([$this->unit]);
    $this->sales->update(['tm_id' => $this->tm->id]);
    $this->admin = $this->scopedUser([$this->unit], [
        'ViewAny:Visit', 'View:Visit', 'Update:Visit', 'Delete:Visit', 'DeleteAny:Visit', 'Restore:Visit', 'RestoreAny:Visit',
        'ViewAny:Outlet', 'View:Outlet', 'Update:Outlet', 'Reset:Outlet',
    ]);
});

function reportedVisit($test, array $payload = [], ?OutletDetail $point = null): int
{
    return $test->actingAs($test->sales, 'sanctum')->post('/api/outlet-requests', [
        'type' => 'MANUAL_VISIT', 'outlet_id' => $test->outlet->id, 'outlet_detail_id' => ($point ?? $test->point)->id,
        'client_request_id' => (string) Str::uuid(), 'reason' => 'HP mati saat di toko',
        'payload' => json_encode(['visit_date' => '2026-12-22', 'check_in_time' => '09:15', 'check_out_time' => '09:55', 'laporan_visit' => 'Cek display', 'transaksi' => 'YES', ...$payload]),
        'evidence' => [UploadedFile::fake()->image('depan.jpg'), UploadedFile::fake()->image('dalam.jpg')],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
}

function approvedVisit($test, array $payload = []): Visit
{
    $id = reportedVisit($test, $payload);
    $test->actingAs($test->tm, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();

    return Visit::query()->where('manual_request_id', $id)->sole();
}

test('the times and the report of a recorded visit can be corrected', function () {
    $visit = approvedVisit($this);
    $photo = $visit->picture_visit_in;

    $this->actingAs($this->admin, 'web');
    Livewire::test(EditVisit::class, ['record' => $visit->id])
        ->fillForm(['check_out_time' => '2026-12-22 10:30:00', 'laporan_visit' => 'Cek display dan stok', 'transaksi' => 'NO'])
        ->call('save')->assertHasNoFormErrors();

    $visit->refresh();
    expect($visit->check_out_time->format('Y-m-d H:i'))->toBe('2026-12-22 10:30')
        ->and($visit->check_in_time->format('H:i'))->toBe('09:15')
        ->and($visit->durasi_visit)->toBe(75)
        ->and($visit->laporan_visit)->toBe('Cek display dan stok')
        ->and($visit->transaksi)->toBe('NO')
        ->and($visit->picture_visit_in)->toBe($photo)
        ->and($visit->approvalNote())->toBe('Dicatat lewat Visit Manual');
    Storage::disk('public')->assertExists($photo);
});

test('a deleted visit frees the day and its plan, and can be brought back', function () {
    $plan = PlanVisit::factory()->create(['user_id' => $this->sales->id, 'visitable_type' => $this->outlet::class, 'visitable_id' => $this->outlet->id,
        'schedule_scope' => 'weekly', 'period_start' => '2026-12-21', 'period_end' => '2026-12-27']);
    $visit = approvedVisit($this);
    expect($plan->fresh()->realized_visit_id)->toBe($visit->id);

    $this->actingAs($this->admin, 'web');
    Livewire::test(EditVisit::class, ['record' => $visit->id])->callAction(DeleteAction::class);
    expect($visit->fresh()->trashed())->toBeTrue()->and($plan->fresh()->realized_visit_id)->toBeNull();
    $this->actingAs($this->approver([$this->unit]), 'web');
    Livewire::test(ViewOutletRequest::class, ['record' => $visit->manual_request_id])->assertSee('Visit #'.$visit->id.' sudah dihapus');

    $this->actingAs($this->admin, 'web');
    Livewire::test(ListVisits::class)->loadTable()->filterTable('trashed', false)
        ->callTableBulkAction(RestoreBulkAction::class, [$visit]);
    expect($visit->fresh()->trashed())->toBeFalse()->and($plan->fresh()->realized_visit_id)->toBe($visit->id);
});

test('a deleted visit does not come back next to the one that replaced it', function () {
    $first = approvedVisit($this);
    $first->delete();
    $second = approvedVisit($this, ['check_out_time' => '10:20']);

    $this->actingAs($this->admin, 'web');
    Livewire::test(ListVisits::class)->loadTable()->filterTable('trashed', false)
        ->callTableBulkAction(RestoreBulkAction::class, [$first]);
    expect(Visit::query()->sole()->id)->toBe($second->id);

    $second->delete();
    Livewire::test(ListVisits::class)->loadTable()->filterTable('trashed', false)
        ->callTableBulkAction(RestoreBulkAction::class, [$first]);
    expect(Visit::query()->sole()->id)->toBe($first->id);
});

test('an edit does not make a store count twice on one day', function () {
    $visit = approvedVisit($this);
    $row = ['user_id' => $this->sales->id, 'visitable_type' => $this->outlet::class, 'visitable_id' => $this->outlet->id,
        'outlet_detail_id' => $this->point->id, 'outlet_detail_snapshot' => $this->point->snapshot(), 'tipe_visit' => 'EXTRACALL'];
    Visit::query()->create([...$row, 'tanggal_visit' => '2026-12-21', 'check_in_time' => '2026-12-21 09:00']);

    $this->actingAs($this->admin, 'web');
    $edit = fn (Visit $visit, array $data) => Livewire::test(EditVisit::class, ['record' => $visit->id])->fillForm($data)->call('save');
    $edit($visit, ['tanggal_visit' => '2026-12-21'])->assertHasFormErrors(['tanggal_visit']);
    expect($visit->fresh()->tanggal_visit->toDateString())->toBe('2026-12-22');
    $edit($visit, ['tanggal_visit' => '2026-12-20'])->assertHasNoFormErrors();

    expect(fn () => VisitResource::assertOncePerDay([...$row, 'tanggal_visit' => '2026-12-20 00:00:00']))->toThrow(ValidationException::class);
    VisitResource::assertOncePerDay([...$row, 'tanggal_visit' => '2026-12-19 00:00:00']);

    // Days that were already double before this rule can still be corrected.
    $old = tap($visit->fresh()->replicate(['manual_request_id']))->save();
    $edit($old, ['laporan_visit' => 'Dilengkapi'])->assertHasNoFormErrors();
    expect($old->fresh()->laporan_visit)->toBe('Dilengkapi');
});

test('the visit keeps the place it was reported for, also when the store moves before the decision', function () {
    $id = reportedVisit($this);
    $reported = $this->point->snapshot();
    $elsewhere = $this->orgUnit('MOVED', $this->unit['bu'], $this->unit['div']);
    $this->point->forceFill(['alamat_outlet' => 'Jl. Pindah', 'latlong' => '-7.1,110.1', 'region_id' => $elsewhere['reg']->id, 'cluster_id' => $elsewhere['clus']->id])->save();

    $this->actingAs($this->approver([$this->unit, $elsewhere]), 'web');
    Livewire::test(ViewOutletRequest::class, ['record' => $id])->assertSee('Visit dicatat di tempat lama: '.$reported['alamat_outlet']);
    $this->point->forceFill(['alamat_outlet' => $reported['alamat_outlet']])->save(); // Only the GPS point differs.
    Livewire::test(ViewOutletRequest::class, ['record' => $id])->assertSee('Visit dicatat di tempat lama');

    $this->actingAs($this->tm, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();

    expect(Visit::query()->sole()->outlet_detail_snapshot)->toEqual($reported);
});

test('a report is about the store that was checked in at', function () {
    $branch = $this->point($this->outlet, $this->unit, ['name' => 'Cabang Barat']);
    $checkIn = fn () => Visit::query()->create([
        'tanggal_visit' => '2026-12-22', 'user_id' => $this->sales->id, 'visitable_type' => $this->outlet::class, 'visitable_id' => $this->outlet->id,
        'outlet_detail_id' => $branch->id, 'outlet_detail_snapshot' => $branch->snapshot(), 'tipe_visit' => 'EXTRACALL', 'check_in_time' => '2026-12-22 09:00',
    ]);
    $id = reportedVisit($this);
    $visit = $checkIn();

    $this->actingAs($this->tm, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])
        ->assertStatus(422)->assertJsonPath('meta.message', 'Hari itu sudah ada check-in di Cabang Barat untuk outlet ini. Laporkan jam pulangnya untuk tempat itu.');
    $this->actingAs($this->tm, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'REJECT', 'reason' => 'Salah gerai'])->assertOk();

    $right = reportedVisit($this, point: $branch);
    $this->actingAs($this->tm, 'sanctum')->postJson("/api/outlet-requests/{$right}/decision", ['action' => 'APPROVE'])->assertOk();
    expect($visit->fresh()->check_out_time->format('H:i'))->toBe('09:55')->and(Visit::query()->count())->toBe(1);
});

function approvedReset($test): OutletChangeArchive
{
    $id = $test->actingAs($test->sales, 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'RESET_DETAIL', 'outlet_id' => $test->outlet->id, 'outlet_detail_id' => $test->point->id,
        'client_request_id' => (string) Str::uuid(), 'reason' => 'Salah pilih', 'payload' => [],
    ])->assertCreated()->json('data.id');
    $test->actingAs($test->admin, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'APPROVE'])->assertOk();

    return $test->outlet->changeArchives()->latest('id')->first();
}

function restoreArchive($test, OutletChangeArchive $archive): void
{
    $test->actingAs($test->admin, 'web');
    Livewire::test(ChangeArchivesRelationManager::class, ['ownerRecord' => $test->outlet, 'pageClass' => EditOutlet::class])->callTableAction('restore', $archive);
}

test('a reset is undone with its photos', function () {
    $gps = $this->point->latlong;
    $archive = approvedReset($this);
    expect($this->outlet->fresh()->poto_depan)->toBeNull();

    restoreArchive($this, $archive);

    expect($this->outlet->fresh()->poto_depan)->toBe('outlets/depan.jpg')->and($this->point->fresh()->latlong)->toBe($gps);
    Storage::disk('public')->assertExists('outlets/depan.jpg');
});

test('undoing a reset leaves what it did not clear, and can itself be undone', function () {
    $archive = approvedReset($this);
    $this->point->refresh()->forceFill(['latlong' => '-6.21,106.81'])->save();
    $this->outlet->refresh()->forceFill(['latlong' => '-6.21,106.81', 'nomer_tlp_outlet' => '0811'])->saveQuietly();

    restoreArchive($this, $archive);
    expect($this->outlet->fresh())->latlong->toBe('-6.200000,106.800000')->nomer_tlp_outlet->toBe('0811');

    restoreArchive($this, $this->outlet->changeArchives()->latest('id')->first());
    expect($this->outlet->fresh()->latlong)->toBe('-6.21,106.81');
});
