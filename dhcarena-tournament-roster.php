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
 *     $tnr_people    = array(user_id => array(username, discord_id, avatar, ...));
 *     $tnr_confirmed = array(user_id, ...);   // optional: splits the list
 *     $tnr_label     = 'In the pool';          // used when there is no split
 *     $tnr_badge     = 'seed' | '';
 *     include 'dhcarena-tournament-roster.php';
 *
 * WITH $tnr_confirmed it draws two groups, the confirmed and the ones
 * still to answer. Without it, one group under $tnr_label -- which is
 * what the enrolment pool needs, because a pool has no second state:
 * dhcat_pool() only ever returns people who are in it.
 *
 * SCOPED, WITH A FALLBACK ON EVERY TOKEN, because the Arena pages
 * declare --ochre and the admin page does not. Same rule as
 * dhcarena-tournament-promo.php and dhc-nav.php.
 */
require_once __DIR__ . '/avatar-lib.php';
if (!isset($tnr_people)) $tnr_people = array();
if (!isset($tnr_label))  $tnr_label  = 'In the pool';
if (!isset($tnr_badge))  $tnr_badge  = 'seed';
/* null, not array(): an empty array of confirmations is a real state
   -- a tournament where nobody has answered yet -- and must not read
   the same as "this list has no second group at all". */
$tnr_split = isset($tnr_confirmed) && is_array($tnr_confirmed);
/* Initialised unconditionally, not only when there is no split: a
   caller that sets $tnr_confirmed to something that is not an array
   used to reach array_map() with it and take the page down with a
   TypeError. A roster is decoration; it does not get to kill a page. */
if (!isset($tnr_confirmed) || !is_array($tnr_confirmed)) $tnr_confirmed = array();

$tnr_yes = array(); $tnr_no = array();
foreach ($tnr_people as $tnr_id => $tnr_p) {
	if (!$tnr_split
	    || in_array((int)$tnr_id, array_map('intval', $tnr_confirmed), true)) $tnr_yes[] = $tnr_p;
	else                                                                      $tnr_no[]  = $tnr_p;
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
	<p class="tnr-k"><?php echo htmlspecialchars($tnr_split ? 'Confirmed' : $tnr_label);
		?> (<?php echo count($tnr_yes); ?>)</p>
	<?php if (!$tnr_yes): ?>
		<p class="tnr-none"><?php echo $tnr_split
			? 'Nobody has confirmed yet.' : 'Nobody is in the pool yet.'; ?></p>
	<?php else: ?>
		<ul class="tnr-list">
		<?php foreach ($tnr_yes as $tnr_p): ?>
			<li class="tnr-p yes">
				<img loading="lazy" alt="" onerror="this.remove()"
				     src="<?php echo htmlspecialchars((!empty($tnr_p['discord_id']) && !empty($tnr_p['avatar']))
					? avatar_url($tnr_p['discord_id'], $tnr_p['avatar']) : 'icons/skull.png'); ?>">
				<span class="n"><?php echo htmlspecialchars((string)($tnr_p['username'] ?? 'Unknown')); ?></span>
				<?php /* NO FIGHTER COUNT. It shipped on the pool list as a bare
				         "inguada 6" and the first thing asked was what the 6 meant.
				         Labelling it was the obvious fix and the wrong one: everybody
				         in the pool is already past the Crew requirement, so the
				         number answers a question nobody has. The seed stays because
				         it only exists once a bracket is drawn, where the order is
				         the point. */ ?>
				<?php if ($tnr_badge === 'seed' && (int)($tnr_p['seed'] ?? 0) > 0): ?>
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
<?php
/*
 * THE INPUTS ARE CONSUMED.
 *
 * A page includes this twice -- once for the confirmed list and once
 * for the pool -- and these are plain globals, so $tnr_confirmed set
 * by the first include was still set for the second and silently put
 * the pool into split mode. Every include declares its own.
 */
unset($tnr_people, $tnr_confirmed, $tnr_label, $tnr_badge,
      $tnr_split, $tnr_yes, $tnr_no, $tnr_sort, $tnr_p, $tnr_id);
?>

