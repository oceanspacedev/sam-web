<?php

namespace App\Enums;

/**
 * Whether a customer or one of its points still operates. Separate from the
 * old visit assessment `status_outlet` (MAINTAIN, UNMAINTAIN, UNPRODUCTIVE).
 */
enum OperationalStatus: string
{
    case Active = 'ACTIVE';
    case TemporarilyClosed = 'TEMPORARILY_CLOSED';
    case Closed = 'CLOSED';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktif',
            self::TemporarilyClosed => 'Tutup Sementara',
            self::Closed => 'Tutup Permanen',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::TemporarilyClosed => 'warning',
            self::Closed => 'danger',
        };
    }

    public static function fromClosure(string $closureType): self
    {
        return $closureType === 'TEMPORARY' ? self::TemporarilyClosed : self::Closed;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])->all();
    }
}
