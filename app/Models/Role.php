<?php

namespace App\Models;

use App\Services\OutletRequests\OutletRequestAuthority;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    use HasFactory;
    use SoftDeletes;

    protected $hidden = [
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected $guarded = [
        'id',
    ];

    /**
     * Get the organizational scope level for this role
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_role_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_role_id');
    }

    /** @return list<int> the roles under this one, at every level */
    public function descendantIds(): array
    {
        return once(function (): array {
            $children = self::query()->whereNotNull('parent_role_id')->get(['id', 'parent_role_id'])->groupBy('parent_role_id');
            $found = [];
            $queue = [(int) $this->id];

            while ($queue !== []) {
                foreach ($children->get(array_shift($queue)) ?? [] as $child) {
                    $id = (int) $child->id;

                    if ($id !== (int) $this->id && ! in_array($id, $found, true)) {
                        $found[] = $queue[] = $id;
                    }
                }
            }

            return $found;
        });
    }

    /**
     * Whether a step for this role goes to whoever holds it in the area, such
     * as AR. Any other role is a level of the reporting line: its step goes to
     * the requester's own superior there.
     */
    public function decidesByArea(): bool
    {
        $leadsInTree = ! $this->hasFullAccess() && ($this->children_exists ?? $this->children()->exists());

        return ! $leadsInTree && ($this->name === config('filament-shield.super_admin.name')
            || $this->permissions->whereIn('name', OutletRequestAuthority::ROLE_STEP_PERMISSIONS)->isNotEmpty());
    }

    public function user(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Get the organizational scope level for this role
     */
    public function getOrganizationalScopeLevel(): string
    {
        return $this->organizational_scope_level ?? 'cluster';
    }

    /**
     * Check if this role has full access (no filtering)
     */
    public function hasFullAccess(): bool
    {
        return $this->organizational_scope_level === 'all';
    }
}
