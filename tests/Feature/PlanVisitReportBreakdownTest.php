<?php

use App\Http\Middleware\RateLimitUploads;
use App\Models\Outlet;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Visit;
use App\Support\PlanVisitReportPeriod;
use App\Support\PlanVisitReportWeek;
use App\Support\PlanVisitWeeklyReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

/*
 * Report week: ISO week 52 of 2026, Monday 21 to Sunday 27 December.
 */
beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    $this->withoutMiddleware(RateLimitUploads::class);
    Carbon::setTestNow('2026-12-21 09:00:00');

    $this->jakarta = $this->orgUnit('JKT');
    $this->bandung = $this->orgUnit('BDG', $this->jakarta['bu'], $this->jakarta['div']);
    $this->sales = $this->scopedUser([$this->jakarta], ['ViewAny:PlanVisit', 'ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'ViewAny:Register', 'View:Register', 'Create:Register']);
    $this->supervisor = $this->scopedUser([$this->jakarta, $this->bandung], ['ViewAny:PlanVisit', 'View:LaporanPlanVisit', 'ViewAny:Outlet', 'View:Outlet'], level: 'region');
    $this->ar = $this->scopedUser([$this->jakarta], [
        'ViewAny:Outlet', 'View:Outlet', 'ViewAny:Register', 'View:Register',
        'Confirm:Register', 'Approve:Register', 'Reject:Register',
        'Approve:OutletRequest', 'ViewAny:OutletRequest',
    ]);
    $this->week = PlanVisitReportWeek::fromIso(2026, 52);
    $this->report = app(PlanVisitWeeklyReport::class);
});

afterEach(fn () => Carbon::setTestNow());

const BREAKDOWN_FIELDS = ['unique_prospects', 'new_outlets', 'added_details', 'active_details'];

function breakdownOf(array $summary): array
{
    return array_intersect_key($summary, array_flip(BREAKDOWN_FIELDS));
}

function breakdownVisit(User $user, string $type, int $id, string $date, ?int $pointId = null): Visit
{
    return Visit::withoutEvents(fn () => Visit::query()->create([
        'tanggal_visit' => $date, 'user_id' => $user->id, 'visitable_type' => $type, 'visitable_id' => $id, 'outlet_detail_id' => $pointId,
        'tipe_visit' => 'EXTRACALL', 'latlong_in' => '-6.2,106.8', 'check_in_time' => $date.' 10:00:00', 'picture_visit_in' => 'in.jpg',
    ]));
}

/** A closed request written as stored, without running the engine. */
function breakdownRequest(User $requester, string $type, string $status, string $closedAt, array $result = []): int
{
    return DB::table('outlet_requests')->insertGetId([
        'type' => $type, 'status' => $status, 'requested_by_id' => $requester->id, 'client_request_id' => (string) Str::uuid(),
        'result' => json_encode($result), 'closed_at' => $closedAt, 'created_at' => $closedAt, 'updated_at' => $closedAt,
    ]);
}

function breakdownLead(array $unit, User $sales, array $attributes = []): Register
{
    return Register::factory()->lead()->create([
        'created_by_id' => $sales->id, 'tm_id' => $sales->id,
        'badanusaha_id' => $unit['bu']->id, 'divisi_id' => $unit['div']->id, 'region_id' => $unit['reg']->id, 'cluster_id' => $unit['clus']->id,
        ...$attributes,
    ]);
}

