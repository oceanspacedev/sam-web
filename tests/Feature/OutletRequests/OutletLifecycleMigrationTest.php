<?php

use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\Visit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

function lifecycleMigration(): object
{
    return require database_path('migrations/2026_12_21_000000_create_outlet_lifecycle_tables.php');
}

/** Later migrations build on this one, so they are undone first, as a rollback does. */
function undoLaterMigrations(): void
{
    (require database_path('migrations/2026_12_27_000000_add_manual_request_id_to_visits_table.php'))->down();
    (require database_path('migrations/2026_12_22_000100_let_field_work_start_before_approval.php'))->down();
}

function legacyOutletRow(array $unit, array $attributes): int
{
    return DB::table('outlets')->insertGetId([
        'nama_outlet' => 'Legacy',
        'alamat_outlet' => 'Jl. Lama',
        'badanusaha_id' => $unit['bu']->id,
        'divisi_id' => $unit['div']->id,
        'region_id' => $unit['reg']->id,
        'cluster_id' => $unit['clus']->id,
        'distric' => 'D01',
        'latlong' => '-6.2,106.8',
        'radius' => 75,
        'poto_depan' => 'outlets/depan.jpg',
        'status_outlet' => 'MAINTAIN',
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

test('the upgrade gives every legacy master one point, keeps ids and files, and flags duplicate or -CB codes without renaming', function () {
    $unit = $this->orgUnit('MIG');
    $otherDivision = $this->orgUnit('MIG2');
    $migration = lifecycleMigration();
    undoLaterMigrations();
    $migration->down();

    $original = legacyOutletRow($unit, ['kode_outlet' => 'SJ001']);
    $sameCodeLater = legacyOutletRow($unit, ['kode_outlet' => ' sj001 ', 'nama_outlet' => 'Legacy kedua']);
    $branch = legacyOutletRow($unit, ['kode_outlet' => 'SJ001-CB1']);
    $deleted = legacyOutletRow($unit, ['kode_outlet' => 'SJ009', 'deleted_at' => now()]);
    $deletedTwin = legacyOutletRow($unit, ['kode_outlet' => 'SJ009']);
    $otherDivisionSameCode = legacyOutletRow($otherDivision, ['kode_outlet' => 'SJ001']);

    $migration->up();

    $outlets = DB::table('outlets')->orderBy('id')->get()->keyBy('id');
    expect($outlets[$original]->code_key)->toBe('SJ001')
        ->and($outlets[$original]->legacy_review)->toBeNull()
        ->and($outlets[$sameCodeLater]->code_key)->toBeNull()
        ->and($outlets[$sameCodeLater]->legacy_review)->toBe('DUPLICATE_CODE')
        ->and($outlets[$sameCodeLater]->kode_outlet)->toBe(' sj001 ')
        ->and($outlets[$branch]->code_key)->toBe('SJ001-CB1')
        ->and($outlets[$branch]->legacy_review)->toBe('BRANCH_CODE')
        ->and($outlets[$deleted]->code_key)->toBe('SJ009')
        ->and($outlets[$deletedTwin]->legacy_review)->toBe('DUPLICATE_CODE')
        ->and($outlets[$otherDivisionSameCode]->code_key)->toBe('SJ001')
        ->and($outlets->pluck('operational_status')->unique()->all())->toEqual(['ACTIVE']);

    foreach ([$original, $sameCodeLater, $branch, $deleted, $deletedTwin, $otherDivisionSameCode] as $id) {
        $point = OutletDetail::query()->where('outlet_id', $id)->sole();
        expect($point->latlong)->toBe('-6.2,106.8')
            ->and($point->radius)->toBe(75)
            ->and($point->poto_depan)->toBe('outlets/depan.jpg')
            ->and($point->region_id)->toBe((int) $outlets[$id]->region_id);
    }

    expect(fn () => $this->customer($unit, ['kode_outlet' => 'sj001 ']))
        ->toThrow(UniqueConstraintViolationException::class);
    expect(Outlet::findByCode($unit['div']->id, 'sj001')?->id)->toBe($original);
});

test('the upgrade can be rolled back and applied again without losing legacy masters', function () {
    $unit = $this->orgUnit('RB');
    $outlet = $this->customer($unit, ['kode_outlet' => 'RB001']);
    $migration = lifecycleMigration();

    undoLaterMigrations();
    $migration->down();
    expect(Schema::hasTable('outlet_details'))->toBeFalse()
        ->and(Schema::hasColumn('outlets', 'code_key'))->toBeFalse()
        ->and(DB::table('outlets')->where('id', $outlet->id)->value('kode_outlet'))->toBe('RB001');

    $migration->up();
    expect(OutletDetail::query()->where('outlet_id', $outlet->id)->count())->toBe(1)
        ->and(DB::table('outlets')->where('id', $outlet->id)->value('code_key'))->toBe('RB001');

    $migration->down();
    $migration->up();
    expect(OutletDetail::query()->count())->toBe(1);
});

test('visits recorded before the upgrade keep an unknown point', function () {
    $unit = $this->orgUnit('VIS');
    $outlet = $this->customer($unit);
    $visit = Visit::withoutEvents(fn () => Visit::factory()->create([
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
    ]));

    expect($visit->fresh()->outlet_detail_id)->toBeNull()
        ->and($visit->fresh()->outlet_detail_snapshot)->toBeNull();
});
