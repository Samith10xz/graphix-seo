{{-- Step strip + this step's status and actions. Needs $project, $steps, $step, $number, $canManage. --}}
@php
    $handlerClass = $step->definition()['handler'] ?? '';
    $isTable = is_subclass_of($handlerClass, \App\Modules\Plan\Handlers\TableStepHandler::class);
    $canRefresh = (in_array($step->status, ['ready', 'review'], true) && ($isTable || $step->key === 'competitor_analysis'))
        || ($step->isApproved() && $isTable && $handlerClass::LIVE);
    $statusLabel = fn ($s) => match ($s->status) { 'approved' => 'Approved', 'locked' => 'Locked', 'generating' => 'Preparing data…', 'review' => 'Ready for review', default => 'Open' };
@endphp
<nav class="steps" aria-label="Plan steps">
    @foreach ($steps as $i => $s)
        @php $cls = match ($s->status) { 'approved' => 'done', 'locked' => 'lk', default => 'cur' }; @endphp
        <a class="stp {{ $cls }}" href="{{ route('plan.show', [$project, $s->key]) }}" @if ($s->id === $step->id) aria-current="step" style="outline:2px solid var(--ink);outline-offset:1px" @endif>
            <div class="sn">STEP {{ $i + 1 }}</div>
            <div style="font-weight:600;margin-top:4px">{{ $s->name }}</div>
            <div style="font-size:12px;margin-top:6px">{{ $statusLabel($s) }}</div>
        </a>
    @endforeach
</nav>
<script>
(function () { // bring the open step into view: the strip is wider than the screen
    const strip = document.querySelector('.steps'), now = strip.querySelector('[aria-current]');
    if (now) strip.scrollLeft = now.offsetLeft - strip.offsetLeft - (strip.clientWidth - now.clientWidth) / 2;
})();
</script>

<section class="card" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px">
    <div style="min-width:0">
        <div class="sn">STEP {{ $number }} OF {{ $steps->count() }}</div>
        <h2 class="title" style="font-size:22px">{{ $step->name }}</h2>
        <div class="muted small" style="margin-top:4px">
            @if ($step->isApproved())
                Approved{{ $step->approver ? ' by '.$step->approver->name : '' }}{{ $step->approved_at ? ' on '.$step->approved_at->format('j M Y') : '' }}.
            @elseif ($step->status === 'locked')
                Opens when the steps before it are approved.{{ $canManage ? ' You can also start it now.' : '' }}
            @elseif ($step->status === 'generating')
                <span class="pulse" aria-hidden="true"></span> Collecting data. This page refreshes by itself.
            @else
                {{ $step->isUngated() ? 'Open from the start. It does not hold up the other steps.' : 'Check the work below, then approve to open the next step.' }}
            @endif
        </div>
    </div>
    @if ($canManage)
    <div style="display:flex;gap:10px;flex-wrap:wrap">
        @if ($canRefresh)
            <form method="post" action="{{ route('plan.refresh', [$project, $step->key]) }}">@csrf<button class="btn2" type="submit">Refresh data</button></form>
        @endif
        @if ($step->status === 'locked')
            <form method="post" action="{{ route('plan.open', [$project, $step->key]) }}">@csrf<button class="btn2" type="submit">Open now</button></form>
        @elseif ($step->isApproved())
            <form method="post" action="{{ route('plan.reopen', [$project, $step->key]) }}">@csrf<button class="btn2" type="submit">Reopen for edits</button></form>
        @elseif (in_array($step->status, ['ready', 'review'], true))
            <form method="post" action="{{ route('plan.approve', [$project, $step->key]) }}">@csrf<button class="btn" type="submit">Approve step</button></form>
        @endif
    </div>
    @endif
</section>

@if ($canManage)
<details class="card small choose" @if ($errors->has('steps')) open @endif>
    <summary><strong>Choose steps</strong>
        @if ($hiddenSteps->isNotEmpty())<span class="pill info">{{ $hiddenSteps->count() }} not in use</span> <span class="muted">{{ Str::limit($hiddenSteps->pluck('name')->implode(', '), 90) }}</span>@endif
    </summary>
    <form method="post" action="{{ route('plan.choose', $project) }}">
        @csrf
        <p class="muted" style="margin:12px 0">Tick the steps this client needs. A hidden step keeps its work.</p>
        <div class="grid g220" style="gap:4px 16px">
            @foreach ($steps->concat($hiddenSteps)->sortBy('position') as $s)
                <label class="chk" style="min-height:36px"><input type="checkbox" name="steps[]" value="{{ $s->key }}" @checked($s->enabled)>{{ $s->name }}</label>
            @endforeach
        </div>
        <button class="btn2" type="submit" style="margin-top:12px">Save steps</button>
    </form>
</details>
@endif
