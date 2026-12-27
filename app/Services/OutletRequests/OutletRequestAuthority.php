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
use App\Support\SalesHierarchy;
use Illuminate\Database\Eloquent\Collection;

class OutletRequestAuthority
{
    public const SUBMIT = 'Create:OutletRequest';

    public const DECIDE = 'Approve:OutletRequest';

    public const DECIDE_ASSIGNED = 'ApproveAssigned:OutletRequest';

    public const ROLE_STEP_PERMISSIONS = [self::DECIDE_ASSIGNED, self::DECIDE];

    public const MONITOR = 'ViewAny:OutletRequest';

    public const REJECT_NOO = 'Reject:Register';

    private const ENTER_VISIT = 'Create:Visit';

    public function __construct(private OutletRequestProposal $proposal, private SalesHierarchy $hierarchy) {}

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

    /** Missing owner data blocks every check-in, so a sales of any one point may complete it. */
    public function canCompleteOwner(User $user, Outlet $outlet): bool
    {
        return $user->can(self::SUBMIT)
            && $outlet->details->contains(fn (OutletDetail $detail): bool => $this->covers($user, [self::scopeOf($detail)]));
    }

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

        $outlet = Outlet::withTrashed()->with('details.sourceRequest')->findOrFail($outlet->id);
        $reachable = $outlet->details->filter(fn (OutletDetail $detail): bool => $this->covers($user, [self::scopeOf($detail)]));

        if ($reachable->isEmpty()) {
            return [];
        }

        $types = [];

        foreach (OutletRequestType::outletTypes() as $type) {
            $targets = $type->targetsDetail() ? $reachable : [null];

            foreach ($targets as $detail) {
                if ($this->canStartRequestType($user, $type, $outlet, $detail)) {
                    $types[] = $type->value;
                    break;
                }
            }
        }

