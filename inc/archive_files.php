<?php
/**
 * The archive's builds, for /admin/archive.php: what is on the file server
 * (games.mare.by/files: every build folder with its files), what the site has
 * (the archive downloads in games.json) and the trash (FileBrowser, /_removed).
 *
 * .env (optional):
 *   ARCHIVE_FILES_URL   default https://games.mare.by/files
 *   ARCHIVE_TRASH_DAYS  removed builds are deleted for good after this many days (default 30, 0 = never)
 */

declare(strict_types=1);
require_once __DIR__ . '/filebrowser.php';
require_once __DIR__ . '/archive_counts.php';

const ARCHIVE_FILES_MAX_AGE = 600; // seconds

function archive_files_file(): string
{
    return dirname(community_db_path()) . '/archive-files.json';
}

/**
 * build id => ['files' => [[path, size]], 'size' => bytes, 'primary' => file name, 'hash' => true/false/null]
 * from games.mare.by/files (kept 10 minutes). 'hash': is .<id>.in.hash there
 * (null when the list doesn't show hidden files). Throws when it can't be fetched
 * and there is no earlier copy.
 */
function archive_files(bool $fresh = false): array
{
    $file = archive_files_file();
    $cache = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!$fresh && is_array($cache) && time() - (int)($cache['at'] ?? 0) < ARCHIVE_FILES_MAX_AGE) return $cache['builds'];
    $url = env('ARCHIVE_FILES_URL', 'https://games.mare.by/files');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'PonyGames (' . site_url() . ')']);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $list = is_string($body) && $code === 200 ? json_decode($body, true) : null;
    if (!is_array($list)) {
        if (is_array($cache)) return $cache['builds'];
        throw new RuntimeException('Could not get the list of builds from ' . $url . ' (HTTP ' . $code . ').');
    }
    $builds = [];
    $sawHidden = false;
    $known = archive_hashes();
    foreach ($list as $b) {
        $id = (string)($b['id'] ?? '');
        if (!preg_match('/^\d+$/', $id)) continue;
        $files = [];
        foreach ((array)($b['files'] ?? []) as $f) {
            $p = (string)($f['path'] ?? '');
            if ($p === '') continue;
            if ($p[0] === '.') $sawHidden = true;
            $files[] = ['path' => $p, 'size' => (int)($f['size'] ?? 0)];
        }
        $builds[$id] = [
            'files' => $files,
            'size' => (int)($b['total_size'] ?? array_sum(array_column($files, 'size'))),
            'primary' => (string)($b['primary_file'] ?? ($files[0]['path'] ?? '')),
        ];
    }
    foreach ($builds as $id => &$b) {
        $b['hash'] = $sawHidden ? in_array('.' . $id . '.in.hash', array_column($b['files'], 'path'), true) : null;
        if (!$sawHidden && isset($known[$id])) $b['hash'] = $known[$id] !== ''; // read before through FileBrowser
        $b['files'] = array_values(array_filter($b['files'], fn($f) => $f['path'][0] !== '.'));
    }
    unset($b);
    @file_put_contents($file, json_encode(['at' => time(), 'builds' => $builds]), LOCK_EX);
    return $builds;
}

/**
 * What the hash files say, as read through FileBrowser (games.mare.by/files
 * doesn't list hidden files): build id => MD5 in its .<id>.in.hash, '' = none
 * (or 'invalid'). Kept in archive-hashes.json.
 */
function archive_hashes(): array
{
    $file = dirname(community_db_path()) . '/archive-hashes.json';
    return is_file($file) ? (array)json_decode((string)file_get_contents($file), true) : [];
}

/** Remembers hash files (build id => MD5, '' = none) and puts them in the kept list of builds */
function archive_files_mark_hash(array $hashes): void
{
    $all = array_replace(archive_hashes(), array_map('strval', $hashes));
    @file_put_contents(dirname(community_db_path()) . '/archive-hashes.json', json_encode($all), LOCK_EX);
    $file = archive_files_file();
    $cache = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!is_array($cache)) return;
    foreach ($hashes as $id => $md5) if (isset($cache['builds'][(string)$id])) $cache['builds'][(string)$id]['hash'] = $md5 !== '';
    @file_put_contents($file, json_encode($cache), LOCK_EX);
}

