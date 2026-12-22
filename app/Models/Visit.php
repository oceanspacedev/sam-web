<?php

namespace App\Models;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Traits\CleansUpMedia;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;

class Visit extends Model
{
    use CleansUpMedia;
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [
        'id',
    ];

    protected array $mediaCleanupFields = [
        'picture_visit_in',
        'picture_visit_out',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_visit' => 'date',
            'check_in_time' => 'datetime',
            'check_out_time' => 'datetime',
            'outlet_detail_snapshot' => 'array',
        ];
    }

    public function outletDetail(): BelongsTo
    {
        return $this->belongsTo(OutletDetail::class);
    }

    /** The request this visit relied on when its point or address was not approved yet. */
    public function outletRequest(): BelongsTo
    {
        return $this->belongsTo(OutletRequest::class);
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

    /** What to tell a reader about a visit whose point or address was never, or not yet, approved. */
    public function approvalNote(): ?string
    {
        $request = $this->outletRequest;
        $outcome = match ($request?->status) {
            OutletRequestStatus::Pending, OutletRequestStatus::Revision => 'menunggu persetujuan',
            OutletRequestStatus::Rejected => 'ditolak',
            OutletRequestStatus::Cancelled => 'dibatalkan',
            default => null,
        };

        if ($outcome === null) {
            return null;
        }

        return ($request->type === OutletRequestType::MoveDetail ? 'Alamat baru ' : 'Gerai baru ').$outcome;
    }

    public function snapshotFor(?User $viewer): ?array
    {
        $snapshot = $this->outlet_detail_snapshot;

        if ($snapshot === null || ! $viewer || (int) $this->user_id === (int) $viewer->id) {
            return $snapshot;
        }

        return $this->placeIsCoveredBy($viewer) ? $snapshot : Arr::only($snapshot, ['id', 'name']);
    }

    /**
     * District, region and cluster of the place visited, for lists and
     * exports: the point at check-in when recorded (as {@see snapshotFor()}
     * lets the viewer see it), or the prospect for a Register visit.
     *
     * @return array{distric: ?string, region: ?string, cluster: ?string}
     */
    public function placeFor(?User $viewer): array
    {
        if ($this->isRegisterVisit()) {
            return [
                'distric' => $this->visitable?->distric,
                'region' => $this->visitable?->region?->name,
                'cluster' => $this->visitable?->cluster?->name,
            ];
        }

        $snapshot = $this->snapshotFor($viewer);

        return [
            'distric' => $snapshot['distric'] ?? null,
            'region' => $snapshot['region']['name'] ?? null,
            'cluster' => $snapshot['cluster']['name'] ?? null,
        ];
    }

    public function placeIsCoveredBy(User $viewer): bool
    {
        $snapshot = $this->outlet_detail_snapshot ?? [];
        $regionId = $snapshot['region_id'] ?? $this->visitable?->region_id;
        $clusterId = $snapshot['cluster_id'] ?? $this->visitable?->cluster_id;

        return app(OutletRequestAuthority::class)->covers($viewer, [[
            $this->visitable?->badanusaha_id ? (int) $this->visitable->badanusaha_id : null,
            $this->visitable?->divisi_id ? (int) $this->visitable->divisi_id : null,
            $regionId ? (int) $regionId : null,
            $clusterId ? (int) $clusterId : null,
        ]]);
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
