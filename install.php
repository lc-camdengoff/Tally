<?php
/**
 * Tally — the desktop helper's installer, for the command Desktop sync
 * (desktop.php) shows: ?os=mac|win&code=<setup code>. Trades the code, once,
 * for this computer's key and answers with desktop/install-<os> with the key
 * in it, so the key goes straight into the helper's settings and is never on
 * screen. A code that won't do answers with a script that says why, since
 * it's read in a terminal; always 200, or curl -f would hide the message.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';
tally_start(false);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$os = (string) ($_GET['os'] ?? '');
if (!isset(TALLY_DESKTOP_OSES[$os])) {
    http_response_code(404);
    echo "Unknown system.\n";
    exit;
}

/** A script for $os that only prints $message. */
function tally_install_failed(string $os, string $message): void
{
    echo $os === 'mac'
        ? "#!/bin/bash\necho 'Tally: " . $message . "' >&2\nexit 1\n"
        : "Write-Host -ForegroundColor Red 'Tally: " . $message . "'\n";
    exit;
}

$server = fm_tool_absolute_url((string) (fm_tool(TALLY_TOOL)['path'] ?? 'tally/'));
if (preg_match('#^https?://[A-Za-z0-9.:/_~-]+/$#', $server) !== 1) {
    error_log('tally: install: unexpected address ' . $server);
    tally_install_failed($os, 'Desktop sync is not set up on this server. Ask an admin.');
}

$key = tally_redeem_desktop_setup((string) ($_GET['code'] ?? ''), $os);
if ($key === null) {
    tally_install_failed($os, 'That install command has already been used or has expired. '
        . 'Make a new one on Desktop sync, in Tally (Saved sessions), and run that.');
}

$ext = $os === 'mac' ? 'sh' : 'ps1';
$installer = file_get_contents(__DIR__ . "/desktop/install-$os.$ext");
$sync = file_get_contents(__DIR__ . "/desktop/tally-sync.$ext");
if ($installer === false || $sync === false) {
    throw new RuntimeException('tally: desktop/ is missing its scripts');
}
// The key and address are letters, digits and URL punctuation, never a quote, so they sit in quotes as they are.
echo strtr($installer, [
    '__TALLY_SERVER__' => $server,
    '__TALLY_KEY__' => $key,
    '__TALLY_SYNC_SCRIPT__' => rtrim($sync, "\n"),
]);
