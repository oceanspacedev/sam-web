<?php

use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Region;
use App\Models\Role;
use App\Services\OrganizationalCacheService;
use Illuminate\Support\Facades\Cache;

test('cached organizational options retain their models after serialization', function (): void {
    config(['cache.stores.serialized' => ['driver' => 'array', 'serialize' => true]]);
    Cache::setDefaultDriver('serialized');

    $company = BadanUsaha::factory()->create();
    $division = Division::factory()->create(['badanusaha_id' => $company->id]);
    $region = Region::factory()->create(['badanusaha_id' => $company->id, 'divisi_id' => $division->id]);
    $cluster = Cluster::factory()->create([
        'badanusaha_id' => $company->id,
        'divisi_id' => $division->id,
        'region_id' => $region->id,
    ]);
    $role = Role::factory()->create();
    $cache = app(OrganizationalCacheService::class);

    $cache->getAllBadanUsaha();
    $cache->getDivisionsByBadanUsaha($company->id);
    $cache->getRegionsByDivision($division->id);
    $cache->getClustersByRegion($region->id);
    $cache->getAllRoles();

    $this->expectsDatabaseQueryCount(0);

    expect($cache->getAllBadanUsaha()->find($company->id)->is($company))->toBeTrue()
        ->and($cache->getDivisionsByBadanUsaha($company->id)->find($division->id)->is($division))->toBeTrue()
        ->and($cache->getRegionsByDivision($division->id)->find($region->id)->is($region))->toBeTrue()
        ->and($cache->getClustersByRegion($region->id)->find($cluster->id)->is($cluster))->toBeTrue()
        ->and($cache->getAllRoles()->find($role->id)->is($role))->toBeTrue();
});
