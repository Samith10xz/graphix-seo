@extends('layouts.app', ['title' => 'Search Console · '.$project->domain])
@use('App\Support\Ui')

@section('content')
@include('partials.project-header', ['section' => 'Search Console'])

@php
    $change = function ($now, $before, bool $lowerBetter = false) {
        if ($before === null || $now === null || (float) $before == 0.0) return null;
        $pct = ($now - $before) / $before * 100;
        if (round($pct, 1) == 0.0) return null;
        $good = $lowerBetter ? $pct < 0 : $pct > 0;
        return ['text' => ($pct > 0 ? '+' : '').round($pct, 1).'%', 'good' => $good];
    };
@endphp

@if (! $configured)
    <section class="card">
        <p class="ct">Google sign-in is not set up yet</p>
        <div class="muted small" style="line-height:1.7">
            An admin adds a Google OAuth client to the server once (GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in .env).
            Its authorised redirect address must be <span class="mono">{{ route('google.callback') }}</span>. After that, anyone with owner or manager access can connect Search Console here.
        </div>
    </section>
@elseif (! $connection)
    <section class="card" style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap">
        <div style="max-width:620px">
            <p class="ct">Connect Google Search Console</p>
            <div class="muted small" style="line-height:1.7">See the real Google searches that bring people to {{ $project->domain }}: clicks, impressions and average position, updated daily. Sign in with a Google account that can see this site in Search Console. Access is read-only, and one sign-in covers every project in this workspace.</div>
        </div>
        @if ($canManage)
            <form method="post" action="{{ route('google.connect', $project) }}">@csrf<button class="btn" type="submit">Connect with Google</button></form>
        @else
            <span class="muted small">Ask an owner or manager to connect it.</span>
        @endif
    </section>
