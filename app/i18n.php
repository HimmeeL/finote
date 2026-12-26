<?php
/**
 * Languages: English (the default) and Indonesian.
 *
 * Finote's text is written in English in the code. With Indonesian chosen, t() looks the text up
 * in app/lang/id/*.php (one file per part of the app, each returning [English => Indonesian]).
 * A text that isn't there yet simply stays in English, so nothing ever shows up blank.
 *
 *   t('Save')                                      "Simpan"
 *   t('Welcome back, {name}.', ['name' => $n])     {name} is filled in after translating
 *   tn($n, '{n} transaction', '{n} transactions')  English picks one or many; {n} is filled in
 *   te(...)                                        e(t(...)), for HTML
 *   dn($name)                                      a name Finote gave something itself (see DATA_NAMES)
 *
 * The choice is kept in a cookie (finote_lang, one year), so it also holds on the sign-in pages
 * and needs nothing in the database. Any page switches it with ?lang=en or ?lang=id.
 */

declare(strict_types=1);

const LANGS = ['en' => 'English', 'id' => 'Bahasa Indonesia'];
const LANG_COOKIE = 'finote_lang';

const MONTHS = [
    'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    'id' => ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'],
];
const MONTHS_SHORT = [
    'en' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
    'id' => ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'],
];
/** Sunday first, like date('w'). */
const DAYS_SHORT = [
    'en' => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
    'id' => ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'],
];

/**
 * Names Finote gives things itself: the default categories and the first account (made at sign-up),
 * and the labels the database fills in for a row without its own text. They stay in English in the
 * database, because Finote looks for some of them by name there (transfer fees go to
 * "Fees & charges", Money health counts needs by category name), and are shown in the chosen
 * language. Whatever a user typed is shown exactly as typed.
 */
const DATA_NAMES = [
    'Salary', 'Bonus', 'Freelance', 'Gift', 'Investment return', 'Other income',
    'Food & drinks', 'Transport', 'Shopping', 'Bills & utilities', 'Housing', 'Health', 'Education',
    'Entertainment', 'Family', 'Fees & charges', 'Other expense',
    'Cash', 'Uncategorized', 'Balance adjustment', 'Transfer', 'Transfer fee',
];

/** 'en' or 'id'. */
function lang(): string
{
    if (!isset($GLOBALS['__finote_lang'])) {
        $c = $_COOKIE[LANG_COOKIE] ?? '';
        $GLOBALS['__finote_lang'] = is_string($c) && isset(LANGS[$c]) ? $c : 'en';
    }
    return $GLOBALS['__finote_lang'];
}

/** [English => translation] of the current language ([] for English). */
function lang_dict(): array
{
    static $cache = [];
    $l = lang();
    if ($l === 'en') {
        return [];
    }
    if (!isset($cache[$l])) {
        $dict = [];
        $files = glob(FINOTE_ROOT . '/app/lang/' . $l . '/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $part = require $file;
            if (is_array($part)) {
                $dict = array_replace($dict, $part);   // keeps keys such as "2026" as they are
            }
        }
        $cache[$l] = $dict;
    }
    return $cache[$l];
}

/** The text in the chosen language, with {name} placeholders filled in from $vars. */
function t(string $text, array $vars = []): string
{
    $dict = lang_dict();
    if (isset($dict[$text]) && $dict[$text] !== '') {
        $text = $dict[$text];
    }
    if ($vars) {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }
        $text = strtr($text, $map);
    }
    return $text;
}

/** One or many: English needs both forms, Indonesian uses one. {n} is the number. */
function tn(int|float $n, string $one, string $many, array $vars = []): string
{
    return t((float) $n === 1.0 ? $one : $many, $vars + ['n' => $n]);
}

/** t() escaped for HTML. */
function te(string $text, array $vars = []): string
{
    return e(t($text, $vars));
}

/** A name for display: Finote's own names (DATA_NAMES) in the chosen language, a user's text as typed. */
function dn(?string $name): string
{
    $name = (string) $name;
    return $name !== '' && in_array($name, DATA_NAMES, true) ? t($name) : $name;
}

