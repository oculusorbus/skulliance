<?php
/**
 * admin-nft-audit.php -- the chain, the catalogue, and the gap between.
 *
 * REPORTED: "pigman has 38 nfts and it's showing 26. I did the verify
 * player thing on admin and it's saying nothing is different according
 * to the chain... I even logged in as him thru admin and refreshed his
 * wallet, still 26."
 *
 * WHY admin-verify.php COULD NOT ANSWER IT. verifyNFTs() is handed
 * getPolicies() and getNFTAssetIDs() before it starts, so an asset whose
 * policy is not in `collections` is never looked at -- and the figure it
 * reports is its own before against its own after. "Nothing is
 * different" was true and useless: it compared what it counted with what
 * it counted, and the missing twelve were in neither number.
 *
 * This asks the chain without those filters and prints one line per
 * policy saying exactly where the difference is.
 *
 * IT WRITES NOTHING. No verification, no ownership change, no catalogue
 * row -- so it is safe to run on anybody, repeatedly, while they are
 * still in the chat window.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/lib/verify-admin-lib.php';
require_once __DIR__ . '/lib/nft-audit.php';

$na_rep = null; $na_who = null; $na_said = ''; $na_addr = array();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['player'])) {
	$na_who = va_find_user($conn, $_POST['player']);
	if (!$na_who) {
		$na_said = 'No player by that name, Discord id or user id.';
	} else {
		$na_addr = va_wallets($conn, (int) $na_who['id'], VA_CARDANO);
		if (!$na_addr) {
			$na_other = va_player_chains($conn, (int) $na_who['id']);
			$na_names = array();
			foreach (va_chains() as $na_id => $na_c) {
				if (in_array($na_id, $na_other, true) && $na_id !== VA_CARDANO) $na_names[] = $na_c['label'];
			}
			$na_said = 'That player has no Cardano wallet connected'
			         . ($na_names ? ' - their wallets are on ' . implode(' and ', $na_names)
			                      . ', which this page cannot read. Use Verify Now.' : '.');
		} else {
			@set_time_limit(120);
			$na_rep = na_audit($conn, (int) $na_who['id'], $na_addr);
		}
	}
}

include 'header.php';
admin_chrome('nftaudit');
?>
<?php include 'admin-css.php'; ?>
<div class="row"><div class="adm">
	<h3>NFT audit <span class="adm-note">&middot; Cardano only</span></h3>
	<p class="adm-note">Asks the chain what is in a player's wallets <strong>without</strong>
	   the two filters the verifier applies, and says where each asset falls out. Writes
	   nothing: no verification, no ownership change, no catalogue row.</p>
	<p class="adm-msg warn"><strong>This reads Cardano and nothing else.</strong> A player
	   whose NFTs are on Robinhood Chain or Polygon will show as having nothing here, which
	   is exactly the shape of mistake this page exists to stop - so it is said out loud
	   rather than left to be inferred from an empty table. Use <strong>Verify Now</strong>
	   for those chains; it runs every chain a player has a wallet on.</p>

	<form method="post" class="adm-card">
		<label class="adm-note" for="na-p">Username, Discord id or user id</label><br>
		<input type="text" id="na-p" name="player" value="<?php
			echo htmlspecialchars($_POST['player'] ?? ''); ?>" style="max-width:320px">
		<button type="submit" class="small-button">Audit</button>
	</form>

<?php if ($na_said): ?>
	<p class="adm-msg warn"><?php echo htmlspecialchars($na_said); ?></p>
<?php endif; ?>

<?php if ($na_rep && $na_rep['error']): ?>
	<div class="adm-card" style="border-color:#c0392b">
		<h4>The chain did not answer</h4>
		<p class="adm-note"><?php echo htmlspecialchars($na_rep['error']); ?></p>
		<p class="adm-note">Nothing below would be true, so nothing is shown. A lookup that
		   failed must not render as an empty wallet - that is the same mistake the verifier's
		   &ldquo;nothing is different&rdquo; makes.</p>
	</div>
<?php elseif ($na_rep): ?>
	<div class="adm-card">
		<h4><?php echo htmlspecialchars($na_who['username']); ?></h4>
		<p class="adm-note">
			<strong><?php echo (int) $na_rep['on_chain']; ?></strong> on chain across
			<?php echo count($na_addr); ?> wallet<?php echo count($na_addr) === 1 ? '' : 's'; ?> &middot;
			<strong><?php echo (int) $na_rep['counted']; ?></strong> counted as theirs &middot;
			<strong style="color:<?php echo $na_rep['missing'] ? '#ff8a6b' : '#5ec07f'; ?>">
				<?php echo (int) $na_rep['missing']; ?></strong> not counted
		</p>
		<table class="na-t">
			<tr><th>Collection</th><th>On chain</th><th>Theirs</th>
			    <th>Not counted</th><th>Why</th></tr>
<?php foreach ($na_rep['rows'] as $r): $bad = $r['absent'] + $r['theirs']; ?>
			<tr<?php echo $bad ? ' class="na-bad"' : ''; ?>>
				<td><?php echo $r['tracked']
					? htmlspecialchars($r['collection'])
					: '<em>untracked</em>'; ?><br>
				    <span class="na-p"><?php echo htmlspecialchars($r['policy']); ?></span></td>
				<td><?php echo (int) $r['on_chain']; ?></td>
				<td><?php echo (int) $r['mine']; ?></td>
				<td><?php echo $bad ?: ''; ?></td>
				<td><?php echo htmlspecialchars($r['verdict']);
					if ($r['examples']): ?><br><span class="na-p"><?php
						echo htmlspecialchars(implode(', ', $r['examples'])); ?></span><?php
					endif; ?></td>
			</tr>
<?php endforeach; ?>
		</table>
		<p class="adm-note"><strong>What each verdict means.</strong>
		   <em><?php echo NA_UNTRACKED; ?></em> - the policy is not in <code>collections</code>,
		   so the verifier never looks at it and never will, however many times it is run.
		   <em><?php echo NA_MISSING; ?></em> - the policy is tracked but this particular asset
		   has no row, so there is nothing to assign; the verifier tries to create one from the
		   asset's own metadata and gives up silently if it has no name or image.
		   <em><?php echo NA_OTHER_OWNER; ?></em> - the row exists and still belongs to a
		   previous owner, which a single-player refresh does not clear.</p>
		<p class="adm-note">Matched on policy and asset name against <code>nfts</code>, which
		   is already in the database - deliberately not on the fingerprint, because learning
		   those means a second round of Koios calls that can fail, and a diagnostic must not
		   be able to fail the way the thing it is diagnosing does.</p>
	</div>
<?php endif; ?>
</div></div>
<style>
.na-t { width:100%; border-collapse:collapse; margin:0 0 14px; }
.na-t th, .na-t td { padding:6px 9px; border-bottom:1px solid rgba(255,255,255,.1);
  text-align:left; font-size:.8rem; vertical-align:top; }
.na-t th { color:rgba(255,255,255,.45); font-weight:normal; font-size:.7rem;
  text-transform:uppercase; letter-spacing:.08em; }
.na-t tr.na-bad td { background:rgba(192,57,43,.12); }
.na-p { font-size:.66rem; color:rgba(255,255,255,.35); word-break:break-all; }
</style>
</html>
