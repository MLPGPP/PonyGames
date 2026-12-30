<?php
/**
 * The archive's file server (FileBrowser Quantum, e.g. https://disk.mare.of.by),
 * through its API, for uploading, hiding and removing game builds from the admin.
 *
 * Every build has its own folder named after its build id (the sheet's
 * "archive build id"), e.g. /1403/ in the source, served by games.mare.by/1403. Next to the
 * file is the hash file MLPGPPTools (MLPGPPParser `hash`) uses:
 *   .1403.in.hash = "Memory Leak Slopity Check! 67 /)\nMD5 <MD5 in capitals>"
 * A removed build goes to the trash folder (/_removed/1403/), so it can be
 * put back; a build id is never given out again.
 *
 * .env:
 *   FILEBROWSER_URL          https://disk.mare.of.by
 *   FILEBROWSER_TOKEN        an API token of a FileBrowser user that may only use the builds folder
 *   FILEBROWSER_SOURCE       the source with the builds (default "home", as in /files/home/)
 *   FILEBROWSER_BUILDS_PATH  folder with the numbered build folders within the source (default /: the source itself)
 *   FILEBROWSER_TRASH_PATH   folder for removed builds (default /_removed)
 *
 * Mods have their own folder (a source of their own, e.g. "m") with their own
 * numbers: fb_collection('mods') points everything below at it.
 *   FILEBROWSER_MODS_SOURCE      the source with the mod builds (default: the user's source "m" or "mods")
 *   FILEBROWSER_MODS_PATH        folder with the numbered mod folders within it (default /)
 *   FILEBROWSER_MODS_TRASH_PATH  folder for removed mod builds (default /_removed)
 * A mod build is downloaded from games.mare.by/m/<number> (inc/mods.php mod_build_url()).
 */

declare(strict_types=1);

const BUILD_HASH_MARKER = 'Memory Leak Slopity Check! 67 /)';

function fb_enabled(): bool
{
    return env('FILEBROWSER_URL') !== '' && env('FILEBROWSER_TOKEN') !== '';
}

/** The source with the builds: FILEBROWSER_SOURCE, or else the user's source "g" (or "home") */
/**
 * A source as set in .env: its name. A path (/srv/files/g) becomes the last
 * folder (g), FileBrowser's default name for it: reading works with the path,
 * but writing (the user's scopes) needs the name.
 */
function fb_source_name(string $set): string
{
    $set = trim($set);
    return str_contains($set, '/') ? basename(rtrim($set, '/')) : $set;
}

/** Which builds the functions below work on: 'games' (the default) or 'mods' */
function fb_collection(?string $set = null): string
{
    static $current = 'games';
    if ($set !== null) $current = $set === 'mods' ? 'mods' : 'games';
    return $current;
}

/** The source with the mod builds: FILEBROWSER_MODS_SOURCE, or else the user's source "m" (or "mods"); '' when there's none */
function fb_mods_source(): string
{
    $set = fb_source_name(env('FILEBROWSER_MODS_SOURCE'));
    $have = fb_user_sources();
    if ($set !== '') return !$have || in_array($set, $have, true) ? $set : '';
    foreach (['m', 'mods'] as $n) if (in_array($n, $have, true)) return $n;
    return '';
}

/** Can mod builds be uploaded? (the file server is set up, and has a folder for mods) */
function fb_mods_enabled(): bool
{
    return fb_enabled() && fb_mods_source() !== '';
}

function fb_source(): string
{
    if (fb_collection() === 'mods') return fb_mods_source() ?: 'm';
    $set = fb_source_name(env('FILEBROWSER_SOURCE'));
    $have = fb_user_sources();
    // a FILEBROWSER_SOURCE the user doesn't have (e.g. "home" from before) is passed over
    if ($set !== '' && (!$have || in_array($set, $have, true))) return $set;
    foreach (['g', 'home'] as $n) if (in_array($n, $have, true)) return $n;
    return $have && count($have) === 1 ? $have[0] : 'g';
}

/**
 * The folder with the numbered build folders, within the source: '' when the
 * source itself is that folder (the default), else like '/g'. Paths are built as
 * fb_builds_path() . '/' . $id, so the root gives '/1403'.
 */
