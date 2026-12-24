<?php
/*
 * guardians-board-harness.php -- the Realm Guardians leaderboard ordering,
 * LIFTED OUT OF db.php AND RUN.
 *
 * REQUESTED: "if a powerful realm reaches a high wave count but with less
 * actual waves, they should still be ranked next to a new player that reached
 * that level from scratch. In the case of a wave tie, the new player with more
 * waves actually played gets the edge. But I don't want a player that invested
 * in their realm for a head start feeling slighted."
 *
 * WHY THIS IS RUN RATHER THAN READ. An ORDER BY is only ever wrong by putting
 * real people in the wrong order, and every way of getting it wrong here is
 * silent -- nothing throws, the board still renders, and the only symptom is
 * somebody near the top who should not be:
 *
 *   THE WRONG COLUMN FIRST. Swap the first two terms and the board goes back
 *   to ranking the people who did NOT invest in a realm. It still looks like
 *   a leaderboard.
 *
 *   A TIEBREAK FROM THE WRONG SIEGE. A player's best wave and their best held
 *   are routinely different runs, because realm power grows during a month.
 *   Taking MAX(held) across all their sieges credits a tiebreak they did not
 *   earn on the run being ranked -- and it only shows up when two players tie.
 *
 *   THE SORT AND THE TIE TUPLE DISAGREEING. The shared-rank logic compares its
 *   own array, not the ORDER BY. If the two fall out of step, rows that tie
 *   get different ranks and rows that do not get the same one.
 *
 *   THE MONTHLY FILTER MISSING FROM THE DERIVED TABLE. Then this month's
 *   sieges are ranked against all-time best waves and the monthly board is
 *   quietly an all-time board.
 *
 * So the real SQL is lifted out of db.php by its markers and executed against
 * SQLite with rows built for each of those cases. It is the same string the
 * site runs; only the rows underneath it are ours.
 *
 *   php guardians-board-harness.php
 */

$fails = 0;
function ok($cond, $what) {
	global $fails;
	if (!$cond) { $fails++; echo "FAIL  $what\n"; }
}

$db  = __DIR__ . '/db.php';
$src = file_get_contents($db);

/* ---- the SQL itself, by its markers ------------------------------------ */
$a = strpos($src, 'GUARDIANS RANKING SQL (lifted');
$b = strpos($src, 'END GUARDIANS RANKING SQL', (int)$a);
ok($a !== false && $b !== false, 'the ranking SQL markers are gone from db.php');
if ($a === false || $b === false) { echo "\n1 FAILED\n"; exit(1); }
$block = substr($src, $a, $b - $a);

/* The PHP string, with the two interpolated filters still in it. */
preg_match('/\$sql = "(.*?)"\;/s', $block, $m);
ok(!empty($m[1]), 'the $sql assignment could not be read out of the block');
$SQL = $m[1];

ok(strpos($SQL, '$wsub') !== false,
   'the derived table carries no filter, so a monthly board ranks this month\'s sieges '
 . 'against all-time best waves');
ok(strpos($SQL, 'ORDER BY best_wave DESC, tie_held DESC, tie_lost ASC') !== false,
   'the board is not ordered by the wave reached, then waves held, then fewest lost');

/* ---- the tie tuple must be those same three, in that order ------------- */
ok(preg_match('/\$score = \[intval\(\$row\[\x27best_wave\x27\]\), intval\(\$row\[\x27tie_held\x27\]\), '
	. 'intval\(\$row\[\x27tie_lost\x27\]\)\]/', $src) === 1,
   'the shared-rank tuple does not match the ORDER BY, so rows that tie are given different '
 . 'ranks and rows that do not are given the same one');

