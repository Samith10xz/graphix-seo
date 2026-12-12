@extends('layouts.app', ['title' => 'Claude connector', 'hideErrors' => true])

@section('content')
<div class="top">
    <div>
        <div class="crumb">Settings / Claude connector</div>
        <h1 class="title">Connect Claude to Graphix SEO</h1>
    </div>
</div>

@if ($newUrl)
<div class="card" style="padding:24px;border:2px solid var(--accent);margin-bottom:20px">
    <div class="ct">Your new connector link</div>
    <p class="muted small" style="margin:6px 0 12px">Copy it now. It is shown only once; anyone with it can read and change your projects, so treat it like a password.</p>
    <div style="display:flex;flex-wrap:wrap;gap:10px">
        <input id="mcp-url" class="in mono" style="flex:1 1 420px" type="text" value="{{ $newUrl }}" readonly onclick="this.select()">
        <button class="btn" type="button" onclick="navigator.clipboard.writeText(document.getElementById('mcp-url').value).then(()=>{this.textContent='Copied'})">Copy link</button>
    </div>
</div>
@endif

<div class="row-wrap" style="gap:20px;align-items:flex-start">
<div class="card" style="flex:1 1 420px;padding:24px">
    <div class="ct">Add it to Claude</div>
    <ol class="small" style="line-height:1.7;padding-left:18px;margin:10px 0 0">
        <li>Create a link below and copy it.</li>
        <li>In Claude, open <strong>Settings → Connectors → Add custom connector</strong>.</li>
        <li>Name it <strong>Graphix SEO</strong>, paste the link as the URL and click <strong>Add</strong>. Leave the OAuth fields empty.</li>
        <li>Claude can then list projects, start crawls, read issues and pages, and manage tracked keywords, as you.</li>
    </ol>

    <form method="post" action="{{ route('connector.store') }}" style="display:flex;flex-wrap:wrap;gap:10px;margin-top:20px">
        @csrf
        <input class="in" style="flex:1 1 220px" name="name" value="{{ old('name', 'Claude') }}" maxlength="120" aria-label="Link name" required>
        <button class="btn" type="submit">Create link</button>
    </form>
    @error('name')<div class="err">{{ $message }}</div>@enderror
</div>

<div class="card" style="flex:1 1 420px;padding:24px">
    <div class="ct">Your links</div>
    @if ($tokens->isEmpty())
        <p class="muted small" style="margin-top:10px">No links yet.</p>
    @else
        <table class="data" style="margin-top:10px">
            <thead><tr><th>Name</th><th>Ends in</th><th>Last used</th><th></th></tr></thead>
            <tbody>
            @foreach ($tokens as $token)
                <tr>
                    <td>{{ $token->name }}</td>
                    <td class="mono">…{{ $token->hint }}</td>
                    <td class="muted small">{{ $token->last_used_at?->diffForHumans() ?? 'never' }}</td>
                    <td style="text-align:right">
                        <form method="post" action="{{ route('connector.destroy', $token) }}" onsubmit="return confirm('Revoke “{{ $token->name }}”? Claude stops working with it straight away.')">
                            @csrf
                            @method('delete')
                            <button class="btn2 btn-sm" type="submit">Revoke</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="muted xs" style="margin-top:10px">Up to {{ $max }} links. Revoke a link you no longer use, or one that may have been shared.</p>
    @endif
</div>
</div>
@endsection
