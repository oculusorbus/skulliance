<?php
/**
 * realm-exit-harness.php -- CLI only. A fake mysqli, no database.
 *
 * WHAT THIS SCREEN IS FOR, and therefore what it must not get wrong: a
 * player wrote "I closed mine down after about a month because I found
 * that I just couldn't maintain it from losing all my stuff." Either
 * people meet the upgrade prices and never come back, or they build a
 * realm and get worn down by raids. The fixes are opposite.
 *
 * A SCREEN THAT ANSWERS THE WRONG ONE IS WORSE THAN NO SCREEN, because
 * it is believed. So the banding, the timeline and the headline sentence
 * are RUN here against rows built by hand, and the SQL is checked for
 * the three joins it cannot be read without -- a query that silently
 * returns zero for levels lost makes every leaver look like somebody who
 * drifted away.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/realm-exit-lib.php';

/** A row as rx_rows() builds one, with the fields a test cares about. */
function rx_fix($over = array()) {
	return array_merge(array(
		'id' => 1, 'name' => 'A Realm', 'username' => 'someone',
		'left_at' => '2026-12-01 12:00:00', 'levels' => 0,
		'raids_made' => 0, 'raids_taken' => 0, 'raids_lost' => 0,
		'levels_lost' => 0, 'levels_won' => 0, 'points_lost' => 0,
		'last_attack' => null, 'last_defence' => null,
	), $over);
}
function rx_done($over = array()) {
	$r = rx_fix($over);
	$r['band'] = rx_band($r);
	$r['quit_after'] = rx_quit_after($r);
	return $r;
}

echo "the three stories are told apart\n";
/*
 * Every location starts at level 0, so a sum of 0 is "never bought an
 * upgrade" and not "we could not read it". That is the whole basis of
 * the first band.
 */
ok(rx_band(rx_fix()) === 'never-built',
   'a realm with no levels and no raids is not counted as abandoned at birth, which is the '
 . 'onboarding half of the question');
ok(rx_band(rx_fix(array('levels' => 12))) === 'built-never-raided',
   'somebody who bought twelve levels and never raided is lumped in with somebody who never '
 . 'came back -- those need opposite fixes');
ok(rx_band(rx_fix(array('levels' => 12, 'raids_made' => 3))) === 'played',
   'a realm that raided three times is not counted as having been played');
/*
 * BEING RAIDED COUNTS AS HAVING TURNED UP. A realm with no levels that
 * somebody else attacked is not the same as one nobody ever found, and
 * reading it as "never built" would quietly file a victim under
 * onboarding.
 */
ok(rx_band(rx_fix(array('raids_taken' => 2))) === 'built-never-raided',
   'a realm that was raided twice but never built or attacked is not filed under "never raided '
 . 'anyone" -- as never-touched it hides somebody driven out before they started, and as '
 . 'played it credits them with a raid they never made');
ok(rx_band(rx_fix(array('levels' => 1))) === 'built-never-raided',
   'one level is still treated as nothing bought');

echo "\nthe timeline survives the missing creation date\n";
/*
 * Deactivating OVERWRITES created_date, so "how long did they last" is
 * unanswerable for anybody already deactivated. The gap between the last
 * raid and the day they left is the only timeline there is, and it is
 * what separates "was hit and had enough" from "drifted away".
 */
ok(rx_quit_after(rx_fix(array('last_defence' => '2026-11-29 12:00:00'))) === 2,
   'the gap between the last raid and leaving is wrong, and it is the only timeline left');
ok(rx_quit_after(rx_fix(array('last_attack' => '2026-10-01 12:00:00'))) === 61,
   'a two-month gap is not measured, so somebody who drifted away reads like somebody who was '
 . 'driven out');
/* The LATER of the two sides: a realm raided after it last attacked was
   still in the game until that raid landed. */
ok(rx_quit_after(rx_fix(array('last_attack' => '2026-10-01 12:00:00',
                              'last_defence' => '2026-11-30 12:00:00'))) === 1,
   'the earlier of the two raid dates was used, which stretches every gap and makes everybody '
 . 'look like they drifted');
ok(rx_quit_after(rx_fix()) === null, 'a realm that was never in a raid reports a gap anyway');
ok(rx_quit_after(rx_fix(array('last_defence' => '2026-12-02 12:00:00'))) === 0,
   'a raid dated after the shutdown produced a negative gap');

echo "\nthe summary counts what the question is about\n";
$rows = array(
	rx_done(),                                                        /* never built */
	rx_done(array('levels' => 9)),                                    /* built, never raided */
	rx_done(array('levels' => 20, 'raids_made' => 4, 'raids_taken' => 6,
	              'levels_lost' => 5, 'levels_won' => 1, 'points_lost' => 1500,
	              'last_defence' => '2026-11-29 12:00:00')),           /* bled, left in 2 days */
	rx_done(array('levels' => 30, 'raids_made' => 9, 'raids_taken' => 2,
	              'levels_lost' => 2, 'levels_won' => 3,
	              'last_attack' => '2026-09-01 12:00:00')),            /* drifted */
);
$sum = rx_summary($rows);
ok($sum['total'] === 4, 'the total is wrong');
ok($sum['by_band']['never-built'] === 1 && $sum['by_band']['built-never-raided'] === 1
   && $sum['by_band']['played'] === 2, 'the bands do not add up to the rows');
