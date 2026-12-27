<?php

namespace App\Notifications;

use App\Enums\OutletRequestNotice;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Models\OutletRequest;
use App\Models\User;
use App\Notifications\Channels\PushChannel;
use App\Notifications\Channels\WhatsAppChannel;
use App\Services\OutletRequests\OutletRequestAuthority;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Middleware\RateLimitedWithRedis;

/**
 * One message about one outlet request to one user. The notifier stores it in
 * the bell of the app and the web itself; {@see via()} is only the push and
 * WhatsApp that follow for whoever can be reached there.
 */
class OutletRequestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const TYPE = 'outlet-request';

    /** Gives a request decided in the same breath the time to drop its message. */
    private const DELAY_SECONDS = 10;

    /** Waiting for its WhatsApp turn is not a failed attempt; $maxExceptions ends the retries. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 30;

    public int $backoff = 30;

    /**
     * @param  string  $type  what is asked for, e.g. "Pindah Alamat"
     * @param  string  $outlet  the outlet as far as the user may see it
     * @param  string  $detail  goes on after either of them, e.g. ", diajukan BUDI"
     * @param  string|null  $task  {@see OutletRequest::openTask()} at the time of sending
     * @param  int|null  $actorId  who caused it, and needs no message about it
     */
    public function __construct(
        string $id,
        public readonly int $requestId,
        public readonly OutletRequestNotice $notice,
        public readonly string $type,
        public readonly string $outlet,
        public readonly string $detail,
        public readonly ?string $task = null,
        public readonly ?int $actorId = null,
    ) {
        $this->id = $id;
        $this->afterCommit();
    }

    /** A message arrives between others and says first what it is about; the bell leads with the outlet. */
    public function title(): string
    {
        return "{$this->notice->label()}: {$this->type}";
    }

    public function body(): string
    {
        return $this->outlet.$this->detail;
    }

    /** Where the app goes when the push is tapped. */
    public function route(): string
    {
        return '/outlet-requests/'.$this->requestId;
    }

    /** @return list<string> */
    public function via(User $user): array
    {
        if (! $this->notice->goesToPhone() || (int) $user->id === $this->actorId) {
            return [];
        }

        return array_keys(array_filter([
            PushChannel::class => $user->pushId() !== null,
            WhatsAppChannel::class => $this->notice->goesToWhatsApp() && $user->wantsWhatsApp(),
        ]));
    }

    public function viaQueues(): array
    {
        return [PushChannel::class => 'notifications', WhatsAppChannel::class => 'notifications'];
    }

    public function withDelay(): int
    {
        return self::DELAY_SECONDS;
    }

    /** @return list<object> */
    public function middleware(User $user, string $channel): array
    {
        $delaySeconds = (int) config('services.whatsapp.queue_delay_seconds', 10);

        return $channel === WhatsAppChannel::class && $delaySeconds > 0
            ? [(new RateLimitedWithRedis('whatsapp-send'))->releaseAfter($delaySeconds)]
            : [];
    }

    /** A message can wait in the queue: drop it once it is no longer up to this user, or WhatsApp was turned off. */
    public function shouldSend(User $user, string $channel): bool
    {
        if ($channel === 'database') {
            return true;
        }

        if ($user->trashed() || ($channel === WhatsAppChannel::class && ! $user->wantsWhatsApp())) {
            return false;
        }

        $request = $this->task === null ? null : OutletRequest::query()->find($this->requestId);

        return $this->task === null
            || ($request?->openTask() === $this->task && app(OutletRequestAuthority::class)->waitsFor($request)->contains($user));
    }

    public function databaseType(User $user): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> Filament's own shape for the web bell, with what the app needs beside it */
    public function toDatabase(User $user): array
    {
        return [
            ...FilamentNotification::make()
                ->title($this->outlet)
                ->body($this->type.$this->detail)
                ->icon($this->notice->icon())
                ->iconColor($this->notice->color())
                ->actions([
                    Action::make('open')
                        ->label('Buka pengajuan')
                        ->url(OutletRequestResource::getUrl('view', ['record' => $this->requestId], isAbsolute: false, panel: 'admin'))
                        ->markAsRead(! $this->notice->isTask()),
                ])
                ->getDatabaseMessage(),
            'outlet_request_id' => $this->requestId,
            'notice' => $this->notice->value,
            'task' => $this->task,
        ];
    }
}
