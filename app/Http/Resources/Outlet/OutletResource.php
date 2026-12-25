<?php

namespace App\Http\Resources\Outlet;

use App\Support\OrganizationalName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Full Outlet resource with all fields including media files.
 * Use this for detail views and complete outlet information.
 *
 * @property int $id
 * @property string $kode_outlet
 * @property string $nama_outlet
 * @property string $alamat_outlet
 * @property string $nama_pemilik_outlet
 * @property string $nomer_tlp_outlet
 * @property string $distric
 * @property string $poto_shop_sign
 * @property string $poto_depan
 * @property string $poto_kiri
 * @property string $poto_kanan
 * @property string $poto_ktp
 * @property string|null $video
 * @property int $limit
 * @property int $radius
 * @property string $latlong
 * @property Carbon|null $last_reset_at
 * @property int $reset_count_yearly
 * @property string $status_outlet
 */
class OutletResource extends JsonResource
{
    /** @var list<string>|null */
    private ?array $allowedRequestTypes = null;

    private ?int $preferredPointId = null;

    private bool $measuredByServerOnly = false;

    public function preferringPoint(?int $detailId): static
    {
        $this->preferredPointId = $detailId;

        return $this;
    }

    /** Sends radius 0, which SAM App up to 2.8.2 reads as "do not measure". */
    public function measuredByServerOnly(bool $only): static
    {
        $this->measuredByServerOnly = $only;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $point = $this->resource->pointFor($request->user(), $this->preferredPointId);

        return [
            'id' => $this->id,
            'kode_outlet' => $this->kode_outlet,
            'nama_outlet' => $this->nama_outlet,
            'alamat_outlet' => $point?->alamat_outlet === null ? null : str_replace(["\r", "\n"], ' ', $point->alamat_outlet),
            'nama_pemilik_outlet' => $this->nama_pemilik_outlet,
            'nomer_tlp_outlet' => $this->nomer_tlp_outlet,
            'distric' => $point?->distric,
            'poto_shop_sign' => $point?->poto_shop_sign,
            'poto_depan' => $point?->poto_depan,
            'poto_kiri' => $point?->poto_kiri,
            'poto_kanan' => $point?->poto_kanan,
            'poto_ktp' => $this->poto_ktp,
            'video' => $point?->video,
            'limit' => $this->limit,
            'radius' => $this->measuredByServerOnly ? 0 : $point?->radius,
            'latlong' => $point?->latlong,
            'last_reset_at' => $this->last_reset_at,
            'reset_count_yearly' => $this->reset_count_yearly,
            'status_outlet' => $this->status_outlet,
            'operational_status' => $this->operational_status?->value,
            'badanusaha' => $this->whenLoaded('badanusaha', function () {
                return OrganizationalName::resource($this->badanusaha);
            }),
            'region' => $this->whenLoaded('region', fn () => OrganizationalName::resource($point?->region)),
            'cluster' => $this->whenLoaded('cluster', fn () => OrganizationalName::resource($point?->cluster)),
            'divisi' => $this->whenLoaded('divisi', function () {
                return OrganizationalName::resource($this->divisi);
            }),
            'details' => $this->whenLoaded('details', fn () => OutletDetailResource::collection($this->resource->detailsFor($request->user()))),
            'allowed_request_types' => $this->when($this->allowedRequestTypes !== null, fn () => $this->allowedRequestTypes),

            // SDUI: Actions based on user permissions
            'actions' => $this->getActions($request),
        ];
    }

    /** @param  list<string>  $types */
    public function withAllowedRequestTypes(array $types): static
    {
        $this->allowedRequestTypes = $types;

        return $this;
    }

    /**
     * Get available actions for this outlet based on user permissions.
     *
     * @return array<string, bool>
     */
    protected function getActions(Request $request): array
    {
        $user = $request->user();

        if (! $user) {
            return [
                'can_reset' => false,
                'can_reset_location' => false,
                'can_delete' => false,
            ];
        }

        return [
            'can_reset' => $user->can('Reset:Outlet'),
            'can_reset_location' => $user->can('ResetLocation:Outlet'),
            'can_delete' => $user->can('delete', $this->resource),
        ];
    }
}
