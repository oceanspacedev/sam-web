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
        $monday = Carbon::parse($visitDate)->startOfWeek(Carbon::MONDAY);
        $start = $monday->toDateString();
        $end = $monday->addWeek()->toDateString();
        $owner = ['user_id' => $userId, 'visitable_type' => $visitableType];
        $plans = PlanVisit::query()->where($owner)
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

        $plans = self::availablePlans($visit->user_id, $visit->visitable_type, $visit->tanggal_visit, $visit->id)
            ->where('visitable_id', $visit->visitable_id)
            ->unrealized()
            ->get();

        // Legacy siblings close together so the app's unrealized list reflects the match.
        $realizedAt = $visit->check_out_time ?? $visit->check_in_time ?? now();
        foreach ($plans as $plan) {
            $plan->markAsRealized($visit, $realizedAt);
        }

        return $plans->isNotEmpty();
    }
}
