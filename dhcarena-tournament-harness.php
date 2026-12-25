<?php
require_once __DIR__ . '/harness-strip.php';
/* dhcarena-tournament-harness.php — CLI only. Pure. No database.
 *
 *     php dhcarena-tournament-harness.php
 *
 * Drives the two things the tournament actually reasons about: whether
 * two players are ever awake at the same time, and how a bracket is
 * laid out given that. Both are pure, so all of it runs here with no
 * database and no clock.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/dhcarena-schedule-lib.php';
require_once __DIR__ . '/dhcarena-tournament-lib.php';

$fail = 0;
function ok($c, $w) { global $fail; if (!$c) { $fail++; echo "  FAIL  $w\n"; } }
function hrs($m) { $c = array_fill(0, 24, 0); foreach ($m as $h => $n) $c[$h] = $n; return $c; }

echo "two players are only pairable if they are ever awake together\n";
$evening  = hrs(array(19=>5, 20=>9, 21=>8, 22=>3));
$evening2 = hrs(array(20=>6, 21=>9, 22=>7, 23=>2));
$morning  = hrs(array(6=>7, 7=>9, 8=>5));
ok(dhcas_overlap($evening, $evening2) > 0.5, 'two evening players do not read as compatible');
ok(dhcas_overlap($evening, $morning) == 0.0,
   'a morning player and an evening player read as pairable, which is a forfeit nobody chose');
ok(dhcas_overlap($evening, $evening) > 0.99, 'a player does not overlap themselves');
/* An empty history must not look like perfect compatibility. */
ok(dhcas_overlap(array_fill(0,24,0), $evening) == 0.0,
   'a player with no history reads as compatible with everyone');

echo "\nand a time is only named when the hour is really shared\n";
ok(dhcas_can_name($evening, $evening2), 'two players with a clear shared hour get no suggestion');
ok(!dhcas_can_name($evening, $morning), 'a time is suggested for players who are never both around');
$pk = dhcas_peak($evening, $evening2);
ok($pk['hour'] === 21, 'the suggested hour is ' . $pk['hour'] . ', not the busiest shared one');
/* Diffuse overlap is not a nameable hour: spread the same activity
   across the whole day and there is no moment to point at. */
$flat = array_fill(0, 24, 1);
ok(!dhcas_can_name($flat, $flat),
   'a player who is around at all hours gets a specific time, which is false precision');

echo "\nthe window wraps midnight, because an evening does\n";
$lateA = hrs(array(22=>5, 23=>8, 0=>7, 1=>4));
$lateB = hrs(array(23=>6, 0=>9, 1=>6));
$w = dhcas_window($lateA, $lateB);
ok($w !== null && $w['from'] === 23 && $w['to'] === 1,
   'the night-owl window is ' . ($w ? $w['from'] . '-' . $w['to'] : 'null') . ', not 23-1');
ok(dhcas_hour_label(0) === 'midnight' && dhcas_hour_label(12) === 'noon'
   && dhcas_hour_label(21) === '9pm', 'the hour labels do not read like a person');

echo "\nbracket sizes and seed order\n";
ok(dhcat_bracket_size(3) === 0, 'three players draw a bracket; that is a duel');
ok(dhcat_bracket_size(4) === 4 && dhcat_bracket_size(5) === 8
   && dhcat_bracket_size(9) === 16, 'the bracket is not rounded up to a power of two');
ok(dhcat_seed_order(8) === array(1,8,4,5,2,7,3,6), 'the seed order lets 1 and 2 meet early');
ok(dhcat_seed_order(4) === array(1,4,2,3), 'the four-player seed order is wrong');

echo "\nthe bracket is laid out so the matches can actually happen\n";
/*
 * Seeds 1-4 are night owls and 5-8 are morning people. Straight
 * seeding pairs 1 v 8 -- a match that cannot be played. Overlap has to
 * win, WITHOUT letting the top two seeds meet before the final.
 */
$night = array(1,2,3,4);
$ov = function ($a, $b) use ($night) {
	return (in_array($a, $night, true) === in_array($b, $night, true)) ? 0.6 : 0.0;
};
$slots = dhcat_build(array(1,2,3,4,5,6,7,8), $ov);
$total = 0.0;
foreach (dhcat_round_pairs(8) as $p) $total += $ov($slots[$p[0]], $slots[$p[1]]);
ok(abs($total - 2.4) < 1e-9,
   'first-round overlap is ' . round($total, 2) . ' of a possible 2.4, so some match cannot be played');
$h1 = (int)(array_search(1, $slots, true) / 4);
$h2 = (int)(array_search(2, $slots, true) / 4);
ok($h1 !== $h2, 'the top two seeds are in the same half and can meet before the final');
ok(count($slots) === 8 && count(array_unique($slots)) === 8, 'a player is in the bracket twice');

/*
 * THREE CLUSTERS, NOT TWO -- the case that caught a real bug.
 *
 * Four evening players, two morning, two midday has a perfect answer:
 * two evening matches, one morning, one midday. The first version
 * refused every swap ACROSS the halves, which pins each player to the
 * half they were seeded into and made that answer unreachable; it
 * produced two unplayable matches out of four. The two-cluster test
 * above passed throughout, because there the clusters happened to
 * line up with the halves.
 */
$H = array(
	1 => hrs(array(20=>9,21=>8,22=>4)), 2 => hrs(array(21=>7,22=>9,23=>5)),
	3 => hrs(array(19=>6,20=>9,21=>7)), 4 => hrs(array(22=>8,23=>9,0=>5)),
	5 => hrs(array(7=>8,8=>9,9=>4)),    6 => hrs(array(6=>7,7=>9,8=>6)),
	7 => hrs(array(12=>8,13=>9,14=>5)), 8 => hrs(array(13=>7,14=>9,15=>4)));
$ov3 = function ($a, $b) use ($H) { return dhcas_overlap($H[$a], $H[$b]); };
$s3 = dhcat_build(array(1,2,3,4,5,6,7,8), $ov3);
$playable = 0;
foreach (dhcat_round_pairs(8) as $p) if ($ov3($s3[$p[0]], $s3[$p[1]]) > 0) $playable++;
ok($playable === 4, "only $playable of 4 first-round matches can be played at all");
$q1 = (int)(array_search(1, $s3, true) / 4);
$q2 = (int)(array_search(2, $s3, true) / 4);
ok($q1 !== $q2, 'the top two seeds share a half once the swap is free to cross it');

echo "\nbyes go to the strongest, and do not count as matches\n";
$slots5 = dhcat_build(array(1,2,3,4,5), function () { return 0.5; });
ok(count($slots5) === 8, 'five players do not fill an eight bracket');
ok(in_array(null, $slots5, true), 'a five-player bracket has no byes');
$byes = 0; foreach ($slots5 as $s) if ($s === null) $byes++;
ok($byes === 3, "five players left $byes byes, not 3");
/* Seed 1 must not have to play in round one when there are byes. */
$i1 = array_search(1, $slots5, true);
$opp = ($i1 % 2 === 0) ? $slots5[$i1 + 1] : $slots5[$i1 - 1];
ok($opp === null, 'the top seed does not get the bye, so a bye went to a weaker player');

/*
 * AND THE SAME THING WITH THE OPTIMISER PUSHING AGAINST IT.
 *
 * Every bye check above used a FLAT overlap, which never makes a swap
 * worth taking -- so they all passed while a real draw handed its byes to
 * the wrong players. Reported from a live six-player bracket: the two free
 * rounds sat on seeds 5 and 6.
 *
 * The cause was that the null was pinned and the player BESIDE it was not,
 * so the optimiser lifted the top seed out of the bye slot whenever that
 * improved the schedule. This fixture makes exactly that swap profitable:
 * seed 1 shares hours with seed 5, and seed 4 -- who is drawn opposite
 * seed 5 -- shares with nobody.
 */
