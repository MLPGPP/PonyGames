<?php
/** Admin: list, add, edit and delete games (writes data/games.json, with backups). */

declare(strict_types=1);
require __DIR__ . '/../inc/screenshots.php';
require __DIR__ . '/../inc/admin_ui.php';

$csrf = admin_require();

/* ---------------------------------------------------------------- download */
if (isset($_GET['download'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="games.json"');
    readfile(content_path('games'));
    exit;
}

/* ---------------------------------------------------------------- save / delete */
$errors = [];
$posted = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!admin_csrf_ok()) {
        $errors[] = 'Your session expired, please try again.';
    } else {
        try {
            if (($_POST['do'] ?? '') === 'bulk-visibility') {
                // several games at once: on the site / archive only / hidden to check
                $v = (string)($_POST['visibility'] ?? '');
                if (!isset(GAME_VISIBILITY[$v])) throw new RuntimeException('Choose what to do with the selected games.');
                $pick = !empty($_POST['all_matching'])
                    ? array_map(fn($g) => (string)$g['id'], admin_games_filtered(all_games(), trim((string)($_POST['q'] ?? '')), (string)($_POST['status'] ?? '')))
                    : array_map('strval', (array)($_POST['ids'] ?? []));
                $pick = array_flip($pick);
                $data = load_content('games');
                $n = 0;
                foreach ($data['games'] as &$g) {
                    if (!isset($pick[(string)$g['id']]) || game_visibility($g) === $v) continue;
                    $g = set_game_visibility($g, $v);
                    $n++;
                }
                unset($g);
                if ($n) save_content('games', $data, $n . ' games: ' . strtolower(GAME_VISIBILITY[$v]));
                $_SESSION['admin_flash'] = $n ? $n . ' games are now: ' . strtolower(GAME_VISIBILITY[$v]) . '.' : 'Nothing changed (no games selected, or they already were).';
                header('Location: games.php' . (($back = http_build_query(array_filter(['q' => $_POST['q'] ?? '', 'status' => $_POST['status'] ?? '']))) ? '?' . $back : '')); exit;
            }
            if (($_POST['do'] ?? '') === 'sheet-import') {
                try {
                    $r = sheet_import_missing();
                    $_SESSION['admin_flash'] = ($r['added'] ? 'Added ' . $r['added'] . ' games from the sheet, hidden for now (see “Hidden, to check” in the filter).' : 'Every game of the sheet is already on the site.')
                        . ($r['linked'] ? ' ' . $r['linked'] . ' games got their screenshots id (picture folder) from the sheet.' : '');
                    if ($r['problems']) $_SESSION['admin_flash'] .= ' Some values could not be used: ' . implode('; ', array_slice($r['problems'], 0, 8)) . (count($r['problems']) > 8 ? '…' : '');
                } catch (Throwable $e) {
                    $_SESSION['admin_flash'] = 'Could not get the games from the sheet: ' . $e->getMessage();
                }
                header('Location: games.php'); exit;
            }
            if (($_POST['do'] ?? '') === 'sheet-discard' && !empty($_POST['sure'])) {
                $n = sheet_queue_count();
                $q0 = sheet_queue_load();
                sheet_queue_save([]);
                sheet_log('to', 'cancel', true, 'Cancelled ' . $n . ' waiting change' . ($n === 1 ? '' : 's') . ' (never sent): ' . sheet_log_summary(['action' => 'changes'] + $q0));
                error_log('sheet queue: ' . $n . ' waiting changes cancelled by ' . admin_who());
                $_SESSION['admin_flash'] = 'Cancelled ' . $n . ' waiting change' . ($n === 1 ? '' : 's') . ' for the Google Sheet. They won\'t be sent.';
                $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
                $path = (string)parse_url($ref, PHP_URL_PATH);
                $qs = (string)parse_url($ref, PHP_URL_QUERY);
                header('Location: ' . (preg_match('#^/admin/[a-z0-9_-]*(\.php)?$#', $path) ? $path . ($qs !== '' ? '?' . $qs : '') : 'games.php')); exit;
            }
            if (($_POST['do'] ?? '') === 'sheet-retry') {
                sheet_retry_queue(true);
                $left = sheet_queue_count();
                $_SESSION['admin_flash'] = $left ? 'The sheet still can\'t be reached: ' . (string)(sheet_queue_load()['last_error'] ?? '') . '. The changes keep waiting.' : 'The waiting changes were sent to the Google Sheet.';
                // back to the admin page it was pressed on
                $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
                $path = (string)parse_url($ref, PHP_URL_PATH);
                $qs = (string)parse_url($ref, PHP_URL_QUERY);
                header('Location: ' . (preg_match('#^/admin/[a-z0-9_-]*(\.php)?$#', $path) ? $path . ($qs !== '' ? '?' . $qs : '') : 'games.php')); exit;
            }
            if (($_POST['do'] ?? '') === 'sheet-sync') {
                $st = sheet_sync_now();
                $_SESSION['admin_flash'] = $st['ok'] ? 'Sent ' . $st['rows'] . ' games to the Google Sheet.' : 'Google Sheet sync failed: ' . $st['error'];
                header('Location: games.php'); exit;
            }
            if (($_POST['do'] ?? '') === 'rollback') {
                $_SESSION['admin_flash'] = rollback_content('games', (int)($_POST['log'] ?? 0)) . '. A backup of the version before the rollback was kept, so you can undo it again.';
                header('Location: games.php'); exit;
            }
            $data = load_content('games');
            $list = &$data['games'];
            $id = (string)($_POST['id'] ?? '');
            $index = null;
            foreach ($list as $i => $g) if ((string)$g['id'] === $id) { $index = $i; break; }
            $do = (string)($_POST['do'] ?? '');

            if ($do === 'delete') {
                if ($index === null) throw new RuntimeException('That game doesn\'t exist anymore.');
                if (empty($_POST['confirm'])) throw new RuntimeException('Tick the box to confirm deleting.');
                $title = $list[$index]['title'];
                array_splice($list, $index, 1);
                save_content('games', $data, "Deleted game #$id $title");
                // (not with the Google Sheet: there the sheet numbers the games)
                $reuse = !empty($_POST['reuse_id']) && !sheet_sync_configured() && (int)$id > max(array_map(fn($g) => (int)$g['id'], $list ?: [['id' => -1]]));
                if ($reuse) release_highest_id('games', $list); // the next new game gets this id again
                $_SESSION['admin_flash'] = "Deleted “{$title}”. A backup of the old games.json was saved." . ($reuse ? " Its id #$id will be given to the next new game." : '');
                header('Location: games.php'); exit;
            }

            $isNew = $index === null;
            if ($isNew) $id = (string)next_game_id($list);
            $old = $isNew ? ['id' => (int)$id] : $list[$index];

            if ($do === 'save-json') {
                $g = json_decode((string)($_POST['json'] ?? ''), true);
                if (!is_array($g)) throw new RuntimeException('That isn\'t valid JSON: ' . json_last_error_msg());
                $g['id'] = $old['id']; // the id can't change here
            } else {
                $g = game_from_post($_POST, $old);
            }
            $posted = $g;

            // the screenshot editor: new order, crops, removed and added pictures
            $shotItems = null;
            $shotOrder = json_decode((string)($_POST['shots_order'] ?? ''), true);
            if ($do === 'save' && is_array($shotOrder)) {
                $current = game_shots($old);
                $files = $_FILES['shot_files'] ?? null;
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $shotItems = [];
                $keptOnly = [];
                foreach ($shotOrder as $it) {
                    if (isset($it['keep']) && in_array($it['keep'], $current, true)) {
                        $shotItems[] = ['keep' => $it['keep']];
                        $keptOnly[] = $it['keep'];
                    } elseif (isset($it['file']) && $files && isset($files['tmp_name'][(int)$it['file']])) {
                        $i = (int)$it['file'];
                        if ($files['error'][$i] !== UPLOAD_ERR_OK) throw new RuntimeException('A picture didn\'t upload (too big?). Try again.');
                        $ext = SHOT_EXTS[$finfo->file($files['tmp_name'][$i])] ?? null;
                        if (!$ext || @getimagesize($files['tmp_name'][$i]) === false) throw new RuntimeException('Pictures have to be JPG, PNG, WebP or GIF.');
                        $shotItems[] = ['file' => $files['tmp_name'][$i], 'ext' => $ext];
                        $keptOnly = null;
                    }
                }
                if (count($shotItems) > 60) throw new RuntimeException('That are a lot of pictures, please keep it under 60.');
                // nothing moved, cropped or added: leave the files alone
                if ($keptOnly !== null && $keptOnly === $current) $shotItems = null;
            } elseif (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                throw new RuntimeException('Too much to upload at once (server limit). Save fewer new pictures at a time.');
            }

            if ($problems = game_problems($g)) {
                $errors = $problems;
            } else {
                $shotBackup = [];
                if ($shotItems !== null) {
                    $g['id'] = $isNew ? (int)$id : $g['id'];
                    [$g['thumbnail'], $g['screenshots'], $sb] = save_game_shots($g, $shotItems, shot_folder_users(all_games()));
                    $shotBackup = [$sb]; // the old pictures go with this save, so a rollback puts them back
                }
                if ($isNew) $list[] = $g; else $list[$index] = $g;
                save_content('games', $data, ($isNew ? 'Added' : 'Edited') . " game #$id " . $g['title'] . ($shotItems !== null ? ' (pictures)' : ''), $shotBackup);
                $_SESSION['admin_flash'] = ($isNew ? 'Added' : 'Saved') . " “{$g['title']}”.";
                $goto = $id;
                if (!empty($_POST['next'])) {
                    $ids = array_map(fn($x) => (string)$x['id'], $list);
                    $pos = array_search((string)$id, $ids, true);
                    if ($pos !== false && isset($ids[$pos + 1])) $goto = $ids[$pos + 1];
                }
                // a draft of a submission: back to the editor with the link to that submission
                $subBack = (int)($_POST['sub'] ?? 0);
                header('Location: games.php?id=' . urlencode($goto) . ($subBack && $goto === $id ? '&sub=' . $subBack : '')); exit;
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
}

/* ---------------------------------------------------------------- page */
$all = all_games();

/** The games list with the search and filter of the list page */
function admin_games_filtered(array $all, string $q, string $status): array
{
    return array_values(array_filter($all, function ($g) use ($q, $status) {
        if (in_array($status, ['site', 'review', 'archive'], true)) { if (game_visibility($g) !== $status) return false; }
        elseif ($status === 'hidden') { if (!game_hidden($g)) return false; }
        elseif ($status !== '' && ($g['status'] ?? '') !== $status && !($status === 'Cancelled' && ($g['status'] ?? '') === 'Abandoned')) return false;
        if ($q === '') return true;
        if (ctype_digit($q) && (string)$g['id'] === $q) return true;
        return mb_stripos(($g['title'] ?? '') . ' ' . implode(' ', (array)($g['author'] ?? [])), $q) !== false;
    }));
}
$editing = null;
$isNew = isset($_GET['new']);
if (isset($_GET['id'])) $editing = $all[(string)$_GET['id']] ?? null;
if ($posted) $editing = $posted;
if ($isNew && !$editing) {
    $editing = ['id' => null, 'title' => '', 'author' => [], 'thumbnail' => '', 'shortDescription' => '', 'fullDescription' => '', 'tags' => [],
        'characters' => [], 'playtime' => 'Unknown', 'status' => 'Released', 'engine' => 'Unknown', 'platforms' => [], 'url' => '',
        'releaseDate' => '', 'dateAdded' => date('Y-m-d'), 'downloads' => null, 'screenshots' => []];
}

admin_head($editing ? ($editing['title'] ?: 'New game') : 'Games');
admin_nav('games');
echo '<main class="wide">';
if (!empty($_SESSION['admin_flash'])) { echo '<p class="flash">' . h($_SESSION['admin_flash']) . '</p>'; unset($_SESSION['admin_flash']); }
if ($errors) { echo '<div class="flash flash--error">'; foreach ($errors as $e) echo '<p>' . h($e) . '</p>'; echo '</div>'; }

if ($editing):
    $g = $editing;
    $ids = array_map('strval', array_keys($all));
    $pos = $isNew ? false : array_search((string)$g['id'], $ids, true);
    $prevId = $pos ? $ids[$pos - 1] : null;
    $nextId = ($pos !== false && isset($ids[$pos + 1])) ? $ids[$pos + 1] : null;
    $tagLabels = known_tags();
    $engines = array_unique(array_merge(SUBMIT_ENGINES, array_filter(array_map(fn($x) => (string)($x['engine'] ?? ''), $all))));
    sort($engines);
    $allPlatforms = array_unique(array_merge(SUBMIT_PLATFORMS, ...array_map(fn($x) => (array)($x['platforms'] ?? []), array_values($all))));
    $extraPlatforms = array_diff((array)$g['platforms'], $allPlatforms);
    $extraChars = array_diff((array)$g['characters'], array_merge(SUBMIT_CHARACTERS, ['Unknown']));
    $downloads = (array)($g['downloads'] ?? []);
    $socialLines = implode("\n", array_map(fn($s) => isset($s['label']) && $s['label'] !== '' ? $s['label'] . ' | ' . $s['url'] : $s['url'], (array)($g['socials'] ?? [])));
?>
  <p><a href="games.php">← All games</a><?php if ($g['id'] !== null && !$isNew && !game_hidden($g)): ?> · <a href="<?= h(game_path($g)) ?>" target="_blank">View on the site ↗</a><?php endif ?></p>
<?php
  // a draft of an open submission ("Edit before publishing" on the submission): say so, with the way back
  $draftOf = null;
  if (!$isNew && $g['id'] !== null) {
      $st = db()->query("SELECT id, data FROM submissions WHERE status = 'open' AND kind = 'game'");
      foreach ($st as $sr) { $sdx = json_decode((string)$sr['data'], true); if ((string)($sdx['draft']['game'] ?? '') === (string)$g['id']) { $draftOf = (int)$sr['id']; break; } }
  }
  if ($draftOf): ?>
  <p class="flash">Draft from <strong>submission #<?= $draftOf ?></strong>: change what you like, upload builds and save. It stays hidden until you accept the submission. <a href="./?view=submission&amp;id=<?= $draftOf ?>">Back to the submission to accept it →</a></p>
<?php endif ?>
  <h2><?= $isNew ? 'New game' : 'Edit game #' . h((string)$g['id']) ?></h2>

  <form method="post" enctype="multipart/form-data" class="editor">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="id" value="<?= $isNew ? '' : h((string)$g['id']) ?>">
    <input type="hidden" name="do" value="save">
<?php if (!empty($draftOf)): ?>    <input type="hidden" name="sub" value="<?= (int)$draftOf ?>">
<?php endif ?>

    <div class="panel">
      <h3>Basics</h3>
      <div class="grid2">
        <label class="span2">Title <input name="title" required value="<?= h($g['title']) ?>"></label>
        <label>Visibility <select name="visibility"><?php foreach (GAME_VISIBILITY as $vk => $vl): ?><option value="<?= h($vk) ?>"<?= game_visibility($g) === $vk ? ' selected' : '' ?>><?= h($vl) ?></option><?php endforeach ?></select></label>
        <p class="muted span2 visibility-note">Games added from the sheet start as “hidden, to check”. “Archive only” keeps a game in games.json and the sheet but never shows it on the site.</p>
        <label>Made by <span class="muted">one per line</span><textarea name="author" rows="2"><?= h(implode("\n", (array)$g['author'])) ?></textarea></label>
        <label>Status <select name="status"><?php foreach (GAME_STATUSES as $s): ?><option<?= ($g['status'] === $s || ($g['status'] === 'Abandoned' && $s === 'Cancelled')) ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach ?></select></label>
        <label>Release date <span class="muted">2014, 2014-05 or 2014-05-21</span><input name="releaseDate" value="<?= h((string)$g['releaseDate']) ?>"></label>
        <label>Date added <input name="dateAdded" value="<?= h((string)$g['dateAdded']) ?>" placeholder="YYYY-MM-DD"></label>
<?php $curEngine = (string)$g['engine'] ?: 'Unknown'; $usedEngines = array_values(array_diff($engines, SUBMIT_ENGINES)); ?>
        <label>Engine <select name="engine" data-other-select>
<?php foreach (SUBMIT_ENGINES as $e): ?>
          <option value="<?= h($e) ?>"<?= $curEngine === $e ? ' selected' : '' ?>><?= h($e === 'UE' ? 'Unreal Engine' : $e) ?></option>
<?php endforeach ?>
<?php if ($usedEngines): ?>
          <optgroup label="Also used by games"><?php foreach ($usedEngines as $e): ?><option value="<?= h($e) ?>"<?= $curEngine === $e ? ' selected' : '' ?>><?= h($e) ?></option><?php endforeach ?></optgroup>
<?php endif ?>
          <option value="other">Something else…</option>
        </select></label>
        <label data-other-field hidden>Which engine? <input name="engine_other" maxlength="40" autocomplete="off"></label>
        <label>Playtime <select name="playtime"><?php foreach (array_unique(array_merge(SUBMIT_PLAYTIMES, [$g['playtime'] ?: 'Unknown'])) as $p): ?><option<?= $g['playtime'] === $p ? ' selected' : '' ?>><?= h($p) ?></option><?php endforeach ?></select></label>
        <label class="span2">Website / author page <input name="url" value="<?= h((string)$g['url']) ?>" placeholder="https://"></label>
      </div>
      <fieldset><legend>Platforms</legend>
        <div class="chips"><?php foreach ($allPlatforms as $pl): ?><label class="chip"><input type="checkbox" name="platforms[]" value="<?= h($pl) ?>"<?= in_array($pl, (array)$g['platforms'], true) ? ' checked' : '' ?>><span><?= h($pl) ?></span></label><?php endforeach ?></div>
        <input type="hidden" name="platforms_extra" value="<?= h(implode("\n", $extraPlatforms)) ?>">
      </fieldset>
      <fieldset><legend>Characters</legend>
        <div class="chips"><?php foreach (SUBMIT_CHARACTERS as $c): ?><label class="chip"><input type="checkbox" name="characters[]" value="<?= h($c) ?>"<?= in_array($c, (array)$g['characters'], true) ? ' checked' : '' ?>><span><?= h($c) ?></span></label><?php endforeach ?></div>
        <label class="inline">Other <input name="characters_extra" value="<?= h(implode(', ', $extraChars)) ?>" placeholder="one per line"></label>
      </fieldset>
    </div>

    <div class="panel">
      <h3>Description</h3>
      <label>Short description <input type="text" name="shortDescription" maxlength="<?= GAME_SHORT_MAX ?>" value="<?= h(game_own_short_description($g)) ?>" placeholder="<?= h(game_short_description((string)$g['fullDescription'])) ?>"></label>
      <p class="muted">One line for the game cards and link previews (up to <?= GAME_SHORT_MAX ?> characters). Empty: the first 50 characters of the description.</p>
      <label>Description <textarea name="fullDescription" rows="6"><?= h((string)$g['fullDescription']) ?></textarea></label>
    </div>

    <div class="panel">
      <h3>Tags</h3>
<?php $hasWarn = fn(string $l) => (bool)array_filter((array)$g['tags'], fn($t) => is_array($t) && mb_strtolower((string)($t['label'] ?? '')) === $l); ?>
      <fieldset><legend>Warnings</legend>
        <input type="hidden" name="warn_form" value="1">
        <div class="chips chips--warn">
          <label class="chip"><input type="checkbox" name="warn_nsfw" value="1"<?= $hasWarn('nsfw') ? ' checked' : '' ?>><span>🔞 NSFW (sexual content)</span></label>
          <label class="chip"><input type="checkbox" name="warn_gore" value="1"<?= $hasWarn('gore') ? ' checked' : '' ?>><span>🩸 Gore</span></label>
        </div>
      </fieldset>
<?php
      // the genres and styles the games use, as chips; any other tag (Black Tags…) in the rows below
      // Black Tags: heads-ups that aren't warnings (Anthro, Human, Gen AI): a black tag, shown early, nothing blurred
      $black = ['Anthro', 'Human', 'Gen AI'];
      foreach (all_games() as $ag) foreach ((array)($ag['tags'] ?? []) as $t) if (is_array($t) && ($t['type'] ?? '') === 'Black Tags' && !in_array($t['label'], $black, true)) $black[] = (string)$t['label'];
      $chipSets = ['Black Tags' => ['Heads-up <span class="muted">(black tags: not ponies, made with AI…)</span>', $black], 'Genre' => ['Genres', $tagLabels['genre']], 'Other' => ['Style', $tagLabels['other']]];
      $onChip = [];
      foreach ((array)$g['tags'] as $t) if (is_array($t) && isset($chipSets[$t['type'] ?? '']) && in_array($t['label'] ?? '', $chipSets[$t['type']][1], true)) $onChip[$t['type'] . '|' . $t['label']] = true;
      foreach ($chipSets as $type => [$legend, $labels]): ?>
      <fieldset><legend><?= $legend ?></legend>
        <div class="chips<?= $type === 'Black Tags' ? ' chips--black' : '' ?>"><?php foreach ($labels as $l): ?><label class="chip"><input type="checkbox" name="tag_chip[<?= $type ?>][]" value="<?= h($l) ?>"<?= isset($onChip[$type . '|' . $l]) ? ' checked' : '' ?>><span><?= h($l) ?></span></label><?php endforeach ?></div>
      </fieldset>
<?php endforeach ?>
      <p class="muted">Other tags <span class="muted">(a new genre, style or heads-up)</span></p>
      <div class="rows" data-rows="tag">
        <?php foreach ((array)$g['tags'] as $t): if (!is_array($t) || in_array(mb_strtolower((string)($t['label'] ?? '')), ['nsfw', 'gore'], true) || isset($onChip[($t['type'] ?? '') . '|' . ($t['label'] ?? '')])) continue; ?>
        <div class="rowline">
          <input name="tag_label[]" list="taglist" value="<?= h($t['label'] ?? '') ?>" placeholder="Tag">
          <select name="tag_type[]"><?php foreach (GAME_TAG_TYPES as $tt): ?><option<?= ($t['type'] ?? '') === $tt ? ' selected' : '' ?>><?= h($tt) ?></option><?php endforeach ?></select>
          <button type="button" class="small" data-remove-row>remove</button>
        </div>
        <?php endforeach ?>
      </div>
      <button type="button" data-add-row="tag">＋ Tag</button>
      <template data-template="tag"><div class="rowline">
        <input name="tag_label[]" list="taglist" placeholder="Tag">
        <select name="tag_type[]"><?php foreach (GAME_TAG_TYPES as $tt): ?><option><?= h($tt) ?></option><?php endforeach ?></select>
        <button type="button" class="small" data-remove-row>remove</button></div></template>
      <datalist id="taglist"><?php foreach (array_merge($tagLabels['genre'], $tagLabels['other'], ['Cash Grab']) as $tl): ?><option value="<?= h($tl) ?>"><?php endforeach ?></datalist>
      <p class="muted">Types: <strong>Genre</strong> (shown first), <strong>Other</strong> (2D, G4…), <strong>warning</strong> (blurs pictures; NSFW and Gore: tick them above), <strong>Black Tags</strong> (a heads-up: a black tag shown early).</p>
    </div>

    <div class="panel">
<?php
      // uploading builds to the archive's file server (inc/filebrowser.php, admin/builds.php)
      require_once __DIR__ . '/../inc/filebrowser.php';
      $builds = fb_enabled() && !$isNew;
      $canRemoveBuilds = admin_can_manage_accounts();
?>
      <h3>Downloads &amp; play links</h3>
      <p class="muted">For a build in the archive, fill in its <strong>build id</strong> (the “archive build id” of the sheet) and leave the link empty: the games.mare.by link and the mirrors are made from it, and the build goes to the sheet. For Flash, a “Play” row with a flash.mare.by link gets the same id.</p>
<?php if ($builds): ?>
      <p class="muted">“Upload build” puts a file on the archive's file server (<?= h(parse_url(env('FILEBROWSER_URL'), PHP_URL_HOST) ?: '') ?>) with the next free build id and its MD5, and fills in the row. Save the game afterwards. In a row that already has a build id, the upload replaces that build's file (same id and folder; the old file is deleted once the new one is complete). For a new version with its own id, add a row with ＋ first. Only “Remove build” retires a build and its id. Big files go up in pieces; keep this page open until it says done.</p>
<?php elseif (!$isNew): ?>
      <p class="muted">Uploading builds isn't set up (FILEBROWSER_URL and FILEBROWSER_TOKEN in .env).</p>
<?php endif ?>
      <div class="rows" data-rows="dl" data-builds-game="<?= h((string)($g['id'] ?? '')) ?>" data-csrf="<?= h($csrf) ?>">
        <?php foreach ($downloads as $d): ?>
        <div class="dlrow">
          <input name="dl_label[]" value="<?= h((string)($d['label'] ?? '')) ?>" placeholder="Label (Windows, Web…)">
          <input name="dl_version[]" value="<?= h((string)($d['version'] ?? '')) ?>" placeholder="Version">
          <input name="dl_build[]" value="<?= h(preg_match('#^https?://(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $bm) ? $bm[1] : '') ?>" placeholder="Build id" inputmode="numeric" pattern="\d*" title="Archive build id (as in the sheet): fills in the games.mare.by link and its mirrors">
          <input name="dl_url[]" value="<?= h((string)($d['url'] ?? '')) ?>" placeholder="https://" class="url">
          <input name="dl_button[]" value="<?= h((string)($d['buttonText'] ?? '')) ?>" placeholder="Button text">
          <select name="dl_type[]"><?php foreach (['' => 'auto', 'download' => 'download', 'web' => 'play (web)', 'source' => 'author site'] as $k => $l): ?><option value="<?= $k ?>"<?= ($d['type'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach ?></select>
          <textarea name="dl_mirrors[]" rows="2" placeholder="Mirrors: label | url, one per line"><?= h(implode("\n", array_map(fn($m) => ($m['label'] ?? '') . ' | ' . ($m['url'] ?? ''), (array)($d['mirrors'] ?? [])))) ?></textarea>
          <button type="button" class="small" data-remove-row>remove</button>
          <div class="dlrow__build">
            <input type="hidden" name="dl_md5[]" value="<?= h((string)($d['md5'] ?? '')) ?>">
            <select name="dl_show[]" title="Hidden: the download stays here and in the archive, but isn't shown on the site"><option value="">On the site</option><option value="hidden"<?= !empty($d['hidden']) ? ' selected' : '' ?>>Hidden</option></select>
<?php if ($builds): ?>
            <button type="button" class="small" data-build-upload>⬆ Upload build</button>
<?php if ($canRemoveBuilds && !empty($bm[1])): ?>
            <button type="button" class="small danger" data-build-remove="<?= h($bm[1]) ?>">Remove build <?= h($bm[1]) ?></button>
<?php endif ?>
<?php endif ?>
            <span class="dlrow__status muted"><?= !empty($d['md5']) ? 'MD5 ' . h((string)$d['md5']) : '' ?></span>
          </div>
        </div>
        <?php endforeach ?>
      </div>
      <button type="button" data-add-row="dl">＋ Download / play link</button>
      <template data-template="dl"><div class="dlrow">
        <input name="dl_label[]" placeholder="Label (Windows, Web…)"><input name="dl_version[]" placeholder="Version">
        <input name="dl_build[]" placeholder="Build id" inputmode="numeric" pattern="\d*" title="Archive build id (as in the sheet): fills in the games.mare.by link and its mirrors">
        <input name="dl_url[]" placeholder="https://" class="url"><input name="dl_button[]" placeholder="Button text">
        <select name="dl_type[]"><option value="">auto</option><option value="download">download</option><option value="web">play (web)</option><option value="source">author site</option></select>
        <textarea name="dl_mirrors[]" rows="2" placeholder="Mirrors: label | url, one per line"></textarea>
        <button type="button" class="small" data-remove-row>remove</button>
        <div class="dlrow__build">
          <input type="hidden" name="dl_md5[]" value="">
          <select name="dl_show[]" title="Hidden: the download stays here and in the archive, but isn't shown on the site"><option value="">On the site</option><option value="hidden">Hidden</option></select>
<?php if ($builds): ?>
          <button type="button" class="small" data-build-upload>⬆ Upload build</button>
<?php endif ?>
          <span class="dlrow__status muted"></span>
        </div></div></template>
<?php $inTrash = array_filter((array)($g['removedBuilds'] ?? []), fn($r) => empty($r['purged'])); // deleted for good: no longer shown (kept in the data, so its id is never given out again) ?>
<?php if ($inTrash): ?>
      <div class="removed-builds">
        <h4>Removed builds <span class="muted">in the trash on the file server</span></h4>
<?php foreach ($inTrash as $r): ?>
        <p>Build <strong><?= h((string)$r['build']) ?></strong> · <?= h(implode(', ', array_filter(array_map(fn($d) => trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? '')), (array)($r['downloads'] ?? []))))) ?>
          <span class="muted">removed <?= h((string)($r['at'] ?? '')) ?> by <?= h((string)($r['by'] ?? '')) ?></span>
<?php if ($builds && $canRemoveBuilds): ?> <button type="button" class="small" data-build-restore="<?= h((string)$r['build']) ?>">Restore</button><?php endif ?></p>
<?php endforeach ?>
      </div>
<?php endif ?>
      <label>Socials / Patreon / devlog <span class="muted">for upcoming games; "label | url", one per line</span>
        <textarea name="socials" rows="2"><?= h($socialLines) ?></textarea></label>
    </div>

    <div class="panel" id="pictures">
      <h3>Pictures &amp; videos</h3>
      <?php
        $tiles = array_map(fn($p) => ['path' => $p, 'managed' => shot_parts($p) !== null], game_shots($g));
        $users = shot_folder_users($all);
        $target = $isNew ? null : shot_target_folder($g, $users);
        $own = null;
        foreach (game_shots($g) as $p) if ($parts = shot_parts($p)) { $own = $parts[0]; break; }
      ?>
      <div id="shot-editor" class="shot-editor" data-tiles="<?= h(json_encode($tiles, JSON_UNESCAPED_SLASHES)) ?>">
        <p class="muted shot-help">Drag the pictures into the best order (or use ← →); the first one is the cover. ★ makes a picture the cover,
          ✂ crops, 🗑 removes. When you save, they're renamed to <code><?= $target !== null ? 's/' . h($target) . '/' : '' ?>0, 1, 2…</code>
          <?php if ($own !== null && $target !== null && $own !== $target): ?><br><strong>s/<?= h($own) ?>/ is shared with another game</strong>, so this game gets its own folder when its pictures change.<?php endif ?></p>
        <ol class="shot-grid" id="shot-grid"></ol>
        <label class="drop-add" id="shot-add">
          <input type="file" accept="image/png,image/jpeg,image/webp,image/gif" multiple>
          <span><strong>＋ Add pictures</strong> or drop them here</span>
        </label>
        <input type="hidden" name="shots_order" id="shots-order">
        <input type="file" name="shot_files[]" id="shots-files" multiple hidden>
      </div>
      <label>Videos <span class="muted">YouTube links or https links to a video file (.mp4, .webm, …), one per line: trailers or gameplay, shown after the pictures</span>
        <textarea name="videos" rows="2" placeholder="https://www.youtube.com/watch?v=…"><?= h(implode("\n", array_filter((array)($g['videos'] ?? []), 'is_string'))) ?></textarea></label>
    </div>

    <div class="savebar">
      <button class="primary"><?= $isNew ? 'Add game' : 'Save changes' ?></button>
      <?php if (!$isNew): ?><button class="primary" name="next" value="1">Save &amp; next game →</button><?php endif ?>
      <a href="games.php">Cancel</a>
      <span class="savebar__nav">
        <?php if ($prevId !== null): ?><a href="games.php?id=<?= h(urlencode($prevId)) ?>">← Previous game</a><?php endif ?>
        <?php if ($nextId !== null): ?><a href="games.php?id=<?= h(urlencode($nextId)) ?>">Next game →</a><?php endif ?>
      </span>
    </div>
  </form>

<?php if (!$isNew): ?>
  <details class="panel">
    <summary><strong>Edit as JSON</strong> <span class="muted">for anything the form doesn't cover</span></summary>
    <form method="post" class="stack">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h((string)$g['id']) ?>"><input type="hidden" name="do" value="save-json">
      <textarea name="json" class="json" rows="24"><?= h(json_encode($g, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></textarea>
      <div><button>Save JSON</button></div>
    </form>
  </details>
  <details class="panel danger-zone">
    <summary><strong>Delete this game</strong></summary>
    <form method="post" class="stack">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h((string)$g['id']) ?>"><input type="hidden" name="do" value="delete">
      <label class="check"><input type="checkbox" name="confirm" value="1" required> Yes, remove “<?= h($g['title']) ?>” from games.json</label>
<?php if (!sheet_sync_configured() && (int)$g['id'] >= max(array_map('intval', array_keys(all_games())))): // only the newest game's id can be given out again (with the sheet: the sheet numbers them) ?>
      <label class="check"><input type="checkbox" name="reuse_id" value="1"> Give its id #<?= (int)$g['id'] ?> to the next new game
        <span class="muted">(only for a test or a mistake: reviews, likes, bookmarks, counts, links and pictures of #<?= (int)$g['id'] ?> would go to that game)</span></label>
<?php endif ?>
      <div><button class="danger">Delete game</button></div>
    </form>
  </details>
<?php endif ?>

<?php else:
    /* ---------------------------------------------------------------- list */
    $q = trim((string)($_GET['q'] ?? ''));
    $status = (string)($_GET['status'] ?? '');
    $rows = admin_games_filtered($all, $q, $status);
    $vcount = array_count_values(array_map('game_visibility', $all));
    usort($rows, fn($a, $b) => strcmp((string)($b['dateAdded'] ?? ''), (string)($a['dateAdded'] ?? '')) ?: ((int)$b['id'] <=> (int)$a['id']));
    $per = 50;
    $pages = max(1, (int)ceil(count($rows) / $per));
    $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
    $shown = array_slice($rows, ($page - 1) * $per, $per);
    $qs = fn(array $extra) => '?' . http_build_query(array_filter(['q' => $q, 'status' => $status] + $extra, fn($v) => $v !== '' && $v !== null));
?>
  <?php render_recent_changes('games', $csrf); ?>
  <div class="toolbar">
    <form method="get" class="search">
      <input name="q" value="<?= h($q) ?>" placeholder="Title, maker or id" autofocus>
      <select name="status"><option value="">All statuses</option><?php foreach (GAME_STATUSES as $s): ?><option<?= $status === $s ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach ?><optgroup label="Visibility"><?php foreach (['site' => 'On the site', 'review' => 'Hidden, to check', 'archive' => 'Archive only'] as $vk => $vl): ?><option value="<?= $vk ?>"<?= $status === $vk ? ' selected' : '' ?>><?= h($vl) ?> (<?= (int)($vcount[$vk] ?? 0) ?>)</option><?php endforeach ?></optgroup></select>
      <button>Search</button>
      <span class="muted"><?= count($rows) ?> of <?= count($all) ?> games</span>
    </form>
    <div class="toolbar__right">
      <a class="button primary" href="games.php?new">＋ New game</a>
      <a class="button" href="games.php?download" title="The current games.json from the server, to put into git">⬇ games.json</a>
    </div>
  </div>
  <p class="muted note-git">Changes here go live right away and are saved on the server (with a backup of the old file).</p>
<?php if (sheet_sync_enabled()): $sheet = sheet_sync_status() ?? []; $push = $sheet['push'] ?? null; $copyTab = sheet_copy_tab(); ?>
  <form method="post" class="sheet-sync">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="sheet-sync">
    <span class="muted">Google Sheet, tab “source”:
<?php if (!$push): ?> no changes sent yet.
<?php elseif ($push['ok']): ?> <span class="sheet-sync__ok">✓</span> last change sent <?= h(date('M j, H:i', (int)$push['at'])) ?>.
<?php else: ?> <span class="sheet-sync__err">✗ <?= h(date('M j, H:i', (int)$push['at'])) ?>: <?= h((string)$push['error']) ?></span>
<?php endif ?>
<?php if ($copyTab !== ''): ?> · copy in tab “<?= h($copyTab) ?>”:
<?php if (!isset($sheet['ok'])): ?> not made yet.
<?php elseif ($sheet['ok']): ?> <span class="sheet-sync__ok">✓</span> <?= h(date('M j, H:i', (int)$sheet['at'])) ?> (<?= (int)$sheet['rows'] ?> games).
<?php else: ?> <span class="sheet-sync__err">✗ <?= h(date('M j, H:i', (int)$sheet['at'])) ?>: <?= h((string)$sheet['error']) ?></span>
<?php endif ?>
<?php endif ?></span>
<?php if ($copyTab !== ''): ?>    <button class="small" title="Rewrites the tab “<?= h($copyTab) ?>” with the whole list">Sync now</button>
<?php endif ?>
  </form>
  <p class="sheet-sync"><span class="muted">Sync with “source” either way, with a preview first (also games only in the sheet, and different descriptions):</span> <a class="button small" href="sheet.php">Compare with the sheet</a></p>
<?php endif ?>
  <form method="post" id="bulk" class="bulk-bar">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="bulk-visibility">
    <input type="hidden" name="q" value="<?= h($q) ?>"><input type="hidden" name="status" value="<?= h($status) ?>">
    <label class="check"><input type="checkbox" data-check-all> All on this page</label>
<?php if (count($rows) > count($shown)): ?>
    <label class="check"><input type="checkbox" name="all_matching" value="1"> All <?= count($rows) ?> in this list (every page)</label>
<?php endif ?>
    <span class="muted">Selected:</span>
    <button class="small" name="visibility" value="site">Put on the site</button>
    <button class="small" name="visibility" value="archive">Archive only</button>
    <button class="small" name="visibility" value="review">Hidden, to check</button>
  </form>
  <table class="list">
    <tr><th></th><th></th><th>#</th><th>Title</th><th>Made by</th><th>Status</th><th>Added</th><th></th></tr>
    <?php foreach ($shown as $g): ?>
    <tr>
      <td class="pick"><input type="checkbox" name="ids[]" value="<?= h((string)$g['id']) ?>" form="bulk" aria-label="Select <?= h($g['title']) ?>"></td>
      <td class="thumb"><?php if (!empty($g['thumbnail'])): ?><img src="<?= h($g['thumbnail']) ?>" alt="" loading="lazy"><?php endif ?></td>
      <td class="muted"><?= h((string)$g['id']) ?></td>
      <td><a href="games.php?id=<?= h(urlencode((string)$g['id'])) ?>"><strong><?= h($g['title']) ?></strong></a><?php if (game_visibility($g) === 'review'): ?> <span class="tag tag--open" title="Not on the site yet: check it, then put it on the site">to check</span><?php elseif (game_visibility($g) === 'archive'): ?> <span class="tag" title="Kept in the archive, never on the site">archive only</span><?php endif ?></td>
      <td><?= h(implode(', ', (array)($g['author'] ?? []))) ?></td>
      <td><?= h(STATUS_LABELS[$g['status']] ?? $g['status']) ?></td>
      <td class="muted"><?= h((string)($g['dateAdded'] ?? '')) ?></td>
      <td class="acts"><a class="button" href="games.php?id=<?= h(urlencode((string)$g['id'])) ?>">Edit</a> <?php if (!game_hidden($g)): ?><a href="<?= h(game_path($g)) ?>" target="_blank" title="View on the site">↗</a><?php endif ?></td>
    </tr>
    <?php endforeach ?>
  </table>
  <?php if ($pages > 1): ?>
  <p class="pager"><?php for ($i = 1; $i <= $pages; $i++): ?><a href="<?= h($qs(['page' => $i])) ?>" class="<?= $i === $page ? 'on' : '' ?>"><?= $i ?></a><?php endfor ?></p>
  <?php endif ?>
<?php endif ?>
</main>
<script src="admin.js?v=31"></script>
<script src="/js/shot-editor.js?v=1"></script>
<script src="screenshots.js?v=3"></script>
</body></html>
