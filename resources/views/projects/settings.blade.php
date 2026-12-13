@extends('layouts.app', ['title' => 'Settings · '.$project->domain])

@section('content')
@include('partials.project-header', ['section' => 'Settings'])

<form class="card" method="post" action="{{ route('projects.settings.update', $project) }}" style="display:flex;flex-direction:column;gap:22px;padding:28px;max-width:860px">
    @csrf
    @method('put')

    <div>
        <p class="ct">Market</p>
        <div class="hint" style="margin-top:2px">Keyword data, competitor suggestions and search volumes all follow this country and language.</div>
    </div>

    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
        <div class="field">
            <label for="country">Target country</label>
            <select id="country" name="country" class="in">
                @foreach ($countries as $code => $name)
                    <option value="{{ $code }}" @selected(old('country', $project->country) === $code)>{{ $name }}</option>
                @endforeach
            </select>
            @error('country')<div class="err">{{ $message }}</div>@enderror
        </div>
        <div class="field">
            <label for="language">Language</label>
            <select id="language" name="language" class="in">
                @foreach ($languages as $code => $name)
                    <option value="{{ $code }}" @selected(old('language', $project->language) === $code)>{{ $name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="niche">Field (niche)</label>
            <input id="niche" name="niche" class="in" value="{{ old('niche', $project->niche) }}" maxlength="120" placeholder="e.g. Clothing manufacturer">
        </div>
    </div>

    @if ($competitorStep && ! $competitorStep->isApproved() && $competitorStep->status !== 'locked')
        <label class="chk"><input type="checkbox" name="rerun_competitors" value="1" @checked(old('rerun_competitors', true))> If the country or language changes, re-run step 1 (Competitor Analysis) for the new market</label>
    @endif

    <div style="border-top:1px solid #E2E8F0;padding-top:20px">
        <p class="ct">Crawl</p>
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr));margin-top:12px;align-items:center">
            <div class="field">
                <label for="max_pages">Page limit</label>
                <select id="max_pages" name="max_pages" class="in">
                    @foreach ($pageLimits as $limit)
                        <option value="{{ $limit }}" @selected((int) old('max_pages', $project->setting('max_pages', 500)) === $limit)>{{ number_format($limit) }} pages</option>
                    @endforeach
                </select>
            </div>
            <label class="chk"><input type="checkbox" name="respect_robots" value="1" @checked(old('respect_robots', $project->setting('respect_robots', true)))> Respect robots.txt</label>
            <label class="chk"><input type="checkbox" name="suggest_competitors" value="1" @checked(old('suggest_competitors', $project->setting('suggest_competitors', true)))> Suggest competitors from Google results</label>
        </div>
    </div>

    <div><button class="btn" type="submit">Save settings</button></div>
</form>
@endsection
