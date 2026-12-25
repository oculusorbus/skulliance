<?php
/**
 * admin-season.php -- every holiday chest, openable on demand.
 *
 * WHY IT EXISTS. Each chest renders for one member, once, inside one
 * week of the year, and the moment it is taken that account can never
 * see it again. Checking one meant waiting for the holiday and then
 * burning your own claim on the first look -- so in practice nobody
 * would look twice, which is exactly how a once-a-year feature ships
 * broken. Here all eight are a button press, in or out of season.
 *
 * IT CLAIMS NOTHING AND PAYS NOTHING. season-chest.php is included with
 * $season_preview naming the event, which forces the render and routes
 * the button to a payload built by season_grant(..., $dry = true). No
 * row is written, no DIAMOND moves, no realm log is touched.
 *
 * THE REAL PARTIAL, NOT A COPY. It includes season-chest.php itself --
 * the only way a preview stays honest, since a second copy of the markup
 * drifts from the one members see, which is the whole failure this page
 * exists to prevent. The payload comes from the same season_events()
 * the payout reads, so the preview cannot promise something the chest
 * does not hold.
 *
 * ONE PARTIAL, EIGHT CHESTS. The modal is included once per event with
 * a different key, which also means this page would catch a holiday
 * whose tint or copy was broken without anyone waiting for the day.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php

/*
 * NO REAL CHEST ON THE PREVIEW PAGE. header.php includes
 * season-chest.php, which would put the LIVE chest on this page during a
 * holiday -- claimable, on top of everything, and one stray click from
 * spending the admin's own once-a-year claim while they were trying to
 * look at Easter. Claiming the constant first makes that include a no-op
 * here and nowhere else.
 */
define('SEASON_CHEST_RENDERED', 1);

require_once __DIR__ . '/lib/season-chest.php';

$as_uid = intval($_SESSION['userData']['user_id'] ?? 0);

/*
 * THE TABLE IS THE WHOLE DEPLOYMENT, AND IT FAILS SILENT.
 *
 * season_claimed() deliberately reads a missing table as "already
 * claimed", so without the migration a chest simply never appears and
 * there is nothing on screen to say why. On a feature that is live for
 * one week a year that is the worst possible failure, so this page says
 * so in red and offers the button.
 */
$as_made = '';
if (isset($_POST['make_table'])) {
	$as_made = $conn->query(season_schema()) ? 'The table is ready.'
	         : 'Could not create it: ' . htmlspecialchars($conn->error);
}
$as_ready  = season_table_ready($conn);
$as_events = season_events();
$as_live   = season_active();
$as_realm  = season_realm_id($conn, $as_uid);

/*
 * THE ANNIVERSARY CHEST IS NOT IN THE REGISTRY, because its window is
 * different for every member -- so it is appended here as a preview
 * entry. Shown with YOUR own anniversary where there is one, so this
 * page tells you when yours actually falls rather than inventing a date.
 */
$as_anniv = season_anniversary($conn, $as_uid, strtotime('+0 seconds'));
$as_mine  = '';
$as_q = $conn->query("SELECT date_created FROM users WHERE id = $as_uid LIMIT 1");
if ($as_q && $as_q->num_rows) {
	$as_j = strtotime((string) $as_q->fetch_assoc()['date_created']);
	if ($as_j) $as_mine = date('j M Y', $as_j);
}
$as_events['anniversary'] = season_anniv_event(
	max(1, $as_mine ? ((int) date('Y') - (int) date('Y', $as_j)) : 1),
	$as_mine ? date('Y-m-d 00:00:00', mktime(0, 0, 0, (int) date('n', $as_j), (int) date('j', $as_j), (int) date('Y')))
	         : date('Y-m-d 00:00:00'));
if ($as_anniv) $as_live = $as_anniv[0];

/* The real present for each, with the writes switched off. */
$as_dry = array();
foreach ($as_events as $as_k => $as_e) {
	/* HANDED THE EVENT, not asked to look it up: the anniversary one is
	   built per member and is in no registry, so looking it up by key
	   returned nothing and its preview came out empty. */
	$as_dry[$as_k] = season_grant($conn, $as_uid, $as_k, true, null, $as_e);
}

/*
 * OVERLAP IS THE MISTAKE A GROWING CALENDAR INVITES, and the symptom is
 * one holiday silently eating another -- season_active() returns the
 * first match, so the loser simply never appears. Checked here as well
 * as in the harness, because this is the page somebody is looking at
 * when they add the ninth.
 */
