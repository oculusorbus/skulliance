<?php
/**
 * admin-koios.php -- how long the Cardano lookups have left.
 *
 * Every NFT the platform reads off the chain comes through Koios, and the
 * subscription token runs for a year. When it lapses, Koios answers 403
 * with a plain sentence rather than JSON, which every caller decodes to
 * null and skips -- so the old symptom was not an error, it was NFTs
 * quietly not being there.
 *
 * The token is not sent once it has expired, so that failure is now a
 * fall back to the free tier rather than a wall. Which is better, and
 * also quieter: this page and the DM ladder are what replaced the noise.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/lib/koios.php';

include 'header.php';
admin_chrome('koios');
?>
<?php include 'admin-css.php'; ?>
<?php
$kx_days  = koios_days_left();
$kx_token = koios_token();
$kx_step  = koios_warned_step();
$kx_file  = 'credentials/koios_credentials.php';

if ($kx_token === '') {
	$kx_state = 'none';
} elseif ($kx_days === null) {
	$kx_state = 'unreadable';
} elseif ($kx_days <= 0) {
	$kx_state = 'expired';
} elseif ($kx_days <= 14) {
	$kx_state = 'soon';
} else {
	$kx_state = 'good';
}
?>
<div class="row"><div class="adm">

<?php if ($kx_state === 'good'): ?>
	<p class="adm-msg good">
		The Koios token is valid for <strong><?php echo (int) $kx_days; ?> more days</strong>.
		Nothing to do.
	</p>
<?php elseif ($kx_state === 'soon'): ?>
	<p class="adm-msg warn">
		The Koios token expires in <strong><?php echo (int) $kx_days; ?>
		day<?php echo $kx_days === 1 ? '' : 's'; ?></strong>.
		Renew it at <a href="https://koios.rest/Profile.html" target="_blank" rel="noopener">koios.rest/Profile.html</a>
		and put it in <code><?php echo htmlspecialchars($kx_file); ?></code> as
		<code>$koios_bearer_token</code>.
	</p>
<?php elseif ($kx_state === 'expired'): ?>
	<p class="adm-msg bad">
		The Koios token <strong>expired <?php echo (int) abs($kx_days); ?>
		day<?php echo abs($kx_days) === 1 ? '' : 's'; ?> ago</strong>.
		Every chain lookup is running on the free tier: slower, rate-limited, and nothing
		is broken. Renew it at
		<a href="https://koios.rest/Profile.html" target="_blank" rel="noopener">koios.rest/Profile.html</a>
		into <code><?php echo htmlspecialchars($kx_file); ?></code>.
	</p>
<?php elseif ($kx_state === 'unreadable'): ?>
	<p class="adm-msg bad">
		There is a token in <code><?php echo htmlspecialchars($kx_file); ?></code>, but its
		expiry cannot be read -- it is not a readable JWT. It is <strong>not being sent</strong>,
		because a token we cannot vouch for is exactly what produces the silent 403. Paste the
		whole string from <a href="https://koios.rest/Profile.html" target="_blank" rel="noopener">koios.rest/Profile.html</a>
		again, with no line breaks.
	</p>
<?php else: ?>
	<p class="adm-msg warn">
		No token is configured. <code><?php echo htmlspecialchars($kx_file); ?></code> is either
		missing or does not define <code>$koios_bearer_token</code>, so every chain lookup is on
		the free tier. That works -- it is slower and rate-limited.
	</p>
<?php endif; ?>

	<?php /* WHAT HAPPENS WHEN IT LAPSES, said here rather than learned
	         again next December. The whole reason this page exists is
	         that the answer changed. */ ?>
	<p class="adm-note">
		The token is sent only while it is valid. An expired one is left off the request
		entirely, because Koios answers an expired bearer with <code>403</code> and a plain
		sentence where it answers no bearer with <code>200</code> -- and a sentence decodes to
		nothing, which every caller reads as "this wallet holds no NFTs". That is the failure
		this guards against, and it is why lapsing costs speed rather than correctness.
	</p>

	<h3>The warning before it happens</h3>
	<p class="adm-note">
		Skull Bot DMs you once at each step:
		<?php echo htmlspecialchars(implode(', ', koios_expiry_steps())); ?> days left,
		and once more the day it goes. Five messages a year at most, each one actionable.
		The check rides on <code>verify.php</code>, so it runs whenever wallets are being
		scanned. Renewing resets the ladder.
	</p>
	<p class="adm-note">
		<?php if ($kx_step === null): ?>
			No warning has been sent for this token.
		<?php else: ?>
			Last warning sent at the <strong><?php echo (int) $kx_step; ?> day</strong> step.
			<?php if ($kx_state === 'good'): ?>
				That is from the previous token and clears itself on the next scan.
			<?php endif; ?>
		<?php endif; ?>
	</p>

	<h3>Where it lives</h3>
	<p class="adm-note">
		One copy, on the server, in <code><?php echo htmlspecialchars($kx_file); ?></code>:
	</p>
	<pre class="adm-pre">&lt;?php
$koios_bearer_token = 'eyJ...';</pre>
	<p class="adm-note">
		No closing <code>?&gt;</code>: a stray newline after one is output, and this file is read
		mid-request. The folder is ignored by git, so the token is never in the repository --
		every Koios call on the platform reads it from here through
		<code>koios_headers()</code>.
	</p>
</div></div>
<?php $conn->close(); ?>
</html>
