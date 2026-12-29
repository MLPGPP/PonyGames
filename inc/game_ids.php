<?php
/**
 * Game ids by hand (Admin → Games → a game → "Id: change, swap, merge"). Only for
 * exceptions: normally a game keeps the id it got (the Google Sheet numbers them).
 *
 *  - change: the game gets another, free id;
 *  - swap:   two games trade ids;
 *  - merge:  two games (duplicates) become one, with per field the info chosen.
 *
 * Everything tied to an id goes along: likes, reviews and discussion, reports,
 * download / play counts, bookmarks, notifications, corrections waiting in
 * Submissions, and the page views of /game/<id>. The pictures stay where they
 * are (games.json keeps their paths, e.g. /s/18/0.jpg for game 0), so they keep
 * working; the game's picture folder is found from its pictures. The old address
 * /game/<old id> sends visitors on to the new one (data/id-moves.json), except
 * after a swap (then both ids are in use). The Google Sheet isn't changed: these
 * are for making the site match the sheet again.
 */

declare(strict_types=1);

/** The tables with a game_id column (mods use "m<id>": not touched here) */
const GAME_ID_TABLES = ['likes', 'posts', 'reports', 'game_clicks', 'build_clicks', 'build_baseline', 'user_bookmarks', 'notifications', 'submissions'];

/** Moves everything of game $from to game $to in the database (on a merge, the two add up; doubles go). */
function game_ids_db_move(string $from, string $to): void
{
    if ($from === $to) return;
    $pdo = db();
    foreach (GAME_ID_TABLES as $t) {
        // tables where (game, visitor) is unique: a visitor who liked both keeps one like
        $pdo->prepare("UPDATE OR IGNORE $t SET game_id = ? WHERE game_id = ?")->execute([$to, $from]);
        $pdo->prepare("DELETE FROM $t WHERE game_id = ?")->execute([$from]);
    }
    // page views of /game/<id> and /game/<id>-slug
    try {
        $st = $pdo->prepare("SELECT DISTINCT path FROM page_views WHERE path = ? OR path LIKE ?");
        $st->execute(['/game/' . $from, '/game/' . $from . '-%']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) {
            $np = '/game/' . $to . substr((string)$p, strlen('/game/' . $from));
            $pdo->prepare('UPDATE OR IGNORE page_views SET path = ? WHERE path = ?')->execute([$np, $p]);
            $pdo->prepare('DELETE FROM page_views WHERE path = ?')->execute([$p]);
        }
    } catch (Throwable $e) {
        error_log('game ids: page views: ' . $e->getMessage());
    }
}

/** Two games trade everything in the database */
function game_ids_db_swap(string $a, string $b): void
{
    $tmp = '__swap_' . bin2hex(random_bytes(3));
    db()->beginTransaction();
    try {
        game_ids_db_move($a, $tmp);
        game_ids_db_move($b, $a);
        game_ids_db_move($tmp, $b);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

function game_id_moves_file(): string
{
    return dirname(community_db_path()) . '/id-moves.json';
}

/** Where an old game id went (change, merge), or null */
function game_id_moved(string $id): ?string
{
    $m = json_decode((string)@file_get_contents(game_id_moves_file()), true);
    if (!is_array($m) || !isset($m[$id])) return null;
    $to = (string)$m[$id];
    for ($i = 0; $i < 10 && isset($m[$to]); $i++) $to = (string)$m[$to]; // moved again
    return $to;
}

function game_id_move_note(string $from, ?string $to): void
{
    $m = json_decode((string)@file_get_contents(game_id_moves_file()), true);
    if (!is_array($m)) $m = [];
    if ($to === null) unset($m[$from]); else $m[$from] = $to;
    unset($m[(string)$to]); // the new id is a game itself now
    @file_put_contents(game_id_moves_file(), json_encode($m, JSON_PRETTY_PRINT), LOCK_EX);
}

/** The fields of a merge: key => [label, list?]. Lists can take "both". */
const GAME_MERGE_FIELDS = [
    'title' => ['Title', false], 'author' => ['Made by', true], 'status' => ['Status', false], 'releaseDate' => ['Release date', false],
    'dateAdded' => ['Added', false], 'engine' => ['Engine', false], 'playtime' => ['Playtime', false], 'platforms' => ['Platforms', true],
    'tags' => ['Tags', true], 'characters' => ['Characters', true], 'shortDescription' => ['Short description', false],
    'fullDescription' => ['Description', false], 'url' => ['Website', false], 'downloads' => ['Downloads', true],
    'pictures' => ['Pictures', true], 'socials' => ['Social links', true], 'videos' => ['Videos', true],
];

/** A field of a game as text, for the merge table */
function game_merge_text(array $g, string $k): string
{
    if ($k === 'pictures') return implode(', ', array_map('basename', array_filter(array_merge([(string)($g['thumbnail'] ?? '')], (array)($g['screenshots'] ?? [])))))
        . (!empty($g['thumbnail']) ? ' (in ' . dirname((string)$g['thumbnail']) . ')' : '');
    $v = $g[$k] ?? null;
    if ($k === 'tags') return implode(', ', array_map(fn($t) => is_array($t) ? (string)($t['label'] ?? '') : (string)$t, (array)$v));
    if ($k === 'downloads') return implode("\n", array_map(fn($d) => trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? '')) . ': ' . ($d['url'] ?? ''), (array)$v));
    if ($k === 'socials') return implode(', ', array_map(fn($s) => (string)($s['url'] ?? ''), (array)$v));
    if (is_array($v)) return implode(', ', array_map(fn($x) => is_scalar($x) ? (string)$x : json_encode($x), $v));
    return (string)$v;
}

