<?php
/**
 * gauntlets-profile-harness.php -- Gauntlets deals characters, not posters.
 *
 * REPORTED: "There's too many non character NFTs showing up in gauntlets and
 * it doesn't make sense. I'd like only profile flagged collections to be used
 * from here on out."
 *
 * Every staked collection was eligible, so a poster, a pass or a 1-of-1 art
 * card could be dealt into a hand and could be the opponent you were swinging
 * at. collections.profile is the flag; this is what makes sure it is actually
 * honoured in all four places and, more importantly, that turning it on
 * cannot take the game off the air.
 *
 * THE TWO FAILURE MODES THIS GUARDS ARE BOTH SILENT OUTAGES:
 *
 *   1. FILTERING ON A COLUMN THAT IS NOT THERE. mysqli_report is off, so a
 *      query naming a missing column returns false, not an exception -- an
 *      empty hand and a run that will not start, with nothing anywhere
 *      saying why. The column is added by hand against the live database.
 *
 *   2. FILTERING WHEN NOTHING IS FLAGGED YET. Between the ALTER and the
 *      first ticked box every collection is profile = 0, and applying the
 *      filter then empties every hand on the platform.
 *
 * Both are driven here against a fake connection rather than grepped,
 * because each is a question about what the code DOES when the schema is in
 * a particular state, which no source search can answer.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

/* The two functions, lifted out of db.php -- it connects on load. */
function gpl($src, $sig) {
	$at = strpos($src, $sig);
	if ($at === false) return '';
	$i = strpos($src, '{', $at); $d = 0;
	for ($n = strlen($src); $i < $n; $i++) {
		if ($src[$i] === '{') $d++;
		elseif ($src[$i] === '}' && --$d === 0) return substr($src, $at, $i - $at + 1);
	}
	return '';
}
$db = file_get_contents(__DIR__ . '/db.php');
eval(gpl($db, 'function gauntletProfileReady('));
eval(gpl($db, 'function gauntletProfileWhere('));
ok(function_exists('gauntletProfileReady') && function_exists('gauntletProfileWhere'),
   'the profile helpers could not be lifted out of db.php');

/*
 * A PLAIN STUB, not a mysqli_result subclass. gauntletProfileReady() reads
 * ->num_rows, and num_rows is a REAL declared property on mysqli_result:
 * reading it on an instance whose parent constructor never ran throws
 * "object is already closed". The subclass trick is right where the code
 * under test checks `instanceof mysqli_result` (adm_chains does); this one
 * checks only truthiness, so a stub is both sufficient and honest.
 */
class GpRes {
	private $r; private $i = 0; public $num_rows;
	public function __construct($r) { $this->r = $r; $this->num_rows = count($r); }
	public function fetch_assoc() { return $this->r[$this->i++] ?? null; }
}
/* $col: does collections.profile exist. $flagged: how many rows carry it. */
class GpConn {
	public $col = true; public $flagged = 3; public $asked = array();
	public function query($q) {
		$one = preg_replace('~\s+~', ' ', trim($q));
		$this->asked[] = $one;
		if (strpos($one, 'SHOW COLUMNS') === 0)
			return $this->col ? new GpRes(array(array('Field' => 'profile'))) : new GpRes(array());
		if (strpos($one, 'SELECT COUNT(*) AS n FROM collections WHERE profile = 1') === 0) {
			/* A real database answers this query only when the column is
			   there; without it, mysqli returns false. */
			if (!$this->col) return false;
			return new GpRes(array(array('n' => $this->flagged)));
		}
		return new GpRes(array());
	}
	public function real_escape_string($s) { return addslashes((string)$s); }
}
/*
 * EACH CASE IN ITS OWN PROCESS, and that is not fussiness.
 *
 * gauntletProfileReady() caches its answer in a static, so three cases in
 * one run would all be answered by the first. The first version of this
 * file worked around that by RE-IMPLEMENTING the pair here -- and four
 * mutations to db.php passed, because the assertions were testing the
 * harness's own copy. Both functions are now run exactly as they ship.
 */
function gp_where($col, $flagged, $alias = 'c') {
	$script = <<<'PHPX'
<?php
$col = (int)$argv[1]; $flagged = (int)$argv[2]; $alias = $argv[3];
class GpRes {
	private $r; private $i = 0; public $num_rows;
	public function __construct($r) { $this->r = $r; $this->num_rows = count($r); }
	public function fetch_assoc() { return $this->r[$this->i++] ?? null; }
}
class GpConn {
	public $col; public $flagged;
	public function query($q) {
		$one = preg_replace('~\s+~', ' ', trim($q));
		if (strpos($one, 'SHOW COLUMNS') === 0)
			return $this->col ? new GpRes(array(array('Field' => 'profile'))) : new GpRes(array());
		if (strpos($one, 'SELECT COUNT(*) AS n FROM collections WHERE profile = 1') === 0)
			return $this->col ? new GpRes(array(array('n' => $this->flagged))) : false;
		return new GpRes(array());
	}
	public function real_escape_string($s) { return addslashes((string)$s); }
}
function lift($src, $sig) {
	$at = strpos($src, $sig); if ($at === false) return '';
	$i = strpos($src, '{', $at); $d = 0;
	for ($n = strlen($src); $i < $n; $i++) {
		if ($src[$i] === '{') $d++;
		elseif ($src[$i] === '}' && --$d === 0) return substr($src, $at, $i - $at + 1);
	}
	return '';
}
$db = file_get_contents(__DIR__ . '/db.php');
eval(lift($db, 'function gauntletProfileReady('));
eval(lift($db, 'function gauntletProfileWhere('));
$c = new GpConn(); $c->col = (bool)$col; $c->flagged = $flagged;
echo gauntletProfileWhere($c, $alias);
PHPX;
	$f = __DIR__ . '/.gp-probe.php';
	file_put_contents($f, $script);
	$out = shell_exec('php ' . escapeshellarg($f) . ' ' . (int)$col . ' ' . (int)$flagged
	                . ' ' . escapeshellarg($alias) . ' 2>/dev/null');
	@unlink($f);
	return (string)$out;
}

