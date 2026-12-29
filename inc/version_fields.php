<?php
/**
 * Everything the Google Sheet ("source") has about one version (a row there), kept with that
 * download on the site too, in $download['sheet'][<key>] (text). Status, release date, age
 * restriction and creators of a version are $download['status'|'released'|'age'|'author'] (bootstrap.php).
 * Edited in the game editor (admin/games.php), the submit form (submit.php) and shown on the game page.
 * Sheet <-> site: inc/sheet_source.php (src_version_meta / src_row_meta) and the script's versionMeta_().
 */

declare(strict_types=1);

/** key => [column in "source" (lowercase), label, kind: text|url|date|textarea] */
const VERSION_SHEET_FIELDS = [
    'buildType'    => ['type', 'Type', 'text'],
    'sourceLink'   => ['source link', 'Source link', 'url'],
    'distPlatform' => ['distributing platform', 'Distributing platform', 'text'],
    'distributing' => ['distributing', 'Distributing', 'text'],
    'engine'       => ['engine', 'Engine', 'text'],
    'playtime'     => ['playtime', 'Playtime', 'text'],
    'tags'         => ['common tags', 'Tags', 'text'],
    'characters'   => ['characters', 'Characters', 'text'],
    'languages'    => ['languages', 'Languages', 'text'],
    'jam'          => ['developed for jam', 'Developed for jam', 'text'],
    'shotsLink'    => ['screenshots', 'Screenshots (link)', 'url'],
    'shotsId'      => ['screenshots id', 'Screenshots id', 'text'],
    'added'        => ['added to the sheet', 'Added to the sheet', 'date'],
    'pitch'        => ['short description or pitch', 'Short description', 'textarea'],
    'info'         => ['additional information', 'Additional information', 'textarea'],
];

