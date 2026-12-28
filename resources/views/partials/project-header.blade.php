@php
    $languages = \App\Support\Markets::LANGUAGES;
    $extraMarkets = $project->extraMarkets();
    $tabs = [
        'projects.show' => 'Overview',
        'plan.index' => 'SEO Plan',
        'crawler.explorer' => 'Crawl Explorer',
        'crawler.issues' => 'Issues',
        'crawler.structure' => 'Site Structure',
        'keywords.index' => 'Keywords',
        'gsc.index' => 'Search Console',
        'ga4.index' => 'Analytics',
    ];
    $running = $project->crawls()->whereIn('status', ['queued', 'running'])->exists();
@endphp
<div class="top">
    <div style="min-width:0">
        <div class="crumb"><a href="{{ route('projects.index') }}">Projects</a> / {{ $project->domain }}{{ isset($section) ? ' / '.$section : '' }}</div>
        <h1 class="title">{{ $project->name }}</h1>
        <div class="muted" style="font-size:13px;margin-top:4px">
            {{ \App\Support\Markets::name($project->country) }} · {{ $languages[$project->language] ?? $project->language }}{{ $extraMarkets ? ' · also '.implode(', ', array_map(fn ($m) => \App\Support\Markets::name($m['country']), $extraMarkets)) : '' }}{{ $project->niche ? ' · '.$project->niche : '' }}
            · <a href="{{ $project->url }}" target="_blank" rel="noopener">{{ $project->url }}</a>
        </div>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <a class="btn2" href="{{ route('projects.settings', $project) }}">Settings</a>
        <form method="post" action="{{ route('projects.recrawl', $project) }}">
            @csrf
            <button class="btn" type="submit" @disabled($running)>{{ $running ? 'Crawling…' : 'Re-crawl' }}</button>
        </form>
    </div>
</div>
<div class="tabs" role="navigation" aria-label="Project views">
    @foreach ($tabs as $route => $label)
        @php $on = request()->routeIs($route === 'plan.index' ? 'plan.*' : $route); @endphp
        <a class="tab {{ $on ? 'on' : '' }}" href="{{ route($route, $project) }}" @if ($on) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</div>
