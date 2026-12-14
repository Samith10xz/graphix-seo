{{-- Step strip + this step's status and actions. Needs $project, $steps, $step, $number, $canManage. --}}
@php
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

<section class="card" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px">
    <div style="min-width:0">
        <div class="sn">STEP {{ $number }} OF {{ $steps->count() }}</div>
        <h2 class="title" style="font-size:22px">{{ $step->name }}</h2>
        <div class="muted small" style="margin-top:4px">
            @if ($step->isApproved())
                Approved{{ $step->approver ? ' by '.$step->approver->name : '' }}{{ $step->approved_at ? ' on '.$step->approved_at->format('j M Y') : '' }}.
            @elseif ($step->status === 'locked')
                Opens when the steps before it are approved.
            @elseif ($step->status === 'generating')
                <span class="pulse" aria-hidden="true"></span> Collecting data. This page refreshes by itself.
            @else
                Check the work below, then approve to open the next step.
            @endif
        </div>
    </div>
    @if ($canManage)
    <div style="display:flex;gap:10px;flex-wrap:wrap">
        @if ($step->isApproved())
            <form method="post" action="{{ route('plan.reopen', [$project, $step->key]) }}">@csrf<button class="btn2" type="submit">Reopen for edits</button></form>
        @elseif (in_array($step->status, ['ready', 'review'], true))
            @if ($step->key === 'competitor_analysis')
                <form method="post" action="{{ route('plan.refresh', [$project, $step->key]) }}">@csrf<button class="btn2" type="submit">Refresh data</button></form>
            @endif
            <form method="post" action="{{ route('plan.approve', [$project, $step->key]) }}">@csrf<button class="btn" type="submit">Approve step</button></form>
        @endif
    </div>
    @endif
</section>
