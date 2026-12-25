<?php

namespace App\Support;

use App\Models\PlanVisit;
use App\Models\Visit;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class PlanVisitMatcher
{
    /** @return Builder<PlanVisit> */
    public static function availablePlans(
        int $userId,
        string $visitableType,
        Carbon|string $visitDate,
        ?int $editingVisitId = null,
    ): Builder {
        return self::forVisitDate(self::availablePlansInWeek($userId, $visitableType, $visitDate, $editingVisitId), $visitDate);
    }

    /** @return Builder<PlanVisit> */
    private static function availablePlansInWeek(
        int $userId,
        string $visitableType,
        Carbon|string $visitDate,
        ?int $editingVisitId,
    ): Builder {
        $monday = Carbon::parse($visitDate)->startOfWeek(Carbon::MONDAY);
        $start = $monday->toDateString();
        $end = $monday->addWeek()->toDateString();
        $owner = ['user_id' => $userId, 'visitable_type' => $visitableType];
        $plans = PlanVisit::query()->where($owner)->notMerged()
            ->where('period_start', '>=', $start)->where('period_start', '<', $end);

        // Legacy duplicate plans and orphan PLANNED visits still consume the week.
        // When editing, the visit can keep the plan it already realizes.
        $realizedTargets = (clone $plans)->whereNotNull('realized_at')
            ->when($editingVisitId, fn (Builder $query) => $query->where(fn (Builder $other) => $other
                ->whereNull('realized_visit_id')->orWhere('realized_visit_id', '!=', $editingVisitId)))
            ->whereNotNull('visitable_id')
            ->select('visitable_id');
        $plannedTargets = Visit::query()->where($owner)
            ->where('tanggal_visit', '>=', $start)->where('tanggal_visit', '<', $end)
            ->where('tipe_visit', 'PLANNED')
            ->when($editingVisitId, fn (Builder $query) => $query->whereKeyNot($editingVisitId))
            ->whereNotNull('visitable_id')
            ->select('visitable_id');

        return $plans->where(fn (Builder $query) => $query
            ->whereNull('realized_at')
            ->when($editingVisitId, fn (Builder $own) => $own->orWhere('realized_visit_id', $editingVisitId)))
            ->whereNotIn('visitable_id', $realizedTargets)
            ->whereNotIn('visitable_id', $plannedTargets);
    }

    private static function forVisitDate(Builder $plans, Carbon|string $visitDate): Builder
    {
        $day = Carbon::parse($visitDate)->toDateString();

        return $plans->where(fn (Builder $query) => $query
            ->where(fn (Builder $daily) => $daily->where('schedule_scope', 'daily')->whereDate('period_start', $day))
            ->orWhere(fn (Builder $weekly) => $weekly->where('schedule_scope', 'weekly')
                ->whereDate('period_start', '<=', $day)->whereDate('period_end', '>=', $day)));
    }

    public static function hasMatchingRealizedPlan(Visit $visit): bool
    {
        return $visit->tanggal_visit && self::forVisitDate(
            PlanVisit::query()->where('realized_visit_id', $visit->id),
            $visit->tanggal_visit,
        )->exists();
    }

    public static function clearRealizations(Visit $visit): void
    {
        PlanVisit::query()->where('realized_visit_id', $visit->id)->get()
            ->each(fn (PlanVisit $plan) => $plan->clearRealization());
    }

    public static function shouldMarkPlanned(
        int $userId,
        string $visitableType,
        int $visitableId,
        Carbon|string $visitDate,
        ?int $editingVisitId = null,
    ): bool {
        return self::availablePlans($userId, $visitableType, $visitDate, $editingVisitId)
            ->where('visitable_id', $visitableId)
            ->exists();
    }

    public static function realizePlans(Visit $visit): bool
    {
        if (! $visit->user_id || ! $visit->visitable_id || ! $visit->tanggal_visit) {
            return false;
        }

        $plans = self::availablePlansInWeek($visit->user_id, $visit->visitable_type, $visit->tanggal_visit, $visit->id)
            ->where('visitable_id', $visit->visitable_id)
            ->unrealized();

        if (! self::forVisitDate(clone $plans, $visit->tanggal_visit)->exists()) {
            return false;
        }

        // Legacy siblings close together so the app's unrealized list reflects the match.
        $realizedAt = $visit->check_out_time ?? $visit->check_in_time ?? now();
        foreach ($plans->get() as $plan) {
            $plan->markAsRealized($visit, $realizedAt);
        }

        return true;
    }
}
