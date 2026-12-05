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
    return env('SHEET_WEBHOOK_URL') !== '' && env('SHEET_WEBHOOK_SECRET') !== '';
}

/** The tab with the full copy, or '' when that copy is off */
function sheet_copy_tab(): string
{
    $t = env('SHEET_TAB', 'site');
    return strtolower($t) === 'off' ? '' : $t;
}

/** POSTs to the sheet's script; returns its answer or throws. */
function sheet_post(array $payload, int $timeout = 60): array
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
    if (!is_array($res)) throw new RuntimeException('unexpected answer from the script (HTTP ' . $code . '). Is it deployed as a web app with access for "Anyone"?');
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
function sheet_next_id(): int
{
    static $asked = null;
    if (!sheet_sync_enabled()) return 0;
    if ($asked === null) {
        try {
            $asked = (int)(sheet_post(['action' => 'nextId'], 15)['nextId'] ?? 0);
        } catch (Throwable $e) {
            error_log('sheet next id: ' . $e->getMessage());
            $asked = 0;
        }
    }
    return max($asked, (int)((sheet_sync_status() ?? [])['next_id'] ?? 0));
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

/** Sends the changes queued by sheet_sync_later() to the "source" tab. */
function sheet_push_now(): void
{
    $todo = sheet_push_queue();
    if (!$todo['changes'] && !$todo['adds']) return;
    $push = ['ok' => false, 'at' => time(), 'n' => count($todo['changes']) + count($todo['adds']), 'error' => ''];
    try {
        $res = sheet_post(['action' => 'changes'] + $todo, 90);
        $problems = [];
        foreach ((array)($res['results'] ?? []) as $r) {
            if (!empty($r['error'])) $problems[] = '#' . ($r['id'] ?? '?') . ': ' . $r['error'];
        }
        $push['ok'] = !$problems;
        $push['error'] = implode('; ', array_slice($problems, 0, 5));
    } catch (Throwable $e) {
        $push['error'] = $e->getMessage();
    }
    if (!$push['ok']) error_log('sheet source push: ' . $push['error']);
    sheet_status_set(['push' => $push]);
}

/** The queued changes; with $add, adds to them. */
function sheet_push_queue(?array $add = null): array
{
    static $q = ['changes' => [], 'adds' => []];
    if ($add) {
        $q['changes'] = array_merge($q['changes'], $add['changes']);
        $q['adds'] = array_merge($q['adds'], $add['adds']);
    }
    return $q;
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
    if ($push) sheet_push_queue(source_changes($before, $after));
    if ($queued) return;
    $queued = true;
    after_response(function () {
        sheet_push_now();
        if (sheet_copy_tab() !== '') sheet_sync_now();
    }, 150); // inc/bootstrap.php: doesn't hold up the next page
}
