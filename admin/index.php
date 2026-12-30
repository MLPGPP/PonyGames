<?php
/**
 * Tiny moderation panel: open reports, recent reviews/discussion messages, hide/delete.
 * Login with the password whose hash is in .env as ADMIN_PASSWORD_HASH
 * (make one with: php -r 'echo password_hash("your-password", PASSWORD_DEFAULT), PHP_EOL;').
 */

declare(strict_types=1);
require __DIR__ . '/../inc/content.php'; // accounts, submissions, games/resources editing (doesn't start the visitor session)
require_once __DIR__ . '/../inc/screenshots.php';
require_once __DIR__ . '/../inc/mod_submissions.php'; // pony mods and corrections to them
require_once __DIR__ . '/../inc/sub_match.php'; // a new game that is already on the site or in the sheet
require_once __DIR__ . '/../inc/submit_builds.php'; // game files sent with a submission (waiting on the file server)

/**
 * The game files of a submission into the archive (each gets the next build id), as downloads of $g,
 * when "files_to_archive" is ticked. The submission then remembers they're done. Returns the game.
 */
/**
 * A game correction as it goes into the game on accept. Edited first in the game editor ("Edit before
 * accepting"): what was changed there compared to the game at that moment (so changes made to the
 * game since then stay); else the suggested fields and links.
 */
function admin_correction_game(array $cur, array $sd): array
{
    return correction_apply($cur, $sd, fn($c) => game_add_links(build_game_json($sd['changes'] ?? [], $c), (array)($sd['addLinks'] ?? [])));
}

function admin_sub_files(array $g, int $subId, array $games, string &$note, bool $mod = false): array
{
    $st = db()->prepare('SELECT data FROM submissions WHERE id = ?');
    $st->execute([$subId]);
    $sd = json_decode((string)$st->fetchColumn(), true) ?: [];
    $files = (array)($sd['files'] ?? []);
    if (!$files || empty($_POST['files_to_archive'])) return $g;
    [$g, $notes] = submission_add_builds($g, $files, $games, $mod);
    $sd['filesArchived'] = $notes;
    unset($sd['files']);
    db()->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($sd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $subId]);
    $note .= ($mod ? ' Mod files: ' : ' Game files: ') . implode('; ', $notes) . '.';
    return $g;
}
/**
 * Is game/mod $itemId still the draft of submission $subId? Not when a newer submission (open or done)
 * names the same id: then this one's draft was deleted and the id given out again to that newer one.
 */
