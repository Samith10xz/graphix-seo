@extends('layouts.app', ['title' => 'Competitor Analysis · '.$project->domain])
@use('App\Support\Ui')

@if ($step->status === 'generating')
    @push('scripts')<script>setTimeout(() => location.reload(), 10000)</script>@endpush
@endif

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php
    $data = $step->data ?? [];
    $own = $data['own_snapshot'] ?? null;
    $included = $competitors->where('included', true);
    $bullets = collect(preg_split('/\R/', (string) ($data['insights'] ?? '')))
        ->map(fn ($l) => trim(str_replace(['**', '__'], '', preg_replace('/^\s*([-*•]|\d+[.)])\s*/u', '', $l))))
        ->filter()->values();
    $cell = function (?array $s, string $k, string $fmt = 'num') {
        if (! $s || ! ($s['ok'] ?? false) || ! array_key_exists($k, $s)) return '—';
        $v = $s[$k];
        return match ($fmt) {
            'ms' => Ui::seconds((int) $v),
            'bool' => $v ? 'Yes' : 'No',
            'list' => $v ? implode(', ', $v) : 'None',
            default => is_numeric($v) ? Ui::num($v) : (string) $v,
        };
    };
    // Better than the project's own home page? (higher is better unless noted)
    $beats = function (?array $s, string $k, bool $lowerBetter = false) use ($own) {
        if (! $s || ! $own || ! ($s['ok'] ?? false) || ! ($own['ok'] ?? false)) return false;
        return $lowerBetter ? $s[$k] < $own[$k] * 0.8 : $s[$k] > $own[$k] * 1.2;
    };
@endphp

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked.</div></section>
@else

@if (! empty($data['needs']) && $step->status === 'ready')
    <div class="alert info" role="status">{{ $data['needs'] }}</div>
@endif
@if (! empty($data['notice']))
    <div class="alert warn" role="status">{{ $data['notice'] }}
        @if (! empty($data['generated_at']))<div class="xs" style="margin-top:4px;opacity:.85">From the run on {{ \Illuminate\Support\Carbon::parse($data['generated_at'])->format('j M Y, H:i') }}. Press Refresh data to run it again.</div>@endif
    </div>
@endif

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr))">
    <div class="card"><div class="big">{{ $included->count() }}</div><div class="muted small">competitors in the analysis</div></div>
    <div class="card"><div class="big">{{ $own && ($own['ok'] ?? false) ? $own['seo_score'] : '—' }}</div><div class="muted small">your home page SEO score</div></div>
    @php $snaps = $included->map(fn ($c) => $c->metrics['snapshot'] ?? null)->filter(fn ($s) => $s && ($s['ok'] ?? false)); @endphp
    <div class="card"><div class="big">{{ $snaps->isNotEmpty() ? round($snaps->avg('seo_score')) : '—' }}</div><div class="muted small">competitors' average SEO score</div></div>
    <div class="card"><div class="big">{{ $snaps->isNotEmpty() ? Ui::num(round($snaps->avg('word_count'))) : '—' }}</div><div class="muted small">competitors' average words on home page{{ $own && ($own['ok'] ?? false) ? ' (yours '.Ui::num($own['word_count']).')' : '' }}</div></div>
</div>

<div class="row-wrap">
<section class="card" style="flex:3 1 480px">
    <p class="ct">What the competitors do better</p>
    @if ($bullets->isNotEmpty())
        <ul style="margin:10px 0 0;padding-left:20px;line-height:1.6">
            @foreach ($bullets as $b)<li style="margin-bottom:6px">{{ $b }}</li>@endforeach
        </ul>
        <div class="muted xs" style="margin-top:10px">Written by AI from the numbers on this page{{ ! empty($data['generated_at']) ? ', '.\Illuminate\Support\Carbon::parse($data['generated_at'])->diffForHumans() : '' }}.</div>
    @elseif ($step->status === 'generating')
        <div class="empty">Collecting data and writing the summary…</div>
    @elseif ($included->isEmpty())
        <div class="empty">Add at least one competitor on the right, then press Refresh data.</div>
    @else
        <div class="empty">No summary yet. Press Refresh data to write one.</div>
    @endif
