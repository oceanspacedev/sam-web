<?php

namespace App\Filament\Resources\Visits\Pages;

use App\Filament\Resources\Visits\VisitResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditVisit extends EditRecord
{
    protected static string $resource = VisitResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        VisitResource::assertTargetAvailable($data, $this->getRecord());
        VisitResource::assertPlannedIsBackedByPlan($data, $this->getRecord());

        return VisitResource::placeVisit($data, $this->getRecord());
    }
}
