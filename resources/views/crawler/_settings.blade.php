{{-- Crawl settings drawer (owners and managers). Applies from the next crawl. --}}
@if ($canManage)
@php
    $o = $options;
    $rules = old('rules', $o['rules']);
    $openNow = $errors->hasAny(['max_pages', 'speed', 'user_agent', 'schedule', 'max_depth', 'include', 'exclude']) || collect($errors->keys())->contains(fn ($k) => str_starts_with($k, 'rules'));
@endphp
<dialog id="crawl-settings" aria-labelledby="cs-title" style="border:0;padding:0;margin:0 0 0 auto;height:100vh;max-height:100vh;width:min(520px,100vw);border-radius:0;box-shadow:-12px 0 40px rgba(15,23,42,.18)">
    <form method="post" action="{{ route('crawler.settings', $project) }}" style="display:flex;flex-direction:column;height:100%">
        @csrf
        <div style="display:flex;justify-content:space-between;align-items:center;padding:18px 22px;border-bottom:1px solid var(--line)">
            <div><p class="ct" id="cs-title" style="margin:0">Crawl settings</p><div class="muted xs">For {{ $project->domain }}. Changes apply from the next crawl.</div></div>
            <button class="btn2 btn-sm" type="button" onclick="this.closest('dialog').close()">Close</button>
        </div>
        <div style="flex:1;overflow:auto;padding:18px 22px;display:flex;flex-direction:column;gap:18px">
            @if ($errors->any())
                <div class="alert crit">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
            @endif

            <div>
                <div class="navlabel" style="color:var(--muted);padding:0;margin-bottom:8px">Limits</div>
                <div class="grid" style="grid-template-columns:1fr 1fr">
                    <div class="field"><label for="cs-max">Page limit</label>
                        <select id="cs-max" name="max_pages" class="in">
                            @foreach ([100, 250, 500, 1000, 2500, 5000, 10000] as $n)
                                @if ($n <= (int) config('crawler.max_pages', 1000))
                                    <option value="{{ $n }}" @selected((int) old('max_pages', $project->setting('max_pages', 500)) === $n)>{{ number_format($n) }} pages</option>
                                @endif
                            @endforeach
                        </select></div>
                    <div class="field"><label for="cs-depth">Click depth limit</label>
                        <input id="cs-depth" name="max_depth" type="number" min="0" max="50" class="in" placeholder="No limit" value="{{ old('max_depth', $o['max_depth']) }}"></div>
                </div>
            </div>

            <div>
                <div class="navlabel" style="color:var(--muted);padding:0;margin-bottom:8px">How to crawl</div>
                <div class="grid" style="grid-template-columns:1fr 1fr">
                    <div class="field"><label for="cs-speed">Speed</label>
                        <select id="cs-speed" name="speed" class="in">
                            @foreach (\App\Modules\Crawler\Services\CrawlOptions::SPEEDS as $k => $label)<option value="{{ $k }}" @selected(old('speed', $o['speed']) === $k)>{{ $label }}</option>@endforeach
                        </select></div>
                    <div class="field"><label for="cs-ua">Crawl as</label>
                        <select id="cs-ua" name="user_agent" class="in">
                            @foreach (\App\Modules\Crawler\Services\CrawlOptions::AGENTS as $k => $label)<option value="{{ $k }}" @selected(old('user_agent', $o['user_agent']) === $k)>{{ $label }}</option>@endforeach
                        </select></div>
                </div>
                <label class="chk" style="margin-top:10px"><input type="checkbox" name="respect_robots" value="1" @checked(old('respect_robots', $project->setting('respect_robots', true)))> Respect robots.txt</label>
                <div class="hint">Use "Gentle" for small or busy sites. "Crawl as" changes the browser name the site sees; robots.txt rules are always read for the Graphix SEO bot.</div>
            </div>

            <div>
                <div class="navlabel" style="color:var(--muted);padding:0;margin-bottom:8px">Which addresses</div>
                <div class="field"><label for="cs-inc">Only crawl addresses containing (one per line)</label>
                    <textarea id="cs-inc" name="include" class="in" rows="3" placeholder="/blog/&#10;/collections/">{{ old('include', implode("\n", $o['include'])) }}</textarea></div>
                <div class="field" style="margin-top:10px"><label for="cs-exc">Skip addresses containing (one per line)</label>
                    <textarea id="cs-exc" name="exclude" class="in" rows="3" placeholder="?sort=&#10;/tagged/&#10;/\/page\/\d+/">{{ old('exclude', implode("\n", $o['exclude'])) }}</textarea></div>
                <div class="hint">Plain text matches anywhere in the address. Wrap a line in slashes for a regex, e.g. <span class="mono">/\/page\/\d+/</span>. The home page is always crawled.</div>
            </div>

            <div>
                <div class="navlabel" style="color:var(--muted);padding:0;margin-bottom:8px">Schedule</div>
                <div class="field"><label for="cs-sched">Crawl automatically</label>
                    <select id="cs-sched" name="schedule" class="in">
                        @foreach (\App\Modules\Crawler\Services\CrawlOptions::SCHEDULES as $k => $label)<option value="{{ $k }}" @selected(old('schedule', $o['schedule']) === $k)>{{ $label }}</option>@endforeach
                    </select></div>
                <div class="hint">A scheduled crawl starts when the last crawl is a week or a month old. Compare it with the one before from the Crawl Explorer.</div>
            </div>

            <div>
                <div class="navlabel" style="color:var(--muted);padding:0;margin-bottom:8px">Custom search and extraction</div>
                <div class="hint" style="margin:0 0 10px">Look for text on every page, or pull out a value (price, author, SKU, a tracking code). Results show in the Explorer's "Custom search" view. Up to {{ \App\Modules\Crawler\Services\CrawlOptions::MAX_RULES }} rules.</div>
                @for ($i = 0; $i < \App\Modules\Crawler\Services\CrawlOptions::MAX_RULES; $i++)
                    @php $r = $rules[$i] ?? []; @endphp
                    <div style="display:grid;grid-template-columns:110px 130px 1fr 90px;gap:6px;margin-bottom:6px">
                        <label class="sr" for="r{{ $i }}n">Rule {{ $i + 1 }} name</label>
                        <input id="r{{ $i }}n" name="rules[{{ $i }}][name]" class="in" placeholder="Name" value="{{ $r['name'] ?? '' }}" style="min-height:36px">
                        <label class="sr" for="r{{ $i }}t">Rule {{ $i + 1 }} type</label>
                        <select id="r{{ $i }}t" name="rules[{{ $i }}][type]" class="in" style="min-height:36px">
                            @foreach (\App\Modules\Crawler\Services\CrawlOptions::RULE_TYPES as $k => $label)<option value="{{ $k }}" @selected(($r['type'] ?? 'contains') === $k)>{{ $label }}</option>@endforeach
                        </select>
                        <label class="sr" for="r{{ $i }}v">Rule {{ $i + 1 }} value</label>
                        <input id="r{{ $i }}v" name="rules[{{ $i }}][value]" class="in mono" placeholder="{{ $i === 0 ? 'e.g. .product-price' : '' }}" value="{{ $r['value'] ?? '' }}" style="min-height:36px;font-size:12.5px">
                        <label class="sr" for="r{{ $i }}o">Rule {{ $i + 1 }} result</label>
                        <select id="r{{ $i }}o" name="rules[{{ $i }}][output]" class="in" style="min-height:36px">
                            <option value="text" @selected(($r['output'] ?? 'text') === 'text')>Text</option>
                            <option value="count" @selected(($r['output'] ?? '') === 'count')>Count</option>
                        </select>
                    </div>
                @endfor
                <div class="hint">CSS selector: <span class="mono">.price</span>, <span class="mono">meta[name=author]::attr(content)</span>. XPath: <span class="mono">//span[@itemprop="sku"]</span>. Regex: <span class="mono">/UA-\d+-\d+/</span>. "Page source contains" counts how often the text appears.</div>
            </div>
        </div>
        <div style="display:flex;gap:10px;justify-content:flex-end;padding:14px 22px;border-top:1px solid var(--line)">
            <button class="btn2" type="submit">Save</button>
            <button class="btn" type="submit" name="recrawl" value="1">Save and crawl now</button>
        </div>
    </form>
</dialog>
@if ($openNow)<script>document.getElementById('crawl-settings').showModal()</script>@endif
@endif
