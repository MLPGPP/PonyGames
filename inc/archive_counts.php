<?php
/**
 * Download counts of the archive builds (games.mare.by/<build id>), from the
 * archive's own API: https://games.mare.by/count/all -> [{"id": "76", "count": 42}, …]
 *
 * Kept in archive-counts.json next to the community database and fetched again
 * at most once an hour, after a page has been sent (so no visitor waits for it).
 * When the archive can't be reached, the last counts stay.
 *
 * Mod builds (games.mare.by/m/<number>) have their own numbers and counters:
 * https://games.mare.by/m/count/all, kept in archive-mod-counts.json (archive_counts('mods')).
 *
 * .env (optional):
 *   ARCHIVE_COUNTS_URL       default https://games.mare.by/count/all ("off" to not fetch)
 *   ARCHIVE_MOD_COUNTS_URL   default https://games.mare.by/m/count/all ("off" to not fetch)
 */

declare(strict_types=1);

const ARCHIVE_COUNTS_MAX_AGE = 3600; // seconds
/** the download icon next to a count (the same as on the game cards) */
const DL_ICON = '<svg aria-hidden="true" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0l-5-5m5 5l5-5M4 21h16"/></svg>';

/** $kind: 'games' (games.mare.by/<id>) or 'mods' (games.mare.by/m/<number>) */
function archive_counts_file(string $kind = 'games'): string
{
    return dirname(community_db_path()) . ($kind === 'mods' ? '/archive-mod-counts.json' : '/archive-counts.json');
}

/** Where the counts come from ("off": not fetched) */
function archive_counts_url(string $kind = 'games'): string
{
    return $kind === 'mods' ? env('ARCHIVE_MOD_COUNTS_URL', 'https://games.mare.by/m/count/all') : env('ARCHIVE_COUNTS_URL', 'https://games.mare.by/count/all');
}

/** When the counts were last fetched (0: never) */
function archive_counts_at(string $kind = 'games'): int
{
    $file = archive_counts_file($kind);
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    return (int)($data['at'] ?? 0);
}

/** build id (or mod build number) => downloads (an empty list before the first fetch) */
function archive_counts(string $kind = 'games'): array
{
    static $all = [];
    $kind = $kind === 'mods' ? 'mods' : 'games';
    if (isset($all[$kind])) return $all[$kind];
    $file = archive_counts_file($kind);
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $all[$kind] = is_array($data['counts'] ?? null) ? $data['counts'] : [];
    $url = archive_counts_url($kind);
    $age = time() - (int)($data['at'] ?? 0);
    $tried = time() - (int)($data['tried'] ?? 0);
    if (strtolower($url) !== 'off' && $age > ARCHIVE_COUNTS_MAX_AGE && $tried > 300) {
        after_response(fn() => archive_counts_fetch($url, $kind), 30);
    }
    return $all[$kind];
}

/** Gets the counts from the archive and keeps them. */
function archive_counts_fetch(string $url, string $kind = 'games'): void
{
    $file = archive_counts_file($kind);
    $old = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    // say we're trying, so other visitors don't all fetch at the same time
    @file_put_contents($file, json_encode(['tried' => time()] + $old), LOCK_EX);
    if (!function_exists('curl_init')) return;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'PonyGames (' . site_url() . ')',
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $list = is_string($body) && $code === 200 ? json_decode($body, true) : null;
    if (!is_array($list)) {
        error_log('archive counts: could not get ' . $url . ' (HTTP ' . $code . ')');
        return;
    }
    $counts = [];
    foreach ($list as $row) {
        $id = (string)($row['id'] ?? '');
        if (preg_match('/^\d+$/', $id) && is_numeric($row['count'] ?? null)) $counts[$id] = (int)$row['count'];
    }
    if (!$counts && !($kind === 'mods' && $list === [])) return; // (no mod has been downloaded yet: fine)
    @file_put_contents($file, json_encode(['at' => time(), 'tried' => time(), 'counts' => $counts]), LOCK_EX);
}

