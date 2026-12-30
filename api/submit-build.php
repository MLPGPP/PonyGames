<?php
/**
 * Game files with a submission: a member uploads them piece by piece, straight on
 * to the file server, into a waiting folder (inc/submit_builds.php). No build id
 * is made here: that happens only when a moderator accepts the submission.
 *
 *   POST ?action=start   {name, size}          -> {token, chunk}
 *   POST ?action=chunk   body = a piece, headers X-Upload-Token, X-Upload-Offset -> {offset}
 *   POST ?action=status  {token}               -> {done}   (a piece whose answer didn't come back)
 *   POST ?action=finish  {token, md5}          -> {token, md5, name, size}
 *   POST ?action=abort   {token}               -> {ok}
 *
 * Only for members who are logged in (with a confirmed email). At most
 * SUBMIT_BUILD_MAX_FILES files per submission and SUBMIT_BUILD_MAX_MB each.
 */

declare(strict_types=1);
require __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/submit_builds.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['error' => 'POST only'], 405);
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'pony-games') out(['error' => 'Bad request'], 400);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) out(['error' => 'Bad origin'], 403);
if (!submit_builds_enabled()) out(['error' => 'Sending game files isn\'t possible right now. Share a download link instead.'], 400);
$me = current_user();
if (!$me) out(['error' => 'Log in to send game files (or share a download link).'], 403);
if (!user_verified($me)) out(['error' => 'Confirm your email address first, then you can send game files.'], 403);
fb_collection('games');

$action = (string)($_GET['action'] ?? '');
$in = $action === 'chunk' ? [] : (json_decode((string)file_get_contents('php://input'), true) ?: []);
$uploads = &$_SESSION['sub_build_uploads'];
if (!is_array($uploads)) $uploads = [];
// older than a day: forgotten (the waiting files of a submission that was never sent are cleaned up by hand)
foreach ($uploads as $t => $u) if ((int)($u['at'] ?? 0) < time() - 86400) unset($uploads[$t]);

