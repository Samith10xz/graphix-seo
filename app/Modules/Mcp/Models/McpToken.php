<?php

namespace App\Modules\Mcp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A secret connector link. The plain secret is shown once and never stored. */
class McpToken extends Model
{
    protected $fillable = ['user_id', 'name', 'token_hash', 'hint', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array{0: McpToken, 1: string} the token and its plain secret */
    public static function issue(User $user, string $name): array
    {
        $secret = 'gxs_'.Str::random(48);
        $token = static::create([
            'user_id' => $user->id,
            'name' => $name,
            'token_hash' => self::hash($secret),
            'hint' => substr($secret, -4),
        ]);

        return [$token, $secret];
    }

    public static function findBySecret(string $secret): ?self
    {
        if (! str_starts_with($secret, 'gxs_') || strlen($secret) > 100) {
            return null;
        }

        return static::where('token_hash', self::hash($secret))->first();
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public static function url(string $secret): string
    {
        return url('/api/mcp/'.$secret); // the address the user is on, whatever APP_URL says
    }
}
