@extends('layouts.app', ['title' => 'Site Structure · '.$project->domain])

@section('content')
@include('partials.project-header', ['section' => 'Site Structure'])

@if (! $structure)
    <section class="card empty">
        <p class="ct">No finished crawl yet</p>
        <div class="small">{{ $running ? 'The first crawl is running. The site structure appears here when it finishes.' : 'Start a crawl with the Re-crawl button and the site structure appears here when it finishes.' }}</div>
    </section>
@else
@php
    $s = $structure;
    $maxDepthCount = max(1, max($s['depths'] ?: [1]));
@endphp

<div class="grid g220">
    <div class="stat"><div class="big">{{ number_format($s['pages']) }}</div><div class="muted xs">pages in {{ number_format($s['folders']) }} {{ \Illuminate\Support\Str::plural('folder', $s['folders']) }}</div></div>
    <div class="stat"><div class="big">{{ $s['max_depth'] }}</div><div class="muted xs">clicks to the deepest page</div></div>
    <div class="stat"><div class="big" style="color:{{ $s['orphans']['count'] ? '#B45309' : '#166534' }}">{{ $s['orphans']['count'] }}</div><div class="muted xs">orphan pages (no links point to them)</div></div>
    <div class="stat"><div class="big" style="color:{{ $s['deep']['count'] ? '#B45309' : '#166534' }}">{{ $s['deep']['count'] }}</div><div class="muted xs">pages {{ \App\Modules\Crawler\Services\SiteStructure::DEEP }}+ clicks deep</div></div>
</div>

<section class="card" style="padding:0;overflow:hidden">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:14px 18px;border-bottom:1px solid var(--line)">
        <div>
            <p class="ct" style="margin:0">Folder tree</p>
            <div class="muted xs">From the crawl finished {{ $crawl->finished_at?->format('j M Y, H:i') }}. Click a branch to open it. Colour shows the worst problem anywhere below it.</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <span class="xs"><span class="legend" style="background:#16A34A"></span>Healthy</span>
            <span class="xs"><span class="legend" style="background:#D97706"></span>Redirects, noindex or issues</span>
            <span class="xs"><span class="legend" style="background:#DC2626"></span>Broken pages</span>
            <label for="st-find" class="sr">Find a path</label>
            <input id="st-find" class="in" style="min-height:34px;width:200px" placeholder="Find a path, e.g. /blog">
            <button class="btn2 btn-sm" type="button" id="st-open">Open all</button>
            <button class="btn2 btn-sm" type="button" id="st-close">Top level</button>
        </div>
    </div>
    <div style="display:grid;grid-template-columns:minmax(0,1fr) 300px">
        <div id="st-canvas" style="overflow:auto;max-height:640px;min-height:360px;background:#FBFCFE;cursor:grab" tabindex="0" aria-label="Site folder tree"></div>
        <aside id="st-panel" style="border-left:1px solid var(--line);padding:16px;font-size:13px" aria-live="polite">
            <p class="ct" style="margin:0 0 6px">Select a branch</p>
            <div class="muted small">Click any folder or page in the tree to see its totals and jump to its pages in the Crawl Explorer.</div>
        </aside>
    </div>
</section>

