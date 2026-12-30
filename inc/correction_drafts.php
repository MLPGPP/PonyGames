<?php
/**
 * Corrections (of a game or a mod) edited before they're accepted: Admin → a submission →
 * "Edit before accepting" opens the item with the correction in it in its editor (admin/games.php,
 * admin/mods.php); saving keeps it with the submission ($sd['draft'] = [edit|modedit => id, base, json],
 * its pictures in $sd['shots']), and accepting puts what was changed there into the item.
 */

declare(strict_types=1);
require_once __DIR__ . '/screenshots.php';
require_once __DIR__ . '/submissions.php';
require_once __DIR__ . '/mods.php';

/**
 * The item as it goes in on accept: what was changed in the editor compared to the item at the moment the
 * draft was made (so changes made to it since then stay). $plain: how it goes without a draft.
 */
function correction_apply(array $cur, array $sd, callable $plain): array
{
    if (empty($sd['draft']['json']) || !isset($sd['draft']['base'])) return $plain($cur);
    $then = (array)$sd['draft']['base'];
    $new = (array)$sd['draft']['json'];
    foreach (array_unique(array_merge(array_keys($then), array_keys($new))) as $k) {
        if ($k === 'id' || ($new[$k] ?? null) == ($then[$k] ?? null)) continue;
        if (array_key_exists($k, $new)) $cur[$k] = $new[$k]; else unset($cur[$k]);
    }
    return $cur;
}

/**
 * The pictures a game correction would give the game: tiles for the picture editor. Pictures of the
 * game itself by their path; the correction's new (or cropped) ones as file.php?f=<upload>.
 */
function admin_correction_tiles(array $game, array $sd, bool $mod = false): array
{
    $managed = fn(string $p) => $mod ? folder_shot_parts(MOD_SHOT_FOLDER, $p) !== null : shot_parts($p) !== null;
    $tiles = [];
    if (!empty($sd['shots'])) {
        foreach (submission_shot_items($game, (array)$sd['shots']) as $it) {
            $tiles[] = isset($it['keep']) ? ['path' => $it['keep'], 'managed' => $managed($it['keep'])]
                : ['path' => 'file.php?f=' . $it['upload'], 'managed' => true];
        }
        return $tiles;
    }
    foreach ($mod ? mod_shots($game) : game_shots($game) as $p) $tiles[] = ['path' => $p, 'managed' => $managed($p)];
    foreach ((array)($sd['images'] ?? []) as $f) if (is_string($f)) $tiles[] = ['path' => 'file.php?f=' . $f, 'managed' => true];
    return $tiles;
}

/**
 * The picture editor's new order for a correction (shots_order + shot_files[]) as the correction's
 * picture set ($sd['shots']): kept game pictures, kept or new uploads. Uploads no longer used are deleted.
 */
function admin_correction_shots(array $game, array $sd, array $order, ?array $files, bool $mod = false): array
{
    $current = $mod ? mod_shots($game) : game_shots($game);
    $before = [];
    foreach ((array)($sd['shots'] ?? []) as $s) if (isset($s['upload'])) $before[(string)$s['upload']] = $s;
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $shots = [];
    foreach ($order as $it) {
        $keep = (string)($it['keep'] ?? '');
        if ($keep !== '' && preg_match('#^file\.php\?f=([a-f0-9]{24}\.(?:jpg|png|webp|gif))$#', $keep, $m)) {
            if (is_file(uploads_dir() . '/' . $m[1])) $shots[] = $before[$m[1]] ?? ['upload' => $m[1]];
        } elseif ($keep !== '' && in_array($keep, $current, true)) {
            $shots[] = ['keep' => $keep, 'sha' => shot_hash($keep)];
        } elseif (isset($it['file']) && $files && isset($files['tmp_name'][(int)$it['file']])) {
            $i = (int)$it['file'];
            if ($files['error'][$i] !== UPLOAD_ERR_OK) throw new RuntimeException('A picture didn\'t upload (too big?). Try again.');
            $ext = SHOT_EXTS[$finfo->file($files['tmp_name'][$i])] ?? null;
            if (!$ext || @getimagesize($files['tmp_name'][$i]) === false) throw new RuntimeException('Pictures have to be JPG, PNG, WebP or GIF.');
            $name = bin2hex(random_bytes(12)) . '.' . $ext;
            if (!move_uploaded_file($files['tmp_name'][$i], uploads_dir() . '/' . $name)) throw new RuntimeException('Could not save a picture.');
            $shots[] = ['upload' => $name];
        }
    }
    if (!$shots) throw new RuntimeException('Keep at least one picture.');
    if (count($shots) > 60) throw new RuntimeException('That are a lot of pictures, please keep it under 60.');
    // the correction's uploads that are no longer in it
    $used = array_column($shots, 'upload');
    foreach (array_merge(array_keys($before), array_filter((array)($sd['images'] ?? []), 'is_string')) as $f) {
        if (!in_array($f, $used, true) && preg_match('/^[a-f0-9]{24}\.(jpg|png|webp|gif)$/', $f)) @unlink(uploads_dir() . '/' . $f);
    }
    return $shots;
}

/** Platform and version of a submission's waiting game files, as changed in the editor (subfile[token][label|version]) */
function admin_subfile_details(array $sd, array $post): array
{
    $in = (array)($post['subfile'] ?? []);
    foreach ((array)($sd['files'] ?? []) as $i => $f) {
        $t = (string)($f['token'] ?? '');
        if (!isset($in[$t]) || !is_array($in[$t])) continue;
        $sd['files'][$i]['label'] = mb_substr(trim((string)($in[$t]['label'] ?? '')), 0, 40);
        $sd['files'][$i]['version'] = mb_substr(trim((string)($in[$t]['version'] ?? '')), 0, 30);
    }
    return $sd;
}

/** An open game (or mod: kind 'modedit') correction with a draft to edit (Admin → a submission → "Edit before accepting"): [sub, sd], or null */
function admin_correction_draft(int $subId, string $kind = 'edit'): ?array
{
    $st = db()->prepare("SELECT * FROM submissions WHERE id = ? AND kind = ? AND status = 'open'");
    $st->execute([$subId, $kind]);
    $sub = $st->fetch();
    if (!$sub) return null;
    $sd = json_decode((string)$sub['data'], true) ?: [];
    return !empty($sd['draft']['json']) && is_array($sd['draft']['json']) ? ['sub' => $sub, 'sd' => $sd] : null;
}
