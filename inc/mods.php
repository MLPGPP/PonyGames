<?php
/**
 * Pony mods for normal games (/mods): their own collection next to the games,
 * in data/mods.json with their own ids (1, 2, 3…), pictures in sm/<mod id>/.
 *
 * data/mods.json:
 *   {
 *     "bases": { "minecraft": {                            // optional, per base game (admin → Mods → Games)
 *       "name": "Minecraft",
 *       "image": "/sm/3/1.png",                              // its card on /mods: one of its mods' pictures,
 *                                                            // "random" (a different one each visit), or none: the newest mod's
 *       "developer": "Mojang", "price": "paid",             // BASE_PRICES
 *       "platforms": ["windows", "osx"],                    // MOD_OS
 *       "about": "…", "links": [ {"label": "Minecraft.net", "url": "https://…"} ]   // where to get it
 *     } },
 *     "mods": [ {
 *       "id": 1, "title": "…", "base": "Minecraft",          // base: the normal game the mod is for
 *       "author": ["…"], "thumbnail": "/sm/1/0.png", "screenshots": [ … ], "videos": [ … ],
 *       "shortDescription": "…", "fullDescription": "…",
 *       "tags": [ {"label": "…", "type": "Other"} ],         // a "warning" tag (NSFW…) blurs the pictures
 *       "gameVersion": "1.20", "requires": "Fabric", "install": "…",
 *       "url": "https://…",                                  // the maker's page
 *       "releaseDate": "2024-05-01", "dateAdded": "2026-12-05",
 *       "downloads": [ {"label": "…", "version": "…", "url": "https://…", "buttonText": "…", "type": "download|web|source", "hidden": true} ],
 *       "hidden": true                                       // only in the admin
 *     } ]
 *   }
 *
 * Pages: /mods (every base game with mods), /mods/<base> (its mods), /mod/<id>-<slug> (a mod).
 */

declare(strict_types=1);
require_once __DIR__ . '/screenshots.php'; // pictures in sm/<id>/, and the admin's content helpers

const MOD_SHOT_FOLDER = 'sm';

/** The whole file: bases and mods */
function mods_data(): array
{
    static $data = null;
    if ($data !== null) return $data;
    $raw = is_file(ROOT . '/data/mods.json') ? json_decode((string)file_get_contents(ROOT . '/data/mods.json'), true) : null;
    $data = ['bases' => (array)($raw['bases'] ?? []), 'mods' => array_values(array_filter((array)($raw['mods'] ?? []), fn($m) => is_array($m) && isset($m['id'])))];
    return $data;
}

/** Every mod, by id (also hidden ones) */
function all_mods(): array
{
    $out = [];
    foreach (mods_data()['mods'] as $m) $out[(string)$m['id']] = $m;
    return $out;
}

/** The mods visitors may see */
function public_mods(): array
{
    return array_filter(all_mods(), fn($m) => empty($m['hidden']));
}

function find_public_mod($id): ?array
{
    $m = all_mods()[(string)$id] ?? null;
    return $m && empty($m['hidden']) ? $m : null;
}

function mod_path(array $m): string
{
    $slug = slugify((string)($m['title'] ?? ''));
    return '/mod/' . $m['id'] . ($slug !== '' ? '-' . $slug : '');
}

function mod_base_slug(string $base): string
{
    return slugify($base) ?: 'other';
}

function mod_base_path(string $base): string
{
    return '/mods/' . mod_base_slug($base);
}

/** What a base game costs */
const BASE_PRICES = ['free' => 'Free', 'freemium' => 'Free to play', 'paid' => 'Paid', 'subscription' => 'Subscription'];
/** Where a game is sold: url host => name (else the host) */
const BASE_STORES = [
    'store.steampowered.com' => 'Steam', 'steampowered.com' => 'Steam', 'epicgames.com' => 'Epic Games Store', 'gog.com' => 'GOG',
    'itch.io' => 'itch.io', 'play.google.com' => 'Google Play', 'apps.apple.com' => 'App Store', 'microsoft.com' => 'Microsoft Store',
    'xbox.com' => 'Xbox', 'nintendo.com' => 'Nintendo eShop', 'playstation.com' => 'PlayStation Store', 'roblox.com' => 'Roblox',
    'minecraft.net' => 'Minecraft.net', 'humblebundle.com' => 'Humble Store',
];

