<?php
/**
 * Game files sent with a submission (submit.php → api/submit-build.php).
 *
 * A member uploads the file in pieces, straight on to the archive's file server,
 * into a waiting folder (FILEBROWSER_PENDING_PATH, "/_pending"): it gets no build
 * id there and nobody can download it. Only when a moderator accepts the
 * submission (admin/index.php) does each file get the next free build id: its
 * folder becomes <builds>/<id>/, with the hash file, and the game a download for
 * it. A rejected or deleted submission's files are deleted.
 */

declare(strict_types=1);
require_once __DIR__ . '/filebrowser.php';
require_once __DIR__ . '/archive_files.php';

const SUBMIT_BUILD_MAX_FILES = 5;

/** The biggest file a member may send, in bytes (SUBMIT_BUILD_MAX_MB in .env, 50 GB when not set) */
function submit_build_max_bytes(): int
{
    $mb = (int)env('SUBMIT_BUILD_MAX_MB', '51200');
    return max(1, $mb) * 1048576;
}

/** Can members send files at all? (the file server is set up) */
function submit_builds_enabled(): bool
{
    return fb_enabled() && env('SUBMIT_BUILDS', '1') !== '0';
}

/** The waiting folder on the file server (not a numbered build folder, so no id is taken) */
function submit_pending_path(): string
{
    return rtrim('/' . trim(env('FILEBROWSER_PENDING_PATH', '/_pending'), '/'), '/');
}

/** A file of a submission: [token, name, size, md5, label, version] → its path while it waits */
function submit_pending_file(array $f): string
{
    return submit_pending_path() . '/' . preg_replace('/[^a-f0-9]/', '', (string)$f['token']) . '/' . fb_file_name((string)$f['name']);
}

/**
 * Puts a waiting file in the archive: the next free build id, the file moved into its folder,
 * the hash file, and for a .swf also the Flash folder. Returns the download for the game.
 */
function submit_build_publish(array $f, array $games): array
{
    fb_collection('games');
    $name = fb_file_name((string)$f['name']);
    $waiting = dirname(submit_pending_file($f));
    if (!in_array($name, fb_files($waiting), true)) throw new RuntimeException('the file is not in the waiting folder ' . $waiting . ' (anymore)');
    // the next free build id (its folder is made to reserve the number), then the file moved into that
    // folder under its own name: the same move the admin's "Upload build" does when it replaces a file
    $build = fb_new_build_folder($games);
    $dir = fb_builds_path() . '/' . $build;
    fb_move($waiting . '/' . $name, $dir . '/' . $name);
    submit_build_check_folder($build, $name);
    try { fb_delete($waiting); } catch (Throwable $e) { /* an empty folder left: harmless */ }
    $md5 = strtoupper((string)($f['md5'] ?? ''));
    if (!preg_match('/^[0-9A-F]{32}$/', $md5)) $md5 = fb_md5(fb_builds_path() . '/' . $build . '/' . $name);
    fb_write_hash($build, $md5);
    archive_files_mark_hash([(string)$build => $md5]);
    $label = trim((string)($f['label'] ?? '')) ?: 'Download';
    // the same mirrors a build gets in the game editor (inc/content.php: a row with a build id)
    $d = array_filter(['label' => $label, 'version' => trim((string)($f['version'] ?? '')), 'url' => 'https://games.mare.by/' . $build,
        'buttonText' => 'Download', 'md5' => $md5], fn($x) => $x !== '')
        + ['mirrors' => [['url' => 'https://mlpgames.mariusdavid.fr/' . $build, 'label' => 'Scrogne'], 
            ['url' => 'https://mlpgames.cloppad.com/' . $build, 'label' => 'Autumn']]];
    $d += array_intersect_key((array)($f['details'] ?? []), array_flip(['status', 'released', 'age', 'author', 'sheet', 'recommended', 'arch'])); // "About this version" from the form
    $out = [$d];
    if (fb_is_swf($name) && fb_flash_enabled()) {
        fb_flash_copy($build, $name);
        archive_flash_mark((string)$build);
        $out[] = ['label' => $label, 'version' => trim((string)($f['version'] ?? '')), 'url' => 'https://flash.mare.by/g?id=' . $build, 'buttonText' => 'Play'];
    }
    return $out;
}

/**
 * The files of a submission into the archive, as downloads of game $g. Returns [game, what happened].
 * A file that fails stays waiting (and is said in the notes); the others go on.
 */
/**
 * The same for a mod: the file goes from the waiting folder (in the games' source) to the next free
 * mod build number in the mods' source (copied across, then the waiting one deleted), as the admin's
 * "Upload build" in the mod editor does. Returns the mod's download (games.mare.by/m/<number>).
 */