/**
 * What the site has per build id: [[game id, title, label, version, md5, hidden,
 * removed (in the trash) / purged]] from every game's downloads and removed builds.
 */
function archive_site_builds(array $games): array
{
    $out = [];
    foreach ($games as $g) {
        foreach ((array)($g['downloads'] ?? []) as $d) {
            if (!preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m)) continue;
            $out[$m[1]][] = ['game' => (string)$g['id'], 'title' => (string)$g['title'], 'label' => (string)($d['label'] ?? ''),
                'version' => (string)($d['version'] ?? ''), 'md5' => (string)($d['md5'] ?? ''), 'hidden' => !empty($d['hidden']), 'gameHidden' => game_hidden($g)];
        }
        foreach ((array)($g['removedBuilds'] ?? []) as $r) {
            $out[(string)$r['build']][] = ['game' => (string)$g['id'], 'title' => (string)$g['title'], 'removed' => true,
                'purged' => !empty($r['purged']), 'at' => (string)($r['at'] ?? ''), 'by' => (string)($r['by'] ?? ''), 'trash' => (string)($r['trash'] ?? '')];
        }
    }
    return $out;
}

/**
 * The builds in the Flash folder (flash.mare.by): [build id => true], kept 10
 * minutes in archive-flash.json; null when there is no Flash folder.
 */
function archive_flash(bool $fresh = false): ?array
{
    if (!fb_flash_enabled()) return null;
    $file = dirname(community_db_path()) . '/archive-flash.json';
    $cache = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!$fresh && is_array($cache) && ($cache['at'] ?? 0) > time() - ARCHIVE_FILES_MAX_AGE) return $cache['ids'];
    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_flash_source(), 'path' => fb_flash_path() . '/', 'only' => 'folders'], null, [], 30);
    if (fb_missing($code, $res)) $res = ['folders' => []];
    elseif ($code !== 200 || !is_array($res)) throw fb_error('Could not list the Flash folder', $code, $res);
    $ids = [];
    foreach ((array)($res['folders'] ?? []) as $n) {
        $n = (string)(is_array($n) ? ($n['name'] ?? '') : $n);
        if (preg_match('/^\d+$/', $n)) $ids[$n] = true;
    }
    @file_put_contents($file, json_encode(['at' => time(), 'ids' => $ids]), LOCK_EX);
    return $ids;
}

/** After a copy: the kept Flash list has it */
function archive_flash_mark(string $id, bool $there = true): void
{
    $file = dirname(community_db_path()) . '/archive-flash.json';
    $cache = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!is_array($cache)) return;
    if ($there) $cache['ids'][$id] = true; else unset($cache['ids'][$id]);
    @file_put_contents($file, json_encode($cache), LOCK_EX);
}

/** Is this build a Flash game (a .swf in it)? */
function archive_swf(?array $s): string
{
    foreach ((array)($s['files'] ?? []) as $f) if (fb_is_swf((string)$f['path'])) return (string)$f['path'];
    return '';
}

/** The folders in the trash: [name => modified time] */
function archive_trash(): array
{
    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => fb_trash_path() . '/', 'only' => 'folders'], null, [], 30);
    if (fb_missing($code, $res)) return [];
    if ($code !== 200 || !is_array($res)) throw fb_error('Could not list the trash', $code, $res);
    $out = [];
    foreach ((array)($res['folders'] ?? $res['items'] ?? []) as $f) {
        $name = is_array($f) ? (string)($f['name'] ?? '') : (string)$f;
        if ($name !== '') $out[$name] = is_array($f) ? (string)($f['modified'] ?? '') : '';
    }
    return $out;
}

/**
 * Deletes removed builds for good once they've been in the trash longer than
 * ARCHIVE_TRASH_DAYS (their entry stays, marked "purged", so the id is never used
 * again). Returns how many. Saves games.json when something changed.
 */
