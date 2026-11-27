<?php

namespace App\Filament\Resources\PlanVisits\Pages;

use App\Filament\Resources\PlanVisits\PlanVisitResource;
use Carbon\Carbon;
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
            // A weekly plan activates anew when it becomes weekly or moves to another
            // sales, target or week: that needs the destination sales' cut-off.
            // An edit that leaves all of them keeps its activation and is not checked.
            if (self::activatesWeeklyPlan($record, $data)) {
                PlanVisitResource::assertWeeklyCreationAllowed([...$data, 'user_id' => $data['user_id'] ?? $record->user_id]);
            }

            return parent::handleRecordUpdate($record, $data);
        } catch (ValidationException $exception) {
            // The save failed: the form keeps the user's input, the record its stored values.
            $record->refresh();

            PlanVisitResource::throwScheduleConflict($exception, $data);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function activatesWeeklyPlan(Model $record, array $data): bool
    {
        if (($data['schedule_scope'] ?? $record->schedule_scope) !== 'weekly') {
            return false;
        }

        $week = fn ($date): ?string => $date ? Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString() : null;

        return ! $record->isWeekly()
            || (int) ($data['user_id'] ?? $record->user_id) !== (int) $record->user_id
            || (string) ($data['visitable_type'] ?? $record->visitable_type) !== (string) $record->visitable_type
            || (int) ($data['visitable_id'] ?? $record->visitable_id) !== (int) $record->visitable_id
            || $week($data['period_start'] ?? $record->period_start) !== $week($record->period_start);
    }
}
