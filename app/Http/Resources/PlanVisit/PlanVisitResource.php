<?php

namespace App\Http\Resources\PlanVisit;

use App\Http\Resources\Outlet\OutletResource;
use App\Http\Resources\Register\RegisterResource;
use App\Http\Resources\UserResource;
use App\Http\Resources\Visit\VisitResource;
use App\Models\Outlet;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full PlanVisit resource with all fields and relationships.
 * Use this for detail views and complete plan visit information.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $outlet_id
 * @property int|null $register_id
 * @property string $visitable_type
 * @property int|null $visitable_id
 * @property string $schedule_scope
 * @property string $period_start
 * @property string $period_end
 * @property int|null $schedule_week
 * @property int|null $schedule_year
 * @property string|null $tanggal_visit
 * @property string|null $realized_at
 * @property int|null $realized_visit_id
 * @property string $created_at
 * @property string $updated_at
 */
class PlanVisitResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $periodStart = $this->period_start ? Carbon::parse($this->period_start) : null;
        $periodEnd = $this->period_end ? Carbon::parse($this->period_end) : null;

        return [
            'id' => $this->id,
            'tanggal_visit' => $this->tanggal_visit ? Carbon::parse($this->tanggal_visit)->getPreciseTimestamp(3) : null,
            'user_id' => $this->user_id,
            'visitable_type' => $this->visitable_type === Outlet::class ? 'outlet' : 'register',
            'visitable_id' => $this->visitable_id,
            // Backward compatibility
            'outlet_id' => $this->outlet_id,
            'register_id' => $this->register_id,
            'schedule_scope' => $this->schedule_scope,
            'period_start' => $periodStart?->getPreciseTimestamp(3),
            'period_end' => $periodEnd?->getPreciseTimestamp(3),
            'schedule_week' => $this->schedule_week,
            'schedule_year' => $this->schedule_year,
            'realized_at' => $this->realized_at ? Carbon::parse($this->realized_at)->getPreciseTimestamp(3) : null,
            'realized_visit_id' => $this->realized_visit_id,
            'is_realized' => (bool) $this->realized_at,
            // Who made the plan: origin is 'self' (the sales, from the app), 'assigned'
            // (management, from the web form or import) or null (not recorded, older data).
            'source' => $this->source,
            'origin' => $this->origin(),
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'nama_lengkap' => $this->creator->nama_lengkap,
            ] : null),
            'can_delete' => $this->canBeDeletedFromApp(),
            // Set when the plan waits for the supervisor (no visitable point, merged prospect).
            'review_reason' => $this->review_reason,
            'can_check_in' => $this->review_reason === null,
            'created_at' => $this->created_at ? Carbon::parse($this->created_at)->getPreciseTimestamp(3) : null,
            'updated_at' => $this->updated_at ? Carbon::parse($this->updated_at)->getPreciseTimestamp(3) : null,

            // Relationships
            'user' => $this->whenLoaded('user', function () {
                return new UserResource($this->user);
            }),
            'visitable' => $this->whenLoaded('visitable', function () {
                if ($this->isOutletVisit()) {
                    return $this->visitable ? new OutletResource($this->visitable) : null;
                }

                return $this->visitable ? new RegisterResource($this->visitable) : null;
            }),
            // Backward compatibility
            'outlet' => $this->whenLoaded('visitable', function () {
                return $this->isOutletVisit() && $this->visitable
                    ? new OutletResource($this->visitable)
                    : null;
            }),
            'register' => $this->whenLoaded('visitable', function () {
                return $this->isRegisterVisit() && $this->visitable
                    ? new RegisterResource($this->visitable)
                    : null;
            }),
            'realized_visit' => $this->whenLoaded('realizedVisit', function () {
                return new VisitResource($this->realizedVisit);
            }),
        ];
    }
}
