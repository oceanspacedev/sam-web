<?php

use App\Http\Middleware\RateLimitUploads;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\Visit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsPlanVisitReportData;
use Tests\TestCase;

uses(TestCase::class, DatabaseTruncation::class, BuildsPlanVisitReportData::class);

beforeEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Needs MySQL and two connections to test InnoDB row locks.');
    }

    config(['database.connections.second' => config('database.connections.'.DB::getDefaultConnection())]);
    $this->lockWait = DB::selectOne('select @@innodb_lock_wait_timeout as seconds')->seconds;
    DB::statement('set session innodb_lock_wait_timeout = 1');

    $org = $this->reportHierarchy();
    $this->sales = $this->reportSales($org);
    $this->outlet = $this->reportOutlet($org, ['latlong' => '-6.2000,106.8166', 'radius' => 100]);
});

afterEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        return;
    }

    DB::connection('second')->rollBack();
    DB::purge('second');
    DB::statement('set session innodb_lock_wait_timeout = '.(int) $this->lockWait);
    $this->truncateTablesForAllConnections();
});

test('app plan creation waits for the sales lock and then sees the committed plan', function (): void {
    $firstDate = today()->addWeeks(2)->startOfWeek();
    $secondDate = $firstDate->copy()->addDay();
    $submit = fn () => $this->actingAs($this->sales, 'sanctum')->postJson('/api/planvisit', [
        'outlet_id' => $this->outlet->id,
        'tanggal_visit' => $secondDate->toDateString(),
    ]);

    $other = DB::connection('second');
    $other->beginTransaction();
    $other->table('users')->where('id', $this->sales->id)->lockForUpdate()->value('id');
    $planId = $other->table('plan_visits')->insertGetId([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload($firstDate),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // The test's short MySQL timeout lets us observe the blocked request.
    // Different dates keep the period-key unique index from blocking it itself.
    $this->withoutExceptionHandling();
    expect($submit)->toThrow(QueryException::class, 'for update');
    $this->withExceptionHandling();
    $other->commit();

    $submit()->assertStatus(400)
        ->assertJsonPath('data.reason', 'plan_week_conflict')
        ->assertJsonPath('data.existing_plan.id', $planId);
    expect(PlanVisit::query()->count())->toBe(1);
});

test('app check-in waits for the sales lock and then sees the committed visit', function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);
    $submit = fn () => $this->actingAs($this->sales, 'sanctum')->postJson('/api/visit/checkin', [
        'outlet_id' => $this->outlet->id,
        'latlong_in' => '-6.2000,106.8166',
        'tipe_visit' => 'EXTRACALL',
        'picture_visit' => UploadedFile::fake()->image('in.jpg', 800, 600),
    ]);

    $other = DB::connection('second');
    $other->beginTransaction();
    $other->table('users')->where('id', $this->sales->id)->lockForUpdate()->value('id');
    $visitId = $other->table('visits')->insertGetId([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        'tanggal_visit' => today()->toDateString(),
        'tipe_visit' => 'EXTRACALL',
        'check_in_time' => now(),
        'latlong_in' => '0,0',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withoutExceptionHandling();
    expect($submit)->toThrow(QueryException::class, 'for update');
    $this->withExceptionHandling();
    $other->commit();

    $submit()->assertStatus(400)->assertJsonPath('data.active_visit_id', $visitId);
    expect(Visit::query()->count())->toBe(1);
});
