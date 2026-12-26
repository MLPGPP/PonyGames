<?php
/**
 * The file names of some archive builds, for the correction form (it shows the file, not the archive link):
 * GET ?builds=76,77 -> {"files": {"76": {"name": "PonyQuest-1.2.zip", "size": 3145728}}}
 * GET ?mods=1,2     -> the same for mod builds (games.mare.by/m/<number>)
 * (inc/archive_files.php keeps the archive's list of builds, from games.mare.by/files, 10 minutes)
 */

declare(strict_types=1);
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/../inc/archive_files.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=600');
$isMods = isset($_GET['mods']);
try {
    $all = $isMods ? archive_mod_files() : archive_files();
} catch (Throwable $e) {
    $all = []; // the list can't be fetched right now: the form keeps its plain text
}
$want = array_values(array_filter(array_map('trim', array_slice(explode(',', (string)($isMods ? $_GET['mods'] : ($_GET['builds'] ?? ''))), 0, 300)), fn($x) => preg_match('/^\d+$/', $x)));
// a build uploaded since the list was kept (up to 10 minutes): get the list again (at most every 30 seconds)
if (array_diff($want, array_map('strval', array_keys($all))) && time() - archive_files_at($isMods ? 'archive-mod-files.json' : 'archive-files.json') > 30) {
    try { $all = $isMods ? archive_mod_files(true) : archive_files(true); } catch (Throwable $e) { /* keep what there is */ }
    header('Cache-Control: no-store');
}
$out = [];
foreach ($want as $id) {
    $id = trim($id);
    if (!preg_match('/^\d+$/', $id) || empty($all[$id]['primary'])) continue;
    $name = basename((string)$all[$id]['primary']);
    $size = 0;
    foreach ((array)($all[$id]['files'] ?? []) as $f) if (($f['path'] ?? '') === $all[$id]['primary']) $size = (int)$f['size'];
    $out[$id] = ['name' => $name, 'size' => $size ?: (int)($all[$id]['size'] ?? 0)];
}
echo json_encode(['files' => (object)$out]);
