<?php
/**
 * starter-traits-harness.php -- the first claim hands over a buildable Fighter.
 *
 * WHAT THIS GUARDS. A new member's first daily reward paid one trait, and
 * one trait assembles nothing: DHCF_REQUIRED is background, torso and head.
 * So the first claim now also gives those three. Asked for in those words:
 * "they only have one trait and they can't assemble anything".
 *
 * EVERY FAILURE HERE IS EXPENSIVE IN A DIFFERENT DIRECTION:
 *
 *   GRANTING TWICE hands free traits to somebody who already has a
 *   collection, on every claim, forever. The guard is the trait ledger
 *   rather than a flag, and a ledger that cannot be READ must never read
 *   as "yes, brand new".
 *
 *   GRANTING LATE is the same bug wearing a hat: the test for "brand new"
 *   is an empty dhc_trait_drops, and the claim awards its own streak trait
 *   in the same breath. Read afterwards, nobody is ever new and the
 *   feature silently does nothing.
 *
 *   GRANTING SHORT leaves somebody with two of the three pieces they need,
 *   which is the exact dead end this exists to remove.
 *
 * Driven against a fake ledger, because every one of those is a question
 * about what gets WRITTEN under a particular state of the table.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

/* The real config, for DHCF_REQUIRED and the rarity table. */
require_once __DIR__ . '/dhcfighters-config.php';
/* AND THE REAL LIBRARY, for dhcf_draw() and dhcf_commit_drop(). It used to
   arrive sideways through lib/return-gift.php, which starter-traits.php no
   longer needs -- the clash rule it provided covers only headgear,
   companion and weapon, and none of those is a required piece. */
require_once __DIR__ . '/dhcfighters-lib.php';

echo "-- the pack is exactly what a Fighter requires --\n";
ok(defined('DHCF_REQUIRED'), 'DHCF_REQUIRED is gone, so nothing defines what a Fighter needs');
require_once __DIR__ . '/lib/starter-traits.php';
ok(starter_slots() === array_values(DHCF_REQUIRED),
   'the starter pack no longer covers exactly the required slots (' . implode(',', starter_slots())
 . ' vs ' . implode(',', DHCF_REQUIRED) . ') -- a pack missing one of them assembles nothing, '
 . 'and one carrying extras is the welcome-back package by another name');
/*
 * ORDINARY ODDS. The first version drew commons only, which was meaner
 * than it needed to be: these roll on the same spread every other drop
 * pays, so a first claim can be a legendary.
 */
ok(starter_table() === DHCF_TIERS['run'],
   "the starter pack no longer rolls on the platform's own spread, so its rarity is a "
 . 'second definition that has to be kept in step with the real one');
ok(count(starter_table()) >= 4,
   'the spread collapsed to ' . count(starter_table()) . ' tiers');

echo "\n-- the draw, over four hundred runs --\n";
/*
 * STATISTICAL, because the draw is random by design. One run proves
 * nothing; four hundred proves the pack is not pinned to one tier and
 * never wanders out of the category it was asked for.
 */
$seen_tier = array(); $seen_cat = array(); $bad_cat = 0;
for ($n = 0; $n < 400; $n++) {
	foreach (starter_slots() as $cat) {
		$d = dhcf_draw($cat, starter_table());
		if (!$d) { $bad_cat++; continue; }
		list($dcat, $slug, $info) = $d;
		if ($dcat !== $cat) $bad_cat++;
		$seen_cat[$dcat] = true;
		$seen_tier[$info[0]] = true;
	}
}
ok($bad_cat === 0,
   $bad_cat . ' draws came back for a category nobody asked for, which would hand somebody '
 . 'two heads and no torso');
ok(count($seen_tier) >= 2,
   'every draw in 400 came back ' . implode(',', array_keys($seen_tier))
 . ' -- the pack is pinned to one tier rather than rolling the spread');
