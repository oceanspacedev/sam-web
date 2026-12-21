<?php

namespace App\Services\OutletRequests;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\ApprovalRequestStep;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use App\Support\OrganizationalEffectiveGrants;

/**
 * Who may submit and who may decide, re-checked on every call (rights can
 * change while a request waits). Deny by default: a capability permission,
 * the right step, and scope over every organisation the request touches.
 */
class OutletRequestAuthority
{
    public const SUBMIT = 'Create:OutletRequest';

    public const DECIDE = 'Approve:OutletRequest';

    public const MONITOR = 'ViewAny:OutletRequest';

    public const REJECT_NOO = 'Reject:Register';

    public function __construct(private OutletRequestProposal $proposal) {}

    /** @param  list<array{0: ?int, 1: ?int, 2: ?int, 3: ?int}>  $scopes */
    public function covers(User $user, array $scopes): bool
    {
        if (! $user->role) {
            return false;
        }

        if ($user->role->hasFullAccess()) {
            return true;
        }

        if ($scopes === []) {
            return false;
        }

        $grants = $user->getEffectiveOrganizationalGrants();

        foreach ($scopes as [$badanUsahaId, $divisiId, $regionId, $clusterId]) {
            if (! OrganizationalEffectiveGrants::coversRecord($grants, $badanUsahaId, $divisiId, $regionId, $clusterId)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int, 3: ?int} */
    public static function scopeOf(OutletDetail|Register $record): array
    {
        return [
            $record->badanusaha_id ? (int) $record->badanusaha_id : null,
            $record->divisi_id ? (int) $record->divisi_id : null,
            $record->region_id ? (int) $record->region_id : null,
            $record->cluster_id ? (int) $record->cluster_id : null,
        ];
    }

    /**
     * Every organisation the request touches: its register, its point (where it
     * is and where it would move), or every point of the customer.
     *
     * @return list<array{0: ?int, 1: ?int, 2: ?int, 3: ?int}>
     */
    public function scopesOf(OutletRequestType $type, ?Outlet $outlet, ?OutletDetail $detail, array $payload, ?Register $register = null): array
    {
        if ($type === OutletRequestType::Noo) {
            return $register ? [self::scopeOf($register)] : [];
        }

        if ($outlet === null) {
            return [];
        }

        $master = [$outlet->badanusaha_id ? (int) $outlet->badanusaha_id : null, $outlet->divisi_id ? (int) $outlet->divisi_id : null];
        $scopes = [];

        if ($type->targetsWholeOutlet()) {
            foreach ($outlet->details as $point) {
                $scopes[] = self::scopeOf($point);
            }
        } elseif ($detail !== null) {
            $scopes[] = self::scopeOf($detail);
        }

        // Where the point would be: proposed placement, completed by its current one.
        if ($type->carriesDetailData() && (isset($payload['region_id']) || isset($payload['cluster_id']))) {
            $scopes[] = [
                ...$master,
                (int) ($payload['region_id'] ?? $detail?->region_id),
                (int) ($payload['cluster_id'] ?? $detail?->cluster_id),
            ];
        }

        return $scopes;
    }

    public function scopesOfRequest(OutletRequest $request): array
    {
        return $this->scopesOf($request->type, $request->outlet, $request->detail, $request->payload ?? [], $request->register);
    }

    /** A draft that names no point or region yet needs only the capability; sending it checks scope in full. */
    public function canSubmit(User $user, OutletRequestType $type, ?Outlet $outlet, ?OutletDetail $detail, array $payload, bool $draft = false): bool
    {
        $scopes = $this->scopesOf($type, $outlet, $detail, $payload);

        return $user->can(self::SUBMIT) && (($draft && $scopes === []) || $this->covers($user, $scopes));
    }

    /**
     * Request types the user could submit on this outlet now: the capability,
     * scope over the target, and a target state the type can start from.
     * A point-level type needs one accessible point it applies to.
     *
     * @return list<string>
     */
    public function allowedTypes(User $user, Outlet $outlet): array
    {
        if (! $user->can(self::SUBMIT)) {
            return [];
        }

        // Whole-outlet scope needs every point, not only the ones a caller loaded.
        $outlet = Outlet::withTrashed()->with('details')->findOrFail($outlet->id);
        $reachable = $outlet->details->filter(fn (OutletDetail $detail): bool => $this->covers($user, [self::scopeOf($detail)]));

        if ($reachable->isEmpty()) {
            return [];
        }

        $types = [];

        foreach (OutletRequestType::outletTypes() as $type) {
            $targets = $type->targetsDetail() ? $reachable : [null];

            foreach ($targets as $detail) {
                if ($this->couldSubmit($user, $type, $outlet, $detail)) {
                    $types[] = $type->value;
                    break;
                }
            }
        }

        return $types;
    }

    private function couldSubmit(User $user, OutletRequestType $type, Outlet $outlet, ?OutletDetail $detail): bool
    {
        $scopes = $this->scopesOf($type, $outlet, $detail, []);

        if ($scopes !== [] && ! $this->covers($user, $scopes)) {
            return false;
        }

        // A permanent closure is the most permissive probe: a temporarily closed target may still close for good.
        $probe = in_array($type, [OutletRequestType::CloseDetail, OutletRequestType::CloseOutlet], true)
            ? ['closure_type' => 'PERMANENT']
            : [];

        try {
            $this->proposal->assertTargetAllows($type, $outlet, $detail, $probe);
        } catch (OutletRequestRuleException) {
            return false;
        }

        return true;
    }

    /** The step this user may take $action on now, or null. */
    public function decidableStep(User $user, OutletRequest $request, string $action = 'APPROVE'): ?ApprovalRequestStep
    {
        $step = $request->activeStep();

        if (! $step || (int) $request->requested_by_id === (int) $user->id) {
            return null;
        }

        return $this->fitsStep($user, $step, $action) && $this->covers($user, $this->scopesOfRequest($request)) ? $step : null;
    }

    /**
     * A role step needs that role and the capability to decide requests. A
     * permission step (NOO confirm or approve) needs that permission; whoever
     * may reject registers may still reject the NOO at either step.
     */
    public function fitsStep(User $user, ApprovalRequestStep $step, string $action = 'APPROVE'): bool
    {
        if ($step->permission !== null) {
            return $user->can($step->permission)
                || ($action === 'REJECT'
                    && in_array($step->permission, ApprovalRouteResolver::NOO_PERMISSIONS, true)
                    && $user->can(self::REJECT_NOO));
        }

        return $step->role_id !== null
            && (int) $user->role_id === (int) $step->role_id
            && $user->can(self::DECIDE);
    }

    /**
     * The NOO step where AR sets code and limit: the confirm step when the
     * route has one, otherwise the last step.
     */
    public function isCommercialStep(OutletRequest $request, ApprovalRequestStep $step): bool
    {
        if ($request->type !== OutletRequestType::Noo) {
            return false;
        }

        $hasConfirmStep = $request->currentSteps()->contains('permission', ApprovalRouteResolver::CONFIRM_PERMISSION);

        return $hasConfirmStep
            ? $step->permission === ApprovalRouteResolver::CONFIRM_PERMISSION
            : $request->isFinalStep($step);
    }

    /**
     * The requester, or someone in scope who monitors requests, may decide
     * requests, fits one of this request's steps, or already decided one.
     */
    public function canView(User $user, OutletRequest $request): bool
    {
        if ((int) $request->requested_by_id === (int) $user->id) {
            return true;
        }

        $involved = $user->can(self::DECIDE)
            || $user->can(self::MONITOR)
            || $request->allSteps->contains(fn (ApprovalRequestStep $step): bool => (int) $step->actor_id === (int) $user->id
                || $this->fitsStep($user, $step)
                || $this->fitsStep($user, $step, 'REJECT'));

        return $involved && $this->covers($user, $this->scopesOfRequest($request));
    }

    /**
     * Whether the viewer may see the customer behind the request: the
     * request's scope (a requester always sees their own NOO data) and the
     * master it is about, which a requester whose NOO was matched to another
     * region's customer does not cover.
     */
    public function canSeeTarget(User $user, OutletRequest $request): bool
    {
        $ownNoo = $request->type === OutletRequestType::Noo && (int) $request->requested_by_id === (int) $user->id;

        if (! $ownNoo && ! $this->covers($user, $this->scopesOfRequest($request))) {
            return false;
        }

        return $request->outlet === null || $request->outlet->isVisibleTo($user);
    }

    /**
     * Server-side action flags for the client.
     *
     * @return array<string, bool>
     */
    public function actions(User $user, OutletRequest $request): array
    {
        $step = $this->decidableStep($user, $request);
        $rejectable = $this->decidableStep($user, $request, 'REJECT');
        $isRequester = (int) $request->requested_by_id === (int) $user->id;
        $isNoo = $request->type === OutletRequestType::Noo;

        return [
            'can_approve' => $step !== null,
            'can_reject' => $rejectable !== null,
            'can_revise' => $step !== null,
            'can_redirect' => $step !== null && $isNoo,
            'can_set_code' => $step !== null && $this->isCommercialStep($request, $step),
            'can_cancel' => $isRequester && $request->status->isOpen(),
            'can_resubmit' => $isRequester && in_array($request->status, [OutletRequestStatus::Draft, OutletRequestStatus::Revision], true),
            // Sent again as a new request; only once, and only while the requester may still submit it.
            'can_reapply' => $isRequester && ! $isNoo
                && in_array($request->status, [OutletRequestStatus::Rejected, OutletRequestStatus::Cancelled], true)
                && $request->outlet !== null
                && $request->replacement === null
                && $this->canSubmit($user, $request->type, $request->outlet, $request->detail, $request->payload ?? []),
        ];
    }

    /** Whether anyone could decide the active step now. False means the request is stuck: the admin must act. */
    public function hasEligibleDecider(OutletRequest $request): bool
    {
        $step = $request->activeStep();

        if (! $step) {
            return false;
        }

        $roleIds = $step->role_id !== null
            ? [$step->role_id]
            : Role::query()
                ->whereHas('permissions', fn ($query) => $query->where('name', $step->permission))
                ->orWhere('name', config('filament-shield.super_admin.name'))
                ->pluck('id')
                ->all();

        return User::query()
            ->whereIn('role_id', $roleIds)
            ->with('role')
            ->lazy()
            ->contains(fn (User $user): bool => $this->decidableStep($user, $request) !== null);
    }
}