/** The archive build ids of downloads (games.mare.by/<id>; a Flash "Play" of the same build counts once) */
function archive_build_ids(array $downloads): array
{
    $ids = [];
    foreach ($downloads as $d) {
        if (preg_match('#^https?://(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $m)) $ids[$m[1]] = true;
    }
    return array_keys($ids);
}

/**
 * A game's downloads: from the archive (all its archive builds together, also
 * hidden ones) when it has builds there, otherwise null (then the site's own
 * count of clicks on its download links is shown).
 */
function game_archive_downloads(array $g): ?int
{
    return archive_downloads((array)($g['downloads'] ?? []));
}

/** Downloads of these downloads in the archive, or null when not known */
function archive_downloads(array $downloads): ?int
{
    $counts = archive_counts();
    $sum = null;
    foreach (archive_build_ids($downloads) as $id) {
        if (isset($counts[$id])) $sum = ($sum ?? 0) + $counts[$id];
    }
    return $sum;
}

/**
 * A mod's downloads: from the archive (games.mare.by/m/count/all, all its mod
 * builds together, also hidden ones) when it has builds there, otherwise null
 * (then the site's own count of clicks on its download links is shown).
 */
function mod_archive_downloads(array $m): ?int
{
    $counts = archive_counts('mods');
    $ids = [];
    foreach ((array)($m['downloads'] ?? []) as $d) {
        $b = (string)($d['build'] ?? '');
        if ($b === '' && preg_match('#^(?:https?://)?games\.mare\.by/m/(\d+)$#i', (string)($d['url'] ?? ''), $x)) $b = $x[1];
        if (preg_match('/^\d+$/', $b)) $ids[$b] = true;
    }
    if (!$ids) return null;
    $sum = 0;
    foreach (array_keys($ids) as $id) $sum += (int)($counts[(string)$id] ?? 0);
    return $sum;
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
 * Build id (or mod build number) => size in bytes, from the archive's file lists (games.mare.by/files and
 * /m/files) as inc/archive_files.php keeps them. Pages only read that copy; when it's over an hour old it is
 * fetched again after the page has been sent (so no visitor waits for it).
 */
function archive_sizes(string $kind = 'games'): array
{
    static $all = [];
    $kind = $kind === 'mods' ? 'mods' : 'games';
    if (isset($all[$kind])) return $all[$kind];
    $dir = dirname(community_db_path());
    $file = $dir . ($kind === 'mods' ? '/archive-mod-files.json' : '/archive-files.json');
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $all[$kind] = [];
    foreach ((array)($data['builds'] ?? []) as $id => $b) if (!empty($b['size'])) $all[$kind][(string)$id] = (int)$b['size'];
    $tried = $dir . '/archive-sizes-tried-' . $kind; // so not every visitor starts a fetch
    $url = $kind === 'mods' ? env('ARCHIVE_MOD_FILES_URL', 'https://games.mare.by/m/files') : env('ARCHIVE_FILES_URL', 'https://games.mare.by/files');
    if (strtolower($url) !== 'off' && time() - (int)($data['at'] ?? 0) > ARCHIVE_COUNTS_MAX_AGE && time() - (int)@filemtime($tried) > 300) {
        @touch($tried);
        after_response(function () use ($kind) {
            require_once __DIR__ . '/archive_files.php';
            $kind === 'mods' ? archive_mod_files(true) : archive_files(true);
        }, 90);
    }
    return $all[$kind];
}

/** The size of a download's archive build ("120.5 MB"), or '' (not an archive build, or not known yet) */
function archive_download_size(array $d, string $kind = 'games'): string
{
    $url = trim((string)($d['url'] ?? ''));
    if ($kind === 'mods') {
        $id = (string)($d['build'] ?? '');
        if ($id === '' && preg_match('#^(?:https?://)?games\.mare\.by/m/(\d+)$#i', $url, $m)) $id = $m[1];
    } else {
        $id = preg_match('#^https?://games\.mare\.by/(\d+)$#i', $url, $m) ? $m[1] : ''; // not a Flash "Play"
    }
    $size = $id !== '' ? (archive_sizes($kind)[$id] ?? 0) : 0;
    return $size > 0 ? archive_size($size) : '';
}

/**
 * Which game or mod each archive build belongs to: "games:<build id>" / "mods:<number>" => item id
 * (a game's id, or "m<id>" for a mod), from the downloads on the site now.
 */
function archive_build_owners(): array
{
    $out = [];
    foreach (community_items() as $id => $it) {
        if (preg_match('/^m\d+$/', (string)$id)) {
            foreach ((array)($it['downloads'] ?? []) as $d) {
                $b = (string)($d['build'] ?? '');
                if ($b === '' && preg_match('#^(?:https?://)?games\.mare\.by/m/(\d+)$#i', (string)($d['url'] ?? ''), $x)) $b = $x[1];
                if (preg_match('/^\d+$/', $b)) $out['mods:' . $b] ??= (string)$id;
            }
        } else {
            foreach (archive_build_ids((array)($it['downloads'] ?? [])) as $b) $out['games:' . $b] ??= (string)$id;
        }
    }
    return $out;
}
