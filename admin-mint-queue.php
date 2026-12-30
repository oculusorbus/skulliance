<?php
/*
 * admin-mint-queue.php -- what is waiting on a human before it is minted.
 *
 * THIS IS TRIAGE, NOT JUDGEMENT, AND THE DEFAULT ANSWER IS YES.
 *
 * The point is not to decide who deserves to mint -- everybody does, and a
 * mint is the platform working. The point is that the art is composited from
 * nine independent layers and a combination can be wrong in a way no rule
 * catches: pieces that collide only at full resolution, a pairing that reads
 * as something it should not. What this queue protects is the VISUAL
 * INTEGRITY OF THE COLLECTION, and almost everything in it should be waved
 * through.
 *
 * SO A TURN-DOWN IS USUALLY OUR BUG, NOT THEIRS. The common case is two
 * traits whose layer order is wrong, which is something to go and fix rather
 * than something the player did. That is why the reason box asks for the
 * remedy as well as the conflict: refused with a plan is a player who comes
 * back, refused with a verdict is one who does not.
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
	} else if ($act === 'revise') {
		/* NOT a refusal and NOT a state change -- the row stays in this queue,
		   because what is being waited on is usually our own art. */
		$mq_ok  = dhcmint_revise($conn, $id, $mq_me, $why);
		$mq_msg = $mq_ok
			? 'Told them what to expect. It stays in the queue until you approve it.'
			: ($why === '' ? 'Say what needs sorting out first - a delay with no explanation '
			               . 'is just a delay.'
			               : 'Could not record that.');
	}
	if ($mq_ok) error_log("dhcmint: $act on row $id by user $mq_me");
}

$mq_waiting = dhcmint_queue($conn, $mq_net, array('requested'));
$mq_stale   = dhcmint_stale_list($conn, $mq_net);

include 'header.php';
admin_chrome('mintqueue');
?>
<?php include 'admin-css.php'; ?>
<style>
/* The hold-back button is deliberately quieter than Approve. They are not
   two equal choices: one is what happens to almost everything in this queue
   and the other is the exception. Scoped here rather than added to the shared
   admin sheet, because nowhere else has this asymmetry. */
.adm .adm-btn-quiet{background:transparent;border:1px solid rgba(255,255,255,.18);
  color:#9fb6c8;box-shadow:none}
.adm .adm-btn-quiet:hover{border-color:#ff8c8c;color:#ff8c8c}
</style>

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
    <p class="adm-note">
      <b>Approving is the normal answer.</b> You are looking for layers that collide at full
      size, not for Fighters that deserve it &mdash; everything else goes through.
      <br>The other option is a <b>revise note</b>: it is not a refusal and it does not move
      the Fighter anywhere. It tells the player what has to be sorted out and roughly when,
      and the request <b>stays on this list</b> until you approve it &mdash; because what is
      usually being waited on is our own art, not their build.
      <br>The picture below is the <b>full-resolution composite</b>, rendered the same way
      the mint renders it &mdash; not the card the player built against, which is drawn from
      a different set of files and can look fine while this one does not.
    </p>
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
         * THE REAL RENDER, NOT A STACK OF WEB ART.
         *
         * This stacked the 1000px files with CSS, which is the right picture
         * drawn from the WRONG files -- the mint composites from
         * dhc/mint/masters, a separate set at full resolution. A piece that
         * collides only in the master would have been invisible here, and
         * this review exists to catch exactly that.
         *
         * admin-mint-preview.php runs dhcmint_render() at 2500 and scales
         * down. Nothing is pinned: rendering is free, STORING is what costs,
         * and the storing happens after the yes.
         */
        ?>
        <a href="admin-mint-preview.php?fighter=<?php echo (int) $q['fighter_id']; ?>&w=2500"
           target="_blank" rel="noopener" title="Open at full size">
          <img loading="lazy" alt=""
               src="admin-mint-preview.php?fighter=<?php echo (int) $q['fighter_id']; ?>&w=900"
               style="width:100%;max-width:460px;border:1px solid rgba(0,200,160,.18);background:#07111d">
        </a>
        <form method="post" style="margin-top:10px">
          <input type="hidden" name="row" value="<?php echo (int) $q['id']; ?>">
          <?php
          /*
           * A TEXTAREA, BECAUSE THE PLAYER READS THIS. A one-line box got a
           * one-line answer -- "arms clip" -- which tells somebody their
           * Fighter was refused and nothing they can do with it. What belongs
           * here is the conflict AND the remedy: which two traits fight, at
           * what size, and whether the fix is reordering those layers or
           * barring that pair, so the refusal reads as a plan rather than a
           * verdict.
           */
          ?>
          <textarea class="adm-input" name="reason" rows="4"
                    style="width:100%;max-width:46rem;display:block;resize:vertical;
                           font:inherit;line-height:1.5"
                    placeholder="For a revise note: what collides, what you are going to do about it, and roughly when. The player reads this word for word."><?php echo htmlspecialchars((string) ($q['reject_reason'] ?? '')); ?></textarea>
          <?php if (!empty($q['revised_at'])): ?>
            <p class="adm-note" style="margin:6px 0 0"><b class="warn">Revise note sent
              <?php echo htmlspecialchars((string) $q['revised_at']); ?></b> &mdash; the text above
              is what they were told. Edit and send again, or approve once it is sorted.</p>
          <?php endif; ?>
          <?php /* Approve first and alone on its row: it is what happens to
                   almost everything here, and a refusal sitting beside it as
                   an equal makes the queue read as a decision rather than a
                   check. */ ?>
          <button class="adm-btn" type="submit" name="act" value="approve">Looks right &mdash; approve</button>
          <button class="adm-btn adm-btn-quiet" type="submit" name="act" value="revise"
                  title="Tells them what needs sorting out and roughly when. It stays in this queue.">
            Send a revise note</button>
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


</html>
