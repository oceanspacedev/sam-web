<?php

namespace App\Enums;

enum LimitMode: string
{
    /** One approved amount on the master, shared by every point. */
    case Shared = 'SHARED';

    /** Each point carries its own approved amount. */
    case PerDetail = 'PER_DETAIL';

    public function label(): string
    {
        return match ($this) {
            self::Shared => 'Limit bersama',
            self::PerDetail => 'Limit per titik',
        };
    }
}
