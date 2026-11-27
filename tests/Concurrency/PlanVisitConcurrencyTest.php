<?php

use App\Exceptions\PlanVisitBusyException;
use App\Exceptions\PlanVisitWeekConflictException;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * Two real database connections on MySQL (InnoDB, REPEATABLE READ). These
 * cannot run inside RefreshDatabase's wrapping transaction, so this suite
 * migrates instead and commits for real. Skipped on SQLite.
 *
 * Run: vendor/bin/pest -c <phpunit config pointing at MySQL> tests/Concurrency
 */

uses(TestCase::class, DatabaseTruncation::class, \Tests\Concerns\BuildsPlanVisitReportData::class);

beforeEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Needs MySQL: two connections and InnoDB row locks.');
    }

    config(['database.connections.second' => config('database.connections.'.DB::getDefaultConnection())]);
    config(['plan_visit.lock_wait_seconds' => 1]);
    $this->sales = User::factory()->create();
    $this->outlet = Outlet::factory()->create();
});

afterEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        return;
    }

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    DB::connection('second')->rollBack();
    DB::purge('second');

    // These tests commit for real: leave nothing behind for later suites in the same run.
    $this->truncateTablesForAllConnections();
});

function concurrencyPlanRow(User $sales, Outlet $outlet, string $date): array
{
    return [
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'schedule_scope' => 'daily',
        'tanggal_visit' => $date,
        'period_start' => $date,
        'period_end' => $date,
        'created_at' => now(),
        'updated_at' => now(),
    ];
}

test('an import transaction with an older snapshot still sees a plan committed by another connection', function (): void {
    // Connection A: the import chunk transaction, with a read that fixes its snapshot.
    DB::beginTransaction();
    User::query()->whereKey($this->sales->id)->first();

    // Connection B: another request commits a plan for Tuesday.
    DB::connection('second')->table('plan_visits')->insert(concurrencyPlanRow($this->sales, $this->outlet, '2026-11-24'));

    // A's snapshot does not see it: this is what made the old check pass.
    expect(PlanVisit::query()->where('visitable_id', $this->outlet->id)->count())->toBe(0);

    expect(fn () => PlanVisit::createOrRestoreForPeriod([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-26'),
    ]))->toThrow(PlanVisitWeekConflictException::class, '(harian Selasa 24 Nov)');

    DB::commit();

    expect(PlanVisit::query()->where('visitable_id', $this->outlet->id)->count())->toBe(1);
});

test('a plan write waits for another write of the same sales and reports plan_busy when it times out', function (): void {
    $second = DB::connection('second');
    $second->beginTransaction();
    $second->table('users')->where('id', $this->sales->id)->lockForUpdate()->value('id');

    $started = microtime(true);

    try {
        expect(fn () => PlanVisit::createOrRestoreForPeriod([
            'user_id' => $this->sales->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $this->outlet->id,
            ...PlanVisit::schedulePayload('2026-11-24'),
        ]))->toThrow(PlanVisitBusyException::class);
    } finally {
        $second->rollBack();
    }

    // Bounded by plan_visit.lock_wait_seconds (1 here), not retried.
    expect(microtime(true) - $started)->toBeLessThan(2.5)
        ->and((int) DB::selectOne('SELECT @@innodb_lock_wait_timeout AS s')->s)->toBe(50);

    expect(PlanVisit::query()->count())->toBe(0);

    // Another sales is not held up by that lock.
    $second->beginTransaction();
    $second->table('users')->where('id', $this->sales->id)->lockForUpdate()->value('id');
    PlanVisit::createOrRestoreForPeriod([
        'user_id' => User::factory()->create()->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-24'),
    ]);
    $second->rollBack();

    expect(PlanVisit::query()->count())->toBe(1);
});

test('a visit of the sales waits until an uncommitted plan write (import chunk) commits', function (): void {
    // A: import chunk holds a new plan, not committed yet.
    DB::beginTransaction();
    PlanVisit::createOrRestoreForPeriod([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-24'),
    ]);

    // B: a check-in of the same sales cannot classify against the uncommitted plan; it waits.
    expect(fn () => (new Visit)->setConnection('second')->forceFill([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-11-24',
        'tipe_visit' => 'EXTRACALL',
        'check_in_time' => '2026-11-24 10:00:00',
        'latlong_in' => '0,0',
    ])->save())->toThrow(PlanVisitBusyException::class);

    DB::commit();

    expect(Visit::query()->count())->toBe(0);
});

test('a visit saved in an older snapshot still matches a plan committed by another connection', function (): void {
    DB::beginTransaction();
    PlanVisit::query()->count(); // A's snapshot

    DB::connection('second')->table('plan_visits')->insert(concurrencyPlanRow($this->sales, $this->outlet, '2026-11-24'));

    $visit = Visit::create([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-11-24',
        'tipe_visit' => 'EXTRACALL',
        'check_in_time' => '2026-11-24 10:00:00',
        'latlong_in' => '0,0',
    ]);

    DB::commit();

    expect($visit->fresh()->tipe_visit)->toBe('PLANNED')
        ->and(PlanVisit::query()->value('realized_visit_id'))->toBe($visit->id);
});