        return $types;
    }

    private function canStartRequestType(User $user, OutletRequestType $type, Outlet $outlet, ?OutletDetail $detail): bool
    {
        $scopes = $this->scopesOf($type, $outlet, $detail, []);

        $completesOwner = $type === OutletRequestType::UpdateProfile && $this->proposal->ownerDataIsMissing($outlet);

        if ($scopes !== [] && ! $completesOwner && ! $this->covers($user, $scopes)) {
            return false;
        }

        try {
            $this->proposal->assertTargetAllows($type, $outlet, $detail, []);
        } catch (OutletRequestRuleException) {
            return false;
        }

        return true;
    }

    public function decidableStep(User $user, OutletRequest $request, string $action = 'APPROVE'): ?ApprovalRequestStep
    {
        $step = $request->activeStep();

        if (! $step || (int) $request->requested_by_id === (int) $user->id) {
            return null;
        }

        return ($this->fitsStep($user, $step, $action) || $this->entersVisits($user, $request)) && $this->reaches($user, $request) ? $step : null;
    }

    /**
     * Whoever may enter a visit in SAM Web may also settle one a sales reported,
     * without waiting for their turn: after an outage there are many at once.
     */
    private function entersVisits(User $user, OutletRequest $request): bool
    {
        return $request->type === OutletRequestType::ManualVisit && $user->can(self::ENTER_VISIT);
    }

    /** Unlike {@see decidableStep()}, not for somebody who may but is not expected to. */
    private function isExpected(User $user, OutletRequest $request, ApprovalRequestStep $step): bool
    {
        return (int) $request->requested_by_id !== (int) $user->id
            && $this->fitsStep($user, $step)
            && $this->reaches($user, $request);
    }

    /** A superior answers for the team, also where the team works outside the superior's own area. */
    public function reaches(User $user, OutletRequest $request): bool
    {
        return $this->leads($user, $request) || $this->covers($user, $this->scopesOfRequest($request));
    }

    /**
     * Only for a route with a step of the reporting line. One that AR and other
     * office roles decide alone stays within the area.
     * {@see OutletRequest::scopeOwnOrLedBy()} is the same rule for a list.
     */
    private function leads(User $user, OutletRequest $request): bool
    {
        return $request->allSteps->contains('by_superior', true)
            && in_array((int) $user->id, $this->hierarchy->superiorIds((int) $request->requested_by_id), true);
    }

    public function fitsStep(User $user, ApprovalRequestStep $step, string $action = 'APPROVE'): bool
    {
        if ($step->by_superior) {
            return $step->isTurnOf($user);
        }

        if ($step->permission !== null) {
            return $user->can($step->permission)
                || ($action === 'REJECT'
                    && in_array($step->permission, ApprovalRouteResolver::NOO_PERMISSIONS, true)
                    && $user->can(self::REJECT_NOO));
        }

        return $step->isAssignedTo($user) && $user->canAny(self::ROLE_STEP_PERMISSIONS);
    }

    /** The step that sets the code and limit of a NOO: AR's, also when a superior still decides after AR. */
    public function isCommercialStep(OutletRequest $request, ApprovalRequestStep $step): bool
    {
        if ($request->type !== OutletRequestType::Noo) {
            return false;
        }

        $steps = $request->currentSteps();
        $setsTerms = $steps->firstWhere('permission', ApprovalRouteResolver::CONFIRM_PERMISSION)
            ?? $steps->where('by_superior', false)->sortBy('position')->last();

        return $setsTerms ? $setsTerms->is($step) : $request->isFinalStep($step);
    }

    public function canView(User $user, OutletRequest $request): bool
    {
        if ((int) $request->requested_by_id === (int) $user->id || $this->leads($user, $request)) {
            return true;
        }

        $involved = $user->can(self::DECIDE)
            || $user->can(self::MONITOR)
            || $request->allSteps->contains(fn (ApprovalRequestStep $step): bool => (int) $step->actor_id === (int) $user->id
                || $this->fitsStep($user, $step)
                || $this->fitsStep($user, $step, 'REJECT'));

        return $involved && $this->covers($user, $this->scopesOfRequest($request));
    }

    public function canSeeTarget(User $user, OutletRequest $request): bool
    {
        if ($this->leads($user, $request)) {
            return true;
        }

        // Both can be sent without covering every point of the customer.
        $own = in_array($request->type, [OutletRequestType::Noo, OutletRequestType::UpdateProfile], true)
            && (int) $request->requested_by_id === (int) $user->id;

        if (! $own && ! $this->covers($user, $this->scopesOfRequest($request))) {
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
            'can_revise' => $step !== null && ! $request->requesterLeft(),
            'can_redirect' => $step !== null && $isNoo,
            'can_set_code' => $step !== null && $this->isCommercialStep($request, $step),
            'can_cancel' => $isRequester && $request->status->isOpen(),
            'can_resubmit' => $isRequester && in_array($request->status, [OutletRequestStatus::Draft, OutletRequestStatus::Revision], true),
            'can_reapply' => $isRequester && ! $isNoo
                && in_array($request->status, [OutletRequestStatus::Rejected, OutletRequestStatus::Cancelled], true)
                && $request->outlet !== null
                && $request->replacement === null
                && $this->canSubmit($user, $request->type, $request->outlet, $request->detail, $request->payload ?? []),
            // A superior decides for the team, also about an outlet outside their own area.
            'can_view_outlet' => $request->outlet?->isVisibleTo($user) ?? false,
        ];
    }

    public function hasEligibleDecider(OutletRequest $request): bool
    {
        $step = $request->activeStep();

        return $step !== null
            && (($step->by_superior && $step->superiorIds() !== [])
                || $this->candidates($step)->contains(fn (User $user): bool => $this->isExpected($user, $request, $step)));
    }

    /**
     * Whom to tell that the request waits for them: its requester to correct
     * it, or those who may decide by now. Super admins may decide any step, so
     * they count only when the step is truly theirs or nobody else's.
     *
     * @return Collection<int, User>
     */
    public function waitsFor(OutletRequest $request): Collection
    {
        if ($request->status === OutletRequestStatus::Revision) {
            return User::query()->whereKey($request->requested_by_id)->get();
        }

        if (($step = $request->activeStep()) === null) {
            return new Collection;
        }

        $superiors = $step->by_superior ? $step->superiorIds() : [];
        $deciders = $this->candidates($step)->filter(fn (User $user): bool => $this->isExpected($user, $request, $step));
        $theirs = $deciders->reject(fn (User $user): bool => $user->role?->name === config('filament-shield.super_admin.name')
            && ! in_array((int) $user->id, $superiors, true));

        return ($theirs->isNotEmpty() ? $theirs : $deciders)->values();
    }

    /** @return Collection<int, User> */
    private function candidates(ApprovalRequestStep $step): Collection
    {
        return match (true) {
            $step->by_superior => $this->holdersOf([self::DECIDE])
                ->merge(User::query()->whereKey($step->superiorIds())->with('role')->get()),
            $step->role_id !== null => $this->holdersOf(self::ROLE_STEP_PERMISSIONS),
            default => $this->holdersOf([$step->permission]),
        };
    }

    /**
     * Users whose role holds one of the permissions. Read once per page or
     * job (this class is scoped): the request list asks for every row.
     *
     * @param  list<string>  $permissions
     * @return Collection<int, User>
     */
    private function holdersOf(array $permissions): Collection
    {
        return once(fn (): Collection => User::query()
            ->whereIn('role_id', Role::query()
                ->whereHas('permissions', fn ($query) => $query->whereIn('name', $permissions))
                ->orWhere('name', config('filament-shield.super_admin.name'))
                ->select('id'))
            ->with('role')
            ->get());
    }
}
