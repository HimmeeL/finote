/* =============================================================================
   Nothing that is typed gets lost: the page's half (the server's half is app/forms.php).

   Save      The form is sent from here, so the page stays as it is until the server says what
             happened. Saved: the dialog closes and the page changes in place (live.js), without loading
             again. A mistake is shown in the form, with everything still in it. Signed out, no
             signal, server asleep, starting or broken, or no answer at all: the entry waits on this
             device and is sent again by itself until the server has it. Its key (_once) makes sure
             that it is never saved twice.
   Typing    Every change is kept until it is saved. A page that was closed, loaded again or stopped
             by the phone, or a tap next to the dialog, costs nothing: the form comes back with it.
             So does a crash or an empty battery (that is what the second copy is for, see put()).
   The list  At the top of the page (.notes) stands what isn't saved yet.

   "Kept" is one item in localStorage per entry, finote-note:<account>:<key>, locked with a key that
   only a page signed in to that account gets (note_key() in app/forms.php). Kept are the forms in
   dialogs and those with data-note, never a password. The offline screen (sw.js) writes the same items.
   ============================================================================= */
(function () {
    'use strict';

    const F = window.Finote;
    if (!F) return;
    const { $, $$, t, toast, base, openModal, closeModal, busy, wake } = F;
    const meta = (name) => $('meta[name="' + name + '"]')?.content || '';
    const who = meta('who');
    const PRE = 'finote-note:';
    const DAY = 86400000;
    const PATIENCE = 8000;   // without an answer for so long the dialog closes and the entry waits in the list

    // ---- What is kept on this device -------------------------------------------
    // It stands in localStorage. The browser writes that to the disk only now and then, up to a minute later;
    // so there is a second copy in IndexedDB, which is on the disk at once. After a crash, a killed app or an
    // empty battery restore() puts back what localStorage doesn't know: every change has a number, and
    // finote-notes is the last one it knows of. (The offline screen, sw.js, has the same functions.)
    const LAST = 'finote-notes';
    const last = () => Number(localStorage.getItem(LAST)) || 0;
    const changes = new Map();   // on their way to the second copy
    let copying = 0;
    const second = new Promise((done) => {
        try {
            const ask = indexedDB.open(LAST, 1);
            ask.onupgradeneeded = () => ask.result.createObjectStore('notes');
            ask.onsuccess = () => done(ask.result);
            ask.onerror = () => done(null);
        } catch (e) { done(null); }
        setTimeout(done, 1500, null);   // no answer: then without
    });
    /** One change, in both places. item: null when the entry is gone. Throws when the storage is full or blocked. */
    function put(name, item, now) {
        const number = Math.max(Date.now(), last() + 1);
        if (item === null) localStorage.removeItem(name);
        localStorage.setItem(LAST, number);
        if (item !== null) localStorage.setItem(name, item);
        changes.set(name, [number, item]);
        if (now) copy(); else if (!copying) copying = setTimeout(copy, 300);   // (while typing not for every letter)
    }
    async function copy() {
        clearTimeout(copying);
        copying = 0;
        const list = [...changes];
        changes.clear();
        const db = list.length && await second;
        if (!db) return;
        try {
            const all = db.transaction('notes', 'readwrite', { durability: 'strict' });
            list.forEach(([name, change]) => all.objectStore('notes').put(change, name));
            all.commit?.();   // at once: this page may be on its way out
        } catch (e) { /* then there is only the first one */ }
    }
    async function restore() {
        const db = await second;
        if (!db) return;
        const held = navigator.locks ? (await navigator.locks.query()).held : [];
        if (held.some((l) => l.name.startsWith('finote-'))) return;   // Finote is open in another tab, so nothing crashed
        await new Promise((done) => {
            const all = db.transaction('notes', 'readwrite');
            all.oncomplete = all.onabort = done;
            const known = last();
            let newest = known;
            const each = all.objectStore('notes').openCursor();
            each.onsuccess = () => {
                const c = each.result;
                if (!c) { if (newest > known) localStorage.setItem(LAST, newest); return; }
                const [number, item] = c.value;
                if (number > known) {
                    if (item === null) localStorage.removeItem(c.key); else localStorage.setItem(c.key, item);
                    newest = Math.max(newest, number);
                } else if (localStorage.getItem(c.key) === null) {
                    c.delete();   // saved or thrown away long ago
                }
                c.continue();
            };
        });
    }
    const restored = Promise.race([restore().catch(() => {}), new Promise((done) => { setTimeout(done, 2500); })]);
    window.addEventListener('pagehide', copy);

    /** Everything, of every account: [name of the item, its readable part]. */
    function items() {
        const out = [];
        try {
            for (let i = 0; i < localStorage.length; i += 1) {
                const name = localStorage.key(i);
                if (!name.startsWith(PRE)) continue;
                try { out.push([name, JSON.parse(localStorage.getItem(name)) || {}]); } catch (e) { /* not one of ours */ }
            }
        } catch (e) { /* storage is blocked, so nothing is kept */ }
        return out;
    }

    if (!who) {   // the sign-in pages
        // Another language: what was typed goes along (never a password)
        const plain = () => $$('form.form input:not([type="hidden"]):not([type="password"])').filter((f) => !f.closest('.password-field'));
        const typed = (f) => (f.type === 'checkbox' ? 'checked' : 'value');
        try {
            const [path, had] = JSON.parse(sessionStorage.getItem('finote-typed') || '[]');
            sessionStorage.removeItem('finote-typed');
            if (path === location.pathname) plain().forEach((f) => { if (f.name in had) f[typed(f)] = had[f.name]; });
            $$('.lang-switch a').forEach((link) => link.addEventListener('click', () => {
                sessionStorage.setItem('finote-typed', JSON.stringify([location.pathname, Object.fromEntries(plain().map((f) => [f.name, f[typed(f)]]))]));
            }));
        } catch (e) { /* storage is blocked */ }
        // Something is waiting: it says so. And the offline screen forgets the account.
        const box = $('[data-notes-wait]');
        if (!box) return;
        const look = () => { box.hidden = !items().some(([, n]) => n.state !== 'draft' || Date.now() - n.at < DAY / 2); };
        look();
        restored.then(look);
        try { window.indexedDB?.deleteDatabase('finote'); } catch (e) { /* there was none */ }
        return;
    }

    const bytes = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
    const letters = (b) => btoa(String.fromCharCode(...new Uint8Array(b)));
    const fresh = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
    const itemOf = (id) => PRE + who + ':' + id;

    // Null when nothing can be kept here (storage blocked, no https): Save then waits on the page itself.
    const lock = (async () => {
        if (!meta('note-key') || !crypto.subtle) return null;
        await restored;
        try {
            localStorage.setItem(PRE, '');
            localStorage.removeItem(PRE);
            return await crypto.subtle.importKey('raw', bytes(meta('note-key')), 'AES-GCM', false, ['encrypt', 'decrypt']);
        } catch (e) {
            return null;
        }
    })();

    const gone = new Set();    // saved or thrown away: a write still under way must not bring it back
    const thrown = new Set();  // the second kind
    const turn = new Map();    // the newest write of each entry; an older one that is still under way is skipped
    /**
     * Keep an entry as it is now. False when this device can't.
     * n: id, state (draft: still being typed | waiting: Save was pressed | refused: the server said no),
     * at (last change), open (the page it is open in), tried (how often it was sent); and, locked:
     * modal or note (its form), slot (that form, opened this way), fill, title, from (its page), url, pairs, what, why.
     */
    async function keep(n) {
        const key = await lock;
        if (!key) return false;
        const mine = (turn.get(n.id) || 0) + 1;
        turn.set(n.id, mine);
        const { id, state, at, open, tried, ...rest } = n;
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const box = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode(JSON.stringify(rest)));
        if (gone.has(id)) return false;
        if (turn.get(id) !== mine) return true;
        try {
            put(itemOf(id), JSON.stringify({ state, at, open, tried, iv: letters(iv), box: letters(box) }), state !== 'draft');
            return true;
        } catch (e) {
            return false;   // full
        }
    }
    function drop(id) {
        gone.add(id);
        try {
            if (localStorage.getItem(itemOf(id)) !== null) put(itemOf(id), null, true);
            return localStorage.getItem(itemOf(id)) === null;
        } catch (e) {
            return false;   // nothing was kept
        }
    }
    function throwAway(id) { thrown.add(id); drop(id); }
    /** The entries of this account, oldest first. */
    async function entries() {
        const key = await lock;
        const out = [];
        for (const [name, { iv, box, ...open }] of key ? items() : []) {
            if (!name.startsWith(itemOf(''))) continue;
            try {
                const rest = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: bytes(iv) }, key, bytes(box));
                out.push({ id: name.slice(itemOf('').length), ...open, ...JSON.parse(new TextDecoder().decode(rest)) });
            } catch (e) { /* can't be read any more; it goes when its time is up */ }
        }
        return out.sort((a, b) => a.at - b.at);
    }

    // Which page an entry is open in. A page holds a lock for as long as it has one, so another tab can
    // tell "being typed over there" from "that page is gone".
    const page = fresh().slice(0, 8);
    let release = null;
    function hold(on) {
        if (!on) { release?.(); release = null; return; }
        if (release || !navigator.locks) return;
        release = () => {};
        navigator.locks.request('finote-page-' + page, () => new Promise((done) => { release = done; }));
    }
    /**
     * Resolves to a test: is this entry open in a page that is still there? When that page goes, claim() sees
     * to it. (Right after a page was loaded again, the one before it may still be on its way out.)
     */
    const watched = new Set();
    async function openElsewhere() {
        const held = navigator.locks ? (await navigator.locks.query()).held.map((l) => l.name) : [];
        return (n) => {
            const name = 'finote-page-' + n.open;
            if (!n.open || n.open === page || !held.includes(name)) return false;
            if (!watched.has(name)) {
                watched.add(name);
                navigator.locks.request(name, () => {}).then(() => { watched.delete(name); setTimeout(claim, 50); });
            }
            return true;
        };
    }

    // ---- Forms -------------------------------------------------------------------
    const secret = (f) => f.type === 'password' || /password/.test(f.name) || !!f.closest('.password-field');
    const fields = (form) => $$('input, select, textarea', form).filter((f) => f.name && f.type !== 'hidden' && !secret(f));
    const written = (f) => f.matches('textarea, input:not([type="radio"]):not([type="checkbox"])');   // typed, not chosen
    /** Is what is typed in this form kept? (Buttons like Archive are forms too, with nothing to keep.) */
    const keeps = (form) => !!form?.matches('.modal[id] form, form[data-note]') && fields(form).some(written);
    // (form.action and form.id would be the fields with those names)
    const addressOf = (form) => { const u = new URL(form.getAttribute('action') || '', location.href); return u.pathname + u.search; };
    /** What the form sends, as [name, value]. */
    function pairsOf(form, button, withSecrets) {
        const hide = withSecrets ? [] : $$('input', form).filter(secret).map((f) => f.name);
        const out = [...new FormData(form)].filter(([name]) => name !== '_csrf' && !hide.includes(name));
        return button?.name ? out.concat([[button.name, button.value]]) : out;
    }
    /** "Expense · Rp 12.500 · Lunch" */
    function describe(form) {
        const modal = form.closest('.modal');
        const said = (el) => (el?.textContent || '').trim().replace(/\s+/g, ' ');
        const usable = fields(form).filter((f) => !f.disabled && f.value);
        const amount = usable.find((f) => f.matches('[data-money]'));
        const cur = amount && said($('span', amount.closest('.input-money')));
        const text = usable.find((f) => f.matches('input[type="text"], input:not([type]), textarea') && !f.matches('[data-money]'));
        const choice = usable.find((f) => f.matches('select[name="category_id"]'));
        return [
            said(amount && $('.seg input:checked', form)?.closest('label')) || said($('.modal__title', modal || form)) || form.dataset.title,
            said($('[data-text]', form)),
            amount && (/^(Rp|US\$)$/.test(cur) ? cur + '\u00A0' + amount.value : amount.value + '\u00A0' + cur),
            text ? text.value.trim() : said(choice?.selectedOptions[0]).split(' · ')[0],
        ].filter(Boolean).join(' · ').slice(0, 120);
    }

    const live = new WeakMap();   // form -> what is going on in it
    const typedOnPage = () => $$('form[data-note]').some((f) => live.get(f)?.typed);
    /** The entries that are in a form of this page. */
    const openHere = () => $$('form').map((f) => live.get(f)).filter((s) => s && (s.typed || s.sending)).map((s) => s.id);
    /** The form starts anew: just opened, or (one that stands on the page) loaded. */
    function begin(form, trigger) {
        const modal = form.closest('.modal');
        const s = { form, modal, id: fresh(), typed: false, title: trigger?.dataset.title || '', fill: trigger?.dataset.fill || '' };
        s.slot = [modal ? modal.id : form.dataset.note, addressOf(form), s.fill].join('|');
        s.first = JSON.stringify(pairsOf(form));
        live.set(form, s);
        return s;
    }
    const entryOf = (s, state, more) => ({
        id: s.id, state, at: Date.now(), open: page, tried: 0, slot: s.slot, modal: s.modal?.id || '', note: s.form.dataset.note || '',
        fill: s.fill, title: s.title, from: location.pathname + location.search, url: addressOf(s.form), pairs: pairsOf(s.form), what: describe(s.form), was: s.was, ...more,
    });

    /** A line at the top of the form: why it wasn't saved, or that this was typed before. */
    function tell(form, kind, text, act) {
        $$('.form-say', form).forEach((el) => el.remove());
        if (!text) return;
        const el = document.createElement('div');
        el.className = 'form-say callout ' + (kind === 'error' ? 'callout--expense' : 'callout--income');
        el.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        el.innerHTML = '<i class="ti ti-' + (kind === 'error' ? 'alert-circle' : 'history') + '" aria-hidden="true"></i><span></span>';
        $('span', el).textContent = text;
        if (act) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'link-btn';
            b.textContent = act.label;
            b.addEventListener('click', act.run);
            $('span', el).append(' ', b);
        }
        ($('.modal__body', form) || form).prepend(el);
        if (kind === 'error') el.scrollIntoView({ block: 'nearest' });
    }

    // ---- Typing ----------------------------------------------------------------------
    let filling = false;   // the script fills in the form, nobody types
    function typing(e) {
        const form = e.target.form;
        const s = form && live.get(form);
        if (!s || filling || s.sending || !keeps(form) || !fields(form).includes(e.target)) return;
        s.typed = s.typed || written(e.target);
        if (!s.typed) return;
        if (!s.was && JSON.stringify(pairsOf(form)) === s.first) {   // all taken back
            s.typed = false;
            throwAway(s.id);
            s.id = fresh();
            return;
        }
        hold(true);
        keep(entryOf(s, 'draft'));
    }
    document.addEventListener('input', typing);
    document.addEventListener('change', typing);

    /** Put what was typed before back into its form. */
    function fillIn(form, pairs) {
        const values = (name) => pairs.filter((p) => p[0] === name).map((p) => p[1]);
        const put = (f) => {
            const has = values(f.name);
            if (f.disabled || !(has.length || f.type === 'checkbox')) return;
            if (f.matches('[type="radio"], [type="checkbox"]')) {
                if (f.checked === has.includes(f.value)) return;
                f.checked = has.includes(f.value);
            } else if (f.matches('select')) {
                f.value = has[0];
                if (f.selectedIndex < 0) f.value = '';   // that account or category is gone meanwhile
            } else {
                f.value = has[0];
            }
            f.dispatchEvent(new Event(written(f) ? 'input' : 'change', { bubbles: true }));
        };
        filling = true;
        // First what decides about other fields: the kind, then the accounts (what the amount is in)
        const all = fields(form);
        all.filter((f) => !written(f) && !f.matches('select')).forEach(put);
        all.filter((f) => f.matches('select')).forEach(put);
        all.filter(written).forEach(put);
        filling = false;
    }
    function take(s, n) {
        s.id = thrown.has(n.id) ? fresh() : n.id;   // (the same key as before, should it have been saved after all)
        s.typed = true;
        s.was = n.state === 'draft' ? n.was : n;   // Save was pressed already: unless it is changed now, it goes on waiting
        fillIn(s.form, n.pairs);
        s.taken = JSON.stringify(pairsOf(s.form));
        if (n.why) tell(s.form, 'error', n.why);
        else tell(s.form, 'before', t('This is what you typed before.'), { label: t('Start over'), run: () => startOver(s) });
        hold(true);
        keep(entryOf(s, 'draft'));
        draw();
    }
    function startOver(s) {
        if (s.was) keep(s.was); else throwAway(s.id);
        if (s.modal) openModal(s.modal, opener(s));
        else {
            s.form.reset();
            tell(s.form);
            fields(s.form).forEach((f) => f.dispatchEvent(new Event('input', { bubbles: true })));
            begin(s.form);
        }
        draw();
    }
    /** What opens a dialog the way it was opened then: a button with the same data-fill and data-title. */
    function opener({ fill, title }) {
        const b = document.createElement('button');
        if (fill) b.dataset.fill = fill;
        if (title) b.dataset.title = title;
        return b;
    }
    /** Open the form of an entry with everything in it. */
    let bringing = false;
    function bring(n) {
        const modal = n.modal && document.getElementById(n.modal);
        const form = modal ? $('form', modal) : $('form[data-note="' + CSS.escape(n.note || '-') + '"]');
        if (!form) return false;
        if (modal) {
            bringing = true;
            openModal(modal, opener(n));
            bringing = false;
        }
        take(modal ? live.get(form) : begin(form), n);
        return true;
    }
    /** The same from the list or a message, wherever its form is. */
    function resume(n) {
        if (n.modal !== 'tx-modal' && n.from !== location.pathname + location.search) location.assign(n.from + '#note-' + n.id);
        else if (!bring(n)) noForm(n);
    }
    const noForm = (n) => toast('warning', t('{what}: it can no longer be opened, because what it belongs to is not in Finote any more.', { what: n.what }));

    document.addEventListener('modal:open', (e) => {
        const form = $('form', e.target);
        if (!keeps(form)) return;
        tell(form);
        const s = begin(form, e.detail?.trigger);
        if (bringing) return;
        Promise.all([entries(), openElsewhere()]).then(([list, elsewhere]) => {   // begun before, in this very form?
            const n = list.filter((x) => x.state === 'draft' && x.slot === s.slot && x.id !== s.id && !elsewhere(x)).pop();
            if (n && live.get(form) === s && !s.typed) take(s, n);
        });
    }, true);
    document.addEventListener('modal:close', (e) => {
        const form = $('form', e.target);
        const s = form && live.get(form);
        if (!s) return;
        const how = e.detail.how;
        if (s.sending) { letGo(s); return; }
        live.delete(form);
        hold(typedOnPage());
        if (!how || !s.typed) return;
        const n = entryOf(s, 'draft', { open: '' });
        if (s.was && JSON.stringify(n.pairs) === s.taken) {
            keep(s.was);   // only looked at: it goes on waiting
        } else if (how === 'cancel') {
            if (s.was) keep(s.was); else throwAway(s.id);
            toast('info', t(s.was ? 'Not changed.' : 'Not saved.'), false, { label: t('Undo'), run: () => resume(n) });
        } else {
            keep(n);
            toast('info', t('Not saved yet. What you typed is kept.'), false, { label: t('Continue'), run: () => resume(n) });
        }
        draw();
    }, true);

    // ---- Sending ---------------------------------------------------------------------
    const calls = new Map();   // entry -> the request it is on its way with
    /**
     * One entry to the server, once. Resolves to
     * { ok, go, say } | { no: why, fix: {label, go} } | { login } | { other } | { silent, crashed } | { stopped } by halt().
     */
    async function send(n) {
        const stop = new AbortController();
        const halted = new Promise((done) => { stop.signal.addEventListener('abort', () => done({ stopped: true })); });
        calls.set(n.id, stop);
        F.own.on += 1;
        const a = await Promise.race([halted, (async () => (F.quiet() && !await wake() ? { silent: true } : post(n, stop.signal)))()]);
        F.own.on -= 1;
        F.own.n += 1;
        if (calls.get(n.id) === stop) calls.delete(n.id);
        return a;
    }
    /** Opened or thrown away while it is on its way: nobody waits for the answer any more. (Should it be saved after all: same key.) */
    const halt = (id) => { calls.get(id)?.abort(); calls.delete(id); };

    async function post(n, halted) {
        let r = null;
        let a = null;
        for (let i = 0; i < 3 && !halted.aborted; i += 1) {
            const stop = new AbortController();
            const timer = setTimeout(() => stop.abort(), 45000);
            halted.addEventListener('abort', () => stop.abort());
            try {
                r = await fetch(n.url, {
                    method: 'POST',
                    body: new URLSearchParams(n.pairs.concat([['_once', n.id]])),
                    headers: { 'X-Finote-Form': F.csrf(), 'X-Finote-Who': who },
                    credentials: 'same-origin',
                    redirect: 'manual',   // Finote never answers a form with one; a hotel's Wi-Fi page does
                    keepalive: true,      // also when the page is left right after Save
                    signal: stop.signal,
                });
                a = await r.json();
            } catch (e) {
                a = null;
            }
            clearTimeout(timer);
            F.heard(a?.finote === 1);   // (something else in its place: before the next try, ask whether Finote is there at all)
            if (a?.finote !== 1) return { silent: true };
            if (!a.key) break;
            // The form key of an earlier sign-in: once more with the new one
            $('meta[name="csrf-token"]').content = a.key;
            $$('input[name="_csrf"]').forEach((f) => { f.value = a.key; });
        }
        if (r.ok) return { ok: true, go: a.go, say: a.say || [] };
        if (a.error) return { no: a.error, fix: a.fix };
        if (a.login) return { login: a.login };
        return a.other ? { other: true } : { silent: true, crashed: r.status === 500 };
    }

    const silence = (offline, other) => t(navigator.onLine === false ? offline : other);

    /** Save was pressed (app.js hands over every POST form of the app's pages, after its question). */
    async function save(form, button) {
        let s = live.get(form) || begin(form);
        const isSave = keeps(form) && button?.name !== 'action';   // and not Delete
        const hidden = $$('input', form).some((f) => secret(f) && !f.disabled && f.value);
        const only = !hidden && !fields(form).some(written);   // nothing is typed in it (Archive, light/dark)
        const btn = button || $('[type="submit"]', form);
        const body = pairsOf(form, button, true);
        // One form can belong to the buttons of many rows (Delete on Transactions): another row is not the same thing sent
        // again, and it doesn't wait for the first one either.
        if (only && s.sent && s.sent !== JSON.stringify(body)) s = begin(form);
        if (s.sending) return;   // pressed twice
        s.sent = JSON.stringify(body);
        const n = entryOf(s, 'waiting', { tried: 1, was: undefined });
        s.sending = true;
        s.button = btn;
        tell(form);
        form.inert = true;   // no change while it is on its way
        if (btn) busy(btn, true);
        hold(true);
        s.safe = isSave && !hidden && await keep(n);
        const slow = setTimeout(() => {
            if (s.safe) letGo(s);
            else if (!s.left) toast('info', t('Still waiting for Finote. Leave this page open.'));
        }, PATIENCE);
        const a = await send({ ...n, pairs: body });
        clearTimeout(slow);
        s.sending = false;
        if (a.stopped) return;

        if (a.ok) {
            drop(n.id);
            if (/^(clear_data|delete_account)$/.test(new URLSearchParams(body).get('action'))) (await entries()).forEach((x) => drop(x.id));
            if (s.left) { delivered(a.say); return; }
            if (live.get(form) === s) live.delete(form);
            finish(s, a);
            return;
        }
        if (!s.left) {
            form.inert = false;
            if (btn) busy(btn, false);
        }
        if (a.no) {
            if (s.safe) await keep(s.left ? { ...n, state: 'refused', open: '', why: a.no } : entryOf(s, 'draft'));
            if (s.left || (only && !s.modal)) toast('error', a.no);
            else tell(form, 'error', a.no, a.fix && { label: a.fix.label, run: () => leave(a.fix.go) });
            draw();
            return;
        }
        if (s.safe) await keep({ ...n, open: '' });
        if (a.login && s.left) { signedOut = a.login; draw(); return; }
        if (a.login) { leave(a.login); return; }
        if (a.other) {
            leave(base() + 'pages/dashboard.php', [{ type: 'warning', message: t(s.safe ? 'Someone else is signed in here now. What you typed is kept until you sign in again.' : 'Someone else is signed in here now, so nothing was saved.') }]);
            return;
        }
        if (s.safe) {
            letGo(s);
            later(2000);
            if (F.asApp()) navigator.storage?.persist?.();   // the phone shouldn't tidy it away
            return;
        }
        const text = only ? silence('You are offline, so nothing was changed.', 'Finote does not answer. Try again in a moment.')
            : silence('You are offline. Nothing was sent; what you typed is still here.', 'No answer from Finote, so it may not be saved yet. What you typed is still here.');
        if (s.left || (only && !s.modal)) toast('error', text); else tell(form, 'error', text);
        if (only && !s.modal) form.reset();   // light/dark: back to what is true
    }

    /** Saved: the dialog closes and this page shows it, or it goes on on another page. */
    function finish({ form, modal, button }, { go, say }) {
        const u = new URL(go, location.href);
        if (!F.renew || u.pathname !== location.pathname || u.hash) { leave(go, say); return; }   // the button stays busy until the next page is there
        const dialog = modal || button?.closest('.modal');   // (a button in a dialog can belong to a form that stands elsewhere)
        const free = () => {
            form.inert = false;
            if (button) busy(button, false);
        };
        if (dialog) { free(); closeModal(dialog); }
        say.forEach((m) => toast(m.type, m.message));
        hold(typedOnPage());
        const there = F.renew(u.href, false, say);
        if (dialog) return;
        Promise.race([there, new Promise((done) => { setTimeout(done, 8000); })]).then(() => {   // a form on the page itself waits for the new figures
            free();
            form.reset();   // what was typed is what is saved now, and no password stays behind
            $$('input, select, textarea', form).forEach((f) => { if (f.type !== 'hidden') f.dispatchEvent(new Event('input', { bubbles: true })); });
            if (form.matches('[data-note]') && form.isConnected) begin(form);
        });
    }

    /** The dialog closes although nothing was heard yet; the entry goes on in the list. */
    let told = () => {};   // takes that message away again when there is news
    function letGo(s) {
        if (s.left) return;
        s.left = true;
        live.delete(s.form);
        s.form.inert = false;
        if (s.button) busy(s.button, false);
        if (s.modal) closeModal(s.modal); else begin(s.form);
        if (s.safe) {
            told();
            told = toast('info', silence('No connection. What you typed is safe on this device and is saved by itself once you are connected again.',
                'Finote does not answer yet. What you typed is safe on this device and is saved by itself as soon as it does.'));
        }
        draw();
    }

    /** The next page, with what the server said to show on it. */
    let left = false;
    function leave(to, say) {
        left = true;
        F.forgetAhead();   // pages that were asked for before this was saved
        try { sessionStorage.setItem('finote-say', JSON.stringify(say || [])); } catch (e) { (say || []).forEach((m) => toast(m.type, m.message)); }
        F.loadingLine(true);
        const u = new URL(to, location.href);
        setTimeout(() => {
            if (u.pathname + u.search !== location.pathname + location.search) { location.assign(u); return; }
            if (u.hash) history.replaceState(history.state, '', u);
            location.reload();
        }, 0);
    }
    /** Something from the list was saved: the page shows it. */
    function delivered(say) {
        told();
        say.forEach((m) => toast(m.type, m.message));
        draw();
        F.forgetAhead();
        F.renew?.('', false, say);
    }

    // The list, one after the other and in one tab at a time, until the server has them all.
    let pumping = false;
    let timer = 0;
    let wait = 0;         // until the next try
    let signedOut = '';   // the sign-in page, once the server says that nobody is signed in any more
    function later(ms) { clearTimeout(timer); timer = setTimeout(pump, ms); }
    async function pump() {
        if (pumping) return;
        pumping = true;
        clearTimeout(timer);
        const say = [];
        let stuck = false;
        const work = async () => {
            const elsewhere = await openElsewhere();
            for (const n of (await entries()).filter((x) => x.state === 'waiting' && !calls.has(x.id) && !elsewhere(x))) {
                if (gone.has(n.id) || calls.has(n.id)) continue;   // meanwhile
                const said = setTimeout(draw, 500);   // "Being saved...", unless it is only a moment
                const a = await send(n);
                clearTimeout(said);
                if (a.ok || a.no) told();
                if (a.stopped) continue;
                if (a.ok) {
                    if (drop(n.id)) say.push(...a.say);   // (still there? then no new page, which would send it again)
                } else if (a.no || (a.crashed && n.tried > 2)) {
                    await keep({ ...n, state: 'refused', open: '', why: a.no || t('Something went wrong on the server, so this could not be saved.') });
                    toast('error', t('Not saved: {what}', { what: n.what }));
                } else {
                    signedOut = a.login || '';
                    if (a.crashed) await keep({ ...n, tried: n.tried + 1 });
                    stuck = !a.login && !a.other;
                    break;
                }
            }
        };
        // (Not available: another tab is at it, or the page before this one is just being closed. Look again soon.)
        if (navigator.locks) await navigator.locks.request('finote-send-' + who, { ifAvailable: true }, (mine) => (mine ? work() : (stuck = true)));
        else await work();
        pumping = false;
        wait = stuck ? Math.min(300000, (wait || 1500) * 2) : 0;   // 3, 6, 12 ... seconds, at most 5 minutes
        if (stuck) later(wait);
        if (say.length) delivered(say); else draw();
    }

    // ---- The list on the page ----------------------------------------------------------
    let drawing = 0;
    let drawn = '';
    async function draw() {
        const mine = drawing += 1;
        const [list, elsewhere] = await Promise.all([entries(), openElsewhere()]);
        if (mine !== drawing) return;
        const here = openHere();
        const rows = list.filter((n) => !here.includes(n.id) && !elsewhere(n));
        let box = $('.notes');
        if (!rows.length) { box?.remove(); return; }
        const looks = JSON.stringify([signedOut, navigator.onLine, rows.map((n) => [n.id, n.at, n.state, n.why, calls.has(n.id)])]);
        if (box && looks === drawn) return;   // a button under a finger stays where it is
        drawn = looks;
        if (!box) {
            box = document.createElement('section');
            box.className = 'card notes';
            box.setAttribute('aria-label', t('Not saved yet'));
            $('#main').prepend(box);
        }
        box.replaceChildren(...rows.map(row));
    }
    function row(n) {
        const waiting = n.state === 'waiting';
        const el = document.createElement('div');
        el.className = 'notes__row' + (n.state === 'refused' ? ' is-refused' : '');
        el.innerHTML = '<i class="ti ti-' + (waiting ? 'cloud-up' : n.state === 'refused' ? 'alert-circle' : 'pencil') + '" aria-hidden="true"></i>'
            + '<div><strong></strong><span></span></div>'
            + '<button type="button" class="btn btn-soft btn-sm"></button>'
            + '<button type="button" class="btn btn-ghost btn-icon btn-sm"><i class="ti ti-trash" aria-hidden="true"></i></button>';
        $('strong', el).textContent = n.what;
        $('span', el).textContent = calls.has(n.id) ? t('Being saved…') : n.why ? n.why : !waiting ? t('Not saved yet')
            : signedOut ? t('Saved by itself after you sign in again') : silence('Saved by itself once you are connected', 'Saved by itself as soon as Finote answers');
        const [open, away] = $$('button', el);
        if (waiting && signedOut) {
            open.textContent = t('Sign in');
            open.addEventListener('click', () => location.assign(signedOut));
        } else {
            open.textContent = t(waiting || n.why ? 'Open' : 'Continue');
            open.addEventListener('click', () => { halt(n.id); resume(n); });
        }
        away.setAttribute('aria-label', t('Throw away'));
        away.addEventListener('click', () => F.confirmFirst(
            { confirm: t(waiting ? 'Throw away "{what}"? Finote stops trying to save it.' : 'Throw away "{what}"? It is not saved in Finote.', { what: n.what }), confirmLabel: t('Throw away') },
            () => { halt(n.id); throwAway(n.id); draw(); }));
        return el;
    }

    // ---- Writing something down on the offline screen (sw.js) ------------------------------
    // It needs the names of the accounts and categories (no amounts) and the key, in a form that can be
    // used but not read. Only on a device that stays signed in; the sign-in page deletes it again.
    async function book() {
        const key = await lock;
        if (!window.indexedDB) return;
        const from = $('#tx-account');
        if (!key || !from || !meta('remembered')) { indexedDB.deleteDatabase('finote'); return; }
        const decimals = JSON.parse(meta('currencies') || '{}');
        const options = (sel) => $$(sel + ' option').filter((o) => o.value);
        const mine = {
            who, key, url: addressOf(from.form),
            accounts: options('#tx-account').map((o) => [o.value, o.textContent.split(' · ').slice(0, -1).join(' · '), o.dataset.cur || 'IDR', decimals[o.dataset.cur]?.[2] || 0]),
            categories: options('#tx-category').map((o) => [o.value, o.dataset.type, o.textContent]),
        };
        const ask = indexedDB.open('finote', 1);
        ask.onupgradeneeded = () => ask.result.createObjectStore('book');
        ask.onsuccess = () => {
            const put = ask.result.transaction('book', 'readwrite');
            put.objectStore('book').put(mine, 'mine');
            put.oncomplete = () => ask.result.close();
        };
    }

    // ---- This page opens ------------------------------------------------------------------
    F.save = save;
    F.leave = leave;
    F.typedOnPage = typedOnPage;
    const standing = () => $$('form[data-note]').forEach((form) => { const s = live.get(form); if (!s?.typed && !s?.sending && !form.inert) begin(form); });
    standing();
    document.addEventListener('page:renewed', () => { standing(); book().catch(() => {}); });
    window.addEventListener('online', () => { wait = 0; if (document.hidden) later(4000); else pump(); });   // the page in view first
    window.addEventListener('offline', draw);
    window.addEventListener('storage', (e) => { if (e.key?.startsWith(itemOf(''))) draw(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) pump(); });
    window.addEventListener('pageshow', (e) => {   // "back" to a page as it was
        if (!e.persisted) return;
        if (left) location.reload(); else draw().then(pump);
    });

    try {
        const say = JSON.parse(sessionStorage.getItem('finote-say') || '[]');
        sessionStorage.removeItem('finote-say');
        say.forEach((m) => toast(m.type, m.message));
    } catch (e) { /* nothing to say */ }
    // Here to put a balance right first (tell() above): what was typed opens again after that, on the next page.
    const detour = /^#adjust-\d+$/.test(location.hash);
    F.openFromAddress();

    const since = Date.now();
    const back = performance.getEntriesByType('navigation')[0]?.type === 'back_forward';
    let wanted = /^#note-([0-9a-f]{32})$/.exec(location.hash)?.[1];
    if (wanted) history.replaceState(history.state, '', location.pathname + location.search);
    /**
     * Drafts whose page is gone: it was closed, loaded again or stopped by the phone. The newest one that has its form
     * here opens again; the others stand in the list. (After "back" all of them: who goes back may want to leave it.)
     */
    async function claim() {
        const [list, elsewhere] = await Promise.all([entries(), openElsewhere()]);
        const here = openHere();
        const cut = list.filter((n) => n.state === 'draft' && n.open && n.open !== page && !here.includes(n.id) && !elsewhere(n));
        const asked = list.find((x) => x.id === wanted);
        if (detour && !asked) { await draw(); pump(); return; }
        const start = Date.now() - since < 4000 && !back && !document.body.classList.contains('modal-open') && !typedOnPage();
        const n = asked || (start && cut.filter((x) => Date.now() - x.at < DAY / 2
            && (x.modal === 'tx-modal' || x.from === location.pathname + location.search)).pop());
        wanted = '';
        cut.filter((x) => x !== n).forEach((x) => keep({ ...x, open: '' }));
        if (n && !bring(n) && asked) noForm(n);
        await draw();
        pump();
    }
    lock.then((key) => key && items().forEach(([name, n]) => {   // nobody came back for it
        const old = n.at > Date.UTC(2026, 11, 1);   // (an even earlier date is one of a phone whose clock was wrong)
        if (old && Date.now() - n.at > (n.state === 'draft' ? 30 : 400) * DAY) put(name, null);
    }));
    claim();
    setTimeout(() => book().catch(() => { /* then the offline screen has no form */ }), 1500);
})();
