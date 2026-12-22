<?php

namespace App\Enums;

enum OutletRequestStatus: string
{
    case Draft = 'DRAFT';
    case Pending = 'PENDING';
    case Revision = 'REVISION';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    case Cancelled = 'CANCELLED';
    case Redirected = 'REDIRECTED';
    case Duplicate = 'DUPLICATE';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::Pending => 'Menunggu Persetujuan',
            self::Revision => 'Perlu Perbaikan',
            self::Approved => 'Disetujui',
            self::Rejected => 'Ditolak',
            self::Cancelled => 'Dibatalkan',
            self::Redirected => 'Dialihkan',
            self::Duplicate => 'Duplikat',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Pending => 'warning',
            self::Revision => 'info',
            self::Approved => 'success',
            self::Rejected => 'danger',
            self::Cancelled, self::Redirected, self::Duplicate => 'gray',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Draft, self::Pending, self::Revision];
    }

    /**
     * Submitted and still without a final decision. Field work may already
     * rely on such a request; a draft has not been sent, so it never counts.
     *
     * @return list<self>
     */
    public static function undecided(): array
    {
        return [self::Pending, self::Revision];
    }

    public function isUndecided(): bool
    {
        return in_array($this, self::undecided(), true);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])->all();
    }
}
