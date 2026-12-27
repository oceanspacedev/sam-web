<?php

namespace App\Services\Support;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Enums\SupportCategory;
use App\Enums\SupportStatus;
use App\Filament\Resources\OutletRequests\OutletRequestComparison;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\OutletRequest;
use App\Models\OutletRequestEvent;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\StorageDisk;
use Carbon\CarbonInterface;

/**
 * One report of the help menu, whichever way it is handled: by approval
 * (manual visit, outlet reset) or in a conversation with the office. The app
 * and helpdesk list them together; helpdesk knows four statuses.
 */
final readonly class HelpReport
{
    public const REQUEST = 'P';

    public const TICKET = 'L';

    public const REQUEST_STATUSES = [
        OutletRequestStatus::Pending->value => 'open',
        OutletRequestStatus::Revision->value => 'in_progress',
        OutletRequestStatus::Approved->value => 'done',
        OutletRequestStatus::Rejected->value => 'cancelled',
        OutletRequestStatus::Cancelled->value => 'cancelled',
    ];

    public const TICKET_STATUSES = [
        SupportStatus::Open->value => 'open',
        SupportStatus::Answered->value => 'in_progress',
        SupportStatus::Done->value => 'done',
    ];

    public const STATUSES = ['open', 'in_progress', 'done', 'cancelled'];

    /** Helpdesk shows the key itself in its list, so it has to read well. */
    public const CATEGORY_KEYS = [
        SupportCategory::AppProblem->value => 'KENDALA',
        SupportCategory::Question->value => 'SARAN',
        OutletRequestType::ManualVisit->value => 'VISIT',
        OutletRequestType::ResetDetail->value => 'RESET',
    ];

    private function __construct(private OutletRequest|SupportTicket $record) {}

    public static function of(OutletRequest|SupportTicket $record): self
    {
        return new self($record);
    }

    /** @return array{0: string, 1: int}|null kind and id of a reference like SAM-L12 */
    public static function parseRef(string $ref): ?array
    {
        return preg_match('/^(?:SAM-)?([PL])(\d{1,18})$/i', trim($ref), $found) ? [strtoupper($found[1]), (int) $found[2]] : null;
    }

    /** @return array<string, mixed> a row of "Laporan saya" in the app */
    public function forApp(): array
    {
        $isRequest = $this->record instanceof OutletRequest;

        return [
            'ref' => $this->ref(),
            'outlet_request_id' => $isRequest ? $this->record->id : null,
            'support_ticket_id' => $isRequest ? null : $this->record->id,
            'type_label' => $this->type(),
            'title' => $this->title(),
            'status' => $this->statusCode(),
            'status_label' => $this->statusLabel(),
            // Returned for correction, or answered: the reporter goes on.
            'needs_reporter' => $this->statusCode() === 'in_progress',
            'created_at' => $this->record->created_at,
            'updated_at' => $this->record->updated_at,
        ];
    }

    /** @return array<string, mixed> a row of the ticket list, contract §3.5 */
    public function forList(): array
    {
        $reporter = $this->reporter();

        return [
            'ref' => $this->ref(),
            'url' => $this->url(),
            'track_url' => null,
            'title' => $this->title(),
            'category' => [
                'key' => self::CATEGORY_KEYS[$this->record instanceof OutletRequest ? $this->record->type->value : $this->record->category->value],
                'name' => $this->type(),
            ],
            'reporter' => ['name' => $reporter['name'], 'department' => $reporter['department'], 'business_entity' => $reporter['business_entity']],
            'priority' => null,
            'status' => ['code' => $this->statusCode(), 'label' => $this->statusLabel()],
            'progress' => null,
            'source' => $this->record instanceof SupportTicket && $this->record->source === SupportTicket::FROM_HELPDESK ? 'helpdesk' : 'web',
            'created_at' => $this->record->created_at?->toIso8601String(),
            'updated_at' => $this->record->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> TicketSnapshot, contract §3.4 */
    public function snapshot(): array
    {
        $reporter = $this->reporter();

        return [
            'ref' => $this->ref(),
            'url' => $this->url(),
            'track_url' => null,
            'status' => ['code' => $this->statusCode(), 'label' => $this->statusLabel()],
            'summary' => collect([
                'Jenis' => $this->type(),
                'Pelapor' => $reporter['name'],
                'Jabatan' => $reporter['department'],
                'Badan usaha' => $reporter['business_entity'],
                'Nomor WhatsApp' => $reporter['phone'],
                ...$this->details(),
            ])->filter()->map(fn (string $value, string $label): array => ['label' => $label, 'value' => $value])->values()->all(),
            'items' => [],
            'timeline' => $this->timeline(),
            'comments' => $this->comments(),
            'files' => $this->files(),
            'updated_at' => $this->record->updated_at->toIso8601String(),
        ];
    }

    private function ref(): string
    {
        return 'SAM-'.($this->record instanceof OutletRequest ? self::REQUEST : self::TICKET).$this->record->id;
    }

    private function type(): string
    {
        return $this->record instanceof OutletRequest ? $this->record->type->label() : $this->record->category->label();
    }

    private function title(): string
    {
        return $this->record instanceof OutletRequest
            ? ($this->record->subjectName() ?? 'Outlet').($this->record->subjectCode() ? " ({$this->record->subjectCode()})" : '')
            : $this->record->title;
    }

    private function statusCode(): string
    {
        return $this->record instanceof OutletRequest
            ? self::REQUEST_STATUSES[$this->record->status->value] ?? 'open'
            : self::TICKET_STATUSES[$this->record->status->value];
    }

    private function statusLabel(): string
    {
        return ($this->record instanceof OutletRequest ? $this->record->activeStep()?->waitingLabel() : null) ?? $this->record->status->label();
    }

    private function url(): string
    {
        return $this->record instanceof OutletRequest
            ? OutletRequestResource::getUrl('view', ['record' => $this->record->id], panel: 'admin')
            : SupportTicketResource::getUrl('view', ['record' => $this->record->id], panel: 'admin');
    }

    /** @return array{name: string, department: ?string, business_entity: ?string, phone: ?string} */
    private function reporter(): array
    {
        $user = $this->record instanceof OutletRequest ? $this->record->requestedBy : $this->record->user;
        $given = $this->record instanceof SupportTicket ? ($this->record->reporter ?? []) : [];

        return [
            'name' => $user?->nama_lengkap ?? $this->record->reporter_name ?? '-',
            'department' => $user instanceof User ? $user->role?->name : ($given['unit'] ?? $given['job_title'] ?? null),
            'business_entity' => $user instanceof User ? $user->badanUsahas->first()?->name : ($given['business_entity'] ?? null),
            'phone' => $user instanceof User ? $user->whatsapp_number : ($given['phone'] ?? null),
        ];
    }

    /** @return array<string, string> */
    private function details(): array
    {
        if ($this->record instanceof SupportTicket) {
            return ['Isi laporan' => (string) $this->record->messages->first()?->body, ...$this->record->device ?? []];
        }

        return [
            'Toko' => $this->title(),
            ...collect(OutletRequestComparison::rows($this->record))->pluck('after', 'field')->all(),
            'Alasan' => (string) $this->record->reason,
        ];
    }

    /** @return list<array{at: string, label: string, note: ?string}> */
    private function timeline(): array
    {
        if ($this->record instanceof SupportTicket) {
            return array_values(array_filter([
                self::moment($this->record->created_at, 'Laporan dikirim'),
                $this->record->closed_at ? self::moment($this->record->closed_at, 'Selesai') : null,
            ]));
        }

        return $this->record->events
            ->map(function (OutletRequestEvent $event): ?array {
                $label = match ($event->event) {
                    'SUBMITTED' => 'Laporan dikirim',
                    'STEP_APPROVED' => 'Disetujui, lanjut ke tahap berikutnya',
                    'REVISION_REQUESTED' => 'Dikembalikan untuk diperbaiki',
                    'RESUBMITTED' => 'Dikirim ulang',
                    'APPROVED' => 'Disetujui',
                    'REJECTED' => 'Ditolak',
                    'CANCELLED' => 'Dibatalkan',
                    default => null,
                };

                return $label ? self::moment($event->created_at, $label, collect([$event->actor_name, $event->reason])->filter()->implode(': ') ?: null) : null;
            })
            ->filter()->values()->all();
    }

    private static function moment(CarbonInterface $at, string $label, ?string $note = null): array
    {
        return ['at' => $at->toIso8601String(), 'label' => $label, 'note' => $note];
    }

    /** @return list<array{id: string, author: string, body: string, at: string}> */
    private function comments(): array
    {
        return $this->record instanceof OutletRequest ? [] : $this->record->messages->skip(1)
            ->map(fn (SupportMessage $message): array => [
                'id' => (string) $message->id,
                'author' => $message->from_staff ? 'Admin SAM' : $message->author_name,
                'body' => $message->body,
                'at' => $message->created_at->toIso8601String(),
            ])->values()->all();
    }

    /** @return list<array{name: string, url: string}> */
    private function files(): array
    {
        $paths = $this->record instanceof OutletRequest
            ? $this->record->evidence ?? []
            : $this->record->messages->flatMap(fn (SupportMessage $message): array => $message->attachments ?? []);

        return collect($paths)->values()
            ->map(fn (string $path, int $index): array => ['name' => 'Lampiran '.($index + 1).'.'.pathinfo($path, PATHINFO_EXTENSION), 'url' => StorageDisk::url($path)])
            ->all();
    }
}
