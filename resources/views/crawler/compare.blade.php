@extends('layouts.app', ['title' => 'Compare crawls · '.$project->domain])
@use('App\Support\Ui')
@use('Illuminate\Support\Str')
@use('App\Modules\Crawler\Services\CrawlCompare')

@section('content')
@include('partials.project-header', ['section' => 'Compare crawls'])

@if ($done->count() < 2)
    <section class="card empty">
        <p class="ct">Two finished crawls are needed</p>
        <div class="small">Run another crawl (Re-crawl, or set a weekly schedule in Crawl settings) and the changes show here.</div>
    </section>
@else
    <section class="card">
        <form method="get" action="{{ route('crawler.compare', $project) }}" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
            <div class="field"><label for="crawl">Newer crawl</label>
                <select id="crawl" name="crawl" class="in" style="width:auto">
                    @foreach ($done as $c)<option value="{{ $c->id }}" @selected($now?->id === $c->id)>{{ $c->finished_at?->format('j M Y, H:i') }} · {{ $c->pages_crawled }} pages</option>@endforeach
                </select></div>
            <div class="field"><label for="with">Compared with</label>
                <select id="with" name="with" class="in" style="width:auto">
                    @foreach ($done as $c)<option value="{{ $c->id }}" @selected($before?->id === $c->id)>{{ $c->finished_at?->format('j M Y, H:i') }} · {{ $c->pages_crawled }} pages</option>@endforeach
                </select></div>
            <button class="btn2" type="submit">Compare</button>
            <a class="linkbtn" href="{{ route('crawler.explorer', $project) }}" style="margin-left:auto">Back to Crawl Explorer</a>
        </form>
    </section>

    @if (! $result)
        <section class="card empty"><div class="small">Pick two different crawls.</div></section>
    @else
        @php
            $c = $result['counts'];
            $scoreDelta = ($result['now']['seo_score'] !== null && $result['before']['seo_score'] !== null) ? $result['now']['seo_score'] - $result['before']['seo_score'] : null;
        @endphp
        <div class="grid g220">
            <div class="stat"><div class="big">{{ Ui::num($result['before']['pages']) }} → {{ Ui::num($result['now']['pages']) }}</div><div class="muted xs">pages crawled</div></div>
            <div class="stat"><div class="big" style="color:{{ $scoreDelta === null ? 'inherit' : ($scoreDelta >= 0 ? '#166534' : '#B91C1C') }}">{{ $scoreDelta === null ? '—' : ($scoreDelta > 0 ? '+' : '').$scoreDelta }}</div><div class="muted xs">site SEO score change</div></div>
            <div class="stat"><div class="big" style="color:#166534">{{ Ui::num($c['fixed_issues']) }}</div><div class="muted xs">issues fixed</div></div>
            <div class="stat"><div class="big" style="color:{{ $c['new_issues'] ? '#B91C1C' : '#166534' }}">{{ Ui::num($c['new_issues']) }}</div><div class="muted xs">new issues</div></div>
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:8px">
            @foreach (CrawlCompare::LISTS as $key => $label)
                <a class="chip {{ $list === $key ? 'on' : '' }}" href="{{ route('crawler.compare', [$project, 'crawl' => $now->id, 'with' => $before->id, 'list' => $key]) }}">{{ $label }} <b>{{ Ui::num($c[$key]) }}</b></a>
            @endforeach
        </div>

        <section class="card" style="padding:0;overflow:hidden">
            <div class="scroll">
            <table class="data">
                @php $rows = $result['lists'][$list] ?? []; @endphp
                @if (in_array($list, ['added', 'removed'], true))
                    <thead><tr><th>Address</th><th>Status</th></tr></thead>
                    <tbody>
                    @forelse ($rows as $r)
                        <tr><td><span class="url" title="{{ $r['url'] }}">{{ Ui::path($r['url']) }}</span></td><td><span class="pill {{ Ui::statusClass($r['status']) }}">{{ $r['status'] ?? '—' }}</span></td></tr>
                    @empty
                        <tr><td colspan="2" class="empty">None.</td></tr>
                    @endforelse
                    </tbody>
                @elseif (in_array($list, ['new_issues', 'fixed_issues'], true))
                    <thead><tr><th>Address</th><th>Severity</th><th>Issue</th></tr></thead>
                    <tbody>
                    @forelse ($rows as $r)
                        <tr>
                            <td>@if ($r['url'])<span class="url" title="{{ $r['url'] }}">{{ Ui::path($r['url']) }}</span>@else <span class="muted">Whole site</span> @endif</td>
                            <td><span class="pill {{ Ui::severityClass($r['severity']) }}">{{ ucfirst($r['severity']) }}</span></td>
                            <td style="white-space:normal;min-width:320px"><a href="{{ route('crawler.issues', [$project, 'code' => $r['code']]) }}" style="color:inherit">{{ Str::limit($r['message'], 180) }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty">None.</td></tr>
                    @endforelse
                    </tbody>
                @else
                    <thead><tr><th>Address</th><th>Before</th><th>Now</th></tr></thead>
                    <tbody>
                    @forelse ($rows as $r)
                        <tr>
                            <td><span class="url" title="{{ $r['url'] }}">{{ Ui::path($r['url']) }}</span></td>
                            @foreach (['before', 'after'] as $k)
                                <td style="white-space:normal;min-width:220px;max-width:420px">
                                    @if ($list === 'status')<span class="pill {{ Ui::statusClass($r[$k]) }}">{{ $r[$k] ?? '—' }}</span>
                                    @else {{ $r[$k] !== null && $r[$k] !== '' ? Str::limit((string) $r[$k], 200) : '—' }} @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty">None.</td></tr>
                    @endforelse
                    </tbody>
                @endif
            </table>
            </div>
            @if (($c[$list] ?? 0) > count($rows))<div class="pager"><span>Showing the first {{ count($rows) }} of {{ Ui::num($c[$list]) }}</span></div>@endif
        </section>
    @endif
@endif
@endsection
