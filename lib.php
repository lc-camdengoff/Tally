<?php
/**
 * Tally — saving to the filmmaking accounts.
 *
 * Tally itself is index.html, a static page that runs offline and keeps
 * everything on the phone. This is the one part that runs on the server: when
 * someone is signed in to their filmmaking account, api.php keeps a copy of
 * their sessions and folders in the shared database, so they're safe if the
 * phone is lost and show up on their other devices. Sign-in is the shared one
 * in ../auth/; nothing here does authentication.
 */

declare(strict_types=1);

const TALLY_TOOL = 'tally';

/** What can be saved. Keys are stored; never rename one. */
const TALLY_KINDS = ['session', 'folder'];

// A session is a few hundred bytes plus about 150 per marker, so this is tens
// of thousands of markers. A body over it is refused rather than truncated.
const TALLY_MAX_ITEM_BYTES = 2 * 1024 * 1024;
const TALLY_MAX_BODY_BYTES = 8 * 1024 * 1024;
const TALLY_MAX_ITEMS_PER_SAVE = 100;
// Per person, deleted ones included. Generous: a busy year is a few hundred.
const TALLY_MAX_ITEMS = 20000;
// How many changes one pull returns; the app asks again for the rest.
const TALLY_PULL_PAGE = 200;
// The team's, for dates on the Saved sessions page. The app's own times are the phone's.
const TALLY_TIMEZONE = 'America/Chicago';

/** Answer with JSON and stop. */
function tally_reply(array $body, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $status < 400] + $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Load the shared accounts and make sure the table exists.
 *
 * A missing config or database answers 503 rather than 401, so the app says
 * saving isn't working rather than asking someone to sign in again.
 */
function tally_start(bool $json = true): void
{
    $fail = static function () use ($json): void {
        if ($json) {
            tally_reply(['error' => 'not_set_up'], 503);
        }
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Saving to accounts isn't set up on this server yet. Tally itself still works.\n";
        exit;
    };
    try {
        require_once __DIR__ . '/../auth/auth.php';
        fm_db();
    // PDOException extends RuntimeException, so it has to be caught first.
    } catch (PDOException $e) {
        error_log('tally: ' . $e->getMessage());
        $fail();
    } catch (RuntimeException $e) {
        error_log('tally: ' . $e->getMessage());
        $fail();
    }
    fm_error_handler($json ? 'json' : 'html');
    if (fm_tool(TALLY_TOOL) === null) {
        error_log("tally: no '" . TALLY_TOOL . "' entry in auth/tools.php");
        $fail();
    }
    tally_migrate(fm_db());
}

/** tally_start() for a page a person opens rather than one the app calls. */
function tally_start_page(): void
{
    tally_start(false);
}

function tally_migrate(PDO $pdo): void
{
    // The newest table schema.sql makes: when it's there, so is everything before it.
    $have = $pdo->query("SELECT to_regclass('public.tally_clock') IS NOT NULL AS ok")->fetch();
    if (!empty($have['ok'])) {
        return;
    }
    $pdo->exec('SELECT pg_advisory_lock(8264800)');
    try {
        $sql = file_get_contents(__DIR__ . '/schema.sql');
        if ($sql === false) {
            throw new RuntimeException('schema_missing');
        }
        $pdo->exec($sql);
    } finally {
        $pdo->exec('SELECT pg_advisory_unlock(8264800)');
    }
}

/**
 * Where sign-in should send someone back to: this folder, i.e. the app.
 * Through fm_safe_next() like any other return address.
 */
function tally_app_path(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    return fm_safe_next($dir . '/');
}

/** The ids the app makes: letters and digits, see uid() in index.html. */
function tally_valid_id(string $id): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_-]{4,64}$/', $id);
}

/**
 * Check one item from the app before it's stored.
 *
 * Only what the server depends on (its kind, id, time) and what another of
 * the person's devices will trust: the app escapes names and notes when it
 * draws them, so those are kept as typed; it also re-checks colours.
 *
 * @return ?array [kind, id, updated, deleted, json] or null if it won't do
 */
function tally_clean_item($item): ?array
{
    if (!is_array($item)) {
        return null;
    }
    $kind = (string) ($item['kind'] ?? '');
    $id = (string) ($item['id'] ?? '');
    $updated = $item['updated'] ?? null;
    if (!in_array($kind, TALLY_KINDS, true) || !tally_valid_id($id)
        || !is_int($updated) || $updated <= 0) {
        return null;
    }
    $deleted = ($item['deleted'] ?? false) === true;
    if ($deleted) {
        return [$kind, $id, $updated, true, null];
    }
    $data = $item['data'] ?? null;
    if (!is_array($data) || (string) ($data['id'] ?? '') !== $id) {
        return null;
    }
    if ($kind === 'session' && (!isset($data['markers']) || !is_array($data['markers']))) {
        return null;
    }
    if ($kind === 'session') {
        // One marker per id, by the merge's own rule, so a stored session can't carry the
        // repeated ids that made merging it expensive. The app never sends any.
        $data = tally_merge_session($data, ['markers' => []]);
        if (isset($data['gone'])) {
            $data['gone'] = (object) $data['gone'];   // an object in JSON, whatever its keys
        }
    }
    // A colour that isn't text once stopped every other device of the account syncing (the
    // app's check coerced it, and threw). The app re-checks colours; this keeps out the rest.
    $list = $kind === 'session' ? 'markers' : 'buttons';
    if (isset($data[$list]) && is_array($data[$list])) {
        foreach ($data[$list] as $i => $m) {
            if (is_array($m) && array_key_exists('color', $m) && !is_string($m['color'])) {
                unset($data[$list][$i]['color']);
            }
        }
    }
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || strlen($json) > TALLY_MAX_ITEM_BYTES) {
        return null;
    }
    return [$kind, $id, $updated, false, $json];
}

