<?php
/* wrapped-harness.php — CLI only. No database.
 *
 *     php wrapped-harness.php
 *
 * The year in review reads across twenty-odd tables written by a
 * decade of different features, and it cannot be tested against a real
 * one from here. So the properties that matter are the defensive ones:
 * a card whose table is missing is SKIPPED rather than fatal, a query
 * that errors does not take the other eight with it, and the date
 * column is asked for rather than assumed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * THE TIER LOOKUP, STUBBED. wrapped_tier_of() asks dhcf_trait_info(),
 * which lives in the assembler's config and drags the whole trait
 * table with it. Defining it here lets the rarity showcase be tested
 * for what it is -- an ordering -- without loading any of that. The
 * slug carries its own tier, so a fixture reads as what it means.
 */
if (!function_exists('dhcf_trait_info')) {
	function dhcf_trait_info($cat, $slug) {
		foreach (array('mythic','legendary','epic','uncommon','common') as $t)
			if (strpos((string)$slug, $t) === 0) return array($t, 1, 1.0);
		return array('common', 1, 1.0);
	}
}
if (!function_exists('dhcf_trait_name')) {
	function dhcf_trait_name($cat, $slug) { return 'Trait ' . $slug; }
}
require_once __DIR__ . '/lib/wrapped-lib.php';

$fail = 0;
function ok($c, $w) { global $fail; if (!$c) { $fail++; echo "  FAIL  $w\n"; } }

class WRes {
	public $num_rows; private $rows; private $i = 0;
	public function __construct($rows) { $this->rows = $rows; $this->num_rows = count($rows); }
	public function fetch_assoc() { return $this->i < count($this->rows) ? $this->rows[$this->i++] : null; }
}
/* A database that can be told which tables exist, which columns they
   have, and which queries blow up. */
class WConn {
	public $error = '', $log = array();
	public $schema = array();     /* table => array(col, ...) */
	public $answers = array();    /* needle => rows */
	public $explode = '';         /* a query containing this returns false */
	public $throwOn = '';         /* ...and this one throws an Error outright */
	public function query($sql) {
		$this->log[] = preg_replace('/\s+/', ' ', trim($sql));
		if ($this->throwOn !== '' && strpos($sql, $this->throwOn) !== false)
			throw new TypeError('fake engine fault');
		if ($this->explode !== '' && strpos($sql, $this->explode) !== false) {
			$this->error = 'fake sql error'; return false;
		}
		if (preg_match('/SHOW COLUMNS FROM `([^`]+)`/', $sql, $m)) {
			if (!isset($this->schema[$m[1]])) return false;      /* no such table */
			$out = array();
			foreach ($this->schema[$m[1]] as $c) $out[] = array('Field' => $c);
			return new WRes($out);
		}
		foreach ($this->answers as $needle => $rows)
			if (strpos($sql, $needle) !== false) return new WRes($rows);
		return new WRes(array());
	}
}
function wfresh() {
	$c = new WConn();
	$c->schema = array(
		/* The real column list, not a short one: wrapped_active_sql() asks
		   which of these the table has, and a fake that is missing them
		   quietly tests the lean-deployment path on every assertion. */
		'transactions'        => array('id','user_id','type','amount','project_id','item_id',
		                               'crafting','bonus','mission_id','location_id','raid_id',
		                               'gauntlet_encounter_id','date_created'),
		'dhc_trait_drops'     => array('id','user_id','slug','category','source','awarded_at'),
		'dhc_fighters'        => array('id','user_id','serial','name','traits','rarity_score',
		                               'created_at','disassembled_at'),
		'dhc_arena_battles'   => array('id','attacker_id','defender_id','outcome','best_chain','started_at'),
		'dhc_boss_runs'       => array('id','user_id','dealt','rounds','wave','killed','started_at'),
		'gauntlets_encounters'=> array('id','run_id','outcome','resolved_date'),
		'gauntlets'           => array('id','user_id'),
		'users'               => array('id','username','discord_id','avatar'),
		'projects'            => array('id','currency'),
	);
	return $c;
}

echo "the date column is asked for, not assumed\n";
{
	$c = wfresh();
	ok(wrapped_when($c, 'transactions') === 'date_created',
	   'transactions resolved to ' . var_export(wrapped_when($c, 'transactions'), true));
	ok(wrapped_when($c, 'dhc_trait_drops') === 'awarded_at', 'trait drops resolved to the wrong clock');
	ok(wrapped_when($c, 'dhc_arena_battles') === 'started_at', 'arena battles resolved to the wrong clock');
	/* A table nobody has: no clock, and no guess. */
	ok(wrapped_when($c, 'table_that_is_not_there') === '',
	   'a missing table reported a date column it cannot have');
	/* A table with no usable clock is the same answer. */
	$c->schema['odd'] = array('id', 'thing');
	ok(wrapped_when($c, 'odd') === '', 'a table with no clock at all still produced one');
}

echo "\na missing table skips its card, it does not throw\n";
{
	$c = wfresh();
	unset($c->schema['dhc_boss_runs'], $c->schema['dhc_arena_battles']);
	$deck = wrapped_build($c, 7, 2026);
	$names = array_map(function ($x) { return $x['card']; }, $deck);
	ok(!in_array('bosses', $names, true), 'a card was built on a table that does not exist');
	ok(!in_array('arena', $names, true), 'a card was built on a table that does not exist');
}

echo "\n\"turned up\" counts days they did something, not days the cron paid them\n";
{
	/*
	 * REPORTED BY A PLAYER: 323 of 365, and "I'm doubting I'm that
	 * consistent". They were right. Every night the staking cron writes a
	 * transactions row per holder through logCredit(), so the opening card
	 * was counting days the platform PAID them -- a holder who never opens
	 * the site reads as a full year.
	 *
	 * The shape of a nightly credit is what identifies it, and that is the
	 * only thing that can: a column added today would describe nothing
	 * about a year already written.
	 */
	$c = wfresh();
	$sql = wrapped_active_sql($c);
	ok(strpos($sql, "type = 'credit'") !== false,
	   'the active-day filter does not single out credits, so debits would be excluded too');
	foreach (array('bonus', 'crafting', 'mission_id', 'location_id', 'raid_id') as $col) {
		ok(strpos($sql, "`$col`") !== false,
		   "a credit carrying $col is treated as automatic, so a day they played does not count");
	}
	ok(strpos($sql, 'NOT (') === 0,
	   'the filter keeps automatic credits instead of dropping them, which inverts the card');
	/*
	 * bonus = 1 IS THE DAILY CLAIM -- per MAINTENANCE.md the only thing on
	 * the platform that sets it, and the purest "turned up" there is. It
	 * has to survive a filter whose whole job is dropping bare credits.
	 */
	ok(strpos($sql, 'COALESCE(`bonus`, 0) = 0') !== false,
	   'the daily claim is not distinguished from a nightly payout, so the one day that '
	 . 'always means somebody showed up is thrown away with the ones that never do');

	/* A deployment missing a column must not fatal a year in review. */
	$c2 = wfresh();
	$c2->schema['transactions'] = array('id', 'user_id', 'type', 'amount', 'date_created');
	$lean = wrapped_active_sql($c2);
	ok(strpos($lean, 'mission_id') === false && strpos($lean, "type = 'credit'") !== false,
	   'the filter names a column the table does not have, which is a fatal on somebody\'s year');

	/* And the card actually uses it, for the count AND the calendar. */
	$c3 = wfresh();
	$c3->answers = array('FROM users' => array(array('username'=>'g','discord_id'=>'1','avatar'=>'a')));
	wrapped_card_opening($c3, 7, 2026);
	$days = array_values(array_filter($c3->log, function ($q) {
		return strpos($q, 'COUNT(DISTINCT DATE') !== false && strpos($q, 'FROM transactions') !== false; }));
	$cal  = array_values(array_filter($c3->log, function ($q) {
		return strpos($q, 'SELECT DISTINCT DATE') !== false && strpos($q, 'FROM transactions') !== false; }));
	ok($days && strpos($days[0], "NOT (type = 'credit'") !== false,
	   'the headline count still counts every nightly payout as a day they turned up');
	ok($cal && strpos($cal[0], "NOT (type = 'credit'") !== false,
	   'the calendar still draws a skull on every night the cron paid them');

	/*
	 * AND THE NUDGE AGREES. It gates on the same idea -- do not pull
	 * somebody into a recap of nothing -- and it cannot share the function,
	 * because it is reached from skulliance.php and parsing the collector
	 * library to answer "no" is the cost it exists to avoid. So the two are
	 * checked against each other instead.
	 */
	$nudge = file_get_contents(__DIR__ . '/wrapped-nudge.php');
	foreach (array('bonus', 'crafting', 'mission_id', 'location_id', 'raid_id') as $col) {
		ok(strpos($nudge, "COALESCE($col, 0) = 0") !== false,
		   "the nudge counts a $col credit as a day, so it disagrees with the card it opens");
	}
	ok(strpos($nudge, "NOT (type = 'credit'") !== false,
	   'the nudge still counts any transaction, so a player who only holds gets sent to an '
	 . 'empty recap');
}

echo "\na query that errors loses its card and nothing else\n";
{
	$c = wfresh();
	$c->answers = array(
		'FROM users'           => array(array('username'=>'oculusorbus','discord_id'=>'1','avatar'=>'a')),
		'FROM dhc_trait_drops' => array(array('slug'=>'axe','category'=>'weapon','source'=>'arena','n'=>3)),
	);
	$c->explode = 'FROM dhc_trait_drops';
	$deck = wrapped_build($c, 7, 2026);
	$names = array_map(function ($x) { return $x['card']; }, $deck);
	ok(in_array('opening', $names, true),
	   'one failing collector took the others with it');
	ok(!in_array('traits', $names, true), 'a card was built from a query that errored');
	ok(count(wrapped_errors()) > 0, 'the failure was swallowed with nothing recorded');
}

echo "\nan Error in one collector is not an Error in all of them\n";
{
	/*
	 * \Throwable, NOT Exception. A TypeError or a call to something
	 * undefined is an Error, and `catch (Exception)` does not catch
	 * one -- it would take the other eight cards down with it and the
	 * player would get a blank page instead of a year.
	 */
	$c = wfresh();
	$c->answers = array('FROM users' => array(array('username'=>'x','discord_id'=>'','avatar'=>'')));
	$c->throwOn = 'FROM dhc_arena_battles';
	/* Caught here too, so a build that does NOT contain it reports as a
	   failed check rather than as a crashed harness. */
	$deck = array(); $blew = '';
	try { $deck = wrapped_build($c, 7, 2026); }
	catch (\Throwable $e) { $blew = get_class($e); }
	$names = array_map(function ($x) { return $x['card']; }, $deck);
	ok($blew === '', "wrapped_build() let a $blew escape; one bad collector takes the page down");
	ok(in_array('opening', $names, true),
	   'a collector that threw an Error took the whole deck with it');
	ok(!in_array('arena', $names, true), 'the card that threw was rendered anyway');
	$saw = false;
	foreach (wrapped_errors() as $e) if (strpos($e, 'TypeError') !== false) $saw = true;
	ok($saw, 'the Error was swallowed without being recorded');
}

echo "\nthe year is a real window, both ends\n";
{
	ok(wrapped_in_year('awarded_at', 2026) === "`awarded_at` >= '2026-01-01 00:00:00' AND `awarded_at` <= '2026-12-31 23:59:59'",
	   'the year filter is not a closed window: ' . wrapped_in_year('awarded_at', 2026));
	ok(wrapped_in_year('', 2026) === '', 'a table with no clock was given a filter anyway');
	/*
	 * A QUALIFIED NAME IS QUOTED PART BY PART. Three collectors join,
	 * so they pass "b.started_at" and the like. Wrapping the whole
	 * string in one pair of backticks made `b.started_at` -- a single
	 * identifier naming a column with a dot in it -- and MySQL said
	 * "Unknown column 'b.started_at'". The Arena lost its most-fought
	 * opponent and Gauntlets and Earned vanished completely, which is
	 * exactly what the owner's diagnostics reported.
	 */
	ok(strpos(wrapped_in_year('b.started_at', 2026), '`b`.`started_at`') === 0,
	   'a table-qualified column is quoted as one identifier: '
	   . wrapped_in_year('b.started_at', 2026));
	ok(strpos(wrapped_in_year('b.started_at', 2026), '`b.started_at`') === false,
	   'the dot is still inside the backticks, so the column cannot be found');
	/* Backticks in the caller's string cannot break out of the quoting. */
	ok(strpos(wrapped_in_year('a`b', 2026), '``') === false
	   && strpos(wrapped_in_year('a`b', 2026), '`ab`') === 0,
	   'a backtick in the column name escapes the quoting');
	/* Injection: the year is cast, so nothing of the caller survives. */
	ok(strpos(wrapped_in_year('awarded_at', "2026' OR 1=1 -- "), 'OR 1=1') === false,
	   'the year is interpolated without being cast to an integer');
}

