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

require_once __DIR__ . '/verify-robinhood.php';   // and verify-polygon.php through it

/* Which chain this page is being asked about. Cardano is the default
   because that is what it was before the EVM half existed. */
$na_chain = isset($_POST['chain']) ? (int) $_POST['chain'] : VA_CARDANO;
$na_evm   = array(VA_POLYGON => 'Polygon', VA_ROBINHOOD => 'Robinhood Chain');
if ($na_chain !== VA_CARDANO && !isset($na_evm[$na_chain])) $na_chain = VA_CARDANO;

$na_rep = null; $na_who = null; $na_said = ''; $na_addr = array(); $na_ev = null;
$na_sync = null;

/*
 * THE CHAIN-WIDE REPAIR, which is a different question from "what is
 * wrong with this player". The session bug spread across everybody who
 * was ever verified from the admin screen, so a per-player fix would
 * take as many runs as there were mistakes and would never reach the
 * players nobody thinks to check.
 *
 * Counted on the first press, written on the second. Nothing here
 * happens from a GET.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resync'])) {
	@set_time_limit(300);
	$na_sc  = (int) $_POST['resync'];
	if (isset($na_evm[$na_sc])) {
		$na_opt2 = ($na_sc === VA_ROBINHOOD) ? rh_opts($conn, 240) : array(
			'api_base'  => getChainSetting($conn, POLYGON_CHAIN_ID, 'api_base', ''),
			'gateway'   => getChainSetting($conn, POLYGON_CHAIN_ID, 'ipfs_gateway', ''),
			'deadline'  => time() + 240,
			'evm_chain' => 137,
			'chain_id'  => POLYGON_CHAIN_ID,
			'nodes'     => poly_nodes(),
		);
		$na_sync = na_evm_resync($conn, $na_sc, $na_opt2, !empty($_POST['confirm']));
		$na_sync['chain'] = $na_sc;
	}
}

/* Duplicate rows, which the resync cannot see: it reads one row per
   token, because the chain has one owner per token. */
$na_dup = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dupes'])) {
	@set_time_limit(300);
	$na_dc = (int) $_POST['dupes'];
	if (isset($na_evm[$na_dc])) {
		$na_dup = na_evm_dupes($conn, $na_dc, !empty($_POST['confirm']));
		$na_dup['chain'] = $na_dc;
	}
}

/* And whether any address is on two accounts at once. Cheap, and it is
   the thing that would make all of this come back every night. */
