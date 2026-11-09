<?php

namespace Database\Seeders;

use App\Models\Division;
use App\Models\RegisterAttribute;
use App\Models\SystemSetting;
use Illuminate\Database\Seeder;

/**
 * Register attributes:
 * - Global (every division): Lama Usaha, Status Kepemilikan Toko, Foto NPWP (optional).
 * - Divisi ORAIMO only: Brand and Jenis Harga (grade toko).
 *
 * LEAD is a prospect (minimal data); NOO is complete, and NOO-required
 * attributes are also asked when a LEAD is upgraded. Safe to run again.
 *
 * php artisan db:seed --class=RegisterAttributeExampleSeeder
 */
class RegisterAttributeExampleSeeder extends Seeder
{
    private const HIDDEN = RegisterAttribute::REQUIREMENT_HIDDEN;

    private const OPTIONAL = RegisterAttribute::REQUIREMENT_OPTIONAL;

    private const REQUIRED = RegisterAttribute::REQUIREMENT_REQUIRED;

    public function run(): void
    {
        $global = SystemSetting::query()
            ->where('scope_level', SystemSetting::SCOPE_GLOBAL)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first()
            // Global always holds values; the model fills the system defaults.
            ?? SystemSetting::query()->create(['scope_level' => SystemSetting::SCOPE_GLOBAL]);

        $this->sync($global, [
            [
                'key' => 'lama_usaha',
                'label' => 'Lama Usaha',
                'type' => RegisterAttribute::TYPE_NUMBER,
                'suffix' => 'tahun',
                'placeholder' => 'Contoh: 3',
                'min_value' => 0,
                'max_value' => 100,
                'lead_requirement' => self::OPTIONAL,
                'noo_requirement' => self::REQUIRED,
                'sort_order' => 1,
            ],
            [
                'key' => 'status_kepemilikan',
                'label' => 'Status Kepemilikan Toko',
                'type' => RegisterAttribute::TYPE_SELECT,
                'options' => ['Milik Pribadi', 'Sewa'],
                'lead_requirement' => self::OPTIONAL,
                'noo_requirement' => self::REQUIRED,
                'sort_order' => 2,
            ],
            [
                'key' => 'foto_npwp',
                'label' => 'Foto NPWP',
                'type' => RegisterAttribute::TYPE_IMAGE,
                'helper_text' => 'Opsional. Foto kartu NPWP pemilik atau badan usaha.',
                'lead_requirement' => self::HIDDEN,
                'noo_requirement' => self::OPTIONAL,
                'sort_order' => 3,
            ],
        ], remove: ['status_bangunan', 'brand', 'jenis_harga']);

        $oraimo = Division::query()->where('code', 'ORAIMO')->orWhere('name', 'ORAIMO')->first();

        if (! $oraimo) {
            $this->command?->warn('Divisi ORAIMO tidak ditemukan; Brand dan Jenis Harga tidak dibuat.');

            return;
        }

        $oraimoSetting = SystemSetting::query()
            ->where('scope_level', SystemSetting::SCOPE_DIVISION)
            ->where('division_id', $oraimo->id)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first()
            // A new division rule only adds attributes; every rule value follows Global.
            ?? SystemSetting::query()->create([
                'scope_level' => SystemSetting::SCOPE_DIVISION,
                'badanusaha_id' => $oraimo->badanusaha_id,
                'division_id' => $oraimo->id,
                'allow_register_visit' => null,
                'default_register_radius' => null,
                'plan_visit_min_days' => null,
            ]);

        $this->sync($oraimoSetting, [
            [
                'key' => 'brand',
                'label' => 'Brand',
                'type' => RegisterAttribute::TYPE_SELECT,
                'options' => ['ORAIMO', 'RAPA', 'MINIMO', 'MONTRA'],
                'lead_requirement' => self::OPTIONAL,
                'noo_requirement' => self::REQUIRED,
                'sort_order' => 10,
            ],
            [
                'key' => 'jenis_harga',
                'label' => 'Jenis Harga',
                'type' => RegisterAttribute::TYPE_SELECT,
                'options' => ['DB', 'B1', 'B2', 'DEALER', 'MD', 'DEPO MAKASSAR', 'DEALER KHUSUS'],
                'helper_text' => 'Grade toko. Wilayah harga (Jawa / Luar Jawa) mengikuti region outlet.',
                'lead_requirement' => self::HIDDEN,
                'noo_requirement' => self::REQUIRED,
                'sort_order' => 11,
            ],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $attributes
     * @param  list<string>  $remove  keys that no longer belong to this level
     */
    private function sync(SystemSetting $setting, array $attributes, array $remove = []): void
    {
        if ($remove !== []) {
            RegisterAttribute::query()
                ->where('system_setting_id', $setting->id)
                ->whereIn('key', $remove)
                ->delete();
        }

        foreach ($attributes as $attribute) {
            RegisterAttribute::query()->updateOrCreate(
                ['system_setting_id' => $setting->id, 'key' => $attribute['key']],
                $attribute + ['is_active' => true],
            );
        }
    }
}
