<?php

use App\Filament\Resources\Outlets\Pages\CreateOutlet;
use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Filament\Resources\Outlets\Pages\ViewOutlet;
use App\Filament\Resources\Outlets\RelationManagers\ChangeArchivesRelationManager;
use App\Filament\Resources\Outlets\RelationManagers\DetailsRelationManager;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Models\PlanVisit;
use App\Models\Role;
use App\Services\OutletRequests\OutletMaintenance;
use App\Services\OutletRequests\PlanFollowUp;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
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
    $this->superAdmin = $this->scopedUser([], OUTLET_ADMIN, Role::create([
        'name' => 'SUPER ADMIN', 'guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'all',
    ]));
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

test('a super admin edits every field of an outlet directly, and the change is recorded', function () {
    $single = $this->customer($this->a, ['kode_outlet' => 'ADM-5', 'limit' => 0, 'poto_depan' => 'outlet/lama.jpg', 'poto_kiri' => 'outlet/kiri.jpg']);
    $plan = PlanVisit::factory()->create([
        'user_id' => $this->adminA->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $single->id,
        'period_start' => now()->addWeek()->startOfWeek(),
        'period_end' => now()->addWeek()->endOfWeek(),
    ]);
    $this->actingAs($this->superAdmin);

    Livewire::test(EditOutlet::class, ['record' => $single->id])
        ->assertFormFieldIsEnabled('badanusaha_id')
        ->assertFormFieldIsEnabled('poto_ktp')
        ->assertDontSee('diubah melalui Pengajuan Outlet')
        ->fillForm(['latlong' => 'dekat pasar'])
        ->call('save')
        ->assertHasFormErrors(['latlong'])
        ->fillForm(['poto_depan' => []])
        ->fillForm([
            'nama_outlet' => 'Toko Betul',
            'alamat_outlet' => 'Jl. Betul',
            'distric' => 'D09',
            'latlong' => '-6.5,106.7',
            'nama_pemilik_outlet' => 'Bu Sari',
            'nomer_tlp_outlet' => '0813',
            'poto_depan' => UploadedFile::fake()->image('baru.jpg'),
            'region_id' => $this->b['reg']->id,
            'cluster_id' => $this->b['clus']->id,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $single->refresh();
    $point = $this->primaryPoint($single);
    $archive = $single->changeArchives()->sole();

    expect($single->only(['nama_outlet', 'nama_pemilik_outlet', 'nomer_tlp_outlet']))->toBe(['nama_outlet' => 'Toko Betul', 'nama_pemilik_outlet' => 'Bu Sari', 'nomer_tlp_outlet' => '0813'])
        ->and($single->poto_depan)->not->toBe('outlet/lama.jpg')
        ->and($single->poto_kiri)->toBe('outlet/kiri.jpg')
        ->and($point->only(['name', 'alamat_outlet', 'distric', 'latlong', 'cluster_id', 'poto_depan']))->toBe([
            'name' => 'Toko Betul', 'alamat_outlet' => 'Jl. Betul', 'distric' => 'D09', 'latlong' => '-6.5,106.7',
            'cluster_id' => $this->b['clus']->id, 'poto_depan' => $single->poto_depan,
        ])
        ->and($archive->actor_user_id)->toBe($this->superAdmin->id)
        ->and($archive->old_values['poto_depan'])->toBe('outlet/lama.jpg')
        ->and($plan->fresh()->review_reason)->toBe(PlanFollowUp::NO_ACTIVE_POINT);
});

test('a save by a super admin keeps what a sales sent while the form was open', function () {
    $single = $this->customer($this->a, ['kode_outlet' => 'ADM-6', 'limit' => 0, 'latlong' => null, 'poto_depan' => null]);
    $this->actingAs($this->superAdmin);

    $form = Livewire::test(EditOutlet::class, ['record' => $single->id]);
    $single->update(['latlong' => '-6.1,106.1', 'poto_depan' => 'outlet/sales.jpg']);

    $form->fillForm(['nama_pemilik_outlet' => 'Pak Joko'])->call('save')->assertHasNoFormErrors();
    $form->fillForm(['limit' => 500])->call('save')->assertHasNoFormErrors();

    expect($single->fresh()->only(['latlong', 'poto_depan', 'nama_pemilik_outlet', 'limit']))->toBe([
        'latlong' => '-6.1,106.1', 'poto_depan' => 'outlet/sales.jpg', 'nama_pemilik_outlet' => 'Pak Joko', 'limit' => 500,
    ]);
});

test('an old outlet without an address or photos and with a deleted cluster can still be saved', function (string $admin) {
    $single = $this->customer($this->a, ['kode_outlet' => 'ADM-7', 'alamat_outlet' => '', 'distric' => '', 'poto_depan' => 'kosong', 'video' => '-']);
    $this->a['clus']->delete();
    $this->actingAs($this->{$admin});

    Livewire::test(EditOutlet::class, ['record' => $single->id])
        ->assertSee('(sudah dihapus)')
        ->assertSchemaStateSet(['poto_depan' => null, 'video' => null])
        ->fillForm(['limit' => 700])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($single->fresh()->only(['limit', 'cluster_id', 'poto_depan']))->toBe(['limit' => 700, 'cluster_id' => $this->a['clus']->id, 'poto_depan' => 'kosong']);
})->with(['superAdmin', 'adminA']);

test('the form of an outlet with branches changes only its main store', function () {
    $this->actingAs($this->superAdmin);

    Livewire::test(EditOutlet::class, ['record' => $this->outlet->id])
        ->assertFormFieldIsEnabled('divisi_id')
        ->assertSee('milik toko utama')
        ->fillForm(['alamat_outlet' => 'Jl. Pusat Baru', 'limit' => 0])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->pointA->fresh()->alamat_outlet)->toBe('Jl. Pusat Baru')
        ->and($this->pointB->fresh()->alamat_outlet)->toBe('Jl. Titik');
});

test('a super admin changes a branch directly, an admin who approves nothing does not', function () {
    $this->pointB->update(['poto_depan' => 'kosong', 'poto_kiri' => 'outlet/kiri.jpg']);
    $points = fn () => Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $this->outlet, 'pageClass' => EditOutlet::class])->loadTable();

    $this->actingAs($this->adminAll);
    $points()->assertTableActionHidden('change', $this->pointB);

    $this->actingAs($this->superAdmin);
    $points()
        ->callTableAction('change', $this->pointB, data: ['latlong' => 'dekat pasar'])
        ->assertHasTableActionErrors(['latlong']);
    $points()
        ->callTableAction('change', $this->pointB, data: [
            'name' => 'Cabang Betul',
            'alamat_outlet' => 'Jl. Cabang Betul',
            'latlong' => '-6.4,106.4',
            'region_id' => $this->a['reg']->id,
            'cluster_id' => $this->a['clus']->id,
            'poto_kanan' => UploadedFile::fake()->image('kanan.jpg'),
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Perubahan disimpan');

    $branch = $this->pointB->fresh();
    $archive = OutletChangeArchive::query()->where('outlet_detail_id', $branch->id)->sole();

    expect($branch->only(['name', 'alamat_outlet', 'latlong', 'cluster_id', 'poto_depan', 'poto_kiri']))->toBe([
        'name' => 'Cabang Betul', 'alamat_outlet' => 'Jl. Cabang Betul', 'latlong' => '-6.4,106.4',
        'cluster_id' => $this->a['clus']->id, 'poto_depan' => 'kosong', 'poto_kiri' => 'outlet/kiri.jpg',
    ])
        ->and($branch->poto_kanan)->not->toBeNull()
        ->and($archive->actor_user_id)->toBe($this->superAdmin->id)
        ->and($this->outlet->fresh()->alamat_outlet)->toBe($this->pointA->fresh()->alamat_outlet)->not->toBe('Jl. Cabang Betul');
});

test('AR edits an outlet and its branches directly, but not out of their own area', function () {
    $ar = $this->scopedUser([$this->a, $this->b], [...OUTLET_ADMIN, 'Approve:OutletRequest']);
    $outside = $this->orgUnit('ADM_C', $this->a['bu'], $this->a['div']);
    $elsewhere = ['region_id' => $outside['reg']->id, 'cluster_id' => $outside['clus']->id];
    $this->actingAs($ar);

    Livewire::test(EditOutlet::class, ['record' => $this->outlet->id])
        ->assertDontSee('diubah melalui Pengajuan Outlet')
        ->fillForm(['alamat_outlet' => 'Jl. Dari AR', 'limit' => 0])
        ->call('save')
        ->assertHasNoFormErrors()
        ->fillForm($elsewhere)
        ->call('save')
        ->assertHasFormErrors(['cluster_id']);

    $points = fn () => Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $this->outlet, 'pageClass' => EditOutlet::class])->loadTable();
    $points()
        ->callTableAction('change', $this->pointB, data: ['alamat_outlet' => 'Jl. Cabang AR'])
        ->assertHasNoTableActionErrors();
    $points()
        ->callTableAction('change', $this->pointB, data: $elsewhere)
        ->assertHasTableActionErrors(['cluster_id']);

    expect($this->pointA->fresh()->only(['alamat_outlet', 'cluster_id']))->toBe(['alamat_outlet' => 'Jl. Dari AR', 'cluster_id' => $this->a['clus']->id])
        ->and($this->outlet->fresh()->cluster_id)->toBe($this->a['clus']->id)
        ->and($this->pointB->fresh()->only(['alamat_outlet', 'cluster_id']))->toBe(['alamat_outlet' => 'Jl. Cabang AR', 'cluster_id' => $this->b['clus']->id]);
});

test('a branch that changed while its form was open is not overwritten', function () {
    $this->actingAs($this->superAdmin);
    $form = Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $this->outlet, 'pageClass' => EditOutlet::class])
        ->loadTable()
        ->mountTableAction('change', $this->pointB);
    $this->pointB->update(['latlong' => '-6.8,106.8']);

    $form->setTableActionData(['alamat_outlet' => 'Jl. Telat'])->callMountedTableAction();

    expect($this->pointB->fresh()->only(['latlong', 'alamat_outlet']))->toBe(['latlong' => '-6.8,106.8', 'alamat_outlet' => 'Jl. Titik']);
});

test('a super admin does not need to change a single store in the points tab', function () {
    $single = $this->customer($this->a, ['kode_outlet' => 'ADM-8']);
    $this->actingAs($this->superAdmin);

    Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $single, 'pageClass' => EditOutlet::class])
        ->loadTable()
        ->assertTableActionHidden('change', $this->primaryPoint($single));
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
