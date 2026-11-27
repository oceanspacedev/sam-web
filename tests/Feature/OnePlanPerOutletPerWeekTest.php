<?php

use App\Exceptions\PlanVisitWeekConflictException;
use App\Filament\Resources\PlanVisits\Pages\CreatePlanVisit as CreatePlanVisitPage;
use App\Filament\Resources\PlanVisits\Pages\EditPlanVisit as EditPlanVisitPage;
use App\Imports\PlanVisitImport;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\Permission;
use App\Models\PlanVisit;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use App\Models\Visit;
use App\Support\PlanVisitMatcher;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Maatwebsite\Excel\Row;
use Spatie\Permission\PermissionRegistrar;

/*
 * One active plan per sales, target and ISO week (Mon–Sun, Asia/Jakarta),
 * daily and weekly together. Fixed clock: Tuesday 17 Nov 2026, so Monday
 * 23 Nov – Sunday 29 Nov is a week the app may still plan (H+3, before the
 * Wednesday 17:00 cut-off of that week).
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 09:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{sales: User, outlet: Outlet, other: Outlet, division: Division}
 */
function oneWeekFixture(): array
{
    $suffix = uniqid('opw-', true);
    $bu = BadanUsaha::create(['name' => 'BU-'.$suffix]);
    $div = Division::create(['name' => 'DIV-'.$suffix, 'badanusaha_id' => $bu->id]);
    $reg = Region::create(['name' => 'REG-'.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id]);
    $clus = Cluster::create(['name' => 'CLUS-'.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id]);

    $role = Role::create(['name' => 'Role-'.$suffix, 'can_access_web' => false, 'organizational_scope_level' => 'cluster']);
    $sales = User::factory()->create(['role_id' => $role->id]);
    $sales->badanUsahas()->attach($bu->id);
    $sales->divisis()->attach($div->id);
    $sales->regions()->attach($reg->id);
    $sales->clusters()->attach($clus->id);

    $outlet = fn (string $code) => Outlet::create([
        'kode_outlet' => $code,
        'nama_outlet' => 'Outlet '.$code,
        'alamat_outlet' => 'Alamat',
        'nama_pemilik_outlet' => 'Pemilik',
        'nomer_tlp_outlet' => '081234567890',
        'distric' => 'D01',
        'latlong' => '-6.2000,106.8166',
        'badanusaha_id' => $bu->id,
        'divisi_id' => $div->id,
        'region_id' => $reg->id,
        'cluster_id' => $clus->id,
        'status_outlet' => 'MAINTAIN',
    ]);

    return [
        'sales' => $sales->fresh(),
        'outlet' => $outlet('OPW-A-'.$suffix),
        'other' => $outlet('OPW-B-'.$suffix),
        'division' => $div,
    ];
}

function oneWeekPlan(User $sales, Outlet $outlet, string $date, string $scope = 'daily'): PlanVisit
{
    return PlanVisit::createOrRestoreForPeriod(array_merge(PlanVisit::schedulePayload($date, $scope), [
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
    ]));
}

function oneWeekVisit(User $sales, Outlet $outlet, string $date): Visit
{
    return Visit::factory()->create([
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => $date,
        'tipe_visit' => 'EXTRACALL',
        'check_in_time' => $date.' 10:00:00',
    ]);
}

function oneWeekAdmin(): User
{
    Filament::setCurrentPanel('admin');

    $permissions = collect(['Create:PlanVisit', 'Update:PlanVisit', 'View:PlanVisit', 'ViewAny:PlanVisit'])
        ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

    $role = Role::factory()->create(['name' => 'SUPER ADMIN', 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);

    $admin = User::factory()->create(['role_id' => $role->id]);
    $admin->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $admin;
}

// --- App API ------------------------------------------------------------

test('a weekly plan is refused when the outlet has a daily plan that week', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    $daily = $this->actingAs($sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $outlet->id, 'tanggal_visit' => '2026-11-24'])
        ->assertOk();

    $this->actingAs($sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $outlet->id, 'tanggal_visit' => '2026-11-23', 'schedule_scope' => 'weekly'])
        ->assertStatus(400)
        ->assertExactJson([
            'meta' => [
                'code' => 400,
                'status' => 'error',
                'message' => 'Outlet ini sudah punya plan di minggu ini (harian Selasa 24 Nov).',
            ],
            'data' => [
                'reason' => 'plan_week_conflict',
                'existing_plan' => [
                    'id' => $daily->json('data.id'),
                    'schedule_scope' => 'daily',
                    'period_start' => '2026-11-24',
                    'period_end' => '2026-11-24',
                ],
            ],
            'errors' => null,
        ]);

    expect(PlanVisit::query()->where('visitable_id', $outlet->id)->count())->toBe(1);
});

