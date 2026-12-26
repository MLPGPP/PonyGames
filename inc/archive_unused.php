<?php
/**
 * Archive → "Not on the site": builds on the file server that no game on the site has (admin/archive.php?view=unused).
 * For each: which game the Google Sheet says it belongs to (its "archive build id"), else a guess from the file name;
 * whether it is a duplicate of another build (same MD5 from the hash files, else the same file name and size);
 * and what to do: add it to a game as a download, or move it to the trash on the file server.
 */

declare(strict_types=1);

/** The platform of a build from a sheet platform or its file name ('' = not known) */
function unused_platform(string $sheetPlatform, string $file): string
{
    $p = mb_strtolower(trim($sheetPlatform));
    if ($p !== '' && isset(SRC_PLATFORMS[$p])) return SRC_PLATFORMS[$p];
    $n = mb_strtolower($file);
    return match (true) {
        (bool)preg_match('/\.apk$/', $n) => 'Android',
        (bool)preg_match('/\.swf$/', $n) => 'Flash',
        (bool)preg_match('/\.(exe|msi)$|win/', $n) => 'Windows',
        (bool)preg_match('/linux|\.appimage$|\.deb$|\.x86_64$/', $n) => 'Linux',
        (bool)preg_match('/mac|osx|\.dmg$/', $n) => 'OSX',
        (bool)preg_match('/\.(html?|wasm)$|webgl|html5/', $n) => 'Web',
        default => '',
    };
}

/** A name to compare: lower case, no extension, version numbers or separators */
function unused_norm(string $s): string
{
    $s = mb_strtolower(preg_replace('/\.[a-z0-9]{1,5}$/i', '', $s));
    $s = preg_replace('/\b(v|ver|version|build|demo|alpha|beta|win(32|64|dows)?|linux|mac|osx|android|x86|x64|64bit|32bit)\b/u', ' ', $s);
    $s = preg_replace('/[\d._\-+()\[\]]+/u', ' ', $s);
    return trim(preg_replace('/[^\p{L}]+/u', '', $s));
}

/** The game whose title is most like the file name: [game, percent] or null */
function unused_guess_game(string $file, array $games): ?array
{
    $f = unused_norm($file);
    if (mb_strlen($f) < 4) return null;
    $best = null;
    foreach ($games as $g) {
        $t = unused_norm((string)$g['title']);
        if (mb_strlen($t) < 3) continue;
        if (str_contains($f, $t) || str_contains($t, $f)) $pct = 90 + min(9, (int)(10 * min(mb_strlen($f), mb_strlen($t)) / max(mb_strlen($f), mb_strlen($t))));
        else { similar_text($f, $t, $pct); $pct = (int)$pct; }
        if ($pct >= 60 && (!$best || $pct > $best[1])) $best = [$g, $pct];
    }
    return $best;
}

/**
 * Everything the page shows: [build id => ['id', 'server', 'count', 'md5', 'sheet' => [rows], 'game' => game|null,
 * 'why' => 'sheet'|'duplicate'|'name', 'pct', 'label', 'version', 'dup' => [build, kind, title]|null]], newest first.
 */
