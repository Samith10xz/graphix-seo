@extends('layouts.app', ['title' => $step->name.' · '.$project->domain])
@use('App\Support\Ui')

@if ($step->status === 'generating')
    @push('scripts')<script>setTimeout(() => location.reload(), 10000)</script>@endpush
@endif

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php
    $data = $step->data ?? [];
    $canEdit = $canManage && (in_array($step->status, ['ready', 'review'], true) || ($step->isApproved() && $handler::LIVE));
    $editable = array_filter($columns, fn ($c) => ! empty($c[2]['edit']));
    $decide = $handler::DECIDE;
    $total = $counts->sum();
    $taskLabel = ['open' => ['To do', 'warn'], 'done' => ['Marked done', 'info'], 'verified' => ['Fixed', 'ok'], 'reopened' => ['Still there', 'crit']];
    $pillClass = function ($row, $key, $options, $value) {
        return match (true) {
            isset($options['map']) => $options['map'][$value] ?? 'neutral',
            isset($options['class']) => $row->data[$options['class']] ?? 'neutral',
            default => $row->data[$key.($options['class_suffix'] ?? '')] ?? 'neutral',
        };
    };
@endphp

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. {{ $handler->intro() }}</div></section>
@else

<p class="muted" style="margin:0;max-width:820px;line-height:1.6">{{ $handler->intro() }}</p>
@if (! empty($data['needs']) && $step->status !== 'generating')
    <div class="alert info" role="status">{{ $data['needs'] }}</div>
@elseif (! empty($data['notice']))
    <div class="alert warn" role="status">{{ $data['notice'] }}</div>
@endif

@if ($step->key !== 'kpi_tracker')
    @includeIf('plan.extra.'.$step->key)
@endif