test('a daily plan is refused when the outlet has a weekly plan that week', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    $this->actingAs($sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $outlet->id, 'tanggal_visit' => '2026-11-23', 'schedule_scope' => 'weekly'])
        ->assertOk();

    $this->actingAs($sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $outlet->id, 'tanggal_visit' => '2026-11-27'])
        ->assertStatus(400)
        ->assertJsonPath('meta.message', 'Outlet ini sudah punya plan di minggu ini (mingguan 23 – 29 Nov).')
        ->assertJsonPath('data.existing_plan.schedule_scope', 'weekly');
});

test('a second daily plan in the same week is refused, daily plans in other weeks are allowed', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $post = fn (string $date) => $this->actingAs($sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $outlet->id, 'tanggal_visit' => $date]);

    $post('2026-11-24')->assertOk();
    $post('2026-11-24')->assertStatus(400)
        ->assertJsonPath('meta.message', 'Outlet ini sudah punya plan di minggu ini (harian Selasa 24 Nov).');
    $post('2026-11-26')->assertStatus(400)->assertJsonPath('data.reason', 'plan_week_conflict');
    $post('2026-12-01')->assertOk();
    $post('2026-11-17')->assertStatus(400); // before H+3; unrelated rule still first

    expect(PlanVisit::query()->where('visitable_id', $outlet->id)->pluck('period_start')->map->toDateString()->all())
        ->toBe(['2026-11-24', '2026-12-01']);
});

test('the week runs Monday to Sunday: Sunday and the next Monday are different weeks', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    oneWeekPlan($sales, $outlet, '2026-11-29'); // Sunday
    oneWeekPlan($sales, $outlet, '2026-11-30'); // Monday, next week

    expect(fn () => oneWeekPlan($sales, $outlet, '2026-11-23'))
        ->toThrow(PlanVisitWeekConflictException::class, 'Outlet ini sudah punya plan di minggu ini (harian Minggu 29 Nov).');
    expect(fn () => oneWeekPlan($sales, $outlet, '2026-12-06'))
        ->toThrow(PlanVisitWeekConflictException::class, '(harian Senin 30 Nov)');
});

test('ISO week 53 spans the new year', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    oneWeekPlan($sales, $outlet, '2026-12-31'); // Thursday, ISO 2026-W53

    expect(fn () => oneWeekPlan($sales, $outlet, '2027-01-03'))
        ->toThrow(PlanVisitWeekConflictException::class, '(harian Kamis 31 Des)');
    expect(fn () => oneWeekPlan($sales, $outlet, '2026-12-28', 'weekly'))
        ->toThrow(PlanVisitWeekConflictException::class);

    oneWeekPlan($sales, $outlet, '2027-01-04'); // Monday, ISO 2027-W01

    expect(PlanVisit::query()->where('visitable_id', $outlet->id)->count())->toBe(2);
});

test('the week message names a weekly plan across months', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    oneWeekPlan($sales, $outlet, '2026-11-30', 'weekly');

    expect(fn () => oneWeekPlan($sales, $outlet, '2026-12-02'))
        ->toThrow(PlanVisitWeekConflictException::class, 'Outlet ini sudah punya plan di minggu ini (mingguan 30 Nov – 6 Des).');
});

