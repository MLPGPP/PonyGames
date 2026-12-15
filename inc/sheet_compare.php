<?php
/**
 * Comparing the site with the "source" tab of the Google Sheet, both ways
 * (Admin → Games → "Compare with the sheet", admin/sheet.php). First it shows
 * what a sync would change; only the games you tick are then changed.
 *
 *   sheet -> site: games only in the sheet are added (hidden, to check), and
 *                  for the others the site takes the sheet's values (the same
 *                  as an edit in the sheet would do: src_apply(), all columns).
 *   site -> sheet: games only on the site get a row at the bottom of "source"
 *                  (only when the sheet will give them that same id), and the
 *                  site's values go into the sheet (source_changes(): only into
 *                  cells that still hold the sheet's value or are empty).
 *
 * A game whose name differs between site and sheet with the same id is not
 * touched (did the ids move?): "Not the same game".
 */

declare(strict_types=1);
require_once __DIR__ . '/sheet_sync.php';

/** The "source" tab: ['games' => id => rows (column => text), 'nextId' => int] */
function sheet_export(): array
{
    if (!sheet_sync_enabled()) throw new RuntimeException('the Google Sheet is not connected (SHEET_WEBHOOK_URL and SHEET_WEBHOOK_SECRET in .env)');
    @set_time_limit(300);
    $res = sheet_post(['action' => 'export'], 240);
    if (empty($res['ok'])) throw new RuntimeException('the sheet said: ' . ($res['error'] ?? 'no answer'));
    $out = [];
    foreach ((array)($res['games'] ?? []) as $game) {
        $id = trim((string)($game['id'] ?? ''));
        if (!preg_match('/^\d+$/', $id)) continue;
        $rows = [];
        foreach ((array)($game['rows'] ?? []) as $r) {
            $v = [];
            foreach ((array)($r['values'] ?? []) as $k => $x) $v[strtolower(trim((string)$k))] = is_scalar($x) ? (string)$x : '';
            $v['_row'] = (int)($r['row'] ?? 0); // the sheet's row number (an older script doesn't send it: 0)
            $rows[] = $v;
        }
        if ($rows) $out[$id] = $rows;
    }
    // columns of the sync that "source" doesn't seem to have (the script found no column by that name)
    $seen = [];
    foreach ($out as $rows) foreach ($rows as $r) $seen += array_flip(array_keys($r));
    $missing = $out ? array_values(array_filter(SRC, fn($c) => !isset($seen[$c]))) : [];
    $columns = array_values(array_filter(array_map(fn($c) => trim((string)$c), (array)($res['columns'] ?? [])), fn($c) => $c !== ''));
    return ['games' => $out, 'nextId' => (int)($res['nextId'] ?? 0), 'missing' => $missing, 'columns' => $columns];
}

/** One row with the game's single values: the first row with a name, its blanks filled from the other rows */
function sheet_merged_row(array $rows): array
{
    $e = $rows[0];
    foreach ($rows as $r) if (src_val($r, 'title') !== '') { $e = $r; break; }
    foreach (array_keys(SRC) as $k) {
        if (!src_blank(src_val($e, $k))) continue;
        foreach ($rows as $r) if (!src_blank(src_val($r, $k))) { $e[SRC[$k]] = $r[SRC[$k]]; break; }
    }
    // lists (tags, characters, made by): everything in any of its rows, like the site keeps them
    foreach (['tags', 'characters', 'author'] as $k) {
        $all = [];
        foreach ($rows as $r) $all = array_merge($all, src_list(src_val($r, $k)));
        if ($all) $e[SRC[$k]] = implode(', ', src_list(implode(', ', $all)));
    }
    return $e;
}

/** Empty for the sync: nothing, "?", "Unknown", or a list of only those */
function sheet_is_empty($v): bool
{
    if ($v === null || $v === false) return true;
    if (is_array($v)) {
        foreach ($v as $x) if (!sheet_is_empty(is_array($x) ? ($x['label'] ?? $x['url'] ?? json_encode($x)) : $x)) return false;
        return true;
    }
    $v = trim((string)$v);
    return $v === '' || $v === '?' || $v === '~' || strcasecmp($v, 'Unknown') === 0;
}

/** Plain names for the fields of the site and the columns of the sheet */
const SHEET_FIELD_NAMES = [
    'title' => 'Name', 'author' => 'Made by', 'fullDescription' => 'Description', 'shortDescription' => 'Short description',
    'tags' => 'Tags', 'characters' => 'Characters', 'playtime' => 'Playtime', 'status' => 'Status', 'engine' => 'Engine',
    'platforms' => 'Platforms', 'url' => 'Link', 'releaseDate' => 'Release date', 'dateAdded' => 'Added', 'downloads' => 'Downloads',
    'screenshotsId' => 'Picture folder', 'thumbnail' => 'Cover picture', 'screenshots' => 'Screenshots', 'hidden' => 'Hidden',
    "name's" => 'Name', 'source link' => 'Link', 'age restriction' => 'Age (SFW/NSFW)',
    'short description or pitch' => 'Description', 'common tags' => 'Tags', 'creator(s) \\ publisher' => 'Made by',
    'release date' => 'Release date', 'type' => 'Type', 'added to the sheet' => 'Added', 'version' => 'Version', 'platform' => 'Platform', 'screenshots id' => 'Picture folder', '_builds' => 'Builds',
];

/** A list of words out of a site value (tags, characters…), for "＋ x, − y" */
function sheet_words($v): array
{
    $out = [];
    foreach ((array)$v as $x) $out[] = is_array($x) ? (string)($x['label'] ?? $x['version'] ?? '') : (string)$x;
    return array_values(array_filter($out, fn($x) => $x !== ''));
}

