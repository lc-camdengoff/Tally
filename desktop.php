<?php
/**
 * Tally — Desktop sync: set up a Mac or PC to keep a folder with every saved
 * session's EDL, CSV and text list, and disconnect ones you don't use. Laid
 * out like The Scripts' Mac helper page (the-scripts/helper.php), so the two
 * helpers read the same.
 *
 * Get install command answers the post directly with the commands rather than
 * redirecting: their setup code is shown once and only its hash is kept, so
 * it shouldn't sit in the address bar or history. The command trades the code
 * for the computer's own key (install.php); see "Desktop sync" in lib.php.
 * The computer names itself when it's set up (sync.php?action=hello).
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';
tally_start_page();
$user = fm_require_login(TALLY_TOOL);
$userId = (int) $user['id'];

/** "Oct 27" in the team's time, or a dash for never. */
function tally_short_date(?string $at): string
{
    $time = $at ? strtotime($at) : false;
    if ($time === false) {
        return '—';
    }
    return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone(TALLY_TIMEZONE))->format('M j');
}

$code = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!fm_check_csrf($_POST['csrf'] ?? null) || fm_cross_site_request()) {
        $error = 'That form had expired. Please try again.';
    } elseif ($action === 'make') {
        [$code, $error] = tally_make_desktop_setup($userId, '');
    } elseif ($action === 'revoke') {
        tally_revoke_desktop($userId, (int) ($_POST['id'] ?? 0));
        header('Location: desktop.php?done=disconnected', true, 303);
        exit;
    }
}

$computers = tally_desktops($userId);
$full = count($computers) >= TALLY_MAX_DESKTOPS;
$install = fm_tool_absolute_url((string) (fm_tool(TALLY_TOOL)['path'] ?? 'tally/')) . 'install.php?code=' . $code;

