<?php
/*
 * admin-infiltration.php -- submit and manage targets.
 *
 * A target is a post of ours worth replying to. There is no cadence: three
 * in a day or none for a fortnight, whichever suits. Nothing expires, so a
 * target stays infiltratable forever and only closes when it is retired
 * here.
 *
 * WHAT THIS PAGE IS REALLY FOR, beyond adding targets: the pending count.
 * Verification rests on one undocumented endpoint, and the day it changes,
 * submissions start parking instead of verifying. That number rising is how
 * we find out -- from this page rather than from Discord.
 *
 * Reads on GET. Every change is a POST, because a side effect on GET fires
 * on every prefetch.
 */
include 'db.php';
include 'skulliance.php';
/*
 * WEBHOOKS, EXPLICITLY, AND NOTHING ELSE LOADS IT.
 *
 * db.php does not include it and neither does skulliance.php, so without
 * this line skl_discordmsg() simply does not exist -- and every announce
 * in lib/infiltration-lib.php is guarded by function_exists(), which is
 * correct (a missing Discord post must never break an award) and is also
 * why the failure is SILENT. Targets were added and infiltrations were
 * paid with nothing ever reaching the channel, and the admin Health card
 * reported "no webhook" because getInfiltrationsWebhook() lives in the
 * credentials file that webhooks.php pulls in.
 *
 * include_once, not include: the file declares its functions at top level
 * and a second include is a fatal redeclare.
 */
include_once 'webhooks.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/dhcfighters-config.php';
require_once __DIR__ . '/dhcfighters-lib.php';
require_once __DIR__ . '/lib/infiltration-lib.php';
admin_require();

$ai_missing = infil_tables_missing($conn);
$ai_msgs    = array('ok' => array(), 'err' => array(), 'warn' => array());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

	if (isset($_POST['install'])) {
		list($made, $errs) = infil_install($conn);
		foreach ($errs as $e) $ai_msgs['err'][] = htmlspecialchars($e);
		$ai_missing = infil_tables_missing($conn);
		$_SESSION['ai_ok'] = $ai_missing ? 'Some tables could not be created.'
		                                 : 'Tables are in place.';

	} else if (isset($_POST['add'])) {
		$r = infil_target_add($conn, (string) $_POST['url'], (string) $_POST['label'],
		                      (int) $_POST['early'], (int) $_POST['main']);
		if ($r['id'] > 0) {
			/* The starting gun, and it only fires on a target that actually
			   saved -- announcing one that failed verification would send
			   members to a post they cannot infiltrate. Deferred inside
			   skl_discordmsg(), so the redirect does not wait on Discord. */
			infil_announce_target($conn, infil_target($conn, $r['id']));
			$_SESSION['ai_ok'] = function_exists('getInfiltrationsWebhook')
				? 'Target added and announced.'
				: 'Target added. No webhook configured, so nothing was announced.';
		} else {
			$_SESSION['ai_err'] = $r['why'];
		}

	} else if (isset($_POST['retire'])) {
		infil_target_retire($conn, (int) $_POST['target'], (int) $_POST['retire'] === 1);
		$_SESSION['ai_ok'] = ((int) $_POST['retire'] === 1) ? 'Target retired.' : 'Target reopened.';

	} else if (isset($_POST['announce'])) {
		/* FOR A TARGET THAT MISSED ITS OWN ANNOUNCEMENT -- added before the
		   webhook existed, or before this code did. Re-adding is not an
		   option: status_id is unique, so the insert would just be refused. */
		$t = infil_target($conn, (int) $_POST['target']);
		if ($t) {
			infil_announce_target($conn, $t);
			$_SESSION['ai_ok'] = function_exists('getInfiltrationsWebhook')
				? 'Announced.' : 'No webhook configured, so nothing was sent.';
		}

	} else if (isset($_POST['retry'])) {
		/*
		 * ASK X AGAIN, through the ordinary path rather than a parallel one.
		 * infil_submit() takes a bare status id as happily as a URL, so a
		 * retry is the same call the member made, with the same checks, the
		 * same award and the same upsert onto the row already there. A second
		 * code path for "the same thing but from the admin page" is how the
		 * two drift until only one of them is right.
		 */
		$sub = infil_submission($conn, (int) $_POST['retry']);
		if (!$sub) {
			$_SESSION['ai_err'] = 'No such submission.';
		} else if ($sub['state'] === 'verified') {
			$_SESSION['ai_err'] = 'That one is already verified.';
		} else {
			$r = infil_submit($conn, (int) $sub['user_id'], (int) $sub['target_id'],
			                  (string) $sub['status_id']);
			if ($r['state'] === INFIL_OK) {
				infil_announce($conn, $r);
				$_SESSION['ai_ok'] = 'Verified on retry.';
			} else if ($r['state'] === INFIL_PENDING) {
				$_SESSION['ai_ok'] = 'Still waiting: ' . $r['why'];
			} else {
				$_SESSION['ai_err'] = $r['why'];
			}
		}

	} else if (isset($_POST['drop'])) {
		/* Frees the one_per_target slot, which is the point: a comment that
		   parked against the wrong target cannot be re-submitted until the
		   row holding that slot is gone. */
		if (infil_submission_delete($conn, (int) $_POST['drop'])) {
			$_SESSION['ai_ok'] = 'Submission removed. That member can submit for the target again.';
		} else {
			/* Either it was gone already, or it was verified -- and a verified
			   row is the audit trail behind a trait that has been handed out. */
			$_SESSION['ai_err'] = 'Nothing removed. A verified submission cannot be deleted.';
		}

	} else if (isset($_POST['windows'])) {
		infil_target_windows($conn, (int) $_POST['target'], (int) $_POST['early'], (int) $_POST['main']);
		$_SESSION['ai_ok'] = 'Windows updated.';
	}
	header('Location: admin-infiltration.php');
	exit;
}
if (isset($_SESSION['ai_ok']))  { $ai_msgs['ok'][]  = htmlspecialchars($_SESSION['ai_ok']);  unset($_SESSION['ai_ok']); }
if (isset($_SESSION['ai_err'])) { $ai_msgs['err'][] = htmlspecialchars($_SESSION['ai_err']); unset($_SESSION['ai_err']); }

