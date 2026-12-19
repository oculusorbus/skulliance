<?php
/**
 * admin-realms.php -- do realms get used, or just built?
 *
 * THE WORRY, in the owner's words: "players that setup realms will just
 * a) abandon them b) focus only on location upgrades c) completely miss
 * that there's raid capability because it's such a tiny menu item."
 *
 * All three are answerable from data the platform already stores and none
 * of them had ever been asked. This page asks them.
 *
 * THE ONE NUMBER IS "STUCK". Realms whose owner is still active -- seen in
 * the last week -- and who has still never raided. A realm that went quiet
 * because its owner left is an onboarding problem and not this page's
 * business; a realm whose owner is here every week and has never found the
 * Attack panel is a navigation problem, and that is the one worth acting
 * on. Separating them is the whole point, because the fixes are nothing
 * alike.
 *
 * READ ONLY. Three queries and no writes, so it can be opened while
 * something is going wrong without being another thing that might.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();
require_once __DIR__ . '/lib/realm-health-lib.php';

$rh_rows = rh_rows($conn);
$rh_sum  = rh_summary($rh_rows);
/* Worst first: the longest-quiet, then the ones that never raided. */
usort($rh_rows, function ($a, $b) {
	$ar = $a['stage'] === 'raided' ? 1 : 0;
	$br = $b['stage'] === 'raided' ? 1 : 0;
	if ($ar !== $br) return $ar <=> $br;
	$ad = $a['days'] === null ? PHP_INT_MAX : $a['days'];
	$bd = $b['days'] === null ? PHP_INT_MAX : $b['days'];
	return $bd <=> $ad;
});

include 'header.php';
admin_chrome('realms');
?>
<?php include 'admin-css.php'; ?>
<div class="rh-wrap">
  <h1>Realms</h1>
  <p class="rh-why">Whether realms get used or just built. A realm that went quiet because
  its owner left is an onboarding problem; one whose owner is here every week and has never
  raided is a <b>navigation</b> problem. Only the second is fixable from the Realms page.</p>

  <?php if (!$rh_rows): ?>
    <p class="rh-msg">No rows. Either there are no active realms, or the activity table is
    not there yet - this reads last-seen from it.</p>
  <?php else: ?>

  <div class="rh-bar">
    <div class="rh-stat"><b><?php echo number_format($rh_sum['total']); ?></b><span>realms</span></div>
    <div class="rh-stat"><b><?php echo number_format($rh_sum['by_stage']['raided']); ?></b><span>have raided</span></div>
    <div class="rh-stat"><b><?php echo number_format($rh_sum['by_stage']['upgraded']); ?></b><span>upgraded, never raided</span></div>
    <div class="rh-stat"><b><?php echo number_format($rh_sum['by_stage']['built']); ?></b><span>built, nothing since</span></div>
  </div>

  <div class="rh-head"><?php echo number_format($rh_sum['stuck']); ?> of
    <?php echo number_format($rh_sum['active']); ?> still-active owners have never raided
    &mdash; <?php echo $rh_sum['stuck_pct']; ?>%</div>
  <p class="rh-why">That is the figure the Attack panel is accountable for. The rest of the
  realms below belong to people who are not here at the moment, which no amount of
  rearranging the Realms page will change.</p>

  <p class="rh-sect">Owners, by when they were last seen anywhere on the platform</p>
  <p class="rh-why">The activity wall only keeps 120 days, so the last column is
  <b>everybody quieter than that</b> - it cannot tell somebody who left a year ago from
  somebody who never did anything at all, and it should not pretend to.</p>
  <div class="rh-bar">
    <?php foreach (rh_bucket_order() as $b): ?>
      <div class="rh-stat"><b><?php echo number_format($rh_sum['by_bucket'][$b]); ?></b><span><?php
        echo htmlspecialchars($b); ?></span></div>
    <?php endforeach; ?>
  </div>

  <p class="rh-sect">Every realm, the ones that have never raided first</p>
  <div class="rh-tablewrap">
  <table class="rh-t">
    <thead><tr><th>Realm</th><th>Owner</th><th>Levels</th><th>Raids</th><th>Last seen</th></tr></thead>
    <tbody>
    <?php foreach (array_slice($rh_rows, 0, 300) as $r): ?>
      <tr class="<?php echo $r['stage'] === 'raided' ? '' : 'rh-stuck'; ?>">
        <td><?php echo htmlspecialchars($r['realm'], ENT_QUOTES, 'UTF-8'); ?></td>
        <td><?php echo htmlspecialchars($r['who'], ENT_QUOTES, 'UTF-8'); ?></td>
        <td class="rh-n"><?php echo number_format($r['levels']); ?></td>
        <td class="rh-n"><?php echo number_format($r['raids']); ?></td>
        <td><?php echo $r['days'] === null ? '120d+'
              : ($r['days'] <= 1 ? 'today' : number_format($r['days']) . 'd ago'); ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if (count($rh_rows) > 300): ?>
    <p class="rh-why">Showing 300 of <?php echo number_format(count($rh_rows)); ?>.</p>
  <?php endif; ?>
  <?php endif; ?>
</div>
<style>
.rh-wrap { text-align:left; padding:0 0 24px }
.rh-wrap h1 { text-align:left }
.rh-why,.rh-msg { text-align:left; max-width:none; color:#9bb3c2; font-size:.88rem;
  line-height:1.6; margin:0 0 14px }
.rh-msg { background:#2a1115; border:1px solid #5e1f28; border-radius:4px; padding:10px 12px;
  color:#e08894 }
.rh-bar { display:flex; flex-wrap:wrap; gap:10px; margin:0 0 16px }
.rh-stat { flex:1 1 130px; background:#0a1929; border:1px solid #1b3346; border-radius:4px;
  padding:12px 14px }
.rh-stat b { display:block; font-size:1.5rem; color:#e8f1f6; line-height:1.1;
  font-variant-numeric:tabular-nums }
.rh-stat span { font-size:.68rem; letter-spacing:.08em; text-transform:uppercase; color:#5a7888 }
.rh-head { background:#0a1929; border:1px solid #1b3346; border-left:3px solid #e6a449;
  border-radius:4px; padding:12px 14px; margin:0 0 10px; color:#e8f1f6; font-size:1.05rem }
.rh-sect { font-size:.7rem; letter-spacing:.1em; text-transform:uppercase; color:#5f7d90;
  margin:24px 0 10px; border-bottom:1px solid rgba(255,255,255,.1); padding-bottom:6px;
  text-align:left }
/* The table is the one thing allowed to be wider than the phone. */
.rh-tablewrap { overflow-x:auto }
.rh-t { width:100%; border-collapse:collapse; font-size:.84rem }
.rh-t th { text-align:left; color:#5a7888; font-size:.66rem; letter-spacing:.09em;
  text-transform:uppercase; padding:7px 9px; border-bottom:1px solid #1b3346 }
.rh-t td { padding:7px 9px; border-bottom:1px solid #11253a; color:#c3d3dd }
.rh-t .rh-n { text-align:right; font-variant-numeric:tabular-nums }
.rh-t tr.rh-stuck td { color:#e8c89a }
</style>
