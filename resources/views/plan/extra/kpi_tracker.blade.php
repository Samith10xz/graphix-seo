@php $started = $data['started'] ?? []; $months = $data['months'] ?? []; $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('j M Y'); @endphp
@if ($started)
<div class="muted small">Start =
    @isset($started['search'])the first 28 days of Search Console data, from {{ $date($started['search']) }}@endisset{{ count($started) > 1 ? '; ' : '' }}@isset($started['crawl'])the first crawl on {{ $date($started['crawl']) }}@endisset.
</div>
@endif
@if (count($months) > 1)
<section class="card" style="padding:0">
    <div class="tbar"><p class="ct" style="margin:0">Month by month</p></div>
    <div class="scroll"><table class="data">
        <thead><tr><th>Month</th><th>Clicks</th><th>Impressions</th><th>Click rate</th><th>Position</th><th>SEO score</th><th>AI score</th></tr></thead>
        <tbody>
        @foreach (array_reverse($months) as $m)
            <tr><td>{{ \Illuminate\Support\Carbon::parse($m['month'].'-01')->format('M Y') }}</td>
                <td>{{ $m['clicks'] === null ? '—' : number_format($m['clicks']) }}</td><td>{{ $m['impressions'] === null ? '—' : number_format($m['impressions']) }}</td>
                <td>{{ $m['ctr'] === null ? '—' : $m['ctr'].'%' }}</td><td>{{ $m['position'] ?? '—' }}</td><td>{{ $m['seo_score'] ?? '—' }}</td><td>{{ $m['ai_score'] ?? '—' }}</td></tr>
        @endforeach
        </tbody>
    </table></div>
</section>
@endif
