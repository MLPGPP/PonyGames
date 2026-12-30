<?php
/** Admin: list, add, edit and delete games (writes data/games.json, with backups). */

declare(strict_types=1);
require __DIR__ . '/../inc/screenshots.php';
require __DIR__ . '/../inc/admin_ui.php';
require_once __DIR__ . '/../inc/game_ids.php'; // change, swap and merge ids (exceptions)
require_once __DIR__ . '/../inc/correction_drafts.php'; // corrections edited before they're accepted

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
    post_unpack(); // the download rows' fields, packed in one by admin.js (inc/bootstrap.php)
    if (!admin_csrf_ok()) {
        $errors[] = 'Your session expired, please try again.';
    } else {
        try {
            if (($_POST['do'] ?? '') === 'bulk-delete') {
                // several games at once out of games.json (e.g. ones that came from the sheet with a wrong id)
                if (empty($_POST['sure'])) throw new RuntimeException('Tick “I\'m sure” next to “Delete the selected games”.');
                $pick = array_flip(array_map('strval', (array)($_POST['ids'] ?? [])));
                if (!$pick) throw new RuntimeException('Select the games to delete first.');
                $data = load_content('games');
                $gone = [];
                $data['games'] = array_values(array_filter($data['games'], function ($g) use ($pick, &$gone) {
                    if (!isset($pick[(string)$g['id']])) return true;
                    $gone[] = '#' . $g['id'] . ' ' . $g['title'];
                    return false;
                }));
                if (!$gone) throw new RuntimeException('None of the selected games exist anymore.');
                // the sheet stays as it is (not marked "Deleted from site"): only when asked
                if (empty($_POST['mark_sheet'])) $GLOBALS['SKIP_SHEET_SYNC'] = true;
                save_content('games', $data, 'Deleted ' . count($gone) . ' games: ' . implode('; ', array_slice($gone, 0, 40)) . (count($gone) > 40 ? '…' : ''));
                // their likes, reviews, counts…: with the id they'd go to a game that gets that id later (from the sheet)
                if (!empty($_POST['drop_data'])) foreach (array_keys($pick) as $gid) foreach (GAME_ID_TABLES as $t) db()->prepare("DELETE FROM $t WHERE game_id = ?")->execute([(string)$gid]);
                $_SESSION['admin_flash'] = 'Deleted ' . count($gone) . ' games' . (empty($_POST['mark_sheet']) ? ' (the Google Sheet was left as it is)' : ' (marked “Deleted from site” in the sheet)') . '. A backup of games.json was saved: roll back under Recent changes.';
                header('Location: games.php' . (($back = http_build_query(array_filter(['q' => $_POST['q'] ?? '', 'status' => $_POST['status'] ?? '']))) ? '?' . $back : '')); exit;
            }
            if (in_array($_POST['do'] ?? '', ['id-change', 'id-swap', 'merge'], true)) {
                // ids by hand: only for exceptions (inc/game_ids.php)
                if (empty($_POST['sure'])) throw new RuntimeException('Tick “I\'m sure” first.');
                $do = (string)$_POST['do'];
                $data = load_content('games');
                $idx = [];
                foreach ($data['games'] as $i => $gg) $idx[(string)$gg['id']] = $i;
                $a = (string)($_POST['id'] ?? '');
                $b = trim(ltrim((string)($_POST['other'] ?? ''), '#'));
                if (!isset($idx[$a])) throw new RuntimeException('That game doesn\'t exist anymore.');
                if (!preg_match('/^\d+$/', $b) || $b === $a) throw new RuntimeException('Give another game id (a number).');
                // change / swap: the sheet isn't changed (its ids come from the order of the names, they
                // can't be set); these make the site match the sheet. A merge does go to the sheet (below).
                if ($do !== 'merge') $GLOBALS['SKIP_SHEET_SYNC'] = true;
                // what the sheet has under an id (to say if the site matches it now)
                $sheetSays = function (array $pairs): string {
                    if (!sheet_sync_enabled()) return '';
                    try {
                        require_once __DIR__ . '/../inc/sheet_compare.php';
                        $ex = sheet_export_cached();
                    } catch (Throwable $e) {
                        return ' (Could not check the sheet: ' . $e->getMessage() . '.)';
                    }
                    $out = [];
                    foreach ($pairs as [$sid, $game]) {
                        $rows = $ex['games'][(string)$sid] ?? null;
                        $name = $rows ? src_val(sheet_merged_row($rows), 'title') : '';
                        if (!$rows) $out[] = '#' . $sid . ' is not in the sheet';
                        elseif (src_same_name($game, $name)) $out[] = '#' . $sid . ' is “' . $name . '” in the sheet too ✓';
                        else $out[] = '#' . $sid . ' is “' . $name . '” in the sheet, not “' . $game['title'] . '” ✗';
                    }
                    return ' Sheet check: ' . implode('; ', $out) . '.';
                };
                $ga = $data['games'][$idx[$a]];
                if ($do === 'id-change') {
                    if (isset($idx[$b])) throw new RuntimeException('#' . $b . ' is in use by “' . $data['games'][$idx[$b]]['title'] . '”. Swap or merge instead.');
                    $data['games'][$idx[$a]]['id'] = (int)$b;
                    save_content('games', $data, 'Changed the id of “' . $ga['title'] . '” from #' . $a . ' to #' . $b);
                    game_ids_db_move($a, $b);
                    game_id_move_note($a, $b);
                    $_SESSION['admin_flash'] = '“' . $ga['title'] . '” is now #' . $b . ' (was #' . $a . '). Its likes, reviews, counts and bookmarks went along; /game/' . $a . ' sends visitors on.'
                        . $sheetSays([[$b, $ga]]);
                    header('Location: games.php?id=' . $b); exit;
                }
                if (!isset($idx[$b])) throw new RuntimeException('There is no game #' . $b . '.');
                $gb = $data['games'][$idx[$b]];
                if ($do === 'id-swap') {
                    $data['games'][$idx[$a]]['id'] = (int)$b;
                    $data['games'][$idx[$b]]['id'] = (int)$a;
                    save_content('games', $data, 'Swapped ids: “' . $ga['title'] . '” #' . $a . ' ↔ “' . $gb['title'] . '” #' . $b);
                    game_ids_db_swap($a, $b);
                    game_id_move_note($a, null);
                    game_id_move_note($b, null);
                    $_SESSION['admin_flash'] = 'Swapped: “' . $ga['title'] . '” is now #' . $b . ', “' . $gb['title'] . '” is now #' . $a . '. Their likes, reviews and counts went along.'
                        . $sheetSays([[$b, $ga], [$a, $gb]]);
                    header('Location: games.php?id=' . $b); exit;
                }
                // merge: one game, with the id chosen and per field the info chosen
                $keepId = (string)($_POST['keep'] ?? $a) === $b ? $b : $a;
                $goneId = $keepId === $a ? $b : $a;
                $keepG = $keepId === $a ? $ga : $gb;
                $goneG = $keepId === $a ? $gb : $ga;
                // the choice is per game (a / b): turn it into keep / other
                $how = [];
                foreach ((array)($_POST['how'] ?? []) as $k => $v) $how[$k] = $v === 'both' ? 'both' : (((string)$v === $keepId) ? 'keep' : 'other');
                $merged = game_merge($keepG, $goneG, $how);
                $data['games'][$idx[$keepId]] = $merged;
                array_splice($data['games'], $idx[$goneId], 1);
                save_content('games', $data, 'Merged “' . $goneG['title'] . '” #' . $goneId . ' into “' . $merged['title'] . '” #' . $keepId);
                // the sheet (with the save above: the kept game's new builds get rows below it, the other game's rows
                // are marked "Deleted from site"): the builds that moved leave the other game's rows (one row stays,
                // so the ids below don't move)
                $moved = array_keys(array_intersect_key(src_builds($goneG), src_builds($merged)));
                if (sheet_sync_enabled()) {
                    // the versions that went to the kept game leave the other game's rows (archive builds and links)
                    $movedLinks = array_values(array_intersect_key(src_links($goneG), src_links($merged)));
                    $rm = array_merge(array_map(fn($bid) => ['build' => (string)$bid, 'remove' => true], $moved),
                        array_map(fn($l) => ['build' => '', 'link' => $l['link'], 'old_version' => $l['version'], 'remove' => true], $movedLinks));
                    sheet_push_queue([
                        'changes' => $rm ? [['id' => $goneId, 'title' => src_sheet_name($goneG), 'set' => ['_builds' => ['mode' => 'builds', 'builds' => $rm]]]] : [],
                        // its rows get "[Merged into #<kept id> on the site, date]" in "additional information"
                        'deletes' => [['id' => $goneId, 'title' => src_sheet_name($goneG), 'merged_into' => $keepId]],
                    ]);
                }
                game_ids_db_move($goneId, $keepId);
                game_id_move_note($goneId, $keepId);
                $_SESSION['admin_flash'] = 'Merged #' . $goneId . ' into #' . $keepId . ' “' . $merged['title'] . '”. Likes, reviews, counts and bookmarks of #' . $goneId . ' were added to it; /game/' . $goneId . ' sends visitors on.'
                    . (sheet_sync_enabled() ? ' In the sheet: the builds go to #' . $keepId . ', and the rows of #' . $goneId . ' are marked “Deleted from site” (only where the name there is “' . $goneG['title'] . '”: see Admin → Log).' : '');
                header('Location: games.php?id=' . $keepId); exit;
            }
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
            if (!empty($_POST['subdraft'])) {
                // a correction being edited before it's accepted: saved with the submission, not in games.json
                $cd = admin_correction_draft((int)$_POST['subdraft']);
                if (!$cd || (string)$cd['sd']['draft']['edit'] !== (string)($_POST['id'] ?? '')) throw new RuntimeException('This correction can\'t be edited anymore (it was accepted or rejected?).');
                $old = $cd['sd']['draft']['json'];
                $g = game_from_post($_POST, $old);
                $g['id'] = $old['id'];
                $posted = $g;
                if ($problems = game_problems($g)) throw new RuntimeException(implode(' ', $problems));
                $cd['sd']['draft']['json'] = $g;
                // the correction's pictures, as changed in the picture editor
                $shotOrder = json_decode((string)($_POST['shots_order'] ?? ''), true);
                if (is_array($shotOrder)) {
                    $live = all_games()[(string)$g['id']] ?? $old;
                    $cd['sd']['shots'] = admin_correction_shots($live, $cd['sd'], $shotOrder, $_FILES['shot_files'] ?? null);
                    unset($cd['sd']['images']);
                }
                $cd['sd'] = admin_subfile_details($cd['sd'], $_POST);
                db()->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode($cd['sd'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$_POST['subdraft']]);
                $_SESSION['admin_flash'] = 'Saved with submission #' . (int)$_POST['subdraft'] . '. The game on the site changes when you accept the correction.';
                header('Location: games.php?id=' . urlencode((string)$g['id']) . '&subdraft=' . (int)$_POST['subdraft']); exit;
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
                if ($subBack && !empty($_POST['subfile'])) {
                    $sst = db()->prepare("SELECT data FROM submissions WHERE id = ? AND status = 'open'");
                    $sst->execute([$subBack]);
                    if ($sdS = json_decode((string)$sst->fetchColumn(), true)) {
                        db()->prepare('UPDATE submissions SET data = ? WHERE id = ?')->execute([json_encode(admin_subfile_details($sdS, $_POST), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $subBack]);
                    }
                }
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
// a correction being edited before it's accepted (Admin → a submission → "Edit before accepting")
$corrDraft = (int)($_POST['subdraft'] ?? $_GET['subdraft'] ?? 0);
$corrInfo = $corrDraft ? admin_correction_draft($corrDraft) : null;
if ($corrDraft && (!$corrInfo || (string)$corrInfo['sd']['draft']['edit'] !== (string)($_GET['id'] ?? $_POST['id'] ?? ''))) {
    $errors[] = 'Submission #' . $corrDraft . ' has no correction to edit anymore (it was accepted or rejected?). This is the game as it is on the site.';
    $corrDraft = 0;
    $corrInfo = null;
}
if ($corrInfo) $editing = $corrInfo['sd']['draft']['json'];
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
  $draftFiles = [];
  if (!$isNew && $g['id'] !== null) {
      // the one it was opened from (&sub=…) first, else the newest (an older one can name a deleted draft's id)
      // only the newest submission (open or done) that names this game counts: older ones had a draft that was deleted
      $newest = 0;
      foreach (db()->query("SELECT id, data FROM submissions WHERE kind = 'game' ORDER BY id DESC") as $sr) {
          if ((string)(json_decode((string)$sr['data'], true)['draft']['game'] ?? '') === (string)$g['id']) { $newest = (int)$sr['id']; break; }
      }
      $st = db()->query("SELECT id, data FROM submissions WHERE status = 'open' AND kind = 'game' AND id = " . $newest);
      foreach ($st as $sr) { $sdx = json_decode((string)$sr['data'], true); if ((string)($sdx['draft']['game'] ?? '') === (string)$g['id']) { $draftOf = (int)$sr['id']; $draftFiles = (array)($sdx['files'] ?? []); break; } }
  }
  if (!empty($corrDraft)) { $draftOf = $corrDraft; $draftFiles = (array)($corrInfo['sd']['files'] ?? []); }
  if (!empty($corrDraft)): ?>
  <p class="flash">Correction from <strong>submission #<?= (int)$corrDraft ?></strong>, not on the site yet: change what you like and save. Saving keeps it with the submission; game #<?= h((string)$g['id']) ?> on the site changes when you accept the correction. Its pictures and the game files sent with it can be changed here too; builds can't be uploaded. <a href="./?view=submission&amp;id=<?= (int)$corrDraft ?>">Back to the submission to accept it →</a></p>
<?php elseif ($draftOf): ?>
  <p class="flash">Draft from <strong>submission #<?= $draftOf ?></strong>: change what you like, upload builds and save. It stays hidden until you accept the submission. <a href="./?view=submission&amp;id=<?= $draftOf ?>">Back to the submission to accept it →</a></p>
<?php foreach ($draftFiles as $f): // the delete buttons of the waiting files (below, in the downloads) belong to these forms ?>
  <form method="post" action="./" id="subfile-<?= h((string)$f['token']) ?>" hidden><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= $draftOf ?>"><input type="hidden" name="token" value="<?= h((string)$f['token']) ?>"><input type="hidden" name="back" value="games.php?id=<?= h(rawurlencode((string)$g['id'])) ?><?= !empty($corrDraft) ? '&amp;subdraft=' . (int)$corrDraft : '' ?>"><input type="hidden" name="do" value="sub-file-delete"></form>
<?php endforeach ?>
<?php endif ?>
  <h2><?= $isNew ? 'New game' : (!empty($corrDraft) ? 'Correction of game #' . h((string)$g['id']) . ' (submission #' . (int)$corrDraft . ')' : 'Edit game #' . h((string)$g['id'])) ?></h2>
<?php if (!$isNew && empty($corrDraft) && function_exists('sheet_sync_enabled') && sheet_sync_enabled()): ?>
  <p class="sheet-compare-link"><a class="button small" href="sheet.php?compare=rows&amp;q=<?= h(urlencode((string)$g['id'])) ?>&amp;empty=1&amp;fresh=1" data-busy="Getting the sheet…">⇄ Compare with the sheet</a>
    <span class="muted">Every cell of this game's rows in “source” next to what the site has: per difference, take the sheet's value on the site (→), put the site's in the sheet (←), or type your own. Save your changes here first.</span></p>
<?php endif ?>
<?php if ($isNew && sheet_sync_enabled()): ?>
  <p class="flash">Is the game already in the Google Sheet? Then <a href="sheet.php?compare=missing">add it from the sheet</a> (games only in the sheet, the newest on top): it keeps the sheet's id and info. Here below, a new game gets the next new id and goes to the bottom of the sheet.</p>
<?php endif ?>

  <form method="post" enctype="multipart/form-data" class="editor" data-pack>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="id" value="<?= $isNew ? '' : h((string)$g['id']) ?>">
    <input type="hidden" name="do" value="save">
<?php if (!empty($corrDraft)): ?>    <input type="hidden" name="subdraft" value="<?= (int)$corrDraft ?>">
<?php elseif (!empty($draftOf)): ?>    <input type="hidden" name="sub" value="<?= (int)$draftOf ?>">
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
      $builds = fb_enabled() && empty($corrDraft); // not in a correction that isn't accepted yet (a new game: its builds go up before it's saved)
      $canRemoveBuilds = admin_can_manage_accounts();
?>
      <h3>Downloads &amp; play links<?php if (!$isNew && empty($corrDraft) && sheet_sync_enabled()): ?> <a class="button small" href="sheet.php?compare=versions&amp;game=<?= h((string)$g['id']) ?>" data-busy="Getting the sheet…">＋ Add versions from the sheet</a> <a class="button small" href="sheet.php?compare=versions-sheet&amp;game=<?= h((string)$g['id']) ?>" data-busy="Getting the sheet…">⇢ Send missing versions to the sheet</a><?php endif ?></h3>
      <p class="muted">For a build in the archive, fill in its <strong>build id</strong> (the “archive build id” of the sheet) and leave the link empty: the games.mare.by link and the mirrors are made from it, and the build goes to the sheet. For Flash, a “Play” row with a flash.mare.by link gets the same id.</p>
<?php if ($builds): ?>
      <p class="muted">“Upload build” puts a file on the archive's file server (<?= h(parse_url(env('FILEBROWSER_URL'), PHP_URL_HOST) ?: '') ?>) with the next free build id and its MD5, and fills in the row. Save the game afterwards. In a row that already has a build id, the upload replaces that build's file (same id and folder; the old file is deleted once the new one is complete). For a new version with its own id, add a row with ＋ first. Only “Remove build” retires a build and its id. Big files go up in pieces; keep this page open until it says done.</p>
<?php elseif (!$isNew): ?>
      <p class="muted">Uploading builds isn't set up (FILEBROWSER_URL and FILEBROWSER_TOKEN in .env).</p>
<?php endif ?>
<?php if (!empty($draftOf) && $draftFiles): ?>
      <div class="draft-files">
        <h4>Game files sent with submission #<?= (int)$draftOf ?> <span class="muted">(waiting, not in the archive yet)</span></h4>
        <p class="muted">These get their build ids, and become downloads of this game, when you accept the submission (with “put the game files in the archive” ticked). Download one to check it, change its platform or version (saved with the game), or delete it if it shouldn't go in.</p>
        <table class="list">
          <tr><th>File</th><th>Size</th><th>Platform</th><th>Version</th><th>MD5</th><th></th></tr>
<?php foreach ($draftFiles as $f): ?>
          <tr><td><a href="sub-file.php?sub=<?= (int)$draftOf ?>&amp;token=<?= h((string)$f['token']) ?>" title="Download it to check it"><?= h((string)$f['name']) ?></a></td>
            <td class="nowrap"><?= h(number_format((int)($f['size'] ?? 0) / 1048576, 1)) ?> MB</td>
            <td><input name="subfile[<?= h((string)$f['token']) ?>][label]" value="<?= h((string)($f['label'] ?? '')) ?>" list="dl-platforms" placeholder="Platform" size="12"></td>
            <td><input name="subfile[<?= h((string)$f['token']) ?>][version]" value="<?= h((string)($f['version'] ?? '')) ?>" placeholder="Version" size="8"></td><td><code><?= h((string)($f['md5'] ?? '')) ?></code></td>
            <td class="nowrap"><a class="button small" href="sub-file.php?sub=<?= (int)$draftOf ?>&amp;token=<?= h((string)$f['token']) ?>">Download</a>
              <button type="submit" class="small danger" form="subfile-<?= h((string)$f['token']) ?>" data-confirm="Delete <?= h((string)$f['name']) ?> from the waiting folder? (Save your changes to this game first.)">Delete</button></td></tr>
<?php endforeach ?>
        </table>
      </div>
<?php endif ?>
      <datalist id="dl-platforms"><?php foreach (GAME_DOWNLOAD_LABELS as $pl): ?><option value="<?= h($pl) ?>"><?php endforeach ?></datalist>
      <?= version_sheet_datalists($all) ?>
      <label class="inline">Order of the versions on the site <select name="versionOrder" title="Per platform, the version list on the game page. A version marked ★ Recommended always comes first."><?php foreach (VERSION_ORDERS as $k => $l): ?><option value="<?= h($k) ?>"<?= (string)($g['versionOrder'] ?? '') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select></label>
      <p class="muted">Per platform; drag a row by ⠿ to change the order (used by “As ordered in the editor”).</p>
<?php $gameHints = version_game_hints((array)($g ?? [])); // empty version boxes use the game's info ?>
      <p class="muted">A box of a version left empty gets the game's info from above when you save (shown as “From the game: …”). The other way round too: what the game is missing it gets from its versions, and every platform and tag of its downloads is added to the game's platforms and tags.</p>
      <div class="rows" data-rows="dl" data-group-rows=".dlrow" data-group-label="dl_label[]" data-group-empty="No platform yet" data-builds-game="<?= $isNew ? 'new' : h((string)($g['id'] ?? '')) ?>" data-csrf="<?= h($csrf) ?>">
        <?php foreach ($downloads as $d): ?>
        <div class="dlrow">
          <input name="dl_label[]" value="<?= h((string)($d['label'] ?? '')) ?>" placeholder="Platform (pick or type)" list="dl-platforms" title="The platform: pick one from the list (these go to the sheet as they are), or type your own">
          <input name="dl_version[]" value="<?= h((string)($d['version'] ?? '')) ?>" placeholder="Version">
          <input name="dl_build[]" value="<?= h(preg_match('#^https?://(?:games\.mare\.by/|flash\.mare\.by/g\?id=)(\d+)$#', (string)($d['url'] ?? ''), $bm) ? $bm[1] : '') ?>" placeholder="Build id" inputmode="numeric" pattern="\d*" title="Archive build id (as in the sheet): fills in the games.mare.by link and its mirrors">
          <input name="dl_url[]" value="<?= h((string)($d['url'] ?? '')) ?>" placeholder="https://" class="url">
          <input name="dl_button[]" value="<?= h((string)($d['buttonText'] ?? '')) ?>" placeholder="Button text">
          <select name="dl_type[]"><?php foreach (['' => 'auto', 'download' => 'download', 'web' => 'play (web)', 'source' => 'author site'] as $k => $l): ?><option value="<?= $k ?>"<?= ($d['type'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach ?></select>
          <textarea name="dl_mirrors[]" rows="2" placeholder="Mirrors: label | url, one per line"><?= h(implode("\n", array_map(fn($m) => ($m['label'] ?? '') . ' | ' . ($m['url'] ?? ''), (array)($d['mirrors'] ?? [])))) ?></textarea>
          <button type="button" class="small" data-remove-row>remove</button>
          <div class="dlrow__meta">
            <select name="dl_status[]" title="Status of this version (the sheet's &quot;status&quot;)"><option value="">Status…</option><?php foreach (VERSION_STATUSES as $k => $l): ?><option value="<?= h($k) ?>"<?= ($d['status'] ?? '') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select>
            <input name="dl_released[]" value="<?= h((string)($d['released'] ?? '')) ?>" placeholder="<?= h(isset($gameHints['released']) ? 'From the game: ' . $gameHints['released'] : 'Release date') ?>" pattern="\d{4}(-\d{2}(-\d{2})?)?" title="Release date of this version: 2019, 2019-05 or 2019-05-01">
            <select name="dl_age[]" title="Age restriction of this version"><option value="">Age…</option><?php foreach (array_unique(array_merge(VERSION_AGES, array_filter([(string)($d['age'] ?? '')]))) as $a): ?><option<?= ($d['age'] ?? '') === $a ? ' selected' : '' ?>><?= h($a) ?></option><?php endforeach ?></select>
            <select name="dl_arch[]" title="32-bit or 64-bit build (shown beside the download)"><option value="">Bits…</option><?php foreach (DOWNLOAD_ARCHES as $k => $l): ?><option value="<?= $k ?>"<?= (string)($d['arch'] ?? '') === (string)$k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select>
            <input name="dl_author[]" value="<?= h(implode(', ', (array)($d['author'] ?? []))) ?>" placeholder="<?= h(isset($gameHints['author']) ? 'From the game: ' . mb_strimwidth($gameHints['author'], 0, 50, '…') : 'Creator(s) / publisher, comma between') ?>" class="url" title="Who made this version (the sheet's &quot;creator(s) \ publisher&quot;)">
          </div>
          <details class="dlrow__more"><summary>All sheet info of this version <span class="muted">(<?= count((array)($d['sheet'] ?? [])) ?> filled)</span></summary>
            <div class="dlrow__more-fields"><?= version_sheet_inputs(['shotsId' => version_game_folder((array)($g ?? []))] + (array)($d['sheet'] ?? []), 'dl_sx', 'admin', $gameHints) ?></div></details>
          <div class="dlrow__build">
            <input type="hidden" name="dl_md5[]" value="<?= h((string)($d['md5'] ?? '')) ?>">
            <select name="dl_show[]" title="Hidden: the download stays here and in the archive, but isn't shown on the site"><option value="">On the site</option><option value="hidden"<?= !empty($d['hidden']) ? ' selected' : '' ?>>Hidden</option></select>
            <select name="dl_rec[]" title="Recommended: this version is listed first for its platform and preselected, marked “recommended”. One per platform: marking another one takes it off this one."><option value="">—</option><option value="1"<?= !empty($d['recommended']) ? ' selected' : '' ?>>★ Recommended</option></select>
            <button type="button" class="small" data-move-row="-1" title="Move up (for “As ordered in the editor”)">↑</button><button type="button" class="small" data-move-row="1" title="Move down">↓</button>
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
        <input name="dl_label[]" placeholder="Platform (pick or type)" list="dl-platforms" title="The platform: pick one from the list (these go to the sheet as they are), or type your own"><input name="dl_version[]" placeholder="Version">
        <input name="dl_build[]" placeholder="Build id" inputmode="numeric" pattern="\d*" title="Archive build id (as in the sheet): fills in the games.mare.by link and its mirrors">
        <input name="dl_url[]" placeholder="https://" class="url"><input name="dl_button[]" placeholder="Button text">
        <select name="dl_type[]"><option value="">auto</option><option value="download">download</option><option value="web">play (web)</option><option value="source">author site</option></select>
        <textarea name="dl_mirrors[]" rows="2" placeholder="Mirrors: label | url, one per line"></textarea>
        <button type="button" class="small" data-remove-row>remove</button>
        <div class="dlrow__meta">
          <select name="dl_status[]" title="Status of this version (the sheet's &quot;status&quot;)"><option value="">Status…</option><?php foreach (VERSION_STATUSES as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach ?></select>
          <input name="dl_released[]" placeholder="Release date" pattern="\d{4}(-\d{2}(-\d{2})?)?" title="Release date of this version: 2019, 2019-05 or 2019-05-01">
          <select name="dl_age[]" title="Age restriction of this version"><option value="">Age…</option><?php foreach (VERSION_AGES as $a): ?><option><?= h($a) ?></option><?php endforeach ?></select>
          <select name="dl_arch[]" title="32-bit or 64-bit build (shown beside the download)"><option value="">Bits…</option><?php foreach (DOWNLOAD_ARCHES as $k => $l): ?><option value="<?= $k ?>"><?= h($l) ?></option><?php endforeach ?></select>
          <input name="dl_author[]" placeholder="Creator(s) / publisher, comma between" class="url" title="Who made this version (the sheet's &quot;creator(s) \ publisher&quot;)">
        </div>
        <details class="dlrow__more"><summary>All sheet info of this version</summary>
          <div class="dlrow__more-fields"><?= version_sheet_inputs(['shotsId' => version_game_folder((array)($g ?? []))], 'dl_sx', 'admin', $gameHints) ?></div></details>
        <div class="dlrow__build">
          <input type="hidden" name="dl_md5[]" value="">
          <select name="dl_show[]" title="Hidden: the download stays here and in the archive, but isn't shown on the site"><option value="">On the site</option><option value="hidden">Hidden</option></select>
            <select name="dl_rec[]" title="Recommended: this version is listed first for its platform and preselected, marked “recommended”. One per platform: marking another one takes it off this one."><option value="">—</option><option value="1">★ Recommended</option></select>
            <button type="button" class="small" data-move-row="-1" title="Move up (for “As ordered in the editor”)">↑</button><button type="button" class="small" data-move-row="1" title="Move down">↓</button>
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
<?php if (!empty($corrDraft)): ?>
      <p class="muted">These are the pictures the game gets with this correction (new ones from the sender included): remove the ones you don't want, change the order or the cover, crop, or add your own. Saved with the submission; the game's pictures change when you accept it.</p>
<?php endif ?>
      <?php
        $tiles = !empty($corrDraft)
          ? admin_correction_tiles(all_games()[(string)$g['id']] ?? $g, $corrInfo['sd'])
          : array_map(fn($p) => ['path' => $p, 'managed' => shot_parts($p) !== null], game_shots($g));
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
      <button class="primary"><?= $isNew ? 'Add game' : (!empty($corrDraft) ? 'Save with the submission' : 'Save changes') ?></button>
      <?php if (!$isNew && empty($corrDraft)): ?><button class="primary" name="next" value="1">Save &amp; next game →</button><?php endif ?>
      <a href="games.php">Cancel</a>
      <span class="savebar__nav">
        <?php if ($prevId !== null): ?><a href="games.php?id=<?= h(urlencode($prevId)) ?>">← Previous game</a><?php endif ?>
        <?php if ($nextId !== null): ?><a href="games.php?id=<?= h(urlencode($nextId)) ?>">Next game →</a><?php endif ?>
      </span>
    </div>
  </form>

<?php if (!$isNew && empty($corrDraft)): ?>
  <details class="panel">
    <summary><strong>Edit as JSON</strong> <span class="muted">for anything the form doesn't cover</span></summary>
    <form method="post" class="stack">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h((string)$g['id']) ?>"><input type="hidden" name="do" value="save-json">
      <textarea name="json" class="json" rows="24"><?= h(json_encode($g, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></textarea>
      <div><button>Save JSON</button></div>
    </form>
  </details>
<?php $mergeWith = isset($_GET['merge']) ? (all_games()[trim(ltrim((string)$_GET['merge'], '#'))] ?? null) : null; ?>
  <details class="panel danger-zone" id="ids"<?= isset($_GET['merge']) ? ' open' : '' ?>>
    <summary><strong>Id: change, swap or merge</strong> <span class="muted">only for exceptions</span></summary>
    <p class="muted">Normally a game keeps its id: the Google Sheet numbers the games (by the order of their names), and the site follows it. Use these only to repair, e.g. when a game came in with a wrong id or twice. Likes, reviews, discussion, counts, bookmarks and waiting corrections go along with the game. The pictures stay where they are (their paths don't change).</p>
    <p class="muted"><strong>The sheet:</strong> an id in the sheet comes from where the name is in “source”, so it can't be set from here. Change or swap makes the <em>site</em> match the sheet: pick the id the sheet has for this game (after it, you see what the sheet has under that id). A merge does go to the sheet: the builds go to the game that stays, the other game's rows are marked “Deleted from site” (one row stays, so the ids below don't move).</p>
    <form method="post" class="row">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h((string)$g['id']) ?>">
      <label>Other id <input name="other" inputmode="numeric" pattern="#?\d+" size="7" required value="<?= h((string)($mergeWith['id'] ?? '')) ?>"></label>
      <label class="check"><input type="checkbox" name="sure" value="1" required> I'm sure</label>
      <button name="do" value="id-change" title="This game gets that id (it has to be free)">Change the id to it</button>
      <button name="do" value="id-swap" title="This game and that game trade ids">Swap ids with it</button>
    </form>
    <form method="get" class="row">
      <input type="hidden" name="id" value="<?= h((string)$g['id']) ?>">
      <label>Merge with game <input name="merge" inputmode="numeric" pattern="#?\d+" size="7" required value="<?= h((string)($mergeWith['id'] ?? '')) ?>"></label>
      <button title="Two games (duplicates) become one: you choose the id and the info first">Merge…</button>
    </form>
<?php if ($mergeWith && (string)$mergeWith['id'] !== (string)$g['id']): $A = $g; $B = $mergeWith; ?>
    <h3 id="merge">Merge #<?= h((string)$A['id']) ?> “<?= h($A['title']) ?>” and #<?= h((string)$B['id']) ?> “<?= h($B['title']) ?>”</h3>
    <form method="post" class="stack">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h((string)$A['id']) ?>"><input type="hidden" name="other" value="<?= h((string)$B['id']) ?>">
      <p>Keep the id: <label class="check"><input type="radio" name="keep" value="<?= h((string)$A['id']) ?>" checked> #<?= h((string)$A['id']) ?></label>
        <label class="check"><input type="radio" name="keep" value="<?= h((string)$B['id']) ?>"> #<?= h((string)$B['id']) ?></label>
        <span class="muted">(the id that is right in the sheet; the other one goes, and its address sends visitors on)</span></p>
      <table class="diff">
        <tr><th>Field</th><th>#<?= h((string)$A['id']) ?></th><th>#<?= h((string)$B['id']) ?></th><th>Take</th></tr>
<?php foreach (GAME_MERGE_FIELDS as $k => [$label, $isList]):
        $ta = game_merge_text($A, $k); $tb = game_merge_text($B, $k);
        if ($ta === '' && $tb === '') continue;
        $same = $ta === $tb;
        $def = $same ? (string)$A['id'] : ($ta === '' ? (string)$B['id'] : ($isList && $tb !== '' && in_array($k, ['downloads', 'author', 'tags', 'characters', 'platforms', 'socials', 'videos'], true) ? 'both' : (string)$A['id'])); ?>
        <tr><td><strong><?= h($label) ?></strong></td><td class="body old"><?= nl2br(h($ta)) ?></td><td class="body new"><?= nl2br(h($tb)) ?></td>
          <td class="nowrap"><?php if ($same): ?><span class="muted">the same</span><input type="hidden" name="how[<?= h($k) ?>]" value="<?= h((string)$A['id']) ?>"><?php else: ?>
            <label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="<?= h((string)$A['id']) ?>"<?= $def === (string)$A['id'] ? ' checked' : '' ?>> #<?= h((string)$A['id']) ?></label>
            <label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="<?= h((string)$B['id']) ?>"<?= $def === (string)$B['id'] ? ' checked' : '' ?>> #<?= h((string)$B['id']) ?></label>
            <?php if ($isList): ?><label class="check"><input type="radio" name="how[<?= h($k) ?>]" value="both"<?= $def === 'both' ? ' checked' : '' ?>> both</label><?php endif ?>
          <?php endif ?></td></tr>
<?php endforeach ?>
      </table>
      <p class="muted">Builds in the trash of either game are kept. Visibility, the picture folder and anything not in the list come from the game whose id is kept.</p>
      <label class="check"><input type="checkbox" name="sure" value="1" required> I'm sure</label>
      <div class="row"><button class="primary" name="do" value="merge">Merge into one game</button> <a href="games.php?id=<?= h((string)$g['id']) ?>">cancel</a></div>
    </form>
<?php elseif (isset($_GET['merge']) && trim((string)$_GET['merge']) !== ''): ?>
    <p class="flash flash--error">There is no other game #<?= h((string)$_GET['merge']) ?> to merge with.</p>
<?php endif ?>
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
  <p class="sheet-sync"><a class="button small" href="sheet.php">Google Sheet tool</a> <span class="muted">games and versions only in the sheet or only on the site, differences, and problems to fix</span></p>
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
    <details class="bulk-delete"><summary class="small">Delete…</summary>
      <span class="muted">The selected games go out of games.json (a backup is made).</span>
      <label class="check"><input type="checkbox" name="drop_data" value="1" checked> also their likes, reviews, counts and bookmarks <span class="muted">(else a game that gets the id later inherits them)</span></label>
      <label class="check"><input type="checkbox" name="mark_sheet" value="1" checked> mark them “Deleted from site” in the Google Sheet <span class="muted">(only rows with the same name get it, so a game with a wrong id leaves the other game's rows alone; off: the sheet stays as it is)</span></label>
      <label class="check"><input type="checkbox" name="sure" value="1"> I'm sure</label>
      <button class="small danger" name="do" value="bulk-delete">Delete the selected games</button>
    </details>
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
<script src="admin.js?v=40"></script>
<script src="/js/row-groups.js?v=3"></script>
<script src="/js/multi-list.js?v=1"></script>
<script src="/js/shot-editor.js?v=1"></script>
<script src="screenshots.js?v=3"></script>
</body></html>
