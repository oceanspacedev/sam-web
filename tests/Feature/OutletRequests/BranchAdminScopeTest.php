<?php

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Filament\Exports\OutletExporter;
use App\Filament\Resources\Outlets\OutletResource;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Filament\Resources\Outlets\Pages\ViewOutlet;
use App\Filament\Resources\Outlets\RelationManagers\ChangeArchivesRelationManager;
use App\Filament\Resources\Outlets\RelationManagers\DetailsRelationManager;
use App\Filament\Resources\Outlets\RelationManagers\ObservationsRelationManager;
use App\Models\OutletObservation;
use App\Models\OutletRequest;
use App\Services\OutletRequests\OutletMaintenance;
use App\Support\VisitTargetSelectOptions;
use Filament\Actions\Exports\Models\Export;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

const BRANCH_ADMIN = [
    'ViewAny:Outlet', 'View:Outlet', 'Update:Outlet', 'Delete:Outlet', 'DeleteAny:Outlet', 'Restore:Outlet', 'Export:Outlet',
    'Reset:Outlet', 'ResetLocation:Outlet', 'ViewAny:OutletRequest',
];

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    Filament::setCurrentPanel('admin');

    $this->a = $this->orgUnit('PUSAT');
    $this->b = $this->orgUnit('CABANG', $this->a['bu'], $this->a['div']);
    $this->outlet = $this->customer($this->a, [
        'kode_outlet' => 'SJ001', 'nama_outlet' => 'Sejahtera', 'alamat_outlet' => 'Jl. Pusat 1', 'distric' => 'DIST-PUSAT',
        'latlong' => '-6.111111,106.111111', 'poto_depan' => 'pusat/depan.jpg', 'video' => 'pusat/video.mp4',
    ]);
    $this->pointA = $this->primaryPoint($this->outlet);
    $this->pointB = $this->point($this->outlet, $this->b, [
        'name' => 'Sejahtera Cabang', 'alamat_outlet' => 'Jl. Cabang 2', 'distric' => 'DIST-CABANG', 'latlong' => '-6.222222,106.222222',
        'radius' => 75, 'poto_depan' => 'cabang/depan.jpg', 'video' => 'cabang/video.mp4',
    ]);
    $this->adminB = $this->scopedUser([$this->b], BRANCH_ADMIN);
    $this->adminAll = $this->scopedUser([$this->a, $this->b], BRANCH_ADMIN);
});

test('a branch-only admin finds the master once and sees only the physical data of their point', function () {
    $this->actingAs($this->adminB);

    expect(OutletResource::getEloquentQuery()->pluck('outlets.id')->all())->toBe([$this->outlet->id])
        ->and(VisitTargetSelectOptions::searchOutlets('SJ001', $this->adminB))->toHaveKey($this->outlet->id);

    Livewire::test(ListOutlets::class)
        ->loadTable()
        ->assertCanSeeTableRecords([$this->outlet])
        ->assertTableColumnStateSet('distric', 'DIST-CABANG', $this->outlet)
        ->assertTableColumnStateSet('latlong', '-6.222222,106.222222', $this->outlet)
        ->assertTableColumnStateSet('poto_depan', 'cabang/depan.jpg', $this->outlet)
        ->assertTableColumnStateSet('video', 'cabang/video.mp4', $this->outlet)
        ->assertTableColumnStateSet('point_region', 'REG CABANG', $this->outlet)
        ->filterTable('region', ['businessEntity' => null, 'division' => null, 'region' => $this->a['reg']->id])
        ->assertCanNotSeeTableRecords([$this->outlet])
        ->filterTable('region', ['businessEntity' => null, 'division' => null, 'region' => $this->b['reg']->id])
        ->assertCanSeeTableRecords([$this->outlet]);

    Livewire::test(ViewOutlet::class, ['record' => $this->outlet->id])
        ->assertSee('Jl. Cabang 2')
        ->assertSee('DIST-CABANG')
        ->assertDontSee('Jl. Pusat 1')
        ->assertDontSee('DIST-PUSAT')
        ->assertDontSee('-6.111111,106.111111')
        ->assertDontSee('pusat/depan.jpg')
        ->assertActionHidden('edit')
        ->assertActionHidden('delete');

    $this->get(OutletResource::getUrl('edit', ['record' => $this->outlet]))->assertForbidden();
});

