<?php
/**
 * Admin: compare the site with the Google Sheet's "source" tab and sync it,
 * either way (inc/sheet_compare.php). First a list of what would change;
 * only the ticked games are then changed. For the start of the link with the
 * sheet, or when something went wrong.
 */

declare(strict_types=1);
require __DIR__ . '/../inc/content.php';
require __DIR__ . '/../inc/admin_ui.php';
require_once __DIR__ . '/../inc/sheet_compare.php';

$csrf = admin_require();
// rows: every row compared, per difference a choice · missing / versions: only in the sheet · missing-sheet: only on the site · descriptions: a check
$dir = in_array($_GET['compare'] ?? '', ['rows', 'missing', 'versions', 'missing-sheet', 'descriptions'], true) ? (string)$_GET['compare'] : '';
// "Compare all rows": which columns, also empty cells, a name or id, the page
$rowKeys = array_values(array_intersect(array_keys(SHEET_ROW_KEYS), (array)($_GET['cols'] ?? array_keys(SHEET_ROW_KEYS))));
$rowEmpty = !empty($_GET['empty']);
$rowNewest = !empty($_GET['newest']);
$rowQ = trim((string)($_GET['q'] ?? ''));
$rowPage = max(1, (int)($_GET['page'] ?? 1));
$errors = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!admin_csrf_ok()) {
        $errors[] = 'Your session expired, please try again.';
    } else {
        if (in_array($_POST['do'] ?? '', ['sheet-off', 'sheet-on'], true)) {
            // switch the link with the sheet off / on again
            $turnOff = $_POST['do'] === 'sheet-off';
            sheet_status_set(['off' => $turnOff ? ['by' => admin_who(), 'at' => time()] : null]);
            sheet_log('to', $turnOff ? 'off' : 'on', true, $turnOff ? 'Link with the Google Sheet switched OFF' : 'Link with the Google Sheet switched ON again');
            $_SESSION['admin_flash'] = $turnOff
                ? 'The link with the Google Sheet is off. Nothing goes to the sheet, and edits in the sheet are refused (they get a note).'
                : 'The link with the Google Sheet is on again.' . (sheet_queue_count() ? ' The waiting changes are sent within a few minutes (or press “Try now”).' : '');
            header('Location: sheet.php'); exit;
        }
        if (($_POST['do'] ?? '') === 'apply-rows') {
            // "Compare all rows": per difference what to do (with the copy of the sheet that was shown;
            // the sheet only writes a cell that still holds what was shown)
            try {
                $export = sheet_export_cached();
                $data = load_content('games');
                $games = (array)($data['games'] ?? []);
                $index = [];
                foreach ($games as $i => $g) $index[(string)$g['id']] = $i;
                $vocab = src_vocab($games);
                $cells = $done = $problems = [];
                // the boxes of each difference: the sheet's ("s") and the site's ("w"); a box that was
                // changed (another value than shown) is written to its side. A description's new lines
                // are two spaces, the way the sheet writes them.
                $flat = fn(string $v) => trim(str_replace("\n", '  ', str_replace("\r", '', $v)));
                $keysSeen = array_unique(array_merge(array_keys((array)($_POST['s'] ?? [])), array_keys((array)($_POST['w'] ?? []))));
                foreach ($keysSeen as $key) {
                    [$gid, $rowNo, $k] = array_pad(explode('|', (string)$key, 3), 3, '');
                    if (!isset($index[$gid], SHEET_ROW_KEYS[$k])) continue;
                    $row = null;
                    foreach ($export['games'][$gid] ?? [] as $r) if ((int)($r['_row'] ?? 0) === (int)$rowNo) $row = $r;
                    if ($row === null) { $problems[] = '#' . $gid . ' row ' . $rowNo . ': not in the sheet anymore'; continue; }
                    $g = $games[$index[$gid]];
                    $build = src_val($row, 'build');
                    $d = preg_match('/^\d+$/', $build) ? (array_values(sheet_downloads_of($g, $build))[0] ?? null) : null;
                    $sheetWas = (string)($row[SRC[$k]] ?? '');
                    $siteWas = sheet_site_cell($g, $k, $d);
                    $sheetNew = isset($_POST['s'][$key]) ? $flat((string)$_POST['s'][$key]) : null;
                    $siteNew = isset($_POST['w'][$key]) ? $flat((string)$_POST['w'][$key]) : null;
                    if ($siteNew !== null && $siteNew !== $flat($siteWas)) {
                        try {
                            $games[$index[$gid]] = sheet_set_site($g, $k, $siteNew, $build, $vocab);
                            $done[$gid] = '#' . $gid . ' ' . $g['title'];
                        } catch (Throwable $ex) {
                            $problems[] = '#' . $gid . ' ' . SHEET_ROW_KEYS[$k] . ' (site): ' . $ex->getMessage();
                        }
                    }
                    if ($sheetNew !== null && $sheetNew !== $flat($sheetWas)) {
                        $cells[] = ['row' => (int)$rowNo, 'id' => $gid, 'column' => SRC[$k], 'value' => $sheetNew, 'expect' => $sheetWas];
                    }
                }
                if (!$done && !$cells) throw new RuntimeException($problems ? implode('; ', array_slice($problems, 0, 8)) : 'Nothing was changed in the boxes.');
                if ($done) {
                    $data['games'] = $games;
                    $GLOBALS['SKIP_SHEET_SYNC'] = true; // chosen by hand: the sheet gets only the cells chosen for it
                    save_content('games', $data, 'Compare with the sheet: ' . implode(', ', array_slice(array_values($done), 0, 20)) . (count($done) > 20 ? '…' : ''));
                }
                $written = 0;
                if ($cells) {
                    $res = sheet_post(['action' => 'setCells', 'cells' => $cells], 120);
                    if (empty($res['ok'])) throw new RuntimeException('the sheet said: ' . ($res['error'] ?? 'no answer') . ($done ? ' (the site was changed already)' : ''));
                    foreach ((array)($res['results'] ?? []) as $r) {
                        if (!empty($r['written'])) $written++;
                        elseif (!empty($r['error'])) $problems[] = 'row ' . ($r['row'] ?? '?') . ' ' . ($r['column'] ?? '') . ': ' . $r['error'];
                    }
                    sheet_export_forget();
                }
                $_SESSION['admin_flash'] = 'Changed ' . count($done) . ' games on the site and ' . $written . ' cells in the sheet.'
                    . ($problems ? ' Not done: ' . implode('; ', array_slice($problems, 0, 10)) . (count($problems) > 10 ? '…' : '') : '');
                $back = (string)($_POST['back'] ?? '');
                header('Location: ' . (preg_match('#^sheet\.php(\?[^\r\n]*)?$#', $back) ? $back : 'sheet.php')); exit;
            } catch (Throwable $e) {
                $errors[] = 'Nothing was changed: ' . $e->getMessage();
            }
        }
        $pick = array_flip(array_map('strval', (array)($_POST['ids'] ?? [])));
        // the ticked fields per game (Sheet → site / Site → sheet "What would change?"); none sent: all of them
        $fieldsOf = function (string $id): ?array {
            if (!isset($_POST['f']) || !is_array($_POST['f'])) return null;
            return array_values(array_map('strval', (array)($_POST['f'][$id] ?? [])));
        };
        if (($_POST['do'] ?? '') !== 'apply-rows') try {
            if (!$pick) throw new RuntimeException('Tick at least one game.');
            $export = sheet_export();
            $data = load_content('games');
            $games = (array)($data['games'] ?? []);
            if (($_POST['do'] ?? '') === 'apply-versions') {
                // only the missing versions: their downloads are added, the rest of each game stays
                $index = [];
                foreach ($games as $i => $g) $index[(string)$g['id']] = $i;
                $done = [];
                foreach (sheet_compare_missing_versions($games, $export) as $it) {
                    if (!isset($pick[$it['id']])) continue;
                    $games[$index[$it['id']]] = $it['game'];
                    $done[] = '#' . $it['id'] . ' ' . $it['title'] . ' (' . implode(', ', array_column($it['lines'], 0)) . ')';
                }
                if (!$done) throw new RuntimeException('Nothing to add anymore (the sheet or the site changed since?).');
                $data['games'] = $games;
                $GLOBALS['SKIP_SHEET_SYNC'] = true;
                save_content('games', $data, 'Sheet → site: missing versions of ' . count($done) . ' games: ' . implode('; ', array_slice($done, 0, 20)) . (count($done) > 20 ? '…' : ''));
                $_SESSION['admin_flash'] = 'Added the missing versions of ' . count($done) . ' games from the sheet.';
            } elseif (($_POST['do'] ?? '') === 'apply-missing-sheet') {
                // games only on the site: a row each at the bottom of "source", in order (the sheet gives the ids),
                // then the rows of their builds
                $adds = $builds = [];
                $stop = false;
                $versions = 0;
                foreach (sheet_compare_missing_sheet($games, $export) as $it) {
                    if ($it['kind'] === 'builds') {
                        // versions of a game the sheet already has
                        if (isset($pick['b' . $it['id']])) { $builds[] = $it['builds']; $versions++; }
                        continue;
                    }
                    // new games: in order, a gap (or one left out) stops the ones after it (they'd get other ids)
                    if ($stop || $it['kind'] !== 'add' || !isset($pick[$it['id']])) { $stop = true; continue; }
                    $adds[] = $it['add'];
                    if ($it['builds']) $builds[] = $it['builds'];
                }
                if (!$adds && !$builds) throw new RuntimeException('Nothing to add: tick a game (new games go in order: the first one of the list has to be ticked).');
                $problems = [];
                if ($adds) {
                    $res = sheet_post(['action' => 'changes', 'changes' => [], 'adds' => $adds], 240);
                    if (empty($res['ok'])) throw new RuntimeException('the sheet said: ' . ($res['error'] ?? 'no answer'));
                    foreach ((array)($res['results'] ?? []) as $r) if (!empty($r['error'])) $problems[] = '#' . ($r['id'] ?? '?') . ': ' . $r['error'];
                }
                if ($builds && !$problems) {
                    $res2 = sheet_post(['action' => 'changes', 'changes' => $builds, 'adds' => []], 240);
                    foreach ((array)($res2['results'] ?? []) as $r) if (!empty($r['error'])) $problems[] = '#' . ($r['id'] ?? '?') . ' (builds): ' . $r['error'];
                }
                $_SESSION['admin_flash'] = 'Added ' . count($adds) . ' games' . ($versions ? ' and the missing versions of ' . $versions . ' games' : '') . ' to the sheet.'
                    . ($problems ? ' Problems: ' . implode('; ', array_slice($problems, 0, 8)) : '');
            } elseif (($_POST['do'] ?? '') === 'apply-missing') {
                // games only in the sheet: added hidden (compared again now)
                $have = array_flip(array_map(fn($g) => (string)$g['id'], $games));
                $done = [];
                foreach (sheet_compare_missing($games, $export) as $it) {
                    if ($it['kind'] !== 'add' || !isset($pick[$it['id']]) || isset($have[$it['id']])) continue;
                    $games[] = $it['game'];
                    $done[] = '#' . $it['id'];
                }
                if (!$done) throw new RuntimeException('Nothing to add anymore (the sheet or the site changed since?).');
                $data['games'] = $games;
                $GLOBALS['SKIP_SHEET_SYNC'] = true;
                save_content('games', $data, 'Sheet → site: added ' . count($done) . ' games that were only in the sheet (' . implode(', ', array_slice($done, 0, 30)) . (count($done) > 30 ? '…' : '') . ')');
                $_SESSION['admin_flash'] = 'Added ' . count($done) . ' games from the sheet, hidden for now: see “Hidden, to check” in the filter of Admin → Games.';
            } elseif (($_POST['do'] ?? '') === 'apply-to-site') {
                // the sheet's values into games.json (compared again now: the sheet may have changed meanwhile)
                $index = [];
                foreach ($games as $i => $g) $index[(string)$g['id']] = $i;
                $done = [];
                foreach (sheet_compare_to_site($games, $export) as $it) {
                    if (!isset($pick[$it['id']]) || $it['kind'] !== 'change') continue;
                    $keys = $fieldsOf($it['id']);
                    if ($keys === []) continue;
                    $games[$index[$it['id']]] = sheet_pick_fields($games[$index[$it['id']]], $it['game'], $keys);
                    $names = array_map(fn($l) => $l[0], array_filter($it['lines'], fn($l) => $keys === null || in_array($l[5] ?? '', $keys, true)));
                    $done[] = '#' . $it['id'] . ' ' . $it['title'] . ' (' . implode(', ', array_unique($names)) . ')';
                }
                if (!$done) throw new RuntimeException('Nothing to change anymore (the sheet or the site changed since the comparison?).');
                $data['games'] = $games;
                $GLOBALS['SKIP_SHEET_SYNC'] = true; // they come from the sheet: nothing to send back
                save_content('games', $data, 'Sheet → site: ' . (count($done) === 1 ? $done[0] : count($done) . ' games: ' . implode('; ', array_slice($done, 0, 30)) . (count($done) > 30 ? '…' : '')));
                $_SESSION['admin_flash'] = 'Took ' . count($done) . ' games from the sheet. You can undo it under Recent changes in Admin → Games.';
            } elseif (($_POST['do'] ?? '') === 'apply-to-sheet') {
                $changes = $adds = [];
                $gap = false;
                foreach (sheet_compare_to_sheet($games, $export) as $it) {
                    if ($it['kind'] === 'add') {
                        // new rows get their id from their place: only in order, without skipping one
                        if (!isset($pick[$it['id']])) { $gap = true; continue; }
                        if ($gap) continue;
                        $adds[] = $it['add'];
                    } elseif ($it['kind'] === 'change' && isset($pick[$it['id']])) {
                        $ch = sheet_pick_columns($it['change'], $fieldsOf($it['id']));
                        if ($ch) $changes[] = $ch;
                    }
                }
                if (!$changes && !$adds) throw new RuntimeException('Nothing to send anymore (the sheet or the site changed since the comparison?).');
                $res = sheet_post(['action' => 'changes', 'changes' => $changes, 'adds' => $adds], 240);
                $problems = [];
                foreach ((array)($res['results'] ?? []) as $r) if (!empty($r['error'])) $problems[] = '#' . ($r['id'] ?? '?') . ': ' . $r['error'];
                if (empty($res['ok'])) throw new RuntimeException('the sheet said: ' . ($res['error'] ?? 'no answer'));
                $_SESSION['admin_flash'] = 'Sent ' . count($changes) . ' changed and ' . count($adds) . ' new games to the sheet.'
                    . ($problems ? ' Problems: ' . implode('; ', array_slice($problems, 0, 8)) : '');
            }
            header('Location: sheet.php'); exit;
        } catch (Throwable $e) {
            $errors[] = 'Nothing was changed: ' . $e->getMessage();
        }
    }
}

