<?php
/**
 * admin-testimonials.php — read them before anybody else does.
 *
 * The whole feature rests on this screen. Nothing a player writes
 * reaches the website or Discord until it is approved here, because
 * whatever they type would otherwise go out under the Skulliance name
 * and a Discord post cannot be recalled.
 *
 * ONE TAP EACH, and it works on a phone: the owner reads these
 * standing up, not at a desk.
 *
 * APPROVING IS WHAT POSTS TO DISCORD. Not submitting. The archive
 * channel is for the good ones, and the only way to know which those
 * are is to have read them.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/testimonials-lib.php';
/* skl_discordmsg() and the webhook credentials. Normally these arrive
   through verify.php, which an admin page has no reason to include --
   so the first approval published to the site and posted nothing. */
include_once __DIR__ . '/webhooks.php';
/*
 * AND THE HOMEPAGE'S OWN READER. The website does not go through this
 * library -- it is included by WordPress, so it reads testimonials
 * through homepage-data.php with its own connection and a five-minute
 * file cache. Which means approving one here and reloading the site can
 * legitimately show nothing, and nothing on this screen could say so.
 * Pulled in read-only, for the count and the cache timestamp.
 */
require_once __DIR__ . '/homepage-data.php';

/* The number homepage.php passes. Asserted equal in the harness -- two
   copies of a limit is how one of them quietly becomes the other. */
if (!defined('TST_HP_LIMIT')) define('TST_HP_LIMIT', 60);

/*
 * THE VERDICT IS TAKEN BEFORE ANY OUTPUT, so a reject can redirect
 * cleanly and an approve's Discord post is not racing the page.
 */
$tst_said = '';
/*
 * CLEARING THE HOMEPAGE'S COPY IS NOT A VERDICT, so it is its own
 * branch and carries no testimonial id. It deletes the cache file; the
 * next visitor to the homepage reads the database again.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hp_refresh'])) {
	$tst_dropped = hp_cache_forget('testimonials');
	$tst_said = $tst_dropped
		? 'Cleared. The homepage reads these again on its next visit.'
		: 'There was no saved copy to clear, so the homepage is already reading them live.';
} else
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tid'])) {
	$tid     = (int) $_POST['tid'];
	$approve = (isset($_POST['verdict']) && $_POST['verdict'] === 'approve');
	$admin   = isset($_SESSION['userData']['user_id']) ? (int) $_SESSION['userData']['user_id'] : 0;
	/*
	 * RE-POST IS ITS OWN VERDICT. The post flag stops a second
	 * approval double-posting, which is right -- and useless when the
	 * first post was REJECTED rather than delivered, because then the
	 * flag is the only thing keeping the testimonial out of the
	 * channel. This lifts it deliberately and sends again, without
	 * touching the status or the note.
	 */
	$revise = (isset($_POST['verdict']) && $_POST['verdict'] === 'revise');
	$repost = (isset($_POST['verdict']) && $_POST['verdict'] === 'repost');
	if ($revise) {
		/* Wording only. Not a verdict, not a re-post: a published
		   testimonial stays published and the player is not asked
		   for anything, which is the whole point of the column. */
		$ok = testimonial_set_public_text($conn, $tid, isset($_POST['public_text']) ? $_POST['public_text'] : '');
		$tst_said = $ok
			? 'Wording saved. That is what the site shows now.'
			: 'Could not save that wording. Run the ALTER in testimonials-schema.md.';
	} else
	if ($repost) {
		testimonial_unpost($conn, $tid);
		$row = testimonial_row($conn, $tid);
		$tst_said = ($row && testimonial_announce($conn, $row))
			? 'Sent to Discord again.'
			: 'Could not send that one. Check the credential above.';
	} else {
		$row = testimonial_review($conn, $tid, $approve, $admin, isset($_POST['note']) ? $_POST['note'] : '');
		/* The announce rule lives in the lib so it can be tested; see
		   testimonial_announce(). */
		if ($row && $approve) testimonial_announce($conn, $row);
		$tst_said = $row ? ($approve ? 'Approved.' : 'Rejected.') : 'Nothing to review there.';
	}
}

