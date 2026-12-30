<?php
/**
 * The team's own "source" tab of the Google Sheet, both ways.
 *
 * In "source" every row is one build (a version for one platform), so a game
 * is spread over several rows that repeat its name, status, description and
 * so on. The id in column A is a formula in the sheet (the place of the name
 * in the list of unique names), the same id the site uses.
 *
 * Sheet -> site (api/sheet-sync.php): the script sends all rows of a game in
 * which a cell was edited; source_apply_rows() turns them into the game.
 * Site -> sheet (inc/sheet_sync.php): source_changes() lists what changed in
 * games.json; the script writes that only into cells that still held the old
 * value (or were empty), so builds that differ on purpose stay as they are.
 * Formula cells are never written by the script.
 */

declare(strict_types=1);

/** The source columns the sync uses (header text in row 1, or the label in row 2 under it, lowercase). */
const SRC = [
    'id' => 'id',
    'title' => "name's",
    'version' => 'version',
    'platform' => 'platform',
    'telegram' => 'telegram',
    'mare' => 'mare.by',
    'status' => 'status',
    'engine' => 'engine',
    'url' => 'source link',
    'build' => 'archive build id',
    'age' => 'age restriction',
    'desc' => 'short description or pitch',
    'tags' => 'common tags',
    'author' => 'creator(s) \\ publisher',
    'release' => 'release date',
    'type' => 'type',
    'characters' => 'characters',
    'playtime' => 'playtime',
    'added' => 'added to the sheet',
    'scrogne' => 'scrogne',
    'autumn' => 'windows logic',
    'shots' => 'screenshots id',
];
/** The column with the site's ★ (site → sheet only, src_version_meta()); not in SRC: the site never reads it */
const SRC_RECOMMENDED = 'recommended';
/** Columns of a build: an edit there rebuilds the game's downloads. */
const SRC_BUILD_KEYS = ['version', 'platform', 'telegram', 'mare', 'build', 'type', 'scrogne', 'autumn'];
/** Row types in "source" whose builds are downloads on the site, and the ones that never are. */
const SRC_DOWNLOAD_TYPES = ['game', 'game source'];
const SRC_BROKEN_TYPES = ['build broken', 'cannot archive', 'lost', 'deleted from site'];
/** The type the script gives all rows of a game deleted on the site (the rows stay, so the ids don't move) */
const SRC_DELETED_TYPE = 'deleted from site';

/** Are these the rows of a game deleted on the site? (every row has type "Deleted from site") */
function src_deleted_game(array $rows): bool
{
    if (!$rows) return false;
    foreach ($rows as $r) if (mb_strtolower(src_val($r, 'type')) !== SRC_DELETED_TYPE) return false;
    return true;
}
/** The type a build's row gets in the sheet when it's removed in the admin */
const SRC_REMOVED_TYPE = 'Build Broken';
/** Sheet status -> site status, and the site status -> what a new sheet cell gets. */
const SRC_STATUS = [
    'released' => 'Released', 'beta' => 'In Development', 'demo' => 'In Development',
    'concept' => 'Upcoming', 'storepage' => 'Upcoming', 'discontinued' => 'Cancelled', 'cancelled' => 'Cancelled',
];
const SRC_STATUS_NEW = ['Released' => 'released', 'In Development' => 'beta', 'Upcoming' => 'concept', 'Cancelled' => 'cancelled'];
/** Sheet platform -> download label on the site. */
const SRC_PLATFORMS = [
    'windows' => 'Windows', 'windows_x32' => 'Windows', 'linux' => 'Linux', 'osx' => 'OSX', 'android' => 'Android',
    'web' => 'Web', 'flash' => 'Flash', 'source code' => 'Source code', 'vr' => 'VR', 'ios' => 'iOS',
    'ps4' => 'PS4', 'xboxone' => 'Xbox One', 'switch' => 'Switch', 'snes' => 'SNES', 'nintendo ds' => 'Nintendo DS',
    'gba' => 'GBA', 'nintendo x64' => 'Nintendo 64', 'game boy' => 'Game Boy', 'roblox' => 'Roblox',
];
/** The download labels offered in the game editor (a list to pick from, or type your own): the sheet's platforms */
const GAME_DOWNLOAD_LABELS = ['Windows', 'Linux', 'OSX', 'Android', 'iOS', 'Web', 'VR', 'Flash', 'Source code',
    'PS4', 'Xbox One', 'Switch', 'SNES', 'Nintendo DS', 'GBA', 'Nintendo 64', 'Game Boy', 'Roblox'];
/** Words in "common tags" that aren't tags on the site. */
const SRC_SKIP_TAGS = ['?', '~', 'oc only'];

/** "?", "~" and empty mean "not known" in the sheet. */
function src_blank(?string $v): bool
{
    $v = trim((string)$v);
    return $v === '' || $v === '?' || $v === '~';
}

function src_val(array $row, string $key): string
{
    return trim(str_replace("\r", '', (string)($row[SRC[$key]] ?? '')));
}

/** "a, b, c" -> ['a', 'b', 'c'] (without blanks and doubles) */
function src_list(string $s): array
{
    $out = [];
    foreach (explode(',', $s) as $x) {
        $x = mb_substr(trim($x), 0, 80);
        if (src_blank($x)) continue;
        foreach ($out as $y) if (mb_strtolower($y) === mb_strtolower($x)) continue 2;
        $out[] = $x;
    }
    return $out;
}

/** The way the site writes a word that's in the sheet in another case ("flash" -> "Flash"), from the words the site already has. */
function src_site_case(string $v, array $known): string
{
    $k = mb_strtolower($v);
    foreach ($known as $w) if (mb_strtolower($w) === $k) return $w;
    return mb_strtoupper(mb_substr($v, 0, 1)) . mb_substr($v, 1);
}

/** Every game's [engines, characters, tags label => tag] on the site, to keep its spelling, and which game has which picture folder. */
function src_vocab(array $games): array
{
    require_once __DIR__ . '/screenshots.php';
    $v = ['engine' => [], 'characters' => [], 'tags' => [], 'shotUsers' => shot_folder_users($games)];
    foreach ($games as $g) {
        foreach (array_map('trim', explode(',', (string)($g['engine'] ?? ''))) as $en) if ($en !== '') $v['engine'][$en] = $en;
        foreach ((array)($g['characters'] ?? []) as $c) $v['characters'][$c] = $c;
        foreach ((array)($g['tags'] ?? []) as $t) {
            if (is_array($t) && ($t['label'] ?? '') !== '') $v['tags'][mb_strtolower($t['label'])] ??= ['label' => (string)$t['label'], 'type' => (string)($t['type'] ?? 'Other')];
        }
    }
    $v['engine'] = array_values($v['engine'] + ['UE' => 'UE', 'HTML5' => 'HTML5', 'RPGMaker' => 'RPGMaker']);
    $v['characters'] = array_values($v['characters'] + ['Secondary Cast' => 'Secondary Cast']);
    return $v;
}