function fb_builds_path(): string
{
    if (fb_collection() === 'mods') return rtrim('/' . trim(env('FILEBROWSER_MODS_PATH', '/'), '/'), '/');
    return rtrim('/' . trim(env('FILEBROWSER_BUILDS_PATH', '/'), '/'), '/');
}

function fb_trash_path(): string
{
    if (fb_collection() === 'mods') return rtrim('/' . trim(env('FILEBROWSER_MODS_TRASH_PATH', '/_removed'), '/'), '/');
    return rtrim('/' . trim(env('FILEBROWSER_TRASH_PATH', '/_removed'), '/'), '/');
}

/** A folder for people: '/' for the root */
function fb_show_path(string $path): string
{
    return $path === '' ? '/' : $path;
}

/** "This folder isn't there" (FileBrowser says 404, or 500 with "no such file") */
function fb_missing(int $code, $res): bool
{
    return $code === 404 || ($code === 500 && stripos(is_array($res) ? json_encode($res) : (string)$res, 'no such file') !== false);
}

/**
 * One API call. $body: a string (sent as is), a resource (streamed) or null.
 * Returns [HTTP code, decoded JSON or the raw text]. Throws when the server can't be reached.
 */
function fb_call(string $method, string $endpoint, array $query = [], $body = null, array $headers = [], int $timeout = 120): array
{
    if (!fb_enabled()) throw new RuntimeException('The file server is not set up (FILEBROWSER_URL and FILEBROWSER_TOKEN in .env).');
    $url = rtrim(env('FILEBROWSER_URL'), '/') . $endpoint . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
        // "Expect:" off: curl would wait up to a second before sending each piece
        CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . env('FILEBROWSER_TOKEN'), 'Expect:'], $headers),
    ];
    if (is_string($body)) $opts[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $opts);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) throw new RuntimeException('The file server could not be reached: ' . $err);
    $json = json_decode((string)$out, true);
    return [$code, $json ?? $out];
}

function fb_error(string $what, int $code, $answer): RuntimeException
{
    $msg = is_array($answer) ? (string)($answer['message'] ?? $answer['error'] ?? '') : trim(strip_tags((string)$answer));
    $hint = match (true) {
        in_array($code, [403, 404], true) && preg_match('/scope not found|source \S+ not found/i', is_array($answer) ? json_encode($answer) : (string)$answer)
            => ' (the FileBrowser user has no source called "' . fb_source() . '"; its sources: ' . (implode(', ', fb_user_sources()) ?: 'unknown') . '. Set FILEBROWSER_SOURCE in .env, or leave it empty)',
        $code === 401, $code === 403 => ' (is FILEBROWSER_TOKEN right, and may that user write in the builds folder?)',
        $code === 404 => ' (is FILEBROWSER_SOURCE / FILEBROWSER_BUILDS_PATH right?)',
        $code === 409 => ' (it already exists)',
        default => '',
    };
    return new RuntimeException($what . ': HTTP ' . $code . $hint . ($msg !== '' ? ' ' . mb_substr($msg, 0, 200) : ''));
}

/** The numbered folders in a folder of the file server */
function fb_numbered_folders(string $path): array
{
    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => $path . '/', 'only' => 'folders'], null, [], 30);
    if (fb_missing($code, $res)) return [];
    if ($code !== 200 || !is_array($res)) throw fb_error('Could not list ' . $path, $code, $res);
    $names = $res['folders'] ?? array_column((array)($res['items'] ?? []), 'name');
    $ids = [];
    foreach ((array)$names as $n) {
        $n = is_array($n) ? (string)($n['name'] ?? '') : (string)$n;
        if (preg_match('/^\d+$/', $n)) $ids[] = (int)$n;
    }
    return $ids;
}

/**
 * The next free build id: one more than the highest id in the builds folder,
 * the trash, and every archive link on the site (an id is never used twice).
 */
function fb_next_build_id(array $games): int
{
    return fb_next_build_id_why($games)[0];
}

