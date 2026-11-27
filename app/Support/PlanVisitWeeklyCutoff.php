<?php

namespace App\Support;

use App\Services\SystemSettingResolver;
use Carbon\Carbon;

/**
 * The weekly plan deadline (Settings > System Settings "Batas plan mingguan",
 * per sales like H+N; default Wednesday 17:00).
 *
 * Only a deadline for creating weekly plans: the report does not use it. A
 * week can still be planned until its cut-off; after it, the earliest week is
 * next week. The Excel import and the mobile app follow the same rule, so a plan
 * made late is refused the same way wherever it comes from.
 */
class PlanVisitWeeklyCutoff
{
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
    public static function cutoffFor(Carbon $referenceDate, ?PlanVisitSettings $settings = null): Carbon
    {
        $settings = self::settings($settings);

        return $referenceDate
            ->copy()
            ->startOfWeek(Carbon::MONDAY)
            ->addDays($settings->cutoffDay)
            ->setTime($settings->cutoffHour, $settings->cutoffMinute);
    }

    /** Monday of the earliest week that can still be planned at $now. */
    public static function earliestWeekStart(Carbon $now, ?PlanVisitSettings $settings = null): Carbon
    {
        $monday = $now->copy()->startOfDay()->startOfWeek(Carbon::MONDAY);

        return $now->gt(self::cutoffFor($now, $settings)) ? $monday->addWeek() : $monday;
    }

    /** Whether the week that contains $date can still be planned at $now. */
    public static function allowsWeek(Carbon $date, Carbon $now, ?PlanVisitSettings $settings = null): bool
    {
        return $date->copy()->startOfWeek(Carbon::MONDAY)->gte(self::earliestWeekStart($now, $settings));
    }

    /** "Rabu 17.00" */
    public static function label(?PlanVisitSettings $settings = null): string
    {
        $settings = self::settings($settings);

        return self::DAY_LABELS[$settings->cutoffDay].' '.sprintf('%02d.%02d', $settings->cutoffHour, $settings->cutoffMinute);
    }

    /** The rules of one sales; without them, the Global level (Settings > System Settings). */
    private static function settings(?PlanVisitSettings $settings): PlanVisitSettings
    {
        return $settings ?? app(SystemSettingResolver::class)->planVisitSettingsGlobal();
    }
}
