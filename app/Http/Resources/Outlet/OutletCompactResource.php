<?php

namespace App\Http\Resources\Outlet;

use App\Support\OrganizationalName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Compact version of Outlet resource for list views and performance optimization.
 * Returns minimal fields needed for lists, maps, and dropdowns.
 *
 * @property int $id
 * @property string $kode_outlet
 * @property string $nama_outlet
 * @property string $status_outlet
 * @property string $latlong
 * @property int $radius
 */
class OutletCompactResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $point = $this->resource->pointFor($request->user());

        return [
            'id' => $this->id,
            'kode_outlet' => $this->kode_outlet,
            'nama_outlet' => $this->nama_outlet,
            'status_outlet' => $this->status_outlet,
            'operational_status' => $this->operational_status?->value,
            'limit_mode' => $this->limit_mode?->value,
            'latlong' => $point?->latlong,
            'radius' => $point?->radius,
            'badanusaha' => $this->whenLoaded('badanusaha', fn () => OrganizationalName::resource($this->badanusaha)),
            'divisi' => $this->whenLoaded('divisi', fn () => OrganizationalName::resource($this->divisi)),
            'region' => $this->whenLoaded('region', fn () => OrganizationalName::resource($point?->region)),
            'cluster' => $this->whenLoaded('cluster', fn () => OrganizationalName::resource($point?->cluster)),
            'details' => $this->whenLoaded('details', fn () => OutletDetailCompactResource::collection($this->resource->detailsFor($request->user()))),
        ];
    }
}
