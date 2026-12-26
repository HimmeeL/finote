# Finote — personal finance tracker

Team Deadliners · native PHP 8, no framework · PostgreSQL on Supabase (or MySQL 8 on Laragon).

Final project for *Penerapan Kecerdasan Buatan* (Applied AI), Universitas Internasional Batam, odd semester
2026/2027, by the group **Huawei**. The first version was made by Team Deadliners in semester 3, and the website
still carries that name. The plan is in `plan.md`, the rules for the AI in `CLAUDE.md`, interviews and tests on
real devices in `docs/`.

Finote tracks where your money lives (accounts), what comes in and goes out (transactions and
transfers), what you plan to spend (monthly budgets), what you put aside (savings goals) and who
owes whom (debts and receivables).

## Design: "Aurora" (2026-11 redesign)

Bright near-white backgrounds with soft green, lime, pink and blue gradients; pine green is the brand
colour. A colour always means the same: green = income and goals reached, rose = spending, blue = what
there is, now or later (balance, net worth, forecast, transfers; since 1.9.0), lime and yellow = budgets and
warnings. No orange (the old key `orange` is shown as plum). **Dark mode** is a per-account choice in Settings → Profile →
Appearance; the landing page and sign-in pages always stay light. Colour tokens live at the top of
`assets/css/app.css` (light) and in `assets/css/theme.css` (gradients, dark mode).

Features:
- **Transactions**: press an entry and its details open, with *Edit* and *Delete* below; deposits, loans and payments
  can be changed there too. Recent activity, savings goals and biggest expenses elsewhere lead to the same place
  (`transactions.php?month=2026-12#entry-tx-15`, see `entry_url()` in `app/layout.php`).
- **Quick add**: the *Add* button (or the `N` key) opens the transaction form on every page,
  with one-tap amount chips; a budget warning appears right after an expense that pushes a budget over 75%.
- **Money health** (`pages/health.php`): a 0-100 score from saving rate, budget discipline, emergency
  cushion and debt load, each with a tip; an emergency-fund target; a savings simulator.
- **Dashboard**: net worth month by month, where the money is (by account type), the balance expected
  at the end of the month, money-flow diagram (income splitting into categories), insights (change vs
  the same day last month, biggest category and expense), safe to spend per day.
- **Username or email**: a short username is chosen at sign-up and works wherever the email does (sign
  in, forgot password). Accounts from before 1.6.0 add one in *Settings -> Profile*.
- **Other countries' money and crypto** next to rupiah (see *Other currencies*), and for the owner the
  balance on Hyperliquid (see *Hyperliquid balance*).
- **Every screen size**, from a small phone to a 4K monitor (see *Screen sizes*).
- **An app on the phone and on Windows**, with its own icon and window (see *Phone app*, *Windows app*).
- **English and Indonesian**: English by default; *Settings -> Language* inside the app, an *EN | ID*
  switch on the landing and sign-in pages. The choice is kept in a cookie for a year. Every sign-in opens the Dashboard.
- **Reports**: monthly/yearly view, spending-pace chart vs last month, spending calendar heatmap with
  no-spend days, category comparison, biggest expenses, print button (on paper always the light look).
- **Budgets**: press a budget and its details open (what is left, six months against the limit, what the money went
  to), with *Edit* and *Remove* below; copy last month; suggested budgets from your 3-month average.
- **Accounts**: 90-day balance chart and running-balance history per account.
- **Clear all data** (*Settings -> Security*): start over like a new account. Everything the user
  recorded goes (accounts, transactions, transfers, budgets, goals, debts, own categories); the
  starting categories and an empty Cash account come back. The sign-in, profile, Google link, AI apps
  and settings stay. Needs the password, or a check with the connected Google account, and one more confirm;
  `clear_user_data()` in `app/finance.php` deletes only that user's rows, in one transaction.

## Keeping it light

A page that just stands there must cost nothing. Before 1.6.1 the drifting backdrop of the sign-in and front
pages, the endlessly moving dots in the Dashboard's money diagram and the glass blur over them kept a laptop's
graphics chip busy (up to 70 %) without anyone touching anything. So:

- what keeps moving (the lights along the money flow, the cards of the front page, the sheen on the green card) is
  only shifted or faded, never painted again, and all of it takes its steps together, 30 a second (`step-end`
  keyframes and one clock in `app.js`), however fast the screen is. Smooth transitions would redraw a 165 Hz screen
  165 times a second. It rests when it is out of sight or a dialog is open, and stays still when the device asks
  for less motion;
- no `backdrop-filter` on anything that is always visible; only an open dialog blurs the page behind it.
  While a page is scrolled, its top bar paints the page's own backdrop instead (`theme.css`);
- `app.js` lets the browser fetch the next page while the mouse rests on its link (speculation rules, links
  under `pages/` only). The server sees `Sec-Purpose: prefetch` (`only_ahead()`), and such a request must not
  change anything: messages wait for a page that is really opened. Such pages are dropped after half a minute;
- `.page` keeps room at its end for the Add button; `app.js` takes that room away when everything is in view
  anyway, so a page scrolls only when it has to. `overscroll-behavior: none` on `html` stops Edge's rubber
  effect, which let every page be pulled sideways.

