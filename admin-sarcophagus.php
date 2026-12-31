<?php
/*
 * admin-sarcophagus.php -- how long a game of Sarcophagus takes, and
 * whether a long one is worth more because the player is better or
 * only because it is long.
 *
 * WHY: "why aren't we tracking time played on sarcophagus? That would be
 * an interesting metric since it's getting longer and longer with high
 * scorers." We ARE tracking it -- every finished game has written
 * sarcophagus_runs.secs since the table was created, validated the same
 * way the score is -- and nothing has ever read the column. Collected,
 * stored and invisible, which from the outside is the same as missing.
 *
 * AND THE QUESTION BEHIND IT IS A TUNING QUESTION. A fourth boss is about
 * to be added to a game whose runs are already getting long, so what has
 * to be known first is whether score comes from skill or from sitting
 * there. The buckets below answer that directly: if POINTS PER MINUTE is
 * flat across game lengths, a long game is just a long game and length is
 * the lever. If it climbs, the people playing longest are also playing
 * better, and length is a symptom rather than the cause.
 *
 * `secs` IS HONEST, which is worth saying because a clock usually is not.
 * It is the engine's own clock: it advances only inside tick(), tick runs
 * only when the game is not paused, requestAnimationFrame does not fire in
 * a backgrounded tab, and dt is capped at 0.1 so a stall cannot inflate
 * it. A resumed run carries its clock with it. So this is time at the
 * table, not wall time between two timestamps.
 *
 * READ ONLY. Nothing here writes, pays or deletes.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/avatar-lib.php';
admin_require();

/** mm:ss under an hour, h:mm:ss over it. Seconds matter at this scale. */
function sg_dur($secs) {
	$secs = max(0, (int) $secs);
	$h = intdiv($secs, 3600); $m = intdiv($secs % 3600, 60); $s = $secs % 60;
	return $h ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
}

/** Middle value of a sorted-able list, or null. The median, not the mean:
    one twelve-hour row left open on a desk moves an average and does not
    move this. */
function sg_median($vals) {
	if (!$vals) return null;
	sort($vals);
	$n = count($vals);
	return $n % 2 ? $vals[($n - 1) / 2] : ($vals[$n / 2 - 1] + $vals[$n / 2]) / 2;
}

/*
 * EVERY ROW, ONCE. Four separate GROUP BYs over the same table would be
 * four scans and four chances for two of them to disagree about what
 * counts; the whole table is small enough to read and bucket in PHP, and
 * then every figure on the page comes from the same list.
 */
