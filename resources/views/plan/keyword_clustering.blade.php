@extends('layouts.app', ['title' => 'Keyword Clustering · '.$project->domain])
@use('App\Support\Ui')
@use('App\Modules\Keywords\Services\PageTypes')
@use('App\Modules\Plan\Http\IntentAnalysisController')

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php
    $d = $step->data ?? [];
    $open = $canManage && ! in_array($step->status, ['locked', 'approved'], true);
    $link = fn (array $q) => route('plan.show', array_merge([$project, 'keyword_clustering'], array_filter(['q' => $search ?: null, 'size' => $size]), $q)).'#clusters';
@endphp

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. Approve Intent Analysis first.</div></section>
@else

<section class="card">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
        <div style="max-width:760px">
            <p class="ct">One cluster = one page</p>
            <div class="muted small" style="line-height:1.6">
                Keywords are grouped when Google shows mostly the same pages for them (at least {{ \App\Modules\Keywords\Services\KeywordClusterer::MIN_SHARED }} of the top 10 in common).
                Google treats them as one search, so one page should target the whole group: its biggest keyword as the main one, the rest as secondary.
                Rename a cluster, or tick keywords and move them, until each group makes sense as a page.
            </div>
            @if (! empty($d['clustered_at']))<div class="muted xs" style="margin-top:6px">Grouped {{ \Illuminate\Support\Carbon::parse($d['clustered_at'])->diffForHumans() }}.</div>@endif
        </div>
        @if ($open)
            <form method="post" action="{{ route('clusters.run', $project) }}" @if (! empty($d['clustered_at'])) onsubmit="return confirm('Group again? Your renames and moves will be replaced.')" @endif>@csrf
                <button class="btn" type="submit">{{ empty($d['clustered_at']) ? 'Group keywords' : 'Group again' }}</button>
                <div class="hint" style="margin-top:6px">Free: uses the Google results already checked.</div>
            </form>
        @endif
    </div>
</section>

@if (empty($d['clustered_at']))
    <section class="card empty"><p class="ct">Not grouped yet</p><div class="small">Press <strong>Group keywords</strong> to group the {{ $stats['keywords'] }} Keyword Map keywords.</div></section>
@else

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr))">
    <div class="card"><div class="big">{{ $stats['clusters'] }}</div><div class="muted small">clusters (pages)</div></div>
    <a class="card statlink {{ $size === 'multi' ? 'on' : '' }}" href="{{ $link(['size' => $size === 'multi' ? null : 'multi', 'page' => null]) }}" style="text-decoration:none;color:inherit"><div class="big">{{ $stats['multi'] }}</div><div class="muted small" style="text-decoration:underline">with 2+ keywords</div></a>
    <a class="card statlink {{ $size === 'single' ? 'on' : '' }}" href="{{ $link(['size' => $size === 'single' ? null : 'single', 'page' => null]) }}" style="text-decoration:none;color:inherit"><div class="big">{{ $stats['single'] }}</div><div class="muted small" style="text-decoration:underline">single keywords</div></a>
    <div class="card"><div class="big">{{ $stats['keywords'] }}</div><div class="muted small">keywords{{ $stats['ungrouped'] ? ' · '.$stats['ungrouped'].' not grouped' : '' }}</div></div>
</div>

<div id="clusters" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <form method="get" action="{{ route('plan.show', [$project, 'keyword_clustering']) }}" style="display:flex;flex:1 1 240px;max-width:320px">
        @if ($size)<input type="hidden" name="size" value="{{ $size }}">@endif
        <label for="q" class="sr">Search clusters</label>
        <input id="q" name="q" class="in" style="min-height:38px" placeholder="Search clusters or keywords" value="{{ $search }}">
    </form>
    @if ($search || $size)<a class="small" href="{{ route('plan.show', [$project, 'keyword_clustering']) }}#clusters">Clear filters</a>@endif
</div>

