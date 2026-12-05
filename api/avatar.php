<?php
/**
 * A profile picture: GET /api/avatar.php?id=<user id>[&v=<when it was saved>]
 * (stored outside the website folder by avatar_save() in inc/auth.php).
 */

declare(strict_types=1);
require __DIR__ . '/../inc/auth.php';

$id = (int)($_GET['id'] ?? 0);
$file = $id > 0 ? avatar_file($id) : '';
if ($file === '' || !is_file($file)) {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}
header('Content-Type: image/webp');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($file));
// a new picture gets a new ?v=, so this one may be kept for long
header('Cache-Control: public, max-age=' . (isset($_GET['v']) ? 31536000 . ', immutable' : 300));
readfile($file);
