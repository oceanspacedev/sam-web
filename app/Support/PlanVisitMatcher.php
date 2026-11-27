<?php

namespace App\Support;

use App\Models\PlanVisit;
use App\Models\Visit;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PlanVisitMatcher
{
    /**
     * Unrealized plans that cover the visit date.
     *
     * Weekly matches only the period that contains the visit date (Mon–Sun).
     * Daily still allows a ±1 day window, but only inside the visit's ISO
     * week: a Monday visit never realizes Sunday's plan of the week before,
     * nor a Sunday visit next Monday's plan. In-period rows are preferred.
     *
     * @return Collection<int, PlanVisit>
     */
    public static function unrealizedPlansForVisit(
        int $userId,
        string $visitableType,
        int $visitableId,
        Carbon|string $visitDate,
    ): Collection {
        $visitDate = Carbon::parse($visitDate)->startOfDay();
        $visitDateString = $visitDate->toDateString();
        $yesterday = $visitDate->copy()->subDay()->toDateString();
        $tomorrow = $visitDate->copy()->addDay()->toDateString();
        $weekStart = $visitDate->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekEnd = $visitDate->copy()->startOfWeek(Carbon::MONDAY)->addDays(6)->toDateString();

        return PlanVisitWriteLock::current(PlanVisit::query())
            ->where('user_id', $userId)
            ->where('visitable_type', $visitableType)
            ->where('visitable_id', $visitableId)
            ->unrealized()
            ->where(function (Builder $query) use ($visitDateString, $yesterday, $tomorrow, $weekStart, $weekEnd): void {
                $query->where(function (Builder $weekly) use ($visitDateString): void {
                    $weekly
                        ->where('schedule_scope', 'weekly')
                        ->whereDate('period_start', '<=', $visitDateString)
                        ->whereDate('period_end', '>=', $visitDateString);
                })->orWhere(function (Builder $daily) use ($visitDateString, $yesterday, $tomorrow, $weekStart, $weekEnd): void {
                    $daily
                        ->where('schedule_scope', 'daily')
                        ->whereDate('period_start', '>=', $weekStart)
                        ->whereDate('period_start', '<=', $weekEnd)
                        ->where(function (Builder $q) use ($visitDateString, $yesterday, $tomorrow): void {
                            $q->whereDate('period_start', $visitDateString)
                                ->orWhereDate('period_start', $yesterday)
                                ->orWhereDate('period_start', $tomorrow);
                        });
                });
            })
            ->orderByRaw(
                'case when date(period_start) <= ? and date(coalesce(period_end, period_start)) >= ? then 0 else 1 end',
                [$visitDateString, $visitDateString]
            )
            ->orderByDesc('schedule_scope')
            ->orderBy('period_start')
            ->orderBy('id')
            ->get();
    }

    /**
     * Whether check-in should be typed as PLANNED for this target/date.
     *
     * Rejects when the weekly/daily period is already consumed by a realized sibling
     * plan or an existing PLANNED visit in that period. `$ignoreVisitId` is the
     * visit being edited, which must not count against itself.
     */
    public static function shouldMarkPlanned(
        int $userId,
        string $visitableType,
        int $visitableId,
        Carbon|string $visitDate,
        ?int $ignoreVisitId = null,
    ): bool {
        $candidates = static::unrealizedPlansForVisit($userId, $visitableType, $visitableId, $visitDate);

        if ($candidates->isEmpty()) {
            return false;
        }

        $visitDate = Carbon::parse($visitDate)->startOfDay();

        foreach ($candidates as $candidate) {
            if (static::periodAlreadyConsumed($candidate, $visitDate, $ignoreVisitId)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Realize the matched plan and any duplicate rows for the same period key.
     *
     * @return Collection<int, PlanVisit>
     */
    public static function realizeMatchingPlans(Visit $visit, ?Carbon $realizedAt = null): Collection
    {
        if (! $visit->user_id || ! $visit->visitable_id || ! $visit->tanggal_visit) {
            return collect();
        }

        $candidates = static::unrealizedPlansForVisit(
            (int) $visit->user_id,
            (string) $visit->visitable_type,
            (int) $visit->visitable_id,
            $visit->tanggal_visit,
        )->filter(fn (PlanVisit $plan) => ! static::periodAlreadyConsumed($plan, Carbon::parse($visit->tanggal_visit), (int) $visit->id));

        if ($candidates->isEmpty()) {
            return collect();
        }

        $primary = $candidates->first();
        $realizedAt ??= $visit->check_out_time
            ? Carbon::parse($visit->check_out_time)
            : ($visit->check_in_time ? Carbon::parse($visit->check_in_time) : now());

        $periodKeyPlans = PlanVisitWriteLock::current(PlanVisit::query())
            ->where('user_id', $primary->user_id)
            ->where('visitable_type', $primary->visitable_type)
            ->where('visitable_id', $primary->visitable_id)
            ->where('schedule_scope', $primary->schedule_scope)
            ->whereDate('period_start', Carbon::parse($primary->period_start)->toDateString())
            ->unrealized()
            ->orderBy('id')
            ->get();

        foreach ($periodKeyPlans as $plan) {
            $plan->markAsRealized($visit, $realizedAt);
        }

        return $periodKeyPlans;
    }

    /**
     * Whether the target's ISO week (Mon–Sun) of the plan is already used:
     * one PLANNED visit per sales, target and week. It is used when any plan
     * of the target in that week (daily or weekly, including a grandfathered
     * duplicate) is realized, or another visit in the week is already PLANNED.
     * Only `$ignoreVisitId` (the visit being matched) is left out, so a second
     * visit in the week is EXTRACALL.
     */
    public static function periodAlreadyConsumed(PlanVisit $plan, Carbon $visitDate, ?int $ignoreVisitId = null): bool
    {
        $weekStart = Carbon::parse($plan->period_start)->startOfDay()->startOfWeek(Carbon::MONDAY);
        $weekStartString = $weekStart->toDateString();
        $weekEndString = $weekStart->copy()->addDays(6)->toDateString();

        $realizedInWeek = PlanVisitWriteLock::current(PlanVisit::query())
            ->where('user_id', $plan->user_id)
            ->where('visitable_type', $plan->visitable_type)
            ->where('visitable_id', $plan->visitable_id)
            ->whereDate('period_start', '>=', $weekStartString)
            ->whereDate('period_start', '<=', $weekEndString)
            ->whereNotNull('realized_at')
            ->when($ignoreVisitId, fn (Builder $query) => $query->where(function (Builder $other) use ($ignoreVisitId): void {
                $other->whereNull('realized_visit_id')->orWhere('realized_visit_id', '!=', $ignoreVisitId);
            }))
            ->exists();

        if ($realizedInWeek) {
            return true;
        }

        return PlanVisitWriteLock::current(Visit::query())
            ->where('user_id', $plan->user_id)
            ->where('visitable_type', $plan->visitable_type)
            ->where('visitable_id', $plan->visitable_id)
            ->where('tipe_visit', 'PLANNED')
            ->whereDate('tanggal_visit', '>=', $weekStartString)
            ->whereDate('tanggal_visit', '<=', $weekEndString)
            ->when($ignoreVisitId, fn (Builder $query) => $query->whereKeyNot($ignoreVisitId))
            ->exists();
    }
}