/**
 * A name typed into a form, for storing: one of Finote's own names typed in the chosen language
 * (e.g. "Tunai" for the Cash account) is stored under its English name, so it stays the same thing.
 */
function data_name_in(string $name): string
{
    if (lang() !== 'en') {
        $want = mb_strtolower(trim($name));
        foreach (DATA_NAMES as $en) {
            if (mb_strtolower(t($en)) === $want) {
                return $en;
            }
        }
    }
    return $name;
}

/** Finote's own names (English, as stored) whose shown name contains $search. */
function data_names_matching(string $search): array
{
    $s = mb_strtolower(trim($search));
    if ($s === '' || lang() === 'en') {
        return [];
    }
    return array_values(array_filter(DATA_NAMES, fn($en) => str_contains(mb_strtolower(t($en)), $s)));
}

/**
 * Rows sorted again by the name people see, when that differs from the stored English one
 * (the database sorted them by the English name). $groupBy keys keep their order first.
 */
function sort_by_shown_name(array $list, string $key = 'name', array $groupBy = []): array
{
    if (lang() === 'en' || count($list) < 2) {
        return $list;
    }
    usort($list, static function (array $a, array $b) use ($key, $groupBy): int {
        foreach ($groupBy as $g) {
            $c = strcmp((string) $a[$g], (string) $b[$g]);
            if ($c !== 0) {
                return $c;
            }
        }
        return strcasecmp(dn($a[$key] ?? ''), dn($b[$key] ?? ''));
    });
    return $list;
}

/**
 * ?lang=en|id on a GET request: remember the choice for a year, then show the same address
 * without it (so a reload or a shared link doesn't switch again).
 */
function lang_switch_request(): void
{
    $want = $_GET['lang'] ?? null;
    if (!is_string($want) || !isset(LANGS[$want]) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || headers_sent()) {
        return;
    }
    if (only_ahead()) {   // nobody has clicked yet, so the language stays
        http_response_code(503);
        exit;
    }
    setcookie(LANG_COOKIE, $want, ['expires' => time() + 365 * 86400, 'path' => '/', 'secure' => is_https(),
        'httponly' => true, 'samesite' => 'Lax']);
    $GLOBALS['__finote_lang'] = $want;
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = lang_safe_path($uri);
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
    unset($query['lang']);
    header('Cache-Control: no-store');
    header('Location: ' . $path . ($query ? '?' . http_build_query($query) : ''));
    exit;
}

/**
 * The path of a request address, always on this site: one leading slash, and no backslashes
 * (browsers read "/\evil.com" as "//evil.com", another site).
 */
function lang_safe_path(string $uri): string
{
    $path = str_replace('\\', '/', (string) parse_url($uri, PHP_URL_PATH));
    return '/' . ltrim($path, '/');
}

/** This page's address with ?lang=$code added (the other query values are kept). */
function lang_url(string $code): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = lang_safe_path($uri);
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
    $query['lang'] = $code;
    return $path . '?' . http_build_query($query);
}

/** The EN | ID switch. */
function lang_switch_html(string $class = ''): string
{
    $h = '<nav class="lang-switch' . ($class !== '' ? ' ' . e($class) : '') . '" aria-label="' . te('Language') . '">';
    foreach (['en' => 'EN', 'id' => 'ID'] as $code => $short) {
        $on = lang() === $code;
        $h .= '<a href="' . e(lang_url($code)) . '" hreflang="' . $code . '" lang="' . $code . '" title="' . e(LANGS[$code]) . '"'
            . ($on ? ' class="is-active" aria-current="true"' : '') . '>' . $short . '</a>';
    }
    return $h . '</nav>';
}

/**
 * Texts that the scripts in assets/js show. The page carries them as JSON (a data block, which the
 * Content-Security-Policy lets through because it never runs) and Finote.t() in app.js reads them.
 */
