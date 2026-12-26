<?php

use App\Enums\OperationalStatus;
use App\Http\Middleware\RateLimitUploads;
use App\Http\Resources\Outlet\OutletResource;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\PlanVisit;
use App\Models\Visit;
use App\Services\FileUploadService;
use App\Support\FilamentMorphVisitableSearch;
use App\Support\VisitTargetSelectOptions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);

    $this->jakarta = $this->orgUnit('JKT');
    $this->bandung = $this->orgUnit('BDG', $this->jakarta['bu'], $this->jakarta['div']);
    $this->outlet = $this->customer($this->jakarta, ['kode_outlet' => 'SJ001', 'nama_outlet' => 'Toko Sejahtera']);
    $this->primary = $this->primaryPoint($this->outlet);
    $this->branch = $this->point($this->outlet, $this->bandung, ['name' => 'Sejahtera Bandung', 'latlong' => '-6.900000,107.600000', 'radius' => 50]);
    $this->sales = $this->scopedUser([$this->jakarta, $this->bandung], ['ViewAny:Outlet', 'View:Outlet', 'Create:Visit']);
});

function checkIn($test, $user, array $body)
{
    return $test->actingAs($user, 'sanctum')->post('/api/visit/checkin', [
        'tipe_visit' => 'EXTRACALL',
        'picture_visit' => UploadedFile::fake()->image('in.jpg'),
        ...$body,
    ], ['Accept' => 'application/json']);
}

test('check-in binds the chosen point inside its radius and keeps a snapshot of it', function () {
    checkIn($this, $this->sales, [
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $this->branch->id,
        'latlong_in' => '-6.90020,107.60010',
    ])->assertOk()
        ->assertJsonPath('data.outlet_detail_id', $this->branch->id)
        ->assertJsonPath('data.outlet_detail_snapshot.name', 'Sejahtera Bandung')
        ->assertJsonPath('data.outlet_detail_snapshot.latlong', '-6.900000,107.600000');

    $this->branch->update(['alamat_outlet' => 'Alamat baru', 'latlong' => '-6.95,107.65']);
    $visit = Visit::query()->sole();

    expect($visit->visitable_id)->toBe($this->outlet->id)
        ->and($visit->outlet_detail_snapshot['alamat_outlet'])->toBe('Jl. Titik')
        ->and($visit->outlet_detail_snapshot['region']['name'])->toBe('REG BDG');
});

test('a customer is visited once a day, its main store and branches together', function () {
    $checkInAt = fn (OutletDetail $point) => checkIn($this, $this->sales, [
        'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $point->id, 'latlong_in' => $point->latlong,
    ]);

    $checkInAt($this->primary)->assertOk();
    $visit = Visit::query()->sole();
    $visit->update(['check_out_time' => now()]);

    foreach ([$this->branch, $this->primary] as $point) {
        $checkInAt($point)->assertStatus(400)
            ->assertJsonPath('meta.message', "Anda sudah pernah visit ke {$this->outlet->nama_outlet} hari ini")
            ->assertJsonPath('data.existing_visit_id', $visit->id);
    }

    $this->travel(1)->days();
    $checkInAt($this->branch)->assertOk()->assertJsonPath('data.outlet_detail_id', $this->branch->id);
});

