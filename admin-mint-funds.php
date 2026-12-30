<?php
/*
 * admin-mint-funds.php -- what has come in, and what has gone out to the artist.
 *
 * THE POINT OF THE ARTIST FUND IS THAT IT IS NOT HIS YET. Mint revenue
 * accrues in a Skulliance wallet and is paid to him in chunks against
 * delivered traits -- money already sent cannot buy anything, so holding it
 * is the whole lever. He has the address and can watch it fill, which makes
 * the arrangement visible rather than a matter of trusting a figure somebody
 * else is tracking.
 *
 * THREE NUMBERS THAT DIVERGE, and this page exists because they do. The
 * price is set in DOLLARS, collected in ADA, and held. So "what came in" is
 * a dollar figure fixed at the moment of each mint, "what we hold" is an ADA
 * balance, and "what it is worth" is today's rate. Only the first of those
 * is what the artist was owed; only the second is what exists; and the gap
 * between the second and third is the position the treasury is taking
 * deliberately.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';
require_once __DIR__ . '/lib/adaprice-lib.php';
admin_require();

dhcmint_payouts_install($conn);

$mf_net = isset($_GET['net']) && $_GET['net'] === 'preprod' ? 'preprod' : 'mainnet';
$mf_msg = ''; $mf_ok = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['payout'])) {
	$ada  = (float) ($_POST['ada'] ?? 0);
	$note = trim((string) ($_POST['note'] ?? ''));
	$tx   = trim((string) ($_POST['tx'] ?? ''));
	if ($ada <= 0) {
		$mf_msg = 'How much did you send?';
	} else if ($note === '') {
		/* A payout with no note is a payment nobody can account for later -
		   the whole arrangement is "paid against delivery", so what it was
		   for is the only field that matters six months from now. */
		$mf_msg = 'Say what the payment was for - that is the part worth having later.';
	} else {
		$mf_ok  = dhcmint_record_payout($conn, $mf_net, $ada, $note, $tx,
		                                (int) ($_SESSION['userData']['user_id'] ?? 0));
		$mf_msg = $mf_ok ? 'Recorded.' : 'Could not record that.';
	}
}

$mf_acc  = dhcmint_accrual($conn, $mf_net);
$mf_outs = dhcmint_payouts($conn, $mf_net);
$mf_rate = adaprice_usd();

include 'header.php';
admin_chrome('mintfunds');
?>
<?php include 'admin-css.php'; ?>

<h1 class="adm-h1">MINT FUNDS &mdash; <?php echo strtoupper($mf_net); ?></h1>
<p class="adm-note">
  <a href="?net=mainnet">mainnet</a> &middot; <a href="?net=preprod">preprod</a>
  &middot; ADA is
  <?php echo !empty($mf_rate['ok']) ? '$' . number_format($mf_rate['usd'], 4)
                                    : '<b class="warn">unpriced right now</b>'; ?>
</p>

<?php if ($mf_msg !== ''): ?>
  <div class="adm-card"><p class="adm-note"><b class="<?php echo $mf_ok ? 'ok-dot' : 'warn'; ?>">
    <?php echo htmlspecialchars($mf_msg); ?></b></p></div>
<?php endif; ?>

<div class="adm-card">
  <h4>Collected from <?php echo (int) $mf_acc['mints']; ?> mint<?php echo $mf_acc['mints'] === 1 ? '' : 's'; ?></h4>
  <table class="adm-table">
    <tr><th></th><th>ADA in</th><th>Worth when minted</th><th>Worth now</th></tr>
    <?php foreach (array('artist' => 'Artist fund', 'treasury' => 'Treasury') as $k => $label): ?>
      <tr>
        <td><b><?php echo $label; ?></b></td>
        <td><?php echo number_format($mf_acc[$k]['ada'], 2); ?> &#8371;</td>
        <td>$<?php echo number_format($mf_acc[$k]['usd_then'], 2); ?></td>
        <td><?php echo !empty($mf_rate['ok'])
              ? '$' . number_format($mf_acc[$k]['ada'] * $mf_rate['usd'], 2)
              : '&mdash;'; ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <p class="adm-note">
    <b>"Worth when minted" is what he was owed.</b> Each mint fixed a dollar price at the
    rate of that moment; the ADA since then has done whatever ADA does. Paying against the
    dollar column keeps faith with what was charged, and the gap to the right of it is the
    position the treasury is holding on purpose.
  </p>
