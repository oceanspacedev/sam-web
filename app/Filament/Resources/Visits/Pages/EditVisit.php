<?php

namespace App\Filament\Resources\Visits\Pages;

use App\Exceptions\PlanVisitRuleException;
use App\Filament\Concerns\GuardsStalePlacement;
use App\Filament\Resources\Visits\VisitResource;
use App\Models\Visit;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditVisit extends EditRecord
{
    use GuardsStalePlacement;

    protected static string $resource = VisitResource::class;

    protected function placementColumns(): array
    {
        return Visit::MATCH_COLUMNS;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $this->applyLoadedPlacement($record);

            return parent::handleRecordUpdate($record, $data);
        } catch (PlanVisitRuleException $exception) {
            $record->refresh();

            throw ValidationException::withMessages(['data.tanggal_visit' => $exception->getMessage()]);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        VisitResource::assertPlannedIsBackedByPlan($data, $this->getRecord());

        return $data;
    }
}
