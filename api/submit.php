<?php
/**
 * Receives the forms of submit.php (multipart, sent by js/submit.js).
 *   kind=game  a new game
 *   kind=resource  a new resource (asset) for the resources page
 *   kind=edit  corrections for an existing game (game=<id>); when the pictures were
 *              changed, shots_order is the new order: [{keep: path} | {file: n, cropOf?}]
 *              where n is the index in images[]
 *   kind=mod      a new pony mod (inc/mod_submissions.php)
 *   kind=modedit  corrections for a mod (mod=<id>; stored with game_id "m<id>"), pictures as for kind=edit
 * Stored for review in /admin -> Submissions. Returns JSON.
 */

declare(strict_types=1);
require __DIR__ . '/../inc/screenshots.php'; // also loads inc/submissions.php
require_once __DIR__ . '/../inc/discord.php';
require_once __DIR__ . '/../inc/mod_submissions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $message, int $code = 400, ?string $field = null): never
{
    reply(['error' => $message, 'field' => $field], $code);
}

/**
 * The new set of pictures of a correction (shots_order): [{keep: path} | {file: n, cropOf}],
 * or null when nothing changed. $item: the game or mod (its thumbnail and screenshots).
 */
function submission_shot_order(array $item): ?array
{
    $raw = json_decode((string)($_POST['shots_order'] ?? ''), true);
    if (!is_array($raw)) return null;
    $current = game_shots($item);
    $shotOrder = [];
    $keeps = [];
    foreach ($raw as $it) {
        if (!is_array($it)) continue;
        if (isset($it['keep']) && in_array($it['keep'], $current, true) && !in_array($it['keep'], $keeps, true)) {
            $shotOrder[] = ['keep' => $it['keep']];
            $keeps[] = $it['keep'];
        } elseif (isset($it['file']) && is_int($it['file']) && $it['file'] >= 0 && $it['file'] < SUBMIT_MAX_IMAGES) {
            $crop = isset($it['cropOf']) && in_array($it['cropOf'], $current, true) ? $it['cropOf'] : '';
            $shotOrder[] = ['file' => $it['file'], 'cropOf' => $crop];
        }
    }
    $hasNew = (bool)array_filter($shotOrder, fn($x) => isset($x['file']));
    if (!$hasNew && array_column($shotOrder, 'keep') === $current) return null; // nothing really changed
    if (!$shotOrder) fail('Please keep at least one picture.', 400, 'images');
    if (count($shotOrder) > 60) fail('That are a lot of pictures, please keep it under 60.', 400, 'images');
    return $shotOrder;
}