$as_clash = array();
$as_keys  = array_keys($as_events);
for ($i = 0; $i < count($as_keys); $i++) {
	for ($j = $i + 1; $j < count($as_keys); $j++) {
		$a = $as_events[$as_keys[$i]]; $b = $as_events[$as_keys[$j]];
		if (strtotime($a['opens']) < strtotime($b['closes'])
		 && strtotime($b['opens']) < strtotime($a['closes'])) {
			$as_clash[] = $a['label'] . ' and ' . $b['label'];
		}
	}
}

include 'header.php';
admin_chrome('season');
?>
<?php include 'admin-css.php'; ?>
<div class="row"><div class="adm">
	<h3>Holiday chests</h3>
	<p class="adm-note">Eight chests, one modal, one payload table. Everything below is the
	   real partial with the real present and the writes switched off: opening one here pays
	   you nothing and does not use up your claim.</p>

<?php if ($as_made): ?>
	<p class="adm-note"><strong><?php echo $as_made; ?></strong></p>
<?php endif; ?>
<?php if (!$as_ready): ?>
	<div class="adm-card" style="border-color:#c0392b">
		<h4>The table does not exist yet</h4>
		<p class="adm-note"><strong>No chest can run until this is created.</strong> A missing
		   table reads as &ldquo;already claimed&rdquo; so that a half-deployed feature goes
		   quiet instead of paying out on repeat &mdash; which means right now it is quiet.</p>
		<form method="post"><button type="submit" name="make_table" value="1"
		      class="small-button">Create the season_chest table</button></form>
		<p class="adm-note">Or run it yourself:</p>
		<pre class="adm-note" style="white-space:pre-wrap"><?php echo htmlspecialchars(season_schema()); ?></pre>
	</div>
<?php endif; ?>
<?php if ($as_clash): ?>
	<div class="adm-card" style="border-color:#c0392b">
		<h4>Two windows overlap</h4>
		<p class="adm-note">Only the first one will ever appear: <?php
			echo htmlspecialchars(implode('; ', $as_clash)); ?>.</p>
	</div>
<?php endif; ?>

	<div class="adm-card">
		<h4>The calendar</h4>
		<p class="adm-note">Server time now: <strong><?php echo date('Y-m-d H:i:s'); ?></strong>.
		   Live right now: <strong><?php echo $as_live
		     ? htmlspecialchars($as_events[$as_live]['label']) : 'nothing'; ?></strong>.
		   Your realm: <strong><?php echo $as_realm > 0
		     ? '#' . $as_realm . ' - gear and items would land there'
		     : 'none - you would get DIAMOND only'; ?></strong>.</p>
		<table class="ax-t">
			<tr><th>Holiday</th><th>Opens</th><th>Closes</th><th>Taken</th>
			    <th>DIAMOND</th><th>Items (rolled)</th><th>Weapon / armor (rolled)</th><th></th></tr>
<?php foreach ($as_events as $as_k => $as_e):
	$as_d = $as_dry[$as_k];
	$as_c = array();
	foreach ($as_d['consumables'] as $as_i) $as_c[] = $as_i[2] . ' x ' . $as_i[0];
	/* The icon as well, so a weapon whose art has not been drawn yet shows
	   up here as a skull instead of surprising somebody on the day. */
	$as_g = array();
	foreach (array_merge($as_d['weapons'], $as_d['armor']) as $as_x) {
		$as_g[] = '<img src="' . htmlspecialchars($as_x['icon']) . '" alt="" width="16" height="16"'
		        . ' onerror="this.onerror=null;this.src=\'icons/skull.png\'"> '
		        . htmlspecialchars($as_x['name']) . ' (T' . intval($as_x['level']) . ')';
	}
?>
			<tr<?php echo $as_live === $as_k ? ' style="outline:1px solid #5ec07f"' : ''; ?>>
				<td><span class="as-dot" style="background:<?php echo htmlspecialchars($as_e['accent']); ?>"></span>
				    <?php echo htmlspecialchars($as_e['label']); ?></td>
				<td><?php echo substr($as_e['opens'], 0, 10); ?></td>
				<td><?php echo substr($as_e['closes'], 0, 10); ?></td>
				<td><?php echo $as_ready ? number_format(season_taken($conn, $as_k)) : '-'; ?></td>
				<td><?php echo number_format($as_d['diamond']); ?></td>
				<td><?php echo htmlspecialchars(implode(', ', $as_c)); ?></td>
				<td><?php echo $as_g ? implode('<br>', $as_g)
				      : '<strong>none at those tiers</strong>'; ?></td>
				<td><button type="button" class="small-button as-play"
				      data-key="<?php echo htmlspecialchars($as_k); ?>">Open</button></td>
			</tr>
