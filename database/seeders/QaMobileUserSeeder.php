<?php

namespace Database\Seeders;

use App\Models\Cluster;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Local QA account for driving the mobile app against a local backend.
 *
 * It takes the first mobile-capable role and the first cluster of the
 * division that has division-level register attributes (ORAIMO in the
 * seeded data), so the register wizard shows global and division fields.
 *
 * Local development only: never run in production.
 */
class QaMobileUserSeeder extends Seeder
{
    public const USERNAME = 'qa.mobile';

    /** A second account, so two devices can be driven at once (login revokes the other device's token). */
    public const USERNAME_SECOND = 'qa.mobile.android';

    public const PASSWORD = 'qa-mobile-2026';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('QaMobileUserSeeder is for local development only.');

            return;
        }

        $role = Role::query()->where('can_access_mobile', true)->orderBy('id')->firstOrFail();

        // A division whose system setting carries register attributes.
        $cluster = Cluster::query()
            ->whereIn('divisi_id', fn ($query) => $query->select('system_settings.division_id')
                ->from('system_settings')
                ->join('register_attributes', 'register_attributes.system_setting_id', '=', 'system_settings.id')
                ->where('system_settings.scope_level', 'division')
                ->whereNotNull('system_settings.division_id'))
            ->orderBy('id')
            ->first() ?? Cluster::query()->orderBy('id')->firstOrFail();

        foreach ([self::USERNAME => 'QA MOBILE', self::USERNAME_SECOND => 'QA MOBILE ANDROID'] as $username => $name) {
            $user = User::updateOrCreate(
                ['username' => $username],
                [
                    'nama_lengkap' => $name,
                    'role_id' => $role->id,
                    'password' => bcrypt(self::PASSWORD),
                ],
            );

            foreach (['user_badan_usaha', 'user_divisi', 'user_regions', 'user_clusters'] as $pivot) {
                DB::table($pivot)->where('user_id', $user->id)->delete();
            }

            DB::table('user_badan_usaha')->insertOrIgnore(['user_id' => $user->id, 'badanusaha_id' => $cluster->badanusaha_id]);
            DB::table('user_divisi')->insertOrIgnore(['user_id' => $user->id, 'divisi_id' => $cluster->divisi_id]);
            DB::table('user_regions')->insertOrIgnore(['user_id' => $user->id, 'region_id' => $cluster->region_id]);
            DB::table('user_clusters')->insertOrIgnore(['user_id' => $user->id, 'cluster_id' => $cluster->id]);

            $this->command?->info(sprintf('QA mobile user "%s" ready (role %s, cluster %s).', $username, $role->name, $cluster->name));
        }
    }
}
