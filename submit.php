<?php
/**
 * Submit a new game, correct the info of a game that's already listed, or submit a resource (?resource).
 * Pony mods: ?mod (a new one) and ?mod-fix[=<id>] (correct one), js/submit-mod.js.
 */

declare(strict_types=1);
require __DIR__ . '/inc/submissions.php';
require_once __DIR__ . '/inc/submit_builds.php'; // game files with a submission
require __DIR__ . '/inc/layout.php';

$me = current_user();
$editGame = isset($_GET['edit']) ? find_public_game($_GET['edit']) : null;
$mode = ($editGame || isset($_GET['fix'])) ? 'fix' : (isset($_GET['resource']) ? 'resource' : 'new');
if (isset($_GET['mod']) || isset($_GET['mod-fix'])) {
    require_once __DIR__ . '/inc/mod_submissions.php';
    $mode = isset($_GET['mod-fix']) ? 'modfix' : 'mod';
    $editMod = $mode === 'modfix' && $_GET['mod-fix'] !== '' ? find_public_mod((string)$_GET['mod-fix']) : null;
}
$known = known_tags();

/** A row of checkbox chips. */
function chips(string $name, array $options, array $labels = []): string
{
    $out = '<div class="chip-checks">';
    foreach ($options as $o) {
        $out .= '<label class="chip-check"><input type="checkbox" name="' . h($name) . '[]" value="' . h($o) . '"><span>' . h($labels[$o] ?? $o) . '</span></label>';
    }
    return $out . '</div>';
}

$isMod = $mode === 'mod' || $mode === 'modfix';
render_page_start(
    $mode === 'fix' ? ($editGame ? 'Fix info: ' . $editGame['title'] : 'Fix game info')
        : ($mode === 'modfix' ? (!empty($editMod) ? 'Fix mod info: ' . $editMod['title'] : 'Fix mod info')
        : ($mode === 'mod' ? 'Submit a pony mod' : ($mode === 'resource' ? 'Submit a resource' : 'Submit a game'))),
    $isMod ? 'games' : '',
    $mode === 'resource' ? 'Share free sprites, music, sounds or other assets with every pony making games.'
        : ($isMod ? 'Add a pony mod for a normal game to Pony Games, or correct the info of a mod that is already listed.'
        : 'Add a pony fan game to Pony Games, or correct the info of a game that is already listed.'),
    $mode === 'fix' || $mode === 'modfix'
);
?>
  <main class="container submit-page">
    <header class="submit-hero">
      <p class="submit-hero__kicker"><?= $mode === 'resource' ? 'Share with the herd' : 'Help the herd' ?></p>
      <h1 class="page-title submit-hero__title"><?= ['fix' => 'Fix game info', 'resource' => 'Submit a resource', 'new' => 'Submit a game', 'mod' => 'Submit a pony mod', 'modfix' => 'Fix mod info'][$mode] ?></h1>
      <p class="submit-hero__lead">
        <?php if ($mode === 'mod'): ?>
          Made a mod that brings ponies into any game, or found one that's missing?
          Tell us about it. A moderator checks every mod before it shows up under <a href="/mods">Mods</a>.
        <?php elseif ($mode === 'modfix'): ?>
          Spotted a wrong version, a dead link or a missing picture? Correct it below. A moderator checks every change before it goes live.
        <?php elseif ($mode === 'resource'): ?>
          Made sprites, music, sounds or other assets that others may use in their games? Share them here.
          A moderator checks every resource before it shows up under <a href="/resources">Resources</a>.
        <?php elseif ($mode === 'fix'): ?>
          Spotted a wrong date, a dead link or a missing tag? Correct it below. A moderator checks every change before it goes live.
        <?php else: ?>
          Made a pony game, or found one that's missing here? Tell us about it. A moderator checks every submission before it goes live,
          usually within a few days.
        <?php endif ?>
      </p>
<?php if ($isMod): ?>
      <nav class="submit-tabs" aria-label="What do you want to do?">
        <a href="/submit?mod" class="submit-tab<?= $mode === 'mod' ? ' is-active' : '' ?>"<?= $mode === 'mod' ? ' aria-current="page"' : '' ?>>
          <span aria-hidden="true">＋</span> Add a new mod</a>
        <a href="/submit?mod-fix" class="submit-tab<?= $mode === 'modfix' ? ' is-active' : '' ?>"<?= $mode === 'modfix' ? ' aria-current="page"' : '' ?>>
          <span aria-hidden="true">✎</span> Fix mod info</a>
      </nav>
<?php elseif ($mode !== 'resource'): // resources are something else: no tabs there, and no resource tab here ?>
      <nav class="submit-tabs" aria-label="What do you want to do?">
        <a href="/submit" class="submit-tab<?= $mode === 'new' ? ' is-active' : '' ?>"<?= $mode === 'new' ? ' aria-current="page"' : '' ?>>
          <span aria-hidden="true">＋</span> Add a new game</a>
        <a href="/submit?fix" class="submit-tab<?= $mode === 'fix' ? ' is-active' : '' ?>"<?= $mode === 'fix' ? ' aria-current="page"' : '' ?>>
          <span aria-hidden="true">✎</span> Fix game info</a>
      </nav>
<?php endif ?>
<?php if (!$me): ?>
      <p class="submit-hero__login"><a href="/login?next=<?= h(urlencode($_SERVER['REQUEST_URI'] ?? '/submit')) ?>">Log in</a> first if you'd like a gold star when your submission is accepted. Not required.</p>
<?php endif ?>
    </header>

