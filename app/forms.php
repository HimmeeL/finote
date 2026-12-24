<?php
/**
 * Saving forms, so that nothing typed gets lost and nothing is saved twice.
 *
 * The other half is assets/js/forms.js. On the app's pages it sends the forms itself and leaves the page,
 * and everything typed on it, as it is until it knows from one of these answers what happened (JSON,
 * always with "finote": 1):
 *
 *   200  go: "/pages/...", say: [{type, message}]   done: open this page and show these messages
 *   422  error: "..."     nothing was saved, and why (what a handler said with flash('error', ...));
 *        fix: {label, go}   and the page where that can be put right
 *   401  login: "/..."    not signed in (any more)
 *   419  key: "..."       the form key of an older sign-in; this is the new one
 *   409  other: 1         somebody else is signed in here now, so this form isn't theirs
 *   500  down: "..."      something broke, or (503) the database can't be reached
 *
 * No answer at all means: nobody knows. The form is then sent again until one comes. So that this
 * never saves anything twice, every form carries a key of its own (_once): save_once() writes it down
 * together with what the form saves. (Browsers repeat a form by themselves too when its answer gets
 * lost.) Should the person have changed the form in between, it is told that the first one was saved.
 * Without JavaScript the same pages answer with a redirect, as always.
 *
 * Such a form has its form key (CSRF) in the header X-Finote-Form instead of in a field. A Finote that
 * doesn't know these answers (before 1.8.0; for a moment two versions run side by side while a new one
 * starts) then refuses the form, instead of saving it again each time it is sent.
 */

declare(strict_types=1);

/** The form was sent by assets/js/forms.js, which waits for one of the answers above. */
function form_request(): bool
{
    return is_post() && isset($_SERVER['HTTP_X_FINOTE_FORM']);
}

function form_json(int $status, array $answer): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo js_json(['finote' => 1] + $answer);
    exit;
}

/** The end of a form's handler, instead of a redirect to $go. */
function form_answer(string $go): never
{
    $errors = $GLOBALS['__finote_form_errors'] ?? [];
    $claimed = !empty($GLOBALS['__finote_form_claimed']);
    if (!$errors && !$claimed && empty($GLOBALS['__finote_form_said'])) {
        // The handler had nothing to do and nothing to say: what the form belongs to is gone.
        $errors = [t('Nothing was saved: this is no longer in Finote. It may have been deleted on another device.')];
    }
    if ($errors) {
        if ($claimed) {   // it could have been saved, but then wasn't
            q('DELETE FROM form_keys WHERE user_id = ? AND form_key = ?', [uid(), form_once()]);
        } else {
            form_repeated();   // the same form, sent twice at the same time: the other one did it
        }
        form_json(422, ['error' => implode(' ', $errors)] + (isset($GLOBALS['__finote_form_fix']) ? ['fix' => $GLOBALS['__finote_form_fix']] : []));
    }
    form_json(200, ['go' => $go, 'say' => take_flashes()]);
}

/** Before a form's handler starts. $good: its form key is the one of this sign-in. */
function form_check(bool $good): void
{
    $who = $_SERVER['HTTP_X_FINOTE_WHO'] ?? '';
    if ($who !== '' && !uid()) {
        form_json(401, ['login' => url('auth/login.php')]);
    }
    if ($who !== who()) {
        form_json(409, ['other' => 1]);
    }
    if (!$good) {
        form_json(419, ['key' => csrf_token()]);
    }
    form_repeated();
}

/** Tells the forms and notes of this account from those of others who use the same browser. Says nothing about the person. */
function who(): string
{
    $u = current_user();
    return $u ? substr(hash('sha256', 'finote who ' . $u['id'] . ' ' . $u['created_at']), 0, 16) : '';
}

/** The form's own key, '' when it has none. */
function form_once(): string
{
    $k = $_POST['_once'] ?? '';
    return is_string($k) && preg_match('/^[0-9a-f]{32}$/D', $k) ? $k : '';
}

/** What is in the form, as a hash: tells a form that is sent again from one that was changed first. (Never of a password.) */
function form_content(): string
{
    $in = array_filter($_POST, static fn ($name) => !str_starts_with((string) $name, '_') && !str_contains((string) $name, 'password'), ARRAY_FILTER_USE_KEY);
    ksort($in);
    return substr(hash('sha256', serialize($in)), 0, 32);
}

/**
 * Was this very form saved already? Then this is the answer, and nothing is saved again.
 * Saving never depends on this table: without it, forms work as they did before it.
 */
function form_repeated(): void
{
    if (form_once() === '' || !uid()) {
        return;
    }
    try {
        $saved = auto_q('form_keys', 'SELECT detail FROM form_keys WHERE user_id = ? AND form_key = ?', [uid(), form_once()])->fetchColumn();
    } catch (PDOException $e) {
        error_log('Finote forms: ' . $e->getMessage());
        unset($_POST['_once']);
        return;
    }
    if ($saved === false) {
        return;
    }
    if ($saved !== form_content()) {
        form_json(422, ['error' => t('This was already saved before you changed it. Look it up in Finote and change it there.')]);
    }
    unset($GLOBALS['__finote_form_errors']);
    if (empty($_SESSION['flash'])) {
        flash('success', t(str_starts_with((string) input('action'), 'delete') ? 'Deleted.' : 'Saved.'));
    }
    redirect_back();
}

class FormSavedBefore extends RuntimeException
{
}

