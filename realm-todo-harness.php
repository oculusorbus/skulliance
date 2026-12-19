<?php
/**
 * realm-todo-harness.php -- every location tile says what it is waiting for.
 *
 * THE WORRY: "people that are setting up realms ... may be levelling up
 * locations, but I'm not sure that they're actually opening the modals and
 * doing the tasks within the locations." The data agreed -- three active
 * owners with 28, 34 and 48 location levels and no raids between them.
 *
 * Levelling is the only thing a tile has ever shown. Everything else is
 * behind a modal, and a modal nobody opens is a feature nobody has.
 *
 * WHAT MATTERS HERE, because all of it fails quietly:
 *
 *   1. A location is badged for what IT can actually hand over. The armoury
 *      claims weapons and armour, the factory consumables, the mine carbon.
 *      Badging one for another's pile sends somebody to a modal with
 *      nothing in it.
 *   2. Nothing outstanding means NO badge, not a zero. A tile reading "0 to
 *      claim" is noise on every location every day.
 *   3. A query that fails badges nothing. A location wrongly marked as
 *      needing attention is worse than one that quietly does not nag.
 *   4. The counts reach the tile. A library nothing renders changes nothing.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/lib/realm-todo-lib.php';

echo "-- 1. picking a badge off the list --\n";
$todo = array('armory' => array('n' => 3, 'what' => 'to claim'),
              'crypt'  => array('n' => 1, 'what' => 'to revive'));
ok(rt_for($todo, 'Armory') === $todo['armory'],
   'the tile name is matched case-sensitively, and the panel renders it capitalised');
ok(rt_for($todo, '  crypt ') === $todo['crypt'], 'whitespace around a name defeats the match');
ok(rt_for($todo, 'Mine') === null, 'a location with nothing outstanding gets a badge anyway');
ok(rt_for(array(), 'Armory') === null, 'an empty to-do list still produces badges');

echo "\n-- 2. guarded against a database that is not there --\n";
ok(realm_todo(null, 5) === array(), 'a missing connection fatals instead of badging nothing');
ok(realm_todo(null, 0) === array(), 'realm 0 is queried');
ok(rt_unclaimed(null, 5, array('weapon')) === 0, 'rt_unclaimed() does not guard its connection');
ok(rt_unclaimed(null, 5, array()) === 0,
   'an EMPTY type list is not guarded -- the IN () it would build is a syntax error, and '
 . 'on this platform a failed query returns false rather than throwing');
ok(rt_resurrectable(null, 5) === 0, 'rt_resurrectable() does not guard its connection');

echo "\n-- 2b. driven against a stub connection --\n";
/*
 * Source checks cannot see what a count DOES. A stub that records the SQL
 * and answers a fixed number lets the real functions run: it subclasses
 * mysqli so the `instanceof` guards behave as they do in production, and
 * declares no num_rows -- that is a real parent property and touching it on
 * an unconstructed instance throws.
 */
class RT_Res extends mysqli_result {
	private $rows; private $i = 0;
	public function __construct($rows) { $this->rows = $rows; }
	public function fetch_assoc(): ?array {
		return $this->i < count($this->rows) ? $this->rows[$this->i++] : null;
	}
}
class RT_Conn extends mysqli {
	public $sql = array(); public $n = 0;
	public function __construct($n) { $this->n = $n; }
	public function query($q, $mode = MYSQLI_STORE_RESULT): mysqli_result|bool {
		$this->sql[] = $q;
		return new RT_Res(array(array('n' => $this->n)));
	}
	public function real_escape_string($s): string { return $s; }
}
/* The crypt wait, which the harness must supply because db.php cannot be
   loaded without a database. 48 is arbitrary and that is the point: it has
   to appear in the SQL. */
if (!function_exists('getCryptResurrectionHours')) {
	function getCryptResurrectionHours($conn, $realm_id) { return 48; }
}

$zero = new RT_Conn(0);
ok(realm_todo($zero, 7) === array(),
   'NOTHING OUTSTANDING STILL BADGES. A tile reading "0 to claim" is noise on every '
 . 'location every day, which teaches people to ignore the badge that matters');

$three = new RT_Conn(3);
$t3 = realm_todo($three, 7);
ok(count($t3) === 4 && $t3['armory']['n'] === 3,
   'the badges do not carry the count the query returned');
ok($t3['crypt']['what'] === 'to revive' && $t3['mine']['what'] === 'to claim',
   'the badge wording does not match what the location actually offers');

$crypt = new RT_Conn(2);
rt_resurrectable($crypt, 7);
ok(strpos(implode(' ', $crypt->sql), 'INTERVAL 48 HOUR') !== false,
   'THE CRYPT COUNT IGNORES THE RESURRECTION WAIT. It would offer soldiers that '
 . 'resurrectSoldiers() then refuses to raise, so the badge never clears');

$none = new RT_Conn(5);
ok(rt_unclaimed($none, 7, array()) === 0 && $none->sql === array(),
   'AN EMPTY TYPE LIST STILL QUERIES. The IN () it builds is a syntax error, and on this '
 . 'platform a failed query returns false rather than throwing -- so it would badge '
 . 'nothing and say nothing about why');

echo "\n-- 3. each location is badged for its own pile --\n";
$src = file_get_contents(__DIR__ . '/lib/realm-todo-lib.php');
/* The types each modal actually claims, read from the endpoints rather than
   from memory -- if one of those changes, this check is what notices. */
