<?php

namespace App\Services\OutletRequests;

use App\Enums\OutletRequestNotice;
use App\Enums\OutletRequestStatus;
use App\Models\OutletRequest;
use App\Models\OutletRequestEvent;
use App\Models\User;
use App\Notifications\OutletRequestNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Tells whoever has to act on an outlet request, and its requester how it
 * ended. Everything runs on the locked request, and who has to act is always
 * read from its state, never from the event that led here: a message can
 * arrive late, twice or not at all, and {@see askAll()} still sets it right.
 */
class OutletRequestNotifier
{
    private const RELATIONS = ['allSteps', 'requestedBy', 'outlet.details', 'detail', 'register'];

    /** The events that put somebody to work after a request was sent. */
    private const MOVES_ON = ['RESUBMITTED', 'STEP_APPROVED', 'REVISION_REQUESTED', 'REQUESTER_LEFT'];

    public function __construct(private OutletRequestAuthority $authority) {}

    public function announce(int $requestId, string $event, ?User $actor, ?string $reason): void
    {
        $this->onLocked($requestId, function (OutletRequest $request) use ($event, $actor, $reason): void {
            $this->ask($request);

            $outcome = OutletRequestNotice::outcomeOf($event);
            $requester = $request->requestedBy;

            if ($outcome && $requester && ! $requester->trashed() && ! $requester->is($actor)) {
                $this->send($requester, new OutletRequestNotification(
                    (string) Str::uuid(),
                    $request->id,
                    $outcome,
                    $request->type->label(),
                    $this->subject($request, $requester),
                    $reason ? '. Alasan: '.$reason : '',
                    actorId: $actor?->id,
                ));
            }
        });
    }

    /**
     * Asks everyone a request waits for who was not told yet: a step waited
     * too long, the requester got another superior, or a message got lost.
     * Safe to run at any time: nobody is asked twice about the same step.
     */
    public function askAll(): int
    {
        return OutletRequest::query()
            ->where(fn (Builder $waiting) => $waiting
                ->undecided()
                // Hundreds of adopted ones wait untouched: {@see ask()} would find nobody to ask.
                ->where(fn (Builder $known) => $known
                    ->where('route', '!=', OutletRequest::ROUTE_LEGACY)
                    ->orWhereHas('events', fn (Builder $events) => $events->whereIn('event', self::MOVES_ON))))
            ->orWhereIn('id', self::openBells()->whereNotNull('outlet_request_id')->select('outlet_request_id'))
            ->pluck('id')
            ->sum(fn (int $id): int => rescue(fn (): int => $this->onLocked($id, $this->ask(...)), 0));
    }

    /**
     * Makes the open bells of a request those of the people it waits for now.
     *
     * @return int how many of them heard of it for the first time
     */
    private function ask(OutletRequest $request): int
    {
        $opening = $request->events()->whereIn('event', ['SUBMITTED', ...self::MOVES_ON])->reorder('id', 'desc')->first();
        // Adopted from before the queue existed: AR knows these, and would get them all at once.
        $adopted = ($opening?->data['route'] ?? null) === OutletRequest::ROUTE_LEGACY;
        $people = $opening === null || $adopted ? new Collection : $this->authority->waitsFor($request);
        $bells = $people->map(fn (User $user): string => self::taskId($request, $user));

        // By key: a search here would lock the bells of other requests too.
        $done = self::openBells()->where('outlet_request_id', $request->id)->whereKeyNot($bells)->pluck('id');
        DatabaseNotification::query()->whereKey($done)->update(['read_at' => now()]);

        // Asked before and in turn again, after somebody else was.
        $told = DatabaseNotification::query()->whereKey($bells)->get();
        DatabaseNotification::query()->whereKey($told->whereNotNull('read_at')->modelKeys())->update(['read_at' => null, 'created_at' => now()]);

        $new = $people->whereNotIn('id', $told->pluck('notifiable_id'));
        // One recipient who cannot be reached must not keep the others from hearing about it.
        $new->each(fn (User $user) => rescue(fn () => $this->send($user, $this->task($request, $opening, $user))));

        return $new->count();
    }

    private function task(OutletRequest $request, OutletRequestEvent $opening, User $user): OutletRequestNotification
    {
        $step = $request->activeStep();
        $notice = match (true) {
            $request->status === OutletRequestStatus::Revision => OutletRequestNotice::Revise,
            $step?->isLateTurnOf($user) === true => OutletRequestNotice::Overdue,
            default => OutletRequestNotice::Decide,
        };
        $detail = match ($notice) {
            OutletRequestNotice::Revise => $opening->reason ? '. Alasan: '.$opening->reason : '',
            OutletRequestNotice::Overdue => ", {$this->submitter($request)}, menunggu sejak {$step->pending_since->translatedFormat('j M Y')}",
            default => ', '.$this->submitter($request),
        };

        return new OutletRequestNotification(
            self::taskId($request, $user),
            $request->id,
            $notice,
            $request->type->label(),
            $this->subject($request, $user),
            $detail,
            $request->openTask(),
            $opening->actor_id,
        );
    }

    /** The bell never waits for a queue worker; push and WhatsApp follow once the bell is stored. */
    private function send(User $user, OutletRequestNotification $notification): void
    {
        $user->notifyNow($notification, ['database']);
        $user->notify($notification);
    }

    /**
     * No plain read comes before the lock: it would hide what others commit
     * during the wait.
     *
     * @template T
     *
     * @param  callable(OutletRequest): T  $tell
     * @return T
     */
    private function onLocked(int $requestId, callable $tell): mixed
    {
        return DB::transaction(fn (): mixed => $tell(
            OutletRequest::query()->lockForUpdate()->findOrFail($requestId)->load(self::RELATIONS),
        ));
    }

    /** What somebody was asked to do and that was not closed yet. */
    private static function openBells(): Builder
    {
        return DatabaseNotification::query()->whereNull('read_at')->whereNotNull('data->task');
    }

    /** One bell per person per task, whatever sends it. */
    private static function taskId(OutletRequest $request, User $user): string
    {
        return Uuid::uuid3(Uuid::NAMESPACE_OID, "outlet-request:{$request->id}:{$request->openTask()}:{$user->id}")->toString();
    }

    private function submitter(OutletRequest $request): string
    {
        return 'diajukan '.($request->requestedBy?->nama_lengkap ?? '-').($request->requesterLeft() ? ' (sudah keluar)' : '');
    }

    /** Names the outlet only as far as the reader may see it, like the request itself does. */
    private function subject(OutletRequest $request, User $reader): string
    {
        $seesTarget = $this->authority->canSeeTarget($reader, $request);
        $name = $seesTarget ? $request->subjectName() : $request->register?->nama_outlet;
        $code = $seesTarget ? $request->subjectCode() : null;

        return ($name ?? 'Outlet').($code ? " ({$code})" : '');
    }
}