foreach (array_keys($seen_tier) as $t) {
	ok(isset(DHCF_TIERS['run'][$t]), "the draw produced tier '$t', which is not on the table");
}
$cats = array_keys($seen_cat); sort($cats);
$want_cats = array_values(DHCF_REQUIRED); sort($want_cats);
ok($cats === $want_cats,
   'the draw covered ' . implode(',', $cats) . ' rather than ' . implode(',', $want_cats));
/* SUSPENDED TRAITS LEAVE THE DRAW. This is the thing the hand-rolled
   version did not do, and the reason to use dhcf_draw() at all. */
if (defined('DHCF_SUSPENDED') && DHCF_SUSPENDED) {
	$hit = 0;
	for ($n = 0; $n < 300; $n++) {
		foreach (starter_slots() as $cat) {
			$d = dhcf_draw($cat, starter_table());
			if ($d && in_array($d[1], DHCF_SUSPENDED, true)) $hit++;
		}
	}
	ok($hit === 0, "a suspended trait was drawn $hit times into a starter pack");
}

echo "\n-- who gets one, driven against the ledger --\n";
/*
 * EXTENDS mysqli_result, because starter_granted() and starter_is_new()
 * both guard with `instanceof mysqli_result` -- correctly, since a failed
 * query returns false with mysqli_report off. A plain stub fails that
 * guard, every read answers null, and the whole section passes for the
 * wrong reason. num_rows is deliberately NOT declared: it is a real
 * property on the parent and reading it on an instance whose constructor
 * never ran throws.
 */
class StRes extends mysqli_result {
	private $r; private $i = 0;
	public function __construct($r) { $this->r = $r; }
	public function fetch_assoc(): array|false|null { return $this->r[$this->i++] ?? null; }
}
/* $rows: every dhc_trait_drops row this member has. $readable: false makes
   the table unreadable, which must never read as "brand new". */
class StConn {
	public $rows = array(); public $readable = true; public $committed = array();
	/* mysqli exposes ->error, and dhcfighters-lib.php logs it when an INSERT
	   fails. A stub without it emits a warning from inside the code under
	   test, which is noise that hides the result. */
	public $error = 'stub: INSERT refused';
	public function query($q) {
		$one = preg_replace('~\s+~', ' ', trim($q));
		/* The write, recorded as it is actually issued. */
		if (strpos($one, 'INSERT INTO dhc_trait_drops') === 0) {
			preg_match_all("~'([^']*)'~", $one, $m);
			$cat = $m[1][0] ?? ''; $slug = $m[1][1] ?? '';
			/* The INSERT that fails, which must not be recorded as a grant. */
			if ($GLOBALS['st_fail_on'] !== '' && $GLOBALS['st_fail_on'] === $cat) return false;
			$GLOBALS['st_commits'][] = array('cat' => $cat, 'slug' => $slug, 'sql' => $one);
			return true;
		}
		if (!$this->readable) return false;
		if (strpos($one, 'SELECT id FROM dhc_trait_drops') === 0)
			return new StRes($this->rows ? array(array('id' => 1)) : array());
		if (strpos($one, 'SELECT category FROM dhc_trait_drops') === 0) {
			$out = array();
			foreach ($this->rows as $r) if ($r['source'] === 'starter') $out[] = array('category' => $r['category']);
			return new StRes($out);
		}
		return new StRes(array());
	}
	public function real_escape_string($s) { return addslashes((string)$s); }
}
/*
 * THE REAL dhcf_commit_drop() RUNS. An earlier version of this file
 * defined a stub behind function_exists() -- which never fired, because
 * lib/return-gift.php pulls dhcfighters-lib.php in, so the real one was
 * already there and the stub recorded nothing while every assertion read
 * an empty list. Recording the INSERT instead drives the path that
 * actually ships.
 */
$GLOBALS['st_fail_on'] = '';
if (!function_exists('dhcf_trait_info')) {
	function dhcf_trait_info($cat, $slug) { return array('tier' => 'common'); }
}

function st_run($rows, $readable = true, $failOn = '') {
	$GLOBALS['st_commits'] = array();
	$GLOBALS['st_fail_on'] = $failOn;
	$c = new StConn(); $c->rows = $rows; $c->readable = $readable;
	$got = starter_grant($c, 42);
	return array($got, $GLOBALS['st_commits']);
}

