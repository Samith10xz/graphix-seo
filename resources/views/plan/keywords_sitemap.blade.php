@extends('layouts.app', ['title' => 'Keywords Sitemap · '.$project->domain])
@use('App\Modules\Keywords\Services\KeywordSitemap')

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php $open = $canManage && ! in_array($step->status, ['locked', 'approved'], true); @endphp

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. Approve Keyword Clustering first.</div></section>
@else

<section class="card sm-intro">
    <div style="max-width:760px">
        <p class="ct">Your site, planned from the Step 4 clusters</p>
        <div class="muted small" style="line-height:1.6">
            Every cluster becomes one page. We matched each to the page that ranks or is about it, and suggest a new page where there is none.
            @if ($open) Drag a card onto another to merge them, or open it to change the page. Changes save as you make them.@endif
        </div>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn2 btn-sm" type="button" id="sm-export">Export CSV</button>
        @if ($open)
            <form method="post" action="{{ route('sitemap.reset', $project) }}" id="sm-reset" hidden onsubmit="return confirm('Undo all your changes and go back to the suggestions?')">@csrf
                <button class="btn2 btn-sm" type="submit">Reset my changes</button>
            </form>
        @endif
    </div>
</section>

@if ($rows === [])
    <section class="card empty"><p class="ct">No clusters to show</p><div class="small">Reopen Keyword Clustering and press <strong>Group keywords</strong>. The sitemap fills itself from there.</div></section>
@else
    @if ($pages->isEmpty())
        <div class="alert warn">There is no finished crawl yet, so every page looks new. Press Re-crawl and this sitemap will find your existing pages.</div>
    @endif

    <div id="sm" class="sm" data-open="{{ $open ? 1 : 0 }}" data-url="{{ route('sitemap.update', $project) }}" data-check="{{ $canManage ? route('sitemap.check', $project) : '' }}" data-domain="{{ $project->domain }}">
        <section class="card sm-check" id="sm-check" aria-labelledby="sm-check-t"></section>
        <div class="sm-tiles" role="group" aria-label="Show pages by action"></div>
        <div class="sm-bar">
            <div class="sm-seg" role="group" aria-label="View">
                <button type="button" data-view="map" aria-pressed="true">Sitemap</button>
                <button type="button" data-view="board" aria-pressed="false">Board</button>
            </div>
            <label for="sm-q" class="sr">Search pages or keywords</label>
            <input id="sm-q" class="in" type="search" placeholder="Search pages or keywords" autocomplete="off">
            <label for="sm-sort" class="sr">Sort by</label>
            <select id="sm-sort" class="in">
                <option value="volume">Most searched first</option>
                <option value="position">Best position first</option>
                <option value="name">A to Z</option>
            </select>
            <span class="muted small" id="sm-count" role="status"></span>
        </div>
        <div id="sm-stage"></div>
        <noscript><div class="alert warn">This screen needs JavaScript.</div></noscript>
    </div>
    <div class="sm-veil" id="sm-veil" hidden></div>
    <aside class="sm-panel" id="sm-panel" role="dialog" aria-modal="true" aria-labelledby="sm-title" hidden></aside>
    <div class="sm-toast" id="sm-toast" role="status" hidden></div>
    <datalist id="sm-pages"></datalist>
    <script type="application/json" id="sm-data">{!! \Illuminate\Support\Js::encode(['rows' => $rows, 'pages' => $pages, 'checks' => (object) $checks, 'problems' => $problems, 'batch' => \App\Modules\Keywords\Services\SitemapCheck::BATCH, 'approved' => $step->isApproved(), 'actions' => KeywordSitemap::ACTIONS, 'types' => KeywordSitemap::TYPES]) !!}</script>
@endif

<section class="card">
    <p class="ct">Team notes</p>
    @if ($canManage && ! $step->isApproved())
        <form method="post" action="{{ route('plan.notes', [$project, $step->key]) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            @csrf
            <label for="notes" class="sr">Notes for {{ $step->name }}</label>
            <textarea id="notes" name="notes" class="in" rows="4" placeholder="Decisions, pages to write first…">{{ old('notes', $step->notes) }}</textarea>
            <div><button class="btn2" type="submit">Save notes</button></div>
        </form>
    @else
        <div style="white-space:pre-wrap;font-size:14px;line-height:1.6">{{ $step->notes ?: 'No notes.' }}</div>
    @endif
</section>
@endif
@endsection

@push('scripts')
@if ($step->status !== 'locked' && $rows !== [])
<script src="{{ asset('js/sitemap.js') }}?v={{ @filemtime(public_path('js/sitemap.js')) }}"></script>
@endif
@endpush
