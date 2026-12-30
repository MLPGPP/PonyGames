<?php
/**
 * Admin: send a notification to members (the bell on the site, and in their
 * daily email summary like the other notifications). For example about their
 * submissions, extra info, or that checking submissions takes longer than usual.
 * Kind 'news' in the notifications table (inc/notify.php, api/notifications.php).
 */

declare(strict_types=1);
require __DIR__ . '/../inc/content.php';
require __DIR__ . '/../inc/admin_ui.php';
require_once __DIR__ . '/../inc/notify.php';
require_once __DIR__ . '/../inc/popups.php';

$csrf = admin_require();
$pdo = db();
const NOTIFY_TO = [
    'one' => 'One member',
    'open' => 'Members with a submission waiting (open)',
    'recent' => 'Members who sent something in the last 30 days',
    'all' => 'Every member',
];
$canAll = admin_can_manage_accounts();
$to = isset(NOTIFY_TO[$_POST['to'] ?? '']) ? (string)$_POST['to'] : 'open';
$who = trim((string)($_POST['who'] ?? $_GET['who'] ?? ''));
$title = trim((string)($_POST['title'] ?? ''));
$body = trim(str_replace("\r\n", "\n", (string)($_POST['body'] ?? '')));
$link = trim((string)($_POST['link'] ?? ''));
$errors = [];
$preview = null;

/** The members it goes to: [id => display name] */
function notify_recipients(PDO $pdo, string $to, string $who): array
{
    $sql = match ($to) {
        'one' => 'SELECT id, display_name FROM users WHERE id = :n OR lower(email) = :w OR lower(display_name) = :w',
        'open' => "SELECT DISTINCT u.id, u.display_name FROM users u JOIN submissions s ON s.user_id = u.id WHERE s.status = 'open'",
        'recent' => 'SELECT DISTINCT u.id, u.display_name FROM users u JOIN submissions s ON s.user_id = u.id WHERE s.created_at > :since',
        default => 'SELECT id, display_name FROM users',
    };
    $sql .= ($to === 'one' ? '' : (str_contains($sql, 'WHERE') ? ' AND' : ' WHERE') . ' (' . ($to === 'all' ? '' : 'u.') . 'ban_until IS NULL OR ' . ($to === 'all' ? '' : 'u.') . 'ban_until > 0 AND ' . ($to === 'all' ? '' : 'u.') . 'ban_until < ' . time() . ')');
    $st = $pdo->prepare($sql);
    $params = [];
    if ($to === 'one') { $params = [':n' => ctype_digit($who) ? (int)$who : -1, ':w' => mb_strtolower($who)]; }
    if ($to === 'recent') $params = [':since' => time() - 30 * 86400];
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['id']] = (string)$r['display_name'];
    return $out;
}

