<?php
/**
 * The owner's Hyperliquid balance in Finote, read-only.
 *
 * - One Finote account has this: the id in config 'hyperliquid' -> 'owner_id'. Every function here
 *   that reads, saves or shows something asks hyperliquid_allowed() first, so for everybody else it
 *   doesn't exist: no page, no button, and a request made by hand does nothing.
 * - Reading takes nothing but the wallet's public address. Finote never asks for a private key or a
 *   seed phrase, refuses one that is pasted by mistake, and has no code that signs anything, so it
 *   can't trade, transfer or withdraw.
 * - The address is shown shortened, never written to a log and not shared with AI apps (app/mcp.php).
 *   It goes to one place: Hyperliquid's public API.
 *
 * Amounts are in USDC, as Hyperliquid counts them; rupiah follows from Finote's USDC rate. The total is
 * Hyperliquid's own account value (its Portfolio page): perps with their open profit or loss, spot,
 * vaults and staking. Sub-accounts aren't part of that figure, so Finote adds them.
 */

declare(strict_types=1);

const HL_API = 'https://api.hyperliquid.xyz';
const HL_FRESH = 120;      // seconds a balance is shown before Finote reads it again
const HL_RETRY = 60;       // never reads more often than this, also when Hyperliquid doesn't answer
const HL_OLD = 900;        // a balance older than this is marked as old
const HL_SUBS_MAX = 10;    // sub-accounts that are added up

/** What the total is made of. 'trading': accounts where Hyperliquid keeps spot and perps in one balance. */
const HL_PARTS = [
    'trading' => 'Spot and perps',
    'perps'   => 'Perps',
    'spot'    => 'Spot and other',
    'vaults'  => 'Vaults',
    'staking' => 'Staking',
    'subs'    => 'Sub-accounts',
];

/** Is this the one account that may use it? */
function hyperliquid_allowed(int $uid): bool
{
    $owner = (int) (((array) config('hyperliquid', []))['owner_id'] ?? 0);
    return $owner > 0 && $uid === $owner;
}

/** The connected wallet (a row of hyperliquid_links); null when there is none, and always for others. */
function hyperliquid_link(int $uid): ?array
{
    if (!hyperliquid_allowed($uid)) {
        return null;
    }
    return auto_q('hyperliquid_links', 'SELECT * FROM hyperliquid_links WHERE user_id = ?', [$uid])->fetch() ?: null;
}

/**
 * The money on Hyperliquid, or null when no wallet is connected (always null for others):
 *   total       in USDC, sub-accounts included
 *   idr         in rupiah; null while no USDC rate is known
 *   parts       ['perps' => 12.5, ...] (keys: HL_PARTS), together the total; [] when it can't be split
 *   day, month  profit or loss over 24 hours and 30 days, in USDC
 *   at          when Hyperliquid gave this answer
 *   old         true: Hyperliquid isn't answering, this is the last known balance
 *   history     what it was worth at past month ends: ['2026-11' => [seconds off, USDC], ...]
 * Reads it again when the last answer is over two minutes old.
 */
function hyperliquid_balance(int $uid): ?array
{
    static $seen = [];
    if (array_key_exists($uid, $seen)) {
        return $seen[$uid];
    }
    $link = hyperliquid_link($uid);
    if (!$link) {
        return $seen[$uid] = null;
    }
    $now = json_decode((string) $link['snapshot'], true);
    $at = (string) $link['fetched_at'];
    $age = static fn (string $t): int => abs(time() - (int) strtotime($t));
    if ($age($at) > HL_FRESH && $age((string) $link['checked_at']) > HL_RETRY && !db()->inTransaction() && hl_my_turn($link)) {
        $new = hl_read((string) $link['address'], $now['history'] ?? []);
        if ($new) {
            [$now, $at] = [$new, now_dt()];
            // directly, so the reads this page already did stay valid (q() would drop them)
            db()->prepare('UPDATE hyperliquid_links SET snapshot = ?, fetched_at = ? WHERE id = ? AND address = ?')
                ->execute([json_encode($new), $at, $link['id'], $link['address']]);
        }
    }
    if (!is_array($now) || !isset($now['total'])) {
        return $seen[$uid] = null;
    }
    return $seen[$uid] = $now + ['idr' => to_rupiah((float) $now['total'], 'USDC'), 'at' => $at, 'old' => $age($at) > HL_OLD];
}

