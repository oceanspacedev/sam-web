<?php

use App\Exports\Outlet\OutletImportErrorsExport;
use App\Exports\Outlet\OutletTemplateExport;
use App\Exports\PlanVisit\PlanVisitImportErrorsExport;
use App\Exports\PlanVisit\PlanVisitTemplateExport;
use App\Exports\User\UserMonthlyOutletsExport;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

test('the saved workbook keeps its sheet names and order', function (Closure $makeExport, array $titles): void {
    $disk = Storage::fake('local');

    Excel::store($makeExport(), 'report.xlsx', 'local');

    $workbook = IOFactory::load($disk->path('report.xlsx'));
    expect($workbook->getSheetNames())->toBe($titles);
})->with([
    'outlet template' => [
        fn () => new OutletTemplateExport,
        ['UpdatedCluster', 'Created', 'MasterHierarchy'],
    ],
    'outlet errors' => [
        fn () => new OutletImportErrorsExport([], 'create'),
        ['Ringkasan Error', 'MasterHierarchy'],
    ],
    'weekly visit template' => [
        fn () => new PlanVisitTemplateExport('weekly'),
        ['PlanVisitWeekly', 'User', 'Outlet'],
    ],
    'daily visit errors' => [
        fn () => new PlanVisitImportErrorsExport([]),
        ['Ringkasan Error', 'PlanVisitDaily'],
    ],
    'monthly sales report' => [
        fn () => new UserMonthlyOutletsExport(User::factory()->create(), 8, 2026),
        ['All Outlets', 'All Registers', 'Plan Daily (2026-08)', 'Plan Weekly (2026-08)', 'Visits (2026-08)', 'Unvisited (2026-08)'],
    ],
]);
