<?php
/**
 * Game submissions and corrections (submit.php -> api/submit.php -> /admin).
 *
 * Nothing goes into data/games.json (or s/) until a moderator accepts the
 * submission in /admin; then it can be published right away.
 */

declare(strict_types=1);
require_once __DIR__ . '/auth.php';

const SUBMIT_STATUSES  = ['Released' => 'Released', 'In Development' => 'Unfinished (playable, still being made)', 'Upcoming' => 'Upcoming (announced, nothing playable yet)', 'Cancelled' => 'Cancelled'];
const SUBMIT_PLAYTIMES = ['Unknown', '<5 min', '5m-30m', '30m-2h', '2h-4h', '4h-10h', '10h+'];
const SUBMIT_PLATFORMS = ['Windows', 'Web', 'Flash', 'Linux', 'OSX', 'Android', 'iOS', 'VR', 'Source code'];
const SUBMIT_ENGINES   = ['Unknown', 'Unity', 'Godot', 'Gamemaker', 'RPGMaker', "Ren'Py", 'Construct', 'HTML5', 'Flash', 'UE', 'Clickteam Fusion', 'Java', 'LÖVE', 'Blender', 'Custom/None'];
const SUBMIT_CHARACTERS = ['M6', 'CMC', 'Secondary Cast', 'Background', 'OC'];
const SUBMIT_WARNINGS  = ['NSFW', 'Gore'];
/** Platforms offered for a link of a game (a list to pick from; own text is fine too) */
const SUBMIT_LINK_PLATFORMS = ['Windows', 'Linux', 'OSX', 'Android', 'iOS', 'Web', 'VR', 'Flash', 'Source code', 'PS4', 'Xbox One', 'Switch', 'SNES', 'Nintendo DS', 'GBA', 'Nintendo 64', 'Game Boy', 'Roblox'];
const SUBMIT_LINK_TYPES = [
    'download' => 'Download',
    'play'     => 'Play in browser',
    'page'     => 'Website / author page',
    'source'   => 'Source code',
    'support'  => 'Patreon / support',
    'social'   => 'Social / devlog',
];
const SUBMIT_MAX_IMAGES = 12; // new or cropped pictures per submission
const SUBMIT_MAX_IMAGE_BYTES = 5 * 1024 * 1024;

/**
 * The 11-character id of a YouTube video link (watch?v=, youtu.be/, /embed/,
 * /shorts/, /live/, youtube-nocookie.com), or null when it isn't one.
 */
function youtube_id(string $url): ?string
{
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    $p = parse_url($url);
    $host = strtolower(preg_replace('/^(www\.|m\.|music\.)/', '', (string)($p['host'] ?? '')));
    $path = (string)($p['path'] ?? '');
    $id = null;
    if ($host === 'youtu.be') {
        $id = explode('/', ltrim($path, '/'))[0];
    } elseif ($host === 'youtube.com' || $host === 'youtube-nocookie.com') {
        if (preg_match('#^/(?:embed|shorts|live|v)/([^/?]+)#', $path, $m)) {
            $id = $m[1];
        } else {
            parse_str((string)($p['query'] ?? ''), $q);
            $id = is_string($q['v'] ?? null) ? $q['v'] : null;
        }
    }
    return $id !== null && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
}

/** "https://www.youtube.com/watch?v=<id>", the form videos are kept in games.json. */
function youtube_url(string $id): string
{
    return 'https://www.youtube.com/watch?v=' . $id;
}

/** Extensions of video files a browser can play by itself. */
const VIDEO_FILE_EXTENSIONS = ['mp4', 'webm', 'ogv', 'ogg', 'm4v', 'mov'];

