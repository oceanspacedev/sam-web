<?php

use App\Enums\OperationalStatus;
use App\Exceptions\PlanVisitRuleException;
use App\Models\Outlet;
use App\Models\OutletRequest;
use App\Models\PlanVisit;
use App\Models\Register;
use App\Models\Visit;
use App\Services\OutletRequests\OutletWriter;
use App\Services\OutletRequests\PlanFollowUp;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    // Monday of ISO week 52, 2026.
    Carbon::setTestNow('2026-12-21 09:00:00');

    $this->jakarta = $this->orgUnit('JKT');
    $this->bandung = $this->orgUnit('BDG', $this->jakarta['bu'], $this->jakarta['div']);
    $this->outlet = $this->customer($this->jakarta, ['kode_outlet' => 'SJ001', 'nama_outlet' => 'Toko Sejahtera']);
    $this->sales = $this->scopedUser([$this->jakarta], [
        'ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'ViewAny:Register', 'View:Register', 'Create:Register', 'ViewAny:PlanVisit', 'Create:PlanVisit',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function lifecyclePlan($user, string $type, int $id, string $scope, string $date = '2026-12-21'): PlanVisit
{
    return PlanVisit::query()->create([
        'user_id' => $user->id,
        'visitable_type' => $type,
        'visitable_id' => $id,
        'tanggal_visit' => $date,
        ...PlanVisit::schedulePayload($date, $scope),
    ]);
}

test('a weekly plan starting on Monday is listed that Monday, by day and by week', function () {
    lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'weekly');

    foreach (['period=today', 'period=week', 'period=day&date=2026-12-21', 'period=week&week=52&tahun=2026', 'date_from=2026-12-21&date_to=2026-12-21'] as $query) {
        $this->actingAs($this->sales, 'sanctum')
            ->getJson('/api/planvisit?'.$query)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
});

test('a plan lists the points its sales can visit and the review state', function () {
    $branch = $this->point($this->outlet, $this->bandung);
    $plan = lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'daily');

    $this->actingAs($this->sales, 'sanctum')
        ->getJson('/api/planvisit?period=today')
        ->assertOk()
        ->assertJsonPath('data.0.review_reason', null)
        ->assertJsonPath('data.0.can_check_in', true)
        ->assertJsonPath('data.0.outlet.latlong', '-6.200000,106.800000')
        ->assertJsonCount(1, 'data.0.visitable.details');

    // Every point the sales can access closes: the plan waits for the supervisor, nothing is deleted.
    app(OutletWriter::class)
        ->updateDetail($this->primaryPoint($this->outlet), ['operational_status' => OperationalStatus::TemporarilyClosed], null);
    app(PlanFollowUp::class)->syncOutlet($this->outlet->fresh());

    $this->actingAs($this->sales, 'sanctum')
        ->getJson('/api/planvisit?period=today')
        ->assertOk()
        ->assertJsonPath('data.0.id', $plan->id)
        ->assertJsonPath('data.0.can_check_in', false)
        ->assertJsonPath('data.0.review_reason', PlanFollowUp::NO_ACTIVE_POINT)
        ->assertJsonCount(0, 'data.0.visitable.details');

    expect($branch->fresh()->isActive())->toBeTrue();
});

test('a closed outlet cannot be planned, by any path', function () {
    $this->outlet->update(['operational_status' => OperationalStatus::Closed]);

    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $this->outlet->id, 'tanggal_visit' => '2026-12-28'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'no_visitable_point');

    expect(fn () => lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'daily', '2026-12-22'))
        ->toThrow(PlanVisitRuleException::class);
    expect(PlanVisit::query()->count())->toBe(0);
});

