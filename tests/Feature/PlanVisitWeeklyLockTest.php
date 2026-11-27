<?php

use App\Exceptions\PlanVisitWeekLockedException;
use App\Exports\PlanVisit\PlanVisitWeeklyReportExport;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\User;
use App\Support\PlanVisitReportWeek;
use App\Support\PlanVisitWeeklyReport;
use Carbon\Carbon;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

/*
 * Weekly lock at the cut-off (owner decision 2026-11-27). Week 48 of 2026:
 * Monday 23 – Sunday 29 Nov, locked at Wednesday 25 Nov 17:00 (Asia/Jakarta).
 * After the lock, P = the plans active at that moment.
 */

beforeEach(function (): void {
    $this->week = PlanVisitReportWeek::fromIso(2026, 48);
    $this->report = app(PlanVisitWeeklyReport::class);
    $this->org = $this->reportHierarchy();
    $this->sales = $this->reportSales($this->org);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Creates a plan at the given moment, as a request then would. */
function lockPlanAt(string $moment, User $sales, Outlet $outlet, string $date, string $scope = 'daily'): PlanVisit
{
    Carbon::setTestNow($moment);

    return PlanVisit::create([
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        ...PlanVisit::schedulePayload($date, $scope),
    ]);
}

function lockSummary(object $test, string $now): array
{
    Carbon::setTestNow($now);

    return $test->report->forUser($test->sales, $test->week);
}

test('the week is provisional until its lock, settles, and is final after that', function (): void {
    Carbon::setTestNow('2026-11-25 17:00:00');
    expect($this->week->lockHasPassed())->toBeFalse()
        ->and($this->week->isLocked())->toBeFalse()
        ->and($this->week->toArray())->toMatchArray(['locked' => false, 'locked_at' => '2026-11-25T17:00:00+07:00'])
        ->and($this->week->lockLabel())->toBe('Rabu 25 Nov 2026 17.00');

    // P is taken at the lock from here on, but the week is not shown final yet.
    Carbon::setTestNow('2026-11-25 17:00:00.000001');
    expect($this->week->lockHasPassed())->toBeTrue()
        ->and($this->week->isLocked())->toBeFalse();

    Carbon::setTestNow('2026-11-25 17:01:00');
    expect($this->week->isLocked())->toBeFalse();

    Carbon::setTestNow('2026-11-25 17:01:00.000001');
    expect($this->week->isLocked())->toBeTrue()
        ->and($this->week->toArray()['locked'])->toBeTrue();
});

test('a plan stamped before the lock but committed after it is re-stamped and never changes a final week', function (): void {
    $outlet = $this->reportOutlet($this->org);

    // An import chunk writes the row at 16:59:59 and commits at 17:00:05.
    \Illuminate\Support\Facades\DB::transaction(function () use ($outlet): void {
        lockPlanAt('2026-11-25 16:59:59', $this->sales, $outlet, '2026-11-27');
        Carbon::setTestNow('2026-11-25 17:00:05');
    });

    expect(PlanVisit::query()->value('created_at')->toDateTimeString())->toBe('2026-11-25 17:00:05')
        ->and(lockSummary($this, '2026-11-25 17:01:01')['summary']['total_plan'])->toBe(0);
});

test('a plan committed before the lock keeps its activation time', function (): void {
    $outlet = $this->reportOutlet($this->org);

    \Illuminate\Support\Facades\DB::transaction(function () use ($outlet): void {
        lockPlanAt('2026-11-25 16:59:58', $this->sales, $outlet, '2026-11-27');
        Carbon::setTestNow('2026-11-25 16:59:59');
    });

    expect(PlanVisit::query()->value('created_at')->toDateTimeString())->toBe('2026-11-25 16:59:58')
        ->and(lockSummary($this, '2026-11-25 17:01:01')['summary']['total_plan'])->toBe(1);
});

test('a plan made at the lock moment counts, one made a second later does not', function (): void {
    $atLock = $this->reportOutlet($this->org);
    $late = $this->reportOutlet($this->org);

    lockPlanAt('2026-11-25 17:00:00', $this->sales, $atLock, '2026-11-27');
    lockPlanAt('2026-11-25 17:00:01', $this->sales, $late, '2026-11-28');

    // The late plan stays out of the locked week; its visit is an extracall.
    $this->visitFor($this->sales, $late, '2026-11-28');
    $data = lockSummary($this, '2026-11-30 09:00:00');

    expect($data['week']['locked'])->toBeTrue()
        ->and($data['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 0, 'plan_tidak_tervisit' => 1, 'extracall' => 1])
        ->and(array_column($data['plan_belum_tervisit'], 'id'))->toBe([$atLock->id]);
});

test('a plan made or reactivated within the lock second but after the instant does not count', function (): void {
    $created = $this->reportOutlet($this->org);
    $restored = $this->reportOutlet($this->org);
    $moved = $this->reportOutlet($this->org);

    $deleted = lockPlanAt('2026-11-20 09:00:00', $this->sales, $restored, '2026-11-27');
    $later = lockPlanAt('2026-11-20 09:00:00', $this->sales, $moved, '2026-12-02');
    Carbon::setTestNow('2026-11-24 09:00:00');
    $deleted->delete();

    lockPlanAt('2026-11-25 17:00:00.500000', $this->sales, $created, '2026-11-28');
    PlanVisit::withTrashed()->findOrFail($deleted->id)->restore();
    $later->fresh()->update(['tanggal_visit' => '2026-11-28']);

    expect(PlanVisit::query()->where('user_id', $this->sales->id)->pluck('created_at')->map->toDateTimeString()->unique()->values()->all())
        ->toBe(['2026-11-25 17:00:01']);

    $data = lockSummary($this, '2026-11-30 09:00:00');

    expect($data['summary']['total_plan'])->toBe(0);
});

test('before the lock the week is live: a deleted plan drops out', function (): void {
    $kept = $this->reportOutlet($this->org);
    $removed = $this->reportOutlet($this->org);

    lockPlanAt('2026-11-20 09:00:00', $this->sales, $kept, '2026-11-26');
    $plan = lockPlanAt('2026-11-20 09:00:00', $this->sales, $removed, '2026-11-27');
    Carbon::setTestNow('2026-11-24 08:00:00');
    $plan->delete();

    $data = lockSummary($this, '2026-11-24 09:00:00');

    expect($data['week']['locked'])->toBeFalse()
        ->and($data['summary']['total_plan'])->toBe(1);
});

test('a plan deleted after the lock still counts and stays unvisited; one deleted before it does not', function (): void {
    $deletedAfter = $this->reportOutlet($this->org, ['nama_outlet' => 'HAPUS SESUDAH']);
    $deletedBefore = $this->reportOutlet($this->org, ['nama_outlet' => 'HAPUS SEBELUM']);

    $after = lockPlanAt('2026-11-20 09:00:00', $this->sales, $deletedAfter, '2026-11-27');
    $before = lockPlanAt('2026-11-20 09:00:00', $this->sales, $deletedBefore, '2026-11-27');

    Carbon::setTestNow('2026-11-25 16:59:59');
    $before->delete();
    Carbon::setTestNow('2026-11-25 17:00:00');
    $after->delete(); // exactly at the lock: not deleted before it

    $data = lockSummary($this, '2026-11-30 09:00:00');

    expect($data['summary'])->toMatchArray(['total_plan' => 1, 'plan_tidak_tervisit' => 1])
        ->and(array_column($data['plan_belum_tervisit'], 'nama_outlet'))->toBe(['HAPUS SESUDAH']);
});

test('restore after the lock counts only a plan that was active at the lock', function (): void {
    $wasActive = $this->reportOutlet($this->org);
    $wasDeleted = $this->reportOutlet($this->org);

    $active = lockPlanAt('2026-11-20 09:00:00', $this->sales, $wasActive, '2026-11-27');
    $deleted = lockPlanAt('2026-11-20 09:00:00', $this->sales, $wasDeleted, '2026-11-28');
    Carbon::setTestNow('2026-11-24 09:00:00');
    $deleted->delete();
    Carbon::setTestNow('2026-11-26 09:00:00');
    $active->delete();

    Carbon::setTestNow('2026-11-26 10:00:00');
    PlanVisit::withTrashed()->findOrFail($active->id)->restore();
    PlanVisit::withTrashed()->findOrFail($deleted->id)->restore();

    // Active at the lock: keeps its activation time. Deleted before it: active from the restore.
    expect(PlanVisit::findOrFail($active->id)->created_at->toDateTimeString())->toBe('2026-11-20 09:00:00')
        ->and(PlanVisit::findOrFail($deleted->id)->created_at->toDateTimeString())->toBe('2026-11-26 10:00:00');

    $data = lockSummary($this, '2026-11-30 09:00:00');

    expect($data['summary']['total_plan'])->toBe(1)
        ->and(array_column($data['plan_belum_tervisit'], 'id'))->toBe([$wasActive->id]);
});

test('a restore before the lock makes the plan count again', function (): void {
    $outlet = $this->reportOutlet($this->org);
    $plan = lockPlanAt('2026-11-20 09:00:00', $this->sales, $outlet, '2026-11-27');
    Carbon::setTestNow('2026-11-23 09:00:00');
    $plan->delete();
    Carbon::setTestNow('2026-11-24 09:00:00');
    PlanVisit::withTrashed()->findOrFail($plan->id)->restore();

    expect(lockSummary($this, '2026-11-30 09:00:00')['summary']['total_plan'])->toBe(1);
});

test('a plan of a locked week cannot be moved out of it; within the week, or before the lock, it can', function (): void {
    $outlet = $this->reportOutlet($this->org);
    $plan = lockPlanAt('2026-11-20 09:00:00', $this->sales, $outlet, '2026-11-24');

    Carbon::setTestNow('2026-11-25 12:00:00');
    $plan->update(['tanggal_visit' => '2026-11-26']); // before the lock
    expect($plan->fresh()->created_at->toDateTimeString())->toBe('2026-11-20 09:00:00');

    Carbon::setTestNow('2026-11-26 09:00:00');
    expect(fn () => $plan->fresh()->update(['tanggal_visit' => '2026-12-01']))
        ->toThrow(PlanVisitWeekLockedException::class, 'Plan minggu 23 – 29 Nov sudah terkunci sejak Rabu 17.00 dan tidak bisa dipindah ke minggu, outlet, atau sales lain. Hapus plan ini lalu buat plan baru.');
    expect(fn () => $plan->fresh()->update(['visitable_id' => $this->reportOutlet($this->org)->id]))->toThrow(PlanVisitWeekLockedException::class);
    expect(fn () => $plan->fresh()->update(['user_id' => $this->reportSales($this->org)->id]))->toThrow(PlanVisitWeekLockedException::class);

    // Same week, same target: allowed, still counted.
    $plan->fresh()->update(['schedule_scope' => 'weekly']);
    expect($plan->fresh()->period_start->toDateString())->toBe('2026-11-23')
        ->and(lockSummary($this, '2026-11-30 09:00:00')['summary']['total_plan'])->toBe(1);
});

test('a plan moved into a locked week does not count there', function (): void {
    $outlet = $this->reportOutlet($this->org);
    $plan = lockPlanAt('2026-11-20 09:00:00', $this->sales, $outlet, '2026-12-02');

    Carbon::setTestNow('2026-11-26 09:00:00');
    $plan->update(['tanggal_visit' => '2026-11-28']);

    expect($plan->fresh()->created_at->toDateTimeString())->toBe('2026-11-26 09:00:00')
        ->and(lockSummary($this, '2026-11-30 09:00:00')['summary']['total_plan'])->toBe(0);
});

test('future weeks stay live and plans made for them count', function (): void {
    $outlet = $this->reportOutlet($this->org);
    lockPlanAt('2026-11-26 09:00:00', $this->sales, $outlet, '2026-12-01');

    Carbon::setTestNow('2026-11-26 10:00:00');
    $next = $this->report->forUser($this->sales, PlanVisitReportWeek::fromIso(2026, 49));

    expect($next['week'])->toMatchArray(['locked' => false, 'locked_at' => '2026-12-02T17:00:00+07:00'])
        ->and($next['summary']['total_plan'])->toBe(1);
});

test('rows without created_at count as active before the lock', function (): void {
    $outlet = $this->reportOutlet($this->org);
    $plan = lockPlanAt('2026-11-20 09:00:00', $this->sales, $outlet, '2026-11-27');
    PlanVisit::query()->whereKey($plan->id)->toBase()->update(['created_at' => null]);

    expect(lockSummary($this, '2026-11-30 09:00:00')['summary']['total_plan'])->toBe(1);
});

test('the API, the team report and the Excel export use the locked plan set', function (): void {
    $kept = $this->reportOutlet($this->org);
    $late = $this->reportOutlet($this->org);
    lockPlanAt('2026-11-20 09:00:00', $this->sales, $kept, '2026-11-26');
    $this->visitFor($this->sales, $kept, '2026-11-26');
    lockPlanAt('2026-11-25 18:00:00', $this->sales, $late, '2026-11-28');
    $this->visitFor($this->sales, $late, '2026-11-28');

    Carbon::setTestNow('2026-11-30 09:00:00');

    $this->actingAs($this->sales, 'sanctum')
        ->getJson('/api/planvisit/report?week=48&year=2026')
        ->assertOk()
        ->assertJsonPath('data.week.locked', true)
        ->assertJsonPath('data.week.locked_at', '2026-11-25T17:00:00+07:00')
        ->assertJsonPath('data.summary.total_plan', 1)
        ->assertJsonPath('data.summary.plan_tervisit', 1)
        ->assertJsonPath('data.summary.extracall', 1)
        ->assertJsonPath('data.plan_belum_tervisit', []);

    $team = $this->report->forTeam($this->reportAdmin(), $this->week);
    $export = new PlanVisitWeeklyReportExport($team);
    $row = collect($export->array())->firstWhere(0, $this->sales->username);

    expect($team['summary'])->toMatchArray(['total_plan' => 1, 'plan_tervisit' => 1, 'extracall' => 1])
        ->and(array_slice($row, 4, 4))->toBe([1, 1, 0, 1])
        ->and($export->planStatusNote())->toStartWith('Final: plan yang aktif saat kunci 25-11-2026 17.00.');

    Carbon::setTestNow('2026-11-24 09:00:00');
    $provisional = new PlanVisitWeeklyReportExport($this->report->forTeam($this->reportAdmin(), $this->week));
    expect($provisional->planStatusNote())->toStartWith('Sementara: plan dikunci 25-11-2026 17.00');
});
