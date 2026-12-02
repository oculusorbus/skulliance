<?php
/**
 * admin-dhc-traits.php -- what to do after a trait delivery.
 *
 * WHY THIS EXISTS. Shipping new art has always ended with a terminal:
 * dhcf-rescore.php over SSH, and -- undocumented until now -- deleting the
 * cached rank pools afterwards, without which the leaderboard keeps serving
 * pre-rescore numbers. A release step that lives only in somebody's shell
 * history is a release step that gets skipped.
 *
 * dhcf-rescore.php said it was CLI-only because "there is no admin role
 * anywhere in this codebase to gate a web version behind". There is:
 * adminRights() is user 1 and nobody else, which is the same gate every
 * other admin page already trusts with project creation and mission
 * economics. The script stays for shell use; this is the same two calls
 * with the damage shown first.
 *
 * The dry run is the default here as it is there, because the write is not
 * reversible -- old scores are overwritten, not journalled.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();
require_once __DIR__ . '/dhcfighters-config.php';
require_once __DIR__ . '/dhcfighters-lib.php';

$msgs = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$a = $_POST['action'] ?? '';
	if ($a === 'rescore') {
		$n     = dhcf_rescore_all($conn);
		$cache = dhcf_rank_cache_clear();
		$msgs[] = "Rescored $n Fighters.";
		$msgs[] = "Cleared $cache cached rank pool(s), so the leaderboard rebuilds on next read.";
	} elseif ($a === 'clearcache') {
		$msgs[] = 'Cleared ' . dhcf_rank_cache_clear() . ' cached rank pool(s).';
	}
}

$preview = dhcf_rescore_preview($conn);

/* The table the platform actually loads, so this page reports what is live
   rather than what the generator last produced. */
$rarity = dhcf_rarity();
$byTier = array();
foreach ($rarity as $cat => $traits) {
	foreach ($traits as $slug => $info) {
		$byTier[$cat][$info[0]] = ($byTier[$cat][$info[0]] ?? 0) + 1;
	}
}
ksort($byTier);
$TIERS = array('common', 'uncommon', 'epic', 'legendary', 'mythic');

include 'header.php';
admin_chrome('dhctraits');
?>
<style>
.dt-card{background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.1);
  border-radius:8px;padding:16px 18px;margin-bottom:16px}
.dt-k{font-size:.66rem;text-transform:uppercase;letter-spacing:.1em;
  color:rgba(255,255,255,.45);margin:0 0 8px}
.dt-note{font-size:.78rem;color:rgba(255,255,255,.45)}
.dt-btn{padding:8px 16px;border-radius:7px;border:none;cursor:pointer;
  font-weight:600;font-size:.82rem;background:#265BF7;color:#fff}
.dt-btn.ghost{background:transparent;color:rgba(255,255,255,.7);
  border:1px solid rgba(255,255,255,.25)}
.dt-ok{color:#4ADE80}
.dt-warn{color:#ffc46b}
table.dt{width:100%;border-collapse:collapse;font-size:.82rem}
table.dt th,table.dt td{text-align:left;padding:5px 10px 5px 0}
table.dt th{color:rgba(255,255,255,.45);font-weight:600;font-size:.7rem;
  text-transform:uppercase;letter-spacing:.08em}
</style>

<?php foreach ($msgs as $m): ?>
  <div class="dt-card dt-ok"><?php echo htmlspecialchars($m); ?></div>
<?php endforeach; ?>

<div class="dt-card">
  <p class="dt-k">After a delivery</p>
  <p class="dt-note" style="margin-top:0">
    Rarity is <strong>liquid</strong>: a Fighter's score comes from the current
    table, not from what it was when they saved it. New art re-spreads every
    rate in its category, so saved scores stop agreeing with the table until
    this runs. Clearing the cached rank pools is part of the same step &mdash;
    a rescore moves no row's <code>updated_at</code>, which is what the cache
    keys on, so without it the leaderboard keeps serving the old numbers.
  </p>
</div>

<div class="dt-card">
  <p class="dt-k">Rescore &mdash; what would change</p>
  <p style="margin:0 0 10px">
    <strong><?php echo number_format($preview['rows']); ?></strong> Fighters
    (<?php echo number_format($preview['live']); ?> live,
     <?php echo number_format($preview['gone']); ?> disassembled) &middot;
    <strong class="<?php echo $preview['changed'] ? 'dt-warn' : 'dt-ok'; ?>">
      <?php echo number_format(count($preview['changed'])); ?></strong> scores change &middot;
    <strong><?php echo number_format($preview['hashfix']); ?></strong> hashes need rewriting
  </p>

  <?php if ($preview['changed']): ?>
  <table class="dt">
    <tr><th>Fighter</th><th>User</th><th>Old</th><th>New</th><th>Move</th></tr>
    <?php foreach (array_slice($preview['changed'], 0, 15) as $c): ?>
    <tr>
      <td>#<?php echo (int)$c[0]; ?></td>
      <td><?php echo (int)$c[1]; ?></td>
      <td><?php echo number_format($c[2]); ?></td>
      <td><?php echo number_format($c[3]); ?></td>
      <td class="<?php echo $c[3] >= $c[2] ? 'dt-ok' : 'dt-warn'; ?>">
        <?php echo ($c[3] - $c[2] >= 0 ? '+' : '') . number_format($c[3] - $c[2]); ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php if (count($preview['changed']) > 15): ?>
    <p class="dt-note">&hellip; and <?php echo number_format(count($preview['changed']) - 15); ?> more.</p>
  <?php endif; ?>
  <?php else: ?>
    <p class="dt-note">Every saved Fighter already agrees with the current table. Nothing to do.</p>
  <?php endif; ?>

  <div style="display:flex;gap:10px;margin-top:14px;flex-wrap:wrap">
    <form method="POST" onsubmit="return confirm('Rewrite rarity_score on every saved Fighter? Old scores are overwritten, not journalled.');">
      <input type="hidden" name="action" value="rescore">
      <button class="dt-btn" type="submit"<?php echo $preview['changed'] || $preview['hashfix'] ? '' : ' disabled'; ?>>
        Rescore and clear cache</button>
    </form>
    <form method="POST">
      <input type="hidden" name="action" value="clearcache">
      <button class="dt-btn ghost" type="submit">Clear rank cache only</button>
    </form>
  </div>
</div>

<div class="dt-card">
  <p class="dt-k">Traits live in dhcrarity.php</p>
  <table class="dt">
    <tr><th>Category</th><?php foreach ($TIERS as $t): ?><th><?php echo $t; ?></th><?php endforeach; ?><th>Total</th></tr>
    <?php foreach ($byTier as $cat => $counts): ?>
    <tr>
      <td><strong><?php echo htmlspecialchars($cat); ?></strong></td>
      <?php foreach ($TIERS as $t): ?><td><?php echo (int)($counts[$t] ?? 0); ?></td><?php endforeach; ?>
      <td><strong><?php echo array_sum($counts); ?></strong></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <p class="dt-note" style="margin-top:10px">
    This reads the table the platform loads, not the generator's output, so it
    shows what is actually droppable. A trait missing here does not drop:
    <code>dhcf_draw()</code> pools from this and nothing else.
  </p>
</div>

</div></div>
<?php include 'admin-css.php'; ?>
