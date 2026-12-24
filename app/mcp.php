<?php
/**
 * Finote's MCP server (Model Context Protocol, https://modelcontextprotocol.io): what an AI app
 * such as Claude can do with the signed-in user's Finote. One POST per JSON-RPC message, answered
 * with JSON; no sessions, no event stream.
 *
 * Two generations of MCP clients are served:
 * - 2026-07-28 ("modern"): every request carries params._meta (protocol version, client
 *   capabilities), the headers MCP-Protocol-Version, Mcp-Method and Mcp-Name repeat the body,
 *   server/discover describes the server, and results say resultType "complete".
 * - 2025-03-26 to 2025-11-25: an "initialize" handshake first, then plain requests.
 *
 * Tools (mcp_tools()): get_overview, list_transactions, add_transactions, update_transaction,
 * delete_transaction. Saving goes through check_money_entry() / write_money_entry() in
 * app/finance.php, the same rules as the Transactions page. Answers are in English for the AI;
 * money is whole rupiah.
 */

const MCP_MODERN = ['2026-07-28'];
const MCP_LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];
const MCP_SERVER = ['name' => 'finote', 'title' => 'Finote', 'version' => FINOTE_VERSION];

/** A tool's arguments were wrong: the message goes back to the AI so it can fix them. */
class McpInputError extends RuntimeException
{
}

function mcp_serve(): never
{
    try {
        mcp_handle();
    } catch (Throwable $e) {
        error_log('Finote MCP: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        ai_json($e instanceof FinoteDbUnavailable ? 503 : 500,
            mcp_error($GLOBALS['__mcp_id'] ?? null, -32603, 'Finote had a problem and could not finish. Try again in a moment.'));
    }
}

function mcp_handle(): never
{
    // Web pages on other sites must not use this (the MCP spec asks servers to check Origin).
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && !mcp_origin_ok($origin)) {
        ai_json(403, mcp_error(null, -32600, 'Requests from this origin are not allowed.'));
    }
    if (ai_origin() === '') {
        ai_json(400, mcp_error(null, -32600, 'Unknown host name.'));
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        // No event stream (GET) and no sessions to end (DELETE): only POST.
        ai_json(405, mcp_error(null, -32600, 'Send MCP messages with POST.'), ['Allow: POST']);
    }

    // Not signed in (or the token ended): 401 starts the sign-in in the AI app.
    $token = ai_bearer();
    $grant = ai_grant_for_token($token);
    if (!$grant) {
        $slash = str_ends_with((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
        $meta = ai_origin() . url('.well-known/oauth-protected-resource/mcp' . ($slash ? '/' : ''));
        ai_json(401, ['error' => 'invalid_token', 'error_description' => 'Sign in to Finote to use it.'],
            ['WWW-Authenticate: Bearer resource_metadata="' . $meta . '", scope="' . AI_SCOPE . '"'
                . ($token !== '' ? ', error="invalid_token", error_description="The token is not valid or has expired"' : '')]);
    }
    mcp_touch($grant);

    $raw = (string) file_get_contents('php://input', false, null, 0, 1000001);
    if (strlen($raw) > 1000000) {
        ai_json(413, mcp_error(null, -32600, 'The message is too large.'));
    }
    $msg = json_decode($raw, true, 64);
    if (!is_array($msg)) {
        ai_json(400, mcp_error(null, -32700, 'Parse error: send one JSON-RPC message.'));
    }
    if (array_is_list($msg)) {
        ai_json(400, mcp_error(null, -32600, 'Batches are not supported: send one message per request.'));
    }
    if (($msg['jsonrpc'] ?? null) !== '2.0') {
        ai_json(400, mcp_error(null, -32600, 'Not a JSON-RPC 2.0 message.'));
    }
    if (!array_key_exists('method', $msg)) {
        if (array_key_exists('result', $msg) || array_key_exists('error', $msg)) {
            mcp_accepted();   // an answer to the server: Finote never asks anything, so nothing to do
        }
        ai_json(400, mcp_error(null, -32600, 'Invalid request.'));
    }
    $method = $msg['method'];
    if (!is_string($method)) {
        ai_json(400, mcp_error(null, -32600, 'The method must be text.'));
    }
    if (!array_key_exists('id', $msg)) {
        mcp_accepted();   // a notification, such as notifications/initialized
    }
    $id = $msg['id'];
    if (!is_string($id) && !is_int($id)) {
        ai_json(400, mcp_error(null, -32600, 'The id must be a string or a whole number.'));
    }
    $GLOBALS['__mcp_id'] = $id;
    $params = $msg['params'] ?? [];
    if (!is_array($params) || (array_is_list($params) && $params !== [])) {
        ai_json(400, mcp_error($id, -32602, 'params must be an object.'));
    }
    $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];

    if ($method === 'initialize') {
        mcp_initialize($id, $params);
    }
    if (array_key_exists('io.modelcontextprotocol/protocolVersion', $meta)) {
        mcp_modern($id, $method, $params, $meta, $grant);
    }
    mcp_legacy($id, $method, $params, $grant);
}

/** Origins that may send requests: this site, Claude, and pages on this computer (developer tools). */
function mcp_origin_ok(string $origin): bool
{
    return $origin === ai_origin() || in_array($origin, ['https://claude.ai', 'https://claude.com'], true)
        || (bool) preg_match('#^http://(localhost|127\.0\.0\.1)(:\d{1,5})?$#', $origin);
}

/** Note the connection as used (at most every 5 minutes, and once after each new access token). */
function mcp_touch(array $g): void
{
    if ($g['access_used_at'] === null || strtotime((string) $g['last_used_at']) < time() - 300) {
        $now = now_dt();
        ai_exec('UPDATE ai_grants SET access_used_at = COALESCE(access_used_at, ?), last_used_at = ? WHERE id = ?', [$now, $now, $g['id']]);
    }
}

