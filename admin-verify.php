<?php
/**
 * admin-verify.php -- re-verify a player's wallets while they are still
 * in the chat window.
 *
 * A player spent a day with no fighters and a count stuck at 17 of 26,
 * and all anybody could do was tell him to press Refresh and wait. This
 * is the screen that looks, acts, and says what happened.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/verify.php';          // verifyNFTs(), the Cardano verifier
require_once __DIR__ . '/lib/verify-window.php';
require_once __DIR__ . '/lib/verify-admin-lib.php';

/*
 * THE RUN HAPPENS BEFORE ANY OUTPUT, because it can take tens of seconds
 * and because verifyNFTs() echoes progress of its own -- which belongs in
 * the buffer this throws away, not down the middle of the page.
 *
 * AND ONE CHAIN PER REQUEST. Looking a player up costs nothing; each
 * chain is a separate button and a separate, short request. See the note
 * on the POST block.
 */
$av_reps = array(); $av_who = null; $av_said = ''; $av_chains = array();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['player'])) {
	$av_who = va_find_user($conn, $_POST['player']);
	if (!$av_who) {
		$av_said = 'No player by that name, Discord id or user id.';
	} else {
		/*
		 * EVERY CHAIN THEY HOLD ON -- BUT ONE PER PRESS.
		 *
		 * REPORTED: "pigman has 38 nfts and it's showing 26... verify
		 * player is saying nothing is different according to the chain",
		 * then "his nfts are on robinhood chain, not cardano". This page
		 * only ever ran the Cardano verifier, so it faithfully re-read a
		 * chain he holds nothing on and truthfully reported no change.
		 *
		 * The first fix for that ran every chain in one request, and
		 * REPORTED STRAIGHT BACK: "Verify Player doesn't load on
		 * mobile". Of course it does not -- three chain passes in series
		 * is minutes of held connection, and a phone gives up long
		 * before PHP does. set_time_limit() buys time from the wrong
		 * party: the browser is the one that has to wait.
		 *
		 * So looking a player up is now FREE -- it lists their chains
		 * and what each currently holds, no network at all -- and each
		 * chain is a button that runs that one pass. Every request is
		 * one chain long.
		 */
		$av_chains = va_player_chains($conn, (int) $av_who['id']);
		if (!$av_chains) {
			$av_said = 'That player has no wallet connected on any chain.';
		} else {
			/*
			 * PUTTING A WIPE BACK. A run that cleared somebody and
			 * rebuilt nothing is refused and restored automatically now,
			 * but that is no help to a player it already happened to --
			 * their rows are sitting at user_id = 0 and the snapshot is
			 * long gone. This counts them, and assigns them only when
			 * told to twice.
			 */
			$av_restore_n = 0; $av_restore_chain = 0; $av_restored = 0;
			if (isset($_POST['restore_chain'])) {
				$av_restore_chain = (int) $_POST['restore_chain'];
				if (in_array($av_restore_chain, $av_chains, true)) {
					$av_restore_n = va_restore_unowned($conn, (int) $av_who['id'],
					                                   $av_restore_chain, false);
					if (!empty($_POST['restore_confirm']) && $av_restore_n > 0) {
						$av_restored = va_restore_unowned($conn, (int) $av_who['id'],
						                                  $av_restore_chain, true);
					}
				}
			}

			$av_pick = isset($_POST['chain']) ? (int) $_POST['chain'] : 0;
			if ($av_pick && in_array($av_pick, $av_chains, true)) {
				@set_time_limit(120);
				ob_start();
				$av_reps[] = va_run_user($conn, (int) $av_who['id'], null, $av_pick);
				ob_end_clean();
			}
		}
	}
}

include 'header.php';
admin_chrome('verifynow');
?>
<?php include 'admin-css.php'; ?>
<?php
$av_open     = skl_verify_window_active();
?>
<div class="row"><div class="adm">

