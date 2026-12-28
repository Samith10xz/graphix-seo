@extends('layouts.app', ['title' => 'Intent Analysis · '.$project->domain])
@use('App\Support\Ui')
@use('Illuminate\Support\Str')
@use('App\Modules\Keywords\Services\PageTypes')
@use('App\Modules\Plan\Http\IntentAnalysisController')
@use('App\Modules\Plan\Http\PlanController')

@if ($step->status === 'generating' || $waitingTasks > 0)
    @push('scripts')<script>setTimeout(() => location.reload(), {{ $step->status === 'generating' ? 10000 : 60000 }})</script>@endpush
@endif

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php
    $d = $step->data ?? [];
    $open = $canManage && ! in_array($step->status, ['locked', 'approved'], true);
    $link = fn (array $q) => route('plan.show', array_merge([$project, 'intent_analysis'], array_filter(['intent' => $intent, 'check' => $check]), $q)).'#keywords';
    $intentColor = ['informational' => '#2563EB', 'commercial' => '#7C3AED', 'transactional' => '#16A34A', 'navigational' => '#64748B', 'none' => '#CBD5E1'];
    $intentHelp = [
        'informational' => 'Wants to learn. Answer with a guide or blog post.',
        'commercial' => 'Comparing before buying. Best-of lists, guides, category pages.',
        'transactional' => 'Ready to buy. Collection or product pages.',
        'navigational' => 'Looking for a specific brand or shop. Only worth it for your own brand.',
    ];
@endphp

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. Approve Keyword Research first.</div></section>
@else

<section class="card">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
        <div style="max-width:760px">
            <p class="ct">Why people search each keyword</p>
            <div class="muted small" style="line-height:1.6">
                The {{ $total }} keywords from your Keyword Map, with their <strong>search intent</strong> and the <strong>kind of page Google ranks</strong> for them (from the top 10 results in Google {{ \App\Support\Markets::name($project->markets()[0]['country']) }}).
                When your page is a different kind of page from what Google shows, it rarely ranks: those come first below.
            </div>
            @if (! empty($d['analysed_at']))<div class="muted xs" style="margin-top:6px">Analysed {{ \Illuminate\Support\Carbon::parse($d['analysed_at'])->diffForHumans() }}.@if ($waitingTasks) {{ $waitingTasks }} Google check(s) still coming in; this page refreshes every minute.@endif</div>@endif
        </div>
        @if ($open)
            <form method="post" action="{{ route('intent.analyse', $project) }}">@csrf
                <button class="btn" type="submit" @disabled($step->status === 'generating')>{{ empty($d['analysed_at']) ? 'Analyse intent' : 'Analyse again' }}</button>
                <div class="hint" style="margin-top:6px">About 5 cents, plus one Google check per keyword not checked yet.</div>
            </form>
        @endif
    </div>
</section>

@foreach ($d['problems'] ?? [] as $msg)<div class="alert warn">{{ $msg }}</div>@endforeach

@if ($step->status === 'generating')
    <section class="card empty"><span class="pulse" aria-hidden="true"></span> Analysing intent… this page refreshes by itself.</section>
@elseif (empty($d['analysed_at']))
    <section class="card empty"><p class="ct">Not analysed yet</p><div class="small">Press <strong>Analyse intent</strong> to bring in the {{ $total }} Keyword Map keywords.</div></section>
@else

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
    @foreach (IntentAnalysisController::INTENTS as $k => $label)
        <a class="card statlink {{ $intent === $k ? 'on' : '' }}" href="{{ $link(['intent' => $intent === $k ? null : $k, 'page' => null]) }}" style="text-decoration:none;color:inherit;border-top:4px solid {{ $intentColor[$k] }}">
            <div class="big">{{ $intentCounts[$k]['n'] }}</div>
            <div style="font-weight:600">{{ $label }}</div>
            <div class="muted xs">{{ Ui::num($intentCounts[$k]['volume']) }} searches/mo</div>
            <div class="muted xs" style="margin-top:6px;line-height:1.5">{{ $intentHelp[$k] }}</div>
        </a>
    @endforeach
