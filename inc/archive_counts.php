<?php
/**
 * Download counts of the archive builds (games.mare.by/<build id>), from the
 * archive's own API: https://games.mare.by/count/all -> [{"id": "76", "count": 42}, …]
 *
 * Kept in archive-counts.json next to the community database and fetched again
 * at most once an hour, after a page has been sent (so no visitor waits for it).
 * When the archive can't be reached, the last counts stay.
 *
 * .env (optional):
 *   ARCHIVE_COUNTS_URL   default https://games.mare.by/count/all ("off" to not fetch)
 */

declare(strict_types=1);

const ARCHIVE_COUNTS_MAX_AGE = 3600; // seconds
/** the download icon next to a count (the same as on the game cards) */
const DL_ICON = '<svg aria-hidden="true" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0l-5-5m5 5l5-5M4 21h16"/></svg>';

function archive_counts_file(): string
{
    return dirname(community_db_path()) . '/archive-counts.json';
}

/** build id => downloads (an empty list before the first fetch) */
function archive_counts(): array
{
    static $counts = null;
    if ($counts !== null) return $counts;
    $file = archive_counts_file();
    $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $counts = is_array($data['counts'] ?? null) ? $data['counts'] : [];
    $url = env('ARCHIVE_COUNTS_URL', 'https://games.mare.by/count/all');
    $age = time() - (int)($data['at'] ?? 0);
    $tried = time() - (int)($data['tried'] ?? 0);
    if (strtolower($url) !== 'off' && $age > ARCHIVE_COUNTS_MAX_AGE && $tried > 300) {
        after_response(fn() => archive_counts_fetch($url), 30);
    }
    return $counts;
}

/** Gets the counts from the archive and keeps them. */
function archive_counts_fetch(string $url): void
{
    $file = archive_counts_file();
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
    if (!$counts) return;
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
