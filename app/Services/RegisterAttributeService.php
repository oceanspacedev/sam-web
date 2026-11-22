<?php

namespace App\Services;

use App\Models\RegisterAttribute;
use App\Support\StorageDisk;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Custom register attributes: which ones apply to a hierarchy, how they are
 * validated, and how submitted values are stored and presented.
 *
 * The mobile app mirrors these rules in `register-attributes.ts`; keep both
 * in step when adding a type or a rule.
 */
class RegisterAttributeService
{
    public const INPUT_PREFIX = 'attributes';

    public const IMAGE_MAX_KB = 10240;

    /**
     * Sent by app releases that know about custom attributes. Older releases
     * send neither this header nor `attributes`, so required attributes are
     * not enforced for them: they could not fill them in and would be stuck.
     */
    public const APP_VERSION_HEADER = 'X-App-Version';

    public function __construct(
        protected SystemSettingResolver $systemSettings,
        protected FileUploadService $fileUpload,
    ) {}

    /**
     * Attributes shown for a hierarchy and register type, merged across
     * levels by key and ordered by `sort_order`. Inactive overrides remove
     * inherited attributes; `hidden` for the type leaves them out.
     *
     * @return Collection<int, RegisterAttribute>
     */
    public function resolveForIds(
        ?int $badanusahaId,
        ?int $divisionId,
        ?int $regionId,
        ?int $clusterId,
        string $registerType = RegisterAttribute::REGISTER_NOO,
    ): Collection {
        $chain = $this->systemSettings->resolveChainForIds($badanusahaId, $divisionId, $regionId, $clusterId);

        if ($chain === []) {
            return collect();
        }

        $settingIds = array_map(fn ($setting) => $setting->id, $chain);
        $levelBySettingId = array_flip($settingIds);

        $merged = RegisterAttribute::query()
            ->whereIn('system_setting_id', $settingIds)
            ->get()
            ->sortBy(fn (RegisterAttribute $attribute) => $levelBySettingId[$attribute->system_setting_id])
            ->reduce(function (array $carry, RegisterAttribute $attribute): array {
                $carry[$attribute->key] = $attribute;

                return $carry;
            }, []);

        return collect($merged)
            ->filter(fn (RegisterAttribute $attribute) => $attribute->is_active && $attribute->isVisibleFor($registerType))
            ->sortBy([
                fn (RegisterAttribute $a, RegisterAttribute $b) => $a->sort_order <=> $b->sort_order,
                fn (RegisterAttribute $a, RegisterAttribute $b) => strcmp($a->label, $b->label),
            ])
            ->values();
    }

    /**
     * Attributes a scope inherits from the levels above it, merged by key
     * (most specific wins), including inactive overrides, with their source.
     *
     * @return Collection<string, array{attribute: RegisterAttribute, source: \App\Models\SystemSetting}>
     */
    public function inheritedForScope(?string $scope, ?int $badanusahaId, ?int $divisionId, ?int $regionId, ?int $clusterId): Collection
    {
        $chain = $this->systemSettings->parentChainFor($scope, $badanusahaId, $divisionId, $regionId, $clusterId);

        if ($chain === []) {
            return collect();
        }

        $sources = collect($chain)->keyBy('id');
        $level = array_flip(array_map(fn ($setting) => $setting->id, $chain));

        return RegisterAttribute::query()
            ->whereIn('system_setting_id', $sources->keys())
            ->get()
            ->sortBy(fn (RegisterAttribute $attribute) => $level[$attribute->system_setting_id])
            ->reduce(function (Collection $carry, RegisterAttribute $attribute) use ($sources): Collection {
                return $carry->put($attribute->key, [
                    'attribute' => $attribute,
                    'source' => $sources->get($attribute->system_setting_id),
                ]);
            }, collect())
            ->sortBy(fn (array $item) => [$item['attribute']->sort_order, $item['attribute']->label]);
    }

