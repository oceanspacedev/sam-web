<?php

namespace App\Filament\Resources\PlanVisits\Pages;

use App\Filament\Resources\PlanVisits\PlanVisitResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditPlanVisit extends EditRecord
{
    protected static string $resource = PlanVisitResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return PlanVisitResource::prepareSchedulePayload($data);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            if (! $record->isWeekly()) {
                PlanVisitResource::assertWeeklyCreationAllowed($data);
            }

            return parent::handleRecordUpdate($record, $data);
        } catch (ValidationException $exception) {
            // The save failed: the form keeps the user's input, the record its stored values.
            $record->refresh();

            PlanVisitResource::throwScheduleConflict($exception, $data);
        }
    }
}
