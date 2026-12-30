<?php
/**
 * koios-token-harness.php -- CLI only. No network, no database.
 *
 * THE TOKEN WAS PASTED INTO SEVEN FILES. lib/koios.php, db.php,
 * verify.php twice, both rarity reports, ajax/get-monstrocity-assets.php
 * -- whose comment asked whoever renewed it to "keep in sync with db.php
 * / verify.php" -- and monstrocity-trait-census.php, which read the
 * token out of another file's SOURCE with a regex.
 *
 * RENEWING IT WAS THEREFORE A SEARCH, AND MISSING ONE IS INVISIBLE.
 * Koios answers an expired bearer with 403 and a plain sentence; the
 * caller json_decodes that to null, fails is_array(), and skips the
 * block. No error, no log, just no NFTs. dropship/dashboard.php sat on a
 * stale copy for twenty-two months exactly that way, and the token
 * expires every year.
 *
 * So: one copy, in credentials/koios_credentials.php, which is not in
 * the repository. This file fails if a second one appears, if a caller
 * stops going through koios_headers(), or if a missing credentials file
 * stops degrading to the free tier and starts being fatal.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/koios.php';

echo "no file in the repository carries the token\n";
/*
 * A JWT is three dot-separated base64url segments and always starts
 * "eyJ" -- a base64 '{"'. Searched across the PHP the platform runs,
 * because the point is not that lib/koios.php is clean, it is that
 * nothing else has a copy to go stale.
 */
$roots = array(__DIR__, __DIR__ . '/ajax', __DIR__ . '/lib',
               __DIR__ . '/dropship', __DIR__ . '/dropship/ajax', __DIR__ . '/credentials');
$carrying = array();
foreach ($roots as $dir) {
	foreach ((array)@glob($dir . '/*.php') as $f) {
		$src = (string)@file_get_contents($f);
		/* The placeholder credentials file is where a token BELONGS, and
		   this file builds fake ones to test the expiry decision -- the
		   first version of this check failed on itself. */
		if (basename($f) === 'koios_credentials.php') continue;
		if (strpos(basename($f), 'harness') !== false) continue;
		if (preg_match('~[\'"]eyJ[A-Za-z0-9_\-]{6,}\.~', $src)) {
			$carrying[] = str_replace(__DIR__ . '/', '', $f);
		}
	}
}
ok(empty($carrying),
   'a token is pasted into ' . implode(', ', $carrying) . ' -- renewing it is a search again, '
 . 'and the copy that gets missed fails silently with a 403 that reads as "no NFTs"');

echo "\nit is read from the credentials file, inside a function\n";
$lib = harness_strip_comments((string)@file_get_contents(__DIR__ . '/lib/koios.php'));
ok($lib !== '', 'lib/koios.php could not be read');
ok(strpos($lib, "credentials/koios_credentials.php") !== false,
   'koios_token() no longer reads the credentials file, so the token is back in the repository '
 . 'or gone entirely');
ok(strpos($lib, '$koios_bearer_token') !== false,
   'the variable the credentials file is expected to define has been renamed -- the file on the '
 . 'server still defines the old name and every call silently drops to the free tier');
/*
 * INSIDE THE FUNCTION. The credentials files are bare variables and
 * db.php is included into every page, so an include at file scope lands
 * $koios_bearer_token in the including page's scope. lib/x-oauth.php
 * reads its own the same way for the same reason.
 */
$fnAt  = strpos($lib, 'function koios_token(');
$incAt = strpos($lib, 'include $path;');
ok($fnAt !== false && $incAt !== false && $incAt > $fnAt,
   'the credentials file is included at file scope, which drops $koios_bearer_token into every '
 . 'page that includes db.php');
ok(strpos($lib, 'static $token') !== false,
   'the token is re-read from disk on every call, and db.php is on every page');

echo "\na missing file is the free tier, never a fatal\n";
/*
 * RUN, not matched. This is the behaviour that decides whether a server
 * without the file yet serves a slightly slower platform or a white
 * page, and it is exactly the state the platform is in between a deploy
 * and the owner pasting the new token in.
 */
ok(function_exists('koios_token'), 'koios_token() is gone');
$tok = koios_token();
ok(is_string($tok), 'koios_token() returned something that is not a string, so every header '
 . 'built from it is malformed');
$h = koios_headers();
ok(is_array($h) && count($h) >= 2,
   'koios_headers() no longer returns the JSON headers, so a call with no token sends nothing '
 . 'at all rather than falling back to the free tier');
ok(in_array('Content-type: application/json', $h, true)
   && in_array('accept: application/json', $h, true),
   'the JSON headers are gone from koios_headers(), and Koios needs both');
$withExtra = koios_headers(array('X-Test: 1'));
ok(in_array('X-Test: 1', $withExtra, true), 'extra headers are dropped');

/* An absent or empty token must simply not be sent. */
$bearers = 0;
foreach ($h as $line) if (stripos($line, 'authorization:') === 0) $bearers++;
if ($tok === '') {
	ok($bearers === 0,
	   'an empty token is still sent as a bearer -- Koios answers an EXPIRED or malformed '
	 . 'bearer with 403 where it answers no bearer with 200, so this is worse than nothing');
} else {
	ok($bearers <= 1, 'more than one authorization header was built');
}

