<?php

namespace App\Support;

use App\Models\SystemSetting;

/**
 * The weekly plan creation deadline and Plan Visit report rules that apply to
 * one sales (or to the viewer of a team summary), resolved from Settings > System
 * Settings per level like H+N. See SystemSettingResolver::planVisitSettingsForUser().
 *
 * Not configurable on purpose: one plan per outlet per sales per week, no plan
 * for an outlet already visited that week, and the PLANNED/EXTRACALL matching.
 */
final class PlanVisitSettings
{
    /** The status keys and labels are fixed; only the two minimums are settings. */
    public const STATUSES = [
        'success' => ['key' => 'tercapai', 'label' => 'Tercapai'],
        'warning' => ['key' => 'siap_siap', 'label' => 'Siap-siap'],
        'danger' => ['key' => 'perlu_perhatian', 'label' => 'Perlu perhatian'],
    ];

    public function __construct(
        public readonly int $cutoffDay,
        public readonly int $cutoffHour,
        public readonly int $cutoffMinute,
        public readonly bool $includeRegisters,
        public readonly int $statusSuccessMin,
        public readonly int $statusWarningMin,
        public readonly int $porsiSuccessMin,
        public readonly int $porsiWarningMin,
    ) {}

    /** The system defaults (SystemSetting::GLOBAL_DEFAULTS), used when no level sets a value. */
    public static function defaults(): self
    {
        return self::fromValues([]);
    }

    /**
     * Invalid or missing values fall back to the defaults. The admin form keeps
     * "warning" below "success" on the level being edited; a later change on a
     * level above can still meet a lower level's own value (e.g. Global success
     * lowered to 60 under a cluster's warning of 70). Then "warning" is lowered
     * to success - 1, so the warning band never disappears.
     *
     * @param  array<string, mixed>  $values  system_settings column => value
     */
    public static function fromValues(array $values): self
    {
        $value = fn (string $field): mixed => $values[$field] ?? SystemSetting::GLOBAL_DEFAULTS[$field];

        $day = (int) $value('plan_cutoff_day');
        if ($day < 0 || $day > 6) {
            $day = (int) SystemSetting::GLOBAL_DEFAULTS['plan_cutoff_day'];
        }

        [$hour, $minute] = self::parseTime((string) $value('plan_cutoff_time'))
            ?? self::parseTime((string) SystemSetting::GLOBAL_DEFAULTS['plan_cutoff_time']);

        $percent = fn (string $field): int => max(0, min(100, (int) $value($field)));

        // Success is at least 1 so a warning band below it can exist.
        $statusSuccess = max(1, $percent('report_status_success_min'));
        $porsiSuccess = max(1, $percent('report_porsi_success_min'));

        return new self(
            cutoffDay: $day,
            cutoffHour: $hour,
            cutoffMinute: $minute,
            includeRegisters: (bool) $value('report_include_registers'),
            statusSuccessMin: $statusSuccess,
            statusWarningMin: min($percent('report_status_warning_min'), $statusSuccess - 1),
            porsiSuccessMin: $porsiSuccess,
            porsiWarningMin: min($percent('report_porsi_warning_min'), $porsiSuccess - 1),
        );
    }

    /**
     * "17:00" or "17.00" => [17, 0]; null when it is not a valid time of day.
     *
     * @return array{0:int,1:int}|null
     */
    public static function parseTime(string $time): ?array
    {
        if (! preg_match('/^(\d{1,2})[:.](\d{2})$/', trim($time), $matches)) {
            return null;
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];

        return $hour <= 23 && $minute <= 59 ? [$hour, $minute] : null;
    }

    /** Colour token of a "% plan visit" value: success, warning or danger. */
    public function statusColor(int $persenPlanVisit): string
    {
        return match (true) {
            $persenPlanVisit >= $this->statusSuccessMin => 'success',
            $persenPlanVisit >= $this->statusWarningMin => 'warning',
            default => 'danger',
        };
    }

    /**
     * @return array{key: string, label: string, color: string}
     */
    public function status(int $persenPlanVisit): array
    {
        $color = $this->statusColor($persenPlanVisit);

        return [...self::STATUSES[$color], 'color' => $color];
    }

    /** Colour token of a "porsi plan" value: success, warning or danger. */
    public function porsiColor(int $porsiPlan): string
    {
        return match (true) {
            $porsiPlan >= $this->porsiSuccessMin => 'success',
            $porsiPlan >= $this->porsiWarningMin => 'warning',
            default => 'danger',
        };
    }
}