test('a plan of an outlet is realized by a visit to any of its stores, once', function (string $scope) {
    $this->travelTo('2026-12-21 10:00:00');
    $plan = PlanVisit::query()->create([
        'user_id' => $this->sales->id, 'visitable_type' => Outlet::class, 'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-12-21', ...PlanVisit::schedulePayload('2026-12-21', $scope),
    ]);
    $checkInAt = fn (OutletDetail $point) => checkIn($this, $this->sales, [
        'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $point->id, 'latlong_in' => $point->latlong,
    ]);

    $checkInAt($this->branch)->assertOk();
    $visit = Visit::query()->sole();
    $visit->update(['check_out_time' => now()]);

    expect($visit->fresh()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe($visit->id);

    $this->travel(1)->days();
    $checkInAt($this->primary)->assertOk();

    expect(Visit::query()->latest('id')->first()->tipe_visit)->toBe('EXTRACALL')
        ->and($plan->fresh()->realized_visit_id)->toBe($visit->id);
})->with(['daily', 'weekly']);

test('a store closed during the photo upload no longer accepts a check-in', function () {
    $uploads = app(FileUploadService::class);
    $this->mock(FileUploadService::class, function ($mock) use ($uploads) {
        $mock->shouldReceive('temporaryDisk')->andReturn($uploads->temporaryDisk());
        $mock->shouldReceive('storeTemporary')->once()->andReturnUsing(function ($file, $folder) use ($uploads) {
            $this->branch->update(['operational_status' => OperationalStatus::Closed]);

            return $uploads->storeTemporary($file, $folder);
        });
    });

    checkIn($this, $this->sales, [
        'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->branch->id, 'latlong_in' => '-6.9,107.6',
    ])->assertStatus(400)->assertJsonPath('data.reason', 'detail_inactive');

    expect(Visit::count())->toBe(0);
});

test('a nearby search limits the number of masters, even if the first has ten closer points', function () {
    for ($i = 0; $i < 9; $i++) {
        $this->point($this->outlet, $this->bandung, ['latlong' => '-6.9001,107.6001']);
    }
    $other = $this->customer($this->bandung, [
        'kode_outlet' => 'SJ002', 'nama_outlet' => 'Toko Sejahtera Dua', 'latlong' => '-6.91,107.61',
    ]);

    $this->actingAs($this->sales, 'sanctum');
    foreach (['&search=Sejahtera', ''] as $search) {
        $rows = $this->getJson('/api/visit/targets?lat=-6.9&lng=107.6&limit=2'.$search)
            ->assertOk()->json('data');
        expect(array_column($rows, 'id'))->toBe([$this->outlet->id, $other->id]);
    }
});

test('check-in refuses a point outside the radius, closed, of another outlet, or out of scope', function () {
    checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->branch->id, 'latlong_in' => '-6.2,106.8'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'out_of_radius')
        ->assertJsonPath('meta.message', fn (string $message): bool => str_contains($message, 'Mendekatlah') && ! str_contains($message, 'radius'));

    $other = $this->customer($this->jakarta, ['kode_outlet' => 'SJ002']);
    checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->primaryPoint($other)->id, 'latlong_in' => '-6.2,106.8'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'detail_not_member');

    $jakartaOnly = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet']);
    checkIn($this, $jakartaOnly, ['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->branch->id, 'latlong_in' => '-6.9,107.6'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'detail_out_of_scope');

    $this->branch->update(['operational_status' => OperationalStatus::TemporarilyClosed]);
    checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->branch->id, 'latlong_in' => '-6.9,107.6'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'detail_inactive');

    expect(Visit::query()->count())->toBe(0);
});

test('a point without a radius takes check-ins within 100 meters', function () {
    DB::table('outlet_details')->where('id', $this->branch->id)->update(['radius' => null]);
    $from = fn (string $latlong) => checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->branch->id, 'latlong_in' => $latlong]);

    $from('-6.901000,107.600000')->assertStatus(400)->assertJsonPath('data.reason', 'out_of_radius');
    $from('-6.900800,107.600000')->assertOk()->assertJsonPath('data.outlet_detail_snapshot.radius', 100);
});

test('a point with radius 0 takes check-ins from anywhere, whichever app asks', function (int $stored, ?string $gps, bool $namesPoint) {
    DB::table('outlet_details')->where('id', $this->branch->id)->update(['radius' => $stored, 'latlong' => $gps]);

    checkIn($this, $this->sales, array_filter([
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $namesPoint ? $this->branch->id : null,
        'latlong_in' => '37.334900,-122.009000',
    ]))
        ->assertOk()
        ->assertJsonPath('data.outlet_detail_id', $this->branch->id)
        ->assertJsonPath('data.outlet_detail_snapshot.radius', 0);
})->with([
    'zero' => [0, '-6.900000,107.600000'],
    'negative in an old row' => [-2, '-6.900000,107.600000'],
    'zero without GPS' => [0, null],
])->with(['SAM App 2.9.0' => true, 'SAM App up to 2.8.2' => false]);

