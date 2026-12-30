<?php
/**
 * The mods (data/mods.json) <-> the tab "mods" in the team's Google Sheet,
 * both ways. The script (tools/google-sheet-sync.gs) makes the tab.
 *
 * One row per download of a mod (a mod without downloads: one row). The mod's
 * own info (name, base game, …) stands in every row of that mod; column A is
 * the mod's id on the site, a plain number.
 *
 * Site -> sheet: after every change of mods.json the tab is written again
 * from the site (mods_sheet_later()); also with "Send to the sheet" in
 * /admin/mods.php.
 * Sheet -> site: an edit in the tab sends all rows of that mod to
 * api/sheet-sync.php (mods_sheet_apply()). A row with a name but no id is a
 * new mod: the site gives it the next id and the script writes it in column A.
 * Deleting rows deletes nothing on the site.
 */

declare(strict_types=1);
require_once __DIR__ . '/mods.php';
require_once __DIR__ . '/sheet_sync.php';

const MODS_TAB = 'mods';
const MODS_SHEET_HEADER = ['id', 'name', 'base game', 'version', 'platform', 'label', 'download link', 'archive build id', 'build hash', 'scrogne', 'distributing platform', 'type',
    'status', 'game version', 'requires', 'age restriction', 'distributing', 'creator(s)', 'mod page', 'short description', 'description',
    'install', 'tags', 'characters', 'release date', 'added', 'hidden'];
/** Columns of one download (the rest is the mod's own info, the same in all its rows; the columns of
    MOD_DL_FIELDS are per row: a download's own value, or the mod's, which is that of its first row) */
const MODS_SHEET_DOWNLOAD = ['version', 'platform', 'label', 'download link', 'archive build id', 'build hash', 'scrogne', 'distributing platform', 'type'];
/** Tags that blur the pictures (warning tags on the site) */
const MODS_WARNING_TAGS = ['nsfw', 'gore', 'suggestive', 'blood'];

