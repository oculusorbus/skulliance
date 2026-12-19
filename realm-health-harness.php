<?php
/**
 * realm-health-harness.php -- the Realms page tells a navigation problem
 * apart from an onboarding one.
 *
 * THE WORRY IT MEASURES, in the owner's words: "players that setup realms
 * will just a) abandon them b) focus only on location upgrades c)
 * completely miss that there's raid capability because it's such a tiny
 * menu item."
 *
 * THE DISTINCTION IS THE WHOLE PAGE. A realm that never raided because its
 * owner stopped playing is (a), and no amount of rearranging the Realms
 * page fixes it. A realm whose owner is here every week and has still
 * never raided is (c), and that is the one the Attack panel is accountable
 * for. Conflating them produces a big frightening number that nothing can
 * act on -- which is worse than not measuring, because it would get acted
 * on anyway.
 *
 * The classifiers are pure, so they are run rather than read.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/lib/realm-health-lib.php';

echo "-- 1. what stage a realm has reached --\n";
ok(rh_stage(1, 0)  === 'raided',   'a realm that raided is not counted as having raided');
ok(rh_stage(9, 50) === 'raided',   'raiding is outranked by having levels');
ok(rh_stage(0, 4)  === 'upgraded', 'a realm with levels and no raids is not the (b) case');
ok(rh_stage(0, 0)  === 'built',    'an untouched realm is not counted as untouched');
ok(rh_stage('2', '0') === 'raided', 'string counts out of the database are not cast');

echo "\n-- 2. how long since the owner was seen --\n";
ok(rh_bucket(0) === 'today' && rh_bucket(1) === 'today', 'today is not today');
ok(rh_bucket(2) === 'this week' && rh_bucket(7) === 'this week', 'a week is not a week');
ok(rh_bucket(8) === 'this month' && rh_bucket(30) === 'this month', 'a month is not a month');
ok(rh_bucket(31) === 'gone quiet', '31 days is not quiet');
ok(rh_bucket(null) === 'over 120 days',
   'THE LAST BUCKET CLAIMS MORE THAN THE DATA KNOWS. The activity wall is pruned at 120 '
 . 'days, so an owner quiet for longer is indistinguishable from one who never did '
 . 'anything -- the first run reported 36 of 68 realms as "never seen" and several of '
 . 'those owners have hundreds of raids. The label must say what it can actually tell');
ok(in_array(rh_bucket(null), rh_bucket_order(), true)
   && count(rh_bucket_order()) === 5,
   'the bucket list and the bucket function disagree, so a bucket renders with no column');

echo "\n-- 3. the figure the Attack panel is accountable for --\n";
$rows = array(
	/* active and raiding -- fine */
	array('stage' => 'raided',   'days' => 0,    'bucket' => rh_bucket(0)),
	array('stage' => 'raided',   'days' => 5,    'bucket' => rh_bucket(5)),
	/* ACTIVE and never raided -- this is the number */
	array('stage' => 'upgraded', 'days' => 1,    'bucket' => rh_bucket(1)),
	array('stage' => 'built',    'days' => 6,    'bucket' => rh_bucket(6)),
	/* ON THE FAR SIDE OF THE LINE. Three weeks quiet is not "still here",
	   and without a row in this gap widening the active window from a week
	   to a month changes no count and no check notices. */
	array('stage' => 'upgraded', 'days' => 20,   'bucket' => rh_bucket(20)),
	/* gone -- not the Realms page's problem */
	array('stage' => 'upgraded', 'days' => 60,   'bucket' => rh_bucket(60)),
	array('stage' => 'built',    'days' => null, 'bucket' => rh_bucket(null)),
);
$s = rh_summary($rows);
ok($s['total'] === 7, 'the total is ' . $s['total'] . ', not 7');
ok($s['active'] === 4, 'still-active owners counted as ' . $s['active'] . ', not 4');
ok($s['stuck'] === 2,
   'STUCK COUNTED AS ' . $s['stuck'] . ', NOT 2. It must be owners who are still around '
 . 'AND have never raided -- counting the ones who left makes a number nothing can act on');
ok($s['stuck_pct'] === 50.0, 'the percentage is of ACTIVE owners, not of all realms: got '
 . $s['stuck_pct']);
ok($s['by_stage']['raided'] === 2 && $s['by_stage']['upgraded'] === 3
   && $s['by_stage']['built'] === 2, 'the stage tally is wrong');
ok($s['by_bucket']['this month'] === 1,
   'the owner last seen 20 days ago is in the wrong bucket');
ok($s['active'] === 4 && $s['stuck'] === 2,
   'THE ACTIVE WINDOW MOVED. Twenty days quiet counted as still here, which drags owners '
 . 'who have drifted off into the figure the Attack panel is accountable for');
ok($s['by_bucket'][rh_bucket(null)] === 1 && $s['by_bucket']['gone quiet'] === 1,
   'the long-quiet owner was folded into another bucket');
ok(array_sum($s['by_stage']) === $s['total']
   && array_sum($s['by_bucket']) === $s['total'],
   'the tallies do not add up to the total, so a realm is being counted twice or dropped');

$empty = rh_summary(array());
ok($empty['total'] === 0 && $empty['stuck_pct'] === 0.0,
   'no realms at all divides by zero');

echo "\n-- 4. the query answers the question it was asked --\n";
/* Comment-stripped: the doc block above the query says "LEFT JOINs
   throughout", which counted as a fourth join and failed the check for the
   one reason it must not -- the prose agreeing with the code. */
require_once __DIR__ . '/harness-strip.php';
$src = harness_strip_comments((string) @file_get_contents(__DIR__ . '/lib/realm-health-lib.php'));
ok(substr_count($src, 'LEFT JOIN') === 3,
   'the joins are not all LEFT. A realm with no levels and no raids is exactly the row '
 . 'this page exists to count, and an INNER JOIN silently drops it -- which would report '
 . 'the problem as smaller than it is');
ok(strpos($src, "r.active = '1'") !== false,
   'closed realms are counted alongside live ones');
ok(strpos($src, 'MAX(created_at)') !== false && strpos($src, 'FROM activity') !== false,
   'last-seen does not come from the activity wall, so a quiet owner cannot be told apart '
 . 'from one who is here daily and never raids');
ok(strpos($src, 'offense_id') !== false,
   'raids are not counted from the attacking side, so defending would read as raiding');
ok(strpos($src, 'if (!$res) return $out;') !== false,
   'a missing activity table fatals instead of rendering nothing');

echo "\n-- 5. the page --\n";
$page = (string) @file_get_contents(__DIR__ . '/admin-realms.php');
ok(strpos($page, 'admin_require()') !== false, 'the page is not behind admin_require()');
ok(stripos($page, 'INSERT') === false && stripos($page, 'UPDATE ') === false
   && stripos($page, 'DELETE') === false,
   'the page writes something; it is meant to be safe to open while things are wrong');
ok(substr_count($page, 'htmlspecialchars') >= 3,
   'realm and player names come from members and are rendered unescaped');
ok(strpos($page, 'rh-tablewrap') !== false && strpos($page, 'overflow-x:auto') !== false,
   'the table has no scroll container, so it pushes the whole page sideways on a phone');
$al = (string) @file_get_contents(__DIR__ . '/admin-lib.php');
ok(strpos($al, "admin-realms.php") !== false, 'the page is not linked from the admin nav');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
