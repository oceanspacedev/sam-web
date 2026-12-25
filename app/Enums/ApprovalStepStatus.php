<?php

namespace App\Enums;

enum ApprovalStepStatus: string
{
    case Waiting = 'WAITING';
    case Pending = 'PENDING';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    case Revision = 'REVISION';
    case Redirected = 'REDIRECTED';
    case Duplicate = 'DUPLICATE';
    case Cancelled = 'CANCELLED';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Menunggu tahap sebelumnya',
            self::Pending => 'Menunggu keputusan',
            self::Approved => 'Disetujui',
            self::Rejected => 'Ditolak',
            self::Revision => 'Dikembalikan',
            self::Redirected => 'Dialihkan',
            self::Duplicate => 'Duplikat',
            self::Cancelled => 'Tidak diproses',
        };
    }
}
