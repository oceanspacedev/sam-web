<?php

use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Outlet;
use App\Models\Region;
use App\Models\Register;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('s3');
    config()->set('filesystems.default', 's3');

    $this->from = BadanUsaha::factory()->create(['code' => 'CV.TOP', 'name' => 'CV.TOP']);
    $this->to = BadanUsaha::factory()->create(['code' => 'PT.SMI', 'name' => 'PT.SMI']);
    $this->other = BadanUsaha::factory()->create(['code' => 'PT.MSI', 'name' => 'PT.MSI']);

    $this->oraimo = Division::factory()->create(['code' => 'ORAIMO', 'name' => 'ORAIMO', 'badanusaha_id' => $this->from->id]);
    $this->realme = Division::factory()->create(['code' => 'REALME', 'name' => 'REALME', 'badanusaha_id' => $this->from->id]);
    $this->msis = Division::factory()->create(['code' => 'MSIS', 'name' => 'MSIS', 'badanusaha_id' => $this->other->id]);

    $this->oraimoRegion = Region::factory()->create(['badanusaha_id' => $this->from->id, 'divisi_id' => $this->oraimo->id]);
    $this->trashedRegion = Region::factory()->create(['badanusaha_id' => $this->from->id, 'divisi_id' => $this->oraimo->id]);
    $this->trashedRegion->delete();
    $this->oraimoCluster = Cluster::factory()->create([
        'badanusaha_id' => $this->from->id, 'divisi_id' => $this->oraimo->id, 'region_id' => $this->oraimoRegion->id,
    ]);

    $this->realmeRegion = Region::factory()->create(['badanusaha_id' => $this->from->id, 'divisi_id' => $this->realme->id]);
    $this->realmeCluster = Cluster::factory()->create([
        'badanusaha_id' => $this->from->id, 'divisi_id' => $this->realme->id, 'region_id' => $this->realmeRegion->id,
    ]);

    $hierarchy = fn (Division $d, Region $r, Cluster $c) => [
        'badanusaha_id' => $d->badanusaha_id, 'divisi_id' => $d->id, 'region_id' => $r->id, 'cluster_id' => $c->id,
    ];

    $this->oraimoOutlet = Outlet::factory()->create($hierarchy($this->oraimo, $this->oraimoRegion, $this->oraimoCluster));
    $this->trashedOutlet = Outlet::factory()->create($hierarchy($this->oraimo, $this->oraimoRegion, $this->oraimoCluster));
    $this->trashedOutlet->delete();
    $this->realmeOutlet = Outlet::factory()->create($hierarchy($this->realme, $this->realmeRegion, $this->realmeCluster));
    $this->oraimoRegister = Register::factory()->create($hierarchy($this->oraimo, $this->oraimoRegion, $this->oraimoCluster));
    $this->realmeRegister = Register::factory()->create($hierarchy($this->realme, $this->realmeRegion, $this->realmeCluster));

    $this->oraimoSetting = SystemSetting::factory()->create([
        'scope_level' => 'division', 'badanusaha_id' => $this->from->id, 'division_id' => $this->oraimo->id,
    ]);

    $role = Role::factory()->create();
    $make = fn () => User::factory()->create(['role_id' => $role->id]);

    // ORAIMO-only cluster user: CV.TOP must be replaced by PT.SMI.
    $this->oraimoOnly = $make();
    $this->oraimoOnly->badanUsahas()->sync([$this->from->id]);
    $this->oraimoOnly->divisis()->sync([$this->oraimo->id]);
    $this->oraimoOnly->clusters()->sync([$this->oraimoCluster->id]);

    // ORAIMO + REALME: keeps CV.TOP, gains PT.SMI.
    $this->both = $make();
    $this->both->badanUsahas()->sync([$this->from->id]);
    $this->both->divisis()->sync([$this->oraimo->id, $this->realme->id]);

    // ORAIMO + MSIS: keeps PT.MSI, loses CV.TOP, gains PT.SMI.
    $this->withMsi = $make();
    $this->withMsi->badanUsahas()->sync([$this->from->id, $this->other->id]);
    $this->withMsi->divisis()->sync([$this->oraimo->id, $this->msis->id]);

    // REALME ASM with an ORAIMO region pivot only.
    $this->realmeAsm = $make();
    $this->realmeAsm->badanUsahas()->sync([$this->from->id]);
    $this->realmeAsm->divisis()->sync([$this->realme->id]);
    $this->realmeAsm->regions()->sync([$this->oraimoRegion->id]);

    // BU-level user with no finer assignment: untouched unless granted.
    $this->buLevel = $make();
    $this->buLevel->badanUsahas()->sync([$this->from->id, $this->other->id]);

    // REALME-only user: untouched.
    $this->realmeOnly = $make();
    $this->realmeOnly->badanUsahas()->sync([$this->from->id]);
    $this->realmeOnly->divisis()->sync([$this->realme->id]);
});