function unused_builds(array $server, array $site, array $games, array $hashes, array $counts, array $sheetRows): array
{
    // the MD5 of each build: the site's, else its hash file
    $md5Of = [];
    foreach ($site as $id => $uses) foreach ($uses as $u) if (!empty($u['md5'])) $md5Of[(string)$id] = strtoupper((string)$u['md5']);
    foreach ($hashes as $id => $hv) if ($hv !== '' && $hv !== 'invalid') $md5Of[(string)$id] ??= strtoupper((string)$hv);
    $inUse = array_filter($site, fn($us) => (bool)array_filter($us, fn($u) => empty($u['removed'])));
    $byMd5 = $byFile = [];
    foreach ($inUse as $id => $uses) {
        $id = (string)$id;
        if (isset($md5Of[$id])) $byMd5[$md5Of[$id]] ??= $id;
        if (isset($server[$id]['primary']) && $server[$id]['primary'] !== '') $byFile[mb_strtolower($server[$id]['primary']) . '|' . (int)$server[$id]['size']] ??= $id;
    }
    $gameById = [];
    foreach ($games as $g) $gameById[(string)$g['id']] = $g;
    $titleOf = fn(string $b) => (string)($inUse[$b][0]['title'] ?? '');
    $gameOf = fn(string $b) => $gameById[(string)($inUse[$b][0]['game'] ?? '')] ?? null;
    $unused = [];
    foreach ($server as $id => $s) if (!isset($site[(string)$id])) $unused[(string)$id] = $s;
    uksort($unused, fn($a, $b) => (int)$a <=> (int)$b);
    $firstUnusedMd5 = [];
    $out = [];
    foreach ($unused as $id => $s) {
        $id = (string)$id; // array keys of numbers come back as ints
        $md5 = $md5Of[$id] ?? '';
        $file = (string)($s['primary'] ?? '');
        $dup = null;
        if ($md5 !== '' && isset($byMd5[$md5])) $dup = [$byMd5[$md5], 'same MD5', $titleOf($byMd5[$md5])];
        elseif ($file !== '' && isset($byFile[mb_strtolower($file) . '|' . (int)$s['size']])) { $b = $byFile[mb_strtolower($file) . '|' . (int)$s['size']]; $dup = [$b, 'same file name and size', $titleOf($b)]; }
        elseif ($md5 !== '' && isset($firstUnusedMd5[$md5])) $dup = [$firstUnusedMd5[$md5], 'same MD5 as another build not on the site', ''];
        if ($md5 !== '') $firstUnusedMd5[$md5] ??= $id;
        $rows = $sheetRows[$id] ?? [];
        $game = null; $why = ''; $pct = 0;
        foreach ($rows as $r) if (isset($gameById[$r['game']])) { $game = $gameById[$r['game']]; $why = 'sheet'; break; }
        if (!$game && $dup && $dup[2] !== '') { $game = $gameOf($dup[0]); $why = $game ? 'duplicate' : ''; }
        if (!$game && ($guess = unused_guess_game($file, $games))) { [$game, $pct] = $guess; $why = 'name'; }
        $out[$id] = ['id' => $id, 'server' => $s, 'count' => $counts[$id] ?? null, 'md5' => $md5, 'sheet' => $rows, 'game' => $game, 'why' => $why, 'pct' => $pct,
            'label' => unused_platform((string)($rows[0]['platform'] ?? ''), $file) ?: 'Download', 'version' => (string)($rows[0]['version'] ?? ''), 'dup' => $dup];
    }
    uksort($out, fn($a, $b) => (int)$b <=> (int)$a);
    return $out;
}

/**
 * Adds archive build $build to game $gid in $data (games.json) as a download, with its mirrors, MD5 and, for a build in
 * the Flash folder, a Play row. Returns the game's title. The caller saves $data.
 */
function unused_add(array &$data, string $build, string $gid, string $label, string $version, string $md5, bool $onFlash): string
{
    $found = null;
    foreach ($data['games'] as $i => $g) if ((string)$g['id'] === $gid) $found = $i;
    if ($found === null) throw new RuntimeException('there is no game #' . $gid . ' on the site');
    $g = $data['games'][$found];
    foreach ((array)($g['downloads'] ?? []) as $d) if ((string)($d['url'] ?? '') === 'https://games.mare.by/' . $build) throw new RuntimeException('#' . $gid . ' already has build ' . $build);
    $label = mb_substr(trim($label), 0, 40) ?: 'Download';
    $version = mb_substr(trim($version), 0, 60);
    $d = array_filter(['label' => $label, 'version' => $version, 'url' => 'https://games.mare.by/' . $build, 'buttonText' => 'Download',
        'md5' => preg_match('/^[0-9A-F]{32}$/', $md5) ? $md5 : ''], fn($x) => $x !== '')
        + ['mirrors' => [['url' => 'https://mlpgames.mariusdavid.fr/' . $build, 'label' => 'Scrogne'], 
            ['url' => 'https://mlpgames.cloppad.com/' . $build, 'label' => 'Autumn']]];
    $g['downloads'] = array_values((array)($g['downloads'] ?? []));
    $g['downloads'][] = $d;
    if ($onFlash) $g['downloads'][] = array_filter(['label' => $label, 'version' => $version, 'url' => 'https://flash.mare.by/g?id=' . $build, 'buttonText' => 'Play'], fn($x) => $x !== '');
    $data['games'][$found] = game_sync_versions($g); // its platforms follow its downloads, the new version gets the game's info
    return (string)$g['title'];
}

