<?php
/**
 * A mod's page: /mod/<id>-<slug>  (also mod.php?id=<id>)
 * Same layout as a game's page (game.php): pictures, facts, downloads, description.
 * The mods are in data/mods.json (inc/mods.php). Likes, bookmarks, reviews,
 * the discussion, reports and click counts work as for games, under the
 * community id "m<id>" (community_items(), inc/community_view.php).
 */

declare(strict_types=1);
require __DIR__ . '/inc/auth.php';
require __DIR__ . '/inc/mods.php';
require_once __DIR__ . '/inc/submissions.php'; // video_entry()
require __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/community_view.php';

$me = current_user();
$canAct = $me && user_verified($me); // logged in with a confirmed email (when that's required)

$id = (string)($_GET['id'] ?? '');
if ($id === '' && isset($_GET['slug']) && preg_match('/^(\d+)/', (string)$_GET['slug'], $mm)) $id = $mm[1];
// /mod/<id>-<title> when the server's rewrite rule didn't pass it on (see deploy/nginx-ponygames.conf)
if ($id === '' && preg_match('#^/mod/(\d+)#', (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), $mm)) $id = $mm[1];
$mod = $id !== '' ? find_public_mod($id) : null; // hidden mods: 404

if ($mod) {
    // one URL per mod: old or misspelled slugs go to the real one
    $path = mod_path($mod);
    if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== $path) {
        header('Location: ' . $path, true, 301);
        exit;
    }
}

if (!$mod) {
    http_response_code(404);
    render_page_start('Mod not found', 'games', '', true);
    ?>
  <main class="container game-page">
    <div class="games-empty games-empty--friendly game-404">
      <img class="games-empty__mascot" src="/assets/mascot-head.png" alt="" width="120" height="157" />
      <h1 class="games-empty__title">No pony found here!</h1>
      <p class="games-empty__text">This mod doesn't exist (anymore). Maybe it trotted off to another page.</p>
      <div class="games-empty__actions"><a class="btn btn--accent" href="/mods">Browse all pony mods</a></div>
    </div>
  </main>
<?php
    render_page_end();
    exit;
}

$title = (string)$mod['title'];
$baseName = trim((string)($mod['base'] ?? '')) ?: 'Other games';
$authors = game_authors($mod);
$nsfw = is_nsfw($mod);
$images = mod_images($mod);
$videos = [];
foreach ((array)($mod['videos'] ?? []) as $vu) if (is_string($vu) && ($ve = video_entry($vu)) !== null) $videos[] = $ve;
$videos = array_values(array_unique($videos, SORT_REGULAR));
$slideCount = count($images) + count($videos);
$description = trim((string)($mod['fullDescription'] ?? ''));
$install = trim((string)($mod['install'] ?? ''));
$short = trim((string)($mod['shortDescription'] ?? ''));
$tags = array_filter((array)($mod['tags'] ?? []), 'is_array');

$facts = [];
$facts['For'] = '<a href="' . h(mod_base_path($baseName)) . '">' . h($baseName) . '</a>';
if ($ponyGame = mod_base_game($baseName)) $facts['Game page'] = '<a href="' . h(game_path($ponyGame)) . '">' . h((string)$ponyGame['title']) . '</a> <span class="muted">(pony game)</span>';
if (trim((string)($mod['gameVersion'] ?? '')) !== '') $facts['Game version'] = h((string)$mod['gameVersion']);
if (trim((string)($mod['requires'] ?? '')) !== '') $facts['Requires'] = h((string)$mod['requires']);
if (isset(MOD_STATUSES[$mod['status'] ?? ''])) $facts['Status'] = h(MOD_STATUSES[$mod['status']]);
if (isset(MOD_DISTRIBUTING[$mod['distributing'] ?? ''])) $facts['Price'] = h(MOD_DISTRIBUTING[$mod['distributing']]);
if ($pl = mod_platforms($mod)) $facts['Platforms'] = h(implode(', ', platforms_sorted($pl)));
if (!empty($mod['characters'])) $facts['Characters'] = h(implode(', ', (array)$mod['characters']));
if (($r = release_text((string)($mod['releaseDate'] ?? ''))) !== '') $facts['Released'] = h($r);
if (($a = release_text((string)($mod['dateAdded'] ?? ''))) !== '') $facts['Added'] = h($a);

