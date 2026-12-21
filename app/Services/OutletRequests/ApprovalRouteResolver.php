<?php

namespace App\Services\OutletRequests;

use App\Enums\OutletRequestType;
use App\Models\ApprovalWorkflow;

/**
 * The ordered approver steps for a request type in a badan usaha and divisi.
 * Most specific active rule first: (BU, divisi), (BU, any divisi), (any, any).
 * A configured step names a role. A step whose role no longer exists stays in
 * the route under its name, so nobody can skip it and the admin sees why the
 * request is stuck.
 *
 * Without a rule the request goes to AR, decided by AR's capability rather
 * than the role's name: NOO keeps its confirm (code and limit) then approve
 * steps, every other type has one step.
 */
class ApprovalRouteResolver
{
    public const DEFAULT_LABEL = 'AR';

    public const CONFIRM_PERMISSION = 'Confirm:Register';

    private const APPROVE_PERMISSION = 'Approve:Register';

    public const NOO_PERMISSIONS = [self::CONFIRM_PERMISSION, self::APPROVE_PERMISSION];

    /**
     * @return list<array{role_id: int|null, role_name: string, permission: string|null}>
     */
    public function stepsFor(OutletRequestType $type, ?int $badanUsahaId, ?int $divisiId): array
    {
        $workflow = $this->workflowFor($type, $badanUsahaId, $divisiId);

        if ($workflow && $workflow->steps->isNotEmpty()) {
            return $workflow->steps
                ->map(fn ($step): array => [
                    'role_id' => $step->role && ! $step->role->trashed() ? (int) $step->role_id : null,
                    'role_name' => $step->role?->name ?? 'Role #'.$step->role_id,
                    'permission' => null,
                ])
                ->values()
                ->all();
        }

        if ($type === OutletRequestType::Noo) {
            return $this->nooSteps();
        }

        return [['role_id' => null, 'role_name' => self::DEFAULT_LABEL, 'permission' => OutletRequestAuthority::DECIDE]];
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
            ['role_id' => null, 'role_name' => 'AR (Konfirmasi kode & limit)', 'permission' => self::CONFIRM_PERMISSION],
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
