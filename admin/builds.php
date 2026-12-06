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
/** The download link of a build */
$buildUrl = fn($id) => $mods ? mod_build_url($id) : 'https://games.mare.by/' . $id;
/** The mod or game an upload is for, as Discord shows it */
$whose = fn(string $id) => $mods ? 'Mod: ' . ((array_values(array_filter(all_mods(), fn($m) => (string)$m['id'] === $id))[0]['title'] ?? '#' . $id)) : discord_game($id);


try {
    switch ($action) {
        case 'start':
            $gid = (string)($in['game'] ?? '');
            $size = (int)($in['size'] ?? 0);
            $name = fb_file_name((string)($in['name'] ?? ''));
            if ($mods ? !in_array($gid, array_map(fn($m) => (string)$m['id'], all_mods()), true) : !find_game($gid)) out(['error' => 'Unknown ' . $kind . ' (save a new mod first).'], 400);
            if ($size <= 0) out(['error' => 'That file is empty.'], 400);
            $replace = (string)($in['build'] ?? '');
            $old = [];
            if ($replace !== '') {
                // a new file for an existing build: same folder, same id
                if (!preg_match('/^\d+$/', $replace) || !in_array((int)$replace, fb_numbered_folders(fb_builds_path()), true)) {
                    out(['error' => 'Build ' . $replace . ' is not on the file server; clear its build id to upload as a new build.'], 400);
                }
                $build = (int)$replace;
                $old = fb_files(fb_builds_path() . '/' . $build);
            } else {
                // the next free build id; when someone else just took it, the one after
                $build = fb_next_build_id($mods ? all_mods() : all_games());
                for ($try = 0; ; $try++) {
                    try { fb_make_folder(fb_builds_path() . '/' . $build); break; }
                    catch (RuntimeException $e) { if ($try >= 5 || !str_contains($e->getMessage(), '409')) throw $e; $build++; }
                }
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
            @set_time_limit(600);
            $res = fb_upload_chunk(fb_builds_path() . '/' . $up['build'] . '/' . ($up['tmp'] ?? $up['name']), $offset, $up['size'], $up['session'], $piece, !empty($up['replace']));
            out(['offset' => (int)($res['offset'] ?? $offset + strlen($piece)), 'complete' => !empty($res['complete'])]);

        case 'finish':
            $token = (string)($in['token'] ?? '');
            $up = $_SESSION['build_uploads'][$token] ?? null;
            if (!$up) out(['error' => 'This upload is unknown or too old.'], 400);
            @set_time_limit(900);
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
                if (empty($up['replace'])) fb_delete($dir); else fb_delete($tmp);
                unset($_SESSION['build_uploads'][$token]);
                out(['error' => 'The upload arrived broken (' . implode(', ', $broken) . '), so it was thrown away'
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
            unset($_SESSION['build_uploads'][$token]);
            discord_send('submissions', [
                'title' => ($mods ? 'Mod build' : 'Build') . (!empty($up['replace']) ? ' replaced: #' : ' uploaded: #') . $up['build'],
                'url' => $buildUrl($up['build']),
                'description' => $whose((string)$up['game']) . ' · ' . $up['name'] . ' (' . round($up['size'] / 1048576, 1) . ' MB)',
                'color' => DISCORD_COLORS['new'],
                'fields' => array_merge([['By', admin_who(), true], ['MD5', $md5, true]], $flash ? [['Flash', $flash, false]] : []),
            ]);
            out(['build' => $up['build'], 'md5' => $md5, 'url' => $buildUrl($up['build']), 'file' => $up['name'], 'replaced' => !empty($up['replace']),
                'flash' => $flash, 'flashNote' => $flashNote]);

        case 'abort':
            $token = (string)($in['token'] ?? '');
            $up = $_SESSION['build_uploads'][$token] ?? null;
            if ($up) {
                if (empty($up['replace'])) fb_delete(fb_builds_path() . '/' . $up['build']); // the new, empty build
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
                $trash = fb_trash_build((int)$build);
                $flashTrash = '';
                if (!$mods) try { $flashTrash = fb_flash_trash((int)$build); if ($flashTrash !== '') archive_flash_mark((string)$build, false); } catch (Throwable $e) { error_log('flash trash: ' . $e->getMessage()); }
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
            $data = load_content('games');
            $found = false;
            foreach ($data['games'] as &$g) {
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
            if (!$found) out(['error' => 'Build ' . $build . ' is not a build deleted for good of this game.'], 400);
            save_content('games', $data, '#' . $gid . ' ' . ($title ?? '') . ': forgot build ' . $build . ' (its id can be used again)');
            out(['ok' => true]);

        case 'restore-folder':
            if (!admin_can_manage_accounts()) out(['error' => 'Only the owner and admins may restore builds.'], 403);
            $folder = basename((string)($in['trash'] ?? ''));
            if (!preg_match('/^(\d+)/', $folder, $m)) out(['error' => 'This folder has no build id.'], 400);
            if (in_array((int)$m[1], fb_numbered_folders(fb_builds_path()), true)) out(['error' => 'There already is a build ' . $m[1] . ' on the file server.'], 400);
            fb_move(fb_trash_path() . '/' . $folder, fb_builds_path() . '/' . $m[1]);
            out(['ok' => true]);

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
                fb_upload_chunk($dir . '/test.bin', 0, strlen($data), $session, substr($data, 0, 100000));
                $r = fb_upload_chunk($dir . '/test.bin', 100000, strlen($data), $session, substr($data, 100000));
                return empty($r['complete']) ? 'uploaded (the file server did not say "complete", but that is fine for older versions)' : 'complete';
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
            //  2. make: a build without (valid) hash file gets one; the file server works out
            //     the MD5 of its main file, which takes a while for big builds: one per call
            // and downloads without MD5 get the one from the hash file.
            session_write_close();
            @set_time_limit(900);
            $server = archive_files();
            $hashes = archive_hashes();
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
            $phase = $toRead ? 'read' : 'make';
            if ($toRead) {
                $t0 = microtime(true);
                foreach (array_chunk($toRead, 64) as $part) {
                    foreach (fb_read_hashes($part) as $id => $r) {
                        if (str_starts_with($r, 'error: ')) $failed[] = ['id' => $id, 'error' => substr($r, 7)];
                        else { $seen[$id] = $r; $done[] = ['id' => $id, 'md5' => $r, 'how' => 'read']; }
                    }
                    if (microtime(true) - $t0 > 15) break;
                }
            } elseif ($toMake) {
                $id = $toMake[0];
                try {
                    $file = (string)($server[$id]['primary'] ?? '');
                    if ($file === '') {
                        $files = fb_files(fb_builds_path() . '/' . $id);
                        sort($files);
                        $file = in_array('game.exe', $files, true) ? 'game.exe' : (string)($files[0] ?? '');
                    }
                    if ($file === '') throw new RuntimeException('the folder is empty');
                    $md5 = fb_md5(fb_builds_path() . '/' . $id . '/' . $file);
                    fb_write_hash((int)$id, $md5);
                    $seen[$id] = $md5;
                    $done[] = ['id' => $id, 'md5' => $md5, 'how' => 'made'];
                } catch (Throwable $e) {
                    $failed[] = ['id' => $id, 'error' => $e->getMessage()];
                }
            }
            if ($seen) archive_files_mark_hash($seen);
            // downloads without MD5 get the hash file's (and through the sheet sync, Build Hash);
            // an MD5 that differs from the hash file is left alone: the Builds tab shows it
            $known = array_filter(array_replace($hashes, $seen), fn($m) => strlen((string)$m) === 32);
            $data = load_content('games');
            $changed = [];
            foreach ($data['games'] as &$g) {
                foreach ((array)($g['downloads'] ?? []) as $k => $d) {
                    if (preg_match('#(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m) && isset($known[$m[1]])
                        && trim((string)($d['md5'] ?? '')) === '') {
                        $g['downloads'][$k]['md5'] = $known[$m[1]];
                        $changed[$m[1]] = true;
                    }
                }
            }
            unset($g);
            if ($changed) save_content('games', $data, 'Archive: MD5 of build' . (count($changed) === 1 ? ' ' : 's ') . implode(', ', array_slice(array_keys($changed), 0, 20)) . (count($changed) > 20 ? '…' : ''));
            // what's left after this call
            $nextMake = '';
            $leftRead = max(0, count($toRead) - count($done) - count($failed));
            $leftMake = count($toMake) - ($phase === 'make' ? 1 : 0);
            if ($phase === 'read') foreach ($seen as $id => $m) if ($m === '' || $m === 'invalid') $leftMake++;
            foreach ($toMake as $id) if (!isset($seen[$id]) && !in_array($id, array_column($failed, 'id'), true)) { $nextMake = $id; break; }
            out(['phase' => $phase, 'done' => $done, 'failed' => $failed, 'filled' => count($changed),
                'leftRead' => $leftRead, 'leftMake' => max(0, $leftMake), 'left' => $leftRead + max(0, $leftMake),
                'next' => $nextMake !== '' ? ['id' => $nextMake, 'file' => (string)($server[$nextMake]['primary'] ?? ''), 'size' => archive_size((int)($server[$nextMake]['size'] ?? 0))] : null]);

        default:
            out(['error' => 'Unknown action.'], 400);
    }
} catch (Throwable $e) {
    error_log('builds: ' . $e->getMessage());
    out(['error' => $e->getMessage()], 502);
}