test('a branch-only admin does not see master archives that carry the primary point', function () {
    $single = $this->customer($this->a, ['kode_outlet' => 'SJ002', 'alamat_outlet' => 'Jl. Pusat Lama']);
    $masterArchive = app(OutletMaintenance::class)->reset($single, $this->primaryPoint($single), $this->adminAll, false);
    $this->point($single, $this->b);
    $this->actingAs($this->adminB);

    expect($masterArchive->outlet_detail_id)->toBeNull();

    Livewire::test(ChangeArchivesRelationManager::class, ['ownerRecord' => $single, 'pageClass' => ViewOutlet::class])
        ->loadTable()
        ->assertCanNotSeeTableRecords([$masterArchive])
        ->assertDontSee('Jl. Pusat Lama');
});

test('an export by a branch-only admin carries their point, even after the query is queued', function () {
    $this->actingAs($this->adminB);
    $query = EloquentSerializeFacade::unserialize(EloquentSerializeFacade::serialize(OutletResource::getEloquentQuery()));
    $export = new Export(['exporter' => OutletExporter::class, 'user_id' => $this->adminB->id, 'file_disk' => 'public', 'file_name' => 'outlets', 'total_rows' => 1]);
    $exporter = new OutletExporter($export, ['alamat_outlet' => 'Alamat', 'distric' => 'Distrik', 'point_name' => 'Gerai'], []);

    $record = $query->find([$this->outlet->id])->first();

    expect($record->details->pluck('id')->all())->toBe([$this->pointB->id])
        ->and($exporter($record))->toBe(['Jl. Cabang 2', 'DIST-CABANG', 'Sejahtera Cabang']);
});

test('an admin covering every point still sees the primary point, with a note that other points exist', function () {
    $this->actingAs($this->adminAll);

    Livewire::test(ViewOutlet::class, ['record' => $this->outlet->id])
        ->assertSee('Jl. Pusat 1')
        ->assertSee('Gerai lain ada di tab Titik / Gerai')
        ->assertActionVisible('edit');
});

test('the points tab shows the media of covered points and the notes tab their observations with the follow-up', function () {
    $requester = $this->requester([$this->a, $this->b]);
    $noteA = OutletObservation::query()->create(['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointA->id, 'user_id' => $requester->id, 'client_request_id' => (string) Str::uuid(), 'reason' => 'Tutup pusat']);
    $noteB = OutletObservation::query()->create(['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointB->id, 'user_id' => $requester->id, 'client_request_id' => (string) Str::uuid(), 'reason' => 'Rolling door tertutup', 'evidence' => ['bukti/tutup.jpg']]);
    $followUp = OutletRequest::query()->create([
        'type' => OutletRequestType::CloseDetail, 'status' => OutletRequestStatus::Pending, 'requested_by_id' => $requester->id,
        'client_request_id' => (string) Str::uuid(), 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointB->id,
        'observation_id' => $noteB->id, 'payload' => ['closure_type' => 'PERMANENT'],
    ]);
    $noteB->forceFill(['follow_up_request_id' => $followUp->id])->save();
    $this->actingAs($this->adminB);

    Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $this->outlet, 'pageClass' => ViewOutlet::class])
        ->assertCanSeeTableRecords([$this->pointB])
        ->assertCanNotSeeTableRecords([$this->pointA])
        ->assertTableColumnStateSet('poto_depan', 'cabang/depan.jpg', $this->pointB)
        ->assertTableColumnStateSet('video', 'cabang/video.mp4', $this->pointB);

    Livewire::test(ObservationsRelationManager::class, ['ownerRecord' => $this->outlet, 'pageClass' => ViewOutlet::class])
        ->assertCanSeeTableRecords([$noteB])
        ->assertCanNotSeeTableRecords([$noteA])
        ->assertTableColumnFormattedStateSet('followUpRequest.status', 'Tutup Titik · Menunggu Persetujuan', $noteB)
        ->assertSee('tutup.jpg');

    expect($this->pointB->fresh()->operational_status->value)->toBe('ACTIVE');
});