/* ---- RUN IT ------------------------------------------------------------ */
function board($rows, $monthly) {
	global $SQL;
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$pdo->exec('CREATE TABLE users (id INT, username TEXT, discord_id TEXT,
	                                avatar TEXT, visibility INT)');
	$pdo->exec('CREATE TABLE guardians_scores (user_id INT, wave INT, start_wave INT,
	                                           held INT, lost INT, reward INT)');
	$seen = array();
	foreach ($rows as $r) {
		if (!isset($seen[$r[0]])) {
			$seen[$r[0]] = 1;
			$pdo->exec("INSERT INTO users VALUES ({$r[0]}, 'p{$r[0]}', 'd', 'a', 1)");
		}
		$start = $r[1] - $r[2];
		$rew   = isset($r[4]) ? $r[4] : 0;
		$pdo->exec("INSERT INTO guardians_scores VALUES
		            ({$r[0]}, {$r[1]}, $start, {$r[2]}, {$r[3]}, $rew)");
	}
	/* The site's own interpolation, done the same way. */
	$where = $monthly ? 'AND g.reward = 0' : '';
	$wsub  = $monthly ? 'AND reward = 0'   : '';
	$sql   = str_replace(array('$where', '$wsub'), array($where, $wsub), $SQL);
	$out   = array();
	foreach ($pdo->query($sql) as $row) {
		$out[] = array((int)$row['user_id'], (int)$row['best_wave'],
		               (int)$row['tie_held'], (int)$row['tie_lost']);
	}
	return $out;
}
function order($b) { $o = array(); foreach ($b as $r) $o[] = $r[0]; return $o; }

/*
 * THE CASE THAT CAUSED THE CHANGE. A realm built up over months starts at
 * wave 80 and falls at 92, holding 12. A new player climbs from wave 3 to the
 * same 92, holding 89. They belong NEXT TO EACH OTHER, and the one who played
 * more waves is listed first.
 *                 user, wave, held, lost
 */
$tie = board(array(
	array(1, 92, 12, 4),    /* the invested realm */
	array(2, 92, 89, 30),   /* from scratch */
), false);
ok(order($tie) === array(2, 1),
   'two players who both fell at wave 92 are not ranked together with the one who played '
 . 'more waves first');
ok($tie[0][1] === $tie[1][1],
   'the two tying players do not report the same wave, so they would not render as a tie');

/*
 * AND THE INVESTED REALM IS NOT SLIGHTED. Reaching a higher wave outranks
 * holding more waves at a lower one -- which is the whole request, and is
 * exactly what the old board got backwards.
 */
$mixed = board(array(
	array(1, 92, 12, 4),    /* invested: far, briefly */
	array(2, 60, 57, 11),   /* from scratch: not as far, but all of it */
), false);
ok(order($mixed) === array(1, 2),
   'a realm that reached wave 92 is ranked below one that reached 60, so investing in a '
 . 'realm still costs you the board');

/*
 * THE TIEBREAK COMES FROM THE SIEGE THAT SET THE BEST WAVE.
 *
 * Player 1 has two sieges: an early one from a weaker realm that held 40 but
 * only reached wave 70, and a later one that reached 92 holding 12. Their
 * tiebreak at wave 92 is 12, NOT the 40 they held on a different run. Player 2
 * reached the same 92 holding 20 and must therefore be ahead.
 */
$cross = board(array(
	array(1, 70, 40, 2),
	array(1, 92, 12, 4),
	array(2, 92, 20, 9),
), false);
ok(order($cross) === array(2, 1),
   'the tiebreak is taken from the player\'s best held on ANY siege rather than from the '
 . 'one that set their best wave, so a tie is broken by a run that is not being ranked');
ok($cross[1][2] === 12,
   'the ranked row reports a held of ' . $cross[1][2] . ' from a different siege than the '
 . 'wave it reports -- every number on the row must come from one run');

/* Last tiebreak: fewest guardians lost, also from that siege. */
$lost = board(array(
	array(1, 50, 10, 25),
	array(2, 50, 10, 3),
), false);
ok(order($lost) === array(2, 1),
   'two players level on wave and held are not split by who lost fewer guardians');

/*
 * AND THAT ONE IS FROM THE RANKED SIEGE TOO. Player 1 lost 25 on the run
 * being ranked, but lost only 1 on a shorter run that reached wave 30. Taking
 * their best anywhere hands them a tiebreak from a siege nobody is looking at.
 */
$lostCross = board(array(
	array(1, 30, 5,  1),
	array(1, 50, 10, 25),
	array(2, 50, 10, 10),
), false);
ok(order($lostCross) === array(2, 1),
   'the fewest-lost tiebreak is taken from the player\'s cleanest siege anywhere rather '
 . 'than from the one being ranked');
ok($lostCross[1][3] === 25,
   'the ranked row reports ' . $lostCross[1][3] . ' guardians lost, from a different siege '
 . 'than the wave and held beside it');

/*
 * THE MONTHLY FILTER REACHES THE DERIVED TABLE. Player 1's wave 92 is last
 * month's (reward = 1) and must not count; this month they only reached 40.
 * Player 2 reached 55 this month and leads.
 */
$month = board(array(
	array(1, 92, 12, 4, 1),   /* paid out: last month */
	array(1, 40, 8,  6, 0),
	array(2, 55, 50, 9, 0),
), true);
ok(order($month) === array(2, 1),
   'a wave from a month already paid out still ranks, so the monthly board is an all-time '
 . 'board wearing a monthly label');
ok($month[1][1] === 40,
   'the monthly row reports wave ' . $month[1][1] . ' from a siege that was already paid out');

/* And with the filter off, all-time sees it again. */
$all = board(array(
	array(1, 92, 12, 4, 1),
	array(1, 40, 8,  6, 0),
	array(2, 55, 50, 9, 0),
), false);
ok(order($all) === array(1, 2),
   'the all-time board drops sieges that have already been paid out, so a player\'s best '
 . 'run disappears the month after they set it');

/* ---- the copy has to agree with the ranking ---------------------------- */
$g = file_get_contents(__DIR__ . '/guardians.php');
ok(strpos($g, 'the leaderboard ranks on it: the wave you started on was handed to you') === false,
   'the defeat screen still explains that the board ranks on waves held, which is no longer '
 . 'what it does');

echo "\n" . ($fails ? "$fails FAILED" : 'all passed') . "\n";
exit($fails ? 1 : 0);
