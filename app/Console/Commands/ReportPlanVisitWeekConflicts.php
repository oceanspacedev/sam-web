<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only: active plans that break "one plan per sales, target and ISO week".
 * New data cannot break it; these are rows from before the rule, which the
 * migration kept and flagged as legacy_week_duplicate.
 */
class ReportPlanVisitWeekConflicts extends Command
{
    protected $signature = 'plan-visits:week-conflicts
        {--list : Tampilkan setiap minggu yang bentrok}
        {--limit=100 : Batas baris untuk --list}';

    protected $description = 'Hitung plan visit aktif yang lebih dari satu per sales, target, dan minggu ISO (tanpa mengubah data).';

    public function handle(): int
    {
        $groups = DB::table('plan_visits')
            ->selectRaw('user_id, visitable_type, visitable_id, plan_week_start, COUNT(*) as plans')
            ->selectRaw("SUM(CASE WHEN schedule_scope = 'weekly' THEN 1 ELSE 0 END) as weekly_plans")
            ->selectRaw('SUM(CASE WHEN realized_at IS NOT NULL THEN 1 ELSE 0 END) as realized_plans')
            ->whereNull('deleted_at')
            ->whereNotNull('plan_week_start')
            ->groupBy('user_id', 'visitable_type', 'visitable_id', 'plan_week_start')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('plan_week_start')
            ->get();

        $extraRows = (int) $groups->sum(fn ($group) => (int) $group->plans - 1);
        $mixed = $groups->filter(fn ($group) => (int) $group->weekly_plans > 0)->count();

        $this->info("Minggu bentrok (sales + target + minggu): {$groups->count()}");
        $this->info("Plan aktif di luar satu-per-minggu: {$extraRows}");
        $this->info("Di antaranya campuran harian + mingguan: {$mixed}");
        $this->info('Ditandai legacy_week_duplicate: '.DB::table('plan_visits')->whereNull('deleted_at')->where('legacy_week_duplicate', true)->count());

        if ($this->option('list') && $groups->isNotEmpty()) {
            $this->table(
                ['user_id', 'target', 'visitable_id', 'minggu (Senin)', 'plan', 'mingguan', 'terealisasi'],
                $groups->take(max(1, (int) $this->option('limit')))->map(fn ($group) => [
                    $group->user_id,
                    $group->visitable_type === Outlet::class ? 'outlet' : 'register',
                    $group->visitable_id,
                    substr((string) $group->plan_week_start, 0, 10),
                    $group->plans,
                    $group->weekly_plans,
                    $group->realized_plans,
                ])->all(),
            );
        }

        return self::SUCCESS;
    }
}
