<?php
/**
 * Popups ("message of the day"): a window on the site to promote a game (on the site, or
 * elsewhere like Steam) or anything else, with a picture. Made in Admin → Notify.
 * Shown by js/popup.js, which asks api/popup.php for the popup to show; how often a visitor
 * sees it (once, once a day, once per visit, every page) is kept in their browser.
 */

declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

const POPUP_SHOW = [
    'once' => 'Once per visitor',
    'daily' => 'Once a day',
    'visit' => 'Once per visit (until the browser is closed)',
    'always' => 'On every page',
];
const POPUP_WHO = ['all' => 'Everyone', 'members' => 'Logged-in members', 'guests' => 'Visitors who aren\'t logged in'];
const POPUP_IMAGE_EXTS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

function popups_db(): PDO
{
    $pdo = db();
    static $made = false;
    if (!$made) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS popups (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            body TEXT NOT NULL DEFAULT '',
            image TEXT NOT NULL DEFAULT '',        -- /api/popup-image.php?f=<file>, an https:// picture, or '' (the game's own picture)
            game_id TEXT NOT NULL DEFAULT '',      -- a game on the site ('' = a link of its own)
            link TEXT NOT NULL DEFAULT '',         -- https://… or /a-page (when there's no game)
            button TEXT NOT NULL DEFAULT '',       -- text of the button ('' = a default)
            show_how TEXT NOT NULL DEFAULT 'once', -- POPUP_SHOW
            who TEXT NOT NULL DEFAULT 'all',       -- POPUP_WHO
            starts_at INTEGER NOT NULL DEFAULT 0,  -- 0: right away
            ends_at INTEGER NOT NULL DEFAULT 0,    -- 0: until it's switched off
            active INTEGER NOT NULL DEFAULT 1,
            views INTEGER NOT NULL DEFAULT 0,
            clicks INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL,
            by_who TEXT NOT NULL DEFAULT ''
        )");
        $made = true;
    }
    return $pdo;
}

/** The popup a visitor gets now (the newest one that is on, in its dates, and for them), or null */
function popup_current(bool $member): ?array
{
    $now = time();
    $st = popups_db()->prepare("SELECT * FROM popups WHERE active = 1 AND starts_at <= ? AND (ends_at = 0 OR ends_at > ?)
        AND who IN ('all', ?) ORDER BY starts_at DESC, id DESC LIMIT 1");
    $st->execute([$now, $now, $member ? 'members' : 'guests']);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * What the browser gets: {id, version, title, body, image, url, button, external, host, game, show}.
 * A game on the site: its page, its title as a fallback, its picture when there's none of its own.
 */
function popup_public(array $p): ?array
{
    $url = (string)$p['link'];
    $image = (string)$p['image'];
    $gameTitle = '';
    $authors = $tags = [];
    if ((string)$p['game_id'] !== '') {
        $g = find_public_game((string)$p['game_id']);
        if (!$g) return null; // the game is hidden or gone: no popup for it
        $url = game_path($g);
        $gameTitle = (string)($g['title'] ?? '');
        if ($image === '') $image = (string)($g['thumbnail'] ?? '');
        // like the game pop-up: who made it, and a few tags (genres first; no warnings)
        $authors = array_values(array_filter(array_map('strval', is_array($g['author'] ?? null) ? $g['author'] : [(string)($g['author'] ?? '')])));
        foreach ([true, false] as $genres) foreach ((array)($g['tags'] ?? []) as $t) {
            $type = is_array($t) ? mb_strtolower((string)($t['type'] ?? '')) : 'other';
            $label = is_array($t) ? (string)($t['label'] ?? '') : (string)$t;
            if ($label === '' || ($type === 'genre') !== $genres || in_array($type, ['warning', 'black tags'], true)) continue;
            if (count($tags) < 5) $tags[] = ['label' => $label, 'genre' => $genres];
        }
    }
    $external = (bool)preg_match('#^https?://#i', $url);
    return [
        'id' => (int)$p['id'],
        'version' => (int)$p['updated_at'],
        'title' => (string)$p['title'] !== '' ? (string)$p['title'] : $gameTitle,
        'body' => (string)$p['body'],
        'image' => $image,
        'url' => $url,
        'button' => (string)$p['button'] !== '' ? (string)$p['button'] : ($url === '' ? '' : ($gameTitle !== '' ? 'View the game' : ($external ? 'Have a look' : 'Take me there'))),
        'external' => $external,
        'host' => $external ? preg_replace('/^www\./', '', (string)parse_url($url, PHP_URL_HOST)) : '',
        'game' => $gameTitle,
        'authors' => array_slice($authors, 0, 4),
        'tags' => $tags,
        'show' => isset(POPUP_SHOW[$p['show_how']]) ? (string)$p['show_how'] : 'once',
    ];
}

/** The folder with the popups' own pictures: next to the database (not in the site's folders), served by api/popup-image.php */
function popup_image_dir(): string
{
    return dirname(community_db_path()) . '/popups';
}

/** The file of a popup's own picture (from its address), or '' for a link or a game's picture */
function popup_image_file(string $image): string
{
    return preg_match('#^/api/popup-image\.php\?f=([a-f0-9]{24}\.(?:jpg|png|webp|gif))$#', $image, $m) ? $m[1] : '';
}

/** Saves an uploaded picture for a popup: its address (/api/popup-image.php?f=<random>.<ext>) */
function popup_save_image(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('The picture didn\'t upload (too big?).');
    $ext = POPUP_IMAGE_EXTS[(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name'])] ?? null;
    if (!$ext || @getimagesize($file['tmp_name']) === false) throw new RuntimeException('The picture has to be a JPG, PNG, WebP or GIF.');
    if ((int)$file['size'] > 8 * 1048576) throw new RuntimeException('The picture is too big (at most 8 MB).');
    $dir = popup_image_dir();
    if (!is_dir($dir) && !mkdir($dir, 0770, true)) throw new RuntimeException('Could not make the folder for popup pictures.');
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) throw new RuntimeException('Could not save the picture.');
    @chmod($dir . '/' . $name, 0640);
    return '/api/popup-image.php?f=' . $name;
}

/** Deletes a popup's own uploaded picture (not a link or a game's picture) */
function popup_delete_image(string $path): void
{
    if (($f = popup_image_file($path)) !== '') @unlink(popup_image_dir() . '/' . $f);
}

/**
 * Popups that are off or past their last day don't keep their own uploaded picture: it's deleted
 * (a picture link or the game's picture stays). Run when the admin page opens.
 */
function popup_drop_unused_images(): int
{
    $pdo = popups_db();
    $n = 0;
    $st = $pdo->prepare("SELECT id, image FROM popups WHERE image LIKE '/api/popup-image.php%' AND (active = 0 OR (ends_at > 0 AND ends_at <= ?))");
    $st->execute([time()]);
    foreach ($st->fetchAll() as $r) {
        popup_delete_image((string)$r['image']);
        $pdo->prepare("UPDATE popups SET image = '' WHERE id = ?")->execute([(int)$r['id']]);
        $n++;
    }
    return $n;
}
