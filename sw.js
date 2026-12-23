/* =============================================================================
   Finote's service worker (registered by assets/js/app.js on the website).

   It stores NOTHING: no page, no number, no cookie of yours is kept by it, and every page still
   comes from the server. It only steps in when a page cannot come:
   - the server is asleep (Render's free plan stops it after 15 minutes without visitors, and it
     needs up to a minute to start again): Finote's own "waking up" screen instead of Render's,
     which opens the page by itself as soon as the server answers;
   - there is no internet: Finote's own "no connection" screen instead of the browser's.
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
            'Content-Security-Policy': "default-src 'none'; style-src 'nonce-" + nonce + "'; script-src 'nonce-" + nonce + "'; connect-src 'self'; frame-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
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
:root { --bg: #FBFDFB; --text: #17211C; --text-2: #546159; --track: rgba(30, 127, 92, .16); --glow: rgba(150, 224, 188, .75), rgba(246, 203, 224, .8), rgba(214, 238, 160, .7); color-scheme: light; }
:root[data-theme="dark"] { --bg: #0D1411; --text: #E6EFE9; --text-2: #A8B8AE; --track: rgba(61, 190, 139, .2); color-scheme: dark; }
* { box-sizing: border-box; }
html, body { height: 100%; margin: 0; overscroll-behavior: none; }
body { display: grid; place-items: center; padding: 1.5rem; background: var(--bg); color: var(--text); font: 500 1rem/1.55 "Plus Jakarta Sans", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; text-align: center; -webkit-tap-highlight-color: transparent; }
body::before { content: ""; position: fixed; inset: 0; z-index: -1; background: radial-gradient(80vw 60vh at 0 0, rgba(150, 224, 188, .7), transparent 72%), radial-gradient(80vw 60vh at 100% 0, rgba(246, 203, 224, .75), transparent 72%), radial-gradient(90vw 60vh at 90% 100%, rgba(214, 238, 160, .65), transparent 72%); }
[data-theme="dark"] body::before { background: radial-gradient(80vw 60vh at 0 0, rgba(30, 127, 92, .32), transparent 72%), radial-gradient(80vw 60vh at 100% 0, rgba(226, 86, 155, .16), transparent 72%), radial-gradient(90vw 60vh at 90% 100%, rgba(143, 191, 47, .14), transparent 72%); }
main { width: 100%; max-width: 22rem; }
svg { display: block; width: 5rem; height: 5rem; margin: 0 auto 1.5rem; border-radius: 1.25rem; box-shadow: 0 1.5rem 2.5rem -1.25rem rgba(15, 92, 67, .7); animation: breathe 2.6s ease-in-out infinite; }
h1 { margin: 0; font-size: 1.375rem; font-weight: 800; letter-spacing: -.02em; line-height: 1.25; }
p { margin: .625rem 0 0; color: var(--text-2); text-wrap: pretty; }
.bar { height: .375rem; width: 11rem; margin: 1.625rem auto 0; border-radius: 99px; background: var(--track); overflow: hidden; }
.bar i { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #1E9A6B, #8FBF2F); transform-origin: 0 50%; animation: fill 55s cubic-bezier(.15, .6, .3, 1) both; }
.is-ready .bar i { animation: none; transition: transform .3s; transform: none; }
button { margin-top: 1.625rem; min-height: 2.875rem; padding: 0 1.5rem; border: 0; border-radius: 999px; background: linear-gradient(120deg, #17684B, #2B9470); color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
button:focus-visible { outline: .1875rem solid rgba(30, 127, 92, .45); outline-offset: .1875rem; }
button:active { transform: scale(.98); }
[hidden] { display: none; }
@keyframes breathe { 50% { transform: scale(1.05); } }
@keyframes fill { from { transform: scaleX(.02); } to { transform: scaleX(.94); } }
@media (prefers-reduced-motion: reduce) { svg { animation: none; } }
</style>
</head>
<body>
<main>
<svg viewBox="0 0 64 64" aria-hidden="true"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#17684B"/><stop offset="1" stop-color="#2B9470"/></linearGradient></defs><rect width="64" height="64" fill="url(#g)"/><g fill="none" stroke="#fff" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" transform="translate(1.5 -1.5)"><path d="M20 18h17l7 7v21a3 3 0 0 1-3 3H20a3 3 0 0 1-3-3V21a3 3 0 0 1 3-3z"/><path d="M24 31h13M24 39h8"/></g></svg>
<div role="status"><h1 id="title">Finote</h1><p id="text"></p></div>
<div class="bar" id="bar" aria-hidden="true"><i></i></div>
<button type="button" id="again" hidden></button>
</main>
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
            again: 'Try again'
        },
        id: {
            asleep: ['Finote sedang bangun', 'Servernya beristirahat kalau lama tidak dipakai. Halaman ini terbuka sendiri, biasanya kurang dari satu menit.'],
            slow: ['Sebentar lagi', 'Kali ini lebih lama dari biasanya. Kamu bisa menunggu, atau coba lagi.'],
            offline: ['Tidak ada koneksi', 'Finote butuh internet untuk mengambil catatanmu. Halaman ini terbuka sendiri begitu kamu tersambung lagi.'],
            again: 'Coba lagi'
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

    /** Tell the service worker something, then load the page that was asked for. */
    function open(word) {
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
    el('again').addEventListener('click', function () { open('again'); });
    addEventListener('online', function () { next(300); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) next(300); });

    show(kind === 'offline' ? 'offline' : 'asleep');
    next(kind === 'asleep' ? 3000 : (kind === 'late' ? 200 : 5000));
})();
</script>
</body>
</html>`;