<?php if ($isMod):
    // every public mod, for the picker and to fill in the form of a correction
    $modList = [];
    foreach (public_mods() as $pm) {
        $modList[] = ['id' => (int)$pm['id'], 'title' => (string)$pm['title'], 'base' => (string)($pm['base'] ?? ''),
            'authors' => implode(', ', game_authors($pm)), 'image' => mod_images($pm)[0], 'path' => mod_path($pm),
            'values' => mod_form_values($pm), 'shots' => array_map(fn($p) => ['path' => $p, 'managed' => (bool)folder_shot_parts(MOD_SHOT_FOLDER, $p)], mod_shots($pm))];
    }
    $baseNames = array_values(array_unique(array_filter(array_map(fn($m) => trim((string)($m['base'] ?? '')), all_mods()))));
    sort($baseNames, SORT_FLAG_CASE | SORT_STRING); ?>
<?php if ($mode === 'modfix'): ?>
    <section class="submit-card game-picker" id="mod-picker"<?= !empty($editMod) ? ' hidden' : '' ?>>
      <h2 class="submit-card__title">Which mod?</h2>
      <label class="post-form__field"><span class="visually-hidden">Search for a mod</span>
        <input type="search" id="mod-picker-search" placeholder="Type a mod, game or maker…" autocomplete="off" aria-controls="mod-picker-results">
      </label>
      <ul id="mod-picker-results" class="game-picker__results" role="listbox" aria-label="Mods"></ul>
    </section>
<?php endif ?>
    <form id="mod-form" class="submit-form" data-mode="<?= $mode ?>" data-edit="<?= !empty($editMod) ? (int)$editMod['id'] : '' ?>"
          data-mods="<?= h(json_encode($modList, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
          enctype="multipart/form-data" novalidate<?= $mode === 'modfix' && empty($editMod) ? ' hidden' : '' ?>>
      <input type="hidden" name="kind" value="<?= $mode === 'modfix' ? 'modedit' : 'mod' ?>">
      <input type="hidden" name="mod" value="<?= !empty($editMod) ? (int)$editMod['id'] : '' ?>">
<?php if ($mode === 'modfix'): ?>
      <section class="submit-card submit-card--picked">
        <div class="picked-game" id="picked-mod"></div>
        <label class="post-form__field">What's wrong? <span class="field-hint">Optional if you fix it in the form below</span>
          <textarea name="note" rows="3" maxlength="3000" placeholder="e.g. There's a new version for Minecraft 1.21, here's the link."></textarea>
        </label>
      </section>
<?php endif ?>

      <section class="submit-card">
        <h2 class="submit-card__title">The basics</h2>
        <div class="field-grid">
          <label class="post-form__field field-grid__wide">Name of the mod <span class="req" aria-hidden="true">*</span>
            <input name="title" required maxlength="150" autocomplete="off"></label>
          <label class="post-form__field">For the game <span class="req" aria-hidden="true">*</span> <span class="field-hint">The normal game it's a mod for</span>
            <input name="base" required maxlength="80" list="mod-bases" autocomplete="off" placeholder="e.g. Minecraft" value="<?= $mode === 'mod' ? h(mb_substr(trim((string)($_GET['base'] ?? '')), 0, 80)) : '' ?>"></label>
          <datalist id="mod-bases"><?php foreach ($baseNames as $b): ?><option value="<?= h($b) ?>"><?php endforeach ?></datalist>
          <label class="post-form__field">Made by <span class="field-hint">Separate names with commas</span>
            <input name="authors" maxlength="400" autocomplete="off"></label>
          <label class="post-form__field">Status
            <select name="status"><option value="">Not sure</option>
<?php foreach (MOD_STATUSES as $k => $l): ?>
              <option value="<?= h($k) ?>"><?= h($l) ?></option>
<?php endforeach ?>
            </select></label>
          <label class="post-form__field">Price
            <select name="distributing"><option value="">Not sure</option>
<?php foreach (MOD_DISTRIBUTING as $k => $l): ?>
              <option value="<?= h($k) ?>"><?= h($l) ?></option>
<?php endforeach ?>
            </select></label>
          <label class="post-form__field">Game version <span class="field-hint">e.g. 1.20.1, or 1.19 to 1.21</span>
            <input name="gameVersion" maxlength="60" autocomplete="off"></label>
          <label class="post-form__field">Requires <span class="field-hint">e.g. Fabric + Fabric API, SMAPI</span>
            <input name="requires" maxlength="120" autocomplete="off"></label>
          <label class="post-form__field">Release date <span class="field-hint">2014, 2014-05 or 2014-05-21</span>
            <input name="releaseDate" maxlength="10" pattern="\d{4}(-\d{2}(-\d{2})?)?" placeholder="YYYY-MM-DD" inputmode="numeric" autocomplete="off"></label>
        </div>
        <fieldset class="field-group">
          <legend>Platforms</legend>
          <?= chips('platforms', array_keys(MOD_OS), MOD_OS) ?>
        </fieldset>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">About the mod</h2>
        <label class="post-form__field">Short description <span class="muted">(optional)</span>
          <input type="text" name="shortDescription" maxlength="160" placeholder="One line about the mod, for the cards.">
        </label>
        <label class="post-form__field">Description <span class="req" aria-hidden="true">*</span>
          <textarea name="fullDescription" rows="6" maxlength="5000" placeholder="What does it add? Which ponies? The maker's own description is perfect."></textarea>
        </label>
        <label class="post-form__field">How to install <span class="muted">(optional)</span>
          <textarea name="install" rows="3" maxlength="3000" placeholder="e.g. Install Fabric, then put the .jar in your mods folder."></textarea>
        </label>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">Tags</h2>
