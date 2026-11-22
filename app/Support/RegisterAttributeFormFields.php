<?php

namespace App\Support;

use App\Models\Register;
use App\Models\RegisterAttribute;
use App\Services\FilenameGeneratorService;
use App\Services\RegisterAttributeService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Custom register attributes (System Settings → Atribut Register) as
 * Filament fields on the admin register form, so the admin form asks for
 * the same extra fields as the mobile app for the selected hierarchy/type.
 *
 * Values live under `attribute_values.{key}` in the form state and are
 * turned into the `custom_attributes` snapshot by the create/edit pages.
 */
class RegisterAttributeFormFields
{
    public const STATE_KEY = 'attribute_values';

    public static function section(): Section
    {
        return Section::make('Atribut Tambahan')
            ->description('Field tambahan dari System Settings untuk struktur organisasi dan tipe yang dipilih.')
            ->visible(fn (Get $get): bool => self::resolveFromGet($get)->isNotEmpty())
            ->schema(fn (Get $get): array => [
                // The fields are named by key inside a group bound to
                // `attribute_values`, not as dotted `attribute_values.{key}`:
                // FileUpload validates its files under its own name, and a
                // dotted name makes that per-file validation match nothing.
                Group::make(self::fields(self::resolveFromGet($get), (string) ($get('type') ?: RegisterAttribute::REGISTER_NOO)))
                    ->statePath(self::STATE_KEY)
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @return Collection<int, RegisterAttribute>
     */
    public static function resolveFromGet(Get $get): Collection
    {
        return self::resolve([
            'badanusaha_id' => $get('badanusaha_id'),
            'divisi_id' => $get('divisi_id'),
            'region_id' => $get('region_id'),
            'cluster_id' => $get('cluster_id'),
            'type' => $get('type'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, RegisterAttribute>
     */
    public static function resolve(array $data): Collection
    {
        $id = fn (string $key): ?int => filled($data[$key] ?? null) ? (int) $data[$key] : null;

        return app(RegisterAttributeService::class)->resolveForIds(
            $id('badanusaha_id'),
            $id('divisi_id'),
            $id('region_id'),
            $id('cluster_id'),
            strtoupper((string) ($data['type'] ?? '')) === RegisterAttribute::REGISTER_LEAD
                ? RegisterAttribute::REGISTER_LEAD
                : RegisterAttribute::REGISTER_NOO,
        );
    }

    /**
     * Moves `attribute_values` out of the form data into `custom_attributes`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyToData(array $data, ?Register $record = null): array
    {
        $values = $data[self::STATE_KEY] ?? [];
        unset($data[self::STATE_KEY]);

        $data['custom_attributes'] = app(RegisterAttributeService::class)->snapshotFromFormValues(
            self::resolve($data),
            is_array($values) ? $values : [],
            $record?->custom_attributes,
        );

        return $data;
    }

    /**
     * Stored snapshot values as form state, for the edit form.
     *
     * Only values for attributes defined for the record's hierarchy (either
     * register type) are filled, each in the state shape of its field
     * (a FileUpload holds [uuid => path], not the bare path). Values that no
     * longer fit their current definition (type changed, option removed, out
     * of range) are left out, so they neither block an unrelated save nor get
     * cast into something else; snapshotFromFormValues() keeps them stored.
     * normalizeState() brings in values for attributes that only appear
     * after a live change of type or hierarchy.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fillData(array $data, Register $record): array
    {
        $service = app(RegisterAttributeService::class);
        $stored = $service->filledEntries($record->custom_attributes);
        $definitions = self::resolve([...$data, 'type' => RegisterAttribute::REGISTER_LEAD])
            ->merge(self::resolve([...$data, 'type' => RegisterAttribute::REGISTER_NOO]))
            ->keyBy('key');

        $state = [];

        foreach ($definitions as $key => $attribute) {
            if (isset($stored[$key]) && $service->storedValueFits($attribute, $stored[$key])) {
                $state[$key] = self::formState($attribute->type, $stored[$key]['value']);
            }
        }

        $data[self::STATE_KEY] = $state;

        return $data;
    }

    /**
     * Brings `attribute_values` in line with the fields shown after a live
     * change of type or hierarchy.
     *
     * Filament hydrates a field's state only when the form is filled, so a
     * field that appears later keeps whatever raw value is in the state; a
     * FileUpload given a bare path string fails as soon as it renders or
     * saves. For every attribute now shown, a value the admin has not
     * changed (empty, or still the stored one) is taken again from the
     * stored snapshot when it fits the attribute's definition here, and left
     * empty otherwise (snapshotFromFormValues() then keeps it stored). Values
     * the admin entered are only reshaped for the field.
     */
    public static function normalizeState(Get $get, Set $set, ?Register $record = null): void
    {
        $service = app(RegisterAttributeService::class);
        $stored = $service->filledEntries($record?->custom_attributes);
        $values = $get(self::STATE_KEY);
        $values = is_array($values) ? $values : [];

        foreach (self::resolveFromGet($get) as $attribute) {
            $key = $attribute->key;
            $current = $values[$key] ?? null;
            $entry = $stored[$key] ?? null;

            if ($entry !== null && (self::isEmptyState($current) || self::matchesStored($current, $entry['value']))) {
                $normalized = $service->storedValueFits($attribute, $entry)
                    ? self::formState($attribute->type, $entry['value'])
                    : self::formState($attribute->type, null);
            } else {
                $normalized = self::formState($attribute->type, $current);
            }

            if (! self::sameState($normalized, $current)) {
                $set(self::STATE_KEY.'.'.$key, $normalized);
            }
        }
    }

    /**
     * A value in the state shape of a field of the given attribute type: a
     * FileUpload holds an array of files, other fields a scalar.
     */
    protected static function formState(string $type, mixed $value): mixed
    {
        if ($type === RegisterAttribute::TYPE_IMAGE) {
            if (is_array($value)) {
                return array_filter($value, fn ($file): bool => $file instanceof TemporaryUploadedFile || (is_string($file) && filled($file)));
            }

            return is_string($value) && filled($value) ? [(string) Str::uuid() => $value] : [];
        }

        return is_array($value) ? null : $value;
    }

    protected static function isEmptyState(mixed $state): bool
    {
        return $state === null || $state === [] || (is_string($state) && trim($state) === '');
    }

    /**
     * Whether a form state still holds the stored value, allowing for the
     * field's own representation (1 for true, "Y-m-d H:i:s" for a date,
     * [uuid => path] for an image, 5.0 for 5).
     */
    protected static function matchesStored(mixed $state, mixed $stored): bool
    {
        if (is_array($state)) {
            $state = collect($state)->first(fn ($file): bool => is_string($file));
        }

        if (! is_scalar($state) || ! is_scalar($stored)) {
            return false;
        }

        $state = is_bool($state) ? ($state ? '1' : '0') : (string) $state;
        $stored = is_bool($stored) ? ($stored ? '1' : '0') : (string) $stored;

        return $state === $stored || ($stored !== '' && str_starts_with($state, $stored.' '));
    }

    /**
     * Equal states; image states compare their files, not the generated keys.
     */
    protected static function sameState(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            return array_values($a) == array_values($b);
        }

        return $a === $b;
    }

    /**
     * @param  Collection<int, RegisterAttribute>  $attributes
     * @return list<Field>
     */
    protected static function fields(Collection $attributes, string $registerType): array
    {
        return $attributes
            ->map(fn (RegisterAttribute $attribute): Field => self::field($attribute, $registerType))
            ->values()
            ->all();
    }

    protected static function field(RegisterAttribute $attribute, string $registerType): Field
    {
        $name = $attribute->key;

        $field = match ($attribute->type) {
            RegisterAttribute::TYPE_TEXTAREA => Textarea::make($name)
                ->minLength($attribute->min_value)
                ->maxLength($attribute->max_value ?? 2000)
                ->columnSpanFull(),
            RegisterAttribute::TYPE_NUMBER => TextInput::make($name)
                ->numeric()
                ->integer()
                ->minValue($attribute->min_value)
                ->maxValue($attribute->max_value),
            RegisterAttribute::TYPE_SELECT => Select::make($name)
                ->options(collect($attribute->optionList())->mapWithKeys(fn (string $option) => [$option => $option])->all())
                ->native(false),
            RegisterAttribute::TYPE_BOOLEAN => ToggleButtons::make($name)
                ->boolean('Ya', 'Tidak')
                ->inline(),
            RegisterAttribute::TYPE_DATE => DatePicker::make($name)
                ->format('Y-m-d')
                ->native(false),
            RegisterAttribute::TYPE_IMAGE => FileUpload::make($name)
                ->image()
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(RegisterAttributeService::IMAGE_MAX_KB)
                ->disk(StorageDisk::default())
                ->fetchFileInformation(false)
                ->getUploadedFileNameForStorageUsing(fn (UploadedFile $file): string => (new FilenameGeneratorService)->generate($file, 'register-attribute', Auth::id())),
            default => TextInput::make($name)
                ->minLength($attribute->min_value)
                ->maxLength($attribute->max_value ?? 255),
        };

        $field
            ->label($attribute->label)
            ->required($attribute->isRequiredFor($registerType))
            ->helperText($attribute->helper_text);

        if (method_exists($field, 'placeholder') && filled($attribute->placeholder)) {
            $field->placeholder($attribute->placeholder);
        }

        if (method_exists($field, 'suffix') && filled($attribute->suffix)) {
            $field->suffix($attribute->suffix);
        }

        return $field;
    }

    /**
     * NOO attribute fields for the admin LEAD → NOO upgrade action.
     *
     * @return list<Group>
     */
    public static function upgradeSchema(Register $record): array
    {
        $attributes = self::resolve([...$record->only(['badanusaha_id', 'divisi_id', 'region_id', 'cluster_id']), 'type' => RegisterAttribute::REGISTER_NOO]);

        if ($attributes->isEmpty()) {
            return [];
        }

        return [
            Group::make(self::fields($attributes, RegisterAttribute::REGISTER_NOO))
                ->statePath(self::STATE_KEY)
                ->columns(2)
                ->columnSpanFull(),
        ];
    }

    /**
     * Prefills the upgrade form with stored LEAD values that still fit the
     * current NOO definition.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fillUpgradeData(array $data, Register $record): array
    {
        $service = app(RegisterAttributeService::class);
        $attributes = self::resolve([...$record->only(['badanusaha_id', 'divisi_id', 'region_id', 'cluster_id']), 'type' => RegisterAttribute::REGISTER_NOO]);

        $data[self::STATE_KEY] = collect($service->entriesValidFor($attributes, $service->filledEntries($record->custom_attributes)))
            ->map(fn (array $entry) => $entry['value'])
            ->all();

        return $data;
    }

    /**
     * `custom_attributes` after the admin upgrade action.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public static function upgradeAttributes(array $data, Register $record): ?array
    {
        $values = $data[self::STATE_KEY] ?? [];

        return app(RegisterAttributeService::class)->snapshotFromFormValues(
            self::resolve([...$record->only(['badanusaha_id', 'divisi_id', 'region_id', 'cluster_id']), 'type' => RegisterAttribute::REGISTER_NOO]),
            is_array($values) ? $values : [],
            $record->custom_attributes,
        );
    }
}
