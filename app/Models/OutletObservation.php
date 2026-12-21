<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Toko tutup saat dikunjungi": a field note with evidence. It never changes a
 * point's status and never fulfils a plan; a closure request can follow it.
 */
class OutletObservation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['evidence' => 'array'];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class)->withTrashed();
    }

    public function detail(): BelongsTo
    {
        return $this->belongsTo(OutletDetail::class, 'outlet_detail_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function followUpRequest(): BelongsTo
    {
        return $this->belongsTo(OutletRequest::class, 'follow_up_request_id');
    }
}
