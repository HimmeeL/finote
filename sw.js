/* =============================================================================
   Finote's service worker (registered by assets/js/app.js on the website).

   It stores no page and no cookie, and every page still comes from the server. It only steps in
   when a page cannot come:
   - the server is asleep (Render's free plan stops it after 15 minutes without visitors, and it
     needs up to a minute to start again): Finote's own "waking up" screen instead of Render's,
     which opens the page by itself as soon as the server answers;
   - there is no internet: Finote's own "no connection" screen instead of the browser's.
   On a device that stays signed in, both screens can take an expense or income ("Write it down
   now"). It is kept on the device, locked, and Finote's next page saves it (assets/js/forms.js).
   Forms (POST), files, the way back from Google, AI apps (MCP) and other sites never pass
   through it.

   To take it away again: replace this file by one whose "activate" calls
   self.registration.unregister(). Browsers look for a newer sw.js on every visit.
   ============================================================================= */
'use strict';

const BASE = new URL('./', self.location.href).pathname;   // "/" on the website
const NOT_MINE = /^(auth\/google\.php|download\.php|oauth\/|mcp(\.php|\/|$)|health\.php|\.well-known\/)/;
const PATIENCE = 4000;          // no answer after this long: the server is probably starting ...
const AWAKE_FOR = 10 * 60000;   // ... unless it answered less than 10 minutes ago

let heard = 0;    // when the server last answered (forgotten when the browser stops this worker)
let direct = 0;   // until then pages go straight to the server (the screen below asks for it)

self.addEventListener('install', (e) => {
    self.skipWaiting();
    // Styles, scripts and pictures don't need this worker: newer browsers then don't even ask it.
    try {
        e.waitUntil(e.addRoutes(['no-cors', 'cors', 'same-origin'].map((mode) => ({ condition: { requestMode: mode }, source: 'network' }))).catch(() => {}));
    } catch (_) { /* older browser: the "fetch" listener below lets them through */ }
});
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

self.addEventListener('message', (e) => {
    if (e.data === 'awake') heard = Date.now();
    if (e.data === 'direct') direct = Date.now() + 20000;
    e.ports[0]?.postMessage('ok');
});

self.addEventListener('fetch', (e) => {
    const r = e.request;
    if (r.mode !== 'navigate' || r.method !== 'GET' || Date.now() < direct) return;
    const url = new URL(r.url);
    if (url.origin !== self.location.origin || !url.pathname.startsWith(BASE) || NOT_MINE.test(url.pathname.slice(BASE.length))) return;
    e.respondWith(page(r));
});

async function page(request) {
    let timer = 0;
    const answer = fetch(request).catch(() => null);
    const late = new Promise((done) => {
        if (Date.now() - heard > AWAKE_FOR) timer = setTimeout(done, PATIENCE, 'late');
    });
    const got = await Promise.race([answer, late]);
    clearTimeout(timer);
    if (got === 'late') return screen('late');
    if (!got) return screen('offline');
    if (asleep(got)) return screen('asleep');
    heard = Date.now();
    return got;   // the server's own answer, whatever it is
}

/** Render's answers while Finote is not running: "wake-up pending" (503), "rate limited" (429) or "no deploy" (502). */
function asleep(response) {
    return response.status === 502 || response.status === 504
        || (response.status >= 400 && /hibernat/i.test(response.headers.get('x-render-routing') || ''));
}

/** kind: asleep | late (no answer yet) | offline. The page is made here, so it works without any server. */
function screen(kind) {
    const nonce = btoa(String.fromCharCode(...crypto.getRandomValues(new Uint8Array(18))));
    const html = PAGE.replaceAll('{nonce}', nonce).replace('{kind}', kind).replace('{base}', BASE);
    return new Response(html, {
        status: 503,
        headers: {
            'Content-Type': 'text/html; charset=utf-8',
            'Cache-Control': 'no-store',
            'Content-Security-Policy': "default-src 'none'; style-src 'nonce-" + nonce + "'; script-src 'nonce-" + nonce + "'; img-src data:; connect-src 'self'; frame-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options': 'nosniff',
            'Referrer-Policy': 'same-origin',
        },
    });
}

/*
 * The screen itself. Its language and light/dark come from this device (app.js leaves both in
 * localStorage; the language cookie is not readable by scripts).
 */