/** The next build id, and what holds the one before it: [id, why] */
function fb_next_build_id_why(array $games, bool $listBuilds = true): array
{
    $max = -1; // nothing yet: the first build is 0 (as with games and Flash)
    $why = '';
    $see = function (int $n, string $what) use (&$max, &$why): void { if ($n < 0) return; if ($n > $max) { $max = $n; $why = $what; } elseif ($n === $max && $why === '') $why = $what; };
    if ($listBuilds) {
        $folders = fb_numbered_folders(fb_builds_path());
        foreach ($folders as $n) $see((int)$n, 'a folder in the builds folder');
        if ($folders) fb_note_build_id(max($folders)); // so a quick upload start knows it too
    }
    else $see(fb_last_build_id(), 'the last build id given out');
    foreach (fb_numbered_folders(fb_trash_path()) as $n) $see((int)$n, 'a folder in the trash');
    foreach ($games as $g) {
        $t = '"' . ($g['title'] ?? '?') . '" (#' . ($g['id'] ?? '?') . ')';
        foreach ((array)($g['downloads'] ?? []) as $d) {
            $url = (string)($d['url'] ?? '');
            if (fb_collection() === 'mods' ? preg_match('#games\.mare\.by/m/(\d+)$#', $url, $m) : preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', $url, $m)) $see((int)$m[1], 'a download of ' . $t);
            if (isset($d['build']) && is_numeric($d['build'])) $see((int)$d['build'], 'a download of ' . $t);
        }
        foreach ((array)($g['removedBuilds'] ?? []) as $r) {
            if (isset($r['build']) && is_numeric($r['build'])) $see((int)$r['build'], 'a removed build of ' . $t . (!empty($r['purged']) ? ', deleted for good (Archive → Trash can forget it)' : ', in the trash'));
        }
    }
    return [$max + 1, $max >= 0 ? $max . ' is ' . $why : ''];
}

/** The last build id this site gave out, per collection (kept in build-ids.json) */
function fb_last_build_id(): int
{
    $file = dirname(community_db_path()) . '/build-ids.json';
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    return (int)($data[fb_collection()] ?? -1); // -1: none given out yet
}

function fb_note_build_id(int $id): void
{
    $file = dirname(community_db_path()) . '/build-ids.json';
    $data = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    if ($id > (int)($data[fb_collection()] ?? -1)) {
        $data[fb_collection()] = $id;
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }
}

/** Is there a folder with this name in the builds folder? (one small request) */
function fb_build_folder_exists(int $id): bool
{
    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => fb_builds_path() . '/' . $id . '/', 'only' => 'folders'], null, [], 20);
    if (fb_missing($code, $res)) return false;
    if ($code !== 200) throw fb_error('Could not look at folder ' . $id, $code, $res);
    return true;
}

/**
 * Is build <id> on the archive? Asked the archive itself (games.mare.by/<id>, or
 * games.mare.by/m/<id> for mods) with one quick HEAD request, not over the slow line
 * to FileBrowser. true / false, or null when the archive didn't give a clear answer.
 */
function archive_build_exists(int $id): ?bool
{
    $url = 'https://games.mare.by/' . (fb_collection() === 'mods' ? 'm/' : '') . $id;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10, CURLOPT_USERAGENT => 'PonyGames (' . site_url() . ')']);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 404) return false;
    if ($code >= 200 && $code < 400) return true;
    return null;
}

/** The highest build number in the archive's own list (games.mare.by/files or /m/files), when the site has a copy of it */
function archive_listed_max(): int
{
    $file = dirname(community_db_path()) . (fb_collection() === 'mods' ? '/archive-mod-files.json' : '/archive-files.json');
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $ids = array_map('intval', array_keys((array)($data['builds'] ?? [])));
    return $ids ? max($ids) : -1;
}

/**
 * A new build folder, quickly: without listing the whole builds folder (thousands of
 * folders over a slow line to FileBrowser). The next id after everything on the site,
 * the trash, the archive's list and the last id given out; then the archive API
 * (games.mare.by) is asked whether that number is free, and if it's taken, the next.
 * When the archive can't tell (it doesn't answer 404 for a number that can't exist),
 * the whole builds folder is listed, as before: slower, but sure. Returns the build id.
 */