<?php if ($av_open): ?>
	<p class="adm-msg warn">
		<strong>A verification pass is running right now.</strong> While it is, players it has
		not reached yet own nothing as far as the database is concerned -- that is normal and it
		settles when the pass finishes. Anyone listed below may simply be mid-pass, and a manual
		run now would be fighting it. Give it a few minutes.
	</p>
<?php endif; ?>

<?php if ($av_said !== ''): ?>
	<p class="adm-msg bad"><?php echo htmlspecialchars($av_said); ?></p>
<?php endif; ?>

<?php if ($av_reps && $av_who): ?>
	<?php foreach ($av_reps as $av_rep): ?>
	<p class="adm-msg <?php
		echo (!$av_rep['ok'] || $av_rep['failed']) ? 'warn' : 'good'; ?>">
		<strong><?php echo htmlspecialchars($av_who['username']); ?>
			&middot; <?php echo htmlspecialchars($av_rep['label']); ?>:</strong>
		<?php echo htmlspecialchars(va_says($av_rep)); ?>
	</p>
	<?php if (!empty($av_rep['failed'])): ?>
	<div class="adm-tablewrap"><table class="adm-table">
		<thead><tr><th><?php echo htmlspecialchars($av_rep['label']); ?>: could not be read</th></tr></thead>
		<tbody>
		<?php foreach ($av_rep['failed'] as $av_addr): ?>
			<tr><td class="mono"><?php echo htmlspecialchars($av_addr); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php endif; ?>
	<?php endforeach; ?>
<?php endif; ?>

<?php if ($av_who && $av_chains): ?>
	<div class="adm-card">
		<h4><?php echo htmlspecialchars($av_who['username']); ?></h4>
		<p class="adm-note">One row per chain they have a wallet on. A chain that is not
		   listed is one they have never connected a wallet for, which is a different thing
		   from holding nothing on it. <strong>Each button runs that chain only</strong> -
		   running all of them in one go is minutes of waiting and a phone gives up first.</p>
		<?php /*
		 * ONE BLOCK PER CHAIN, NOT A FOUR-COLUMN TABLE.
		 *
		 * Reported with a screenshot from a phone: the table ran off the
		 * right edge and the Verify buttons -- the only controls on the
		 * card -- were past it. A horizontally scrolling table is a
		 * reasonable way to show DATA somebody can skim; it is a bad way
		 * to show a CONTROL, because a control that is off screen may as
		 * well not exist. These stack instead, and the button is full
		 * width underneath its own numbers.
		 */ ?>
<?php if (!empty($av_restored)): ?>
		<p class="adm-msg good"><strong>Put back:</strong> <?php echo (int) $av_restored; ?>
		   NFT<?php echo $av_restored === 1 ? '' : 's'; ?> on
		   <?php echo htmlspecialchars(va_chains()[$av_restore_chain]['label'] ?? ''); ?>
		   now belong to <?php echo htmlspecialchars($av_who['username']); ?> again.</p>
<?php elseif (!empty($av_restore_n)): ?>
		<div class="adm-card" style="border-color:#e8b24a">
			<h4>Put <?php echo (int) $av_restore_n; ?> unowned NFT<?php
				echo $av_restore_n === 1 ? '' : 's'; ?> back?</h4>
			<p class="adm-note">There are <strong><?php echo (int) $av_restore_n; ?></strong>
			   NFTs on <?php echo htmlspecialchars(va_chains()[$av_restore_chain]['label'] ?? ''); ?>
			   with no owner at all. If this player is the only one who has been cleared on that
			   chain recently, they are theirs and this puts them back. <strong>If somebody else
			   has been cleared too, this would hand you their NFTs as well</strong> - that is
			   the judgement, and it is yours.</p>
			<form method="post" style="margin:0">
				<input type="hidden" name="player"
				       value="<?php echo htmlspecialchars($av_who['username']); ?>">
				<input type="hidden" name="restore_chain" value="<?php echo (int) $av_restore_chain; ?>">
				<input type="hidden" name="restore_confirm" value="1">
				<button type="submit" class="adm-yes">Yes, give them all
					<?php echo (int) $av_restore_n; ?></button>
			</form>
		</div>
