<?php
/*
 * admin-mint-queue.php -- what is waiting on a human before it is minted.
 *
 * WHY A HUMAN AT ALL. Minting is permanent and the art is composited from
 * nine independent layers, so a combination can be wrong in a way no rule
 * catches: pieces that collide only at full resolution, a pairing that reads
 * as something it should not. A review is cheap and a bad token is forever.
 *
 * THE REVIEW IS OF THE FULL-RESOLUTION COMPOSITE, not the 250px card. The
 * armless torso plates are stamped onto the 2500px masters, so the thing the
 * player saw while building is a DERIVED, smaller picture -- the one that
 * gets minted has been through a different code path and is the one worth
 * looking at.
 *
 * NOTHING IS RENDERED UNTIL IT IS APPROVED. A request costs one row; the
 * 2500px render and the IPFS pin happen after the yes. Rendering first so
 * the reviewer has something to look at would spend a Pinata slot on every
 * request including the refused ones -- and the free tier is 500 files.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/dhcfighters-lib.php';
require_once __DIR__ . '/lib/ipfs-lib.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';
admin_require();

$mq_net = isset($_GET['net']) && $_GET['net'] === 'mainnet' ? 'mainnet' : 'preprod';
$mq_me  = (int) ($_SESSION['userData']['user_id'] ?? 0);
$mq_msg = ''; $mq_ok = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act'])) {
	$id  = (int) ($_POST['row'] ?? 0);
	$act = (string) $_POST['act'];
	$why = trim((string) ($_POST['reason'] ?? ''));

	$r = @$conn->query(sprintf("SELECT m.*, f.traits_hash FROM dhc_mints m
	                            INNER JOIN dhc_fighters f ON f.id = m.fighter_id
	                            WHERE m.id = %d LIMIT 1", $id));
	$row = $r && $r->num_rows ? $r->fetch_assoc() : null;

	if (!$row) {
		$mq_msg = 'No such request.';
	} else if ($act === 'approve') {
		$mq_ok  = dhcmint_approve($conn, $id, $mq_me);
		$mq_msg = $mq_ok ? 'Approved ' . $row['asset_name'] . '. The player can mint it now.'
		                 : 'Could not approve that.';
	} else if ($act === 'reject' || $act === 'reject_block') {
		$mq_ok = dhcmint_reject($conn, $id, $mq_me, $why);
		$mq_msg = $mq_ok ? 'Turned down.' : 'Could not record that.';
		if ($mq_ok && $act === 'reject_block' && !empty($row['traits_hash'])) {
			dhcmint_block_combination($conn, (string) $row['traits_hash'],
				$why !== '' ? $why : 'this combination cannot be minted', $mq_me);
			$mq_msg .= ' This COMBINATION is now barred, so nobody else can request it either.';
		}
	} else if ($act === 'unblock') {
		dhcmint_unblock_combination($conn, (string) ($_POST['hash'] ?? ''));
		$mq_ok = true; $mq_msg = 'That combination can be requested again.';
	}
	if ($mq_ok) error_log("dhcmint: $act on row $id by user $mq_me");
}

$mq_waiting = dhcmint_queue($conn, $mq_net, array('requested'));
$mq_stale   = dhcmint_stale_list($conn, $mq_net);
$mq_blocked = dhcmint_blocked_list($conn);

include 'header.php';
admin_chrome('mintqueue');
?>
<?php include 'admin-css.php'; ?>

<h1 class="adm-h1">MINT QUEUE &mdash; <?php echo strtoupper($mq_net); ?></h1>
<p class="adm-note">
  <a href="?net=preprod">preprod</a> &middot; <a href="?net=mainnet">mainnet</a>
  &middot; <a href="admin-mint.php">readiness and the gate</a>
  <br>Approval is
  <b><?php echo dhcmint_approval_required($conn, $mq_net) ? 'ON' : 'OFF'; ?></b>
  for <?php echo $mq_net; ?>.
  <?php if (!dhcmint_approval_required($conn, $mq_net)): ?>
    <b class="warn">Nothing is being reviewed &mdash; players mint straight through.</b>
  <?php endif; ?>
</p>

<?php if ($mq_msg !== ''): ?>
  <div class="adm-card"><p class="adm-note"><b class="<?php echo $mq_ok ? 'ok-dot' : 'warn'; ?>">
    <?php echo htmlspecialchars($mq_msg); ?></b></p></div>
<?php endif; ?>

<div class="adm-card">
  <h4>Waiting for you (<?php echo count($mq_waiting); ?>)</h4>
  <?php if (!$mq_waiting): ?>
    <p class="adm-note">Nothing waiting.</p>
  <?php else: ?>
    <p class="adm-note">The picture below is the <b>full-resolution composite</b>, rendered
    the same way the mint renders it &mdash; not the card the player built against.</p>
    <?php foreach ($mq_waiting as $q): ?>
      <div style="border-top:1px solid rgba(0,200,160,.14);padding:14px 0;margin-top:10px">
        <p class="adm-note" style="margin:0 0 8px">
          <b><?php echo htmlspecialchars($q['asset_name'] ?: dhcf_default_name((int) $q['serial'])); ?></b>
          &mdash; <?php echo htmlspecialchars((string) $q['fighter_name']); ?>
          &middot; built by <?php echo htmlspecialchars((string) $q['username']); ?>
          &middot; asked <?php echo htmlspecialchars((string) $q['requested_at']); ?>
        </p>
        <?php
          /*
           * STACKED AT 1000px, NOT RENDERED. Nothing is composited to a file
           * and nothing is pinned until this is approved -- the free Pinata
           * tier is 500 files and a refused request must not consume one.
           *
           * THROUGH dhcf_layers(), WITH THE WEBROOT, which is what makes this
           * a faithful preview rather than a pretty one: it is the single
           * source of draw order, and without the webroot argument it
           * silently drops the neckfill AND the armless-torso swap -- so a
           * Fighter wearing Augmented Arms would review with the torso's own
           * arms sticking out underneath, and mint without them.
           */
          /* dhcf_art_dir(), not a hardcoded 'dhc/web' -- the same lesson
             dhcfighters.php records beside its own call: the layout on disk
             is not a constant, and guessing it put "Undefined variable" into
             the alt text of every roster card once already. */
          $mq_art    = dhcf_art_dir();
          $mq_traits = json_decode((string) $q['live_traits'], true) ?: array();
          echo '<div style="position:relative;width:100%;max-width:420px;aspect-ratio:1;'
             . 'border:1px solid rgba(0,200,160,.18);background:#07111d">';
          foreach (dhcf_layers($mq_traits, __DIR__ . '/' . $mq_art) as $L) {
              $st = 'position:absolute;inset:0;width:100%;height:100%;'
                  . ($L['nudge'] ? 'transform:translateY(' . $L['nudge'] . '%);' : '')
                  . dhcf_layer_clip_css($L['clip']);
              echo '<img loading="lazy" alt="" style="' . htmlspecialchars($st) . '"'
                 . ' src="' . htmlspecialchars($mq_art . '/1000/' . $L['cat'] . '/' . $L['slug'] . '.png') . '">';
          }
          echo '</div>';
        ?>
        <form method="post" style="margin-top:10px">
          <input type="hidden" name="row" value="<?php echo (int) $q['id']; ?>">
          <input class="adm-input" type="text" name="reason" style="max-width:26rem"
                 placeholder="reason, if you are turning it down" autocomplete="off">
          <br>
          <button class="adm-btn" type="submit" name="act" value="approve">Approve</button>
          <button class="adm-btn" type="submit" name="act" value="reject">Turn down</button>
          <button class="adm-btn" type="submit" name="act" value="reject_block"
                  title="Turn this one down AND bar the combination for everyone">
            Turn down &amp; bar the combination</button>
        </form>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h4>Minted, then changed &mdash; should always be empty (<?php echo count($mq_stale); ?>)</h4>
  <p class="adm-note">
    <b>This is an alarm, not a to-do list.</b> A minted Fighter cannot be saved without
    rewriting its datum in the same step, so the database and the chain cannot drift apart
    &mdash; that is the rule, and it holds by construction rather than by anyone
    remembering. Anything appearing here means something changed a Fighter by a route that
    bypassed it: a direct database edit, an admin tool, or a bug.
    <?php if ($mq_stale): ?>
      <br><b class="warn">Something is here, which means the rule was bypassed. Worth
      finding out how before minting more.</b>
    <?php endif; ?>
  </p>
  <?php if ($mq_stale): ?>
    <table class="adm-table">
      <tr><th>Asset</th><th>Fighter</th><th>Owner</th><th>Minted</th></tr>
      <?php foreach ($mq_stale as $q): ?>
        <tr><td><?php echo htmlspecialchars((string) $q['asset_name']); ?></td>
            <td><?php echo htmlspecialchars((string) $q['fighter_name']); ?></td>
            <td><?php echo htmlspecialchars((string) $q['username']); ?></td>
            <td><small><?php echo htmlspecialchars((string) $q['confirmed_at']); ?></small></td></tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h4>Combinations nobody may mint (<?php echo count($mq_blocked); ?>)</h4>
  <p class="adm-note">
    Barred by trait combination rather than by Fighter, so the next player to assemble the
    same thing is told at the gate instead of after asking. Anyone already holding one keeps
    it &mdash; this stops it being minted, not built.
  </p>
  <?php if ($mq_blocked): ?>
    <table class="adm-table">
      <tr><th>Reason</th><th>Example</th><th></th></tr>
      <?php foreach ($mq_blocked as $b): ?>
        <tr>
          <td><?php echo htmlspecialchars((string) $b['reason']); ?></td>
          <td><small><?php echo htmlspecialchars((string) ($b['name'] ?: '-')); ?></small></td>
          <td><form method="post" style="margin:0">
            <input type="hidden" name="hash" value="<?php echo htmlspecialchars((string) $b['traits_hash']); ?>">
            <button class="adm-btn" type="submit" name="act" value="unblock">Allow again</button>
          </form></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
</html>
