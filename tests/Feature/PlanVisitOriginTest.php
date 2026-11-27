<?php

use App\Filament\Resources\PlanVisits\PlanVisitResource;
use App\Http\Resources\PlanVisit\PlanVisitCompactResource;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\Region;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\PlanVisitWeeklyCutoff;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

// Wednesday, before the default Wednesday 17:00 weekly cut-off.
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-07-22 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{hierarchy: array<string, mixed>, user: User, outlet: Outlet}
 */
function originPlanFixture(string $code = 'ORG-001'): array
{
    $suffix = uniqid('origin-', true);
    $bu = BadanUsaha::create(['name' => 'BU-'.$suffix]);
    $div = Division::create(['name' => 'DIV-'.$suffix, 'badanusaha_id' => $bu->id]);
    $reg = Region::create(['name' => 'REG-'.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id]);
    $clus = Cluster::create(['name' => 'CLUS-'.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id]);

    $role = Role::create([
        'name' => 'Role-'.uniqid(),
        'can_access_web' => true,
        'organizational_scope_level' => 'cluster',
    ]);
    $user = User::factory()->create(['role_id' => $role->id]);
    $user->badanUsahas()->attach($bu->id);
    $user->divisis()->attach($div->id);
    $user->regions()->attach($reg->id);
    $user->clusters()->attach($clus->id);

    $outlet = Outlet::create([
        'kode_outlet' => $code.'-'.uniqid(),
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

    return ['user' => $user->fresh(), 'outlet' => $outlet];
}

test('a plan made from the app is recorded as made by the sales themself', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'tanggal_visit' => now()->addDays(3)->toDateString(),
        'outlet_id' => $outlet->id,
    ]);

    $response->assertOk()
        ->assertJsonPath('data.source', 'app')
        ->assertJsonPath('data.origin', 'self')
        ->assertJsonPath('data.created_by', $user->id)
        ->assertJsonPath('data.can_delete', true);

    $plan = PlanVisit::query()->sole();
    expect($plan->created_by)->toBe($user->id)
        ->and($plan->source)->toBe(PlanVisit::SOURCE_APP)
        ->and($plan->schedule_scope)->toBe('daily');
});

test('the app can create weekly plans in bulk for the week of the given date', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    $other = Outlet::create(array_merge($outlet->only([
        'alamat_outlet', 'nama_pemilik_outlet', 'nomer_tlp_outlet', 'distric', 'latlong',
        'badanusaha_id', 'divisi_id', 'region_id', 'cluster_id', 'status_outlet',
    ]), ['kode_outlet' => 'ORG-002-'.uniqid(), 'nama_outlet' => 'Outlet 2']));

    // Thursday of next week: the plan covers Monday 27 Jul - Sunday 2 Aug.
    $response = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => '2026-07-30',
        'schedule_scope' => 'weekly',
        'targets' => [
            ['type' => 'outlet', 'id' => $outlet->id],
            ['type' => 'outlet', 'id' => $other->id],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.schedule_scope', 'weekly')
        ->assertJsonPath('data.created_count', 2)
        ->assertJsonPath('data.created.0.schedule_scope', 'weekly')
        ->assertJsonPath('data.created.0.period_start', '2026-07-27')
        ->assertJsonPath('data.created.0.period_end', '2026-08-02')
        ->assertJsonPath('data.created.0.origin', 'self');

    expect(PlanVisit::query()->where('schedule_scope', 'weekly')->where('source', 'app')->count())->toBe(2);
});

test('weekly plans follow the weekly cut-off instead of the daily H+N rule', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();

    // The exact cutoff instant is still allowed.
    Carbon::setTestNow(Carbon::parse('2026-07-22 17:00:00'));
    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'tanggal_visit' => '2026-07-22',
        'schedule_scope' => 'weekly',
        'outlet_id' => $outlet->id,
    ])->assertOk()->assertJsonPath('data.period_start', fn ($value) => $value !== null);

    PlanVisit::query()->forceDelete();
    Carbon::setTestNow(Carbon::parse('2026-07-22 17:00:00.000001'));

    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'tanggal_visit' => '2026-07-22',
        'schedule_scope' => 'weekly',
        'outlet_id' => $outlet->id,
    ])->assertStatus(400)
        ->assertJsonPath('meta.message', fn (string $message) => str_contains($message, PlanVisitWeeklyCutoff::label()));

    expect(PlanVisit::query()->count())->toBe(0);
});

