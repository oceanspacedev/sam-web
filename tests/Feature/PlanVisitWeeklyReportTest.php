<?php

use App\Models\Outlet;
use App\Models\Register;
use App\Models\SystemSetting;
use App\Support\PlanVisitReportWeek;
use App\Support\PlanVisitWeeklyReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

/*
 * The report week used throughout: ISO week 50 of 2026, Monday 7 to Sunday 13 December.
 */
beforeEach(function (): void {
    Carbon::setTestNow('2026-12-09 10:00:00');
    $this->week = PlanVisitReportWeek::fromIso(2026, 50);
    $this->report = app(PlanVisitWeeklyReport::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('a dealer visited twice in the week counts once and fulfils its plan', function (): void {
    $sales = $this->reportSales();
    $outlet = $this->reportOutlet();

    $this->planFor($sales, $outlet, '2026-12-07', 'weekly');
    $this->visitFor($sales, $outlet, '2026-12-08');
    $this->visitFor($sales, $outlet, '2026-12-10');

    $data = $this->report->forUser($sales, $this->week);

    expect($data['summary'])->toMatchArray([
        'total_plan' => 1,
        'plan_tervisit' => 1,
        'plan_tidak_tervisit' => 0,
        'extracall' => 1,
        'persen_plan_visit' => 100,
        'persen_extracall' => 100,
        'porsi_plan' => 50,
    ])
        ->and($data['plan_belum_tervisit'])->toBe([])
        // Per day the dealer counts on both days, so the days sum to more than the weekly unique total.
        ->and($data['total_kunjungan'])->toBe(2);
});

test('a weekly plan and daily plans for the same dealer are one plan', function (): void {
    $sales = $this->reportSales();
    $outlet = $this->reportOutlet();

    // Only data from before one-plan-per-week can still hold several plans in a week.
    $this->planFor($sales, $outlet, '2026-12-07', 'weekly');
    $this->legacyPlanFor($sales, $outlet, '2026-12-08');
    $this->legacyPlanFor($sales, $outlet, '2026-12-11');

    $summary = $this->report->forUser($sales, $this->week)['summary'];

    expect($summary['total_plan'])->toBe(1)
        ->and($summary['plan_tidak_tervisit'])->toBe(1);
});

test('an off-day visit counts as extracall even after a scheduled visit', function (): void {
    $sales = $this->reportSales();
    $outlet = $this->reportOutlet();

    $plan = $this->planFor($sales, $outlet, '2026-12-11');
    $visit = $this->visitFor($sales, $outlet, '2026-12-07');
    $this->visitFor($sales, $outlet, '2026-12-09');

    $data = $this->report->forUser($sales, $this->week);

    expect($plan->fresh()->realized_visit_id)->toBeNull()
        ->and($visit->tipe_visit)->toBe('EXTRACALL')
        ->and($data['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 0, 'plan_tidak_tervisit' => 1, 'extracall' => 1])
        ->and(array_column($data['plan_belum_tervisit'], 'id'))->toBe([$outlet->id])
        ->and($data['total_kunjungan'])->toBe(2);

    $plannedVisit = $this->visitFor($sales, $outlet, '2026-12-11');
    $data = $this->report->forUser($sales, $this->week);

    expect($plan->fresh()->realized_visit_id)->toBe($plannedVisit->id)
        ->and($plannedVisit->tipe_visit)->toBe('PLANNED')
        ->and($data['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 1, 'plan_tidak_tervisit' => 0, 'extracall' => 1])
        ->and($data['plan_belum_tervisit'])->toBe([])
        ->and($data['total_kunjungan'])->toBe(3);
});

test('a PLANNED visit for a deleted plan does not count toward another active plan', function (): void {
    $sales = $this->reportSales();
    $outlet = $this->reportOutlet();
    $unvisited = $this->reportOutlet();
    $this->planFor($sales, $unvisited, '2026-12-11');
    $plan = $this->planFor($sales, $outlet, '2026-12-11');
    $this->visitFor($sales, $outlet, '2026-12-11');
    $plan->delete();

    $data = $this->report->forUser($sales, $this->week);

    expect($data['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 0, 'plan_tidak_tervisit' => 1, 'extracall' => 0, 'persen_plan_visit' => 0])
        ->and(array_column($data['plan_belum_tervisit'], 'id'))->toBe([$unvisited->id]);
});

test('unplanned dealers are extracall and unvisited plans are listed', function (): void {
    $sales = $this->reportSales();
    $planned = $this->reportOutlet(null, ['kode_outlet' => 'D0123', 'nama_outlet' => 'CELL MART SUMBER', 'distric' => 'Cirebon Kab.']);
    $visitedPlan = $this->reportOutlet();
    $unplanned = $this->reportOutlet();

    $this->planFor($sales, $planned, '2026-12-07', 'weekly');
    $this->planFor($sales, $visitedPlan, '2026-12-07', 'weekly');
    $this->visitFor($sales, $visitedPlan, '2026-12-09');
    $this->visitFor($sales, $unplanned, '2026-12-09');

    $data = $this->report->forUser($sales, $this->week);

    expect($data['summary'])->toMatchArray([
        'total_plan' => 2,
        'plan_tervisit' => 1,
        'plan_tidak_tervisit' => 1,
        'extracall' => 1,
        'persen_plan_visit' => 50,
        'persen_extracall' => 50,
        'porsi_plan' => 50,
    ])
        ->and($data['plan_belum_tervisit'])->toBe([[
            'target_type' => 'outlet',
            'id' => $planned->id,
            'kode_outlet' => 'D0123',
            'nama_outlet' => 'CELL MART SUMBER',
            'distric' => 'Cirebon Kab.',
        ]]);
});

test('soft-deleted plans and visits are ignored, soft-deleted dealers stay listed', function (): void {
    $sales = $this->reportSales();
    $deletedPlanOutlet = $this->reportOutlet();
    $deletedVisitOutlet = $this->reportOutlet();
    $deletedOutlet = $this->reportOutlet(null, ['nama_outlet' => 'TOKO TUTUP']);

    $this->planFor($sales, $deletedPlanOutlet, '2026-12-07', 'weekly')->delete();
    $this->planFor($sales, $deletedVisitOutlet, '2026-12-07', 'weekly');
    $this->visitFor($sales, $deletedVisitOutlet, '2026-12-08')->delete();
    $this->planFor($sales, $deletedOutlet, '2026-12-07', 'weekly');
    $deletedOutlet->delete();

    $data = $this->report->forUser($sales, $this->week);

    expect($data['summary']['total_plan'])->toBe(2)
        ->and($data['summary']['plan_tervisit'])->toBe(0)
        ->and($data['summary']['extracall'])->toBe(0)
        ->and(array_column($data['plan_belum_tervisit'], 'nama_outlet'))->toContain('TOKO TUTUP');
});

test('the week runs from monday to sunday and excludes the neighbouring weeks', function (): void {
    $sales = $this->reportSales();
    $sundayBefore = $this->reportOutlet();
    $monday = $this->reportOutlet();
    $sunday = $this->reportOutlet();
    $mondayAfter = $this->reportOutlet();

    // Daily plans on the first and last day of the neighbouring weeks stay out as well.
    $this->planFor($sales, $sundayBefore, '2026-12-06');
    $this->planFor($sales, $mondayAfter, '2026-12-14');
    $this->planFor($sales, $sunday, '2026-12-13');

    $this->visitFor($sales, $sundayBefore, '2026-12-06');
    $this->visitFor($sales, $monday, '2026-12-07');
    $this->visitFor($sales, $sunday, '2026-12-13');
    $this->visitFor($sales, $mondayAfter, '2026-12-14');

    $data = $this->report->forUser($sales, $this->week);

    expect($data['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 1, 'extracall' => 1])
        ->and($data['kunjungan_per_hari'])->toHaveCount(7)
        ->and($data['kunjungan_per_hari'][0])->toBe(['date' => '2026-12-07', 'day' => 'Senin', 'total' => 1])
        ->and($data['kunjungan_per_hari'][6])->toBe(['date' => '2026-12-13', 'day' => 'Minggu', 'total' => 1])
        ->and($data['total_kunjungan'])->toBe(2);
});

test('iso week 1 of 2026 starts in december 2025', function (): void {
    $week = PlanVisitReportWeek::fromIso(2026, 1);

    expect($week->toArray())->toBe([
        'week' => 1,
        'year' => 2026,
        'start' => '2025-12-29',
        'end' => '2026-01-04',
        'label' => 'Week 1 · 29 Des 2025 – 4 Jan 2026',
        'locked' => true,
        'locked_at' => '2026-01-05T00:00:00+07:00',
    ]);

    $sales = $this->reportSales();
    $outlet = $this->reportOutlet();

    // schedule_year of this plan is 2025 while its ISO week-year is 2026; the report filters on period_start.
    $plan = $this->planFor($sales, $outlet, '2025-12-29', 'weekly');
    $this->visitFor($sales, $outlet, '2026-01-02');

    expect((int) $plan->schedule_year)->toBe(2025)
        ->and($this->report->forUser($sales, $week)['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 1]);
});

test('week helpers resolve labels, long years and request input', function (): void {
    expect(PlanVisitReportWeek::fromIso(2026, 50)->label())->toBe('Week 50 · 7 – 13 Des 2026')
        ->and(PlanVisitReportWeek::containing('2026-12-03')->label())->toBe('Week 49 · 30 Nov – 6 Des 2026')
        ->and(PlanVisitReportWeek::weeksInYear(2026))->toBe(53)
        ->and(PlanVisitReportWeek::weeksInYear(2027))->toBe(52)
        ->and(PlanVisitReportWeek::isValidIso(2027, 53))->toBeFalse()
        ->and(PlanVisitReportWeek::current()->toArray())->toMatchArray(['week' => 50, 'year' => 2026])
        ->and(PlanVisitReportWeek::resolve(2, 2026)->start()->toDateString())->toBe('2026-01-05')
        ->and(PlanVisitReportWeek::resolve(null, null, '2026-12-13')->week())->toBe(50)
        ->and(PlanVisitReportWeek::resolve()->week())->toBe(50)
        // Plain dates around the 2026-W53 / 2027-W01 border.
        ->and(PlanVisitReportWeek::containing('2027-01-03')->toArray())->toMatchArray(['week' => 53, 'year' => 2026])
        ->and(PlanVisitReportWeek::containing('2027-01-04')->toArray())->toMatchArray(['week' => 1, 'year' => 2027])
        // A moment given in another timezone is placed by its Jakarta date: this is Monday 00:00 WIB.
        ->and(PlanVisitReportWeek::containing(Carbon::parse('2027-01-03T17:00:00Z'))->toArray())->toMatchArray(['week' => 1, 'year' => 2027, 'start' => '2027-01-04'])
        ->and(PlanVisitReportWeek::containing('2027-01-03T16:59:59Z')->toArray())->toMatchArray(['week' => 53, 'year' => 2026]);
});

test('without a plan the percentages and status are null', function (): void {
    $sales = $this->reportSales();
    $this->visitFor($sales, $this->reportOutlet(), '2026-12-08');

    $withVisit = $this->report->forUser($sales, $this->week)['summary'];
    $empty = $this->report->forUser($this->reportSales(), $this->week)['summary'];

    expect($withVisit)->toMatchArray([
        'total_plan' => 0,
        'extracall' => 1,
        'persen_plan_visit' => null,
        'persen_extracall' => null,
        'porsi_plan' => 0,
        'status' => null,
    ])
        ->and($empty)->toMatchArray([
            'total_plan' => 0,
            'plan_tervisit' => 0,
            'plan_tidak_tervisit' => 0,
            'extracall' => 0,
            'persen_plan_visit' => null,
            'persen_extracall' => null,
            'porsi_plan' => null,
            'status' => null,
        ]);
});

test('visits per day count distinct dealers, a dealer twice on one day once', function (): void {
    $sales = $this->reportSales();
    $first = $this->reportOutlet();
    $second = $this->reportOutlet();

    $this->visitFor($sales, $first, '2026-12-08');
    $this->visitFor($sales, $first, '2026-12-08');
    $this->visitFor($sales, $second, '2026-12-08');
    $this->visitFor($sales, $first, '2026-12-12');

    $perDay = array_column($this->report->forUser($sales, $this->week)['kunjungan_per_hari'], 'total', 'day');

    expect($perDay)->toBe([
        'Senin' => 0, 'Selasa' => 2, 'Rabu' => 0, 'Kamis' => 0, 'Jumat' => 0, 'Sabtu' => 1, 'Minggu' => 0,
    ]);
});

test('a visit an admin recorded without a check-in time still counts', function (): void {
    $sales = $this->reportSales();
    $outlet = $this->reportOutlet();

    $this->planFor($sales, $outlet, '2026-12-07', 'weekly');
    $this->visitFor($sales, $outlet, '2026-12-09')->forceFill(['check_in_time' => null, 'check_out_time' => null])->save();

    $data = $this->report->forUser($sales, $this->week);

    // The counts and the unvisited list use the same rule.
    expect($data['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 1, 'plan_tidak_tervisit' => 0])
        ->and($data['total_kunjungan'])->toBe(1)
        ->and($data['plan_belum_tervisit'])->toBe([]);
});

test('a dealer that no longer exists stays in the unvisited list with empty display fields', function (): void {
    $sales = $this->reportSales();
    $gone = $this->reportOutlet();
    $kept = $this->reportOutlet(null, ['nama_outlet' => 'TOKO MASIH ADA']);
    $goneId = $gone->id;

    $this->planFor($sales, $gone, '2026-12-07', 'weekly');
    $this->planFor($sales, $kept, '2026-12-07', 'weekly');
    $gone->forceDelete();

    $data = $this->report->forUser($sales, $this->week);

    // The list has as many items as the count, and the missing dealer comes last.
    expect($data['summary']['plan_tidak_tervisit'])->toBe(2)
        ->and($data['plan_belum_tervisit'])->toHaveCount(2)
        ->and($data['plan_belum_tervisit'][0]['nama_outlet'])->toBe('TOKO MASIH ADA')
        ->and($data['plan_belum_tervisit'][1])->toBe([
            'target_type' => 'outlet',
            'id' => $goneId,
            'kode_outlet' => null,
            'nama_outlet' => null,
            'distric' => null,
        ]);
});

test('week 53 ends on sunday 23:59:59 and an outlet and a register sharing an id stay apart', function (): void {
    // ISO week 53 of 2026: Monday 28 December 2026 to Sunday 3 January 2027.
    $week = PlanVisitReportWeek::fromIso(2026, 53);
    $sales = $this->reportSales();
    $org = $this->reportHierarchy();
    $outlet = $this->reportOutlet($org);
    $register = Register::factory()->create($org + ['id' => $outlet->id]);
    $nextWeekOutlet = $this->reportOutlet($org);

    expect($register->id)->toBe($outlet->id)
        ->and($week->toArray())->toMatchArray(['week' => 53, 'year' => 2026, 'start' => '2026-12-28', 'end' => '2027-01-03']);

    // Both planned; only the outlet is visited, in the last second of the week.
    $this->planFor($sales, $outlet, '2026-12-28', 'weekly');
    $this->planFor($sales, $register, '2026-12-28', 'weekly');
    // Written straight to the table: the model casts tanggal_visit to a date and would drop the time.
    DB::table('visits')
        ->where('id', $this->visitFor($sales, $outlet, '2026-12-28')->id)
        ->update(['tanggal_visit' => '2027-01-03 23:59:59']);
    // One second later is Monday 00:00 of 2027-W01.
    DB::table('visits')
        ->where('id', $this->visitFor($sales, $nextWeekOutlet, '2026-12-28')->id)
        ->update(['tanggal_visit' => '2027-01-04 00:00:00']);

    expect(DB::table('visits')->where('user_id', $sales->id)->orderBy('tanggal_visit')->pluck('tanggal_visit')->all())
        ->toBe(['2027-01-03 23:59:59', '2027-01-04 00:00:00']);

    $data = $this->report->forUser($sales, $week);

    expect($data['summary'])->toMatchArray(['total_plan' => 2, 'plan_tervisit' => 1, 'plan_tidak_tervisit' => 1, 'extracall' => 0])
        ->and($data['plan_belum_tervisit'])->toHaveCount(1)
        ->and($data['plan_belum_tervisit'][0])->toMatchArray(['target_type' => 'register', 'id' => $register->id])
        ->and($data['kunjungan_per_hari'][6])->toBe(['date' => '2027-01-03', 'day' => 'Minggu', 'total' => 1])
        ->and($data['total_kunjungan'])->toBe(1);

    $nextWeek = $this->report->forUser($sales, PlanVisitReportWeek::fromIso(2027, 1));

    expect($nextWeek['week'])->toMatchArray(['week' => 1, 'year' => 2027, 'start' => '2027-01-04'])
        ->and($nextWeek['summary'])->toMatchArray(['total_plan' => 0, 'extracall' => 1])
        ->and($nextWeek['kunjungan_per_hari'][0]['total'])->toBe(1);
});

test('a visit counts from check-in, before check-out', function (): void {
    $sales = $this->reportSales();
    $outlet = $this->reportOutlet();

    $this->planFor($sales, $outlet, '2026-12-07', 'weekly');
    $visit = $this->visitFor($sales, $outlet, '2026-12-09');

    expect($visit->fresh()->check_out_time)->toBeNull()
        ->and($this->report->forUser($sales, $this->week)['summary']['plan_tervisit'])->toBe(1);
});

test('lead and noo targets count as dealers unless System Settings exclude them', function (): void {
    $sales = $this->reportSales();
    $org = $this->reportHierarchy();
    $lead = Register::factory()->create($org + ['nama_outlet' => 'CALON TOKO']);
    $outlet = $this->reportOutlet($org);

    $this->planFor($sales, $lead, '2026-12-07', 'weekly');
    $this->planFor($sales, $outlet, '2026-12-07', 'weekly');
    $this->visitFor($sales, $lead, '2026-12-09');

    $withRegisters = $this->report->forUser($sales, $this->week);

    expect($withRegisters['summary'])->toMatchArray(['total_plan' => 2, 'plan_tervisit' => 1]);

    $global = SystemSetting::factory()->global()->create(['report_include_registers' => false]);
    $outletsOnly = $this->report->forUser($sales, $this->week);

    expect($outletsOnly['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 0, 'extracall' => 0])
        ->and($outletsOnly['total_kunjungan'])->toBe(0)
        ->and(array_column($outletsOnly['plan_belum_tervisit'], 'target_type'))->toBe(['outlet']);

    $global->update(['report_include_registers' => true]);
    $this->planFor($sales, Register::factory()->create($org + ['nama_outlet' => 'AAA LEAD']), '2026-12-07', 'weekly');

    expect(array_column($this->report->forUser($sales, $this->week)['plan_belum_tervisit'], 'target_type'))
        ->toBe(['register', 'outlet']);
});

test('a percentage is rounded once from the exact ratio, half up', function (int $part, int $whole, ?int $expected): void {
    expect(PlanVisitWeeklyReport::percent($part, $whole))->toBe($expected);
})->with([
    // One decimal first and then a whole number would give 39, 90 and 32.
    '5/13 = 38.46' => [5, 13, 38],
    '17/19 = 89.47' => [17, 19, 89],
    '17/54 = 31.48' => [17, 54, 31],
    '8/13 = 61.54' => [8, 13, 62],
    '26/29 = 89.66' => [26, 29, 90],
    '23/33 = 69.70' => [23, 33, 70],
    '34/49 = 69.39' => [34, 49, 69],
    'exactly half goes up: 1/8 = 12.5' => [1, 8, 13],
    'exactly half goes up: 57/200 = 28.5' => [57, 200, 29],
    '1/3' => [1, 3, 33],
    '2/3' => [2, 3, 67],
    'nothing' => [0, 7, 0],
    'all' => [7, 7, 100],
    'more than all' => [20, 15, 133],
    'no denominator' => [3, 0, null],
]);

test('status is decided on the displayed whole number', function (int $visited, int $plan, int $percent, string $status, string $color): void {
    $metrics = PlanVisitWeeklyReport::metrics($plan, $visited, 0);

    expect($metrics['persen_plan_visit'])->toBe($percent)
        ->and($metrics['status']['key'])->toBe($status)
        ->and($metrics['status']['color'])->toBe($color)
        ->and(PlanVisitWeeklyReport::statusColorFor($metrics['persen_plan_visit']))->toBe($color);
})->with([
    // 89.47 shows 89: still Siap-siap.
    '89.4x' => [17, 19, 89, 'siap_siap', 'warning'],
    // 89.66 shows 90, so it is Tercapai: a displayed 90% is never amber.
    '89.5x' => [26, 29, 90, 'tercapai', 'success'],
    'exactly 90' => [9, 10, 90, 'tercapai', 'success'],
    // 69.39 shows 69: Perlu perhatian.
    '69.3x' => [34, 49, 69, 'perlu_perhatian', 'danger'],
    // 69.70 shows 70, so it is Siap-siap: a displayed 70% is never red.
    '69.5x' => [23, 33, 70, 'siap_siap', 'warning'],
    'exactly 70' => [7, 10, 70, 'siap_siap', 'warning'],
    '100' => [10, 10, 100, 'tercapai', 'success'],
    '0' => [0, 10, 0, 'perlu_perhatian', 'danger'],
]);

test('status follows the default thresholds when nothing is configured', function (): void {
    expect(PlanVisitWeeklyReport::statusFor(100))->toBe(['key' => 'tercapai', 'label' => 'Tercapai', 'color' => 'success'])
        ->and(PlanVisitWeeklyReport::statusFor(90)['key'])->toBe('tercapai')
        ->and(PlanVisitWeeklyReport::statusFor(89)['key'])->toBe('siap_siap')
        ->and(PlanVisitWeeklyReport::statusFor(70)['key'])->toBe('siap_siap')
        ->and(PlanVisitWeeklyReport::statusFor(69))->toBe(['key' => 'perlu_perhatian', 'label' => 'Perlu perhatian', 'color' => 'danger'])
        ->and(PlanVisitWeeklyReport::statusFor(0)['key'])->toBe('perlu_perhatian')
        ->and(PlanVisitWeeklyReport::statusFor(null))->toBeNull()
        ->and(PlanVisitWeeklyReport::statusColorFor(83))->toBe('warning')
        ->and(PlanVisitWeeklyReport::statusColorFor(null))->toBe('gray');
});

test('status follows the thresholds of the Global System Setting', function (): void {
    SystemSetting::factory()->global()->create(['report_status_success_min' => 50, 'report_status_warning_min' => 30]);

    // Keys and labels stay fixed; only the minimums move.
    expect(PlanVisitWeeklyReport::statusFor(60))->toBe(['key' => 'tercapai', 'label' => 'Tercapai', 'color' => 'success'])
        ->and(PlanVisitWeeklyReport::statusFor(49)['key'])->toBe('siap_siap')
        ->and(PlanVisitWeeklyReport::statusFor(30)['key'])->toBe('siap_siap')
        ->and(PlanVisitWeeklyReport::statusFor(29)['key'])->toBe('perlu_perhatian');
});

test('porsi plan has its own colour thresholds', function (): void {
    // Default: >= 70 green, 50 to 69 amber, below 50 red. The mockup's 94 and 78 are green, 43 is red.
    expect(PlanVisitWeeklyReport::porsiColorFor(94))->toBe('success')
        ->and(PlanVisitWeeklyReport::porsiColorFor(78))->toBe('success')
        ->and(PlanVisitWeeklyReport::porsiColorFor(70))->toBe('success')
        ->and(PlanVisitWeeklyReport::porsiColorFor(69))->toBe('warning')
        ->and(PlanVisitWeeklyReport::porsiColorFor(50))->toBe('warning')
        ->and(PlanVisitWeeklyReport::porsiColorFor(49))->toBe('danger')
        ->and(PlanVisitWeeklyReport::porsiColorFor(43))->toBe('danger')
        ->and(PlanVisitWeeklyReport::porsiColorFor(null))->toBe('gray')
        // The same 78 is amber as a plan visit status.
        ->and(PlanVisitWeeklyReport::statusColorFor(78))->toBe('warning');

    SystemSetting::factory()->global()->create(['report_porsi_success_min' => 80, 'report_porsi_warning_min' => 0]);

    expect(PlanVisitWeeklyReport::porsiColorFor(78))->toBe('warning')
        ->and(PlanVisitWeeklyReport::porsiColorFor(80))->toBe('success');
});

test('each team row uses its own sales thresholds and the summary the viewer\'s', function (): void {
    $strictOrg = $this->reportHierarchy();
    $defaultOrg = $this->reportHierarchy();
    SystemSetting::factory()->global()->create();
    SystemSetting::factory()->forRegion($strictOrg['region_id'])->inheriting()->create([
        'badanusaha_id' => $strictOrg['badanusaha_id'], 'division_id' => $strictOrg['divisi_id'],
        'report_status_success_min' => 95, 'report_status_warning_min' => 85,
        'report_porsi_success_min' => 90, 'report_porsi_warning_min' => 80,
    ]);

    $strict = $this->reportSales($strictOrg, ['username' => 'strict']);
    $relaxed = $this->reportSales($defaultOrg, ['username' => 'relaxed']);

    // Both sales: 9 of 10 plans visited (90%), plus 1 extracall (porsi 90%).
    foreach ([[$strict, $strictOrg], [$relaxed, $defaultOrg]] as [$sales, $org]) {
        foreach (range(1, 10) as $i) {
            $outlet = $this->reportOutlet($org);
            $this->planFor($sales, $outlet, '2026-12-07', 'weekly');
            if ($i <= 9) {
                $this->visitFor($sales, $outlet, '2026-12-08');
            }
        }
        $this->visitFor($sales, $this->reportOutlet($org), '2026-12-08');
    }

    $rows = collect($this->report->forTeam($this->reportAdmin(), $this->week)['rows'])->keyBy('user.username');

    expect($rows['strict'])->toMatchArray(['persen_plan_visit' => 90, 'porsi_plan' => 90, 'porsi_color' => 'success'])
        ->and($rows['strict']['status']['key'])->toBe('siap_siap')
        ->and($rows['relaxed'])->toMatchArray(['persen_plan_visit' => 90, 'porsi_plan' => 90, 'porsi_color' => 'success'])
        ->and($rows['relaxed']['status']['key'])->toBe('tercapai');

    // The summary (90%) follows the viewer: an admin of the strict region sees Siap-siap,
    // an admin without an assignment sees the Global rules (Tercapai).
    $strictViewer = $this->reportAdmin('all', $strictOrg);

    expect($this->report->forTeam($strictViewer, $this->week)['summary']['status']['key'])->toBe('siap_siap')
        ->and($this->report->forTeam($this->reportAdmin(), $this->week)['summary']['status']['key'])->toBe('tercapai')
        // The sales' own report uses the sales' rules.
        ->and($this->report->forUser($strict, $this->week)['summary']['status']['key'])->toBe('siap_siap');
});

test('include registers off for one cluster leaves out only that cluster\'s LEAD/NOO', function (): void {
    $offOrg = $this->reportHierarchy();
    $onOrg = $this->reportHierarchy();
    SystemSetting::factory()->forCluster($offOrg['cluster_id'])->inheriting()->create([
        'badanusaha_id' => $offOrg['badanusaha_id'], 'division_id' => $offOrg['divisi_id'], 'region_id' => $offOrg['region_id'],
        'report_include_registers' => false,
    ]);

    $off = $this->reportSales($offOrg, ['username' => 'off']);
    $on = $this->reportSales($onOrg, ['username' => 'on']);

    foreach ([[$off, $offOrg], [$on, $onOrg]] as [$sales, $org]) {
        $this->planFor($sales, Register::factory()->create($org), '2026-12-07', 'weekly');
        $this->planFor($sales, $this->reportOutlet($org), '2026-12-07', 'weekly');
        $this->visitFor($sales, Register::factory()->create($org), '2026-12-08');
    }

    $rows = collect($this->report->forTeam($this->reportAdmin(), $this->week)['rows'])->keyBy('user.username');

    expect($rows['off'])->toMatchArray(['total_plan' => 1, 'extracall' => 0])
        ->and($rows['off']['kunjungan_per_hari']['selasa'])->toBe(0)
        ->and($rows['on'])->toMatchArray(['total_plan' => 2, 'extracall' => 1])
        ->and($this->report->forUser($off, $this->week)['summary']['total_plan'])->toBe(1);
});

test('the team report has one row per sales and sums them', function (): void {
    $org = $this->reportHierarchy();
    $admin = $this->reportAdmin();
    $boss = $this->reportSales($org, ['nama_lengkap' => 'BOSS']);
    $tedy = $this->reportSales($org, ['nama_lengkap' => 'TEDY', 'username' => 'tedy.b', 'tm_id' => $boss->id]);
    $adi = $this->reportSales($org, ['nama_lengkap' => 'ADI', 'username' => 'adi.putro']);
    $idle = $this->reportSales($org, ['nama_lengkap' => 'IDLE']);
    $shared = $this->reportOutlet($org);
    $other = $this->reportOutlet($org);
    $extra = $this->reportOutlet($org);

    // Both sales plan the same dealer: it counts once for each of them.
    $this->planFor($tedy, $shared, '2026-12-07', 'weekly');
    $this->visitFor($tedy, $shared, '2026-12-07');
    $this->planFor($adi, $shared, '2026-12-07', 'weekly');
    $this->planFor($adi, $other, '2026-12-09');
    $this->visitFor($adi, $other, '2026-12-10');
    $this->visitFor($adi, $extra, '2026-12-10');
    $this->visitFor($adi, $extra, '2026-12-12');

    $data = $this->report->forTeam($admin, $this->week);

    expect($data['summary'])->toMatchArray([
        'sales_count' => 2,
        'total_plan' => 3,
        'plan_tervisit' => 1,
        'plan_tidak_tervisit' => 2,
        'extracall' => 2,
        'persen_plan_visit' => 33,
        'persen_extracall' => 67,
        'porsi_plan' => 33,
        'status' => ['key' => 'perlu_perhatian', 'label' => 'Perlu perhatian', 'color' => 'danger'],
    ])
        // Highest % plan visit first; sales without plan or visit are left out.
        ->and(array_map(fn (array $row): string => $row['user']['username'], $data['rows']))->toBe(['tedy.b', 'adi.putro'])
        ->and($data['rows'][0])->toMatchArray([
            'user' => ['id' => $tedy->id, 'username' => 'tedy.b', 'nama_lengkap' => 'TEDY'],
            'atasan' => ['id' => $boss->id, 'nama_lengkap' => 'BOSS'],
            'total_plan' => 1,
            'plan_tervisit' => 1,
            'persen_plan_visit' => 100,
            'status' => ['key' => 'tercapai', 'label' => 'Tercapai', 'color' => 'success'],
            'kunjungan_per_hari' => ['senin' => 1, 'selasa' => 0, 'rabu' => 0, 'kamis' => 0, 'jumat' => 0, 'sabtu' => 0, 'minggu' => 0],
        ])
        ->and($data['rows'][0]['clusters'])->toHaveCount(1)
        ->and($data['rows'][0]['clusters'][0]['id'])->toBe($org['cluster_id'])
        ->and($data['rows'][1])->toMatchArray([
            // A user without a superior is its own `tm_id` (existing behaviour), so it shows itself.
            'atasan' => ['id' => $adi->id, 'nama_lengkap' => 'ADI'],
            'total_plan' => 2,
            'plan_tervisit' => 0,
            'plan_tidak_tervisit' => 2,
            'extracall' => 2,
            'persen_plan_visit' => 0,
            'persen_extracall' => 100,
            'porsi_plan' => 0,
        ])
        ->and($data['rows'][1]['kunjungan_per_hari'])->toMatchArray(['kamis' => 2, 'sabtu' => 1])
        ->and($idle->exists)->toBeTrue();
});

test('the report carries the week, timezone, current week and a timestamp', function (): void {
    $data = $this->report->forUser($this->reportSales(), PlanVisitReportWeek::fromIso(2026, 48));

    expect($data['week'])->toBe([
        'week' => 48,
        'year' => 2026,
        'start' => '2026-11-23',
        'end' => '2026-11-29',
        'label' => 'Week 48 · 23 – 29 Nov 2026',
        'locked' => true,
        'locked_at' => '2026-11-30T00:00:00+07:00',
    ])
        ->and($data['timezone'])->toBe('Asia/Jakarta')
        ->and($data['current_week'])->toBe(['week' => 50, 'year' => 2026])
        ->and($data['as_of'])->toBe('2026-12-09T10:00:00+07:00');
});
