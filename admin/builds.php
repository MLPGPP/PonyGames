<?php
/**
 * Game builds on the archive's file server (inc/filebrowser.php), for the
 * download rows in /admin/games.php. Answers JSON.
 *
 *   POST action=start   {game, name, size, build?} -> {token, build, chunk}  reserves a new build id (its folder),
 *                                                     or, with build: a new file for that existing build
 *                                                     (the old file is deleted once the new one is complete)
 *   POST action=chunk   body = one piece of the file, headers X-Upload-Token, X-Upload-Offset -> {offset, complete}
 *   POST action=finish  {token}                    -> {build, md5, url, file}  MD5 + hash file
 *   POST action=abort   {token}                    -> {ok}                    removes the half-uploaded build
 *   POST action=remove  {game, build}              -> {ok}   build to the trash, download off the site (owner/admin)
 *   POST action=restore {game, build}              -> {ok}   back from the trash (owner/admin)
 *   POST action=purge   {trash, game?, build?}     -> {ok}   deletes a folder in the trash for good (owner/admin)
 *   POST action=restore-folder {trash}             -> {ok}   puts a trash folder no game knows back (owner/admin)
 *   POST action=probe   body = test bytes          -> {bytes}  only measures what arrived (Archive → Check)
 *   POST action=selftest {}                        -> {steps, ok}  writes, checks and deletes a test file (owner/admin)
 *   POST action=md5-next {}                        -> {done, failed, left}  the next builds without MD5:
 *        the file server works it out, the hash file is written, the downloads (and so the sheet) get it
 *
 * start, remove, restore and purge take collection: "mods" for the builds of
 * mods (admin/mods.php): their own folder and numbers (inc/filebrowser.php
 * fb_collection), "game" is then the mod's id, and the link is mod_build_url().
 *
 * Every request needs the admin's CSRF token in the X-CSRF header. The file
 * goes through this server piece by piece (each piece straight on to the file
 * server), so nothing big is kept here and Cloudflare's 100 MB limit is no problem.
 */

declare(strict_types=1);
require __DIR__ . '/../inc/screenshots.php'; // content.php (games.json)
require __DIR__ . '/../inc/admin_ui.php';
require_once __DIR__ . '/../inc/filebrowser.php';
require_once __DIR__ . '/../inc/archive_files.php';
require_once __DIR__ . '/../inc/mods.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

admin_session();
if (admin_role() === '') out(['error' => 'Log in to the admin again.'], 403);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['error' => 'POST only'], 405);
if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_SERVER['HTTP_X_CSRF'] ?? ''))) out(['error' => 'The page is too old: reload it.'], 403);
$action = (string)($_GET['action'] ?? '');
if ($action === 'probe') {
    // Archive → Check: does a piece of upload size get through Cloudflare, nginx and PHP? (nothing is kept)
    session_write_close();
    $n = strlen((string)file_get_contents('php://input'));
    out(['bytes' => $n, 'expected' => (int)($_SERVER['HTTP_X_PROBE_SIZE'] ?? 0), 'chunk' => fb_chunk_size()]);
}
if (!fb_enabled()) out(['error' => 'Uploading builds is not set up yet (FILEBROWSER_URL and FILEBROWSER_TOKEN in .env).'], 400);
$in = $action === 'chunk' ? [] : (json_decode((string)file_get_contents('php://input'), true) ?: []);

// games or mods: from the request, or (for the pieces of an upload) from the upload
$upload = $_SESSION['build_uploads'][$action === 'chunk' ? (string)($_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '') : (string)($in['token'] ?? '')] ?? null;
$mods = (($upload['collection'] ?? $in['collection'] ?? '') === 'mods');
fb_collection($mods ? 'mods' : 'games');
if ($mods && !fb_mods_enabled()) out(['error' => 'The file server has no folder for mods yet: make a source called "m" for the FileBrowser user (or set FILEBROWSER_MODS_SOURCE in .env).'], 400);
$kind = $mods ? 'mod' : 'game';
/** Where a running upload notes how far its pieces got (for 'status') */
function upload_progress_file(string $token): string
{
    $dir = dirname(community_db_path()) . '/upload-progress';
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    foreach (glob($dir . '/*.json') ?: [] as $f) if (filemtime($f) < time() - 86400) @unlink($f);
    return $dir . '/' . hash('sha256', $token) . '.json';
}
/** The download link of a build */
$buildUrl = fn($id) => $mods ? mod_build_url($id) : 'https://games.mare.by/' . $id;
/** The mod or game an upload is for, as Discord shows it */
$whose = fn(string $id) => $id === 'new' ? 'A new ' . $kind . ' (not saved yet)' : ($mods ? 'Mod: ' . ((array_values(array_filter(all_mods(), fn($m) => (string)$m['id'] === $id))[0]['title'] ?? '#' . $id)) : discord_game($id));



