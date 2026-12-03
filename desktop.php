<?php
/**
 * Tally — Desktop sync: set up a Mac or PC to keep a folder with every saved
 * session's EDL, CSV and text list, and disconnect ones you don't use.
 *
 * Making one answers the post directly with the install commands rather than
 * redirecting: their setup code is shown once and only its hash is kept, so
 * there's nowhere to carry it across a redirect. The command trades the code
 * for the computer's own key (install.php); see "Desktop sync" in lib.php.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';
tally_start_page();
$user = fm_require_login(TALLY_TOOL);
$userId = (int) $user['id'];

/** "Never", "Today", "Yesterday", "3 days ago". */
function tally_ago(?string $at): string
{
    $time = $at ? strtotime($at) : false;
    if ($time === false) {
        return 'never';
    }
    $days = (int) floor((time() - $time) / 86400);
    return $days <= 0 ? 'today' : ($days === 1 ? 'yesterday' : $days . ' days ago');
}

$code = '';
$name = '';
$error = '';
$notice = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!fm_check_csrf($_POST['csrf'] ?? null) || fm_cross_site_request()) {
        $error = 'That form expired. Try again.';
    } elseif (($_POST['action'] ?? '') === 'make') {
        $name = (string) ($_POST['name'] ?? '');
        [$code, $error] = tally_make_desktop_setup($userId, $name);
    } elseif (($_POST['action'] ?? '') === 'revoke') {
        tally_revoke_desktop($userId, (int) ($_POST['id'] ?? 0));
        $notice = 'Disconnected. That computer stops fetching sessions within a minute. Files already there are kept.';
    }
}

$computers = tally_desktops($userId);
$full = count($computers) >= TALLY_MAX_DESKTOPS;
$base = fm_tool_absolute_url((string) (fm_tool(TALLY_TOOL)['path'] ?? 'tally/')) . 'install.php?code=' . $code;

tally_page_head('Desktop sync');
?>
<div class="head">
  <div>
    <div class="eyebrow"><a href="saved.php">Saved sessions</a> / Desktop sync</div>
    <h1>Desktop sync</h1>
    <p class="lede">Keep every session you save from Tally on your edit computer, as a Resolve EDL, CSV and text
      list, without downloading them. Set it up once on each Mac or PC and new and changed sessions arrive in its
      Tally folder within a minute, even when the browser is closed.</p>
  </div>
</div>

<?php if ($error !== ''): ?><div class="msg bad"><?= fm_h($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="msg good"><?= fm_h($notice) ?></div><?php endif; ?>

<?php if ($code !== ''): ?>
  <section class="panel">
    <h2>Set up this computer</h2>
    <p>Run the command for this computer. It works once, for the next <?= TALLY_DESKTOP_SETUP_MINUTES ?> minutes.</p>

    <h3>Mac</h3>
    <p class="hint">Open <strong>Terminal</strong> (in Applications › Utilities), paste this and press Return.</p>
    <textarea class="copy" readonly rows="2" aria-label="Command for a Mac"><?= fm_h("curl -fsSL '" . $base . "&os=mac' | bash") ?></textarea>
    <p class="hint">Files go to <strong>Movies › Tally</strong>, with a Tally shortcut on your Desktop.</p>

    <h3>Windows</h3>
    <p class="hint">Open <strong>PowerShell</strong> (Start, type “PowerShell”), paste this and press Enter.</p>
    <textarea class="copy" readonly rows="2" aria-label="Command for Windows"><?= fm_h("irm '" . $base . "&os=win' | iex") ?></textarea>
    <p class="hint">Files go to a <strong>Tally</strong> folder on your Desktop.</p>

    <p class="hint">Each Tally folder has its own folder there. A session deleted in Tally keeps its files on the
      computer. This page shows the command only once; if you lose it, make another.</p>
    <a class="btn ghost" href="desktop.php">Done</a>
  </section>
<?php else: ?>
  <section class="panel">
    <h2>Add a computer</h2>
    <form method="post" action="desktop.php" class="make">
      <input type="hidden" name="csrf" value="<?= fm_h(fm_csrf_token()) ?>">
      <input type="hidden" name="action" value="make">
      <label for="name">Name it</label>
      <div class="row">
        <input type="text" id="name" name="name" maxlength="60" placeholder="Edit bay iMac"<?= $full ? ' disabled' : '' ?>>
        <button type="submit" class="btn"<?= $full ? ' disabled' : '' ?>>Get install command</button>
      </div>
    </form>
    <?php if ($full): ?><p class="hint">You have <?= TALLY_MAX_DESKTOPS ?> computers. Disconnect one to add another.</p><?php endif; ?>
    <p class="hint">For a Mac or a Windows PC. No admin password needed.</p>
  </section>
<?php endif; ?>

<?php if ($computers): ?>
  <section class="folder">
    <h2>Your computers <span class="count"><?= count($computers) ?></span></h2>
    <ul class="sessions">
      <?php foreach ($computers as $c): ?>
        <li>
          <div class="main">
            <div class="name"><?= fm_h($c['name']) ?></div>
            <div class="sub">
              <?php if ($c['connected']): ?>
                <span><?= fm_h(TALLY_DESKTOP_OSES[$c['os']] ?? 'Computer') ?></span>
                <span>Set up <?= fm_h(tally_ago($c['connected_at'])) ?></span>
                <span>Last checked <?= fm_h(tally_ago($c['last_used_at'])) ?></span>
              <?php else: ?>
                <span>Waiting for its install command to run</span>
              <?php endif; ?>
            </div>
          </div>
          <form method="post" action="desktop.php" class="files">
            <input type="hidden" name="csrf" value="<?= fm_h(fm_csrf_token()) ?>">
            <input type="hidden" name="action" value="revoke">
            <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
            <button type="submit" class="btn small ghost" aria-label="<?= fm_h('Disconnect ' . $c['name']) ?>">Disconnect</button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="hint">To take it off a computer too: on a Mac run
      <code>"$HOME/Library/Application Support/Tally Sync/uninstall.sh"</code> in Terminal; on Windows run
      <code>powershell -ExecutionPolicy Bypass -File "$env:LOCALAPPDATA\Tally Sync\uninstall.ps1"</code> in PowerShell.</p>
  </section>
<?php endif; ?>
<?php
tally_page_foot();
