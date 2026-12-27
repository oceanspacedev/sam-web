<?php

namespace App\Models;

use App\Enums\SupportCategory;
use App\Enums\SupportStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A question or problem for the office, sent from the app or through helpdesk. */
class SupportTicket extends Model
{
    public const FROM_APP = 'APP';

    public const FROM_HELPDESK = 'HELPDESK';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'category' => SupportCategory::class,
            'status' => SupportStatus::class,
            'reporter' => 'array',
            'device' => 'array',
            'closed_at' => 'datetime',
        ];
    }

    /** Null when it came through helpdesk, whose reporters need no account here. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class)->orderBy('id');
    }

    /** What the office may see: the reports of people it covers. */
    public function scopeVisibleTo(Builder $query, User $staff): Builder
    {
        return $staff->role?->hasFullAccess()
            ? $query
            : $query->whereHas('user', fn (Builder $reporter) => $reporter->visibleTo($staff));
    }
}
