<?php

namespace App\Enums;

enum LimitMode: string
{
    case Shared = 'SHARED';

    case PerDetail = 'PER_DETAIL';

    public function label(): string
    {
        return match ($this) {
            self::Shared => 'Limit bersama',
            self::PerDetail => 'Limit per titik',
        };
    }
}
