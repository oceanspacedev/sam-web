<?php

namespace App\Filament\Resources\Outlets;

use App\Enums\LimitMode;
use App\Enums\OperationalStatus;
use App\Filament\Infolists\Components\StorageImageEntry;
use App\Filament\Resources\Outlets\Pages\CreateOutlet;
use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Filament\Resources\Outlets\Pages\ViewOutlet;
use App\Filament\Resources\Outlets\RelationManagers\ChangeArchivesRelationManager;
use App\Filament\Resources\Outlets\RelationManagers\DetailsRelationManager;
use App\Filament\Resources\Outlets\RelationManagers\ObservationsRelationManager;
use App\Filament\Resources\Outlets\RelationManagers\OutletRequestsRelationManager;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\User;
use App\Services\FilenameGeneratorService;
use App\Services\OutletRequests\OutletWriter;
use App\Support\CustomAttributeEntries;
use App\Support\FilamentTableEagerLoad;
use App\Support\OrganizationalHierarchyOptions;
use App\Support\StorageDisk;
use Closure;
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
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

class OutletResource extends Resource
{
    protected static ?string $model = Outlet::class;

    protected static string|\BackedEnum|null $navigationIcon = 'untitledui-building-07';

    protected static ?int $navigationSort = 1;

    private const LEGACY_REVIEWS = [
        'BRANCH_CODE' => 'Cabang belum digabung',
        'DUPLICATE_CODE' => 'Kode ganda atau kosong',
    ];

