<?php

namespace App\Filament\Resources\Registers\Pages;

use App\Filament\Resources\Registers\NooApproval;
use App\Filament\Resources\Registers\RegisterResource;
use App\Models\Register;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewRegister extends ViewRecord
{
    protected static string $resource = RegisterResource::class;

    public function getTitle(): string
    {
        /** @var Register $record */
        $record = $this->getRecord();

        return 'Detail Register: '.$record->nama_outlet;
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            RegisterResource::updateKtpAction(),
            NooApproval::approveAction(),
            NooApproval::rejectAction(),
        ];
    }
}
