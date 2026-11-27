<?php

namespace App\Exceptions;

/**
 * Another plan write of the same sales still holds the per-sales lock
 * (PlanVisitWriteLock) after the wait time.
 */
class PlanVisitBusyException extends PlanVisitRuleException
{
    public const REASON = 'plan_busy';

    public static function create(): static
    {
        return static::make('Plan visit lain untuk sales ini masih diproses. Coba lagi sebentar.');
    }

    public function reason(): string
    {
        return self::REASON;
    }

    /**
     * @return array{reason: string}
     */
    public function toApiData(): array
    {
        return ['reason' => self::REASON];
    }
}