function js_strings(): array
{
    if (lang() === 'en') {
        return [];
    }
    $out = [];
    foreach (['Dismiss', 'Please confirm', 'Are you sure?', 'Delete', 'From account', 'Account', 'Show password',
              'Hide password', 'Choose one.', 'Fill this in.', 'Enter a valid email address.', 'Use at least 8 characters.',
              'Weak', 'Fair', 'Good', 'Strong', 'A {price} laptop in {n} months.', 'Copied.', 'At today\'s rate: {amount}',
              'Finote is waking up. What you typed is safe and is sent as soon as it is ready.',
              'You are offline. Nothing was sent; what you typed is still here.',
              'No answer from Finote, so it may not be saved yet. What you typed is still here.',
              'You are offline, so nothing was changed.', 'Finote does not answer. Try again in a moment.',
              'No connection. What you typed is safe on this device and is saved by itself once you are connected again.',
              'Finote does not answer yet. What you typed is safe on this device and is saved by itself as soon as it does.',
              'Still waiting for Finote. Leave this page open.', 'This is what you typed before.', 'Start over',
              'Not saved yet. What you typed is kept.', 'Not saved.', 'Not changed.', 'Undo', 'Continue', 'Open', 'Sign in', 'Throw away',
              'Throw away "{what}"? It is not saved in Finote.', 'Throw away "{what}"? Finote stops trying to save it.', 'Not saved yet', 'Being saved…', 'Not saved: {what}',
              '{what}: it can no longer be opened, because what it belongs to is not in Finote any more.',
              'Saved by itself once you are connected', 'Saved by itself as soon as Finote answers', 'Saved by itself after you sign in again',
              'Someone else is signed in here now. What you typed is kept until you sign in again.',
              'Someone else is signed in here now, so nothing was saved.',
              'Something went wrong on the server, so this could not be saved.',
              'Finote does not answer. Nothing was sent; what you typed is still here. Try again in a moment.',
              'Finote is installed. Open it from its own icon.', 'That entry is not in this list.',
              'Go on in your browser. Finote comes back here by itself.', 'Updated with what was just saved somewhere else.',
              'Close', 'Search', 'Nothing found.', 'Previous month', 'Next month', 'Previous year', 'Next year', 'Today', 'Yesterday', 'In a week', 'In a month', 'No date'] as $k) {
        $out[$k] = t($k);
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Dates in the chosen language
// ---------------------------------------------------------------------------

function month_name(int $month, bool $short = false): string
{
    $list = ($short ? MONTHS_SHORT : MONTHS)[lang()];
    return $list[max(1, min(12, $month)) - 1];
}

/** Mon / Sen, for a date (Y-m-d) or a timestamp. */
function day_name_short(string|int $date): string
{
    $ts = is_int($date) ? $date : (int) strtotime($date);
    return DAYS_SHORT[lang()][(int) date('w', $ts)];
}

/** 16 Dec 2026 / 16 Des 2026 */
function fmt_date(?string $date): string
{
    if (!$date) {
        return '-';
    }
    $t = strtotime($date);
    return $t ? date('j', $t) . ' ' . month_name((int) date('n', $t), true) . ' ' . date('Y', $t) : '-';
}

/** 16 Dec / 16 Des */
function fmt_day_month(string $date): string
{
    $t = (int) strtotime($date);
    return date('j', $t) . ' ' . month_name((int) date('n', $t), true);
}

/** A moment: 09:41 when it was today, otherwise 21 Dec 09:41. */
function fmt_clock(string $dt): string
{
    $t = (int) strtotime($dt);
    return (date('Y-m-d', $t) === today() ? '' : fmt_day_month($dt) . ' ') . date('H:i', $t);
}

/** Wed, 16 Dec 2026 / Rab, 16 Des 2026 */
function fmt_weekday_date(string $date): string
{
    return day_name_short($date) . ', ' . fmt_date($date);
}

/** Today / Yesterday / Tomorrow / Mon, 16 Dec 2025 */
function fmt_day(string $date): string
{
    $d = date('Y-m-d', strtotime($date));
    if ($d === today()) {
        return t('Today');
    }
    if ($d === date('Y-m-d', strtotime('-1 day'))) {
        return t('Yesterday');
    }
    if ($d === date('Y-m-d', strtotime('+1 day'))) {
        return t('Tomorrow');
    }
    return fmt_weekday_date($d);
}