@if ($total > 0)
<section class="card" style="padding:0">
    <div class="tbar">
        @if ($decide)
        <div style="display:flex;gap:8px;flex-wrap:wrap" role="group" aria-label="Filter rows">
            @foreach ([null => 'All', 'open' => 'Undecided', 'approved' => 'Approved', 'dismissed' => 'Dismissed'] as $value => $label)
                <a class="chip {{ (string) $state === (string) $value ? 'on' : '' }}" href="{{ route('plan.show', array_filter([$project, $step->key, 'state' => $value])) }}" @if ((string) $state === (string) $value) aria-current="true" @endif>{{ $label }} <b>{{ Ui::num($value ? ($counts[$value] ?? 0) : $total) }}</b></a>
            @endforeach
        </div>
        @else
        <p class="ct" style="margin:0">{{ $step->name }}</p>
        @endif
        <a class="btn2 btn-sm" href="{{ route('plan.export', [$project, $step->key]) }}">Download CSV</a>
    </div>
    @if ($decide && $canEdit)
    <form id="bulk" method="post" action="{{ route('plan.rows', [$project, $step->key]) }}" class="tbar" style="padding-top:0;justify-content:flex-start">
        @csrf
        <label class="chk small"><input type="checkbox" id="all-rows">All on this page</label>
        <button class="btn2 btn-sm" name="state" value="approved">Approve</button>
        <button class="btn2 btn-sm" name="state" value="dismissed">Dismiss</button>
        <button class="btn2 btn-sm" name="state" value="open">Undo</button>
        <span class="muted xs">Approved rows become fixes to do. Approving the step approves every row you did not dismiss.</span>
    </form>
    @endif
    <div class="scroll">
    <table class="data plan">
        <thead><tr>
            @if ($decide && $canEdit)<th><span class="sr">Select</span></th>@endif
            @foreach ($columns as $c)<th>{{ $c[0] }}</th>@endforeach
            @if ($decide)<th>Decision</th>@endif
            @if ($editable && $canEdit)<th class="act"><span class="sr">Edit</span></th>@endif
        </tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr @class(['off' => $row->state === 'dismissed'])>
                @if ($decide && $canEdit)<td><input type="checkbox" form="bulk" name="rows[]" value="{{ $row->id }}" aria-label="Select row {{ $loop->iteration }}" class="rowbox"></td>@endif
                @foreach ($columns as $key => $c)
                    @php $v = $row->value($key); $o = $c[2] ?? []; @endphp
                    <td @class(['wrap' => in_array($c[1], ['text', 'long'], true) && mb_strlen((string) $v) > 24, 'long' => $c[1] === 'long' && filled($v)])>
                        @if ($v === null || $v === '')
                            <span class="muted">—</span>
                        @elseif ($c[1] === 'url')
                            <a class="url" href="{{ preg_match('#^https?://#i', $v) ? $v : '#' }}" target="_blank" rel="noopener nofollow" title="{{ $v }}">{{ Ui::path($v) }}</a>
                        @elseif ($c[1] === 'num')
                            {{ is_numeric($v) ? Ui::num($v) : $v }}
                        @elseif ($c[1] === 'pill')
                            <span class="pill {{ $pillClass($row, $key, $o, $v) }}">{{ $v }}</span>
                        @elseif ($c[1] === 'code')
                            <details><summary class="linkbtn">Show code</summary><pre class="code">{{ $v }}</pre></details>
                            <button class="linkbtn copy" type="button" data-copy="{{ $v }}">Copy</button>
                        @elseif ($c[1] === 'long' && mb_strlen($v) > 180)
                            <details class="more"><summary>{{ Str::limit($v, 140) }}</summary><div>{{ $v }}</div></details>
                        @else
                            <span class="lines">{{ $v }}</span>
                        @endif
                        @if (array_key_exists($key, $row->edits ?? []))<span class="muted xs" title="Collected: {{ $row->data[$key] ?? 'nothing' }}"> (edited)</span>@endif
                    </td>
                @endforeach
                @if ($decide)
                <td>
                    @if ($row->task)<span class="pill {{ $taskLabel[$row->task->status][1] }}">{{ $taskLabel[$row->task->status][0] }}</span>
                    @else<span class="muted">{{ ['open' => 'Undecided', 'approved' => 'Approved', 'dismissed' => 'Dismissed'][$row->state] }}</span>@endif
                </td>
                @endif
                @if ($editable && $canEdit)
                <td class="act">
                    <details class="edit"><summary class="linkbtn">Edit</summary>
                        <form method="post" action="{{ route('plan.rows.edit', [$project, $step->key, $row->id]) }}">
                            @csrf @method('patch')
                            @foreach ($editable as $key => $c)
                                @php $id = "e{$row->id}-{$key}"; $v = (string) $row->value($key); @endphp
                                <div><label for="{{ $id }}">{{ $c[0] }}</label>
                                @if (is_array($c[2]['edit']))
                                    <select class="in" id="{{ $id }}" name="edits[{{ $key }}]">@foreach ($c[2]['edit'] as $option)<option @selected($option === $v)>{{ $option }}</option>@endforeach</select>
                                @elseif (in_array($c[1], ['long', 'code'], true))
                                    <textarea class="in {{ $c[1] === 'code' ? 'mono' : '' }}" id="{{ $id }}" name="edits[{{ $key }}]" rows="{{ $c[1] === 'code' ? 12 : 4 }}">{{ $v }}</textarea>
                                @else
                                    <input class="in" id="{{ $id }}" name="edits[{{ $key }}]" value="{{ $v }}">
                                @endif
                                </div>
                            @endforeach
                            <button class="btn btn-sm" type="submit">Save</button>
                        </form>
                    </details>
                </td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ count($columns) + 3 }}" class="empty">No rows in this list.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @include('partials.pager', ['pages' => $rows, 'what' => 'rows'])
</section>
@elseif ($step->status === 'generating')
    <section class="card"><div class="empty">Collecting data…</div></section>
@elseif (empty($data['needs']))
    <section class="card"><div class="empty">{{ empty($data['generated_at']) ? 'No data yet. Press Refresh data to collect it.' : 'Nothing to do here.' }}</div></section>
@endif

@if ($step->key === 'kpi_tracker')
    @include('plan.extra.kpi_tracker')
@endif

<div class="row-wrap">@include('plan._notes', ['noteRows' => 5])</div>
@endif
@endsection

@push('scripts')
<script>
document.getElementById('all-rows')?.addEventListener('change', e => document.querySelectorAll('.rowbox').forEach(b => { b.checked = e.target.checked; }));
document.querySelectorAll('.copy').forEach(b => b.addEventListener('click', () => {
    const text = b.dataset.copy ?? document.getElementById(b.dataset.from).textContent;
    navigator.clipboard.writeText(text).then(() => { b.textContent = 'Copied'; }, () => { b.textContent = 'Could not copy. Open the code and copy it by hand'; });
}));
</script>
@endpush
