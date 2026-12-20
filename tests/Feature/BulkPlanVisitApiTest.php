<?php

use App\Exceptions\PlanVisitRuleException;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\PlanVisit;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Carbon\Carbon;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-07-20 09:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function bulkPlanHierarchy(string $suffix = ''): array
{
    $suffix = $suffix ?: uniqid('bulk-plan-', true);

    $bu = BadanUsaha::create(['name' => 'BU-'.$suffix]);
    $div = Division::create(['name' => 'DIV-'.$suffix, 'badanusaha_id' => $bu->id]);
    $reg = Region::create(['name' => 'REG-'.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id]);
    $clus = Cluster::create(['name' => 'CLUS-'.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id]);

    return ['bu' => $bu, 'div' => $div, 'reg' => $reg, 'clus' => $clus];
}

function bulkPlanUser(array $hierarchy, array $extraClusters = []): User
{
    $role = Role::create([
        'name' => 'Role-'.uniqid(),
        'can_access_web' => true,
        'organizational_scope_level' => 'cluster',
    ]);

    $user = User::factory()->create([
        'role_id' => $role->id,
    ]);

    $user->badanUsahas()->attach($hierarchy['bu']->id);
    $user->divisis()->attach($hierarchy['div']->id);
    $user->regions()->attach($hierarchy['reg']->id);
    $user->clusters()->attach($hierarchy['clus']->id);

    foreach ($extraClusters as $cluster) {
        $user->clusters()->attach($cluster->id);
    }

    return $user->fresh();
}

function bulkPlanOutlet(array $hierarchy, string $code, ?Cluster $cluster = null): Outlet
{
    return Outlet::create([
        'kode_outlet' => $code,
        'nama_outlet' => 'Outlet '.$code,
        'alamat_outlet' => 'Alamat '.$code,
        'nama_pemilik_outlet' => 'Pemilik '.$code,
        'nomer_tlp_outlet' => '081234567890',
        'distric' => 'D01',
        'latlong' => '-6.2000,106.8166',
        'badanusaha_id' => $hierarchy['bu']->id,
        'divisi_id' => $hierarchy['div']->id,
        'region_id' => $hierarchy['reg']->id,
        'cluster_id' => ($cluster ?? $hierarchy['clus'])->id,
        'status_outlet' => 'MAINTAIN',
    ]);
}

function bulkPlanRegister(array $hierarchy, User $user, string $code, ?string $status = 'PENDING', string $type = 'NOO'): Register
{
    return Register::factory()->create([
        'kode_outlet' => $code,
        'nama_outlet' => 'Register '.$code,
        'alamat_outlet' => 'Alamat '.$code,
        'distric' => 'D01',
        'latlong' => '-6.2000,106.8166',
        'badanusaha_id' => $hierarchy['bu']->id,
        'divisi_id' => $hierarchy['div']->id,
        'region_id' => $hierarchy['reg']->id,
        'cluster_id' => $hierarchy['clus']->id,
        'created_by_id' => $user->id,
        'tm_id' => $user->id,
        'status' => $status,
        'type' => $type,
    ]);
}

function bulkPlanDate(int $days = 3): string
{
    return now()->addDays($days)->toDateString();
}

