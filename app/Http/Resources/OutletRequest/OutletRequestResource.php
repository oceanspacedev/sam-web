<?php

namespace App\Http\Resources\OutletRequest;

use App\Models\ApprovalRequestStep;
use App\Models\Cluster;
use App\Models\OutletRequest;
use App\Models\OutletRequestEvent;
use App\Models\Region;
use App\Services\OutletRequests\OutletRequestAuthority;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * A request as the wire contract describes it. Action flags come from the
 * server's authority for the viewer. A viewer outside the target's scope
 * (a requester whose NOO was matched to another region's customer) sees the
 * request and its decisions, not that customer's data.
 *
 * @mixin OutletRequest
 */
class OutletRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $authority = app(OutletRequestAuthority::class);
        $seesTarget = $viewer && $authority->canSeeTarget($viewer, $this->resource);
        $active = $this->activeStep();

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'outlet_id' => $seesTarget ? $this->outlet_id : null,
            'outlet_detail_id' => $seesTarget ? $this->outlet_detail_id : null,
            'register_id' => $this->register_id,
            'parent_request_id' => $this->parent_request_id,
            'replacement_request_id' => $this->replacement?->id,
            'observation_id' => $this->observation_id,
            'nama_outlet' => $seesTarget ? $this->subjectName() : $this->register?->nama_outlet,
            'kode_outlet' => $seesTarget ? $this->subjectCode() : null,
            'reason' => $this->reason,
            // The credit limit AR sets on a NOO stays in SAM Web.
            'payload' => $this->payload ? (object) [...Arr::except($this->payload, 'limit'), ...$this->areaNames()] : (object) [],
            'before' => $seesTarget ? $this->before : null,
            'evidence' => $this->evidence ?? [],
            'result' => $seesTarget ? $this->result : Arr::only($this->result ?? [], ['replacement_request_id', 'new_customer']),
            'revision' => $this->revision,
            'created_at' => $this->created_at,
            'submitted_at' => $this->submitted_at,
            'closed_at' => $this->closed_at,
            'requested_by' => [
                'id' => $this->requested_by_id,
                'name' => $this->requestedBy?->nama_lengkap,
            ],
            'current_role' => $active?->roleLabel(),
            'current_step_id' => $active?->id,
            'current_step_label' => $active?->waitingLabel(),
            'steps' => $this->currentSteps()->map(fn (ApprovalRequestStep $step): array => [
                'id' => $step->id,
                'position' => $step->position,
                'role' => $step->roleLabel(),
                'status' => $step->status->value,
                'actor_name' => $step->actor_name,
                'reason' => $step->reason,
                'decided_at' => $step->decided_at,
            ])->all(),
            'history' => $this->whenLoaded('events', fn () => $this->events->map(fn (OutletRequestEvent $event): array => [
                'event' => $event->event,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'actor_name' => $event->actor_name,
                'reason' => $event->reason,
                'created_at' => $event->created_at,
            ])->all()),
            'actions' => $viewer ? $authority->actions($viewer, $this->resource) : [],
        ];
    }

    /**
     * The proposed region and cluster by name, for the approver. Only on a single request: a list
     * does not show them.
     *
     * @return array<string, array{id: int, name: string|null}>
     */
    private function areaNames(): array
    {
        if (! $this->resource->relationLoaded('events')) {
            return [];
        }

        return collect(['region' => Region::class, 'cluster' => Cluster::class])
            ->filter(fn (string $model, string $key): bool => filled($this->payload["{$key}_id"] ?? null))
            ->map(fn (string $model, string $key): array => [
                'id' => (int) $this->payload["{$key}_id"],
                'name' => $model::withTrashed()->whereKey($this->payload["{$key}_id"])->value('name'),
            ])
            ->all();
    }
}
