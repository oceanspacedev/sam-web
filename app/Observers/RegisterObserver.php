<?php

namespace App\Observers;

use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\Register;
use App\Services\OutletRequests\OutletRequestEngine;

/**
 * A register's decision status is written by OutletRequestEngine only (it
 * saves registers without events). Any other path that tries to confirm,
 * approve or reject a NOO, or to create a customer from it, is refused, and a
 * NOO that comes into being on any path opens its request. A NOO matched to
 * an existing customer is history: it cannot become a LEAD or a NOO again.
 */
class RegisterObserver
{
    private const DECIDED = ['CONFIRMED', 'APPROVED', 'REJECTED'];

    public function updating(Register $register): void
    {
        if ($register->isDirty('status') && in_array($register->status, self::DECIDED, true)) {
            throw OutletRequestRuleException::because(
                'decision_via_request',
                'Status NOO diubah melalui pengajuan outlet (konfirmasi, setujui, atau tolak).',
            );
        }

        if ($register->isDirty('type') && $register->getOriginal('matched_outlet_id') !== null) {
            throw OutletRequestRuleException::because(
                'register_matched',
                'Register ini sudah dicocokkan dengan outlet terdaftar. Lanjutkan melalui pengajuan pada outlet tersebut.',
            );
        }
    }

    public function saved(Register $register): void
    {
        $becameNoo = $register->wasRecentlyCreated || $register->wasChanged('type');

        if ($becameNoo && strtoupper((string) $register->type) === 'NOO' && in_array($register->status, [null, 'PENDING'], true)) {
            app(OutletRequestEngine::class)->openNoo($register);
        }
    }
}