## Screen sizes

Every size in the CSS is in `rem`, so one line in `assets/css/app.css` scales the whole site:
`html { font-size: max(100%, min(40% + .5vw, 1.6vh)); }`. Up to 1920 px wide nothing changes (16 px,
or whatever size the browser is set to); above that everything grows together: 19.2 px at 2560 x 1440,
25.6 px at 3840 x 2160. The height counts too, so a wide but low window doesn't get huge text.
Breakpoints are in `em`, charts and diagrams read the same root size (`unit()` in `charts.js`), and
from 1680 px (`@media (min-width: 105em)`) the pages place more side by side instead of leaving a gap.
New CSS: use `rem`; `px` only for hairline borders and pill corners (`999px`).

## Lists and dates

A `<select>` and an `<input type="date">` stay ordinary fields: they hold the value and are checked, kept and sent like
every other one. Only what opens from them is Finote's instead of the browser's (`assets/js/pick.js`): a card beside the
field, on a phone a sheet from the bottom edge, with the mouse, a finger or the keyboard. A list shows icons and groups,
and from ten entries on it can be searched; a date can be typed as well as chosen.

A new list needs nothing but `class="select"`. `option_look()` gives an option an icon in its colour, what follows the
last ` · ` of its text stands on the right, and `data-pick="code"` is for short codes and what they mean. Where the script
doesn't run, the browser's own list opens. The form of the "no connection" screen has small ones of its own (`sw.js`),
as nothing can be loaded there.

Large amounts stay inside their card on every screen: print a card's main figure with `figure()`
(`app/layout.php`; in JavaScript `Finote.figure()`). It notes about how wide the text is (`--ems`), and
the CSS (*Figures* in `theme.css`) makes a long one smaller to fit.

## Other currencies

An account has one currency, chosen when it is made: rupiah, 20 other countries' money (USD, SGD, MYR,
EUR, GBP, JPY, CNY, KRW, TWD, HKD, THB, PHP, VND, INR, SAR, AED, AUD, NZD, CAD, CHF) or 16 kinds of
crypto (USDC, USDT, BTC, ETH, HYPE, SOL, BNB, XRP, DOGE, ADA, SUI, TON, LINK, AVAX, LTC, DOT):
`CURRENCIES` in `app/currency.php`. It can't be changed later, because its history is written in it.

- What happens on such an account is kept in **its own currency** (`foreign_amounts`): 100 USDC stays
  100 USDC. Beside it, `transactions.amount` / `transfers.amount` hold what that was worth in rupiah
  on that day, so budgets, reports and insights keep adding up in rupiah.
- **Balances** are worked out in the account's currency and valued in rupiah at the newest rate. A
  transfer between two currencies asks for both amounts, so buying USDC keeps the price really paid.
- **Rates** come from a public price list without a key: Coinbase, or CoinGecko when that doesn't
  answer (some networks in Indonesia block Coinbase). The request says nothing about the user, one
  request serves everybody for ten minutes, and nobody with only rupiah causes one. One rate per day
  is kept (`exchange_rates`), so past months are valued with the rate of their time. Without any rate
  Finote says so and leaves that money out of the total.
- Savings goals and debts use rupiah accounts.
- Adding a currency: one row in `CURRENCIES` (a crypto also with its name at CoinGecko) and its
  Indonesian name in `app/lang/id/currency.php`. Check first that both price lists know it.

The tables `account_currency`, `foreign_amounts` and `exchange_rates` create themselves on first use;
the existing tables are unchanged, and rupiah accounts have no row in the new ones.

## Hyperliquid balance (one account, read-only)

*Settings -> Hyperliquid* exists for **one** Finote account only: the user id in
`HYPERLIQUID_OWNER_ID` (default: the owner's account in the shared database, nobody in any other
database, `0` switches it off). For everybody else there is no tab and no button, and a request made by
hand does nothing: every function in `app/hyperliquid.php` asks `hyperliquid_allowed()` first.

- It takes the wallet's **public address** and the Finote password (or a fresh Google check). Finote
  never asks for a private key or seed phrase: one pasted by mistake is stopped in the browser and
  refused by the server, and nothing in the code can sign, so it can't trade, transfer or withdraw.
- The balance (perps with open profit or loss, spot, vaults, staking, plus sub-accounts) shows in USDC
  and rupiah on Accounts and the Dashboard and counts in the total balance and net worth, but not in
  the emergency cushion of Money health. Money on HyperEVM or in other wallets isn't included.
- Read from `api.hyperliquid.xyz/info` when a page opens, at most every two minutes. When it doesn't
  answer, the last known balance is shown with its time.
- The address is shown shortened, is never logged and is not given to AI apps. (On Hyperliquid itself,
  anyone who knows an address can see its balance.)

## Online: Render + Supabase

The public site runs on **Render** (free web service, Docker, region Singapore) and keeps its data in
**Supabase** (PostgreSQL, region Singapore). Nothing secret is in this repository: the database
password is set in Render's dashboard and, on a laptop, in `config/local.php` (git-ignored).

