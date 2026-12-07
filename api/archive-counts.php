<?php
/**
 * The archive's download counts of some builds, for the game popup:
 * GET ?builds=76,77 -> {"counts": {"76": 42, "77": 13}}
 * GET ?mods=1,2     -> the same for mod builds (games.mare.by/m/<number>)
 * (inc/archive_counts.php keeps them; fetched from games.mare.by at most once an hour)
 */

declare(strict_types=1);
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/../inc/archive_counts.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=600');
$isMods = isset($_GET['mods']);
$all = archive_counts($isMods ? 'mods' : 'games');
$out = [];
foreach (array_slice(explode(',', (string)($isMods ? $_GET['mods'] : ($_GET['builds'] ?? ''))), 0, 300) as $id) {
    $id = trim($id);
    if (preg_match('/^\d+$/', $id) && isset($all[$id])) $out[$id] = $all[$id];
}
echo json_encode(['counts' => (object)$out]);