test('only a NOO that made a new customer is a new outlet; a redirected NOO counts as an added point once approved', function () {
    $existing = $this->customer($this->jakarta, ['kode_outlet' => 'SJ001']);
    $noo = fn (string $name): OutletRequest => OutletRequest::query()
        ->where('register_id', $this->pendingNoo($this->jakarta, $this->sales, ['nama_outlet' => $name, 'ktp_outlet' => uniqid()])->id)
        ->sole();
    [$created, $redirected, $duplicate, $rejected] = array_map($noo, ['Toko Baru', 'Cabang Solo', 'Gerai Sama', 'Data Kurang']);
    $decide = fn (OutletRequest $request, array $decision) => $this->actingAs($this->ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$request->id}/decision", $decision)
        ->assertOk();

    $decide($created, ['action' => 'APPROVE', 'kode_outlet' => 'NEW001', 'limit' => 500000]);
    $decide($created, ['action' => 'APPROVE'])->assertJsonPath('data.result.new_customer', true);
    $decide($redirected, ['action' => 'REDIRECT', 'reason' => 'Pemilik sama', 'outlet_id' => $existing->id, 'type' => 'ADD_DETAIL']);
    $decide($duplicate, ['action' => 'DUPLICATE', 'reason' => 'Gerai sama', 'outlet_id' => $existing->id, 'outlet_detail_id' => $this->primaryPoint($existing)->id]);
    $decide($rejected, ['action' => 'REJECT', 'reason' => 'Data tidak lengkap']);

    $replacement = OutletRequest::query()->where('parent_request_id', $redirected->id)->sole();
    expect($replacement->requested_by_id)->toBe($this->sales->id);

    $mine = fn () => $this->actingAs($this->sales, 'sanctum')->getJson('/api/planvisit/report?week=52&year=2026')->assertOk()->json('data.summary');
    $team = fn () => $this->actingAs($this->supervisor, 'sanctum')->getJson('/api/planvisit/report/team?week=52&year=2026')->assertOk()->json('data');

    // Pending replacement: nothing added yet, and no visit or plan in the week.
    expect(breakdownOf($mine()))->toBe(['unique_prospects' => 0, 'new_outlets' => 1, 'added_details' => 0, 'active_details' => 0]);

    $decide($replacement, ['action' => 'APPROVE']);

    $teamReport = $team();
    expect(breakdownOf($mine()))->toBe(['unique_prospects' => 0, 'new_outlets' => 1, 'added_details' => 1, 'active_details' => 0])
        ->and(breakdownOf($teamReport['summary']))->toBe(['unique_prospects' => 0, 'new_outlets' => 1, 'added_details' => 1, 'active_details' => 0])
        ->and($teamReport['summary']['sales_count'])->toBe(0)
        ->and($teamReport['rows'])->toBe([]);
});

test('approvals count by the requester in scope and the moment of final approval in the local week', function () {
    $colleague = $this->scopedUser([$this->jakarta], ['ViewAny:PlanVisit']);
    $outsider = $this->scopedUser([$this->orgUnit('SBY')], ['ViewAny:PlanVisit']);

    foreach (['2026-12-21 00:00:00', '2026-12-27 23:59:59'] as $inside) {
        breakdownRequest($this->sales, 'NOO', 'APPROVED', $inside, ['new_customer' => true]);
        breakdownRequest($this->sales, 'ADD_DETAIL', 'APPROVED', $inside, ['new_customer' => false]);
    }
    foreach (['2026-12-20 23:59:59', '2026-12-28 00:00:00'] as $outside) {
        breakdownRequest($this->sales, 'NOO', 'APPROVED', $outside, ['new_customer' => true]);
        breakdownRequest($this->sales, 'ADD_DETAIL', 'APPROVED', $outside);
    }
    // Neither a pending, rejected, duplicate or redirected request nor another type is growth.
    foreach (['PENDING', 'REJECTED', 'DUPLICATE', 'REDIRECTED', 'CANCELLED'] as $status) {
        breakdownRequest($this->sales, 'ADD_DETAIL', $status, '2026-12-22 10:00:00');
        breakdownRequest($this->sales, 'NOO', $status, '2026-12-22 10:00:00', ['new_customer' => false]);
    }
    foreach (['REOPEN_DETAIL', 'REOPEN_OUTLET', 'MOVE_DETAIL', 'UPDATE_DETAIL'] as $type) {
        breakdownRequest($this->sales, $type, 'APPROVED', '2026-12-22 10:00:00');
    }
    breakdownRequest($this->sales, 'NOO', 'APPROVED', '2026-12-22 10:00:00', ['new_customer' => false]);
    breakdownRequest($colleague, 'ADD_DETAIL', 'APPROVED', '2026-12-23 10:00:00');
    breakdownRequest($outsider, 'NOO', 'APPROVED', '2026-12-23 10:00:00', ['new_customer' => true]);

    $mine = $this->report->forUser($this->sales, $this->week)['summary'];
    $team = $this->report->forTeam($this->supervisor, $this->week)['summary'];

    expect($mine)->toMatchArray(['new_outlets' => 2, 'added_details' => 2])
        ->and($team)->toMatchArray(['new_outlets' => 2, 'added_details' => 3])
        ->and($this->report->forTeam($this->supervisor, $this->week, null, $colleague->id)['summary'])->toMatchArray(['new_outlets' => 0, 'added_details' => 1])
        ->and($this->report->forTeam($this->supervisor, $this->week, null, null, [])['summary'])->toMatchArray(['new_outlets' => 0, 'added_details' => 0])
        ->and($this->report->forTeam($this->supervisor, $this->week, $this->bandung['clus']->id)['summary'])->toMatchArray(['new_outlets' => 0, 'added_details' => 0])
        ->and($this->report->forTeam($this->scopedUser([], ['View:LaporanPlanVisit']), $this->week)['summary'])->toMatchArray(['new_outlets' => 0, 'added_details' => 0]);
});