/* ---------- popups ("message of the day"): inc/popups.php, js/popup.js ---------- */
$popupTz = new DateTimeZone('Europe/Amsterdam');
/** "2026-12-24" → the start of that day (or with $end: the end of it), Amsterdam time; '' → 0 */
$popupDay = function (string $v, bool $end) use ($popupTz): int {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return 0;
    return (new DateTimeImmutable($v . ($end ? ' 23:59:59' : ' 00:00:00'), $popupTz))->getTimestamp() + ($end ? 1 : 0);
};
$popupErrors = [];
$popupForm = null; // the popup being made or changed (the form's values)
$doPopup = (string)($_POST['do'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && str_starts_with($doPopup, 'popup-')) {
    $ppdo = popups_db();
    $pid = (int)($_POST['pid'] ?? 0);
    if (!admin_csrf_ok()) {
        $popupErrors[] = 'Your session expired, please try again.';
    } elseif ($doPopup === 'popup-toggle' || $doPopup === 'popup-delete') {
        $row = $ppdo->query('SELECT * FROM popups WHERE id = ' . $pid)->fetch();
        if ($row && $doPopup === 'popup-toggle') {
            $ppdo->prepare('UPDATE popups SET active = ? WHERE id = ?')->execute([$row['active'] ? 0 : 1, $pid]);
            $dropped = $row['active'] ? popup_drop_unused_images() : 0; // turned off: its uploaded picture goes
            $_SESSION['admin_flash'] = 'Popup “' . $row['title'] . '” is ' . ($row['active'] ? 'off' : 'on') . ' now.' . ($dropped ? ' Its uploaded picture was deleted.' : '');
        } elseif ($row) {
            $ppdo->prepare('DELETE FROM popups WHERE id = ?')->execute([$pid]);
            popup_delete_image((string)$row['image']);
            $_SESSION['admin_flash'] = 'Popup “' . $row['title'] . '” deleted.';
        }
        header('Location: notify.php#popups'); exit;
    } elseif ($doPopup === 'popup-save') {
        $old = $pid ? $ppdo->query('SELECT * FROM popups WHERE id = ' . $pid)->fetch() : null;
        $kind = (string)($_POST['p_kind'] ?? 'game');
        $f = [
            'title' => mb_substr(trim((string)($_POST['p_title'] ?? '')), 0, 120),
            'body' => mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST['p_body'] ?? ''))), 0, 600),
            'game_id' => '', 'link' => '',
            'button' => mb_substr(trim((string)($_POST['p_button'] ?? '')), 0, 40),
            'show_how' => isset(POPUP_SHOW[$_POST['p_show'] ?? '']) ? (string)$_POST['p_show'] : 'once',
            'who' => isset(POPUP_WHO[$_POST['p_who'] ?? '']) ? (string)$_POST['p_who'] : 'all',
            'starts_at' => $popupDay((string)($_POST['p_from'] ?? ''), false),
            'ends_at' => $popupDay((string)($_POST['p_until'] ?? ''), true),
            'active' => !empty($_POST['p_active']) ? 1 : 0,
            'image' => $old ? (string)$old['image'] : '',
        ];
        if ($kind === 'game') {
            // "12 — Some game" from the list, or just the id
            $gid = preg_match('/^\s*(\d+)/', (string)($_POST['p_game'] ?? ''), $m) ? $m[1] : '';
            if ($gid === '' || !find_game($gid)) $popupErrors[] = 'Pick the game from the list (or type its id).';
            elseif (!find_public_game($gid)) $popupErrors[] = 'That game is hidden on the site, so the popup can\'t link to it.';
            $f['game_id'] = $gid;
        } elseif ($kind === 'link') {
            $f['link'] = trim((string)($_POST['p_link'] ?? ''));
            if (!preg_match('#^https://\S+$#', $f['link']) && !preg_match('#^/[^/\s]\S*$#', $f['link'])) $popupErrors[] = 'The link has to start with https:// (e.g. a Steam page) or / (a page of this site).';
        }
        if ($kind !== 'game' && mb_strlen($f['title']) < 3) $popupErrors[] = 'Give it a title (at least 3 characters).';
        if ($f['ends_at'] && $f['ends_at'] <= $f['starts_at']) $popupErrors[] = 'The last day is before the first day.';
        $imgUrl = trim((string)($_POST['p_image_url'] ?? ''));
        if ($imgUrl !== '' && !preg_match('#^https://\S+$#', $imgUrl)) $popupErrors[] = 'A picture link has to start with https://.';
        $newImage = null;
        if (!$popupErrors) {
            try {
                if (($_FILES['p_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) $newImage = popup_save_image($_FILES['p_image']);
                elseif ($imgUrl !== '') $newImage = $imgUrl;
                elseif (!empty($_POST['p_image_drop'])) $newImage = '';
            } catch (RuntimeException $e) { $popupErrors[] = $e->getMessage(); }
        }
        if (!$popupErrors) {
            if ($newImage !== null) {
                if ($old && $newImage !== $old['image']) popup_delete_image((string)$old['image']);
                $f['image'] = $newImage;
            }
            $now = time();
            if ($old) {
                $sets = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($f)));
                $ppdo->prepare("UPDATE popups SET $sets, updated_at = :u WHERE id = :id")->execute(array_merge($f, ['u' => $now, 'id' => $pid]));
            } else {
                $cols = array_keys($f);
                $ppdo->prepare('INSERT INTO popups (' . implode(', ', $cols) . ', created_at, updated_at, by_who) VALUES (:' . implode(', :', $cols) . ', :c, :u, :b)')
                    ->execute(array_merge($f, ['c' => $now, 'u' => $now, 'b' => admin_who()]));
            }
            $_SESSION['admin_flash'] = 'Popup saved' . ($f['active'] ? '' : ' (off: switch it on when it may show)') . '. Changing a popup shows it again to visitors who saw it before.';
            header('Location: notify.php#popups'); exit;
        }
        $popupForm = $f + ['id' => $pid, 'kind' => $kind, 'game_text' => (string)($_POST['p_game'] ?? ''), 'image_url' => $imgUrl];
    }
}
if ($popupForm === null && isset($_GET['popup'])) {
    $row = popups_db()->query('SELECT * FROM popups WHERE id = ' . (int)$_GET['popup'])->fetch();
    if ($row) {
        $g = $row['game_id'] !== '' ? find_game((string)$row['game_id']) : null;
        $popupForm = $row + ['kind' => $row['game_id'] !== '' ? 'game' : ($row['link'] !== '' ? 'link' : 'none'),
            'game_text' => $g ? $row['game_id'] . ' — ' . $g['title'] : (string)$row['game_id'], 'image_url' => preg_match('#^https://#', (string)$row['image']) ? $row['image'] : ''];
    }
}
$popupForm ??= ['id' => 0, 'kind' => 'game', 'title' => '', 'body' => '', 'game_text' => '', 'link' => '', 'button' => '', 'show_how' => 'daily', 'who' => 'all',
    'starts_at' => 0, 'ends_at' => 0, 'active' => 1, 'image' => '', 'image_url' => ''];
