<?php
/**
 * Submitting a pony mod, or a correction to one (submit.php?mod / ?mod-fix=<id>,
 * api/submit.php kind=mod / modedit, reviewed in admin → Submissions).
 * Works like the game submissions (inc/submissions.php); a correction stores
 * only what changed, and the mod's community id "m<id>" as its game_id.
 */

declare(strict_types=1);
require_once __DIR__ . '/submissions.php';
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/mods.php';

/** The kinds of links in the mod form */
const MOD_LINK_TYPES = [
    'download' => 'Download',
    'page'     => 'Mod page / maker\'s site',
    'play'     => 'Play in browser',
    'source'   => 'Source code',
];

const MOD_FIELD_LABELS = [
    'title' => 'Title', 'base' => 'For the game', 'authors' => 'Made by', 'status' => 'Status',
    'gameVersion' => 'Game version', 'requires' => 'Requires', 'releaseDate' => 'Release date',
    'distributing' => 'Price', 'platforms' => 'Platforms', 'characters' => 'Characters',
    'tags' => 'Tags', 'warnings' => 'Content warnings', 'shortDescription' => 'Short description',
    'fullDescription' => 'Description', 'install' => 'How to install', 'links' => 'Links', 'videos' => 'Videos',
];

/** Tags people can tick in the mod form: the ones the mods already use (no warnings), most used first */
function mod_known_tags(): array
{
    $n = [];
    foreach (all_mods() as $m) foreach ((array)($m['tags'] ?? []) as $t) {
        if (is_array($t) && tag_type($t) !== 'warning' && ($l = trim((string)($t['label'] ?? ''))) !== '') $n[$l] = ($n[$l] ?? 0) + 1;
    }
    uksort($n, fn($a, $b) => $n[$b] <=> $n[$a] ?: strcasecmp($a, $b));
    return array_slice(array_keys($n), 0, 40);
}

/** The fields of a mod as the submit form uses them (also used to compare corrections) */
function mod_form_values(array $m): array
{
    $tags = [];
    $warnings = [];
    foreach ((array)($m['tags'] ?? []) as $t) {
        if (!is_array($t) || ($l = trim((string)($t['label'] ?? ''))) === '') continue;
        if (tag_type($t) === 'warning') $warnings[] = $l; else $tags[] = $l;
    }
    $links = [];
    if (trim((string)($m['url'] ?? '')) !== '') $links[] = ['type' => 'page', 'label' => '', 'url' => (string)$m['url'], 'version' => '', 'platforms' => [], 'info' => []];
    foreach ((array)($m['downloads'] ?? []) as $d) {
        if (empty($d['url']) || !empty($d['hidden']) || $d['url'] === ($m['url'] ?? '')) continue;
        $type = classify_download($d);
        $isCode = (bool)preg_match('/source\s*code/i', (string)($d['label'] ?? ''));
        $links[] = ['type' => $isCode ? 'source' : ($type === 'web' ? 'play' : ($type === 'source' ? 'page' : 'download')),
            'label' => trim((string)($d['label'] ?? '')), 'url' => (string)$d['url'],
            'version' => trim((string)($d['version'] ?? '')), 'platforms' => array_values(array_intersect(array_keys(MOD_OS), (array)($d['platforms'] ?? []))),
            'info' => mod_dl_info_clean((array)($d['info'] ?? []))];
    }
    return [
        'title' => (string)($m['title'] ?? ''),
        'base' => (string)($m['base'] ?? ''),
        'authors' => array_values(array_filter((array)($m['author'] ?? []), 'is_string')),
        'status' => (string)($m['status'] ?? ''),
        'gameVersion' => (string)($m['gameVersion'] ?? ''),
        'requires' => (string)($m['requires'] ?? ''),
        'releaseDate' => (string)($m['releaseDate'] ?? ''),
        'distributing' => (string)($m['distributing'] ?? ''),
        'platforms' => array_keys(array_intersect_key(MOD_OS, array_flip(array_merge(...array_map(fn($d) => (array)($d['platforms'] ?? []), array_values(array_filter((array)($m['downloads'] ?? []), fn($d) => empty($d['hidden'])))) ?: [[]])))),
        'characters' => array_values(array_intersect(MOD_CHARACTERS, (array)($m['characters'] ?? []))),
        'tags' => $tags,
        'warnings' => array_values(array_intersect(SUBMIT_WARNINGS, $warnings)),
        'shortDescription' => game_own_short_description($m),
        'fullDescription' => (string)($m['fullDescription'] ?? ''),
        'install' => (string)($m['install'] ?? ''),
        'links' => $links,
        'videos' => array_values(array_filter((array)($m['videos'] ?? []), fn($x) => is_string($x) && video_entry($x) !== null)),
    ];
}