</div>

<div class="adm-card">
  <h4>Paid to the artist</h4>
  <?php
    $paidAda = 0; $paidUsd = 0;
    foreach ($mf_outs as $o) { $paidAda += (float) $o['ada']; $paidUsd += (float) $o['usd_then']; }
    $owedUsd = $mf_acc['artist']['usd_then'] - $paidUsd;
  ?>
  <p class="adm-note">
    <?php printf('%s &#8371; paid across %d payment%s, worth $%s when sent.',
      number_format($paidAda, 2), count($mf_outs), count($mf_outs) === 1 ? '' : 's',
      number_format($paidUsd, 2)); ?>
    <br><b class="<?php echo $owedUsd > 0 ? 'warn' : 'ok-dot'; ?>">
      <?php printf('$%s accrued and not yet paid.', number_format(max(0, $owedUsd), 2)); ?></b>
  </p>
  <?php if ($mf_outs): ?>
    <table class="adm-table">
      <tr><th>When</th><th>ADA</th><th>Worth then</th><th>What for</th></tr>
      <?php foreach ($mf_outs as $o): ?>
        <tr>
          <td><small><?php echo htmlspecialchars(substr((string) $o['created_at'], 0, 10)); ?></small></td>
          <td><?php echo number_format((float) $o['ada'], 2); ?></td>
          <td>$<?php echo number_format((float) $o['usd_then'], 2); ?></td>
          <td><?php echo htmlspecialchars((string) $o['note']); ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h4 style="margin-top:18px">Record a payment</h4>
  <p class="adm-note">Recorded after you send it, not instead of sending it. The rate is
  taken now, so the dollar value is what it was worth when it left.</p>
  <form method="post">
    <label>ADA sent<input class="adm-input" type="number" step="0.01" name="ada"
                          autocomplete="off" style="max-width:12rem"></label>
    <label>What for<input class="adm-input" type="text" name="note" autocomplete="off"
                          placeholder="e.g. 8 new headgear traits, delivered 12 Jan"></label>
    <label>Transaction hash, if you have it<input class="adm-input" type="text" name="tx"
                          autocomplete="off"></label>
    <button class="adm-btn" type="submit" name="payout" value="1">Record it</button>
  </form>
</div>

<div class="adm-card">
  <h4>Where the money goes</h4>
  <?php foreach (array('artist' => 'Artist fund', 'treasury' => 'Treasury') as $k => $label):
        $addr = dhcmint_payee($conn, $mf_net, $k); ?>
    <p class="adm-note"><b><?php echo $label; ?></b>:
      <?php if ($addr === ''): ?>
        <b class="warn">not set &mdash; this share is not collected at all</b>
      <?php else: ?>
        <code style="word-break:break-all"><?php echo htmlspecialchars($addr); ?></code>
      <?php endif; ?></p>
  <?php endforeach; ?>
  <p class="adm-note">
    Price: <b><?php $pu = dhcmint_price_usd($conn, $mf_net);
      echo $pu > 0 ? '$' . number_format($pu, 2) : 'not set, so minting is free'; ?></b>,
    artist share <b><?php echo dhcmint_artist_share($conn, $mf_net); ?>%</b>.
    Set these on <a href="admin-mint.php">the Mint page</a>.
    <br><small>An unset address does not redirect its share to the other wallet &mdash; it is
    simply not collected, because money arriving somewhere nobody chose is worse than money
    not arriving.</small>
  </p>
</div>
</html>
