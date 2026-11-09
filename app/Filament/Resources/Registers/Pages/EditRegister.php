<?php

namespace App\Filament\Resources\Registers\Pages;

use App\Filament\Resources\Registers\RegisterResource;
use App\Support\RegisterAttributeFormFields;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditRegister extends EditRecord
{
    protected static string $resource = RegisterResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['ktp_outlet'] = $data['ktp_outlet'] ?? '-';
        $data['poto_ktp'] = $data['poto_ktp'] ?? '-';
        $data['kode_outlet'] = $data['kode_outlet'] ?? null;

        return RegisterAttributeFormFields::applyToData($data, $this->getRecord());
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return RegisterAttributeFormFields::fillData($data, $this->getRecord());
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