const PAGE = `<!doctype html>
<html lang="en" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#DCEBE3">
<meta name="robots" content="noindex">
<title>Finote</title>
<style nonce="{nonce}">
:root { --bg: #FBFDFB; --text: #17211C; --text-2: #546159; --card: rgba(255, 255, 255, .92); --out: #B92B31; --in: #1E7D41; --field: #fff; --pick: #fff; --sheet: #fff; --soft: #E2F1EA; --ink: #145A41; --over: #EEF2EE; --veil: rgba(20, 32, 26, .4); --line: #D5DFD8; --track: rgba(30, 127, 92, .16); --glow: rgba(150, 224, 188, .75), rgba(246, 203, 224, .8), rgba(214, 238, 160, .7); color-scheme: light; }
:root[data-theme="dark"] { --bg: #0D1411; --text: #E6EFE9; --text-2: #A8B8AE; --card: #16201B; --out: #FF9EA2; --in: #7FDDA6; --field: #1C2822; --pick: #2E4138; --sheet: #1B2721; --soft: rgba(61, 190, 139, .16); --ink: #84E2B9; --over: rgba(255, 255, 255, .07); --veil: rgba(0, 0, 0, .6); --line: #2E3D35; --track: rgba(61, 190, 139, .2); color-scheme: dark; }
* { box-sizing: border-box; }
html, body { height: 100%; margin: 0; overscroll-behavior: none; }
body { display: grid; place-items: center; min-height: 100%; height: auto; padding: 1.5rem; background: var(--bg); color: var(--text); font: 500 1rem/1.55 "Plus Jakarta Sans", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; text-align: center; -webkit-tap-highlight-color: transparent; }
body::before { content: ""; position: fixed; inset: 0; z-index: -1; background: radial-gradient(80vw 60vh at 0 0, rgba(150, 224, 188, .7), transparent 72%), radial-gradient(80vw 60vh at 100% 0, rgba(246, 203, 224, .75), transparent 72%), radial-gradient(90vw 60vh at 90% 100%, rgba(214, 238, 160, .65), transparent 72%); }
[data-theme="dark"] body::before { background: radial-gradient(80vw 60vh at 0 0, rgba(30, 127, 92, .32), transparent 72%), radial-gradient(80vw 60vh at 100% 0, rgba(226, 86, 155, .16), transparent 72%), radial-gradient(90vw 60vh at 90% 100%, rgba(143, 191, 47, .14), transparent 72%); }
main { width: 100%; max-width: 22rem; }
main ul { list-style: none; margin: .5rem 0 0; padding: 0; font-size: .875rem; font-weight: 700; overflow-wrap: anywhere; }
main .kept { margin-top: 1.625rem; font-size: .875rem; }
form { width: 100%; max-width: 26rem; padding: 1.375rem 1.25rem 1.25rem; border-radius: 1.75rem; background: var(--card); box-shadow: 0 1.5rem 3rem -1.75rem rgba(15, 60, 42, .5); text-align: left; }
form h1 { font-size: 1.25rem; }
form p { margin: .25rem 0 0; font-size: .875rem; }
form label { display: block; margin-top: .875rem; font-size: .8125rem; font-weight: 700; }
form small { color: var(--text-2); font-size: inherit; font-weight: 500; }
form :is(input:not([type="radio"]), select) { display: block; width: 100%; height: 3rem; margin-top: .375rem; padding: 0 .875rem; border: 1px solid var(--line); border-radius: 1rem; background: var(--field); color: inherit; font: inherit; font-size: 1rem; font-weight: 500; appearance: none; }
form select[name] { padding-right: 2.25rem; background: var(--field) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' fill='none' stroke='%23708078' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E") no-repeat right .75rem center / 1.125rem; }
form input[type="date"] { padding-right: 2.25rem; background: var(--field) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' fill='none' stroke='%23708078' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M4 7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2zM16 3v4M8 3v4M4 11h16'/%3E%3C/svg%3E") no-repeat right .75rem center / 1.125rem; }
form input[type="date"]::-webkit-calendar-picker-indicator { display: none; }
form input[type="date"]:focus::-webkit-datetime-edit-fields-wrapper { filter: hue-rotate(-52deg) saturate(.8); }   /* the browser marks the part that is typed in blue */
form input:placeholder-shown { text-overflow: ellipsis; }
form :is(select, input[type="date"]) { cursor: pointer; }
form :is(input, select):is(:focus, .is-open) { outline: none; border-color: #1E7F5C; box-shadow: 0 0 0 .1875rem rgba(30, 127, 92, .2); }
.money { position: relative; display: block; }
.money b { position: absolute; left: .875rem; top: 50%; transform: translateY(-50%); color: var(--text-2); }
form .money input[name] { height: 3.5rem; padding-left: 2.625rem; font-size: 1.375rem; font-weight: 700; }
form .money.is-code input[name] { padding-left: 4.5rem; }
.kinds, .two { display: flex; gap: .5rem; }
.kinds { margin-top: 1rem; padding: .25rem; gap: .25rem; border-radius: 99px; background: var(--track); }
.kinds label { flex: 1; margin: 0; }
.kinds input { position: absolute; opacity: 0; }
.kinds span { display: block; padding: .5625rem 0; border-radius: 99px; text-align: center; color: var(--text-2); }
.kinds input:checked + span { background: var(--pick); color: var(--out); }
.kinds [value="income"]:checked + span { color: var(--in); }
.kinds input:focus-visible + span { box-shadow: 0 0 0 .1875rem rgba(30, 127, 92, .3); }
.two { margin-top: 1.25rem; }
.two button { flex: 1; margin: 0; }
button.soft { background: var(--track); color: var(--text); }
main button + button { margin-left: .375rem; }
form p.why { color: var(--out); font-weight: 600; margin-top: .75rem; }
svg { display: block; width: 5rem; height: 5rem; margin: 0 auto 1.5rem; border-radius: 1.25rem; box-shadow: 0 1.5rem 2.5rem -1.25rem rgba(15, 92, 67, .7); animation: breathe 2.6s ease-in-out infinite; }
h1 { margin: 0; font-size: 1.375rem; font-weight: 800; letter-spacing: -.02em; line-height: 1.25; }
p { margin: .625rem 0 0; color: var(--text-2); text-wrap: pretty; }
.bar { height: .375rem; width: 11rem; margin: 1.625rem auto 0; border-radius: 99px; background: var(--track); overflow: hidden; }
.bar i { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #1E9A6B, #8FBF2F); transform-origin: 0 50%; animation: fill 55s cubic-bezier(.15, .6, .3, 1) both; }
.is-ready .bar i { animation: none; transition: transform .3s; transform: none; }
button { margin-top: 1.625rem; min-height: 2.875rem; padding: 0 1.5rem; border: 0; border-radius: 999px; background: linear-gradient(120deg, #17684B, #2B9470); color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
button:focus-visible { outline: .1875rem solid rgba(30, 127, 92, .45); outline-offset: .1875rem; }
button:active { transform: scale(.98); }
@media (max-height: 50rem) and (min-width: 30rem) {   /* a low window: everything in view */
    form { display: grid; grid-template-columns: 1fr 1fr; column-gap: .75rem; }
    form > * { grid-column: 1 / -1; min-width: 0; }
    form > label:nth-of-type(n + 2) { grid-column: auto; }
}
@media (pointer: fine) {   /* a computer, and even lower: a bar in Finote's colours, on the page's own background */
    html { overflow: hidden; }
    body { height: 100%; overflow: auto; }
    :is(body, .rows)::-webkit-scrollbar { width: .75rem; }
    :is(body, .rows)::-webkit-scrollbar-track { background: transparent; }
    :is(body, .rows)::-webkit-scrollbar-button { display: none; }
    :is(body, .rows)::-webkit-scrollbar-thumb { border: .1875rem solid transparent; border-radius: 99px; background: linear-gradient(180deg, rgba(30, 154, 107, .55), rgba(143, 191, 47, .5)) padding-box; }
    @supports not selector(::-webkit-scrollbar) { body, .rows { scrollbar-width: thin; scrollbar-color: rgba(30, 127, 92, .45) transparent; } }
}
/* What opens from a list or the date (see the script): a sheet from the bottom edge, in a wide window a card beside the field. */
#veil { position: fixed; inset: 0; z-index: 2; background: var(--veil); touch-action: none; animation: show .15s; }
#pick { position: fixed; z-index: 3; inset: auto 0 0; display: flex; flex-direction: column; max-height: min(36rem, 100vh - 1.5rem); padding: 0 .75rem calc(.875rem + env(safe-area-inset-bottom, 0px)); border-radius: 1.75rem 1.75rem 0 0; background: var(--sheet); box-shadow: 0 1.5rem 3.5rem -1rem rgba(15, 60, 42, .45); text-align: left; outline: none; animation: rise .26s cubic-bezier(.2, .8, .2, 1); }
#pick > div { display: flex; flex-direction: column; min-height: 0; }
#pick header { flex: none; display: flex; align-items: center; justify-content: space-between; padding: .75rem .125rem .375rem .5rem; font-size: 1.0625rem; font-weight: 800; }
#pick button { min-height: 0; margin: 0; padding: 0; background: none; color: inherit; }
#pick button:focus-visible { outline: .125rem solid #3DBE8B; outline-offset: -.125rem; }
#pick button:active { transform: none; }
#pick .sign { flex: none; width: 2.5rem; height: 2.5rem; background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' fill='none' stroke='%23708078' stroke-width='2.25' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M18 6 6 18M6 6l12 12'/%3E%3C/svg%3E") no-repeat center / 1.25rem; }
#pick .sign.is-back, #pick .sign.is-next { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' fill='none' stroke='%23708078' stroke-width='2.25' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m9 6 6 6-6 6'/%3E%3C/svg%3E"); }
#pick .sign.is-back { transform: scaleX(-1); }
.rows { position: relative; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
@media (pointer: coarse) { .rows { scrollbar-width: none; } .rows::-webkit-scrollbar { display: none; } }
#pick .row { display: flex; align-items: center; justify-content: space-between; gap: .75rem; width: 100%; min-height: 3rem; margin-top: .125rem; padding: .375rem .75rem; border-radius: .875rem; font-size: .9375rem; font-weight: 600; text-align: left; overflow-wrap: anywhere; }
#pick .row:is(:hover, :focus) { background: var(--over); }
#pick .row[aria-selected="true"] { background: var(--soft); color: var(--ink); font-weight: 700; }
#pick .row[aria-selected="true"]::after { content: ""; flex: none; width: .4375rem; height: .8125rem; margin: 0 .375rem .1875rem 0; border: solid; border-width: 0 .1406rem .1406rem 0; transform: rotate(45deg); }
.month { flex: none; display: flex; align-items: center; justify-content: space-between; font-weight: 800; }
.days { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: .125rem; text-align: center; }
.days span { padding: .25rem 0; color: var(--text-2); font-size: .75rem; font-weight: 700; }
#pick .day { height: clamp(1.625rem, calc((100vh - 18rem) / 6), 2.75rem); border-radius: .8125rem; font-weight: 600; font-variant-numeric: tabular-nums; }
#pick .day.is-other { color: var(--text-2); font-weight: 500; opacity: .75; }
#pick .day:hover { background: var(--soft); color: var(--ink); }
#pick .day.is-today { box-shadow: inset 0 0 0 .09375rem #2B9470; font-weight: 800; }
#pick .day[aria-pressed="true"] { background: linear-gradient(115deg, #0F5C43, #178560 55%, #76AB2C 134%); color: #fff; font-weight: 800; opacity: 1; box-shadow: none; }
.near { display: flex; gap: .5rem; margin-top: .5rem; padding-top: .625rem; border-top: 1px solid var(--line); }
#pick .near button { height: 2.375rem; padding: 0 1rem; background: var(--track); font-size: .875rem; }
@media (max-height: 26rem) {
    #pick header { padding-top: .375rem; padding-bottom: 0; }
    #pick .day { height: 1.5rem; }
    #pick .near { margin-top: .25rem; padding-top: .375rem; }
    #pick .near button, #pick .sign { height: 2rem; }
    .days span { padding: 0; }
}
@media (min-width: 45.01rem) {
    #veil { background: none; animation: none; }
    #pick { inset: 0 auto auto 0; width: 19rem; max-height: min(23rem, 100vh - 1.5rem); padding: .4375rem; border: 1px solid var(--line); border-radius: 1.25rem; animation: show .15s; }
    #pick header { display: none; }
    #pick .row { min-height: 2.625rem; font-size: .875rem; }
    #pick .day { height: min(2.25rem, calc((100vh - 11.5rem) / 6)); font-size: .875rem; }
}
[hidden] { display: none !important; }
@keyframes show { from { opacity: 0; } }
@keyframes rise { from { transform: translateY(100%); } }
@keyframes breathe { 50% { transform: scale(1.05); } }
@keyframes fill { from { transform: scaleX(.02); } to { transform: scaleX(.94); } }
@media (prefers-reduced-motion: reduce) { svg, #veil, #pick { animation: none; } }
</style>
</head>
<body>
<main>
<svg viewBox="0 0 64 64" aria-hidden="true"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#17684B"/><stop offset="1" stop-color="#2B9470"/></linearGradient></defs><rect width="64" height="64" fill="url(#g)"/><g fill="none" stroke="#fff" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" transform="translate(1.5 -1.5)"><path d="M20 18h17l7 7v21a3 3 0 0 1-3 3H20a3 3 0 0 1-3-3V21a3 3 0 0 1 3-3z"/><path d="M24 31h13M24 39h8"/></g></svg>
<div role="status"><h1 id="title">Finote</h1><p id="text"></p></div>
<div class="bar" id="bar" aria-hidden="true"><i></i></div>
<div><button type="button" id="write" hidden></button><button type="button" id="again" class="soft" hidden></button></div>
<div id="kept" class="kept" hidden><span></span><ul></ul></div>
</main>
<form id="note" autocomplete="off" novalidate hidden>
<h1></h1><p></p>
<div class="kinds" role="radiogroup"><label><input type="radio" name="kind" value="expense" checked><span></span></label><label><input type="radio" name="kind" value="income"><span></span></label></div>
<label><span></span><span class="money"><b>Rp</b><input name="amount" inputmode="numeric" placeholder="0" maxlength="24"></span></label>
<label><span></span><select name="account_id"></select></label>
<label><span></span><select name="category_id"></select></label>
<label><span></span><input type="date" name="date"></label>
<label><span></span> <small></small><input name="description" maxlength="255"></label>
<p class="why" role="alert" hidden></p>
<div class="two"><button type="button" class="soft"></button><button type="submit"></button></div>
</form>
<div id="veil" hidden></div>
<div id="pick" role="dialog" aria-modal="true" tabindex="-1" hidden><header><strong></strong><button type="button" class="sign"></button></header><div></div></div>
<script nonce="{nonce}">
(function () {
    'use strict';
    var kind = '{kind}', base = '{base}', el = function (id) { return document.getElementById(id); };
    var kept = function (key) { try { return localStorage.getItem(key); } catch (e) { return null; } };
    var lang = kept('finote-lang') || (/^(id|in)\\b/i.test(navigator.language || '') ? 'id' : 'en');
    var TEXT = {
        en: {
            asleep: ['Finote is waking up', 'The server rests when nobody has used it for a while. This page opens by itself, usually within a minute.'],
            slow: ['Almost there', 'It is taking longer than usual this time. You can keep waiting, or try again.'],
            offline: ['No connection', 'Finote needs the internet to reach your notes. This page opens by itself once you are connected again.'],
            again: 'Try again',
            write: 'Write it down now',
            form: ['New transaction', 'Kept on this device, and saved in Finote by itself as soon as it can be reached.'],
            kinds: { expense: 'Expense', income: 'Income' },
            labels: ['Amount', 'Account', 'Category', 'Date', 'Note'],
            optional: '(optional)', example: 'e.g. Lunch with friends', none: 'Uncategorized', account: 'Choose account',
            buttons: ['Cancel', 'Save'], amountFirst: 'Enter an amount.', accountFirst: 'Choose an account.', full: 'This device has no room for it.',
            near: ['Today', 'Yesterday'], months: ['Previous month', 'Next month'], close: 'Close',
            kept: 'Kept on this device, saved by itself later:'
        },
        id: {
            asleep: ['Finote sedang bangun', 'Servernya beristirahat kalau lama tidak dipakai. Halaman ini terbuka sendiri, biasanya kurang dari satu menit.'],
            slow: ['Sebentar lagi', 'Kali ini lebih lama dari biasanya. Kamu bisa menunggu, atau coba lagi.'],
            offline: ['Tidak ada koneksi', 'Finote butuh internet untuk mengambil catatanmu. Halaman ini terbuka sendiri begitu kamu tersambung lagi.'],
            again: 'Coba lagi',
            write: 'Catat sekarang',
            form: ['Transaksi baru', 'Disimpan di perangkat ini dulu, lalu masuk ke Finote sendiri begitu tersambung.'],
            kinds: { expense: 'Pengeluaran', income: 'Pemasukan' },
            labels: ['Jumlah', 'Akun', 'Kategori', 'Tanggal', 'Catatan'],
            optional: '(opsional)', example: 'mis. Makan siang bareng teman', none: 'Tanpa kategori', account: 'Pilih akun',
            buttons: ['Batal', 'Simpan'], amountFirst: 'Isi jumlahnya.', accountFirst: 'Pilih akunnya.', full: 'Penyimpanan perangkat ini penuh.',
            near: ['Hari ini', 'Kemarin'], months: ['Bulan sebelumnya', 'Bulan berikutnya'], close: 'Tutup',
            kept: 'Aman di perangkat ini, masuk ke Finote sendiri nanti:'
        }
    }[lang === 'id' ? 'id' : 'en'];
    document.documentElement.lang = lang === 'id' ? 'id' : 'en';
    if (kept('finote-theme') === 'dark') {
        document.documentElement.dataset.theme = 'dark';
        document.querySelector('meta[name="theme-color"]').content = '#0D1411';
    }

    var shown = '';
    function show(what) {
        if (shown === what) return;
        shown = what;
        el('title').textContent = TEXT[what][0];
        el('text').textContent = TEXT[what][1];
        document.title = TEXT[what][0] + ' \\u00B7 Finote';
        el('bar').hidden = what === 'offline';
        el('again').hidden = what === 'asleep';
    }
    el('again').textContent = TEXT.again;

    var ready = '';   // Finote can be reached, but something is being written down
    /** Tell the service worker something, then load the page that was asked for. */
    function open(word) {
        if (!form.hidden) { ready = word; return; }
        document.body.classList.add('is-ready');
        var go = function () { go = function () {}; location.reload(); };
        try {
            var c = new MessageChannel();
            c.port1.onmessage = function () { go(); };
            navigator.serviceWorker.controller.postMessage(word, [c.port2]);
        } catch (e) { /* no worker any more: just load */ }
        setTimeout(function () { go(); }, 600);
    }

    var since = Date.now(), rung = 0, tries = 0, timer = 0, asking = false;
    function next(ms) { clearTimeout(timer); timer = setTimeout(ask, ms); }
    function ask() {
        if (asking) return;
        asking = true;
        tries += 1;
        var stop = new AbortController(), limit = setTimeout(function () { stop.abort(); }, 70000);
        fetch(base + 'health.php', { cache: 'no-store', credentials: 'omit', signal: stop.signal }).then(function (r) {
            clearTimeout(limit);
            asking = false;
            var host = r.headers.get('x-render-routing') || '';
            if (/hibernat/i.test(host) || r.status === 502 || r.status === 504) return wait(!/pending/i.test(host));
            // Awake: load the page. A check by the host itself ("are you human") only works on a real page load.
            open(r.headers.get('cf-mitigated') || r.status === 429 || r.status === 403 ? 'direct' : 'awake');
        }, function () {
            clearTimeout(limit);
            asking = false;
            if (navigator.onLine === false || !stop.signal.aborted) show('offline');
            next(5000);
        });
    }
    function wait(refused) {   // it is starting; or the host didn't take a script's request for a visit
        if (refused) ring();
        show(Date.now() - since > 90000 ? 'slow' : 'asleep');
        next(Math.min(9000, 4000 + tries * 1000));
    }
    /** Ask as a page does, in a hidden frame: that wakes the server when a script's request doesn't. */
    function ring() {
        if (Date.now() - rung < 20000) return;
        rung = Date.now();
        var f = document.createElement('iframe');
        f.hidden = true;
        f.setAttribute('sandbox', '');
        f.src = base + 'health.php';
        document.body.appendChild(f);
        setTimeout(function () { f.remove(); }, 15000);
    }

    // ---- "Write it down now" --------------------------------------------------------------
    // In small what assets/js/forms.js does on Finote's pages: the entry is kept in localStorage, locked
    // with this account's key, and Finote's next page saves it. The book (key, names of the accounts and
    // categories) comes from there too; without it (not a device that stays signed in) there is no button.
    var form = el('note'), f = form.elements, book = null, id = '', turn = 0;
    var letters = function (b) { return btoa(String.fromCharCode.apply(null, new Uint8Array(b))); };
    var bytes = function (s) { return Uint8Array.from(atob(s), function (c) { return c.charCodeAt(0); }); };
    var chosen = function () { return book.accounts.find(function (a) { return a[0] === f.account_id.value; }) || ['', '', 'IDR', 0]; };
    var item = function (n) { return 'finote-note:' + book.who + ':' + n; };

    // Two copies of what is kept, as in forms.js (which says why): localStorage, and IndexedDB, on the disk at once.
    var LAST = 'finote-notes', changes = new Map(), copying = 0;
    var last = function () { return Number(localStorage.getItem(LAST)) || 0; };
    var second = new Promise(function (done) {
        try {
            var ask = indexedDB.open(LAST, 1);
            ask.onupgradeneeded = function () { ask.result.createObjectStore('notes'); };
            ask.onsuccess = function () { done(ask.result); };
            ask.onerror = function () { done(null); };
        } catch (e) { done(null); }
        setTimeout(function () { done(null); }, 1500);
    });
    function put(name, item, now) {
        var number = Math.max(Date.now(), last() + 1);
        if (item === null) localStorage.removeItem(name);
        localStorage.setItem(LAST, number);
        if (item !== null) localStorage.setItem(name, item);
        changes.set(name, [number, item]);
        if (now) copy(); else if (!copying) copying = setTimeout(copy, 300);
    }
    async function copy() {
        clearTimeout(copying);
        copying = 0;
        var list = Array.from(changes);
        changes.clear();
        var db = list.length && await second;
        if (!db) return;
        try {
            var all = db.transaction('notes', 'readwrite', { durability: 'strict' });
            list.forEach(function (c) { all.objectStore('notes').put(c[1], c[0]); });
            if (all.commit) all.commit();
        } catch (e) { /* then there is only the first one */ }
    }
    async function restore() {
        var db = await second;
        if (!db) return;
        var held = navigator.locks ? (await navigator.locks.query()).held : [];
        if (held.some(function (l) { return l.name.indexOf('finote-') === 0; })) return;
        await new Promise(function (done) {
            var all = db.transaction('notes', 'readwrite'), known = last(), newest = known;
            all.oncomplete = all.onabort = done;
            var each = all.objectStore('notes').openCursor();
            each.onsuccess = function () {
                var c = each.result;
                if (!c) { if (newest > known) localStorage.setItem(LAST, newest); return; }
                if (c.value[0] > known) {
                    if (c.value[1] === null) localStorage.removeItem(c.key); else localStorage.setItem(c.key, c.value[1]);
                    newest = Math.max(newest, c.value[0]);
                } else if (localStorage.getItem(c.key) === null) {
                    c.delete();
                }
                c.continue();
            };
        });
    }
    addEventListener('pagehide', copy);

    function describe() {
        var cur = chosen()[2], cat = f.category_id;
        return [TEXT.kinds[f.kind.value],
            cur === 'IDR' || cur === 'USD' ? (cur === 'IDR' ? 'Rp' : 'US$') + '\\u00A0' + f.amount.value : f.amount.value + '\\u00A0' + cur,
            f.description.value.trim() || (cat.value ? cat.selectedOptions[0].textContent : '')].filter(Boolean).join(' \\u00B7 ');
    }
    async function keep(state) {
        var mine = turn += 1, name = item(id), iv = crypto.getRandomValues(new Uint8Array(12));
        var box = await crypto.subtle.encrypt({ name: 'AES-GCM', iv: iv }, book.key, new TextEncoder().encode(JSON.stringify({
            modal: 'tx-modal', note: '', slot: 'tx-modal|' + book.url + '|', fill: '', title: TEXT.form[0], from: base + 'pages/dashboard.php', url: book.url, what: describe(),
            pairs: [['action', 'save'], ['id', ''], ['transfer_id', '']].concat(['kind', 'amount', 'account_id', 'category_id', 'date', 'description'].map(function (n) { return [n, f[n].value]; }))
        })));
        if (mine === turn) put(name, JSON.stringify({ state: state, at: Date.now(), open: state === 'draft' ? 'offline' : '', tried: 0, iv: letters(iv), box: letters(box) }), state !== 'draft');
    }
    async function entries() {
        var out = [];
        for (var name of Object.keys(localStorage)) {
            if (name.indexOf(item('')) !== 0) continue;
            try {
                var n = JSON.parse(localStorage.getItem(name));
                var rest = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: bytes(n.iv) }, book.key, bytes(n.box));
                out.push(Object.assign({ id: name.slice(item('').length), state: n.state, open: n.open, at: n.at }, JSON.parse(new TextDecoder().decode(rest))));
            } catch (e) { /* not readable */ }
        }
        return out.sort(function (a, b) { return a.at - b.at; });
    }
    async function list() {
        var all = await entries();
        el('kept').hidden = !all.length;
        document.querySelector('#kept ul').replaceChildren.apply(document.querySelector('#kept ul'), all.slice(-5).map(function (n) {
            var li = document.createElement('li');
            li.textContent = n.what;
            return li;
        }));
    }
    function why(text) { var p = form.querySelector('.why'); p.textContent = text; p.hidden = !text; }
    /** Thousands get their dots; amounts in dollars or crypto may have decimals, with whichever key this keyboard has. */
    function tidy(e) {
        var a = f.amount, at = a.selectionStart, end = a.value.length - at, s = a.value, dec = chosen()[3];
        if (dec && e && e.data === '.') s = s.slice(0, at - 1) + ',' + s.slice(at);
        var parts = s.replace(/[^\\d,]/g, '').split(','), whole = parts[0].replace(/^0+(?=\\d)/, '').slice(0, 12).replace(/\\B(?=(\\d{3})+$)/g, '.');
        a.value = dec && parts.length > 1 ? (whole || '0') + ',' + parts.slice(1).join('').slice(0, dec) : whole;
        a.setSelectionRange(Math.max(0, a.value.length - end), Math.max(0, a.value.length - end));
    }
    function sync() {
        var cur = chosen()[2], kind = f.kind.value, was = f.category_id.value;
        form.querySelector('.money b').textContent = cur === 'IDR' ? 'Rp' : cur === 'USD' ? 'US$' : cur;
        form.querySelector('.money').classList.toggle('is-code', cur !== 'IDR');
        f.amount.inputMode = chosen()[3] ? 'decimal' : 'numeric';
        fill(f.category_id, TEXT.none, book.categories.filter(function (c) { return c[1] === kind; }).map(function (c) { return [c[0], c[2]]; }), was);
        tidy();
    }
    function fill(select, first, options, value) {
        select.replaceChildren.apply(select, [['', first]].concat(options).map(function (o) { return new Option(o[1], o[0]); }));
        select.value = value;
        if (select.selectedIndex < 0) select.value = '';
    }
    function write(n) {
        form.reset();
        why('');
        id = n ? n.id : Array.from(crypto.getRandomValues(new Uint8Array(16)), function (b) { return b.toString(16).padStart(2, '0'); }).join('');
        f.date.value = today();
        fill(f.account_id, TEXT.account, book.accounts, book.accounts.length === 1 ? book.accounts[0][0] : '');
        sync();
        if (n) {
            var given = Object.fromEntries(n.pairs);
            f.kind.value = given.kind;
            f.account_id.value = given.account_id;
            sync();
            ['category_id', 'amount', 'date', 'description'].forEach(function (name) { f[name].value = given[name]; });
        }
        document.querySelector('main').hidden = true;
        form.hidden = false;
        f.amount.focus();
    }
    function done() {
        shut(false);
        form.hidden = true;
        document.querySelector('main').hidden = false;
        if (location.hash === '#add') history.replaceState(null, '', location.pathname + location.search);
        list();
        if (ready) open(ready);
    }
    form.addEventListener('input', function (e) {
        if (e.target === open1) month(day(open1.value) || at);   // the date is typed while the calendar stands beside it
        if (e.target === f.amount) tidy(e);
        if (e.target === f.account_id || e.target.name === 'kind') sync();
        why('');
        if (f.amount.value || f.description.value) keep('draft').catch(function () {});
    });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!/[1-9]/.test(f.amount.value)) { why(TEXT.amountFirst); f.amount.focus(); return; }
        if (!f.account_id.value) { why(TEXT.accountFirst); f.account_id.focus(); return; }
        keep('waiting').then(done, function () { why(TEXT.full); });
    });
    form.querySelector('.two .soft').addEventListener('click', function () { turn += 1; put(item(id), null, true); done(); });
    el('write').addEventListener('click', function () { write(); });

    // ---- What opens from its lists and its date ------------------------------------------------
    // In small what assets/js/pick.js does on Finote's pages: the fields stay ordinary ones, only the browser's
    // own list and calendar stay closed.
    var pick = el('pick'), inside = pick.lastElementChild, open1 = null, tap = null, finger = false, at = '';
    var ours = function (x) { return x && x.matches && x.matches('select, [type="date"]') ? x : null; };
    var day = function (s) { return /^\\d{4}-\\d\\d-\\d\\d$/.test(s) ? s : ''; };
    var text = function (ms) { return new Date(ms).toISOString().slice(0, 10); };
    function today() { var d = new Date(); return text(d - d.getTimezoneOffset() * 60000); }
    function box(into, name) { var b = document.createElement('div'); b.className = name; into.append(b); return b; }
    function add(into, name, say, press, label) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = name;
        b.textContent = say;
        if (label) b.setAttribute('aria-label', label);
        b.addEventListener('click', press);
        into.append(b);
        return b;
    }
    function shut(back) {
        if (!open1) return;
        var was = open1;
        open1 = null;
        pick.hidden = el('veil').hidden = true;
        was.classList.remove('is-open');
        if (back !== false && !finger) was.focus({ preventScroll: true });   // (with a finger an iPhone would open its own list then)
    }
    function take(value) {
        var into = open1;
        shut();
        if (into.value === value) return;
        into.value = value;
        into.dispatchEvent(new Event('input', { bubbles: true }));
    }
    function unfold(which) {
        shut(false);
        open1 = which;
        which.classList.add('is-open');
        var name = which.closest('label').firstElementChild.textContent;
        pick.setAttribute('aria-label', name);
        pick.querySelector('strong').textContent = name;
        inside.replaceChildren();
        if (which.matches('select')) rows(); else month(day(which.value) || today());
        pick.hidden = el('veil').hidden = false;
        place();
        var on = inside.querySelector('[aria-selected="true"], [data-day="' + at + '"]') || inside.querySelector('button');
        if (on.matches('.row')) on.parentElement.scrollTop = on.offsetTop - (on.parentElement.clientHeight - on.offsetHeight) / 2;
        (finger ? pick : on).focus({ preventScroll: true });
    }
    function place() {   // in a wide window: under the field, or above it, or wherever there is room
        var s = pick.style, r = open1.getBoundingClientRect(), high;
        s.left = s.top = s.width = '';
        if (!matchMedia('(min-width: 45.01rem)').matches) return;
        if (open1.matches('select')) s.width = r.width + 'px';
        high = pick.offsetHeight;
        s.left = Math.max(12, Math.min(r.left, innerWidth - pick.offsetWidth - 12)) + 'px';
        s.top = (r.bottom + high + 18 <= innerHeight ? r.bottom + 6 : r.top - high - 18 >= 0 ? r.top - high - 6 : Math.max(12, innerHeight - high - 12)) + 'px';
    }
    function rows() {
        var list = box(inside, 'rows');
        list.setAttribute('role', 'listbox');
        at = '';
        Array.from(open1.options).forEach(function (o) {
            if (!o.value && open1 === f.account_id) return;   // "Choose account" is no account
            var b = add(list, 'row', o.text, function () { take(o.value); });
            b.setAttribute('role', 'option');
            b.setAttribute('aria-selected', o.selected);
        });
    }
    /** The month this day is in. Days are texts as in the field, counted in UTC. */
    function month(d) {
        var first = Date.parse(d.slice(0, 8) + '01'), now = today(), here = new Date(first).getUTCMonth(), nav, days, near, i;
        var say = function (ms, how) { how.timeZone = 'UTC'; return new Date(ms).toLocaleDateString(document.documentElement.lang === 'id' ? 'id-ID' : 'en-GB', how); };
        var go = function (n) { return function () { var to = new Date(first); to.setUTCMonth(here + n); month(text(to)); inside.querySelectorAll('.sign')[n > 0 ? 1 : 0].focus(); }; };
        at = d;
        inside.replaceChildren();
        nav = box(inside, 'month');
        add(nav, 'sign is-back', '', go(-1), TEXT.months[0]);
        nav.append(say(first, { month: 'long', year: 'numeric' }));
        add(nav, 'sign is-next', '', go(1), TEXT.months[1]);
        days = box(inside, 'days');
        for (i = 0; i < 7; i += 1) days.append(Object.assign(document.createElement('span'), { textContent: say(Date.UTC(2024, 0, 1 + i), { weekday: 'short' }) }));   // Monday first
        for (i = 0; i < 42; i += 1) {
            var ms = first + (i - (new Date(first).getUTCDay() + 6) % 7) * 86400000, its = text(ms);
            var b = add(days, 'day' + (new Date(ms).getUTCMonth() === here ? '' : ' is-other') + (its === now ? ' is-today' : ''), new Date(ms).getUTCDate(), take.bind(null, its), say(ms, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }));
            b.dataset.day = its;
            b.tabIndex = its === at ? 0 : -1;
            b.setAttribute('aria-pressed', its === f.date.value);
        }
        near = box(inside, 'near');
        add(near, '', TEXT.near[0], take.bind(null, now));
        add(near, '', TEXT.near[1], take.bind(null, text(Date.parse(now) - 86400000)));
    }
    document.addEventListener('pointerdown', function (e) { finger = e.pointerType === 'touch'; }, true);
    form.addEventListener('mousedown', function (e) {
        var which = e.button === 0 && ours(e.target);
        if (!which) return;
        if (which.matches('select')) e.preventDefault();   // (in a date the part that was pressed can be typed)
        unfold(which);
    });
    // A finger: before the browser makes a click out of it, because its own list would come with that.
    form.addEventListener('touchstart', function (e) {
        var which = e.touches.length === 1 && ours(e.target);
        tap = which ? { field: which, x: e.touches[0].clientX, y: e.touches[0].clientY } : null;
    }, { passive: true });
    form.addEventListener('touchend', function (e) {
        var p = e.changedTouches[0], was = tap;
        tap = null;
        if (!was || !e.cancelable || Math.hypot(p.clientX - was.x, p.clientY - was.y) > 10) return;
        e.preventDefault();
        finger = true;
        unfold(was.field);
    }, { passive: false });
    form.addEventListener('click', function (e) {
        var label = e.target.closest('label'), named = finger && !ours(e.target) && label && ours(label.control);
        if (named || e.target.matches('[type="date"]')) e.preventDefault();   // (Safari and Firefox open their calendar with the click)
        if (named) unfold(named);
    });
    form.addEventListener('keydown', function (e) {
        var which = ours(e.target);
        if (!which || e.ctrlKey || e.metaKey || !(e.key === 'F4' || e.key === ' ' || (/^Arrow(Up|Down)$/.test(e.key) && (e.altKey || which.matches('select'))))) return;
        e.preventDefault();
        finger = false;
        unfold(which);
    });
    document.addEventListener('keydown', function (e) { if (open1 && e.key === 'Escape') { e.preventDefault(); shut(); } });
    pick.addEventListener('keydown', function (e) {
        var on = document.activeElement, all = Array.from(inside.querySelectorAll('.row')), i = all.indexOf(on), n;
        if (all.length) {
            if (e.key === 'Tab') { finger = false; shut(); return; }   // and on to the next field
            n = { ArrowDown: i + 1, ArrowUp: i - 1, Home: 0, End: all.length - 1 }[e.key];
            if (n === undefined && e.key.length === 1 && e.key !== ' ') {   // the next one that begins with this letter
                n = all.concat(all).findIndex(function (b, k) { return k > i && b.textContent.toLowerCase().indexOf(e.key.toLowerCase()) === 0; }) % all.length;
                if (n < 0) return;
            }
            if (n === undefined) return;
            all[Math.max(0, Math.min(all.length - 1, n))].focus();
        } else {
            n = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[e.key];
            if (!n || !(on === pick || on.dataset.day)) return;
            month(text(Date.parse(at) + n * 86400000));
            inside.querySelector('[data-day="' + at + '"]').focus();
        }
        e.preventDefault();
    });
    el('veil').addEventListener('click', function () { shut(); });
    addEventListener('resize', function () { if (open1) place(); });
    var x = pick.querySelector('header button');
    x.setAttribute('aria-label', TEXT.close);
    x.addEventListener('click', function () { shut(); });

    form.querySelector('h1').textContent = TEXT.form[0];
    form.querySelector('p').textContent = TEXT.form[1];
    form.querySelectorAll('.kinds span').forEach(function (s, i) { s.textContent = TEXT.kinds[i ? 'income' : 'expense']; });
    form.querySelectorAll(':scope > label > span:first-child').forEach(function (s, i) { s.textContent = TEXT.labels[i]; });
    form.querySelectorAll('.two button').forEach(function (b, i) { b.textContent = TEXT.buttons[i]; });
    form.querySelector('small').textContent = TEXT.optional;
    f.description.placeholder = TEXT.example;
    el('write').textContent = TEXT.write;
    document.querySelector('#kept span').textContent = TEXT.kept;
    try {
        var ask1 = indexedDB.open('finote', 1);
        ask1.onupgradeneeded = function () { ask1.transaction.abort(); };   // there is no book; don't make an empty one
        ask1.onsuccess = function () {
            var db = ask1.result, get = db.transaction('book').objectStore('book').get('mine');
            get.onsuccess = async function () {
                db.close();
                if (!get.result || !get.result.accounts.length) return;
                book = get.result;
                el('write').hidden = false;
                await restore().catch(function () {});
                await list();
                var begun = (await entries()).filter(function (n) { return n.state === 'draft' && n.open === 'offline'; }).pop();
                if (begun) write(begun); else if (location.hash === '#add') write();
            };
        };
    } catch (e) { /* then without */ }

    el('again').addEventListener('click', function () { open('again'); });
    addEventListener('online', function () { next(300); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) next(300); });

    show(kind === 'offline' ? 'offline' : 'asleep');
    next(kind === 'asleep' ? 3000 : (kind === 'late' ? 200 : 5000));
})();
</script>
</body>
</html>`;