test('prospects are registers visited in the period that are still no customer', function () {
    $outlet = $this->customer($this->jakarta);
    $lead = breakdownLead($this->jakarta, $this->sales);
    $twice = breakdownLead($this->jakarta, $this->sales);
    $matched = breakdownLead($this->jakarta, $this->sales, ['matched_outlet_id' => $outlet->id, 'match_result' => 'DUPLICATE']);
    $converted = breakdownLead($this->jakarta, $this->sales);
    $this->customer($this->jakarta, ['register_id' => $converted->id, 'kode_outlet' => 'CONV01']);
    $unvisited = breakdownLead($this->jakarta, $this->sales);
    $lastWeek = breakdownLead($this->jakarta, $this->sales);
    $outsider = $this->scopedUser([$this->orgUnit('SBY')], ['ViewAny:PlanVisit']);

    breakdownVisit($this->sales, Register::class, $lead->id, '2026-12-21');
    breakdownVisit($this->sales, Register::class, $twice->id, '2026-12-22');
    breakdownVisit($this->sales, Register::class, $twice->id, '2026-12-24');
    breakdownVisit($this->sales, Register::class, $matched->id, '2026-12-22');
    breakdownVisit($this->sales, Register::class, $converted->id, '2026-12-22');
    breakdownVisit($this->sales, Register::class, $lastWeek->id, '2026-12-20');
    breakdownVisit($this->sales, Outlet::class, $unvisited->id, '2026-12-22');
    breakdownVisit($outsider, Register::class, $unvisited->id, '2026-12-23');

    expect($this->report->forUser($this->sales, $this->week)['summary']['unique_prospects'])->toBe(2)
        ->and($this->report->forTeam($this->supervisor, $this->week)['summary']['unique_prospects'])->toBe(2);

    // A separate statistic: leaving LEAD/NOO out of the plan numbers does not hide it.
    SystemSetting::factory()->global()->create(['report_include_registers' => false]);
    $summary = $this->report->forUser($this->sales, $this->week)['summary'];

    expect($summary['unique_prospects'])->toBe(2)
        ->and($summary['extracall'])->toBe(1);
});

test('active points are the points open now of active masters reached in the period, as far as the viewer may see', function () {
    $reached = $this->customer($this->jakarta, ['kode_outlet' => 'REACH']);
    $this->point($reached, $this->jakarta);
    $this->point($reached, $this->bandung);
    $this->point($reached, $this->jakarta, ['operational_status' => 'TEMPORARILY_CLOSED']);
    $this->point($reached, $this->jakarta, ['operational_status' => 'CLOSED']);
    $closed = $this->customer($this->jakarta, ['operational_status' => 'CLOSED']);
    $archived = $this->customer($this->jakarta);
    $sharesIdWithRegister = $this->customer($this->jakarta);
    $lastWeek = $this->customer($this->jakarta);

    breakdownVisit($this->sales, Outlet::class, $reached->id, '2026-12-21', $this->primaryPoint($reached)->id);
    breakdownVisit($this->sales, Outlet::class, $reached->id, '2026-12-23');
    breakdownVisit($this->sales, Outlet::class, $closed->id, '2026-12-22');
    breakdownVisit($this->sales, Outlet::class, $archived->id, '2026-12-22');
    breakdownVisit($this->sales, Outlet::class, $lastWeek->id, '2026-12-20');
    breakdownVisit($this->sales, Register::class, $sharesIdWithRegister->id, '2026-12-22');
    $archived->delete();

    expect($this->report->forUser($this->sales, $this->week)['summary']['active_details'])->toBe(2)
        ->and($this->report->forTeam($this->supervisor, $this->week)['summary']['active_details'])->toBe(3)
        ->and($this->report->forTeam($this->supervisor, $this->week, $this->jakarta['clus']->id)['summary']['active_details'])->toBe(2)
        ->and($this->report->forTeam($this->supervisor, $this->week, null, null, [])['summary']['active_details'])->toBe(0);
});