$pullAway = function ($a, $b) {
	$pair = array($a, $b); sort($pair);
	$good = array('1,5' => 1.0, '2,6' => 1.0);
	$k = implode(',', $pair);
	return isset($good[$k]) ? $good[$k] : 0.0;
};
$s6 = dhcat_build(array(1, 2, 3, 4, 5, 6), $pullAway);
$byeFor = function ($slots, $seed) {
	$i = array_search($seed, $slots, true);
	if ($i === false) return false;
	return (($i % 2 === 0) ? $slots[$i + 1] : $slots[$i - 1]) === null;
};
ok($byeFor($s6, 1),
   'THE TOP SEED LOST ITS BYE TO THE OPTIMISER. Pinning the null is not enough -- the '
 . 'player beside it has to be pinned too, or a free round goes to whoever happens to '
 . 'improve the overlap total');
ok($byeFor($s6, 2), 'the second seed lost its bye the same way');
$b6 = 0; foreach ($s6 as $x) if ($x === null) $b6++;
ok($b6 === 2, "six players left $b6 byes, not 2");
/* The optimiser must still be free to work on the real matches. */
$paired = array();
foreach (dhcat_round_pairs(8) as $pr) {
	$a = $s6[$pr[0]]; $b = $s6[$pr[1]];
	if ($a !== null && $b !== null) $paired[] = $a . ',' . $b;
}
ok(count($paired) === 2, 'six players did not produce two real first-round matches');

/*
 * THE BYE HOLDER CAN BE EITHER SIDE OF THE SWAP. The loops run i < j, so a
 * check that only looks at $i protects the first bye holder and not the
 * second -- here the profitable move is slot 2 against slot 4, and slot 4
 * is seed 2 sitting on a bye.
 */
$pullSecond = function ($a, $b) {
	$pair = array($a, $b); sort($pair);
	return implode(',', $pair) === '2,5' ? 1.0 : 0.0;
};
$s6b = dhcat_build(array(1, 2, 3, 4, 5, 6), $pullSecond);
ok($byeFor($s6b, 2),
   'the SECOND bye holder was swapped away. The swap loops run i < j, so checking only '
 . 'the i side leaves whichever bye holder sits at the higher slot unprotected');
ok($byeFor($s6b, 1), 'the first bye holder moved in the same draw');

/*
 * AND THE PARTNER INDEX IS XOR, NOT PLUS ONE. They agree for every bye
 * holder -- byes always land on odd slots, so their partners are even --
 * which makes the difference invisible until the LAST slot: $i + 1 reads
 * index 8 of an eight-slot bracket, which is not there, and a missing
 * value reads as a bye. The swap it blocks is a legitimate one.
 */
$usesLast = function ($a, $b) {
	$pair = array($a, $b); sort($pair);
	$good = array('5,6' => 1.0, '3,4' => 1.0);
	$k = implode(',', $pair);
	return isset($good[$k]) ? $good[$k] : 0.0;
};
$s6c = dhcat_build(array(1, 2, 3, 4, 5, 6), $usesLast);
$pairs6c = array();
foreach (dhcat_round_pairs(8) as $pr) {
	$a = $s6c[$pr[0]]; $b = $s6c[$pr[1]];
	if ($a !== null && $b !== null) { $x = array($a, $b); sort($x); $pairs6c[] = implode(',', $x); }
}
sort($pairs6c);
ok($pairs6c === array('3,4', '5,6'),
   'the best first round for this pool is 3v4 and 5v6, and the draw produced '
 . implode(' / ', $pairs6c) . ' -- a swap involving the last slot was refused, which is '
 . 'what reading $i + 1 past the end of the bracket does');
ok($byeFor($s6c, 1) && $byeFor($s6c, 2),
   'the top two seeds lost their byes while the optimiser worked on the rest');

/*
 * THE INVARIANT, DRIVEN RATHER THAN ILLUSTRATED.
 *
 * Hand-built fixtures only reach the branches they were built for: at size
 * 8 with two byes the second bye holder can never be the HIGHER slot of a
 * legal swap, so a fixture there cannot tell a one-sided check from a
 * two-sided one. Bigger brackets can -- 13 players in a 16 bracket puts a
 * bye holder in the middle of a half with players either side of it.
 *
 * So: for every awkward entrant count, against a hundred different random
 * overlap functions, the players holding byes must be exactly the top
 * seeds. Deterministic seed so a failure is reproducible.
 */
$ok_inv = true; $why = '';
foreach (array(5, 6, 7, 9, 11, 13, 15) as $n) {
	$ps = range(1, $n);
	$size = dhcat_bracket_size($n);
	$expect = range(1, $size - $n);          /* seeds that should hold byes */
	for ($t = 0; $t < 100 && $ok_inv; $t++) {
		mt_srand($n * 1000 + $t);
		$w = array();
		foreach ($ps as $a) foreach ($ps as $b) $w[$a . ',' . $b] = mt_rand(0, 100) / 100;
		$ov = function ($a, $b) use ($w) {
			$k = $a . ',' . $b;
			return isset($w[$k]) ? $w[$k] : 0.0;
		};
		$sl = dhcat_build($ps, $ov);
		$hold = array();
		foreach (dhcat_round_pairs($size) as $pr) {
			$a = $sl[$pr[0]]; $b = $sl[$pr[1]];
			if ($a === null && $b !== null) $hold[] = $b;
			if ($b === null && $a !== null) $hold[] = $a;
		}
		sort($hold);
		if ($hold !== $expect) {
			$ok_inv = false;
			$why = "n=$n seed=$t: byes held by " . implode(',', $hold)
			     . ' instead of ' . implode(',', $expect);
		}
	}
}
ok($ok_inv,
   'A BYE REACHED A PLAYER WHO SHOULD NOT HAVE ONE. ' . $why . ' -- byes are the reward '
 . 'for the best record and the optimiser must never be able to move one, whichever side '
 . 'of a swap the holder happens to sit on');

/*
 * AND IT READS NOTHING THAT IS NOT THERE.
 *
 * The partner of a slot is its sibling, which is XOR 1 -- not plus one.
 * The two agree for every bye holder (byes always land on ODD slots, so
 * their partners are even), which is what makes the wrong one survive
 * every check above: it gives identical byes. It differs at the LAST slot,
 * where plus one reads index 8 of an eight-slot bracket. PHP answers null
 * with a warning, null reads as a bye, and a legal swap is silently
 * refused -- a quieter wrong answer than the one it replaced.
 *
 * display_errors is on across this platform, so an undefined index here is
 * also a warning printed into a page.
 */
$warn = array();
set_error_handler(function ($no, $msg) use (&$warn) { $warn[] = $msg; return true; });
mt_srand(4242);
foreach (array(5, 6, 7, 9, 13) as $n) {
	$ps = range(1, $n);
	dhcat_build($ps, function ($a, $b) { return mt_rand(0, 100) / 100; });
}
restore_error_handler();
ok(!$warn, 'the bracket builder raised ' . count($warn) . ' warning(s), first: '
 . (isset($warn[0]) ? $warn[0] : '') . ' -- reading past the end of the slot array is how '
 . '$i + 1 differs from $i ^ 1, and display_errors is on platform-wide');

echo "\nadvancing a round\n";
/* BOTH SIDES of the bye. Testing only one leaves the other branch
   deletable without a failure -- it did. */
$r1 = dhcat_advance(array(1, null, 3, 4), array(1 => 3));
ok($r1 === array(1, 3), 'a bye in the B slot does not carry its player up: ' . json_encode($r1));
$r2 = dhcat_advance(array(null, 2, 3, 4), array(1 => 4));
ok($r2 === array(2, 4), 'a bye in the A slot does not carry its player up: ' . json_encode($r2));
$r3 = dhcat_advance(array(1, 2, 3, 4), array());
ok($r3 === array(null, null), 'an undecided match invents a winner: ' . json_encode($r3));

echo "\nforfeits are decided on the ready clock, never on a missed hour\n";
$f = dhcat_forfeit(600, 0, 1, 2);
ok($f['winner'] === 'a' && $f['why'] === 'ready', 'the player who stood ready does not advance');
$f = dhcat_forfeit(0, 0, 5, 2);
ok($f['winner'] === null, 'two absent players produce a winner from nothing');
$f = dhcat_forfeit(600, 600, 7, 2);
ok($f['winner'] === 'b' && $f['why'] === 'seed', 'a dead heat does not fall to the better record');
/* A few seconds is not "stood ready". */
$f = dhcat_forfeit(5, 0, 1, 2);
ok($f['winner'] === null, 'five seconds of presence wins a match by forfeit');

