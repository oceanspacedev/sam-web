<?php

use App\Exceptions\Api\OutletRequestRuleException;
use App\Exceptions\PlanVisitRuleException;
use App\Filament\Resources\Visits\Pages\CreateVisit;
use App\Http\Middleware\RateLimitUploads;
use App\Models\Outlet;
use App\Models\OutletRequest;
use App\Models\PlanVisit;
use App\Models\Register;
use App\Models\SystemSetting;
use App\Models\Visit;
use App\Services\OutletRequests\OutletRequestEngine;
use App\Services\SystemSettingResolver;
use App\Support\VisitTargetSelectOptions;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    $this->withoutMiddleware(RateLimitUploads::class);
    Carbon::setTestNow('2026-12-21 09:00:00');
    SystemSetting::factory()->global()->create(['allow_register_visit' => true, 'default_register_radius' => 100, 'plan_visit_min_days' => 0]);

    $this->unit = $this->orgUnit('MATCH');
    $this->existing = $this->customer($this->unit, ['kode_outlet' => 'SJ001', 'nama_outlet' => 'Sejahtera Bekasi']);
    $this->existingPoint = $this->primaryPoint($this->existing);
    $this->sales = $this->scopedUser([$this->unit], [
        'ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'ViewAny:Register', 'View:Register', 'Create:Register',
        'ViewAny:PlanVisit', 'Create:PlanVisit', 'Create:Visit', 'ViewAny:Visit',
    ]);
    $this->ar = $this->scopedUser([$this->unit], [
        'ViewAny:Outlet', 'View:Outlet', 'ViewAny:Register', 'View:Register', 'Confirm:Register', 'Approve:Register', 'Reject:Register',
        'Approve:OutletRequest', 'ViewAny:OutletRequest', 'ViewAny:Visit', 'Create:Visit',
    ]);
    $this->register = $this->pendingNoo($this->unit, $this->sales, ['nama_outlet' => 'Cabang Solo', 'latlong' => '-7.5755,110.8243']);
    $this->noo = OutletRequest::query()->where('register_id', $this->register->id)->sole();
});

afterEach(fn () => Carbon::setTestNow());

function matchNoo($test, string $action): void
{
    $test->actingAs($test->ar, 'sanctum')->postJson("/api/outlet-requests/{$test->noo->id}/decision", [
        'action' => $action,
        'reason' => 'Pelanggan yang sama',
        'outlet_id' => $test->existing->id,
        ...($action === 'REDIRECT' ? ['type' => 'ADD_DETAIL'] : ['outlet_detail_id' => $test->existingPoint->id]),
    ])->assertOk()->assertJsonPath('data.status', $action === 'REDIRECT' ? 'REDIRECTED' : 'DUPLICATE');
}

/** @return list<int> register ids /visit/targets offers the sales */
function offeredRegisters($test): array
{
    return collect($test->actingAs($test->sales, 'sanctum')->getJson('/api/visit/targets?search=Cabang%20Solo&context=extracall')->assertOk()->json('data'))
        ->where('type', 'register')->pluck('id')->all();
}

function registerCheckIn($test)
{
    return $test->actingAs($test->sales, 'sanctum')->post('/api/visit/checkin', [
        'register_id' => $test->register->id,
        'latlong_in' => '-7.5755,110.8243',
        'tipe_visit' => 'EXTRACALL',
        'picture_visit' => UploadedFile::fake()->image('in.jpg'),
    ], ['Accept' => 'application/json']);
}

function registerPlan($test, string $date = '2026-12-23'): PlanVisit
{
    return PlanVisit::query()->create([
        'user_id' => $test->sales->id,
        'visitable_type' => Register::class,
        'visitable_id' => $test->register->id,
        'tanggal_visit' => $date,
        ...PlanVisit::schedulePayload($date, 'daily'),
    ]);
}

