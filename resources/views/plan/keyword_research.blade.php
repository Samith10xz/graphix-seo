@extends('layouts.app', ['title' => 'Keyword Research · '.$project->domain])
@use('App\Support\Ui')
@use('App\Support\Markets')
@use('App\Modules\Keywords\Services\KeywordResearch')

@if ($step->status === 'generating')
    @push('scripts')<script>setTimeout(() => location.reload(), 10000)</script>@endpush
@endif

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php
    $d = $step->data ?? [];
    $market = $d['market'] ?? $project->markets()[0];
    $link = fn (array $q) => route('plan.show', array_merge([$project, 'keyword_research'], array_filter(['topic' => $topic !== 'on' ? $topic : null, 'verdict' => $verdict, 'source' => $source, 'intent' => $intent, 'q' => $search ?: null, 'sort' => $sort !== 'score' ? $sort : null]), $q));
    $intentShort = ['informational' => 'I', 'commercial' => 'C', 'transactional' => 'T', 'navigational' => 'N'];
@endphp

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. Approve Competitor Analysis first.</div></section>
@else
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));align-items:start">
    <section class="card">
        <p class="ct">1 · Find keywords</p>
        <div class="muted small" style="line-height:1.6;margin-bottom:10px">
            Pulls keyword ideas around your seed phrases, what {{ $project->domain }} already ranks for, what your top {{ KeywordResearch::COMPETITORS }} competitors rank for that you don't, and your Search Console searches, for Google {{ Markets::name($market['country']) }}.
            Competitors' brand names are left out.
        </div>
        @if ($canManage && ! $step->isApproved())
        <form method="post" action="{{ route('research.run', $project) }}" style="display:flex;flex-direction:column;gap:10px">
            @csrf
            <div class="field"><label for="seeds">Seed phrases (one per line, up to {{ KeywordResearch::MAX_SEEDS }})</label>
                <textarea id="seeds" name="seeds" class="in" rows="5" placeholder="organic baby clothes&#10;gender neutral baby clothes">{{ old('seeds', implode("\n", $defaultSeeds)) }}</textarea></div>
            <div class="field"><label for="exclude">Leave out keywords containing (optional)</label>
                <input id="exclude" name="exclude" class="in" placeholder="e.g. jellycat, primark, free" value="{{ old('exclude', implode(', ', $d['exclude'] ?? [])) }}"></div>
            <div><button class="btn" type="submit" @disabled($step->status === 'generating')>{{ empty($d['candidates']) ? 'Find keywords' : 'Find keywords again' }}</button></div>
            <div class="hint">Costs about 5–10 cents of DataForSEO credit; results are reused for a week.</div>
        </form>
        @endif
    </section>

    <section class="card">
        <p class="ct">2 · Build the Keyword Map</p>
        <div class="muted small" style="line-height:1.6">Tick the keywords worth targeting and press <strong>Add to Keyword Map</strong>. They go to the Keyword Tracker with their volume, difficulty and intent, ready for the next steps (intent, clustering, mapping to pages).</div>
        <div style="display:flex;gap:16px;align-items:baseline;margin-top:12px">
            <div class="big">{{ $mapCount }}</div>
            <div class="muted small">keywords in the map · at least {{ \App\Modules\Plan\Handlers\KeywordResearchHandler::MIN_KEYWORDS }} needed to approve</div>
        </div>
        <a class="linkbtn" href="{{ route('keywords.index', $project) }}">Open the Keyword Tracker</a>
        <div class="hint" style="margin-top:10px">Score = √searches × (100 − difficulty) ÷ 10. <strong>Quick win</strong>: 300+ searches at difficulty 25 or less. <strong>Strong</strong>: score 250+ at difficulty 40 or less. <strong>Long game</strong>: worth it, but not first.</div>
    </section>
</div>

@foreach ($d['problems'] ?? [] as $src => $msg)
    <div class="alert warn">{{ KeywordResearch::SOURCES[$src] ?? ucfirst($src) }}: {{ $msg }}</div>
@endforeach

@if ($step->status === 'generating')
    <section class="card empty"><span class="pulse" aria-hidden="true"></span> Finding keywords… this page refreshes by itself.</section>
