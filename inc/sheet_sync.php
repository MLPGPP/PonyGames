<?php
/**
 * Copies the game list to its own tab in the Google Sheet after every change
 * to games.json (admin saves, accepted submissions, rollbacks).
 *
 * The site sends the whole list to a small Google Apps Script web app in the
 * sheet (tools/google-sheet-sync.gs), which rewrites only that one tab. The
 * other tabs are never touched. Off until both settings are in .env:
 *
 *   SHEET_WEBHOOK_URL     the web app address (https://script.google.com/macros/s/…/exec)
 *   SHEET_WEBHOOK_SECRET  a long random password, the same as SECRET in the script
 *   SHEET_TAB             optional, the tab with a full copy of the list (default
 *                         "site", "off" for no copy); the script only rewrites
 *                         tabs in its own ALLOWED_TABS list
 *
 * Besides that copy, every change is also sent to the team's own "source" tab
 * (inc/sheet_source.php): only the changed values, only into cells that still
 * held the old value, so that tab keeps its own layout and formulas.
 *
 * The sync runs after the page is sent (so saving doesn't wait for Google), and
 * the result is shown in /admin/games.php, with a "Sync now" button.
 */

declare(strict_types=1);
require_once __DIR__ . '/sheet_source.php';

const SHEET_HEADER = [
    'id', 'title', 'page', 'made by', 'status', 'release date', 'added', 'engine', 'platforms',
    'genres', 'tags', 'warnings', 'characters', 'playtime', 'short description', 'description',
    'website', 'downloads', 'cover picture', 'pictures', 'videos',
];

function sheet_sync_enabled(): bool
{
    return sheet_sync_configured() && !sheet_sync_off();
}

/** The sheet's address and password are in .env (it may still be switched off in the admin) */
function sheet_sync_configured(): bool
{
    return env('SHEET_WEBHOOK_URL') !== '' && env('SHEET_WEBHOOK_SECRET') !== '';
}

/**
 * Switched off in Admin → Games → Google Sheet tool: then the site works as if there
 * is no sheet. Nothing goes to the sheet, edits from the sheet are refused (a note in the cell),
 * and new games get the site's own next id. ['by' => …, 'at' => …] when off, else null.
 */
function sheet_sync_off(): ?array
{
    $off = (sheet_sync_status() ?? [])['off'] ?? null;
    return is_array($off) ? $off : null;
}

/** The tab with the full copy, or '' when that copy is off */
function sheet_copy_tab(): string
{
    $t = env('SHEET_TAB', 'site');
    return strtolower($t) === 'off' ? '' : $t;
}

/** POSTs to the sheet's script; returns its answer or throws. */
/**
 * Log of what went to and came from the Google Sheet (Admin → Log). Kept: the newest 3000.
 */
function sheet_log(string $dir, string $action, bool $ok, string $what, string $detail = '', string $who = ''): void
{
    try {
        if ($who === '' && function_exists('admin_who') && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['admin_user'])) $who = admin_who();
        db()->prepare('INSERT INTO sheet_log (created_at, dir, action, ok, who, what, detail) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([time(), $dir, $action, $ok ? 1 : 0, mb_substr($who, 0, 120), mb_substr($what, 0, 1000), mb_substr($detail, 0, 4000)]);
        if (random_int(1, 50) === 1) db()->exec('DELETE FROM sheet_log WHERE id <= (SELECT MAX(id) - 3000 FROM sheet_log)');
    } catch (Throwable $e) {
        error_log('sheet log: ' . $e->getMessage());
    }
}

