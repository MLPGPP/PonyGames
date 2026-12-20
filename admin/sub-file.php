<?php
/**
 * Admin: download a game file that waits with a submission (inc/submit_builds.php), to check it
 * before accepting. ?sub=<submission id>&token=<the file's token>
 */

declare(strict_types=1);
require __DIR__ . '/../inc/content.php';
require __DIR__ . '/../inc/admin_ui.php';
require_once __DIR__ . '/../inc/submit_builds.php';

admin_require();
session_write_close(); // a long download doesn't hold up the other admin pages
$st = db()->prepare('SELECT data FROM submissions WHERE id = ?');
$st->execute([(int)($_GET['sub'] ?? 0)]);
$sd = json_decode((string)$st->fetchColumn(), true) ?: [];
$token = (string)($_GET['token'] ?? '');
foreach ((array)($sd['files'] ?? []) as $f) {
    if ((string)$f['token'] === $token) submit_build_stream($f);
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'That file is not waiting with this submission (anymore): it may be in the archive already, or deleted.';
