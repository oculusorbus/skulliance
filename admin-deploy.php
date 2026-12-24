<?php
/**
 * admin-deploy.php -- pull the latest code onto the live server.
 *
 * REQUESTED: "Is there any way I can do git pull requests from within
 * admin? Logging into the hosting cPanel is a multistep process and then
 * the git version control page expires all the time."
 *
 * ONE BUTTON, ONE COMMAND, AND NOTHING FROM THE REQUEST REACHES IT. Every
 * argument git is given is a word written in lib/deploy-lib.php. There is
 * no field to type a branch, a remote or a ref into, because the moment
 * there is one this stops being a deploy button and becomes a shell.
 *
 * FAST-FORWARD ONLY. A fast-forward either applies cleanly or refuses. It
 * cannot merge, cannot conflict, and cannot leave the live site on a
 * commit that exists nowhere else -- so the worst outcome of pressing this
 * is that nothing happens and the page says why. Nothing here resets,
 * checks out, cleans or forces, and a working tree with edited tracked
 * files stops the pull rather than having those edits thrown away.
 *
 * IT MIGHT NOT BE POSSIBLE AT ALL, AND THAT IS AN ANSWER. Shared hosting
 * routinely disables PHP's process functions, and the web SAPI's
 * disable_functions is not the CLI's -- so the page reads what THIS
 * server allows rather than assuming, and says so in one sentence when
 * the answer is no.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/lib/deploy-lib.php';

$dp_root = dep_root();
$dp_msg  = '';
$dp_out  = '';
$dp_ok   = null;

/*
 * POST ONLY. A deploy that happens because somebody opened a URL is a
 * deploy that happens when a link is prefetched, a bookmark is restored or
 * a crawler finds it.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pull'])) {
	/* THE SAME ROUTINE THE WEBHOOK RUNS. Two code paths that both "pull"
	   drift the first time either is touched, and the one nobody watches
	   is the one that drifts. dep_deploy() holds the decision, the lock
	   and the two git calls. */
	$r = dep_deploy($dp_root);
	$dp_ok  = $r['ok'];
	$dp_msg = $r['msg'];
	$dp_out = $r['out'];
	dep_log(($r['ok'] ? 'button: ' : 'button FAILED: ') . $r['msg']);
}

/* Setting up, or rotating, the webhook secret. Shown once and not stored
   anywhere this page can read back -- the file is the only copy, and
   GitHub holds the other. */
$dp_new_secret = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mksecret'])) {
	$cand = dep_secret_make();
	$err  = dep_secret_write($cand);
	if ($err === '') {
		$dp_new_secret = $cand;
		$dp_ok  = true;
		$dp_msg = 'Secret written. Paste it into the GitHub webhook below -- this is the '
		        . 'only time it is shown.';
	} else {
		$dp_ok = false;
		$dp_msg = $err;
	}
}

$dp = dep_status($dp_root);

