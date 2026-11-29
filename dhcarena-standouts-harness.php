<?php
/* dhcarena-standouts-harness.php - CLI only. No database, no network.
 *
 * The three flags on a rival card: Arch nemesis, Tormentor, Sitting duck.
 *
 * WHAT GOES WRONG HERE IS A LABEL ON A PERSON. These words are attached
 * to real players, in public, by name, and two of them are judgements:
 * Tormentor says somebody beats you and Sitting duck says you beat them.
 * The arithmetic deciding who wears which has to be right, because the
 * failure is not a wrong number on a page -- it is calling somebody a
 * sitting duck when you are 5-6 against them.
 *
 * That exact trap has already been hit once on this platform: the rivalry
 * panel took "best against" as the max of (won - lost) without requiring
 * a winning record, and called a 5-6 pairing a best.
 *
 * dhca_standouts() is run against a fake mysqli, so this is the shipping
 * function rather than a copy of its reasoning.
 *
 * Usage: php dhcarena-standouts-harness.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fail = 0;
function ok($cond, $what) { global $fail; if (!$cond) { $fail++; echo "  FAIL  $what\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/dhcarena-lib.php';

class SoRes {
	private $rows; private $i = 0;
	public function __construct($rows) { $this->rows = $rows; $this->num_rows = count($rows); }
	public $num_rows = 0;
	public function fetch_assoc() { return $this->i < count($this->rows) ? $this->rows[$this->i++] : null; }
}
/* Answers the two queries dhca_standouts() makes, and counts them. */
class SoConn {
	public $pairs; public $crew; public $queries = 0; public $sql = array();
	public function __construct($pairs, $crew) { $this->pairs = $pairs; $this->crew = $crew; }
	public function query($sql) {
		$this->queries++; $this->sql[] = $sql;
		if (strpos($sql, 'dhc_arena_battles') !== false) {
			$out = array();
			foreach ($this->pairs as $p) {
				/* The HAVING the real query applies -- the LOWER of the two
				   bars, since instigator is the one that looks below the
				   other three. Hardcoding DHCA_NEMESIS_MIN here made that
				   flag untestable: the stub filtered out every row it
				   could ever have been awarded on. */
				if ($p[1] < min(DHCA_NEMESIS_MIN, DHCA_INSTIGATOR_MIN)) continue;
				$out[] = array('user_id' => $p[0], 'username' => 'u' . $p[0],
				               'discord_id' => '1', 'avatar' => 'a',
				               'battles' => $p[1], 'my_wins' => $p[2], 'their_wins' => $p[3],
				               'they_attacked' => isset($p[4]) ? $p[4] : 0,
				               'last_at' => isset($p[5]) ? $p[5] : date('Y-m-d', strtotime('-1 day')));
			}
			return new SoRes($out);
		}
		/* TWO DIFFERENT QUERIES HIT dhc_fighters. The count/best one, and
		   dhca_lethality()'s, which wants traits. Answering both with the
		   same rows handed lethality a NULL traits column for everybody,
		   so every player scored identically and the bug this is here to
		   catch stayed invisible. */
		if (strpos($sql, 'disassembled_at IS NULL') !== false) {
			$out = array(); $fid = 1;
			foreach ($this->crew as $uid => $n)
				for ($i = 0; $i < $n; $i++)
					$out[] = array('id' => $fid++, 'user_id' => $uid,
					               /* a real slug, or the build falls back to base stats */
					               'traits' => json_encode(array('weapon' => 'bio-weapon-strap')));
			return new SoRes($out);
		}
		if (strpos($sql, 'dhc_fighters') !== false) {
			$out = array();
			foreach ($this->crew as $uid => $n) {
				$out[] = array('user_id' => $uid, 'fighters' => $n, 'best' => 100);
			}
			return new SoRes($out);
		}
		return false;
	}
}

/* pairs: user_id, battles, my_wins, their_wins */
function so($pairs, $crew = null) {
	if ($crew === null) {
		$crew = array();
		foreach ($pairs as $p) $crew[$p[0]] = DHCA_CREW_SIZE;
	}
	$c = new SoConn($pairs, $crew);
	$r = dhca_standouts($c, 7);
	$r['_conn'] = $c;
	return $r;
}
$who = function ($row) { return $row ? (int)$row['user_id'] : 0; };

