<?php

use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\User;
use App\Models\Visit;
use App\Support\PlanVisitMatcher;
use Carbon\Carbon;

function matcherWeeklyPlan(User $user, Outlet $outlet, Carbon $monday): PlanVisit
{
    return PlanVisit::create(array_merge(
        PlanVisit::schedulePayload($monday, 'weekly'),
        [
            'user_id' => $user->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $outlet->id,
        ]
    ));
}

it('does not match the previous weekly plan on monday', function () {
    $user = User::factory()->create();
    $outlet = Outlet::factory()->create();
    $lastMonday = Carbon::parse('2026-08-17')->startOfDay();
    $thisMonday = Carbon::parse('2026-08-24')->startOfDay();

    $lastWeek = matcherWeeklyPlan($user, $outlet, $lastMonday);
    $thisWeek = matcherWeeklyPlan($user, $outlet, $thisMonday);

    $matches = PlanVisitMatcher::availablePlans(
        $user->id,
        Outlet::class,
        $thisMonday,
    )->where('visitable_id', $outlet->id)->get();

    expect($matches->pluck('id')->all())->toBe([$thisWeek->id])
        ->and(PlanVisitMatcher::shouldMarkPlanned($user->id, Outlet::class, $outlet->id, $thisMonday))->toBeTrue();

    $visit = Visit::withoutEvents(fn () => Visit::create([
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => $thisMonday->toDateString(),
        'tipe_visit' => 'PLANNED',
        'check_in_time' => $thisMonday->copy()->setTime(10, 0),
        'latlong_in' => '0,0',
    ]));

    expect(PlanVisitMatcher::realizePlans($visit))->toBeTrue();

    expect($thisWeek->fresh()->realized_visit_id)->toBe($visit->id)
        ->and($lastWeek->fresh()->realized_at)->toBeNull();
});

it('counts a PLANNED visit in the week as the one planned visit of its week, whichever plan old data linked it to', function () {
    $user = User::factory()->create();
    $outlet = Outlet::factory()->create();
    $lastMonday = Carbon::parse('2026-08-17')->startOfDay();
    $thisMonday = Carbon::parse('2026-08-24')->startOfDay();

    $lastWeek = matcherWeeklyPlan($user, $outlet, $lastMonday);
    matcherWeeklyPlan($user, $outlet, $thisMonday);

    $mondayVisit = Visit::withoutEvents(fn () => Visit::create([
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => $thisMonday->toDateString(),
        'tipe_visit' => 'PLANNED',
        'check_in_time' => $thisMonday->copy()->setTime(10, 0),
        'latlong_in' => '0,0',
    ]));
    $lastWeek->markAsRealized($mondayVisit, $thisMonday->copy()->setTime(10, 0));

    expect(PlanVisitMatcher::shouldMarkPlanned($user->id, Outlet::class, $outlet->id, $thisMonday->copy()->addDays(3)))->toBeFalse()
        // The Monday visit itself still counts as planned.
        ->and(PlanVisitMatcher::shouldMarkPlanned($user->id, Outlet::class, $outlet->id, $thisMonday, $mondayVisit->id))->toBeTrue();
});

it('realizes a weekly plan when an orphan planned visit is saved', function () {
    $user = User::factory()->create();
    $outlet = Outlet::factory()->create();
    $monday = Carbon::parse('2026-08-24')->startOfDay();

    $plan = matcherWeeklyPlan($user, $outlet, $monday);

    $visit = Visit::withoutEvents(fn () => Visit::create([
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => $monday->copy()->addDays(4)->toDateString(),
        'tipe_visit' => 'PLANNED',
        'check_in_time' => $monday->copy()->addDays(4)->setTime(14, 0),
        'latlong_in' => '0,0',
    ]));

    expect($plan->fresh()->realized_at)->toBeNull();

    $visit->update(['laporan_visit' => 'done']);

    expect($plan->fresh()->realized_visit_id)->toBe($visit->id)
        ->and($visit->fresh()->load('realizedPlanVisit')->plannedScheduleLabel())->toBe('Weekly');
});
