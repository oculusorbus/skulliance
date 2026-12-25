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
/*
 * WHILE THE MASK IS ON, THIS PAGE IS NOT AN ADMIN PAGE.
 *
 * admin_require() reads the session, which IS the other player, so
 * opening this screen mid-impersonation answered "Not found" -- the one
 * screen somebody in that state is most likely to go looking for. The
 * stop above already runs before this line; this sends everything else
 * back out through it rather than into a 404.
 */
require_once __DIR__ . '/lib/impersonate-lib.php';
if (imp_active()) {
	header('Location: admin-impersonate.php?stop=1');
	exit;
}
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
<style>
/*
 * THE PICKER IS THE PAGE, so it has to be usable on a phone.
 *
 * dist/flexbox.css pins .dropdown to `width:300px !important` with a
 * 20px face in a 30px box: a fixed-width control, narrower than the
 * column on a tablet and unshrinkable on a phone, whose own text is
 * clipped top and bottom. Rendering it at 390px is what showed this --
 * the name of the player you are about to become was half a line tall.
 *
 * Scoped under .adm and to this form, so nothing outside the admin
 * panel moves. The !important is answering an !important.
 */
.adm .adm-verdict { display:grid; gap:8px; max-width:520px; }
.adm .adm-verdict .dropdown {
	width:100% !important; max-width:100%; height:auto; min-height:46px;
	padding:10px 12px; font-size:1rem; font-weight:normal; border-radius:6px; }
.adm .adm-verdict input[type="search"] {
	width:100%; box-sizing:border-box; padding:10px 12px; font-size:1rem;
	border-radius:6px; border:1px solid rgba(0,200,160,.25);
	background:#0d1e2e; color:#D6DDDE; }
.adm .adm-verdict button { width:100%; }
.adm .adm-verdict button[disabled] { opacity:.45; cursor:default; }
@media (min-width:620px) {
	.adm .adm-verdict button { width:auto; justify-self:start; }
}
</style>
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
	<h3 id="im-head">View as</h3>
	<?php /* A LIST, NOT A TEXT BOX. The database knows who everybody is,
	         and typing a name from memory is how you end up looking at
	         the wrong account. The filter narrows the list in place --
	         on a phone the select is the native picker, which is the
	         better thing to hand somebody scrolling with a thumb.

	         THE LIST IS NOT IN THIS HTML. It used to be, and building it
	         meant reading every account on the platform while the header
	         had already gone out -- the menu rendered and nothing below
	         it ever did, on the one device it needed to work on. The
	         form ships empty and ajax/admin-impersonate-players.php
	         fills it. Submit is held until it has. */ ?>
	<form method="post" class="adm-verdict" id="im-form">
		<input type="search" id="im-filter" placeholder="Filter by name"
		       autocapitalize="off" autocorrect="off" spellcheck="false"
		       aria-controls="im-pick">
		<select name="as_user" id="im-pick" class="dropdown" size="1"></select>
		<button type="submit" class="adm-yes" id="im-go" disabled>Loading players...</button>
	</form>
	<p class="adm-note" id="im-count">Reading the player list...</p>
	<p class="adm-note">
		Each row says how many NFTs they hold and whether they have a realm, because roster
		size is what the Barracks fault scales with. It opens on Realms.
	</p>
	<script>
	(function () {
		var filter = document.getElementById('im-filter');
		var pick   = document.getElementById('im-pick');
		var count  = document.getElementById('im-count');
		var go     = document.getElementById('im-go');
		var head   = document.getElementById('im-head');
		if (!filter || !pick) return;
		/* The options are kept rather than rebuilt: removing and
		   re-adding them loses the selection every keystroke, and a
		   picker that forgets what you chose is worse than no filter. */
		var all = [];
		function apply() {
			var q = filter.value.trim().toLowerCase();
			var shown = 0, firstVisible = null;
			all.forEach(function (o) {
				var hit = !q || (o.getAttribute('data-name') || '').indexOf(q) !== -1;
				o.hidden = !hit;
				/* hidden alone is ignored by some engines inside a select,
				   so the option is also taken out of the flow. */
				o.style.display = hit ? '' : 'none';
				if (hit) { shown++; if (!firstVisible) firstVisible = o; }
			});
			if (count) count.textContent = q ? (shown + ' of ' + all.length + ' match') : '';
			/* Keep a sensible selection: if what was chosen is now hidden,
			   move to the first thing that is not. Setting the select's
			   VALUE rather than the option's .selected, because that is
			   the only form that unambiguously clears the old one. */
			var chosen = pick.options[pick.selectedIndex];
			if (firstVisible && (!chosen || chosen.style.display === 'none')) {
				pick.value = firstVisible.value;
			}
			return shown;
		}
		filter.addEventListener('input', apply);

		/*
		 * FETCHED, NOT RENDERED. Two thousand option tags are also two
		 * thousand tags of HTML in front of everything else on the page;
		 * this way the screen is up first and the names land into it.
		 */
		fetch('ajax/admin-impersonate-players.php', { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				var list = (d && d.players) || [];
				/* One fragment, one insertion. Appending each option to a
				   live select reflows the picker two thousand times, which
				   on a phone is its own stall. */
				var frag = document.createDocumentFragment();
				list.forEach(function (p) {
					var o = document.createElement('option');
					o.value = p.id;
					o.textContent = p.label;
					o.setAttribute('data-name', p.name || '');
					frag.appendChild(o);
				});
				pick.appendChild(frag);
				all = [].slice.call(pick.options);
				if (head) head.textContent = 'View as (' + list.length + ' players)';
				if (count) count.textContent = '';
				if (go) { go.disabled = list.length === 0; go.textContent = 'View as this player'; }
				if (list.length === 0 && count) count.textContent = 'No players came back.';
				apply();
			})
			.catch(function () {
				if (count) count.textContent = 'The player list did not load. Reload the page.';
			});

		/* Enter in the filter picks the first match rather than submitting
		   whatever was selected before typing. */
		filter.addEventListener('keydown', function (e) {
			if (e.key !== 'Enter') return;
			e.preventDefault();
			/* Only when something actually matched. Submitting on a filter
			   that matches nothing sends whoever was selected BEFORE the
			   typing -- which is the one mistake a picker exists to stop. */
			if (apply() > 0) document.getElementById('im-form').submit();
		});
	})();
	</script>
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
