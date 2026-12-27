<?php

namespace App\Models;

use App\Enums\ApprovalStepStatus;
use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Services\OutletRequests\ApprovalRouteResolver;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Support\OrganizationalEffectiveGrants;
use App\Support\SalesHierarchy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class OutletRequest extends Model
{
    public const ROUTE_WORKFLOW = 'WORKFLOW';

    public const ROUTE_LEGACY = 'LEGACY';

    protected $guarded = ['id'];

    protected $attributes = [
        'revision' => 1,
        'route' => self::ROUTE_WORKFLOW,
    ];

    protected function casts(): array
    {
        return [
            'type' => OutletRequestType::class,
            'status' => OutletRequestStatus::class,
            'payload' => 'array',
            'before' => 'array',
            'evidence' => 'array',
            'target_versions' => 'array',
            'result' => 'array',
            'revision' => 'integer',
            'submitted_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id')->withTrashed();
    }

    public function requesterLeft(): bool
    {
        return $this->requestedBy?->trashed() ?? false;
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class)->withTrashed();
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class)->withTrashed();
    }

    public function detail(): BelongsTo
    {
        return $this->belongsTo(OutletDetail::class, 'outlet_detail_id');
    }

    /** A Visit Manual whose store got another address or GPS point after it was reported. */
    public function hasMovedSinceReported(): bool
    {
        return $this->type === OutletRequestType::ManualVisit
            && $this->detail !== null
            && collect(['alamat_outlet', 'latlong'])->contains(fn (string $field): bool => filled($this->before['detail'][$field] ?? null)
                && $this->before['detail'][$field] !== $this->detail->{$field});
    }

    /** The point this request opened for visits when it was submitted. */
    public function openedPoint(): HasOne
    {
        return $this->hasOne(OutletDetail::class, 'source_request_id');
    }

    /** Visits made on the strength of this request before it was decided. */
    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_request_id');
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'parent_request_id')->latestOfMany();
    }

    public function observation(): BelongsTo
    {
        return $this->belongsTo(OutletObservation::class);
    }

    public function allSteps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class)->chaperone('request')->orderBy('revision')->orderBy('position');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OutletRequestEvent::class)->orderBy('id');
    }

    public function currentSteps(): Collection
    {
        return $this->allSteps->where('revision', $this->revision)->sortBy('position')->values();
    }

    public function activeStep(): ?ApprovalRequestStep
    {
        if ($this->status !== OutletRequestStatus::Pending) {
            return null;
        }

        return $this->currentSteps()->first(fn (ApprovalRequestStep $step): bool => $step->status === ApprovalStepStatus::Pending);
    }

    /** What someone must do now for this request to move on, or null when nobody has to. */
    public function openTask(): ?string
    {
        return match ($this->status) {
            OutletRequestStatus::Pending => ($step = $this->activeStep()) ? 'step:'.$step->id : null,
            OutletRequestStatus::Revision => 'revision:'.$this->revision,
            default => null,
        };
    }

    public function isFinalStep(ApprovalRequestStep $step): bool
    {
        return $step->position === $this->currentSteps()->max('position');
    }

    public function scopeAwaitingDecisionBy(Builder $query, User $user): Builder
    {
        $superAdmin = $user->role?->name === config('filament-shield.super_admin.name');
        $permissions = $user->getAllPermissions()->pluck('name')->all();

        if (in_array(OutletRequestAuthority::REJECT_NOO, $permissions, true)) {
            $permissions = [...$permissions, ...ApprovalRouteResolver::NOO_PERMISSIONS];
        }

        return $query->where('outlet_requests.status', OutletRequestStatus::Pending->value)
            ->where('outlet_requests.requested_by_id', '!=', $user->id)
            ->visibleTo($user)
            ->whereHas('allSteps', fn (Builder $steps) => $steps
                ->whereColumn('approval_request_steps.revision', 'outlet_requests.revision')
                ->where('approval_request_steps.status', ApprovalStepStatus::Pending->value)
                ->where(fn (Builder $fit) => $fit
                    ->where(fn (Builder $superior) => $superior->turnOf($user))
                    ->when($superAdmin, fn (Builder $fit) => $fit->orWhereNotNull('approval_request_steps.permission'))
                    ->orWhereIn('approval_request_steps.permission', $permissions)
                    ->when(array_intersect(OutletRequestAuthority::ROLE_STEP_PERMISSIONS, $permissions), fn (Builder $fit) => $fit
                        ->orWhere(fn (Builder $assigned) => $assigned->assignedTo($user)))));
    }

    public function scopeUndecided(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(fn (OutletRequestStatus $status) => $status->value, OutletRequestStatus::undecided()));
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(fn (OutletRequestStatus $status) => $status->value, OutletRequestStatus::open()));
    }

    /** The user's own requests, and those of their team that the reporting line decides. */
    public function scopeOwnOrLedBy(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $line) => $line
            ->where('outlet_requests.requested_by_id', $user->id)
            ->orWhere(fn (Builder $team) => $team
                ->whereIn('outlet_requests.requested_by_id', app(SalesHierarchy::class)->descendantIds((int) $user->id))
                ->whereHas('allSteps', fn (Builder $steps) => $steps->where('approval_request_steps.by_superior', true))));
    }

    /** Requests in the user's area, plus {@see scopeOwnOrLedBy()} wherever those are. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! $user->role) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->role->hasFullAccess()) {
            return $query;
        }

        $grants = $user->getEffectiveOrganizationalGrants();

        if (OrganizationalEffectiveGrants::isEmpty($grants)) {
            return $query->ownOrLedBy($user);
        }

        return $query->where(fn (Builder $scope) => $scope
            ->ownOrLedBy($user)
            ->orWhere(fn (Builder $org) => OrganizationalEffectiveGrants::applyOrColumns($org, $grants, 'outlet_requests', [
                'badanusaha' => 'badanusaha_id',
                'divisi' => 'divisi_id',
                'region' => 'region_id',
                'cluster' => 'cluster_id',
            ])));
    }

    public function subjectName(): ?string
    {
        return $this->payload['nama_outlet'] ?? $this->outlet?->nama_outlet ?? $this->register?->nama_outlet;
    }

    public function subjectCode(): ?string
    {
        return $this->payload['kode_outlet'] ?? $this->outlet?->kode_outlet ?? $this->register?->kode_outlet;
    }
}
