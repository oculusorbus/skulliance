<?php
/*
 * admin-mint.php -- is the mint ready, and what is it about to do.
 *
 * A PAGE AND NOT A SCRIPT because the owner is usually on a phone, and
 * because every question here ("is the key loaded", "does the policy id
 * still match", "can Anvil hear us") is one whose answer changes with
 * the server rather than with the code. A CLI probe cannot answer what
 * the WEB SAPI has -- that is written down in multichain.md about
 * ext/sodium and it is exactly as true here.
 *
 * IT IS READ-ONLY ABOUT MONEY. Nothing on this page builds, signs or
 * submits a transaction. The only thing it writes is the cached policy
 * id, the first time one is resolved. Minting happens from the player's
 * own flow with the player's own wallet paying; an admin page that
 * could mint would be an admin page that could mint by accident.
 *
 * THE PREPROD/MAINNET SPLIT IS SHOWN, NOT CHOSEN. Both are rendered
 * side by side on purpose. The failure this guards against is doing a
 * rehearsal and believing it was preprod.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/dhcfighters-config.php';
require_once __DIR__ . '/lib/ipfs-lib.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';
admin_require();

include 'header.php';
admin_chrome('mint');
?>
<?php include 'admin-css.php'; ?>

<?php
dhcmint_install($conn);

/*
 * THE GATE, OPENED AND CLOSED FROM HERE.
 *
 * Not a general "run some SQL" page, deliberately. admin-deploy.php
 * calls itself the only page on the platform that runs a command and
 * wraps that in a great deal of care; an arbitrary-SQL page would be a
 * second one with a far larger blast radius, reachable by anyone who
 * ever got this session. The gate is one setting with two values, so
 * it gets one control with two values.
 *
 * POST ONLY, because a GET is something a prefetch, a restored bookmark
 * or a crawler can do on your behalf -- the same reason the deploy
 * button is POST.
 *
 * AND MAINNET HAS TO BE TYPED OUT. Opening preprod costs nothing;
 * opening mainnet means the public can put real assets on chain under
 * a policy that never closes. A button that does both with the same
 * gesture is a button that will eventually do the wrong one.
 */
$mx_msg = ''; $mx_ok = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gate'])) {
	$net  = (string) $_POST['gate'];
	$open = !empty($_POST['open']);
	$ok   = in_array($net, anvil_networks(), true);

	if ($ok && $open && $net === 'mainnet' && trim((string) ($_POST['confirm'] ?? '')) !== 'MAINNET') {
		$mx_msg = 'Type MAINNET in the box to open mainnet minting.';
	} else if (!$ok) {
		$mx_msg = 'Unknown network.';
	} else {
		dhcmint_set_setting($conn, "open_$net", $open ? 'yes' : 'no');
		$mx_ok  = true;
		$mx_msg = 'Minting is now ' . ($open ? 'OPEN' : 'CLOSED') . ' on ' . $net . '.';
		error_log('dhcmint: gate ' . ($open ? 'opened' : 'closed') . " on $net by user "
		          . (int) ($_SESSION['userData']['user_id'] ?? 0));
	}
}

/*
 * SWITCHING THE BUILDER, which is the whole point of having two.
 *
 * Not guarded like the mainnet gate is. Both builders produce the same
 * tokens -- same policy, same asset names, same datum -- so this changes HOW
 * a mint is made and nothing about WHAT is made. It is the control you reach
 * for when one of them is down, so it must not take a confirmation phrase to
 * use in a hurry.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['builder'])) {
	$net = (string) $_POST['builder_net'];
	$b   = $_POST['builder'] === 'anvil' ? 'anvil' : 'native';
	if (!in_array($net, anvil_networks(), true)) {
		$mx_msg = 'Unknown network.';
	} else {
		dhcmint_set_setting($conn, 'builder_' . $net, $b);
		$mx_ok  = true;
		$mx_msg = strtoupper($net) . ' now builds with ' . $b . '.';
		error_log("dhcmint: builder on $net set to $b by user "
		          . (int) ($_SESSION['userData']['user_id'] ?? 0));
	}
}

/* Counts per network, so the page says what has actually happened. */
$mx_counts = array();
$r = @$conn->query("SELECT network, state, COUNT(*) n FROM dhc_mints GROUP BY network, state");
if ($r) while ($row = $r->fetch_assoc()) $mx_counts[$row['network']][$row['state']] = (int) $row['n'];