test('an active point in another cluster cannot make a new or restored plan eligible', function () {
    $this->point($this->outlet, $this->bandung);
    $previous = lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'daily', '2026-12-28');
    $previous->delete();
    $this->primaryPoint($this->outlet)->update(['operational_status' => OperationalStatus::Closed]);

    $this->actingAs($this->sales, 'sanctum');
    foreach (['2026-12-28', '2026-12-29'] as $date) {
        $this->postJson('/api/planvisit', ['outlet_id' => $this->outlet->id, 'tanggal_visit' => $date])
            ->assertStatus(400)
            ->assertJsonPath('data.reason', 'no_visitable_point');
    }

    $this->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => '2026-12-29',
        'targets' => [['id' => $this->outlet->id, 'type' => 'outlet']],
    ])->assertOk()->assertJsonPath('data.failed.0.reason', 'no_visitable_point');

    $plan = [
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-12-29', 'daily'),
    ];
    expect(fn () => PlanVisit::createOrRestoreForPeriod([...$plan, 'source' => PlanVisit::SOURCE_WEB]))
        ->toThrow(PlanVisitRuleException::class);
    expect(fn () => PlanVisit::updateOrCreateForPeriod([...$plan, 'source' => PlanVisit::SOURCE_IMPORT]))
        ->toThrow(PlanVisitRuleException::class);

    expect(PlanVisit::count())->toBe(0)
        ->and(PlanVisit::onlyTrashed()->sole()->id)->toBe($previous->id);
});

test('recreating a deleted plan clears its old point warning once an accessible store is active', function () {
    $old = lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'daily', '2026-12-28');
    $old->forceFill(['review_reason' => PlanFollowUp::NO_ACTIVE_POINT, 'review_flagged_at' => now()])->save();
    $old->delete();

    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $this->outlet->id, 'tanggal_visit' => '2026-12-28'])
        ->assertOk()
        ->assertJsonPath('data.id', $old->id)
        ->assertJsonPath('data.can_check_in', true)
        ->assertJsonPath('data.review_reason', null);

    expect($old->fresh()->review_flagged_at)->toBeNull();
});

test('a NOO redirected to a master the sales already plans this week merges its plan and counts one target', function () {
    $ar = $this->scopedUser([$this->jakarta], [
        'ViewAny:Outlet', 'View:Outlet', 'ViewAny:Register', 'View:Register', 'Confirm:Register', 'Approve:Register', 'Reject:Register',
        'Approve:OutletRequest', 'ViewAny:OutletRequest',
    ]);
    $register = Register::query()->create([
        'nama_outlet' => 'Toko Solo', 'alamat_outlet' => 'Jl. Solo 1', 'nama_pemilik_outlet' => 'Pak Budi', 'nomer_tlp_outlet' => '0812', 'ktp_outlet' => '3201',
        'distric' => 'SOLO', 'latlong' => '-6.2,106.8', 'oppo' => 0, 'vivo' => 0, 'samsung' => 0, 'xiaomi' => 0, 'realme' => 0, 'fl' => 0,
        'poto_shop_sign' => 'register/sign.jpg', 'poto_depan' => 'register/front.jpg', 'poto_kiri' => 'register/left.jpg',
        'poto_kanan' => 'register/right.jpg', 'poto_ktp' => 'register/ktp.jpg', 'video' => 'register/video.mp4',
        'created_by_id' => $this->sales->id, 'tm_id' => $this->sales->id, 'type' => 'NOO', 'status' => 'PENDING',
        'badanusaha_id' => $this->jakarta['bu']->id, 'divisi_id' => $this->jakarta['div']->id,
        'region_id' => $this->jakarta['reg']->id, 'cluster_id' => $this->jakarta['clus']->id,
    ]);
    $registerPlan = lifecyclePlan($this->sales, Register::class, $register->id, 'weekly');
    $masterPlan = lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'daily', '2026-12-23');
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();

    $this->actingAs($ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$noo->id}/decision", ['action' => 'REDIRECT', 'reason' => 'Pelanggan sama', 'outlet_id' => $this->outlet->id, 'type' => 'ADD_DETAIL'])
        ->assertOk();

    $registerPlan->refresh();
    expect($registerPlan->visitable_type)->toBe(Register::class)
        ->and($registerPlan->merged_at)->not->toBeNull()
        ->and($registerPlan->merged_into_plan_id)->toBe($masterPlan->id)
        ->and($registerPlan->review_reason)->toContain('digabung')
        ->and($registerPlan->realized_at)->toBeNull();

    $summary = $this->actingAs($this->sales, 'sanctum')
        ->getJson('/api/planvisit/report?week=52&year=2026')
        ->assertOk()
        ->json('data.summary');

    expect($summary['total_plan'])->toBe(1)
        ->and($summary['plan_tervisit'])->toBe(0)
        ->and($summary['total_activities'])->toBe(0)
        ->and($summary['unique_outlets'])->toBe(0);

    $this->actingAs($this->sales, 'sanctum')
        ->getJson('/api/planvisit?period=week')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $masterPlan->id);
});

