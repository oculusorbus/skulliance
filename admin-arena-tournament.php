<?php
/*
 * Arena tournament feasibility: can these players actually meet?
 *
 * READ ONLY. It changes nothing and schedules nothing. A tournament of
 * real-time matches only works if the bracket is built from players
 * whose hours overlap -- pair blind across timezones and half the
 * matches are impossible before anyone logs in. This answers whether
 * the premise holds for the players you actually have, BEFORE any of
 * it is built on the assumption that it does.
 *
 * WHERE THE HOURS COME FROM. Not Arena play, which is far too sparse:
 * `transactions` is written by every game on the platform, so an active
 * player leaves hundreds of timestamps a month. Each one says "this
 * person was awake and on the site at this hour", which is exactly the
 * signal needed. All of it is America/Chicago (db.php), so one clock
 * throughout and no timezone is asked for or stored.
 *
 * Eligibility is the Arena's own: DHCA_CREW_SIZE fighters, the same
 * test dhca_opponents() uses, so this cannot disagree with who the
 * game thinks can play.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();
require_once __DIR__ . '/dhcarena-lib.php';
require_once __DIR__ . '/dhcarena-schedule-lib.php';

$DAYS = max(7, min(180, (int)($_GET['days'] ?? 60)));
$MIN_SAMPLES = 20;            /* below this a histogram is noise */

