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
require_once __DIR__ . '/avatar-lib.php';
admin_require();

/*
 * WHO ASKED, AS A FACE.
 *
 * Three requests landed within a minute of each other and were read as one
 * player's: the name was there, in the middle of a sentence, in a queue of
 * identical-looking rows. Two other people's Fighters got approved under a
 * reply telling the wrong player they were all his, and he had to correct it.
 *
 * A row of cards is scanned, not read. The avatar is the only part of a row
 * that identifies somebody without being read, and it is the same picture
 * Discord shows beside everything they say, so the recognition is free.
 */
function mq_who($row) {
	$name = trim((string) ($row['username'] ?? '')) ?: 'unknown';
	printf('<span class="mq-who"><img src="%s" alt="" width="22" height="22" '
	     . 'onerror="this.src=\'%s\'"><b>%s</b></span>',
		htmlspecialchars(avatar_url((string) ($row['discord_id'] ?? ''),
		                            (string) ($row['avatar'] ?? ''), 64)),
		htmlspecialchars(AVATAR_PLACEHOLDER), htmlspecialchars($name));
}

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
$mq_changed = dhcmint_stale_list($conn, $mq_net);
/* Split on who is being waited for: a reviewer, or the owner. */
$mq_stale   = array_values(array_filter($mq_changed, function ($r) { return !empty($r['needs_review']); }));
$mq_cleared = array_values(array_filter($mq_changed, function ($r) { return  empty($r['needs_review']); }));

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

/* The face of whoever asked, inline in the row's one line of text. A queue
   of near-identical cards is scanned rather than read, and this is the only
   part of a row that says who it belongs to without being read. */
.mq-who{display:inline-flex;align-items:center;gap:6px;vertical-align:-6px}
.mq-who img{width:22px;height:22px;border-radius:50%;object-fit:cover;
  background:#07111d;border:1px solid rgba(0,200,160,.35)}
.mq-who b{color:#dce9f5}

/* --- the art, and the viewer ------------------------------------- */
/* .adm button paints every admin button solid #00c8a0 with 11px of padding,
   and it outranks a bare .mq-zoom -- which framed the art in a fat bright
   green border. The art IS the control here, so this one button has to opt
   out of the admin button look entirely, at matching specificity. */
.adm button.mq-zoom{display:block;padding:0;border:1px solid rgba(0,200,160,.18);
  background:#07111d;color:inherit;font-weight:normal;font-size:inherit;
  cursor:zoom-in;position:relative;width:100%;max-width:460px;line-height:0;
  align-self:auto}
.mq-zoom img{display:block;width:100%}
.mq-zoom-hint{position:absolute;left:0;right:0;bottom:0;padding:7px 10px;line-height:1.3;
  font-size:10px;letter-spacing:.12em;text-transform:uppercase;color:#cfe3f2;
  background:linear-gradient(180deg,rgba(3,8,14,0),rgba(3,8,14,.85));
  opacity:0;transition:opacity .18s ease}
.mq-zoom:hover .mq-zoom-hint,.mq-zoom:focus-visible .mq-zoom-hint{opacity:1}

/*
 * THE WHOLE COMPOSITE, AS LARGE AS THE SCREEN ALLOWS.
 *
 * This constrained the image by WIDTH only. The render is square --
 * imagecreatetruecolor($w, $w) -- so on a wide screen max-width:100% made it
 * as tall as the window is wide, roughly 700px taller than the viewport, and
 * the reviewer had to scroll a composite they are supposed to take in at a
 * glance. Reported as "way too big".
 *
 * A column flex with the image track taking the slack, so the picture is
 * bounded by BOTH dimensions and the bar never overlaps it. "Actual size"
 * lifts both bounds and the track scrolls, which is the mode that exists for
 * looking closely at one spot.
 */
#mq-view{position:fixed;inset:0;z-index:200;display:none;background:rgba(3,7,12,.97);
  padding:0;cursor:zoom-out}
#mq-view.on{display:flex;flex-direction:column}
#mq-pic{flex:1 1 auto;min-height:0;display:flex;align-items:center;justify-content:center;
  overflow:auto;padding:10px}
