<?php

namespace App\Services\OutletRequests;

use App\Exceptions\Api\BadRequestException;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Models\OutletDetail;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The direct writes that stay outside the request queue: resetting a point's
 * data or GPS, and restoring what such a write archived. They act on one
 * point and the owner fields only, never on code, organisation, limit or
 * operational status, so they cannot move, reopen or re-code an outlet.
 * Callers hold a lock on the outlet.
 */
class OutletMaintenance
{
    public const RESETS_PER_YEAR = 4;

    public const RESET_COOLDOWN_DAYS = 30;

    /** Archive actions a restore may undo. A request's result is undone by a new request. */
    public const RESTORABLE_ACTIONS = [
        OutletChangeArchive::ACTION_UPDATE,
        OutletChangeArchive::ACTION_RESET_DATA,
        OutletChangeArchive::ACTION_RESET_LOCATION,
        OutletChangeArchive::ACTION_RESTORE,
    ];

    /** What resets change, and so all a restore may write back. */
    private const POINT_FIELDS = ['alamat_outlet', 'latlong', ...OutletDetail::MEDIA_FIELDS];

    private const OWNER_FIELDS = ['nama_pemilik_outlet', 'nomer_tlp_outlet', 'poto_ktp'];

    public function __construct(private OutletWriter $writer) {}

    /**
     * The point a legacy call acts on: the one named, or the only point the
     * caller can access. Never a guess between several.
     *
     * @param  Collection<int, OutletDetail>  $accessible
     */
    public static function pointFor(Collection $accessible, mixed $detailId): OutletDetail
    {
        if (filled($detailId)) {
            return $accessible->firstWhere('id', (int) $detailId)
                ?? throw OutletRequestRuleException::because('detail_required', 'Pilih titik milik outlet ini yang dapat Anda akses.');
        }

        if ($accessible->count() === 1) {
            return $accessible->first();
        }

        throw OutletRequestRuleException::because(
            'detail_required',
            'Outlet ini memiliki beberapa titik. Pilih titik yang diubah (outlet_detail_id).',
            ['details' => $accessible->map(fn (OutletDetail $detail) => ['id' => $detail->id, 'name' => $detail->name])->values()->all()],
        );
    }

    /**
     * Clears the point's address, GPS and photos (KTP kept). A full data reset
     * of a single-point outlet also clears the owner, as before; on a
     * multi-point outlet the owner belongs to every point and stays.
     */
    public function reset(Outlet $outlet, OutletDetail $point, User $actor, bool $locationOnly, ?array $meta = null): ?OutletChangeArchive
    {
        $action = $locationOnly ? OutletChangeArchive::ACTION_RESET_LOCATION : OutletChangeArchive::ACTION_RESET_DATA;
        [$now, $count] = $this->enforceResetLimits($outlet, $locationOnly ? 'Reset lokasi outlet' : 'Reset data outlet');
        $counters = ['last_reset_at' => $now, 'reset_count_yearly' => $count + 1];
        $cleared = ['alamat_outlet' => '-', 'latlong' => null, ...array_fill_keys(OutletDetail::MEDIA_FIELDS, null)];

        if ($this->isOnlyPoint($outlet, $point)) {
            $owner = $locationOnly ? [] : ['nama_pemilik_outlet' => null, 'nomer_tlp_outlet' => null];

            return $this->writeMaster($outlet, [...$cleared, ...$owner, ...$counters], $actor, $action, $meta);
        }

        $archive = $this->writer->updateDetail($point, $cleared, $actor, null, $action, $meta);
        $outlet->forceFill($counters)->save();

        return $archive;
    }

    /** Writes back the point and owner values an archive holds; the reset counters stay. */
    public function restore(Outlet $outlet, OutletChangeArchive $archive, User $actor, ?array $meta = null): ?OutletChangeArchive
    {
        if (! in_array($archive->action, self::RESTORABLE_ACTIONS, true)) {
            throw OutletRequestRuleException::because(
                'archive_not_restorable',
                'Perubahan dari pengajuan atau persetujuan tidak dapat dipulihkan langsung. Ajukan perubahan baru.',
            );
        }

        $old = $archive->old_values ?? [];
        $point = $archive->outlet_detail_id
            ? $outlet->details()->whereKey($archive->outlet_detail_id)->first()
            : null;

        if ($archive->outlet_detail_id && ! $point) {
            throw OutletRequestRuleException::because('detail_required', 'Titik arsip ini tidak ditemukan.');
        }

        $restored = $point
            ? $this->writer->updateDetail($point, Arr::only($old, self::POINT_FIELDS), $actor, null, OutletChangeArchive::ACTION_RESTORE, $meta)
            : $this->writeMaster($outlet, Arr::only($old, [...self::POINT_FIELDS, ...self::OWNER_FIELDS]), $actor, OutletChangeArchive::ACTION_RESTORE, $meta);

        $restored?->forceFill(['restored_from_id' => $archive->id])->save();
        $archive->forceFill(['restored_by_user_id' => $actor->id, 'restored_at' => now()])->save();

        return $restored;
    }

    /**
     * Enforces the reset cooldown and yearly cap kept on the master.
     *
     * @return array{0: CarbonInterface, 1: int} now and the normalised yearly count
     */
    public function enforceResetLimits(Outlet $outlet, string $actionLabel): array
    {
        $now = now();
        $lastResetAt = $outlet->last_reset_at;
        $count = (int) $outlet->reset_count_yearly;

        if ($lastResetAt && $lastResetAt->diffInDays($now) < self::RESET_COOLDOWN_DAYS) {
            throw (new BadRequestException(sprintf('%s hanya dapat dilakukan setiap %d hari', $actionLabel, self::RESET_COOLDOWN_DAYS)))
                ->withData([
                    'last_reset_at' => $lastResetAt,
                    'next_allowed_at' => $lastResetAt->copy()->addDays(self::RESET_COOLDOWN_DAYS),
                    'reset_count_yearly' => $count,
                    'max_resets_per_year' => self::RESETS_PER_YEAR,
                ]);
        }

        if ($lastResetAt && $lastResetAt->year !== $now->year) {
            $count = 0;
        }

        if ($count >= self::RESETS_PER_YEAR) {
            throw (new BadRequestException(sprintf('%s maksimal %d kali dalam setahun', $actionLabel, self::RESETS_PER_YEAR)))
                ->withData([
                    'last_reset_at' => $lastResetAt,
                    'reset_count_yearly' => $count,
                    'max_resets_per_year' => self::RESETS_PER_YEAR,
                    'next_reset_window_start' => $now->copy()->startOfYear()->addYear(),
                ]);
        }

        return [$now, $count];
    }

    private function isOnlyPoint(Outlet $outlet, OutletDetail $point): bool
    {
        return ! OutletDetail::query()->where('outlet_id', $outlet->id)->whereKeyNot($point->id)->exists();
    }

    /**
     * A single-point outlet keeps master archives, as before: the observer
     * mirrors the physical columns onto its point.
     */
    private function writeMaster(Outlet $outlet, array $values, User $actor, string $action, ?array $meta): ?OutletChangeArchive
    {
        $before = $outlet->changeArchiveSnapshot();
        $outlet->forceFill($values)->save();

        return $outlet->recordChangeArchive($action, $actor, $before, $outlet->changeArchiveSnapshot(), $meta);
    }
}
