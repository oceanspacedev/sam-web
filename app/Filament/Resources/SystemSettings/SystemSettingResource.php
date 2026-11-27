<?php

namespace App\Filament\Resources\SystemSettings;

use App\Models\RegisterAttribute;
use App\Models\SystemSetting;
use App\Services\RegisterAttributeService;
use App\Services\SystemSettingResolver;
use App\Support\OrganizationalHierarchyOptions;
use App\Support\PlanVisitSettings;
use App\Support\PlanVisitWeeklyCutoff;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Rules per hierarchy level (Global → Badan Usaha → Divisi → Region →
 * Cluster). An empty rule value follows the nearest level above; register
 * attributes merge per key. See SystemSettingResolver.
 *
 * Layout follows the organization resources (Divisions, Regions, ...):
 * manage page, flat form in a slide-over, plain table.
 */
class SystemSettingResource extends Resource
{
    protected static ?string $model = SystemSetting::class;

    protected static string|\BackedEnum|null $navigationIcon = 'untitledui-settings-04';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 5;

    private const INHERIT = 'inherit';

    private const PORSI_NOTE = 'Porsi plan = plan tervisit ÷ (plan tervisit + extracall).';

    /** System fallbacks used by the resolver when no level sets a value. */
    private const FALLBACKS = SystemSetting::GLOBAL_DEFAULTS;

    // ------------------------------------------------------------------ form

