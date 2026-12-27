<?php

use App\Filament\Pages\LaporanPlanVisit;
use App\Filament\Resources\Roles\RoleResource;
use App\Models\Permission;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\PermissionRegistrar;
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
    $this->get(LaporanPlanVisit::getUrl())->assertOk()->assertSee('Laporan Live Visit');
});

test('the page sits under the Laporan menu', function (): void {
    expect(LaporanPlanVisit::getNavigationGroup())->toBe('Laporan')
        ->and(LaporanPlanVisit::getNavigationLabel())->toBe('Live Visit')
        ->and(LaporanPlanVisit::getSlug())->toBe('laporan/plan-visit');
});

test('the renamed report uses the existing role grant and shows the new label in Roles', function (): void {
    $this->withoutVite();
    $viewer = $this->reportAdmin('all', null, ['View:LaporanPlanVisit']);
    $grant = $viewer->role->permissions()->sole();

    expect($grant->name)->toBe('View:LaporanPlanVisit')
        ->and(RoleResource::getPageOptions())->toHaveKey('View:LaporanPlanVisit', 'Laporan Live Visit');

    $response = $this->actingAs($viewer)
        ->get(LaporanPlanVisit::getUrl())
        ->assertOk()
        ->assertSee('Laporan Live Visit');

    expect($response->getContent())->toMatch('/<title>\s*Laporan Live Visit\s+-\s+\S/');
    expect($viewer->role->permissions()->sole()->id)->toBe($grant->id);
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
        ->assertSee('Minggu 50 · 7 – 13 Des 2026 · 2 sales')
        ->assertSee('Ranking (%) Plan Visit per Sales')
        ->assertSee('Plan vs Extracall')
        ->assertSee('Detail per Sales')
        ->assertSee('Kunjungan Minggu 50')
        ->assertSee('TEDY BRAMASTA')
        ->assertSee('adi.putro')
        ->assertSee('ADI PUTRO extracall 1 tapi plan cuma tervisit 0')
        ->assertSee('Dihitung per toko dan tenaga penjualan, Senin–Minggu.')
        ->assertSee('Belum Tervisit')
        ->assertDontSee('Tidak Tervisit')
        ->assertSee('Export Excel')
        ->assertDontSee('Minggu</th>', false);
});

test('the page shows activities and customers reached from the report', function (): void {
    $org = $this->reportHierarchy();
    $tedy = $this->reportSales($org, ['nama_lengkap' => 'TEDY BRAMASTA']);
    $planned = $this->reportOutlet($org);
    $this->planFor($tedy, $planned, '2026-12-07', 'weekly');
    $this->visitFor($tedy, $planned, '2026-12-08');
    $this->visitFor($tedy, $planned, '2026-12-09');
    $this->visitFor($tedy, $this->reportOutlet($org), '2026-12-09');

    $this->actingAs($this->reportAdmin());

    Livewire::test(LaporanPlanVisit::class)
        ->assertSee('Total Aktivitas')
        ->assertSee('Toko Terjangkau')
        ->assertTableColumnStateSet('total_activities', 3, (string) $tedy->id)
        ->assertTableColumnStateSet('unique_outlets', 2, (string) $tedy->id);
});

test('the page shows current active points, prospects, new outlets and added points once for the whole range', function (): void {
    $org = $this->reportHierarchy();
    $tedy = $this->reportSales($org, ['nama_lengkap' => 'TEDY BRAMASTA']);
    $outlet = $this->reportOutlet($org);
    $this->visitFor($tedy, $outlet, '2026-12-01');
    $this->visitFor($tedy, $outlet, '2026-12-08');

    foreach ([['NOO', '2026-12-01 10:00:00', true], ['ADD_DETAIL', '2026-12-02 10:00:00', false], ['ADD_DETAIL', '2026-12-08 10:00:00', false]] as [$type, $closedAt, $newCustomer]) {
        DB::table('outlet_requests')->insert([
            'type' => $type, 'status' => 'APPROVED', 'requested_by_id' => $tedy->id, 'client_request_id' => (string) Str::uuid(),
            'result' => json_encode(['new_customer' => $newCustomer]), 'closed_at' => $closedAt, 'created_at' => $closedAt, 'updated_at' => $closedAt,
        ]);
    }

    $this->actingAs($this->reportAdmin());

    $page = Livewire::test(LaporanPlanVisit::class)
        ->set('week', 49)
        ->set('untilWeek', 50)
        ->assertSee('Yang masih aktif di outlet yang dikunjungi')
        ->assertSee('Toko & Cabang Aktif memakai status saat ini.')
        ->assertSee('Jika NOO dialihkan menjadi cabang pelanggan lama, hasilnya masuk ke Tambah Cabang.');

    preg_match_all('/stat-label">\s*(.+?)\s*<\/span>.*?stat-value">\s*(.+?)\s*<\/div>/s', $page->html(), $stats);

    expect(array_combine(array_map('html_entity_decode', $stats[1]), $stats[2]))->toMatchArray([
        'Total Aktivitas' => '2',
        'Toko Terjangkau' => '1',
        'Toko & Cabang Aktif' => '1',
        'Prospek Dikunjungi' => '0',
        'Outlet Baru' => '1',
        'Tambah Cabang' => '2',
    ]);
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

    // Rows are checked in the table: both names are also options of the Sales filter.
    Livewire::test(LaporanPlanVisit::class)
        ->assertCanSeeTableRecords([(string) $first->id, (string) $second->id])
        ->set('clusterId', $otherOrg['cluster_id'])
        ->call('applyFilters')
        ->assertCanNotSeeTableRecords([(string) $first->id])
        ->assertCanSeeTableRecords([(string) $second->id])
        ->set('clusterId', null)
        ->set('week', 49)
        ->call('applyFilters')
        ->assertSee('Minggu 49 · 30 Nov – 6 Des 2026 · 1 sales')
        ->assertCanSeeTableRecords([(string) $first->id])
        ->assertCanNotSeeTableRecords([(string) $second->id])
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
        ->assertFileDownloaded('laporan-live-visit-2026-W50-sementara.xlsx');

    // The "Export Excel" header action.
    Livewire::test(LaporanPlanVisit::class)
        ->assertActionVisible('export')
        ->callAction('export')
        ->assertFileDownloaded('laporan-live-visit-2026-W50-sementara.xlsx');

    $this->actingAs($this->reportAdmin('all', null, ['ViewAny:PlanVisit', 'View:LaporanPlanVisit']));

    Livewire::test(LaporanPlanVisit::class)
        ->assertActionHidden('export')
        ->assertDontSee('Export Excel')
        ->call('exportExcel')
        ->assertForbidden();
});

