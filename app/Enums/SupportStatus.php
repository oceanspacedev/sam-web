<?php

namespace App\Enums;

/** Whose turn it is: the office answers an open one, the reporter an answered one. */
enum SupportStatus: string
{
    case Open = 'OPEN';
    case Answered = 'ANSWERED';
    case Done = 'DONE';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Menunggu Admin',
            self::Answered => 'Dibalas Admin',
            self::Done => 'Selesai',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Answered => 'info',
            self::Done => 'success',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $status): array => [$status->value => $status->label()])->all();
    }
}
