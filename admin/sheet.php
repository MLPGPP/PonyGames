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
$dir = in_array($_GET['compare'] ?? '', ['rows', 'missing', 'versions', 'missing-sheet', 'versions-sheet', 'descriptions', 'fix', 'versioninfo'], true) ? (string)$_GET['compare'] : '';
// "Compare all rows": which columns, also empty cells, a name or id, the page
$rowKeys = array_values(array_intersect(array_keys(SHEET_ROW_KEYS), (array)($_GET['cols'] ?? array_keys(SHEET_ROW_KEYS))));
$rowEmpty = !empty($_GET['empty']);
$rowNewest = !empty($_GET['newest']);
$rowPer = !empty($_GET['per']); // one game at a time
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
                    save_content('games', $data, 'Google Sheet tool: ' . implode(', ', array_slice(array_values($done), 0, 20)) . (count($done) > 20 ? '…' : ''));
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
        if (($_POST['do'] ?? '') === 'fill-empty') {
            // every game: what's empty on the site is filled in from the sheet (nothing the site has changes)
            try {
                $export = sheet_export();
                $data = load_content('games');
                $games = (array)($data['games'] ?? []);
                $vocab = src_vocab($games);
                $done = $skipped = [];
                $n = 0;
                foreach ($games as $i => $g) {
                    $rows = $export['games'][(string)$g['id']] ?? null;
                    if (!$rows) continue;
                    try {
                        [$ng, $filled] = src_fill_empty($g, $rows, $vocab);
                    } catch (Throwable $e) {
                        $skipped[] = '#' . $g['id'] . ': ' . $e->getMessage(); // this game only
                        continue;
                    }
                    if (!$filled) continue;
                    $games[$i] = $ng;
                    $n += count($filled);
                    $done[] = '#' . $g['id'] . ' ' . $g['title'];
                }
                if ($done) {
                    $data['games'] = $games;
                    $GLOBALS['SKIP_SHEET_SYNC'] = true; // it comes from the sheet
                    save_content('games', $data, 'Sheet → site: filled in empty info of ' . count($done) . ' games: ' . implode('; ', array_slice($done, 0, 20)) . (count($done) > 20 ? '…' : ''));
                }
                $_SESSION['admin_flash'] = $done ? 'Filled in empty info of ' . count($done) . ' games from the sheet (' . $n . ' fields or versions). Nothing the site already had was changed; Roll back is under Recent changes in Admin → Games.' : 'Nothing to fill in: the site has everything the sheet has.';
                if ($skipped) $_SESSION['admin_flash'] .= ' Skipped ' . count($skipped) . ': ' . implode('; ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? '…' : '');
                header('Location: sheet.php'); exit;
            } catch (Throwable $e) {
                $errors[] = 'Nothing was changed: ' . $e->getMessage();
            }
        }
        if (($_POST['do'] ?? '') === 'push-recommended') {
            // every game: the column "recommended" gets the site's ★ (only the rows where it differs)
            try {
                $export = sheet_export();
                if (!in_array(SRC_RECOMMENDED, $export['columns'] ?? [], true)) throw new RuntimeException('“source” has no column “' . SRC_RECOMMENDED . '” yet: add a column with that header, and paste the new tools/google-sheet-sync.gs (a new version of the web app).');
                $changes = sheet_recommended_changes(array_values(all_games()), $export);
                $problems = [];
                foreach (array_chunk($changes, 40) as $part) {
                    $res = sheet_post(['action' => 'changes', 'changes' => $part, 'adds' => []], 240);
                    if (empty($res['ok'])) throw new RuntimeException('the sheet said: ' . ($res['error'] ?? 'no answer'));
                    foreach ((array)($res['results'] ?? []) as $r) if (!empty($r['error'])) $problems[] = '#' . ($r['id'] ?? '?') . ': ' . $r['error'];
                }
                sheet_export_forget();
                $n = array_sum(array_map(fn($c) => count($c['set']['_builds']['builds']), $changes));
                $_SESSION['admin_flash'] = $changes ? 'Wrote the ★ of ' . $n . ' version' . ($n === 1 ? '' : 's') . ' (' . count($changes) . ' games) in the column “' . SRC_RECOMMENDED . '”.' : 'Nothing to write: the column “' . SRC_RECOMMENDED . '” already has the site\'s ★ everywhere.';
                if ($problems) $_SESSION['admin_flash'] .= ' Problems: ' . implode('; ', array_slice($problems, 0, 8));
                header('Location: sheet.php'); exit;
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
        if (str_starts_with((string)($_POST['do'] ?? ''), 'fix-')) {
            // "Fix problems": one game at a time
            try {
                $fid = (string)($_POST['id'] ?? '');
                $export = sheet_export_cached();
                $data = load_content('games');
                $index = [];
                foreach ($data['games'] as $i => $g) $index[(string)$g['id']] = $i;
                $rows = $export['games'][$fid] ?? null;
                $sheetName = $rows ? src_val(sheet_merged_row($rows), 'title') : '';
                $GLOBALS['SKIP_SHEET_SYNC'] = true; // these change the site by hand; the sheet only where it says so
                switch ($_POST['do']) {
                    case 'fix-name-site': // the same game: the site takes the sheet's name
                        if (!isset($index[$fid]) || $sheetName === '') throw new RuntimeException('#' . $fid . ' is not on both anymore');
                        $old = $data['games'][$index[$fid]]['title'];
                        $data['games'][$index[$fid]]['title'] = $sheetName;
                        unset($data['games'][$index[$fid]]['sheetName']);
                        save_content('games', $data, 'Google Sheet tool: #' . $fid . ' renamed “' . $old . '” → “' . $sheetName . '” (the sheet\'s name)');
                        $_SESSION['admin_flash'] = '#' . $fid . ' is now called “' . $sheetName . '” on the site, like in the sheet.';
                        break;
                    case 'fix-name-link': // the same game, both names stay: linked
                        if (!isset($index[$fid]) || $sheetName === '') throw new RuntimeException('#' . $fid . ' is not on both anymore');
                        $data['games'][$index[$fid]]['sheetName'] = $sheetName;
                        save_content('games', $data, 'Google Sheet tool: #' . $fid . ' “' . $data['games'][$index[$fid]]['title'] . '” linked to the sheet\'s name “' . $sheetName . '”');
                        $_SESSION['admin_flash'] = '#' . $fid . ' “' . $data['games'][$index[$fid]]['title'] . '” is linked to “' . $sheetName . '” in the sheet: the sync sees them as the same game now.';
                        break;
                    case 'fix-name-sheet': // the same game: the sheet's rows take the site's name (in place: the id stays)
                        if (!isset($index[$fid]) || !$rows) throw new RuntimeException('#' . $fid . ' is not on both anymore');
                        $title = (string)$data['games'][$index[$fid]]['title'];
                        foreach ($export['games'] as $sid => $rr) {
                            if ((string)$sid !== $fid && src_name_key(src_val(sheet_merged_row($rr), 'title')) === src_name_key($title)) throw new RuntimeException('“' . $title . '” is the name of #' . $sid . ' in the sheet: two games with one name would move the ids');
                        }
                        $cells = [];
                        foreach ($rows as $r) if ((int)($r['_row'] ?? 0) > 0 && src_val($r, 'title') !== '') $cells[] = ['row' => (int)$r['_row'], 'id' => $fid, 'column' => SRC['title'], 'value' => $title, 'expect' => src_val($r, 'title')];
                        if (!$cells) throw new RuntimeException('no rows to rename (update the sheet script: it sends the row numbers)');
                        $res = sheet_post(['action' => 'setCells', 'cells' => $cells], 120);
                        $bad = array_filter((array)($res['results'] ?? []), fn($r) => !empty($r['error']));
                        sheet_export_forget();
                        $_SESSION['admin_flash'] = 'Renamed ' . (count($cells) - count($bad)) . ' rows of #' . $fid . ' in the sheet to “' . $title . '”.' . ($bad ? ' Not done: ' . implode('; ', array_map(fn($r) => 'row ' . $r['row'] . ': ' . $r['error'], array_slice($bad, 0, 5))) : '');
                        break;
                    case 'fix-cells': // values the site can't use, fixed by hand: first in the sheet, then (if ticked) the game is added
                        if (isset($index[$fid]) || !$rows) throw new RuntimeException('#' . $fid . ' is not only in the sheet anymore');
                        $col = (string)($_POST['col'] ?? '');
                        if (!isset(SRC[$col])) throw new RuntimeException('unknown column');
                        $vocab = src_vocab($data['games']);
                        $cells = [];
                        foreach ($rows as &$r) {
                            $rowNo = (int)($r['_row'] ?? 0);
                            if (!isset($_POST['cell'][$rowNo])) continue;
                            $new = trim((string)$_POST['cell'][$rowNo]);
                            $old = trim((string)($r[SRC[$col]] ?? ''));
                            if ($new === $old) continue;
                            if (!sheet_cell_ok($col, $new, $vocab, $fid)) throw new RuntimeException('row ' . $rowNo . ': “' . $new . '” can\'t be used either' . ($col === 'shots' ? ' (that folder belongs to another game, or isn\'t a number; empty is fine)' : ''));
                            $cells[] = ['row' => $rowNo, 'id' => $fid, 'column' => SRC[$col], 'value' => $new, 'expect' => $old];
                            $r[SRC[$col]] = $new;
                        }
                        unset($r);
                        $msg = '';
                        if ($cells) {
                            $res = sheet_post(['action' => 'setCells', 'cells' => $cells], 120);
                            $bad = array_filter((array)($res['results'] ?? []), fn($x) => !empty($x['error']));
                            sheet_export_forget();
                            if ($bad) throw new RuntimeException('the sheet didn\'t take it: ' . implode('; ', array_map(fn($x) => 'row ' . $x['row'] . ': ' . $x['error'], array_slice($bad, 0, 5))) . ' (nothing was added to the site)');
                            $msg = 'Fixed ' . count($cells) . ' cell' . (count($cells) === 1 ? '' : 's') . ' of #' . $fid . ' in the sheet (' . SRC[$col] . ').';
                        }
                        if (!empty($_POST['add'])) {
                            [$g, $left] = sheet_new_game_lenient((int)$fid, $rows, $vocab);
                            $data['games'][] = $g;
                            save_content('games', $data, 'Google Sheet tool: added #' . $fid . ' ' . $g['title'] . ' from the sheet, hidden' . ($left ? ' (without: ' . implode(', ', $left) . ')' : ''));
                            $msg .= ' Added #' . $fid . ' “' . $g['title'] . '” to the site, hidden' . ($left ? ' (still without the sheet\'s ' . implode(', ', array_map(fn($k) => SRC[$k] ?? $k, $left)) . ')' : '') . '.';
                        }
                        if ($msg === '') throw new RuntimeException('nothing changed: type the right values first');
                        $_SESSION['admin_flash'] = trim($msg);
                        break;
                    case 'fix-url': // "source link" without https:// in front: put it in front in the sheet, then add the game
                        if (isset($index[$fid]) || !$rows) throw new RuntimeException('#' . $fid . ' is not only in the sheet anymore');
                        $fixes = sheet_url_fixes($rows);
                        if (!$fixes) throw new RuntimeException('no link to fix in its rows (anymore)');
                        $cells = [];
                        foreach ($fixes as $rowNo => [$old, $new]) $cells[] = ['row' => $rowNo, 'id' => $fid, 'column' => SRC['url'], 'value' => $new, 'expect' => $old];
                        $res = sheet_post(['action' => 'setCells', 'cells' => $cells], 120);
                        $bad = array_filter((array)($res['results'] ?? []), fn($r) => !empty($r['error']));
                        sheet_export_forget();
                        foreach ($rows as &$r) if (isset($fixes[(int)($r['_row'] ?? 0)])) $r[SRC['url']] = $fixes[(int)$r['_row']][1];
                        unset($r);
                        $msg = 'Put https:// in front of ' . (count($cells) - count($bad)) . ' links of #' . $fid . ' in the sheet.' . ($bad ? ' Not done: ' . implode('; ', array_map(fn($r) => 'row ' . $r['row'] . ': ' . $r['error'], array_slice($bad, 0, 5))) . '.' : '');
                        if (!empty($_POST['add'])) {
                            [$g, $left] = sheet_new_game_lenient((int)$fid, $rows, src_vocab($data['games']));
                            $data['games'][] = $g;
                            save_content('games', $data, 'Google Sheet tool: added #' . $fid . ' ' . $g['title'] . ' from the sheet, hidden' . ($left ? ' (without: ' . implode(', ', $left) . ')' : ''));
                            $msg .= ' Added #' . $fid . ' “' . $g['title'] . '” to the site, hidden' . ($left ? ' (without the sheet\'s ' . implode(', ', array_map(fn($k) => SRC[$k] ?? $k, $left)) . ')' : '') . '.';
                        }
                        $_SESSION['admin_flash'] = $msg;
                        break;
                    case 'fix-add': // only in the sheet, with a value the site can't use: added without it
                        if (isset($index[$fid]) || !$rows) throw new RuntimeException('#' . $fid . ' is not only in the sheet anymore');
                        [$g, $left] = sheet_new_game_lenient((int)$fid, $rows, src_vocab($data['games']));
                        $data['games'][] = $g;
                        save_content('games', $data, 'Google Sheet tool: added #' . $fid . ' ' . $g['title'] . ' from the sheet, hidden' . ($left ? ' (without: ' . implode(', ', $left) . ')' : ''));
                        $_SESSION['admin_flash'] = 'Added #' . $fid . ' “' . $g['title'] . '” hidden' . ($left ? ', without the sheet\'s ' . implode(', ', array_map(fn($k) => SRC[$k] ?? $k, $left)) . ' (fix that in the game, or in the sheet)' : '') . '.';
                        break;
                    default:
                        throw new RuntimeException('unknown action');
                }
            } catch (Throwable $e) {
                $_SESSION['admin_flash'] = 'Nothing was changed: ' . $e->getMessage();
            }
            header('Location: sheet.php?compare=fix' . (($f = (string)($_POST['back'] ?? '')) !== '' ? '#' . rawurlencode($f) : '')); exit;
        }
        if (!in_array($_POST['do'] ?? '', ['apply-rows', 'fill-empty'], true)) try {
            if (!$pick) throw new RuntimeException('Tick at least one game.');
            $export = sheet_export();
            $data = load_content('games');
            $games = (array)($data['games'] ?? []);
            if (($_POST['do'] ?? '') === 'apply-version-info') {
                // everything the sheet knows about the versions: the ticked values go into their downloads
                $index = [];
                foreach ($games as $i => $g) $index[(string)$g['id']] = $i;
                $chosen = (array)($_POST['vi'] ?? []);
                $done = [];
                $n = 0;
                foreach (sheet_compare_version_info($games, $export) as $it) {
                    $want = array_map('strval', (array)($chosen[$it['id']] ?? []));
                    if (!$want || !isset($index[$it['id']])) continue;
                    $games[$index[$it['id']]] = sheet_apply_version_info($games[$index[$it['id']]], $it, $want);
                    $n += count($want);
                    $done[] = '#' . $it['id'] . ' ' . $it['title'];
                }
                if (!$done) throw new RuntimeException('Nothing to take over anymore (the sheet or the site changed since?).');
                $data['games'] = $games;
                $GLOBALS['SKIP_SHEET_SYNC'] = true; // it comes from the sheet
                save_content('games', $data, 'Sheet → site: version info of ' . count($done) . ' games (' . $n . ' values): ' . implode('; ', array_slice($done, 0, 20)) . (count($done) > 20 ? '…' : ''));
                $_SESSION['admin_flash'] = 'Took ' . $n . ' values of the versions of ' . count($done) . ' games from the sheet.';
                header('Location: sheet.php?compare=versioninfo' . (($pg = (int)($_POST['page'] ?? 0)) > 1 ? '&page=' . $pg : '')); exit;
            } elseif (($_POST['do'] ?? '') === 'apply-sheet-versions') {
                // versions of the site without a row in "source": a new row each, below their game
                $chosen = (array)($_POST['v'] ?? []);
                $changes = [];
                $done = [];
                foreach (sheet_compare_sheet_versions($games, $export) as $it) {
                    if (!isset($pick[$it['id']])) continue;
                    $keys = array_map('strval', (array)($chosen[$it['id']] ?? []));
                    $entries = array_values(array_map(fn($v) => $v['entry'], array_filter($it['new'], fn($v) => in_array($v['key'], $keys, true))));
                    if (!$entries) continue;
                    $changes[] = ['id' => $it['id'], 'title' => src_sheet_name($it['game']), 'set' => ['_builds' => ['mode' => 'builds', 'builds' => $entries]]];
                    $done[] = '#' . $it['id'] . ' (' . count($entries) . ')';
                }
                if (!$changes) throw new RuntimeException('Nothing to send: tick the versions (the sheet or the site changed since?).');
                $res = sheet_post(['action' => 'changes', 'changes' => $changes, 'adds' => []], 240);
                if (empty($res['ok'])) throw new RuntimeException('the sheet said: ' . ($res['error'] ?? 'no answer'));
                $problems = [];
                foreach ((array)($res['results'] ?? []) as $r) if (!empty($r['error'])) $problems[] = '#' . ($r['id'] ?? '?') . ': ' . $r['error'];
                sheet_export_forget();
                $_SESSION['admin_flash'] = 'Sent the missing versions of ' . count($done) . ' games to the sheet: ' . implode(', ', array_slice($done, 0, 15)) . (count($done) > 15 ? '…' : '') . '.'
                    . ($problems ? ' Problems: ' . implode('; ', array_slice($problems, 0, 8)) : '');
                if (($back = (string)($_POST['back'] ?? '')) !== '' && preg_match('/^\d+$/', $back)) { header('Location: games.php?id=' . $back); exit; }
            } elseif (($_POST['do'] ?? '') === 'apply-versions') {
                // only the missing versions: their downloads are added, the rest of each game stays
                $index = [];
                foreach ($games as $i => $g) $index[(string)$g['id']] = $i;
                $done = [];
                $chosen = (array)($_POST['v'] ?? []); // per game: the versions (download links) that were ticked
                foreach (sheet_compare_missing_versions($games, $export) as $it) {
                    if (!isset($pick[$it['id']])) continue;
                    $urls = array_map('strval', (array)($chosen[$it['id']] ?? []));
                    $new = array_values(array_filter($it['new'], function ($d) use ($urls) {
                        // a "Play" link goes with its download (same build)
                        $u = (string)$d['url'];
                        if (preg_match('#flash\.mare\.by/g\?id=(\d+)$#', $u, $m)) $u = 'https://games.mare.by/' . $m[1];
                        return in_array($u, $urls, true) || in_array((string)$d['url'], $urls, true);
                    }));
                    if (!$new) continue;
                    $g = $games[$index[$it['id']]];
                    $g['downloads'] = array_merge(array_values((array)($g['downloads'] ?? [])), $new);
                    $plats = array_values((array)($g['platforms'] ?? []));
                    foreach ($new as $d) if (($d['label'] ?? '') !== '' && $d['label'] !== 'Download' && !in_array($d['label'], $plats, true)) $plats[] = $d['label'];
                    $g['platforms'] = $plats;
                    $games[$index[$it['id']]] = $g;
                    $names = array_map(fn($d) => trim($d['label'] . ' ' . $d['version']), array_filter($new, fn($d) => $d['buttonText'] !== 'Play')) ?: array_map(fn($d) => trim('Play link ' . $d['version']), $new);
                    $done[] = '#' . $it['id'] . ' ' . $it['title'] . ' (' . implode(', ', $names) . ')';
                }
                if (!$done) throw new RuntimeException('Nothing to add anymore (the sheet or the site changed since?).');
                $data['games'] = $games;
                $GLOBALS['SKIP_SHEET_SYNC'] = true;
                save_content('games', $data, 'Sheet → site: missing versions of ' . count($done) . ' games: ' . implode('; ', array_slice($done, 0, 20)) . (count($done) > 20 ? '…' : ''));
                $_SESSION['admin_flash'] = 'Added the ticked versions of ' . count($done) . ' games from the sheet: ' . implode('; ', array_slice($done, 0, 5)) . (count($done) > 5 ? '…' : '') . '.';
                if (($back = (string)($_POST['back'] ?? '')) !== '' && preg_match('/^\d+$/', $back)) { header('Location: games.php?id=' . $back); exit; }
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
            'versions-sheet' => sheet_compare_sheet_versions($games, $export),
            'missing-sheet' => sheet_compare_missing_sheet($games, $export),
            'descriptions' => sheet_different_descriptions($export),
            'fix' => sheet_compare_problems($games, $export),
            'versioninfo' => sheet_compare_version_info($games, $export),
        };
        // one game only (from the game editor: "Add versions from the sheet"), or a name / id
        $only = trim((string)($_GET['game'] ?? ''));
        if ($only !== '' && is_array($items) && $dir !== 'fix') $items = array_values(array_filter($items, fn($it) => (string)$it['id'] === $only || ($it['kind'] ?? '') === 'builds' && (string)$it['id'] === $only));
        $find = trim((string)($_GET['find'] ?? ''));
        if ($find !== '' && is_array($items) && $dir !== 'fix') $items = array_values(array_filter($items, fn($it) => (string)$it['id'] === ltrim($find, '#') || mb_stripos((string)$it['title'], $find) !== false));
        if ($export['missing']) $errors[] = 'These columns were not found in “source”, so they read as empty: ' . implode(', ', $export['missing'])
            . '. Their name (in row 1, or the label under it in row 2) has to be exactly this. The comparison leaves these columns out.'
            . ($export['columns'] ? ' The script reads the columns of “source” as: ' . implode(' | ', array_map(fn($c) => '“' . $c . '”', $export['columns'])) . '.' : ' (Update the sheet script to see the names it reads.)');
    } catch (Throwable $e) {
        $errors[] = 'Could not compare: ' . $e->getMessage();
    }
}

admin_head('Google Sheet tool');
admin_nav('games');
?>
<main>
<?php
if (!empty($_SESSION['admin_flash'])) { echo '<p class="flash">' . h($_SESSION['admin_flash']) . '</p>'; unset($_SESSION['admin_flash']); }
if ($errors) { echo '<div class="flash flash--error">'; foreach ($errors as $e) echo '<p>' . h($e) . '</p>'; echo '</div>'; }
?>
  <p><a href="games.php">← Games</a></p>
  <h2>Google Sheet tool</h2>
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
    <tr><th>Sheet → site</th><td class="row"><form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="missing"><button<?= $dir === 'missing' ? ' class="primary"' : '' ?>>Games only in the sheet</button></form> <form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="versions"><button<?= $dir === 'versions' ? ' class="primary"' : '' ?>>Missing versions</button></form> <form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="versioninfo"><button<?= $dir === 'versioninfo' ? ' class="primary"' : '' ?>>Version info</button></form>
      <form method="post" data-busy="Filling in from the sheet… (can take a minute)"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="fill-empty"><button data-confirm="Fill in everything that's empty on the site (games and their versions) with what the sheet has? Nothing the site already has is changed." title="Only empty fields: makers, descriptions, tags, characters, engine, playtime, release date, link, and per version status, date, age, makers and all other sheet info. This also happens by itself for a game when its rows are edited in the sheet.">Fill in empty info (all games)</button></form></td>
      <td class="muted">Games and builds the sheet has and the site not (yet).</td></tr>
    <tr><th>Site → sheet</th><td class="row"><form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="missing-sheet"><button<?= $dir === 'missing-sheet' ? ' class="primary"' : '' ?>>Games only on the site</button></form> <form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="versions-sheet"><button<?= $dir === 'versions-sheet' ? ' class="primary"' : '' ?>>Missing versions in the sheet</button></form></td>
      <td class="muted">Games and versions the site has and the sheet not (added while the sheet wasn't linked, or after a problem): sync them again, chosen per version.</td></tr>
    <tr><th></th><td class="row"><form method="post" data-busy="Writing the ★ in the sheet… (can take a minute)"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="push-recommended"><button data-confirm="Write the site's ★ (recommended version) of every game in the column “recommended” of “source”? Only cells that differ are changed." title="The column “recommended” follows the site by itself after every save; this fills it in once for all games (for example right after adding the column).">Recommended (★) to the sheet</button></form></td>
      <td class="muted">The column “recommended” (yes or empty): the site's ★ per version. It follows the site by itself; this writes it once for all games.</td></tr>
    <tr><th>Check</th><td class="row"><form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="fix"><button<?= $dir === 'fix' ? ' class="primary"' : '' ?>>Fix problems</button></form> <form method="get" data-busy="Getting the sheet… (can take a minute)"><input type="hidden" name="compare" value="descriptions"><button<?= $dir === 'descriptions' ? ' class="primary"' : '' ?>>Different descriptions</button></form></td>
      <td class="muted">Fix problems: what the other lists skip (another name under the same id, a game whose id isn't in the sheet, a value the site can't use). Different descriptions: games whose builds have more than one description in the sheet.</td></tr>
  </table>
<?php if (isset($export['at'])): ?>  <p class="muted">The sheet as it was at <?= h(date('H:i', (int)$export['at'])) ?> (kept 15 minutes) · <a href="<?= h('sheet.php?' . http_build_query(array_merge($_GET, ['fresh' => 1]))) ?>">get it again</a></p>
<?php endif ?>

<?php if ($items !== null && $dir === 'rows'):
    $perPage = $rowPer ? 1 : 25;
    $pages = max(1, (int)ceil(count($items) / $perPage));
    $rowPage = min($rowPage, $pages);
    $shown = array_slice($items, ($rowPage - 1) * $perPage, $perPage);
    $nDiff = array_sum(array_map(fn($it) => count($it['diffs']), $items));
    $here = 'sheet.php?' . http_build_query(array_filter(['compare' => 'rows', 'cols' => $rowKeys, 'empty' => $rowEmpty ? 1 : null, 'newest' => $rowNewest ? 1 : null, 'per' => $rowPer ? 1 : null, 'q' => $rowQ, 'page' => $rowPage > 1 ? $rowPage : null]));
    $pageUrl = fn(int $p) => 'sheet.php?' . http_build_query(array_filter(['compare' => 'rows', 'cols' => $rowKeys, 'empty' => $rowEmpty ? 1 : null, 'newest' => $rowNewest ? 1 : null, 'per' => $rowPer ? 1 : null, 'q' => $rowQ, 'page' => $p > 1 ? $p : null])); ?>
  <form method="get" class="stack rows-filter">
    <input type="hidden" name="compare" value="rows">
    <div class="chips"><?php foreach (SHEET_ROW_KEYS as $k => $name): ?><label class="check"><input type="checkbox" name="cols[]" value="<?= h($k) ?>"<?= in_array($k, $rowKeys, true) ? ' checked' : '' ?>> <?= h($name) ?></label> <?php endforeach ?></div>
    <div class="row"><label class="check"><input type="checkbox" name="newest" value="1"<?= $rowNewest ? ' checked' : '' ?>> Only the newest version of each game</label>
      <label class="check"><input type="checkbox" name="empty" value="1"<?= $rowEmpty ? ' checked' : '' ?>> Also cells that are empty in the sheet</label>
      <label class="check"><input type="checkbox" name="per" value="1"<?= $rowPer ? ' checked' : '' ?>> One game at a time</label>
      <input type="search" name="q" value="<?= h($rowQ) ?>" placeholder="Name or id"> <button>Show</button></div>
  </form>
<?php if (preg_match('/^\d+$/', $rowQ) && ($qGame = find_game($rowQ))): ?>
  <p><a href="games.php?id=<?= h(urlencode($rowQ)) ?>">← Back to #<?= h($rowQ) ?> <?= h((string)$qGame['title']) ?> in the editor</a></p>
<?php endif ?>
  <h3><?= $nDiff ? number_format($nDiff) . ' differences in ' . count($items) . ' games' : 'No differences' . ($rowQ !== '' ? ' for “' . h($rowQ) . '”' : '') ?></h3>
<?php if ($shown): ?>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="apply-rows"><input type="hidden" name="back" value="<?= h($here) ?>">
<?php if ($rowPer && $pages > 1): ?>
    <div class="row rows-per">
      <?php if ($rowPage > 1): ?><a class="button small" href="<?= h($pageUrl($rowPage - 1)) ?>">← Previous game</a><?php endif ?>
      <select data-go aria-label="Go to a game">
<?php foreach ($items as $i => $it): ?>        <option value="<?= h($pageUrl($i + 1)) ?>"<?= $i + 1 === $rowPage ? ' selected' : '' ?>><?= $i + 1 ?>/<?= count($items) ?> · #<?= h($it['id']) ?> <?= h($it['title']) ?> (<?= count($it['diffs']) ?>)</option>
<?php endforeach ?>
      </select>
      <?php if ($rowPage < $pages): ?><a class="button small" href="<?= h($pageUrl($rowPage + 1)) ?>">Next game →</a><?php endif ?>
    </div>
<?php endif ?>
    <div class="row sync-top"><button class="primary" data-confirm="Save the changed boxes (site and sheet)?">Save the changed boxes</button></div>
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
<?php if ($pages > 1 && $rowPer): ?>
    <p class="pager"><?php if ($rowPage > 1): ?><a href="<?= h($pageUrl($rowPage - 1)) ?>">← Previous game</a> <?php endif ?><span class="muted">game <?= $rowPage ?> of <?= $pages ?></span><?php if ($rowPage < $pages): ?> <a href="<?= h($pageUrl($rowPage + 1)) ?>">Next game →</a><?php endif ?></p>
<?php elseif ($pages > 1): ?>
    <p class="pager"><?php for ($p = 1; $p <= $pages; $p++): ?><a href="<?= h($pageUrl($p)) ?>" class="<?= $p === $rowPage ? 'on' : '' ?>"><?= $p ?></a> <?php endfor ?></p>
<?php endif ?>
    <div class="row"><button class="primary" data-confirm="Save the changed boxes (site and sheet)?">Save the changed boxes</button> <span class="muted" data-changed-count></span></div>
    <p class="muted">Change a box (or press → / ← to copy one side to the other) and save: a changed sheet box is written to that cell, a changed site box to the site. Unchanged boxes are left alone. The site: a backup and “Roll back” under Recent changes in Admin → Games. The sheet: a cell is only written when it still holds what is shown here (and File → Version history if you need to go back).</p>
  </form>
<?php endif ?>
<?php elseif ($items !== null && $dir === 'fix'):
    $fixBtn = function (string $do, string $id, string $label, string $extra = '', string $cls = 'small') use ($csrf): string {
        return '<form method="post" class="inline-act"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="do" value="' . h($do) . '"><input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="back" value="fix-' . h($id) . '">' . $extra . '<button class="' . $cls . '">' . $label . '</button></form>';
    };
    // to the game editor's id tools (admin/games.php): change the site's id, or merge
    $idBtn = function (string $from, string $to, bool $onSite) use ($csrf): string {
        if ($onSite) return '<a class="button small" href="games.php?id=' . h($from) . '&amp;merge=' . h($to) . '#merge">Merge #' . h($from) . ' with #' . h($to) . '…</a>';
        return '<form method="post" action="games.php" class="inline-act"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="do" value="id-change"><input type="hidden" name="id" value="' . h($from) . '"><input type="hidden" name="other" value="' . h($to) . '"><input type="hidden" name="sure" value="1"><button class="small" data-confirm="Give the site\'s #' . h($from) . ' the id #' . h($to) . '?">Site #' . h($from) . ' → #' . h($to) . '</button></form>';
    };
    $delBtn = fn(string $id) => '<form method="post" action="games.php" class="inline-act"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="do" value="bulk-delete"><input type="hidden" name="ids[]" value="' . h($id) . '"><input type="hidden" name="sure" value="1"><input type="hidden" name="drop_data" value="1"><button class="small danger" data-confirm="Delete #' . h($id) . ' from the site (the sheet stays as it is)?">Delete from the site</button></form>';
    $sugList = function (array $it) use ($idBtn): string {
        if (!$it['suggest']) return '<span class="muted">no game in the sheet with a name like it</span>';
        $o = [];
        foreach ($it['suggest'] as [$sid, $n, $sc, $on]) $o[] = '<div class="fix-sug">sheet <strong>#' . h($sid) . '</strong> “' . h($n) . '” <span class="muted">' . $sc . '% alike' . ($on ? ', on the site too' : ', not on the site') . '</span> ' . $idBtn($it['id'], $sid, $on) . '</div>';
        return implode('', $o);
    }; ?>
  <h3>Fix problems</h3>
  <p class="muted">What the other lists skip. Nothing changes until you press a button; the site gets a backup (roll back under Recent changes in Admin → Games). The sheet is only changed by “Rename in the sheet”.</p>

  <h4 id="fix-dupes"><?= count($items['dupes']) ?> possible duplicates on the site</h4>
<?php if (!$items['dupes']): ?>  <p class="muted">None.</p><?php else: ?>
  <p class="muted">Two games that are probably one: the same name (also written a bit differently, or the words in another order), or the same archive build in both. Merge them into one (you choose the id and the info), or leave them if they are really two games.</p>
  <table class="list fix-table">
    <tr><th>Game</th><th>Game</th><th>Why</th><th></th></tr>
<?php foreach ($items['dupes'] as $d): $A = $d['a']; $B = $d['b']; $inSheet = fn($g) => isset($export['games'][(string)$g['id']]) ? (sheet_same_game($g, $export['games'][(string)$g['id']]) ? ' <span class="tag tag--accepted">in the sheet</span>' : ' <span class="tag tag--rejected">other name in the sheet</span>') : ' <span class="tag">not in the sheet</span>'; ?>
    <tr><td><a href="games.php?id=<?= h((string)$A['id']) ?>">#<?= h((string)$A['id']) ?></a> <?= h($A['title']) ?><?= !empty($A['hidden']) ? ' <span class="muted">hidden</span>' : '' ?><?= $inSheet($A) ?></td>
      <td><a href="games.php?id=<?= h((string)$B['id']) ?>">#<?= h((string)$B['id']) ?></a> <?= h($B['title']) ?><?= !empty($B['hidden']) ? ' <span class="muted">hidden</span>' : '' ?><?= $inSheet($B) ?></td>
      <td><?= h($d['why']) ?></td>
      <td><a class="button small" href="games.php?id=<?= h((string)$A['id']) ?>&amp;merge=<?= h((string)$B['id']) ?>#merge">Merge…</a></td></tr>
<?php endforeach ?>
  </table>
<?php endif ?>

  <h4 id="fix-names"><?= count($items['names']) ?> games with another name in the sheet under the same id</h4>
<?php if (!$items['names']): ?>  <p class="muted">None.</p><?php else: ?>
  <p class="muted">The same game written differently (a high %): take the sheet's name on the site, link the two names, or rename it in the sheet. Not the same game (a low %): the site has it under a wrong id; the sheet's games with a name like the site's are shown, to change the site's id or merge.</p>
  <table class="list fix-table">
    <tr><th>Id</th><th>On the site</th><th>In the sheet</th><th>Same game?</th><th>Or another game in the sheet</th></tr>
<?php foreach ($items['names'] as $it): ?>
    <tr id="fix-<?= h($it['id']) ?>"><td><a href="games.php?id=<?= h($it['id']) ?>">#<?= h($it['id']) ?></a><?= $it['hidden'] ? '<br><span class="muted">hidden</span>' : '' ?></td>
      <td><?= h($it['title']) ?></td><td><?= h($it['sheet']) ?> <span class="muted">sheet <?= h(sheet_row_list($it['rows'])) ?></span></td>
      <td><span class="tag <?= $it['score'] >= 80 ? 'tag--accepted' : 'tag--rejected' ?>"><?= $it['score'] ?>% alike</span><br>
        <?= $fixBtn('fix-name-site', $it['id'], 'Site takes the sheet\'s name') ?>
        <?= $fixBtn('fix-name-link', $it['id'], 'Link both names') ?>
        <?= $it['taken'] ? '<span class="muted">(the site\'s name is another game in the sheet)</span>' : $fixBtn('fix-name-sheet', $it['id'], 'Rename in the sheet') ?></td>
      <td><?= $sugList($it) ?><div><?= $delBtn($it['id']) ?></div></td></tr>
<?php endforeach ?>
  </table>
<?php endif ?>

  <h4 id="fix-nosheet"><?= count($items['nosheet']) ?> games on the site whose id isn't in the sheet</h4>
<?php if (!$items['nosheet']): ?>  <p class="muted">None.</p><?php else: ?>
  <p class="muted">Added on the site with an id the sheet doesn't have (yet). If the sheet has the game under another id: give the site that id, or merge. A new game: “Games only on the site” adds it to the sheet (only with the sheet's next id). Or delete it from the site.</p>
  <table class="list fix-table">
    <tr><th>Id</th><th>On the site</th><th>In the sheet, with a name like it</th></tr>
<?php foreach ($items['nosheet'] as $it): ?>
    <tr id="fix-<?= h($it['id']) ?>"><td><a href="games.php?id=<?= h($it['id']) ?>">#<?= h($it['id']) ?></a><?= $it['hidden'] ? '<br><span class="muted">hidden</span>' : '' ?></td>
      <td><?= h($it['title']) ?></td><td><?= $sugList($it) ?><div><?= $delBtn($it['id']) ?></div></td></tr>
<?php endforeach ?>
  </table>
<?php endif ?>

  <h4 id="fix-values"><?= count($items['values']) ?> games only in the sheet with a value the site can't use</h4>
<?php if (!$items['values']): ?>  <p class="muted">None.</p><?php else: ?>
  <p class="muted">Per game: what is in the sheet, and a box to type the right value. “Fix in the sheet” writes it in the sheet first (only if the cell still holds what is shown here); with the tick the game is then added to the site too, hidden. Empty a box to clear that cell. Or add it without that value.</p>
<?php foreach ($items['values'] as $it): ?>
  <div class="sync-item" id="fix-<?= h($it['id']) ?>">
    <p class="sync-item__head"><strong>#<?= h($it['id']) ?> <?= h($it['name']) ?></strong> <span class="muted">sheet <?= h($it['rows']) ?></span><br><span class="muted"><?= h($it['error']) ?></span></p>
<?php if ($it['owner']): $o = $it['owner']; ?>
    <div class="fix-owner">
      <p>The sheet gives it the picture folder <strong>s/<?= h($o['folder']) ?></strong>, but on the site that folder is used by <a href="games.php?id=<?= h($o['id']) ?>" target="_blank">#<?= h($o['id']) ?> “<?= h($o['title']) ?>”</a><?= $o['sheet'] !== null ? ' (in the sheet #' . h($o['id']) . ' is “' . h($o['sheet']) . '”)' : ' (#' . h($o['id']) . ' isn\'t in the sheet)' ?>. <span class="tag <?= $o['score'] >= 80 ? 'tag--accepted' : 'tag--open' ?>"><?= $o['score'] ?>% alike</span></p>
<?php if ($o['pics']): ?>      <div class="shots small-shots"><?php foreach ($o['pics'] as $p): ?><img src="<?= h($p) ?>" alt="" loading="lazy"><?php endforeach ?></div><?php endif ?>
<?php $ownerRight = $o['sheet'] !== null && src_name_key((string)$o['sheet']) === src_name_key($o['title']); ?>
      <ul class="muted">
<?php if ($ownerRight): ?>
        <li>#<?= h($o['id']) ?> is right in the sheet too (the same name under its own id). So either this is <strong>the same game twice in the sheet</strong> (then remove or mark the extra rows in the sheet; nothing to add here), or <strong>the “screenshots id” is wrong</strong>: type the right folder below, or empty it.</li>
<?php else: ?>
        <li><strong>The same game</strong> (a high %, the pictures are of this game): the site has it as #<?= h($o['id']) ?>, under a wrong id. <?= $idBtn($o['id'], $it['id'], false) ?> gives it the sheet's id, with its pictures.</li>
        <li><strong>Another game</strong>: the sheet's “screenshots id” is wrong. Type the right folder below (or empty it), or add it without pictures.</li>
<?php endif ?>
      </ul>
    </div>
<?php endif ?>
<?php if ($it['cells']): ?>
    <form method="post" class="stack">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="fix-cells"><input type="hidden" name="id" value="<?= h($it['id']) ?>"><input type="hidden" name="col" value="<?= h($it['col']) ?>"><input type="hidden" name="back" value="fix-<?= h($it['id']) ?>">
      <table class="diff">
        <tr><th>Row</th><th>“<?= h(SRC[$it['col']] ?? $it['col']) ?>” in the sheet now</th><th>Becomes</th></tr>
<?php foreach ($it['cells'] as $c): ?>
        <tr><td>row <?= (int)$c['row'] ?></td><td class="body old"><code><?= h($c['value']) ?></code></td>
          <td><?php if ($it['col'] === 'status'): ?><select name="cell[<?= (int)$c['row'] ?>]"><option value="<?= h($c['value']) ?>">(leave)</option><option value="">(empty)</option><?php foreach (array_keys(SRC_STATUS) as $st): ?><option><?= h($st) ?></option><?php endforeach ?></select>
            <?php else: ?><input name="cell[<?= (int)$c['row'] ?>]" value="<?= h($c['suggest'] !== '' ? $c['suggest'] : $c['value']) ?>" size="50" placeholder="<?= $it['col'] === 'release' ? '2024-05-31, 2024-05 or 2024' : ($it['col'] === 'shots' ? 'a folder number, or empty' : 'https://…') ?>"><?php endif ?></td></tr>
<?php endforeach ?>
      </table>
      <div class="row"><label class="check"><input type="checkbox" name="add" value="1" checked> then add the game to the site (hidden)</label>
        <button class="small primary">Fix in the sheet</button></div>
    </form>
<?php endif ?>
    <div class="row"><?= $it['fixable'] ? $fixBtn('fix-add', $it['id'], 'Add without that value') : '<span class="muted">fix it in the sheet</span>' ?></div>
  </div>
<?php endforeach ?>
<?php endif ?>
<?php elseif ($items !== null && $dir === 'versioninfo'):
    $per = 25;
    $pages = max(1, (int)ceil(count($items) / $per));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $shown = array_slice($items, ($page - 1) * $per, $per); ?>
  <h3>Version info from the sheet: <?= $items ? count($items) . ' games' : 'nothing to take over' ?></h3>
  <p class="muted">Per version (an archive build by its build id, a download elsewhere by its “source link”): what its row in “source” has that the site doesn't have yet, or has otherwise (status, release date, age, creators, type, engine, languages… everything of the row). An empty cell in the sheet changes nothing. Nothing is ticked: tick what you want, or “all on this page”. The site's own version info (Admin → Games → a download → “All sheet info”) is shown on the game page.</p>
  <form method="get" class="row"><input type="hidden" name="compare" value="versioninfo"><input name="find" value="<?= h($find ?? '') ?>" placeholder="Name or #id"><button>Find</button><?php if (($find ?? '') !== ''): ?> <a href="sheet.php?compare=versioninfo">show all</a><?php endif ?></form>
<?php if ($shown): ?>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="apply-version-info"><input type="hidden" name="page" value="<?= $page ?>">
    <div class="row sync-top"><label class="check"><input type="checkbox" data-check-all> all on this page</label> <button class="primary" data-confirm="Put the ticked values of the sheet into these versions on the site?">Take the ticked values from the sheet</button></div>
<?php foreach ($shown as $it): ?>
    <div class="sync-item">
      <label class="check sync-item__head"><input type="checkbox" name="ids[]" value="<?= h($it['id']) ?>" data-game="<?= h($it['id']) ?>">
        <strong>#<?= h($it['id']) ?> <?= h($it['title']) ?></strong> <span class="tag tag--open"><?= h($it['note']) ?></span>
        <?php if ($it['rows'] !== ''): ?><span class="muted">sheet <?= h($it['rows']) ?></span><?php endif ?></label>
      <table class="diff sync-item__table">
        <tr><th>Version · field</th><th>On the site now</th><th>In the sheet</th></tr>
<?php foreach ($it['lines'] as $l): ?>        <tr><td><label class="check"><input type="checkbox" name="vi[<?= h($it['id']) ?>][]" value="<?= h($l[5] . '|' . $l[4]) ?>" data-field-of="<?= h($it['id']) ?>"> <strong><?= h($l[0]) ?></strong> · <?= h($l[1]) ?></label></td>
          <td class="body old"><?= h($l[2] !== '' ? $l[2] : '—') ?></td><td class="body new"><?= nl2br(h($l[3])) ?></td></tr>
<?php endforeach ?>
      </table>
    </div>
<?php endforeach ?>
    <div class="row"><button class="primary" data-confirm="Put the ticked values of the sheet into these versions on the site?">Take the ticked values from the sheet</button></div>
  </form>
<?php if ($pages > 1): ?>
  <p class="pager"><?php for ($p = 1; $p <= $pages; $p++): ?><a href="sheet.php?<?= h(http_build_query(array_filter(['compare' => 'versioninfo', 'find' => $find ?? '', 'page' => $p > 1 ? $p : null]))) ?>" class="<?= $p === $page ? 'on' : '' ?>"><?= $p ?></a> <?php endfor ?></p>
<?php endif ?>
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

    $ok = array_values(array_filter($items, fn($it) => in_array($it['kind'], ['add', 'change', 'builds', 'versions', 'sheetversions'], true)));
    $skip = array_values(array_filter($items, fn($it) => !in_array($it['kind'], ['add', 'change', 'builds', 'versions', 'sheetversions'], true)));
    $toSite = !in_array($dir, ['to-sheet', 'missing-sheet', 'versions-sheet'], true);
    $isNew = in_array($dir, ['missing', 'missing-sheet', 'versions', 'versions-sheet'], true); ?>
  <h3><?= $isNew ? ($dir === 'versions-sheet' ? 'Missing versions in the sheet' : ($dir === 'versions' ? 'Missing versions on the site' : ($toSite ? 'Games only in the sheet' : 'Games only on the site'))) : ($toSite ? 'Sheet → site' : 'Site → sheet') ?>: <?= $ok ? count($ok) . ($dir === 'versions-sheet' ? ' games have versions that aren\'t in the sheet' : ($isNew ? ' games would be added' : ' games would change')) : 'nothing to do' ?></h3>
  <p class="muted"><?= $dir === 'versions-sheet' ? 'Versions (downloads) of the site that have no row in “source” yet: archive builds without a row with their build id, and downloads with a link elsewhere without a row with that link in “source link”. Each ticked version gets a new row right below its game (same name, same id). Older downloads with a link were often put in the sheet without their link: check the hint, and leave those unticked.' : '' ?><?= $isNew && !$toSite && $dir !== 'versions-sheet' ? 'New games get a row at the bottom of “source” (and a row per build); the sheet gives a new row the next id, so they go in order: one that isn\'t ticked stops the ones after it. Below them: games the sheet has, with versions (archive builds) it doesn\'t have yet.' : '' ?><?= $dir === 'missing' ? 'These would be added to the site, hidden to check, with what the sheet has for them.' : '' ?><?= $dir === 'versions' ? 'Builds in the sheet that these games don\'t have as a download on the site yet. Only these downloads are added; the rest of the game stays as it is.' : '' ?><?= $isNew ? '' : ($toSite ? 'What the site would get from the sheet. A line with ＋/− shows what is added or taken out.' : 'What the sheet would get from the site, and in which rows of “source”.') ?></p>
<?php if (in_array($dir, ['missing', 'versions', 'versions-sheet'], true)): ?>
  <form method="get" class="search">
    <input type="hidden" name="compare" value="<?= h($dir) ?>">
    <input name="find" value="<?= h($find ?? '') ?>" placeholder="Name or id">
    <button>Find</button>
    <span class="muted">The game added to the sheet last is on top. Nothing is ticked: tick what you want to add.<?= ($only ?? '') !== '' || ($find ?? '') !== '' ? ' · <a href="sheet.php?compare=' . h($dir) . '">show all</a>' : '' ?></span>
  </form>
<?php endif ?>
<?php if ($skip): ?>
  <details class="panel sync-skip">
    <summary><strong><?= count($skip) ?> games are skipped</strong> <span class="muted">(another name under the same id, or a value the site can't use)</span> · <a href="sheet.php?compare=fix">fix them →</a></summary>
    <ul>
<?php foreach ($skip as $it): ?>      <li><strong>#<?= h($it['id']) ?></strong> <?= h($it['title']) ?>: <?= h($it['note']) ?></li>
<?php endforeach ?>
    </ul>
  </details>
<?php endif ?>
<?php if ($ok): ?>
  <form method="post" class="stack">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="<?= $isNew ? ($dir === 'versions-sheet' ? 'apply-sheet-versions' : ($dir === 'versions' ? 'apply-versions' : ($toSite ? 'apply-missing' : 'apply-missing-sheet'))) : ($toSite ? 'apply-to-site' : 'apply-to-sheet') ?>">
<?php if (($only ?? '') !== ''): ?>    <input type="hidden" name="back" value="<?= h($only) ?>">
<?php endif ?>
<?php $preTick = !in_array($dir, ['missing', 'versions', 'versions-sheet'], true) || ($only ?? '') !== ''; // from the sheet: nothing ticked beforehand (check each one) ?>
    <label class="check"><input type="checkbox" data-check-all<?= $preTick ? ' checked' : '' ?>> Tick all <?= count($ok) ?></label>
    <div class="row sync-top"><button class="primary" data-confirm="Change the ticked games <?= $toSite ? 'on the site' : 'in the sheet' ?>?"><?= $isNew ? ($dir === 'versions' ? 'Add the ticked versions to the site' : ($toSite ? 'Add the ticked games to the site' : 'Add the ticked games to the sheet')) : ($toSite ? 'Take the ticked games from the sheet' : 'Send the ticked games to the sheet') ?></button></div>
<?php foreach ($ok as $it): ?>
    <div class="sync-item">
      <label class="check sync-item__head"><input type="checkbox" name="ids[]" value="<?= h(($it['kind'] === 'builds' ? 'b' : '') . $it['id']) ?>" data-game="<?= h($it['id']) ?>"<?= $preTick ? ' checked' : '' ?>>
        <strong>#<?= h($it['id']) ?> <?= h($it['title']) ?></strong>
        <span class="tag <?= $it['kind'] === 'add' ? 'tag--accepted' : 'tag--open' ?>"><?= $it['kind'] === 'add' ? ($toSite ? 'new on the site' : 'new in the sheet') : (in_array($it['kind'], ['builds', 'versions', 'sheetversions'], true) ? h($it['note']) : 'changes') ?></span>
        <?php if (($it['rows'] ?? '') !== ''): ?><span class="muted">sheet <?= h($it['rows']) ?></span><?php endif ?></label>
<?php if ($it['kind'] === 'sheetversions'): ?>
      <table class="diff sync-item__table">
<?php foreach ($it['new'] as $v): ?>        <tr><td><label class="check"><input type="checkbox" name="v[<?= h($it['id']) ?>][]" value="<?= h($v['key']) ?>" data-field-of="<?= h($it['id']) ?>"<?= $preTick && $v['hint'] === '' ? ' checked' : '' ?>> <strong><?= h($v['label']) ?></strong></label><?php if ($v['hint'] !== ''): ?><br><span class="muted">⚠ <?= h($v['hint']) ?></span><?php endif ?></td><td class="body new">a new row below the game</td></tr>
<?php endforeach ?>
      </table>
<?php elseif ($it['kind'] === 'versions'): ?>
      <table class="diff sync-item__table">
<?php $dlUrls = array_map(fn($d) => (string)$d['url'], array_filter($it['new'], fn($d) => $d['buttonText'] !== 'Play'));
      foreach ($it['new'] as $d):
        // a "Play" link goes with its download; shown by itself only when the site has that download already
        $isPlay = $d['buttonText'] === 'Play';
        if ($isPlay && preg_match('#g\?id=(\d+)$#', (string)$d['url'], $pm) && in_array('https://games.mare.by/' . $pm[1], $dlUrls, true)) continue; ?>        <tr><td><label class="check"><input type="checkbox" name="v[<?= h($it['id']) ?>][]" value="<?= h($d['url']) ?>" data-field-of="<?= h($it['id']) ?>"<?= $preTick ? ' checked' : '' ?>> <strong><?= $isPlay ? 'Play link' . ($d['version'] !== '' ? ' ' . h($d['version']) : '') : h(trim($d['label'] . ' ' . $d['version']) ?: 'Download') ?></strong></label></td><td class="body new"><?= h($d['url']) ?></td></tr>
<?php endforeach ?>
      </table>
<?php elseif (in_array($it['kind'], ['add', 'builds', 'versions'], true) && $isNew): ?>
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
<script src="admin.js?v=40"></script>
<script src="sheet.js?v=2"></script>
</body></html>