/**
 * What the site knows about a base game (admin → Mods → Games):
 * ['developer', 'price' (BASE_PRICES key or ''), 'platforms' (MOD_OS keys), 'about', 'links' => [['label', 'url']]]
 */
function mod_base_info(string $name): array
{
    $b = (array)(mods_data()['bases'][mod_base_slug($name)] ?? []);
    $links = [];
    foreach ((array)($b['links'] ?? []) as $l) {
        if (!is_array($l) || !preg_match('#^https?://#i', (string)($l['url'] ?? ''))) continue;
        $links[] = ['label' => trim((string)($l['label'] ?? '')) ?: base_store_name((string)$l['url']), 'url' => (string)$l['url']];
    }
    return [
        'developer' => trim((string)($b['developer'] ?? '')),
        'price' => isset(BASE_PRICES[$b['price'] ?? '']) ? (string)$b['price'] : '',
        'platforms' => array_values(array_intersect(array_keys(MOD_OS), (array)($b['platforms'] ?? []))),
        'about' => trim((string)($b['about'] ?? '')),
        'links' => $links,
    ];
}

/** The store a link goes to: "Steam", "GOG"… or the site's host */
function base_store_name(string $url): string
{
    $host = preg_replace('/^www\./', '', strtolower((string)parse_url($url, PHP_URL_HOST)));
    foreach (BASE_STORES as $h => $name) if ($host === $h || str_ends_with($host, '.' . $h)) return $name;
    return $host;
}

/** Does the site know anything about this base game? */
function mod_base_has_info(array $info): bool
{
    return $info['developer'] !== '' || $info['price'] !== '' || $info['platforms'] || $info['about'] !== '' || $info['links'];
}

/** The "where to get the game" box: on its mods list (/mods/<base>) and, small, on a mod's page */
function mod_base_box(string $name, array $info, bool $small = false): string
{
    if (!mod_base_has_info($info)) return '';
    $facts = [];
    if ($info['price'] !== '') $facts[] = '<span class="base-box__price base-box__price--' . h($info['price']) . '">' . h(BASE_PRICES[$info['price']]) . '</span>';
    if ($info['developer'] !== '') $facts[] = '<span>by ' . h($info['developer']) . '</span>';
    if ($info['platforms']) $facts[] = '<span>' . h(implode(', ', array_intersect_key(MOD_OS, array_flip($info['platforms'])))) . '</span>';
    $links = '';
    foreach ($info['links'] as $l) {
        $links .= '<a class="base-box__link" href="' . h($l['url']) . '" target="_blank" rel="noopener noreferrer">' . h($l['label']) . ' <span aria-hidden="true">↗</span></a>';
    }
    return '<aside class="base-box' . ($small ? ' base-box--small' : '') . '" aria-label="About ' . h($name) . '">'
        . '<p class="base-box__title">' . ($small ? 'Get ' . h($name) : 'About ' . h($name)) . '</p>'
        . ($facts ? '<p class="base-box__facts">' . implode('<span class="base-box__dot" aria-hidden="true">·</span>', $facts) . '</p>' : '')
        . (!$small && $info['about'] !== '' ? '<p class="base-box__about">' . nl2br(h($info['about'])) . '</p>' : '')
        . ($links !== '' ? '<p class="base-box__links">' . ($small ? '' : '<span class="base-box__get">Get the game:</span> ') . $links . '</p>' : '')
        . '</aside>';
}

/** A base game's info from the admin form */
function mod_base_from_post(array $p, array $old): array
{
    $b = $old;
    $name = trim((string)($p['base_name'] ?? ''));
    if ($name !== '') $b['name'] = $name;
    $b['developer'] = trim((string)($p['base_developer'] ?? ''));
    $b['price'] = isset(BASE_PRICES[$p['base_price'] ?? '']) ? (string)$p['base_price'] : '';
    $b['platforms'] = array_values(array_intersect(array_keys(MOD_OS), (array)($p['base_platforms'] ?? [])));
    $b['about'] = trim(str_replace("\r\n", "\n", (string)($p['base_about'] ?? '')));
    $links = [];
    foreach (preg_split('/\R/', (string)($p['base_links'] ?? '')) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') continue;
        [$label, $url] = str_contains($line, '|') ? array_map('trim', explode('|', $line, 2)) : ['', $line];
        if (!preg_match('#^https?://\S+$#i', $url)) throw new RuntimeException('Not a link: "' . $line . '" (use "Label | https://…" or just the link)');
        $links[] = ['label' => $label === base_store_name($url) ? '' : $label, 'url' => $url];
    }
    $b['links'] = array_map(fn($l) => array_filter($l, fn($v) => $v !== ''), $links);
    return array_filter($b, fn($v) => $v !== '' && $v !== []);
}

