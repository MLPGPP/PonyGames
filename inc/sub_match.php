<?php
/**
 * Submissions of new games: is the game already on the site, or in the Google
 * Sheet (but not on the site)? Names are often written a little differently,
 * so this finds the closest ones (admin/index.php, the review screen):
 *  - on the site: the submission can become a correction of that game, with a
 *    choice per field (keep, replace, add) — sub-into;
 *  - only in the sheet: the game can be made with the sheet's id, with a choice
 *    per field between the sheet and the submission — sub-sheet.
 */

declare(strict_types=1);

/** A name for comparing: lower case, without "my little pony"/"mlp", brackets and punctuation */
function title_norm(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = preg_replace('/\b(my little pony|mlp|fim|friendship is magic)\b/u', ' ', $s);
    $s = preg_replace('/[\[\](){}:;,.!?\'"“”‘’\-–—_&+\/\\\\|#~*]+/u', ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/** How alike two names are, 0..100 (100: the same name, also written a bit differently) */
function title_score(string $a, string $b): int
{
    $x = title_norm($a);
    $y = title_norm($b);
    if ($x === '' || $y === '') return 0;
    if ($x === $y) return 100;
    similar_text($x, $y, $pct);
    // one name inside the other ("Pony Rush" and "Pony Rush 2: Deluxe"): close too
    $inside = mb_strlen($x) >= 4 && mb_strlen($y) >= 4 && (str_contains($x, $y) || str_contains($y, $x));
    // the words that tell games apart (not "of", "the", "equestria", "pony"…): few in common keeps the score low
    // ("Ashes of Equestria" and "Map of Equestria" share letters, not a game)
    $stop = ['of', 'the', 'a', 'an', 'and', 'in', 'to', 'equestria', 'equestrian', 'pony', 'ponies', 'my', 'little', 'game'];
    $wx = array_values(array_diff(array_unique(explode(' ', $x)), $stop));
    $wy = array_values(array_diff(array_unique(explode(' ', $y)), $stop));
    if ($wx && $wy) {
        $words = count(array_intersect($wx, $wy)) / max(count($wx), count($wy)) * 100;
        $pct = max(min($pct, $words + 25), $words * .95);
    }
    if ($inside) $pct = max($pct, 80);
    return (int)round($pct);
}

/** True when two names are the same name (ignoring case and spaces) */
function title_same(string $a, string $b): bool
{
    return mb_strtolower(preg_replace('/\s+/u', ' ', trim($a))) === mb_strtolower(preg_replace('/\s+/u', ' ', trim($b)));
}

/** The games of the site with the closest names: [[game, score]], best first */
function closest_games(string $title, array $games, int $n = 5, int $min = 60, string $skipId = ''): array
{
    $out = [];
    foreach ($games as $g) {
        if ((string)($g['id'] ?? '') === $skipId) continue;
        $sc = title_score($title, (string)($g['title'] ?? ''));
        if ($sc >= $min) $out[] = [$g, $sc];
    }
    usort($out, fn($a, $b) => $b[1] <=> $a[1]);
    return array_slice($out, 0, $n);
}

/**
 * Games of the sheet's "source" tab that aren't on the site, with the closest names:
 * [['id', 'name', 'rows' (the export's rows), 'score']], best first.
 */
function closest_sheet_only(string $title, array $export, array $games, int $n = 5, int $min = 60): array
{
    $have = [];
    foreach ($games as $g) $have[(string)$g['id']] = true;
    $out = [];
    foreach ((array)($export['games'] ?? []) as $id => $rows) {
        if (isset($have[(string)$id])) continue;
        $name = src_val(sheet_merged_row($rows), 'title');
        if ($name === '' || src_deleted_game($rows)) continue;
        $sc = title_score($title, $name);
        if ($sc >= $min) $out[] = ['id' => (string)$id, 'name' => $name, 'rows' => $rows, 'score' => $sc];
    }
    usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($out, 0, $n);
}

/** The fields of a submitted game that can go into an existing game, and if they are lists ("add" possible) */
const SUB_INTO_FIELDS = [
    'title' => false, 'authors' => true, 'status' => false, 'releaseDate' => false, 'engine' => false, 'playtime' => false,
    'platforms' => true, 'genres' => true, 'tags' => true, 'warnings' => true, 'characters' => true,
    'shortDescription' => false, 'fullDescription' => false, 'links' => true, 'videos' => true,
];

/**
 * A submitted new game as a correction of an existing game: the chosen fields as "changes"
 * (keep / replace / add). Links are only ever added (replacing them would lose the archive
 * builds' versions and mirrors): they go in 'addLinks'. Returns [changes, addLinks].
 */
function submission_into_changes(array $values, array $base, array $choice): array
{
    $now = game_form_values($base);
    $changes = [];
    $addLinks = [];
    foreach (SUB_INTO_FIELDS as $k => $isList) {
        $how = (string)($choice[$k] ?? 'keep');
        if ($how === 'keep' || !array_key_exists($k, $values)) continue;
        $new = $values[$k];
        if ($new === '' || $new === [] || $new === null) continue;
        if ($k === 'links') {
            $have = array_map(fn($l) => (string)$l['url'], (array)$now['links']);
            foreach ((array)$new as $l) if (!in_array((string)($l['url'] ?? ''), $have, true)) $addLinks[] = $l;
            continue;
        }
        if ($isList && $how === 'add') {
            $merged = array_values((array)($now[$k] ?? []));
            foreach ((array)$new as $x) if (!in_array($x, $merged, true)) $merged[] = $x;
            if ($merged !== array_values((array)($now[$k] ?? []))) $changes[$k] = $merged;
            continue;
        }
        if ($new !== ($now[$k] ?? null)) $changes[$k] = $new;
    }
    return [$changes, $addLinks];
}

/** Links of a submission added to a game as extra downloads (the game's own downloads stay as they are) */
function game_add_links(array $g, array $links): array
{
    if (!$links) return $g;
    $have = array_map(fn($d) => (string)($d['url'] ?? ''), (array)($g['downloads'] ?? []));
    $have[] = (string)($g['url'] ?? '');
    $downloads = array_values((array)($g['downloads'] ?? []));
    foreach ($links as $l) {
        $u = (string)($l['url'] ?? '');
        if ($u === '' || in_array($u, $have, true)) continue;
        $type = (string)($l['type'] ?? 'download');
        if ($type === 'page' && trim((string)($g['url'] ?? '')) === '') { $g['url'] = $u; continue; }
        if ($type === 'social') { $g['socials'] = array_values(array_merge((array)($g['socials'] ?? []), [array_filter(['url' => $u, 'label' => (string)($l['label'] ?? '')], fn($x) => $x !== '')])); continue; }
        [$label, $button, $t] = match ($type) {
            'play' => ['Web', 'Play', 'web'],
            'source' => ['Source code', 'Source code', 'download'],
            'page' => ['Website', 'Author Site', 'source'],
            default => ['Download', 'Download', 'download'],
        };
        $dl = ['label' => (string)($l['label'] ?? '') !== '' ? (string)$l['label'] : $label, 'url' => $u, 'buttonText' => $button, 'type' => $t];
        if (($l['version'] ?? '') !== '') $dl['version'] = (string)$l['version'];
        $downloads[] = $dl + (submission_link_details($l)['_details'] ?? []);
        $have[] = $u;
    }
    $g['downloads'] = $downloads ?: null;
    return $g;
}

/** The fields to choose between the sheet and a submission (sub-sheet): key => label, list? */
const SUB_SHEET_FIELDS = [
    'title' => ['Title', false], 'author' => ['Made by', true], 'status' => ['Status', false], 'releaseDate' => ['Release date', false],
    'engine' => ['Engine', false], 'playtime' => ['Playtime', false], 'platforms' => ['Platforms', true], 'tags' => ['Tags', true],
    'characters' => ['Characters', true], 'shortDescription' => ['Short description', false], 'fullDescription' => ['Description', false],
    'url' => ['Website', false], 'downloads' => ['Downloads', true], 'videos' => ['Videos', true],
];

/** One field of a game as text, for the choice table */
function sub_field_text(array $g, string $k): string
{
    $v = $g[$k] ?? null;
    if ($k === 'tags') return implode(', ', array_map(fn($t) => is_array($t) ? (string)($t['label'] ?? '') : (string)$t, (array)$v));
    if ($k === 'downloads') return implode("\n", array_map(fn($d) => trim(($d['label'] ?? '') . ' ' . ($d['version'] ?? '')) . ': ' . ($d['url'] ?? ''), (array)$v));
    if (is_array($v)) return implode(', ', array_map(fn($x) => is_scalar($x) ? (string)$x : json_encode($x), $v));
    return trim((string)$v) === 'Unknown' ? '' : (string)$v;
}

/** The game made from the sheet's rows, with per field the sheet's or the submission's value (or both, for lists) */
function sub_pick_from_sheet(array $sheetGame, array $subGame, array $choice): array
{
    $g = $sheetGame;
    foreach (SUB_SHEET_FIELDS as $k => [$label, $isList]) {
        $how = (string)($choice[$k] ?? 'sheet');
        if ($how === 'sub') {
            if (array_key_exists($k, $subGame)) $g[$k] = $subGame[$k]; else unset($g[$k]);
        } elseif ($how === 'both' && $isList) {
            $merged = array_values((array)($sheetGame[$k] ?? []));
            $key = fn($x) => $k === 'downloads' ? (string)($x['url'] ?? '') : ($k === 'tags' ? mb_strtolower((string)($x['label'] ?? '')) : (is_scalar($x) ? mb_strtolower((string)$x) : json_encode($x)));
            $seen = array_map($key, $merged);
            foreach ((array)($subGame[$k] ?? []) as $x) if (!in_array($key($x), $seen, true)) { $merged[] = $x; $seen[] = $key($x); }
            $g[$k] = $k === 'downloads' ? ($merged ?: null) : $merged;
        }
    }
    if ($chars = array_diff((array)($g['characters'] ?? []), ['Unknown'])) $g['characters'] = array_values($chars);
    return $g;
}
