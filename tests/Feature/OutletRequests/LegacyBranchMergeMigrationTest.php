<?php

use App\Exceptions\Api\OutletRequestRuleException;
use App\Http\Middleware\RateLimitUploads;
use App\Imports\OutletImport;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Models\User;
use App\Services\OutletRequests\OutletWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Row;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

function branchMergeMigration(): object
{
    return require database_path('migrations/2026_12_22_000000_merge_legacy_branch_codes_into_points.php');
}

function branchMergeVisit(int $outletId, int $userId, array $attributes = []): int
{
    return DB::table('visits')->insertGetId([
        'tanggal_visit' => '2026-11-03 09:00:00',
        'user_id' => $userId,
        'tipe_visit' => 'EXTRACALL',
        'visitable_type' => Outlet::class,
        'visitable_id' => $outletId,
        'created_at' => '2026-11-03 09:00:00',
        'updated_at' => '2026-11-03 09:00:00',
        ...$attributes,
    ]);
}

function branchMergePlan(int $outletId, int $userId, string $periodStart, array $attributes = []): int
{
    $start = Carbon::parse($periodStart);

    return DB::table('plan_visits')->insertGetId([
        'user_id' => $userId,
        'tanggal_visit' => $start->toDateTimeString(),
        'schedule_scope' => 'daily',
        'period_start' => $start->toDateString(),
        'period_end' => $start->toDateString(),
        'schedule_week' => $start->weekOfYear,
        'schedule_year' => $start->year,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outletId,
        'created_at' => '2026-11-01 08:00:00',
        'updated_at' => '2026-11-01 08:00:00',
        ...$attributes,
    ]);
}

