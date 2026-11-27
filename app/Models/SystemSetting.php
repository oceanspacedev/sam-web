<?php

namespace App\Models;

use App\Services\SystemSettingResolver;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SystemSetting extends Model
{
    use HasFactory;

    public const SCOPE_GLOBAL = 'global';

    public const SCOPE_BADANUSAHA = 'badanusaha';

    public const SCOPE_DIVISION = 'division';

    public const SCOPE_REGION = 'region';

    public const SCOPE_CLUSTER = 'cluster';

    protected $guarded = [
        'id',
    ];

    protected $casts = [
        'allow_register_visit' => 'boolean',
        'default_register_radius' => 'integer',
        'plan_visit_min_days' => 'integer',
        'plan_cutoff_day' => 'integer',
        'report_include_registers' => 'boolean',
        'report_status_success_min' => 'integer',
        'report_status_warning_min' => 'integer',
        'report_porsi_success_min' => 'integer',
        'report_porsi_warning_min' => 'integer',
    ];

    /**
     * Rule values that may be NULL ("follow the parent level").
     */
    public const RULE_FIELDS = [
        'allow_register_visit',
        'default_register_radius',
        'plan_visit_min_days',
        ...self::PLAN_VISIT_FIELDS,
    ];

    /**
     * Weekly plan creation deadline and Plan Visit report rules (see App\Support\PlanVisitSettings).
     */
    public const PLAN_VISIT_FIELDS = [
        'plan_cutoff_day',
        'plan_cutoff_time',
        'report_include_registers',
        'report_status_success_min',
        'report_status_warning_min',
        'report_porsi_success_min',
        'report_porsi_warning_min',
    ];

    public const GLOBAL_DEFAULTS = [
        'allow_register_visit' => false,
        'default_register_radius' => 100,
        'plan_visit_min_days' => 3,
        // Rabu (0 = Senin) 17:00: the deadline for creating weekly plans of the running week.
        'plan_cutoff_day' => 2,
        'plan_cutoff_time' => '17:00',
        'report_include_registers' => true,
        // Tercapai >= 90, Siap-siap >= 70, else Perlu perhatian.
        'report_status_success_min' => 90,
        'report_status_warning_min' => 70,
        // Porsi plan: green >= 70, amber >= 50, else red.
        'report_porsi_success_min' => 70,
        'report_porsi_warning_min' => 50,
    ];

    protected static function booted(): void
    {
        // Global is the base level: it always holds a value for every rule,
        // the same defaults the resolver falls back to when nothing is set.
        static::saving(function (self $setting): void {
            if ($setting->scope_level !== self::SCOPE_GLOBAL) {
                return;
            }

            foreach (self::GLOBAL_DEFAULTS as $field => $default) {
                if ($setting->{$field} === null) {
                    $setting->{$field} = $default;
                }
            }
        });

        $flush = function (): void {
            if (app()->resolved(SystemSettingResolver::class)) {
                app(SystemSettingResolver::class)->flush();
            }
        };

        static::saved($flush);
        static::deleted($flush);
    }

    public function badanusaha(): BelongsTo
    {
        return $this->belongsTo(BadanUsaha::class)->withTrashed();
    }

    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'division_id')->withTrashed();
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class)->withTrashed();
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    public function registerAttributes(): HasMany
    {
        return $this->hasMany(RegisterAttribute::class)->orderBy('sort_order')->orderBy('id');
    }
}