echo "a word is only earned by a one-sided record\n";
{
	/*
	 * 6-5 IS NOT A TORMENTOR AND 5-6 IS NOT A SITTING DUCK. Taking the
	 * worst and best of a set regardless of sign is how the rivalry panel
	 * came to call a losing record somebody's best.
	 */
	$r = so(array(array(1, 11, 6, 5), array(2, 11, 5, 6)));
	ok($who($r['duck']) === 1, 'the only winning record (6-5) is not the sitting duck');
	ok($who($r['tormentor']) === 2, 'the only losing record (5-6) is not the tormentor');

	/* All winning: nobody is a tormentor, however narrow the worst is. */
	$r = so(array(array(1, 20, 18, 2), array(2, 20, 11, 9)));
	ok($r['tormentor'] === null,
	   'a player you are 11-9 UP on was called your tormentor because it was your worst record');
	ok($who($r['duck']) === 1, 'the best winning record is not the duck');

	/* All losing: nobody is a duck. */
	$r = so(array(array(1, 20, 2, 18), array(2, 20, 9, 11)));
	ok($r['duck'] === null,
	   'a player you are 9-11 DOWN to was called a sitting duck because it was your best record');
	ok($who($r['tormentor']) === 1, 'the worst losing record is not the tormentor');

	/* Dead even is neither. */
	$r = so(array(array(1, 10, 5, 5)));
	ok($r['tormentor'] === null && $r['duck'] === null, 'a 5-5 record earned a word');
	ok($who($r['nemesis']) === 1, 'the only opponent is not the nemesis');
}

echo "\nthe same person can never be both\n";
{
	/* Mutually exclusive by construction: one needs wins > losses and the
	   other needs losses > wins. Checked anyway, because the day somebody
	   loosens either condition this is the first thing to break. */
	foreach (array(array(array(1, 9, 9, 0)),
	               array(array(1, 9, 0, 9)),
	               array(array(1, 20, 11, 9), array(2, 20, 9, 11))) as $set) {
		$r = so($set);
		ok(!($r['tormentor'] && $r['duck'] && $who($r['tormentor']) === $who($r['duck'])),
		   'one player is wearing Tormentor and Sitting duck at once');
	}
}

echo "\nthe nemesis can wear a second word, and usually does\n";
{
	/* Whoever you fight most is whoever you have the most record against,
	   so the card has to be able to carry two chips. */
	$r = so(array(array(1, 60, 25, 35), array(2, 6, 5, 1)));
	ok($who($r['nemesis']) === 1, 'the 60-battle pairing is not the nemesis');
	ok($who($r['tormentor']) === 1, 'the nemesis is not also recognised as the tormentor');
	ok($who($r['duck']) === 2, 'the 5-1 record is not the duck');
}

echo "\nnobody is flagged on too little evidence\n";
{
	/* DHCA_NEMESIS_MIN battles, the same bar the nemesis has always had. */
	$r = so(array(array(1, DHCA_NEMESIS_MIN - 1, 0, DHCA_NEMESIS_MIN - 1)));
	ok($r['nemesis'] === null && $r['tormentor'] === null && $r['duck'] === null,
	   'a pairing under ' . DHCA_NEMESIS_MIN . ' battles was flagged');
	$r = so(array(array(1, DHCA_NEMESIS_MIN, 0, DHCA_NEMESIS_MIN)));
	ok($who($r['tormentor']) === 1, 'exactly ' . DHCA_NEMESIS_MIN . ' battles is not enough');
	/* The bar above is applied by the FAKE connection, because a stub
	   cannot run SQL -- so the real query's HAVING has to be read out of
	   the source or dropping it would pass here. */
	$lib = file_get_contents(__DIR__ . '/dhcarena-lib.php');
	$fn  = substr($lib, strpos($lib, 'function dhca_standouts('));
	$fn  = substr($fn, 0, strpos($fn, "\n}"));
	/* The floor is the LOWER of the two bars now that instigator looks
	   below the other three, so the literal changed -- but there still
	   has to be one, and it still has to be derived from both. */
	ok(strpos($fn, 'HAVING battles >= $floor') !== false,
	   'the aggregate no longer filters on a minimum number of battles');
	ok(strpos($fn, '$floor = min($min, (int)DHCA_INSTIGATOR_MIN);') !== false,
	   'the floor is not derived from both bars, so raising one silently stops filtering '
	 . 'or starts hiding the flag that needs the lower one');
	/* And the three that describe a record still demand one. */
	ok(strpos($fn, "if (\$r['battles'] < \$min) continue;") !== false,
	   'lowering the aggregate floor let nemesis, tormentor and duck be awarded on '
	 . 'fewer battles than they require');
	ok(strpos($fn, '$min = (int)DHCA_NEMESIS_MIN;') !== false,
	   'the minimum is not DHCA_NEMESIS_MIN, so it can drift from the nemesis bar');

	/* And nobody who cannot field a Crew, because the card is a button
	   that starts a battle -- the same bar dhca_opponents() applies. */
	$r = so(array(array(1, 20, 2, 18), array(2, 20, 18, 2)),
	        array(1 => DHCA_CREW_SIZE - 1, 2 => DHCA_CREW_SIZE));
	ok($r['tormentor'] === null,
	   'somebody with fewer than ' . DHCA_CREW_SIZE . ' Fighters was pinned, and they cannot be fielded');
	ok($who($r['duck']) === 2, 'the player who CAN be fielded was dropped too');
}

