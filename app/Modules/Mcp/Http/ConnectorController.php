<?php

namespace App\Modules\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Modules\Mcp\Models\McpToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Settings page: create and revoke the secret links that connect Claude to this account. */
class ConnectorController extends Controller
{
    public const MAX_LINKS = 10;

    public function index(Request $request): View
    {
        return view('connector.index', [
            'tokens' => McpToken::where('user_id', $request->user()->id)->latest()->get(),
            'newUrl' => session('mcp_new_url'),
            'max' => self::MAX_LINKS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:120']]);
        if (McpToken::where('user_id', $request->user()->id)->count() >= self::MAX_LINKS) {
            return back()->withErrors(['name' => 'You have '.self::MAX_LINKS.' links already. Revoke one first.']);
        }

        [, $secret] = McpToken::issue($request->user(), $input['name']);

        // Flash once: the secret is never stored, so it cannot be shown again.
        return redirect()->route('connector.index')
            ->with('mcp_new_url', McpToken::url($secret))
            ->with('status', 'Connector link created. Copy it now — it is shown only once.');
    }

    public function destroy(Request $request, McpToken $token): RedirectResponse
    {
        abort_unless($token->user_id === $request->user()->id, 404);
        $token->delete();

        return redirect()->route('connector.index')->with('status', "Revoked “{$token->name}”. Claude can no longer use that link.");
    }
}
