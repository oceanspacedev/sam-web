<?php

namespace App\Exceptions;

/**
 * Another write of the same sales held the per-sales row lock
 * (PlanVisitWriteLock) past the database lock wait timeout, or deadlocks
 * persisted after retries. Nothing was written; retrying is safe.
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
