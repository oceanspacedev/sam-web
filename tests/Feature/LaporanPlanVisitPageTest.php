<?php

use App\Filament\Pages\LaporanPlanVisit;
use Carbon\Carbon;
use Livewire\Livewire;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-09 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('the page is only available with the report permission', function (): void {
    // A full page request renders the panel layout; the built assets are not part of a test run.
    $this->withoutVite();

    $this->actingAs($this->reportAdmin('all', null, ['ViewAny:PlanVisit']));
    expect(LaporanPlanVisit::canAccess())->toBeFalse();
    $this->get(LaporanPlanVisit::getUrl())->assertForbidden();

    $this->actingAs($this->reportAdmin());
    expect(LaporanPlanVisit::canAccess())->toBeTrue();
    $this->get(LaporanPlanVisit::getUrl())->assertOk()->assertSee('Dashboard Plan Visit');
});

test('the page sits under the Laporan menu', function (): void {
    expect(LaporanPlanVisit::getNavigationGroup())->toBe('Laporan')
        ->and(LaporanPlanVisit::getNavigationLabel())->toBe('Plan Visit')
        ->and(LaporanPlanVisit::getSlug())->toBe('laporan/plan-visit');
});

test('the page shows the weekly numbers, the off-plan hint and how it counts', function (): void {
    $org = $this->reportHierarchy();
    $tedy = $this->reportSales($org, ['nama_lengkap' => 'TEDY BRAMASTA', 'username' => 'tedy.b']);
    $adi = $this->reportSales($org, ['nama_lengkap' => 'ADI PUTRO', 'username' => 'adi.putro']);
    $planned = $this->reportOutlet($org);

    $this->planFor($tedy, $planned, '2026-12-07', 'weekly');
    $this->visitFor($tedy, $planned, '2026-12-08');
    $this->planFor($adi, $planned, '2026-12-07', 'weekly');
    $this->visitFor($adi, $this->reportOutlet($org), '2026-12-08');

    $this->actingAs($this->reportAdmin());

    Livewire::test(LaporanPlanVisit::class)
        ->assertSet('week', 50)
        ->assertSet('year', 2026)
        ->assertSee('Week 50 · 7 – 13 Des 2026 · 2 sales')
        ->assertSee('Ranking (%) Plan Visit per Sales')
        ->assertSee('Plan vs Extracall')
        ->assertSee('Detail per Sales')
        ->assertSee('Plan Visit Week 50')
        ->assertSee('TEDY BRAMASTA')
        ->assertSee('adi.putro')
        ->assertSee('ADI PUTRO extracall 1 tapi plan cuma tervisit 0')
        ->assertSee('Dihitung unik per toko per sales per minggu')
        ->assertSee('Export Excel')
        ->assertDontSee('Minggu</th>', false);
});

test('week and cluster filters change the report and bad values fall back', function (): void {
    $org = $this->reportHierarchy();
    $otherOrg = $this->reportHierarchy();
    $first = $this->reportSales($org, ['nama_lengkap' => 'FIRST SALES']);
    $second = $this->reportSales($otherOrg, ['nama_lengkap' => 'SECOND SALES']);
    $this->planFor($first, $this->reportOutlet($org), '2026-12-07', 'weekly');
    $this->planFor($second, $this->reportOutlet($otherOrg), '2026-12-07', 'weekly');
    $this->planFor($first, $this->reportOutlet($org), '2026-11-30', 'weekly');

    $this->actingAs($this->reportAdmin());

    Livewire::test(LaporanPlanVisit::class)
        ->assertSee('FIRST SALES')
        ->assertSee('SECOND SALES')
        ->set('clusterId', $otherOrg['cluster_id'])
        ->call('applyFilters')
        ->assertDontSee('FIRST SALES')
        ->assertSee('SECOND SALES')
        ->set('clusterId', null)
        ->set('week', 49)
        ->call('applyFilters')
        ->assertSee('Week 49 · 30 Nov – 6 Des 2026 · 1 sales')
        ->assertDontSee('SECOND SALES')
        ->set('week', 51)
        ->call('applyFilters')
        ->assertSee('Belum ada plan atau kunjungan');

    Livewire::withQueryParams(['week' => 99, 'year' => 1990, 'cluster' => 999999])
        ->test(LaporanPlanVisit::class)
        ->assertSet('year', 2026)
        ->assertSet('week', 53)
        ->assertSet('clusterId', null);
});

test('export downloads the weekly excel file and needs the export permission', function (): void {
    $org = $this->reportHierarchy();
    $this->planFor($this->reportSales($org), $this->reportOutlet($org), '2026-12-07', 'weekly');

    $this->actingAs($this->reportAdmin());

    Livewire::test(LaporanPlanVisit::class)
        ->call('exportExcel')
        ->assertFileDownloaded('laporan-plan-visit-2026-W50.xlsx');

    $this->actingAs($this->reportAdmin('all', null, ['ViewAny:PlanVisit', 'View:LaporanPlanVisit']));

    Livewire::test(LaporanPlanVisit::class)
        ->assertDontSee('Export Excel')
        ->call('exportExcel')
        ->assertForbidden();
});
