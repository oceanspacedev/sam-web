<?php

namespace App\Observers;

use App\Enums\OperationalStatus;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\Register;
use Illuminate\Support\Facades\Log;

class OutletObserver
{
    /**
     * Handle the Outlet "created" event.
     */
    public function created(Outlet $outlet): void
    {
        $this->createInitialDetail($outlet);

        // Tidak usah sync, hanya update kode_outlet ke register yang approved
        $this->syncKodeOutletToRegisters($outlet);
        Log::channel('outlet')->info('Outlet created - syncing kode_outlet to registers', [
            'outlet_id' => $outlet->id,
            'kode_outlet' => $outlet->kode_outlet,
            'register_id' => $outlet->register_id,
        ]);
    }

    /**
     * Handle the Outlet "updated" event.
     */
    public function updated(Outlet $outlet): void
    {
        $this->syncDetails($outlet);

        // Check if kode_outlet was changed
        if ($outlet->wasChanged('kode_outlet')) {
            $this->syncKodeOutletToRegisters($outlet);
            Log::channel('outlet')->info('Outlet kode_outlet updated', [
                'outlet_id' => $outlet->id,
                'old_kode_outlet' => $outlet->getOriginal('kode_outlet'),
                'new_kode_outlet' => $outlet->kode_outlet,
                'register_id' => $outlet->register_id,
            ]);
        }
    }

    /**
     * Handle the Outlet "deleted" event.
     */
    public function deleted(Outlet $outlet): void
    {
        // No action needed for soft delete
    }

    /**
     * Handle the Outlet "restored" event.
     */
    public function restored(Outlet $outlet): void
    {
        // Sync kode_outlet to related registers when restored
        $this->syncKodeOutletToRegisters($outlet);
    }

    /**
     * Handle the Outlet "force deleted" event.
     */
    public function forceDeleted(Outlet $outlet): void
    {
        // No action needed for force delete
    }

    /**
     * Every master has at least one point. Masters created by any path (NOO
     * approval, admin form, import) get their first point from their own columns.
     */
    private function createInitialDetail(Outlet $outlet): void
    {
        if ($outlet->details()->exists()) {
            return;
        }

        $outlet->details()->create([
            'name' => $outlet->nama_outlet,
            'operational_status' => $outlet->operational_status ?? OperationalStatus::Active,
            'badanusaha_id' => $outlet->badanusaha_id,
            'divisi_id' => $outlet->divisi_id,
            'source_register_id' => $outlet->register_id,
            ...$outlet->only(OutletDetail::MASTER_MIRROR_FIELDS),
        ]);
    }

    /**
     * Points follow their master's badan usaha and divisi. A legacy path that
     * still writes the master's physical columns writes its primary point, so
     * the point and its mirror never disagree.
     */
    private function syncDetails(Outlet $outlet): void
    {
        if ($outlet->wasChanged(['badanusaha_id', 'divisi_id'])) {
            $outlet->details()->each(fn (OutletDetail $detail) => $detail->update([
                'badanusaha_id' => $outlet->badanusaha_id,
                'divisi_id' => $outlet->divisi_id,
            ]));
        }

        $mirrored = array_intersect(array_keys($outlet->getChanges()), OutletDetail::MASTER_MIRROR_FIELDS);

        if ($mirrored !== []) {
            $outlet->primaryDetail()->first()?->update($outlet->only($mirrored));
        }
    }

    /**
     * Sync kode_outlet to related registers.
     */
    private function syncKodeOutletToRegisters(Outlet $outlet): void
    {
        try {
            if (! $outlet->register_id) {
                return;
            }

            $updated = Register::where('id', $outlet->register_id)
                ->where('status', 'APPROVED')
                ->whereNull('deleted_at') // Only active registers
                ->update(['kode_outlet' => $outlet->kode_outlet]);

            if ($updated > 0) {
                Log::channel('outlet')->info('Synced outlet kode_outlet to registers', [
                    'outlet_id' => $outlet->id,
                    'kode_outlet' => $outlet->kode_outlet,
                    'updated_registers' => $updated,
                ]);
            }

        } catch (\Exception $e) {
            Log::channel('outlet')->error('Error syncing kode_outlet to registers', [
                'outlet_id' => $outlet->id,
                'kode_outlet' => $outlet->kode_outlet,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
