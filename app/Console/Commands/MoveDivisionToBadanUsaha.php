<?php

namespace App\Console\Commands;

use App\Models\BadanUsaha;
use App\Models\Division;
use App\Services\OrganizationalCacheService;
use App\Services\SystemSettingResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Pindahkan satu divisi (beserta region, cluster, outlet, register, setting,
 * dan akses user-nya) dari badan usaha lama ke badan usaha baru.
 *
 * Aturan pivot user_badan_usaha:
 * - Semua user yang punya assignment divisi/region/cluster di divisi ini
 *   (termasuk user soft-deleted) mendapat badan usaha tujuan.
 * - Badan usaha asal DIHAPUS dari user tersebut bila, setelah pindah, tidak
 *   ada lagi assignment divisi/region/cluster miliknya yang berada di badan
 *   usaha asal. Kalau dibiarkan, OrganizationalEffectiveGrants menganggapnya
 *   grant penuh ke badan usaha asal (bocor ke divisi lain).
 * - User di --grant-users hanya ditambah badan usaha tujuan.
 *
 * Setiap eksekusi menulis manifest JSON di disk "local"
 * (storage/app/private/org-moves) yang bisa dipakai untuk --rollback.
 */
class MoveDivisionToBadanUsaha extends Command
{
    protected $signature = 'org:move-division
        {division? : ID atau kode divisi yang dipindah}
        {badanusaha? : ID atau kode badan usaha tujuan}
        {--grant-users=* : User ID tambahan yang diberi akses badan usaha tujuan (tanpa menghapus akses lain)}
        {--dry-run : Tampilkan dampak tanpa mengubah data}
        {--force : Lewati konfirmasi interaktif}
        {--rollback= : Path manifest (relatif ke disk local) untuk membatalkan perpindahan sebelumnya}';

    protected $description = 'Pindahkan divisi beserta seluruh data & akses user ke badan usaha lain.';

    /** @var array<int, string> */
    private const DATA_TABLES = ['regions', 'clusters', 'outlets', 'outlet_details', 'outlet_requests', 'outlets_archives', 'registers', 'registers_archives', 'approval_workflows'];