test('weekly creation honours the cut-off of the sales cluster', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    ['user' => $other, 'outlet' => $otherOutlet] = originPlanFixture('ORG-002');
    $cluster = $user->clusters()->first();

    SystemSetting::factory()->global()->create();
    SystemSetting::factory()->forCluster($cluster)->inheriting()->create([
        'badanusaha_id' => $cluster->badanusaha_id, 'division_id' => $cluster->divisi_id, 'region_id' => $cluster->region_id,
        'plan_cutoff_day' => 3, 'plan_cutoff_time' => '12:00',
    ]);

    // Thursday 11:00: the Global cut-off (Rabu 17.00) has passed, the cluster's (Kamis 12.00) not yet.
    Carbon::setTestNow(Carbon::parse('2026-07-23 11:00:00'));
    $weekly = fn (User $sales, Outlet $target) => $this->actingAs($sales, 'sanctum')->postJson('/api/planvisit', [
        'tanggal_visit' => '2026-07-20',
        'schedule_scope' => 'weekly',
        'outlet_id' => $target->id,
    ]);

    $weekly($user, $outlet)->assertOk();
    $weekly($other, $otherOutlet)->assertStatus(400)
        ->assertJsonPath('meta.message', fn (string $message) => str_contains($message, 'Rabu 17.00'));

    // The admin form checks the cut-off of the sales the plan is for.
    PlanVisitResource::assertWeeklyCreationAllowed(['schedule_scope' => 'weekly', 'period_start' => '2026-07-20', 'user_id' => $user->id]);
    expect(fn () => PlanVisitResource::assertWeeklyCreationAllowed(['schedule_scope' => 'weekly', 'period_start' => '2026-07-20', 'user_id' => $other->id]))
        ->toThrow(ValidationException::class);

    Carbon::setTestNow(Carbon::parse('2026-07-23 12:00:01'));
    PlanVisit::query()->forceDelete();
    $weekly($user, $outlet)->assertStatus(400)
        ->assertJsonPath('meta.message', fn (string $message) => str_contains($message, 'Kamis 12.00'));
});

test('a weekly plan for the same target and week is refused once', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    $payload = ['tanggal_visit' => '2026-07-28', 'schedule_scope' => 'weekly', 'outlet_id' => $outlet->id];

    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', $payload)->assertOk();
    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', array_merge($payload, ['tanggal_visit' => '2026-07-31']))
        ->assertStatus(400)
        ->assertJsonPath('meta.message', "{$outlet->nama_outlet} sudah punya plan mingguan 27 Jul – 2 Agu.")
        ->assertJsonPath('data.reason', 'plan_week_conflict')
        ->assertJsonPath('data.existing_plan.schedule_scope', 'weekly')
        ->assertJsonPath('data.existing_plan.period_start', '2026-07-27')
        ->assertJsonPath('data.existing_plan.period_end', '2026-08-02');
});

test('a plan set by management cannot be deleted from the app', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    $manager = User::factory()->create(['nama_lengkap' => 'Manajer Area']);

    $plan = PlanVisit::createOrRestoreForPeriod(array_merge(
        PlanVisit::schedulePayload(now()->addDays(5)),
        [
            'user_id' => $user->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $outlet->id,
            'created_by' => $manager->id,
            'source' => PlanVisit::SOURCE_WEB,
        ],
    ));

    expect($plan->origin())->toBe('assigned');

    $this->actingAs($user, 'sanctum')->deleteJson("/api/planvisit/{$plan->id}")
        ->assertStatus(400)
        ->assertJsonPath('meta.message', 'Plan visit ini ditetapkan oleh Manajer Area dan hanya bisa diubah dari web');

    expect($plan->fresh()->trashed())->toBeFalse();
});

test('the sales can delete their own future weekly plan and the deleter is recorded', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();

    $id = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'tanggal_visit' => '2026-07-27',
        'schedule_scope' => 'weekly',
        'outlet_id' => $outlet->id,
    ])->assertOk()->json('data.id');

    $this->actingAs($user, 'sanctum')->deleteJson("/api/planvisit/{$id}")->assertOk();

    $plan = PlanVisit::withTrashed()->findOrFail($id);
    expect($plan->trashed())->toBeTrue()
        ->and($plan->deleted_by)->toBe($user->id)
        ->and($plan->created_by)->toBe($user->id);
});

