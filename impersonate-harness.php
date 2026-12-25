<?php
/**
 * impersonate-harness.php -- CLI only. A fake mysqli, no session, no network.
 *
 * THIS IS THE ONE FUNCTION ON THE PLATFORM THAT HANDS OUT ANOTHER
 * PERSON'S SESSION, so what it must not do matters more than what it
 * does. Four things, in order of what they would cost:
 *
 *   1. LEAVE THE ADMIN AS SOMEBODY ELSE. Stop has to restore every
 *      identity field it swapped. One left behind is an owner account
 *      carrying a stranger's Discord id into role writes and Discord
 *      posts.
 *   2. STAMP THE OTHER PERSON INTO THE ADMIN'S BROWSER. skulliance.php
 *      writes a six-month SessionCookie from whatever userData is in the
 *      session. Written during an impersonation, the next restore signs
 *      the admin in as them -- after it was stopped, with nothing on
 *      screen to say so.
 *   3. CHANGE THE REAL PLAYER'S DISCORD. The gate reconciles roles from
 *      the session on every page load and deletes what it cannot
 *      justify. Looking at an account must not be able to take roles off
 *      the person whose account it is.
 *   4. BE AVAILABLE TO ANYBODY BUT THE OWNER.
 *
 * Every one of those is silent. So the swap is RUN here, both ways, over
 * a session array -- which is exactly what the real code works on.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/impersonate-lib.php';

class ImpRes extends mysqli_result {
	private $rows;
	function __construct($rows) { $this->rows = $rows; }
	#[\ReturnTypeWillChange]
	function fetch_assoc() { return array_shift($this->rows); }
}
class ImpConn extends mysqli {
	public $user = array('id' => 42, 'username' => 'pigman', 'name' => 'Pigman',
	                     'discord_id' => '77712345', 'avatar' => 'abc123');
	/* The three reads imp_players() makes, answerable separately so the
	   merge between them is the thing under test. */
	public $players    = null;   // rows for the users listing
	public $nftCounts  = array();
	public $realmCounts = array();
	function __construct() {}
	#[\ReturnTypeWillChange]
	function query($sql, $mode = MYSQLI_STORE_RESULT) {
		if ($this->players !== null && stripos($sql, 'ORDER BY LOWER(u.username)') !== false) {
			return new ImpRes($this->players);
		}
		if (stripos($sql, 'FROM nfts') !== false && stripos($sql, 'GROUP BY') !== false) {
			return new ImpRes($this->nftCounts);
		}
		if (stripos($sql, 'FROM realms') !== false && stripos($sql, 'GROUP BY') !== false) {
			return new ImpRes($this->realmCounts);
		}
		if (stripos($sql, 'FROM users') !== false) {
			if ($this->user === null) return new ImpRes(array());
			$r = new ImpRes(array($this->user));
			/* num_rows is read before fetch on this path. */
			return $this->user ? $r : new ImpRes(array());
		}
		return true;
	}
	#[\ReturnTypeWillChange]
	function real_escape_string($s) { return addslashes($s); }
}

/** An admin session as the platform builds one. */
function imp_fix_admin() {
	return array(
		'logged_in' => true,
		'userData' => array(
			'user_id' => 1, 'discord_id' => '999admin', 'username' => 'oculusorbus',
			'name' => 'Oculus Orbus', 'avatar' => 'adminavatar', 'roles' => array('a', 'b'),
			'roles_known' => true, 'VIP' => 1,
		),
		/* Something unrelated, which must survive untouched. */
		'cart' => array(7, 8),
	);
}

echo "nothing happens for anybody but the owner\n";
$conn = new ImpConn();
$s = imp_fix_admin();
$err = imp_start($conn, $s, 42, 5);
ok($err !== '', 'a non-owner was allowed to wear another account');
ok(!imp_active($s), 'a refused start still changed the session');
ok($s['userData']['user_id'] === 1, 'a refused start swapped the identity anyway');

echo "\nand not onto yourself, or twice over\n";
$s = imp_fix_admin();
ok(imp_start($conn, $s, 1, 1) !== '', 'the owner was allowed to impersonate themselves');
$s = imp_fix_admin();
ok(imp_start($conn, $s, 42, 1) === '', 'a legitimate start was refused');
ok(imp_start($conn, $s, 43, 1) !== '',
   'a second impersonation was allowed on top of the first, which loses the admin identity '
 . 'stored by the first one -- stop would then restore the WRONG person');

