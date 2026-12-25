<?php

namespace App\Filament\Resources\Outlets\Pages;

use App\Exceptions\Api\OutletRequestRuleException;
use App\Filament\Resources\Outlets\OutletResource;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Services\OutletRequests\OutletWriter;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditOutlet extends EditRecord
{
    protected static string $resource = OutletResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            DB::transaction(function () use ($record, $data): void {
                $outlet = Outlet::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                app(OutletWriter::class)->updateMaster(
                    $outlet,
                    Arr::only($data, ['kode_outlet', 'status_outlet', 'limit']),
                    Auth::user(),
                    action: OutletChangeArchive::ACTION_UPDATE,
                    meta: ['path' => 'admin'],
                );

                if (isset($data['radius'])) {
                    app(OutletWriter::class)->setRadius($outlet->primaryDetail()->firstOrFail(), (int) $data['radius'], Auth::user());
                }
            });
        } catch (OutletRequestRuleException $refusal) {
            throw ValidationException::withMessages(['data.kode_outlet' => $refusal->getMessage()]);
        }

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
