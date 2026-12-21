<?php

namespace App\Models;

use App\Enums\ApprovalStepStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request's copy of one approval step, per revision. The copy is taken when
 * the request is submitted, so later workflow edits only affect later requests.
 * A step names either a role (configured route) or a permission (legacy NOO
 * route kept for registers that were pending before the queue existed).
 */
class ApprovalRequestStep extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => ApprovalStepStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(OutletRequest::class, 'outlet_request_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
