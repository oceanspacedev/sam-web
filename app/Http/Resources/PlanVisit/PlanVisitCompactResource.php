<?php

namespace App\Http\Resources\PlanVisit;

use App\Http\Resources\Outlet\OutletDetailCompactResource;
use App\Models\Outlet;
use App\Services\SystemSettingResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Compact version of PlanVisit resource for list views.
 * Returns minimal fields for calendar and list displays.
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
 */
class PlanVisitCompactResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $systemSettings = $request->attributes->get('system_setting_resolver');
        if (! $systemSettings instanceof SystemSettingResolver) {
            $systemSettings = app(SystemSettingResolver::class);
            $request->attributes->set('system_setting_resolver', $systemSettings);
        }

        $periodStart = $this->period_start ? Carbon::parse($this->period_start) : null;
        $periodEnd = $this->period_end ? Carbon::parse($this->period_end) : null;
        $isRegisterVisit = $this->isRegisterVisit();
        $registerType = $isRegisterVisit
            ? (strtoupper((string) $this->visitable?->type) === 'LEAD' ? 'LEAD' : 'NOO')
            : null;
        $targetType = $isRegisterVisit ? 'register' : 'outlet';
        $targetTypeLabel = $isRegisterVisit ? 'REGISTER' : 'OUTLET';
        $targetBadgeLabel = $isRegisterVisit ? $registerType : 'OUTLET';
        // An outlet's location is a point the viewer covers (its first visitable one when loaded).
        $place = ! $isRegisterVisit && $this->visitable instanceof Outlet
            ? $this->visitable->pointFor($request->user())
            : $this->visitable;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'visitable_type' => $targetType,
            'visitable_id' => $this->visitable_id,
            // Backward compatibility
            'outlet_id' => $this->outlet_id,
            'register_id' => $this->register_id,
            'target_type' => $targetType,
            'target_type_label' => $targetTypeLabel,
            'type_register' => $registerType,
            'register_type' => $registerType,
            'target_badge_label' => $targetBadgeLabel,
            'schedule_scope' => $this->schedule_scope,
            'period_start' => $periodStart?->toDateString(),
            'period_end' => $periodEnd?->toDateString(),
            'schedule_week' => $this->schedule_week,
            'schedule_year' => $this->schedule_year,
            'tanggal_visit' => $this->tanggal_visit ? Carbon::parse($this->tanggal_visit)->toDateString() : null,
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
            'visitable' => $this->whenLoaded('visitable', function () use ($systemSettings, $targetType, $targetTypeLabel, $registerType, $targetBadgeLabel, $place, $isRegisterVisit) {
                return [
                    'id' => $this->visitable?->id,
                    'kode_outlet' => $this->visitable?->kode_outlet,
                    'nama_outlet' => $this->visitable?->nama_outlet,
                    'distric' => $place?->distric,
                    'latlong' => $place?->latlong,
                    'alamat_outlet' => $place?->alamat_outlet,
                    'target_type' => $targetType,
                    'target_type_label' => $targetTypeLabel,
                    'type_register' => $registerType,
                    'register_type' => $registerType,
                    'target_badge_label' => $targetBadgeLabel,
                    'radius' => $this->visitable_type === Outlet::class
                        ? ($place?->radius ? (int) $place->radius : 100)
                        : $systemSettings->defaultRegisterRadiusForIds(
                            $this->visitable?->badanusaha_id ? (int) $this->visitable->badanusaha_id : null,
                            $this->visitable?->divisi_id ? (int) $this->visitable->divisi_id : null,
                            $this->visitable?->region_id ? (int) $this->visitable->region_id : null,
                            $this->visitable?->cluster_id ? (int) $this->visitable->cluster_id : null,
                        ),
                    'operational_status' => $isRegisterVisit ? null : $this->visitable?->operational_status?->value,
                    'details' => $this->when(
                        ! $isRegisterVisit && (bool) $this->visitable?->relationLoaded('details'),
                        fn () => OutletDetailCompactResource::collection($this->visitable->details),
                    ),
                ];
            }),
            // Backward compatibility
            'outlet' => $this->whenLoaded('visitable', function () use ($place) {
                return $this->isOutletVisit() ? [
                    'id' => $this->visitable?->id,
                    'kode_outlet' => $this->visitable?->kode_outlet,
                    'nama_outlet' => $this->visitable?->nama_outlet,
                    'distric' => $place?->distric,
                    'latlong' => $place?->latlong,
                    'alamat_outlet' => $place?->alamat_outlet,
                    'radius' => $place?->radius ? (int) $place->radius : 100,
                ] : null;
            }),
            'register' => $this->whenLoaded('visitable', function () use ($systemSettings) {
                return $this->isRegisterVisit() ? [
                    'id' => $this->visitable?->id,
                    'kode_outlet' => $this->visitable?->kode_outlet,
                    'nama_outlet' => $this->visitable?->nama_outlet,
                    'distric' => $this->visitable?->distric,
                    'latlong' => $this->visitable?->latlong,
                    'alamat_outlet' => $this->visitable?->alamat_outlet,
                    'radius' => $systemSettings->defaultRegisterRadiusForIds(
                        $this->visitable?->badanusaha_id ? (int) $this->visitable->badanusaha_id : null,
                        $this->visitable?->divisi_id ? (int) $this->visitable->divisi_id : null,
                        $this->visitable?->region_id ? (int) $this->visitable->region_id : null,
                        $this->visitable?->cluster_id ? (int) $this->visitable->cluster_id : null,
                    ),
                ] : null;
            }),
        ];
    }
}
