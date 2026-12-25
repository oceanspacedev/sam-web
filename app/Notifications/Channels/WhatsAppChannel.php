<?php

namespace App\Notifications\Channels;

use App\Models\User;
use App\Notifications\OutletRequestNotification;
use App\Services\WhatsAppNotificationService;

class WhatsAppChannel
{
    public function __construct(private WhatsAppNotificationService $whatsApp) {}

    public function send(User $user, OutletRequestNotification $notification): void
    {
        $this->whatsApp->sendOutletRequest((string) $user->whatsapp_number, $notification->title(), $notification->body(), $notification->id);
    }
}
