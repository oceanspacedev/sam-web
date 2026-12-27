<?php

namespace App\Filament\Resources\OutletRequests;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Filament\Infolists\Components\StorageImageEntry;
use App\Filament\Resources\OutletRequests\Pages\ListOutletRequests;
use App\Filament\Resources\OutletRequests\Pages\ViewOutletRequest;
use App\Filament\Resources\Outlets\OutletResource;
use App\Filament\Resources\Registers\RegisterResource;
use App\Filament\Resources\Visits\VisitResource;
use App\Models\ApprovalRequestStep;
use App\Models\OutletRequest;
use App\Models\OutletRequestEvent;
use App\Models\User;
use App\Models\Visit;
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
                    TextEntry::make('stuck_step')->label('Tahap')->state(fn (OutletRequest $record): ?string => $record->activeStep()?->roleLabel()),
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
                        ->url(fn (OutletRequest $record): ?string => self::seesTarget($record) && $record->outlet?->isVisibleTo(Auth::user())
                            ? OutletResource::getUrl('view', ['record' => $record->outlet_id])
                            : null),
                    TextEntry::make('detail.name')->label('Toko / Cabang')
                        ->helperText(fn (OutletRequest $record): ?string => $record->hasMovedSinceReported()
                            ? 'Alamat atau GPS toko ini berubah sesudah dilaporkan. Visit dicatat di tempat lama: '.($record->before['detail']['alamat_outlet'] ?? '-')
                            : null)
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
                    TextEntry::make('result.visit_id')->label('Visit yang tercatat')
                        ->formatStateUsing(fn (int $state): string => Visit::query()->whereKey($state)->exists() ? 'Buka visit #'.$state : 'Visit #'.$state.' sudah dihapus')
                        ->url(fn (int $state): ?string => VisitResource::canViewAny() && Visit::query()->whereKey($state)->exists() ? VisitResource::getUrl('view', ['record' => $state]) : null)
                        ->visible(fn (OutletRequest $record): bool => isset($record->result['visit_id'])),
                    TextEntry::make('reason')->label('Alasan pengaju')->placeholder('—')->columnSpanFull(),
                ]),
            Section::make(fn (OutletRequest $record): string => match ($record->type) {
                OutletRequestType::ManualVisit => 'Kunjungan yang dilaporkan',
                OutletRequestType::ResetDetail => 'Data yang dikosongkan',
                default => 'Data lama dan usulan',
            })
                ->description(fn (OutletRequest $record): ?string => match ($record->type) {
                    OutletRequestType::ManualVisit => 'Setelah disetujui, kunjungan ini tercatat sebagai visit sales dengan tanda manual.',
                    OutletRequestType::ResetDetail => 'Alamat, lokasi, foto, dan video dikosongkan supaya sales bisa mengisi ulang. Nilai lama tersimpan di arsip outlet.',
                    default => null,
                })
                ->schema([
                    TextEntry::make('out_of_scope')
                        ->hiddenLabel()
                        ->state('Data pelanggan yang dicocokkan berada di luar akses Anda.')
                        ->visible(fn (OutletRequest $record): bool => ! self::seesTarget($record)),
                    RepeatableEntry::make('comparison')
                        ->label('Perbandingan')
                        ->hiddenLabel()
                        ->state(fn (OutletRequest $record): array => OutletRequestComparison::rows($record))
                        ->visible(fn (OutletRequest $record): bool => self::seesTarget($record))
                        ->table([
                            TableColumn::make('Bidang'),
                            TableColumn::make('Sebelum'),
                            TableColumn::make('Usulan'),
                        ])
                        ->schema([
                            TextEntry::make('field')->label('Bidang'),
                            TextEntry::make('before')->label('Sebelum'),
                            TextEntry::make('after')->label('Usulan')->color(fn (Get $get): ?string => $get('changed') ? 'warning' : null),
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
                    Grid::make(4)->schema(collect($record->evidence)->map(fn (string $path, int $index): TextEntry|StorageImageEntry => str_ends_with(strtolower($path), '.pdf')
                        ? TextEntry::make('evidence_'.$index)->label('Bukti '.($index + 1))->state('Buka PDF')->url(StorageDisk::url($path), true)
                        : StorageImageEntry::make('evidence_'.$index)->label('Bukti '.($index + 1))->state($path))->all()),
                ]),
            Section::make('Tahap persetujuan')
                ->schema([
                    RepeatableEntry::make('steps')
                        ->label('Tahap persetujuan')
                        ->hiddenLabel()
                        ->state(fn (OutletRequest $record): array => $record->currentSteps()->map(fn (ApprovalRequestStep $step): array => [
                            'position' => $step->position,
                            'role' => $step->roleLabel(),
                            'status' => $step->status->label(),
                            'actor' => $step->actor_name,
                            'decided_at' => $step->decided_at?->translatedFormat('d M Y H:i'),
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
                            TextEntry::make('position')->label('Tahap'),
                            TextEntry::make('role')->label('Pemeriksa'),
                            TextEntry::make('status')->label('Status'),
                            TextEntry::make('actor')->label('Oleh')->placeholder('—'),
                            TextEntry::make('decided_at')->label('Waktu')->placeholder('—'),
                            TextEntry::make('reason')->label('Catatan')->placeholder('—'),
                        ]),
                ]),
            Section::make('Riwayat')
                ->collapsible()
                ->schema([
                    RepeatableEntry::make('history')
                        ->label('Riwayat')
                        ->hiddenLabel()
                        ->state(fn (OutletRequest $record): array => $record->events->map(fn (OutletRequestEvent $event): array => [
                            'at' => $event->created_at?->translatedFormat('d M Y H:i'),
                            'event' => $event->label(),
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
                            TextEntry::make('at')->label('Waktu'),
                            TextEntry::make('event')->label('Peristiwa'),
                            TextEntry::make('status')->label('Status')->placeholder('—'),
                            TextEntry::make('actor')->label('Oleh')->placeholder('—'),
                            TextEntry::make('reason')->label('Alasan')->placeholder('—'),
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
            ->ownOrLedBy($user)
            ->when($user->can(OutletRequestAuthority::DECIDE_ASSIGNED), fn (Builder $assigned) => $assigned
                ->orWhereHas('allSteps', fn (Builder $step) => $step->where(fn (Builder $mine) => $mine
                    ->where(fn (Builder $assigned) => $assigned->assignedTo($user))
                    ->orWhere('actor_id', $user->id))))
            ->when($decidesNoo, fn (Builder $noo) => $noo->orWhere('outlet_requests.type', OutletRequestType::Noo->value))
            ->when($user->can(ApprovalRouteResolver::RESET_PERMISSION), fn (Builder $reset) => $reset->orWhere('outlet_requests.type', OutletRequestType::ResetDetail->value)));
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