/** A short line for the log: what a request to the script changes */
function sheet_log_summary(array $p): string
{
    $ids = fn($list) => implode(', ', array_slice(array_unique(array_map(fn($x) => '#' . (is_array($x) ? ($x['id'] ?? '?') . (isset($x['title']) && $x['title'] !== '' ? ' ' . $x['title'] : '') : $x), (array)$list)), 0, 40));
    switch ($p['action'] ?? '') {
        case 'changes':
            $parts = [];
            if ($p['adds'] ?? []) $parts[] = count($p['adds']) . ' new: ' . implode(', ', array_map(fn($a) => '#' . ($a['id'] ?? '?') . ' ' . ($a['values']["name's"] ?? '') . ' with ' . count((array)($a['builds'] ?? [])) . ' version' . (count((array)($a['builds'] ?? [])) === 1 ? '' : 's'), array_slice($p['adds'], 0, 20)));
            if ($p['changes'] ?? []) $parts[] = count($p['changes']) . ' changed: ' . implode(', ', array_map(function ($c) {
                $b = (array)($c['set']['_builds']['builds'] ?? []);
                $what = [];
                if ($n = count(array_filter($b, fn($x) => empty($x['remove']) && empty($x['only']) && empty($x['edit'])))) $what[] = $n . ' version' . ($n === 1 ? '' : 's') . ' new/changed';
                if ($n = count(array_filter($b, fn($x) => !empty($x['edit'])))) $what[] = $n . ' edited';
                if ($n = count(array_filter($b, fn($x) => !empty($x['remove'])))) $what[] = $n . ' removed';
                if ($n = count(array_filter($b, fn($x) => !empty($x['only'])))) $what[] = $n . ' to/from the trash';
                $other = array_diff(array_keys((array)($c['set'] ?? [])), ['_builds']);
                if ($other) $what[] = implode(', ', $other);
                return '#' . ($c['id'] ?? '?') . ' ' . ($c['title'] ?? '') . ($what ? ' (' . implode('; ', $what) . ')' : '');
            }, array_slice($p['changes'], 0, 20)));
            if ($p['deletes'] ?? []) $parts[] = count($p['deletes']) . ' deleted: ' . $ids($p['deletes']);
            return $parts ? implode(' · ', $parts) : 'nothing';
        case 'setCells':
            $cells = (array)($p['cells'] ?? []);
            return count($cells) . ' cell' . (count($cells) === 1 ? '' : 's') . ': ' . implode(', ', array_slice(array_map(fn($c) => (isset($c['id']) ? '#' . $c['id'] . ' ' : '') . 'row ' . ($c['row'] ?? '?') . ' ' . ($c['column'] ?? $c['col'] ?? '') . (isset($c['value']) ? ' → “' . mb_substr(str_replace("\n", ' ', (string)$c['value']), 0, 60) . '”' : ''), $cells), 0, 30));
        default:
            return (string)($p['action'] ?? '?');
    }
}

function sheet_post(array $payload, int $timeout = 60): array
{
    // reading (export, nextId) isn't logged; everything that writes is
    $logged = !in_array($payload['action'] ?? '', ['export', 'nextId', 'ping'], true);
    try {
        $res = sheet_post_raw($payload, $timeout);
    } catch (Throwable $e) {
        if ($logged) sheet_log('to', (string)($payload['action'] ?? ''), false, sheet_log_summary($payload), $e->getMessage());
        throw $e;
    }
    if ($logged) {
        $problems = [];
        foreach ((array)($res['results'] ?? []) as $r) if (is_array($r) && !empty($r['error'])) $problems[] = '#' . ($r['id'] ?? $r['row'] ?? '?') . ': ' . $r['error'];
        sheet_log('to', (string)($payload['action'] ?? ''), !$problems, sheet_log_summary($payload), implode("\n", $problems));
    }
    return $res;
}

function sheet_post_raw(array $payload, int $timeout = 60): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('PHP has no curl');
    $body = json_encode(['secret' => env('SHEET_WEBHOOK_SECRET')] + $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $ch = curl_init(env('SHEET_WEBHOOK_URL'));
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true, // Apps Script answers with a redirect to the result
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) throw new RuntimeException('could not reach Google: ' . $err);
    $res = json_decode((string)$out, true);
    if (!is_array($res)) {
        // Google's error page of a script that stopped with an error: say what it says
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', (string)$out); // not Google's page scripts
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $why = preg_match('/((?:\w+Error|Exception)[^.]{0,250}(?:\(line \d+[^)]*\))?)/u', $text, $m) ? $m[1] : '';
        throw new RuntimeException('unexpected answer from the script (HTTP ' . $code . ')'
            . ($why !== '' ? ': the script stopped with “' . $why . '”' : '. Is it deployed as a web app with access for "Anyone"?' . ($text !== '' ? ' It said: ' . mb_substr($text, 0, 200) : '')));
    }
    if (empty($res['ok'])) throw new RuntimeException('the script said: ' . ($res['error'] ?? 'unknown error'));
    if (isset($res['nextId']) && is_numeric($res['nextId'])) sheet_status_set(['next_id' => (int)$res['nextId']]);
    return $res;
}