list($got, $wrote) = st_run(array());
ok(count($got) === 3 && count($wrote) === 3,
   'a member with an empty ledger got ' . count($got) . ' pieces, not 3');
$cats = array_map(function ($w) { return $w['cat']; }, $wrote);
sort($cats);
$want = array_values(DHCF_REQUIRED); sort($want);
ok($cats === $want, 'the pack wrote ' . implode(',', $cats) . ' rather than ' . implode(',', $want));
ok($wrote && strpos($wrote[0]['sql'], "'starter'") !== false,
   'the rows are not stamped with their own source, so nothing can tell a starter trait from '
 . 'a drop and the grant cannot be made idempotent');
/* The announcement is suppressed at the CALL, which is source, not SQL. */
$lib = harness_strip_comments((string)@file_get_contents(__DIR__ . '/lib/starter-traits.php'));
ok(preg_match("~STARTER_SOURCE,\s*'first daily reward',\s*false\)~", $lib) === 1,
   'each starter trait posts to Discord -- three in a row for somebody nobody has met yet');

/* ALREADY HAS TRAITS: not new, nothing owed. This is the one that would
   otherwise pay every existing member on their next claim. */
list($got, $wrote) = st_run(array(array('source' => 'dailystreak', 'category' => 'head')));
ok($got === array() && $wrote === array(),
   'a member who already owns a trait was given a starter pack -- every existing member on '
 . 'the platform would get three free traits on their next claim');

/* HALF-GRANTED: finish it, do not start again. */
list($got, $wrote) = st_run(array(array('source' => 'starter', 'category' => 'background')));
ok(count($wrote) === 2,
   'a half-finished pack wrote ' . count($wrote) . ' rather than the 2 still owed');
$cats = array_map(function ($w) { return $w['cat']; }, $wrote);
ok(!in_array('background', $cats, true),
   'the piece they already had was handed over a second time');

/* UNREADABLE LEDGER: refuse. */
list($got, $wrote) = st_run(array(), false);
ok($got === array() && $wrote === array(),
   'a ledger that cannot be read was treated as "brand new", which pays everybody on every '
 . 'claim for as long as the database is unhappy');

/* A COMMIT THAT FAILS IS NOT A GRANT. */
list($got, $wrote) = st_run(array(), true, 'torso');
ok(count($got) === 2 && count($wrote) === 2,
   'a failed INSERT was still counted as given, so the member is short a piece and nothing '
 . 'says so');

echo "\n-- and it runs before the claim's own award --\n";
$db = harness_strip_comments((string)@file_get_contents(__DIR__ . '/db.php'));
$i_starter = strpos($db, 'starter_grant(');
$i_streak  = strpos($db, "dhcf_award(\n\t\t\t\t\$conn, \$_SESSION['userData']['user_id'], 'wildcard', 'dailystreak'");
if ($i_streak === false) $i_streak = strpos($db, "'wildcard', 'dailystreak'");
ok($i_starter !== false, 'the daily claim never grants a starter pack');
ok($i_streak !== false, "the daily claim's own streak award could not be found");
ok($i_starter !== false && $i_streak !== false && $i_starter < $i_streak,
   'the starter pack is granted AFTER the claim awards its streak trait -- the test for '
 . '"brand new" is an empty ledger, which that award fills, so nobody would ever qualify');

echo "\n-- the member is told, and told where to go --\n";
$mcm = (string)@file_get_contents(__DIR__ . '/missions-claim-modal.php');
ok(strpos($mcm, 'obj.dhc_starter') !== false,
   'the claim modal ignores the starter pack, so three traits arrive with nothing said');
ok(strpos($mcm, "href: 'dhcfighters.php'") !== false,
   'nothing points at the assembler, which leaves a new member holding the pieces and '
 . 'hunting through a menu for where to use them');
ok(strpos($mcm, 'id=\'mcm-cta\'') !== false || strpos($mcm, "cta.id = 'mcm-cta'") !== false,
   'reveal() is passed a cta it does not render');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
