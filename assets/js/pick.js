/* =============================================================================
   Finote's own lists and calendar.

   A <select> or a date field stays what it is: it holds the value and is checked, kept and sent like any other
   field. Only what opens from it is Finote's instead of the browser's: a card beside the field, and on a phone a
   sheet from the bottom edge, like the dialogs. The date can still be typed into its field on a computer.

   - <option data-icon="cash" data-tone="lime">  an icon in its colour before the text (option_look() in PHP)
   - "BCA · Rp 1.250.000"                         what follows the last dot stands on the right
   - <select data-pick="code">                    "SGD · Singapore dollar": a short code, and beside it what it means
   - an empty option of a list that must be filled in ("Choose account") is left out, and so are hidden ones
   - ten or more can be searched
   - Finote.picking()                             one of them is open now

   Where this doesn't run, or doesn't notice that somebody wants to open the field, the browser's own list opens.
   ============================================================================= */
(function () {
    'use strict';

    const F = window.Finote;
    const { $, $$, t, onBack, offBack } = F;
    const root = document.documentElement;
    const SHEET = window.matchMedia('(max-width: 45em)');   // as in the style sheets: there a dialog is a sheet too
    const MANY = 10;
    let open = null;       // { field, box, veil, how: 'mouse' | 'touch' | 'keys', key(event), ... }
    let count = 0;
    let finger = false;    // the last thing pressed was pressed with a finger
    root.classList.add('has-pick');
    F.picking = () => !!open;

    /** make('button', { type: 'button' }, 'text', another) */
    function make(tag, attributes, ...inside) {
        const el = document.createElement(tag);
        Object.entries(attributes).forEach(([name, value]) => { if (value != null && value !== false) el.setAttribute(name, value === true ? '' : value); });
        el.append(...inside.filter(Boolean));
        return el;
    }
    const icon = (name) => make('i', { class: 'ti ti-' + name, 'aria-hidden': 'true' });
    const ours = (el) => {
        const field = el?.closest?.('select, input[type="date"]');
        return field && !field.disabled && !field.readOnly && !field.multiple ? field : null;
    };
    const nameOf = (field) => {
        const label = field.labels?.[0]?.cloneNode(true);
        label?.querySelectorAll('small').forEach((el) => el.remove());   // "(optional)"
        return (label?.textContent || field.getAttribute('aria-label') || '').trim();
    };
    /** Somebody chose something: the page hears of it as from the browser's own. */
    const said = (field) => ['input', 'change'].forEach((type) => field.dispatchEvent(new Event(type, { bubbles: true })));

    // ---- Opening, closing, and where it stands ------------------------------------------------
    function show(field, how) {
        close();
        const box = make('div', { class: 'pick', tabindex: '-1' },
            make('div', { class: 'pick__head' }, make('strong', {}, nameOf(field)),
                make('button', { type: 'button', class: 'btn btn-ghost btn-icon btn-sm', 'aria-label': t('Close'), 'data-pick-close': '' }, icon('x'))));
        open = { field, box, veil: make('div', { class: 'pick-veil', 'data-pick-close': '' }), how, id: 'pick-' + (count += 1), name: nameOf(field) };
        const modal = field.closest('.modal');
        const ready = field.matches('select') ? list() : calendar();
        box.addEventListener('wheel', (e) => {   // the page doesn't scroll away from under it
            const long = e.target.closest('.pick__list, .pick__calendar');
            if (!long || long.scrollHeight <= long.clientHeight) e.preventDefault();
        }, { passive: false });
        (modal || document.body).append(open.veil, box);
        if (!modal && SHEET.matches) document.body.classList.add('modal-open');   // the page behind it stands still
        field.classList.add('is-open');
        place();
        ready();
        onBack(box, close);
    }

    function close() {
        if (!open) return;
        const { field, box, veil, how } = open, inside = box.contains(document.activeElement);
        open = null;
        offBack(box);
        field.classList.remove('is-open');
        if (!$('.modal:not([hidden])')) document.body.classList.remove('modal-open');
        // With a finger the field gets no focus: an iPhone would open its own list then.
        if (inside) (how === 'touch' ? field.closest('.modal__dialog') : field)?.focus({ preventScroll: true });
        if (box.contains(document.activeElement)) document.activeElement.blur();
        [box, veil].forEach((el) => { el.classList.add('is-leaving'); setTimeout(() => el.remove(), 150); });
    }

    /** Under the field, or above it when there is more room; the style sheet places it on a phone. */
    function place() {
        const { field, box } = open, sheet = SHEET.matches;
        box.classList.toggle('pick--sheet', sheet);
        open.veil.classList.toggle('pick-veil--sheet', sheet);
        ['minWidth', 'maxHeight', 'left', 'top', 'bottom'].forEach((p) => { box.style[p] = ''; });
        if (sheet) return;
        const rem = parseFloat(getComputedStyle(root).fontSize), gap = .375 * rem, edge = .75 * rem;
        const at = field.getBoundingClientRect(), wide = root.clientWidth, high = window.innerHeight;
        const rows = field.matches('select');
        if (rows) box.style.minWidth = Math.min(Math.max(at.width, 15 * rem), wide - 2 * edge) + 'px';
        const most = rows ? 23 * rem : Infinity, needs = Math.min(box.offsetHeight, most);
        const enough = rows ? Math.min(needs, 15 * rem) : needs;   // a list can be a little shorter, a calendar can't
        const under = high - at.bottom - gap - edge, over = at.top - gap - edge;
        const up = enough > under && over > under, room = up ? over : under;
        const beside = room < (rows ? Math.min(enough, 13 * rem) : enough);   // a low window: over the field then, wherever there is room
        box.classList.toggle('pick--up', up && !beside);
        box.style.maxHeight = Math.min(most, beside ? high - 2 * edge : room) + 'px';
        if (beside) box.style.top = Math.max(edge, Math.min(at.bottom + gap, high - edge - Math.min(needs, high - 2 * edge))) + 'px';
        else if (up) box.style.bottom = high - at.top + gap + 'px';
        else box.style.top = at.bottom + gap + 'px';
        box.style.left = Math.max(edge, Math.min(at.left, wide - edge - box.offsetWidth)) + 'px';
    }

    // ---- A list -------------------------------------------------------------------------------
    const plain = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\u00a0/g, ' ').toLowerCase();

    function list() {
        const { field, box, how, id, name } = open;
        const options = [...field.options].filter((o) => !o.hidden && !o.disabled && !(o.value === '' && field.required));
        const tiles = options.some((o) => o.dataset.icon);
        const all = make('div', { class: 'pick__list' + (field.dataset.pick === 'code' ? ' pick__list--codes' : ''), role: 'listbox', id, 'aria-label': name, tabindex: '-1' });
        const none = make('p', { class: 'pick__none', role: 'status' });
        let group = null, into = all, on = null, typed = '', typedAt = 0;

        const rows = options.map((option, i) => {
            const its = option.parentElement.matches('optgroup') ? option.parentElement : null;
            if (its !== group) {
                group = its;
                into = its ? make('div', { class: 'pick__group', role: 'group', 'aria-label': its.label }, make('div', { class: 'pick__title', 'aria-hidden': 'true' }, its.label)) : all;
                if (its) all.append(into);
            }
            const dot = option.text.lastIndexOf(' · ');
            const more = dot < 0 ? '' : option.text.slice(dot + 3);
            const row = make('div', { class: 'pick__row', role: 'option', id: id + '-' + i, 'aria-selected': String(option.selected) },
                tiles && make('span', { class: 'icon-tile icon-tile--sm c-' + (option.dataset.tone || 'slate') }, icon(option.dataset.icon || 'circle-dashed')),
                make('span', { class: 'pick__name' }, dot < 0 ? option.text : option.text.slice(0, dot)),
                more && make('span', { class: 'pick__more' }, more), icon('check'));
            into.append(row);
            return { option, row, words: ' ' + plain(option.text) };
        });
        const search = rows.length < MANY ? null : make('input', {
            class: 'input', type: 'text', role: 'combobox', 'aria-expanded': 'true', 'aria-controls': id, 'aria-autocomplete': 'list',
            'aria-label': t('Search'), placeholder: t('Search'), autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false', enterkeyhint: 'done',
        });
        if (search) box.append(make('div', { class: 'input-icon pick__search' }, icon('search'), search));
        box.append(all, none);

        const seen = () => rows.filter((r) => !r.row.hidden);
        /** This one is the one Enter would choose. */
        function mark(r, follow) {
            on?.row.classList.remove('is-on');
            on = r || null;
            on?.row.classList.add('is-on');
            const holder = search || all;
            if (on) holder.setAttribute('aria-activedescendant', on.row.id); else holder.removeAttribute('aria-activedescendant');
            if (on && follow) {
                // (with the name of its group, when it is the first one in it)
                const top = on.row.matches('.pick__title + .pick__row') ? on.row.previousElementSibling.offsetTop : on.row.offsetTop;
                all.scrollTop = Math.min(top, Math.max(all.scrollTop, on.row.offsetTop + on.row.offsetHeight - all.clientHeight));
            }
        }
        function choose(r) {
            close();
            const option = r.option.isConnected ? r.option : [...field.options].find((o) => o.value === r.option.value);
            if (!option || option.selected) return;
            field.selectedIndex = option.index;
            said(field);
        }
        search?.addEventListener('input', () => {
            const want = plain(search.value.trim());
            rows.forEach((r) => { r.row.hidden = !r.words.includes(want); });
            $$('.pick__group', all).forEach((g) => { g.hidden = !$('.pick__row:not([hidden])', g); });
            const found = seen();
            none.textContent = found.length ? '' : t('Nothing found.');
            all.scrollTop = 0;
            mark(found.find((r) => r.words.includes(' ' + want)) || found[0], true);   // rather where a word starts with it
        });
        all.addEventListener('click', (e) => {
            const r = rows.find((x) => x.row.contains(e.target));
            if (r) choose(r);
        });
        all.addEventListener('pointermove', (e) => {
            const r = e.pointerType !== 'touch' && (e.movementX || e.movementY) && rows.find((x) => x.row.contains(e.target));
            if (r && r !== on) mark(r);
        });
        open.key = (e) => {
            const now = seen(), i = now.indexOf(on), typing = e.target === search;
            const to = { ArrowDown: i + 1, ArrowUp: i < 0 ? now.length - 1 : i - 1, PageDown: i + 7, PageUp: i - 7, ...(typing ? {} : { Home: 0, End: now.length - 1 }) }[e.key];
            if (e.altKey && e.key === 'ArrowUp') {
                close();
            } else if (to !== undefined) {
                mark(now[Math.max(0, Math.min(now.length - 1, to))], true);
            } else if (e.key === 'Enter' || (e.key === ' ' && !typing && Date.now() - typedAt > 700)) {
                if (on) choose(on);
            } else if (e.key === 'Tab') {
                if (on) choose(on); else close();
                return;   // and on to the next field, from this one
            } else if (!typing && e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
                // the first letters of what is looked for; the same letter again: the next one with it
                typed = Date.now() - typedAt > 700 ? plain(e.key) : typed + plain(e.key);
                typedAt = Date.now();
                const same = [...typed].every((c) => c === typed[0]), want = ' ' + (same ? typed[0] : typed);
                const round = [...now.slice(i + (same ? 1 : 0)), ...now];
                mark(round.find((r) => r.words.startsWith(want)) || on, true);
            } else {
                return;
            }
            e.preventDefault();
        };
        return () => {
            const chosen = rows.find((r) => r.option.selected);
            if (search && !SHEET.matches) all.style.height = all.offsetHeight + 'px';   // it doesn't shrink while somebody searches
            if (chosen) all.scrollTop = chosen.row.offsetTop - (all.clientHeight - chosen.row.offsetHeight) / 2;
            if (how !== 'touch') mark(chosen || rows[0]);
            (how === 'touch' ? all : search || all).focus({ preventScroll: true });
        };
    }

    // ---- The calendar ---------------------------------------------------------------------------
    // Days are texts as in the field ("2026-12-26") and counted in UTC, where every day has 24 hours.
    const isDay = (text) => /^\d{4}-\d\d-\d\d$/.test(text);
    const parts = (day) => day.split('-').map(Number);
    const dayAt = (y, m, d) => [String(y).padStart(4, '0'), String(m).padStart(2, '0'), String(d).padStart(2, '0')].join('-');
    const addDays = (day, n) => new Date(Date.parse(day + 'T00:00:00Z') + n * 86400000).toISOString().slice(0, 10);
    /** The same day of another month, or that month's last one. */
    const addMonths = (day, n) => {
        const [y, m, d] = parts(day), months = y * 12 + m - 1 + n, toY = Math.floor(months / 12), toM = months % 12 + 1;
        return dayAt(toY, toM, Math.min(d, new Date(Date.UTC(2000 + toY % 400, toM, 0)).getUTCDate()));
    };
    const today = () => { const d = new Date(); return dayAt(d.getFullYear(), d.getMonth() + 1, d.getDate()); };
    const say = (day, how) => new Intl.DateTimeFormat(root.lang === 'id' ? 'id-ID' : 'en-GB', { timeZone: 'UTC', ...how }).format(new Date(day + 'T00:00:00Z'));

    function calendar() {
        const { field, box, how, name } = open;
        const [min, max] = [field.min, field.max].map((d) => (isDay(d) ? d : ''));
        const allowed = (day) => !(min && day < min) && !(max && day > max);
        const within = (day) => (min && day < min ? min : max && day > max ? max : day);
        const body = make('div', { class: 'pick__calendar' });
        const chosen = () => (isDay(field.value) ? field.value : '');
        let at = chosen() || within(today());   // the day the keys are on; its month is the one that is shown
        let months = false;                     // the months of a year, to get far away quickly
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-label', name);
        box.append(body);

        const take = (day) => { close(); if (day !== field.value) { field.value = day; said(field); } };
        const button = (attributes, ...inside) => make('button', { type: 'button', ...attributes }, ...inside);
        function draw(focus) {
            const [y, m] = parts(at), step = months ? 12 : 1, now = today();
            const back = addMonths(at, -step), next = addMonths(at, step);
            const head = make('div', { class: 'pick__nav' },
                button({ class: 'btn btn-ghost btn-icon btn-sm', 'data-go': back, 'aria-label': t(months ? 'Previous year' : 'Previous month'), disabled: !!min && back.slice(0, months ? 4 : 7) < min.slice(0, months ? 4 : 7) }, icon('chevron-left')),
                button({ class: 'pick__month', 'data-months': '', 'aria-expanded': String(months) }, months ? String(y) : say(at, { month: 'long', year: 'numeric' }), icon('chevron-down')),
                button({ class: 'btn btn-ghost btn-icon btn-sm', 'data-go': next, 'aria-label': t(months ? 'Next year' : 'Next month'), disabled: !!max && next.slice(0, months ? 4 : 7) > max.slice(0, months ? 4 : 7) }, icon('chevron-right')));
            const grid = make('div', { class: months ? 'pick__months' : 'pick__days' });
            if (months) {
                for (let i = 1; i <= 12; i += 1) {
                    const first = dayAt(y, i, 1), last = addDays(addMonths(first, 1), -1);
                    grid.append(button({
                        class: 'pick__cell' + (now.startsWith(first.slice(0, 7)) ? ' is-today' : ''), 'data-month': within(addMonths(at, i - m)), tabindex: i === m ? '0' : '-1',
                        'aria-pressed': String(chosen().startsWith(first.slice(0, 7))), 'aria-label': say(first, { month: 'long', year: 'numeric' }), disabled: (!!min && last < min) || (!!max && first > max),
                    }, say(first, { month: 'short' })));
                }
            } else {
                const first = dayAt(y, m, 1), lead = (new Date(first + 'T00:00:00Z').getUTCDay() + 6) % 7;   // Monday first, as in Reports
                for (let i = 0; i < 7; i += 1) grid.append(make('span', { class: 'pick__weekday', 'aria-hidden': 'true' }, say(addDays('2024-01-01', i), { weekday: 'short' })));
                for (let i = 0; i < 42; i += 1) {
                    const day = addDays(first, i - lead);
                    grid.append(button({
                        class: 'pick__cell' + (day.slice(0, 7) === at.slice(0, 7) ? '' : ' is-other') + (day === now ? ' is-today' : ''), 'data-day': day, tabindex: day === at ? '0' : '-1',
                        'aria-pressed': String(day === chosen()), 'aria-current': day === now ? 'date' : null, 'aria-label': say(day, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }), disabled: !allowed(day),
                    }, String(parts(day)[2])));
                }
            }
            const quick = field.name === 'date' ? [['Today', now], ['Yesterday', addDays(now, -1)]] : [['Today', now], ['In a week', addDays(now, 7)], ['In a month', addMonths(now, 1)]];
            const foot = make('div', { class: 'chips pick__quick' }, ...quick.filter(([, day]) => allowed(day)).map(([text, day]) => button({ class: 'chip', 'data-day': day }, t(text))),
                !field.required && field.name !== 'date' && chosen() && button({ class: 'chip', 'data-day': '' }, t('No date')));
            const inside = body.contains(document.activeElement);
            body.replaceChildren(head, grid, foot);
            if (inside || focus) ($('[tabindex="0"]:not([disabled])', grid) || box).focus({ preventScroll: true });
        }
        body.addEventListener('click', (e) => {
            const b = e.target.closest('button');
            if (!b) return;
            if (b.dataset.day !== undefined) { take(b.dataset.day); return; }
            if (b.dataset.months !== undefined) months = !months;
            else if (b.dataset.month) { at = b.dataset.month; months = false; }
            else if (b.dataset.go) at = within(b.dataset.go);
            const same = b.dataset.go ? '[aria-label="' + b.getAttribute('aria-label') + '"]' : b.dataset.months !== undefined ? '[data-months]' : '';
            const had = document.activeElement === b;
            draw();
            if (had && same) $(same, body)?.focus({ preventScroll: true });   // (the button that was pressed keeps the focus)
        });
        open.key = (e) => {
            const on = document.activeElement;
            if (e.key === 'Tab') {   // it goes round in here
                const all = $$('button:not([disabled], [tabindex="-1"])', box).filter((b) => b.offsetWidth), i = all.indexOf(on);
                if (!all.length) return;
                all[(i + (e.shiftKey ? all.length - 1 : 1) + (i < 0 && e.shiftKey ? 1 : 0)) % all.length].focus({ preventScroll: true });
                e.preventDefault();
                return;
            }
            if (on !== box && !on?.matches('.pick__cell')) return;
            const weekday = (new Date(at + 'T00:00:00Z').getUTCDay() + 6) % 7;
            const to = months
                ? { ArrowLeft: [0, -1], ArrowRight: [0, 1], ArrowUp: [0, -3], ArrowDown: [0, 3], PageUp: [0, -12], PageDown: [0, 12] }[e.key]
                : { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [-7, 0], ArrowDown: [7, 0], Home: [-weekday, 0], End: [6 - weekday, 0], PageUp: [0, e.shiftKey ? -12 : -1], PageDown: [0, e.shiftKey ? 12 : 1] }[e.key];
            if (!to) return;
            at = within(to[1] ? addMonths(at, to[1]) : addDays(at, to[0]));
            draw(true);
            e.preventDefault();
        };
        open.typed = () => { if (chosen()) { at = chosen(); months = false; draw(); } };
        draw();
        return () => {
            if (how === 'keys') draw(true);
            else if (how === 'touch') box.focus({ preventScroll: true });   // (with the mouse the field has it: the date can be typed as well)
        };
    }

    // ---- What opens and closes them ----------------------------------------------------------------
    let taken = false;   // this press opened or closed one of them
    document.addEventListener('pointerdown', (e) => {
        finger = e.pointerType === 'touch';
        taken = false;
        if (!open || open.box.contains(e.target) || open.veil === e.target || ours(e.target) === open.field) return;
        close();
        taken = true;
    }, true);
    document.addEventListener('mousedown', (e) => {
        if (open?.box.contains(e.target)) {
            if (!e.target.closest('input')) e.preventDefault();   // the focus stays where it is
            return;
        }
        const field = e.button === 0 && ours(e.target);
        if (!field) return;
        const again = open?.field === field;
        taken = true;
        if (field.matches('select')) {
            e.preventDefault();   // the browser's own list stays away
            if (again) close(); else show(field, 'mouse');
        } else if (!again) {
            show(field, 'mouse');
        }
    }, true);

    // A finger: before the browser makes a click out of it, because on a phone its own list would come with that.
    let tap = null;
    document.addEventListener('touchstart', (e) => {
        const field = e.touches.length === 1 && ours(e.target);
        tap = field ? { field, x: e.touches[0].clientX, y: e.touches[0].clientY } : null;
    }, { capture: true, passive: true });
    document.addEventListener('touchend', (e) => {
        const at = e.changedTouches[0], was = tap;
        tap = null;
        if (!was || !e.cancelable || Math.hypot(at.clientX - was.x, at.clientY - was.y) > 10) return;
        e.preventDefault();
        if (open?.field === was.field) close(); else show(was.field, 'touch');
    }, { capture: true, passive: false });
    document.addEventListener('click', (e) => {
        if (e.target.closest?.('[data-pick-close]')) { close(); return; }
        // Beside a dialog, or on the field and let go on the sheet that came over it: that press was for the list,
        // it doesn't close the dialog with all that is typed in it.
        if (taken && e.target.matches?.('.modal')) { e.stopPropagation(); return; }
        const field = ours(e.target);
        if (field?.matches('input')) e.preventDefault();   // (Safari and Firefox open their calendar with the click)
        const named = finger && !field && ours(e.target.closest?.('label')?.control);
        if (named) { e.preventDefault(); show(named, 'touch'); }
    }, true);

    const opens = (e, field) => !e.ctrlKey && !e.metaKey
        && (e.key === 'F4' || e.key === ' ' || (/^Arrow(Up|Down)$/.test(e.key) && (e.altKey || field.matches('select'))));
    document.addEventListener('keydown', (e) => {
        if (open) {
            if (e.key === 'Escape') {   // only this, not the dialog it stands in
                close();
                e.preventDefault();
                e.stopPropagation();
            } else if (open.box.contains(e.target)) {
                e.stopPropagation();    // ("n" is a letter here)
                open.key(e);
            } else if (e.target === open.field && opens(e, open.field)) {   // from the date into its calendar
                e.preventDefault();
                show(open.field, 'keys');
            }
            return;
        }
        const field = ours(e.target);
        if (!field || !opens(e, field)) return;
        e.preventDefault();
        show(field, 'keys');
    }, true);

    document.addEventListener('input', (e) => { if (open?.field === e.target) open.typed?.(); });
    document.addEventListener('focusin', (e) => { if (open && e.target !== open.field && !open.box.contains(e.target)) close(); });
    document.addEventListener('focusout', (e) => {   // out of the date with the Tab key
        if (open?.field === e.target && e.relatedTarget && !open.box.contains(e.relatedTarget)) close();
    });
    document.addEventListener('submit', close, true);
    document.addEventListener('modal:close', close, true);
    document.addEventListener('page:renewed', () => { if (open && !open.field.isConnected) close(); });
    window.addEventListener('resize', () => { if (open) place(); });
    // The page or the dialog moves under it: it goes along, and away once its field is out of sight.
    document.addEventListener('scroll', (e) => {
        if (!open || open.box.contains(e.target) || SHEET.matches) return;
        const at = open.field.getBoundingClientRect(), around = open.field.closest('.modal__body')?.getBoundingClientRect();
        if (at.bottom < (around?.top ?? 0) || at.top > (around?.bottom ?? window.innerHeight)) close(); else place();
    }, { capture: true, passive: true });
})();
