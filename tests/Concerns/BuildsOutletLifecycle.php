<?php

namespace Tests\Concerns;

use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;

trait BuildsOutletLifecycle
{
    /** @return array{bu: BadanUsaha, div: Division, reg: Region, clus: Cluster} */
    protected function orgUnit(string $suffix, ?BadanUsaha $bu = null, ?Division $div = null): array
    {
        $bu ??= BadanUsaha::create(['code' => 'BU_'.$suffix, 'name' => 'BU '.$suffix]);
        $div ??= Division::create(['code' => 'DIV_'.$suffix, 'name' => 'DIV '.$suffix, 'badanusaha_id' => $bu->id]);
        $reg = Region::create(['code' => 'REG_'.$suffix, 'name' => 'REG '.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id]);
        $clus = Cluster::create(['code' => 'CLUS_'.$suffix, 'name' => 'CLUS '.$suffix, 'badanusaha_id' => $bu->id, 'divisi_id' => $div->id, 'region_id' => $reg->id]);

        return ['bu' => $bu, 'div' => $div, 'reg' => $reg, 'clus' => $clus];
    }

    /**
     * @param  list<array{bu: BadanUsaha, div: Division, reg: Region, clus: Cluster}>  $units
     * @param  list<string>  $permissions
     */
    protected function scopedUser(array $units, array $permissions, ?Role $role = null, string $level = 'cluster'): User
    {
        $role ??= Role::create([
            'name' => 'ROLE_'.uniqid(),
            'guard_name' => 'web',
            'can_access_web' => true,
            'organizational_scope_level' => $level,
        ]);

        foreach ($permissions as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $user = User::factory()->create(['role_id' => $role->id]);
        $user->assignRole($role);

        foreach ($units as $unit) {
            $user->badanUsahas()->syncWithoutDetaching([$unit['bu']->id]);
            $user->divisis()->syncWithoutDetaching([$unit['div']->id]);
            $user->regions()->syncWithoutDetaching([$unit['reg']->id]);
            $user->clusters()->syncWithoutDetaching([$unit['clus']->id]);
        }

        return $user->fresh();
    }

    protected function requester(array $units): User
    {
        return $this->scopedUser($units, ['ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest']);
    }

    protected function approver(array $units, ?Role $role = null): User
    {
        return $this->scopedUser($units, ['ViewAny:Outlet', 'View:Outlet', 'Approve:OutletRequest', 'ViewAny:OutletRequest'], $role);
    }

    protected function customer(array $unit, array $attributes = []): Outlet
    {
        return Outlet::factory()->create([
            'badanusaha_id' => $unit['bu']->id,
            'divisi_id' => $unit['div']->id,
            'region_id' => $unit['reg']->id,
            'cluster_id' => $unit['clus']->id,
            'latlong' => '-6.200000,106.800000',
            'radius' => 100,
            ...$attributes,
        ])->load('details');
    }

    protected function point(Outlet $outlet, array $unit, array $attributes = []): OutletDetail
    {
        return OutletDetail::query()->create([
            'outlet_id' => $outlet->id,
            'name' => 'Titik '.uniqid(),
            'badanusaha_id' => $outlet->badanusaha_id,
            'divisi_id' => $outlet->divisi_id,
            'region_id' => $unit['reg']->id,
            'cluster_id' => $unit['clus']->id,
            'distric' => 'D02',
            'alamat_outlet' => 'Jl. Titik',
            'latlong' => '-6.300000,106.900000',
            'radius' => 100,
            ...$attributes,
        ]);
    }

    /** @return array<string, UploadedFile> the photos and video a new point is submitted with */
    public function pointMedia(): array
    {
        return collect(['poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan'])
            ->mapWithKeys(fn (string $field): array => [$field => UploadedFile::fake()->image($field.'.jpg')])
            ->put('video', UploadedFile::fake()->create('video.mp4', 100, 'video/mp4'))
            ->all();
    }

    protected function primaryPoint(Outlet $outlet): OutletDetail
    {
        return OutletDetail::query()->where('outlet_id', $outlet->id)->orderBy('id')->firstOrFail();
    }

    protected function pendingNoo(array $unit, User $sales, array $attributes = []): Register
    {
        return Register::create([
            'nama_outlet' => 'Toko '.uniqid(),
            'alamat_outlet' => 'Jl. Baru 1',
            'nama_pemilik_outlet' => 'Pak Budi',
            'nomer_tlp_outlet' => '0812',
            'ktp_outlet' => '3201',
            'distric' => 'D01',
            'latlong' => '-6.200000,106.800000',
            'oppo' => 0, 'vivo' => 0, 'samsung' => 0, 'xiaomi' => 0, 'realme' => 0, 'fl' => 0,
            'poto_shop_sign' => 'register/sign.jpg',
            'poto_depan' => 'register/front.jpg',
            'poto_kiri' => 'register/left.jpg',
            'poto_kanan' => 'register/right.jpg',
            'poto_ktp' => 'register/ktp.jpg',
            'video' => 'register/video.mp4',
            'created_by_id' => $sales->id,
            'tm_id' => $sales->id,
            'type' => 'NOO',
            'status' => 'PENDING',
            'badanusaha_id' => $unit['bu']->id,
            'divisi_id' => $unit['div']->id,
            'region_id' => $unit['reg']->id,
            'cluster_id' => $unit['clus']->id,
            ...$attributes,
        ]);
    }
}
