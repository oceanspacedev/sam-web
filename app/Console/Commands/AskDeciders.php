<?php

namespace App\Console\Commands;

use App\Services\OutletRequests\OutletRequestNotifier;
use Illuminate\Console\Command;

class AskDeciders extends Command
{
    protected $signature = 'outlet-requests:ask-deciders';

    protected $description = 'Beri tahu siapa pun yang kini berhak memutuskan sebuah pengajuan tetapi belum diberi tahu: atasan berikutnya, AR, atau atasan baru.';

    public function handle(OutletRequestNotifier $notifier): int
    {
        $this->info('Pemberitahuan dikirim: '.$notifier->askAll());

        return self::SUCCESS;
    }
}