echo "\na flagged card keeps every number an ordinary one has\n";
{
	/*
	 * REPORTED, twice, with screenshots: "Lethality zero? How? everyone
	 * else has a score." The arch nemesis and the sitting duck both
	 * printed "lethality 0" beside rivals showing five figures.
	 *
	 * dhca_standouts() builds its own row, and the picker SWAPS IT IN
	 * over the one dhca_opponents() built -- it has to, that is where
	 * the record lives -- so any key missing here is lost from a card
	 * that was rendering correctly a moment earlier. Adding lethality
	 * to dhca_nemesis() and not to this one is exactly the drift the
	 * note in dhca_nemesis() warns about.
	 *
	 * So the shapes are compared, rather than lethality being spot
	 * checked: the next key added to one of them has the same problem.
	 */
	$r = so(array(array(1, 20, 2, 18), array(2, 20, 18, 2), array(3, 40, 20, 20)));
	foreach (array('nemesis', 'tormentor', 'duck') as $k) {
		if (!$r[$k]) continue;
		ok(isset($r[$k]['lethality']),
		   "the $k row has no lethality at all, so the card shows nothing where every "
		 . 'other rival shows a number');
		ok((int)$r[$k]['lethality'] > 0,
		   "the $k row carries lethality 0 while its Fighters score above zero");
	}
	/* Every key an ordinary rival card reads must survive the swap. */
	$needed = array('user_id','username','discord_id','avatar','fighters','best','lethality');
	foreach (array('nemesis','tormentor','duck') as $k) {
		if (!$r[$k]) continue;
		$missing = array_values(array_diff($needed, array_keys($r[$k])));
		ok(!$missing, "the $k row is missing " . implode(', ', $missing)
		 . ' -- the picker swaps this row in, so the card loses them');
	}
}

echo "\nan instigator is a rivalry that has not happened yet\n";
{
	$recent = date('Y-m-d H:i:s', strtotime('-2 days'));
	$stale  = date('Y-m-d H:i:s', strtotime('-' . (DHCA_INSTIGATOR_DAYS + 10) . ' days'));
	/* pairs: id, battles, my_wins, their_wins, they_attacked, last_at */
	$r = so(array(array(1, 20, 2, 18), array(7, 2, 0, 2, 2, $recent)));
	ok($r['instigator'] && (int)$r['instigator']['user_id'] === 7,
	   'somebody who has come at you twice recently is not flagged as an instigator');
	ok((int)$r['nemesis']['user_id'] !== 7 && (int)$r['tormentor']['user_id'] !== 7,
	   'the instigator was also awarded a flag that needs a record, so one player wears two '
	 . 'contradictory labels');

	/* Below the bar on initiations: they fought you, they did not come for you. */
	$r = so(array(array(7, 2, 1, 1, 1, $recent)));
	ok(!$r['instigator'], 'one attack reads as a pattern');

	/* Old news is not a warning. */
	$r = so(array(array(7, 2, 0, 2, 2, $stale)));
	ok(!$r['instigator'], 'somebody who came at you months ago still reads as a threat forming');

	/* Enough history and they belong to one of the other three. */
	$r = so(array(array(7, DHCA_NEMESIS_MIN, 1, 2, 3, $recent)));
	ok(!$r['instigator'],
	   'a player with a full record is still called an instigator, so the flag that means '
	 . '"not yet a rivalry" lands on an actual rivalry');

	/* The more persistent of two gets the word. */
	$r = so(array(array(7, 2, 0, 2, 2, $recent), array(8, 2, 0, 2, 2, $recent)));
	ok($r['instigator'], 'two equally persistent newcomers produced no flag at all');
	/* And it still needs a Crew, like every other flag. */
	$r = so(array(array(7, 2, 0, 2, 2, $recent)), array(7 => DHCA_CREW_SIZE - 1));
	ok(!$r['instigator'], 'an instigator who cannot field a Crew is still offered as a rival');
}

