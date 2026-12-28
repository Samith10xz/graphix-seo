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
    @php $posLink = fn ($k) => route('keywords.index', [$project, 'pos' => $k]).'#map'; @endphp
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-top:12px">
        @foreach ([['top3', $ranks['top3'], 'in the top 3', ''], ['top10', $ranks['top10'], 'on page 1 (top 10)', ''], ['top100', $ranks['top100'], 'in the top 100', ''], ['up', '▲ '.$ranks['up'], 'moved up', '#166534'], ['down', '▼ '.$ranks['down'], 'moved down', '#B91C1C']] as [$k, $n, $label, $color])
            <a href="{{ $posLink($k) }}" class="statlink {{ $pos === $k ? 'on' : '' }}" style="text-decoration:none;color:inherit;border-radius:10px;padding:6px 8px;margin:-6px -8px" title="Show these keywords">
                <div class="big" style="{{ $color ? 'color:'.$color : '' }}">{{ $n }}</div>
                <div class="muted small" style="text-decoration:underline;text-underline-offset:3px">{{ $label }}</div>
            </a>
        @endforeach
    </div>
    @endif
</section>

@if ($keywords->isNotEmpty() || $parked->isNotEmpty())
@php $sortLink = fn ($k) => route('keywords.index', array_filter([$project, 'show' => $view === 'parked' ? 'parked' : null, 'pos' => $pos, 'sort' => $k])).'#map'; @endphp
<section class="card" id="map" style="padding:0">
    <div style="padding:18px 20px 8px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
        <div><p class="ct" style="margin:0">Keyword Map</p><div class="muted xs">The keywords the SEO plan works on. Each step moves them on: {{ implode(' → ', Keyword::STAGES) }}.</div></div>
        <div style="display:flex;gap:8px">
            <a class="chip {{ $view === 'targeting' ? 'on' : '' }}" href="{{ route('keywords.index', $project) }}#map">Targeting <b>{{ $keywords->count() }}</b></a>
            @if ($parked->isNotEmpty())<a class="chip {{ $view === 'parked' ? 'on' : '' }}" href="{{ route('keywords.index', [$project, 'show' => 'parked']) }}#map">Not targeting <b>{{ $parked->count() }}</b></a>@endif
        </div>
    </div>
    @if ($pos)
    <div style="padding:0 20px 10px;display:flex;gap:8px;align-items:center">
        <span class="chip on">{{ \App\Modules\Keywords\Http\KeywordController::POSITION_FILTERS[$pos] }} <b>{{ $listed->total() }}</b></span>
        <a href="{{ route('keywords.index', array_filter([$project, 'show' => $view === 'parked' ? 'parked' : null])) }}#map" class="small">Show all keywords</a>
    </div>
    @endif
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
    @include('partials.pager', ['p' => $listed, 'label' => 'Keyword Map pages'])
</section>
@endif

<section class="card" id="onpage" style="padding:0;overflow:hidden">
    <div style="padding:18px 20px 10px">
        <p class="ct" style="margin:0">On-page check</p>
        <div class="muted xs">For each keyword: the page that uses it best (its target page when one is set), how well, and what that page is missing. Biggest searches needing work come first.</div>
    </div>
    @if ($keywords->isEmpty())
        <div class="empty">Add your target keywords on the right to see how your pages use them.</div>
    @elseif (! $crawl)
        <div class="empty">Keyword usage is checked after the first crawl finishes.</div>
    @else
        @php $opLink = fn ($k) => route('keywords.index', array_filter([$project, 'op' => $k, 'pos' => $pos, 'show' => $view === 'parked' ? 'parked' : null])).'#onpage'; @endphp
        <div style="display:flex;flex-wrap:wrap;gap:8px;padding:0 20px 12px">
            <a class="chip {{ ! $op ? 'on' : '' }}" href="{{ $opLink(null) }}">All <b>{{ $onpage->count() }}</b></a>
            @foreach (\App\Modules\Keywords\Http\KeywordController::ONPAGE_FILTERS as $k => $label)
                @if ($onpageCounts[$k] > 0)<a class="chip {{ $op === $k ? 'on' : '' }}" href="{{ $opLink($k) }}">{{ $label }} <b>{{ $onpageCounts[$k] }}</b></a>@endif
            @endforeach
        </div>
        <div class="scroll">
        <table class="data">
            <thead><tr><th>Keyword</th><th>Best page</th><th style="min-width:150px">On-page score</th><th>Missing on that page</th><th></th></tr></thead>
            <tbody>
            @forelse ($onpageRows as $r)
                @php
                    $kw = $r['keyword'];
                    $col = ['good' => '#16A34A', 'work' => '#D97706', 'poor' => '#DC2626', 'missing' => '#94A3B8'][$r['state']];
                    $word = ['good' => 'Good', 'work' => 'Needs work', 'poor' => 'Poor', 'missing' => 'Not on any page'][$r['state']];
                @endphp
                <tr>
                    <td style="font-weight:500">{{ $kw->keyword }}@if ($kw->volume)<div class="muted xs">{{ Ui::num($kw->volume) }} searches/mo</div>@endif</td>
                    <td class="url">
                        @if ($r['url']){{ Ui::path($r['url']) }}@if ($r['usage']->is_target) <span class="pill neutral" style="font-size:11px">target</span>@endif
                            @if ($r['pages'] >= 2)<div class="xs" style="color:#B91C1C">{{ $r['pages'] }} pages compete</div>@endif
                        @else <span class="muted">—</span> @endif
                    </td>
                    <td>
                        @if ($r['score'] !== null)
                            <div style="display:flex;align-items:center;gap:8px">
                                <div style="flex:1;height:8px;background:#F1F5F9;border-radius:99px;overflow:hidden" role="img" aria-label="Score {{ $r['score'] }} of 100"><div style="width:{{ $r['score'] }}%;height:100%;background:{{ $col }}"></div></div>
                                <strong style="min-width:22px;text-align:right">{{ $r['score'] }}</strong>
                            </div>
                        @endif
                        <div class="xs" style="color:{{ $col }};font-weight:600;margin-top:2px">{{ $word }}</div>
                    </td>
                    <td class="small" style="white-space:normal;min-width:240px;max-width:340px">
                        @if ($r['state'] === 'missing')<span class="muted">Add it to the title, H1 and first paragraph of the page you want to rank.</span>
                        @elseif ($r['missing'] === [])<span class="muted">Nothing</span>
                        @else
                            @foreach (array_slice($r['missing'], 0, 3) as $m)<span class="pill neutral" style="margin:0 4px 4px 0;font-weight:500">{{ $m }}</span>@endforeach
                            @if (count($r['missing']) > 3)<span class="muted xs">+{{ count($r['missing']) - 3 }} more</span>@endif
                        @endif
                    </td>
                    <td>@if ($r['usage'])<a href="{{ route('keywords.index', [$project, 'k' => $kw->id, 'p' => $r['usage']->page_id]) }}#checks" style="white-space:nowrap">How to fix →</a>@endif</td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">No keywords here.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
        @include('partials.pager', ['p' => $onpageRows, 'label' => 'On-page check pages'])
    @endif
</section>



@if ($selKeyword && $selUsage && $selPage)
<section class="card" id="checks">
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


<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));align-items:start">
    <section class="card">
        <p class="ct">Add keywords</p>
        <form method="post" action="{{ route('keywords.store', $project) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            @csrf
            <label for="keywords" class="sr">Keywords</label>
            <textarea id="keywords" name="keywords" class="in" rows="5" placeholder="first keyword&#10;second keyword, /target-page/" required>{{ old('keywords') }}</textarea>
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
</div>
@endsection
