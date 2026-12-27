<?php

namespace App\Services\OutletRequests;

use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

class OutletWriter
{
    /**
     * @param  array<string, mixed>  $master  outlet columns, physical columns describe the first point
     * @param  array<string, mixed>  $detail  extra columns of the first point
     */
    public function createMaster(array $master, array $detail = []): Outlet
    {
        self::assertCodeAvailable((int) $master['divisi_id'], $master['kode_outlet'] ?? null);

        try {
            $outlet = Outlet::query()->create($master);
        } catch (UniqueConstraintViolationException) {
            throw self::duplicateCode((string) $master['kode_outlet'], Outlet::findByCode((int) $master['divisi_id'], $master['kode_outlet']));
        }

        if ($detail !== []) {
            $outlet->primaryDetail()->firstOrFail()->update($detail);
        }

        return $outlet;
    }

    /** @param  array<string, mixed>  $attributes */
    public function addDetail(Outlet $outlet, array $attributes, ?User $actor, ?OutletRequest $request = null): OutletDetail
    {
        $detail = $outlet->details()->create([
            'badanusaha_id' => $outlet->badanusaha_id,
            'divisi_id' => $outlet->divisi_id,
            ...$attributes,
        ]);

        $this->archive($outlet, $detail, [], $detail->archiveSnapshot(), $actor, $request, OutletChangeArchive::ACTION_REQUEST);

        return $detail;
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateDetail(
        OutletDetail $detail,
        array $attributes,
        ?User $actor,
        ?OutletRequest $request = null,
        string $action = OutletChangeArchive::ACTION_REQUEST,
        ?array $meta = null,
    ): ?OutletChangeArchive {
        $before = $detail->archiveSnapshot();
        $detail->fill($attributes)->save();
        $outlet = $detail->outlet;

        $this->mirrorPrimary($outlet, $detail);

        return $this->archive($outlet, $detail, $before, $detail->archiveSnapshot(), $actor, $request, $action, $meta);
    }

    /** The radius is set by an admin in SAM Web, never by a request. */
    public function setRadius(OutletDetail $detail, int $radius, User $admin): ?OutletChangeArchive
    {
        return $this->updateDetail(
            $detail,
            ['radius' => $radius],
            $admin,
            action: OutletChangeArchive::ACTION_UPDATE,
            meta: ['path' => 'admin'],
        );
    }

    /** @param  array<string, mixed>  $attributes */
    public function updateMaster(
        Outlet $outlet,
        array $attributes,
        ?User $actor,
        ?OutletRequest $request = null,
        string $action = OutletChangeArchive::ACTION_REQUEST,
        ?array $meta = null,
    ): ?OutletChangeArchive {
        $divisiId = (int) ($attributes['divisi_id'] ?? $outlet->divisi_id);
        $kodeOutlet = $attributes['kode_outlet'] ?? $outlet->kode_outlet;

        if (array_key_exists('kode_outlet', $attributes) || $divisiId !== (int) $outlet->divisi_id) {
            self::assertCodeAvailable($divisiId, $kodeOutlet, $outlet->id);
        }

        $before = $outlet->changeArchiveSnapshot();

        try {
            $outlet->fill($attributes)->save();
        } catch (UniqueConstraintViolationException) {
            throw self::duplicateCode((string) $kodeOutlet, Outlet::findByCode($divisiId, $kodeOutlet, $outlet->id));
        }

        $archive = $outlet->recordChangeArchive($action, $actor, $before, $outlet->changeArchiveSnapshot(), $meta);
        $archive?->forceFill(['outlet_request_id' => $request?->id])->save();

        return $archive;
    }

    public static function assertCodeAvailable(int $divisiId, ?string $kodeOutlet, ?int $exceptOutletId = null): void
    {
        if (Outlet::codeKey($kodeOutlet) === null) {
            throw OutletRequestRuleException::because('code_required', 'Kode outlet wajib diisi.');
        }

        if ($error = self::branchCodeError($divisiId, $kodeOutlet, $exceptOutletId)) {
            throw $error;
        }

        if ($existing = Outlet::findByCode($divisiId, $kodeOutlet, $exceptOutletId)) {
            throw self::duplicateCode((string) $kodeOutlet, $existing);
        }
    }

    /** Actionable 422: the code is taken; link the request to that master instead of creating a second one. */
    public static function duplicateCode(string $kodeOutlet, ?Outlet $existing): OutletRequestRuleException
    {
        return OutletRequestRuleException::because(
            'duplicate_code',
            "Kode outlet {$kodeOutlet} sudah dipakai di divisi ini (termasuk outlet yang tutup). "
                .'Gunakan kode lain, atau alihkan pengajuan ke master tersebut (Tambah Cabang, Pindah Alamat, Betulkan Data, Buka Lagi) atau tandai Duplikat.',
            [
                'kode_outlet' => $kodeOutlet,
                'existing_outlet_id' => $existing?->id,
                'suggested_actions' => ['REDIRECT', 'DUPLICATE'],
            ],
        );
    }

    public static function branchCodeError(int $division, ?string $code, ?int $exceptId = null): ?OutletRequestRuleException
    {
        $base = Outlet::branchBaseCode($code);
        if ($base === null) {
            return null;
        }

        if ($exceptId !== null) {
            $current = Outlet::query()->whereKey($exceptId)->where('divisi_id', $division)->value('kode_outlet');
            if (Outlet::codeKey($current) === Outlet::codeKey($code)) {
                return null;
            }
        }

        $master = Outlet::findByCode($division, $base);
        $help = match (true) {
            $master === null => "Periksa kode induk {$base} sebelum mengajukan Tambah Cabang.",
            $master->trashed() || ! $master->isOperational() => "Periksa status outlet {$base} sebelum mengajukan Tambah Cabang.",
            default => "Buka outlet {$base} lalu ajukan Tambah Cabang.",
        };

        return OutletRequestRuleException::because(
            'branch_code',
            "Akhiran -CB dengan angka dicadangkan untuk kode cabang lama. {$help}",
            [
                'kode_outlet' => $code,
                'base_code' => $base,
                'existing_outlet_id' => $master?->id,
                'suggested_actions' => ['ADD_DETAIL'],
            ],
        );
    }

    private function mirrorPrimary(Outlet $outlet, OutletDetail $detail): void
    {
        if ((int) OutletDetail::query()->where('outlet_id', $outlet->id)->min('id') !== (int) $detail->id) {
            return;
        }

        $outlet->forceFill($detail->only(OutletDetail::MASTER_MIRROR_FIELDS))->saveQuietly();
    }

    private function archive(
        Outlet $outlet,
        OutletDetail $detail,
        array $before,
        array $after,
        ?User $actor,
        ?OutletRequest $request,
        string $action,
        ?array $meta = null,
    ): ?OutletChangeArchive {
        $changed = array_keys(array_filter($after, fn ($value, $field) => ($before[$field] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return null;
        }

        return OutletChangeArchive::query()->create([
            'outlet_id' => $outlet->id,
            'outlet_detail_id' => $detail->id,
            'outlet_request_id' => $request?->id,
            'kode_outlet' => $outlet->kode_outlet,
            'action' => $action,
            'actor_user_id' => $actor?->id,
            'actor_name' => $actor?->nama_lengkap,
            'old_values' => $before,
            'new_values' => $after,
            'changed_fields' => array_values($changed),
            'request_meta' => $meta ?? ($request ? ['outlet_request_type' => $request->type->value] : null),
        ]);
    }
}