test('bulk refuses only the outlets already planned that week, with the reason', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'other' => $other] = oneWeekFixture();
    $existing = oneWeekPlan($sales, $outlet, '2026-11-23', 'weekly');

    $response = $this->actingAs($sales, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => '2026-11-25',
        'targets' => [
            ['type' => 'outlet', 'id' => $outlet->id],
            ['type' => 'outlet', 'id' => $other->id],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.created_count', 1)
        ->assertJsonPath('data.failed_count', 1)
        ->assertJsonPath('data.created.0.visitable_id', $other->id);

    expect($response->json('data.failed'))->toBe([[
        'type' => 'outlet',
        'id' => $outlet->id,
        'nama' => $outlet->nama_outlet,
        'message' => 'Outlet ini sudah punya plan di minggu ini (mingguan 23 – 29 Nov).',
        'reason' => 'plan_week_conflict',
        'existing_plan' => [
            'id' => $existing->id,
            'schedule_scope' => 'weekly',
            'period_start' => '2026-11-23',
            'period_end' => '2026-11-29',
        ],
    ]]);
});

// --- Restore, edits and soft deletes -----------------------------------

test('a soft-deleted plan does not hold the week, but restoring it respects the rule', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    $tuesday = oneWeekPlan($sales, $outlet, '2026-11-24');
    $tuesday->delete();

    $thursday = oneWeekPlan($sales, $outlet, '2026-11-26');

    // Re-creating Tuesday would restore the trashed row: refused.
    expect(fn () => oneWeekPlan($sales, $outlet, '2026-11-24'))
        ->toThrow(PlanVisitWeekConflictException::class, '(harian Kamis 26 Nov)');
    expect(fn () => PlanVisit::withTrashed()->findOrFail($tuesday->id)->restore())
        ->toThrow(PlanVisitWeekConflictException::class);
    expect(PlanVisit::withTrashed()->findOrFail($tuesday->id)->trashed())->toBeTrue();

    // The app restores through the same path.
    $this->actingAs($sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $outlet->id, 'tanggal_visit' => '2026-11-24'])
        ->assertStatus(400)
        ->assertJsonPath('data.existing_plan.id', $thursday->id);

    // Once Thursday is gone, Tuesday can come back.
    $thursday->delete();
    expect(oneWeekPlan($sales, $outlet, '2026-11-24')->id)->toBe($tuesday->id);
});

test('import upsert refuses to restore a soft-deleted plan into a taken week', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    $tuesday = oneWeekPlan($sales, $outlet, '2026-11-24');
    $tuesday->delete();
    oneWeekPlan($sales, $outlet, '2026-11-26');

    expect(fn () => PlanVisit::updateOrCreateForPeriod(array_merge(PlanVisit::schedulePayload('2026-11-24'), [
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
    ])))->toThrow(PlanVisitWeekConflictException::class);

    expect(PlanVisit::withTrashed()->findOrFail($tuesday->id)->trashed())->toBeTrue();
});

test('moving, re-targeting or re-assigning a plan into a taken week is refused', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'other' => $other] = oneWeekFixture();
    $otherSales = User::factory()->create();

    oneWeekPlan($sales, $outlet, '2026-11-24');
    $nextWeek = oneWeekPlan($sales, $outlet, '2026-12-01');
    $otherTarget = oneWeekPlan($sales, $other, '2026-11-24');
    oneWeekPlan($otherSales, $outlet, '2026-11-25');
    $otherSalesPlan = PlanVisit::query()->where('user_id', $otherSales->id)->firstOrFail();

    expect(fn () => $nextWeek->update(['tanggal_visit' => '2026-11-27']))->toThrow(PlanVisitWeekConflictException::class);
    expect(fn () => $nextWeek->fresh()->update(['tanggal_visit' => '2026-11-30', 'schedule_scope' => 'weekly']))->not->toThrow(Exception::class);
    expect(fn () => $otherTarget->update(['visitable_id' => $outlet->id]))->toThrow(PlanVisitWeekConflictException::class);
    expect(fn () => $otherSalesPlan->update(['user_id' => $sales->id]))->toThrow(PlanVisitWeekConflictException::class);

    // Changing the scope of the week's only plan keeps it in the same week.
    $tuesday = PlanVisit::query()->where('visitable_id', $outlet->id)->whereDate('period_start', '2026-11-24')->firstOrFail();
    $tuesday->update(['schedule_scope' => 'weekly']);
    expect($tuesday->fresh()->period_start->toDateString())->toBe('2026-11-23');
});

