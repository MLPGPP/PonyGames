<?php
/**
 * Sheet -> site: edits in the team's "source" tab of the Google Sheet come to
 * games.json right after each edit. The sheet script (tools/google-sheet-sync.gs)
 * sends, per game that has an edited row, all rows of that game:
 *
 *   POST {identity, who, nextId, edited: ["status", ...],
 *         games: [{id: "12", rows: [{row: 40, edited: true, oldName: "...", values: {"name's": "...", ...}}, ...]}]}
 *
 * Automatic: a new game (a new name) is added hidden, and for the others only their builds
 * change (src_sync_builds()); the other info is checked in Admin → Compare with the sheet.
 * (inc/sheet_source.php has how
 * each column maps to the site). An edit in a build column (version, platform,
 * archive build id…) rebuilds the game's archive downloads from its rows.
 * A row with a name whose id isn't on the site yet becomes a new game with
 * that same id (src_new_game()). Deleting rows deletes nothing on the site.
 * Every change is a normal save: backup, "Recent changes" with roll back, and
 * members who bookmarked the game get their notification.
 *
 * To be safe when ids in the sheet moved (they come from the order of the
 * names), the name in the sheet has to match the game's title on the site.
 *
 * Answer: {ok, results: [{id, rows, new | changed | skipped | error}]}
 * Who sends it: "identity" is a Google identity token (ScriptApp.getIdentityToken()),
 * checked with Google; its email has to be in SHEET_EDITORS in .env (the
 * account that installed the sheet's edit trigger). No password: anyone who
 * copies the sheet gets the script's code, but not that account's token.
 */

declare(strict_types=1);
require __DIR__ . '/../inc/content.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * The email of a Google identity token when it's one of SHEET_EDITORS, else ['error' => why].
 * Google checks the signature and expiry (tokeninfo); a good answer is kept until the token expires.
 */