echo "\nround names count back from the final\n";
ok(dhcat_round_name(8, 0) === 'Quarter-finals' && dhcat_round_name(8, 1) === 'Semi-finals'
   && dhcat_round_name(8, 2) === 'Final', 'an eight-player bracket is misnamed');
ok(dhcat_round_name(4, 0) === 'Semi-finals', 'a four-player bracket does not open at the semis');

echo "\nthe migration can be run twice\n";
/*
 * Reported: #1060 Duplicate column name 'guest_crew'. Every CREATE in
 * the script is IF NOT EXISTS, so it reads as safe to re-run -- but
 * MySQL has no ADD COLUMN IF NOT EXISTS, so the one ALTER in there
 * was guaranteed to fail the second time, on a column that was
 * already correct. The ALTER is handed out separately now, and only
 * while it is actually needed.
 */
/* Read as TEXT: this harness loads no database layer, and calling
   dhcat_schema_sql() from here fataled on an undefined function. */
$dbSrc  = (string) file_get_contents(__DIR__ . '/dhcarena-tournament-db.php');
preg_match('~function dhcat_schema_sql\(\).*?return\s+"(.*?)";~s', $dbSrc, $sqlM);
$sqlTxt = isset($sqlM[1]) ? $sqlM[1] : '';
ok(substr_count($sqlTxt, 'CREATE TABLE') === substr_count($sqlTxt, 'IF NOT EXISTS'),
   'a CREATE in the migration is not IF NOT EXISTS, so re-running it errors');
ok(strpos($sqlTxt, 'ALTER') === false,
   'the migration carries an ALTER, which cannot be re-run and will fail with #1060');
ok(strpos($dbSrc, 'function dhcat_live_sql()') !== false
   && strpos($dbSrc, 'ADD COLUMN guest_crew TEXT NULL') !== false,
   'the guest_crew ALTER is not available on its own');
/* "The table exists" is not "the table is right" -- IF NOT EXISTS
   skips a leftover of the wrong shape, which is how the first live
   run reported a tournament and then warned about a missing id. */
ok(strpos($dbSrc, 'function dhcat_columns_wrong(') !== false,
   'nothing checks the COLUMNS, so a leftover table of the wrong shape passes as set up');

echo "\nit can be stopped from a phone, and it cannot take the Arena with it\n";
/*
 * This goes in front of the community before any database path has
 * ever run, so the thing that matters most is a switch that does not
 * need a deploy -- and a guarantee that a bug in here cannot break a
 * live Arena match, which is a mode that has nothing to do with it.
 */
$DBX = (string) file_get_contents(__DIR__ . '/dhcarena-tournament-db.php');
foreach (array('dhcat_handoff', 'dhcat_notify_sweep', 'dhcat_ready') as $fn) {
	$body = substr($DBX, (int)strpos($DBX, "function $fn("), 400);
	ok(strpos($body, 'dhcat_off($conn)') !== false,
	   "$fn ignores the off switch, so stopping the tournament would not stop it");
}
/* OFF must be a deliberate '1', never the result of a failed read:
   a tournament that disables itself on a transient error mid-round is
   worse than one that keeps going. */
/* Scoped to dhcat_off: the same line appears in other functions, and
   a loose search passed with this one inverted. */
$offFn = substr($DBX, (int)strpos($DBX, 'function dhcat_off('), 260);
ok(strpos($offFn, "if (!\$r || !\$r->num_rows) return false;") !== false,
   'a failed flag read turns the tournament off by accident');
$LIVEX = (string) file_get_contents(__DIR__ . '/dhcarena-live.php');
ok(strpos($LIVEX, 'catch (\\Throwable $e) {}') !== false,
   'the hand-off is wrapped in catch(Exception), which does NOT catch an Error -- '
 . 'a TypeError in the tournament would break the end of a live Arena match');
$PAGE = (string) file_get_contents(__DIR__ . '/dhcarena-tournament.php');
ok(strpos($PAGE, '!dhcat_off($conn) && $_SERVER[') !== false,
   'the player page still accepts posts while tournaments are off');

echo "\nthe ping budget is enforced in code, not remembered\n";
/*
 * A muted bot stays muted for every future tournament, so the cap
 * cannot be a thing the next feature is trusted to respect. Each kind
 * is flagged on the match as it is sent, by a conditional UPDATE, so
 * two sweeps racing cannot both decide they are the sender.
 */
$DB = (string) file_get_contents(__DIR__ . '/dhcarena-tournament-db.php');
ok(count(dhcat_ping_kinds()) === 4,
   'the ping budget is ' . count(dhcat_ping_kinds()) . ' kinds, not the four that were agreed');
foreach (dhcat_ping_kinds() as $k)
	ok(strpos($DB, "dhcat_mark_ping(\$conn, (int)\$m['id'], '$k')") !== false,
	   "the '$k' ping is never flagged, so it would send on every sweep");
ok(strpos($DB, "WHERE id=\$mid AND NOT FIND_IN_SET('\$k', pings)") !== false,
   'the flag is not written conditionally, so two sweeps both send the same ping');
ok(dhcat_pinged(array('pings' => 'paired,last'), 'paired') === true
   && dhcat_pinged(array('pings' => 'paired,last'), 'live') === false
   && dhcat_pinged(array('pings' => ''), 'paired') === false,
   'the sent-ping test misreads the flag list');
/* The only one that converts fires when ONE of them is there. Both
   present needs no DM, and neither present has nobody to tell. */
ok(strpos($DB, '($aLive || $bLive) && !($aLive && $bLive)') !== false,
   'the opponent-is-here ping fires when both or neither are present');

echo "\nthe hand-off reads the seat, not a user id\n";
/*
 * dhc_arena_live.winner is 1 for host and 2 for guest. Reading it as
 * a user id is silent nonsense and was wrong in the first draft of
 * dhcat_strength().
 */
/* Seeding reads the same column and had the same bug. */
ok(strpos($DB, "\$seat = (int)\$m['winner'];") !== false
   && strpos($DB, "(\$seat === 1) ? (int)\$m['host_id']") !== false,
   'the seeding record compares the seat column to a user id, so every player reads as winless');
ok(strpos($DB, '$winner = $hostWon ? $host : $guest;') !== false,
   'the hand-off derives its winner from the seat column instead of the hostWon flag');
ok(strpos($DB, '$aIsHost = ((int)$m[\'a_id\'] === $host);') !== false,
   'the crews are recorded against the wrong side when the host is in the b slot');
$LIVE = (string) file_get_contents(__DIR__ . '/dhcarena-live.php');
ok(strpos($LIVE, 'dhcat_handoff($conn, $row, $hostWon)') !== false,
   'a finished live match never reaches the tournament');
/* Inside the affected_rows guard, or two clients finishing at once
   both record it. */
$fin = substr($LIVE, (int)strpos($LIVE, 'if ($conn->affected_rows) {'), 1400);
ok(strpos($fin, 'dhcat_handoff') !== false,
   'the hand-off sits outside the guard that stops a double finish');
ok(strpos($LIVE, "SET guest_crew = '") !== false,
   'the guest Crew is still never stored, so the bracket can only show one side');

echo "\nthe ready clock cannot be farmed\n";
ok(strpos($DB, '$add = max(0, min((int)$seconds, DHCAT_READY_TICK));') !== false,
   'a caller can credit itself any number of seconds it likes');
ok(strpos($DB, "if (\$m['winner_id'] !== null) return false;") !== false,
   'time can be banked against a match that is already decided');
ok(strpos($DB, "if (\$col === '') return false;") !== false,
   'somebody who is not in the match can run its clock');

echo "\na button that did nothing says so\n";
/*
 * REPORTED: "Nothing happens when I hit the open enrollment button."
 *
 * It was not that nothing ran -- it was that dhcat_open() returned 0
 * for two completely different reasons (one is already open, or the
 * write failed under @-suppression) and the page printed the same
 * reassuring sentence for both. These drive the real function against
 * a stub connection, because the bug was in its reporting and not in
 * any SQL.
 */
require_once __DIR__ . '/dhcarena-tournament-db.php';

