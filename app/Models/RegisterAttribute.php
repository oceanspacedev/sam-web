<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A custom field shown on the mobile register form.
 *
 * Definitions hang off a SystemSetting, so they follow the same hierarchy
 * (global → badan usaha → division → region → cluster). Every level in the
 * chain contributes its attributes; a more specific level overrides an
 * attribute with the same `key`, and `is_active = false` hides it.
 */
class RegisterAttribute extends Model
{
    public const TYPE_TEXT = 'text';

    public const TYPE_TEXTAREA = 'textarea';

    public const TYPE_NUMBER = 'number';

    public const TYPE_SELECT = 'select';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_DATE = 'date';

    public const TYPE_IMAGE = 'image';

    public const REQUIREMENT_HIDDEN = 'hidden';

    public const REQUIREMENT_OPTIONAL = 'optional';

    public const REQUIREMENT_REQUIRED = 'required';

    public const REGISTER_LEAD = 'LEAD';

    public const REGISTER_NOO = 'NOO';

    protected $guarded = ['id'];

    protected $casts = [
        'options' => 'array',
        'is_active' => 'boolean',
        'min_value' => 'integer',
        'max_value' => 'integer',
        'sort_order' => 'integer',
    ];

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            self::TYPE_TEXT => 'Teks singkat',
            self::TYPE_TEXTAREA => 'Teks panjang',
            self::TYPE_NUMBER => 'Angka',
            self::TYPE_SELECT => 'Pilihan',
            self::TYPE_BOOLEAN => 'Ya / Tidak',
            self::TYPE_DATE => 'Tanggal',
            self::TYPE_IMAGE => 'Foto / Dokumen',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function requirementOptions(): array
    {
        return [
            self::REQUIREMENT_HIDDEN => 'Tidak tampil',
            self::REQUIREMENT_OPTIONAL => 'Opsional',
            self::REQUIREMENT_REQUIRED => 'Wajib',
        ];
    }

    public function systemSetting(): BelongsTo
    {
        return $this->belongsTo(SystemSetting::class);
    }

    /**
     * hidden | optional | required for a register type (LEAD or NOO).
     */
    public function requirementFor(string $registerType): string
    {
        $value = strtoupper($registerType) === self::REGISTER_LEAD
            ? $this->lead_requirement
            : $this->noo_requirement;

        return in_array($value, [self::REQUIREMENT_HIDDEN, self::REQUIREMENT_OPTIONAL, self::REQUIREMENT_REQUIRED], true)
            ? $value
            : self::REQUIREMENT_OPTIONAL;
    }

    public function isVisibleFor(string $registerType): bool
    {
        return $this->requirementFor($registerType) !== self::REQUIREMENT_HIDDEN;
    }

    public function isRequiredFor(string $registerType): bool
    {
        return $this->requirementFor($registerType) === self::REQUIREMENT_REQUIRED;
    }

    /**
     * Options as a clean list of strings.
     *
     * @return list<string>
     */
    public function optionList(): array
    {
        return collect($this->options ?? [])
            ->map(fn ($option) => is_array($option) ? ($option['value'] ?? $option['label'] ?? null) : $option)
            ->filter(fn ($option) => is_scalar($option) && trim((string) $option) !== '')
            ->map(fn ($option) => trim((string) $option))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Shape shared with the mobile app (`RegisterAttributeDefinition`),
     * resolved for one register type.
     *
     * @return array<string, mixed>
     */
    public function toDefinition(string $registerType): array
    {
        $leadVisible = $this->isVisibleFor(self::REGISTER_LEAD);
        $nooVisible = $this->isVisibleFor(self::REGISTER_NOO);

        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'options' => $this->type === self::TYPE_SELECT ? $this->optionList() : [],
            'is_required' => $this->isRequiredFor($registerType),
            'applies_to' => $leadVisible && $nooVisible ? 'both' : ($nooVisible ? self::REGISTER_NOO : self::REGISTER_LEAD),
            'placeholder' => $this->placeholder,
            'helper_text' => $this->helper_text,
            'suffix' => $this->suffix,
            'min' => $this->min_value,
            'max' => $this->max_value,
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