/** At most AI_CALLS_PER_WINDOW tool calls per connection per 10 minutes. */
function mcp_rate_ok(array $g): bool
{
    if (strtotime((string) ($g['window_at'] ?? '')) < time() - 600) {
        ai_exec('UPDATE ai_grants SET window_at = ?, window_calls = 1 WHERE id = ?', [now_dt(), $g['id']]);
        return true;
    }
    if ((int) $g['window_calls'] >= AI_CALLS_PER_WINDOW) {
        return false;
    }
    ai_exec('UPDATE ai_grants SET window_calls = window_calls + 1 WHERE id = ?', [$g['id']]);
    return true;
}

// ---------------------------------------------------------------------------
// The two generations
// ---------------------------------------------------------------------------

/** 2025 clients start with "initialize". No session is made: every request stands alone. */
function mcp_initialize($id, array $params): never
{
    $asked = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
    ai_json(200, mcp_result($id, [
        'protocolVersion' => in_array($asked, MCP_LEGACY, true) ? $asked : MCP_LEGACY[0],
        'capabilities'    => ['tools' => ['listChanged' => false]],
        'serverInfo'      => MCP_SERVER,
        'instructions'    => mcp_instructions(),
    ], false));
}

function mcp_legacy($id, string $method, array $params, array $grant): never
{
    // MCP-Protocol-Version (2025-06-18 and later); a request without it counts as 2025-03-26.
    $v = (string) ($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '');
    if (in_array($v, MCP_MODERN, true)) {
        ai_json(400, mcp_error($id, -32602, 'params._meta must carry io.modelcontextprotocol/protocolVersion and io.modelcontextprotocol/clientCapabilities.'));
    }
    if ($v !== '' && !in_array($v, MCP_LEGACY, true)) {
        ai_json(400, mcp_error($id, -32022, 'Unsupported protocol version.', ['supported' => array_merge(MCP_MODERN, MCP_LEGACY), 'requested' => $v]));
    }
    match ($method) {
        'ping'       => ai_json(200, mcp_result($id, [], false)),
        'tools/list' => ai_json(200, mcp_result($id, ['tools' => mcp_tool_catalog()], false)),
        'tools/call' => mcp_call($id, $params, $grant, false),
        default      => ai_json(200, mcp_error($id, -32601, 'Method not found: ' . mb_substr($method, 0, 80))),
    };
}

function mcp_modern($id, string $method, array $params, array $meta, array $grant): never
{
    $v = $meta['io.modelcontextprotocol/protocolVersion'];
    if (!is_string($v) || !in_array($v, MCP_MODERN, true)) {
        ai_json(400, mcp_error($id, -32022, 'Unsupported protocol version.', ['supported' => MCP_MODERN, 'requested' => $v]));
    }
    if (!is_array($meta['io.modelcontextprotocol/clientCapabilities'] ?? null)) {
        ai_json(400, mcp_error($id, -32602, 'params._meta must carry io.modelcontextprotocol/clientCapabilities.'));
    }
    // The headers must say the same as the body (so a proxy that reads them can't be fooled).
    $mismatch = static fn (string $what) => ai_json(400, mcp_error($id, -32020, 'Header mismatch: ' . $what));
    if (($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null) !== $v) {
        $mismatch('the MCP-Protocol-Version header must be ' . $v . '.');
    }
    if (($_SERVER['HTTP_MCP_METHOD'] ?? null) !== $method) {
        $mismatch('the Mcp-Method header must be ' . mb_substr($method, 0, 80) . '.');
    }
    if (in_array($method, ['tools/call', 'resources/read', 'prompts/get'], true)) {
        $name = $method === 'resources/read' ? ($params['uri'] ?? null) : ($params['name'] ?? null);
        if (is_string($name) && mcp_header_value($_SERVER['HTTP_MCP_NAME'] ?? null) !== $name) {
            $mismatch('the Mcp-Name header must match params.' . ($method === 'resources/read' ? 'uri' : 'name') . '.');
        }
    }
    match ($method) {
        'server/discover' => ai_json(200, mcp_result($id, [
            'supportedVersions' => MCP_MODERN,
            'capabilities'      => ['tools' => new stdClass()],
            'instructions'      => mcp_instructions(),
        ], true)),
        'ping'       => ai_json(200, mcp_result($id, [], true)),
        'tools/list' => ai_json(200, mcp_result($id, ['tools' => mcp_tool_catalog()], true)),
        'tools/call' => mcp_call($id, $params, $grant, true),
        default      => ai_json(404, mcp_error($id, -32601, 'Method not found: ' . mb_substr($method, 0, 80))),
    };
}

/** A header value, decoded when it uses the =?base64?...?= form. */
function mcp_header_value($v): ?string
{
    if (!is_string($v)) {
        return null;
    }
    if (preg_match('/^=\?base64\?([A-Za-z0-9+\/]*={0,2})\?=$/', $v, $m)) {
        $d = base64_decode($m[1], true);
        return $d === false ? null : $d;
    }
    return $v;
}