$sg_rows = array();
$r = @$conn->query(
	"SELECT sr.id, sr.user_id, sr.score, sr.secs, sr.best_floor, sr.skulls,
	        sr.raids, sr.wardens, sr.created_at,
	        u.username, u.discord_id, u.avatar
	   FROM sarcophagus_runs sr
	   LEFT JOIN users u ON u.id = sr.user_id
	  ORDER BY sr.id ASC");
if ($r) while ($row = $r->fetch_assoc()) $sg_rows[] = $row;

$sg_total = count($sg_rows);
$sg_timed = array_values(array_filter($sg_rows, function ($x) { return (int) $x['secs'] > 0; }));

include 'header.php';
admin_chrome('sarcophagus');
?>
<?php include 'admin-css.php'; ?>
<style>
.sg-heads{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 16px}
.sg-heads>div{flex:1 1 170px;padding:12px 14px;background:#07111d;
  border:1px solid rgba(0,200,160,.18)}
.sg-heads span{display:block;font-size:.64rem;letter-spacing:.12em;
  text-transform:uppercase;color:#7e97aa}
.sg-heads b{display:block;margin:4px 0 2px;font-size:1.5rem;line-height:1;
  color:#00c8a0;font-variant-numeric:tabular-nums}
.sg-heads i{font-style:normal;font-size:.74rem;color:#7e97aa}
.adm-table td{font-variant-numeric:tabular-nums}
.sg-bar{display:block;height:3px;margin-top:4px;background:#00c8a0;opacity:.5;min-width:1px}
.sg-who{display:inline-flex;align-items:center;gap:6px;vertical-align:-6px}
.sg-who img{width:20px;height:20px;border-radius:50%;object-fit:cover;background:#07111d;
  border:1px solid rgba(0,200,160,.3)}
</style>

<h1 class="adm-h1">SARCOPHAGUS - TIME AT THE TABLE</h1>
<p class="adm-note">
  Every finished game records how long it took, and nothing has ever shown it.
  This is that column.
  &middot; <a href="leaderboards.php?filterby=sarcophagus">the board</a>
  &middot; <a href="admin-seraphim.php">the bonus room</a>
</p>

<?php if (!$sg_total): ?>
  <div class="adm-card"><p class="adm-note">No games have been saved yet.</p></div>
<?php else:
	$sg_secs   = array_map(function ($x) { return (int) $x['secs']; }, $sg_timed);
	$sg_scores = array_map(function ($x) { return (int) $x['score']; }, $sg_timed);
	$sg_sum    = array_sum($sg_secs);
	$sg_players = count(array_unique(array_map(function ($x) { return (int) $x['user_id']; }, $sg_rows)));
	$sg_medS   = sg_median($sg_secs);
	$sg_medP   = sg_median($sg_scores);
	$sg_long   = $sg_secs ? max($sg_secs) : 0;
?>
<div class="sg-heads">
  <div><span>Games saved</span><b><?php echo number_format($sg_total); ?></b>
       <i><?php echo number_format($sg_players); ?> player<?php echo $sg_players === 1 ? '' : 's'; ?></i></div>
  <div><span>Median game</span><b><?php echo sg_dur($sg_medS); ?></b>
       <i>middle of <?php echo number_format(count($sg_timed)); ?> timed</i></div>
  <div><span>Longest game</span><b><?php echo sg_dur($sg_long); ?></b></div>
  <div><span>Median score</span><b><?php echo number_format((int) $sg_medP); ?></b></div>
  <div><span>Total time played</span><b><?php echo sg_dur($sg_sum); ?></b>
       <i>across every saved game</i></div>
</div>

<div class="adm-card">
  <h4>Is a long game worth more because it is good, or because it is long?</h4>
  <p class="adm-note">
    <b>Points per minute is the column that answers it.</b> Flat down the table and
    length is simply length - a longer game scores more for the same reason a longer
    ruler measures more, and the lever is how long the game is allowed to run. Climbing
    down the table and the people playing longest are also playing better, and length is
    a symptom rather than the cause. Medians, so one outlier cannot move a row.
  </p>
  <?php
  $sg_buckets = array(
      array(0,    300,   'Under 5 min'),
      array(300,  600,   '5 - 10 min'),
      array(600,  1200,  '10 - 20 min'),
      array(1200, 1800,  '20 - 30 min'),
      array(1800, 2700,  '30 - 45 min'),
      array(2700, 3600,  '45 - 60 min'),
      array(3600, PHP_INT_MAX, 'Over an hour'),
  );
  $sg_b = array();
  foreach ($sg_buckets as $b) $sg_b[$b[2]] = array('n' => 0, 'score' => array(), 'ppm' => array());
  foreach ($sg_timed as $x) {
      $s = (int) $x['secs'];
      foreach ($sg_buckets as $b) {
          if ($s < $b[0] || $s >= $b[1]) continue;
          $sg_b[$b[2]]['n']++;
          $sg_b[$b[2]]['score'][] = (int) $x['score'];
          $sg_b[$b[2]]['ppm'][]   = (int) round((int) $x['score'] / ($s / 60));
          break;
      }
  }
  $sg_peak = 0;
  foreach ($sg_b as $b) if ($b['n'] > $sg_peak) $sg_peak = $b['n'];
  ?>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Game length</th><th>Games</th><th>Median score</th><th>Points per minute</th></tr>
    <?php foreach ($sg_b as $label => $b): if (!$b['n']) continue; ?>
      <tr>
        <td><?php echo htmlspecialchars($label); ?></td>
        <td><?php echo (int) $b['n']; ?>
            <i class="sg-bar" style="width:<?php
              echo $sg_peak ? round($b['n'] / $sg_peak * 100) : 0; ?>%"></i></td>
        <td><?php echo number_format((int) sg_median($b['score'])); ?></td>
        <td><b><?php echo number_format((int) sg_median($b['ppm'])); ?></b></td>
      </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>

<div class="adm-card">
  <h4>Week by week</h4>
  <p class="adm-note">
    Whether games really are getting longer, rather than whether they feel it. The week
    is Monday-to-Sunday by the row's own timestamp.
  </p>
  <?php
  $sg_w = array();
  foreach ($sg_timed as $x) {
      $t = strtotime((string) $x['created_at']);
      if (!$t) continue;
      $k = date('o-\WW', $t);
      if (!isset($sg_w[$k])) $sg_w[$k] = array('n' => 0, 'secs' => array(), 'score' => array(),
                                               'from' => date('j M', strtotime('monday this week', $t)));
      $sg_w[$k]['n']++;
      $sg_w[$k]['secs'][]  = (int) $x['secs'];
      $sg_w[$k]['score'][] = (int) $x['score'];
  }
  krsort($sg_w);
  ?>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Week of</th><th>Games</th><th>Median game</th><th>Longest</th><th>Median score</th></tr>
    <?php foreach (array_slice($sg_w, 0, 16, true) as $k => $w): ?>
      <tr>
        <td><?php echo htmlspecialchars($w['from']); ?></td>
        <td><?php echo (int) $w['n']; ?></td>
        <td><?php echo sg_dur(sg_median($w['secs'])); ?></td>
        <td><?php echo sg_dur(max($w['secs'])); ?></td>
        <td><?php echo number_format((int) sg_median($w['score'])); ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$sg_w): ?><tr><td colspan="5">Nothing timed yet.</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<div class="adm-card">
  <h4>The longest sittings</h4>
  <p class="adm-note">
    The fifteen longest single games. This is the list that says what a run can already
    become before anything is added to it.
  </p>
  <?php
  $sg_top = $sg_timed;
  usort($sg_top, function ($a, $b) { return (int) $b['secs'] - (int) $a['secs']; });
  $sg_top = array_slice($sg_top, 0, 15);
  ?>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Length</th><th>Player</th><th>Score</th><th>Per minute</th>
        <th>Wardens</th><th>Raids</th><th>When</th></tr>
    <?php foreach ($sg_top as $x):
      $mins = max(1 / 60, (int) $x['secs'] / 60); ?>
      <tr>
        <td><b><?php echo sg_dur($x['secs']); ?></b></td>
        <td><span class="sg-who"><img src="<?php
              echo htmlspecialchars(avatar_url((string) $x['discord_id'], (string) $x['avatar'], 64)); ?>"
              alt="" onerror="this.src='<?php echo htmlspecialchars(AVATAR_PLACEHOLDER); ?>'"><?php
              echo htmlspecialchars(trim((string) $x['username']) ?: 'gone'); ?></span></td>
        <td><?php echo number_format((int) $x['score']); ?></td>
        <td><?php echo number_format((int) round((int) $x['score'] / $mins)); ?></td>
        <td><?php echo (int) $x['wardens']; ?></td>
        <td><?php echo (int) $x['raids']; ?></td>
        <td><?php echo htmlspecialchars(date('j M, H:i', strtotime((string) $x['created_at']))); ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>

<div class="adm-card">
  <h4>Who has spent the most time down there</h4>
  <?php
  $sg_by = array();
  foreach ($sg_rows as $x) {
      $u = (int) $x['user_id'];
      if (!isset($sg_by[$u])) $sg_by[$u] = array('n' => 0, 'secs' => 0, 'best' => 0,
          'name' => trim((string) $x['username']) ?: 'gone',
          'did' => (string) $x['discord_id'], 'av' => (string) $x['avatar']);
      $sg_by[$u]['n']++;
      $sg_by[$u]['secs'] += (int) $x['secs'];
      if ((int) $x['score'] > $sg_by[$u]['best']) $sg_by[$u]['best'] = (int) $x['score'];
  }
  uasort($sg_by, function ($a, $b) { return $b['secs'] - $a['secs']; });
  ?>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Player</th><th>Time played</th><th>Games</th><th>Average game</th><th>Best score</th></tr>
    <?php foreach (array_slice($sg_by, 0, 20, true) as $u): ?>
      <tr>
        <td><span class="sg-who"><img src="<?php
              echo htmlspecialchars(avatar_url($u['did'], $u['av'], 64)); ?>" alt=""
              onerror="this.src='<?php echo htmlspecialchars(AVATAR_PLACEHOLDER); ?>'"><?php
              echo htmlspecialchars($u['name']); ?></span></td>
        <td><b><?php echo sg_dur($u['secs']); ?></b></td>
        <td><?php echo (int) $u['n']; ?></td>
        <td><?php echo sg_dur($u['n'] ? round($u['secs'] / $u['n']) : 0); ?></td>
        <td><?php echo number_format($u['best']); ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>
<?php endif; ?>
</html>
