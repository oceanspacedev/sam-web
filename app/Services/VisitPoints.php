<?php

namespace App\Services;

use App\Enums\OperationalStatus;
use App\Exceptions\Api\BadRequestException;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\User;
use App\Support\VisitPlace;
use Illuminate\Support\Collection;

class VisitPoints
{
    /**
     * Active points of the master the user can access.
     *
     * @return Collection<int, OutletDetail>
     */
    public function visitable(User $user, Outlet $outlet): Collection
    {
        if (! $outlet->isOperational()) {
            return new Collection;
        }

        return OutletDetail::query()
            ->where('outlet_id', $outlet->id)
            ->visibleTo($user)
            ->active()
            ->with(OutletDetail::PLACE_RELATIONS)
            ->orderBy('id')
            ->get();
    }

    /**
     * Points an admin may record a sales' visit at: visitable by the sales
     * and visible to the admin.
     *
     * @return Collection<int, OutletDetail>
     */
    public function assignable(User $sales, User $admin, Outlet $outlet): Collection
    {
        $seenByAdmin = OutletDetail::query()->where('outlet_id', $outlet->id)->visibleTo($admin)->pluck('id');

        return $this->visitable($sales, $outlet)->whereIn('id', $seenByAdmin)->values();
    }

    /**
     * The place a check-in binds to. With `outlet_detail_id` only that point is
     * considered; without it (older apps) a point is used only when exactly one
     * visitable point contains the GPS. Never a guess between several.
     */
    public function forCheckin(User $user, Outlet $outlet, mixed $detailId, string $latlongIn): VisitPlace
    {
        $from = OutletDetail::parseLatlong($latlongIn)
            ?? throw $this->refusal('invalid_gps', 'Lokasi check-in tidak valid.');
        $points = $this->visitable($user, $outlet);

        if (filled($detailId)) {
            $points = $points->where('id', (int) $detailId);
        }

        if ($points->isEmpty()) {
            throw filled($detailId)
                ? $this->unavailable($outlet, (int) $detailId)
                : $this->refusal('no_active_detail', 'Tidak ada gerai aktif outlet ini yang dapat Anda kunjungi.');
        }

        $here = $points
            ->map(fn (OutletDetail $point): VisitPlace => $this->nearest(collect([$point]), $from, $user)[0])
            ->filter(fn (VisitPlace $place): bool => $place->contains($from));

        if ($here->count() > 1) {
            throw $this->refusal(
                'detail_ambiguous',
                'Ada beberapa gerai outlet ini di lokasi Anda. Perbarui aplikasi lalu pilih gerai yang dikunjungi.',
                ['details' => $here->map(fn (VisitPlace $place) => ['id' => $place->point->id, 'name' => $place->point->name])->values()->all()],
            );
        }

        return $here->first() ?? throw $this->outOfRadius(...$this->nearest($points, $from, $user));
    }

    /**
     * The place of the user closest to a location, with its distance in meters.
     * Places without usable GPS come last; with no location, the first point.
     *
     * @param  Collection<int, OutletDetail>  $points
     * @param  array{0: float, 1: float}|null  $from
     * @return array{0: VisitPlace|null, 1: float|null}
     */
    public function nearest(Collection $points, ?array $from, User $user): array
    {
        $places = $points->flatMap(fn (OutletDetail $point): Collection => VisitPlace::of($point, $user));
        $best = [$places->first(), null];

        if ($from === null) {
            return $best;
        }

        foreach ($places as $place) {
            $distance = $place->distanceFrom($from);

            if ($distance !== null && ($best[1] === null || $distance < $best[1])) {
                $best = [$place, $distance];
            }
        }

        return $best;
    }

    private function unavailable(Outlet $outlet, int $detailId): BadRequestException
    {
        $point = OutletDetail::query()->where('outlet_id', $outlet->id)->find($detailId);

        return match (true) {
            $point === null => $this->refusal('detail_not_member', 'Gerai tidak termasuk outlet ini.'),
            ! $outlet->isOperational() => $this->refusal('outlet_closed', 'Outlet sedang tutup dan tidak dapat dikunjungi.'),
            $point->operational_status !== OperationalStatus::Active => $this->refusal('detail_inactive', 'Gerai sedang tutup dan tidak dapat dikunjungi.'),
            default => $this->refusal('detail_out_of_scope', 'Gerai di luar wilayah akses Anda.'),
        };
    }

    private function outOfRadius(VisitPlace $nearest, ?float $distance): BadRequestException
    {
        $point = $nearest->point;

        if ($distance === null) {
            return $this->refusal(
                'detail_without_gps',
                'Lokasi GPS gerai belum ada. Isi lewat Koreksi Data Titik, langsung tersimpan tanpa menunggu persetujuan.',
                ['outlet_detail_id' => $point->id],
            );
        }

        return $this->refusal(
            'out_of_radius',
            sprintf('Anda berada %d m dari gerai %s, di luar radius %d m.', (int) round($distance), $point->name, $point->effectiveRadius()),
            [
                'outlet_detail_id' => $point->id,
                'distance_m' => (int) round($distance),
                'radius_m' => $point->effectiveRadius(),
            ],
        );
    }

    private function refusal(string $reason, string $message, array $data = []): BadRequestException
    {
        return (new BadRequestException($message))->withData(['reason' => $reason, ...$data]);
    }
}