<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr))">
    <section class="card">
        <p class="ct">Sections of the site</p>
        <div class="muted xs" style="margin-bottom:10px">Top-level folders, largest first.</div>
        <div class="list">
            @forelse (array_slice($s['sections'], 0, 15) as $sec)
                <div>
                    <a class="url" href="{{ route('crawler.explorer', [$project, 'q' => $sec['path']]) }}">{{ $sec['path'] }}</a>
                    <span class="xs" style="display:flex;gap:6px;align-items:center">
                        {{ number_format($sec['pages']) }} {{ \Illuminate\Support\Str::plural('page', $sec['pages']) }}
                        @if ($sec['broken'])<span class="pill crit">{{ $sec['broken'] }} broken</span>@endif
                        @if ($sec['issues'])<span class="pill warn">{{ $sec['issues'] }} issues</span>@endif
                    </span>
                </div>
            @empty
                <div class="muted">Only the home page was crawled.</div>
            @endforelse
        </div>
    </section>

    <section class="card">
        <p class="ct">Pages by click depth</p>
        <div class="muted xs">Clicks from the home page. Pages 4+ clicks deep get crawled and ranked less.</div>
        <div class="vbars">
            @foreach ($s['depths'] as $d => $n)
                <div title="{{ $n }} pages at depth {{ $d }}"><span class="xs muted">{{ $n }}</span><i style="height:{{ max(2, round($n / $maxDepthCount * 90)) }}px;{{ $d >= \App\Modules\Crawler\Services\SiteStructure::DEEP ? 'background:#EA580C' : '' }}"></i><span class="xs">{{ $d }}</span></div>
            @endforeach
        </div>
    </section>

    <section class="card">
        <p class="ct">Orphan pages</p>
        <div class="muted xs" style="margin-bottom:10px">Found only through the sitemap or redirects: no page on the site links to them. Link to each from a related page.</div>
        @if ($s['orphans']['count'])
            <div class="list">
                @foreach ($s['orphans']['examples'] as $o)<div><a class="url" href="{{ $o['url'] }}" target="_blank" rel="noopener">{{ $o['url'] }}</a></div>@endforeach
            </div>
            @if ($s['orphans']['count'] > count($s['orphans']['examples']))<div class="muted xs" style="margin-top:8px">and {{ $s['orphans']['count'] - count($s['orphans']['examples']) }} more</div>@endif
        @else
            <div class="muted small">None. Every page has at least one internal link.</div>
        @endif
    </section>

    <section class="card">
        <p class="ct">Deepest pages</p>
        <div class="muted xs" style="margin-bottom:10px">Bring these closer to the home page with links from category or hub pages.</div>
        @if ($s['deep']['count'])
            <div class="list">
                @foreach (array_slice($s['deep']['examples'], 0, 12) as $d)<div><span class="url">{{ $d['url'] }}</span><span class="xs muted">{{ $d['depth'] }} clicks</span></div>@endforeach
            </div>
        @else
            <div class="muted small">None. Every page is within {{ \App\Modules\Crawler\Services\SiteStructure::DEEP - 1 }} clicks.</div>
        @endif
    </section>
</div>

