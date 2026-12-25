<?php

namespace App\Enums;

use Filament\Support\Icons\Heroicon;

/** What a notification about an outlet request tells its reader. */
enum OutletRequestNotice: string
{
    case Decide = 'DECIDE';
    case Overdue = 'OVERDUE';
    case Revise = 'REVISE';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    case Redirected = 'REDIRECTED';
    case Duplicate = 'DUPLICATE';

    /** How the request ended for its requester, if this request event ends it. */
    public static function outcomeOf(string $event): ?self
    {
        return match ($event) {
            'APPROVED' => self::Approved,
            'REJECTED' => self::Rejected,
            'REDIRECTED' => self::Redirected,
            'DUPLICATE' => self::Duplicate,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Decide => 'Perlu persetujuan',
            self::Overdue => 'Belum diputuskan',
            self::Revise => 'Perlu diperbaiki',
            self::Approved => 'Disetujui',
            self::Rejected => 'Ditolak',
            self::Redirected => 'Dialihkan',
            self::Duplicate => 'Duplikat',
        };
    }

    /** Stays unread until the request moves on, however often it is opened. */
    public function isTask(): bool
    {
        return in_array($this, [self::Decide, self::Overdue, self::Revise], true);
    }

    /** A request is announced once. That it still waits is only shown in the bell. */
    public function goesToPhone(): bool
    {
        return $this !== self::Overdue;
    }

    /** Good news and follow-ups that need nothing go by push only. */
    public function goesToWhatsApp(): bool
    {
        return in_array($this, [self::Decide, self::Revise, self::Rejected], true);
    }

    public function icon(): Heroicon
    {
        return match ($this) {
            self::Decide => Heroicon::OutlinedClipboardDocumentCheck,
            self::Overdue => Heroicon::OutlinedClock,
            self::Revise => Heroicon::OutlinedPencilSquare,
            self::Approved => Heroicon::OutlinedCheckCircle,
            self::Rejected => Heroicon::OutlinedXCircle,
            self::Redirected => Heroicon::OutlinedArrowUturnRight,
            self::Duplicate => Heroicon::OutlinedDocumentDuplicate,
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Decide, self::Revise => 'warning',
            self::Overdue, self::Rejected => 'danger',
            self::Approved => 'success',
            self::Redirected, self::Duplicate => 'gray',
        };
    }
}
