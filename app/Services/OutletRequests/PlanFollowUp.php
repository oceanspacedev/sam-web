<?php

namespace App\Services\OutletRequests;

use App\Exceptions\PlanVisitRuleException;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\PlanVisit;
use App\Models\Register;
use App\Models\User;
use App\Support\OrganizationalEffectiveGrants;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeps open plans (PJP) consistent with the customer's points. Plans always
 * stay on the master: a plan is only flagged for the supervisor when none of
 * the points its sales can access is active, and unflagged when one is again.
 * Nothing is marked done, deleted or revived automatically.
 */
class PlanFollowUp
{
    public const NO_ACTIVE_POINT = 'Tidak ada titik aktif yang dapat diakses sales untuk outlet ini.';

    public function syncOutlet(Outlet $outlet): void
    {
        // A locking read: the latest committed points, not the transaction's snapshot.
        $details = OutletDetail::query()->where('outlet_id', $outlet->id)->active()->lockForUpdate()->get();

        $this->openPlans(Outlet::class, $outlet->id)
            ->with('user.role')
            ->get()
            ->each(function (PlanVisit $plan) use ($details): void {
                $reachable = $plan->user && $this->hasReachablePoint($plan->user, $details);

                if (! $reachable && $plan->review_reason === null) {
                    $this->flag($plan, self::NO_ACTIVE_POINT);
                } elseif ($reachable && $plan->review_reason === self::NO_ACTIVE_POINT) {
                    $this->flag($plan, null);
                }
            });
    }

    /**
     * A prospect became, or was matched to, a master: its open plans move to
     * the master once, same sales and period. When the sales already plans or
     * visited the master that week, the prospect plan is merged instead: it
     * keeps its history, stops counting as a target, and gains no realization.
     */
    public function convertRegisterPlans(Register $register, Outlet $outlet): void
    {
        $this->openPlans(Register::class, $register->id)->get()->each(function (PlanVisit $plan) use ($outlet): void {
            try {
                $plan->update(['visitable_type' => Outlet::class, 'visitable_id' => $outlet->id]);
            } catch (PlanVisitRuleException $conflict) {
                $plan = $plan->fresh();

                in_array($conflict->reason(), ['plan_week_conflict', 'visited_this_week'], true)
                    ? $this->merge($plan, $outlet)
                    : $this->flag($plan, 'Prospek sudah menjadi outlet '.$outlet->kode_outlet.'. '.$conflict->getMessage());
            } catch (ValidationException $conflict) {
                $this->flag($plan->fresh(), 'Prospek sudah menjadi outlet '.$outlet->kode_outlet.'. Tinjau rencana ini.');
            }
        });
    }

    private function merge(PlanVisit $plan, Outlet $outlet): void
    {
        $monday = $plan->period_start->copy()->startOfWeek(Carbon::MONDAY);
        $masterPlan = PlanVisit::query()
            ->where('user_id', $plan->user_id)
            ->where('visitable_type', Outlet::class)
            ->where('visitable_id', $outlet->id)
            ->whereDate('period_start', '>=', $monday->toDateString())
            ->whereDate('period_start', '<=', $monday->copy()->addDays(6)->toDateString())
            ->orderBy('id')
            ->first();

        PlanVisit::withoutEvents(fn () => $plan->forceFill([
            'merged_at' => now(),
            'merged_into_plan_id' => $masterPlan?->id,
            'review_reason' => $masterPlan
                ? 'Prospek sudah menjadi outlet '.$outlet->kode_outlet.' yang sudah punya rencana minggu ini; rencana ini digabung.'
                : 'Prospek sudah menjadi outlet '.$outlet->kode_outlet.' yang sudah dikunjungi minggu ini; rencana ini digabung tanpa realisasi.',
            'review_flagged_at' => now(),
        ])->save());
    }

    /** @param  Collection<int, OutletDetail>  $details */
    public function hasReachablePoint(User $user, $details): bool
    {
        if (! $user->role) {
            return false;
        }

        if ($user->role->hasFullAccess()) {
            return $details->isNotEmpty();
        }

        $grants = $user->getEffectiveOrganizationalGrants();

        return $details->contains(fn (OutletDetail $detail): bool => OrganizationalEffectiveGrants::coversRecord(
            $grants,
            ...OutletRequestAuthority::scopeOf($detail),
        ));
    }

    /** Plans whose period has not ended, not realized and not deleted. */
    private function openPlans(string $visitableType, int $visitableId): Builder
    {
        return PlanVisit::query()
            ->where('visitable_type', $visitableType)
            ->where('visitable_id', $visitableId)
            ->whereNull('realized_at')
            ->whereDate('period_end', '>=', today()->toDateString());
    }

    private function flag(PlanVisit $plan, ?string $reason): void
    {
        PlanVisit::withoutEvents(fn () => $plan->forceFill([
            'review_reason' => $reason,
            'review_flagged_at' => $reason ? now() : null,
        ])->save());
    }
}