$items = null;
if ($dir !== '' && !$errors) {
    try {
        $export = sheet_export_cached(!empty($_GET['fresh']));
        $games = array_values(all_games());
        $items = match ($dir) {
            'rows' => sheet_compare_rows($games, $export, $rowKeys, $rowEmpty, $rowQ, $rowNewest),
            'missing' => sheet_compare_missing($games, $export),
            'versions' => sheet_compare_missing_versions($games, $export),
            'missing-sheet' => sheet_compare_missing_sheet($games, $export),
            'descriptions' => sheet_different_descriptions($export),
        };
        if ($export['missing']) $errors[] = 'These columns were not found in “source”, so they read as empty: ' . implode(', ', $export['missing'])
            . '. Their name (in row 1, or the label under it in row 2) has to be exactly this. The comparison leaves these columns out.'
            . ($export['columns'] ? ' The script reads the columns of “source” as: ' . implode(' | ', array_map(fn($c) => '“' . $c . '”', $export['columns'])) . '.' : ' (Update the sheet script to see the names it reads.)');
    } catch (Throwable $e) {
        $errors[] = 'Could not compare: ' . $e->getMessage();
    }
}

admin_head('Google Sheet');
admin_nav('games');
?>
<main>
<?php
if (!empty($_SESSION['admin_flash'])) { echo '<p class="flash">' . h($_SESSION['admin_flash']) . '</p>'; unset($_SESSION['admin_flash']); }
if ($errors) { echo '<div class="flash flash--error">'; foreach ($errors as $e) echo '<p>' . h($e) . '</p>'; echo '</div>'; }
?>
  <p><a href="games.php">← Games</a></p>
  <h2>Google Sheet</h2>
