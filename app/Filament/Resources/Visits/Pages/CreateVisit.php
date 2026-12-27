<?php

namespace App\Filament\Resources\Visits\Pages;

use App\Filament\Resources\Visits\VisitResource;
use Filament\Resources\Pages\CreateRecord;

class CreateVisit extends CreateRecord
{
    protected static string $resource = VisitResource::class;

    /** The daily rule is checked and the visit saved as one. */
    protected ?bool $hasDatabaseTransactions = true;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        VisitResource::assertTargetAvailable($data);
        VisitResource::assertOncePerDay($data);
        VisitResource::assertPlannedIsBackedByPlan($data);

        return VisitResource::placeVisit($data);
    }
}
