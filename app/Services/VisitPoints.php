<?php

namespace App\Services;

use App\Enums\OperationalStatus;
use App\Exceptions\Api\BadRequestException;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Which point (gerai) of a master a sales visits. Plans stay on the master;
 * the visit records the point actually visited. The point must belong to the
 * master, be in the sales' scope, be active, and contain the check-in GPS.
 */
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
            ->with(['region', 'cluster'])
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
     * The point a check-in binds to. With `outlet_detail_id` the point is
     * checked; without it (older apps) it is used only when exactly one
     * visitable point contains the GPS. Never a guess between several.
     */
    public function forCheckin(User $user, Outlet $outlet, mixed $detailId, string $latlongIn): OutletDetail
    {
        $from = OutletDetail::parseLatlong($latlongIn)
            ?? throw $this->refusal('invalid_gps', 'Lokasi check-in tidak valid.');
        $points = $this->visitable($user, $outlet);

        if (filled($detailId)) {
            $point = $points->firstWhere('id', (int) $detailId) ?? throw $this->unavailable($outlet, (int) $detailId);

            return $this->assertInRadius($point, $from);
        }

        if ($points->isEmpty()) {
            throw $this->refusal('no_active_detail', 'Tidak ada gerai aktif outlet ini yang dapat Anda kunjungi.');
        }

        $inRadius = $points->filter(fn (OutletDetail $point): bool => $this->within($point, $from));

        if ($inRadius->count() === 1) {
            return $inRadius->first();
        }

        if ($inRadius->count() > 1) {
            throw $this->refusal(
                'detail_ambiguous',
                'Ada beberapa gerai outlet ini di lokasi Anda. Perbarui aplikasi lalu pilih gerai yang dikunjungi.',
                ['details' => $inRadius->map(fn (OutletDetail $point) => ['id' => $point->id, 'name' => $point->name])->values()->all()],
            );
        }

        [$nearest, $distance] = $this->nearest($points, $from);

        throw $this->outOfRadius($nearest, $distance);
    }

    /**
     * The visitable point closest to a location, with its distance in meters.
     * Points without usable GPS come last; with no location, the first point.
     *
     * @param  Collection<int, OutletDetail>  $points
     * @param  array{0: float, 1: float}|null  $from
     * @return array{0: OutletDetail|null, 1: float|null}
     */
    public function nearest(Collection $points, ?array $from): array
    {
        $best = [$points->first(), null];

        if ($from === null) {
            return $best;
        }

        foreach ($points as $point) {
            $coordinates = $point->coordinates();

            if ($coordinates === null) {
                continue;
            }

            $distance = OutletDetail::distanceMeters($from, $coordinates);

            if ($best[1] === null || $distance < $best[1]) {
                $best = [$point, $distance];
            }
        }

        return $best;
    }

    private function assertInRadius(OutletDetail $point, array $from): OutletDetail
    {
        $coordinates = $point->coordinates()
            ?? throw $this->refusal('detail_without_gps', 'Lokasi GPS gerai belum ada. Ajukan Koreksi Data Titik terlebih dahulu.', ['outlet_detail_id' => $point->id]);
        $distance = OutletDetail::distanceMeters($from, $coordinates);

        if ($distance > $point->effectiveRadius()) {
            throw $this->outOfRadius($point, $distance);
        }

        return $point;
    }

    private function within(OutletDetail $point, array $from): bool
    {
        $coordinates = $point->coordinates();

        return $coordinates !== null && OutletDetail::distanceMeters($from, $coordinates) <= $point->effectiveRadius();
    }

    /** Explains why a named point cannot be visited, without revealing points outside the scope. */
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

    private function outOfRadius(?OutletDetail $point, ?float $distance): BadRequestException
    {
        return $this->refusal(
            'out_of_radius',
            $distance === null
                ? 'Lokasi GPS gerai belum ada. Ajukan Koreksi Data Titik terlebih dahulu.'
                : sprintf('Anda berada %d m dari gerai %s, di luar radius %d m.', (int) round($distance), $point?->name, $point?->effectiveRadius()),
            [
                'outlet_detail_id' => $point?->id,
                'distance_m' => $distance === null ? null : (int) round($distance),
                'radius_m' => $point?->effectiveRadius(),
            ],
        );
    }

    private function refusal(string $reason, string $message, array $data = []): BadRequestException
    {
        return (new BadRequestException($message))->withData(['reason' => $reason, ...$data]);
    }
}