1. **Supabase** → New project (region *Southeast Asia (Singapore)*). Project → *Connect* → *Session
   pooler* gives the host and user.
2. **Create the tables and copy existing data** from a Laragon MySQL database:
   `php -d extension=pdo_pgsql database/migrate-to-supabase.php [--exclude=email1,email2]`
   (needs the Supabase values in `config/local.php`; copy `config/local.example.php`). For an empty
   database, paste `database/supabase.sql` into Supabase's SQL editor instead.
3. **Render** → New → *Blueprint* → this repository. Render reads `render.yaml` and asks for
   `SUPABASE_DB_HOST`, `SUPABASE_DB_USER` and `SUPABASE_DB_PASSWORD`. Every push to `main` redeploys.

Short link: **https://finote-web.web.app** (Firebase Hosting, project `finote-web`) only redirects to
the Render address, keeping the path. Its settings are in `firebase-link/`; after changing them, run
`npx firebase-tools deploy --only hosting` in that folder. (`finote.web.app` is reserved by another
Google project, so it cannot be used.)

Notes: Render's free service sleeps after 15 minutes without visitors (the first visit then takes
about a minute; whoever visited before sees Finote's own waiting screen, see *Phone app*). A Supabase free project pauses after a week without activity; open the Supabase
dashboard to wake it. An admin can always make a one-time password reset link:
`php -d extension=pdo_pgsql database/reset-link.php someone@email.com` (or their username).

Expo day (19 Dec 2026): `.github/workflows/expo-keep-awake.yml` pings `/health.php` every 5 minutes
from 06:00 to 21:00 WIB, so no visitor meets a sleeping site. It does nothing in other years; delete
it after the expo.

## Password reset email (free, through Gmail)

"Forgot password" emails a **6-digit code**; the code and a new password are then entered on the
same page. Render's free plan blocks the email (SMTP) ports, so Finote sends over HTTPS through a
small **Google Apps Script** that runs in a Gmail account (free, about 100 emails a day). Until it is
set up, the page explains how an admin makes a reset link instead.

1. Choose the Gmail account the emails come from. Its address is what people see as the sender, so
   a separate Gmail just for Finote is a good idea.
2. **script.google.com** → *New project* → paste `mail/finote-mailer.gs`. Put a long random secret
   in `SECRET` (at least 24 characters; the same value goes into `MAIL_SCRIPT_SECRET`). Save.
