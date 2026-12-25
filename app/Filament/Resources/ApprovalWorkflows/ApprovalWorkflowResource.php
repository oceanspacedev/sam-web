<?php

namespace App\Filament\Resources\ApprovalWorkflows;

use App\Enums\OutletRequestType;
use App\Filament\Resources\ApprovalWorkflows\Pages\ManageApprovalWorkflows;
use App\Models\ApprovalRequestStep;
use App\Models\ApprovalWorkflow;
use App\Models\Role;
use App\Models\User;
use App\Support\OrganizationalHierarchyOptions;
use App\Support\SalesHierarchy;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ApprovalWorkflowResource extends Resource
{
    protected static ?string $model = ApprovalWorkflow::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Jalur Persetujuan';

    protected static ?string $modelLabel = 'Jalur Persetujuan';

    protected static ?string $pluralModelLabel = 'Jalur Persetujuan';

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Select::make('request_type')
                    ->label('Jenis pengajuan')
                    ->options(OutletRequestType::options())
                    ->required()
                    ->native(false)
                    ->rule(fn (Get $get, ?ApprovalWorkflow $record): Closure => self::uniqueRule($get, $record)),
                Select::make('badanusaha_id')
                    ->label('Badan usaha')
                    ->placeholder('Semua badan usaha')
                    ->options(fn (): array => OrganizationalHierarchyOptions::badanUsaha(self::user()))
                    ->required(fn (): bool => ! self::fullAccess())
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('divisi_id', null)),
                Select::make('divisi_id')
                    ->label('Divisi')
                    ->placeholder('Semua divisi')
                    ->options(fn (Get $get): array => OrganizationalHierarchyOptions::division($get('badanusaha_id') ? (int) $get('badanusaha_id') : null, self::user()))
                    ->disabled(fn (Get $get): bool => blank($get('badanusaha_id')))
                    ->required(fn (): bool => ! self::fullAccess()),
                Toggle::make('is_active')
                    ->label('Aktif')
                    ->default(true),
                Repeater::make('steps')
                    ->label('Urutan pemeriksa')
                    ->helperText('Tahap atasan jatuh ke atasan pengaju sendiri menurut TM, atau atasan berikutnya kalau tingkat itu tidak ada. Kalau jalur berhenti di tingkat pengaju sendiri, perubahannya langsung berlaku dan tercatat atas namanya. Setelah '.ApprovalRequestStep::ESCALATION_DAYS.' hari tanpa keputusan, atasan berikutnya juga bisa memutuskan. Tanpa jalur di sini, pengajuan diputuskan TM pengaju, dan NOO oleh AR.')
                    ->simple(
                        Select::make('role_id')
                            ->label('Role')
                            ->options(fn (): array => self::roleOptions())
                            ->required()
                            ->distinct(),
                    )
                    ->rule(fn (Get $get): Closure => self::nooNeedsOfficeRule($get))
                    ->minItems(1)
                    ->reorderable()
                    ->defaultItems(1),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('request_type')
                    ->label('Jenis')
                    ->formatStateUsing(fn (string $state): string => OutletRequestType::tryFrom($state)?->label() ?? $state)
                    ->badge()
                    ->sortable(),
                TextColumn::make('badanusaha.name')
                    ->label('Badan usaha')
                    ->placeholder('Semua'),
                TextColumn::make('divisi.name')
                    ->label('Divisi')
                    ->placeholder('Semua'),
                TextColumn::make('route')
                    ->label('Urutan pemeriksa')
                    ->state(fn (ApprovalWorkflow $record): string => $record->steps->map(fn ($step) => $step->role?->name ?? 'Role #'.$step->role_id)->implode(' → ')),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label('Diubah')
                    ->dateTime('d M Y H:i')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('request_type')
            ->filters([
                SelectFilter::make('request_type')
                    ->label('Jenis')
                    ->options(OutletRequestType::options()),
            ])
            ->recordActions([
                EditAction::make()
                    ->slideOver()
                    ->modalWidth('md')
                    ->mutateRecordDataUsing(fn (array $data, ApprovalWorkflow $record): array => [
                        ...$data,
                        'steps' => $record->steps->pluck('role_id')->all(),
                    ])
                    ->using(fn (ApprovalWorkflow $record, array $data): ApprovalWorkflow => self::save($data, $record)),
                DeleteAction::make(),
            ]);
    }

    public static function save(array $data, ?ApprovalWorkflow $workflow = null): ApprovalWorkflow
    {
        return DB::transaction(function () use ($data, $workflow): ApprovalWorkflow {
            $workflow ??= new ApprovalWorkflow;
            $workflow->fill([
                'request_type' => $data['request_type'],
                'badanusaha_id' => $data['badanusaha_id'] ?? null,
                'divisi_id' => filled($data['badanusaha_id'] ?? null) ? ($data['divisi_id'] ?? null) : null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ])->save();

            $workflow->steps()->delete();

            foreach (array_values($data['steps'] ?? []) as $index => $roleId) {
                $workflow->steps()->create(['position' => $index + 1, 'role_id' => $roleId]);
            }

            return $workflow->load('steps.role');
        });
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['badanusaha', 'divisi', 'steps.role']);

        if (self::fullAccess()) {
            return $query;
        }

        return $query->whereIn('badanusaha_id', OrganizationalHierarchyOptions::badanUsahaQuery(self::user(), false)->select('badan_usahas.id'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageApprovalWorkflows::route('/'),
        ];
    }

    private static function uniqueRule(Get $get, ?ApprovalWorkflow $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
            $badanUsahaId = $get('badanusaha_id') ?: null;
            $divisiId = $badanUsahaId ? ($get('divisi_id') ?: null) : null;

            $taken = ApprovalWorkflow::query()
                ->where('request_type', $value)
                ->when($badanUsahaId, fn (Builder $query) => $query->where('badanusaha_id', $badanUsahaId), fn (Builder $query) => $query->whereNull('badanusaha_id'))
                ->when($divisiId, fn (Builder $query) => $query->where('divisi_id', $divisiId), fn (Builder $query) => $query->whereNull('divisi_id'))
                ->when($record, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
                ->exists();

            if ($taken) {
                $fail('Jalur untuk jenis, badan usaha, dan divisi ini sudah ada. Ubah jalur tersebut.');
            }
        };
    }

    /**
     * Only roles that can decide: those that lead someone, from the lowest
     * level up, and those with the permission.
     *
     * @return array<string, array<int, string>>
     */
    private static function roleOptions(): array
    {
        $hierarchy = app(SalesHierarchy::class);
        [$byArea, $levels] = Role::query()->with('permissions')->withExists('children')->orderBy('name')->get()
            ->partition(fn (Role $role): bool => $role->decidesByArea());

        return array_filter([
            'Atasan pengaju (menurut TM)' => $levels
                ->whereIn('id', $hierarchy->leadingRoleIds())
                ->sortByDesc(fn (Role $role): int => count($hierarchy->roleLine((int) $role->id)))
                ->pluck('name', 'id')->all(),
            'Semua pemegang peran di wilayahnya' => $byArea->pluck('name', 'id')->all(),
        ]);
    }

    /** AR sets the code and limit of a NOO, so its route needs a step outside the reporting line. */
    private static function nooNeedsOfficeRule(Get $get): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            $roles = Role::query()->findMany(collect($value)->flatten()->filter());

            if ($get('request_type') === OutletRequestType::Noo->value
                && $roles->isNotEmpty()
                && $roles->doesntContain(fn (Role $role): bool => $role->decidesByArea())) {
                $fail('Jalur NOO perlu tahap AR, karena AR yang mengisi kode outlet dan limit.');
            }
        };
    }

    private static function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private static function fullAccess(): bool
    {
        return (bool) self::user()?->role?->hasFullAccess();
    }
}
