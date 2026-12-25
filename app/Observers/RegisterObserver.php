<?php

namespace App\Observers;

use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\Register;
use App\Services\OutletRequests\OutletRequestEngine;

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
