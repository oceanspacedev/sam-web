<?php

namespace App\Console\Commands;

use App\Services\OutletRequests\OutletRequestEngine;
use App\Services\OutletRequests\OutletRequestNotifier;
use Illuminate\Console\Command;

class AskDeciders extends Command
{
    protected $signature = 'outlet-requests:ask-deciders';

    protected $description = 'Beri tahu siapa pun yang kini berhak memutuskan sebuah pengajuan tetapi belum diberi tahu: atasan berikutnya, AR, atau atasan baru. Pengajuan yang dikembalikan ke pengaju yang sudah keluar kembali dulu ke pemeriksanya.';

    public function handle(OutletRequestEngine $engine, OutletRequestNotifier $notifier): int
    {
        $this->info('Kembali ke pemeriksa: '.$engine->takeBackFromLeavers());
        $this->info('Pemberitahuan dikirim: '.$notifier->askAll());

        return self::SUCCESS;
    }
}