// the buttons: the downloads in the admin's order, then the maker's page
$entries = [];
foreach ((array)($mod['downloads'] ?? []) as $d) if (empty($d['hidden']) && ($d['url'] ?? '') !== ($mod['url'] ?? '')) $entries[] = $d;
if (!empty($mod['url'])) $entries[] = ['label' => 'Made by', 'url' => $mod['url'], 'type' => 'source', 'buttonText' => 'Mod website', '_site' => true];
$btnText = ['source' => 'Mod page', 'web' => 'Play', 'download' => 'Download'];

// the community part, as for a game
$cid = 'm' . $mod['id'];
$item = community_items()[$cid];
$summary = community_summary($cid);
$posts = community_posts($cid, $me);
// downloads: counted here (clicks on its download links), on top of the archive's count from before (download_baselines())
require_once __DIR__ . '/inc/archive_counts.php';
$dl = (int)($summary['downloads'] ?? 0);
$pl = (int)($summary['plays'] ?? 0);

render_page_start($title . ' (' . $baseName . ' mod)', 'games', $short !== '' ? $short : mb_substr($description, 0, 155), false, [
    'canonical' => mod_path($mod)
]);
?>
  <main class="container game-page">
    <nav class="breadcrumb" aria-label="Breadcrumb">
      <a href="/mods">Mods</a><span aria-hidden="true">›</span>
      <a href="<?= h(mod_base_path($baseName)) ?>"><?= h($baseName) ?></a><span aria-hidden="true">›</span>
      <span aria-current="page"><?= h($title) ?></span>
    </nav>

    <article class="game game--mod" data-game-id="<?= h($cid) ?>" data-game-title="<?= h($title) ?>">
      <div class="game__layout">
        <section class="gallery<?= $nsfw ? ' gallery--nsfw' : '' ?>" aria-label="Screenshots">
          <div class="gallery__main">
<?php foreach ($images as $i => $src): ?>
            <img class="gallery__slide" src="<?= h($src) ?>" alt="<?= h($title) ?> screenshot <?= $i + 1 ?>"<?= $i ? ' hidden loading="lazy"' : '' ?> />
<?php endforeach; ?>
<?php foreach ($videos as $vi => $ve): $n = count($images) + $vi; $vlabel = 'Play video ' . ($vi + 1) . ': ' . $title; ?>
<?php if (isset($ve['file'])): ?>
            <div class="gallery__slide gallery__video gallery__video--file"<?= $n ? ' hidden' : '' ?>>
              <video class="video-file" src="<?= h($ve['file']) ?>" controls playsinline preload="<?= $n ? 'none' : 'metadata' ?>" aria-label="<?= h('Video ' . ($vi + 1) . ': ' . $title) ?>"></video>
            </div>
<?php else: $vid = $ve['youtube']; ?>
            <div class="gallery__slide gallery__video" data-yt="<?= h($vid) ?>" data-yt-label="<?= h($vlabel) ?>"<?= $n ? ' hidden' : '' ?>>
              <button type="button" class="video-cover" data-yt-start="<?= h($vid) ?>" aria-label="<?= h($vlabel) ?>"><img src="https://i.ytimg.com/vi/<?= h($vid) ?>/hqdefault.jpg" alt="" loading="lazy" referrerpolicy="no-referrer" /><span class="video-cover__play" aria-hidden="true">▶</span></button>
            </div>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($nsfw): ?>
            <button type="button" class="gallery__reveal">🔞 Contains mature content. Click to show images</button>
<?php endif; ?>
<?php if ($slideCount > 1): ?>
            <button type="button" class="gallery__nav gallery__nav--prev" aria-label="Previous screenshot">‹</button>
            <button type="button" class="gallery__nav gallery__nav--next" aria-label="Next screenshot">›</button>
<?php endif; ?>
          </div>
<?php if ($slideCount > 1): ?>
          <div class="gallery__thumbs">
<?php foreach ($images as $i => $src): ?>
            <button type="button" class="gallery__thumb<?= $i ? '' : ' is-active' ?>" data-index="<?= $i ?>" aria-label="Show screenshot <?= $i + 1 ?>"><img src="<?= h($src) ?>" alt="" loading="lazy" /></button>