test('a matched NOO stops being a prospect target on every path from the match, while its replacement still waits', function (string $action) {
    expect(offeredRegisters($this))->toBe([$this->register->id])
        ->and(VisitTargetSelectOptions::searchRegisters('Cabang', $this->sales, app(SystemSettingResolver::class)))->toHaveKey($this->register->id);

    matchNoo($this, $action);

    if ($action === 'REDIRECT') {
        expect(OutletRequest::query()->where('parent_request_id', $this->noo->id)->sole()->status->value)->toBe('PENDING');
    }

    expect(offeredRegisters($this))->toBe([])
        ->and(VisitTargetSelectOptions::searchRegisters('Cabang', $this->sales, app(SystemSettingResolver::class)))->toBe([]);

    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit', ['register_id' => $this->register->id, 'tanggal_visit' => '2026-12-23', 'schedule_scope' => 'daily'])
        ->assertStatus(400)
        ->assertJsonPath('meta.message', 'Register sudah dicocokkan dengan outlet terdaftar dan tidak lagi menjadi target prospek');

    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit/bulk', ['tanggal_visit' => '2026-12-23', 'targets' => [['type' => 'register', 'id' => $this->register->id]]])
        ->assertOk()
        ->assertJsonPath('data.created_count', 0)
        ->assertJsonPath('data.failed.0.id', $this->register->id);

    registerCheckIn($this)->assertStatus(400);

    // Any other path that places a plan (admin form, import, restore) meets the same rule in the model.
    expect(fn () => registerPlan($this))->toThrow(PlanVisitRuleException::class)
        ->and(PlanVisit::query()->count())->toBe(0)
        ->and(Visit::query()->count())->toBe(0);
})->with(['REDIRECT', 'DUPLICATE']);

test('the redirected register stays out of the targets after its Tambah Titik is approved or rejected', function (string $decision) {
    matchNoo($this, 'REDIRECT');
    $replacement = OutletRequest::query()->where('parent_request_id', $this->noo->id)->sole();

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$replacement->id}/decision", ['action' => $decision, 'reason' => 'Diputuskan'])->assertOk();

    expect(offeredRegisters($this))->toBe([]);
    registerCheckIn($this)->assertStatus(400);
})->with(['APPROVE', 'REJECT']);

test('a match keeps the prospect history: an open visit checks out, its plan moves to the master, the register stays readable', function () {
    $plan = registerPlan($this, '2026-12-22');
    $visitId = registerCheckIn($this)->assertOk()->json('data.id');

    matchNoo($this, 'DUPLICATE');

    $this->actingAs($this->sales, 'sanctum')->post("/api/visit/{$visitId}/checkout", [
        'latlong_out' => '-7.5755,110.8243',
        'laporan_visit' => 'Toko sama dengan SJ001',
        'transaksi' => 'NO',
        'picture_visit' => UploadedFile::fake()->image('out.jpg'),
    ], ['Accept' => 'application/json'])->assertOk();

    expect(Visit::query()->find($visitId))
        ->visitable_type->toBe(Register::class)
        ->check_out_time->not->toBeNull()
        ->and($plan->fresh())
        ->visitable_type->toBe(Outlet::class)
        ->visitable_id->toBe($this->existing->id);

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/registers/{$this->register->id}")
        ->assertOk()
        ->assertJsonPath('data.matched_outlet_id', $this->existing->id);
});

test('an old matched NOO cannot be processed again', function () {
    matchNoo($this, 'DUPLICATE');
    $register = $this->register->fresh();

    expect(app(OutletRequestEngine::class)->nooRequestFor($register))->toBeNull()
        ->and(fn () => $register->update(['type' => 'LEAD']))->toThrow(OutletRequestRuleException::class)
        ->and(OutletRequest::query()->where('register_id', $register->id)->count())->toBe(1);

    $this->actingAs($this->ar, 'sanctum')
        ->patchJson("/api/registers/{$register->id}/confirm", ['status' => 'PENDING', 'kode_outlet' => 'SOLO-1', 'limit' => 0])
        ->assertStatus(400);

    expect(Outlet::query()->count())->toBe(1)
        ->and($register->fresh()->type)->toBe('NOO');
});

test('the admin visit form refuses a matched register sent as the target', function () {
    matchNoo($this, 'DUPLICATE');
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->ar, 'web');

    Livewire::test(CreateVisit::class)
        ->fillForm([
            'tanggal_visit' => '2026-12-21 10:00:00',
            'tipe_visit' => 'EXTRACALL',
            'user_id' => $this->sales->id,
            'visitable_type' => Register::class,
        ])
        ->set('data.visitable_id', $this->register->id)
        ->set('data.picture_visit_in', [UploadedFile::fake()->image('in.jpg')])
        ->call('create')
        ->assertHasErrors(['data.visitable_id']);

    expect(Visit::query()->count())->toBe(0);
});