/* ---------- mod builds (their own folder, games.mare.by/m/<number>) ---------- */

/** MD5s of mod builds from their hash files, kept in archive-mod-hashes.json; the ones not read yet are read now (up to $secs) */
function unused_mod_hashes(array $ids, int $secs = 15): array
{
    $file = dirname(community_db_path()) . '/archive-mod-hashes.json';
    $known = is_file($file) ? (array)json_decode((string)file_get_contents($file), true) : [];
    $todo = array_values(array_filter(array_map('strval', $ids), fn($id) => !array_key_exists($id, $known)));
    if ($todo && $secs > 0 && fb_enabled() && fb_mods_enabled()) {
        $t0 = microtime(true);
        fb_collection('mods');
        try {
            foreach (array_chunk($todo, 32) as $part) {
                foreach (fb_read_hashes($part) as $id => $r) if (!str_starts_with($r, 'error: ')) $known[(string)$id] = $r;
                if (microtime(true) - $t0 > $secs) break;
            }
        } catch (Throwable $e) {
            error_log('mod hashes: ' . $e->getMessage());
        } finally {
            fb_collection('games');
        }
        @file_put_contents($file, json_encode($known), LOCK_EX);
    }
    return $known;
}

/** The same as unused_builds(), for the mod builds: 'game' is then the mod (by its title), there's no sheet to ask */
function unused_mod_builds(array $server, array $modSite, array $mods, array $counts, int $secs = 15): array
{
    // the mods' builds in the same shape as the games' (their mod as 'game')
    $site = [];
    foreach ($modSite as $id => $uses) foreach ($uses as $u) $site[(string)$id][] = $u + ['game' => (string)$u['mod']];
    $free = array_keys(array_diff_key($server, $site));
    $hashes = unused_mod_hashes(array_merge($free, array_keys($site)), $secs);
    return unused_builds($server, $site, array_values($mods), $hashes, $counts, []);
}

/** Adds mod build $build to mod $mid in $data (mods.json) as a download (games.mare.by/m/<number>). Returns the mod's title. */
function unused_mod_add(array &$data, string $build, string $mid, string $label, string $version, string $md5): string
{
    $found = null;
    foreach ((array)($data['mods'] ?? []) as $i => $m) if ((string)$m['id'] === $mid) $found = $i;
    if ($found === null) throw new RuntimeException('there is no mod #' . $mid . ' on the site');
    $m = $data['mods'][$found];
    foreach ((array)($m['downloads'] ?? []) as $d) if ((string)($d['build'] ?? '') === $build || (string)($d['url'] ?? '') === mod_build_url($build)) throw new RuntimeException('mod #' . $mid . ' already has build ' . $build);
    $label = mb_substr(trim($label), 0, 40) ?: 'Download';
    $d = array_filter(['label' => $label, 'version' => mb_substr(trim($version), 0, 60), 'url' => mod_build_url($build), 'build' => $build,
        'md5' => preg_match('/^[0-9A-F]{32}$/', $md5) ? $md5 : ''], fn($x) => $x !== '');
    if ($os = mod_os_list($label)) $d['platforms'] = $os; // "Windows" as a platform: also as the mod's OS
    $m['downloads'] = array_values((array)($m['downloads'] ?? []));
    $m['downloads'][] = $d;
    $data['mods'][$found] = $m;
    return (string)$m['title'];
}