    /**
     * Validation rules for `attributes.*`.
     *
     * Keys in `$alreadyFilled` (values stored earlier, e.g. while the
     * register was a LEAD) satisfy "required" without being sent again.
     *
     * With `$enforceRequired` false (a request from an app release that does
     * not know about attributes) every attribute is validated as optional.
     *
     * @param  Collection<int, RegisterAttribute>  $attributes
     * @param  list<string>  $alreadyFilled
     * @return array<string, array<int, mixed>>
     */
    public function rules(Collection $attributes, string $registerType, array $alreadyFilled = [], bool $enforceRequired = true): array
    {
        $rules = [];

        foreach ($attributes as $attribute) {
            $field = self::INPUT_PREFIX.'.'.$attribute->key;
            $required = $enforceRequired
                && $attribute->isRequiredFor($registerType)
                && ! in_array($attribute->key, $alreadyFilled, true);
            $base = [$required ? 'required' : 'nullable'];

            $rules[$field] = match ($attribute->type) {
                // Digits only, like the app; leading zeros ("03") are accepted and cast.
                RegisterAttribute::TYPE_NUMBER => array_merge($base, ['numeric', 'regex:/^-?\d+$/'],
                    $attribute->min_value !== null ? ['min:'.$attribute->min_value] : [],
                    $attribute->max_value !== null ? ['max:'.$attribute->max_value] : []),
                RegisterAttribute::TYPE_SELECT => array_merge($base, ['string', Rule::in($attribute->optionList())]),
                RegisterAttribute::TYPE_BOOLEAN => array_merge($base, ['boolean']),
                RegisterAttribute::TYPE_DATE => array_merge($base, ['date_format:Y-m-d']),
                RegisterAttribute::TYPE_IMAGE => array_merge($base, ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::IMAGE_MAX_KB]),
                default => array_merge($base, ['string'],
                    $attribute->min_value !== null ? ['min:'.$attribute->min_value] : [],
                    ['max:'.($attribute->max_value ?? ($attribute->type === RegisterAttribute::TYPE_TEXTAREA ? 2000 : 255))]),
            };
        }

