<?php

namespace App\Observers;

use App\Models\PlanVisit;
use App\Models\Visit;
use App\Support\PlanVisitMatcher;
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

    public function created(Visit $visit): void
    {
        $this->matchPlan($visit);
    }

    public function updated(Visit $visit): void
    {
        $dateChanged = $visit->wasChanged('tanggal_visit');
        $targetChanged = $visit->wasChanged(['user_id', 'visitable_type', 'visitable_id']);
        $placementChanged = $dateChanged || $targetChanged;

        if ($targetChanged || ($dateChanged && ! PlanVisitMatcher::hasMatchingRealizedPlan($visit))) {
            $this->deleted($visit);
        }

        if ($placementChanged || $visit->wasChanged('tipe_visit')) {
            $this->matchPlan($visit);
        } elseif ($visit->tipe_visit === 'PLANNED') {
            // Allow a legacy PLANNED visit to pick up its plan on save.
            $this->matchPlan($visit, preserveUnmatched: true);
        }
    }

    /** A visit that was deleted and reported again already has its replacement: a store counts once a day. */
    public function restoring(Visit $visit): bool
    {
        return ! $visit->hasTwin();
    }

    public function restored(Visit $visit): void
    {
        $this->matchPlan($visit);
    }

    public function deleted(Visit $visit): void
    {
        PlanVisitMatcher::clearRealizations($visit);
    }

    private function matchPlan(Visit $visit, bool $preserveUnmatched = false): void
    {
        $hasPlan = PlanVisit::query()->where('realized_visit_id', $visit->id)->exists()
            || PlanVisitMatcher::realizePlans($visit);

        $type = $hasPlan ? 'PLANNED' : 'EXTRACALL';

        if ($visit->tipe_visit !== $type && ($hasPlan || ! $preserveUnmatched)) {
            $visit->forceFill(['tipe_visit' => $type])->saveQuietly();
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
