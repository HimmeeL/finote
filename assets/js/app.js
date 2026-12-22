/* =============================================================================
   Finote shared UI behaviour (no framework).

   Markup contracts used by every page:
   - <button data-open="modal-id" data-fill='{"name":"value"}' data-title="Edit">  opens a modal,
       resets its form, then fills fields by name (input/select/textarea/radio/checkbox).
       data-title replaces the text of [data-modal-title] inside the modal.
   - [data-close]                       closes the nearest modal
   - <form data-confirm="Delete this?" data-confirm-label="Delete" data-confirm-tone="danger|primary">
   - <input data-money>                 live thousand separators (1.250.000); with data-cur="USDC" also
                                          decimals (setCurrency() switches it, prefix included)
   - <select data-currency-for="name">  the money field called "name" follows the chosen currency
   - [data-new-only] / [data-when-new]  usable / shown only while the form makes something new (id empty)
   - <select data-autosubmit>           submits its form on change
   - <button data-copy="field-id">      copies that input's text (toast "Copied.")
   - <div class="dropdown"><button data-dropdown>..</button><div class="dropdown__menu">..</div></div>
   - [data-tx-form]                     expense / income / transfer form (fields toggle by kind)
   - window.Finote.toast(type, message) / Finote.rp(n) / Finote.rpShort(n) / Finote.money(n, 'USDC') / Finote.parseRp(s)
   - Finote.t('English text', {name: value})  the text in the chosen language (from #finote-i18n)
   ============================================================================= */