test('a prospect visit and a visit to its master in the same week are one dealer', function () {
    $register = Register::withoutEvents(fn () => Register::query()->create([
        'nama_outlet' => 'Prospek', 'alamat_outlet' => 'Jl. P', 'nama_pemilik_outlet' => 'P', 'nomer_tlp_outlet' => '08', 'ktp_outlet' => '1', 'distric' => 'P', 'latlong' => '-6.2,106.8',
        'poto_shop_sign' => 's.jpg', 'poto_depan' => 'd.jpg', 'poto_kiri' => 'k.jpg', 'poto_kanan' => 'n.jpg', 'poto_ktp' => 't.jpg', 'video' => 'v.mp4',
        'oppo' => 0, 'vivo' => 0, 'samsung' => 0, 'xiaomi' => 0, 'realme' => 0, 'fl' => 0,
        'created_by_id' => $this->sales->id, 'tm_id' => $this->sales->id, 'type' => 'LEAD', 'matched_outlet_id' => $this->outlet->id,
        'badanusaha_id' => $this->jakarta['bu']->id, 'divisi_id' => $this->jakarta['div']->id,
        'region_id' => $this->jakarta['reg']->id, 'cluster_id' => $this->jakarta['clus']->id,
    ]));

    foreach ([[Register::class, $register->id, '2026-12-21'], [Outlet::class, $this->outlet->id, '2026-12-22']] as [$type, $id, $date]) {
        Visit::withoutEvents(fn () => Visit::query()->create([
            'tanggal_visit' => $date, 'user_id' => $this->sales->id, 'visitable_type' => $type, 'visitable_id' => $id,
            'tipe_visit' => 'EXTRACALL', 'latlong_in' => '-6.2,106.8', 'check_in_time' => $date.' 10:00:00', 'picture_visit_in' => 'in.jpg',
        ]));
    }

    $summary = $this->actingAs($this->sales, 'sanctum')
        ->getJson('/api/planvisit/report?week=52&year=2026')
        ->assertOk()
        ->json('data.summary');

    expect($summary['extracall'])->toBe(1)
        ->and($summary['total_activities'])->toBe(2)
        ->and($summary['unique_outlets'])->toBe(1);
});

