<?php

use App\Exports\PlanVisit\PlanVisitWeeklyReportExport;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * @return array<string, mixed>
 */
function planVisitExportReport(): array
{
    return [
        'week' => ['week' => 50, 'year' => 2026, 'start' => '2026-12-07', 'end' => '2026-12-13', 'locked' => true, 'label' => 'Week 50 · 7 – 13 Des 2026'],
        'rows' => [
            [
                'user' => ['id' => 1, 'username' => 'abdurachim', 'nama_lengkap' => 'ABDURACHIM NR'],
                'atasan' => ['id' => 9, 'nama_lengkap' => 'TEDY BRAMASTA'],
                'clusters' => [['id' => 1, 'name' => 'CIREBON'], ['id' => 2, 'name' => 'KUNINGAN']],
                'total_plan' => 30,
                'plan_tervisit' => 25,
                'plan_tidak_tervisit' => 5,
                'extracall' => 7,
                'persen_plan_visit' => 83,
                'persen_extracall' => 23,
                'porsi_plan' => 78,
                'status' => ['key' => 'siap_siap', 'label' => 'Siap-siap', 'color' => 'warning'],
                'kunjungan_per_hari' => ['senin' => 3, 'selasa' => 6, 'rabu' => 7, 'kamis' => 6, 'jumat' => 7, 'sabtu' => 7, 'minggu' => 4],
            ],
            [
                'user' => ['id' => 2, 'username' => '0812', 'nama_lengkap' => 'TANPA PLAN'],
                'atasan' => null,
                'clusters' => [],
                'total_plan' => 0,
                'plan_tervisit' => 0,
                'plan_tidak_tervisit' => 0,
                'extracall' => 2,
                'persen_plan_visit' => null,
                'persen_extracall' => null,
                'porsi_plan' => 0,
                'status' => null,
                'kunjungan_per_hari' => ['senin' => 2, 'selasa' => 0, 'rabu' => 0, 'kamis' => 0, 'jumat' => 0, 'sabtu' => 0, 'minggu' => 0],
            ],
        ],
    ];
}

test('headings are the 17 template columns with the week number in column E', function (): void {
    $headings = (new PlanVisitWeeklyReportExport(planVisitExportReport()))->headings();

    expect($headings)->toBe([
        'USERNAME SAM',
        'NAMA',
        'ATASAN',
        'CLUSTER',
        'PLAN WEEK 50',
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
    ]);

    $otherWeek = planVisitExportReport();
    $otherWeek['week']['week'] = 7;

    expect((new PlanVisitWeeklyReportExport($otherWeek))->headings()[4])->toBe('PLAN WEEK 7');
});

test('rows follow the template columns, sunday is left out and column K stays empty', function (): void {
    $rows = (new PlanVisitWeeklyReportExport(planVisitExportReport()))->array();

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toHaveCount(17)
        ->and(array_slice($rows[0], 0, 8))->toBe(['abdurachim', 'ABDURACHIM NR', 'TEDY BRAMASTA', 'CIREBON, KUNINGAN', 30, 25, 5, 7])
        ->and(round($rows[0][8], 4))->toBe(0.8333)
        ->and(round($rows[0][9], 4))->toBe(0.2333)
        ->and($rows[0][10])->toBeNull()
        ->and(array_slice($rows[0], 11))->toBe([3, 6, 7, 6, 7, 7])
        // No plan: the percentages have no denominator.
        ->and($rows[1][2])->toBe('')
        ->and($rows[1][8])->toBe('–')
        ->and($rows[1][9])->toBe('–');
});

test('the file name carries the iso year and week', function (): void {
    expect(PlanVisitWeeklyReportExport::fileName(2026, 50))->toBe('laporan-live-visit-2026-W50.xlsx')
        ->and(PlanVisitWeeklyReportExport::fileName(2026, 7))->toBe('laporan-live-visit-2026-W07.xlsx')
        ->and(PlanVisitWeeklyReportExport::fileName(2026, 7, false))->toBe('laporan-live-visit-2026-W07-sementara.xlsx');
});

