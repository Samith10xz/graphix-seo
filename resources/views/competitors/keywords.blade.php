@extends('layouts.app', ['title' => $competitor->domain.' keywords · '.$project->domain])
@use('App\Support\Ui')
@use('App\Support\Markets')
@use('App\Modules\Competitors\Http\CompetitorKeywordsController')

@section('content')
@include('partials.project-header', ['section' => 'Competitor keywords'])

@php
    $link = fn (array $q) => route('competitors.keywords', array_merge([$project, $competitor], ['market' => $market['country'], 'tab' => $tab], $q));
    $rankPill = fn (?int $r) => $r === null ? '—' : '<span class="pill '.($r <= 3 ? 'ok' : ($r <= 10 ? 'info' : 'neutral')).'">'.$r.'</span>';
@endphp

<section class="card" style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;align-items:center">
    <div>
        <div class="crumb"><a href="{{ route('plan.show', [$project, 'competitor_analysis']) }}">Competitor Analysis</a> / keywords</div>
        <p class="ct" style="margin:4px 0 2px">{{ $project->domain }} vs <a href="https://{{ $competitor->domain }}" target="_blank" rel="noopener">{{ $competitor->domain }}</a></p>
        <div class="muted xs">
            Google {{ Markets::name($market['country']) }}, {{ Markets::languageName($market['language']) }}.
            @if ($perMarket) {{ Ui::num($perMarket['shared_keywords'] ?? 0) }} shared keywords · they rank for {{ Ui::num($perMarket['organic_keywords'] ?? 0) }} in total. @endif
            Top {{ CompetitorKeywordsController::LIMIT }} by search volume, from DataForSEO (refreshed weekly).
        </div>
    </div>
    @if (count($markets) > 1)
        <nav class="tabs" aria-label="Market" style="margin:0;border:0">
            @foreach ($markets as $m)
                <a class="tab {{ $m['country'] === $market['country'] ? 'on' : '' }}" href="{{ $link(['market' => $m['country']]) }}">{{ Markets::name($m['country']) }}</a>
            @endforeach
        </nav>
    @endif
</section>

<div style="display:flex;gap:8px;flex-wrap:wrap">
    @foreach (CompetitorKeywordsController::TABS as $key => $label)
        <a class="chip {{ $tab === $key ? 'on' : '' }}" href="{{ $link(['tab' => $key]) }}">{{ $label }}</a>
    @endforeach
</div>
<div class="muted small" style="margin-top:-4px">
    {{ $tab === 'gap'
        ? 'Searches where '.$competitor->domain.' ranks in Google\'s top 100 and your site does not appear at all. Pick the ones that fit what you sell and track them.'
        : 'Searches where both sites rank. A lower number is a better position; 1–10 is the first page of Google.' }}
</div>

@if ($error)
    <div class="alert crit">{{ $error }}</div>
@else
<form method="post" action="{{ route('competitors.keywords.track', [$project, $competitor]) }}">
    @csrf
    <section class="card" style="padding:0;overflow:hidden">
        @if ($canManage && $rows)
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid var(--line)">
                <label class="chk" style="margin:0"><input type="checkbox" onclick="document.querySelectorAll('.kw-pick').forEach(c => c.checked = this.checked)"> Select all</label>
                <button class="btn btn-sm" type="submit">Track selected keywords</button>
            </div>
        @endif
        <div class="scroll">
        <table class="data">
            <thead><tr>
                @if ($canManage)<th style="width:30px"></th>@endif
                <th>Keyword</th><th style="text-align:right">Searches / month</th><th style="text-align:right">Difficulty</th><th>Intent</th>
                @if ($tab === 'shared')<th>Your position</th>@endif
                <th>Their position</th><th>Their page</th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php $isTracked = isset($tracked[mb_strtolower($r['keyword'])]); @endphp
                <tr>
                    @if ($canManage)<td>@if ($isTracked)<span class="pill ok" title="Already tracked">✓</span>@else<input class="kw-pick" type="checkbox" name="keywords[]" value="{{ $r['keyword'] }}" aria-label="Track {{ $r['keyword'] }}">@endif</td>@endif
                    <td style="font-weight:500">{{ $r['keyword'] }}</td>
                    <td style="text-align:right">{{ $r['volume'] !== null ? Ui::num($r['volume']) : '—' }}</td>
                    <td style="text-align:right">@if ($r['difficulty'] !== null)<span class="pill {{ $r['difficulty'] >= 70 ? 'crit' : ($r['difficulty'] >= 40 ? 'warn' : 'ok') }}">{{ $r['difficulty'] }}</span>@else — @endif</td>
                    <td class="xs">{{ $r['intent'] ? ucfirst($r['intent']) : '—' }}</td>
                    @if ($tab === 'shared')
                        <td>{!! $rankPill($r['your_rank']) !!} @if ($r['your_url'])<span class="url muted xs" title="{{ $r['your_url'] }}">{{ Ui::path($r['your_url']) }}</span>@endif</td>
                    @endif
                    <td>{!! $rankPill($r['their_rank']) !!}</td>
                    <td>@if ($r['their_url'])<a class="url xs" href="{{ $r['their_url'] }}" target="_blank" rel="noopener" title="{{ $r['their_url'] }}">{{ Ui::path($r['their_url']) }}</a>@else — @endif</td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty">{{ $tab === 'gap' ? 'No keywords found where only '.$competitor->domain.' ranks in this market.' : 'These two sites share no ranking keywords in this market yet.' }}</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
    </section>
    @error('keywords')<div class="err">{{ $message }}</div>@enderror
</form>
@endif
@endsection