echo "\nthe identity really is swapped\n";
$s = imp_fix_admin();
imp_start($conn, $s, 42, 1);
ok((int) $s['userData']['user_id'] === 42, 'the user id was not swapped, so every page still reads the admin');
ok($s['userData']['discord_id'] === '77712345', 'the Discord id was not swapped');
ok($s['userData']['username'] === 'pigman', 'the username was not swapped');
ok($s['userData']['roles'] === array(),
   'the admin\'s roles were carried onto the other account, which would show them doors that '
 . 'account does not have');
ok(empty($s['userData']['roles_known']),
   'the session claims the other player\'s roles are known when nothing has read them');
ok($s['cart'] === array(7, 8), 'unrelated session state was destroyed by the swap');

echo "\nand every field of it comes back\n";
/*
 * THE ONE THAT WOULD COST THE MOST. A field swapped in and not swapped
 * back is an owner account carrying a stranger's Discord id into role
 * writes and Discord posts, with nothing on screen to say so.
 */
$before = imp_fix_admin();
$s = $before;
imp_start($conn, $s, 42, 1);
ok(imp_stop($s) === true, 'stop reported there was nothing to stop');
/*
 * THE WHOLE SESSION, not a walk over imp_identity_keys().
 *
 * The first version of this looped the live list -- so it compared the
 * list against itself, and DROPPING A FIELD FROM IT PASSED. Mutation
 * caught that: removing discord_id left the owner carrying a stranger's
 * Discord id into every role write and Discord post, and this file said
 * all passed. == rather than ===, because unsetting and re-setting a key
 * moves it to the end of the array and order is not identity here.
 */
ok($s == $before,
   'the session did not come back as it went in. Something the swap took was not given back, '
 . 'and an owner account carrying a stranger\'s identity writes Discord roles and posts as '
 . 'them');
/* And the list itself has to carry the fields that ARE identity -- named
   here rather than read from the code, so shrinking it fails. */
foreach (array('user_id', 'discord_id', 'username', 'name', 'avatar', 'roles') as $k) {
	ok(in_array($k, imp_identity_keys(), true),
	   $k . ' is not treated as part of the identity, so it is neither swapped in for the '
	 . 'player nor given back to the admin');
}
ok(!isset($s['imp_admin']), 'the impersonation record was left in the session after stopping');
ok(!imp_active($s), 'the session still reads as an impersonation after stopping');
ok(imp_stop($s) === false, 'stopping twice reported that it did something');

echo "\nthe banner says whose account it is, and how to leave\n";
$s = imp_fix_admin();
ok(imp_banner($s) === '', 'a banner is drawn when nobody is being impersonated');
imp_start($conn, $s, 42, 1);
$bar = imp_banner($s);
ok(strpos($bar, 'pigman') !== false, 'the banner does not name the account being worn');
ok(stripos($bar, 'admin-impersonate.php?stop=1') !== false,
   'the banner carries no way out, so leaving means knowing a URL');
ok(stripos($bar, 'anything you do here is theirs') !== false,
   'the banner does not say that actions are real and belong to that player, which is the '
 . 'whole risk');

echo "\nthe two things a player's session does that this one must not\n";
/*
 * Both of these are source checks because both live inside files that
 * cannot be run here -- but both are one line, and the failure of either
 * is invisible until somebody is already signed in as the wrong person.
 */
$sk = harness_strip_comments((string) @file_get_contents(__DIR__ . '/skulliance.php'));
ok($sk !== '', 'skulliance.php could not be read');
ok(preg_match('~if \(!imp_active\(\)\) \{\s*setcookie\("SessionCookie"~', $sk) === 1,
   'the six-month SessionCookie is written while impersonating. It carries an identity, so '
 . 'the admin\'s own browser would start restoring the OTHER player -- after the '
 . 'impersonation was stopped, with nothing to say so');
$rl = harness_strip_comments((string) @file_get_contents(__DIR__ . '/role.php'));
ok($rl !== '', 'role.php could not be read');
$fnAt  = strpos($rl, 'function assignRole(');
$impAt = strpos($rl, 'imp_active()');
$sendAt = strpos($rl, 'curl_init');
ok($fnAt !== false && $impAt !== false && $sendAt !== false
   && $impAt > $fnAt && $impAt < $sendAt,
   'Discord role writes are not suppressed during an impersonation, so looking at an account '
 . 'can take roles off the person whose account it is');
ok(preg_match('~imp_active\(\)\) \{[^}]*return;~s', $rl) === 1,
   'the guard does not return, so the role change is sent anyway');

