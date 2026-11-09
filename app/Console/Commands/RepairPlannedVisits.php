<?php

namespace App\Console\Commands;

use App\Models\PlanVisit;
use App\Models\Visit;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Repairs visit types after the first version of the 2026-07-25 migration
 * and the double check-in race:
 *
 * 1. Restores EXTRACALL visits that an active plan still names as its
 *    realization back to PLANNED. Changing a visit type through the app
 *    clears that link (VisitObserver::updated), so an EXTRACALL visit that
 *    still realizes a plan was changed behind the models, by the migration.
 * 2. Keeps one PLANNED visit per user, target and day (a visit a plan
 *    points to first, then the earliest check-in); the others become
 *    EXTRACALL and the plans they realized are opened again.
 * 3. Lists visits that realize more than one plan, for a manual look.
 *
 * Orphan PLANNED visits are handled by visits:clean-orphan-planned.
 */
class RepairPlannedVisits extends Command
{
    protected $signature = 'visits:repair-planned
        {--dry-run : Tampilkan perubahan tanpa mengubah data}
        {--user= : Batasi ke user_id tertentu}
        {--from= : Batasi tanggal_visit dari tanggal ini (Y-m-d)}
        {--to= : Batasi tanggal_visit sampai tanggal ini (Y-m-d)}';

    protected $description = 'Pulihkan visit PLANNED yang salah diturunkan dan rapikan visit PLANNED ganda di hari yang sama.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? '[DRY-RUN] ' : '';

        $restore = $this->linkedExtracallQuery()->orderBy('id')->get(['id', 'user_id', 'visitable_id', 'tanggal_visit']);
        $this->info($prefix.'EXTRACALL yang masih menjadi realisasi plan → PLANNED: '.$restore->count());
        $this->previewVisits($restore);

        if (! $dryRun && $restore->isNotEmpty()) {
            Visit::withoutEvents(fn () => Visit::query()
                ->whereIn('id', $restore->pluck('id'))
                ->update(['tipe_visit' => 'PLANNED', 'updated_at' => now()]));
        }

        $duplicates = $this->sameDayDuplicates($dryRun ? $restore->pluck('id')->all() : []);
        $this->info($prefix.'PLANNED ganda di hari yang sama → EXTRACALL: '.count($duplicates));
        $this->previewVisits(Visit::query()->whereIn('id', $duplicates)->orderBy('id')->get(['id', 'user_id', 'visitable_id', 'tanggal_visit']));

        if (! $dryRun && $duplicates !== []) {
            DB::transaction(function () use ($duplicates): void {
                PlanVisit::query()->whereIn('realized_visit_id', $duplicates)->get()
                    ->each(fn (PlanVisit $plan) => $plan->clearRealization());

                Visit::withoutEvents(fn () => Visit::query()
                    ->whereIn('id', $duplicates)
                    ->update(['tipe_visit' => 'EXTRACALL', 'updated_at' => now()]));
            });
        }

        $shared = $this->visitsRealizingSeveralPlans();
        if ($shared->isNotEmpty()) {
            $this->warn('Visit yang merealisasikan lebih dari satu plan (periksa manual): '.$shared->count());
            $this->table(['visit_id', 'plan_ids'], $shared->map(fn ($row) => [$row->realized_visit_id, $row->plan_ids])->all());
        }

        return self::SUCCESS;
    }

    protected function linkedExtracallQuery(): Builder
    {
        return $this->scoped(Visit::query()
            ->where('tipe_visit', 'EXTRACALL')
            ->whereExists(function ($sub): void {
                $sub->select(DB::raw(1))
                    ->from('plan_visits')
                    ->whereColumn('plan_visits.realized_visit_id', 'visits.id')
                    ->whereNull('plan_visits.deleted_at');
            }));
    }

    /**
     * Ids of PLANNED visits that share user, target and day with an earlier
     * one. `$alsoPlanned` counts visits a dry run would restore first.
     *
     * @param  list<int>  $alsoPlanned
     * @return list<int>
     */
    protected function sameDayDuplicates(array $alsoPlanned): array
    {
        $planned = fn () => $this->scoped(Visit::query())
            ->where(fn (Builder $query) => $query->where('tipe_visit', 'PLANNED')->orWhereIn('id', $alsoPlanned));

        $groups = $planned()
            ->selectRaw('user_id, visitable_type, visitable_id, DATE(tanggal_visit) as visit_day')
            ->groupByRaw('user_id, visitable_type, visitable_id, DATE(tanggal_visit)')
            ->havingRaw('COUNT(*) > 1')
            ->toBase()
            ->get();

        $duplicates = [];

        foreach ($groups as $group) {
            $ids = $planned()
                ->where('user_id', $group->user_id)
                ->where('visitable_type', $group->visitable_type)
                ->where('visitable_id', $group->visitable_id)
                ->whereDate('tanggal_visit', $group->visit_day)
                // The visit a plan points to is kept over an unlinked one.
                ->orderByRaw('exists (select 1 from plan_visits where plan_visits.realized_visit_id = visits.id and plan_visits.deleted_at is null) desc')
                ->orderByRaw('check_in_time is null')
                ->orderBy('check_in_time')
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids->slice(1) as $id) {
                $duplicates[] = (int) $id;
            }
        }

        return $duplicates;
    }

    protected function visitsRealizingSeveralPlans()
    {
        return DB::table('plan_visits')
            ->whereNull('deleted_at')
            ->whereNotNull('realized_visit_id')
            ->when($this->option('user'), fn ($query, $user) => $query->where('user_id', (int) $user))
            ->groupBy('realized_visit_id')
            ->havingRaw('COUNT(*) > 1')
            ->selectRaw(DB::connection()->getDriverName() === 'sqlite'
                ? "realized_visit_id, group_concat(id, ',') as plan_ids"
                : "realized_visit_id, GROUP_CONCAT(id ORDER BY id SEPARATOR ',') as plan_ids")
            ->get();
    }

    protected function scoped(Builder $query): Builder
    {
        return $query
            ->when($this->option('user'), fn (Builder $q, $user) => $q->where('user_id', (int) $user))
            ->when($this->option('from'), fn (Builder $q, $from) => $q->whereDate('tanggal_visit', '>=', (string) $from))
            ->when($this->option('to'), fn (Builder $q, $to) => $q->whereDate('tanggal_visit', '<=', (string) $to));
    }

    protected function previewVisits($visits): void
    {
        if ($visits->isEmpty()) {
            return;
        }

        $this->table(
            ['id', 'user_id', 'visitable_id', 'tanggal_visit'],
            $visits->take(50)->map(fn (Visit $visit): array => [
                $visit->id,
                $visit->user_id,
                $visit->visitable_id,
                Carbon::parse($visit->tanggal_visit)->toDateString(),
            ])->all()
        );

        if ($visits->count() > 50) {
            $this->line('... menampilkan 50 dari '.$visits->count().' baris.');
        }
    }
}