function archive_purge_old(): int
{
    $days = (int)env('ARCHIVE_TRASH_DAYS', '30');
    if ($days <= 0 || !fb_enabled()) return 0;
    $limit = gmdate('Y-m-d H:i', time() - $days * 86400);
    $data = load_content('games');
    $n = 0;
    foreach ($data['games'] as &$g) {
        foreach ((array)($g['removedBuilds'] ?? []) as $k => $r) {
            if (!empty($r['purged']) || (string)($r['at'] ?? '') === '' || strcmp((string)$r['at'], $limit) > 0) continue;
            try {
                fb_delete((string)$r['trash']);
                if (!empty($r['flashTrash']) && fb_flash_enabled()) fb_delete((string)$r['flashTrash'], fb_flash_source());
            } catch (Throwable $e) {
                error_log('archive purge: ' . $e->getMessage());
                continue;
            }
            $g['removedBuilds'][$k]['purged'] = gmdate('Y-m-d H:i');
            $n++;
        }
    }
    unset($g);
    if ($n) {
        archive_forget_unused($data);
        save_content('games', $data, 'Archive: deleted ' . $n . ' removed build' . ($n === 1 ? '' : 's') . ' for good (in the trash over ' . $days . ' days)');
    }
    return $n;
}

/**
 * The same for mod builds (their own folder, fb_collection('mods')): removed ones
 * in the trash longer than ARCHIVE_TRASH_DAYS are deleted for good; their number
 * stays noted (mods have no download counts yet, so it's never given out again).
 */
function archive_purge_old_mods(): int
{
    $days = (int)env('ARCHIVE_TRASH_DAYS', '30');
    if ($days <= 0 || !function_exists('fb_mods_enabled') || !fb_mods_enabled()) return 0;
    $limit = gmdate('Y-m-d H:i', time() - $days * 86400);
    $data = load_content('mods');
    $n = 0;
    fb_collection('mods');
    try {
        foreach ($data['mods'] as &$m) {
            foreach ((array)($m['removedBuilds'] ?? []) as $k => $r) {
                if (!empty($r['purged']) || (string)($r['at'] ?? '') === '' || strcmp((string)$r['at'], $limit) > 0) continue;
                try {
                    fb_delete((string)$r['trash']);
                } catch (Throwable $e) {
                    error_log('archive purge (mods): ' . $e->getMessage());
                    continue;
                }
                $m['removedBuilds'][$k]['purged'] = gmdate('Y-m-d H:i');
                $n++;
            }
        }
        unset($m);
    } finally {
        fb_collection('games');
    }
    if ($n) save_content('mods', $data, 'Archive: deleted ' . $n . ' removed mod build' . ($n === 1 ? '' : 's') . ' for good (in the trash over ' . $days . ' days)');
    return $n;
}

/**
 * Builds deleted for good that never had a download (a test, a failed upload)
 * are forgotten, so their build id can be given out again. Builds with
 * downloads stay noted: links and counts to their id exist out there.
 * Returns the forgotten build ids.
 */
function archive_forget_unused(array &$data): array
{
    $counts = archive_counts();
    if (!$counts) return []; // without the counts we can't tell: keep them
    $gone = [];
    foreach ($data['games'] as &$g) {
        if (empty($g['removedBuilds'])) continue;
        $keep = [];
        foreach ((array)$g['removedBuilds'] as $r) {
            if (!empty($r['purged']) && (int)($counts[(string)($r['build'] ?? '')] ?? 0) === 0) { $gone[] = (string)$r['build']; continue; }
            $keep[] = $r;
        }
        $g['removedBuilds'] = $keep ?: null;
        if ($keep === []) unset($g['removedBuilds']);
    }
    unset($g);
    return $gone;
}

/** The Trash page: forget the unused builds deleted for good before (see above) */
function archive_forget_unused_now(): array
{
    $data = load_content('games');
    $gone = archive_forget_unused($data);
    if ($gone) save_content('games', $data, 'Archive: forgot build' . (count($gone) === 1 ? ' ' : 's ') . implode(', ', $gone) . ' (deleted for good, never downloaded: the id can be used again)');
    return $gone;
}