/**
 * The mod form's fields from a request (api/submit.php). $str/$pick/$url are the
 * checking helpers there; $fail(message, field) stops with an error.
 */
function mod_values_from_post(callable $str, callable $pick, callable $url, callable $fail): array
{
    $v = [];
    $v['title'] = $str('title', 150, 'title');
    if (mb_strlen($v['title']) < 1) $fail('Please fill in the name of the mod.', 'title');
    $v['base'] = $str('base', 80, 'game name');
    if (mb_strlen($v['base']) < 1) $fail('Please fill in which game the mod is for.', 'base');
    $authors = array_values(array_filter(array_map('trim', explode(',', $str('authors', 400, 'list of makers')))));
    if (count($authors) > 12) $fail('Please list at most 12 makers.', 'authors');
    foreach ($authors as $a) if (mb_strlen($a) > 60) $fail('One of the maker names is too long.', 'authors');
    $v['authors'] = $authors;
    $v['status'] = isset(MOD_STATUSES[$_POST['status'] ?? '']) ? (string)$_POST['status'] : '';
    $v['gameVersion'] = $str('gameVersion', 60, 'game version');
    $v['requires'] = $str('requires', 120, 'list of what it needs');
    $v['releaseDate'] = $str('releaseDate', 10, 'release date');
    if ($v['releaseDate'] !== '' && !preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $v['releaseDate'])) {
        $fail('Please write the release date like 2014, 2014-05 or 2014-05-21.', 'releaseDate');
    }
    $v['distributing'] = isset(MOD_DISTRIBUTING[$_POST['distributing'] ?? '']) ? (string)$_POST['distributing'] : '';
    $v['platforms'] = $pick('platforms', array_keys(MOD_OS));
    $v['characters'] = $pick('characters', MOD_CHARACTERS);
    $tags = $pick('tags', mod_known_tags());
    foreach (explode(',', $str('tags_more', 300, 'list of tags')) as $t) {
        $t = trim($t);
        if ($t === '') continue;
        if (mb_strlen($t) > 30) $fail('One of the tags is too long (30 characters at most).', 'tags_more');
        if (in_array(mb_strtolower($t), ['nsfw', 'gore'], true)) continue; // those are the warnings
        if (!in_array(mb_strtolower($t), array_map('mb_strtolower', $tags), true)) $tags[] = $t;
    }
    if (count($tags) > 15) $fail('Please pick at most 15 tags.', 'tags_more');
    $v['tags'] = $tags;
    $v['warnings'] = $pick('warnings', SUBMIT_WARNINGS);
    $v['shortDescription'] = $str('shortDescription', 160, 'short description');
    $v['fullDescription'] = $str('fullDescription', 5000, 'description', true);
    $v['install'] = $str('install', 3000, 'install steps', true);

    $links = [];
    $types = (array)($_POST['link_type'] ?? []);
    $labels = (array)($_POST['link_label'] ?? []);
    $versions = (array)($_POST['link_version'] ?? []);
    $oses = (array)($_POST['link_os'] ?? []);
    foreach ((array)($_POST['link_url'] ?? []) as $i => $u) {
        $u = trim((string)$u);
        if ($u === '') continue;
        if (!$url($u)) $fail('One of the links doesn\'t look like a web address (it should start with https://).', 'links');
        $t = (string)($types[$i] ?? 'download');
        $links[] = ['type' => isset(MOD_LINK_TYPES[$t]) ? $t : 'download', 'label' => mb_substr(trim((string)($labels[$i] ?? '')), 0, 40), 'url' => $u,
            'version' => mb_substr(trim((string)($versions[$i] ?? '')), 0, 60), 'platforms' => mod_os_list((string)($oses[$i] ?? '')),
            'info' => mod_dl_info_from_post($_POST, 'link_mi', $i)];
    }
    if (count($links) > 15) $fail('Please share at most 15 links.', 'links');
    $v['links'] = $links;
    $v['videos'] = parse_video_lines($str('videos', 3000, 'list of videos', true), $badVideos);
    if ($badVideos) $fail('"' . mb_substr($badVideos[0], 0, 80) . '" isn\'t a YouTube link or an https link to a video file (.mp4, .webm, ...).', 'videos');
    if (count($v['videos']) > SUBMIT_MAX_VIDEOS) $fail('Please share at most ' . SUBMIT_MAX_VIDEOS . ' videos.', 'videos');
    return $v;
}

