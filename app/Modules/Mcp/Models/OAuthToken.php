<?php

namespace App\Modules\Mcp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OAuthToken extends Model
{
    protected $table = 'oauth_tokens';

    protected $fillable = [
        'access_hash', 'refresh_hash', 'oauth_client_id', 'user_id', 'scope',
        'expires_at', 'refresh_expires_at', 'last_used_at', 'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime', 'refresh_expires_at' => 'datetime',
            'last_used_at' => 'datetime', 'revoked_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(OAuthClient::class, 'oauth_client_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
