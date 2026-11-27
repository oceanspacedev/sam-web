<?php

namespace App\Observers;

use App\Models\PlanVisit;
use App\Models\Visit;
use App\Support\PlanVisitMatcher;
use App\Support\PlanVisitWriteLock;
use Carbon\Carbon;

class VisitObserver
{
    /**
     * Handle the Visit "saving" event.
     * Calculate visit duration before saving.
     */
    public function saving(Visit $visit): void
    {
        $this->calculateDurasiVisit($visit);
    }

    /**
     * Runs under the sales' lock (Visit::save). The visit takes an open plan of
     * its week, or a PLANNED label is not backed and becomes EXTRACALL: two
     * requests that both validated PLANNED before the lock cannot both keep it.
     */
    public function created(Visit $visit): void
    {
        $this->markRelatedPlanVisit($visit, demoteWhenUnmatched: true);
    }

    public function updated(Visit $visit): void
    {
        // Moved to another user, target or day: the old plan link no longer fits.
        $moved = $visit->wasChanged(self::MATCH_KEY);
        if ($moved) {
            PlanVisit::query()
                ->where('realized_visit_id', $visit->id)
                ->get()
                ->each(function (PlanVisit $plan): void {
                    $plan->clearRealization();
                });
        }

        if (strtoupper((string) $visit->tipe_visit) !== 'PLANNED') {
            if ($visit->wasChanged('tipe_visit')) {
                PlanVisit::query()
                    ->where('realized_visit_id', $visit->id)
                    ->get()
                    ->each(function (PlanVisit $plan): void {
                        $plan->clearRealization();
                    });
            }

            return;
        }

        $this->markRelatedPlanVisit($visit, demoteWhenUnmatched: $moved);
    }

    private const MATCH_KEY = ['user_id', 'visitable_type', 'visitable_id', 'tanggal_visit'];

    /**
     * Deleting the visit cleared its plan link, and the week may have been
     * used by another visit since. A restored visit is matched again like a
     * new one: it takes an open plan of its week or, if none is left, a
     * PLANNED label becomes EXTRACALL, so a week never has two PLANNED visits.
     */
    public function restored(Visit $visit): void
    {
        $this->markRelatedPlanVisit($visit, demoteWhenUnmatched: true);
    }

    public function deleted(Visit $visit): void
    {
        PlanVisit::query()
            ->where('realized_visit_id', $visit->id)
            ->get()
            ->each(function (PlanVisit $plan): void {
                $plan->clearRealization();
            });
    }

    protected function markRelatedPlanVisit(Visit $visit, bool $demoteWhenUnmatched = false): void
    {
        // A visit realizes one plan period. Saving it again (check-out, an
        // edit) must not let it take a second plan, e.g. tomorrow's daily
        // plan through the ±1 day window.
        if (PlanVisitWriteLock::current(PlanVisit::query())->where('realized_visit_id', $visit->id)->exists()) {
            return;
        }

        $realizedPlans = PlanVisitMatcher::realizeMatchingPlans($visit);

        if ($realizedPlans->isEmpty()) {
            // A moved PLANNED visit with no plan at its new target/day is not planned.
            if ($demoteWhenUnmatched && strtoupper((string) $visit->tipe_visit) === 'PLANNED') {
                Visit::withoutEvents(fn () => $visit->forceFill(['tipe_visit' => 'EXTRACALL'])->save());
            }

            return;
        }

        if ($visit->tipe_visit !== 'PLANNED') {
            Visit::withoutEvents(function () use ($visit) {
                $visit->forceFill(['tipe_visit' => 'PLANNED'])->save();
            });
        }
    }

    /**
     * Calculate visit duration based on check-in and check-out times.
     */
    protected function calculateDurasiVisit(Visit $visit): void
    {
        if (! empty($visit->check_in_time) && ! empty($visit->check_out_time)) {
            try {
                $checkIn = Carbon::parse($visit->check_in_time);
                $checkOut = Carbon::parse($visit->check_out_time);

                $durationInMinutes = $checkIn->diffInMinutes($checkOut);

                $visit->durasi_visit = $durationInMinutes;
            } catch (\Exception $e) {
                $visit->durasi_visit = null;
            }
        } else {
            $visit->durasi_visit = null;
        }
    }
}