/** "＋ a, ＋ b, − c" */
function sheet_plus_minus(array $add, array $remove): string
{
    return implode(', ', array_merge(array_map(fn($x) => '＋ ' . $x, $add), array_map(fn($x) => '− ' . $x, $remove)));
}

/** Short text: “…” around it, cut at 120 characters */
function sheet_quote($v): string
{
    $v = trim(preg_replace('/\s+/', ' ', (string)$v));
    if ($v === '' || $v === '?') return '(empty)';
    return '“' . (mb_strlen($v) > 120 ? mb_substr($v, 0, 120) . '…' : $v) . '”';
}

/** A value as short text: a list as "a, b, c" */
function sheet_text($v): string
{
    if (is_array($v)) return implode(', ', sheet_words($v)) ?: '(empty)';
    if (is_bool($v)) return $v ? 'yes' : 'no';
    return sheet_quote($v);
}

/**
 * Sheet -> site: one line per field that would change on the site:
 * [name, on the site now, would become, '', ＋/− of a list]
 */
function sheet_lines_site(array $site, array $g, array $changed): array
{
    $lines = [];
    foreach ($changed as $k) {
        $name = SHEET_FIELD_NAMES[$k] ?? $k;
        $a = $site[$k] ?? null;
        $b = $g[$k] ?? null;
        if ($k === 'downloads') {
            $lab = fn($d) => trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? ''));
            $oa = array_map($lab, (array)$a);
            $ob = array_map($lab, (array)$b);
            $pm = sheet_plus_minus(array_values(array_diff($ob, $oa)), array_values(array_diff($oa, $ob)));
            $lines[] = [$name, implode(', ', $oa) ?: '(none)', implode(', ', $ob) ?: '(none)', '', $pm !== '' ? $pm : 'links or details of the downloads', $k];
        } elseif (is_array($a) || is_array($b)) {
            $wa = sheet_words($a);
            $wb = sheet_words($b);
            $low = fn($l) => array_map('mb_strtolower', $l);
            $add = array_values(array_filter($wb, fn($x) => !in_array(mb_strtolower($x), $low($wa), true)));
            $rem = array_values(array_filter($wa, fn($x) => !in_array(mb_strtolower($x), $low($wb), true)));
            $lines[] = [$name, sheet_text($a), sheet_text($b), '', ($add || $rem) ? sheet_plus_minus($add, $rem) : 'same words, other order or spelling', $k];
        } else {
            $lines[] = [$name, sheet_text($a), sheet_text($b), '', '', $k];
        }
    }
    return $lines;
}

/** What a column holds in a game's rows now: "a" or "a / b" when its rows differ */
function sheet_cells(array $rows, string $col): string
{
    $vals = [];
    foreach ($rows as $r) {
        $v = trim((string)($r[$col] ?? ''));
        $vals[mb_strtolower($v)] ??= $v;
    }
    $vals = array_values($vals);
    if (count($vals) === 1) return sheet_quote($vals[0]);
    return implode(' / ', array_map('sheet_quote', array_slice($vals, 0, 4))) . (count($vals) > 4 ? ' …' : '') . ' (rows differ)';
}

/**
 * Site -> sheet: one line per column the sheet would get:
 * [name, in the sheet now, would become, rows, ＋/− of a list]
 */
function sheet_lines_sheet(array $change, array $rows): array
{
    $hasRows = sheet_row_list($rows) !== '';
    $lines = [];
    foreach ($change['set'] as $col => $c) {
        $name = SHEET_FIELD_NAMES[$col] ?? (string)$col;
        $where = '';
        if ($hasRows && $col !== '_builds') {
            $hit = sheet_rows_changed($rows, (string)$col, $c);
            if (!$hit) continue; // no cell holds the sheet's old value or is empty: nothing would change there
            $where = sheet_row_list($hit);
        }
        $now = $col !== '_builds' ? sheet_cells($rows, (string)$col) : '';
        switch ($c['mode'] ?? '') {
            case 'replace': case 'status':
                $lines[] = [$name, $now, sheet_quote($c['value'] ?? $c['new'] ?? ''), $where, '', (string)$col];
                break;
            case 'fill':
                $lines[] = [$name, $now, sheet_quote($c['new'] ?? '') . ' in the empty cells', $where, '', (string)$col];
                break;
            case 'list':
                // every word in any of the rows now, and after the change
                $have = [];
                foreach ($rows as $r) $have = array_merge($have, src_list((string)($r[$col] ?? '')));
                $have = src_list(implode(', ', $have));
                $rem = array_map('mb_strtolower', (array)($c['remove'] ?? []));
                $after = array_merge(array_values(array_filter($have, fn($x) => !in_array(mb_strtolower($x), $rem, true))), (array)($c['add'] ?? []));
                $lines[] = [$name, implode(', ', $have) ?: '(empty)', implode(', ', $after) ?: '(empty)', $where, sheet_plus_minus((array)($c['add'] ?? []), (array)($c['remove'] ?? [])), (string)$col];
                break;
            case 'builds':
                $known = array_map(fn($r) => trim((string)($r[SRC['build']] ?? '')), $rows);
                foreach ((array)($c['builds'] ?? []) as $b) {
                    $id = (string)($b['build'] ?? '?');
                    $ids = array_filter([$id, (string)($b['old_build'] ?? '')]);
                    $its = array_values(array_filter($rows, fn($r) => in_array(trim((string)($r[SRC['build']] ?? '')), $ids, true)));
                    $row = $hasRows ? sheet_row_list($its) : '';
                    $nowB = $its ? trim(src_val($its[0], 'version') . ' ' . src_val($its[0], 'platform') . ' · type ' . src_val($its[0], 'type') . ' · build ' . src_val($its[0], 'build')) : '(no row)';
                    $desc = trim(($b['version'] ?? '') . ' ' . ($b['platform'] ?? ''));
                    if (!empty($b['remove'])) $after = 'row removed (or emptied when it is the game\'s only row)';
                    elseif (!empty($b['only'])) $after = 'type “' . ($b['type'] ?? '') . '”';
                    elseif ($its) {
                        $same = mb_strtolower($desc) === mb_strtolower(trim(src_val($its[0], 'version') . ' ' . src_val($its[0], 'platform')));
                        $after = $desc . ' · build ' . $id . ($same ? ' (its Telegram link or MD5 changes)' : '');
                    }
                    else $after = $desc . ' · build ' . $id . ': new row at the bottom of “source” (or an empty row of this version)';
                    $lines[] = ['Build ' . $id, $nowB, $after, $row, '', '_builds:' . $id];
                }
                break;
            default:
                $lines[] = [$name, $now, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $where, '', (string)$col];
        }
    }
    return $lines;
}