/** What it was worth in USDC at the end of a past month ('2026-11'), or null when that isn't known. */
function hyperliquid_at_month_end(int $uid, string $ym): ?float
{
    $v = hyperliquid_balance($uid)['history'][$ym][1] ?? null;
    return $v === null ? null : (float) $v;
}

/** Connect a wallet, after asking Hyperliquid about it. Returns what is wrong, or null when it is done. */
function hyperliquid_connect(int $uid, string $address): ?string
{
    if (!hyperliquid_allowed($uid)) {
        throw new LogicException('Hyperliquid is only for the owner of this Finote');
    }
    $address = strtolower(trim($address));
    if (preg_match('/^(0x)?[0-9a-f]{64}$/', $address) || preg_match('/^[a-z]+(\s+[a-z]+){11,}$/', $address)) {
        return hl_text_secret();
    }
    if (!preg_match('/^0x[0-9a-f]{40}$/', $address)) {
        return hl_text_address();
    }
    $role = hl_ask(['role' => ['userRole', $address]])['role']['role'] ?? null;
    if ($role === 'missing') {
        return t('Hyperliquid doesn\'t know this address. Check it for a typing mistake.');
    }
    if ($role === 'agent') {
        return t('That is the address of an API wallet, which holds no money. Use the address of your main account.');
    }
    if ($role === 'vault') {
        return t('That is the address of a vault. Use the address of your main account: your share in vaults is counted there.');
    }
    $now = in_array($role, ['user', 'subAccount'], true) ? hl_read($address) : null;
    if (!$now) {
        return t('Hyperliquid isn\'t answering right now. Try again in a few minutes.');
    }
    hyperliquid_link($uid);   // makes the table when it isn't there yet; that can't happen inside a transaction
    db_transaction(function () use ($uid, $address, $now): void {
        q('DELETE FROM hyperliquid_links WHERE user_id = ?', [$uid]);
        q('INSERT INTO hyperliquid_links (user_id, address, snapshot, fetched_at, checked_at, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$uid, $address, json_encode($now), now_dt(), now_dt(), now_dt()]);
    });
    return null;
}

function hl_text_secret(): string
{
    return t('That looks like a private key or seed phrase. Finote never needs it, and nothing was saved. Don\'t paste it anywhere: whoever has it can take your money.');
}

function hl_text_address(): string
{
    return t('That isn\'t a wallet address. It starts with 0x, followed by 40 characters (0-9 and a-f).');
}

/** Forget the wallet and everything that was read from it. */
function hyperliquid_disconnect(int $uid): bool
{
    return hyperliquid_link($uid) && q('DELETE FROM hyperliquid_links WHERE user_id = ?', [$uid])->rowCount() > 0;
}

/** "0x1a2b…9f0e": enough to recognise it. */
function hyperliquid_short_address(string $address): string
{
    return substr($address, 0, 6) . '…' . substr($address, -4);
}

// ---------------------------------------------------------------------------
// Reading
// ---------------------------------------------------------------------------

/** Two pages opening together read once: whoever moves checked_at goes. */
function hl_my_turn(array $link): bool
{
    $st = db()->prepare('UPDATE hyperliquid_links SET checked_at = ? WHERE id = ? AND checked_at = ?');
    $st->execute([now_dt(), $link['id'], $link['checked_at']]);
    return $st->rowCount() === 1;
}

/**
 * Everything Finote keeps about an address (total, parts, day, month, history), or null when
 * Hyperliquid doesn't answer or a part of the total is missing. $known: month ends read earlier.
 */
function hl_read(string $address, array $known = []): ?array
{
    $a = hl_ask([
        'value'   => ['portfolio', $address],
        'subs'    => ['subAccounts', $address],
        'mode'    => ['userAbstraction', $address],
        'perps'   => ['clearinghouseState', $address],
        'vaults'  => ['userVaultEquities', $address],
        'staking' => ['delegatorSummary', $address],
    ]);
    $main = hl_portfolio($a['value'] ?? null);
    if (!$main || !array_key_exists('subs', $a)) {
        return null;
    }
    $staked = 0.0;
    foreach (['delegated', 'undelegated', 'totalPendingWithdrawal'] as $k) {
        $staked += hl_number($a['staking'][$k] ?? null) ?? 0.0;
    }
    $more = [];
    foreach (array_slice(is_array($a['subs']) ? $a['subs'] : [], 0, HL_SUBS_MAX) as $i => $sub) {
        $of = strtolower((string) ($sub['subAccountUser'] ?? ''));
        if (preg_match('/^0x[0-9a-f]{40}$/', $of)) {
            $more["sub$i"] = ['portfolio', $of];
        }
    }
    $b = hl_ask($more + ($staked > 0 ? ['prices' => ['allMids', null]] : []));

    $all = $main;
    $subs = 0.0;
    foreach (array_keys($more) as $k) {
        $sub = hl_portfolio($b[$k] ?? null);
        if (!$sub) {
            return null;   // a total without this sub-account would be wrong
        }
        $subs += $sub['total'];
        foreach (['total', 'day', 'month'] as $n) {
            $all[$n] += $sub[$n];
        }
        foreach ($sub['history'] as $ym => [$off, $v]) {
            $all['history'][$ym] = [max($off, $all['history'][$ym][0]), $all['history'][$ym][1] + $v];
        }
    }
    foreach ($known as $ym => $end) {   // the reading closest to each month end stays
        if (!isset($all['history'][$ym]) || $end[0] < $all['history'][$ym][0]) {
            $all['history'][$ym] = $end;
        }
    }
    krsort($all['history']);
    $all['history'] = array_slice($all['history'], 0, 24, true);
    $all['parts'] = hl_split($main['total'], $a, $staked > 0 ? $staked * (hl_number($b['prices']['@107'] ?? null) ?? NAN) : 0.0);
    if ($all['parts'] && $more) {
        $all['parts']['subs'] = $subs;
    }
    return $all;
}

/**
 * Split the account value. Vaults, staking and (when kept apart) perps are counted one by one and the
 * rest is spot, so the parts always add up to the total. [] when an answer is missing or doesn't fit.
 */
function hl_split(float $total, array $a, float $staking): array
{
    $parts = ['vaults' => 0.0, 'staking' => $staking];
    if (!is_array($a['vaults'] ?? null) || !is_array($a['staking'] ?? null) || is_nan($staking)) {
        return [];
    }
    foreach ($a['vaults'] as $v) {
        $parts['vaults'] += hl_number($v['equity'] ?? null) ?? 0.0;
    }
    $rest = 'trading';
    if (in_array($a['mode'] ?? '', ['default', 'disabled', 'dexAbstraction'], true)) {   // spot and perps kept apart
        $rest = 'spot';
        $perps = hl_number($a['perps']['marginSummary']['accountValue'] ?? null);
        if ($perps === null) {
            return [];
        }
        $parts['perps'] = $perps;
    }
    $left = $total - array_sum($parts);
    if ($left < 0) {   // prices moved between two answers: take it off the biggest part
        if (-$left > max(1.0, $total * .03)) {
            return [];
        }
        $parts[array_search(max($parts), $parts, true)] += $left;
        $left = 0.0;
    }
    $parts[$rest] = $left;
    return $parts;
}

/** A 'portfolio' answer: total, day and month (profit or loss) and history (month ends); null when it isn't one. */
function hl_portfolio(mixed $answer): ?array
{
    $periods = [];
    foreach (is_array($answer) ? $answer : [] as $pair) {
        if (is_array($pair) && is_string($pair[0] ?? null) && is_array($pair[1] ?? null)) {
            $periods[$pair[0]] = $pair[1];
        }
    }
    $points = static function (string $period, string $what) use ($periods): array {   // [unix time => number]
        $out = [];
        foreach (is_array($periods[$period][$what] ?? null) ? $periods[$period][$what] : [] as $p) {
            $v = hl_number($p[1] ?? null);
            if ($v !== null && is_numeric($p[0] ?? null)) {
                $out[(int) ($p[0] / 1000)] = $v;
            }
        }
        ksort($out);
        return $out;
    };
    $day = $points('day', 'accountValueHistory');
    if (!$day) {
        return null;
    }
    $values = $day + $points('week', 'accountValueHistory') + $points('month', 'accountValueHistory') + $points('allTime', 'accountValueHistory');
    ksort($values);
    $history = [];
    for ($i = 1; $i <= 12; $i++) {
        [$y, $m] = shift_month((int) date('Y'), (int) date('n'), -$i);
        $end = (int) strtotime(month_bounds($y, $m)[1] . ' 23:59:59');
        $best = [0, 0.0];   // before the first reading there was nothing
        if ($end >= array_key_first($values)) {
            $best = [PHP_INT_MAX, 0.0];
            foreach ($values as $at => $v) {
                if (abs($at - $end) < $best[0]) {
                    $best = [abs($at - $end), $v];
                }
            }
        }
        $history[ym($y, $m)] = $best;
    }
    $gain = static fn (string $period): float => ($g = $points($period, 'pnlHistory')) ? end($g) : 0.0;
    return ['total' => end($day), 'day' => $gain('day'), 'month' => $gain('month'), 'history' => $history];
}

/** Hyperliquid writes numbers as text: "12.5" is 12.5; anything that isn't a sensible number is null. */
function hl_number(mixed $v): ?float
{
    return is_numeric($v) && is_finite((float) $v) && abs((float) $v) < 1e12 ? (float) $v : null;
}

/**
 * Questions to Hyperliquid's info API, all at the same time: ['name' => [type, address or null], ...].
 * Back come the answers by name; one that failed is left out (null is a real answer: no sub-accounts).
 */
function hl_ask(array $questions): array
{
    $requests = [];
    foreach ($questions as $k => [$type, $address]) {
        $requests[$k] = ['url' => (http_test_server('hyperliquid') ?: HL_API) . '/info',
                         'json' => (string) json_encode(['type' => $type] + ($address === null ? [] : ['user' => $address]))];
    }
    $out = [];
    // 4 seconds to connect: every answer is needed, and a home network can be slow
    foreach ($requests ? http_all($requests, 4) : [] as $k => [$status, $body]) {
        $data = json_decode($body, true);
        if ($status === 200 && ($data !== null || trim($body) === 'null')) {
            $out[$k] = $data;
        } elseif ($status !== 0) {   // 0: no answer at all, which http_all() has logged
            error_log("Finote Hyperliquid: {$questions[$k][0]} gave HTTP $status" . ($status === 200 ? ' without JSON' : ''));
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Showing it (Accounts and Settings)
// ---------------------------------------------------------------------------

/** The balance, what it is worth in rupiah, what it is made of and how it did. */
function hyperliquid_figures(array $hl): void
{
    ?>
            <div class="acc-card__main">
                <span class="text-xs text-3 fw-600"><?= te('Balance') ?></span>
                <div class="acc-card__balance num <?= $hl['total'] < 0 ? 'text-expense' : '' ?>"<?= figure_ems(cur_money($hl['total'], 'USDC')) ?>><?= e(cur_money($hl['total'], 'USDC')) ?></div>
                <span class="text-sm text-2 fw-600 num"><?= $hl['idr'] === null ? te('No {currency} rate yet, so it is not in your total.', ['currency' => 'USDC']) : '≈ ' . e(money($hl['idr'])) ?></span>
            </div>
            <div class="acc-card__figures">
            <?php $parts = array_filter($hl['parts'] ?? [], static fn ($v): bool => abs($v) >= .005); if ($parts): ?>
            <dl class="figures num">
                <?php foreach (HL_PARTS as $k => $label): if (isset($parts[$k])): ?>
                    <div><dt><?= te($label) ?></dt><dd><?= e(cur_money($parts[$k], 'USDC')) ?></dd></div>
                <?php endif; endforeach; ?>
            </dl>
            <?php endif; ?>
            <dl class="figures num">
                <?php foreach (['day' => 'Profit or loss, 24 hours', 'month' => 'Profit or loss, 30 days'] as $k => $label): $v = (float) ($hl[$k] ?? 0); ?>
                    <div><dt><?= te($label) ?></dt><dd class="<?= $v >= .005 ? 'text-income' : ($v <= -.005 ? 'text-expense' : '') ?>"><?= e(cur_money($v, 'USDC', true)) ?></dd></div>
                <?php endforeach; ?>
            </dl>
            </div>
            <?php if ($hl['old']): ?>
            <div class="callout callout--warning"><?= icon('cloud-off') ?><span><?= te('Hyperliquid isn\'t answering right now. This is the balance from {time}.', ['time' => fmt_clock($hl['at'])]) ?></span></div>
            <?php endif;
}