/** A date as the site keeps it: 2024-05-31 (also from 31.05.2024 as the sheet shows it), else the text as it is */
function version_date(string $v): string
{
    $v = trim($v);
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $v, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    // a date cell of the sheet as the script sends it: 2026-12-25T00:00:00.000Z
    if (preg_match('/^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $v, $m)) return $m[1];
    return $v;
}

/** Only known keys, trimmed and not too long; empty, "?" and "~" left out */
function version_sheet_clean(array $in): array
{
    $out = [];
    foreach (VERSION_SHEET_FIELDS as $k => [, , $kind]) {
        $v = trim(str_replace("\r", '', (string)($in[$k] ?? '')));
        if ($v === '' || $v === '?' || $v === '~') continue;
        if ($kind !== 'textarea') $v = preg_replace('/\s+/', ' ', $v);
        if ($kind === 'date') $v = version_date($v);
        if (in_array($k, VERSION_SHEET_MULTI, true)) { // "a, b," (a comma left by the suggestions): no empty items
            $v = implode(', ', array_values(array_unique(array_filter(array_map('trim', explode(',', $v)), fn($x) => $x !== ''))));
            if ($v === '') continue;
        }
        $out[$k] = mb_substr($v, 0, $kind === 'textarea' ? 3000 : 500);
    }
    return $out;
}

/** A download's architecture ($download['arch']): 32-bit or 64-bit, set per download (none: not said) */
const DOWNLOAD_ARCHES = ['32' => '32-bit', '64' => '64-bit'];

/* ---------------------------------------------------------------------------
   The game's info and its versions' info fill each other's gaps:
   When a game is saved (game_sync_versions):
   - a game without, say, an engine gets it from its versions (game_fill_from_versions), and every
     platform and tag its downloads have goes in its platforms and tags;
   - then each version without one gets the game's (versions_fill_from_game), saved in the version.
   The game page also shows the game's info for a version that still has none (version_with_game).
   --------------------------------------------------------------------------- */
/** version field (sheet.<key> = $d['sheet'][key]) => game field */
const VERSION_GAME_FIELDS = [
    'author' => 'author', 'released' => 'releaseDate', 'sheet.engine' => 'engine', 'sheet.playtime' => 'playtime',
    'sheet.characters' => 'characters', 'sheet.tags' => 'tags', 'sheet.pitch' => 'shortDescription',
];

/** A game's field as text ('' when not known: empty, Unknown, N/A) */
function game_field_text(array $g, string $f): string
{
    $v = $g[$f] ?? '';
    if ($f === 'tags') $v = array_values(array_filter(array_map(fn($t) => is_array($t) ? (string)($t['label'] ?? '') : (string)$t, (array)$v)));
    if (is_array($v)) $v = implode(', ', array_filter(array_map('strval', $v), fn($x) => !in_array(mb_strtolower(trim($x)), ['', 'unknown', 'anonymous'], true)));
    $v = trim((string)$v);
    return in_array(mb_strtolower($v), ['unknown', 'n/a', '?', '~'], true) ? '' : $v;
}

/** A version's field as text (author: comma between) */
function version_field_text(array $d, string $vf): string
{
    $v = str_starts_with($vf, 'sheet.') ? ($d['sheet'][substr($vf, 6)] ?? '') : ($d[$vf] ?? '');
    return trim(is_array($v) ? implode(', ', array_map('strval', $v)) : (string)$v);
}

/** The version with the game's info where it has none of its own (for showing it, not for saving) */
function version_with_game(array $d, array $g): array
{
    foreach (VERSION_GAME_FIELDS as $vf => $gf) {
        if (version_field_text($d, $vf) !== '' || ($val = game_field_text($g, $gf)) === '') continue;
        if ($vf === 'author') $d['author'] = array_values(array_filter(array_map('trim', explode(',', $val))));
        elseif (str_starts_with($vf, 'sheet.')) $d['sheet'][substr($vf, 6)] = $val;
        else $d[$vf] = $val;
    }
    return $d;
}

/** The game's info, as hints for the version boxes in the editor: version field => text */
function version_game_hints(array $g): array
{
    $out = [];
    foreach (VERSION_GAME_FIELDS as $vf => $gf) if (($t = game_field_text($g, $gf)) !== '') $out[$vf] = $t;
    return $out;
}

/**
 * What the game is missing, from its versions (the newest first; the release date: the earliest one).
 * Tags stay as they are (the site's tags have kinds the versions don't have).
 */
function game_fill_from_versions(array $g): array
{
    $downloads = array_values(array_filter((array)($g['downloads'] ?? []), 'is_array'));
    if (!$downloads) return $g;
    $newest = array_reverse($downloads);
    $first = function (string $vf) use ($newest): string {
        foreach ($newest as $d) if (($t = version_field_text($d, $vf)) !== '') return $t;
        return '';
    };
    foreach (VERSION_GAME_FIELDS as $vf => $gf) {
        if ($gf === 'tags' || game_field_text($g, $gf) !== '') continue;
        if ($gf === 'releaseDate') {
            $dates = array_filter(array_map(fn($d) => version_field_text($d, 'released'), $downloads));
            if ($dates) { sort($dates); $g['releaseDate'] = reset($dates); }
            continue;
        }
        if (($t = $first($vf)) === '') continue;
        if (in_array($gf, ['author', 'characters'], true)) $g[$gf] = array_values(array_unique(array_filter(array_map('trim', explode(',', $t)))));
        else $g[$gf] = $t;
    }
    return $g;
}

/** Every empty field of each download gets the game's (saved in the download); the author site link is left out */
function versions_fill_from_game(array $g): array
{
    if (empty($g['downloads']) || !is_array($g['downloads'])) return $g;
    foreach ($g['downloads'] as $i => $d) {
        if (!is_array($d) || ($d['type'] ?? '') === 'source') continue;
        $g['downloads'][$i] = version_with_game($d, $g);
    }
    return $g;
}

/** Every platform the game's downloads are for (their label) is in the game's platforms too */
function game_platforms_from_versions(array $g): array
{
    $plats = array_values((array)($g['platforms'] ?? []));
    $have = array_map('mb_strtolower', $plats);
    foreach ((array)($g['downloads'] ?? []) as $d) {
        if (!is_array($d) || !empty($d['hidden']) || ($d['type'] ?? '') === 'source') continue;
        $l = trim((string)($d['label'] ?? ''));
        if ($l === '' || in_array(mb_strtolower($l), ['download', 'website', 'web site'], true) || in_array(mb_strtolower($l), $have, true)) continue;
        $plats[] = $l;
        $have[] = mb_strtolower($l);
    }
    $g['platforms'] = $plats;
    return $g;
}

/**
 * Every tag its downloads have (their sheet "common tags") is in the game's tags too. A tag the site knows
 * gets the kind it has on other games (Genre, warning…), a new one is "Other".
 */
function game_tags_from_versions(array $g): array
{
    static $kinds = null;
    if ($kinds === null) {
        $kinds = [];
        foreach (all_games() as $og) foreach ((array)($og['tags'] ?? []) as $t) {
            if (is_array($t) && ($l = trim((string)($t['label'] ?? ''))) !== '') $kinds[mb_strtolower($l)] ??= ['label' => $l, 'type' => (string)($t['type'] ?? 'Other')];
        }
    }
    $tags = array_values((array)($g['tags'] ?? []));
    $have = [];
    foreach ($tags as $t) if (is_array($t)) $have[mb_strtolower(trim((string)($t['label'] ?? '')))] = true;
    foreach ((array)($g['downloads'] ?? []) as $d) {
        if (!is_array($d) || !empty($d['hidden']) || ($d['type'] ?? '') === 'source') continue;
        foreach (explode(',', (string)($d['sheet']['tags'] ?? '')) as $l) {
            $l = trim($l);
            $low = mb_strtolower($l);
            if ($l === '' || in_array($low, ['?', '~', 'oc only', 'unknown'], true) || mb_strlen($l) > 60 || isset($have[$low])) continue;
            $tags[] = $kinds[$low] ?? ['label' => $l, 'type' => 'Other'];
            $have[$low] = true;
        }
    }
    $g['tags'] = $tags;
    return $g;
}

/** A game as it is saved: its info and its versions' info complete each other, its platforms and tags follow its downloads */
function game_sync_versions(array $g): array
{
    return versions_fill_from_game(game_tags_from_versions(game_platforms_from_versions(game_fill_from_versions($g))));
}

/** How a game's versions are listed per platform: game "versionOrder" ('' = newest first) */
const VERSION_ORDERS = ['' => 'Newest first', 'downloads' => 'Most downloads first', 'manual' => 'As ordered in the editor (top first)'];

/** The name of a version in the version list: its version, else "Build <id>", else "Download" */
function download_version_name(array $d): string
{
    $v = trim((string)($d['version'] ?? ''));
    if ($v !== '') return $v;
    return preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m) ? 'Build ' . $m[1] : 'Download';
}

/**
 * The versions of one platform's downloads ($list in the game's order), in the order the game wants:
 * [['name', 'rows', 'count' (archive downloads or null), 'recommended', 'tag' (" (newest)"…)]].
 * A recommended version always comes first. Rows of one version (Play + Download) stay together.
 */
function download_versions(array $list, string $order = '', ?array $counts = null): array
{
    $versions = [];
    foreach ($order === 'manual' ? $list : array_reverse($list) as $d) {
        $k = mb_strtolower(download_version_name($d));
        $versions[$k] ??= ['name' => download_version_name($d), 'rows' => [], 'recommended' => false];
        if ($order === 'manual') $versions[$k]['rows'][] = $d; else array_unshift($versions[$k]['rows'], $d);
        if (!empty($d['recommended'])) $versions[$k]['recommended'] = true;
    }
    $versions = array_values($versions);
    // $counts: downloads per build key (build_download_counts()); without: the archive's
    foreach ($versions as $i => &$v) { $v['count'] = $counts !== null ? rows_download_count($v['rows'], $counts) : (function_exists('archive_downloads') ? archive_downloads($v['rows']) : null); $v['i'] = $i; }
    unset($v);
    usort($versions, function ($a, $b) use ($order) {
        if ($a['recommended'] !== $b['recommended']) return $a['recommended'] ? -1 : 1;
        if ($order === 'downloads' && ($a['count'] ?? -1) !== ($b['count'] ?? -1)) return ($b['count'] ?? -1) <=> ($a['count'] ?? -1);
        return $a['i'] <=> $b['i'];
    });
    foreach ($versions as $i => &$v) {
        $v['tag'] = $v['recommended'] ? ' (recommended)'
            : ($i === 0 && count($versions) > 1 ? match ($order) { '' => ' (newest)', 'downloads' => $v['count'] !== null ? ' (most downloaded)' : '', default => '' } : '');
        unset($v['i']);
    }
    unset($v);
    return $versions;
}

/** The downloads of these rows (each build once: a Play and a Download of one build are one) from build key => n, or null when none */
function rows_download_count(array $rows, array $counts): ?int
{
    $keys = [];
    foreach ($rows as $d) if (is_array($d) && ($k = download_build_key($d)) !== '') $keys[$k] = true;
    $n = 0;
    foreach (array_keys($keys) as $k) $n += (int)($counts[$k] ?? 0);
    return $n > 0 ? $n : null;
}

/** One recommended version per platform (label): the first one marked keeps it, the others lose it */
function downloads_one_recommended(array $g): array
{
    if (empty($g['downloads']) || !is_array($g['downloads'])) return $g;
    $seen = [];
    foreach ($g['downloads'] as $i => $d) {
        if (!is_array($d) || empty($d['recommended'])) continue;
        $k = mb_strtolower(trim((string)($d['label'] ?? '')));
        // a Play and a Download of one version may both carry it
        $v = mb_strtolower(download_version_name($d));
        if (isset($seen[$k]) && $seen[$k] !== $v) unset($g['downloads'][$i]['recommended']);
        else $seen[$k] = $v;
    }
    return $g;
}

/** Filled in by the site, not in a form: the version's "screenshots id" is its game's picture folder */
const VERSION_SHEET_AUTO = ['shotsId'];
/** Only in the admin editor, not in the submit / correction form (bookkeeping of the archive) */
const VERSION_SHEET_BACKEND = ['shotsLink', 'added'];

/** The game's picture folder (the s/<n>/ its pictures are in, else its screenshotsId), or '' */
function version_game_folder(array $g): string
{
    foreach (array_merge([(string)($g['thumbnail'] ?? '')], (array)($g['screenshots'] ?? [])) as $p) {
        if (preg_match('#^/?s/(\d+)/#', (string)$p, $m)) return $m[1];
    }
    return preg_match('/^\d+$/', (string)($g['screenshotsId'] ?? '')) ? (string)$g['screenshotsId'] : '';
}

/** Every version of $g gets its game's picture folder as "screenshots id" (none: left out) */
function version_shots_ids(array $g): array
{
    if (empty($g['downloads']) || !is_array($g['downloads'])) return $g;
    $folder = version_game_folder($g);
    foreach ($g['downloads'] as $i => $d) {
        if (!is_array($d)) continue;
        $sx = (array)($d['sheet'] ?? []);
        if ($folder !== '') $sx['shotsId'] = $folder; else unset($sx['shotsId']);
        if ($sx) $g['downloads'][$i]['sheet'] = $sx; else unset($g['downloads'][$i]['sheet']);
    }
    return $g;
}

/** The fields of row $i from a form: <prefix>_<key>[] (null when the form had none of them) */
function version_sheet_from_post(array $p, string $prefix, int|string $i): ?array
{
    $any = false;
    $in = [];
    foreach (array_keys(VERSION_SHEET_FIELDS) as $k) {
        if (in_array($k, VERSION_SHEET_AUTO, true) || !isset($p[$prefix . '_' . $k])) continue;
        $any = true;
        $in[$k] = (string)($p[$prefix . '_' . $k][$i] ?? '');
    }
    return $any ? version_sheet_clean($in) : null;
}

/**
 * The inputs for one version (<prefix>_<key>[]), filled with $vals. $style 'admin' (the game editor)
 * or 'site' (the submit form, with labels above the boxes).
 */
function version_sheet_inputs(array $vals, string $prefix, string $style = 'admin', array $hints = []): string
{
    $out = '';
    foreach (VERSION_SHEET_FIELDS as $k => [$col, $label, $kind]) {
        if ($style !== 'admin' && in_array($k, VERSION_SHEET_BACKEND, true)) continue; // not for visitors
        if (in_array($k, VERSION_SHEET_AUTO, true)) {
            // filled in by the site from the game's picture folder: shown in the editor, never a box to change
            if ($style === 'admin') $out .= '<label class="vsf" title="“' . h($col) . '” in the sheet: the game\'s picture folder, filled in by itself"><span>' . h($label) . '</span><input value="' . h((string)($vals[$k] ?? '')) . '" placeholder="(from the picture folder)" readonly disabled></label>';
            continue;
        }
        $name = h($prefix . '_' . $k) . '[]';
        $v = h((string)($vals[$k] ?? ''));
        // every box says what goes in
        $ph = match (true) {
            $kind === 'url' => 'https://…',
            $kind === 'date' => 'YYYY-MM-DD',
            in_array($k, VERSION_SHEET_MULTI, true) => 'Pick, comma between',
            $k === 'pitch' => 'A sentence or two about this version',
            $k === 'info' => 'Anything else worth knowing about this version',
            default => 'Pick from the list or type',
        };
        // empty: the version uses the game's (shown as the hint)
        if (($hints['sheet.' . $k] ?? '') !== '') $ph = 'From the game: ' . mb_strimwidth($hints['sheet.' . $k], 0, 60, '…');
        $box = $kind === 'textarea'
            ? '<textarea name="' . $name . '" rows="2" maxlength="3000" placeholder="' . h($ph) . '">' . $v . '</textarea>'
            : '<input name="' . $name . '" value="' . $v . '"' . ($ph !== '' ? ' placeholder="' . $ph . '"' : '') . ($kind === 'url' ? ' inputmode="url"' : '')
                . (in_array($k, ['buildType', 'distPlatform', 'distributing', 'engine', 'playtime', 'jam'], true) ? ' list="vs-' . $k . '"' : '')
                . (in_array($k, VERSION_SHEET_MULTI, true) ? ' list="vs-' . $k . '" data-multi-list="vs-' . $k . '" title="Pick from the list or type your own. Several? Put a comma between them, e.g. English, Russian"' : '') . ' maxlength="500" autocomplete="off">';
        $wide = $kind === 'textarea' ? ' ' . ($style === 'admin' ? 'vsf--wide' : 'link-row__more-wide') : '';
        $out .= $style === 'admin'
            ? '<label class="vsf' . $wide . '" title="“' . h($col) . '” in the sheet"><span>' . h($label) . '</span>' . $box . '</label>'
            : '<label class="post-form__field' . $wide . '"><span class="post-form__label">' . h($label) . '</span>' . $box . '</label>';
    }
    return $out;
}

/** Fields that hold a list, comma between (js/multi-list.js suggests each next item) */
const VERSION_SHEET_MULTI = ['tags', 'characters', 'languages'];

/** Suggestions for some fields (type, distributing platform, engine…): what the site's games have already */
function version_sheet_datalists(array $games): string
{
    // the lists, only from what the site has: its games' tags and characters, and the tags, characters and
    // languages its versions have from the sheet (no fixed list)
    $multi = ['tags' => [], 'characters' => [], 'languages' => []];
    $add = function (string $k, string $v) use (&$multi) { $v = trim($v); if ($v !== '' && $v !== '?' && $v !== '~' && mb_strlen($v) <= 60) $multi[$k][mb_strtolower($v)] ??= $v; };
    foreach ($games as $g) {
        foreach ((array)($g['tags'] ?? []) as $t) if (is_array($t)) $add('tags', (string)($t['label'] ?? ''));
        foreach ((array)($g['characters'] ?? []) as $c) if (is_string($c) && $c !== 'Unknown') $add('characters', $c);
        foreach ((array)($g['downloads'] ?? []) as $d) foreach (VERSION_SHEET_MULTI as $k) foreach (explode(',', (string)($d['sheet'][$k] ?? '')) as $v) $add($k, $v);
    }
    $lists = '';
    foreach ($multi as $k => $list) {
        natcasesort($list);
        $lists .= '<datalist id="vs-' . $k . '">' . implode('', array_map(fn($v) => '<option value="' . h($v) . '">', $list)) . '</datalist>';
    }
    $seen = [];
    foreach ($games as $g) foreach ((array)($g['downloads'] ?? []) as $d) foreach ((array)($d['sheet'] ?? []) as $k => $v) {
        if (in_array($k, ['buildType', 'distPlatform', 'distributing', 'engine', 'playtime', 'jam'], true) && $v !== '') $seen[$k][mb_strtolower($v)] = $v;
    }
    $defaults = ['buildType' => ['Game', 'Game Source', 'Build Broken', 'Cannot Archive', 'Lost'], 'distPlatform' => ['website', 'itch.io', 'steam', 'gamejolt', 'deviant art', 'mega', 'google drive']];
    $out = '';
    foreach (['buildType', 'distPlatform', 'distributing', 'engine', 'playtime', 'jam'] as $k) {
        $list = $seen[$k] ?? [];
        foreach ($defaults[$k] ?? [] as $v) $list[mb_strtolower($v)] ??= $v;
        natcasesort($list);
        $out .= '<datalist id="vs-' . $k . '">' . implode('', array_map(fn($v) => '<option value="' . h($v) . '">', $list)) . '</datalist>';
    }
    return $out . $lists;
}

/** The filled fields of a version for the game page: [[label, value, is link]] */
function version_sheet_display(array $d): array
{
    $out = [];
    foreach (VERSION_SHEET_FIELDS as $k => [, $label, $kind]) {
        $v = (string)($d['sheet'][$k] ?? '');
        // the picture folder number, the screenshots link and when it came in the sheet: backend things, not for visitors
        if ($v === '' || in_array($k, VERSION_SHEET_AUTO, true) || in_array($k, VERSION_SHEET_BACKEND, true)) continue;
        $out[] = [$label, $v, $kind === 'url' && preg_match('#^https?://#i', $v)];
    }
    return $out;
}

/* ---------------------------------------------------------------------------
   Platform icons beside a platform's name on the game page (game.php) and in the game popup
   (js/main.js platformIcon: keep the two the same). The pictures are Font Awesome Free icons
   (CC BY 4.0, https://fontawesome.com/license/free) in assets/platforms/, drawn by css/style.css.
   --------------------------------------------------------------------------- */
const PLATFORM_ICON_RULES = [
    ['#\bvr\b|oculus|quest#', 'vr-cardboard'],
    ['#source#', 'code'],
    ['#flash|swf#', 'bolt'],
    ['#\bweb\b|browser|html#', 'globe'],
    ['#roblox#', 'cube'],
    ['#android#', 'android'],
    ['#\bios\b|iphone|ipad|osx|mac#', 'apple'],
    ['#playstation|\bps\d|psp|vita#', 'playstation'],
    ['#xbox#', 'xbox'],
    ['#\bds\b|3ds|gba|game ?boy|switch|snes|nes\b|n64|nintendo|wii|console|sega|genesis#', 'gamepad'],
    ['#linux|steam ?deck|ubuntu#', 'linux'],
    ['#windows|\bwin\b|\bpc\b|desktop|exe#', 'windows'],
];

/** The icon of a platform (by its name: "Windows", "Android", "Web"…): an empty span the css fills in */
function platform_icon(string $label): string
{
    $low = mb_strtolower(trim($label));
    $name = 'download';
    foreach (PLATFORM_ICON_RULES as [$re, $n]) if (preg_match($re, $low)) { $name = $n; break; }
    return '<span class="platform-icon platform-icon--' . $name . '" aria-hidden="true"></span>';
}