<?php if (sheet_sync_configured()): $off = sheet_sync_off(); ?>
  <form method="post" class="sheet-switch <?= $off ? 'sheet-switch--off' : '' ?>">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<?php if ($off): ?>
    <p><strong>⏸ The link with the Google Sheet is OFF</strong> <span class="muted">since <?= h(date('M j, H:i', (int)($off['at'] ?? 0))) ?>, by <?= h((string)($off['by'] ?? '?')) ?></span></p>
    <p class="muted">Nothing goes to the sheet and edits in the sheet are refused (the cell gets a note: edit the row again later to send it). New games get the site's own next id: after switching on, check “Games only on the site” so the sheet gets them too, with the same ids.</p>
    <button class="primary" name="do" value="sheet-on">Switch the link on</button>
<?php else: ?>
    <p><strong>● The link with the Google Sheet is on</strong> <span class="muted">(new games and builds go both ways by themselves)</span></p>
    <details><summary>Switch it off…</summary>
      <p class="muted">For when something goes wrong in the sheet (rows moved, many edits at once). While off: nothing goes to the sheet, edits in the sheet are refused with a note, and new games on the site get the site's own next id (check them in the sheet afterwards). Nothing is lost on the site.</p>
      <label class="check"><input type="checkbox" required> I'm sure</label>
      <button class="danger" name="do" value="sheet-off">Switch the link off</button>
    </details>