// How many marker deletions a session remembers; see tally_merge_session().
const TALLY_GONE_KEPT = 5000;

/** A marker's last-edit time, in ms; 0 for one saved before markers had one. */
function tally_marker_u($m): int
{
    return is_array($m) && is_int($m['u'] ?? null) ? $m['u'] : 0;
}

/**
 * Which of two versions of one marker, edited at the same moment, to keep.
 * Has to pick the same one as mergeSession() in index.html whatever order the
 * keys came back in from jsonb, or the phone and the server would keep
 * handing each other their own pick. UTF-8 bytes, compared as hex, sort the
 * same in both.
 */
function tally_marker_tiebreak($m): string
{
    if (!is_array($m)) {
        return '';
    }
    $frames = is_int($m['frames'] ?? null) || is_float($m['frames'] ?? null) ? (int) $m['frames'] : 0;
    $text = '';
    foreach (['color', 'name', 'note', 'bid'] as $k) {
        $text .= (is_string($m[$k] ?? null) ? $m[$k] : '') . "\0";
    }
    return sprintf('%012d', max(0, $frames)) . bin2hex($text);
}

/**
 * One session from two devices, as one: every marker either has, the later
 * edit of a marker both have, and none that either deleted after its last
 * edit (`gone`, marker id => when). The rest of the session (name, rolls,
 * status) is the later version's. Keeping whichever whole session was saved
 * later lost the markers the other device had added: in a load test, a
 * second device fixing notes on a live session lost 136 of 138 of them, and
 * markers logged between its saves vanished.
 *
 * @param array $a the newer version, or the stored one on a tie
 */
function tally_merge_session(array $a, array $b): array
{
    $gone = [];
    foreach ([$a, $b] as $side) {
        foreach (is_array($side['gone'] ?? null) ? $side['gone'] : [] as $id => $at) {
            // json_decode makes an all-digit id an int key.
            $id = (string) $id;
            if (tally_valid_id($id) && is_int($at) && $at > ($gone[$id] ?? -1)) {
                $gone[$id] = $at;
            }
        }
    }
    if (count($gone) > TALLY_GONE_KEPT) {
        arsort($gone);
        $gone = array_slice($gone, 0, TALLY_GONE_KEPT, true);
    }

    $byId = [];
    $order = [];
    // The kept marker's tiebreak, worked out once per id. Recomputing it for every later copy
    // of the same id made a save full of one large marker repeated thousands of times cost
    // its size times the copies: 1.4 MB took 17.6 s of CPU.
    $keptTie = [];
    foreach ([$a, $b] as $side) {
        foreach (is_array($side['markers'] ?? null) ? $side['markers'] : [] as $m) {
            $id = is_array($m) && is_string($m['id'] ?? null) ? $m['id'] : null;
            if ($id === null) {
                continue;
            }
            if (!isset($byId[$id])) {
                $byId[$id] = $m;
                $order[] = $id;
                continue;
            }
            $hu = tally_marker_u($byId[$id]);
            $mu = tally_marker_u($m);
            if ($mu > $hu) {
                $byId[$id] = $m;
                unset($keptTie[$id]);
            } elseif ($mu === $hu) {
                $tie = tally_marker_tiebreak($m);
                $keptTie[$id] ??= tally_marker_tiebreak($byId[$id]);
                if (strcmp($tie, $keptTie[$id]) > 0) {
                    $byId[$id] = $m;
                    $keptTie[$id] = $tie;
                }
            }
        }
    }
    $markers = [];
    foreach ($order as $id) {
        if (isset($gone[$id]) && $gone[$id] >= tally_marker_u($byId[$id])) {
            continue;
        }
        $markers[] = $byId[$id];
    }

    $out = $a;
    $out['markers'] = $markers;
    unset($out['gone']);
    if ($gone !== []) {
        $out['gone'] = $gone;
    }
    return $out;
}

/**
 * What a merge can change about a session, in a form that doesn't depend on
 * marker order or key order, so "did the merge add anything?" has one answer.
 */
function tally_markers_sig(array $s): string
{
    $markers = [];
    foreach (is_array($s['markers'] ?? null) ? $s['markers'] : [] as $m) {
        if (is_array($m) && is_string($m['id'] ?? null)) {
            $markers[$m['id']] = tally_marker_u($m) . ':' . tally_marker_tiebreak($m);
        }
    }
    ksort($markers, SORT_STRING);
    $gone = [];
    foreach (is_array($s['gone'] ?? null) ? $s['gone'] : [] as $id => $at) {
        if (is_int($at)) {
            $gone[(string) $id] = $at;
        }
    }
    ksort($gone, SORT_STRING);
    return json_encode([$markers, $gone]);
}

/**
 * Store what the app sent. A session is merged with what's here (see
 * tally_merge_session()); anything else, and a deletion, is kept only if it's
 * newer: the later change wins.
 *
 * A merge that adds something the sender didn't have is stored one ms later
 * than either version, so every device, the sender included, pulls it.
 *
 * @return array{saved: list<array>, stale: list<array>, rejected: list<array>}
 */
