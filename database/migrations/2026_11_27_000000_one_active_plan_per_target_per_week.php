<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One active plan per sales, target and ISO week (Monday–Sunday), daily and
 * weekly plans together.
 *
 * - plan_week_start: virtual column, the Monday of period_start.
 * - active_plan_week_start: the same Monday, or NULL when the row is
 *   soft-deleted or grandfathered (legacy_week_duplicate). A unique index on
 *   (user_id, visitable_type, visitable_id, active_plan_week_start) makes the
 *   database refuse a second active plan in a week, also for two requests that
 *   pass the application check at the same moment. NULLs never collide, so
 *   soft-deleted rows do not block a new plan.
 * - legacy_week_duplicate: existing rows that already break the rule. Nothing
 *   is deleted: per week one row (realized first, then earliest) stays under
 *   the index, the others are flagged and stay active and visible. The weekly
 *   report counts unique dealers, so they do not change its numbers. Moving or
 *   restoring a flagged row clears the flag and applies the rule again.
 *   `php artisan plan-visits:week-conflicts` lists them.
 */
return new class extends Migration
{
    private const INDEX = 'plan_visits_one_active_plan_per_week_unique';

    public function up(): void
    {
        $weekStart = $this->weekStartExpression();

        Schema::table('plan_visits', function (Blueprint $table) {
            $table->boolean('legacy_week_duplicate')->default(false);
        });

        Schema::table('plan_visits', function (Blueprint $table) use ($weekStart) {
            $table->date('plan_week_start')->nullable()->virtualAs($weekStart);
        });

        Schema::table('plan_visits', function (Blueprint $table) use ($weekStart) {
            $table->date('active_plan_week_start')->nullable()->virtualAs(
                "case when deleted_at is null and legacy_week_duplicate = 0 then {$weekStart} end"
            );
        });

        $this->flagExistingConflicts();

        Schema::table('plan_visits', function (Blueprint $table) {
            $table->unique(['user_id', 'visitable_type', 'visitable_id', 'active_plan_week_start'], self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('plan_visits', function (Blueprint $table) {
            $table->dropUnique(self::INDEX);
        });

        Schema::table('plan_visits', function (Blueprint $table) {
            $table->dropColumn('active_plan_week_start');
        });

        Schema::table('plan_visits', function (Blueprint $table) {
            $table->dropColumn('plan_week_start');
        });

        Schema::table('plan_visits', function (Blueprint $table) {
            $table->dropColumn('legacy_week_duplicate');
        });
    }

    /** The Monday of period_start (ISO week), as a deterministic SQL expression. */
    private function weekStartExpression(): string
    {
        return match (Schema::getConnection()->getDriverName()) {
            'sqlite' => "date(period_start, 'weekday 0', '-6 days')",
            'mysql', 'mariadb' => 'date_sub(date(period_start), interval weekday(period_start) day)',
            default => throw new RuntimeException('plan_visits week columns support sqlite and mysql only.'),
        };
    }

    private function flagExistingConflicts(): void
    {
        $groups = DB::table('plan_visits')
            ->select('user_id', 'visitable_type', 'visitable_id', 'plan_week_start')
            ->whereNull('deleted_at')
            ->whereNotNull('plan_week_start')
            ->groupBy('user_id', 'visitable_type', 'visitable_id', 'plan_week_start')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $flagged = 0;

        foreach ($groups as $group) {
            $ids = DB::table('plan_visits')
                ->where('user_id', $group->user_id)
                ->where('visitable_type', $group->visitable_type)
                ->where('visitable_id', $group->visitable_id)
                ->where('plan_week_start', $group->plan_week_start)
                ->whereNull('deleted_at')
                // The realized plan keeps the week; then the earliest one.
                ->orderByRaw('CASE WHEN realized_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('period_start')
                ->orderBy('id')
                ->pluck('id');

            $duplicates = $ids->slice(1)->values();

            DB::table('plan_visits')->whereIn('id', $duplicates)->update(['legacy_week_duplicate' => true]);

            $flagged += $duplicates->count();
        }

        if ($groups->isNotEmpty()) {
            Log::warning('plan_visits: existing plans break one-plan-per-week; extra rows flagged legacy_week_duplicate', [
                'weeks' => $groups->count(),
                'flagged_rows' => $flagged,
            ]);
        }
    }
};