/**
 * The base games that have mods visitors may see, most mods first:
 * [slug => ['name', 'slug', 'mods' => [...], 'image']]
 */
function mod_bases(): array
{
    $extra = mods_data()['bases'];
    $bases = [];
    foreach (public_mods() as $m) {
        $name = trim((string)($m['base'] ?? '')) ?: 'Other games';
        $slug = mod_base_slug($name);
        $bases[$slug] ??= ['name' => (string)($extra[$slug]['name'] ?? $name), 'slug' => $slug, 'mods' => [], 'image' => (string)($extra[$slug]['image'] ?? ''),
            'info' => mod_base_info($name)];
        $bases[$slug]['mods'][] = $m;
    }
    foreach ($bases as &$b) {
        usort($b['mods'], fn($x, $y) => strcmp((string)($y['dateAdded'] ?? ''), (string)($x['dateAdded'] ?? '')) ?: (int)$y['id'] <=> (int)$x['id']);
        $b['image'] = mod_base_image($b['image'], $b['mods']);
    }
    unset($b);
    uasort($bases, fn($x, $y) => count($y['mods']) <=> count($x['mods']) ?: strcasecmp($x['name'], $y['name']));
    return $bases;
}

/**
 * The pictures a base game's card may show: those of its mods that aren't NSFW / Gore
 * (the card isn't blurred), newest mod first. [path => mod title]
 */
function mod_base_pictures(array $mods): array
{
    $out = [];
    foreach ($mods as $m) {
        if (is_nsfw($m)) continue;
        foreach (mod_images($m) as $p) if (!str_starts_with($p, '/assets/')) $out[$p] ??= (string)$m['title'];
    }
    return $out;
}

/** A base game's card picture: the one chosen (admin → Mods → Games), a random one, or the newest mod's */
function mod_base_image(string $chosen, array $mods): string
{
    $pics = mod_base_pictures($mods);
    if ($chosen === 'random' && $pics) return array_rand($pics);
    if ($chosen !== '' && $chosen !== 'random' && (isset($pics[$chosen]) || !folder_shot_parts(MOD_SHOT_FOLDER, $chosen))) return $chosen;
    return $pics ? array_key_first($pics) : game_placeholder(crc32((string)($mods[0]['base'] ?? '')));
}

/** A mod's pictures that are really there (card picture first), or the placeholder */
function mod_images(array $m): array
{
    $out = [];
    foreach (array_merge([(string)($m['thumbnail'] ?? '')], (array)($m['screenshots'] ?? [])) as $p) {
        if (!is_string($p) || $p === '' || in_array($p, $out, true)) continue;
        if (folder_shot_parts(MOD_SHOT_FOLDER, $p) && !is_file(ROOT . '/' . ltrim($p, '/'))) continue;
        $out[] = $p;
    }
    return $out ?: [game_placeholder($m['id'] ?? 0)];
}

/** The pictures as the admin's picture editor keeps them (card picture first) */
function mod_shots(array $m): array
{
    $list = [];
    foreach (array_merge([(string)($m['thumbnail'] ?? '')], (array)($m['screenshots'] ?? [])) as $p) {
        if ($p !== '' && !in_array($p, $list, true)) $list[] = $p;
    }
    return $list;
}

/** Status of a mod (as in the sheet's "source"): value => what the site shows */
const MOD_STATUSES = ['released' => 'Released', 'beta' => 'Beta', 'demo' => 'Demo', 'concept' => 'Concept', 'discontinued' => 'Discontinued'];
/** How a mod is handed out */
const MOD_DISTRIBUTING = ['ftp' => 'Free', 'paid' => 'Paid', 'subscribe' => 'Subscription'];
/** Who's in it (the same words as the sheet's "source") */
const MOD_CHARACTERS = ['M6', 'CMC', 'Secondary cast', 'Background', 'OC', 'Other'];
/** Where a download is handed out: url host => name */
const MOD_DISTRIBUTORS = [
    'modrinth.com' => 'Modrinth', 'curseforge.com' => 'CurseForge', 'nexusmods.com' => 'Nexus Mods', 'github.com' => 'GitHub',
    'gamebanana.com' => 'GameBanana', 'steamcommunity.com' => 'Steam Workshop', 'thunderstore.io' => 'Thunderstore',
    'moddb.com' => 'ModDB', 'planetminecraft.com' => 'Planet Minecraft', 'mods.factorio.com' => 'Factorio Mod Portal',
    'drive.google.com' => 'Cloud storage', 'mega.nz' => 'Cloud storage', 'dropbox.com' => 'Cloud storage',
    'games.mare.by' => 'Archive',
];