</section>

<aside style="flex:2 1 280px;display:flex;flex-direction:column;gap:16px">
    @if ($canManage && ! $step->isApproved())
    <section class="card">
        <p class="ct">Add competitors</p>
        <form method="post" action="{{ route('competitors.store', $project) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
            @csrf
            <label for="domains" class="sr">Competitor websites</label>
            <textarea id="domains" name="domains" class="in" rows="3" placeholder="competitor.com&#10;another-site.lk" required>{{ old('domains') }}</textarea>
            <div class="hint" style="margin-top:0">One website per line. Up to {{ \App\Modules\Competitors\Http\CompetitorController::MAX }} in total.</div>
            <button class="btn" type="submit">Add</button>
        </form>
    </section>
    @endif
    <section class="card">
        <p class="ct">How to read this</p>
        <div class="muted small" style="line-height:1.6">Each site's home page is checked the same way as your crawl. <span class="pill warn">Amber</span> marks a number where a competitor is clearly ahead of you. Competitors marked "Google search" were found by live Google searches through Gemini. Keyword and traffic numbers come from DataForSEO when it is set up.</div>
    </section>
</aside>
</div>

@if (! empty($data['search_details']))
    @php $sd = $data['search_details']; @endphp
    <details class="card small">
        <summary style="cursor:pointer;font-weight:600">Google search details (backup discovery through Gemini)</summary>
        <div style="margin-top:10px;line-height:1.7">
            <div><strong>Model:</strong> {{ $sd['model'] ?? '—' }}{{ ! empty($sd['also_tried']) ? ' (also tried: '.implode(', ', $sd['also_tried']).')' : '' }}</div>
            @if (($sd['attempts'] ?? 1) > 1)<div><strong>Attempts:</strong> {{ $sd['attempts'] }} (Gemini skipped the search the first time)</div>@endif
            <div><strong>Searches run:</strong> {{ implode(' · ', $sd['queries'] ?? []) ?: '—' }}</div>
            <div><strong>Sites Gemini proposed:</strong> {{ implode(', ', array_filter($sd['proposed'] ?? [])) ?: ($sd['answer_read'] ?? true ? 'none' : 'answer could not be read') }}</div>
            <div><strong>Sites in Google's results:</strong> {{ implode(', ', $sd['sources'] ?? []) ?: '—' }}</div>
            @if (! empty($sd['finish_reason']))<div><strong>Gemini stopped because:</strong> {{ $sd['finish_reason'] }}{{ ! empty($sd['thinking_tokens']) ? ' ('.$sd['thinking_tokens'].' thinking tokens)' : '' }}</div>@endif
            @if (! ($sd['answer_read'] ?? true) && ! empty($sd['answer_start']))<div><strong>Start of answer:</strong> <span class="mono">{{ $sd['answer_start'] }}</span></div>@endif
            @if (! empty($sd['error']))<div><strong>Error:</strong> {{ $sd['error'] }}</div>@endif
            <div class="muted xs">A proposed site is kept only when it also appears in Google's results, and big platforms (social, marketplaces, directories) are skipped.</div>
        </div>
    </details>
@endif

