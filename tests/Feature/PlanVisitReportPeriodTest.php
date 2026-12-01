<?php

use App\Filament\Pages\LaporanPlanVisit;
use App\Models\User;
use App\Support\PlanVisitReportPeriod;
use App\Support\PlanVisitReportWeek;
use App\Support\PlanVisitWeeklyReport;
use App\Support\SalesHierarchy;
use Carbon\Carbon;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

/*
 * Reporting line (users.tm_id), shaped like the real data:
 *
 *   RGM ── ASM ── SALES A
 *    │      └── ASM2 (an ASM under an ASM) ── SALES B
 *    └── SALES C (straight under the RGM, in another cluster)
 *   RGM2 ── SALES D (another region)
 */
beforeEach(function (): void {
    Carbon::setTestNow('2026-12-09 10:00:00'); // Wednesday of ISO week 50

    $this->org = $this->reportHierarchy();
    $this->otherOrg = $this->reportHierarchy();

    $this->rgm = $this->reportSales($this->org, ['nama_lengkap' => 'THE RGM']);
    $this->asm = $this->reportSales($this->org, ['nama_lengkap' => 'THE ASM', 'tm_id' => $this->rgm->id]);
    $this->asm2 = $this->reportSales($this->org, ['nama_lengkap' => 'SUB ASM', 'tm_id' => $this->asm->id]);
    $this->salesA = $this->reportSales($this->org, ['nama_lengkap' => 'SALES A', 'tm_id' => $this->asm->id]);
    $this->salesB = $this->reportSales($this->org, ['nama_lengkap' => 'SALES B', 'tm_id' => $this->asm2->id]);
    $this->salesC = $this->reportSales($this->otherOrg, ['nama_lengkap' => 'SALES C', 'tm_id' => $this->rgm->id]);
    $this->rgm2 = $this->reportSales($this->otherOrg, ['nama_lengkap' => 'OTHER RGM']);
    $this->salesD = $this->reportSales($this->otherOrg, ['nama_lengkap' => 'SALES D', 'tm_id' => $this->rgm2->id]);

    foreach ([$this->salesA, $this->salesB, $this->salesD] as $sales) {
        $this->planFor($sales, $this->reportOutlet($this->org), '2026-12-07', 'weekly');
    }
    $this->planFor($this->salesC, $this->reportOutlet($this->otherOrg), '2026-12-07', 'weekly');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** @return array<int> */
function lpvIds(User ...$users): array
{
    return array_map(fn (User $user): int => (int) $user->id, $users);
}

test('the team of a leader is everyone below them at any depth, and a loop does not hang', function (): void {
    $hierarchy = new SalesHierarchy;

    expect($hierarchy->descendantIds($this->rgm->id))
        ->toEqualCanonicalizing(lpvIds($this->asm, $this->asm2, $this->salesA, $this->salesB, $this->salesC))
        ->and($hierarchy->descendantIds($this->asm->id))
        ->toEqualCanonicalizing(lpvIds($this->asm2, $this->salesA, $this->salesB))
        ->and($hierarchy->descendantIds($this->salesA->id))->toBe([])
        ->and($hierarchy->leaderIds())->toContain($this->rgm->id, $this->asm->id, $this->asm2->id, $this->rgm2->id);

    // Old data has loops: X reports to Y and Y to X.
    $x = $this->reportSales();
    $y = $this->reportSales(null, ['tm_id' => $x->id]);
    $x->update(['tm_id' => $y->id]);

    expect((new SalesHierarchy)->descendantIds($x->id))->toBe([(int) $y->id]);
});

test('a period counts every week on its own and adds the weeks up', function (): void {
    $sales = $this->reportSales($this->org, ['nama_lengkap' => 'PERIOD SALES']);
    $late = $this->reportOutlet($this->org);
    $both = $this->reportOutlet($this->org);

    // Week 49: two plans; only $both is visited that week.
    $this->planFor($sales, $late, '2026-11-30', 'weekly');
    $this->planFor($sales, $both, '2026-11-30', 'weekly');
    $this->visitFor($sales, $both, '2026-12-01');
    // Week 50: $both planned again and visited; $late only visited now, without a plan this week.
    $this->planFor($sales, $both, '2026-12-07', 'weekly');
    $this->visitFor($sales, $both, '2026-12-08');
    $this->visitFor($sales, $late, '2026-12-08');

    $period = PlanVisitReportPeriod::between(PlanVisitReportWeek::fromIso(2026, 49), PlanVisitReportWeek::fromIso(2026, 50));
    $report = app(PlanVisitWeeklyReport::class)->forTeamPeriod($this->reportAdmin(), $period, null, [$sales->id]);
    $row = $report['rows'][0];

    // Week 49: 2 plans, 1 visited. Week 50: 1 plan, 1 visited, and $late is an extracall:
    // its week-49 plan is not "visited" by a week-50 visit.
    expect($row)->toMatchArray([
        'total_plan' => 3,
        'plan_tervisit' => 2,
        'plan_tidak_tervisit' => 1,
        'extracall' => 1,
        'persen_plan_visit' => 67,
    ])
        ->and($row['per_minggu'][0])->toMatchArray(['week' => 49, 'total_plan' => 2, 'plan_tervisit' => 1, 'extracall' => 0])
        ->and($row['per_minggu'][1])->toMatchArray(['week' => 50, 'total_plan' => 1, 'plan_tervisit' => 1, 'extracall' => 1])
        ->and($row['kunjungan_per_hari']['selasa'])->toBe(3)
        ->and($report['summary'])->toMatchArray(['sales_count' => 1, 'total_plan' => 3, 'plan_tervisit' => 2])
        ->and($report['period'])->toMatchArray(['week_label' => '49–50', 'week_count' => 2, 'locked' => false])
        ->and($report['weeks'])->toHaveCount(2);
});

test('a period has at most one quarter of weeks', function (): void {
    PlanVisitReportPeriod::between(PlanVisitReportWeek::fromIso(2026, 1), PlanVisitReportWeek::fromIso(2026, 14));
})->throws(InvalidArgumentException::class);

test('the atasan filter shows the whole team below an ASM or RGM and the sales filter narrows it', function (): void {
    $this->actingAs($this->reportAdmin());

    Livewire::test(LaporanPlanVisit::class)
        ->assertCanSeeTableRecords(array_map('strval', lpvIds($this->salesA, $this->salesB, $this->salesC, $this->salesD)))
        ->set('leaderId', $this->rgm->id)
        ->assertCanSeeTableRecords(array_map('strval', lpvIds($this->salesA, $this->salesB, $this->salesC)))
        ->assertCanNotSeeTableRecords([(string) $this->salesD->id])
        ->set('leaderId', $this->asm->id)
        ->assertCanSeeTableRecords(array_map('strval', lpvIds($this->salesA, $this->salesB)))
        ->assertCanNotSeeTableRecords(array_map('strval', lpvIds($this->salesC, $this->salesD)))
        ->set('salesIds', [$this->salesA->id])
        ->assertSet('salesIds', [$this->salesA->id])
        ->assertCanSeeTableRecords([(string) $this->salesA->id])
        ->assertCanNotSeeTableRecords([(string) $this->salesB->id])
        // A sales outside the chosen team is dropped from the filter, not added to the report.
        ->set('salesIds', [$this->salesA->id, $this->salesD->id])
        ->assertSet('salesIds', [$this->salesA->id])
        ->assertCanNotSeeTableRecords([(string) $this->salesD->id])
        ->set('leaderId', null)
        ->set('salesIds', [$this->salesD->id])
        ->assertCanSeeTableRecords([(string) $this->salesD->id])
        ->assertCanNotSeeTableRecords([(string) $this->salesA->id]);
});

test('the atasan and sales filters never reach past the viewer organizational scope', function (): void {
    // A viewer limited to the first cluster.
    $this->actingAs($this->reportAdmin('cluster', $this->org));

    $page = Livewire::test(LaporanPlanVisit::class)
        // The RGM is in scope, but Sales C below them is in another cluster.
        ->set('leaderId', $this->rgm->id)
        ->assertSet('leaderId', $this->rgm->id)
        ->assertCanSeeTableRecords(array_map('strval', lpvIds($this->salesA, $this->salesB)))
        ->assertCanNotSeeTableRecords([(string) $this->salesC->id])
        ->assertDontSee('SALES C')
        // A leader and a sales outside the scope are not accepted.
        ->set('leaderId', $this->rgm2->id)
        ->assertSet('leaderId', null)
        ->set('salesIds', [$this->salesD->id])
        ->assertSet('salesIds', [])
        ->assertDontSee('OTHER RGM')
        ->assertDontSee('SALES D');

    // Even past the filter validation, the report itself keeps to the scope.
    $report = app(PlanVisitWeeklyReport::class)->forTeamPeriod(
        auth()->user(),
        PlanVisitReportPeriod::single(PlanVisitReportWeek::fromIso(2026, 50)),
        null,
        lpvIds($this->salesC, $this->salesD),
    );

    expect($report['rows'])->toBe([]);
});

test('a range of weeks changes the labels and exports a total sheet plus one sheet per week', function (): void {
    $this->planFor($this->salesA, $this->reportOutlet($this->org), '2026-11-30', 'weekly');

    $this->actingAs($this->reportAdmin());

    $page = Livewire::test(LaporanPlanVisit::class)
        ->set('week', 49)
        ->set('untilWeek', 50)
        ->assertSet('untilWeek', 50)
        ->assertSee('Minggu 49–50 · 30 Nov – 13 Des 2026 (2 minggu) · 4 sales · Sementara')
        ->assertSee('Kunjungan Minggu 49–50')
        ->assertSee('(%) Plan Visit per Minggu');

    $page->callAction('export')->assertFileDownloaded('laporan-live-visit-2026-W49-W50-sementara.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'plan-visit-period').'.xlsx';
    file_put_contents($path, base64_decode($page->effects['download']['content']));
    $book = IOFactory::load($path);
    @unlink($path);

    expect($book->getSheetNames())->toBe(['Total W49-W50', 'W49', 'W50'])
        ->and($book->getSheet(0)->getCell('E1')->getValue())->toBe('PLAN WEEK 49–50 (SEMENTARA)');

    $totals = [];
    foreach ($book->getSheet(0)->toArray() as $line) {
        $totals[$line[0]] = (int) $line[4];
    }

    // Sales A: one plan in week 49 and one in week 50.
    expect($totals[$this->salesA->username])->toBe(2);

    // The previous/next buttons move the whole range.
    $page->callAction('previousWeek')
        ->assertSet('week', 47)
        ->assertSet('untilWeek', 48);

    // An "until" before "from" or past one quarter is corrected.
    $page->set('week', 10)->set('untilWeek', 5)->assertSet('untilWeek', null)
        ->set('untilWeek', 40)->assertSet('untilWeek', 10 + PlanVisitReportPeriod::MAX_WEEKS - 1);
});
