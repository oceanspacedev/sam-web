<?php

namespace App\Models;

use App\Enums\ApprovalStepStatus;
use App\Services\OutletRequests\ApprovalRouteResolver;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Support\SalesHierarchy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalRequestStep extends Model
{
    /** Days a step waits before the roles or superiors above may decide it too. */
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
            'by_superior' => 'boolean',
        ];
    }

    /**
     * Steps of the user's own role, and those of the roles below it that have
     * waited too long. {@see isAssignedTo()} is the same rule for one step.
     */
    public function scopeAssignedTo(Builder $query, User $user): Builder
    {
        return $query
            ->where('approval_request_steps.by_superior', false)
            ->where(fn (Builder $mine) => $mine
                ->where('approval_request_steps.role_id', $user->role_id)
                ->orWhere(fn (Builder $overdue) => $overdue
                    ->whereIn('approval_request_steps.role_id', $user->role?->descendantIds() ?? [])
                    ->where('approval_request_steps.status', ApprovalStepStatus::Pending->value)
                    ->where('approval_request_steps.pending_since', '<=', self::cutoff())));
    }

    /**
     * Steps of the requester's superior that $user may decide by now.
     * {@see isTurnOf()} is the same rule for one step.
     */
    public function scopeTurnOf(Builder $query, User $user): Builder
    {
        $waiting = fn (Builder $steps): Builder => $steps
            ->where('approval_request_steps.by_superior', true)
            ->where('approval_request_steps.status', ApprovalStepStatus::Pending->value);
        $levels = $waiting(self::query())->distinct()->pluck('role_id');

        return $waiting($query)->where(function (Builder $turns) use ($levels, $user): void {
            $turns->whereRaw('1 = 0');

            foreach ($levels as $level) {
                foreach (self::requestersByTurn($user, $level) as $turn => $requesterIds) {
                    $turns->orWhere(fn (Builder $step) => $step
                        ->where('approval_request_steps.role_id', $level)
                        ->whereIn('outlet_requests.requested_by_id', $requesterIds)
                        ->where('approval_request_steps.pending_since', '<=', self::cutoff($turn)));
                }
            }
        });
    }

    /** @return array<int, list<int>> turn => whose requests $user may decide from that turn on */
    private static function requestersByTurn(User $user, ?int $level): array
    {
        $hierarchy = app(SalesHierarchy::class);
        $standsIn = $user->can(OutletRequestAuthority::DECIDE);
        $requesters = [];

        foreach ($hierarchy->userIds() as $requesterId) {
            $turn = self::turnIn($hierarchy->deciderIds($requesterId, $level), $user->id, $standsIn);

            if ($turn !== null) {
                $requesters[$turn][] = $requesterId;
            }
        }

        return $requesters;
    }

    public function isAssignedTo(User $user): bool
    {
        if ($this->by_superior || $this->role_id === null) {
            return false;
        }

        return (int) $this->role_id === (int) $user->role_id
            || ($this->isEscalated() && in_array((int) $this->role_id, $user->role?->descendantIds() ?? [], true));
    }

    /**
     * The requester's own superior decides first, from the step's level (its
     * role) up when it has one. Every ESCALATION_DAYS the
     * next one up may decide too, and after the last one AR.
     */
    public function isTurnOf(User $user): bool
    {
        $turn = $this->turnOf($user);

        return $turn !== null && $this->hasWaited($turn);
    }

    /** Whether $user may decide only because the step has waited, and not from the start. */
    public function isLateTurnOf(User $user): bool
    {
        return $this->by_superior
            ? $this->turnOf($user) > 0 && $this->isTurnOf($user)
            : (int) $this->role_id !== (int) $user->role_id && $this->isAssignedTo($user);
    }

    private function turnOf(User $user): ?int
    {
        return $this->by_superior
            ? self::turnIn($this->superiorIds(), $user->id, $user->can(OutletRequestAuthority::DECIDE))
            : null;
    }

    public function isEscalated(): bool
    {
        return $this->role_id !== null && $this->hasWaited(1);
    }

    /** Who decides or decided, in short. A superior can still be set, or leave, while the step waits. */
    public function roleLabel(): string
    {
        return $this->by_superior && $this->decided_at === null && $this->superiorIds() === [] ? ApprovalRouteResolver::DEFAULT_LABEL : $this->role_name;
    }

    public function waitingLabel(): string
    {
        if (! $this->by_superior) {
            return 'Menunggu '.$this->role_name.($this->isEscalated() ? ' atau atasannya' : '');
        }

        $superiors = $this->superiorIds();
        $names = collect($superiors)
            ->filter(fn (int $id, int $turn): bool => $this->hasWaited($turn))
            ->map(fn (int $id): string => app(SalesHierarchy::class)->nameOf($id).' (atasan)')
            ->when($this->hasWaited(count($superiors)), fn ($names) => $names->push(ApprovalRouteResolver::DEFAULT_LABEL));

        return 'Menunggu '.$names->implode(' atau ');
    }

    /** @return list<int> those who may decide a step of the reporting line, nearest first */
    public function superiorIds(): array
    {
        return app(SalesHierarchy::class)->deciderIds((int) $this->request->requested_by_id, $this->role_id);
    }

    /** @param  list<int>  $superiors */
    private static function turnIn(array $superiors, int $userId, bool $standsIn): ?int
    {
        $turn = array_search($userId, $superiors, true);

        return match (true) {
            $turn !== false => $turn,
            $standsIn => count($superiors),
            default => null,
        };
    }

    private function hasWaited(int $turns): bool
    {
        return $this->status === ApprovalStepStatus::Pending
            && ($turns === 0 || $this->pending_since?->lte(self::cutoff($turns)) === true);
    }

    public static function cutoff(int $turns = 1): CarbonInterface
    {
        return now()->subDays(self::ESCALATION_DAYS * $turns);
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