test('an open page stops working as soon as the permission is revoked', function (): void {
    $org = $this->reportHierarchy();
    $this->planFor($this->reportSales($org, ['nama_lengkap' => 'SALES RAHASIA']), $this->reportOutlet($org), '2026-12-07', 'weekly');

    $admin = $this->reportAdmin();
    $this->actingAs($admin);

    // Three browser tabs with the page open.
    $open = fn () => Livewire::test(LaporanPlanVisit::class)->assertSee('SALES RAHASIA');
    [$filterTab, $weekTab, $exportTab] = [$open(), $open(), $open()];

    // The permission is taken away while the page is still open in the browser.
    $admin->role->syncPermissions([Permission::where('name', 'ViewAny:PlanVisit')->firstOrFail()]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($admin->fresh());

    $filterTab->call('applyFilters')->assertForbidden();
    $weekTab->set('week', 49)->assertForbidden();
    $exportTab->call('exportExcel')->assertForbidden();
});

test('the export of a scoped viewer holds only the sales inside its scope', function (): void {
    $org = $this->reportHierarchy();
    $otherOrg = $this->reportHierarchy();
    $inside = $this->reportSales($org, ['nama_lengkap' => 'SALES DALAM', 'username' => 'sales.dalam']);
    $outside = $this->reportSales($otherOrg, ['nama_lengkap' => 'SALES LUAR', 'username' => 'sales.luar']);
    $visited = $this->reportOutlet($org);

    $this->planFor($inside, $visited, '2026-12-07', 'weekly');
    $this->planFor($inside, $this->reportOutlet($org), '2026-12-07', 'weekly');
    $this->visitFor($inside, $visited, '2026-12-08');
    $this->planFor($outside, $this->reportOutlet($otherOrg), '2026-12-07', 'weekly');

    $this->actingAs($this->reportAdmin('cluster', $org));

    $page = Livewire::test(LaporanPlanVisit::class)
        ->assertSee('SALES DALAM')
        ->assertDontSee('SALES LUAR')
        ->call('exportExcel')
        ->assertFileDownloaded('laporan-live-visit-2026-W50-sementara.xlsx');

    // Read the workbook that was actually sent to the browser.
    $path = tempnam(sys_get_temp_dir(), 'plan-visit-export').'.xlsx';
    file_put_contents($path, base64_decode($page->effects['download']['content']));
    $sheet = IOFactory::load($path)->getActiveSheet();
    @unlink($path);

    $usernames = [];
    for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
        $usernames[] = $sheet->getCell('A'.$row)->getValue();
    }

    expect($usernames)->toBe(['sales.dalam'])
        ->and($sheet->getCell('B2')->getValue())->toBe('SALES DALAM')
        ->and($sheet->getCell('E1')->getValue())->toBe('PLAN WEEK 50 (SEMENTARA)')
        ->and($sheet->getStyle('E1')->getAlignment()->getWrapText())->toBeTrue()
        ->and($sheet->getCell('E2')->getValue())->toBe(2)
        ->and($sheet->getCell('F2')->getValue())->toBe(1)
        ->and($sheet->getCell('G2')->getValue())->toBe(1)
        ->and($sheet->getCell('H2')->getValue())->toBe(0)
        ->and($sheet->getCell('I2')->getFormattedValue())->toBe('50%')
        ->and($sheet->getCell('M2')->getValue())->toBe(1);
});

test('the week buttons move one ISO week and the table filters narrow the rows', function (): void {
    $org = $this->reportHierarchy();
    $sales = $this->reportSales($org);
    $this->planFor($sales, $this->reportOutlet($org), '2026-12-07', 'weekly');

    $this->actingAs($this->reportAdmin());

    Livewire::test(LaporanPlanVisit::class)
        ->assertSet('week', 50)
        ->assertActionHidden('currentWeek')
        ->callAction('previousWeek')
        ->assertSet('week', 49)
        ->assertSet('year', 2026)
        ->assertSee('Kunjungan Minggu 49')
        ->assertActionVisible('currentWeek')
        ->callAction('nextWeek')
        ->callAction('nextWeek')
        ->assertSet('week', 51)
        ->callAction('currentWeek')
        ->assertSet('week', 50)
        ->assertCanSeeTableRecords([(string) $sales->id])
        ->filterTable('off_plan', true)
        ->assertCanNotSeeTableRecords([(string) $sales->id])
        ->resetTableFilters()
        ->searchTable('tidak-ada-sales-ini')
        ->assertCanNotSeeTableRecords([(string) $sales->id])
        ->assertSee('Tidak ada sales yang cocok');
});
