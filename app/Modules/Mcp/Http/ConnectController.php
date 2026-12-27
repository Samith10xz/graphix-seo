<?php

namespace App\Modules\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Modules\Mcp\Services\ConnectedApps;
use App\Modules\Mcp\Support\McpUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** The "Connect AI" screen: how to connect Claude, ChatGPT and Muse, and what is connected now. */
class ConnectController extends Controller
{
    public function __construct(private ConnectedApps $apps) {}

    public function index(Request $request): Response
    {
        return response()->view('connect.index', [
            'serverUrl' => McpUrls::base($request).'/mcp',
            'apps' => $this->apps->for($request->user()),
            'keyDays' => ConnectedApps::KEY_DAYS,
            'newKey' => session('new_key'),
        ])->header('Cache-Control', 'no-store'); // the page can show a new key
    }

    public function storeKey(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'days' => ['required', 'integer', Rule::in(ConnectedApps::KEY_DAYS)],
        ]);
        if ($this->apps->keyCount($request->user()) >= ConnectedApps::MAX_KEYS) {
            return back()->withErrors(['name' => 'You have '.ConnectedApps::MAX_KEYS.' keys already. Disconnect one you no longer use first.']);
        }

        return redirect()->route('connect.index')
            ->with('new_key', $this->apps->createKey($request->user(), trim($data['name']), (int) $data['days']));
    }

    public function disconnect(Request $request, int $client): RedirectResponse
    {
        $name = $this->apps->disconnect($request->user(), $client);
        abort_if($name === null, 404);

        return redirect()->route('connect.index')->with('status', "{$name} is disconnected.");
    }
}
