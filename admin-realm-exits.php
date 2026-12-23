<?php
/**
 * admin-realm-exits.php -- who shut their realm down, and how far they
 * had got when they did.
 *
 * Realms is the deepest thing on the platform and the one people leave.
 * A player said why: "I closed mine down after about a month because I
 * found that I just couldn't maintain it from losing all my stuff."
 *
 * That is one of two stories. Either people establish a realm, meet the
 * upgrade prices and never come back, or they build one, play for weeks
 * and get worn down. The fixes are opposite and nothing could tell them
 * apart, so this counts them.
 *
 * READ-ONLY. Nothing on this page writes anything.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/lib/realm-exit-lib.php';

include 'header.php';
admin_chrome('realmexits');
?>
<?php include 'admin-css.php'; ?>
<?php
$rx_rows   = rx_rows($conn);
$rx_sum    = rx_summary($rx_rows);
$rx_living = rx_living($conn);
?>
<div class="row"><div class="adm">

	<p class="adm-msg <?php echo $rx_sum['total'] ? 'warn' : 'good'; ?>">
		<?php echo htmlspecialchars(rx_verdict($rx_sum)); ?>
	</p>

<?php if ($rx_rows): ?>
	<h3>Where they got to</h3>
	<div class="adm-tablewrap"><table class="adm-table">
		<thead><tr><th>How far they got</th><th>Realms</th><th>Share</th></tr></thead>
		<tbody>
		<?php foreach ($rx_sum['by_band'] as $band => $n): ?>
			<tr>
				<td><?php echo htmlspecialchars(rx_band_says($band)); ?></td>
				<td class="mono"><?php echo (int) $n; ?></td>
				<td class="mono"><?php
					echo $rx_sum['total'] ? round($n / $rx_sum['total'] * 100) . '%' : '--';
				?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>

	<h3>What raiding had cost them</h3>
	<p class="adm-note">
		<?php /* THE DENOMINATOR IS THE POINT. "Nine were raided" means
		         nothing without how many of the realms still standing
		         have been raided too -- if both are the same share, being
		         raided is not what separates the leavers. */ ?>
		<strong><?php echo (int) $rx_sum['raided']; ?></strong> of
		<?php echo (int) $rx_sum['total']; ?> shut-down realms had been raided at all, and
		<strong><?php echo (int) $rx_sum['lost_levels']; ?></strong> had levels taken off them.
		For comparison, <strong><?php echo (int) $rx_living['lost_levels']; ?></strong> of the
		<?php echo (int) $rx_living['total']; ?> realms still standing have lost levels to a
		raid. If those two shares are alike, being raided is not what decided it.
	</p>
	<p class="adm-note">
		Across every shut-down realm, raiders took <strong><?php echo number_format($rx_sum['levels_lost']); ?></strong>
		location levels and <strong><?php echo number_format($rx_sum['points_lost']); ?></strong>
		points off them. A level at Lv5 cost its owner 500 points and five days to build, so
		the levels are the real bill; the looted points are the smaller half.
		Their net across every raid they were in was
		<strong><?php echo ($rx_sum['net_levels'] > 0 ? '+' : '') . (int) $rx_sum['net_levels']; ?></strong>
		levels -- defending successfully pays a level back, so a realm that held its ground can
		come out ahead.
	</p>

	<h3>Every one of them</h3>
	<p class="adm-note">
		"Left after" is the days between the last raid they were in and the day they shut it
		down. A short gap is somebody who was hit and had enough; a long one is somebody who
		drifted away. Blank means they were never in a raid at all.
	</p>
	<div class="adm-tablewrap"><table class="adm-table">
		<thead><tr>
			<th>Realm</th><th>Owner</th><th>Levels</th>
			<th>Raids made</th><th>Raids taken</th><th>Levels lost</th><th>Points lost</th>
			<th>Left after</th><th>Shut down</th>
		</tr></thead>
		<tbody>
		<?php foreach ($rx_rows as $r): ?>
			<tr>
				<td class="trunc"><?php echo htmlspecialchars($r['name']); ?></td>
				<td><?php echo htmlspecialchars($r['username']); ?></td>
				<td class="mono"><?php echo (int) $r['levels']; ?></td>
				<td class="mono"><?php echo (int) $r['raids_made']; ?></td>
				<td class="mono"><?php echo (int) $r['raids_taken']; ?></td>
				<td class="mono <?php echo $r['levels_lost'] > 0 ? 'nt-wrong' : ''; ?>"><?php
					echo (int) $r['levels_lost'] ?: '--'; ?></td>
				<td class="mono"><?php echo $r['points_lost'] ? number_format($r['points_lost']) : '--'; ?></td>
				<td class="mono"><?php
					echo $r['quit_after'] === null ? '--' : (int) $r['quit_after'] . 'd'; ?></td>
				<td class="mono"><?php
					echo htmlspecialchars($r['left_at'] ? substr($r['left_at'], 0, 10) : '--'); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
<?php endif; ?>

	<?php
	/*
	 * THE GAP IN THE DATA, SAID OUT LOUD.
	 *
	 * Deactivating overwrites realms.created_date with the time of the
	 * deactivation, because that column enforces the thirty-day wait
	 * before reactivating. So "how long did they last" cannot be
	 * answered for anybody already on this list -- the date that would
	 * answer it has been replaced by the date they left.
	 *
	 * On the page rather than in a comment, because it is the one thing
	 * here that needs a decision rather than a reading.
	 */
	?>
	<h3>What this screen cannot tell you</h3>
	<p class="adm-msg warn">
		<strong>How long each of them lasted.</strong> Deactivating a realm overwrites its
		<code>created_date</code> with the moment it was shut down, because that column is what
		enforces the thirty-day wait before reactivating. The founding date is gone for everyone
		on this list, so how far they got has to be read off what they built and did instead.
	</p>
	<p class="adm-note">
		One column fixes it for everyone who leaves from here on, and it needs running once:
	</p>
	<pre class="adm-pre">ALTER TABLE realms ADD COLUMN deactivated_date DATETIME NULL DEFAULT NULL AFTER created_date;</pre>
	<p class="adm-note">
		Say the word and I will point the deactivation at the new column and leave
		<code>created_date</code> alone, so from then on this page can say "lasted 34 days"
		instead of inferring it. The thirty-day wait would read the new column, with a fallback
		to the old one so nobody currently deactivated has their wait reset.
	</p>
</div></div>
<?php $conn->close(); ?>
</html>