function src_is_nsfw_tag(array $t): bool
{
    return strcasecmp((string)($t['label'] ?? ''), 'NSFW') === 0;
}

/**
 * The pictures in the site's folder s/<n>/ (the "screenshots id" of the sheet):
 * [cover, [screenshots]] (0.jpg is the cover, then 1, 2, 3…), or null when
 * that folder has no pictures (yet).
 */
function src_folder_shots(string $n): ?array
{
    $files = [];
    foreach (glob(ROOT . '/s/' . $n . '/*') ?: [] as $f) {
        if (preg_match('/^(\d+)\.(jpe?g|png|webp|gif)$/i', basename($f), $m)) $files[(int)$m[1]] = '/s/' . $n . '/' . basename($f);
    }
    if (!$files) return null;
    ksort($files);
    $cover = $files[0] ?? array_shift($files);
    unset($files[0]);
    return [$cover, array_values($files)];
}

/** The picture folder of a game: the one its pictures are in, else its "screenshotsId", else '' */
function src_game_folder(array $g): string
{
    foreach (array_merge([(string)($g['thumbnail'] ?? '')], (array)($g['screenshots'] ?? [])) as $p) {
        if (preg_match('#^/?s/(\d+)/#', (string)$p, $m)) return $m[1];
    }
    return preg_match('/^\d+$/', (string)($g['screenshotsId'] ?? '')) ? (string)$g['screenshotsId'] : '';
}

/** A date cell (2024-05-31, 2024-05, 2024) or '' */
function src_date(string $v): ?string
{
    // also what's in the sheet already: 18.05.2015?, ‎14.‎07.‎2012 (with hidden marks), 2012-2014?, 1Q2019?
    $v = trim(preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}]/u', '', $v));
    $v = rtrim($v, '? ');
    if (src_blank($v)) return '';
    if (preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $v)) return $v;
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $v, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    if (preg_match('/^(\d{4})\s*-\s*\d{4}$/', $v, $m) || preg_match('/^[1-4]Q(\d{4})$/i', $v, $m)) return $m[1];
    return null;
}

/**
 * The downloads of a game from its rows: one per build with an archive id
 * (games.mare.by/<id>, with its mirrors), and for Flash builds also "Play".
 * Downloads that aren't from the archive (added on the site) stay, and so do
 * the button text and the order of the ones the site already had.
 */
function src_downloads(array $rows, $old): array
{
    $old = is_array($old) ? array_values($old) : [];
    $fromSheet = $meta = [];
    // builds of type Game / Game Source; a game without those (a mod, a DLC…) uses all its builds that work
    $types = array_map(fn($r) => mb_strtolower(src_val($r, 'type')), $rows);
    $useAll = !array_intersect($types, SRC_DOWNLOAD_TYPES);
    foreach ($rows as $i => $r) {
        $build = src_val($r, 'build');
        if (!preg_match('/^\d+$/', $build)) continue;
        if ($useAll ? in_array($types[$i], SRC_BROKEN_TYPES, true) : !in_array($types[$i], SRC_DOWNLOAD_TYPES, true)) continue;
        $plat = mb_strtolower(src_val($r, 'platform'));
        $label = SRC_PLATFORMS[$plat] ?? (src_blank($plat) ? 'Download' : src_site_case(src_val($r, 'platform'), []));
        $version = src_val($r, 'version');
        if (src_blank($version)) $version = '';
        $mare = src_val($r, 'mare');
        $url = preg_match('#^https?://#', $mare) ? $mare : 'https://games.mare.by/' . $build;
        $mirrors = [];
        foreach (['scrogne' => 'Scrogne', 'telegram' => 'telegram', 'autumn' => 'Autumn'] as $k => $name) {
            $m = src_val($r, $k);
            if (preg_match('#^https?://\S+$#', $m)) $mirrors[] = ['url' => $m, 'label' => $name];
        }
        $fromSheet[$url] = ['label' => $label, 'version' => $version, 'url' => $url, 'buttonText' => 'Download', 'mirrors' => $mirrors];
        $meta[$url] = src_row_meta($r);
        if ($plat === 'flash') {
            $play = 'https://flash.mare.by/g?id=' . $build;
            $fromSheet[$play] = ['label' => $label, 'version' => $version, 'url' => $play, 'buttonText' => 'Play', 'mirrors' => []];
            $meta[$play] = $meta[$url];
        }
    }
    $isArchive = fn(string $u) => (bool)preg_match('#^https?://(games\.mare\.by/\d+|flash\.mare\.by/g\?id=\d+)$#', $u);
    $out = [];
    foreach ($old as $d) {
        $u = (string)($d['url'] ?? '');
        if (isset($fromSheet[$u])) {
            // keep the site's own button text and mirror names
            $new = $fromSheet[$u];
            $new['buttonText'] = $d['buttonText'] ?? $new['buttonText'];
            $names = [];
            foreach ((array)($d['mirrors'] ?? []) as $m) $names[(string)($m['url'] ?? '')] = $m['label'] ?? '';
            foreach ($new['mirrors'] as &$m) if (($names[$m['url']] ?? '') !== '') $m['label'] = $names[$m['url']];
            unset($m);
            $out[] = $new + $d;
            unset($fromSheet[$u]);
        } elseif (!$isArchive($u)) {
            $out[] = $d; // added on the site
        }
    }
    foreach ($fromSheet as $d) $out[] = $d + ($meta[$d['url']] ?? []);
    return $out;
}

/**
 * The game with the values of its sheet rows. $edited: the column keys (SRC)
 * that were edited; $e: the first edited row. Returns [game, changed fields].
 * Throws with a message for the sheet when a value can't be used.
 */
