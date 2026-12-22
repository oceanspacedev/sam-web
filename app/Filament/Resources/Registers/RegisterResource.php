<?php

namespace App\Filament\Resources\Registers;

use App\Enums\OutletRequestStatus;
use App\Filament\Infolists\Components\StorageImageEntry;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use App\Filament\Resources\Registers\Pages\CreateRegister;
use App\Filament\Resources\Registers\Pages\EditRegister;
use App\Filament\Resources\Registers\Pages\ListRegisters;
use App\Filament\Resources\Registers\Pages\ViewRegister;
use App\Models\Outlet;
use App\Models\Register;
use App\Models\User;
use App\Services\FilenameGeneratorService;
use App\Services\SystemSettingResolver;
use App\Support\CustomAttributeEntries;
use App\Support\FilamentOrganizationalScope;
use App\Support\FilamentTableEagerLoad;
use App\Support\OrganizationalHierarchyOptions;
use App\Support\RegisterAttributeFormFields;
use App\Support\StorageDisk;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

class RegisterResource extends Resource
{
    protected static ?string $model = Register::class;

    protected static string|\BackedEnum|null $navigationIcon = 'untitledui-file-check-02';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(12)
                    ->schema([
                        Group::make([
                            Section::make('Data Outlet')
                                ->schema([
                                    TextInput::make('nama_outlet')
                                        ->required()
                                        ->maxLength(255)
                                        ->live()
                                        ->label('Nama Outlet'),
                                    TextInput::make('distric')
                                        ->required()
                                        ->maxLength(255)
                                        ->label('Distrik'),
                                    Textarea::make('alamat_outlet')
                                        ->required()
                                        ->columnSpanFull()
                                        ->label('Alamat Outlet'),
                                    TextInput::make('nama_pemilik_outlet')
                                        ->required()
                                        ->maxLength(255)
                                        ->label('Nama Pemilik Outlet'),
                                    TextInput::make('nomer_tlp_outlet')
                                        ->required()
                                        ->maxLength(255)
                                        ->label('Nomor Telepon Outlet'),
                                    TextInput::make('nomer_wakil_outlet')
                                        ->maxLength(255)
                                        ->label('Nomor Wakil Outlet'),
                                    TextInput::make('ktp_outlet')
                                        ->maxLength(255)
                                        ->label('KTP Pemilik Outlet')
                                        ->visible(fn (Get $get): bool => ! RegisterResource::isLead($get('type')))
                                        ->required(fn (Get $get): bool => ! RegisterResource::isLead($get('type'))),
                                    TextInput::make('latlong')
                                        ->required()
                                        ->maxLength(255)
                                        ->label('Koordinat Lat/Long'),
                                ])
                                ->columns(2),
                            Section::make('Dokumentasi')
                                ->schema([
                                    Grid::make([
                                        'default' => 1,
                                        'md' => 2,
                                    ])->schema([
                                        FileUpload::make('poto_shop_sign')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Tanda Toko')
                                            ->required(fn (Get $get): bool => ! RegisterResource::isLead($get('type')))
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'register-photo', $userId);
                                                // Output: rp241204123-a1b2c3-550e8400-e29b-41d4-a716-446655440000.jpg
                                            }),
                                        FileUpload::make('poto_depan')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Depan')
                                            ->required(fn (Get $get): bool => ! RegisterResource::isLead($get('type')))
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'register-photo', $userId);
                                            }),
                                        FileUpload::make('poto_kiri')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Kiri')
                                            ->required(fn (Get $get): bool => ! RegisterResource::isLead($get('type')))
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'register-photo', $userId);
                                            }),
                                        FileUpload::make('poto_kanan')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Kanan')
                                            ->required(fn (Get $get): bool => ! RegisterResource::isLead($get('type')))
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'register-photo', $userId);
                                            }),
                                        FileUpload::make('poto_ktp')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto KTP Pemilik')
                                            ->required(fn (Get $get): bool => ! RegisterResource::isLead($get('type')))
                                            ->visible(fn (Get $get): bool => ! RegisterResource::isLead($get('type')))
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'register-ktp', $userId);
                                            }),
                                        FileUpload::make('video')
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Video Toko')
                                            ->afterStateHydrated(function (Set $set, $state): void {
                                                if ($state === '-') {
                                                    $set('video', null);
                                                }
                                            })
                                            ->dehydrateStateUsing(function ($state) {
                                                if (blank($state) || $state === '-') {
                                                    return '-';
                                                }

                                                if (is_array($state)) {
                                                    $first = reset($state);

                                                    return filled($first) ? (string) $first : '-';
                                                }

                                                return $state;
                                            })
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'register-video', $userId);
                                            }),
                                    ]),
                                ]),
                            Section::make('Promotor dan Frontliner')
                                ->schema([
                                    TextInput::make('oppo')
                                        ->required()
                                        ->numeric()
                                        ->label('Oppo'),
                                    TextInput::make('vivo')
                                        ->required()
                                        ->numeric()
                                        ->label('Vivo'),
                                    TextInput::make('realme')
                                        ->required()
                                        ->numeric()
                                        ->label('Realme'),
                                    TextInput::make('samsung')
                                        ->required()
                                        ->numeric()
                                        ->label('Samsung'),
                                    TextInput::make('xiaomi')
                                        ->required()
                                        ->numeric()
                                        ->label('Xiaomi'),
                                    TextInput::make('fl')
                                        ->required()
                                        ->numeric()
                                        ->label('FL'),
                                ])
                                ->columns(2),
                            RegisterAttributeFormFields::section(),
                        ])
                            ->columnSpan(['default' => 12, 'xl' => 8]),
                        Group::make([
                            Section::make('Informasi Tambahan')
                                ->schema([
                                    ToggleButtons::make('type')
                                        ->label('Tipe')
                                        ->options([
                                            'LEAD' => 'LEAD',
                                            'NOO' => 'NOO',
                                        ])
                                        ->required()
                                        ->live()
                                        ->afterStateUpdated(fn (Get $get, Set $set, ?Register $record) => RegisterAttributeFormFields::normalizeState($get, $set, $record))
                                        ->inline()
                                        ->colors([
                                            'LEAD' => 'warning',
                                            'NOO' => 'success',
                                        ])
                                        ->default('NOO'),
                                    Select::make('created_by_id')
                                        ->label('Dibuat Oleh')
                                        ->searchable()
                                        ->required()
                                        ->relationship('createdBy', 'nama_lengkap')
                                        ->live()
                                        ->afterStateUpdated(function (Set $set, ?int $state): void {
                                            if (! $state) {
                                                $set('tm_id', null);

                                                return;
                                            }

                                            $creator = User::find($state);

                                            if (! $creator) {
                                                $set('tm_id', null);

                                                return;
                                            }

                                            $set('tm_id', optional($creator->tm)->id ?? $creator->id);
                                        }),
                                ])
                                ->columns(1),
                            Section::make('Struktur Organisasi')
                                ->schema([
                                    Grid::make(['default' => 1])
                                        ->schema([
                                            Select::make('badanusaha_id')
                                                ->label('Badan Usaha')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->placeholder('Pilih badan usaha')
                                                ->options(fn (): array => OrganizationalHierarchyOptions::badanUsaha(activeOnly: false))
                                                ->getSearchResultsUsing(fn (string $search): array => OrganizationalHierarchyOptions::searchBadanUsaha($search, activeOnly: false))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::badanUsahaLabel($value, activeOnly: false))
                                                ->afterStateUpdated(function ($state, callable $set) {
                                                    $set('divisi_id', null);
                                                    $set('region_id', null);
                                                    $set('cluster_id', null);
                                                })
                                                ->afterStateUpdated(fn (Get $get, Set $set, ?Register $record) => RegisterAttributeFormFields::normalizeState($get, $set, $record)),
                                            Select::make('divisi_id')
                                                ->label('Divisi')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->options(fn (callable $get): array => OrganizationalHierarchyOptions::division($get('badanusaha_id'), activeOnly: false))
                                                ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchDivision($search, $get('badanusaha_id'), activeOnly: false))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::divisionLabel($value))
                                                ->afterStateUpdated(function ($state, callable $set) {
                                                    $set('region_id', null);
                                                    $set('cluster_id', null);
                                                })
                                                ->afterStateUpdated(fn (Get $get, Set $set, ?Register $record) => RegisterAttributeFormFields::normalizeState($get, $set, $record)),
                                            Select::make('region_id')
                                                ->label('Region')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->options(fn (callable $get): array => OrganizationalHierarchyOptions::region($get('divisi_id'), activeOnly: false))
                                                ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchRegion($search, $get('divisi_id'), activeOnly: false))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::regionLabel($value))
                                                ->afterStateUpdated(function ($state, callable $set) {
                                                    $set('cluster_id', null);
                                                })
                                                ->afterStateUpdated(fn (Get $get, Set $set, ?Register $record) => RegisterAttributeFormFields::normalizeState($get, $set, $record)),
                                            Select::make('cluster_id')
                                                ->label('Cluster')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->options(fn (callable $get): array => OrganizationalHierarchyOptions::cluster($get('region_id'), activeOnly: false))
                                                ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchCluster($search, $get('region_id'), activeOnly: false))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::clusterLabel($value))
                                                ->afterStateUpdated(fn (Get $get, Set $set, ?Register $record) => RegisterAttributeFormFields::normalizeState($get, $set, $record)),
                                        ]),
                                ]),
                            Section::make('TM')
                                ->schema([
                                    Select::make('tm_id')
                                        ->label('Nama TM')
                                        ->required()
                                        ->searchable()
                                        ->options(fn (Get $get): array => self::getTmOptions('', $get('created_by_id'), $get('tm_id')))
                                        ->getSearchResultsUsing(fn (string $search, Get $get): array => self::getTmOptions($search, $get('created_by_id'), $get('tm_id')))
                                        ->getOptionLabelUsing(fn ($value): ?string => self::tmLabel($value))
                                        ->live(),
                                ]),
                        ])
                            ->columnSpan(['default' => 12, 'xl' => 4]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    protected static function isLead(?string $type): bool
    {
        return strtoupper((string) $type) === 'LEAD';
    }

    protected static function registerTypeColor(?string $type): string
    {
        return match (strtoupper((string) $type)) {
            'LEAD' => 'warning',
            'NOO' => 'success',
            default => 'gray',
        };
    }

    protected static function registerTypeLabel(?string $type): string
    {
        return match (strtoupper((string) $type)) {
            'LEAD' => 'LEAD',
            'NOO' => 'NOO',
            default => '-',
        };
    }

    protected static function getTmOptions(string $search, ?int $creatorId, ?int $currentTmId, int $limit = 50): array
    {
        $options = [];
        $keyword = trim($search);

        if ($creatorId) {
            $creator = User::find($creatorId);

            if ($creator) {
                $tm = $creator->tm;

                if ($tm) {
                    $options[$tm->id] = $tm->nama_lengkap;
                } else {
                    $options[$creator->id] = $creator->nama_lengkap;
                }
            }
        }

        $query = User::query()
            ->select(['id', 'nama_lengkap'])
            ->when($keyword !== '', fn (Builder $builder) => $builder->where('nama_lengkap', 'like', '%'.$keyword.'%'))
            ->orderBy('nama_lengkap')
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (User $user): array => [$user->id => $user->nama_lengkap])
            ->toArray();

        if ($currentTmId && ! array_key_exists($currentTmId, $options) && ! array_key_exists($currentTmId, $query)) {
            $currentTm = User::query()->select(['id', 'nama_lengkap'])->find($currentTmId);
            if ($currentTm) {
                $options[$currentTm->id] = $currentTm->nama_lengkap;
            }
        }

        return $options + $query;
    }

    protected static function tmLabel(int|string|null $id): ?string
    {
        if (! $id) {
            return null;
        }

        return User::query()->whereKey($id)->value('nama_lengkap');
    }

    /**
     * Native infolist entries for the register's custom attributes.
     *
     * @return array<int, Grid>
     */
    public static function customAttributeEntries(?Register $record): array
    {
        return CustomAttributeEntries::infolist($record?->presentedCustomAttributes() ?? []);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(12)
                    ->schema([
                        Group::make([
                            Section::make('Data Outlet')
                                ->schema([
                                    TextEntry::make('nama_outlet')
                                        ->label('Nama Outlet'),
                                    TextEntry::make('distric')
                                        ->label('Distrik'),
                                    TextEntry::make('alamat_outlet')
                                        ->label('Alamat Outlet')
                                        ->columnSpanFull(),
                                    TextEntry::make('nama_pemilik_outlet')
                                        ->label('Nama Pemilik Outlet'),
                                    TextEntry::make('nomer_tlp_outlet')
                                        ->label('Nomor Telepon Outlet'),
                                    TextEntry::make('nomer_wakil_outlet')
                                        ->label('Nomor Wakil Outlet'),
                                    TextEntry::make('ktp_outlet')
                                        ->label('KTP Pemilik Outlet'),
                                    TextEntry::make('latlong')
                                        ->label('Koordinat Lat/Long')
                                        ->url(fn ($state) => $state ? "https://www.google.com/maps/place/{$state}" : null, shouldOpenInNewTab: true)
                                        ->color('primary'),
                                ])
                                ->columns(2),
                            Section::make('Dokumentasi')
                                ->schema([
                                    Grid::make([
                                        'default' => 1,
                                        'md' => 2,
                                    ])->schema([
                                        StorageImageEntry::make('poto_shop_sign')
                                            ->label('Foto Tanda Toko'),
                                        StorageImageEntry::make('poto_depan')
                                            ->label('Foto Depan'),
                                        StorageImageEntry::make('poto_kiri')
                                            ->label('Foto Kiri'),
                                        StorageImageEntry::make('poto_kanan')
                                            ->label('Foto Kanan'),
                                        StorageImageEntry::make('poto_ktp')
                                            ->label('Foto KTP Pemilik'),
                                        TextEntry::make('video')
                                            ->label('Video Toko')
                                            ->formatStateUsing(fn ($state) => filled($state) && $state !== '-' ? new HtmlString('<a href="'.StorageDisk::url($state).'" target="_blank" class="text-primary-600 hover:underline">Lihat Video</a>') : '-')
                                            ->html(),
                                    ]),
                                ]),
                            Section::make('Promotor dan Frontliner')
                                ->schema([
                                    TextEntry::make('oppo')
                                        ->label('Oppo'),
                                    TextEntry::make('vivo')
                                        ->label('Vivo'),
                                    TextEntry::make('realme')
                                        ->label('Realme'),
                                    TextEntry::make('samsung')
                                        ->label('Samsung'),
                                    TextEntry::make('xiaomi')
                                        ->label('Xiaomi'),
                                    TextEntry::make('fl')
                                        ->label('FL'),
                                ])
                                ->columns(2),
                            Section::make('Atribut Tambahan')
                                ->visible(fn (Register $record): bool => filled($record->custom_attributes))
                                ->schema(fn (?Register $record): array => self::customAttributeEntries($record)),
                        ])
                            ->columnSpan(['default' => 12, 'xl' => 8]),
                        Group::make([
                            Section::make('Informasi Tambahan')
                                ->schema([
                                    TextEntry::make('createdBy.nama_lengkap')
                                        ->label('Dibuat Oleh'),
                                    TextEntry::make('created_at')
                                        ->label('Tanggal Dibuat')
                                        ->date('d M Y'),
                                    TextEntry::make('type')
                                        ->label('Tipe')
                                        ->badge()
                                        ->color(fn (?string $state): string => self::registerTypeColor($state))
                                        ->formatStateUsing(fn (?string $state): string => self::registerTypeLabel($state)),
                                    TextEntry::make('keterangan')
                                        ->label('Keterangan')
                                        ->placeholder('-'),
                                    TextEntry::make('status')
                                        ->label('Status')
                                        ->badge()
                                        ->color(fn (string $state): string => match ($state) {
                                            'APPROVED' => 'success',
                                            'REJECTED' => 'danger',
                                            'CONFIRMED' => 'info',
                                            default => 'gray',
                                        }),
                                    TextEntry::make('latestOutletRequest.status')
                                        ->label('Pengajuan NOO')
                                        ->badge()
                                        ->formatStateUsing(fn (OutletRequestStatus $state): string => $state->label())
                                        ->color(fn (OutletRequestStatus $state): string => $state->color())
                                        ->url(fn (Register $record): ?string => $record->latestOutletRequest
                                            ? OutletRequestResource::getUrl('view', ['record' => $record->latestOutletRequest])
                                            : null)
                                        ->placeholder('Belum ada'),
                                ]),
                            Section::make('Struktur Organisasi')
                                ->schema([
                                    TextEntry::make('badanusaha.name')
                                        ->label('Badan Usaha'),
                                    TextEntry::make('divisi.name')
                                        ->label('Divisi'),
                                    TextEntry::make('effective_register_radius')
                                        ->label('Radius Default')
                                        // Effective radius from System Settings (the old `divisionSetting` relation does not exist).
                                        ->state(fn (Register $record): int => app(SystemSettingResolver::class)->defaultRegisterRadiusForIds(
                                            $record->badanusaha_id ? (int) $record->badanusaha_id : null,
                                            $record->divisi_id ? (int) $record->divisi_id : null,
                                            $record->region_id ? (int) $record->region_id : null,
                                            $record->cluster_id ? (int) $record->cluster_id : null,
                                        ))
                                        ->formatStateUsing(fn ($state) => $state.' m')
                                        ->badge()
                                        ->color('primary'),
                                    TextEntry::make('region.name')
                                        ->label('Region'),
                                    TextEntry::make('cluster.name')
                                        ->label('Cluster'),
                                    TextEntry::make('tm.nama_lengkap')
                                        ->label('TM'),
                                ]),
                            Section::make('Outlet Hasil')
                                ->schema([
                                    TextEntry::make('outlet.kode_outlet')
                                        ->state(fn (Register $record) => $record->linkedOutlet()?->kode_outlet)
                                        ->label('Kode Outlet')
                                        ->placeholder('-'),
                                    TextEntry::make('outlet.nama_outlet')
                                        ->state(fn (Register $record) => $record->linkedOutlet()?->nama_outlet)
                                        ->label('Nama Outlet')
                                        ->placeholder('-'),
                                    TextEntry::make('outlet.status_outlet')
                                        ->state(fn (Register $record) => $record->linkedOutlet()?->status_outlet)
                                        ->label('Status Outlet')
                                        ->badge()
                                        ->color(fn (?string $state): string => match ($state) {
                                            'MAINTAIN' => 'success',
                                            'UNMAINTAIN' => 'warning',
                                            'UNPRODUCTIVE' => 'danger',
                                            default => 'gray',
                                        })
                                        ->placeholder('-'),
                                    TextEntry::make('outlet.deleted_at')
                                        ->state(fn (Register $record) => $record->linkedOutlet()?->deleted_at)
                                        ->label('Status Data')
                                        ->badge()
                                        ->color('danger')
                                        ->formatStateUsing(fn ($state) => $state ? 'Data Outlet Dihapus' : null)
                                        ->visible(fn ($record) => $record->linkedOutlet()?->deleted_at !== null),
                                    TextEntry::make('outlet.id')
                                        ->state(fn (Register $record) => $record->linkedOutlet()?->id)
                                        ->label('Lihat Outlet')
                                        ->formatStateUsing(fn ($state) => $state ? 'Buka Detail Outlet' : null)
                                        ->url(fn ($record) => $record->linkedOutlet() && Gate::allows('ViewAny:Outlet')
                                            ? route('filament.admin.resources.outlets.view', $record->linkedOutlet()->id)
                                            : null)
                                        ->color('primary')
                                        ->visible(fn ($record) => $record->linkedOutlet()
                                            && $record->linkedOutlet()?->deleted_at === null
                                            && Gate::allows('ViewAny:Outlet'))
                                        ->placeholder('-'),
                                ])
                                ->visible(fn (Register $record): bool => $record->status === 'APPROVED'
                                    && $record->linkedOutletId() !== null
                                    && Outlet::withTrashed()->visibleTo(Auth::user())->whereKey($record->linkedOutletId())->exists()),
                        ])
                            ->columnSpan(['default' => 12, 'xl' => 4]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('Tanggal Dibuat')
                    ->date('d M Y'),
                TextColumn::make('createdBy.nama_lengkap')
                    ->label('Dibuat Oleh')
                    ->searchable(),
                TextColumn::make('type')
                    ->label('Jenis Register')
                    ->badge()
                    ->color(fn (?string $state): string => self::registerTypeColor($state))
                    ->formatStateUsing(fn (?string $state): string => self::registerTypeLabel($state))
                    ->sortable(),
                TextColumn::make('kode_outlet')
                    ->label('Kode Outlet'),
                TextColumn::make('divisi.name')
                    ->label('Divisi')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('badanusaha.name')
                    ->label('Badan Usaha')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('nama_outlet')
                    ->label('Nama Outlet')
                    ->searchable(),
                TextColumn::make('alamat_outlet')
                    ->label('Alamat Outlet')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('nama_pemilik_outlet')
                    ->label('Nama Pemilik Outlet')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ktp_outlet')
                    ->label('Nomor KTP Outlet')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('nomer_tlp_outlet')
                    ->label('Nomor Telepon Outlet')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('nomer_wakil_outlet')
                    ->label('Nomor Wakil Outlet')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('distric')
                    ->label('Distrik'),
                TextColumn::make('region.name')
                    ->label('Region')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('cluster.name')
                    ->label('Cluster')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_ktp')
                    ->label('Foto KTP')
                    ->color('primary')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('KTP'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_shop_sign')
                    ->label('Foto Tanda Outlet')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->color('primary')
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_depan')
                    ->label('Foto Depan')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->color('primary')
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_kanan')
                    ->label('Foto Kanan')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->color('primary')
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_kiri')
                    ->label('Foto Kiri')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->color('primary')
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('video')
                    ->label('Video Outlet')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('VIDEO'))
                    ->color('primary')
                    ->url(fn ($state): ?string => filled($state) && $state !== '-' ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('oppo')
                    ->label('Oppo')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('vivo')
                    ->label('Vivo')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('realme')
                    ->label('Realme')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('samsung')
                    ->label('Samsung')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('xiaomi')
                    ->label('Xiaomi')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('fl')
                    ->label('Frontliner')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latlong')
                    ->label('Lokasi (LatLong)')
                    ->formatStateUsing(fn (string $state): HtmlString => new HtmlString('LOKASI'))
                    ->color('primary')
                    ->url(fn ($state): string => 'https://www.google.com/maps/place/'.$state, shouldOpenInNewTab: true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('limit')
                    ->label('Limit')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('keterangan')
                    ->label('Keterangan')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Terakhir Diperbarui') // Updated for clarity
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->deferLoading()
            ->filters([
                SelectFilter::make('type')
                    ->label('Jenis Register')
                    ->options([
                        'LEAD' => 'LEAD',
                        'NOO' => 'NOO',
                    ]),
                Filter::make('region')
                    ->schema([
                        Select::make('businessEntity')
                            ->label('Badan Usaha')
                            ->live()
                            ->searchable()
                            ->options(fn (): array => OrganizationalHierarchyOptions::badanUsaha(activeOnly: false))
                            ->getSearchResultsUsing(fn (string $search): array => OrganizationalHierarchyOptions::searchBadanUsaha($search, activeOnly: false))
                            ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::badanUsahaLabel($value, activeOnly: false))
                            ->placeholder('Pilih Business Entity')
                            ->afterStateUpdated(function ($state, callable $get, callable $set) {
                                $set('division', null);
                                $set('region', null);
                            }),
                        Select::make('division')
                            ->label('Divisi')
                            ->live()
                            ->searchable()
                            ->options(fn (callable $get): array => OrganizationalHierarchyOptions::division($get('businessEntity'), activeOnly: false))
                            ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchDivision($search, $get('businessEntity'), activeOnly: false))
                            ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::divisionLabel($value))
                            ->placeholder('Pilih Division')
                            ->afterStateUpdated(function ($state, callable $get, callable $set) {
                                $set('region', null);
                            }),
                        Select::make('region')
                            ->label('Region')
                            ->searchable()
                            ->placeholder('Pilih Region')
                            ->options(fn (callable $get): array => OrganizationalHierarchyOptions::region($get('division'), activeOnly: false))
                            ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchRegion($search, $get('division'), activeOnly: false))
                            ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::regionLabel($value))
                            ->live(),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if ($data['businessEntity'] ?? null) {
                            $query->where('badanusaha_id', $data['businessEntity']);
                        }
                        if ($data['division'] ?? null) {
                            $query->where('divisi_id', $data['division']);
                        }
                        if ($data['region'] ?? null) {
                            $query->where('region_id', $data['region']);
                        }

                        return $query;
                    }),
                TrashedFilter::make()
                    ->hidden(fn () => ! Gate::any(['RestoreAny:Register', 'ForceDeleteAny:Register'], Register::class)),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::updateKtpAction(),
                NooApproval::approveAction(),
                NooApproval::rejectAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    NooApproval::bulkApproveAction(),
                    NooApproval::bulkRejectAction(),
                    DeleteBulkAction::make()
                        ->authorize('deleteAny'),
                    ForceDeleteBulkAction::make()
                        ->authorize('forceDeleteAny'),
                    RestoreBulkAction::make()
                        ->authorize('restoreAny'),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        return parent::getEloquentQuery()
            ->where(function (Builder $query) use ($user): void {
                FilamentOrganizationalScope::applyDirectColumns($query, $user, 'registers');
            })
            ->with(FilamentTableEagerLoad::registerHierarchy());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRegisters::route('/'),
            'create' => CreateRegister::route('/create'),
            'view' => ViewRegister::route('/{record}'),
            'edit' => EditRegister::route('/{record}/edit'),
        ];
    }

    /**
     * LEAD → NOO upgrade from the admin panel (table and detail page). Asks
     * for the KTP and for the custom attributes the NOO definition requires,
     * prefilled with the values stored while the register was a LEAD.
     */
    public static function updateKtpAction(): Action
    {
        return Action::make('update_ktp')
            ->label('Update KTP')
            ->icon('heroicon-o-identification')
            ->color('primary')
            ->visible(fn ($record) => strtoupper((string) $record->type) === 'LEAD' && Gate::allows('Upgrade:Register'))
            ->fillForm(fn (Register $record): array => RegisterAttributeFormFields::fillUpgradeData([
                'ktp_outlet' => $record->ktp_outlet,
            ], $record))
            ->form(fn (Register $record): array => [
                TextInput::make('ktp_outlet')
                    ->label('Nomor KTP Outlet')
                    ->required()
                    ->maxLength(255),
                FileUpload::make('poto_ktp')
                    ->label('Foto KTP')
                    ->image()
                    ->disk(StorageDisk::default())
                    ->fetchFileInformation(false)
                    ->required()
                    ->getUploadedFileNameForStorageUsing(fn (UploadedFile $file): string => (new FilenameGeneratorService)->generate($file, 'register-ktp', Auth::id())),
                ...RegisterAttributeFormFields::upgradeSchema($record),
            ])
            ->action(function (Register $record, array $data): void {
                $record->update([
                    'ktp_outlet' => $data['ktp_outlet'],
                    'poto_ktp' => $data['poto_ktp'],
                    'custom_attributes' => RegisterAttributeFormFields::upgradeAttributes($data, $record),
                    'type' => 'NOO',
                ]);

                Notification::make()
                    ->title('KTP Updated')
                    ->success()
                    ->send();
            });
    }
}