#mq-view img{display:block;max-width:100%;max-height:100%;width:auto;height:auto;
  object-fit:contain}
#mq-view.actual #mq-pic{align-items:flex-start;justify-content:flex-start}
#mq-view.actual img{max-width:none;max-height:none}
#mq-bar{flex:0 0 auto;z-index:1;display:flex;gap:10px;align-items:center;
  flex-wrap:wrap;padding:10px 14px;background:rgba(3,7,12,.92);cursor:auto;
  border-bottom:1px solid rgba(0,200,160,.18)}
#mq-bar b{color:#e6f2ff;font-size:13px;margin-right:auto}
#mq-bar button{font:inherit;font-size:10px;letter-spacing:.12em;text-transform:uppercase;
  padding:9px 13px;min-height:40px;cursor:pointer;background:transparent;
  border:1px solid rgba(0,200,160,.35);color:#00c8a0}
#mq-bar button:hover{background:#00c8a0;color:#07111d}
#mq-view .load{color:#8fa6b8;font-size:12px;text-align:center;padding:30px}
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
          &middot; built by <?php mq_who($q); ?>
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
        <?php
        /*
         * CLICK OPENS IT FULL SCREEN, IN PAGE.
         *
         * This was a link to a new tab, which means leaving the queue,
         * zooming, going back, and losing your place -- for the one action
         * the page exists for. Judging whether two layers collide needs the
         * art as large as the screen allows, and it needs the decision
         * buttons still underneath when you close it.
         *
         * The 900px copy stays as the thumbnail; the viewer loads the 2500px
         * master only when asked, so a queue of twenty does not fetch twenty
         * full-resolution renders nobody looked at.
         */
        ?>
        <button type="button" class="mq-zoom"
                data-full="admin-mint-preview.php?fighter=<?php echo (int) $q['fighter_id']; ?>&amp;w=2500"
                data-who="<?php echo htmlspecialchars(($q['asset_name'] ?: dhcf_default_name((int) $q['serial'])) . ' - ' . (string) $q['fighter_name']); ?>"
                title="Click to inspect at full size">
          <img loading="lazy" alt=""
               src="admin-mint-preview.php?fighter=<?php echo (int) $q['fighter_id']; ?>&amp;w=900">
          <span class="mq-zoom-hint">Click to inspect full size</span>
        </button>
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
  <h4>Changed since minting &mdash; needs another look (<?php echo count($mq_stale); ?>)</h4>
  <p class="adm-note">
    These are <b>already on chain</b>, and their owner has changed the build since. The
    token still describes the old one until they push an update &mdash; and the update
    rewrites the artwork too, so it can introduce exactly the collisions this page exists
    to catch, on a token that is already out in the world.
    <br><b>Approving here clears them to update.</b> It does not re-mint anything and does
    not move the Fighter: the same approval that gates a first mint gates this, because it
    records <i>which build</i> was looked at.
  </p>
  <?php if ($mq_cleared): ?>
    <p class="adm-note"><b class="ok-dot"><?php echo count($mq_cleared); ?> cleared</b> and
    waiting on the owner to push the update &mdash;
    <?php $bits = array(); foreach ($mq_cleared as $c) $bits[] = (string) $c['asset_name'];
          echo htmlspecialchars(implode(', ', $bits)); ?>.
    Nothing for you to do with those.</p>
  <?php endif; ?>
  <?php if (!$mq_stale): ?>
    <p class="adm-note">Nothing waiting on you.</p>
  <?php else: ?>
    <?php foreach ($mq_stale as $q): ?>
      <div style="border-top:1px solid rgba(0,200,160,.14);padding:14px 0;margin-top:10px">
        <p class="adm-note" style="margin:0 0 8px">
          <b><?php echo htmlspecialchars((string) $q['asset_name']); ?></b>
          &mdash; <?php echo htmlspecialchars((string) $q['fighter_name']); ?>
          &middot; held by <?php mq_who($q); ?>
          &middot; minted <?php echo htmlspecialchars((string) $q['confirmed_at']); ?>
        </p>
        <?php /* The composite as it is NOW -- which is the thing being judged,
                 not what was minted. */ ?>
        <button type="button" class="mq-zoom"
                data-full="admin-mint-preview.php?fighter=<?php echo (int) $q['fid']; ?>&amp;w=2500"
                data-who="<?php echo htmlspecialchars((string) $q['asset_name'] . ' - the CHANGED build'); ?>"
                title="Click to inspect at full size">
          <img loading="lazy" alt=""
               src="admin-mint-preview.php?fighter=<?php echo (int) $q['fid']; ?>&amp;w=900">
          <span class="mq-zoom-hint">Click to inspect full size</span>
        </button>
        <form method="post" style="margin-top:10px">
          <input type="hidden" name="row" value="<?php echo (int) $q['id']; ?>">
          <textarea class="adm-input" name="reason" rows="3"
                    style="width:100%;max-width:46rem;display:block;resize:vertical;
                           font:inherit;line-height:1.5"
                    placeholder="For a revise note: what collides in the new build, and what you intend to do about it."><?php echo htmlspecialchars((string) ($q['reject_reason'] ?? '')); ?></textarea>
          <button class="adm-btn" type="submit" name="act" value="approve">Looks right &mdash; let them update</button>
          <button class="adm-btn adm-btn-quiet" type="submit" name="act" value="revise">Send a revise note</button>
        </form>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>


