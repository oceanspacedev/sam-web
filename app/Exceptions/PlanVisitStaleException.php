<?php

namespace App\Exceptions;

/**
 * The plan or visit being saved was changed (moved, re-targeted, re-assigned,
 * deleted or restored) by another request after this one loaded it. Saving
 * the old copy would validate one placement and persist another.
 */
class PlanVisitStaleException extends PlanVisitRuleException
{
    public const REASON = 'stale_record';

    public static function create(): static
    {
        return static::make('Data ini baru saja diubah di tempat lain. Muat ulang halaman lalu coba lagi.');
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