function submit_build_publish_mod(array $f, array $mods): array
{
    require_once __DIR__ . '/mods.php';
    fb_collection('games');
    $gSource = fb_source();
    $name = fb_file_name((string)$f['name']);
    $waiting = dirname(submit_pending_file($f));
    if (!in_array($name, fb_files($waiting), true)) throw new RuntimeException('the file is not in the waiting folder ' . $waiting . ' (anymore)');
    if (!fb_mods_enabled()) throw new RuntimeException('there is no folder for mod builds on the file server (FILEBROWSER_MODS_SOURCE)');
    fb_collection('mods');
    try {
        $mSource = fb_source();
        $build = fb_new_build_folder($mods);
        $dir = fb_builds_path() . '/' . $build;
        fb_patch('copy', $gSource, $waiting . '/' . $name, $mSource, $dir . '/' . $name, false);
        submit_build_check_folder($build, $name);
        $md5 = strtoupper((string)($f['md5'] ?? ''));
        if (!preg_match('/^[0-9A-F]{32}$/', $md5)) $md5 = fb_md5($dir . '/' . $name);
        fb_write_hash($build, $md5);
    } finally {
        fb_collection('games');
    }
    try { fb_delete($waiting); } catch (Throwable $e) { /* left in the waiting folder: harmless */ }
    $label = trim((string)($f['label'] ?? '')) ?: 'Download';
    $d = array_filter(['label' => $label, 'version' => trim((string)($f['version'] ?? '')), 'url' => mod_build_url($build), 'build' => (string)$build, 'md5' => $md5], fn($x) => $x !== '');
    if ($os = (array)($f['details']['platforms'] ?? []) ?: mod_os_list($label)) $d['platforms'] = array_values($os); // given in the form, else "Windows" as the label
    if (!empty($f['details']['info'])) $d['info'] = (array)$f['details']['info']; // its own info: made relative to the mod when it's saved
    return [$d];
}

function submission_add_builds(array $g, array $files, array $games, bool $mod = false): array
{
    $notes = [];
    $downloads = array_values((array)($g['downloads'] ?? []));
    $plats = array_values((array)($g['platforms'] ?? []));
    foreach ($files as $f) {
        try {
            $new = $mod ? submit_build_publish_mod($f, $games) : submit_build_publish($f, $games);
            foreach ($new as $d) $downloads[] = $d;
            if (!$mod && !in_array($new[0]['label'], $plats, true) && $new[0]['label'] !== 'Download') $plats[] = $new[0]['label'];
            $notes[] = $f['name'] . ' → build ' . preg_replace('#.*/#', '', $new[0]['url']);
        } catch (Throwable $e) {
            $notes[] = $f['name'] . ': not put in the archive (' . $e->getMessage() . ')';
        }
    }
    if ($mod) { // a mod: no game platforms; a download's own info only where it differs from the mod's
        foreach ($downloads as &$d) { $oi = mod_dl_info_own($g, (array)($d['info'] ?? [])); if ($oi) $d['info'] = $oi; else unset($d['info']); }
        unset($d);
        $g['downloads'] = $downloads;
        return [$g, $notes];
    }
    $g['downloads'] = $downloads ?: null;
    $g['platforms'] = $plats;
    return [$mod ? downloads_one_recommended(version_shots_ids($g)) : game_sync_versions(downloads_one_recommended(version_shots_ids($g))), $notes];
}

/** Deletes the waiting files of a submission (rejected or deleted) */
function submission_delete_builds(array $files): void
{
    if (!$files || !fb_enabled()) return;
    fb_collection('games');
    foreach ($files as $f) {
        try { fb_delete(dirname(submit_pending_file($f))); } catch (Throwable $e) { error_log('submission files: ' . $e->getMessage()); }
    }
}

/**
 * Makes sure build $build is a folder with the file $name in it. When the file server put the file
 * itself where the folder should be (a file called "1234"), it's put right: the file is moved aside,
 * the folder made, and the file moved into it under its own name.
 */
function submit_build_check_folder(int $build, string $name): void
{
    $root = fb_builds_path();
    $dir = $root . '/' . $build;
    if (in_array($name, fb_files($dir), true)) return;
    if (in_array((string)$build, fb_files($root === '' ? '/' : $root), true)) {
        $aside = $root . '/' . $build . '.moving';
        fb_move($dir, $aside);
        fb_make_folder($dir);
        fb_move($aside, $dir . '/' . $name);
        if (in_array($name, fb_files($dir), true)) return;
    }
    throw new RuntimeException('the file did not arrive in the folder ' . $dir . ' (look in FileBrowser where it went)');
}

/**
 * Streams a waiting file to the browser (Admin → a submission → Download), piece by piece from the
 * file server, so nothing big is kept here. FileBrowser Quantum: /api/resources/download?source=&file=
 * (older versions: /api/raw?files=source::path).
 */
function submit_build_stream(array $f): void
{
    fb_collection('games');
    $path = submit_pending_file($f);
    $name = fb_file_name((string)$f['name']);
    $tries = [
        '/api/resources/download?' . http_build_query(['source' => fb_source(), 'file' => $path], '', '&', PHP_QUERY_RFC3986),
        '/api/raw?' . http_build_query(['files' => fb_source() . '::' . $path], '', '&', PHP_QUERY_RFC3986),
    ];
    @set_time_limit(0);
    ignore_user_abort(false);
    while (ob_get_level()) ob_end_clean();
    foreach ($tries as $i => $endpoint) {
        $started = false;
        $status = 0;
        $ch = curl_init(rtrim(env('FILEBROWSER_URL'), '/') . $endpoint);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . env('FILEBROWSER_TOKEN')],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$status) {
                if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) $status = (int)$m[1];
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$started, &$status, $name, $f) {
                if ($status !== 200) return strlen($data); // an error answer: try the other address
                if (!$started) {
                    $started = true;
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
                    if (!empty($f['size'])) header('Content-Length: ' . (int)$f['size']);
                    header('X-Content-Type-Options: nosniff');
                    header('Cache-Control: no-store');
                }
                echo $data;
                flush();
                return connection_aborted() ? 0 : strlen($data);
            },
        ]);
        curl_exec($ch);
        curl_close($ch);
        if ($started) exit;
    }
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'The file server did not give the file (HTTP ' . ($status ?? 0) . ').';
    exit;
}