function sheet_identity_email(string $token): string|array
{
    $allowed = array_filter(array_map(fn($e) => strtolower(trim($e)), explode(',', env('SHEET_EDITORS'))));
    if (!$allowed) return ['error' => 'SHEET_EDITORS is not set in the site\'s .env'];
    if ($token === '' || strlen($token) > 4096) return ['error' => 'no identity token: update the sheet script (tools/google-sheet-sync.gs)'];
    $file = dirname(community_db_path()) . '/sheet-identities.json';
    $kept = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    $key = hash('sha256', $token);
    $claims = (isset($kept[$key]) && $kept[$key]['exp'] > time()) ? $kept[$key] : null;
    if (!$claims) {
        $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?' . http_build_query(['id_token' => $token]));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10]);
        $res = json_decode((string)curl_exec($ch), true);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code !== 200 || !is_array($res)) return ['error' => 'Google did not accept the identity token (HTTP ' . $code . ')'];
        if (!in_array($res['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true) || (int)($res['exp'] ?? 0) <= time()
            || !in_array((string)($res['email_verified'] ?? ''), ['true', '1'], true)) return ['error' => 'the identity token is not valid'];
        $claims = ['email' => strtolower((string)($res['email'] ?? '')), 'exp' => (int)$res['exp']];
        $kept = array_filter($kept, fn($c) => ($c['exp'] ?? 0) > time());
        $kept[$key] = $claims;
        @file_put_contents($file, json_encode($kept), LOCK_EX);
    }
    if (!in_array($claims['email'], $allowed, true)) return ['error' => 'the sheet script runs as ' . $claims['email'] . ', which is not in SHEET_EDITORS'];
    return $claims['email'];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') reply(['ok' => false, 'error' => 'POST only'], 405);
$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) reply(['ok' => false, 'error' => 'not JSON'], 400);
$sender = sheet_identity_email((string)($body['identity'] ?? ''));
if (!is_string($sender)) reply(['ok' => false, 'error' => $sender['error']], 403);
if (isset($body['nextId']) && is_numeric($body['nextId'])) sheet_status_set(['next_id' => (int)$body['nextId']]);
sheet_retry_queue(); // the sheet is reachable now: send what was waiting (after this answer)

$who = 'Google Sheet' . (is_string($body['who'] ?? null) && $body['who'] !== '' ? ' (' . mb_substr($body['who'], 0, 80) . ')' : '');
// an edit in the tab "mods": the pony mods (inc/mods_sheet.php)
if (($body['tab'] ?? '') === 'mods') {
    require_once __DIR__ . '/../inc/mods_sheet.php';
    try {
        reply(mods_sheet_apply($body, $who));
    } catch (Throwable $ex) {
        error_log('sheet -> mods: ' . $ex->getMessage());
        reply(['ok' => false, 'error' => 'could not save on the site: ' . $ex->getMessage()], 500);
    }
}
$keyOf = array_flip(SRC); // column name -> key
$edited = [];
foreach ((array)($body['edited'] ?? []) as $col) {
    $k = $keyOf[strtolower(trim((string)$col))] ?? null;
    if ($k !== null && $k !== 'id') $edited[] = $k;
}
$edited = array_values(array_unique($edited));

$data = load_content('games');
$games = (array)($data['games'] ?? []);
$index = [];
foreach ($games as $i => $g) $index[(string)$g['id']] = $i;
$vocab = src_vocab($games);
$results = [];
$what = [];
$low = fn(string $s) => mb_strtolower(trim($s));

foreach (array_slice((array)($body['games'] ?? []), 0, 200) as $game) {
    $id = trim((string)($game['id'] ?? ''));
    $rows = [];
    $editedRows = [];
    $oldNames = [];
    foreach (array_slice((array)($game['rows'] ?? []), 0, 500) as $r) {
        $values = [];
        foreach ((array)($r['values'] ?? []) as $k => $v) $values[strtolower(trim((string)$k))] = is_scalar($v) ? (string)$v : '';
        $rows[] = $values;
        if (!empty($r['edited'])) {
            $editedRows[] = ['no' => (int)($r['row'] ?? 0), 'values' => $values];
            if (is_string($r['oldName'] ?? null)) $oldNames[] = $low($r['oldName']);
        }
    }
    $rowNos = array_column($editedRows, 'no');
    if (!$editedRows) continue;
    $e = $editedRows[0]['values'];
    try {
        if (!preg_match('/^\d+$/', $id)) {
            if (trim(src_val($e, 'title')) === '') { $results[] = ['id' => $id, 'rows' => $rowNos, 'skipped' => true]; continue; }
            throw new RuntimeException('this row has no id (is the formula in the id column missing?)');
        }
        $names = array_map(fn($r) => $low(src_val($r, 'title')), $rows);
        if (!isset($index[$id])) {
            // not on the site yet: a new game (every name in the sheet is a game on the site)
            if (src_val($e, 'title') === '' || src_deleted_game($rows)) { $results[] = ['id' => $id, 'rows' => $rowNos, 'skipped' => true]; continue; } // (deleted on the site: stays deleted)
            $g = src_new_game((int)$id, $rows, $vocab);
            $games[] = $g;
            $index[$id] = count($games) - 1;
            $what[] = 'added #' . $g['id'] . ' ' . $g['title'];
            $results[] = ['id' => $id, 'rows' => $rowNos, 'new' => true, 'page' => site_url() . game_path($g)];
            continue;
        }
        $site = $games[$index[$id]];
        $title = $low((string)$site['title']);
        $same = in_array($title, $names, true) || (in_array('title', $edited, true) && in_array($title, $oldNames, true));
        if (!$same) {
            throw new RuntimeException('id ' . $id . ' is "' . $site['title'] . '" on the site, but "' . src_val($e, 'title')
                . '" here. Did the ids move (a name added or changed in a row above)? Nothing was saved.');
        }
        // only the builds (new ones, broken ones): the rest of the game's info is not synced by itself
        // any more (Admin → Games → Compare with the sheet: check and choose per row)
        [$g, $changed] = src_sync_builds($site, $rows);
        if ($changed) {
            $games[$index[$id]] = $g;
            $what[] = '#' . $g['id'] . ' ' . $g['title'] . ' (' . implode(', ', $changed) . ')';
        }
        $results[] = ['id' => $id, 'rows' => $rowNos, 'changed' => $changed];
    } catch (Throwable $ex) {
        $results[] = ['id' => $id, 'rows' => $rowNos, 'error' => $ex->getMessage()];
    }
}

if ($what) {
    try {
        $data['games'] = $games;
        $GLOBALS['CONTENT_WHO'] = $who;     // shown under Recent changes in /admin/games.php
        $GLOBALS['SKIP_SHEET_SYNC'] = true; // the sheet already has these values: don't send them back to "source"
        save_content('games', $data, 'Sheet: ' . (count($what) === 1 ? $what[0] : count($what) . ' games: ' . implode('; ', $what)));
    } catch (Throwable $ex) {
        error_log('sheet -> site: ' . $ex->getMessage());
        reply(['ok' => false, 'error' => 'could not save on the site: ' . $ex->getMessage()], 500);
    }
}
reply(['ok' => true, 'results' => $results]);