/**
 * One row per game, in the order of SHEET_HEADER (all cells text or numbers).
 * $links gets, per column that holds several links, one list per row of
 * [label, url]: the sheet shows those labels on one line, each one clickable.
 */
function sheet_rows(array $games, ?array &$links = null): array
{
    $links = ['downloads' => [], 'videos' => []];
    $base = site_url();
    $abs = fn(string $u) => $u !== '' && $u[0] === '/' ? $base . $u : $u;
    $list = fn($v) => implode(', ', array_map('strval', array_filter((array)$v, 'is_scalar')));
    $rows = [];
    foreach ($games as $g) {
        if (!isset($g['id'])) continue;
        $tags = ['Genre' => [], 'Other' => [], 'warn' => []];
        foreach ((array)($g['tags'] ?? []) as $t) {
            $label = is_array($t) ? (string)($t['label'] ?? '') : (string)$t;
            $type = is_array($t) ? (string)($t['type'] ?? 'Other') : 'Other';
            if ($label === '') continue;
            $tags[$type === 'Genre' ? 'Genre' : ($type === 'Other' ? 'Other' : 'warn')][] = $label;
        }
        // downloads on one line: "Windows 1.0.2 · Linux 1.0.2", each one a link (mirrors are in "source")
        $downloads = [];
        foreach ((array)($g['downloads'] ?? []) as $d) {
            if (!is_array($d) || empty($d['url'])) continue;
            $name = trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? ''));
            $downloads[] = [$name !== '' ? $name : 'download', $abs((string)$d['url'])];
        }
        $videos = [];
        foreach (array_values(array_filter((array)($g['videos'] ?? []), 'is_string')) as $i => $v) $videos[] = ['video ' . ($i + 1), $v];
        $links['downloads'][] = $downloads;
        $links['videos'][] = $videos;
        $oneLine = fn(array $l) => implode(' · ', array_column($l, 0));
        $rows[] = [
            is_numeric($g['id']) ? (int)$g['id'] : (string)$g['id'],
            (string)($g['title'] ?? ''),
            $base . game_path($g),
            $list($g['author'] ?? []),
            (string)($g['status'] ?? ''),
            (string)($g['releaseDate'] ?? ''),
            (string)($g['dateAdded'] ?? ''),
            (string)($g['engine'] ?? ''),
            $list($g['platforms'] ?? []),
            implode(', ', $tags['Genre']),
            implode(', ', $tags['Other']),
            implode(', ', $tags['warn']),
            $list($g['characters'] ?? []),
            (string)($g['playtime'] ?? ''),
            (string)($g['shortDescription'] ?? ''),
            mb_substr((string)($g['fullDescription'] ?? ''), 0, 45000), // a cell holds 50,000 characters
            (string)($g['url'] ?? ''),
            $oneLine($downloads),
            $abs((string)($g['thumbnail'] ?? '')),
            count((array)($g['screenshots'] ?? [])),
            $oneLine($videos),
        ];
    }
    return $rows;
}

function sheet_status_file(): string
{
    return backups_dir() . '/sheet-sync.json';
}

/**
 * ['ok' => bool, 'at' => time, 'rows' => n, 'error' => '...'] of the last copy,
 * 'push' => [ok, at, n, error] of the last changes sent to "source", and
 * 'next_id' => the id the sheet gives the next new game. Null before the first sync.
 */
function sheet_sync_status(): ?array
{
    $s = json_decode((string)@file_get_contents(sheet_status_file()), true);
    return is_array($s) ? $s : null;
}

function sheet_status_set(array $values): void
{
    $s = sheet_sync_status() ?? [];
    @file_put_contents(sheet_status_file(), json_encode(array_merge($s, $values)));
}

/**
 * The id the sheet's "source" tab gives the next new game (0 when not known),
 * asked from the sheet once per request so a new game gets the same id there
 * and here; when the sheet can't be reached, the last known one.
 */