<div id="mq-view" aria-hidden="true">
  <div id="mq-bar">
    <b id="mq-who"></b>
    <button type="button" id="mq-actual">Actual size</button>
    <button type="button" id="mq-close">Close</button>
  </div>
  <div id="mq-pic">
    <p class="load" id="mq-load">Rendering at 2500px&hellip;</p>
    <img id="mq-img" alt="">
  </div>
</div>
<script>
(function () {
  var view = document.getElementById('mq-view');
  var img  = document.getElementById('mq-img');
  var load = document.getElementById('mq-load');
  var who  = document.getElementById('mq-who');
  if (!view) return;

  function open(src, label) {
    who.textContent = label || '';
    /* Blanked before the new src is set, or the previous Fighter is shown
       under the new name for as long as the render takes -- which on a
       2500px composite is seconds, and is exactly long enough to judge the
       wrong art. */
    img.removeAttribute('src');
    img.style.display = 'none';
    load.style.display = 'block';
    view.classList.remove('actual');
    view.classList.add('on');
    view.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    img.onload = function () { load.style.display = 'none'; img.style.display = 'block'; };
    img.onerror = function () { load.textContent = 'That render failed. Reload and try again.'; };
    img.src = src;
  }
  function close() {
    view.classList.remove('on');
    view.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    /* Dropped so a queue of twenty does not hold twenty full-resolution
       composites in memory. */
    img.removeAttribute('src');
  }

  document.querySelectorAll('.mq-zoom').forEach(function (b) {
    b.onclick = function () { open(b.dataset.full, b.dataset.who); };
  });

  document.getElementById('mq-close').onclick = close;
  /* Clicking the backdrop closes; clicking the bar or the image does not, so
     dragging to scan a large image cannot dismiss it by accident. */
  /* The picture track fills the view now, so a click on the empty space
     around the image lands on IT rather than on the backdrop. Both count as
     outside; the image and the bar do not. */
  view.onclick = function (e) {
    if (e.target === view || e.target.id === 'mq-pic') close();
  };
  document.getElementById('mq-actual').onclick = function (e) {
    e.stopPropagation();
    view.classList.toggle('actual');
    this.textContent = view.classList.contains('actual') ? 'Fit to screen' : 'Actual size';
  };
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && view.classList.contains('on')) close();
  });
}());
</script>
</html>