echo "\nevery column it asks for is one the platform has\n";
/*
 * THIS SHIPPED BROKEN AND NOTHING HERE NOTICED. imp_load_user() asked
 * for a `name` column. There isn't one -- the platform writes
 * `username AS name` everywhere, and the session key of that name is
 * what made it look real. With mysqli_report off a query naming a
 * missing column returns FALSE rather than throwing, so the lookup
 * answered "No player with that id" for every player on the platform,
 * and the fake connection in this file happily returned a row for it.
 *
 * A stub cannot know the schema. What it CAN do is hold this file's
 * columns against the ones the rest of the platform reads from the same
 * table -- four hundred other queries are the closest thing to a schema
 * definition in the repo.
 */
/**
 * The user columns one SELECT names.
 *
 * TWO THINGS IT HAS TO GET RIGHT, both learned the hard way. The capture
 * cannot cross another SELECT or FROM -- `(.+?)` with /s ran from one
 * SELECT to a LATER "FROM users" anywhere in the file and swallowed
 * whole unrelated queries. And a column qualified with ANOTHER table is
 * not a user column: `projects.name AS project_name` in a joined query
 * put `name` into the vocabulary, which is the exact column the check
 * was written to catch.
 */
function imp_user_columns($src) {
	$out = array();
	if (!preg_match_all('~SELECT\s+((?:(?!\bFROM\b|\bSELECT\b).)+?)\s+FROM\s+users\b~is',
	                    $src, $m)) return $out;
	foreach ($m[1] as $cols) {
		foreach (explode(',', $cols) as $c) {
			$c = trim(preg_replace('~\s+AS\s+\w+$~i', '', trim($c)));
			if (preg_match('~^(?:users|u)\.([a-z_]+)$~i', $c, $q)) { $out[strtolower($q[1])] = true; continue; }
			if (preg_match('~^[a-z_]+$~i', $c)) { $out[strtolower($c)] = true; continue; }
			/* Anything else -- another table's column, COUNT(*), a
			   subquery -- is not a user column and must not vote. */
		}
	}
	return $out;
}

$mineCols = imp_user_columns((string) @file_get_contents(__DIR__ . '/lib/impersonate-lib.php'));
ok(!empty($mineCols), 'no users query was found in the library to check');

/* What every other file reads from the same table, as one vocabulary --
   four hundred queries being the closest thing to a schema in the repo. */
$known = array();
foreach (glob(__DIR__ . '/*.php') as $f) {
	if (strpos(basename($f), 'harness') !== false) continue;
	foreach (imp_user_columns((string) @file_get_contents($f)) as $c => $_) $known[$c] = true;
}
ok(count($known) > 3,
   'only ' . count($known) . ' user columns were found across the platform, so this check is '
 . 'reading the wrong files and would pass on anything');
ok(!isset($known['name']),
   'a bare `name` is in the platform vocabulary. There is no such column on users -- every '
 . 'query writes `username AS name` -- so something qualified with another table is voting');
foreach ($mineCols as $c => $_) {
	ok(isset($known[$c]),
	   'the player lookup selects users.' . $c . ', which no other query on the platform '
	 . 'reads. With mysqli_report off that returns FALSE, not an error, and every lookup '
	 . 'answers "no such player"');
}

echo "\nthe picker is a list, not a memory test\n";
/*
 * Typing a name from memory is how you end up looking at the wrong
 * account, and the database already knows who everybody is. The filter
 * logic itself is JavaScript and is driven under node (see the run
 * recorded in the commit); these are the pieces it needs to exist.
 */
ok(function_exists('imp_players'), 'there is no way to list the players');
ok(function_exists('imp_player_label'), 'there is no label for a player row');
$lbl = imp_player_label(array('username' => 'pigman', 'nfts' => 26, 'realm' => true));
ok(strpos($lbl, 'pigman') !== false, 'the label does not carry the name');
ok(strpos($lbl, '26') !== false,
   'the label does not say how many NFTs they hold -- roster size is what the fault being '
 . 'chased scales with, so it is the one number that decides who to look at');
ok(stripos($lbl, 'realm') !== false,
   'the label does not say whether they have a realm, and the Barracks is inside one');
ok(stripos(imp_player_label(array('username' => 'x', 'nfts' => 1, 'realm' => false)), '1 NFT ') !== false
   || stripos(imp_player_label(array('username' => 'x', 'nfts' => 1, 'realm' => false)), '1 NFT') !== false,
   'the label says "1 NFTs"');
/*
 * THE TWO COUNTS DO NOT MULTIPLY EACH OTHER, driven rather than grepped.
 *
 * Joining nfts and realms to the same user in one query multiplies the
 * rows against each other and both counts come back as the other one's
 * product -- a player with 26 NFTs and a realm reads as 26 realms, which
 * is wrong in a way that looks plausible. This used to be guarded by
 * counting `(SELECT COUNT(*)` in the source, which said nothing about
 * the answer and broke the moment the subqueries became grouped passes.
 * Now it asks the function.
 */
