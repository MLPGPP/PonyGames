<?php
/**
 * Pony mods for normal games:
 *   /mods          every game that has pony mods (mods.php)
 *   /mods/<base>   the mods for one game (mods.php?base=<slug>)
 * The mods themselves: data/mods.json (inc/mods.php); a mod's page: mod.php.
 */

declare(strict_types=1);
require __DIR__ . '/inc/auth.php';
require __DIR__ . '/inc/mods.php';
require __DIR__ . '/inc/layout.php';

$bases = mod_bases();
$slug = (string)($_GET['base'] ?? '');
// /mods/<game> when the server's rewrite rule didn't pass it on (see deploy/nginx-ponygames.conf)
if ($slug === '' && preg_match('#^/mods/([a-z0-9-]+)/?$#', (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), $um)) $slug = $um[1];
$base = $slug !== '' ? ($bases[$slug] ?? null) : null;
if ($slug !== '' && !$base) http_response_code(404);

/** A game with pony mods as a card; it's shown when one of its mods passes the filters */
function base_card(array $b): string
{
    $n = count($b['mods']);
    $item = ['title' => $b['name'], 'count' => $n, 'added' => (string)($b['mods'][0]['dateAdded'] ?? ''),
        'search' => mb_strtolower($b['name']), 'mods' => array_map('mod_filter_data', $b['mods'])];
    return '<article class="card card--base" data-item="' . h(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">'
        . '<div class="card__thumb-wrap"><img class="card__thumb" src="' . h($b['image']) . '" alt="" loading="lazy" /><span class="card__badge" data-mod-count>' . $n . ' mod' . ($n === 1 ? '' : 's') . '</span></div>'
        . '<div class="card__body"><h2 class="card__title"><a class="card__link" href="' . h(mod_base_path($b['slug'])) . '">' . h($b['name']) . '</a></h2>'
        . '<p class="card__author">' . h(implode(', ', array_map(fn($m) => (string)$m['title'], array_slice($b['mods'], 0, 3)))) . ($n > 3 ? ' and ' . ($n - 3) . ' more' : '') . '</p>'
        . ($b['info']['price'] !== '' ? '<div class="card__tags"><span class="tag base-price base-price--' . h($b['info']['price']) . '">Game: ' . h(BASE_PRICES[$b['info']['price']]) . '</span></div>' : '')
        . '</div></article>';
}

$mods = $base ? $base['mods'] : array_merge(...array_values(array_map(fn($b) => $b['mods'], $bases)) ?: [[]]);
usort($mods, fn($x, $y) => strcmp((string)($y['dateAdded'] ?? ''), (string)($x['dateAdded'] ?? '')) ?: (int)$y['id'] <=> (int)$x['id']);

if ($base) {
    render_page_start('Pony mods for ' . $base['name'], 'games', 'Pony mods for ' . $base['name'] . ': ' . count($base['mods']) . ' mod' . (count($base['mods']) === 1 ? '' : 's') . ' that bring ponies into the game.', false, [
        'canonical' => mod_base_path($base['slug'])
    ]);
} else {
    render_page_start($slug !== '' ? 'Game not found' : 'Pony mods', 'games', 'Pony mods for normal games: find the mods that bring ponies into the games you already play.', $slug !== '', [
        'canonical' => '/mods'
    ]);
}
// the filters: on /mods they pick the games that have a mod like that
$facets = ['os' => 'Platform', 'platform' => 'Get it on', 'requires' => 'Requires', 'status' => 'Status'];
if (!$base) $facets['baseprice'] = 'Game price'; // what the game itself costs (admin → Mods → Games)
if ($base) $facets['version'] = 'Game version';
$facets['tags'] = 'Tags';
$open = ['os', 'platform', 'requires'];
?>
  <main class="container mods-page">
<?php if ($slug !== '' && !$base): ?>
    <div class="games-empty games-empty--friendly game-404">
      <img class="games-empty__mascot" src="/assets/mascot-head.png" alt="" width="120" height="157" />
      <h1 class="games-empty__title">No pony mods here!</h1>
      <p class="games-empty__text">We don't know pony mods for this game (yet).</p>
      <div class="games-empty__actions"><a class="btn btn--accent" href="/mods">All games with pony mods</a></div>
    </div>
<?php else: ?>
    <form id="mods-filter" class="games-page" role="search" aria-label="<?= $base ? 'Search and filter mods' : 'Search and filter games with pony mods' ?>" data-mods-page data-kind="<?= $base ? 'mods' : 'games' ?>"<?= filter_prefs_attr() ?>>

      <!-- ===================== FILTER PANEL (js/mods.js) ===================== -->
      <aside id="mods-filter-panel" class="gf" aria-labelledby="gf-title">
        <div class="gf__head">
          <h2 id="gf-title" class="gf__title">Filters</h2>
          <div class="gf__head-actions">
            <button type="button" data-mods-clear class="gf__clear" hidden>Clear all</button>
            <button type="button" data-mods-close class="gf__close" aria-label="Close filters">&times;</button>
          </div>
        </div>
        <div class="gf__toggles">
          <label class="nsfw-toggle">
            <input type="checkbox" data-mods-nsfw<?= !isset($_GET['nsfw']) && !empty(user_filter_prefs()['nsfw']) ? ' checked' : '' ?> />
            <span class="nsfw-toggle__label">Show NSFW</span>
            <span class="nsfw-toggle__track"></span>
          </label>
          <label class="nsfw-toggle">
            <input type="checkbox" data-mods-gore<?= !isset($_GET['gore']) && !empty(user_filter_prefs()['gore']) ? ' checked' : '' ?> />
            <span class="nsfw-toggle__label">Show Gore</span>
            <span class="nsfw-toggle__track"></span>
          </label>
        </div>
<?php if (!$base): ?>
        <p class="gf__hint">Shows the games that have a mod like that.</p>
<?php endif; ?>
<?php foreach ($facets as $key => $label): ?>
        <details class="gf__group" data-facet="<?= $key ?>"<?= in_array($key, $open, true) || ($base && $key === 'version') ? ' open' : '' ?>>
          <summary><?= h($label) ?> <span class="gf__group-count" hidden></span></summary>
          <div class="gf__options" data-options="<?= $key ?>" data-label="<?= h($label) ?>"<?= $key === 'os' ? ' data-order="' . h(json_encode(array_values(MOD_OS))) . '"' : '' ?>></div>
        </details>
<?php endforeach; ?>
        <div class="gf__apply">
          <button type="button" data-mods-apply class="btn btn--accent"><?= $base ? 'Show mods' : 'Show games' ?></button>
        </div>
      </aside>
      <div class="gf-backdrop" data-mods-backdrop aria-hidden="true"></div>

      <!-- ===================== RESULTS ===================== -->
      <div class="games-main">
<?php if ($base): ?>
        <nav class="breadcrumb" aria-label="Breadcrumb">
          <a href="/mods">Mods</a><span aria-hidden="true">›</span>
          <span aria-current="page"><?= h($base['name']) ?></span>
        </nav>
<?php endif; ?>
        <div class="games-head">
          <h1 class="page-title"><?= $base ? 'Pony mods for ' . h($base['name']) : 'Pony mods' ?></h1>
<?php if ($base): ?>
          <p class="games-head__sub"><span data-mods-count><?= count($mods) ?> mod<?= count($mods) === 1 ? '' : 's' ?></span> · Mods that bring ponies into <?= h($base['name']) ?><?php if ($base['game']): ?> · <a href="<?= h(game_path($base['game'])) ?>">The game's page on Pony Games</a><?php endif ?> · <a href="/submit?mod&amp;base=<?= h(urlencode($base['name'])) ?>">Add a mod</a></p>
          <?= mod_base_box($base['name'], $base['info']) ?>
<?php else: ?>
          <p class="games-head__sub"><?= count($mods) ?> mod<?= count($mods) === 1 ? '' : 's' ?> for <span data-mods-count><?= count($bases) ?> game<?= count($bases) === 1 ? '' : 's' ?></span> · Mods that bring ponies into games you already know · <a href="/submit?mod">Add a mod</a></p>
<?php endif; ?>
        </div>

        <div class="games-toolbar">
          <div class="games-search">
            <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"></circle><path d="M20 20l-3.5-3.5"></path></svg>
            <label for="filter-search" class="visually-hidden"><?= $base ? 'Search mods' : 'Search games and mods' ?></label>
            <input id="filter-search" type="search" placeholder="<?= $base ? 'Search by title, maker, tag…' : 'Search a game or a mod…' ?>" autocomplete="off" data-mods-search />
          </div>
          <button type="button" data-mods-open class="btn btn--accent filters-open" aria-controls="mods-filter-panel" aria-expanded="false">Filters <span data-mods-open-count class="filters-open__count" hidden></span></button>
          <label for="mods-sort" class="visually-hidden">Sort by</label>
          <select id="mods-sort" class="games-select" data-mods-sort>
<?php if ($base): ?>
            <option value="newest">Newest added</option>
            <option value="oldest">Oldest added</option>
            <option value="az">A → Z</option>
            <option value="za">Z → A</option>
            <option value="release-newest">Release date (newest)</option>
            <option value="release-oldest">Release date (oldest)</option>
<?php else: ?>
            <option value="most">Most mods</option>
            <option value="az">A → Z</option>
            <option value="newest">Newest mod</option>
<?php endif; ?>
          </select>
        </div>

        <div class="active-chips" data-mods-chips aria-label="Active filters"></div>

<?php if (!$mods): ?>
        <div class="games-empty games-empty--friendly">
          <img class="games-empty__mascot" src="/assets/mascot-head.png" alt="" width="120" height="157" />
          <p class="games-empty__text">No mods here yet. They're on their way!</p>
        </div>
<?php else: ?>
        <div class="card-grid mods-grid" data-mods-grid>
<?php if ($base) { foreach ($mods as $m) echo '          ' . mod_card($m) . "\n"; } else { foreach ($bases as $b) echo '          ' . base_card($b) . "\n"; } ?>
        </div>
        <div class="games-empty games-empty--friendly" data-mods-empty hidden>
          <img class="games-empty__mascot" src="/assets/mascot-head.png" alt="" width="120" height="157" />
          <p class="games-empty__text"><?= $base ? 'No mods match these filters.' : 'No game has a mod like that (yet).' ?></p>
          <div class="games-empty__actions"><button type="button" class="btn btn--accent" data-mods-clear>Clear the filters</button></div>
        </div>
<?php endif; ?>
      </div>
    </form>
<?php endif; ?>
  </main>
<?php render_page_end(['/js/mods.js']); ?>