echo "\nand an expired one is left out, which is the whole point\n";
/* The claims are base64url JSON; these are built here rather than
   pasted, so no real token is needed to test the decision. */
$mk = function ($exp) {
	$claims = rtrim(strtr(base64_encode(json_encode(array('exp' => $exp))), '+/', '-_'), '=');
	return 'eyJhbGciOiJIUzI1NiJ9.' . $claims . '.sig';
};
ok(koios_token_expires_in($mk(time() + 86400)) > 0, 'a token good for a day reads as expired');
ok(koios_token_expires_in($mk(time() - 86400)) < 0, 'an expired token does not read as expired');
ok(koios_token_expires_in('not-a-jwt') === null, 'a token with no segments does not read as unreadable');
ok(koios_token_expires_in('') === null, 'an empty token does not read as unreadable');

echo "\nevery caller goes through koios_headers()\n";
/*
 * The list is derived, not written: every PHP file that calls Koios has
 * to build its headers with the shared function. A file that calls Koios
 * and builds its own header array is the next copy of the token.
 */
$callers = array();
foreach ($roots as $dir) {
	foreach ((array)@glob($dir . '/*.php') as $f) {
		if (strpos(basename($f), 'harness') !== false) continue;
		$src = harness_strip_comments((string)@file_get_contents($f));
		if (strpos($src, 'api.koios.rest') === false) continue;
		$callers[str_replace(__DIR__ . '/', '', $f)] = $src;
	}
}
ok(count($callers) >= 8,
   'only ' . count($callers) . ' Koios callers were found, so this check is scanning the wrong '
 . 'place and would pass with the token pasted back in');
foreach ($callers as $name => $src) {
	ok(strpos($src, 'koios_headers(') !== false,
	   $name . ' calls Koios without the shared headers, so it is either on the free tier by '
	 . 'accident or carrying its own copy of the token');
	/*
	 * AND EVERY HANDLE, NOT JUST ONE. The check above passes on a file
	 * where ONE call uses koios_headers() and another has been reverted
	 * to its own array -- which is how three of these sat on the free
	 * tier while the subscription was being paid for. Proven by mutation:
	 * reverting a single verify.php call survived it.
	 *
	 * So each handle opened against Koios is followed to its headers.
	 * Per handle, because verify.php also talks to Blockfrost, which
	 * takes a project_id header and legitimately builds its own.
	 */
	$pos = 0;
	while (($at = strpos($src, 'api.koios.rest', $pos)) !== false) {
		$pos = $at + 1;
		$window = substr($src, $at, 700);
		$hdrAt = strpos($window, 'CURLOPT_HTTPHEADER');
		if ($hdrAt === false) continue;   /* headers set elsewhere, e.g. a shared $hdr */
		ok(strpos(substr($window, $hdrAt, 120), 'koios_headers(') !== false,
		   $name . ' opens a Koios handle and gives it headers it built itself -- that call is '
		 . 'either quietly on the free tier or carrying its own copy of the token');
	}
	/*
	 * ANY CORRECT SPELLING OF THE REQUIRE, not the one string.
	 *
	 * This looked for the literal 'lib/koios.php', which is right for a
	 * caller in the repo root and WRONG for one inside lib/ -- where the
	 * correct path is __DIR__ . '/koios.php'. So a file that fixed the bug
	 * properly still failed, which is the kind of red check people learn to
	 * route around rather than read.
	 */
	ok(preg_match("~require(_once)?[^;]*['\"/]koios\\.php~", $src) === 1,
	   $name . ' uses koios_headers() without requiring lib/koios.php -- it works only while '
	 . 'something else happens to have included it first, which is a fatal waiting for the one '
	 . 'entry point that does not');
}

echo "\nthe expiry alarm, which replaced a louder one\n";
/*
 * MAKING THE FAILURE GRACEFUL REMOVED THE WARNING. An expired bearer
 * used to be four 403s per wallet, every one DM'd -- ugly, impossible to
 * miss, and how this renewal got noticed at all. It is left off the
 * request now and the lookups answer 200 on the free tier, so the next
 * expiry would be silent. Everything below is RUN, because every bug
 * this ladder can have is a message that does not arrive.
 */
ok(koios_expiry_step(30) === null, 'a token with a month left is already warning about itself');
ok(koios_expiry_step(15) === null, 'the warning starts a day early');
ok(koios_expiry_step(14) === 14, 'the first warning does not fire on the day it should');
ok(koios_expiry_step(13) === 14, 'day 13 opens a step of its own rather than sitting in the 14 one');
ok(koios_expiry_step(8) === 14 && koios_expiry_step(7) === 7 && koios_expiry_step(4) === 7,
   'the 7 day step is in the wrong place -- 8 and 4 days both sit either side of it');
ok(koios_expiry_step(2) === 3 && koios_expiry_step(1) === 1,
   'two days left is not the 3 day step, or one day is not the 1 day step');