test('a plan whose period already started cannot be deleted', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();

    // The sales' own weekly plan for the running week.
    $plan = PlanVisit::createOrRestoreForPeriod(array_merge(
        PlanVisit::schedulePayload(now(), 'weekly'),
        [
            'user_id' => $user->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $outlet->id,
            'created_by' => $user->id,
            'source' => PlanVisit::SOURCE_APP,
        ],
    ));

    $this->actingAs($user, 'sanctum')->deleteJson("/api/planvisit/{$plan->id}")
        ->assertStatus(400)
        ->assertJsonPath('meta.message', 'Plan visit yang sudah berjalan tidak dapat dihapus, hanya plan untuk besok dan seterusnya');
});

test('plans without a recorded origin keep the old delete rule', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    $base = ['user_id' => $user->id, 'visitable_type' => Outlet::class, 'visitable_id' => $outlet->id];

    $daily = PlanVisit::withoutEvents(fn () => PlanVisit::create(array_merge(PlanVisit::schedulePayload(now()->addDays(4)), $base)));
    $weekly = PlanVisit::withoutEvents(fn () => PlanVisit::create(array_merge(PlanVisit::schedulePayload(now()->addWeek(), 'weekly'), $base)));

    expect($daily->origin())->toBeNull()
        ->and($daily->canBeDeletedFromApp())->toBeTrue()
        ->and($weekly->canBeDeletedFromApp())->toBeFalse();

    $this->actingAs($user, 'sanctum')->deleteJson("/api/planvisit/{$weekly->id}")
        ->assertStatus(400)
        ->assertJsonPath('meta.message', 'Plan visit mingguan tidak dapat dihapus');
});

test('the plan list tells the app who made each plan', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    $manager = User::factory()->create(['nama_lengkap' => 'Supervisor A']);

    PlanVisit::createOrRestoreForPeriod(array_merge(
        PlanVisit::schedulePayload('2026-07-27', 'weekly'),
        [
            'user_id' => $user->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $outlet->id,
            'created_by' => $manager->id,
            'source' => PlanVisit::SOURCE_IMPORT,
        ],
    ));

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/planvisit?period=week&date=2026-07-27')
        ->assertOk()
        ->assertJsonPath('data.0.source', 'import')
        ->assertJsonPath('data.0.origin', 'assigned')
        ->assertJsonPath('data.0.creator.nama_lengkap', 'Supervisor A')
        ->assertJsonPath('data.0.can_delete', false);
});

test('an import over an existing plan keeps the original creator', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    $manager = User::factory()->create();
    $attributes = array_merge(PlanVisit::schedulePayload('2026-07-27', 'weekly'), [
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
    ]);

    PlanVisit::createOrRestoreForPeriod(array_merge($attributes, ['created_by' => $user->id, 'source' => PlanVisit::SOURCE_APP]));
    [$plan, $created] = PlanVisit::updateOrCreateForPeriod(array_merge($attributes, ['created_by' => $manager->id, 'source' => PlanVisit::SOURCE_IMPORT]));

    expect($created)->toBeFalse()
        ->and($plan->created_by)->toBe($user->id)
        ->and($plan->source)->toBe(PlanVisit::SOURCE_APP);
});

test('a plan created by a logged-in admin without an explicit creator records that admin', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();
    $admin = User::factory()->create();
    $this->actingAs($admin);

    $plan = PlanVisit::createOrRestoreForPeriod(array_merge(PlanVisit::schedulePayload(now()->addDays(4)), [
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
    ]));

    expect($plan->created_by)->toBe($admin->id)
        ->and($plan->origin())->toBe('assigned')
        ->and((new PlanVisitCompactResource($plan))->resolve(request())['can_delete'])->toBeFalse();
});

test('the week filter accepts the year as tahun, as the mobile app sends it', function () {
    ['user' => $user, 'outlet' => $outlet] = originPlanFixture();

    PlanVisit::createOrRestoreForPeriod(array_merge(PlanVisit::schedulePayload('2026-07-27', 'weekly'), [
        'user_id' => $user->id,
        'visitable_type' => Outlet::class,
        'visitable_id' => $outlet->id,
        'created_by' => $user->id,
        'source' => PlanVisit::SOURCE_APP,
    ]));

    // 22 Jul 2026 is in ISO week 30; the plan is in week 31.
    foreach (['tahun', 'year'] as $yearKey) {
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/planvisit?period=week&{$yearKey}=2026&week=31")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.period_start', '2026-07-27');

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/planvisit?period=week&{$yearKey}=2026&week=30")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
});