echo "\nthe deck only carries what the player actually did\n";
{
	$c = wfresh();
	$c->answers = array('FROM users' => array(array('username'=>'nobody','discord_id'=>'','avatar'=>'')));
	$deck = wrapped_build($c, 9, 2026);
	$names = array_map(function ($x) { return $x['card']; }, $deck);
	ok($names === array('opening'),
	   'a player who did nothing got cards reading zero: ' . implode(', ', $names));
}

echo "\nthe share text says something true or says nothing\n";
{
	$deck = array(
		array('card' => 'traits',    'total' => 214),
		array('card' => 'fighters',  'built' => 12),
		array('card' => 'arena',     'wins' => 31, 'sent' => 60, 'held' => 4, 'chain' => 9, 'foe' => null),
		array('card' => 'bosses',    'dealt' => 104329, 'runs' => 22, 'wave' => 7, 'kills' => 2),
		array('card' => 'gauntlets', 'wins' => 8, 'fights' => 20),
	);
	$t = wrapped_share_text($deck, 2026, 'oculusorbus');
	/* "See my 2026", not "My 2026": the link is now a page anyone can
	   open without an account, so the post asks them to. */
	ok(strpos($t, 'See my 2026 on Skulliance') === 0,
	   'the post does not invite anyone to look at it');
	ok(strpos($t, '214 traits earned') !== false, 'the post drops the headline number');
	ok(strpos($t, '104,329') !== false, 'big figures are posted unformatted');
	ok(substr_count($t, "\n- ") === 4, 'the post is not capped at four lines: ' . substr_count($t, "\n- "));
	/* A boss card with no damage has nothing to boast about. */
	$q = wrapped_share_text(array(array('card' => 'bosses', 'dealt' => 0, 'runs' => 1,
	                                    'wave' => 1, 'kills' => 0)), 2026);
	ok(strpos($q, 'damage') === false, 'the post brags about zero damage');
	ok(wrapped_share_text(array(), 2026) === 'See my 2026 on Skulliance.',
	   'an empty year produces a post with dangling punctuation');
	ok(substr($t, -24) === "\n\nWhat did yours look like?" || strpos($t, 'What did yours') !== false,
	   'the post ends on the player and asks the reader nothing');
}

echo "\nnothing in here writes\n";
{
	$c = wfresh();
	$c->answers = array('FROM users' => array(array('username'=>'x','discord_id'=>'','avatar'=>'')));
	wrapped_build($c, 7, 2026);
	$bad = 0;
	foreach ($c->log as $q)
		if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|DROP|ALTER)\b/i', $q)) $bad++;
	ok($bad === 0, "$bad write(s) issued by a page that only reports what already happened");
}

echo "\nevery game is collected, and only when it was played\n";
{
	/*
	 * "Overall the year end review is missing important platform
	 * elements... If any of these are relevant to the player, they
	 * should be included."
	 */
	/* 'sources' was one bar chart for four games -- a cop out, and
	   split into a card each. */
	/* Drop Ship and the daily streak lost their collectors when every
	   trait source moved into wrapped_card_drops() -- they were trait
	   piles and nothing else, and the pile is now in one place. */
	$games = array('monstrocity','cryptcrawl','cryptconquest','racer','obscura',
	               'guardians','raids','realms','skullswap','infiltration',
	               'drops','collection');
	foreach ($games as $g)
		ok(function_exists('wrapped_card_' . $g), "there is no collector for $g");
	$cols = wrapped_collectors();
	foreach ($games as $g)
		ok(in_array($g, $cols, true), "$g has a collector that the deck never runs");
	ok(!in_array('sources', $cols, true),
	   'the four games are still lumped into one "everywhere else" card');
	/* Every card in the registry has a table mapped, or the owner's
	   diagnostic cannot say why it did not draw. */
	$map = wrapped_card_tables();
	foreach ($cols as $c)
		if ($c !== 'opening' && strpos($c, 'skullswap') === false
		    && strpos($c, 'dropship') === false && strpos($c, 'infiltration') === false
		    && strpos($c, 'dailystreak') === false)
			ok(isset($map[$c]), "$c has no table mapped, so the diagnostic cannot explain it");

	/* A player who played none of them gets none of the cards. */
	$c = wfresh();
	$c->schema['cryptcrawls'] = array('id','user_id','status','carbon_earned','created_at');
	$c->schema['obscura_scores'] = array('id','user_id','streak','solves','created_at');
	$c->schema['skull_racer_runs'] = array('id','user_id','fastest_lap','laps','created_at');
	$c->schema['guardians_runs'] = array('id','user_id','wave','started_at');
	$c->answers = array('FROM users' => array(array('username'=>'x','discord_id'=>'','avatar'=>'')));
	$deck = wrapped_build($c, 7, 2026);
	$names = array_map(function ($x) { return $x['card']; }, $deck);
	ok($names === array('opening'),
	   'a player who played nothing still got cards: ' . implode(', ', $names));

	/* Skull Swap, Drop Ship and Infiltration come off the trait ledger
	   rather than tables of their own. */
	$src = (string) file_get_contents(__DIR__ . '/lib/wrapped-lib.php');
	/* Every trait source is counted by wrapped_card_drops(), which
	   reads the ledger -- there is no per-source collector to look for
	   any more, and that is the point of it. */
	ok(strpos($src, 'function wrapped_card_drops(') !== false,
	   'nothing counts the trait sources that have no table of their own');
}

echo "\nthe showcase is the rare ones\n";
{
	/*
	 * "Just showcase some of the rarest traits earned. Legendary and
	 * Mythic maybe." A pile of commons says you played a lot; the
	 * mythics say what you got for it.
	 */
	$c = wfresh();
	$c->answers = array(
		'FROM users' => array(array('username'=>'x','discord_id'=>'','avatar'=>'')),
		'FROM dhc_trait_drops' => array(
			array('slug'=>'common-a',    'category'=>'arms',   'source'=>'arena', 'n'=>40),
			array('slug'=>'uncommon-b',  'category'=>'arms',   'source'=>'arena', 'n'=>12),
			array('slug'=>'legendary-c', 'category'=>'weapon', 'source'=>'bosses','n'=>2),
			array('slug'=>'mythic-d',    'category'=>'head',   'source'=>'portal','n'=>1),
		),
	);
	$t = wrapped_card_traits($c, 7, 2026);
	ok($t !== null, 'the traits card did not build at all');
	$tiers = array_map(function ($x) { return $x['tier']; }, $t['showcase']);
	ok($tiers === array('mythic', 'legendary'),
	   'the showcase is not the rare ones, rarest first: ' . implode(', ', $tiers));
	ok((int)$t['total'] === 55, 'the total counts the showcase rather than everything earned');

	/*
	 * ONE ENTRY PER TRAIT, WITH A QUANTITY.
	 *
	 * The query groups by source too, because "where they came from"
	 * needs it -- so the same trait earned from two games came back as
	 * two rows and the showcase drew the same picture twice, side by
	 * side, each saying one. Reported with a screenshot.
	 */
	$c4 = wfresh();
	$c4->answers = array('FROM dhc_trait_drops' => array(
		array('slug'=>'mythic-flames','category'=>'effects','source'=>'arena', 'n'=>1),
		array('slug'=>'mythic-flames','category'=>'effects','source'=>'bosses','n'=>1),
		array('slug'=>'mythic-voodoo','category'=>'head',   'source'=>'portal','n'=>2),
	));
	$t4 = wrapped_card_traits($c4, 7, 2026);
	$slugs = array_map(function ($x) { return $x['slug']; }, $t4['showcase']);
	ok(count($slugs) === count(array_unique($slugs)),
	   'the showcase repeats a trait: ' . implode(', ', $slugs));
	$qty = array();
	foreach ($t4['showcase'] as $x) $qty[$x['slug']] = (int)$x['n'];
	ok(($qty['mythic-flames'] ?? 0) === 2,
	   'the same trait from two sources is not summed into one quantity');
	ok((int)$t4['total'] === 4, 'merging the rows lost some of the count');
	/* And the source split still has both halves. */
	ok((int)($t4['by_source']['arena'] ?? 0) === 1
	   && (int)($t4['by_source']['bosses'] ?? 0) === 1,
	   'deduping the showcase flattened the where-they-came-from tally too');
	/* Two traits that merely look alike are not duplicates. */
	$c5 = wfresh();
	$c5->answers = array('FROM dhc_trait_drops' => array(
		array('slug'=>'mythic-voodoo',  'category'=>'head','source'=>'portal','n'=>1),
		array('slug'=>'mythic-voodoo-1','category'=>'head','source'=>'portal','n'=>1),
	));
	$t5 = wrapped_card_traits($c5, 7, 2026);
	ok(count($t5['showcase']) === 2,
	   'two different traits with similar names were merged into one');
	ok((int)($t['by_tier']['common'] ?? 0) === 40, 'the tier tally is wrong');

	/* Nothing rare all year still shows the best of what there was,
	   rather than an empty card. */
	$c2 = wfresh();
	$c2->answers = array(
		'FROM users' => array(array('username'=>'x','discord_id'=>'','avatar'=>'')),
		'FROM dhc_trait_drops' => array(
			array('slug'=>'common-a','category'=>'arms','source'=>'arena','n'=>9),
		),
	);
	$t2 = wrapped_card_traits($c2, 7, 2026);
	ok($t2 && count($t2['showcase']) === 1,
	   'a year with nothing legendary produced an empty showcase');

	/* And the Portal splits the same way, rarest group first. */
	$c3 = wfresh();
	$c3->answers = array('FROM dhc_trait_drops' => array(
		array('slug'=>'common-x','category'=>'arms','n'=>7),
		array('slug'=>'mythic-y','category'=>'head','n'=>1),
	));
	$pt = wrapped_card_portal($c3, 7, 2026);
	ok($pt && array_keys($pt['tiers']) === array('mythic', 'common'),
	   'the Portal is not ordered rarest first: '
	   . ($pt ? implode(', ', array_keys($pt['tiers'])) : 'no card'));
}