/* The most recent rows, whatever network. */
$mx_recent = array();
$r = @$conn->query("SELECT * FROM dhc_mints ORDER BY updated_at DESC LIMIT 25");
if ($r) while ($row = $r->fetch_assoc()) $mx_recent[] = $row;
?>

<h1 class="adm-h1">MINT</h1>
<p class="adm-note"><b><?php echo htmlspecialchars(dhcmint_collection_name()); ?></b> &mdash;
CIP-68 on a native-script policy. The reference token (100) holds the metadata and lives at an
address we control; the user token (222) is what the player holds. Nothing on this page builds,
signs or submits anything.</p>

<?php foreach (anvil_networks() as $net):
	$ready = dhcmint_readiness($conn, $net);
	$allOk = true; foreach ($ready as $x) if (!$x['ok']) $allOk = false;
	$c = $mx_counts[$net] ?? array();
?>
<div class="adm-card">
  <h4><?php echo strtoupper($net); ?>
    <?php if ($net === 'mainnet'): ?><span class="warn">&mdash; real money</span><?php endif; ?></h4>
  <p class="adm-note">
    <?php if ($allOk): ?>
      <span class="ok-dot">ready</span> every precondition met.
    <?php else: ?>
      <b class="warn">not ready</b> &mdash; the unticked rows below are what is missing.
    <?php endif; ?>
    <?php if ($c): ?>
      <br><?php $bits = array(); foreach ($c as $s => $n) $bits[] = "$n $s";
            echo htmlspecialchars(implode(', ', $bits)); ?>
    <?php else: ?>
      <br>nothing minted on this network yet.
    <?php endif; ?>
  </p>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <?php foreach ($ready as $x): ?>
    <tr>
      <td style="width:1.6rem"><?php echo $x['ok'] ? '<span class="ok-dot">&#10003;</span>' : '<b class="warn">&#10007;</b>'; ?></td>
      <td><?php echo htmlspecialchars($x['label']); ?></td>
      <td><small><?php echo htmlspecialchars($x['detail']); ?></small></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>
<?php endforeach; ?>