try {
    switch ($action) {
        case 'start':
            $gid = (string)($in['game'] ?? '');
            $size = (int)($in['size'] ?? 0);
            $name = fb_file_name((string)($in['name'] ?? ''));
            // "new": the editor of a game or mod that isn't saved yet (the row is filled in; saving it keeps the build)
            if ($gid !== 'new' && ($mods ? !in_array($gid, array_map(fn($m) => (string)$m['id'], all_mods()), true) : !find_game($gid))) out(['error' => 'Unknown ' . $kind . '.'], 400);
            if ($size <= 0) out(['error' => 'That file is empty.'], 400);
            $replace = (string)($in['build'] ?? '');
            $old = [];
            if ($replace !== '') {
                // a new file for an existing build: same folder, same id
                if (!preg_match('/^\d+$/', $replace) || !(archive_build_exists((int)$replace) ?? fb_build_folder_exists((int)$replace))) {
                    out(['error' => 'Build ' . $replace . ' is not on the file server; clear its build id to upload as a new build.'], 400);
                }
                $build = (int)$replace;
                $old = fb_files(fb_builds_path() . '/' . $build);
            } else {
                // the next free build id; when someone else just took it, the one after
                $build = fb_new_build_folder($mods ? all_mods() : all_games());
            }
            $token = bin2hex(random_bytes(16));
            // a new file for a build first goes in under a hidden name: the old one stays until the new one is checked
            $tmp = $replace !== '' ? '.uploading-' . substr($token, 0, 8) . '-' . $name : $name;
            $_SESSION['build_uploads'][$token] = ['build' => $build, 'game' => $gid, 'name' => $name, 'tmp' => $tmp, 'size' => $size, 'session' => 'pg' . bin2hex(random_bytes(12)), 'at' => time(),
                'replace' => $replace !== '', 'old' => $old, 'collection' => $mods ? 'mods' : 'games'];
            out(['token' => $token, 'build' => $build, 'chunk' => fb_chunk_size()]);

        case 'chunk':
            $up = $_SESSION['build_uploads'][(string)($_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '')] ?? null;
            session_write_close(); // other admin pages don't wait for this piece
            if (!$up) out(['error' => 'This upload is unknown or too old: start again.'], 400);
            $offset = (int)($_SERVER['HTTP_X_UPLOAD_OFFSET'] ?? -1);
            $piece = (string)file_get_contents('php://input');
            if ($piece === '') out(['error' => 'This piece arrived empty (is it bigger than the server allows?).'], 400);
            if ($offset < 0 || $offset + strlen($piece) > $up['size']) out(['error' => 'This piece does not fit in the file.'], 400);
            @set_time_limit(1800);
            ignore_user_abort(true); // when Cloudflare gives up after 100 s, the piece still goes on to the file server
            $progress = upload_progress_file((string)($_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? ''));
            @file_put_contents($progress, json_encode(['busy' => [$offset, $offset + strlen($piece)], 'at' => time()] + (json_decode((string)@file_get_contents($progress), true) ?: [])), LOCK_EX);
            try {
                $res = fb_upload_chunk(fb_builds_path() . '/' . $up['build'] . '/' . ($up['tmp'] ?? $up['name']), $offset, $up['size'], $up['session'], $piece, !empty($up['replace']));
            } catch (Throwable $e) {
                @file_put_contents($progress, json_encode(['error' => $e->getMessage(), 'at' => time()] + (json_decode((string)@file_get_contents($progress), true) ?: [])), LOCK_EX);
                throw $e;
            }
            $reached = (int)($res['offset'] ?? $offset + strlen($piece));
            @file_put_contents($progress, json_encode(['done' => max($reached, $offset + strlen($piece)), 'at' => time()]), LOCK_EX);
            out(['offset' => $reached, 'complete' => !empty($res['complete'])]);

        case 'status':
            // a piece whose answer didn't come back (Cloudflare stops waiting after 100 s): did it arrive?
            $token = (string)($in['token'] ?? '');
            $p = json_decode((string)@file_get_contents(upload_progress_file($token)), true) ?: [];
            if (isset($p['finished'])) out(['done' => 0, 'finished' => $p['finished'], 'error' => null]); // 'finish' is done: its answer
            if (!isset($_SESSION['build_uploads'][$token])) out(['error' => 'This upload is unknown or too old.'], 400);
            session_write_close();
            out(['done' => (int)($p['done'] ?? 0), 'busy' => $p['busy'] ?? null, 'error' => null, 'failed' => $p['error'] ?? null]);

        case 'finish':
            $token = (string)($in['token'] ?? '');
            $up = $_SESSION['build_uploads'][$token] ?? null;
            // The MD5 of a big file can take longer than nginx and Cloudflare wait (504): the work goes on here
            // and its answer is kept with the upload's progress, where the page asks for it ('status').
            $progress = upload_progress_file($token);
            $p = json_decode((string)@file_get_contents($progress), true) ?: [];
            if (isset($p['finished'])) out((array)$p['finished']['data'], (int)$p['finished']['code']); // asked again: the answer
            if (!$up) out(['error' => 'This upload is unknown or too old.'], 400);
            session_write_close(); // other admin pages don't wait for this
            ignore_user_abort(true);
            @set_time_limit(900);
            @file_put_contents($progress, json_encode(['finishing' => time(), 'at' => time()] + $p), LOCK_EX);
            $finishOut = function (array $data, int $code = 200) use ($token, $progress): never {
                @session_start(); // the upload is done with: forget its token
                unset($_SESSION['build_uploads'][$token]);
                session_write_close();
                @file_put_contents($progress, json_encode(['finished' => ['data' => $data, 'code' => $code], 'at' => time()]), LOCK_EX);
                out($data, $code);
            };
            try {
                $dir = fb_builds_path() . '/' . $up['build'];
                $tmp = $dir . '/' . ($up['tmp'] ?? $up['name']);
                $md5 = fb_md5($tmp);
                // did it arrive whole? the MD5 the browser worked out of the file on the uploader's computer
                // (FileBrowser's sizes are rounded to disk blocks, so the MD5 is the check)
                $theirs = strtoupper(trim((string)($in['md5'] ?? '')));
                $broken = [];
                if ($theirs !== '' && $theirs !== $md5) $broken[] = 'MD5 on the server ' . $md5 . ', on your computer ' . $theirs;
                if ($broken) {
                    // broken on the way: throw it away (a replaced build keeps its old file)
                    if (empty($up['replace']) && !array_diff(fb_files($dir), [$up['tmp'] ?? $up['name'], $up['name']])) fb_delete($dir); else fb_delete($tmp);
                    $finishOut(['error' => 'The upload arrived broken (' . implode(', ', $broken) . '), so it was thrown away'
                        . (empty($up['replace']) ? '' : ' and build ' . $up['build'] . ' keeps its old file') . '. Please upload it again.'], 422);
                }
                if (!empty($up['replace'])) {
                    // the new file is checked: the build's old file(s) go, and the new one gets its name
                    foreach (fb_files($dir) as $f) {
                        if ($f !== ($up['tmp'] ?? $up['name'])) fb_delete($dir . '/' . $f);
                    }
                    if (($up['tmp'] ?? $up['name']) !== $up['name']) fb_move($tmp, $dir . '/' . $up['name']);
                }
                fb_write_hash($up['build'], $md5);
                if (!$mods) archive_files_mark_hash([(string)$up['build'] => $md5]);
                // a Flash game: also <Flash folder>/<id>/game.swf for flash.mare.by
                $flash = null;
                $flashNote = '';
                if (!$mods && fb_is_swf($up['name'])) {
                    if (fb_flash_enabled()) {
                        fb_flash_copy((int)$up['build'], $up['name']);
                        archive_flash_mark((string)$up['build']);
                        $flash = 'https://flash.mare.by/g?id=' . $up['build'];
                    } else {
                        $flashNote = 'This is a .swf, but the FileBrowser user has no Flash folder (a source called "f" or "flash", or FILEBROWSER_FLASH_SOURCE in .env): copy it there as ' . $up['build'] . '/game.swf yourself.';
                    }
                }
                discord_send('submissions', [
                    'title' => ($mods ? 'Mod build' : 'Build') . (!empty($up['replace']) ? ' replaced: #' : ' uploaded: #') . $up['build'],
                    'url' => $buildUrl($up['build']),
                    'description' => $whose((string)$up['game']) . ' · ' . $up['name'] . ' (' . round($up['size'] / 1048576, 1) . ' MB)',
                    'color' => DISCORD_COLORS['new'],
                    'fields' => array_merge([['By', admin_who(), true], ['MD5', $md5, true]], $flash ? [['Flash', $flash, false]] : []),
                ]);
                $finishOut(['build' => $up['build'], 'md5' => $md5, 'url' => $buildUrl($up['build']), 'file' => $up['name'], 'replaced' => !empty($up['replace']),
                    'flash' => $flash, 'flashNote' => $flashNote]);
            } catch (Throwable $e) {
                error_log('builds finish: ' . $e->getMessage());
                $finishOut(['error' => $e->getMessage()], 502);
            }

        case 'abort':
            $token = (string)($in['token'] ?? '');
            $up = $_SESSION['build_uploads'][$token] ?? null;
            if ($up) {
                if (empty($up['replace'])) {
                    // the new build: the whole folder only when nothing else is in it, else just the half file
                    $dir = fb_builds_path() . '/' . $up['build'];
                    $others = array_diff(fb_files($dir), [$up['tmp'] ?? $up['name'], $up['name']]);
                    fb_delete($others ? $dir . '/' . ($up['tmp'] ?? $up['name']) : $dir);
                }
                elseif (($up['tmp'] ?? $up['name']) !== $up['name'] || !in_array($up['name'], $up['old'], true)) fb_delete(fb_builds_path() . '/' . $up['build'] . '/' . ($up['tmp'] ?? $up['name'])); // never the old file
                unset($_SESSION['build_uploads'][$token]);
            }
            out(['ok' => true]);

        case 'remove':
        case 'restore':
            if (!admin_can_manage_accounts()) out(['error' => 'Only the owner and admins may remove or restore builds.'], 403);
            $gid = (string)($in['game'] ?? '');
            $build = (string)($in['build'] ?? '');
            if (!preg_match('/^\d+$/', $build)) out(['error' => 'Unknown build.'], 400);
            $file = $mods ? 'mods' : 'games';
            $data = load_content($file);
            $i = null;
            foreach ((array)($data[$file] ?? []) as $k => $g) if ((string)$g['id'] === $gid) $i = $k;
            if ($i === null) out(['error' => 'Unknown ' . $kind . '.'], 400);
            $g = $data[$file][$i];
            $isBuild = $mods ? fn($d) => (string)($d['build'] ?? '') === $build
                : fn($d) => (bool)preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)' . $build . '$#', (string)($d['url'] ?? ''));
            if ($action === 'remove') {
                $gone = array_values(array_filter((array)($g['downloads'] ?? []), $isBuild));
                if (!$gone) out(['error' => 'This ' . $kind . ' has no download with build ' . $build . '.'], 400);
                $trash = fb_trash_build((int)$build, $flashTrash); // its Flash copy goes along
                $g['downloads'] = array_values(array_filter((array)$g['downloads'], fn($d) => !$isBuild($d))) ?: ($mods ? [] : null);
                $g['removedBuilds'][] = ['build' => $build, 'trash' => $trash, 'at' => gmdate('Y-m-d H:i'), 'by' => admin_who(), 'downloads' => $gone]
                    + ($flashTrash !== '' ? ['flashTrash' => $flashTrash] : []);
                $what = 'removed build ' . $build . ' (to ' . $trash . ')';
            } else {
                $entry = null;
                foreach ((array)($g['removedBuilds'] ?? []) as $k => $r) if ((string)$r['build'] === $build && empty($r['purged'])) $entry = $k;
                if ($entry === null) out(['error' => 'Build ' . $build . ' is not in the trash for this ' . $kind . ' (or it was deleted for good).'], 400);
                $r = $g['removedBuilds'][$entry];
                fb_move((string)$r['trash'], fb_builds_path() . '/' . $build);
                if (!$mods && !empty($r['flashTrash']) && fb_flash_enabled()) { fb_move((string)$r['flashTrash'], fb_flash_path() . '/' . $build, fb_flash_source()); archive_flash_mark((string)$build); }
                elseif (!$mods) try { fb_flash_restore((string)$r['trash'], (int)$build); } catch (Throwable $e) { error_log('flash restore: ' . $e->getMessage()); }
                $g['downloads'] = array_merge((array)($g['downloads'] ?? []), (array)$r['downloads']);
                unset($g['removedBuilds'][$entry]);
                $g['removedBuilds'] = array_values($g['removedBuilds']);
                if (!$g['removedBuilds']) unset($g['removedBuilds']);
                $what = 'restored build ' . $build;
            }
            if (!$mods) {
                $plats = [];
                foreach ((array)($g['downloads'] ?? []) as $d) if (($d['label'] ?? '') !== '' && !in_array($d['label'], $plats, true)) $plats[] = $d['label'];
                $g['platforms'] = $plats;
            }
            $data[$file][$i] = $g;
            save_content($file, $data, ($mods ? 'mod ' : '') . '#' . $g['id'] . ' ' . $g['title'] . ': ' . $what);
            discord_send('submissions', [
                'title' => ($mods ? 'Mod build' : 'Build') . ($action === 'remove' ? ' removed: #' : ' restored: #') . $build,
                'description' => $whose($gid) . ($action === 'remove' ? ' · in the trash on the file server, can be restored' : ''),
                'color' => DISCORD_COLORS[$action === 'remove' ? 'report' : 'ok'],
                'fields' => [['By', admin_who(), true]],
            ]);
            out(['ok' => true]);

        case 'purge':
            if (!admin_can_manage_accounts()) out(['error' => 'Only the owner and admins may delete builds for good.'], 403);
            $folder = basename((string)($in['trash'] ?? ''));
            if ($folder === '' || $folder === '.' || $folder === '..') out(['error' => 'Unknown folder.'], 400);
            fb_delete(fb_trash_path() . '/' . $folder);
            if (!$mods) try { fb_flash_trash_delete($folder); } catch (Throwable $e) { error_log('flash purge: ' . $e->getMessage()); } // its Flash copy too
            $gid = (string)($in['game'] ?? '');
            if ($gid !== '' && $mods) {
                // the mod keeps a note of it, so its number is never given out again
                $data = load_content('mods');
                foreach ($data['mods'] as &$g) {
                    if ((string)$g['id'] !== $gid) continue;
                    foreach ((array)($g['removedBuilds'] ?? []) as $k => $r) if (basename((string)($r['trash'] ?? '')) === $folder) $g['removedBuilds'][$k]['purged'] = gmdate('Y-m-d H:i');
                    $title = $g['title'];
                }
                unset($g);
                save_content('mods', $data, 'mod #' . $gid . ' ' . ($title ?? '') . ': deleted removed build ' . $folder . ' for good');
            } elseif ($gid !== '') {
                // the game keeps a note of it, so its build id is never given out again
                $data = load_content('games');
                foreach ($data['games'] as &$g) {
                    if ((string)$g['id'] !== $gid) continue;
                    foreach ((array)($g['removedBuilds'] ?? []) as $k => $r) {
                        if (basename((string)($r['trash'] ?? '')) !== $folder) continue;
                        $g['removedBuilds'][$k]['purged'] = gmdate('Y-m-d H:i');
                        if (!empty($r['flashTrash']) && fb_flash_enabled()) fb_delete((string)$r['flashTrash'], fb_flash_source());
                    }
                    $title = $g['title'];
                }
                unset($g);
                $forgot = archive_forget_unused($data);
                save_content('games', $data, '#' . $gid . ' ' . ($title ?? '') . ': deleted removed build ' . $folder . ' for good'
                    . ($forgot ? ' (never downloaded: its id can be used again)' : ''));
            }
            discord_send('submissions', ['title' => ($mods ? 'Mod build' : 'Build') . ' deleted for good: ' . $folder, 'description' => $gid !== '' ? $whose($gid) : 'from the trash',
                'color' => DISCORD_COLORS['report'], 'fields' => [['By', admin_who(), true]]]);
            out(['ok' => true]);

        case 'forget':
            // Archive → Trash: a build deleted for good is forgotten, so its id can be used again
            if (!admin_can_manage_accounts()) out(['error' => 'Only the owner and admins may do this.'], 403);
            $gid = (string)($in['game'] ?? '');
            $build = (string)($in['build'] ?? '');
            $file = $mods ? 'mods' : 'games'; // a mod build: its number in the mods folder is free again
            $data = load_content($file);
            $found = false;
            foreach ($data[$file] as &$g) {
                if ((string)$g['id'] !== $gid) continue;
                $keep = [];
                foreach ((array)($g['removedBuilds'] ?? []) as $r) {
                    if ((string)($r['build'] ?? '') === $build && !empty($r['purged'])) { $found = true; continue; }
                    $keep[] = $r;
                }
                if ($keep) $g['removedBuilds'] = $keep; else unset($g['removedBuilds']);
                $title = $g['title'];
            }
            unset($g);
            if (!$found) out(['error' => 'Build ' . $build . ' is not a build deleted for good of this ' . $kind . '.'], 400);
            save_content($file, $data, ($mods ? 'mod ' : '') . '#' . $gid . ' ' . ($title ?? '') . ': forgot build ' . $build . ' (its ' . ($mods ? 'number' : 'id') . ' can be used again)');
            out(['ok' => true]);

        case 'restore-folder':
            if (!admin_can_manage_accounts()) out(['error' => 'Only the owner and admins may restore builds.'], 403);
            $folder = basename((string)($in['trash'] ?? ''));
            if (!preg_match('/^(\d+)/', $folder, $m)) out(['error' => 'This folder has no build id.'], 400);
            if (in_array((int)$m[1], fb_numbered_folders(fb_builds_path()), true)) out(['error' => 'There already is a build ' . $m[1] . ' on the file server.'], 400);
            fb_move(fb_trash_path() . '/' . $folder, fb_builds_path() . '/' . $m[1]);
            if (!$mods) try { fb_flash_restore($folder, (int)$m[1]); } catch (Throwable $e) { error_log('flash restore: ' . $e->getMessage()); } // its Flash copy too
            out(['ok' => true]);

        case 'uploaddiag':
            // diagnosis: the running uploads' notes, and what is in the numbered folders (with sizes)
            session_write_close();
            $notes = [];
            foreach (glob(dirname(community_db_path()) . '/upload-progress/*.json') ?: [] as $f) $notes[] = ['age' => time() - filemtime($f), 'note' => json_decode((string)file_get_contents($f), true)];
            $folders = [];
            foreach (fb_numbered_folders(fb_builds_path()) as $n) {
                if (count($folders) >= 8) break;
                [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => fb_builds_path() . '/' . $n . '/'], null, [], 20);
                $folders[$n] = $code . ' ' . mb_substr(is_array($res) ? json_encode($res) : (string)$res, 0, 400);
            }
            out(['notes' => $notes, 'folders' => $folders, 'sessionUploads' => count($_SESSION['build_uploads'] ?? [])]);

        case 'idtest':
            // diagnosis (no folder is made): how long each step of "Getting a build id" takes
            session_write_close();
            $steps = [];
            $time = function (string $name, callable $fn) use (&$steps) {
                $t = microtime(true);
                try { $r = $fn(); $steps[] = [$name, (int)round((microtime(true) - $t) * 1000), $r]; return $r; }
                catch (Throwable $e) { $steps[] = [$name, (int)round((microtime(true) - $t) * 1000), 'ERROR ' . $e->getMessage()]; return null; }
            };
            $time('sources', fn() => fb_user_sources());
            $time('source', fn() => fb_source() . ' ' . fb_builds_path());
            $time('trash list', fn() => count(fb_numbered_folders(fb_trash_path())));
            $next = $time('next id (no full list)', fn() => fb_next_build_id_why($mods ? all_mods() : all_games(), false));
            if (is_array($next)) {
                $id = (int)$next[0];
                $time('raw answer for folder ' . $id, function () use ($id) {
                    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => fb_builds_path() . '/' . $id . '/', 'only' => 'folders'], null, [], 20);
                    return 'HTTP ' . $code . ' ' . mb_substr(is_array($res) ? json_encode($res) : (string)$res, 0, 200);
                });
                $time('archive API: build 999999999', fn() => var_export(archive_build_exists(999999999), true));
                $time('archive API: build ' . $id, fn() => var_export(archive_build_exists($id), true));
                $time('kept answer', fn() => (string)@file_get_contents(dirname(community_db_path()) . '/build-ids.json'));
                $time('archive list max', fn() => archive_listed_max());
                $time('raw answer for folder 999999', function () {
                    [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => fb_builds_path() . '/999999/', 'only' => 'folders'], null, [], 20);
                    return 'HTTP ' . $code . ' ' . mb_substr(is_array($res) ? json_encode($res) : (string)$res, 0, 200);
                });
            }
            out(['steps' => $steps]);

        case 'selftest':
            // Archive → Check: write a small test file in pieces in the trash folder, check its MD5, delete it again
            if (!admin_can_manage_accounts()) out(['error' => 'Only the owner and admins may run the write test.'], 403);
            session_write_close();
            $steps = [];
            $step = function (string $name, callable $fn) use (&$steps): bool {
                $t = microtime(true);
                try {
                    $detail = (string)($fn() ?? '');
                    $steps[] = ['name' => $name, 'ok' => true, 'ms' => (int)round((microtime(true) - $t) * 1000), 'detail' => $detail];
                    return true;
                } catch (Throwable $e) {
                    $steps[] = ['name' => $name, 'ok' => false, 'ms' => (int)round((microtime(true) - $t) * 1000), 'detail' => $e->getMessage()];
                    return false;
                }
            };
            $dir = fb_trash_path() . '/_pg-test-' . gmdate('YmdHis');
            $data = random_bytes(200000);
            $made = $ok = $step('Make a test folder (' . $dir . ')', function () use ($dir) {
                try { fb_make_folder(fb_trash_path()); } catch (Throwable $e) { /* already there */ }
                fb_make_folder($dir);
            });
            $ok = $ok && $step('Upload a test file in 2 pieces', function () use ($dir, $data) {
                $session = 'pgtest' . bin2hex(random_bytes(8));
                $t = microtime(true);
                fb_upload_chunk($dir . '/test.bin', 0, strlen($data), $session, substr($data, 0, 100000));
                $r = fb_upload_chunk($dir . '/test.bin', 100000, strlen($data), $session, substr($data, 100000));
                // how fast this server gets files to the file server (an upload goes at this speed)
                $kbs = (int)round(strlen($data) / 1024 / max(0.01, microtime(true) - $t));
                $speed = $kbs . ' KB/s from this server to the file server' . ($kbs < 300 ? ' — slow: a 100 MB build takes about ' . (int)ceil(102400 / max(1, $kbs) / 60) . ' minutes' : '');
                return (empty($r['complete']) ? 'uploaded (the file server did not say "complete", but that is fine for older versions)' : 'complete') . ' · ' . $speed;
            });
            // where the time goes: the wait per request, the speed of one big piece, and of 3 pieces at once
            if ($ok) $step('Speed test: wait per request, one 512 KB piece, and 3 pieces of 256 KB at the same time', function () use ($dir) {
                $t = microtime(true);
                fb_call('GET', '/api/resources/items', ['source' => fb_source(), 'path' => $dir . '/', 'only' => 'files'], null, [], 30);
                $wait = microtime(true) - $t;
                $big = random_bytes(512 << 10);
                $t = microtime(true);
                fb_upload_chunk($dir . '/speed1.bin', 0, strlen($big), 'pgspeed' . bin2hex(random_bytes(8)), $big);
                $one = microtime(true) - $t;
                $par = fb_upload_parallel_test($dir, 3, 256 << 10);
                $kb = fn(float $bytes, float $secs) => (int)round($bytes / 1024 / max(0.01, $secs));
                $oneKbs = $kb(512 << 10, $one);
                $parKbs = $kb(3 * (256 << 10), $par);
                $hint = $parKbs > $oneKbs * 1.6 ? ' → several pieces at once is clearly faster: the line limits each connection' : ' → pieces at once don\'t help: the line itself is this fast';
                return 'wait per request ' . (int)round($wait * 1000) . ' ms · one 512 KB piece ' . $oneKbs . ' KB/s · 3 at once ' . $parKbs . ' KB/s together' . $hint;
            });
            $ok = $ok && $step('Let the file server work out the MD5', function () use ($dir, $data) {
                $md5 = fb_md5($dir . '/test.bin');
                if ($md5 !== strtoupper(md5($data))) throw new RuntimeException('it says ' . $md5 . ', it should be ' . strtoupper(md5($data)) . ': the pieces were put together wrong');
                return $md5;
            });
            $ok = $ok && $step('Write a hash file', fn() => fb_write_text($dir . '/.test.in.hash', BUILD_HASH_MARKER . "\nMD5 TEST\n"));
            if ($ok && fb_flash_enabled()) {
                // like a .swf build: a copy as game.swf in the Flash folder (in its own test folder, deleted again)
                $flashDir = fb_flash_path() . '/_pg-test-' . gmdate('YmdHis');
                $ok = $ok && $step('Copy it to the Flash folder as game.swf (source "' . fb_flash_source() . '")', function () use ($dir, $flashDir) {
                    fb_make_folder($flashDir, fb_flash_source());
                    fb_patch('copy', fb_source(), $dir . '/test.bin', fb_flash_source(), $flashDir . '/game.swf', true);
                    return $flashDir . '/game.swf';
                });
                $step('Delete the Flash test folder', fn() => fb_delete($flashDir, fb_flash_source()));
            }
            if ($made) $step('Delete the test folder', fn() => fb_delete($dir));
            if ($ok && fb_mods_enabled()) {
                // the mods folder: may this user write there too? (a test folder in its trash, deleted again)
                fb_collection('mods');
                $modDir = fb_trash_path() . '/_pg-test-' . gmdate('YmdHis');
                $modMade = $step('Write in the mods folder (source "' . fb_source() . '", ' . $modDir . ')', function () use ($modDir, $data) {
                    try { fb_make_folder(fb_trash_path()); } catch (Throwable $e) { /* already there */ }
                    fb_make_folder($modDir);
                    fb_upload_chunk($modDir . '/test.bin', 0, 1000, 'pgmodtest' . bin2hex(random_bytes(8)), substr($data, 0, 1000));
                    $md5 = fb_md5($modDir . '/test.bin');
                    if ($md5 !== strtoupper(md5(substr($data, 0, 1000)))) throw new RuntimeException('the MD5 is wrong: ' . $md5);
                    return $md5;
                });
                $step('Delete the mods test folder', fn() => fb_delete($modDir));
                fb_collection('games');
            }
            out(['steps' => $steps, 'ok' => !in_array(false, array_column($steps, 'ok'), true)]);

        case 'flash-copy':
            // Archive → Builds: copy a .swf build to the Flash folder as <id>/game.swf
            $build = (string)($in['build'] ?? '');
            if (!preg_match('/^\d+$/', $build)) out(['error' => 'Unknown build.'], 400);
            if (!fb_flash_enabled()) out(['error' => 'There is no Flash folder (a FileBrowser source called "f" or "flash", or FILEBROWSER_FLASH_SOURCE in .env).'], 400);
            $swf = '';
            foreach (fb_files(fb_builds_path() . '/' . $build) as $f) if (fb_is_swf($f)) { $swf = $f; break; }
            if ($swf === '') out(['error' => 'Build ' . $build . ' has no .swf file.'], 400);
            fb_flash_copy((int)$build, $swf);
            archive_flash_mark($build);
            out(['ok' => true, 'flash' => 'https://flash.mare.by/g?id=' . $build]);

        case 'md5-next':
            // Checks the hash files, in two steps:
            //  1. read: the hash files not read yet, many at once (fast)
            //  2. make: a build without (valid) hash file gets one; the file server works out the MD5
            //     of its main file, which can take many minutes for a big build. That runs on the server
            //     after this call has answered (so a slow one never blocks the browser or times out at
            //     Cloudflare); later calls go on with other builds and pick up the result when it is done.
            // and downloads without MD5 get the one from the hash file.
            session_write_close();
            @set_time_limit(900);
            $server = archive_files();
            $hashes = archive_hashes();
            $busyFile = dirname(community_db_path()) . '/md5-busy.json';
            $busy = is_file($busyFile) ? (json_decode((string)@file_get_contents($busyFile), true) ?: []) : [];
            // a job that has been going for over half an hour has died: try it again later
            foreach ($busy as $bid => $b) if (empty($b['failed']) && time() - (int)($b['at'] ?? 0) > 1800) unset($busy[$bid]);
            $skip = array_flip(array_map('strval', (array)($in['skip'] ?? [])));
            $toRead = $toMake = [];
            foreach ($server as $id => $s) {
                $id = (string)$id;
                if (isset($skip[$id])) continue;
                if (!isset($hashes[$id])) $toRead[] = $id;
                elseif ($hashes[$id] === '' || $hashes[$id] === 'invalid') $toMake[] = $id;
            }
            $done = $failed = [];
            $seen = [];
            // what the background jobs have finished since the last call
            foreach ($busy as $bid => $b) {
                $bid = (string)$bid;
                if (!empty($b['failed'])) { $failed[] = ['id' => $bid, 'error' => (string)$b['failed']]; unset($busy[$bid]); }
                elseif (!empty($b['md5'])) { $done[] = ['id' => $bid, 'md5' => (string)$b['md5'], 'how' => 'made']; unset($busy[$bid]); }
            }
            $phase = $toRead ? 'read' : 'make';
            $started = '';
            if ($toRead) {
                $t0 = microtime(true);
                foreach (array_chunk($toRead, 64) as $part) {
                    foreach (fb_read_hashes($part) as $id => $r) {
                        if (str_starts_with($r, 'error: ')) $failed[] = ['id' => $id, 'error' => substr($r, 7)];
                        else { $seen[$id] = $r; $done[] = ['id' => $id, 'md5' => $r, 'how' => 'read']; }
                    }
                    if (microtime(true) - $t0 > 15) break;
                }
            } else {
                // a few at once on the file server, each in its own background job
                $running = count(array_filter($busy, fn($b) => empty($b['failed']) && empty($b['md5'])));
                foreach ($toMake as $id) {
                    if ($running >= 2) break;
                    if (isset($busy[$id]) || in_array($id, array_column($failed, 'id'), true) || in_array($id, array_column($done, 'id'), true)) continue;
                    $busy[$id] = ['at' => time()];
                    $running++;
                    $started = $id;
                    $file = (string)($server[$id]['primary'] ?? '');
                    after_response(function () use ($id, $file, $busyFile) {
                        $note = function (array $what) use ($id, $busyFile) {
                            $fh = fopen($busyFile, 'c+');
                            if (!$fh) return;
                            flock($fh, LOCK_EX);
                            $all = json_decode((string)stream_get_contents($fh), true) ?: [];
                            $all[$id] = $what + ['at' => time()];
                            ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($all));
                            flock($fh, LOCK_UN); fclose($fh);
                        };
                        try {
                            if ($file === '') {
                                $files = fb_files(fb_builds_path() . '/' . $id);
                                sort($files);
                                $file = in_array('game.exe', $files, true) ? 'game.exe' : (string)($files[0] ?? '');
                            }
                            if ($file === '') throw new RuntimeException('the folder is empty');
                            $md5 = fb_md5(fb_builds_path() . '/' . $id . '/' . $file);
                            fb_write_hash((int)$id, $md5);
                            archive_files_mark_hash([$id => $md5]);
                            md5_fill_site([$id => $md5], true);
                            $note(['md5' => $md5]);
                        } catch (Throwable $e) {
                            $note(['failed' => $e->getMessage()]);
                        }
                    }, 1800);
                }
            }
            // keep the list of jobs (the background ones add their result to it themselves)
            $fh = fopen($busyFile, 'c+');
            if ($fh) {
                flock($fh, LOCK_EX);
                $now = json_decode((string)stream_get_contents($fh), true) ?: [];
                foreach ($now as $bid => $b) if (!isset($busy[(string)$bid]) && (!empty($b['md5']) || !empty($b['failed'])) && !in_array((string)$bid, array_merge(array_column($done, 'id'), array_column($failed, 'id')), true)) $busy[(string)$bid] = $b; // finished just now
                ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($busy));
                flock($fh, LOCK_UN); fclose($fh);
            }
            if ($seen) archive_files_mark_hash($seen);
            // downloads without MD5 get the hash file's (and through the sheet sync, Build Hash);
            // an MD5 that differs from the hash file is left alone: the Builds tab shows it
            $filled = md5_fill_site(array_filter(array_replace($hashes, $seen), fn($m) => strlen((string)$m) === 32));
            $working = array_keys(array_filter($busy, fn($b) => empty($b['failed']) && empty($b['md5'])));
            $leftRead = max(0, count($toRead) - count(array_filter($done, fn($d) => $d['how'] === 'read')) - count($failed));
            $leftMake = count(array_filter($toMake, fn($id) => !in_array($id, array_merge(array_column($done, 'id'), array_column($failed, 'id')), true)));
            if ($phase === 'read') foreach ($seen as $id => $m) if ($m === '' || $m === 'invalid') $leftMake++;
            out(['phase' => $phase, 'done' => $done, 'failed' => $failed, 'filled' => $filled, 'started' => $started,
                'working' => array_map(fn($id) => ['id' => (string)$id, 'file' => (string)($server[$id]['primary'] ?? ''), 'size' => archive_size((int)($server[$id]['size'] ?? 0)),
                    'secs' => time() - (int)($busy[$id]['at'] ?? time())], $working),
                'leftRead' => $leftRead, 'leftMake' => max(0, $leftMake), 'left' => $leftRead + max(0, $leftMake)]);

        default:
            out(['error' => 'Unknown action.'], 400);
    }
} catch (Throwable $e) {
    error_log('builds: ' . $e->getMessage());
    out(['error' => $e->getMessage()], 502);
}