function mcp_result($id, array $result, bool $modern): array
{
    if ($modern) {
        $result = ['resultType' => 'complete'] + $result
            + ['_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => MCP_SERVER['name'], 'version' => MCP_SERVER['version']]]];
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result ?: new stdClass()];
}

function mcp_error($id, int $code, string $message, $data = null): array
{
    $err = ['code' => $code, 'message' => $message];
    if ($data !== null) {
        $err['data'] = $data;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $err];
}

/** 202 Accepted with no body: the answer to a notification. */
function mcp_accepted(): never
{
    http_response_code(202);
    header('Cache-Control: no-store');
    exit;
}

function mcp_instructions(): string
{
    return 'Finote is the user\'s own money notebook, in Indonesian rupiah (IDR). Start with get_overview: it gives today\'s date '
        . 'and the accounts and categories with their IDs, plus this month\'s totals, budgets, savings goals and debts. '
        . 'Amounts are whole rupiah, without decimals or separators (25rb = 25000, 1,5 juta = 1500000). An account with a '
        . '"currency" (such as USD, SGD or USDC) is different: amounts in it are in that currency, decimals allowed '
        . '(12.5), and Finote works out the rupiah value itself. Dates are YYYY-MM-DD '
        . 'in Asia/Jakarta time; a date after today makes an entry scheduled. To record several entries, send them together '
        . 'in one add_transactions call. Use the account and category the user named; when that is unclear, ask instead of '
        . 'guessing. list_transactions gives each entry a ref (transaction:ID or transfer:ID) for update_transaction and '
        . 'delete_transaction. Savings, debts and balance adjustments are read-only here: the user manages them in Finote.';
}

// ---------------------------------------------------------------------------
// Tools
// ---------------------------------------------------------------------------

function mcp_tools(): array
{
    $int = static fn (string $d): array => ['type' => 'integer', 'minimum' => 1, 'description' => $d];
    $any = static fn (string $d): array => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => MONEY_MAX, 'description' => $d];
    $date = static fn (string $d): array => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => $d];
    $entry = [
        'type'          => ['type' => 'string', 'enum' => ['expense', 'income', 'transfer'],
                            'description' => 'expense: money leaves account_id. income: money arrives in account_id. transfer: money moves from account_id to to_account_id.'],
        'amount'        => $any('Whole rupiah, e.g. 25000 for 25rb. If account_id has a currency: the amount in that currency, e.g. 12.5.'),
        'account_id'    => $int('The account the money leaves (expense, transfer) or arrives in (income). IDs come from get_overview.'),
        'to_account_id' => $int('Transfer only: the account the money goes to.'),
        'received'      => $any('Transfer between accounts in different currencies only (then required): what arrives in to_account_id, in its currency.'),
        'fee'           => ['type' => 'number', 'minimum' => 0, 'maximum' => MONEY_MAX, 'description' => 'Transfer only: a fee taken from account_id, in its currency, saved as an expense. Optional.'],
        'category_id'   => $int('Income or expense: a category of the same type, from get_overview. Optional.'),
        'date'          => $date('YYYY-MM-DD. Default: today (Asia/Jakarta). A later date makes the entry scheduled.'),
        'description'   => ['type' => 'string', 'maxLength' => 255, 'description' => 'A short note, e.g. "Nasi goreng". Optional.'],
    ];
    $ref = ['type' => 'string', 'pattern' => '^(transaction|transfer):\d+$', 'description' => 'The entry\'s ref from list_transactions, e.g. transaction:123 or transfer:45.'];
    $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    return [
        'get_overview' => [
            'title'       => 'Finote overview',
            'description' => 'Today\'s date; the user\'s accounts (id, name, type, balance as of today; an account that is not in rupiah also has its currency and balance_idr); income and expense categories (id, name); '
                . 'income, expense and net for a month (default: this month); that month\'s budgets; active savings goals and debts. '
                . 'Call this first: the other tools need its IDs.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'month' => ['type' => 'string', 'pattern' => '^\d{4}-(0[1-9]|1[0-2])$', 'description' => 'YYYY-MM for the totals and budgets. Default: this month.'],
            ], 'additionalProperties' => false],
            'annotations' => $read,
            'run'         => 'mcp_tool_overview',
        ],
        'list_transactions' => [
            'title'       => 'List transactions',
            'description' => 'Entries between two dates (default: this month), newest first: income, expenses and transfers, plus read-only '
                . 'savings, debt and balance-adjustment movements. Each entry has a ref for update_transaction and delete_transaction. '
                . 'Filter by type, account, category or text.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'from'        => $date('First day, YYYY-MM-DD. Default: the first day of this month.'),
                'to'          => $date('Last day, YYYY-MM-DD. Default: the last day of this month (entries after today are scheduled).'),
                'type'        => ['type' => 'string', 'enum' => ['income', 'expense', 'transfer', 'other'], 'description' => 'Only this kind. other: savings, debts and balance adjustments.'],
                'account_id'  => $int('Only entries of this account.'),
                'category_id' => $int('Only entries of this category.'),
                'search'      => ['type' => 'string', 'maxLength' => 80, 'description' => 'Text in the description or category name.'],
                'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'At most this many entries. Default 50.'],
            ], 'additionalProperties' => false],
            'annotations' => $read,
            'run'         => 'mcp_tool_transactions',
        ],
        'add_transactions' => [
            'title'       => 'Add transactions',
            'description' => 'Record incomes, expenses or transfers: 1 to 100 entries in one call. Either all of them are saved or none: '
                . 'when an entry is wrong, nothing is saved and every problem is listed. An account cannot be left below zero.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => [
                    'type' => 'object', 'properties' => $entry, 'required' => ['type', 'amount', 'account_id'], 'additionalProperties' => false,
                ]],
            ], 'required' => ['items'], 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            'run'         => 'mcp_tool_add',
        ],
        'update_transaction' => [
            'title'       => 'Change a transaction',
            'description' => 'Change an income, expense or transfer by its ref. Give only the fields to change. A new type turns it into '
                . 'another kind of entry, and its ref changes.',
            'inputSchema' => ['type' => 'object', 'properties' => ['ref' => $ref] + array_replace($entry, [
                'category_id' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'New category of the same type, or null for none.'],
                'description' => ['type' => 'string', 'maxLength' => 255, 'description' => 'New note; empty text removes it.'],
            ]), 'required' => ['ref'], 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            'run'         => 'mcp_tool_update',
        ],
        'delete_transaction' => [
            'title'       => 'Delete a transaction',
            'description' => 'Delete an income, expense or transfer by its ref (a transfer\'s fee goes with it). This cannot be undone.',
            'inputSchema' => ['type' => 'object', 'properties' => ['ref' => $ref], 'required' => ['ref'], 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            'run'         => 'mcp_tool_delete',
        ],
    ];
}

