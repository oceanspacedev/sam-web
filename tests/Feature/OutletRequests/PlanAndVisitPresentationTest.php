<?php

use App\Enums\OperationalStatus;
use App\Exports\PlanVisit\PlanVisitDailyThisMonthSheet;
use App\Exports\PlanVisit\PlanVisitWeeklyThisMonthSheet;
use App\Exports\Visit\VisitsThisMonthSheet;
use App\Filament\Resources\PlanVisits\Pages\EditPlanVisit;
use App\Filament\Resources\PlanVisits\Pages\ListPlanVisits;
use App\Filament\Resources\PlanVisits\PlanVisitResource;
use App\Filament\Resources\Visits\Pages\CreateVisit;
use App\Filament\Resources\Visits\Pages\EditVisit;
use App\Filament\Resources\Visits\Pages\ViewVisit;
use App\Filament\Resources\Visits\VisitResource;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\SystemSetting;
use App\Models\Visit;
use App\Services\OutletRequests\PlanFollowUp;
use App\Support\OperationalDashboardData;
use App\Support\PlanVisitMatcher;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

const WEB_SUPERVISOR = [
    'ViewAny:Outlet', 'View:Outlet', 'ViewAny:PlanVisit', 'View:PlanVisit', 'Create:PlanVisit', 'Update:PlanVisit', 'Delete:PlanVisit',
    'ViewAny:Visit', 'View:Visit', 'Create:Visit', 'Update:Visit',
];

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    Carbon::setTestNow('2026-12-21 09:00:00');
    Filament::setCurrentPanel('admin');
    SystemSetting::factory()->global()->create(['plan_visit_min_days' => 0]);

    $this->a = $this->orgUnit('PUSAT');
    $this->b = $this->orgUnit('CABANG', $this->a['bu'], $this->a['div']);
    $this->outlet = $this->customer($this->a, ['kode_outlet' => 'SJ001', 'alamat_outlet' => 'Jl. Pusat 1', 'latlong' => '-6.111111,106.111111']);
    $this->pointA = $this->primaryPoint($this->outlet);
    $this->pointB = $this->point($this->outlet, $this->b, ['name' => 'Gerai Cabang', 'alamat_outlet' => 'Jl. Cabang 2', 'latlong' => '-6.222222,106.222222', 'distric' => 'DIST-CABANG']);
    $this->salesA = $this->scopedUser([$this->a], ['ViewAny:Outlet', 'View:Outlet']);
    $this->salesAll = $this->scopedUser([$this->a, $this->b], ['ViewAny:Outlet', 'View:Outlet']);
    $this->supervisor = $this->scopedUser([$this->a, $this->b], WEB_SUPERVISOR);
    $this->supervisorA = $this->scopedUser([$this->a], WEB_SUPERVISOR);
});

afterEach(fn () => Carbon::setTestNow());

function outletPlan($test, $sales, string $date = '2026-12-22'): PlanVisit
{
    return PlanVisit::query()->create([
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $test->outlet->id,
        'tanggal_visit' => $date,
        ...PlanVisit::schedulePayload($date, 'daily'),
    ]);
}

