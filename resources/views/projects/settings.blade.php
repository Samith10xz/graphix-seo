@extends('layouts.app', ['title' => 'Settings · '.$project->domain])
@use('App\Support\Markets')

@section('content')
@include('partials.project-header', ['section' => 'Settings'])

<form method="post" action="{{ route('projects.settings.update', $project) }}" class="grid" style="grid-template-columns:repeat(auto-fit,minmax(340px,1fr));align-items:start">
    @csrf
    <section class="card">
        <p class="ct">Project</p>
        <div class="field"><label for="name">Name</label>
            <input id="name" name="name" class="in" value="{{ old('name', $project->name) }}" @disabled(! $canManage)>
            @error('name')<div class="err">{{ $message }}</div>@enderror</div>
        <div class="field" style="margin-top:12px"><label for="niche">Niche (helps the AI and the Google-search backup)</label>
            <input id="niche" name="niche" class="in" placeholder="e.g. ethical clothing manufacturer" value="{{ old('niche', $project->niche) }}" @disabled(! $canManage)></div>
        <div class="kv" style="margin-top:12px"><span class="muted">Website</span><span><a href="{{ $project->url }}" target="_blank" rel="noopener">{{ $project->url }}</a></span></div>
        <div class="kv"><span class="muted">Crawl settings</span><span><a href="{{ route('crawler.explorer', $project) }}">In the Crawl Explorer</a></span></div>
    </section>

    <section class="card">
        <p class="ct">Markets</p>
        <div class="muted small" style="margin-bottom:12px;line-height:1.6">Where the site wants to rank on Google. The main market is used for keyword volumes and difficulty. Competitor Analysis looks for competitors in every market listed here.</div>

        <div style="display:grid;grid-template-columns:1fr 160px;gap:8px;align-items:end">
            <div class="field"><label for="country">Main country</label>
                <select id="country" name="country" class="in" @disabled(! $canManage)>@include('partials.country-options', ['selected' => old('country', $project->country)])</select></div>
            <div class="field"><label for="language">Language</label>
                <select id="language" name="language" class="in" @disabled(! $canManage)>
                    @foreach (Markets::LANGUAGES as $code => $name)<option value="{{ $code }}" @selected(old('language', $project->language) === $code)>{{ $name }}</option>@endforeach
                </select></div>
        </div>
        @error('country')<div class="err">{{ $message }}</div>@enderror

        <div class="navlabel" style="color:var(--muted);padding:0;margin:18px 0 8px">Extra markets (up to {{ \App\Modules\Projects\Http\ProjectSettingsController::MAX_EXTRA_MARKETS }})</div>
        @php $rows = old('markets', $markets); @endphp
        @for ($i = 0; $i < \App\Modules\Projects\Http\ProjectSettingsController::MAX_EXTRA_MARKETS; $i++)
            @php $m = $rows[$i] ?? []; @endphp
            <div style="display:grid;grid-template-columns:1fr 160px;gap:8px;margin-bottom:6px">
                <label class="sr" for="m{{ $i }}c">Extra market {{ $i + 1 }}</label>
                <select id="m{{ $i }}c" name="markets[{{ $i }}][country]" class="in" style="min-height:38px" @disabled(! $canManage)>
                    <option value="">{{ $i === 0 && ! $markets ? 'Add a country…' : '—' }}</option>
                    @include('partials.country-options', ['selected' => $m['country'] ?? ''])
                </select>
                <label class="sr" for="m{{ $i }}l">Language for extra market {{ $i + 1 }}</label>
                <select id="m{{ $i }}l" name="markets[{{ $i }}][language]" class="in" style="min-height:38px" @disabled(! $canManage)>
                    <option value="">Usual language</option>
                    @foreach (Markets::LANGUAGES as $code => $name)<option value="{{ $code }}" @selected(($m['language'] ?? '') === $code)>{{ $name }}</option>@endforeach
                </select>
            </div>
            @error("markets.$i.country")<div class="err">{{ $message }}</div>@enderror
        @endfor
        <div class="hint">Leave a row empty to remove it. "Usual language" picks the country's main search language (German for Germany, English for the UK).</div>

        @if ($canManage)
            <label class="chk" style="margin-top:14px"><input type="checkbox" name="refresh" value="1" checked> Run Competitor Analysis again if the markets change</label>
        @endif
    </section>

    @if ($canManage)
        <div style="grid-column:1/-1;display:flex;gap:10px;justify-content:flex-end">
            <a class="btn2" href="{{ route('projects.show', $project) }}">Cancel</a>
            <button class="btn" type="submit">Save settings</button>
        </div>
    @else
        <div class="muted small" style="grid-column:1/-1">Only owners and managers can change these settings.</div>
    @endif
</form>
@endsection