$pairs = array(
	'armory'  => array('ajax/get-armory.php',  "array('weapon', 'armor')"),
	'factory' => array('ajax/get-factory.php', "array('consumable')"),
	'mine'    => array('ajax/get-mine.php',    "array('carbon')"),
);
foreach ($pairs as $loc => $p) {
	$endpoint = (string) @file_get_contents(__DIR__ . '/' . $p[0]);
	ok(strpos($endpoint, $p[1]) !== false,
	   $p[0] . ' no longer claims ' . $p[1] . ' -- the badge and the modal have drifted, '
	 . 'and the badge is the one people will press');
	ok(preg_match('~\$add\(\x27' . $loc . '\x27,[^;]*' . preg_quote($p[1], '~') . '~s', $src),
	   "the $loc badge counts something other than what its own modal hands over");
}
ok(strpos($src, 'getCryptResurrectionHours') !== false,
   'the crypt badge does not use the same wait the resurrection itself uses, so it can '
 . 'offer soldiers that resurrectSoldiers() then refuses to raise');
ok(strpos($src, 'dead IS NOT NULL') !== false && strpos($src, 'active = 1') !== false,
   'the crypt count does not match resurrectSoldiers()\'s own condition');

echo "\n-- 4. it reaches the tile --\n";
$lib   = file_get_contents(__DIR__ . '/realms-lib.php');
$panel = file_get_contents(__DIR__ . '/realms-locations.php');
ok(strpos($lib, 'realm_todo($conn, $realm_id)') !== false,
   'the panel data never asks for the to-do counts');
ok(strpos($lib, "rt_for(\$todo, \$location['name'])") !== false,
   'the counts are not attached per location row');
ok(strpos($panel, "\$r['todo']") !== false, 'the tile never reads the badge');
ok(preg_match('~rl-loc-todo~', $panel), 'the badge has no markup');
ok(preg_match('~if \(!empty\(\$r\[\x27todo\x27\]\)\)~', $panel),
   'the badge renders unconditionally, so every location shows one whether or not there '
 . 'is anything to do');
ok(preg_match('~<b><\?php echo \(int\)\$r\[\x27todo\x27\]\[\x27n\x27\]~', $panel),
   'the badge does not show the COUNT -- a dot is a decoration, a number is a reason to '
 . 'open the modal');

echo "\n-- 4b. the badge clears without a reload --\n";
/*
 * The badge is rendered server-side with the panel, so claiming cleared the
 * modal and left the badge sitting there. Reported as "after claiming the
 * indicators on locations don't go away without a refresh."
 */
$page = file_get_contents(__DIR__ . '/realms.php');
ok(strpos($page, 'function rlTodoClear(') !== false,
   'nothing clears the badge in the page, so it survives every claim until a reload');
ok(strpos($page, "getElementById('loc-row-' + loc_id)") !== false,
   'the clear does not find the tile by the id the tile is actually rendered with');
/* AND IT REMOVES. Finding the badge and doing nothing with it passes every
   other check here -- mutation found exactly that. Lifted and run rather
   than matched, so "removes the badge" is a behaviour and not a spelling. */
if (preg_match('~function rlTodoClear\(loc_id\) \{.*?\n\t\}~s', $page, $fm)) {
	$body = $fm[0];
	$js = "var removed = 0;
"
	    . "var badge = { parentNode: null };
"
	    . "badge.parentNode = { removeChild: function (n) { removed++; } };
"
	    . "var row = { querySelector: function () { return badge; } };
"
	    . "var document = { getElementById: function () { return row; } };
"
	    . $body . "
rlTodoClear(9);
"
	    . "if (removed !== 1) { console.log('FAILED removed=' + removed); } else { console.log('OK'); }
";
	$f = tempnam(sys_get_temp_dir(), 'rt') . '.js';
	file_put_contents($f, $js);
	$out = (string) shell_exec('node ' . escapeshellarg($f) . ' 2>&1');
	@unlink($f);
	ok(strpos($out, 'OK') !== false,
	   'rlTodoClear() FINDS the badge and does not remove it -- node said: ' . trim($out));
} else {
	ok(false, 'rlTodoClear() could not be extracted to run');
}
ok(substr_count($page, 'rlTodoClear(') >= 3,
   'only ' . substr_count($page, 'rlTodoClear(') . ' references -- the definition plus '
 . 'BOTH claim paths are needed: claimRealmLogs() for the piles and the resurrection for '
 . 'the Crypt, which is that location\'s version of claiming');
ok(preg_match('~rlTodoClear\(loc\);\s*\n\s*if \(loc\) openLocationModal\(loc\);~', $page),
   'the badge is cleared AFTER the modal reopens, so a failed refresh leaves the tile '
 . 'wrong with nothing to correct it');
ok(preg_match('~rlTodoClear\(window\._currentLocModal\)[^\n]*resurrected~', $page),
   'resurrecting does not clear the Crypt badge');

echo "\n-- 5. it looks like the panel it is in --\n";
$css = file_get_contents(__DIR__ . '/realms.php');
ok(preg_match('~\.rl-loc-todo \{[^}]*\}~s', $css, $m) === 1, 'the badge has no style');
ok(strpos($m[0], 'border-radius') === false,
   'THE BADGE HAS ROUNDED CORNERS. The locations panel has none anywhere and '
 . 'realms-panel-harness.php enforces it -- this was caught by that rule, not by eye');
ok(strpos($m[0], '#e6a449') !== false,
   'the badge is not the ochre the platform uses for an invitation -- teal on this page '
 . 'means something you have, and red would read as something broken');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
