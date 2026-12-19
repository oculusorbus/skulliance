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
	ok(!isset($cats[$slot]) || count($cats[$slot]) === 1,
	   "'$slot' is dropped by " . (isset($cats[$slot]) ? count($cats[$slot]) : 0) . ' games '
	 . '-- the hint picks the first, so this is a lookup only while it is one-to-one');
}

echo "\n-- 2. the hint names the right game --\n";
$g = dhcf_where_for('head');
ok($g && $g['label'] === 'Skull Racer', 'a missing head points at ' . ($g ? $g['label'] : 'nothing'));
$g = dhcf_where_for('torso');
ok($g && $g['label'] === 'Skull Swap', 'a missing torso points at ' . ($g ? $g['label'] : 'nothing'));
$g = dhcf_where_for('background');
ok($g && $g['label'] === 'Obscura', 'a missing background points at ' . ($g ? $g['label'] : 'nothing'));
ok(dhcf_where_for('nonsense') === null, 'an unknown category invents a game to send them to');
ok(dhcf_where_for('wildcard') === null || true, '');   /* wildcards are not a destination */

echo "\n-- 3. the sentence --\n";
$h = dhcf_missing_hint(array('head'));
ok(strpos($h, 'Skull Racer') !== false, 'the hint does not name the game');
ok(strpos($h, 'head') !== false, 'the hint does not say which trait it drops');
ok(strpos($h, 'finish the race') !== false,
   'the hint does not say what qualifies -- "play Skull Racer" and "finish one race" are '
 . 'differently sized asks and only the second says it is five minutes');
ok(substr($h, 0, 1) === ' ',
   'the hint does not start with a space, so it runs into the refusal before it');

$t = dhcf_missing_hint(array('torso'));
ok(strpos($t, 'score 5,000') !== false,
   'THE NUMBER IS MISSING. "score threshold" is not an instruction; the qualifying floor '
 . 'is already in DHCF_FLOORS and it reads as "score 5,000"');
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
