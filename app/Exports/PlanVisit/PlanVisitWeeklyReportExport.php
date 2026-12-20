<?php

namespace App\Exports\PlanVisit;

use App\Exports\Concerns\PreservesTextColumns;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel export of the weekly Live Visit report: one row per sales, laid out
 * like "Template Export Laporan.xlsx" (17 columns A–Q, K is a blank spacer,
 * visits per day Senin–Sabtu).
 *
 * WithStrictNullComparison keeps zero counts as 0; without it they are written as empty cells.
 */
class PlanVisitWeeklyReportExport implements FromArray, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithStrictNullComparison, WithStyles, WithTitle
{
    use PreservesTextColumns;

    /** Shown where a percentage has a zero denominator. */
    public const NO_VALUE = '–';

    private const DAY_COLUMNS = ['senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu'];

    /** Fill of the "(%) PLAN VISIT" cell per colour token (Excel's good / neutral / bad tints). */
    public const STATUS_FILLS = ['success' => 'C6EFCE', 'warning' => 'FFEB9C', 'danger' => 'FFC7CE'];

    private const COLOR_NAMES = ['success' => 'hijau', 'warning' => 'kuning', 'danger' => 'merah'];

    /**
     * @param  array<string, mixed>  $report  result of PlanVisitWeeklyReport::forTeam(), or a period total
     *                                        shaped like it (see PlanVisitPeriodReportExport)
     */
    public function __construct(private array $report, private string $title = 'Sheet1') {}

    public static function fileName(int $year, int $week, bool $final = true): string
    {
        return sprintf('laporan-live-visit-%04d-W%02d%s.xlsx', $year, $week, $final ? '' : '-sementara');
    }

    public function title(): string
    {
        return $this->title;
    }

    public function headings(): array
    {
        return [
            'USERNAME SAM',
            'NAMA',
            'ATASAN',
            'CLUSTER',
            'PLAN WEEK '.($this->report['week']['week'] ?? '').($this->planStatusNote() === 'Sementara' ? ' (SEMENTARA)' : ''),
            'PLAN TERVISIT',
            'PLAN TIDAK TERVISIT',
            'EXTRACALL',
            '(%) PLAN VISIT',
            '(%) EXTRACALL',
            '',
            'SENIN',
            'SELASA',
            'RABU',
            'KAMIS',
            'JUMAT',
            'SABTU',
        ];
    }

    public function array(): array
    {
        return array_map(function (array $row): array {
            $days = array_map(
                fn (string $day): int => (int) ($row['kunjungan_per_hari'][$day] ?? 0),
                self::DAY_COLUMNS,
            );

            return [
                $row['user']['username'] ?? '',
                $row['user']['nama_lengkap'] ?? '',
                $row['atasan']['nama_lengkap'] ?? '',
                implode(', ', array_column($row['clusters'] ?? [], 'name')),
                (int) $row['total_plan'],
                (int) $row['plan_tervisit'],
                (int) $row['plan_tidak_tervisit'],
                (int) $row['extracall'],
                $this->fraction((int) $row['plan_tervisit'], (int) $row['total_plan']),
                $this->fraction((int) $row['extracall'], (int) $row['total_plan']),
                null,
                ...$days,
            ];
        }, $this->report['rows'] ?? []);
    }

    public function columnFormats(): array
    {
        return [
            ...array_fill_keys($this->textColumns(), NumberFormat::FORMAT_TEXT),
            'I' => NumberFormat::FORMAT_PERCENTAGE,
            'J' => NumberFormat::FORMAT_PERCENTAGE,
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 23.43,
            'B' => 25.57,
            'C' => 25.57,
            'D' => 25.57,
            'E' => 14.57,
            'F' => 14.57,
            'G' => 17.43,
            'H' => 14.57,
            'I' => 14.57,
            'J' => 14.57,
            'K' => 1.29,
            'L' => 9.14,
            'M' => 9.14,
            'N' => 9.14,
            'O' => 9.14,
            'P' => 9.14,
            'Q' => 9.14,
        ];
    }

    public function styles(Worksheet $sheet): ?array
    {
        $lastRow = max(1, count($this->report['rows'] ?? []) + 1);

        // Identity headers: dark grey with bold yellow text.
        $sheet->getStyle('A1:D1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFF00']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '595959']],
        ]);

        // Plan headers: yellow, bold, centred.
        $sheet->getStyle('E1:J1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '000000']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFFF00']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        if ($this->planStatusNote() === 'Sementara') {
            $sheet->getStyle('E1')->getAlignment()->setWrapText(true);
            $sheet->getRowDimension(1)->setRowHeight(30);
        }

        // Visits-per-day headers: light green, bold, centred.
        $sheet->getStyle('L1:Q1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '000000']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'C1F0C8']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        // Keep the report status in a comment to preserve the template.
        $sheet->getComment('E1')->setWidth('260pt')->setHeight('70pt')->getText()->createTextRun($this->planStatusNote());

        $sheet->getStyle("B1:D{$lastRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D0D0D0']]],
        ]);

        if ($lastRow > 1) {
            $sheet->getStyle("A2:D{$lastRow}")->getFont()->setBold(true)->setSize(11);
            $sheet->getStyle("E2:Q{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Each sales row is coloured by its own System Settings thresholds: the
        // status fills "(%) PLAN VISIT", and a note there names the status and the
        // porsi plan colour (the 17-column template has no porsi column).
        // A provisional (Sementara) week is not coloured, as on the admin page.
        foreach ($this->planStatusNote() === 'Final' ? array_values($this->report['rows'] ?? []) : [] as $index => $row) {
            $cell = 'I'.($index + 2);
            $color = $row['status']['color'] ?? null;

            if (isset(self::STATUS_FILLS[$color])) {
                $sheet->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::STATUS_FILLS[$color]);
            }

            if ($note = $this->rowNote($row)) {
                $sheet->getComment($cell)->setWidth('200pt')->setHeight('40pt')->getText()->createTextRun($note);
            }
        }

        return null;
    }

    /**
     * "Siap-siap. Porsi plan 78% (hijau)." for one sales row; null when the row
     * has neither a status nor a porsi plan.
     *
     * @param  array<string, mixed>  $row
     */
    public function rowNote(array $row): ?string
    {
        $parts = [];

        if (isset($row['status']['label'])) {
            $parts[] = $row['status']['label'].'.';
        }

        if (($row['porsi_plan'] ?? null) !== null) {
            $parts[] = 'Porsi plan '.$row['porsi_plan'].'%'
                .(isset(self::COLOR_NAMES[$row['porsi_color'] ?? '']) ? ' ('.self::COLOR_NAMES[$row['porsi_color']].').' : '.');
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    public function planStatusNote(): string
    {
        return empty($this->report['week']['locked']) ? 'Sementara' : 'Final';
    }

    protected function textColumns(): array
    {
        return ['A', 'B', 'C', 'D'];
    }

    /** Fraction for a percent-formatted cell; a dash when the denominator is zero. */
    private function fraction(int $part, int $whole): float|string
    {
        return $whole > 0 ? $part / $whole : self::NO_VALUE;
    }
}