test('bulk plan visit creates plans for multiple outlets in one request', function () {
    $hierarchy = bulkPlanHierarchy();
    $user = bulkPlanUser($hierarchy);
    $outlets = collect(['BLK-001', 'BLK-002', 'BLK-003'])->map(fn ($code) => bulkPlanOutlet($hierarchy, $code));
    $date = bulkPlanDate();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => $date,
        'targets' => $outlets->map(fn (Outlet $outlet) => ['type' => 'outlet', 'id' => $outlet->id])->all(),
    ]);

    $response->assertOk()
        ->assertJsonPath('meta.code', 200)
        ->assertJsonPath('meta.status', 'success')
        ->assertJsonPath('meta.message', '3 dari 3 plan visit berhasil ditambahkan')
        ->assertJsonPath('data.tanggal_visit', $date)
        ->assertJsonPath('data.requested', 3)
        ->assertJsonPath('data.created_count', 3)
        ->assertJsonPath('data.failed_count', 0)
        ->assertJsonPath('data.failed', [])
        ->assertJsonPath('errors', null)
        ->assertJsonCount(3, 'data.created');

    expect(collect($response->json('data.created'))->pluck('visitable_id')->all())
        ->toBe($outlets->pluck('id')->all())
        ->and(collect($response->json('data.created'))->pluck('visitable_type')->unique()->all())
        ->toBe(['outlet']);

    expect(PlanVisit::query()
        ->where('user_id', $user->id)
        ->where('visitable_type', Outlet::class)
        ->where('schedule_scope', 'daily')
        ->whereDate('period_start', $date)
        ->count())->toBe(3);
});

test('bulk plan visit supports a mix of outlet and register targets', function () {
    $hierarchy = bulkPlanHierarchy();
    $user = bulkPlanUser($hierarchy);
    SystemSetting::factory()->global()->allowRegisterVisit(true)->create();

    $outlet = bulkPlanOutlet($hierarchy, 'BLK-MIX-1');
    $lead = bulkPlanRegister($hierarchy, $user, 'BLK-LEAD-1', 'PENDING', 'LEAD');

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => bulkPlanDate(),
        'targets' => [
            ['type' => 'outlet', 'id' => $outlet->id],
            ['type' => 'register', 'id' => $lead->id],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.created_count', 2)
        ->assertJsonPath('data.failed_count', 0)
        ->assertJsonPath('data.created.0.visitable_type', 'outlet')
        ->assertJsonPath('data.created.0.visitable_id', $outlet->id)
        ->assertJsonPath('data.created.1.visitable_type', 'register')
        ->assertJsonPath('data.created.1.visitable_id', $lead->id);

    expect(PlanVisit::query()
        ->where('user_id', $user->id)
        ->where('visitable_type', Register::class)
        ->where('visitable_id', $lead->id)
        ->exists())->toBeTrue();
});

test('bulk plan visit reports partial success with per-target failure messages', function () {
    $hierarchy = bulkPlanHierarchy();
    $strictCluster = Cluster::create([
        'name' => 'CLUS-STRICT-'.uniqid(),
        'badanusaha_id' => $hierarchy['bu']->id,
        'divisi_id' => $hierarchy['div']->id,
        'region_id' => $hierarchy['reg']->id,
    ]);
    $user = bulkPlanUser($hierarchy, [$strictCluster]);

    SystemSetting::factory()->global()->allowRegisterVisit(true)->withMinDays(3)->create();
    SystemSetting::factory()->forCluster($strictCluster)->withMinDays(7)->create();

    $date = bulkPlanDate(3);

    $ok = bulkPlanOutlet($hierarchy, 'BLK-OK');
    $alreadyPlanned = bulkPlanOutlet($hierarchy, 'BLK-DUP');
    $tooEarly = bulkPlanOutlet($hierarchy, 'BLK-EARLY', $strictCluster);
    $foreign = bulkPlanOutlet(bulkPlanHierarchy('foreign'), 'BLK-FOREIGN');
    $approvedRegister = bulkPlanRegister($hierarchy, $user, 'BLK-APPR', 'APPROVED');

    $existing = PlanVisit::create(array_merge(
        PlanVisit::schedulePayload(Carbon::parse($date)->startOfDay(), 'daily'),
        [
            'user_id' => $user->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $alreadyPlanned->id,
        ]
    ));

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => $date,
        'targets' => [
            ['type' => 'outlet', 'id' => $ok->id],
            ['type' => 'outlet', 'id' => $alreadyPlanned->id],
            ['type' => 'outlet', 'id' => $foreign->id],
            ['type' => 'outlet', 'id' => $tooEarly->id],
            ['type' => 'register', 'id' => $approvedRegister->id],
            ['type' => 'register', 'id' => 99999999],
        ],
    ], ['X-App-Version' => '2.8.0']);

    $response->assertOk()
        ->assertJsonPath('meta.code', 200)
        ->assertJsonPath('meta.message', '1 dari 6 plan visit berhasil ditambahkan')
        ->assertJsonPath('data.requested', 6)
        ->assertJsonPath('data.created_count', 1)
        ->assertJsonPath('data.failed_count', 5)
        ->assertJsonPath('data.created.0.visitable_id', $ok->id);

    expect($response->json('data.failed'))->toBe([
        [
            'type' => 'outlet',
            'id' => $alreadyPlanned->id,
            'nama' => 'Outlet BLK-DUP',
            'message' => PlanVisitRuleException::forExisting($existing)->getMessage(),
            'reason' => 'plan_week_conflict',
            'existing_plan' => [
                'id' => $existing->id,
                'schedule_scope' => 'daily',
                'period_start' => $date,
                'period_end' => $date,
                'date_label' => 'Kamis 23 Jul',
            ],
        ],
        ['type' => 'outlet', 'id' => $foreign->id, 'nama' => null, 'message' => 'Outlet tidak ditemukan'],
        ['type' => 'outlet', 'id' => $tooEarly->id, 'nama' => 'Outlet BLK-EARLY', 'message' => 'Plan visit harus dibuat minimal H+7 dari hari ini'],
        ['type' => 'register', 'id' => $approvedRegister->id, 'nama' => 'Register BLK-APPR', 'message' => 'Register sudah menjadi outlet, gunakan target outlet'],
        ['type' => 'register', 'id' => 99999999, 'nama' => null, 'message' => 'Register tidak ditemukan'],
    ]);

    expect(PlanVisit::query()->where('visitable_id', $tooEarly->id)->exists())->toBeFalse()
        ->and(PlanVisit::query()->where('visitable_id', $foreign->id)->exists())->toBeFalse()
        ->and(PlanVisit::query()->where('visitable_id', $alreadyPlanned->id)->count())->toBe(1);
});