test('a range counts each prospect, master and approval once across weeks and sales', function () {
    $other = $this->scopedUser([$this->jakarta], ['ViewAny:PlanVisit']);
    $outlet = $this->customer($this->jakarta);
    $this->point($outlet, $this->jakarta);
    $lead = breakdownLead($this->jakarta, $this->sales);

    foreach ([[$this->sales, '2026-12-15'], [$other, '2026-12-16'], [$this->sales, '2026-12-22']] as [$user, $date]) {
        breakdownVisit($user, Outlet::class, $outlet->id, $date);
        breakdownVisit($user, Register::class, $lead->id, $date);
    }
    breakdownRequest($this->sales, 'ADD_DETAIL', 'APPROVED', '2026-12-15 10:00:00');
    breakdownRequest($other, 'ADD_DETAIL', 'APPROVED', '2026-12-22 10:00:00');
    breakdownRequest($other, 'NOO', 'APPROVED', '2026-12-16 10:00:00', ['new_customer' => true]);

    $data = $this->report->forTeamPeriod($this->supervisor, PlanVisitReportPeriod::between(PlanVisitReportWeek::fromIso(2026, 51), $this->week));

    expect(breakdownOf($data['summary']))->toBe(['unique_prospects' => 1, 'new_outlets' => 1, 'added_details' => 2, 'active_details' => 2])
        ->and(breakdownOf($data['weeks'][0]['summary']))->toBe(['unique_prospects' => 1, 'new_outlets' => 1, 'added_details' => 1, 'active_details' => 2])
        ->and(breakdownOf($data['weeks'][1]['summary']))->toBe(['unique_prospects' => 1, 'new_outlets' => 0, 'added_details' => 1, 'active_details' => 2])
        ->and($data['summary']['unique_outlets'])->toBe(1)
        ->and($data['summary']['total_activities'])->toBe(6);

    expect(breakdownOf($this->report->forTeamPeriod($this->supervisor, PlanVisitReportPeriod::single($this->week), null, [$other->id])['summary']))
        ->toBe(['unique_prospects' => 0, 'new_outlets' => 0, 'added_details' => 1, 'active_details' => 0]);
});

test('the summary only adds fields: earlier fields, rows and their order stay as they were', function () {
    $outlet = $this->customer($this->jakarta);
    breakdownVisit($this->sales, Outlet::class, $outlet->id, '2026-12-22');

    $mine = $this->report->forUser($this->sales, $this->week)['summary'];
    $team = $this->report->forTeam($this->supervisor, $this->week);

    expect(array_keys($mine))->toBe([
        'total_plan', 'plan_tervisit', 'plan_tidak_tervisit', 'extracall', 'persen_plan_visit', 'persen_extracall', 'porsi_plan', 'porsi_color', 'status',
        'total_activities', 'unique_outlets', ...BREAKDOWN_FIELDS,
    ])
        ->and(array_keys($team['summary']))->toBe([
            'sales_count', 'total_plan', 'plan_tervisit', 'plan_tidak_tervisit', 'extracall', 'persen_plan_visit', 'persen_extracall', 'porsi_plan', 'porsi_color', 'status',
            'total_activities', 'unique_outlets', ...BREAKDOWN_FIELDS,
        ])
        ->and($team['rows'][0])->not->toHaveKeys(BREAKDOWN_FIELDS)
        ->and($mine)->toMatchArray(['extracall' => 1, 'total_activities' => 1, 'unique_outlets' => 1, 'active_details' => 1]);
});