    public function handle(): int
    {
        if ($this->option('rollback')) {
            return $this->rollback((string) $this->option('rollback'));
        }

        if (! $this->argument('division') || ! $this->argument('badanusaha')) {
            $this->error('Argumen division dan badanusaha wajib diisi (kecuali --rollback).');

            return self::FAILURE;
        }

        $division = $this->findByIdOrCode(Division::withTrashed(), (string) $this->argument('division'));
        $target = $this->findByIdOrCode(BadanUsaha::query(), (string) $this->argument('badanusaha'));

        if (! $division || ! $target) {
            $this->error('Divisi atau badan usaha tujuan tidak ditemukan (badan usaha tujuan harus aktif).');

            return self::FAILURE;
        }

        $fromId = (int) $division->badanusaha_id;
        $toId = (int) $target->id;
        $divisionId = (int) $division->id;

        if ($fromId === $toId) {
            $leftover = $this->countMismatched($divisionId, $toId);
            $this->warn("Divisi {$division->name} sudah berada di {$target->name}.");
            if ($leftover > 0) {
                $this->error("Namun masih ada {$leftover} baris data divisi ini dengan badan usaha lain. Periksa manual.");

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        // Unique index (badanusaha_id, code) dan (badanusaha_id, name) ikut menghitung baris soft-deleted.
        $conflict = DB::table('divisions')
            ->where('badanusaha_id', $toId)
            ->where(fn ($q) => $q->where('code', $division->code)->orWhere('name', $division->name))
            ->exists();

        if ($conflict) {
            $this->error("Badan usaha {$target->name} sudah punya divisi (termasuk yang terhapus) dengan kode/nama {$division->code}/{$division->name}.");

            return self::FAILURE;
        }

        $grantUsers = collect((array) $this->option('grant-users'))
            ->flatMap(fn ($v) => explode(',', (string) $v))
            ->map(fn ($v) => (int) trim($v))
            ->filter()
            ->unique()
            ->values();

        $missingUsers = $grantUsers->diff(DB::table('users')->whereIn('id', $grantUsers)->pluck('id')->map(fn ($id) => (int) $id));
        if ($missingUsers->isNotEmpty()) {
            $this->error('User tidak ditemukan: '.$missingUsers->implode(', '));

            return self::FAILURE;
        }

        $fromName = DB::table('badan_usahas')->where('id', $fromId)->value('name') ?? "#{$fromId}";
        $preview = $this->buildPlan($divisionId, $fromId, $toId, $grantUsers);

        $this->info(($this->option('dry-run') ? '[DRY-RUN] ' : '')
            ."Pindah divisi {$division->name} (#{$divisionId}) dari {$fromName} (#{$fromId}) ke {$target->name} (#{$toId})");
        $this->renderPlan($preview);

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Jalankan perpindahan ini?')) {
            $this->warn('Dibatalkan.');

            return self::FAILURE;
        }

        $path = 'org-moves/move-division-'.$divisionId.'-'.now()->format('Ymd_His').'.json';

        $plan = DB::transaction(function () use ($divisionId, $fromId, $toId, $grantUsers, $path): array {
            $this->expect(
                DB::table('divisions')->where('id', $divisionId)->where('badanusaha_id', $fromId)
                    ->update(['badanusaha_id' => $toId, 'updated_at' => now()]),
                1,
                'divisions',
            );

            // Rencana dihitung ulang di dalam transaksi (dengan lock) supaya baris
            // yang masuk setelah dry-run/preview ikut terbawa.
            $plan = $this->buildPlan($divisionId, $fromId, $toId, $grantUsers, lock: true);

            foreach ($plan['rows'] as $table => $byOriginal) {
                foreach ($byOriginal as $ids) {
                    foreach (array_chunk($ids, 1000) as $chunk) {
                        $values = ['badanusaha_id' => $toId];
                        if (in_array($table, ['regions', 'clusters'], true)) {
                            $values['updated_at'] = now();
                        }

                        $this->expect(
                            DB::table($table)->whereIn('id', $chunk)->where('divisi_id', $divisionId)->update($values),
                            count($chunk),
                            $table,
                        );
                    }
                }
            }

            if ($plan['system_settings'] !== []) {
                $this->expect(
                    DB::table('system_settings')->whereIn('id', array_column($plan['system_settings'], 'id'))
                        ->update(['badanusaha_id' => $toId, 'updated_at' => now()]),
                    count($plan['system_settings']),
                    'system_settings',
                );
            }

            $now = now();
            DB::table('user_badan_usaha')->insert(array_map(fn (int $userId) => [
                'user_id' => $userId,
                'badanusaha_id' => $toId,
                'created_at' => $now,
                'updated_at' => $now,
            ], $plan['pivot_add']));

            if ($plan['pivot_remove_rows'] !== []) {
                $this->expect(
                    DB::table('user_badan_usaha')->whereIn('id', array_column($plan['pivot_remove_rows'], 'id'))->delete(),
                    count($plan['pivot_remove_rows']),
                    'user_badan_usaha (hapus)',
                );
            }

            $this->expect($this->countMismatched($divisionId, $toId), 0, 'sisa baris divisi dengan badan usaha lain');

            // Manifest ditulis sebelum commit: kalau gagal ditulis, perpindahan dibatalkan.
            $manifest = [
                'division_id' => $divisionId,
                'from_badanusaha_id' => $fromId,
                'to_badanusaha_id' => $toId,
                'executed_at' => now()->toIso8601String(),
                'rows' => $plan['rows'],
                'system_settings' => $plan['system_settings'],
                'affected_users' => $plan['affected_users']->all(),
                'pivot_added' => $plan['pivot_add'],
                'pivot_removed' => $plan['pivot_remove_rows'],
            ];

            $disk = Storage::disk($this->manifestDisk());

            if (! $disk->put($path, json_encode($manifest, JSON_PRETTY_PRINT))
                || ! $disk->exists($path)) {
                throw new RuntimeException("Gagal menulis manifest rollback ke {$path}. Transaksi dibatalkan.");
            }

            return $plan;
        });

        $this->flushCaches([$fromId, $toId], $divisionId);

        $this->info('Selesai. Baris diubah: '.collect($plan['rows'])->map(fn ($g) => collect($g)->flatten()->count())->sum()
            .', pivot ditambah: '.count($plan['pivot_add']).', pivot dihapus: '.count($plan['pivot_remove_rows']).'.');
        $this->line('Manifest rollback: '.$this->manifestDisk().':'.$path);
        $this->line('Jalankan "php artisan queue:restart" bila ada worker yang berjalan.');

        return self::SUCCESS;
    }

    /**
     * @return array{rows: array<string, array<string, array<int, int>>>, system_settings: array<int, array{id:int, badanusaha_id:int|null}>, pivot_add: array<int, int>, pivot_remove_rows: array<int, array<string, mixed>>, affected_users: Collection, kept_from: array<int, int>, outliers: array<string, int>}
     */
    private function buildPlan(int $divisionId, int $fromId, int $toId, Collection $grantUsers, bool $lock = false): array
    {
        $rows = [];
        foreach ($this->dataTables() as $table) {
            $query = DB::table($table)
                ->where('divisi_id', $divisionId)
                ->where(fn ($q) => $q->whereNull('badanusaha_id')->orWhere('badanusaha_id', '!=', $toId))
                ->orderBy('id');

            if ($lock) {
                $query->lockForUpdate();
            }

            // Dikelompokkan per badan usaha asli supaya rollback mengembalikan nilai persisnya.
            $rows[$table] = $query->get(['id', 'badanusaha_id'])
                ->groupBy(fn ($r) => $r->badanusaha_id === null ? 'null' : (string) $r->badanusaha_id)
                ->map(fn ($group) => $group->pluck('id')->map(fn ($id) => (int) $id)->all())
                ->all();
        }

        $regionIds = DB::table('regions')->where('divisi_id', $divisionId)->pluck('id');
        $clusterIds = DB::table('clusters')->where('divisi_id', $divisionId)->pluck('id');

        $systemSettings = DB::table('system_settings')
            ->where(fn ($q) => $q->where('division_id', $divisionId)
                ->orWhereIn('region_id', $regionIds)
                ->orWhereIn('cluster_id', $clusterIds))
            ->where(fn ($q) => $q->whereNull('badanusaha_id')->orWhere('badanusaha_id', '!=', $toId))
            ->orderBy('id')
            ->get(['id', 'badanusaha_id'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'badanusaha_id' => $r->badanusaha_id === null ? null : (int) $r->badanusaha_id])
            ->all();

        $affectedUsers = $this->usersAssignedToDivision($divisionId);

        $grantTargets = $affectedUsers->merge($grantUsers)->unique()->sort()->values();
        $alreadyHasTarget = DB::table('user_badan_usaha')->where('badanusaha_id', $toId)
            ->whereIn('user_id', $grantTargets)->pluck('user_id')->map(fn ($id) => (int) $id);
        $pivotAdd = $grantTargets->diff($alreadyHasTarget)->values()->all();

        $keepFrom = $this->usersWithOtherAssignmentsUnder($affectedUsers, $divisionId, $fromId);

        $pivotRemoveRows = DB::table('user_badan_usaha')
            ->where('badanusaha_id', $fromId)
            ->whereIn('user_id', $affectedUsers->diff($keepFrom)->diff($grantUsers))
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        $mismatchCount = function (string $table) use ($divisionId): int {
            return DB::table($table)
                ->leftJoin('regions', 'regions.id', '=', "{$table}.region_id")
                ->leftJoin('clusters', 'clusters.id', '=', "{$table}.cluster_id")
                ->where("{$table}.divisi_id", $divisionId)
                ->where(fn ($q) => $q->where('regions.divisi_id', '!=', $divisionId)->orWhere('clusters.divisi_id', '!=', $divisionId))
                ->count();
        };

        return [
            'rows' => $rows,
            'system_settings' => $systemSettings,
            'pivot_add' => $pivotAdd,
            'pivot_remove_rows' => $pivotRemoveRows,
            'affected_users' => $affectedUsers,
            'kept_from' => $keepFrom->values()->all(),
            'outliers' => [
                'outlets dengan region/cluster divisi lain' => $mismatchCount('outlets'),
                'titik outlet dengan region/cluster divisi lain' => $mismatchCount('outlet_details'),
                'registers dengan region/cluster divisi lain' => $mismatchCount('registers'),
            ],
        ];
    }

    /**
     * User yang punya assignment divisi/region/cluster di divisi ini.
     */
    private function usersAssignedToDivision(int $divisionId): Collection
    {
        $regionIds = DB::table('regions')->where('divisi_id', $divisionId)->pluck('id');
        $clusterIds = DB::table('clusters')->where('divisi_id', $divisionId)->pluck('id');

        return DB::table('user_divisi')->where('divisi_id', $divisionId)->pluck('user_id')
            ->merge(DB::table('user_regions')->whereIn('region_id', $regionIds)->pluck('user_id'))
            ->merge(DB::table('user_clusters')->whereIn('cluster_id', $clusterIds)->pluck('user_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * Dari $users, siapa yang masih punya assignment divisi/region/cluster di
     * badan usaha $badanUsahaId di luar divisi $divisionId.
     */
    private function usersWithOtherAssignmentsUnder(Collection $users, int $divisionId, int $badanUsahaId): Collection
    {
        return DB::table('user_divisi')->join('divisions', 'divisions.id', '=', 'user_divisi.divisi_id')
            ->whereIn('user_divisi.user_id', $users)
            ->where('divisions.id', '!=', $divisionId)->where('divisions.badanusaha_id', $badanUsahaId)
            ->pluck('user_divisi.user_id')
            ->merge(DB::table('user_regions')->join('regions', 'regions.id', '=', 'user_regions.region_id')
                ->whereIn('user_regions.user_id', $users)
                ->where('regions.divisi_id', '!=', $divisionId)->where('regions.badanusaha_id', $badanUsahaId)
                ->pluck('user_regions.user_id'))
            ->merge(DB::table('user_clusters')->join('clusters', 'clusters.id', '=', 'user_clusters.cluster_id')
                ->whereIn('user_clusters.user_id', $users)
                ->where('clusters.divisi_id', '!=', $divisionId)->where('clusters.badanusaha_id', $badanUsahaId)
                ->pluck('user_clusters.user_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();
    }

    private function countMismatched(int $divisionId, int $badanUsahaId): int
    {
        $count = 0;
        foreach ($this->dataTables() as $table) {
            $count += DB::table($table)
                ->where('divisi_id', $divisionId)
                ->where(fn ($q) => $q->whereNull('badanusaha_id')->orWhere('badanusaha_id', '!=', $badanUsahaId))
                ->count();
        }

        return $count;
    }

    /**
     * @return array<int, string>
     */
    private function dataTables(): array
    {
        return array_values(array_filter(self::DATA_TABLES, fn (string $t) => Schema::hasTable($t)));
    }

    private function renderPlan(array $plan): void
    {
        $tableRows = [['divisions', 1]];
        foreach ($plan['rows'] as $table => $byOriginal) {
            $tableRows[] = [$table, collect($byOriginal)->flatten()->count()];
        }
        $tableRows[] = ['system_settings', count($plan['system_settings'])];
        $this->table(['Tabel', 'Baris badanusaha_id diubah'], $tableRows);

        $this->table(['Akses user', 'Jumlah'], [
            ['User terdampak (divisi/region/cluster di divisi ini)', $plan['affected_users']->count()],
            ['Pivot badan usaha tujuan ditambah', count($plan['pivot_add'])],
            ['Pivot badan usaha asal dihapus', count($plan['pivot_remove_rows'])],
            ['User tetap memegang badan usaha asal (punya divisi/region/cluster lain di sana)', count($plan['kept_from'])],
        ]);

        $this->line('User ditambah badan usaha tujuan: '.(implode(', ', $plan['pivot_add']) ?: '-'));
        $this->line('User dihapus badan usaha asal: '.(implode(', ', array_column($plan['pivot_remove_rows'], 'user_id')) ?: '-'));
        $this->line('User tetap memegang badan usaha asal: '.(implode(', ', $plan['kept_from']) ?: '-'));

        foreach ($plan['outliers'] as $label => $count) {
            if ($count > 0) {
                $this->warn("Catatan: {$count} {$label} (tetap ikut pindah karena divisi_id-nya divisi ini).");
            }
        }
    }

    private function rollback(string $path): int
    {
        $disk = collect([$this->manifestDisk(), 'local'])
            ->unique()
            ->first(fn (string $name): bool => Storage::disk($name)->exists($path));

        if ($disk === null) {
            $this->error("Manifest tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $m = json_decode(Storage::disk($disk)->get($path), true);
        $divisionId = (int) $m['division_id'];
        $fromId = (int) $m['from_badanusaha_id'];
        $toId = (int) $m['to_badanusaha_id'];

        $current = DB::table('divisions')->where('id', $divisionId)->value('badanusaha_id');
        if ((int) $current !== $toId) {
            $this->error("Divisi #{$divisionId} saat ini di badan usaha #{$current}, bukan #{$toId}. Manifest tidak cocok; rollback dibatalkan.");

            return self::FAILURE;
        }

        $manifestRows = collect($m['rows'])->map(fn ($g) => collect($g)->flatten()->count());
        $currentRows = collect($this->dataTables())->mapWithKeys(fn ($t) => [
            $t => DB::table($t)->where('divisi_id', $divisionId)->where('badanusaha_id', $toId)->count(),
        ]);

        $this->info("Rollback divisi #{$divisionId}: kembali dari badan usaha #{$toId} ke #{$fromId}");
        $this->table(['Tabel', 'Di manifest', 'Saat ini di badan usaha tujuan (akan dikembalikan)'],
            $currentRows->map(fn ($c, $t) => [$t, $manifestRows[$t] ?? 0, $c])->values()->all());

        $newUsers = $this->usersAssignedToDivision($divisionId)
            ->diff(collect($m['affected_users'] ?? [])->map(fn ($id) => (int) $id))
            ->values();
        $this->line('Pivot yang ditambah saat pindah akan dihapus: '.count($m['pivot_added'])
            .', pivot yang dihapus akan dikembalikan: '.count($m['pivot_removed']));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Jalankan rollback?')) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($m, $divisionId, $fromId, $toId, $newUsers): void {
            $this->expect(
                DB::table('divisions')->where('id', $divisionId)->where('badanusaha_id', $toId)
                    ->update(['badanusaha_id' => $fromId, 'updated_at' => now()]),
                1,
                'divisions',
            );

            // Baris yang tercatat di manifest kembali ke nilai aslinya.
            $restored = [];
            foreach ($m['rows'] as $table => $byOriginal) {
                foreach ($byOriginal as $original => $ids) {
                    $value = $original === 'null' ? null : (int) $original;
                    foreach (array_chunk($ids, 1000) as $chunk) {
                        DB::table($table)->whereIn('id', $chunk)->where('badanusaha_id', $toId)->update(['badanusaha_id' => $value]);
                    }
                    $restored[$table] = array_merge($restored[$table] ?? [], $ids);
                }
            }

            // Baris yang dibuat setelah pindah ikut kembali ke badan usaha asal.
            foreach ($this->dataTables() as $table) {
                DB::table($table)->where('divisi_id', $divisionId)->where('badanusaha_id', $toId)
                    ->update(['badanusaha_id' => $fromId]);
            }

            foreach ($m['system_settings'] as $setting) {
                DB::table('system_settings')->where('id', $setting['id'])->update(['badanusaha_id' => $setting['badanusaha_id']]);
            }
            $regionIds = DB::table('regions')->where('divisi_id', $divisionId)->pluck('id');
            $clusterIds = DB::table('clusters')->where('divisi_id', $divisionId)->pluck('id');
            DB::table('system_settings')
                ->where(fn ($q) => $q->where('division_id', $divisionId)->orWhereIn('region_id', $regionIds)->orWhereIn('cluster_id', $clusterIds))
                ->where('badanusaha_id', $toId)
                ->update(['badanusaha_id' => $fromId]);

            DB::table('user_badan_usaha')->where('badanusaha_id', $toId)->whereIn('user_id', $m['pivot_added'])->delete();

            foreach ($m['pivot_removed'] as $row) {
                DB::table('user_badan_usaha')->insertOrIgnore($row);
            }

            // User yang diberi assignment di divisi ini setelah pindah.
            if ($newUsers->isNotEmpty()) {
                $stillNeedTo = $this->usersWithOtherAssignmentsUnder($newUsers, $divisionId, $toId);
                $now = now();
                foreach ($newUsers as $userId) {
                    DB::table('user_badan_usaha')->insertOrIgnore([
                        'user_id' => $userId, 'badanusaha_id' => $fromId, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                DB::table('user_badan_usaha')->where('badanusaha_id', $toId)
                    ->whereIn('user_id', $newUsers->diff($stillNeedTo))->delete();
            }

            $this->expect($this->countMismatched($divisionId, $fromId) - $this->countOriginallyOther($m), 0, 'sisa baris divisi setelah rollback');
        });

        $this->flushCaches([$fromId, $toId], $divisionId);
        $this->info('Rollback selesai.');

        return self::SUCCESS;
    }

    /**
     * Jumlah baris manifest yang aslinya bukan di badan usaha asal (NULL / badan usaha lain).
     */
    private function countOriginallyOther(array $manifest): int
    {
        $from = (string) $manifest['from_badanusaha_id'];

        return collect($manifest['rows'])
            ->flatMap(fn ($byOriginal) => collect($byOriginal)->except($from)->flatten())
            ->count();
    }

    private function expect(int $actual, int $expected, string $label): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException("{$label}: diharapkan {$expected} baris, ternyata {$actual}. Transaksi dibatalkan.");
        }
    }

    /**
     * @param  array<int, int>  $badanUsahaIds
     */
    private function flushCaches(array $badanUsahaIds, int $divisionId): void
    {
        app(OrganizationalCacheService::class)->clearAllCache();

        foreach ($badanUsahaIds as $id) {
            Cache::forget("organizational.divisions.bu.{$id}");
        }
        Cache::forget("organizational.regions.div.{$divisionId}");
        foreach (DB::table('regions')->where('divisi_id', $divisionId)->pluck('id') as $regionId) {
            Cache::forget("organizational.clusters.reg.{$regionId}");
        }
        Cache::forget('organizational.badanusaha.all');
        Cache::forget('diagram_jabatan:tree:v2');

        app(SystemSettingResolver::class)->flush();
    }

    private function findByIdOrCode($query, string $value)
    {
        return is_numeric($value)
            ? $query->whereKey((int) $value)->first()
            : $query->where('code', $value)->first();
    }

    /**
     * Manifests live on the default disk (S3 in production) so a rollback still works after a server move.
     */
    private function manifestDisk(): string
    {
        return (string) config('filesystems.default', 'local');
    }
}
