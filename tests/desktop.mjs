// Desktop sync: the names sync.php gives files on someone's computer (tally_desktop_part() in
// lib.php) are ones the helpers accept (desktop/tally-sync.sh and .ps1 check each path against
// [A-Za-z0-9_-]) and Windows will make, and the helper scripts parse.
// Run: node tests/desktop.mjs (needs php and bash).
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const failures = [];
const check = (what, ok) => { console.log((ok ? 'ok   ' : 'FAIL ') + what); if (!ok) failures.push(what); };

const names = ['Interview A', 'Día 2: B-roll!', '   ', '../../etc/passwd', 'CON', 'com1', 'a'.repeat(200),
  'Easter — 2027', '___', 'Wide / Close', 'tab\there', 'emoji 🎬 shoot'];
const php = `require ${JSON.stringify(join(root, 'lib.php'))};
echo json_encode(array_map('tally_desktop_part', json_decode($argv[1], true)));`;
const parts = JSON.parse(execFileSync('php', ['-r', php, JSON.stringify(names)], { encoding: 'utf8' }));
const ok = /^[A-Za-z0-9_-]+$/;
check('every name is one the helpers accept', parts.every(p => ok.test(p)));
check('…none Windows refuses', parts.every(p => !/^(con|prn|aux|nul|com\d|lpt\d)$/i.test(p)));
check('…none longer than 80', parts.every(p => p.length <= 80));
check('…and the same as a download\'s where it can be', parts[0] === 'Interview_A');
check('a path can\'t climb out of the folder', !parts[3].includes('/') && !parts[3].includes('.'));

execFileSync('bash', ['-n', join(root, 'desktop/tally-sync.sh')]);
execFileSync('bash', ['-n', join(root, 'desktop/install-mac.sh')]);
check('the Mac scripts parse', true);
for (const f of ['tally-sync.sh', 'install-mac.sh', 'tally-sync.ps1', 'install-win.ps1']) {
  const text = readFileSync(join(root, 'desktop', f), 'utf8');
  // Windows PowerShell reads a script without a BOM as the old Windows code page.
  check(`${f} is plain ASCII`, /^[\x00-\x7f]*$/.test(text));
}
// install.php puts tally-sync.ps1 inside a @' … '@ string; a line starting '@ would end it early.
check('tally-sync.ps1 can sit inside the installer', !/^'@/m.test(readFileSync(join(root, 'desktop/tally-sync.ps1'), 'utf8')));
check('tally-sync.sh can sit inside the installer',
  !readFileSync(join(root, 'desktop/tally-sync.sh'), 'utf8').includes('TALLY_SYNC_SCRIPT_END'));

if (failures.length) { console.log(`\n${failures.length} failed`); process.exit(1); }