    private const REQUEST_NOTE = 'Data fisik, profil, organisasi, dan limit diubah melalui Pengajuan Outlet.';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(12)
                    ->schema([
                        Group::make([
                            Section::make('Informasi Outlet')
                                ->description(fn (string $operation): ?string => $operation === 'edit' ? self::REQUEST_NOTE : null)
                                ->schema([
                                    TextInput::make('kode_outlet')
                                        ->required()
                                        ->regex('/^\S+$/')
                                        ->helperText('Kode outlet tidak boleh mengandung spasi')
                                        ->rule(fn (Get $get, ?Outlet $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                            if (stripos((string) $value, 'LEAD') === 0) {
                                                $fail('Kode Outlet tidak boleh diawali dengan "LEAD".');

                                                return;
                                            }

                                            if ($error = OutletWriter::branchCodeError((int) $get('divisi_id'), $value, $record?->id)) {
                                                $fail($error->getMessage());

                                                return;
                                            }

                                            if (filled($get('divisi_id')) && Outlet::findByCode((int) $get('divisi_id'), $value, $record?->id)) {
                                                $fail('Kode Outlet sudah digunakan di divisi ini, termasuk outlet yang tutup atau terarsip.');
                                            }
                                        })
                                        ->maxLength(255)
                                        ->label('Kode Outlet')
                                        ->placeholder('Masukkan kode outlet'),
                                    TextInput::make('nama_outlet')
                                        ->disabledOn('edit')
                                        ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                        ->required()
                                        ->maxLength(255)
                                        ->label('Nama Outlet')
                                        ->placeholder('Masukkan nama outlet'),
                                    TextInput::make('distric')
                                        ->disabledOn('edit')
                                        ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                        ->required()
                                        ->maxLength(255)
                                        ->label('Distrik')
                                        ->placeholder('Masukkan distrik outlet'),
                                    TextInput::make('latlong')
                                        ->disabledOn('edit')
                                        ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                        ->maxLength(255)
                                        ->label('Latitude/Longitude')
                                        ->placeholder('Masukkan koordinat latitude dan longitude outlet'),
                                    Textarea::make('alamat_outlet')
                                        ->disabledOn('edit')
                                        ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                        ->required()
                                        ->columnSpanFull()
                                        ->label('Alamat Outlet')
                                        ->placeholder('Masukkan alamat lengkap outlet'),
                                ])
                                ->columns(2),
                            Section::make('Kontak & Pemilik Outlet')
                                ->description(fn (string $operation): ?string => $operation === 'edit' ? self::REQUEST_NOTE : null)
                                ->schema([
                                    TextInput::make('nama_pemilik_outlet')
                                        ->disabledOn('edit')
                                        ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                        ->maxLength(255)
                                        ->label('Nama Pemilik Outlet')
                                        ->placeholder('Masukkan nama pemilik outlet'),
                                    TextInput::make('nomer_tlp_outlet')
                                        ->disabledOn('edit')
                                        ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                        ->maxLength(255)
                                        ->label('Nomor Telepon Outlet')
                                        ->placeholder('Masukkan nomor telepon outlet'),
                                ])
                                ->columns(2),
                            Section::make('Foto & Video')
                                ->description(fn (string $operation): ?string => $operation === 'edit' ? self::REQUEST_NOTE : null)
                                ->schema([
                                    Grid::make([
                                        'default' => 1,
                                        'md' => 2,
                                    ])->schema([
                                        FileUpload::make('poto_shop_sign')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Tanda Toko')
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'outlet-photo', $userId);
                                                // Output: op241204123-a1b2c3-550e8400-e29b-41d4-a716-446655440000.jpg
                                            }),
                                        FileUpload::make('poto_depan')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Depan')
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'outlet-photo', $userId);
                                            }),
                                        FileUpload::make('poto_kiri')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Kiri')
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'outlet-photo', $userId);
                                            }),
                                        FileUpload::make('poto_kanan')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto Kanan')
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'outlet-photo', $userId);
                                            }),
                                        FileUpload::make('poto_ktp')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->image()
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->label('Foto KTP Pemilik')
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'outlet-ktp', $userId);
                                            }),
                                        FileUpload::make('video')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->disk(StorageDisk::default())
                                            ->fetchFileInformation(false)
                                            ->acceptedFileTypes(['video/mp4', 'video/avi', 'video/mkv'])
                                            ->label('Video Toko')
                                            ->getUploadedFileNameForStorageUsing(function (UploadedFile $file, $get) {
                                                $userId = Auth::id();
                                                $filenameGenerator = new FilenameGeneratorService;

                                                return $filenameGenerator->generate($file, 'outlet-video', $userId);
                                            }),
                                    ]),
                                ]),
                        ])
                            ->columnSpan(['default' => 1, 'xl' => 8]),
                        Group::make([
                            Section::make('Struktur Organisasi')
                                ->description(fn (string $operation): ?string => $operation === 'edit' ? self::REQUEST_NOTE : null)
                                ->schema([
                                    Grid::make(['default' => 1])
                                        ->schema([
                                            Select::make('badanusaha_id')
                                                ->disabledOn('edit')
                                                ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                                ->label('Badan Usaha')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->placeholder('Pilih badan usaha')
                                                ->options(fn (): array => OrganizationalHierarchyOptions::badanUsaha())
                                                ->getSearchResultsUsing(fn (string $search): array => OrganizationalHierarchyOptions::searchBadanUsaha($search))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::badanUsahaLabel($value))
                                                ->afterStateUpdated(function ($state, callable $set) {
                                                    $set('divisi_id', null);
                                                    $set('region_id', null);
                                                    $set('cluster_id', null);
                                                }),
                                            Select::make('divisi_id')
                                                ->disabledOn('edit')
                                                ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                                ->label('Divisi')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->options(fn (callable $get): array => OrganizationalHierarchyOptions::division($get('badanusaha_id')))
                                                ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchDivision($search, $get('badanusaha_id')))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::divisionLabel($value))
                                                ->afterStateUpdated(function ($state, callable $set) {
                                                    $set('region_id', null);
                                                    $set('cluster_id', null);
                                                }),
                                            Select::make('region_id')
                                                ->disabledOn('edit')
                                                ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                                ->label('Region')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->options(fn (callable $get): array => OrganizationalHierarchyOptions::region($get('divisi_id')))
                                                ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchRegion($search, $get('divisi_id')))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::regionLabel($value))
                                                ->afterStateUpdated(function ($state, callable $set) {
                                                    $set('cluster_id', null);
                                                }),
                                            Select::make('cluster_id')
                                                ->disabledOn('edit')
                                                ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                                ->label('Cluster')
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->options(fn (callable $get): array => OrganizationalHierarchyOptions::cluster($get('region_id')))
                                                ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchCluster($search, $get('region_id')))
                                                ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::clusterLabel($value)),
                                        ]),
                                ]),
                            Section::make('Status & Limit Outlet')
                                ->description(fn (string $operation): ?string => $operation === 'edit' ? self::REQUEST_NOTE : null)
                                ->schema([
                                    Grid::make([
                                        'default' => 1,
                                    ])->schema([
                                        Select::make('status_outlet')
                                            ->label('Status Outlet')
                                            ->searchable()
                                            ->options([
                                                'MAINTAIN' => 'MAINTAIN',
                                                'UNMAINTAIN' => 'UNMAINTAIN',
                                                'UNPRODUCTIVE' => 'UNPRODUCTIVE',
                                            ])
                                            ->required(),
                                        TextInput::make('limit')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->required()
                                            ->numeric()
                                            ->label('Limit')
                                            ->default('0')
                                            ->placeholder('Masukkan limit outlet'),
                                        TextInput::make('radius')
                                            ->disabledOn('edit')
                                            ->dehydrated(fn (string $operation): bool => $operation === 'create')
                                            ->required()
                                            ->numeric()
                                            ->label('Radius')
                                            ->default('100')
                                            ->helperText('Default 100 meter untuk checkin sales visit')
                                            ->placeholder('Masukkan radius outlet'),
                                    ]),
                                ]),
                        ])
                            ->columnSpan(['default' => 1, 'xl' => 4]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(12)
                    ->schema([
                        Group::make([
                            Section::make('Informasi Outlet')
                                ->description(fn (Outlet $record): ?string => self::pointNote($record))
                                ->schema([
                                    TextEntry::make('kode_outlet')
                                        ->label('Kode Outlet'),
                                    TextEntry::make('nama_outlet')
                                        ->label('Nama Outlet'),
                                    TextEntry::make('point_name')
                                        ->label('Gerai')
                                        ->state(self::pointState('name'))
                                        ->placeholder('-'),
                                    TextEntry::make('point_status')
                                        ->label('Status Gerai')
                                        ->state(self::pointState('operational_status'))
                                        ->badge()
                                        ->formatStateUsing(fn (OperationalStatus $state): string => $state->label())
                                        ->color(fn (OperationalStatus $state): string => $state->color())
                                        ->placeholder('-'),
                                    TextEntry::make('distric')
                                        ->label('Distrik')
                                        ->state(self::pointState('distric')),
                                    TextEntry::make('latlong')
                                        ->label('Latitude/Longitude')
                                        ->state(self::pointState('latlong'))
                                        ->url(fn ($state) => $state ? "https://www.google.com/maps/place/{$state}" : null, shouldOpenInNewTab: true)
                                        ->color('primary'),
                                    TextEntry::make('alamat_outlet')
                                        ->label('Alamat Outlet')
                                        ->state(self::pointState('alamat_outlet'))
                                        ->columnSpanFull(),
                                ])
                                ->columns(2),
                            Section::make('Kontak & Pemilik Outlet')
                                ->schema([
                                    TextEntry::make('nama_pemilik_outlet')
                                        ->label('Nama Pemilik Outlet'),
                                    TextEntry::make('nomer_tlp_outlet')
                                        ->label('Nomor Telepon Outlet'),
                                ])
                                ->columns(2),
                            Section::make('Foto & Video')
                                ->schema([
                                    Grid::make([
                                        'default' => 1,
                                        'md' => 2,
                                    ])->schema([
                                        StorageImageEntry::make('poto_shop_sign')
                                            ->state(self::pointState('poto_shop_sign'))
                                            ->label('Foto Tanda Toko'),
                                        StorageImageEntry::make('poto_depan')
                                            ->state(self::pointState('poto_depan'))
                                            ->label('Foto Depan'),
                                        StorageImageEntry::make('poto_kiri')
                                            ->state(self::pointState('poto_kiri'))
                                            ->label('Foto Kiri'),
                                        StorageImageEntry::make('poto_kanan')
                                            ->state(self::pointState('poto_kanan'))
                                            ->label('Foto Kanan'),
                                        StorageImageEntry::make('poto_ktp')
                                            ->label('Foto KTP Pemilik'),
                                        TextEntry::make('video')
                                            ->label('Video Toko')
                                            ->state(self::pointState('video'))
                                            ->formatStateUsing(function ($state) {
                                                if (! $state || $state === '-') {
                                                    return '-';
                                                }

                                                return new HtmlString('<a href="'.StorageDisk::url($state).'" target="_blank" class="text-primary-600 hover:underline">Lihat Video</a>');
                                            })
                                            ->html(),
                                    ]),
                                ]),
                            Section::make('Atribut Tambahan')
                                ->visible(fn (Outlet $record): bool => $record->presentedCustomAttributes() !== [])
                                ->schema(fn (?Outlet $record): array => CustomAttributeEntries::infolist($record?->presentedCustomAttributes() ?? [])),
                        ])
                            ->columnSpan(['default' => 12, 'xl' => 8]),
                        Group::make([
                            Section::make('Struktur Organisasi')
                                ->schema([
                                    TextEntry::make('badanusaha.name')
                                        ->label('Badan Usaha'),
                                    TextEntry::make('divisi.name')
                                        ->label('Divisi'),
                                    TextEntry::make('point_region')
                                        ->label('Region')
                                        ->state(self::pointState('region.name')),
                                    TextEntry::make('point_cluster')
                                        ->label('Cluster')
                                        ->state(self::pointState('cluster.name')),
                                ]),
                            Section::make('Status & Limit Outlet')
                                ->schema([
                                    TextEntry::make('status_outlet')
                                        ->label('Status Outlet')
                                        ->badge()
                                        ->color(fn (string $state): string => match ($state) {
                                            'MAINTAIN' => 'success',
                                            'UNMAINTAIN' => 'warning',
                                            'UNPRODUCTIVE' => 'danger',
                                            default => 'gray',
                                        }),
                                    TextEntry::make('operational_status')
                                        ->label('Status Operasional')
                                        ->badge()
                                        ->formatStateUsing(fn (OperationalStatus $state): string => $state->label())
                                        ->color(fn (OperationalStatus $state): string => $state->color()),
                                    TextEntry::make('status_reason')
                                        ->label('Alasan Status')
                                        ->visible(fn (Outlet $record): bool => filled($record->status_reason)),
                                    TextEntry::make('legacy_review')
                                        ->label('Tinjauan Data Lama')
                                        ->formatStateUsing(fn (string $state): string => self::LEGACY_REVIEWS[$state] ?? $state)
                                        ->badge()
                                        ->color('warning')
                                        ->visible(fn (Outlet $record): bool => filled($record->legacy_review)),
                                    TextEntry::make('branch_conflicts')
                                        ->label('Alasan saat migrasi')
                                        ->visible(fn (Outlet $record): bool => $record->legacy_review === 'BRANCH_CODE')
                                        ->state(fn (Outlet $record): string => self::branchConflicts($record)),
                                    TextEntry::make('limit')
                                        ->label('Limit')
                                        ->money('IDR'),
                                    TextEntry::make('limit_mode')
                                        ->label('Mode Limit')
                                        ->formatStateUsing(fn (LimitMode $state): string => $state->label()),
                                    TextEntry::make('radius')
                                        ->label('Radius')
                                        ->state(self::pointState('radius'))
                                        ->placeholder('Bawaan')
                                        ->suffix(' meter'),
                                ]),
                            Section::make('Riwayat Reset')
                                ->schema([
                                    TextEntry::make('last_reset_at')
                                        ->label('Reset Terakhir')
                                        ->dateTime('d M Y, H:i')
                                        ->placeholder('Belum pernah reset'),
                                    TextEntry::make('reset_count_yearly')
                                        ->label('Jumlah Reset (Tahun Ini)')
                                        ->suffix(' kali')
                                        ->default(0)
                                        ->badge()
                                        ->color(fn ($state): string => match (true) {
                                            $state >= 3 => 'danger',
                                            $state >= 2 => 'warning',
                                            default => 'gray',
                                        }),
                                ])
                                ->columns(2)
                                ->collapsible(),
                        ])
                            ->columnSpan(['default' => 12, 'xl' => 4]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function branchConflicts(Outlet $record): string
    {
        $reasons = DB::table('outlet_branch_merges')
            ->where('legacy_outlet_id', $record->id)
            ->where('status', 'CONFLICT')
            ->value('reason');

        return collect(explode(',', (string) $reasons))
            ->map(fn (string $reason): string => match ($reason) {
                'OWNER_CONFLICT' => 'Nama pemilik berbeda',
                'KTP_CONFLICT' => 'Identitas pemilik berbeda',
                'LIMIT_CONFLICT' => 'Limit berbeda',
                'LIMIT_PER_DETAIL' => 'Limit diatur per gerai',
                'PLAN_KEY', 'PLAN_WEEK', 'PLANNED_WEEK' => 'Jadwal atau kunjungan terencana bentrok',
                'NO_PARENT' => 'Kode induk tidak ditemukan',
                'AMBIGUOUS_PARENT' => 'Kode induk dimiliki beberapa outlet',
                'AMBIGUOUS_CODE', 'NESTED_CODE' => 'Kode cabang tidak unik atau bertingkat',
                'PARENT_SCOPE', 'POINT_SCOPE' => 'Badan usaha atau divisi berbeda',
                'BRANCH_DELETED', 'BRANCH_CLOSED', 'PARENT_DELETED', 'PARENT_CLOSED' => 'Induk atau cabang sudah tutup atau diarsipkan',
                'BRANCH_POINTS', 'PARENT_POINTS' => 'Jumlah gerai perlu diperiksa',
                'REGISTER_CONFLICT' => 'Register terhubung ke outlet lain',
                'OPEN_REQUEST' => 'Masih ada pengajuan terbuka',
                default => 'Periksa hubungan cabang dengan outlet induk',
            })
            ->unique()
            ->implode(' · ');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('kode_outlet')
                    ->label('Kode Outlet')
                    ->description(fn (Outlet $record): ?string => self::LEGACY_REVIEWS[$record->legacy_review] ?? null)
                    ->searchable(),
                TextColumn::make('badanusaha.name')
                    ->label('Badan Usaha')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('divisi.name')
                    ->label('Divisi')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('point_region')
                    ->label('Region')
                    ->state(self::pointState('region.name'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('point_cluster')
                    ->label('Cluster')
                    ->state(self::pointState('cluster.name'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status_outlet')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'MAINTAIN' => 'success',
                        'UNMAINTAIN' => 'warning',
                        'UNPRODUCTIVE' => 'danger',
                        default => 'gray',
                    })
                    ->searchable()
                    ->sortable(),
                TextColumn::make('operational_status')
                    ->label('Status Operasional')
                    ->badge()
                    ->formatStateUsing(fn (OperationalStatus $state): string => $state->label())
                    ->color(fn (OperationalStatus $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('nama_outlet')
                    ->label('Nama Outlet')
                    ->searchable(),
                TextColumn::make('nama_pemilik_outlet')
                    ->label('Nama Pemilik Outlet')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('nomer_tlp_outlet')
                    ->label('Nomor Telepon Outlet')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('point_name')
                    ->label('Gerai')
                    ->state(self::pointState('name'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('distric')
                    ->label('Distrik')
                    ->state(self::pointState('distric')),
                TextColumn::make('poto_shop_sign')
                    ->label('Foto Tanda Outlet')
                    ->state(self::pointState('poto_shop_sign'))
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_depan')
                    ->label('Foto Depan')
                    ->state(self::pointState('poto_depan'))
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_kiri')
                    ->label('Foto Kiri')
                    ->state(self::pointState('poto_kiri'))
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_kanan')
                    ->label('Foto Kanan')
                    ->state(self::pointState('poto_kanan'))
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('poto_ktp')
                    ->label('Foto KTP')
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('FOTO KTP'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('video')
                    ->label('Video Outlet')
                    ->state(self::pointState('video'))
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('VIDEO'))
                    ->url(fn (?string $state): ?string => filled($state) ? StorageDisk::url($state) : null, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('custom_attributes')
                    ->label('Atribut Tambahan')
                    ->state(fn (Outlet $record): array => CustomAttributeEntries::lines($record->presentedCustomAttributes()))
                    ->placeholder('-')
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->expandableLimitedList()
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('limit')
                    ->label('Limit'),
                TextColumn::make('radius')
                    ->label('Radius')
                    ->state(self::pointState('radius'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latlong')
                    ->label('Lokasi (LatLong)')
                    ->state(self::pointState('latlong'))
                    ->formatStateUsing(fn (?string $state): HtmlString => new HtmlString('LOKASI'))
                    ->url(fn (?string $state): ?string => filled($state) ? 'https://www.google.com/maps/place/'.$state : null, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Tanggal Dibuat')
                    ->date('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Terakhir Diperbarui')
                    ->date('d M Y')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('register:id,custom_attributes'))
            ->defaultSort('kode_outlet', 'asc')
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->deferLoading()
            ->filters([
                SelectFilter::make('legacy_review')
                    ->label('Tinjauan Data Lama')
                    ->options(self::LEGACY_REVIEWS),
                SelectFilter::make('status_outlet')
                    ->label('Status Outlet')
                    ->options([
                        'MAINTAIN' => 'MAINTAIN',
                        'UNMAINTAIN' => 'UNMAINTAIN',
                        'UNPRODUCTIVE' => 'UNPRODUCTIVE',
                    ]),
                Filter::make('region')
                    ->schema([
                        Select::make('businessEntity')
                            ->label('Badan Usaha')
                            ->live()
                            ->searchable()
                            ->options(fn (): array => OrganizationalHierarchyOptions::badanUsaha())
                            ->getSearchResultsUsing(fn (string $search): array => OrganizationalHierarchyOptions::searchBadanUsaha($search))
                            ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::badanUsahaLabel($value))
                            ->placeholder('Pilih Business Entity')
                            ->afterStateUpdated(function ($state, callable $get, callable $set) {
                                $set('division', null);
                                $set('region', null);
                            }),
                        Select::make('division')
                            ->label('Divisi')
                            ->live()
                            ->searchable()
                            ->options(fn (callable $get): array => OrganizationalHierarchyOptions::division($get('businessEntity')))
                            ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchDivision($search, $get('businessEntity')))
                            ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::divisionLabel($value))
                            ->placeholder('Pilih Division')
                            ->afterStateUpdated(function ($state, callable $get, callable $set) {
                                $set('region', null);
                            }),
                        Select::make('region')
                            ->label('Region')
                            ->searchable()
                            ->placeholder('Pilih Region')
                            ->options(fn (callable $get): array => OrganizationalHierarchyOptions::region($get('division')))
                            ->getSearchResultsUsing(fn (string $search, callable $get): array => OrganizationalHierarchyOptions::searchRegion($search, $get('division')))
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
                            $query->whereHas('details', fn (Builder $points): Builder => $points->visibleTo(Auth::user())->where('region_id', $data['region']));
                        }

                        return $query;
                    }),
                TrashedFilter::make()
                    ->hidden(fn () => ! Gate::any(['RestoreAny:Outlet', 'ForceDeleteAny:Outlet'], Outlet::class)),

            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorize('deleteAny')
                        ->authorizeIndividualRecords('delete'),
                    ForceDeleteBulkAction::make()
                        ->authorize('forceDeleteAny')
                        ->authorizeIndividualRecords('forceDelete'),
                    RestoreBulkAction::make()
                        ->authorize('restoreAny')
                        ->authorizeIndividualRecords('restore'),
                    OutletMaintenanceActions::bulkReset(locationOnly: true),
                    OutletMaintenanceActions::bulkReset(locationOnly: false),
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
            ->where(fn (Builder $query) => $query->whereNull('legacy_review')->orWhere('legacy_review', '!=', Outlet::BRANCH_MERGED))
            ->visibleTo($user)
            ->withAccessibleDetails($user)
            ->with(FilamentTableEagerLoad::hierarchy('badanusaha', 'divisi'));
    }

    public static function shownPoint(Outlet $record): OutletDetail|Outlet|null
    {
        return $record->pointFor(Auth::user());
    }

    private static function pointState(string $path): Closure
    {
        return fn (Outlet $record): mixed => data_get(self::shownPoint($record), $path);
    }

    private static function pointNote(Outlet $record): ?string
    {
        $count = $record->relationLoaded('details') ? $record->details->count() : 0;

        return $count > 1 ? 'Data fisik dari gerai '.self::shownPoint($record)?->name.'. Gerai lain ada di tab Titik / Gerai.' : null;
    }

    public static function getRelations(): array
    {
        return [
            DetailsRelationManager::class,
            ObservationsRelationManager::class,
            OutletRequestsRelationManager::class,
            ChangeArchivesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOutlets::route('/'),
            'create' => CreateOutlet::route('/create'),
            'edit' => EditOutlet::route('/{record}/edit'),
            'view' => ViewOutlet::route('/{record}'),
        ];
    }
}
