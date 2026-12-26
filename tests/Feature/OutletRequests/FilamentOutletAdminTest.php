<?php

use App\Filament\Resources\Outlets\Pages\CreateOutlet;
use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Filament\Resources\Outlets\Pages\ViewOutlet;
use App\Filament\Resources\Outlets\RelationManagers\ChangeArchivesRelationManager;
use App\Filament\Resources\Outlets\RelationManagers\DetailsRelationManager;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Services\OutletRequests\OutletMaintenance;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

const OUTLET_ADMIN = [
    'ViewAny:Outlet', 'View:Outlet', 'Create:Outlet', 'Update:Outlet', 'Delete:Outlet', 'DeleteAny:Outlet',
    'Reset:Outlet', 'ResetLocation:Outlet',
];

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    Filament::setCurrentPanel('admin');

    $this->a = $this->orgUnit('ADM_A');
    $this->b = $this->orgUnit('ADM_B', $this->a['bu'], $this->a['div']);
    $this->outlet = $this->customer($this->a, ['kode_outlet' => 'ADM-1']);
    $this->pointA = $this->primaryPoint($this->outlet);
    $this->pointB = $this->point($this->outlet, $this->b, ['name' => 'Cabang B']);
    $this->adminA = $this->scopedUser([$this->a], OUTLET_ADMIN);
    $this->adminAll = $this->scopedUser([$this->a, $this->b], OUTLET_ADMIN);
});

test('an admin who does not cover every point cannot delete the master from SAM Web', function () {
    $this->actingAs($this->adminA);

    Livewire::test(ViewOutlet::class, ['record' => $this->outlet->id])->assertActionHidden('delete');
    Livewire::test(ListOutlets::class)->callTableBulkAction('delete', [$this->outlet]);

    expect($this->outlet->fresh()->trashed())->toBeFalse();

    $this->actingAs($this->adminAll);

    Livewire::test(ViewOutlet::class, ['record' => $this->outlet->id])->assertActionVisible('delete');
    Livewire::test(ListOutlets::class)->callTableBulkAction('delete', [$this->outlet]);

    expect($this->outlet->fresh()->trashed())->toBeTrue();
});

test('a reset from SAM Web clears only a point the admin covers and never guesses between several', function () {
    $this->actingAs($this->adminA);

    Livewire::test(ViewOutlet::class, ['record' => $this->outlet->id])
        ->callAction('resetLocation')
        ->assertHasNoActionErrors();

    expect($this->pointA->fresh()->latlong)->toBeNull()
        ->and($this->pointB->fresh()->latlong)->toBe('-6.300000,106.900000')
        ->and($this->outlet->fresh()->latlong)->toBeNull();

    $this->actingAs($this->adminAll);
    $this->outlet->forceFill(['last_reset_at' => null, 'reset_count_yearly' => 0])->save();

    Livewire::test(ViewOutlet::class, ['record' => $this->outlet->id])
        ->callAction('resetLocation', data: ['outlet_detail_id' => null])
        ->assertHasActionErrors(['outlet_detail_id' => 'required']);

    Livewire::test(ListOutlets::class)
        ->callTableBulkAction('resetLocation', [$this->outlet])
        ->assertNotified('1 outlet dilewati');

    expect($this->pointB->fresh()->latlong)->toBe('-6.300000,106.900000');

    Livewire::test(ViewOutlet::class, ['record' => $this->outlet->id])
        ->callAction('resetLocation', data: ['outlet_detail_id' => $this->pointB->id])
        ->assertHasNoActionErrors();

    expect($this->pointB->fresh()->latlong)->toBeNull()
        ->and(OutletChangeArchive::query()->where('outlet_detail_id', $this->pointB->id)->exists())->toBeTrue();
});