include 'header.php';
admin_chrome('testimonials');
?>
<?php include 'admin-css.php'; ?>
<?php

if ($tst_said !== '') echo '<div class="row"><div class="adm"><p class="adm-note">'
	. htmlspecialchars($tst_said) . '</p></div></div>';

/*
 * IS THE DISCORD SIDE ACTUALLY WIRED?
 *
 * Every webhook branch guards with function_exists(), so a credential
 * that is missing OR MISNAMED behaves identically to one that was
 * never set up: nothing posts and nothing complains. The only way to
 * notice is that a channel stays quiet, which is a thing you notice
 * weeks late.
 *
 * So the page says. It checks the exact name webhooks.php reaches for,
 * which is the half a typo lands on.
 */
$tst_hook = function_exists('getTestimonialsWebhook');

$GLOBALS['tst_can_edit'] = testimonials_can_edit($conn);
$ready    = testimonials_ready($conn);
$pending  = $ready ? testimonial_queue($conn, 'pending')  : array();
$live     = $ready ? testimonial_queue($conn, 'approved') : array();
$rejected = $ready ? testimonial_queue($conn, 'rejected') : array();
/* Who met the modal and never wrote anything. Not in the queue above: the
   queue is testimonials, and these players have none. */
$declined = $ready ? testimonial_declined($conn) : array();

?>
<div class="row"><div class="adm">
<?php if (!$ready): ?>
	<p class="adm-note">The <code>testimonials</code> tables do not exist yet.
	   Run the SQL in <code>testimonials-schema.md</code> once and this screen fills itself.
	   Until then the modal never offers and the public pages are unchanged.</p>
