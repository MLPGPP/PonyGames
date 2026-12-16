<?php
/**
 * Admin: the log. What changed on the site (content_log: games, mods,
 * resources… with who did it, also "Google Sheet" for edits from the sheet),
 * what the site sent to the Google Sheet, and what came from the sheet and
 * what the site did with it, refusals included (sheet_log, inc/sheet_sync.php).
 * Newest first.
 */

declare(strict_types=1);
require __DIR__ . '/../inc/content.php';
require __DIR__ . '/../inc/admin_ui.php';

$csrf = admin_require();
const LOG_VIEWS = ['all' => 'Everything', 'site' => 'On the site', 'to' => 'Site → sheet', 'from' => 'Sheet → site', 'problems' => 'Problems only'];
$view = isset(LOG_VIEWS[$_GET['view'] ?? '']) ? (string)$_GET['view'] : 'all';
$q = trim((string)($_GET['q'] ?? ''));
$before = max(0, (int)($_GET['before'] ?? 0)); // older page: everything before this time
$per = 150;

$rows = [];
$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
$timeWhere = $before ? ' AND created_at < ' . $before : '';
// changes on the site (also the ones that came from the sheet)
if (in_array($view, ['all', 'site', 'from'], true)) {
    $sql = 'SELECT created_at, file, what, who FROM content_log WHERE 1' . $timeWhere
        . ($view === 'from' ? " AND (who LIKE 'Google Sheet%' OR what LIKE 'Sheet:%')" : '')
        . ($q !== '' ? " AND (what LIKE :q ESCAPE '\\' OR who LIKE :q ESCAPE '\\')" : '')
        . ' ORDER BY id DESC LIMIT ' . $per;
    $st = db()->prepare($sql);
    $st->execute($q !== '' ? [':q' => $like] : []);
    foreach ($st->fetchAll() as $r) {
        $fromSheet = str_starts_with((string)$r['who'], 'Google Sheet') || str_starts_with((string)$r['what'], 'Sheet:');
        $rows[] = ['at' => (int)$r['created_at'], 'kind' => 'site', 'label' => 'Saved · ' . $r['file'] . ($fromSheet ? ' (from the sheet)' : ''),
            'who' => (string)$r['who'], 'what' => (string)$r['what'], 'ok' => true, 'detail' => ''];
    }
}
// to and from the sheet
if ($view !== 'site') {
    $sql = 'SELECT * FROM sheet_log WHERE 1' . $timeWhere
        . ($view === 'to' ? " AND dir = 'to'" : '') . ($view === 'from' ? " AND dir = 'from'" : '') . ($view === 'problems' ? ' AND ok = 0' : '')
        . ($q !== '' ? " AND (what LIKE :q ESCAPE '\\' OR detail LIKE :q ESCAPE '\\' OR who LIKE :q ESCAPE '\\')" : '')
        . ' ORDER BY id DESC LIMIT ' . $per;
    try {
        $st = db()->prepare($sql);
        $st->execute($q !== '' ? [':q' => $like] : []);
        foreach ($st->fetchAll() as $r) {
            $label = $r['dir'] === 'to'
                ? ['changes' => 'Site → sheet', 'setCells' => 'Site → sheet (compare tool)', 'cancel' => 'Site → sheet: cancelled'][$r['action']] ?? 'Site → sheet · ' . $r['action']
                : 'Sheet → site' . ($r['action'] === 'mods' ? ' (mods)' : '');
            $rows[] = ['at' => (int)$r['created_at'], 'kind' => $r['dir'], 'label' => $label, 'who' => (string)$r['who'],
                'what' => (string)$r['what'], 'ok' => (bool)$r['ok'], 'detail' => (string)$r['detail']];
        }
    } catch (Throwable $e) {
        // the table comes with the next database update (inc/bootstrap.php)
    }
}
usort($rows, fn($a, $b) => $b['at'] <=> $a['at']);
$rows = array_slice($rows, 0, $per);
$older = count($rows) === $per ? end($rows)['at'] : 0;
$link = fn(array $p) => 'log.php?' . http_build_query(array_filter(['view' => $view === 'all' ? '' : $view, 'q' => $q] + $p));

admin_head('Log');
admin_nav('log');
?>
<main>
  <h2>Log</h2>
  <p class="tabs">
<?php foreach (LOG_VIEWS as $k => $l): ?>
    <a href="log.php?<?= h(http_build_query(array_filter(['view' => $k === 'all' ? '' : $k, 'q' => $q]))) ?>" class="<?= $view === $k ? 'on' : '' ?>"><?= h($l) ?></a>
<?php endforeach ?>
  </p>
  <form method="get" class="search">
    <?php if ($view !== 'all'): ?><input type="hidden" name="view" value="<?= h($view) ?>"><?php endif ?>
    <input name="q" value="<?= h($q) ?>" placeholder="Game id (#1774), name, person or error">
    <button>Search</button>
    <span class="muted">Newest first<?= $before ? ' · before ' . h(date('M j, H:i', $before)) . ' · <a href="' . h($link([])) . '">back to now</a>' : '' ?></span>
  </form>
  <p class="muted">“Saved” is every change to the site's files (with a backup: roll back under Recent changes in Games, Mods…). “Site → sheet” is what the site sent to the Google Sheet, “Sheet → site” an edit in the sheet and what the site did with it, also when it refused (then the cell in the sheet has a note).</p>
<?php if (!$rows): ?>
  <p class="muted">Nothing<?= $q !== '' ? ' found' : ' yet' ?>.</p>
<?php else: ?>
  <table class="list log">
    <tr><th>When</th><th>What</th><th>By</th><th>Details</th></tr>
<?php $day = ''; foreach ($rows as $r): $d = date('l j F Y', $r['at']); if ($d !== $day): $day = $d; ?>
    <tr class="log__day"><th colspan="4"><?= h($d) ?></th></tr>
<?php endif ?>
    <tr class="<?= $r['ok'] ? '' : 'log--problem' ?>">
      <td class="nowrap"><?= h(date('H:i:s', $r['at'])) ?></td>
      <td class="nowrap"><span class="tag <?= $r['ok'] ? ($r['kind'] === 'site' ? '' : 'tag--accepted') : 'tag--rejected' ?>"><?= h($r['label']) ?></span><?= $r['ok'] ? '' : '<br><strong>not done</strong>' ?></td>
      <td><?= h($r['who']) ?></td>
      <td><?= h($r['what']) ?><?php if ($r['detail'] !== ''): ?><div class="log__detail"><?= nl2br(h($r['detail'])) ?></div><?php endif ?></td>
    </tr>
<?php endforeach ?>
  </table>
<?php if ($older): ?>
  <p><a href="<?= h($link(['before' => $older])) ?>">Older →</a></p>
<?php endif ?>
<?php endif ?>
</main>
</body></html>
