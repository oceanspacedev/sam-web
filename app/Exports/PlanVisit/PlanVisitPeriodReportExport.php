<?php

namespace App\Exports\PlanVisit;

use App\Support\PlanVisitReportPeriod;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Excel export of the Live Visit report over several weeks.
 *
 * The first sheet ("Total W45-W47") is the period total; then one sheet per
 * week ("W45", "W46", ...), each exactly the single-week export. All sheets use
 * the 17-column template of PlanVisitWeeklyReportExport. One week is exported
 * as that single sheet, unchanged.
 */
class PlanVisitPeriodReportExport implements Export, WithMultipleSheets
{
    /**
     * @param  array<string, mixed>  $report  result of PlanVisitWeeklyReport::forTeamPeriod()
     */
    public function __construct(private array $report) {}

    public static function fileName(PlanVisitReportPeriod $period): string
    {
        if ($period->isSingleWeek()) {
            return PlanVisitWeeklyReportExport::fileName($period->first()->year(), $period->first()->week(), $period->isLocked());
        }

        $first = $period->first();
        $last = $period->last();

        return sprintf(
            'laporan-live-visit-%04d-W%02d-%sW%02d%s.xlsx',
            $first->year(),
            $first->week(),
            $last->year() !== $first->year() ? sprintf('%04d-', $last->year()) : '',
            $last->week(),
            $period->isLocked() ? '' : '-sementara',
        );
    }

    public function sheets(): array
    {
        $weeks = $this->report['weeks'] ?? [];

        if (count($weeks) === 1) {
            return [new PlanVisitWeeklyReportExport($weeks[0])];
        }

        $period = $this->report['period'];
        $total = [
            // The template's heading reads "PLAN WEEK <week>": here the week span.
            'week' => ['week' => $period['week_label'], 'locked' => $period['locked']],
            'rows' => $this->report['rows'],
        ];

        $sheets = [new PlanVisitWeeklyReportExport($total, 'Total W'.str_replace('–', '-W', $period['week_label']))];

        foreach ($weeks as $week) {
            $sheets[] = new PlanVisitWeeklyReportExport($week, 'W'.$week['week']['week']);
        }

        return $sheets;
    }
}
