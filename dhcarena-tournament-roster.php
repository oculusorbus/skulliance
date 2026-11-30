<?php
/**
 * dhcarena-tournament-roster.php -- who is in, with faces.
 *
 * Drawn on the player page and on the admin page, from one file: the
 * two already build $people and $confirmed the same way, and a second
 * copy of this markup would drift from the first the way the rival
 * card drifted from the standout row.
 *
 * Set before including:
 *
 *     $tnr_people    = array(user_id => array(username, discord_id, avatar, seed));
 *     $tnr_confirmed = array(user_id, ...);
 *     include 'dhcarena-tournament-roster.php';
 *
 * SCOPED, WITH A FALLBACK ON EVERY TOKEN, because the Arena pages
 * declare --ochre and the admin page does not. Same rule as
 * dhcarena-tournament-promo.php and dhc-nav.php.
 */
require_once __DIR__ . '/avatar-lib.php';
if (!isset($tnr_people))    $tnr_people    = array();
if (!isset($tnr_confirmed)) $tnr_confirmed = array();

$tnr_yes = array(); $tnr_no = array();
foreach ($tnr_people as $tnr_id => $tnr_p) {
	if (in_array((int)$tnr_id, array_map('intval', $tnr_confirmed), true)) $tnr_yes[] = $tnr_p;
	else                                                                   $tnr_no[]  = $tnr_p;
}
/* Seeded order once the bracket is drawn, alphabetical before it --
   seed is 0 for everybody until dhcat_start() runs, and a list that
   looks ordered but is not is worse than one that is plainly not. */
$tnr_sort = function (&$a) {
	usort($a, function ($x, $y) {
		$sx = (int)($x['seed'] ?? 0); $sy = (int)($y['seed'] ?? 0);
		if ($sx > 0 && $sy > 0 && $sx !== $sy) return $sx - $sy;
		if (($sx > 0) !== ($sy > 0)) return $sx > 0 ? -1 : 1;
		return strcasecmp((string)($x['username'] ?? ''), (string)($y['username'] ?? ''));
	});
};
$tnr_sort($tnr_yes); $tnr_sort($tnr_no);

if (!defined('TNR_CSS_DONE')):
	define('TNR_CSS_DONE', 1);
?>
<style>
.tnr-k{font-size:9.5px;letter-spacing:.12em;text-transform:uppercase;
  color:var(--dim,#7a9eb0);margin:0 0 8px}
.tnr-list{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 4px;padding:0;list-style:none}
.tnr-p{display:flex;align-items:center;gap:7px;padding:5px 10px 5px 5px;
  border:1px solid var(--line,#1b3346);border-radius:3px;
  background:var(--panel2,#0d1e2e);min-width:0}
.tnr-p img{width:22px;height:22px;border-radius:50%;flex:0 0 auto;display:block}
.tnr-p .n{font-size:12px;color:var(--bone,#e8eaed);overflow:hidden;
  text-overflow:ellipsis;white-space:nowrap;max-width:15ch}
.tnr-p .s{font-size:9.5px;letter-spacing:.08em;color:var(--ochre,#00c8a0);
  font-variant-numeric:tabular-nums;flex:0 0 auto}
.tnr-p.yes{border-color:rgba(0,200,160,.45)}
/* Dimmed, not hidden: on the admin page these are the people to chase,
   and on the player page they are who is still deciding. */
.tnr-p.no{opacity:.5;border-style:dashed}
.tnr-none{font-size:11.5px;color:var(--dim,#7a9eb0);margin:0}
</style>
<?php endif; ?>
<div class="tnr">
	<p class="tnr-k">Confirmed (<?php echo count($tnr_yes); ?>)</p>
	<?php if (!$tnr_yes): ?>
		<p class="tnr-none">Nobody has confirmed yet.</p>
	<?php else: ?>
		<ul class="tnr-list">
		<?php foreach ($tnr_yes as $tnr_p): ?>
			<li class="tnr-p yes">
				<img loading="lazy" alt="" onerror="this.remove()"
				     src="<?php echo htmlspecialchars((!empty($tnr_p['discord_id']) && !empty($tnr_p['avatar']))
					? avatar_url($tnr_p['discord_id'], $tnr_p['avatar']) : 'icons/skull.png'); ?>">
				<span class="n"><?php echo htmlspecialchars((string)($tnr_p['username'] ?? 'Unknown')); ?></span>
				<?php if ((int)($tnr_p['seed'] ?? 0) > 0): ?>
					<span class="s">#<?php echo (int)$tnr_p['seed']; ?></span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ($tnr_no): ?>
		<p class="tnr-k" style="margin-top:12px">Invited, not confirmed (<?php echo count($tnr_no); ?>)</p>
		<ul class="tnr-list">
		<?php foreach ($tnr_no as $tnr_p): ?>
			<li class="tnr-p no">
				<img loading="lazy" alt="" onerror="this.remove()"
				     src="<?php echo htmlspecialchars((!empty($tnr_p['discord_id']) && !empty($tnr_p['avatar']))
					? avatar_url($tnr_p['discord_id'], $tnr_p['avatar']) : 'icons/skull.png'); ?>">
				<span class="n"><?php echo htmlspecialchars((string)($tnr_p['username'] ?? 'Unknown')); ?></span>
			</li>
		<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