echo "\nthe cards show things, not just figures\n";
{
	$pg = (string) file_get_contents(__DIR__ . '/wrapped.php');
	$code = preg_replace('#/\*.*?\*/#s', '', $pg);
	/* Two columns, so the art fills the space beside the figure. */
	ok(strpos($code, 'class="wr-lay"') !== false && strpos($code, '.wr-lay{display:flex') !== false,
	   'the cards are a single column again, so a figure sits alone in the corner');
	/* Each redesigned card draws its own thing. */
	foreach (array('wr-show' => 'the rarest traits', 'wr-axes' => 'the four Fighter axes',
	               'wr-foes' => 'the Arena opponents', 'wr-bosses' => 'the bosses taken down',
	               'wr-tiers' => 'the Portal split by rarity',
	               'wr-nfts' => 'the Gauntlet opponent NFTs') as $cls => $what)
		/* Prefix, not an exact match: several of these carry a `many`
		   modifier when the grid has to pack tighter. */
		ok(strpos($code, 'class="' . $cls) !== false, "the page does not draw $what");
	/* Proven, not trait-derived, where it was asked for. */
	/*
	 * TRAIT-DERIVED, AND THAT IS A REVERSAL. These were ranked on
	 * dhca_performance() -- what the Fighter actually did, which was
	 * asked for -- and it skewed: with DHCA_PROFILE_MIN battles a
	 * Fighter reads "100% survived", and one took both deadliest and
	 * hardest hitting off a handful of fights. "I think these are
	 * skewed from too few uses of the fighter."
	 */
	/*
	 * COMMENT-STRIPPED, like $pg above, and that is not fussiness. Three
	 * assertions in this file have now passed or failed on their own
	 * explanatory comment rather than on the code -- most recently
	 * `wrapped_best_proven(`, which a comment saying the helper was
	 * REMOVED kept matching. An assertion about code reads code.
	 */
	$src = preg_replace('#/\*.*?\*/#s', '',
	                    (string) file_get_contents(__DIR__ . '/lib/wrapped-lib.php'));
	ok(substr_count($src, 'dhcf_rank_values(') >= 2,
	   'the axes and the opponents are not ranked the way the Collection ranks them');
	ok(strpos($src, 'wrapped_best_proven(') === false,
	   'the proven-performance ranking is still wired in somewhere, so a Fighter with a '
	 . 'handful of battles can still take an axis');
	/* Every opponent is one card, however many chips they hold. */
	ok(strpos($src, "\$by[\$oid]['tags'][] = \$label; continue;") !== false,
	   'an opponent holding two chips is drawn twice, printing the same face and Fighter '
	 . 'side by side');
	/* And an NFT with no resolvable art is not drawn as an empty frame. */
	ok(strpos($src, "if (\$img === '') continue;") !== false,
	   'a Gauntlet opponent with no usable image still renders as a bordered blank, because '
	 . 'an empty src does not reliably fire onerror');
	/* Opponents carry a face and the owner of a Gauntlet NFT is named. */
	ok(strpos($code, 'wr_av($fo[') !== false, 'an opponent is listed without an avatar');
	ok(strpos($code, 'class="own"') !== false, 'a Gauntlet NFT does not say whose it is');
	/* The currency icons, by the platform's own convention. */
	ok(substr_count($code, 'src="icons/<?php echo htmlspecialchars(strtolower(') === 2,
	   'the Earned card names currencies without drawing their icons');
	/* Nothing leaves a frame around a picture that did not load. */
	/* Scoped to each figure that carries a border: there are two such
	   handlers and requiring only one to exist passed with the other
	   gutted. */
	foreach (array('wr-nft' => 'a Gauntlet opponent', 'wr-tr' => 'a showcased trait') as $cls => $what) {
		$blk = substr($code, (int)strpos($code, 'class="' . $cls), 900);
		ok(strpos($blk, "this.closest('figure').remove()") !== false,
		   "$what whose image fails keeps its frame and reads as missing data");
	}
	/* Boss art, from the same helper the Bosses page uses. */
	ok(strpos($code, "dhcbosses-lib.php") !== false,
	   'the Bosses library is not loaded, so the kill list shows raw boss keys');
	/* The src must USE it: $bo['art'] also appears in the guard above,
	   so the bare needle matched even with the image gutted. */
	ok(preg_match('/<img[^>]*src="<\?php echo htmlspecialchars\(\$bo\[\x27art\x27\]\)/', $code) === 1,
	   'the bosses are listed without their art');
	/* And the Arena library, without which three axes and four
	   opponents silently vanish. */
	ok(strpos($code, "require_once __DIR__ . '/dhcarena-lib.php'") !== false,
	   'dhcarena-lib.php is not loaded, so dhca_performance() and dhca_standouts() do not '
	 . 'exist and every feature built on them is quietly dropped');
	/* The headline figure must not run under the column beside it. */
	ok(strpos($code, '.wr-lay .wr-big{--wr-bigmax:116px;font-size:clamp(44px,8.4vw,116px)}') !== false,
	   'the figure is full size inside a two-column card, where it overlaps the second column');
	/* Skull Racer: the race as well as the lap, and the game's own art. */
	ok(strpos($src, "'best_race'") !== false
	   && strpos($src, 'MIN(NULLIF(total_time, 0))') !== false,
	   'only the fastest lap is collected, and a zero-time run could win it');
	ok(strpos($code, 'racing/images/front-cartridge.png') !== false,
	   'the Skull Racer card carries no cartridge art');
	ok(strpos($code, 'Fastest race') !== false, 'the fastest race is never shown');
	/*
	 * "Paid you most" reads as points or currency -- the platform pays
	 * both and this card counts neither. Every figure on the deck says
	 * what it is counting.
	 */
	ok(strpos($code, 'paid you the most traits') !== false,
	   'the source card says "paid you most" without saying paid you most WHAT');
	ok(strpos($code, 'paid you most.</h2>') === false,
	   'the ambiguous wording is still there');
}