function fb_new_build_folder(array $items): int
{
    $file = dirname(community_db_path()) . '/build-ids.json';
    $data = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    $key = 'archiveCheck';
    $ok = $data[$key] ?? null;
    if ($ok === null || time() - (int)($data[$key . 'At'] ?? 0) > 3600) {
        $ok = archive_build_exists(999999999) === false;
        $data[$key] = $ok;
        $data[$key . 'At'] = time();
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }
    $build = max(fb_next_build_id_why($items, !$ok)[0], archive_listed_max() + 1);
    for ($try = 0; ; $try++) {
        if ($try >= 50) throw new RuntimeException('Could not find a free build id after ' . $build . '.');
        if ($ok && archive_build_exists($build) !== false) { $build++; continue; } // taken (or no clear answer: don't risk it)
        try { fb_make_folder(fb_builds_path() . '/' . $build); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(), '409')) throw $e; $build++; continue; }
        // never use a folder that already holds files (FileBrowser may "make" a folder that is there)
        if (fb_files(fb_builds_path() . '/' . $build)) { $build++; continue; }
        break;
    }
    fb_note_build_id($build);
    return $build;
}

function fb_make_folder(string $path, ?string $source = null): void
{
    [$code, $res] = fb_call('POST', '/api/resources', ['source' => $source ?? fb_source(), 'path' => rtrim($path, '/') . '/', 'isDir' => 'true'], '', [], 30);
    if ($code !== 200) throw fb_error('Could not make folder ' . $path, $code, $res);
}

/** A safe file name for the file server */
function fb_file_name(string $name): string
{
    $name = preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/', '_', basename(str_replace('\\', '/', $name)));
    $name = trim((string)$name, " .");
    return $name === '' ? 'game.zip' : mb_substr($name, 0, 180);
}

/** The (not hidden) files in a folder */
function fb_files(string $path): array
{
    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => rtrim($path, '/') . '/', 'only' => 'files'], null, [], 30);
    if (fb_missing($code, $res)) return [];
    if ($code !== 200 || !is_array($res)) throw fb_error('Could not list ' . $path, $code, $res);
    $names = $res['files'] ?? array_column((array)($res['items'] ?? []), 'name');
    return array_values(array_map(fn($n) => is_array($n) ? (string)($n['name'] ?? '') : (string)$n, (array)$names));
}

/** Sends one piece of a file. $override: a file with that name may be replaced (when it's complete). */
function fb_upload_chunk(string $path, int $offset, int $total, string $session, string $chunk, bool $override = false): array
{
    [$code, $res] = fb_call('POST', '/api/resources', ['source' => fb_source(), 'path' => $path] + ($override ? ['override' => 'true'] : []), $chunk, [
        'Content-Type: application/octet-stream',
        'X-File-Chunk-Offset: ' . $offset,
        'X-File-Total-Size: ' . $total,
        'X-File-Upload-Session: ' . $session,
    ], 300);
    if ($code !== 200) throw fb_error('Upload failed', $code, $res);
    return is_array($res) ? $res : [];
}

/** The MD5 of a file, worked out on the file server (in capitals, like MLPGPPTools) */
function fb_md5(string $path): string
{
    [$code, $res] = fb_call('GET', '/api/resources', ['source' => fb_source(), 'path' => $path, 'checksum' => 'md5'], null, [], 600);
    if ($code !== 200 || !is_array($res)) throw fb_error('Could not get the MD5', $code, $res);
    $md5 = (string)($res['checksums']['md5'] ?? $res['md5'] ?? '');
    if (!preg_match('/^[0-9a-f]{32}$/i', $md5)) throw new RuntimeException('The file server gave no MD5 (is it an older FileBrowser Quantum?)');
    return strtoupper($md5);
}

/** Writes a small text file */
function fb_write_text(string $path, string $text): void
{
    [$code, $res] = fb_call('POST', '/api/resources', ['source' => fb_source(), 'path' => $path, 'override' => 'true'], $text, ['Content-Type: text/plain'], 30);
    if ($code !== 200) throw fb_error('Could not write ' . basename($path), $code, $res);
}

/** The hash file of a build, in the format of MLPGPPTools */
function fb_write_hash(int $build, string $md5): void
{
    fb_write_text(fb_builds_path() . '/' . $build . '/.' . $build . '.in.hash', BUILD_HASH_MARKER . "\nMd5 " . strtoupper($md5) . "\n");
}

/**
 * Reads a build's .<id>.in.hash (FileBrowser reads hidden files too):
 * the MD5 in it (uppercase), '' when it isn't there, 'invalid' when it isn't a hash file
 */