/**
 * Runs what a form writes: all of it or nothing (a transaction), and once, however often the form
 * arrives. Two that arrive together wait for each other at the INSERT, and the later one saves nothing.
 */
function save_once(callable $fn)
{
    $key = form_once();
    try {
        $result = db_transaction(static function () use ($fn, $key) {
            if ($key !== '') {
                try {
                    q('INSERT INTO form_keys (user_id, form_key, detail, created_at) VALUES (?, ?, ?, ?)', [uid(), $key, form_content(), now_dt()]);
                } catch (PDOException $e) {
                    throw already_there($e) ? new FormSavedBefore() : $e;
                }
                if (random_int(1, 100) === 1) {   // tidy up: no browser asks for these any more
                    q("DELETE FROM form_keys WHERE user_id = ? AND form_key NOT IN ('notes', 'changed') AND created_at < ?",
                        [uid(), date('Y-m-d H:i:s', time() - REMEMBER_DAYS * 86400)]);
                }
            }
            return $fn();
        });
    } catch (FormSavedBefore $e) {
        form_repeated();
        throw $e;
    }
    $GLOBALS['__finote_form_claimed'] = $key !== '';
    return $result;
}

/**
 * save_once() for everything that moves money: refused, with the reason, when an account would be
 * left with less than nothing. $removes: the form deletes an entry.
 */
function save_money(callable $fn, bool $removes = false)
{
    try {
        return save_once(static fn () => within_balances((int) uid(), $fn, $removes));
    } catch (EntryRefused $e) {
        flash('error', $e->getMessage());
        if ($e->accountId) {
            $GLOBALS['__finote_form_fix'] = ['label' => t('Adjust balance'), 'go' => url('pages/accounts.php') . '#adjust-' . $e->accountId];
        }
        redirect_back();
    }
}

/**
 * What is typed but not saved yet is kept on the device, locked with this random key of the account.
 * Only a page that its owner is signed in to gets the key, so on a shared computer nobody else can
 * read it. '' when there is none: then nothing is kept.
 */
function note_key(): string
{
    $uid = uid();
    if (!$uid) {
        return '';
    }
    if (empty($_SESSION['note_key'][$uid])) {
        $find = static fn (): string => (string) auto_q('form_keys', "SELECT detail FROM form_keys WHERE user_id = ? AND form_key = 'notes'", [$uid])->fetchColumn();
        try {
            $key = $find();
            if ($key === '') {
                q(sql_insert_ignore("INSERT INTO form_keys (user_id, form_key, detail, created_at) VALUES (?, 'notes', ?, ?)"),
                    [$uid, b64url(random_bytes(32)), now_dt()]);
                $key = $find();   // (another page of the same person may have been a moment earlier)
            }
        } catch (PDOException $e) {
            error_log('Finote forms: ' . $e->getMessage());
            return '';
        }
        $_SESSION['note_key'] = [$uid => $key];
    }
    return $_SESSION['note_key'][$uid];
}

// ---------------------------------------------------------------------------
// Changes that show up by themselves on every open page (assets/js/live.js)
// ---------------------------------------------------------------------------

/**
 * Something of this account was saved, changed or deleted, by a form or by an AI app: its pages that are open on
 * another device or in another tab see it within seconds (changes.php). One row per account, form_key 'changed',
 * holds a random mark that is another one after every change. Saving never depends on it.
 */
function mark_changed(int $uid): void
{
    $mark = bin2hex(random_bytes(16));
    try {
        $st = auto_q('form_keys', "UPDATE form_keys SET detail = ?, created_at = ? WHERE user_id = ? AND form_key = 'changed'", [$mark, now_dt(), $uid]);
        if ($st->rowCount() === 0) {
            q(sql_insert_ignore("INSERT INTO form_keys (user_id, form_key, detail, created_at) VALUES (?, 'changed', ?, ?)"), [$uid, $mark, now_dt()]);
        }
    } catch (PDOException $e) {
        error_log('Finote forms: ' . $e->getMessage());
    }
}

/** The end of every form of the app's pages (redirect()). When it was refused, nothing has changed. */
function form_saved(): void
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);   // (nobody any more after "Delete my account")
    if ($uid && empty($GLOBALS['__finote_form_errors']) && str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/pages/')) {
        mark_changed($uid);
    }
}

function changed_mark(int $uid): string
{
    return (string) auto_q('form_keys', "SELECT detail FROM form_keys WHERE user_id = ? AND form_key = 'changed'", [$uid])->fetchColumn();
}

/**
 * What a page has seen: its account, the mark and the day ("today" and "yesterday" are other days tomorrow).
 * require_login() asks for it before the page reads its figures: what is saved in between then counts as new.
 * '' when there is no mark: such a page doesn't ask.
 */
function seen_now(int $uid): string
{
    try {
        $mark = changed_mark($uid);
        if ($mark === '') {
            mark_changed($uid);
            $mark = changed_mark($uid);
        }
    } catch (PDOException $e) {
        error_log('Finote forms: ' . $e->getMessage());
        return '';
    }
    return $mark === '' ? '' : $uid . '-' . $mark . '-' . today();
}

/** Is a page that has seen this still up to date? Without the right mark the answer is always no, whoever asks. */
function still_seen(string $seen): bool
{
    return (bool) preg_match('/^(\d{1,9})-([0-9a-f]{32})-(\d{4}-\d\d-\d\d)$/D', $seen, $m)
        && $m[3] === today() && hash_equals(changed_mark((int) $m[1]), $m[2]);
}
