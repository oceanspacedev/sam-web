<?php

namespace App\Models;

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Traits\HasOrganizationalScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OutletDetail extends Model
{
    use HasFactory;
    use HasOrganizationalScope;

    protected $guarded = ['id'];

    protected $attributes = [
        'operational_status' => 'ACTIVE',
        'version' => 1,
    ];

    public const DEFAULT_RADIUS = 100;

    public const MEDIA_FIELDS = ['poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan', 'video'];

    /** What a listed point needs to say where it is and whether it is approved. */
    public const PLACE_RELATIONS = [
        'region',
        'cluster',
        'sourceRequest:id,type,status',
        'moveRequests:id,outlet_detail_id,type,status,payload',
    ];

    public const MASTER_MIRROR_FIELDS = [
        'region_id', 'cluster_id', 'distric', 'alamat_outlet', 'latlong', 'radius',
        'poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan', 'video',
    ];

    public const ARCHIVE_FIELDS = [
        'name', 'operational_status', 'region_id', 'cluster_id', 'distric', 'alamat_outlet', 'latlong', 'radius',
        'poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan', 'video', 'status_reason', 'reopen_on',
    ];

    protected function casts(): array
    {
        return [
            'operational_status' => OperationalStatus::class,
            'version' => 'integer',
            'reopen_on' => 'date',
            'status_changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $detail): void {
            // The radius is no part of any request, so changing it sends no approver back to look again.
            if (array_diff(array_keys($detail->getDirty()), ['radius', 'version', 'updated_at']) !== []) {
                $detail->version = (int) $detail->getOriginal('version') + 1;
            }
        });
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class)->withTrashed();
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class)->withTrashed();
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    public function sourceRegister(): BelongsTo
    {
        return $this->belongsTo(Register::class, 'source_register_id')->withTrashed();
    }

    /** The request that created this point; null for a point that came with an existing master. */
    public function sourceRequest(): BelongsTo
    {
        return $this->belongsTo(OutletRequest::class, 'source_request_id');
    }

    /** Undecided requests to move this point. */
    public function moveRequests(): HasMany
    {
        return $this->hasMany(OutletRequest::class)
            ->where('type', OutletRequestType::MoveDetail->value)
            ->undecided()
            ->orderBy('id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('operational_status', OperationalStatus::Active->value);
    }

    /** Points that are official: not opened by a request that is undecided or was turned down. */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->whereDoesntHave('sourceRequest', fn (Builder $request) => $request
            ->where('status', '!=', OutletRequestStatus::Approved->value));
    }

    /** Where the point's own request stands, or null once the point is official. */
    public function approvalStatus(): ?OutletRequestStatus
    {
        $status = $this->sourceRequest?->status;

        return $status === OutletRequestStatus::Approved ? null : $status;
    }

    public function undecidedSource(): ?OutletRequest
    {
        return $this->sourceRequest?->status->isUndecided() ? $this->sourceRequest : null;
    }

    public function isActive(): bool
    {
        return $this->operational_status === OperationalStatus::Active;
    }

    /** @return array{0: float, 1: float}|null */
    public function coordinates(): ?array
    {
        return self::parseLatlong($this->latlong);
    }

    /** @return array{0: float, 1: float}|null */
    public static function parseLatlong(?string $latlong): ?array
    {
        $parts = explode(',', (string) $latlong);

        if (count($parts) !== 2 || ! is_numeric(trim($parts[0])) || ! is_numeric(trim($parts[1]))) {
            return null;
        }

        $lat = (float) trim($parts[0]);
        $lng = (float) trim($parts[1]);

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }

        return [$lat, $lng];
    }

    public static function distanceMeters(array $from, array $to): float
    {
        [$lat1, $lng1] = $from;
        [$lat2, $lng2] = $to;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371000 * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a)));
    }

    /** Meters around the point a visit may start in. Old rows hold empty, 0 or negative values; they mean the default. */
    protected function radius(): Attribute
    {
        return Attribute::get(fn (?int $value): int => $value > 0 ? $value : self::DEFAULT_RADIUS);
    }

    public function snapshot(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'alamat_outlet' => $this->alamat_outlet,
            'latlong' => $this->latlong,
            'distric' => $this->distric,
            'radius' => $this->radius,
            'region_id' => $this->region_id,
            'cluster_id' => $this->cluster_id,
            'region' => $this->region ? ['id' => $this->region->id, 'name' => $this->region->name] : null,
            'cluster' => $this->cluster ? ['id' => $this->cluster->id, 'name' => $this->cluster->name] : null,
            'operational_status' => $this->operational_status?->value,
        ];
    }

    /** @return array<string, mixed> */
    public function archiveSnapshot(): array
    {
        $snapshot = [];

        foreach (self::ARCHIVE_FIELDS as $field) {
            $value = $this->getAttribute($field);
            $snapshot[$field] = match (true) {
                $value instanceof OperationalStatus => $value->value,
                $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                default => $value,
            };
        }

        return $snapshot;
    }
}
