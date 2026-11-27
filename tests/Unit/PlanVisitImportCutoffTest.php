<?php

use App\Imports\PlanVisitImport;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

afterEach(function () {
    Carbon::setTestNow();
});

/** Calls the import's cut-off check for a sales, as onRow() does once the sales is found. */
function assertImportDate(PlanVisitImport $import, string $date, User $sales): void
{
    $method = new ReflectionMethod($import, 'assertScheduleDateIsAllowed');
    $method->setAccessible(true);
    $method->invoke($import, Carbon::parse($date), $sales);
}

it('allows importing weekly plan for current week before Wednesday 17:00', function () {
    $sales = User::factory()->create();
    Carbon::setTestNow(Carbon::parse('2026-01-14 16:59:00'));

    assertImportDate(new PlanVisitImport(null, 'weekly'), '2026-01-12', $sales);

    expect(true)->toBeTrue();
});

it('rejects importing weekly plan for current week after Wednesday 17:00', function () {
    $sales = User::factory()->create();
    Carbon::setTestNow(Carbon::parse('2026-01-14 17:01:00'));

    expect(fn () => assertImportDate(new PlanVisitImport(null, 'weekly'), '2026-01-12', $sales))
        ->toThrow(Exception::class, 'cut-off Rabu 17.00');
});

it('allows importing weekly plan for next week after cutoff', function () {
    $sales = User::factory()->create();
    Carbon::setTestNow(Carbon::parse('2026-01-14 17:01:00'));

    assertImportDate(new PlanVisitImport(null, 'weekly'), '2026-01-19', $sales);

    expect(true)->toBeTrue();
});

it('uses upload time when queued import is processed after cutoff', function () {
    $sales = User::factory()->create();
    Carbon::setTestNow(Carbon::parse('2026-01-14 16:59:00'));

    $import = new PlanVisitImport(null, 'weekly');

    Carbon::setTestNow(Carbon::parse('2026-01-14 17:01:00'));

    assertImportDate($import, '2026-01-12', $sales);

    expect(true)->toBeTrue();
});

it('uses the cutoff day and time of the Global System Setting', function () {
    $sales = User::factory()->create();
    SystemSetting::factory()->global()->create(['plan_cutoff_day' => 3, 'plan_cutoff_time' => '18:30']);
    Carbon::setTestNow(Carbon::parse('2026-01-15 18:31:00'));

    expect(PlanVisitImport::uploadCutoffLabel())->toBe('Kamis 18.30')
        ->and(fn () => assertImportDate(new PlanVisitImport(null, 'weekly'), '2026-01-12', $sales))
        ->toThrow(Exception::class, 'cut-off Kamis 18.30');
});

it('uses the cutoff of the sales cluster, not the Global one', function () {
    $org = $this->reportHierarchy();
    $clusterSales = $this->reportSales($org);
    $otherSales = $this->reportSales($this->reportHierarchy());
    SystemSetting::factory()->global()->create();
    SystemSetting::factory()->forCluster($org['cluster_id'])->inheriting()->create([
        'badanusaha_id' => $org['badanusaha_id'], 'division_id' => $org['divisi_id'], 'region_id' => $org['region_id'],
        'plan_cutoff_day' => 4, 'plan_cutoff_time' => '12:00',
    ]);

    // Thursday 10:00: past the Global cut-off (Rabu 17.00), before the cluster's (Jumat 12.00).
    Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00'));
    $import = new PlanVisitImport(null, 'weekly');

    assertImportDate($import, '2026-01-12', $clusterSales);

    expect(fn () => assertImportDate($import, '2026-01-12', $otherSales))
        ->toThrow(Exception::class, 'cut-off Rabu 17.00');
});