</div>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(300px,1fr));align-items:start">
    <section class="card">
        <p class="ct">What Google ranks for your keywords</p>
        @php $gt = array_sum($googleTypes); @endphp
        @if ($gt === 0)
            <div class="muted small">Waiting for the first Google checks to come in.</div>
        @else
            @foreach ($googleTypes as $type => $n)
                <div style="display:flex;align-items:center;gap:10px;margin-top:8px;font-size:13px">
                    <span style="width:120px">{{ PageTypes::LABELS[$type] }}</span>
                    <div style="flex:1;height:8px;background:#F1F5F9;border-radius:99px;overflow:hidden"><div style="width:{{ round($n / $gt * 100) }}%;height:100%;background:#4F46E5"></div></div>
                    <strong style="min-width:34px;text-align:right">{{ $n }}</strong>
                </div>
            @endforeach
            <div class="muted xs" style="margin-top:8px">Number of keywords where this kind of page is most of Google's top 10.</div>
        @endif
    </section>
    <section class="card">
        <p class="ct">What to do next</p>
        <ul class="small" style="margin:6px 0 0;padding-left:18px;line-height:1.7">
            @if ($checkCounts['mismatch'])<li><a href="{{ $link(['check' => 'mismatch', 'intent' => null, 'page' => null]) }}"><strong>{{ $checkCounts['mismatch'] }}</strong> {{ Str::plural('keyword', $checkCounts['mismatch']) }} {{ $checkCounts['mismatch'] === 1 ? 'ranks' : 'rank' }} with the wrong kind of page</a>: build the page Google wants, then map the keyword to it in Steps 5 and 7.</li>@endif
            @if ($checkCounts['no_page'])<li><a href="{{ $link(['check' => 'no_page', 'intent' => null, 'page' => null]) }}"><strong>{{ $checkCounts['no_page'] }}</strong> {{ Str::plural('keyword', $checkCounts['no_page']) }} {{ $checkCounts['no_page'] === 1 ? 'has' : 'have' }} no page yet</a>: they go on the Keywords Sitemap (Step 5) as pages to build.</li>@endif
            @if ($intentCounts['navigational']['n'])<li><a href="{{ $link(['intent' => 'navigational', 'check' => null, 'page' => null]) }}"><strong>{{ $intentCounts['navigational']['n'] }}</strong> navigational {{ Str::plural('keyword', $intentCounts['navigational']['n']) }}</a>: people looking for another shop (Primark, Tesco…). Select them and mark <strong>Not targeting</strong>.</li>@endif
            @if ($intentCounts['none']['n'])<li><a href="{{ $link(['intent' => 'none', 'check' => null, 'page' => null]) }}"><strong>{{ $intentCounts['none']['n'] }}</strong> {{ Str::plural('keyword', $intentCounts['none']['n']) }} {{ $intentCounts['none']['n'] === 1 ? 'has' : 'have' }} no intent yet</a>: set one before approving.</li>@endif
            <li>Happy with the intents? <strong>Approve the step</strong> and the keywords move on to Keyword Clustering.</li>
        </ul>
    </section>
</div>

<div id="keywords" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
    <span class="muted xs">Page check:</span>
    <a class="chip {{ ! $check ? 'on' : '' }}" href="{{ $link(['check' => null, 'page' => null]) }}">All <b>{{ $total }}</b></a>
    @foreach (PlanController::INTENT_CHECKS as $k => $label)
        @if ($checkCounts[$k])<a class="chip {{ $check === $k ? 'on' : '' }}" href="{{ $link(['check' => $k, 'page' => null]) }}">{{ $label }} <b>{{ $checkCounts[$k] }}</b></a>@endif
    @endforeach
    @if ($intent)<a class="small" href="{{ $link(['intent' => null, 'page' => null]) }}">Clear intent filter ({{ IntentAnalysisController::INTENTS[$intent] ?? 'Not set' }})</a>@endif
</div>

