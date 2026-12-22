<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OUTLET = 'App\\Models\\Outlet';

    private const MERGED_REVIEW = 'BRANCH_MERGED';

    private const TARGET_TABLES = ['plan_visits', 'plan_visits_archives', 'visits_archives'];

    private const POINT_TABLES = ['outlet_change_archives', 'outlet_observations', 'outlet_requests'];

    private const OPEN_REQUEST_STATUSES = ['DRAFT', 'PENDING', 'REVISION'];

    public function up(): void
    {
        $this->createTables();

        foreach ($this->branchCandidates() as $branchId) {
            DB::transaction(fn () => $this->mergeOrFlag($branchId));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outlet_branch_merges')) {
            DB::transaction(function (): void {
                foreach (DB::table('outlet_branch_merges')->where('status', 'MERGED')->orderByDesc('id')->get() as $merge) {
                    $this->revert($merge);
                }
            });
        }

        Schema::dropIfExists('outlet_branch_merge_refs');
        Schema::dropIfExists('outlet_branch_merges');
    }

    private function createTables(): void
    {
        if (! Schema::hasTable('outlet_branch_merges')) {
            Schema::create('outlet_branch_merges', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('legacy_outlet_id')->unique();
                $table->string('legacy_kode_outlet');
                $table->string('base_code');
                $table->unsignedBigInteger('master_outlet_id')->nullable()->index();
                $table->unsignedBigInteger('outlet_detail_id')->nullable();
                $table->unsignedBigInteger('legacy_detail_id')->nullable();
                $table->string('previous_legacy_review', 32)->nullable();
                $table->string('status', 16)->index();
                $table->text('reason')->nullable();
                $table->timestamp('merged_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('outlet_branch_merge_refs')) {
            Schema::create('outlet_branch_merge_refs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('merge_id');
                $table->string('ref_table', 32);
                $table->unsignedBigInteger('ref_id');
                $table->unsignedBigInteger('old_outlet_detail_id')->nullable();
                $table->unsignedBigInteger('old_matched_outlet_id')->nullable();
                $table->boolean('added_snapshot')->default(false);

                $table->unique(['merge_id', 'ref_table', 'ref_id']);
            });
        }
    }

    private function branchCandidates(): array
    {
        $merged = DB::table('outlet_branch_merges')->where('status', 'MERGED')->pluck('legacy_outlet_id')->flip();

        return DB::table('outlets')
            ->whereRaw('UPPER(kode_outlet) LIKE ?', ['%-CB%'])
            ->get(['id', 'divisi_id', 'kode_outlet'])
            ->reject(fn (object $outlet): bool => $merged->has($outlet->id))
            ->map(fn (object $outlet): ?array => ($code = $this->parseBranch($outlet->kode_outlet)) === null ? null : [
                'id' => (int) $outlet->id,
                'divisi_id' => (int) $outlet->divisi_id,
                'base' => $code[0],
                'number' => $code[1],
            ])
            ->filter()
            ->sortBy([['divisi_id', 'asc'], ['base', 'asc'], ['number', 'asc'], ['id', 'asc']])
            ->pluck('id')
            ->all();
    }

    private function mergeOrFlag(int $branchId): void
    {
        $branch = DB::table('outlets')->where('id', $branchId)->lockForUpdate()->first();
        $base = $this->parseBranch($branch->kode_outlet)[0];
        $parents = $this->outletsWithCode((int) $branch->divisi_id, $base);
        $master = $parents->count() === 1
            ? DB::table('outlets')->where('id', $parents->first()->id)->lockForUpdate()->first()
            : null;
        $points = DB::table('outlet_details')->where('outlet_id', $branch->id)->orderBy('id')->get();
        $reasons = $this->conflicts($branch, $base, $parents, $master, $points);

        if ($reasons !== []) {
            $this->record($branch, $base, [
                'master_outlet_id' => $master?->id,
                'status' => 'CONFLICT',
                'reason' => implode(',', $reasons),
            ]);

            return;
        }

        $this->merge($branch, $base, $master, $points->sole());
    }

    private function conflicts(object $branch, string $base, Collection $parents, ?object $master, Collection $points): array
    {
        $reasons = [];

        if ($branch->deleted_at !== null) {
            $reasons[] = 'BRANCH_DELETED';
        }

        if ($branch->operational_status !== 'ACTIVE' || $points->contains(fn (object $point): bool => $point->operational_status !== 'ACTIVE')) {
            $reasons[] = 'BRANCH_CLOSED';
        }

        if ($points->count() !== 1) {
            $reasons[] = 'BRANCH_POINTS';
        }

        if ($this->outletsWithCode((int) $branch->divisi_id, $this->normalize($branch->kode_outlet))->count() > 1) {
            $reasons[] = 'AMBIGUOUS_CODE';
        }

        if ($this->parseBranch($base) !== null) {
            $reasons[] = 'NESTED_CODE';
        }

        if ($master === null) {
            $reasons[] = $parents->isEmpty() ? 'NO_PARENT' : 'AMBIGUOUS_PARENT';

            return $reasons;
        }

        if ((int) $master->badanusaha_id !== (int) $branch->badanusaha_id) {
            $reasons[] = 'PARENT_SCOPE';
        }

        if ($master->deleted_at !== null) {
            $reasons[] = 'PARENT_DELETED';
        }

        if ($master->operational_status !== 'ACTIVE') {
            $reasons[] = 'PARENT_CLOSED';
        }

        if (! DB::table('outlet_details')->where('outlet_id', $master->id)->exists()) {
            $reasons[] = 'PARENT_POINTS';
        }

        if ($branch->register_id) {
            $register = DB::table('registers')->find($branch->register_id);
            $shared = DB::table('outlets')->where('register_id', $branch->register_id)
                ->whereNotIn('id', [$branch->id, $master->id])->exists();

            if (! $register || $shared || ! in_array($register->matched_outlet_id, [null, $branch->id, $master->id], true)) {
                $reasons[] = 'REGISTER_CONFLICT';
            }
        }

        if (! in_array('PARENT_SCOPE', $reasons, true) && $points->contains(fn (object $p): bool => (int) $p->divisi_id !== (int) $branch->divisi_id || (int) $p->badanusaha_id !== (int) $branch->badanusaha_id
        )) {
            $reasons[] = 'POINT_SCOPE';
        }

        $group = $this->mergedGroup($master);

        if ($this->clashes($group->map(fn (object $outlet) => $this->ownerName($outlet)), $this->ownerName($branch))) {
            $reasons[] = 'OWNER_CONFLICT';
        }

        if ($this->clashes($group->map(fn (object $outlet) => $this->ktp($outlet)), $this->ktp($branch))) {
            $reasons[] = 'KTP_CONFLICT';
        }

        if ($group->concat([$branch])->contains(fn (object $outlet): bool => $outlet->limit_mode !== 'SHARED')) {
            $reasons[] = 'LIMIT_PER_DETAIL';
        } elseif ($this->clashes($group->map(fn (object $outlet) => $this->limit($outlet)), $this->limit($branch))) {
            $reasons[] = 'LIMIT_CONFLICT';
        }

        array_push($reasons, ...$this->scheduleConflicts((int) $branch->id, (int) $master->id));

        $openRequest = DB::table('outlet_requests')
            ->whereIn('status', self::OPEN_REQUEST_STATUSES)
            ->where(fn ($query) => $query
                ->whereIn('outlet_id', [$branch->id, $master->id])
                ->orWhereIn('outlet_detail_id', $points->pluck('id')))
            ->exists();

        if ($openRequest) {
            $reasons[] = 'OPEN_REQUEST';
        }

        return $reasons;
    }

    private function scheduleConflicts(int $branchId, int $masterId): array
    {
        $reasons = [];
        $branchPlans = $this->plans($branchId);
        $masterPlans = $this->plans($masterId, $branchPlans->pluck('user_id')->unique());

        if ($this->sharePlanKey($branchPlans, $masterPlans)) {
            $reasons[] = 'PLAN_KEY';
        }

        if ($this->shareActivePlanWeek($branchPlans, $masterPlans)) {
            $reasons[] = 'PLAN_WEEK';
        }

        if ($this->sharePlannedVisitWeek($branchId, $masterId)) {
            $reasons[] = 'PLANNED_WEEK';
        }

        return $reasons;
    }

    private function sharePlanKey(Collection $branch, Collection $master): bool
    {
        $key = fn (object $plan): string => $plan->user_id.'|'.$plan->schedule_scope.'|'.Carbon::parse($plan->period_start)->toDateString();
        $taken = $master->whereNotNull('period_start')->map($key)->flip();

        return $branch->whereNotNull('period_start')->contains(fn (object $plan): bool => $taken->has($key($plan)));
    }

    private function shareActivePlanWeek(Collection $branch, Collection $master): bool
    {
        $week = fn (object $plan): string => $plan->user_id.'|'.$this->week($plan->period_start ?? $plan->tanggal_visit);
        $taken = $master->whereNull('deleted_at')->whereNull('merged_at')->map($week)->flip();

        return $branch->whereNull('deleted_at')->whereNull('merged_at')->contains(fn (object $plan): bool => $taken->has($week($plan)));
    }

    private function sharePlannedVisitWeek(int $branchId, int $masterId): bool
    {
        $week = fn (object $visit): string => $visit->user_id.'|'.$this->week($visit->tanggal_visit);
        $branch = $this->plannedVisits($branchId);
        $taken = $this->plannedVisits($masterId, $branch->pluck('user_id')->unique())->map($week)->flip();

        return $branch->contains(fn (object $visit): bool => $taken->has($week($visit)));
    }

    private function merge(object $branch, string $base, object $master, object $point): void
    {
        $pointId = $this->attachPreservingPrimary($point, (int) $master->id);

        $mergeId = $this->record($branch, $base, [
            'master_outlet_id' => $master->id,
            'outlet_detail_id' => $pointId,
            'legacy_detail_id' => $point->id,
            'previous_legacy_review' => $branch->legacy_review,
            'status' => 'MERGED',
            'reason' => null,
            'merged_at' => now(),
        ]);

        $this->moveVisits($mergeId, $branch->id, $master->id, $point, $pointId);
        $this->moveHistory($mergeId, $branch, $master->id, $pointId);

        DB::table('outlets')->where('id', $branch->id)->update([
            'deleted_at' => now(),
            'legacy_review' => self::MERGED_REVIEW,
        ]);
    }

    private function attachPreservingPrimary(object $point, int $masterId): int
    {
        $primaryId = DB::table('outlet_details')->where('outlet_id', $masterId)->min('id');
        if ($point->id < $primaryId) {
            return $this->copy($point, $masterId);
        }

        DB::table('outlet_details')->where('id', $point->id)->update(['outlet_id' => $masterId]);

        return (int) $point->id;
    }

    private function copy(object $point, int $masterId): int
    {
        $row = (array) $point;
        unset($row['id']);

        return (int) DB::table('outlet_details')->insertGetId([...$row, 'outlet_id' => $masterId]);
    }

    private function legacyScopeSnapshot(object $point, int $pointId): string
    {
        return json_encode([
            'id' => $pointId, 'name' => $point->name, 'source' => 'LEGACY_BRANCH',
            'region_id' => $point->region_id, 'cluster_id' => $point->cluster_id, 'distric' => $point->distric,
        ], JSON_THROW_ON_ERROR);
    }

    private function moveVisits(int $mergeId, int $branchId, int $masterId, object $point, int $pointId): void
    {
        $visits = DB::table('visits')
            ->where('visitable_type', self::OUTLET)
            ->where('visitable_id', $branchId);

        $snapshot = $this->legacyScopeSnapshot($point, $pointId);

        (clone $visits)->selectRaw('id, outlet_detail_id, outlet_detail_snapshot IS NULL AS without_snapshot')
            ->chunkById(500, function (Collection $rows) use ($mergeId, $snapshot, $point, $pointId): void {
                $this->remember($mergeId, 'visits', $rows->map(fn (object $visit): array => [
                    'ref_id' => $visit->id,
                    'old_outlet_detail_id' => $visit->outlet_detail_id,
                    'added_snapshot' => $visit->outlet_detail_id === null && $visit->without_snapshot,
                ]));

                $batch = DB::table('visits')->whereIn('id', $rows->pluck('id'));
                (clone $batch)->whereNull('outlet_detail_id')->whereNull('outlet_detail_snapshot')
                    ->update(['outlet_detail_id' => $pointId, 'outlet_detail_snapshot' => $snapshot]);
                if ($pointId !== (int) $point->id) {
                    $batch->where('outlet_detail_id', $point->id)->update(['outlet_detail_id' => $pointId]);
                }
            });
        $visits->update(['visitable_id' => $masterId]);
    }

    private function moveHistory(int $mergeId, object $branch, int $masterId, int $pointId): void
    {
        foreach (self::TARGET_TABLES as $table) {
            $query = DB::table($table)->where('visitable_type', self::OUTLET)->where('visitable_id', $branch->id);
            $this->remember($mergeId, $table, $query->pluck('id')->map(fn ($id): array => ['ref_id' => $id]));
            $query->update(['visitable_id' => $masterId]);
        }

        foreach (self::POINT_TABLES as $table) {
            $query = DB::table($table)->where('outlet_id', $branch->id);
            $this->remember($mergeId, $table, $query->get(['id', 'outlet_detail_id'])->map(fn ($row): array => [
                'ref_id' => $row->id, 'old_outlet_detail_id' => $row->outlet_detail_id,
            ]));
            $query->update(['outlet_id' => $masterId, 'outlet_detail_id' => $pointId]);
        }

        $registers = DB::table('registers')->where('matched_outlet_id', $branch->id)
            ->when($branch->register_id, fn (Builder $query, $id) => $query->orWhere(
                fn (Builder $source) => $source->where('id', $id)->whereNull('matched_outlet_id')
            ));
        $this->remember($mergeId, 'registers', $registers->get(['id', 'matched_outlet_id'])->map(fn ($row): array => [
            'ref_id' => $row->id, 'old_matched_outlet_id' => $row->matched_outlet_id,
        ]));
        $registers->update(['matched_outlet_id' => $masterId]);
    }

    private function revert(object $merge): void
    {
        $this->assertPointUnused($merge);
        $refs = DB::table('outlet_branch_merge_refs')->where('merge_id', $merge->id)->get();
        foreach ($refs->groupBy('ref_table') as $table => $rows) {
            if (! in_array($table, ['visits', 'registers', ...self::TARGET_TABLES, ...self::POINT_TABLES], true)) {
                throw new RuntimeException('Unrecognized legacy reference.');
            }
            $groups = $rows->groupBy(fn ($ref) => implode('|', [$ref->old_outlet_detail_id, $ref->old_matched_outlet_id, $ref->added_snapshot]));
            foreach ($groups as $group) {
                $ref = $group->first();
                foreach ($group->pluck('ref_id')->chunk(500) as $ids) {
                    $this->restoreReferences($merge, $ref, $ids);

                }
            }
        }

        if ((int) $merge->outlet_detail_id === (int) $merge->legacy_detail_id) {
            DB::table('outlet_details')
                ->where('id', $merge->outlet_detail_id)
                ->where('outlet_id', $merge->master_outlet_id)
                ->update(['outlet_id' => $merge->legacy_outlet_id]);
        } else {
            DB::table('outlet_details')->where('id', $merge->outlet_detail_id)->delete();
        }

        DB::table('outlets')
            ->where('id', $merge->legacy_outlet_id)
            ->where('legacy_review', self::MERGED_REVIEW)
            ->update(['deleted_at' => null, 'legacy_review' => $merge->previous_legacy_review]);

        DB::table('outlet_branch_merge_refs')->where('merge_id', $merge->id)->delete();
        DB::table('outlet_branch_merges')->where('id', $merge->id)->delete();
    }

    private function restoreReferences(object $merge, object $ref, Collection $ids): void
    {
        $query = DB::table($ref->ref_table)->whereIn('id', $ids);
        if ($ref->ref_table === 'registers') {
            $query->where('matched_outlet_id', $merge->master_outlet_id)
                ->update(['matched_outlet_id' => $ref->old_matched_outlet_id]);

            return;
        }

        if (in_array($ref->ref_table, self::POINT_TABLES, true)) {
            $query->where('outlet_id', $merge->master_outlet_id)
                ->update(['outlet_id' => $merge->legacy_outlet_id, 'outlet_detail_id' => $ref->old_outlet_detail_id]);

            return;
        }

        $update = ['visitable_id' => $merge->legacy_outlet_id];
        if ($ref->ref_table === 'visits') {
            $update['outlet_detail_id'] = $ref->old_outlet_detail_id;
            if ($ref->added_snapshot) {
                $update['outlet_detail_snapshot'] = null;
            }
        }
        $query->where('visitable_type', self::OUTLET)->where('visitable_id', $merge->master_outlet_id)->update($update);
    }

    private function assertPointUnused(object $merge): void
    {
        foreach (['visits', ...self::POINT_TABLES] as $table) {
            $knownIds = DB::table('outlet_branch_merge_refs')->where('merge_id', $merge->id)
                ->where('ref_table', $table)->select('ref_id');
            if (DB::table($table)->where('outlet_detail_id', $merge->outlet_detail_id)->whereNotIn('id', $knownIds)->exists()) {
                throw new RuntimeException("Cannot roll back the merge of outlet {$merge->legacy_outlet_id}: point {$merge->outlet_detail_id} is used by {$table} recorded after the merge.");
            }
        }
    }

    private function record(object $branch, string $base, array $values): int
    {
        $row = [
            'legacy_kode_outlet' => $branch->kode_outlet,
            'base_code' => $base,
            'master_outlet_id' => null,
            'outlet_detail_id' => null,
            'legacy_detail_id' => null,
            'previous_legacy_review' => null,
            'reason' => null,
            'merged_at' => null,
            ...$values,
            'updated_at' => now(),
        ];
        $existing = DB::table('outlet_branch_merges')->where('legacy_outlet_id', $branch->id)->value('id');

        if ($existing !== null) {
            DB::table('outlet_branch_merges')->where('id', $existing)->update($row);

            return (int) $existing;
        }

        return (int) DB::table('outlet_branch_merges')->insertGetId([
            ...$row,
            'legacy_outlet_id' => $branch->id,
            'created_at' => now(),
        ]);
    }

    private function remember(int $mergeId, string $table, Collection $refs): void
    {
        foreach ($refs->chunk(500) as $chunk) {
            DB::table('outlet_branch_merge_refs')->insert($chunk->map(fn (array $ref): array => [
                'merge_id' => $mergeId,
                'ref_table' => $table,
                ...$ref,
            ])->values()->all());
        }
    }

    private function mergedGroup(object $master): Collection
    {
        $legacyIds = DB::table('outlet_branch_merges')
            ->where('status', 'MERGED')
            ->where('master_outlet_id', $master->id)
            ->pluck('legacy_outlet_id');

        return collect([$master])->concat(DB::table('outlets')->whereIn('id', $legacyIds)->get());
    }

    private function outletsWithCode(int $divisiId, string $code): Collection
    {
        return DB::table('outlets')
            ->where('divisi_id', $divisiId)
            ->where(fn ($query) => $query->where('code_key', $code)->orWhereRaw('UPPER(TRIM(kode_outlet)) = ?', [$code]))
            ->get()
            ->filter(fn (object $row): bool => $this->normalize($row->kode_outlet) === $code);
    }

    private function plans(int $outletId, ?Collection $userIds = null): Collection
    {
        return DB::table('plan_visits')
            ->where('visitable_type', self::OUTLET)
            ->where('visitable_id', $outletId)
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds->all()))
            ->get(['user_id', 'schedule_scope', 'period_start', 'tanggal_visit', 'deleted_at', 'merged_at']);
    }

    private function plannedVisits(int $outletId, ?Collection $userIds = null): Collection
    {
        return DB::table('visits')
            ->where('visitable_type', self::OUTLET)
            ->where('visitable_id', $outletId)
            ->where('tipe_visit', 'PLANNED')
            ->whereNull('deleted_at')
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds->all()))
            ->get(['user_id', 'tanggal_visit']);
    }

    private function clashes(Collection $groupValues, string|int|null $value): bool
    {
        return $value !== null && $groupValues->contains(fn ($other): bool => $other !== null && $other !== $value);
    }

    private function ownerName(object $outlet): ?string
    {
        $name = preg_replace('/\s+/u', ' ', mb_strtoupper(trim((string) $outlet->nama_pemilik_outlet)));

        return in_array($name, ['', '-', '0'], true) ? null : $name;
    }

    private function ktp(object $outlet): ?string
    {
        $ktp = $outlet->register_id === null
            ? null
            : DB::table('registers')->where('id', $outlet->register_id)->value('ktp_outlet');
        $ktp = preg_replace('/[^0-9A-Z]/', '', mb_strtoupper((string) $ktp));

        return preg_match('/^0*$/', $ktp) === 1 ? null : $ktp;
    }

    private function limit(object $outlet): ?int
    {
        return $outlet->limit === null ? null : (int) $outlet->limit;
    }

    private function week(string $date): string
    {
        return Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    private function normalize(?string $kodeOutlet): string
    {
        return mb_strtoupper(trim((string) $kodeOutlet));
    }

    private function parseBranch(?string $kodeOutlet): ?array
    {
        if (preg_match('/^(.+)-CB(\d+)$/u', $this->normalize($kodeOutlet), $match) !== 1 || trim($match[1]) === '') {
            return null;
        }

        return [trim($match[1]), (int) $match[2]];
    }
};