/**
 * Two games as one: $keep is the game whose id stays, $other the one that goes. Per field
 * $choice[k] is 'keep' (the kept game's), 'other', or 'both' (lists). The trash of removed builds,
 * download counts etc. come from both. Returns the merged game (with $keep's id).
 */
function game_merge(array $keep, array $other, array $choice): array
{
    $g = $keep;
    $uniq = function (array $list, callable $key): array {
        $out = $seen = [];
        foreach ($list as $x) { $k = $key($x); if (in_array($k, $seen, true)) continue; $seen[] = $k; $out[] = $x; }
        return $out;
    };
    foreach (GAME_MERGE_FIELDS as $k => [$label, $isList]) {
        $how = (string)($choice[$k] ?? 'keep');
        if ($how === 'keep') continue;
        if ($k === 'pictures') {
            if ($how === 'other') {
                $g['thumbnail'] = $other['thumbnail'] ?? '';
                $g['screenshots'] = $other['screenshots'] ?? [];
            } elseif ($how === 'both') {
                $shots = fn($x) => array_values(array_filter(array_merge([(string)($x['thumbnail'] ?? '')], (array)($x['screenshots'] ?? []))));
                $all = array_values(array_filter(array_merge($shots($keep), $shots($other))));
                $all = array_values(array_unique($all));
                if ($all) { $g['thumbnail'] = $all[0]; $g['screenshots'] = array_slice($all, 1); }
            }
            if (isset($other['screenshotsId']) && !isset($keep['screenshotsId']) && $how === 'other') $g['screenshotsId'] = $other['screenshotsId'];
            continue;
        }
        if ($how === 'other') {
            if (array_key_exists($k, $other)) $g[$k] = $other[$k]; else unset($g[$k]);
        } elseif ($how === 'both' && $isList) {
            $key = match ($k) {
                'downloads', 'socials' => fn($x) => (string)($x['url'] ?? ''),
                'tags' => fn($x) => mb_strtolower(is_array($x) ? (string)($x['label'] ?? '') : (string)$x),
                default => fn($x) => is_scalar($x) ? mb_strtolower((string)$x) : json_encode($x),
            };
            $list = $uniq(array_merge(array_values((array)($keep[$k] ?? [])), array_values((array)($other[$k] ?? []))), $key);
            if ($k === 'characters' && count($list) > 1) $list = array_values(array_diff($list, ['Unknown']));
            $g[$k] = $k === 'downloads' ? ($list ?: null) : $list;
        }
    }
    // never lost: builds in the trash of either, and the other's hidden downloads
    $trash = array_merge((array)($keep['removedBuilds'] ?? []), (array)($other['removedBuilds'] ?? []));
    if ($trash) $g['removedBuilds'] = $uniq($trash, fn($r) => (string)($r['build'] ?? json_encode($r)));
    $g['id'] = $keep['id'];
    return $g;
}
