@extends('layouts.app', ['title' => 'Analytics · '.$project->domain])

@section('content')
@include('partials.project-header', ['section' => 'Analytics'])

@php
    $change = function ($now, $before) {
        if ($before === null || $now === null || (float) $before == 0.0) return null;
        $pct = ($now - $before) / $before * 100;
        if (round($pct, 1) == 0.0) return null;
        return ['text' => ($pct > 0 ? '+' : '').round($pct, 1).'%', 'good' => $pct > 0];
    };
    $connectForm = fn (string $label, string $class = 'btn') => '<form method="post" action="'.e(route('google.connect', $project)).'">'.csrf_field().'<input type="hidden" name="return" value="ga4"><button class="'.$class.'" type="submit">'.e($label).'</button></form>';
@endphp

@if (! $configured)
    <section class="card">
        <p class="ct">Google sign-in is not set up yet</p>
        <div class="muted small" style="line-height:1.7">An admin adds a Google OAuth client to the server once (GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in .env), with the redirect address <span class="mono">{{ route('google.callback') }}</span>.</div>
    </section>
@elseif (! $connection || ! $allowed)
    <section class="card" style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap">
        <div style="max-width:640px">
            <p class="ct">{{ $connection ? 'Allow Google Analytics access' : 'Connect Google Analytics' }}</p>
            <div class="muted small" style="line-height:1.7">
                @if ($connection)
                    The Google sign-in for this workspace ({{ $connection->google_email ?? 'a Google account' }}) only covers Search Console. Reconnect once and tick the Google Analytics box on Google's screen; Search Console keeps working as before.
                @else
                    See which pages bring visitors from Google search and which of them lead to sales, sign-ups or enquiries (GA4 key events). Access is read-only, and one sign-in covers every project in this workspace and Search Console too.
                @endif
            </div>
        </div>
        @if ($canManage)
            {!! $connectForm($connection ? 'Reconnect with Google' : 'Connect with Google') !!}
        @else
            <span class="muted small">Ask an owner or manager to connect it.</span>
        @endif
    </section>