<?php $modTags = mod_known_tags(); if ($modTags): ?>
        <fieldset class="field-group">
          <legend>Tags</legend>
          <?= chips('tags', $modTags) ?>
        </fieldset>
<?php endif ?>
        <label class="post-form__field">More tags <span class="field-hint">Separate with commas</span>
          <input name="tags_more" maxlength="300" autocomplete="off" placeholder="e.g. Skins, Mobs, Adventure"></label>
        <fieldset class="field-group">
          <legend>Characters</legend>
          <?= chips('characters', MOD_CHARACTERS, ['M6' => 'Mane 6', 'CMC' => 'Cutie Mark Crusaders', 'OC' => 'Original characters']) ?>
        </fieldset>
        <fieldset class="field-group field-group--warn">
          <legend>Content warnings <span class="field-hint">Please tick these when they apply, they hide the pictures until people choose to see them</span></legend>
          <?= chips('warnings', SUBMIT_WARNINGS, ['NSFW' => '🔞 NSFW (sexual content)', 'Gore' => '🩸 Gore']) ?>
        </fieldset>
      </section>

      <section class="submit-card" id="links-card">
        <h2 class="submit-card__title">Downloads &amp; links</h2>
        <p class="submit-card__text">Where can people download the mod (Modrinth, CurseForge, Nexus…)? <span data-links-required>A link or an uploaded file, please.</span></p>
        <div class="link-rows" id="link-rows" data-group-rows=".link-row" data-group-label=""></div>
<?php $modUpload = in_array($mode, ['mod', 'modfix'], true) && submit_builds_enabled() && $me && user_verified($me); ?>
        <div class="link-actions">
          <button type="button" class="btn btn--ghost link-rows__add" id="add-link">＋ Add a download or link</button>
          <span class="field-hint"><?php if ($modUpload): ?>In each row: paste a link, <strong>or</strong> use ⬆ File to upload the file itself.<?php elseif (submit_builds_enabled()): ?><a href="/login?next=<?= h(rawurlencode($_SERVER['REQUEST_URI'] ?? '/submit')) ?>">Log in</a><?= $me ? ' and confirm your email address' : '' ?> to upload files instead of sharing a link.<?php endif ?></span>
        </div>
<?php if ($modUpload): ?>
        <div id="build-rows" data-max="<?= SUBMIT_BUILD_MAX_FILES ?>" data-max-bytes="<?= submit_build_max_bytes() ?>" hidden></div>
        <p class="field-hint">Uploaded files go to a waiting folder first; they get an archive number and a download on the site when a moderator accepts your submission. At most <?= SUBMIT_BUILD_MAX_FILES ?> files, <?= h((string)round(submit_build_max_bytes() / 1073741824, 1)) ?> GB each.</p>
<?php endif ?>
        <datalist id="mod-os"><?php foreach (MOD_OS as $osLabel): ?><option value="<?= h($osLabel) ?>"><?php endforeach ?></datalist>
        <template id="link-row">
          <div class="link-row link-row--version">
            <label class="post-form__field link-row__type"><span class="visually-hidden">Kind of link</span>
              <select name="link_type[]">
<?php foreach (MOD_LINK_TYPES as $val => $label): ?>
                <option value="<?= h($val) ?>"><?= h($label) ?></option>
<?php endforeach ?>
              </select></label>
            <div class="link-row__url">
              <label class="post-form__field"><span class="visually-hidden">Web address</span>
                <input type="url" name="link_url[]" maxlength="500" placeholder="https://…" autocomplete="off"></label>
<?php if ($modUpload): ?>
              <label class="btn btn--ghost link-row__upload" title="Upload the file itself instead of a link">⬆ File<input type="file" data-row-upload hidden></label>
<?php endif ?>
              <span class="link-row__filename" data-filename hidden></span>
            </div>
            <input type="hidden" name="link_file[]" value="">
            <label class="post-form__field link-row__label"><span class="visually-hidden">Label</span>
              <input name="link_label[]" maxlength="40" placeholder="Label, e.g. Fabric 1.20" autocomplete="off"></label>
            <label class="post-form__field link-row__version"><span class="visually-hidden">Version</span>
              <input name="link_version[]" maxlength="60" placeholder="Version, e.g. 1.4" autocomplete="off"></label>
            <button type="button" class="link-row__remove" aria-label="Remove this link" title="Remove">×</button>
            <div class="link-row__status field-hint" data-status aria-live="polite" hidden></div>
            <details class="link-row__more" data-link-more>
              <summary>About this download <span class="field-hint">optional</span><span class="link-row__more-sum" data-link-more-sum></span></summary>
              <div class="link-row__more-fields">
                <label class="post-form__field"><span>Platforms</span>
                  <input name="link_os[]" maxlength="120" list="mod-os" data-multi-list="mod-os" placeholder="Pick, comma between" autocomplete="off"></label>
<?php $modHints = []; if (!empty($editMod)) foreach (array_keys(MOD_DL_FIELDS) as $hk) $modHints[$hk] = mod_field_text($editMod, $hk); ?>
                <?= mod_dl_inputs([], 'link_mi', $modHints, 'site') ?>
              </div>
              <p class="field-hint">Leave a box empty and the mod's info from above is used for this version.</p>
            </details>
          </div>
        </template>
      </section>

      <section class="submit-card" id="pictures-card">
        <h2 class="submit-card__title">Pictures &amp; videos</h2>
        <p class="submit-card__text">