function buIds(User $user): array
{
    return DB::table('user_badan_usaha')->where('user_id', $user->id)->orderBy('badanusaha_id')->pluck('badanusaha_id')->map(fn ($id) => (int) $id)->all();
}

function sortedIds(int ...$ids): array
{
    sort($ids);

    return $ids;
}

it('changes nothing on dry run', function (): void {
    $this->artisan('org:move-division', ['division' => 'ORAIMO', 'badanusaha' => 'PT.SMI', '--dry-run' => true])
        ->assertSuccessful();

    expect($this->oraimo->fresh()->badanusaha_id)->toBe($this->from->id)
        ->and(DB::table('user_badan_usaha')->where('badanusaha_id', $this->to->id)->count())->toBe(0)
        ->and(Storage::disk('s3')->allFiles('org-moves'))->toBe([]);
});

it('moves the division, its data and its users to the target badan usaha', function (): void {
    $this->artisan('org:move-division', [
        'division' => 'ORAIMO', 'badanusaha' => 'PT.SMI', '--grant-users' => [(string) $this->buLevel->id], '--force' => true,
    ])->assertSuccessful();

    $to = $this->to->id;
    $from = $this->from->id;

    expect($this->oraimo->fresh()->badanusaha_id)->toBe($to)
        ->and($this->oraimoRegion->fresh()->badanusaha_id)->toBe($to)
        ->and(Region::withTrashed()->find($this->trashedRegion->id)->badanusaha_id)->toBe($to)
        ->and($this->oraimoCluster->fresh()->badanusaha_id)->toBe($to)
        ->and($this->oraimoOutlet->fresh()->badanusaha_id)->toBe($to)
        ->and(Outlet::withTrashed()->find($this->trashedOutlet->id)->badanusaha_id)->toBe($to)
        ->and($this->oraimoRegister->fresh()->badanusaha_id)->toBe($to)
        ->and($this->oraimoSetting->fresh()->badanusaha_id)->toBe($to);

    // REALME stays on CV.TOP.
    expect($this->realme->fresh()->badanusaha_id)->toBe($from)
        ->and($this->realmeRegion->fresh()->badanusaha_id)->toBe($from)
        ->and($this->realmeCluster->fresh()->badanusaha_id)->toBe($from)
        ->and($this->realmeOutlet->fresh()->badanusaha_id)->toBe($from)
        ->and($this->realmeRegister->fresh()->badanusaha_id)->toBe($from);

    expect(buIds($this->oraimoOnly))->toBe([$to])
        ->and(buIds($this->both))->toBe(sortedIds($from, $to))
        ->and(buIds($this->withMsi))->toBe(sortedIds($this->other->id, $to))
        ->and(buIds($this->realmeAsm))->toBe(sortedIds($from, $to))
        ->and(buIds($this->buLevel))->toBe(sortedIds($from, $this->other->id, $to))
        ->and(buIds($this->realmeOnly))->toBe([$from]);
});

it('does not leave moved users with a full grant on the old badan usaha', function (): void {
    $this->artisan('org:move-division', ['division' => 'ORAIMO', 'badanusaha' => 'PT.SMI', '--force' => true])
        ->assertSuccessful();

    foreach ([$this->oraimoOnly, $this->withMsi, $this->both, $this->realmeAsm] as $user) {
        $user = User::find($user->id);
        $user->forgetOrganizationalIdsCache();

        expect($user->getEffectiveOrganizationalGrants()['badanusaha'])->not->toContain($this->from->id);
    }
});

