<?php
/**
 * admin-impersonate.php -- look at the platform as one player sees it.
 *
 * Three fixes in a row for "the Barracks throws me off the page" shipped
 * without anyone on this side ever seeing the fault. It only happens to
 * a player whose NFTs are set up a particular way, on a phone, and every
 * diagnosis came from reading his messages and measuring a different
 * account. This is the shortest route to the actual screen.
 *
 * THE STOP IS HANDLED BEFORE admin_require(), because by then the
 * session is the other player and the admin check would refuse -- which
 * would leave the only way out behind a door the mask cannot open.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/lib/impersonate-lib.php';

/*
 * OUT FIRST, AND WITHOUT THE ADMIN CHECK. Restoring the admin's own
 * identity is the one action that must work while wearing somebody
 * else's, and it only ever restores what this session itself stored.
 */
if (isset($_GET['stop'])) {
	imp_stop($_SESSION);
	header('Location: admin-impersonate.php');
	exit;
}

require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
/* va_find_user(): the same "username, Discord id or user id" lookup the
   Verify a Player screen uses. One spelling of who somebody means. */
require_once __DIR__ . '/lib/verify-admin-lib.php';

$im_said = ''; $im_bad = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['as_user'])) {
	$im_who = va_find_user($conn, $_POST['as_user']);
	if (!$im_who) {
		$im_said = 'No player by that name, Discord id or user id.'; $im_bad = true;
	} else {
		$im_err = imp_start($conn, $_SESSION, (int) $im_who['id'],
		                    (int) $_SESSION['userData']['user_id']);
		if ($im_err !== '') { $im_said = $im_err; $im_bad = true; }
		else { header('Location: realms.php'); exit; }
	}
}

include 'header.php';
admin_chrome('viewas');
?>
<?php include 'admin-css.php'; ?>
<div class="row"><div class="adm">

<?php if ($im_said !== ''): ?>
	<p class="adm-msg <?php echo $im_bad ? 'bad' : 'good'; ?>"><?php
		echo htmlspecialchars($im_said); ?></p>
<?php endif; ?>

	<p class="adm-msg warn">
		<strong>This is a real session, not a preview.</strong> Every page will read their
		NFTs, their realm and their soldiers -- and anything you do will be done by them.
		Points spent are their points; a raid started is their raid. A bar across the top says
		whose account you are in until you leave it.
	</p>
	<p class="adm-note">
		Two things are held back while it is on, because a player's own session does them and
		an impersonated one must not: the six-month login cookie is not rewritten, so your own
		browser never ends up carrying their identity; and Discord role changes are suppressed,
		so looking at an account cannot take roles off the person whose account it is.
	</p>

<?php if (imp_active()): ?>
	<p class="adm-msg good">
		Currently viewing as <strong><?php echo htmlspecialchars(imp_as_name()); ?></strong>.
		<a href="admin-impersonate.php?stop=1">Back to my account</a>.
	</p>
<?php else: ?>
	<h3>View as</h3>
	<form method="post" class="adm-verdict">
		<input type="text" name="as_user" placeholder="pigman"
		       autocapitalize="off" autocorrect="off" spellcheck="false">
		<button type="submit" class="adm-yes">View as this player</button>
	</form>
	<p class="adm-note">
		Username, Discord id or user id. It opens on Realms, which is where the faults have
		been.
	</p>
<?php endif; ?>

	<h3>Reading their setup without wearing it</h3>
	<p class="adm-note">
		If all you need is what they hold and whether their art is cached,
		<a href="admin-verify.php">Verify a Player</a> answers that without touching their
		session at all. Use this one when you need to see the screen.
	</p>
</div></div>
<?php $conn->close(); ?>
</html>