test('a master archive is restored from SAM Web only by an admin who covers every point', function () {
    $single = $this->customer($this->a, ['kode_outlet' => 'ADM-2', 'alamat_outlet' => 'Jl. Lama']);
    $archive = app(OutletMaintenance::class)->reset($single, $this->primaryPoint($single), $this->adminAll, false);
    $branch = $this->point($single, $this->b);

    expect($archive->outlet_detail_id)->toBeNull();

    $this->actingAs($this->adminA);

    Livewire::test(ChangeArchivesRelationManager::class, ['ownerRecord' => $single, 'pageClass' => ViewOutlet::class])
        ->loadTable()
        ->assertCanSeeTableRecords([$archive])
        ->callTableAction('restore', $archive)
        ->assertNotified('Keputusan ditolak sistem');

    expect($archive->fresh()->restored_at)->toBeNull()
        ->and($single->fresh()->alamat_outlet)->toBe('-');

    $single->forceFill(['last_reset_at' => null])->save();
    $branchArchive = app(OutletMaintenance::class)->reset($single->fresh(), $branch, $this->adminAll, true);

    Livewire::test(ChangeArchivesRelationManager::class, ['ownerRecord' => $single, 'pageClass' => ViewOutlet::class])
        ->loadTable()
        ->assertCanNotSeeTableRecords([$branchArchive]);

    $this->actingAs($this->adminAll);

    Livewire::test(ChangeArchivesRelationManager::class, ['ownerRecord' => $single, 'pageClass' => ViewOutlet::class])
        ->loadTable()
        ->callTableAction('restore', $archive);

    expect($archive->fresh()->restored_at)->not->toBeNull()
        ->and($single->fresh()->alamat_outlet)->toBe('Jl. Lama');
});

test('the points tab lists only points the admin covers', function () {
    $this->actingAs($this->adminA);

    Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $this->outlet, 'pageClass' => ViewOutlet::class])
        ->assertCanSeeTableRecords([$this->pointA])
        ->assertCanNotSeeTableRecords([$this->pointB]);
});

test('the edit form saves code, status, limit and radius; physical data waits for a request', function () {
    $single = $this->customer($this->a, ['kode_outlet' => 'ADM-3', 'alamat_outlet' => 'Jl. Tetap', 'limit' => 1000]);
    $this->customer($this->a, ['kode_outlet' => 'TAKEN-9'])->delete();
    $this->actingAs($this->adminA);

    Livewire::test(EditOutlet::class, ['record' => $single->id])
        ->fillForm(['kode_outlet' => 'taken-9 '])
        ->call('save')
        ->assertHasFormErrors(['kode_outlet']);

    Livewire::test(EditOutlet::class, ['record' => $single->id])
        ->assertFormFieldIsDisabled('alamat_outlet')
        ->assertFormFieldIsDisabled('cluster_id')
        ->fillForm(['kode_outlet' => 'ADM-3B', 'status_outlet' => 'UNPRODUCTIVE', 'alamat_outlet' => 'Jl. Baru', 'limit' => 9999, 'radius' => -1])
        ->call('save')
        ->assertHasFormErrors(['radius'])
        ->fillForm(['radius' => 250])
        ->call('save')
        ->assertHasNoFormErrors();

    $single->refresh();

    expect($single->kode_outlet)->toBe('ADM-3B')
        ->and($single->status_outlet)->toBe('UNPRODUCTIVE')
        ->and($single->alamat_outlet)->toBe('Jl. Tetap')
        ->and($single->limit)->toBe(9999)
        ->and($this->primaryPoint($single)->radius)->toBe(250)
        ->and($single->changeArchives()->where('action', OutletChangeArchive::ACTION_UPDATE)->count())->toBe(2);
});

test('the edit form shows 100 meter without a radius and keeps 0 as no limit', function (?int $stored, int $shown) {
    $single = $this->customer($this->a, ['kode_outlet' => 'ADM-4', 'limit' => 0]);
    DB::table('outlet_details')->where('outlet_id', $single->id)->update(['radius' => $stored]);
    $this->actingAs($this->adminA);

    Livewire::test(EditOutlet::class, ['record' => $single->id])
        ->assertSchemaStateSet(['radius' => $shown])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(DB::table('outlet_details')->where('outlet_id', $single->id)->value('radius'))->toBe($shown);
})->with(['empty' => [null, 100], 'zero' => [0, 0], 'negative in an old row' => [-2, 0]]);

