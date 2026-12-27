<?php

namespace App\Modules\Mcp\Services;

use App\Models\User;
use App\Modules\Mcp\Http\OAuthController;
use App\Modules\Mcp\Models\OAuthClient;
use App\Modules\Mcp\Models\OAuthCode;
use App\Modules\Mcp\Models\OAuthToken;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The AI apps one person has connected: those that signed in with OAuth (Claude, ChatGPT) and
 * access keys made by hand for apps that take a key instead (Muse).
 *
 * A key is an ordinary oauth_tokens row on a client of its own, so /mcp checks it like any other
 * token. Its client has no return address and its refresh token is never shown, so it cannot be
 * used to sign in or be renewed: it stops on its expiry date.
 */
class ConnectedApps
{
    public const KEY_CLIENT_PREFIX = 'key_';

    public const KEY_DAYS = [30, 90, 365];

    public const MAX_KEYS = 10;

    /** @return Collection<int, array{id:int,name:string,is_key:bool,connected_at:mixed,last_used_at:mixed,expires_at:mixed}> */
    public function for(User $user): Collection
    {
        return $this->active($user)->with('client')->orderByDesc('id')->get()
            ->groupBy('oauth_client_id')
            ->map(function (Collection $tokens) {
                $client = $tokens->first()->client;
                $isKey = $this->isKey($client);

                return [
                    'id' => $client->id,
                    'name' => $client->name ?: 'Unnamed app',
                    'is_key' => $isKey,
                    'connected_at' => $client->created_at,
                    'last_used_at' => OAuthToken::where('oauth_client_id', $client->id)
                        ->where('user_id', $tokens->first()->user_id)->latest('last_used_at')->first()?->last_used_at,
                    'expires_at' => $isKey ? $tokens->first()->expires_at : null,
                ];
            })->values();
    }

    public function keyCount(User $user): int
    {
        return $this->for($user)->where('is_key', true)->count();
    }

    /** Makes an access key and returns it. Only its hash is stored, so this is the one time it can be read. */
    public function createKey(User $user, string $name, int $days): string
    {
        $key = 'gsk_'.Str::random(48);
        $expires = now()->addDays($days);

        DB::transaction(function () use ($user, $name, $key, $expires) {
            $client = OAuthClient::create([
                'client_id' => self::KEY_CLIENT_PREFIX.Str::random(32),
                'name' => $name,
                'redirect_uris' => [],
            ]);
            OAuthToken::create([
                'access_hash' => hash('sha256', $key),
                'refresh_hash' => hash('sha256', Str::random(64)),
                'oauth_client_id' => $client->id,
                'user_id' => $user->id,
                'scope' => OAuthController::SCOPE,
                'expires_at' => $expires,
                'refresh_expires_at' => $expires,
            ]);
        });

        return $key;
    }

    /** Cuts off one app for this person. Returns its name, or null when it is not one of theirs. */
    public function disconnect(User $user, int $clientId): ?string
    {
        return DB::transaction(function () use ($user, $clientId) {
            // A sign-in that is half finished must not come back as a connection afterwards.
            OAuthCode::where('oauth_client_id', $clientId)->where('user_id', $user->id)->delete();
            $revoked = $this->active($user)->where('oauth_client_id', $clientId)->update(['revoked_at' => now()]);

            return $revoked ? (OAuthClient::find($clientId)?->name ?: 'The app') : null;
        });
    }

    private function active(User $user)
    {
        return OAuthToken::where('user_id', $user->id)->whereNull('revoked_at')->where('refresh_expires_at', '>', now());
    }

    private function isKey(OAuthClient $client): bool
    {
        return str_starts_with($client->client_id, self::KEY_CLIENT_PREFIX);
    }
}
