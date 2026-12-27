@extends('layouts.guest', ['title' => 'Allow access'])

@section('content')
<div>
    <h1 class="title" style="font-size:22px">Allow {{ $client->name ?: 'this app' }} to use Graphix SEO?</h1>
    <div class="muted small" style="margin-top:4px">Signed in as {{ $user->email }}</div>
    <div class="small" style="margin-top:8px">Access goes to <b>{{ $returnHost }}</b>. Only allow it if you started this and know that address.</div>
</div>
<div class="small" style="display:flex;flex-direction:column;gap:8px">
    <div>It will be able to, for {{ $workspaces->join(', ', ' and ') ?: 'your workspaces' }}:</div>
    <ul style="margin:0;padding-left:18px;display:flex;flex-direction:column;gap:4px">
        <li>read projects, crawl reports, issues, pages and keywords</li>
        <li>start crawls and create projects</li>
        <li>add, change and remove tracked keywords</li>
    </ul>
    <div class="muted">You can disconnect it any time under Connect AI.</div>
</div>
<form method="post" action="{{ url('/oauth/authorize') }}" style="display:flex;gap:10px">
    @csrf
    @foreach ($params as $name => $value)
        @if (is_string($value))
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endif
    @endforeach
    <button class="btn" type="submit" name="decision" value="approve">Allow</button>
    <button class="btn2" type="submit" name="decision" value="deny">Cancel</button>
</form>
@endsection
