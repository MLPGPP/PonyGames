<?php
/**
 * Admin: the archive's builds. Everything on the file server next to what the
 * site has, with what doesn't match (inc/archive_files.php):
 *  - on the file server, but no game on the site uses it;
 *  - a download on the site whose folder isn't on the file server;
 *  - no MD5 / no hash file (.<id>.in.hash), or different MD5s for one build;
 * the trash (removed builds: restore, delete for good; deleted by itself after
 * ARCHIVE_TRASH_DAYS), and filling in missing MD5s (admin/builds.php md5-next).
 */

declare(strict_types=1);
require __DIR__ . '/../inc/screenshots.php'; // content.php
require __DIR__ . '/../inc/admin_ui.php';
require_once __DIR__ . '/../inc/archive_files.php';
require_once __DIR__ . '/../inc/mods.php'; // mod builds (their own folder)

$csrf = admin_require();
$view = in_array($_GET['view'] ?? '', ['trash', 'check', 'mods', 'unused'], true) ? $_GET['view'] : 'builds';
$canManage = admin_can_manage_accounts();
$games = all_games();
$site = archive_site_builds($games);
$error = '';

const MOD_ARCHIVE_PROBLEMS = [
    'not-on-site' => ['Not on the site', 'In the mods folder, but no mod on the site has a download for it'],
    'missing' => ['Folder missing', 'A download on the site, but the build is not in the mods folder: its link is broken'],
    'no-md5' => ['No MD5', 'A download on the site without MD5'],
    'md5-mixed' => ['MD5s differ', 'Downloads of this build have different MD5s'],
    'still-there' => ['Removed, still there', 'Removed on the site, but the folder is still in the mods folder'],
    'empty' => ['Empty folder', 'The folder has no files'],
];

const ARCHIVE_PROBLEMS = [
    'not-on-site' => ['Not on the site', 'On the file server, but no game on the site has a download for it'],
    'missing' => ['Folder missing', 'A download on the site, but the build is not on the file server'],
    'no-md5' => ['No MD5', 'A download on the site without MD5 (Build Hash)'],
    'no-hash' => ['No hash file', 'The folder has no .<id>.in.hash'],
    'md5-mixed' => ['MD5s differ', 'Downloads of this build have different MD5s'],
    'hash-differs' => ['Hash file differs', 'The MD5 in .<id>.in.hash is not the one on the site: the build may have changed or broken'],
    'flash-missing' => ['Not on Flash', 'A .swf build that has no <id>/game.swf in the Flash folder (flash.mare.by)'],
    'flash-orphan' => ['Only on Flash', 'In the Flash folder, but there is no build folder for it'],
    'hash-unknown' => ['Hash not checked', 'The hash file hasn\'t been read yet (press "Check the hash files")'],
];