echo "\nthe page draws a Fighter the way the rest of the platform does\n";
{
	$pg = (string) file_get_contents(__DIR__ . '/wrapped.php');
	$code = preg_replace('#/\*.*?\*/#s', '', $pg);
	/*
	 * dhcf_layer_order() returns SLOT NAMES, not rows, and the slot is
	 * not always the folder. The first version of this card treated each
	 * layer as an array with its own category and slug and would have
	 * rendered an empty box.
	 */
	ok(strpos($code, 'dhcf_slot_category($k)') !== false,
	   'the hero Fighter maps slots to folders by hand, and two of them differ');
	ok(strpos($code, "\$L['slug']") === false,
	   'the layer loop still treats dhcf_layer_order() as returning rows');
	ok(strpos($code, 'if (empty($tr[$k])) continue;') !== false,
	   'an unused slot is drawn as a missing image');

	/* Audio: asked for, not autoplayed, and unlocked on the gesture. */
	ok(strpos($code, 'autoplay') === false, 'the deck plays music at whoever opens it');
	ok(strpos($code, 'SkAudio.unlock()') !== false,
	   'the audio context is never unlocked, so nothing plays on iOS');
	ok(strpos($code, "audio/tracks/Crypt Crawl Triumph.mp3") !== false,
	   'the triumphant track is not the one wired up');
	ok(strpos($code, "track.loop = true") !== false, 'the track stops partway through the deck');

	/* Reduced motion is honoured by the counter and the pile. */
	ok(strpos($code, "prefers-reduced-motion: reduce") !== false
	   && strpos($code, '@media (prefers-reduced-motion:reduce)') !== false,
	   'the counting numbers and the tilted pile ignore reduced-motion');

	/* Every card is optional; none of them is rendered unconditionally. */
	foreach (array('traits','fighters','arena','bosses','gauntlets','portal','earned','clock') as $c)
		ok(preg_match('/if \(\$[a-z0-9]+ = wr_card\(\$deck, \x27' . $c . '\x27\)\)/', $code) === 1,
		   "the $c card renders even when the collector returned nothing");

	/* Escaping: usernames and trait slugs reach the markup. */
	ok(strpos($code, 'htmlspecialchars($me)') !== false, 'the username is printed unescaped');
	ok(strpos($code, 'rawurlencode($slug)') !== false, 'a trait slug is pasted into a URL raw');
	/*
	 * REPORTED on a phone: "Nothing happens, even scrolling. Also it
	 * horizontal scrolls because it is wider than the mobile viewport."
	 *
	 * Two faults. The deck was an inner overflow-y:auto box 88vh tall,
	 * so the touch gesture scrolled the PAGE and the deck never moved.
	 * And `margin: 0 -14px` -- meant to break out of a gutter -- made
	 * the whole thing 28px wider than the screen.
	 */
	/* EXACTLY ONE SCROLLER, which is the deck. This used to assert that
	   nothing scrolled but the document; the rule is the same shape and
	   the other way round now, and is covered below. */
	ok(substr_count($code, 'overflow-y:auto') === 1,
	   'there is more than one scrolling box, so a swipe has a choice about what to move');
	ok(preg_match('/\.wr\{[^}]*margin:0 -|\.wr\{[^}]*margin: 0 -/', $code) !== 1,
	   'the wrapper still uses a negative margin, which is wider than the viewport');
	ok(strpos($code, 'margin:16px -10px 0') === false,
	   'the pile still hangs outside its own box on both sides');
	/*
	 * ONE SWIPE, ONE SLIDE. Asked for directly, and it only works if
	 * there is exactly ONE scroller and a card is exactly as tall as
	 * it. Every earlier attempt had two -- the document scrolled and
	 * the deck sat inside it under a header -- so a card was never
	 * quite a screen (part exposed) and its snap point was never quite
	 * the top (the fight on the way up).
	 */
	ok(strpos($code, 'html.wr-on, html.wr-on body{height:100%;overflow:hidden}') !== false,
	   'the page can still scroll, so the swipe has two things to move and picks the wrong one');
	ok(strpos($code, 'html.wr-on .wr-deck{position:fixed;z-index:3;') !== false,
	   'the deck is not pinned to the viewport, so a card cannot be exactly one screen');
	/*
	 * position:fixed is laid out against the VIEWPORT, so it escapes
	 * the padding-top: env(safe-area-inset-top) that flexbox.css puts
	 * on body. In the installed PWA there is no browser chrome above
	 * it and the first card ran under the status bar.
	 */
	ok(strpos($code, 'top:calc(env(safe-area-inset-top, 0px) + var(--wr-top, 0px))') !== false,
	   'the fixed deck does not pay the safe-area inset, so it renders under the notch '
	 . 'in the installed PWA');
	/* .navbar is relative at z-index 200, so a deck at top:0 renders
	   behind it; --wr-top is measured from it rather than hardcoded
	   because it is a bar on a desktop and a burger on a phone. */
	ok(strpos($code, "getElementById('navbar')") !== false
	   && strpos($code, "setProperty('--wr-top'") !== false,
	   'the deck does not measure the navbar, so it sits behind the header');
	/* A fixed element spans the window; .container caps at 2000px. */
	ok(strpos($code, 'max-width:2000px;margin-inline:auto') !== false,
	   'the deck is wider than the header on a monitor over 2000px');
	/* The fixed controls and dot rail are laid out against the WINDOW,
	   so on a monitor wider than the 2000px container cap they sat out
	   in the margin beyond the header. */
	ok(strpos($code, '--wr-gut:calc(50% - min(1000px, 50vw))') !== false,
	   'there is no gutter measure, so the fixed controls cannot find the container edge');
	/* On a phone both rails hug the screen edge -- there is no
	   container gutter to find. The gutter only exists once the window
	   is wider than the cap, so SOME rule for each rail has to read
	   it; which one is a detail, and scanning only the first match
	   picked up a one-line enhancement and reported a false failure. */
	foreach (array('.wr-top{', '.wr-dots{') as $sel) {
		$blk = ''; $at = 0;
		while (($at = strpos($code, $sel, $at)) !== false) {
			$blk .= substr($code, $at, 320); $at += strlen($sel);
		}
		ok(strpos($blk, 'var(--wr-gut)') !== false,
		   "$sel is pinned to the window edge, so it falls outside the header on a wide screen");
	}
	ok(strpos($code, 'left:env(safe-area-inset-left, 0px);right:env(safe-area-inset-right, 0px)') !== false,
	   'the deck ignores the side insets, so a landscape notch clips it');
	ok(strpos($code, 'inset:0;z-index:3') === false,
	   'the deck is back to inset:0, which covers the status bar');
	ok(strpos($code, 'scroll-snap-type:y mandatory') !== false,
	   'the snap is not mandatory, so a swipe can leave a card part exposed');
	ok(strpos($code, 'scroll-snap-stop:always') !== false,
	   'a hard flick skips cards instead of advancing one');
	ok(strpos($code, 'html.wr-on .wr-s{height:100%;min-height:0;') !== false,
	   'a card is not exactly the scroller height, so a snap shows a sliver of the next one');
	/* The observer watches the deck, not the document that no longer moves. */
	ok(strpos($code, '{ root: deck, threshold:') !== false,
	   'the dot rail and the counters watch the document, which no longer scrolls');
	/* And the owner diagnostics have to be reachable with the page pinned. */
	/* Matched on the rendered heading, not the explanatory comment --
	   $code has the comments stripped and the first version of this
	   looked for a phrase that only exists in one. */
	$diagAt = strpos($code, 'what this year could not draw');
	$dotsAt = strpos($code, 'id="wr-dots"');
	ok($diagAt !== false && $dotsAt !== false && $diagAt < $dotsAt,
	   'the admin diagnostics sit outside the deck, which cannot be reached once the page is pinned');
	/* The share label is escaped by the helper, so it must be a glyph. */
	ok(strpos($code, '&#120143;') === false,
	   'the share button still passes an HTML entity to a helper that escapes it');
	ok(strpos($code, "classList.add('wr-on')") !== false,
	   'the snap is applied without JS, so a no-JS page is trapped between cards');
	/* The ORDER is the rule, not the number: plain vh first as the
	   fallback, then svh for browsers that have it. Written the other
	   way round, vh wins and a phone's address bar resizes the cards
	   mid-scroll. */
	ok(preg_match('/min-height:(\d+)vh;min-height:\1svh/', $code) === 1,
	   'the svh fallback is the wrong way round, so plain vh wins and a phone address bar '
	 . 'resizes the cards mid-scroll');
	/*
	 * REPORTED: "There is nothing on the initial slide either. All
	 * black except for scroll nav on the right."
	 *
	 * Two causes. The wash was a ::before pinned over the whole card at
	 * z-index:-2 filled with an opaque --ink -- anything that stops
	 * that negative index resolving leaves a black rectangle on top of
	 * the content. And the content was centred in a card a full
	 * viewport tall with the site header above it, which put the
	 * opening headline about a screen below the fold.
	 */
	/*
	 * flexbox.css:1850 is `section { opacity: 0 }`, a reveal-on-scroll
	 * that needs a script to add .active. Nine <section> cards
	 * inherited it and the whole deck rendered invisible -- a black
	 * page with a working dot rail. Scrolling had worked all along.
	 */
	ok(preg_match('/\.wr-s\{opacity:1;/', $code) === 1,
	   'the cards do not override the platform reveal-on-scroll, so every one of them '
	 . 'renders at opacity 0');
	ok(strpos($code, '.wr-s::before') === false,
	   'the card still paints an opaque layer over its own content');
	ok(strpos($code, 'isolation:isolate') === false,
	   'the card still depends on a stacking context to not hide itself');
	/* CENTRED is right now that the deck starts below the header. It was
	   top-aligned to escape the header pushing card one below the fold,
	   and with that gone the corner just read as empty: "everything
	   being in the left corner feels diminished". */
	/* Scoped to .wr-s: .wr-ic centres its glyph too, so the bare needle
	   matched the icon rule and survived the mutation. */
	/* A phone card is TOP-aligned -- centring hides a tall card's
	   heading off the top -- and the two-column card centres again at
	   860px, where there is room. */
	/*
	 * SAFE CENTRE IS BOTH ANSWERS. Plain `center` pushes a tall card's
	 * heading off the top where it cannot be recovered; plain
	 * flex-start leaves a text-only card in the corner of a screen
	 * measured at 61% empty. `safe` centres while it fits and falls
	 * back to the start edge the moment it does not -- so there is one
	 * rule at every width rather than two that have to be kept apart.
	 */
	$wrs = substr($code, (int)strpos($code, '.wr-s{opacity:1'), 620);
	ok(strpos($wrs, 'justify-content:safe center') !== false,
	   'a card either clips its heading off the top or sits in the corner of an empty '
	 . 'screen, depending on which of the two plain alignments is in force');
	/*
	 * overflow-x on its own computes overflow-y to auto, which makes a
	 * scroll container -- the very thing that was just removed.
	 */
	ok(strpos($code, 'overflow-x:clip}') === false && strpos($code, 'text-align:left;overflow:clip}') !== false,
	   'overflow-x alone silently turns the wrapper back into a scroll container');
	/* Nothing may be wider than the screen. */
	ok(strpos($code, '.wr *{box-sizing:border-box;max-width:100%}') !== false,
	   'a child can still exceed the viewport width');
	/* The controls are three icons in the corner, not a bar across every
	   card: they are touched once and were costing a strip of all of
	   them. */
	/* 'wr-bar' is a substring of 'wr-bars', the 24-hour clock -- the
	   loose needle matched the wrong thing. */
	ok(strpos($code, 'class="wr-top"') !== false && strpos($code, 'class="wr-bar"') === false,
	   'the controls are still a full-width bar rather than icons in the corner');
	ok(strpos($code, 'class="wr-ic" id="wr-sound"') !== false,
	   'the sound control is not an icon');
	/*
	 * AUTOPLAY IS ATTEMPTED AND THE ICON TELLS THE TRUTH. Every browser
	 * refuses audio no gesture started, so the promise is caught and
	 * the glyph stays on play when it is blocked.
	 */
	ok(strpos($code, 'autostart()') !== false, 'the track never tries to start by itself');
	/* A refused autoplay is picked up by the first gesture of any kind,
	   rather than waiting for somebody to find the sound button. */
	ok(strpos($code, "['pointerdown', 'touchstart', 'keydown', 'wheel']") !== false
	   && strpos($code, 'once: true') !== false,
	   'a blocked autoplay never retries, so the track only ever starts from the button');
	/* And nothing plays a sound just because a card scrolled past. */
	ok(strpos($code, "ping('equip')") === false,
	   'a sound effect still fires on every slide change');
	/* The controls clear the mobile menu button, measured not assumed. */
	/*
	 * --wr-burger IS GONE AND MUST STAY GONE. It measured the menu
	 * button so the rail could sit beside it; it was wrong every time
	 * and the symptom was always the controls being unreachable. The
	 * rail is below the burger now -- no width to measure.
	 */
	ok(strpos($code, '--wr-burger') === false,
	   'the controls are measuring the burger again, which has never once been right');
	/* The handlers are named now; the property is the same -- a refused
	   play() must leave the icon on the play glyph. */
	ok(strpos($code, 'p.then(started).catch(blocked)') !== false
	   && strpos($code, 'function blocked() {') !== false
	   && preg_match('/function blocked\(\) \{\s*on = false; paintSound\(\);/', $code) === 1,
	   'a blocked autoplay leaves the icon claiming the track is playing');

	/* The owner can see what did not draw; a player cannot. */
	ok(strpos($code, "!empty(\$wr_rights['ok'])") !== false,
	   'the failure diagnostics render for every player, not just the owner');
	ok(strpos($code, 'wrapped_errors()') !== false && strpos($code, 'wrapped_collectors()') !== false,
	   'a card that silently did not render leaves no way to find out why');

	/*
	 * RAIDS WERE COUNTED AGAINST THE WRONG IDS. offense_id and
	 * defense_id name REALMS; the collector compared them to a user id,
	 * which matched whatever raids a realm sharing that number was in.
	 * Every raid query in db.php joins realms to reach a user.
	 */
	ok(strpos($src, 'INNER JOIN realms my ON my.id = ra.$mine') !== false
	   && strpos($src, 'WHERE my.user_id = $uid') !== false,
	   'raids are still counted by comparing a realm id to a user id, so the totals belong '
	 . 'to whichever realm happens to carry that number');
	/* Whom, where, and how it went -- all three were in the table. */
	ok(strpos($src, 'ra.outcome = 1') !== false && strpos($src, 'ra.outcome = 2') !== false,
	   'the raids card counts raids without saying how many were won or repelled');
	ok(strpos($src, "rx.faction = 'defense'") !== false,
	   'the raids card never says which ground was fought over');
	/* And in which direction: 'credit' against the defender is a level
	   they GAINED repelling you, so faction alone counts your losses. */
	ok(strpos($src, "rx.type = 'debit'") !== false,
	   'the ground tally counts levels the defender gained repelling you as if you '
	 . 'had taken them');
	ok(strpos($code, 'class="wr-foes') !== false && strpos($code, 'wr_av($fo[') !== false,
	   'the raids card never names an opponent');

	/*
	 * TWO GAMES IN ONE TABLE. Monstrocity rows are project_id 36 and
	 * Skull Swap rows are project_id 0, and an unfiltered query
	 * reported one as the other.
	 */
	ok(strpos($src, 'AND project_id = 36') !== false,
	   'the Monstrocity card counts Skull Swap rows too, because both games write to `scores`');
	/* And a row is a reward cycle, not a run; `attempts` is the run. */
	ok(strpos($src, 'SUM(attempts)') !== false,
	   'the Monstrocity card reports reward cycles as if they were runs');

	/*
	 * THE MONSTROCITY BOSSES, which are not the DHC bosses. `encounters`
	 * logs the damage a player put into each one -- the same rows
	 * distributeBounties() pays against.
	 */
	ok(strpos($src, "wrapped_has(\$conn, 'encounters', 'damage_dealt')") !== false
	   && strpos($src, 'SUM(e.damage_dealt)') !== false,
	   'the Monstrocity boss slide does not read the damage that is actually recorded');
	ok(strpos($src, "'images/monstrocity/bosses/'") !== false,
	   'the Monstrocity boss slide draws no boss art');
	ok(strpos($code, 'class="wr-bosses') !== false
	   && strpos($code, "wr_card(\$deck, 'mboss')") !== false,
	   'the Monstrocity boss slide is collected and never drawn');

	/*
	 * THE DAILY REWARD, as points rather than as the traits it drops.
	 * A claim is a credit with bonus = 1; a finished week is one whose
	 * amount is a tier-7 payout, and dailyStreakAmountSql() owns that
	 * list so the count survives the next ladder change.
	 */
	ok(strpos($src, 't.bonus = 1') !== false,
	   'the daily reward card does not identify a claim the way the platform marks one');
	ok(strpos($src, "dailyStreakAmountSql('t.amount')") !== false,
	   'the daily card hardcodes a tier-7 amount, so it stops counting when the ladder moves');
	ok(strpos($code, 'class="wr-chest"') !== false
	   && strpos($code, 'images/chest/open.webp') !== false,
	   'the daily reward slide does not showcase the opened chest');
	ok(strpos($code, 'class="wr-pt') !== false,
	   'the daily reward slide never says which points they got the most of');

	/*
	 * A CURRENCY DRAWS AS ITS ICON. Three cards printed the word next
	 * to the figure while every other payout on the platform draws
	 * icons/<currency>.png.
	 */
	ok(strpos($code, 'function wr_cur(') !== false
	   && substr_count($code, "wr_cur('CARBON'") >= 2,
	   'a card still spells out the currency instead of drawing its icon');

	/*
	 * THE THEME ART WAS INVISIBLE, not missing. A negative z-index
	 * inside a parent that opens no stacking context paints behind that
	 * parent's own opaque background.
	 */
	ok(strpos($code, 'class="wr-realmart"') !== false && strpos($code, 'wr-bgart') === false,
	   'the realm theme art is a full-bleed background again, rather than sitting in the '
	 . 'right-hand column the way every other card holds its art');
	ok(strpos($code, 'z-index:-1') === false,
	   'something is parked at a negative z-index, which inside a parent that opens no '
	 . 'stacking context paints behind that parent own background');
	/* And a location is drawn, not just named. */
	ok(strpos($src, "'icons/locations/'") !== false,
	   'a realm location is listed without the icon realms.php already has for it');

	/*
	 * THE SHOWCASE IS SORTED BY RARITY. The SQL cannot do it -- rarity
	 * arrives per slug after the rows are back -- so the sort is in PHP.
	 */
	ok(strpos($src, 'usort($pieces, function ($a, $b) use ($rank)') !== false
	   && strpos($src, '$rank = array_flip(wrapped_tiers());') !== false,
	   'the trait showcase is ordered by how many dropped, so a lone Mythic sits below '
	 . 'a pile of Commons');

	/* Every collector the diagnostic reports on names a table. */
	foreach (wrapped_collectors() as $cn) {
		if (in_array($cn, array('opening', 'earned', 'clock'), true)) continue;
		$tbl = wrapped_card_tables();
		ok(isset($tbl[$cn]),
		   "the diagnostic says \"no table mapped\" for $cn, which answers nothing");
	}

	/* Missions proper, not just the traits they paid. */
	ok(strpos($code, "wr_card(\$deck, 'missions')") !== false,
	   'the Missions collector runs and its slide is never drawn');

	/*
	 * `status` IS A STRING. Both crypt games write 'active'/'won'/'lost'
	 * and this compared the column to the number 2, so the cleared
	 * count was either always zero or, on an ENUM, counting whichever
	 * label sits at index 2.
	 */
	ok(strpos($src, "SUM(status = 'won')") !== false && strpos($src, 'SUM(status = 2)') === false,
	   "a crypt run counts as cleared by comparing a status string to the number 2");
	/* Depth, drawn with the backdrop the game plays that depth against. */
	ok(strpos($src, 'cryptcrawlRoomThemeFile') !== false
	   && strpos($src, 'cryptconquestKingdomThemeFile') !== false,
	   'the crypt cards never show how deep a run got, or the art it got there through');

	/*
	 * OBSCURA IS A TEST OF COLLECTIONS, NOT OF YOUR OWN WALLET.
	 * obscuraPickPuzzle() samples the whole nfts table and asks which
	 * COLLECTION the crop came from; the player's holdings never enter
	 * into it. The card claimed otherwise in so many words.
	 */
	ok(strpos($src, 'FROM collections c') !== false
	   && strpos($src, "'card' => 'obscura'") !== false,
	   'the Obscura card is built from something other than the collection catalogue '
	 . 'the game actually quizzes on');
	ok(stripos($code, 'from your own wallet') === false,
	   "the Obscura card still tells the player the art is theirs, which it is not");

	/* The enemy ladder, from the roster the game itself walks. */
	ok(strpos($src, 'monstrocity-default-characters.php') !== false
	   && strpos($src, "'images/monstrocity/monstrocity/'") !== false,
	   'the Monstrocity card does not show the enemies beaten on the way up');
	ok(substr_count($code, 'class="wr-lad') >= 3,
	   'the ladder of levels is missing from one of the three slides that need it');
	/* Consecutive depths share a backdrop, so they share a card. */
	ok(strpos($src, "\$levels[\$k]['art'] === 'images/themes/' . \$art") !== false,
	   'two depths mapped to the same backdrop still draw as two identical cards');

	/* Missions shows the quests, not the same eight crew every time. */
	ok(strpos($src, 'mission_art_url(') !== false && strpos($src, "'nfts' => \$nfts") === false,
	   'the Missions card still draws the NFTs sent rather than the quests run');

	/* The chest glows, and the glow is the layer that moves. */
	/*
	 * THE CHEST IS COMPOSED LIKE THE CLAIM MODAL'S. Both files are the
	 * same artwork at the same size, so the glow is inset:0 over the
	 * chest and the pulse is opacity only -- scaling or offsetting it
	 * slides drawn light off the opening and onto the lid, which is
	 * exactly what the first cut did.
	 */
	ok(strpos($code, 'images/chest/glow.webp') !== false
	   && strpos($code, '@keyframes wr-breathe') !== false,
	   'the daily chest has no glow, or the glow does not animate');
	ok(preg_match('/@keyframes wr-breathe\{[^}]*transform/', $code) !== 1
	   && strpos($code, '.wr-chest .glow{animation:wr-breathe') !== false,
	   'the chest glow is scaled rather than faded, which moves light that is drawn to '
	 . 'sit in one place');
	ok(strpos($code, 'mix-blend-mode') === false,
	   'the chest glow is blended on top of art that already composites itself');
	/* And it paints over the chest, as it does in the modal. */
	ok(preg_match('~open\\.webp[^<]*>\\s*<img class="glow"~s', $code) === 1,
	   'the glow is drawn under the lid it is supposed to be spilling past');
	/* The Portal draws its own vortex. */
	ok(strpos($code, 'images/portal/vortex.webp') !== false,
	   'the Portal slide leaves its own art unused beside an empty column');
	/* Motion is opt-out everywhere it is introduced. */
	ok(substr_count($code, 'prefers-reduced-motion') >= 2,
	   'an animation was added with no prefers-reduced-motion escape');

	/*
	 * A LONE FLEX ITEM TAKES THE WHOLE ROW. One raid opponent rendered
	 * its realm backdrop a thousand pixels wide with the name pushed
	 * off the card, which is how art ended up on the page attributed to
	 * nobody.
	 */
	ok(strpos($code, '.wr-foe{flex:1 1 clamp(170px,19%,250px);min-width:0;max-width:300px') !== false,
	   'a single opponent still grows to fill the row');
	ok(strpos($code, 'class="cred"') !== false,
	   "an opponent's realm art is shown without saying whose realm it is");

	/*
	 * THE CLOCK COUNTS PLAYS, NOT PAYOUTS. One query against
	 * `transactions` meant staking distributions, leaderboard payouts
	 * and bounty splits -- all written by crons, all at one hour,
	 * against everybody at once -- decided the player's "peak hour".
	 * Only bonus = 1 survives from that table, because a daily claim is
	 * a button somebody presses.
	 */
	ok(preg_match('/function wrapped_card_clock.*?\n\}/s', $src, $ckm) === 1,
	   'the clock collector could not be found to check what it reads');
	$ckSrc = isset($ckm[0]) ? $ckm[0] : '';
	/* The simple sources are rows in the table list; the three that
	   need a join name their table in a FROM. Checked in the shape they
	   actually appear in, because a bare table name also matches the
	   wrapped_has() guard beside it -- which is how the first version
	   of this check survived having its FROM clause rewritten. */
	foreach (array('missions', 'cryptcrawls', 'cryptconquests', 'skull_racer_runs',
	               'obscura_scores', 'encounters', 'scores') as $tb)
		ok(strpos($ckSrc, "array('" . $tb . "', '") !== false,
		   "the clock does not count $tb, so a whole game is missing from when-you-play");
	foreach (array('gauntlets_encounters e', 'raids ra', 'dhc_arena_battles b') as $tb)
		ok(strpos($ckSrc, 'FROM ' . $tb) !== false,
		   "the clock does not read $tb, so a whole game is missing from when-you-play");
	ok(strpos($ckSrc, "type = 'credit' AND bonus = 1") !== false,
	   'the clock counts every transaction, so a nightly payout cron decides the peak hour');
	/* And the card says what the bars are. */
	ok(stripos($code, 'Every hour you were on the platform') === false,
	   'the clock card still claims to show time on the platform, which it has never '
	 . 'been able to measure');

	/*
	 * DROP SHIP IS FIVE GAMES. Oculus Lounge, Filthy Mermaid, Dread
	 * City and DHC2 Fighters all run on the Drop Ship dashboard, pay
	 * the same drop, and write their own source into dhc_trait_drops.
	 * Counting source = 'dropship' alone reported a fraction of it.
	 * Derived from the url prefix so a sixth theme is counted the day
	 * it is added.
	 */
	ok(strpos($src, "strpos((string)\$g['url'], 'dropship/') === 0") !== false,
	   'the Drop Ship card counts one theme and silently drops the other four');
	/* Anchored to the CONSTRUCTED list, not to the literal one the
	   Portal card already had -- a bare 'source IN (' matched that and
	   asserted nothing about this. */
	ok(strpos($src, "\$in = 'source IN (' . implode(',', \$keys) . ')';") !== false,
	   'a trait-source card can only ever read a single source key');

	/*
	 * THE SLIDES ARE IN THE ORDER THEY ARE MEANT TO BE READ, and that
	 * order lives in file order rather than in any list, so nothing
	 * else protects it. Earned used to sit in the middle of the DHC
	 * run, the daily claim between raids and missions, and the realm
	 * AFTER the two cards that are about it.
	 */
	$want = array(
		"wr_card(\$deck, 'traits')", "wr_card(\$deck, 'fighters')",
		"wr_card(\$deck, 'portal')", "wr_card(\$deck, 'drops')",
		"wr_card(\$deck, 'arena')", "wr_card(\$deck, 'bosses')",
		"wr_card(\$deck, 'gauntlets')", "wr_card(\$deck, 'monstrocity')",
		"wr_card(\$deck, 'mboss')", "array('cryptcrawl', 'cryptconquest')",
		"wr_card(\$deck, 'racer')", "wr_card(\$deck, 'obscura')",
		"wr_card(\$deck, 'realms')", "wr_card(\$deck, 'guardians')",
		"wr_card(\$deck, 'raids')", "wr_card(\$deck, 'missions')",
		"wr_card(\$deck, 'daily')", "wr_card(\$deck, 'earned')",
		"wr_card(\$deck, 'clock')");
	$at = -1; $outOf = '';
	foreach ($want as $needle) {
		$i = strpos($code, $needle);
		if ($i === false) { $outOf = $needle . ' (missing)'; break; }
		if ($i < $at) { $outOf = $needle; break; }
		$at = $i;
	}
	ok($outOf === '', "the deck is out of order at $outOf");
	/* And the collector list walks the same five acts, so the deck
	   array, the diagnostic and the slides cannot disagree. */
	$cl = wrapped_collectors();
	ok(array_search('earned', $cl, true) > array_search('raids', $cl, true)
	   && array_search('portal', $cl, true) < array_search('arena', $cl, true)
	   && array_search('realms', $cl, true) < array_search('raids', $cl, true),
	   'wrapped_collectors() is no longer in the order the slides are read in');

	/*
	 * WHAT SHIPPED, AND IT IS THE LAST THING BEFORE THE THANK YOU.
	 *
	 * The tease slide and the We Are Skulliance slide were built and
	 * then cut -- "remove the final two slides, they aren't working" --
	 * so the deck ends the way it did before: what shipped, then the
	 * close that carries Share and Start over.
	 */
	ok(strpos($code, 'wrapped_shipped($year)') !== false
	   && strpos($code, 'class="wr-ship"') !== false,
	   'the deck never says what shipped this year');
	$sh = wrapped_shipped(2026);
	ok(count($sh) >= 10, 'the 2026 ship list is empty or nearly so');
	$shJoined = '';
	foreach ($sh as $row) $shJoined .= ' ' . $row[1];
	ok(stripos($shJoined, 'infiltration') === false,
	   'Infiltration is named on a page a player is invited to share');
	ok(wrapped_shipped(1999) === array(),
	   'a year with no ship list returns something, so the card draws empty');
	ok(strpos($code, 'class="wr-ship"') < strpos($code, 'Thank you for playing'),
	   'what shipped is drawn after the goodbye');
	/* MULTICOL, NOT GRID: an auto-fit grid fills row first, so a
	   chronological list reads Apr-Jun-Aug across and every column is
	   out of order. */
	ok(preg_match('/\.wr-ship\{[^}]*columns:/', $code) === 1,
	   'the ship list is laid out row-first, so its months are out of order');
	/* Start over is on the last slide, where the end of the deck is. */
	ok(strpos($code, 'id="wr-restart"') > strpos($code, 'class="wr-ship"'),
	   'Start over sits before the end of the deck');

	/* Skull Racer ships with three pieces of art and the card had one. */
	foreach (array('racing/images/skullracer.jpg', 'racing/images/backcover.jpg',
	               'racing/images/front-cartridge.png') as $ra)
		ok(strpos($code, $ra) !== false, "the Skull Racer card does not show $ra");

	/*
	 * ANYTHING THAT YIELDS TRAITS SAYS SO, on its own card. Twenty-odd
	 * sources pay DHC traits and the deck surfaced four of them -- the
	 * four with no other slide. The pile is attached in wrapped_build()
	 * rather than in twelve collectors, so a game added later only has
	 * to appear in wrapped_trait_keys().
	 */
	ok(strpos($src, 'function wrapped_trait_pile(') !== false
	   && strpos($src, "GROUP BY source ORDER BY n DESC") !== false,
	   'the games that paid traits come from a hand-written map rather than from the '
	 . 'ledger, so a source with no card of its own goes uncounted');
	ok(strpos($src, 'function wrapped_trait_keys(') === false,
	   'the card-to-game map is still in use, and it is what left four sources out');
	ok(strpos($code, 'class="wr-games"') !== false,
	   'the trait piles are collected and never drawn anywhere');
	ok(strpos($code, 'class="wr-games"') < strpos($code, "wr_card(\$deck, 'arena')"),
	   'Traits from games is drawn after the games themselves');
	/* The two games that had a trait-only slide are real cards now. */
	ok(strpos($code, "wr_card(\$deck, 'swap')") !== false
	   && strpos($src, "'card' => 'swap'") !== false,
	   'Skull Swap is a trait pile with none of the game it came from');
	ok(strpos($code, "wr_card(\$deck, 'infil')") !== false
	   && strpos($code, 'class="wr-said"') !== false,
	   'Infiltration never shows a single thing the player actually wrote');
	ok(strpos($src, "s.state = 'verified'") !== false,
	   'an unverified Infiltration reply could be quoted back as if it had counted');
	/* The collection card: what you hold, not what you earned. */
	ok(strpos($code, "wr_card(\$deck, 'collection')") !== false
	   && strpos($src, "'card' => 'collection'") !== false,
	   'nothing on the deck says which collection the player actually holds');
	/* And a race time reads as a time. */
	ok(strpos($code, 'function wr_time(') !== false
	   && strpos($code, "wr_time(\$rc['best_race'])") !== false,
	   'a three-minute race is printed as 214.37s, which is arithmetic, not a time');

	/*
	 * NO CLASS IS DEFINED TWICE AT THE TOP LEVEL.
	 *
	 * THREE BUGS IN ONE DAY CAME FROM THIS, all of them from reusing a
	 * name the stylesheet had already spent: .wr-boss restyled the DHC
	 * boss list into 64px thumbnails in 400px cards; .wr-cur was the
	 * Earned card's layout block AND an inline currency icon, so a
	 * height meant for a glyph collapsed the block and printed the
	 * figure over the chart; .wr-pile was dead rules from the old
	 * Portal heap that a new .wr-pile silently inherited a 46vh clip
	 * and a rotation from. None of them error, none of them show up in
	 * review, and all three looked like layout bugs somewhere else.
	 *
	 * Overrides inside @media are the normal, intended way to do this,
	 * so those are stripped first. What is left is two bare rules for
	 * one class, which is always a mistake here. The two allowed are
	 * deliberate splits: .wr holds the palette in one block and a
	 * layout variable in another, and .wr-yr is a base plus a skin.
	 */
	if (preg_match('~<style>(.*?)</style>~s', $pg, $sm)) {
		$css = preg_replace('~@(?:media|supports|keyframes)[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~s',
		                    '', $sm[1]);
		preg_match_all('~(^|\})\s*(\.[a-z-]+)\s*\{~m', $css, $cm);
		$dupes = array();
		foreach (array_count_values($cm[2]) as $cls => $n)
			if ($n > 1 && !in_array($cls, array('.wr', '.wr-yr'), true)) $dupes[] = $cls;
		ok($dupes === array(),
		   'a class is defined twice outside any media query, so one rule is silently '
		 . 'restyling the other: ' . implode(', ', $dupes));
	}

	/*
	 * THE LINK IS SHAREABLE, AND LANDS ON WHOSE YEAR IT IS.
	 *
	 * Without ?u= the post sent every reader to their own recap, or,
	 * logged out, to the front page. Public the way profile.php is
	 * public -- see wrapped_public() for the two things that never
	 * leave the owner's own view.
	 */
	ok(strpos($code, "\$_GET['u']") !== false && strpos($code, "wrapped_public(\$deck,") !== false,
	   'the recap cannot be opened for another player, so a shared link goes nowhere useful');
	/*
	 * AND NO LOGIN GATE. skulliance.php redirects a visitor with no
	 * session to error.php before a byte renders, so ?u= returned a
	 * 302 to everyone a share is aimed at -- public in every respect
	 * except the one that mattered. profile.php is the precedent: no
	 * gate, session read defensively for the header.
	 */
	ok(strpos($code, "include 'skulliance.php'") === false,
	   'the login gate is back, so the public share link 302s every logged-out reader '
	 . 'to the error page');
	ok(strpos($code, "\$name = '';") !== false && strpos($code, '$avatar_url = \'\';') !== false,
	   'header.php is handed an undefined $name, which is what the gate used to set');
	ok(strpos($code, "\$wr_link = 'wrapped.php?u='") !== false
	   && strpos($code, "shareOnXButton(\$shareBody, \$wr_link,") !== false,
	   'the share button still points at the bare page');
	ok(strpos($src, 'function wrapped_public(') !== false
	   && strpos($src, "if (\$c['card'] === 'infil') continue;") !== false,
	   'Infiltration survives into a view anyone can open');
	/* The owner's diagnostics are not printed over somebody else's year. */
	ok(strpos($code, '$wr_rights = ($wr_is_me && function_exists') !== false,
	   'the failure diagnostics render on a shared recap');
	/* And changing the year keeps whose recap it is. */
	ok(strpos($code, "q.set('year', yr.value)") !== false,
	   'changing the year on a shared recap bounces the reader onto their own');

	/*
	 * THE UNFURL. og:image is this player's own card, not the one
	 * stock picture every shared recap used to carry, and the numbers
	 * are in the text because the image carries none -- there is no
	 * TTF in this repo.
	 */
	foreach (array('og:image', 'twitter:card', 'og:title', 'og:description',
	               'twitter:image', 'og:image:width') as $m)
		ok(strpos($code, $m) !== false, "the unfurl has no $m");
	/* Addressed as a .jpg with no query string -- see wrapped-card.php
	   for why. The ?u= form still works for anything already pointing
	   at it. */
	ok(strpos($code, "'wrapped-card.php/' . rawurlencode(\$me)") !== false,
	   'the share card is the same stock image for every player');
	$cd2 = (string) file_get_contents(__DIR__ . '/wrapped-card.php');
	ok(strpos($cd2, "\$_SERVER['PATH_INFO']") !== false
	   && strpos($cd2, "preg_match('/^(.*)-(\\d{4})\$/'") !== false,
	   'the card cannot be reached at the .jpg URL the page advertises, so every unfurl '
	 . 'asks for a picture that is not there');
	/*
	 * ONE BUILDER FOR THE HEAD. The page and the crawler shortcut both
	 * emit it, and two copies would drift -- and the copy that drifts
	 * is the one nobody can see without posting a link somewhere.
	 */
	ok(strpos($code, 'function wr_meta(') !== false
	   && substr_count($code, 'wr_meta($') >= 2,
	   'the unfurl head is written out twice, so the two can drift');
	/*
	 * A CRAWLER READS THE HEAD AND DISCARDS THE BODY, so building
	 * twenty-five collectors for it spends five and a half seconds on
	 * output nobody reads -- close enough to an unfurl timeout to be
	 * the difference between a card and no card.
	 */
	ok(strpos($code, 'function wr_is_unfurler(') !== false
	   && strpos($code, 'Twitterbot') !== false && strpos($code, 'Discordbot') !== false,
	   'a link crawler builds the whole deck to read four meta tags');
	ok(strpos($code, 'wr_is_unfurler() && ($wr_warm = wr_meta_get(') !== false,
	   'the crawler shortcut fires without a cached blurb, so it would serve a head '
	 . 'with no description in it');
	/* The shortcut must run before the deck is built, or it saves nothing. */
	ok(strpos($code, 'wr_is_unfurler()') < strpos($code, '$deck = wrapped_build('),
	   'the crawler shortcut runs after the deck it exists to avoid');
	/* And the blurb cache is keyed on the file that writes it. */
	ok(strpos($code, "(int)@filemtime(__FILE__)") !== false,
	   'the blurb cache survives a wording change, so a crawler is served the old one');
	ok(strpos($code, 'summary_large_image') !== false,
	   'X renders the card as a thumbnail rather than full width');
	/* The card endpoint is text-free and cached, like the Arena's. */
	$cd = (string) file_get_contents(__DIR__ . '/wrapped-card.php');
	ok(strpos($cd, 'imagettftext') === false && strpos($cd, 'imagestring') === false,
	   'the share card draws text, and there is no TTF here to draw it with');
	ok(strpos($cd, "if (is_file(\$cache) && filesize(\$cache) > 0) wrc_send(\$cache);") !== false,
	   'every unfurl rebuilds a twenty-collector deck');
	ok(strpos($cd, 'ob_start();') === 0 || strpos($cd, "ob_start();") !== false,
	   'a notice can print in front of the JPEG header, which is a corrupt image the '
	 . 'crawler then caches');

	/*
	 * EVERY GAME IN THE ACT IT BELONGS TO. Skull Swap and Infiltration
	 * sat in the Collection act, left there when the four trait-only
	 * slides were broken up. Skull Swap is a match-3 and belongs with
	 * the other two -- it shares the `scores` table with Monstrocity --
	 * and Infiltration is a thing you show up for, like missions and
	 * the daily claim.
	 */
	ok(strpos($code, "wr_card(\$deck, 'swap')") > strpos($code, "wr_card(\$deck, 'mboss')")
	   && strpos($code, "wr_card(\$deck, 'swap')")
	      < strpos($code, "array('cryptcrawl', 'cryptconquest')"),
	   'Skull Swap is not with the other match-3s');
	ok(strpos($code, "wr_card(\$deck, 'infil')") > strpos($code, "wr_card(\$deck, 'daily')")
	   && strpos($code, "wr_card(\$deck, 'infil')") < strpos($code, "wr_card(\$deck, 'earned')"),
	   'Infiltration is not with the other things you show up for');
	ok(strpos($code, "wr_card(\$deck, 'swap')") > strpos($code, "wr_card(\$deck, 'drops')"),
	   'Skull Swap is still sitting inside the Collection act');

	/*
	 * A SLIDE WEARS THE LAUNCHPAD'S OWN ICON, from the Launchpad's own
	 * map -- a second list here would drift the first time one was
	 * renamed. Optional by construction: images deploy by FTP outside
	 * this repo, so an upload that has not landed has to leave the
	 * heading as it was.
	 */
	ok(strpos($code, 'function wr_ico(') !== false
	   && strpos($code, 'global $lp_icons;') !== false
	   && strpos($code, 'launchpad-catalogue.php') !== false,
	   'the slide icons are a second copy of the Launchpad map rather than the map');
	ok(strpos($code, "src=\"icons/'") !== false && strpos($code, "onerror=\"this.remove()\"") !== false,
	   'a slide icon that has not been uploaded breaks the heading');
	ok(substr_count($code, 'wr_ico(') >= 12,
	   'most slides still have no icon beside their name');
	/* IN PIXELS, NOT em: .wr-k is a 10px eyebrow, so an em-sized icon
	   came out at 19px -- too small to tell what the picture was. */
	ok(preg_match('/\.wr-gi\{height:clamp\((\d+)px/', $code, $gm) === 1 && (int)$gm[1] >= 48,
	   'the slide icon is too small to make out what the picture is');
	/* Stacked above the name, so the eyebrow's line height stops being
	   the thing that bounds it. */
	ok(strpos($code, '.wr-k:has(.wr-gi){display:flex;flex-direction:column') !== false,
	   'the icon sits beside a 10px eyebrow, which is what capped it twice');
	/* And every name passed to it is one the Launchpad actually knows. */
	if (preg_match_all("/wr_ico\('([^']+)'\)/", $code, $im)) {
		require_once __DIR__ . '/lib/launchpad-catalogue.php';
		$bad = array();
		foreach (array_unique($im[1]) as $nm) if (empty($lp_icons[$nm])) $bad[] = $nm;
		ok($bad === array(),
		   'a slide asks for an icon the Launchpad has no entry for: ' . implode(', ', $bad));
	}
	/* The two games with art of their own draw it. */
	ok(strpos($code, 'images/skullswap-bg.webp') !== false,
	   'Skull Swap is a number on an empty card');
	/* NOT the hero: it is the same purple X the slide's icon already
	   draws, only bigger, and two pictures of one thing reads as a
	   mistake. The icon is the art. */
	ok(strpos($code, 'images/infiltration/hero.webp') === false
	   && strpos($code, "wr_ico('Infiltration')") !== false,
	   'Infiltration draws its hero art beside an icon of the same thing');

	/*
	 * A CARD HAS TO FIT A PHONE. A slide is exactly one viewport tall
	 * with overflow hidden, so anything that does not fit is not
	 * scrolled to -- it is gone. Desktop padding alone was 150px of a
	 * tall phone's 896 before a word was drawn.
	 */
	/*
	 * MOBILE FIRST, AND NOTHING CARRIES A HEIGHT OF ITS OWN.
	 *
	 * The base rules ARE the phone; wider screens are min-width
	 * enhancements. The old shape was a desktop card plus a
	 * max-width:700px block of thirty corrections, including a 48vh
	 * cap on eleven panels -- and every one of those caps clipped
	 * something, which is what the fit grids replaced.
	 */
	ok(strpos($code, '@media (max-width:700px){') === false
	   && strpos($code, '@media (max-width:860px){') === false,
	   'the layout is back to a desktop design with phone-sized corrections bolted on');
	ok(strpos($code, '@media (min-width:860px){') !== false,
	   'there is no two-column enhancement, so a monitor gets the phone layout');
	ok(preg_match('/max-height:\d+vh/', $code) !== 1,
	   'a panel carries its own vh cap again, which is how content kept being clipped '
	 . 'in a slightly different place each time');

	/*
	 * THE CONTROLS SIT ABOVE THE BURGER. --wr-burger keeps them from
	 * touching it, but the measurement ran once at parse time and
	 * never again, so when it was wrong the rail went under a
	 * z-index-99 menu button and the controls were simply missing.
	 */
	ok(strpos($code, ".wr-top{position:fixed;z-index:120;") !== false,
	   'the icon rail is below the burger, so a bad measurement hides it completely');
	/* The navbar's height still has to be re-measured -- it is a bar
	   on a desktop and nothing on a phone, and the deck starts below
	   it. The burger is no longer measured at all. */
	ok(strpos($code, "addEventListener('load', set);") !== false
	   && strpos($code, "new ResizeObserver(set).observe(nav)") !== false,
	   'the navbar is measured once at parse time and never re-measured');

	/*
	 * A SOURCE IS NOT NECESSARILY A GAME. 'backfill' is housekeeping and
	 * drew a row headed "Backfill" on a slide about games; DHCF_GAMES
	 * is the list of things a player can play.
	 */
	ok(strpos($src, 'if ($games && !isset($games[$src])) continue;') !== false,
	   'a housekeeping trait source is listed on the deck as though it were a game');

	/*
	 * ON A PHONE THE CONTROLS TAKE THE LEFT. The burger owns the top
	 * right under 700px and the measurement meant to keep them clear
	 * of it has been wrong twice, both times leaving the only way to
	 * mute, share or change the year invisible.
	 */
	/* UNDER the burger, not beside it: there is no width to measure
	   that way, and the measurement is what failed every time. */
	/* Left of the burger, on the same row, offset by the 50px
	   flexbox.css gives #burger-icon -- a constant from the stylesheet
	   that owns the button, not a measurement of an image that may not
	   have loaded. Below it, the rail hung into the content. */
	ok(preg_match('/\.wr-top\{position:fixed;z-index:120;\s*top:calc\(env\(safe-area-inset-top, 0px\) \+ 2px\);\s*right:calc\(env\(safe-area-inset-right, 0px\) \+ 58px\)/', $code) === 1,
	   'the controls are not beside the burger on a phone -- either measured again, or '
	 . 'pushed down into the slide content');
	/* And the rail is reparented to body, so no wrapper can clip it. */
	ok(strpos($code, "document.body.appendChild(r)") !== false
	   && strpos($code, 'id="wr-top"') !== false,
	   'the controls can still be clipped out of existence by an ancestor');

	/* And the deck is as tall as the window actually is. */
	/*
	 * THE CONTROLS ARE A SIBLING OF .wr, NOT A CHILD OF IT.
	 *
	 * .wr is overflow:clip and zero pixels tall -- the deck inside it
	 * is fixed and out of flow. Chrome lets a fixed descendant escape
	 * that clip; WebKit does not, so on every iPhone the rail was
	 * drawn into a zero-height clip rectangle and was not on the page,
	 * while desktop Chrome showed it perfectly. Three rounds of
	 * z-index and corner theories were tested against the browser
	 * without the bug.
	 */
	ok(strpos($code, 'class="wr-top"') < strpos($code, '<div class="wr">'),
	   'the icon rail is inside .wr, which is overflow:clip and zero pixels tall -- '
	 . 'WebKit clips fixed descendants out of that and the controls vanish on iOS');
	/* And the deck reaches the bottom edge, with the card paying the inset. */
	ok(preg_match('/html\.wr-on \.wr-deck\{[^}]*bottom:0;/s', $code) === 1
	   && strpos($code, "env(safe-area-inset-bottom, 0px))") !== false,
	   'the deck is inset from the bottom, which leaves a band of page background under '
	 . 'every slide where the gradient should run to the edge');

	/*
	 * IMAGES ARE NEVER CUT OFF -- they are drawn smaller.
	 *
	 * Every art grid was a wrapping flex row with a minimum tile width
	 * and a max-height that hid the remainder, so twelve bosses or
	 * twenty-eight ladder rungs had rows sliced in half and each fix
	 * was another guess at a smaller minimum. A .wr-fit grid takes its
	 * column count from the tile count, gives every row
	 * minmax(0,1fr) of a box with a definite height, and contains each
	 * picture in the cell it gets. Forty tiles are forty small
	 * pictures, not twelve big ones and a cliff.
	 */
	ok(strpos($code, 'grid-auto-rows:minmax(0,1fr)') !== false
	   && strpos($code, 'function wr_cols(') !== false,
	   'the art grids still clip what does not fit instead of drawing it smaller');
	ok(substr_count($code, 'wr-fit" style="<?php echo wr_grid(') >= 10,
	   'most art grids are still fixed-minimum flex rows that overflow their card');
	/* Both axes, because the row count is what bounds the art. */
	ok(strpos($code, 'function wr_grid(') !== false && strpos($code, "'--c:' . \$c . ';--r:'") !== false,
	   'a grid is told how many columns it has but not how many rows, so its pictures '
	 . 'have nothing to size themselves against');
	/* Bounded by its SHARE of the grid -- 100cqh over the row count --
	   rather than by a percentage of a row that is itself sized by the
	   picture. Auto rows plus a centred block is what closes the gap
	   that opened between two rows of shrink-wrapped tiles. */
	/*
	 * THE PICTURE CANNOT BE SQUEEZED OUT BY ITS OWN CAPTION. Every
	 * bit of text in a tile is flex:0 0 auto, so in a short row they
	 * take what they need and the picture -- the only flexible thing
	 * left -- goes to a speck. About twenty pixels, on the bosses.
	 */
	ok(strpos($code, '.wr-fit .pic,.wr-fit figure > img,.wr-fit > img{flex:1 1 auto;width:100%;'
	        . "\n  min-height:58px}") !== false,
	   'a picture has no floor, so a tile with three lines of caption squeezes it to '
	 . 'nothing');
	/* And a square on a full-width box demands a height the tile does
	   not have, so it draws over the line above it. */
	ok(strpos($code, '.wr-foe .their .shot{position:relative;width:100%;flex:1 1 auto;'
	        . 'min-height:58px;') !== false,
	   "a raid tile's realm art forces its own square and overlaps the record above it");
	/* And five columns of a 390px screen turns every game name into
	   one letter and an ellipsis. */
	ok(strpos($code, '.wr-games{flex:1 1 auto;min-width:0;min-height:0;display:grid;'
	        . "\n  grid-template-columns:repeat(2,minmax(0,1fr));") !== false,
	   'the games grid uses its square-ish column count on a phone, where it makes '
	 . 'every name an initial');

	/*
	 * NO CONTAINER QUERIES IN THE ART SIZING, and that is the point.
	 * Bounding a picture by its share of the grid reads 100cqh, and
	 * wherever container-type:size does not resolve a definite
	 * height that calc goes NEGATIVE: every image collapses to
	 * nothing and the deck lands on top of itself, which is how it
	 * shipped to a phone once.
	 *
	 * The row is a fraction of the card and the picture fills the
	 * row. Nothing measures anything.
	 */
	ok(strpos($code, '100cqh') === false && strpos($code, 'container-type:size') === false,
	   'the art is sized against a container query again, which collapses every picture '
	 . 'to zero wherever the container has no definite height');
	ok(strpos($code, '.wr-fit img{width:100%;height:100%;object-fit:contain') !== false,
	   'a picture does not fill its row, so the row is taller than the tile and two '
	 . 'rows sit either side of a chasm');
	ok(strpos($code, 'grid-auto-rows:minmax(0,1fr);align-content:stretch') !== false,
	   'grid rows are content-height, so a picture with no cap grows until the rows run '
	 . 'off the card');
	/* STRETCH across, not centre: several tiles hold a box that is
	   width:100% of its parent, and width:100% of a shrink-wrapped
	   parent resolves to zero -- measured at 0x0 on the Raids card. */
	ok(preg_match('/\.wr-fit > \*\{[^}]*justify-content:safe center;align-items:stretch/', $code) === 1,
	   'a tile shrink-wraps across, which collapses any width:100% box inside it to '
	 . 'nothing');
	/* It stretches to its row, and the picture stretches with it --
	   which is what stops a bordered tile being a tall box around a
	   small picture, without leaving a gap between rows. */
	ok(preg_match('/\.wr-fit > \*\{[^}]*align-self:stretch;height:auto/', $code) === 1,
	   'a tile shrink-wraps inside a 1fr row, which puts a chasm between two rows');
	/* A heading in one of these keeps its own height. */
	ok(strpos($code, '.wr-fit:has(> .wr-k){grid-template-rows:auto}') !== false,
	   'a heading inside an art grid takes a full tile-height row, so the label floats '
	 . 'a long way above the thing it labels');
	/*
	 * --wr-gut LIVES ON :root. The icon rail is reparented to <body>,
	 * and a variable it reads that is declared on .wr resolves to
	 * nothing there -- which makes the whole calc() for `right`
	 * invalid and drops the rail at its static position on the left.
	 */
	ok(strpos($code, ':root{--wr-gut:') !== false && strpos($code, '.wr{--wr-gut:') === false,
	   'the gutter measure is declared below the rails that read it, so one of them '
	 . 'loses it and falls back to the left of the page');
	/* Every art grid is one of them, including the ones added later. */
	foreach (array('wr-show wr-fit', 'wr-hand wr-fit', 'wr-bosses wr-fit',
	               'wr-lad wr-fit', 'wr-foes wr-fit', 'wr-axes wr-fit') as $g)
		ok(strpos($code, $g) !== false, "$g is still a fixed-tile row that cannot shrink");
	/* And the content fills the card, which is what the dead space was. */
	ok(strpos($code, '.wr-lay > :not(.wr-say){flex:1 1 auto;min-height:0;min-width:0;overflow:hidden}')
	   !== false,
	   'a grid takes only the height its tiles need, leaving the bottom of the card '
	 . 'empty -- which is the gutter this kept being reported as');
	/* And the row itself fills the card, so there is a remainder to take. */
	ok(strpos($code, '.wr-lay{display:flex;flex-direction:column;align-items:stretch;gap:14px;') !== false
	   && strpos($code, 'flex:1 1 auto;min-height:0}') !== false,
	   'the art column has no definite height, so 1fr rows have nothing to divide');

	/* And it is a read-only page behind the login. */
	ok(strpos($code, "header('Location: index.php')") !== false,
	   'a signed-out visitor reaches somebody else\'s year');
}