$ai_ready = count($ai_missing) === 0;
if ($ai_ready) {
	$ai_settled = infil_settle_due($conn);
	if ($ai_settled['targets'] > 0) {
		$ai_msgs['warn'][] = 'Closed ' . (int) $ai_settled['targets'] . ' target'
		  . ($ai_settled['targets'] === 1 ? '' : 's') . ', costing a rung to '
		  . (int) $ai_settled['docked'] . ' member'
		  . ($ai_settled['docked'] === 1 ? '' : 's') . ' who did not reply.';
	}
}

$ai_targets = $ai_ready ? infil_targets($conn) : array();
$ai_pending = $ai_ready ? infil_pending_count($conn) : 0;
$ai_waiting = $ai_ready ? infil_pending($conn, 50) : array();
$ai_recent  = $ai_ready ? infil_recent($conn, 40) : array();
$ai_hook    = function_exists('getInfiltrationsWebhook');

include 'header.php';
admin_chrome('infiltration');
?>
<?php include 'admin-css.php'; ?>
<style>
.adm-heat { display:inline-block; width:46px; height:7px; background:rgba(255,255,255,.1);
  vertical-align:middle; }
.adm-heat i { display:block; height:100%; background:#00c8a0; }
.adm-quote { color:#8aa0b4; font-size:.82rem; max-width:360px; }
/* The waiting queue. Its actions are destructive-adjacent and the owner
   reads this page on a phone, so the two buttons are given real height
   and kept apart rather than squeezed onto one line. */
.ai-wait td { vertical-align:top; }
.ai-acts { white-space:nowrap; }
.ai-acts form { margin:0 0 4px; }
.ai-acts button { padding:7px 10px; font-size:.78rem; cursor:pointer; }
.ai-drop { color:#e06c6c; }
@media (max-width:620px) {
  .ai-acts { white-space:normal; }
  .ai-acts form { display:block !important; }
  .ai-acts button { width:100%; }
}
</style>
<script>
/*
 * TWO FIXES FOR THE SAME FAULT, AND IT IS NOT A SUBTLE ONE.
 *
 * Adding a target asks X about the post before saving it, which is a
 * network call this page waits on. The button sat unchanged for the whole
 * of it, and the answer -- saved, or refused and why -- prints at the TOP
 * of the page while the form is a long way DOWN it. So: press, see
 * nothing, press again, scroll up, and read the Health count as your own
 * two attempts queueing. Both attempts had in fact been refused and no
 * target existed at all.
 *
 * 1. Every POST button here says what it is doing and cannot be pressed
 *    twice. Bound to submit rather than click, so Enter in a field counts.
 * 2. The flash is brought into view when the page comes back, because an
 *    answer printed above the fold on a phone is an answer nobody reads.
 */
(function () {
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || f.method.toLowerCase() !== 'post') return;
    if (f.dataset.sent === '1') { e.preventDefault(); return; }
    f.dataset.sent = '1';
    var b = e.submitter || f.querySelector('button[type="submit"], button:not([type])');
    if (!b) return;
    /*
     * CARRY THE BUTTON'S OWN name=value FIRST, then disable it.
     *
     * Every action on this page dispatches on the submit button's name --
     * add, retire, announce, windows, retry, drop -- and a DISABLED
     * control is not submitted. Disabling it inside the submit handler
     * therefore strips the one field that says what to do: the POST
     * arrives, matches no branch, and redirects with no message at all.
     * Which is indistinguishable from the silence this guard was written
     * to fix, and is how I broke Add a target while fixing it.
     */
    if (b.name) {
      var h = document.createElement('input');
      h.type = 'hidden'; h.name = b.name; h.value = b.value;
      f.appendChild(h);
    }
    b.disabled = true;
    /* Keep the width so the row does not jump as the label changes. */
    b.style.minWidth = b.offsetWidth + 'px';
    b.textContent = 'Working...';
  }, true);

  window.addEventListener('DOMContentLoaded', function () {
    var m = document.querySelector('.adm-msg');
    if (!m) return;
    /* Only when it is actually off screen -- scrolling a message that is
       already in front of somebody just moves the page under them. */
    var r = m.getBoundingClientRect();
    if (r.top < 0 || r.bottom > (window.innerHeight || 0)) {
      m.scrollIntoView({ block: 'center' });
    }
  });
}());
</script>
<div class="row"><div class="adm">
  <h3>Infiltration</h3>
  <small>
    Members reply to our posts on X in their own words. A verified reply earns a trait, and
    how promptly they replied moves them up a ten rung ladder that decides how good it is.
    Nothing here is public: not in the Skull Paper, not on a marketing page, and the posts
    themselves stay ordinary posts.
  </small>

  <?php admin_flash($ai_msgs); ?>

  <?php if (!$ai_ready): ?>
    <div class="adm-card">
      <h4>Not installed</h4>
      <p>These tables do not exist yet: <code><?php echo htmlspecialchars(implode(', ', $ai_missing)); ?></code></p>
      <form method="post"><button type="submit" name="install" value="1">Create them</button></form>
      <p class="adm-note"><small>Creates only what is missing. Safe to run twice.</small></p>
    </div>
  <?php else: ?>

  <?php /* ---- health ---------------------------------------------------- */ ?>
  <div class="adm-card">
    <h4>Health</h4>
    <p class="adm-note">
      Waiting on X:
      <b style="color:<?php echo $ai_pending > 0 ? '#e8b24a' : '#00c8a0'; ?>"><?php echo (int) $ai_pending; ?></b>
      <?php if ($ai_pending > 0): ?>
        <br><span class="warn">A submission parks when X does not answer. One or two is
        ordinary. A number that keeps climbing means the syndication endpoint has changed,
        and <a href="admin-xprobe.php">the probe</a> will say how.</span>
      <?php endif; ?>
    </p>
    <?php /*
     * THE LIST, NOT JUST THE NUMBER.
     *
     * This card used to say "Waiting on X: 2" and stop. The owner clicked
     * Infiltrate, got no answer where he was looking, clicked again, then
     * read that 2 as two copies of his own reply -- and had no way from
     * here to find out otherwise. It was not two copies: the table carries
     * UNIQUE KEY one_per_target and UNIQUE KEY one_comment, so the second
     * click upserted the first row and bumped tries. The count is global,
     * across every member.
     *
     * A number you cannot drill into turns an ordinary queue into a
     * suspected mess, so the queue is now on the page: who, which target,
     * how many tries, and the comment itself one tap away.
     */ ?>
    <?php if ($ai_waiting): ?>
    <div class="adm-tablewrap">
    <table class="adm-table ai-wait">
      <tr><th>Member</th><th>Target</th><th>Comment</th><th>Tries</th><th>Parked</th><th></th></tr>
      <?php foreach ($ai_waiting as $w): ?>
      <tr>
        <td><?php echo htmlspecialchars($w['username']); ?></td>
        <td><?php echo htmlspecialchars((string) ($w['target_label'] !== '' ? $w['target_label'] : ('#' . (int) $w['target_id']))); ?>
          <?php if ((int) $w['target_retired']): ?><br><small class="warn">target closed</small><?php endif; ?></td>
        <td><?php if ((string) $w['status_id'] !== ''): ?><a href="<?php
            echo htmlspecialchars(infil_comment_url((string) $w['x_handle'], (string) $w['status_id'])); ?>"
            target="_blank" rel="noopener">open on X</a><?php endif; ?>
          <?php if ((string) $w['why'] !== ''): ?><br><small><?php echo htmlspecialchars((string) $w['why']); ?></small><?php endif; ?></td>
        <td><?php echo (int) $w['tries']; ?></td>
        <td><small><?php echo htmlspecialchars((string) $w['created_at']); ?></small></td>
        <td class="ai-acts">
          <form method="POST" style="display:inline">
            <button type="submit" name="retry" value="<?php echo (int) $w['id']; ?>">Ask X again</button>
          </form>
          <form method="POST" style="display:inline"
                onsubmit="return confirm('Remove this submission? It has paid nothing, and the member will be able to submit for that target again.');">
            <button type="submit" name="drop" value="<?php echo (int) $w['id']; ?>" class="ai-drop">Remove</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <p class="adm-note"><small>Two rows for the same member and target cannot happen -- the
      table refuses it -- so repeated clicks raise <b>Tries</b> rather than adding a row.
      Removing one frees that member to submit for that target again. A verified
      submission cannot be removed: it is the record behind a trait already given.</small></p>
    <?php endif; ?>
    <p class="adm-note">
      Discord channel:
      <?php if ($ai_hook): ?>
        <b class="ok-dot">connected</b>
      <?php else: ?>
        <b class="bad-dot">no webhook</b> &mdash; add
        <code>getInfiltrationsWebhook()</code> to
        <code>credentials/webhooks_credentials.php</code>. Until then infiltrations are awarded
        in silence; nothing breaks.
      <?php endif; ?>
    </p>
  </div>

  <?php /* ---- add a target ------------------------------------------------ */ ?>
  <div class="adm-card">
    <h4>Add a target</h4>
    <small>Paste one of our own posts. It is checked before it is saved: it has to exist,
      be ours, and not itself be a reply &mdash; a target that is secretly a reply would make
      every infiltration of it a nested reply, and every one of them would be refused.</small>
    <form method="post" class="adm-form">
      <label class="adm-wide">Post link
        <input type="text" name="url" class="adm-wide" required autocomplete="off"
               placeholder="https://x.com/skulliance/status/...">
      </label>
      <label class="adm-wide">Label <small style="text-transform:none">(what you will recognise it by)</small>
        <input type="text" name="label" class="adm-wide" autocomplete="off" placeholder="Portal announcement">
      </label>
      <div class="adm-grid">
        <label>First window (minutes)
          <input type="number" name="early" value="<?php echo (int) INFIL_EARLY_MINS; ?>" min="1">
          <small>Worth +2. One hour is where a reply actually buys reach.</small>
        </label>
        <label>Main window (minutes)
          <input type="number" name="main" value="<?php echo (int) INFIL_MAIN_MINS; ?>" min="1">
          <small>Worth +1. A day is long enough that anyone who checks in daily qualifies.</small>
        </label>
      </div>
      <button type="submit" name="add" value="1">Add target</button>
    </form>
  </div>

  <?php /* ---- targets ----------------------------------------------------- */ ?>
  <h4>Targets</h4>
  <?php if (!$ai_targets): ?>
    <p class="adm-note">None yet.</p>
  <?php endif; ?>
  <?php foreach ($ai_targets as $t):
    $posted = strtotime($t['posted_at']);
    $heat   = infil_heat($posted);
    $url    = 'https://x.com/skulliance/status/' . $t['status_id'];
  ?>
  <div class="adm-card">
    <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:baseline;justify-content:space-between">
      <div>
        <b><?php echo htmlspecialchars($t['label'] !== '' ? $t['label'] : 'Target ' . $t['id']); ?></b>
        <?php if ((int) $t['retired']): ?><span class="bad-dot"> &middot; retired</span><?php endif; ?>
        <br><small><?php echo htmlspecialchars($t['posted_at']); ?>
          &middot; <a href="<?php echo htmlspecialchars($url); ?>" target="_blank" rel="noopener">open on X</a></small>
      </div>
      <div style="text-align:right">
        <b><?php echo (int) $t['verified']; ?></b> infiltrated
        <?php if ((int) $t['submissions'] > (int) $t['verified']): ?>
          <br><small class="warn"><?php echo (int) $t['submissions'] - (int) $t['verified']; ?> not verified</small>
        <?php endif; ?>
        <br><small>reach left <span class="adm-heat"><i style="width:<?php
          echo (int) round($heat * 100); ?>%"></i></span></small>
      </div>
    </div>
    <form method="post" class="adm-pick" style="margin-top:12px">
      <input type="hidden" name="target" value="<?php echo (int) $t['id']; ?>">
      <label style="flex-direction:row;align-items:center;gap:6px">first
        <input type="number" name="early" value="<?php echo (int) $t['early_mins']; ?>" min="1" style="width:84px"></label>
      <label style="flex-direction:row;align-items:center;gap:6px">main
        <input type="number" name="main" value="<?php echo (int) $t['main_mins']; ?>" min="1" style="width:84px"></label>
      <button type="submit" name="windows" value="1">Save windows</button>
    </form>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px">
      <form method="post">
        <input type="hidden" name="target" value="<?php echo (int) $t['id']; ?>">
        <input type="hidden" name="retire" value="<?php echo (int) $t['retired'] ? 0 : 1; ?>">
        <button type="submit" name="retire" value="1" style="background:transparent;border:1px solid rgba(0,200,160,.2);color:#5a7888;font-weight:normal">
          <?php echo (int) $t['retired'] ? 'Reopen' : 'Retire'; ?>
        </button>
      </form>
      <form method="post">
        <input type="hidden" name="target" value="<?php echo (int) $t['id']; ?>">
        <?php /* Posts the same embed the add would have. Sends every time it
                 is pressed -- there is no "already announced" flag, because
                 the reason to press it twice is that the first one did not
                 land. */ ?>
        <button type="submit" name="announce" value="1" style="background:transparent;border:1px solid rgba(110,74,168,.5);color:#b9aed6;font-weight:normal">
          Announce to Discord
        </button>
      </form>
    </div>
  </div>
  <?php endforeach; ?>

  <?php /* ---- what came in ------------------------------------------------ */ ?>
  <h4>Recent submissions</h4>
  <small>The channel is where you read these as they land, and where you react to the ones
    you have answered. This is the record.</small>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Member</th><th>@</th><th>Said</th><th>Won</th><th>When</th><th>State</th></tr>
    <?php foreach ($ai_recent as $s): ?>
    <tr>
      <td><?php echo htmlspecialchars($s['username']); ?></td>
      <td><?php if ($s['x_handle'] !== ''): ?><a href="<?php
          echo htmlspecialchars(infil_comment_url($s['x_handle'], $s['status_id'])); ?>"
          target="_blank" rel="noopener">@<?php echo htmlspecialchars($s['x_handle']); ?></a><?php endif; ?></td>
      <td class="adm-quote"><?php echo htmlspecialchars((string) $s['own_text']); ?></td>
      <td><?php echo htmlspecialchars((string) $s['trait_name']); ?>
        <?php if ($s['trait_tier'] !== ''): ?><small>(<?php echo htmlspecialchars($s['trait_tier']); ?>)</small><?php endif; ?></td>
      <td><small><?php echo htmlspecialchars((string) $s['speed']); ?></small></td>
      <td><?php
        if ($s['state'] === 'verified')      echo '<span class="ok-dot">verified</span>';
        else if ($s['state'] === 'pending')  echo '<span class="warn">waiting on X</span>';
        else                                 echo '<span class="bad-dot">refused</span>';
        if ((string) $s['why'] !== '') echo '<br><small>' . htmlspecialchars($s['why']) . '</small>';
      ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>

  <?php endif; ?>
</div></div>
</html>