echo "\nthree flags, one query\n";
{
	/*
	 * THE PROPERTY IS "CONSTANT", NOT "TWO".
	 *
	 * One aggregate, one crew lookup, one lethality lookup -- a query
	 * per flag, or per flagged player, is what dhca_fighter_perf()
	 * exists to avoid. Pinning the literal 2 meant adding lethality
	 * failed this test for being a third BULK query, which is not the
	 * thing worth preventing. So it is measured against a bigger input
	 * instead: four flags over eight candidates still costs the same.
	 */
	$r = so(array(array(1, 20, 2, 18), array(2, 20, 18, 2), array(3, 40, 20, 20)));
	$small = $r['_conn']->queries;
	$big = so(array(array(1, 20, 2, 18), array(2, 20, 18, 2), array(3, 40, 20, 20),
	                array(4, 30, 10, 20), array(5, 9, 1, 8), array(6, 12, 7, 5),
	                array(7, 2, 0, 2, 2), array(8, 2, 1, 1, 2)));
	ok($small === $big['_conn']->queries,
	   'dhca_standouts() made ' . $small . ' queries for three candidates and '
	 . $big['_conn']->queries . ' for eight, so the cost grows with the pool');
	ok($small <= 3,
	   'dhca_standouts() made ' . $small . ' queries; three bulk lookups is the budget');
	/* QUERIES that touch the table, not mentions of it: the aggregate is
	   a UNION ALL and names dhc_arena_battles twice inside one statement,
	   so counting the string said "two" for correct code. */
	$hits = 0;
	foreach ($r['_conn']->sql as $q) if (strpos($q, 'dhc_arena_battles') !== false) $hits++;
	ok($hits === 1, 'the battle aggregate runs ' . $hits . ' times; once is enough for all three');
}

