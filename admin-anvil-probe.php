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