@elseif (! $property || $changing)
    <section class="card">
        <p class="ct">Choose the Search Console property for {{ $project->domain }}</p>
        <div class="muted small">Connected as {{ $connection->google_email ?? 'a Google account' }}.</div>
        @if ($sitesError)
            <div class="alert crit" style="margin-top:12px">{{ $sitesError }}
                @if (str_contains($sitesError, 'scope'))<br>Google did not give Search Console access. Click <strong>Reconnect with Google</strong> below and, on Google's screen, tick the box for Search Console data.@endif
            </div>
        @elseif ($sites === [])
            <div class="empty">This Google account cannot see any Search Console properties. Add it as a user of the site in Search Console (Settings → Users and permissions), or connect a different account.</div>
        @elseif ($canManage)
            <form method="post" action="{{ route('gsc.property', $project) }}" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px;align-items:center">
                @csrf
                <label for="property" class="sr">Property</label>
                <select id="property" name="property" class="in" style="flex:1 1 320px;width:auto">
                    @foreach ($sites as $site)
                        <option value="{{ $site }}" @selected($site === ($property ?? $suggested))>{{ $site }}{{ $site === $suggested ? ' (matches this project)' : '' }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Use this property</button>
            </form>
            @if (! $suggested)<div class="hint">None of these match {{ $project->domain }} exactly. Pick the right one, or add the site to Search Console first.</div>@endif
        @endif
        @if ($canManage)
            <div style="display:flex;gap:16px;align-items:center;flex-wrap:wrap;margin-top:14px">
                <form method="post" action="{{ route('google.connect', $project) }}">@csrf<button class="btn2 btn-sm" type="submit">Reconnect with Google</button></form>
                <form method="post" action="{{ route('google.disconnect', $project) }}">@csrf<button class="linkbtn" type="submit" style="color:#B91C1C">Disconnect Google</button></form>
            </div>
        @endif
    </section>
@else
    <section class="card" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
        <div class="small">
            <strong>{{ $property }}</strong> · connected as {{ $connection->google_email ?? 'Google account' }}
            <div class="muted xs" style="margin-top:2px">
                @if (! empty($gsc['synced_at']))
                    Updated {{ \Illuminate\Support\Carbon::parse($gsc['synced_at'])->diffForHumans() }}. Search terms cover {{ \Illuminate\Support\Carbon::parse($gsc['period'][0])->format('j M') }} – {{ \Illuminate\Support\Carbon::parse($gsc['period'][1])->format('j M Y') }}. Updates daily; Google's latest 1–2 days are still filling in.
                @else
                    Waiting for the first update…
                @endif
            </div>
        </div>
        @if ($canManage)
        <div style="display:flex;gap:10px;flex-wrap:wrap">
            <form method="post" action="{{ route('gsc.sync', $project) }}">@csrf<button class="btn2 btn-sm" type="submit">Update now</button></form>
            <a class="btn2 btn-sm" href="{{ route('gsc.index', [$project, 'change' => 1]) }}">Change property</a>
            <form method="post" action="{{ route('google.connect', $project) }}">@csrf<button class="btn2 btn-sm" type="submit">Reconnect</button></form>
        </div>
        @endif
    </section>

    @if (! empty($gsc['error']))
        <div class="alert crit" role="alert">The last update failed: {{ $gsc['error'] }}</div>
    @endif

    @if (! $hasData)
        <section class="card"><div class="empty">No data yet. The first update runs within a minute or two; refresh this page.</div></section>
    @else
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr))">
            @foreach ([
                ['Clicks', Ui::num($now['clicks']), $change($now['clicks'], $before['clicks'] ?? null)],
                ['Impressions', Ui::num($now['impressions']), $change($now['impressions'], $before['impressions'] ?? null)],
                ['Click-through rate', round($now['ctr'] * 100, 1).'%', $change($now['ctr'], $before['ctr'] ?? null)],
                ['Average position', $now['position'] ? number_format($now['position'], 1) : '—', $change($now['position'], $before['position'] ?? null, true)],
            ] as [$label, $value, $delta])
                <div class="card">
                    <div class="big">{{ $value }}</div>
                    <div class="muted small">{{ $label }}, last 28 days
                        @if ($delta)<span class="pill {{ $delta['good'] ? 'ok' : 'crit' }}" style="margin-left:4px">{{ $delta['text'] }}</span>@endif
                    </div>
                </div>
            @endforeach
        </div>

        <section class="card">
            <p class="ct">Clicks per day</p>
            @php $max = max(1, (int) $daily->max('clicks')); @endphp
            <div class="mini" style="height:110px" role="img" aria-label="Daily clicks over the last 28 days">
                @foreach ($daily as $d)
                    <span title="{{ \Illuminate\Support\Carbon::parse($d->date)->format('D j M') }}: {{ $d->clicks }} clicks, {{ $d->impressions }} impressions" style="height:{{ max(3, round($d->clicks / $max * 100)) }}%"></span>
                @endforeach
            </div>
            <div class="muted xs" style="display:flex;justify-content:space-between;margin-top:6px">
                <span>{{ $daily->first() ? \Illuminate\Support\Carbon::parse($daily->first()->date)->format('j M') : '' }}</span>
                <span>{{ $daily->last() ? \Illuminate\Support\Carbon::parse($daily->last()->date)->format('j M') : '' }}</span>
            </div>
        </section>

        @if ($canManage)<form method="post" action="{{ route('gsc.keywords', $project) }}" id="addkw">@csrf</form>@endif

        <section class="card" style="padding:0">
            <div style="padding:18px 20px 8px;display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
                <div><p class="ct" style="margin:0">Almost page 1</p><div class="muted xs">Searches where the site ranks 4–20 and is seen often. Small on-page improvements here bring the quickest new clicks.</div></div>
                @if ($canManage && $opportunities->isNotEmpty())<button class="btn2 btn-sm" type="submit" form="addkw">Add ticked to keyword tracker</button>@endif
            </div>
            @if ($opportunities->isEmpty())
                <div class="empty">No search terms in positions 4–20 with 20+ impressions yet.</div>
            @else
            <div class="scroll"><table class="data">
                <thead><tr>@if ($canManage)<th></th>@endif<th>Search term</th><th>Page</th><th>Position</th><th>Impressions</th><th>Clicks</th><th>CTR</th></tr></thead>
                <tbody>
                @foreach ($opportunities as $q)
                    <tr>
                        @if ($canManage)<td><input type="checkbox" name="rows[]" value="{{ $q->id }}" form="addkw" aria-label="Add {{ $q->query }}" @disabled(isset($tracked[mb_strtolower($q->query)]))></td>@endif
                        <td style="font-weight:500;white-space:normal;min-width:180px">{{ $q->query }} @if (isset($tracked[mb_strtolower($q->query)]))<span class="pill neutral">Tracked</span>@endif</td>
                        <td class="url"><a href="{{ $q->page }}" target="_blank" rel="noopener">{{ Ui::path($q->page) }}</a></td>
                        <td><span class="pill {{ $q->position <= 10 ? 'warn' : 'neutral' }}">{{ number_format($q->position, 1) }}</span></td>
                        <td>{{ Ui::num($q->impressions) }}</td><td>{{ Ui::num($q->clicks) }}</td><td>{{ round($q->ctr * 100, 1) }}%</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            @endif
        </section>

        <div class="row-wrap">
        <section class="card" style="flex:3 1 520px;padding:0">
            <div style="padding:18px 20px 8px;display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
                <div><p class="ct" style="margin:0">Top search terms</p><div class="muted xs">{{ Ui::num($queryCount) }} different searches in the last 28 days. Google hides very rare searches for privacy.</div></div>
                @if ($canManage)<button class="btn2 btn-sm" type="submit" form="addkw">Add ticked to keyword tracker</button>@endif
            </div>
            <div class="scroll"><table class="data">
                <thead><tr>@if ($canManage)<th></th>@endif<th>Search term</th><th>Clicks</th><th>Impressions</th><th>CTR</th><th>Position</th><th>Pages</th></tr></thead>
                <tbody>
                @forelse ($topQueries as $q)
                    <tr>
                        @if ($canManage)<td><input type="checkbox" name="rows[]" value="{{ $q->id }}" form="addkw" aria-label="Add {{ $q->query }}" @disabled(isset($tracked[mb_strtolower($q->query)]))></td>@endif
                        <td style="font-weight:500;white-space:normal;min-width:180px">{{ $q->query }} @if (isset($tracked[mb_strtolower($q->query)]))<span class="pill neutral">Tracked</span>@endif</td>
                        <td>{{ Ui::num((int) $q->clicks) }}</td><td>{{ Ui::num((int) $q->impressions) }}</td>
                        <td>{{ $q->impressions > 0 ? round($q->clicks / $q->impressions * 100, 1) : 0 }}%</td>
                        <td>{{ $q->position !== null ? number_format((float) $q->position, 1) : '—' }}</td>
                        <td>@if ($q->pages > 1)<span class="pill warn" title="More than one page shows up for this search">{{ $q->pages }}</span>@else 1 @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="muted">No search terms yet.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>

        <section class="card" style="flex:2 1 320px;padding:0">
            <div style="padding:18px 20px 8px"><p class="ct" style="margin:0">Top pages</p><div class="muted xs">By clicks from Google search.</div></div>
            <div class="scroll"><table class="data">
                <thead><tr><th>Page</th><th>Clicks</th><th>Impr.</th><th>Terms</th></tr></thead>
                <tbody>
                @foreach ($pages as $p)
                    <tr>
                        <td class="url"><a href="{{ $p->page }}" target="_blank" rel="noopener" title="{{ $p->page }}">{{ Ui::path($p->page) }}</a></td>
                        <td>{{ Ui::num((int) $p->clicks) }}</td><td>{{ Ui::num((int) $p->impressions) }}</td><td>{{ (int) $p->terms }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        </div>
    @endif
@endif
@endsection
