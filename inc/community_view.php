<?php
/**
 * The community part of a game's page (game.php) and a mod's page (mod.php):
 * reviews, the discussion and the report dialog. Its posts are stored under the
 * page's community id: the game's id, or "m<id>" for a mod (community_items()).
 * The page sets the globals $me (current_user()) and $canAct, and loads
 * js/post-tools.js and js/game.js.
 */

declare(strict_types=1);

/** Reviews and discussion messages ("comment" in the database), newest first, for one game or mod */
function community_posts(string $gid, ?array $me): array
{
$reviews = $comments = $replies = [];
$commentCount = 0;
$myReview = null; // the logged-in member's own review: they can edit it, not post a second one
$ratingDist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
{
    try {
        $cols = 'p.id, p.kind, p.rating, COALESCE(u.display_name, p.name) AS name, p.body, p.created_at, p.edited_at, p.parent_id, p.reply_user, p.reply_to,
                 u.id AS user_id, u.stars, u.avatar_url,
                 (SELECT GROUP_CONCAT(b.badge) FROM user_badges b WHERE b.user_id = u.id) AS badges';
        // reviews and the first message of each discussion thread
        $st = db()->prepare("SELECT $cols FROM posts p LEFT JOIN users u ON u.id = p.user_id
                              WHERE p.game_id = ? AND p.hidden = 0 AND (p.kind = 'review' OR p.parent_id IS NULL) ORDER BY p.created_at DESC LIMIT 60");
        $st->execute([$gid]);
        foreach ($st->fetchAll() as $p) {
            if ($p['kind'] === 'review') $reviews[] = $p; else $comments[] = $p;
        }
        // replies, oldest first under their thread (thread_html() nests them)
        $st = db()->prepare("SELECT $cols FROM posts p LEFT JOIN users u ON u.id = p.user_id
                              WHERE p.game_id = ? AND p.hidden = 0 AND p.kind = 'comment' AND p.parent_id IS NOT NULL ORDER BY p.created_at ASC LIMIT 400");
        $st->execute([$gid]);
        foreach ($st->fetchAll() as $r) $replies[(int)$r['parent_id']][] = $r;
        // a thread whose first message was deleted or hidden: its replies still show, on their own
        $shown = array_map(fn($p) => (int)$p['id'], $comments);
        $lost = array_diff(array_keys($replies), $shown);
        if ($lost) {
            $in = implode(',', array_map('intval', $lost));
            $alive = db()->query("SELECT id FROM posts WHERE id IN ($in) AND hidden = 0")->fetchAll(PDO::FETCH_COLUMN); // older than the 60 shown
            foreach ($lost as $pid) {
                if (in_array($pid, array_map('intval', $alive), true)) continue;
                $comments[] = ['id' => $pid, 'gone' => true, 'created_at' => (int)$replies[$pid][0]['created_at']];
            }
            usort($comments, fn($a, $b) => (int)$b['created_at'] <=> (int)$a['created_at']);
        }
        $st = db()->prepare("SELECT COUNT(*) FROM posts WHERE game_id = ? AND kind = 'comment' AND hidden = 0");
        $st->execute([$gid]);
        $commentCount = (int)$st->fetchColumn();
        if ($me) {
            $st = db()->prepare("SELECT id, rating, body FROM posts WHERE game_id = ? AND kind = 'review' AND user_id = ? ORDER BY id LIMIT 1");
            $st->execute([$gid, (int)$me['id']]);
            $myReview = $st->fetch() ?: null;
        }
        $st = db()->prepare("SELECT rating, COUNT(*) FROM posts WHERE game_id = ? AND kind = 'review' AND hidden = 0 GROUP BY rating");
        $st->execute([$gid]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$r, $n]) $ratingDist[(int)$r] = (int)$n;
    } catch (Throwable $e) {
        // database not available: the page still shows the game
    }
}
    return compact('reviews', 'comments', 'replies', 'commentCount', 'myReview', 'ratingDist');
}

function stars(?float $rating): string
{
    $out = '';
    for ($i = 1; $i <= 5; $i++) {
        $fill = $rating === null ? 0 : max(0, min(1, $rating - ($i - 1)));
        $out .= '<span class="stars__star" style="--fill:' . round($fill * 100) . '%"></span>';
    }
    return '<span class="stars" aria-hidden="true">' . $out . '</span>';
}

function post_html(array $p, string $tag = 'li'): string
{
    global $me, $canAct;
    $when = date('M j, Y', (int)$p['created_at']);
    $mine = $me && !empty($p['user_id']) && (int)$p['user_id'] === (int)$me['id'];
    $edited = !empty($p['edited_at'])
        ? ' <span class="post__edited" title="Edited ' . h(date('M j, Y', (int)$p['edited_at'])) . '">· edited</span>' : '';
    $tool = $mine
        ? '<span class="post__tools"><button type="button" class="post__edit" data-post-edit>Edit</button>'
          . '<button type="button" class="post__edit post__edit--danger" data-post-delete>Delete</button></span>'
        : '<button type="button" class="post__report" data-report-post="' . (int)$p['id'] . '" aria-label="Report this post" title="Report">'
          . '<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 22V4m0 0h13l-2 4 2 4H4"/></svg></button>';
    $rating = $p['kind'] === 'review' && $p['rating'] ? stars((float)$p['rating']) . '<span class="visually-hidden">' . (int)$p['rating'] . ' out of 5 stars</span>' : '';
    $member = !empty($p['user_id']);
    // a member's picture, or the mascot on their own colour; guests keep the letter
    $avatar = !$member ? '' : (!empty($p['avatar_url'])
        ? '<img class="post__avatar" src="' . h($p['avatar_url']) . '" alt="" width="30" height="30" loading="lazy">'
        : pony_avatar_html((int)$p['user_id'], 'post__avatar'));
    $starsChip = $member
        ? '<span class="post__member" title="Pony Games member with ' . (int)$p['stars'] . ' gold star' . ((int)$p['stars'] === 1 ? '' : 's') . '">★ ' . (int)$p['stars'] . '</span>' : '';
    $badgeChips = $member ? badge_chips_html($p['badges'] ?? '') : '';
    $isReply = !empty($p['parent_id']);
    $foot = $p['kind'] === 'comment' && $canAct
        ? '<div class="post__foot"><button type="button" class="post__reply" data-post-reply>'
          . '<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg>Reply</button></div>' : '';
    return '<' . $tag . ' id="post-' . (int)$p['id'] . '" class="post' . ($isReply ? ' post--reply' : '') . ($member ? ' post--member' : '') . ($avatar ? ' post--avatar' : '') . ($mine ? ' post--mine' : '') . '" data-post="' . (int)$p['id'] . '" data-kind="' . h($p['kind']) . '"'
        . ($isReply ? ' data-parent="' . (int)$p['parent_id'] . '"' : '')
        . ($mine ? ' data-body="' . h($p['body']) . '"' . ($p['rating'] ? ' data-rating="' . (int)$p['rating'] . '"' : '') : '') . ' data-initial="' . h(mb_strtoupper(mb_substr(trim((string)$p['name']), 0, 1)) ?: '?') . '">'
        . $avatar
        . '<div class="post__head"><strong class="post__name">' . h($p['name']) . '</strong>' . ($mine ? '<span class="post__you">you</span>' : '') . $starsChip . $badgeChips . $rating
        . '<time class="post__date" datetime="' . date('c', (int)$p['created_at']) . '">' . $when . '</time>' . $edited
        . $tool . '</div>'
        . '<p class="post__body">' . nl2br(h($p['body'])) . '</p>' . $foot . '</' . $tag . '>';
}

/**
 * A discussion thread, Reddit-style: the first message, every reply nested
 * under the message it answers. A reply to a message that was removed hangs
 * under a "removed" placeholder.
 */
function thread_html(array $p, array $replies): string
{
    $root = (int)$p['id'];
    $ids = array_map(fn($r) => (int)$r['id'], $replies);
    $kids = [];
    foreach ($replies as $r) {
        $to = (int)($r['reply_to'] ?? 0) ?: $root;
        if ($to !== $root && !in_array($to, $ids, true)) $to = -$to; // its message is gone: placeholder
        $kids[$to][] = $r;
    }
    // placeholders for removed messages, under the first message
    foreach (array_keys($kids) as $k) if ($k < 0) $kids[$root][] = ['gone' => true, 'id' => $k, 'created_at' => $kids[$k][0]['created_at']];
    if (!empty($kids[$root])) usort($kids[$root], fn($a, $b) => (int)$a['created_at'] <=> (int)$b['created_at']);
    $first = empty($p['gone']) ? post_html($p, 'div') : '<p class="post-gone">This message was removed.</p>';
    return '<li class="thread" data-thread="' . $root . '">' . $first . reply_tree($root, $kids, 1) . '</li>';
}

function reply_tree(int $id, array $kids, int $depth): string
{
    $out = '';
    foreach ($kids[$id] ?? [] as $r) {
        $out .= '<li class="reply-node" data-node="' . (int)$r['id'] . '">'
            . (empty($r['gone']) ? post_html($r, 'div') : '<p class="post-gone">This message was removed.</p>')
            . reply_tree((int)$r['id'], $kids, $depth + 1) . '</li>';
    }
    return '<ul class="post-replies" data-replies data-depth="' . $depth . '">' . $out . '</ul>';
}

/** The reviews and discussion sections; $item: the game or mod (with its community id), $posts: community_posts() */
function community_sections(array $item, array $summary, array $posts): void
{
    global $me, $canAct;
    $game = $item;
    extract($posts);
?>
      <!-- reviews -->
      <section id="reviews" class="game__section" aria-labelledby="reviews-title">
        <h2 id="reviews-title" class="section-title">Reviews <span class="game__count"><?= $summary['reviews'] ?: '' ?></span></h2>
<?php if ($summary['reviews'] > 0): $maxDist = max(1, max($ratingDist)); ?>
        <div class="review-summary">
          <div class="review-summary__score">
            <strong><?= h(number_format((float)$summary['rating'], 1)) ?></strong>
            <?= stars((float)$summary['rating']) ?>
            <span><?= $summary['reviews'] ?> review<?= $summary['reviews'] === 1 ? '' : 's' ?></span>
          </div>
          <ul class="review-summary__bars" aria-label="Ratings breakdown">
<?php foreach ($ratingDist as $r => $n): ?>
            <li><span class="review-summary__label"><?= $r ?> ★</span><span class="review-summary__bar"><span style="width:<?= round($n / $maxDist * 100) ?>%"></span></span><span class="review-summary__n"><?= $n ?></span></li>
<?php endforeach; ?>
          </ul>
        </div>
<?php endif; ?>
        <p class="post-empty" data-empty="review"<?= $reviews ? ' hidden' : '' ?>>No reviews yet. Be the first pony to share what you think!</p>
<?php if (!$canAct): ?>
        <p class="post-login"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
<?php if ($me): ?>
          <span>Confirm your email address to write a review: click the link in the email we sent you. <a href="/account?tab=settings">Send it again</a></span></p>
<?php else: ?>
          <span><a href="/login?next=<?= h(urlencode(game_path($game) . '#reviews')) ?>">Log in</a> or <a href="/login?tab=signup&amp;next=<?= h(urlencode(game_path($game) . '#reviews')) ?>">create an account</a> to write a review.</span></p>
<?php endif; ?>
<?php else: ?>
        <details class="post-compose" id="review-compose"<?= (!$reviews && !$myReview) ? ' open' : '' ?>>
        <summary class="post-compose__toggle"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg> <span data-compose-label><?= $myReview ? 'Edit your review' : 'Write a review' ?></span></summary>
        <form class="post-form" data-kind="review"<?= $myReview ? ' data-editing' : '' ?>>
          <fieldset class="rating-input">
            <legend>Your rating</legend>
<?php for ($i = 5; $i >= 1; $i--): ?>
            <input type="radio" id="rate-<?= $i ?>" name="rating" value="<?= $i ?>" required<?= $myReview && (int)$myReview['rating'] === $i ? ' checked' : '' ?> /><label for="rate-<?= $i ?>" title="<?= $i ?> star<?= $i > 1 ? 's' : '' ?>"><span class="visually-hidden"><?= $i ?> star<?= $i > 1 ? 's' : '' ?></span></label>
<?php endfor; ?>
          </fieldset>
          <p class="post-form__as">Posting as <?= avatar_html($me, 'post-form__avatar') ?> <strong><?= h($me['display_name']) ?></strong> <span class="post-form__rules">· <a href="/rules" target="_blank">Site Rules</a></span></p>
          <label class="post-form__field">Review <textarea name="body" rows="4" maxlength="2000" minlength="10" required placeholder="What did you like? What could be better?"><?= $myReview ? h($myReview['body']) : '' ?></textarea></label>
          <label class="hp" aria-hidden="true">Leave empty <input name="website" tabindex="-1" autocomplete="off" /></label>
          <div class="post-form__foot">
            <button type="submit" class="btn btn--accent"><?= $myReview ? 'Save changes' : 'Post review' ?></button>
            <p class="post-form__msg" role="status"></p>
          </div>
        </form>
        </details>
<?php endif; ?>
        <ul class="post-list" data-list="review">
<?php foreach ($reviews as $p) echo post_html($p); ?>
        </ul>
      </section>

      <!-- discussion (stored as kind "comment") -->
      <section id="discussion" class="game__section" aria-labelledby="discussion-title">
        <h2 id="discussion-title" class="section-title">Discussion <span class="game__count" data-comment-count><?= $commentCount ?: '' ?></span></h2>
<?php if ($canAct): ?>
        <form class="post-form post-form--compact" data-kind="comment">
          <label class="post-form__field post-form__field--body"><span class="visually-hidden">Message</span><textarea name="body" rows="2" maxlength="1500" minlength="2" required placeholder="Ask a question, share a tip or say something nice…"></textarea></label>
          <p class="post-form__as post-form__field--name">as <?= avatar_html($me, 'post-form__avatar') ?> <strong><?= h($me['display_name']) ?></strong> <span class="post-form__rules">· <a href="/rules" target="_blank">Site Rules</a></span></p>
          <label class="hp" aria-hidden="true">Leave empty <input name="website" tabindex="-1" autocomplete="off" /></label>
          <button type="submit" class="btn btn--accent post-form__send">Post</button>
          <p class="post-form__msg" role="status"></p>
        </form>
<?php else: ?>
        <p class="post-login"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
<?php if ($me): ?>
          <span>Confirm your email address to join the discussion: click the link in the email we sent you. <a href="/account?tab=settings">Send it again</a></span></p>
<?php else: ?>
          <span><a href="/login?next=<?= h(urlencode(game_path($game) . '#discussion')) ?>">Log in</a> or <a href="/login?tab=signup&amp;next=<?= h(urlencode(game_path($game) . '#discussion')) ?>">create an account</a> to join the discussion.</span></p>
<?php endif; ?>
<?php endif; ?>
        <ul class="post-list" data-list="comment">
<?php foreach ($comments as $p) echo thread_html($p, $replies[(int)$p['id']] ?? []); ?>
        </ul>
        <p class="post-empty" data-empty="comment"<?= $comments ? ' hidden' : '' ?>>No messages yet. Start the discussion!</p>
      </section>
<?php
}

/** The "Report a problem" dialog (js/game.js) */
function community_report_dialog(array $item): void
{
    $game = $item;
?>
    <!-- report dialog -->
    <dialog id="report-dialog" class="news-dialog report-dialog" aria-labelledby="report-title">
      <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
      <form class="news-dialog__inner report-form" method="dialog">
        <h2 id="report-title" class="news-dialog__title">Report a problem</h2>
        <p class="report-form__about" data-report-about></p>
        <label class="post-form__field">What's wrong?
          <select name="reason" required>
            <option value="">Choose a reason…</option>
            <option>Broken or dead link</option>
            <option>Wrong information</option>
            <option>Missing NSFW / gore tag</option>
            <option>Spam or abuse</option>
            <option>Something else</option>
          </select>
        </label>
        <p class="report-form__fix" data-fix-hint hidden>
          Know the right info or a working link? <a href="<?= isset($game['modId']) ? '/submit?mod-fix=' . (int)$game['modId'] : '/submit?edit=' . h(urlencode((string)($game['id'] ?? ''))) ?>">Suggest the correction directly</a>, then a moderator only has to check it.
        </p>
        <label class="post-form__field">Details (optional) <textarea name="details" rows="3" maxlength="1000"></textarea></label>
        <label class="hp" aria-hidden="true">Leave empty <input name="website" tabindex="-1" autocomplete="off" /></label>
        <div class="post-form__foot">
          <button type="submit" class="btn btn--accent" value="send">Send report</button>
          <p class="post-form__msg" role="status"></p>
        </div>
      </form>
    </dialog>
<?php
}