<section class="card" style="padding:0">
    <div style="padding:18px 20px 8px"><p class="ct" style="margin:0">Side-by-side</p></div>
    <div class="scroll">
    <table class="data">
        <thead><tr>
            <th>Website</th><th>Shared keywords</th><th>Organic keywords</th><th>Est. traffic</th>
            <th>SEO score</th><th>AI score</th><th>Words</th><th>Load time</th><th>Title</th><th>Meta desc.</th><th>H1</th><th>Schema</th><th></th>
        </tr></thead>
        <tbody>
        <tr style="background:var(--accent-l)">
            <td style="font-weight:700">{{ $project->domain }} <span class="pill info">You</span></td>
            <td>—</td><td>—</td><td>—</td>
            <td>{{ $cell($own, 'seo_score') }}</td><td>{{ $cell($own, 'ai_score') }}</td><td>{{ $cell($own, 'word_count') }}</td>
            <td>{{ $cell($own, 'load_ms', 'ms') }}</td><td>{{ $cell($own, 'title_length') }}</td><td>{{ $cell($own, 'description_length') }}</td>
            <td>{{ $own && ($own['ok'] ?? false) ? ($own['h1'] ? 'Yes' : 'Missing') : '—' }}</td><td>{{ $cell($own, 'schema_types', 'list') }}</td><td></td>
        </tr>
        @forelse ($competitors as $c)
            @php $s = $c->metrics['snapshot'] ?? null; @endphp
            <tr @if (! $c->included) style="opacity:.55" @endif>
                <td style="font-weight:500">
                    <a href="https://{{ $c->domain }}" target="_blank" rel="noopener">{{ $c->domain }}</a>
                    <span class="pill neutral">{{ match ($c->source) { 'manual' => 'Added', 'search' => 'Google search', default => 'Found' } }}</span>
                    <a class="xs" href="{{ route('competitors.keywords', [$project, $c]) }}" style="margin-left:4px">Keywords →</a>
                    @if (! empty($c->metrics['search']['keywords']))
                        <div class="muted xs" style="white-space:normal;max-width:320px;margin-top:4px">Ranks for: {{ implode(', ', array_slice($c->metrics['search']['keywords'], 0, 4)) }}</div>
                    @endif
                    @if (count($c->metrics['markets'] ?? []) > 0 && count($project->markets()) > 1)
                        <div class="muted xs" style="white-space:normal;max-width:340px;margin-top:4px">Found in: {{ collect($c->metrics['markets'])->map(fn ($m, $cc) => \App\Support\Markets::name($cc).' ('.Ui::num($m['shared_keywords'] ?? 0).' shared)')->implode(', ') }}</div>
                    @endif
                    @if ($s && ! ($s['ok'] ?? false))<span class="pill crit" title="{{ $s['error'] ?? 'HTTP '.($s['status'] ?? 0) }}">Not reachable</span>@endif
                </td>
                <td>{{ $c->shared_keywords !== null ? Ui::num($c->shared_keywords) : '—' }}</td>
                <td>{{ $c->organic_keywords !== null ? Ui::num($c->organic_keywords) : '—' }}</td>
                <td>{{ $c->estimated_traffic !== null ? Ui::num($c->estimated_traffic) : '—' }}</td>
                <td>@if ($beats($s, 'seo_score'))<span class="pill warn">{{ $cell($s, 'seo_score') }}</span>@else{{ $cell($s, 'seo_score') }}@endif</td>
                <td>@if ($beats($s, 'ai_score'))<span class="pill warn">{{ $cell($s, 'ai_score') }}</span>@else{{ $cell($s, 'ai_score') }}@endif</td>
                <td>@if ($beats($s, 'word_count'))<span class="pill warn">{{ $cell($s, 'word_count') }}</span>@else{{ $cell($s, 'word_count') }}@endif</td>
                <td>@if ($beats($s, 'load_ms', true))<span class="pill warn">{{ $cell($s, 'load_ms', 'ms') }}</span>@else{{ $cell($s, 'load_ms', 'ms') }}@endif</td>
                <td>{{ $cell($s, 'title_length') }}</td>
                <td>{{ $cell($s, 'description_length') }}</td>
                <td>{{ $s && ($s['ok'] ?? false) ? ($s['h1'] ? 'Yes' : 'Missing') : '—' }}</td>
                <td>{{ $cell($s, 'schema_types', 'list') }}</td>
                <td>
                    @if ($canManage && ! $step->isApproved())
                    <div style="display:flex;gap:12px">
                        <form method="post" action="{{ route('competitors.update', [$project, $c]) }}">@csrf @method('patch')
                            <input type="hidden" name="included" value="{{ $c->included ? 0 : 1 }}">
                            <button class="linkbtn" type="submit">{{ $c->included ? 'Leave out' : 'Include' }}</button>
                        </form>
                        <form method="post" action="{{ route('competitors.destroy', [$project, $c]) }}" onsubmit="return confirm('Remove {{ $c->domain }}?')">@csrf @method('delete')
                            <button class="linkbtn" type="submit" style="color:#B91C1C">Remove</button>
                        </form>
                    </div>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="13" class="muted">No competitors yet.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
</section>
@endif
@endsection