test('the generated workbook matches the template layout', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'plan-visit-report').'.xlsx';
    file_put_contents($path, Excel::raw(new PlanVisitWeeklyReportExport(planVisitExportReport()), \Maatwebsite\Excel\Excel::XLSX));

    $sheet = IOFactory::load($path)->getActiveSheet();
    @unlink($path);

    expect($sheet->getTitle())->toBe('Sheet1')
        ->and($sheet->getHighestColumn())->toBe('Q')
        ->and($sheet->getHighestRow())->toBe(3)
        ->and($sheet->getCell('A1')->getValue())->toBe('USERNAME SAM')
        ->and($sheet->getCell('E1')->getValue())->toBe('PLAN WEEK 50')
        ->and($sheet->getCell('K1')->getValue())->toBeNull()
        ->and($sheet->getCell('Q1')->getValue())->toBe('SABTU')
        // A username made of digits stays text.
        ->and($sheet->getCell('A3')->getValue())->toBe('0812')
        ->and($sheet->getCell('E2')->getValue())->toBe(30)
        ->and($sheet->getCell('I2')->getFormattedValue())->toBe('83%')
        ->and($sheet->getCell('J2')->getFormattedValue())->toBe('23%')
        ->and($sheet->getCell('I3')->getValue())->toBe('–')
        // Zero counts are written as 0, not left blank.
        ->and($sheet->getCell('E3')->getValue())->toBe(0)
        ->and($sheet->getCell('G3')->getValue())->toBe(0)
        ->and($sheet->getCell('M3')->getValue())->toBe(0)
        ->and($sheet->getCell('K2')->getValue())->toBeNull()
        ->and($sheet->getCell('L2')->getValue())->toBe(3)
        ->and($sheet->getCell('Q2')->getValue())->toBe(7)
        ->and($sheet->getColumnDimension('K')->getWidth())->toBeLessThan(2.0)
        ->and($sheet->getStyle('E1')->getFill()->getStartColor()->getRGB())->toBe('FFFF00');
});

test('each row is coloured by its own sales thresholds', function (): void {
    // Two sales at 90% plan visit and 85% porsi: one under the defaults, one under
    // a stricter region (Tercapai from 95, porsi green from 90).
    $row = planVisitExportReport()['rows'][0];
    $report = planVisitExportReport();
    $report['week']['locked'] = true;
    $report['rows'] = [
        [...$row, 'persen_plan_visit' => 90, 'porsi_plan' => 85, 'porsi_color' => 'success',
            'status' => ['key' => 'tercapai', 'label' => 'Tercapai', 'color' => 'success']],
        [...$row, 'user' => ['id' => 3, 'username' => 'strict', 'nama_lengkap' => 'STRICT'], 'persen_plan_visit' => 90, 'porsi_plan' => 85, 'porsi_color' => 'warning',
            'status' => ['key' => 'siap_siap', 'label' => 'Siap-siap', 'color' => 'warning']],
        [...$row, 'persen_plan_visit' => null, 'porsi_plan' => null, 'porsi_color' => 'gray', 'status' => null],
    ];

    $path = tempnam(sys_get_temp_dir(), 'lpv').'.xlsx';
    file_put_contents($path, Excel::raw(new PlanVisitWeeklyReportExport($report), \Maatwebsite\Excel\Excel::XLSX));
    $sheet = IOFactory::load($path)->getActiveSheet();
    @unlink($path);

    expect($sheet->getStyle('I2')->getFill()->getStartColor()->getRGB())->toBe(PlanVisitWeeklyReportExport::STATUS_FILLS['success'])
        ->and($sheet->getStyle('I3')->getFill()->getStartColor()->getRGB())->toBe(PlanVisitWeeklyReportExport::STATUS_FILLS['warning'])
        ->and($sheet->getStyle('I4')->getFill()->getFillType())->toBe('none')
        ->and($sheet->getComment('I2')->getText()->getPlainText())->toBe('Tercapai. Porsi plan 85% (hijau).')
        ->and($sheet->getComment('I3')->getText()->getPlainText())->toBe('Siap-siap. Porsi plan 85% (kuning).')
        ->and($sheet->getComment('I4')->getText()->getPlainText())->toBe('');

    // A provisional week is not coloured, as on the admin page.
    $report['week']['locked'] = false;
    file_put_contents($path, Excel::raw(new PlanVisitWeeklyReportExport($report), \Maatwebsite\Excel\Excel::XLSX));
    $provisional = IOFactory::load($path)->getActiveSheet();
    @unlink($path);

    expect($provisional->getStyle('I2')->getFill()->getFillType())->toBe('none')
        ->and($provisional->getComment('I2')->getText()->getPlainText())->toBe('');
});
