<?php

namespace App\Exceptions;

use App\Models\PlanVisit;

/**
 * A sales may hold one active plan per target per ISO week (Mon–Sun): one
 * weekly plan or one daily plan. Raised when another active plan holds the week.
 */
class PlanVisitWeekConflictException extends PlanVisitRuleException
{
    public const REASON = 'plan_week_conflict';

    public PlanVisit $existingPlan;

    public static function forExisting(PlanVisit $existing): static
    {
        $exception = static::make(static::messageFor($existing));
        $exception->existingPlan = $existing;

        return $exception;
    }

    /** "Outlet ini sudah punya plan di minggu ini (harian Selasa 25 Nov)." */
    public static function messageFor(PlanVisit $existing): string
    {
        return static::targetLabel((string) $existing->visitable_type).' sudah punya plan di minggu ini ('.static::describe($existing).').';
    }

    public function reason(): string
    {
        return self::REASON;
    }

    /**
     * @return array{reason: string, existing_plan: array{id: int, schedule_scope: string, period_start: string, period_end: string|null}}
     */
    public function toApiData(): array
    {
        return [
            'reason' => self::REASON,
            'existing_plan' => static::planData($this->existingPlan),
        ];
    }
}