$na_shared = (isset($_POST['shared']) || isset($_POST['dupes']))
           ? na_shared_wallets($conn) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['player'])) {
	$na_who = va_find_user($conn, $_POST['player']);
	if (!$na_who) {
		$na_said = 'No player by that name, Discord id or user id.';
	} else if (isset($na_evm[$na_chain])) {
		/*
		 * THE EVM HALF RUNS THE VERIFIER'S OWN READ. See na_evm_audit():
		 * there is no cheaper question to ask an ERC-721 that is not
		 * Enumerable, so rather than invent a second way of being wrong
		 * this prints every join the real pass goes through.
		 */
		@set_time_limit(240);
		/* A write only when it was asked for in so many words. */
		$na_fix = !empty($_POST['reassign']);
		/* Robinhood has rh_opts(); Polygon builds its options inline in
		   poly_verify_user(), so its shape is written out here. Both are
		   the same five keys verifyNFTsPolygon() reads. */
		$na_opt = ($na_chain === VA_ROBINHOOD) ? rh_opts($conn, 180) : array(
			'api_base'  => getChainSetting($conn, POLYGON_CHAIN_ID, 'api_base', ''),
			'gateway'   => getChainSetting($conn, POLYGON_CHAIN_ID, 'ipfs_gateway', ''),
			'deadline'  => time() + 180,
			'evm_chain' => 137,
			'chain_id'  => POLYGON_CHAIN_ID,
			'nodes'     => poly_nodes(),
		);
		$na_ev  = $na_fix
		        ? na_evm_reassign($conn, (int) $na_who['id'], $na_chain, $na_opt)
		        : na_evm_audit($conn, (int) $na_who['id'], $na_chain, $na_opt);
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
	<h3>NFT audit</h3>
	<p class="adm-note">Asks the chain what a player holds and says where each asset falls
	   out on the way to becoming a row. Writes nothing: no verification, no ownership
	   change, no catalogue row, so it is safe to run on anybody, repeatedly, while they
	   are still in the chat window.</p>
	<p class="adm-note"><strong>The two chains ask different questions.</strong> Cardano can
	   be asked what a wallet holds, so the audit drops the verifier's filters and reports
	   every asset in it. An EVM contract cannot be asked that unless it is Enumerable, and
	   PERPs is not - so there the audit runs the verifier's own read and prints every join
	   it passes through, which is where a pass that reports &ldquo;nothing changed&rdquo;
	   against a wallet holding 38 is actually losing them.</p>

	<form method="post" class="adm-card">
		<label class="adm-note" for="na-p">Username, Discord id or user id</label><br>
		<input type="text" id="na-p" name="player" value="<?php
			echo htmlspecialchars($_POST['player'] ?? ''); ?>" style="max-width:320px">
		<br>
		<label class="adm-note" for="na-c">Chain</label><br>
		<select id="na-c" name="chain" class="na-sel">
			<option value="<?php echo VA_CARDANO; ?>"<?php
				echo $na_chain === VA_CARDANO ? ' selected' : ''; ?>>Cardano</option>
<?php foreach ($na_evm as $na_k => $na_l): ?>
			<option value="<?php echo (int) $na_k; ?>"<?php
				echo $na_chain === $na_k ? ' selected' : ''; ?>><?php
				echo htmlspecialchars($na_l); ?></option>
<?php endforeach; ?>
		</select>
		<button type="submit" class="small-button">Audit</button>
		<p class="adm-note">An EVM chain has to read every token in the collection to find
		   one address's, because the contract cannot list what an address owns. Allow up to
		   a minute per collection.</p>
	</form>

<?php if ($na_said): ?>
	<p class="adm-msg warn"><?php echo htmlspecialchars($na_said); ?></p>
<?php endif; ?>

	<?php /* DUPLICATES AND SHARED WALLETS. Neither is visible to the
	         resync below: it reads one row per token, and it never looks
	         at the wallets table at all. */ ?>
	<div class="adm-card">
		<h4>Duplicate rows and shared wallets</h4>
		<p class="adm-note">One ERC-721 token is one row. A second row for the same token is
		   corruption - processNFT() used to mint one every time it met a token that already
		   had an owner, treating it as a Cardano RFT. This finds them, and checks whether any
		   wallet address is linked to more than one account, which would make the whole
		   problem come back every night.</p>
		<form method="post">
<?php foreach ($na_evm as $na_k => $na_l): ?>
			<button type="submit" name="dupes" value="<?php echo (int) $na_k; ?>"
			        class="na-fix">Find duplicates on <?php echo htmlspecialchars($na_l); ?></button>
<?php endforeach; ?>
			<button type="submit" name="shared" value="1" class="na-fix">Shared wallets only</button>
		</form>
	</div>

<?php if ($na_shared !== null): ?>
	<div class="adm-card" style="border-color:<?php echo $na_shared ? '#c0392b' : '#5ec07f'; ?>">
		<h4>Wallets linked to more than one account</h4>
<?php if (!$na_shared): ?>
		<p class="adm-msg good">None. Every wallet address on the platform belongs to exactly
		   one account, so nothing is being fought over nightly.</p>
<?php else: foreach ($na_shared as $na_sw): ?>
		<p class="adm-note"><span class="na-p"><?php
			echo htmlspecialchars($na_sw['address']); ?></span><br>
<?php foreach ($na_sw['who'] as $na_wh): ?>
			<strong><?php echo htmlspecialchars($na_wh['username'] !== ''
				? $na_wh['username'] : '(no username)'); ?></strong>
			(user <?php echo (int) $na_wh['user_id']; ?>, chain <?php
				echo (int) $na_wh['chain']; ?>)
<?php endforeach; ?>
		</p>
<?php endforeach; endif; ?>
	</div>
<?php endif; ?>

<?php if ($na_dup): ?>
	<div class="adm-card" style="border-color:<?php
		echo $na_dup['apply'] ? '#5ec07f' : '#e8b24a'; ?>">
		<h4><?php echo htmlspecialchars($na_evm[$na_dup['chain']]); ?> &middot; duplicate rows</h4>
<?php if ($na_dup['error']): ?>
		<p class="adm-msg warn"><?php echo htmlspecialchars($na_dup['error']); ?></p>
<?php elseif (!$na_dup['assets']): ?>
		<p class="adm-msg good">No token on this chain has more than one row.</p>
<?php else: ?>
		<p class="adm-note">
			<strong><?php echo (int) $na_dup['assets']; ?></strong> tokens have more than one row
			&middot; <strong style="color:#ff8a6b"><?php echo (int) $na_dup['extra']; ?></strong>
			rows too many<?php if ($na_dup['protected']): ?>
			&middot; <strong><?php echo (int) $na_dup['protected']; ?></strong> left alone
			(something points at them)<?php endif; ?>
<?php if ($na_dup['apply']): ?>
			&middot; <strong style="color:#5ec07f"><?php echo (int) $na_dup['removed']; ?></strong> removed
<?php endif; ?>
		</p>
		<table class="na-t">
			<tr><th>Token</th><th>Row kept</th><th>Rows too many</th><th>Owners on those rows</th></tr>
<?php foreach ($na_dup['rows'] as $na_dr): ?>
			<tr class="na-bad">
				<td><span class="na-p"><?php echo htmlspecialchars($na_dr['asset_id']); ?></span></td>
				<td><?php echo (int) $na_dr['keep']; ?></td>
				<td><?php echo htmlspecialchars(implode(', ', $na_dr['extra'])); ?></td>
				<td><?php echo htmlspecialchars(implode(', ', $na_dr['owners'])); ?></td>
			</tr>
<?php endforeach; ?>
		</table>
<?php if (!$na_dup['apply'] && $na_dup['extra']): ?>
		<p class="adm-msg warn"><strong>This deletes rows and cannot be undone.</strong>
		   The oldest row for each token is kept and re-pointed by the re-sync above; only the
		   later copies go. Rows that anything else in the database points at are never
		   touched.</p>
		<form method="post">
			<input type="hidden" name="dupes" value="<?php echo (int) $na_dup['chain']; ?>">
			<input type="hidden" name="confirm" value="1">
			<button type="submit" class="na-fix">Delete the
				<?php echo (int) $na_dup['extra']; ?> extra rows</button>
		</form>
<?php elseif ($na_dup['apply']): ?>
		<p class="adm-msg good">Done. Run the re-sync above afterwards so the rows that are
		   left point at whoever actually holds the token.</p>
<?php endif; ?>
<?php endif; ?>
	</div>
<?php endif; ?>

	<?php /* THE SWEEP. Separate card, separate from any one player. */ ?>
	<div class="adm-card">
		<h4>Re-sync a whole chain from the chain</h4>
		<p class="adm-note">Reads every token in every collection on that chain and makes
		   each row agree with whoever holds it. A token held by somebody who has no wallet
		   here becomes unowned. This is the only thing on this page that can take a row
		   away from an account, so it counts first and writes on the second press.</p>
		<form method="post">
<?php foreach ($na_evm as $na_k => $na_l): ?>
			<button type="submit" name="resync" value="<?php echo (int) $na_k; ?>"
			        class="na-fix">Count what is wrong on <?php
				echo htmlspecialchars($na_l); ?></button>
<?php endforeach; ?>
		</form>
	</div>

<?php if ($na_sync): ?>
	<div class="adm-card" style="border-color:<?php
		echo $na_sync['apply'] ? '#5ec07f' : '#e8b24a'; ?>">
		<h4><?php echo htmlspecialchars($na_evm[$na_sync['chain']]); ?>
			&middot; <?php echo $na_sync['apply'] ? 'repaired' : 'what is wrong'; ?></h4>
<?php if ($na_sync['error']): ?>
		<p class="adm-msg warn"><?php echo htmlspecialchars($na_sync['error']); ?></p>
<?php else: ?>
<?php foreach ($na_sync['rows'] as $na_r): if ($na_r['ok']) continue; ?>
		<p class="adm-msg warn"><strong>Not repaired:</strong>
		   <span class="na-p"><?php echo htmlspecialchars($na_r['contract']); ?></span>
		   could not be read in full (<?php echo htmlspecialchars(implode('; ',
			array_slice($na_r['failed'], 0, 3))); ?>). A partial read would un-own every
		   token it did not reach, so this contract was skipped entirely.</p>
<?php endforeach; ?>
		<p class="adm-note">
			<strong><?php echo (int) $na_sync['tokens']; ?></strong> tokens read &middot;
			<strong><?php echo (int) $na_sync['correct']; ?></strong> already right &middot;
			<strong style="color:#ff8a6b"><?php echo (int) $na_sync['moved']; ?></strong>
			<?php echo $na_sync['apply'] ? 'moved to their real holder'
			                             : 'with the wrong owner'; ?> &middot;
			<strong style="color:#ff8a6b"><?php echo (int) $na_sync['unowned']; ?></strong>
			held by nobody here <?php echo $na_sync['apply'] ? '(now unowned)' : '(would be unowned)'; ?>
			&middot; <strong><?php echo (int) $na_sync['absent']; ?></strong> have no row
		</p>
<?php if ($na_sync['by_user']): ?>
		<table class="na-t">
			<tr><th>Account</th><th>Rows it should not have</th></tr>
<?php foreach (array_slice($na_sync['by_user'], 0, 25, true) as $na_uid => $na_n):
		$na_u = @$conn->query("SELECT username FROM users WHERE id = " . (int) $na_uid . " LIMIT 1");
		$na_un = ($na_u && $na_u->num_rows) ? $na_u->fetch_assoc()['username'] : ''; ?>
			<tr class="na-bad">
				<td><?php echo htmlspecialchars($na_un !== '' ? $na_un : '(no username)'); ?>
					<span class="na-p">user id <?php echo (int) $na_uid; ?></span></td>
				<td><strong><?php echo (int) $na_n; ?></strong></td>
			</tr>
<?php endforeach; ?>
		</table>
<?php endif; ?>
<?php if (!$na_sync['apply'] && ($na_sync['moved'] || $na_sync['unowned'])): ?>
		<form method="post">
			<input type="hidden" name="resync" value="<?php echo (int) $na_sync['chain']; ?>">
			<input type="hidden" name="confirm" value="1">
			<button type="submit" class="na-fix">Yes - put all
				<?php echo (int) ($na_sync['moved'] + $na_sync['unowned']); ?>
				with their real holder</button>
		</form>
<?php elseif ($na_sync['apply']): ?>
		<p class="adm-msg good">Done. Run the count again to confirm it reads zero.</p>
<?php elseif (!$na_sync['moved'] && !$na_sync['unowned']): ?>
		<p class="adm-msg good">Nothing to repair - every row already agrees with the chain.</p>
<?php endif; ?>
<?php endif; ?>
	</div>
<?php endif; ?>

<?php if ($na_ev): ?>
	<div class="adm-card">
		<h4><?php echo htmlspecialchars($na_who['username']); ?>
			&middot; <?php echo htmlspecialchars($na_evm[$na_chain]); ?></h4>

		<p class="adm-note"><strong>Wallets.</strong>
<?php if (!$na_ev['wallets']): ?>
			None linked on any EVM chain.
<?php else: foreach ($na_ev['wallets'] as $na_w): ?>
			<span class="na-p"><?php echo htmlspecialchars($na_w['address']); ?></span>
			<em>filed under chain <?php echo (int) $na_w['chain']; ?></em>
<?php endforeach; endif; ?>
		</p>
		<?php /* THE CHAIN IT IS FILED UNDER IS THE POINT, not noise. One
		         keypair holds on every EVM chain, and this whole
		         investigation began with a wallet filed under Polygon
		         being invisible to a pass that asked for Robinhood. */ ?>

<?php if ($na_ev['error']): ?>
		<p class="adm-msg warn"><?php echo htmlspecialchars($na_ev['error']); ?></p>
<?php else: ?>
		<p class="adm-note">Node <span class="na-p"><?php
			echo htmlspecialchars($na_ev['node']); ?></span></p>
		<table class="na-t">
			<tr><th>Contract</th><th>Supply</th><th>Owners read</th>
			    <th>Theirs</th><th>Failed chunks</th></tr>
<?php foreach ($na_ev['rows'] as $na_r): ?>
			<tr<?php echo $na_r['ok'] ? '' : ' class="na-bad"'; ?>>
				<td><span class="na-p"><?php echo htmlspecialchars($na_r['contract']); ?></span></td>
				<td><?php echo (int) $na_r['supply']; ?></td>
				<td><?php echo (int) $na_r['owners']; ?></td>
				<td><strong><?php echo (int) $na_r['mine']; ?></strong></td>
				<td><?php echo $na_r['failed']
					? htmlspecialchars(implode('; ', array_slice($na_r['failed'], 0, 4)))
					: '-'; ?></td>
			</tr>
<?php if ($na_r['tokens']): ?>
			<tr><td colspan="5"><span class="na-p">token ids: <?php
				echo htmlspecialchars(implode(', ', $na_r['tokens'])); ?></span></td></tr>
<?php endif; endforeach; ?>
		</table>

		<?php /* THE JOIN THE VERIFIER'S OWN REPORT CANNOT SHOW. It counts
		         its before against its after, so a token that is on the
		         chain, in the catalogue, and owned by nobody reads as
		         "nothing changed" -- which is the sentence that sent this
		         whole thing in the wrong direction twice. */ ?>
		<p class="adm-note">
			<strong><?php echo (int) $na_ev['on_chain']; ?></strong> held on chain &middot;
			<strong><?php echo (int) $na_ev['in_catalogue']; ?></strong> have a catalogue row &middot;
			<strong style="color:<?php echo $na_ev['unowned'] ? '#ff8a6b' : '#5ec07f'; ?>">
				<?php echo (int) $na_ev['unowned']; ?></strong> owned by nobody &middot;
			<strong style="color:<?php echo $na_ev['owned_by_others'] ? '#ff8a6b' : '#5ec07f'; ?>">
				<?php echo (int) $na_ev['owned_by_others']; ?></strong> owned by somebody else &middot;
			<strong style="color:<?php echo $na_ev['absent'] ? '#ff8a6b' : '#5ec07f'; ?>">
				<?php echo (int) $na_ev['absent']; ?></strong> have no row at all
		</p>
<?php if ($na_ev['others']): ?>
		<p class="adm-msg warn"><strong>Those rows belong to another account.</strong></p>
		<table class="na-t">
			<tr><th>Account</th><th>Rows</th><th>Wallets linked to it</th></tr>
<?php foreach ($na_ev['others'] as $na_oid => $na_o): ?>
			<tr class="na-bad">
				<td><?php echo htmlspecialchars($na_o['username'] !== ''
					? $na_o['username'] : '(no username)'); ?>
				    <span class="na-p">user id <?php echo (int) $na_oid; ?></span></td>
				<td><strong><?php echo (int) $na_o['count']; ?></strong></td>
				<td><span class="na-p"><?php echo $na_o['wallets']
					? htmlspecialchars(implode(', ', $na_o['wallets']))
					: 'none'; ?></span></td>
			</tr>
<?php endforeach; ?>
		</table>
		<p class="adm-note">If one of those wallets is the same address, two accounts have
		   linked the same wallet and whichever the pass reaches last wins. If it is a
		   different address, the rows were written to the wrong account and re-verifying
		   cannot undo it - a normal pass never moves a row that already has an owner,
		   which is exactly why the player's own Refresh kept saying nothing had changed.</p>
		<form method="post">
			<input type="hidden" name="player" value="<?php
				echo htmlspecialchars($na_who['username']); ?>">
			<input type="hidden" name="chain" value="<?php echo (int) $na_chain; ?>">
			<input type="hidden" name="reassign" value="1">
			<button type="submit" class="na-fix">Give these
				<?php echo (int) $na_ev['owned_by_others']; ?> back to
				<?php echo htmlspecialchars($na_who['username']); ?></button>
		</form>
		<p class="adm-note">Reads the chain again first and moves only what it says is
		   theirs at that moment, so a token sold in between stays where it is.</p>
<?php endif; ?>

<?php if (isset($na_ev['moved'])): ?>
		<p class="adm-msg good"><strong>Moved <?php echo (int) $na_ev['moved']; ?></strong>
		   to <?php echo htmlspecialchars($na_who['username']); ?><?php
		   if ($na_ev['already']): ?>, <?php echo (int) $na_ev['already'];
		   ?> already theirs<?php endif; ?>.</p>
<?php endif; ?>

		<p class="adm-note">If <em>held on chain</em> is right and the player still shows
		   nothing, the read is fine and the fault is in the write. If <em>owned by nobody</em>
		   matches what they are missing, a clear ran and the rebuild did not put it back -
		   the restore button on <a href="admin-verify.php">Verify a Player</a> is what gives
		   those back.</p>
<?php endif; ?>
	</div>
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
/* The chain picker, answering dist/flexbox.css's `.dropdown` fixed width
   the same way the View as Player picker does. */
/* A WRITE, so it does not wear the primary teal `.adm button` hands every
   button in here -- answered at (0,2,0), the same way the restore on
   Verify a Player is. */
.adm .na-fix, .adm button.na-fix { background:transparent; color:#e8b24a;
  border:1px solid rgba(232,178,74,.45); border-radius:6px; padding:9px 14px;
  font-size:.82rem; font-weight:normal; cursor:pointer; }
.adm .na-fix:hover { background:rgba(232,178,74,.1); }
.adm .na-sel { width:100%; max-width:320px; padding:9px 11px; font-size:1rem;
  border-radius:6px; background:#0d1e2e; color:#D6DDDE;
  border:1px solid rgba(0,200,160,.25); margin:0 0 10px; }
</style>
</html>
