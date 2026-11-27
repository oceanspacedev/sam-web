<?php

use App\Models\Outlet;
use App\Models\Role;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Duplicate weekly PLANNED visits: the repair in the 2026-07-25 migration
 * must only demote visits no plan points to, and check-ins of one user must
 * not run concurrently.
 */
afterEach(fn () => \Carbon\Carbon::setTestNow());

function repairUser(): User
{
    return User::factory()->create([
        'role_id' => Role::factory()->create(['can_access_web' => false])->id,
    ]);
}

function repairVisit(User $user, Outlet $outlet, string $date): Visit
{
    return Visit::withoutEvents(fn () => Visit::factory()->create([
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => $date,
        'tipe_visit' => 'PLANNED',
    ]));
}

function repairPlan(User $user, Outlet $outlet, string $scope, string $start, string $end, ?Visit $realizedBy): int
{
    return DB::table('plan_visits')->insertGetId([
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => $start,
        'schedule_scope' => $scope,
        'period_start' => $start,
        'period_end' => $end,
        'schedule_week' => 43,
        'schedule_year' => 2026,
        'realized_visit_id' => $realizedBy?->id,
        'realized_at' => $realizedBy ? $start.' 10:00:00' : null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function runPlannedDuplicateRepair(): void
{
    $migration = require database_path('migrations/2026_07_25_150000_unique_plan_visits_period_and_fix_double_planned.php');
    $method = new ReflectionMethod($migration, 'fixDoublePlannedVisits');
    $method->setAccessible(true);
    $method->invoke($migration);
}

it('keeps PLANNED visits that realize daily plans in the same week', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();

    $monday = repairVisit($user, $outlet, '2026-10-19');
    $thursday = repairVisit($user, $outlet, '2026-10-22');
    $mondayPlan = repairPlan($user, $outlet, 'daily', '2026-10-19', '2026-10-19', $monday);
    $thursdayPlan = repairPlan($user, $outlet, 'daily', '2026-10-22', '2026-10-22', $thursday);

    runPlannedDuplicateRepair();

    expect($monday->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($thursday->fresh()->tipe_visit)->toBe('PLANNED')
        ->and(DB::table('plan_visits')->where('id', $mondayPlan)->value('realized_visit_id'))->toBe($monday->id)
        ->and(DB::table('plan_visits')->where('id', $thursdayPlan)->value('realized_visit_id'))->toBe($thursday->id);
});

it('keeps a weekly plan linked to its own visit when a daily plan was realized earlier that week', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();

    // Tuesday visit realized the daily plan; an admin added a weekly plan later and Thursday realized it.
    $tuesday = repairVisit($user, $outlet, '2026-10-21');
    $thursday = repairVisit($user, $outlet, '2026-10-22');
    repairPlan($user, $outlet, 'daily', '2026-10-22', '2026-10-22', $tuesday);
    $weeklyPlan = repairPlan($user, $outlet, 'weekly', '2026-10-19', '2026-10-25', $thursday);

    runPlannedDuplicateRepair();

    expect($thursday->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($tuesday->fresh()->tipe_visit)->toBe('PLANNED')
        ->and(DB::table('plan_visits')->where('id', $weeklyPlan)->value('realized_visit_id'))->toBe($thursday->id);
});

it('demotes duplicate PLANNED visits that no plan points to', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();

    $linked = repairVisit($user, $outlet, '2026-08-27');
    $doubleSubmit = repairVisit($user, $outlet, '2026-08-27');
    repairPlan($user, $outlet, 'weekly', '2026-08-24', '2026-08-30', $linked);

    // Orphans only: the earliest stays PLANNED.
    $otherOutlet = Outlet::factory()->create();
    $firstOrphan = repairVisit($user, $otherOutlet, '2026-08-25');
    $secondOrphan = repairVisit($user, $otherOutlet, '2026-08-26');

    runPlannedDuplicateRepair();

    expect($linked->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($doubleSubmit->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and($firstOrphan->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($secondOrphan->fresh()->tipe_visit)->toBe('EXTRACALL');
});

it('rejects a second check-in after the first succeeds', function () {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(\App\Http\Middleware\RateLimitUploads::class);

    $user = User::factory()->create([
        'role_id' => Role::factory()->create(['can_access_web' => true, 'organizational_scope_level' => 'all'])->id,
    ]);
    $outlet = Outlet::factory()->create();
    $checkin = fn () => $this->actingAs($user, 'sanctum')->postJson('/api/visit/checkin', [
        'outlet_id' => $outlet->id,
        'latlong_in' => '-6.2000,106.8166',
        'tipe_visit' => 'EXTRACALL',
        'picture_visit' => UploadedFile::fake()->image('checkin.jpg', 800, 600),
    ]);

    $checkin()->assertOk();
    $checkin()->assertStatus(400)->assertJsonPath('data.active_visit_id', Visit::query()->sole()->id);
});

it('does not count a same-day PLANNED visit as free period for a second visit', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $first = repairVisit($user, $outlet, '2026-10-21');
    // The weekly plan exists but was opened again (e.g. re-uploaded) after the first visit.
    repairPlan($user, $outlet, 'weekly', '2026-10-19', '2026-10-25', null);

    expect(\App\Support\PlanVisitMatcher::shouldMarkPlanned($user->id, Outlet::class, $outlet->id, '2026-10-21'))->toBeFalse()
        ->and(\App\Support\PlanVisitMatcher::shouldMarkPlanned($user->id, Outlet::class, $outlet->id, '2026-10-21', $first->id))->toBeTrue();
});

it('preserves the realization time of both legacy plans when the visit is saved again', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $tuesdayPlan = repairPlan($user, $outlet, 'daily', '2026-10-21', '2026-10-21', null);
    $wednesdayPlan = repairPlan($user, $outlet, 'daily', '2026-10-22', '2026-10-22', null);

    $visit = Visit::factory()->create([
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => '2026-10-21',
        'tipe_visit' => 'PLANNED',
    ]);
    $plans = \App\Models\PlanVisit::query()->whereKey([$tuesdayPlan, $wednesdayPlan]);
    expect((clone $plans)->where('realized_visit_id', $visit->id)->count())->toBe(2);
    $realizedAt = (clone $plans)->orderBy('id')->pluck('realized_at')->all();

    $visit->update(['check_out_time' => now()]);

    expect($plans->orderBy('id')->pluck('realized_at')->all())->toEqual($realizedAt);
});

it('rejects an admin PLANNED visit without an open plan', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $used = repairVisit($user, $outlet, '2026-10-20');
    repairPlan($user, $outlet, 'weekly', '2026-10-19', '2026-10-25', $used);

    $data = ['tipe_visit' => 'PLANNED', 'user_id' => $user->id, 'visitable_type' => Outlet::class, 'visitable_id' => $outlet->id, 'tanggal_visit' => '2026-10-23'];

    expect(fn () => \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan($data))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    // EXTRACALL is always allowed, and the visit that realizes the plan can be edited.
    \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan(['tipe_visit' => 'EXTRACALL'] + $data);
    \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan(['tanggal_visit' => '2026-10-20'] + $data, $used);
    expect(true)->toBeTrue();
});

it('opens the old period when a realized plan is moved and re-matches its visit', function () {
    // Moves happen before the week's lock (Wednesday 17:00); a locked week keeps its plans.
    \Carbon\Carbon::setTestNow('2026-10-20 08:00:00');
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $visit = repairVisit($user, $outlet, '2026-10-20');
    $planId = repairPlan($user, $outlet, 'weekly', '2026-10-19', '2026-10-25', $visit);

    \App\Models\PlanVisit::findOrFail($planId)->update(['tanggal_visit' => '2026-10-28', 'schedule_scope' => 'weekly']);

    $plan = \App\Models\PlanVisit::findOrFail($planId);
    expect($plan->realized_visit_id)->toBeNull()
        ->and($plan->period_start->toDateString())->toBe('2026-10-26')
        ->and($visit->fresh()->tipe_visit)->toBe('EXTRACALL');
});

it('repair command restores linked EXTRACALL visits and keeps one PLANNED per day', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();

    $demoted = repairVisit($user, $outlet, '2026-07-21');
    DB::table('visits')->where('id', $demoted->id)->update(['tipe_visit' => 'EXTRACALL']);
    repairPlan($user, $outlet, 'daily', '2026-07-21', '2026-07-21', $demoted);

    $otherOutlet = Outlet::factory()->create();
    $first = Visit::withoutEvents(fn () => Visit::factory()->create(['user_id' => $user->id, 'visitable_type' => Outlet::class, 'visitable_id' => $otherOutlet->id, 'tanggal_visit' => '2026-10-21', 'tipe_visit' => 'PLANNED', 'check_in_time' => '2026-10-21 09:00:00']));
    $second = Visit::withoutEvents(fn () => Visit::factory()->create(['user_id' => $user->id, 'visitable_type' => Outlet::class, 'visitable_id' => $otherOutlet->id, 'tanggal_visit' => '2026-10-21', 'tipe_visit' => 'PLANNED', 'check_in_time' => '2026-10-21 09:00:00']));
    $secondsPlan = repairPlan($user, $otherOutlet, 'daily', '2026-10-22', '2026-10-22', $second);

    $this->artisan('visits:repair-planned', ['--dry-run' => true])->assertSuccessful();
    expect($demoted->fresh()->tipe_visit)->toBe('EXTRACALL');

    $this->artisan('visits:repair-planned')->assertSuccessful();

    expect($demoted->fresh()->tipe_visit)->toBe('PLANNED')
        // The linked visit is kept even though the orphan checked in first.
        ->and($first->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and($second->fresh()->tipe_visit)->toBe('PLANNED')
        ->and(DB::table('plan_visits')->where('id', $secondsPlan)->value('realized_visit_id'))->toBe($second->id);
});

it('re-matches a PLANNED visit an admin moves to another target', function () {
    $user = repairUser();
    $outletA = Outlet::factory()->create();
    $outletB = Outlet::factory()->create();
    $planA = repairPlan($user, $outletA, 'daily', '2026-10-19', '2026-10-19', null);
    $planB = repairPlan($user, $outletB, 'daily', '2026-10-19', '2026-10-19', null);

    $visit = Visit::factory()->create([
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outletA->id,
        'tanggal_visit' => '2026-10-19',
        'tipe_visit' => 'PLANNED',
    ]);
    expect(DB::table('plan_visits')->where('id', $planA)->value('realized_visit_id'))->toBe($visit->id);

    $visit->update(['visitable_id' => $outletB->id]);

    expect(DB::table('plan_visits')->where('id', $planA)->value('realized_visit_id'))->toBeNull()
        ->and(DB::table('plan_visits')->where('id', $planB)->value('realized_visit_id'))->toBe($visit->id)
        ->and($visit->fresh()->tipe_visit)->toBe('PLANNED');

    // Moved again to a target without a plan: it is no longer planned.
    $visit->update(['visitable_id' => Outlet::factory()->create()->id]);
    expect($visit->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and(DB::table('plan_visits')->where('id', $planB)->value('realized_visit_id'))->toBeNull();
});

it('lets admins edit other fields of a legacy PLANNED visit without a plan link', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $legacy = repairVisit($user, $outlet, '2026-03-02');

    \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan([
        'tipe_visit' => 'PLANNED',
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => '2026-03-02 00:00:00',
        'latlong_out' => '-6.2,106.8',
    ], $legacy);

    expect(true)->toBeTrue();
});

it('keeps a visit PLANNED when one of its plans moves but another still points to it', function () {
    // Moves happen before the week's lock (Wednesday 17:00); a locked week keeps its plans.
    \Carbon\Carbon::setTestNow('2026-10-20 08:00:00');
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $visit = repairVisit($user, $outlet, '2026-10-21');
    $daily = repairPlan($user, $outlet, 'daily', '2026-10-21', '2026-10-21', $visit);
    $weekly = repairPlan($user, $outlet, 'weekly', '2026-10-19', '2026-10-25', $visit);

    \App\Models\PlanVisit::findOrFail($weekly)->update(['tanggal_visit' => '2026-10-28', 'schedule_scope' => 'weekly']);

    expect($visit->fresh()->tipe_visit)->toBe('PLANNED')
        ->and(DB::table('plan_visits')->where('id', $daily)->value('realized_visit_id'))->toBe($visit->id)
        ->and(DB::table('plan_visits')->where('id', $weekly)->value('realized_visit_id'))->toBeNull();
});

it('rejects a second admin PLANNED visit on the same day across plan types', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $first = repairVisit($user, $outlet, '2026-10-21');
    repairPlan($user, $outlet, 'weekly', '2026-10-19', '2026-10-25', $first);
    repairPlan($user, $outlet, 'daily', '2026-10-21', '2026-10-21', null);

    $data = ['tipe_visit' => 'PLANNED', 'user_id' => $user->id, 'visitable_type' => Outlet::class, 'visitable_id' => $outlet->id, 'tanggal_visit' => '2026-10-21 14:00:00'];

    expect(fn () => \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan($data))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    // The first visit itself can still be saved.
    \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan($data, $first);
});

it('shows a Friday daily plan for Monday and keeps its link when an admin moves the visit within the ISO week', function () {
    $user = repairUser();
    $outlet = Outlet::factory()->create();
    $visit = repairVisit($user, $outlet, '2026-10-21');
    $planId = repairPlan($user, $outlet, 'daily', '2026-10-23', '2026-10-23', null);

    $data = ['tipe_visit' => 'PLANNED', 'user_id' => $user->id, 'visitable_type' => Outlet::class, 'visitable_id' => $outlet->id];

    $monday = '2026-10-19';
    expect(\App\Support\VisitTargetSelectOptions::plannedVisitableIdsForDate($user->id, Outlet::class, $monday, $visit->id))
        ->toBe([$outlet->id]);
    \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan(['tanggal_visit' => $monday] + $data, $visit);
    $visit->update(['tanggal_visit' => $monday]);
    $plan = \App\Models\PlanVisit::findOrFail($planId);
    expect($plan->realized_visit_id)->toBe($visit->id);

    $sunday = '2026-10-25';
    \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan(['tanggal_visit' => $sunday] + $data, $visit);
    $visit->update(['tanggal_visit' => $sunday]);
    expect($visit->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe($visit->id)
        ->and($plan->fresh()->realized_at->eq($plan->realized_at))->toBeTrue()
        ->and(\App\Support\VisitTargetSelectOptions::plannedVisitableIdsForDate($user->id, Outlet::class, $sunday))->toBe([]);

    // Next week has no plan.
    expect(fn () => \App\Filament\Resources\Visits\VisitResource::assertPlannedIsBackedByPlan(['tanggal_visit' => '2026-10-28'] + $data, $visit))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});