function sheet_next_id(bool $mustAsk = false): int
{
    static $asked = null;
    static $error = '';
    if (!sheet_sync_enabled()) return 0;
    if ($asked === null) {
        try {
            $asked = (int)(sheet_post(['action' => 'nextId'], 15)['nextId'] ?? 0);
        } catch (Throwable $e) {
            error_log('sheet next id: ' . $e->getMessage());
            $asked = 0;
            $error = $e->getMessage();
        }
    }
    // $mustAsk (a new game): only the sheet's own answer, else no id at all (a guess could clash)
    if ($mustAsk && $asked <= 0) throw new RuntimeException('the Google Sheet can\'t be reached to get the new game\'s id' . ($error !== '' ? ' (' . $error . ')' : '') . '. Try again in a moment, so the ids stay the same on the site and in the sheet');
    // new games still waiting for the sheet (it couldn't be reached) have their ids already
    $waiting = 0;
    foreach ((array)(sheet_queue_load()['adds'] ?? []) as $a) $waiting = max($waiting, (int)($a['id'] ?? 0) + 1);
    return max($asked, $waiting, $mustAsk ? 0 : (int)((sheet_sync_status() ?? [])['next_id'] ?? 0));
}

/**
 * Adds every game of the "source" tab that isn't on the site yet (with the
 * sheet's id), in one save. Returns ['added' => n, 'problems' => [...]].
 */
function sheet_import_missing(): array
{
    if (!sheet_sync_enabled()) throw new RuntimeException('SHEET_WEBHOOK_URL and SHEET_WEBHOOK_SECRET are not set in .env');
    @set_time_limit(300);
    $res = sheet_post(['action' => 'export'], 240);
    $data = load_content('games');
    [$games, $added, $problems, $linked] = src_add_missing((array)($data['games'] ?? []), (array)($res['games'] ?? []));
    if ($added || $linked) {
        $data['games'] = $games;
        $GLOBALS['SKIP_SHEET_SYNC'] = true; // they come from the sheet: nothing to send back to "source"
        save_content('games', $data, 'Sheet: added ' . count($added) . ' games that were only in the sheet'
            . ($added ? ' (#' . implode(', #', array_slice($added, 0, 20)) . (count($added) > 20 ? '…' : '') . ')' : '')
            . ($linked ? ', screenshots id for ' . $linked . ' games' : ''));
    }
    return ['added' => count($added), 'linked' => $linked, 'problems' => $problems];
}

/**
 * Sends the changes queued by sheet_sync_later() to the "source" tab, after
 * the ones still waiting from before (sheet-push-queue.json). When the sheet
 * can't be reached (or answers with an error page), all of them wait in that
 * file and go again later: sheet_retry_queue(), on admin pages and when the
 * sheet sends an edit. (Problems with single games, like a name that doesn't
 * match, are not tried again: they're shown under the push status.)
 */