test('SAM App is told that a point has no limit, on the outlet and on a plan', function () {
    $this->branch->update(['radius' => 0]);
    $this->primary->update(['operational_status' => OperationalStatus::Closed]);
    PlanVisit::query()->create([
        'user_id' => $this->sales->id, 'visitable_type' => Outlet::class, 'visitable_id' => $this->outlet->id,
        'tanggal_visit' => today()->toDateString(), ...PlanVisit::schedulePayload(today()->toDateString(), 'daily'),
    ]);

    $details = $this->actingAs($this->sales, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}", ['X-App-Version' => '2.9.0'])
        ->assertOk()->json('data.details');

    expect(collect($details)->firstWhere('id', $this->branch->id)['radius'])->toBe(0);
    $this->getJson('/api/planvisit')->assertOk()
        ->assertJsonPath('data.0.visitable.radius', 0)
        ->assertJsonPath('data.0.outlet.radius', 0);
});

test('an older app without a point checks in at the nearest visitable point whose radius holds it', function () {
    checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'latlong_in' => '-7.5,110.0'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'out_of_radius');

    $this->point($this->outlet, $this->bandung, ['latlong' => '-6.900000,107.600000', 'operational_status' => OperationalStatus::Closed]);
    $first = $this->point($this->outlet, $this->bandung, ['latlong' => '-6.900100,107.600100']);
    $this->point($this->outlet, $this->bandung, ['latlong' => '-6.900100,107.600100']);

    checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'latlong_in' => '-6.9,107.6'])
        ->assertOk()
        ->assertJsonPath('data.outlet_detail_id', $this->branch->id);

    $other = $this->scopedUser([$this->jakarta, $this->bandung], ['ViewAny:Outlet', 'View:Outlet']);
    checkIn($this, $other, ['outlet_id' => $this->outlet->id, 'latlong_in' => '-6.9001,107.6001'])
        ->assertOk()
        ->assertJsonPath('data.outlet_detail_id', $first->id);
});

test('an app that knows one location leaves the distance to the server when the outlet has other places to visit', function () {
    $radius = fn (?string $version, $user = null) => $this->actingAs($user ?? $this->sales, 'sanctum')
        ->getJson("/api/outlet/{$this->outlet->id}", array_filter(['X-App-Version' => $version]))
        ->assertOk()->json('data.radius');

    expect($radius('2.8.2'))->toBe(0)
        ->and($radius(null))->toBe(0)
        ->and($radius('2.9.0'))->toBe($this->primary->radius)
        ->and($radius('2.8.2', $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet'])))->toBe($this->primary->radius);

    $this->primary->update(['operational_status' => OperationalStatus::Closed]);
    expect($radius('2.8.2'))->toBe(0);

    $this->primary->update(['operational_status' => OperationalStatus::Active]);
    $this->branch->update(['operational_status' => OperationalStatus::Closed]);
    expect($radius('2.8.2'))->toBe($this->primary->radius);
});

test('a closed outlet takes no check-in, and a visit started before a closure can still check out', function () {
    $visitId = checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'latlong_in' => '-6.2,106.8'])
        ->assertOk()
        ->assertJsonPath('data.outlet_detail_id', $this->primary->id)
        ->json('data.id');

    $this->outlet->update(['operational_status' => OperationalStatus::TemporarilyClosed]);

    $this->actingAs($this->sales, 'sanctum')->post("/api/visit/{$visitId}/checkout", [
        'latlong_out' => '-6.2,106.8',
        'picture_visit' => UploadedFile::fake()->image('out.jpg'),
        'laporan_visit' => 'Toko tutup setelah kunjungan',
        'transaksi' => 'NO',
    ], ['Accept' => 'application/json'])->assertOk();

    $other = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet']);
    checkIn($this, $other, ['outlet_id' => $this->outlet->id, 'latlong_in' => '-6.2,106.8'])
        ->assertStatus(400)
        ->assertJsonPath('data.reason', 'no_active_detail');
});