@elseif (empty($d['candidates']))
    <section class="card empty"><p class="ct">No keywords yet</p><div class="small">Check the seed phrases above and press Find keywords.</div></section>
@else
    <div class="muted xs">{{ Ui::num($topicCounts['on'] + $topicCounts['off']) }} keywords found {{ isset($d['generated_at']) ? \Illuminate\Support\Carbon::parse($d['generated_at'])->diffForHumans() : '' }} for Google {{ Markets::name($market['country']) }}.
        @if ($topicCounts['off'] > 0)
            Showing the {{ Ui::num($topicCounts['on']) }} on your topic (they have two words of one of your seed phrases, or you already rank for them). Missing a product type? Add it as a seed phrase..
        @endif
    </div>
    @if ($topicCounts['off'] > 0)
        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
            <span class="muted xs">Topic:</span>
            <a class="chip {{ $topic === 'on' ? 'on' : '' }}" href="{{ $link(['topic' => null, 'verdict' => null, 'source' => null, 'page' => null]) }}">On topic <b>{{ Ui::num($topicCounts['on']) }}</b></a>
            <a class="chip {{ $topic === 'off' ? 'on' : '' }}" href="{{ $link(['topic' => 'off', 'verdict' => null, 'source' => null, 'page' => null]) }}">Off topic <b>{{ Ui::num($topicCounts['off']) }}</b></a>
            <a class="chip {{ $topic === 'all' ? 'on' : '' }}" href="{{ $link(['topic' => 'all', 'verdict' => null, 'source' => null, 'page' => null]) }}">Everything</a>
        </div>
    @endif
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        <form method="get" action="{{ route('plan.show', [$project, 'keyword_research']) }}" style="display:flex;flex:1 1 220px;max-width:300px">
            @foreach (['topic' => $topic !== 'on' ? $topic : null, 'verdict' => $verdict, 'source' => $source, 'intent' => $intent] as $k => $v)@if ($v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif @endforeach
            <label for="q" class="sr">Search keywords</label>
            <input id="q" name="q" class="in" style="min-height:38px" placeholder="Search keywords" value="{{ $search }}">
        </form>
        <a class="chip {{ ! $verdict ? 'on' : '' }}" href="{{ $link(['verdict' => null, 'page' => null]) }}">All <b>{{ Ui::num($counts['all']) }}</b></a>
        @foreach (KeywordResearch::VERDICTS as $k => $label)
            <a class="chip {{ $verdict === $k ? 'on' : '' }}" href="{{ $link(['verdict' => $k, 'page' => null]) }}">{{ $label }} <b>{{ Ui::num($counts['verdict'][$k] ?? 0) }}</b></a>
        @endforeach
        <span class="muted xs" style="margin-left:6px">Source:</span>
        @foreach (KeywordResearch::SOURCES as $k => $label)
            @if (($counts['source'][$k] ?? 0) > 0)
                <a class="chip {{ $source === $k ? 'on' : '' }}" href="{{ $link(['source' => $source === $k ? null : $k, 'page' => null]) }}">{{ $label }} <b>{{ Ui::num($counts['source'][$k]) }}</b></a>
            @endif
        @endforeach
    </div>

    <form method="post" action="{{ route('research.choose', $project) }}">
        @csrf
        <section class="card" style="padding:0;overflow:hidden">
            @if ($canManage && ! $step->isApproved())
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid var(--line)">
                    <label class="chk" style="margin:0"><input type="checkbox" onclick="document.querySelectorAll('.kw-pick').forEach(c => c.checked = this.checked)"> Select all on this page</label>
                    <button class="btn btn-sm" type="submit">Add to Keyword Map</button>
                </div>
            @endif
            <div class="scroll">
            <table class="data">
                <thead><tr>
                    @if ($canManage && ! $step->isApproved())<th style="width:30px"></th>@endif
                    <th>Keyword</th>
                    @foreach (['volume' => 'Searches / mo', 'difficulty' => 'Difficulty', 'score' => 'Score'] as $k => $label)
                        <th style="text-align:right"><a href="{{ $link(['sort' => $k, 'page' => null]) }}" style="color:inherit;text-decoration:none">{{ $label }}{{ $sort === $k ? ' ↓' : '' }}</a></th>
                    @endforeach
                    <th>Verdict</th><th>Intent</th>
                    <th><a href="{{ $link(['sort' => 'rank', 'page' => null]) }}" style="color:inherit;text-decoration:none">Your position{{ $sort === 'rank' ? ' ↑' : '' }}</a></th>
                    <th>Found from</th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    @php $isTracked = isset($tracked[$r['keyword']]); @endphp
                    <tr>
                        @if ($canManage && ! $step->isApproved())<td>@if ($isTracked)<span class="pill ok" title="In the Keyword Map">✓</span>@else<input class="kw-pick" type="checkbox" name="keywords[]" value="{{ $r['keyword'] }}" aria-label="Add {{ $r['keyword'] }}">@endif</td>@endif
                        <td style="font-weight:500;white-space:normal;min-width:220px">{{ $r['keyword'] }}</td>
                        <td style="text-align:right">{{ $r['volume'] !== null ? Ui::num($r['volume']) : '—' }}</td>
                        <td style="text-align:right">@if ($r['difficulty'] !== null)<span class="pill {{ $r['difficulty'] >= 70 ? 'crit' : ($r['difficulty'] >= 40 ? 'warn' : 'ok') }}">{{ $r['difficulty'] }}</span>@else — @endif</td>
                        <td style="text-align:right;font-weight:600">{{ $r['score'] ?? '—' }}</td>
                        <td>@if ($r['verdict'])<span class="pill {{ ['quick_win' => 'ok', 'strong' => 'info', 'long_game' => 'neutral'][$r['verdict']] }}">{{ KeywordResearch::VERDICTS[$r['verdict']] }}</span>@else — @endif</td>
                        <td title="{{ $r['intent'] }}">{{ $intentShort[$r['intent']] ?? '—' }}</td>
                        <td>@if ($r['rank'])<span class="pill {{ $r['rank'] <= 10 ? 'ok' : 'neutral' }}">{{ $r['rank'] }}</span> <span class="url muted xs" title="{{ $r['url'] }}">{{ Ui::path((string) $r['url']) }}</span>@elseif ($r['gsc_position'])<span class="muted xs">GSC {{ $r['gsc_position'] }}</span>@else — @endif</td>
                        <td class="xs" style="white-space:normal;max-width:240px">
                            {{ collect($r['sources'])->map(fn ($s) => KeywordResearch::SOURCES[$s] ?? $s)->implode(', ') }}{{ $r['competitors'] ? ' ('.implode(', ', $r['competitors']).')' : '' }}
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="empty">No keywords match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
            </div>
            <div class="pager">
                <span>Showing {{ Ui::num($rows->firstItem() ?? 0) }}–{{ Ui::num($rows->lastItem() ?? 0) }} of {{ Ui::num($rows->total()) }}</span>
                <span style="display:flex;gap:8px;align-items:center">
                    @if ($rows->onFirstPage())<span class="off">Previous</span>@else<a href="{{ $rows->previousPageUrl() }}">Previous</a>@endif
                    <span>Page {{ $rows->currentPage() }} of {{ max(1, $rows->lastPage()) }}</span>
                    @if ($rows->hasMorePages())<a href="{{ $rows->nextPageUrl() }}">Next</a>@else<span class="off">Next</span>@endif
                </span>
            </div>
        </section>
        @error('keywords')<div class="err">{{ $message }}</div>@enderror
    </form>
@endif

<section class="card">
    <p class="ct">Team notes</p>
    @if ($canManage && ! $step->isApproved())
        <form method="post" action="{{ route('plan.notes', [$project, $step->key]) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            @csrf
            <label for="notes" class="sr">Notes for {{ $step->name }}</label>
            <textarea id="notes" name="notes" class="in" rows="4" placeholder="Decisions, keywords to avoid, what to validate…">{{ old('notes', $step->notes) }}</textarea>
            <div><button class="btn2" type="submit">Save notes</button></div>
        </form>
    @else
        <div style="white-space:pre-wrap;font-size:14px;line-height:1.6">{{ $step->notes ?: 'No notes.' }}</div>
    @endif
</section>
@endif
@endsection
