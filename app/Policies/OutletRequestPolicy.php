<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\OutletRequest;
use App\Models\User;
use App\Services\OutletRequests\ApprovalRouteResolver;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Support\SalesHierarchy;
use Illuminate\Auth\Access\HandlesAuthorization;

class OutletRequestPolicy
{
    use HandlesAuthorization;

    public const LISTING_PERMISSIONS = [
        OutletRequestAuthority::MONITOR,
        ...OutletRequestAuthority::ROLE_STEP_PERMISSIONS,
        OutletRequestAuthority::SUBMIT,
        OutletRequestAuthority::REJECT_NOO,
        ApprovalRouteResolver::CONFIRM_PERMISSION,
        'Approve:Register',
        ApprovalRouteResolver::RESET_PERMISSION,
    ];

    /** Whoever leads a team decides its requests, whatever their role may do. */
    public function viewAny(User $user): bool
    {
        return $user->canAny(self::LISTING_PERMISSIONS)
            || app(SalesHierarchy::class)->descendantIds((int) $user->id) !== [];
    }

    public function view(User $user, OutletRequest $outletRequest): bool
    {
        return app(OutletRequestAuthority::class)->canView($user, $outletRequest);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, OutletRequest $outletRequest): bool
    {
        return false;
    }

    public function delete(User $user, OutletRequest $outletRequest): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