<script type="application/json" id="st-data">@json($s['tree'])</script>
<script>
(() => {
    const tree = JSON.parse(document.getElementById('st-data').textContent);
    const explorer = @json(route('crawler.explorer', $project));
    const canvas = document.getElementById('st-canvas'), panel = document.getElementById('st-panel');
    const NS = 'http://www.w3.org/2000/svg', COL = 230, ROW = 30, PAD = 24;
    const colour = { ok: '#16A34A', warn: '#D97706', crit: '#DC2626' };
    let selected = null;

    (function prep(n, parent) {
        n.parent = parent; n.open = n.level < 1;
        n.children.forEach(c => prep(c, n));
    })(tree, null);

    const label = n => n.level === 0 ? 'Home' : (n.name.length > 26 ? n.name.slice(0, 25) + '…' : n.name);
    const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

    function layout() {
        let row = 0; const nodes = [];
        (function place(n) {
            nodes.push(n);
            const kids = n.open ? n.children : [];
            if (!kids.length) { n.y = row++ * ROW; }
            else { kids.forEach(place); n.y = (kids[0].y + kids[kids.length - 1].y) / 2; }
            n.x = n.level * COL;
        })(tree);
        return { nodes, rows: row };
    }

    function el(name, attrs, parent) {
        const e = document.createElementNS(NS, name);
        for (const k in attrs) e.setAttribute(k, attrs[k]);
        parent && parent.appendChild(e); return e;
    }

    function draw() {
        const { nodes, rows } = layout();
        const depth = Math.max(...nodes.map(n => n.level));
        const svg = el('svg', { width: (depth + 1) * COL + 160, height: Math.max(rows, 1) * ROW + PAD * 2, role: 'tree' });
        const g = el('g', { transform: `translate(${PAD},${PAD})` }, svg);
        nodes.forEach(n => {
            if (!n.parent) return;
            const p = n.parent, mx = (p.x + n.x) / 2;
            el('path', { d: `M${p.x},${p.y} C${mx},${p.y} ${mx},${n.y} ${n.x},${n.y}`, fill: 'none', stroke: '#CBD5E1', 'stroke-width': 1.4 }, g);
        });
        nodes.forEach(n => {
            const a = el('g', { transform: `translate(${n.x},${n.y})`, tabindex: 0, role: 'treeitem', style: 'cursor:pointer',
                'aria-label': `${n.path}, ${n.pages} pages` + (n.children.length ? (n.open ? ', open' : ', closed') : '') }, g);
            const r = 4 + Math.min(8, Math.log10(n.pages + 1) * 3.2);
            el('circle', { r, fill: n.more ? '#94A3B8' : colour[n.health], stroke: n === selected ? '#0F172A' : '#fff', 'stroke-width': n === selected ? 2.5 : 1.5 }, a);
            const t = el('text', { x: r + 7, y: 4, 'font-size': 12.5, 'font-family': 'Inter,system-ui,sans-serif', fill: '#0F172A', 'font-weight': n.level === 0 ? 700 : 500 }, a);
            t.textContent = label(n);
            const c = el('tspan', { fill: '#64748B', 'font-weight': 400 }, t); c.textContent = '  ' + n.pages;
            if (n.children.length && !n.open) { const m = el('tspan', { fill: '#4F46E5', 'font-weight': 700 }, t); m.textContent = '  ▸ ' + n.children.length; }
            const act = () => { if (n.children.length) n.open = !n.open; selected = n; draw(); show(n); };
            a.addEventListener('click', act);
            a.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); act(); } });
        });
        canvas.replaceChildren(svg);
    }

    function show(n) {
        const row = (k, v, cls) => `<div class="kv"><span>${k}</span><span${cls ? ` class="pill ${cls}"` : ''}>${v}</span></div>`;
        const p = n.page;
        panel.innerHTML = `<p class="ct" style="margin:0 0 4px;overflow-wrap:anywhere">${esc(n.level === 0 ? 'Home' : n.more ? n.name : n.path)}</p>
            <div class="muted xs" style="margin-bottom:10px">${n.more ? 'Smaller branches folded together.' : (n.children.length ? 'Folder' + (p ? ' with its own page' : '') : 'Page')}</div>
            ${row('Pages', n.pages)}${row('Broken (4xx/5xx)', n.broken, n.broken ? 'crit' : '')}${row('Redirects', n.redirects, n.redirects ? 'warn' : '')}
            ${row('Not indexable', n.noindex, n.noindex ? 'warn' : '')}${row('Issues (critical + warning)', n.issues, n.issues ? 'warn' : '')}
            ${p ? row('Status', p.status ?? '–') + row('Click depth', p.depth ?? '–') + row('Internal links in', p.inlinks) + (p.score !== null ? row('SEO score', p.score) : '') : ''}
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
              ${n.more ? '' : `<a class="btn btn-sm" href="${explorer}?q=${encodeURIComponent(n.level === 0 ? '/' : n.path)}">Open in Explorer</a>`}
              ${p ? `<a class="btn2 btn-sm" href="${esc(p.url)}" target="_blank" rel="noopener">Visit page</a>` : ''}
            </div>`;
    }

    const setAll = (n, open, max) => { n.open = open && n.level < max; n.children.forEach(c => setAll(c, open, max)); };
    document.getElementById('st-open').onclick = () => { setAll(tree, true, 4); draw(); };
    document.getElementById('st-close').onclick = () => { setAll(tree, false, 0); tree.open = true; draw(); };
    document.getElementById('st-find').addEventListener('change', e => {
        const q = e.target.value.trim().toLowerCase(); if (!q) return;
        let hit = null;
        (function find(n) { if (!hit && !n.more && n.path.toLowerCase().includes(q)) hit = n; if (!hit) n.children.forEach(find); })(tree);
        if (!hit) { panel.innerHTML = `<p class="ct">No match</p><div class="muted small">Nothing in the tree contains “${esc(q)}”.</div>`; return; }
        for (let p = hit.parent; p; p = p.parent) p.open = true;
        selected = hit; draw(); show(hit);
        canvas.scrollTo({ top: Math.max(0, hit.y - 200), left: Math.max(0, hit.x - 200), behavior: 'smooth' });
    });

    // Drag to pan the canvas.
    let drag = null;
    canvas.addEventListener('mousedown', e => { if (e.target.closest('g[role=treeitem]')) return; drag = { x: e.clientX, y: e.clientY, l: canvas.scrollLeft, t: canvas.scrollTop }; canvas.style.cursor = 'grabbing'; });
    window.addEventListener('mousemove', e => { if (drag) { canvas.scrollLeft = drag.l - (e.clientX - drag.x); canvas.scrollTop = drag.t - (e.clientY - drag.y); } });
    window.addEventListener('mouseup', () => { drag = null; canvas.style.cursor = 'grab'; });

    selected = tree; draw(); show(tree);
})();
</script>
@endif
@endsection
