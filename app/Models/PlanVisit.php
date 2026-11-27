<?php

namespace App\Models;

use App\Exceptions\PlanVisitAlreadyVisitedException;
use App\Exceptions\PlanVisitWeekConflictException;
use App\Support\PlanVisitWeeklyCutoff;
use App\Support\PlanVisitWriteLock;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class PlanVisit extends Model
{
    use HasFactory;
    use SoftDeletes;

    /**
     * Unique period key: (user_id, visitable_type, visitable_id, schedule_scope, period_start).
     *
     * created_at is when the plan last became active for its week: set on
     * create, and moved to the restore or move time by the observer (unless
     * the plan was still active at its week's lock). The weekly report counts
     * a locked week's plans by it, so a plan's first creation time is not kept.
     * Soft-deleted rows still occupy that key — restore/reuse instead of inserting a duplicate.
     *
     * One active plan per (user_id, visitable_type, visitable_id) per ISO week:
     * the observer checks it, and save() runs such writes under a per-sales
     * lock (PlanVisitWriteLock) so concurrent requests cannot both pass.
     */
    protected $guarded = [
        'id',
    ];

    /** Stored columns that place a plan; a save of a copy loaded before they changed is refused. */
    public const STORED_PLACEMENT_COLUMNS = [
        'user_id', 'visitable_type', 'visitable_id', 'schedule_scope', 'period_start', 'deleted_at',
    ];

    /** Columns whose change can put the plan into a (new) week. */
    private const WEEK_PLACEMENT_COLUMNS = [
        'user_id', 'visitable_type', 'visitable_id', 'schedule_scope', 'period_start', 'tanggal_visit', 'deleted_at',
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
        ];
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
            ->exists();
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

        return PlanVisitWriteLock::current(static::withTrashed())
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
        if ($this->trashed()) {
            $this->restore();
        }

        $this->forceFill(array_merge($attributes, [
            'realized_at' => null,
            'realized_visit_id' => null,
            'deleted_by' => null,
        ]))->save();

        return $this;
    }

    /**
     * Create a plan for the period key, or restore the soft-deleted row that still occupies it.
     *
     * @throws ValidationException when an active plan already holds the key or its ISO week
     *                             (PlanVisitWeekConflictException)
     */
    public static function createOrRestoreForPeriod(array $attributes): static
    {
        $existing = static::findForPeriodAttributes($attributes);

        if ($existing && ! $existing->trashed()) {
            throw PlanVisitWeekConflictException::forExisting($existing);
        }

        if ($existing) {
            return $existing->restoreForReuse($attributes);
        }

        try {
            return static::create($attributes);
        } catch (ValidationException|UniqueConstraintViolationException $exception) {
            $existing = static::findForPeriodAttributes($attributes, current: true);

            if ($existing?->trashed()) {
                return $existing->restoreForReuse($attributes);
            }

            if ($existing) {
                throw PlanVisitWeekConflictException::forExisting($existing);
            }

            throw $exception;
        }
    }

    /**
     * Update an existing plan for the period key (including soft-deleted), or create one.
     *
     * @return array{0: static, 1: bool} Plan and whether it was newly created
     */
    public static function updateOrCreateForPeriod(array $attributes): array
    {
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

        try {
            return [static::create($attributes), true];
        } catch (ValidationException|UniqueConstraintViolationException $exception) {
            $existing = static::findForPeriodAttributes($attributes, current: true);

            if (! $existing) {
                throw $exception;
            }

            if ($existing->trashed()) {
                $existing->restoreForReuse($attributes);
            } else {
                // The plan already exists: whoever made it first stays its creator.
                $existing->update(Arr::except($attributes, self::ORIGIN_COLUMNS));
            }

            return [$existing->fresh() ?? $existing, false];
        }
    }

    /**
     * The active plan that already holds the ISO week (Mon–Sun) of $periodStart
     * for this user and target, daily or weekly. Duplicates from before the rule count.
     */
    public static function activePlanInWeek(
        int $userId,
        string $visitableType,
        int $visitableId,
        Carbon|string $periodStart,
        ?int $exceptId = null,
    ): ?static {
        $monday = Carbon::parse($periodStart)->startOfDay()->startOfWeek(Carbon::MONDAY);

        return PlanVisitWriteLock::current(static::query())
            ->where('user_id', $userId)
            ->where('visitable_type', $visitableType)
            ->where('visitable_id', $visitableId)
            ->whereDate('period_start', '>=', $monday->toDateString())
            ->whereDate('period_start', '<=', $monday->copy()->addDays(6)->toDateString())
            ->when($exceptId, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->orderByRaw('case when realized_at is null then 1 else 0 end')
            ->orderBy('period_start')
            ->orderBy('id')
            ->first();
    }

    /**
     * @throws PlanVisitWeekConflictException when another active plan holds the week
     */
    public function assertWeekIsFree(): void
    {
        if ($this->trashed() || ! $this->user_id || ! $this->visitable_type || ! $this->visitable_id || ! $this->period_start) {
            return;
        }

        $existing = static::activePlanInWeek(
            (int) $this->user_id,
            (string) $this->visitable_type,
            (int) $this->visitable_id,
            $this->period_start,
            $this->exists ? (int) $this->id : null,
        );

        if ($existing) {
            throw PlanVisitWeekConflictException::forExisting($existing);
        }
    }

    /**
     * The sales' first active visit to this target in the ISO week of
     * $periodStart, any type. A soft-deleted visit does not count.
     */
    public static function activeVisitInWeek(
        int $userId,
        string $visitableType,
        int $visitableId,
        Carbon|string $periodStart,
    ): ?Visit {
        $monday = Carbon::parse($periodStart)->startOfDay()->startOfWeek(Carbon::MONDAY);

        return PlanVisitWriteLock::current(Visit::query())
            ->where('user_id', $userId)
            ->where('visitable_type', $visitableType)
            ->where('visitable_id', $visitableId)
            ->whereDate('tanggal_visit', '>=', $monday->toDateString())
            ->whereDate('tanggal_visit', '<=', $monday->copy()->addDays(6)->toDateString())
            ->orderBy('tanggal_visit')
            ->orderBy('id')
            ->first();
    }

    /**
     * No plan for a target the sales already visited in that week: it would
     * turn the extracall into a planned visit after the fact.
     *
     * @throws PlanVisitAlreadyVisitedException
     */
    public function assertNotVisitedInWeek(): void
    {
        if ($this->trashed() || ! $this->user_id || ! $this->visitable_type || ! $this->visitable_id || ! $this->period_start) {
            return;
        }

        $visit = static::activeVisitInWeek(
            (int) $this->user_id,
            (string) $this->visitable_type,
            (int) $this->visitable_id,
            $this->period_start,
        );

        if ($visit) {
            throw PlanVisitAlreadyVisitedException::forVisit($visit);
        }
    }

    /**
     * A write that can put the plan into a week (create, restore, move) runs
     * under the sales' row lock (PlanVisitWriteLock), so the observer's week
     * check reads committed data and the write is atomic against other
     * requests for the same sales.
     */
    public function save(array $options = []): bool
    {
        if (! $this->user_id || ($this->exists && ! $this->isDirty(self::WEEK_PLACEMENT_COLUMNS))) {
            return parent::save($options);
        }

        // A re-save from this model's own events, inside the guarded save below.
        if ($this->savingUnderWriteLock) {
            return parent::save($options);
        }

        return PlanVisitWriteLock::forUser((int) $this->user_id, $this->getConnection(), function () use ($options): bool {
            $this->savingUnderWriteLock = true;

            try {
                PlanVisitWriteLock::assertCurrentPlacement($this, self::STORED_PLACEMENT_COLUMNS);

                $saved = parent::save($options);
            } finally {
                $this->savingUnderWriteLock = false;
            }

            // This write activated the plan (created, restored or moved).
            if ($saved && ($this->wasRecentlyCreated || $this->wasChanged('created_at'))) {
                $id = (int) $this->getKey();
                $this->getConnection()->afterCommit(fn () => static::settleActivation($id));
            }

            return $saved;
        });
    }

    /**
     * Now, as an activation time that compares correctly with the week's lock.
     * Stored timestamps keep whole seconds: a moment after the lock but in its
     * same second (17:00:00.5) would be stored as the lock itself and count as
     * active at it. Such a moment is stored as the next second instead; the
     * lock instant itself (17:00:00.000000) still counts.
     */
    public static function activationTimeFor(Carbon|string|null $periodStart, ?Carbon $now = null): Carbon
    {
        $now ??= Carbon::now();

        if (! $periodStart) {
            return $now;
        }

        $lock = PlanVisitWeeklyCutoff::lockAt(Carbon::parse($periodStart));

        if ($now->gt($lock) && $now->copy()->startOfSecond()->lte($lock)) {
            return $lock->copy()->addSecond();
        }

        return $now;
    }

    /**
     * A plan counts in a locked week only if it was active and visible at the
     * lock. An activation stamped at or before the lock but committed after it
     * (a long import transaction around Wednesday 17:00) was not visible then:
     * right after its commit, it is re-stamped to the commit time, so it never
     * changes a week the report already shows as final.
     */
    public static function settleActivation(int $id): void
    {
        $row = static::withTrashed()->whereKey($id)->toBase()->first(['period_start', 'created_at']);

        if (! $row || ! $row->period_start || ! $row->created_at) {
            return;
        }

        $now = Carbon::now();
        $lock = PlanVisitWeeklyCutoff::lockAt(Carbon::parse($row->period_start));

        if ($now->gt($lock) && Carbon::parse($row->created_at)->lte($lock)) {
            static::withTrashed()->whereKey($id)->toBase()->update([
                'created_at' => static::activationTimeFor($row->period_start, $now)->format('Y-m-d H:i:s'),
            ]);
        }
    }

    /** Set while this instance is saved under the sales lock (see save()). */
    private bool $savingUnderWriteLock = false;

    /**
     * @param  bool  $current  read the latest committed row (after a failed insert,
     *                         when this transaction's snapshot may be older)
     */
    public static function findForPeriodAttributes(array $attributes, bool $current = false): ?static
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
            ->when($current, fn (Builder $query) => $query->sharedLock())
            ->orderByRaw('deleted_at is not null')
            ->orderBy('id')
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

    public function visitCoversDate(Carbon|string $date): bool
    {
        $date = $date instanceof Carbon ? $date : Carbon::parse($date);

        if ($this->isWeekly() && $this->period_start && $this->period_end) {
            return $date->between($this->period_start, $this->period_end);
        }

        return $this->tanggal_visit ? $date->isSameDay(Carbon::parse($this->tanggal_visit)) : false;
    }
}