if ($view === 'builds') {
    $server = [];
    try {
        $server = archive_files(!empty($_GET['fresh']));
        // a kept list from before an upload doesn't have the new build yet: then get it again
        if (empty($_GET['fresh']) && array_diff(array_map('strval', array_keys(array_filter($site, fn($us) => (bool)array_filter($us, fn($u) => empty($u['removed']))))), array_map('strval', array_keys($server)))
            && time() - archive_files_at('archive-files.json') > 30) $server = archive_files(true);
    } catch (Throwable $e) {
        $error = $e->getMessage();
        // without the file list: at least which folders there are
        try { foreach (fb_enabled() ? fb_numbered_folders(fb_builds_path()) : [] as $id) $server[(string)$id] = ['files' => [], 'size' => 0, 'primary' => '', 'hash' => null]; }
        catch (Throwable $e2) { $error .= ' ' . $e2->getMessage(); }
    }
    $counts = archive_counts();
    $hashes = archive_hashes();
    $flash = null;
    try { $flash = archive_flash(!empty($_GET['fresh'])); } catch (Throwable $e) { $error .= ($error !== '' ? ' ' : '') . $e->getMessage(); }
    $rows = [];
    foreach (array_unique(array_merge(array_map('strval', array_keys($server)), array_map('strval', array_keys($site)), array_map('strval', array_keys($flash ?? [])))) as $id) {
        $uses = array_values(array_filter($site[$id] ?? [], fn($u) => empty($u['removed'])));
        $removed = array_values(array_filter($site[$id] ?? [], fn($u) => !empty($u['removed'])));
        $s = $server[$id] ?? null;
        $onFlash = isset($flash[$id]);
        if (!$s && !$uses && !$onFlash) continue; // only in the trash: see the trash
        $md5s = array_values(array_unique(array_filter(array_column($uses, 'md5'))));
        $p = [];
        if ($s && !$uses && !$removed) $p[] = 'not-on-site';
        if (!$s && $uses && $server) $p[] = 'missing';
        if ($s && $uses && in_array('', array_column($uses, 'md5'), true)) $p[] = 'no-md5';
        if ($s && ($s['hash'] ?? null) === false) $p[] = 'no-hash';
        if ($s && ($s['hash'] ?? null) === null) $p[] = 'hash-unknown';
        $inHash = $hashes[$id] ?? '';
        if ($s && $inHash !== '' && $inHash !== 'invalid' && array_diff(array_map('strtoupper', $md5s), [$inHash])) $p[] = 'hash-differs';
        if (count($md5s) > 1) $p[] = 'md5-mixed';
        $swf = archive_swf($s);
        if ($flash !== null && $swf !== '' && !$onFlash) $p[] = 'flash-missing';
        if ($onFlash && !$s && $server) $p[] = 'flash-orphan';
        $rows[$id] = ['id' => $id, 'server' => $s, 'uses' => $uses, 'removed' => $removed, 'md5' => $md5s, 'problems' => $p, 'count' => $counts[$id] ?? null,
            'swf' => $swf, 'flash' => $onFlash];
    }
    uksort($rows, fn($a, $b) => (int)$b <=> (int)$a); // newest first
    $tally = array_fill_keys(array_keys(ARCHIVE_PROBLEMS), 0);
    foreach ($rows as $r) foreach ($r['problems'] as $p) $tally[$p]++;
    $show = (string)($_GET['show'] ?? 'problems');
    $q = trim((string)($_GET['q'] ?? ''));
    $shown = array_values(array_filter($rows, function ($r) use ($show, $q) {
        if ($show === 'problems' && !$r['problems']) return false;
        if ($show === 'flash' && $r['swf'] === '' && !$r['flash']) return false;
        if (isset(ARCHIVE_PROBLEMS[$show]) && !in_array($show, $r['problems'], true)) return false;
        if ($q === '') return true;
        if ($q === $r['id']) return true;
        foreach ($r['uses'] as $u) if (mb_stripos($u['title'], $q) !== false) return true;
        return $r['server'] && mb_stripos($r['server']['primary'], $q) !== false;
    }));
    $perPage = 100;
    $pages = max(1, (int)ceil(count($shown) / $perPage));
    $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
    $shownPage = array_slice($shown, ($page - 1) * $perPage, $perPage);
    $needMd5 = count(array_filter($rows, fn($r) => array_intersect(['no-md5', 'no-hash', 'hash-unknown'], $r['problems']) && $r['server']));
    $totalSize = array_sum(array_map(fn($s) => (int)$s['size'], $server));
    $flashCount = count(array_filter($rows, fn($r) => $r['swf'] !== '' || $r['flash']));
} elseif ($view === 'mods') {
    // the mod builds on the archive (games.mare.by/m/files) next to the mods that use them: like the game builds
    $modServer = [];
    try {
        $modServer = archive_mod_files(!empty($_GET['fresh']));
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    $modSite = archive_mod_site_builds();
    // a kept list from before an upload doesn't have the new build yet: then get it again
    $used = array_keys(array_filter($modSite, fn($us) => (bool)array_filter($us, fn($u) => !$u['removed'])));
    if ($error === '' && empty($_GET['fresh']) && array_diff(array_map('strval', $used), array_map('strval', array_keys($modServer)))
        && time() - archive_files_at('archive-mod-files.json') > 30) {
        try { $modServer = archive_mod_files(true); } catch (Throwable $e) { $error = $e->getMessage(); }
    }
    $counts = archive_counts('mods');
    $rows = [];
    foreach (array_unique(array_merge(array_map('strval', array_keys($modServer)), array_map('strval', array_keys($modSite)))) as $id) {
        $uses = array_values(array_filter($modSite[$id] ?? [], fn($u) => !$u['removed']));
        $removed = array_values(array_filter($modSite[$id] ?? [], fn($u) => $u['removed']));
        $s = $modServer[$id] ?? null;
        if (!$s && !$uses) continue; // only in the trash or deleted for good: see the trash
        $md5s = array_values(array_unique(array_filter(array_column($uses, 'md5'))));
        $p = [];
        if ($s && !$uses && !$removed) $p[] = 'not-on-site';
        if ($s && !$uses && $removed) $p[] = 'still-there';
        if (!$s && $uses && $modServer) $p[] = 'missing';
        if ($s && $uses && in_array('', array_column($uses, 'md5'), true)) $p[] = 'no-md5';
        if (count($md5s) > 1) $p[] = 'md5-mixed';
        if ($s && !$s['files']) $p[] = 'empty';
        $rows[$id] = ['id' => $id, 'server' => $s, 'uses' => $uses, 'removed' => $removed, 'md5' => $md5s, 'problems' => $p, 'count' => $counts[$id] ?? null];
    }
    uksort($rows, fn($a, $b) => (int)$b <=> (int)$a); // newest first
    $tally = array_fill_keys(array_keys(MOD_ARCHIVE_PROBLEMS), 0);
    foreach ($rows as $r) foreach ($r['problems'] as $p) $tally[$p]++;
    $show = (string)($_GET['show'] ?? 'problems');
    $q = trim((string)($_GET['q'] ?? ''));
    $shown = array_values(array_filter($rows, function ($r) use ($show, $q) {
        if ($show === 'problems' && !$r['problems']) return false;
        if (isset(MOD_ARCHIVE_PROBLEMS[$show]) && !in_array($show, $r['problems'], true)) return false;
        if ($q === '') return true;
        if ($q === $r['id']) return true;
        foreach ($r['uses'] as $u) if (mb_stripos($u['title'], $q) !== false) return true;
        return $r['server'] && mb_stripos($r['server']['primary'], $q) !== false;
    }));
    $perPage = 100;
    $pages = max(1, (int)ceil(count($shown) / $perPage));
    $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
    $shownPage = array_slice($shown, ($page - 1) * $perPage, $perPage);
    $totalSize = array_sum(array_map(fn($s) => (int)$s['size'], $modServer));
} elseif ($view === 'unused') {
    // builds on the file server that no game on the site has: whose they are, duplicates, add or clear away (inc/archive_unused.php)
    require_once __DIR__ . '/../inc/archive_unused.php';
    require_once __DIR__ . '/../inc/sheet_compare.php';
    $um = (string)($_POST['kind'] ?? $_GET['kind'] ?? '') === 'mods'; // the mod builds (their own folder)
    $what = $um ? 'mod' : 'game';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $msg = $bad = [];
        if (!admin_csrf_ok()) $bad[] = 'the form was too old, try again';
        else try {
            $serverNow = $um ? archive_mod_files() : archive_files();
            $siteNow = $um ? archive_mod_site_builds() : archive_site_builds((array)(load_content('games')['games'] ?? []));
            $hashesNow = $um ? unused_mod_hashes([], 0) : archive_hashes();
            $flashNow = null;
            if (!$um) try { $flashNow = archive_flash(); } catch (Throwable $e) { /* no Flash folder */ }
            $free = fn(string $b) => (bool)preg_match('/^\d+$/', $b) && isset($serverNow[$b]) && !isset($siteNow[$b]);
            $one = (string)($_POST['one'] ?? '');
            $pick = $one !== '' ? [$one] : array_values(array_unique(array_map('strval', (array)($_POST['builds'] ?? []))));
            $how = $one !== '' ? 'add' : (string)($_POST['how'] ?? '');
            $skip = array_filter($pick, fn($b) => !$free($b));
            foreach ($skip as $b) $bad[] = $b . ': not a build on the file server without a ' . $what . ' (any more)';
            $pick = array_values(array_filter($pick, $free));
            if (!$pick && !$skip) throw new RuntimeException('tick at least one build');
            if ($how === 'trash') {
                if (!$canManage) throw new RuntimeException('only the owner and admins may remove builds');
                $done = [];
                if ($um) fb_collection('mods');
                try {
                    foreach ($pick as $b) {
                        try { fb_trash_build((int)$b); $done[] = $b; } catch (Throwable $e) { $bad[] = $b . ': ' . $e->getMessage(); }
                    }
                } finally {
                    fb_collection('games');
                }
                if ($done) {
                    $msg[] = 'Moved ' . count($done) . ($um ? ' mod' : '') . ' build' . (count($done) === 1 ? '' : 's') . ' to the trash on the file server (' . implode(', ', $done) . '). Restore them, or delete them for good, under Trash.';
                    discord_send('submissions', ['title' => count($done) . ' unused' . ($um ? ' mod' : '') . ' build' . (count($done) === 1 ? '' : 's') . ' moved to the trash', 'description' => ($um ? 'Mod builds ' : 'Builds ') . implode(', ', $done) . ' (no ' . $what . ' on the site had them)',
                        'color' => DISCORD_COLORS['report'], 'fields' => [['By', admin_who(), true]]]);
                }
            } elseif ($how === 'add') {
                $data = load_content($um ? 'mods' : 'games');
                $done = [];
                $noMd5 = [];
                foreach ($pick as $b) {
                    $gid = trim((string)($_POST['game'][$b] ?? ''));
                    if ($gid === '') { $bad[] = $b . ': no ' . $what . ' given'; continue; }
                    try {
                        $md5 = strtoupper((string)($hashesNow[$b] ?? ''));
                        $t = $um ? unused_mod_add($data, $b, $gid, (string)($_POST['label'][$b] ?? ''), (string)($_POST['version'][$b] ?? ''), $md5)
                            : unused_add($data, $b, $gid, (string)($_POST['label'][$b] ?? ''), (string)($_POST['version'][$b] ?? ''), $md5, isset($flashNow[$b]));
                        $done[] = $b . ' → #' . $gid . ' ' . $t;
                        if (!$um && strlen($md5) !== 32) $noMd5[$b] = (string)($serverNow[$b]['primary'] ?? ''); // worked out after the page answered
                    } catch (Throwable $e) { $bad[] = $b . ': ' . $e->getMessage(); }
                }
                if ($done) {
                    save_content($um ? 'mods' : 'games', $data, 'Archive → Not on the site: added ' . count($done) . ($um ? ' mod' : '') . ' build' . (count($done) === 1 ? '' : 's') . ' to ' . $what . 's: ' . implode('; ', array_slice($done, 0, 20)) . (count($done) > 20 ? '…' : ''));
                    $msg[] = 'Added ' . implode('; ', $done) . '.';
                    if ($noMd5) { archive_make_md5_later($noMd5); $msg[] = 'The MD5 of ' . implode(', ', array_keys($noMd5)) . ' is being worked out on the file server; it is filled in by itself.'; }
                }
            } else throw new RuntimeException('pick what to do with the ticked builds');
        } catch (Throwable $e) { $bad[] = $e->getMessage(); }
        $_SESSION['admin_flash'] = trim(implode(' ', $msg) . ($bad ? ' Not done: ' . implode('; ', array_slice($bad, 0, 10)) . (count($bad) > 10 ? '…' : '') : '')) ?: 'Nothing was done.';
        header('Location: archive.php?' . http_build_query(array_filter(['view' => 'unused', 'kind' => $um ? 'mods' : '', 'fresh' => 1, 'show' => (string)($_POST['show'] ?? '')])));
        exit;
    }
    $server = [];
    try { $server = $um ? archive_mod_files(!empty($_GET['fresh'])) : archive_files(!empty($_GET['fresh'])); } catch (Throwable $e) { $error = $e->getMessage(); }
    // which game the sheet says each build is of (its "archive build id"); the mods tab only has what the site wrote
    $sheetRows = [];
    $sheetNote = '';
    if (!$um) try {
        $export = sheet_export_cached(!empty($_GET['fresh']));
        foreach ((array)($export['games'] ?? []) as $gid => $rowsOf) foreach ((array)$rowsOf as $r) {
            $b = src_val($r, 'build');
            if (preg_match('/^\d+$/', $b)) $sheetRows[$b][] = ['game' => (string)$gid, 'title' => src_val($r, 'title'), 'version' => src_val($r, 'version'), 'platform' => src_val($r, 'platform'), 'type' => src_val($r, 'type')];
        }
    } catch (Throwable $e) { $sheetNote = 'The sheet could not be read, so only guesses from the file names: ' . $e->getMessage(); }
    $owners = $um ? all_mods() : $games; // id => game / mod
    $unused = $um ? unused_mod_builds($server, archive_mod_site_builds(), $owners, archive_counts('mods'))
        : unused_builds($server, $site, array_values($games), archive_hashes(), archive_counts(), $sheetRows);
    $flash = null;
    if (!$um) try { $flash = archive_flash(); } catch (Throwable $e) { /* no Flash folder */ }
    $show = in_array($_GET['show'] ?? '', ['dup', 'sheet', 'guess', 'none'], true) ? $_GET['show'] : 'all';
    $tallyU = ['all' => count($unused), 'dup' => 0, 'sheet' => 0, 'guess' => 0, 'none' => 0];
    foreach ($unused as $u) {
        if ($u['dup']) $tallyU['dup']++;
        if ($u['why'] === 'sheet') $tallyU['sheet']++;
        elseif ($u['game']) $tallyU['guess']++;
        else $tallyU['none']++;
    }
    $shownU = array_filter($unused, fn($u) => match ($show) {
        'dup' => (bool)$u['dup'], 'sheet' => $u['why'] === 'sheet', 'guess' => $u['game'] && $u['why'] !== 'sheet', 'none' => !$u['game'], default => true });
    $noMd5 = count(array_filter($unused, fn($u) => $u['md5'] === ''));
} elseif ($view === 'check') {
    // live checks: can this web server reach everything, and are its limits right for uploads?
    $checks = [];
    $check = function (string $name, callable $fn) use (&$checks): void {
        $t = microtime(true);
        try {
            [$state, $detail] = $fn();
        } catch (Throwable $e) {
            [$state, $detail] = ['bad', $e->getMessage()];
        }
        $checks[] = ['name' => $name, 'state' => $state, 'detail' => $detail, 'ms' => (int)round((microtime(true) - $t) * 1000)];
    };
    $get = function (string $url, int $timeout = 20): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'PonyGames (' . site_url() . ')']);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new RuntimeException('could not be reached: ' . $err);
        return [$code, (string)$body];
    };
    $archiveBase = preg_replace('#^(https?://[^/]+).*$#', '$1', env('ARCHIVE_FILES_URL', 'https://games.mare.by/files'));

    $check('PHP on this server', function () {
        $chunk = fb_chunk_size();
        $state = function_exists('curl_init') ? ($chunk >= 8 << 20 ? 'ok' : 'warn') : 'bad';
        return [$state, (function_exists('curl_init') ? 'curl ✓' : 'curl is missing!') . ' · post_max_size ' . ini_get('post_max_size') . ' · memory_limit ' . ini_get('memory_limit')
            . ' · max_execution_time ' . ini_get('max_execution_time') . 's → uploads go in pieces of ' . archive_size($chunk)
            . ($chunk < 8 << 20 ? ' (small: set post_max_size to 40M or more for faster uploads)' : '')];
    });
    $check('Settings in .env', function () {
        if (!fb_enabled()) return ['bad', 'FILEBROWSER_URL and/or FILEBROWSER_TOKEN are empty: uploading and the trash are off'];
        $have = fb_user_sources();
        $set = fb_source_name(env('FILEBROWSER_SOURCE'));
        $note = $set !== '' && $have && !in_array($set, $have, true) ? ' · FILEBROWSER_SOURCE="' . $set . '" is not one of the user\'s sources, so it is passed over: remove it from .env' : '';
        return [$have ? ($note !== '' ? 'warn' : 'ok') : 'warn', 'file server ' . env('FILEBROWSER_URL') . ' · the user\'s sources: ' . ($have ? implode(', ', $have) : 'could not be read')
            . ' · builds in source "' . fb_source() . '" ' . fb_show_path(fb_builds_path()) . ' · trash ' . fb_show_path(fb_trash_path())
            . ' · Flash in ' . (fb_flash_enabled() ? 'source "' . fb_flash_source() . '" ' . fb_show_path(fb_flash_path()) : 'none')
            . ' · token ' . str_repeat('•', 6) . substr(env('FILEBROWSER_TOKEN'), -4) . $note];
    });
    $check('Archive is up (' . $archiveBase . '/health)', function () use ($get, $archiveBase) {
        [$code, $body] = $get($archiveBase . '/health', 10);
        $j = json_decode($body, true);
        return $code === 200 && ($j['status'] ?? '') === 'healthy' ? ['ok', 'healthy'] : ['bad', 'HTTP ' . $code . ': ' . mb_substr(trim(strip_tags($body)), 0, 150)];
    });
    $check('List of builds (' . env('ARCHIVE_FILES_URL', 'https://games.mare.by/files') . ')', function () {
        $files = archive_files(true);
        $read = count(array_intersect_key(archive_hashes(), $files));
        return [$files ? 'ok' : 'warn', count($files) . ' build folders, ' . archive_size(array_sum(array_column($files, 'size')))
            . ' · the hash files (hidden, not in this list) are read through FileBrowser: ' . $read . ' of ' . count($files) . ' checked so far'];
    });
    $check('Download counts (' . env('ARCHIVE_COUNTS_URL', 'https://games.mare.by/count/all') . ')', function () use ($get) {
        $url = env('ARCHIVE_COUNTS_URL', 'https://games.mare.by/count/all');
        if (strtolower($url) === 'off') return ['warn', 'turned off (ARCHIVE_COUNTS_URL=off)'];
        [$code, $body] = $get($url, 20);
        $list = json_decode($body, true);
        $kept = is_file(archive_counts_file()) ? (int)(json_decode((string)file_get_contents(archive_counts_file()), true)['at'] ?? 0) : 0;
        return is_array($list) ? ['ok', count($list) . ' counts · the site\'s copy is ' . ($kept ? 'from ' . date('Y-m-d H:i', $kept) : 'not made yet (it comes after the next page view)')]
            : ['bad', 'HTTP ' . $code . ': not a list'];
    });
    $check('List of mod builds (' . archive_mod_files_url() . ')', function () {
        if (strtolower(archive_mod_files_url()) === 'off') return ['warn', 'turned off (ARCHIVE_MOD_FILES_URL=off)'];
        $files = archive_mod_files(true);
        return ['ok', count($files) . ' mod build folders, ' . archive_size(array_sum(array_column($files, 'size')))];
    });
    $check('Mod download counts (' . archive_counts_url('mods') . ')', function () use ($get) {
        $url = archive_counts_url('mods');
        if (strtolower($url) === 'off') return ['warn', 'turned off (ARCHIVE_MOD_COUNTS_URL=off)'];
        [$code, $body] = $get($url, 20);
        $list = json_decode($body, true);
        $kept = archive_counts_at('mods');
        return is_array($list) ? ['ok', count($list) . ' counts · the site\'s copy is ' . ($kept ? 'from ' . date('Y-m-d H:i', $kept) : 'not made yet (it comes after the next page view)')]
            : ['bad', 'HTTP ' . $code . ': not a list'];
    });
    $check('File server: builds folder', function () {
        if (!fb_enabled()) return ['warn', 'not set up'];
        $ids = fb_numbered_folders(fb_builds_path());
        return [$ids ? 'ok' : 'warn', count($ids) . ' numbered folders in ' . fb_show_path(fb_builds_path()) . ($ids ? ' (highest ' . max($ids) . ')' : ' — is FILEBROWSER_BUILDS_PATH right?')];
    });
    $check('File server: trash folder', function () {
        if (!fb_enabled()) return ['warn', 'not set up'];
        $t = archive_trash();
        return ['ok', count($t) . ' folders in ' . fb_trash_path() . (count($t) ? '' : ' (it is made the first time a build is removed)')];
    });
    $check('File server: Flash folder (flash.mare.by)', function () {
        if (strtolower(env('FILEBROWSER_FLASH_SOURCE')) === 'off') return ['warn', 'Turned off (FILEBROWSER_FLASH_SOURCE=off): an uploaded .swf is not copied to the Flash folder'];
        if (!fb_flash_enabled()) return ['warn', 'No Flash folder found: the FileBrowser user has the sources "' . implode('", "', fb_user_sources()) . '", none called "f" or "flash". Add the Flash folder as a source for this user, or set FILEBROWSER_FLASH_SOURCE in .env to the right one. Until then an uploaded .swf is not copied as <id>/game.swf.'];
        [$code, $res] = fb_call('GET', '/api/resources/items', ['source' => fb_flash_source(), 'path' => fb_flash_path() . '/', 'only' => 'folders'], null, [], 30);
        if ($code !== 200 || !is_array($res)) throw fb_error('Could not list the Flash folder (source "' . fb_flash_source() . '")', $code, $res);
        $n = count(array_filter((array)($res['folders'] ?? []), fn($f) => preg_match('/^\d+$/', (string)(is_array($f) ? ($f['name'] ?? '') : $f))));
        return ['ok', 'source "' . fb_flash_source() . '" ' . fb_show_path(fb_flash_path()) . ' · ' . $n . ' numbered folders'];
    });
    $check('Next build id', function () {
        if (!fb_enabled()) return ['warn', 'not set up'];
        [$next, $why] = fb_next_build_id_why(array_values(all_games()));
        return ['ok', 'a new upload gets build id ' . $next . ($why !== '' ? ' · ' . $why : '')];
    });
    // mod builds: their own folder and numbers (inc/filebrowser.php fb_collection('mods'))
    $check('File server: mods folder', function () {
        if (!fb_enabled()) return ['warn', 'not set up'];
        if (!fb_mods_enabled()) return ['warn', 'No mods folder yet: the FileBrowser user has the sources "' . implode('", "', fb_user_sources()) . '", none called "m" or "mods". Add the mods folder as a source for this user (or set FILEBROWSER_MODS_SOURCE in .env). Until then mods can only have links, no uploads.'];
        fb_collection('mods');
        try {
            $ids = fb_numbered_folders(fb_builds_path());
            $trash = fb_numbered_folders(fb_trash_path());
            return ['ok', 'source "' . fb_source() . '" ' . fb_show_path(fb_builds_path()) . ' · ' . count($ids) . ' numbered folders' . ($ids ? ' (highest ' . max($ids) . ')' : '')
                . ' · trash ' . fb_show_path(fb_trash_path()) . ': ' . count($trash) . ' folders'];
        } finally {
            fb_collection('games');
        }
    });
    $check('Next mod build number', function () {
        if (!fb_mods_enabled()) return ['warn', 'no mods folder yet'];
        fb_collection('mods');
        try {
            [$next, $why] = fb_next_build_id_why(array_values(all_mods()));
            return ['ok', 'a new mod upload gets number ' . $next . ($why !== '' ? ' · ' . str_replace('build id', 'number', $why) : '')];
        } finally {
            fb_collection('games');
        }
    });
    if (function_exists('sheet_sync_enabled') && sheet_sync_enabled()) {
        $check('Google Sheet script', function () {
            $r = sheet_post(['action' => 'nextId'], 20);
            return ['ok', 'reachable · the sheet gives the next new game id ' . (int)($r['nextId'] ?? 0)];
        });
    }
} else {
    // the trash; first delete what has been in there too long
    $purged = 0;
    $forgot = [];
    $trash = [];
    try {
        $purged = archive_purge_old();
        $forgot = archive_forget_unused_now();
        if ($forgot) $site = archive_site_builds((array)(load_content('games')['games'] ?? []));
        if ($purged) $site = archive_site_builds((array)(load_content('games')['games'] ?? []));
        $trash = fb_enabled() ? archive_trash() : [];
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    // the mods' trash: their own folder (inc/filebrowser.php fb_collection('mods'))
    $modTrash = [];
    $modByTrash = [];
    $modKept = [];
    if (fb_mods_enabled()) {
        try {
            $purged += archive_purge_old_mods();
            fb_collection('mods');
            $modTrash = archive_trash();
        } catch (Throwable $e) {
            $error = ($error ?? '') . ' Mods: ' . $e->getMessage();
        } finally {
            fb_collection('games');
        }
        foreach (all_mods() as $mm) foreach ((array)($mm['removedBuilds'] ?? []) as $r) {
            if (!empty($r['purged'])) $modKept[] = ['build' => (string)$r['build'], 'mod' => (int)$mm['id'], 'title' => (string)$mm['title'], 'purged' => (string)$r['purged']];
            else $modByTrash[basename((string)$r['trash'])] = $r + ['mod' => (int)$mm['id'], 'title' => (string)$mm['title']];
        }
        usort($modKept, fn($a, $b) => (int)$b['build'] <=> (int)$a['build']);
    }
    $modCounts = archive_counts('mods');
    foreach ($modKept as &$k) $k['count'] = (int)($modCounts[$k['build']] ?? 0);
    unset($k);
    $byTrash = [];
    foreach ($site as $id => $uses) foreach ($uses as $u) if (!empty($u['removed']) && empty($u['purged'])) $byTrash[basename($u['trash'])] = $u + ['build' => (string)$id];
    $days = (int)env('ARCHIVE_TRASH_DAYS', '30');
    // deleted for good, id kept
    $kept = [];
    $counts = archive_counts();
    foreach ((array)(load_content('games')['games'] ?? []) as $g) {
        foreach ((array)($g['removedBuilds'] ?? []) as $r) {
            if (empty($r['purged'])) continue;
            $kept[] = ['build' => (string)$r['build'], 'game' => (string)$g['id'], 'title' => (string)$g['title'], 'purged' => (string)$r['purged'], 'count' => (int)($counts[(string)$r['build']] ?? 0)];
        }
    }
    usort($kept, fn($a, $b) => (int)$b['build'] <=> (int)$a['build']);
}

$link = fn(array $set) => 'archive.php?' . http_build_query(array_filter(array_merge(['view' => in_array($view, ['trash', 'mods', 'unused'], true) ? $view : null, 'show' => $show ?? null, 'q' => $q ?? null], $set), fn($v) => $v !== null && $v !== ''));

admin_head('Archive');
admin_nav('archive');
?>
<main class="archive" data-archive data-csrf="<?= h($csrf) ?>">
  <h2>Archive</h2>
  <p class="tabs">
    <a href="archive.php" class="<?= $view === 'builds' ? 'on' : '' ?>">Builds</a>
    <a href="archive.php?view=unused" class="<?= $view === 'unused' ? 'on' : '' ?>" title="Builds on the file server that no game on the site has: whose they are, duplicates, add or clear away">Not on the site</a>
    <a href="archive.php?view=mods" class="<?= $view === 'mods' ? 'on' : '' ?>">Mod builds</a>
    <a href="archive.php?view=trash" class="<?= $view === 'trash' ? 'on' : '' ?>">Trash</a>
    <a href="archive.php?view=check" class="<?= $view === 'check' ? 'on' : '' ?>">Check</a>
  </p>
<?php if (!empty($_SESSION['admin_flash'])): ?><p class="flash"><?= h($_SESSION['admin_flash']) ?></p><?php unset($_SESSION['admin_flash']); endif ?>
<?php if (!fb_enabled()): ?><p class="flash flash--error">The file server isn't set up (FILEBROWSER_URL and FILEBROWSER_TOKEN in .env): this page can show, but not change anything.</p><?php endif ?>
<?php if ($error !== ''): ?><p class="flash flash--error"><?= h($error) ?></p><?php endif ?>

<?php if ($view === 'builds'): ?>
  <p class="muted"><?= count($server) ?> builds on the file server (<?= h(archive_size($totalSize)) ?>), <?= count(array_filter($rows, fn($r) => (bool)$r['uses'])) ?> used on the site.
    List from <?= h(env('ARCHIVE_FILES_URL', 'https://games.mare.by/files')) ?>, at most 10 minutes old · <a href="<?= h($link(['fresh' => 1])) ?>">get it again</a></p>

  <div class="archive-problems">
<?php foreach (ARCHIVE_PROBLEMS as $k => [$label, $hint]): ?>
    <a href="<?= h($link(['show' => $k, 'page' => null])) ?>" class="archive-problem<?= $show === $k ? ' on' : '' ?><?= $tally[$k] ? ' has' : '' ?>" title="<?= h($hint) ?>"><strong><?= $tally[$k] ?></strong> <?= h($label) ?></a>
<?php endforeach ?>
    <a href="archive.php?view=unused" class="archive-problem" title="Whose they are, duplicates, add them to a game or clear them away">Sort out the ones not on the site →</a>
    <a href="<?= h($link(['show' => 'flash', 'page' => null])) ?>" class="archive-problem<?= $show === 'flash' ? ' on' : '' ?>" title="Builds with a .swf, and what's in the Flash folder (flash.mare.by)"><strong><?= $flashCount ?></strong> Flash builds<?= $flash === null ? ' (no Flash folder)' : '' ?></a>
  </div>

<?php if (fb_enabled() && $flash !== null && $tally['flash-missing']): ?>
  <div class="archive-md5">
    <p><strong><?= $tally['flash-missing'] ?></strong> .swf build<?= $tally['flash-missing'] === 1 ? ' is' : 's are' ?> not in the Flash folder yet: copy <?= $tally['flash-missing'] === 1 ? 'it' : 'them' ?> there as &lt;id&gt;/game.swf so flash.mare.by can play <?= $tally['flash-missing'] === 1 ? 'it' : 'them' ?>.</p>
    <button type="button" data-flash-run data-ids="<?= h(implode(',', array_map(fn($r) => $r['id'], array_filter($rows, fn($r) => in_array('flash-missing', $r['problems'], true))))) ?>">Copy them to Flash</button> <span class="muted" data-flash-status></span>
  </div>
<?php endif ?>

<?php if (fb_enabled() && $needMd5): ?>
  <div class="archive-md5">
    <p><strong><?= $needMd5 ?></strong> build<?= $needMd5 === 1 ? '' : 's' ?> on the file server to check: hash file not read yet, no hash file, or no MD5 on the site. The hash files are read through FileBrowser (games.mare.by/files doesn't list them). A build without hash file gets one (the file server works out the MD5, in the MLPGPPTools format), and downloads without MD5 get the one from the hash file (and so the sheet's Build Hash).</p>
    <button type="button" data-md5-run>Check the hash files</button> <span class="muted" data-md5-status></span>
  </div>
<?php endif ?>

  <form method="get" class="search">
    <select name="show">
      <option value="problems"<?= $show === 'problems' ? ' selected' : '' ?>>With a problem (<?= count(array_filter($rows, fn($r) => (bool)$r['problems'])) ?>)</option>
      <option value="all"<?= $show === 'all' ? ' selected' : '' ?>>All builds (<?= count($rows) ?>)</option>
      <option value="flash"<?= $show === 'flash' ? ' selected' : '' ?>>Flash builds (<?= $flashCount ?>)</option>
<?php foreach (ARCHIVE_PROBLEMS as $k => [$label]): ?>
      <option value="<?= $k ?>"<?= $show === $k ? ' selected' : '' ?>><?= h($label) ?> (<?= $tally[$k] ?>)</option>
<?php endforeach ?>
    </select>
    <input type="search" name="q" value="<?= h($q) ?>" placeholder="Build id, game or file">
    <button>Show</button>
  </form>

  <table class="list archive-list">
    <tr><th>Build</th><th>File</th><th>Game</th><th>MD5</th><th>⤓</th><th>Problems</th></tr>
<?php foreach ($shownPage as $r): $s = $r['server']; ?>
    <tr>
      <td><a href="https://games.mare.by/<?= h($r['id']) ?>" target="_blank" rel="noopener"><strong><?= h($r['id']) ?></strong></a></td>
      <td><?php if ($s): ?><?= h($s['primary']) ?><br><span class="muted"><?= h(archive_size((int)$s['size'])) ?><?= count($s['files']) > 1 ? ' · ' . count($s['files']) . ' files' : '' ?><?= ($s['hash'] ?? null) === true ? ' · hash file' : '' ?></span><?php else: ?><span class="muted">not on the file server</span><?php endif ?>
<?php if ($r['flash']): ?><br><a href="https://flash.mare.by/g?id=<?= h($r['id']) ?>" target="_blank" rel="noopener" class="tag">▶ Flash</a><?php elseif ($r['swf'] !== '' && $flash !== null && fb_enabled()): ?><br><button type="button" class="small" data-archive-do="flash-copy" data-build="<?= h($r['id']) ?>">Copy to Flash</button><?php endif ?></td>
      <td>
<?php foreach ($r['uses'] as $u): ?>
        <a href="games.php?id=<?= h(urlencode($u['game'])) ?>"><?= h($u['title']) ?></a> <span class="muted"><?= h(trim($u['label'] . ' ' . $u['version'])) ?><?= $u['hidden'] ? ' · hidden download' : '' ?><?= $u['gameHidden'] ? ' · game hidden' : '' ?></span><br>
<?php endforeach ?>
<?php foreach ($r['removed'] as $u): ?>
        <span class="muted">removed from <a href="games.php?id=<?= h(urlencode($u['game'])) ?>"><?= h($u['title']) ?></a> <?= h($u['at']) ?><?= $u['purged'] ? ' (deleted for good)' : '' ?></span><br>
<?php endforeach ?>
      </td>
      <td class="mono"><?php if (!$r['md5']): ?><span class="muted">—</span><?php else: foreach ($r['md5'] as $m): ?><span class="md5" title="<?= h($m) ?> (click to copy)" data-copy="<?= h($m) ?>"><?= h(substr($m, 0, 8)) ?>…</span><?php endforeach; endif ?></td>
      <td><?= $r['count'] !== null ? number_format((int)$r['count']) : '' ?></td>
      <td class="problems"><?php foreach ($r['problems'] as $p): ?><span class="tag tag--open" title="<?= h(ARCHIVE_PROBLEMS[$p][1]) ?>"><?= h(ARCHIVE_PROBLEMS[$p][0]) ?></span><?php endforeach ?></td>
    </tr>
<?php endforeach ?>
<?php if (!$shownPage): ?><tr><td colspan="6" class="muted">Nothing here<?= $show === 'problems' ? ': no problems found' : '' ?>.</td></tr><?php endif ?>
  </table>
<?php if ($pages > 1): ?>
  <p class="pager"><?php for ($i = 1; $i <= $pages; $i++): ?><a href="<?= h($link(['page' => $i])) ?>" class="<?= $i === $page ? 'on' : '' ?>"><?= $i ?></a> <?php endfor ?></p>
<?php endif ?>

<?php elseif ($view === 'unused'):
    $kindQ = $um ? '&amp;kind=mods' : '';
    $buildUrl = fn(string $b) => $um ? mod_build_url($b) : 'https://games.mare.by/' . $b;
    $ownerUrl = fn(array $o) => $um ? 'mods.php?id=' . urlencode((string)$o['id']) : 'games.php?id=' . urlencode((string)$o['id']); ?>
  <p class="tabs archive-unused__kind">
    <a href="archive.php?view=unused" class="<?= $um ? '' : 'on' ?>">Game builds</a>
    <a href="archive.php?view=unused&amp;kind=mods" class="<?= $um ? 'on' : '' ?>">Mod builds</a>
  </p>
<?php if ($um): ?>
  <p class="muted"><?= $tallyU['all'] ?> mod builds are in the mods folder without any mod on the site having them. For each: a guess of its mod from the file name,
    and whether it is a <strong>duplicate</strong> of another mod build (the same MD5 from the hash files, else the same file name and size). Add one to a mod (it becomes a download, and goes in the sheet's mods tab), or move it to the trash of the mods folder (put it back there, or delete it for good, under Trash).
    · <a href="archive.php?view=unused&amp;kind=mods&amp;fresh=1">get the list again</a></p>
<?php else: ?>
  <p class="muted"><?= $tallyU['all'] ?> builds are on the file server without any game on the site having them. For each: the game the Google Sheet gives it (its “archive build id”), else a guess from the file name;
    and whether it is a <strong>duplicate</strong> of another build (the same MD5 from the hash files, else the same file name and size). Add one to a game (it becomes a download with its mirrors, and goes in the sheet), or move it to the trash on the file server (restore it there, or delete it for good, under Trash).
    · <a href="archive.php?view=unused&amp;fresh=1">get the lists again</a></p>
<?php endif ?>
<?php if ($sheetNote !== ''): ?><p class="flash flash--error"><?= h($sheetNote) ?></p><?php endif ?>
<?php if ($noMd5): ?><p class="muted"><?= $noMd5 ?> of them have no MD5 known yet, so duplicates are found by file name and size only<?= $um ? ' (the hash files are read a bit more each time this page loads)' : ': “Check the hash files” under <a href="archive.php">Builds</a> reads them' ?>.</p><?php endif ?>
  <div class="archive-problems">
<?php foreach ($um ? ['all' => 'All', 'dup' => 'Duplicates', 'guess' => 'Mod guessed', 'none' => 'No mod found'] : ['all' => 'All', 'dup' => 'Duplicates', 'sheet' => 'Game known from the sheet', 'guess' => 'Game guessed', 'none' => 'No game found'] as $k => $label): ?>
    <a href="archive.php?view=unused<?= $kindQ ?>&amp;show=<?= $k ?>" class="archive-problem<?= $show === $k ? ' on' : '' ?><?= $tallyU[$k] ? ' has' : '' ?>"><strong><?= $tallyU[$k] ?></strong> <?= h($label) ?></a>
<?php endforeach ?>
  </div>
  <form method="post" class="archive-unused">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="show" value="<?= h($show) ?>"><input type="hidden" name="kind" value="<?= $um ? 'mods' : '' ?>">
    <p class="archive-unused__bar">
      <label><input type="checkbox" data-check-all="builds[]"> all shown</label>
      <button name="how" value="add" data-confirm="Add every ticked build to the <?= $what ?> in its row?">Add the ticked builds to their <?= $what ?></button>
<?php if ($canManage): ?>
      <button name="how" value="trash" class="danger" data-confirm="Move every ticked build to the trash on the file server? You can restore them under Trash, or delete them for good there.">Move the ticked builds to the trash</button>
<?php endif ?>
    </p>
    <table class="list archive-list">
      <tr><th></th><th>Build</th><th>File</th><th>Belongs to</th><th>Duplicate?</th><th>Add to <?= $what ?></th></tr>
<?php foreach ($shownU as $u): $s = $u['server']; $b = (string)$u['id']; $g = $u['game']; ?>
      <tr>
        <td><input type="checkbox" name="builds[]" value="<?= h($b) ?>"<?= $u['dup'] && $u['dup'][1] === 'same MD5' ? ' data-dup' : '' ?>></td>
        <td><a href="<?= h($buildUrl($b)) ?>" target="_blank" rel="noopener"><strong><?= h($b) ?></strong></a><?php if (isset($flash[$b])): ?><br><span class="tag">▶ Flash</span><?php endif ?></td>
        <td><?= h((string)$s['primary']) ?><br><span class="muted"><?= h(archive_size((int)$s['size'])) ?><?= count($s['files']) > 1 ? ' · ' . count($s['files']) . ' files' : '' ?><?= $u['count'] !== null ? ' · ⤓ ' . number_format((int)$u['count']) : '' ?><?= $u['md5'] !== '' ? ' · MD5 ' . h(substr($u['md5'], 0, 8)) . '…' : '' ?></span></td>
        <td>
<?php foreach ($u['sheet'] as $r): ?>
          <span title="This build's row in the sheet">Sheet: #<?= h($r['game']) ?> <?= h($r['title']) ?></span> <span class="muted"><?= h(trim($r['version'] . ' · ' . $r['platform'] . ($r['type'] !== '' ? ' · ' . $r['type'] : ''), ' ·')) ?><?= isset($games[$r['game']]) ? '' : ' · not on the site' ?></span><br>
<?php endforeach ?>
<?php if ($g && $u['why'] === 'duplicate'): ?>
          <span class="muted">the <?= $what ?> of build <?= h($u['dup'][0]) ?>:</span> <a href="<?= h($ownerUrl($g)) ?>">#<?= h((string)$g['id']) ?> <?= h($g['title']) ?></a>
<?php elseif ($g && $u['why'] === 'name'): ?>
          <span class="muted">guess from the file name (<?= (int)$u['pct'] ?>% alike):</span> <a href="<?= h($ownerUrl($g)) ?>">#<?= h((string)$g['id']) ?> <?= h($g['title']) ?></a>
<?php elseif (!$u['sheet']): ?>
          <span class="muted">no <?= $what ?> found</span>
<?php endif ?>
        </td>
        <td><?php if ($u['dup']): ?><span class="tag tag--open">duplicate</span> of <a href="<?= h($buildUrl($u['dup'][0])) ?>" target="_blank" rel="noopener"><?= h($u['dup'][0]) ?></a><?= $u['dup'][2] !== '' ? ' (' . h($u['dup'][2]) . ')' : '' ?><br><span class="muted"><?= h($u['dup'][1]) ?></span><?php else: ?><span class="muted">no</span><?php endif ?></td>
        <td class="nowrap">
          <input name="game[<?= h($b) ?>]" value="<?= $g ? h((string)$g['id']) : '' ?>" placeholder="<?= $um ? 'Mod id' : 'Game id' ?>" size="5" inputmode="numeric" title="The id of the <?= $what ?> this build belongs to">
          <input name="label[<?= h($b) ?>]" value="<?= h($u['label']) ?>" list="dl-platforms" placeholder="Platform" size="9">
          <input name="version[<?= h($b) ?>]" value="<?= h($u['version']) ?>" placeholder="Version" size="9">
          <button name="one" value="<?= h($b) ?>" class="small">Add</button>
        </td>
      </tr>
<?php endforeach ?>
<?php if (!$shownU): ?><tr><td colspan="6" class="muted">Nothing here.</td></tr><?php endif ?>
    </table>
    <datalist id="dl-platforms"><?php foreach (GAME_DOWNLOAD_LABELS as $pl): ?><option value="<?= h($pl) ?>"><?php endforeach ?></datalist>
  </form>

<?php elseif ($view === 'mods'): ?>
  <p class="muted"><?= count($modServer) ?> mod builds on the file server (<?= h(archive_size($totalSize)) ?>), <?= count(array_filter($rows, fn($r) => (bool)$r['uses'])) ?> used on the site.
    List from <?= h(archive_mod_files_url()) ?>, at most 10 minutes old · <a href="<?= h($link(['fresh' => 1])) ?>">get it again</a></p>

  <div class="archive-problems">
<?php foreach (MOD_ARCHIVE_PROBLEMS as $k => [$label, $hint]): ?>
    <a href="<?= h($link(['show' => $k, 'page' => null])) ?>" class="archive-problem<?= $show === $k ? ' on' : '' ?><?= $tally[$k] ? ' has' : '' ?>" title="<?= h($hint) ?>"><strong><?= $tally[$k] ?></strong> <?= h($label) ?></a>
<?php endforeach ?>
    <a href="archive.php?view=unused&amp;kind=mods" class="archive-problem" title="Whose they are, duplicates, add them to a mod or clear them away">Sort out the ones not on the site →</a>
  </div>

  <form method="get" class="search">
    <input type="hidden" name="view" value="mods">
    <select name="show">
      <option value="problems"<?= $show === 'problems' ? ' selected' : '' ?>>With a problem (<?= count(array_filter($rows, fn($r) => (bool)$r['problems'])) ?>)</option>
      <option value="all"<?= $show === 'all' ? ' selected' : '' ?>>All mod builds (<?= count($rows) ?>)</option>
<?php foreach (MOD_ARCHIVE_PROBLEMS as $k => [$label]): ?>
      <option value="<?= $k ?>"<?= $show === $k ? ' selected' : '' ?>><?= h($label) ?> (<?= $tally[$k] ?>)</option>
<?php endforeach ?>
    </select>
    <input type="search" name="q" value="<?= h($q) ?>" placeholder="Build number, mod or file">
    <button>Show</button>
  </form>

  <table class="list archive-list">
    <tr><th>Build</th><th>File</th><th>Mod</th><th>MD5</th><th>⤓</th><th>Problems</th></tr>
<?php foreach ($shownPage as $r): $s = $r['server']; ?>
    <tr>
      <td><a href="<?= h(mod_build_url($r['id'])) ?>" target="_blank" rel="noopener"><strong><?= h($r['id']) ?></strong></a></td>
      <td><?php if ($s): ?><?= h($s['primary']) ?><br><span class="muted"><?= h(archive_size((int)$s['size'])) ?><?= count($s['files']) > 1 ? ' · ' . count($s['files']) . ' files' : '' ?></span><?php else: ?><span class="muted">not on the file server</span><?php endif ?></td>
      <td>
<?php foreach ($r['uses'] as $u): ?>
        <a href="mods.php?id=<?= (int)$u['mod'] ?>"><?= h($u['title']) ?></a> <span class="muted"><?= h(trim($u['label'] . ' ' . $u['version'])) ?><?= $u['hidden'] ? ' · hidden download' : '' ?><?= $u['modHidden'] ? ' · mod hidden' : '' ?></span><br>
<?php endforeach ?>
<?php foreach ($r['removed'] as $u): ?>
        <span class="muted">removed from <a href="mods.php?id=<?= (int)$u['mod'] ?>"><?= h($u['title']) ?></a> <?= h($u['at']) ?><?= $u['purged'] ? ' (deleted for good)' : '' ?></span><br>
<?php endforeach ?>
      </td>
      <td class="mono"><?php if (!$r['md5']): ?><span class="muted">—</span><?php else: foreach ($r['md5'] as $m): ?><span class="md5" title="<?= h($m) ?> (click to copy)" data-copy="<?= h($m) ?>"><?= h(substr($m, 0, 8)) ?>…</span><?php endforeach; endif ?></td>
      <td><?= $r['count'] !== null ? number_format((int)$r['count']) : '' ?></td>
      <td class="problems"><?php foreach ($r['problems'] as $p): ?><span class="tag tag--open" title="<?= h(MOD_ARCHIVE_PROBLEMS[$p][1]) ?>"><?= h(MOD_ARCHIVE_PROBLEMS[$p][0]) ?></span><?php endforeach ?></td>
    </tr>
<?php endforeach ?>
<?php if (!$shownPage): ?><tr><td colspan="6" class="muted">Nothing here<?= $show === 'problems' ? ': no problems found' : '' ?>.</td></tr><?php endif ?>
  </table>
<?php if ($pages > 1): ?>
  <p class="pager"><?php for ($i = 1; $i <= $pages; $i++): ?><a href="<?= h($link(['page' => $i])) ?>" class="<?= $i === $page ? 'on' : '' ?>"><?= $i ?></a> <?php endfor ?></p>
<?php endif ?>
  <p class="muted">Removed mod builds are in the <a href="archive.php?view=trash">Trash</a>.</p>
<?php if ($canManage && fb_mods_enabled()): fb_collection('mods'); $lastModId = fb_last_build_id(); fb_collection('games'); ?>
  <h3>Mod build numbers</h3>
  <p class="muted"><?= $lastModId >= 0 ? 'The last number given out is ' . $lastModId . '; ' : 'No number given out yet; ' ?>the next mod upload gets <?= max($lastModId + 1, $rows ? max(array_map(fn($r) => (int)$r['id'], $rows)) + 1 : 0) ?> (unless a higher one is in use).</p>
<?php endif ?>


<?php elseif ($view === 'check'): ?>
  <p class="muted">Live from this web server (<?= h(site_url()) ?>): can it reach the archive, the file server and the sheet, and are its limits right for uploading? <a href="archive.php?view=check">Check again</a></p>
  <table class="list archive-list archive-check">
    <tr><th></th><th>Check</th><th>Result</th><th>Time</th></tr>
<?php foreach ($checks as $c): ?>
    <tr class="is-<?= h($c['state']) ?>"><td class="state"><?= ['ok' => '✓', 'warn' => '!', 'bad' => '✗'][$c['state']] ?? '?' ?></td><td><strong><?= h($c['name']) ?></strong></td><td><?= h($c['detail']) ?></td><td class="muted"><?= (int)$c['ms'] ?> ms</td></tr>
<?php endforeach ?>
  </table>
  <h3>Upload tests</h3>
  <p class="muted">These send something, so they run when you press them.</p>
  <p><button type="button" data-check-probe="<?= fb_chunk_size() ?>">Send one upload piece (<?= h(archive_size(fb_chunk_size())) ?>) to this server</button>
    <span class="muted" data-check-probe-result>Checks that Cloudflare, nginx (client_max_body_size) and PHP let a whole piece through. Nothing is kept.</span></p>
<?php if ($canManage): ?>
  <p><button type="button" data-check-selftest<?= fb_enabled() ? '' : ' disabled' ?>>Write a test file on the file server</button>
    <span class="muted" data-check-selftest-result>Makes a folder in <?= h(fb_trash_path()) ?>, uploads 200 KB in 2 pieces, checks the MD5, writes a hash file and deletes it all again<?= fb_mods_enabled() ? '; then the same small test in the mods folder' : '' ?>.</span></p>
  <ol class="check-steps" data-check-steps hidden></ol>
<?php endif ?>
<?php else: ?>
  <p class="muted">Removed builds wait in <?= h(fb_trash_path()) ?> on the file server<?= $days > 0 ? ' and are deleted for good after ' . $days . ' days' : '' ?>. Their build id is not given out again, unless the build never had a download (a test or a failed upload): then it's forgotten once it's deleted for good.<?= !empty($forgot) ? ' Just forgotten: build ' . h(implode(', ', $forgot)) . '.' : '' ?><?= !empty($purged) ? ' Just deleted for good: ' . $purged . '.' : '' ?></p>
  <table class="list archive-list">
    <tr><th>Folder</th><th>Game</th><th>Removed</th><th>Deleted for good</th><th></th></tr>
<?php foreach ($trash as $folder => $modified): $folder = (string)$folder; $u = $byTrash[$folder] ?? null; ?>
    <tr>
      <td><strong><?= h($folder) ?></strong></td>
      <td><?= $u ? '<a href="games.php?id=' . h(urlencode($u['game'])) . '">' . h($u['title']) . '</a>' : '<span class="muted">not from a game on the site</span>' ?></td>
      <td><?= $u ? h($u['at']) . ' <span class="muted">by ' . h($u['by']) . '</span>' : h(substr((string)$modified, 0, 16)) ?></td>
      <td><?= $u && $days > 0 && $u['at'] !== '' ? h(gmdate('Y-m-d', strtotime($u['at'] . ' UTC') + $days * 86400)) : '<span class="muted">—</span>' ?></td>
      <td class="actions">
<?php if ($canManage && fb_enabled()): ?>
<?php if ($u): ?>
        <button type="button" class="small" data-archive-do="restore" data-game="<?= h($u['game']) ?>" data-build="<?= h($u['build']) ?>">Restore</button>
<?php elseif (preg_match('/^\d+/', $folder)): ?>
        <button type="button" class="small" data-archive-do="restore-folder" data-trash="<?= h($folder) ?>">Put back</button>
<?php endif ?>
        <button type="button" class="small danger" data-archive-do="purge" data-trash="<?= h($folder) ?>" data-game="<?= h($u['game'] ?? '') ?>" data-build="<?= h($u['build'] ?? '') ?>">Delete for good</button>
<?php endif ?>
      </td>
    </tr>
<?php endforeach ?>
<?php if (!$trash): ?><tr><td colspan="5" class="muted">The trash is empty.</td></tr><?php endif ?>
  </table>
<?php if (fb_mods_enabled()): ?>
  <h3>Mod builds in the trash</h3>
  <p class="muted">Removed mod builds wait in <?= h(fb_trash_path()) ?> of the mods folder<?= $days > 0 ? ' and are deleted for good after ' . $days . ' days' : '' ?>. Their number is never given out again.</p>
  <table class="list archive-list">
    <tr><th>Folder</th><th>Mod</th><th>Removed</th><th>Deleted for good</th><th></th></tr>
<?php foreach ($modTrash as $folder => $modified): $folder = (string)$folder; $u = $modByTrash[$folder] ?? null; ?>
    <tr>
      <td><strong><?= h($folder) ?></strong></td>
      <td><?= $u ? '<a href="mods.php?id=' . (int)$u['mod'] . '">' . h($u['title']) . '</a>' : '<span class="muted">not from a mod on the site</span>' ?></td>
      <td><?= $u ? h((string)$u['at']) . ' <span class="muted">by ' . h((string)($u['by'] ?? '')) . '</span>' : h(substr((string)$modified, 0, 16)) ?></td>
      <td><?= $u && $days > 0 && ($u['at'] ?? '') !== '' ? h(gmdate('Y-m-d', strtotime($u['at'] . ' UTC') + $days * 86400)) : '<span class="muted">—</span>' ?></td>
      <td class="actions">
<?php if ($canManage): ?>
<?php if ($u): ?>
        <button type="button" class="small" data-archive-do="restore" data-collection="mods" data-game="<?= (int)$u['mod'] ?>" data-build="<?= h((string)$u['build']) ?>">Restore</button>
<?php elseif (preg_match('/^\d+/', $folder)): ?>
        <button type="button" class="small" data-archive-do="restore-folder" data-collection="mods" data-trash="<?= h($folder) ?>">Put back</button>
<?php endif ?>
        <button type="button" class="small danger" data-archive-do="purge" data-collection="mods" data-trash="<?= h($folder) ?>" data-game="<?= $u ? (int)$u['mod'] : '' ?>" data-build="<?= h((string)($u['build'] ?? '')) ?>">Delete for good</button>
<?php endif ?>
      </td>
    </tr>
<?php endforeach ?>
<?php if (!$modTrash): ?><tr><td colspan="5" class="muted">No removed mod builds.</td></tr><?php endif ?>
  </table>
<?php if ($modKept): ?>
  <h4>Mod builds deleted for good</h4>
  <p class="muted">Gone from the file server, but their number is kept so it's never given out again (links to it may exist). For a test you can forget it: the number can then be used again.</p>
  <table class="list archive-list">
    <tr><th>Build</th><th>Mod</th><th>Deleted for good</th><th>Downloads</th><th></th></tr>
<?php foreach ($modKept as $k): ?>
    <tr><td><strong><?= h($k['build']) ?></strong> <span class="muted"><?= h(mod_build_url($k['build'])) ?></span></td>
      <td><a href="mods.php?id=<?= (int)$k['mod'] ?>"><?= h($k['title']) ?></a></td>
      <td><?= h($k['purged']) ?></td>
      <td><?= number_format($k['count']) ?></td>
      <td class="actions"><?php if ($canManage): ?><button type="button" class="small danger" data-archive-do="forget" data-collection="mods" data-game="<?= (int)$k['mod'] ?>" data-build="<?= h($k['build']) ?>" data-count="<?= $k['count'] ?>">Forget</button><?php endif ?></td></tr>
<?php endforeach ?>
  </table>
<?php endif ?>
<?php endif ?>
<?php if ($kept): ?>
  <h3>Deleted for good</h3>
  <p class="muted">These builds are gone from the file server, but their build id is kept so it's never given out again (links and download counts to it exist). For a test you can forget it: the id can then be used again and its row in the sheet is deleted.</p>
  <table class="list archive-list">
    <tr><th>Build</th><th>Game</th><th>Deleted for good</th><th>⤓</th><th></th></tr>
<?php foreach ($kept as $k): ?>
    <tr>
      <td><strong><?= h($k['build']) ?></strong></td>
      <td><a href="games.php?id=<?= h(urlencode($k['game'])) ?>"><?= h($k['title']) ?></a></td>
      <td><?= h($k['purged']) ?></td>
      <td><?= number_format($k['count']) ?></td>
      <td class="actions"><?php if ($canManage): ?><button type="button" class="small danger" data-archive-do="forget" data-game="<?= h($k['game']) ?>" data-build="<?= h($k['build']) ?>" data-count="<?= $k['count'] ?>">Forget</button><?php endif ?></td>
    </tr>
<?php endforeach ?>
  </table>
<?php endif ?>
<?php endif ?>
</main>
<script src="admin.js?v=38"></script>
</body></html>