try {
    switch ($action) {
        case 'start':
            $name = fb_file_name((string)($in['name'] ?? ''));
            $size = (int)($in['size'] ?? 0);
            if ($size <= 0) out(['error' => 'That file is empty.'], 400);
            if ($size > submit_build_max_bytes()) out(['error' => 'That file is too big (at most ' . round(submit_build_max_bytes() / 1073741824, 1) . ' GB). Share a download link instead.'], 400);
            if (count(array_filter($uploads, fn($u) => empty($u['sent']))) >= SUBMIT_BUILD_MAX_FILES) out(['error' => 'At most ' . SUBMIT_BUILD_MAX_FILES . ' files per submission.'], 400);
            if (!rate_ok('submit-build', 20, 86400)) out(['error' => 'That is a lot of files for one day. Please try again tomorrow, or share a download link.'], 429);
            $token = bin2hex(random_bytes(16));
            try { fb_make_folder(submit_pending_path()); } catch (Throwable $e) { /* there already */ }
            fb_make_folder(submit_pending_path() . '/' . $token);
            $uploads[$token] = ['token' => $token, 'name' => $name, 'size' => $size, 'session' => 'ps' . bin2hex(random_bytes(12)), 'at' => time(), 'user' => (int)$me['id'], 'done' => 0, 'md5' => ''];
            out(['token' => $token, 'chunk' => fb_chunk_size()]);

        case 'chunk':
            $token = (string)($_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '');
            $up = $uploads[$token] ?? null;
            session_write_close();
            if (!$up) out(['error' => 'This upload is unknown or too old: start again.'], 400);
            $offset = (int)($_SERVER['HTTP_X_UPLOAD_OFFSET'] ?? -1);
            $piece = (string)file_get_contents('php://input');
            if ($piece === '') out(['error' => 'This piece arrived empty.'], 400);
            if ($offset < 0 || $offset + strlen($piece) > $up['size']) out(['error' => 'This piece does not fit in the file.'], 400);
            @set_time_limit(1800);
            ignore_user_abort(true);
            $res = fb_upload_chunk(submit_pending_file($up), $offset, (int)$up['size'], (string)$up['session'], $piece);
            $reached = (int)($res['offset'] ?? $offset + strlen($piece));
            // how far it got (for 'status'): a small file next to the session
            @file_put_contents(sys_get_temp_dir() . '/pg-sub-' . hash('sha256', $token) . '.json', json_encode(['done' => $reached, 'at' => time()]), LOCK_EX);
            out(['offset' => $reached]);

        case 'status':
            $token = (string)($in['token'] ?? '');
            if (!isset($uploads[$token])) out(['error' => 'This upload is unknown or too old.'], 400);
            session_write_close();
            $p = json_decode((string)@file_get_contents(sys_get_temp_dir() . '/pg-sub-' . hash('sha256', $token) . '.json'), true) ?: [];
            out(['done' => (int)($p['done'] ?? 0)] + (isset($p['finished']) ? ['finished' => $p['finished']] : [])); // 'finish' is done: its answer

        case 'finish':
            // The MD5 of a big file can take longer than nginx and Cloudflare wait (504): the work goes on here
            // and its answer is kept in the progress file, where the page asks for it ('status').
            $token = (string)($in['token'] ?? '');
            $up = $uploads[$token] ?? null;
            if (!$up) out(['error' => 'This upload is unknown or too old.'], 400);
            $progress = sys_get_temp_dir() . '/pg-sub-' . hash('sha256', $token) . '.json';
            $p = json_decode((string)@file_get_contents($progress), true) ?: [];
            if (isset($p['finished'])) out((array)$p['finished']['data'], (int)$p['finished']['code']); // asked again: the answer
            session_write_close(); // the member's other pages don't wait for this
            ignore_user_abort(true);
            @set_time_limit(900);
            $finish = function (array $data, int $code, ?callable $change) use ($progress, $token): never {
                @session_start();
                if ($change && isset($_SESSION['sub_build_uploads'][$token])) $change($_SESSION['sub_build_uploads']);
                session_write_close();
                @file_put_contents($progress, json_encode(['finished' => ['data' => $data, 'code' => $code], 'at' => time()]), LOCK_EX);
                out($data, $code);
            };
            try {
                $md5 = fb_md5(submit_pending_file($up));
            } catch (Throwable $e) {
                error_log('submit-build finish: ' . $e->getMessage());
                $finish(['error' => 'The file server had a problem: ' . $e->getMessage()], 502, null);
            }
            $theirs = strtoupper(trim((string)($in['md5'] ?? '')));
            if ($theirs !== '' && $theirs !== $md5) {
                try { fb_delete(dirname(submit_pending_file($up))); } catch (Throwable $e) { /* gone */ }
                $finish(['error' => 'The file arrived broken (it isn\'t the same as on your computer), so it was thrown away. Please send it again.'], 422,
                    function (array &$all) use ($token) { unset($all[$token]); });
            }
            $finish(['token' => $token, 'md5' => $md5, 'name' => $up['name'], 'size' => (int)$up['size']], 200,
                function (array &$all) use ($token, $md5, $up) { $all[$token]['md5'] = $md5; $all[$token]['done'] = (int)$up['size']; });

        case 'abort':
            $token = (string)($in['token'] ?? '');
            $up = $uploads[$token] ?? null;
            if ($up) {
                try { fb_delete(dirname(submit_pending_file($up))); } catch (Throwable $e) { /* gone */ }
                unset($uploads[$token]);
            }
            out(['ok' => true]);

        default:
            out(['error' => 'Unknown action'], 400);
    }
} catch (Throwable $e) {
    error_log('submit-build: ' . $e->getMessage());
    out(['error' => 'The file server had a problem: ' . $e->getMessage()], 502);
}
