@extends('layouts.app', ['title' => 'Keywords · '.$project->domain])
@use('App\Support\Ui')
@use('Illuminate\Support\Str')
@use('App\Modules\Keywords\Models\Keyword')
@use('App\Modules\Keywords\Ranks\RankService')

@section('content')
@include('partials.project-header', ['section' => 'Keyword Tracker'])

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(180px,1fr))">
    <div class="card"><div class="big">{{ $summary['tracked'] }}</div><div class="muted small">keywords tracked</div></div>
    <div class="card"><div class="big" style="color:#166534">{{ $summary['well_placed'] }}</div><div class="muted small">well placed (score 75+)</div></div>
    <div class="card"><div class="big" style="color:#B45309">{{ $summary['needs_fixes'] }}</div><div class="muted small">need on-page fixes</div></div>
    <div class="card"><div class="big" style="color:#B91C1C">{{ $summary['cannibalised'] }}</div><div class="muted small">cannibalised: 2+ pages compete</div></div>
</div>

<section class="card">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px">
        <div>
            <p class="ct">Google positions</p>
            <div class="muted xs">Google {{ \App\Support\Markets::name($project->markets()[0]['country']) }}, mobile, checked every week.
                @if ($ranks['last']) Last check {{ \Illuminate\Support\Carbon::parse($ranks['last'])->format('j M') }}. @endif
                @if ($ranks['waiting']) {{ $ranks['waiting'] }} check(s) waiting for Google results. @endif
            </div>
        </div>
        <form method="post" action="{{ route('keywords.ranks', $project) }}">@csrf<button class="btn2 btn-sm" type="submit">Check positions now</button></form>
    </div>
    @if ($ranks['checked'] === 0)
        <div class="muted small" style="margin-top:10px">No positions yet. Press <strong>Check positions now</strong>, or they come in with the next morning check.</div>
    @else
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-top:12px">
        <div><div class="big">{{ $ranks['top3'] }}</div><div class="muted small">in the top 3</div></div>
        <div><div class="big">{{ $ranks['top10'] }}</div><div class="muted small">on page 1 (top 10)</div></div>
        <div><div class="big">{{ $ranks['top100'] }}</div><div class="muted small">in the top 100</div></div>
        <div><div class="big" style="color:#166534">▲ {{ $ranks['up'] }}</div><div class="muted small">moved up</div></div>
        <div><div class="big" style="color:#B91C1C">▼ {{ $ranks['down'] }}</div><div class="muted small">moved down</div></div>
    </div>
    @endif
</section>

