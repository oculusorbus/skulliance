<?php
/**
 * admin-guardians-reports.php -- the black box, read back.
 *
 * REPORTED all morning, and still not explained: "It keeps freezing and
 * booting me." Three real faults were found and fixed on the way here
 * and none of them was his; the last theory died when he said he was on
 * an iPhone 17, which does not fall over for the weight that was being
 * cut. A run driven from the admin side at wave 75 -- harder than his
 * 25 -- sits flat at 60MB with no slow frames.
 *
 * So this is the gap between what we can measure and what his phone
 * does, and ajax/guardians-report.php is what closes it: the page leaves
 * a breadcrumb as it goes down. This reads them.
 *
 * WHAT TO LOOK FOR, in the order it is worth looking:
 *
 *   An 'error' or 'reject' row at all. That is a thrown exception on
 *   his device and nowhere else, and it names the file and line.
 *
 *   heap_mb climbing across rows from the same session. That is the
 *   leak the desktop would not show.
 *
 *   The LAST 'hidden' row before a gap. A killed tab usually manages a
 *   visibilitychange, so that row is the last frame before it went --
 *   the wave, the tick, and which of the three heavy switches were on.
 *
 *   fpv/sfx/music. He says he hid the tower view; this says whether the
 *   page agreed.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php

$gr_who = isset($_GET['player']) ? trim((string) $_GET['player']) : '';
$gr_uid = 0;
if ($gr_who !== '') {
	require_once __DIR__ . '/lib/verify-admin-lib.php';
	$gr_u = va_find_user($conn, $gr_who);
	if ($gr_u) $gr_uid = (int) $gr_u['id'];
}

$gr_rows = array();
$gr_have = false;
$gr_t = @$conn->query("SHOW TABLES LIKE 'guardians_reports'");
if ($gr_t && $gr_t->num_rows > 0) {
	$gr_have = true;
	$gr_w = $gr_uid > 0 ? " WHERE r.user_id = $gr_uid" : '';
	$gr_q = @$conn->query(
		"SELECT r.*, u.username FROM guardians_reports r
		 LEFT JOIN users u ON u.id = r.user_id
		 $gr_w ORDER BY r.id DESC LIMIT 120");
	while ($gr_q && $gr_r = $gr_q->fetch_assoc()) $gr_rows[] = $gr_r;
}

include 'header.php';
admin_chrome('guardianreports');
?>
<?php include 'admin-css.php'; ?>
<div class="row"><div class="adm">
	<h3>Realm Guardians &middot; what the tab was doing</h3>
	<p class="adm-note">The page leaves a breadcrumb when it throws, and when it goes to the
	   background or is torn away. A killed tab usually manages that last one, so the final
	   row before a gap is the last frame before it went.</p>

	<form method="get" class="adm-card">
		<label class="adm-note" for="gr-p">Username, Discord id or user id (blank for everyone)</label><br>
		<input type="text" id="gr-p" name="player" value="<?php
			echo htmlspecialchars($gr_who); ?>" style="max-width:320px">
		<button type="submit" class="small-button">Show</button>
	</form>

<?php if (!$gr_have): ?>
	<p class="adm-msg warn">Nothing has been reported yet, so the table does not exist. It
	   makes itself on the first breadcrumb - open Realm Guardians once and come back.</p>
<?php elseif (!$gr_rows): ?>
	<p class="adm-msg warn">No reports<?php echo $gr_uid ? ' for that player' : ''; ?> yet.</p>
<?php else: ?>
	<div class="adm-tablewrap">
	<table class="adm-table">
		<tr><th>When</th><th>Who</th><th>Why</th><th>Wave</th>
		    <th>Heap</th><th>Nodes</th><th>Open</th><th>Switches</th><th>Device</th></tr>
<?php foreach ($gr_rows as $r):
		$bad = ($r['why'] === 'error' || $r['why'] === 'reject'); ?>
		<tr<?php echo $bad ? ' class="gr-bad"' : ''; ?>>
			<td class="gr-s"><?php echo htmlspecialchars($r['date_created']); ?></td>
			<td><?php echo htmlspecialchars($r['username'] !== null && $r['username'] !== ''
				? $r['username'] : ('user ' . (int) $r['user_id'])); ?></td>
			<td><strong><?php echo htmlspecialchars($r['why']); ?></strong>
<?php if ($r['note'] !== ''): ?><br><span class="gr-s"><?php
				echo htmlspecialchars($r['note']); ?></span><?php endif; ?></td>
			<td><?php echo (int) $r['wave']; ?><br><span class="gr-s">t<?php
				echo (int) $r['tick']; ?></span></td>
			<td><?php echo (int) $r['heap_mb'] ?: '-'; ?><?php
				echo $r['heap_mb'] ? 'MB' : ''; ?></td>
			<td><?php echo (int) $r['nodes']; ?><br><span class="gr-s"><?php
				echo (int) $r['imgs']; ?> img</span></td>
			<td><?php echo (int) $r['secs_open']; ?>s</td>
			<td class="gr-s">
				<?php /* The three heavy ones, because he says he turned one off
				         and this is where the page says whether it agreed. */ ?>
				tower <?php echo $r['fpv'] ? 'on' : 'off'; ?><br>
				sfx <?php echo $r['sfx'] ? 'on' : 'off'; ?><br>
				music <?php echo $r['music'] ? 'on' : 'off'; ?>
			</td>
			<td class="gr-s"><?php echo (int) $r['vw']; ?>x<?php echo (int) $r['vh']; ?>
				@<?php echo htmlspecialchars($r['dpr']); ?><br><?php
				echo htmlspecialchars(mb_substr((string) $r['ua'], 0, 70)); ?></td>
		</tr>
<?php endforeach; ?>
	</table>
	</div>
	<p class="adm-note">Heap is only reported where the browser offers it - Safari does not,
	   so a dash there is Safari rather than a fault. The wave, the tick, the node count and
	   the switches come from every browser.</p>
<?php endif; ?>
</div></div>
<style>
.gr-s { font-size:.68rem; color:rgba(255,255,255,.45); word-break:break-word; }
.adm-table tr.gr-bad td { background:rgba(192,57,43,.14); }
</style>
</html>