function fb_read_hash(int $build): string
{
    [$code, $res] = fb_call('GET', '/api/resources', ['source' => fb_source(), 'path' => fb_builds_path() . '/' . $build . '/.' . $build . '.in.hash', 'content' => 'true'], null, [], 30);
    if (fb_missing($code, $res)) return '';
    if ($code !== 200 || !is_array($res)) throw fb_error('Could not read the hash file of build ' . $build, $code, $res);
    return fb_parse_hash((string)($res['content'] ?? ''));
}

/** Reads many builds' hash files at once (in parallel): [id => MD5, '' (none), 'invalid' or 'error: …'] */
function fb_read_hashes(array $ids, int $parallel = 16): array
{
    $out = [];
    $base = rtrim(env('FILEBROWSER_URL'), '/') . '/api/resources?';
    $mh = curl_multi_init();
    $queue = array_values(array_map('intval', $ids));
    $running = [];
    $add = function () use (&$queue, &$running, $mh, $base): void {
        $id = array_shift($queue);
        $ch = curl_init($base . http_build_query(['source' => fb_source(), 'path' => fb_builds_path() . '/' . $id . '/.' . $id . '.in.hash', 'content' => 'true'], '', '&', PHP_QUERY_RFC3986));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . env('FILEBROWSER_TOKEN')]]);
        curl_multi_add_handle($mh, $ch);
        $running[(int)$ch] = [$ch, $id];
    };
    while ($queue && count($running) < $parallel) $add();
    do {
        curl_multi_exec($mh, $active);
        if (curl_multi_select($mh, 1.0) === -1) usleep(20000);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            [, $id] = $running[(int)$ch];
            unset($running[(int)$ch]);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $body = curl_multi_getcontent($ch);
            $res = json_decode((string)$body, true) ?? $body;
            if ($info['result'] !== CURLE_OK) $out[(string)$id] = 'error: ' . curl_error($ch);
            elseif (fb_missing($code, $res)) $out[(string)$id] = '';
            elseif ($code !== 200 || !is_array($res)) $out[(string)$id] = 'error: HTTP ' . $code;
            else $out[(string)$id] = fb_parse_hash((string)($res['content'] ?? ''));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($queue) $add();
        }
    } while ($running);
    curl_multi_close($mh);
    return $out;
}

/** The MD5 in a hash file's text (uppercase), or 'invalid' */
function fb_parse_hash(string $text): string
{
    $lines = preg_split('/\r?\n/', trim($text));
    if (trim((string)($lines[0] ?? '')) !== BUILD_HASH_MARKER) return 'invalid';
    foreach (array_slice($lines, 1) as $l) {
        if (preg_match('/^md5\s+([0-9a-f]{32})\s*$/i', trim($l), $m)) return strtoupper($m[1]);
    }
    return 'invalid';
}

function fb_move(string $from, string $to, ?string $source = null): void
{
    fb_patch('move', $source ?? fb_source(), $from, $source ?? fb_source(), $to, false);
}

/** Move or copy (also from one source to another) */
function fb_patch(string $action, string $fromSource, string $from, string $toSource, string $to, bool $overwrite): void
{
    $body = json_encode(['action' => $action, 'overwrite' => $overwrite, 'items' => [['fromSource' => $fromSource, 'fromPath' => $from, 'toSource' => $toSource, 'toPath' => $to]]]);
    [$code, $res] = fb_call('PATCH', '/api/resources', [], $body, ['Content-Type: application/json'], 600);
    if ($code !== 200 || !empty($res['failed'])) throw fb_error('Could not ' . $action . ' ' . $from, $code, is_array($res) && !empty($res['failed']) ? ($res['failed'][0]['message'] ?? 'failed') : $res);
}

function fb_delete(string $path, ?string $source = null): void
{
    [$code, $res] = fb_call('DELETE', '/api/resources', ['source' => $source ?? fb_source(), 'path' => $path], null, [], 60);
    if ($code !== 200 && !fb_missing($code, $res)) throw fb_error('Could not delete ' . $path, $code, $res);
}

/**
 * Moves a build to the trash (the same id in there gets the time added). A game build's copy in the
 * Flash folder goes along, to the Flash folder's trash under the same name ($flashTrash: where, or '').
 */
