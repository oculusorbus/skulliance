<?php
/*
 * admin-dhc-poll.php -- what the players said, and the switch that asks them.
 *
 * THE SPLIT IS THE POINT. A single percentage mixes people who would be
 * buying with people answering about somebody else's purchase. The column
 * that decides the mint price is "holders" -- how many Fighters the voter had
 * at the moment they answered, recorded then because the roster moves.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/lib/dhcpoll-lib.php';
admin_require();

$dp_msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act'])) {
	if ($_POST['act'] === 'open' || $_POST['act'] === 'close') {
		dhcpoll_set_open($conn, $_POST['act'] === 'open');
		$dp_msg = $_POST['act'] === 'open'
			? 'The poll is live on every DHC page.'
			: 'The poll is closed. Nothing is shown and no more answers are taken.';
	}
}

$dp_poll = dhcpoll_current();
$dp_open = dhcpoll_is_open($conn);
$dp_res  = dhcpoll_results($conn, $dp_poll['slug']);

include 'header.php';
admin_chrome('dhcpoll');
?>
<?php include 'admin-css.php'; ?>

<h1 class="adm-h1">MINT PRICE POLL</h1>
<p class="adm-note">
  Shown under the strip on every DHC page, to signed-in players only, once.
  Answering or closing it puts it away; an answer can be changed.
  &middot; <a href="admin-mint.php">the mint</a>
</p>

<?php if ($dp_msg !== ''): ?>
  <div class="adm-card"><p class="adm-note"><b class="ok-dot"><?php echo htmlspecialchars($dp_msg); ?></b></p></div>
<?php endif; ?>

<div class="adm-card">
  <h4>The switch</h4>
  <p class="adm-note">
    Currently <b class="<?php echo $dp_open ? 'ok-dot' : 'warn'; ?>">
      <?php echo $dp_open ? 'OPEN' : 'CLOSED'; ?></b>.
    <?php if (!$dp_open): ?>Nothing is drawn and no answers are taken.<?php endif; ?>
  </p>
  <form method="post" style="margin:0">
    <button class="adm-btn" type="submit" name="act"
            value="<?php echo $dp_open ? 'close' : 'open'; ?>">
      <?php echo $dp_open ? 'Close the poll' : 'Open the poll'; ?></button>
  </form>
</div>

<div class="adm-card">
  <h4>What the players see</h4>
  <p class="adm-note">
    The real panel, rendered exactly as it appears under the strip on every DHC page &mdash;
    not a mock-up, so what you approve is what ships. The slider works and the discounts are
    <b>yours</b>, so this is also how you check the detection: tier, Diamond Skulls and the
    original DHC2 collection. <b>Nothing you press here is recorded.</b>
  </p>
  <?php
  require_once __DIR__ . '/dhc-poll.php';
  dhc_poll_panel($conn, (int) ($_SESSION['userData']['user_id'] ?? 0), true);
  ?>
</div>

<div class="adm-card">
  <h4>&ldquo;<?php echo htmlspecialchars($dp_poll['title']); ?>&rdquo;
      &mdash; <?php echo (int) $dp_res['total']; ?> answered</h4>
  <?php if (!$dp_res['total']): ?>
    <p class="adm-note">Nobody has answered yet.</p>
  <?php else: ?>
    <p class="adm-note">
      <b><?php echo (int) $dp_res['holders']; ?></b> of them hold at least one Fighter.
      That column is the one that decides the price &mdash; the rest are opinions about
      somebody else&rsquo;s purchase.
    </p>
    <div class="adm-tablewrap">
    <table class="adm-table">
      <tr><th>Answer</th><th>All</th><th>Hold Fighters</th><th>Hold none</th><th>Share</th></tr>
      <?php foreach ($dp_poll['options'] as $o):
        $b = $dp_res['by'][$o['id']] ?? array('all' => 0, 'holders' => 0, 'none' => 0);
        $pct = $dp_res['total'] ? round($b['all'] / $dp_res['total'] * 100) : 0;
      ?>
        <tr>
          <td><?php echo htmlspecialchars($o['label']); ?>
              <small><?php echo htmlspecialchars($o['sub']); ?></small></td>
          <td><?php echo (int) $b['all']; ?></td>
          <td><b><?php echo (int) $b['holders']; ?></b></td>
          <td><?php echo (int) $b['none']; ?></td>
          <td><?php echo $pct; ?>%</td>
        </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <?php
    /*
     * THE REFUSERS ARE READ SEPARATELY, because "I would not mint" is not a
     * price. Treating it as the cheapest option drags the average down and
     * says lower the price, when what it actually says is that the price is
     * not the lever for those people.
     */
    $no = $dp_res['by']['no']['all'] ?? 0;
    $priced = $dp_res['total'] - $no;
    ?>
    <p class="adm-note">
      <b><?php echo (int) $no; ?></b> would not mint at any price, so
      <b><?php echo (int) $priced; ?></b> answers are actually about the price.
      Read those two apart: the first number is not a cheap vote, it is people
      telling you price is not what is stopping them.
    </p>
  <?php endif; ?>
</div>
</html>
