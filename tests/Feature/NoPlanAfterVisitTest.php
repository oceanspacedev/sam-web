<?php

use App\Exceptions\PlanVisitAlreadyVisitedException;
use App\Filament\Resources\PlanVisits\Pages\CreatePlanVisit as CreatePlanVisitPage;
use App\Filament\Resources\PlanVisits\Pages\EditPlanVisit as EditPlanVisitPage;
use App\Imports\PlanVisitImport;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\Register;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Maatwebsite\Excel\Row;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

/*
 * No plan for a target the sales already visited in that ISO week (owner
 * decision 2026-11-27). Clock: Monday 23 Nov 2026 10:00; the week runs
 * Monday 23 – Sunday 29 Nov and the app may still plan Thursday 26 (H+3)
 * and this week as a weekly plan (before Wednesday 17:00).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-23 10:00:00');
    $this->org = $this->reportHierarchy();
    $this->sales = $this->reportSales($this->org);
    $this->outlet = $this->reportOutlet($this->org, ['nama_outlet' => 'TOKO SATU']);
    $this->other = $this->reportOutlet($this->org, ['nama_outlet' => 'TOKO DUA']);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('the app refuses a daily or weekly plan for an outlet already visited this week', function (): void {
    $visit = $this->visitFor($this->sales, $this->outlet, '2026-11-23');

    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $this->outlet->id, 'tanggal_visit' => '2026-11-26'])
        ->assertStatus(400)
        ->assertExactJson([
            'meta' => [
                'code' => 400,
                'status' => 'error',
                'message' => 'Outlet ini sudah dikunjungi minggu ini (Senin 23 Nov), plan tidak bisa dibuat.',
            ],
            'data' => [
                'reason' => 'visited_this_week',
                'visit' => ['id' => $visit->id, 'tanggal_visit' => '2026-11-23'],
            ],
            'errors' => null,
        ]);

    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $this->outlet->id, 'tanggal_visit' => '2026-11-23', 'schedule_scope' => 'weekly'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'visited_this_week');

    // Next week is a new week.
    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit', ['outlet_id' => $this->outlet->id, 'tanggal_visit' => '2026-12-01'])
        ->assertOk();

    expect(PlanVisit::query()->where('visitable_id', $this->outlet->id)->count())->toBe(1);
});

test('a visit by another sales, or a soft-deleted visit, does not block the plan', function (): void {
    $this->visitFor($this->reportSales($this->org), $this->outlet, '2026-11-23');
    $this->visitFor($this->sales, $this->other, '2026-11-23')->delete();

    $this->actingAs($this->sales, 'sanctum')
        ->postJson('/api/planvisit/bulk', [
            'tanggal_visit' => '2026-11-26',
            'targets' => [['type' => 'outlet', 'id' => $this->outlet->id], ['type' => 'outlet', 'id' => $this->other->id]],
        ])
        ->assertOk()
        ->assertJsonPath('data.created_count', 2);
});

test('bulk refuses only the outlets already visited this week, with the reason', function (): void {
    $visit = $this->visitFor($this->sales, $this->outlet, '2026-11-24');

    $response = $this->actingAs($this->sales, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => '2026-11-26',
        'targets' => [['type' => 'outlet', 'id' => $this->outlet->id], ['type' => 'outlet', 'id' => $this->other->id]],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.created_count', 1)
        ->assertJsonPath('data.created.0.visitable_id', $this->other->id);

    expect($response->json('data.failed'))->toBe([[
        'type' => 'outlet',
        'id' => $this->outlet->id,
        'nama' => 'TOKO SATU',
        'message' => 'Outlet ini sudah dikunjungi minggu ini (Selasa 24 Nov), plan tidak bisa dibuat.',
        'reason' => 'visited_this_week',
        'visit' => ['id' => $visit->id, 'tanggal_visit' => '2026-11-24'],
    ]]);
});

test('a plan made before the visit stays and is realized by it', function (): void {
    $plan = $this->planFor($this->sales, $this->outlet, '2026-11-26');
    $visit = $this->visitFor($this->sales, $this->outlet, '2026-11-26');

    expect($visit->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe($visit->id);

    // Non-week edits of that plan still work.
    $plan->fresh()->update(['realized_at' => now()]);
    expect($plan->fresh()->realized_at)->not->toBeNull();
});

test('restoring, moving, re-targeting or re-assigning a plan into a visited week is refused', function (): void {
    $this->visitFor($this->sales, $this->outlet, '2026-11-24');

    $deleted = PlanVisit::withoutEvents(fn () => PlanVisit::create([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-27'),
    ]));
    $deleted->delete();

    expect(fn () => PlanVisit::withTrashed()->findOrFail($deleted->id)->restore())
        ->toThrow(PlanVisitAlreadyVisitedException::class, 'Outlet ini sudah dikunjungi minggu ini (Selasa 24 Nov), plan tidak bisa dibuat.');
    expect(fn () => PlanVisit::createOrRestoreForPeriod([
        'user_id' => $this->sales->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $this->outlet->id,
        ...PlanVisit::schedulePayload('2026-11-27'),
    ]))->toThrow(PlanVisitAlreadyVisitedException::class);
    expect(PlanVisit::withTrashed()->findOrFail($deleted->id)->trashed())->toBeTrue();

    $nextWeek = $this->planFor($this->sales, $this->outlet, '2026-12-02');
    $otherOutlet = $this->planFor($this->sales, $this->other, '2026-11-26');
    $otherSales = $this->planFor($this->reportSales($this->org), $this->outlet, '2026-11-26');

    expect(fn () => $nextWeek->update(['tanggal_visit' => '2026-11-28']))->toThrow(PlanVisitAlreadyVisitedException::class);
    expect(fn () => $otherOutlet->update(['visitable_id' => $this->outlet->id]))->toThrow(PlanVisitAlreadyVisitedException::class);
    expect(fn () => $otherSales->update(['user_id' => $this->sales->id]))->toThrow(PlanVisitAlreadyVisitedException::class);
});

test('a LEAD/NOO target gets its own label', function (): void {
    $register = Register::factory()->create($this->org);
    Carbon::setTestNow('2026-11-30 10:00:00');
    $this->visitFor($this->sales, $register, '2026-11-30');

    expect(fn () => $this->planFor($this->sales, $register, '2026-12-03'))
        ->toThrow(PlanVisitAlreadyVisitedException::class, 'LEAD/NOO ini sudah dikunjungi minggu ini (Senin 30 Nov), plan tidak bisa dibuat.');
});

test('the admin form refuses creating or moving a plan into a visited week', function (): void {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->reportAdmin(permissions: ['Create:PlanVisit', 'Update:PlanVisit', 'View:PlanVisit', 'ViewAny:PlanVisit']));
    $this->visitFor($this->sales, $this->outlet, '2026-11-23');

    Livewire::test(CreatePlanVisitPage::class)
        ->fillForm([
            'user_id' => $this->sales->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $this->outlet->id,
            'schedule_scope' => 'daily',
            'tanggal_visit' => '2026-11-27',
        ])
        ->call('create')
        ->assertHasFormErrors(['tanggal_visit' => 'Outlet ini sudah dikunjungi minggu ini (Senin 23 Nov), plan tidak bisa dibuat.']);

    $nextWeek = $this->planFor($this->sales, $this->outlet, '2026-12-01');

    Livewire::test(EditPlanVisitPage::class, ['record' => $nextWeek->getRouteKey()])
        ->fillForm(['schedule_scope' => 'daily', 'tanggal_visit' => '2026-11-28'])
        ->call('save')
        ->assertHasFormErrors(['tanggal_visit']);

    expect($nextWeek->fresh()->period_start->toDateString())->toBe('2026-12-01')
        ->and(PlanVisit::query()->where('visitable_id', $this->outlet->id)->count())->toBe(1);
});

test('an import row for an outlet visited that week is an error and creates nothing', function (): void {
    // Uploaded the week before, so week 48 is still open for a weekly import.
    Carbon::setTestNow('2026-11-16 10:00:00');
    $this->visitFor($this->sales, $this->outlet, '2026-11-24');

    $import = new PlanVisitImport(null, 'weekly');
    $row = Mockery::mock(Row::class);
    $row->shouldReceive('getIndex')->andReturn(2);
    $row->shouldReceive('toArray')->andReturn([
        'username' => $this->sales->username,
        'kode_outlet' => $this->outlet->kode_outlet,
        'divisi' => Division::findOrFail($this->org['divisi_id'])->name,
        'schedule_week' => '48',
        'schedule_year' => '2026',
    ]);

    $import->onRow($row);

    $summary = (fn () => $this->getSummary())->call($import);

    expect($summary['created'])->toBe(0)
        ->and(collect($summary['errors_export'])->pluck('message')->all())
        ->toBe(['Outlet ini sudah dikunjungi minggu ini (Selasa 24 Nov), plan tidak bisa dibuat.'])
        ->and(PlanVisit::query()->count())->toBe(0);
});

test('a stale copy cannot move a plan into a week where its current target was visited', function (): void {
    // TOKO DUA was visited next week; the plan is for TOKO SATU this week.
    $this->visitFor($this->sales, $this->other, '2026-12-01');
    $plan = $this->planFor($this->sales, $this->outlet, '2026-11-26');

    $copyA = PlanVisit::findOrFail($plan->id);

    // B re-targets the plan to TOKO DUA (allowed: same week, not visited this week).
    PlanVisit::findOrFail($plan->id)->update(['visitable_id' => $this->other->id]);

    // A moves its old copy (still TOKO SATU) into next week, where TOKO DUA was visited.
    expect(fn () => $copyA->update(['tanggal_visit' => '2026-12-03']))
        ->toThrow(\App\Exceptions\PlanVisitStaleException::class);

    expect(PlanVisit::findOrFail($plan->id)->period_start->toDateString())->toBe('2026-11-26');
});
