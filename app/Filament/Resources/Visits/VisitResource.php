<?php

namespace App\Filament\Resources\Visits;

use App\Filament\Infolists\Components\StorageImageEntry;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Filament\Resources\Outlets\OutletResource;
use App\Filament\Resources\Visits\Pages\CreateVisit;
use App\Filament\Resources\Visits\Pages\EditVisit;
use App\Filament\Resources\Visits\Pages\ListVisits;
use App\Filament\Resources\Visits\Pages\ViewVisit;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\Register;
use App\Models\User;
use App\Models\Visit;
use App\Services\FilenameGeneratorService;
use App\Services\SystemSettingResolver;
use App\Services\VisitPoints;
use App\Support\FilamentMorphVisitableSearch;
use App\Support\FilamentOrganizationalScope;
use App\Support\FilamentTableEagerLoad;
use App\Support\PlanVisitMatcher;
use App\Support\ScopedUserSelectOptions;
use App\Support\StorageDisk;
use App\Support\VisitTargetSelectOptions;
use Carbon\Carbon;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class VisitResource extends Resource
{
    protected static ?string $model = Visit::class;

    protected static string|\BackedEnum|null $navigationIcon = 'untitledui-camera-02';

    protected static ?int $navigationSort = 3;

    /**
     * PLANNED needs an unrealized plan for the user, target and period; the
     * form only filters the options, so the server checks it too.
     *
     * @param  array<string, mixed>  $data
     */
    public static function assertPlannedIsBackedByPlan(array $data, ?Visit $record = null): void
    {
        if (strtoupper((string) ($data['tipe_visit'] ?? '')) !== 'PLANNED') {
            return;
        }

        $userId = (int) ($data['user_id'] ?? $record?->user_id);
        $type = (string) ($data['visitable_type'] ?? $record?->visitable_type);
        $targetId = (int) ($data['visitable_id'] ?? $record?->visitable_id);
        $date = $data['tanggal_visit'] ?? $record?->tanggal_visit;

        if (! $userId || $type === '' || ! $targetId || ! $date) {
            return;
        }

        // Editing other fields of a visit that already is PLANNED (including
        // legacy ones without a plan link) is not a new PLANNED claim.
        if ($record
            && strtoupper((string) $record->tipe_visit) === 'PLANNED'
            && (int) $record->user_id === $userId
            && (string) $record->visitable_type === $type
            && (int) $record->visitable_id === $targetId
            && Carbon::parse($record->tanggal_visit)->isSameDay(Carbon::parse($date))) {
            return;
        }

        if (PlanVisitMatcher::shouldMarkPlanned($userId, $type, $targetId, $date, $record?->id)) {
            return;
        }

        throw ValidationException::withMessages([
            'data.tipe_visit' => 'Tidak ada plan visit yang belum terealisasi untuk user, target, dan periode ini. Pilih EXTRACALL.',
        ]);
    }

    /** A customer counts once a day per sales. An edit that keeps sales, customer and day is left alone: old data has doubles. */
    public static function assertOncePerDay(array $data, ?Visit $record = null): void
    {
        $visit = ($record?->replicate() ?? new Visit)
            ->forceFill(Arr::only($data, ['tanggal_visit', 'user_id', 'visitable_type', 'visitable_id']))
            ->forceFill(['id' => $record?->id]);
        $isMoved = ! $record
            || ! $visit->tanggal_visit->isSameDay($record->tanggal_visit)
            || collect(['user_id', 'visitable_type', 'visitable_id'])->contains(fn (string $key): bool => (string) $visit->{$key} !== (string) $record->{$key});

        if ($isMoved && $visit->hasTwin()) {
            throw ValidationException::withMessages(['data.tanggal_visit' => 'Sales ini sudah punya visit ke outlet yang sama di tanggal itu.']);
        }
    }

    /**
     * A new or changed target is checked on the server: a register only while
     * it is an open prospect its settings allow visiting.
     *
     * @param  array<string, mixed>  $data
     */
    public static function assertTargetAvailable(array $data, ?Visit $record = null): void
    {
        $type = (string) ($data['visitable_type'] ?? $record?->visitable_type);
        $targetId = (int) ($data['visitable_id'] ?? $record?->visitable_id);

        if ($type !== Register::class || ($record && $record->visitable_type === $type && (int) $record->visitable_id === $targetId)) {
            return;
        }

        $register = Register::query()->find($targetId);
        $refusal = match (true) {
            $register === null => 'Register tidak ditemukan.',
            ! app(SystemSettingResolver::class)->allowsRegisterVisitForModel($register) => 'Setting sistem tidak mengizinkan visit ke LEAD/NOO untuk target ini.',
            default => $register->prospectRefusal(),
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages(['data.visitable_id' => $refusal]);
        }
    }

    /**
     * The point a new or re-targeted outlet visit was made at: chosen on the
     * form, never guessed, and checked here (of the outlet, active, visitable
     * by the sales and visible to the admin). Its snapshot is saved with it.
     * An edit that keeps the target and point keeps the recorded snapshot; a
     * new sales must still cover that point.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function placeVisit(array $data, ?Visit $record = null): array
    {
        $type = (string) ($data['visitable_type'] ?? $record?->visitable_type);
        $targetId = (int) ($data['visitable_id'] ?? $record?->visitable_id);
        $sales = User::query()->with('role')->find($data['user_id'] ?? $record?->user_id);
        $pointId = filled($data['outlet_detail_id'] ?? null) ? (int) $data['outlet_detail_id'] : null;
        $sameTarget = $record && $record->visitable_type === $type && (int) $record->visitable_id === $targetId;
        unset($data['outlet_detail_id']);

        if ($type !== Outlet::class) {
            return $sameTarget ? $data : [...$data, 'outlet_detail_id' => null, 'outlet_detail_snapshot' => null, 'outlet_request_id' => null];
        }

        if ($sameTarget && ($pointId === null || $pointId === (int) $record->outlet_detail_id)) {
            if ($record->outlet_detail_id && (int) $record->user_id !== (int) $sales?->id
                && ! ($sales && OutletDetail::query()->whereKey($record->outlet_detail_id)->visibleTo($sales)->exists())) {
                throw ValidationException::withMessages(['data.user_id' => 'Toko atau cabang kunjungan ini di luar wilayah sales yang dipilih.']);
            }

            return $data;
        }

        $outlet = Outlet::query()->find($targetId);
        $point = $pointId && $outlet && $sales
            ? app(VisitPoints::class)->assignable($sales, Auth::user(), $outlet)->firstWhere('id', $pointId)
            : null;

        if (! $point) {
            throw ValidationException::withMessages(['data.outlet_detail_id' => $pointId
                ? 'Cabang tidak aktif, bukan bagian outlet ini, atau di luar wilayah sales maupun wilayah Anda.'
                : 'Pilih toko atau cabang yang dikunjungi.']);
        }

        return [
            ...$data,
            'outlet_detail_id' => $point->id,
            'outlet_detail_snapshot' => $point->snapshot(),
            'outlet_request_id' => $point->undecidedSource()?->id,
        ];
    }

    /**
     * Points the form offers for an outlet visit, plus the point the visit
     * already records (by its recorded name) so an edit can keep it.
     *
     * @return array<int, string>
     */
    public static function pointOptions(mixed $userId, mixed $outletId, ?Visit $record = null): array
    {
        $sales = $userId ? User::query()->with('role')->find($userId) : null;
        $outlet = $outletId ? Outlet::query()->find($outletId) : null;
        $options = $sales && $outlet && Auth::user()
            ? app(VisitPoints::class)->assignable($sales, Auth::user(), $outlet)
                ->mapWithKeys(fn (OutletDetail $point): array => [$point->id => $point->name.($point->alamat_outlet ? ' — '.$point->alamat_outlet : '')])
                ->all()
            : [];

        if ($record?->outlet_detail_id && (int) $record->visitable_id === (int) $outletId && $record->isOutletVisit()) {
            $options[$record->outlet_detail_id] ??= ($record->snapshotFor(Auth::user())['name'] ?? 'Cabang #'.$record->outlet_detail_id).' (tercatat)';
        }

        return $options;
    }

    private static function clearTarget(callable $set): void
    {
        $set('visitable_id', null);
        $set('outlet_detail_id', null);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Group::make()
                    ->schema([
                        Section::make('Visit Information')
                            ->schema([
                                DateTimePicker::make('tanggal_visit')
                                    ->default(Carbon::parse(now())->startOfDay())
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function (callable $set, callable $get, string $context) {
                                        if ($context !== 'edit' || $get('tipe_visit') !== 'EXTRACALL') {
                                            self::clearTarget($set);
                                        }
                                    })
                                    ->label('Tanggal Visit'),
                                ToggleButtons::make('tipe_visit')
                                    ->label('Tipe Visit')
                                    ->required()
                                    ->inline()
                                    ->options([
                                        'PLANNED' => 'PLANNED',
                                        'EXTRACALL' => 'EXTRACALL',
                                    ])
                                    ->icons([
                                        'PLANNED' => 'heroicon-o-calendar',
                                        'EXTRACALL' => 'heroicon-o-bolt',
                                    ])
                                    ->colors([
                                        'PLANNED' => 'primary',
                                        'EXTRACALL' => 'info',
                                    ])
                                    ->default('EXTRACALL')
                                    ->live()
                                    ->afterStateUpdated(fn (callable $set) => self::clearTarget($set)),
                                Placeholder::make('jadwal')
                                    ->label('Jadwal')
                                    ->content(fn (?Visit $record): string => $record?->loadMissing('realizedPlanVisit')->plannedScheduleLabel() ?? '-')
                                    ->visible(fn (string $context): bool => $context === 'edit'),
                                Select::make('user_id')
                                    ->searchable()
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(fn (callable $set) => self::clearTarget($set))
                                    ->label('Pilih User')
                                    ->placeholder('Cari User berdasarkan nama lengkap')
                                    ->options(fn (): array => ScopedUserSelectOptions::search(Auth::user(), ''))
                                    ->getSearchResultsUsing(fn (string $search): array => ScopedUserSelectOptions::search(Auth::user(), $search))
                                    ->getOptionLabelUsing(fn ($value): ?string => ScopedUserSelectOptions::label($value)),
                                // Polymorphic visit target selector
                                Select::make('visitable_type')
                                    ->label('Tipe Target')
                                    ->options(function () {
                                        $options = [
                                            Outlet::class => 'Outlet',
                                        ];

                                        // Show register target only when system setting enables register visit.
                                        $allowsRegisterVisit = app(SystemSettingResolver::class)->hasAnyAllowRegisterVisit();

                                        if ($allowsRegisterVisit) {
                                            $options[Register::class] = 'Register (LEAD/NOO)';
                                        }

                                        return $options;
                                    })
                                    ->required()
                                    ->live()
                                    ->default(Outlet::class)
                                    ->afterStateUpdated(fn (callable $set) => self::clearTarget($set)),
                                Select::make('visitable_id')
                                    ->label('Target')
                                    ->required()
                                    ->searchable()
                                    ->disabled(fn (callable $get): bool => ! $get('user_id'))
                                    ->placeholder(fn (callable $get) => ! $get('user_id')
                                        ? 'Pilih user terlebih dahulu'
                                        : ($get('tipe_visit') === 'PLANNED'
                                            ? 'Pilih target dari Plan Visit'
                                            : 'Cari target berdasarkan nama/kode'))
                                    ->helperText(fn (callable $get) => $get('tipe_visit') === 'PLANNED' && $get('user_id')
                                        ? 'Hanya menampilkan target yang ada di Plan Visit untuk user dan tanggal yang dipilih'
                                        : ($get('tipe_visit') === 'EXTRACALL' && $get('user_id')
                                            ? 'Hanya menampilkan target sesuai scope user yang dipilih'
                                            : null))
                                    ->getSearchResultsUsing(function (string $search, callable $get, ?Visit $record) {
                                        $type = (string) $get('visitable_type');
                                        $tipeVisit = (string) $get('tipe_visit');
                                        $selectedUserId = $get('user_id');
                                        $selectedUser = $selectedUserId
                                            ? User::query()->select(['id', 'role_id'])->with('role')->find($selectedUserId)
                                            : null;
                                        if (! $selectedUser) {
                                            return [];
                                        }

                                        $resolver = app(SystemSettingResolver::class);
                                        $plannedIds = null;

                                        if ($tipeVisit === 'PLANNED') {
                                            $plannedIds = VisitTargetSelectOptions::plannedVisitableIdsForDate(
                                                $selectedUser->id,
                                                $type,
                                                $get('tanggal_visit'),
                                                $record?->id,
                                            );

                                            if ($plannedIds === []) {
                                                return [];
                                            }
                                        }

                                        if ($type === Outlet::class) {
                                            return VisitTargetSelectOptions::searchOutlets(
                                                $search,
                                                $selectedUser,
                                                50,
                                                $plannedIds
                                            );
                                        }

                                        if ($type !== Register::class) {
                                            return [];
                                        }

                                        return VisitTargetSelectOptions::searchRegisters(
                                            $search,
                                            $selectedUser,
                                            $resolver,
                                            50,
                                            $plannedIds
                                        );
                                    })
                                    ->options(function (callable $get, ?Visit $record) {
                                        $type = (string) $get('visitable_type');
                                        $id = $get('visitable_id');
                                        $tipeVisit = (string) $get('tipe_visit');
                                        $selectedUserId = $get('user_id');
                                        $selectedUser = $selectedUserId
                                            ? User::query()->select(['id', 'role_id'])->with('role')->find($selectedUserId)
                                            : null;

                                        $options = [];

                                        if ($selectedUser) {
                                            $plannedIds = null;

                                            if ($tipeVisit === 'PLANNED') {
                                                $plannedIds = VisitTargetSelectOptions::plannedVisitableIdsForDate(
                                                    $selectedUser->id,
                                                    $type,
                                                    $get('tanggal_visit'),
                                                    $record?->id,
                                                );
                                            }

                                            if ($plannedIds !== []) {
                                                if ($type === Outlet::class) {
                                                    $options = VisitTargetSelectOptions::searchOutlets('', $selectedUser, 50, $plannedIds);
                                                } elseif ($type === Register::class) {
                                                    $options = VisitTargetSelectOptions::searchRegisters('', $selectedUser, app(SystemSettingResolver::class), 50, $plannedIds);
                                                }
                                            }
                                        }

                                        if ($id && $type !== '' && ! array_key_exists($id, $options)) {
                                            $label = VisitTargetSelectOptions::label($type, $id);

                                            if ($label) {
                                                $options[$id] = $label;
                                            }
                                        }

                                        return $options;
                                    })
                                    ->live()
                                    ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                        $set('outlet_detail_id', null);
                                        $set('latlong_in', null);

                                        if ($state && $get('visitable_type') === Register::class) {
                                            $set('latlong_in', Register::find($state)?->latlong);
                                        } elseif ($state && $get('visitable_type') === Outlet::class) {
                                            $options = self::pointOptions($get('user_id'), $state);

                                            if (count($options) === 1) {
                                                $set('outlet_detail_id', array_key_first($options));
                                                $set('latlong_in', OutletDetail::find(array_key_first($options))?->latlong);
                                            }
                                        }
                                    }),
                                Select::make('outlet_detail_id')
                                    ->label('Toko / Cabang')
                                    ->helperText('Toko dan cabang aktif yang dapat dikunjungi sales dan ada di wilayah Anda.')
                                    ->visible(fn (callable $get): bool => $get('visitable_type') === Outlet::class && filled($get('visitable_id')))
                                    ->required(fn (callable $get, ?Visit $record): bool => ! $record
                                        || $record->visitable_type !== $get('visitable_type')
                                        || (int) $record->visitable_id !== (int) $get('visitable_id'))
                                    ->options(fn (callable $get, ?Visit $record): array => self::pointOptions($get('user_id'), $get('visitable_id'), $record))
                                    ->live()
                                    ->afterStateUpdated(fn ($state, callable $set) => $set('latlong_in', $state ? OutletDetail::find($state)?->latlong : null)),
                            ])
                            ->columns(2),
                        Section::make('Location & Timing')
                            ->schema([
                                TextInput::make('latlong_in')
                                    ->maxLength(255)
                                    ->label('LatLong In')
                                    ->placeholder('Latitude and Longitude at the start'),
                                TextInput::make('latlong_out')
                                    ->maxLength(255)
                                    ->label('LatLong Out')
                                    ->placeholder('Latitude and Longitude at the end')
                                    ->visible(fn (string $context): bool => $context === 'edit'),
                                DateTimePicker::make('check_in_time')
                                    ->label('Check-in Time')
                                    ->default(now()),
                                DateTimePicker::make('check_out_time')
                                    ->label('Check-out Time')
                                    ->default(now())
                                    ->visible(fn (string $context): bool => $context === 'edit'),
                            ])
                            ->columns(2),
                    ])
                    ->columnSpan(['lg' => 2]),
                Group::make()
                    ->schema([
                        Section::make('Files')
                            ->schema([
                                FileUpload::make('picture_visit_in')
                                    ->image()
                                    ->columnSpanFull()
                                    ->required()
                                    ->disk(StorageDisk::default())
                                    ->fetchFileInformation(false)
                                    ->label('Picture at Start of Visit')
                                    ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                        /** @var int|string|null $userId */
                                        $userId = Auth::id() ?? $get('user_id');
                                        $filenameGenerator = new FilenameGeneratorService;

                                        return $filenameGenerator->generate($file, 'visit-in', $userId);
                                        // Output: vi241204123-a1b2c3-550e8400-e29b-41d4-a716-446655440000.jpg
                                    }),
                                FileUpload::make('picture_visit_out')
                                    ->image()
                                    ->columnSpanFull()
                                    // ->required()
                                    ->disk(StorageDisk::default())
                                    ->fetchFileInformation(false)
                                    ->label('Picture at End of Visit')
                                    ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                        /** @var int|string|null $userId */
                                        $userId = Auth::id() ?? $get('user_id');
                                        $filenameGenerator = new FilenameGeneratorService;

                                        return $filenameGenerator->generate($file, 'visit-out', $userId);
                                        // Output: vo241204123-a1b2c3-550e8400-e29b-41d4-a716-446655440000.jpg
                                    })
                                    ->visible(fn (string $context): bool => $context === 'edit'),
                            ]),
                        Section::make('Transaction Information')
                            ->schema([
                                ToggleButtons::make('transaksi')
                                    ->label('Transaksi')
                                    ->required()
                                    ->inline()
                                    ->options([
                                        'YES' => 'YES',
                                        'NO' => 'NO',
                                    ])
                                    ->icons([
                                        'YES' => 'heroicon-o-check-circle',
                                        'NO' => 'heroicon-o-x-circle',
                                    ])
                                    ->colors([
                                        'YES' => 'success',
                                        'NO' => 'danger',
                                    ])
                                    ->default('NO'),
                                Textarea::make('laporan_visit')
                                    ->columnSpanFull()
                                    ->label('Laporan Visit'),
                            ])
                            ->visible(fn (string $context): bool => $context === 'edit'),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(3);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(12)
                    ->schema([
                        Group::make([
                            Section::make('Visit Information')
                                ->schema([
                                    TextEntry::make('tanggal_visit')
                                        ->label('Tanggal Visit')
                                        ->date('d M Y'),
                                    TextEntry::make('tipe_visit')
                                        ->label('Tipe Visit')
                                        ->badge()
                                        ->color(fn (string $state): string => match ($state) {
                                            'PLANNED' => 'primary',
                                            'EXTRACALL' => 'info',
                                            default => 'gray',
                                        }),
                                    TextEntry::make('realizedPlanVisit.schedule_scope')
                                        ->label('Jadwal')
                                        ->badge()
                                        ->placeholder('-')
                                        ->formatStateUsing(fn (?string $state): string => $state ? ucfirst($state) : '-')
                                        ->color(fn (?string $state): string => match ($state) {
                                            'daily' => 'success',
                                            'weekly' => 'info',
                                            default => 'gray',
                                        }),
                                    TextEntry::make('user.nama_lengkap')
                                        ->label('User'),
                                    TextEntry::make('visitable.nama_outlet')
                                        ->label('Target')
                                        ->badge()
                                        ->color(fn ($record) => $record->isOutletVisit() ? 'primary' : 'warning')
                                        ->formatStateUsing(fn ($state, $record) => $state ?? '-')
                                        ->tooltip(fn ($record) => $record->isOutletVisit() ? 'Outlet' : 'Register'),
                                ])
                                ->columns(2),
                            Section::make('Toko yang Dikunjungi')
                                ->visible(fn (Visit $record): bool => $record->isOutletVisit())
                                ->description(fn (Visit $record): ?string => $record->outlet_detail_snapshot === null
                                    ? 'Kunjungan ini tercatat sebelum data toko disimpan per kunjungan.'
                                    : 'Data toko saat kunjungan, bukan data outlet saat ini.')
                                ->schema([
                                    TextEntry::make('visited_point')->label('Toko / Cabang')->state(self::visited('name'))->placeholder('-'),
                                    TextEntry::make('approval_note')
                                        ->label('Catatan persetujuan')
                                        ->state(fn (Visit $record): ?string => $record->approvalNote())
                                        ->color('warning')
                                        ->url(fn (Visit $record): ?string => $record->manual_request_id ? OutletRequestResource::getUrl('view', ['record' => $record->manual_request_id]) : null)
                                        ->visible(fn (Visit $record): bool => $record->approvalNote() !== null),
                                    TextEntry::make('visited_distric')->label('Distrik')->state(self::visited('distric'))->placeholder('-'),
                                    TextEntry::make('visited_alamat')->label('Alamat')->state(self::visited('alamat_outlet'))->placeholder('-')->columnSpanFull(),
                                    TextEntry::make('visited_latlong')
                                        ->label('Lokasi Toko')
                                        ->state(self::visited('latlong'))
                                        ->url(fn (?string $state): ?string => $state ? "https://www.google.com/maps/place/{$state}" : null, shouldOpenInNewTab: true)
                                        ->color('primary')
                                        ->placeholder('-'),
                                    TextEntry::make('visited_radius')->label('Radius')->state(self::visited('radius'))->formatStateUsing(OutletResource::radiusText(...))->placeholder('-'),
                                    TextEntry::make('visited_region')->label('Region')->state(self::visited('region.name'))->placeholder('-'),
                                    TextEntry::make('visited_cluster')->label('Cluster')->state(self::visited('cluster.name'))->placeholder('-'),
                                ])
                                ->columns(2),
                            Section::make('Location & Timing')
                                ->schema([
                                    TextEntry::make('latlong_in')
                                        ->label('Lokasi Check-In')
                                        ->url(fn ($state) => $state ? "https://www.google.com/maps/place/{$state}" : null, shouldOpenInNewTab: true)
                                        ->color('primary'),
                                    TextEntry::make('latlong_out')
                                        ->label('Lokasi Check-Out')
                                        ->url(fn ($state) => $state ? "https://www.google.com/maps/place/{$state}" : null, shouldOpenInNewTab: true)
                                        ->color('primary'),
                                    TextEntry::make('check_in_time')
                                        ->label('Check-in Time')
                                        ->time(),
                                    TextEntry::make('check_out_time')
                                        ->label('Check-out Time')
                                        ->time(),
                                ])
                                ->columns(2),
                        ])
                            ->columnSpan(['lg' => 8]),
                        Group::make([
                            Section::make('Files')
                                ->schema([
                                    StorageImageEntry::make('picture_visit_in')
                                        ->label('Picture at Start of Visit')
                                        ->columnSpanFull(),
                                    StorageImageEntry::make('picture_visit_out')
                                        ->label('Picture at End of Visit')
                                        ->columnSpanFull(),
                                ]),
                            Section::make('Transaction Information')
                                ->schema([
                                    TextEntry::make('transaksi')
                                        ->label('Transaksi')
                                        ->badge()
                                        ->color(fn (string $state): string => match ($state) {
                                            'YES' => 'success',
                                            'NO' => 'danger',
                                            default => 'gray',
                                        }),
                                    TextEntry::make('laporan_visit')
                                        ->label('Laporan Visit')
                                        ->columnSpanFull(),
                                ]),
                        ])
                            ->columnSpan(['lg' => 4]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function visited(string $path): Closure
    {
        return fn (Visit $record): mixed => data_get($record->snapshotFor(Auth::user()), $path);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tanggal_visit')
                    ->label('Tanggal Visit')
                    ->date('d M Y'),
                TextColumn::make('user.nama_lengkap')
                    ->label('Nama')
                    ->searchable(),
                TextColumn::make('visitable_type')
                    ->label('Jenis Target')
                    ->badge()
                    ->formatStateUsing(function (?string $state): string {
                        $normalized = strtolower((string) $state);

                        return str_contains($normalized, 'register') ? 'REGISTER' : 'OUTLET';
                    })
                    ->color(fn ($record): string => $record->isRegisterVisit() ? 'warning' : 'success'),
                TextColumn::make('visitable.nama_outlet')
                    ->label('Target')
                    ->formatStateUsing(fn ($state) => $state ?? '-')
                    ->description(fn (Visit $record): ?string => $record->approvalNote())
                    ->searchable(),
                TextColumn::make('tipe_visit')
                    ->label('Tipe Visit')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'PLANNED' => 'primary',
                        'EXTRACALL' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('realizedPlanVisit.schedule_scope')
                    ->label('Jadwal')
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (?string $state): string => $state ? ucfirst($state) : '-')
                    ->color(fn (?string $state): string => match ($state) {
                        'daily' => 'success',
                        'weekly' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('latlong_in')
                    ->label('Lokasi Check-In')
                    ->color('primary')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString($state ? 'LOKASI' : '-'))
                    ->url(fn (?string $state): ?string => filled($state) ? 'https://www.google.com/maps/place/'.$state : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latlong_out')
                    ->label('Lokasi Check-Out')
                    ->color('primary')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString($state ? 'LOKASI' : '-'))
                    ->url(fn (?string $state): ?string => filled($state) ? 'https://www.google.com/maps/place/'.$state : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('check_in_time')
                    ->label('Jam Check-In')
                    ->time()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('check_out_time')
                    ->label('Jam Check-Out')
                    ->time()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('picture_visit_in')
                    ->label('Foto Check-In')
                    ->color('primary')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString($state ? 'FOTO' : '-'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('picture_visit_out')
                    ->label('Foto Check-Out')
                    ->color('primary')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString($state ? 'FOTO' : '-'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('transaksi')
                    ->label('Transaksi')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'YES' => 'success',
                        'NO' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('durasi_visit')
                    ->label('Durasi Visit')
                    ->formatStateUsing(fn (?int $state): string => $state !== null ? $state.' menit' : '-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Tanggal Dibuat')
                    ->date('d M Y')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Terakhir Diperbarui')
                    ->date('d M Y')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->deferLoading()
            ->searchUsing(function (Builder $query, string $search): void {
                FilamentMorphVisitableSearch::apply($query, $search);
            })
            ->filters([
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('tanggal_visit_from')
                            ->label('Tanggal Visit Mulai'),
                        DatePicker::make('tanggal_visit_until')
                            ->label('Tanggal Visit Akhir'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['tanggal_visit_from'],
                                fn (Builder $query, $date): Builder => $query->whereDate('tanggal_visit', '>=', $date),
                            )
                            ->when(
                                $data['tanggal_visit_until'],
                                fn (Builder $query, $date): Builder => $query->whereDate('tanggal_visit', '<=', $date),
                            );
                    }),
                TernaryFilter::make('manual_request_id')
                    ->label('Cara dicatat')
                    ->nullable()
                    ->placeholder('Semua')
                    ->trueLabel('Visit Manual')
                    ->falseLabel('Lewat check-in'),
                TrashedFilter::make()
                    ->hidden(fn () => ! Gate::any(['RestoreAny:Visit', 'ForceDeleteAny:Visit'], Visit::class)),

            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorize('deleteAny'),
                    ForceDeleteBulkAction::make()
                        ->authorize('forceDeleteAny'),
                    RestoreBulkAction::make()
                        ->missingBulkProcessingFailureNotificationMessage(fn (int $failureCount): string => $failureCount.' visit tidak dipulihkan karena sales itu sudah punya visit lain ke outlet yang sama di hari itu.')
                        ->authorize('restoreAny'),
                ]),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        return parent::getEloquentQuery()
            ->tap(fn (Builder $query) => FilamentOrganizationalScope::applyViaUserForeignKey($query, $user))
            ->with([
                ...FilamentTableEagerLoad::visitableTarget(),
                'realizedPlanVisit',
                'outletRequest:id,type,status',
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVisits::route('/'),
            'create' => CreateVisit::route('/create'),
            'view' => ViewVisit::route('/{record}'),
            'edit' => EditVisit::route('/{record}/edit'),
        ];
    }
}
