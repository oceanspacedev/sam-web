<?php

namespace App\Enums;

enum OutletRequestType: string
{
    case Noo = 'NOO';
    case AddDetail = 'ADD_DETAIL';
    case MoveDetail = 'MOVE_DETAIL';
    case UpdateDetail = 'UPDATE_DETAIL';
    case CloseDetail = 'CLOSE_DETAIL';
    case CloseOutlet = 'CLOSE_OUTLET';
    case ReopenDetail = 'REOPEN_DETAIL';
    case ReopenOutlet = 'REOPEN_OUTLET';
    case UpdateProfile = 'UPDATE_PROFILE';
    case UpdateLimit = 'UPDATE_LIMIT';

    /** Detail fields a request may propose for a point. */
    public const DETAIL_FIELDS = ['name', 'alamat_outlet', 'distric', 'latlong', 'radius', 'region_id', 'cluster_id'];

    /** Media a request may stage for a point, by their outlet column names. */
    public const MEDIA_FIELDS = ['poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan', 'video'];

    public const PROFILE_FIELDS = ['nama_outlet', 'nama_pemilik_outlet', 'nomer_tlp_outlet'];

    public function label(): string
    {
        return match ($this) {
            self::Noo => 'NOO',
            self::AddDetail => 'Tambah Titik',
            self::MoveDetail => 'Pindah Toko',
            self::UpdateDetail => 'Koreksi Data Titik',
            self::CloseDetail => 'Tutup Titik',
            self::CloseOutlet => 'Tutup Seluruh Outlet',
            self::ReopenDetail => 'Buka Kembali Titik',
            self::ReopenOutlet => 'Buka Kembali Outlet',
            self::UpdateProfile => 'Ubah Profil/Pemilik',
            self::UpdateLimit => 'Ubah Limit',
        };
    }

    /** The request acts on one existing point. */
    public function targetsDetail(): bool
    {
        return in_array($this, [self::MoveDetail, self::UpdateDetail, self::CloseDetail, self::ReopenDetail], true);
    }

    /** The request acts on the whole customer: the requester and approver need every point in scope. */
    public function targetsWholeOutlet(): bool
    {
        return in_array($this, [self::CloseOutlet, self::ReopenOutlet, self::UpdateProfile, self::UpdateLimit], true);
    }

    /** The proposal carries point data (and media) that can move the point to another region. */
    public function carriesDetailData(): bool
    {
        return in_array($this, [self::AddDetail, self::MoveDetail, self::UpdateDetail], true);
    }

    /** Types a NOO can be redirected to once AR finds the customer already exists. */
    public static function redirectTargets(): array
    {
        return [self::AddDetail, self::MoveDetail, self::UpdateDetail, self::ReopenDetail, self::ReopenOutlet, self::UpdateProfile];
    }

    /** @return list<self> */
    public static function outletTypes(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type !== self::Noo));
    }

    /** @return array<string, string> */
    public static function options(bool $withNoo = true): array
    {
        return collect($withNoo ? self::cases() : self::outletTypes())
            ->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])
            ->all();
    }
}
