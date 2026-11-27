<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * One report week: ISO week, Monday 00:00 to the next Monday 00:00 in the
 * application timezone, identified by its ISO week number and ISO week-year.
 */
final class PlanVisitReportWeek
{
    private const SHORT_MONTHS = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    private Carbon $start;

    private function __construct(Carbon $monday)
    {
        $this->start = $monday->copy()->startOfDay();
    }

    public static function current(): self
    {
        return self::containing(Carbon::now());
    }

    /**
     * The week that contains $date. A plain date is read in the application
     * timezone; a moment with its own timezone or offset is converted to it
     * first, so Monday 00:00 Jakarta given in UTC lands in the right week.
     */
    public static function containing(Carbon|string $date): self
    {
        $date = ($date instanceof Carbon ? $date->copy() : Carbon::parse($date))
            ->setTimezone((string) config('app.timezone'));

        return new self($date->startOfWeek(Carbon::MONDAY));
    }

    public static function fromIso(int $year, int $week): self
    {
        return new self(Carbon::now()->setISODate($year, $week)->startOfDay());
    }

    /** Whether $year has an ISO week numbered $week (week 53 exists only in long years). */
    public static function isValidIso(int $year, int $week): bool
    {
        if ($week < 1 || $week > 53) {
            return false;
        }

        $resolved = self::fromIso($year, $week);

        return $resolved->week() === $week && $resolved->year() === $year;
    }

    /** Number of ISO weeks (52 or 53) in the ISO week-year $year. */
    public static function weeksInYear(int $year): int
    {
        return self::isValidIso($year, 53) ? 53 : 52;
    }

    /**
     * Resolve request input: `week` (+ `year`, default the current ISO year),
     * else the week containing `date`, else the current week.
     */
    public static function resolve(?int $week = null, ?int $year = null, ?string $date = null): self
    {
        if ($week) {
            return self::fromIso($year ?: self::current()->year(), $week);
        }

        return $date ? self::containing($date) : self::current();
    }

    /** Monday 00:00. */
    public function start(): Carbon
    {
        return $this->start->copy();
    }

    /** Sunday 00:00, the last day of the week. */
    public function end(): Carbon
    {
        return $this->start->copy()->addDays(6);
    }

    /** The next Monday 00:00; the week is [start, endExclusive). */
    public function endExclusive(): Carbon
    {
        return $this->start->copy()->addDays(7);
    }

    public function week(): int
    {
        return (int) $this->start->isoWeek;
    }

    public function year(): int
    {
        return (int) $this->start->isoWeekYear;
    }

    /**
     * The seven days of the week, Monday first.
     *
     * @return array<int, array{date: string, day: string, key: string}>
     */
    public function days(): array
    {
        $days = [];

        foreach (PlanVisitWeeklyCutoff::DAY_LABELS as $offset => $label) {
            $days[] = [
                'date' => $this->start->copy()->addDays($offset)->toDateString(),
                'day' => $label,
                'key' => strtolower($label),
            ];
        }

        return $days;
    }

    /** "7 – 13 Des 2026", "30 Nov – 6 Des 2026" or "29 Des 2025 – 4 Jan 2026". */
    public function rangeLabel(): string
    {
        $start = $this->start;
        $end = $this->end();

        $startPart = (string) $start->day;

        if ($start->year !== $end->year) {
            $startPart .= ' '.self::SHORT_MONTHS[$start->month].' '.$start->year;
        } elseif ($start->month !== $end->month) {
            $startPart .= ' '.self::SHORT_MONTHS[$start->month];
        }

        return $startPart.' – '.$end->day.' '.self::SHORT_MONTHS[$end->month].' '.$end->year;
    }

    /** "Week 50 · 7 – 13 Des 2026" */
    public function label(): string
    {
        return 'Week '.$this->week().' · '.$this->rangeLabel();
    }

    /** The lock moment (plan_visit.upload_cutoff of this week, default Wednesday 17:00). */
    public function lockAt(): Carbon
    {
        return PlanVisitWeeklyCutoff::lockAt($this->start);
    }

    /** "Rabu 9 Des 2026 17.00" */
    public function lockLabel(): string
    {
        $lock = $this->lockAt();

        return PlanVisitWeeklyCutoff::DAY_LABELS[$lock->dayOfWeekIso - 1].' '.$lock->day.' '
            .self::SHORT_MONTHS[$lock->month].' '.$lock->year.' '.$lock->format('H.i');
    }

    /** After the lock (and its settle seconds) the plan set is final; before it the report is provisional. */
    public function isLocked(?Carbon $now = null): bool
    {
        return ($now ?? Carbon::now())->gt($this->lockAt()->addSeconds(self::settleSeconds()));
    }

    /**
     * Whether the lock moment has passed: P is the set active at the lock from
     * then on. The week is shown final (isLocked) a few seconds later, once
     * writes that were in flight at the lock have committed and been settled
     * (PlanVisit::settleActivation).
     */
    public function lockHasPassed(?Carbon $now = null): bool
    {
        return PlanVisitWeeklyCutoff::isLocked($this->start, $now);
    }

    public static function settleSeconds(): int
    {
        return max(0, (int) config('plan_visit.report.lock_settle_seconds', 60));
    }

    /**
     * @return array{week: int, year: int, start: string, end: string, label: string, locked: bool, locked_at: string}
     */
    public function toArray(): array
    {
        return [
            'week' => $this->week(),
            'year' => $this->year(),
            'start' => $this->start->toDateString(),
            'end' => $this->end()->toDateString(),
            'label' => $this->label(),
            'locked' => $this->isLocked(),
            'locked_at' => $this->lockAt()->toIso8601String(),
        ];
    }
}