echo "\nthe nudge sends them once and never into a loop\n";
{
	require_once __DIR__ . '/wrapped-nudge.php';
	$nd = (string) file_get_contents(__DIR__ . '/wrapped-nudge.php');
	$sk = (string) file_get_contents(__DIR__ . '/skulliance.php');
	$wp = (string) file_get_contents(__DIR__ . '/wrapped.php');

	/*
	 * THE LOOP IS THE THING TO BE AFRAID OF. A player who cannot get
	 * past the redirect cannot use the platform at all, so the session
	 * flag is set BEFORE any work that could throw or return early.
	 */
	/*
	 * AND SPENT ONLY ON A REQUEST THAT COULD ACTUALLY FIRE. Setting it
	 * first looked safer and was the bug: the first request of a
	 * session is as likely to be an ajax poll or a page with a query
	 * string, and whichever it was burned the flag for the rest of
	 * that session. Live, that meant nobody was ever nudged.
	 */
	$body = substr($nd, (int)strpos($nd, 'function wrapped_nudge('));
	$setAt = strpos($body, '$_SESSION[$flag] = 1;');
	ok($setAt !== false, 'the nudge never marks itself done, so it fires on every page');
	foreach (array("'/ajax/'", 'wrapped_nudge_denied($script)', "QUERY_STRING") as $cheap)
		ok(strpos($body, $cheap) < $setAt,
		   "$cheap is checked AFTER the session flag is spent, so a request that was "
		 . 'never a candidate still burns the one nudge that session gets');
	/* Year-keyed, so a session holding the old flag is not stuck. */
	ok(strpos($nd, "\$flag = 'wr_nudged_' . \$year;") !== false,
	   'the flag is not keyed on the year, so a stale session keeps it forever and next '
	 . 'year reuses it');
	foreach (array('wrapped_has_seen(', 'COUNT(DISTINCT DATE(date_created))',
	               "header('Location: wrapped.php") as $later)
		ok(strpos($body, $later) > $setAt,
		   "$later runs before the once-per-session flag is set, so anything that "
		 . 'throws there puts the player in a redirect loop');

	/* Games hold live state; a 302 mid-run loses it. */
	foreach (array('monstrocity.php', 'cryptcrawlgame.php', 'dhcarena.php', 'obscura.php',
	               'gauntlets.php', 'skullracergame.php', 'wrapped.php', 'index.php') as $g)
		ok(wrapped_nudge_denied($g), "a nudge can interrupt $g");
	/* And ordinary pages are not on it, or the rollout reaches nobody. */
	foreach (array('dashboard.php', 'launchpad.php', 'leaderboards.php', 'profile.php',
	               'missions.php', 'realms.php') as $g)
		ok(!wrapped_nudge_denied($g), "$g cannot nudge, so the rollout misses it");

	/* An ajax caller expecting JSON must never get an HTML redirect. */
	ok(strpos($nd, "'/ajax/'") !== false
	   && strpos($nd, 'HTTP_X_REQUESTED_WITH') !== false
	   && strpos($nd, "HTTP_ACCEPT") !== false,
	   'the nudge can answer an ajax call with a 302, which breaks the caller silently');
	ok(strpos($nd, "REQUEST_METHOD'] ?? 'GET') !== 'GET'") !== false,
	   'a POST can be turned into a redirect, losing whatever was submitted');

	/*
	 * SEEN BY A PERSON, NOT BY A BROWSER. A cookie answers per browser,
	 * so on its own a player who reads this on a laptop is sent to it
	 * again on their phone. The table is the durable answer and it
	 * creates itself rather than waiting on a migration somebody has
	 * to remember.
	 */
	ok(strpos($nd, 'CREATE TABLE IF NOT EXISTS wrapped_seen') !== false
	   && strpos($nd, "SHOW TABLES LIKE 'wrapped_seen'") !== false,
	   'the durable store waits on a hand-run migration, so until it is run a second '
	 . 'device means a second interruption');
	/*
	 * ONE STORE. There was a per-browser cookie alongside the table
	 * and it did more harm than the case it covered: it disagreed
	 * with the table, it survived the table being truncated so the
	 * rollout could not be tested, and it was never clear which of
	 * the two had said no.
	 */
	ok(strpos($nd, 'wr_seen_') === false,
	   'a per-browser cookie is answering alongside the table, so the two can disagree '
	 . 'and a truncated table changes nothing');
	/*
	 * AND THE FLAG MUST NOT OUTLIVE THE REQUEST. SessionCookie is
	 * built from the whole of $_SESSION, so a flag left in it came
	 * back after logging out and suppressed the nudge forever -- which
	 * is exactly how this looked dead in testing.
	 */
	ok(strpos($sk, "strncmp((string)\$sc_k, 'wr_nudged_', 10) === 0") !== false,
	   'the once-per-session flag is written into SessionCookie, so it survives logging '
	 . 'out and suppresses the nudge permanently');
	/*
	 * READING SOMEBODY ELSE'S RECAP MUST NOT SPEND YOUR OWN.
	 *
	 * A player who follows a shared link from X before they have been
	 * sent to theirs is on another player's deck: $user_id is the
	 * OWNER of what is on screen and $viewer_id is the person
	 * reading it. If the mark were not gated on those matching, one
	 * click on a friend's post would cost them the one interruption
	 * the whole rollout gets -- and they would never be shown their
	 * own year at all.
	 *
	 * They are also not nudged off the link they just clicked:
	 * wrapped.php is on the deny list and any query string suppresses
	 * it, so the shared page is read and the nudge waits for their
	 * next ordinary navigation.
	 */
	ok(preg_match('~if \(\$wr_is_me && \$year === \(int\)date\(.Y.\).*?\{\s*'
	            . 'wrapped_mark_seen\(~s', $wp) === 1,
	   "reading another player's shared recap marks the READER as having seen theirs, "
	 . 'so one click on a friend post costs them their own');
	ok(strpos($wp, '$wr_is_me = ($user_id > 0 && $user_id === $viewer_id);') !== false,
	   'the owner of the deck and the person reading it are not told apart, so every '
	 . 'ownership check on the page is wrong');
	ok(wrapped_nudge_denied('wrapped.php'),
	   'a shared recap can nudge its reader away to their own, off the link they just '
	 . 'clicked');

	/* Seen is recorded when the page renders, not when we redirect. */
	ok(strpos($nd, 'wrapped_mark_seen($conn, $uid, $year);') === false,
	   'the nudge marks a player as seen before they have seen anything, so a redirect '
	 . 'that fails still costs them their recap');
	ok(strpos($wp, 'wrapped_mark_seen($conn, $user_id, $year);') !== false
	   && strpos($wp, "\$wr_is_me && \$year === (int)date('Y')") !== false,
	   'the recap does not record that it was read, or records it for somebody else '
	 . 'year');
	/* Every database call is suppressed: a missing table or a refused
	   CREATE must not print a warning into somebody's page. */
	ok(preg_match('/(?<!@)\$conn->query\(/', $nd) !== 1,
	   'a database call in the nudge is unguarded, so a missing table or a refused '
	 . "CREATE prints a warning into somebody's page");
	/*
	 * AND A BRAND NEW PLAYER IS NOT YANKED OUT OF ONBOARDING. Somebody
	 * who signed up this morning has a welcome credit, which is a
	 * transaction row -- "any activity at all" would have sent them
	 * straight to a recap of nothing.
	 */
	ok(strpos($nd, 'if ($days < WRAPPED_NUDGE_MIN_DAYS) return;') !== false
	   && strpos($nd, 'COUNT(DISTINCT DATE(date_created))') !== false,
	   'the nudge fires on any activity at all, so a player who joined this morning is '
	 . 'pulled out of onboarding into an empty recap');
	ok(WRAPPED_NUDGE_MIN_DAYS >= 5,
	   'the bar for interrupting somebody is low enough that a first session clears it');
	/*
	 * DECEMBER ONLY. It is an end-of-year ritual, and one that can
	 * happen in March is not a ritual -- it is an interruption about a
	 * year that is not over. The PAGE stays open all year; this is
	 * only about going and getting somebody.
	 */
	ok(strpos($nd, "if ((int)date('n') !== 12) return;") !== false,
	   'a player can be pulled out of what they are doing in March to look back on a '
	 . 'year that has seven months left in it');
	/*
	 * AND THE CURRENT YEAR IS HELD BACK UNTIL DECEMBER, at the source,
	 * because a year in progress is a spoiler for the ritual and it
	 * has to hold for every way in -- the menu, a typed ?year=, and a
	 * shared ?u= link somebody could otherwise publish a
	 * half-finished year with. Past years stay open for good.
	 */
	$lib = (string) file_get_contents(__DIR__ . '/lib/wrapped-lib.php');
	ok(preg_match("/function wrapped_years.*?date\('n'\) === 12/s", $lib) === 1,
	   'the current year is readable in March, which spoils the one occasion the page '
	 . 'exists for');
	ok(strpos($wp, 'if (!$years) {') !== false,
	   'a player whose only year is this one reads $years[0] off an empty array for '
	 . 'eleven months of the year');

	/* And the hook is in the one file every signed-in request passes. */
	ok(strpos($sk, "require_once __DIR__ . '/wrapped-nudge.php';") !== false
	   && strpos($sk, 'wrapped_nudge($conn);') !== false,
	   'nothing calls the nudge, so no player is ever sent to their recap');
	ok(strpos($sk, "empty(\$_SESSION['wr_nudged_' . date('Y')])") !== false,
	   'the hook loads the nudge on every request including ajax, rather than only when '
	 . 'it could possibly fire');

	/*
	 * THE OWNER CAN SEE WHETHER THE ROLLOUT IS WORKING. The table
	 * makes itself, which means the failure case -- a database user
	 * with no CREATE right -- is a silent fall back to per-browser
	 * cookies that looks fine until somebody is sent to their recap
	 * twice on two devices. On the page, because the owner is usually
	 * on a phone.
	 */
	ok(strpos($wp, "SHOW TABLES LIKE 'wrapped_seen'") !== false
	   && strpos($wp, 'Admin only &mdash; the rollout') !== false,
	   'nothing on the page says whether the rollout store exists, so the one failure '
	 . 'that matters is invisible');
	ok(strpos($wp, 'WRAPPED_NUDGE_MIN_DAYS') !== false
	   && strpos($wp, "require_once __DIR__ . '/wrapped-nudge.php';") !== false,
	   'the panel prints a threshold it does not read from the file that owns it, so '
	 . 'the two can drift');

	/*
	 * AND THE OWNER CAN WATCH IT HAPPEN. A rollout you cannot
	 * reproduce is one you are taking on trust, and this one had a
	 * bug that only showed up live. Re-arm clears the row, the cookie
	 * and the session flag, for the signed-in owner's own account --
	 * the id comes from the session, never the request.
	 */
	ok(strpos($nd, 'function wrapped_rearm(') !== false
	   && strpos($nd, 'DELETE FROM wrapped_seen') !== false,
	   'there is no way to put the nudge back, so the rollout can only be tested by '
	 . 'finding a player who has not seen it');
	ok(strpos($wp, "isset(\$_GET['rearm']) && \$user_id === \$viewer_id") !== false
	   && strpos($wp, "!empty(adminRights()['ok'])") !== false,
	   're-arm is not gated on it being the signed-in owner on their own recap');
	ok(preg_match('/wrapped_rearm\(\$conn, \$user_id,/', $wp) === 1,
	   're-arm takes a user id from somewhere other than the session');
	/*
	 * AND IT LEAVES. Clearing the row and then standing on the page
	 * that records it undoes the clear, and landing back on the deck
	 * by clicking a link proves nothing about the nudge.
	 */
	ok(preg_match('~wrapped_rearm\([^;]*;\s*header\(.Location: launchpad\.php.\);\s*exit;~', $wp) === 1,
	   're-arm leaves the owner on the recap, which re-records them as having seen it '
	 . 'and demonstrates nothing');
	ok(strpos($wp, "isset(\$_GET['rearm'])") < strpos($wp, 'wrapped_mark_seen($conn, $user_id, $year);'),
	   're-arm runs after the page has already marked them seen again');

	/*
	 * THE INSTALL PROMPT DOES NOT MEET A STRANGER. Its gate was
	 * isset($name), and every page that renders for a signed-out
	 * visitor sets $name = '' so the header has something to read --
	 * isset('') is true. So a shared recap opened in the X in-app
	 * browser invited somebody with no account to install the app,
	 * over the top of the thing they had clicked to see.
	 */
	$hd = (string) file_get_contents(__DIR__ . '/header.php');
	ok(strpos($hd, 'if (!empty($name) && empty($hide_pwa_prompt)):') !== false,
	   'the install prompt fires for signed-out visitors, because isset() on a page '
	 . 'that sets $name to an empty string is true');
	ok(strpos($wp, '$hide_pwa_prompt = true;') !== false,
	   'a modal can open over the first slide of the deck, including for a player the '
	 . 'nudge has just sent here');

	/* The recap says where to find it again. */
	ok(strpos($wp, 'Stats &rsaquo; Yearly Recap') !== false,
	   'a player sent here once is never told how to come back');
}

echo "\n" . ($fail ? "$fail wrapped check(s) FAILED\n" : "all wrapped checks passed\n");
exit($fail ? 1 : 0);
