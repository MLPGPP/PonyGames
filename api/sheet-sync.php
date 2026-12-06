<?php
/**
 * Sheet -> site: edits in the team's "source" tab of the Google Sheet come to
 * games.json right after each edit. The sheet script (tools/google-sheet-sync.gs)
 * sends, per game that has an edited row, all rows of that game:
 *
 *   POST {secret, who, nextId, edited: ["status", ...],
 *         games: [{id: "12", rows: [{row: 40, edited: true, oldName: "...", values: {"name's": "...", ...}}, ...]}]}
 *
 * Only the edited columns change on the site (inc/sheet_source.php has how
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
 * Uses the same secret as the sync to the sheet (SHEET_WEBHOOK_SECRET).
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

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') reply(['ok' => false, 'error' => 'POST only'], 405);
$secret = env('SHEET_WEBHOOK_SECRET');
$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) reply(['ok' => false, 'error' => 'not JSON'], 400);
if ($secret === '' || !is_string($body['secret'] ?? null) || !hash_equals($secret, $body['secret'])) {
    reply(['ok' => false, 'error' => 'wrong secret'], 403);
}
if (isset($body['nextId']) && is_numeric($body['nextId'])) sheet_status_set(['next_id' => (int)$body['nextId']]);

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
            if (src_val($e, 'title') === '') { $results[] = ['id' => $id, 'rows' => $rowNos, 'skipped' => true]; continue; }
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
        [$g, $changed] = src_apply($site, $rows, $e, $edited, $vocab);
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
