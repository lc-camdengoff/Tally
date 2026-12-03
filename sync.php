<?php
/**
 * Tally — what the desktop helper (desktop/) talks to. Only a computer's own
 * key, sent as "Authorization: Bearer <key>", never the browser's cookie, so
 * a signed-in tab can't be made to call it. Plain text in and out.
 *
 *   GET  ?action=list                  →  "tally-sync 1", then a line per session: rev TAB id TAB path
 *   GET  ?action=file&id=<id>&fmt=edl  →  that session's file (edl, csv or txt), as file.php builds it
 *   POST ?action=hello  name=<name>    →  the computer's name, for the list on Desktop sync
 *   POST ?action=disconnect            →  this computer's key stops working (reinstall, uninstall)
 *
 * 401 means the key isn't recognised or was disconnected on Desktop sync; 403
 * that the account no longer has access to Tally.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';
tally_start(false);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Answer with a line of text and stop. */
function tally_sync_reply(int $status, string $text): void
{
    http_response_code($status);
    echo $text, "\n";
    exit;
}

// The helper sends no Origin. A page in someone's browser always does on a
// cross-site request, and has no business here even holding a key.
if ((string) ($_SERVER['HTTP_ORIGIN'] ?? '') !== '') {
    tally_sync_reply(403, 'Not from a browser.');
}

$key = fm_bearer_key();
$user = $key === '' ? null : tally_user_by_desktop_key($key);
if ($user === null) {
    header('WWW-Authenticate: Bearer realm="Tally desktop sync"');
    tally_sync_reply(401, 'This computer isn’t connected to Tally. Set it up again on Desktop sync, in Tally’s Saved sessions.');
}
if (!fm_can_use($user, TALLY_TOOL)) {
    tally_sync_reply(403, 'Your account doesn’t have access to Tally any more. Ask an admin if you need it.');
}
$userId = (int) $user['id'];
$action = (string) ($_GET['action'] ?? '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($action === 'hello') {
    if ($method !== 'POST') {
        header('Allow: POST');
        tally_sync_reply(405, 'POST only.');
    }
    tally_name_desktop((int) $user['desktop_id'], (string) ($_POST['name'] ?? ''));
    tally_sync_reply(200, 'Hello.');
}

if ($action === 'disconnect') {
    if ($method !== 'POST') {
        header('Allow: POST');
        tally_sync_reply(405, 'POST only.');
    }
    tally_revoke_desktop_key($key);
    tally_sync_reply(200, 'Disconnected.');
}

if ($action === 'list') {
    $lines = [TALLY_SYNC_HEADER];
    foreach (tally_desktop_list($userId) as [$rev, $id, $path]) {
        $lines[] = $rev . "\t" . $id . "\t" . $path;
    }
    echo implode("\n", $lines), "\n";
    exit;
}

if ($action === 'file') {
    $fmt = (string) ($_GET['fmt'] ?? '');
    $data = tally_saved_session($userId, (string) ($_GET['id'] ?? ''));
    if (!isset(TALLY_FORMATS[$fmt]) || $data === null) {
        tally_sync_reply(404, 'That session isn’t saved to your account.');
    }
    $text = tally_build(tally_session_for_export($data), $fmt);
    header('Content-Length: ' . strlen($text));
    echo $text;
    exit;
}

tally_sync_reply(404, 'Unknown action.');
