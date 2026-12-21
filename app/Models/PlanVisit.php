<?php

namespace App\Models;

use App\Exceptions\PlanVisitRuleException;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class PlanVisit extends Model
{
    use HasFactory;
    use SoftDeletes;

    /**
     * Unique period key: (user_id, visitable_type, visitable_id, schedule_scope, period_start).
     *
     * Soft-deleted rows still occupy that key — restore/reuse instead of inserting a duplicate.
     *
     * One active plan per (user_id, visitable_type, visitable_id) per ISO week:
     * the observer checks it on create, restore and moves.
     */
    protected $guarded = [
        'id',
    ];

    protected $hidden = [
        'deleted_at',
    ];

    /** Sales created the plan for themself from the mobile app. */
    public const SOURCE_APP = 'app';

    /** Created from the admin web form. */
    public const SOURCE_WEB = 'web';

    /** Created by an Excel import on the admin web. */
    public const SOURCE_IMPORT = 'import';

    public const SOURCES = [self::SOURCE_APP, self::SOURCE_WEB, self::SOURCE_IMPORT];

    /** Columns that record who made a plan; kept when an existing active plan is updated. */
    public const ORIGIN_COLUMNS = ['created_by', 'source'];

    /** Columns that place a plan: one sales, one target, one period. */
    public const PERIOD_KEY = ['user_id', 'visitable_type', 'visitable_id', 'schedule_scope', 'period_start'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'realized_at' => 'datetime',
            'review_flagged_at' => 'datetime',
            'merged_at' => 'datetime',
        ];
    }

    /** The master plan a converted prospect plan was merged into, if the week had one. */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_plan_id')->withTrashed();
    }

    /** Plans that count as their own target: not merged into another. */
    public function scopeNotMerged(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('merged_at'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by')->withTrashed();
    }

    /**
     * 'self' when the sales made the plan for themself, 'assigned' when someone else
     * (or the admin web / import) set it, null when the origin was never recorded.
     */
    public function origin(): ?string
    {
        if ($this->created_by !== null) {
            return (int) $this->created_by === (int) $this->user_id ? 'self' : 'assigned';
        }

        if (in_array($this->source, [self::SOURCE_WEB, self::SOURCE_IMPORT], true)) {
            return 'assigned';
        }

        return $this->source === self::SOURCE_APP ? 'self' : null;
    }

    /** Set by management on the admin web (form or import) for this user. */
    public function isAssignedByManagement(): bool
    {
        return $this->origin() === 'assigned'
            || in_array($this->source, [self::SOURCE_WEB, self::SOURCE_IMPORT], true);
    }

    /**
     * Whether the plan's owner may delete it from the mobile app. Only plans the
     * sales made themself in the app, and only before their period starts.
     * Plans with no recorded origin keep the old rule: daily yes, weekly no.
     */
    public function canBeDeletedFromApp(?Carbon $now = null): bool
    {
        if ($this->realized_at || $this->isAssignedByManagement()) {
            return false;
        }

        if ($this->source === null && $this->isWeekly()) {
            return false;
        }

        $start = $this->period_start ?? ($this->tanggal_visit ? Carbon::parse($this->tanggal_visit) : null);

        if (! $start) {
            return false;
        }

        $today = ($now ?? now())->copy()->startOfDay();

        return Carbon::parse($start)->startOfDay()->gt($today);
    }

    public function visitable(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    public function isOutletVisit(): bool
    {
        return $this->visitable_type === Outlet::class;
    }

    public function isRegisterVisit(): bool
    {
        return $this->visitable_type === Register::class;
    }

    /**
     * Backward-compat: load outlet relation via visitable when it's an Outlet.
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'visitable_id')
            ->withTrashed();
    }

    public function realizedVisit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'realized_visit_id')->withTrashed();
    }

    public function scopeUnrealized(Builder $query): Builder
    {
        return $query->whereNull('realized_at');
    }

    public function markAsRealized(?Visit $visit = null, ?Carbon $timestamp = null): void
    {
        $this->forceFill([
            'realized_at' => $timestamp ?? now(),
            'realized_visit_id' => $visit?->id,
        ])->save();
    }

    public function clearRealization(): void
    {
        $this->forceFill([
            'realized_at' => null,
            'realized_visit_id' => null,
        ])->save();
    }

    public static function periodKeyExists(
        int $userId,
        string $visitableType,
        int $visitableId,
        string $scheduleScope,
        Carbon|string $periodStart,
        ?int $exceptId = null,
    ): bool {
        return static::queryForPeriodKey($userId, $visitableType, $visitableId, $scheduleScope, $periodStart)
            ->when($exceptId, fn (Builder $query) => $query->where('id', '!=', $exceptId))
            ->sharedLock()
            ->first(['id']) !== null;
    }

    /**
     * @return Builder<static>
     */
    public static function queryForPeriodKey(
        int $userId,
        string $visitableType,
        int $visitableId,
        string $scheduleScope,
        Carbon|string $periodStart,
    ): Builder {
        $periodStart = $periodStart instanceof Carbon
            ? $periodStart->toDateString()
            : Carbon::parse($periodStart)->toDateString();

        return static::withTrashed()
            ->where('user_id', $userId)
            ->where('visitable_type', $visitableType)
            ->where('visitable_id', $visitableId)
            ->where('schedule_scope', $scheduleScope)
            ->whereDate('period_start', $periodStart);
    }

    /**
     * Restore a soft-deleted plan that occupies the unique period key, clearing prior realization.
     */
    public function restoreForReuse(array $attributes = []): static
    {
        $this->forceFill(array_merge($attributes, [
            'realized_at' => null,
            'realized_visit_id' => null,
            'deleted_by' => null,
        ]));
        $this->restore();

        return $this;
    }

    /**
     * A plan stays on the master, and only for a master that can be visited:
     * the outlet is active and has an active point. Plans whose sales lose
     * every accessible point are flagged for review instead (PlanFollowUp).
     * A prospect is planned only while it is still an open prospect.
     */
    public function assertTargetVisitable(): void
    {
        if ($this->trashed() || ! $this->visitable_id) {
            return;
        }

        if ($this->visitable_type === Register::class) {
            $refusal = Register::query()->find($this->visitable_id)?->prospectRefusal();

            if ($refusal !== null) {
                throw PlanVisitRuleException::prospectUnavailable($refusal);
            }

            return;
        }

        if ($this->visitable_type !== Outlet::class) {
            return;
        }

        $outlet = Outlet::query()->find($this->visitable_id);

        if (! $outlet || ! $outlet->isOperational()) {
            throw PlanVisitRuleException::noVisitablePoint($this);
        }

        $points = $outlet->details()->active();
        if ((! $this->exists && $this->source !== null) || $this->isDirty('deleted_at')) {
            $points->visibleTo($this->user()->with('role')->firstOrFail());
        }

        if (! $points->exists()) {
            throw PlanVisitRuleException::noVisitablePoint($this);
        }
    }

    public function assertPlacementAllowed(bool $checkVisits = true): void
    {
        if ($this->trashed() || ! $this->user_id || ! $this->visitable_type || ! $this->visitable_id || ! $this->period_start) {
            return;
        }

        $monday = $this->period_start->copy()->startOfWeek(Carbon::MONDAY);
        $sunday = $monday->copy()->addDays(6);
        $target = [
            'user_id' => $this->user_id,
            'visitable_type' => $this->visitable_type,
            'visitable_id' => $this->visitable_id,
        ];

        $existing = static::query()->where($target)
            ->whereDate('period_start', '>=', $monday->toDateString())
            ->whereDate('period_start', '<=', $sunday->toDateString())
            ->when($this->exists, fn (Builder $query) => $query->whereKeyNot($this->id))
            ->orderByRaw('case when realized_at is null then 1 else 0 end')
            ->orderBy('period_start')
            ->orderBy('id')
            ->sharedLock()
            ->first();

        if ($existing) {
            throw PlanVisitRuleException::forExisting($existing);
        }

        if (! $checkVisits) {
            return;
        }

        $visit = Visit::query()->where($target)
            ->whereDate('tanggal_visit', '>=', $monday->toDateString())
            ->whereDate('tanggal_visit', '<=', $sunday->toDateString())
            ->orderBy('tanggal_visit')
            ->orderBy('id')
            ->sharedLock()
            ->first();

        if ($visit) {
            throw PlanVisitRuleException::forVisit($visit);
        }
    }

    /**
     * Create a plan for the period key, or restore the soft-deleted row that still occupies it.
     */
    public static function createOrRestoreForPeriod(array $attributes): static
    {
        return DB::transaction(function () use ($attributes): static {
            static::lockOwners([$attributes['user_id'] ?? null]);
            $existing = static::findForPeriodAttributes($attributes);

            if ($existing && ! $existing->trashed()) {
                throw PlanVisitRuleException::forExisting($existing);
            }

            if ($existing) {
                return $existing->restoreForReuse($attributes);
            }

            return static::create($attributes);
        });
    }

    /**
     * Update an existing plan for the period key (including soft-deleted), or create one.
     *
     * @return array{0: static, 1: bool} Plan and whether it was newly created
     */
    public static function updateOrCreateForPeriod(array $attributes): array
    {
        return DB::transaction(function () use ($attributes): array {
            static::lockOwners([$attributes['user_id'] ?? null]);
            $existing = static::findForPeriodAttributes($attributes);

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restoreForReuse($attributes);
                } else {
                    // The plan already exists: whoever made it first stays its creator.
                    $existing->update(Arr::except($attributes, self::ORIGIN_COLUMNS));
                }

                return [$existing->fresh() ?? $existing, false];
            }

            return [static::create($attributes), true];
        });
    }

    /**
     * A write that places a plan (new, moved, re-assigned, re-targeted or
     * restored) runs in a transaction that first locks the row of each sales
     * it touches, and the placement rules then read current rows. So the web,
     * the import, the app and register conversion cannot both place the same
     * target in one ISO week for one sales, even at the same moment. Other
     * writes (review flags, realization) take no lock.
     */
    public function save(array $options = []): bool
    {
        if ($this->exists && ! $this->isDirty([...self::PERIOD_KEY, 'deleted_at'])) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($options): bool {
            static::lockOwners([$this->user_id, $this->exists ? $this->getOriginal('user_id') : null]);

            try {
                return parent::save($options);
            } catch (UniqueConstraintViolationException $duplicate) {
                $holder = static::findForPeriodAttributes($this->getAttributes());

                throw $holder ? PlanVisitRuleException::forExisting($holder) : $duplicate;
            }
        });
    }

    /**
     * Serialises plan placement per sales: locks their user rows, in id order.
     *
     * @param  list<int|string|null>  $userIds
     */
    public static function lockOwners(array $userIds): void
    {
        $ids = collect($userIds)->filter()->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();

        if ($ids !== []) {
            User::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    private static function findForPeriodAttributes(array $attributes): ?static
    {
        $userId = (int) ($attributes['user_id'] ?? 0);
        $visitableType = (string) ($attributes['visitable_type'] ?? '');
        $visitableId = (int) ($attributes['visitable_id'] ?? 0);
        $scheduleScope = (string) ($attributes['schedule_scope'] ?? '');
        $periodStart = $attributes['period_start'] ?? null;

        if (! $userId || $visitableType === '' || ! $visitableId || $scheduleScope === '' || $periodStart === null) {
            return null;
        }

        return static::queryForPeriodKey($userId, $visitableType, $visitableId, $scheduleScope, $periodStart)
            ->orderByRaw('deleted_at is not null')
            ->orderBy('id')
            ->sharedLock()
            ->first();
    }

    public static function schedulePayload(Carbon|string $startDate, string $scope = 'daily', Carbon|string|null $endDate = null): array
    {
        $start = $startDate instanceof Carbon ? $startDate->copy() : Carbon::parse($startDate);
        $start->startOfDay();

        if ($scope === 'weekly') {
            $start->startOfWeek(Carbon::MONDAY);
            $end = $start->copy()->addDays(6);
        } else {
            $end = $endDate ? ($endDate instanceof Carbon ? $endDate->copy() : Carbon::parse($endDate)) : $start->copy();
            $end->startOfDay();
        }

        return [
            'schedule_scope' => $scope,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'schedule_week' => $start->weekOfYear,
            'schedule_year' => $start->year,
            'tanggal_visit' => $start,
        ];
    }

    public function isWeekly(): bool
    {
        return $this->schedule_scope === 'weekly';
    }
}
