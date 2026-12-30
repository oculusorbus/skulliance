<?php
/*
 * admin-anvil-probe.php -- what does Anvil actually say.
 *
 * The readiness page reports "HTTP 403" from policy.generate and that
 * is as far as guessing gets: the client shape was read straight out of
 * @ada-anvil/sdk-server, so the transport matches theirs. 403 is auth or
 * routing, and the only way to tell which is to try the variants
 * against the real key -- which lives on this server and nowhere else.
 *
 * IT NEVER PRINTS THE KEY. Only which variant was tried, the status,
 * and the first part of the body. credentials-harness.php sweeps this
 * file for exactly that reason.
 *
 * READ ONLY. policy.generate is a mutation by tRPC's reckoning but
 * creates nothing -- it is a hash function with an API in front of it.
 * Nothing here can spend, mint or change anything.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/lib/anvil-lib.php';
admin_require();

include 'header.php';
admin_chrome('mint');
?>
<?php include 'admin-css.php'; ?>

<h1 class="adm-h1">ANVIL PROBE</h1>
<p class="adm-note">Tries the same call several ways against the real key. Nothing here
creates anything, and the key is never printed.</p>

<?php
$script = array('type' => 'all', 'scripts' => array(
	array('type' => 'sig', 'keyHash' => str_repeat('0', 56))));

$hosts = array(
	'https://prod.api.ada-anvil.app',
	'https://preprod.api.ada-anvil.app',
	'https://api.ada-anvil.app',
);
$paths = array('/policy.generate', '/v2/services/policy.generate', '/trpc/policy.generate');

$rows = array();
foreach (anvil_networks() as $net) {
	$key = anvil_key($net);
	if ($key === '') { $rows[] = array($net, '-', '-', 'no key configured', ''); continue; }
	foreach ($hosts as $h) {
		foreach ($paths as $p) {
			$ch = curl_init($h . $p);
			curl_setopt_array($ch, array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => json_encode(array('policyScript' => $script)),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 20,
				CURLOPT_CONNECTTIMEOUT => 8,
				CURLOPT_HTTPHEADER     => array('x-api-key: ' . $key,
				                                'Content-Type: application/json',
				                                'Accept: application/json'),
			));
			$body = curl_exec($ch);
			$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$err  = curl_error($ch);
			curl_close($ch);
			$rows[] = array($net, $h, $p, $code ?: ('curl: ' . $err),
			                mb_substr((string) $body, 0, 220));
		}
	}
}
?>

<div class="adm-tablewrap">
<table class="adm-table">
  <tr><th>Network</th><th>Host</th><th>Path</th><th>Status</th><th>Body</th></tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><?php echo htmlspecialchars($r[0]); ?></td>
    <td><small><?php echo htmlspecialchars(str_replace('https://', '', $r[1])); ?></small></td>
    <td><small><?php echo htmlspecialchars($r[2]); ?></small></td>
    <td><b class="<?php echo ($r[3] >= 200 && $r[3] < 300) ? 'ok-dot' : 'warn'; ?>"><?php
        echo htmlspecialchars((string) $r[3]); ?></b></td>
    <td><small style="word-break:break-all"><?php echo htmlspecialchars($r[4]); ?></small></td>
  </tr>
  <?php endforeach; ?>
</table>
</div>

<?php
/*
 * WHICH PROCEDURES THIS KEY MAY CALL.
 *
 * transaction.build answers 403 "Access denied. Verify your API key
 * permissions" -- the same wording policy.generate gave before, and that one
 * turned out to be a permission the dashboard does not expose. The question
 * this table answers is the one that decides whose problem it is: does
 * transaction.build refuse ANY body, or only ours? A 403 on a deliberately
 * empty body is a permission. A validation error on an empty body means the
 * permission is fine and the payload is wrong.
 *
 * READ-ONLY, DELIBERATELY. wallet.submit is the one procedure that changes
 * the world and it is NOT probed at any price. policy.generate is a hash
 * function behind an API, the getters read, and transaction.build is sent an
 * empty object precisely so there is nothing it could successfully build.
 */
$probes = array(
	array('policy.generate',         'mutation', array('policyScript' => $script)),
	array('transaction.build',       'mutation', new stdClass()),
	array('wallet.getBalance',       'query',    array('walletAddress' => '', 'network' => 'preprod')),
	array('transaction.getTxStatus', 'query',    array('transaction' => str_repeat('0', 64), 'network' => 'preprod')),
);
$proc_rows = array();
foreach (anvil_networks() as $net) {
	if (anvil_key($net) === '') continue;
	foreach ($probes as $pr) {
		list($proc, $kind, $input) = $pr;
		$r = anvil_call($proc, $input, $kind, $net, 25);
		$proc_rows[] = array($net, $proc, $kind, $r['status'], $r['ok'] ? 'OK' : $r['error']);
	}
}
?>
<div class="adm-card">
  <h4>What this key is allowed to call</h4>
  <p class="adm-note">
    Nothing here creates anything &mdash; <code>wallet.submit</code> is deliberately not
    probed. <code>transaction.build</code> is sent an <b>empty body</b> on purpose: if it
    still answers <b>403</b> the key lacks the permission, and if it answers a validation
    error instead then the permission is fine and our payload is the problem. That is the
    whole question, and it decides whether this is ours to fix or Anvil's.
  </p>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Network</th><th>Procedure</th><th>Kind</th><th>Status</th><th>Anvil says</th></tr>
    <?php foreach ($proc_rows as $r): ?>
    <tr>
      <td><?php echo htmlspecialchars($r[0]); ?></td>
      <td><code><?php echo htmlspecialchars($r[1]); ?></code></td>
      <td><small><?php echo htmlspecialchars($r[2]); ?></small></td>
      <td><b class="<?php echo ($r[3] >= 200 && $r[3] < 300) ? 'ok-dot' : 'warn'; ?>"><?php
          echo htmlspecialchars((string) $r[3]); ?></b></td>
      <td><small style="word-break:break-all"><?php echo htmlspecialchars((string) $r[4]); ?></small></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <p class="adm-note">A <b>requestId</b> in the message is the thing Anvil support asks for.</p>
</div>

<div class="adm-card">
  <h4>Key shape</h4>
  <p class="adm-note">Length and first characters only &mdash; enough to tell a truncated paste
  or a swapped pair from a genuine rejection.</p>
  <?php foreach (anvil_networks() as $net): $k = anvil_key($net); ?>
    <p class="adm-note"><b><?php echo $net; ?></b>:
      <?php if ($k === ''): ?>not set<?php else: ?>
        <?php echo strlen($k); ?> chars, starts <code><?php echo htmlspecialchars(substr($k, 0, 4)); ?>&hellip;</code>,
        <?php echo preg_match('/^[A-Za-z0-9._-]+$/', $k) ? 'plain' : '<b class="warn">contains unexpected characters</b>'; ?>
        <?php if ($k !== trim($k)): ?><b class="warn">&mdash; has leading or trailing whitespace</b><?php endif; ?>
      <?php endif; ?></p>
  <?php endforeach; ?>
  <?php $a = anvil_key('preprod'); $b = anvil_key('mainnet'); ?>
  <p class="adm-note">preprod and mainnet keys are
    <?php echo ($a !== '' && $a === $b) ? '<b class="warn">THE SAME VALUE</b>' : 'different'; ?>.</p>
</div>
</html>