/** The download link of a mod build: its own numbers, in the archive's mods folder (as a game build is games.mare.by/<id>) */
function mod_build_url(int|string $id): string
{
    return 'https://games.mare.by/m/' . $id;
}

/** The mod build number in a link like mod_build_url() makes, or '' */
function mod_build_from_url(string $url): string
{
    return preg_match('#^(?:https?://)?games\.mare\.by/m/(\d+)$#i', trim($url), $m) ? $m[1] : '';
}

/** The distributing platform of a link (Modrinth, CurseForge…), or 'Website' */
function mod_distributor_of(string $url): string
{
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    foreach (MOD_DISTRIBUTORS as $h => $name) if ($host === $h || str_ends_with($host, '.' . $h)) return $name;
    return $host === '' ? '' : 'Website';
}

/** A download's distributing platform: the one filled in, or the one its link shows */
function mod_download_distributor(array $d): string
{
    return trim((string)($d['distributor'] ?? '')) ?: (!empty($d['build']) ? 'Archive' : mod_distributor_of((string)($d['url'] ?? '')));
}

/** What a download runs on (as in the sheet's "source": windows, linux, OSX…): value => what the site shows */
/** The platforms a mod download runs on: the same ones as the games */
const MOD_OS = ['windows' => 'Windows', 'web' => 'Web', 'flash' => 'Flash', 'linux' => 'Linux', 'osx' => 'OSX',
    'android' => 'Android', 'ios' => 'iOS', 'vr' => 'VR', 'source' => 'Source code'];

/** The platforms of a download: ["windows", "linux"] (the sheet can hold several, comma-separated) */
function mod_os_list(string $s): array
{
    $out = [];
    foreach (preg_split('/\s*[,;\/]\s*/', strtolower(trim($s))) ?: [] as $x) {
        if ($x === 'mac' || $x === 'macos') $x = 'osx';
        if ($x === 'windows_x32') $x = 'windows';
        if ($x === 'source code' || $x === 'sourcecode') $x = 'source';
        if (isset(MOD_OS[$x])) $out[] = $x;
    }
    return array_values(array_unique($out));
}

/** The platforms of a mod, as the site shows them */
function mod_platforms(array $m): array
{
    $have = [];
    foreach ((array)($m['downloads'] ?? []) as $d) if (empty($d['hidden'])) foreach ((array)($d['platforms'] ?? []) as $o) $have[$o] = true;
    // in the games' order: Windows, Web, Flash, Linux, OSX, …
    return array_values(array_intersect_key(MOD_OS, $have));
}

function next_mod_id(array $mods): int
{
    $max = 0;
    foreach ($mods as $m) $max = max($max, (int)($m['id'] ?? 0));
    return max($max + 1, highest_id_ever('mods') + 1); // never an id a mod had before (deleted since)
}

