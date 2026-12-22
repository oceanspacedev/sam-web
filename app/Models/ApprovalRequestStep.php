<?php

namespace App\Models;

use App\Enums\ApprovalStepStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalRequestStep extends Model
{
    /** Days a role's step waits before the roles above it may decide it too. */
    public const ESCALATION_DAYS = 2;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (self $step): void {
            if ($step->isDirty('status') && $step->status === ApprovalStepStatus::Pending) {
                $step->pending_since = now();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => ApprovalStepStatus::class,
            'decided_at' => 'datetime',
            'pending_since' => 'datetime',
        ];
    }

    /**
     * Steps of the user's own role, and those of the roles below it that have
     * waited too long. {@see isAssignedTo()} is the same rule for one step.
     */
    public function scopeAssignedTo(Builder $query, User $user): Builder
    {
        return $query
            ->where('approval_request_steps.role_id', $user->role_id)
            ->orWhere(fn (Builder $overdue) => $overdue
                ->whereIn('approval_request_steps.role_id', $user->role?->descendantIds() ?? [])
                ->where('approval_request_steps.status', ApprovalStepStatus::Pending->value)
                ->where('approval_request_steps.pending_since', '<=', self::escalationCutoff()));
    }

    public function isAssignedTo(User $user): bool
    {
        if ($this->role_id === null) {
            return false;
        }

        return (int) $this->role_id === (int) $user->role_id
            || ($this->isEscalated() && in_array((int) $this->role_id, $user->role?->descendantIds() ?? [], true));
    }

    public function isEscalated(): bool
    {
        return $this->role_id !== null
            && $this->status === ApprovalStepStatus::Pending
            && $this->pending_since?->lte(self::escalationCutoff()) === true;
    }

    public function waitingLabel(): string
    {
        return 'Menunggu '.$this->role_name.($this->isEscalated() ? ' atau atasannya' : '');
    }

    private static function escalationCutoff(): CarbonInterface
    {
        return now()->subDays(self::ESCALATION_DAYS);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(OutletRequest::class, 'outlet_request_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
