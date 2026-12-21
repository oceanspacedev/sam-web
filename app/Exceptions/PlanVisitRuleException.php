<?php

namespace App\Exceptions;

use App\Models\PlanVisit;
use App\Models\Register;
use App\Models\Visit;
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
        $name = self::targetName($plan);
        if ($plan->realized_at || $plan->realized_visit_id) {
            $visit = $plan->realizedVisit;
            $date = Carbon::parse($visit?->tanggal_visit ?? $plan->realized_at ?? $plan->period_start);

            return self::visited($name, $date, $visit?->id);
        }

        $date = Carbon::parse($plan->period_start);
        $message = $plan->isWeekly()
            ? "{$name} sudah punya plan mingguan ".self::weekLabel($date).'.'
            : "{$name} sudah punya plan ".self::dayLabel($date).'. 1 outlet hanya 1 plan per minggu'
                .($plan->canBeDeletedFromApp() ? ' — hapus plan itu dulu kalau mau ganti hari.' : '.');

        return self::forReason('plan_week_conflict', $message, ['existing_plan' => self::planData($plan)]);
    }

    /** The outlet, or every point of it, is closed. */
    public static function noVisitablePoint(PlanVisit $plan): self
    {
        return self::forReason(
            'no_visitable_point',
            self::targetName($plan).' sedang tutup atau tidak punya gerai aktif, jadi tidak dapat direncanakan.',
            [],
        );
    }

    /** The register became, or was matched to, a customer, or was rejected. */
    public static function prospectUnavailable(string $message): self
    {
        return self::forReason('prospect_unavailable', $message, []);
    }

    public static function forVisit(Visit $visit): self
    {
        return self::visited(self::targetName($visit), Carbon::parse($visit->tanggal_visit), $visit->id);
    }

    private static function visited(string $name, Carbon $date, ?int $visitId): self
    {
        return self::forReason('visited_this_week',
            "{$name} sudah dikunjungi ".self::dayLabel($date).'. Plan untuk outlet ini bisa dibuat mulai minggu depan.',
            ['visit' => [
                'id' => $visitId,
                'tanggal_visit' => $date->toDateString(),
                'date_label' => self::dayLabel($date),
            ]],
        );
    }

    private static function targetName(PlanVisit|Visit $record): string
    {
        $name = preg_replace('/\s+/', ' ', trim((string) $record->visitable?->nama_outlet));

        return $name ?: ($record->visitable_type === Register::class ? 'LEAD/NOO ini' : 'Outlet ini');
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

    /** @return array{id: int, schedule_scope: string, period_start: string, period_end: string|null, date_label: string} */
    private static function planData(PlanVisit $plan): array
    {
        return [
            'id' => (int) $plan->id,
            'schedule_scope' => (string) $plan->schedule_scope,
            'period_start' => Carbon::parse($plan->period_start)->toDateString(),
            'period_end' => $plan->period_end ? Carbon::parse($plan->period_end)->toDateString() : null,
            'date_label' => $plan->isWeekly() ? self::weekLabel($plan->period_start) : self::dayLabel($plan->period_start),
        ];
    }
}