<form method="post" action="{{ route('intent.update', $project) }}">
    @csrf
    <section class="card" style="padding:0;overflow:hidden">
        @if ($open)
            <div style="display:flex;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid var(--line);flex-wrap:wrap">
                <label class="chk" style="margin:0"><input type="checkbox" onclick="document.querySelectorAll('.kw-pick').forEach(c => c.checked = this.checked)"> Select all on this page</label>
                <span style="flex:1"></span>
                <label for="action" class="sr">Change selected</label>
                <select id="action" name="action" class="in" style="width:auto;min-height:34px">
                    @foreach (IntentAnalysisController::INTENTS as $k => $label)<option value="{{ $k }}">Set intent: {{ $label }}</option>@endforeach
                    <option value="not_targeting">Mark Not targeting</option>
                </select>
                <button class="btn btn-sm" type="submit">Apply to selected</button>
            </div>
        @endif
        <div class="scroll">
        <table class="data">
            <thead><tr>
                @if ($open)<th style="width:30px"></th>@endif
                <th>Keyword</th><th style="text-align:right">Searches</th><th>Intent</th><th>Google ranks</th><th>Your page</th><th>Fit</th><th style="text-align:right">Position</th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php $k = $r['k']; $g = $r['google']; @endphp
                <tr>
                    @if ($open)<td><input class="kw-pick" type="checkbox" name="keywords[]" value="{{ $k->id }}" aria-label="Select {{ $k->keyword }}"></td>@endif
                    <td style="font-weight:500;white-space:normal;min-width:200px">{{ $k->keyword }}</td>
                    <td style="text-align:right">{{ $k->volume !== null ? Ui::num($k->volume) : '—' }}</td>
                    <td><span class="pill" style="background:{{ $intentColor[$k->intent ?? 'none'] }}1A;color:{{ $k->intent ? $intentColor[$k->intent] : '#64748B' }}">{{ IntentAnalysisController::INTENTS[$k->intent] ?? 'Not set' }}</span></td>
                    <td class="small">
                        @if ($g['type'])<strong>{{ PageTypes::LABELS[$g['type']] }}</strong> <span class="muted xs">{{ $g['share'] }} of {{ $g['total'] }}</span>
                        @elseif ($k->rank_task_id)<span class="muted xs">checking Google…</span>
                        @else <span class="muted">—</span> @endif
                    </td>
                    <td class="url" style="white-space:normal;word-break:break-all;max-width:230px">@if ($r['url']){{ Ui::path($r['url']) }}<div class="muted xs">{{ PageTypes::LABELS[$r['mine']] ?? '' }}</div>@else<span class="muted">—</span>@endif</td>
                    <td class="small" style="white-space:normal;min-width:150px">
                        @switch($r['check'])
                            @case('match')<span style="color:#166534">✓ {{ $k->position !== null && $k->position <= 10 && $k->ranking_url ? 'On page 1' : 'Fits' }}</span>@break
                            @case('mismatch')<span style="color:#B91C1C;font-weight:600">✕ Wrong page type</span><div class="xs muted">Google wants {{ PageTypes::ADVICE[$g['type']] }}</div>@break
                            @case('no_page')<span style="color:#B45309;font-weight:600">No page yet</span><div class="xs muted">Build {{ PageTypes::ADVICE[$g['type']] }}</div>@break
                            @default<span class="muted xs">Waiting for Google</span>
                        @endswitch
                    </td>
                    <td style="text-align:right">{{ $k->ranked_on ? ($k->position ?? '100+') : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty">No keywords match these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
        @include('partials.pager', ['p' => $rows, 'label' => 'Intent pages'])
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
            <textarea id="notes" name="notes" class="in" rows="4" placeholder="Intent decisions, pages to build, keywords to drop…">{{ old('notes', $step->notes) }}</textarea>
            <div><button class="btn2" type="submit">Save notes</button></div>
        </form>
    @else
        <div style="white-space:pre-wrap;font-size:14px;line-height:1.6">{{ $step->notes ?: 'No notes.' }}</div>
    @endif
</section>
@endif
@endsection
