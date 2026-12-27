<?php

namespace App\Services\Registers;

use App\Enums\OutletRequestStatus as Status;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Models\User;
use App\Services\OutletRequests\OutletRequestEngine;

/**
 * Earlier sends of a registration whose answer got lost before the sales changed the form. The
 * new send takes their place, as long as nobody has worked with what arrived first.
 */
class ReplacedRegistrations
{
    public function __construct(private OutletRequestEngine $requests) {}

    /**
     * Run inside the transaction that stores the new registration.
     *
     * @param  list<string>  $requestIds  client_request_id of the earlier sends; most never arrived
     */
    public function withdraw(User $sender, array $requestIds): void
    {
        if ($requestIds === []) {
            return;
        }

        $registers = Register::query()
            ->where('created_by_id', $sender->id)
            ->whereIn('client_request_id', $requestIds)
            ->get();

        foreach ($registers as $register) {
            // Locked in the order a decision takes them: the request, then the registration.
            $requests = $register->outletRequests()->with('allSteps')->lockForUpdate()->get();
            $register = Register::query()->whereKey($register->id)->lockForUpdate()->first();

            if (! $register) {
                continue;
            }

            if ($this->isHandled($register, $requests->all())) {
                throw OutletRequestRuleException::because(
                    'registration_handled',
                    "Registrasi {$register->nama_outlet} sudah diterima dan sudah diproses, jadi perubahan terakhir tidak tersimpan. Cek di menu Register, lalu hapus draft ini.",
                    ['register_id' => $register->id],
                    409,
                );
            }

            foreach ($requests as $request) {
                $this->requests->decide($request, $sender, ['action' => 'CANCEL', 'reason' => 'Diganti kiriman ulang dengan isian terbaru.']);
            }

            $register->refresh()->delete();
        }
    }

    /** @param  list<OutletRequest>  $requests */
    private function isHandled(Register $register, array $requests): bool
    {
        if (! in_array($register->status, [null, 'PENDING'], true)
            || $register->matched_outlet_id
            || $register->visits()->exists()
            || $register->planVisits()->exists()) {
            return true;
        }

        foreach ($requests as $request) {
            if ($request->status !== Status::Pending || $request->allSteps->contains(fn ($step): bool => $step->decided_at !== null)) {
                return true;
            }
        }

        return false;
    }
}