<?php endforeach; ?>
		</table>
		<p class="adm-note">The weapons and armor are <strong>real rows</strong> out of the
		   <code>weapons</code> and <code>armor</code> tables - the same catalogue the Armory
		   draws a night's gear from - and the icon is derived from the name exactly as the
		   Armory derives it. A skull here means that piece has no art yet.</p>
		<p class="adm-note"><strong>Everything in the Items and Weapon / armor columns is a
		   fresh roll</strong> - reload the page and it changes, which is the point. The
		   payload says how many and from which pool; the tier is rolled per piece and then a
		   row of that tier. The roll happens once at claim time and that same roll is both
		   shown and written, so a chest cannot name one sword and hand over another. A tier
		   with no row in the catalogue is skipped rather than faked, so <strong>none</strong>
		   means that tier does not exist yet.</p>
		<p class="adm-note"><strong>Taken</strong> is how many members have claimed that chest -
		   one row each in <code>season_chest</code>, which is also the lock that stops a second
		   claim.</p>
		<p class="adm-note">Windows, colours, copy and payloads all live in
		   <code>season_events()</code> in <code>lib/season-chest.php</code>. Adding another
		   holiday is one entry there and nothing else.</p>
		<p class="adm-note"><strong>The anniversary chest is not on that calendar</strong> -
		   its week is different for every member, starting on the anniversary of the day
		   they joined, and it does not appear in their first year. The row above shows
		   <strong>your</strong> dates<?php echo $as_mine ? ' (you joined ' . htmlspecialchars($as_mine) . ')' : ''; ?>.
		   It is a <strong>normal</strong> chest on purpose: no tint on either layer, the art
		   exactly as it is. Seven of the holidays are a costume; this one is the chest
		   itself.</p>
	</div>
</div></div>
<style>
.ax-t { width:100%; border-collapse:collapse; margin:0 0 14px; }
.ax-t th, .ax-t td { padding:6px 9px; border-bottom:1px solid rgba(255,255,255,.1);
  text-align:left; font-size:.8rem; vertical-align:top; }
.ax-t th { color:rgba(255,255,255,.45); font-weight:normal; font-size:.7rem;
  text-transform:uppercase; letter-spacing:.08em; }
.as-dot { display:inline-block; width:9px; height:9px; border-radius:50%;
  margin-right:6px; vertical-align:middle; }
</style>
<?php
/*
 * EVERY CHEST, RENDERED. One include per event, each with its own key,
 * so this page is also the only thing that would catch a holiday whose
 * tint or copy was broken without waiting for the day it goes live.
 *
 * ALL THREE VARIABLES, NOT JUST THE KEY. season-chest-body.php opens
 * with `if (!isset($season_e) || !$season_e) return;` -- it is handed an
 * event, it does not look one up. Setting only $season_preview made
 * every include return instantly, so this page rendered zero chests and
 * every Open button searched for a wrapper that was not there. It looked
 * exactly like a dead button.
 */
foreach ($as_events as $as_k => $as_e) {
	$season_preview = $as_k;
	$season_key     = $as_k;
	$season_e       = $as_e;
	echo '<div class="as-wrap" data-key="' . htmlspecialchars($as_k) . '" hidden>';
	include __DIR__ . '/season-chest-body.php';
	echo '</div>';
}
?>
<script>
window.SEASON_PREVIEW = <?php echo json_encode($as_dry); ?>;
(function () {
  /* Each wrapper holds one chest. Only the one being previewed is on screen. */
  function hideAll() {
    document.querySelectorAll('.as-wrap').forEach(function (w) { w.hidden = true; });
  }
  hideAll();
  document.querySelectorAll('.as-play').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var key = btn.dataset.key;
      hideAll();
      var wrap = document.querySelector('.as-wrap[data-key="' + key + '"]');
      if (!wrap) return;
      window.SEASON_PREVIEW_PAYLOAD = window.SEASON_PREVIEW[key];
      wrap.hidden = false;
      /* Fresh, so the reveal can be watched again and again. */
      var veil = wrap.querySelector('.xm-veil');
      if (veil) veil.hidden = false;
      var go = wrap.querySelector('.xm-go');
      if (go) { go.hidden = false; go.disabled = false; go.textContent = 'Open the chest'; }
      var chest = wrap.querySelector('.xm-chest');
      if (chest) chest.classList.remove('is-open');
      ['.xm-loot', '.xm-note', '.xm-recap', '.xm-close'].forEach(function (sel) {
        var el = wrap.querySelector(sel); if (el) el.hidden = true;
      });
    });
  });
  /* Closing a preview puts the page back rather than leaving a dead veil. */
  document.addEventListener('click', function (e) {
    if (e.target && e.target.classList && e.target.classList.contains('xm-close')) hideAll();
  });
})();
</script>
</html>