test('with several points the radius is set per point, by an admin who covers them all', function () {
    $this->actingAs($this->adminAll);
    Livewire::test(EditOutlet::class, ['record' => $this->outlet->id])->assertFormFieldIsHidden('radius');

    $points = fn () => Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $this->outlet, 'pageClass' => EditOutlet::class])->loadTable();
    $points()
        ->callTableAction('radius', $this->pointB, data: ['radius' => -1])
        ->assertHasTableActionErrors(['radius']);
    $points()
        ->callTableAction('radius', $this->pointB, data: ['radius' => 0])
        ->assertHasNoTableActionErrors()
        ->assertTableColumnFormattedStateSet('radius', 'Bebas', $this->pointB);

    expect($this->pointB->fresh()->radius)->toBe(0)
        ->and($this->pointA->fresh()->radius)->toBe(100)
        ->and(OutletChangeArchive::query()->where('outlet_detail_id', $this->pointB->id)->sole()->actor_user_id)->toBe($this->adminAll->id);

    $this->actingAs($this->adminA);
    $points()->assertTableActionHidden('radius', $this->pointA);
});

test('an admin-entered master needs a free code and an organization the admin covers', function () {
    $other = $this->orgUnit('ADM_X');
    $this->actingAs($this->adminA);
    $form = [
        'nama_outlet' => 'Toko Admin',
        'distric' => 'D01',
        'alamat_outlet' => 'Jl. Admin',
        'badanusaha_id' => $this->a['bu']->id,
        'divisi_id' => $this->a['div']->id,
        'region_id' => $this->a['reg']->id,
        'cluster_id' => $this->a['clus']->id,
        'status_outlet' => 'MAINTAIN',
        'limit' => 0,
        'radius' => 100,
    ];

    Livewire::test(CreateOutlet::class)
        ->fillForm([...$form, 'kode_outlet' => 'adm-1'])
        ->call('create')
        ->assertHasFormErrors(['kode_outlet']);

    Livewire::test(CreateOutlet::class)
        ->fillForm([...$form, 'kode_outlet' => 'ADM-NEW', 'badanusaha_id' => $other['bu']->id, 'divisi_id' => $other['div']->id, 'region_id' => $other['reg']->id, 'cluster_id' => $other['clus']->id])
        ->call('create')
        ->assertHasFormErrors();

    Livewire::test(CreateOutlet::class)
        ->fillForm([...$form, 'kode_outlet' => 'ADM-NEW'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Outlet::query()->where('kode_outlet', 'ADM-NEW')->sole()->details()->count())->toBe(1);
});

test('the legacy review filter shows scoped branches and explains each conflict once', function () {
    $this->actingAs($this->adminA);
    $branch = $this->customer($this->a, ['kode_outlet' => 'ADM-1-CB1', 'legacy_review' => 'BRANCH_CODE']);
    $outside = $this->customer($this->b, ['kode_outlet' => 'ADM-1-CB2', 'legacy_review' => 'BRANCH_CODE']);
    DB::table('outlet_branch_merges')->insert([
        'legacy_outlet_id' => $branch->id,
        'legacy_kode_outlet' => $branch->kode_outlet,
        'base_code' => 'ADM-1',
        'status' => 'CONFLICT',
        'reason' => 'OPEN_REQUEST,LIMIT_CONFLICT,PLAN_KEY,PLAN_WEEK',
    ]);

    Livewire::test(ListOutlets::class)
        ->loadTable()
        ->filterTable('legacy_review', 'BRANCH_CODE')
        ->assertCanSeeTableRecords([$branch])
        ->assertCanNotSeeTableRecords([$this->outlet, $outside]);

    Livewire::test(ViewOutlet::class, ['record' => $branch->id])
        ->assertSee('Cabang belum digabung')
        ->assertSee('Masih ada pengajuan terbuka · Limit berbeda · Rencana cabang sudah terealisasi, rencana induk belum')
        ->assertDontSee('OPEN_REQUEST');
});
