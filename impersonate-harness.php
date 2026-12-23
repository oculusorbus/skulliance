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
	function __construct() {}
	#[\ReturnTypeWillChange]
	function query($sql, $mode = MYSQLI_STORE_RESULT) {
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
 * ONE SUBQUERY PER COUNT, not two LEFT JOINs. Joining nfts and realms to
 * the same user multiplies the rows against each other, and both counts
 * come back as the other one's product -- a player with 26 NFTs and a
 * realm would read as 26 realms.
 */
$lib = harness_strip_comments((string) @file_get_contents(__DIR__ . '/lib/impersonate-lib.php'));
ok(substr_count($lib, '(SELECT COUNT(*)') === 2,
   'the player counts are not subqueries. Two LEFT JOINs against the same user multiply each '
 . 'other, and both numbers come back wrong in a way that looks plausible');
ok(stripos($lib, 'ORDER BY LOWER(u.username)') !== false,
   'the list is not sorted by name, so it is in id order -- newest last, and no way to find '
 . 'somebody you are looking for');

$pk = harness_strip_comments((string) @file_get_contents(__DIR__ . '/admin-impersonate.php'));
ok(strpos($pk, 'imp_players($conn)') !== false, 'the page does not build the list');
ok(preg_match('~<select name="as_user"~', $pk) === 1,
   'the player is still typed by hand rather than chosen, which is how you end up viewing as '
 . 'the wrong account');
ok(strpos($pk, 'data-name=') !== false, 'the options carry nothing for the filter to match on');
ok(strpos($pk, 'pick.value = firstVisible.value') !== false,
   'the filter moves the selection by setting an option\'s .selected, which does not reliably '
 . 'clear the old one -- running it proved the stale selection survives');
ok(strpos($pk, 'if (apply() > 0)') !== false,
   'pressing Enter on a filter that matches nothing submits whoever was selected BEFORE the '
 . 'typing, which is the one mistake a picker exists to stop');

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
