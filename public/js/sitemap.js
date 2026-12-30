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
    const state = { rows: data.rows, checks: data.checks, problems: data.problems, checking: null, show: null, view: 'map', filter: null, q: '', sort: 'volume', open: null, busy: false };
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
    const matches = (p) => (!state.filter || p.action === state.filter) && (!state.show || checkOf(p).state === state.show)
        && (!state.q || p.path.toLowerCase().includes(state.q) || p.kws.some((k) => k.keyword.toLowerCase().includes(state.q)) || p.rows.some((r) => r.cluster.toLowerCase().includes(state.q)));
    const sorters = {
        volume: (a, b) => b.volume - a.volume,
        position: (a, b) => (a.position || 999) - (b.position || 999) || b.volume - a.volume,
        name: (a, b) => a.name.localeCompare(b.name),
    };

    // ── Live check ─────────────────────────────────────────────────────
    const checkText = { ok: 'Live and ready', fix: 'Needs a fix', missing: 'Not live yet', unknown: 'No answer', none: 'Not checked' };
    /** What the last check found for a page. It counts only for the keyword it was made for. */
    function checkOf(p) {
        if (p.action === 'skip') return { state: 'skip' };
        const c = state.checks[p.path];
        return c && c.keyword === p.rows[0].keywords[0].keyword ? c : { state: 'none' };
    }
    const when = (iso) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

    async function post(url, body) {
        const res = await fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
            body: JSON.stringify(body),
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok) {
            const first = json.errors ? Object.values(json.errors)[0][0] : null;
            throw new Error(first || (res.status === 419 || res.status === 401 ? 'You have been signed out. Reload the page and sign in.' : json.message) || 'That did not work. Try again.');
        }
        return json;
    }
    const take = (body) => { state.rows = body.rows; state.checks = body.checks; state.problems = body.problems; };

    async function runCheck(paths, full) {
        if (state.checking || !paths.length) return;
        state.checking = { done: 0, total: paths.length, stop: false };
        render();
        try {
            const key = (p) => p.path + '\n' + p.rows[0].keywords[0].keyword, tried = new Set();
            const note = (list) => pages().forEach((p) => { if (list.includes(p.path)) tried.add(key(p)); });
            for (let queue = paths.slice(); queue.length && !state.checking.stop;) {
                const some = queue.splice(0, data.batch);
                note(some);
                take(await post(root.dataset.check, { paths: some }));
                state.checking.done += some.length;
                if (!queue.length && full) { // a page found live can move a cluster to it: check what that changed
                    queue = pages().filter((p) => checkOf(p).state === 'none' && !tried.has(key(p))).map((p) => p.path);
                    state.checking.total += queue.length;
                }
                render();
            }
        } catch (e) {
            say(e instanceof TypeError ? 'No connection. The pages checked so far are saved.' : e.message, null, true);
        } finally {
            state.checking = null;
            render();
        }
    }
    function drawCheck(all) {
        const box = $('sm-check'), used = all.filter((p) => p.action !== 'skip'), run = state.checking;
        const n = { ok: 0, fix: 0, missing: 0, unknown: 0, none: 0 };
        used.forEach((p) => { n[checkOf(p).state] += 1; });
        const last = used.map(checkOf).map((c) => c.at).filter(Boolean).sort().pop();
        const some = used.length > n.none, bad = state.problems.length;
        let tone = '', title = 'Check the pages on your live site', text = 'We open each page and look at whether it is there, whether Google may list it, and whether its title and text mention the main keyword.';
        if (run) {
            title = `Checking ${num(Math.min(run.done + 1, run.total))} of ${num(run.total)} pages…`;
            text = 'You can keep working. Results appear on the cards as they come in.';
        } else if (!used.length) {
            tone = 'bad'; title = 'The sitemap has no pages yet'; text = 'Bring some clusters back from Left out.';
        } else if (bad) {
            tone = 'bad'; title = bad === 1 ? 'One page stops this step from being approved' : `${num(bad)} pages stop this step from being approved`; text = null;
        } else if (some && !n.none && !n.unknown) {
            tone = 'ok'; title = data.approved ? 'The approved sitemap matches your live site' : 'Step 5 is ready to approve';
            text = [n.fix ? `${many(n.fix, 'page')} can be improved` : null, n.missing ? `${many(n.missing, 'new page')} still to write` : null].filter(Boolean).join(' and ');
            text = text ? text + (data.approved ? '.' : '. That is work for later: it does not stop you approving.') : 'Every page is live and ready for its main keyword.';
        } else if (some) {
            title = 'Not every page is checked yet'; text = 'Check the rest to be sure about the whole sitemap.';
        }
        const paths = (ps) => ps.map((p) => p.path);
        const rest = used.filter((p) => ['none', 'unknown'].includes(checkOf(p).state));
        const again = used.filter((p) => ['fix', 'missing', 'unknown', 'none'].includes(checkOf(p).state));
        const held = box.contains(document.activeElement) ? document.activeElement.dataset.f : null;
        const btn = (cls, f, label, ps) => h('button', { type: 'button', class: cls, 'data-f': f, on: { click: () => runCheck(paths(ps), true) } }, label);
        box.className = `card sm-check ${tone}`;
        box.replaceChildren(
            h('div', { class: 'sm-check-h' },
                h('div', { role: 'status' }, h('p', { class: 'ct', id: 'sm-check-t' }, title), text ? h('div', { class: 'muted small' }, text) : null,
                    bad && !run ? h('ul', { class: 'sm-probs' }, state.problems.slice(0, 5).map((t) => h('li', {}, t)), bad > 5 ? h('li', {}, `and ${num(bad - 5)} more`) : null) : null),
                root.dataset.check && used.length ? h('div', { class: 'sm-check-b' },
                    run ? h('button', { type: 'button', class: 'btn2 btn-sm', 'data-f': 'stop', on: { click: () => { run.stop = true; } } }, 'Stop')
                        : [some && rest.length && rest.length < used.length ? btn('btn btn-sm', 'rest', `Check the other ${num(rest.length)}`, rest)
                            : some && again.length && again.length < used.length ? btn('btn btn-sm', 'again', `Recheck ${num(again.length)} not ready`, again) : null,
                        btn(some && again.length && again.length < used.length ? 'btn2 btn-sm' : 'btn btn-sm', 'all', some ? 'Recheck all' : 'Check live pages', used)]) : null),
            run ? h('progress', { max: run.total, value: run.done, 'aria-label': 'Pages checked' }) : '',
            some ? h('div', { class: 'sm-chips', role: 'group', 'aria-label': 'Show pages by check result' },
                Object.keys(checkText).filter((s) => n[s]).map((s) => h('button', { type: 'button', class: 'sm-chip c-' + s, 'data-f': 'chip-' + s, 'aria-pressed': String(state.show === s), on: { click: () => { state.show = state.show === s ? null : s; render(); } } }, h('b', {}, num(n[s])), ' ' + checkText[s])),
                last ? h('span', { class: 'muted xs' }, 'Last check ' + when(last)) : null) : '');
        if (held) { const el = [...box.querySelectorAll('[data-f]')].find((x) => x.dataset.f === held) || box.querySelector('button'); if (el) el.focus(); }
    }
    function checkBox(p) {
        const c = checkOf(p);
        if (p.action === 'skip' || (c.state === 'none' && !root.dataset.check)) return null;
        const lines = { ok: ['The page is live, Google may list it, and it mentions the main keyword.'], missing: [p.action === 'build' ? 'This page does not exist yet. Write it at this address, then check again.' : 'There is no page at this address any more.'], none: ['Not checked yet, or the main keyword changed since.'] }[c.state] || c.problems;
        if (c.state === 'ok' && p.action === 'keep') lines[0] = 'The page is live and Google may list it.';
        return h('div', { class: 'sm-live c-' + c.state },
            h('div', { class: 'sm-kh' }, h('strong', {}, checkText[c.state]), root.dataset.check ? h('button', { type: 'button', class: 'linkbtn small', 'data-f': 'check', 'aria-disabled': state.checking ? 'true' : null, on: { click: () => runCheck([p.path]) } }, state.checking ? 'Checking…' : c.at ? 'Check again' : 'Check now') : null),
            h('ul', {}, [...lines, ...(c.tips || [])].map((t) => h('li', {}, t))),
            c.h1 || c.title ? h('div', { class: 'muted small' }, c.title ? `Google title: ${c.title}` : null, c.title && c.h1 ? h('br') : null, c.h1 ? `Heading: ${c.h1}` : null) : null,
            c.at ? h('div', { class: 'muted xs' }, 'Checked ' + when(c.at)) : null);
    }

    // ── Saving ─────────────────────────────────────────────────────────
    const was = (r) => (r.edited ? { cluster: r.cluster, action: r.action, path: r.path } : { cluster: r.cluster, reset: true });

    async function save(changes, message, undoable = true) {
        if (!canEdit || state.busy || !changes.length) return false;
        const names = new Set(changes.map((c) => c.cluster));
        const undo = state.rows.filter((r) => names.has(r.cluster)).map(was);
        state.busy = true;
        root.setAttribute('aria-busy', 'true');
        try {
            take(await post(root.dataset.url, { changes }));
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
            p.rows.length > 1 ? h('span', { class: 'sm-merged' }, many(p.rows.length, 'cluster')) : null),
        ['skip', 'none'].includes(checkOf(p).state) ? null : h('span', { class: 'sm-mark c-' + checkOf(p).state }, checkText[checkOf(p).state]));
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
        drawCheck(all);
        tiles(all);
        if (state.show && !all.some((p) => checkOf(p).state === state.show)) { state.show = null; return render(); }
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
                checkBox(p),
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
        const lines = [['Action', 'Page', 'Status', 'Live check', 'To fix', 'Section', 'Main keyword', 'Searches a month', 'Position', 'Supporting keywords']];
        for (const p of pages().sort(sorters.volume)) lines.push([data.actions[p.action], p.action === 'skip' ? '' : p.path, p.action === 'skip' ? '' : p.exists ? 'Live' : 'New', p.action === 'skip' ? '' : checkText[checkOf(p).state], (checkOf(p).problems || []).join(' '), p.action === 'skip' ? '' : data.types[p.type], p.name, p.volume, p.position || '', p.kws.map((k) => k.keyword).filter((k) => k !== p.name).join(', ')]);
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
