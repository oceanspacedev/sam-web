<?php

use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $role = Role::factory()->create(['organizational_scope_level' => 'all', 'can_access_web' => true]);
    $role->syncPermissions([Permission::firstOrCreate(['name' => 'ViewAny:Visit', 'guard_name' => 'web'])]);

    $this->actor = User::factory()->create(['role_id' => $role->id]);
    $this->actor->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($this->actor, 'sanctum');
});

afterEach(function (): void {
    Model::preventLazyLoading(false);
});

function seedVisitTargets(object $test, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        $bu = BadanUsaha::factory()->create();
        $div = Division::factory()->create(['badanusaha_id' => $bu->id]);
        $reg = Region::factory()->create(['badanusaha_id' => $bu->id, 'divisi_id' => $div->id]);
        $clus = Cluster::factory()->create(['badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id]);
        $org = ['badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id, 'cluster_id' => $clus->id];

        $register = Register::factory()->create([
            ...$org,
            'status' => 'APPROVED',
            'created_by_id' => User::factory()->create(['nama_lengkap' => "Pembuat {$i}"])->id,
            'confirmed_by_id' => User::factory()->create()->id,
            'approved_by_id' => User::factory()->create()->id,
        ]);
        $outlet = Outlet::factory()->create([...$org, 'register_id' => $register->id]);

        foreach ([[Register::class, $register->id], [Outlet::class, $outlet->id]] as [$type, $id]) {
            Visit::factory()->create(['user_id' => $test->actor->id, 'visitable_type' => $type, 'visitable_id' => $id, 'check_out_time' => now()]);
        }
    }
}

/**
 * Queries of a repeated request, so one-off cache warm-ups (permissions,
 * system settings, flushed when hierarchy data changes) are not counted.
 */
function visitApiQueryCount(object $test, string $url): int
{
    $test->getJson($url, ['X-App-Version' => '99.0.0'])->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $test->getJson($url, ['X-App-Version' => '99.0.0'])->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('loads the full visit list and monitor with a fixed number of queries', function (string $url): void {
    seedVisitTargets($this, 2);
    $few = visitApiQueryCount($this, $url);

    seedVisitTargets($this, 8);
    $many = visitApiQueryCount($this, $url);

    expect($many)->toBe($few);
})->with([
    'visit list' => '/api/visit?compact=0',
    'visit monitor' => '/api/visit/monitor?compact=0',
]);

it('renders register targets of the full visit endpoints without lazy loading', function (string $url): void {
    seedVisitTargets($this, 2);
    Model::preventLazyLoading();

    $this->getJson($url, ['X-App-Version' => '99.0.0'])
        ->assertOk()
        ->assertSee('Pembuat 0');
})->with([
    'visit list' => '/api/visit?compact=0',
    'visit monitor' => '/api/visit/monitor?compact=0',
]);

it('renders a register visit detail without lazy loading', function (): void {
    seedVisitTargets($this, 1);
    $visit = Visit::query()->where('visitable_type', Register::class)->firstOrFail();
    Model::preventLazyLoading();

    $this->getJson("/api/visit/{$visit->id}", ['X-App-Version' => '99.0.0'])
        ->assertOk()
        ->assertSee('Pembuat 0');
});
