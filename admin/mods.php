<?php
/** Admin: list, add, edit and delete pony mods for normal games (data/mods.json, pictures in sm/<id>/). */

declare(strict_types=1);
require __DIR__ . '/../inc/mods.php';
require __DIR__ . '/../inc/admin_ui.php';

$csrf = admin_require();

if (isset($_GET['download'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="mods.json"');
    readfile(content_path('mods'));
    exit;
}

$blank = fn(?int $id) => ['id' => $id, 'title' => '', 'base' => '', 'author' => [], 'thumbnail' => '', 'screenshots' => [], 'videos' => [],
    'shortDescription' => '', 'fullDescription' => '', 'tags' => [], 'gameVersion' => '', 'requires' => '', 'install' => '',
    'url' => '', 'releaseDate' => '', 'dateAdded' => date('Y-m-d'), 'downloads' => []];

$errors = [];
$posted = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!admin_csrf_ok()) {
        $errors[] = 'Your session expired, please try again.';
    } else {
        try {
            if (($_POST['do'] ?? '') === 'rollback') {
                $_SESSION['admin_flash'] = rollback_content('mods', (int)($_POST['log'] ?? 0)) . '. A backup of the version before the rollback was kept, so you can undo it again.';
                header('Location: mods.php'); exit;
            }
            if (($_POST['do'] ?? '') === 'sheet-push') {
                require_once __DIR__ . '/../inc/mods_sheet.php';
                $r = mods_sheet_push();
                $_SESSION['admin_flash'] = $r['ok'] ? 'Wrote ' . $r['rows'] . ' rows to the tab “mods” of the Google Sheet.' : 'Could not write to the Google Sheet: ' . $r['error'];
                header('Location: mods.php'); exit;
            }
            $data = load_content('mods');
            $data['mods'] ??= [];
            $data['bases'] = (object)($data['bases'] ?? []);
            $do = (string)($_POST['do'] ?? '');

            if ($do === 'base-save') {
                // a base game's info: developer, price, platforms, about, where to get it
                $slug = mod_base_slug((string)($_POST['base_slug'] ?? ''));
                $bases = (array)$data['bases'];
                $info = mod_base_from_post($_POST, (array)($bases[$slug] ?? []));
                // its card on /mods: one of its mods' pictures, "random" or the newest mod's ('')
                $pic = (string)($_POST['base_image'] ?? '');
                $own = array_filter($data['mods'], fn($m) => empty($m['hidden']) && mod_base_slug(trim((string)($m['base'] ?? '')) ?: 'Other games') === $slug);
                if ($pic === 'random' || isset(mod_base_pictures($own)[$pic])) $info['image'] = $pic; else unset($info['image']);
                if ($info) $bases[$slug] = $info; else unset($bases[$slug]);
                $data['bases'] = (object)$bases;
                $name = (string)($info['name'] ?? $_POST['base_name'] ?? $slug);
                save_content('mods', $data, 'Edited the info of the game ' . $name);
                $_SESSION['admin_flash'] = 'Saved the info of “' . $name . '”.';
                header('Location: mods.php?game=' . urlencode($slug)); exit;
            }
            $id = (string)($_POST['id'] ?? '');
            $index = null;
            foreach ($data['mods'] as $i => $m) if ((string)$m['id'] === $id) { $index = $i; break; }

            if ($do === 'delete') {
                if ($index === null) throw new RuntimeException('That mod doesn\'t exist anymore.');
                if (empty($_POST['confirm'])) throw new RuntimeException('Tick the box to confirm deleting.');
                $title = $data['mods'][$index]['title'];
                array_splice($data['mods'], $index, 1);
                save_content('mods', $data, "Deleted mod #$id $title");
                $reuse = !empty($_POST['reuse_id']) && (int)$id > max(array_map(fn($m) => (int)$m['id'], $data['mods'] ?: [['id' => -1]]));
                if ($reuse) release_highest_id('mods', $data['mods']); // the next new mod gets this id again
                $_SESSION['admin_flash'] = "Deleted “{$title}”. A backup of the old mods.json was saved." . ($reuse ? " Its id #$id will be given to the next new mod." : '');
                header('Location: mods.php'); exit;
            }

            $isNew = $index === null;
            if ($isNew) $id = (string)next_mod_id($data['mods']);
            $old = $isNew ? $blank((int)$id) : $data['mods'][$index];
            $m = mod_from_post($_POST, $old);
            $posted = $m;

            // the picture editor (as for games and resources): order, crops, removed and added pictures
            $shotItems = null;
            $shotOrder = json_decode((string)($_POST['shots_order'] ?? ''), true);
            if (is_array($shotOrder)) {
                $current = mod_shots($old);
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
                if (count($shotItems) > 40) throw new RuntimeException('That are a lot of pictures, please keep it under 40.');
                if ($keptOnly !== null && $keptOnly === $current) $shotItems = null; // nothing changed: leave the files alone
            } elseif (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                throw new RuntimeException('Too much to upload at once (server limit). Save fewer new pictures at a time.');
            }

            $errors = mod_problems($m);
            if (!$errors) {
                if ($shotItems !== null) {
                    $paths = save_folder_shots(MOD_SHOT_FOLDER, (int)$id, $shotItems);
                    $m['thumbnail'] = $paths[0] ?? '';
                    $m['screenshots'] = array_slice($paths, 1);
                }
                if ($isNew) $data['mods'][] = $m; else $data['mods'][$index] = $m;
                save_content('mods', $data, ($isNew ? 'Added' : 'Edited') . " mod #$id " . $m['title']);
                $_SESSION['admin_flash'] = ($isNew ? 'Added' : 'Saved') . " “{$m['title']}”.";
                $subBack = (int)($_POST['sub'] ?? 0); // a draft of a submission: keep the link back to it
                header('Location: mods.php?id=' . urlencode($id) . ($subBack ? '&sub=' . $subBack : '')); exit;
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$mods = all_mods();
$isNew = isset($_GET['new']);
$editing = $posted ?? (isset($_GET['id']) ? ($mods[(string)$_GET['id']] ?? null) : null);
if ($isNew && !$editing) $editing = $blank(null);
$baseNames = array_values(array_unique(array_filter(array_map(fn($m) => trim((string)($m['base'] ?? '')), $mods))));
sort($baseNames, SORT_NATURAL | SORT_FLAG_CASE);

admin_head($editing ? ($editing['title'] ?: 'New mod') : 'Mods');
admin_nav('mods');
echo '<main class="wide">';
if (!empty($_SESSION['admin_flash'])) { echo '<p class="flash">' . h($_SESSION['admin_flash']) . '</p>'; unset($_SESSION['admin_flash']); }
if ($errors) { echo '<div class="flash flash--error">'; foreach ($errors as $e) echo '<p>' . h($e) . '</p>'; echo '</div>'; }

if (isset($_GET['game'])):
    // a base game's info (shown above its mods and on each mod's page)
    $slug = mod_base_slug((string)$_GET['game']);
    $stored = (array)(mods_data()['bases'][$slug] ?? []);
    $gameMods = array_values(array_filter($mods, fn($m) => mod_base_slug(trim((string)($m['base'] ?? '')) ?: 'Other games') === $slug));
    $gname = (string)($stored['name'] ?? (trim((string)($gameMods[0]['base'] ?? '')) ?: $slug));
    $info = mod_base_info($gname);
    $linkLines = implode("\n", array_map(fn($l) => $l['label'] . ' | ' . $l['url'], $info['links'])); ?>
  <p><a href="mods.php">← All mods</a> · <a href="<?= h(mod_base_path($gname)) ?>" target="_blank" rel="noopener">View on the site ↗</a></p>
  <h2>Game info: <?= h($gname) ?></h2>
  <p class="muted"><?= count($gameMods) ?> mod<?= count($gameMods) === 1 ? '' : 's' ?> for this game. This info shows above its mods on <code><?= h(mod_base_path($gname)) ?></code>, and the price and links on each of its mods' pages.</p>
  <form method="post" class="editor">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="base-save"><input type="hidden" name="base_slug" value="<?= h($slug) ?>">
    <div class="panel">
      <div class="grid2">
        <label>Name <span class="muted">as the site shows it</span><input name="base_name" value="<?= h($gname) ?>"></label>
        <label>Made by <span class="muted">developer / publisher</span><input name="base_developer" value="<?= h($info['developer']) ?>" placeholder="Mojang Studios"></label>
        <label>Price <select name="base_price"><option value="">?</option><?php foreach (BASE_PRICES as $k => $l): ?><option value="<?= $k ?>"<?= $info['price'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select></label>
        <fieldset><legend>Platforms</legend>
          <div class="chips"><?php foreach (MOD_OS as $k => $l): ?><label class="chip"><input type="checkbox" name="base_platforms[]" value="<?= $k ?>"<?= in_array($k, $info['platforms'], true) ? ' checked' : '' ?>><span><?= h($l) ?></span></label><?php endforeach ?></div>
        </fieldset>
        <fieldset class="span2 base-pic"><legend>Card picture on /mods</legend>
<?php $pics = mod_base_pictures(array_filter($gameMods, fn($gm) => empty($gm['hidden']))); $chosen = (string)($stored['image'] ?? ''); if ($chosen !== 'random' && !isset($pics[$chosen])) $chosen = ''; ?>
          <label class="check"><input type="radio" name="base_image" value=""<?= $chosen === '' ? ' checked' : '' ?>> The newest mod's picture</label>
          <label class="check"><input type="radio" name="base_image" value="random"<?= $chosen === 'random' ? ' checked' : '' ?>> Random: a different one of its mods' pictures each visit</label>
<?php if ($pics): ?>
          <p class="muted">Or pick one (NSFW / Gore and hidden mods are left out: the card isn't blurred):</p>
          <div class="base-pic__grid">
<?php foreach ($pics as $path => $from): ?>
            <label class="base-pic__item" title="<?= h($from) ?>"><input type="radio" name="base_image" value="<?= h($path) ?>"<?= $chosen === $path ? ' checked' : '' ?>><img src="<?= h($path) ?>" alt="" loading="lazy"><span><?= h($from) ?></span></label>
<?php endforeach ?>
          </div>
<?php else: ?>
          <p class="muted">Its mods have no pictures yet (or only NSFW / Gore ones), so the card shows a placeholder.</p>
<?php endif ?>
        </fieldset>
        <label class="span2">About the game <span class="muted">a few lines</span><textarea name="base_about" rows="3"><?= h($info['about']) ?></textarea></label>
        <label class="span2">Where to get it <span class="muted">one per line: “Label | https://…” or just the link (Steam, GOG, itch.io… are named by themselves)</span>
          <textarea name="base_links" rows="4" placeholder="https://store.steampowered.com/app/…&#10;Official site | https://…"><?= h($linkLines) ?></textarea></label>
      </div>
    </div>
    <div class="savebar"><button class="primary">Save the game info</button> <a href="mods.php">Cancel</a></div>
  </form>
<?php elseif ($editing):
    $m = $editing;
    $newMod = $isNew || $m['id'] === null || !isset($mods[(string)$m['id']]); ?>
  <p><a href="mods.php">← All mods</a><?php if (!$newMod && empty($m['hidden'])): ?> · <a href="<?= h(mod_path($m)) ?>" target="_blank" rel="noopener">View on the site ↗</a><?php endif ?></p>
<?php
  // a draft of an open submission ("Edit before publishing" on the submission): say so, with the way back
  $draftOf = null;
  if (!$newMod) {
      foreach (db()->query("SELECT id, data FROM submissions WHERE status = 'open' AND kind = 'mod'") as $sr) {
          $sdx = json_decode((string)$sr['data'], true);
          if ((string)($sdx['draft']['mod'] ?? '') === (string)$m['id']) { $draftOf = (int)$sr['id']; break; }
      }
  }
  if ($draftOf): ?>
  <p class="flash">Draft from <strong>submission #<?= $draftOf ?></strong>: change what you like, upload builds and save. It stays hidden until you accept the submission. <a href="./?view=submission&amp;id=<?= $draftOf ?>">Back to the submission to accept it →</a></p>
<?php endif ?>
  <h2><?= $newMod ? 'New mod' : 'Edit mod #' . h((string)$m['id']) ?></h2>
  <form method="post" enctype="multipart/form-data" class="editor">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="id" value="<?= $newMod ? '' : h((string)$m['id']) ?>">
    <input type="hidden" name="do" value="save">
<?php if ($draftOf): ?>    <input type="hidden" name="sub" value="<?= (int)$draftOf ?>">
<?php endif ?>
    <div class="panel">
      <div class="grid2">
        <label class="span2">Title <input name="title" required value="<?= h((string)$m['title']) ?>"></label>
        <label>Visibility <select name="visibility"><?php foreach (GAME_VISIBILITY as $vk => $vl): ?><option value="<?= h($vk) ?>"<?= game_visibility($m) === $vk ? ' selected' : '' ?>><?= h($vl) ?></option><?php endforeach ?></select></label>
        <p class="muted visibility-note">“Hidden, to check”: only here in the admin. “Archive only” keeps the mod in mods.json but never shows it on the site.</p>
        <label>For the game <span class="muted">the normal game it's a mod for<?php if (trim((string)$m['base']) !== ''): ?> · <a href="mods.php?game=<?= h(mod_base_slug((string)$m['base'])) ?>">its info</a> (price, where to get it)<?php endif ?></span>
          <input name="base" required list="bases" value="<?= h((string)$m['base']) ?>" placeholder="Minecraft"></label>
        <datalist id="bases"><?php foreach ($baseNames as $b): ?><option value="<?= h($b) ?>"><?php endforeach ?></datalist>
        <label>Made by <span class="muted">one per line</span><textarea name="author" rows="2"><?= h(implode("\n", (array)$m['author'])) ?></textarea></label>
        <label>Game version <span class="muted">which version of the game it works with</span><input name="gameVersion" value="<?= h((string)($m['gameVersion'] ?? '')) ?>" placeholder="1.20.1"></label>
        <label>Requires <span class="muted">mod loader or other mods</span><input name="requires" value="<?= h((string)($m['requires'] ?? '')) ?>" placeholder="Fabric, SMAPI…"></label>
        <label>Maker's page <input name="url" value="<?= h((string)($m['url'] ?? '')) ?>" placeholder="https://"></label>
        <label>Released <span class="muted">yyyy-mm-dd or a year</span><input name="releaseDate" value="<?= h((string)($m['releaseDate'] ?? '')) ?>"></label>
        <label>Added <input name="dateAdded" value="<?= h((string)($m['dateAdded'] ?? '')) ?>"></label>
        <label>Status <select name="status"><option value="">?</option><?php foreach (MOD_STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= ($m['status'] ?? '') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select></label>
        <label>Distributing <select name="distributing"><option value="">?</option><?php foreach (MOD_DISTRIBUTING as $k => $l): ?><option value="<?= $k ?>"<?= ($m['distributing'] ?? '') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach ?></select></label>
        <fieldset class="span2"><legend>Characters</legend>
          <div class="chips"><?php foreach (MOD_CHARACTERS as $c): ?><label class="chip"><input type="checkbox" name="characters[]" value="<?= h($c) ?>"<?= in_array($c, (array)($m['characters'] ?? []), true) ? ' checked' : '' ?>><span><?= h($c) ?></span></label><?php endforeach ?></div>
        </fieldset>
        <label class="span2">Short description <input name="shortDescription" maxlength="<?= GAME_SHORT_MAX ?>" value="<?= h(game_own_short_description($m)) ?>" placeholder="<?= h(game_short_description((string)$m['fullDescription'])) ?>">
          <span class="muted">One line for the cards. Empty: the first 50 characters of the description.</span></label>
        <label class="span2">Description <textarea name="fullDescription" rows="6"><?= h((string)$m['fullDescription']) ?></textarea></label>
        <label class="span2">How to install <span class="muted">shown under the description</span><textarea name="install" rows="4"><?= h((string)($m['install'] ?? '')) ?></textarea></label>
      </div>
    </div>

    <div class="panel">
      <h3>Tags</h3>
<?php $hasTag = fn(string $l) => (bool)array_filter((array)$m['tags'], fn($t) => is_array($t) && mb_strtolower((string)($t['label'] ?? '')) === $l); ?>
      <fieldset><legend>Warnings</legend>
        <div class="chips chips--warn">
          <label class="chip"><input type="checkbox" name="warn_nsfw" value="1"<?= $hasTag('nsfw') ? ' checked' : '' ?>><span>🔞 NSFW (sexual content)</span></label>
          <label class="chip"><input type="checkbox" name="warn_gore" value="1"<?= $hasTag('gore') ? ' checked' : '' ?>><span>🩸 Gore</span></label>
        </div>
      </fieldset>
<?php
      // the tags the mods use, as chips (a tag keeps its type); any other tag in the rows below
      require_once __DIR__ . '/../inc/mod_submissions.php';
      $chipTags = mod_known_tags();
      $mine = [];
      foreach ((array)$m['tags'] as $t) if (is_array($t) && tag_type($t) !== 'warning') $mine[(string)$t['label']] = (string)($t['type'] ?? 'Other');
      if ($chipTags): ?>
      <div class="chips"><?php foreach ($chipTags as $l): ?><label class="chip"><input type="checkbox" name="tag_chip[<?= h(in_array($mine[$l] ?? 'Other', GAME_TAG_TYPES, true) ? ($mine[$l] ?? 'Other') : 'Other') ?>][]" value="<?= h($l) ?>"<?= isset($mine[$l]) ? ' checked' : '' ?>><span><?= h($l) ?></span></label><?php endforeach ?></div>
      <p class="muted">A new tag:</p>
<?php endif ?>
      <div class="rows" data-rows="tag">
        <?php foreach ((array)$m['tags'] as $t): if (!is_array($t) || in_array(mb_strtolower((string)($t['label'] ?? '')), ['nsfw', 'gore'], true) || in_array((string)($t['label'] ?? ''), $chipTags, true)) continue; ?>
        <div class="rowline">
          <input name="tag_label[]" value="<?= h($t['label'] ?? '') ?>" placeholder="Tag">
          <select name="tag_type[]"><?php foreach (GAME_TAG_TYPES as $tt): ?><option<?= ($t['type'] ?? '') === $tt ? ' selected' : '' ?>><?= h($tt) ?></option><?php endforeach ?></select>
          <button type="button" class="small" data-remove-row>remove</button>
        </div>
        <?php endforeach ?>
      </div>
      <button type="button" data-add-row="tag">＋ Tag</button>
      <template data-template="tag"><div class="rowline">
        <input name="tag_label[]" placeholder="Tag">
        <select name="tag_type[]"><?php foreach (GAME_TAG_TYPES as $tt): ?><option<?= $tt === 'Other' ? ' selected' : '' ?>><?= h($tt) ?></option><?php endforeach ?></select>
        <button type="button" class="small" data-remove-row>remove</button></div></template>
      <p class="muted">NSFW and Gore blur the pictures and hide the mod from the lists until a visitor switches them on, as for games (another <strong>warning</strong> tag counts as NSFW).</p>
    </div>

    <div class="panel">
<?php
      // mod builds go in the archive's own folder for mods (inc/filebrowser.php, admin/builds.php)
      require_once __DIR__ . '/../inc/filebrowser.php';
      $builds = !$newMod && fb_mods_enabled();
      $canRemoveBuilds = admin_can_manage_accounts();
      $buildBox = function (array $d) use ($builds, $canRemoveBuilds): string {
          $b = (string)($d['build'] ?? '');
          return '<div class="dlrow__build"><input name="dl_build[]" value="' . h($b) . '" placeholder="Build nr." inputmode="numeric" pattern="\d*" class="dlrow__nr"'
              . ' title="Number of the mod build in the archive\'s mods folder: it makes the link (' . h(mod_build_url('…')) . ')">'
              . '<input type="hidden" name="dl_md5[]" value="' . h((string)($d['md5'] ?? '')) . '">'
              . ($b !== '' && !empty($d['md5']) ? '<code class="muted" title="MD5">' . h(substr((string)$d['md5'], 0, 8)) . '</code>' : '')
              . ($builds ? '<button type="button" class="small" data-build-upload>⬆ Upload file</button>' : '')
              . ($builds && $canRemoveBuilds && $b !== '' ? '<button type="button" class="small danger" data-build-remove="' . h($b) . '">Remove build ' . h($b) . '</button>' : '')
              . '<span class="dlrow__status muted"></span></div>';
      };
?>
      <h3>Downloads</h3>
<?php if ($builds): ?>
      <p class="muted">“Upload file” puts the mod's file in the archive's mods folder (source “<?= h(fb_mods_source()) ?>”) with the next free number and its MD5, and fills in the row: its link becomes <code><?= h(mod_build_url('<nr>')) ?></code>. Save the mod afterwards. In a row that already has a number, the upload replaces its file. Keep this page open until it says done.</p>
<?php elseif (!$newMod): ?>
      <p class="muted">Uploading mod files isn't set up yet: the FileBrowser user needs a source called “m” for mods (or FILEBROWSER_MODS_SOURCE in .env). Links to Modrinth, CurseForge… work as they are.</p>
<?php endif ?>
      <div class="rows" data-rows="dl" data-builds-game="<?= h((string)($m['id'] ?? '')) ?>" data-builds-collection="mods" data-csrf="<?= h($csrf) ?>">
        <?php foreach ((array)$m['downloads'] as $d): ?>
        <div class="dlrow">
          <input name="dl_label[]" value="<?= h((string)($d['label'] ?? '')) ?>" placeholder="Label (Java, Bedrock…)">
          <input name="dl_version[]" value="<?= h((string)($d['version'] ?? '')) ?>" placeholder="Version">
          <input name="dl_url[]" value="<?= h((string)($d['url'] ?? '')) ?>" placeholder="https://" class="url">
          <input name="dl_button[]" value="<?= h((string)($d['buttonText'] ?? '')) ?>" placeholder="Button text">
          <input name="dl_distributor[]" list="mod-platforms" value="<?= h(mod_download_distributor($d)) ?>" placeholder="Distributing platform" title="Distributing platform: Modrinth, CurseForge… (empty: worked out from the link)">
          <span class="dlrow__os" title="What it runs on"><input type="hidden" name="dl_os[]" value="<?= h(implode(',', (array)($d['platforms'] ?? []))) ?>"><?php foreach (MOD_OS as $k => $l): ?><label class="chip chip--small"><input type="checkbox" data-os value="<?= $k ?>"<?= in_array($k, (array)($d['platforms'] ?? []), true) ? ' checked' : '' ?>><span><?= h($l) ?></span></label><?php endforeach ?></span>
          <select name="dl_type[]"><?php foreach (['' => 'auto', 'download' => 'download', 'web' => 'play (web)', 'source' => 'mod page'] as $k => $l): ?><option value="<?= $k ?>"<?= ($d['type'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach ?></select>
          <select name="dl_show[]"><option value="">On the site</option><option value="hidden"<?= !empty($d['hidden']) ? ' selected' : '' ?>>Hidden</option></select>
          <button type="button" class="small" data-remove-row>remove</button>
          <?= $buildBox($d) ?>
        </div>
        <?php endforeach ?>
      </div>
      <button type="button" data-add-row="dl">＋ Download link</button>
      <template data-template="dl"><div class="dlrow">
        <input name="dl_label[]" placeholder="Label (Java, Bedrock…)"><input name="dl_version[]" placeholder="Version">
        <input name="dl_url[]" placeholder="https://" class="url"><input name="dl_button[]" placeholder="Button text">
        <input name="dl_distributor[]" list="mod-platforms" placeholder="Distributing platform">
        <span class="dlrow__os" title="What it runs on"><input type="hidden" name="dl_os[]" value=""><?php foreach (MOD_OS as $k => $l): ?><label class="chip chip--small"><input type="checkbox" data-os value="<?= $k ?>"><span><?= h($l) ?></span></label><?php endforeach ?></span>
        <select name="dl_type[]"><option value="">auto</option><option value="download">download</option><option value="web">play (web)</option><option value="source">mod page</option></select>
        <select name="dl_show[]"><option value="">On the site</option><option value="hidden">Hidden</option></select>
        <button type="button" class="small" data-remove-row>remove</button>
        <?= $buildBox([]) ?></div></template>
<?php $inTrash = array_filter((array)($m['removedBuilds'] ?? []), fn($r) => empty($r['purged'])); ?>
<?php if ($inTrash): ?>
      <div class="removed-builds">
        <h4>Removed builds <span class="muted">in the trash of the mods folder</span></h4>
<?php foreach ($inTrash as $r): ?>
        <p>Build <strong><?= h((string)$r['build']) ?></strong> · <?= h(implode(', ', array_filter(array_map(fn($d) => trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? '')), (array)($r['downloads'] ?? []))))) ?>
          <span class="muted">removed <?= h((string)($r['at'] ?? '')) ?> by <?= h((string)($r['by'] ?? '')) ?></span>
<?php if ($builds && $canRemoveBuilds): ?> <button type="button" class="small" data-build-restore="<?= h((string)$r['build']) ?>">Restore</button>
          <button type="button" class="small danger" data-build-purge="<?= h(basename((string)$r['trash'])) ?>" data-build="<?= h((string)$r['build']) ?>">Delete for good</button><?php endif ?></p>
<?php endforeach ?>
      </div>
<?php endif ?>
      <datalist id="mod-platforms"><?php foreach (array_unique(array_values(MOD_DISTRIBUTORS)) as $pf): ?><option value="<?= h($pf) ?>"><?php endforeach ?><option value="Website"></datalist>
      <p class="muted">Tick what each download runs on. The distributing platform (Modrinth, CurseForge…) is worked out from the link; fill it in only when that's wrong. A row with a build number links to the archive.</p>
    </div>

    <div class="panel" id="pictures">
      <h3>Pictures &amp; videos</h3>
      <?php $tiles = array_map(fn($p) => ['path' => $p, 'managed' => folder_shot_parts(MOD_SHOT_FOLDER, $p) !== null], mod_shots($m)); ?>
      <div id="shot-editor" class="shot-editor" data-tiles="<?= h(json_encode($tiles, JSON_UNESCAPED_SLASHES)) ?>">
        <p class="muted shot-help">Drag the pictures into the best order (or use ← →); the first one is the picture on the card. ★ makes a picture the first,
          ✂ crops, 🗑 removes. When you save, they're stored as <code><?= MOD_SHOT_FOLDER ?>/<?= $newMod ? '&lt;new id&gt;' : h((string)$m['id']) ?>/0, 1, 2…</code></p>
        <ol class="shot-grid" id="shot-grid"></ol>
        <label class="drop-add" id="shot-add">
          <input type="file" accept="image/png,image/jpeg,image/webp,image/gif" multiple>
          <span><strong>＋ Add pictures</strong> or drop them here</span>
        </label>
        <input type="hidden" name="shots_order" id="shots-order">
        <input type="file" name="shot_files[]" id="shots-files" multiple hidden>
      </div>
      <label>Videos <span class="muted">YouTube links or https links to a video file, one per line: shown after the pictures</span>
        <textarea name="videos" rows="2" placeholder="https://www.youtube.com/watch?v=…"><?= h(implode("\n", array_filter((array)($m['videos'] ?? []), 'is_string'))) ?></textarea></label>
    </div>
    <div class="savebar"><button class="primary"><?= $newMod ? 'Add mod' : 'Save changes' ?></button> <a href="mods.php">Cancel</a></div>
  </form>
<?php if (!$newMod): ?>
  <details class="panel danger-zone">
    <summary><strong>Delete this mod</strong></summary>
    <form method="post" class="stack">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h((string)$m['id']) ?>"><input type="hidden" name="do" value="delete">
      <label class="check"><input type="checkbox" name="confirm" value="1" required> Yes, remove “<?= h((string)$m['title']) ?>” from mods.json</label>
<?php if ((int)$m['id'] >= max(array_map(fn($x) => (int)$x['id'], $mods))): // only the newest mod's id can be given out again ?>
      <label class="check"><input type="checkbox" name="reuse_id" value="1"> Give its id #<?= (int)$m['id'] ?> to the next new mod
        <span class="muted">(only for a test or a mistake: reviews, likes, bookmarks, counts, links and pictures of #<?= (int)$m['id'] ?> would go to that mod)</span></label>
<?php endif ?>
      <div><button class="danger">Delete mod</button></div>
    </form>
  </details>
<?php endif ?>

<?php else:
    $q = trim((string)($_GET['q'] ?? ''));
    $base = (string)($_GET['base'] ?? '');
    $rows = array_values(array_filter($mods, function ($m) use ($q, $base) {
        if ($base !== '' && mod_base_slug((string)($m['base'] ?? '')) !== $base) return false;
        if ($q === '') return true;
        if (ctype_digit($q) && (string)$m['id'] === $q) return true;
        return mb_stripos($m['title'] . ' ' . ($m['base'] ?? '') . ' ' . implode(' ', (array)($m['author'] ?? [])), $q) !== false;
    }));
    usort($rows, fn($a, $b) => (int)$b['id'] <=> (int)$a['id']);
    $per = 50;
    $pages = max(1, (int)ceil(count($rows) / $per));
    $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
    $shown = array_slice($rows, ($page - 1) * $per, $per); ?>
  <?php render_recent_changes('mods', $csrf); ?>
  <div class="toolbar">
    <form method="get" class="search">
      <input name="q" value="<?= h($q) ?>" placeholder="Title, game, maker or id" autofocus>
      <select name="base"><option value="">All games</option><?php foreach ($baseNames as $b): ?><option value="<?= h(mod_base_slug($b)) ?>"<?= $base === mod_base_slug($b) ? ' selected' : '' ?>><?= h($b) ?></option><?php endforeach ?></select>
      <button>Search</button>
      <span class="muted"><?= count($rows) ?> of <?= count($mods) ?> mods</span>
    </form>
    <div class="toolbar__right">
      <a class="button primary" href="mods.php?new">＋ New mod</a>
      <a class="button" href="mods.php?download">⬇ mods.json</a>
<?php require_once __DIR__ . '/../inc/sheet_sync.php'; if (sheet_sync_enabled()): ?>
      <form method="post" class="inline-act"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="do" value="sheet-push">
        <button title="Write all mods to the tab “mods” of the Google Sheet (the script makes the tab if needed). This also happens by itself after every change here.">↻ Send to the sheet</button></form>
<?php endif ?>
    </div>
  </div>
  <p class="muted note-git">Pony mods for normal games, shown on <a href="/mods" target="_blank" rel="noopener">/mods</a> per game. They have their own ids (separate from the games). Changes go live right away (with a backup of the old file).</p>
  <?php if (!$mods): ?><p class="empty">No mods yet. <a href="mods.php?new">Add the first one</a>.</p><?php else: ?>
<?php
    $gameRows = [];
    foreach ($mods as $gm) { $gn = trim((string)($gm['base'] ?? '')) ?: 'Other games'; $gameRows[mod_base_slug($gn)] ??= [$gn, 0]; $gameRows[mod_base_slug($gn)][1]++; }
    uasort($gameRows, fn($a, $b) => $b[1] <=> $a[1] ?: strcasecmp($a[0], $b[0])); ?>
  <details class="panel base-list"<?= $base !== '' ? ' open' : '' ?>>
    <summary><strong>Games</strong> <span class="muted">(<?= count($gameRows) ?>): the info about each game: price, platforms, where to get it</span></summary>
    <table class="list">
      <tr><th>Game</th><th>Mods</th><th>Price</th><th>Where to get it</th><th></th></tr>
<?php foreach ($gameRows as $gs => [$gn, $gc]): $gi = mod_base_info($gn); ?>
      <tr><td><strong><?= h($gn) ?></strong></td><td><?= $gc ?></td><td><?= $gi['price'] !== '' ? h(BASE_PRICES[$gi['price']]) : '<span class="muted">?</span>' ?></td>
        <td><?= $gi['links'] ? h(implode(', ', array_column($gi['links'], 'label'))) : '<span class="muted">none yet</span>' ?></td>
        <td class="acts"><a class="button" href="mods.php?game=<?= h($gs) ?>">Edit info</a></td></tr>
<?php endforeach ?>
    </table>
  </details>
  <table class="list">
    <tr><th></th><th>#</th><th>Title</th><th>For</th><th>Made by</th><th></th><th></th></tr>
    <?php foreach ($shown as $m): ?>
    <tr>
      <td class="thumb"><?php if (!empty($m['thumbnail'])): ?><img src="<?= h((string)$m['thumbnail']) ?>" alt="" loading="lazy"><?php endif ?></td>
      <td class="muted"><?= h((string)$m['id']) ?></td>
      <td><a href="mods.php?id=<?= h((string)$m['id']) ?>"><strong><?= h((string)$m['title']) ?></strong></a></td>
      <td><?= h((string)($m['base'] ?? '')) ?></td>
      <td><?= h(implode(', ', (array)($m['author'] ?? []))) ?></td>
      <td><?= !empty($m['hidden']) ? '<span class="tag">Hidden</span>' : '' ?></td>
      <td class="acts"><a class="button" href="mods.php?id=<?= h((string)$m['id']) ?>">Edit</a></td>
    </tr>
    <?php endforeach ?>
  </table>
  <?php if ($pages > 1): ?>
  <p class="pager"><?php for ($i = 1; $i <= $pages; $i++): ?><a href="?<?= h(http_build_query(array_filter(['q' => $q, 'base' => $base, 'page' => $i]))) ?>" class="<?= $i === $page ? 'on' : '' ?>"><?= $i ?></a><?php endfor ?></p>
  <?php endif ?>
  <?php endif ?>
<?php endif ?>
</main>
<script src="admin.js?v=31"></script>
<script src="/js/shot-editor.js?v=1"></script>
<script src="screenshots.js?v=3"></script>
</body></html>