3. *Deploy* → *New deployment* → *Web app*. Execute as: **Me**. Who has access: **Anyone**. →
   *Deploy* → *Authorize access* → your Gmail → *Advanced* → *Go to … (unsafe)* → *Allow* ("unsafe"
   only means Google hasn't reviewed your own script). Copy the *Web app URL* (it ends in `/exec`).
4. **Render** → finote → *Environment*: `MAIL_SCRIPT_URL` = that URL, `MAIL_SCRIPT_SECRET` = the
   secret → *Save* (Render redeploys). For a copy on a laptop, put the same two in `config/local.php`.

After editing the script: *Deploy* → *Manage deployments* → pencil → *Version: New version* → *Deploy*
(the URL stays the same).

How it is kept safe: codes are stored only as bcrypt hashes and work for 10 minutes, once; a new
code ends the older ones. Each code allows 5 guesses, counted before the check, so guesses sent at
the same moment can't get past the limit. At most 3 codes per account per 15 minutes, 10 code
requests and 30 wrong codes per network per hour, and 90 emails a day in total. The page answers the
same whether or not an email has an account. The script writes the email itself and takes nothing
but an address and 6 digits, so a leaked secret can't be used to send anything else. A new password
ends every session and "Remember me" of the account.

## Sign in with Google

*Continue with Google* (Sign in) and *Sign up with Google* (Create account) appear once the two
settings below exist; until then the buttons stay hidden. Setting it up is free.

1. **console.cloud.google.com** → choose a project (the Firebase project `finote-web` works) →
   *Google Auth Platform* → *Get started*: app name **Finote**, a support email, audience
   **External**. Then *Audience* → **Publish app** (status *In production*). Finote asks only for
   `openid email profile`, which needs no review by Google; while the app is in *Testing*, only the
   test users listed there can sign in.
2. *Clients* → *Create client* → **Web application**, name `Finote`. *Authorized redirect URIs*
   (exactly like this):
   - `https://finote-uvwf.onrender.com/auth/google.php` (the website; the short link only redirects
     here, so it needs no entry of its own)
   - `http://127.0.0.1:8090/auth/google.php` (only for a copy on a laptop; the Windows app uses the
     website's address)

   → *Create*, and copy the **Client ID** and **Client secret**.
3. **Render** → finote → *Environment*: `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` → *Save*
   (Render redeploys). For a copy on a laptop, put the same two in `config/local.php`.

How it is kept safe:

- Authorization code flow with **PKCE** (S256), a `state` that works once (10 minutes, at most 3
  open per browser) and a `nonce`. The client secret never leaves the server. The ID token comes
  straight from Google over HTTPS, and Finote still checks its issuer, audience, expiry, nonce, and
  that Google verified the email address.
- People are matched by **Google's account ID** (`sub`), not by email, in `google_accounts` (one
  Google account per Finote account; the table creates itself on first use, with Row Level
  Security on Supabase).
- **A new email** gets a new Finote account (with its Cash account and categories) and no password.
  A password can be added later in *Settings → Security*.
- **An email that already has a Finote account is never opened by Google alone.** Sign in asks for
  that account's password once and then connects Google, so nobody can prepare an account in
  someone else's name and wait. Password accounts can also connect Google in *Settings → Security*:
  the Google account with the same email at once, one with another email only after the password, so
  nobody can add theirs on a laptop that was left open.
- **A check with the connected Google account counts like the password** (`is_you()`, for 10 minutes): to
  choose a new password, change the email, clear all data, delete the account or connect Hyperliquid. So
  whoever always comes in with Google and forgot the password, or never had one, isn't stuck. Google can
  be disconnected only once the account has a password.
- Google sign-ups count toward the same sign-up limit per network (50 per hour). *Keep me signed
  in* works the same way (until Sign out).
- Automated tests point Finote at a fake Google with `GOOGLE_TEST_SERVER` (only accepted as
  `http://127.0.0.1:port`). Never set it on Render.

## AI apps (MCP): ask Claude to record your money

Finote is an MCP server (Model Context Protocol), so an AI app such as Claude can read and add the
signed-in user's records: *"Catat makan siang 35rb pakai GoPay"*, *"How much did I spend on food
this month?"*. *Settings -> AI* shows the address and the steps, and lists the connected apps
with *Disconnect*. A copy on a laptop shows the website's address too (`APP_URL`) when it uses the
website's database (`DB_DRIVER=pgsql`): Claude can't reach a laptop, and the data is the same.

- **Connect Claude** (web, desktop, phone): *Settings -> Connectors -> Add custom connector*, name
  Finote, address `https://finote-uvwf.onrender.com/mcp`, then *Connect*: Finote's "Allow access"
  page opens; sign in and press *Allow*. **Claude Code**:
  `claude mcp add --transport http finote https://finote-uvwf.onrender.com/mcp`, then `/mcp`.
- **Tools**: `get_overview` (today's date, accounts with balances, categories with IDs, the month's
  totals, budgets, goals, debts), `list_transactions`, `add_transactions` (1 to 100 entries, all or
  none), `update_transaction`, `delete_transaction`. They save through the same
  `check_money_entry()` / `write_money_entry()` as the Transactions page (`app/finance.php`), so
  the rules are the same. Savings, debts and balance adjustments are read-only for AI apps.
- **Protocol** (`mcp.php`, `app/mcp.php`): one POST per JSON-RPC message, JSON answers, no
  sessions. Both MCP generations work: 2026-07-28 (`server/discover`, `_meta` in every request,
  `MCP-Protocol-Version` / `Mcp-Method` / `Mcp-Name` headers checked against the body) and
  2025-03-26 to 2025-11-25 (`initialize` first).
- **Signing in** (`app/ai.php`, `oauth/`): OAuth 2.1 with PKCE (S256 only). `/mcp` without a token
  answers 401 with `WWW-Authenticate: Bearer resource_metadata=...`; the app reads
  `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server`,
  registers itself (`oauth/register.php`, nothing stored: the client_id carries its name and return
  addresses), sends the user to `oauth/authorize.php` and trades the one-time code at
  `oauth/token.php`. Return addresses: only `https://claude.ai/api/mcp/auth_callback` (and the
  claude.com one) and apps on the user's own computer (`http://localhost` / `http://127.0.0.1`,
  any port, with a warning on the Allow page). Add another AI app's address to `AI_REDIRECTS`.
- **Tokens**: random, only their SHA-256 is stored (`ai_grants`, made on first use with Row Level
  Security on Supabase). Codes work once within 5 minutes (used twice, the connection ends);
  access tokens 30 days; refresh tokens change on every use. The one before the newest still works
  until the newest access token is used, because a slow wake-up of Render's free server can cut off
  the answer that carried it. A connection unused for 400 days ends. At most 200 tool calls per app
  per 10 minutes. Changing or resetting the password disconnects every app.
- **Render's free server sleeps** after 15 minutes; Claude waits only 10 seconds for the sign-in
  steps. Open Finote in the browser first if connecting fails, then try again.

## Run it on a laptop (Laragon)

1. Copy `config/local.example.php` to `config/local.php`.
   - **Use Supabase** (same data as the website): fill in the Supabase values, `DB_DRIVER` = `pgsql`.
   - **Use local MySQL**: set `DB_DRIVER` = `mysql`, start MySQL in Laragon and import
     `database/schema.sql` (optional demo data: `php database/seed-demo.php`,
     sign in with `demo` / `demo12345`).
2. `php -d extension=pdo_pgsql -S 127.0.0.1:8090 router.php`, and open http://127.0.0.1:8090.

## Money model (why the numbers always agree)

- **Balances are never stored.** An account balance is always computed from its history:
  opening balance + income − expense ± transfers ± savings moves ± loan moves ± adjustments.
  Every page reads the same functions in `app/finance.php`, so the dashboard, accounts,
  budgets, savings, debts and reports pages cannot disagree.
