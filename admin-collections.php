<?php
/**
 * admin-collections.php — the collections under one project.
 *
 * A collection is what makes an NFT stakeable, so the on-chain id is the
 * field that matters and the one worth validating hard: an identifier off
 * by a character matches nothing, raises nothing, and looks exactly like
 * a correct verifier run against an empty wallet (multichain.md section 5).
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php

$MSG = array('ok' => array(), 'err' => array());
$pid = isset($_GET['project']) ? (int)$_GET['project'] : 0;
$cid = isset($_GET['collection']) ? (int)$_GET['collection'] : 0;

/*
 * THE CHAINS COME FROM THE blockchains TABLE, not from a list in this file.
 *
 * This read `array(1 => 'Cardano', 2 => 'XRPL', 3 => 'Solana')`, and
 * `adm_chain_policy_errors()` rejects anything not in it -- so this page
 * could not register a Polygon or a Robinhood Chain collection AT ALL.
 * Both exist; Danketsu was inserted by hand and so was PERPs, on a mint
 * day, which is the worst time to need a database client.
 *
 * In admin-lib.php rather than inline, so the harness can drive the real
 * decision instead of a copy of it.
 */
$CHAINS     = adm_chains($conn);
$EVM_CHAINS = adm_evm_chains($conn);

/*
 * THE PROFILE FLAG. Which collections hold CHARACTERS.
 *
 * Gauntlets sends an NFT into a fight, so a poster or a pass in the hand is
 * nonsense -- and every staked collection was eligible. Reported as "too
 * many non character NFTs showing up in gauntlets". This is the switch.
 *
 * Probed rather than assumed: the column is added by hand against the live
 * database (gauntlets-schema.md), and mysqli_report is off, so naming a
 * missing column returns false and the page would silently stop saving.
 */
$HAS_PROFILE = false;
$pr = @$conn->query("SHOW COLUMNS FROM `collections` LIKE 'profile'");
if ($pr instanceof mysqli_result && $pr->num_rows) $HAS_PROFILE = true;

/* How many are flagged platform-wide, which decides whether the filter is
   live at all -- see gauntletProfileReady() in db.php. */
