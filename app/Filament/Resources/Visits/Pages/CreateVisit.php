<?php

namespace App\Filament\Resources\Visits\Pages;

use App\Filament\Resources\Visits\VisitResource;
use Filament\Resources\Pages\CreateRecord;

class CreateVisit extends CreateRecord
{
    protected static string $resource = VisitResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        VisitResource::assertTargetAvailable($data);
        VisitResource::assertPlannedIsBackedByPlan($data);

        return VisitResource::placeVisit($data);
    }
}