- **Only real income and spending count as income and spending.** Transfers between your
  accounts, money moved into savings, and borrowing or lending are tracked, but they never
  inflate your income or expense totals, budgets or charts.
- **Scheduled items:** a transaction dated in the future is shown as *Scheduled* and only
  affects balances and reports once its date arrives.
- **Nothing goes below zero.** An entry that would leave an account with less than nothing, at the end of any day up to
  today, isn't saved, and the message says how much is missing; the same goes for deleting or changing the income that
  was spent. `within_balances()` in `app/finance.php` compares every day before and after, for the pages
  (`save_money()`) and for AI apps alike, so two devices can't spend the same rupiah. An account that starts below
  zero (credit card, overdraft) may go lower, and an entry for a day to come only gets a warning.
- **Adjustments** (Accounts → Adjust balance) fix a balance to match your real bank/e-wallet
  balance without counting as income or spending.
- Amounts go up to Rp 999.999.999.999 per entry.
- **Net worth by month** (Dashboard) is worked out from the same history: every account, savings and
  debt as it stood at each month's end, at that time's rates. The last point is today's net worth.
- **End of the month** (Dashboard) = balance now + what is already scheduled + what usually still
  happens in the remaining days (average of the same days in the last three months; with less history,
  this month's daily average without its largest expense, after a week of notes) - debts due by then.
  The card shows the sum line by line. Money others owe is mentioned, not counted.

## Folder layout

```
index.php                 landing page
auth/                     sign in, sign up, forgot/reset password, sign out, google.php (back from Google)
pages/                    dashboard, transactions, accounts(+detail), budgets, savings, debts(+detail), reports, health, profile
app/bootstrap.php         config, database (MySQL or PostgreSQL), security, Remember me, formatting helpers
app/mail.php              email through the Apps Script web app (HTTPS)
app/google.php            Sign in with Google (OpenID Connect + PKCE) and its buttons
app/ai.php, oauth/        AI apps signing in (OAuth 2.1 + PKCE): discovery, register, Allow page, tokens
mcp.php, app/mcp.php      the MCP server for AI apps (/mcp) and its tools
app/i18n.php              languages: t()/te()/tn()/dn(), the EN | ID switch, dates in the chosen language
app/lang/id/              Indonesian texts, one file per part of the app ([English => Indonesian])
app/http.php              HTTPS GET/POST helper (uses the Windows certificate store on Windows)
app/reset_codes.php       6-digit password reset codes
app/finance.php           every money calculation (the single source of truth)
app/currency.php          other currencies: writing and reading amounts, exchange rates
app/hyperliquid.php       the owner's Hyperliquid balance (read-only)
app/insights.php          money health score, insights, spending heatmap (built on finance.php)
app/visuals.php           the drawings: money flow, score gauge, small bars, lines and day strips in the cards
app/layout.php            page shell (sidebar, topbar) and UI components
assets/css/app.css        design system: colour tokens and components
assets/css/theme.css      gradients, glass, pill controls, scrollbars, dark mode
assets/css/landing.css    landing page
assets/js/app.js          modals, money inputs, quick-add form, confirmations, toasts
assets/js/forms.js        sends the forms; keeps what is typed until it is saved (server side: app/forms.php)
assets/js/pick.js         the lists and the calendar that open from a field
assets/js/live.js         the page changes in place after a change, here or elsewhere (server side: changes.php)
assets/js/charts.js       draws the charts from their data-chart, and moves them on to new figures
manifest*.webmanifest     Finote as an app on a phone (English, Indonesian); pictures in assets/images/app/
sw.js                     the app's waiting and "no connection" screens, where an entry can be written down too
config/config.php         settings (from environment variables or config/local.php)
database/supabase.sql     PostgreSQL schema (Supabase)       database/schema.sql  MySQL schema
database/*.php            data migration, demo data, admin password-reset link
Dockerfile, docker/       the Render container (PHP 8.3 + Apache)
render.yaml               Render Blueprint
firebase-link/            short link finote-web.web.app (a Firebase Hosting redirect, not part of the app)
mail/finote-mailer.gs     Google Apps Script that sends the reset-code email (see "Password reset email")
router.php                rules for PHP's built-in server (keeps private folders private)
desktop/                  the Windows app: its window (main.js), installer and build.ps1
download.php              gives people the Windows app, and the app its updates
```

## Security basics

Prepared statements everywhere, CSRF tokens on every form, `password_hash` / `password_verify`,
session id regenerated on sign-in, secure cookies and HSTS over HTTPS, every record checked for
ownership before it is read or changed, output escaped with `e()`. Sign-in is limited per email or
username typed and per network, sign-ups per network. Errors are logged, never shown with code details.
`app/`, `config/`, `database/`, `storage/` and the tool files are blocked from the web by
`.htaccess` (Apache) and `router.php` (PHP's built-in server). On Supabase, Row Level Security is
on for every table and the public API keys have no access (also for tables added later).

Hardening added after the December 2026 security review:

- **Content-Security-Policy with a nonce**: only Finote's own scripts, Chart.js, and inline blocks
  that carry the response's random nonce may run; data inside inline scripts goes through
  `js_json()`. Chart.js and the icon font load from jsDelivr with Subresource Integrity hashes
  (`CDN_*_SRI` in `app/bootstrap.php`). When you upgrade either one, update its hash too.
- **Sessions** sign out after 2 hours idle or 12 hours in total. They are tied to the database and
  to the password, so changing or resetting a password signs out every other device.
- **A restart or a new version signs nobody out.** Sessions live in the container and are gone with it, so
  every sign-in also gets a token like the one below: without *Keep me signed in* one that ends with
  the browser, and after the same 2 and 12 hours.
- **Keep me signed in** (the Remember me tick box on Sign in) keeps that device signed in **until
  Sign out**. Finote is used by its owner on their own devices, so the token has no fixed end:
  using it (at most once a day) moves its end 400 days ahead again, the longest a browser keeps a
  cookie. The browser holds a random `selector.validator` in an
  HttpOnly, SameSite=Lax cookie (`__Host-finote_remember` over HTTPS); the `remember_tokens`
  table stores only the SHA-256 of the validator, compared in constant time. Tokens are tied to
  the password like sessions: changing or resetting it ends every token (the device that changed
  it gets a new one). The table creates itself on first use, with Row Level Security on Supabase.
  The form key (CSRF) of such a device is an HMAC of its token, so a form that was open while the
  free server restarted can still be sent; it can't be guessed from anything Finote stores.
- Changing the sign-in **email needs the current password** (or a fresh check with the connected
  Google account). Every sign-up attempt counts toward the per-network limit (50 per
  hour).
- **Forms can only be sent to Finote itself** and to `accounts.google.com` (CSP `form-action`); the
  "Allow access" page of an AI app also to that app's return address.
- **HTTPS from the laptop**: Laragon's `php.ini` points `curl.cainfo` at a file that doesn't exist,
  so on Windows Finote uses the Windows certificate store instead (`app/http.php`). Certificates
  are still checked.
- **Savings withdrawals** are checked against what the goal holds on that date *and every later
  date*, so scheduled (future) entries can't take out more than was put in.
- **Server**: Apache's `/server-status` is switched off (behind Render's proxy every request looks
  "local"), and the version banner is hidden. `router.php` only answers `127.0.0.1` / `localhost`,
  which blocks DNS-rebinding tricks against a copy on a laptop.
- **Database connection** uses `sslmode=verify-full` with Supabase's root certificate
  (`config/supabase-ca.crt`, valid until 2031): the server must prove it is Supabase before the
  password is sent. If Supabase ever changes certificates and the site shows "database unavailable",
  set `SUPABASE_SSLMODE=require` in Render → Environment (still encrypted, just not checked).
- **Every UPDATE/DELETE also names the owner** (`AND user_id = ?`), even after the ownership check,
  and ids from the request go through `input_id()` (whole numbers up to 2147483647, else 0).
- **Reset links work once**, even if the form is sent several times at the same moment: the link
  is claimed (used_at set) before the password changes.
- **`/health.php`** answers `ok` when the database can be reached (503 otherwise), without a cookie;
  handy for an uptime monitor.

## Nothing typed gets lost

`assets/js/forms.js` sends every form of the app's pages itself and leaves the page as it is until the server has
said what happened; `app/forms.php` is the server's half. Without JavaScript the forms work as they always did.

| What happens | What the person sees |
|---|---|
| The server finds a mistake | The form stays open with everything in it, and says what is wrong |
| Signed out while typing | The sign-in page says that it is safe; after signing in Finote saves it by itself |
| A new version or a restart | Nothing: they stay signed in (see *Security basics*) and it is saved |
| No signal, server asleep, broken or without its database, a Wi-Fi with a sign-in page of its own | The entry goes to the list at the top of the page and is saved by itself later |
| The answer gets lost on the way | It is sent again and still saved once |
| Page closed, loaded again, or stopped by the phone; a crash or an empty battery | The form comes back as it was |
| A tap next to the dialog, *Back*, Cancel | Kept in the list; after Cancel, *Undo* |
| Somebody else signs in on that device | It waits, locked, for the person who typed it |
| No connection when Finote is opened | *Write it down now* on the offline screen |
| Signing up or in: no signal, server asleep, another language | What was typed stays in the form (a password only as long as the page is open) |

- **Once.** Every form carries a key of its own (`_once`). `save_once()` writes it down (`form_keys`) in the same
  transaction as what the form saves, so a form that arrives again changes nothing. **Every handler that saves
  something wraps its writes in `save_once()`** and says how it ended with `flash()`: `flash('error', ...)` means that
  nothing was saved, and the form shows it. A handler that moves money uses `save_money()`, which is `save_once()` plus
  the check that no account ends up below zero.
- **Kept on the device**: one `localStorage` item per entry, encrypted (AES-GCM) with a random key per account that only
  a signed-in page gets. Forms in dialogs are kept by themselves, one on the page itself needs `data-note="name"`.
  Passwords never. Drafts nobody came back for go after 30 days.
- **Two copies.** A browser writes `localStorage` to the disk only now and then, up to a minute later. So every change
  also goes to IndexedDB (`finote-notes`), which is on the disk within a third of a second. The changes are numbered; after
  a crash the next page takes over the ones `localStorage` doesn't know (`put()` and `restore()`, in forms.js and sw.js).
- The offline screen needs the key and the names of accounts and categories; they are in IndexedDB (the key can be used
  but not read there), only with *Keep me signed in*, and the sign-in page deletes them.
- Not covered: the browser's data being cleared, and a device that never gets a connection again.

## The page changes in place

After something is saved, changed or deleted, the page is not loaded again: `assets/js/live.js` asks the server for the
same page once more and changes only what is different in it. How far it is scrolled, what is typed and a dialog that is
open stay as they are. Pages and handlers are written as always; whatever a page shows is followed.

- **From elsewhere.** What is saved on another device, in another tab or by an AI app appears by itself within a few
  seconds. An open page asks `changes.php` whether anything has changed (no session, no cookie, one row in `form_keys`):
  every 5 seconds, every 20 after 15 minutes without a movement, and not at all while nobody looks at it or after two
  hours, so the free server can still sleep.
- **`redirect()` marks the account as changed** after every form. Code that writes in another way calls `mark_changed()`,
  as `app/mcp.php` does.
- **Loaded as usual** when it has to be: another page, account or language, or a new version of Finote. Never while
  something is typed or a dialog is open.
- A card or row that is repeated and has no id or address of its own needs a `data-key`. A chart is a `chart_html()`. A
  script that draws something into the page does it again on `page:renewed`.

## Phone app (Android, iPhone)

The website installs as an app: its own icon, full screen, no app store, and always the newest version.
*Settings -> App* and the landing page (`#app`) show the steps and, on a computer, a QR code for
finote-web.web.app. In short: **Android** Chrome -> ⋮ -> *Install and create shortcut* -> *Install*;
**iPhone** Safari -> Share -> *Add to Home Screen*, with *Open as Web App* on.

- `manifest.webmanifest` (English) and `manifest.id.webmanifest` (Indonesian): name, icons, colours, the
  three shortcuts behind a long press on the icon, and the pictures on the install screen
  (`assets/images/app/`, demo data only).
- `sw.js`, the service worker, **stores no page**. It only steps in when a page can't come: while
  Render's free server wakes up (its answers then: 503 `hibernate-pending-wake`, 429
  `hibernate-rate-limited` or 502 `no-deploy`) or without internet, it shows Finote's own screen, which
  opens the page by itself as soon as the server answers. Forms, files, the way back from Google, `/mcp`
  and `/health.php` never pass through it.
