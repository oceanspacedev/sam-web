<?php

namespace App\Http\Resources\Outlet;

use App\Models\OutletDetail;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The point fields plans, visit targets and lists need.
 *
 * @mixin OutletDetail
 */
class OutletDetailCompactResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'name' => $this->name,
            'operational_status' => $this->operational_status?->value,
            'alamat_outlet' => $this->alamat_outlet === null ? null : str_replace(["\r", "\n"], ' ', $this->alamat_outlet),
            'distric' => $this->distric,
            'latlong' => $this->latlong,
            'radius' => $this->effectiveRadius(),
            'region_id' => $this->region_id,
            'cluster_id' => $this->cluster_id,
        ];
    }
}