<form method="post" action="{{ route('clusters.move', $project) }}" id="move-form">
    @csrf
    @if ($open)
    <section class="card" style="position:sticky;top:8px;z-index:5;display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:12px 16px">
        <span class="small"><strong id="picked">0</strong> selected</span>
        <span style="flex:1"></span>
        <label for="to" class="sr">Move selected to</label>
        <select id="to" name="to" class="in" style="width:auto;min-height:34px;max-width:280px" onchange="document.getElementById('new-name').style.display = this.value === '__new' ? '' : 'none'">
            <option value="__new">Move to a new cluster…</option>
            @foreach ($clusterNames as $n)<option value="{{ $n }}">Move to: {{ \Illuminate\Support\Str::limit($n, 40) }}</option>@endforeach
        </select>
        <input id="new-name" name="new_name" class="in" style="width:auto;min-height:34px" placeholder="New cluster name" aria-label="New cluster name">
        <button class="btn btn-sm" type="submit">Move</button>
    </section>
    @endif
    @error('new_name')<div class="err">{{ $message }}</div>@enderror

    @forelse ($clusters as $c)
        <section class="card" style="padding:0;overflow:hidden">
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px 18px;border-bottom:1px solid var(--line);align-items:flex-start">
                <div>
                    <p class="ct" style="margin:0">{{ $c['name'] !== '' ? $c['name'] : 'Not grouped' }}</p>
                    <div class="muted xs" style="margin-top:4px">
                        {{ $c['count'] }} {{ \Illuminate\Support\Str::plural('keyword', $c['count']) }} · {{ Ui::num($c['volume']) }} searches/mo
                        @if ($c['difficulty'] !== null) · difficulty {{ $c['difficulty'] }}@endif
                        @if ($c['intent']) · {{ IntentAnalysisController::INTENTS[$c['intent']] }}@endif
                        @if ($c['google']) · Google ranks {{ ['category' => 'shop categories', 'product' => 'product pages', 'article' => 'blogs and guides', 'home' => 'home pages', 'forum' => 'forums', 'video' => 'videos'][$c['google']] }}@endif
                    </div>
                </div>
                <div style="text-align:right" class="small">
                    @if ($c['best'])Best: <strong>#{{ $c['best']->position }}</strong> <span class="muted mono xs">{{ Ui::path($c['best']->ranking_url) }}</span>@else<span class="muted">Not in the top 100 yet</span>@endif
                    @if ($open && $c['name'] !== '')
                        <details style="margin-top:4px"><summary class="linkbtn" style="cursor:pointer">Rename</summary>
                            <span style="display:flex;gap:6px;margin-top:6px">
                                <input class="in" form="rename-{{ $loop->index }}" name="to" value="{{ $c['name'] }}" aria-label="New name for {{ $c['name'] }}" style="min-height:32px">
                                <button class="btn2 btn-sm" form="rename-{{ $loop->index }}" type="submit">Save</button>
                            </span>
                        </details>
                    @endif
                </div>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;padding:12px 18px">
                @foreach ($c['keywords'] as $k)
                    <label class="chip" style="cursor:{{ $open ? 'pointer' : 'default' }};{{ $loop->first ? 'border-color:var(--accent);' : '' }}" title="{{ $loop->first ? 'Main keyword (biggest search)' : 'Secondary keyword' }}">
                        @if ($open)<input type="checkbox" class="kw-pick" name="keywords[]" value="{{ $k->id }}" style="margin:0" onchange="document.getElementById('picked').textContent = document.querySelectorAll('.kw-pick:checked').length">@endif
                        <span style="{{ $loop->first ? 'font-weight:700' : '' }}">{{ $k->keyword }}</span>
                        <span class="muted xs">{{ $k->volume !== null ? Ui::num($k->volume) : '—' }}{{ $k->position ? ' · #'.$k->position : '' }}</span>
                    </label>
                @endforeach
            </div>
        </section>
    @empty
        <section class="card empty">No clusters match these filters.</section>
    @endforelse
    @if ($clusters->lastPage() > 1)<section class="card" style="padding:0">@include('partials.pager', ['p' => $clusters, 'label' => 'Cluster pages'])</section>@endif
</form>

@if ($open)
    @foreach ($clusters as $c)
        @if ($c['name'] !== '')<form id="rename-{{ $loop->index }}" method="post" action="{{ route('clusters.rename', $project) }}">@csrf<input type="hidden" name="from" value="{{ $c['name'] }}"></form>@endif
    @endforeach
@endif
@endif

<section class="card">
    <p class="ct">Team notes</p>
    @if ($canManage && ! $step->isApproved())
        <form method="post" action="{{ route('plan.notes', [$project, $step->key]) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            @csrf
            <label for="notes" class="sr">Notes for {{ $step->name }}</label>
            <textarea id="notes" name="notes" class="in" rows="4" placeholder="Clusters to merge, pages to build…">{{ old('notes', $step->notes) }}</textarea>
            <div><button class="btn2" type="submit">Save notes</button></div>
        </form>
    @else
        <div style="white-space:pre-wrap;font-size:14px;line-height:1.6">{{ $step->notes ?: 'No notes.' }}</div>
    @endif
</section>
@endif
@endsection