function src_apply(array $g, array $rows, array $e, array $edited, array $vocab): array
{
    $before = $g;
    $on = fn(string $k) => in_array($k, $edited, true);
    if ($on('title')) {
        $t = mb_substr(src_val($e, 'title'), 0, 200);
        if ($t === '') throw new RuntimeException("the name can't be empty");
        $g['title'] = $t;
    }
    if ($on('status')) {
        $s = mb_strtolower(src_val($e, 'status'));
        if (!src_blank($s) && !isset(SRC_STATUS[$s])) throw new RuntimeException('status "' . $s . '" is unknown on the site (known: ' . implode(', ', array_keys(SRC_STATUS)) . ')');
    }
    if ($on('url')) {
        $u = mb_substr(src_val($e, 'url'), 0, 500);
        if (src_blank($u)) $u = '';
        elseif (!preg_match('#^https?://\S+$#i', $u)) throw new RuntimeException('"source link" should be a link that starts with https://');
        $g['url'] = $u;
    }
    if ($on('desc')) {
        $d = mb_substr(src_val($e, 'desc'), 0, 45000);
        if ($d === '~') $d = '';
        // two spaces in the sheet are a new line (a real one would make the row tall)
        $d = trim(preg_replace("/ {2,}/", "\n", str_replace("\r", '', $d)));
        $own = game_own_short_description($g); // a written short description stays
        $g['fullDescription'] = $d;
        $g['shortDescription'] = game_short_description($d, $own);
    }
    if ($on('release') && src_date(src_val($e, 'release')) === null) {
        throw new RuntimeException('"release date" should look like 2024-05-31, 2024-05 or 2024');
    }
    if ($on('characters')) {
        $l = array_map(fn($c) => src_site_case($c, $vocab['characters']), src_list(src_val($e, 'characters')));
        $g['characters'] = $l ?: ['Unknown'];
    }
    if ($on('tags') || $on('age')) {
        $tags = (array)($g['tags'] ?? []);
        $nsfw = null;
        foreach ($tags as $t) if (is_array($t) && src_is_nsfw_tag($t)) $nsfw = $t;
        if ($on('tags')) {
            $tags = [];
            foreach (src_list(src_val($e, 'tags')) as $l) {
                if (in_array(mb_strtolower($l), SRC_SKIP_TAGS, true) || strcasecmp($l, 'NSFW') === 0) continue;
                $tags[] = $vocab['tags'][mb_strtolower($l)] ?? ['label' => src_site_case($l, []), 'type' => 'Other'];
            }
        } else {
            $tags = array_values(array_filter($tags, fn($t) => !(is_array($t) && src_is_nsfw_tag($t))));
        }
        if ($on('age')) {
            // NSFW when one of its builds is NSFW; not when they're all SFW
            $ages = [];
            foreach ($rows as $r) { $a = mb_strtoupper(src_val($r, 'age')); if (!src_blank($a)) $ages[$a] = true; }
            if (isset($ages['NSFW'])) $nsfw = $nsfw ?? ['label' => 'NSFW', 'type' => 'warning'];
            elseif ($ages) $nsfw = null;
        }
        if ($nsfw) $tags[] = $nsfw;
        $g['tags'] = array_values($tags);
    }
    if ($on('shots')) {
        // the folder s/<screenshots id>/ on the site has the game's pictures
        $n = src_val($e, 'shots');
        if (!src_blank($n)) {
            if (!preg_match('/^\d+$/', $n)) throw new RuntimeException('"screenshots id" should be a number');
            $others = array_diff($vocab['shotUsers'][$n] ?? [], [(string)$g['id']]);
            if ($others) throw new RuntimeException('the pictures folder s/' . $n . ' belongs to game #' . implode(', #', $others) . ' on the site');
            $g['screenshotsId'] = $n;
            if ($pics = src_folder_shots($n)) [$g['thumbnail'], $g['screenshots']] = $pics;
        }
    }
    $g = src_aggregate($g, $rows, $vocab);
    $changed = [];
    foreach ($g as $k => $val) if (($before[$k] ?? null) !== $val) $changed[] = $k;
    return [$g, $changed];
}

/**
 * The automatic sheet -> site sync for a game the site has: only its builds.
 * Builds in "source" that the site doesn't have as a download yet are added
 * (not ones in the site's trash); builds whose row became "Build Broken",
 * "Cannot archive" or "Lost" (and that no other row still has as a download)
 * go off the site. Nothing else of the game changes: name, status, tags,
 * description and the rest are checked and chosen in Admin → Compare with the
 * sheet. Returns [game, changed fields].
 */
function src_sync_builds(array $g, array $rows, array $taken = [], bool $add = true): array
{
    // $taken: archive build id => id of the game on the site that has it (a build belongs to one game:
    // a build id in a row of another game means rows or ids got mixed up, so it isn't added)
    $clash = [];
    $before = $g;
    $fromSheet = src_downloads($rows, []);
    $sheetUrls = array_map(fn($d) => (string)$d['url'], $fromSheet);
    $have = array_map(fn($d) => (string)($d['url'] ?? ''), (array)($g['downloads'] ?? []));
    $trash = array_map(fn($r) => (string)($r['build'] ?? ''), (array)($g['removedBuilds'] ?? []));
    $idOf = fn(string $u) => preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', $u, $m) ? $m[1] : '';
    // the builds the sheet marks as gone
    $broken = [];
    foreach ($rows as $r) {
        $b = src_val($r, 'build');
        if (preg_match('/^\d+$/', $b) && in_array(mb_strtolower(src_val($r, 'type')), SRC_BROKEN_TYPES, true)) $broken[$b] = true;
    }
    $downloads = [];
    foreach ((array)($g['downloads'] ?? []) as $d) {
        $u = (string)($d['url'] ?? '');
        $id = $idOf($u);
        if ($id !== '' && isset($broken[$id]) && !in_array($u, $sheetUrls, true)) continue; // gone in the sheet
        $downloads[] = $d;
    }
    $plats = array_values((array)($g['platforms'] ?? []));
    foreach ($add ? $fromSheet : [] as $d) { // $add false: only take builds off (the broken ones)
        if (in_array((string)$d['url'], $have, true) || in_array($idOf((string)$d['url']), $trash, true)) continue;
        $bid = $idOf((string)$d['url']);
        if ($bid !== '' && isset($taken[$bid]) && (string)$taken[$bid] !== (string)$g['id']) { $clash[$bid] = $taken[$bid]; continue; }
        $downloads[] = $d;
        if ($d['label'] !== 'Download' && !in_array($d['label'], $plats, true)) $plats[] = $d['label'];
    }
    $g['downloads'] = $downloads ?: null;
    $g['platforms'] = $plats;
    $changed = [];
    foreach (['downloads', 'platforms'] as $k) if (($before[$k] ?? null) !== ($g[$k] ?? null)) $changed[] = $k;
    return [$g, $changed, $clash];
}

