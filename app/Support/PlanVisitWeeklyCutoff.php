<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * The weekly plan deadline (config plan_visit.upload_cutoff, default Wednesday 17:00).
 *
 * A week can still be planned until its cut-off; after it, the earliest week is
 * next week. The Excel import and the mobile app follow the same rule, so a plan
 * made late is refused the same way wherever it comes from.
 */
class PlanVisitWeeklyCutoff
{
    public const DAY_OFFSETS = [
        'monday' => 0,
        'senin' => 0,
        'tuesday' => 1,
        'selasa' => 1,
        'wednesday' => 2,
        'rabu' => 2,
        'thursday' => 3,
        'kamis' => 3,
        'friday' => 4,
        'jumat' => 4,
        'jum\'at' => 4,
        'saturday' => 5,
        'sabtu' => 5,
        'sunday' => 6,
        'minggu' => 6,
    ];

    public const DAY_LABELS = [
        0 => 'Senin',
        1 => 'Selasa',
        2 => 'Rabu',
        3 => 'Kamis',
        4 => 'Jumat',
        5 => 'Sabtu',
        6 => 'Minggu',
    ];

    /** The cut-off moment of the week that contains $referenceDate. */
    public static function cutoffFor(Carbon $referenceDate): Carbon
    {
        [$hour, $minute] = self::clock();

        return $referenceDate
            ->copy()
            ->startOfWeek(Carbon::MONDAY)
            ->addDays(self::dayOffset())
            ->setTime($hour, $minute);
    }

    /**
     * The lock moment of the week that contains $date: the same cut-off. For a
     * week whose lock has passed, the report counts the plans active then.
     */
    public static function lockAt(Carbon $date): Carbon
    {
        return self::cutoffFor($date->copy()->startOfDay());
    }

    /** Whether the week that contains $date is locked at $now (strictly after its cut-off). */
    public static function isLocked(Carbon $date, ?Carbon $now = null): bool
    {
        return ($now ?? Carbon::now())->gt(self::lockAt($date));
    }

    /** Monday of the earliest week that can still be planned at $now. */
    public static function earliestWeekStart(Carbon $now): Carbon
    {
        $monday = $now->copy()->startOfDay()->startOfWeek(Carbon::MONDAY);

        return $now->gt(self::cutoffFor($now)) ? $monday->addWeek() : $monday;
    }

    /** Whether the week that contains $date can still be planned at $now. */
    public static function allowsWeek(Carbon $date, Carbon $now): bool
    {
        return $date->copy()->startOfWeek(Carbon::MONDAY)->gte(self::earliestWeekStart($now));
    }

    /** "Rabu 17.00" */
    public static function label(): string
    {
        [$hour, $minute] = self::clock();

        return self::DAY_LABELS[self::dayOffset()].' '.sprintf('%02d.%02d', $hour, $minute);
    }

    public static function dayOffset(): int
    {
        $day = strtolower(trim((string) config('plan_visit.upload_cutoff.day', 'wednesday')));

        if (array_key_exists($day, self::DAY_OFFSETS)) {
            return self::DAY_OFFSETS[$day];
        }

        if (is_numeric($day)) {
            $offset = (int) $day;

            if ($offset >= 0 && $offset <= 6) {
                return $offset;
            }
        }

        return self::DAY_OFFSETS['wednesday'];
    }

    /**
     * @return array{0:int,1:int}
     */
    public static function clock(): array
    {
        $time = trim((string) config('plan_visit.upload_cutoff.time', '17:00'));

        if (! preg_match('/^(\d{1,2})(?::|\.)(\d{2})$/', $time, $matches)) {
            return [17, 0];
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];

        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            return [17, 0];
        }

        return [$hour, $minute];
    }
}