<div class="adm-card">
  <h4>What a mint will say</h4>
  <?php
  /* A real Fighter if there is one, so the preview is not a fiction. */
  $mx_f = null;
  $r = @$conn->query("SELECT id, serial, name, traits FROM dhc_fighters
                       WHERE invalid = 0 AND disassembled_at IS NULL
                       ORDER BY serial ASC LIMIT 1");
  if ($r) $mx_f = $r->fetch_assoc();
  if (!$mx_f) {
	  echo '<p class="adm-note">No Fighter to preview against yet.</p>';
  } else {
	  $mx_tr = json_decode((string) $mx_f['traits'], true) ?: array();
	  $mx_plain = dhcmint_asset_plain($mx_f['serial']);
	  try {
		  $mx_meta = dhcmint_metadata($mx_f, $mx_tr, 'bafybeieXAMPLEcidNOTpinnedYET0000000000000000000000000', 'preprod');
	  } catch (Exception $e) { $mx_meta = array('error' => $e->getMessage()); }
  ?>
  <p class="adm-note">Fighter #<?php echo (int) $mx_f['serial']; ?>
    &mdash; asset name <code><?php echo htmlspecialchars($mx_plain); ?></code>,
    reference <code>(100) <?php echo htmlspecialchars(cardano_cip68_asset_name(100, $mx_plain)); ?></code>,
    user <code>(222) <?php echo htmlspecialchars(cardano_cip68_asset_name(222, $mx_plain)); ?></code>.
    <br><small>The CID below is a placeholder &mdash; metadata is only ever built from a real pin.</small></p>
  <pre class="adm-pre" style="white-space:pre-wrap;word-break:break-word"><?php
    echo htmlspecialchars(json_encode($mx_meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?></pre>
  <?php } ?>
</div>

<div class="adm-card">
  <h4>Full-resolution art</h4>
  <?php
  /* The mint renders from the 2500px masters, not the 1000px web art.
     This reports whether every master a Fighter needs is actually on
     disk, because that is the failure that would otherwise be found
     halfway through a mint. */
  $mx_miss = array();
  if ($mx_f) {
	  $tmp = sys_get_temp_dir() . '/dhcmint-preview-' . (int) $mx_f['id'] . '.png';
	  $rr = dhcmint_render($mx_tr, (int) $mx_f['serial'], $tmp, 500);
	  $mx_miss = $rr['missing'];
	  @unlink($tmp);
  }
  ?>
  <p class="adm-note">
    <?php if (!$mx_f): ?>Nothing to check.
    <?php elseif (!$mx_miss): ?>
      <span class="ok-dot">&#10003;</span> every layer Fighter #<?php echo (int) $mx_f['serial']; ?>
      needs has a 2500px master.
    <?php else: ?>
      <b class="warn">missing masters:</b>
      <?php echo htmlspecialchars(implode(', ', $mx_miss)); ?>
    <?php endif; ?>
    <br><small>Armless torsos come from <code>dhc/mint/torso-noarms/</code>, which
    <code>dhc/armless-stamp.php</code> writes. Backgrounds are full-resolution JPEG; everything
    with transparency is PNG.</small></p>
</div>

<?php if ($mx_recent): ?>
<div class="adm-card">
  <h4>Recent</h4>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Serial</th><th>Network</th><th>State</th><th>Tx</th><th>When</th><th>Error</th></tr>
    <?php foreach ($mx_recent as $m): ?>
    <tr>
      <td><?php echo (int) $m['serial']; ?></td>
      <td><?php echo htmlspecialchars($m['network']); ?></td>
      <td><?php echo htmlspecialchars($m['state']); ?></td>
      <td><small><?php echo $m['tx_hash'] !== '' ? htmlspecialchars(substr($m['tx_hash'], 0, 16)) . '&hellip;' : '&mdash;'; ?></small></td>
      <td><small><?php echo htmlspecialchars($m['updated_at']); ?></small></td>
      <td><small class="warn"><?php echo htmlspecialchars($m['error']); ?></small></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>
<?php endif; ?>

<?php $mx_head = dhcmint_pin_headroom($conn); $mx_use = dhcmint_pin_usage($conn); ?>
<div class="adm-card">
  <h4>Pinning headroom</h4>
  <p class="adm-note">
    <?php if (!ipfs_provider()): ?>
      No IPFS provider chosen yet.
    <?php elseif ($mx_head['cap'] === 0): ?>
      <b><?php echo htmlspecialchars(ipfs_provider()); ?></b> publishes no file cap.
      <?php echo (int) $mx_use['total']; ?> distinct image<?php echo $mx_use['total'] === 1 ? '' : 's'; ?> pinned so far.
    <?php else: ?>
      <b><?php echo (int) $mx_head['used']; ?> of <?php echo (int) $mx_head['cap']; ?></b>
      files used on <b><?php echo htmlspecialchars(ipfs_provider()); ?></b>'s free tier
      &mdash; <?php echo (int) $mx_head['left']; ?> left.
      <?php if ($mx_head['warn']): ?>
        <br><b class="warn">Approaching the cap.</b>
      <?php endif; ?>
    <?php endif; ?>
  </p>
  <p class="adm-note"><small>
    Counted as DISTINCT images, not mints: two Fighters with identical traits produce the same
    file and cost one, and a Fighter reverting to an earlier look reuses the file it already had.
    <br><b>Running out is not an emergency.</b> <code>ipfs://</code> is the file's fingerprint,
    not an address at a company, so moving to another provider changes nothing in any token
    already minted &mdash; old files keep their addresses, new files go elsewhere, everything
    resolves the same. Every pinned file is also kept in <code>dhc/mint/images/</code> named by
    CID, so a provider disappearing costs an upload rather than the artwork.
  </small></p>
  <?php if (count($mx_use['by_provider']) > 1): ?>
    <p class="adm-note">Pinned across:
      <?php $bits = array(); foreach ($mx_use['by_provider'] as $pv => $n) $bits[] = "$n at $pv";
            echo htmlspecialchars(implode(', ', $bits)); ?></p>
  <?php endif; ?>
</div>

<?php if ($mx_msg !== ''): ?>
  <p class="adm-msg <?php echo $mx_ok ? 'good' : 'bad'; ?>"><?php echo htmlspecialchars($mx_msg); ?></p>
<?php endif; ?>

<div class="adm-card">
  <h4>Who builds the transaction</h4>
  <p class="adm-note">
    Anvil builds and submits for us, or we do both ourselves through Koios.
    <b>The tokens are identical either way</b> &mdash; same policy, same asset names,
    same datum &mdash; so this can be switched mid-collection and no holder could tell.
    It exists because Anvil can be down, can change its terms, or can stop existing,
    and a collection that mints on demand has to outlive all three.
  </p>
  <?php foreach (anvil_networks() as $net): $b = dhcmint_builder($conn, $net); ?>
    <form method="post" style="margin:0 0 10px">
      <input type="hidden" name="builder_net" value="<?php echo htmlspecialchars($net); ?>">
      <p class="adm-note"><b><?php echo strtoupper($net); ?></b> builds with
        <b><?php echo $b === 'anvil' ? 'Anvil' : 'native (Koios)'; ?></b>.
        <?php if ($b === 'anvil'): ?>
          <br><small>Anvil's keys are answering 403 on every procedure, so this path
          cannot currently mint.</small>
        <?php else: ?>
          <br><small>No Anvil account is involved, and no per-mint fee beyond the chain's own.</small>
        <?php endif; ?>
      </p>
      <button class="adm-btn" type="submit" name="builder"
              value="<?php echo $b === 'anvil' ? 'native' : 'anvil'; ?>">
        Switch to <?php echo $b === 'anvil' ? 'native' : 'Anvil'; ?>
      </button>
    </form>
  <?php endforeach; ?>
</div>

<div class="adm-card">
  <h4>The gate</h4>
  <p class="adm-note">Readiness says the machinery works. This says we meant it. Closed by
  default, and a mint endpoint refuses while it is shut whatever else is green.</p>
  <?php foreach (anvil_networks() as $net): $isOpen = dhcmint_is_open($conn, $net); ?>
    <form method="post" style="margin:0 0 10px">
      <input type="hidden" name="gate" value="<?php echo htmlspecialchars($net); ?>">
      <p class="adm-note"><b><?php echo strtoupper($net); ?></b> is
        <b class="<?php echo $isOpen ? 'warn' : ''; ?>"><?php echo $isOpen ? 'OPEN' : 'closed'; ?></b>.
        <?php if (!$isOpen && $net === 'mainnet'): ?>
          <br><input class="adm-input" type="text" name="confirm" placeholder="type MAINNET to confirm"
                     autocomplete="off" style="max-width:16rem">
        <?php endif; ?>
      </p>
      <?php if ($isOpen): ?>
        <button class="adm-btn" type="submit" name="open" value="">Close <?php echo $net; ?></button>
      <?php else: ?>
        <button class="adm-btn" type="submit" name="open" value="1">Open <?php echo $net; ?></button>
      <?php endif; ?>
    </form>
  <?php endforeach; ?>
</div>

<div class="adm-card">
  <h4>Rehearsal</h4>
  <p class="adm-note">
    <a href="admin-mint-rehearsal.php"><b>Mint one Fighter on preprod</b></a> &mdash; walks a
    Fighter of yours through prepare, build and submit with a real wallet paying testnet ADA.
    That page is locked to preprod and cannot be pointed at mainnet.
    <br><small>The preprod gate has to be open &mdash; the control is above.</small>
  </p>
</div>

<div class="adm-card">
  <h4>Where the pieces are</h4>
  <p class="adm-note">
    <code>lib/anvil-lib.php</code> &mdash; the Anvil API. It is tRPC, not REST, which is
    documented nowhere public; the wire format is in that file's header.<br>
    <code>lib/cardano-lib.php</code> &mdash; CBOR walking, the transaction body hash and the
    policy witness. Uses <?php echo htmlspecialchars(cardano_sodium_kind()); ?>.<br>
    <code>lib/dhcmint-lib.php</code> &mdash; the Fighter half: asset names, CIP-68 metadata,
    the 2500px render, and the state machine.<br>
    <code>lib/ipfs-lib.php</code> &mdash; pinning, with the provider still to be chosen.<br>
    <code>dhc2-mint-design.md</code> &mdash; why any of it is shaped this way.<br>
    <code>php dhcmint-harness.php</code> &mdash; the checks that do not need a key.
  </p>
</div>
</html>
