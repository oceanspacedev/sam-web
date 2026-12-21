<?php

namespace App\Models;

use App\Enums\LimitMode;
use App\Enums\OperationalStatus;
use App\Services\RegisterAttributeService;
use App\Support\OrganizationalEffectiveGrants;
use App\Traits\CleansUpMedia;
use App\Traits\HasOrganizationalScope;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Outlet extends Model
{
    use CleansUpMedia;
    use HasFactory;
    use HasOrganizationalScope;
    use SoftDeletes;

    protected $guarded = [
        'id',
    ];

    protected $attributes = [
        'operational_status' => 'ACTIVE',
        'limit_mode' => 'SHARED',
        'version' => 1,
    ];

    protected $casts = [
        'custom_attributes' => 'array',
        'last_reset_at' => 'datetime',
        'reset_count_yearly' => 'integer',
        'limit' => 'integer',
        'radius' => 'integer',
        'operational_status' => OperationalStatus::class,
        'limit_mode' => LimitMode::class,
        'version' => 'integer',
        'reopen_on' => 'date',
        'status_changed_at' => 'datetime',
    ];

    /**
     * Master columns whose change makes a pending request about the master stale.
     * The legacy physical columns are a mirror of the primary point and are not here.
     */
    public const VERSIONED_FIELDS = [
        'kode_outlet', 'nama_outlet', 'nama_pemilik_outlet', 'nomer_tlp_outlet', 'badanusaha_id', 'divisi_id',
        'limit', 'limit_mode', 'operational_status',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $outlet): void {
            // Every write path reserves the code; the unique (divisi_id, code_key) index refuses a duplicate.
            // A legacy duplicate keeps a null key until its code changes.
            if (! $outlet->exists || $outlet->isDirty('kode_outlet')) {
                $outlet->code_key = self::codeKey($outlet->kode_outlet);
            }

            if ($outlet->exists && $outlet->isDirty(self::VERSIONED_FIELDS)) {
                $outlet->version = (int) $outlet->getOriginal('version') + 1;
            }
        });
    }

    public static function codeKey(?string $kodeOutlet): ?string
    {
        $key = mb_strtoupper(trim((string) $kodeOutlet));

        return $key === '' ? null : $key;
    }

    /** A master (soft-deleted ones included) already holding this code in the divisi. */
    public static function findByCode(int $divisiId, ?string $kodeOutlet, ?int $exceptId = null): ?self
    {
        $key = self::codeKey($kodeOutlet);

        if ($key === null) {
            return null;
        }

        return self::withTrashed()
            ->where('divisi_id', $divisiId)
            ->where(fn (Builder $query) => $query->where('code_key', $key)->orWhere('kode_outlet', $kodeOutlet))
            ->when($exceptId, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->orderBy('id')
            ->first();
    }

    public function details(): HasMany
    {
        return $this->hasMany(OutletDetail::class)->orderBy('id');
    }

    /** The point the master's legacy physical columns mirror: the oldest one. */
    public function primaryDetail(): HasOne
    {
        return $this->hasOne(OutletDetail::class)->oldestOfMany();
    }

    public function requests(): HasMany
    {
        return $this->hasMany(OutletRequest::class);
    }

    public function observations(): HasMany
    {
        return $this->hasMany(OutletObservation::class);
    }

    public function isOperational(): bool
    {
        return $this->operational_status === null || $this->operational_status === OperationalStatus::Active;
    }

    protected array $mediaCleanupFields = [
        'poto_shop_sign',
        'poto_depan',
        'poto_kiri',
        'poto_kanan',
        'poto_ktp',
        'video',
    ];

    public const CHANGE_ARCHIVE_FIELDS = [
        'kode_outlet',
        'nama_outlet',
        'alamat_outlet',
        'nama_pemilik_outlet',
        'nomer_tlp_outlet',
        'badanusaha_id',
        'divisi_id',
        'region_id',
        'cluster_id',
        'distric',
        'poto_shop_sign',
        'poto_depan',
        'poto_kiri',
        'poto_kanan',
        'poto_ktp',
        'video',
        'limit',
        'radius',
        'latlong',
        'status_outlet',
        'register_id',
        'custom_attributes',
        'last_reset_at',
        'reset_count_yearly',
    ];

    private const NON_RESTORABLE_ARCHIVE_FIELDS = [
        'last_reset_at',
        'reset_count_yearly',
    ];

    public function changeArchives(): HasMany
    {
        return $this->hasMany(OutletChangeArchive::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function changeArchiveSnapshot(): array
    {
        $snapshot = [];

        foreach (self::CHANGE_ARCHIVE_FIELDS as $field) {
            $snapshot[$field] = $this->normalizeArchiveValue($this->getAttribute($field));
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<int, string>
     */
    public static function changedArchiveFields(array $before, array $after): array
    {
        $changed = [];

        foreach (self::CHANGE_ARCHIVE_FIELDS as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordChangeArchive(
        string $action,
        ?User $actor,
        array $before,
        array $after,
        ?array $requestMeta = null,
        ?OutletChangeArchive $restoredFrom = null
    ): ?OutletChangeArchive {
        $changedFields = self::changedArchiveFields($before, $after);

        if ($changedFields === []) {
            return null;
        }

        return OutletChangeArchive::query()->create([
            'outlet_id' => $this->id,
            'kode_outlet' => $before['kode_outlet'] ?? $this->kode_outlet,
            'action' => $action,
            'actor_user_id' => $actor?->id,
            'actor_name' => $actor?->nama_lengkap,
            'old_values' => $before,
            'new_values' => $after,
            'changed_fields' => $changedFields,
            'request_meta' => $requestMeta,
            'restored_from_id' => $restoredFrom?->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function restorableValues(array $values): array
    {
        $restorable = [];

        foreach (array_diff(self::CHANGE_ARCHIVE_FIELDS, self::NON_RESTORABLE_ARCHIVE_FIELDS) as $field) {
            if (array_key_exists($field, $values)) {
                $restorable[$field] = $values[$field];
            }
        }

        // Snapshot lama bisa menyimpan badan usaha sebelum divisinya dipindah
        // (org:move-division). Badan usaha selalu mengikuti divisi saat ini.
        if (! empty($restorable['divisi_id'])) {
            $divisionBadanUsahaId = Division::withTrashed()->whereKey($restorable['divisi_id'])->value('badanusaha_id');

            if ($divisionBadanUsahaId !== null) {
                $restorable['badanusaha_id'] = (int) $divisionBadanUsahaId;
            }
        }

        return $restorable;
    }

    protected function normalizeArchiveValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return $value;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }

    public function scopeFilter(Builder $query, ?string $search): Builder
    {
        if (empty($search)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('kode_outlet', 'like', "%{$search}%")
                ->orWhere('nama_outlet', 'like', "%{$search}%")
                ->orWhere('alamat_outlet', 'like', "%{$search}%")
                ->orWhere('nama_pemilik_outlet', 'like', "%{$search}%");
        });
    }

    /**
     * Scope query to outlets near a given location using Haversine formula
     *
     * @param  float  $latitude  User's current latitude
     * @param  float  $longitude  User's current longitude
     * @param  int  $limit  Maximum number of results (default: 10)
     */
    public function scopeNearbyLocation(Builder $query, float $latitude, float $longitude, int $limit = 10): Builder
    {
        // Haversine formula for calculating distance in kilometers
        $distanceFormula = "
            (
                6371 * acos(
                    cos(radians(?)) 
                    * cos(radians(CAST(SUBSTRING_INDEX(latlong, ',', 1) AS DECIMAL(10, 8))))
                    * cos(radians(CAST(SUBSTRING_INDEX(latlong, ',', -1) AS DECIMAL(11, 8))) - radians(?))
                    + sin(radians(?))
                    * sin(radians(CAST(SUBSTRING_INDEX(latlong, ',', 1) AS DECIMAL(10, 8))))
                )
            ) AS distance
        ";

        // Check if columns are already selected, if so just add distance, otherwise select all
        $existingColumns = $query->getQuery()->columns;
        if (empty($existingColumns)) {
            $query->selectRaw("*, {$distanceFormula}", [$latitude, $longitude, $latitude]);
        } else {
            $query->selectRaw($distanceFormula, [$latitude, $longitude, $latitude]);
        }

        return $query
            ->whereNotNull('latlong')
            ->where('latlong', '!=', '')
            ->where('latlong', '!=', '-')
            ->orderBy('distance', 'asc')
            ->limit($limit);
    }

    /**
     * A master is visible once, when the user can access at least one of its
     * points, closed points included (history stays searchable).
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! $user->role) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->role->hasFullAccess()) {
            return $query;
        }

        return $query->whereHas('details', fn (Builder $details) => $details->visibleTo($user));
    }

    /**
     * Loads `details` with only the points this user can access, active ones
     * only for visiting. Resources then present these points and take the
     * compatibility fields from the first of them.
     */
    public function scopeWithAccessibleDetails(Builder $query, User $user, bool $activeOnly = false): Builder
    {
        return $query->with(['details' => self::accessibleDetails($user, $activeOnly)]);
    }

    /** The `details` eager-load constraint of {@see scopeWithAccessibleDetails()}, for nested loads. */
    public static function accessibleDetails(User $user, bool $activeOnly = false): Closure
    {
        return fn (HasMany $details) => $details
            ->visibleTo($user)
            ->when($activeOnly, fn (Builder $points) => $points->active())
            ->with(['region', 'cluster']);
    }

    /**
     * The point whose physical data (address, GPS, photos, region) a viewer
     * sees: $preferredId or the first of the loaded `details` (loaded as the
     * viewer's accessible points), else the first point the viewer covers.
     * Never the master's mirror of a point outside the viewer's scope. Without
     * a viewer (console, jobs) the master itself.
     */
    public function pointFor(?User $viewer, ?int $preferredId = null): OutletDetail|self|null
    {
        if (! $this->relationLoaded('details') && ! $viewer) {
            return $this;
        }

        $points = $this->relationLoaded('details')
            ? $this->details
            : $this->details()->visibleTo($viewer)->with(['region', 'cluster'])->get();

        return ($preferredId ? $points->firstWhere('id', $preferredId) : null) ?? $points->first();
    }

    public function isVisibleTo(User $user): bool
    {
        if (! $user->role) {
            return false;
        }

        if ($user->role->hasFullAccess()) {
            return true;
        }

        $grants = $user->getEffectiveOrganizationalGrants();

        return $this->details->contains(fn (OutletDetail $detail): bool => OrganizationalEffectiveGrants::coversRecord(
            $grants,
            $detail->badanusaha_id ? (int) $detail->badanusaha_id : null,
            $detail->divisi_id ? (int) $detail->divisi_id : null,
            $detail->region_id ? (int) $detail->region_id : null,
            $detail->cluster_id ? (int) $detail->cluster_id : null,
        ));
    }

    /**
     * Whether the user covers every point of this customer, closed ones
     * included, read fresh rather than from a loaded (scoped) relation.
     * Whole-master actions (delete, restore, master edits and archives) need it.
     */
    public function isWhollyCoveredBy(User $user): bool
    {
        if (! $user->role) {
            return false;
        }

        if ($user->role->hasFullAccess()) {
            return true;
        }

        $grants = $user->getEffectiveOrganizationalGrants();
        $points = $this->details()->get(['id', 'badanusaha_id', 'divisi_id', 'region_id', 'cluster_id']);

        return $points->isNotEmpty() && $points->every(fn (OutletDetail $detail): bool => OrganizationalEffectiveGrants::coversRecord(
            $grants,
            $detail->badanusaha_id ? (int) $detail->badanusaha_id : null,
            $detail->divisi_id ? (int) $detail->divisi_id : null,
            $detail->region_id ? (int) $detail->region_id : null,
            $detail->cluster_id ? (int) $detail->cluster_id : null,
        ));
    }

    /**
     * Scope query to outlets accessible by the given user based on RBAC.
     * Uses effective OR grants from the user's organizational pivots.
     */
    public function scopeAccessibleTo(Builder $query, User $user): Builder
    {
        $ids = $user->getOrganizationalIds();

        if (($ids['scope_level'] ?? null) === 'all') {
            return $query;
        }

        $grants = $user->getEffectiveOrganizationalGrants();

        return OrganizationalEffectiveGrants::applyOrColumns($query, $grants, $query->getModel()->getTable(), [
            'badanusaha' => 'badanusaha_id',
            'divisi' => 'divisi_id',
            'region' => 'region_id',
            'cluster' => 'cluster_id',
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected static function visitRequirementLabels(): array
    {
        return [
            'alamat_outlet' => 'Alamat Outlet',
            'nama_pemilik_outlet' => 'Nama Pemilik',
            'nomer_tlp_outlet' => 'Nomor Telepon',
            'latlong' => 'Lokasi GPS',
            'poto_shop_sign' => 'Foto Shop Sign',
            'poto_depan' => 'Foto Depan',
            'poto_kiri' => 'Foto Kiri',
            'poto_kanan' => 'Foto Kanan',
            'video' => 'Video',
            'poto_ktp' => 'Foto KTP',
        ];
    }

    protected static function isMissingValue(?string $value): bool
    {
        if ($value === null) {
            return true;
        }

        $normalized = trim($value);

        return $normalized === '' || $normalized === '-' || $normalized === '0';
    }

    protected static function isValidLatlong(?string $value): bool
    {
        if (self::isMissingValue($value)) {
            return false;
        }

        $parts = explode(',', (string) $value);
        if (count($parts) < 2) {
            return false;
        }

        $lat = trim($parts[0]);
        $lng = trim($parts[1]);

        if ($lat === '' || $lng === '') {
            return false;
        }

        return is_numeric($lat) && is_numeric($lng);
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class)->withTrashed();
    }

    /**
     * The outlet's own custom attribute snapshot (copied from the register on
     * approval), or the source register's when the outlet has none, e.g. an
     * outlet approved before attributes were copied.
     *
     * @return array<string, mixed>|null
     */
    public function effectiveCustomAttributes(): ?array
    {
        if (filled($this->custom_attributes)) {
            return $this->custom_attributes;
        }

        if (! $this->register_id) {
            return null;
        }

        $registerAttributes = $this->register?->custom_attributes;

        return filled($registerAttributes) ? $registerAttributes : null;
    }

    /**
     * Custom attribute values as a display list (see RegisterAttributeService::present).
     *
     * @return list<array<string, mixed>>
     */
    public function presentedCustomAttributes(): array
    {
        return app(RegisterAttributeService::class)->present($this->effectiveCustomAttributes());
    }

    public function planvisit(): MorphMany
    {
        return $this->morphMany(PlanVisit::class, 'visitable');
    }

    public function visit(): MorphMany
    {
        return $this->morphMany(Visit::class, 'visitable');
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class)->withTrashed();
    }

    public function user(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function badanusaha(): BelongsTo
    {
        return $this->belongsTo(BadanUsaha::class)->withTrashed();
    }

    public function divisi(): BelongsTo
    {
        return $this->belongsTo(Division::class)->withTrashed();
    }
}
