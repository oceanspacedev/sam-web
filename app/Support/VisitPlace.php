<?php

namespace App\Support;

use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * One location a point may be visited at: where it is registered, or where an
 * undecided request moves it to.
 */
final readonly class VisitPlace
{
    /** @param  OutletDetail  $point  the point as it is at this place: a move brings its own address and area */
    private function __construct(public OutletDetail $point, private ?OutletRequest $move) {}

    /**
     * The registered location first, then every new one that stays within the
     * areas of the visitor. $point itself is one the visitor can access.
     *
     * @return Collection<int, self>
     */
    public static function of(OutletDetail $point, User $visitor): Collection
    {
        return collect([new self($point, null)])->concat(
            $point->moveRequests
                ->map(fn (OutletRequest $move): self => new self(self::moved($point, $move), $move))
                ->filter(fn (self $place): bool => $place->point->isVisibleTo($visitor)),
        );
    }

    /**
     * The locations a point may be visited at besides its registered one.
     *
     * @return list<array{latlong: ?string, alamat_outlet: ?string, distric: ?string}>
     */
    public static function proposedFor(OutletDetail $point, User $visitor): array
    {
        return self::of($point, $visitor)->skip(1)
            ->map(fn (self $place): array => $place->point->only(['latlong', 'alamat_outlet', 'distric']))
            ->values()->all();
    }

    /** @param  array{0: float, 1: float}  $from */
    public function distanceFrom(array $from): ?float
    {
        $coordinates = OutletDetail::parseLatlong($this->point->latlong);

        return $coordinates === null ? null : OutletDetail::distanceMeters($from, $coordinates);
    }

    /** @param  array{0: float, 1: float}  $from */
    public function contains(array $from): bool
    {
        if ($this->point->radius === 0) {
            return true;
        }

        $distance = $this->distanceFrom($from);

        return $distance !== null && $distance <= $this->point->radius;
    }

    /** The undecided request a visit here depends on. */
    public function undecidedRequest(): ?OutletRequest
    {
        return $this->move ?? $this->point->undecidedSource();
    }

    private static function moved(OutletDetail $point, OutletRequest $move): OutletDetail
    {
        $location = Arr::only($move->payload, ['latlong', 'alamat_outlet', 'distric', 'region_id', 'cluster_id']);
        $moved = (clone $point)->forceFill($location);

        return isset($location['region_id']) ? $moved->unsetRelation('region')->unsetRelation('cluster') : $moved;
    }
}
