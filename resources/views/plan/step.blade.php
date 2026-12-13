@extends('layouts.app', ['title' => 'Step '.$number.': '.$step->name.' · '.$project->domain])
@use('App\Support\Ui')

@section('content')
@include('partials.project-header', ['section' => 'SEO plan / Step '.$number])

@php
    $statusLabel = match ($step->status) {
        'approved' => 'Approved', 'locked' => 'Locked', 'generating' => 'Preparing data…',
        'review' => 'Ready for review', default => 'Open',
    };
    $statusClass = match ($step->status) { 'approved' => 'ok', 'locked' => 'neutral', 'generating' => 'warn', default => 'info' };
    $open = in_array($step->status, ['ready', 'review'], true);
    $insights = $step->data['insights'] ?? null;
    $included = $competitors->where('included', true)->count();
@endphp

<section class="card" style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap">
    <div>
        <div class="muted small">Step {{ $number }} of {{ $total }}</div>
        <h2 style="margin:4px 0 0;font-size:22px">{{ $step->name }}</h2>
        @if ($step->isApproved() && $step->approved_at)
            <div class="muted small" style="margin-top:4px">Approved {{ $step->approved_at->diffForHumans() }}{{ $step->approver ? ' by '.$step->approver->name : '' }}</div>
        @endif
    </div>
    <span class="pill {{ $statusClass }}">{{ $statusLabel }}</span>
</section>

@if ($step->status === 'locked')
    <section class="card empty">
        <p class="ct">This step is locked</p>
        <div class="small">It opens when the step before it is approved.</div>
    </section>
@else