/** Archive build id => id of the game on the site that has it (in its downloads or its trash). */
function src_taken_builds(array $games): array
{
    $taken = [];
    foreach ($games as $g) {
        foreach ((array)($g['downloads'] ?? []) as $d) {
            if (preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m)) $taken[$m[1]] ??= $g['id'];
        }
        foreach ((array)($g['removedBuilds'] ?? []) as $r) if (preg_match('/^\d+$/', (string)($r['build'] ?? ''))) $taken[(string)$r['build']] ??= $g['id'];
    }
    return $taken;
}

/** An empty game */
function src_template(): array
{
    return ['id' => 0, 'title' => '', 'author' => [], 'thumbnail' => '', 'shortDescription' => '', 'fullDescription' => '', 'tags' => [],
        'characters' => ['Unknown'], 'playtime' => 'Unknown', 'status' => 'Released', 'engine' => 'Unknown', 'platforms' => [], 'url' => '',
        'releaseDate' => '', 'dateAdded' => '', 'downloads' => null, 'screenshots' => []];
}

/**
 * A new game from all its rows in "source" (the first row with a name gives
 * the single values). It starts hidden: a moderator checks it and unticks
 * "Hidden" in the admin to put it on the site.
 */
function src_new_game(int $id, array $rows, array $vocab): array
{
    $e = $rows[0];
    foreach ($rows as $r) if (src_val($r, 'title') !== '') { $e = $r; break; }
    // per column the first row that has something in it, so a sparse first row doesn't leave the game empty
    foreach (array_keys(SRC) as $k) {
        if (!src_blank(src_val($e, $k))) continue;
        foreach ($rows as $r) if (!src_blank(src_val($r, $k))) { $e[SRC[$k]] = $r[SRC[$k]]; break; }
    }
    $g = src_template();
    $g['id'] = $id;
    [$g] = src_apply($g, $rows, $e, array_keys(SRC), $vocab);
    if (($g['dateAdded'] ?? '') === '') $g['dateAdded'] = gmdate('Y-m-d');
    if (($g['thumbnail'] ?? '') === '') $g['thumbnail'] = game_placeholder($id); // no pictures (yet)
    $g['hidden'] = true;
    return $g;
}

/**
 * Adds every game of the "source" tab that isn't on the site yet. $all: the
 * script's export, [{id, rows: [{values}]}]. Games on the site without a
 * picture folder get the sheet's "screenshots id" (and its pictures, when that
 * folder has them). Returns [games, added ids, problems, games given a folder].
 */
function src_add_missing(array $games, array $all): array
{
    $have = [];
    foreach ($games as $i => $g) $have[(string)$g['id']] = $i;
    $vocab = src_vocab($games);
    $added = $problems = [];
    $linked = 0;
    foreach ($all as $game) {
        $id = trim((string)($game['id'] ?? ''));
        if (!preg_match('/^\d+$/', $id)) continue;
        $rows = [];
        foreach ((array)($game['rows'] ?? []) as $r) {
            $v = [];
            foreach ((array)($r['values'] ?? []) as $k => $x) $v[strtolower(trim((string)$k))] = is_scalar($x) ? (string)$x : '';
            $rows[] = $v;
        }
        if (isset($have[$id])) {
            // already on the site: only the picture folder, when it has none yet
            $g = $games[$have[$id]];
            if (($g['thumbnail'] ?? '') === '') { $g['thumbnail'] = game_placeholder($id); $games[$have[$id]] = $g; $linked++; }
            if (src_game_folder($g) !== '') continue;
            foreach ($rows as $r) {
                $n = src_val($r, 'shots');
                if (!preg_match('/^\d+$/', $n)) continue;
                if (array_diff($vocab['shotUsers'][$n] ?? [], [$id])) break; // another game's folder: leave it
                $g['screenshotsId'] = $n;
                $placeholder = ($g['thumbnail'] ?? '') === '' || str_starts_with((string)$g['thumbnail'], '/assets/gamarenopic');
                if (($pics = src_folder_shots($n)) && $placeholder && !($g['screenshots'] ?? [])) [$g['thumbnail'], $g['screenshots']] = $pics;
                $games[$have[$id]] = $g;
                $vocab['shotUsers'][$n] = [$id];
                $linked++;
                break;
            }
            continue;
        }
        if (!$rows || src_val($rows[0], 'title') === '' || src_deleted_game($rows)) continue;
        try {
            $g = src_new_game((int)$id, $rows, $vocab);
        } catch (Throwable $e) {
            // a value the site can't use (an unknown status…): add it without that value
            try {
                foreach ($rows as &$r) foreach (['status', 'release', 'url', 'shots'] as $k) $r[SRC[$k]] = '';
                unset($r);
                $g = src_new_game((int)$id, $rows, $vocab);
                $problems[] = '#' . $id . ': ' . $e->getMessage();
            } catch (Throwable $e2) {
                $problems[] = '#' . $id . ' not added: ' . $e2->getMessage();
                continue;
            }
        }
        $games[] = $g;
        $have[$id] = count($games) - 1;
        if (($n = (string)($g['screenshotsId'] ?? '')) !== '') $vocab['shotUsers'][$n] = [$id];
        $added[] = (int)$id;
    }
    return [$games, $added, $problems, $linked];
}

/** Site status of a sheet status, with its priority (lower wins) */
const SRC_STATUS_PRIO = ['released' => 0, 'discontinued' => 1, 'cancelled' => 1, 'beta' => 2, 'demo' => 3, 'storepage' => 4, 'concept' => 5];

/**
 * What the site takes from all builds of a game together (on every sync):
 *  - status: the best build status: released, then discontinued/cancelled, then
 *    beta, demo, storepage, concept;
 *  - date added: of the build added last;
 *  - release date: of the oldest released build, else of the oldest build;
 *  - engine: every engine it used, oldest first ("Unity, Godot");
 *  - playtime: the longest;
 *  - made by: everyone in any build;
 *  - downloads and platforms: from its builds with an archive build id.
 */