/** Is it the same game? (the site's name is one of the names in its rows) */
function sheet_same_game(array $g, array $rows): bool
{
    $t = mb_strtolower(trim((string)$g['title']));
    foreach ($rows as $r) if (mb_strtolower(src_val($r, 'title')) === $t) return true;
    return false;
}

/** "rows 12, 13, 40" for the comparison table ('' when the script doesn't send row numbers) */
function sheet_row_list(array $rows): string
{
    $n = array_values(array_unique(array_filter(array_map(fn($r) => (int)($r['_row'] ?? 0), $rows))));
    if (!$n) return '';
    sort($n);
    // 12, 13, 14 -> 12–14
    $parts = [];
    for ($i = 0; $i < count($n); $i++) {
        $start = $n[$i];
        while ($i + 1 < count($n) && $n[$i + 1] === $n[$i] + 1) $i++;
        $parts[] = $start === $n[$i] ? (string)$start : $start . '–' . $n[$i];
    }
    return (count($n) === 1 ? 'row ' : 'rows ') . implode(', ', $parts);
}

/** The rows of a game in which the sheet would write a change ({mode…}, see source_changes()) */
function sheet_rows_changed(array $rows, string $col, array $c): array
{
    $same = fn($a, $b) => mb_strtolower(trim((string)$a)) === mb_strtolower(trim((string)$b));
    $out = [];
    foreach ($rows as $r) {
        $cell = (string)($r[$col] ?? '');
        switch ($c['mode'] ?? '') {
            case 'replace':
            case 'status': $hit = src_blank($cell) || $same($cell, $c['old'] ?? ''); break;
            case 'fill':   $hit = src_blank($cell); break;
            case 'builds':
                $ids = [];
                foreach ((array)($c['builds'] ?? []) as $b) { $ids[] = (string)($b['build'] ?? ''); if (!empty($b['old_build'])) $ids[] = (string)$b['old_build']; }
                $hit = in_array(trim((string)($r[SRC['build']] ?? '')), $ids, true);
                break;
            default:       $hit = true; // a list: every row of the game
        }
        if ($hit) $out[] = $r;
    }
    return $out;
}

/**
 * Sheet -> site: [{id, title, kind: add|change|mismatch|problem, lines: [[field, what]], game, note, rows}]
 * (only games where something would change)
 */
