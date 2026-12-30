/* SEO plan step 5: the interactive keywords sitemap. No build step, no libraries. */
(function () {
    'use strict';
    const root = document.getElementById('sm');
    if (!root) return;
    const data = JSON.parse(document.getElementById('sm-data').textContent);
    const canEdit = root.dataset.open === '1';
    const $ = (id) => document.getElementById(id);
    const stage = $('sm-stage'), panel = $('sm-panel'), veil = $('sm-veil'), toast = $('sm-toast');
    const live = new Map(data.pages.map((p) => [p.path, p.title]));
    const state = { rows: data.rows, view: 'map', filter: null, q: '', sort: 'volume', open: null, busy: false };
    try { if (localStorage.getItem('sm-view') === 'board') state.view = 'board'; } catch (e) { /* private window */ }
    let drag = null, back = null, toastTimer;

    // ── Helpers ────────────────────────────────────────────────────────
    /** Build an element; text always goes in as text, so keywords and titles cannot inject HTML. */
    function h(tag, props, ...kids) {
        const el = document.createElement(tag);
        for (const [k, v] of Object.entries(props || {})) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'on') for (const [ev, fn] of Object.entries(v)) el.addEventListener(ev, fn);
            else if (k === 'class') el.className = v;
            else el.setAttribute(k, v === true ? '' : v);
        }
        el.append(...kids.flat().filter((x) => x !== null && x !== undefined && x !== false));
        return el;
    }
    const num = (n) => (n === null || n === undefined ? '—' : Number(n).toLocaleString('en-GB'));
    const many = (n, word) => `${num(n)} ${word}${n === 1 ? '' : 's'}`;
    const googleName = { category: 'shop categories', product: 'product pages', article: 'blogs and guides', home: 'home pages', forum: 'forums', video: 'videos' };

    /** Clusters that share an address are one page. Left-out clusters each stay on their own. */
    function pages() {
        const map = new Map();
        for (const r of state.rows) {
            const key = r.action === 'skip' ? 'skip:' + r.cluster : 'page:' + r.path;
            if (!map.has(key)) map.set(key, { key, path: r.path, type: r.type, exists: r.exists, title: r.title, rows: [] });
            map.get(key).rows.push(r);
        }
        return [...map.values()].map((p) => {
            const kws = p.rows.flatMap((r) => r.keywords);
            const ranked = kws.filter((k) => k.position && k.ranking === p.path).map((k) => k.position);
            const has = (a) => p.rows.some((r) => r.action === a);
            return Object.assign(p, {
                action: has('skip') ? 'skip' : has('keep') ? 'keep' : has('improve') ? 'improve' : 'build',
                name: p.rows[0].cluster, kws, edited: p.rows.some((r) => r.edited),
                volume: p.rows.reduce((s, r) => s + r.volume, 0), position: ranked.length ? Math.min(...ranked) : null,
            });
        });
    }
    const matches = (p) => (!state.filter || p.action === state.filter)
        && (!state.q || p.path.toLowerCase().includes(state.q) || p.kws.some((k) => k.keyword.toLowerCase().includes(state.q)) || p.rows.some((r) => r.cluster.toLowerCase().includes(state.q)));
    const sorters = {
        volume: (a, b) => b.volume - a.volume,
        position: (a, b) => (a.position || 999) - (b.position || 999) || b.volume - a.volume,
        name: (a, b) => a.name.localeCompare(b.name),
    };

    // ── Saving ─────────────────────────────────────────────────────────
    const was = (r) => (r.edited ? { cluster: r.cluster, action: r.action, path: r.path } : { cluster: r.cluster, reset: true });

    async function save(changes, message, undoable = true) {
        if (!canEdit || state.busy || !changes.length) return false;
        const names = new Set(changes.map((c) => c.cluster));
        const undo = state.rows.filter((r) => names.has(r.cluster)).map(was);
        state.busy = true;
        root.setAttribute('aria-busy', 'true');
        try {
            const res = await fetch(root.dataset.url, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                body: JSON.stringify({ changes }),
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok) {
                const first = body.errors ? Object.values(body.errors)[0][0] : null;
                throw new Error(first || (res.status === 419 || res.status === 401 ? 'You have been signed out. Reload the page and sign in.' : body.message) || 'That did not save. Try again.');
            }
            state.rows = body.rows;
            say(message, undoable ? () => save(undo, 'Undone.', false) : null);
            return true;
        } catch (e) {
            say(e instanceof TypeError ? 'No connection, so that did not save. Try again.' : e.message, null, true);
            return false;
        } finally {
            state.busy = false;
            root.removeAttribute('aria-busy');
            render();
        }
    }
    function say(text, undo, bad) {
        clearTimeout(toastTimer);
        toast.replaceChildren(h('span', {}, text), undo ? h('button', { type: 'button', on: { click: undo } }, 'Undo') : '');
        toast.classList.toggle('bad', !!bad);
        toast.hidden = false;
        toastTimer = setTimeout(() => { toast.hidden = true; }, bad ? 9000 : 6000);
    }
    const setAction = (p, action) => {
        if (action === p.action) return;
        if (action !== 'skip' && action !== 'build' && !p.exists) { // "Improve" needs a page that is there
            openPanel(p.key, true);
            say('This page does not exist yet. Pick one of your live pages to improve instead.', null, true);
            return;
        }
        if (action === 'build' && p.exists) {
            const r = p.rows[0];
            return save(p.rows.map((x) => ({ cluster: x.cluster, action, path: r.new_path })), `New page planned: ${r.new_path}`);
        }
        return save(p.rows.map((x) => ({ cluster: x.cluster, action, path: x.path })), action === 'skip' ? `“${p.name}” is left out.` : `“${p.name}” is now ${data.actions[action]}.`);
    };
    const restore = (p) => save(p.rows.map((r) => ({ cluster: r.cluster, action: 'improve', path: r.path })), `“${p.name}” is back on the sitemap.`);
    const merge = (from, to) => save(from.rows.map((r) => ({ cluster: r.cluster, action: to.action, path: to.path })), `“${from.name}” now shares ${to.path}.`);

    // ── Drawing ────────────────────────────────────────────────────────
    function card(p) {
        const el = h('button', {
            type: 'button', class: `sm-card a-${p.action}${p.edited ? ' edited' : ''}`, draggable: canEdit ? 'true' : null, 'data-key': p.key, 'aria-haspopup': 'dialog',
            on: {
                click: () => openPanel(p.key),
                dragstart: (e) => { drag = p; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', p.name); el.classList.add('dragging'); root.classList.add('is-dragging'); },
                dragend: () => { drag = null; el.classList.remove('dragging'); root.classList.remove('is-dragging'); document.querySelectorAll('.over').forEach((x) => x.classList.remove('over')); },
            },
        },
        h('span', { class: 'sm-top' }, h('span', { class: 'sm-name' }, p.name), h('span', { class: 'sm-tag' }, data.actions[p.action])),
        p.action === 'skip' ? h('span', { class: 'sm-why' }, p.rows[0].edited ? 'Left out by your team.' : p.rows[0].reason) : h('span', { class: 'sm-path' }, p.path),
        h('span', { class: 'sm-meta' },
            h('span', {}, h('b', {}, num(p.volume)), ' searches'),
            p.position ? h('span', {}, 'Ranks ', h('b', {}, '#' + p.position)) : null,
            p.kws.length > 1 ? h('span', {}, many(p.kws.length, 'keyword')) : null,
            p.rows.length > 1 ? h('span', { class: 'sm-merged' }, many(p.rows.length, 'cluster')) : null));
        if (canEdit && p.action !== 'skip') dropZone(el, () => drag && drag.key !== p.key, () => merge(drag, p), true);
        return el;
    }
    function dropZone(el, ok, act, inner) {
        el.addEventListener('dragover', (e) => { if (ok()) { e.preventDefault(); if (inner) e.stopPropagation(); el.classList.add('over'); } });
        el.addEventListener('dragleave', (e) => { if (!el.contains(e.relatedTarget)) el.classList.remove('over'); });
        el.addEventListener('drop', (e) => { if (!ok()) return; e.preventDefault(); if (inner) e.stopPropagation(); el.classList.remove('over'); act(); });
        return el;
    }

    function tiles(all) {
        const box = root.querySelector('.sm-tiles');
        const text = { build: 'new pages to write', improve: 'pages to work on', keep: 'pages doing well', skip: 'clusters left out' };
        box.replaceChildren(...Object.keys(data.actions).map((a) => {
            const mine = all.filter((p) => p.action === a);
            return h('button', { type: 'button', class: `sm-tile a-${a}`, 'aria-pressed': String(state.filter === a), on: { click: () => { state.filter = state.filter === a ? null : a; render(); } } },
                h('span', { class: 'sm-tile-l' }, data.actions[a]), h('span', { class: 'big' }, num(mine.length)),
                h('span', { class: 'muted xs' }, text[a]), h('span', { class: 'muted xs' }, num(mine.reduce((s, p) => s + p.volume, 0)) + ' searches/mo'));
        }));
    }

    function drawMap(list) {
        const used = list.filter((p) => p.action !== 'skip'), out = list.filter((p) => p.action === 'skip');
        const lanes = Object.entries(data.types).map(([type, label]) => [type, label, used.filter((p) => p.type === type)]).filter(([, , ps]) => ps.length);
        const tree = h('div', { class: 'sm-tree' },
            h('div', { class: 'sm-root' }, h('span', {}, root.dataset.domain), h('small', {}, many(used.length, 'page'))),
            h('div', { class: 'sm-lanes' }, lanes.map(([type, label, ps]) => h('section', { class: 'sm-lane', 'aria-label': label },
                h('h3', {}, label, h('span', {}, num(ps.length))),
                h('div', { class: 'sm-list' }, ps.map(card))))));
        if (canEdit) dropZone(tree, () => drag && drag.action === 'skip', () => restore(drag));
        const tray = h('details', { class: 'sm-tray', open: state.trayOpen || state.filter === 'skip' || (state.q && out.length) ? true : null },
            h('summary', {}, h('strong', {}, `Left out (${num(out.length)})`), h('span', { class: 'muted small' }, canEdit ? ' Searches that do not fit the site. Drop a card here to leave it out, or drag one up to bring it back.' : ' Searches that do not fit the site.')),
            h('div', { class: 'sm-list' }, out.length ? out.map(card) : h('div', { class: 'muted small' }, 'Nothing left out.')));
        tray.addEventListener('toggle', () => { state.trayOpen = tray.open; });
        if (canEdit) dropZone(tray, () => drag && drag.action !== 'skip', () => setAction(drag, 'skip'));
        return [used.length ? tree : h('div', { class: 'card empty' }, state.filter === 'skip' ? 'These clusters are not on the sitemap.' : 'No pages match.'), tray];
    }
    function drawBoard(list) {
        return [h('div', { class: 'sm-board' }, Object.entries(data.actions).filter(([a]) => !state.filter || state.filter === a).map(([a, label]) => {
            const ps = list.filter((p) => p.action === a);
            const col = h('section', { class: `sm-col a-${a}`, 'aria-label': label }, h('h3', {}, label, h('span', {}, num(ps.length))),
                h('div', { class: 'sm-list' }, ps.length ? ps.map(card) : h('div', { class: 'muted small' }, 'Nothing here.')));
            if (canEdit) dropZone(col, () => drag && drag.action !== a, () => (drag.action === 'skip' && a !== 'build' && drag.exists ? save(drag.rows.map((r) => ({ cluster: r.cluster, action: a, path: r.path })), `“${drag.name}” is now ${label}.`) : setAction(drag, a)));
            return col;
        }))];
    }

    function render() {
        const all = pages().sort(sorters[state.sort]), list = all.filter(matches);
        const scroll = [...stage.querySelectorAll('.sm-list')].map((x) => x.scrollTop);
        tiles(all);
        root.classList.toggle('filtered', !!state.filter);
        stage.replaceChildren(...(state.view === 'map' ? drawMap(list) : drawBoard(list)));
        [...stage.querySelectorAll('.sm-list')].forEach((x, i) => { x.scrollTop = scroll[i] || 0; });
        root.querySelectorAll('[data-view]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.view === state.view)));
        $('sm-count').textContent = list.length === all.length ? '' : `Showing ${num(list.length)} of ${num(all.length)}`;
        const reset = $('sm-reset');
        if (reset) reset.hidden = !state.rows.some((r) => r.edited);
        if (state.open) drawPanel(all);
    }

    // ── Side panel ─────────────────────────────────────────────────────
    function openPanel(key, focusPath) {
        if (!state.open) back = document.activeElement && document.activeElement.dataset ? document.activeElement.dataset.key : null;
        const p = pages().find((x) => x.key === key);
        state.open = p.rows[0].cluster; // follow the cluster: its page may change while the panel is open
        panel.hidden = veil.hidden = false;
        drawPanel();
        (focusPath ? panel.querySelector('#sm-path') : panel.querySelector('.sm-x')).focus();
    }
    function closePanel() {
        state.open = null;
        panel.hidden = veil.hidden = true;
        const el = back && stage.querySelector(`[data-key="${CSS.escape(back)}"]`);
        if (el) el.focus();
    }
    function drawPanel(all) {
        const p = (all || pages()).find((x) => x.rows.some((r) => r.cluster === state.open));
        if (!p) return closePanel();
        const held = panel.contains(document.activeElement) ? document.activeElement.dataset.f : null;
        const head = p.rows.find((r) => r.cluster === state.open);
        const form = canEdit ? h('form', { class: 'sm-form', on: { submit: (e) => {
            e.preventDefault();
            const path = e.target.elements.path.value.trim().replace(/^https?:\/\/(www\.)?/i, (m) => m.toLowerCase());
            if (path && path !== p.path) save(p.rows.map((r) => ({ cluster: r.cluster, action: p.action === 'skip' ? 'improve' : p.action, path })), `“${p.name}” now goes to ${path.replace(/^https?:\/\/[^/]+/, '') || '/'}.`);
        } } },
        h('label', { for: 'sm-path' }, 'Page address'),
        h('div', { class: 'sm-row' }, h('input', { id: 'sm-path', name: 'path', class: 'in mono', list: 'sm-pages', value: p.path, autocomplete: 'off', spellcheck: 'false', 'data-f': 'path' }), h('button', { class: 'btn btn-sm', type: 'submit', 'data-f': 'save' }, 'Save')),
        h('div', { class: 'hint' }, 'Type to pick a live or planned page, or enter a new address. Clusters with the same address share one page.')) : null;

        panel.replaceChildren(
            h('header', {}, h('div', {}, h('div', { class: 'sn' }, p.action === 'skip' ? 'LEFT OUT' : p.exists ? 'LIVE PAGE' : 'NEW PAGE'), h('h2', { id: 'sm-title' }, p.name)),
                h('button', { type: 'button', class: 'sm-x', 'aria-label': 'Close', 'data-f': 'x', on: { click: closePanel } }, '×')),
            h('div', { class: 'sm-body' },
                p.action !== 'skip' ? h('div', { class: 'sm-now' }, h('div', { class: 'mono' }, p.path), p.title ? h('div', { class: 'muted small' }, p.title) : null,
                    p.exists ? h('a', { class: 'small', href: 'https://' + root.dataset.domain + encodeURI(p.path), target: '_blank', rel: 'noopener' }, 'Open the page') : null) : null,
                canEdit ? h('div', { class: 'sm-acts', role: 'group', 'aria-label': 'What to do with this page' }, Object.entries(data.actions).map(([a, label]) =>
                    h('button', { type: 'button', class: 'a-' + a, 'aria-pressed': String(p.action === a), 'data-f': 'act-' + a, on: { click: () => (p.action === 'skip' && a !== 'skip' && p.exists ? restore(p) : setAction(p, a)) } }, a === 'skip' ? 'Leave out' : label))) : null,
                h('div', { class: 'box' }, h('strong', {}, head.edited ? 'Changed by your team. ' : 'Why: '), head.edited ? 'Our suggestion was: ' + head.reason : head.reason,
                    head.edited && canEdit ? h('div', { style: 'margin-top:8px' }, h('button', { type: 'button', class: 'linkbtn', 'data-f': 'reset', on: { click: () => save([{ cluster: head.cluster, reset: true }], 'Back to the suggestion.') } }, 'Use the suggestion')) : null),
                h('div', { class: 'sm-stats' },
                    h('div', {}, h('b', {}, num(p.volume)), h('span', {}, 'searches/mo')),
                    h('div', {}, h('b', {}, p.position ? '#' + p.position : '—'), h('span', {}, 'this page ranks')),
                    h('div', {}, h('b', {}, num(head.difficulty)), h('span', {}, 'difficulty'))),
                head.google ? h('div', { class: 'small muted' }, `Google mostly ranks ${googleName[head.google] || 'other pages'} for “${head.keywords[0].keyword}”.`) : null,
                form,
                ...p.rows.map((r) => h('section', { class: 'sm-kws' },
                    h('div', { class: 'sm-kh' }, h('strong', {}, p.rows.length > 1 ? r.cluster : many(r.keywords.length, 'keyword')),
                        p.rows.length > 1 && canEdit ? h('button', { type: 'button', class: 'linkbtn small', 'data-f': 'split-' + r.cluster, on: { click: () => save([{ cluster: r.cluster, action: 'build', path: r.new_path === p.path ? r.new_path + '-2' : r.new_path }], `“${r.cluster}” has its own page again.`) } }, 'Split off') : null),
                    h('ul', {}, r.keywords.map((k, i) => h('li', {}, h('span', { class: i === 0 ? 'sm-main' : null }, k.keyword), h('span', { class: 'muted xs' }, num(k.volume)),
                        h('span', { class: 'xs' + (k.ranking && k.ranking !== p.path ? ' muted' : ''), title: k.ranking || 'Not in the top 100' }, k.position ? '#' + k.position : '—'))))))));
        if (held) { const el = [...panel.querySelectorAll('[data-f]')].find((x) => x.dataset.f === held) || panel.querySelector('.sm-x'); el.focus(); }
    }

    // ── Export ─────────────────────────────────────────────────────────
    $('sm-export').addEventListener('click', () => {
        const cell = (v) => { let s = String(v ?? ''); if (/^[=+\-@\t]/.test(s)) s = "'" + s; return '"' + s.replace(/"/g, '""') + '"'; };
        const lines = [['Action', 'Page', 'Status', 'Section', 'Main keyword', 'Searches a month', 'Position', 'Supporting keywords']];
        for (const p of pages().sort(sorters.volume)) lines.push([data.actions[p.action], p.action === 'skip' ? '' : p.path, p.action === 'skip' ? '' : p.exists ? 'Live' : 'New', p.action === 'skip' ? '' : data.types[p.type], p.name, p.volume, p.position || '', p.kws.map((k) => k.keyword).filter((k) => k !== p.name).join(', ')]);
        const url = URL.createObjectURL(new Blob(['\ufeff' + lines.map((l) => l.map(cell).join(',')).join('\r\n')], { type: 'text/csv' }));
        h('a', { href: url, download: root.dataset.domain + '-keywords-sitemap.csv' }).click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    });

    // ── Wiring ─────────────────────────────────────────────────────────
    root.querySelectorAll('[data-view]').forEach((b) => b.addEventListener('click', () => {
        state.view = b.dataset.view;
        try { localStorage.setItem('sm-view', state.view); } catch (e) { /* private window */ }
        render();
    }));
    $('sm-q').addEventListener('input', (e) => { state.q = e.target.value.trim().toLowerCase(); render(); });
    $('sm-sort').addEventListener('change', (e) => { state.sort = e.target.value; render(); });
    veil.addEventListener('click', closePanel);
    document.addEventListener('keydown', (e) => {
        if (!state.open) return;
        if (e.key === 'Escape') return closePanel();
        if (e.key === 'Tab') { // keep focus inside the open panel
            const f = [...panel.querySelectorAll('button,a[href],input')], a = document.activeElement;
            if (e.shiftKey && a === f[0]) { e.preventDefault(); f[f.length - 1].focus(); } else if (!e.shiftKey && a === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
        }
    });
    $('sm-pages').append(...[...live].map(([path, title]) => h('option', { value: path }, title)));
    render();
})();
