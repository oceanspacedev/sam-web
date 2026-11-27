<?php

namespace App\Filament\Resources\PlanVisits\Pages;

use App\Filament\Resources\PlanVisits\PlanVisitResource;
use App\Models\PlanVisit;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreatePlanVisit extends CreateRecord
{
    protected static string $resource = PlanVisitResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return array_merge(PlanVisitResource::prepareSchedulePayload($data), [
            'created_by' => Auth::id(),
            'source' => PlanVisit::SOURCE_WEB,
        ]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            PlanVisitResource::assertWeeklyCreationAllowed($data);

            return PlanVisit::createOrRestoreForPeriod($data);
        } catch (ValidationException $exception) {
            PlanVisitResource::throwScheduleConflict($exception, $data);
        }
    }
}