/** A direct https link to a video file (.mp4, .webm, ...), tidied, or null. */
function video_file_url(string $url): ?string
{
    $url = trim($url);
    if (!preg_match('#^https://[^\s"\'<>]+$#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return null;
    $ext = strtolower(pathinfo((string)parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
    return in_array($ext, VIDEO_FILE_EXTENSIONS, true) ? $url : null;
}

/** A link from games.json "videos" as ['youtube' => id] or ['file' => url], or null. */
function video_entry(string $url): ?array
{
    if (($id = youtube_id($url)) !== null) return ['youtube' => $id];
    if (($file = video_file_url($url)) !== null) return ['file' => $file];
    return null;
}

/**
 * Video links, one per line: YouTube videos as tidy YouTube links, video files
 * (https, .mp4/.webm/...) as they are; duplicates dropped. Other lines come back in $bad.
 */
function parse_video_lines(string $text, ?array &$bad = null): array
{
    $bad = [];
    $out = [];
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $entry = video_entry($line);
        if ($entry === null) { $bad[] = $line; continue; }
        $out[] = isset($entry['youtube']) ? youtube_url($entry['youtube']) : $entry['file'];
    }
    return array_values(array_unique($out));
}

/** Genre and other tag labels that already exist, so people pick the same words. */
function known_tags(): array
{
    static $tags = null;
    if ($tags !== null) return $tags;
    $count = ['genre' => [], 'other' => []];
    foreach (all_games() as $g) {
        foreach ($g['tags'] ?? [] as $t) {
            if (!is_array($t) || empty($t['label'])) continue;
            $type = tag_type($t);
            if ($type === 'genre') $count['genre'][$t['label']] = ($count['genre'][$t['label']] ?? 0) + 1;
            elseif ($type === 'other') $count['other'][$t['label']] = ($count['other'][$t['label']] ?? 0) + 1;
        }
    }
    arsort($count['genre']);
    arsort($count['other']);
    unset($count['other']['Cash Grab']); // moderators decide that one
    return $tags = ['genre' => array_keys($count['genre']), 'other' => array_keys($count['other'])];
}

function uploads_dir(): string
{
    $dir = dirname(community_db_path()) . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    return $dir;
}

/** The fields of a game as the submit form uses them (also used to compare edits). */
/**
 * The kind of link a download is in the submit form, the same as its button on the site and in the
 * admin: a "Play" button is "play", "Author Site" the game page, source code "source", else by its link.
 */
function submission_link_type(array $d): string
{
    $button = mb_strtolower(trim((string)($d['buttonText'] ?? '')));
    if ($button === 'play') return 'play';
    if ($button === 'author site') return 'page';
    // in games.json "source" means the author's site; source code is a download labelled so
    if (preg_match('/source\s*code/i', ($d['label'] ?? '') . ' ' . ($d['buttonText'] ?? ''))) return 'source';
    if ($button === 'download') return 'download';
    $kind = classify_download($d);
    return $kind === 'web' ? 'play' : ($kind === 'source' ? 'page' : 'download');
}

/**
 * A link's version details from the form, as a download has them: ['_details' => [status, released,
 * age, author list]] (only filled ones), or [] for a link from an older form that had no such fields.
 */
function submission_link_details(array $l): array
{
    if (!array_key_exists('status', $l)) return [];
    $out = [];
    if (isset(VERSION_STATUSES[(string)$l['status']])) $out['status'] = (string)$l['status'];
    if (($r = trim((string)($l['released'] ?? ''))) !== '') $out['released'] = $r;
    if (($a = trim((string)($l['age'] ?? ''))) !== '') $out['age'] = $a;
    $au = array_values(array_filter(array_map('trim', explode(',', (string)($l['author'] ?? '')))));
    if ($au) $out['author'] = $au;
    if ($sx = version_sheet_clean((array)($l['sheet'] ?? []))) $out['sheet'] = $sx;
    if (!empty($l['recommended'])) $out['recommended'] = true; // listed first for its platform
    if (isset(DOWNLOAD_ARCHES[(string)($l['arch'] ?? '')])) $out['arch'] = (string)$l['arch']; // 32-bit / 64-bit
    return ['_details' => $out];
}

/**
 * Links in the order the submit form shows them: per platform (label), the platforms in the order they
 * first come, links without one last; the order within a platform stays (js/row-groups.js does the same).
 */
function submission_links_grouped(array $links): array
{
    $key = fn($l) => mb_strtolower(trim((string)($l['label'] ?? '')));
    $order = [];
    foreach ($links as $l) $order[$key($l)] ??= count($order);
    // the platforms in the fixed order (platform_rank(), as js/row-groups.js shows them), rows without one last
    foreach ($order as $k => $n) $order[$k] = ($k === '' ? 1000 : platform_rank($k)) * 100000 + $n;
    $i = 0;
    $list = array_map(function ($l) use (&$i) { return [$i++, $l]; }, array_values($links));
    usort($list, fn($p, $q) => [$order[$key($p[1])], $p[0]] <=> [$order[$key($q[1])], $q[0]]);
    return array_column($list, 1);
}

function game_form_values(array $g): array
{
    $tags = ['genres' => [], 'tags' => [], 'warnings' => []];
    foreach ($g['tags'] ?? [] as $t) {
        if (!is_array($t) || empty($t['label'])) continue;
        $type = tag_type($t);
        if ($type === 'genre') $tags['genres'][] = $t['label'];
        elseif ($type === 'warning') $tags['warnings'][] = $t['label'];
        elseif ($type === 'other') $tags['tags'][] = $t['label'];
    }
    $links = [];
    $noDetails = ['status' => '', 'released' => '', 'age' => '', 'author' => '', 'sheet' => []];
    if (!empty($g['url'])) $links[] = ['type' => 'page', 'label' => '', 'url' => $g['url'], 'version' => ''] + $noDetails;
    foreach ((array)($g['downloads'] ?? []) as $d) {
        if (empty($d['url']) || $d['url'] === ($g['url'] ?? '') || !empty($d['hidden'])) continue; // hidden: not shown to visitors
        $lt = submission_link_type($d);
        $links[] = ['type' => $lt,
                    'label' => trim((string)($d['label'] ?? '')), 'url' => $d['url'], 'version' => trim((string)($d['version'] ?? '')),
                    'status' => (string)($d['status'] ?? ''), 'released' => (string)($d['released'] ?? ''), 'age' => (string)($d['age'] ?? ''),
                    'author' => implode(', ', (array)($d['author'] ?? [])), 'sheet' => version_sheet_clean((array)($d['sheet'] ?? []))]
                    + (in_array($lt, ['download', 'play', 'source'], true) ? ['recommended' => !empty($d['recommended']), 'arch' => isset(DOWNLOAD_ARCHES[(string)($d['arch'] ?? '')]) ? (string)$d['arch'] : ''] : []);
    }
    foreach ((array)($g['socials'] ?? []) as $s) {
        if (!empty($s['url'])) $links[] = ['type' => 'social', 'label' => (string)($s['label'] ?? ''), 'url' => $s['url'], 'version' => ''] + $noDetails;
    }
    return [
        'title' => (string)($g['title'] ?? ''),
        'authors' => array_values(array_filter((array)($g['author'] ?? []), 'is_string')),
        'status' => (string)($g['status'] ?? ''),
        'releaseDate' => (string)($g['releaseDate'] ?? ''),
        'engine' => (string)($g['engine'] ?? ''),
        'playtime' => (string)($g['playtime'] ?? ''),
        'platforms' => array_values((array)($g['platforms'] ?? [])),
        'genres' => $tags['genres'],
        'tags' => $tags['tags'],
        'warnings' => $tags['warnings'],
        'characters' => array_values(array_diff((array)($g['characters'] ?? []), ['Unknown'])),
        'shortDescription' => game_own_short_description($g),
        'fullDescription' => (string)($g['fullDescription'] ?? ''),
        'links' => $links,
        'versionOrder' => VERSION_ORDERS[(string)($g['versionOrder'] ?? '')] ?? VERSION_ORDERS[''],
        'videos' => array_values(array_filter((array)($g['videos'] ?? []), fn($x) => is_string($x) && video_entry($x) !== null)),
    ];
}

const SUBMIT_FIELD_LABELS = [
    'title' => 'Title', 'authors' => 'Made by', 'status' => 'Status', 'releaseDate' => 'Release date',
    'engine' => 'Engine', 'playtime' => 'Playtime', 'platforms' => 'Platforms', 'genres' => 'Genres',
    'tags' => 'Other tags', 'warnings' => 'Content warnings', 'characters' => 'Characters',
    'shortDescription' => 'Short description', 'fullDescription' => 'Description', 'links' => 'Links',
    'versionOrder' => 'Order of the versions', 'videos' => 'Videos',
];
const SUBMIT_MAX_VIDEOS = 10;

/* ---------------------------------------------------------------------------
   Resources (submit.php?resource -> kind 'resource'; published into data/resources.json)
   --------------------------------------------------------------------------- */
const RESOURCE_FIELD_LABELS = [
    'name' => 'Name', 'author' => 'Made by', 'tags' => 'Type', 'license' => 'License', 'assetPack' => 'Asset pack',
    'description' => 'Description', 'attribution' => 'How to credit', 'downloads' => 'Downloads',
];
// the usual licenses, also when no resource uses them yet (url for the resources page)
const RESOURCE_LICENSES = [
    'CC0 1.0' => 'https://creativecommons.org/publicdomain/zero/1.0/',
    'CC-BY 4.0' => 'https://creativecommons.org/licenses/by/4.0/',
    'CC-BY-SA 4.0' => 'https://creativecommons.org/licenses/by-sa/4.0/',
    'CC-BY-NC 4.0' => 'https://creativecommons.org/licenses/by-nc/4.0/',
    'CC-BY-NC-SA 4.0' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
    'CC-BY-NC-SA 3.0' => 'https://creativecommons.org/licenses/by-nc-sa/3.0/',
    'GPL 3.0' => 'https://www.gnu.org/licenses/gpl-3.0.html',
    'MIT' => 'https://opensource.org/license/mit',
];

/** What the resource form can choose from: types, licenses (name => url) and asset packs, from data/resources.json. */
function resource_choices(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $raw = @file_get_contents(ROOT . '/data/resources.json');
    $data = $raw ? (json_decode($raw, true) ?: []) : [];
    $lic = RESOURCE_LICENSES;
    foreach ($data['assets'] ?? [] as $a) foreach ($a['license'] ?? [] as $l) if (!empty($l['name']) && !isset($lic[$l['name']])) $lic[$l['name']] = (string)($l['url'] ?? '');
    return $cache = [
        'tags' => array_values(array_filter(array_map('strval', $data['allTags'] ?? ['2D', '3D', 'Background', 'Music', 'Sound Effect', 'Sprite', 'Tileset']))),
        'licenses' => $lic,
        'packs' => array_map('strval', array_keys($data['allAssetPacks'] ?? [])),
    ];
}

/** A resources.json entry from a resource submission. $previews: the stored pictures, the first is the thumbnail. */
function build_resource_json(array $v, int $id, array $previews): array
{
    $lic = resource_choices()['licenses'];
    $name = (string)($v['license'] ?? '');
    $pack = (string)($v['assetPack'] ?? '');
    return [
        'id' => $id,
        'name' => (string)($v['name'] ?? ''),
        'description' => (string)($v['description'] ?? ''),
        'attribution' => (string)($v['attribution'] ?? ''),
        'primaryAssetPack' => $pack,
        'license' => $name !== '' ? [['name' => $name, 'url' => (string)($lic[$name] ?? '')]] : [],
        'author' => $v['author'] ?? [] ?: ['Anonymous'],
        'tags' => array_values((array)($v['tags'] ?? [])),
        'assetPacks' => $pack !== '' ? [$pack] : [],
        'downloads' => array_values((array)($v['downloads'] ?? [])),
        'previews' => $previews,
        'thumbnail' => $previews[0] ?? '',
    ];
}

/** Builds a games.json entry from submitted values (for new games, or an edited copy of an existing one). */
function build_game_json(array $v, ?array $base = null, ?int $newId = null, array $imagePaths = []): array
{
    $g = $base ?? [
        'id' => $newId, 'title' => '', 'author' => [], 'thumbnail' => '', 'shortDescription' => '', 'fullDescription' => '',
        'tags' => [], 'characters' => ['Unknown'], 'playtime' => 'Unknown', 'status' => 'Released', 'engine' => 'Unknown',
        'platforms' => [], 'url' => '', 'releaseDate' => '', 'dateAdded' => date('Y-m-d'), 'downloads' => null, 'screenshots' => [],
    ];
    $set = fn(string $k) => array_key_exists($k, $v);
    if ($set('title')) $g['title'] = $v['title'];
    if ($set('authors')) $g['author'] = $v['authors'];
    if ($set('status')) $g['status'] = $v['status'];
    if ($set('releaseDate')) $g['releaseDate'] = $v['releaseDate'];
    if ($set('engine')) $g['engine'] = $v['engine'] ?: 'Unknown';
    if ($set('playtime')) $g['playtime'] = $v['playtime'] ?: 'Unknown';
    if ($set('platforms')) $g['platforms'] = $v['platforms'];
    if ($set('characters')) $g['characters'] = $v['characters'] ?: ['Unknown'];
    if ($set('fullDescription')) $g['fullDescription'] = $v['fullDescription'];
    // a short description without description: it is the description too
    if ($set('shortDescription') && trim((string)$g['fullDescription']) === '') $g['fullDescription'] = (string)$v['shortDescription'];
    if ($set('shortDescription') || $set('fullDescription') || ($g['shortDescription'] ?? '') === '') {
        $own = $set('shortDescription') ? (string)$v['shortDescription'] : game_own_short_description($g);
        $g['shortDescription'] = game_short_description((string)$g['fullDescription'], $own);
    }
    if ($set('genres') || $set('tags') || $set('warnings')) {
        $old = $g['tags'] ?? [];
        $keep = array_values(array_filter($old, fn($t) => is_array($t) && !in_array(tag_type($t), ['genre', 'other', 'warning'], true)));
        $cur = game_form_values(['tags' => $old]);
        $tags = [];
        foreach ($v['genres'] ?? $cur['genres'] as $l) $tags[] = ['label' => $l, 'type' => 'Genre'];
        foreach ($v['tags'] ?? $cur['tags'] as $l) $tags[] = ['label' => $l, 'type' => 'Other'];
        foreach ($v['warnings'] ?? $cur['warnings'] as $l) $tags[] = ['label' => $l, 'type' => 'warning'];
        // existing "Cash Grab" stays, it isn't offered in the form
        foreach ($old as $t) if (is_array($t) && ($t['label'] ?? '') === 'Cash Grab') $tags[] = $t;
        $g['tags'] = array_merge($tags, $keep);
    }
    if ($set('links')) {
        $downloads = [];
        $socials = [];
        $url = '';
        foreach ($v['links'] as $l) {
            if ($l['type'] === 'page' && $url === '') {
                $url = $l['url'];
            } elseif (in_array($l['type'], ['download', 'play', 'source', 'page'], true)) {
                [$label, $button, $type] = match ($l['type']) {
                    'play'   => ['Web', 'Play', 'web'],
                    'source' => ['Source code', 'Source code', 'download'],
                    'page'   => ['Website', 'Author Site', 'source'],
                    default  => ['Download', 'Download', 'download'],
                };
                $downloads[] = array_filter(['label' => $l['label'] !== '' ? $l['label'] : $label, 'version' => trim((string)($l['version'] ?? '')), 'url' => $l['url'], 'buttonText' => $button, 'type' => $type, '_type' => $l['type']], fn($x) => $x !== '')
                    + submission_link_details($l);
            } else {
                $socials[] = array_filter(['url' => $l['url'], 'label' => $l['label']], fn($x) => $x !== '');
            }
        }
        // a download that is still there stays as it was (button, mirrors, MD5…), with the label and the
        // version from the form ("Windows 1.0" as one label, from older forms: only when it was really changed)
        foreach ((array)($g['downloads'] ?? []) as $old) {
            foreach ($downloads as &$d) {
                if ($d['url'] !== ($old['url'] ?? null) || !empty($d['_kept'])) continue;
                $new = $old;
                if (($d['_type'] ?? '') !== '' && $d['_type'] !== submission_link_type($old)) {
                    // the kind of link was changed in the form (e.g. Download → Play in browser): its button too
                    $new['buttonText'] = $d['buttonText'];
                    $new['type'] = $d['type'];
                }
                $label = trim((string)$d['label']);
                $version = trim((string)($d['version'] ?? ''));
                $was = trim(($old['label'] ?? '') . (!empty($old['version']) ? ' ' . $old['version'] : ''));
                if ($version !== '' || $label !== $was) {
                    if ($label !== '') $new['label'] = $label;
                    if ($version !== '') $new['version'] = $version; else unset($new['version']);
                }
                unset($new['hidden']);
                // the version's details as the form has them (it showed the game's own, so emptied is emptied)
                if (array_key_exists('_details', $d)) {
                    unset($new['status'], $new['released'], $new['age'], $new['author'], $new['sheet'], $new['recommended'], $new['arch']);
                    $new = array_merge($new, $d['_details']);
                }
                $d = $new + ['_kept' => true];
            }
            unset($d);
        }
        foreach ($downloads as &$d) {
            if (array_key_exists('_details', $d) && empty($d['_kept'])) $d = array_merge($d, $d['_details']);
            unset($d['_kept'], $d['_type'], $d['_details']);
        }
        unset($d);
        // hidden downloads weren't in the visitor's form: they stay
        foreach ((array)($g['downloads'] ?? []) as $old) if (!empty($old['hidden'])) $downloads[] = $old;
        $g['url'] = $url !== '' ? $url : ($downloads[0]['url'] ?? ($g['url'] ?? ''));
        $g['downloads'] = $downloads ?: null;
        if ($socials) $g['socials'] = $socials; else unset($g['socials']);
    }
    if ($set('versionOrder')) {
        // kept as the label the form showed ("Most downloads first"); the game keeps the key
        $vo = (string)(array_search((string)$v['versionOrder'], VERSION_ORDERS, true) ?: '');
        if ($vo !== '') $g['versionOrder'] = $vo; else unset($g['versionOrder']);
    }
    if ($set('videos')) {
        if ($v['videos']) $g['videos'] = array_values($v['videos']); else unset($g['videos']);
    }
    if ($imagePaths) {
        if (empty($g['thumbnail']) || $base === null) $g['thumbnail'] = $imagePaths[0];
        $g['screenshots'] = array_values(array_unique(array_merge($g['screenshots'] ?? [], $base === null ? array_slice($imagePaths, 1) : $imagePaths)));
    }
    return game_sync_versions(downloads_one_recommended($g)); // one ★ per platform; game and versions complete each other
}

/** Plain-text version of a field value for the admin's before/after table. */
function submission_value_text($value): string
{
    if (is_array($value)) {
        if ($value && is_array(reset($value))) {
            return implode("\n", array_map(function ($l) {
                $det = implode(' · ', array_filter([!empty($l['recommended']) ? '★ recommended' : '', DOWNLOAD_ARCHES[(string)($l['arch'] ?? '')] ?? '', VERSION_STATUSES[$l['status'] ?? ''] ?? '', (string)($l['released'] ?? ''), (string)($l['age'] ?? ''),
                    ($l['author'] ?? '') !== '' ? 'by ' . $l['author'] : '',
                    implode(' · ', array_map(fn($k, $v) => (VERSION_SHEET_FIELDS[$k][1] ?? $k) . ': ' . mb_strimwidth((string)$v, 0, 60, '…'), array_keys((array)($l['sheet'] ?? [])), (array)($l['sheet'] ?? [])))]));
                return (SUBMIT_LINK_TYPES[$l['type']] ?? $l['type']) . (trim(($l['label'] ?? '') . ' ' . ($l['version'] ?? '')) !== '' ? ' (' . trim(($l['label'] ?? '') . ' ' . ($l['version'] ?? '')) . ')' : '')
                    . ': ' . $l['url'] . ($det !== '' ? ' [' . $det . ']' : '');
            }, $value));
        }
        return implode(', ', $value);
    }
    return (string)$value;
}
