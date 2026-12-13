<?php

namespace App\Modules\Mcp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OAuthCode extends Model
{
    protected $table = 'oauth_codes';

    protected $fillable = ['code_hash', 'oauth_client_id', 'user_id', 'redirect_uri', 'code_challenge', 'scope', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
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
