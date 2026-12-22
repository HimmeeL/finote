<?php
/**
 * Money that isn't rupiah: other countries' money and crypto.
 *
 * An account has one currency, chosen when it is made. Rupiah accounts work exactly as before and
 * have no row in account_currency. For the others:
 *
 *   - what happened is kept in the account's own currency (foreign_amounts), so 100 USDC stays 100 USDC;
 *   - transactions.amount and transfers.amount hold what that was worth in rupiah on the day it was
 *     recorded, so budgets, reports and insights keep adding up in rupiah;
 *   - balances are worked out in the account's currency and shown in rupiah at the newest rate.
 *
 * Rates come from a public price list (Coinbase, or CoinGecko when that doesn't answer). The request
 * says nothing about the user. One request serves everybody for ten minutes, and one rate per day is
 * kept, so older months are valued with the rate of their time. Without any rate Finote says so and
 * leaves that money out of the total; it never makes one up.
 */

declare(strict_types=1);

/**
 * min/max: decimals shown. input: decimals that can be typed and stored. coin: a crypto's name at
 * CoinGecko (the others are countries' money).
 * Adding a currency is one row here, if both price lists know it (see fx_fetch()), plus its name in
 * app/lang/id/currency.php.
 */
const CURRENCIES = [
    'IDR'  => ['label' => 'Rupiah',               'min' => 0, 'max' => 0, 'input' => 0],
    // Countries, the ones Indonesians meet most first
    'USD'  => ['label' => 'US dollar',            'min' => 2, 'max' => 2, 'input' => 2],
    'SGD'  => ['label' => 'Singapore dollar',     'min' => 2, 'max' => 2, 'input' => 2],
    'MYR'  => ['label' => 'Malaysian ringgit',    'min' => 2, 'max' => 2, 'input' => 2],
    'EUR'  => ['label' => 'Euro',                 'min' => 2, 'max' => 2, 'input' => 2],
    'GBP'  => ['label' => 'British pound',        'min' => 2, 'max' => 2, 'input' => 2],
    'JPY'  => ['label' => 'Japanese yen',         'min' => 0, 'max' => 0, 'input' => 0],
    'CNY'  => ['label' => 'Chinese yuan',         'min' => 2, 'max' => 2, 'input' => 2],
    'KRW'  => ['label' => 'Korean won',           'min' => 0, 'max' => 0, 'input' => 0],
    'TWD'  => ['label' => 'Taiwan dollar',        'min' => 0, 'max' => 2, 'input' => 2],
    'HKD'  => ['label' => 'Hong Kong dollar',     'min' => 2, 'max' => 2, 'input' => 2],
    'THB'  => ['label' => 'Thai baht',            'min' => 2, 'max' => 2, 'input' => 2],
    'PHP'  => ['label' => 'Philippine peso',      'min' => 2, 'max' => 2, 'input' => 2],
    'VND'  => ['label' => 'Vietnamese dong',      'min' => 0, 'max' => 0, 'input' => 0],
    'INR'  => ['label' => 'Indian rupee',         'min' => 2, 'max' => 2, 'input' => 2],
    'SAR'  => ['label' => 'Saudi riyal',          'min' => 2, 'max' => 2, 'input' => 2],
    'AED'  => ['label' => 'UAE dirham',           'min' => 2, 'max' => 2, 'input' => 2],
    'AUD'  => ['label' => 'Australian dollar',    'min' => 2, 'max' => 2, 'input' => 2],
    'NZD'  => ['label' => 'New Zealand dollar',   'min' => 2, 'max' => 2, 'input' => 2],
    'CAD'  => ['label' => 'Canadian dollar',      'min' => 2, 'max' => 2, 'input' => 2],
    'CHF'  => ['label' => 'Swiss franc',          'min' => 2, 'max' => 2, 'input' => 2],
    // Crypto
    'USDC' => ['label' => 'USD Coin',             'min' => 2, 'max' => 2, 'input' => 8, 'coin' => 'usd-coin'],
    'USDT' => ['label' => 'Tether',               'min' => 2, 'max' => 2, 'input' => 8, 'coin' => 'tether'],
    'BTC'  => ['label' => 'Bitcoin',              'min' => 0, 'max' => 8, 'input' => 8, 'coin' => 'bitcoin'],
    'ETH'  => ['label' => 'Ether',                'min' => 0, 'max' => 6, 'input' => 8, 'coin' => 'ethereum'],
    'HYPE' => ['label' => 'HYPE',                 'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'hyperliquid'],
    'SOL'  => ['label' => 'Solana',               'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'solana'],
    'BNB'  => ['label' => 'BNB',                  'min' => 0, 'max' => 5, 'input' => 8, 'coin' => 'binancecoin'],
    'XRP'  => ['label' => 'XRP',                  'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'ripple'],
    'DOGE' => ['label' => 'Dogecoin',             'min' => 0, 'max' => 2, 'input' => 8, 'coin' => 'dogecoin'],
    'ADA'  => ['label' => 'Cardano',              'min' => 0, 'max' => 2, 'input' => 8, 'coin' => 'cardano'],
    'SUI'  => ['label' => 'Sui',                  'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'sui'],
    'TON'  => ['label' => 'Toncoin',              'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'the-open-network'],
    'LINK' => ['label' => 'Chainlink',            'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'chainlink'],
    'AVAX' => ['label' => 'Avalanche',            'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'avalanche-2'],
    'LTC'  => ['label' => 'Litecoin',             'min' => 0, 'max' => 5, 'input' => 8, 'coin' => 'litecoin'],
    'DOT'  => ['label' => 'Polkadot',             'min' => 0, 'max' => 4, 'input' => 8, 'coin' => 'polkadot'],
];

const FX_FRESH = 600;   // seconds a rate is used before Finote asks for a new one
const FX_RETRY = 120;   // never asks more often than this, also when the price list is down

// ---------------------------------------------------------------------------
// Writing and reading amounts
// ---------------------------------------------------------------------------

/** "US$ 1.234,56" / "1.234,56 SGD" / "0,0125 BTC"; rupiah exactly as money(). */
function cur_money($amount, string $cur = 'IDR', bool $withSign = false): string
{
    if ($cur === 'IDR' || !isset(CURRENCIES[$cur])) {
        return money($amount, $withSign);
    }
    $n = (float) $amount;
    ['min' => $min, 'max' => $max] = CURRENCIES[$cur];
    if ($n != 0.0 && round(abs($n), $max) == 0.0) {
        $max = 8;   // a very small amount is not shown as nothing
    }
    $s = cur_digits($n, $min, $max);
    $sign = trim($s, '0.,') === '' ? '' : ($n < 0 ? '-' : ($withSign ? '+' : ''));
    return $sign . ($cur === 'USD' ? 'US$' . NBSP . $s : $s . NBSP . $cur);
}

/** The bare number for an input field: "1.234,5" (every stored decimal), rupiah as money_plain(). */
function cur_plain($amount, string $cur = 'IDR'): string
{
    return $cur === 'IDR' || !isset(CURRENCIES[$cur]) ? money_plain($amount) : cur_digits((float) $amount, 0, CURRENCIES[$cur]['input']);
}

function cur_digits(float $n, int $min, int $max): string
{
    $max = min($max, max($min, 15 - strlen(number_format(abs($n), 0, '', ''))));   // a float is only exact to 15 digits
    [$int, $frac] = array_pad(explode(',', number_format(abs($n), $max, ',', '.')), 2, '');
    $frac = str_pad(rtrim($frac, '0'), $min, '0');
    return $frac === '' ? $int : "$int,$frac";
}

/**
 * Read a typed amount in a currency: whole rupiah or yen (parse_money), otherwise a number with decimals.
 * "1.234,56" and "1,234.56" are the same; a single point is a decimal sign ("0.5") unless it groups
 * thousands ("1.234", as the form writes them). Null when empty, unreadable or over 12 digits.
 */
function parse_amount($input, string $cur = 'IDR'): int|float|null
{
    if ((CURRENCIES[$cur]['input'] ?? 0) === 0) {
        return parse_money($input);
    }
    $s = is_scalar($input) ? (string) preg_replace('/[^\d.,]+/', '', (string) $input) : '';
    if (!preg_match('/\d/', $s)) {
        return null;
    }
    $dots = substr_count($s, '.');
    $commas = substr_count($s, ',');
    if ($dots && $commas) {
        $sep = strrpos($s, '.') > strrpos($s, ',') ? '.' : ',';   // the last one is the decimal sign
        if (substr_count($s, $sep) > 1) {
            return null;
        }
    } elseif ($dots && preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $s)) {
        $sep = '';
    } elseif ($dots + $commas > 1) {
        return null;
    } else {
        $sep = $dots ? '.' : ($commas ? ',' : '');
    }
    $at = $sep === '' ? strlen($s) : (int) strrpos($s, $sep);
    $int = ltrim((string) preg_replace('/\D+/', '', substr($s, 0, $at)), '0');
    $frac = (string) preg_replace('/\D+/', '', substr($s, $at));
    return strlen($int) > 12 ? null : round((float) (($int ?: '0') . '.' . ($frac !== '' ? $frac : '0')), CURRENCIES[$cur]['input']);
}

// ---------------------------------------------------------------------------
// Which account holds what
// ---------------------------------------------------------------------------

/** The user's accounts that aren't rupiah: [account id => ['currency' => 'USDC', 'opening' => 100.0]]. */
function account_currencies(int $uid): array
{
    if (!isset($GLOBALS['__finote_cur'][$uid])) {
        $out = [];
        foreach (auto_q('account_currency', 'SELECT account_id, currency, opening FROM account_currency WHERE user_id = ?', [$uid])->fetchAll() as $r) {
            if (isset(CURRENCIES[$r['currency']])) {
                $out[(int) $r['account_id']] = ['currency' => $r['currency'], 'opening' => (float) $r['opening']];
            }
        }
        $GLOBALS['__finote_cur'][$uid] = $out;
    }
    return $GLOBALS['__finote_cur'][$uid];
}

/** Forget what account_currencies() read (after accounts were made or removed). */
function account_currencies_changed(int $uid): void
{
    unset($GLOBALS['__finote_cur'][$uid]);
}

/** Currency of one of the user's accounts ('IDR' also when the account isn't theirs). */
function account_currency(int $uid, int $accountId): string
{
    return account_currencies($uid)[$accountId]['currency'] ?? 'IDR';
}

/** Only the rupiah accounts of a list from accounts_with_balance() (savings and debts are in rupiah). */
function rupiah_accounts(array $accounts): array
{
    return array_values(array_filter($accounts, static fn (array $a): bool => $a['currency'] === 'IDR'));
}

/** The tables for money in other currencies exist (made on first use, before any transaction starts). */
function fx_tables_ready(): void
{
    foreach (['account_currency', 'foreign_amounts', 'exchange_rates'] as $table) {
        auto_q($table, "SELECT id FROM $table WHERE id = 0");
    }
}

/**
 * Keep the amounts of an entry in the accounts' own currencies: $native = [account id => amount].
 * $col: transaction_id or transfer_id. Rupiah accounts have nothing to keep.
 */
function foreign_amounts_put(int $uid, string $col, int $entryId, array $native): void
{
    $foreign = account_currencies($uid);
    if (!$foreign) {
        return;
    }
    $col = $col === 'transfer_id' ? 'transfer_id' : 'transaction_id';
    q("DELETE FROM foreign_amounts WHERE $col = ? AND user_id = ?", [$entryId, $uid]);
    foreach ($native as $accountId => $amount) {
        if (isset($foreign[$accountId])) {
            q("INSERT INTO foreign_amounts (user_id, account_id, $col, amount) VALUES (?, ?, ?, ?)",
                [$uid, $accountId, $entryId, number_format((float) $amount, 8, '.', '')]);
        }
    }
}

// ---------------------------------------------------------------------------
// Rates
// ---------------------------------------------------------------------------

/** What $amount is worth in rupiah ($date: on that day; default now), or null when no rate is known. */
function to_rupiah(float $amount, string $cur, ?string $date = null): ?float
{
    if ($cur === 'IDR') {
        return $amount;
    }
    $rate = fx_rate($cur, $date);
    return $rate === null ? null : $amount * $rate;
}

/** Rupiah for one unit: the newest rate, or for an earlier day the one kept for it (else the nearest known). */
function fx_rate(string $cur, ?string $date = null): ?float
{
    if ($cur === 'IDR') {
        return 1.0;
    }
    $newest = fx_rates()[$cur]['idr'] ?? null;
    if ($newest === null || $date === null || $date >= today()) {
        return $newest;
    }
    static $history = [];
    $history[$cur] ??= array_column(rows('SELECT day, idr FROM exchange_rates WHERE currency = ? ORDER BY day', [$cur]), 'idr', 'day');
    $found = null;
    foreach ($history[$cur] as $day => $idr) {
        if ($found !== null && substr((string) $day, 0, 10) > $date) {
            break;
        }
        $found = (float) $idr;   // the last one on or before $date, or the first one ever kept
    }
    return $found ?? $newest;
}

/**
 * The newest rate of every currency: ['USD' => ['idr' => 18387.33, 'at' => '2026-12-22 07:10:52',
 * 'source' => 'Coinbase'], ...]. Asks the price list first when the last answer is over ten minutes old.
 */
function fx_rates(): array
{
    static $rates = null;
    if ($rates === null) {
        $rates = fx_stored();
        $last = $rates['*']['at'] ?? null;                       // the last try, also a failed one
        $age = static fn (?string $at): int => $at === null ? PHP_INT_MAX : abs(time() - (int) strtotime($at));
        if ($age($rates['USD']['at'] ?? null) > FX_FRESH && $age($last) > FX_RETRY && !db()->inTransaction() && fx_my_turn($last)) {
            $new = fx_fetch();
            if ($new) {
                fx_store($new);
                $rates = fx_stored();
            }
        }
        unset($rates['*']);
    }
    return $rates;
}

function fx_stored(): array
{
    $out = [];
    foreach (auto_q('exchange_rates', 'SELECT r.currency, r.idr, r.source, r.fetched_at FROM exchange_rates r
                       JOIN (SELECT currency, MAX(day) AS day FROM exchange_rates GROUP BY currency) n
                         ON n.currency = r.currency AND n.day = r.day')->fetchAll() as $r) {
        $out[$r['currency']] = ['idr' => (float) $r['idr'], 'at' => (string) $r['fetched_at'], 'source' => (string) $r['source']];
    }
    return $out;
}

/**
 * Two pages opening together ask only once: whoever moves the "last try" time (the row '*') goes.
 * Written directly, so the reads this page already did stay valid (q() would drop them).
 */
function fx_my_turn(?string $last): bool
{
    if ($last === null) {
        $st = db()->prepare(sql_insert_ignore("INSERT INTO exchange_rates (currency, day, idr, source, fetched_at) VALUES ('*', '2000-01-01', 0, '', ?)"));
        $st->execute([now_dt()]);
    } else {
        $st = db()->prepare("UPDATE exchange_rates SET fetched_at = ? WHERE currency = '*' AND fetched_at = ?");
        $st->execute([now_dt(), $last]);
    }
    return $st->rowCount() === 1;
}

/** Today's row of each currency is written over until the day ends: one rate per day stays. */
function fx_store(array $rates): void
{
    $values = [];
    foreach ($rates as $cur => [$idr, $source]) {
        array_push($values, $cur, today(), number_format($idr, 8, '.', ''), $source, now_dt());
    }
    $sql = 'INSERT INTO exchange_rates (currency, day, idr, source, fetched_at) VALUES ' . implode(', ', array_fill(0, count($rates), '(?, ?, ?, ?, ?)'));
    $sql .= db_driver() === 'pgsql'
        ? ' ON CONFLICT (currency, day) DO UPDATE SET idr = EXCLUDED.idr, source = EXCLUDED.source, fetched_at = EXCLUDED.fetched_at'
        : ' ON DUPLICATE KEY UPDATE idr = VALUES(idr), source = VALUES(source), fetched_at = VALUES(fetched_at)';
    db()->prepare($sql)->execute($values);
}

/** Ask the price lists: ['USD' => [18387.33, 'Coinbase'], ...], [] when nobody answers. */
function fx_fetch(): array
{
    $want = array_values(array_diff(array_keys(CURRENCIES), ['IDR']));
    $test = http_test_server('rates');
    $out = [];

    // Coinbase: how much of everything one US dollar buys
    [$status, $body] = http_get(($test ?: 'https://api.coinbase.com') . '/v2/exchange-rates?currency=USD');
    $per = $status === 200 ? (json_decode($body, true)['data']['rates'] ?? null) : null;
    if (is_array($per) && is_numeric($per['IDR'] ?? null)) {
        foreach ($want as $cur) {
            $buys = $cur === 'USD' ? 1.0 : (is_numeric($per[$cur] ?? null) ? (float) $per[$cur] : 0.0);
            $idr = $buys > 0 ? (float) $per['IDR'] / $buys : 0.0;
            if (fx_plausible($cur, $idr)) {
                $out[$cur] = [$idr, 'Coinbase'];
            }
        }
    }
    $missing = array_values(array_diff($want, array_keys($out)));
    if (!$missing) {
        return $out;
    }

    // CoinGecko, for what is missing: the price of each coin in rupiah. For countries' money the
    // price of one bitcoin in rupiah and in that money: the rate follows from the two.
    $coins = array_values(array_unique(array_merge(['bitcoin'], array_column(array_intersect_key(CURRENCIES, array_flip($missing)), 'coin'))));
    $money = array_map('strtolower', array_values(array_filter($missing, static fn (string $c): bool => !isset(CURRENCIES[$c]['coin']))));
    [$status, $body] = http_get(($test ?: 'https://api.coingecko.com') . '/api/v3/simple/price?ids=' . implode(',', $coins)
        . '&vs_currencies=' . implode(',', ['idr', ...$money]));
    $price = $status === 200 ? json_decode($body, true) : null;
    $of = static fn (string $coin, string $in): float => is_numeric($price[$coin][$in] ?? null) ? (float) $price[$coin][$in] : 0.0;
    foreach (is_array($price) ? $missing : [] as $cur) {
        $coin = CURRENCIES[$cur]['coin'] ?? null;
        $btc = $coin === null ? $of('bitcoin', strtolower($cur)) : 0.0;
        $idr = $coin !== null ? $of($coin, 'idr') : ($btc > 0 ? $of('bitcoin', 'idr') / $btc : 0.0);
        if (fx_plausible($cur, $idr)) {
            $out[$cur] = [$idr, 'CoinGecko'];
        }
    }
    return $out;
}

/** A broken answer must not turn someone's total into nonsense: a dollar is worth thousands of rupiah. */
function fx_plausible(string $cur, float $idr): bool
{
    [$least, $most] = $cur === 'USD' ? [5000, 100000] : (isset(CURRENCIES[$cur]['coin']) ? [0.01, 1e13] : [0.05, 500000]);
    return is_finite($idr) && $idr > $least && $idr < $most;
}

/** "1 USDC = Rp 18.387" (small ones with decimals: "1 JPY = Rp 113,88") with where and when it is from: [text, "Coinbase, 07:10"], or null. */
function fx_rate_text(string $cur): ?array
{
    $r = fx_rates()[$cur] ?? null;
    if (!$r) {
        return null;
    }
    $idr = $r['idr'];
    $text = $idr >= 1000 ? money($idr) : 'Rp' . NBSP . number_format($idr, $idr >= 1 ? 2 : 4, ',', '.');
    return ['1 ' . $cur . ' = ' . $text, $r['source'] . ', ' . fmt_clock($r['at'])];
}

/** The list for choosing a currency: rupiah, then countries' money, then crypto ("SGD · Singapore dollar", "XRP"). */
function currency_options(string $selected = 'IDR'): string
{
    $groups = ['' => '', t('Other countries') => '', t('Crypto') => ''];
    foreach (CURRENCIES as $code => $c) {
        $group = $code === 'IDR' ? '' : t(isset($c['coin']) ? 'Crypto' : 'Other countries');
        $text = $c['label'] === $code ? $code : $code . ' · ' . t($c['label']);
        $groups[$group] .= '<option value="' . $code . '"' . ($code === $selected ? ' selected' : '') . '>' . e($text) . '</option>';
    }
    $h = '';
    foreach ($groups as $name => $options) {
        $h .= $name === '' ? $options : '<optgroup label="' . e($name) . '">' . $options . '</optgroup>';
    }
    return $h;
}

/** The message when an amount can't be valued because no rate was ever received. */
function fx_missing_error(string $cur): string
{
    return t('Finote can\'t get the {currency} rate right now, so it can\'t tell what this is worth in rupiah. Try again in a few minutes.', ['currency' => $cur]);
}
