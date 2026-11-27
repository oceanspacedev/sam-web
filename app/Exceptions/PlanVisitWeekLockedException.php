<?php

namespace App\Exceptions;

use App\Models\PlanVisit;
use App\Support\PlanVisitWeeklyCutoff;
use Carbon\Carbon;

/**
 * A plan of a week whose lock has passed stays in that week: moving it to
 * another week, target or sales would take it out of a final report. It can
 * still be deleted (it keeps counting for that week) and a new plan made.
 */
class PlanVisitWeekLockedException extends PlanVisitRuleException
{
    public const REASON = 'plan_week_locked';

    public PlanVisit $plan;

    public Carbon $lockedAt;

    public static function forPlan(PlanVisit $plan, Carbon $periodStart, Carbon $lockedAt): static
    {
        $exception = static::make(
            'Plan minggu '.static::weekLabel($periodStart).' sudah terkunci sejak '.PlanVisitWeeklyCutoff::label()
            .' dan tidak bisa dipindah ke minggu, outlet, atau sales lain. Hapus plan ini lalu buat plan baru.'
        );
        $exception->plan = $plan;
        $exception->lockedAt = $lockedAt;

        return $exception;
    }

    public function reason(): string
    {
        return self::REASON;
    }

    /**
     * @return array{reason: string, locked_at: string}
     */
    public function toApiData(): array
    {
        return [
            'reason' => self::REASON,
            'locked_at' => $this->lockedAt->toIso8601String(),
        ];
    }
}