    public static function form(Schema $schema): Schema
    {
        $locked = fn (string $operation): bool => $operation === 'edit';
        $depth = fn (Get $get): int => static::scopeDepth($get('scope_level'));

        return $schema
            ->columns(1)
            ->components([
                Select::make('scope_level')
                    ->label('Level')
                    ->options(fn (string $operation): array => static::scopeOptionsForForm($operation))
                    ->required()
                    ->native(false)
                    ->live()
                    ->disabled($locked)
                    ->default(function (): ?string {
                        $allowed = array_keys(static::scopeOptionsForForm('create'));

                        return in_array(SystemSetting::SCOPE_DIVISION, $allowed, true) ? SystemSetting::SCOPE_DIVISION : ($allowed[0] ?? null);
                    })
                    ->afterStateUpdated(function ($state, Set $set): void {
                        foreach (['badanusaha_id', 'division_id', 'region_id', 'cluster_id'] as $index => $field) {
                            if ($index >= static::scopeDepth($state)) {
                                $set($field, null);
                            }
                        }
                    })
                    ->rules([
                        fn (Get $get, ?SystemSetting $record): \Closure => function (string $attribute, $value, \Closure $fail) use ($get, $record): void {
                            static::validateUniqueScope((string) $value, $get, $record, $fail);
                        },
                    ])
                    ->helperText('Level yang lebih spesifik menimpa level di atasnya.'),
                Select::make('badanusaha_id')
                    ->label('Badan Usaha')
                    ->placeholder('Pilih badan usaha')
                    ->searchable()
                    ->options(fn (): array => OrganizationalHierarchyOptions::badanUsaha())
                    ->getSearchResultsUsing(fn (string $search): array => OrganizationalHierarchyOptions::searchBadanUsaha($search))
                    ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::badanUsahaLabel($value))
                    ->disabled($locked)
                    ->visible(fn (Get $get): bool => $depth($get) >= 1)
                    ->required(fn (Get $get): bool => $depth($get) >= 1)
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('division_id', null);
                        $set('region_id', null);
                        $set('cluster_id', null);
                    }),
                Select::make('division_id')
                    ->label('Divisi')
                    ->placeholder('Pilih divisi')
                    ->searchable()
                    ->options(fn (Get $get): array => OrganizationalHierarchyOptions::division($get('badanusaha_id')))
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => OrganizationalHierarchyOptions::searchDivision($search, $get('badanusaha_id')))
                    ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::divisionLabel($value))
                    ->disabled($locked)
                    ->visible(fn (Get $get): bool => $depth($get) >= 2)
                    ->required(fn (Get $get): bool => $depth($get) >= 2)
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('region_id', null);
                        $set('cluster_id', null);
                    }),
                Select::make('region_id')
                    ->label('Region')
                    ->placeholder('Pilih region')
                    ->searchable()
                    ->options(fn (Get $get): array => OrganizationalHierarchyOptions::region($get('division_id')))
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => OrganizationalHierarchyOptions::searchRegion($search, $get('division_id')))
                    ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::regionLabel($value))
                    ->disabled($locked)
                    ->visible(fn (Get $get): bool => $depth($get) >= 3)
                    ->required(fn (Get $get): bool => $depth($get) >= 3)
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('cluster_id', null)),
                Select::make('cluster_id')
                    ->label('Cluster')
                    ->placeholder('Pilih cluster')
                    ->searchable()
                    ->options(fn (Get $get): array => OrganizationalHierarchyOptions::cluster($get('region_id')))
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => OrganizationalHierarchyOptions::searchCluster($search, $get('region_id')))
                    ->getOptionLabelUsing(fn ($value): ?string => OrganizationalHierarchyOptions::clusterLabel($value))
                    ->disabled($locked)
                    ->visible(fn (Get $get): bool => $depth($get) >= 4)
                    ->required(fn (Get $get): bool => $depth($get) >= 4)
                    ->live(),
                Select::make('allow_register_visit')
                    ->label('Visit & plan visit ke LEAD/NOO')
                    ->options(fn (Get $get): array => static::isGlobal($get)
                        ? ['1' => 'Diizinkan', '0' => 'Tidak diizinkan']
                        : [self::INHERIT => 'Ikuti level di atas', '1' => 'Diizinkan', '0' => 'Tidak diizinkan'])
                    ->required()
                    ->native(false)
                    ->live()
                    // Also runs over the create default, so the 'inherit'
                    // string itself must stay 'inherit' (not cast to true).
                    ->formatStateUsing(fn ($state): string => match (true) {
                        $state === null, $state === self::INHERIT, $state === '' => self::INHERIT,
                        $state === '0', $state === 0, $state === false => '0',
                        default => (bool) $state ? '1' : '0',
                    })
                    ->default(fn (Get $get): string => static::isGlobal($get) ? '0' : self::INHERIT)
                    ->helperText(fn (Get $get): ?string => static::inheritHint($get, 'allow_register_visit')),
                static::ruleNumber('plan_visit_min_days', 'Minimal hari plan visit', 'hari')
                    ->minValue(0)
                    ->maxValue(255),
                static::ruleNumber('default_register_radius', 'Radius default register', 'm')
                    ->minValue(1),
                static::planVisitSection(),
                static::registerAttributesRepeater(),
            ]);
    }

    /**
     * Weekly plan creation deadline and Plan Visit report rules. Resolved per sales from
     * the sales' wilayah, like H+N (see SystemSettingResolver::planVisitSettingsForUser()).
     */
    protected static function planVisitSection(): Section
    {
        // Warning must stay below success, so a band is never empty.
        $percent = fn (string $field, string $label, int $min, int $max): TextInput => static::ruleNumber($field, $label, '%')
            ->minValue($min)
            ->maxValue($max);

        return Section::make('Plan mingguan & laporan plan visit')
            // Global has no level above it and its fields are required.
            ->description(fn (Get $get): string => static::isGlobal($get)
                ? 'Berlaku per sales sesuai wilayah sales tersebut.'
                : 'Berlaku per sales sesuai wilayah sales tersebut. Kosongkan untuk mengikuti level di atas.')
            ->compact()
            ->collapsible()
            ->schema([
                static::ruleChoice('plan_cutoff_day', 'Batas buat plan mingguan: hari', PlanVisitWeeklyCutoff::DAY_LABELS,
                    'Plan mingguan minggu berjalan bisa dibuat sampai batas ini (app, admin, import).'),
                TextInput::make('plan_cutoff_time')
                    ->label('Batas buat plan mingguan: jam')
                    ->placeholder(fn (Get $get): string => static::isGlobal($get)
                        ? 'JJ:MM'
                        : 'Ikuti level di atas ('.static::formatRuleValue('plan_cutoff_time', static::inheritedValue($get, 'plan_cutoff_time') ?? self::FALLBACKS['plan_cutoff_time']).')')
                    ->regex('/^([01]?\d|2[0-3])[:.][0-5]\d$/')
                    ->validationMessages(['regex' => 'Format jam JJ:MM, contoh 17:00.'])
                    ->maxLength(5)
                    ->live(onBlur: true)
                    ->required(fn (Get $get): bool => static::isGlobal($get))
                    ->default(fn (Get $get) => static::isGlobal($get) ? self::FALLBACKS['plan_cutoff_time'] : null)
                    ->helperText(fn (Get $get): ?string => static::inheritHint($get, 'plan_cutoff_time') ?? 'Zona waktu aplikasi (WIB).'),
                static::ruleChoice('report_include_registers', 'LEAD/NOO dihitung di laporan', ['1' => 'Ya', '0' => 'Tidak'],
                    'Jika Tidak, laporan hanya menghitung outlet.'),
                $percent('report_status_success_min', 'Status "Tercapai" mulai', 1, 100)
                    ->hintIcon('heroicon-o-information-circle', 'Persen plan visit minimal untuk status Tercapai. Di bawah "Siap-siap" statusnya Perlu perhatian.')
                    ->rules([static::notBelowRule('report_status_warning_min', 'Status "Tercapai" harus lebih tinggi dari "Siap-siap".', above: true)]),
                $percent('report_status_warning_min', 'Status "Siap-siap" mulai', 0, 99)
                    ->rules([static::notBelowRule('report_status_success_min', 'Status "Siap-siap" harus lebih rendah dari "Tercapai".', above: false)]),
                $percent('report_porsi_success_min', 'Porsi plan hijau mulai', 1, 100)
                    ->helperText(fn (Get $get): string => static::withNote(self::PORSI_NOTE, static::inheritHint($get, 'report_porsi_success_min')))
                    ->rules([static::notBelowRule('report_porsi_warning_min', 'Porsi hijau harus lebih tinggi dari porsi kuning.', above: true)]),
                $percent('report_porsi_warning_min', 'Porsi plan kuning mulai', 0, 99)
                    ->helperText(fn (Get $get): string => static::withNote(self::PORSI_NOTE, static::inheritHint($get, 'report_porsi_warning_min')))
                    ->rules([static::notBelowRule('report_porsi_success_min', 'Porsi kuning harus lebih rendah dari porsi hijau.', above: false)]),
            ]);
    }

    /**
     * A select whose first option on lower levels is "Ikuti level di atas" (NULL).
     *
     * @param  array<int|string, string>  $options
     */
    protected static function ruleChoice(string $field, string $label, array $options, ?string $note = null): Select
    {
        $options = array_combine(array_map('strval', array_keys($options)), $options);

        return Select::make($field)
            ->label($label)
            ->options(fn (Get $get): array => static::ruleChoiceOptions($options, static::isGlobal($get)))
            ->required()
            ->native(false)
            ->live()
            ->formatStateUsing(fn ($state): string => match (true) {
                $state === null, $state === self::INHERIT, $state === '' => self::INHERIT,
                is_bool($state) => $state ? '1' : '0',
                default => (string) $state,
            })
            ->default(fn (Get $get): string => static::isGlobal($get) ? (string) (is_bool(self::FALLBACKS[$field]) ? (int) self::FALLBACKS[$field] : self::FALLBACKS[$field]) : self::INHERIT)
            ->helperText(fn (Get $get): ?string => static::withNote($note, static::inheritHint($get, $field)) ?: null);
    }

    /** "Note. Level di atas: …", either part may be missing. */
    protected static function withNote(?string $note, ?string $hint): string
    {
        return trim(($note ?? '').' '.($hint ?? ''));
    }

    /**
     * Options of a rule select; lower levels start with "Ikuti level di atas".
     * A union, not a spread: a spread renumbers integer keys, so
     * [1 => Ya, 0 => Tidak] would become [0 => Ya, 1 => Tidak].
     *
     * @param  array<int|string, string>  $options
     * @return array<int|string, string>
     */
    public static function ruleChoiceOptions(array $options, bool $global): array
    {
        return $global ? $options : [self::INHERIT => 'Ikuti level di atas'] + $options;
    }

    /**
     * The "warning" minimum must be strictly below the "success" one. An empty
     * other field counts with the value it inherits.
     */
    protected static function notBelowRule(string $otherField, string $message, bool $above): \Closure
    {
        return fn (Get $get): \Closure => function (string $attribute, $value, \Closure $fail) use ($get, $otherField, $message, $above): void {
            if (blank($value)) {
                return;
            }

            $other = filled($get($otherField))
                ? (int) $get($otherField)
                : (int) (static::inheritedValue($get, $otherField) ?? self::FALLBACKS[$otherField]);

            if ($above ? (int) $value <= $other : (int) $value >= $other) {
                $fail($message);
            }
        };
    }

    /**
     * Empty = follow the level above (not allowed on Global).
     */
    protected static function ruleNumber(string $field, string $label, string $suffix): TextInput
    {
        return TextInput::make($field)
            ->label($label)
            ->numeric()
            ->integer()
            ->suffix($suffix)
            ->live(onBlur: true)
            ->required(fn (Get $get): bool => static::isGlobal($get))
            ->default(fn (Get $get) => static::isGlobal($get) ? self::FALLBACKS[$field] : null)
            ->placeholder(fn (Get $get): ?string => static::isGlobal($get)
                ? null
                : 'Ikuti level di atas ('.static::formatRuleValue($field, static::inheritedValue($get, $field) ?? self::FALLBACKS[$field]).')')
            ->helperText(fn (Get $get): ?string => static::inheritHint($get, $field));
    }

    public static function registerAttributesRepeater(): Repeater
    {
        $typed = fn (array $types): \Closure => fn (Get $get): bool => in_array($get('type'), $types, true);

        return Repeater::make('registerAttributes')
            ->label('Atribut register')
            ->helperText(fn (Get $get): ?string => static::inheritedAttributesHint($get))
            ->relationship()
            ->orderColumn('sort_order')
            ->reorderable()
            ->collapsible()
            ->collapsed(fn (string $operation): bool => $operation === 'edit')
            ->defaultItems(0)
            ->addActionLabel('Tambah atribut')
            ->itemLabel(fn (array $state): ?string => filled($state['label'] ?? null)
                ? $state['label'].(($state['is_active'] ?? true) ? '' : ' (nonaktif)')
                : null)
            ->schema([
                TextInput::make('label')
                    ->label('Nama')
                    ->placeholder('Contoh: Lama Usaha')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                        if (blank($get('key')) && filled($state)) {
                            $set('key', Str::of($state)->lower()->snake()->replaceMatches('/[^a-z0-9_]/', '')->limit(64, '')->toString());
                        }
                    }),
                TextInput::make('key')
                    ->label('Kode')
                    ->helperText('Nama field di API. Samakan dengan atribut level di atas untuk menimpanya.')
                    ->required()
                    ->maxLength(64)
                    ->regex('/^[a-z][a-z0-9_]*$/')
                    ->distinct(),
                Select::make('type')
                    ->label('Tipe')
                    ->options(RegisterAttribute::typeOptions())
                    ->default(RegisterAttribute::TYPE_TEXT)
                    ->required()
                    ->native(false)
                    ->live(),
                TagsInput::make('options')
                    ->label('Pilihan')
                    ->placeholder('Ketik lalu Enter')
                    ->visible($typed([RegisterAttribute::TYPE_SELECT]))
                    ->required($typed([RegisterAttribute::TYPE_SELECT])),
                Select::make('lead_requirement')
                    ->label('Saat LEAD')
                    ->options(RegisterAttribute::requirementOptions())
                    ->default(RegisterAttribute::REQUIREMENT_OPTIONAL)
                    ->required()
                    ->native(false),
                Select::make('noo_requirement')
                    ->label('Saat NOO')
                    ->options(RegisterAttribute::requirementOptions())
                    ->default(RegisterAttribute::REQUIREMENT_REQUIRED)
                    ->required()
                    ->native(false)
                    ->helperText('Juga diminta saat LEAD di-upgrade ke NOO.'),
                Section::make('Lainnya')
                    ->compact()
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        TextInput::make('min_value')
                            ->label(fn (Get $get): string => $get('type') === RegisterAttribute::TYPE_NUMBER ? 'Nilai minimal' : 'Panjang minimal')
                            ->numeric()
                            ->visible($typed([RegisterAttribute::TYPE_NUMBER, RegisterAttribute::TYPE_TEXT, RegisterAttribute::TYPE_TEXTAREA])),
                        TextInput::make('max_value')
                            ->label(fn (Get $get): string => $get('type') === RegisterAttribute::TYPE_NUMBER ? 'Nilai maksimal' : 'Panjang maksimal')
                            ->numeric()
                            // Compared only when a minimum is set (gte against an empty field always fails).
                            ->rules([
                                fn (Get $get): \Closure => function (string $attribute, $value, \Closure $fail) use ($get): void {
                                    $min = $get('min_value');
                                    if (filled($min) && filled($value) && (float) $value < (float) $min) {
                                        $fail('Nilai maksimal harus lebih besar atau sama dengan nilai minimal.');
                                    }
                                },
                            ])
                            ->visible($typed([RegisterAttribute::TYPE_NUMBER, RegisterAttribute::TYPE_TEXT, RegisterAttribute::TYPE_TEXTAREA])),
                        TextInput::make('suffix')
                            ->label('Satuan')
                            ->placeholder('Contoh: tahun')
                            ->maxLength(32)
                            ->visible($typed([RegisterAttribute::TYPE_NUMBER, RegisterAttribute::TYPE_TEXT])),
                        TextInput::make('placeholder')
                            ->label('Placeholder')
                            ->maxLength(255)
                            ->visible($typed([RegisterAttribute::TYPE_NUMBER, RegisterAttribute::TYPE_TEXT, RegisterAttribute::TYPE_TEXTAREA])),
                        TextInput::make('helper_text')
                            ->label('Petunjuk')
                            ->maxLength(255),
                    ]),
                Toggle::make('is_active')
                    ->label('Aktif')
                    ->default(true),
            ]);
    }

    /**
     * Form data → columns: "inherit" and empty numbers become NULL (follow the level above).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeRuleData(array $data, ?SystemSetting $record = null): array
    {
        if (array_key_exists('allow_register_visit', $data)) {
            $allow = $data['allow_register_visit'];
            $data['allow_register_visit'] = ($allow === self::INHERIT || $allow === null || $allow === '')
                ? null
                : (bool) (int) $allow;
        }

        foreach (['plan_visit_min_days', 'default_register_radius', 'plan_cutoff_day',
            'report_status_success_min', 'report_status_warning_min', 'report_porsi_success_min', 'report_porsi_warning_min'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = filled($data[$field]) && $data[$field] !== self::INHERIT ? (int) $data[$field] : null;
            }
        }

        if (array_key_exists('report_include_registers', $data)) {
            $include = $data['report_include_registers'];
            $data['report_include_registers'] = ($include === self::INHERIT || $include === null || $include === '')
                ? null
                : (bool) (int) $include;
        }

        if (array_key_exists('plan_cutoff_time', $data)) {
            $time = PlanVisitSettings::parseTime((string) $data['plan_cutoff_time']);
            $data['plan_cutoff_time'] = $time ? sprintf('%02d:%02d', ...$time) : null;
        }

        return $data;
    }

    protected static function validateUniqueScope(string $level, Get $get, ?SystemSetting $record, \Closure $fail): void
    {
        $column = match ($level) {
            SystemSetting::SCOPE_BADANUSAHA => 'badanusaha_id',
            SystemSetting::SCOPE_DIVISION => 'division_id',
            SystemSetting::SCOPE_REGION => 'region_id',
            SystemSetting::SCOPE_CLUSTER => 'cluster_id',
            default => null,
        };

        $query = SystemSetting::query()
            ->where('scope_level', $level)
            ->when($record, fn (Builder $query) => $query->whereKeyNot($record->getKey()));

        if ($column) {
            if (blank($get($column))) {
                return;
            }
            $query->where($column, $get($column));
        }

        if ($existing = $query->first()) {
            $fail('Aturan untuk '.SystemSettingResolver::scopeLabel($existing).' sudah ada. Ubah aturan tersebut.');
        }
    }

    // --------------------------------------------------------- form helpers

    protected static function isGlobal(Get $get): bool
    {
        return $get('scope_level') === SystemSetting::SCOPE_GLOBAL;
    }

    protected static function scopeDepth(?string $scope): int
    {
        return match ($scope) {
            SystemSetting::SCOPE_BADANUSAHA => 1,
            SystemSetting::SCOPE_DIVISION => 2,
            SystemSetting::SCOPE_REGION => 3,
            SystemSetting::SCOPE_CLUSTER => 4,
            default => 0,
        };
    }

    /**
     * @return array{0: ?string, 1: ?int, 2: ?int, 3: ?int, 4: ?int}
     */
    protected static function scopeFromForm(Get $get): array
    {
        $id = fn (string $field): ?int => filled($get($field)) ? (int) $get($field) : null;

        return [$get('scope_level'), $id('badanusaha_id'), $id('division_id'), $id('region_id'), $id('cluster_id')];
    }

    protected static function inheritedValue(Get $get, string $field): mixed
    {
        return app(SystemSettingResolver::class)->inheritedFieldFor($field, ...static::scopeFromForm($get))['value'] ?? null;
    }

    /**
     * "Level di atas: Diizinkan (Divisi ORAIMO)" — shown under each rule except on Global.
     */
    protected static function inheritHint(Get $get, string $field): ?string
    {
        if (static::isGlobal($get) || blank($get('scope_level'))) {
            return null;
        }

        $inherited = app(SystemSettingResolver::class)->inheritedFieldFor($field, ...static::scopeFromForm($get));

        return 'Level di atas: '.static::formatRuleValue($field, $inherited['value'] ?? self::FALLBACKS[$field])
            .' ('.SystemSettingResolver::scopeLabel($inherited['source'] ?? null).')';
    }

    protected static function inheritedAttributesHint(Get $get): ?string
    {
        [$scope, $bu, $div, $reg, $clu] = static::scopeFromForm($get);

        if (! $scope || $scope === SystemSetting::SCOPE_GLOBAL) {
            return 'Field tambahan di form register mobile.';
        }

        $labels = app(RegisterAttributeService::class)
            ->inheritedForScope($scope, $bu, $div, $reg, $clu)
            ->filter(fn (array $item) => $item['attribute']->is_active)
            ->map(fn (array $item) => $item['attribute']->label)
            ->values();

        return $labels->isEmpty()
            ? 'Field tambahan di form register mobile.'
            : 'Sudah berlaku dari level di atas: '.$labels->implode(', ').'.';
    }

    public static function formatRuleValue(string $field, mixed $value): string
    {
        return match ($field) {
            'allow_register_visit' => $value ? 'Diizinkan' : 'Tidak diizinkan',
            'plan_visit_min_days' => $value.' hari',
            'default_register_radius' => $value.' m',
            'plan_cutoff_day' => PlanVisitWeeklyCutoff::DAY_LABELS[(int) $value] ?? (string) $value,
            'plan_cutoff_time' => str_replace(':', '.', (string) $value),
            'report_include_registers' => $value ? 'Ya' : 'Tidak',
            'report_status_success_min', 'report_status_warning_min',
            'report_porsi_success_min', 'report_porsi_warning_min' => $value.'%',
            default => (string) $value,
        };
    }

    // ----------------------------------------------------------------- table

    public static function table(Table $table): Table
    {
        $inherited = fn ($state): bool => $state === null;

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->withCount('registerAttributes')
                ->orderByRaw("CASE scope_level WHEN 'global' THEN 0 WHEN 'badanusaha' THEN 1 WHEN 'division' THEN 2 WHEN 'region' THEN 3 ELSE 4 END")
                ->orderBy('badanusaha_id')
                ->orderBy('division_id')
                ->orderBy('region_id')
                ->orderBy('cluster_id'))
            ->columns([
                TextColumn::make('scope_level')
                    ->label('Level')
                    ->formatStateUsing(fn (?string $state): string => static::scopeOptions()[$state] ?? (string) $state)
                    ->weight('bold'),
                TextColumn::make('target')
                    ->label('Berlaku untuk')
                    ->state(fn (SystemSetting $record): string => static::targetName($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $query) use ($search): void {
                        foreach (['badanusaha', 'division', 'region', 'cluster'] as $relation) {
                            $query->orWhereHas($relation, fn (Builder $q) => $q->where('name', 'like', "%{$search}%"));
                        }
                    })),
                TextColumn::make('badanusaha.name')
                    ->label('Badan Usaha')
                    ->badge()
                    ->color('primary')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('allow_register_visit')
                    ->label('Visit LEAD/NOO')
                    ->state(fn (SystemSetting $record) => $record->allow_register_visit)
                    ->formatStateUsing(fn ($state): string => $state ? 'Diizinkan' : 'Tidak')
                    ->placeholder('Ikuti level di atas')
                    ->color(fn ($state): ?string => $inherited($state) ? 'gray' : null),
                TextColumn::make('plan_visit_min_days')
                    ->label('Min. plan visit')
                    ->formatStateUsing(fn ($state): string => $state.' hari')
                    ->placeholder('Ikuti level di atas'),
                TextColumn::make('default_register_radius')
                    ->label('Radius')
                    ->formatStateUsing(fn ($state): string => $state.' m')
                    ->placeholder('Ikuti level di atas'),
                TextColumn::make('plan_cutoff')
                    ->label('Batas buat plan mingguan')
                    ->state(fn (SystemSetting $record): ?string => static::cutoffColumnState($record))
                    ->placeholder('Ikuti level di atas')
                    ->toggleable(),
                TextColumn::make('register_attributes_count')
                    ->label('Atribut')
                    ->badge()
                    ->color('warning'),
                TextColumn::make('updated_at')
                    ->date('d M Y')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->deferLoading()
            ->filters([
                SelectFilter::make('scope_level')
                    ->label('Level')
                    ->options(static::scopeOptions()),
            ])
            ->recordActions([
                static::configureFormAction(EditAction::make()),
                DeleteAction::make()
                    ->requiresConfirmation()
                    ->modalHeading('Hapus System Setting')
                    ->modalDescription(fn (SystemSetting $record): string => static::deleteDescription($record)),
            ]);
    }

    /**
     * Shared by the page's create action and the table's edit action.
     */
    public static function configureFormAction(\Filament\Actions\CreateAction|EditAction $action): \Filament\Actions\CreateAction|EditAction
    {
        if ($action instanceof EditAction) {
            $action->mutateRecordDataUsing(fn (array $data, SystemSetting $record): array => static::withGlobalDefaults($data, $record));
        }

        return $action
            ->slideOver()
            ->modalWidth('md')
            ->mutateDataUsing(fn (array $data, ?SystemSetting $record = null): array => static::normalizeRuleData($data, $record));
    }

    /**
     * Null (shown as "Ikuti level di atas") when a lower level sets neither part.
     * Global has no level above it: it shows its value, "Rabu 17.00 (bawaan)"
     * when it sets nothing itself.
     */
    public static function cutoffColumnState(SystemSetting $record): ?string
    {
        $setsNothing = $record->plan_cutoff_day === null && $record->plan_cutoff_time === null;

        if ($record->scope_level === SystemSetting::SCOPE_GLOBAL) {
            return static::cutoffSummary($record).($setsNothing ? ' (bawaan)' : '');
        }

        return $setsNothing ? null : static::cutoffSummary($record);
    }

    /** "Rabu 17.00", taking a value the row leaves empty from the level above. */
    protected static function cutoffSummary(SystemSetting $record): string
    {
        $resolver = app(SystemSettingResolver::class);

        return static::formatRuleValue('plan_cutoff_day', $resolver->effectiveForSetting($record, 'plan_cutoff_day')['value'] ?? self::FALLBACKS['plan_cutoff_day'])
            .' '.static::formatRuleValue('plan_cutoff_time', $resolver->effectiveForSetting($record, 'plan_cutoff_time')['value'] ?? self::FALLBACKS['plan_cutoff_time']);
    }

    /**
     * Record values as the edit form expects them.
     *
     * A Global row saved before a rule existed holds NULL for it; the form shows
     * the system default instead, so an unrelated edit can be saved as is.
     * Booleans become '1'/'0': the form treats a `false` state as empty and
     * puts the field default ("Ikuti level di atas") in its place.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withGlobalDefaults(array $data, SystemSetting $record): array
    {
        if ($record->scope_level === SystemSetting::SCOPE_GLOBAL) {
            foreach (self::FALLBACKS as $field => $default) {
                $data[$field] ??= $default;
            }
        }

        foreach (['allow_register_visit', 'report_include_registers'] as $field) {
            if (is_bool($data[$field] ?? null)) {
                $data[$field] = $data[$field] ? '1' : '0';
            }
        }

        return $data;
    }

    protected static function targetName(SystemSetting $record): string
    {
        return match ($record->scope_level) {
            SystemSetting::SCOPE_CLUSTER => $record->cluster?->name ?? '-',
            SystemSetting::SCOPE_REGION => $record->region?->name ?? '-',
            SystemSetting::SCOPE_DIVISION => $record->division?->name ?? '-',
            SystemSetting::SCOPE_BADANUSAHA => $record->badanusaha?->name ?? '-',
            default => 'Semua',
        };
    }

    protected static function deleteDescription(SystemSetting $record): string
    {
        if ($record->scope_level === SystemSetting::SCOPE_GLOBAL) {
            return 'Aturan Global dan atributnya akan dihapus. Level tanpa aturan sendiri akan memakai bawaan sistem: visit LEAD/NOO tidak diizinkan, minimal 3 hari, radius 100 m, batas buat plan mingguan Rabu 17.00, LEAD/NOO dihitung di laporan, status Tercapai >= 90% dan Siap-siap >= 70%, porsi plan hijau >= 70% dan kuning >= 50%.';
        }

        return 'Aturan '.SystemSettingResolver::scopeLabel($record).' dan atributnya akan dihapus. Level ini akan kembali mengikuti level di atasnya.';
    }

    /**
     * @return array<string, string>
     */
    protected static function scopeOptionsForForm(string $operation): array
    {
        $options = static::scopeOptionsForCurrentUser();

        if ($operation === 'create' && SystemSetting::query()->where('scope_level', SystemSetting::SCOPE_GLOBAL)->exists()) {
            unset($options[SystemSetting::SCOPE_GLOBAL]);
        }

        return $options;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['badanusaha', 'division', 'region', 'cluster']);

        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        if (! $user || ! $user->role) {
            return $query->whereRaw('1 = 0');
        }

        $scopeLevel = strtolower((string) $user->role->organizational_scope_level);

        if ($scopeLevel === 'all') {
            return $query;
        }

        $ids = $user->getOrganizationalIds();
        $badanUsahaIds = $ids['badanusaha'] ?? [];
        $divisionIds = $ids['divisi'] ?? [];
        $regionIds = $ids['region'] ?? [];
        $clusterIds = $ids['cluster'] ?? [];

        $hasAnyAssignment = $badanUsahaIds !== [] || $divisionIds !== [] || $regionIds !== [] || $clusterIds !== [];
        if (! $hasAnyAssignment) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $scopeQuery) use ($scopeLevel, $badanUsahaIds, $divisionIds, $regionIds, $clusterIds): void {
            if ($scopeLevel === 'badanusaha') {
                if ($badanUsahaIds !== []) {
                    $scopeQuery->whereIn('system_settings.badanusaha_id', $badanUsahaIds);
                } else {
                    $scopeQuery->whereRaw('1 = 0');
                }

                return;
            }

            if ($badanUsahaIds !== []) {
                $scopeQuery->orWhere(function (Builder $query) use ($badanUsahaIds): void {
                    $query
                        ->where('system_settings.scope_level', SystemSetting::SCOPE_BADANUSAHA)
                        ->whereIn('system_settings.badanusaha_id', $badanUsahaIds);
                });
            }

            if ($divisionIds !== []) {
                $scopeQuery->orWhereIn('system_settings.division_id', $divisionIds);
            }

            if (in_array($scopeLevel, ['region', 'cluster'], true) && $regionIds !== []) {
                $scopeQuery->orWhereIn('system_settings.region_id', $regionIds);
            }

            if ($scopeLevel === 'cluster' && $clusterIds !== []) {
                $scopeQuery->orWhereIn('system_settings.cluster_id', $clusterIds);
            }
        });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSystemSettings::route('/'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function scopeOptions(): array
    {
        return [
            SystemSetting::SCOPE_GLOBAL => 'Global',
            SystemSetting::SCOPE_BADANUSAHA => 'Badan Usaha',
            SystemSetting::SCOPE_DIVISION => 'Divisi',
            SystemSetting::SCOPE_REGION => 'Region',
            SystemSetting::SCOPE_CLUSTER => 'Cluster',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function scopeOptionsForCurrentUser(): array
    {
        $allScopes = static::scopeOptions();

        /** @var \App\Models\User|null $user */
        $user = Auth::user();
        $scopeLevel = strtolower((string) ($user?->role?->organizational_scope_level ?? ''));

        $allowedScopeKeys = match ($scopeLevel) {
            'all' => [
                SystemSetting::SCOPE_GLOBAL,
                SystemSetting::SCOPE_BADANUSAHA,
                SystemSetting::SCOPE_DIVISION,
                SystemSetting::SCOPE_REGION,
                SystemSetting::SCOPE_CLUSTER,
            ],
            'badanusaha' => [
                SystemSetting::SCOPE_BADANUSAHA,
                SystemSetting::SCOPE_DIVISION,
                SystemSetting::SCOPE_REGION,
                SystemSetting::SCOPE_CLUSTER,
            ],
            'divisi' => [
                SystemSetting::SCOPE_DIVISION,
                SystemSetting::SCOPE_REGION,
                SystemSetting::SCOPE_CLUSTER,
            ],
            'region' => [
                SystemSetting::SCOPE_REGION,
                SystemSetting::SCOPE_CLUSTER,
            ],
            'cluster' => [
                SystemSetting::SCOPE_CLUSTER,
            ],
            default => [],
        };

        return array_intersect_key($allScopes, array_flip($allowedScopeKeys));
    }
}
