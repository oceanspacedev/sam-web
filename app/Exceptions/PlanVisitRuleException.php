<?php

namespace App\Exceptions;

use App\Models\PlanVisit;
use App\Models\Register;
use App\Models\Visit;
use App\Support\PlanVisitWeeklyCutoff;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A plan visit refused by a weekly rule. The message (under `period_start`) is
 * ready to show; API clients branch on reason() and read toApiData().
 */
final class PlanVisitRuleException extends ValidationException
{
    private const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    private const MONTHS = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    private array $apiData;

    public function reason(): string
    {
        return $this->apiData['reason'];
    }

    public function toApiData(): array
    {
        return $this->apiData;
    }

    private static function forReason(string $reason, string $message, array $details): self
    {
        $exception = self::withMessages(['period_start' => $message]);
        $exception->apiData = ['reason' => $reason, ...$details];

        return $exception;
    }

    public static function forExisting(PlanVisit $plan): self
    {
        $message = self::targetLabel((string) $plan->visitable_type)
            .' sudah punya plan di minggu ini ('.self::describe($plan).').';

        return self::forReason('plan_week_conflict', $message, ['existing_plan' => self::planData($plan)]);
    }

    public static function forVisit(Visit $visit): self
    {
        $date = Carbon::parse($visit->tanggal_visit);
        $message = self::targetLabel((string) $visit->visitable_type)
            .' sudah dikunjungi minggu ini ('.self::dayLabel($date).'), plan tidak bisa dibuat.';

        return self::forReason('visited_this_week', $message, [
            'visit' => ['id' => (int) $visit->id, 'tanggal_visit' => $date->toDateString()],
        ]);
    }

    public static function forLockedWeek(Carbon $periodStart): self
    {
        $message = 'Plan minggu '.self::weekLabel($periodStart).' sudah terkunci sejak '.PlanVisitWeeklyCutoff::label()
            .' dan tidak bisa dipindah ke minggu, outlet, atau sales lain. Hapus plan ini lalu buat plan baru.';

        return self::forReason('plan_week_locked', $message, [
            'locked_at' => PlanVisitWeeklyCutoff::lockAt($periodStart)->toIso8601String(),
        ]);
    }

    /** "Outlet ini" or "LEAD/NOO ini". */
    private static function targetLabel(string $visitableType): string
    {
        return $visitableType === Register::class ? 'LEAD/NOO ini' : 'Outlet ini';
    }

    /** "Selasa 24 Nov" */
    private static function dayLabel(Carbon $date): string
    {
        return self::DAYS[$date->dayOfWeekIso].' '.$date->day.' '.self::MONTHS[$date->month];
    }

    /** "23 – 29 Nov" or "30 Nov – 6 Des" for the ISO week of $date. */
    private static function weekLabel(Carbon $date): string
    {
        $start = $date->copy()->startOfDay()->startOfWeek(Carbon::MONDAY);
        $end = $start->copy()->addDays(6);
        $startLabel = $start->month === $end->month ? (string) $start->day : $start->day.' '.self::MONTHS[$start->month];

        return $startLabel.' – '.$end->day.' '.self::MONTHS[$end->month];
    }

    /** "harian Selasa 24 Nov" or "mingguan 23 – 29 Nov". */
    private static function describe(PlanVisit $plan): string
    {
        $start = Carbon::parse($plan->period_start);

        return $plan->isWeekly() ? 'mingguan '.self::weekLabel($start) : 'harian '.self::dayLabel($start);
    }

    /**
     * @return array{id: int, schedule_scope: string, period_start: string, period_end: string|null}
     */
    private static function planData(PlanVisit $plan): array
    {
        return [
            'id' => (int) $plan->id,
            'schedule_scope' => (string) $plan->schedule_scope,
            'period_start' => Carbon::parse($plan->period_start)->toDateString(),
            'period_end' => $plan->period_end ? Carbon::parse($plan->period_end)->toDateString() : null,
        ];
    }
}
