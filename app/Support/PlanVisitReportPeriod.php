<?php

namespace App\Support;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * A run of consecutive report weeks, from the ISO week of $from up to and
 * including the ISO week of $to. A single week is a period of one week.
 *
 * Plans are made per week, so a period is never counted as one long week: each
 * week is counted on its own (unique dealers per week) and the weeks are added
 * up. See PlanVisitWeeklyReport::forTeamPeriod().
 */
final class PlanVisitReportPeriod
{
    /** At most one quarter: each week is its own set of queries. */
    public const MAX_WEEKS = 13;

    /** @var array<int, PlanVisitReportWeek> */
    private array $weeks;

    private function __construct(PlanVisitReportWeek $from, PlanVisitReportWeek $to)
    {
        if ($to->start()->lt($from->start())) {
            [$from, $to] = [$to, $from];
        }

        $count = (int) $from->start()->diffInWeeks($to->start()) + 1;

        if ($count > self::MAX_WEEKS) {
            throw new InvalidArgumentException('A report period has at most '.self::MAX_WEEKS.' weeks.');
        }

        $this->weeks = [];
        for ($offset = 0; $offset < $count; $offset++) {
            $this->weeks[] = PlanVisitReportWeek::containing($from->start()->addWeeks($offset));
        }
    }

    public static function between(PlanVisitReportWeek $from, PlanVisitReportWeek $to): self
    {
        return new self($from, $to);
    }

    public static function single(PlanVisitReportWeek $week): self
    {
        return new self($week, $week);
    }

    /** @return array<int, PlanVisitReportWeek> oldest first */
    public function weeks(): array
    {
        return $this->weeks;
    }

    public function first(): PlanVisitReportWeek
    {
        return $this->weeks[0];
    }

    public function last(): PlanVisitReportWeek
    {
        return $this->weeks[count($this->weeks) - 1];
    }

    public function count(): int
    {
        return count($this->weeks);
    }

    public function isSingleWeek(): bool
    {
        return $this->count() === 1;
    }

    /** Final once its last week is over; until then the numbers can still change. */
    public function isLocked(?Carbon $now = null): bool
    {
        return $this->last()->isLocked($now);
    }

    /** "50" for one week, "45–47" for a run of weeks (the ISO week-year may change inside it). */
    public function weekLabel(): string
    {
        return $this->isSingleWeek()
            ? (string) $this->first()->week()
            : $this->first()->week().'–'.$this->last()->week();
    }

    /** "7 – 13 Des 2026" or "2 – 22 Nov 2026". */
    public function rangeLabel(): string
    {
        if ($this->isSingleWeek()) {
            return $this->first()->rangeLabel();
        }

        $start = $this->first()->start();
        $end = $this->last()->end();
        $months = PlanVisitReportWeek::SHORT_MONTHS;

        $startPart = (string) $start->day;
        if ($start->year !== $end->year) {
            $startPart .= ' '.$months[$start->month].' '.$start->year;
        } elseif ($start->month !== $end->month) {
            $startPart .= ' '.$months[$start->month];
        }

        return $startPart.' – '.$end->day.' '.$months[$end->month].' '.$end->year;
    }

    /**
     * @return array{week_label: string, start: string, end: string, label: string, week_count: int, locked: bool, weeks: array<int, array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'week_label' => $this->weekLabel(),
            'start' => $this->first()->start()->toDateString(),
            'end' => $this->last()->end()->toDateString(),
            'label' => 'Minggu '.$this->weekLabel().' · '.$this->rangeLabel(),
            'week_count' => $this->count(),
            'locked' => $this->isLocked(),
            'weeks' => array_map(fn (PlanVisitReportWeek $week): array => $week->toArray(), $this->weeks),
        ];
    }
}