function sheet_compare_to_site(array $games, array $export): array
{
    $have = [];
    foreach ($games as $g) $have[(string)$g['id']] = $g;
    $vocab = src_vocab($games);
    // every column, except ones the sheet doesn't have (they'd read as empty and wipe the site's values)
    $keys = array_values(array_diff(array_keys(SRC), ['id'], array_keys(array_intersect(SRC, $export['missing'] ?? []))));
    $out = [];
    foreach ($export['games'] as $id => $rows) {
        $id = (string)$id;
        $e = sheet_merged_row($rows);
        $name = src_val($e, 'title');
        if (!isset($have[$id])) continue; // only in the sheet: sheet_compare_missing()
        $site = $have[$id];
        if (!sheet_same_game($site, $rows)) {
            $out[] = ['id' => $id, 'title' => (string)$site['title'], 'kind' => 'mismatch', 'game' => null,
                'note' => 'On the site “' . $site['title'] . '”, in the sheet “' . $name . '”: did the ids move? Not touched.'];
            continue;
        }
        // a column that is empty in all of the game's rows: the site keeps its own value
        $own = array_values(array_filter($keys, fn($k) => !src_blank(src_val($e, $k))));
        try {
            [$g, $changed] = src_apply($site, $rows, $e, $own, $vocab);
        } catch (Throwable $ex) {
            $out[] = ['id' => $id, 'title' => (string)$site['title'], 'kind' => 'problem', 'game' => null, 'note' => $ex->getMessage()];
            continue;
        }
        // nothing in the sheet for it (no builds, no status…): never empty a filled field on the site
        foreach ($changed as $k) if (sheet_is_empty($g[$k] ?? null) && !sheet_is_empty($site[$k] ?? null)) $g[$k] = $site[$k];
        // not real differences: the same picture folder written out, or a short description
        // the site works out again from an unchanged long one: keep the site's
        if (in_array('screenshotsId', $changed, true) && src_game_folder($site) === (string)($g['screenshotsId'] ?? '')) {
            if (array_key_exists('screenshotsId', $site)) $g['screenshotsId'] = $site['screenshotsId']; else unset($g['screenshotsId']);
            foreach (['thumbnail', 'screenshots'] as $k) if (array_key_exists($k, $site)) $g[$k] = $site[$k];
        }
        if (!in_array('fullDescription', $changed, true)) $g['shortDescription'] = $site['shortDescription'] ?? '';
        $changed = array_values(array_filter(array_keys($g + $site), fn($k) => ($site[$k] ?? null) !== ($g[$k] ?? null)));
        if (!$changed) continue;
        $out[] = ['id' => $id, 'title' => (string)$site['title'], 'kind' => 'change', 'lines' => sheet_lines_site($site, $g, $changed), 'game' => $g, 'note' => '', 'rows' => sheet_row_list($rows)];
    }
    usort($out, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    return $out;
}

/**
 * Site -> sheet: [{id, title, kind: add|change|mismatch|problem, lines: [[column, what, rows]], change, add, note, rows}]
 * $change / $add are what goes to the script (action "changes").
 */
function sheet_compare_to_sheet(array $games, array $export): array
{
    $vocab = src_vocab($games);
    // every column, except ones the sheet doesn't have (they'd read as empty and wipe the site's values)
    $keys = array_values(array_diff(array_keys(SRC), ['id'], array_keys(array_intersect(SRC, $export['missing'] ?? []))));
    $out = [];
    $missing = [];
    foreach ($games as $g) {
        $id = (string)$g['id'];
        $rows = $export['games'][$id] ?? null;
        if ($rows === null) { $missing[] = $g; continue; }
        if (!sheet_same_game($g, $rows)) {
            $out[] = ['id' => $id, 'title' => (string)$g['title'], 'kind' => 'mismatch', 'change' => null, 'add' => null,
                'note' => 'On the site “' . $g['title'] . '”, in the sheet “' . src_val(sheet_merged_row($rows), 'title') . '”: did the ids move? Not touched.'];
            continue;
        }
        try {
            // the game as the sheet has it now, then what the site has: the difference goes to the sheet
            [$asSheet] = src_apply($g, $rows, sheet_merged_row($rows), $keys, $vocab);
            $c = source_changes([$asSheet], [$g]);
        } catch (Throwable $ex) {
            $out[] = ['id' => $id, 'title' => (string)$g['title'], 'kind' => 'problem', 'change' => null, 'add' => null, 'note' => $ex->getMessage()];
            continue;
        }
        if (!$c['changes']) continue;
        $change = $c['changes'][0];
        // only values the site has: an empty one never empties the sheet, and builds only on the
        // sheet keep their rows (removing a build is done in the admin, not by comparing)
        foreach ($change['set'] as $col => $set) {
            $mode = $set['mode'] ?? '';
            if (in_array($mode, ['replace', 'status', 'fill'], true) && sheet_is_empty($set['value'] ?? $set['new'] ?? '')) unset($change['set'][$col]);
            elseif ($mode === 'list' && !($set['add'] ?? []) && sheet_is_empty($col === SRC['tags'] ? src_sheet_tags($g) : ($col === SRC['characters'] ? src_sheet_chars($g) : []))) unset($change['set'][$col]);
            elseif ($mode === 'builds') {
                $change['set'][$col]['builds'] = array_values(array_filter((array)$set['builds'], fn($b) => empty($b['remove'])));
                if (!$change['set'][$col]['builds']) unset($change['set'][$col]);
            }
        }
        // columns where no row would change (every row has its own value): left out
        if (sheet_row_list($rows) !== '') {
            foreach ($change['set'] as $col => $set) {
                if ($col !== '_builds' && !sheet_rows_changed($rows, (string)$col, $set)) unset($change['set'][$col]);
            }
        }
        if (!$change['set']) continue;
        $out[] = ['id' => $id, 'title' => (string)$g['title'], 'kind' => 'change', 'lines' => sheet_lines_sheet($change, $rows), 'change' => $change, 'add' => null, 'note' => '', 'rows' => sheet_row_list($rows)];
    }
    // games only on the site: sheet_compare_missing_sheet()
    usort($out, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    return $out;
}

/**
 * Games only in the sheet (Admin → "Games only in the sheet"): what would be added to the site,
 * hidden to check: [{id, title, kind: add|problem, lines: [[field, '', value]], game, note, rows}]
 */
function sheet_compare_missing(array $games, array $export): array
{
    $have = [];
    foreach ($games as $g) $have[(string)$g['id']] = true;
    $vocab = src_vocab($games);
    $show = ['author', 'status', 'tags', 'characters', 'engine', 'playtime', 'releaseDate', 'url', 'platforms', 'downloads', 'screenshotsId', 'fullDescription'];
    $out = [];
    foreach ($export['games'] as $id => $rows) {
        $id = (string)$id;
        if (isset($have[$id]) || src_deleted_game($rows)) continue; // (deleted on the site: not offered again)
        $name = src_val(sheet_merged_row($rows), 'title');
        if ($name === '') continue;
        try {
            $g = src_new_game((int)$id, $rows, $vocab);
        } catch (Throwable $ex) {
            $out[] = ['id' => $id, 'title' => $name, 'kind' => 'problem', 'game' => null, 'note' => $ex->getMessage(), 'rows' => sheet_row_list($rows)];
            continue;
        }
        $lines = [];
        foreach ($show as $k) {
            if (sheet_is_empty($g[$k] ?? null)) continue;
            $v = $k === 'downloads' ? implode(', ', array_map(fn($d) => trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? '')), (array)$g[$k])) : sheet_text($g[$k]);
            $lines[] = [SHEET_FIELD_NAMES[$k] ?? $k, '', $v, '', ''];
        }
        $out[] = ['id' => $id, 'title' => $name, 'kind' => 'add', 'lines' => $lines, 'game' => $g, 'note' => 'Added hidden, to check', 'rows' => sheet_row_list($rows)];
    }
    usort($out, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    return $out;
}

/**
 * Games whose builds in the sheet have more than one description (spaces and
 * capitals don't count; "?" and empty cells are skipped):
 * [{id, title, rows, texts: [[description, "1.0, 1.1", "rows 40–41"]]}]
 */
function sheet_different_descriptions(array $export): array
{
    $out = [];
    foreach ($export['games'] as $id => $rows) {
        $texts = [];
        foreach ($rows as $r) {
            $d = src_val($r, 'desc');
            if (src_blank($d)) continue;
            $key = mb_strtolower(preg_replace('/\s+/', ' ', $d));
            $texts[$key] ??= ['text' => $d, 'rows' => []];
            $texts[$key]['rows'][] = $r;
        }
        if (count($texts) < 2) continue;
        $list = [];
        foreach ($texts as $t) {
            $versions = array_values(array_unique(array_filter(array_map(fn($r) => trim(src_val($r, 'version') . ' ' . src_val($r, 'platform')), $t['rows']))));
            $list[] = [str_replace('  ', "\n", $t['text']), implode(', ', $versions), sheet_row_list($t['rows'])];
        }
        $out[] = ['id' => (string)$id, 'title' => src_val(sheet_merged_row($rows), 'title'), 'rows' => sheet_row_list($rows), 'texts' => $list];
    }
    usort($out, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    return $out;
}

/**
 * Games only on the site (Admin → Site → sheet → "Games only on the site"): what
 * would be added to "source": a row for the game and one per archive build.
 * The sheet numbers games by the order of their names, so a new row gets the
 * next id: only games with exactly that id (in order) can be added.
 * [{id, title, kind: add|problem, lines: [[column, '', value]], add, builds, note}]
 */
function sheet_compare_missing_sheet(array $games, array $export): array
{
    $missing = array_values(array_filter($games, fn($g) => !isset($export['games'][(string)$g['id']])));
    usort($missing, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    $next = (int)$export['nextId'];
    $out = [];
    foreach ($missing as $g) {
        $id = (int)$g['id'];
        if ($next > 0 && $id === $next) {
            $values = src_new_row($g);
            $lines = [];
            foreach ($values as $col => $v) if (!src_blank((string)$v)) $lines[] = [SHEET_FIELD_NAMES[$col] ?? $col, '', mb_strlen((string)$v) > 160 ? mb_substr((string)$v, 0, 160) . '…' : (string)$v, '', ''];
            // its archive builds: a row each, after the game's row (the same changes as a new build on the site)
            $bare = $g;
            unset($bare['downloads'], $bare['removedBuilds']);
            $c = source_changes([$bare], [$g]);
            $builds = null;
            foreach ($c['changes'] as $ch) if (isset($ch['set']['_builds'])) $builds = ['id' => (string)$id, 'title' => (string)$g['title'], 'set' => ['_builds' => $ch['set']['_builds']]];
            foreach ((array)($builds['set']['_builds']['builds'] ?? []) as $b) {
                $lines[] = ['Build ' . ($b['build'] ?? '?'), '', trim(($b['version'] ?? '') . ' ' . ($b['platform'] ?? '')) . ': a row of its own', '', ''];
            }
            $out[] = ['id' => (string)$id, 'title' => (string)$g['title'], 'kind' => 'add', 'lines' => $lines, 'add' => ['id' => (string)$id, 'values' => $values], 'builds' => $builds,
                'note' => 'A new row below the last game in “source”, the sheet gives it id ' . $id, 'rows' => ''];
            $next++;
        } else {
            $out[] = ['id' => (string)$id, 'title' => (string)$g['title'], 'kind' => 'problem', 'add' => null, 'builds' => null, 'rows' => '',
                'note' => 'a new row would get id ' . ($next ?: '?') . ' in the sheet, not ' . $id . ' (the sheet numbers games by the order of their names). Add it in the sheet by hand, at the place that gives it id ' . $id . '.'];
        }
    }
    // games in both, with archive builds (versions) the sheet doesn't have: a row each
    foreach ($games as $g) {
        $rows = $export['games'][(string)$g['id']] ?? null;
        if ($rows === null || !sheet_same_game($g, $rows)) continue;
        $known = array_map(fn($r) => trim((string)($r[SRC['build']] ?? '')), $rows);
        $removed = array_map(fn($r) => (string)($r['build'] ?? ''), (array)($g['removedBuilds'] ?? []));
        $new = [];
        foreach (src_builds($g) as $bid => $b) {
            $bid = (string)$bid;
            if (in_array($bid, $known, true) || in_array($bid, $removed, true)) continue;
            $new[] = ['build' => $bid, 'old_build' => null] + $b;
        }
        if (!$new) continue;
        $lines = [];
        foreach ($new as $b) $lines[] = ['Build ' . $b['build'], '', trim($b['version'] . ' ' . $b['platform']) . ': a row of its own', '', ''];
        $out[] = ['id' => (string)$g['id'], 'title' => (string)$g['title'], 'kind' => 'builds', 'lines' => $lines, 'add' => null,
            'builds' => ['id' => (string)$g['id'], 'title' => (string)$g['title'], 'set' => ['_builds' => ['mode' => 'builds', 'builds' => $new]]],
            'note' => count($new) . ' version' . (count($new) === 1 ? '' : 's') . ' missing in the sheet', 'rows' => sheet_row_list($rows)];
    }
    return $out;
}

/**
 * Sheet -> site, versions only: archive builds in the sheet that the site's game
 * doesn't have as a download yet (not ones removed on the site). Taking them over
 * only adds those downloads (and their platform); the rest of the game stays.
 * [{id, title, kind: versions, lines: [[name, '', what]], game, note, rows}]
 */
function sheet_compare_missing_versions(array $games, array $export): array
{
    $out = [];
    foreach ($games as $site) {
        $rows = $export['games'][(string)$site['id']] ?? null;
        if ($rows === null || !sheet_same_game($site, $rows)) continue;
        $have = array_map(fn($d) => (string)($d['url'] ?? ''), (array)($site['downloads'] ?? []));
        $removed = array_map(fn($r) => (string)($r['build'] ?? ''), (array)($site['removedBuilds'] ?? []));
        $new = [];
        foreach (src_downloads($rows, []) as $d) {
            if (in_array((string)$d['url'], $have, true)) continue;
            if (preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)$d['url'], $m) && in_array($m[1], $removed, true)) continue;
            $new[] = $d;
        }
        if (!$new) continue;
        $g = $site;
        $g['downloads'] = array_merge(array_values((array)($site['downloads'] ?? [])), $new);
        $plats = array_values((array)($site['platforms'] ?? []));
        foreach ($new as $d) if (($d['label'] ?? '') !== '' && $d['label'] !== 'Download' && !in_array($d['label'], $plats, true)) $plats[] = $d['label'];
        $g['platforms'] = $plats;
        $lines = [];
        foreach ($new as $d) $lines[] = [trim($d['label'] . ' ' . $d['version']) ?: 'Download', '', ($d['buttonText'] === 'Play' ? 'Play: ' : '') . $d['url'], '', ''];
        $n = count(array_filter($new, fn($d) => $d['buttonText'] !== 'Play'));
        $out[] = ['id' => (string)$site['id'], 'title' => (string)$site['title'], 'kind' => 'versions', 'lines' => $lines, 'game' => $g,
            'note' => max(1, $n) . ' version' . ($n === 1 ? '' : 's') . ' missing on the site', 'rows' => sheet_row_list($rows)];
    }
    usort($out, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    return $out;
}

/**
 * Sheet -> site, only the ticked fields ($keys; null = all): the site's game with
 * those fields from the sheet's version ($from). A field takes its companions
 * along (description: the short one; picture folder: the pictures).
 */
function sheet_pick_fields(array $site, array $from, ?array $keys): array
{
    if ($keys === null) return $from;
    $with = ['fullDescription' => ['shortDescription'], 'screenshotsId' => ['thumbnail', 'screenshots']];
    $g = $site;
    foreach ($keys as $k) {
        foreach (array_merge([$k], $with[$k] ?? []) as $f) {
            if (array_key_exists($f, $from)) $g[$f] = $from[$f]; else unset($g[$f]);
        }
    }
    return $g;
}

/** Site -> sheet, only the ticked columns ($keys: column names, "_builds:<id>" for a build; null = all) */
function sheet_pick_columns(array $change, ?array $keys): ?array
{
    if ($keys === null) return $change;
    $set = [];
    foreach ($change['set'] as $col => $c) {
        if ($col === '_builds') {
            $builds = array_values(array_filter((array)$c['builds'], fn($b) => in_array('_builds:' . ($b['build'] ?? ''), $keys, true)));
            if ($builds) $set[$col] = ['builds' => $builds] + $c;
        } elseif (in_array((string)$col, $keys, true)) {
            $set[$col] = $c;
        }
    }
    if (!$set) return null;
    $change['set'] = $set;
    return $change;
}


/* ---------------------------------------------------------------------------
   All rows: every cell of every build compared with the site (Admin → Compare
   with the sheet → "Compare all rows"). Per difference you choose: the site
   gets the sheet's value, the cell gets the site's, or your own text for the
   site, the cell or both.
   --------------------------------------------------------------------------- */

/** The columns compared per row: key (SRC) => name. Game info, then a build's own columns. */
const SHEET_ROW_KEYS = [
    'title' => 'Name', 'status' => 'Status', 'engine' => 'Engine', 'url' => 'Link', 'age' => 'Age', 'desc' => 'Description',
    'tags' => 'Tags', 'author' => 'Made by', 'release' => 'Release date', 'characters' => 'Characters', 'playtime' => 'Playtime',
    'shots' => 'Picture folder', 'version' => 'Version', 'platform' => 'Platform', 'telegram' => 'Telegram',
];
const SHEET_BUILD_KEYS = ['version', 'platform', 'telegram'];

/** The site's download(s) for an archive build id */
function sheet_downloads_of(array $g, string $build): array
{
    $out = [];
    foreach ((array)($g['downloads'] ?? []) as $i => $d) {
        if (preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m) && $m[1] === $build) $out[$i] = $d;
    }
    return $out;
}

/** The site's value of a column, written the way the sheet writes it ($d: the download of the row's build) */
function sheet_site_cell(array $g, string $key, ?array $d): string
{
    switch ($key) {
        case 'title': return (string)$g['title'];
        case 'status': return SRC_STATUS_NEW[$g['status'] ?? ''] ?? (string)($g['status'] ?? '');
        case 'engine': return strcasecmp((string)($g['engine'] ?? ''), 'Unknown') === 0 ? '' : (string)($g['engine'] ?? '');
        case 'url': return (string)($g['url'] ?? '');
        case 'age': return src_has_nsfw($g) ? 'NSFW' : 'SFW';
        case 'desc': return str_replace("\n", '  ', str_replace("\r", '', (string)($g['fullDescription'] ?? '')));
        case 'tags': return implode(', ', src_sheet_tags($g));
        case 'author': return implode(', ', src_sheet_list((array)($g['author'] ?? [])));
        case 'release': return (string)($g['releaseDate'] ?? '');
        case 'characters': return implode(', ', array_filter(src_sheet_chars($g), fn($c) => $c !== '?'));
        case 'playtime': return strcasecmp((string)($g['playtime'] ?? ''), 'Unknown') === 0 ? '' : (string)($g['playtime'] ?? '');
        case 'shots': return src_game_folder($g);
        case 'version': return $d ? (string)($d['version'] ?? '') : '';
        case 'platform': return $d ? src_sheet_platform((string)($d['label'] ?? '')) : '';
        case 'telegram':
            foreach ((array)($d['mirrors'] ?? []) as $m) if (str_contains((string)($m['url'] ?? ''), 't.me/')) return (string)$m['url'];
            return '';
    }
    return '';
}

/** Do a sheet cell and the site's value mean the same? (case, spaces, "?", order of a list don't count) */
function sheet_cell_same(string $key, string $sheet, string $site): bool
{
    $norm = fn($v) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$v)));
    $s = src_blank($sheet) ? '' : $norm($sheet);
    $w = src_blank($site) ? '' : $norm($site);
    switch ($key) {
        case 'status':
            return ($s === '' && $w === '') || (SRC_STATUS[$s] ?? $s) === (SRC_STATUS[$w] ?? $w);
        case 'engine':
            // a build has one engine, the site all of them
            if ($s === '') return $w === '';
            $all = array_map($norm, explode(',', $w));
            foreach (array_map($norm, explode(',', $s)) as $e) if (!in_array($e, $all, true)) return false;
            return true;
        case 'tags': case 'author': case 'characters':
            $set = function ($v) use ($norm) { $l = array_map($norm, src_list((string)$v)); $l = array_values(array_diff($l, ['unknown'])); sort($l); return $l; };
            return $set($sheet) === $set($site);
        case 'release':
            return (src_date($sheet) ?? $s) === (src_date($site) ?? $w);
        case 'url': case 'telegram':
            return rtrim($s, '/') === rtrim($w, '/');
        case 'platform':
            $p = fn($v) => mb_strtolower(SRC_PLATFORMS[$v] ?? $v);
            return $p($s) === $p($w);
        case 'playtime':
            return str_replace(['unknown'], '', $s) === str_replace(['unknown'], '', $w);
    }
    return $s === $w;
}

