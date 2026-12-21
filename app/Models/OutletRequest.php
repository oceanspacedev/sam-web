<?php

namespace App\Models;

use App\Enums\ApprovalStepStatus;
use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Services\OutletRequests\ApprovalRouteResolver;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Support\OrganizationalEffectiveGrants;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

/**
 * One request for one action on the customer data (NOO or a change of an
 * existing master or point). State changes only through OutletRequestEngine.
 *
 * `before` is the target as the requester saw it, `payload` the proposal,
 * `target_versions` the versions of the rows the final approval will write.
 * `badanusaha_id`..`cluster_id` is the scope of the target (the point, or the
 * register for NOO) used for queue listing.
 */
class OutletRequest extends Model
{
    public const ROUTE_WORKFLOW = 'WORKFLOW';

    /** NOO that was pending before the queue existed: keeps its confirm-then-approve path. */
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

    /** Steps of every revision, oldest first. */
    public function allSteps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class)->orderBy('revision')->orderBy('position');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OutletRequestEvent::class)->orderBy('id');
    }

    /** Steps of the current revision, in order. */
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

    public function isFinalStep(ApprovalRequestStep $step): bool
    {
        return $step->position === $this->currentSteps()->max('position');
    }

    /**
     * Pending requests of others whose active step matches the user's role or
     * one of the user's permissions, within the user's listing scope. A
     * narrowing query: OutletRequestAuthority makes the exact decision.
     */
    public function scopeAwaitingDecisionBy(Builder $query, User $user): Builder
    {
        $superAdmin = $user->role?->name === config('filament-shield.super_admin.name');
        $permissions = $user->getAllPermissions()->pluck('name')->all();

        if (in_array(OutletRequestAuthority::REJECT_NOO, $permissions, true)) {
            // Whoever may reject registers sees NOOs waiting at either NOO step.
            $permissions = [...$permissions, ApprovalRouteResolver::CONFIRM_PERMISSION, 'Approve:Register'];
        }

        return $query->where('outlet_requests.status', OutletRequestStatus::Pending->value)
            ->where('outlet_requests.requested_by_id', '!=', $user->id)
            ->visibleTo($user)
            ->whereHas('allSteps', fn (Builder $steps) => $steps
                ->whereColumn('approval_request_steps.revision', 'outlet_requests.revision')
                ->where('approval_request_steps.status', ApprovalStepStatus::Pending->value)
                ->when(! $superAdmin, fn (Builder $steps) => $steps->where(fn (Builder $fit) => $fit
                    ->whereIn('approval_request_steps.permission', $permissions)
                    ->when(in_array(OutletRequestAuthority::DECIDE, $permissions, true), fn (Builder $fit) => $fit
                        ->orWhere('approval_request_steps.role_id', $user->role_id)))));
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(fn (OutletRequestStatus $status) => $status->value, OutletRequestStatus::open()));
    }

    /** Requests whose target scope the user covers. */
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
            return $query->where('outlet_requests.requested_by_id', $user->id);
        }

        return $query->where(fn (Builder $scope) => $scope
            ->where('outlet_requests.requested_by_id', $user->id)
            ->orWhere(fn (Builder $org) => OrganizationalEffectiveGrants::applyOrColumns($org, $grants, 'outlet_requests', [
                'badanusaha' => 'badanusaha_id',
                'divisi' => 'divisi_id',
                'region' => 'region_id',
                'cluster' => 'cluster_id',
            ])));
    }

    /** Display name of the customer the request is about. */
    public function subjectName(): ?string
    {
        return $this->payload['nama_outlet'] ?? $this->outlet?->nama_outlet ?? $this->register?->nama_outlet;
    }

    public function subjectCode(): ?string
    {
        return $this->payload['kode_outlet'] ?? $this->outlet?->kode_outlet ?? $this->register?->kode_outlet;
    }
}
