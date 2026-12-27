@extends('layouts.app', ['title' => 'Connect AI'])

@section('content')
<div class="top">
    <div>
        <div class="crumb"><a href="{{ route('projects.index') }}">Projects</a> / Connect AI</div>
        <h1 class="title">Control Graphix SEO from an AI chat</h1>
        <div class="muted" style="margin-top:4px">Connect Claude, ChatGPT or Muse, then ask it to read reports, start crawls and manage keywords.</div>
    </div>
</div>

@if ($newKey)
<section class="card" style="border-color:var(--accent)">
    <p class="ct">Your new access key</p>
    <div class="muted small">Copy it now. You can't see it again after you leave this page.</div>
    <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:12px">
        <input id="new-key" class="in mono" style="flex:1 1 320px" value="{{ $newKey }}" readonly aria-label="New access key">
        <button class="btn" type="button" data-copy="new-key">Copy key</button>
    </div>
    <div class="hint">Anyone with this key can use Graphix SEO as you. Never paste it into a chat message.</div>
</section>
@endif

<section class="card">
    <label class="ct" for="server-url">Server address</label>
    <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:8px">
        <input id="server-url" class="in mono" style="flex:1 1 320px" value="{{ $serverUrl }}" readonly>
        <button class="btn2" type="button" data-copy="server-url">Copy address</button>
    </div>
</section>

<div class="grid g300">
    <section class="card">
        <h2 class="ct">Claude</h2>
        <ol class="howto">
            <li>In Claude, open <b>Settings → Connectors</b>.</li>
            <li>Choose <b>Add custom connector</b>.</li>
            <li>Name it Graphix SEO and paste the server address.</li>
            <li>Choose <b>Connect</b>, sign in here and choose <b>Allow</b>.</li>
        </ol>
    </section>
    <section class="card">
        <h2 class="ct">ChatGPT</h2>
        <ol class="howto">
            <li>In a web browser, open <a href="https://chatgpt.com/plugins" target="_blank" rel="noopener">chatgpt.com/plugins</a>.</li>
            <li>Choose <b>+</b>, then <b>Add custom MCP server</b>.</li>
            <li>Name it Graphix SEO, paste the server address and pick <b>OAuth</b>.</li>
            <li>Create and install it, sign in here and choose <b>Allow</b>.</li>
        </ol>
        <div class="hint">If you can't see the option, your ChatGPT plan or workspace may not allow custom servers.</div>
    </section>
    <section class="card">
        <h2 class="ct">Muse</h2>
        <ol class="howto">
            <li>Make an access key below and copy it.</li>
            <li>Start a new chat in the Muse app and send it this message.</li>
            <li>When Muse opens its secure box for the key, paste it there.</li>
        </ol>
        <textarea id="muse-prompt" class="in small" style="margin-top:12px;min-height:132px" readonly aria-label="Message for Muse">Build a custom connector called Graphix SEO. It is a remote MCP server using streamable HTTP at {{ $serverUrl }}. It needs a bearer token in the Authorization header: ask me for it in your secure credential prompt, not in this chat. Then list its tools and save the connector so I can use it again.</textarea>
        <button class="btn2 btn-sm" type="button" data-copy="muse-prompt" style="margin-top:10px">Copy message</button>
    </section>
</div>

<section class="card">
    <h2 class="ct">Make an access key</h2>
    <div class="muted small">Only for apps that ask for a key, such as Muse. Claude and ChatGPT sign in without one.</div>
    <form method="post" action="{{ route('connect.keys.store') }}" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-top:14px">
        @csrf
        <div class="field" style="flex:1 1 220px">
            <label for="name">Name</label>
            <input id="name" name="name" class="in" value="{{ old('name', 'Muse') }}" maxlength="60" required>
        </div>
        <div class="field" style="flex:0 1 180px">
            <label for="days">Works for</label>
            <select id="days" name="days" class="in">
                @foreach ($keyDays as $days)
                    <option value="{{ $days }}" @selected((int) old('days', 90) === $days)>{{ $days === 365 ? '1 year' : $days.' days' }}</option>
                @endforeach
            </select>
        </div>
        <button class="btn" type="submit">Make key</button>
    </form>
</section>

<section class="card" style="padding:0">
    <div style="padding:18px 20px 8px"><h2 class="ct" style="margin:0">Connected now</h2></div>
    @if ($apps->isEmpty())
        <div class="empty">Nothing is connected yet. Follow the steps for your AI app above.</div>
    @else
    <div class="scroll">
        <table class="data">
            <thead><tr><th>App</th><th>Signs in with</th><th>Connected</th><th>Last used</th><th>Stops working</th><th></th></tr></thead>
            <tbody>
            @foreach ($apps as $app)
                <tr>
                    <td style="font-weight:600">{{ $app['name'] }}</td>
                    <td>{{ $app['is_key'] ? 'Access key' : 'Your account' }}</td>
                    <td class="muted">{{ $app['connected_at']->format('j M Y') }}</td>
                    <td class="muted">{{ $app['last_used_at']?->diffForHumans() ?? 'Not yet' }}</td>
                    <td class="muted">{{ $app['expires_at']?->format('j M Y') ?? 'After 90 days unused' }}</td>
                    <td>
                        <form method="post" action="{{ route('connect.disconnect', $app['id']) }}">
                            @csrf
                            @method('DELETE')
                            <button class="btn2 btn-sm" type="submit" aria-label="Disconnect {{ $app['name'] }}">Disconnect</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</section>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
        var field = document.getElementById(button.dataset.copy), label = button.textContent;
        field.select();
        var done = function () { button.textContent = 'Copied'; setTimeout(function () { button.textContent = label; }, 1500); };
        if (navigator.clipboard) { navigator.clipboard.writeText(field.value).then(done); }
        else if (document.execCommand('copy')) { done(); }
    });
});
</script>
@endpush
