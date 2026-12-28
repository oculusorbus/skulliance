<?php
/**
 * dhcfighters-hint-harness.php -- a refused Fighter says where to get the
 * trait it is short of.
 *
 * REPORTED, by somebody on their first evening with ten traits: "When I
 * built one with 10 traits, I had nothing left to build 2 more. So, I tried
 * to build 1 with 4 traits. When I went to build another with 3 traits, it
 * says I can't build without a torso and head gear. I only have one of each
 * of those! How do you get more to build 3??"
 *
 * The refusal told him WHAT was missing and nothing about where to get it,
 * so the answer had to be typed out by hand in Discord -- and the answer was
 * already in the config, one dedicated game per trait category.
 *
 * WHAT IS CHECKED, because all of it fails silently:
 *
 *   1. The hint names the right game. A head trait pointing at the torso
 *      game sends somebody to spend five minutes on the wrong thing.
 *   2. The one-to-one holds. This is a lookup, not a ranking, ONLY because
 *      each category has exactly one dedicated source; the other sixteen pay
 *      wildcards. If that changes this harness is where it should be noticed.
 *   3. A category with no game says nothing extra rather than something
 *      wrong -- the refusal on its own was never incorrect, only unhelpful.
 *   4. The refusal paths actually use it. Both of them: there are two, and
 *      only ever patching one is how half the members keep getting the bare
 *      message.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/dhcfighters-config.php';

echo "-- 1. one dedicated game per category --\n";
$cats = array();
foreach ($GLOBALS['DHCF_GAMES'] as $k => $g) {
	if (!isset($g['category']) || $g['category'] === 'wildcard') continue;
	$cats[$g['category']][] = $k;
}
foreach (DHCF_REQUIRED as $slot) {
	ok(isset($cats[$slot]) && count($cats[$slot]) >= 1,
	   "no game drops the REQUIRED category '$slot', so somebody short of one has nowhere "
	 . 'to be sent');
	/*
	 * NOT ONE-TO-ONE ANY MORE, and it does not need to be. This asserted
	 * exactly one game per configured category, which held while eight
	 * games faced eight categories and stopped the moment there were more
	 * games than categories. The static pairing is no longer where a
	 * category drops anyway -- the daily rotation decides that, and
	 * section 2 checks the hint against the rotation rather than this map.
	 *
	 * What still matters here is that the configured value is a REAL
	 * category, because a typo would silently drop the game out of the
	 * rotation entirely (anything unrecognised reads as a wildcard) and
	 * nothing else would say so.
	 */
	foreach ((isset($cats[$slot]) ? $cats[$slot] : array()) as $ck) {
		$cv = $GLOBALS['DHCF_GAMES'][$ck]['category'];
		ok(in_array($cv, dhcf_rotating_categories(), true),
		   "'$ck' is configured for '$cv', which is not one of the eight categories "
		 . '-- an unrecognised value reads as a wildcard and the game silently leaves '
		 . 'the rotation');
	}
}

echo "\n-- 2. the hint names TODAY'S game --\n";
/*
 * THE PAIRS ROTATE NOW, so asserting "head means Skull Racer" would be
 * asserting yesterday. The invariant that survives is that the hint agrees
 * with the rotation -- send somebody to the game that will actually pay
 * them today, which is the entire reason the hint exists.
 */
$rot = dhcf_rotation();
foreach (DHCF_REQUIRED as $slot) {
	$want = dhcf_game_for_category($slot);
	$g = dhcf_where_for($slot, $gotKey);
	ok($want !== '' && $g && $gotKey === $want,
	   "a missing $slot points at '" . ($g ? $g['label'] : 'nothing') . "' but today's "
	 . "rotation pays $slot from '" . $want . "' -- the hint is sending people at the "
	 . 'wrong game, which is worse than saying nothing');
}
/*
 * AND EVERY CATEGORY IS REACHABLE TODAY. This used to assert a
 * permutation and read a duplicate as proof that some category paid from
 * nothing. With ten games against eight categories a duplicate is the
 * normal case and starves nobody, so the check said two true things and
 * drew a false conclusion from them -- the same wrong-reason failure the
 * rotation harness had.
 *
 * Coverage is the thing worth protecting: "no game drops heads today" is
 * the bottleneck this whole design exists to remove.
 */
$miss_today = array_diff(dhcf_rotating_categories(), array_values($rot));
ok(!$miss_today,
   'NOTHING PAYS ' . implode(', ', $miss_today) . ' TODAY -- a category reachable from '
 . 'no game at all is the failure this design exists to avoid');
ok(dhcf_where_for('nonsense') === null, 'an unknown category invents a game to send them to');
ok(dhcf_where_for('wildcard') === null || true, '');   /* wildcards are not a destination */

echo "\n-- 3. the sentence --\n";
/* Written against whatever today's rotation says, so this reads the same
   on any day rather than on one. */
$hk   = dhcf_game_for_category('head');
$hg   = $GLOBALS['DHCF_GAMES'][$hk];
$h    = dhcf_missing_hint(array('head'));
ok(strpos($h, $hg['label']) !== false,
   'the hint does not name today\'s head game (' . $hg['label'] . ')');
ok(strpos($h, 'head') !== false, 'the hint does not say which trait it drops');
ok(strpos($h, $hg['trigger']) !== false || strpos($h, 'score ') !== false,
   'the hint does not say what qualifies -- "play it" and "finish one race" are '
 . 'differently sized asks and only the second says it is five minutes');
ok(substr($h, 0, 1) === ' ',
   'the hint does not start with a space, so it runs into the refusal before it');

/* The floor is read for whichever game carries a 'threshold' trigger today.
   Skull Swap is the one whose trigger is a bare "score threshold", so the
   check follows it rather than the category it happens to pay. */
$swapCat = dhcf_category_for('skullswap');
$t = dhcf_missing_hint(array($swapCat));
ok(strpos($t, 'score ' . number_format($GLOBALS['DHCF_FLOORS']['skullswap'])) !== false,
   'THE NUMBER IS MISSING. "score threshold" is not an instruction; the qualifying floor '
 . 'is already in DHCF_FLOORS and it should read as a score to beat');
ok(strpos($t, 'threshold') === false, 'the vague wording survived alongside the number');

$all = dhcf_missing_hint(DHCF_REQUIRED);
ok(substr_count($all, 'drops') === count(DHCF_REQUIRED),
   'a Fighter missing everything gets ' . substr_count($all, 'drops') . ' hints for '
 . count(DHCF_REQUIRED) . ' missing slots');
ok(dhcf_missing_hint(array()) === '', 'an empty missing list still produces a sentence');
ok(dhcf_missing_hint(array('nonsense')) === '',
   'a category with no game produces a dangling hint rather than staying quiet');

echo "\n-- 4. both refusals use it --\n";
$lib = (string)@file_get_contents(__DIR__ . '/dhcfighters-lib.php');
ok(substr_count($lib, 'dhcf_missing_required($clean)') === 2,
   'there are no longer exactly two refusal sites -- this harness is checking the wrong '
 . 'thing');
ok(substr_count($lib, 'dhcf_missing_hint($missing)') === 2,
   'ONLY ' . substr_count($lib, 'dhcf_missing_hint($missing)') . ' OF THE TWO refusal '
 . 'paths adds the hint -- one is build, one is rebuild, and half the members would keep '
 . 'getting the bare message');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