function admin_draft_is_own(int $subId, string $kind, string $word, string $itemId): bool
{
    if ($itemId === '') return false;
    $st = db()->prepare("SELECT data FROM submissions WHERE kind = ? AND id > ?"); // open or already done
    $st->execute([$kind, $subId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $raw) {
        $o = json_decode((string)$raw, true);
        if ((string)($o['draft'][$word] ?? '') === $itemId) return false;
    }
    return true;
}

/** The files sent with a submission (waiting on the file server, or what became of them), with Download and Delete */
function admin_files_panel(array $sub, array $d, string $csrf, bool $mod): void
{
?>
<?php if (!empty($d['files']) || !empty($d['filesArchived']) || !empty($d['filesDeleted'])): ?>
    <div class="panel">
      <h3><?= $mod ? 'Mod files' : 'Game files' ?> <span class="muted">sent with the submission</span></h3>
<?php if (!empty($d['files'])): ?>
      <p class="muted">Waiting on the file server (<?= h(submit_pending_path()) ?>), without a build id. When you accept (or make a draft, or use the sheet's id) with “put the game files in the archive” ticked, each gets the next free build id and becomes a download of the <?= $mod ? 'mod (games.mare.by/m/…)' : 'game' ?>. Rejecting or deleting the submission deletes them.</p>
      <table class="list">
        <tr><th>File</th><th>Size</th><th>Platform</th><th>Version</th><th>MD5</th><th></th></tr>
<?php foreach ($d['files'] as $f): ?>
        <tr><td><a href="sub-file.php?sub=<?= (int)$sub['id'] ?>&amp;token=<?= h($f['token']) ?>" title="Download it to check it"><?= h($f['name']) ?></a></td><td class="nowrap"><?= h(number_format($f['size'] / 1048576, 1)) ?> MB</td><td><?= h($f['label'] !== '' ? $f['label'] : '—') ?></td><td><?= h($f['version'] !== '' ? $f['version'] : '—') ?><?php $fd = (array)($f['details'] ?? []); $extra = array_filter([!empty($fd['recommended']) ? '★ recommended' : '', DOWNLOAD_ARCHES[$fd['arch'] ?? ''] ?? '']); if ($extra): ?> <span class="muted">[<?= h(implode(' · ', $extra)) ?>]</span><?php endif ?></td><td><code><?= h($f['md5']) ?></code></td>
          <td class="nowrap"><a class="button small" href="sub-file.php?sub=<?= (int)$sub['id'] ?>&amp;token=<?= h($f['token']) ?>">Download</a>
            <form method="post" class="inline-act"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$sub['id'] ?>"><input type="hidden" name="token" value="<?= h($f['token']) ?>"><button class="small danger" name="do" value="sub-file-delete" data-confirm="Delete <?= h($f['name']) ?> from the waiting folder?">Delete</button></form></td></tr>
<?php endforeach ?>
      </table>
<?php endif ?>
<?php if (!empty($d['filesArchived'])): ?>
      <p>In the archive: <?= h(implode('; ', (array)$d['filesArchived'])) ?></p>
<?php endif ?>
<?php if (!empty($d['filesDeleted'])): ?>
      <p class="muted"><?= (int)$d['filesDeleted'] ?> file(s) deleted from the waiting folder (the submission was rejected).</p>
<?php endif ?>
    </div>
<?php endif ?>
<?php
}

require_once __DIR__ . '/../inc/correction_drafts.php';
require __DIR__ . '/../inc/admin_ui.php';

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' https: data: blob:");

admin_session();

// the bounty tips moved to bounties.php
if (($_GET['view'] ?? '') === 'bounties') { header('Location: bounties.php'); exit; }

$hash = env('ADMIN_PASSWORD_HASH');
$error = '';

$csrf = $_SESSION['csrf'];
$siteUser = $GLOBALS['PG_SITE_USER'] ?? null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $error = 'Your session expired, please try again.';
    } elseif (isset($_POST['password'])) {
        if (!rate_ok('admin-login', 8, 900)) {
            $error = 'Too many attempts. Wait 15 minutes.';
        } elseif ($hash !== '' && password_verify((string)$_POST['password'], $hash)) {
            session_regenerate_id(true);
            $_SESSION = ['csrf' => $csrf, 'admin' => true]; // owner login
            header('Location: ./'); exit;
        } else {
            $error = 'Wrong password.';
        }
    } elseif (!empty($_SESSION['admin'])) {
        $pdo = db();
        $id = (int)($_POST['id'] ?? 0);
        $do = (string)($_POST['do'] ?? '');
        if (in_array($do, ['stars', 'badge', 'unbadge', 'reset-link', 'user-delete', 'role', 'ban', 'unban', 'user-posts-delete', 'verify-email'], true) && !admin_can_manage_accounts()) {
            $_SESSION['admin_flash'] = 'Only admins can change accounts.';
            header('Location: ./'); exit;
        }
        switch ($do) {
            case 'handle': // a report: what happens to the post, and a message to the reporter (and the writer)
                $_SESSION['admin_flash'] = handle_report($id, (string)($_POST['action'] ?? 'none'),
                    (string)($_POST['reporter_note'] ?? ''), (string)($_POST['author_note'] ?? ''));
                header('Location: ./?view=reports'); exit;
            case 'reopen':  $pdo->prepare("UPDATE reports SET resolved = 0, action = '', reporter_note = '', author_note = '', resolved_at = NULL, resolved_by = '' WHERE id = ?")->execute([$id]); break;
            case 'hide':    $pdo->prepare('UPDATE posts SET hidden = 1 WHERE id = ?')->execute([$id]); break;
            case 'show':    $pdo->prepare('UPDATE posts SET hidden = 0 WHERE id = ?')->execute([$id]); break;
            case 'delete':
                lift_replies('id = ?', [$id]);
                $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$id]);
                $pdo->prepare('UPDATE reports SET resolved = 1 WHERE post_id = ?')->execute([$id]);
                break;
            // ---- accounts ----
            case 'stars':
                $amount = max(-100, min(100, (int)($_POST['amount'] ?? 1)));
                if ($amount !== 0 && $id > 0) {
                    $pdo->prepare('UPDATE users SET stars = MAX(0, stars + ?) WHERE id = ?')->execute([$amount, $id]);
                    $pdo->prepare('INSERT INTO star_events (user_id, amount, reason, created_at) VALUES (?, ?, ?, ?)')
                        ->execute([$id, $amount, mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 200), time()]);
                    $_SESSION['admin_flash'] = ($amount > 0 ? "Gave $amount" : 'Took ' . -$amount) . ' gold star' . (abs($amount) === 1 ? '' : 's') . '.';
                }
                break;
            case 'badge':
                $badge = (string)($_POST['badge'] ?? '');
                if (isset(BADGES[$badge])) {
                    $pdo->prepare('INSERT OR REPLACE INTO user_badges (user_id, badge, note, awarded_at) VALUES (?, ?, ?, ?)')
                        ->execute([$id, $badge, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 200), time()]);
                    $_SESSION['admin_flash'] = 'Badge "' . BADGES[$badge][0] . '" awarded.';
                }
                break;
            case 'unbadge':
                $pdo->prepare('DELETE FROM user_badges WHERE user_id = ? AND badge = ?')->execute([$id, (string)($_POST['badge'] ?? '')]);
                break;
            case 'reset-link':
                $token = make_token($id, 'reset', '', 60 * 60 * 24);
                $_SESSION['admin_flash'] = 'Reset link (works once, for 24 hours). Send it to the user privately: '
                    . request_origin() . '/reset.php?token=' . $token;
                break;
            case 'ban':
                $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
                $st->execute([$id]);
                $target = $st->fetch();
                $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 300);
                $days = (string)($_POST['duration'] ?? '');
                $durations = ['1' => 86400, '3' => 3 * 86400, '7' => 7 * 86400, '30' => 30 * 86400, '90' => 90 * 86400, '365' => 365 * 86400, 'forever' => 0];
                if (!$target) {
                    $_SESSION['admin_flash'] = 'That account doesn\'t exist anymore.';
                } elseif ($id === (int)($_SESSION['admin_user'] ?? 0) || isset(ADMIN_ROLES[$target['role'] ?? ''])) {
                    $_SESSION['admin_flash'] = "Accounts with admin panel access can't be banned. Remove their access first.";
                } elseif ($reason === '' || !isset($durations[$days])) {
                    $_SESSION['admin_flash'] = 'Give a reason and pick how long the ban lasts.';
                } else {
                    $until = $durations[$days] === 0 ? 0 : time() + $durations[$days];
                    $pdo->prepare('UPDATE users SET ban_until = ?, ban_reason = ? WHERE id = ?')->execute([$until, $reason, $id]);
                    $pdo->prepare('UPDATE user_bans SET lifted_at = ? WHERE user_id = ? AND lifted_at IS NULL AND (until = 0 OR until > ?)')->execute([time(), $id, time()]);
                    $pdo->prepare('INSERT INTO user_bans (user_id, reason, until, created_at, by_who) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$id, $reason, $until, time(), admin_who()]);
                    $removed = delete_user_posts($id, !empty($_POST['delete_reviews']), !empty($_POST['delete_comments']));
                    $_SESSION['admin_flash'] = 'Banned ' . $target['display_name'] . ($until === 0 ? ' for good' : ' until ' . date('Y-m-d H:i', $until)) . '.'
                        . ($removed ? " Deleted $removed of their posts." : '');
                }
                break;
            case 'verify-email':
                $pdo->prepare('UPDATE users SET email_verified = 1 WHERE id = ?')->execute([$id]);
                $_SESSION['admin_flash'] = 'Email marked as confirmed. They can now like, review and post.';
                break;
            case 'unban':
                $pdo->prepare('UPDATE users SET ban_until = NULL WHERE id = ?')->execute([$id]);
                $pdo->prepare('UPDATE user_bans SET lifted_at = ? WHERE user_id = ? AND lifted_at IS NULL AND (until = 0 OR until > ?)')->execute([time(), $id, time()]);
                $_SESSION['admin_flash'] = 'Ban lifted. They can log in again.';
                break;
            case 'user-posts-delete':
                $removed = delete_user_posts($id, !empty($_POST['delete_reviews']), !empty($_POST['delete_comments']));
                $_SESSION['admin_flash'] = $removed ? "Deleted $removed post" . ($removed === 1 ? '' : 's') . '.' : 'Nothing to delete.';
                break;
            case 'user-delete':
                delete_user($id, !empty($_POST['delete_posts']));
                $_SESSION['admin_flash'] = 'Account deleted.';
                header('Location: ./?view=users'); exit;
            // ---- submissions ----
            case 'sub-draft':
                // a new game: first as a hidden draft in Admin → Games (edit, upload builds), then accept it here
                $st = $pdo->prepare('SELECT * FROM submissions WHERE id = ?');
                $st->execute([$id]);
                $sub = $st->fetch();
                if ($sub && $sub['kind'] === 'modedit' && $sub['status'] === 'open') {
                    // a mod correction: the same, edited in the mod editor (admin/mods.php)
                    $sd = json_decode($sub['data'], true) ?: [];
                    $base = null;
                    foreach (all_mods() as $mm) if ('m' . $mm['id'] === (string)$sub['game_id']) $base = $mm;
                    if (!$base) { $_SESSION['admin_flash'] = 'The mod of this correction no longer exists.'; break; }
                    if (empty($sd['draft']['json']) || !empty($_POST['fresh'])) {
                        $sd['draft'] = ['modedit' => (string)$base['id'], 'base' => $base, 'json' => build_mod_json($sd['changes'] ?? [], $base)];
                    }
                    $sd['draft']['stars'] = max(0, min(20, (int)($_POST['stars'] ?? 1)));
                    $sd['draft']['badge'] = (string)($_POST['badge'] ?? '');
                    $sd['draft']['reply'] = mb_substr(trim((string)($_POST['reply'] ?? '')), 0, 500);
                    $pdo->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($sd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
                    header('Location: mods.php?id=' . urlencode((string)$base['id']) . '&subdraft=' . $id); exit;
                }
                if ($sub && $sub['kind'] === 'edit' && $sub['status'] === 'open') {
                    // a correction: the game as it would become, kept with the submission (not in games.json);
                    // edited in the game editor, then on accept the changes made there go into the game
                    $sd = json_decode($sub['data'], true) ?: [];
                    $base = all_games()[(string)$sub['game_id']] ?? null;
                    if (!$base) { $_SESSION['admin_flash'] = 'The game of this correction no longer exists.'; break; }
                    if (empty($sd['draft']['json']) || !empty($_POST['fresh'])) {
                        $sd['draft'] = ['edit' => (string)$base['id'], 'base' => $base,
                            'json' => game_add_links(build_game_json($sd['changes'] ?? [], $base), (array)($sd['addLinks'] ?? []))];
                    }
                    $sd['draft']['stars'] = max(0, min(20, (int)($_POST['stars'] ?? 1)));
                    $sd['draft']['badge'] = (string)($_POST['badge'] ?? '');
                    $sd['draft']['reply'] = mb_substr(trim((string)($_POST['reply'] ?? '')), 0, 500);
                    $pdo->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($sd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
                    header('Location: games.php?id=' . urlencode((string)$base['id']) . '&subdraft=' . $id); exit;
                }
                if (!$sub || !in_array($sub['kind'], ['game', 'mod'], true) || $sub['status'] !== 'open') { $_SESSION['admin_flash'] = 'Only an open new game, mod or game correction can be edited first.'; break; }
                $isModDraft = $sub['kind'] === 'mod';
                $dWord = $isModDraft ? 'mod' : 'game';
                $sd = json_decode($sub['data'], true) ?: [];
                $draftId = (string)($sd['draft'][$dWord] ?? '');
                if (!admin_draft_is_own($id, $sub['kind'], $dWord, $draftId)) $draftId = ''; // that id is another submission's draft now
                if ($draftId === '' || !isset(($isModDraft ? all_mods() : all_games())[$draftId])) {
                    try {
                        if ($isModDraft) {
                            // a mod: hidden in mods.json, its pictures in sm/<id>/
                            $mdata = load_content('mods');
                            $mdata['mods'] ??= [];
                            $mdata['bases'] = (object)($mdata['bases'] ?? []);
                            $newModId = next_mod_id($mdata['mods']);
                            $paths = publish_submission_images($sd['images'] ?? [], MOD_SHOT_FOLDER . '/' . $newModId, 0);
                            $m = build_mod_json($sd['values'] ?? [], null, $newModId, $paths);
                            $m['hidden'] = true;
                            $mdata['mods'][] = $m;
                            save_content('mods', $mdata, 'Draft from submission #' . $id . ' as mod #' . $newModId . ' ' . $m['title'] . ' (hidden)');
                            $draftId = (string)$newModId;
                        } else {
                            $content = load_content('games');
                            $newId = next_game_id($content['games']);
                            $paths = publish_submission_images($sd['images'] ?? [], 's/' . $newId, 0);
                            $g = set_game_visibility(build_game_json($sd['values'] ?? [], null, $newId, $paths), 'review');
                            // (game files sent with it keep waiting: they get their build ids when the submission is accepted)
                            $content['games'][] = $g;
                            save_content('games', $content, 'Draft from submission #' . $id . ' as game #' . $newId . ' ' . $g['title'] . ' (hidden)');
                            $draftId = (string)$newId;
                        }
                    } catch (Throwable $e) {
                        $_SESSION['admin_flash'] = 'Could not make the draft: ' . $e->getMessage() . '. Nothing was changed.';
                        header('Location: ./?view=submission&id=' . $id); exit;
                    }
                }
                // what was chosen for the sender (stars, badge, message) waits for the accept
                $sd['draft'] = [$dWord => $draftId, 'stars' => max(0, min(20, (int)($_POST['stars'] ?? 0))), 'badge' => (string)($_POST['badge'] ?? ''), 'reply' => mb_substr(trim((string)($_POST['reply'] ?? '')), 0, 500)];
                $pdo->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($sd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
                $_SESSION['admin_flash'] = 'Draft ' . $dWord . ' #' . $draftId . ' made (hidden). Edit it, upload builds, and save; then accept the submission to put it on the site.'
                    . (!empty($sd['files']) ? ' The ' . count($sd['files']) . ' ' . $dWord . ' file(s) sent with it are under Downloads in the editor; they get their build ' . ($isModDraft ? 'numbers' : 'ids') . ' when you accept the submission.' : '');
                header('Location: ' . ($isModDraft ? 'mods' : 'games') . '.php?id=' . urlencode($draftId) . '&sub=' . $id); exit;
            case 'sub-file-delete':
                // one waiting game file of a submission: deleted from the file server
                $st = $pdo->prepare('SELECT data FROM submissions WHERE id = ?');
                $st->execute([$id]);
                $sdF = json_decode((string)$st->fetchColumn(), true) ?: [];
                $tok = (string)($_POST['token'] ?? '');
                $keep = [];
                $gone = null;
                foreach ((array)($sdF['files'] ?? []) as $f) { if ((string)$f['token'] === $tok) $gone = $f; else $keep[] = $f; }
                if ($gone) {
                    submission_delete_builds([$gone]);
                    if ($keep) $sdF['files'] = $keep; else unset($sdF['files']);
                    $sdF['filesDeleted'] = (int)($sdF['filesDeleted'] ?? 0) + 1;
                    $pdo->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($sdF, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
                    $_SESSION['admin_flash'] = 'Deleted ' . $gone['name'] . ' from the waiting folder.';
                }
                // from the draft's editor: back there
                $back = (string)($_POST['back'] ?? '');
                header('Location: ' . (preg_match('#^(games|mods)\.php\?id=[\w%-]+(&subdraft=\d+)?$#', $back) ? $back : './?view=submission&id=' . $id)); exit;
            case 'sub-into':
                // a new game that is on the site already: it becomes a correction of that game,
                // with the chosen fields (then it's reviewed and accepted like any correction)
                $st = $pdo->prepare('SELECT * FROM submissions WHERE id = ?');
                $st->execute([$id]);
                $sub = $st->fetch();
                $into = (string)($_POST['into'] ?? '');
                $base = all_games()[$into] ?? null;
                if (!$sub || $sub['kind'] !== 'game' || $sub['status'] !== 'open' || !$base) { $_SESSION['admin_flash'] = 'That can\'t be done (anymore).'; break; }
                $sd = json_decode($sub['data'], true) ?: [];
                [$changes, $addLinks] = submission_into_changes((array)($sd['values'] ?? []), $base, (array)($_POST['how'] ?? []));
                $new = ['changes' => $changes, 'addLinks' => $addLinks, 'images' => !empty($_POST['pictures']) ? (array)($sd['images'] ?? []) : [],
                    'imageUrls' => (array)($sd['imageUrls'] ?? []), 'wasNewGame' => $sd['values'] ?? []] + (!empty($sd['files']) ? ['files' => $sd['files']] : []);
                if (!$changes && !$addLinks && !$new['images']) { $_SESSION['admin_flash'] = 'Nothing chosen to take over: pick at least one field (replace or add), or the pictures.'; header('Location: ./?view=submission&id=' . $id . '&into=' . urlencode($into) . '#into'); exit; }
                // pictures not taken over stay in the uploads until the submission is deleted
                $pdo->prepare("UPDATE submissions SET kind = 'edit', game_id = ?, data = ? WHERE id = ?")
                    ->execute([$into, json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
                $_SESSION['admin_flash'] = 'This submission is now a correction of #' . $into . ' ' . $base['title'] . '. Check the changes below and accept it to put them on the site.';
                header('Location: ./?view=submission&id=' . $id); exit;
            case 'sub-sheet':
                // a new game that is in the Google Sheet but not on the site: made with the sheet's id,
                // with per field the sheet's or the submission's info, as a hidden draft (like "Edit before publishing")
                require_once __DIR__ . '/../inc/sheet_compare.php';
                $st = $pdo->prepare('SELECT * FROM submissions WHERE id = ?');
                $st->execute([$id]);
                $sub = $st->fetch();
                $sheetId = (string)($_POST['sheet_id'] ?? '');
                if (!$sub || $sub['kind'] !== 'game' || $sub['status'] !== 'open' || !preg_match('/^\d+$/', $sheetId)) { $_SESSION['admin_flash'] = 'That can\'t be done (anymore).'; break; }
                try {
                    if (isset(all_games()[$sheetId])) throw new RuntimeException('#' . $sheetId . ' is on the site already');
                    $export = sheet_export_cached();
                    $rows = $export['games'][$sheetId] ?? null;
                    if (!$rows) throw new RuntimeException('#' . $sheetId . ' is not in the sheet (anymore)');
                    $sd = json_decode($sub['data'], true) ?: [];
                    $content = load_content('games');
                    $sheetGame = src_new_game((int)$sheetId, $rows, src_vocab($content['games']));
                    $paths = !empty($_POST['pictures']) ? publish_submission_images($sd['images'] ?? [], 's/' . $sheetId, 0) : [];
                    $subGame = build_game_json($sd['values'] ?? [], null, (int)$sheetId, $paths);
                    $g = sub_pick_from_sheet($sheetGame, $subGame, (array)($_POST['how'] ?? []));
                    $fileNote = !empty($sd['files']) ? ' The game files get their build ids when you accept the submission.' : '';
                    if ($paths) { $g['thumbnail'] = $paths[0]; $g['screenshots'] = array_slice($paths, 1); }
                    $g['id'] = (int)$sheetId;
                    $g = set_game_visibility($g, 'review');
                    $content['games'][] = $g;
                    $GLOBALS['SKIP_SHEET_SYNC'] = true; // the sheet has it already
                    save_content('games', $content, 'Draft from submission #' . $id . ' as game #' . $sheetId . ' ' . $g['title'] . ' (the sheet\'s id, hidden)');
                    $sd['draft'] = ['game' => $sheetId, 'stars' => max(0, min(20, (int)($_POST['stars'] ?? 1))), 'badge' => (string)($_POST['badge'] ?? ''), 'reply' => ''];
                    $pdo->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($sd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
                    $_SESSION['admin_flash'] = 'Made game #' . $sheetId . ' (the sheet\'s id) from the sheet and the submission, hidden. Check it, then accept the submission to put it on the site.' . $fileNote;
                    header('Location: games.php?id=' . urlencode($sheetId) . '&sub=' . $id); exit;
                } catch (Throwable $e) {
                    $_SESSION['admin_flash'] = 'Could not make it: ' . $e->getMessage() . '. Nothing was changed.';
                    header('Location: ./?view=submission&id=' . $id); exit;
                }
            case 'sub-accept':
            case 'sub-reject':
                $st = $pdo->prepare('SELECT * FROM submissions WHERE id = ?');
                $st->execute([$id]);
                if ($sub = $st->fetch()) {
                    $accepted = $_POST['do'] === 'sub-accept';
                    $published = '';
                    $pubNote = '';
                    $sdDraft = json_decode($sub['data'], true) ?: [];
                    $isModDraft = $sub['kind'] === 'mod';
                    $dWord = $isModDraft ? 'mod' : 'game';
                    $draftId = in_array($sub['kind'], ['game', 'mod'], true) ? (string)($sdDraft['draft'][$dWord] ?? '') : '';
                    if ($draftId !== '' && !isset(($isModDraft ? all_mods() : all_games())[$draftId])) $draftId = ''; // the draft was deleted
                    if ($draftId !== '' && !admin_draft_is_own($id, $sub['kind'], $dWord, $draftId)) $draftId = ''; // deleted, and its id is another submission's draft now
                    if ($draftId !== '' && $isModDraft) {
                        // a mod edited first as a draft (sub-draft): that mod is the one
                        $newModId = (int)$draftId;
                        $mdata = load_content('mods');
                        $mdata['bases'] = (object)($mdata['bases'] ?? []);
                        foreach ($mdata['mods'] as &$dm) {
                            if ((string)$dm['id'] !== $draftId) continue;
                            if ($accepted && !empty($sdDraft['files']) && !empty($_POST['files_to_archive'])) {
                                $dm = admin_sub_files($dm, $id, $mdata['mods'], $pubNote, true);
                                $modFiles = true;
                            }
                            if ($accepted && !empty($_POST['publish'])) {
                                $dm = set_game_visibility($dm, 'site');
                                $published = (string)$dm['title'];
                            } elseif (!$accepted && !empty($_POST['drop_draft'])) {
                                $dm = null;
                            }
                        }
                        unset($dm);
                        $mdata['mods'] = array_values(array_filter($mdata['mods']));
                        if ($published !== '' || !empty($modFiles) || (!$accepted && !empty($_POST['drop_draft']))) {
                            save_content('mods', $mdata, ($accepted ? 'Published' : 'Deleted the draft of') . ' submission #' . $id . ' (mod #' . $draftId . ')');
                        }
                    } elseif ($draftId !== '') {
                        // edited first as a draft (sub-draft): that game is the one
                        $newId = (int)$draftId;
                        $content = load_content('games');
                        $filesAdded = false;
                        foreach ($content['games'] as &$dg) {
                            if ((string)$dg['id'] !== $draftId) continue;
                            if ($accepted && !empty($sdDraft['files']) && !empty($_POST['files_to_archive'])) {
                                $dg = admin_sub_files($dg, $id, $content['games'], $pubNote);
                                $filesAdded = true;
                            }
                            if ($accepted && !empty($_POST['publish'])) {
                                foreach ($content['games'] as $og) {
                                    if ($og && (string)$og['id'] !== $draftId && title_same((string)$og['title'], (string)$dg['title'])) {
                                        $_SESSION['admin_flash'] = 'Not accepted: game #' . $og['id'] . ' on the site has exactly the same name as the draft #' . $draftId . '. Change the name of one of them first, or merge them (Admin → Games → the game → Merge).';
                                        header('Location: ./?view=submission&id=' . $id); exit;
                                    }
                                }
                                $dg = set_game_visibility($dg, 'site');
                                $published = (string)$dg['title'];
                            } elseif (!$accepted && !empty($_POST['drop_draft'])) {
                                $dg = null; // rejected: the draft goes
                            }
                        }
                        unset($dg);
                        $content['games'] = array_values(array_filter($content['games']));
                        if ($published !== '' || $filesAdded || (!$accepted && !empty($_POST['drop_draft']))) {
                            save_content('games', $content, ($accepted ? ($published !== '' ? 'Published' : 'Accepted') : 'Deleted the draft of') . ' submission #' . $id . ' (game #' . $draftId . ')' . ($filesAdded ? ' with its game files' : ''));
                        }
                    } elseif ($accepted && !empty($_POST['publish'])) {
                        // put it straight into games.json (with the pictures in s/<id>/)
                        try {
                            $sd = json_decode($sub['data'], true) ?: [];
                            $content = load_content('games');
                            if ($sub['kind'] === 'mod' || $sub['kind'] === 'modedit') {
                                // a pony mod: into mods.json, its pictures in sm/<id>/
                                $mdata = load_content('mods');
                                $mdata['mods'] ??= [];
                                $mdata['bases'] = (object)($mdata['bases'] ?? []);
                                if ($sub['kind'] === 'modedit') {
                                    $idx = null;
                                    foreach ($mdata['mods'] as $i => $m) if ('m' . $m['id'] === (string)$sub['game_id']) { $idx = $i; break; }
                                    if ($idx === null) throw new RuntimeException('the mod no longer exists');
                                    $base = $mdata['mods'][$idx];
                                    $published = $base['title'];
                                    $what = 'Published correction #' . $id . ' for mod #' . $base['id'] . ' ' . $base['title'];
                                    if (!empty($sd['shots'])) {
                                        $missing = 0;
                                        $items = submission_shot_items($base, $sd['shots'], $missing);
                                        if (!$items) throw new RuntimeException('none of the suggested pictures can be found anymore');
                                        $m = correction_apply($base, $sd, fn($c) => build_mod_json($sd['changes'] ?? [], $c));
                                        $paths = save_folder_shots(MOD_SHOT_FOLDER, (int)$base['id'], $items);
                                        $m['thumbnail'] = $paths[0];
                                        $m['screenshots'] = array_slice($paths, 1);
                                        if ($missing) $pubNote = " Note: $missing of the suggested pictures didn't exist anymore and were left out.";
                                    } else {
                                        $paths = publish_submission_images($sd['images'] ?? [], MOD_SHOT_FOLDER . '/' . $base['id'], count(mod_shots($base)));
                                        $m = correction_apply($base, $sd, fn($c) => build_mod_json($sd['changes'] ?? [], $c));
                                        if ($paths) $m = build_mod_json([], $m, null, $paths); // the new pictures, at the end
                                    }
                                    $mdata['mods'][$idx] = admin_sub_files($m, $id, $mdata['mods'], $pubNote, true);
                                } else {
                                    $newModId = next_mod_id($mdata['mods']);
                                    $paths = publish_submission_images($sd['images'] ?? [], MOD_SHOT_FOLDER . '/' . $newModId, 0);
                                    $m = build_mod_json($sd['values'] ?? [], null, $newModId, $paths);
                                    $m = admin_sub_files($m, $id, $mdata['mods'], $pubNote, true);
                                    $mdata['mods'][] = $m;
                                    $published = $m['title'];
                                    $what = 'Published submission #' . $id . ' as mod #' . $newModId . ' ' . $m['title'];
                                }
                                save_content('mods', $mdata, $what);
                            } elseif ($sub['kind'] === 'edit') {
                                $idx = null;
                                foreach ($content['games'] as $i => $g) if ((string)$g['id'] === (string)$sub['game_id']) { $idx = $i; break; }
                                if ($idx === null) throw new RuntimeException('the game no longer exists');
                                $base = $content['games'][$idx];
                                $published = $base['title'];
                                $what = 'Published correction #' . $id . ' for game #' . $base['id'] . ' ' . $base['title'];
                                if (!empty($sd['shots'])) {
                                    // the suggested set of pictures, in its order (renamed to 0, 1, 2… like the editor does)
                                    $missing = 0;
                                    $items = submission_shot_items($base, $sd['shots'], $missing);
                                    if (!$items) throw new RuntimeException('none of the suggested pictures can be found anymore');
                                    $g = admin_correction_game($base, $sd);
                                    $g = admin_sub_files($g, $id, $content['games'], $pubNote);
                                    [$g['thumbnail'], $g['screenshots'], $sb] = save_game_shots($base, $items, shot_folder_users($content['games']));
                                    $content['games'][$idx] = $g;
                                    save_content('games', $content, $what . ' (pictures)', [$sb]);
                                    if ($missing) $pubNote .= " Note: $missing of the suggested pictures didn't exist anymore and were left out.";
                                } else {
                                    // older corrections: new pictures are added at the end
                                    $start = count($base['screenshots'] ?? []) + 1;
                                    $paths = publish_submission_images($sd['images'] ?? [], game_image_folder($base), $start);
                                    $g = admin_correction_game($base, $sd);
                                    if ($paths) $g = build_game_json([], $g, null, $paths); // the new pictures, at the end
                                    $content['games'][$idx] = admin_sub_files($g, $id, $content['games'], $pubNote);
                                    save_content('games', $content, $what);
                                }
                            } elseif ($sub['kind'] === 'resource') {
                                // a resource: into resources.json, the previews in asset_previews/<id>/
                                $res = load_content('resources');
                                $newRes = 0;
                                foreach ($res['assets'] as $a) $newRes = max($newRes, (int)$a['id'] + 1);
                                $paths = publish_submission_images($sd['images'] ?? [], 'asset_previews/' . $newRes, 0);
                                $item = build_resource_json($sd['values'] ?? [], $newRes, $paths);
                                $res['assets'][] = $item;
                                $published = $item['name'];
                                save_content('resources', refresh_resource_lists($res), 'Published submission #' . $id . ' as resource #' . $newRes . ' ' . $item['name']);
                            } else {
                                foreach ($content['games'] as $og) {
                                    if (title_same((string)$og['title'], (string)($sd['values']['title'] ?? ''))) {
                                        throw new RuntimeException('a game with exactly this name is on the site already (#' . $og['id'] . '). Make it a correction of that game ("Already on the site?"), or change the name first ("Edit before publishing")');
                                    }
                                }
                                $newId = next_game_id($content['games']);
                                $paths = publish_submission_images($sd['images'] ?? [], 's/' . $newId, 0);
                                $g = build_game_json($sd['values'] ?? [], null, $newId, $paths);
                                $g = admin_sub_files($g, $id, $content['games'], $pubNote);
                                $content['games'][] = $g;
                                $published = $g['title'];
                                save_content('games', $content, 'Published submission #' . $id . ' as game #' . $newId . ' ' . $g['title']);
                            }
                        } catch (Throwable $e) {
                            $_SESSION['admin_flash'] = 'Could not publish: ' . $e->getMessage() . '. Nothing was changed.';
                            header('Location: ./?view=submission&id=' . $id); exit;
                        }
                    }
                    if (!$accepted) {
                        // rejected: the game files waiting on the file server go
                        $sdR = json_decode((string)$pdo->query('SELECT data FROM submissions WHERE id = ' . (int)$id)->fetchColumn(), true) ?: [];
                        if (!empty($sdR['files'])) { submission_delete_builds($sdR['files']); $sdR['filesDeleted'] = count($sdR['files']); unset($sdR['files']); $pdo->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($sdR, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]); }
                    }
                    $pdo->prepare('UPDATE submissions SET status = ?, reply = ?, reviewed_at = ? WHERE id = ?')
                        ->execute([$accepted ? 'accepted' : 'rejected', mb_substr(trim((string)($_POST['reply'] ?? '')), 0, 500), time(), $id]);
                    $uid = (int)($sub['user_id'] ?? 0);
                    $stars = max(0, min(20, (int)($_POST['stars'] ?? 0)));
                    if ($accepted && $uid && $stars) {
                        $what = in_array($sub['kind'], ['edit', 'modedit'], true) ? 'Corrected ' : 'Submitted ';
                        $sv = json_decode($sub['data'], true)['values'] ?? [];
                        $title = in_array($sub['kind'], ['edit', 'modedit'], true) ? (community_items()[$sub['game_id']]['title'] ?? 'a game')
                            : ($sub['kind'] === 'resource' ? 'the resource ' . ($sv['name'] ?? '') : ($sv['title'] ?? 'a game'));
                        $pdo->prepare('UPDATE users SET stars = stars + ? WHERE id = ?')->execute([$stars, $uid]);
                        $pdo->prepare('INSERT INTO star_events (user_id, amount, reason, created_at) VALUES (?, ?, ?, ?)')
                            ->execute([$uid, $stars, $what . $title, time()]);
                    }
                    $badge = (string)($_POST['badge'] ?? '');
                    if ($accepted && $uid && isset(BADGES[$badge])) {
                        $pdo->prepare('INSERT OR IGNORE INTO user_badges (user_id, badge, note, awarded_at) VALUES (?, ?, ?, ?)')
                            ->execute([$uid, $badge, '', time()]);
                    }
                    // tell the member (bell + daily email); not for submissions without an account
                    if ($uid) {
                        $sd = json_decode($sub['data'], true) ?: [];
                        $isEdit = in_array($sub['kind'], ['edit', 'modedit'], true);
                        $isRes = $sub['kind'] === 'resource';
                        $isModSub = in_array($sub['kind'], ['mod', 'modedit'], true);
                        $gid = $isEdit ? (string)$sub['game_id'] : ($isRes ? '' : ($isModSub ? (isset($newModId) ? 'm' . $newModId : '') : (string)($newId ?? '')));
                        $games2 = community_items(); // games and mods ("m<id>")
                        $name = $isEdit ? (string)($games2[$gid]['title'] ?? 'a game') : (string)($sd['values'][$isRes ? 'name' : 'title'] ?? 'your game');
                        $live = $accepted && $gid !== '' && isset($games2[$gid]) && ($draftId === '' || $published !== ''); // a draft kept hidden isn't live
                        $reply = mb_substr(trim((string)($_POST['reply'] ?? '')), 0, 500);
                        $body = $reply !== '' ? $reply : ($accepted
                            ? ($isEdit ? 'Thanks for helping keep the info right!' : ($live || ($isRes && $published !== '') ? 'It\'s on the site now. Thanks for sharing it!' : 'It will be on the site soon. Thanks for sharing it!'))
                            : 'Sorry, it couldn\'t be added this time.');
                        $earned = [];
                        if ($accepted && $stars) $earned[] = $stars . ' gold star' . ($stars === 1 ? '' : 's');
                        if ($accepted && isset(BADGES[$badge])) $earned[] = 'the ' . BADGES[$badge][0] . ' badge';
                        if ($earned) $body .= ' You earned ' . implode(' and ', $earned) . '.';
                        $title = $accepted
                            ? ($isEdit ? 'Your correction to “' . $name . '” was accepted' : ($isRes ? 'Your resource “' . $name . '” was accepted 🎉' : ($isModSub ? 'Your mod “' : 'Your game “') . $name . '” was accepted 🎉'))
                            : ($isEdit ? 'Your correction to “' . $name . '” wasn\'t accepted' : 'Your submission “' . $name . '” wasn\'t accepted');
                        $link = $live ? game_path($games2[$gid]) : '/account#submissions';
                        if ($isRes && $accepted && $published !== '') $link = '/resources?resource=' . (int)($newRes ?? 0);
                        notify_submission($uid, $gid, $title, $body, $id, $link);
                    }
                    // to the moderators' Discord channel, if set up (inc/discord.php)
                    $sd = json_decode($sub['data'], true) ?: [];
                    $isEdit = in_array($sub['kind'], ['edit', 'modedit'], true);
                    $gidD = $isEdit ? (string)$sub['game_id'] : ($sub['kind'] === 'resource' ? '' : ($sub['kind'] === 'mod' ? (isset($newModId) ? 'm' . $newModId : '') : (string)($newId ?? '')));
                    $gamesD = community_items();
                    $rewards = [];
                    if ($accepted && $uid && $stars) $rewards[] = $stars . ' gold star' . ($stars === 1 ? '' : 's');
                    if ($accepted && $uid && isset(BADGES[$badge])) $rewards[] = BADGES[$badge][2] . ' ' . BADGES[$badge][0] . ' badge';
                    $memberSt = $pdo->prepare('SELECT display_name FROM users WHERE id = ?');
                    $memberSt->execute([$uid]);
                    $member = $uid ? (string)($memberSt->fetchColumn() ?: 'a deleted account') : ((string)($sub['name'] ?? '') !== '' ? $sub['name'] . ' (no account)' : 'someone without an account');
                    discord_submission_done($id, [
                        'accepted' => $accepted, 'edit' => $isEdit,
                        'name' => $isEdit ? (string)($gamesD[$gidD]['title'] ?? 'game #' . $gidD) : (string)($sd['values']['title'] ?? $sd['values']['name'] ?? 'untitled'),
                        'resource' => $sub['kind'] === 'resource', 'mod' => $sub['kind'] === 'mod',
                        'game_id' => $gidD, 'live' => $accepted && $gidD !== '' && isset($gamesD[$gidD]) && ($draftId === '' || $published !== ''),
                        'reply' => mb_substr(trim((string)($_POST['reply'] ?? '')), 0, 500), 'notified' => $uid > 0,
                        'rewards' => implode(' and ', $rewards), 'by' => admin_who(), 'member' => $member, 'published' => $published !== '',
                    ]);
                    if ($draftId !== '' && $accepted && $published === '') $_SESSION['admin_flash'] = 'Accepted. ' . ucfirst($dWord) . ' #' . $draftId . ' stays hidden: put it on the site in ' . ($isModDraft ? 'Admin → Mods (Visibility).' : 'Admin → Games (Visibility).') . $pubNote;
                    elseif ($draftId !== '') $_SESSION['admin_flash'] = $accepted ? 'Accepted and put ' . $dWord . ' #' . $draftId . ' “' . $published . '” on the site.' . $pubNote : 'Marked as rejected' . (!empty($_POST['drop_draft']) ? ', and the draft ' . $dWord . ' #' . $draftId . ' was deleted.' : '; the draft ' . $dWord . ' #' . $draftId . ' stays (hidden).');
                    else $_SESSION['admin_flash'] = !$accepted ? 'Marked as rejected.'
                        : ($published !== '' ? "Accepted and published “{$published}” to " . ($sub['kind'] === 'resource' ? 'resources.json.' : (in_array($sub['kind'], ['mod', 'modedit'], true) ? 'mods.json.' : 'games.json.')) . $pubNote
                            : 'Marked as accepted. Don\'t forget to put it in ' . ($sub['kind'] === 'resource' ? 'resources.json!' : (in_array($sub['kind'], ['mod', 'modedit'], true) ? 'the mods (Admin → Mods)!' : 'games.json!')));
                }
                header('Location: ./?view=submissions'); exit;
            case 'sub-reopen':
                $pdo->prepare("UPDATE submissions SET status = 'open', reviewed_at = NULL WHERE id = ?")->execute([$id]);
                header('Location: ./?view=submission&id=' . $id); exit;
            case 'sub-delete':
                $st = $pdo->prepare('SELECT data FROM submissions WHERE id = ?');
                $st->execute([$id]);
                $sdDel = json_decode((string)$st->fetchColumn(), true) ?: [];
                submission_delete_builds((array)($sdDel['files'] ?? [])); // game files still waiting
                foreach (($sdDel['images'] ?? []) as $f) {
                    if (preg_match('/^[a-f0-9]{24}\.(jpg|png|webp|gif)$/', $f)) @unlink(uploads_dir() . '/' . $f);
                }
                $pdo->prepare('DELETE FROM submissions WHERE id = ?')->execute([$id]);
                $_SESSION['admin_flash'] = 'Submission deleted.';
                header('Location: ./?view=submissions'); exit;
            case 'role':
                $role = (string)($_POST['role'] ?? '');
                if ($id === (int)($_SESSION['admin_user'] ?? 0)) {
                    $_SESSION['admin_flash'] = "You can't change your own access.";
                } else {
                    $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([isset(ADMIN_ROLES[$role]) ? $role : '', $id]);
                    $_SESSION['admin_flash'] = isset(ADMIN_ROLES[$role]) ? 'This account now has ' . ADMIN_ROLES[$role] . ' access to the admin panel.' : 'Admin access removed.';
                }
                break;
            case 'avatar-remove': // an unfitting profile picture (on the account's page)
                $st = $pdo->prepare('SELECT display_name, avatar_url FROM users WHERE id = ?');
                $st->execute([$id]);
                $target = $st->fetch();
                if ($target && $target['avatar_url'] !== '') {
                    avatar_remove($id);
                    notify_moderation($id, '', 'A moderator removed your profile picture',
                        'It didn\'t fit the site rules. You can upload another picture in your settings.', 0);
                    $_SESSION['admin_flash'] = 'Removed the profile picture of ' . $target['display_name'] . '; they got a message about it.';
                } else {
                    $_SESSION['admin_flash'] = 'That account has no profile picture (anymore).';
                }
                break;
            case 'logout': admin_logout(); header('Location: ./'); exit;
        }
        $back = isset($_POST['view']) ? '?view=' . urlencode((string)$_POST['view']) : '';
        if (($_POST['view'] ?? '') === 'user') $back .= '&id=' . $id;
        if (($_POST['view'] ?? '') === 'posts' && !empty($_POST['user'])) $back .= '&user=' . (int)$_POST['user'];
        header('Location: ./' . $back); exit;
    }
}

$games = community_items(); // games and mods ("m<id>")
$gameLink = function (string $gid) use ($games): string {
    $g = $games[$gid] ?? null;
    return $g ? '<a href="' . h(game_path($g)) . '" target="_blank" rel="noopener">' . h($g['title']) . '</a>' : 'game #' . h($gid);
};
$when = fn(int $t) => date('Y-m-d H:i', $t);
$form = function (string $do, int $id, string $label, string $view, bool $danger = false, array $extra = []) use ($csrf): string {
    $more = '';
    foreach ($extra as $k => $v) $more .= '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
    return '<form method="post"><input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<input type="hidden" name="do" value="' . h($do) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="view" value="' . h($view) . '">' . $more
        . '<button' . ($danger ? ' class="danger" title="Deletes it for good"' : '') . '>' . h($label) . '</button></form>';
};
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Moderation | Pony Games</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&amp;family=Silkscreen&amp;display=swap">
<link rel="stylesheet" href="admin.css?v=28">
</head>
<body>
<?php if (empty($_SESSION['admin'])): ?>
  <form class="login" method="post">
    <img class="login__mascot" src="/assets/mascot-head.png" alt="" width="72" height="72">
    <h1>Pony Games admin</h1>
    <p class="muted login__sub">Moderation and content management</p>
    <?php if ($hash === ''): ?>
      <p class="err">No ADMIN_PASSWORD_HASH is set in .env yet, so nobody can log in.</p>
    <?php endif ?>
    <?php if ($error): ?><p class="err"><?= h($error) ?></p><?php endif ?>
    <?php if ($siteUser): ?>
      <p class="err">You're logged in as <strong><?= h($siteUser['display_name']) ?></strong>, but this account has no access to the admin panel. Ask an admin to give it access.</p>
    <?php else: ?>
      <a class="button primary wide-btn" href="/login?next=/admin/">Log in with your Pony Games account</a>
      <p class="muted or">or with the owner password</p>
    <?php endif ?>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
    <button>Log in</button>
  </form>
<?php else:
  $view = in_array($_GET['view'] ?? '', ['reports', 'resolved', 'report', 'posts', 'users', 'user', 'submissions', 'submission'], true) ? $_GET['view'] : 'reports';
  if (in_array($view, ['users', 'user'], true) && !admin_can_manage_accounts()) $view = 'reports';
  $pdo = db();
  $openCount = (int)$pdo->query('SELECT COUNT(*) FROM reports WHERE resolved = 0')->fetchColumn();
  $subCount = (int)$pdo->query("SELECT COUNT(*) FROM submissions WHERE status = 'open'")->fetchColumn();
?>
  <?php admin_nav($view, ['reports' => $openCount, 'submissions' => $subCount]); ?>
  <main>
  <?php $pageTitle = ['reports' => 'Reports', 'resolved' => 'Reports', 'report' => 'Report', 'submissions' => 'Submissions', 'posts' => 'Reviews &amp; discussion', 'users' => 'Accounts'][$view] ?? '';
    if ($pageTitle !== ''): ?><h2 class="page-title"><?= $pageTitle ?></h2><?php endif ?>
  <?php if (!empty($_SESSION['admin_flash'])): ?><p class="flash"><?= h($_SESSION['admin_flash']) ?></p><?php unset($_SESSION['admin_flash']); endif ?>
  <?php // security check (inc/admin_ui.php): private files that can be downloaded from outside
    foreach (security_problems(isset($_GET['recheck'])) as $problem): ?>
    <p class="flash flash--error"><strong>Security:</strong> <?= h($problem) ?> <a href="?recheck=1">Check again</a></p>
  <?php endforeach ?>
  <?php if ($view === 'submissions'):
    $show = in_array($_GET['show'] ?? '', ['open', 'accepted', 'rejected'], true) ? $_GET['show'] : 'open';
    $st = $pdo->prepare('SELECT s.*, u.display_name AS member FROM submissions s LEFT JOIN users u ON u.id = s.user_id WHERE s.status = ? ORDER BY s.created_at DESC LIMIT 300');
    $st->execute([$show]);
    $rows = $st->fetchAll(); ?>
    <p class="subnav"><?php foreach (['open' => 'Open', 'accepted' => 'Accepted', 'rejected' => 'Rejected'] as $k => $l): ?>
      <a href="?view=submissions&amp;show=<?= $k ?>" class="<?= $show === $k ? 'on' : '' ?>"><?= $l ?></a><?php endforeach ?></p>
    <?php if (!$rows): ?><p class="empty">No <?= $show ?> submissions.</p><?php else: ?>
    <table>
      <tr><th>When</th><th>Type</th><th>Game / mod / resource</th><th>From</th><th>Note</th><th></th></tr>
      <?php foreach ($rows as $r): $d = json_decode($r['data'], true) ?: []; ?>
        <tr>
          <td class="muted"><?= $when((int)$r['created_at']) ?></td>
          <td><?= ['edit' => '✎ Correction', 'resource' => '🧩 New resource', 'mod' => '🧱 New mod', 'modedit' => '✎ Mod correction'][$r['kind']] ?? '＋ New game' ?><?= $r['is_dev'] ? '<br><span class="muted">by the developer</span>' : '' ?></td>
          <td><?php if ($r['kind'] === 'edit' || $r['kind'] === 'modedit'): ?><?= $gameLink((string)$r['game_id']) ?><br><span class="muted"><?= h(implode(', ', array_merge(array_map(fn($k) => ($r['kind'] === 'modedit' ? MOD_FIELD_LABELS : SUBMIT_FIELD_LABELS)[$k] ?? $k, array_keys($d['changes'] ?? [])), !empty($d['shots']) ? ['pictures'] : []))) ?: 'note only' ?></span>
              <?php else: ?><strong><?= h($d['values']['title'] ?? $d['values']['name'] ?? '?') ?></strong><?php endif ?></td>
          <td><?= h($r['name'] ?: 'anonymous') ?><?= $r['member'] ? '<br><span class="muted">member</span>' : '' ?></td>
          <td class="body"><?= h(mb_strimwidth((string)$r['note'], 0, 140, '…')) ?></td>
          <td class="acts"><a class="button" href="?view=submission&amp;id=<?= (int)$r['id'] ?>">Review</a></td>
        </tr>
      <?php endforeach ?>
    </table>
    <?php endif ?>
  <?php elseif ($view === 'submission'):
    $st = $pdo->prepare('SELECT s.*, u.display_name AS member, u.stars AS member_stars FROM submissions s LEFT JOIN users u ON u.id = s.user_id WHERE s.id = ?');
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $sub = $st->fetch();
    if (!$sub): ?><p class="empty">That submission doesn't exist (anymore). <a href="?view=submissions">Back</a></p><?php
    elseif ($sub['kind'] === 'mod' || $sub['kind'] === 'modedit'):
      // a pony mod, or a correction to one (inc/mod_submissions.php)
      $d = json_decode($sub['data'], true) ?: [];
      $isEdit = $sub['kind'] === 'modedit';
      $allM = all_mods();
      $mod = null;
      if ($isEdit) foreach ($allM as $mm) if ('m' . $mm['id'] === (string)$sub['game_id']) $mod = $mm;
      $mid = $isEdit ? (int)($mod['id'] ?? 0) : next_mod_id($allM);
      $paths = [];
      $shotItems = null;
      $shotMissing = 0;
      if ($isEdit && $mod && !empty($d['shots'])) {
          $shotItems = submission_shot_items($mod, $d['shots'], $shotMissing);
          foreach (array_values($shotItems) as $i => $it) $paths[] = isset($it['keep']) && !folder_shot_parts(MOD_SHOT_FOLDER, $it['keep']) ? $it['keep'] : '/' . MOD_SHOT_FOLDER . '/' . $mid . '/' . $i . '.' . (isset($it['keep']) ? pathinfo($it['keep'], PATHINFO_EXTENSION) : $it['ext']);
          $json = build_mod_json($d['changes'] ?? [], $mod);
          if ($paths) { $json['thumbnail'] = $paths[0]; $json['screenshots'] = array_slice($paths, 1); }
      } else {
          $first = $isEdit && $mod ? count(mod_shots($mod)) : 0;
          foreach ($d['images'] ?? [] as $i => $f) $paths[] = '/' . MOD_SHOT_FOLDER . '/' . $mid . '/' . ($first + $i) . '.' . pathinfo($f, PATHINFO_EXTENSION);
          $json = $isEdit ? ($mod ? build_mod_json($d['changes'] ?? [], $mod, null, $paths) : null) : build_mod_json($d['values'] ?? [], null, $mid, $paths);
      }
      $current = $mod ? mod_form_values($mod) : [];
      $fields = $isEdit ? ($d['changes'] ?? []) : ($d['values'] ?? []);
      $newBase = !$isEdit && !array_filter($allM, fn($mm) => mod_base_slug((string)($mm['base'] ?? '')) === mod_base_slug((string)($d['values']['base'] ?? ''))); ?>
    <p><a href="?view=submissions">← All submissions</a></p>
    <div class="panel">
      <h2><?= $isEdit ? '✎ Correction for the mod ' . $gameLink((string)$sub['game_id']) : '🧱 New mod: ' . h($d['values']['title'] ?? '?') . ' <span class="muted">for ' . h($d['values']['base'] ?? '?') . '</span>' ?>
        <span class="tag tag--<?= h($sub['status']) ?>"><?= h($sub['status']) ?></span></h2>
      <p class="muted">Sent <?= $when((int)$sub['created_at']) ?> by <strong><?= h($sub['name'] ?: 'anonymous') ?></strong>
        <?= $sub['contact'] !== '' ? '(' . h($sub['contact']) . ')' : '' ?>
        <?= $sub['member'] ? ' · member <a href="?view=user&amp;id=' . (int)$sub['user_id'] . '">' . h($sub['member']) . '</a> ★ ' . (int)$sub['member_stars'] : ' · no account' ?>
        <?= $sub['is_dev'] ? ' · <strong>says they made this mod</strong>' : '' ?></p>
      <?php if ($isEdit && !$mod): ?><p class="flash flash--error">This mod doesn't exist anymore.</p><?php endif ?>
      <?php if ($newBase): ?><p class="muted">“<?= h($d['values']['base'] ?? '') ?>” has no mods yet: it becomes a new game under /mods. Check the spelling (the other games are <?= h(implode(', ', array_unique(array_map(fn($mm) => (string)$mm['base'], $allM)))) ?: 'none yet' ?>).</p><?php endif ?>
      <?php if ($sub['note'] !== ''): ?><blockquote class="note"><?= nl2br(h($sub['note'])) ?></blockquote><?php endif ?>
    </div>
    <div class="panel">
      <h3><?= $isEdit ? 'Changes' : 'Details' ?></h3>
      <?php if (!$fields): ?><p class="muted">No fields changed<?= !empty($d['shots']) ? ', only the pictures' : ', see the note' ?>.</p><?php else: ?>
      <table class="diff">
        <tr><th>Field</th><?php if ($isEdit): ?><th>Now</th><?php endif ?><th><?= $isEdit ? 'Suggested' : 'Value' ?></th></tr>
        <?php foreach ($fields as $k => $val): if (!$isEdit && ($val === '' || $val === [])) continue; ?>
          <tr><td><strong><?= h(MOD_FIELD_LABELS[$k] ?? $k) ?></strong></td>
            <?php if ($isEdit): ?><td class="body old"><?= nl2br(h(mod_value_text($k, $current[$k] ?? ''))) ?></td><?php endif ?>
            <td class="body new"><?= nl2br(h(mod_value_text($k, $val))) ?></td></tr>
        <?php endforeach ?>
      </table>
      <?php endif ?>
    </div>
    <?php if ($shotItems !== null): $nowShots = mod_shots($mod); ?>
    <div class="panel">
      <h3>Pictures <span class="muted">new order, first = cover</span></h3>
      <?php if ($shotMissing): ?><p class="flash flash--error"><?= $shotMissing ?> of the suggested pictures don't exist anymore; they'll be left out.</p><?php endif ?>
      <p class="muted">Now:</p>
      <div class="shots small-shots"><?php foreach ($nowShots as $i => $p): ?>
        <figure><img src="<?= h($p) ?>" alt="" loading="lazy"><figcaption><?= $i === 0 ? '★ cover' : $i ?></figcaption></figure>
      <?php endforeach ?></div>
      <p class="muted">Suggested:</p>
      <div class="shots small-shots"><?php foreach ($shotItems as $i => $it):
          if (isset($it['keep'])) { $src = $it['keep']; $was = array_search($it['keep'], $nowShots, true); $what = $was === $i ? 'same place' : 'was ' . ($was === 0 ? 'cover' : $was); }
          else { $src = 'file.php?f=' . rawurlencode($it['upload']); $what = $it['cropOf'] !== '' ? '<strong>cropped</strong>' : '<strong>new</strong>'; } ?>
        <figure><a href="<?= h($src) ?>" target="_blank"><img src="<?= h($src) ?>" alt="" loading="lazy"></a><figcaption><?= $i === 0 ? '★ cover' : $i ?> · <?= $what ?></figcaption></figure>
      <?php endforeach ?></div>
    </div>
    <?php elseif (!empty($d['images'])): ?>
    <div class="panel">
      <h3>Pictures <span class="muted">first = cover</span></h3>
      <div class="shots"><?php foreach ($d['images'] as $i => $f): ?>
        <figure><a href="file.php?f=<?= h($f) ?>" target="_blank"><img src="file.php?f=<?= h($f) ?>" alt=""></a>
          <figcaption><code><?= h(ltrim($paths[$i], '/')) ?></code></figcaption></figure>
      <?php endforeach ?></div>
    </div>
    <?php endif ?>
    <?php if (!empty($d['imageUrls'])): ?>
    <div class="panel"><h3>Picture links</h3><ul><?php foreach ($d['imageUrls'] as $u): ?><li><a href="<?= h($u) ?>" target="_blank" rel="noopener noreferrer nofollow"><?= h($u) ?></a></li><?php endforeach ?></ul>
      <p class="muted">Save these yourself and add them in Admin → Mods after publishing.</p></div>
    <?php endif ?>
    <?php if ($json): ?>
    <div class="panel">
      <details><summary><h3 style="display:inline"><?= $isEdit ? 'The mod after this change' : 'The new mod' ?></h3> <span class="muted">(mods.json, id <?= $mid ?>)</span></summary>
      <textarea class="json" readonly rows="18"><?= h(json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea></details>
    </div>
    <?php endif ?>
<?php admin_files_panel($sub, $d, $csrf, true); ?>
    <?php
      // edited first as a draft? (Admin → Mods, hidden until accepted here)
      $draft = !$isEdit ? ($d['draft'] ?? null) : null;
      $draftMod = $draft && admin_draft_is_own((int)$sub['id'], 'mod', 'mod', (string)($draft['mod'] ?? '')) ? ($allM[(string)($draft['mod'] ?? '')] ?? null) : null;
      // a mod correction edited first in the mod editor ("Edit before accepting")
      $corrDraft = $isEdit && !empty($d['draft']['json']) ? $d['draft'] : null;
      if ($corrDraft) $draft = $corrDraft;
    ?>
    <div class="panel">
      <?php if ($sub['status'] === 'open'): ?>
      <h3>Decision</h3>
<?php if ($corrDraft): ?>
      <p class="flash">Edited before accepting: on accept, <strong>the changes made in the editor</strong> go into mod #<?= h((string)$corrDraft['modedit']) ?> (instead of the fields above; changes made to the mod since then stay). · <a href="mods.php?id=<?= h((string)$corrDraft['modedit']) ?>&amp;subdraft=<?= (int)$sub['id'] ?>">edit it further →</a></p>
<?php endif ?>
<?php if ($draftMod): ?>
      <p class="flash">Draft: <strong>mod #<?= h((string)$draftMod['id']) ?> <?= h($draftMod['title']) ?></strong> (<?= h(strtolower(GAME_VISIBILITY[game_visibility($draftMod)])) ?>) · <a href="mods.php?id=<?= h((string)$draftMod['id']) ?>&amp;sub=<?= (int)$sub['id'] ?>">edit it, upload builds →</a></p>
<?php endif ?>
      <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$sub['id'] ?>">
        <label>Message for the sender (optional, members see it under the bell) <input name="reply" maxlength="500" placeholder="e.g. Thanks, it's on the site now!" value="<?= h((string)($draft['reply'] ?? '')) ?>"></label>
        <?php if ($sub['user_id']): $badgeNow = $draft ? (string)$draft['badge'] : ($isEdit ? 'fact-checker' : ''); ?>
        <div class="row">
          <label>Gold stars <input type="number" name="stars" value="<?= (int)($draft['stars'] ?? 1) ?>" min="0" max="20"></label>
          <label>Badge <select name="badge"><option value="">none</option><?php foreach (BADGES as $bid => $b): ?><option value="<?= h($bid) ?>"<?= $bid === $badgeNow ? ' selected' : '' ?>><?= $b[2] ?> <?= h($b[0]) ?></option><?php endforeach ?></select></label>
        </div>
        <?php else: ?><p class="muted">Sent without an account, so no stars or badges.</p><?php endif ?>
<?php if ($draftMod): ?>
        <label class="check"><input type="checkbox" name="publish" value="1" checked> On accept: put mod #<?= h((string)$draftMod['id']) ?> on the site (unticked: it stays hidden)</label>
<?php if (!empty($d['files'])): ?>
        <label class="check"><input type="checkbox" name="files_to_archive" value="1" checked> On accept: put the <?= count($d['files']) ?> mod file(s) in the archive (each gets the next mod build number and becomes a download of mod #<?= h((string)$draftMod['id']) ?>)</label>
<?php endif ?>
        <label class="check"><input type="checkbox" name="drop_draft" value="1" checked> On reject: delete the draft mod #<?= h((string)$draftMod['id']) ?></label>
        <div class="row"><button name="do" value="sub-accept">✓ Accept</button><button name="do" value="sub-reject" class="danger">✗ Reject</button></div>
<?php else: ?>
        <label class="check"><input type="checkbox" name="publish" value="1" checked> Publish it to the mods right away<?= $paths ? ' (with the pictures in ' . MOD_SHOT_FOLDER . '/' . $mid . '/)' : '' ?>. You can still edit it afterwards in Admin → Mods.</label>
<?php if (!empty($d['files'])): ?>
        <label class="check"><input type="checkbox" name="files_to_archive" value="1" checked> Put the <?= count($d['files']) ?> mod file(s) in the archive (each gets the next mod build number and becomes a download)</label>
<?php endif ?>
        <div class="row"><button name="do" value="sub-accept">✓ Accept</button><?php if (!$isEdit): ?><button name="do" value="sub-draft" title="Makes it a hidden mod in Admin → Mods first: edit it, upload builds, then come back here to accept">✎ Edit before publishing</button><?php elseif (!$corrDraft): ?><button name="do" value="sub-draft" title="Opens the mod with this correction in the mod editor: change what you like and save, then come back here to accept">✎ Edit before accepting</button><?php endif ?><button name="do" value="sub-reject" class="danger">✗ Reject</button></div>
<?php if (!$isEdit): ?>        <p class="muted">“Edit before publishing”: the mod is made hidden (with the pictures), so you can change everything and upload builds in the mod editor. It gets its id now. Then accept it here.</p>
<?php elseif (!$corrDraft): ?>        <p class="muted">“Edit before accepting”: the mod opens in the editor with this correction in it (its pictures and files too). What you save there is kept with the submission; the mod on the site only changes when you accept here.</p>
<?php endif ?>
<?php endif ?>
      </form>
      <?php else: ?>
      <p><?= $sub['status'] === 'accepted' ? '✓ Accepted' : '✗ Rejected' ?> on <?= $when((int)$sub['reviewed_at']) ?><?= $sub['reply'] !== '' ? ': “' . h($sub['reply']) . '”' : '' ?>
        <?php if ($isEdit && $mod): ?> · <a href="mods.php?id=<?= (int)$mod['id'] ?>">Edit the mod</a><?php endif ?></p>
      <?= $form('sub-reopen', (int)$sub['id'], 'Reopen', 'submission') ?>
      <?php endif ?>
      <?= $form('sub-delete', (int)$sub['id'], 'Delete submission and its pictures', 'submission', true) ?>
    </div>
    <?php elseif ($sub['kind'] === 'resource'):
      // a resource for data/resources.json
      $d = json_decode($sub['data'], true) ?: [];
      $v = $d['values'] ?? [];
      $resData = load_content('resources');
      $nextRes = 0;
      foreach ($resData['assets'] as $a) $nextRes = max($nextRes, (int)$a['id'] + 1);
      $paths = [];
      foreach ($d['images'] ?? [] as $i => $f) $paths[] = '/asset_previews/' . $nextRes . '/' . $i . '.' . pathinfo($f, PATHINFO_EXTENSION);
      $json = build_resource_json($v, $nextRes, $paths);
      $known = resource_choices(); ?>
    <p><a href="?view=submissions">← All submissions</a></p>
    <div class="panel">
      <h2>🧩 New resource: <?= h((string)($v['name'] ?? '?')) ?> <span class="tag tag--<?= h($sub['status']) ?>"><?= h($sub['status']) ?></span></h2>
      <p class="muted">Sent <?= $when((int)$sub['created_at']) ?> by <strong><?= h($sub['name'] ?: 'anonymous') ?></strong>
        <?= $sub['contact'] !== '' ? '(' . h($sub['contact']) . ')' : '' ?>
        <?= $sub['member'] ? ' · member <a href="?view=user&amp;id=' . (int)$sub['user_id'] . '">' . h($sub['member']) . '</a> ★ ' . (int)$sub['member_stars'] : ' · no account' ?>
        <?= $sub['is_dev'] ? ' · <strong>says they made it</strong>' : '' ?></p>
      <?php if ($sub['note'] !== ''): ?><blockquote class="note"><?= nl2br(h($sub['note'])) ?></blockquote><?php endif ?>
    </div>
    <div class="panel">
      <h3>Details</h3>
      <table class="diff">
        <?php foreach (RESOURCE_FIELD_LABELS as $k => $label): $val = $v[$k] ?? ''; if ($val === '' || $val === []) continue; ?>
          <tr><td><strong><?= h($label) ?></strong></td><td class="body new"><?php
            if ($k === 'downloads') echo implode('<br>', array_map(fn($u) => '<a href="' . h($u) . '" target="_blank" rel="noopener noreferrer nofollow">' . h($u) . '</a>', (array)$val));
            else echo h(submission_value_text($val));
            if ($k === 'license' && !isset($known['licenses'][$val])) echo ' <span class="muted">(new license: add its link in the JSON)</span>';
            if ($k === 'assetPack' && !in_array($val, $known['packs'], true)) echo ' <span class="muted">(new pack)</span>'; ?></td></tr>
        <?php endforeach ?>
      </table>
    </div>
    <?php if (!empty($d['images'])): ?>
    <div class="panel">
      <h3>Previews <span class="muted">first = thumbnail</span></h3>
      <div class="shots"><?php foreach ($d['images'] as $i => $f): ?>
        <figure><a href="file.php?f=<?= h($f) ?>" target="_blank"><img src="file.php?f=<?= h($f) ?>" alt=""></a>
          <figcaption><code><?= h(ltrim($paths[$i], '/')) ?></code> · <a href="file.php?f=<?= h($f) ?>&amp;download=1">download</a></figcaption></figure>
      <?php endforeach ?></div>
    </div>
    <?php endif ?>
    <div class="panel">
      <h3>New entry for resources.json</h3>
      <p class="muted">Publishing below adds this for you. Check that id <?= $nextRes ?> is still free if you add it by hand.</p>
      <textarea class="json" readonly rows="14"><?= h(json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea>
    </div>
    <div class="panel">
      <?php if ($sub['status'] === 'open'): ?>
      <h3>Decision</h3>
      <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$sub['id'] ?>">
        <label>Message for the sender (optional, members see it under the bell) <input name="reply" maxlength="500" placeholder="e.g. Lovely sprites, thank you!"></label>
        <?php if ($sub['user_id']): ?>
        <div class="row">
          <label>Gold stars <input type="number" name="stars" value="1" min="0" max="20"></label>
          <label>Badge <select name="badge"><option value="">none</option><?php foreach (BADGES as $bid => $b): ?><option value="<?= h($bid) ?>"<?= $sub['is_dev'] && $bid === 'asset-maker' ? ' selected' : '' ?>><?= $b[2] ?> <?= h($b[0]) ?></option><?php endforeach ?></select></label>
        </div>
        <?php else: ?><p class="muted">Sent without an account, so no stars or badges.</p><?php endif ?>
        <label class="check"><input type="checkbox" name="publish" value="1" checked> Publish it to resources.json right away<?= !empty($d['images']) ? ' (and put the previews in asset_previews/' . $nextRes . '/)' : '' ?></label>
        <div class="row"><button name="do" value="sub-accept">✓ Accept</button><button name="do" value="sub-reject" class="danger">✗ Reject</button></div>
      </form>
      <?php else: ?>
      <p><?= $sub['status'] === 'accepted' ? '✓ Accepted' : '✗ Rejected' ?> on <?= $when((int)$sub['reviewed_at']) ?><?= $sub['reply'] !== '' ? ': “' . h($sub['reply']) . '”' : '' ?></p>
      <?= $form('sub-reopen', (int)$sub['id'], 'Reopen', 'submission') ?>
      <?php endif ?>
      <?= $form('sub-delete', (int)$sub['id'], 'Delete submission and its pictures', 'submission', true) ?>
    </div>
    <?php else:
      $d = json_decode($sub['data'], true) ?: [];
      $isEdit = $sub['kind'] === 'edit';
      $game = $isEdit ? ($games[(string)$sub['game_id']] ?? null) : null;
      // the id it will probably get (no call to the Google Sheet here: that made this page slow);
      // the real id is asked when it's published or made a draft
      $nextId = next_game_id_guess(array_values(all_games()));
      $idProblem = '';
      $gid = $isEdit ? (string)$sub['game_id'] : (string)$nextId;
      $first = $isEdit && $game ? count($game['screenshots'] ?? []) + 1 : 0;
      $paths = [];
      $shotItems = null; // corrections with a new set of pictures
      $shotMissing = 0;
      if ($isEdit && $game && !empty($d['shots'])) {
          $shotItems = submission_shot_items($game, $d['shots'], $shotMissing);
          $paths = shot_item_paths($game, $shotItems, shot_folder_users($games));
          $json = build_game_json($d['changes'] ?? [], $game);
          if ($paths) { $json['thumbnail'] = $paths[0]; $json['screenshots'] = array_slice($paths, 1); }
      } else {
          foreach ($d['images'] ?? [] as $i => $f) $paths[] = '/s/' . $gid . '/' . ($first + $i) . '.' . pathinfo($f, PATHINFO_EXTENSION);
          $json = $isEdit
            ? ($game ? build_game_json($d['changes'] ?? [], $game, null, $paths) : null)
            : build_game_json($d['values'] ?? [], null, $nextId, $paths);
      }
      $current = $game ? game_form_values($game) : []; ?>
    <p><a href="?view=submissions">← All submissions</a></p>
    <div class="panel">
      <h2><?= $isEdit ? '✎ Correction for ' . $gameLink((string)$sub['game_id']) : '＋ New game: ' . h($d['values']['title'] ?? '?') ?>
        <span class="tag tag--<?= h($sub['status']) ?>"><?= h($sub['status']) ?></span></h2>
      <p class="muted">Sent <?= $when((int)$sub['created_at']) ?> by <strong><?= h($sub['name'] ?: 'anonymous') ?></strong>
        <?= $sub['contact'] !== '' ? '(' . h($sub['contact']) . ')' : '' ?>
        <?= $sub['member'] ? ' · member <a href="?view=user&amp;id=' . (int)$sub['user_id'] . '">' . h($sub['member']) . '</a> ★ ' . (int)$sub['member_stars'] : ' · no account' ?>
        <?= $sub['is_dev'] ? ' · <strong>says they made this game</strong>' : '' ?></p>
      <?php if ($sub['note'] !== ''): ?><blockquote class="note"><?= nl2br(h($sub['note'])) ?></blockquote><?php endif ?>
    </div>

    <div class="panel">
      <h3><?= $isEdit ? 'Changes' : 'Details' ?></h3>
      <?php $fields = $isEdit ? ($d['changes'] ?? []) : ($d['values'] ?? []); ?>
      <?php if (!$fields): ?><p class="muted">No fields changed, see the note.</p><?php else: ?>
      <table class="diff">
        <tr><th>Field</th><?php if ($isEdit): ?><th>Now</th><?php endif ?><th><?= $isEdit ? 'Suggested' : 'Value' ?></th></tr>
        <?php foreach ($fields as $k => $val): if (!$isEdit && ($val === '' || $val === [])) continue; ?>
          <tr><td><strong><?= h(SUBMIT_FIELD_LABELS[$k] ?? $k) ?></strong></td>
            <?php if ($isEdit): ?><td class="body old"><?= h(submission_value_text($current[$k] ?? '')) ?></td><?php endif ?>
            <td class="body new"><?= h(submission_value_text($val)) ?></td></tr>
        <?php endforeach ?>
      </table>
      <?php endif ?>
    </div>

<?php admin_files_panel($sub, $d, $csrf, false); ?>

<?php if ($isEdit && (!empty($d['addLinks']) || !empty($d['wasNewGame']))): ?>
    <div class="panel">
      <h3>Sent as a new game</h3>
      <p class="muted">This came in as a new game “<?= h((string)($d['wasNewGame']['title'] ?? '')) ?>” and was turned into a correction of this game: only the fields above change<?= !empty($d['addLinks']) ? ', and these links are added as downloads (the game\'s own downloads stay)' : '' ?>.</p>
<?php if (!empty($d['addLinks'])): ?>
      <ul><?php foreach ($d['addLinks'] as $l): ?><li><?= h(($l['label'] ?? '') !== '' ? $l['label'] . ': ' : '') ?><a href="<?= h($l['url']) ?>" target="_blank" rel="noopener noreferrer nofollow"><?= h($l['url']) ?></a></li><?php endforeach ?></ul>
<?php endif ?>
    </div>
<?php endif ?>

<?php if (!$isEdit && $sub['status'] === 'open' && empty($d['draft'])):
      // is it on the site already, or in the Google Sheet? (names are often written a bit differently)
      $subTitle = (string)($d['values']['title'] ?? '');
      $siteMatches = closest_games($subTitle, array_values(all_games()));
      $exact = array_values(array_filter($siteMatches, fn($m) => title_same((string)$m[0]['title'], $subTitle)));
      $into = isset($_GET['into']) ? (all_games()[(string)$_GET['into']] ?? null) : null;
      $sheetOn = function_exists('sheet_sync_enabled') && sheet_sync_enabled();
      $sheetMatches = null;
      $fromSheet = null;
      $sheetProblem = '';
      if ($sheetOn && (isset($_GET['sheet']) || isset($_GET['fromsheet']))) {
          require_once __DIR__ . '/../inc/sheet_compare.php';
          try {
              $exportS = sheet_export_cached(!empty($_GET['fresh']));
              $sheetMatches = closest_sheet_only($subTitle, $exportS, array_values(all_games()), 8, 50);
              $fsId = (string)($_GET['fromsheet'] ?? '');
              if ($fsId !== '' && isset($exportS['games'][$fsId]) && !isset(all_games()[$fsId])) {
                  $fromSheet = ['id' => $fsId, 'game' => src_new_game((int)$fsId, $exportS['games'][$fsId], src_vocab(array_values(all_games())))];
              }
          } catch (Throwable $e) {
              $sheetProblem = $e->getMessage();
          }
      }
      $subGameJson = build_game_json($d['values'] ?? [], null, 0, []); ?>
    <div class="panel" id="already">
      <h3>Already on the site, or in the sheet?</h3>
<?php if ($exact): ?>
      <p class="flash flash--error">Game #<?= h((string)$exact[0][0]['id']) ?> “<?= h($exact[0][0]['title']) ?>” has exactly this name. It can't be published as a second game with the same name: make it a correction of that game, or change the name (Edit before publishing).</p>
<?php endif ?>
<?php if ($siteMatches): ?>
      <p class="muted">Games on the site with a name like this:</p>
      <table class="list">
<?php foreach ($siteMatches as [$mg, $score]): ?>
        <tr><td><strong>#<?= h((string)$mg['id']) ?></strong> <a href="games.php?id=<?= h((string)$mg['id']) ?>" target="_blank"><?= h($mg['title']) ?></a> <span class="muted"><?= h(implode(', ', (array)($mg['author'] ?? []))) ?></span></td>
          <td class="muted"><?= $score ?>% alike</td>
          <td><a class="button small" href="?view=submission&amp;id=<?= (int)$sub['id'] ?>&amp;into=<?= h((string)$mg['id']) ?>#into">Make it a correction of #<?= h((string)$mg['id']) ?> →</a></td></tr>
<?php endforeach ?>
      </table>
<?php else: ?>
      <p class="muted">No game on the site has a name like “<?= h($subTitle) ?>”.</p>
<?php endif ?>
<?php if ($sheetOn): ?>
<?php if ($sheetMatches === null): ?>
      <p><a class="button small" href="?view=submission&amp;id=<?= (int)$sub['id'] ?>&amp;sheet=1#already" data-busy="Getting the sheet…">Look in the Google Sheet</a> <span class="muted">for games with a name like this that are in the sheet but not on the site</span></p>
<?php elseif ($sheetProblem !== ''): ?>
      <p class="flash flash--error">Could not look in the sheet: <?= h($sheetProblem) ?></p>
<?php elseif (!$sheetMatches): ?>
      <p class="muted">In the sheet (games not on the site): nothing with a name like this.</p>
<?php else: ?>
      <p class="muted">In the Google Sheet, but not on the site:</p>
      <table class="list">
<?php foreach ($sheetMatches as $m): ?>
        <tr><td><strong>#<?= h($m['id']) ?></strong> <?= h($m['name']) ?> <span class="muted">sheet <?= h(sheet_row_list($m['rows'])) ?></span></td>
          <td class="muted"><?= $m['score'] ?>% alike</td>
          <td><a class="button small" href="?view=submission&amp;id=<?= (int)$sub['id'] ?>&amp;fromsheet=<?= h($m['id']) ?>#fromsheet">Use the sheet's #<?= h($m['id']) ?> →</a></td></tr>
<?php endforeach ?>
      </table>
<?php endif ?>
<?php endif ?>
    </div>

<?php if ($into): $intoNow = game_form_values($into); ?>
    <div class="panel" id="into">
      <h3>Make it a correction of #<?= h((string)$into['id']) ?> <?= h($into['title']) ?></h3>
      <p class="muted">Per field: keep what the game has, take the submitted value, or add it to the list. Links are only added (the game's downloads stay). Then it's a correction: you see the changes and accept it as usual. The sender gets the stars and the message as for a correction.</p>
      <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$sub['id'] ?>"><input type="hidden" name="into" value="<?= h((string)$into['id']) ?>">
        <table class="diff">
          <tr><th>Field</th><th>Now on #<?= h((string)$into['id']) ?></th><th>Submitted</th><th>Take</th></tr>
<?php foreach (SUB_INTO_FIELDS as $k => $isList):
        $val = $d['values'][$k] ?? null;
        if ($val === null || $val === '' || $val === []) continue;
        $nowText = submission_value_text($intoNow[$k] ?? '');
        $newText = submission_value_text($val);
        $same = $nowText === $newText;
        $default = $same || $k === 'title' ? 'keep' : ($isList ? 'add' : (trim($nowText) === '' || $nowText === 'Unknown' ? 'replace' : 'keep')); ?>
          <tr><td><strong><?= h(SUBMIT_FIELD_LABELS[$k] ?? $k) ?></strong></td>
            <td class="body old"><?= h($nowText) ?></td><td class="body new"><?= h($newText) ?></td>
            <td class="nowrap"><?php if ($same): ?><span class="muted">the same</span><input type="hidden" name="how[<?= h($k) ?>]" value="keep"><?php else: ?>
              <label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="keep"<?= $default === 'keep' ? ' checked' : '' ?>> keep</label>
              <?php if ($k !== 'links'): ?><label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="replace"<?= $default === 'replace' ? ' checked' : '' ?>> replace</label><?php endif ?>
              <?php if ($isList): ?><label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="add"<?= $default === 'add' ? ' checked' : '' ?>> add</label><?php endif ?>
            <?php endif ?></td></tr>
<?php endforeach ?>
        </table>
<?php if (!empty($d['images'])): ?>
        <label class="check"><input type="checkbox" name="pictures" value="1"> Add the <?= count($d['images']) ?> submitted pictures to the game's pictures (at the end)</label>
<?php endif ?>
        <div class="row"><button class="primary" name="do" value="sub-into">Make it a correction of #<?= h((string)$into['id']) ?></button> <a href="?view=submission&amp;id=<?= (int)$sub['id'] ?>">cancel</a></div>
      </form>
    </div>
<?php endif ?>

<?php if ($fromSheet): $sg = $fromSheet['game']; ?>
    <div class="panel" id="fromsheet">
      <h3>Make it game #<?= h($fromSheet['id']) ?> of the sheet</h3>
      <p class="muted">The game gets the sheet's id #<?= h($fromSheet['id']) ?>. Per field: what the sheet has, what was submitted, or both (lists). It's made hidden, as a draft: check it in the game editor, then accept the submission here to put it on the site.</p>
      <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$sub['id'] ?>"><input type="hidden" name="sheet_id" value="<?= h($fromSheet['id']) ?>">
        <table class="diff">
          <tr><th>Field</th><th>In the sheet</th><th>Submitted</th><th>Take</th></tr>
<?php foreach (SUB_SHEET_FIELDS as $k => [$label, $isList]):
        $a = sub_field_text($sg, $k);
        $b = sub_field_text($subGameJson, $k);
        if ($a === '' && $b === '') continue;
        $same = $a === $b;
        $default = $a === '' ? 'sub' : ($isList && $b !== '' && !$same ? 'both' : 'sheet'); ?>
          <tr><td><strong><?= h($label) ?></strong></td>
            <td class="body old"><?= nl2br(h($a)) ?></td><td class="body new"><?= nl2br(h($b)) ?></td>
            <td class="nowrap"><?php if ($same): ?><span class="muted">the same</span><input type="hidden" name="how[<?= h($k) ?>]" value="sheet"><?php else: ?>
              <label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="sheet"<?= $default === 'sheet' ? ' checked' : '' ?>> sheet</label>
              <label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="sub"<?= $default === 'sub' ? ' checked' : '' ?>> submitted</label>
              <?php if ($isList): ?><label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="both"<?= $default === 'both' ? ' checked' : '' ?>> both</label><?php endif ?>
            <?php endif ?></td></tr>
<?php endforeach ?>
        </table>
<?php if (!empty($d['images'])): ?>
        <label class="check"><input type="checkbox" name="pictures" value="1" checked> Use the <?= count($d['images']) ?> submitted pictures (saved in s/<?= h($fromSheet['id']) ?>/)</label>
<?php endif ?>
<?php if (!empty($d['files'])): ?>
        <p class="muted">The <?= count($d['files']) ?> game file(s) sent with it get their build ids when you accept the submission.</p>
<?php endif ?>
        <div class="row"><button class="primary" name="do" value="sub-sheet">Make game #<?= h($fromSheet['id']) ?> (hidden)</button> <a href="?view=submission&amp;id=<?= (int)$sub['id'] ?>&amp;sheet=1#already">cancel</a></div>
      </form>
    </div>
<?php endif ?>
<?php endif ?>

    <?php if ($shotItems !== null): $nowShots = game_shots($game); ?>
    <div class="panel">
      <h3>Pictures <span class="muted">new order, first = cover</span></h3>
      <?php if ($shotMissing): ?><p class="flash flash--error"><?= $shotMissing ?> of the suggested pictures don't exist anymore (the game's pictures were changed since); they'll be left out.</p><?php endif ?>
      <p class="muted">Now:</p>
      <div class="shots small-shots"><?php foreach ($nowShots as $i => $p): ?>
        <figure><img src="<?= h($p) ?>" alt="" loading="lazy"><figcaption><?= $i === 0 ? '★ cover' : $i ?> · <code><?= h(basename($p)) ?></code></figcaption></figure>
      <?php endforeach ?></div>
      <p class="muted">Suggested:</p>
      <div class="shots small-shots"><?php foreach ($shotItems as $i => $it):
          if (isset($it['keep'])) { $src = $it['keep']; $was = array_search($it['keep'], $nowShots, true); $what = $was === $i ? 'same place' : 'was ' . ($was === 0 ? 'cover' : $was); }
          else { $src = 'file.php?f=' . rawurlencode($it['upload']); $what = $it['cropOf'] !== '' ? '<strong>cropped</strong> from ' . h(basename($it['cropOf'])) : '<strong>new</strong>'; } ?>
        <figure><a href="<?= h($src) ?>" target="_blank"><img src="<?= h($src) ?>" alt="" loading="lazy"></a>
          <figcaption><?= $i === 0 ? '★ cover' : $i ?> · <?= $what ?></figcaption></figure>
      <?php endforeach ?></div>
      <?php $removed = array_diff($nowShots, array_column($shotItems, 'keep'), array_filter(array_column($shotItems, 'cropOf'))); ?>
      <?php if ($removed): ?><p class="muted">Removed: <?= h(implode(', ', array_map('basename', $removed))) ?></p><?php endif ?>
      <?php if (!empty($d['imageUrls'])): ?>
      <p>Picture links:</p><ul><?php foreach ($d['imageUrls'] as $u): ?><li><a href="<?= h($u) ?>" target="_blank" rel="noopener noreferrer nofollow"><?= h($u) ?></a></li><?php endforeach ?></ul>
      <?php endif ?>
    </div>
    <?php elseif (!empty($d['images']) || !empty($d['imageUrls'])): ?>
    <div class="panel">
      <h3>Pictures</h3>
      <?php if (!empty($d['images'])): ?>
      <p class="muted">Download each picture and save it in the repo as shown (the JSON below uses these paths).</p>
      <div class="shots"><?php foreach ($d['images'] as $i => $f): ?>
        <figure><a href="file.php?f=<?= h($f) ?>" target="_blank"><img src="file.php?f=<?= h($f) ?>" alt=""></a>
          <figcaption><code><?= h(ltrim($paths[$i], '/')) ?></code> · <a href="file.php?f=<?= h($f) ?>&amp;download=1">download</a></figcaption></figure>
      <?php endforeach ?></div>
      <?php endif ?>
      <?php if (!empty($d['imageUrls'])): ?>
      <p>Picture links:</p><ul><?php foreach ($d['imageUrls'] as $u): ?><li><a href="<?= h($u) ?>" target="_blank" rel="noopener noreferrer nofollow"><?= h($u) ?></a></li><?php endforeach ?></ul>
      <?php endif ?>
    </div>
    <?php endif ?>

    <?php if ($json): ?>
    <div class="panel">
      <h3><?= $isEdit ? 'Updated entry for games.json' : 'New entry for games.json' ?></h3>
      <p class="muted"><?= $isEdit ? 'Replace the game with id ' . h($gid) . ' in data/games.json with this.' : 'Accepting adds this for you, with the next id from the Google Sheet (' . $nextId . ' here is only a guess from the site). By hand: add it to the "games" list in data/games.json with that id.' ?></p>
      <textarea class="json" readonly rows="18"><?= h(json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea>
    </div>
    <?php endif ?>

    <?php
      // edited first as a draft? (Admin → Games, hidden until accepted here)
      $draft = !$isEdit ? ($d['draft'] ?? null) : null;
      $draftGame = $draft && admin_draft_is_own((int)$sub['id'], 'game', 'game', (string)($draft['game'] ?? '')) ? (all_games()[(string)($draft['game'] ?? '')] ?? null) : null;
      // a correction edited first in the game editor ("Edit before accepting")
      $corrDraft = $isEdit && !empty($d['draft']['json']) ? $d['draft'] : null;
      if ($corrDraft) $draft = $corrDraft;
    ?>
    <div class="panel">
      <?php if ($sub['status'] === 'open'): ?>
      <h3>Decision</h3>
<?php if ($corrDraft): ?>
      <p class="flash">Edited before accepting: on accept, <strong>the changes made in the editor</strong> go into game #<?= h((string)$corrDraft['edit']) ?> (instead of the fields above; changes made to the game since then stay). · <a href="games.php?id=<?= h((string)$corrDraft['edit']) ?>&amp;subdraft=<?= (int)$sub['id'] ?>">edit it further →</a></p>
<?php endif ?>
<?php if ($draftGame): ?>
      <p class="flash">Draft: <strong>game #<?= h((string)$draftGame['id']) ?> <?= h($draftGame['title']) ?></strong> (<?= h(strtolower(GAME_VISIBILITY[game_visibility($draftGame)])) ?>) · <a href="games.php?id=<?= h((string)$draftGame['id']) ?>&amp;sub=<?= (int)$sub['id'] ?>">edit it, upload builds →</a></p>
<?php endif ?>
      <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$sub['id'] ?>">
        <label>Message for the sender (optional, members see it on their account page) <input name="reply" maxlength="500" placeholder="e.g. Thanks, it's on the site now!" value="<?= h((string)($draft['reply'] ?? '')) ?>"></label>
        <?php if ($sub['user_id']): $badgeNow = $draft ? (string)$draft['badge'] : ($isEdit ? 'fact-checker' : ($sub['is_dev'] ? 'game-dev' : 'game-hunter')); ?>
        <div class="row">
          <label>Gold stars <input type="number" name="stars" value="<?= (int)($draft['stars'] ?? 1) ?>" min="0" max="20"></label>
          <label>Badge <select name="badge"><option value="">none</option><?php foreach (BADGES as $bid => $b): ?><option value="<?= h($bid) ?>"<?= $bid === $badgeNow ? ' selected' : '' ?>><?= $b[2] ?> <?= h($b[0]) ?></option><?php endforeach ?></select></label>
        </div>
        <?php else: ?><p class="muted">Sent without an account, so no stars or badges.</p><?php endif ?>
<?php if ($draftGame): ?>
        <label class="check"><input type="checkbox" name="publish" value="1" checked> On accept: put game #<?= h((string)$draftGame['id']) ?> on the site (unticked: it stays hidden)</label>
<?php if (!empty($d['files'])): ?>
        <label class="check"><input type="checkbox" name="files_to_archive" value="1" checked> On accept: put the <?= count($d['files']) ?> game file(s) in the archive (each gets the next build id and becomes a download of #<?= h((string)$draftGame['id']) ?>)</label>
<?php endif ?>
        <label class="check"><input type="checkbox" name="drop_draft" value="1" checked> On reject: delete the draft game #<?= h((string)$draftGame['id']) ?> (its rows in the sheet are marked “Deleted from site”)</label>
        <div class="row"><button name="do" value="sub-accept">✓ Accept</button><button name="do" value="sub-reject" class="danger">✗ Reject</button></div>
<?php else: ?>
        <?php if (!$isEdit && $idProblem !== ''): ?><p class="flash flash--error"><?= h($idProblem) ?></p><?php endif ?>
        <label class="check"><input type="checkbox" name="publish" value="1" checked> Publish it to games.json right away<?= $shotItems !== null && $paths ? ' (and save the pictures in ' . h(dirname(ltrim($paths[0], '/'))) . '/ in this order)' : (!empty($d['images']) ? ' (and put the pictures in s/' . h($gid) . '/)' : '') ?></label>
<?php if (!empty($d['files'])): ?>
        <label class="check"><input type="checkbox" name="files_to_archive" value="1" checked> Put the <?= count($d['files']) ?> game file(s) in the archive (each gets the next build id and becomes a download)</label>
<?php endif ?>
        <div class="row"><button name="do" value="sub-accept">✓ Accept</button><?php if (!$isEdit): ?><button name="do" value="sub-draft" title="Makes it a hidden game in Admin → Games first: edit it, upload builds, then come back here to accept">✎ Edit before publishing</button><?php elseif (!$corrDraft): ?><button name="do" value="sub-draft" title="Opens the game with this correction in the game editor: change what you like and save, then come back here to accept">✎ Edit before accepting</button><?php endif ?><button name="do" value="sub-reject" class="danger">✗ Reject</button></div>
<?php if (!$isEdit): ?>        <p class="muted">“Edit before publishing”: the game is made hidden (with the pictures), so you can change everything and upload builds in the game editor. It gets its id now (also in the sheet). Then accept it here.</p>
<?php elseif (!$corrDraft): ?>        <p class="muted">“Edit before accepting”: the game opens in the editor with this correction in it. What you save there is kept with the submission; the game on the site only changes when you accept here. New pictures of the correction are added on accept.</p>
<?php endif ?>
<?php endif ?>
      </form>
      <?php else: ?>
      <p><?= $sub['status'] === 'accepted' ? '✓ Accepted' : '✗ Rejected' ?> on <?= $when((int)$sub['reviewed_at']) ?><?= $sub['reply'] !== '' ? ': “' . h($sub['reply']) . '”' : '' ?></p>
      <?= $form('sub-reopen', (int)$sub['id'], 'Reopen', 'submission') ?>
      <?php endif ?>
      <?= $form('sub-delete', (int)$sub['id'], 'Delete submission and its pictures', 'submission', true) ?>
    </div>
    <?php endif ?>
  <?php elseif ($view === 'users'):
    $q = trim((string)($_GET['q'] ?? ''));
    $st = $pdo->prepare("SELECT u.*, (SELECT GROUP_CONCAT(badge) FROM user_badges b WHERE b.user_id = u.id) AS badges
                         FROM users u WHERE (? = '' OR u.display_name LIKE ? OR u.email LIKE ?) ORDER BY u.created_at DESC LIMIT 300");
    $like = '%' . $q . '%';
    $st->execute([$q, $like, $like]);
    $rows = $st->fetchAll();
    $total = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(); ?>
    <form class="search" method="get"><input type="hidden" name="view" value="users">
      <input name="q" value="<?= h($q) ?>" placeholder="Search name or email"><button>Search</button>
      <span class="muted"><?= $total ?> account<?= $total === 1 ? '' : 's' ?></span></form>
    <?php if (!$rows): ?><p class="empty">No accounts<?= $q !== '' ? ' match that search' : ' yet' ?>.</p><?php else: ?>
    <table>
      <tr><th>Name</th><th>Email</th><th>Login</th><th>Stars</th><th>Badges</th><th>Joined</th><th></th></tr>
      <?php foreach ($rows as $u): ?>
        <tr>
          <td><strong><?= h($u['display_name']) ?></strong><?= isset(ADMIN_ROLES[$u['role'] ?? '']) ? ' <span class="tag tag--open">' . ADMIN_ROLES[$u['role']] . '</span>' : '' ?><?= user_banned($u) ? ' <span class="tag tag--banned" title="' . h((string)$u['ban_reason']) . '">Banned</span>' : '' ?></td>
          <td><?= h($u['email'] ?? '') ?><?= $u['email'] && $u['email_verified'] ? ' <span class="muted" title="confirmed">✓</span>' : '' ?><?= !user_verified($u) ? ' <span class="tag" title="Can\'t like, review or post until the email is confirmed">not confirmed</span>' : '' ?></td>
          <td class="muted"><?= $u['password_hash'] ? 'email' : 'no password' ?></td>
          <td>★ <?= (int)$u['stars'] ?></td>
          <td><?php foreach (array_filter(explode(',', (string)$u['badges'])) as $b) echo isset(BADGES[$b]) ? '<span title="' . h(BADGES[$b][0]) . '">' . BADGES[$b][2] . '</span> ' : ''; ?></td>
          <td class="muted"><?= date('Y-m-d', (int)$u['created_at']) ?></td>
          <td class="acts"><a class="button" href="?view=user&amp;id=<?= (int)$u['id'] ?>">Manage</a>
            <?= $form('stars', (int)$u['id'], '+1 ★', 'users') ?></td>
        </tr>
      <?php endforeach ?>
    </table>
    <?php endif ?>
  <?php elseif ($view === 'user'):
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $u = $st->fetch();
    if (!$u): ?><p class="empty">That account doesn't exist (anymore). <a href="?view=users">Back to accounts</a></p><?php else:
      $uid = (int)$u['id'];
      $ub = array_column(user_badges($uid), null, 'badge');
      $st = $pdo->prepare('SELECT * FROM star_events WHERE user_id = ? ORDER BY created_at DESC LIMIT 30');
      $st->execute([$uid]);
      $events = $st->fetchAll();
      $st = $pdo->prepare("SELECT kind, COUNT(*) n FROM posts WHERE user_id = ? GROUP BY kind");
      $st->execute([$uid]);
      $byKind = array_column($st->fetchAll(), 'n', 'kind');
      $nReviews = (int)($byKind['review'] ?? 0);
      $nComments = (int)($byKind['comment'] ?? 0);
      $nPosts = $nReviews + $nComments;
      $banned = user_banned($u);
      $st = $pdo->prepare('SELECT * FROM user_bans WHERE user_id = ? ORDER BY created_at DESC LIMIT 20');
      $st->execute([$uid]);
      $bans = $st->fetchAll();
      $canBan = $uid !== (int)($_SESSION['admin_user'] ?? 0) && !isset(ADMIN_ROLES[$u['role'] ?? '']);
      $st = $pdo->prepare('SELECT COUNT(*) FROM bounty_tips WHERE user_id = ?');
      $st->execute([$uid]);
      $nTips = (int)$st->fetchColumn(); ?>
    <p><a href="?view=users">← All accounts</a></p>
    <div class="panel">
      <h2><?php if ($u['avatar_url'] !== ''): ?><img class="admin-avatar" src="<?= h($u['avatar_url']) ?>" alt="" width="40" height="40"> <?php endif ?><?= h($u['display_name']) ?> <span class="muted">★ <?= (int)$u['stars'] ?></span><?= $banned ? ' <span class="tag tag--banned">Banned</span>' : '' ?></h2>
<?php if ($u['avatar_url'] !== ''): ?>
      <div class="inline-act"><?= $form('avatar-remove', $uid, 'Remove profile picture', 'user', true) ?></div>
<?php endif ?>
      <p class="muted">
        <?= h($u['email'] ?? 'no email') ?> ·
        joined <?= date('Y-m-d', (int)$u['created_at']) ?><?= $u['last_login'] ? ' · last login ' . date('Y-m-d', (int)$u['last_login']) : '' ?> ·
        <?= $nReviews ?> review<?= $nReviews === 1 ? '' : 's' ?> · <?= $nComments ?> discussion message<?= $nComments === 1 ? '' : 's' ?> · <?= $nTips ?> bounty tips
      </p>
<?php if ($banned): ?>
      <div class="ban-box">
        <p><strong>Banned <?= (int)$u['ban_until'] === 0 ? 'for good' : 'until ' . h(date('Y-m-d H:i', (int)$u['ban_until'])) ?>.</strong> Reason: <?= h((string)$u['ban_reason']) ?></p>
        <p class="muted">They can't log in; when they try, they see this reason<?= (int)$u['ban_until'] === 0 ? '' : ' and the end date' ?>.</p>
        <?= $form('unban', $uid, 'Lift the ban', 'user') ?>
      </div>
<?php endif ?>
    </div>
    <div class="cols">
      <div class="panel">
        <h3><?= $banned ? 'Change the ban' : 'Ban this account' ?></h3>
<?php if (!$canBan): ?>
        <p class="muted"><?= $uid === (int)($_SESSION['admin_user'] ?? 0) ? 'This is you.' : 'This account has admin panel access. Remove that first to ban it.' ?></p>
<?php else: ?>
        <form method="post" class="stack">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="ban">
          <input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="view" value="user">
          <label>Reason <span class="muted">the user sees this when they try to log in</span>
            <input name="reason" required maxlength="300" placeholder="e.g. Spam in the discussions"></label>
          <label>How long
            <select name="duration" required>
              <option value="1">1 day</option><option value="3">3 days</option><option value="7" selected>1 week</option>
              <option value="30">1 month</option><option value="90">3 months</option><option value="365">1 year</option>
              <option value="forever">For good</option>
            </select></label>
          <label class="check"><input type="checkbox" name="delete_reviews" value="1"> Also delete all their reviews (<?= $nReviews ?>)</label>
          <label class="check"><input type="checkbox" name="delete_comments" value="1"> Also delete all their discussion messages (<?= $nComments ?>)</label>
          <div><button class="danger"><?= $banned ? 'Ban again (replaces the current ban)' : 'Ban account' ?></button></div>
        </form>
<?php endif ?>
<?php if ($bans): ?>
        <h4 class="ban-history__title">Ban history</h4>
        <ul class="log">
<?php foreach ($bans as $b): ?>
          <li><?= h(date('Y-m-d', (int)$b['created_at'])) ?>: <?= (int)$b['until'] === 0 ? 'for good' : 'until ' . h(date('Y-m-d', (int)$b['until'])) ?> · <?= h((string)$b['reason']) ?>
            <span class="muted"><?= $b['by_who'] !== '' ? 'by ' . h((string)$b['by_who']) : '' ?><?= $b['lifted_at'] ? ' · lifted ' . h(date('Y-m-d', (int)$b['lifted_at'])) : '' ?></span></li>
<?php endforeach ?>
        </ul>
<?php endif ?>
      </div>
      <div class="panel">
        <h3>Their reviews &amp; discussion</h3>
<?php if (!$nPosts): ?>
        <p class="muted">This account hasn't posted anything.</p>
<?php else: ?>
        <p class="muted"><a href="?view=posts&amp;user=<?= $uid ?>">See them all</a> (hide or delete one by one), or delete them in one go:</p>
        <form method="post" class="stack">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="user-posts-delete">
          <input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="view" value="user">
          <label class="check"><input type="checkbox" name="delete_reviews" value="1"<?= $nReviews ? '' : ' disabled' ?>> All their reviews (<?= $nReviews ?>)</label>
          <label class="check"><input type="checkbox" name="delete_comments" value="1"<?= $nComments ? '' : ' disabled' ?>> All their discussion messages (<?= $nComments ?>)</label>
          <div><button class="danger" data-confirm="Delete these posts for good?">Delete for good</button></div>
        </form>
<?php endif ?>
      </div>
    </div>
    <div class="cols">
      <div class="panel">
        <h3>Gold stars</h3>
        <form method="post" class="stack">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="stars">
          <input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="view" value="user">
          <label>Amount <input type="number" name="amount" value="1" min="-100" max="100"></label>
          <label>Reason (the user sees this) <input name="reason" maxlength="200" placeholder="e.g. Fixed the download links of Drifter"></label>
          <button>Give stars</button>
        </form>
        <?php if ($events): ?><ul class="log"><?php foreach ($events as $e): ?>
          <li><strong><?= $e['amount'] > 0 ? '+' : '' ?><?= (int)$e['amount'] ?></strong> <?= h($e['reason']) ?> <span class="muted"><?= date('Y-m-d', (int)$e['created_at']) ?></span></li>
        <?php endforeach ?></ul><?php endif ?>
      </div>
      <div class="panel">
        <h3>Badges</h3>
        <form method="post" class="stack">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="badge">
          <input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="view" value="user">
          <label>Badge <select name="badge"><?php foreach (BADGES as $bid => $b): ?><option value="<?= h($bid) ?>"><?= $b[2] ?> <?= h($b[0]) ?><?= isset($ub[$bid]) ? ' (has it)' : '' ?></option><?php endforeach ?></select></label>
          <label>Note (optional, shown instead of the default text) <input name="note" maxlength="200" placeholder="e.g. Found Cloudsdale Courier!"></label>
          <button>Award badge</button>
        </form>
        <ul class="log"><?php foreach ($ub as $bid => $b): ?>
          <li><?= BADGES[$bid][2] ?> <?= h(BADGES[$bid][0]) ?> <span class="muted"><?= date('Y-m-d', (int)$b['awarded_at']) ?></span>
            <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="unbadge">
              <input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="view" value="user"><input type="hidden" name="badge" value="<?= h($bid) ?>"><button class="small">remove</button></form></li>
        <?php endforeach ?></ul>
      </div>
      <div class="panel">
        <h3>Admin panel access</h3>
        <?php if ($uid === (int)($_SESSION['admin_user'] ?? 0)): ?>
          <p class="muted">This is you: you have <?= h(ADMIN_ROLES[$u['role']] ?? 'no') ?> access. Someone else has to change it.</p>
        <?php else: ?>
        <form method="post" class="stack">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="role">
          <input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="view" value="user">
          <label class="check"><input type="radio" name="role" value=""<?= isset(ADMIN_ROLES[$u['role'] ?? '']) ? '' : ' checked' ?>> No access</label>
          <label class="check"><input type="radio" name="role" value="moderator"<?= ($u['role'] ?? '') === 'moderator' ? ' checked' : '' ?>> Moderator: reports, submissions, reviews, games, resources, bounties</label>
          <label class="check"><input type="radio" name="role" value="admin"<?= ($u['role'] ?? '') === 'admin' ? ' checked' : '' ?>> Admin: all of that, plus accounts and giving others access</label>
          <div><button>Save access</button></div>
        </form>
        <?php endif ?>
      </div>
      <div class="panel">
        <h3>Login help</h3>
        <p class="muted">Forgot their password? Make a one-time link and send it to them privately (e.g. a Discord DM).</p>
        <?= $form('reset-link', $uid, 'Make password reset link', 'user') ?>
<?php if (!user_verified($u)): ?>
        <p class="muted" style="margin-top:1rem">Their email address isn't confirmed yet, so they can't like, review or post. Didn't get the email?</p>
        <?= $form('verify-email', $uid, 'Mark email as confirmed', 'user') ?>
<?php endif ?>
        <h3 style="margin-top:1.5rem">Delete account</h3>
        <form method="post" class="stack">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="user-delete">
          <input type="hidden" name="id" value="<?= $uid ?>"><input type="hidden" name="view" value="user">
          <label class="check"><input type="checkbox" name="delete_posts" value="1"> Also delete their reviews and discussion messages</label>
          <label class="check"><input type="checkbox" required> Yes, delete this account for good</label>
          <button class="danger">Delete account</button>
        </form>
      </div>
    </div>
    <?php endif ?>
  <?php elseif ($view === 'report'):
    $st = $pdo->prepare('SELECT r.*, u.display_name AS reporter FROM reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ?');
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $rep = $st->fetch();
    $post = null;
    if ($rep && $rep['post_id']) {
        $st = $pdo->prepare('SELECT p.*, u.display_name AS member FROM posts p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ?');
        $st->execute([(int)$rep['post_id']]);
        $post = $st->fetch() ?: null;
    }
    // other open reports about the same post are answered together with this one
    $all = [];
    if ($rep) {
        $st = $post
            ? $pdo->prepare('SELECT r.*, u.display_name AS reporter FROM reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.resolved = 0 AND r.post_id = ? ORDER BY r.created_at')
            : $pdo->prepare('SELECT r.*, u.display_name AS reporter FROM reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ?');
        $st->execute([$post ? (int)$post['id'] : (int)$rep['id']]);
        $all = $st->fetchAll() ?: [$rep];
    }
    $withAccount = array_unique(array_filter(array_map(fn($r) => (int)($r['user_id'] ?? 0), $all), fn($u) => $u > 0 && (!$post || $u !== (int)($post['user_id'] ?? 0))));
    $what = $post ? ($post['kind'] === 'comment' ? 'discussion message' : 'review') : '';
    ?>
    <p><a href="?view=reports">← All open reports</a></p>
    <?php if (!$rep): ?><p class="empty">This report doesn't exist anymore.</p>
    <?php elseif ((int)$rep['resolved']): ?><p class="empty">This report was already handled. <a href="?view=resolved">See resolved reports</a></p>
    <?php else: ?>
    <div class="cols">
      <div class="panel">
        <h3><?= count($all) > 1 ? count($all) . ' reports' : 'The report' ?> <span class="muted">on <?= $gameLink((string)$rep['game_id']) ?></span></h3>
        <ul class="report-list">
        <?php foreach ($all as $r): ?>
          <li><strong><?= h($r['reason']) ?></strong> <span class="muted">· <?= $when((int)$r['created_at']) ?> · <?= $r['reporter'] !== null ? 'by ' . h((string)$r['reporter']) : 'without an account' ?></span>
            <?= $r['details'] !== '' ? '<br>' . h($r['details']) : '' ?></li>
        <?php endforeach ?>
        </ul>
        <h3>Reported <?= $post ? $what : ($rep['post_id'] ? 'post' : 'page') ?></h3>
        <?php if ($post): ?>
          <p><strong><?= h($post['name']) ?></strong> <span class="muted"><?= $post['member'] !== null ? '(account)' : '(no account, gets no message)' ?><?= (int)$post['hidden'] ? ' · hidden now' . (count($all) >= 3 ? ', by the reports' : '') : '' ?><?= $post['rating'] ? ' · ' . str_repeat('★', (int)$post['rating']) : '' ?></span></p>
          <p class="body report-post"><?= nl2br(h($post['body'])) ?></p>
        <?php elseif ($rep['post_id']): ?><p class="muted">The post was deleted already.</p>
        <?php else: ?><p class="muted">The game page itself, not a review or message.</p><?php endif ?>
      </div>
      <div class="panel">
        <h3>Handle it</h3>
        <form method="post" class="stack report-form">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="handle">
          <input type="hidden" name="id" value="<?= (int)$rep['id'] ?>"><input type="hidden" name="view" value="reports">
          <?php if ($post): ?>
          <fieldset class="report-actions"><legend>What happens to the <?= $what ?></legend>
            <label class="check"><input type="radio" name="action" value="none" checked> No action<?= (int)$post['hidden'] ? ': show it again' : ': it stays' ?></label>
            <label class="check"><input type="radio" name="action" value="hide"> <?= (int)$post['hidden'] ? 'Keep it hidden' : 'Hide it' ?></label>
            <label class="check"><input type="radio" name="action" value="delete"> Delete it for good</label>
          </fieldset>
          <?php else: ?><input type="hidden" name="action" value="none"><?php endif ?>
          <?php if ($withAccount): ?>
          <label>Message to <?= count($withAccount) === 1 ? 'the reporter' : 'the ' . count($withAccount) . ' reporters' ?> <span class="muted">shows up in their notifications</span>
            <textarea name="reporter_note" rows="3" maxlength="500" placeholder="e.g. Thanks! We removed it, it was spam."></textarea></label>
          <?php else: ?><p class="muted">Reported without an account, so the reporter can't get a message.</p><?php endif ?>
          <?php if ($post && (int)($post['user_id'] ?? 0) > 0 && $post['member'] !== null): ?>
          <label class="report-author">Message to <?= h((string)$post['member']) ?>, who wrote it <span class="muted">only sent when you hide or delete it</span>
            <textarea name="author_note" rows="3" maxlength="500" placeholder="e.g. Please keep reviews about the game, see rule #2."></textarea></label>
          <?php endif ?>
          <p class="muted">Leave a message empty for a short standard text.<?= count($all) > 1 ? ' This closes all ' . count($all) . ' reports about this post.' : '' ?></p>
          <div><button class="primary">Done</button></div>
        </form>
      </div>
    </div>
    <?php endif ?>
  <?php elseif ($view === 'posts'):
    // ?user=12: only the posts of one account (from its Manage page)
    $onlyUser = (int)($_GET['user'] ?? 0);
    $st = $pdo->prepare('SELECT p.*, u.display_name AS member FROM posts p LEFT JOIN users u ON u.id = p.user_id'
                        . ($onlyUser ? ' WHERE p.user_id = ?' : '') . ' ORDER BY p.created_at DESC LIMIT ' . ($onlyUser ? 1000 : 200));
    $st->execute($onlyUser ? [$onlyUser] : []);
    $rows = $st->fetchAll();
    $extra = $onlyUser ? ['user' => $onlyUser] : [];
    if ($onlyUser): ?>
    <p><a href="?view=user&amp;id=<?= $onlyUser ?>">← Back to the account</a> · showing only the posts of <strong><?= h((string)($rows[0]['member'] ?? 'this account')) ?></strong> · <a href="?view=posts">show everyone's</a></p>
    <?php endif;
    if (!$rows): ?><p class="empty">No reviews or discussion messages <?= $onlyUser ? 'from this account' : 'yet' ?>.</p><?php else: ?>
    <table>
      <tr><th>When</th><th>Game</th><th>Type</th><th>Name</th><th>Text</th><th></th></tr>
      <?php foreach ($rows as $p): ?>
        <tr class="<?= $p['hidden'] ? 'hidden-row' : '' ?>">
          <td class="muted"><?= $when((int)$p['created_at']) ?></td>
          <td><?= $gameLink((string)$p['game_id']) ?></td>
          <td><?= $p['kind'] === 'comment' ? 'discussion' : 'review' ?><?= $p['edited_at'] ?? null ? ' · edited' : '' ?><?= $p['rating'] ? ' · ' . str_repeat('★', (int)$p['rating']) : '' ?><?= $p['hidden'] ? '<br><span class="muted">hidden</span>' : '' ?></td>
          <td><?= $p['user_id'] && $p['member'] !== null && admin_can_manage_accounts() ? '<a href="?view=user&amp;id=' . (int)$p['user_id'] . '">' . h($p['name']) . '</a>' : h($p['name']) ?></td>
          <td class="body"><?= h($p['body']) ?></td>
          <td class="acts">
            <?= $p['hidden'] ? $form('show', (int)$p['id'], 'Show', $view, false, $extra) : $form('hide', (int)$p['id'], 'Hide', $view, false, $extra) ?>
            <?= $form('delete', (int)$p['id'], 'Delete', $view, true, $extra) ?>
          </td>
        </tr>
      <?php endforeach ?>
    </table>
    <?php endif ?>
  <?php else:
    echo '<p class="subnav"><a href="?view=reports" class="' . ($view === 'reports' ? 'on' : '') . '">Open</a><a href="?view=resolved" class="' . ($view === 'resolved' ? 'on' : '') . '">Resolved</a></p>';
    $st = $pdo->prepare('SELECT r.*, p.body AS post_body, p.name AS post_name, p.kind AS post_kind, p.hidden AS post_hidden
                         FROM reports r LEFT JOIN posts p ON p.id = r.post_id
                         WHERE r.resolved = ? ORDER BY ' . ($view === 'resolved' ? 'COALESCE(r.resolved_at, r.created_at)' : 'r.created_at') . ' DESC LIMIT 200');
    $st->execute([$view === 'resolved' ? 1 : 0]);
    $rows = $st->fetchAll();
    if (!$rows): ?><p class="empty"><?= $view === 'resolved' ? 'Nothing resolved yet.' : 'No open reports. All quiet in Equestria!' ?></p><?php else: ?>
    <table>
      <tr><th>When</th><th>Game</th><th>Reason</th><th>Details</th><th>Reported post</th><?= $view === 'resolved' ? '<th>Outcome</th>' : '' ?><th></th></tr>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="muted"><?= $when((int)$r['created_at']) ?></td>
          <td><?= $gameLink((string)$r['game_id']) ?></td>
          <td><?= h($r['reason']) ?></td>
          <td class="body"><?= h($r['details']) ?></td>
          <td class="body"><?php if ($r['post_id']): ?>
            <?php if ($r['post_body'] === null): ?><span class="muted">(deleted)</span>
            <?php else: ?><strong><?= h($r['post_name']) ?></strong> <span class="muted"><?= $r['post_kind'] === 'comment' ? 'discussion' : 'review' ?><?= $r['post_hidden'] ? ', hidden' : '' ?></span><br><?= h($r['post_body']) ?><?php endif ?>
          <?php else: ?><span class="muted">the game page itself</span><?php endif ?></td>
          <?php if ($view === 'resolved'): ?>
          <td class="body"><?= h(REPORT_ACTIONS[$r['action']] ?? 'Closed') ?><?= $r['resolved_by'] !== '' ? ' <span class="muted">by ' . h($r['resolved_by']) . '</span>' : '' ?>
            <?= $r['reporter_note'] !== '' ? '<br><span class="muted">To reporter:</span> ' . h($r['reporter_note']) : '' ?>
            <?= $r['author_note'] !== '' ? '<br><span class="muted">To writer:</span> ' . h($r['author_note']) : '' ?></td>
          <td class="acts"><?= $form('reopen', (int)$r['id'], 'Reopen', $view) ?></td>
          <?php else: ?>
          <td class="acts"><a class="button primary" href="?view=report&amp;id=<?= (int)$r['id'] ?>">Handle</a></td>
          <?php endif ?>
        </tr>
      <?php endforeach ?>
    </table>
    <?php endif ?>
  <?php endif ?>
  </main>
<?php endif ?>
</body>
</html>
