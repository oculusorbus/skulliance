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
<style>
/* The two numbers the poll exists to produce, and a bar inside the count
   cell so the shape of the answers reads without arithmetic. */
.dp-heads{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 14px}
.dp-heads>div{flex:1 1 220px;padding:12px 14px;background:#07111d;
  border:1px solid rgba(0,200,160,.18)}
.dp-heads>div.key{border-color:rgba(0,200,160,.45)}
.dp-heads span{display:block;font-size:.66rem;letter-spacing:.12em;
  text-transform:uppercase;color:#7e97aa}
.dp-heads b{display:block;margin:4px 0 2px;font-size:1.7rem;line-height:1;
  color:#00c8a0;font-variant-numeric:tabular-nums}
.dp-heads i{font-style:normal;font-size:.76rem;color:#7e97aa}
.adm-table td{font-variant-numeric:tabular-nums}
.dp-bar{display:block;height:3px;margin-top:4px;background:#00c8a0;opacity:.5;
  min-width:1px}
</style>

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
    <?php
    /*
     * THE SLIDER HAS NO OPTIONS, AND THIS TABLE WAS STILL ASKING FOR THEM.
     *
     * It was written for the earlier poll, which offered four preset rungs;
     * dhcpoll_current() stopped returning 'options' when the question became
     * a slider, and the page printed two PHP warnings in place of the result
     * on every load. Nothing read the warnings as a missing feature, which is
     * the worst kind of broken: the number this poll exists to produce -- the
     * median -- was never on the page at all.
     *
     * A slider's answers are a DISTRIBUTION, so they are bucketed. Fixed
     * buckets rather than one row per distinct figure, because three answers
     * and three hundred have to read the same way.
     */
    $dp_buckets = array(
        array(0,   0,   '$0'),       array(1,   5,   '$1 - $5'),
        array(6,   10,  '$6 - $10'), array(11,  15,  '$11 - $15'),
        array(16,  20,  '$16 - $20'),array(21,  30,  '$21 - $30'),
        array(31,  50,  '$31 - $50'),array(51,  75,  '$51 - $75'),
        array(76,  99,  '$76 - $99'),array(100, PHP_INT_MAX, '$100+'),
    );
    $dp_rows = array();
    foreach ($dp_buckets as $b) $dp_rows[$b[2]] = array('all' => 0, 'holders' => 0, 'none' => 0);
    foreach ($dp_res['by'] as $choice => $c) {
        if (!preg_match('/^[0-9]+$/', (string) $choice)) continue;   /* 'no' is not a price */
        $v = (int) $choice;
        foreach ($dp_buckets as $b) {
            if ($v < $b[0] || $v > $b[1]) continue;
            $dp_rows[$b[2]]['all']     += (int) $c['all'];
            $dp_rows[$b[2]]['holders'] += (int) $c['holders'];
            $dp_rows[$b[2]]['none']    += (int) $c['none'];
            break;
        }
    }
    $dp_priced = (int) ($dp_res['priced'] ?? 0);
    $dp_peak   = 0;
    foreach ($dp_rows as $r) if ($r['all'] > $dp_peak) $dp_peak = $r['all'];
    ?>

    <?php
    /*
     * THE MEDIAN IS THE ANSWER. It goes above the table, because the table is
     * how you check it rather than how you read it -- and the holders' median
     * is the one that decides a price, since the rest are opinions about
     * somebody else's purchase.
     */
    ?>
    <div class="dp-heads">
      <div>
        <span>Median, everyone</span>
        <b><?php echo $dp_res['median'] === null ? '-' : '$' . (int) $dp_res['median']; ?></b>
        <i><?php echo $dp_priced; ?> priced answer<?php echo $dp_priced === 1 ? '' : 's'; ?></i>
      </div>
      <div class="key">
        <span>Median, Fighter holders</span>
        <b><?php echo $dp_res['median_holders'] === null ? '-' : '$' . (int) $dp_res['median_holders']; ?></b>
        <i><?php echo (int) $dp_res['holders']; ?> of them hold at least one</i>
      </div>
    </div>

    <div class="adm-tablewrap">
    <table class="adm-table">
      <tr><th>Price</th><th>All</th><th>Hold Fighters</th><th>Hold none</th><th>Share</th></tr>
      <?php foreach ($dp_rows as $label => $b):
        if (!$b['all']) continue;                      /* empty buckets are noise */
        $pct = $dp_priced ? round($b['all'] / $dp_priced * 100) : 0;
      ?>
        <tr>
          <td><?php echo htmlspecialchars($label); ?></td>
          <td><?php echo (int) $b['all']; ?>
              <?php /* A bar in the cell, so the shape of the answers is
                       readable without doing arithmetic down the column. */ ?>
              <i class="dp-bar" style="width:<?php
                echo $dp_peak ? round($b['all'] / $dp_peak * 100) : 0; ?>%"></i></td>
          <td><b><?php echo (int) $b['holders']; ?></b></td>
          <td><?php echo (int) $b['none']; ?></td>
          <td><?php echo $pct; ?>%</td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$dp_priced): ?>
        <tr><td colspan="5">Nobody has given a price yet.</td></tr>
      <?php endif; ?>
    </table>
    </div>
    <?php
    /*
     * THE REFUSERS ARE READ SEPARATELY, because "I would not mint" is not a
     * price. Treating it as the cheapest option drags the average down and
     * says lower the price, when what it actually says is that the price is
     * not the lever for those people.
     */
    $no     = (int) ($dp_res['refused'] ?? 0);
    $priced = $dp_priced;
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
