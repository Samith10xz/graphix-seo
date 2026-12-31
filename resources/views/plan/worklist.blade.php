@extends('layouts.app', ['title' => $step->name.' · '.$project->domain])
@use('App\Modules\Plan\Worklist\Worklist')

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. Finish and approve the earlier steps first.</div></section>
@else
@php $edit = $canManage && ! $step->isApproved(); @endphp
<section class="card sm-intro">
    <div class="muted" style="max-width:760px;line-height:1.6">{{ $screen['intro'] }}</div>
    @if ($rows !== [])
    <div style="display:flex;gap:10px;flex-wrap:wrap">
        @if (! empty($screen['redirects']))<button class="btn2 btn-sm" type="button" id="wl-redirects">Download redirect file</button>@endif
        <button class="btn2 btn-sm" type="button" id="wl-export">Export CSV</button>
    </div>
    @endif
</section>

@if ($rows === [])
    <section class="card empty"><p class="ct">Nothing to do here</p><div class="small">{{ $project->crawls()->where('status', 'done')->exists() ? 'We found nothing for this step. You can approve it.' : 'There is no finished crawl yet. Press Re-crawl, then open this step again.' }}</div></section>
@else
<div id="wl" class="wl" data-edit="{{ $edit ? 1 : 0 }}" data-manage="{{ $canManage ? 1 : 0 }}" data-save="{{ route('worklist.update', [$project, $step->key]) }}" data-run="{{ route('worklist.run', [$project, $step->key]) }}"
    data-site="{{ rtrim($project->url, '/') }}" data-file="{{ $project->domain.'-'.str_replace('_', '-', $step->key) }}">
    <section class="card sm-check" id="wl-top"></section>
    <div class="sm-bar">
        <label for="wl-q" class="sr">Search</label>
        <input id="wl-q" class="in" type="search" placeholder="Search pages or keywords" autocomplete="off">
        <div class="sm-chips" id="wl-groups" role="group" aria-label="Show by kind"></div>
        <span class="muted small" id="wl-count" role="status"></span>
    </div>
    <div id="wl-list" class="wl-list"></div>
    <noscript><div class="alert warn">This screen needs JavaScript.</div></noscript>
</div>
<div class="sm-toast" id="sm-toast" role="status" hidden></div>
<script type="application/json" id="wl-data">{!! \Illuminate\Support\Js::encode(['rows' => $rows, 'problems' => $problems, 'screen' => $screen, 'statuses' => Worklist::STATUSES, 'approved' => $step->isApproved(),
    'batch' => ['live' => Worklist::LIVE_BATCH, 'ai' => $step->key === 'content_brief' ? 1 : Worklist::AI_BATCH]]) !!}</script>
@endif

<section class="card">
    <p class="ct">Team notes</p>
    @if ($edit)
        <form method="post" action="{{ route('plan.notes', [$project, $step->key]) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            @csrf
            <label for="notes" class="sr">Notes for {{ $step->name }}</label>
            <textarea id="notes" name="notes" class="in" rows="4">{{ old('notes', $step->notes) }}</textarea>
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
<script src="{{ asset('js/worklist.js') }}?v={{ @filemtime(public_path('js/worklist.js')) }}"></script>
@endif
@endpush
