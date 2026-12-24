@extends('layouts.app', ['title' => $step->name.' · '.$project->domain])
@use('App\Support\Ui')

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php $label = ['open' => ['To do', 'neutral'], 'done' => ['Marked done', 'info'], 'verified' => ['Fixed', 'ok'], 'reopened' => ['Still there', 'crit']]; @endphp

<p class="muted" style="margin:0;max-width:820px;line-height:1.6">Every row approved in the other steps lands here. Mark a fix as done when it is on the site. The next crawl confirms the fixes it can check, and reopens those it still finds.</p>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))">
    <div class="card"><div class="big">{{ Ui::num($counts['todo']) }}</div><div class="muted small">to do</div></div>
    <div class="card"><div class="big">{{ Ui::num($overdue) }}</div><div class="muted small">overdue</div></div>
    <div class="card"><div class="big">{{ Ui::num($counts['done']) }}</div><div class="muted small">marked done</div></div>
    <div class="card"><div class="big">{{ Ui::num($counts['verified']) }}</div><div class="muted small">confirmed by a crawl</div></div>
</div>

<section class="card" style="padding:0">
    <div class="tbar">
        <div style="display:flex;gap:8px;flex-wrap:wrap" role="group" aria-label="Filter fixes">
            @foreach (['todo' => 'To do', 'done' => 'Marked done', 'verified' => 'Confirmed', 'all' => 'All'] as $value => $name)
                <a class="chip {{ $show === $value ? 'on' : '' }}" href="{{ route('plan.show', [$project, $step->key, 'show' => $value]) }}" @if ($show === $value) aria-current="true" @endif>{{ $name }} <b>{{ Ui::num($counts[$value]) }}</b></a>
            @endforeach
        </div>
    </div>
    @forelse ($tasks as $task)
        <div class="fix">
            <div class="what">
                <div><strong>{{ $task->title }}</strong> <span class="pill {{ $label[$task->status][1] }}">{{ $label[$task->status][0] }}</span>@if ($task->isOverdue()) <span class="pill warn">Overdue</span>@endif</div>
                @if ($task->url)<a class="url" href="{{ preg_match('#^https?://#i', $task->url) ? $task->url : '#' }}" target="_blank" rel="noopener nofollow">{{ Ui::path($task->url) }}</a>@endif
                @if (mb_strlen((string) $task->detail) > 140)<details class="more small"><summary>{{ Str::limit($task->detail, 140) }}</summary><div>{{ $task->detail }}</div></details>
                @elseif ($task->detail)<div class="small" style="white-space:pre-line;overflow-wrap:anywhere">{{ $task->detail }}</div>@endif
                <div class="muted xs">From {{ $stepNames[$task->step_key] ?? 'the plan' }} · {{ $task->check ? 'checked by the next crawl' : 'checked by hand' }}</div>
            </div>
            @if ($canManage)
            <form method="post" action="{{ route('plan.fix', [$project, $task->id]) }}" class="who-when">
                @csrf @method('patch')
                <div><label for="o{{ $task->id }}">Owner</label>
                    <select class="in" id="o{{ $task->id }}" name="owner_id"><option value="">No one yet</option>@foreach ($people as $id => $name)<option value="{{ $id }}" @selected($task->owner_id === $id)>{{ $name }}</option>@endforeach</select></div>
                <div><label for="d{{ $task->id }}">Due</label><input class="in" type="date" id="d{{ $task->id }}" name="due_on" value="{{ $task->due_on?->toDateString() }}"></div>
                <button class="btn2" type="submit">Save</button>
            </form>
            @elseif ($task->owner || $task->due_on)
                <div class="muted small">{{ $task->owner?->name }}{{ $task->owner && $task->due_on ? ' · ' : '' }}{{ $task->due_on ? 'due '.$task->due_on->format('j M Y') : '' }}</div>
            @endif
            @if ($canManage || $task->owner_id === auth()->id())
            <form method="post" action="{{ route('plan.fix', [$project, $task->id]) }}">
                @csrf @method('patch')
                <input type="hidden" name="status" value="{{ $task->isPending() ? 'done' : 'open' }}">
                <button class="btn2" type="submit">{{ $task->isPending() ? 'Mark as done' : 'Open again' }}</button>
            </form>
            @endif
        </div>
    @empty
        <div class="empty">{{ $counts['all'] === 0 ? 'No fixes yet. Approve rows in steps such as Technical Audit or On-Page Audit to fill this list.' : 'No fixes in this list.' }}</div>
    @endforelse
    @include('partials.pager', ['pages' => $tasks, 'what' => 'fixes'])
</section>

<div class="row-wrap">@include('plan._notes', ['noteRows' => 5])</div>
@endsection
