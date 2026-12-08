<?php
/**
 * Tally — what the app talks to, to save to someone's account. JSON in and
 * out. The session cookie is the shared sign-in's; writes also need the
 * X-Slate-CSRF header, whose value ?action=me hands out.
 *
 *   GET  ?action=nav                →  what the shared nav bar shows, signed in or not
 *   GET  ?action=me                 →  {user, csrf}, or 401 {login_url}
 *   GET  ?action=changes&since=N    →  {items, cursor, more}  what changed after N
 *   POST ?action=save   {items}     →  {saved, stale, rejected}
 *   GET  ?action=clock              →  {now, clock}  the leader phone's clock, if one was set
 *   POST ?action=clock  {clock}     →  {now, clock}  a leader phone sets it
 *
 * `now` is server time in ms, so phones can work out how far their own clocks are from it.
 *
 * changes and save take &as=<username>, and answer 409 wrong_account when the
 * cookie is someone else's.
 *
 * An item is {kind: 'session'|'folder', id, updated (ms), deleted?, data}.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';
tally_start();

header('X-Content-Type-Options: nosniff');

$action = (string) ($_GET['action'] ?? '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

$user = fm_current_user();

if ($action === 'nav') {
    // What the app needs to draw the shared nav bar (fm_nav() in auth/page.php)
    // itself: the app is a static page, so it can open offline, and keeps the
    // last answer to draw the bar with then. Signed out too, like the bar.
    require_once __DIR__ . '/../auth/page.php';
    $me = null;
    if ($user !== null) {
        $name = trim((string) $user['display_name']) ?: (string) $user['username'];
        $me = ['name' => (string) $user['display_name'], 'username' => (string) $user['username'],
               'photo' => fm_photo_url($user),
               'initials' => fm_initials($name), 'color' => fm_photo_color_index($user),
               'admin' => (bool) $user['is_admin']];
    }
    tally_reply([
        'home' => fm_home_url(),
        'css' => fm_asset_url('nav.css'),
        'tools' => array_map(static fn(array $t): array => ['label' => $t['label'], 'url' => $t['url'],
            'blurb' => $t['blurb'], 'current' => $t['current']], fm_tool_links((string) (fm_tool(TALLY_TOOL)['path'] ?? ''), $user)),
        'user' => $me,
        'login' => fm_auth_url_with_next('login.php', tally_app_path()),
        'account' => fm_auth_url('account.php'),
        'ticket' => fm_auth_url('ticket.php'),
        'admin' => fm_auth_url('admin.php'),
        'logout' => fm_auth_url('logout.php'),
        'csrf' => $user === null ? '' : fm_csrf_token(),
    ]);
}

if ($user === null) {
    // The app shows a Sign in link with this. Back to the app afterwards.
    tally_reply(['error' => 'not_signed_in',
                 'login_url' => fm_auth_url_with_next('login.php', tally_app_path())], 401);
}
if (!fm_can_use($user, TALLY_TOOL)) {
    tally_reply(['error' => 'no_access'], 403);
}
$userId = (int) $user['id'];

// The app says whose account it means (`as`, the username ?action=me gave it).
// The cookie is shared by every tab, so a tab left open as one person can be
// sending another's: answering it would hand it their sessions to keep as the
// first person's. It checks who is signed in again instead.
$as = $_GET['as'] ?? null;
if ($action !== 'me' && is_string($as) && $as !== '' && $as !== (string) $user['username']) {
    tally_reply(['error' => 'wrong_account'], 409);
}

if ($action === 'me') {
    tally_reply([
        'user' => ['name' => (string) $user['display_name'], 'username' => (string) $user['username']],
        'csrf' => fm_csrf_token(),
    ]);
}

if ($action === 'changes') {
    $since = filter_var($_GET['since'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($since === false) {
        tally_reply(['error' => 'bad_request'], 400);
    }
    tally_reply(tally_changes($userId, $since));
}

if ($action === 'save') {
    if ($method !== 'POST') {
        tally_reply(['error' => 'post_only'], 405);
    }
    $given = $_SERVER['HTTP_X_SLATE_CSRF'] ?? null;
    if (!fm_check_csrf(is_string($given) ? $given : null)) {
        tally_reply(['error' => 'bad_csrf'], 403);
    }
    $raw = file_get_contents('php://input', false, null, 0, TALLY_MAX_BODY_BYTES + 1);
    if ($raw === false || strlen($raw) > TALLY_MAX_BODY_BYTES) {
        tally_reply(['error' => 'too_big'], 413);
    }
    $body = json_decode($raw, true);
    $items = is_array($body) ? ($body['items'] ?? null) : null;
    if (!is_array($items) || !array_is_list($items) || count($items) > TALLY_MAX_ITEMS_PER_SAVE) {
        tally_reply(['error' => 'bad_request'], 400);
    }
    tally_reply(tally_save($userId, $items));
}

if ($action === 'clock') {
    if ($method === 'POST') {
        $given = $_SERVER['HTTP_X_SLATE_CSRF'] ?? null;
        if (!fm_check_csrf(is_string($given) ? $given : null)) {
            tally_reply(['error' => 'bad_csrf'], 403);
        }
        $raw = file_get_contents('php://input', false, null, 0, 4097);
        $body = $raw === false || strlen($raw) > 4096 ? null : json_decode($raw, true);
        if (!is_array($body) || !is_array($body['clock'] ?? null) || !tally_clock_set($userId, $body['clock'])) {
            tally_reply(['error' => 'bad_request'], 400);
        }
    } elseif ($method !== 'GET') {
        tally_reply(['error' => 'bad_request'], 405);
    }
    tally_reply(['now' => tally_now_ms(), 'clock' => tally_clock_get($userId)]);
}

tally_reply(['error' => 'unknown_action'], 404);