<?php if ($mode === 'modfix'): ?>
          Put the pictures in the best order, add better ones or remove bad ones. The first picture is the cover.
          Drag them around or use <kbd>←</kbd> <kbd>→</kbd>; ★ makes a picture the cover, ✂ crops, 🗑 removes.
<?php else: ?>
          A few screenshots of the ponies in the game. The first picture becomes the cover: drag them into the best order,
          or use ★ to make one the cover. ✂ crops a picture.
<?php endif ?>
          Up to <?= SUBMIT_MAX_IMAGES ?> new pictures, 5 MB each.</p>
        <ol class="shot-grid" id="shot-grid" aria-label="Pictures, in order"></ol>
        <label class="drop-zone" id="drop-zone">
          <input type="file" id="image-input" accept="image/png,image/jpeg,image/webp,image/gif" multiple>
          <span class="drop-zone__icon" aria-hidden="true">🖼️</span>
          <span class="drop-zone__text"><strong>Choose pictures</strong> or drop them here</span>
        </label>
        <p class="post-form__msg" role="status" id="shots-msg"></p>
        <label class="post-form__field">Or links to pictures <span class="field-hint">One per line</span>
          <textarea name="image_urls" rows="2" maxlength="3000" placeholder="https://…/screenshot1.png"></textarea>
        </label>
        <label class="post-form__field">Videos <span class="field-hint">A trailer or showcase: YouTube links or links to a video file (.mp4, .webm), one per line.</span>
          <textarea name="videos" rows="2" maxlength="3000" placeholder="https://www.youtube.com/watch?v=…"></textarea>
        </label>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">About you</h2>
        <label class="settings-check submit-dev"><input type="checkbox" name="is_dev" value="1"> I made this mod (or I'm part of the team)</label>
        <div class="field-grid">
          <label class="post-form__field"><span>Your name <span class="field-hint">optional</span></span>
            <input name="name" maxlength="60" autocomplete="nickname" value="<?= $me ? h($me['display_name']) : '' ?>" placeholder="So we can credit you"></label>
          <label class="post-form__field"><span>Contact <span class="field-hint">optional</span></span>
            <input name="contact" maxlength="120" placeholder="Discord, email… if we may ask questions"></label>
        </div>
<?php if ($mode === 'mod'): ?>
        <label class="post-form__field">Anything else for the moderators? <span class="field-hint">optional</span>
          <textarea name="note" rows="2" maxlength="3000"></textarea></label>
<?php endif ?>
        <label class="hp" aria-hidden="true">Leave empty <input name="website" tabindex="-1" autocomplete="off"></label>
      </section>

      <div class="submit-actions">
        <button type="submit" class="btn btn--accent submit-actions__send"><?= $mode === 'modfix' ? 'Send correction' : 'Submit mod' ?></button>
        <p class="post-form__msg" role="status" id="submit-msg"></p>
      </div>
      <p class="submit-fine">Only the Pony Games team sees your name and contact info. By submitting you're okay with us showing the mod's info and pictures on the site.</p>
    </form>
<?php elseif ($mode === 'resource'):
    $choices = resource_choices(); ?>
    <form id="resource-form" class="submit-form" enctype="multipart/form-data" novalidate>
      <input type="hidden" name="kind" value="resource">
      <section class="submit-card">
        <h2 class="submit-card__title">The resource</h2>
        <div class="field-grid">
          <label class="post-form__field field-grid__wide">Name <span class="req" aria-hidden="true">*</span>
            <input name="title" required maxlength="150" autocomplete="off" placeholder="e.g. Applejack sprite sheet, Night forest loop"></label>
          <label class="post-form__field field-grid__wide">Made by <span class="field-hint">Separate names with commas</span>
            <input name="authors" maxlength="400" autocomplete="off"></label>
          <label class="post-form__field">License <span class="field-hint">What others may do with it</span>
            <select name="license">
              <option value="">Not sure / not listed</option>
<?php foreach ($choices['licenses'] as $l => $u): ?>
              <option value="<?= h($l) ?>"><?= h($l) ?></option>
<?php endforeach ?>
              <option value="other">Something else…</option>
            </select></label>
          <label class="post-form__field" data-license-other hidden>Which license?
            <input name="license_other" maxlength="60" autocomplete="off"></label>
          <label class="post-form__field">Part of an asset pack? <span class="field-hint">optional</span>
            <input name="assetPack" maxlength="80" list="pack-list" autocomplete="off"></label>
          <datalist id="pack-list"><?php foreach ($choices['packs'] as $p): ?><option value="<?= h($p) ?>"><?php endforeach ?></datalist>
        </div>
        <fieldset class="field-group">
          <legend>Type <span class="req" aria-hidden="true">*</span> <span class="field-hint">Pick all that fit</span></legend>
          <?= chips('tags', $choices['tags']) ?>
        </fieldset>
        <label class="post-form__field">Description <span class="field-hint">What's in it, sizes, formats</span>
          <textarea name="fullDescription" rows="4" maxlength="3000" placeholder="e.g. 12 frames walk cycle, 64×64 PNG, transparent background."></textarea></label>
        <label class="post-form__field">How should people credit you? <span class="field-hint">optional</span>
          <input name="attribution" maxlength="300" autocomplete="off" placeholder="e.g. Music by SylrePony (CC-BY 4.0)"></label>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">Downloads <span class="req" aria-hidden="true">*</span></h2>
        <label class="post-form__field">Where can it be downloaded? <span class="field-hint">One link per line: itch.io, Google Drive, Mega, GitHub…</span>
          <textarea name="downloads" rows="3" maxlength="3000" placeholder="https://…"></textarea></label>
      </section>

      <section class="submit-card" id="pictures-card">
        <h2 class="submit-card__title">Previews</h2>
        <p class="submit-card__text">A few pictures that show what's in it. The first one is the thumbnail: drag to reorder, ★ makes a picture the first, ✂ crops.
          Up to <?= SUBMIT_MAX_IMAGES ?> pictures, 5 MB each. For music or sounds you can skip this.</p>
        <ol class="shot-grid" id="shot-grid" aria-label="Previews, in order"></ol>
        <label class="drop-zone" id="drop-zone">
          <input type="file" id="image-input" accept="image/png,image/jpeg,image/webp,image/gif" multiple>
          <span class="drop-zone__icon" aria-hidden="true">🖼️</span>
          <span class="drop-zone__text"><strong>Choose pictures</strong> or drop them here</span>
        </label>
        <p class="post-form__msg" role="status" id="shots-msg"></p>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">About you</h2>
        <label class="settings-check submit-dev"><input type="checkbox" name="is_dev" value="1"> I made this resource (or I'm part of the team)</label>
        <div class="field-grid">
          <label class="post-form__field"><span>Your name <span class="field-hint">optional</span></span>
            <input name="name" maxlength="60" autocomplete="nickname" value="<?= $me ? h($me['display_name']) : '' ?>" placeholder="So we can credit you"></label>
          <label class="post-form__field"><span>Contact <span class="field-hint">optional</span></span>
            <input name="contact" maxlength="120" placeholder="Discord, email… if we may ask questions"></label>
        </div>
        <label class="post-form__field">Anything else for the moderators? <span class="field-hint">optional</span>
          <textarea name="note" rows="2" maxlength="3000"></textarea></label>
        <label class="hp" aria-hidden="true">Leave empty <input name="website" tabindex="-1" autocomplete="off"></label>
      </section>

      <div class="submit-actions">
        <button type="submit" class="btn btn--accent submit-actions__send">Submit resource</button>
        <p class="post-form__msg" role="status" id="submit-msg"></p>
      </div>
      <p class="submit-fine">Only the Pony Games team sees your name and contact info. Only share things you made yourself or that are free to share.
        By submitting you're okay with us showing the info and pictures on the site.</p>
    </form>
<?php else: ?>
<?php if ($mode === 'fix'): ?>
    <section class="submit-card game-picker" id="game-picker"<?= $editGame ? ' hidden' : '' ?>>
      <h2 class="submit-card__title">Which game?</h2>
      <label class="post-form__field"><span class="visually-hidden">Search for a game</span>
        <input type="search" id="game-picker-search" placeholder="Type a title or maker…" autocomplete="off" aria-controls="game-picker-results">
      </label>
      <ul id="game-picker-results" class="game-picker__results" role="listbox" aria-label="Games"></ul>
    </section>
<?php endif ?>

    <form id="submit-form" class="submit-form" data-mode="<?= $mode ?>" data-edit="<?= $editGame ? h((string)$editGame['id']) : '' ?>"
          enctype="multipart/form-data" novalidate<?= $mode === 'fix' && !$editGame ? ' hidden' : '' ?>>
      <input type="hidden" name="kind" value="<?= $mode === 'fix' ? 'edit' : 'game' ?>">
      <input type="hidden" name="game" value="<?= $editGame ? h((string)$editGame['id']) : '' ?>">

<?php if ($mode === 'fix'): ?>
      <section class="submit-card submit-card--picked">
        <div class="picked-game" id="picked-game"></div>
        <p class="pending-note" id="pending-note" hidden><span aria-hidden="true">⏳</span>
          Someone already suggested a change to this game and it's waiting for a moderator. You can still send yours.</p>
        <label class="post-form__field">What's wrong? <span class="field-hint">Optional if you fix it in the form below</span>
          <textarea name="note" rows="3" maxlength="3000" placeholder="e.g. The download link is dead, here's the new one. Or: this game came out in 2015, not 2013."></textarea>
        </label>
      </section>
<?php endif ?>

      <section class="submit-card">
        <h2 class="submit-card__title">The basics</h2>
        <div class="field-grid">
          <label class="post-form__field field-grid__wide">Title <span class="req" aria-hidden="true">*</span>
            <input name="title" required maxlength="150" autocomplete="off"></label>
          <label class="post-form__field field-grid__wide">Made by <span class="field-hint">Separate names with commas</span>
            <input name="authors" maxlength="400" placeholder="e.g. SylrePony, StudioWhy" autocomplete="off"></label>
          <label class="post-form__field">Status <span class="req" aria-hidden="true">*</span>
            <select name="status" required>
              <option value="">Choose…</option>
<?php foreach (SUBMIT_STATUSES as $val => $label): ?>
              <option value="<?= h($val) ?>"><?= h($label) ?></option>
<?php endforeach ?>
            </select></label>
          <label class="post-form__field">Release date <span class="field-hint">2014, 2014-05 or 2014-05-21</span>
            <input name="releaseDate" maxlength="10" pattern="\d{4}(-\d{2}(-\d{2})?)?" placeholder="YYYY-MM-DD" inputmode="numeric" autocomplete="off"></label>
          <label class="post-form__field">Engine
            <select name="engine">
<?php foreach (SUBMIT_ENGINES as $e): ?>
              <option value="<?= h($e) ?>"><?= h($e === 'UE' ? 'Unreal Engine' : $e) ?></option>
<?php endforeach ?>
              <option value="other">Something else…</option>
            </select></label>
          <label class="post-form__field" data-engine-other hidden>Which engine?
            <input name="engine_other" maxlength="40" autocomplete="off"></label>
          <label class="post-form__field">How long to play?
            <select name="playtime">
<?php foreach (SUBMIT_PLAYTIMES as $p): ?>
              <option value="<?= h($p) ?>"><?= h($p === 'Unknown' ? 'Not sure' : $p) ?></option>
<?php endforeach ?>
            </select></label>
        </div>
        <fieldset class="field-group">
          <legend>Platforms</legend>
          <?= chips('platforms', SUBMIT_PLATFORMS, ['OSX' => 'macOS', 'Web' => 'Web browser']) ?>
        </fieldset>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">About the game</h2>
        <label class="post-form__field">Short description <span class="muted">(optional)</span>
          <input type="text" name="shortDescription" maxlength="160" placeholder="One line about the game, for the game cards.">
        </label>
        <label class="post-form__field">Description <span class="req" aria-hidden="true">*</span>
          <textarea name="fullDescription" rows="6" maxlength="5000" placeholder="What is it about? What do you do in the game? The maker's own description is perfect."></textarea>
        </label>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">Tags</h2>
        <fieldset class="field-group">
          <legend>Genres <span class="field-hint">Pick a few that fit best</span></legend>
          <?= chips('genres', $known['genre']) ?>
        </fieldset>
        <fieldset class="field-group">
          <legend>Style</legend>
          <?= chips('tags', $known['other'], ['G4' => 'G4 (FiM)', 'G5' => 'G5', 'G1-G3' => 'G1 to G3']) ?>
        </fieldset>
        <fieldset class="field-group">
          <legend>Characters</legend>
          <?= chips('characters', SUBMIT_CHARACTERS, ['M6' => 'Mane 6', 'CMC' => 'Cutie Mark Crusaders', 'OC' => 'Original characters']) ?>
        </fieldset>
        <fieldset class="field-group field-group--warn">
          <legend>Content warnings <span class="field-hint">Please tick these when they apply, they hide the pictures until people choose to see them</span></legend>
          <?= chips('warnings', SUBMIT_WARNINGS, ['NSFW' => '🔞 NSFW (sexual content)', 'Gore' => '🩸 Gore']) ?>
        </fieldset>
      </section>

      <section class="submit-card" id="links-card">
        <h2 class="submit-card__title">Downloads &amp; links</h2>
        <p class="submit-card__text">Where can people play, download or follow the game? <span data-links-required>A link or an uploaded file, please.</span></p>
        <label class="post-form__field link-order"><span class="post-form__label">Order of the versions on the game page</span>
          <select name="versionOrder"><?php foreach (VERSION_ORDERS as $k => $l): ?><option value="<?= h($k) ?>"><?= h($k === 'manual' ? 'As ordered here (drag by ⠿, top first)' : $l) ?></option><?php endforeach ?></select>
          <span class="field-hint">A version marked “Recommend” is always listed first.</span></label>
        <div class="link-rows" id="link-rows" data-group-rows=".link-row" data-group-label="link_label[]" data-group-empty="Other links (no platform)"></div>
<?php $rowUpload = in_array($mode, ['new', 'fix'], true) && submit_builds_enabled() && $me && user_verified($me); ?>
        <div class="link-actions">
          <button type="button" class="btn btn--ghost link-rows__add" id="add-link">＋ Add a download or link</button>
          <span class="field-hint"><?php if ($rowUpload): ?>In each row: paste a link, <strong>or</strong> use ⬆ File to upload the file itself.<?php elseif (in_array($mode, ['new', 'fix'], true) && submit_builds_enabled()): ?><a href="/login?next=<?= h(rawurlencode($_SERVER['REQUEST_URI'] ?? '/submit')) ?>">Log in</a><?= $me ? ' and confirm your email address' : '' ?> to upload files instead of sharing a link.<?php endif ?></span>
        </div>
<?php if ($rowUpload): ?>
        <div id="build-rows" data-max="<?= SUBMIT_BUILD_MAX_FILES ?>" data-max-bytes="<?= submit_build_max_bytes() ?>" hidden></div>
        <p class="field-hint">Uploaded files go to a waiting folder first; they get an archive number and a download on the site when a moderator accepts your submission. At most <?= SUBMIT_BUILD_MAX_FILES ?> files, <?= h((string)round(submit_build_max_bytes() / 1073741824, 1)) ?> GB each.</p>
<?php endif ?>
        <datalist id="link-platforms"><?php foreach (SUBMIT_LINK_PLATFORMS as $pl): ?><option value="<?= h($pl) ?>"><?php endforeach ?></datalist>
        <template id="link-row">
          <div class="link-row link-row--version">
            <label class="post-form__field link-row__type"><span class="visually-hidden">Kind of link</span>
              <select name="link_type[]">
<?php foreach (SUBMIT_LINK_TYPES as $val => $label): ?>
                <option value="<?= h($val) ?>"><?= h($label) ?></option>
<?php endforeach ?>
              </select></label>
            <div class="link-row__url">
              <label class="post-form__field"><span class="visually-hidden">Web address</span>
                <input type="url" name="link_url[]" maxlength="500" placeholder="https://…" autocomplete="off"></label>
<?php if ($rowUpload): ?>
              <label class="btn btn--ghost link-row__upload" title="Upload the file itself instead of a link">⬆ File<input type="file" data-row-upload hidden></label>
<?php endif ?>
              <span class="link-row__filename" data-filename hidden></span>
            </div>
            <input type="hidden" name="link_file[]" value="">
            <label class="post-form__field link-row__label"><span class="visually-hidden">Platform or label</span>
              <input name="link_label[]" maxlength="40" placeholder="Platform, e.g. Windows" list="link-platforms" autocomplete="off" title="Pick a platform from the list, or type your own label"></label>
            <label class="post-form__field link-row__version"><span class="visually-hidden">Version</span>
              <input name="link_version[]" maxlength="60" placeholder="Version, e.g. 1.2" autocomplete="off"></label>
            <button type="button" class="link-row__remove" aria-label="Remove this link" title="Remove">×</button>
            <div class="link-row__status field-hint" data-status aria-live="polite" hidden></div>
            <details class="link-row__more" data-link-more>
              <summary>About this version <span class="field-hint">optional</span><span class="link-row__more-sum" data-link-more-sum></span></summary>
              <div class="link-row__more-fields">
<?= submit_version_fields('link') ?>
              </div>
            </details>
          </div>
        </template>
        <?= version_sheet_datalists(array_filter(all_games(), fn($g) => !game_hidden($g))) ?>
      </section>

      <section class="submit-card" id="pictures-card">
        <h2 class="submit-card__title">Pictures &amp; videos</h2>
        <p class="submit-card__text">
<?php if ($mode === 'fix'): ?>
          Put the pictures in the best order, add better ones or remove bad ones. The first picture is the cover.
          Drag them around or use <kbd>←</kbd> <kbd>→</kbd>; ★ makes a picture the cover, ✂ crops, 🗑 removes.
          Nothing changes on the site until a moderator has checked it.
<?php else: ?>
          A cover picture and a few screenshots. The first picture becomes the cover: drag them into the best order,
          or use ★ to make one the cover. ✂ crops a picture.
<?php endif ?>
          Up to <?= SUBMIT_MAX_IMAGES ?> new pictures, 5 MB each.</p>
        <ol class="shot-grid" id="shot-grid" aria-label="Pictures, in order"></ol>
        <label class="drop-zone" id="drop-zone">
          <input type="file" id="image-input" accept="image/png,image/jpeg,image/webp,image/gif" multiple>
          <span class="drop-zone__icon" aria-hidden="true">🖼️</span>
          <span class="drop-zone__text"><strong>Choose pictures</strong> or drop them here</span>
        </label>
        <p class="post-form__msg" role="status" id="shots-msg"></p>
        <label class="post-form__field">Or links to pictures <span class="field-hint">One per line</span>
          <textarea name="image_urls" rows="2" maxlength="3000" placeholder="https://…/screenshot1.png"></textarea>
        </label>
        <label class="post-form__field">Videos <span class="field-hint">A trailer or gameplay: YouTube links or links to a video file (.mp4, .webm), one per line. They're shown after the pictures.</span>
          <textarea name="videos" rows="2" maxlength="3000" placeholder="https://www.youtube.com/watch?v=…"></textarea>
        </label>
      </section>

      <section class="submit-card">
        <h2 class="submit-card__title">About you</h2>
        <label class="settings-check submit-dev"><input type="checkbox" name="is_dev" value="1"> I made this game (or I'm part of the team)</label>
        <div class="field-grid">
          <label class="post-form__field"><span>Your name <span class="field-hint">optional</span></span>
            <input name="name" maxlength="60" autocomplete="nickname" value="<?= $me ? h($me['display_name']) : '' ?>" placeholder="So we can credit you"></label>
          <label class="post-form__field"><span>Contact <span class="field-hint">optional</span></span>
            <input name="contact" maxlength="120" placeholder="Discord, email… if we may ask questions"></label>
        </div>
<?php if ($mode === 'new'): ?>
        <label class="post-form__field">Anything else for the moderators? <span class="field-hint">optional</span>
          <textarea name="note" rows="2" maxlength="3000"></textarea></label>
<?php endif ?>
        <label class="hp" aria-hidden="true">Leave empty <input name="website" tabindex="-1" autocomplete="off"></label>
      </section>

      <div class="submit-actions">
        <button type="submit" class="btn btn--accent submit-actions__send"><?= $mode === 'fix' ? 'Send correction' : 'Submit game' ?></button>
        <p class="post-form__msg" role="status" id="submit-msg"></p>
      </div>
      <p class="submit-fine">Only the Pony Games team sees your name and contact info. By submitting you're okay with us showing the game info and pictures on the site.</p>
    </form>
<?php endif ?>

    <section class="submit-done" id="submit-done" hidden tabindex="-1">
      <img src="/assets/mascot-head.png" alt="" width="96" height="126">
      <h2>Thank you, you're a star!</h2>
      <p data-done-text>A moderator will look at it soon.</p>
      <div class="submit-done__actions">
        <a class="btn btn--accent" href="<?= ['fix' => '/submit?fix', 'resource' => '/submit?resource', 'new' => '/submit', 'mod' => '/submit?mod', 'modfix' => '/submit?mod-fix'][$mode] ?>"><?= ['fix' => 'Fix another game', 'resource' => 'Submit another resource', 'new' => 'Submit another game', 'mod' => 'Submit another mod', 'modfix' => 'Fix another mod'][$mode] ?></a>
        <a class="btn btn--ghost" href="<?= $mode === 'resource' ? '/resources' : ($isMod ? '/mods' : '/games') ?>"><?= $mode === 'resource' ? 'Back to the resources' : ($isMod ? 'Back to the mods' : 'Back to the games') ?></a>
      </div>
    </section>
  </main>
<?php
render_page_end(array_merge(['/js/shot-editor.js'], $mode === 'resource' ? [] : ['/js/row-groups.js', '/js/multi-list.js'], [$mode === 'resource' ? '/js/submit-resource.js' : ($isMod ? '/js/submit-mod.js' : '/js/submit.js')], in_array($mode, ['new', 'fix', 'mod', 'modfix'], true) ? ['/js/submit-builds.js'] : []));

/** The "Game files" / "Mod files" card: files that wait on the file server until a moderator accepts (js/submit-builds.js) */
/** "Upload a file", next to "Add a link" (its files show in submit_builds_card below); '' when it can't be used */
function submit_builds_button(?array $me, bool $mod, string $mode): string
{
    if (!submit_builds_enabled() || !in_array($mode, ['new', 'fix', 'mod', 'modfix'], true)) return '';
    if (!$me || !user_verified($me)) return '<a class="btn btn--ghost build-rows__add" href="#builds-card">⬆ Upload a file</a>';
    return '<label class="btn btn--ghost build-rows__add">⬆ Upload a file<input type="file" id="build-input" hidden></label>';
}

function submit_builds_card(?array $me, bool $mod): void
{
?>
      <div class="submit-card__part" id="builds-card">
        <h3 class="submit-card__subtitle">Uploaded files <span class="field-hint">optional</span></h3>
        <p class="submit-card__text"><?= $mod ? 'Got the mod\'s files (a .jar, .zip, .mcpack…)?' : 'Got the game\'s files (a .zip, .exe, .apk, .swf…)?' ?> Send them here and we keep them safe in the
          <a href="https://games.mare.by<?= $mod ? '/m/' : '' ?>" target="_blank" rel="noopener">pony game archive</a>. They go to a waiting folder first:
          only when a moderator accepts your submission do they get an archive number and a download on the site.
          At most <?= SUBMIT_BUILD_MAX_FILES ?> files, <?= h((string)round(submit_build_max_bytes() / 1073741824, 1)) ?> GB each.</p>
<?php if (!$me): ?>
        <p class="submit-card__text"><a href="/login?next=<?= h(rawurlencode($_SERVER['REQUEST_URI'] ?? '/submit')) ?>">Log in</a> to send files (or share a download link above).</p>
<?php elseif (!user_verified($me)): ?>
        <p class="submit-card__text">Confirm your email address first, then you can send files here.</p>
<?php else: ?>
        <div class="build-rows" id="build-rows" data-max="<?= SUBMIT_BUILD_MAX_FILES ?>" data-max-bytes="<?= submit_build_max_bytes() ?>"></div>
        <template id="build-row">
          <div class="build-row">
            <div class="build-row__file"><strong data-name></strong> <span class="field-hint" data-size></span></div>
            <label class="post-form__field"><span class="visually-hidden">Platform</span>
              <input name="build_label[]" maxlength="40" placeholder="Platform, e.g. Windows" list="link-platforms" autocomplete="off"></label>
            <label class="post-form__field"><span class="visually-hidden">Version</span>
              <input name="build_version[]" maxlength="60" placeholder="Version, e.g. 1.2" autocomplete="off"></label>
            <input type="hidden" name="build_token[]" value="">
            <button type="button" class="link-row__remove" data-remove aria-label="Remove this file" title="Remove">×</button>
            <div class="build-row__status field-hint" data-status aria-live="polite"></div>
<?php if (!$mod): ?>
            <details class="link-row__more build-row__more">
              <summary>About this version <span class="field-hint">optional</span></summary>
              <div class="link-row__more-fields"><?= submit_version_fields('build') ?></div>
            </details>
<?php endif ?>
          </div>
        </template>
<?php endif ?>
      </div>
<?php
}

/** Everything about one version in the submit form (a link or a sent file): <prefix>_status[], _released[], _age[], _author[] and the sheet's fields */
function submit_version_fields(string $prefix): string
{
    $opt = fn(array $list) => implode('', array_map(fn($k, $l) => '<option value="' . h((string)$k) . '">' . h((string)$l) . '</option>', array_keys($list), $list));
    return '<p class="field-hint link-row__more-wide">Leave a box empty and the game\'s info from above is used for this version.</p>'
        . '<label class="link-rec link-row__more-wide" title="A recommended version is listed first for its platform and picked already"><input type="checkbox" data-rec> ★ Recommended version <span class="field-hint">(listed first; one per platform, leave it off for a normal version)</span><input type="hidden" name="' . $prefix . '_rec[]" value=""></label>'
        . '<label class="post-form__field"><span class="post-form__label">Status</span><select name="' . $prefix . '_status[]"><option value="">Pick from the list</option>' . $opt(VERSION_STATUSES) . '</select></label>'
        . '<label class="post-form__field"><span class="post-form__label">Release date</span><input name="' . $prefix . '_released[]" maxlength="10" placeholder="2019-05-01" pattern="\\d{4}(-\\d{2}(-\\d{2})?)?" title="A year (2019), a month (2019-05) or a day (2019-05-01)" autocomplete="off"></label>'
        . '<label class="post-form__field"><span class="post-form__label">32 or 64-bit</span><select name="' . $prefix . '_arch[]"><option value="">Pick from the list</option>' . $opt(DOWNLOAD_ARCHES) . '</select></label>'
        . '<label class="post-form__field"><span class="post-form__label">Age restriction</span><select name="' . $prefix . '_age[]"><option value="">Pick from the list</option>' . $opt(array_combine(VERSION_AGES, VERSION_AGES)) . '</select></label>'
        . '<label class="post-form__field link-row__more-wide"><span class="post-form__label">Creator(s) / publisher</span><input name="' . $prefix . '_author[]" maxlength="300" placeholder="Who made this version, comma between names" autocomplete="off"></label>'
        . version_sheet_inputs([], $prefix . '_sx', 'site');
}