(function () {
    'use strict';

    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const csrf = () => $('meta[name="csrf-token"]')?.content || '';
    const base = () => $('meta[name="base-url"]')?.content || '/';

    // ---- Texts in the chosen language ---------------------------------------
    // The page carries the translations this script needs as JSON (only when the language isn't
    // English); a text that isn't there stays in English.
    let dict = {};
    try {
        dict = JSON.parse(document.getElementById('finote-i18n')?.textContent || '{}') || {};
    } catch (e) {
        dict = {};
    }
    function t(text, vars) {
        let s = Object.prototype.hasOwnProperty.call(dict, text) && dict[text] ? String(dict[text]) : text;
        if (vars) {
            Object.keys(vars).forEach((k) => { s = s.split('{' + k + '}').join(String(vars[k])); });
        }
        return s;
    }

    // ---- Money formatting ---------------------------------------------------
    const nf = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
    function rp(n) {
        const v = Math.round(Number(n) || 0);
        return (v < 0 ? '-Rp ' : 'Rp ') + nf.format(Math.abs(v));
    }
    function rpShort(n) {
        const v = Number(n) || 0, a = Math.abs(v), s = v < 0 ? '-' : '';
        const f = (x) => (Math.round(x * 10) / 10).toString().replace('.', ',');
        if (a >= 1e12) return s + 'Rp ' + f(a / 1e12) + ' T';
        if (a >= 1e9) return s + 'Rp ' + f(a / 1e9) + ' M';
        if (a >= 1e6) return s + 'Rp ' + f(a / 1e6) + ' jt';
        if (a >= 1e3) return s + 'Rp ' + f(a / 1e3) + ' rb';
        return s + 'Rp ' + nf.format(a);
    }
    function parseRp(str) {
        const d = String(str ?? '').replace(/\D+/g, '');
        return d === '' ? 0 : parseInt(d.slice(0, 12), 10);
    }

    // Other currencies: [fewest decimals shown, most shown, most typed] per code, from CURRENCIES in
    // app/currency.php. Numbers are written the Indonesian way everywhere: 1.234,56.
    let CUR = {};
    try {
        CUR = JSON.parse($('meta[name="currencies"]')?.content || '{}') || {};
    } catch (e) {
        CUR = {};
    }
    const curOf = (input) => (CUR[input.dataset.cur] ? input.dataset.cur : 'IDR');
    const dec = (n, min, max) => new Intl.NumberFormat('id-ID', { minimumFractionDigits: min, maximumFractionDigits: max }).format(Math.abs(n));
    /** The bare number as it stands in a field, with every decimal that counts. */
    const plain = (n, cur) => (cur === 'IDR' ? nf.format(Math.round(Math.abs(n))) : dec(n, 0, CUR[cur][2]));
    /** For reading: "Rp 25.000", "US$ 12,50", "0,0125 BTC" (like cur_money() in PHP). */
    function money(n, cur) {
        if (!CUR[cur] || cur === 'IDR') return rp(n);
        const [min, max] = CUR[cur];
        const s = dec(n, min, n !== 0 && Number(Math.abs(n).toFixed(max)) === 0 ? 8 : max);
        return (n < 0 ? '-' : '') + (cur === 'USD' ? 'US$ ' + s : s + ' ' + cur);
    }
    /** A whole typed or pasted amount as a number, read like parse_amount() in PHP; null when it can't be. */
    function parseAmount(text, cur) {
        if (cur === 'IDR') return /\d/.test(text) ? parseRp(text) : null;
        const s = String(text ?? '').replace(/[^\d.,]+/g, '');
        if (!/\d/.test(s)) return null;
        const dots = s.split('.').length - 1, commas = s.split(',').length - 1;
        let sep = '';
        if (dots && commas) {
            sep = s.lastIndexOf('.') > s.lastIndexOf(',') ? '.' : ',';
            if (s.split(sep).length > 2) return null;
        } else if (dots && /^[1-9]\d{0,2}(\.\d{3})+$/.test(s)) {
            sep = '';
        } else if (dots + commas > 1) {
            return null;
        } else {
            sep = dots ? '.' : (commas ? ',' : '');
        }
        const at = sep ? s.lastIndexOf(sep) : s.length;
        const whole = s.slice(0, at).replace(/\D+/g, '');
        return whole.replace(/^0+/, '').length > 12 ? null : Number((whole || '0') + '.' + (s.slice(at).replace(/\D+/g, '') || '0'));
    }
    /** Make a money field take another currency: its prefix, its keyboard, and the number already in it. */
    function setCurrency(input, cur) {
        const was = curOf(input), now = CUR[cur] ? cur : 'IDR';
        const tag = input.closest('.input-money')?.querySelector('span');
        if (tag) tag.textContent = now === 'IDR' ? 'Rp' : (now === 'USD' ? 'US$' : now);
        input.closest('.input-money')?.classList.toggle('input-money--code', now !== 'IDR');
        input.inputMode = now === 'IDR' ? 'numeric' : 'decimal';
        if (was === now) return;
        const n = input.value === '' ? null : parseAmount(input.value, was);
        input.dataset.cur = now;
        input.value = n === null ? '' : plain(n, now);
    }

    /** Dollars and crypto while typing. ev: the input event (which key it was). */
    function formatForeignInput(input, cur, ev) {
        let text = input.value;
        let caret = input.selectionStart ?? text.length;
        const data = ev?.data || '';
        // One key; some phone keyboards send the whole word so far instead ("12.")
        const key = data.length === 1 ? data : (/Composition/.test(ev?.inputType || '') && /[.,]$/.test(data) ? data.slice(-1) : '');
        if (key === '.' || key === ',') {
            // The key just pressed is the decimal sign, whichever one this keyboard has. Only one counts.
            const rest = text.slice(0, caret - 1) + text.slice(caret);
            if (rest.includes(',')) { text = rest; caret -= 1; } else { text = text.slice(0, caret - 1) + ',' + text.slice(caret); }
        } else if (!key && !/^delete/.test(ev?.inputType || '')) {
            const n = parseAmount(text, cur);   // pasted, or filled in by the browser
            text = n === null ? '' : plain(n, cur);
            caret = text.length;
        }
        const comma = text.indexOf(',');
        const typed = (comma < 0 ? text : text.slice(0, comma)).replace(/\D+/g, '');
        const whole = typed.replace(/^0+(?=\d)/, '');
        const rest = comma < 0 ? '' : ',' + text.slice(comma).replace(/\D+/g, '').slice(0, CUR[cur][2]);
        const formatted = whole === '' && rest === '' ? '' : nf.format(parseInt(whole.slice(0, 12) || '0', 10)) + rest;
        if (formatted !== input.value) {
            input.value = formatted;
            // Behind the same digit (or comma) as before; leading zeros may have gone, or one been added
            let left = text.slice(0, caret).replace(/[^\d,]+/g, '').length - (typed.length - whole.length) + (typed === '' ? 1 : 0);
            let pos = 0;
            while (left > 0 && pos < formatted.length) { if (formatted[pos] !== '.') left -= 1; pos += 1; }
            try { input.setSelectionRange(pos, pos); } catch (e) { /* type=text only */ }
        }
    }

    function formatMoneyInput(input, ev) {
        if (curOf(input) !== 'IDR') return formatForeignInput(input, curOf(input), ev);
        const before = input.value;
        const caretFromEnd = before.length - (input.selectionStart ?? before.length);
        const digits = before.replace(/\D+/g, '').replace(/^0+(?=\d)/, '').slice(0, 12);
        const formatted = digits === '' ? '' : nf.format(parseInt(digits, 10));
        if (formatted !== before) {
            input.value = formatted;
            const pos = Math.max(0, formatted.length - caretFromEnd);
            try { input.setSelectionRange(pos, pos); } catch (e) { /* type=text only */ }
        }
    }
    document.addEventListener('input', (e) => {
        if (e.target.matches('input[data-money]')) formatMoneyInput(e.target, e);
    });

    // ---- Toasts ----------------------------------------------------------------
    const TOAST_ICONS = { success: 'circle-check', error: 'alert-circle', warning: 'alert-triangle', info: 'info-circle' };
    function toast(type, message) {
        const stack = $('#toast-stack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = 'toast toast--' + (TOAST_ICONS[type] ? type : 'info');
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');
        el.innerHTML = '<i class="ti ti-' + (TOAST_ICONS[type] || 'info-circle') + '" aria-hidden="true"></i><span></span>' +
            '<button type="button" class="toast__close" aria-label="' + t('Dismiss') + '"><i class="ti ti-x"></i></button>';
        el.querySelector('span').textContent = message;
        const close = () => { el.classList.add('is-leaving'); setTimeout(() => el.remove(), 200); };
        el.querySelector('.toast__close').addEventListener('click', close);
        stack.appendChild(el);
        setTimeout(close, type === 'error' ? 7000 : 4500);
    }

    // ---- Modals ----------------------------------------------------------------
    let lastFocus = null;
    function openModal(modal, trigger) {
        if (!modal) return;
        lastFocus = trigger || document.activeElement;
        const form = $('form', modal);
        if (form && !modal.hasAttribute('data-keep')) {
            form.reset();
            $$('[data-money]', form).forEach((i) => { if (i.defaultValue === '') i.value = ''; setCurrency(i, 'IDR'); });
            $$('input[type="date"][data-default-today]', form).forEach((i) => { i.value = localToday(); });
            $$('input[data-clear]', form).forEach((i) => { i.value = ''; });
        }
        if (trigger?.dataset.fill) {
            try { fillForm(modal, JSON.parse(trigger.dataset.fill)); } catch (e) { console.error('Bad data-fill', e); }
        }
        if (trigger?.dataset.title) {
            const t = $('[data-modal-title]', modal);
            if (t) t.textContent = trigger.dataset.title;
        }
        const making = !$('input[name="id"]', modal)?.value;
        $$('[data-new-only]', modal).forEach((el) => { el.disabled = !making; });
        $$('[data-when-new]', modal).forEach((el) => { el.hidden = !making; });
        modal.hidden = false;
        document.body.classList.add('modal-open');
        modal.dispatchEvent(new CustomEvent('modal:open', { detail: { trigger } }));
        const first = $('[autofocus], input:not([type="hidden"]):not([type="radio"]):not([disabled]), select, textarea', modal);
        setTimeout(() => first?.focus(), 30);
    }
    function closeModal(modal) {
        if (!modal || modal.hidden) return;
        modal.hidden = true;
        if (!$$('.modal').some((m) => !m.hidden)) document.body.classList.remove('modal-open');
        modal.dispatchEvent(new CustomEvent('modal:close'));
        lastFocus?.focus?.();
    }
    function fillForm(root, data) {
        Object.entries(data).forEach(([name, value]) => {
            const fields = $$('[name="' + CSS.escape(name) + '"]', root);
            if (name === 'cur') {   // the currency of this form's money fields
                $$('input[data-money]', root).forEach((i) => setCurrency(i, value));
                return;
            }
            if (!fields.length) {
                const textEl = $('[data-text="' + CSS.escape(name) + '"]', root);
                if (textEl) textEl.textContent = value ?? '';
                return;
            }
            fields.forEach((f) => {
                if (f.type === 'radio') f.checked = String(f.value) === String(value);
                else if (f.type === 'checkbox') f.checked = Array.isArray(value) ? value.map(String).includes(f.value) : !!value && value !== '0';
                else if (f.matches('[data-money]')) { f.value = value === '' || value == null ? '' : plain(Number(value), curOf(f)); }
                else f.value = value ?? '';
                f.dispatchEvent(new Event('change', { bubbles: true }));
            });
        });
    }
    function localToday() {
        const d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    document.addEventListener('click', (e) => {
        const opener = e.target.closest('[data-open]');
        if (opener) {
            e.preventDefault();
            closeDropdowns();
            openModal(document.getElementById(opener.dataset.open), opener);
            return;
        }
        const closer = e.target.closest('[data-close]');
        if (closer) {
            e.preventDefault();
            closeModal(closer.closest('.modal'));
            return;
        }
        if (e.target.classList?.contains('modal')) closeModal(e.target);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const open = $$('.modal').filter((m) => !m.hidden).pop();
            if (open) closeModal(open);
            closeDropdowns();
            closeSidebar();
        }
    });

    // ---- Confirm dialog for destructive forms -------------------------------
    let pendingForm = null;
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (form.matches('[data-confirm]') && !form.dataset.confirmed) {
            e.preventDefault();
            pendingForm = form;
            const m = $('#confirm-modal');
            $('[data-confirm-text]', m).textContent = form.dataset.confirm;
            const title = form.dataset.confirmTitle || t(form.dataset.confirmTone === 'primary' ? 'Please confirm' : 'Are you sure?');
            $('#confirm-title', m).textContent = title;
            const ok = $('[data-confirm-ok]', m);
            ok.textContent = form.dataset.confirmLabel || t('Delete');
            ok.className = 'btn ' + (form.dataset.confirmTone === 'primary' ? 'btn-primary' : 'btn-danger');
            $('.confirm__icon', m).className = 'confirm__icon' + (form.dataset.confirmTone === 'primary' ? ' is-primary' : '');
            openModal(m);
            return;
        }
        // Prevent double submits (money must never be posted twice).
        if (!e.defaultPrevented) {
            const btn = e.submitter || $('[type="submit"]', form);
            if (btn && form.method.toLowerCase() === 'post') {
                setTimeout(() => { btn.disabled = true; btn.classList.add('is-loading'); }, 0);
            }
        }
    }, true);
    $('#confirm-modal [data-confirm-ok]')?.addEventListener('click', () => {
        if (!pendingForm) return;
        pendingForm.dataset.confirmed = '1';
        closeModal($('#confirm-modal'));
        if (pendingForm.requestSubmit) pendingForm.requestSubmit(); else pendingForm.submit();
        pendingForm = null;
    });

    // ---- Dropdowns -----------------------------------------------------------
    function closeDropdowns(except) {
        $$('.dropdown.is-open').forEach((d) => { if (d !== except) d.classList.remove('is-open'); });
    }
    document.addEventListener('click', (e) => {
        const t = e.target.closest('[data-dropdown]');
        if (t) {
            e.preventDefault();
            const dd = t.closest('.dropdown');
            closeDropdowns(dd);
            dd.classList.toggle('is-open');
            t.setAttribute('aria-expanded', dd.classList.contains('is-open'));
            return;
        }
        // A click outside closes every menu; so does choosing an item inside one
        // (e.g. the landing page menu on phones, which used to stay open over the section).
        if (!e.target.closest('.dropdown__menu') || e.target.closest('.dropdown__item')) closeDropdowns();
    });

    // ---- Auto-submit filters -------------------------------------------------
    document.addEventListener('change', (e) => {
        if (e.target.matches('[data-autosubmit]')) e.target.form?.submit();
    });

    // ---- Sidebar (mobile) ----------------------------------------------------
    const sidebar = $('#sidebar');
    function closeSidebar() { sidebar?.classList.remove('is-open'); }
    $$('[data-sidebar-open]').forEach((b) => b.addEventListener('click', () => sidebar?.classList.add('is-open')));
    $$('[data-sidebar-close]').forEach((b) => b.addEventListener('click', closeSidebar));

    // ---- Topbar shadow on scroll ---------------------------------------------
    const topbar = $('.topbar');
    if (topbar) {
        const onScroll = () => topbar.classList.toggle('is-scrolled', window.scrollY > 4);
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    }

    // ---- Page scrollbar (computers) -------------------------------------------
    // theme.css hides the browser's page scrollbar on computers, because it sits in
    // a plain strip ("box") down the right edge. This draws the same green pill
    // floating over the page instead, and it behaves like the normal bar: drag the
    // pill, or click above/below it to move one screen. Phones/tablets and Windows
    // contrast themes keep the browser's own bar. The media query is the one in
    // theme.css and is watched live, so a laptop switching to tablet mode (or a
    // contrast theme switched on) never ends up with two bars or with none.
    (function pageScrollbar() {
        if (!('ResizeObserver' in window)) return;
        const mq = window.matchMedia('(hover: hover) and (pointer: fine) and (forced-colors: none)');
        const root = document.documentElement;
        let bar = null;
        let thumb = null;
        let frame = 0;
        let drag = null;

        const measure = () => {
            const view = root.clientHeight;
            const full = root.scrollHeight;
            const track = bar.clientHeight;
            const least = 2.25 * (parseFloat(getComputedStyle(root).fontSize) || 16);   // 36px on a laptop
            const size = Math.min(track, Math.max(least, Math.round(track * view / Math.max(full, 1))));
            return { max: full - view, room: track - size, size };
        };
        const draw = () => {
            frame = 0;
            const m = measure();
            // Not a mouse/touchpad screen now, nothing to scroll, or a dialog locked the page.
            const off = !mq.matches || m.max < 2 || document.body.classList.contains('modal-open');
            bar.classList.toggle('is-off', off);
            if (off) return;
            const at = Math.min(1, Math.max(0, window.scrollY / m.max));
            thumb.style.height = m.size + 'px';
            thumb.style.transform = 'translateY(' + Math.round(m.room * at) + 'px)';
        };
        const queue = () => { if (bar && !frame) frame = requestAnimationFrame(draw); };

        const build = () => {
            bar = document.createElement('div');
            thumb = document.createElement('div');
            bar.className = 'page-scroll is-off';
            bar.setAttribute('aria-hidden', 'true');
            thumb.className = 'page-scroll__thumb';
            bar.append(thumb);
            document.body.append(bar);
            window.addEventListener('scroll', queue, { passive: true });
            window.addEventListener('resize', queue);
            window.addEventListener('load', queue);
            window.addEventListener('pageshow', queue);
            new ResizeObserver(queue).observe(document.body);
            new MutationObserver(queue).observe(document.body, { attributes: true, attributeFilter: ['class'] });

            bar.addEventListener('pointerdown', (e) => {
                if (e.button !== 0) return;
                e.preventDefault();
                if (e.target !== thumb) {
                    // Track above/below the pill: one screen up or down, like the normal bar.
                    const up = e.clientY < thumb.getBoundingClientRect().top;
                    window.scrollBy({ top: (up ? -1 : 1) * Math.max(40, root.clientHeight - 60), behavior: 'smooth' });
                    return;
                }
                const m = measure();
                drag = { y: e.clientY, top: window.scrollY, per: m.room > 0 ? m.max / m.room : 0 };
                thumb.setPointerCapture(e.pointerId);
                bar.classList.add('is-dragging');
            });
            thumb.addEventListener('pointermove', (e) => {
                if (drag) window.scrollTo({ top: drag.top + (e.clientY - drag.y) * drag.per, behavior: 'instant' });
            });
            const stop = () => { drag = null; bar.classList.remove('is-dragging'); };
            thumb.addEventListener('pointerup', stop);
            thumb.addEventListener('pointercancel', stop);
            thumb.addEventListener('lostpointercapture', stop);
            // Using the bar is not a click on the page: open menus stay open.
            bar.addEventListener('click', (e) => e.stopPropagation());
            draw();
        };

        if (mq.matches) build();
        // Older Safari has no addEventListener on media queries; the pill just stays as built there.
        if (mq.addEventListener) mq.addEventListener('change', () => { if (!bar && mq.matches) build(); else queue(); });
    })();

    // ---- Transaction form: expense / income / transfer ----------------------
    function syncTxForm(form) {
        const kind = (form.querySelector('input[name="kind"]:checked') || {}).value || 'expense';
        $$('[data-show-for]', form).forEach((el) => {
            const show = el.dataset.showFor.split(' ').includes(kind);
            el.hidden = !show;
            $$('select, input', el).forEach((i) => { i.disabled = !show; });
        });
        const label = $('[data-account-label]', form);
        if (label) label.textContent = t(kind === 'transfer' ? 'From account' : 'Account');
        const cat = $('select[name="category_id"]', form);
        if (cat) {
            let valid = false;
            $$('option[data-type]', cat).forEach((o) => {
                o.hidden = o.dataset.type !== kind;
                o.disabled = o.hidden;
                if (!o.hidden && o.selected) valid = true;
            });
            if (!valid && cat.value !== '') cat.value = '';
        }
        syncTxCurrency(form);
    }

    /** The amount and fee are in the account's currency; a transfer to another currency also asks what arrives. */
    function syncTxCurrency(form) {
        const field = (name) => form.querySelector('[name="' + name + '"]');
        const side = (name) => {
            const o = field(name)?.selectedOptions[0];
            const cur = o?.dataset.cur || 'IDR';
            return { chosen: !!o?.value, cur, rate: cur === 'IDR' ? 1 : Number(o.dataset.rate) || 0 };
        };
        const from = side('account_id'), to = side('to_account_id'), amount = field('amount');
        setCurrency(amount, from.cur);
        if (field('fee')) setCurrency(field('fee'), from.cur);
        const chips = $('.chips', amount.closest('.field'));
        if (chips) chips.hidden = from.cur !== 'IDR';
        const n = parseAmount(amount.value, from.cur) || 0;

        const box = $('[data-received]', form);
        const kind = (form.querySelector('input[name="kind"]:checked') || {}).value;
        const across = !!box && kind === 'transfer' && from.chosen && to.chosen && from.cur !== to.cur;
        if (box) {
            const got = field('received');
            box.hidden = !across;
            got.disabled = !across;
            got.required = across;
            setCurrency(got, to.cur);
            const est = across && to.rate ? n * from.rate / to.rate : 0;
            const chip = $('[data-use-rate]', box);
            chip.hidden = !(est > 0);
            chip.dataset.useRate = est > 0 ? est.toFixed(to.cur === 'IDR' ? 0 : CUR[to.cur][1]) : '';
            chip.textContent = est > 0 ? t('At today\'s rate: {amount}', { amount: money(Number(chip.dataset.useRate), to.cur) }) : '';
        }
        const hint = $('[data-rp-hint]', form);
        if (hint) {
            hint.hidden = across || from.cur === 'IDR' || !(n > 0) || !from.rate;
            hint.textContent = hint.hidden ? '' : '≈ ' + rp(n * from.rate);
        }
    }
    document.addEventListener('change', (e) => {
        const form = e.target.closest('[data-tx-form]');
        if (form && e.target.name === 'kind') syncTxForm(form);
        else if (form && /account_id$/.test(e.target.name)) syncTxCurrency(form);
        if (e.target.matches('[data-currency-for]')) {
            const money = e.target.form.querySelector('[name="' + CSS.escape(e.target.dataset.currencyFor) + '"]');
            if (money) setCurrency(money, e.target.value);
        }
    });
    document.addEventListener('input', (e) => {
        const form = e.target.name === 'amount' && e.target.closest('[data-tx-form]');
        if (form) syncTxCurrency(form);
    });
    document.addEventListener('click', (e) => {
        const chip = e.target.closest('[data-use-rate]');
        const got = chip && chip.closest('.field').querySelector('input[data-money]');
        if (!got) return;
        got.value = plain(Number(chip.dataset.useRate), curOf(got));
        got.focus();
    });
    document.addEventListener('modal:open', (e) => {
        const form = $('[data-tx-form]', e.target);
        if (form) syncTxForm(form);
    }, true);
    $$('[data-tx-form]').forEach(syncTxForm);
    document.addEventListener('click', (e) => {
        const chip = e.target.closest('[data-quick-amount]');
        if (!chip) return;
        const input = chip.closest('.field').querySelector('input[data-money]');
        input.value = nf.format(parseRp(input.value) + parseInt(chip.dataset.quickAmount, 10));
        input.focus();
    });

    // ---- Keyboard shortcut: "n" opens the quick-add form ----------------------
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'n' || e.ctrlKey || e.metaKey || e.altKey) return;
        if (e.target.closest('input, textarea, select, [contenteditable]')) return;
        if ($$('.modal').some((m) => !m.hidden)) return;
        const m = document.getElementById('tx-modal');
        if (m) { e.preventDefault(); openModal(m, $('.fab')); }
    });

    // ---- Password show/hide + strength meter ---------------------------------
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-toggle-password]');
        if (!b) return;
        const input = b.parentElement.querySelector('input');
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        b.innerHTML = '<i class="ti ti-' + (show ? 'eye-off' : 'eye') + '"></i>';
        b.setAttribute('aria-label', t(show ? 'Hide password' : 'Show password'));
    });
    document.addEventListener('input', (e) => {
        if (!e.target.matches('[data-strength]')) return;
        const meter = document.getElementById(e.target.dataset.strength);
        if (!meter) return;
        const v = e.target.value;
        let s = 0;
        if (v.length >= 8) s++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
        if (/\d/.test(v)) s++;
        if (/[^A-Za-z0-9]/.test(v) || v.length >= 12) s++;
        meter.dataset.level = v ? Math.max(1, s) : 0;
        const label = meter.parentElement.querySelector('[data-strength-label]');
        if (label) label.textContent = v ? t(['Weak', 'Weak', 'Fair', 'Good', 'Strong'][s]) : '';
    });

    // ---- Copy buttons: <button data-copy="field-id"> copies that field's text -------
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-copy]');
        const field = btn && document.getElementById(btn.dataset.copy);
        if (!field) return;
        const copied = () => toast('success', t('Copied.'));
        const byHand = () => { field.focus(); field.select(); };   // still selected for Ctrl+C
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(field.value).then(copied, byHand);
        } else {
            byHand();
            try { if (document.execCommand('copy')) copied(); } catch (_) { /* selected: copy by hand */ }
        }
    });

    // ---- Tab bars that scroll sideways (phones): the chosen tab is in view -----------
    const showTabs = () => $$('.tabs').forEach((bar) => {
        const on = $('.tab.is-active', bar);
        if (!on || bar.scrollWidth <= bar.clientWidth) return;
        const b = bar.getBoundingClientRect();
        const a = on.getBoundingClientRect();
        bar.scrollLeft += (a.left + a.width / 2) - (b.left + b.width / 2);
    });
    showTabs();
    document.fonts?.ready.then(showTabs);   // the names get their real width with the font

    // ---- Print buttons (no inline onclick: the CSP blocks inline handlers) --------
    document.addEventListener('click', (e) => {
        if (e.target.closest('[data-print]')) window.print();
    });

    // ---- Fields that appear only when another field changes ------------------------
    //   <div data-reveal-for="p-email" hidden> ... </div>  shows (and requires) its input
    //   once the input #p-email no longer holds its original value.
    const syncReveal = (box) => {
        const src = document.getElementById(box.dataset.revealFor);
        if (!src) return;
        const changed = src.value.trim().toLowerCase() !== src.defaultValue.trim().toLowerCase();
        box.hidden = !changed;
        box.querySelectorAll('input').forEach((i) => { i.required = changed; });
    };
    $$('[data-reveal-for]').forEach(syncReveal);
    document.addEventListener('input', (e) => {
        if (!e.target.id) return;
        $$('[data-reveal-for="' + CSS.escape(e.target.id) + '"]').forEach(syncReveal);
    });

    // ---- Flash messages from PHP ---------------------------------------------
    (window.FINOTE_FLASH || []).forEach((f) => toast(f.type, f.message));

    window.Finote = { toast, rp, rpShort, money, parseRp, openModal, closeModal, fillForm, csrf, base, t, $, $$ };
})();