echo "\nflags are highlighted in place, not clustered at the top\n";
{
	/*
	 * THE LIST'S OWN ORDER IS THE ONE A PLAYER READS IT IN. Hoisting
	 * three cards to the front to cluster the labels reorders everybody
	 * else for the sake of a mark on a card.
	 *
	 * BUT A FLAG ON A CARD THAT NEVER RENDERS IS THE FEATURE FAILING
	 * SILENTLY, which is why the nemesis was hoisted originally:
	 * dhca_opponents() returns only the two dozen most lethal players, so
	 * the person you have a history with is very often not on the screen
	 * at all. A flagged rival who is missing still has to be inserted --
	 * at the place their own lethality puts them.
	 *
	 * THE KEY CHANGED. This ordered on rarity until the owner pointed out
	 * that rarity is not an input to the battle engine, so a new player
	 * with one lucky pull outranked a Crew that would beat you. Both the
	 * list and this insertion moved to lethality together; they have to,
	 * or a spliced-in standout sorts against a number nobody else has.
	 *
	 * The placement block is LIFTED OUT OF THE PAGE and run, rather than
	 * reasoned about: it is the only part of this that reorders a list.
	 */
	$src = file_get_contents(__DIR__ . '/dhcarena.php');
	$a = strpos($src, 'foreach ($standTags as $sid => $st) {');
	$b = strpos($src, '$foesList = array_values($foesList);', $a);
	ok($a !== false && $b !== false, 'the placement block could not be lifted from the page');
	$block = ($a === false || $b === false) ? ''
	       : substr($src, $a, $b - $a + strlen('$foesList = array_values($foesList);'));

	$base = array();
	foreach (array(900, 800, 700, 600, 500) as $i => $lth) {
		$base[] = array('user_id' => 10 + $i, 'best' => 100,
		                'lethality' => $lth, 'fighters' => 5);
	}
	$ids = function ($l) {
		$o = array();
		foreach ($l as $r) $o[] = (int)$r['user_id'];
		return $o;
	};
	$run = function ($tags) use ($base, $block) {
		$foesList = $base; $standTags = $tags;
		eval($block);
		return $foesList;
	};

	/* Already in the list: nothing moves. */
	$got = $run(array(
		11 => array('row' => array('user_id'=>11,'lethality'=>800,'fighters'=>5,'battles'=>9,'my_wins'=>5,'their_wins'=>4),
		            'tags' => array('nemesis')),
		13 => array('row' => array('user_id'=>13,'lethality'=>600,'fighters'=>5,'battles'=>9,'my_wins'=>8,'their_wins'=>1),
		            'tags' => array('duck')),
	));
	ok($ids($got) === array(10, 11, 12, 13, 14),
	   'flagged rivals were moved; the list reads ' . implode(' ', $ids($got))
	 . ' instead of its own lethality order');
	/* And the flagged card carries the record, or the chip has no numbers. */
	ok(isset($got[1]['battles']) && (int)$got[1]['battles'] === 9,
	   'the card kept its position but not the history, so its chip cannot print a record');
	ok(!isset($got[0]['battles']), 'an unflagged card was given a history it does not have');

	/* Missing from the top 24: inserted, by lethality. */
	foreach (array(array(1000, 0), array(650, 3), array(100, 5)) as $case) {
		list($lth, $want) = $case;
		$got = $run(array(99 => array(
			'row'  => array('user_id'=>99,'lethality'=>$lth,'fighters'=>5,'battles'=>9,'my_wins'=>2,'their_wins'=>7),
			'tags' => array('tormentor'))));
		$at = array_search(99, $ids($got), true);
		ok(count($got) === 6, 'a flagged rival outside the top 24 was not added at all');
		ok($at === $want,
		   'a flagged rival with lethality ' . $lth . ' landed at position ' . var_export($at, true)
		 . ', not ' . $want . ' -- it should sit where its own lethality puts it');
	}
	/* A tie goes to the deeper roster, the same way the list sorts. */
	$got = $run(array(99 => array(
		'row'  => array('user_id'=>99,'lethality'=>700,'fighters'=>9,'battles'=>9,'my_wins'=>2,'their_wins'=>7),
		'tags' => array('tormentor'))));
	ok(array_search(99, $ids($got), true) === 2,
	   'a standout tied on lethality is not placed by roster size, so it sorts differently '
	 . 'from every other row in the same list');
	/* Specifically: never pinned to the front just for being flagged. */
	$got = $run(array(99 => array(
		'row'  => array('user_id'=>99,'lethality'=>100,'fighters'=>5,'battles'=>9,'my_wins'=>2,'their_wins'=>7),
		'tags' => array('tormentor'))));
	ok((int)$got[0]['user_id'] === 10,
	   'the least lethal rival was hoisted to the front because it carries a flag');
}

echo "\nthe card shows the number the list is sorted by\n";
{
	/*
	 * REPORTED: "Why are you still displaying best on the list as if it
	 * has any bearing on the order?"
	 *
	 * It did not any more. The card printed the rival's highest rarity
	 * score, which was the sort key until the list moved to lethality --
	 * so the meta line became a column of numbers running up and down a
	 * list ordered by something else, which reads as no order at all.
	 *
	 * Rarity still decides the trait-drop band, so data-best stays: it
	 * is what paintOdds() subtracts to pick the band, and removing it
	 * silently sends every rival to the bottom table.
	 */
	$pg = file_get_contents(__DIR__ . '/dhcarena.php');
	/*
	 * THE META SPAN ITSELF, not a window of the card with comments
	 * stripped. Two earlier attempts at this: a 2600-character window
	 * stopped short of the line once an explanatory comment was added
	 * above it, and stripping /* ... *(/ out of the window spliced prose
	 * across comment boundaries so "Fighters" matched inside a sentence.
	 * The span is one line and cannot be confused with commentary.
	 */
	preg_match('/<span class="m">.*?<\/span>/s', $pg, $mm);
	$cardCode = isset($mm[0]) ? $mm[0] : '';
	ok($cardCode !== '', 'the rival card meta line could not be found at all');
	$card = substr($pg, (int)strpos($pg, '<div class="a-foe'), 4200);
	ok(strpos($cardCode, "Fighters \xc2\xb7 lethality") !== false,
	   'the rival card does not show lethality, which is the order the list is in');
	ok(strpos($cardCode, "\xc2\xb7 best ") === false,
	   'the rival card still prints the rarity score as its headline number, as though '
	 . 'the list were ordered by it');
	/* But the band still needs it. */
	ok(strpos($card, 'data-best=') !== false,
	   'data-best was removed with the visible number, so paintOdds() reads 0 for every '
	 . 'rival and quotes the lowest trait-drop band to everybody');
	ok(strpos($pg, "getAttribute('data-best')") !== false,
	   'nothing consumes data-best any more, so rarity has quietly stopped banding the drop');
}

