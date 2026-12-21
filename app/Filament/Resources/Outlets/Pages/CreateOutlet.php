<?php

namespace App\Filament\Resources\Outlets\Pages;

use App\Exceptions\Api\OutletRequestRuleException;
use App\Filament\Resources\Outlets\OutletResource;
use App\Models\OutletDetail;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletWriter;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * A master entered by an admin (Create:Outlet) for a customer that already
 * exists outside SAM. It goes through the writer like every other path: a
 * code free in the divisi (normalized, closed masters included) and an
 * organization the admin covers.
 */
class CreateOutlet extends CreateRecord
{
    protected static string $resource = OutletResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $scope = OutletRequestAuthority::scopeOf(new OutletDetail($data));

        if (! app(OutletRequestAuthority::class)->covers(Auth::user(), [$scope])) {
            throw ValidationException::withMessages(['data.cluster_id' => 'Cluster ini di luar akses Anda.']);
        }

        try {
            return app(OutletWriter::class)->createMaster($data);
        } catch (OutletRequestRuleException $refusal) {
            throw ValidationException::withMessages(['data.kode_outlet' => $refusal->getMessage()]);
        }
    }
}