ok($sum['raided'] === 2, 'the count of realms that were ever raided is wrong');
ok($sum['lost_levels'] === 2, 'the count of realms that lost levels is wrong');
ok($sum['left_within_a_week'] === 1,
   'the count of people who left within a week of being raided is wrong -- that number is the '
 . 'whole reported complaint, and the one that decides whether raids drove them out');
ok($sum['levels_lost'] === 7 && $sum['points_lost'] === 1500, 'the totals taken are wrong');
ok($sum['net_levels'] === -3,
   'the net is wrong. Holding a raid PAYS a level back, so a screen that only counts the '
 . 'losses describes a game that is harsher than the one being played');
/* An empty list must not divide by anything. */
$none = rx_summary(array());
ok($none['total'] === 0 && $none['by_band']['played'] === 0, 'an empty list does not come out empty');

echo "\nthe headline is written from the numbers\n";
/*
 * RUN, because a headline typed by hand goes stale the first time the
 * data moves, and this screen exists to be believed.
 */
ok(stripos(rx_verdict($none), 'nothing to explain') !== false,
   'with no shut-down realms the page still claims to have found something');
$few = rx_summary(array(rx_done(), rx_done(array('levels' => 3))));
ok(stripos(rx_verdict($few), 'too few') !== false,
   'two realms are enough for the page to announce a pattern, which is how a screen like this '
 . 'gets believed about nothing');
$mostly_never = rx_summary(array_merge(
	array_fill(0, 6, rx_done()),
	array(rx_done(array('levels' => 9, 'raids_made' => 1)))));
ok(stripos(rx_verdict($mostly_never), 'onboarding') !== false,
   'a pile of realms abandoned before anything was built is not called an onboarding problem');
$mostly_played = rx_summary(array_merge(
	array_fill(0, 6, rx_done(array('levels' => 20, 'raids_made' => 3, 'raids_taken' => 4,
	                               'levels_lost' => 4, 'last_defence' => '2026-11-30 12:00:00'))),
	array(rx_done())));
$v = rx_verdict($mostly_played);
ok(stripos($v, 'played') !== false || stripos($v, 'raided somebody') !== false,
   'a pile of realms that had raided before leaving is not reported as people who understood '
 . 'the game and left anyway');
ok(strpos($v, '6') !== false, 'the headline does not carry the count it is claiming');
ok(stripos($v, 'within a week') !== false,
   'the headline drops the people who left days after being raided, which is the sentence the '
 . 'whole screen exists to be able to say');

echo "\nthe query asks for the things the page prints\n";
$lib = harness_strip_comments((string)@file_get_contents(__DIR__ . '/lib/realm-exit-lib.php'));
ok($lib !== '', 'the library could not be read');
ok(strpos($lib, "WHERE r.active = '0'") !== false,
   'the list is not restricted to shut-down realms, so it reports on everybody');
/* The three joins the page cannot be read without. mysqli_report is off,
   so a query naming a column that does not exist returns false and this
   screen would show an empty, confident, wrong table. */
foreach (array("rl.faction = 'defense' AND rl.type = 'debit'" => 'what raids took off them',
               "rl.faction = 'defense' AND rl.type = 'credit'" => 'what holding a raid paid back',
               'FROM raids_projects rp' => 'the points looted off them',
               'FROM realms_locations' => 'how far they built') as $needle => $what) {
	ok(strpos($lib, $needle) !== false,
	   'the query no longer reads ' . $what . ', so every leaver reads as somebody who lost '
	 . 'nothing');
}
ok(strpos($lib, 'instanceof mysqli_result') !== false,
   'the result is used without checking it is one -- a failed query returns false here, not an '
 . 'exception, and ->fetch_assoc() on false is a fatal on an admin page');
ok(strpos($lib, 'function rx_living') !== false,
   'there is no figure for the realms still standing, so "nine were raided" has no denominator '
 . 'and means nothing');

echo "\nthe page is registered, guarded and honest about the gap\n";
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['realmexits']) && $tabs['realmexits'][0] === 'admin-realm-exits.php',
   'the page is not in the admin nav');
$pg = harness_strip_comments((string)@file_get_contents(__DIR__ . '/admin-realm-exits.php'));
ok($pg !== '', 'the page could not be read');
ok(strpos($pg, 'admin_require()') !== false, 'the page is not behind the admin check');
ok(strpos($pg, 'rx_verdict(') !== false, 'the page writes its own headline instead of deriving it');
ok(strpos($pg, 'rx_living(') !== false, 'the page prints the exits with nothing to compare them to');
/*
 * AND IT SAYS WHAT IT CANNOT KNOW. created_date is overwritten on
 * deactivation, so the founding date is gone for everybody on the list.
 * A screen that quietly omits that invites exactly the wrong reading --
 * "nobody lasted long" -- from a date that means something else.
 */
ok(stripos($pg, 'created_date') !== false && stripos($pg, 'overwrites') !== false,
   'the page does not say that the founding date is overwritten on deactivation, so its dates '
 . 'read as how long people lasted when they are when people left');
ok(strpos($pg, 'ALTER TABLE realms ADD COLUMN deactivated_date') !== false,
   'the page describes the gap without giving the one line that closes it');
ok(strpos($pg, 'adm-tablewrap') !== false,
   'the tables have no scroll wrapper, and this is read on a phone');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