$lc = new ImpConn();
$lc->players = array(array('id' => 42, 'username' => 'pigman'),
                     array('id' => 43, 'username' => 'zed'),
                     array('id' => 44, 'username' => 'nobody'));
$lc->nftCounts   = array(array('user_id' => 42, 'c' => 26), array('user_id' => 43, 'c' => 3));
$lc->realmCounts = array(array('user_id' => 42, 'c' => 1));
$lp = imp_players($lc);
ok(count($lp) === 3, 'imp_players did not return a row per player');
$lby = array();
foreach ($lp as $r) $lby[$r['username']] = $r;
ok(isset($lby['pigman']) && $lby['pigman']['nfts'] === 26,
   'a player holding 26 NFTs and one realm does not read as 26 -- the counts are multiplying '
 . 'against each other');
ok(isset($lby['pigman']) && $lby['pigman']['realm'] === true,
   'a player with an active realm does not read as having one');
ok(isset($lby['zed']) && $lby['zed']['nfts'] === 3 && $lby['zed']['realm'] === false,
   'a player with NFTs and no realm is reported wrong');
ok(isset($lby['nobody']) && $lby['nobody']['nfts'] === 0 && $lby['nobody']['realm'] === false,
   'a player in neither count is dropped or reads as something other than zero -- everyone on '
 . 'the platform has to be in the picker, including the empty accounts');

/*
 * AND NO COUNT IS CORRELATED. A COUNT subquery inside the users listing
 * runs once per row: two thousand accounts meant four thousand counts
 * over `nfts`, and the page had already flushed its header by then.
 * REPORTED as "View as player doesn't work on mobile for me to check."
 */
$lib = harness_strip_comments((string) @file_get_contents(__DIR__ . '/lib/impersonate-lib.php'));
$listAt = stripos($lib, 'ORDER BY LOWER(u.username)');
ok($listAt !== false,
   'the list is not sorted by name, so it is in id order -- newest last, and no way to find '
 . 'somebody you are looking for');
$listSql = substr($lib, max(0, $listAt - 400), 420);
ok(stripos($listSql, 'SELECT COUNT(') === false,
   'the users listing carries a COUNT subquery again. MySQL runs it once per row, so it is '
 . 'one count per account on the platform, and that is what stopped the page rendering');
ok(stripos($listSql, 'FROM nfts') === false && stripos($listSql, 'JOIN nfts') === false,
   'the users listing touches nfts. The counts have to be their own grouped passes or they '
 . 'are back to being per-row work');
/*
 * The realm pass counts ACTIVE realms only, which the fake connection
 * cannot show -- it answers with whatever rows it was handed whatever
 * the WHERE clause says -- so this is the one assertion here that reads
 * the SQL. A player whose realm is retired is a player with no realm,
 * and the label is what decides who to go and look at.
 */
$realmAt = stripos($lib, 'FROM realms');
ok($realmAt !== false, 'nothing counts realms any more');
ok(stripos(substr($lib, $realmAt, 160), "active = '1'") !== false,
   'the realm count no longer filters on active, so a retired realm still reads as a realm');

$pk = harness_strip_comments((string) @file_get_contents(__DIR__ . '/admin-impersonate.php'));
ok(preg_match('~<select name="as_user"~', $pk) === 1,
   'the player is still typed by hand rather than chosen, which is how you end up viewing as '
 . 'the wrong account');

/*
 * THE LIST IS FETCHED, NOT RENDERED. Building it inline meant reading
 * every account on the platform after the header had gone out, so the
 * menu appeared and the content never did -- the same fault, and the
 * same fix, as the stranded list on Verify a Player.
 */
$ep = __DIR__ . '/ajax/admin-impersonate-players.php';
ok(is_file($ep), 'there is no endpoint for the player list');
$eps = harness_strip_comments((string) @file_get_contents($ep));
ok(strpos($eps, 'imp_players($conn)') !== false, 'the endpoint does not build the list');
ok(strpos($eps, 'admin_require()') !== false,
   'the endpoint hands the whole player roster to anybody who asks for it');
ok(strpos($pk, 'imp_players(') === false,
   'the page still builds the list itself, which is the thing that stopped it rendering');
ok(strpos($pk, 'ajax/admin-impersonate-players.php') !== false,
   'the page never asks for the list, so the picker stays empty forever');
ok(strpos($pk, "o.setAttribute('data-name'") !== false,
   'the built options carry nothing for the filter to match on');
