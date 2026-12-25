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
 */
$av_reps = array(); $av_who = null; $av_said = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['player'])) {
	$av_who = va_find_user($conn, $_POST['player']);
	if (!$av_who) {
		$av_said = 'No player by that name, Discord id or user id.';
	} else {
		/*
		 * EVERY CHAIN THEY HOLD ON, not just Cardano.
		 *
		 * REPORTED: "pigman has 38 nfts and it's showing 26... verify
		 * player is saying nothing is different according to the chain",
		 * then "his nfts are on robinhood chain, not cardano". This page
		 * only ever ran the Cardano verifier, so it faithfully re-read a
		 * chain he holds nothing on and truthfully reported no change --
		 * a correct answer to a question nobody asked.
		 */
		$av_chains = va_player_chains($conn, (int) $av_who['id']);
		if (!$av_chains) {
			$av_said = 'That player has no wallet connected on any chain.';
		} else {
			@set_time_limit(300);
			foreach ($av_chains as $av_c) {
				ob_start();
				$av_reps[] = va_run_user($conn, (int) $av_who['id'], null, $av_c);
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
$av_stranded = va_stranded($conn, VA_CARDANO, 50);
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
	<p class="adm-note">One line per chain this player has a wallet on. A chain that is not
	   listed is one they have never connected a wallet for, which is a different thing from
	   holding nothing on it.</p>
<?php endif; ?>

	<h3>Re-verify one player</h3>
	<p class="adm-note">
		Username, Discord id or user id. This runs <strong>every chain they have a wallet
		on</strong> - it used to run Cardano and only Cardano, which meant a player whose
		NFTs are on another chain got a truthful &ldquo;nothing is different&rdquo; about a
		chain they hold nothing on. It clears their rows for each chain and rebuilds them from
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

	<h3>Connected a wallet and holding nothing (<?php echo count($av_stranded); ?>)</h3>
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
<?php if (!$av_stranded): ?>
	<p class="adm-note">Nobody. Every player with a Cardano wallet owns something on it.</p>
<?php else: ?>
	<div class="adm-tablewrap"><table class="adm-table">
		<thead><tr><th>Player</th><th>Wallets</th><th></th></tr></thead>
		<tbody>
		<?php foreach ($av_stranded as $av_s): ?>
			<tr>
				<td><?php echo htmlspecialchars($av_s['username']); ?></td>
				<td class="mono"><?php echo (int) $av_s['wallets']; ?></td>
				<td>
					<form method="post" style="margin:0">
						<input type="hidden" name="player" value="<?php echo (int) $av_s['id']; ?>">
						<button type="submit" class="adm-yes">Re-verify</button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
<?php endif; ?>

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
