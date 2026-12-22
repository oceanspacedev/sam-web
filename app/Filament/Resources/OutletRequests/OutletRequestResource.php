<?php

namespace App\Filament\Resources\OutletRequests;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Filament\Infolists\Components\StorageImageEntry;
use App\Filament\Resources\OutletRequests\Pages\ListOutletRequests;
use App\Filament\Resources\OutletRequests\Pages\ViewOutletRequest;
use App\Filament\Resources\Outlets\OutletResource;
use App\Filament\Resources\Registers\RegisterResource;
use App\Models\ApprovalRequestStep;
use App\Models\OutletRequest;
use App\Models\OutletRequestEvent;
use App\Models\User;
use App\Services\OutletRequests\ApprovalRouteResolver;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Support\StorageDisk;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class OutletRequestResource extends Resource
{
    protected static ?string $model = OutletRequest::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-stack';

    protected static ?string $navigationLabel = 'Pengajuan Outlet';

    protected static ?string $modelLabel = 'Pengajuan Outlet';

    protected static ?string $pluralModelLabel = 'Pengajuan Outlet';

    protected static ?int $navigationSort = 3;

    public const RELATIONS = ['requestedBy', 'register', 'outlet', 'outlet.details', 'detail', 'allSteps'];

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('type')
                    ->label('Jenis')
                    ->formatStateUsing(fn (OutletRequestType $state): string => $state->label())
                    ->badge(),
                TextColumn::make('subject')
                    ->label('Outlet')
                    ->state(fn (OutletRequest $record): string => self::subject($record))
                    ->description(fn (OutletRequest $record): ?string => self::seesTarget($record) ? $record->detail?->name : null),
                TextColumn::make('requestedBy.nama_lengkap')->label('Pengaju'),
                TextColumn::make('status')
                    ->label('Status')
                    ->formatStateUsing(fn (OutletRequestStatus $state): string => $state->label())
                    ->color(fn (OutletRequestStatus $state): string => $state->color())
                    ->badge(),
                TextColumn::make('active_step')
                    ->label('Tahap')
                    ->state(fn (OutletRequest $record): ?string => $record->activeStep()?->waitingLabel())
                    ->placeholder('—'),
                IconColumn::make('stuck')
                    ->label('Kendala')
                    ->state(fn (OutletRequest $record): bool => self::isStuck($record))
                    ->boolean()
                    ->trueIcon('heroicon-o-exclamation-triangle')
                    ->trueColor('danger')
                    ->falseIcon('')
                    ->visible(fn (): bool => self::isAdmin()),
                TextColumn::make('created_at')->label('Diajukan')->dateTime('d M Y H:i')->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('type')->label('Jenis')->options(OutletRequestType::options()),
                SelectFilter::make('status')->label('Status')->options(OutletRequestStatus::options()),
            ])
            ->recordActions([ViewAction::make()])
            ->paginationPageOptions([10, 25, 50]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Kendala')
                ->description('Belum ada pemeriksa yang memenuhi tahap aktif (role atau izin dan cakupan wilayah). Tahap tidak dilompati: tetapkan pengguna untuk role tersebut atau perbaiki jalur persetujuan.')
                ->icon('heroicon-o-exclamation-triangle')
                ->iconColor('danger')
                ->visible(fn (OutletRequest $record): bool => self::isAdmin() && self::isStuck($record))
                ->schema([
                    TextEntry::make('stuck_step')->label('Tahap')->state(fn (OutletRequest $record): ?string => $record->activeStep()?->role_name),
                ]),
            Section::make('Ringkasan')
                ->columns(3)
                ->schema([
                    TextEntry::make('type')->label('Jenis')->formatStateUsing(fn (OutletRequestType $state): string => $state->label())->badge(),
                    TextEntry::make('status')->label('Status')
                        ->formatStateUsing(fn (OutletRequestStatus $state): string => $state->label())
                        ->color(fn (OutletRequestStatus $state): string => $state->color())
                        ->badge(),
                    TextEntry::make('active_step')->label('Tahap aktif')
                        ->state(fn (OutletRequest $record): ?string => $record->activeStep()?->waitingLabel())
                        ->placeholder('—'),
                    TextEntry::make('subject')->label('Outlet')
                        ->state(fn (OutletRequest $record): string => self::subject($record))
                        ->url(fn (OutletRequest $record): ?string => self::seesTarget($record) && $record->outlet_id && $record->outlet
                            ? OutletResource::getUrl('view', ['record' => $record->outlet_id])
                            : null),
                    TextEntry::make('detail.name')->label('Titik')
                        ->visible(fn (OutletRequest $record): bool => self::seesTarget($record) && $record->outlet_detail_id !== null),
                    TextEntry::make('register.nama_outlet')->label('Register asal')
                        ->url(fn (OutletRequest $record): ?string => $record->register_id ? RegisterResource::getUrl('view', ['record' => $record->register_id]) : null)
                        ->visible(fn (OutletRequest $record): bool => $record->register_id !== null),
                    TextEntry::make('requestedBy.nama_lengkap')->label('Pengaju'),
                    TextEntry::make('submitted_at')->label('Diajukan')->dateTime('d M Y H:i')->placeholder('—'),
                    TextEntry::make('closed_at')->label('Ditutup')->dateTime('d M Y H:i')->placeholder('—'),
                    TextEntry::make('parent_request_id')->label('Dialihkan dari')
                        ->formatStateUsing(fn ($state): string => '#'.$state)
                        ->url(fn (OutletRequest $record): ?string => $record->parent_request_id ? self::getUrl('view', ['record' => $record->parent_request_id]) : null)
                        ->visible(fn (OutletRequest $record): bool => $record->parent_request_id !== null),
                    TextEntry::make('replacement.id')->label('Pengajuan pengganti')
                        ->formatStateUsing(fn ($state): string => '#'.$state)
                        ->url(fn (OutletRequest $record): ?string => $record->replacement ? self::getUrl('view', ['record' => $record->replacement->id]) : null)
                        ->visible(fn (OutletRequest $record): bool => $record->replacement !== null),
                    TextEntry::make('revision')->label('Revisi'),
                    TextEntry::make('visits_count')->label('Kunjungan sebelum ada keputusan')
                        ->state(fn (OutletRequest $record): int => $record->visits()->count())
                        ->visible(fn (OutletRequest $record): bool => $record->visits()->exists()),
                    TextEntry::make('reason')->label('Alasan pengaju')->placeholder('—')->columnSpanFull(),
                ]),
            Section::make('Data lama dan usulan')
                ->schema([
                    TextEntry::make('out_of_scope')
                        ->hiddenLabel()
                        ->state('Data pelanggan yang dicocokkan berada di luar akses Anda.')
                        ->visible(fn (OutletRequest $record): bool => ! self::seesTarget($record)),
                    RepeatableEntry::make('comparison')
                        ->hiddenLabel()
                        ->state(fn (OutletRequest $record): array => OutletRequestComparison::rows($record))
                        ->visible(fn (OutletRequest $record): bool => self::seesTarget($record))
                        ->table([
                            TableColumn::make('Bidang'),
                            TableColumn::make('Sebelum'),
                            TableColumn::make('Usulan'),
                        ])
                        ->schema([
                            TextEntry::make('field'),
                            TextEntry::make('before'),
                            TextEntry::make('after')->color(fn (Get $get): ?string => $get('changed') ? 'warning' : null),
                        ]),
                ]),
            Section::make('Foto, video, dan bukti')
                ->visible(fn (OutletRequest $record): bool => self::seesTarget($record) && (OutletRequestComparison::media($record) !== [] || filled($record->evidence)))
                ->schema(fn (OutletRequest $record): array => [
                    Grid::make(4)->schema(collect(OutletRequestComparison::media($record))->flatMap(fn (array $file): array => $file['field'] === 'video'
                        ? [TextEntry::make('media_video')->label('Video (usulan)')->state('Buka video')->url(StorageDisk::url($file['after']), true)]
                        : [
                            StorageImageEntry::make('media_before_'.$file['field'])->label($file['label'].' (sebelum)')->state($file['before'])->placeholder('—'),
                            StorageImageEntry::make('media_after_'.$file['field'])->label($file['label'].' (usulan)')->state($file['after']),
                        ])->all()),
                    TextEntry::make('evidence')
                        ->label('Bukti')
                        ->state(fn (OutletRequest $record): ?HtmlString => filled($record->evidence)
                            ? new HtmlString(collect($record->evidence)->map(fn (string $path, int $index): string => '<a class="text-primary-600 underline" target="_blank" href="'.e(StorageDisk::url($path)).'">Bukti '.($index + 1).'</a>')->implode(' · '))
                            : null)
                        ->placeholder('—'),
                ]),
            Section::make('Tahap persetujuan')
                ->schema([
                    RepeatableEntry::make('steps')
                        ->hiddenLabel()
                        ->state(fn (OutletRequest $record): array => $record->currentSteps()->map(fn (ApprovalRequestStep $step): array => [
                            'position' => $step->position,
                            'role' => $step->role_name,
                            'status' => $step->status->label(),
                            'actor' => $step->actor_name,
                            'decided_at' => $step->decided_at?->format('d M Y H:i'),
                            'reason' => $step->reason,
                        ])->all())
                        ->table([
                            TableColumn::make('#'),
                            TableColumn::make('Pemeriksa'),
                            TableColumn::make('Status'),
                            TableColumn::make('Oleh'),
                            TableColumn::make('Waktu'),
                            TableColumn::make('Catatan'),
                        ])
                        ->schema([
                            TextEntry::make('position'),
                            TextEntry::make('role'),
                            TextEntry::make('status'),
                            TextEntry::make('actor')->placeholder('—'),
                            TextEntry::make('decided_at')->placeholder('—'),
                            TextEntry::make('reason')->placeholder('—'),
                        ]),
                ]),
            Section::make('Riwayat')
                ->collapsible()
                ->schema([
                    RepeatableEntry::make('history')
                        ->hiddenLabel()
                        ->state(fn (OutletRequest $record): array => $record->events->map(fn (OutletRequestEvent $event): array => [
                            'at' => $event->created_at?->format('d M Y H:i'),
                            'event' => $event->event,
                            'status' => trim(($event->from_status ? OutletRequestStatus::tryFrom($event->from_status)?->label().' → ' : '').(OutletRequestStatus::tryFrom((string) $event->to_status)?->label() ?? '')),
                            'actor' => $event->actor_name,
                            'reason' => $event->reason,
                        ])->all())
                        ->table([
                            TableColumn::make('Waktu'),
                            TableColumn::make('Peristiwa'),
                            TableColumn::make('Status'),
                            TableColumn::make('Oleh'),
                            TableColumn::make('Alasan'),
                        ])
                        ->schema([
                            TextEntry::make('at'),
                            TextEntry::make('event'),
                            TextEntry::make('status')->placeholder('—'),
                            TextEntry::make('actor')->placeholder('—'),
                            TextEntry::make('reason')->placeholder('—'),
                        ]),
                ]),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        $query = parent::getEloquentQuery()->with(self::RELATIONS)->visibleTo($user);

        if ($user->can(OutletRequestAuthority::DECIDE) || $user->can(OutletRequestAuthority::MONITOR)) {
            return $query;
        }

        $decidesNoo = collect([ApprovalRouteResolver::CONFIRM_PERMISSION, 'Approve:Register', OutletRequestAuthority::REJECT_NOO])
            ->contains(fn (string $permission): bool => $user->can($permission));

        return $query->where(fn (Builder $own) => $own
            ->where('outlet_requests.requested_by_id', $user->id)
            ->when($user->can(OutletRequestAuthority::DECIDE_ASSIGNED), fn (Builder $assigned) => $assigned
                ->orWhereHas('allSteps', fn (Builder $step) => $step->where(fn (Builder $mine) => $mine
                    ->where(fn (Builder $assigned) => $assigned->assignedTo($user))
                    ->orWhere('actor_id', $user->id))))
            ->when($decidesNoo, fn (Builder $noo) => $noo->orWhere('outlet_requests.type', OutletRequestType::Noo->value)));
    }

    public static function getNavigationBadge(): ?string
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return null;
        }

        $count = OutletRequest::query()->awaitingDecisionBy($user)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOutletRequests::route('/'),
            'view' => ViewOutletRequest::route('/{record}'),
        ];
    }

    public static function isStuck(OutletRequest $record): bool
    {
        return $record->status === OutletRequestStatus::Pending
            && ! app(OutletRequestAuthority::class)->hasEligibleDecider($record);
    }

    public static function isAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->role?->hasFullAccess();
    }

    private static function seesTarget(OutletRequest $record): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(OutletRequestAuthority::class)->canSeeTarget($user, $record);
    }

    private static function subject(OutletRequest $record): string
    {
        if (! self::seesTarget($record)) {
            return $record->register?->nama_outlet ?? '—';
        }

        return trim(($record->subjectCode() ? $record->subjectCode().' — ' : '').($record->subjectName() ?? '—'));
    }
}
