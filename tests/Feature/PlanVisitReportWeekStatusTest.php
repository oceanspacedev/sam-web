<?php

use App\Exports\PlanVisit\PlanVisitWeeklyReportExport;
use App\Support\PlanVisitReportWeek;
use App\Support\PlanVisitWeeklyReport;
use Carbon\Carbon;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

test('the report is provisional through Sunday and final at Monday midnight WIB', function (): void {
    $week = PlanVisitReportWeek::fromIso(2026, 48);
    $sales = $this->reportSales();
    $admin = $this->reportAdmin();
    $report = app(PlanVisitWeeklyReport::class);

    foreach (['2026-11-25 17:00:01', '2026-11-29 23:59:59.999999'] as $time) {
        Carbon::setTestNow($time);
        expect($week->toArray())->toMatchArray(['locked' => false, 'locked_at' => '2026-11-30T00:00:00+07:00']);
        expect((new PlanVisitWeeklyReportExport($report->forTeam($admin, $week)))->planStatusNote())->toBe('Sementara');
    }

    Carbon::setTestNow('2026-11-30 00:00:00');
    $this->actingAs($sales, 'sanctum')->getJson('/api/planvisit/report?week=48&year=2026')
        ->assertOk()
        ->assertJsonPath('data.week.locked', true)
        ->assertJsonPath('data.week.locked_at', '2026-11-30T00:00:00+07:00');
    expect((new PlanVisitWeeklyReportExport($report->forTeam($admin, $week)))->planStatusNote())->toBe('Final');
});

test('a final report counts active weekly and daily plans from the current rows', function (): void {
    Carbon::setTestNow('2026-11-26 09:00:00');
    $sales = $this->reportSales();
    $weekly = $this->planFor($sales, $this->reportOutlet(), '2026-11-23', 'weekly');
    $daily = $this->planFor($sales, $this->reportOutlet(), '2026-11-27');
    $week = PlanVisitReportWeek::fromIso(2026, 48);
    $report = app(PlanVisitWeeklyReport::class);

    Carbon::setTestNow('2026-11-30 09:00:00');
    expect($report->forUser($sales, $week)['summary']['total_plan'])->toBe(2);

    $weekly->delete();
    expect($report->forUser($sales, $week)['summary']['total_plan'])->toBe(1);

    $daily->delete();
    expect($report->forUser($sales, $week)['summary']['total_plan'])->toBe(0);
});