function fb_trash_build(int $build, ?string &$flashTrash = null): string
{
    $flashTrash = '';
    try { fb_make_folder(fb_trash_path()); } catch (Throwable $e) { /* already there */ }
    $to = fb_trash_path() . '/' . $build;
    if (in_array($build, fb_numbered_folders(fb_trash_path()), true)) $to .= '-' . gmdate('YmdHis');
    fb_move(fb_builds_path() . '/' . $build, $to);
    if (fb_collection() === 'games') {
        try {
            $flashTrash = fb_flash_trash($build, basename($to));
            if ($flashTrash !== '' && function_exists('archive_flash_mark')) archive_flash_mark((string)$build, false);
        } catch (Throwable $e) {
            error_log('flash trash ' . $build . ': ' . $e->getMessage());
        }
    }
    return $to;
}

/* ---------- the Flash folder (flash.mare.by) ----------
 * A .swf build is also copied to the Flash folder as
 * <build id>/game.swf, which flash.mare.by/g?id=<build id> plays. That folder
 * is its own source in FileBrowser, reached with the same user (the API token):
 *   FILEBROWSER_FLASH_SOURCE  the source's name; empty = found by itself: the
 *                             user's source called "f" or "flash" ("off" = no Flash copies)
 *   FILEBROWSER_FLASH_PATH    the folder within that source (default /: the source itself)
 */

/** The sources the API token's user can use (names) */
function fb_user_sources(): array
{
    static $names = null;
    if ($names !== null) return $names;
    $names = [];
    if (!fb_enabled()) return $names;
    $cache = dirname(community_db_path()) . '/filebrowser-sources.json';
    if (is_file($cache) && filemtime($cache) > time() - 600) {
        $names = (array)json_decode((string)file_get_contents($cache), true);
        return $names;
    }
    try {
        [$code, $res] = fb_call('GET', '/api/users', ['username' => 'self'], null, [], 15);
    } catch (Throwable $e) {
        return $names;
    }
    if ($code === 200 && is_array($res)) {
        // scopes as a list ([{"name": "g", "scope": "/"}]) or as a map ({"g": "/"})
        foreach ((array)($res['scopes'] ?? []) as $k => $s) {
            $n = is_array($s) ? (string)($s['name'] ?? $s['source'] ?? $s['sourceName'] ?? '') : (is_string($k) ? $k : '');
            if ($n !== '') $names[] = $n;
        }
    }
    if (!$names) {
        // older/other versions: the sources the server has
        try {
            [$code, $res] = fb_call('GET', '/api/settings/sources', [], null, [], 15);
            if ($code === 200 && is_array($res)) foreach ($res as $k => $v) $names[] = is_string($k) ? $k : (string)($v['name'] ?? '');
        } catch (Throwable $e) { /* not reachable */ }
    }
    $names = array_values(array_unique(array_filter($names, fn($n) => $n !== '')));
    if ($names) @file_put_contents($cache, json_encode($names));
    return $names;
}

function fb_flash_source(): string
{
    $set = fb_source_name(env('FILEBROWSER_FLASH_SOURCE'));
    if (strtolower($set) === 'off') return '';
    if ($set !== '') return $set;
    foreach (fb_user_sources() as $n) if (in_array(strtolower($n), ['f', 'flash'], true)) return $n;
    return '';
}

function fb_flash_enabled(): bool
{
    return fb_enabled() && fb_flash_source() !== '';
}

function fb_flash_path(): string
{
    return rtrim('/' . trim(env('FILEBROWSER_FLASH_PATH', '/'), '/'), '/');
}

/** Is this file a Flash game? */
function fb_is_swf(string $name): bool
{
    return strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'swf';
}

/** Copies a build's .swf to <Flash folder>/<id>/game.swf (an older game.swf there is replaced) */
function fb_flash_copy(int $build, string $file): void
{
    $dir = fb_flash_path() . '/' . $build;
    try { fb_make_folder($dir, fb_flash_source()); } catch (Throwable $e) { if (!str_contains($e->getMessage(), '409')) throw $e; }
    fb_patch('copy', fb_source(), fb_builds_path() . '/' . $build . '/' . $file, fb_flash_source(), $dir . '/game.swf', true);
}

/** Does the Flash folder have this build? */
function fb_flash_has(int $build): bool
{
    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_flash_source(), 'path' => fb_flash_path() . '/', 'only' => 'folders'], null, [], 30);
    if (fb_missing($code, $res)) return false;
    if ($code !== 200 || !is_array($res)) throw fb_error('Could not list the Flash folder', $code, $res);
    foreach ((array)($res['folders'] ?? []) as $n) if ((string)(is_array($n) ? ($n['name'] ?? '') : $n) === (string)$build) return true;
    return false;
}