popup_drop_unused_images(); // off or ended: their uploaded pictures go
$popups = popups_db()->query('SELECT * FROM popups ORDER BY id DESC')->fetchAll();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !str_starts_with($doPopup, 'popup-')) {
    if (!admin_csrf_ok()) {
        $errors[] = 'Your session expired, please try again.';
    } else {
        if ($to === 'all' && !$canAll) $errors[] = 'Only owners and admins who manage accounts can send to every member.';
        if ($to === 'one' && $who === '') $errors[] = 'Type the member\'s name, email or account number.';
        if (mb_strlen($title) < 3 || mb_strlen($title) > 120) $errors[] = 'Give it a title (3 to 120 characters).';
        if ($body === '' || mb_strlen($body) > 1000) $errors[] = 'Write the message (at most 1000 characters).';
        if ($link !== '' && !preg_match('#^/[^\s]*$#', $link) && !preg_match('#^https://[^\s]+$#', $link)) $errors[] = 'The link has to start with / (a page of this site) or https://.';
        if (!$errors) {
            $list = notify_recipients($pdo, $to, $who);
            if (!$list) {
                $errors[] = $to === 'one' ? 'No member found with that name, email or number.' : 'Nobody to send it to.';
            } elseif (($_POST['do'] ?? '') === 'send' && !empty($_POST['sure'])) {
                $n = 0;
                foreach (array_keys($list) as $uid) {
                    notify_linked('news', $uid, '', $title, $body, 0, $link);
                    $n++;
                }
                error_log('admin notify: "' . $title . '" to ' . $n . ' members (' . $to . ') by ' . admin_who());
                $_SESSION['admin_flash'] = 'Sent “' . $title . '” to ' . $n . ' member' . ($n === 1 ? '' : 's') . '. They see it under the bell, and in their daily email summary.';
                header('Location: notify.php'); exit;
            } else {
                $preview = $list;
            }
        }
    }
}