<?php endforeach; ?>
<?php foreach ($videos as $vi => $ve): $n = count($images) + $vi; ?>
            <button type="button" class="gallery__thumb gallery__thumb--video<?= isset($ve['file']) ? ' gallery__thumb--file' : '' ?>" data-index="<?= $n ?>" aria-label="Show video <?= $vi + 1 ?>"><?php if (isset($ve['youtube'])): ?><img src="https://i.ytimg.com/vi/<?= h($ve['youtube']) ?>/mqdefault.jpg" alt="" loading="lazy" referrerpolicy="no-referrer" /><?php endif; ?></button>
<?php endforeach; ?>
          </div>
<?php endif; ?>
        </section>

        <aside class="game__info">
          <div class="game__badges">
            <a class="status-badge status-badge--mod" href="<?= h(mod_base_path($baseName)) ?>"><?= h($baseName) ?> mod</a>
<?php if (isset(pending_game_edits()[$cid])): ?>
            <span class="pending-badge" title="Someone suggested a change to this mod. A moderator will check it soon."><span aria-hidden="true">⏳</span> Change under review</span>
<?php endif; ?>
            <span class="game__tools">
              <a class="icon-btn" href="/submit?mod-fix=<?= (int)$mod['id'] ?>" title="Suggest a correction" aria-label="Suggest a correction">
                <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
              </a>
              <button type="button" class="icon-btn icon-btn--report" data-report-game title="Report a problem with this mod" aria-label="Report a problem with this mod">
                <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 22V4m0 0h13l-2 4 2 4H4"/></svg>
              </button>
            </span>
          </div>
          <h1 class="game__title"><?= h($title) ?></h1>
<?php if ($authors): ?>
          <p class="game__authors">by <?= h(implode(', ', $authors)) ?></p>
<?php endif; ?>
<?php if ($summary['reviews'] > 0): ?>
          <a class="game__rating" href="#reviews"><?= stars((float)$summary['rating']) ?> <strong><?= h(number_format((float)$summary['rating'], 1)) ?></strong> <span>(<?= $summary['reviews'] ?> review<?= $summary['reviews'] === 1 ? '' : 's' ?>)</span></a>
<?php endif; ?>

          <div class="game__actions">
            <button type="button" class="action-btn action-btn--like" aria-pressed="false" data-like<?= $canAct ? '' : ' data-login-required' ?>>
              <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l1 1.1L12 21l7.8-7.6 1-1.1a5.5 5.5 0 0 0 0-7.7z"/></svg>
              <span class="action-btn__label">Like</span> <span class="action-btn__count" data-like-count><?= $summary['likes'] ?></span>
            </button>
            <button type="button" class="action-btn action-btn--bookmark" aria-pressed="false" data-bookmark<?= $canAct ? '' : ' data-login-required' ?>>
              <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>
              <span class="action-btn__label">Bookmark</span> <span class="action-btn__count" data-bookmark-count title="Members who bookmarked this mod"><?= (int)($summary['bookmarks'] ?? 0) ?></span>
            </button>
            <button type="button" class="action-btn action-btn--share" data-share data-share-url="<?= h(mod_path($mod)) ?>" data-share-title="<?= h($title) ?>">
              <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 13.5l6.8 4M15.4 6.5l-6.8 4"/></svg>
              <span class="action-btn__label">Share</span>
            </button>
          </div>
<?php if (!$me): ?>
          <p class="game__login-hint" data-login-hint hidden>
            <a href="/login?next=<?= h(urlencode(mod_path($mod))) ?>">Log in</a> or <a href="/login?tab=signup&amp;next=<?= h(urlencode(mod_path($mod))) ?>">create an account</a> to like and bookmark mods.
          </p>
<?php elseif (!$canAct): ?>
          <p class="game__login-hint" data-login-hint hidden>
            Confirm your email address first: click the link in the email we sent you. <a href="/account?tab=settings">Send it again</a>
          </p>
<?php endif; ?>
          <dl class="game__facts">
<?php foreach ($facts as $k => $v): ?>
            <div><dt><?= h($k) ?></dt><dd><?= $v ?></dd></div>
<?php endforeach; ?>
          </dl>
          <?= mod_base_box($baseName, mod_base_info($baseName), true) /* the game itself: price, where to get it */ ?>
<?php if ($tags): ?>
          <ul class="game__tags" aria-label="Tags">
<?php foreach ($tags as $t): ?>
            <li><span class="tag tag--<?= h(tag_type($t)) ?>"><?= h((string)$t['label']) ?></span></li>
<?php endforeach; ?>
          </ul>
