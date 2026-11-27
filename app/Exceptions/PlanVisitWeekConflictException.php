<?php

namespace App\Exceptions;

use App\Models\PlanVisit;
use App\Models\Register;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A sales may hold one active plan per target per ISO week (Mon–Sun): one
 * weekly plan or one daily plan. Raised when another active plan holds the week.
 */
class PlanVisitWeekConflictException extends ValidationException
{
    public const REASON = 'plan_week_conflict';

    private const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    private const MONTHS = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    public PlanVisit $existingPlan;

    public static function forExisting(PlanVisit $existing): static
    {
        $exception = static::withMessages(['period_start' => static::messageFor($existing)]);
        $exception->existingPlan = $existing;

        return $exception;
    }

    /** "Outlet ini sudah punya plan di minggu ini (harian Selasa 25 Nov)." */
    public static function messageFor(PlanVisit $existing): string
    {
        $target = $existing->visitable_type === Register::class ? 'LEAD/NOO ini' : 'Outlet ini';

        return "{$target} sudah punya plan di minggu ini (".static::describe($existing).').';
    }

    /** "harian Selasa 25 Nov" or "mingguan 24 – 30 Nov". */
    public static function describe(PlanVisit $plan): string
    {
        $start = Carbon::parse($plan->period_start);

        if ($plan->isWeekly()) {
            $end = $start->copy()->startOfWeek(Carbon::MONDAY)->addDays(6);
            $startLabel = $start->month === $end->month
                ? (string) $start->day
                : $start->day.' '.self::MONTHS[$start->month];

            return 'mingguan '.$startLabel.' – '.$end->day.' '.self::MONTHS[$end->month];
        }

        return 'harian '.self::DAYS[$start->dayOfWeekIso].' '.$start->day.' '.self::MONTHS[$start->month];
    }

    /**
     * What API clients receive about the plan that holds the week.
     *
     * @return array{reason: string, existing_plan: array{id: int, schedule_scope: string, period_start: string, period_end: string|null}}
     */
    public function toApiData(): array
    {
        return [
            'reason' => self::REASON,
            'existing_plan' => [
                'id' => (int) $this->existingPlan->id,
                'schedule_scope' => (string) $this->existingPlan->schedule_scope,
                'period_start' => Carbon::parse($this->existingPlan->period_start)->toDateString(),
                'period_end' => $this->existingPlan->period_end
                    ? Carbon::parse($this->existingPlan->period_end)->toDateString()
                    : null,
            ],
        ];
    }
}