// --- Concurrency ---------------------------------------------------------
// Two-connection MySQL regressions are in tests/Concurrency.

test('inside an import-like transaction a refused row rolls back alone and the next rows carry on', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'other' => $other] = oneWeekFixture();

    DB::transaction(function () use ($sales, $outlet, $other): void {
        oneWeekPlan($sales, $outlet, '2026-11-24');
        expect(fn () => oneWeekPlan($sales, $outlet, '2026-11-26'))->toThrow(PlanVisitWeekConflictException::class);
        oneWeekPlan($sales, $other, '2026-11-26');
    });

    expect(PlanVisit::query()->orderBy('id')->pluck('visitable_id')->all())->toBe([$outlet->id, $other->id]);
});

test('inside an import chunk a lock timeout or deadlock fails the chunk as a unit, not as a row error', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'division' => $division] = oneWeekFixture();

    // The test transaction plays the import chunk's transaction.
    $timeout = new \Illuminate\Database\QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'));
    $timeout->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];
    PlanVisit::creating(function () use ($timeout): void {
        throw $timeout;
    });

    $import = new PlanVisitImport(null, 'weekly');
    $row = Mockery::mock(Row::class);
    $row->shouldReceive('getIndex')->andReturn(2);
    $row->shouldReceive('toArray')->andReturn([
        'username' => $sales->username,
        'kode_outlet' => $outlet->kode_outlet,
        'divisi' => $division->name,
        'schedule_week' => '48',
        'schedule_year' => '2026',
    ]);

    expect(fn () => $import->onRow($row))->toThrow(\Illuminate\Database\DeadlockException::class);

    $summary = (fn () => $this->getSummary())->call($import);
    expect($summary['error_total'])->toBe(0);
});

// --- Admin web and import ----------------------------------------------

test('the admin create form shows the week conflict on the date field', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $this->actingAs(oneWeekAdmin());

    oneWeekPlan($sales, $outlet, '2026-11-24');

    Livewire::test(CreatePlanVisitPage::class)
        ->fillForm([
            'user_id' => $sales->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $outlet->id,
            'schedule_scope' => 'daily',
            'tanggal_visit' => '2026-11-26',
        ])
        ->call('create')
        ->assertHasFormErrors(['tanggal_visit' => 'Outlet ini sudah punya plan di minggu ini (harian Selasa 24 Nov).']);

    Livewire::test(CreatePlanVisitPage::class)
        ->fillForm([
            'user_id' => $sales->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $outlet->id,
            'schedule_scope' => 'weekly',
            'schedule_week_selector' => '48_2026-11-23',
        ])
        ->call('create')
        ->assertHasFormErrors(['schedule_week_selector']);

    expect(PlanVisit::query()->where('visitable_id', $outlet->id)->count())->toBe(1);
});