<?php endif; ?>
		<div class="av-chains">
<?php
$av_all = va_chains();
foreach ($av_chains as $av_c):
	$av_lbl = isset($av_all[$av_c]['label']) ? $av_all[$av_c]['label'] : ('chain ' . $av_c);
	$av_w   = count(va_wallets($conn, (int) $av_who['id'], $av_c));
	$av_n   = count(va_owned_ids($conn, (int) $av_who['id'], $av_c));
?>
			<?php /* A DIV, NOT A FORM. Two actions live in this card and
			         forms cannot nest, which is why the restore used to
			         sit outside the card as a third grid item -- reading
			         as a peer of the chains rather than as part of one. */ ?>
			<div class="av-chain">
				<div class="av-chain-head">
					<strong><?php echo htmlspecialchars($av_lbl); ?></strong>
					<span><?php echo (int) $av_w; ?> wallet<?php echo $av_w === 1 ? '' : 's'; ?>
					      &middot; holds <strong><?php echo (int) $av_n; ?></strong></span>
				</div>
				<form method="post" style="margin:0">
					<input type="hidden" name="player"
					       value="<?php echo htmlspecialchars($av_who['username']); ?>">
					<input type="hidden" name="chain" value="<?php echo (int) $av_c; ?>">
					<button type="submit" class="small-button av-chain-go">Verify <?php
						echo htmlspecialchars($av_lbl); ?></button>
				</form>
<?php if ($av_n === 0): ?>
				<form method="post" style="margin:0">
					<input type="hidden" name="player"
					       value="<?php echo htmlspecialchars($av_who['username']); ?>">
					<input type="hidden" name="restore_chain" value="<?php echo (int) $av_c; ?>">
					<button type="submit" class="av-chain-undo">Look for unowned <?php
						echo htmlspecialchars($av_lbl); ?> NFTs</button>
				</form>
<?php endif; ?>
			</div>
<?php endforeach; ?>
		</div>
	</div>
<?php endif; ?>

	<h3>Re-verify one player</h3>
	<p class="adm-note">
		Username, Discord id or user id. Looking somebody up costs nothing - it lists the
		chains they have a wallet on and what each holds right now. Then <strong>one button
		per chain</strong>, because running them all in one request takes minutes and a
		phone gives up first. It used to run Cardano and only Cardano, which meant a player
		whose NFTs are on another chain got a truthful &ldquo;nothing is different&rdquo;
		about a chain they hold nothing on. Verifying clears their rows for that chain and
		rebuilds them from
		the chain, which is what the player's own Refresh button does -- the difference is that
		you can do it for them, and this says afterwards what changed. If anything stops it
		halfway, what they held is put straight back.
	</p>
	<form method="post" class="adm-verdict">
		<input type="text" name="player" placeholder="pigman"
		       value="<?php echo $av_who ? htmlspecialchars($av_who['username']) : ''; ?>"
		       autocapitalize="off" autocorrect="off" spellcheck="false">
		<button type="submit" class="adm-yes">Re-verify their wallets</button>
	</form>
	<p class="adm-note">
		Cardano only. XRPL and Solana have their own verifiers with their own shapes, and every
		fault reported so far has been here. It can take up to a minute for a big collection.
	</p>

	<h3>Connected a wallet and holding nothing <span id="av-n" class="adm-note"></span></h3>
	<p class="adm-note">
		<?php /* NOT A FAULT LIST, and saying so matters: the honest
		         reading needs the window state above and the knowledge
		         that people do sell up. It is a place to look, which is
		         more than there was. */ ?>
		Players with a Cardano wallet connected and no NFTs owned on it. Some of these are
		genuine -- somebody who sold everything looks exactly the same -- so this is a place to
		look rather than a list of faults. The one thing it would have caught is the reported
		one: a pass that died partway and left everybody it had not reached owning nothing.
	</p>
	<?php /*
	 * FETCHED AFTER THE PAGE, not before it.
	 *
	 * REPORTED: "the admin menu loads on verify player, the content just
	 * doesn't load on mobile. It loads on browser but takes a bit to
	 * render." This list is the slow half of the page and the least
	 * urgent thing on it -- somebody opens Verify Player to verify a
	 * player. So the thing they came for renders immediately and the
	 * survey of every account arrives when it arrives.
	 *
	 * The query got faster too, but a page must not DEPEND on a survey of
	 * every account being quick. That is the part making it quicker
	 * cannot fix.
	 */ ?>
	<div id="av-stranded"><p class="adm-note">Looking...</p></div>
