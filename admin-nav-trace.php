<?php
/**
 * admin-nav-trace.php -- links that went somewhere else.
 *
 * Two players reported landing on a page they had not chosen within an
 * hour of each other, and neither could say what they had pressed. There
 * is no redirect to the page they landed on anywhere in the platform, so
 * the question could not be answered by reading the source -- only by the
 * browser writing down what it was about to do and then what it did.
 *
 * THIS SCREEN IS THAT READOUT. Nothing is recorded while links work.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/lib/nav-trace-lib.php';

$nt_said = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nt_clear'])) {
	$nt_said = navtrace_clear()
		? 'Cleared. Nothing is recorded again until a link goes somewhere else.'
		: 'There was nothing on file to clear.';
}

include 'header.php';
admin_chrome('navtrace');
?>
<?php include 'admin-css.php'; ?>
<?php
$nt_rows = navtrace_read(200);
$nt_mis = 0; $nt_no = 0; $nt_back = 0;
foreach ($nt_rows as $r) {
	if ($r['kind'] === 'mismatch')      $nt_mis++;
	elseif ($r['kind'] === 'wentback')  $nt_back++;
	else                                $nt_no++;
}
?>
<div class="row"><div class="adm">
<?php if ($nt_said !== ''): ?>
	<p class="adm-note"><?php echo htmlspecialchars($nt_said); ?></p>
<?php endif; ?>

	<p class="adm-note">
		Every page writes down the link it is about to follow, and the page that loads
		compares that against where it ended up. Nothing lands here while links work.
		Two kinds of row, and they are different questions:
		<strong>wrong page</strong> is a link that pointed one place and arrived at another;
		<strong>went back</strong> is the browser's own history going backwards with nothing
		pressed on the page it left, which is a back button, a trackpad swipe, a mouse side
		button or a tilt wheel;
		<strong>no link</strong> is a page reached from another page with nothing pressed at
		all, which is a form, a redirect, or something navigating on its own.
	</p>

<?php if (!$nt_rows): ?>
	<p class="adm-note">Nothing recorded. Either no link has misfired since this went up, or
	   the players seeing it have not been back since.</p>
<?php else: ?>
	<p class="adm-msg <?php echo $nt_mis ? 'warn' : 'good'; ?>">
		<strong><?php echo (int) $nt_mis; ?></strong> wrong page,
		<strong><?php echo (int) $nt_back; ?></strong> went back,
		<strong><?php echo (int) $nt_no; ?></strong> no link, newest first.
		Kept to the last <?php echo (int) NAVTRACE_MAX; ?>.
	</p>
	<?php /* .adm-tablewrap is what stops a wide table pushing the page
	         sideways on a phone, which is where this gets read. */ ?>
	<div class="adm-tablewrap"><table class="adm-table">
		<thead><tr>
			<th>When</th><th>Player</th><th>What happened</th>
			<th>Pressed</th><th>Width</th><th>App</th>
		</tr></thead>
		<tbody>
		<?php foreach ($nt_rows as $r): ?>
			<tr>
				<td class="mono"><?php echo htmlspecialchars(date('M j H:i', (int) $r['at'])); ?></td>
				<td><?php echo htmlspecialchars($r['name'] !== '' ? $r['name'] : '#' . (int) $r['who']); ?></td>
				<td class="<?php echo $r['kind'] === 'mismatch' ? 'nt-wrong' : 'nt-nolink'; ?>">
					<?php echo htmlspecialchars(navtrace_says($r)); ?>
					<?php if ((int) $r['gap'] > 0): ?>
						<span class="mono"><?php echo (int) round($r['gap'] / 100) / 10; ?>s after the press</span>
					<?php endif; ?>
				</td>
				<td><?php echo $r['label'] !== '' ? htmlspecialchars($r['label']) : '--'; ?></td>
				<td class="mono"><?php echo (int) $r['w'] ?: '--'; ?></td>
				<td class="mono"><?php echo (int) $r['app'] ? 'yes' : 'no'; ?></td>
			</tr>
			<?php if ($r['ua'] !== ''): ?>
			<tr><td></td><td colspan="5" class="mono adm-note"><?php echo htmlspecialchars($r['ua']); ?></td></tr>
			<?php endif; ?>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<form method="post" class="adm-verdict">
		<input type="hidden" name="nt_clear" value="1">
		<button type="submit" class="adm-no">Clear the list</button>
	</form>
<?php endif; ?>
</div></div>
<?php $conn->close(); ?>
</html>
