<?php

namespace App\Filament\Resources\Outlets\Pages;

use App\Exceptions\Api\OutletRequestRuleException;
use App\Filament\Resources\Outlets\OutletResource;
use App\Models\OutletDetail;
use App\Services\OutletRequests\OutletWriter;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateOutlet extends CreateRecord
{
    protected static string $resource = OutletResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        if (! OutletResource::coversArea(new OutletDetail($data))) {
            throw ValidationException::withMessages(['data.cluster_id' => 'Cluster ini di luar akses Anda.']);
        }

        try {
            return app(OutletWriter::class)->createMaster($data);
        } catch (OutletRequestRuleException $refusal) {
            throw ValidationException::withMessages(['data.kode_outlet' => $refusal->getMessage()]);
        }
    }
}
