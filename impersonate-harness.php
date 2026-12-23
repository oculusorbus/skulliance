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

echo "\nthe way out does not need the door it locks\n";
$pg = harness_strip_comments((string) @file_get_contents(__DIR__ . '/admin-impersonate.php'));
ok($pg !== '', 'the page could not be read');
$stopAt  = strpos($pg, "isset(\$_GET['stop'])");
$guardAt = strpos($pg, 'admin_require()');
ok($stopAt !== false && $guardAt !== false && $stopAt < $guardAt,
   'the stop is handled after admin_require(), which refuses while the session is the other '
 . 'player -- so the only way back is behind a door the mask cannot open');
ok(strpos($pg, 'imp_start($conn, $_SESSION') !== false, 'the page never starts an impersonation');
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['viewas']) && $tabs['viewas'][0] === 'admin-impersonate.php',
   'the page is not in the admin nav');
$hdr = (string) @file_get_contents(__DIR__ . '/header.php');
ok(strpos($hdr, 'imp_banner()') !== false,
   'the banner is never drawn, so an impersonation is invisible on every page but this one');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