$PROFILE_N = 0; $PROFILE_TOTAL = 0;
if ($HAS_PROFILE) {
	$t = @$conn->query("SELECT COUNT(*) AS n, SUM(profile = 1) AS f FROM collections");
	if ($t instanceof mysqli_result && ($row = $t->fetch_assoc())) {
		$PROFILE_TOTAL = (int)$row['n'];
		$PROFILE_N     = (int)$row['f'];
	}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['batch_profile'])) {
	if (!adminIsSuper()) { http_response_code(403); exit; }
	if (!$HAS_PROFILE) {
		$MSG['err'][] = 'The profile column is not on this database yet.';
	} else {
		$want = ($_POST['batch_profile'] === 'on') ? 1 : 0;
		$ids  = array();
		foreach ((array)($_POST['pick'] ?? array()) as $x)
			if ((int)$x > 0) $ids[] = (int)$x;
		if (!$ids) {
			$MSG['err'][] = 'Tick the collections to change first.';
		} else {
			/* Scoped to the collections actually posted. No "flag everything
			   in this project" shortcut: the whole point is that some of a
			   project's collections are characters and some are not. */
			$ok = $conn->query("UPDATE collections SET profile = $want
			                     WHERE id IN (" . implode(',', $ids) . ")");
			if (!$ok) $MSG['err'][] = 'The database refused that write: '
			                        . htmlspecialchars($conn->error);
			else {
				header('Location: admin-collections.php?project=' . $pid . '&flagged=1');
				exit;
			}
		}
	}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['batch_profile'])) {
	if (!adminIsSuper()) { http_response_code(403); exit; }

	$id      = (int)($_POST['collection_id'] ?? 0);
	$project = (int)($_POST['project_id'] ?? 0);
	$name    = trim((string)($_POST['name'] ?? ''));
	$policy  = trim((string)($_POST['policy'] ?? ''));
	$rate    = (float)($_POST['rate'] ?? 0);
	$chain   = (int)($_POST['blockchain_id'] ?? 1);
	$slug    = trim((string)($_POST['marketplace_slug'] ?? ''));

	if ($project <= 0)  $MSG['err'][] = 'Pick a project for this collection.';
	if ($name === '')   $MSG['err'][] = 'A collection needs a name.';
	foreach (adm_chain_policy_errors($CHAINS, $EVM_CHAINS, $chain, $policy) as $ce)
		$MSG['err'][] = $ce;
	if ($policy === '') $MSG['err'][] = 'A collection needs its on-chain id.';
	else {
		if ($chain === 1 && !preg_match('/^[0-9a-f]{56}$/i', $policy))
			$MSG['err'][] = 'A Cardano policy id is 56 hex characters.';
		if ($chain === 2 && strpos($policy, ':') === false)
			$MSG['err'][] = 'An XRPL collection is issuer:taxon. verify-xrpl-probe.php prints it.';
		/* Decoded, not pattern-matched: base58 carries no checksum, so a
		   truncated Solana address is still legal-looking. */
		if ($chain === 3 && !(function_exists('sol_base58_decode')
		    ? strlen(sol_base58_decode($policy)) === 32
		    : preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $policy)))
			$MSG['err'][] = 'That is not a 32-byte Solana address. verify-solana-probe.php prints the right one.';
		/* The EVM contract shape, and the lowercasing that keeps the
		   duplicate check below honest, are in adm_chain_policy_errors()
		   above -- it runs before this block and has already normalised
		   $policy by the time the duplicate query sees it. */
	}
	if ($rate < 0) $MSG['err'][] = 'Rate cannot be negative.';

	/* One collection per on-chain id, platform-wide: two rows sharing a
	   policy would both claim the same NFTs. */
	if (!$MSG['err']) {
		$pe = $conn->real_escape_string($policy);
		$dup = $conn->query("SELECT id, project_id FROM collections WHERE policy = '$pe'"
		                  . ($id ? " AND id != $id" : "") . " LIMIT 1");
		if ($dup && $dup->num_rows) {
			$d = $dup->fetch_assoc();
			$MSG['err'][] = 'Collection ' . (int)$d['id'] . ' (project ' . (int)$d['project_id']
			              . ') already uses that on-chain id.';
		}
	}

	if (!$MSG['err']) {
		$n = $conn->real_escape_string($name);
		$p = $conn->real_escape_string($policy);
		$s = $conn->real_escape_string($slug);
		$sv = ($s === '') ? 'NULL' : "'$s'";
		$wrote = ($id > 0)
			? $conn->query("UPDATE collections SET name='$n', policy='$p', rate=$rate,
			                blockchain_id=$chain, marketplace_slug=$sv WHERE id=$id")
			: $conn->query("INSERT INTO collections (blockchain_id, project_id, name, policy, rate, marketplace_slug)
			                VALUES ($chain, $project, '$n', '$p', $rate, $sv)");
		if (!$wrote) $MSG['err'][] = 'The database refused that write: ' . htmlspecialchars($conn->error);
		else { header('Location: admin-collections.php?project=' . $project . '&saved=1'); exit; }
	}
}
if (isset($_GET['saved']))   $MSG['ok'][] = 'Saved.';
if (isset($_GET['flagged'])) $MSG['ok'][] = 'Profile flags updated.';

$PROJECTS = adm_projects($conn);
if ($pid && !isset($PROJECTS[$pid])) $pid = 0;

include 'header.php';   // GLOBAL scope: header.php reads $name and $avatar_url
admin_chrome('collections');
admin_flash($MSG);
admin_project_picker($PROJECTS, $pid, 'admin-collections.php');

if (!$pid) { echo '<p class="adm-note">Pick a project to see its collections.</p></div></div>';
             include 'admin-css.php'; exit; }

$COLS = adm_collections($conn, $pid);
$C = null; foreach ($COLS as $c) if ((int)$c['id'] === $cid) $C = $c;
?>
<p class="adm-note">
  <a href="admin-projects.php?project=<?php echo $pid; ?>">Project settings</a> &nbsp;|&nbsp;
  <a href="admin-missions.php?project=<?php echo $pid; ?>">Missions</a></p>

<div class="adm-card">
  <h3><?php echo htmlspecialchars($PROJECTS[$pid]['name']); ?> &mdash;
      <?php echo count($COLS); ?> collection<?php echo count($COLS) === 1 ? '' : 's'; ?></h3>
  <?php if ($COLS): ?>
  <?php if ($HAS_PROFILE): ?>
    <?php /* WHICH STATE THE WHOLE PLATFORM IS IN, said on every load.
             The filter only applies once SOMETHING is flagged, so the
             difference between "nothing ticked yet" and "Gauntlets is now
             restricted" is the single most important fact on this page. */ ?>
    <p class="adm-note">
      <?php if ($PROFILE_N < 1): ?>
        <strong>No collection is flagged as profile yet</strong>, so Gauntlets is still
        dealing from all <?php echo number_format($PROFILE_TOTAL); ?>. It starts honouring
        the flag the moment you tick the first one.
      <?php else: ?>
        <strong><?php echo number_format($PROFILE_N); ?> of
        <?php echo number_format($PROFILE_TOTAL); ?></strong> collections are flagged as
        profile. Gauntlets deals hands and picks opponents from those only.
      <?php endif; ?>
    </p>
  <?php else: ?>
    <div class="flash error">
      <strong>The profile flag needs a column that is not there yet.</strong>
      Run this once, then reload:
      <pre style="white-space:pre-wrap;margin:8px 0 0;font-size:.75rem;">ALTER TABLE collections ADD COLUMN profile TINYINT(1) NOT NULL DEFAULT 0 AFTER rate;
ALTER TABLE collections ADD INDEX idx_profile (profile);</pre>
    </div>
  <?php endif; ?>
  <form method="post" action="admin-collections.php?project=<?php echo $pid; ?>">
  <div class="adm-tablewrap"><table class="adm-table">
    <thead><tr>
      <?php if ($HAS_PROFILE): ?><th style="width:1%"></th><th>Profile</th><?php endif; ?>
      <th>Name</th><th>Chain</th><th>On-chain id</th><th>Rate</th><th>Staked</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($COLS as $c):
      $n = $conn->query("SELECT COUNT(*) AS n FROM nfts WHERE collection_id = " . (int)$c['id']);
      $n = ($n && $n->num_rows) ? (int)$n->fetch_assoc()['n'] : 0;
    ?>
      <tr>
        <?php if ($HAS_PROFILE): ?>
        <td><input type="checkbox" name="pick[]" value="<?php echo (int)$c['id']; ?>"
                   aria-label="Select <?php echo htmlspecialchars($c['name']); ?>"></td>
        <td class="mono"><?php echo !empty($c['profile']) ? 'yes' : '&mdash;'; ?></td>
        <?php endif; ?>
        <td><?php echo htmlspecialchars($c['name']); ?></td>
        <td><?php echo $CHAINS[(int)$c['blockchain_id']] ?? (int)$c['blockchain_id']; ?></td>
        <td class="mono trunc" title="<?php echo htmlspecialchars($c['policy']); ?>"><?php echo htmlspecialchars($c['policy']); ?></td>
        <td class="mono"><?php echo htmlspecialchars($c['rate']); ?></td>
        <td class="mono"><?php echo number_format($n); ?></td>
        <td><a href="admin-collections.php?project=<?php echo $pid; ?>&collection=<?php echo (int)$c['id']; ?>">Edit</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($HAS_PROFILE): ?>
    <p class="adm-note">Tick the collections whose NFTs are <strong>characters</strong> and
    mark them. Posters, passes and art cards are not characters, which is the whole
    reason the flag exists.</p>
    <p>
      <button type="submit" name="batch_profile" value="on">Mark as profile</button>
      <button type="submit" name="batch_profile" value="off">Clear profile</button>
    </p>
  <?php endif; ?>
  </form>
  <?php else: ?>
    <p class="adm-note">No collections yet. Nothing from this project can be staked until one exists.</p>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h3><?php echo $C ? 'Edit ' . htmlspecialchars($C['name']) : 'Add a collection'; ?></h3>
  <form method="post" class="adm-form">
    <input type="hidden" name="project_id" value="<?php echo $pid; ?>">
    <input type="hidden" name="collection_id" value="<?php echo $C ? (int)$C['id'] : 0; ?>">
    <div class="adm-grid">
      <label>Name <input type="text" name="name" required value="<?php echo htmlspecialchars($C['name'] ?? ''); ?>"></label>
      <label>Chain
        <select name="blockchain_id">
          <?php foreach ($CHAINS as $k => $v): ?>
            <option value="<?php echo $k; ?>" <?php echo ((int)($C['blockchain_id'] ?? 1) === $k) ? 'selected' : ''; ?>><?php echo $v; ?></option>
          <?php endforeach; ?>
        </select></label>
      <label>On-chain id
        <input type="text" name="policy" required value="<?php echo htmlspecialchars($C['policy'] ?? ''); ?>">
        <small>Cardano: 56 hex. XRPL: issuer:taxon. Solana: the collection address.
               Polygon and Robinhood Chain: the contract address, 0x and 40 hex.</small></label>
      <label>Rate <input type="number" name="rate" step="0.01" min="0"
               value="<?php echo htmlspecialchars($C['rate'] ?? '0'); ?>">
        <small>Points per NFT per day.</small></label>
      <label>Marketplace slug
        <input type="text" name="marketplace_slug" value="<?php echo htmlspecialchars($C['marketplace_slug'] ?? ''); ?>">
        <small>Everything but Cardano &mdash; xrp.cafe addresses a collection by an
               artist-chosen slug, Tensor takes either, and OpenSea knows an EVM collection
               by its slug and nothing else. Wayup addresses by policy, so a slug is ignored
               on Cardano rather than producing a dead link. Without one, an EVM collection
               falls back to the contract on Rarible (Polygon) or Blockscout (Robinhood).</small></label>
    </div>
    <button type="submit"><?php echo $C ? 'Save collection' : 'Add collection'; ?></button>
    <?php if ($C): ?><p class="adm-note"><a href="admin-collections.php?project=<?php echo $pid; ?>">Cancel &mdash; add a new one instead</a></p><?php endif; ?>
  </form>
</div>

</div></div>
<?php include 'admin-css.php'; ?>
