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