function sheet_push_now(): void
{
    $new = sheet_push_queue(null, true);
    $waiting = sheet_queue_load();
    $todo = [
        'changes' => array_merge((array)($waiting['changes'] ?? []), $new['changes']),
        'adds' => array_merge((array)($waiting['adds'] ?? []), $new['adds']),
        'deletes' => array_merge((array)($waiting['deletes'] ?? []), $new['deletes']),
    ];
    if (!$todo['changes'] && !$todo['adds'] && !$todo['deletes']) return;
    $push = ['ok' => false, 'at' => time(), 'n' => count($todo['changes']) + count($todo['adds']) + count($todo['deletes']), 'error' => ''];
    try {
        $res = sheet_post(['action' => 'changes'] + $todo, 90);
        if (empty($res['ok'])) throw new RuntimeException('the sheet said: ' . ($res['error'] ?? 'no answer'));
        $problems = [];
        foreach ((array)($res['results'] ?? []) as $r) {
            if (!empty($r['error'])) $problems[] = '#' . ($r['id'] ?? '?') . ': ' . $r['error'];
        }
        $push['ok'] = !$problems;
        $push['error'] = implode('; ', array_slice($problems, 0, 5));
        @unlink(sheet_queue_file()); // sent
    } catch (Throwable $e) {
        // not sent: keep them all for later
        $push['error'] = $e->getMessage();
        sheet_queue_save($todo + [
            'since' => (int)($waiting['since'] ?? time()),
            'tries' => (int)($waiting['tries'] ?? 0) + 1,
            'last_try' => time(),
            'last_error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
    if (!$push['ok']) error_log('sheet source push: ' . $push['error']);
    sheet_status_set(['push' => $push]);
}

/** The queued changes of this request; with $add, adds to them; $take: also empties it. */
function sheet_push_queue(?array $add = null, bool $take = false): array
{
    static $q = ['changes' => [], 'adds' => [], 'deletes' => []];
    if ($add) {
        foreach (['changes', 'adds', 'deletes'] as $k) $q[$k] = array_merge($q[$k], (array)($add[$k] ?? []));
    }
    $out = $q;
    if ($take) $q = ['changes' => [], 'adds' => [], 'deletes' => []];
    return $out;
}

/* Changes waiting for the sheet (it couldn't be reached) */

function sheet_queue_file(): string
{
    return dirname(community_db_path()) . '/sheet-push-queue.json';
}

/** ['changes', 'adds', 'since', 'tries', 'last_try', 'last_error'], or [] when nothing waits */
function sheet_queue_load(): array
{
    $f = sheet_queue_file();
    $q = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($q) && (($q['changes'] ?? []) || ($q['adds'] ?? []) || ($q['deletes'] ?? [])) ? $q : [];
}

function sheet_queue_save(array $q): void
{
    @file_put_contents(sheet_queue_file(), json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** How many games' changes wait (0: none) */
function sheet_queue_count(): int
{
    $q = sheet_queue_load();
    return count((array)($q['changes'] ?? [])) + count((array)($q['adds'] ?? [])) + count((array)($q['deletes'] ?? []));
}

/**
 * Tries the waiting changes again (after the page went to the browser): at most
 * every 5 minutes, or now with $force. Called on admin pages and when the sheet
 * sends an edit (then it's reachable).
 */
function sheet_retry_queue(bool $force = false): void
{
    if (!sheet_sync_enabled()) return;
    $q = sheet_queue_load();
    if (!$q) return;
    if (!$force && time() - (int)($q['last_try'] ?? 0) < 300) return;
    if ($force) { sheet_push_now(); return; }
    after_response(fn() => sheet_push_now(), 120);
}

/** Sends the current games.json to the sheet. Returns the new status. */
function sheet_sync_now(): array
{
    $status = ['ok' => false, 'at' => time(), 'rows' => 0, 'error' => ''];
    try {
        if (!sheet_sync_enabled()) throw new RuntimeException('SHEET_WEBHOOK_URL and SHEET_WEBHOOK_SECRET are not set in .env');
        if (sheet_copy_tab() === '') throw new RuntimeException('the copy tab is off (SHEET_TAB=off in .env)');
        $data = load_content('games');
        $rows = sheet_rows((array)($data['games'] ?? []), $links);
        $res = sheet_post([
            'tab' => sheet_copy_tab(),
            'updated' => gmdate('Y-m-d H:i') . ' UTC',
            'header' => SHEET_HEADER,
            'rows' => $rows,
            'links' => $links,
        ]);
        $status['ok'] = true;
        $status['rows'] = (int)($res['rows'] ?? count($rows));
    } catch (Throwable $e) {
        $status['error'] = $e->getMessage();
        error_log('sheet sync: ' . $e->getMessage());
    }
    sheet_status_set($status);
    return $status;
}

/**
 * Called by save_content() for games.json with the games before and after:
 * at the end of the request, after the answer went to the browser, the changes
 * go to "source" and the copy tab is rewritten (once per request).
 */
function sheet_sync_later(array $before = [], array $after = [], bool $push = true): void
{
    static $queued = false;
    if (!sheet_sync_enabled()) return;
    if ($push) sheet_push_queue(source_changes($before, $after, false)); // only new games and builds (see source_changes())
    if ($queued) return;
    $queued = true;
    after_response(function () {
        sheet_push_now();
        if (sheet_copy_tab() !== '') sheet_sync_now();
    }, 150); // inc/bootstrap.php: doesn't hold up the next page
}