/** The rows of the tab, in the order of MODS_SHEET_HEADER */
function mods_sheet_rows(array $mods): array
{
    usort($mods, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
    $rows = [];
    foreach ($mods as $m) {
        $own = [
            'id' => (int)$m['id'],
            'name' => (string)($m['title'] ?? ''),
            'base game' => (string)($m['base'] ?? ''),
            'game version' => (string)($m['gameVersion'] ?? ''),
            'requires' => (string)($m['requires'] ?? ''),
            'creator(s)' => implode(', ', game_authors($m)),
            'mod page' => (string)($m['url'] ?? ''),
            'short description' => game_own_short_description($m),
            // one line per row in the sheet: a new line is two spaces (as in "source")
            'description' => mods_sheet_line((string)($m['fullDescription'] ?? '')),
            'install' => mods_sheet_line((string)($m['install'] ?? '')),
            'tags' => implode(', ', array_map(fn($t) => (string)$t['label'], array_filter((array)($m['tags'] ?? []), fn($t) => is_array($t) && mb_strtolower((string)$t['label']) !== 'nsfw'))),
            'age restriction' => is_nsfw($m) && mods_has_nsfw_tag($m) ? 'NSFW' : 'SFW',
            'status' => (string)($m['status'] ?? ''),
            'distributing' => (string)($m['distributing'] ?? ''),
            'characters' => implode(', ', (array)($m['characters'] ?? [])),
            'release date' => (string)($m['releaseDate'] ?? ''),
            'added' => (string)($m['dateAdded'] ?? ''),
            'hidden' => !empty($m['hidden']) ? 'yes' : '',
        ];
        $downloads = (array)($m['downloads'] ?? []) ?: [[]];
        foreach ($downloads as $d) {
            $row = $own + [
                'version' => (string)($d['version'] ?? ''),
                'label' => (string)($d['label'] ?? ''),
                'download link' => (string)($d['url'] ?? ''),
                // a mod build in the archive (games.mare.by/m/<number>): its number and MD5, as "archive build id" and "Build Hash" in the source tab
                'archive build id' => $d ? ((string)($d['build'] ?? '') !== '' ? (string)$d['build'] : mod_build_from_url((string)($d['url'] ?? ''))) : '',
                'build hash' => strtoupper((string)($d['md5'] ?? '')),
                // the build's mirror (from its number; not read back from the sheet)
                'scrogne' => $d ? (string)(mod_build_mirrors($d)[0]['url'] ?? '') : '',
                'distributing platform' => $d ? mod_download_distributor($d) : '',
                // written as in the "source" tab (windows, OSX, Source Code…), several with a comma between
                'platform' => implode(', ', array_map(fn($o) => src_sheet_platform(['source' => 'source code'][$o] ?? $o), (array)($d['platforms'] ?? []))),
                'type' => (string)($d['type'] ?? ''),
            ];
            // this download's own info (status, tags, description…) in its row, else the mod's
            foreach ((array)($d['info'] ?? []) as $k => $val) {
                if (!isset(MOD_DL_FIELDS[$k]) || (string)$val === '') continue;
                $row[MOD_DL_FIELDS[$k][0]] = $k === 'fullDescription' ? mods_sheet_line((string)$val) : (string)$val;
            }
            $rows[] = array_map(fn($k) => $row[$k] ?? '', MODS_SHEET_HEADER);
        }
    }
    return $rows;
}

/** A text in one sheet line: new lines become two spaces */
function mods_sheet_line(string $s): string
{
    return preg_replace('/ *\R */', '  ', trim(str_replace("\r", '', $s)));
}

/** ... and back: two spaces (or more) are a new line on the site */
function mods_sheet_text(string $s): string
{
    return trim(preg_replace('/ {2,}/', "\n", str_replace("\r", '', $s)));
}

function mods_has_nsfw_tag(array $m): bool
{
    foreach ((array)($m['tags'] ?? []) as $t) if (is_array($t) && mb_strtolower((string)$t['label']) === 'nsfw') return true;
    return false;
}

/** Writes the whole tab from mods.json. Returns [ok, rows | error]. */
function mods_sheet_push(): array
{
    try {
        if (!sheet_sync_enabled()) throw new RuntimeException('SHEET_WEBHOOK_URL and SHEET_WEBHOOK_SECRET are not set in .env');
        mods_data(true); // as saved now (all_mods() may have been read earlier in this request, before the save)
        $rows = mods_sheet_rows(array_values(all_mods()));
        $res = sheet_post([
            'tab' => MODS_TAB,
            'updated' => gmdate('Y-m-d H:i') . ' UTC',
            'header' => MODS_SHEET_HEADER,
            'rows' => $rows,
            'note' => 'The mods of pony.games (data/mods.json), last written ' . gmdate('Y-m-d H:i') . ' UTC. Edits here go to the site right away. '
                . 'One row per download; a mod\'s own info (name, base game…) is the same in all its rows. A new row with a name and no id becomes a new mod.',
        ], 90);
        return ['ok' => true, 'rows' => (int)($res['rows'] ?? count($rows))];
    } catch (Throwable $e) {
        error_log('mods -> sheet: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** Called by save_content() for mods.json: the tab is written again after the answer went out (once per request) */
function mods_sheet_later(): void
{
    static $queued = false;
    if ($queued || !sheet_sync_enabled() || !empty($GLOBALS['SKIP_SHEET_SYNC'])) return;
    $queued = true;
    after_response(fn() => mods_sheet_push(), 120);
}

/** A mod from its rows in the tab ($own: the row whose mod info counts, the edited one) */
function mods_sheet_mod(array $old, array $own, array $rows): array
{
    $v = fn(array $r, string $k) => trim((string)($r[$k] ?? ''));
    // the per-download columns (MOD_DL_FIELDS): the mod's own value is its first row's
    if ($rows) foreach (MOD_DL_FIELDS as [$col]) $own[$col] = (string)($rows[0][$col] ?? '');
    $m = $old;
    $m['title'] = $v($own, 'name');
    $m['base'] = $v($own, 'base game');
    $m['gameVersion'] = $v($own, 'game version');
    $m['requires'] = $v($own, 'requires');
    $m['author'] = array_values(array_filter(array_map('trim', preg_split('/\s*[,;\n]\s*/', $v($own, 'creator(s)')) ?: []), fn($x) => $x !== ''));
    $m['url'] = $v($own, 'mod page');
    $m['fullDescription'] = mods_sheet_text($v($own, 'description'));
    $m['shortDescription'] = game_short_description($m['fullDescription'], $v($own, 'short description'));
    $m['install'] = mods_sheet_text($v($own, 'install'));
    $st = mb_strtolower($v($own, 'status'));
    if (isset(MOD_STATUSES[$st]) || $st === '') $m['status'] = $st; // an unknown word: the mod keeps its status
    $di = mb_strtolower($v($own, 'distributing'));
    $m['distributing'] = isset(MOD_DISTRIBUTING[$di]) ? $di : '';
    $chars = [];
    foreach (array_map('trim', explode(',', $v($own, 'characters'))) as $c) foreach (MOD_CHARACTERS as $known) if (mb_strtolower($c) === mb_strtolower($known)) $chars[] = $known;
    $m['characters'] = array_values(array_unique($chars));
    $m['releaseDate'] = $v($own, 'release date');
    $m['dateAdded'] = $v($own, 'added') ?: ($old['dateAdded'] ?? date('Y-m-d'));
    $tags = [];
    foreach (array_filter(array_map('trim', explode(',', $v($own, 'tags'))), fn($x) => $x !== '') as $label) {
        $type = 'Other';
        foreach ((array)($old['tags'] ?? []) as $t) if (is_array($t) && mb_strtolower((string)$t['label']) === mb_strtolower($label)) $type = (string)$t['type'];
        if (in_array(mb_strtolower($label), MODS_WARNING_TAGS, true)) $type = 'warning';
        $tags[] = ['label' => $label, 'type' => $type];
    }
    // age restriction NSFW: the NSFW warning tag (it blurs the pictures)
    $tags = array_values(array_filter($tags, fn($t) => mb_strtolower($t['label']) !== 'nsfw'));
    if (mb_strtoupper($v($own, 'age restriction')) === 'NSFW') $tags[] = ['label' => 'NSFW', 'type' => 'warning'];
    $m['tags'] = $tags;
    if (in_array(mb_strtolower($v($own, 'hidden')), ['yes', 'y', 'true', '1', 'x', 'hidden'], true)) $m['hidden'] = true; else unset($m['hidden']);

    // the downloads: one per row with a link (a download hidden on the site stays hidden)
    $hiddenUrls = [];
    $md5s = [];
    foreach ((array)($old['downloads'] ?? []) as $d) {
        if (!empty($d['hidden'])) $hiddenUrls[(string)$d['url']] = true;
        if (!empty($d['md5'])) $md5s[(string)$d['url']] = (string)$d['md5'];
    }
    $downloads = [];
    foreach ($rows as $r) {
        $url = $v($r, 'download link');
        // only an archive build id: its link is made from it
        if ($url === '' && preg_match('/^\d+$/', $v($r, 'archive build id'))) $url = mod_build_url($v($r, 'archive build id'));
        if ($url === '') continue;
        $d = ['label' => $v($r, 'label'), 'version' => $v($r, 'version'), 'url' => $url];
        $type = mb_strtolower($v($r, 'type'));
        if (in_array($type, ['download', 'web', 'source'], true)) $d['type'] = $type;
        $pf = $v($r, 'distributing platform');
        if ($pf !== '' && $pf !== mod_distributor_of($url)) $d['distributor'] = $pf;
        if ($os = mod_os_list($v($r, 'platform'))) $d['platforms'] = $os;
        if (isset($hiddenUrls[$url])) $d['hidden'] = true;
        // what this row has that differs from the mod's (its first row): the download's own info
        $info = [];
        foreach (MOD_DL_FIELDS as $k => [$col]) $info[$k] = $k === 'fullDescription' ? mods_sheet_text($v($r, $col)) : $v($r, $col);
        if ($oi = mod_dl_info_own($m, $info)) $d['info'] = $oi;
        // a mod build in the archive keeps its number and MD5
        if (($build = mod_build_from_url($url)) !== '') {
            $d['build'] = $build;
            if (isset($md5s[$url])) $d['md5'] = $md5s[$url];
            elseif (preg_match('/^[0-9a-f]{32}$/i', $v($r, 'build hash'))) $d['md5'] = strtoupper($v($r, 'build hash'));
        }
        $downloads[] = $d;
    }
    $m['downloads'] = $downloads;
    return $m;
}

/**
 * Sheet -> site, from api/sheet-sync.php:
 *   {tab: "mods", mods: [{id: "3" | "", rows: [{row: 12, edited: true, values: {"name": "…", …}}, …]}]}
 * Answer: {ok, results: [{id, rows, new | changed | skipped | error}]}
 */
function mods_sheet_apply(array $body, string $who): array
{
    $data = load_content('mods');
    $data['mods'] ??= [];
    $data['bases'] = (object)($data['bases'] ?? []);
    $index = [];
    foreach ($data['mods'] as $i => $m) $index[(string)$m['id']] = $i;
    $results = [];
    $what = [];
    foreach (array_slice((array)($body['mods'] ?? []), 0, 200) as $group) {
        $id = trim((string)($group['id'] ?? ''));
        $rows = [];
        $own = null;
        $rowNos = [];
        $list = array_slice((array)($group['rows'] ?? []), 0, 200);
        usort($list, fn($a, $b) => (int)($a['row'] ?? 0) <=> (int)($b['row'] ?? 0)); // the downloads in the sheet's order
        foreach ($list as $r) {
            $values = [];
            foreach ((array)($r['values'] ?? []) as $k => $val) $values[strtolower(trim((string)$k))] = is_scalar($val) ? (string)$val : '';
            $rows[] = $values;
            if (!empty($r['edited'])) { $rowNos[] = (int)($r['row'] ?? 0); $own ??= $values; }
        }
        if ($own === null) continue;
        try {
            if (trim((string)($own['name'] ?? '')) === '') { $results[] = ['id' => $id, 'rows' => $rowNos, 'skipped' => true]; continue; }
            if ($id !== '' && !preg_match('/^\d+$/', $id)) throw new RuntimeException('the id should be a number (or empty for a new mod)');
            $isNew = $id === '' || !isset($index[$id]);
            if ($id === '') $id = (string)next_mod_id($data['mods']);
            $old = $isNew ? ['id' => (int)$id, 'thumbnail' => '', 'screenshots' => [], 'videos' => [], 'dateAdded' => date('Y-m-d')] : $data['mods'][$index[$id]];
            $m = mods_sheet_mod($old, $own, $rows);
            if ($m['base'] === '') $m['base'] = 'Other games';
            if ($p = mod_problems($m)) throw new RuntimeException(implode(' ', $p));
            if ($isNew) {
                $data['mods'][] = $m;
                $index[$id] = count($data['mods']) - 1;
                $what[] = 'added #' . $id . ' ' . $m['title'];
                $results[] = ['id' => $id, 'rows' => $rowNos, 'new' => true, 'page' => site_url() . mod_path($m)];
            } elseif (json_encode($m) !== json_encode($old)) {
                $data['mods'][$index[$id]] = $m;
                $what[] = '#' . $id . ' ' . $m['title'];
                $results[] = ['id' => $id, 'rows' => $rowNos, 'changed' => true];
            } else {
                $results[] = ['id' => $id, 'rows' => $rowNos, 'changed' => false];
            }
        } catch (Throwable $e) {
            $results[] = ['id' => $id, 'rows' => $rowNos, 'error' => $e->getMessage()];
        }
    }
    if ($what) {
        $GLOBALS['CONTENT_WHO'] = $who;
        $GLOBALS['SKIP_SHEET_SYNC'] = true; // the sheet has these values already (new ids: the script writes them itself)
        save_content('mods', $data, 'Sheet: ' . (count($what) === 1 ? $what[0] : count($what) . ' mods: ' . implode('; ', $what)));
    }
    return ['ok' => true, 'results' => $results];
}