it('rolls back using the manifest', function (): void {
    $before = DB::table('user_badan_usaha')->orderBy('user_id')->orderBy('badanusaha_id')->get(['user_id', 'badanusaha_id'])->map(fn ($r) => (array) $r)->all();

    $this->artisan('org:move-division', ['division' => 'ORAIMO', 'badanusaha' => 'PT.SMI', '--force' => true])
        ->assertSuccessful();

    $manifest = Storage::disk('s3')->allFiles('org-moves')[0];

    $this->artisan('org:move-division', ['--rollback' => $manifest, '--force' => true])->assertSuccessful();

    $after = DB::table('user_badan_usaha')->orderBy('user_id')->orderBy('badanusaha_id')->get(['user_id', 'badanusaha_id'])->map(fn ($r) => (array) $r)->all();

    expect($after)->toBe($before)
        ->and($this->oraimo->fresh()->badanusaha_id)->toBe($this->from->id)
        ->and(Outlet::withTrashed()->find($this->trashedOutlet->id)->badanusaha_id)->toBe($this->from->id)
        ->and($this->oraimoRegister->fresh()->badanusaha_id)->toBe($this->from->id)
        ->and($this->oraimoSetting->fresh()->badanusaha_id)->toBe($this->from->id);
});

it('rollback also returns rows and users created after the move', function (): void {
    $this->artisan('org:move-division', ['division' => 'ORAIMO', 'badanusaha' => 'PT.SMI', '--force' => true])
        ->assertSuccessful();

    $lateRegister = Register::factory()->create([
        'badanusaha_id' => $this->to->id, 'divisi_id' => $this->oraimo->id,
        'region_id' => $this->oraimoRegion->id, 'cluster_id' => $this->oraimoCluster->id,
    ]);
    $lateUser = User::factory()->create(['role_id' => Role::factory()->create()->id]);
    $lateUser->badanUsahas()->sync([$this->to->id]);
    $lateUser->clusters()->sync([$this->oraimoCluster->id]);

    $manifest = Storage::disk('s3')->allFiles('org-moves')[0];
    $this->artisan('org:move-division', ['--rollback' => $manifest, '--force' => true])->assertSuccessful();

    expect($lateRegister->fresh()->badanusaha_id)->toBe($this->from->id)
        ->and(buIds($lateUser))->toBe([$this->from->id]);
});

it('refuses rollback when the division is no longer on the target badan usaha', function (): void {
    $this->artisan('org:move-division', ['division' => 'ORAIMO', 'badanusaha' => 'PT.SMI', '--force' => true])
        ->assertSuccessful();
    $manifest = Storage::disk('s3')->allFiles('org-moves')[0];

    DB::table('divisions')->where('id', $this->oraimo->id)->update(['badanusaha_id' => $this->other->id]);

    $this->artisan('org:move-division', ['--rollback' => $manifest, '--force' => true])->assertFailed();
});

it('refuses when the target has a soft-deleted division with the same code', function (): void {
    $dup = Division::factory()->create(['code' => 'ORAIMO', 'name' => 'ORAIMO OLD', 'badanusaha_id' => $this->to->id]);
    $dup->delete();

    $this->artisan('org:move-division', ['division' => $this->oraimo->id, 'badanusaha' => 'PT.SMI', '--force' => true])
        ->assertFailed();

    expect(Storage::disk('s3')->allFiles('org-moves'))->toBe([]);
});

it('refuses when the target already has an active division with the same code', function (): void {
    Division::factory()->create(['code' => 'ORAIMO', 'name' => 'ORAIMO', 'badanusaha_id' => $this->to->id]);

    $this->artisan('org:move-division', ['division' => $this->oraimo->id, 'badanusaha' => 'PT.SMI', '--force' => true])
        ->assertFailed();

    expect($this->oraimo->fresh()->badanusaha_id)->toBe($this->from->id);
});

it('derives badanusaha from the division when restoring an outlet archive', function (): void {
    DB::table('divisions')->where('id', $this->oraimo->id)->update(['badanusaha_id' => $this->to->id]);

    $values = Outlet::restorableValues([
        'badanusaha_id' => $this->from->id,
        'divisi_id' => $this->oraimo->id,
        'nama_outlet' => 'X',
    ]);

    expect($values['badanusaha_id'])->toBe($this->to->id);
});

it('rolls back from a manifest written to the legacy local disk', function (): void {
    $this->artisan('org:move-division', ['division' => 'ORAIMO', 'badanusaha' => 'PT.SMI', '--force' => true])
        ->assertSuccessful();

    $manifest = Storage::disk('s3')->allFiles('org-moves')[0];
    Storage::disk('local')->put($manifest, Storage::disk('s3')->get($manifest));
    Storage::disk('s3')->delete($manifest);

    $this->artisan('org:move-division', ['--rollback' => $manifest, '--force' => true])->assertSuccessful();

    expect($this->oraimo->fresh()->badanusaha_id)->toBe($this->from->id);
});