echo "\nthe page shows every flag, in its own colour\n";
{
	$p = file_get_contents(__DIR__ . '/dhcarena.php');
	ok(strpos($p, 'dhca_standouts($conn, $user_id)') !== false, 'the page does not ask for the flags');
	foreach (array('nemesis' => 'Arch nemesis', 'tormentor' => 'Tormentor',
	               'duck' => 'Sitting duck') as $k => $label) {
		ok(strpos($p, "'" . $k . "'    => '" . $label . "'") !== false
		   || strpos($p, "'" . $k . "' => '" . $label . "'") !== false,
		   'the ' . $k . ' chip is not labelled "' . $label . '"');
		ok(preg_match('/\.nemtag\.t-' . $k . '\{[^}]*background:/', $p) === 1,
		   'the ' . $k . ' chip has no colour of its own');
		ok(preg_match('/\.a-foe\.lead-' . $k . '\{/', $p) === 1,
		   'a card led by ' . $k . ' has no styling');
	}
	/* NOT BLENDED. Two chips, each keeping its colour: a blend of purple
	   and red is maroon, which means neither of them. */
	ok(strpos($p, 'class="nemtags"') !== false, 'there is nowhere for a second chip to go');
	ok(strpos($p, 'foreach ($tags as $t)') !== false, 'only one chip is ever drawn');

	/* The card follows the RECORD label over the nemesis: the record is
	   what should change what you do next. */
	/* The ORDER of the tests, not merely their presence: nesting the
	   nemesis check in front leaves this exact string intact while
	   reversing what it does. */
	$leadExpr = substr($p, strpos($p, '$lead = in_array'));
	$leadExpr = substr($leadExpr, 0, strpos($leadExpr, '?>'));
	$atT = strpos($leadExpr, "'tormentor'");
	$atD = strpos($leadExpr, "'duck'");
	$atN = strpos($leadExpr, "'nemesis'");
	ok($atT !== false && $atN !== false && $atT < $atN,
	   'the card takes the nemesis colour ahead of Tormentor, so a warning loses to a volume fact');
	ok($atD !== false && $atD < $atN,
	   'the card takes the nemesis colour ahead of Sitting duck');

	/* The record once per card, not once per chip -- both chips describe
	   the same opponent and the numbers are identical. */
	ok(strpos($p, '$lastTag = $tags[count($tags) - 1];') !== false,
	   'the record is printed on every chip, so a two-chip card says it twice');
}

echo "\nyour own card shows your rank without becoming a target\n";
{
	$pg = file_get_contents(__DIR__ . '/dhcarena.php');
	/* RENDER ONLY. $foesList feeds the Rivals count, the paid-today
	   lookup and the attack flow; a row that is you belongs in none of
	   them. */
	ok(strpos($pg, '$foeRender = $foesList;') !== false,
	   'your own card is spliced into $foesList itself, so it counts as a rival and '
	 . 'reaches the attack flow');
	ok(preg_match('/array_splice\(\$foesList,[^)]*\$me/', $pg) !== 1,
	   'the self row is spliced into the live rival list rather than a copy');
	ok(strpos($pg, 'count($foesList); ?></b><span>Rivals</span>') !== false,
	   'the Rivals tile counts the render list, so it is one too many');
	/* Not selectable, and not quoted odds against itself. */
	ok(substr_count($pg, "querySelectorAll('.a-foe:not(.a-self)')") === 3,
	   'the self card is still picked up by the rival click handler, the odds painter or '
	 . 'the deselect sweep, so it looks selectable and then the server refuses it');
	ok(strpos($pg, "querySelectorAll('.a-foe')") === false,
	   'something still selects every .a-foe including your own card');
	/* It has to carry the one number it exists to show. */
	ok(preg_match('/lethality.{0,12}myL/', $pg) === 1,
	   'the self row has no lethality, so the card that exists to show your rank shows nothing');
ok(strpos($pg, '.a-foe.a-self{') !== false,
	   'the self card is styled exactly like a rival, so it reads as something to attack');
}