function src_aggregate(array $g, array $rows, array $vocab): array
{
    // the builds in the order they were added (rows without a date keep their place)
    $order = array_keys($rows);
    usort($order, function ($a, $b) use ($rows) {
        $da = src_date(src_val($rows[$a], 'added')) ?: '9999';
        $db = src_date(src_val($rows[$b], 'added')) ?: '9999';
        return [$da, $a] <=> [$db, $b];
    });
    $sorted = array_map(fn($i) => $rows[$i], $order);

    $best = null;
    foreach ($rows as $r) {
        $s = mb_strtolower(src_val($r, 'status'));
        if (isset(SRC_STATUS_PRIO[$s]) && ($best === null || SRC_STATUS_PRIO[$s] < SRC_STATUS_PRIO[$best])) $best = $s;
    }
    if ($best !== null) $g['status'] = SRC_STATUS[$best];

    $added = '';
    foreach ($rows as $r) { $d = src_date(src_val($r, 'added')); if ($d && strcmp($d, $added) > 0) $added = $d; }
    if ($added !== '') $g['dateAdded'] = $added;

    $oldest = fn(array $list) => array_reduce($list, function ($min, $r) {
        $d = src_date(src_val($r, 'release'));
        return $d && ($min === '' || strcmp($d, $min) < 0) ? $d : $min;
    }, '');
    $released = array_filter($rows, fn($r) => mb_strtolower(src_val($r, 'status')) === 'released');
    $release = ($released ? $oldest($released) : '') ?: $oldest($rows);
    if ($release !== '') $g['releaseDate'] = $release;

    $engines = [];
    foreach ($sorted as $r) {
        foreach (src_list(src_val($r, 'engine')) as $en) {
            $en = src_site_case($en, $vocab['engine']);
            if (!in_array(mb_strtolower($en), array_map('mb_strtolower', $engines), true)) $engines[] = $en;
        }
    }
    if ($engines) $g['engine'] = implode(', ', $engines);

    $times = defined('SUBMIT_PLAYTIMES') ? SUBMIT_PLAYTIMES : ['Unknown', '<5 min', '5m-30m', '30m-2h', '2h-4h', '4h-10h', '10h+'];
    $long = -1;
    foreach ($rows as $r) {
        $i = array_search(mb_strtolower(src_val($r, 'playtime')), array_map('mb_strtolower', $times), true);
        if ($i !== false && $i > $long) $long = $i;
    }
    if ($long > 0) $g['playtime'] = $times[$long];

    $authors = [];
    foreach ($sorted as $r) foreach (src_list(src_val($r, 'author')) as $a) {
        if (!in_array(mb_strtolower($a), array_map('mb_strtolower', $authors), true)) $authors[] = $a;
    }
    if ($authors) $g['author'] = $authors;

    $g['downloads'] = src_downloads($rows, $g['downloads'] ?? null) ?: null;
    $plats = [];
    foreach ((array)$g['downloads'] as $d) {
        if (!empty($d['hidden']) || $d['label'] === 'Download' || in_array($d['label'], $plats, true)) continue;
        $plats[] = $d['label'];
    }
    $g['platforms'] = $plats;
    return $g;
}

/* ---------- site -> sheet ---------- */

/** A list field of a game as the sheet writes it */
function src_sheet_list(array $l): array
{
    return array_values(array_filter(array_map(fn($x) => trim((string)$x), $l), fn($x) => $x !== ''));
}

function src_sheet_tags(array $g): array
{
    $out = [];
    foreach ((array)($g['tags'] ?? []) as $t) {
        if (!is_array($t) || src_is_nsfw_tag($t) || ($t['label'] ?? '') === '') continue;
        $out[] = (string)$t['label'];
    }
    return $out;
}

function src_sheet_chars(array $g): array
{
    return array_map(fn($c) => strcasecmp($c, 'Unknown') === 0 ? '?' : $c, src_sheet_list((array)($g['characters'] ?? [])));
}

function src_has_nsfw(array $g): bool
{
    foreach ((array)($g['tags'] ?? []) as $t) if (is_array($t) && src_is_nsfw_tag($t)) return true;
    return false;
}

/** The values for a new row in the sheet */
function src_new_row(array $g): array
{
    $unk = fn($v) => ($v === '' || strcasecmp($v, 'Unknown') === 0) ? '?' : $v;
    return [
        SRC['title'] => (string)$g['title'],
        SRC['status'] => SRC_STATUS_NEW[$g['status'] ?? ''] ?? '?',
        SRC['engine'] => $unk(trim((string)(array_slice(array_map('trim', explode(',', (string)($g['engine'] ?? ''))), -1)[0] ?? ''))),
        SRC['url'] => ($g['url'] ?? '') !== '' ? (string)$g['url'] : '?',
        SRC['age'] => src_has_nsfw($g) ? 'NSFW' : 'SFW',
        SRC['desc'] => str_replace("\n", '  ', str_replace("\r", '', (string)($g['fullDescription'] ?? '') ?: (string)($g['shortDescription'] ?? ''))),
        SRC['tags'] => implode(', ', src_sheet_tags($g)),
        SRC['author'] => implode(', ', src_sheet_list((array)($g['author'] ?? []))),
        SRC['release'] => ($g['releaseDate'] ?? '') !== '' ? (string)$g['releaseDate'] : '?',
        SRC['type'] => 'Game',
        SRC['characters'] => implode(', ', src_sheet_chars($g)),
        SRC['playtime'] => $unk((string)($g['playtime'] ?? '')),
        SRC['added'] => (string)($g['dateAdded'] ?? '') ?: gmdate('Y-m-d'),
        SRC['shots'] => src_game_folder($g) !== '' ? src_game_folder($g) : '?',
    ];
}

/** Download label on the site -> platform in the sheet */
function src_sheet_platform(string $label): string
{
    $map = ['windows' => 'windows', 'linux' => 'linux', 'osx' => 'OSX', 'mac' => 'OSX', 'macos' => 'OSX', 'android' => 'android', 'web' => 'web', 'flash' => 'flash',
        'source code' => 'Source Code', 'vr' => 'vr', 'ios' => 'ios', 'windows x32' => 'windows_x32', 'windows_x32' => 'windows_x32',
        'ps4' => 'ps4', 'xbox one' => 'xboxone', 'xboxone' => 'xboxone', 'switch' => 'switch', 'snes' => 'SNES', 'nintendo ds' => 'Nintendo DS',
        'gba' => 'GBA', 'nintendo 64' => 'Nintendo x64', 'nintendo x64' => 'Nintendo x64', 'game boy' => 'Game Boy', 'roblox' => 'roblox'];
    return $map[mb_strtolower(trim($label))] ?? ($label !== '' ? $label : '?');
}

/**
 * The downloads that aren't archive builds (a link to itch.io, a file somewhere else…), as
 * versions for the sheet too: url => [version, platform, link]. Not hidden ones, the game's
 * own page, or "author site" links.
 */