        return $rules;
    }

    /**
     * @param  Collection<int, RegisterAttribute>  $attributes
     * @return array<string, string>
     */
    public function attributeNames(Collection $attributes): array
    {
        return $attributes
            ->mapWithKeys(fn (RegisterAttribute $attribute) => [self::INPUT_PREFIX.'.'.$attribute->key => $attribute->label])
            ->all();
    }

    /**
     * Whether the request comes from an app release that shows custom
     * attributes: it sends the app version header, or attribute values.
     */
    public function requestSupportsAttributes(Request $request): bool
    {
        return $request->hasHeader(self::APP_VERSION_HEADER) || $request->has(self::INPUT_PREFIX);
    }

    /**
     * Validates the request against the resolved attributes, uploads image
     * values and returns the snapshot to store in `custom_attributes`.
     *
     * Required attributes are only enforced for requests that support
     * attributes (see requestSupportsAttributes()); an older app release
     * submits as before, with no attribute values.
     *
     * With `$existing` (an upgrade from LEAD to NOO) the stored values are
     * kept and replaced by whatever the request sends again. Only those that
     * still fit their current definition count as filled for required
     * attributes; the others stay stored as they are until a new value comes.
     *
     * Uploaded paths are appended to `$uploadedPaths` so the caller can
     * remove them when the register fails to save.
     *
     * @param  Collection<int, RegisterAttribute>  $attributes
     * @param  list<string>  $uploadedPaths
     * @param  array<string, mixed>|null  $existing
     * @return array<string, array<string, mixed>>|null
     *
     * @throws ValidationException
     */
    public function collectFromRequest(
        Request $request,
        Collection $attributes,
        string $registerType,
        array &$uploadedPaths = [],
        ?array $existing = null,
    ): ?array {
        $snapshot = $this->filledEntries($existing);
        $filled = $this->entriesValidFor($attributes, $snapshot);

        // A field sent empty on purpose clears a value stored earlier (e.g. a
        // LEAD value removed in the upgrade form); it is then validated as unset.
        foreach ($attributes as $attribute) {
            $field = self::INPUT_PREFIX.'.'.$attribute->key;
            if ($attribute->type !== RegisterAttribute::TYPE_IMAGE
                && $request->has($field)
                && blank($request->input($field))) {
                unset($snapshot[$attribute->key], $filled[$attribute->key]);
            }
        }

        if ($attributes->isEmpty()) {
            return $snapshot === [] ? null : $snapshot;
        }

        $validated = Validator::make(
            $request->all(),
            $this->rules($attributes, $registerType, array_keys($filled), $this->requestSupportsAttributes($request)),
            [],
            $this->attributeNames($attributes),
        )->validate();

        $input = $validated[self::INPUT_PREFIX] ?? [];

        foreach ($attributes as $attribute) {
            $value = $attribute->type === RegisterAttribute::TYPE_IMAGE
                ? $request->file(self::INPUT_PREFIX.'.'.$attribute->key)
                : ($input[$attribute->key] ?? null);

            $value = $this->normalizeValue($attribute, $value, $uploadedPaths);

            if ($value === null) {
                continue;
            }

            $snapshot[$attribute->key] = array_filter([
                'label' => $attribute->label,
                'type' => $attribute->type,
                'value' => $value,
                'suffix' => $attribute->suffix,
            ], fn ($item) => $item !== null);
        }

        return $snapshot === [] ? null : $snapshot;
    }

    /**
     * Snapshot for `custom_attributes` from values already validated by a
     * form (the admin panel), where image values are stored file paths.
     *
     * Stored entries whose key is not in `$attributes` (e.g. an attribute
     * removed later) are kept; entries in `$attributes` are replaced. A
     * stored entry that no longer fits its definition is not put in the
     * form (see RegisterAttributeFormFields::fillData()), so an empty value
     * for it keeps it as stored instead of clearing it.
     *
     * @param  Collection<int, RegisterAttribute>  $attributes
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>|null  $existing
     * @return array<string, array<string, mixed>>|null
     */
    public function snapshotFromFormValues(Collection $attributes, array $values, ?array $existing = null): ?array
    {
        $snapshot = $this->filledEntries($existing);

        foreach ($attributes as $attribute) {
            $value = $values[$attribute->key] ?? null;

            if (is_array($value)) {
                $value = reset($value) ?: null;
            }

            if ($value === null || (is_string($value) && trim($value) === '')) {
                if (isset($snapshot[$attribute->key]) && $this->storedValueFits($attribute, $snapshot[$attribute->key])) {
                    unset($snapshot[$attribute->key]);
                }

                continue;
            }

            unset($snapshot[$attribute->key]);

            $value = match ($attribute->type) {
                RegisterAttribute::TYPE_NUMBER => (int) $value,
                RegisterAttribute::TYPE_BOOLEAN => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                default => trim((string) $value),
            };

            $snapshot[$attribute->key] = array_filter([
                'label' => $attribute->label,
                'type' => $attribute->type,
                'value' => $value,
                'suffix' => $attribute->suffix,
            ], fn ($item) => $item !== null);
        }

        return $snapshot === [] ? null : $snapshot;
    }

    /**
     * Drops stored entries that no longer fit the current definition of
     * their attribute: a different type (an old text value under a key that
     * is now an image) or a value the attribute no longer accepts (a removed
     * select option, a number now out of range). Such an entry must not count
     * as filled for a required attribute. Entries for keys outside
     * `$attributes` are kept as they are.
     *
     * @param  Collection<int, RegisterAttribute>  $attributes
     * @param  array<string, array<string, mixed>>  $entries
     * @return array<string, array<string, mixed>>
     */
    public function entriesValidFor(Collection $attributes, array $entries): array
    {
        $byKey = $attributes->keyBy('key');

        return array_filter($entries, function (array $entry, string|int $key) use ($byKey): bool {
            $attribute = $byKey->get((string) $key);

            return $attribute === null || $this->storedValueFits($attribute, $entry);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function storedValueFits(RegisterAttribute $attribute, array $entry): bool
    {
        if (($entry['type'] ?? RegisterAttribute::TYPE_TEXT) !== $attribute->type) {
            return false;
        }

        $value = $entry['value'] ?? null;

        return match ($attribute->type) {
            RegisterAttribute::TYPE_NUMBER => is_int($value)
                && ($attribute->min_value === null || $value >= $attribute->min_value)
                && ($attribute->max_value === null || $value <= $attribute->max_value),
            RegisterAttribute::TYPE_SELECT => is_string($value) && in_array($value, $attribute->optionList(), true),
            RegisterAttribute::TYPE_BOOLEAN => is_bool($value),
            RegisterAttribute::TYPE_DATE => is_string($value) && Carbon::canBeCreatedFromFormat($value, 'Y-m-d'),
            RegisterAttribute::TYPE_IMAGE => is_string($value) && trim($value) !== '',
            default => is_string($value) && trim($value) !== ''
                && ($attribute->min_value === null || mb_strlen($value) >= $attribute->min_value)
                && mb_strlen($value) <= ($attribute->max_value ?? ($attribute->type === RegisterAttribute::TYPE_TEXTAREA ? 2000 : 255)),
        };
    }

    /**
     * Stored entries that carry a value.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, array<string, mixed>>
     */
    public function filledEntries(?array $stored): array
    {
        return collect($stored ?? [])
            ->filter(fn ($entry) => is_array($entry) && array_key_exists('value', $entry) && $entry['value'] !== null && $entry['value'] !== '')
            ->all();
    }

    /**
     * Stored snapshot as the list the API and admin panel render.
     *
     * @return list<array<string, mixed>>
     */
    public function present(?array $stored): array
    {
        if (! $stored) {
            return [];
        }

        $items = [];

        foreach ($stored as $key => $entry) {
            if (! is_array($entry) || ! array_key_exists('value', $entry)) {
                continue;
            }

            $type = (string) ($entry['type'] ?? RegisterAttribute::TYPE_TEXT);
            $value = $entry['value'];

            $items[] = [
                'key' => (string) $key,
                'label' => (string) ($entry['label'] ?? $key),
                'type' => $type,
                'value' => $value,
                'suffix' => $entry['suffix'] ?? null,
                'display_value' => $this->displayValue($type, $value, $entry['suffix'] ?? null),
            ];
        }

        return $items;
    }

    public function displayValue(string $type, mixed $value, ?string $suffix = null): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        // Stored snapshots are trusted data, but older or hand-edited rows
        // can hold a value of another shape (an array, a date in another
        // format): show it as text rather than failing the whole page.
        if (is_array($value)) {
            $value = $type === RegisterAttribute::TYPE_IMAGE
                ? collect($value)->first(fn ($item): bool => is_string($item) && $item !== '')
                : collect($value)->flatten()->filter(fn ($item): bool => is_scalar($item))->implode(', ');

            if ($value === null || $value === '') {
                return '-';
            }
        }

        return match ($type) {
            RegisterAttribute::TYPE_BOOLEAN => (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value) ? 'Ya' : 'Tidak',
            RegisterAttribute::TYPE_DATE => $this->displayDate($value),
            RegisterAttribute::TYPE_IMAGE => is_string($value) ? StorageDisk::url($value) : '-',
            default => trim(($value === true ? 'Ya' : ($value === false ? 'Tidak' : (string) $value)).($suffix ? ' '.$suffix : '')),
        };
    }

    protected function displayDate(mixed $value): string
    {
        $value = (string) $value;

        if (Carbon::canBeCreatedFromFormat($value, 'Y-m-d')) {
            return Carbon::createFromFormat('!Y-m-d', $value)->translatedFormat('d M Y');
        }

        return $value;
    }

    /**
     * Image paths in a stored snapshot, for cleanup.
     *
     * @return list<string>
     */
    public function imagePaths(?array $stored): array
    {
        return collect($stored ?? [])
            ->filter(fn ($entry) => is_array($entry) && ($entry['type'] ?? null) === RegisterAttribute::TYPE_IMAGE && filled($entry['value'] ?? null))
            ->map(fn ($entry) => (string) $entry['value'])
            ->values()
            ->all();
    }

    /**
     * Fails the submission instead of recording an empty path when the
     * disk did not write the file (a disk with `throw => false`).
     */
    protected function storeImage(UploadedFile $file): string
    {
        $path = $this->fileUpload->uploadImageOptimized($file, 'register-attribute', [
            'allowed_mimes' => ['jpg', 'jpeg', 'png', 'webp'],
        ]);

        if ($path === '') {
            throw new \RuntimeException('Failed to store register attribute image');
        }

        return $path;
    }

    /**
     * @param  list<string>  $uploadedPaths
     */
    protected function normalizeValue(RegisterAttribute $attribute, mixed $value, array &$uploadedPaths): mixed
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return match ($attribute->type) {
            RegisterAttribute::TYPE_NUMBER => (int) $value,
            RegisterAttribute::TYPE_BOOLEAN => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            RegisterAttribute::TYPE_IMAGE => $value instanceof UploadedFile
                ? $uploadedPaths[] = $this->storeImage($value)
                : null,
            default => trim((string) $value),
        };
    }
}
