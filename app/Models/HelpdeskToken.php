<?php

namespace App\Models;

use App\Http\Controllers\API\HelpdeskController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** The key helpdesk calls {@see HelpdeskController} with. Only its hash is kept. */
class HelpdeskToken extends Model
{
    /** Hours the previous key still works after a new code was made, until it is pasted in helpdesk. */
    public const GRACE_HOURS = 24;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query->where(fn (Builder $valid) => $valid->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** The code an admin pastes in helpdesk. It holds the key and is shown once. */
    public static function newConnectionCode(User $by, string $baseUrl): string
    {
        $token = Str::random(64);

        self::query()->usable()->whereNull('expires_at')->update(['expires_at' => now()->addHours(self::GRACE_HOURS)]);
        self::query()->create(['token_hash' => self::hash($token), 'created_by_id' => $by->id]);

        $code = json_encode(['v' => 1, 'name' => 'SAM', 'url' => $baseUrl, 'token' => $token], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return 'hd1_'.rtrim(strtr(base64_encode($code), '+/', '-_'), '=');
    }

    public static function findUsable(string $token): ?self
    {
        return self::query()->usable()->where('token_hash', self::hash($token))->first();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
