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

uses(TestCase::class, DatabaseTruncation::class);

beforeEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Needs MySQL: two connections and InnoDB row locks.');
    }

    config(['database.connections.second' => config('database.connections.'.DB::getDefaultConnection())]);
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

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

    try {
        expect(fn () => PlanVisit::createOrRestoreForPeriod([
            'user_id' => $this->sales->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $this->outlet->id,
            ...PlanVisit::schedulePayload('2026-11-24'),
        ]))->toThrow(PlanVisitBusyException::class);
    } finally {
        DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        $second->rollBack();
    }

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
    DB::connection('second')->statement('SET SESSION innodb_lock_wait_timeout = 1');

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