/**
 * Moves a build's Flash copy to the Flash folder's trash, as $name (the name its build got in the builds
 * trash, so putting back and deleting for good find it); returns where (or '' when it has none)
 */
function fb_flash_trash(int $build, string $name = ''): string
{
    if (!fb_flash_enabled() || !fb_flash_has($build)) return '';
    $trash = fb_flash_trash_path();
    try { fb_make_folder($trash, fb_flash_source()); } catch (Throwable $e) { /* already there */ }
    $name = $name !== '' ? basename($name) : $build . '-' . gmdate('YmdHis');
    if (in_array($name, fb_flash_trash_names(), true)) $name .= '-' . gmdate('YmdHis');
    $to = $trash . '/' . $name;
    fb_move(fb_flash_path() . '/' . $build, $to, fb_flash_source());
    return $to;
}

function fb_flash_trash_path(): string
{
    return fb_flash_path() . '/_removed';
}

/** The folder names in the Flash folder's trash */
function fb_flash_trash_names(): array
{
    if (!fb_flash_enabled()) return [];
    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_flash_source(), 'path' => fb_flash_trash_path() . '/', 'only' => 'folders'], null, [], 30);
    if (fb_missing($code, $res)) return [];
    if ($code !== 200 || !is_array($res)) throw fb_error('Could not list the Flash folder\'s trash', $code, $res);
    $names = $res['folders'] ?? array_column((array)($res['items'] ?? []), 'name');
    return array_values(array_map(fn($n) => is_array($n) ? (string)($n['name'] ?? '') : (string)$n, (array)$names));
}

/** A build put back from the trash (its trash folder $folder): its Flash copy, if it has one there, goes back too */
function fb_flash_restore(string $folder, int $build): bool
{
    $folder = basename($folder);
    if (!fb_flash_enabled() || !in_array($folder, fb_flash_trash_names(), true) || fb_flash_has($build)) return false;
    fb_move(fb_flash_trash_path() . '/' . $folder, fb_flash_path() . '/' . $build, fb_flash_source());
    if (function_exists('archive_flash_mark')) archive_flash_mark((string)$build);
    return true;
}

/** A build deleted for good from the trash (its trash folder $folder): its Flash copy there goes too */
function fb_flash_trash_delete(string $folder): void
{
    $folder = basename($folder);
    if ($folder === '' || $folder === '.' || $folder === '..' || !fb_flash_enabled()) return;
    fb_delete(fb_flash_trash_path() . '/' . $folder, fb_flash_source()); // not there: fine
}

/** The size of one upload piece: below PHP's (post_max_size, memory_limit) and nginx's usual limits */
function fb_chunk_size(): int
{
    $bytes = function (string $v): int {
        $v = trim($v);
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    };
    $limit = 32 << 20;
    $post = $bytes((string)ini_get('post_max_size'));
    if ($post > 0) $limit = min($limit, $post - (256 << 10));
    $mem = $bytes((string)ini_get('memory_limit'));
    if ($mem > 0) $limit = min($limit, intdiv($mem, 4));
    return max(1 << 20, $limit);
}

/** Write test (Archive → Check): $n files of $bytes uploaded at the same time; returns the seconds it took */
function fb_upload_parallel_test(string $dir, int $n, int $bytes): float
{
    $mh = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < $n; $i++) {
        $data = random_bytes($bytes);
        $url = rtrim(env('FILEBROWSER_URL'), '/') . '/api/resources?' . http_build_query(['source' => fb_source(), 'path' => $dir . '/par' . $i . '.bin'], '', '&', PHP_QUERY_RFC3986);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 300,
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . env('FILEBROWSER_TOKEN'), 'Expect:', 'Content-Type: application/octet-stream',
                'X-File-Chunk-Offset: 0', 'X-File-Total-Size: ' . $bytes, 'X-File-Upload-Session: pgpar' . bin2hex(random_bytes(8))],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    $t = microtime(true);
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);
    $secs = microtime(true) - $t;
    foreach ($handles as $ch) {
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $ch);
        if ($code !== 200) throw new RuntimeException('a piece got HTTP ' . $code);
    }
    curl_multi_close($mh);
    return $secs;
}