<div class="row-wrap">
<section class="card" style="flex:3 1 520px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
        <div><p class="ct">Keyword × page heatmap</p><div class="muted xs">On-page keyword score 0–100 from the latest crawl. Outlined cell = the page this keyword is mapped to. Click a cell for placement checks.</div></div>
        <div style="display:flex;gap:12px;font-size:12px;align-items:center;flex-wrap:wrap">
            <span><span class="c g" style="display:inline-flex;height:14px;min-width:22px;margin-right:6px;vertical-align:middle"></span>75+</span>
            <span><span class="c a" style="display:inline-flex;height:14px;min-width:22px;margin-right:6px;vertical-align:middle"></span>40–74</span>
            <span><span class="c r" style="display:inline-flex;height:14px;min-width:22px;margin-right:6px;vertical-align:middle"></span>under 40</span>
        </div>
    </div>

    @if ($keywords->isEmpty())
        <div class="empty">Add your target keywords on the right to see where each page uses them.</div>
    @elseif (! $crawl)
        <div class="empty">Keyword usage is checked after the first crawl finishes.</div>
    @elseif ($columns->isEmpty())
        <div class="empty">No tracked keyword was found on any page yet. If you just added keywords, the check runs within a minute or two.
            <form method="post" action="{{ route('keywords.analyse', $project) }}" style="margin-top:12px">@csrf<button class="btn2 btn-sm" type="submit">Re-check now</button></form>
        </div>
    @else
    <div class="scroll" style="margin-top:12px">
        <table class="heat">
            <thead><tr>
                <th class="l">Keyword</th><th>Volume</th><th>KD</th>
                @foreach ($columns as $col)
                    <th title="{{ $col->url }}">{{ Str::limit(trim(Ui::path($col->url), '/') ?: 'Home', 16) }}</th>
                @endforeach
                <th>Best</th>
            </tr></thead>
            <tbody>
            @foreach ($keywords as $kw)
                @php $rows = $usage->get($kw->id, collect())->keyBy('page_id'); @endphp
                <tr class="{{ $selKeyword?->id === $kw->id ? 'sel' : '' }}">
                    <td class="kw"><a href="{{ route('keywords.index', [$project, 'k' => $kw->id]) }}" style="color:inherit;text-decoration:none">{{ $kw->keyword }}</a></td>
                    <td class="m">{{ $kw->volume !== null ? Ui::num($kw->volume) : ($kw->volume_range ?: '—') }}</td>
                    <td class="m">{{ $kw->difficulty ?? '—' }}</td>
                    @foreach ($columns as $col)
                        @php $u = $rows->get($col->id); @endphp
                        <td>
                            @if ($u)
                                <a class="c {{ Ui::heatClass($u->score) }} {{ $u->is_target ? 't' : '' }} {{ $selUsage?->id === $u->id ? 'on' : '' }}" href="{{ route('keywords.index', [$project, 'k' => $kw->id, 'p' => $col->id]) }}" title="{{ $kw->keyword }} on {{ Ui::path($col->url) }}">{{ $u->score }}</a>
                            @else
                                <span class="c e">–</span>
                            @endif
                        </td>
                    @endforeach
                    @php $best = $insights->bestScore($usage->get($kw->id, collect())); @endphp
                    <td class="m" style="font-weight:700">{{ $best ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</section>

<aside style="flex:2 1 320px;display:flex;flex-direction:column;gap:16px">
    <section class="card">
        <p class="ct">Add keywords</p>
        <form method="post" action="{{ route('keywords.store', $project) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            @csrf
            <label for="keywords" class="sr">Keywords</label>
            <textarea id="keywords" name="keywords" class="in" rows="5" placeholder="courier service sri lanka, /&#10;international courier sri lanka, /cross-border/&#10;send parcel to uk" required>{{ old('keywords') }}</textarea>
            <div class="hint" style="margin-top:0">One per line. Optionally add the target page after a comma: <span class="mono">keyword, /page/</span>. Paste straight from your keyword map.</div>
            <button class="btn" type="submit">Add keywords</button>
        </form>
    </section>

    @foreach ($cannibalised->take(3) as $c)
    <section class="card" style="border-color:#FCA5A5">
        <span class="pill crit">Cannibalisation</span>
        <p class="ct" style="margin-top:10px">{{ $c['keyword']->keyword }}</p>
        <div class="muted small">{{ $c['rows']->count() }} pages compete for this keyword, so Google may switch between them.</div>
        <div style="display:flex;flex-direction:column;gap:8px;font-size:13px;margin-top:12px">
            @foreach ($c['rows'] as $r)
                <div style="display:flex;justify-content:space-between;gap:10px"><span class="mono">{{ Ui::path($pageUrls[$r->page_id] ?? null) }}{{ $r->is_target ? ' (target)' : '' }}</span><strong>{{ $r->score }}</strong></div>
            @endforeach
        </div>
        <div class="small" style="margin-top:12px">Fix: keep the phrase on one page (the target). Refocus the others on a related keyword and link them to the target page.</div>
    </section>
    @endforeach

    @if ($orphans->isNotEmpty())
    <section class="card">
        <p class="ct">Orphan keywords</p>
        <div class="muted small">Mapped to no page yet. Set a target page so each keyword has one home.</div>
        <div style="display:flex;flex-direction:column;gap:10px;font-size:13px;margin-top:12px">
            @foreach ($orphans->take(10) as $o)
                <form method="post" action="{{ route('keywords.update', [$project, $o]) }}" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                    @csrf @method('patch')
                    <span style="flex:1 1 140px">{{ $o->keyword }}</span>
                    <input class="in" name="target_url" placeholder="/page/" aria-label="Target page for {{ $o->keyword }}" style="min-height:34px;flex:1 1 110px;width:auto">
                    <button class="btn2 btn-sm" type="submit">Map</button>
                </form>
            @endforeach
            @if ($orphans->count() > 10)<div class="muted xs">+ {{ $orphans->count() - 10 }} more</div>@endif
        </div>
    </section>
    @endif
</aside>
</div>

@if ($selKeyword && $selUsage && $selPage)
<section class="card">
    <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;align-items:flex-start">
        <div><p class="ct">Placement checks</p><div class="small"><strong>{{ $selKeyword->keyword }}</strong> on <a class="mono" href="{{ route('crawler.explorer', [$project, 'p' => $selPage->id]) }}">{{ Ui::path($selPage->url) }}</a>{{ $selUsage->is_target ? ' (target page)' : '' }}</div></div>
        <span class="pill {{ $selUsage->score >= 75 ? 'ok' : ($selUsage->score >= 40 ? 'warn' : 'crit') }}">Score {{ $selUsage->score }}</span>
    </div>
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(240px,1fr));column-gap:28px;row-gap:0;margin-top:10px">
        @foreach (array_chunk($checkRows, 5) as $chunk)
            <div>
                @foreach ($chunk as $row)
                    <div class="ck"><span class="st {{ $row['state'] }}">{{ ['y' => '✓', 'n' => '✕', 'h' => '!'][$row['state']] }}</span><span style="flex:1">{{ $row['label'] }}</span><span class="muted">{{ $row['detail'] }}</span></div>
                @endforeach
            </div>
        @endforeach
    </div>
    @if ($fixes)
        <div style="background:#EEF2FF;border-radius:10px;padding:14px;margin-top:14px;font-size:13px;color:#312E81">
            <strong>Suggested fixes:</strong>
            <ul style="margin:8px 0 0;padding-left:18px">@foreach ($fixes as $fix)<li style="margin-bottom:4px">{{ $fix }}</li>@endforeach</ul>
        </div>
    @endif
</section>
@elseif ($selKeyword && $crawl && $keywords->isNotEmpty())
<section class="card">
    <p class="ct">Placement checks · {{ $selKeyword->keyword }}</p>
    <div class="muted small">This keyword was not found on any crawled page{{ $selKeyword->target_url ? ', including its target '.Ui::path($selKeyword->target_url) : '' }}. Add it to the title, H1 and first paragraph of the page you want to rank.</div>
</section>
@endif

@if ($keywords->isNotEmpty() || $parked->isNotEmpty())
@php $sortLink = fn ($k) => route('keywords.index', array_filter([$project, 'show' => $view === 'parked' ? 'parked' : null, 'sort' => $k])); @endphp
<section class="card" style="padding:0">
    <div style="padding:18px 20px 8px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
        <div><p class="ct" style="margin:0">Keyword Map</p><div class="muted xs">The keywords the SEO plan works on. Each step moves them on: {{ implode(' → ', Keyword::STAGES) }}.</div></div>
        <div style="display:flex;gap:8px">
            <a class="chip {{ $view === 'targeting' ? 'on' : '' }}" href="{{ route('keywords.index', $project) }}">Targeting <b>{{ $keywords->count() }}</b></a>
            @if ($parked->isNotEmpty())<a class="chip {{ $view === 'parked' ? 'on' : '' }}" href="{{ route('keywords.index', [$project, 'show' => 'parked']) }}">Not targeting <b>{{ $parked->count() }}</b></a>@endif
        </div>
    </div>
    <div class="scroll">
    <table class="data">
        <thead><tr>
            <th><a href="{{ $sortLink('keyword') }}" style="color:inherit">Keyword</a></th>
            <th><a href="{{ $sortLink('position') }}" style="color:inherit">Position{{ $sort === 'position' ? ' ↑' : '' }}</a></th>
            <th><a href="{{ $sortLink('change') }}" style="color:inherit">Change{{ $sort === 'change' ? ' ↓' : '' }}</a></th>
            <th>Trend</th>
            <th><a href="{{ $sortLink('volume') }}" style="color:inherit">Searches{{ $sort === 'volume' ? ' ↓' : '' }}</a></th>
            <th>KD</th><th>Stage</th><th>Ranking page</th><th>Target page</th><th>On-page</th><th></th>
        </tr></thead>
        <tbody>
        @forelse ($listed as $kw)
            @php
                $best = $insights->bestScore($usage->get($kw->id, collect()));
                $h = $history->get($kw->id, collect());
                $change = RankService::change($kw->position, $kw->position_prev, $h->count() >= 2);
            @endphp
            <tr>
                <td style="font-weight:500"><a href="{{ route('keywords.index', [$project, 'k' => $kw->id]) }}" style="color:inherit">{{ $kw->keyword }}</a></td>
                <td class="m" style="font-weight:700">
                    @if ($kw->rank_task_id && ! $kw->ranked_on)<span class="muted xs">checking…</span>
                    @elseif (! $kw->ranked_on) <span class="muted">—</span>
                    @else {{ $kw->position ?? '100+' }} @endif
                </td>
                <td class="m">
                    @if ($change === 'new')<span style="color:#166534">new</span>
                    @elseif ($change === 'lost')<span style="color:#B91C1C">lost</span>
                    @elseif (is_int($change) && $change > 0)<span style="color:#166534">▲ {{ $change }}</span>
                    @elseif (is_int($change) && $change < 0)<span style="color:#B91C1C">▼ {{ -$change }}</span>
                    @elseif ($change === 0)<span class="muted">=</span>
                    @else <span class="muted">—</span> @endif
                </td>
                <td>
                    @if ($h->count() >= 2)
                        @php
                            $pts = $h->values()->map(fn ($c, $i) => [$i, $c->position ?? 101]);
                            $n = max(1, $pts->count() - 1);
                            $path = $pts->map(fn ($p) => round($p[0] / $n * 70, 1).','.round(($p[1] - 1) / 100 * 22 + 1, 1))->implode(' ');
                        @endphp
                        <svg width="72" height="24" viewBox="0 0 72 24" role="img" aria-label="Position over the last {{ $h->count() }} checks"><polyline points="{{ $path }}" fill="none" stroke="#4F46E5" stroke-width="1.6"/></svg>
                    @else <span class="muted xs">—</span> @endif
                </td>
                <td class="m">{{ $kw->volume !== null ? Ui::num($kw->volume) : ($kw->volume_range ?: '—') }}</td>
                <td class="m">{{ $kw->difficulty ?? '—' }}</td>
                <td><span class="pill neutral">{{ Keyword::STAGES[$kw->stage] ?? ucfirst($kw->stage) }}</span></td>
                <td class="url">{{ $kw->ranking_url ? Ui::path($kw->ranking_url) : '—' }}</td>
                <td class="url">{{ $kw->target_url ? Ui::path($kw->target_url) : '—' }}</td>
                <td>@if ($best !== null)<span class="pill {{ $best >= 75 ? 'ok' : ($best >= 40 ? 'warn' : 'crit') }}">{{ $best }}</span>@else — @endif</td>
                <td style="white-space:nowrap">
                    <form method="post" action="{{ route('keywords.status', [$project, $kw]) }}" style="display:inline">
                        @csrf @method('patch')
                        <input type="hidden" name="status" value="{{ $kw->status === 'targeting' ? 'not_targeting' : 'targeting' }}">
                        <button class="linkbtn" type="submit">{{ $kw->status === 'targeting' ? 'Not targeting' : 'Target again' }}</button>
                    </form>
                    <form method="post" action="{{ route('keywords.destroy', [$project, $kw]) }}" onsubmit="return confirm('Remove “{{ addslashes($kw->keyword) }}” and its position history?')" style="display:inline;margin-left:10px">
                        @csrf @method('delete')
                        <button class="linkbtn" type="submit" style="color:#B91C1C">Remove</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="11" class="empty">No keywords here.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</section>
@endif
@endsection