class HarnessRes {
	public $num_rows; private $row;
	public function __construct($n, $row) { $this->num_rows = $n; $this->row = $row; }
	public function fetch_assoc() { return $this->num_rows ? $this->row : null; }
}
class HarnessConn {
	public $error = '', $insert_id = 0, $log = array();
	public $failOn = '';            /* a query containing this returns false */
	public $selects = array();      /* row counts handed out in order */
	public function query($sql) {
		$this->log[] = $sql;
		if ($this->failOn !== '' && strpos($sql, $this->failOn) !== false) {
			$this->error = 'fake mysql failure'; return false;
		}
		if (stripos(ltrim($sql), 'SELECT') === 0) {
			$n = count($this->selects) ? (int)array_shift($this->selects) : 0;
			return new HarnessRes($n, array('id'=>1,'status'=>0,'size'=>0,'round'=>0));
		}
		return new HarnessRes(0, array());
	}
}

/* A failed write must not read as "one is already open". */
$c = new HarnessConn(); $c->failOn = 'INSERT'; $why = 'untouched';
$id = dhcat_open($c, $why);
ok($id === 0, 'a failed insert still reports a tournament id');
ok(strpos($why, 'insert failed') !== false,
   'a failed write is reported as something other than a write failure');
ok(strpos($why, 'already open') === false,
   'a failed write is reported as "one is already open", which is the lie that hid this bug');
ok(count(dhcat_errors()) > 0, 'the failed query is swallowed instead of recorded for the page');

/* Genuinely already open: a different reason, said differently. */
$c = new HarnessConn(); $c->selects = array(1); $why = '';
ok(dhcat_open($c, $why) === 0 && strpos($why, 'already open') !== false,
   'an already-open tournament is not reported as already open');
ok(count($c->log) === 1, 'a second tournament is inserted while one is still open');

/* Written but unreadable is the worst case: it looks like nothing. */
$c = new HarnessConn(); $c->selects = array(0, 0); $c->insert_id = 7; $why = '';
ok(dhcat_open($c, $why) === 7, 'the new id is lost');
ok(strpos($why, 'cannot be read back') !== false,
   'a row that was written but cannot be read back is reported as plain success');

/* And the happy path stays quiet. */
$c = new HarnessConn(); $c->selects = array(0, 1); $c->insert_id = 7; $why = 'x';
ok(dhcat_open($c, $why) === 7 && $why === '',
   'a normal open reports a problem it does not have');

/* An id of 0 from a table whose key does not auto-increment. */
$c = new HarnessConn(); $c->selects = array(0, 1); $c->insert_id = 0; $why = '';
ok(dhcat_open($c, $why) === 0 && strpos($why, 'AUTO_INCREMENT') !== false,
   'an insert that yields no id is reported as success');

$ADM = (string) file_get_contents(__DIR__ . '/admin-arena-tournament-run.php');
ok(strpos($ADM, "Did not open enrolment -- \$why") !== false,
   'the admin page still prints its own guess instead of the reason it was given');
ok(strpos($ADM, '.ar-go[disabled]') !== false,
   'a disabled control looks identical to a live one, which is the other half of "nothing happens"');
ok(strpos($ADM, "value=\"abandon\"") !== false,
   'there is no way to clear a stuck tournament without reaching for SQL');
/* A POST that is skipped wholesale has to admit it. */
ok(strpos($ADM, 'That did nothing: the tables below do not exist yet') !== false,
   'a POST skipped because the schema is absent reports nothing at all');
/*
 * And a locked control has to point at the live one. Reported as
 * "Open enrollment is disabled" -- correct, since that button creates
 * a tournament, but the page said enrolment was CLOSED, which is
 * false while one is forming: the pool can still confirm.
 */
ok(strpos($ADM, 'Enrolment is closed because') === false,
   'the page still says enrolment is closed while a tournament is forming, which is not true');
ok(strpos($ADM, 'Next: ') !== false,
   'the page explains why a button is dead without naming the one that is not');
ok(strpos($ADM, 'DHCAT_MIN_PLAYERS') !== false,
   'the next step quotes a confirmation threshold it has not read from the code');
ok(strpos($ADM, 'The pool can still confirm in the meantime.') !== false,
   'a forming tournament does not say that enrolling is still possible');

echo "\nthe pool can actually be joined, and explains itself when empty\n";
/*
 * REPORTED: "Still zero eligible. That doesn't seem right."
 *
 * It was right, and it could never have been anything else.
 * dhcarena-tournament.php was linked from exactly two places, both
 * of them the body of the Discord DM that invites the pool -- and
 * the only way into the pool is that page. Nobody could enrol, so
 * the pool was zero forever and no bracket could ever be drawn.
 */
$ARENA = (string) file_get_contents(__DIR__ . '/dhcarena.php');
/* The link lives in the partial now, so follow the include rather
   than assuming the markup is inline. */
$arenaReach = $ARENA . (string) file_get_contents(__DIR__ . '/dhcarena-tournament-promo.php');
ok(strpos($ARENA, "dhcarena-tournament-promo.php'") !== false
   && strpos($arenaReach, 'href="dhcarena-tournament.php"') !== false,
   'the Arena page does not reach the tournament link, so the only route to the opt-in is a DM sent to people who already opted in');
/* Shown to someone who could actually enter, not to everyone. */
ok(strpos($ARENA, 'count($crew) >= DHCA_CREW_SIZE') !== false
   && strpos($ARENA, '!dhcat_off($conn)') !== false,
   'the tournament invitation is shown to guests, crewless players, or while the switch is off');
/* Relative, because the login cookie is host-only. */


/* And zero has to say which condition emptied it. */
ok(function_exists('dhcat_pool_funnel'), 'there is no breakdown of why the pool is empty');
$ADM2 = (string) file_get_contents(__DIR__ . '/admin-arena-tournament-run.php');
ok(strpos($ADM2, 'dhcat_pool_funnel($conn)') !== false,
   'the admin page prints a bare zero with no way to tell which condition caused it');
ok(strpos($ADM2, "\$fun['addressable']") !== false,
   'nothing says how many people could join today, which is the number that decides whether to bother');

echo "\nthe page looks like the rest of DHC\n";
/*
 * REPORTED: "Tournaments doesn't fit into the setup of the other DHC
 * tabs and pages."
 *
 * It was built on its own and looked it: a 1000px column centred
 * inside the platform's 2000px container, a 2rem uppercase teal
 * title centred over a centred lede, and cards whose contents were
 * centred too. Every other DHC page is a full-width left-aligned
 * masthead, 22px Archivo Black title, small subtitle beside it,
 * counts hard right.
 *
 * Both halves of that have bitten before. dhcfighters.php and
 * rivalries.php each carry a note about capping a measure beside an
 * empty band, and the centring was never a choice -- flexbox.css
 * sets text-align:center on .main and on a bare `a`, so a component
 * that does not restate it inherits it.
 */
$TPC = (string) file_get_contents(__DIR__ . '/dhcarena-tournament.php');
$wrapCss = substr($TPC, (int)strpos($TPC, '.tn-wrap {'), 400);
ok(preg_match('/\.tn-wrap\s*{[^}]*max-width:\s*\d+px/', $TPC) !== 1,
   'the page caps its own measure inside a container that already caps and centres, so it renders narrower than the nav above it');
ok(strpos($wrapCss, 'text-align: left') !== false,
   'the wrapper does not restate text-align, so flexbox.css centres the whole page');
ok(strpos($TPC, '.tn-card {') !== false && strpos(substr($TPC, (int)strpos($TPC, '.tn-card {'), 200), 'text-align: left') !== false,
   'the cards do not restate text-align, so their contents centre');
/* The masthead, matching Fighters and Rivalries. */
/* The face itself belongs to dhc-type.php; naming it again here is
   how two pages one tab apart end up on different type. */
ok(strpos($TPC, 'text-transform:none') !== false
   && strpos(preg_replace('#/\*.*?\*/#s', '', $TPC), 'Archivo Black') === false
   && strpos($TPC, 'dhc_type_styles()') !== false,
   'the page names its own display face instead of taking it from dhc-type.php');
ok(strpos($TPC, '<div class="tn-top">') !== false && strpos($TPC, 'class="tn-stats"') !== false,
   'there is no masthead row, so the title sits alone above an empty band');
