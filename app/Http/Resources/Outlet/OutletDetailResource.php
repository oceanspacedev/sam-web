<?php

namespace App\Http\Resources\Outlet;

use App\Models\OutletDetail;
use App\Support\VisitPlace;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One point (gerai) of an outlet, with its media.
 *
 * @mixin OutletDetail
 */
class OutletDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'name' => $this->name,
            'operational_status' => $this->operational_status?->value,
            'approval_status' => $this->approvalStatus()?->value,
            'status_reason' => $this->status_reason,
            'reopen_on' => $this->reopen_on?->toDateString(),
            'alamat_outlet' => $this->alamat_outlet === null ? null : str_replace(["\r", "\n"], ' ', $this->alamat_outlet),
            'distric' => $this->distric,
            'latlong' => $this->latlong,
            'proposed_locations' => VisitPlace::proposedFor($this->resource, $request->user()),
            'radius' => $this->effectiveRadius(),
            'region_id' => $this->region_id,
            'cluster_id' => $this->cluster_id,
            'region' => $this->whenLoaded('region', fn () => $this->region ? ['id' => $this->region->id, 'name' => $this->region->name] : null),
            'cluster' => $this->whenLoaded('cluster', fn () => $this->cluster ? ['id' => $this->cluster->id, 'name' => $this->cluster->name] : null),
            'poto_shop_sign' => $this->poto_shop_sign,
            'poto_depan' => $this->poto_depan,
            'poto_kiri' => $this->poto_kiri,
            'poto_kanan' => $this->poto_kanan,
            'video' => $this->video,
            'limit' => $this->limit,
        ];
    }
}