function tally_save(int $userId, array $items): array
{
    $pdo = fm_db();
    $out = ['saved' => [], 'stale' => [], 'rejected' => []];
    $upsert = $pdo->prepare(
        "INSERT INTO tally_items (user_id, kind, id, data, updated, deleted)
              VALUES (?, ?, ?, CAST(? AS jsonb), ?, ?)
         ON CONFLICT (user_id, kind, id) DO UPDATE
                 SET data = EXCLUDED.data, updated = EXCLUDED.updated, deleted = EXCLUDED.deleted,
                     rev = nextval('tally_rev'), saved_at = now()
               WHERE tally_items.updated < EXCLUDED.updated
           RETURNING rev"
    );
    $insert = $pdo->prepare(
        "INSERT INTO tally_items (user_id, kind, id, data, updated, deleted)
              VALUES (?, ?, ?, CAST(? AS jsonb), ?, false)
         ON CONFLICT (user_id, kind, id) DO NOTHING
           RETURNING rev"
    );
    $current = $pdo->prepare(
        'SELECT data, updated, deleted FROM tally_items WHERE user_id = ? AND kind = ? AND id = ? FOR UPDATE'
    );
    $write = $pdo->prepare(
        "UPDATE tally_items SET data = CAST(? AS jsonb), updated = ?, deleted = false,
                rev = nextval('tally_rev'), saved_at = now()
          WHERE user_id = ? AND kind = ? AND id = ?"
    );
    $count = $pdo->prepare('SELECT count(*) AS n FROM tally_items WHERE user_id = ?');
    $count->execute([$userId]);
    $have = (int) $count->fetch()['n'];

    foreach ($items as $raw) {
        $clean = tally_clean_item($raw);
        $ref = ['kind' => (string) ($raw['kind'] ?? ''), 'id' => (string) ($raw['id'] ?? '')];
        if ($clean === null) {
            $out['rejected'][] = $ref;
            continue;
        }
        [$kind, $id, $updated, $deleted, $json] = $clean;
        if ($have >= TALLY_MAX_ITEMS && !tally_exists($userId, $kind, $id)) {
            $out['rejected'][] = $ref + ['reason' => 'full'];
            continue;
        }

        if ($kind === 'session' && !$deleted) {
            $result = tally_save_session($pdo, $insert, $current, $write, $userId, $id, $updated, $json);
            if ($result === 'new') {
                $have++;
            }
            if ($result === 'stale') {
                $out['stale'][] = $ref;
            } else {
                $out['saved'][] = $ref + ['updated' => $updated];
            }
            continue;
        }

        $upsert->bindValue(1, $userId, PDO::PARAM_INT);
        $upsert->bindValue(2, $kind);
        $upsert->bindValue(3, $id);
        $upsert->bindValue(4, $json, $json === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $upsert->bindValue(5, $updated, PDO::PARAM_INT);
        fm_bind_bool($upsert, 6, $deleted);
        $upsert->execute();
        $row = $upsert->fetch();
        if ($row === false) {
            // Not newer than what's here: the app takes the stored one on its
            // next pull.
            $out['stale'][] = $ref;
        } else {
            $out['saved'][] = $ref + ['updated' => $updated];
            $have++;
        }
    }
    return $out;
}

/**
 * One session, merged with what's here under the row's lock, so two devices
 * saving at the same instant can't each merge with a copy the other is
 * about to replace.
 *
 * @return string 'new', 'saved', 'merged' or 'stale'
 */
function tally_save_session(PDO $pdo, PDOStatement $insert, PDOStatement $current, PDOStatement $write,
    int $userId, string $id, int $updated, string $json): string
{
    $pdo->beginTransaction();
    try {
        $insert->execute([$userId, 'session', $id, $json, $updated]);
        if ($insert->fetch() !== false) {
            $pdo->commit();
            return 'new';
        }
        $current->execute([$userId, 'session', $id]);
        $row = $current->fetch();
        $storedDeleted = $row['deleted'] === true || $row['deleted'] === 't';
        $stored = $storedDeleted ? null : json_decode((string) $row['data'], true);
        $storedAt = (int) $row['updated'];
        $incoming = json_decode($json, true);

        if (!is_array($stored)) {
            // Deleted here: as before, only a later change brings it back.
            if ($updated <= $storedAt) {
                $pdo->commit();
                return 'stale';
            }
            $write->execute([$json, $updated, $userId, 'session', $id]);
            $pdo->commit();
            return 'saved';
        }

        $newer = $updated > $storedAt;
        $merged = $newer ? tally_merge_session($incoming, $stored) : tally_merge_session($stored, $incoming);
        $sig = tally_markers_sig($merged);
        if ($newer && $sig === tally_markers_sig($incoming)) {
            // Nothing here the sender didn't have: store it as it came.
            $write->execute([$json, $updated, $userId, 'session', $id]);
            $pdo->commit();
            return 'saved';
        }
        if (!$newer && $sig === tally_markers_sig($stored)) {
            // Nothing new: the app merges the stored one on its next pull.
            $pdo->commit();
            return 'stale';
        }
        if (isset($merged['gone'])) {
            $merged['gone'] = (object) $merged['gone'];   // an object in JSON, whatever its keys
        }
        $mergedJson = json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($mergedJson === false || strlen($mergedJson) > TALLY_MAX_ITEM_BYTES) {
            // Too big together: the later one wins, as it did before merging.
            if ($newer) {
                $write->execute([$json, $updated, $userId, 'session', $id]);
            }
            $pdo->commit();
            return $newer ? 'saved' : 'stale';
        }
        $write->execute([$mergedJson, max($updated, $storedAt) + 1, $userId, 'session', $id]);
        $pdo->commit();
        return 'merged';
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function tally_exists(int $userId, string $kind, string $id): bool
{
    $stmt = fm_db()->prepare('SELECT 1 FROM tally_items WHERE user_id = ? AND kind = ? AND id = ?');
    $stmt->execute([$userId, $kind, $id]);
    return $stmt->fetch() !== false;
}

/**
 * What changed since the app last asked, oldest first.
 *
 * @return array{items: list<array>, cursor: int, more: bool}
 */
function tally_changes(int $userId, int $since): array
{
    $stmt = fm_db()->prepare(
        'SELECT kind, id, data, updated, deleted, rev FROM tally_items
          WHERE user_id = ? AND rev > ? ORDER BY rev LIMIT ' . (TALLY_PULL_PAGE + 1)
    );
    $stmt->execute([$userId, $since]);
    $rows = $stmt->fetchAll();
    $more = count($rows) > TALLY_PULL_PAGE;
    $rows = array_slice($rows, 0, TALLY_PULL_PAGE);
    $items = [];
    $cursor = $since;
    foreach ($rows as $row) {
        $deleted = $row['deleted'] === true || $row['deleted'] === 't';
        $items[] = [
            'kind' => (string) $row['kind'],
            'id' => (string) $row['id'],
            'updated' => (int) $row['updated'],
            'deleted' => $deleted,
            'data' => $deleted || $row['data'] === null ? null : json_decode((string) $row['data'], true),
        ];
        $cursor = max($cursor, (int) $row['rev']);
    }
    return ['items' => $items, 'cursor' => $cursor, 'more' => $more];
}

// ---------------------------------------------------------------------------
// Exports, for the Saved sessions page
//
// The same files the app makes (buildEDL/buildCSV/buildTXT in index.html),
// so a session downloaded here is byte for byte what the phone would have
// shared. tests/export-parity.mjs checks the two agree; change both together.
// ---------------------------------------------------------------------------

/** index.html's RATES: id => [label, base, df]. */
const TALLY_RATES = [
    '23.976' => ['23.976', 24, false], '24' => ['24', 24, false], '25' => ['25', 25, false],
    '29.97' => ['29.97 NDF', 30, false], '29.97df' => ['29.97 DF', 30, true], '30' => ['30', 30, false],
    '48' => ['48', 48, false], '50' => ['50', 50, false], '59.94' => ['59.94 NDF', 60, false],
    '59.94df' => ['59.94 DF', 60, true], '60' => ['60', 60, false],
];

// ---------------------------------------------------------------------------
// The leader's clock. One phone syncs to the camera (the leader) and the person's
// other phones (followers) take its clock from here. Times are server time, so the
// phones' own clocks needn't agree.
// ---------------------------------------------------------------------------

function tally_now_ms(): int
{
    return (int) round(microtime(true) * 1000);
}

/** @return array<string, mixed>|null the clock as the app reads it, or null if none was set */
function tally_clock_get(int $userId): ?array
{
    $stmt = fm_db()->prepare('SELECT frames, at_ms, rate_id, source, device, name, seq, (extract(epoch FROM saved_at) * 1000)::bigint AS saved_ms FROM tally_clock WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    return ['frames' => (float) $row['frames'], 'atMs' => (int) $row['at_ms'], 'rateId' => (string) $row['rate_id'],
            'source' => (string) $row['source'], 'device' => (string) $row['device'], 'name' => (string) $row['name'],
            'seq' => (int) $row['seq'], 'savedMs' => (int) $row['saved_ms']];
}

/**
 * Take a leader's clock. Refused (false) if it isn't a clock the app could have made.
 * @param array<string, mixed> $c
 */
function tally_clock_set(int $userId, array $c): bool
{
    $frames = $c['frames'] ?? null;
    $atMs = $c['atMs'] ?? null;
    $rate = $c['rateId'] ?? null;
    $source = $c['source'] ?? null;
    $device = $c['device'] ?? null;
    $name = $c['name'] ?? '';
    if ((!is_int($frames) && !is_float($frames)) || !is_finite((float) $frames) || $frames < 0 || $frames > 6e6
        || !is_int($atMs) || $atMs < 0
        || !is_string($rate) || !isset(TALLY_RATES[$rate])
        || !is_string($source) || !in_array($source, ['cam', 'ltc', 'man', 'tod'], true)
        || !is_string($device) || !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $device)
        || !is_string($name)) {
        return false;
    }
    $name = mb_substr($name, 0, 60);
    $stmt = fm_db()->prepare(
        'INSERT INTO tally_clock (user_id, frames, at_ms, rate_id, source, device, name)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT (user_id) DO UPDATE
            SET frames = EXCLUDED.frames, at_ms = EXCLUDED.at_ms, rate_id = EXCLUDED.rate_id,
                source = EXCLUDED.source, device = EXCLUDED.device, name = EXCLUDED.name,
                seq = tally_clock.seq + 1, saved_at = now()'
    );
    $stmt->execute([$userId, (float) $frames, $atMs, $rate, $source, $device, $name]);
    return true;
}

/** index.html's RESOLVE_COLORS, in its order: the first of two equally near wins. */
const TALLY_RESOLVE_COLORS = [
    'Blue' => '#3d7cf2', 'Cyan' => '#2fc5d8', 'Green' => '#3fb24a', 'Yellow' => '#f2c12e', 'Red' => '#e8423a',
    'Pink' => '#f35ca8', 'Purple' => '#9a4fd1', 'Fuchsia' => '#c33db8', 'Rose' => '#f08ca0',
    'Lavender' => '#a795f0', 'Sky' => '#86c8f0', 'Mint' => '#72ddb0', 'Lemon' => '#ecec70',
    'Sand' => '#c8a06a', 'Cocoa' => '#6e4e3c', 'Cream' => '#f2e6cc',
];

const TALLY_FORMATS = ['edl' => 'Resolve EDL', 'csv' => 'CSV', 'txt' => 'Text list'];

/** @return array{label: string, base: int, df: bool} */
function tally_rate(?string $id): array
{
    [$label, $base, $df] = TALLY_RATES[$id] ?? TALLY_RATES['23.976'];
    return ['label' => $label, 'base' => $base, 'df' => $df];
}

function tally_frames_per_day(array $r): int
{
    if (!$r['df']) {
        return $r['base'] * 86400;
    }
    $drop = $r['base'] === 30 ? 2 : 4;
    return ($r['base'] * 600 - $drop * 9) * 144;
}

function tally_tc(int $f, array $r): string
{
    $day = tally_frames_per_day($r);
    $f = (($f % $day) + $day) % $day;
    $b = $r['base'];
    if ($r['df']) {
        $drop = $b === 30 ? 2 : 4;
        $per10 = $b * 600 - $drop * 9;
        $perMin = $b * 60 - $drop;
        $d = intdiv($f, $per10);
        $m = $f % $per10;
        $f += $drop * 9 * $d + ($m > $drop ? $drop * intdiv($m - $drop, $perMin) : 0);
    }
    return sprintf('%02d:%02d:%02d%s%02d', intdiv($f, $b * 3600), intdiv($f, $b * 60) % 60, intdiv($f, $b) % 60,
        $r['df'] ? ';' : ':', $f % $b);
}

/** @return array{float, float, float} */
function tally_lab(string $hex): array
{
    $n = hexdec(ltrim($hex, '#'));
    $lin = static function (int $c): float {
        $c /= 255;
        return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    };
    [$r, $g, $b] = [$lin(($n >> 16) & 255), $lin(($n >> 8) & 255), $lin($n & 255)];
    $x = ($r * 0.4124 + $g * 0.3576 + $b * 0.1805) / 0.95047;
    $y = $r * 0.2126 + $g * 0.7152 + $b * 0.0722;
    $z = ($r * 0.0193 + $g * 0.1192 + $b * 0.9505) / 1.08883;
    $t = static fn(float $v): float => $v > 0.008856 ? $v ** (1 / 3) : 7.787 * $v + 16 / 116;
    [$x, $y, $z] = [$t($x), $t($y), $t($z)];
    return [116 * $y - 16, 500 * ($x - $y), 200 * ($y - $z)];
}

function tally_nearest_resolve(string $hex): string
{
    $a = tally_lab($hex);
    $best = 'Blue';
    $bd = INF;
    foreach (TALLY_RESOLVE_COLORS as $name => $h) {
        $b = tally_lab($h);
        $d = ($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2;
        if ($d < $bd) {
            $bd = $d;
            $best = $name;
        }
    }
    return $best;
}

/**
 * A session as stored, made safe to build from: markers with whole frame
 * counts, colours that are colours, text that is text.
 */
function tally_session_for_export(array $data): array
{
    $markers = [];
    foreach (is_array($data['markers'] ?? null) ? $data['markers'] : [] as $m) {
        if (!is_array($m) || !is_numeric($m['frames'] ?? null)) {
            continue;
        }
        $color = (string) ($m['color'] ?? '');
        $markers[] = [
            'frames' => (int) floor((float) $m['frames']),
            'name' => is_string($m['name'] ?? null) && $m['name'] !== '' ? $m['name'] : 'Marker',
            'color' => preg_match('/^#[0-9a-f]{6}$/i', $color) ? $color : TALLY_RESOLVE_COLORS['Blue'],
            'note' => is_string($m['note'] ?? null) ? $m['note'] : '',
        ];
    }
    // Stable since PHP 8, like Array.prototype.sort.
    usort($markers, static fn(array $a, array $b): int => $a['frames'] <=> $b['frames']);
    return [
        'id' => (string) ($data['id'] ?? ''),
        'name' => is_string($data['name'] ?? null) && $data['name'] !== '' ? $data['name'] : 'Session',
        'rateId' => is_string($data['rateId'] ?? null) && isset(TALLY_RATES[$data['rateId']]) ? $data['rateId'] : '23.976',
        'markers' => $markers,
    ];
}

function tally_edl_safe(string $s): string
{
    return trim((string) preg_replace('/[|\r\n]+/', ' ', $s));
}

function tally_build_edl(array $s): string
{
    $r = tally_rate($s['rateId']);
    $out = ['TITLE: ' . tally_edl_safe($s['name']), 'FCM: ' . ($r['df'] ? 'DROP FRAME' : 'NON-DROP FRAME'), ''];
    foreach ($s['markers'] as $i => $m) {
        $a = tally_tc($m['frames'], $r);
        $b = tally_tc($m['frames'] + 1, $r);
        $name = tally_edl_safe($m['note'] !== '' ? $m['name'] . ' - ' . $m['note'] : $m['name']);
        $out[] = sprintf('%03d', $i + 1) . "  001      V     C        $a $b $a $b  ";
        $out[] = ' |C:ResolveColor' . tally_nearest_resolve($m['color']) . " |M:$name |D:1";
        $out[] = '';
    }
    return implode("\n", $out);
}

function tally_csv_cell($v): string
{
    $v = (string) $v;
    return preg_match('/[",\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
}

function tally_build_csv(array $s): string
{
    $r = tally_rate($s['rateId']);
    $rows = [['Session', 'Marker', 'Timecode', 'Name', 'Color', 'Resolve color', 'Note', 'Frame rate']];
    foreach ($s['markers'] as $i => $m) {
        $rows[] = [$s['name'], $i + 1, tally_tc($m['frames'], $r), $m['name'], $m['color'],
            tally_nearest_resolve($m['color']), $m['note'], $r['label']];
    }
    return implode("\n", array_map(static fn(array $row): string => implode(',', array_map('tally_csv_cell', $row)), $rows));
}

function tally_build_txt(array $s): string
{
    $r = tally_rate($s['rateId']);
    $n = count($s['markers']);
    $lines = [$s['name'], $r['label'] . ' fps, ' . $n . ' marker' . ($n === 1 ? '' : 's'), ''];
    foreach ($s['markers'] as $i => $m) {
        $lines[] = sprintf('%3d', $i + 1) . '  ' . tally_tc($m['frames'], $r) . '  ' . $m['name']
            . ($m['note'] !== '' ? '  (' . $m['note'] . ')' : '');
    }
    return implode("\n", $lines);
}

/** index.html's fileSafe(): the name a download is saved under. */
function tally_file_safe(string $s): string
{
    $s = trim((string) preg_replace('/[^\w\- ]+/', '', $s));
    $s = (string) preg_replace('/\s+/', '_', $s);
    return $s === '' ? 'markers' : $s;
}

function tally_build(array $s, string $fmt): string
{
    return $fmt === 'edl' ? tally_build_edl($s) : ($fmt === 'csv' ? tally_build_csv($s) : tally_build_txt($s));
}

// ---------------------------------------------------------------------------
// Pages
// ---------------------------------------------------------------------------

/** A file in this folder with its deploy time on, like fm_asset_url(). */
function tally_asset_url(string $file): string
{
    $time = @filemtime(__DIR__ . '/' . $file);
    return $file . ($time ? '?v=' . $time : '');
}

/** The top of a page here: headers, the shared look and nav bar, this tool's styles. */
function tally_page_head(string $title): void
{
    require_once __DIR__ . '/../auth/page.php';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    // Like The Scripts': nav.css, the favicon and people's photos come from
    // the auth folder, brand.css and its fonts from style/ beside it.
    $parts = parse_url(fm_auth_url());
    $auth = empty($parts['scheme']) || empty($parts['host']) ? '' : ' ' . strtolower($parts['scheme'] . '://'
        . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    $self = "'self'" . $auth;
    // Scripts only from this folder (desktop.js), never inline.
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src $self; font-src $self; img-src $self; "
        . "form-action $self; base-uri 'none'; frame-ancestors 'none'");
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/png" sizes="192x192" href="icons/icon-192.png">
<link rel="stylesheet" href="<?= fm_h(fm_style_url()) ?>">
<link rel="stylesheet" href="<?= fm_h(fm_asset_url('nav.css')) ?>">
<link rel="stylesheet" href="<?= fm_h(tally_asset_url('saved.css')) ?>">
<title><?= fm_h($title) ?> — Tally</title>
</head>
<body>
    <?php
    fm_nav((string) (fm_tool(TALLY_TOOL)['path'] ?? ''));
    echo '<main class="page">';
}

function tally_page_foot(): void
{
    echo "</main>\n</body>\n</html>\n";
}

/**
 * Someone's saved sessions and folders, newest first, deleted ones left out.
 *
 * @return array{sessions: list<array>, folders: array<string, array>}
 */
function tally_saved(int $userId): array
{
    $stmt = fm_db()->prepare(
        "SELECT kind, data, saved_at FROM tally_items WHERE user_id = ? AND NOT deleted AND data IS NOT NULL"
    );
    $stmt->execute([$userId]);
    $sessions = [];
    $folders = [];
    // A row at a time, and only as much of each session as the page shows (how many markers, and
    // their colours in order): someone with a busy year has tens of MB of markers, and decoding
    // all of it at once ran past PHP's memory limit. The files are built from the full session.
    while (($row = $stmt->fetch()) !== false) {
        $data = json_decode((string) $row['data'], true);
        if (!is_array($data) || !tally_valid_id((string) ($data['id'] ?? ''))) {
            continue;
        }
        if ($row['kind'] === 'folder') {
            $folders[$data['id']] = ['name' => is_string($data['name'] ?? null) ? $data['name'] : 'Folder',
                                     'created' => (float) ($data['created'] ?? 0)];
        } elseif ($row['kind'] === 'session') {
            $data['markers'] = array_map(
                static fn(array $m): array => ['frames' => $m['frames'], 'color' => $m['color']],
                tally_session_for_export($data)['markers']
            );
            unset($data['gone']);
            $data['_saved_at'] = (string) $row['saved_at'];
            $sessions[] = $data;
        }
    }
    usort($sessions, static fn(array $a, array $b): int => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
    return ['sessions' => $sessions, 'folders' => $folders];
}

/** One saved session of someone's, or null. */
function tally_saved_session(int $userId, string $id): ?array
{
    if (!tally_valid_id($id)) {
        return null;
    }
    $stmt = fm_db()->prepare(
        "SELECT data FROM tally_items WHERE user_id = ? AND kind = 'session' AND id = ? AND NOT deleted"
    );
    $stmt->execute([$userId, $id]);
    $row = $stmt->fetch();
    $data = $row === false ? null : json_decode((string) $row['data'], true);
    return is_array($data) ? $data : null;
}

// ---------------------------------------------------------------------------
// Desktop sync
//
// A helper on someone's Mac or PC (desktop/) keeps a folder there with every
// saved session's EDL, CSV and text list, fetched from sync.php once a minute.
// It's set up from desktop.php: that makes a setup code, and the install
// command trades the code once (install.php) for the computer's own key,
// which goes straight into the helper's settings and is never shown. Only
// hashes are kept, like the shared sign-in's Claude keys (auth/claude.php).
// A key only reads its own person's files; it can't save, make keys or sign
// in anywhere.
// ---------------------------------------------------------------------------

const TALLY_DESKTOP_KEY_PREFIX = 'tdk_';
const TALLY_DESKTOP_SETUP_PREFIX = 'tds_';
/** How long an install command works for, once made. */
const TALLY_DESKTOP_SETUP_MINUTES = 30;
/** Computers one person may have connected (or waiting to be). */
const TALLY_MAX_DESKTOPS = 10;
const TALLY_DESKTOP_OSES = ['mac' => 'Mac', 'win' => 'Windows'];
/** The first line of sync.php's list, so a helper knows it's reading the right thing. */
const TALLY_SYNC_HEADER = 'tally-sync 1';

/** Their computers: connected ones, and ones whose install command still works. Newest first. */
function tally_desktops(int $userId): array
{
    $stmt = fm_db()->prepare(
        'SELECT id, name, os, created_at, connected_at, last_used_at, token_hash IS NOT NULL AS connected
           FROM tally_desktop_keys
          WHERE user_id = ? AND revoked_at IS NULL AND (token_hash IS NOT NULL OR setup_expires > now())
          ORDER BY created_at DESC, id DESC'
    );
    $stmt->execute([$userId]);
    return array_map(static function (array $r): array {
        $r['connected'] = $r['connected'] === true || $r['connected'] === 't';
        return $r;
    }, $stmt->fetchAll());
}

/**
 * Make a setup code for one computer. The return is the only time it exists in plain text.
 *
 * @return array{0: string, 1: string} the code and '', or '' and what's wrong
 */
function tally_make_desktop_setup(int $userId, string $name): array
{
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));
    $name = function_exists('mb_substr') ? mb_substr($name, 0, 60, 'UTF-8') : substr($name, 0, 60);
    if ($name === '') {
        $name = 'New computer';
    }
    $code = TALLY_DESKTOP_SETUP_PREFIX . bin2hex(random_bytes(20));
    // Counted and inserted in one statement, so two posts can't both squeeze under the cap.
    $stmt = fm_db()->prepare(
        "INSERT INTO tally_desktop_keys (user_id, name, setup_hash, setup_expires)
         SELECT ?::bigint, ?::text, ?::text, now() + (?::int * interval '1 minute')
          WHERE (SELECT count(*) FROM tally_desktop_keys
                  WHERE user_id = ?::bigint AND revoked_at IS NULL
                    AND (token_hash IS NOT NULL OR setup_expires > now())) < ?::int
         RETURNING id"
    );
    $stmt->execute([$userId, $name, hash('sha256', $code), TALLY_DESKTOP_SETUP_MINUTES, $userId, TALLY_MAX_DESKTOPS]);
    if ($stmt->fetch() === false) {
        return ['', 'You already have ' . TALLY_MAX_DESKTOPS . ' computers connected. Disconnect one you don’t use first.'];
    }
    return [$code, ''];
}

/**
 * Trade a setup code for the computer's key, once. Null if the code is
 * unknown, used, expired or disconnected, or its account is off.
 */
function tally_redeem_desktop_setup(string $code, string $os): ?string
{
    if (preg_match('/^' . TALLY_DESKTOP_SETUP_PREFIX . '[0-9a-f]{40}$/', $code) !== 1 || !isset(TALLY_DESKTOP_OSES[$os])) {
        return null;
    }
    $key = TALLY_DESKTOP_KEY_PREFIX . bin2hex(random_bytes(32));
    // One statement, so the same code run twice at once still makes one key.
    $stmt = fm_db()->prepare(
        'UPDATE tally_desktop_keys k
            SET token_hash = ?, setup_hash = NULL, setup_expires = NULL, os = ?, connected_at = now()
           FROM users u
          WHERE u.id = k.user_id AND u.is_active
            AND k.setup_hash = ? AND k.setup_expires > now() AND k.token_hash IS NULL AND k.revoked_at IS NULL
         RETURNING k.id'
    );
    $stmt->execute([hash('sha256', $key), $os, hash('sha256', $code)]);
    return $stmt->fetch() === false ? null : $key;
}

function tally_revoke_desktop(int $userId, int $id): void
{
    fm_db()->prepare('UPDATE tally_desktop_keys SET revoked_at = now() WHERE id = ? AND user_id = ? AND revoked_at IS NULL')
        ->execute([$id, $userId]);
}

/**
 * The name a computer gives itself when it's set up (its Mac or Windows
 * computer name), so Desktop sync can list it without asking for one.
 */
function tally_name_desktop(int $desktopId, string $name): void
{
    $name = trim((string) preg_replace('/[\x00-\x1f\x7f]+|\s+/u', ' ', $name));
    $name = function_exists('mb_substr') ? mb_substr($name, 0, 60, 'UTF-8') : substr($name, 0, 60);
    if ($name !== '') {
        fm_db()->prepare('UPDATE tally_desktop_keys SET name = ? WHERE id = ?')->execute([$name, $desktopId]);
    }
}

/** A computer disconnecting itself: reinstalled, or uninstalled. */
function tally_revoke_desktop_key(string $key): void
{
    fm_db()->prepare('UPDATE tally_desktop_keys SET revoked_at = now() WHERE token_hash = ? AND revoked_at IS NULL')
        ->execute([hash('sha256', $key)]);
}

/**
 * The account a computer's live key belongs to, with desktop_id, or null.
 * Whether they may use Tally is fm_can_use()'s question, as ever.
 */
function tally_user_by_desktop_key(string $key): ?array
{
    if (preg_match('/^' . TALLY_DESKTOP_KEY_PREFIX . '[0-9a-f]{64}$/', $key) !== 1) {
        return null;
    }
    $stmt = fm_db()->prepare(
        'SELECT u.*, k.id AS desktop_id
           FROM tally_desktop_keys k
           JOIN users u ON u.id = k.user_id
          WHERE k.token_hash = ? AND k.revoked_at IS NULL AND u.is_active'
    );
    $stmt->execute([hash('sha256', $key)]);
    $found = $stmt->fetch();
    if ($found === false) {
        return null;
    }
    // A helper asks every minute; "last used" only needs to be about right.
    fm_db()->prepare(
        "UPDATE tally_desktop_keys SET last_used_at = now()
          WHERE id = ? AND (last_used_at IS NULL OR last_used_at < now() - interval '5 minutes')"
    )->execute([(int) $found['desktop_id']]);
    return $found;
}

/**
 * One part of a path on the computer: the name a download is saved under
 * (tally_file_safe()), kept short, and never one Windows won't make.
 */
function tally_desktop_part(string $s): string
{
    $s = substr(tally_file_safe($s), 0, 80);
    $s = rtrim($s, '_-') ?: 'markers';
    return preg_match('/^(con|prn|aux|nul|com[0-9]|lpt[0-9])$/i', $s) ? '_' . $s : $s;
}

/**
 * What a helper keeps: every saved session with markers, as [rev, id, path].
 * The path is where its files go, "Folder/Session" without the extension:
 * a session not in a folder sits at the top. rev changes whenever the session
 * does, so a helper fetches only what changed; a renamed session or folder
 * changes its path. Two sessions that would share a path (names differing in
 * case, too: Mac and Windows don't tell those apart) get the later one's id
 * on the end. Read from the JSON in SQL, so markers are never decoded here.
 *
 * @return list<array{0: int, 1: string, 2: string}>
 */
function tally_desktop_list(int $userId): array
{
    $pdo = fm_db();
    $stmt = $pdo->prepare(
        "SELECT id, data->>'name' AS name FROM tally_items
          WHERE user_id = ? AND kind = 'folder' AND NOT deleted AND data IS NOT NULL"
    );
    $stmt->execute([$userId]);
    $folders = [];
    foreach ($stmt->fetchAll() as $f) {
        $folders[(string) $f['id']] = tally_desktop_part((string) ($f['name'] ?? '') ?: 'Folder');
    }
    $stmt = $pdo->prepare(
        "SELECT id, rev, data->>'name' AS name, data->>'folderId' AS folder_id
           FROM tally_items
          WHERE user_id = ? AND kind = 'session' AND NOT deleted AND data IS NOT NULL
            AND jsonb_typeof(data->'markers') = 'array' AND jsonb_array_length(data->'markers') > 0
          ORDER BY (CASE WHEN jsonb_typeof(data->'created') = 'number' THEN (data->>'created')::float8 END) NULLS FIRST, id"
    );
    $stmt->execute([$userId]);
    $out = [];
    $taken = [];
    foreach ($stmt->fetchAll() as $s) {
        $id = (string) $s['id'];
        if (!tally_valid_id($id)) {
            continue;
        }
        $fid = (string) ($s['folder_id'] ?? '');
        $name = tally_desktop_part((string) ($s['name'] ?? '') ?: 'Session');
        $path = (isset($folders[$fid]) ? $folders[$fid] . '/' : '') . $name;
        if (isset($taken[strtolower($path)])) {
            $path .= '_' . $id;
        }
        $taken[strtolower($path)] = true;
        $out[] = [(int) $s['rev'], $id, $path];
    }
    return $out;
}