/** tools/list: the same list for everyone, always in this order. */
function mcp_tool_catalog(): array
{
    $out = [];
    foreach (mcp_tools() as $name => $t) {
        $out[] = ['name' => $name, 'title' => $t['title'], 'description' => $t['description'], 'inputSchema' => $t['inputSchema'], 'annotations' => $t['annotations']];
    }
    return $out;
}

function mcp_call($id, array $params, array $grant, bool $modern): never
{
    $name = $params['name'] ?? null;
    $tools = mcp_tools();
    if (!is_string($name) || !isset($tools[$name])) {
        ai_json(200, mcp_error($id, -32602, 'Unknown tool: ' . (is_string($name) ? mb_substr($name, 0, 80) : '(none)')));
    }
    $args = $params['arguments'] ?? [];
    if (!is_array($args) || (array_is_list($args) && $args !== [])) {
        ai_json(200, mcp_error($id, -32602, 'arguments must be an object.'));
    }
    if (!mcp_rate_ok($grant)) {
        ai_json(200, mcp_result($id, mcp_tool_answer(null, 'Too many requests from this app. Wait a few minutes, then try again.'), $modern));
    }
    try {
        $data = $tools[$name]['run']((int) $grant['user_id'], $args);
        ai_json(200, mcp_result($id, mcp_tool_answer($data), $modern));
    } catch (McpInputError $e) {
        ai_json(200, mcp_result($id, mcp_tool_answer(null, $e->getMessage()), $modern));
    }
}

