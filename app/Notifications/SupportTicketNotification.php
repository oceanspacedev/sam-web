<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Channels\PushChannel;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** Tells a reporter in the app that the office answered. The bell is stored at once, the push follows. */
class SupportTicketNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const TYPE = 'support-ticket';

    public int $tries = 3;

    public int $timeout = 30;

    public int $backoff = 30;

    public function __construct(
        string $id,
        public readonly int $ticketId,
        public readonly string $subject,
        public readonly string $answer,
        public readonly bool $done,
    ) {
        $this->id = $id;
        $this->afterCommit();
    }

    public function label(): string
    {
        return $this->done ? 'Laporan selesai' : 'Dibalas Admin';
    }

    public function title(): string
    {
        return "{$this->label()}: {$this->subject}";
    }

    public function body(): string
    {
        return Str::limit(Str::squish($this->answer), 160);
    }

    public function route(): string
    {
        return '/help/'.$this->ticketId;
    }

    /** @return list<string> */
    public function via(User $user): array
    {
        return $user->pushId() !== null ? [PushChannel::class] : [];
    }

    public function viaQueues(): array
    {
        return [PushChannel::class => 'notifications'];
    }

    public function databaseType(User $user): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $user): array
    {
        return [
            ...FilamentNotification::make()
                ->title($this->subject)
                ->body($this->body())
                ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                ->iconColor($this->done ? 'success' : 'info')
                ->getDatabaseMessage(),
            'support_ticket_id' => $this->ticketId,
            'label' => $this->label(),
        ];
    }
}