test('team coverage counts a customer once however many visited it, apart from activities', function () {
    $branch = $this->point($this->outlet, $this->bandung);
    $supervisor = $this->scopedUser([$this->jakarta, $this->bandung], ['ViewAny:Outlet', 'View:Outlet', 'View:LaporanPlanVisit'], level: 'region');
    $plan = lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'weekly');

    foreach ([[$this->sales, $this->primaryPoint($this->outlet)->id, 'PLANNED'], [$supervisor, $branch->id, 'EXTRACALL']] as [$user, $pointId, $type]) {
        Visit::withoutEvents(fn () => Visit::query()->create([
            'tanggal_visit' => '2026-12-22', 'user_id' => $user->id, 'visitable_type' => Outlet::class, 'visitable_id' => $this->outlet->id,
            'outlet_detail_id' => $pointId, 'tipe_visit' => $type, 'latlong_in' => '-6.2,106.8', 'check_in_time' => '2026-12-22 10:00:00', 'picture_visit_in' => 'in.jpg',
        ]));
    }
    $plan->forceFill(['realized_at' => '2026-12-22 10:00:00'])->saveQuietly();

    $report = $this->actingAs($supervisor, 'sanctum')
        ->getJson('/api/planvisit/report/team?week=52&year=2026')
        ->assertOk()
        ->json('data');

    $salesRow = collect($report['rows'])->firstWhere('user.id', $this->sales->id);
    expect($report['summary']['total_activities'])->toBe(2)
        ->and($report['summary']['unique_outlets'])->toBe(1)
        ->and($report['summary']['plan_tervisit'])->toBe(1)
        ->and($salesRow['unique_outlets'])->toBe(1)
        ->and($salesRow['total_activities'])->toBe(1);
});

test('a weekly web plan and a daily import plan for one sales and master in one week: the second is refused', function () {
    $weekly = ['user_id' => $this->sales->id, 'visitable_type' => Outlet::class, 'visitable_id' => $this->outlet->id, 'tanggal_visit' => '2026-12-28', ...PlanVisit::schedulePayload('2026-12-28', 'weekly')];
    $daily = [...$weekly, 'tanggal_visit' => '2026-12-30', ...PlanVisit::schedulePayload('2026-12-30', 'daily')];

    PlanVisit::createOrRestoreForPeriod($weekly);

    expect(fn () => PlanVisit::updateOrCreateForPeriod($daily))
        ->toThrow(fn (PlanVisitRuleException $refused) => expect($refused->reason())->toBe('plan_week_conflict'));

    // The other order, through restore: a soft-deleted daily plan cannot come back into the taken week.
    PlanVisit::query()->delete();
    $restored = PlanVisit::createOrRestoreForPeriod($daily);
    $restored->delete();
    PlanVisit::createOrRestoreForPeriod($weekly);

    expect(fn () => PlanVisit::updateOrCreateForPeriod($daily))->toThrow(PlanVisitRuleException::class)
        ->and(PlanVisit::query()->count())->toBe(1);
});

test('placing a plan locks its sales inside a transaction and reads conflicts as current rows', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [DB::transactionLevel(), str_replace('`', '"', $query->sql)];
    });
    $baseline = DB::transactionLevel();

    lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'weekly', '2026-12-28');

    $ownerLock = collect($queries)->search(fn (array $query): bool => str_contains($query[1], 'from "users"') && $query[0] > $baseline);
    $insert = collect($queries)->search(fn (array $query): bool => str_starts_with($query[1], 'insert into "plan_visits"'));

    expect($ownerLock)->not->toBeFalse()
        ->and($insert)->toBeGreaterThan($ownerLock)
        ->and($queries[$insert][0])->toBeGreaterThan($baseline);

    // A review flag is not a placement: no lock, no transaction of its own.
    $queries = [];
    PlanVisit::query()->sole()->forceFill(['review_reason' => 'cek'])->save();
    expect(collect($queries)->contains(fn (array $query): bool => str_contains($query[1], 'from "users"')))->toBeFalse();
});

test('a duplicate period key that slips past the rules is reported as the plan holding it, not a server error', function () {
    $plan = lifecyclePlan($this->sales, Outlet::class, $this->outlet->id, 'daily', '2026-12-28');

    expect(fn () => PlanVisit::withoutEvents(fn () => PlanVisit::query()->create([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-12-28',
        ...PlanVisit::schedulePayload('2026-12-28', 'daily'),
    ])))->toThrow(fn (PlanVisitRuleException $refused) => expect($refused->reason())->toBe('plan_week_conflict')
        ->and($refused->errors())->not->toBeEmpty());

    expect(PlanVisit::query()->pluck('id')->all())->toBe([$plan->id]);
});