include 'header.php';
admin_chrome('deploy');
?>
<?php include 'admin-css.php'; ?>
<style>
.dp-grid{display:grid;grid-template-columns:auto 1fr;gap:6px 18px;margin:0 0 16px;font-size:13px}
.dp-grid dt{color:var(--adm-dim,#7a9eb0)}
.dp-grid dd{margin:0}
.dp-out{background:#07111d;border:1px solid #1b3346;border-radius:3px;padding:10px 12px;
  font:12px/1.5 ui-monospace,Menlo,monospace;white-space:pre-wrap;word-break:break-word;
  overflow-x:auto;margin:10px 0 0;color:#cfe}
.dp-no{border-left:3px solid #d0463a;padding-left:12px}
.dp-yes{border-left:3px solid #00c8a0;padding-left:12px}
</style>

<h1>Deploy</h1>
<p class="adm-sub">Pull the latest commit from GitHub onto this server, without cPanel.</p>

<?php if ($dp_msg !== ''): ?>
  <div class="adm-msg <?php echo $dp_ok ? 'ok' : 'warn'; ?>">
    <b><?php echo htmlspecialchars($dp_msg); ?></b>
  </div>
  <?php if ($dp_out !== ''): ?>
    <div class="dp-out"><?php echo htmlspecialchars($dp_out); ?></div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($dp['runner'] === ''): ?>
  <?php /* THE ONE ANSWER THIS PAGE CANNOT WORK AROUND. Said plainly, with
           the thing to check, rather than a button that does nothing. */ ?>
  <div class="dp-no">
    <p><b>This server does not let PHP run commands.</b> <code>proc_open</code>,
       <code>exec</code> and <code>shell_exec</code> are all unavailable to the web
       PHP, so nothing on this page can work. They are listed in
       <code>disable_functions</code>; cPanel's <b>MultiPHP INI Editor</b> is where
       that is set, and the setting is per PHP version.</p>
    <p class="adm-sub">Until then, cPanel's Git&nbsp;Version&nbsp;Control is still the way.</p>
  </div>
<?php elseif ($dp_root === ''): ?>
  <div class="dp-no">
    <p><b>This is not a git working tree.</b> Nothing at or above
       <code><?php echo htmlspecialchars(dirname(__DIR__ . '/x')); ?></code> has a
       <code>.git</code> in it, so the files here were put there some other way and
       there is nothing to pull.</p>
  </div>
<?php elseif (!$dp['ok']): ?>
  <div class="dp-no">
    <p><b>git could not read this checkout.</b></p>
    <div class="dp-out"><?php echo htmlspecialchars($dp['error']); ?></div>
    <?php /* The one failure with a known one-line fix, and it is common
             the first time a web user touches a tree it does not own. */ ?>
    <?php if (stripos($dp['error'], 'dubious ownership') !== false): ?>
      <p>git is refusing because the checkout belongs to a different user than the one
         PHP runs as. Over SSH, once:</p>
      <div class="dp-out">git config --global --add safe.directory <?php
        echo htmlspecialchars($dp_root); ?></div>
    <?php endif; ?>
  </div>
<?php else: ?>
  <dl class="dp-grid">
    <dt>Checkout</dt><dd><code><?php echo htmlspecialchars($dp['root']); ?></code></dd>
    <dt>Branch</dt><dd><b><?php echo htmlspecialchars($dp['branch']); ?></b></dd>
    <dt>Running</dt><dd><?php echo htmlspecialchars($dp['head']); ?>
      &mdash; <?php echo htmlspecialchars($dp['subject']); ?>
      <span class="adm-sub">(<?php echo htmlspecialchars($dp['when']); ?>)</span></dd>
    <dt>Can run</dt><dd><code><?php echo htmlspecialchars($dp['runner']); ?></code></dd>
  </dl>

  <?php $blocking = dep_blocking($dp['dirty']); ?>
  <?php if ($blocking): ?>
    <div class="dp-no">
      <p><b>Tracked files have been edited on this server.</b> The pull is held until
         those are dealt with &mdash; this page will not discard them.</p>
      <div class="dp-out"><?php echo htmlspecialchars(implode("\n", $blocking)); ?></div>
    </div>
  <?php elseif ($dp['dirty']): ?>
    <?php /* Untracked only. Worth seeing on a deploy screen, not worth
             blocking on: a fast-forward cannot overwrite one unless the
             incoming commit adds that same path, and git refuses that
             itself. */ ?>
    <details class="adm-note"><summary>Untracked files on the server
      (<?php echo count($dp['dirty']); ?>)</summary>
      <div class="dp-out"><?php echo htmlspecialchars(implode("\n", $dp['dirty'])); ?></div>
    </details>
  <?php endif; ?>

  <form method="post" style="margin:16px 0 0">
    <button type="submit" name="pull" value="1" class="button"
      <?php echo $blocking ? 'disabled' : ''; ?>>Pull latest</button>
    <span class="adm-sub" style="margin-left:10px">Fast-forward only. Nothing is reset,
      checked out or forced.</span>
  </form>

  <?php /* ---- deploying without pressing the button ------------------- */ ?>
  <h2 style="margin:26px 0 6px">Deploy on push</h2>
  <p class="adm-sub" style="margin:0 0 12px">GitHub tells this server when something is
     pushed, and it pulls itself. <b>No deploy password exists anywhere</b> &mdash; the
     secret below is known only to GitHub and this server, it is never sent over the wire
     (what travels is a signature of the message), and nothing without it can make this
     endpoint do anything at all.</p>

  <?php $dp_secret_set = (dep_hook_secret() !== ''); ?>

  <?php if ($dp_new_secret !== ''): ?>
    <div class="dp-yes">
      <p><b>Copy this now.</b> It is written on the server and shown here once; the only
         other place it needs to go is the GitHub webhook.</p>
      <div class="dp-out"><?php echo htmlspecialchars($dp_new_secret); ?></div>
    </div>
  <?php endif; ?>

  <dl class="dp-grid">
    <dt>Payload URL</dt>
    <dd><code>https://<?php echo htmlspecialchars($_SERVER['HTTP_HOST'] ?? 'www.skulliance.io');
        echo htmlspecialchars(rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/staking/x'), '/')); ?>/deploy-hook.php</code></dd>
    <dt>Content type</dt><dd><code>application/json</code></dd>
    <dt>Events</dt><dd>Just the push event</dd>
    <dt>Secret</dt>
    <dd><?php echo $dp_secret_set
          ? '<b style="color:#00c8a0">set on this server</b>'
          : '<b style="color:#d0463a">not set &mdash; the endpoint refuses everything</b>'; ?></dd>
  </dl>

  <form method="post" style="margin:0 0 14px">
    <button type="submit" name="mksecret" value="1" class="button"><?php
      echo $dp_secret_set ? 'Generate a new secret' : 'Generate the secret'; ?></button>
    <span class="adm-sub" style="margin-left:10px"><?php echo $dp_secret_set
      ? 'Replaces the current one. The GitHub webhook has to be updated to match, or '
      . 'deliveries start failing.'
      : 'Writes credentials/deploy_credentials.php for you, so there is no file to make by hand.'; ?></span>
  </form>

  <?php /* THE LAST DELIVERY, so a hook that is wired wrong is visible here
           rather than only in GitHub's delivery log. Refusals are recorded
           too -- a signature that never verifies looks exactly like silence
           otherwise. */ ?>
  <?php $dp_last = dep_log_read(); ?>
  <?php if ($dp_last !== ''): ?>
    <p class="adm-sub" style="margin:0 0 4px">Last deploy activity on this server</p>
    <div class="dp-out"><?php echo htmlspecialchars($dp_last); ?></div>
  <?php endif; ?>

  <details class="adm-note" style="margin-top:14px">
    <summary>Turning it off, and what it can and cannot do</summary>
    <p><b>To pause auto-deploy:</b> untick <b>Active</b> on the webhook in GitHub, or press
       Generate a new secret and do not update GitHub &mdash; deliveries then fail the
       signature check and nothing happens.</p>
    <p><b>A third party cannot use this endpoint.</b> Without the secret they cannot produce
       a signature that verifies, and every refusal happens before git is touched. Nothing
       from the message reaches a command line: it is read for one thing, the branch name,
       and that is compared against the branch this server is on rather than passed to git.
       The pull is the same fast-forward the button runs, so the worst a replayed message
       can do is fast-forward to a commit that is already checked out.</p>
    <p><b>It still refuses what the button refuses.</b> Edited tracked files hold the deploy;
       a push that cannot fast-forward is reported rather than merged.</p>
  </details>
<?php endif; ?>

</div></div>
<?php $conn->close(); ?>
</html>