<style>
.av-chains { display:grid; gap:10px; }
.av-chain { margin:0; padding:10px 12px; border:1px solid rgba(255,255,255,.12);
  border-radius:8px; background:rgba(255,255,255,.02); }
.av-chain-head { display:flex; flex-wrap:wrap; gap:4px 12px; align-items:baseline;
  justify-content:space-between; margin-bottom:8px; font-size:.86rem; }
.av-chain-head span { color:rgba(255,255,255,.55); font-size:.78rem; }
/* FULL WIDTH, so the control cannot end up off the edge of a phone --
   which is the whole reason this stopped being a table. */
.av-chain-go { width:100%; }
/*
 * SECONDARY, AND IT TAKES BEATING `.adm button` TO SAY SO.
 *
 * admin-css.php styles every button inside .adm solid teal at (0,1,1),
 * which beat a bare class and made the restore -- the one action here
 * that hands over rows in bulk -- render identically to Verify and
 * twice the size of it. The platform's own rule has to be answered on
 * its own terms, the same way the holiday modal's title has to answer
 * the bare h2.
 */
.adm .av-chain-undo, .adm button.av-chain-undo {
  width:100%; margin-top:8px; background:transparent;
  border:1px solid rgba(232,178,74,.45); color:#e8b24a;
  border-radius:6px; padding:8px 10px; font-size:.78rem; font-weight:normal;
  cursor:pointer; }
.adm .av-chain-undo:hover { background:rgba(232,178,74,.1); }
@media (min-width:620px) { .av-chain-go { width:auto; } }
</style>
<script>
(function () {
  var box = document.getElementById('av-stranded');
  var tally = document.getElementById('av-n');
  if (!box) return;
  function esc(t) {
    return String(t == null ? '' : t)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }
  fetch('ajax/admin-stranded.php?chain=1', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      var rows = (d && d.rows) || [];
      if (tally) tally.textContent = '(' + rows.length + ')';
      if (!rows.length) {
        box.innerHTML = '<p class="adm-note">Nobody. Every player with a Cardano wallet '
                      + 'owns something on it.</p>';
        return;
      }
      var h = '<div class="adm-tablewrap"><table class="adm-table">'
            + '<thead><tr><th>Player</th><th>Wallets</th><th></th></tr></thead><tbody>';
      rows.forEach(function (r) {
        h += '<tr><td>' + esc(r.username) + '</td>'
           + '<td class="mono">' + (r.wallets | 0) + '</td>'
           + '<td><form method="post" style="margin:0">'
           + '<input type="hidden" name="player" value="' + (r.id | 0) + '">'
           + '<button type="submit" class="adm-yes">Look up</button>'
           + '</form></td></tr>';
      });
      box.innerHTML = h + '</tbody></table></div>';
    })
    .catch(function () {
      /* SAY SO. A list that silently never arrives is indistinguishable
         from "nobody is stranded", which is the most misleading thing
         this page could claim. */
      box.innerHTML = '<p class="adm-note">The list could not be loaded. Verifying a '
                    + 'player by name above still works.</p>';
    });
})();
</script>


	<h3>What this does not do</h3>
	<p class="adm-note">
		There is no "re-verify everybody" button here, deliberately. That is the nightly pass,
		it takes minutes, and a second copy of it running from a web request while the first is
		still going is how ownership gets rewritten twice from two different readings. If a pass
		needs re-running, it should be re-run as the pass.
	</p>
</div></div>
<?php $conn->close(); ?>
</html>
