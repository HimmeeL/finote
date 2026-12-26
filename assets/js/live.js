/* =============================================================================
   The page changes in place. Nothing is loaded again after something was saved, changed or deleted,
   and what is saved on another device, in another tab or by an AI app appears by itself.

   Finote.renew(to)   asks the server for this page once more and changes only what is different in it.
                      The rest stays as it is: how far it is scrolled, what is typed, what is open.
                      Resolves to how many places changed. to: another address of the same page.
   page:renewed       sent to document afterwards, for scripts that draw something themselves.
                      detail.changed: the elements that are new or different; detail.theme: light <-> dark.

   How: "server" is the page as the server sent it last (Finote.sent: a copy from before any script
   touched it), "now" the one it sends today. What differs between these two is done to the page on the
   screen, which scripts and people have changed in the meantime. So it always ends up with what a fresh
   page would show, and nowhere is written down which figure depends on what. data-key names an element
   that has no id, so that a row or a card that moves or changes is still known as the same one.

   Elsewhere: while somebody looks at the page it asks changes.php every few seconds whether anything of
   this account has changed, and renews itself when it has.

   When this can't be done (another page, another account or language, a new version of Finote), the page
   is loaded as usual.
   ============================================================================= */
(function () {
    'use strict';

    const F = window.Finote;
    if (!F?.sent) return;   // only the app's own pages
    const { $, $$, t, toast, base, own, every, CALM } = F;
    const root = document.documentElement;
    const meta = (name, page = document) => $('meta[name="' + name + '"]', page.head)?.content || '';

    // ---- Two pages of the server, compared -----------------------------------------------
    let server = F.sent.body;
    const alive = new WeakMap();   // an element or text the server sent -> the one on the screen
    const know = (copy, nodes) => every(copy).forEach((n, i) => alive.set(n, nodes[i]));
    let changed = null;            // what is new or different (elements)
    let fresh = null;              // the new ones
    let texts = null;              // where a text is another one now
    let left = false;              // an open dialog was left as it was

    const BLANK = /^[ \t\r\n\f]*$/;
    /** What counts in an element: not its scripts (or what stands there for want of them), and not the line breaks between its parts. */
    const parts = (el) => Array.from(el.childNodes).filter((n) => (n.nodeType === 1 ? !/SCRIPT$/.test(n.nodeName) : n.nodeType === 3 && !BLANK.test(n.data)));
    const named = (n) => (n.nodeType === 1 ? n.id || n.dataset.key || n.getAttribute('href') || (n.nodeName === 'OPTION' && n.value) || '' : '');
    const kind = (n) => (n.nodeType === 1 ? n.nodeName + '.' + (n.getAttribute('class') || '').trim().split(/\s+/)[0] : 'text');
    /** How sure it is that these two are the same one; 0: they are not. */
    function alike(a, b) {
        if (a.isEqualNode(b)) return a.nodeType === 1 ? 6 : 2;
        return kind(a) !== kind(b) || named(a) !== named(b) ? 0 : named(a) ? 5 : 1;
    }

    /** Which of the new ones is which of the old ones, in their order: [old, new], [old, null] (gone) or [null, new]. */
    function pairUp(a, b) {
        const short = Math.min(a.length, b.length);
        let head = 0, tail = 0;
        while (head < short && a[head].isEqualNode(b[head])) head += 1;
        while (tail < short - head && a[a.length - 1 - tail].isEqualNode(b[b.length - 1 - tail])) tail += 1;
        const x = a.slice(head, a.length - tail), y = b.slice(head, b.length - tail);
        const pairs = a.slice(0, head).map((n, i) => [n, b[i]]);
        // In between: the way to line them up that keeps the most (as when two texts are compared)
        const best = Array.from({ length: x.length + 1 }, () => new Uint32Array(y.length + 1));
        const same = x.map(() => new Uint8Array(y.length));
        const many = x.length * y.length > 60000;   // then only those with a name
        for (let i = x.length - 1; i >= 0; i -= 1) {
            for (let j = y.length - 1; j >= 0; j -= 1) {
                same[i][j] = many ? (named(x[i]) && named(x[i]) === named(y[j]) ? 5 : 0) : alike(x[i], y[j]);
                best[i][j] = Math.max(best[i + 1][j], best[i][j + 1], same[i][j] && same[i][j] + best[i + 1][j + 1]);
            }
        }
        let i = 0, j = 0;
        while (i < x.length || j < y.length) {
            if (i < x.length && j < y.length && same[i][j] && best[i][j] === same[i][j] + best[i + 1][j + 1]) pairs.push([x[i++], y[j++]]);
            else if (j < y.length && (i === x.length || best[i][j] === best[i][j + 1])) pairs.push([null, y[j++]]);
            else pairs.push([x[i++], null]);
        }
        return pairs.concat(a.slice(a.length - tail).map((n, k) => [n, b[b.length - tail + k]]));
    }

    // ---- What differs, done to the page on the screen -----------------------------------------
    const words = (s) => (s || '').split(/\s+/).filter(Boolean);
    function attributes(was, now, el) {
        new Set([...was.getAttributeNames(), ...now.getAttributeNames()]).forEach((name) => {
            const before = was.getAttribute(name), after = now.getAttribute(name);
            if (before === after) return;
            changed.add(el);
            if (name === 'class') {   // (scripts add their own to these)
                const had = words(before), has = words(after);
                el.classList.remove(...had.filter((c) => !has.includes(c)));
                el.classList.add(...has.filter((c) => !had.includes(c)));
            } else if (name === 'style') {
                new Set([...was.style, ...now.style]).forEach((p) => {
                    const value = now.style.getPropertyValue(p);
                    if (value !== was.style.getPropertyValue(p)) el.style.setProperty(p, value);   // ('' takes it away)
                });
            } else if (after === null) {
                el.removeAttribute(name);
            } else {
                el.setAttribute(name, after);
            }
        });
    }
    function bring(now) {
        const node = document.importNode(now, true);
        know(now, every(node));
        if (node.nodeType === 1) $$('script', node).forEach((s) => s.remove());
        return node;
    }
    function element(was, now, el) {
        alive.set(now, el);
        attributes(was, now, el);
        const a = parts(was), pairs = pairUp(a, parts(now));
        const there = (n) => { const node = n && alive.get(n); return node?.parentNode === el ? node : null; };
        const differs = pairs.some(([x, y]) => !x || !y || !x.isEqualNode(y));
        if (differs && a.some((n) => n.nodeType === 3 && !there(n))) {   // a script wrote something else there: then all of it anew
            el.replaceChildren(...parts(now).map(bring));
            changed.add(el);
            texts.add(el);
            return;
        }
        let last = null;   // the next one comes after this one
        pairs.forEach(([x, y], i) => {
            const here = there(x);
            if (!y) {
                if (here) { here.remove(); changed.add(el); }
                return;
            }
            if (!x) {
                const node = bring(y), next = last ? null : pairs.slice(i + 1).map(([n]) => there(n)).find(Boolean);
                if (last) last.after(node); else if (next) next.before(node); else el.append(node);
                if (y.previousSibling?.nodeType === 3 && BLANK.test(y.previousSibling.data)) node.before(' ');   // (between two words it counts)
                if (node.nodeType === 1) { changed.add(node); fresh.add(node); } else { changed.add(el); texts.add(el); }
                last = node;
                return;
            }
            if (x.isEqualNode(y)) {
                y.replaceWith(x);   // what is known about it stays known
            } else if (y.nodeType === 3) {
                alive.set(y, here);
                here.data = y.data;
                changed.add(el);
                texts.add(el);
            } else if (alive.get(x).matches('.modal:not([hidden])')) {
                y.replaceWith(x);   // somebody is in there: once it is closed
                left = true;
            } else {
                element(x, y, alive.get(x));   // (also when a script took it off the page: it may come back)
            }
            last = here || last;
        });
    }
    function head(now) {
        document.title = now.title;
        const all = (page) => new Map($$('meta[name]', page.head).map((m) => [m.name, m]));
        const had = all(document), has = all(now);
        has.forEach((m, name) => { if (!had.has(name)) document.head.append(document.importNode(m, true)); else if (had.get(name).content !== m.content) had.get(name).content = m.content; });
        had.forEach((m, name) => { if (!has.has(name)) m.remove(); });
        root.dataset.theme = now.documentElement.dataset.theme;
        F.keep('finote-theme', root.dataset.theme);
    }

    // ---- So that the eye can follow -------------------------------------------------------------
    // What stays slides to its new place, a figure that is another one fades in, and new rows shine for a moment.
    const BLOCKS = '.page > *, .card, .callout, .list-group__head, .list-row, tbody tr';
    const places = () => new Map($$(BLOCKS, $('#main')).map((el) => [el, el.getBoundingClientRect()]).filter(([, r]) => r.height));
    function follow(before) {
        // Scrolled down: what stands at the top of the screen stays there, whatever comes or goes above it
        const view = window.innerHeight, bar = $('.topbar')?.getBoundingClientRect().bottom || 0;
        const held = window.scrollY > 4 && [...before].find(([el, r]) => r.top >= bar && r.top < view && el.isConnected && !el.matches('.page > .grid'));
        const by = held ? held[0].getBoundingClientRect().top - held[1].top : 0;
        if (Math.abs(by) >= 1) window.scrollBy({ top: by, behavior: 'instant' });
        if (CALM || document.hidden) return;

        const now = new Map([...before.keys()].filter((el) => el.isConnected).map((el) => [el, el.getBoundingClientRect()]));
        const off = (el) => { const a = before.get(el), b = now.get(el); return a && b ? [a.left - b.left, a.top - b.top] : [0, 0]; };
        const slides = [];
        now.forEach((b, el) => {
            const a = before.get(el);
            if ((b.bottom < 0 && a.bottom < 0) || (b.top > view && a.top > view)) return;
            let around = el.parentElement;
            while (around && !now.has(around)) around = around.parentElement;   // (it takes along what is in it)
            const [x, y] = off(el), [ax, ay] = around ? off(around) : [0, 0];
            if (Math.abs(x - ax) + Math.abs(y - ay) >= 1) slides.push([el, x - ax, y - ay]);
        });
        const how = { duration: 380, easing: 'cubic-bezier(.2, .8, .2, 1)' };
        slides.slice(0, 80).forEach(([el, x, y]) => el.animate([{ transform: 'translate(' + x + 'px,' + y + 'px)' }, { transform: 'none' }], how));

        const row = (el) => el.closest('.list-row, tbody tr');
        const inNew = (el) => { for (let n = el; n; n = n.parentElement) if (fresh.has(n)) return true; return false; };
        const other = new Set([...texts].filter((el) => !inNew(el)).map(row).filter(Boolean));
        [...[...fresh].filter((el) => el.matches('.list-row, tbody tr, .list-group')), ...(other.size < 4 ? other : [])].forEach((el) => el.classList.add('is-fresh'));
        [...fresh].filter((el) => el.matches('.card') && !el.matches('.page > *')).forEach((el) => el.animate([{ opacity: 0, transform: 'translateY(.75rem)' }, {}], how));
        const drawings = [...changed].map((el) => el.closest('svg')).filter((svg) => svg && !svg.matches('.gauge *'));   // (that one moves by itself)
        new Set([...texts, ...drawings].filter((el) => el.isConnected && !inNew(el) && !el.closest('[data-roll], .sr-only')).map((el) => el.closest('svg') || el))
            .forEach((el) => el.animate([{ opacity: .15 }, {}], { duration: 500, easing: 'ease-out' }));
    }
    document.addEventListener('animationend', (e) => { if (e.animationName === 'fresh') e.target.classList.remove('is-fresh'); });

    function change(now, effects) {
        F.still();   // a balance that is still rolling is there at once
        if (F.sent) { know(server, F.sent.nodes); F.sent = null; }
        const before = effects ? places() : null;
        const theme = root.dataset.theme !== now.documentElement.dataset.theme;
        root.style.overflowAnchor = 'none';   // (the browser would hold on to its place as well, and it would be twice)
        [changed, fresh, texts, left] = [new Set(), new Set(), new Set(), false];
        head(now);
        element(server, now.body, document.body);
        server = now.body;
        if (before) follow(before);
        requestAnimationFrame(() => requestAnimationFrame(() => { root.style.overflowAnchor = ''; }));
        document.dispatchEvent(new CustomEvent('page:renewed', { detail: { changed: [...changed], theme } }));
        return changed.size;
    }

    // ---- The page once more ------------------------------------------------------------------------
    /** Is there something in it that this page doesn't have: another version of Finote, or a script of its own? */
    function another(now) {
        const files = (page) => $$('link[rel="stylesheet"], script[src]', page).map((el) => el.getAttribute('href') || el.getAttribute('src'));
        const scripts = (page) => $$('script:not([src]):not([type])', page).map((s) => s.textContent);
        const had = new Set([...files(document), ...scripts(document)]);
        return [...files(now), ...scripts(now)].some((x) => !had.has(x));
    }
    async function fetchPage(address) {
        try {
            const r = await fetch(address, { cache: 'no-store', credentials: 'same-origin', signal: AbortSignal.timeout?.(20000) });
            const page = new DOMParser().parseFromString(await r.text(), 'text/html');
            if (!r.ok || !meta('base-url', page)) return null;   // asleep, broken, or not Finote at all (a hotel's Wi-Fi)
            F.heard(true);
            return { page, at: new URL(r.url || address) };
        } catch (e) {
            return null;
        }
    }

    let to = '';          // its address, when it is not the one of now
    let wanted = false;
    let mine = false;     // something was saved here: then it can't wait
    let later = false;    // a page has to be loaded, but somebody is in the middle of something here
    let going = false;
    let waiting = [];     // who wants to know
    let told = [];        // what was just said about it: a page that has to be loaded says it as well
    let misses = 0;
    let again = 0;
    let shown = Date.now();
    let over = false;     // signed out meanwhile: this page stays as it is
    function renew(address, aside = false, say = []) {
        if (address) to = address;
        wanted = true;
        mine = mine || !aside;
        told = told.concat(say);
        F.forgetAhead();   // pages that were asked for before this
        return new Promise((done) => { waiting.push(done); go(); });
    }
    const inUse = () => document.body.classList.contains('modal-open') || F.picking?.() || F.typedOnPage()
        || !!document.activeElement?.matches('textarea, select, input:not([type="radio"], [type="checkbox"])');
    const tab = () => $$('.tab.is-active').map((a) => a.getAttribute('href')).join();
    async function go() {
        if (going) return;
        going = true;
        clearTimeout(again);
        while (wanted && !over) {
            wanted = false;
            const asked = waiting, address = new URL(to || location.href, location.href), here = mine;
            waiting = [];
            mine = false;
            address.hash = '';
            if (here) F.loadingLine(true);
            const got = await fetchPage(address.href);
            if (here) F.loadingLine(false);
            if (!got) {   // what was saved is saved; the page follows as soon as there is an answer
                wanted = true;
                mine = mine || here;
                waiting = asked.concat(waiting);
                misses += 1;
                again = setTimeout(go, Math.min(300000, 1000 * 2 ** misses));
                break;
            }
            misses = 0;
            const { page, at } = got, who = meta('who', page);
            if (!who) { over = true; asked.forEach((done) => done(0)); break; }
            const say = F.flashes(page);
            if (who !== meta('who') || at.pathname !== location.pathname || page.documentElement.lang !== root.lang || another(page)) {
                later = !here && inUse();
                if (!later) { F.leave(at.href, told.concat(say)); break; }
                asked.forEach((done) => done(0));
                continue;
            }
            let count = 0;
            const view = tab();
            try {
                const dyes = root.dataset.theme !== page.documentElement.dataset.theme && !CALM && !document.hidden && document.startViewTransition;
                if (dyes) await document.startViewTransition(() => { count = change(page, false); }).updateCallbackDone;
                else count = change(page, true);
            } catch (e) {
                console.error('Finote: this page could not be changed in place', e);
                F.leave(at.href, told.concat(say));
                break;
            }
            if (at.search !== location.search) history.replaceState(history.state, '', at);
            if (tab() !== view) window.scrollTo({ top: 0, behavior: 'instant' });   // another tab than before: from its top
            to = '';
            told = [];
            shown = Date.now();
            say.forEach((m) => toast(m.type, m.message));
            asked.forEach((done) => done(count));
        }
        going = false;
    }
    F.renew = renew;
    document.addEventListener('modal:close', () => {
        if (!left && !later) return;
        left = later = false;
        renew('', true);
    }, true);
    window.addEventListener('online', () => { if (wanted) go(); });

    // ---- Changes from elsewhere --------------------------------------------------------------------
    const MINUTE = 60000;
    let touched = Date.now();
    let timer = 0;
    let fails = 0;
    let asking = false;
    const idle = () => Date.now() - touched;

    async function look() {
        if (F.quiet() && !await F.wake()) { fails += 1; return; }
        const seen = meta('seen'), saves = own.n;
        let a = null;
        try {
            const r = await fetch(base() + 'changes.php', { cache: 'no-store', credentials: 'omit', headers: { 'X-Finote-Seen': seen }, signal: AbortSignal.timeout?.(15000) });
            a = await r.json();
        } catch (e) { /* no answer: later */ }
        if (a?.finote !== 1) { fails += 1; return; }
        fails = 0;
        F.heard(true);
        if (own.on || own.n !== saves || going || wanted) return;   // this page itself has just saved something
        if (!a.changed && Date.now() - shown < 30 * MINUTE) return;   // (rates and outside balances grow old as well)
        const count = await renew('', true);
        const mark = (s) => s.split('-')[1];
        if (a.changed && meta('seen') === seen) fails = 4;   // (never round and round; or it has to wait)
        else if (count && mark(meta('seen')) !== mark(seen)) toast('info', t('Updated with what was just saved somewhere else.'));
    }
    async function ask() {
        if (asking) return;
        clearTimeout(timer);
        timer = 0;
        if (over || document.hidden || !meta('seen') || idle() > 120 * MINUTE) return;   // nobody is looking; see below
        asking = true;
        if (navigator.onLine !== false && !own.on && !going && !wanted) await look();
        asking = false;
        const pause = idle() < 15 * MINUTE && !navigator.connection?.saveData ? 5000 : 20000;
        timer = setTimeout(ask, fails ? Math.min(5 * MINUTE, pause * 2 ** fails) : pause);
    }
    const back = () => {
        touched = Date.now();
        if (wanted) go();
        ask();
    };
    ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart'].forEach((what) => document.addEventListener(what, () => {
        touched = Date.now();
        if (!timer && !asking) ask();
    }, { capture: true, passive: true }));
    document.addEventListener('visibilitychange', () => { if (!document.hidden) back(); });
    window.addEventListener('pageshow', (e) => { if (e.persisted) back(); });   // "back" to a page as it was
    window.addEventListener('online', back);
    // (a page the browser fetched ahead of the click may already be old)
    timer = setTimeout(ask, performance.getEntriesByType('navigation')[0]?.deliveryType === 'navigational-prefetch' ? 50 : 5000);
})();
