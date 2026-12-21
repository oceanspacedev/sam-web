<?php

namespace App\Console\Commands;

use App\Models\Register;
use App\Services\OutletRequests\OutletRequestEngine;
use Illuminate\Console\Command;

/**
 * Puts NOOs that were pending before the outlet request queue existed into
 * the queue, on their old confirm-then-approve path. Safe to run again: a
 * register that already has a request is skipped. Register endpoints adopt
 * such a NOO on first use too, so running this is for the web inbox.
 */
class AdoptLegacyNooRequests extends Command
{
    protected $signature = 'outlet-requests:adopt-legacy-noos {--dry-run : Hitung saja tanpa membuat pengajuan}';

    protected $description = 'Masukkan NOO lama yang masih PENDING/CONFIRMED ke antrean pengajuan outlet (jalur lama).';

    public function handle(OutletRequestEngine $engine): int
    {
        $query = Register::query()
            ->where('type', 'NOO')
            ->whereIn('status', ['PENDING', 'CONFIRMED'])
            ->whereNull('matched_outlet_id')
            ->whereDoesntHave('outletRequests');

        $total = (clone $query)->count();
        $this->info(($this->option('dry-run') ? '[DRY-RUN] ' : '')."NOO lama tanpa pengajuan: {$total}");

        if ($this->option('dry-run') || $total === 0) {
            return self::SUCCESS;
        }

        $adopted = 0;
        $query->orderBy('id')->chunkById(200, function ($registers) use ($engine, &$adopted): void {
            foreach ($registers as $register) {
                $engine->nooRequestFor($register) && $adopted++;
            }
        });

        $this->info("Pengajuan dibuat: {$adopted}");

        return self::SUCCESS;
    }
}
