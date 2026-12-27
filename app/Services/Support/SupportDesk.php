<?php

namespace App\Services\Support;

use App\Enums\SupportStatus;
use App\Exceptions\Api\BadRequestException;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketNotification;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupportDesk
{
    public const REPLY = 'Reply:SupportTicket';

    public const VIEW = 'ViewAny:SupportTicket';

    /**
     * Sending the same client_request_id again returns the first ticket.
     *
     * @param  array{category: string, client_request_id: string, body: string, title?: string|null, source: string, reporter_name: string, reporter?: array|null, device?: array|null}  $input
     * @param  list<string>  $attachments  stored paths
     */
    public function open(?User $reporter, array $input, array $attachments = []): SupportTicket
    {
        $sent = fn (): ?SupportTicket => SupportTicket::query()
            ->where('source', $input['source'])
            ->where('client_request_id', $input['client_request_id'])
            ->where('user_id', $reporter?->id)
            ->first();

        if ($ticket = $sent()) {
            return $ticket;
        }

        try {
            $ticket = DB::transaction(function () use ($reporter, $input, $attachments): SupportTicket {
                $ticket = SupportTicket::query()->create([
                    ...collect($input)->except(['body', 'title'])->all(),
                    'title' => Str::limit(Str::squish($input['title'] ?? '') ?: Str::squish($input['body']), 100),
                    'status' => SupportStatus::Open,
                    'user_id' => $reporter?->id,
                ]);
                $ticket->messages()->create([
                    'user_id' => $reporter?->id,
                    'author_name' => $ticket->reporter_name,
                    'from_staff' => false,
                    'body' => $input['body'],
                    'attachments' => $attachments ?: null,
                ]);

                return $ticket;
            });
        } catch (UniqueConstraintViolationException $conflict) {
            return $sent() ?? throw $conflict;
        }

        $this->tellStaff($ticket, 'Laporan baru dari '.$ticket->reporter_name);

        return $ticket;
    }

    /**
     * A message of the reporter puts the ticket back in the hands of the
     * office, also when it was closed.
     *
     * @param  list<string>  $attachments  stored paths
     */
    public function write(SupportTicket $ticket, User $reporter, string $body, array $attachments, ?string $clientRequestId = null): SupportTicket
    {
        return $this->onLocked($ticket, function (SupportTicket $ticket) use ($reporter, $body, $attachments, $clientRequestId): void {
            if ($clientRequestId && $ticket->messages()->where('client_request_id', $clientRequestId)->exists()) {
                return;
            }

            $this->add($ticket, $reporter, false, $body, $attachments, $clientRequestId);

            if ($ticket->status !== SupportStatus::Open) {
                $ticket->update(['status' => SupportStatus::Open, 'closed_at' => null]);
                DB::afterCommit(fn () => $this->tellStaff($ticket, $ticket->reporter_name.' membalas'));
            }
        });
    }

    /** @param  list<string>  $attachments  stored paths */
    public function reply(SupportTicket $ticket, User $staff, string $body, bool $done, array $attachments = []): SupportTicket
    {
        return $this->onLocked($ticket, function (SupportTicket $ticket) use ($staff, $body, $done, $attachments): void {
            $this->add($ticket, $staff, true, $body, $attachments);
            $ticket->update([
                'status' => $done ? SupportStatus::Done : SupportStatus::Answered,
                'closed_at' => $done ? now() : null,
            ]);
            DB::afterCommit(fn () => $this->tellReporter($ticket, $body, $done));
        });
    }

    /** By the reporter, whose problem is solved. */
    public function close(SupportTicket $ticket): SupportTicket
    {
        return $this->onLocked($ticket, function (SupportTicket $ticket): void {
            if ($ticket->status !== SupportStatus::Done) {
                $ticket->update(['status' => SupportStatus::Done, 'closed_at' => now()]);
            }
        });
    }

    /** @param  Closure(SupportTicket): void  $change */
    private function onLocked(SupportTicket $ticket, Closure $change): SupportTicket
    {
        return DB::transaction(function () use ($ticket, $change): SupportTicket {
            $locked = SupportTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $change($locked);

            return $locked;
        });
    }

    private function add(SupportTicket $ticket, User $author, bool $fromStaff, string $body, array $attachments, ?string $clientRequestId = null): void
    {
        if (blank($body) && $attachments === []) {
            throw new BadRequestException('Tulis pesan atau lampirkan foto.');
        }

        $ticket->messages()->create([
            'client_request_id' => $clientRequestId,
            'user_id' => $author->id,
            'author_name' => $author->nama_lengkap,
            'from_staff' => $fromStaff,
            'body' => $body,
            'attachments' => $attachments ?: null,
        ]);
    }

    private function tellReporter(SupportTicket $ticket, string $body, bool $done): void
    {
        $reporter = $ticket->user;

        if ($reporter && ! $reporter->trashed()) {
            $notification = new SupportTicketNotification((string) Str::uuid(), $ticket->id, $ticket->title, $body, $done);
            $reporter->notifyNow($notification, ['database']);
            // The answer is saved and in the bell: a push that fails must not look like a failed answer.
            rescue(fn () => $reporter->notify($notification));
        }
    }

    /** In the bell of SAM Web only: that is where the office answers. */
    private function tellStaff(SupportTicket $ticket, string $title): void
    {
        rescue(fn () => Notification::make()
            ->title($title)
            ->body($ticket->category->label().': '.$ticket->title)
            ->icon('heroicon-o-lifebuoy')
            ->iconColor('warning')
            ->actions([
                Action::make('open')
                    ->label('Buka laporan')
                    ->url(SupportTicketResource::getUrl('view', ['record' => $ticket->id], isAbsolute: false, panel: 'admin'))
                    ->markAsRead(),
            ])
            ->sendToDatabase($this->staffFor($ticket)));
    }

    /** @return Collection<int, User> super admins only when nobody else answers this reporter */
    private function staffFor(SupportTicket $ticket): Collection
    {
        $superAdmin = config('filament-shield.super_admin.name');
        $staff = User::query()
            ->whereIn('role_id', Role::query()
                ->whereHas('permissions', fn ($permission) => $permission->where('name', self::REPLY))
                ->orWhere('name', $superAdmin)
                ->select('id'))
            ->with('role')
            ->get()
            ->filter(fn (User $user): bool => (int) $user->id !== (int) $ticket->user_id
                && SupportTicket::query()->whereKey($ticket->id)->visibleTo($user)->exists());
        $office = $staff->filter(fn (User $user): bool => $user->role->name !== $superAdmin);

        return ($office->isNotEmpty() ? $office : $staff)->values();
    }
}