echo "-- the filter only exists when it can safely be applied --\n";
ok(gp_where(1, 3) === ' AND c.profile = 1',
   'with the column present and 3 collections flagged, the filter is not applied -- the '
 . 'whole feature does nothing');
ok(gp_where(0, 0) === '',
   'the filter is applied on a database with no profile column: mysqli_report is off, so '
 . 'that query returns FALSE and every hand comes out empty with nothing saying why');
ok(gp_where(1, 0) === '',
   'the filter is applied before anything has been flagged, which takes Gauntlets off the '
 . 'air for every player between running the ALTER and ticking the first box');

echo "\n-- the alias cannot be turned into SQL --\n";
ok(gp_where(1, 3, 'c; DROP TABLE nfts --') === ' AND cDROPTABLEnfts.profile = 1',
   'the collections alias reaches the query unscrubbed');

echo "\n-- all four queries honour it --\n";
$src = harness_strip_comments($db);
/*
 * NAMED ONE BY ONE. The hand is dealt by two queries and the opponent is
 * picked by two more, and a filter applied to some of them is worse than
 * none: the planner would count a collection the picker then refuses, and
 * the hand would come back short with no explanation.
 */
$hand = gpl($src, 'function gauntletPickHandNFTs(');
ok(substr_count($hand, '$prof') >= 3,
   'the hand applies the profile filter in ' . (substr_count($hand, '$prof') - 1)
 . ' of its 2 queries -- the count and the pick must agree or the hand comes back short');
ok(preg_match('~GROUP BY n\.collection_id~', $hand)
   && preg_match('~WHERE n\.user_id = \$uid \$exclude \$prof~', $hand),
   "the collection COUNT is unfiltered, so the planner budgets slots for collections the "
 . 'picker will refuse to fill');
ok(preg_match('~AND n\.collection_id = \$cid \$exclude \$prof~', $hand),
   'the per-collection pick is unfiltered, so a non-profile collection still reaches the hand');

/* BY ITS REAL NAME, and no fallback: the first version read
   gauntletPickOpponent(), which does not exist, and fell back to the whole
   of db.php -- so both assertions below counted every $prof on the file and
   passed no matter what the opponent queries did. */
$opp = gpl($src, 'function gauntletSelectOpponent(');
ok($opp !== '', 'gauntletSelectOpponent() could not be found in db.php, so the two checks '
              . 'below are not reading the opponent picker at all');
ok(substr_count($opp, 'gauntletProfileWhere') >= 1,
   'the opponent is chosen without the filter, so the player swings at somebody\'s poster '
 . '-- the same complaint from the other side of the board');
ok(preg_match('~AND u\.visibility = 2 \$proj_exclude \$prof~', $opp),
   'the FIRST opponent query -- the one that tries for an unused project -- is unfiltered, '
 . 'so most encounters still draw from everything');
ok(preg_match('~AND u\.visibility = 2 \$prof\s*\n\s*ORDER BY RAND\(\) LIMIT 1~', $opp),
   'the FALLBACK opponent query is unfiltered. It is reached whenever every project is '
 . 'already used in the run, which is most of the third encounter -- the rules do not '
 . 'relax because the first try found nobody');

echo "\n-- the admin page cannot lock itself out --\n";
$ac = harness_strip_comments(file_get_contents(__DIR__ . '/admin-collections.php'));
ok(strpos($ac, "SHOW COLUMNS FROM `collections` LIKE 'profile'") !== false,
   'the page does not check the column exists, so on an un-migrated database the flag '
 . 'silently does nothing');
ok(preg_match('~ALTER TABLE collections ADD COLUMN profile~', $ac),
   'and it does not print the migration, so the fix lives in somebody\'s memory');
ok(strpos($ac, "name=\"pick[]\"") !== false, 'there is no way to select collections in batch');
ok(preg_match('~name="batch_profile" value="on"~', $ac)
   && preg_match('~name="batch_profile" value="off"~', $ac),
   'the flag can be set but not cleared, or the other way round');
ok(strpos($ac, 'WHERE id IN (') !== false,
   'the batch write is not scoped to the posted ids');
/* IN THE BATCH BRANCH, not merely somewhere in the file -- the single-row
   save has its own, and grepping the whole page passed with the batch one
   deleted. */
$bstart = strpos($ac, "isset(\$_POST['batch_profile'])");
/* CUT AT THE NEXT BRANCH. A fixed-length slice ran on into the
   single-collection save, which has an adminIsSuper() of its own, so
   deleting the batch one changed nothing here. */
$bend  = strpos($ac, "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && !isset(", $bstart);
$batch = substr($ac, $bstart, ($bend !== false ? $bend - $bstart : 900));
ok(strpos($batch, 'adminIsSuper()') !== false,
   'the batch write is not behind the super check, so any admin-level session can rewrite '
 . 'every collection flag');
/* The one fact that decides whether the game is restricted right now. */
ok(stripos($ac, 'No collection is flagged as profile yet') !== false,
   'the page does not say which state the platform is in, so "nothing flagged" and '
 . '"Gauntlets is restricted" look identical');

$al = harness_strip_comments(file_get_contents(__DIR__ . '/admin-lib.php'));
ok(preg_match('~\$has \? ", profile" : ""~', $al),
   'adm_collections() names profile unconditionally -- before the ALTER that SELECT '
 . 'returns false and the page reports "No collections yet" for a full project');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