/* Arena-eligible players who have been seen recently. */
$players = array();
$q = @$conn->query(
	"SELECT u.id, u.username, COUNT(f.id) AS fighters
	   FROM users u
	   INNER JOIN dhc_fighters f ON f.user_id = u.id
	  WHERE u.last_login >= NOW() - INTERVAL $DAYS DAY
	  GROUP BY u.id
	 HAVING fighters >= " . DHCA_CREW_SIZE . "
	  ORDER BY u.username ASC");
if ($q) while ($r = $q->fetch_assoc()) {
	$players[(int)$r['id']] = array(
		'id' => (int)$r['id'], 'name' => (string)$r['username'],
		'hours' => array_fill(0, 24, 0), 'samples' => 0,
	);
}

/* One pass over the activity, bucketed by hour. */
if ($players) {
	$ids = implode(',', array_map('intval', array_keys($players)));
	$a = @$conn->query(
		"SELECT user_id, HOUR(date_created) AS h, COUNT(*) AS n
		   FROM transactions
		  WHERE user_id IN ($ids) AND date_created >= NOW() - INTERVAL $DAYS DAY
		  GROUP BY user_id, HOUR(date_created)");
	if ($a) while ($r = $a->fetch_assoc()) {
		$uid = (int)$r['user_id'];
		if (!isset($players[$uid])) continue;
		$players[$uid]['hours'][(int)$r['h']] = (int)$r['n'];
		$players[$uid]['samples'] += (int)$r['n'];
	}
}

/* Who has enough history to say anything about. */
$ready = array();
foreach ($players as $p) if ($p['samples'] >= $MIN_SAMPLES) $ready[] = $p;

/* Every pairing, best overlap first. */
$pairs = array();
for ($i = 0; $i < count($ready); $i++) {
	for ($j = $i + 1; $j < count($ready); $j++) {
		$ov = dhcas_overlap($ready[$i]['hours'], $ready[$j]['hours']);
		$pk = dhcas_peak($ready[$i]['hours'], $ready[$j]['hours']);
		$pairs[] = array('a' => $ready[$i], 'b' => $ready[$j], 'ov' => $ov,
		                 'peak' => $pk, 'named' => $pk['strength'] >= DHCAS_NAME_MIN,
		                 'win' => dhcas_window($ready[$i]['hours'], $ready[$j]['hours']));
	}
}
usort($pairs, function ($x, $y) { return $y['ov'] <=> $x['ov']; });

/* Who could be bracketed at all: has at least one nameable partner. */
$hasPartner = array();
foreach ($pairs as $pr) if ($pr['named']) {
	$hasPartner[$pr['a']['id']] = true; $hasPartner[$pr['b']['id']] = true;
}

function spark($hours) {
	$max = max(1, max($hours));
	$bars = array('&#9601;','&#9602;','&#9603;','&#9604;','&#9605;','&#9606;','&#9607;','&#9608;');
	$out = '';
	for ($h = 0; $h < 24; $h++) {
		$i = (int) floor(($hours[$h] / $max) * (count($bars) - 1));
		$out .= '<span title="' . dhcas_hour_label($h) . ': ' . (int)$hours[$h] . '">' . $bars[$i] . '</span>';
	}
	return $out;
}

include 'header.php';
admin_chrome('arenaoverlap');
?>
<style>
.at-wrap { max-width: 1040px; margin: 0 auto; padding: 18px 16px 60px; }
.at-wrap h1 { font-size: 1.5rem; margin: 0 0 4px; }
.at-lede { color: rgba(255,255,255,.55); font-size: .88rem; margin: 0 0 16px; }
.at-sum { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 18px; }
.at-chip { font-size: .72rem; text-transform: uppercase; letter-spacing: .07em;
           padding: 6px 10px; border: 1px solid rgba(255,255,255,.18); }
.at-chip b { color: #fff; font-size: .95rem; }
.at-t { width: 100%; border-collapse: collapse; font-size: .82rem; margin-bottom: 26px; }
.at-t th { text-align: left; font-size: .66rem; text-transform: uppercase; letter-spacing: .09em;
           color: rgba(255,255,255,.4); padding: 6px 8px;
           border-bottom: 1px solid rgba(255,255,255,.12); }
.at-t td { padding: 7px 8px; border-bottom: 1px solid rgba(255,255,255,.06); vertical-align: top; }
.at-spark { font-family: monospace; letter-spacing: -1px; color: #00c8a0; font-size: 1.05rem; }
.at-no { color: #e05555; } .at-yes { color: #00c8a0; } .at-mid { color: #ffc800; }
.at-note { color: rgba(255,255,255,.45); font-size: .78rem; }
@media (max-width: 760px) { .at-t thead { display: none; }
  .at-t tr { display: block; padding: 8px 0; border-bottom: 1px solid rgba(255,255,255,.1); }
  .at-t td { display: block; border: 0; padding: 2px 0; } }
</style>
<div class="at-wrap">
	<h1>Arena tournament feasibility</h1>
	<p class="at-lede">Read only. Whether the players you have could actually be
	   paired into real-time matches, from <?php echo (int)$DAYS; ?> days of activity.
	   Hours are America/Chicago, the clock everything on the platform is written in.</p>

	<div class="at-sum">
		<span class="at-chip"><b><?php echo count($players); ?></b> arena-eligible</span>
		<span class="at-chip"><b><?php echo count($ready); ?></b> with enough history</span>
		<span class="at-chip"><b><?php echo count($hasPartner); ?></b> have a nameable partner</span>
		<span class="at-chip"><b><?php echo count($pairs); ?></b> pairings scored</span>
	</div>

	<?php if (count($hasPartner) < 4): ?>
		<p class="at-lede" style="color:#ffc800">Fewer than four players can be paired with
		   a specific time. A bracket is not viable yet on this data.</p>
	<?php endif; ?>

	<table class="at-t">
		<thead><tr><th>Player</th><th>Activity by hour (midnight to 11pm)</th>
		           <th>Samples</th><th>Busiest</th></tr></thead>
		<tbody>
		<?php foreach ($players as $p):
			$pk = 0; for ($h = 1; $h < 24; $h++) if ($p['hours'][$h] > $p['hours'][$pk]) $pk = $h; ?>
			<tr>
				<td><strong><?php echo htmlspecialchars($p['name']); ?></strong></td>
				<td class="at-spark"><?php echo $p['samples'] ? spark($p['hours']) : '&mdash;'; ?></td>
				<td class="<?php echo $p['samples'] >= $MIN_SAMPLES ? '' : 'at-no'; ?>">
					<?php echo (int)$p['samples']; ?></td>
				<td><?php echo $p['samples'] >= $MIN_SAMPLES ? dhcas_hour_label($pk) : '<span class="at-note">too little</span>'; ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<h1>Best pairings</h1>
	<p class="at-lede">Overlap is the share of the day both are around. A time is only
	   named when the busiest shared hour is strong enough to be worth naming.</p>
	<table class="at-t">
		<thead><tr><th>Pairing</th><th>Overlap</th><th>Suggest</th></tr></thead>
		<tbody>
		<?php foreach (array_slice($pairs, 0, 40) as $pr): ?>
			<tr>
				<td><?php echo htmlspecialchars($pr['a']['name']); ?>
				    vs <?php echo htmlspecialchars($pr['b']['name']); ?></td>
				<td class="<?php echo $pr['ov'] >= .4 ? 'at-yes' : ($pr['ov'] >= .15 ? 'at-mid' : 'at-no'); ?>">
					<?php echo round($pr['ov'] * 100); ?>%</td>
				<td><?php if ($pr['named']): ?>
						<span class="at-yes"><?php echo dhcas_hour_label($pr['peak']['hour']); ?></span>
					<?php elseif ($pr['win']): ?>
						<span class="at-note">window <?php echo dhcas_hour_label($pr['win']['from']); ?>
						&ndash; <?php echo dhcas_hour_label($pr['win']['to']); ?>, too weak to name</span>
					<?php else: ?>
						<span class="at-no">never both around</span>
					<?php endif; ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p class="at-note">A pairing with no shared hour is the case a tournament has to avoid:
	   seeding those two is a forfeit nobody chose.</p>
</div>
<?php include 'admin-css.php'; ?>