/*
 * REPORTED: "Not the same positioning" and "the tournament submenu
 * shouldn't bounce around when navigating DHC."
 *
 * Both were one wrapper. flexbox.css gives .main `padding: 20px;
 * text-align: center`, so a page inside .row > .main starts 20px
 * further in and lower than one whose wrapper sits straight in
 * .container -- and the nav strip is the first thing in that
 * wrapper, so it visibly jumped between DHC tabs. Fighters,
 * Collection and Rivalries all skip it.
 *
 * That rule was also the source of the centring, which I had been
 * restating away component by component instead of removing.
 */
$dhcPages = array('dhcarena-tournament.php', 'dhcfighters.php', 'rivalries.php');
foreach ($dhcPages as $pg) {
	$src = (string) file_get_contents(__DIR__ . '/' . $pg);
	$src = preg_replace('#/\*.*?\*/#s', '', $src);
	ok(strpos($src, '<div class="row"><div class="main">') === false,
	   "$pg wraps its content in .row > .main, which pads it 20px further in than its "
	   . 'siblings and makes the shared nav strip jump when you change tab');
}
/* Tokens declared locally, since this page is not inside .arena-wrap. */
ok(strpos($wrapCss, '--ochre:#00c8a0') !== false,
   'the page uses colour tokens it never declares, which resolve to nothing');

echo "\nbeing in the pool is not being in a tournament\n";
{
	/*
	 * REPORTED: "A 4th player has joined the pool but they didn't
	 * confirm. I wonder if the process is confusing and they thought
	 * they joined the tournament."
	 *
	 * They had every reason to. Joining flashed "You are in the pool."
	 * and the card it landed on said "You are in" -- two messages saying
	 * in -- while the confirm button sat in the SECOND card down, below
	 * the fold on a phone. The tournament then sat one short of drawing
	 * with somebody in the pool who believed they had entered it.
	 */
	$TP2 = (string) file_get_contents(__DIR__ . '/dhcarena-tournament.php');
	$code = preg_replace('#/\*.*?\*/#s', '', $TP2);

	/* The outstanding action comes before everything that only informs. */
	$actAt  = strpos($code, 'class="tn-act"');
	$cardAt = strpos($code, 'Your place in the pool');
	ok($actAt !== false, 'there is no prompt for an outstanding confirmation');
	ok($actAt !== false && $cardAt !== false && $actAt < $cardAt,
	   'the confirm prompt still sits below the cards, which is below the fold on a phone');
	ok(preg_match('/<div class="tn-act">.*?name="action" value="confirm".*?<\/form>/s', $code) === 1,
	   'the prompt does not carry the button, so it is a sign pointing at another card');

	/* And it only appears when something is actually owed. */
	ok(strpos($code, '<?php if ($needConfirm): ?>') !== false,
	   'the prompt is not gated on there being a confirmation outstanding');
	ok(strpos($code, 'dhcat_needs_confirm($conn, $user_id)') !== false,
	   'the page decides for itself what is owed instead of asking the shared test');

	/* "You are in" must not be said while a tournament is unconfirmed. */
	ok(strpos($code, "\$needConfirm ? 'In the pool' : 'You are in'") !== false,
	   'the pool card still says "You are in" while the tournament is unconfirmed, which is '
	 . 'the sentence that was believed');

	/* Joining says what is left rather than stopping at "in". */
	ok(strpos($code, 'One step left') !== false,
	   'joining the pool still reports as finished when a tournament is forming');

	/* The Arena page, where the player actually is, says it too. */
	$PR = (string) file_get_contents(__DIR__ . '/dhcarena-tournament-promo.php');
	ok(strpos($PR, 'You are in the pool, but not in this tournament.') !== false,
	   'the Arena panel says nothing about an outstanding confirmation');
	ok(strpos($ARENA, 'dhcat_needs_confirm($conn, $user_id)') !== false,
	   'the Arena page never asks whether a confirmation is owed');
	/* Defaulted and consumed, like the roster partial's inputs. */
	ok(strpos($PR, 'if (!isset($tnp_needs)) $tnp_needs = false;') !== false,
	   'the flag is not defaulted, so an undefined one decides which panel shows');
	ok(strpos($PR, 'unset($tnp_state, $tnp_needs, $tnp_match);') !== false,
	   'the flags are not consumed, so the admin page\'s second include inherits the first');
	ok(strpos($PR, 'if (!isset($tnp_match)) $tnp_match = null;') !== false,
	   'the match is not defaulted, so an undefined one decides which panel shows');

	/* Behaviourally: three states, three different panels. */
	$show = function ($state, $needs, $match = null) {
		$tnp_state = $state; $tnp_needs = $needs; $tnp_match = $match;
		ob_start(); include __DIR__ . '/dhcarena-tournament-promo.php';
		return preg_replace('#<style>.*?</style>#s', '', (string) ob_get_clean());
	};

	/* A DRAWN MATCH IS NOT "IN THE POOL". Before this, somebody with an
	   opponent and a running deadline got the blandest line in the set. */
	$tnpM = array('opponent' => 'g_fx_', 'slot_hour' => 1, 'opp_ack' => 1,
	              'deadline' => date('Y-m-d H:i:s', time() + 3600));
	ok(strpos($show('in', false, $tnpM), 'You have a match against g_fx_') !== false,
	   'a player with a drawn match is not told about their match');
	ok(strpos($show('in', false, $tnpM), 'You are in the pool. <a') === false,
	   'a player with a drawn match still gets the generic in-pool line');
	ok(strpos($show('in', false, $tnpM), ' CT') !== false,
	   'the suggested hour is unlabelled, so everybody outside Chicago reads it wrong');
	ok(strpos($show('in', false, $tnpM), 'data-dhcas-local') !== false,
	   'the time is not marked for the browser to restate locally');
	/* An outstanding confirmation still outranks it: you cannot be drawn
	   into a bracket you have not confirmed for. */
	ok(strpos($show('in', true, $tnpM), 'not in this tournament') !== false,
	   'a drawn match hides an outstanding confirmation, which comes first');
	ok(strpos($show('in', true),  'not in this tournament') !== false,
	   'a player with a confirmation owed gets the quiet in-pool panel');
	ok(strpos($show('in', false), 'not in this tournament') === false,
	   'a player with nothing owed is told they are not in the tournament');
	ok(strpos($show('out', false), 'Compete against other players') !== false,
	   'somebody outside the pool no longer gets the invitation');
}

