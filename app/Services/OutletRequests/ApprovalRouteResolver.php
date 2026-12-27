<?php

namespace App\Services\OutletRequests;

use App\Enums\OutletRequestType;
use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Support\SalesHierarchy;
use Illuminate\Support\Collection;

class ApprovalRouteResolver
{
    public const DEFAULT_LABEL = 'AR';

    public const SUPERIOR_LABEL = 'Atasan';

    public const CONFIRM_PERMISSION = 'Confirm:Register';

    private const APPROVE_PERMISSION = 'Approve:Register';

    public const RESET_PERMISSION = 'Reset:Outlet';

    public const NOO_PERMISSIONS = [self::CONFIRM_PERMISSION, self::APPROVE_PERMISSION];

    public function __construct(private SalesHierarchy $hierarchy) {}

    /**
     * A configured rule first. Without one AR decides a NOO, whoever may reset
     * outlets a reset, and the requester's superior everything else. Who that is, or AR for a requester
     * without one, is looked up when it matters: a superior can be set later.
     *
     * @return list<array{role_id: int|null, role_name: string, permission: string|null, by_superior?: bool, by_requester?: bool}>
     */
    public function stepsFor(OutletRequestType $type, ?int $badanUsahaId, ?int $divisiId, int $requesterId): array
    {
        $workflow = $this->workflowFor($type, $badanUsahaId, $divisiId);

        if ($workflow && $workflow->steps->isNotEmpty()) {
            return $this->configuredSteps($workflow->steps->values(), $requesterId, $type);
        }

        if ($type === OutletRequestType::Noo) {
            return $this->nooSteps();
        }

        if ($type === OutletRequestType::ResetDetail) {
            return [['role_id' => null, 'role_name' => 'Admin', 'permission' => self::RESET_PERMISSION]];
        }

        return [['role_id' => null, 'role_name' => self::SUPERIOR_LABEL, 'permission' => null, 'by_superior' => true]];
    }

    /**
     * The role of a step sets the level, the requester's TM line the person.
     * Left out are the levels the requester stands at or above, those nobody in
     * the line reaches, and those whose superior also decides the next step.
     * The last step always stays: AR decides it when the line has nobody.
     *
     * A route that ends at the requester's own level needs nobody else: whoever
     * may decide this for the team decides it for themselves, on record.
     *
     * @param  Collection<int, ApprovalWorkflowStep>  $steps
     * @return list<array{role_id: int|null, role_name: string, permission: null, by_superior: bool, by_requester: bool}>
     */
    private function configuredSteps(Collection $steps, int $requesterId, OutletRequestType $type): array
    {
        $isLevel = fn (ApprovalWorkflowStep $step): bool => $step->role?->trashed() === false && ! $step->role->decidesByArea();
        $firstOf = fn (ApprovalWorkflowStep $step): ?int => $this->hierarchy->deciderIds($requesterId, (int) $step->role_id)[0] ?? null;
        $above = $steps->reject(fn (ApprovalWorkflowStep $step): bool => $isLevel($step) && $this->hierarchy->standsAt($requesterId, (int) $step->role_id))->values();

        // AR has to set the code and limit of a NOO, so that one never ends with its requester.
        $byRequester = $above->isEmpty() && $type !== OutletRequestType::Noo;
        $remaining = $above->isEmpty() ? $steps->take(-1)->values() : $above;

        return $remaining
            ->reject(function (ApprovalWorkflowStep $step, int $index) use ($remaining, $firstOf, $isLevel): bool {
                $next = $remaining->get($index + 1);

                if ($next === null || ! $isLevel($step)) {
                    return false;
                }

                $decider = $firstOf($step);

                return $decider === null || ($isLevel($next)
                    ? $firstOf($next) === $decider
                    : $this->hierarchy->roleIdOf($decider) === (int) $next->role_id);
            })
            ->map(function (ApprovalWorkflowStep $step) use ($requesterId, $byRequester, $firstOf, $isLevel): array {
                $decider = $byRequester ? $requesterId : ($isLevel($step) ? $firstOf($step) : null);

                return [
                    'role_id' => $step->role && ! $step->role->trashed() ? (int) $step->role_id : null,
                    'role_name' => ($decider ? $this->hierarchy->roleNameOf($decider) : null) ?? $step->role?->name ?? 'Role #'.$step->role_id,
                    'permission' => null,
                    'by_superior' => $isLevel($step),
                    'by_requester' => $byRequester,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * NOO without a configured rule, and every NOO that was pending before the
     * queue existed: AR confirms code and limit, then AR approves.
     *
     * @return list<array{role_id: null, role_name: string, permission: string}>
     */
    public function nooSteps(): array
    {
        return [
            ['role_id' => null, 'role_name' => 'AR (Konfirmasi kode outlet)', 'permission' => self::CONFIRM_PERMISSION],
            ['role_id' => null, 'role_name' => 'AR (Persetujuan NOO)', 'permission' => self::APPROVE_PERMISSION],
        ];
    }

    public function workflowFor(OutletRequestType $type, ?int $badanUsahaId, ?int $divisiId): ?ApprovalWorkflow
    {
        $candidates = ApprovalWorkflow::query()
            ->with('steps.role')
            ->where('request_type', $type->value)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('badanusaha_id')->orWhere('badanusaha_id', $badanUsahaId))
            ->where(fn ($query) => $query->whereNull('divisi_id')->orWhere('divisi_id', $divisiId))
            ->get();

        return $candidates
            ->sortByDesc(fn (ApprovalWorkflow $workflow): int => ($workflow->divisi_id ? 2 : 0) + ($workflow->badanusaha_id ? 1 : 0))
            ->first();
    }
}