/** File size for people */
function archive_size(int $bytes): string
{
    if ($bytes >= 1 << 30) return round($bytes / (1 << 30), 1) . ' GB';
    if ($bytes >= 1 << 20) return round($bytes / (1 << 20), 1) . ' MB';
    if ($bytes >= 1 << 10) return round($bytes / (1 << 10)) . ' KB';
    return $bytes . ' B';
}

/**
 * Mod build number => ['files' => [[path, size]], 'size' => bytes, 'primary' => file name]
 * from games.mare.by/m/files (the mods folder "m", kept 10 minutes).
 * Throws when it can't be fetched and there is no earlier copy.
 * .env (optional): ARCHIVE_MOD_FILES_URL, default https://games.mare.by/m/files ("off": not fetched)
 */
function archive_mod_files(bool $fresh = false): array
{
    $file = dirname(community_db_path()) . '/archive-mod-files.json';
    $cache = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (!$fresh && is_array($cache) && time() - (int)($cache['at'] ?? 0) < ARCHIVE_FILES_MAX_AGE) return $cache['builds'];
    $url = archive_mod_files_url();
    if (strtolower($url) === 'off') return is_array($cache) ? $cache['builds'] : [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'PonyGames (' . site_url() . ')']);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $list = is_string($body) && $code === 200 ? json_decode($body, true) : null;
    if (!is_array($list)) {
        if (is_array($cache)) return $cache['builds'];
        throw new RuntimeException('Could not get the list of mod builds from ' . $url . ' (HTTP ' . $code . ').');
    }
    $builds = [];
    foreach ($list as $b) {
        $id = (string)($b['id'] ?? '');
        if (!preg_match('/^\d+$/', $id)) continue;
        $files = [];
        foreach ((array)($b['files'] ?? []) as $f) {
            $p = (string)($f['path'] ?? '');
            if ($p === '' || $p[0] === '.') continue;
            $files[] = ['path' => $p, 'size' => (int)($f['size'] ?? 0)];
        }
        $builds[$id] = [
            'files' => $files,
            'size' => (int)($b['total_size'] ?? array_sum(array_column($files, 'size'))),
            'primary' => (string)($b['primary_file'] ?? ($files[0]['path'] ?? '')),
        ];
    }
    ksort($builds, SORT_NUMERIC);
    @file_put_contents($file, json_encode(['at' => time(), 'builds' => $builds]), LOCK_EX);
    return $builds;
}

function archive_mod_files_url(): string
{
    return env('ARCHIVE_MOD_FILES_URL', 'https://games.mare.by/m/files');
}

/** Mod build number => the downloads and removed builds of mods that have it (the same shape as archive_site_builds) */
function archive_mod_site_builds(): array
{
    $out = [];
    foreach (all_mods() as $m) {
        foreach ((array)($m['downloads'] ?? []) as $d) {
            $b = (string)($d['build'] ?? '');
            if ($b === '') $b = mod_build_from_url((string)($d['url'] ?? ''));
            if ($b === '') continue;
            $out[$b][] = ['mod' => (int)$m['id'], 'title' => (string)$m['title'], 'label' => (string)($d['label'] ?? ''), 'version' => (string)($d['version'] ?? ''),
                'md5' => (string)($d['md5'] ?? ''), 'hidden' => !empty($d['hidden']), 'modHidden' => !empty($m['hidden']), 'removed' => false];
        }
        foreach ((array)($m['removedBuilds'] ?? []) as $r) {
            if (($r['build'] ?? '') === '') continue;
            $out[(string)$r['build']][] = ['mod' => (int)$m['id'], 'title' => (string)$m['title'], 'removed' => true,
                'purged' => !empty($r['purged']), 'at' => (string)($r['at'] ?? '')];
        }
    }
    return $out;
}

/** When a kept list (archive-files.json, archive-mod-files.json) was fetched (0: never) */
function archive_files_at(string $name): int
{
    $file = dirname(community_db_path()) . '/' . basename($name);
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    return (int)($data['at'] ?? 0);
}