@elseif (! $property || $changing)
    <section class="card">
        <p class="ct">Choose the Google Analytics 4 property for {{ $project->domain }}</p>
        <div class="muted small">Connected as {{ $connection->google_email ?? 'a Google account' }}.</div>
        @if ($error)
            <div class="alert crit" style="margin-top:12px">{{ $error }}</div>
        @elseif ($properties === [])
            <div class="empty">This Google account cannot see any GA4 properties. In Google Analytics, add it under Admin → Property access management (Viewer is enough), or connect a different account.</div>
        @elseif ($canManage)
            <form method="post" action="{{ route('ga4.property', $project) }}" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px;align-items:center">
                @csrf
                <label for="property" class="sr">Property</label>
                <select id="property" name="property" class="in" style="flex:1 1 320px;width:auto">
                    @foreach ($properties as $p)
                        <option value="{{ $p['id'] }}" @selected($p['id'] === ($property ?? $suggested))>{{ $p['name'] }} · {{ $p['account'] }}{{ $p['id'] === $suggested ? ' (matches this project)' : '' }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Use this property</button>
            </form>
        @endif
        @if ($canManage)
            <div style="margin-top:14px">{!! $connectForm('Reconnect with Google', 'btn2 btn-sm') !!}</div>
        @endif
    </section>
@else
    <section class="card" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
        <div class="small">
            <strong>{{ $ga4['name'] ?? $property }}</strong> · connected as {{ $connection->google_email ?? 'Google account' }}
            <div class="muted xs" style="margin-top:2px">
                @if (! empty($ga4['synced_at']))
                    Updated {{ \Illuminate\Support\Carbon::parse($ga4['synced_at'])->diffForHumans() }}. Landing pages cover {{ \Illuminate\Support\Carbon::parse($ga4['period'][0])->format('j M') }} – {{ \Illuminate\Support\Carbon::parse($ga4['period'][1])->format('j M Y') }}, organic search only. Updates daily.
                @else
                    Waiting for the first update…
                @endif
            </div>
        </div>
        @if ($canManage)
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                <form method="post" action="{{ route('ga4.sync', $project) }}">@csrf<button class="btn2 btn-sm" type="submit">Update now</button></form>
                <a class="linkbtn" href="{{ route('ga4.index', [$project, 'change' => 1]) }}">Change property</a>
            </div>
        @endif
    </section>

    @if (! empty($ga4['error']))
        <div class="alert crit">The last update failed: {{ $ga4['error'] }}</div>
    @endif

    @if (! $hasData)
        <section class="card empty"><p class="ct">No data yet</p><div class="small">The first update is running. Refresh this page in a minute.</div></section>
    @else
        @php
            $c = $current ?? []; $p = $previous;
            $conv = ($c['organic_sessions'] ?? 0) ? round($c['organic_key_events'] / $c['organic_sessions'] * 100, 2) : null;
            $convBefore = ($p && $p['organic_sessions']) ? round($p['organic_key_events'] / $p['organic_sessions'] * 100, 2) : null;
            $share = ($c['sessions'] ?? 0) ? round($c['organic_sessions'] / $c['sessions'] * 100) : null;
            $tiles = [
                ['Organic sessions', number_format($c['organic_sessions'] ?? 0), $change($c['organic_sessions'] ?? null, $p['organic_sessions'] ?? null)],
                ['Organic key events', number_format($c['organic_key_events'] ?? 0), $change($c['organic_key_events'] ?? null, $p['organic_key_events'] ?? null)],
                ['Organic conversion rate', $conv !== null ? $conv.'%' : '–', $change($conv, $convBefore)],
                ['Share of all sessions from Google search', $share !== null ? $share.'%' : '–', null],
            ];
            if (($c['revenue'] ?? 0) > 0) $tiles[] = ['Revenue (all traffic)', number_format($c['revenue'], 2), $change($c['revenue'], $p['revenue'] ?? null)];
            $series = $series ?? [];
            $maxS = max(1, ...(array_column($series, 'organic') ?: [1]));
            $w = 900; $h = 140; $n = max(1, count($series) - 1);
            $pts = collect($series)->map(fn ($d, $i) => round($i / $n * $w, 1).','.round($h - $d['organic'] / $maxS * ($h - 10), 1))->implode(' ');
        @endphp
        <div class="grid g220">
            @foreach ($tiles as [$label, $value, $delta])
                <div class="stat">
                    <div class="big">{{ $value }}</div>
                    <div class="muted xs">{{ $label }} · last 28 days</div>
                    @if ($delta)<div class="xs" style="margin-top:4px;font-weight:600;color:{{ $delta['good'] ? '#166534' : '#B91C1C' }}">{{ $delta['text'] }} vs the 28 days before</div>@endif
                </div>
            @endforeach
        </div>

        <section class="card">
            <p class="ct">Organic sessions per day</p>
            <div class="muted xs">Last {{ count($series) }} days. Peak {{ number_format($maxS) }} on {{ \Illuminate\Support\Carbon::parse(collect($series)->sortByDesc('organic')->first()['date'])->format('j M') }}.</div>
            <svg viewBox="0 0 {{ $w }} {{ $h }}" preserveAspectRatio="none" style="width:100%;height:150px;margin-top:12px" role="img" aria-label="Organic sessions per day">
                <polyline points="0,{{ $h }} {{ $pts }} {{ $w }},{{ $h }}" fill="#EEF2FF" stroke="none"/>
                <polyline points="{{ $pts }}" fill="none" stroke="#4F46E5" stroke-width="2" vector-effect="non-scaling-stroke"/>
            </svg>
        </section>

        @if ($opportunities)
        <section class="card">
            <p class="ct">Visitors but no results</p>
            <div class="muted xs" style="margin-bottom:10px">These pages get organic visits but no key events. Check the offer, the call to action and that the right events are set up in GA4.</div>
            <div class="list">
                @foreach ($opportunities as $o)<div><span class="url">{{ $o['page'] }}</span><span class="xs muted">{{ $o['why'] }}</span></div>@endforeach
            </div>
        </section>
        @endif

        <section class="card">
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:baseline">
                <p class="ct" style="margin:0">Organic landing pages</p>
                @if (! $hasGsc)<span class="muted xs">Connect Search Console to see Google clicks and position next to each page.</span>@endif
            </div>
            <div class="scroll" style="margin-top:12px">
                <table class="data">
                    <thead><tr><th>Landing page</th><th style="text-align:right">Sessions</th><th style="text-align:right">Engaged</th><th style="text-align:right">Key events</th><th style="text-align:right">Conv. rate</th>@if ($hasGsc)<th style="text-align:right">Google clicks</th><th style="text-align:right">Impressions</th><th style="text-align:right">Avg position</th>@endif</tr></thead>
                    <tbody>
                    @forelse ($pages as $row)
                        <tr>
                            <td><span class="url" title="{{ $row['page'] }}">{{ $row['page'] }}</span></td>
                            <td style="text-align:right">{{ number_format($row['sessions']) }}</td>
                            <td style="text-align:right">{{ $row['engagement_rate'] !== null ? round($row['engagement_rate'] * 100).'%' : '–' }}</td>
                            <td style="text-align:right">{{ number_format($row['key_events']) }}</td>
                            <td style="text-align:right">{{ $row['conversion_rate'] !== null ? round($row['conversion_rate'] * 100, 2).'%' : '–' }}</td>
                            @if ($hasGsc)
                                <td style="text-align:right">{{ $row['gsc_clicks'] !== null ? number_format($row['gsc_clicks']) : '–' }}</td>
                                <td style="text-align:right">{{ $row['gsc_impressions'] !== null ? number_format($row['gsc_impressions']) : '–' }}</td>
                                <td style="text-align:right">{{ $row['gsc_position'] ?? '–' }}</td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="8" class="muted">No organic landing pages in the last 28 days.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endif
@endsection