test('inside a caller transaction a lock timeout is left to that transaction (fails as a unit)', function (): void {
    $second = DB::connection('second');
    $second->beginTransaction();
    $second->table('users')->where('id', $this->sales->id)->lockForUpdate()->value('id');

    DB::beginTransaction(); // the import chunk

    try {
        expect(fn () => PlanVisit::createOrRestoreForPeriod([
            'user_id' => $this->sales->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $this->outlet->id,
            ...PlanVisit::schedulePayload('2026-11-24'),
        ]))->toThrow(\Illuminate\Database\DeadlockException::class);
    } finally {
        $second->rollBack();
    }
});

test('the check-in checks run under the sales lock: a check-in waits for an uncommitted visit, then sees it', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    \Illuminate\Support\Facades\Storage::fake('s3');
    $this->withoutMiddleware(\App\Http\Middleware\RateLimitUploads::class);

    $org = $this->reportHierarchy();
    $sales = $this->reportSales($org);
    $first = $this->reportOutlet($org, ['nama_outlet' => 'TOKO PERTAMA']);
    $second = $this->reportOutlet($org);
    $checkin = fn () => $this->actingAs($sales, 'sanctum')->postJson('/api/visit/checkin', [
        'outlet_id' => $second->id,
        'latlong_in' => '-6.2000,106.8166',
        'tipe_visit' => 'EXTRACALL',
        'picture_visit' => \Illuminate\Http\UploadedFile::fake()->image('in.jpg', 800, 600),
    ]);

    // B: another check-in of this sales, not committed yet (no check-out).
    $b = DB::connection('second');
    $b->beginTransaction();
    $b->table('users')->where('id', $sales->id)->lockForUpdate()->value('id');
    $b->table('visits')->insert([
        'user_id' => $sales->id, 'visitable_type' => Outlet::class, 'visitable_id' => $first->id,
        'tanggal_visit' => today()->toDateString(), 'tipe_visit' => 'EXTRACALL',
        'check_in_time' => now(), 'latlong_in' => '0,0', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $checkin()->assertStatus(400)->assertJsonPath('meta.message', 'Check-in sebelumnya masih diproses. Coba lagi sebentar.');

    $b->commit();

    $checkin()->assertStatus(400)->assertJsonPath('meta.message', 'Belum check out dari TOKO PERTAMA');
    expect(Visit::query()->count())->toBe(1);
});

test('an import transaction with an older snapshot still sees a visit committed by another connection', function (): void {
    DB::beginTransaction();
    User::query()->whereKey($this->sales->id)->first();

    // B: a check-in commits a visit for Tuesday.
    DB::connection('second')->table('visits')->insert([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-11-24',
        'tipe_visit' => 'EXTRACALL',
        'check_in_time' => '2026-11-24 10:00:00',
        'latlong_in' => '0,0',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Visit::query()->count())->toBe(0); // A's snapshot

    expect(fn () => PlanVisit::createOrRestoreForPeriod([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-26'),
    ]))->toThrow(\App\Exceptions\PlanVisitAlreadyVisitedException::class, '(Selasa 24 Nov)');

    DB::commit();

    expect(PlanVisit::query()->count())->toBe(0);
});

test('a plan write waits until an uncommitted visit of the sales commits', function (): void {
    // A: a visit (check-in or admin web) in an open transaction.
    DB::beginTransaction();
    (new Visit)->forceFill([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-11-24',
        'tipe_visit' => 'EXTRACALL',
        'check_in_time' => '2026-11-24 10:00:00',
        'latlong_in' => '0,0',
    ])->save();

    // B: an import or the app plans that outlet for the same week; it must wait for the visit.
    expect(fn () => (new PlanVisit)->setConnection('second')->forceFill([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-26'),
    ])->save())->toThrow(PlanVisitBusyException::class);

    DB::commit();

    expect(PlanVisit::query()->count())->toBe(0);
});

test('an import that commits after the lock cannot change the final P of that week', function (): void {
    $week = \App\Support\PlanVisitReportWeek::fromIso(2026, 48); // lock: Wed 25 Nov 17:00

    // A: the import chunk writes the plan at 16:59:59 and is still open at the lock.
    \Carbon\Carbon::setTestNow('2026-11-25 16:59:59');
    DB::beginTransaction();
    PlanVisit::createOrRestoreForPeriod([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-27'),
    ]);

    // B: a report read after the lock does not see the uncommitted plan.
    \Carbon\Carbon::setTestNow('2026-11-25 17:00:01');
    $seenByB = DB::connection('second')->table('plan_visits')->count();

    // A commits at 17:00:05: the activation is re-stamped to the commit.
    \Carbon\Carbon::setTestNow('2026-11-25 17:00:05');
    DB::commit();

    \Carbon\Carbon::setTestNow('2026-11-25 17:01:01');
    $final = app(\App\Support\PlanVisitWeeklyReport::class)->forUser($this->sales, $week);
    \Carbon\Carbon::setTestNow();

    expect($seenByB)->toBe(0)
        ->and(PlanVisit::query()->value('created_at')->toDateTimeString())->toBe('2026-11-25 17:00:05')
        ->and($final['week']['locked'])->toBeTrue()
        ->and($final['summary']['total_plan'])->toBe(0);
});