ok(strpos($pk, 'createDocumentFragment') !== false,
   'the options are appended to the live select one at a time, which reflows the picker once '
 . 'per player -- on a phone that is its own stall');
/*
 * AND SUBMIT IS HELD UNTIL THEY ARRIVE. An enabled button over an empty
 * select posts nothing and reads as "No player by that name", which
 * looks like a lookup fault rather than a list that had not loaded.
 */
ok(preg_match('~id="im-go"[^>]*disabled~', $pk) === 1,
   'the submit button is live before the player list has loaded, so pressing it posts an '
 . 'empty selection and answers as though the player does not exist');
ok(strpos($pk, 'go.disabled = list.length === 0') !== false,
   'the submit button is never released once the list arrives');
ok(strpos($pk, 'pick.value = firstVisible.value') !== false,
   'the filter moves the selection by setting an option\'s .selected, which does not reliably '
 . 'clear the old one -- running it proved the stale selection survives');
ok(strpos($pk, 'if (apply() > 0)') !== false,
   'pressing Enter on a filter that matches nothing submits whoever was selected BEFORE the '
 . 'typing, which is the one mistake a picker exists to stop');

echo "\nand on a phone the banner is not sitting on the nav\n";
/*
 * REPORTED: "I can't navigate the site on mobile with the view as player
 * banner." #burger-icon is position:fixed at the top with z-index 99 and
 * the banner is fixed at top:0 with z-index 100000, so it painted over
 * the only way to move around the site. body's padding-top moved the
 * PAGE down and left the fixed icon exactly where it was, underneath.
 *
 * Rendering it at 390px against the real stylesheet is what settled it:
 * bar 0-48, burger 0-39, overlapping. At the bottom they do not.
 */
$css = (string) @file_get_contents(__DIR__ . '/dist/flexbox.css');
ok($css !== '', 'dist/flexbox.css could not be read');
$barAt = strpos($css, '#imp-bar {');
ok($barAt !== false, 'the impersonation banner has no styling at all');
$phone = substr($css, $barAt, 2600);
ok(preg_match('~@media screen and \(max-width: *700px\)~', $phone) === 1,
   'the banner has no phone rule, so it is fixed to the top on a phone -- straight over '
 . '#burger-icon, which is the only nav there is at that width');
ok(strpos($phone, 'top: auto; bottom: 0;') !== false,
   'the banner is still pinned to the top on a phone. That is where the burger icon is, '
 . 'and the banner outranks it at z-index 100000');
ok(strpos($phone, 'body:has(#imp-bar) { padding-top: 0; padding-bottom: 54px; }') !== false,
   'the page still reserves room at the TOP for a banner that is now at the bottom, so it '
 . 'pads away from the bar and lets the bar cover the last line of the page');
ok(strpos($phone, 'body:has(#imp-bar) #quick-menu') !== false,
   '#quick-menu is also fixed to the bottom and nothing moves it, so the banner covers it '
 . 'on every page that shows one');

echo "\nthe way out does not need the door it locks\n";
$pg = harness_strip_comments((string) @file_get_contents(__DIR__ . '/admin-impersonate.php'));
ok($pg !== '', 'the page could not be read');
$stopAt  = strpos($pg, "isset(\$_GET['stop'])");
$guardAt = strpos($pg, 'admin_require()');
ok($stopAt !== false && $guardAt !== false && $stopAt < $guardAt,
   'the stop is handled after admin_require(), which refuses while the session is the other '
 . 'player -- so the only way back is behind a door the mask cannot open');
ok(strpos($pg, 'imp_start($conn, $_SESSION') !== false, 'the page never starts an impersonation');
/*
 * AND THE PAGE ITSELF IS REACHABLE FROM INSIDE THE MASK. admin_require()
 * reads the session, which is the other player, so opening this screen
 * mid-impersonation answered "Not found" -- the one screen somebody in
 * that state goes looking for. It sends them out through the stop.
 */
$impAt  = strpos($pg, 'if (imp_active()) {');
$reqAt  = strpos($pg, 'admin_require()');
ok($impAt !== false && $reqAt !== false && $impAt < $reqAt,
   'opening this page while impersonating hits the admin check and 404s, which is a dead end '
 . 'on the only screen that can take the mask off');
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['viewas']) && $tabs['viewas'][0] === 'admin-impersonate.php',
   'the page is not in the admin nav');
$hdr = (string) @file_get_contents(__DIR__ . '/header.php');
ok(strpos($hdr, 'imp_banner()') !== false,
   'the banner is never drawn, so an impersonation is invisible on every page but this one');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