echo "\nevery flag the library can award reaches the page\n";
{
	/*
	 * DERIVED FROM dhca_standouts(), not restated. The instigator flag
	 * was computed, returned, and rendered nowhere: the page looped a
	 * hardcoded array('nemesis','tormentor','duck'), so the chip simply
	 * did not exist. A list written out in two files is a list that
	 * will disagree with itself.
	 */
	$pg  = file_get_contents(__DIR__ . '/dhcarena.php');
	$r   = so(array(array(1, 20, 2, 18), array(2, 20, 18, 2), array(3, 40, 20, 20),
	                array(7, 2, 0, 2, 2, date('Y-m-d H:i:s', strtotime('-1 day')))));
	$flags = array_keys(array_filter($r, function ($k) {
		return $k !== '_conn';
	}, ARRAY_FILTER_USE_KEY));
	ok(count($flags) >= 4, 'dhca_standouts() returned ' . count($flags) . ' flags; expected at least four');
	foreach ($flags as $k) {
		ok(strpos($pg, "'" . $k . "'") !== false,
		   "dhca_standouts() can award '$k' and dhcarena.php never mentions it");
		ok(preg_match("/\\\$tagText\\s*=\\s*array\\([^;]*'" . $k . "'\\s*=>/s", $pg) === 1,
		   "'$k' has no label in \$tagText, so its chip renders as a PHP warning");
		ok(preg_match("/foreach \\(array\\([^)]*'" . $k . "'[^)]*\\) as \\\$sk\\)/", $pg) === 1,
		   "'$k' is never collected into \$standTags, so the flag is computed and thrown away");
		ok(preg_match('/\\.nemtag\\.t-' . $k . '\\{/', $pg) === 1,
		   "'$k' has no chip colour, so it renders in the default maroon and reads as another flag");
	}
}

echo "\nevery chip is readable\n";
{
	/* White on #e0b500 is 1.95:1, which is why the duck chip is the only
	   one with dark text. Checked rather than eyeballed. */
	$lum = function ($hex) {
		$hex = ltrim($hex, '#'); $v = array();
		foreach (array(0, 2, 4) as $i) {
			$c = hexdec(substr($hex, $i, 2)) / 255;
			$v[] = $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
		}
		return 0.2126 * $v[0] + 0.7152 * $v[1] + 0.0722 * $v[2];
	};
	$cr = function ($a, $b) use ($lum) {
		$l1 = $lum($a); $l2 = $lum($b);
		if ($l1 < $l2) { $t = $l1; $l1 = $l2; $l2 = $t; }
		return ($l1 + 0.05) / ($l2 + 0.05);
	};
	$p = file_get_contents(__DIR__ . '/dhcarena.php');
	foreach (array('nemesis', 'tormentor', 'duck', 'instigator') as $k) {
		preg_match('/\.nemtag\.t-' . $k . '\{([^}]*)\}/', $p, $m);
		ok($m, 'no rule for the ' . $k . ' chip');
		if (!$m) continue;
		preg_match('/background:(#[0-9a-f]{6})/i', $m[1], $bg);
		preg_match('/color:(#[0-9a-f]{6})/i', $m[1], $fg);
		$back = $bg ? $bg[1] : '#000000';
		$fore = $fg ? $fg[1] : '#ffffff';          /* the base .nemtag colour */
		$ratio = $cr($back, $fore);
		ok($ratio >= 4.5,
		   sprintf('the %s chip is %s on %s, %.2f:1 -- under the 4.5:1 small text needs',
		           $k, $fore, $back, $ratio));
	}
}

echo "\n" . ($fail ? "$fail FAILED\n" : "all good\n");
exit($fail ? 1 : 0);