/** A tools/call result: the data as JSON text and as structuredContent, or an error the AI can fix. */
function mcp_tool_answer(?array $data, ?string $error = null): array
{
    if ($error !== null) {
        return ['content' => [['type' => 'text', 'text' => $error]], 'isError' => true];
    }
    return ['content' => [['type' => 'text', 'text' => (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'structuredContent' => $data ?: new stdClass(), 'isError' => false];
}

// ---------------------------------------------------------------------------
// Reading the arguments
// ---------------------------------------------------------------------------

/** No argument Finote doesn't know (a typo such as "category" for "category_id" would be lost). */
function mcp_keys(array $a, array $known): void
{
    $extra = array_diff(array_keys($a), $known);
    if ($extra) {
        throw new McpInputError('Unknown field' . (count($extra) > 1 ? 's' : '') . ': ' . implode(', ', array_map('strval', $extra))
            . '. Known: ' . implode(', ', $known) . '.');
    }
}

function mcp_int($v, string $field, int $min = 1, int $max = DB_INT_MAX): int
{
    if (is_string($v) && preg_match('/^\d{1,10}$/', $v)) {
        $v = (int) $v;
    } elseif (is_float($v) && floor($v) === $v && abs($v) <= DB_INT_MAX) {
        $v = (int) $v;
    }
    if (!is_int($v) || $v < $min || $v > $max) {
        throw new McpInputError("$field must be a whole number from $min to $max.");
    }
    return $v;
}

/** An amount in an account's currency: whole rupiah (mcp_money), otherwise a number with up to that currency's decimals. */
function mcp_amount($v, string $field, string $cur, int $min = 1): int|float
{
    if ($cur === 'IDR') {
        return mcp_money($v, $field, $min);
    }
    if (is_string($v) && preg_match('/^\d{1,12}(\.\d{1,18})?$/', $v)) {
        $v = (float) $v;
    }
    if ((!is_int($v) && !is_float($v)) || !is_finite((float) $v)) {
        throw new McpInputError("$field must be a number of $cur, e.g. 12.5 (a point for decimals, no thousands separators or currency sign).");
    }
    $n = round((float) $v, CURRENCIES[$cur]['input']);
    if ($n < 0 || ($min > 0 && $n == 0.0)) {
        throw new McpInputError("$field must be " . ($min === 0 ? '0 or more' : 'more than 0') . '.');
    }
    if ($n > MONEY_MAX) {
        throw new McpInputError("$field is too large.");
    }
    return $n;
}

/** Whole rupiah: 25000 (or 25000.0, or "25000"). Not 25.5, not "25.000". */
function mcp_money($v, string $field, int $min = 1): int
{
    if (is_string($v) && preg_match('/^\d{1,12}$/', $v)) {
        $v = (int) $v;
    } elseif (is_float($v) && floor($v) === $v && abs($v) <= MONEY_MAX) {
        $v = (int) $v;
    }
    if (!is_int($v)) {
        throw new McpInputError("$field must be a whole number of rupiah, e.g. 25000 (no decimals, dots or currency sign).");
    }
    if ($v < $min) {
        throw new McpInputError("$field must be " . ($min === 0 ? '0 or more' : 'more than 0') . '.');
    }
    if ($v > MONEY_MAX) {
        throw new McpInputError("$field is too large: the most Finote can store is " . MONEY_MAX . '.');
    }
    return $v;
}

function mcp_date($v, string $field): string
{
    if (!is_string($v) || !valid_date($v)) {
        throw new McpInputError("$field must be a date written YYYY-MM-DD, e.g. " . today() . '.');
    }
    return $v;
}

function mcp_text($v, string $field, int $max): string
{
    if (!is_string($v)) {
        throw new McpInputError("$field must be text.");
    }
    return mb_substr(trim($v), 0, $max);
}

/** "transaction:123" -> ['transaction', 123]; "transfer:45" -> ['transfer', 45]. Others are read-only here. */
function mcp_ref($v): array
{
    if (!is_string($v) || !preg_match('/^(transaction|transfer|saving|debt):(\d{1,10})$/', $v, $m) || (int) $m[2] < 1 || (int) $m[2] > DB_INT_MAX) {
        throw new McpInputError('ref must look like transaction:123 or transfer:45 (from list_transactions).');
    }
    if ($m[1] === 'saving' || $m[1] === 'debt') {
        throw new McpInputError('Savings and debt movements can only be changed in Finote itself.');
    }
    return [$m[1], (int) $m[2]];
}

/**
 * An entry from the AI -> the fields check_money_entry() reads, on top of $base (the entry being
 * changed). The account and category must be the user's, with a clear message when they aren't.
 */
function mcp_entry_input(int $uid, $it, array $base = []): array
{
    if (!is_array($it) || (array_is_list($it) && $it !== [])) {
        throw new McpInputError('Each entry must be an object.');
    }
    mcp_keys($it, ['type', 'amount', 'account_id', 'to_account_id', 'received', 'fee', 'category_id', 'date', 'description']);
    $in = $base + ['amount_input' => '', 'fee_input' => '', 'received_input' => ''];
    if (array_key_exists('type', $it)) {
        if (!in_array($it['type'], ['expense', 'income', 'transfer'], true)) {
            throw new McpInputError('type must be expense, income or transfer.');
        }
        $in['kind'] = $it['type'];
    }
    $was = [account_currency($uid, (int) ($base['account_id'] ?? 0)), account_currency($uid, (int) ($base['to_account_id'] ?? 0))];
    foreach (['account_id', 'to_account_id'] as $f) {   // first: they decide what the amounts are in
        if (array_key_exists($f, $it)) {
            $in[$f] = $it[$f] === null && $f === 'to_account_id' ? 0 : mcp_int($it[$f], $f);
            if ($in[$f] && !owned('accounts', $in[$f], $uid)) {
                throw new McpInputError("$f {$in[$f]} is not one of the user's accounts. get_overview lists them.");
            }
        }
    }
    $cur = account_currency($uid, (int) ($in['account_id'] ?? 0));
    $toCur = account_currency($uid, (int) ($in['to_account_id'] ?? 0));
    if (array_key_exists('amount', $it)) {
        $in['amount'] = mcp_amount($it['amount'], 'amount', $cur);
    } elseif ($base && $cur !== $was[0]) {
        throw new McpInputError("The entry moves to an account in $cur: give amount again, in $cur.");
    }
    if (array_key_exists('fee', $it)) {
        $in['fee'] = $it['fee'] === null ? null : mcp_amount($it['fee'], 'fee', $cur, 0);
    } elseif ($base && $cur !== $was[0] && !empty($in['fee'])) {
        throw new McpInputError("The entry moves to an account in $cur: give fee again, in $cur (0 for none).");
    }
    if (array_key_exists('received', $it)) {
        $in['received'] = $it['received'] === null ? null : mcp_amount($it['received'], 'received', $toCur);
        if ($in['received'] !== null && ($in['kind'] ?? '') === 'transfer' && $cur === $toCur) {
            throw new McpInputError('received is only for a transfer between accounts in different currencies.');
        }
    } elseif ($base && ($toCur !== $was[1] || array_key_exists('amount', $it))) {
        $in['received'] = null;   // it no longer fits the new amount or currency: value_money_entry() asks for it
    }
    if (array_key_exists('category_id', $it)) {
        $in['category_id'] = $it['category_id'] === null ? 0 : mcp_int($it['category_id'], 'category_id');
        if ($in['category_id'] && !owned('categories', $in['category_id'], $uid)) {
            throw new McpInputError("category_id {$in['category_id']} is not one of the user's categories. get_overview lists them.");
        }
    }
    if (array_key_exists('date', $it)) {
        $in['date'] = mcp_date($it['date'], 'date');
    }
    if (array_key_exists('description', $it)) {
        $in['description'] = $it['description'] === null ? '' : mcp_text($it['description'], 'description', 255);
    }
    return $in;
}

/** check_money_entry() for the AI: its message, with a hint where that helps. */
function mcp_check_entry(int $uid, array $in): array
{
    $e = check_money_entry($uid, $in);
    if (isset($e['error'])) {
        $hint = match (true) {
            $e['error'] === t('That category does not match the type.') => ' Give a category_id of the type ' . ($in['kind'] ?? '?') . ', or leave it out.',
            $e['error'] === t('Choose the account the money goes to.') => ' A transfer needs to_account_id.',
            default => '',
        };
        throw new McpInputError($e['error'] . $hint);
    }
    return $e;
}

function mcp_rp($amount): int
{
    return (int) round((float) $amount);
}

/** An amount in an account's currency: whole rupiah, or a number with decimals. */
function mcp_native($amount, string $cur): int|float
{
    return $cur === 'IDR' ? mcp_rp($amount) : round((float) $amount, 8);
}

// ---------------------------------------------------------------------------
// The tools themselves. Each returns the data for the AI, or throws McpInputError.
// ---------------------------------------------------------------------------

function mcp_tool_overview(int $uid, array $a): array
{
    mcp_keys($a, ['month']);
    if (isset($a['month'])) {
        if (!is_string($a['month']) || !preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $a['month'], $m) || $m[1] < 1970 || $m[1] > 2100) {
            throw new McpInputError('month must be written YYYY-MM, e.g. ' . date('Y-m') . '.');
        }
        [$y, $mo] = [(int) $m[1], (int) $m[2]];
    } else {
        [$y, $mo] = [(int) date('Y'), (int) date('n')];
    }
    $name = (string) scalar('SELECT fullname FROM users WHERE id = ?', [$uid]);
    $accounts = [];
    foreach (accounts_with_balance($uid, true) as $acc) {
        $accounts[] = ['id' => (int) $acc['id'], 'name' => $acc['name'], 'type' => $acc['type'], 'balance' => mcp_native($acc['balance'], $acc['currency'])]
            + ($acc['currency'] === 'IDR' ? [] : ['currency' => $acc['currency'], 'balance_idr' => $acc['balance_rp'] === null ? null : mcp_rp($acc['balance_rp'])])
            + (!empty($acc['is_archived']) ? ['archived' => true] : []);
    }
    $cats = ['expense' => [], 'income' => []];
    foreach (categories_for($uid) as $c) {
        $cats[$c['type']][] = ['id' => (int) $c['id'], 'name' => $c['name']];
    }
    $t = month_totals($uid, $y, $mo);
    $budgets = [];
    foreach (budget_status($uid, $y, $mo) as $b) {
        $budgets[] = ['category_id' => (int) $b['category_id'], 'category' => $b['name'], 'budget' => mcp_rp($b['amount']),
                      'spent' => mcp_rp($b['spent']), 'left' => mcp_rp($b['remaining']), 'state' => $b['state']];
    }
    $goals = [];
    foreach (goals_with_progress($uid, 'active') as $g) {
        $goals[] = array_filter(['name' => $g['name'], 'saved' => mcp_rp($g['saved']), 'target' => $g['target'] !== null ? mcp_rp($g['target']) : null,
                                 'target_date' => $g['target_date'] ?: null], static fn ($v) => $v !== null);
    }
    $debts = [];
    foreach (debts_with_balance($uid, null, 'active') as $d) {
        $debts[] = array_filter(['person' => $d['person_name'], 'direction' => $d['type'] === 'debt' ? 'the user owes' : 'owed to the user',
                                 'left' => mcp_rp($d['remaining']), 'due_date' => $d['due_date'] ?: null], static fn ($v) => $v !== null);
    }
    return [
        'today'         => today(),
        'currency'      => 'IDR, whole rupiah' . (account_currencies($uid) ? ' (an account with its own currency: balance and entries are in that currency)' : ''),
        'user'          => explode(' ', trim($name))[0],
        'accounts'      => $accounts,
        'total_balance' => mcp_rp(total_balance($uid)),   // in rupiah, other currencies at the newest rate
        ...(hyperliquid_link($uid) ? ['not_included' => 'The Dashboard also counts a Hyperliquid balance. Finote does not share that with AI apps, so its total is different from this one.'] : []),
        'categories'    => $cats,
        'month'         => ['month' => sprintf('%04d-%02d', $y, $mo), 'income' => mcp_rp($t['income']), 'expense' => mcp_rp($t['expense']),
                            'net' => mcp_rp($t['net']), 'entries' => (int) $t['count']],
        'budgets'       => $budgets,
        'savings_goals' => $goals,
        'debts'         => $debts,
    ];
}

function mcp_tool_transactions(int $uid, array $a): array
{
    mcp_keys($a, ['from', 'to', 'type', 'account_id', 'category_id', 'search', 'limit']);
    [$monthFrom, $monthTo] = month_bounds((int) date('Y'), (int) date('n'));
    $from = isset($a['from']) ? mcp_date($a['from'], 'from') : $monthFrom;
    $to = isset($a['to']) ? mcp_date($a['to'], 'to') : $monthTo;
    if ($from > $to) {
        throw new McpInputError('from must be on or before to.');
    }
    $type = $a['type'] ?? '';
    if (!in_array($type, ['', 'income', 'expense', 'transfer', 'other'], true)) {
        throw new McpInputError('type must be income, expense, transfer or other.');
    }
    $accountF = isset($a['account_id']) ? mcp_int($a['account_id'], 'account_id') : 0;
    $categoryF = isset($a['category_id']) ? mcp_int($a['category_id'], 'category_id') : 0;
    $search = isset($a['search']) ? mcp_text($a['search'], 'search', 80) : '';
    $limit = isset($a['limit']) ? mcp_int($a['limit'], 'limit', 1, 200) : 50;

    // The same list as the Transactions page (pages/transactions.php)
    $where = "l.kind <> 'transfer_in' AND l.date BETWEEN ? AND ?";
    $params = [$from, $to];
    if ($type === 'income' || $type === 'expense') {
        $where .= ' AND l.kind = ?';
        $params[] = $type;
    } elseif ($type === 'transfer') {
        $where .= " AND l.kind = 'transfer_out'";
    } elseif ($type === 'other') {
        $where .= " AND (l.src IN ('saving', 'debt') OR l.kind = 'adjustment')";
    }
    if ($accountF) {
        $where .= ' AND (l.account_id = ? OR l.other_account_id = ?)';
        array_push($params, $accountF, $accountF);
    }
    if ($categoryF) {
        $where .= ' AND l.category_id = ?';
        $params[] = $categoryF;
    }
    if ($search !== '') {
        $where .= " AND (LOWER(l.title) LIKE ? ESCAPE '!' OR LOWER(l.category) LIKE ? ESCAPE '!')";
        array_push($params, like_param($search), like_param($search));
    }
    $list = mcp_entries($uid, $where, $params, $limit + 1);
    $out = ['from' => $from, 'to' => $to, 'entries' => array_slice($list, 0, $limit), 'more' => count($list) > $limit];
    if (!$type && !$accountF && !$categoryF && $search === '') {
        $tot = period_totals($uid, $from, $to);
        $out['totals'] = ['income' => mcp_rp($tot['income']), 'expense' => mcp_rp($tot['expense']), 'net' => mcp_rp($tot['net'])];
    }
    return $out;
}

/** Ledger entries (see ledger_sql()) as the AI sees them, newest first. */
function mcp_entries(int $uid, string $where, array $params, int $limit): array
{
    [$ledger, $lp] = ledger_sql($uid);
    $rows = rows("SELECT l.*, a.name AS account_name, oa.name AS other_account_name
                    FROM ($ledger) l
                    JOIN accounts a ON a.id = l.account_id
                    LEFT JOIN accounts oa ON oa.id = l.other_account_id
                   WHERE $where
                   ORDER BY l.date DESC, l.created_at DESC, l.ref_id DESC LIMIT " . (int) $limit, array_merge($lp, $params));
    // What the ledger leaves out: the typed note, which transactions are transfer fees, and the fees
    $txIds = $trIds = [];
    foreach ($rows as $r) {
        if ($r['src'] === 'tx') {
            $txIds[] = (int) $r['ref_id'];
        } elseif ($r['src'] === 'transfer') {
            $trIds[] = (int) $r['ref_id'];
        }
    }
    $tx = $tr = $fees = [];
    if ($txIds) {
        $in = implode(', ', array_fill(0, count($txIds), '?'));
        foreach (rows("SELECT id, description, transfer_id FROM transactions WHERE user_id = ? AND id IN ($in)", array_merge([$uid], $txIds)) as $t) {
            $tx[(int) $t['id']] = $t;
        }
    }
    if ($trIds) {
        $in = implode(', ', array_fill(0, count($trIds), '?'));
        foreach (rows("SELECT id, description FROM transfers WHERE user_id = ? AND id IN ($in)", array_merge([$uid], $trIds)) as $t) {
            $tr[(int) $t['id']] = $t;
        }
        foreach (mcp_fees($uid, $trIds) as $trId => $fee) {
            $fees[$trId] = $fee;
        }
    }
    $today = today();
    $out = [];
    foreach ($rows as $r) {
        $rid = (int) $r['ref_id'];
        $cur = account_currency($uid, (int) $r['account_id']);
        $e = ['ref' => ['tx' => 'transaction', 'transfer' => 'transfer', 'saving' => 'saving', 'debt' => 'debt'][$r['src']] . ':' . $rid,
              'date' => $r['date'], 'kind' => $r['kind'] === 'transfer_out' ? 'transfer' : $r['kind'], 'amount' => abs(mcp_native($r['delta'], $cur))]
            + ($cur === 'IDR' ? [] : ['currency' => $cur, 'amount_idr' => abs(mcp_rp($r['rp']))])
            + ['account_id' => (int) $r['account_id'], 'account' => $r['account_name']];
        if ($r['src'] === 'tx') {
            if ($r['category_id'] !== null) {
                $e['category_id'] = (int) $r['category_id'];
                $e['category'] = $r['category'];
            }
            $note = (string) ($tx[$rid]['description'] ?? '');
            if ($note !== '') {
                $e['description'] = $note;
            }
            if (!empty($tx[$rid]['transfer_id'])) {
                $e['transfer_fee_of'] = 'transfer:' . (int) $tx[$rid]['transfer_id'];
            }
            if ($r['kind'] === 'adjustment') {
                $e['balance_change'] = mcp_native($r['delta'], $cur);
                $e['read_only'] = true;
            }
        } elseif ($r['src'] === 'transfer') {
            $e['to_account_id'] = (int) $r['other_account_id'];
            $e['to_account'] = $r['other_account_name'];
            $toCur = account_currency($uid, (int) $r['other_account_id']);
            if ($toCur !== $cur) {
                $e['received'] = mcp_native($r['other_amount'], $toCur);
                $e['received_currency'] = $toCur;
            }
            if (!empty($fees[$rid])) {
                $e['fee'] = $fees[$rid];
            }
            $note = (string) ($tr[$rid]['description'] ?? '');
            if ($note !== '') {
                $e['description'] = $note;
            }
        } else {
            $e[$r['src'] === 'saving' ? 'goal' : 'person'] = $r['title'];
            $e['read_only'] = true;
        }
        if ($r['date'] > $today) {
            $e['scheduled'] = true;
        }
        $out[] = $e;
    }
    return $out;
}

/** [transfer id => its fee, in the paying account's currency]. */
function mcp_fees(int $uid, array $transferIds): array
{
    $in = implode(', ', array_fill(0, count($transferIds), '?'));
    [$amount, $join] = account_currencies($uid)
        ? ['COALESCE(f.amount, t.amount)', 'LEFT JOIN foreign_amounts f ON f.transaction_id = t.id'] : ['t.amount', ''];
    $out = [];
    foreach (rows("SELECT t.transfer_id, MIN(t.account_id) AS account_id, SUM($amount) AS fee FROM transactions t $join
                    WHERE t.user_id = ? AND t.transfer_id IN ($in) GROUP BY t.transfer_id", array_merge([$uid], $transferIds)) as $f) {
        $out[(int) $f['transfer_id']] = mcp_native($f['fee'], account_currency($uid, (int) $f['account_id']));
    }
    return $out;
}

/** Entries by ref, as mcp_entries() shows them. */
function mcp_entries_by_ref(int $uid, array $txIds, array $trIds): array
{
    $parts = [];
    $params = [];
    if ($txIds) {
        $parts[] = "(l.src = 'tx' AND l.ref_id IN (" . implode(', ', array_fill(0, count($txIds), '?')) . '))';
        array_push($params, ...$txIds);
    }
    if ($trIds) {
        $parts[] = "(l.src = 'transfer' AND l.kind = 'transfer_out' AND l.ref_id IN (" . implode(', ', array_fill(0, count($trIds), '?')) . '))';
        array_push($params, ...$trIds);
    }
    if (!$parts) {
        return [];
    }
    $byRef = [];
    foreach (mcp_entries($uid, implode(' OR ', $parts), $params, count($txIds) + count($trIds)) as $e) {
        $byRef[$e['ref']] = $e;
    }
    return $byRef;
}

/** Write something all together, or nothing at all when an account would be left with less than nothing. */
function mcp_write(int $uid, callable $write, bool $removes = false)
{
    try {
        $done = db_transaction(static fn () => within_balances($uid, $write, $removes));
        mark_changed($uid);   // the pages that are open show it by themselves (app/forms.php)
        return $done;
    } catch (EntryRefused $e) {
        throw new McpInputError('Nothing was saved. ' . $e->getMessage()
            . ' Tell the user this and ask what is missing. Do not make up an income to get past it.');
    }
}

function mcp_tool_add(int $uid, array $a): array
{
    mcp_keys($a, ['items']);
    $items = $a['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || !$items || count($items) > 100) {
        throw new McpInputError('items must be a list of 1 to 100 entries.');
    }
    $entries = [];
    $problems = [];
    foreach ($items as $i => $it) {
        try {
            if (is_array($it)) {
                $missing = array_diff(['type', 'amount', 'account_id'], array_keys($it));
                if ($missing) {
                    throw new McpInputError('missing ' . implode(', ', $missing) . '.');
                }
            }
            $entries[] = mcp_check_entry($uid, mcp_entry_input($uid, $it, ['date' => today()]));
        } catch (McpInputError $e) {
            $problems[] = 'Entry ' . ($i + 1) . ': ' . $e->getMessage();
        }
    }
    if ($problems) {
        throw new McpInputError("Nothing was saved.\n" . implode("\n", $problems));
    }
    $saved = mcp_write($uid, static function () use ($uid, $entries): array {
        return array_map(static fn (array $e): array => write_money_entry($uid, $e), $entries);
    });
    $txIds = array_values(array_filter(array_map(static fn ($s) => $s['id'] ?? null, $saved)));
    $trIds = array_values(array_filter(array_map(static fn ($s) => $s['transfer_id'] ?? null, $saved)));
    $shown = mcp_entries_by_ref($uid, $txIds, $trIds);
    $out = [];
    foreach ($saved as $s) {
        $ref = isset($s['transfer_id']) ? 'transfer:' . $s['transfer_id'] : 'transaction:' . $s['id'];
        $out[] = $shown[$ref] ?? ['ref' => $ref];
    }
    $warnings = [];
    foreach ($entries as $e) {
        if ($e['kind'] === 'expense' && ($w = budget_alert($uid, $e['category_id'], $e['date']))) {
            $warnings[$w] = true;
        }
    }
    return ['saved' => count($out), 'entries' => $out] + ($warnings ? ['budget_warnings' => array_keys($warnings)] : []);
}

/** The entry behind a ref, as check_money_entry() fields (to change it). */
function mcp_entry_base(int $uid, string $kind, int $id, string $ref): array
{
    if ($kind === 'transaction') {
        $t = owned('transactions', $id, $uid);
        if (!$t) {
            throw new McpInputError("There is no entry $ref. List the entries again.");
        }
        if ($t['transfer_id']) {
            throw new McpInputError("$ref is the fee of transfer:{$t['transfer_id']}: change or delete that transfer instead.");
        }
        if ($t['type'] === 'adjustment') {
            throw new McpInputError('Balance adjustments can only be changed in Finote itself.');
        }
        $native = account_currency($uid, (int) $t['account_id']) === 'IDR' ? mcp_rp($t['amount'])
            : (float) scalar('SELECT amount FROM foreign_amounts WHERE transaction_id = ? AND user_id = ?', [$id, $uid]);
        return ['kind' => $t['type'], 'amount' => $native, 'account_id' => (int) $t['account_id'],
                'category_id' => (int) $t['category_id'], 'date' => $t['date'], 'description' => (string) $t['description'], 'id' => $id];
    }
    $t = owned('transfers', $id, $uid);
    if (!$t) {
        throw new McpInputError("There is no entry $ref. List the entries again.");
    }
    [$from, $to] = [(int) $t['from_account_id'], (int) $t['to_account_id']];
    $native = account_currencies($uid) ? array_column(rows('SELECT account_id, amount FROM foreign_amounts WHERE transfer_id = ? AND user_id = ?', [$id, $uid]), 'amount', 'account_id') : [];
    return ['kind' => 'transfer', 'amount' => isset($native[$from]) ? (float) $native[$from] : mcp_rp($t['amount']), 'account_id' => $from, 'to_account_id' => $to,
            'received' => account_currency($uid, $from) === account_currency($uid, $to) ? null : (isset($native[$to]) ? (float) $native[$to] : mcp_rp($t['amount'])),
            'fee' => mcp_fees($uid, [$id])[$id] ?? 0, 'date' => $t['date'], 'description' => (string) $t['description'], 'transfer_id' => $id];
}

function mcp_tool_update(int $uid, array $a): array
{
    mcp_keys($a, ['ref', 'type', 'amount', 'account_id', 'to_account_id', 'received', 'fee', 'category_id', 'date', 'description']);
    [$kind, $id] = mcp_ref($a['ref'] ?? null);
    $base = mcp_entry_base($uid, $kind, $id, $a['ref']);
    $changes = $a;
    unset($changes['ref']);
    if (!$changes) {
        throw new McpInputError('Nothing to change: give at least one field besides ref.');
    }
    $e = mcp_check_entry($uid, mcp_entry_input($uid, $changes, $base));
    $s = mcp_write($uid, static fn (): array => write_money_entry($uid, $e));
    $ref = isset($s['transfer_id']) ? 'transfer:' . $s['transfer_id'] : 'transaction:' . $s['id'];
    $shown = mcp_entries_by_ref($uid, isset($s['id']) ? [$s['id']] : [], isset($s['transfer_id']) ? [$s['transfer_id']] : []);
    return ['updated' => $shown[$ref] ?? ['ref' => $ref]] + ($ref !== $a['ref'] ? ['note' => "Its type changed, so its ref is now $ref."] : []);
}

function mcp_tool_delete(int $uid, array $a): array
{
    mcp_keys($a, ['ref']);
    [$kind, $id] = mcp_ref($a['ref'] ?? null);
    mcp_entry_base($uid, $kind, $id, $a['ref']);   // exists, and may be deleted here
    $was = mcp_entries_by_ref($uid, $kind === 'transaction' ? [$id] : [], $kind === 'transfer' ? [$id] : [])[$a['ref']] ?? ['ref' => $a['ref']];
    $done = mcp_write($uid, static fn (): string => delete_money_entry($uid, $kind === 'transaction' ? $id : 0, $kind === 'transfer' ? $id : 0), true);
    if ($done !== 'transaction' && $done !== 'transfer') {
        throw new McpInputError("{$a['ref']} could not be deleted. List the entries again.");
    }
    return ['deleted' => $was];
}
