<?php

namespace App\Filament\Resources\OutletRequests\Pages;

use App\Filament\Resources\OutletRequests\OutletRequestActions;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Models\OutletRequest;
use Filament\Resources\Pages\ViewRecord;

class ViewOutletRequest extends ViewRecord
{
    protected static string $resource = OutletRequestResource::class;

    public function getTitle(): string
    {
        /** @var OutletRequest $record */
        $record = $this->getRecord();

        return 'Pengajuan #'.$record->id.': '.$record->type->label();
    }

    protected function resolveRecord(int|string $key): OutletRequest
    {
        /** @var OutletRequest $record */
        $record = parent::resolveRecord($key);

        return $record->load([...OutletRequestResource::RELATIONS, 'events', 'replacement']);
    }

    protected function getHeaderActions(): array
    {
        $actions = OutletRequestActions::all();

        foreach ($actions as $action) {
            $action->after(function (): void {
                $this->getRecord()->refresh();
            });
        }

        return $actions;
    }
}