test('bulk plan visit de-duplicates repeated targets in the request', function () {
    $hierarchy = bulkPlanHierarchy();
    $user = bulkPlanUser($hierarchy);
    $a = bulkPlanOutlet($hierarchy, 'BLK-DD-A');
    $b = bulkPlanOutlet($hierarchy, 'BLK-DD-B');

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => bulkPlanDate(),
        'targets' => [
            ['type' => 'outlet', 'id' => $a->id],
            ['type' => 'outlet', 'id' => $b->id],
            ['type' => 'outlet', 'id' => $a->id],
            ['type' => 'outlet', 'id' => (string) $b->id],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('meta.message', '2 dari 2 plan visit berhasil ditambahkan')
        ->assertJsonPath('data.requested', 2)
        ->assertJsonPath('data.created_count', 2)
        ->assertJsonPath('data.failed_count', 0);

    expect(PlanVisit::query()->where('user_id', $user->id)->count())->toBe(2);
});

test('bulk plan visit restores a soft-deleted plan for the same target and date', function () {
    $hierarchy = bulkPlanHierarchy();
    $user = bulkPlanUser($hierarchy);
    $outlet = bulkPlanOutlet($hierarchy, 'BLK-RESTORE');
    $date = bulkPlanDate();

    $old = PlanVisit::create(array_merge(
        PlanVisit::schedulePayload(Carbon::parse($date)->startOfDay(), 'daily'),
        [
            'user_id' => $user->id,
            'visitable_type' => Outlet::class,
            'visitable_id' => $outlet->id,
        ]
    ));
    $old->delete();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => $date,
        'targets' => [['type' => 'outlet', 'id' => $outlet->id]],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.created_count', 1)
        ->assertJsonPath('data.created.0.id', $old->id);

    expect(PlanVisit::withTrashed()->where('visitable_id', $outlet->id)->count())->toBe(1)
        ->and(PlanVisit::query()->whereKey($old->id)->exists())->toBeTrue();
});

test('bulk plan visit does not cap the number of targets', function () {
    $hierarchy = bulkPlanHierarchy();
    $user = bulkPlanUser($hierarchy);
    $outlets = collect(range(1, 31))->map(fn (int $i) => bulkPlanOutlet($hierarchy, sprintf('BLK-N%02d', $i)));

    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => bulkPlanDate(),
        'targets' => $outlets->map(fn (Outlet $outlet) => ['type' => 'outlet', 'id' => $outlet->id])->all(),
    ])->assertOk()
        ->assertJsonPath('data.requested', 31)
        ->assertJsonPath('data.created_count', 31)
        ->assertJsonPath('data.failed_count', 0);

    expect(PlanVisit::query()->where('user_id', $user->id)->count())->toBe(31);
});