echo "\nwho has confirmed, with faces, on both pages\n";
{
	/* One partial, two callers -- the roster is on the player page and
	   in the admin, and a second copy of this markup would drift the way
	   the rival card drifted from the standout row. */
	$render = function ($people, $confirmed) {
		$tnr_people = $people; $tnr_confirmed = $confirmed;
		ob_start(); include __DIR__ . '/dhcarena-tournament-roster.php';
		return (string) ob_get_clean();
	};
	$body = function ($html) { return preg_replace('#<style>.*?</style>#s', '', $html); };

	$ppl = array(
		7 => array('username'=>'oculusorbus','discord_id'=>'123','avatar'=>'abc','seed'=>2),
		9 => array('username'=>'vanwink','discord_id'=>'','avatar'=>'','seed'=>1),
		4 => array('username'=>'tallnupinks','discord_id'=>'','avatar'=>'','seed'=>0),
	);
	$h = $render($ppl, array(7, 9));
	ok(strpos($h, 'Confirmed (2)') !== false, 'the roster does not count the confirmed');
	ok(strpos($h, 'vanwink') < strpos($h, 'oculusorbus'),
	   'a drawn bracket is not listed in seed order');
	ok(strpos($h, 'Invited, not confirmed (1)') !== false
	   && strpos($h, 'tallnupinks') > strpos($h, 'Invited'),
	   'somebody who has not confirmed is listed among those who have');

	/* Before the draw every seed is 0, so a seeded order would be a lie. */
	$und = array(3 => array('username'=>'zeta','discord_id'=>'','avatar'=>'','seed'=>0),
	             1 => array('username'=>'alpha','discord_id'=>'','avatar'=>'','seed'=>0),
	             2 => array('username'=>'Mike','discord_id'=>'','avatar'=>'','seed'=>0));
	$u = $body($render($und, array(1,2,3)));
	ok(strpos($u,'alpha') < strpos($u,'Mike') && strpos($u,'Mike') < strpos($u,'zeta'),
	   'an undrawn roster is not alphabetical, so it looks ordered by something it is not');
	ok(strpos($u, 'class="s"') === false,
	   'a seed badge is shown before the bracket is drawn, when every seed is still 0');

	ok(strpos($render($ppl, array()), 'Nobody has confirmed yet') !== false,
	   'an empty roster renders as a bare heading');
	/* EVERY img HAS A SRC, which is the actual property. The first
	   version looked for icons/skull.png in the output and passed with
	   the template's fallback deleted -- avatar_url() has a skull
	   fallback of its own, so the needle was found whatever this file
	   did. */
	preg_match_all('/<img[^>]*>/', $body($render($ppl, array(7))), $imgs);
	ok(count($imgs[0]) === 3, 'the roster did not render one image per player');
	$blank = 0;
	foreach ($imgs[0] as $tag)
		if (!preg_match('/src="[^"]+"/', $tag)) $blank++;
	ok($blank === 0,
	   "$blank player image(s) rendered with an empty src, which is a broken image where a "
	 . 'face should be');
	$xss = array(1 => array('username'=>'<script>x</script>','discord_id'=>'','avatar'=>'','seed'=>0));
	ok(strpos($render($xss, array(1)), '<script>x') === false,
	   'a username is printed unescaped');
	/* Emitted once however many times it is included. */
	ok(substr_count($render($ppl, array(7)) . $render($ppl, array(9)), '<style>') === 0,
	   'the stylesheet is emitted again on a later include');

	/*
	 * SINGLE-GROUP MODE, for the enrolment pool. A pool has no second
	 * state -- dhcat_pool() only returns people who are in it -- so it
	 * is one labelled list with the Fighters count as the badge.
	 */
	$pool = array(
		4 => array('username'=>'tallnupinks','discord_id'=>'','avatar'=>'','fighters'=>36),
		9 => array('username'=>'vanwink','discord_id'=>'','avatar'=>'','fighters'=>5),
	);
	$tnr_people = $pool; $tnr_label = 'In the pool';
	ob_start(); include __DIR__ . '/dhcarena-tournament-roster.php';
	$pl = (string) ob_get_clean();
	ok(strpos($pl, 'In the pool (2)') !== false, 'the pool is not drawn as its own labelled list');
	ok(strpos($pl, 'Confirmed') === false,
	   'the pool is split into confirmed and not, which is a state a pool does not have');
	/*
	 * NOTHING AFTER THE NAME. The pool list shipped with each player's
	 * Fighter count as a bare "inguada 6", and the first thing asked
	 * was what the 6 meant. Everybody in the pool is already past the
	 * Crew requirement, so it answered a question nobody had.
	 */
	ok(strpos($pl, '36') === false && strpos($pl, '>5<') === false,
	   'the pool list still prints a number after the name');
	preg_match_all('#<span class="s">#', $pl, $bm);
	ok($bm[0] === array(), 'a badge is still rendered on a pool entry');

	/*
	 * AND THE INPUTS ARE CONSUMED. Both pages include this twice in one
	 * request. These are plain globals, so $tnr_confirmed left over from
	 * the first include silently put the second into split mode.
	 */
	$tnr_people = $ppl; $tnr_confirmed = array(7);
	ob_start(); include __DIR__ . '/dhcarena-tournament-roster.php'; ob_end_clean();
	$tnr_people = $pool; $tnr_label = 'In the pool';
	ob_start(); include __DIR__ . '/dhcarena-tournament-roster.php';
	$after = (string) ob_get_clean();
	ok(strpos($after, 'Confirmed') === false,
	   'a pool rendered after a confirmed list inherits its split, so everybody shows as '
	 . 'not yet confirmed');
	ok(strpos($after, 'In the pool (2)') !== false,
	   'the pool label did not survive a previous include on the same page');

	/* And both pages actually use it. Read here rather than relying on
	   a $TPG defined further down the file -- it was undefined at this
	   point and strpos(null, ...) reported a failure that was mine. */
	foreach (array('dhcarena-tournament.php', 'admin-arena-tournament-run.php') as $pg) {
		$src = (string) file_get_contents(__DIR__ . '/' . $pg);
		ok(substr_count($src, "dhcarena-tournament-roster.php'") === 2,
		   "$pg does not draw both the confirmed list and the pool");
		ok(strpos($src, "\$tnr_badge = 'fighters'") === false,
		   "$pg still asks for a Fighters count beside each name");
	}
	/* The pool list must not be hidden behind "you are already in". */
	$tp = (string) file_get_contents(__DIR__ . '/dhcarena-tournament.php');
	$poolCard = substr($tp, (int)strpos($tp, 'Your place in the pool'), 2400);
	$joinAt = strpos($poolCard, 'Join the pool</button>');
	$listAt = strpos($poolCard, "\$tnr_label = 'In the pool'");
	ok($joinAt !== false && $listAt !== false && $listAt > $joinAt,
	   'the pool list sits inside the already-joined branch, so the people it is meant to '
	 . 'convince never see it');
	/* And it is gated on there BEING a pool, not switched off -- the
	   placement check above passes just as happily on a dead branch. */
	ok(preg_match('/<\?php if \(\$pool\): \?>\s*<div style="margin-top:14px">/', $tp) === 1,
	   'the pool block is not gated on $pool, so it is either always drawn or never');
	/* The partial owns its own colours, like the promo one. */
	$ROS = (string) file_get_contents(__DIR__ . '/dhcarena-tournament-roster.php');
	ok(preg_match('/var\(--[a-z0-9-]+\)/', $ROS) !== 1,
	   'a colour token in the roster has no fallback, so it renders wrong on the admin page');
}

echo "\nthe invitation has one copy, reviewable in the admin\n";
/*
 * The owner reviews the wording on the admin page. If that were a
 * second copy of the markup it would drift from the real one within
 * a week, and then the thing being reviewed is not the thing players
 * get. One partial, two callers.
 */
$PROMO = (string) file_get_contents(__DIR__ . '/dhcarena-tournament-promo.php');
ok(strpos($ARENA, "include __DIR__ . '/dhcarena-tournament-promo.php'") !== false,
   'the Arena page has its own copy of the invitation markup');
ok(strpos($ADM2, "include __DIR__ . '/dhcarena-tournament-promo.php'") !== false,
   'the admin review card does not use the real partial, so it reviews a copy');
ok(strpos($ARENA, 'a-tn-go') === false,
   'the Arena page still carries panel markup that now lives in the partial');
/* It lands on pages with different palettes, so no bare token. */
ok(preg_match('/var\(--[a-z0-9-]+\)/', $PROMO) !== 1,
   'a colour token in the partial has no fallback, so it renders wrong off the Arena page');
/* Comments stripped: the note explaining this names .arena-wrap, and
   the assertion matched its own explanation. Second time today. */
$promoCode = preg_replace('#/\*.*?\*/#s', '', $PROMO);
ok(strpos($promoCode, 'arena-wrap') === false,
   'the partial is still scoped to .arena-wrap, so it is invisible on the admin page');
/*
 * AND IT MUST NOT BORROW A CLASS EITHER.
 *
 * The tiles were .a-stat, whose real rules -- display:flex on the
 * row, display:block on the number, the border -- live in
 * dhcarena.php under .arena-wrap. Inside the Arena the panel
 * inherited them and looked right; on the admin page it rendered as
 * "72hTo play a round" with no borders. The token fallbacks were
 * only half the job: a shared partial cannot depend on a class its
 * host happens to define, and a-tn* is the only namespace it owns.
 */
preg_match_all('/class="([^"]*)"/', $PROMO, $cm);
$borrowed = array();
foreach ($cm[1] as $attr)
	foreach (preg_split('/\s+/', trim($attr)) as $cls)
		if ($cls !== '' && strpos($cls, 'a-') === 0 && strpos($cls, 'a-tn') !== 0)
			$borrowed[$cls] = true;