/**
 * Every difference between the rows of "source" and the site, per game:
 * [{id, title, rows, diffs: [[row, key, sheet text, site text, what the row is]]}]
 * $keys: the columns to compare; $empty: also cells that are empty in the sheet; $q: name or id.
 */
function sheet_compare_rows(array $games, array $export, array $keys, bool $empty, string $q = '', bool $newest = false): array
{
    $keys = array_values(array_intersect(array_keys(SHEET_ROW_KEYS), $keys));
    $keys = array_values(array_diff($keys, array_keys(array_intersect(SRC, $export['missing'] ?? []))));
    $out = [];
    foreach ($games as $g) {
        $id = (string)$g['id'];
        $rows = $export['games'][$id] ?? null;
        if ($rows === null || !sheet_same_game($g, $rows)) continue;
        if ($q !== '' && $q !== $id && mb_stripos((string)$g['title'], $q) === false) continue;
        $diffs = [];
        // only the newest version: the row added last ("added to the sheet"), else the lowest one
        if ($newest) $rows = [sheet_newest_row($rows)];
        foreach ($rows as $r) {
            $build = src_val($r, 'build');
            $d = preg_match('/^\d+$/', $build) ? (array_values(sheet_downloads_of($g, $build))[0] ?? null) : null;
            $what = trim(src_val($r, 'version') . ' ' . src_val($r, 'platform')) . (preg_match('/^\d+$/', $build) ? ' · build ' . $build : '');
            foreach ($keys as $k) {
                if (in_array($k, SHEET_BUILD_KEYS, true) && !$d) continue; // a build's own columns: only rows whose build the site has
                $cell = (string)($r[SRC[$k]] ?? '');
                if (!$empty && src_blank($cell)) continue;
                $site = sheet_site_cell($g, $k, $d);
                if (sheet_cell_same($k, $cell, $site)) continue;
                $diffs[] = [(int)($r['_row'] ?? 0), $k, $cell, $site, $what];
            }
        }
        if ($diffs) $out[] = ['id' => $id, 'title' => (string)$g['title'], 'rows' => sheet_row_list($rows), 'diffs' => $diffs];
    }
    usort($out, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    return $out;
}

/** A game's newest row: the latest "added to the sheet" date (rows without one count as oldest), then the lowest row */
function sheet_newest_row(array $rows): array
{
    $best = $rows[0];
    $bestKey = '';
    foreach ($rows as $r) {
        if (in_array(mb_strtolower(src_val($r, 'type')), SRC_BROKEN_TYPES, true) && count($rows) > 1) continue;
        $key = (src_date(src_val($r, 'added')) ?? '0000') . sprintf('%08d', (int)($r['_row'] ?? 0));
        if ($key > $bestKey) { $bestKey = $key; $best = $r; }
    }
    return $best;
}

/**
 * The site's game with one column set from a value written the way the sheet
 * writes it ($build: for a build's own columns). Throws when the value can't be used.
 */
function sheet_set_site(array $g, string $key, string $value, string $build, array $vocab): array
{
    $v = trim(str_replace("\r", '', $value));
    switch ($key) {
        case 'title':
            if ($v === '') throw new RuntimeException("the name can't be empty");
            $g['title'] = mb_substr($v, 0, 200);
            break;
        case 'status':
            $l = mb_strtolower($v);
            $site = SRC_STATUS[$l] ?? (in_array($v, array_values(SRC_STATUS), true) ? $v : null);
            if ($site === null) throw new RuntimeException('status "' . $v . '" is unknown (known: ' . implode(', ', array_keys(SRC_STATUS)) . ')');
            $g['status'] = $site;
            break;
        case 'engine':
            $g['engine'] = src_blank($v) ? 'Unknown' : implode(', ', array_map(fn($e) => src_site_case($e, $vocab['engine']), src_list($v)));
            break;
        case 'url':
            if (!src_blank($v) && !preg_match('#^https?://\S+$#i', $v)) throw new RuntimeException('the link should start with https://');
            $g['url'] = src_blank($v) ? '' : $v;
            break;
        case 'age':
            $tags = array_values(array_filter((array)($g['tags'] ?? []), fn($t) => !(is_array($t) && src_is_nsfw_tag($t))));
            if (mb_strtoupper($v) === 'NSFW') $tags[] = ['label' => 'NSFW', 'type' => 'warning'];
            elseif (mb_strtoupper($v) !== 'SFW') throw new RuntimeException('age should be NSFW or SFW');
            $g['tags'] = $tags;
            break;
        case 'desc':
            $d = $v === '~' ? '' : trim(preg_replace('/ {2,}/', "\n", $v));
            $own = game_own_short_description($g);
            $g['fullDescription'] = $d;
            $g['shortDescription'] = game_short_description($d, $own);
            break;
        case 'tags':
            $nsfw = array_values(array_filter((array)($g['tags'] ?? []), fn($t) => is_array($t) && src_is_nsfw_tag($t)));
            $tags = [];
            foreach (src_list($v) as $l) {
                if (in_array(mb_strtolower($l), SRC_SKIP_TAGS, true) || strcasecmp($l, 'NSFW') === 0) continue;
                $tags[] = $vocab['tags'][mb_strtolower($l)] ?? ['label' => src_site_case($l, []), 'type' => 'Other'];
            }
            $g['tags'] = array_merge($tags, $nsfw);
            break;
        case 'author':
            $g['author'] = src_list($v);
            break;
        case 'release':
            if (src_blank($v)) { $g['releaseDate'] = ''; break; }
            $d = src_date($v);
            if ($d === null) throw new RuntimeException('the release date should look like 2024-05-31, 2024-05 or 2024');
            $g['releaseDate'] = $d;
            break;
        case 'characters':
            $g['characters'] = array_map(fn($c) => src_site_case($c, $vocab['characters']), src_list($v)) ?: ['Unknown'];
            break;
        case 'playtime':
            $times = defined('SUBMIT_PLAYTIMES') ? SUBMIT_PLAYTIMES : ['Unknown', '<5 min', '5m-30m', '30m-2h', '2h-4h', '4h-10h', '10h+'];
            $i = array_search(mb_strtolower($v), array_map('mb_strtolower', $times), true);
            $g['playtime'] = src_blank($v) ? 'Unknown' : ($i !== false ? $times[$i] : $v);
            break;
        case 'shots':
            if (src_blank($v)) break;
            if (!preg_match('/^\d+$/', $v)) throw new RuntimeException('the picture folder should be a number');
            $others = array_diff($vocab['shotUsers'][$v] ?? [], [(string)$g['id']]);
            if ($others) throw new RuntimeException('the picture folder s/' . $v . ' belongs to game #' . implode(', #', $others));
            $g['screenshotsId'] = $v;
            if ($pics = src_folder_shots($v)) [$g['thumbnail'], $g['screenshots']] = $pics;
            break;
        case 'version': case 'platform': case 'telegram':
            $list = sheet_downloads_of($g, $build);
            if (!$list) throw new RuntimeException('the site has no download for build ' . $build);
            foreach ($list as $i => $d) {
                if ($key === 'version') $d['version'] = src_blank($v) ? '' : $v;
                if ($key === 'platform') $d['label'] = SRC_PLATFORMS[mb_strtolower($v)] ?? (src_blank($v) ? 'Download' : src_site_case($v, []));
                if ($key === 'telegram') {
                    $mirrors = array_values(array_filter((array)($d['mirrors'] ?? []), fn($m) => !str_contains((string)($m['url'] ?? ''), 't.me/')));
                    if (!src_blank($v)) {
                        if (!preg_match('#^https?://\S+$#', $v)) throw new RuntimeException('the Telegram link should start with https://');
                        $mirrors[] = ['url' => $v, 'label' => 'telegram'];
                    }
                    $d['mirrors'] = $mirrors;
                }
                $g['downloads'][$i] = $d;
            }
            if ($key === 'platform') {
                $plats = [];
                foreach ((array)$g['downloads'] as $d) if (empty($d['hidden']) && ($d['label'] ?? '') !== 'Download' && !in_array($d['label'], $plats, true)) $plats[] = $d['label'];
                $g['platforms'] = $plats;
            }
            break;
        default:
            throw new RuntimeException('unknown column');
    }
    return $g;
}

/** "source" as sheet_export() gives it, kept 15 minutes (the compare pages, paging and choosing) */
function sheet_export_cached(bool $fresh = false): array
{
    $file = dirname(community_db_path()) . '/sheet-export-cache.json';
    if (!$fresh && is_file($file) && time() - filemtime($file) < 900) {
        $data = json_decode((string)file_get_contents($file), true);
        if (is_array($data) && isset($data['games'])) return $data + ['at' => filemtime($file)];
    }
    $data = sheet_export();
    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    return $data + ['at' => time()];
}

/** After writing to the sheet: the kept copy is old */
function sheet_export_forget(): void
{
    @unlink(dirname(community_db_path()) . '/sheet-export-cache.json');
}