test('visit targets list a master once, with its active accessible points and the nearest one first', function () {
    $closed = $this->point($this->outlet, $this->bandung, ['latlong' => '-6.910000,107.610000', 'operational_status' => OperationalStatus::Closed]);

    $target = collect($this->actingAs($this->sales, 'sanctum')
        ->getJson('/api/visit/targets?lat=-6.9&lng=107.6')
        ->assertOk()
        ->json('data'))->where('type', 'outlet')->sole();

    expect($target['id'])->toBe($this->outlet->id)
        ->and($target['outlet_detail_id'])->toBe($this->branch->id)
        ->and($target['latlong'])->toBe('-6.900000,107.600000')
        ->and($target['region'])->toBe('REG BDG')
        ->and($target['radius'])->toBe(50)
        ->and(collect($target['details'])->pluck('id')->all())->toBe([$this->primary->id, $this->branch->id])
        ->and(collect($target['details'])->pluck('id'))->not->toContain($closed->id);

    $jakartaOnly = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet']);
    $this->primary->update(['operational_status' => OperationalStatus::TemporarilyClosed]);

    $this->actingAs($jakartaOnly, 'sanctum')
        ->getJson('/api/visit/targets?search=Sejahtera')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('an outlet is found by the name of its branch in SAM App, plan targets and SAM Web visit search', function () {
    $this->branch->update(['name' => 'Megalab Cellular']);
    $this->customer($this->jakarta, ['kode_outlet' => 'SJ002', 'nama_outlet' => 'Toko Lain']);
    $visitId = checkIn($this, $this->sales, ['outlet_id' => $this->outlet->id, 'latlong_in' => '-6.9,107.6'])->assertOk()->json('data.id');

    foreach (['/api/visit/targets?search=megalab', '/api/outlet?search=megalab'] as $url) {
        expect(collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->all())->toBe([$this->outlet->id]);
    }

    $visits = Visit::query();
    FilamentMorphVisitableSearch::apply($visits, 'megalab');

    expect(array_keys(VisitTargetSelectOptions::searchOutlets('megalab', $this->sales)))->toBe([$this->outlet->id])
        ->and($visits->pluck('id')->all())->toBe([$visitId]);
});

test('a sales who covers only the branch never sees the primary point in visit detail, lists or plans', function () {
    $branchOnly = $this->scopedUser([$this->bandung], ['ViewAny:Outlet', 'View:Outlet', 'Create:Visit']);
    $visitId = checkIn($this, $branchOnly, [
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $this->branch->id,
        'latlong_in' => '-6.90010,107.60010',
    ])->assertOk()->json('data.id');

    $this->post("/api/visit/{$visitId}/checkout", [
        'latlong_out' => '-6.90010,107.60010',
        'laporan_visit' => 'ok',
        'transaksi' => 'NO',
        'picture_visit' => UploadedFile::fake()->image('out.jpg'),
    ], ['Accept' => 'application/json'])->assertOk();

    $detail = $this->getJson("/api/visit/{$visitId}")->assertOk();

    foreach (['data.visitable', 'data.outlet'] as $path) {
        $detail->assertJsonPath("{$path}.latlong", '-6.900000,107.600000')
            ->assertJsonPath("{$path}.region.name", 'REG BDG');
        expect(collect($detail->json("{$path}.details"))->pluck('id')->all())->toBe([$this->branch->id]);
    }

    $list = $this->getJson('/api/visit?compact=0&period=today')->assertOk();
    expect($list->json('data.0.outlet.latlong'))->toBe('-6.900000,107.600000');

    $resource = (new OutletResource(Outlet::query()->find($this->outlet->id)))
        ->toArray(request()->setUserResolver(fn () => $branchOnly));
    expect($resource['latlong'])->toBe('-6.900000,107.600000')
        ->and($resource['alamat_outlet'])->toBe('Jl. Titik');
});

test('a monitor sees visits of sales in scope, and the visited point only where they cover it', function () {
    $visitId = checkIn($this, $this->sales, [
        'outlet_id' => $this->outlet->id,
        'outlet_detail_id' => $this->branch->id,
        'latlong_in' => '-6.90010,107.60010',
    ])->assertOk()->json('data.id');

    $jakartaMonitor = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'ViewAny:Visit'], level: 'region');
    $shown = $this->actingAs($jakartaMonitor, 'sanctum')->getJson("/api/visit/{$visitId}")->assertOk();

    expect($shown->json('data.outlet_detail_snapshot'))->toBe(['id' => $this->branch->id, 'name' => 'Sejahtera Bandung'])
        ->and($shown->json('data.visitable.latlong'))->toBe('-6.200000,106.800000');

    $elsewhere = $this->scopedUser([$this->orgUnit('SBY')], ['ViewAny:Outlet', 'View:Outlet', 'ViewAny:Visit'], level: 'region');
    $this->actingAs($elsewhere, 'sanctum')->getJson("/api/visit/{$visitId}")->assertNotFound();

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/visit/{$visitId}")
        ->assertJsonPath('data.outlet_detail_snapshot.latlong', '-6.900000,107.600000');
});
