<?php
/**
 * The popup of the site (inc/popups.php, js/popup.js).
 *   GET  /api/popup.php                          -> { popup: {...} | null }
 *   POST /api/popup.php { id, what: view|click } -> { ok }   counted for the admin
 */

declare(strict_types=1);
require __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/popups.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'pony-games') { http_response_code(400); echo '{"error":"Bad request"}'; exit; }
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $what = (string)($in['what'] ?? '');
        if (in_array($what, ['view', 'click'], true) && rate_ok('popup-' . $what, 60, 3600)) {
            $col = $what === 'view' ? 'views' : 'clicks';
            popups_db()->prepare("UPDATE popups SET $col = $col + 1 WHERE id = ?")->execute([(int)($in['id'] ?? 0)]);
        }
        echo '{"ok":true}';
        exit;
    }
    $p = popup_current((bool)current_user());
    echo json_encode(['popup' => $p ? popup_public($p) : null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('popup: ' . $e->getMessage());
    echo '{"popup":null}';
}
