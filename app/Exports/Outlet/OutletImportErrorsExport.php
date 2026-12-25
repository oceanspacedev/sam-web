<?php

namespace App\Exports\Outlet;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class OutletImportErrorsExport implements Export, WithMultipleSheets
{
    use Exportable;

    /**
     * @param  array<int, array{row:int,message:string,columns:array<string,?string>}>  $rows
     */
    public function __construct(
        private array $rows,
        private string $mode,
        private ?int $userId = null,
    ) {}

    public function sheets(): array
    {
        return [
            new OutletImportErrorsSummarySheet($this->rows, $this->mode),
            new OutletHierarchySheet($this->userId),
        ];
    }
}