<?php endif ?>
  </form>
<?php endif ?>
<?php if (!sheet_sync_enabled()): ?>
  <p class="muted"><?= sheet_sync_configured() ? 'Comparing needs the link: switch it on first.' : 'The Google Sheet is not connected: set SHEET_WEBHOOK_URL and SHEET_WEBHOOK_SECRET in the site\'s .env (see tools/google-sheet-sync.gs).' ?></p>
<?php else: ?>
  <p class="muted">Compare the games on the site with the tab “source”. First you see what would change; nothing changes until you tick games and press the button below the list.</p>
  <p class="muted">Nothing of a game's info goes between the site and the sheet by itself any more: only new games and builds (both ways), and builds that are removed. Here you check the rest and choose.</p>
  <table class="sync-menu">
    <tr><th>Compare</th><td class="row"><form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="rows"><button<?= $dir === 'rows' ? ' class="primary"' : '' ?>>Compare all rows</button></form></td>
      <td class="muted">Every row (build) of “source” next to the site: per difference, choose what goes where, or type your own value.</td></tr>
    <tr><th>Sheet → site</th><td class="row"><form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="missing"><button<?= $dir === 'missing' ? ' class="primary"' : '' ?>>Games only in the sheet</button></form> <form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="versions"><button<?= $dir === 'versions' ? ' class="primary"' : '' ?>>Missing versions</button></form></td>
      <td class="muted">Games and builds the sheet has and the site not (yet).</td></tr>
    <tr><th>Site → sheet</th><td class="row"><form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="missing-sheet"><button<?= $dir === 'missing-sheet' ? ' class="primary"' : '' ?>>Games only on the site</button></form></td>
      <td class="muted">Games and builds the site has and the sheet not (added while the sheet wasn't linked, or after a problem).</td></tr>
    <tr><th>Check</th><td class="row"><form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="descriptions"><button<?= $dir === 'descriptions' ? ' class="primary"' : '' ?>>Different descriptions</button></form></td>
      <td class="muted">Games whose builds have more than one description in the sheet.</td></tr>
  </table>
<?php if (isset($export['at'])): ?>  <p class="muted">The sheet as it was at <?= h(date('H:i', (int)$export['at'])) ?> (kept 15 minutes) · <a href="<?= h('sheet.php?' . http_build_query(array_merge($_GET, ['fresh' => 1]))) ?>">get it again</a></p>
<?php endif ?>

<?php if ($items !== null && $dir === 'rows'):
    $perPage = 25;
    $pages = max(1, (int)ceil(count($items) / $perPage));
    $rowPage = min($rowPage, $pages);
    $shown = array_slice($items, ($rowPage - 1) * $perPage, $perPage);
    $nDiff = array_sum(array_map(fn($it) => count($it['diffs']), $items));
    $here = 'sheet.php?' . http_build_query(array_filter(['compare' => 'rows', 'cols' => $rowKeys, 'empty' => $rowEmpty ? 1 : null, 'newest' => $rowNewest ? 1 : null, 'q' => $rowQ, 'page' => $rowPage > 1 ? $rowPage : null])); ?>
  <form method="get" class="stack rows-filter">
    <input type="hidden" name="compare" value="rows">
    <div class="chips"><?php foreach (SHEET_ROW_KEYS as $k => $name): ?><label class="check"><input type="checkbox" name="cols[]" value="<?= h($k) ?>"<?= in_array($k, $rowKeys, true) ? ' checked' : '' ?>> <?= h($name) ?></label> <?php endforeach ?></div>
    <div class="row"><label class="check"><input type="checkbox" name="newest" value="1"<?= $rowNewest ? ' checked' : '' ?>> Only the newest version of each game</label>
      <label class="check"><input type="checkbox" name="empty" value="1"<?= $rowEmpty ? ' checked' : '' ?>> Also cells that are empty in the sheet</label>
      <input type="search" name="q" value="<?= h($rowQ) ?>" placeholder="Name or id"> <button>Show</button></div>
  </form>
  <h3><?= $nDiff ? number_format($nDiff) . ' differences in ' . count($items) . ' games' : 'No differences' ?></h3>
<?php if ($shown): ?>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="apply-rows"><input type="hidden" name="back" value="<?= h($here) ?>">
<?php foreach ($shown as $it): ?>
    <div class="sync-item">
      <p class="sync-item__head"><strong>#<?= h($it['id']) ?> <a href="games.php?id=<?= h($it['id']) ?>"><?= h($it['title']) ?></a></strong> <span class="muted">sheet <?= h($it['rows']) ?></span></p>
      <table class="diff sync-item__table rowdiff">
        <tr><th>Row</th><th>Column</th><th>In the sheet</th><th></th><th>On the site</th></tr>
<?php foreach ($it['diffs'] as [$row, $k, $cell, $site, $what]): $key = $it['id'] . '|' . $row . '|' . $k;
        $show = fn($v) => str_replace('  ', "\n", $v); $lines = max(1, min(6, (int)ceil(max(mb_strlen($cell), mb_strlen($site)) / 45))); ?>
        <tr><td>row <?= (int)$row ?><br><span class="muted"><?= h($what) ?></span></td><td><strong><?= h(SHEET_ROW_KEYS[$k]) ?></strong></td>
          <td><textarea name="s[<?= h($key) ?>]" rows="<?= $lines ?>" data-was="<?= h($show($cell)) ?>" placeholder="(empty)"><?= h($show($cell)) ?></textarea></td>
          <td class="rowdiff__copy"><button type="button" class="small" data-copy-to="w" data-key="<?= h($key) ?>" title="Put the sheet's value on the site">→</button><br><button type="button" class="small" data-copy-to="s" data-key="<?= h($key) ?>" title="Put the site's value in this cell">←</button></td>
          <td><textarea name="w[<?= h($key) ?>]" rows="<?= $lines ?>" data-was="<?= h($show($site)) ?>" placeholder="(empty)"><?= h($show($site)) ?></textarea></td></tr>
<?php endforeach ?>
      </table>
    </div>
<?php endforeach ?>
<?php if ($pages > 1): ?>
    <p class="pager"><?php for ($p = 1; $p <= $pages; $p++): ?><a href="<?= h('sheet.php?' . http_build_query(array_filter(['compare' => 'rows', 'cols' => $rowKeys, 'empty' => $rowEmpty ? 1 : null, 'newest' => $rowNewest ? 1 : null, 'q' => $rowQ, 'page' => $p]))) ?>" class="<?= $p === $rowPage ? 'on' : '' ?>"><?= $p ?></a> <?php endfor ?></p>
<?php endif ?>
    <div class="row"><button class="primary" data-confirm="Save the changed boxes (site and sheet)?">Save the changed boxes</button> <span class="muted" data-changed-count></span></div>
    <p class="muted">Change a box (or press → / ← to copy one side to the other) and save: a changed sheet box is written to that cell, a changed site box to the site. Unchanged boxes are left alone. The site: a backup and “Roll back” under Recent changes in Admin → Games. The sheet: a cell is only written when it still holds what is shown here (and File → Version history if you need to go back).</p>
  </form>
<?php endif ?>
<?php elseif ($items !== null && $dir === 'descriptions'): ?>
  <h3>Different descriptions: <?= count($items) ? count($items) . ' games' : 'none' ?></h3>
<?php foreach ($items as $it): ?>
  <div class="sync-item">
    <p class="sync-item__head"><strong>#<?= h($it['id']) ?> <?= h($it['title']) ?></strong> <span class="muted">sheet <?= h($it['rows']) ?></span></p>
    <table class="diff sync-item__table">
      <tr><th>Versions</th><th>Description</th><th>Rows</th></tr>
<?php foreach ($it['texts'] as [$text, $versions, $rows]): ?>      <tr><td><?= h($versions ?: '—') ?></td><td class="body"><?= nl2br(h($text)) ?></td><td class="muted"><?= h($rows) ?></td></tr>
<?php endforeach ?>
    </table>
  </div>
<?php endforeach ?>
<?php elseif ($items !== null):

    $ok = array_values(array_filter($items, fn($it) => in_array($it['kind'], ['add', 'change', 'builds', 'versions'], true)));
    $skip = array_values(array_filter($items, fn($it) => !in_array($it['kind'], ['add', 'change', 'builds', 'versions'], true)));
    $toSite = !in_array($dir, ['to-sheet', 'missing-sheet'], true);
    $isNew = in_array($dir, ['missing', 'missing-sheet', 'versions'], true); ?>
  <h3><?= $isNew ? ($dir === 'versions' ? 'Missing versions on the site' : ($toSite ? 'Games only in the sheet' : 'Games only on the site')) : ($toSite ? 'Sheet → site' : 'Site → sheet') ?>: <?= $ok ? count($ok) . ($isNew ? ' games would be added' : ' games would change') : 'nothing to do' ?></h3>
  <p class="muted"><?= $isNew && !$toSite ? 'New games get a row at the bottom of “source” (and a row per build); the sheet gives a new row the next id, so they go in order: one that isn\'t ticked stops the ones after it. Below them: games the sheet has, with versions (archive builds) it doesn\'t have yet.' : '' ?><?= $dir === 'missing' ? 'These would be added to the site, hidden to check, with what the sheet has for them.' : '' ?><?= $dir === 'versions' ? 'Builds in the sheet that these games don\'t have as a download on the site yet. Only these downloads are added; the rest of the game stays as it is.' : '' ?><?= $isNew ? '' : ($toSite ? 'What the site would get from the sheet. A line with ＋/− shows what is added or taken out.' : 'What the sheet would get from the site, and in which rows of “source”.') ?></p>
<?php if ($skip): ?>
  <details class="panel sync-skip">
    <summary><strong><?= count($skip) ?> games are skipped</strong> <span class="muted">(another name under the same id, or a value the site can't use)</span></summary>
    <ul>
<?php foreach ($skip as $it): ?>      <li><strong>#<?= h($it['id']) ?></strong> <?= h($it['title']) ?>: <?= h($it['note']) ?></li>
<?php endforeach ?>
    </ul>
  </details>
<?php endif ?>
<?php if ($ok): ?>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="<?= $isNew ? ($dir === 'versions' ? 'apply-versions' : ($toSite ? 'apply-missing' : 'apply-missing-sheet')) : ($toSite ? 'apply-to-site' : 'apply-to-sheet') ?>">
    <label class="check"><input type="checkbox" data-check-all checked> Tick all <?= count($ok) ?></label>
<?php foreach ($ok as $it): ?>
    <div class="sync-item">
      <label class="check sync-item__head"><input type="checkbox" name="ids[]" value="<?= h(($it['kind'] === 'builds' ? 'b' : '') . $it['id']) ?>" data-game="<?= h($it['id']) ?>" checked>
        <strong>#<?= h($it['id']) ?> <?= h($it['title']) ?></strong>
        <span class="tag <?= $it['kind'] === 'add' ? 'tag--accepted' : 'tag--open' ?>"><?= $it['kind'] === 'add' ? ($toSite ? 'new on the site' : 'new in the sheet') : (in_array($it['kind'], ['builds', 'versions'], true) ? h($it['note']) : 'changes') ?></span>
        <?php if (($it['rows'] ?? '') !== ''): ?><span class="muted">sheet <?= h($it['rows']) ?></span><?php endif ?></label>
<?php if (in_array($it['kind'], ['add', 'builds', 'versions'], true) && $isNew): ?>
      <table class="diff sync-item__table">
<?php foreach ($it['lines'] as $l): ?>        <tr><td><strong><?= h($l[0]) ?></strong></td><td class="body new"><?= h($l[2]) ?></td></tr>
<?php endforeach ?>
      </table>
<?php elseif ($it['kind'] === 'add'): ?>
      <p class="muted sync-item__note"><?= h($it['note']) ?></p>
<?php else: ?>
      <table class="diff sync-item__table">
        <tr><th></th><th><?= $toSite ? 'On the site now' : 'In the sheet now' ?></th><th>Becomes</th><?php if (!$toSite): ?><th>Rows</th><?php endif ?></tr>
<?php foreach ($it['lines'] as $l): ?>        <tr><td><label class="check"><input type="checkbox" name="f[<?= h($it['id']) ?>][]" value="<?= h((string)($l[5] ?? '')) ?>" data-field-of="<?= h($it['id']) ?>" checked> <strong><?= h($l[0]) ?></strong></label><?php if (($l[4] ?? '') !== ''): ?><br><span class="muted"><?= h($l[4]) ?></span><?php endif ?></td>
          <td class="body old"><?= h($l[1]) ?></td><td class="body new"><?= h($l[2]) ?></td><?php if (!$toSite): ?><td class="muted"><?= h($l[3]) ?></td><?php endif ?></tr>
<?php endforeach ?>
      </table>
<?php endif ?>
    </div>
<?php endforeach ?>
    <div class="row"><button class="primary" data-confirm="Change the ticked games <?= $toSite ? 'on the site' : 'in the sheet' ?>?"><?= $isNew ? ($dir === 'versions' ? 'Add the ticked versions to the site' : ($toSite ? 'Add the ticked games to the site' : 'Add the ticked games to the sheet')) : ($toSite ? 'Take the ticked games from the sheet' : 'Send the ticked games to the sheet') ?></button></div>
    <p class="muted"><?= $toSite ? 'Saved like any change: a backup, and “Roll back” under Recent changes in Admin → Games.' : 'The sheet keeps its own version history (File → Version history) if you need to go back.' ?></p>
  </form>
<?php endif ?>
<?php endif ?>
<?php endif ?>
</main>
<script src="admin.js?v=32"></script>
<script src="sheet.js?v=1"></script>
</body></html>