function src_links(array $g): array
{
    $out = [];
    foreach (array_values((array)($g['downloads'] ?? [])) as $pos => $d) {
        $u = trim((string)($d['url'] ?? ''));
        if (!is_array($d) || $u === '' || !empty($d['hidden'])) continue;
        if (preg_match('#^https?://(?:games\.mare\.by/|flash\.mare\.by/g\?id=)\d+$#', $u)) continue; // an archive build (src_builds())
        if (($d['type'] ?? '') === 'source' || ($d['buttonText'] ?? '') === 'Author Site') continue;
        // a version is known by its link: the same link twice counts once (the first one)
        if (isset($out[$u])) continue;
        $meta = src_version_meta($d);
        unset($meta['x']['source link']); // a download elsewhere: its link is the row's "source link"
        if (empty($meta['x'])) unset($meta['x']);
        $out[$u] = ['version' => (string)($d['version'] ?? ''), 'platform' => src_sheet_platform((string)($d['label'] ?? '')), 'link' => $u, 'pos' => $pos] + $meta;
    }
    return $out;
}

/**
 * All versions of a game for the sheet (archive builds and links elsewhere), the oldest version
 * first; the first one gets fill_empty: it goes into the game's own row when that has no version yet.
 */
function src_version_entries(array $g): array
{
    $out = [];
    foreach (src_builds($g) as $bid => $b) $out[] = ['build' => (string)$bid, 'old_build' => null] + $b;
    foreach (src_links($g) as $l) $out[] = ['build' => '', 'link' => $l['link']] + array_diff_key($l, ['link' => 1, 'pos' => 1]);
    usort($out, fn($a, $b) => version_compare(preg_replace('/[^0-9.]/', '', (string)$a['version']) ?: '0', preg_replace('/[^0-9.]/', '', (string)$b['version']) ?: '0')
        ?: strnatcasecmp((string)$a['version'], (string)$b['version']));
    if ($out) $out[0]['fill_empty'] = true;
    return $out;
}

/**
 * A download's own details for the sheet (only the filled ones): status, release (date),
 * age (restriction), author (creator(s) \ publisher, with commas).
 */
function src_version_meta(array $d): array
{
    $out = [];
    if (($s = (string)($d['status'] ?? '')) !== '') $out['status'] = $s;
    if (($r = (string)($d['released'] ?? '')) !== '') $out['release'] = $r;
    if (($a = (string)($d['age'] ?? '')) !== '') $out['age'] = $a;
    if ($au = array_values(array_filter(array_map('strval', (array)($d['author'] ?? []))))) $out['author'] = implode(', ', src_sheet_list($au));
    // the ★ of the site (the recommended version of its platform): "yes" or empty in the column "recommended".
    // Always sent (also empty), so a ★ taken away empties the cell; only the site decides it.
    $out['recommended'] = !empty($d['recommended']) ? 'yes' : '';
    // the rest of what the sheet has about it (inc/version_fields.php): column => value
    $x = [];
    foreach (version_sheet_clean((array)($d['sheet'] ?? [])) as $k => $v) $x[VERSION_SHEET_FIELDS[$k][0]] = $v;
    if ($x) { ksort($x); $out['x'] = $x; }
    return $out;
}

/** The other way: a sheet row's status, release date, age restriction and creators as a download's details */
function src_row_meta(array $r): array
{
    $out = [];
    $s = mb_strtolower(src_val($r, 'status'));
    if (!src_blank($s)) $out['status'] = isset(VERSION_STATUSES[$s]) ? $s : str_replace(' ', '', $s);
    if (!isset(VERSION_STATUSES[$out['status'] ?? ''])) unset($out['status']);
    if ($d = src_date(src_val($r, 'release'))) $out['released'] = $d;
    $a = src_val($r, 'age');
    if (!src_blank($a)) $out['age'] = mb_strtoupper(trim($a)) === trim($a) || in_array(mb_strtoupper(trim($a)), VERSION_AGES, true) ? mb_strtoupper(trim($a)) : trim($a);
    if ($au = src_list(src_val($r, 'author'))) $out['author'] = $au;
    $sx = [];
    foreach (VERSION_SHEET_FIELDS as $k => [$col]) if (!in_array($k, VERSION_SHEET_AUTO, true)) $sx[$k] = (string)($r[$col] ?? ''); // the screenshots id comes from the game
    if ($sx = version_sheet_clean($sx)) $out['sheet'] = $sx;
    return $out;
}

