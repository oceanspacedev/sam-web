<?php

namespace App\Exceptions;

use App\Models\PlanVisit;
use App\Models\Register;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A plan visit refused by a weekly rule. The message (under `period_start`) is
 * ready to show; API clients branch on reason() and read toApiData().
 */
abstract class PlanVisitRuleException extends ValidationException
{
    protected const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    protected const MONTHS = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    abstract public function reason(): string;

    /**
     * @return array<string, mixed> `reason` plus details about what blocked the plan
     */
    abstract public function toApiData(): array;

    protected static function make(string $message): static
    {
        return static::withMessages(['period_start' => $message]);
    }

    /** "Outlet ini" or "LEAD/NOO ini". */
    protected static function targetLabel(string $visitableType): string
    {
        return $visitableType === Register::class ? 'LEAD/NOO ini' : 'Outlet ini';
    }

    /** "Selasa 24 Nov" */
    protected static function dayLabel(Carbon $date): string
    {
        return self::DAYS[$date->dayOfWeekIso].' '.$date->day.' '.self::MONTHS[$date->month];
    }

    /** "23 – 29 Nov" or "30 Nov – 6 Des" for the ISO week of $date. */
    protected static function weekLabel(Carbon $date): string
    {
        $start = $date->copy()->startOfDay()->startOfWeek(Carbon::MONDAY);
        $end = $start->copy()->addDays(6);
        $startLabel = $start->month === $end->month ? (string) $start->day : $start->day.' '.self::MONTHS[$start->month];

        return $startLabel.' – '.$end->day.' '.self::MONTHS[$end->month];
    }

    /** "harian Selasa 24 Nov" or "mingguan 23 – 29 Nov". */
    public static function describe(PlanVisit $plan): string
    {
        $start = Carbon::parse($plan->period_start);

        return $plan->isWeekly() ? 'mingguan '.static::weekLabel($start) : 'harian '.static::dayLabel($start);
    }

    /**
     * @return array{id: int, schedule_scope: string, period_start: string, period_end: string|null}
     */
    protected static function planData(PlanVisit $plan): array
    {
        return [
            'id' => (int) $plan->id,
            'schedule_scope' => (string) $plan->schedule_scope,
            'period_start' => Carbon::parse($plan->period_start)->toDateString(),
            'period_end' => $plan->period_end ? Carbon::parse($plan->period_end)->toDateString() : null,
        ];
    }
}