$saved = [];
$savedAt = []; // index in images[] => stored file
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Method not allowed', 405);
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'pony-games') fail('Bad request');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
        fail('Bad origin', 403);
    }
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        fail('That was too much to upload at once. Try fewer or smaller pictures.', 413);
    }
    post_unpack(); // the rows' fields, packed in one by the form (inc/bootstrap.php)
    if (!empty($_POST['website'])) reply(['ok' => true]); // honeypot

    $kind = in_array($_POST['kind'] ?? '', ['edit', 'resource', 'mod', 'modedit'], true) ? $_POST['kind'] : 'game';
    $game = null;
    if ($kind === 'edit') {
        $game = find_public_game($_POST['game'] ?? '');
        if (!$game) fail('Please pick the game you want to correct.', 400, 'game');
    }
    if ($kind === 'modedit') {
        $mod = find_public_mod((string)($_POST['mod'] ?? ''));
        if (!$mod) fail('Please pick the mod you want to correct.', 400, 'mod');
        $game = ['id' => 'm' . $mod['id']] + $mod; // stored as game_id "m<id>", its pictures are checked like a game's
    }
    $isFix = $kind === 'edit' || $kind === 'modedit'; // a correction: only what changed, pictures as a new order

    $str = function (string $key, int $max, string $what, bool $multiline = false): string {
        $v = (string)($_POST[$key] ?? '');
        $v = preg_replace($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', $multiline ? '' : ' ', $v) ?? '';
        $v = trim(str_replace("\r\n", "\n", $v));
        if (mb_strlen($v) > $max) fail("The $what is too long (at most $max characters).", 400, $key);
        return $v;
    };
    $pick = function (string $key, array $allowed): array {
        $in = array_map('strval', (array)($_POST[$key] ?? []));
        return array_values(array_intersect($allowed, $in)); // keeps our order, drops unknown values
    };
    $url = fn(string $u) => preg_match('#^https?://[^\s<>"]+\.[^\s<>"]+$#i', $u) && strlen($u) <= 500;

    $note = $str('note', 3000, 'note', true);
    $name = $str('name', 60, 'name');
    $contact = $str('contact', 120, 'contact info');
    $isDev = !empty($_POST['is_dev']);
    $account = current_user();
    if ($account && $name === '') $name = (string)$account['display_name'];

    if ($kind === 'mod' || $kind === 'modedit') {
    /* ---------------- a mod, or a correction to one ---------------- */
    $v = mod_values_from_post($str, $pick, $url, fn(string $m, string $f) => fail($m, 400, $f));
    // rows of "Downloads & links" with an uploaded file instead of a link (link_file[] = its upload token)
    $linkFiles = [];
    foreach ((array)($_POST['link_file'] ?? []) as $i => $ftok) {
        $ftok = trim((string)$ftok);
        if ($ftok === '') continue;
        if (trim((string)($_POST['link_url'][$i] ?? '')) !== '') fail('A row has a link and an uploaded file: keep one of the two in each row.', 400, 'links');
        $os = mod_os_list((string)($_POST['link_os'][$i] ?? ''));
        $linkFiles[] = ['token' => $ftok, 'label' => mb_substr(trim((string)($_POST['link_label'][$i] ?? '')), 0, 40), 'version' => mb_substr(trim((string)($_POST['link_version'][$i] ?? '')), 0, 60),
            'det' => array_filter(['platforms' => $os, 'info' => mod_dl_info_from_post($_POST, 'link_mi', $i)])];
    }
    if ($kind === 'mod') {
        if (!$v['links'] && !$linkFiles && !array_filter((array)($_POST['build_token'] ?? []))) fail('Please add a link where the mod can be downloaded, or upload its file.', 400, 'links');
        if ($v['fullDescription'] === '') fail('Please tell us a bit about the mod.', 400, 'fullDescription');
    }
    $imageUrls = array_values(array_filter(array_map('trim', preg_split('/\s+/', $str('image_urls', 3000, 'list of picture links', true)) ?: [])));
    foreach ($imageUrls as $u) if (!$url($u)) fail('One of the picture links doesn\'t look like a web address.', 400, 'image_urls');
    $data = ['values' => $v];
    $shotOrder = null;
    if ($kind === 'modedit') {
        $changes = mod_changes($v, $mod);
        $shotOrder = submission_shot_order($game);
        if (!$changes && !$imageUrls && $shotOrder === null && trim($note) === '' && !array_filter((array)($_POST['build_token'] ?? [])) && empty($linkFiles)) {
            fail('You didn\'t change anything yet. Fix the wrong info in the form, or tell us what\'s wrong in the note.', 400, 'note');
        }
        $data = ['changes' => $changes];
    }
    $data['imageUrls'] = $imageUrls;
    } elseif ($kind === 'resource') {
    /* ---------------- a resource ---------------- */
    $choices = resource_choices();
    $v = [];
    $v['name'] = $str('title', 150, 'name');
    if (mb_strlen($v['name']) < 2) fail('Please give the resource a name.', 400, 'title');
    $authors = array_values(array_filter(array_map('trim', explode(',', $str('authors', 400, 'list of makers')))));
    if (count($authors) > 12) fail('Please list at most 12 makers.', 400, 'authors');
    foreach ($authors as $a) if (mb_strlen($a) > 60) fail('One of the maker names is too long.', 400, 'authors');
    $v['author'] = $authors;
    $v['tags'] = $pick('tags', $choices['tags']);
    if (!$v['tags']) fail('Please pick at least one type.', 400, 'tags');
    $lic = (string)($_POST['license'] ?? '');
    if ($lic === 'other') $lic = $str('license_other', 60, 'license name');
    elseif ($lic !== '' && !isset($choices['licenses'][$lic])) $lic = '';
    $v['license'] = $lic;
    $v['assetPack'] = $str('assetPack', 80, 'asset pack name');
    $v['description'] = $str('fullDescription', 3000, 'description', true);
    $v['attribution'] = $str('attribution', 300, 'credit line', true);
    $downloads = [];
    foreach (preg_split('/\s+/', $str('downloads', 3000, 'list of download links', true)) ?: [] as $u) {
        if ($u === '') continue;
        if (!$url($u)) fail('One of the download links doesn\'t look like a web address (it should start with https://).', 400, 'downloads');
        $downloads[] = $u;
    }
    if (!$downloads) fail('Please add at least one link where the resource can be downloaded.', 400, 'downloads');
    if (count($downloads) > 10) fail('Please share at most 10 download links.', 400, 'downloads');
    $v['downloads'] = array_values(array_unique($downloads));
    $data = ['values' => $v, 'imageUrls' => []];
    } else {

    /* ---------------- the game fields ---------------- */
    $v = [];
    $v['title'] = $str('title', 150, 'title');
    if (mb_strlen($v['title']) < 1) fail('Please fill in the title of the game.', 400, 'title');
    $authors = array_values(array_filter(array_map('trim', explode(',', $str('authors', 400, 'list of makers')))));
    if (count($authors) > 12) fail('That are a lot of makers! Please list at most 12.', 400, 'authors');
    foreach ($authors as $a) if (mb_strlen($a) > 60) fail('One of the maker names is too long.', 400, 'authors');
    $v['authors'] = $authors;
    $v['status'] = (string)($_POST['status'] ?? '');
    if (!isset(SUBMIT_STATUSES[$v['status']])) fail('Please choose a status.', 400, 'status');
    $v['releaseDate'] = $str('releaseDate', 10, 'release date');
    if ($v['releaseDate'] !== '' && !preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $v['releaseDate'])) {
        fail('Please write the release date like 2014, 2014-05 or 2014-05-21.', 400, 'releaseDate');
    }
    $engine = (string)($_POST['engine'] ?? 'Unknown');
    if ($engine === 'other') $engine = $str('engine_other', 40, 'engine name');
    elseif (!in_array($engine, SUBMIT_ENGINES, true)) $engine = 'Unknown';
    $v['engine'] = $engine ?: 'Unknown';
    $v['playtime'] = in_array($_POST['playtime'] ?? '', SUBMIT_PLAYTIMES, true) ? $_POST['playtime'] : 'Unknown';
    $v['platforms'] = $pick('platforms', SUBMIT_PLATFORMS);
    $known = known_tags();
    $v['genres'] = $pick('genres', $known['genre']);
    $v['tags'] = $pick('tags', $known['other']);
    $v['warnings'] = $pick('warnings', SUBMIT_WARNINGS);
    $v['characters'] = $pick('characters', SUBMIT_CHARACTERS);
    $v['shortDescription'] = $str('shortDescription', 160, 'short description');
    $v['fullDescription'] = $str('fullDescription', 5000, 'description', true);

    $links = [];
    $types = (array)($_POST['link_type'] ?? []);
    $linkFiles = []; // rows with an uploaded file instead of a link (link_file[] = its upload token)
    $labels = (array)($_POST['link_label'] ?? []);
    $versions = (array)($_POST['link_version'] ?? []);
    $urls = (array)($_POST['link_url'] ?? []);
    // each version's own details (status, release date, age restriction, creators); a form without
    // them (an old page still open) keeps what the game has
    $hasDetails = isset($_POST['link_status']);
    $curDetails = [];
    $curSheet = []; // the game's own sheet fields per link (a correction)
    if ($kind === 'edit' && isset($game)) foreach (game_form_values($game)['links'] as $cl) $curSheet[$cl['url']] = (array)($cl['sheet'] ?? []);
    if (!$hasDetails && $kind === 'edit' && isset($game)) foreach (game_form_values($game)['links'] as $cl) $curDetails[$cl['url']] = array_intersect_key($cl, array_flip(['status', 'released', 'age', 'author', 'sheet', 'recommended', 'arch']));
    foreach ($urls as $i => $u) {
        $u = trim((string)$u);
        $ftok = trim((string)($_POST['link_file'][$i] ?? ''));
        if ($u === '' && $ftok === '') continue;
        if ($u !== '' && $ftok !== '') fail('A row can have a link or an uploaded file, not both. Remove one of them.', 400, 'links');
        if ($ftok === '' && !$url($u)) fail('One of the links doesn\'t look like a web address (it should start with https://).', 400, 'links');
        $t = (string)($types[$i] ?? 'download');
        $t = isset(SUBMIT_LINK_TYPES[$t]) ? $t : 'download';
        if ($ftok !== '' && !in_array($t, ['download', 'play', 'source'], true)) $t = 'download'; // an uploaded file is a download
        // a version only for what can be played or downloaded
        $ver = in_array($t, ['download', 'play', 'source'], true) ? mb_substr(trim((string)($versions[$i] ?? '')), 0, 60) : '';
        $det = ['status' => '', 'released' => '', 'age' => '', 'author' => '', 'sheet' => []];
        if (in_array($t, ['download', 'play', 'source'], true)) {
            if (!$hasDetails) $det = ($curDetails[$u] ?? []) + $det;
            else {
                $st = (string)($_POST['link_status'][$i] ?? '');
                if (isset(VERSION_STATUSES[$st])) $det['status'] = $st;
                $rel = trim((string)($_POST['link_released'][$i] ?? ''));
                if ($rel !== '' && !preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $rel)) fail('A release date should look like 2019, 2019-05 or 2019-05-01.', 400, 'links');
                $det['released'] = $rel;
                $det['age'] = mb_substr(trim((string)($_POST['link_age'][$i] ?? '')), 0, 20);
                $det['arch'] = isset(DOWNLOAD_ARCHES[$a = (string)($_POST['link_arch'][$i] ?? '')]) ? $a : '';
                $det['author'] = implode(', ', array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 80), explode(',', (string)($_POST['link_author'][$i] ?? '')))))));
                // the rest of what the archive's sheet keeps about a version (inc/version_fields.php)
                $det['sheet'] = version_sheet_from_post($_POST, 'link_sx', $i) ?? ($curDetails[$u]['sheet'] ?? []);
                // fields the form doesn't show (screenshots link and id, added to the sheet) stay as the game has them
                foreach (array_merge(VERSION_SHEET_BACKEND, VERSION_SHEET_AUTO) as $bk) if (isset($curSheet[$u][$bk])) $det['sheet'][$bk] = $curSheet[$u][$bk];
                $det['sheet'] = version_sheet_clean($det['sheet']);
                $det['recommended'] = ($_POST['link_rec'][$i] ?? '') === '1';
            }
            $det['recommended'] = (bool)($det['recommended'] ?? false);
        }
        if ($ftok !== '') {
            // an uploaded file in this row: it becomes one of the submission's files (below), not a link
            $linkFiles[] = ['token' => $ftok, 'label' => mb_substr(trim((string)($labels[$i] ?? '')), 0, 40), 'version' => $ver, 'det' => $det];
            continue;
        }
        $links[] = ['type' => $t, 'label' => mb_substr(trim((string)($labels[$i] ?? '')), 0, 40), 'url' => $u, 'version' => $ver] + $det;
    }
    // no limit for a normal game (some have many versions); only a guard against a form filled by a bot
    if (count($links) > 1000) fail('That are too many links in one go.', 400, 'links');
    $v['links'] = $links;
    // how the versions are listed on the game page (inc/version_fields.php), kept as its label
    if (isset($_POST['versionOrder'])) {
        $vo = (string)$_POST['versionOrder'];
        $v['versionOrder'] = VERSION_ORDERS[isset(VERSION_ORDERS[$vo]) ? $vo : ''];
    }

    // trailers / gameplay videos, one per line: YouTube or a video file
    $v['videos'] = parse_video_lines($str('videos', 3000, 'list of videos', true), $badVideos);
    if ($badVideos) fail('"' . mb_substr($badVideos[0], 0, 80) . '" isn\'t a YouTube link or an https link to a video file (.mp4, .webm, ...).', 400, 'videos');
    if (count($v['videos']) > SUBMIT_MAX_VIDEOS) fail('Please share at most ' . SUBMIT_MAX_VIDEOS . ' videos.', 400, 'videos');

    if ($kind === 'game') {
        // a link, or an uploaded file (it gets its download when the submission is accepted)
        if ($v['status'] !== 'Upcoming' && !$links && !$linkFiles && !array_filter((array)($_POST['build_token'] ?? []))) fail('Please add a link where the game can be found, or upload its files.', 400, 'links');
        if ($v['fullDescription'] === '') fail('Please tell us a bit about the game.', 400, 'fullDescription');
    }

    $imageUrls = array_values(array_filter(array_map('trim', preg_split('/\s+/', $str('image_urls', 3000, 'list of picture links', true)) ?: [])));
    foreach ($imageUrls as $u) if (!$url($u)) fail('One of the picture links doesn\'t look like a web address.', 400, 'image_urls');

    /* ---------------- what changed (corrections) ---------------- */
    if ($kind === 'edit') {
        // what the game has that the form has no box for (a character or platform outside its lists, from the
        // sheet): kept as it is, so it isn't taken out (or counted as a change)
        $curNow = game_form_values($game);
        foreach (['characters' => SUBMIT_CHARACTERS, 'platforms' => SUBMIT_PLATFORMS, 'genres' => $known['genre'], 'tags' => $known['other'], 'warnings' => SUBMIT_WARNINGS] as $k => $list) {
            $lower = array_map('mb_strtolower', $list);
            $keep = array_filter((array)($curNow[$k] ?? []), fn($x) => !in_array(mb_strtolower((string)$x), $lower, true));
            if ($keep) $v[$k] = array_values(array_unique(array_merge($v[$k], $keep)));
        }
    }
    $data = ['values' => $v];
    if ($kind === 'edit') {
        $cur = game_form_values($game);
        $changes = [];
        foreach ($v as $k => $val) {
            $a = $val;
            $b = $cur[$k] ?? null;
            // order doesn't matter for these lists
            if (in_array($k, ['platforms', 'genres', 'tags', 'warnings', 'characters'], true)) {
                sort($a);
                $b = (array)$b;
                sort($b);
            }
            // the form shows the links per platform (js/row-groups.js): only an order change within a platform counts
            if ($k === 'links') {
                $a = submission_links_grouped((array)$a);
                $b = submission_links_grouped((array)$b);
            }
            if ($k === 'engine' && $val === 'Unknown' && ($b === '' || $b === 'Unknown')) continue;
            if ($k === 'playtime' && $val === 'Unknown' && ($b === '' || $b === 'Unknown')) continue;
            if ($a != $b) $changes[$k] = $val;
        }
        // the pictures: new order, removed, cropped or added ones
        $shotOrder = submission_shot_order($game);
        if (!$changes && !$imageUrls && $shotOrder === null && trim($note) === '' && !array_filter((array)($_POST['build_token'] ?? [])) && empty($linkFiles)) {
            fail('You didn\'t change anything yet. Fix the wrong info in the form, or tell us what\'s wrong in the note.', 400, 'note');
        }
        $data = ['changes' => $changes];
    }
    $data['imageUrls'] = $imageUrls;

    } // end of games and corrections

    // game (or mod) files the member uploaded (api/submit-build.php): waiting on the file server, no build id yet
    $linkFiles ??= [];
    if ($kind !== 'resource' && (array_filter((array)($_POST['build_token'] ?? [])) || $linkFiles)) {
        require_once __DIR__ . '/../inc/submit_builds.php';
        $me = current_user();
        $ups = $_SESSION['sub_build_uploads'] ?? [];
        $bLabels = (array)($_POST['build_label'] ?? []);
        $bVersions = (array)($_POST['build_version'] ?? []);
        $files = [];
        foreach ((array)($_POST['build_token'] ?? []) as $i => $t) {
            $t = (string)$t;
            $u = $ups[$t] ?? null;
            if ($t === '' || !$u || !$me || (int)$u['user'] !== (int)$me['id'] || ($u['md5'] ?? '') === '') continue; // not (fully) uploaded
            $file = ['token' => $t, 'name' => $u['name'], 'size' => (int)$u['size'], 'md5' => $u['md5'],
                'label' => mb_substr(trim((string)($bLabels[$i] ?? '')), 0, 40), 'version' => mb_substr(trim((string)($bVersions[$i] ?? '')), 0, 60)];
            // "About this version" of the file: status, release date, age, makers and the sheet's other fields
            $det = [];
            if (isset(VERSION_STATUSES[$st = (string)($_POST['build_status'][$i] ?? '')])) $det['status'] = $st;
            if (preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $rel = trim((string)($_POST['build_released'][$i] ?? '')))) $det['released'] = $rel;
            if (($age = mb_substr(trim((string)($_POST['build_age'][$i] ?? '')), 0, 20)) !== '') $det['age'] = $age;
            if ($au = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 80), explode(',', (string)($_POST['build_author'][$i] ?? ''))))))) $det['author'] = $au;
            if ($sx = version_sheet_from_post($_POST, 'build_sx', $i)) $det['sheet'] = $sx;
            if (($_POST['build_rec'][$i] ?? '') === '1') $det['recommended'] = true; // listed first for its platform
            if (isset(DOWNLOAD_ARCHES[$a = (string)($_POST['build_arch'][$i] ?? '')])) $det['arch'] = $a;
            if ($det) $file['details'] = $det;
            $files[] = $file;
        }
        // files uploaded in a row of "Downloads & links": that row's platform, version and "About this version"
        foreach ($linkFiles as $lf) {
            $u = $ups[$lf['token']] ?? null;
            if (!$u || !$me || (int)$u['user'] !== (int)$me['id'] || ($u['md5'] ?? '') === '') continue; // not (fully) uploaded
            $file = ['token' => $lf['token'], 'name' => $u['name'], 'size' => (int)$u['size'], 'md5' => $u['md5'], 'label' => $lf['label'], 'version' => $lf['version']];
            $ld = $lf['det'];
            $det = [];
            if (isset(VERSION_STATUSES[(string)($ld['status'] ?? '')])) $det['status'] = (string)$ld['status'];
            if (($r = (string)($ld['released'] ?? '')) !== '') $det['released'] = $r;
            if (($a = (string)($ld['age'] ?? '')) !== '') $det['age'] = $a;
            if ($au = array_values(array_filter(array_map('trim', explode(',', (string)($ld['author'] ?? '')))))) $det['author'] = $au;
            if (!empty($ld['sheet'])) $det['sheet'] = $ld['sheet'];
            if (!empty($ld['recommended'])) $det['recommended'] = true;
            if (isset(DOWNLOAD_ARCHES[(string)($ld['arch'] ?? '')])) $det['arch'] = (string)$ld['arch'];
            if (!empty($ld['platforms'])) $det['platforms'] = array_values($ld['platforms']); // a mod file: what it runs on
            if (!empty($ld['info'])) $det['info'] = (array)$ld['info']; // ... and its own info (status, tags, description…)
            if ($det) $file['details'] = $det;
            $files[] = $file;
        }
        if (count($files) > SUBMIT_BUILD_MAX_FILES) fail('At most ' . SUBMIT_BUILD_MAX_FILES . ' files per submission.', 400, 'builds');
        if ($files) {
            $data['files'] = $files;
            $GLOBALS['SUB_FILES_SENT'] = array_column($files, 'token'); // forgotten in the session once the submission is saved
        }
    }

    // limits: 6 an hour / 25 a day per address; logged-in members 60 an hour / 250 a day per account
    $rateUser = current_user();
    if ($rateUser) {
        $rateKey = 'u' . (int)$rateUser['id'];
        if (!rate_ok_for($rateKey, 'submit', 60, 3600) || !rate_ok_for($rateKey, 'submit-day', 250, 86400)) {
            fail('Thanks for all the help! You sent a lot already: please wait a bit before sending more.', 429);
        }
    } elseif (!rate_ok('submit', 6, 3600) || !rate_ok('submit-day', 25, 86400)) {
        fail('Thanks for all the help! Please wait a bit before sending more. Log in to send more: members can send up to 60 an hour (250 a day).', 429);
    }

    /* ---------------- pictures ---------------- */
    $files = $_FILES['images'] ?? null;
    if ($files && is_array($files['name'])) {
        $count = 0;
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $bad = function (string $msg) use (&$saved): never {
            foreach ($saved as $f) @unlink(uploads_dir() . '/' . $f);
            fail($msg, 400, 'images');
        };
        foreach ($files['name'] as $i => $origName) {
            if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            if ($isFix && $shotOrder === null) continue; // pictures of a correction always come with the order
            if (++$count > SUBMIT_MAX_IMAGES) $bad('Please upload at most ' . SUBMIT_MAX_IMAGES . ' pictures.');
            if ($files['error'][$i] !== UPLOAD_ERR_OK || $files['size'][$i] > SUBMIT_MAX_IMAGE_BYTES) {
                $bad('Each picture can be at most 5 MB.');
            }
            $mime = $finfo->file($files['tmp_name'][$i]);
            if (!isset($exts[$mime]) || @getimagesize($files['tmp_name'][$i]) === false) {
                $bad('Pictures have to be JPG, PNG, WebP or GIF.');
            }
            $file = bin2hex(random_bytes(12)) . '.' . $exts[$mime];
            if (!move_uploaded_file($files['tmp_name'][$i], uploads_dir() . '/' . $file)) throw new RuntimeException('could not store upload');
            $saved[] = $file;
            $savedAt[$i] = $file;
        }
    }
    if ($isFix && $shotOrder !== null) {
        // the new set of pictures; kept ones get a fingerprint so they're found again if the files get renamed
        $shots = [];
        foreach ($shotOrder as $it) {
            if (isset($it['keep'])) {
                $shots[] = ['keep' => $it['keep'], 'sha' => shot_hash($it['keep'])];
            } elseif (isset($savedAt[$it['file']])) {
                $shots[] = $it['cropOf'] !== ''
                    ? ['upload' => $savedAt[$it['file']], 'cropOf' => $it['cropOf'], 'cropSha' => shot_hash($it['cropOf'])]
                    : ['upload' => $savedAt[$it['file']]];
            }
        }
        // uploads that aren't in the order aren't needed
        $inOrder = array_column($shots, 'upload');
        foreach ($saved as $k => $f) if (!in_array($f, $inOrder, true)) { @unlink(uploads_dir() . '/' . $f); unset($saved[$k]); }
        $saved = array_values($saved);
        if (!$shots) fail('Please keep at least one picture.', 400, 'images');
        $data['shots'] = $shots;
    }
    $data['images'] = $saved;

    db()->prepare('INSERT INTO submissions (kind, game_id, data, note, is_dev, name, contact, user_id, ip_hash, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$kind, $game ? (string)$game['id'] : null, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                   $note, $isDev ? 1 : 0, $name, $contact, $account ? (int)$account['id'] : null, ip_hash(), time()]);
    discord_submission_new((int)db()->lastInsertId()); // to the moderators' Discord channel, if set up
    foreach ($GLOBALS['SUB_FILES_SENT'] ?? [] as $t) unset($_SESSION['sub_build_uploads'][$t]); // they belong to the submission now
    reply(['ok' => true], 201);
} catch (Throwable $e) {
    foreach ($saved as $f) @unlink(uploads_dir() . '/' . $f);
    error_log('submit api: ' . $e->getMessage());
    fail('Something went wrong on our side. Please try again later.', 500);
}