tally_page_head('Desktop sync');
?>
<div class="helper">
  <div class="eyebrow"><a href="saved.php">Saved sessions</a></div>
  <h1>Desktop sync</h1>
  <?php if ($error !== ''): ?><div class="msg bad"><?= fm_h($error) ?></div><?php endif; ?>
  <?php if (($_GET['done'] ?? '') === 'disconnected'): ?>
    <div class="msg good">That computer is disconnected. Its files stay, but it stops fetching new ones.</div>
  <?php endif; ?>

  <p class="lead">A small helper for your edit computer. Every session you save from Tally arrives in a
    <strong>Tally</strong> folder there as a <strong>Resolve EDL</strong>, CSV and text list, within a minute,
    with nothing to download and no browser open. It works on a Mac or a Windows PC.</p>

  <div class="steps">
    <section class="panel">
      <h2><span class="step">1</span> Get it</h2>
      <form method="post" action="desktop.php" class="inline-form">
        <input type="hidden" name="csrf" value="<?= fm_h(fm_csrf_token()) ?>">
        <input type="hidden" name="action" value="make">
        <button type="submit"<?= $full ? ' disabled' : '' ?>><?= $code === '' ? 'Get install command' : 'New command' ?></button>
        <span class="muted"><?= $full
            ? 'You have ' . TALLY_MAX_DESKTOPS . ' computers. Disconnect one to add another.'
            : 'macOS or Windows 10 and later · no admin password' ?></span>
      </form>
      <?php if ($code !== ''): ?>
        <div class="terminal-command" data-copy-now>
          <div class="file-bar">
            <strong>On a Mac, paste this into Terminal</strong>
            <button type="button" class="small" data-copy="cmd-mac">Copy command</button>
          </div>
          <pre class="code one-line" id="cmd-mac"><?= fm_h("curl -fsSL '" . $install . "&os=mac' | bash") ?></pre>
          <div class="file-bar">
            <strong>On Windows, paste this into PowerShell</strong>
            <button type="button" class="small" data-copy="cmd-win">Copy command</button>
          </div>
          <pre class="code one-line" id="cmd-win"><?= fm_h("irm '" . $install . "&os=win' | iex") ?></pre>
          <p class="hint-line">It works once, for <?= TALLY_DESKTOP_SETUP_MINUTES ?> minutes, and only for you: don’t share it.
            It connects a computer to your account.</p>
        </div>
      <?php endif; ?>
      <ol class="howto-list">
        <li>On a Mac, open <strong>Terminal</strong> (in Applications → Utilities). On Windows, open
          <strong>PowerShell</strong> (Start, then type “PowerShell”). Paste the command, and press Return.</li>
        <li>It sets up the helper, fetches every session you’ve saved, and opens your <strong>Tally</strong> folder.
          The helper starts with your computer from then on.</li>
        <li>The computer appears under <strong>Your computers</strong> below, by its own name.</li>
        <li>To update it later, or to switch accounts, do the same again. Your files stay.</li>
      </ol>
    </section>

    <section class="panel">
      <h2><span class="step">2</span> Find your files</h2>
      <ul class="howto-list">
        <li>On a Mac they’re in <strong>Movies → Tally</strong>, with a <strong>Tally</strong> shortcut on your Desktop.
          On Windows they’re in a <strong>Tally</strong> folder on your Desktop.</li>
        <li>Each session gets a folder of its own with its <strong>.edl</strong>, <strong>.csv</strong> and
          <strong>.txt</strong> in it, inside a folder for its Tally folder: <code>Tally/Easter_Shoot/Interview_A/</code>.
          Sessions with no markers are left out.</li>
        <li>In Resolve, right-click your timeline in the Media Pool and choose
          <strong>Timelines → Import → Timeline Markers from EDL</strong>, then pick the session’s <strong>.edl</strong>.</li>
      </ul>
    </section>

    <section class="panel">
      <h2><span class="step">3</span> Keep logging</h2>
      <ul class="howto-list">
        <li>New and changed sessions arrive within a minute whenever the computer is on. Log on your phone; the
          markers are on the edit computer by the time you sit down.</li>
        <li>A renamed session or folder moves its files. A session deleted in Tally keeps its files, so an EDL
          you’re cutting from never disappears.</li>
        <li>It only ever reads your saved sessions. It can’t change anything in Tally.</li>
      </ul>
    </section>
  </div>

  <h2>Your computers</h2>
  <?php if ($computers === []): ?>
    <p class="muted">You haven’t set up a computer yet.</p>
  <?php else: ?>
    <table>
      <thead><tr><th>Computer</th><th>System</th><th>Connected</th><th>Last checked</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($computers as $c): ?>
        <tr>
          <td><strong><?= fm_h($c['connected'] ? $c['name'] : 'New computer') ?></strong></td>
          <?php if ($c['connected']): ?>
            <td><?= fm_h(TALLY_DESKTOP_OSES[$c['os']] ?? '—') ?></td>
            <td><?= fm_h(tally_short_date($c['connected_at'])) ?></td>
            <td><?= fm_h(tally_short_date($c['last_used_at'])) ?></td>
          <?php else: ?>
            <td colspan="3"><span class="tag">Waiting for its command to run</span></td>
          <?php endif; ?>
          <td>
            <form method="post" action="desktop.php"
                  data-confirm="Disconnect “<?= fm_h($c['connected'] ? $c['name'] : 'New computer') ?>”? Its files stay on it, but it stops fetching new ones until it’s set up again.">
              <input type="hidden" name="csrf" value="<?= fm_h(fm_csrf_token()) ?>">
              <input type="hidden" name="action" value="revoke">
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <button type="submit" class="small ghost"><?= $c['connected'] ? 'Disconnect' : 'Cancel' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="note">To take the helper off a computer too: on a Mac, run
      <code>"$HOME/Library/Application Support/Tally Sync/uninstall.sh"</code> in Terminal. On Windows, run
      <code>powershell -ExecutionPolicy Bypass -File "$env:LOCALAPPDATA\Tally Sync\uninstall.ps1"</code> in PowerShell.</p>
  <?php endif; ?>
</div>
<script src="<?= fm_h(tally_asset_url('desktop.js')) ?>" defer></script>
<?php
tally_page_foot();