test('the admin edit form refuses moving a plan into a taken week and keeps the record', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $this->actingAs(oneWeekAdmin());

    oneWeekPlan($sales, $outlet, '2026-11-24');
    $nextWeek = oneWeekPlan($sales, $outlet, '2026-12-01');

    Livewire::test(EditPlanVisitPage::class, ['record' => $nextWeek->getRouteKey()])
        ->fillForm(['schedule_scope' => 'daily', 'tanggal_visit' => '2026-11-27'])
        ->call('save')
        ->assertHasFormErrors(['tanggal_visit' => 'Outlet ini sudah punya plan di minggu ini (harian Selasa 24 Nov).']);

    expect($nextWeek->fresh()->period_start->toDateString())->toBe('2026-12-01');

    Livewire::test(EditPlanVisitPage::class, ['record' => $nextWeek->getRouteKey()])
        ->fillForm(['schedule_scope' => 'daily', 'tanggal_visit' => '2026-12-03'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($nextWeek->fresh()->period_start->toDateString())->toBe('2026-12-03');
});

test('the admin edit form refuses re-assigning a plan to a sales who has the outlet that week, and switches daily to weekly', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $this->actingAs(oneWeekAdmin());
    $otherSales = User::factory()->create();

    oneWeekPlan($sales, $outlet, '2026-11-24');
    $plan = oneWeekPlan($otherSales, $outlet, '2026-11-26');

    Livewire::test(EditPlanVisitPage::class, ['record' => $plan->getRouteKey()])
        ->fillForm(['user_id' => $sales->id, 'schedule_scope' => 'daily', 'tanggal_visit' => '2026-11-26'])
        ->call('save')
        ->assertHasFormErrors(['tanggal_visit' => 'Outlet ini sudah punya plan di minggu ini (harian Selasa 24 Nov).']);

    expect($plan->fresh()->user_id)->toBe($otherSales->id);

    Livewire::test(EditPlanVisitPage::class, ['record' => $plan->getRouteKey()])
        ->fillForm(['schedule_scope' => 'weekly', 'schedule_week_selector' => '48_2026-11-23'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($plan->fresh())
        ->schedule_scope->toBe('weekly')
        ->and($plan->fresh()->period_start->toDateString())->toBe('2026-11-23');
});

test('an import row for a taken week is reported as an error and creates nothing', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'division' => $division] = oneWeekFixture();
    oneWeekPlan($sales, $outlet, '2026-11-24');

    $import = new PlanVisitImport(null, 'weekly');
    $row = Mockery::mock(Row::class);
    $row->shouldReceive('getIndex')->andReturn(2);
    $row->shouldReceive('toArray')->andReturn([
        'username' => $sales->username,
        'kode_outlet' => $outlet->kode_outlet,
        'divisi' => $division->name,
        'schedule_week' => '48',
        'schedule_year' => '2026',
    ]);

    $import->onRow($row);

    $summary = (fn () => $this->getSummary())->call($import);

    expect($summary['created'])->toBe(0)
        ->and($summary['updated'])->toBe(0)
        ->and($summary['error_total'])->toBe(1)
        ->and(collect($summary['errors_export'])->pluck('message')->all())
        ->toBe(['Outlet ini sudah punya plan di minggu ini (harian Selasa 24 Nov).'])
        ->and(PlanVisit::query()->where('visitable_id', $outlet->id)->count())->toBe(1);
});

// --- Matching visits ----------------------------------------------------