function branchMergeRegister(array $unit, int $userId, array $attributes = []): int
{
    return DB::table('registers')->insertGetId([
        'nama_outlet' => 'Toko Daftar',
        'alamat_outlet' => 'Jl. Daftar',
        'nama_pemilik_outlet' => 'Pak Budi',
        'nomer_tlp_outlet' => '0812',
        'ktp_outlet' => '3201000000000001',
        'distric' => 'D01',
        'latlong' => '-6.2,106.8',
        'oppo' => 0, 'vivo' => 0, 'samsung' => 0, 'xiaomi' => 0, 'realme' => 0, 'fl' => 0,
        'poto_shop_sign' => 'register/sign.jpg',
        'poto_depan' => 'register/front.jpg',
        'poto_kiri' => 'register/left.jpg',
        'poto_kanan' => 'register/right.jpg',
        'poto_ktp' => 'register/ktp.jpg',
        'video' => 'register/video.mp4',
        'tm_id' => $userId,
        'created_by_id' => $userId,
        'type' => 'NOO',
        'status' => 'APPROVED',
        'badanusaha_id' => $unit['bu']->id,
        'divisi_id' => $unit['div']->id,
        'region_id' => $unit['reg']->id,
        'cluster_id' => $unit['clus']->id,
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

function branchMergeState(): array
{
    return collect(['outlets', 'outlet_details', 'visits', 'plan_visits', 'registers', 'outlet_change_archives', 'visits_archives', 'plan_visits_archives', 'outlet_observations'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

function branchMergeRow(int $legacyOutletId): ?object
{
    return DB::table('outlet_branch_merges')->where('legacy_outlet_id', $legacyOutletId)->first();
}

test('every safe branch becomes a point of its base master with its physical data, and the master keeps its primary point', function () {
    $unit = $this->orgUnit('BM');
    $far = $this->orgUnit('BM_FAR', $unit['bu'], $unit['div']);
    $base = $this->customer($unit, ['kode_outlet' => 'SJ100', 'nama_outlet' => 'Toko Pusat', 'nama_pemilik_outlet' => 'Pak Budi', 'limit' => 5000000]);
    $basePoint = $this->primaryPoint($base);
    $cb1 = $this->customer($far, [
        'kode_outlet' => 'SJ100-CB1',
        'nama_outlet' => 'Toko Cabang Pasar',
        'alamat_outlet' => 'Jl. Pasar 9',
        'latlong' => '-6.310000,106.910000',
        'radius' => 40,
        'poto_depan' => 'outlets/cb1-depan.jpg',
        'video' => 'outlets/cb1.mp4',
        'nama_pemilik_outlet' => ' pak  budi ',
        'limit' => 5000000,
    ]);
    $cb1Point = $this->primaryPoint($cb1);
    $cb2 = $this->customer($unit, ['kode_outlet' => ' sj100-cb2 ', 'nama_outlet' => 'Toko Cabang Dua']);
    $cb2Point = $this->primaryPoint($cb2);
    $masterBefore = (array) DB::table('outlets')->where('id', $base->id)->first();
    $cb1PointBefore = $cb1Point->only(['name', 'alamat_outlet', 'latlong', 'radius', 'poto_depan', 'video', 'region_id', 'cluster_id', 'distric', 'source_register_id', 'version']);

    branchMergeMigration()->up();

    $master = Outlet::query()->with('primaryDetail')->findOrFail($base->id);
    expect($master->details->pluck('id')->all())->toBe([$basePoint->id, $cb1Point->id, $cb2Point->id])
        ->and($master->primaryDetail->id)->toBe($basePoint->id)
        ->and((array) DB::table('outlets')->where('id', $base->id)->first())->toBe($masterBefore)
        ->and(OutletDetail::query()->findOrFail($cb1Point->id)->only(array_keys($cb1PointBefore)))->toBe($cb1PointBefore)
        ->and(OutletDetail::query()->findOrFail($cb1Point->id)->region_id)->toBe($far['reg']->id);

    foreach ([$cb1->id => [$cb1Point->id, 'SJ100-CB1'], $cb2->id => [$cb2Point->id, ' sj100-cb2 ']] as $legacyId => [$pointId, $kode]) {
        $archived = Outlet::withTrashed()->findOrFail($legacyId);
        $mapping = branchMergeRow($legacyId);

        expect(Outlet::query()->find($legacyId))->toBeNull()
            ->and($archived->kode_outlet)->toBe($kode)
            ->and($archived->legacy_review)->toBe(Outlet::BRANCH_MERGED)
            ->and($archived->restore())->toBeFalse()
            ->and($archived->fresh()->trashed())->toBeTrue()
            ->and($mapping->status)->toBe('MERGED')
            ->and((int) $mapping->master_outlet_id)->toBe($base->id)
            ->and((int) $mapping->outlet_detail_id)->toBe($pointId)
            ->and($mapping->base_code)->toBe('SJ100');
    }

    expect(Outlet::findByCode($unit['div']->id, 'SJ100-CB1'))->toBeNull()
        ->and(Outlet::findByCode($unit['div']->id, 'sj100')?->id)->toBe($base->id);
});

test('a branch point older than the master primary is copied, so the master keeps its primary and the original stays archived', function () {
    $unit = $this->orgUnit('BMR');
    $sales = User::factory()->create();
    $cb1 = $this->customer($unit, ['kode_outlet' => 'RV100-CB1', 'alamat_outlet' => 'Jl. Cabang', 'latlong' => '-6.4,107.0']);
    $original = $this->primaryPoint($cb1);
    $base = $this->customer($unit, ['kode_outlet' => 'RV100']);
    $basePoint = $this->primaryPoint($base);
    $atOriginal = branchMergeVisit($cb1->id, $sales->id, ['outlet_detail_id' => $original->id, 'outlet_detail_snapshot' => json_encode(['id' => $original->id, 'name' => $original->name])]);
    $unknown = branchMergeVisit($cb1->id, $sales->id);
    $before = branchMergeState();

    branchMergeMigration()->up();

    $mapping = branchMergeRow($cb1->id);
    $copy = OutletDetail::query()->findOrFail($mapping->outlet_detail_id);
    $master = Outlet::query()->with('primaryDetail')->findOrFail($base->id);

    expect($master->primaryDetail->id)->toBe($basePoint->id)
        ->and($master->details->pluck('id')->all())->toBe([$basePoint->id, $copy->id])
        ->and($copy->id)->toBeGreaterThan($basePoint->id)
        ->and((int) $mapping->legacy_detail_id)->toBe($original->id)
        ->and(collect($copy->getAttributes())->except(['id', 'outlet_id'])->all())
        ->toBe(collect($original->fresh()->getAttributes())->except(['id', 'outlet_id'])->all())
        ->and($original->fresh()->outlet_id)->toBe($cb1->id)
        ->and(DB::table('visits')->whereIn('id', [$atOriginal, $unknown])->pluck('outlet_detail_id')->unique()->all())->toBe([$copy->id])
        ->and(json_decode(DB::table('visits')->where('id', $atOriginal)->value('outlet_detail_snapshot'), true)['id'])->toBe($original->id);

    branchMergeMigration()->down();

    expect(branchMergeState())->toBe($before)
        ->and(OutletDetail::query()->find($copy->id))->toBeNull();
});

test('visits, plans and registers follow the master without losing history or touching prospects', function () {
    $unit = $this->orgUnit('BMH');
    $sales = User::factory()->create();
    $base = $this->customer($unit, ['kode_outlet' => 'HS100']);
    $cb1 = $this->customer($unit, ['kode_outlet' => 'HS100-CB1']);
    $cb1Point = $this->primaryPoint($cb1);
    $prospect = branchMergeRegister($unit, $sales->id, ['id' => $cb1->id, 'type' => 'LEAD', 'status' => 'PENDING']);
    $branchRegister = branchMergeRegister($unit, $sales->id);
    DB::table('outlets')->where('id', $cb1->id)->update(['register_id' => $branchRegister]);
    DB::table('outlet_details')->where('id', $cb1Point->id)->update(['source_register_id' => $branchRegister]);
    $matched = branchMergeRegister($unit, $sales->id, ['status' => 'PENDING', 'matched_outlet_id' => $cb1->id, 'match_result' => 'EXISTING']);

    $snapshot = json_encode(['id' => $cb1Point->id, 'name' => 'Titik saat check-in', 'region' => ['id' => 1, 'name' => 'Lama']]);
    $oldVisit = branchMergeVisit($cb1->id, $sales->id);
    $recorded = branchMergeVisit($cb1->id, $sales->id, ['outlet_detail_id' => $cb1Point->id, 'outlet_detail_snapshot' => $snapshot]);
    $deletedVisit = branchMergeVisit($cb1->id, $sales->id, ['deleted_at' => '2026-11-04 10:00:00']);
    $pointGone = branchMergeVisit($cb1->id, $sales->id, ['outlet_detail_snapshot' => json_encode(['id' => 999999, 'name' => 'Titik dihapus'])]);
    $baseVisit = branchMergeVisit($base->id, $sales->id);
    $prospectVisit = branchMergeVisit($prospect, $sales->id, ['visitable_type' => Register::class]);
    $activePlan = branchMergePlan($cb1->id, $sales->id, '2026-11-10', ['realized_visit_id' => $oldVisit]);
    $deletedPlan = branchMergePlan($cb1->id, $sales->id, '2026-11-17', ['deleted_at' => '2026-11-12 10:00:00']);
    $prospectPlan = branchMergePlan($prospect, $sales->id, '2026-11-24', ['visitable_type' => Register::class]);
    $archive = DB::table('outlet_change_archives')->insertGetId([
        'outlet_id' => $cb1->id, 'outlet_detail_id' => $cb1Point->id, 'kode_outlet' => 'HS100-CB1', 'action' => 'update',
        'old_values' => json_encode(['alamat_outlet' => 'Jl. Lama']), 'new_values' => json_encode(['alamat_outlet' => 'Jl. Baru']),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $archivedTarget = ['visitable_type' => Outlet::class, 'visitable_id' => $cb1->id, 'user_id' => $sales->id, 'tanggal_visit' => now()];
    $archivedVisit = DB::table('visits_archives')->insertGetId($archivedTarget + ['tipe_visit' => 'EXTRACALL']);
    $archivedPlan = DB::table('plan_visits_archives')->insertGetId($archivedTarget);
    $oldChange = DB::table('outlet_change_archives')->insertGetId(['outlet_id' => $cb1->id, 'action' => 'update', 'old_values' => '{}']);
    $before = branchMergeState();
    $prospectRows = [
        DB::table('visits')->where('id', $prospectVisit)->first(),
        DB::table('plan_visits')->where('id', $prospectPlan)->first(),
    ];

    branchMergeMigration()->up();

    $visits = DB::table('visits')->orderBy('id')->get()->keyBy('id');
    expect(collect([$oldVisit, $recorded, $deletedVisit])->map(fn (int $id) => (int) $visits[$id]->visitable_id)->unique()->all())->toBe([$base->id])
        ->and((int) $visits[$oldVisit]->outlet_detail_id)->toBe($cb1Point->id)
        ->and(json_decode($visits[$oldVisit]->outlet_detail_snapshot, true))->toMatchArray([
            'id' => $cb1Point->id, 'name' => $cb1Point->name, 'cluster_id' => $cb1Point->cluster_id, 'source' => 'LEGACY_BRANCH',
        ])
        ->and((int) $visits[$recorded]->outlet_detail_id)->toBe($cb1Point->id)
        ->and(json_decode($visits[$recorded]->outlet_detail_snapshot, true))->toBe(json_decode($snapshot, true))
        ->and($visits[$deletedVisit]->deleted_at)->toBe('2026-11-04 10:00:00')
        ->and((int) $visits[$pointGone]->visitable_id)->toBe($base->id)
        ->and($visits[$pointGone]->outlet_detail_id)->toBeNull()
        ->and($visits[$baseVisit]->outlet_detail_id)->toBeNull()
        ->and(DB::table('plan_visits')->whereIn('id', [$activePlan, $deletedPlan])->pluck('visitable_id')->unique()->all())->toBe([$base->id])
        ->and(DB::table('plan_visits')->where('id', $activePlan)->value('realized_visit_id'))->toBe($oldVisit)
        ->and(DB::table('plan_visits')->where('id', $deletedPlan)->value('deleted_at'))->toBe('2026-11-12 10:00:00')
        ->and([DB::table('visits')->where('id', $prospectVisit)->first(), DB::table('plan_visits')->where('id', $prospectPlan)->first()])->toEqual($prospectRows)
        ->and(DB::table('outlet_change_archives')->where('id', $archive)->value('outlet_id'))->toBe($base->id)
        ->and(DB::table('outlet_change_archives')->where('id', $oldChange)->value('outlet_detail_id'))->toBe($cb1Point->id)
        ->and(DB::table('visits_archives')->where('id', $archivedVisit)->value('visitable_id'))->toBe($base->id)
        ->and(DB::table('plan_visits_archives')->where('id', $archivedPlan)->value('visitable_id'))->toBe($base->id)
        ->and(DB::table('registers')->where('id', $matched)->value('matched_outlet_id'))->toBe($base->id)
        ->and(Outlet::withTrashed()->findOrFail($cb1->id)->register_id)->toBe($branchRegister)
        ->and(OutletDetail::query()->findOrFail($cb1Point->id)->source_register_id)->toBe($branchRegister)
        ->and(Register::query()->findOrFail($branchRegister)->linkedOutletId())->toBe($base->id);

    branchMergeMigration()->down();
    expect(branchMergeState())->toBe($before);
});

test('the merge converges on retry, rolls back exactly, and merges again', function () {
    $this->freezeTime();
    $unit = $this->orgUnit('BMI');
    $sales = User::factory()->create();
    $base = $this->customer($unit, ['kode_outlet' => 'ID100']);
    $cb1 = $this->customer($unit, ['kode_outlet' => 'ID100-CB1', 'legacy_review' => 'BRANCH_CODE']);
    $cb2 = $this->customer($unit, ['kode_outlet' => 'ID100-CB2']);
    branchMergeVisit($cb1->id, $sales->id);
    branchMergePlan($cb1->id, $sales->id, '2026-11-10');
    branchMergeVisit($cb2->id, $sales->id, ['tanggal_visit' => '2026-11-18 09:00:00']);
    $openRequest = OutletRequest::query()->create([
        'type' => 'UPDATE_DETAIL', 'status' => 'PENDING', 'requested_by_id' => $sales->id, 'client_request_id' => (string) str()->uuid(),
        'outlet_id' => $cb2->id, 'divisi_id' => $unit['div']->id,
    ]);
    $migration = branchMergeMigration();
    $before = branchMergeState();

    $migration->up();
    expect(branchMergeRow($cb1->id)->status)->toBe('MERGED')
        ->and(branchMergeRow($cb2->id)->status)->toBe('CONFLICT')
        ->and(branchMergeRow($cb2->id)->reason)->toBe('OPEN_REQUEST');

    $openRequest->forceFill(['status' => 'APPROVED'])->save();
    $migration->up();
    $merged = branchMergeState();
    $mappings = DB::table('outlet_branch_merges')->orderBy('id')->get();
    $refs = DB::table('outlet_branch_merge_refs')->orderBy('id')->get();

    $migration->up();
    expect(branchMergeState())->toBe($merged)
        ->and(DB::table('outlet_branch_merges')->orderBy('id')->get())->toEqual($mappings)
        ->and(DB::table('outlet_branch_merge_refs')->orderBy('id')->get())->toEqual($refs)
        ->and($mappings->pluck('status', 'legacy_outlet_id')->all())->toBe([$cb1->id => 'MERGED', $cb2->id => 'MERGED'])
        ->and(Outlet::query()->find($cb1->id))->toBeNull()
        ->and(Outlet::query()->findOrFail($base->id)->details()->count())->toBe(3);

    $migration->down();
    expect(branchMergeState())->toBe($before)
        ->and(Schema::hasTable('outlet_branch_merges'))->toBeFalse()
        ->and(Schema::hasTable('outlet_branch_merge_refs'))->toBeFalse()
        ->and(Outlet::withTrashed()->findOrFail($cb1->id)->legacy_review)->toBe('BRANCH_CODE');

    $migration->up();
    expect(branchMergeState())->toBe($merged);
});

test('a plan already absorbed by a NOO conversion does not occupy another active week', function () {
    $unit = $this->orgUnit('BMS');
    $sales = User::factory()->create();
    $master = $this->customer($unit, ['kode_outlet' => 'PLAN']);
    $branch = $this->customer($unit, ['kode_outlet' => 'PLAN-CB1']);
    $active = branchMergePlan($master->id, $sales->id, '2026-11-10');
    $old = branchMergePlan($branch->id, $sales->id, '2026-11-11', [
        'merged_at' => now(),
        'merged_into_plan_id' => $active,
    ]);

    branchMergeMigration()->up();

    expect(branchMergeRow($branch->id)->status)->toBe('MERGED')
        ->and(DB::table('plan_visits')->find($old)->visitable_id)->toBe($master->id)
        ->and(DB::table('plan_visits')->find($old)->merged_into_plan_id)->toBe($active);
});

test('the code makes a branch, also when its owner, phone and KTP differ from the master, and both keep their own', function () {
    $unit = $this->orgUnit('BMO');
    $sales = User::factory()->create();
    $create = fn (string $code, string $owner, string $phone, string $ktp): Outlet => $this->customer($unit, [
        'kode_outlet' => $code,
        'nama_pemilik_outlet' => $owner,
        'nomer_tlp_outlet' => $phone,
        'register_id' => branchMergeRegister($unit, $sales->id, ['nama_pemilik_outlet' => $owner, 'ktp_outlet' => $ktp]),
    ]);
    $base = $create('OW100', 'Pak Budi', '081234567890', '3201000000000001');
    $legacy = $create('OW100-CB1', 'Bu Sari', '089900001111', '3201000000000002');
    $owner = fn (Outlet $outlet): array => Outlet::withTrashed()->findOrFail($outlet->id)->only(['nama_pemilik_outlet', 'nomer_tlp_outlet', 'register_id']);
    $before = [$owner($base), $owner($legacy)];

    branchMergeMigration()->up();

    expect(branchMergeRow($legacy->id)->status)->toBe('MERGED')
        ->and([$owner($base), $owner($legacy)])->toBe($before);
});

test('a limit of 0 or 1 is no limit, so the master keeps its own', function () {
    $unit = $this->orgUnit('BML');
    $base = $this->customer($unit, ['kode_outlet' => 'LM100', 'limit' => 0]);
    $legacy = $this->customer($unit, ['kode_outlet' => 'LM100-CB1', 'limit' => 1]);
    $credit = $this->customer($unit, ['kode_outlet' => 'LM100-CB2', 'limit' => 5000000]);

    branchMergeMigration()->up();

    expect(branchMergeRow($legacy->id)->status)->toBe('MERGED')
        ->and(branchMergeRow($credit->id)->reason)->toBe('LIMIT_CONFLICT')
        ->and($base->fresh()->limit)->toBe(0);
});

test('plans and planned visits of finished weeks all follow the master, and a plan with the same date is absorbed', function () {
    $this->travelTo('2026-12-22 09:00:00');
    $unit = $this->orgUnit('BMP');
    $sales = User::factory()->create();
    $base = $this->customer($unit, ['kode_outlet' => 'PL100']);
    $legacy = $this->customer($unit, ['kode_outlet' => 'PL100-CB1']);
    $baseVisit = branchMergeVisit($base->id, $sales->id, ['tipe_visit' => 'PLANNED', 'tanggal_visit' => '2026-07-06 09:00:00']);
    $legacyVisit = branchMergeVisit($legacy->id, $sales->id, ['tipe_visit' => 'PLANNED', 'tanggal_visit' => '2026-07-08 09:00:00']);
    branchMergePlan($base->id, $sales->id, '2026-07-06', ['schedule_scope' => 'weekly', 'realized_at' => '2026-07-06 09:00:00', 'realized_visit_id' => $baseVisit]);
    $sameWeek = branchMergePlan($legacy->id, $sales->id, '2026-07-08', ['realized_at' => '2026-07-08 09:00:00', 'realized_visit_id' => $legacyVisit]);
    $twin = branchMergePlan($base->id, $sales->id, '2026-06-07');
    $sameDate = branchMergePlan($legacy->id, $sales->id, '2026-06-07');
    $before = branchMergeState();

    branchMergeMigration()->up();

    $plans = DB::table('plan_visits')->get()->keyBy('id');
    expect(branchMergeRow($legacy->id)->status)->toBe('MERGED')
        ->and((int) $plans[$sameWeek]->visitable_id)->toBe($base->id)
        ->and($plans[$sameWeek]->merged_at)->toBeNull()
        ->and((int) DB::table('visits')->where('id', $legacyVisit)->value('visitable_id'))->toBe($base->id)
        ->and((int) $plans[$sameDate]->visitable_id)->toBe($legacy->id)
        ->and((int) $plans[$sameDate]->merged_into_plan_id)->toBe($twin)
        ->and($plans[$sameDate]->review_reason)->toContain('PL100-CB1 digabung ke PL100');

    branchMergeMigration()->down();
    expect(branchMergeState())->toBe($before);
});

test('this week an outlet keeps one plan, the one of the master', function () {
    $this->travelTo('2026-11-10 09:00:00');
    $unit = $this->orgUnit('BMW');
    $sales = User::factory()->create();
    $base = $this->customer($unit, ['kode_outlet' => 'WK100']);
    $legacy = $this->customer($unit, ['kode_outlet' => 'WK100-CB1']);
    $weekly = branchMergePlan($base->id, $sales->id, '2026-11-09', ['schedule_scope' => 'weekly', 'period_end' => '2026-11-15']);
    $daily = branchMergePlan($legacy->id, $sales->id, '2026-11-12');
    $nextWeek = branchMergePlan($legacy->id, $sales->id, '2026-11-17');

    branchMergeMigration()->up();

    expect((int) DB::table('plan_visits')->where('id', $daily)->value('merged_into_plan_id'))->toBe($weekly)
        ->and(DB::table('plan_visits')->where('visitable_id', $base->id)->orderBy('id')->pluck('id')->all())->toBe([$weekly, $nextWeek]);
});

test('a branch goes to the outlet in use when a deleted one holds the same base code', function () {
    $unit = $this->orgUnit('BMD');
    $deleted = $this->customer($unit, ['kode_outlet' => 'DL100']);
    $deleted->delete();
    $inUse = $this->customer($unit, ['kode_outlet' => 'TMP-DL100']);
    DB::table('outlets')->where('id', $inUse->id)->update(['kode_outlet' => 'DL100', 'code_key' => null, 'legacy_review' => 'DUPLICATE_CODE']);
    $legacy = $this->customer($unit, ['kode_outlet' => 'DL100-CB1']);

    branchMergeMigration()->up();

    expect((int) branchMergeRow($legacy->id)->master_outlet_id)->toBe($inUse->id)
        ->and($inUse->details()->count())->toBe(2)
        ->and($deleted->details()->count())->toBe(1);
});

test('a branch that is not clearly safe is flagged with its reasons and left untouched', function () {
    $this->travelTo('2026-11-10 09:00:00');
    $sales = User::factory()->create();
    $cases = [
        'deleted branch' => ['BRANCH_DELETED', fn (array $u, Outlet $base, Outlet $branch) => $branch->delete()],
        'closed branch' => ['BRANCH_CLOSED', fn (array $u, Outlet $base, Outlet $branch) => DB::table('outlet_details')->where('outlet_id', $branch->id)->update(['operational_status' => 'CLOSED'])],
        'two points on the branch' => ['BRANCH_POINTS', fn (array $u, Outlet $base, Outlet $branch) => $this->point($branch, $u)],
        'branch code held twice' => ['AMBIGUOUS_CODE', fn (array $u, Outlet $base, Outlet $branch) => DB::table('outlets')->where('id', $this->customer($u, ['kode_outlet' => 'TMP'.uniqid()])->id)
            ->update(['kode_outlet' => strtolower(' '.$branch->kode_outlet), 'code_key' => null, 'legacy_review' => 'DUPLICATE_CODE'])],
        'base code held by two outlets in use' => ['AMBIGUOUS_PARENT', fn (array $u, Outlet $base, Outlet $branch) => DB::table('outlets')->where('id', $this->customer($u, ['kode_outlet' => 'TMP'.uniqid()])->id)
            ->update(['kode_outlet' => $base->kode_outlet.' ', 'code_key' => null, 'legacy_review' => 'DUPLICATE_CODE'])],
        'base only in another divisi' => ['NO_PARENT', fn (array $u, Outlet $base, Outlet $branch) => DB::table('outlets')->where('id', $base->id)
            ->update(['divisi_id' => $this->orgUnit('X'.uniqid(), $u['bu'])['div']->id])],
        'base in another badan usaha' => ['PARENT_SCOPE', fn (array $u, Outlet $base, Outlet $branch) => DB::table('outlets')->where('id', $base->id)
            ->update(['badanusaha_id' => $this->orgUnit('Y'.uniqid())['bu']->id])],
        'deleted base' => ['PARENT_DELETED', fn (array $u, Outlet $base, Outlet $branch) => $base->delete()],
        'closed base' => ['PARENT_CLOSED', fn (array $u, Outlet $base, Outlet $branch) => DB::table('outlets')->where('id', $base->id)->update(['operational_status' => 'TEMPORARILY_CLOSED'])],
        'register shared with an unrelated master' => ['REGISTER_CONFLICT', function (array $u, Outlet $base, Outlet $branch) use ($sales) {
            $other = $this->customer($u, ['kode_outlet' => 'SHARED-REGISTER']);
            DB::table('outlets')->whereIn('id', [$branch->id, $other->id])->update(['register_id' => branchMergeRegister($u, $sales->id)]);
        }],
        'different shared limits' => ['LIMIT_CONFLICT', function (array $u, Outlet $base, Outlet $branch) {
            DB::table('outlets')->where('id', $base->id)->update(['limit' => 1000000]);
            DB::table('outlets')->where('id', $branch->id)->update(['limit' => 2000000]);
        }],
        'plan date held by a deleted plan' => ['PLAN_KEY', function (array $u, Outlet $base, Outlet $branch) use ($sales) {
            branchMergePlan($base->id, $sales->id, '2026-11-10', ['deleted_at' => now()]);
            branchMergePlan($branch->id, $sales->id, '2026-11-10');
        }],
        'only the branch plan of this week is realized' => ['PLAN_WEEK', function (array $u, Outlet $base, Outlet $branch) use ($sales) {
            branchMergePlan($base->id, $sales->id, '2026-11-12');
            branchMergePlan($branch->id, $sales->id, '2026-11-09', ['schedule_scope' => 'weekly', 'period_end' => '2026-11-15', 'realized_at' => now()]);
        }],
        'open request on the master' => ['OPEN_REQUEST', fn (array $u, Outlet $base, Outlet $branch) => OutletRequest::query()->create([
            'type' => 'CLOSE_OUTLET', 'status' => 'PENDING', 'requested_by_id' => $sales->id, 'client_request_id' => (string) str()->uuid(),
            'outlet_id' => $base->id, 'divisi_id' => $base->divisi_id,
        ])],
    ];

    foreach (array_keys($cases) as $index => $case) {
        $unit = $this->orgUnit('BMC'.$index);
        $base = $this->customer($unit, ['kode_outlet' => "CF{$index}"]);
        $branch = $this->customer($unit, ['kode_outlet' => "CF{$index}-CB1"]);
        $cases[$case][1]($unit, $base, $branch);
        $cases[$case][2] = $branch->id;
    }

    $nestedUnit = $this->orgUnit('BMN');
    $this->customer($nestedUnit, ['kode_outlet' => 'NS100-CB1']);
    $nested = $this->customer($nestedUnit, ['kode_outlet' => 'NS100-CB1-CB2']);
    $before = branchMergeState();

    branchMergeMigration()->up();

    $flagged = collect($cases)->mapWithKeys(fn (array $case, string $name): array => [$name => branchMergeRow($case[2])?->reason]);
    expect(branchMergeState())->toBe($before)
        ->and($flagged->all())->toBe(collect($cases)->map(fn (array $case): string => $case[0])->all())
        ->and(DB::table('outlet_branch_merges')->where('status', '!=', 'CONFLICT')->exists())->toBeFalse()
        ->and(branchMergeRow($nested->id)->reason)->toBe('NESTED_CODE');
});

test('a merge stays inside its group: other divisi, other codes and unrelated outlets are untouched', function () {
    $unit = $this->orgUnit('BMS');
    $other = $this->orgUnit('BMS_OTHER');
    $base = $this->customer($unit, ['kode_outlet' => 'IS100']);
    $safe = $this->customer($unit, ['kode_outlet' => 'IS100-CB1']);
    $unsafe = $this->customer($unit, ['kode_outlet' => 'IS100-CB2', 'operational_status' => 'CLOSED']);
    $elsewhere = $this->customer($other, ['kode_outlet' => 'IS100-CB1']);
    $notBranches = collect(['IS100-CBX', 'IS100CB1', 'CB1', 'IS100-CB', 'IS100-CB1A'])
        ->map(fn (string $code): int => $this->customer($unit, ['kode_outlet' => $code])->id);
    $untouched = fn (): array => DB::table('outlets')->whereIn('id', [$unsafe->id, $elsewhere->id, ...$notBranches])->orderBy('id')->get()->all();
    $before = $untouched();

    branchMergeMigration()->up();

    expect($untouched())->toEqual($before)
        ->and(branchMergeRow($safe->id)->status)->toBe('MERGED')
        ->and(branchMergeRow($unsafe->id)->reason)->toBe('BRANCH_CLOSED')
        ->and(branchMergeRow($elsewhere->id)->reason)->toBe('NO_PARENT')
        ->and(DB::table('outlet_branch_merges')->whereIn('legacy_outlet_id', $notBranches)->exists())->toBeFalse()
        ->and(Outlet::query()->findOrFail($base->id)->details()->count())->toBe(2)
        ->and(OutletDetail::query()->where('outlet_id', $unsafe->id)->count())->toBe(1);
});

test('a new master cannot take a -CBn code; the refusal points to Tambah Cabang on the base master', function () {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    $this->withoutMiddleware(RateLimitUploads::class);
    $unit = $this->orgUnit('BMG');
    $base = $this->customer($unit, ['kode_outlet' => 'GD100']);
    $legacy = $this->customer($unit, ['kode_outlet' => 'GD100-CB1']);
    $writer = app(OutletWriter::class);
    $master = fn (string $code): array => [
        'kode_outlet' => $code, 'nama_outlet' => 'Toko', 'alamat_outlet' => 'Jl. Toko', 'distric' => 'D01', 'status_outlet' => 'MAINTAIN',
        'badanusaha_id' => $unit['bu']->id, 'divisi_id' => $unit['div']->id, 'region_id' => $unit['reg']->id, 'cluster_id' => $unit['clus']->id,
    ];

    try {
        $writer->createMaster($master(' gd100-cb2 '));
        $this->fail('A -CB code created a master.');
    } catch (OutletRequestRuleException $refusal) {
        expect($refusal->reason())->toBe('branch_code')
            ->and($refusal->getMessage())->toContain('Tambah Cabang')->toContain('GD100')
            ->and($refusal->getData()['existing_outlet_id'])->toBe($base->id);
    }

    expect(fn () => $writer->updateMaster($base, ['kode_outlet' => 'GD100-CB9'], null))->toThrow(OutletRequestRuleException::class, 'Tambah Cabang');

    $import = new OutletImport('create');
    $row = Mockery::mock(Row::class);
    $row->shouldReceive('getIndex')->andReturn(2);
    $row->shouldReceive('toArray')->andReturn([
        'badan_usaha' => $unit['bu']->name, 'divisi' => $unit['div']->name, 'region' => $unit['reg']->name, 'cluster' => $unit['clus']->name,
        'kode_outlet' => 'GD100-CB3', 'nama_outlet' => 'Toko Impor', 'alamat_outlet' => 'Jl. Impor', 'distric' => 'D1',
    ]);
    $import->onRow($row);
    $summary = (fn () => $this->getSummary())->call($import);

    expect($summary['created'])->toBe(0)
        ->and($summary['errors_export'][0]['message'])->toContain('Tambah Cabang');

    $writer->updateMaster($legacy, ['kode_outlet' => 'gd100-cb1', 'nama_outlet' => 'Cabang Lama'], null);
    expect($legacy->fresh()->nama_outlet)->toBe('Cabang Lama');

    foreach (['GD100CB2', 'CB-01', 'GD100-CBA'] as $code) {
        expect($writer->createMaster($master($code))->kode_outlet)->toBe($code);
    }

    $sales = $this->scopedUser([$unit], ['ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'ViewAny:Register', 'View:Register', 'Create:Register']);
    $ar = $this->scopedUser([$unit], [
        'ViewAny:Outlet', 'View:Outlet', 'ViewAny:Register', 'View:Register',
        'Confirm:Register', 'Approve:Register', 'Reject:Register', 'Approve:OutletRequest', 'ViewAny:OutletRequest',
    ]);
    $register = $this->pendingNoo($unit, $sales);
    $request = OutletRequest::query()->where('register_id', $register->id)->sole();

    $this->actingAs($ar, 'sanctum')
        ->patchJson("/api/registers/{$register->id}/confirm", ['status' => 'CONFIRMED', 'kode_outlet' => 'GD100-CB4', 'limit' => 0])
        ->assertStatus(422)
        ->assertJsonPath('data.reason', 'branch_code')
        ->assertJsonPath('data.existing_outlet_id', $base->id);
    expect($register->fresh()->kode_outlet)->toBeNull();
});

test('a database upgraded in one go converts its legacy branches right after the point backfill', function () {
    $unit = $this->orgUnit('BMU');
    $sales = User::factory()->create();
    $lifecycle = require database_path('migrations/2026_12_21_000000_create_outlet_lifecycle_tables.php');
    (require database_path('migrations/2026_12_27_000000_add_manual_request_id_to_visits_table.php'))->down();
    (require database_path('migrations/2026_12_22_000100_let_field_work_start_before_approval.php'))->down();
    $lifecycle->down();
    $legacy = fn (string $code, string $alamat): int => DB::table('outlets')->insertGetId([
        'kode_outlet' => $code, 'nama_outlet' => 'Legacy '.$code, 'alamat_outlet' => $alamat, 'distric' => 'D01',
        'badanusaha_id' => $unit['bu']->id, 'divisi_id' => $unit['div']->id, 'region_id' => $unit['reg']->id, 'cluster_id' => $unit['clus']->id,
        'latlong' => '-6.2,106.8', 'radius' => 75, 'status_outlet' => 'MAINTAIN', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $branch = $legacy('UP100-CB1', 'Jl. Cabang');
    $base = $legacy('UP100', 'Jl. Pusat');
    $visit = branchMergeVisit($branch, $sales->id);

    $lifecycle->up();
    branchMergeMigration()->up();

    $master = Outlet::query()->with(['primaryDetail', 'details'])->findOrFail($base);
    $point = OutletDetail::query()->findOrFail(branchMergeRow($branch)->outlet_detail_id);
    expect($master->primaryDetail->alamat_outlet)->toBe('Jl. Pusat')
        ->and($master->details->pluck('id')->all())->toBe([$master->primaryDetail->id, $point->id])
        ->and($point->alamat_outlet)->toBe('Jl. Cabang')
        ->and(DB::table('visits')->where('id', $visit)->first())
        ->visitable_id->toBe($base)
        ->outlet_detail_id->toBe($point->id)
        ->and(Outlet::withTrashed()->findOrFail($branch)->legacy_review)->toBe(Outlet::BRANCH_MERGED);
});