- On a device that stays signed in, that screen has *Write it down now*: an expense or income that Finote
  saves by itself later (see *Nothing typed gets lost*).
- **It updates by itself.** Because nothing is stored, the next page after a deploy already is the new
  version (styles and scripts carry `?v=<time of the file>`); an app that was in the background for half
  an hour shows it without a tap, unless something is being typed. Nobody has to install it again.
- No copy of anyone's money is kept on the phone, so looking at it needs the internet.
- An iPhone keeps the app's sign-in apart from Safari's, so sign in once inside the app (*Keep me signed
  in* is ticked there to begin with).
- To take the worker away, replace `sw.js` by one whose `activate` calls
  `self.registration.unregister()`; only deleting the file leaves the old one on people's phones.

## Windows app

People download it from the website after signing in: the landing page (`#app`) or *Settings -> App*. It is
a program of its own ([Electron](https://www.electronjs.org): the engine is inside, so neither Edge nor
Chrome is opened). It installs for one Windows user, without an administrator, and shows the website.

- **It updates by itself.** Pages, numbers and new versions come from the website, so every push is in the
  app at once. The program around them changes rarely and renews itself: open and signed in, it asks
  `download.php?news`, fetches a newer `Finote-Setup.exe`, checks the signature with `desktop/key.pub`, and
  installs it silently once its window is closed.
- **Sign in with Google** goes through the normal browser, because Google doesn't show its page inside
  programs. `auth/google.php` hands Google's answer to the app on the same computer, and only the window that
  asked can use it (`desktop/main.js`, "The way to Google and back").
- **Building it:** `powershell -ExecutionPolicy Bypass -File desktop\build.ps1` makes
  `desktop/Finote-Setup.exe` and `latest.json`; commit both. Needed after a change in `desktop/`, and every
  few months for a newer Electron, whose engine gets security fixes like any browser; the script says how.
  Not more often: every build stays in the repository's history for good, about 93 MB each.
  The signing key stays in the Windows account that built it first and can't be copied out.
- **Downloads are counted** (`download.php`): 3 a day per person and 40 a month for everybody, because
  Render's free plan includes 5 GB of traffic a month and the file is almost 100 MB.
- **Browser and Windows warn** when it is installed the first time, because it has no paid certificate; the
  website says which buttons to press. A PC with Windows' *Smart App Control* switched on refuses such
  programs altogether: use the website there.
- `Finote.exe --site=http://127.0.0.1:8090` shows a copy on the laptop instead, with a sign-in of its own.
  To remove the app: Windows *Settings -> Apps*; its sign-in goes with it, the notes stay on the server.

### Microsoft Store

From the Store Finote installs without a warning: Microsoft signs it and renews it. It is the same program;
three things differ when it runs from there (`STORE` in `desktop/main.js`): it doesn't renew itself, it keeps
its sign-in in a folder of its own, and Windows gives it its ID.

- **Making the package:** `powershell -ExecutionPolicy Bypass -File desktop\build.ps1 -Store` makes
  `desktop/build/Finote.msix` (not committed). It needs Microsoft's Windows SDK.
- **Once:** reserve the name in Partner Center (*New product -> MSIX or PWA app*), copy the three values under
  *Product management -> Product identity* into `desktop/store/identity.json`, make the package, upload it.
- **Later:** only a change of the program itself needs a new package, with a higher `version` in
  `desktop/package.json`. New versions of the website need nothing.
- The Store's rules that shaped this: a test account for the reviewers (10.3.1), consent before notes are stored
  (10.5.5, the line under the sign-in form), a privacy policy (10.5.1, `privacy.php`).

## Versions

The bottom of *Settings* shows the version, its release date, where it runs (*Website*, *App* for the
phone and Windows app, or *On this computer* for a local copy) and the commit (on Render from
`RENDER_GIT_COMMIT`, on a laptop from `.git`). With every release, raise `FINOTE_VERSION` and `FINOTE_RELEASED`
in `app/bootstrap.php`.

| Version | Released    | What changed |
|---------|-------------|--------------|
| 1.11.0  | 26 Dec 2026 | Whoever signs in with Google no longer needs the Finote password to clear the data, delete the account or choose a new password: a check with Google is enough. Finote's own lists and calendar instead of the browser's, with icons, groups and a search; on a phone they come up from the bottom edge. Press a budget and its details open: what is left, six months against the limit and what the money went to, with *Edit* and *Remove* below. The command for Claude Code has its own *Copy* button |
| 1.10.1  | 25 Dec 2026 | The sign-in and sign-up pages say what people agree to; signing in fits the shortest phones without scrolling, and signing up scrolls less; English says good evening; the Windows app can also be packaged for the Microsoft Store (see *Microsoft Store*) |
| 1.10.0  | 24 Dec 2026 | Nothing is loaded again after saving, changing or deleting: figures, lists and charts change in place, and the page stays where it was. What is saved on another device, in another tab or by an AI app appears by itself within a few seconds. The side menu folds to its icons and opens again, and stays the way it was left. Another month and the report table fit the smallest phones |
| 1.9.1   | 24 Dec 2026 | Press an entry in *Transactions* and its details open, with *Edit* and *Delete* below (deposits, withdrawals, loans and payments can be edited now as well); what the Dashboard and Reports show leads to that entry or goal; no account can end up below zero, neither on the pages nor through an AI app, and the message offers to put the balance right; a first step for somebody who has just signed up; the drawings keep moving by themselves |
| 1.9.0   | 24 Dec 2026 | A fresher look on every page, with the same figures as before: blue for what there is (balance, net worth, forecast); small drawings beside the figures (the last days of an account, the last six months, the days left, shares); debts as cards; a whole card can be pressed, and an empty place at the end of a list offers to add one; a livelier front page. Text is easier to read in light and dark mode, sign-up fits on a laptop without scrolling, and a report always prints in the light look and without an empty page |
| 1.8.0   | 23 Dec 2026 | Nothing typed gets lost: a form keeps what is in it until it is saved, whatever happens (signed out, no signal, server asleep, page closed), waiting entries are saved by themselves and never twice, and an expense or income can be written down without a connection; a new version of Finote signs nobody out any more |
| 1.7.0   | 23 Dec 2026 | A real Windows app, downloaded from the website, instead of the Edge window: it renews itself and signs in with Google through the browser; lighter: nothing keeps moving while a page just stands there, and the next page is asked for while the mouse rests on its link; pages no longer slide sideways, and scroll only when something is out of view; the Hyperliquid form says which password it means |
| 1.6.0   | 23 Dec 2026 | Sign in with a username or email; accounts in 20 other countries' money and 16 kinds of crypto; the owner's Hyperliquid balance; net worth by month, money by account type and end-of-month estimate on the Dashboard; adapts to every screen size up to 4K; installs as an app on Android and iPhone, with a tidier phone layout; the desktop app opens the website, so it always is the same version and signs in with Google; no more 50/30/20 check (it doesn't fit larger amounts) |
| 1.5.0   | 22 Dec 2026 | *Clear all data* in Settings -> Security: start over like a new account |
| 1.4.1   | 21 Dec 2026 | Version in Settings; the desktop app shows the website's AI address |
| 1.4.0   | 21 Dec 2026 | AI apps (MCP): Claude reads and records your money; *Keep me signed in* until Sign out |
| 1.3.0   | 19 Dec 2026 | English and Indonesian; every sign-in opens the Dashboard |
| 1.2.0   | 18 Dec 2026 | Sign in with Google, privacy page, phone layout with a bottom tab bar |
| 1.1.0   | 9 Dec 2026  | Security hardening, Remember me, password reset by email code, short link |
| 1.0.0   | 2 Dec 2026  | Aurora redesign, dark mode, online on Render + Supabase |