test('bulk plan visit validates the payload shape', function (array $payload, string $errorKey) {
    $hierarchy = bulkPlanHierarchy();
    $user = bulkPlanUser($hierarchy);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/planvisit/bulk', $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors([$errorKey]);
})->with([
    'empty targets' => [['tanggal_visit' => '2026-07-23', 'targets' => []], 'targets'],
    'missing targets' => [['tanggal_visit' => '2026-07-23'], 'targets'],
    'missing date' => [['targets' => [['type' => 'outlet', 'id' => 1]]], 'tanggal_visit'],
    'bad date' => [['tanggal_visit' => '23-07-2026', 'targets' => [['type' => 'outlet', 'id' => 1]]], 'tanggal_visit'],
    'bad type' => [['tanggal_visit' => '2026-07-23', 'targets' => [['type' => 'visit', 'id' => 1]]], 'targets.0.type'],
    'non-int id' => [['tanggal_visit' => '2026-07-23', 'targets' => [['type' => 'outlet', 'id' => 'abc']]], 'targets.0.id'],
]);

test('bulk plan visit requires authentication', function () {
    $this->postJson('/api/planvisit/bulk', [
        'tanggal_visit' => bulkPlanDate(),
        'targets' => [['type' => 'outlet', 'id' => 1]],
    ])->assertStatus(401);
});

test('single plan visit endpoint keeps working alongside bulk', function () {
    $hierarchy = bulkPlanHierarchy();
    $user = bulkPlanUser($hierarchy);
    $outlet = bulkPlanOutlet($hierarchy, 'BLK-SINGLE');
    // Create before any authenticated request: OrganizationalObserver attaches
    // org records created during an authenticated session to that user.
    $foreign = bulkPlanOutlet(bulkPlanHierarchy('single-foreign'), 'BLK-SINGLE-F');
    $date = bulkPlanDate();

    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'outlet_id' => $outlet->id,
        'tanggal_visit' => $date,
    ])->assertOk()
        ->assertJsonPath('meta.code', 200)
        ->assertJsonPath('meta.message', 'berhasil');

    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'outlet_id' => $outlet->id,
        'tanggal_visit' => $date,
    ])->assertStatus(400)
        ->assertJsonPath('meta.message', PlanVisitRuleException::forExisting(PlanVisit::query()->where('visitable_id', $outlet->id)->firstOrFail())->getMessage())
        ->assertJsonPath('data.reason', 'plan_week_conflict');

    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'outlet_id' => $outlet->id,
        'tanggal_visit' => now()->addDay()->toDateString(),
    ])->assertStatus(400)
        ->assertJsonPath('meta.message', 'Plan visit harus dibuat minimal H+3 dari hari ini');

    $this->actingAs($user, 'sanctum')->postJson('/api/planvisit', [
        'outlet_id' => $foreign->id,
        'tanggal_visit' => $date,
    ])->assertStatus(404)
        ->assertJsonPath('meta.message', 'Outlet tidak ditemukan');
});