<?php endif; ?>
          <p class="game__counters"<?= $dl + $pl ? '' : ' hidden' ?>>
            <span title="Downloads: clicks on its download links (once per visitor per day), with the archive's count from before the site counted them"<?= $dl ? '' : ' hidden' ?>><svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0l-5-5m5 5l5-5M4 21h16"/></svg> <b data-click-count="download"><?= number_format($dl) ?></b> download<?= $dl === 1 ? '' : 's' ?></span>
            <span title="Times it was opened to play in the browser"<?= $pl ? '' : ' hidden' ?>><svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><path d="M7 4.5v15l13-7.5z"/></svg> <b data-click-count="play"><?= number_format($pl) ?></b> play<?= $pl === 1 ? '' : 's' ?></span>
          </p>
          <div class="game__links">
<?php
// one download as a row: its button (and the archive mirror), its label, where it's handed out
$row = function (array $d, bool $withVersion = false) use ($cid, $btnText): string {
    $type = classify_download($d);
    // clicks count as downloads (or plays), as for games; the maker's site doesn't count
    $track = $type === 'source' || !empty($d['_site']) ? '' : ' data-track="' . ($type === 'web' ? 'play' : 'download') . '" data-track-game="' . h($cid) . '"'
        . ' data-track-build="' . h(download_build_key($d)) . '"'; // a mirror counts for the same build
    $out = '<div class="download-row"><div class="download-row__btns">'
        . '<a class="download-row__btn" href="' . h((string)$d['url']) . '" target="_blank" rel="noopener noreferrer"' . $track . '>' . h(!empty($d['_site']) ? (string)$d['buttonText'] : $btnText[$type]) . '</a>';
    foreach (empty($d['_site']) ? mod_build_mirrors($d) : [] as $mi) { // a build in the archive: its mirror, as for games
        $out .= '<a class="download-row__btn download-row__btn--mirror" href="' . h($mi['url']) . '" target="_blank" rel="noopener noreferrer"' . $track . '>' . h($mi['label']) . '</a>';
    }
    $shown = trim((string)($d['label'] ?? '')) ?: mod_download_distributor($d);
    $pf = empty($d['_site']) ? mod_download_distributor($d) : '';
    $on = $pf !== '' && $pf !== $shown && $pf !== 'Website' ? 'on ' . $pf : '';
    $out .= '</div><span class="download-row__info"><span class="download-row__label">' . h($shown) . '</span>';
    if ($on !== '') $out .= '<span class="download-row__version">' . h($on) . '</span>';
    if ($withVersion && trim((string)($d['version'] ?? '')) !== '') $out .= '<span class="download-row__version">' . h((string)$d['version']) . '</span>';
    if (empty($d['_site']) && ($size = archive_download_size($d, 'mods')) !== '') $out .= '<span class="download-row__size" title="Size of the download">' . h($size) . '</span>';
    return $out . '</span></div>';
};
// the downloads per platform (as on a game's page); in a platform, a version can have several files (the mod and
// a launcher…): picking a version shows them all. Files without a version ("also needed") show with every version.
$plain = $blocks = [];
foreach ($entries as $d) {
    if (!empty($d['_site']) || classify_download($d) === 'source') { $plain[] = $d; continue; } // the maker's site, mod pages: below
    $oses = array_values(array_intersect(array_keys(MOD_OS), (array)($d['platforms'] ?? []))) ?: [''];
    foreach ($oses as $os) $blocks[$os][] = $d;
}
// downloads for all platforms ('') go along in each platform block when there are platform blocks
if (isset($blocks['']) && count($blocks) > 1) {
    foreach ($blocks as $os => &$list) if ($os !== '') $list = array_merge($list, $blocks['']);
    unset($list, $blocks['']);
}
uksort($blocks, fn($a, $b) => platform_rank($a === '' ? '' : MOD_OS[$a]) <=> platform_rank($b === '' ? '' : MOD_OS[$b])); // Windows, Mac, Linux, …, Source last
foreach ($blocks as $os => $list):
    $bName = $os === '' ? 'Download' : MOD_OS[$os];
    $bVersions = $bExtra = [];
    foreach ($list as $d) {
        $vn = trim((string)($d['version'] ?? ''));
        if ($vn === '') $bExtra[] = $d; else $bVersions[$vn][] = $d;
    }
    $bVNames = array_map('strval', array_keys($bVersions));
    usort($bVNames, fn($x, $y) => strnatcasecmp($y, $x)); // the newest version first (2.0 before 1.10 before 1.9) ?>
            <div class="dl-platform dl-platform--mod" data-dl-platform>
              <div class="dl-platform__head">
                <span class="dl-platform__name"><?= function_exists('platform_icon') ? platform_icon($bName) : '' ?><?= h($bName) ?></span>
                <span class="dl-platform__meta">