ok(!$borrowed,
   'the partial uses ' . implode(', ', array_keys($borrowed))
   . ' from the Arena page stylesheet, which does not exist where the admin page renders it');
/* The specific property whose absence produced the reported mess. */
ok(preg_match('/\.a-tn-stat b\{[^}]*display:block/', $PROMO) === 1,
   'the tile number is not display:block, so it runs into its own label');
/* The style block must survive whichever state renders first. */
ok(strpos($PROMO, "if (!defined('TNP_CSS_DONE')):") !== false,
   'including the partial three times on the admin page emits the stylesheet three times');
ok(strpos($PROMO, "href=\"dhcarena-tournament.php\"") !== false
   && strpos($PROMO, 'https://www.skulliance.io/staking/dhcarena-tournament.php') === false,
   'the partial uses an absolute link, which can hop hosts and sign the player out');

echo "\na DM is not a delivery guarantee\n";
/*
 * RAISED: "Not everyone is going to have dms turned on for skull bot
 * or the server."
 *
 * Right, and the consequence was not just a missed notification.
 * sendDM() returned nothing and checked nothing, so a refusal
 * (Discord 50007, "Cannot send messages to this user") looked
 * exactly like a delivery. The sweep reported "4 DMs sent", the
 * player never heard anything, and the deadline then forfeited them
 * for not turning up to a match they were never told about.
 */
$MSG = (string) file_get_contents(__DIR__ . '/message.php');
ok(strpos($MSG, 'return is_array($sent) && isset($sent["id"]);') !== false,
   'sendDM still swallows the result, so a closed DM is indistinguishable from a delivered one');
ok(strpos($MSG, 'if (!isset($newDM["id"])) return false;') !== false,
   'sendDM reports success even when the DM channel could not be opened');
ok(strpos($DB, '$u =& dhcat_unreachbuf(); $u[(int)$user_id] = true;') !== false,
   'nothing records who could not be reached');
ok(strpos($ADM2, 'Could not DM: ') !== false,
   'the admin page never names the players who were not reachable');
/* Error, not Exception: a TypeError in the sender would end the sweep. */
ok(strpos($DB, 'catch (\\Throwable $e) { $ok = false; }') !== false,
   'dhcat_dm catches only Exception, so an Error in the sender kills the whole notify sweep');

/* The fallback that actually reaches a closed-DM member. */
ok(strpos($DB, "'dhcarena',") !== false && strpos($DB, 'function dhcat_announce_round') !== false,
   'there is no non-DM route to a player, so DMs off means never being told at all');
ok(strpos($DB, "'<@' . \$d . '>'") !== false,
   'the channel post does not mention the players, so it notifies nobody');
/* One post per round, claimed by an INSERT that fails on a duplicate. */
ok(strpos($DB, '"ann:$tid:$round"') !== false
   && strpos($DB, "INSERT INTO dhc_tournament_flags (k, v)") !== false,
   'the pairings post is not flagged, so pressing the button twice posts it twice');
ok(strpos($DB, 'if ((int)$m[\'status\'] === 3 || !$a || !$b) continue;') !== false,
   'a bye is announced as a pairing');
/* dhcat_round_name takes the bracket size FIRST. */
ok(strpos($DB, 'dhcat_round_name($bSize, $round)') !== false,
   'the round name is called with its arguments the wrong way round');

echo "\nconfirming actually seats you\n";
/*
 * REPORTED: "I'm in button does nothing."
 *
 * dhcat_invite() is the only other writer of dhc_tournament_players
 * and it runs ONCE, over the pool as it stood when enrolment opened.
 * The first tournament was opened before anybody had joined, so that
 * table was empty, and dhcat_confirm() was a bare UPDATE -- it
 * matched no rows, set nothing, and returned void. The button came
 * back unchanged every time with no error anywhere on the page.
 */
class CfRes {
	public $num_rows; private $rows;
	public function __construct($rows) { $this->rows = $rows; $this->num_rows = count($rows); }
	public function fetch_assoc() { return array_shift($this->rows); }
}
class CfConn {
	public $error = '', $insert_id = 0, $log = array();
	public $status = 0;        /* the forming tournament */
	public $inPool = true;     /* is the user eligible */
	public $seated = false;    /* does a players row exist */
	public $confirmed = false;
	public function query($sql) {
		$this->log[] = preg_replace('/\s+/', ' ', trim($sql));
		if (strpos($sql, 'FROM dhc_tournaments WHERE id') !== false)
			return new CfRes(array(array('id'=>1,'status'=>$this->status,'size'=>0,'round'=>0)));
		if (strpos($sql, 'FROM dhc_tournament_enrol e') !== false)
			return new CfRes($this->inPool ? array(array('id'=>7,'username'=>'x','discord_id'=>'','avatar'=>'','fighters'=>3)) : array());
		if (strpos($sql, 'INSERT IGNORE INTO dhc_tournament_players') !== false) { $this->seated = true; return new CfRes(array()); }
		if (strpos($sql, 'UPDATE dhc_tournament_players SET confirmed_at') !== false) {
			if ($this->seated) $this->confirmed = true;      /* an UPDATE needs a row */
			return new CfRes(array());
		}
		if (strpos($sql, 'confirmed_at IS NOT NULL') !== false)
			return new CfRes($this->confirmed ? array(array('user_id'=>7)) : array());
		return new CfRes(array());
	}
}

/* The exact reported case: forming tournament, in the pool, no seat. */
$c = new CfConn(); $why = 'untouched';
ok(dhcat_confirm($c, 1, 7, $why) === true,
   'confirming does nothing when the players row was never created, which is every player who joined the pool after enrolment opened');
ok($why === '', 'a successful confirm still reports a reason');
$ins = false; foreach ($c->log as $q) if (strpos($q, 'INSERT IGNORE INTO dhc_tournament_players') !== false) $ins = true;
ok($ins, 'confirming never creates the missing seat, so it can only ever work for people who were already invited');

/* The pool is the gate: not in it, not seated. */
$c = new CfConn(); $c->inPool = false; $why = '';
ok(dhcat_confirm($c, 1, 7, $why) === false && strpos($why, 'not in the pool') !== false,
   'somebody who never joined the pool is seated anyway by pressing confirm');
$ins = false; foreach ($c->log as $q) if (strpos($q, 'INSERT IGNORE') !== false) $ins = true;
ok(!$ins, 'a non-member still gets a row written for them');

/* And a tournament past forming cannot be joined late. */
$c = new CfConn(); $c->status = 1; $why = '';
ok(dhcat_confirm($c, 1, 7, $why) === false && strpos($why, 'not forming') !== false,
   'a running tournament still accepts confirmations, which seats somebody into a drawn bracket');

/* The page has to show the result of all that. */
$TPG = (string) file_get_contents(__DIR__ . '/dhcarena-tournament.php');
ok(strpos($TPG, "\$_SESSION['tn_flash'] = \$flash;") !== false,
   'the handler redirects with the message in a local variable, so every button on the page is silent');
ok(strpos($TPG, "unset(\$_SESSION['tn_flash']);") !== false,
   'the flash is never cleared, so it repeats on every later page view');
ok(strpos($TPG, "'Could not confirm: ' . \$cwhy") !== false,
   'the page says Confirmed whether or not anything was written');
ok(strpos($TPG, "elseif (\$state === 'in'):") !== false,
   'the confirm button is offered to people who are not in the pool, where it cannot work');

/* The page told the player to find 8 people when 4 draws it. */
/* Comments stripped first: the note explaining this bug names the
   constant, and the assertion matched its own explanation. */
$formCard = substr($TPG, (int)strpos($TPG, 'A tournament is forming'), 1400);
$formCard = preg_replace('#/\*.*?\*/#s', '', $formCard);
ok(strpos($formCard, 'DHCAT_TARGET') === false,
   'the forming card counts toward DHCAT_TARGET, which is the size it aims for and not the number it waits for');
ok(strpos($TPG, 'DHCAT_MIN_PLAYERS - $cN') !== false,
   'nothing on the page says how many more confirmations actually draw the bracket');
/* Same rule for the DMs: a Discord message is player-facing copy. */
$dmText = '';
foreach (explode("dhcat_dm(", $DB) as $k => $chunk) if ($k) $dmText .= substr($chunk, 0, 400);
ok(strpos($dmText, ' -- ') === false,
   'a tournament DM contains a literal double hyphen, which reads as a typo in Discord');

