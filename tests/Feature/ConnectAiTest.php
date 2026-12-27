<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Mcp\Http\OAuthController;
use App\Modules\Mcp\Models\OAuthClient;
use App\Modules\Mcp\Models\OAuthToken;
use App\Modules\Mcp\Services\ConnectedApps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ConnectAiTest extends TestCase
{
    use RefreshDatabase;

    private const CHATGPT = 'https://chatgpt.com/connector_platform_oauth_redirect';

    private const VERIFIER = 'a-test-code-verifier-that-is-long-enough-1234567890';

    private function owner(string $email = 'owner@example.com', string $workspace = 'Graphix'): User
    {
        $user = User::create(['name' => 'Owner', 'email' => $email, 'password' => 'secret-password-1']);
        $ws = Workspace::create(['name' => $workspace, 'slug' => strtolower($workspace)]);
        $ws->users()->attach($user->id, ['role' => 'owner']);

        return $user;
    }

    private function makeKey(User $user, string $name = 'Muse', int $days = 90): string
    {
        $this->actingAs($user)->post('/connect/keys', ['name' => $name, 'days' => $days])->assertRedirect('/connect');

        return session('new_key');
    }

    private function listTools(string $token): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }

    /** @return array{0: array, 1: string} the authorize request and the registered client id */
    private function register(): array
    {
        $id = $this->postJson('/oauth/register', ['client_name' => 'ChatGPT', 'redirect_uris' => [self::CHATGPT]])
            ->assertCreated()->json('client_id');

        return [[
            'response_type' => 'code', 'client_id' => $id, 'redirect_uri' => self::CHATGPT, 'state' => 's1',
            'code_challenge' => OAuthController::challengeFor(self::VERIFIER), 'code_challenge_method' => 'S256',
        ], $id];
    }

    /** Presses a button on the consent screen; returns the parameters sent back to the app. */
    private function decide(User $user, array $form, string $decision): array
    {
        $location = $this->actingAs($user)->post('/oauth/authorize', $form + ['decision' => $decision])
            ->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $back);

        return $back;
    }

    private function exchange(string $clientId, string $code): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::CHATGPT,
            'client_id' => $clientId, 'code_verifier' => self::VERIFIER,
        ]);
    }

    public function test_screen_needs_sign_in_and_shows_the_steps(): void
    {
        $this->get('/connect')->assertRedirect('/login');

        $this->actingAs($this->owner())->get('/connect')->assertOk()
            ->assertSee(rtrim(config('app.url'), '/').'/mcp')
            ->assertSee('Claude')->assertSee('ChatGPT')->assertSee('Muse')
            ->assertSee('Nothing is connected yet');
    }

    public function test_access_key_is_shown_once_and_works_until_it_expires(): void
    {
        $user = $this->owner();
        $key = $this->makeKey($user, 'Muse', 30);
        $this->assertStringStartsWith('gsk_', $key);
        $this->assertDatabaseHas('oauth_tokens', ['access_hash' => hash('sha256', $key)]);

        $this->get('/connect')->assertSee($key)->assertSee('Access key');
        $this->get('/connect')->assertDontSee($key);

        $this->listTools($key)->assertOk()->assertJsonFragment(['name' => 'list_projects']);
        $this->travel(31)->days();
        $this->listTools($key)->assertUnauthorized();
        $this->assertCount(0, app(ConnectedApps::class)->for($user));
    }

    public function test_access_key_rules(): void
    {
        $user = $this->owner();
        $this->actingAs($user)->post('/connect/keys', ['name' => '', 'days' => 90])->assertSessionHasErrors('name');
        $this->post('/connect/keys', ['name' => 'Muse', 'days' => 9999])->assertSessionHasErrors('days');

        foreach (range(1, ConnectedApps::MAX_KEYS) as $i) {
            app(ConnectedApps::class)->createKey($user, "Key {$i}", 30);
        }
        $this->post('/connect/keys', ['name' => 'One more', 'days' => 30])->assertSessionHasErrors('name');
    }

    public function test_a_key_cannot_be_used_to_sign_in(): void
    {
        $user = $this->owner();
        $this->makeKey($user);
        $query = http_build_query(['client_id' => OAuthClient::firstOrFail()->client_id, 'redirect_uri' => self::CHATGPT, 'response_type' => 'code']);

        $this->get('/oauth/authorize?'.$query)->assertOk()->assertSee('does not match');
    }

    public function test_chatgpt_signs_in_and_can_be_disconnected(): void
    {
        $user = $this->owner();
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJson(['authorization_response_iss_parameter_supported' => true]);

        [$form, $clientId] = $this->register();
        $this->actingAs($user)->get('/oauth/authorize?'.http_build_query($form))->assertOk()
            ->assertSee('Allow ChatGPT to use Graphix SEO?')->assertSee('chatgpt.com');

        $back = $this->decide($user, $form, 'approve');
        $this->assertSame(rtrim(config('app.url'), '/'), $back['iss']);
        $tokens = $this->exchange($clientId, $back['code'])->assertOk()->json();
        $this->listTools($tokens['access_token'])->assertOk();

        $this->get('/connect')->assertSee('Disconnect ChatGPT')->assertSee('Your account');
        $pending = $this->decide($user, $form, 'approve');
        $this->delete('/connect/'.OAuthClient::firstOrFail()->id)->assertRedirect('/connect');

        $this->listTools($tokens['access_token'])->assertUnauthorized();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])->assertStatus(400);
        $this->exchange($clientId, $pending['code'])->assertStatus(400); // a half-finished sign-in is cut off too
        $this->get('/connect')->assertDontSee('Disconnect ChatGPT');
    }

    public function test_declining_names_the_issuer(): void
    {
        [$form] = $this->register();
        $back = $this->decide($this->owner(), $form, 'deny');

        $this->assertSame('access_denied', $back['error']);
        $this->assertSame(rtrim(config('app.url'), '/'), $back['iss']);
    }

    public function test_people_only_see_and_disconnect_their_own_apps(): void
    {
        $owner = $this->owner();
        $key = $this->makeKey($owner, 'Owner key');
        $client = OAuthClient::firstOrFail();

        $this->actingAs($this->owner('other@example.com', 'Other'))->get('/connect')->assertDontSee('Owner key');
        $this->delete('/connect/'.$client->id)->assertNotFound();

        $this->assertNull(OAuthToken::firstOrFail()->revoked_at);
        $this->listTools($key)->assertOk();
    }
}
