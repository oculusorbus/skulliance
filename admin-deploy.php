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
	$pre = dep_status($dp_root);
	$blocking = dep_blocking($pre['dirty']);
	/* THE DECISION IS dep_plan(), not an if-chain in this template: whether
	   a dirty tree stops the pull is the safety behaviour, and it is driven
	   in the harness rather than reviewed here. */
	$plan = dep_plan($pre, $blocking);
	if ($plan === 'no-tree') {
		$dp_ok = false; $dp_msg = $pre['error'] !== '' ? $pre['error'] : 'Could not read the checkout.';
	} elseif ($plan === 'blocked') {
		/* REFUSED, NOT FORCED. Something on the server has been edited in
		   place; a pull is not the thing that should decide its fate. */
		$dp_ok = false;
		$dp_msg = 'Tracked files have been edited on the server, so nothing was pulled. '
		        . 'Sort those out first -- this page will not discard them.';
		$dp_out = implode("\n", $blocking);
	} else {
		/* Fetch and fast-forward, as two steps, so a network failure reads
		   differently from a history that cannot fast-forward. */
		$f = dep_git($dp_root, array('fetch', '--prune', 'origin'));
		if (!$f['ok']) {
			$dp_ok = false;
			$dp_msg = 'Could not reach the remote.';
			$dp_out = $f['out'];
		} else {
			$p = dep_git($dp_root, array('pull', '--ff-only', '--no-rebase', 'origin', $pre['branch']));
			$dp_ok  = $p['ok'];
			$dp_out = $p['out'];
			$dp_msg = $p['ok']
				? 'Pulled.'
				: 'The pull was refused. A fast-forward was not possible, which means the '
				. 'server is on a commit that is not in the remote history.';
		}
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
<?php endif; ?>

</div></div>
<?php $conn->close(); ?>
</html>