/** The archive builds among a game's downloads: build id => [version, platform, telegram] */
function src_builds(array $g): array
{
    $out = [];
    foreach ((array)($g['downloads'] ?? []) as $d) {
        if (!is_array($d) || !preg_match('#^https?://(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m)) continue;
        $tg = '';
        foreach ((array)($d['mirrors'] ?? []) as $mi) if (str_contains((string)($mi['url'] ?? ''), 't.me/')) $tg = (string)$mi['url'];
        $b = $out[$m[1]] ?? ['version' => (string)($d['version'] ?? ''), 'platform' => src_sheet_platform((string)($d['label'] ?? '')), 'telegram' => '', 'md5' => ''];
        if ($tg !== '') $b['telegram'] = $tg;
        if (!empty($d['md5'])) $b['md5'] = strtoupper((string)$d['md5']);
        $b += src_version_meta($d); // a Play and a Download of one build: the first one's details
        if (!empty($d['recommended'])) $b['recommended'] = 'yes'; // ★ on either of them
        $out[$m[1]] = $b;
    }
    return $out;
}

/**
 * Builds added or changed on the site, for the sheet: [{build, old_build, version, platform, telegram}].
 * A build whose id was changed (same version and platform, old id gone) keeps its row (old_build).
 */
function src_build_changes(array $old, array $new): array
{
    $out = [];
    $gone = array_diff_key($old, $new);
    foreach ($new as $id => $b) {
        $id = (string)$id;
        if (isset($old[$id])) {
            if ($old[$id] != $b) $out[] = ['build' => $id, 'old_build' => null] + $b;
            continue;
        }
        $was = null;
        foreach ($gone as $gid => $ob) {
            if (mb_strtolower($ob['version']) === mb_strtolower($b['version']) && $ob['platform'] === $b['platform']) { $was = (string)$gid; unset($gone[$gid]); break; }
        }
        $out[] = ['build' => $id, 'old_build' => $was] + $b;
    }
    return $out;
}

/**
 * What changed in games.json, for the sheet:
 * ['changes' => [{id, title (as the sheet has it now), set: {column: change}}], 'adds' => [{id, values}]]
 * A change is {mode: "replace", old, new} (write where the cell still holds the
 * old value or is empty), {mode: "status", old, new, value} (same, by status
 * group), or {mode: "list", add: [...], remove: [...]} (a comma list).
 */
/** A name for matching site and sheet: lower case, without punctuation, single spaces ("Home: Equestria" = "home equestria") */
function src_name_key(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = preg_replace('/[\[\](){}:;,.!?\'"“”‘’\-–—_&+\/\\|#~*]+/u', ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/**
 * Is $name (from the sheet) this game's name? The same name also written with other punctuation
 * or case, or the name linked to it in the admin (Google Sheet tool → Fix problems: "sheetName").
 */
function src_same_name(array $g, string $name): bool
{
    $k = src_name_key($name);
    if ($k === '') return false;
    return $k === src_name_key((string)($g['title'] ?? '')) || ($g['sheetName'] ?? '') !== '' && $k === src_name_key((string)$g['sheetName']);
}

/** The name the sheet has for this game (the linked one, else its title) */
function src_sheet_name(array $g): string
{
    return (string)(($g['sheetName'] ?? '') !== '' ? $g['sheetName'] : ($g['title'] ?? ''));
}

function source_changes(array $before, array $after, bool $full = true): array
{
    // $full = false (the automatic sync on every save): only new games and the builds (a new
    // build, one moved to the trash or back, one deleted for good, one taken off): the game's
    // info stays as the sheet has it (that's checked and chosen in Admin → Google Sheet tool)
    $old = [];
    foreach ($before as $g) if (isset($g['id'])) $old[(string)$g['id']] = $g;
    $changes = $adds = [];
    foreach ($after as $g) {
        if (!isset($g['id'])) continue;
        $id = (string)$g['id'];
        if (!isset($old[$id])) {
            // a new game: its row, and its versions (the first in that row, the others in rows below it)
            $adds[] = ['id' => $id, 'values' => src_new_row($g), 'builds' => src_version_entries($g)];
            continue;
        }
        $o = $old[$id];
        $set = [];
        $text = function (string $col, string $a, string $b) use (&$set) {
            if ($a !== $b) $set[$col] = ['mode' => 'replace', 'old' => $a, 'new' => $b];
        };
        $list = function (string $col, array $a, array $b) use (&$set) {
            $low = fn($l) => array_map('mb_strtolower', $l);
            $add = array_values(array_filter($b, fn($x) => !in_array(mb_strtolower($x), $low($a), true)));
            $rem = array_values(array_filter($a, fn($x) => !in_array(mb_strtolower($x), $low($b), true)));
            if ($add || $rem) $set[$col] = ['mode' => 'list', 'add' => $add, 'remove' => $rem];
        };
        $unk = fn($v) => strcasecmp((string)$v, 'Unknown') === 0 ? '?' : (string)$v;
        if ($full) {
        $text(SRC['title'], (string)$o['title'], (string)$g['title']);
        // the site's status, engine, release date and playtime come from all builds together
        // (src_aggregate()): a change made on the site only fills builds that have none
        $fill = function (string $col, string $a, string $b) use (&$set) {
            if ($a !== $b && $b !== '' && $b !== '?') $set[$col] = ['mode' => 'fill', 'new' => $b];
        };
        if (($o['status'] ?? '') !== ($g['status'] ?? '')) $fill(SRC['status'], (string)($o['status'] ?? ''), SRC_STATUS_NEW[$g['status']] ?? '');
        $lastEngine = fn($x) => $unk(trim((string)(array_slice(array_map('trim', explode(',', (string)($x['engine'] ?? ''))), -1)[0] ?? '')));
        $fill(SRC['engine'], $lastEngine($o), $lastEngine($g));
        // "source link" is per build too (an older version can have another link): the site doesn't change it there
        // a new line is two spaces in the sheet
        $sheetText = fn($d) => str_replace("\n", '  ', str_replace("\r", '', (string)$d));
        // the description is per build too: the site's only goes into rows that have none
        $fill(SRC['desc'], $sheetText($o['fullDescription'] ?? ''), $sheetText($g['fullDescription'] ?? ''));
        $fill(SRC['release'], (string)($o['releaseDate'] ?? ''), (string)($g['releaseDate'] ?? ''));
        $fill(SRC['playtime'], $unk($o['playtime'] ?? ''), $unk($g['playtime'] ?? ''));
        if (src_has_nsfw($o) !== src_has_nsfw($g)) {
            $set[SRC['age']] = ['mode' => 'replace', 'old' => src_has_nsfw($o) ? 'NSFW' : 'SFW', 'new' => src_has_nsfw($g) ? 'NSFW' : 'SFW'];
        }
        $list(SRC['tags'], src_sheet_tags($o), src_sheet_tags($g));
        // "made by" is per build in the sheet (someone may have joined later): the site doesn't change it there

        $list(SRC['characters'], src_sheet_chars($o), src_sheet_chars($g));
        if (($f = src_game_folder($g)) !== '' && $f !== src_game_folder($o)) {
            $set[SRC['shots']] = ['mode' => 'replace', 'old' => src_game_folder($o), 'new' => $f];
        }
        }
        $oldB = src_builds($o);
        $newB = src_builds($g);
        $b = src_build_changes($oldB, $newB);
        // also automatic: a build whose details changed on the site (version, platform…): its own row is updated
        $moved = array_map('strval', array_filter(array_column($b, 'old_build')));
        // builds removed in the admin (to the trash): their row's type is "Build Broken";
        // put back: "Game" again; forgotten (deleted for good, never downloaded): their row goes
        $removedIds = fn($x) => array_map(fn($r) => (string)($r['build'] ?? ''), (array)($x['removedBuilds'] ?? []));
        $remO = $removedIds($o);
        $remG = $removedIds($g);
        foreach (array_diff($remG, $remO) as $rid) $b[] = ['build' => $rid, 'type' => SRC_REMOVED_TYPE, 'only' => true];
        foreach (array_diff($remO, $remG) as $rid) $b[] = isset($newB[$rid]) ? ['build' => $rid, 'type' => 'Game', 'only' => true] : ['build' => $rid, 'remove' => true];
        // a download row taken out of the game (not "Remove build", not given another build id): its row goes too
        foreach (array_keys($oldB) as $bid) {
            $bid = (string)$bid;
            if (!isset($newB[$bid]) && !in_array($bid, $moved, true) && !in_array($bid, $remG, true) && !in_array($bid, $remO, true)) $b[] = ['build' => $bid, 'remove' => true];
        }
        // downloads without an archive build (a link elsewhere): a row too, with the link in "source link".
        // A changed version or platform: that row is updated; a changed link in the same place of the
        // list: that row gets the new link (old_link); a new download: always a new row.
        $oldL = src_links($o);
        $newL = src_links($g);
        $plain = fn(array $l) => array_diff_key($l, ['link' => 1, 'pos' => 1]); // version, platform and its details
        $removed = array_diff_key($oldL, $newL);
        foreach ($newL as $k => $l) {
            $k = (string)$k;
            if (isset($oldL[$k])) {
                if ($plain($oldL[$k]) != $plain($l)) $b[] = ['build' => '', 'link' => $l['link'], 'old_version' => $oldL[$k]['version'], 'edit' => true] + $plain($l);
                continue;
            }
            $was = null;
            foreach ($removed as $ok => $ol) {
                if ($ol['pos'] === $l['pos']) { $was = $ol; unset($removed[$ok]); break; }
            }
            $b[] = $was !== null ? ['build' => '', 'link' => $l['link'], 'old_link' => $was['link'], 'old_version' => $was['version'], 'edit' => true] + $plain($l)
                : ['build' => '', 'link' => $l['link']] + $plain($l);
        }
        foreach ($removed as $l) $b[] = ['build' => '', 'link' => $l['link'], 'old_version' => $l['version'], 'remove' => true];
        if ($b) $set['_builds'] = ['mode' => 'builds', 'builds' => $b];
        // 'add': for a game that never reached the sheet (a draft of a submission, or a send that failed):
        // then the script adds it as a new game instead (with all its versions)
        if ($set) $changes[] = ['id' => $id, 'title' => src_sheet_name($o), 'set' => $set,
            'add' => ['id' => $id, 'values' => src_new_row($g), 'builds' => src_version_entries($g)]];
    }
    // games deleted on the site: their rows stay in the sheet (the ids would move), marked "Deleted from site"
    $now = [];
    foreach ($after as $g) if (isset($g['id'])) $now[(string)$g['id']] = true;
    $deletes = [];
    foreach ($old as $id => $o) if (!isset($now[$id])) $deletes[] = ['id' => (string)$id, 'title' => src_sheet_name($o)];
    return ['changes' => $changes, 'adds' => $adds, 'deletes' => $deletes];
}

/**
 * Fills what the site doesn't have yet from the game's rows in "source", without changing anything
 * the site already has: the game's own empty fields (makers, descriptions, tags, characters, engine,
 * playtime, release date, link) and, per version (matched by archive build id or by "source link"),
 * its empty status, release date, age, makers and the sheet's other fields (inc/version_fields.php).
 * Only for the same game (the name has to match). Returns [game, list of what was filled].
 */
function src_fill_empty(array $g, array $rows, array $vocab): array
{
    $filled = [];
    if (!$rows || src_deleted_game($rows)) return [$g, $filled];
    $same = false;
    foreach ($rows as $r) if (src_same_name($g, src_val($r, 'title'))) $same = true;
    if (!$same) return [$g, $filled];

    // the game: what the sheet would make of it (without its picture folder: pictures aren't filled in,
    // and a folder that another game uses would stop it)
    $plain = array_map(function ($r) { $r[SRC['shots']] = ''; return $r; }, $rows);
    try {
        $sg = src_new_game((int)$g['id'], $plain, $vocab);
    } catch (Throwable $e) {
        $sg = null; // a value the site can't use: the game's own fields stay as they are, the versions still get theirs
    }
    $emptyText = fn($v) => trim((string)$v) === '' || in_array(mb_strtolower(trim((string)$v)), ['unknown', '?', 'n/a'], true);
    $emptyList = fn($v) => !array_filter((array)$v, fn($x) => !$emptyText(is_array($x) ? ($x['label'] ?? '') : $x));
    // the game's link: not one of its own downloads' links (a version's "source link"), or that download
    // would show as the author site
    $dlUrls = array_map(fn($d) => (string)($d['url'] ?? ''), array_filter((array)($g['downloads'] ?? []), 'is_array'));
    if ($sg) foreach (['fullDescription', 'shortDescription', 'engine', 'playtime', 'releaseDate', 'url'] as $k) {
        if ($k === 'url' && in_array((string)($sg['url'] ?? ''), $dlUrls, true)) continue;
        if ($emptyText($g[$k] ?? '') && !$emptyText($sg[$k] ?? '')) { $g[$k] = $sg[$k]; $filled[] = $k; }
    }
    if ($sg) foreach (['author', 'tags', 'characters'] as $k) {
        if ($emptyList($g[$k] ?? []) && !$emptyList($sg[$k] ?? [])) { $g[$k] = $sg[$k]; $filled[] = $k; }
    }

    // the versions
    $byBuild = $byLink = [];
    foreach ($rows as $r) {
        $b = src_val($r, 'build');
        if (preg_match('/^\d+$/', $b)) $byBuild[$b] ??= $r;
        elseif (preg_match('#^https?://#', $u = src_val($r, 'url'))) $byLink[$u] ??= $r;
    }
    foreach ((array)($g['downloads'] ?? []) as $i => $d) {
        $isBuild = preg_match('#^https?://(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m);
        $r = $isBuild ? ($byBuild[$m[1]] ?? null) : ($byLink[(string)($d['url'] ?? '')] ?? null);
        if ($r === null) continue;
        $meta = src_row_meta($r);
        if (!$isBuild) unset($meta['sheet']['sourceLink']); // a link elsewhere: its link is the source link
        $before = $d;
        foreach (['status', 'released', 'age'] as $k) if (($d[$k] ?? '') === '' && ($meta[$k] ?? '') !== '') $d[$k] = $meta[$k];
        if (!array_filter((array)($d['author'] ?? [])) && !empty($meta['author'])) $d['author'] = $meta['author'];
        foreach ((array)($meta['sheet'] ?? []) as $k => $v) {
            if (($d['sheet'][$k] ?? '') === '') { $d['sheet'] = (array)($d['sheet'] ?? []); $d['sheet'][$k] = $v; }
        }
        if (isset($d['sheet'])) $d['sheet'] = version_sheet_clean($d['sheet']);
        if ($d != $before) {
            $g['downloads'][$i] = $d;
            $filled[] = 'version ' . (trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? '')) ?: ($isBuild ? 'build ' . $m[1] : 'download'));
        }
    }
    return [$g, array_values(array_unique($filled))];
}