ok(koios_expiry_step(0) === 0, 'the day it expires says nothing');
ok(koios_expiry_step(-9) === 0,
   'a token that expired a week ago says nothing -- it still needs saying once, and the '
 . 'platform is on the free tier until somebody does');
ok(koios_expiry_step('nonsense') === null, 'a non-number produced a step');

/* THE LADDER RUNS, against a real token file and a fake clock. */
$kx_cred = __DIR__ . '/credentials/koios_credentials.php';
$kx_keep = is_file($kx_cred) ? file_get_contents($kx_cred) : null;
$kx_mk = function ($days) use ($kx_cred) {
	$claims = rtrim(strtr(base64_encode(json_encode(array('exp' => time() + (int)($days * 86400)))), '+/', '-_'), '=');
	@file_put_contents($kx_cred, "<?php\n\$koios_bearer_token = 'eyJhbGciOiJIUzI1NiJ9." . $claims . ".sig';\n");
};
@unlink(koios_warned_file());

/*
 * koios_token() caches statically and this process has already called
 * it, so the ladder is driven through a separate process -- which is
 * also the only honest way to test "once per step ACROSS RUNS", since
 * that is what the stamp file is for.
 */
$kx_run = function () {
	$cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
		'require ' . var_export(__DIR__ . '/lib/koios.php', true) . ';'
	  . ' echo koios_expiry_watch(function($m){}) === "" ? "QUIET" : "SENT";');
	return trim((string)shell_exec($cmd));
};

$kx_mk(40);
ok($kx_run() === 'QUIET', 'a token with forty days left sent a warning');
$kx_mk(14);
ok($kx_run() === 'SENT', 'the 14 day warning never went out');
ok(koios_warned_step() === 14, 'the warning was sent without remembering that it was');
ok($kx_run() === 'QUIET',
   'the same step warns again on the next scan -- verify.php runs constantly, so this is the '
 . 'difference between five messages a year and five hundred');
$kx_mk(9);
ok($kx_run() === 'QUIET', '9 days is still the 14 step and warned a second time');
$kx_mk(7);
ok($kx_run() === 'SENT', 'the 7 day step did not fire after the 14 one');
$kx_mk(0);
ok($kx_run() === 'SENT', 'the day it expires did not fire');
ok($kx_run() === 'QUIET', 'the expired warning repeats on every scan');
/* AND RENEWING CLEARS THE LADDER, or next year starts from wherever
   this one stopped and the first four steps never fire again. */
$kx_mk(365);
ok($kx_run() === 'QUIET', 'a freshly renewed token warned about itself');
ok(koios_warned_step() === null,
   'renewing does not clear the ladder, so next December opens at the step this one ended on '
 . 'and the 14, 7 and 3 day warnings never come');

/* No token at all is the free tier, which is not an alarm. */
@file_put_contents($kx_cred, "<?php\n\$koios_bearer_token = '';\n");
ok($kx_run() === 'QUIET',
   'a checkout with no token DMs the owner, which would fire on every scan forever');

if ($kx_keep !== null) @file_put_contents($kx_cred, $kx_keep); else @unlink($kx_cred);
@unlink(koios_warned_file());

echo "\nand the screen says the same thing\n";
$kxa = harness_strip_comments((string)@file_get_contents(__DIR__ . '/admin-koios.php'));
ok($kxa !== '', 'admin-koios.php could not be read');
ok(strpos($kxa, 'admin_require()') !== false, 'the Koios page is not behind the admin check');
ok(strpos($kxa, 'koios_days_left()') !== false, 'the page does not read the token it reports on');
ok(strpos($kxa, 'koios_expiry_steps()') !== false,
   'the page writes the warning steps out by hand, so the page and the DM can disagree about '
 . 'when you get told');
ok(strpos($kxa, '$koios_bearer_token') !== false,
   'the page does not name the variable the credentials file has to define, which is the one '
 . 'thing somebody comes to this page to find');
require_once __DIR__ . '/admin-lib.php';
$kx_tabs = admin_tabs();
ok(isset($kx_tabs['koios']) && $kx_tabs['koios'][0] === 'admin-koios.php',
   'the Koios page is not in the admin nav');
/* AND THE WATCH IS ACTUALLY WIRED. A ladder nothing calls is a ladder
   that never fires, and it would look identical from in here. */
$kxv = harness_strip_comments((string)@file_get_contents(__DIR__ . '/verify.php'));
ok(strpos($kxv, 'koios_expiry_watch(') !== false,
   'nothing calls koios_expiry_watch(), so the warning never leaves the server -- and this is '
 . 'the file that does the wallet scan, so it is where it has to ride');
ok(preg_match('~koios_expiry_watch\\(function \\(\\$msg\\) \\{ sendDM~', $kxv) === 1,
   'the watch is called without a way to deliver anything');

echo "\nthe credentials file is not in the repository\n";
$ignore = (string)@file_get_contents(__DIR__ . '/.gitignore');
ok(preg_match('~^credentials/~m', $ignore) === 1,
   'credentials/ is not ignored by git, so the next commit publishes the token');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
