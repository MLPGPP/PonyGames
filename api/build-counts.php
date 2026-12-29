<?php
/**
 * The downloads of a game's (or mod's, "m<id>") builds, for the game popup (js/main.js fillDownloadCounts):
 * GET ?game=12 -> {"counts": {"g:76": 42, "u:https://…": 3}}
 * Build keys as download_build_key() makes them; the counts: build_download_counts() (the archive's count
 * from before the site counted them, and the clicks counted here per build).
 */

declare(strict_types=1);
require __DIR__ . '/../inc/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=30');
header('X-Content-Type-Options: nosniff');

$item = find_public_item((string)($_GET['game'] ?? ''));
echo json_encode(['counts' => (object)($item ? build_download_counts((string)$item['id']) : [])], JSON_UNESCAPED_SLASHES);
