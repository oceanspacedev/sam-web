<?php

namespace App\Observers;

use App\Exceptions\PlanVisitRuleException;
use App\Models\PlanVisit;
use App\Models\Visit;
use App\Support\PlanVisitMatcher;
use App\Support\PlanVisitWeeklyCutoff;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class PlanVisitObserver
{
    /**
     * Handle the PlanVisit "creating" event.
     */
    public function creating(PlanVisit $plan): void
    {
        if (! $plan->schedule_scope) {
            $plan->fill(PlanVisit::schedulePayload($plan->tanggal_visit ?? now(), 'daily'));
        }

        // Paths that do not set it (admin edits, console fixes) still record who acted.
        if ($plan->created_by === null && Auth::id() !== null) {
            $plan->created_by = Auth::id();
        }

        $this->assertPlacementAllowed($plan, checkVisits: true);

        // The activation time the locked report counts by (see activationTime()).
        if ($plan->isWeekly() && ! $plan->isDirty('created_at')) {
            $plan->created_at = $this->activationTime($plan);
        }

        $this->assertUniquePeriodKey($plan);
    }

    /**
     * Records who soft-deleted the plan (from the app, the admin table or a bulk action).
     */
    public function deleted(PlanVisit $plan): void
    {
        if ($plan->isForceDeleting() || Auth::id() === null) {
            return;
        }

        PlanVisit::withoutEvents(fn () => $plan->forceFill(['deleted_by' => Auth::id()])->saveQuietly());
    }

    /**
     * Handle the PlanVisit "updating" event.
     */
    public function updating(PlanVisit $plan): void
    {
        if ($plan->isDirty('tanggal_visit') || $plan->isDirty('schedule_scope')) {
            $plan->fill(PlanVisit::schedulePayload($plan->tanggal_visit ?? now(), $plan->schedule_scope ?? 'daily'));
        }

        $restoring = $plan->isDirty('deleted_at') && $plan->deleted_at === null;
        $changesWeek = $this->changesWeek($plan);

        $wasWeekly = $plan->getOriginal('schedule_scope') === 'weekly';

        // A weekly plan stays in its locked snapshot even when later deleted.
        if ($wasWeekly && ($changesWeek || ! $plan->isWeekly()) && $plan->getOriginal('period_start')) {
            $previousStart = Carbon::parse($plan->getOriginal('period_start'));

            if (PlanVisitWeeklyCutoff::isLocked($previousStart)) {
                throw PlanVisitRuleException::forLockedWeek($previousStart);
            }
        }

        // One active plan per target per ISO week: checked whenever a plan
        // lands in a week (moved, re-targeted, re-assigned or restored).
        if ($restoring || $plan->isDirty(self::PERIOD_KEY)) {
            $this->assertPlacementAllowed($plan, checkVisits: $restoring || $changesWeek);
        }

        // created_at is the activation time the locked report counts by.
        if ($plan->isWeekly() && $restoring && $wasWeekly) {
            $deletedAt = $plan->getOriginal('deleted_at');
            $activeAtLock = $deletedAt && $plan->period_start
                && Carbon::parse($deletedAt)->gte(PlanVisitWeeklyCutoff::lockAt(Carbon::parse($plan->period_start)));

            // Deleted at or after the lock: it was active then and still counts;
            // otherwise it becomes active now.
            if (! $activeAtLock) {
                $plan->created_at = $this->activationTime($plan);
            }
        } elseif ($plan->isWeekly() && ($changesWeek || ! $wasWeekly)) {
            $plan->created_at = $this->activationTime($plan);
        }

        if ($plan->isDirty(self::PERIOD_KEY)) {
            $this->assertUniquePeriodKey($plan);

            // A realization belongs to the old user/target/period. Keeping it
            // would mark the new period done and reopen the old one.
            if ($plan->realized_visit_id || $plan->realized_at) {
                $plan->realized_visit_id = null;
                $plan->realized_at = null;
            }
        }
    }

    /**
     * The visit that realized the plan before it moved is matched again:
     * it takes another open plan of its period, or stops being PLANNED.
     */
    public function updated(PlanVisit $plan): void
    {
        $previousVisitId = $plan->getOriginal('realized_visit_id');

        if (! $previousVisitId || $plan->realized_visit_id || ! $plan->wasChanged(self::PERIOD_KEY)) {
            return;
        }

        $visit = Visit::query()->find($previousVisitId);

        if (! $visit || strtoupper((string) $visit->tipe_visit) !== 'PLANNED') {
            return;
        }

        // A legacy sibling can keep the visit PLANNED if it covers the date.
        if (PlanVisitMatcher::hasMatchingRealizedPlan($visit)) {
            return;
        }

        PlanVisitMatcher::clearRealizations($visit);

        if (PlanVisitMatcher::realizePlans($visit)) {
            return;
        }

        Visit::withoutEvents(fn () => $visit->forceFill(['tipe_visit' => 'EXTRACALL'])->save());
    }

    private const PERIOD_KEY = ['user_id', 'visitable_type', 'visitable_id', 'schedule_scope', 'period_start'];

    private function assertPlacementAllowed(PlanVisit $plan, bool $checkVisits): void
    {
        if ($plan->trashed() || ! $plan->user_id || ! $plan->visitable_type || ! $plan->visitable_id || ! $plan->period_start) {
            return;
        }

        $monday = $plan->period_start->copy()->startOfWeek(Carbon::MONDAY);
        $sunday = $monday->copy()->addDays(6);
        $target = [
            'user_id' => $plan->user_id,
            'visitable_type' => $plan->visitable_type,
            'visitable_id' => $plan->visitable_id,
        ];

        $existing = PlanVisit::query()->where($target)
            ->whereDate('period_start', '>=', $monday->toDateString())
            ->whereDate('period_start', '<=', $sunday->toDateString())
            ->when($plan->exists, fn (Builder $query) => $query->whereKeyNot($plan->id))
            ->orderByRaw('case when realized_at is null then 1 else 0 end')
            ->orderBy('period_start')
            ->orderBy('id')
            ->first();

        if ($existing) {
            throw PlanVisitRuleException::forExisting($existing);
        }

        if (! $checkVisits) {
            return;
        }

        $visit = Visit::query()->where($target)
            ->whereDate('tanggal_visit', '>=', $monday->toDateString())
            ->whereDate('tanggal_visit', '<=', $sunday->toDateString())
            ->orderBy('tanggal_visit')
            ->orderBy('id')
            ->first();

        if ($visit) {
            throw PlanVisitRuleException::forVisit($visit);
        }
    }

    private function activationTime(PlanVisit $plan): Carbon
    {
        $now = $plan->freshTimestamp();
        $lock = PlanVisitWeeklyCutoff::lockAt($plan->period_start ?? $now);

        // Timestamps store whole seconds. Preserve a post-cutoff activation
        // within the cutoff second as late even after the fractional part is lost.
        return $now->gt($lock) && $now->isSameSecond($lock) ? $lock->addSecond() : $now;
    }

    /** Whether the plan moves to another (sales, target, ISO week). */
    protected function changesWeek(PlanVisit $plan): bool
    {
        if (! $plan->exists || ! $plan->isDirty(self::PERIOD_KEY)) {
            return false;
        }

        $week = fn ($date): ?string => $date ? Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString() : null;

        return (int) $plan->getOriginal('user_id') !== (int) $plan->user_id
            || (string) $plan->getOriginal('visitable_type') !== (string) $plan->visitable_type
            || (int) $plan->getOriginal('visitable_id') !== (int) $plan->visitable_id
            || $week($plan->getOriginal('period_start')) !== $week($plan->period_start);
    }

    protected function assertUniquePeriodKey(PlanVisit $plan): void
    {
        if (! $plan->user_id || ! $plan->visitable_type || ! $plan->visitable_id || ! $plan->schedule_scope || ! $plan->period_start) {
            return;
        }

        if (! PlanVisit::periodKeyExists(
            (int) $plan->user_id,
            (string) $plan->visitable_type,
            (int) $plan->visitable_id,
            (string) $plan->schedule_scope,
            $plan->period_start,
            $plan->exists ? (int) $plan->id : null,
        )) {
            return;
        }

        throw ValidationException::withMessages([
            'period_start' => 'Plan visit untuk target, scope, dan periode ini sudah ada.',
        ]);
    }
}