test('a second visit in the week is EXTRACALL once the daily plan is realized', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $plan = oneWeekPlan($sales, $outlet, '2026-11-24');

    $first = oneWeekVisit($sales, $outlet, '2026-11-24');
    $second = oneWeekVisit($sales, $outlet, '2026-11-26');

    expect($first->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe($first->id)
        ->and($second->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and(PlanVisitMatcher::shouldMarkPlanned($sales->id, Outlet::class, $outlet->id, '2026-11-25'))->toBeFalse();
});

test('a visit never realizes a daily plan of another ISO week through the one-day window', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'other' => $other] = oneWeekFixture();

    $sunday = oneWeekPlan($sales, $outlet, '2026-11-29');
    $monday = oneWeekPlan($sales, $other, '2026-11-30');

    $mondayVisit = oneWeekVisit($sales, $outlet, '2026-11-30');
    $sundayVisit = oneWeekVisit($sales, $other, '2026-11-29');

    expect($mondayVisit->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and($sundayVisit->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and($sunday->fresh()->realized_at)->toBeNull()
        ->and($monday->fresh()->realized_at)->toBeNull();

    // Inside the week the window still works: Saturday's visit realizes Sunday's plan.
    $saturdayVisit = oneWeekVisit($sales, $outlet, '2026-11-28');
    expect($saturdayVisit->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($sunday->fresh()->realized_visit_id)->toBe($saturdayVisit->id);
});

test('restoring a deleted PLANNED visit after another visit took the week makes it EXTRACALL', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $plan = oneWeekPlan($sales, $outlet, '2026-11-24');

    $tuesday = oneWeekVisit($sales, $outlet, '2026-11-24');
    expect($tuesday->fresh()->tipe_visit)->toBe('PLANNED');
    $tuesday->delete();

    $wednesday = oneWeekVisit($sales, $outlet, '2026-11-25');
    expect($wednesday->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe($wednesday->id);

    Visit::withTrashed()->findOrFail($tuesday->id)->restore();

    expect($tuesday->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and($wednesday->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe($wednesday->id)
        ->and(Visit::query()->where('visitable_id', $outlet->id)->where('tipe_visit', 'PLANNED')->count())->toBe(1);
});

test('a restored visit whose week is still open takes the plan again', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $plan = oneWeekPlan($sales, $outlet, '2026-11-24');

    $visit = oneWeekVisit($sales, $outlet, '2026-11-24');
    $visit->delete();
    expect($plan->fresh()->realized_at)->toBeNull();

    Visit::withTrashed()->findOrFail($visit->id)->restore();

    expect($visit->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe($visit->id);
});

test('the admin bulk restore keeps one PLANNED visit per week', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $plan = oneWeekPlan($sales, $outlet, '2026-11-24');

    $tuesday = oneWeekVisit($sales, $outlet, '2026-11-24');
    $tuesday->delete();
    $wednesday = oneWeekVisit($sales, $outlet, '2026-11-25');
    expect($wednesday->fresh()->tipe_visit)->toBe('PLANNED');
    $wednesday->delete();

    Filament::setCurrentPanel('admin');
    $permissions = collect(['ViewAny:Visit', 'RestoreAny:Visit', 'Restore:Visit'])
        ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
    $role = Role::factory()->create(['name' => 'SUPER ADMIN', 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $role->syncPermissions($permissions);
    $admin = User::factory()->create(['role_id' => $role->id]);
    $admin->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($admin);

    // Both visits were PLANNED when deleted; restored together only one may stay PLANNED.
    Visit::withTrashed()->whereKey([$tuesday->id, $wednesday->id])->update(['tipe_visit' => 'PLANNED']);

    Livewire::test(\App\Filament\Resources\Visits\Pages\ListVisits::class)
        ->filterTable('trashed', false)
        ->callTableBulkAction('restore', [$tuesday->id, $wednesday->id]);

    expect(Visit::query()->whereKey([$tuesday->id, $wednesday->id])->count())->toBe(2)
        ->and(Visit::query()->where('visitable_id', $outlet->id)->where('tipe_visit', 'PLANNED')->count())->toBe(1)
        ->and($plan->fresh()->realized_visit_id)->not->toBeNull();
});

test('two PLANNED visits validated before either was saved: only the first keeps PLANNED', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();
    $plan = oneWeekPlan($sales, $outlet, '2026-11-24');

    // Both admin forms validated PLANNED against the still-open plan, then saved in turn.
    $visit = fn (string $date) => Visit::create([
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'tanggal_visit' => $date,
        'tipe_visit' => 'PLANNED',
        'check_in_time' => $date.' 10:00:00',
        'latlong_in' => '0,0',
    ]);
    $tuesday = $visit('2026-11-24');
    $wednesday = $visit('2026-11-25');

    expect($tuesday->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($wednesday->fresh()->tipe_visit)->toBe('EXTRACALL')
        ->and($plan->fresh()->realized_visit_id)->toBe($tuesday->id);
});

test('a plan copy loaded before another request moved or re-targeted it cannot be saved', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'other' => $other] = oneWeekFixture();
    oneWeekPlan($sales, $other, '2026-12-01');
    $plan = oneWeekPlan($sales, $outlet, '2026-11-24');

    $copyA = PlanVisit::findOrFail($plan->id);
    $copyB = PlanVisit::findOrFail($plan->id);

    // B re-targets to an outlet already planned next week; A then moves its old copy to next week.
    $copyB->update(['visitable_id' => $other->id]);

    expect(fn () => $copyA->update(['tanggal_visit' => '2026-12-03']))
        ->toThrow(\App\Exceptions\PlanVisitStaleException::class, 'Data ini baru saja diubah di tempat lain. Muat ulang halaman lalu coba lagi.');

    expect(PlanVisit::query()->where('visitable_id', $other->id)->count())->toBe(2) // B's re-target in this week + next week's
        ->and(PlanVisit::query()->where('visitable_id', $other->id)->whereDate('period_start', '>=', '2026-11-30')->count())->toBe(1);

    // A freshly loaded copy saves normally.
    PlanVisit::findOrFail($plan->id)->update(['tanggal_visit' => '2026-11-26']);
    expect(PlanVisit::findOrFail($plan->id)->period_start->toDateString())->toBe('2026-11-26');
});

test('a visit copy loaded before another request moved it cannot be saved', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'other' => $other] = oneWeekFixture();
    $visit = oneWeekVisit($sales, $outlet, '2026-11-24');

    $copyA = Visit::findOrFail($visit->id);
    Visit::findOrFail($visit->id)->update(['visitable_id' => $other->id]);

    expect(fn () => $copyA->update(['tanggal_visit' => '2026-11-25']))
        ->toThrow(\App\Exceptions\PlanVisitStaleException::class);
    expect(Visit::findOrFail($visit->id)->tanggal_visit->toDateString())->toBe('2026-11-24');
});

test('the admin edit form shows a stale-record error when the plan changed meanwhile', function () {
    ['sales' => $sales, 'outlet' => $outlet, 'other' => $other] = oneWeekFixture();
    $this->actingAs(oneWeekAdmin());
    $plan = oneWeekPlan($sales, $outlet, '2026-12-01');

    $page = Livewire::test(EditPlanVisitPage::class, ['record' => $plan->getRouteKey()]);
    PlanVisit::findOrFail($plan->id)->update(['visitable_id' => $other->id]);

    $page->fillForm(['schedule_scope' => 'daily', 'tanggal_visit' => '2026-12-03'])
        ->call('save')
        ->assertHasFormErrors(['tanggal_visit' => 'Data ini baru saja diubah di tempat lain. Muat ulang halaman lalu coba lagi.']);

    expect(PlanVisit::findOrFail($plan->id)->period_start->toDateString())->toBe('2026-12-01');
});

// --- Existing data -------------------------------------------------------

test('duplicates from before the rule are kept, counted by the command, and moving one applies the rule', function () {
    ['sales' => $sales, 'outlet' => $outlet] = oneWeekFixture();

    $row = fn (string $scope, string $start, string $end, array $extra = []) => DB::table('plan_visits')->insertGetId(array_merge([
        'user_id' => $sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'schedule_scope' => $scope,
        'tanggal_visit' => $start,
        'period_start' => $start,
        'period_end' => $end,
        'created_at' => now(),
        'updated_at' => now(),
    ], $extra));

    $weekly = $row('weekly', '2026-11-23', '2026-11-29');
    $tuesday = $row('daily', '2026-11-24', '2026-11-24');
    $row('daily', '2026-11-29', '2026-11-29');
    $row('daily', '2026-11-25', '2026-11-25', ['deleted_at' => now()]);
    $row('daily', '2026-12-01', '2026-12-01');

    $this->artisan('plan-visits:week-conflicts')
        ->expectsOutputToContain('Minggu bentrok (sales + target + minggu): 1')
        ->expectsOutputToContain('Plan aktif di luar satu-per-minggu: 2')
        ->expectsOutputToContain('Di antaranya campuran harian + mingguan: 1')
        ->assertSuccessful();

    // Other edits of an old duplicate are fine; moving it applies the rule.
    PlanVisit::findOrFail($tuesday)->update(['realized_at' => now()]);
    expect(fn () => PlanVisit::findOrFail($tuesday)->update(['tanggal_visit' => '2026-11-27']))
        ->toThrow(PlanVisitWeekConflictException::class);
    expect(fn () => PlanVisit::findOrFail($weekly)->update(['user_id' => User::factory()->create()->id]))->not->toThrow(Exception::class);
    expect(PlanVisit::query()->count())->toBe(4);
});
