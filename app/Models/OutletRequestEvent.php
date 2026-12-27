<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutletRequestEvent extends Model
{
    public const UPDATED_AT = null;

    /** Same words as the history in SAM App (EVENT_LABELS). */
    private const LABELS = [
        'DRAFT_SAVED' => 'Draf disimpan',
        'SUBMITTED' => 'Diajukan',
        'APPLIED_DIRECTLY' => 'Data kosong diisi, langsung tersimpan',
        'BLANKS_FILLED' => 'Data yang masih kosong langsung tersimpan',
        'RESUBMITTED' => 'Dikirim ulang setelah perbaikan',
        'STEP_APPROVED' => 'Tahap disetujui',
        'APPROVED' => 'Disetujui dan diterapkan',
        'REVISION_REQUESTED' => 'Dikembalikan untuk perbaikan',
        'REQUESTER_LEFT' => 'Kembali ke pemeriksa',
        'REJECTED' => 'Ditolak',
        'CANCELLED' => 'Dibatalkan',
        'REDIRECTED' => 'Dialihkan ke outlet yang ada',
        'DUPLICATE' => 'Ditandai duplikat',
        'TERMS_SET' => 'Kode outlet diisi',
        'LEGACY_CONFIRMED' => 'Dikonfirmasi lewat alur lama',
        'STALE_REFRESHED' => 'Data outlet berubah, perlu diperiksa ulang',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public function label(): string
    {
        return self::LABELS[$this->event] ?? $this->event;
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(OutletRequest::class, 'outlet_request_id');
    }
}
