<?php

namespace App\Exceptions;

use App\Models\Visit;
use Carbon\Carbon;

/**
 * No plan for a target the sales already visited in that ISO week: a plan made
 * after the fact would turn an extracall into a planned visit.
 */
class PlanVisitAlreadyVisitedException extends PlanVisitRuleException
{
    public const REASON = 'visited_this_week';

    public Visit $visit;

    public static function forVisit(Visit $visit): static
    {
        $exception = static::make(static::messageFor($visit));
        $exception->visit = $visit;

        return $exception;
    }

    /** "Outlet ini sudah dikunjungi minggu ini (Senin 24 Nov), plan tidak bisa dibuat." */
    public static function messageFor(Visit $visit): string
    {
        return static::targetLabel((string) $visit->visitable_type).' sudah dikunjungi minggu ini ('
            .static::dayLabel(Carbon::parse($visit->tanggal_visit)).'), plan tidak bisa dibuat.';
    }

    public function reason(): string
    {
        return self::REASON;
    }

    /**
     * @return array{reason: string, visit: array{id: int, tanggal_visit: string}}
     */
    public function toApiData(): array
    {
        return [
            'reason' => self::REASON,
            'visit' => [
                'id' => (int) $this->visit->id,
                'tanggal_visit' => Carbon::parse($this->visit->tanggal_visit)->toDateString(),
            ],
        ];
    }
}
