<?php

namespace App\Models;

use App\Support\PlanVisitWriteLock;
use App\Traits\CleansUpMedia;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Visit extends Model
{
    use CleansUpMedia;
    use HasFactory;
    use SoftDeletes {
        restore as protected restoreSoftDeleted;
    }

    /** Columns whose change can make the visit count in another (sales, target, day). */
    public const MATCH_COLUMNS = ['user_id', 'visitable_type', 'visitable_id', 'tanggal_visit', 'deleted_at'];

    protected $guarded = [
        'id',
    ];

    protected array $mediaCleanupFields = [
        'picture_visit_in',
        'picture_visit_out',
    ];

    /**
     * Creating, moving or restoring a visit decides whether it is the week's
     * one PLANNED visit for its target. It runs under the sales' row lock, the
     * same one plan writes take, so both sides read committed data.
     */
    public function save(array $options = []): bool
    {
        if (! $this->user_id || ($this->exists && ! $this->isDirty(self::MATCH_COLUMNS))) {
            return parent::save($options);
        }

        // A re-save from this model's own events, inside the guarded save below.
        if ($this->savingUnderWriteLock) {
            return parent::save($options);
        }

        return PlanVisitWriteLock::forUser((int) $this->user_id, $this->getConnection(), function () use ($options): bool {
            $this->savingUnderWriteLock = true;

            try {
                PlanVisitWriteLock::assertCurrentPlacement($this, self::MATCH_COLUMNS);

                return parent::save($options);
            } finally {
                $this->savingUnderWriteLock = false;
            }
        });
    }

    /** Set while this instance is saved under the sales lock (see save()). */
    private bool $savingUnderWriteLock = false;

    /**
     * The whole restore, including the re-match in VisitObserver::restored(),
     * runs under the sales' row lock.
     */
    public function restore(): bool
    {
        if (! $this->user_id) {
            return (bool) $this->restoreSoftDeleted();
        }

        return (bool) PlanVisitWriteLock::forUser((int) $this->user_id, $this->getConnection(), fn () => $this->restoreSoftDeleted());
    }

    protected function casts(): array
    {
        return [
            'tanggal_visit' => 'date',
            'check_in_time' => 'datetime',
            'check_out_time' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function visitable(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }

    public function realizedPlanVisit(): HasOne
    {
        return $this->hasOne(PlanVisit::class, 'realized_visit_id');
    }

    /**
     * Daily/Weekly from the linked plan. Extracall and orphan planned visits return "-".
     */
    public function plannedScheduleLabel(): string
    {
        if (strtoupper((string) $this->tipe_visit) !== 'PLANNED') {
            return '-';
        }

        $scope = strtolower((string) ($this->realizedPlanVisit?->schedule_scope ?? ''));

        return match ($scope) {
            'daily' => 'Daily',
            'weekly' => 'Weekly',
            default => '-',
        };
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
     * Backward-compat accessor: returns outlet_id if visitable is Outlet, null otherwise.
     */
    public function getOutletIdAttribute(): ?int
    {
        return $this->isOutletVisit() ? $this->visitable_id : null;
    }

    /**
     * Backward-compat accessor: returns register_id if visitable is Register, null otherwise.
     */
    public function getRegisterIdAttribute(): ?int
    {
        return $this->isRegisterVisit() ? $this->visitable_id : null;
    }

    /**
     * Backward-compat: load outlet relation via visitable when it's an Outlet.
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'visitable_id')
            ->withTrashed();
    }
}
