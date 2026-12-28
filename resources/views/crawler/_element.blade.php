@use('App\Support\Ui')
@use('Illuminate\Support\Str')
{{-- One element view of the crawl: its filters, search and table. --}}
@php
    $cols = $element['columns'];
    $counts = $element['counts'];
    $explain = [
        'codes' => 'Every address the crawler opened and the status code it got back.',
        'titles' => 'Page titles: Google shows about '.\App\Modules\Crawler\Services\ElementViews::TITLE_MAX.' characters. Each page should have its own (pages that point to another page with a canonical tag are not counted as duplicates).',
        'descriptions' => 'Meta descriptions: Google shows about '.\App\Modules\Crawler\Services\ElementViews::DESC_MAX.' characters. Missing ones are written by Google from the page.',
        'headings' => 'One H1 per page that says what it is about, with H2s for its sections.',
        'images' => 'Every image the crawler found, once each, with how many pages use it. Alt text helps Google and screen readers.',
        'canonicals' => 'Which address each page tells Google is the main copy of it.',
        'links' => 'Every link found on the site, with where it was found and where it goes.',
        'schema' => 'Structured data (schema.org) types found on each page.',
        'custom' => 'Results of your custom search and extraction rules (Crawl settings).',
    ][$view] ?? '';
@endphp
<div class="muted small" style="margin-top:-4px">{{ $explain }}</div>

<div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
    <form method="get" action="{{ route('crawler.explorer', $project) }}" style="flex:1 1 260px;max-width:360px;display:flex">
        <input type="hidden" name="view" value="{{ $view }}">
        @if ($filter !== 'all')<input type="hidden" name="f" value="{{ $filter }}">@endif
        @if (request('crawl'))<input type="hidden" name="crawl" value="{{ request('crawl') }}">@endif
        <label for="q" class="sr">Search</label>
        <input id="q" name="q" value="{{ $search }}" placeholder="Search" class="in" style="min-height:40px">
    </form>
    <a class="chip {{ $filter === 'all' ? 'on' : '' }}" href="{{ $q(['f' => null, 'page' => null]) }}">All <b>{{ Ui::num($counts['all'] ?? 0) }}</b></a>
    @foreach ($element['filters'] as $key => $label)
        @if (($counts[$key] ?? 0) > 0 || $filter === $key)
            <a class="chip {{ $filter === $key ? 'on' : '' }}" href="{{ $q(['f' => $key, 'page' => null]) }}" aria-pressed="{{ $filter === $key ? 'true' : 'false' }}">{{ $label }} <b>{{ Ui::num($counts[$key] ?? 0) }}</b></a>
        @endif
    @endforeach
</div>

<section class="card" style="padding:0;overflow:hidden">
    <div class="scroll">
    <table class="data">
        <thead><tr>
            <th>{{ $view === 'images' ? 'Image' : ($element['links'] ? 'Link to' : 'Address') }}</th>
            @foreach ($cols as $key => $label)
                <th>
                    @if ($element['links'])
                        {{ $label }}
                    @else
                        @php $nextDir = $sort === $key && $dir === 'asc' ? 'desc' : 'asc'; @endphp
                        <a href="{{ $q(['sort' => $key, 'dir' => $nextDir, 'page' => null]) }}" style="color:inherit;text-decoration:none">{{ $label }}{{ $sort === $key ? ($dir === 'asc' ? ' ↑' : ' ↓') : '' }}</a>
                    @endif
                </th>
            @endforeach
        </tr></thead>
        <tbody>
        @forelse ($rows as $row)
            @if ($element['links'])
                @php $s = $row->status !== null ? (int) $row->status : null; @endphp
                <tr>
                    <td><span class="url" title="{{ $row->to_url }}">{{ $row->internal ? Ui::path($row->to_url) : $row->to_url }}</span></td>
                    <td>@if ($row->page_id)<a class="url" href="{{ route('crawler.explorer', [$project, 'p' => $row->page_id, 'crawl' => request('crawl')]) }}" title="{{ $row->from_url }}">{{ Ui::path($row->from_url) }}</a>@else — @endif</td>
                    <td>{{ Str::limit($row->anchor ?: '—', 60) }}</td>
                    <td>@if ($s !== null)<span class="pill {{ Ui::statusClass($s) }}">{{ $s }}</span>@else <span class="muted xs">not checked</span> @endif</td>
                    <td class="xs">{{ $row->internal ? 'Internal' : 'External' }}{{ $row->nofollow ? ' · nofollow' : '' }}</td>
                </tr>
            @else
                <tr>
                    <td>
                        @if ($view === 'images')
                            <a class="url" href="{{ $row['url'] }}" target="_blank" rel="noopener" title="{{ $row['url'] }}">{{ Str::afterLast(parse_url($row['url'], PHP_URL_PATH) ?: $row['url'], '/') ?: $row['url'] }}</a>
                        @else
                            <a class="url" href="{{ route('crawler.explorer', [$project, 'p' => $row['id'], 'crawl' => request('crawl')]) }}" title="{{ $row['url'] }}">{{ Ui::path($row['url']) }}</a>
                        @endif
                    </td>
                    @foreach ($cols as $key => $label)
                        @php $v = $row['cells'][$key] ?? null; $tone = $row['tones'][$key] ?? null; @endphp
                        <td @if (in_array($key, ['text', 'h1', 'h2', 'alt', 'canonical', 'redirect_to', 'types'], true) || $view === 'custom') style="white-space:normal;min-width:200px;max-width:420px" @endif>
                            @if ($v === null || $v === '')
                                @if ($tone)<span class="pill {{ $tone }}">none</span>@else <span class="muted">—</span> @endif
                            @elseif ($tone)
                                <span class="pill {{ $tone }}">{{ is_numeric($v) ? Ui::num($v) : $v }}</span>
                            @elseif (in_array($key, ['canonical', 'redirect_to', 'example'], true))
                                <span class="url">{{ Ui::path((string) $v) }}</span>
                            @else
                                {{ is_numeric($v) && $key !== 'status' ? Ui::num($v) : Str::limit((string) $v, 200) }}
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endif
        @empty
            <tr><td colspan="{{ count($cols) + 1 }}" class="empty">Nothing matches this filter.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    <div class="pager">
        <span>Showing {{ Ui::num($rows->firstItem() ?? 0) }}–{{ Ui::num($rows->lastItem() ?? 0) }} of {{ Ui::num($rows->total()) }}</span>
        <span style="display:flex;gap:8px;align-items:center">
            @if ($rows->onFirstPage())<span class="off">Previous</span>@else<a href="{{ $rows->previousPageUrl() }}">Previous</a>@endif
            <span>Page {{ $rows->currentPage() }} of {{ max(1, $rows->lastPage()) }}</span>
            @if ($rows->hasMorePages())<a href="{{ $rows->nextPageUrl() }}">Next</a>@else<span class="off">Next</span>@endif
        </span>
    </div>
</section>
