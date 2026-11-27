<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only: active plans that break "one plan per sales, target and ISO week".
 * New writes cannot break it; these are rows from before the rule. They are
 * kept as they are: the weekly report counts unique dealers, so they do not
 * change its numbers, and moving or restoring one applies the rule again.
 */
class ReportPlanVisitWeekConflicts extends Command
{
    protected $signature = 'plan-visits:week-conflicts
        {--list : Tampilkan setiap minggu yang bentrok}
        {--limit=100 : Batas baris untuk --list}';

    protected $description = 'Hitung plan visit aktif yang lebih dari satu per sales, target, dan minggu ISO (tanpa mengubah data).';

    public function handle(): int
    {
        $weekStart = match (DB::connection()->getDriverName()) {
            'sqlite' => "date(period_start, 'weekday 0', '-6 days')",
            default => 'DATE_SUB(DATE(period_start), INTERVAL WEEKDAY(period_start) DAY)',
        };

        $groups = DB::table('plan_visits')
            ->selectRaw("user_id, visitable_type, visitable_id, {$weekStart} as plan_week_start, COUNT(*) as plans")
            ->selectRaw("SUM(CASE WHEN schedule_scope = 'weekly' THEN 1 ELSE 0 END) as weekly_plans")
            ->selectRaw('SUM(CASE WHEN realized_at IS NOT NULL THEN 1 ELSE 0 END) as realized_plans')
            ->whereNull('deleted_at')
            ->whereNotNull('period_start')
            ->groupBy('user_id', 'visitable_type', 'visitable_id')
            ->groupByRaw($weekStart)
            ->havingRaw('COUNT(*) > 1')
            ->orderByRaw($weekStart)
            ->get();

        $extraRows = (int) $groups->sum(fn ($group) => (int) $group->plans - 1);
        $mixed = $groups->filter(fn ($group) => (int) $group->weekly_plans > 0)->count();

        $this->info("Minggu bentrok (sales + target + minggu): {$groups->count()}");
        $this->info("Plan aktif di luar satu-per-minggu: {$extraRows}");
        $this->info("Di antaranya campuran harian + mingguan: {$mixed}");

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