<?php else: ?>
	<p class="adm-note">
		<?php if ($tst_hook): ?>
			Discord: <strong>wired</strong>. Approving posts to the testimonials channel.
		<?php else: ?>
			Discord: <strong class="warn">no credential</strong>. Approving still publishes to the
			site; the channel post is skipped. webhooks.php reaches for
			<code>getTestimonialsWebhook()</code> in <code>credentials/webhooks_credentials.php</code>,
			so a different function name reads exactly like this.
		<?php endif; ?>
	</p>
	<h3>Waiting on you (<?php echo count($pending); ?>)</h3>
	<?php if (!$pending): ?><p class="adm-note">Nothing pending.</p><?php endif; ?>
	<?php foreach ($pending as $t) testimonial_admin_card($t, array('approve' => 'Approve', 'reject' => 'Reject'), $GLOBALS['tst_can_edit']); ?>

	<?php
	/*
	 * WHAT THE WEBSITE IS ACTUALLY SHOWING.
	 *
	 * Two numbers, because they can differ for two different reasons
	 * and the screen used to show neither: the homepage keeps its own
	 * five-minute copy, and an approved testimonial can still be held
	 * back by the player. Reading them here also refreshes a stale
	 * copy, which is the common case and fixes itself by being looked
	 * at.
	 *
	 * The timestamp is taken BEFORE the read, or it would always say
	 * "just now" and prove nothing.
	 */
	$tst_when  = hp_cache_when('testimonials_' . TST_HP_LIMIT);
	$tst_site  = hp_testimonials(TST_HP_LIMIT);
	$tst_shown = count($tst_site);
	$tst_should = 0;
	foreach ($live as $t) if (testimonial_public_block($t) === '') $tst_should++;
	/* Relative, not a clock: the server runs behind UTC and an absolute
	   time here would have to say which zone it meant. */
	$tst_age = $tst_when ? max(0, time() - $tst_when) : 0;
	$tst_ago = !$tst_when ? 'none saved'
	         : ($tst_age < 90 ? 'made moments ago'
	         : 'made ' . (int) round($tst_age / 60) . ' minutes ago');
	?>
	<h3>Live on the site (<?php echo count($live); ?>)</h3>
	<p class="adm-msg <?php echo ($tst_shown === $tst_should) ? 'good' : 'warn'; ?>">
		The homepage is showing <strong><?php echo (int) $tst_shown; ?></strong> of these, and
		<strong><?php echo (int) $tst_should; ?></strong> qualify to be shown. It publishes up to
		<?php echo (int) TST_HP_LIMIT; ?>, so the count is not a limit you are near.
		<?php if ($tst_shown !== $tst_should): ?>
			They do not match. The homepage keeps its own copy for
			<?php echo (int) (HP_CACHE_TTL / 60); ?> minutes (<?php echo htmlspecialchars($tst_ago); ?>),
			so a testimonial approved in the last few minutes has not reached it yet. Clearing the
			copy makes the next visitor read them again.
		<?php else: ?>
			Its copy was <?php echo htmlspecialchars($tst_ago); ?> and agrees with this list.
		<?php endif; ?>
	</p>
	<form method="post" class="adm-verdict">
		<input type="hidden" name="hp_refresh" value="1">
		<button type="submit" class="adm-yes">Refresh the homepage</button>
	</form>
	<?php if (!$live): ?><p class="adm-note">Nothing published yet.</p><?php endif; ?>
	<?php
	/* Approve again is how a testimonial that failed to post gets sent:
	   discord_posted is only set once a post actually went out, so a
	   row that never reached Discord will on the next approval. */
	foreach ($live as $t) testimonial_admin_card($t, array('reject' => 'Pull it down', 'repost' => 'Send to Discord'), $GLOBALS['tst_can_edit']);
	?>

	<h3>Not published (<?php echo count($rejected); ?>)</h3>
	<?php if (!$rejected): ?><p class="adm-note">Nothing rejected.</p><?php endif; ?>
	<?php foreach ($rejected as $t) testimonial_admin_card($t, array('approve' => 'Approve after all'), $GLOBALS['tst_can_edit']); ?>

	<?php
	/*
	 * ASKED AND NEVER ANSWERED. Everything above this is a testimonial
	 * somebody wrote; this is the other side of the feature, which had no
	 * screen at all -- the modal was being shown and closed and the only
	 * trace was a counter nobody could read.
	 *
	 * "TIMES ASKED", NOT "TIMES DECLINED", because that is what the table
	 * holds. shown_count is bumped when the ask is DISPLAYED; closing it
	 * writes no event of its own. A decline here is an absence -- asked N
	 * times, wrote nothing -- and the column name says only what is true.
	 */
	?>
	<h3>Asked, never answered (<?php echo count($declined); ?>)</h3>
	<?php if (!$declined): ?>
		<p class="adm-note">Nobody has been asked and passed. Either the modal has not
		   reached anybody yet, or everybody it reached wrote something.</p>
	<?php else: ?>
	<p class="adm-note">The modal is shown at most <?php echo TESTIMONIAL_MAX_NUDGES; ?> times,
	   <?php echo TESTIMONIAL_NUDGE_DAYS; ?> days apart, and the last one says it is the last.
	   Nobody here can be asked more than that.</p>
	<?php /* .adm-table and its scroll wrapper, which every other table on the
	         panel uses -- the wrapper is what stops a four-column table
	         pushing the whole page sideways on a phone. */ ?>
	<div class="adm-tablewrap"><table class="adm-table">
		<thead><tr><th>Player</th><th>Times asked</th><th>Last asked</th><th>Where it stands</th></tr></thead>
		<tbody>
		<?php foreach ($declined as $d): list($state, $says) = testimonial_decline_state($d); ?>
			<tr>
				<td><?php echo htmlspecialchars($d['username']); ?></td>
				<td class="mono"><?php echo (int) $d['shown_count']; ?></td>
				<td class="mono"><?php echo htmlspecialchars($d['last_shown'] ? substr($d['last_shown'], 0, 16) : '--'); ?></td>
				<td class="tst-<?php echo $state; ?>"><?php echo htmlspecialchars($says); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
<?php endif; ?>
</div></div>
<?php $conn->close(); ?>
</html>
