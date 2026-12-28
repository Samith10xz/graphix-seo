{{-- Crawl Explorer: element views, comparison and crawl settings. --}}
<div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center">
    <nav class="tabs" aria-label="Explorer views" style="margin:0;border:0;flex-wrap:wrap;gap:4px">
        @foreach ($views as $key => $label)
            <a class="tab {{ $view === $key ? 'on' : '' }}" href="{{ route('crawler.explorer', array_filter([$project, 'view' => $key === 'pages' ? null : $key, 'crawl' => request('crawl')])) }}" @if ($view === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        @if ($previous)
            <a class="btn2 btn-sm" href="{{ route('crawler.compare', [$project, 'crawl' => $crawl->id, 'with' => $previous->id]) }}">Compare with previous crawl</a>
        @endif
        @if ($canManage)
            <button class="btn2 btn-sm" type="button" onclick="document.getElementById('crawl-settings').showModal()">Crawl settings</button>
        @endif
    </div>
</div>
@if (($options['schedule'] ?? 'off') !== 'off' || ! empty($options['include']) || ! empty($options['exclude']) || ($options['max_depth'] ?? null) !== null)
    <div class="muted xs" style="margin-top:-6px">
        {{ collect([
            ($options['schedule'] ?? 'off') !== 'off' ? 'Crawls '.strtolower(\App\Modules\Crawler\Services\CrawlOptions::SCHEDULES[$options['schedule']]) : null,
            ($options['max_depth'] ?? null) !== null ? 'up to '.$options['max_depth'].' clicks deep' : null,
            ! empty($options['include']) ? 'only addresses with '.implode(' or ', array_map(fn ($r) => '“'.$r.'”', $options['include'])) : null,
            ! empty($options['exclude']) ? 'skipping '.implode(', ', array_map(fn ($r) => '“'.$r.'”', $options['exclude'])) : null,
        ])->filter()->implode(' · ') }}
    </div>
@endif