@if ($step->key === 'competitor_analysis')
    @if ($step->status === 'generating')
        <div class="alert info small">Finding competitors and writing insights for {{ \App\Modules\Projects\Http\ProjectController::COUNTRIES[$project->country] ?? $project->country }}. This takes a minute or two; refresh the page to see the result.</div>
    @endif

    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(340px,1fr));align-items:start">
        <section class="card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
                <p class="ct">Competitors · {{ $included }} kept</p>
                @if ($canEdit && $open)
                    <form method="post" action="{{ route('plan.step.regenerate', [$project, $step]) }}">
                        @csrf
                        <button class="btn2 btn-sm" type="submit">Refresh data</button>
                    </form>
                @endif
            </div>
            <div class="hint" style="margin-top:0">Sites that compete with {{ $project->domain }} in Google {{ \App\Modules\Projects\Http\ProjectController::COUNTRIES[$project->country] ?? $project->country }}. Keep the ones that matter; later steps compare you against them. <a href="{{ route('projects.settings', $project) }}">Change the market</a></div>

            @if ($competitors->isEmpty())
                <p class="muted small" style="margin-top:14px">No competitors yet. Add the sites you lose customers to, then refresh the data.</p>
            @else
                <div style="overflow-x:auto;margin-top:12px">
                <table class="data">
                    <thead><tr><th>Domain</th><th style="text-align:right">Shared keywords</th><th style="text-align:right">Organic keywords</th><th style="text-align:right">Est. traffic</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($competitors as $c)
                        <tr style="{{ $c->included ? '' : 'opacity:.55' }}">
                            <td><a href="https://{{ $c->domain }}" target="_blank" rel="noopener">{{ $c->domain }}</a>
                                @if ($c->source === 'manual')<span class="pill" style="margin-left:6px">added</span>@endif</td>
                            <td style="text-align:right">{{ $c->shared_keywords !== null ? Ui::num($c->shared_keywords) : '—' }}</td>
                            <td style="text-align:right">{{ $c->organic_keywords !== null ? Ui::num($c->organic_keywords) : '—' }}</td>
                            <td style="text-align:right">{{ $c->estimated_traffic !== null ? Ui::num($c->estimated_traffic) : '—' }}</td>
                            <td style="text-align:right;white-space:nowrap">
                                @if ($canEdit && $open)
                                    <form method="post" action="{{ route('plan.competitors.toggle', [$project, $step, $c]) }}" style="display:inline">
                                        @csrf @method('patch')
                                        <button class="btn2 btn-sm" type="submit">{{ $c->included ? 'Drop' : 'Keep' }}</button>
                                    </form>
                                    <form method="post" action="{{ route('plan.competitors.remove', [$project, $step, $c]) }}" style="display:inline" onsubmit="return confirm('Remove {{ $c->domain }}?')">
                                        @csrf @method('delete')
                                        <button class="btn2 btn-sm" type="submit" aria-label="Remove {{ $c->domain }}">×</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                </div>
            @endif

            @if ($canEdit && $open)
                <form method="post" action="{{ route('plan.competitors.add', [$project, $step]) }}" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:16px">
                    @csrf
                    <input class="in" style="flex:1 1 220px" name="domain" value="{{ old('domain') }}" placeholder="competitor.co.uk" aria-label="Competitor domain" maxlength="255" required>
                    <button class="btn" type="submit">Add competitor</button>
                </form>
                @error('domain')<div class="err">{{ $message }}</div>@enderror
                <div class="hint">Up to {{ $max }}. Numbers for added sites arrive with “Refresh data”.</div>
            @endif
        </section>

        <section class="card">
            <p class="ct">Insights</p>
            @if ($insights)
                <div class="small" style="line-height:1.65;margin-top:8px">{!! \Illuminate\Support\Str::markdown($insights, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                @if (! empty($step->data['generated_at']))
                    <div class="hint">Written {{ \Illuminate\Support\Carbon::parse($step->data['generated_at'])->diffForHumans() }} from the competitor numbers on the left.</div>
                @endif
            @else
                <p class="muted small" style="margin-top:8px">Insights appear after the competitor data is ready.</p>
            @endif
        </section>
    </div>
@else
    <section class="card">
        <p class="ct">What this step covers</p>
        <div class="small muted" style="margin-top:6px">This step's screen is still being built. Record decisions and links in the notes below, then approve it to move on.</div>
        @if (! empty($step->data))
            <pre class="small" style="white-space:pre-wrap;margin-top:12px">{{ json_encode($step->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
        @endif
    </section>
@endif

<section class="card">
    <form method="post" action="{{ route('plan.step.notes', [$project, $step]) }}">
        @csrf
        <label for="notes" class="ct" style="display:block">Notes</label>
        <textarea id="notes" name="notes" class="in" rows="4" maxlength="5000" style="width:100%;margin-top:8px" placeholder="Decisions, client feedback, anything the next step should know" @disabled(! $canEdit)>{{ old('notes', $step->notes) }}</textarea>
        @if ($canEdit)<div style="margin-top:10px"><button class="btn2 btn-sm" type="submit">Save notes</button></div>@endif
    </form>
</section>

@if ($canEdit)
<section class="card" style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap">
    @if ($open)
        <div>
            <p class="ct">Approve this step</p>
            <div class="small muted">Approving unlocks{{ $next ? ' Step '.($number + 1).': '.$next->name : ' the end of the plan' }}.
                @if ($step->key === 'competitor_analysis') Keep at least one competitor first. @endif</div>
            @error('approve')<div class="err">{{ $message }}</div>@enderror
        </div>
        <form method="post" action="{{ route('plan.step.approve', [$project, $step]) }}">
            @csrf
            <button class="btn" type="submit" @disabled($step->key === 'competitor_analysis' && $included === 0)>Approve and continue</button>
        </form>
    @elseif ($step->isApproved())
        <div class="small muted">Approved. Reopen it to make changes; later steps keep their state.</div>
        <form method="post" action="{{ route('plan.step.reopen', [$project, $step]) }}">
            @csrf
            <button class="btn2" type="submit">Reopen</button>
        </form>
    @endif
</section>
@endif

@endif
@endsection