<?php if (count($bVNames) === 1): ?>                  <span class="dl-platform__version"><?= h((string)$bVNames[0]) ?></span>
<?php elseif (count($bVNames) > 1): ?>                  <span class="dl-platform__count"><?= count($bVNames) ?> versions</span>
<?php endif; ?>
                </span>
              </div>
<?php if (count($bVNames) > 1): ?>
              <select class="dl-platform__select" data-dl-select aria-label="<?= h($bName) ?> version">
<?php foreach ($bVNames as $i => $vn): ?>                <option value="<?= $i ?>"><?= h((string)$vn) ?></option>
<?php endforeach; ?>
              </select>
<?php endif; ?>
<?php foreach ($bVNames as $i => $vn): ?>
              <div class="dl-version-panel" data-dl-panel="<?= $i ?>"<?= $i > 0 ? ' hidden' : '' ?>>
<?php foreach ($bVersions[$vn] as $d) echo $row($d); ?>
<?php $vx = []; foreach ($bVersions[$vn] as $d) if ($vx = mod_dl_display($mod, $d)) break; // this version's own info (status, tags, description…)
    if ($vx): ?>
                <details class="dl-version-more"><summary>More about this version</summary>
                  <dl>
<?php foreach ($vx as [$vl, $vv]): ?>                    <dt><?= h($vl) ?></dt><dd><?= nl2br(h($vv)) ?></dd>
<?php endforeach; ?>
                  </dl>
                </details>
<?php endif; ?>
              </div>
<?php endforeach; ?>
<?php if ($bExtra): ?>
<?php if ($bVNames): ?>              <p class="dl-also">Also needed</p>
<?php endif; ?>
<?php foreach ($bExtra as $d) echo $row($d); ?>
<?php endif; ?>
            </div>
<?php endforeach; ?>
<?php foreach ($plain as $d) echo $row($d, true); ?>
<?php if (!$entries): ?>
            <p class="muted">No download links yet.</p>
<?php endif; ?>
          </div>
        </aside>

        <div class="game__main">
<?php if ($description !== ''): ?>
          <section class="game__section" aria-labelledby="about-title">
            <h2 id="about-title" class="section-title">About this mod</h2>
            <div class="game__description"><p><?= nl2br(h($description)) ?></p></div>
          </section>
<?php endif; ?>
<?php if ($install !== ''): ?>
          <section class="game__section" aria-labelledby="install-title">
            <h2 id="install-title" class="section-title">How to install</h2>
            <div class="game__description"><p><?= nl2br(h($install)) ?></p></div>
          </section>
<?php endif; ?>
<?php community_sections($item, $summary, $posts); ?>
<?php
    // more mods for the same game
    $more = array_values(array_filter(mod_bases()[mod_base_slug($baseName)]['mods'] ?? [], fn($o) => (string)$o['id'] !== (string)$mod['id']));
    if ($more): ?>
          <section class="game__section" aria-labelledby="more-title">
            <h2 id="more-title" class="section-title">More pony mods for <?= h($baseName) ?></h2>
            <ul class="related">
<?php foreach (array_slice($more, 0, 6) as $o): ?>
              <li><a class="related__item" href="<?= h(mod_path($o)) ?>"><img src="<?= h(mod_images($o)[0]) ?>" alt="" loading="lazy" /><span class="related__title"><?= h((string)$o['title']) ?></span><span class="related__meta"><?= h(implode(', ', game_authors($o))) ?></span></a></li>
<?php endforeach; ?>
            </ul>
<?php if (count($more) > 6): ?>
            <p><a href="<?= h(mod_base_path($baseName)) ?>">All <?= count($more) + 1 ?> mods for <?= h($baseName) ?> →</a></p>
<?php endif; ?>
          </section>
<?php endif; ?>
        </div>
      </div>
    </article>
<?php community_report_dialog($item); ?>
  </main>
<?php render_page_end(['/js/post-tools.js', '/js/game.js']); ?>