// sent before (the newest first, one line per message)
$sent = $pdo->query("SELECT title, body, link, MIN(created_at) AS at, COUNT(*) AS n, SUM(read_at IS NOT NULL) AS seen
                     FROM notifications WHERE kind = 'news' GROUP BY title, body, link ORDER BY at DESC LIMIT 20")->fetchAll();

admin_head('Notify members');
admin_nav('notify');
?>
<main>
  <h2>Notify members</h2>
<?php if (!empty($_SESSION['admin_flash'])): ?><p class="flash"><?= h($_SESSION['admin_flash']) ?></p><?php unset($_SESSION['admin_flash']); endif ?>
<?php if ($errors): ?><div class="flash flash--error"><?php foreach ($errors as $e): ?><p><?= h($e) ?></p><?php endforeach ?></div><?php endif ?>
  <p class="muted">A message under the bell of members on the site (and in their daily email summary, if they get one). For example extra info, or that checking submissions takes a bit longer than usual. Submissions themselves already tell the sender when they're accepted or rejected.</p>
  <form method="post" class="panel stack">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <fieldset><legend>To</legend>
<?php foreach (NOTIFY_TO as $k => $l): if ($k === 'all' && !$canAll) continue; ?>
      <label class="check"><input type="radio" name="to" value="<?= $k ?>"<?= $to === $k ? ' checked' : '' ?>> <?= h($l) ?></label>
<?php endforeach ?>
      <label>Member (for “one member”) <input name="who" value="<?= h($who) ?>" placeholder="Name, email or account number"></label>
    </fieldset>
    <label>Title <input name="title" maxlength="120" required value="<?= h($title) ?>" placeholder="e.g. Submissions take a bit longer this week"></label>
    <label>Message <textarea name="body" rows="4" maxlength="1000" required placeholder="e.g. We're busy with the new archive, so checking submissions takes a few days longer. Thanks for your patience!"><?= h($body) ?></textarea></label>
    <label>Link <span class="muted">optional: where clicking it goes, e.g. /account#submissions or /news</span><input name="link" value="<?= h($link) ?>" placeholder="/account#submissions"></label>
<?php if ($preview !== null): ?>
    <div class="flash">
      <p><strong>Goes to <?= count($preview) ?> member<?= count($preview) === 1 ? '' : 's' ?>:</strong> <?= h(implode(', ', array_slice($preview, 0, 30))) ?><?= count($preview) > 30 ? ' and ' . (count($preview) - 30) . ' more' : '' ?></p>
      <label class="check"><input type="checkbox" name="sure" value="1" required> Send it to them</label>
      <button class="primary" name="do" value="send">Send</button>
    </div>
<?php endif ?>
    <div class="row"><button name="do" value="preview" formnovalidate>Check who gets it</button></div>
  </form>
<?php if ($sent): ?>
  <h3>Sent before</h3>
  <table class="list">
    <tr><th>When</th><th>Message</th><th>To</th><th>Seen</th></tr>
<?php foreach ($sent as $s): ?>
    <tr><td class="nowrap"><?= h(date('M j, H:i', (int)$s['at'])) ?></td><td><strong><?= h($s['title']) ?></strong><br><span class="muted"><?= h(mb_strimwidth((string)$s['body'], 0, 200, '…')) ?></span></td>
      <td><?= (int)$s['n'] ?></td><td><?= (int)$s['seen'] ?></td></tr>
<?php endforeach ?>
  </table>
<?php endif ?>

  <h2 id="popups">Popup on the site <span class="muted">(message of the day)</span></h2>
  <p class="muted">A window that opens on the site a moment after a page loads, to promote a game (on this site, or elsewhere like Steam or itch.io) or anything else, with a picture. One shows at a time: the newest one that is on, within its days, and for that visitor. Visitors close it with ×, “Maybe later”, Esc or a click next to it.</p>
<?php if ($popupErrors): ?><div class="flash flash--error"><?php foreach ($popupErrors as $e): ?><p><?= h($e) ?></p><?php endforeach ?></div><?php endif ?>
<?php if ($popups): ?>
  <table class="list">
    <tr><th>Popup</th><th>Goes to</th><th>How often</th><th>When</th><th>Seen</th><th>Clicked</th><th></th></tr>
<?php
  $now = time();
  $day = fn(int $t) => (new DateTimeImmutable('@' . $t))->setTimezone($popupTz)->format('M j');
  $live = popup_current(false)['id'] ?? null;
  $liveM = popup_current(true)['id'] ?? null;
  foreach ($popups as $pp):
    $pub = popup_public($pp);
    $state = !$pp['active'] ? 'Off' : ($pp['starts_at'] > $now ? 'Waits until ' . $day((int)$pp['starts_at']) : ($pp['ends_at'] && $pp['ends_at'] <= $now ? 'Ended' : (in_array((int)$pp['id'], [$live, $liveM], true) ? 'Showing now' : 'On (a newer one shows first)')));
    $g = $pp['game_id'] !== '' ? find_game((string)$pp['game_id']) : null;
?>
    <tr>
      <td><strong><?= h($pub['title'] ?? $pp['title']) ?></strong><br><span class="muted"><?= h($state) ?> · <?= h(POPUP_WHO[$pp['who']] ?? $pp['who']) ?></span></td>
      <td><?= $g ? 'Game #' . h((string)$pp['game_id']) . ' ' . h((string)$g['title']) . ($pub === null ? ' <span class="muted">(hidden: not shown)</span>' : '') : ($pp['link'] !== '' ? '<a href="' . h($pp['link']) . '" target="_blank" rel="noopener">' . h(mb_strimwidth($pp['link'], 0, 50, '…')) . '</a>' : '—') ?></td>
      <td><?= h(POPUP_SHOW[$pp['show_how']] ?? $pp['show_how']) ?></td>
      <td class="nowrap"><?= $pp['starts_at'] ? h($day((int)$pp['starts_at'])) : 'now' ?> – <?= $pp['ends_at'] ? h($day((int)$pp['ends_at'] - 1)) : 'until off' ?></td>
      <td><?= (int)$pp['views'] ?></td><td><?= (int)$pp['clicks'] ?><?= $pp['views'] ? ' <span class="muted">(' . round($pp['clicks'] / $pp['views'] * 100) . '%)</span>' : '' ?></td>
      <td class="nowrap">
<?php if ($pub): ?>        <button type="button" class="small" data-popup-preview="<?= h(json_encode($pub, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>">Preview</button><?php endif ?>
        <a class="button small" href="notify.php?popup=<?= (int)$pp['id'] ?>#popup-form">Edit</a>
        <form method="post" class="inline-act"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="pid" value="<?= (int)$pp['id'] ?>"><button class="small" name="do" value="popup-toggle"><?= $pp['active'] ? 'Turn off' : 'Turn on' ?></button><button class="small danger" name="do" value="popup-delete" data-confirm="Delete this popup?">Delete</button></form>
      </td>
    </tr>
<?php endforeach ?>
  </table>
<?php endif ?>
  <form method="post" enctype="multipart/form-data" class="panel stack" id="popup-form" data-popup-form>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="pid" value="<?= (int)$popupForm['id'] ?>">
    <h3><?= $popupForm['id'] ? 'Change popup #' . (int)$popupForm['id'] . ' <a class="small" href="notify.php#popup-form">(or make a new one)</a>' : 'New popup' ?></h3>
    <fieldset><legend>What it promotes</legend>
<?php foreach (['game' => 'A game on this site', 'link' => 'Something elsewhere (Steam, itch.io…) or a page of this site', 'none' => 'Nothing to click: just a message'] as $k => $l): ?>
      <label class="check"><input type="radio" name="p_kind" value="<?= $k ?>"<?= $popupForm['kind'] === $k ? ' checked' : '' ?>> <?= h($l) ?></label>
<?php endforeach ?>
      <label data-popup-for="game">Game <span class="muted">type a name or id and pick it</span><input name="p_game" list="popup-games" value="<?= h($popupForm['game_text']) ?>" placeholder="e.g. 12 — Some game" autocomplete="off"></label>
      <datalist id="popup-games"><?php foreach (all_games() as $gg): if (game_hidden($gg)) continue; ?><option value="<?= h($gg['id'] . ' — ' . $gg['title']) ?>" data-thumb="<?= h((string)($gg['thumbnail'] ?? '')) ?>" data-path="<?= h(game_path($gg)) ?>"><?php endforeach ?></datalist>
      <label data-popup-for="link">Link <span class="muted">https://… or /a-page</span><input name="p_link" value="<?= h($popupForm['link']) ?>" placeholder="https://store.steampowered.com/app/…"></label>
      <label data-popup-for="game link">Button text <span class="muted">optional</span><input name="p_button" maxlength="40" value="<?= h($popupForm['button']) ?>" placeholder="View the game / Wishlist on Steam / Play now"></label>
    </fieldset>
    <label>Title <span class="muted" data-popup-for="game">optional for a game: else its name</span><input name="p_title" maxlength="120" value="<?= h($popupForm['title']) ?>" placeholder="e.g. Out now: Some Game 2!"></label>
    <label>Message <span class="muted">optional</span><textarea name="p_body" rows="3" maxlength="600" placeholder="A few words about it"><?= h($popupForm['body']) ?></textarea></label>
    <fieldset><legend>Picture</legend>
<?php if ($popupForm['image'] !== ''): ?>
      <p><img src="<?= h($popupForm['image']) ?>" alt="" style="max-height:90px;border-radius:6px;vertical-align:middle"> <label class="check"><input type="checkbox" name="p_image_drop" value="1"> no picture of its own anymore</label></p>
<?php endif ?>
      <label>Upload one <span class="muted">JPG, PNG, WebP or GIF, at most 8 MB; wide (16:9) looks best. An uploaded picture is deleted when it's replaced, or when the popup is turned off or ends.</span><input type="file" name="p_image" accept="image/jpeg,image/png,image/webp,image/gif"></label>
      <label>…or a picture link <input name="p_image_url" value="<?= h($popupForm['image_url']) ?>" placeholder="https://…/header.jpg"></label>
      <p class="muted" data-popup-for="game">Nothing here: the game's own picture is used.</p>
    </fieldset>
    <div class="row">
      <label>How often a visitor sees it <select name="p_show"><?php foreach (POPUP_SHOW as $k => $l): ?><option value="<?= $k ?>"<?= $popupForm['show_how'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select></label>
      <label>For <select name="p_who"><?php foreach (POPUP_WHO as $k => $l): ?><option value="<?= $k ?>"<?= $popupForm['who'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select></label>
    </div>
    <div class="row">
      <label>First day <span class="muted">optional</span><input type="date" name="p_from" value="<?= $popupForm['starts_at'] ? h((new DateTimeImmutable('@' . (int)$popupForm['starts_at']))->setTimezone($popupTz)->format('Y-m-d')) : '' ?>"></label>
      <label>Last day <span class="muted">optional</span><input type="date" name="p_until" value="<?= $popupForm['ends_at'] ? h((new DateTimeImmutable('@' . ((int)$popupForm['ends_at'] - 1)))->setTimezone($popupTz)->format('Y-m-d')) : '' ?>"></label>
    </div>
    <label class="check"><input type="checkbox" name="p_active" value="1"<?= $popupForm['active'] ? ' checked' : '' ?>> On (it shows on the site within its days)</label>
    <div class="row"><button type="button" data-popup-preview-form>Preview</button><button class="primary" name="do" value="popup-save">Save popup</button></div>
  </form>
</main>
<link rel="stylesheet" href="/css/popup.css?v=3">
<script src="/js/popup.js?v=3" data-preview-only></script>
<script src="popups-admin.js?v=40"></script>
<script src="admin.js?v=40"></script>
</body></html>