/** A mod from the admin form */
function mod_from_post(array $p, array $old): array
{
    $t = fn(string $k) => trim((string)($p[$k] ?? ''));
    $m = $old;
    $m['title'] = $t('title');
    $m['base'] = $t('base');
    $m['author'] = lines((string)($p['author'] ?? ''));
    $m['fullDescription'] = trim(str_replace("\r", '', (string)($p['fullDescription'] ?? '')));
    $m['shortDescription'] = game_short_description($m['fullDescription'], $t('shortDescription'));
    $m['gameVersion'] = $t('gameVersion');
    $m['requires'] = $t('requires');
    $m['install'] = trim(str_replace("\r", '', (string)($p['install'] ?? '')));
    $m['url'] = $t('url');
    $m['releaseDate'] = $t('releaseDate');
    $m['status'] = isset(MOD_STATUSES[$t('status')]) ? $t('status') : '';
    $m['distributing'] = isset(MOD_DISTRIBUTING[$t('distributing')]) ? $t('distributing') : '';
    $m['characters'] = array_values(array_intersect(MOD_CHARACTERS, (array)($p['characters'] ?? [])));
    $m['dateAdded'] = $t('dateAdded') ?: ($old['dateAdded'] ?? date('Y-m-d'));

    $tags = [];
    // the ticked chips (tag_chip[<type>][]: the tags that are in use), then the rows; a tag only once
    foreach ((array)($p['tag_chip'] ?? []) as $type => $labels) {
        if (!in_array($type, GAME_TAG_TYPES, true)) continue;
        foreach ((array)$labels as $label) if (($label = trim((string)$label)) !== '') $tags[] = ['label' => $label, 'type' => $type];
    }
    foreach ((array)($p['tag_label'] ?? []) as $i => $label) {
        $label = trim((string)$label);
        if ($label === '') continue;
        $type = (string)($p['tag_type'][$i] ?? 'Other');
        if (in_array(mb_strtolower($label), array_map(fn($x) => mb_strtolower($x['label']), $tags), true)) continue;
        $tags[] = ['label' => $label, 'type' => in_array($type, GAME_TAG_TYPES, true) ? $type : 'Other'];
    }
    // the warning switches: NSFW and Gore (warning tags, they blur the pictures)
    $tags = array_values(array_filter($tags, fn($t) => !in_array(mb_strtolower($t['label']), ['nsfw', 'gore'], true)));
    if (!empty($p['warn_nsfw'])) $tags[] = ['label' => 'NSFW', 'type' => 'warning'];
    if (!empty($p['warn_gore'])) $tags[] = ['label' => 'Gore', 'type' => 'warning'];
    $m['tags'] = $tags;

    $downloads = [];
    foreach ((array)($p['dl_url'] ?? []) as $i => $url) {
        $url = trim((string)$url);
        // a build in the archive's mods folder: its number gives the link
        $build = trim((string)($p['dl_build'][$i] ?? ''));
        if (!preg_match('/^\d+$/', $build)) $build = mod_build_from_url($url);
        if ($build !== '') $url = mod_build_url($build);
        if ($url === '') continue;
        $d = ['label' => trim((string)($p['dl_label'][$i] ?? '')), 'version' => trim((string)($p['dl_version'][$i] ?? '')), 'url' => $url];
        if ($build !== '') {
            $d['build'] = $build;
            if (preg_match('/^[0-9A-F]{32}$/i', $md5 = trim((string)($p['dl_md5'][$i] ?? '')))) $d['md5'] = strtoupper($md5);
        }
        if (($b = trim((string)($p['dl_button'][$i] ?? ''))) !== '') $d['buttonText'] = $b;
        if (($pf = trim((string)($p['dl_distributor'][$i] ?? ''))) !== '' && $pf !== mod_distributor_of($url)) $d['distributor'] = $pf;
        if ($os = mod_os_list((string)($p['dl_os'][$i] ?? ''))) $d['platforms'] = $os;
        if (in_array($type = (string)($p['dl_type'][$i] ?? ''), ['download', 'web', 'source'], true)) $d['type'] = $type;
        if (($p['dl_show'][$i] ?? '') === 'hidden') $d['hidden'] = true;
        $downloads[] = $d;
    }
    $m['downloads'] = $downloads;
    $m['videos'] = lines((string)($p['videos'] ?? ''));
    // visibility like the games: on the site, hidden to check, or archive only (inc/bootstrap.php)
    $vis = (string)($p['visibility'] ?? (!empty($p['hidden']) ? 'review' : 'site'));
    $m = set_game_visibility($m, isset(GAME_VISIBILITY[$vis]) ? $vis : 'site');
    return $m;
}

/** "Fabric + Fabric API" / "Forge, SMAPI" -> ["Fabric", "Fabric API"]: one filter option each */
function mod_requires_list(string $requires): array
{
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/\s*(?:\+|,|;|\/|\band\b)\s*/i', $requires) ?: []), fn($x) => $x !== '')));
}

