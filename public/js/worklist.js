/* SEO plan: the screen of every step that is a list to work through. No build step, no libraries. */
(function () {
    'use strict';
    const root = document.getElementById('wl');
    if (!root) return;
    const data = JSON.parse(document.getElementById('wl-data').textContent);
    const { screen, statuses, batch } = data;
    const canEdit = root.dataset.edit === '1', canRun = root.dataset.manage === '1';
    const $ = (id) => document.getElementById(id);
    const state = { rows: data.rows, problems: data.problems, status: null, group: null, q: '', open: new Set(), run: null, saving: 0, limit: 40 };
    if (state.rows.some((r) => r.status === 'todo')) state.status = 'todo';
    let toastTimer, stale = false;

    // ── Helpers ────────────────────────────────────────────────────────
    /** Build an element; text always goes in as text, so page titles and keywords cannot inject HTML. */
    function h(tag, props, ...kids) {
        const el = document.createElement(tag);
        for (const [k, v] of Object.entries(props || {})) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'on') for (const [ev, fn] of Object.entries(v)) el.addEventListener(ev, fn);
            else if (k === 'class') el.className = v;
            else el.setAttribute(k, v === true ? '' : v);
        }
        el.append(...kids.flat(Infinity).filter((x) => x !== null && x !== undefined && x !== false));
        return el;
    }
    const num = (n) => Number(n || 0).toLocaleString('en-GB');
    const many = (n, w) => `${num(n)} ${w}${n === 1 ? '' : 's'}`;
    const when = (iso) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    const length = (s) => [...s].length;

    function say(text, undo, bad) {
        const toast = $('sm-toast');
        clearTimeout(toastTimer);
        toast.replaceChildren(h('span', {}, text), undo ? h('button', { type: 'button', on: { click: undo } }, 'Undo') : '');
        toast.classList.toggle('bad', !!bad);
        toast.hidden = false;
        toastTimer = setTimeout(() => { toast.hidden = true; }, bad ? 9000 : 5000);
    }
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
        state.rows = json.rows;
        state.problems = json.problems;
    }
    const fail = (e) => say(e instanceof TypeError ? 'No connection. Try again.' : e.message, null, true);

    // ── Saving ─────────────────────────────────────────────────────────
    /** How to put a row back as it is now. */
    const was = (r) => ({ id: r.id, reset: true, ...(r.edited ? { values: Object.fromEntries(r.fields.map((f) => [f.key, f.value])) } : {}), ...(['done', 'skip'].includes(r.status) && r.status !== r.auto ? { status: r.status } : {}) });
    async function save(changes, message) {
        const ids = new Set(changes.map((c) => c.id)), before = state.rows.filter((r) => ids.has(r.id)).map(was);
        state.saving += 1;
        try {
            await post(root.dataset.save, { changes });
            say(message, () => save(before, 'Undone.'));
        } catch (e) { fail(e); } finally { state.saving -= 1; render(); }
    }
    const mark = (r, status) => save([{ id: r.id, status }], { done: 'Marked done.', skip: 'Marked not needed.', todo: 'Back on the list.' }[status]);

    // ── Checking the site, writing with the AI ─────────────────────────
    async function run(action, rows) {
        if (state.run || !rows.length) return;
        const ids = rows.map((r) => r.id), job = state.run = { action, done: 0, total: ids.length, stop: false };
        let failed = null;
        render();
        for (let i = 0; i < ids.length && !job.stop; i += batch[action]) {
            const some = ids.slice(i, i + batch[action]);
            try { await post(root.dataset.run, { action, ids: some }); } catch (e) { failed = e; if (action === 'live' || i === 0) break; }
            job.done += some.length;
            render();
        }
        state.run = null;
        render();
        if (failed) fail(failed);
        else say(action === 'ai' ? `${many(job.done, 'text')} written. Read them before you approve.` : `${many(job.done, 'page')} checked on the live site.`);
    }

    // ── Drawing ────────────────────────────────────────────────────────
    const matches = (r) => (!state.group || r.group === state.group)
        && (!state.q || (r.title + ' ' + (r.sub || '') + ' ' + r.fields.map((f) => f.value).join(' ')).toLowerCase().includes(state.q));

    function drawTop() {
        const box = $('wl-top'), n = { todo: 0, done: 0, ok: 0, skip: 0 };
        state.rows.forEach((r) => { n[r.status] += 1; });
        const total = state.rows.length - n.skip, ready = n.done + n.ok, stop = state.problems.length, job = state.run;
        let tone = '', title = `${num(ready)} of ${num(total)} ready`, text = n.todo ? `${num(n.todo)} still to do.` : 'Everything here is done.';
        if (job) {
            title = `${job.action === 'ai' ? 'Writing' : 'Checking'} ${num(Math.min(job.done + 1, job.total))} of ${num(job.total)}…`;
            text = 'You can keep working. Results appear as they come in.';
        } else if (stop) {
            tone = 'bad'; title = stop === 1 ? 'One thing stops this step from being approved' : `${num(stop)} things stop this step from being approved`; text = null;
        } else if (!data.approved) {
            tone = 'ok'; title = `Ready to approve · ${title}`; text = n.todo ? `${num(n.todo)} still to do. You can approve now and finish them later.` : text;
        }
        const live = state.rows.filter((r) => r.path && r.status !== 'skip'), write = state.rows.filter((r) => r.status === 'todo' && r.fields.length && (r.by !== 'ai'));
        const hand = write.filter((r) => !r.edited);
        const held = box.contains(document.activeElement) ? document.activeElement.dataset.f : null;
        box.className = `card sm-check ${tone}`;
        box.replaceChildren(
            h('div', { class: 'sm-check-h' },
                h('div', { role: 'status' }, h('p', { class: 'ct' }, title), text ? h('div', { class: 'muted small' }, text) : null,
                    stop && !job ? h('ul', { class: 'sm-probs' }, state.problems.slice(0, 5).map((t) => h('li', {}, t)), stop > 5 ? h('li', {}, `and ${num(stop - 5)} more`) : null) : null),
                h('div', { class: 'sm-check-b' }, job ? h('button', { type: 'button', class: 'btn2 btn-sm', 'data-f': 'stop', on: { click: () => { job.stop = true; } } }, 'Stop') : [
                    canEdit && screen.ai && hand.length ? h('button', { type: 'button', class: 'btn btn-sm', 'data-f': 'ai', on: { click: () => run('ai', hand) } }, `${screen.ai} (${num(hand.length)})`) : null,
                    canRun && screen.live && live.length ? h('button', { type: 'button', class: 'btn2 btn-sm', 'data-f': 'live', on: { click: () => run('live', live) } }, screen.live) : null])),
            job ? h('progress', { max: job.total, value: job.done, 'aria-label': 'Progress' }) : h('div', { class: 'bar', role: 'img', 'aria-label': `${num(ready)} of ${num(total)} ready` }, h('span', { style: `width:${total ? (ready / total) * 100 : 100}%;background:#15803D` })),
            h('div', { class: 'sm-chips', role: 'group', 'aria-label': 'Show by status' }, h('button', { type: 'button', class: 'sm-chip c-none', 'data-f': 'all', 'aria-pressed': String(!state.status), on: { click: () => { state.status = null; render(); } } }, h('b', {}, num(state.rows.length)), ' All'),
                Object.entries(statuses).filter(([s]) => n[s]).map(([s, label]) => h('button', { type: 'button', class: 'sm-chip c-' + tones[s], 'data-f': s, 'aria-pressed': String(state.status === s), on: { click: () => { state.status = state.status === s ? null : s; render(); } } }, h('b', {}, num(n[s])), ' ' + label))));
        if (held) { const el = [...box.querySelectorAll('[data-f]')].find((x) => x.dataset.f === held) || box.querySelector('button'); if (el) el.focus(); }
    }
    const tones = { todo: 'fix', done: 'ok', ok: 'ok', skip: 'none' };

    function drawGroups() {
        const inStatus = state.rows.filter((r) => !state.status || r.status === state.status);
        const used = Object.entries(screen.groups).map(([g, label]) => [g, label, inStatus.filter((r) => r.group === g).length]).filter(([g, , n]) => n || state.group === g);
        $('wl-groups').replaceChildren(...(used.length > 1 || state.group ? used.map(([g, label, n]) => h('button', { type: 'button', class: 'sm-chip c-none', 'data-g': g, 'aria-pressed': String(state.group === g), on: { click: () => { state.group = state.group === g ? null : g; render(); document.querySelector(`[data-g="${g}"]`)?.focus(); } } }, h('b', {}, num(n)), ' ' + label)) : []));
    }

    function counter(f, text) {
        if (!f.max) return null;
        const n = length(text), bad = n > f.max || n < f.min;
        return h('span', { class: 'xs ' + (bad ? 'wl-off' : 'muted') }, `${n} of ${f.min}–${f.max} characters`);
    }
    function editor(r, f) {
        const id = `f-${state.rows.indexOf(r)}-${f.key}`;
        if (!canEdit || r.status === 'skip') return h('div', { class: 'wl-field' }, h('span', { class: 'wl-l' }, f.label), h('div', { class: f.type === 'long' ? 'wl-long' : null }, (f.options ? f.options[f.value] : f.value) || '—'));
        const commit = (el) => { const v = el.value.trim(); if (v !== f.value.trim()) save([{ id: r.id, values: { [f.key]: v } }], 'Saved.'); };
        let el;
        const foot = h('div', { class: 'wl-foot' });
        const foots = () => foot.replaceChildren(...[counter(f, el.value), f.value !== f.suggested && f.suggested ? h('button', { type: 'button', class: 'linkbtn xs', on: { click: () => save([{ id: r.id, values: { [f.key]: f.suggested } }], 'Back to the suggestion.') } }, 'Use the suggestion') : null,
            f.current && f.value !== f.current ? h('button', { type: 'button', class: 'linkbtn xs', on: { click: () => save([{ id: r.id, values: { [f.key]: f.current } }], 'The text that is live now stays.') } }, 'Keep what is live') : null].filter(Boolean));
        if (f.type === 'select') {
            el = h('select', { id, class: 'in', on: { change: () => commit(el) } }, Object.entries(f.options).map(([v, label]) => h('option', { value: v, selected: v === f.value }, label)));
        } else {
            const long = f.type === 'long' || f.type === 'text', area = long || !!f.max;
            el = h(area ? 'textarea' : 'input', { id, class: 'in' + (f.type === 'page' ? ' mono' : ''), rows: area ? (f.type === 'long' ? 14 : 2) : null, spellcheck: f.type === 'page' ? 'false' : 'true', placeholder: f.type === 'page' ? '/address-of-the-page' : null,
                on: { input: foots, blur: () => commit(el), keydown: (e) => { if (e.key === 'Enter' && !long) { e.preventDefault(); el.blur(); } if (e.key === 'Escape') { el.value = f.value; foots(); el.blur(); } } } });
            el.value = f.value;
        }
        foots();
        return h('div', { class: 'wl-field' }, h('label', { class: 'wl-l', for: id }, f.label, r.by === 'ai' ? h('span', { class: 'pill info' }, 'AI') : null), el, foot);
    }
    function card(r) {
        const open = screen.open || state.open.has(r.id), first = r.checks[0];
        const key = state.rows.indexOf(r);
        const head = h(screen.open ? 'div' : 'button', screen.open ? { class: 'wl-head' } : { type: 'button', class: 'wl-head', 'aria-expanded': String(open), 'data-row': key, on: { click: () => { state.open[open ? 'delete' : 'add'](r.id); render(); } } },
            h('span', { class: 'wl-name' }, h('span', { class: 'sm-name' }, r.title), r.sub ? h('span', { class: 'sm-path' }, r.sub) : null),
            h('span', { class: 'wl-tags' }, r.score !== undefined ? h('span', { class: 'wl-score ' + (r.score >= 75 ? 'g' : r.score >= 50 ? 'a' : 'r') }, r.score) : null, r.volume ? h('span', { class: 'muted xs' }, num(r.volume) + ' searches') : null,
                h('span', { class: `sm-mark c-${tones[r.status]}` }, statuses[r.status])));
        const body = open ? h('div', { class: 'wl-body' },
            r.fields.some((f) => f.current !== undefined) ? r.fields.map((f) => h('div', { class: 'wl-field' }, h('span', { class: 'wl-l' }, `${f.label} now`), h('div', { class: 'wl-now' }, f.current || 'None'), f.current ? h('div', { class: 'wl-foot' }, counter(f, f.current)) : null)) : null,
            h('ul', { class: 'wl-checks' }, r.checks.map((c) => h('li', { class: c.ok === true ? 'y' : c.ok === false ? 'n' : 'i' }, c.text))),
            r.fields.map((f) => editor(r, f)),
            r.info.filter((i) => i.text || (i.items && i.items.length)).map((i) => h('div', { class: 'wl-info' }, h('span', { class: 'wl-l' }, i.label), i.text ? h('div', {}, i.text) : h(i.ordered ? 'ol' : 'ul', {}, i.items.map((t) => h('li', {}, t))))),
            h('div', { class: 'wl-acts' },
                canEdit ? [r.status === 'done' || (r.status === 'skip') ? h('button', { type: 'button', class: 'btn2 btn-sm', on: { click: () => mark(r, 'todo') } }, 'Put back')
                    : [h('button', { type: 'button', class: 'btn2 btn-sm', on: { click: () => mark(r, 'done') } }, 'Mark done'), h('button', { type: 'button', class: 'btn2 btn-sm', on: { click: () => mark(r, 'skip') } }, 'Not needed')],
                    screen.ai && r.fields.length && r.status !== 'skip' ? h('button', { type: 'button', class: 'btn2 btn-sm', disabled: !!state.run, on: { click: () => run('ai', [r]) } }, r.by === 'ai' ? 'Write again' : 'Write with AI') : null] : null,
                canRun && screen.live && r.path && r.status !== 'skip' ? h('button', { type: 'button', class: 'btn2 btn-sm', disabled: !!state.run, on: { click: () => run('live', [r]) } }, 'Check live') : null,
                r.link ? h('a', { class: 'small', href: r.link.url }, r.link.label) : null,
                r.path ? h('a', { class: 'small', href: root.dataset.site + encodeURI(r.path), target: '_blank', rel: 'noopener' }, 'Open the page') : null,
                r.checked ? h('span', { class: 'muted xs' }, 'Checked ' + when(r.checked)) : null))
            : first && first.ok !== true ? h('div', { class: 'wl-peek muted small' }, first.text) : null;
        return h('article', { class: `wl-card s-${r.status}` }, head, body);
    }

    function render() {
        drawTop();
        drawGroups();
        const list = state.rows.filter((r) => (!state.status || r.status === state.status) && matches(r));
        $('wl-count').textContent = list.length === state.rows.length ? '' : `Showing ${num(Math.min(list.length, state.limit))} of ${num(list.length)}`;
        // Someone is typing: leave the list alone, or the text and the cursor would be lost.
        const active = document.activeElement;
        stale = $('wl-list').contains(active) && /^(TEXTAREA|INPUT)$/.test(active.tagName);
        if (stale) return;
        const row = active && active.dataset ? active.dataset.row : null;
        $('wl-list').replaceChildren(...(list.length ? list.slice(0, state.limit).map(card) : [h('div', { class: 'card empty' }, state.status === 'todo' && !state.q && !state.group ? 'Nothing left to do here.' : 'Nothing matches.')]),
            list.length > state.limit ? h('button', { type: 'button', class: 'btn2', on: { click: () => { state.limit += 40; render(); } } }, `Show ${num(Math.min(40, list.length - state.limit))} more`) : '');
        if (row) $('wl-list').querySelector(`[data-row="${row}"]`)?.focus();
    }

    // ── Files ──────────────────────────────────────────────────────────
    const cell = (v) => { let s = String(v ?? ''); if (/^[=+\-@\t]/.test(s)) s = "'" + s; return '"' + s.replace(/"/g, '""') + '"'; };
    function download(name, lines) {
        const url = URL.createObjectURL(new Blob(['\ufeff' + lines.map((l) => l.map(cell).join(',')).join('\r\n')], { type: 'text/csv' }));
        h('a', { href: url, download: name }).click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
    $('wl-export').addEventListener('click', () => {
        const fields = [...new Map(state.rows.flatMap((r) => r.fields).map((f) => [f.key, f])).values()], score = state.rows.some((r) => r.score !== undefined);
        const head = ['Status', 'Kind', 'Keyword or item', 'Page', 'Searches a month', ...(score ? ['Score'] : []), ...fields.flatMap((f) => (f.current !== undefined ? [f.label + ' now', f.label + ' new'] : [f.label])), 'To fix'];
        download(`${root.dataset.file}.csv`, [head, ...state.rows.map((r) => [statuses[r.status], screen.groups[r.group], r.title, r.sub || '', r.volume || '', ...(score ? [r.score ?? ''] : []),
            ...fields.flatMap((f) => { const mine = r.fields.find((x) => x.key === f.key); const v = mine ? (mine.options ? mine.options[mine.value] : mine.value) : ''; return f.current !== undefined ? [mine ? mine.current : '', v] : [v]; }),
            r.checks.filter((c) => c.ok === false).map((c) => c.text).join(' ')])]);
    });
    const redirects = $('wl-redirects');
    if (redirects) redirects.addEventListener('click', () => {
        const use = state.rows.filter((r) => r.group !== 'fine' && ['todo', 'done'].includes(r.status) && r.fields[0].value && r.fields[0].value !== r.id);
        if (!use.length) return say('There are no redirects to add.');
        // The two columns a Shopify import expects; addresses keep their leading slash.
        const url = URL.createObjectURL(new Blob([['Redirect from,Redirect to', ...use.map((r) => [r.id, r.fields[0].value].map((v) => '"' + v.replace(/"/g, '""') + '"').join(','))].join('\r\n')], { type: 'text/csv' }));
        h('a', { href: url, download: `${root.dataset.file}-import.csv` }).click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
        say(`${many(use.length, 'redirect')} in the file.`);
    });

    $('wl-q').addEventListener('input', (e) => { state.q = e.target.value.trim().toLowerCase(); state.limit = 40; render(); });
    $('wl-list').addEventListener('focusout', () => setTimeout(() => { if (stale) render(); }, 150));
    window.addEventListener('beforeunload', (e) => { if (state.saving || state.run) e.preventDefault(); });
    render();
})();