/** What a correction changed: the fields of $v that differ from the mod now */
function mod_changes(array $v, array $mod): array
{
    $cur = mod_form_values($mod);
    $changes = [];
    foreach ($v as $k => $val) {
        $a = $val;
        $b = $cur[$k] ?? null;
        if (in_array($k, ['platforms', 'characters', 'tags', 'warnings', 'authors'], true)) {
            sort($a);
            $b = (array)$b;
            sort($b);
        }
        if ($a != $b) $changes[$k] = $val;
    }
    return $changes;
}

/**
 * A mod for data/mods.json from the form's fields: a new one ($base null), or
 * $base with the changed fields of a correction. Links keep what the site added
 * (archive build, MD5, platforms…) when their address stays the same.
 */
function build_mod_json(array $v, ?array $base = null, ?int $newId = null, array $imagePaths = []): array
{
    $m = $base ?? ['id' => $newId, 'title' => '', 'base' => '', 'author' => [], 'dateAdded' => date('Y-m-d'), 'tags' => [], 'downloads' => []];
    $set = fn(string $k) => array_key_exists($k, $v);
    $own = []; // downloads given their own platforms in the form
    foreach (['title', 'base', 'gameVersion', 'requires', 'releaseDate', 'install', 'fullDescription'] as $k) if ($set($k)) $m[$k] = (string)$v[$k];
    if ($set('authors')) $m['author'] = array_values($v['authors']);
    if ($set('status')) $m['status'] = (string)$v['status'];
    if ($set('distributing')) $m['distributing'] = (string)$v['distributing'];
    if ($set('characters')) $m['characters'] = array_values($v['characters']);
    if ($set('shortDescription') || $set('fullDescription')) {
        $m['shortDescription'] = game_short_description((string)($m['fullDescription'] ?? ''), (string)($v['shortDescription'] ?? game_own_short_description($m)));
    }
    if ($set('tags') || $set('warnings')) {
        $old = [];
        foreach ((array)($m['tags'] ?? []) as $t) if (is_array($t)) $old[mb_strtolower((string)$t['label'])] = $t;
        $tags = [];
        $labels = $set('tags') ? $v['tags'] : array_column(array_filter($old, fn($t) => tag_type($t) !== 'warning'), 'label');
        foreach ($labels as $l) $tags[] = $old[mb_strtolower($l)] ?? ['label' => $l, 'type' => 'Other'];
        $warns = $set('warnings') ? $v['warnings'] : array_column(array_filter($old, fn($t) => tag_type($t) === 'warning'), 'label');
        foreach ($warns as $l) $tags[] = ['label' => $l, 'type' => 'warning'];
        $m['tags'] = $tags;
    }
    if ($set('links')) {
        $before = [];
        foreach ((array)($m['downloads'] ?? []) as $d) if (!empty($d['url'])) $before[(string)$d['url']] = $d;
        $url = '';
        $downloads = [];
        foreach ($v['links'] as $l) {
            if ($l['type'] === 'page' && $url === '') { $url = $l['url']; continue; }
            $d = $before[$l['url']] ?? [];
            unset($d['buttonText']); // mods have no own button texts
            $d['url'] = $l['url'];
            $d['label'] = $l['label'] !== '' ? $l['label'] : ($l['type'] === 'source' ? 'Source code' : (string)($d['label'] ?? ''));
            $d['version'] = array_key_exists('version', $l) ? (string)$l['version'] : (string)($d['version'] ?? '');
            if (!empty($l['platforms'])) { $d['platforms'] = array_values($l['platforms']); $own[$l['url']] = true; } // its own platforms
            if (array_key_exists('info', $l)) $d['info'] = (array)$l['info']; // its own info (made relative to the mod below)
            if ($l['type'] === 'play') $d['type'] = 'web';
            elseif ($l['type'] === 'page') $d['type'] = 'source';
            elseif (in_array($d['type'] ?? '', ['web', 'source'], true)) unset($d['type']);
            unset($d['hidden']);
            $downloads[] = $d;
        }
        // hidden links stay (visitors don't see them, so they weren't in the form)
        foreach ((array)($m['downloads'] ?? []) as $d) if (!empty($d['hidden'])) $downloads[] = $d;
        $m['url'] = $url;
        $m['downloads'] = $downloads;
    }
    foreach ($m['downloads'] as &$d) {
        $ownInfo = mod_dl_info_own($m, (array)($d['info'] ?? []));
        if ($ownInfo) $d['info'] = $ownInfo; else unset($d['info']);
    }
    unset($d);
    if ($set('platforms') || ($base === null && !empty($v['platforms']))) {
        foreach ($m['downloads'] as &$d) {
            if (!empty($d['hidden']) || ($d['type'] ?? '') === 'source' || isset($own[(string)($d['url'] ?? '')])) continue; // a download with its own platforms keeps them
            if ($v['platforms']) $d['platforms'] = array_values($v['platforms']); else unset($d['platforms']);
        }
        unset($d);
    }
    if ($set('videos')) {
        if ($v['videos']) $m['videos'] = array_values($v['videos']); else unset($m['videos']);
    }
    if ($imagePaths) {
        if (empty($m['thumbnail']) || $base === null) $m['thumbnail'] = $imagePaths[0];
        $m['screenshots'] = array_values(array_unique(array_merge((array)($m['screenshots'] ?? []), $base === null ? array_slice($imagePaths, 1) : $imagePaths)));
    }
    return $m;
}

/** A field's value as text for the admin's before/after table */
function mod_value_text(string $k, $value): string
{
    if ($k === 'links') return implode("\n", array_map(fn($l) => (MOD_LINK_TYPES[$l['type']] ?? $l['type']) . ($l['label'] !== '' || ($l['version'] ?? '') !== '' ? ' (' . trim($l['label'] . ' ' . ($l['version'] ?? '')) . ')' : '') . ': ' . $l['url']
        . (!empty($l['platforms']) ? ' [' . implode(', ', array_intersect_key(MOD_OS, array_flip($l['platforms']))) . ']' : '')
        . (!empty($l['info']) ? ' {' . implode(' · ', array_map(fn($k, $x) => MOD_DL_FIELDS[$k][1] . ': ' . mb_strimwidth(str_replace("\n", ' ', (string)$x), 0, 60, '…'), array_keys($l['info']), $l['info'])) . '}' : ''), (array)$value));
    if ($k === 'platforms') return implode(', ', array_intersect_key(MOD_OS, array_flip((array)$value)));
    if ($k === 'status') return MOD_STATUSES[$value] ?? (string)$value;
    if ($k === 'distributing') return MOD_DISTRIBUTING[$value] ?? (string)$value;
    return submission_value_text($value);
}