/* Literal "--" in copy a player reads looks like a typo on a phone. */
$body = substr($TPG, (int)strpos($TPG, '<div class="row">'));
$body = preg_replace('/<\?php.*?\?>/s', '', $body);
$body = preg_replace('#/\*.*?\*/#s', '', $body);
ok(strpos($body, ' -- ') === false,
   'player-facing copy still contains a literal double hyphen, which reads as a typo');

echo "\nthere is a way back to your own match\n";
/*
 * A bracket match carries a deadline, and the only route back to it
 * was a Discord DM. It is a nav chip now -- the tenth, against that
 * file's own advice, because every other chip is somewhere you choose
 * to go and this is somewhere you are expected.
 */
$NAV = (string) file_get_contents(__DIR__ . '/dhc-nav.php');
ok(strpos($NAV, "'tournament' => array('dhcarena-tournament.php', 'Tournament', 'compete'") !== false,
   'the tournament is not on the DHC nav, so the only route back to a timed match is a DM');
/* Gated: a guest has no Crew, and the flag is what sends them to sign-in. */
ok(preg_match("/'tournament'\s*=>\s*array\([^)]*'compete',\s*1,/", $NAV) === 1,
   'the tournament chip is ungated, so a guest is walked into the login redirect instead of the sign-in page');
$TP = (string) file_get_contents(__DIR__ . '/dhcarena-tournament.php');
ok(strpos($TP, "\$dhcnav_at = 'tournament'") !== false,
   'the tournament page does not carry the strip, so the chip is a one-way door');
/* Relative, because the login cookie is host-only. */
ok(strpos($NAV, "'https://www.skulliance.io/staking/dhcarena-tournament.php'") === false,
   'the chip uses an absolute href, which can hop hosts and sign the player out');

/* And the page is a player page now, not an admin URL somebody typed. */
ok(strpos($TP, "if (!empty(\$tn_rights['ok'])):") !== false,
   'a player with a half-migrated database is shown the CREATE TABLE script');

echo "\nheader.php cannot overwrite a page variable\n";
/*
 * THE ACTUAL BUG BEHIND "Open enrollment is disabled".
 *
 * header.php is included, not called, so it runs in the including
 * page's scope and every variable it touches is that page's variable.
 * It looped `foreach ($tabs as $t)`, and this page had already done
 * `$t = dhcat_current($conn)` above the include. After the nav
 * rendered, $t was the last tab pair -- array(0 => url, 1 => label).
 *
 * So the page reported a tournament that did not exist, disabled
 * Open enrolment because one was "already open", warned "Undefined
 * array key id", and finally printed "Keys found: 0, 1", which is
 * what gave it away. Nothing was wrong with the database at all.
 *
 * This finds the next one: a variable assigned before the include,
 * read after it, and also written by header.php.
 */
function harness_vars($src, $assigned) {
	$v = array();
	if ($assigned) {
		if (preg_match_all('/\$([a-zA-Z_]\w*)\s*=[^=]/', $src, $m)) $v = array_merge($v, $m[1]);
		if (preg_match_all('/\bas\s+\$([a-zA-Z_]\w*)/', $src, $m)) $v = array_merge($v, $m[1]);
	} elseif (preg_match_all('/\$([a-zA-Z_]\w*)/', $src, $m)) {
		$v = $m[1];
	}
	return array_unique($v);
}
$HDR = (string) file_get_contents(__DIR__ . '/header.php');
$hdrWrites = harness_vars($HDR, true);
foreach (array('admin-arena-tournament-run.php', 'dhcarena-tournament.php',
               'admin-arena-tournament.php') as $page) {
	$src = (string) file_get_contents(__DIR__ . '/' . $page);
	$cut = strpos($src, "include 'header.php'");
	if ($cut === false) continue;
	$clash = array_intersect(
		harness_vars(substr($src, 0, $cut), true),   /* set before the include */
		harness_vars(substr($src, $cut), false),     /* and still read after it */
		$hdrWrites);                                 /* and header.php writes it */
	ok(!$clash, "$page keeps " . implode(', ', array_map(function ($v) { return '$' . $v; }, $clash))
	            . ' across include header.php, which overwrites it');
}
/* And the leak is closed at its source, not just dodged here. */
ok(strpos($HDR, 'foreach ($tabs as $t)') === false,
   'header.php still binds the nav loop to $t, so it clobbers that variable in every page that includes it');

echo "\nthe tournament moves itself, but only the clockwork\n";
$DB  = file_get_contents(__DIR__ . '/dhcarena-tournament-db.php');
$TPG = file_get_contents(__DIR__ . '/dhcarena-tournament.php');
$ARN = file_get_contents(__DIR__ . '/dhcarena.php');

ok(strpos($DB, 'function dhcat_tick') !== false,
   'there is no dhcat_tick, so nothing moves without an admin pressing a button');
ok(strpos($TPG, 'dhcat_tick($conn)') !== false,
   'the bracket page does not tick, so it shows the bracket as it was last swept');
ok(strpos($ARN, 'dhcat_tick($conn)') !== false,
   'the Arena page does not tick, and it is the busier of the two entry points');

/* THE OWNER'S CALL, ENCODED. Sweeping and advancing are clockwork and run
   themselves; opening enrolment, inviting and drawing are judgement about
   whether there are enough players yet -- holding out for more than four is
   a decision, not a timer. A tick that started tournaments would take that
   away silently, and the next person to read this file should find out from
   a failing check rather than from a bracket that drew itself. */
$tick = substr($DB, strpos($DB, 'function dhcat_tick'));
$tick = substr($tick, 0, strpos($tick, "\n}"));
foreach (array('dhcat_open', 'dhcat_start', 'dhcat_invite') as $fn) {
	ok(strpos($tick, $fn . '(') === false,
	   "dhcat_tick calls $fn(), which takes bracket creation out of the owner's hands");
}
foreach (array('dhcat_sweep_deadlines', 'dhcat_advance_round') as $fn) {
	ok(strpos($tick, $fn . '(') !== false,
	   "dhcat_tick does not call $fn(), so that half still needs an admin");
}
ok(strpos($tick, 'dhcat_off($conn)') !== false,
   'the tick ignores the kill switch, so turning tournaments off does not stop it');

/* UNATTENDED MEANS CONCURRENT. Both writes were safe only by having a single
   caller; the tick runs them from whichever page loads first. */
ok(strpos($DB, 'WHERE id=$tid AND round=$round') !== false,
   'advancing is not conditional on the round it read, so two page loads can build the same round twice');
ok(strpos($DB, 'AND winner_id IS NULL') !== false,
   'a forfeit can overwrite a result recorded between the read and the write');

/*
 * THE INVITATION BELONGS ON THE ARENA, NOT ON THE BOSSES.
 *
 * ASKED FOR: "Remove tournament announcement from bosses." dhcarena.php
 * serves both screens and the include was not gated on which, so a
 * tournament match card sat between the Bosses blurb and the Crew
 * picker -- an invitation to a different game, above the thing you came
 * to do, on a page whose own panel says your Arena Crew is untouched.
 */
$tnpHost = harness_strip_comments((string) @file_get_contents(__DIR__ . '/dhcarena.php'));
ok($tnpHost !== '', 'dhcarena.php could not be read');
ok(preg_match('~if \(!\$IS_BOSS && !\$dhca_guest && \$user_id && count\(\$crew\) >= DHCA_CREW_SIZE\) \{~', $tnpHost) === 1,
   'the tournament panel is not gated on $IS_BOSS, so it renders on the Bosses page as well '
 . 'as the Arena');
/* AND IT IS STILL ON THE ARENA. Gating it off both screens would be the
   easy way to pass the check above and would delete the feature. */
$tnpAt = strpos($tnpHost, "include __DIR__ . '/dhcarena-tournament-promo.php';");
ok($tnpAt !== false,
   'dhcarena.php no longer includes the tournament panel at all, so nobody can enrol');

echo "\n" . ($fail ? "FAILED: $fail check(s)\n" : "all tournament checks passed\n");
exit($fail ? 1 : 0);
