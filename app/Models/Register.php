<?php

namespace App\Models;

use App\Services\RegisterAttributeService;
use App\Services\SystemSettingResolver;
use App\Traits\CleansUpMedia;
use App\Traits\HasOrganizationalScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Register extends Model
{
    use CleansUpMedia;
    use HasFactory;
    use HasOrganizationalScope;
    use SoftDeletes;

    protected $table = 'registers';

    protected $guarded = [
        'id',
    ];

    protected $fillable = [
        //
    ];

    protected $casts = [
        'type' => 'string',
        'custom_attributes' => 'array',
    ];

    protected array $mediaCleanupFields = [
        'poto_shop_sign',
        'poto_depan',
        'poto_kiri',
        'poto_kanan',
        'poto_ktp',
        'video',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $register): void {
            // Set default value for video field if not provided
            if (! array_key_exists('video', $register->getAttributes()) || $register->video === null) {
                $register->video = '-';
            }
        });
    }

    /**
     * Custom attribute values as a display list (see RegisterAttributeService::present).
     *
     * @return list<array<string, mixed>>
     */
    public function presentedCustomAttributes(): array
    {
        return app(RegisterAttributeService::class)->present($this->custom_attributes);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }

    /**
     * Override visibleTo scope for Register model.
     * Filter by created_by_id and tm_id instead of organizational hierarchy.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        // Check if user has a role
        if (! $user->role) {
            return $query->whereRaw('1 = 0'); // Return empty result
        }

        // If role has full access, no filtering needed
        if ($user->role->hasFullAccess()) {
            return $query;
        }

        // Filter by created_by_id OR tm_id
        return $query->where(function ($q) use ($user) {
            $q->where('created_by_id', $user->id)
                ->orWhere('tm_id', $user->id);
        });
    }

    public function isVisibleTo(User $user): bool
    {
        if (! $user->role) {
            return false;
        }

        if ($user->role->hasFullAccess()) {
            return true;
        }

        return (int) $this->created_by_id === (int) $user->id
            || (int) $this->tm_id === (int) $user->id;
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class)->withTrashed();
    }

    public function badanusaha(): BelongsTo
    {
        return $this->belongsTo(BadanUsaha::class)->withTrashed();
    }

    public function divisi(): BelongsTo
    {
        return $this->belongsTo(Division::class)->withTrashed();
    }

    /**
     * Check if this register's division allows visits
     */
    public function allowsVisit(): bool
    {
        return app(SystemSettingResolver::class)->allowsRegisterVisitForModel($this);
    }

    public function tm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tm_id')->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_id')->withTrashed();
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_id')->withTrashed();
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id')->withTrashed();
    }

    public function outlet(): HasOne
    {
        return $this->hasOne(Outlet::class)->withTrashed();
    }

    public function outletRequests(): HasMany
    {
        return $this->hasMany(OutletRequest::class)->orderBy('id');
    }

    /** The newest request about this register (NOO or the request it was redirected to). */
    public function latestOutletRequest(): HasOne
    {
        return $this->hasOne(OutletRequest::class)->latestOfMany();
    }

    /** Existing master this register was matched to (redirected or duplicate). */
    public function matchedOutlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'matched_outlet_id')->withTrashed();
    }

    /** Master this prospect became or was matched to, if any. */
    public function linkedOutletId(): ?int
    {
        return $this->matched_outlet_id ?? $this->outlet?->id;
    }

    /**
     * Registers that can still be a prospect target (search, plan, visit): not
     * approved, not rejected, and not yet a customer or matched to one. The
     * others stay readable as history.
     */
    public function scopeOpenProspect(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $status) => $status->whereNull('status')->orWhereNotIn('status', ['APPROVED', 'REJECTED']))
            ->whereNull('matched_outlet_id')
            ->whereDoesntHave('outlet');
    }

    /** Why this register can no longer be planned or visited as a prospect, or null while it can. */
    public function prospectRefusal(): ?string
    {
        return match (true) {
            strtoupper((string) $this->status) === 'APPROVED' || $this->outlet()->exists() => 'Register sudah menjadi outlet, gunakan target outlet',
            strtoupper((string) $this->status) === 'REJECTED' => 'Register sudah REJECTED dan tidak dapat dijadikan target',
            $this->matched_outlet_id !== null => 'Register sudah dicocokkan dengan outlet terdaftar dan tidak lagi menjadi target prospek',
            default => null,
        };
    }

    public function visits(): MorphMany
    {
        return $this->morphMany(Visit::class, 'visitable');
    }

    public function planVisits(): MorphMany
    {
        return $this->morphMany(PlanVisit::class, 'visitable');
    }
}