test('a flagged plan shows its reason, and an atasan clears it by giving it to a sales who reaches an active point', function () {
    $plan = outletPlan($this, $this->salesA);
    $this->pointA->forceFill(['operational_status' => OperationalStatus::Closed])->save();
    app(PlanFollowUp::class)->syncOutlet($this->outlet->fresh());
    $this->actingAs($this->supervisor);

    expect($plan->fresh()->review_reason)->toBe(PlanFollowUp::NO_ACTIVE_POINT);

    Livewire::test(ListPlanVisits::class)
        ->loadTable()
        ->assertTableColumnStateSet('review_reason', PlanFollowUp::NO_ACTIVE_POINT, $plan)
        ->filterTable('review', 'flagged')
        ->assertCanSeeTableRecords([$plan]);

    Livewire::test(EditPlanVisit::class, ['record' => $plan->id])
        ->assertSee('Perlu Tinjauan')
        ->assertSee(PlanFollowUp::NO_ACTIVE_POINT)
        ->fillForm(['user_id' => $this->salesAll->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($plan->fresh())->user_id->toBe($this->salesAll->id)->review_reason->toBeNull()->review_flagged_at->toBeNull();

    $plan->fresh()->update(['user_id' => $this->salesA->id]);

    expect($plan->fresh()->review_reason)->toBe(PlanFollowUp::NO_ACTIVE_POINT);
});

test('a merged plan is shown as history: labelled, not editable, never matched by a visit and not counted as due', function () {
    $plan = outletPlan($this, $this->salesA, '2026-12-21');
    PlanVisit::withoutEvents(fn () => $plan->forceFill(['merged_at' => now(), 'review_reason' => 'Digabung ke rencana outlet', 'review_flagged_at' => now()])->save());
    $this->actingAs($this->supervisor);

    Livewire::test(ListPlanVisits::class)
        ->loadTable()
        ->assertTableColumnFormattedStateSet('realized_at', 'Digabung', $plan)
        ->assertTableActionHidden('edit', $plan)
        ->filterTable('review', 'live')
        ->assertCanNotSeeTableRecords([$plan]);

    $this->get(PlanVisitResource::getUrl('edit', ['record' => $plan]))->assertForbidden();

    expect(PlanVisitMatcher::availablePlans($this->salesA->id, Outlet::class, '2026-12-21')->pluck('id')->all())->toBe([])
        ->and(app(OperationalDashboardData::class)->for($this->supervisor, 'today')['plan'])->due->toBe(0)->overdue->toBe(0)->upcoming->toBe([]);
});

test('plan exports never present the primary point as a destination', function () {
    outletPlan($this, $this->salesAll);
    PlanVisit::create([
        'user_id' => $this->salesAll->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-12-28', 'weekly'),
    ]);

    foreach ([new PlanVisitDailyThisMonthSheet($this->salesAll), new PlanVisitWeeklyThisMonthSheet($this->salesAll)] as $sheet) {
        expect($sheet->collection()->sole())->toMatchArray([
            'Kode Outlet' => 'SJ001', 'Distrik' => '-', 'Region' => '-', 'Cluster' => '-',
        ]);
    }
});

test('visit exports leave an unknown outlet point blank and keep the recorded place when one exists', function () {
    $this->actingAs($this->supervisor);
    $legacy = Visit::factory()->create([
        'user_id' => $this->salesAll->id, 'visitable_id' => $this->outlet->id, 'tipe_visit' => 'EXTRACALL',
    ]);
    $sheet = new VisitsThisMonthSheet($this->salesAll);
    expect($sheet->collection()->sole())->toMatchArray([
        'Kode Outlet' => 'SJ001', 'Distrik' => '-', 'Region' => '-', 'Cluster' => '-',
    ]);

    $legacy->forceFill(['outlet_detail_id' => $this->pointB->id, 'outlet_detail_snapshot' => $this->pointB->load('region', 'cluster')->snapshot()])->save();
    expect($sheet->collection()->sole())->toMatchArray(['Distrik' => 'DIST-CABANG', 'Region' => 'REG CABANG']);
});

test('the visit view shows the point as it was visited, not the master, and only to viewers covering it', function () {
    $visit = Visit::factory()->create([
        'user_id' => $this->salesAll->id,
        'visitable_id' => $this->outlet->id,
        'tipe_visit' => 'EXTRACALL',
        'outlet_detail_id' => $this->pointB->id,
        'outlet_detail_snapshot' => $this->pointB->load('region', 'cluster')->snapshot(),
    ]);
    $this->pointB->forceFill(['alamat_outlet' => 'Jl. Sudah Pindah'])->save();
    $this->actingAs($this->supervisor);

    Livewire::test(ViewVisit::class, ['record' => $visit->id])
        ->assertSee('Toko yang Dikunjungi')
        ->assertSee('Jl. Cabang 2')
        ->assertSee('DIST-CABANG')
        ->assertSee('REG CABANG')
        ->assertDontSee('Jl. Pusat 1')
        ->assertDontSee('Jl. Sudah Pindah');

    $this->actingAs($this->supervisorA);

    Livewire::test(ViewVisit::class, ['record' => $visit->id])
        ->assertSee('Gerai Cabang')
        ->assertDontSee('Jl. Cabang 2')
        ->assertDontSee('REG CABANG');
});

test('the admin visit form records the chosen point with its snapshot and never guesses between several', function () {
    $this->actingAs($this->supervisor);
    $form = fn () => Livewire::test(CreateVisit::class)
        ->fillForm(['tanggal_visit' => '2026-12-21 10:00:00', 'tipe_visit' => 'EXTRACALL', 'user_id' => $this->salesAll->id, 'visitable_type' => Outlet::class])
        ->fillForm(['visitable_id' => $this->outlet->id])
        ->set('data.picture_visit_in', [UploadedFile::fake()->image('in.jpg')]);

    $form()->assertSet('data.outlet_detail_id', null)
        ->assertSet('data.latlong_in', null)
        ->call('create')
        ->assertHasFormErrors(['outlet_detail_id' => 'required']);

    $form()->fillForm(['outlet_detail_id' => $this->pointB->id])
        ->assertSet('data.latlong_in', '-6.222222,106.222222')
        ->call('create')
        ->assertHasNoFormErrors();

    $visit = Visit::query()->sole();

    expect($visit->outlet_detail_id)->toBe($this->pointB->id)
        ->and($visit->outlet_detail_snapshot)->toMatchArray(['id' => $this->pointB->id, 'alamat_outlet' => 'Jl. Cabang 2']);

    $this->pointB->forceFill(['alamat_outlet' => 'Jl. Sudah Pindah'])->save();

    Livewire::test(EditVisit::class, ['record' => $visit->id])
        ->fillForm(['laporan_visit' => 'Toko ramai', 'transaksi' => 'NO'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($visit->fresh())->laporan_visit->toBe('Toko ramai')
        ->outlet_detail_id->toBe($this->pointB->id)
        ->and($visit->fresh()->outlet_detail_snapshot['alamat_outlet'])->toBe('Jl. Cabang 2');
});

test('an admin covering one point gets that point picked and cannot record a visit at a point outside their scope', function () {
    $this->actingAs($this->supervisorA);

    Livewire::test(CreateVisit::class)
        ->fillForm(['tanggal_visit' => '2026-12-21 10:00:00', 'tipe_visit' => 'EXTRACALL', 'user_id' => $this->salesAll->id, 'visitable_type' => Outlet::class])
        ->fillForm(['visitable_id' => $this->outlet->id])
        ->assertSet('data.outlet_detail_id', $this->pointA->id)
        ->assertSet('data.latlong_in', '-6.111111,106.111111');

    $data = ['user_id' => $this->salesAll->id, 'visitable_type' => Outlet::class, 'visitable_id' => $this->outlet->id];

    expect(fn () => VisitResource::placeVisit([...$data, 'outlet_detail_id' => $this->pointB->id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => VisitResource::placeVisit([...$data, 'user_id' => $this->salesA->id, 'outlet_detail_id' => $this->pointB->id]))
        ->toThrow(ValidationException::class);
});