/** What's wrong with a mod before saving */
function mod_problems(array $m): array
{
    $out = [];
    if ($m['title'] === '') $out[] = 'The title is empty.';
    if ($m['base'] === '') $out[] = 'Fill in which game the mod is for.';
    if ($m['url'] !== '' && !preg_match('#^https?://#i', $m['url'])) $out[] = 'The maker\'s page should start with https://';
    foreach ($m['downloads'] as $d) if (!preg_match('#^https?://#i', $d['url'])) $out[] = 'Download link “' . $d['url'] . '” should start with https://';
    if ($m['releaseDate'] !== '' && !preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $m['releaseDate'])) $out[] = 'Released: use a year, or yyyy-mm-dd.';
    return $out;
}

/** What js/mods.js filters a mod on */
function mod_filter_data(array $m): array
{
    $base = trim((string)($m['base'] ?? '')) ?: 'Other games';
    $tagLabels = array_values(array_map(fn($t) => (string)$t['label'], array_filter((array)($m['tags'] ?? []), fn($t) => is_array($t) && tag_type($t) !== 'warning')));
    return [
        'requires' => mod_requires_list((string)($m['requires'] ?? '')),
        'version' => array_values(array_filter([trim((string)($m['gameVersion'] ?? ''))])),
        'tags' => $tagLabels,
        'os' => mod_platforms($m),
        'platform' => array_values(array_unique(array_filter(array_map('mod_download_distributor', array_filter((array)($m['downloads'] ?? []), fn($d) => empty($d['hidden'])))))),
        'status' => array_values(array_filter([MOD_STATUSES[$m['status'] ?? ''] ?? ''])),
        'baseprice' => array_values(array_filter([BASE_PRICES[mod_base_info($base)['price']] ?? ''])), // what the game itself costs
        // warnings, as on the games list: Gore has its own switch, every other warning (NSFW…) the NSFW one
        'nsfw' => (bool)array_filter((array)($m['tags'] ?? []), fn($t) => is_array($t) && tag_type($t) === 'warning' && mb_strtolower((string)$t['label']) !== 'gore'),
        'gore' => (bool)array_filter((array)($m['tags'] ?? []), fn($t) => is_array($t) && tag_type($t) === 'warning' && mb_strtolower((string)$t['label']) === 'gore'),
        'search' => mb_strtolower(implode(' ', [$m['title'], $base, implode(' ', game_authors($m)), implode(' ', $tagLabels), $m['requires'] ?? '', $m['shortDescription'] ?? ''])),
    ];
}

/** A mod as a card, like the game cards (data-id "m<id>", so no game's numbers land on it) */
function mod_card(array $m): string
{
    $img = mod_images($m)[0];
    $nsfw = is_nsfw($m);
    $authors = game_authors($m);
    $year = preg_match('/^(\d{4})/', (string)($m['releaseDate'] ?? ''), $y) ? $y[1] : '';
    $line = implode(' · ', array_filter([h(implode(', ', $authors)), $year]));
    $tags = '';
    foreach (array_slice(array_filter((array)($m['tags'] ?? []), 'is_array'), 0, 3) as $t) {
        $tags .= '<span class="tag tag--' . h(tag_type($t)) . '">' . h((string)$t['label']) . '</span>';
    }
    $badge = trim((string)($m['gameVersion'] ?? '')) !== '' ? '<span class="card__badge">' . h((string)$m['gameVersion']) . '</span>' : '';
    $item = ['title' => (string)$m['title'], 'added' => (string)($m['dateAdded'] ?? ''), 'released' => (string)($m['releaseDate'] ?? ''), 'mods' => [mod_filter_data($m)]];
    return '<article class="card card--game card--mod" data-id="m' . (int)$m['id'] . '" data-href="' . h(mod_path($m)) . '" data-item="' . h(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">'
        . '<div class="card__thumb-wrap"><img class="card__thumb' . ($nsfw ? ' card__thumb--nsfw' : '') . '" src="' . h($img) . '" alt="' . h((string)$m['title']) . ' thumbnail" loading="lazy" />'
        . ($nsfw ? '<span class="card__nsfw-badge" title="NSFW, hover to preview">🔞</span>' : '') . $badge . '</div>'
        . '<div class="card__body"><h3 class="card__title"><a class="card__link" href="' . h(mod_path($m)) . '">' . h((string)$m['title']) . '</a></h3>'
        . ($line !== '' ? '<p class="card__author">' . $line . '</p>' : '')
        . (trim((string)($m['shortDescription'] ?? '')) !== '' ? '<p class="card__short-desc">' . h((string)$m['shortDescription']) . '</p>' : '')
        . '<div class="card__tags">' . $tags . '</div></div></article>';
}
