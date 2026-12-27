<?php

namespace App\Notifications\Channels;

use App\Helpers\SendNotif;
use App\Models\User;
use App\Notifications\OutletRequestNotification;
use App\Notifications\SupportTicketNotification;
use RuntimeException;

class PushChannel
{
    public function send(User $user, OutletRequestNotification|SupportTicketNotification $notification): void
    {
        $sent = SendNotif::sendMessage(
            $notification->body(),
            [$user->pushId()],
            $notification->title(),
            // The app shows an arriving push only to the user it was meant for.
            ['route' => $notification->route(), 'user_id' => $user->id],
            $notification->id,
        );

        if (! $sent) {
            throw new RuntimeException('Push gagal dikirim.');
        }
    }
}
