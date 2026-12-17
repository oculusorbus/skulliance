<?php
/**
 * frontdoor-roles-harness.php -- nobody is thrown off the site because we
 * could not read their Discord roles, and passing the quiz is not a loop.
 *
 * WHAT WENT WRONG. skulliance.php gates on `if(!empty($roles))` and sent the
 * else branch to `http://discord.gg/...`. Three members reported it, the last
 * as "why am I redirected here instead of the staking website?" -- on a phone
 * that URL opens the Discord app, usually in a server they are already in, so
 * the answer to "why am I here" was: because the site gave up on you and said
 * nothing.
 *
 * THE REAL FAULT IS THAT AN EMPTY ROLES ARRAY MEANT THREE THINGS. It is what
 * process-oauth.php returns for a brand new member with no roles yet, for
 * somebody not in that guild (404), and for a lookup that FAILED -- and a 429
 * during a mint rush is indistinguishable from the first two. So the gate
 * turned real members away on a list it never managed to read.
 *
 * AND THE FIX HAD A TRAP IN IT. Sending them to join.php is right -- it is
 * the front door and it is on this site -- but join.php granted the role on
 * DISCORD and never told the session, which is the thing the gate reads. The
 * first cut of this would have bounced somebody who had just passed the quiz
 * straight back to the quiz, forever. That is the check below with the
 * longest name.
 *
 * RUN, NOT GREPPED. The decision is three lines of conditional and the whole
 * question is which way they go for a given session, so the real source of
 * each one is lifted and executed against a session this file builds.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

$gate  = file_get_contents(__DIR__ . '/skulliance.php');
$oauth = file_get_contents(__DIR__ . '/process-oauth.php');
$join  = file_get_contents(__DIR__ . '/join.php');
$gate_s  = harness_strip_comments($gate);
$oauth_s = harness_strip_comments($oauth);
$join_s  = harness_strip_comments($join);

/* Balanced-brace cut, on stripped source so a brace in a comment cannot
   throw the depth off. */
function fr_block($src, $needle) {
	$i = strpos($src, $needle);
	if ($i === false) return '';
	$j = strpos($src, '{', $i);
	if ($j === false) return '';
	$d = 0;
	for ($k = $j, $n = strlen($src); $k < $n; $k++) {
		if ($src[$k] === '{') $d++;
		elseif ($src[$k] === '}' && --$d === 0) return substr($src, $i, $k - $i + 1);
	}
	return '';
}

echo "-- 1. the gate no longer throws anybody at Discord --\n";

ok(strpos($gate_s, 'discord.gg') === false,
   'skulliance.php still redirects somebody to discord.gg -- that is the reported bug, '
 . 'and on a phone it opens the Discord app in a server they are already in');
/* The decision is WIRED UP, not merely defined -- a function nothing calls
   passes every check below and changes nothing on the site. */
ok(preg_match('~\$sk_bounce\s*=\s*sk_gate_bounce\(\$_SESSION\)~', $gate_s),
   'sk_gate_bounce() is never called with the live session, so the gate still decides '
 . 'somewhere else and these checks are about nothing');
ok(preg_match('~header\(\s*\x27Location: \x27\s*\.\s*\$sk_bounce~', $gate_s),
   'the redirect does not use what sk_gate_bounce() returned');
ok(preg_match('~\$sk_bounce\s*!==\s*\x27\x27.{0,200}exit\(\)~s', $gate_s),
   'nothing exits after the redirect, and this file is INCLUDED -- the whole page '
 . 'carries on rendering behind it');
ok(!preg_match('~Location:\s*https?://[^\'"]*join\.php~', $gate_s),
   'the front door is linked by absolute URL -- the login cookie is host-only, and an '
 . 'absolute link to one host is what caused the earlier sign-in loop');

/*
 * THE DECISION ITSELF, EXECUTED -- the real sk_gate_bounce(), defined once
 * and called with sessions this file builds.
 *
 * It is a function in skulliance.php for exactly this reason. The first cut
 * left it as the `else` of the role switch, and the only part of it a
 * harness could reach was the half below the `if` -- so a session WITH
 * roles could not be driven through it at all, and the check that mattered
 * most (somebody who has just been granted a role is let through) was
 * answering about a fragment rather than about the rule.
 */
$decide = fr_block($gate_s, 'function sk_gate_bounce(');
ok($decide !== '', 'sk_gate_bounce() could not be extracted, so nothing below ran '
 . 'against the code the site actually uses');
/* The cap comes from the page too -- a hard-coded copy here would keep
   passing after somebody changed the real one. */
if (!preg_match("~define\('SK_GATE_MAX_BOUNCES',\s*\d+\);~", $gate_s, $mcap)) {
	ok(false, 'SK_GATE_MAX_BOUNCES is not defined in skulliance.php, so the loop breaker '
	 . 'has no limit to stop at');
} else {
	eval($mcap[0]);
}
if ($decide !== '') eval($decide);
/* BY REFERENCE: the real one records bounces in the session it is given,
   which is how the loop breaker counts. Passing a literal would be a fatal
   and passing a copy would hide the counter entirely. */
$runner = function (array $session) {
	return function_exists('sk_gate_bounce') ? sk_gate_bounce($session) : 'NOT DEFINED';
};
/* Drives several calls against ONE session, so a loop can actually form. */
$walk = function (array $session, $times) {
	$out = array();
	for ($i = 0; $i < $times; $i++) $out[] = sk_gate_bounce($session);
	return $out;
};

$cases = array(
	'a brand new member with no roles'  => array('userData' => array('roles' => array(), 'roles_known' => true)),
	'a session from before this change' => array('userData' => array('roles' => array())),
	'a session with no userData at all' => array(),
);
foreach ($cases as $what => $sess) {
	$went = $runner($sess);
	ok($went === 'join.php',
	   "$what was sent to '" . var_export($went, true) . "' instead of the front door");
}
ok($runner(array('userData' => array('roles' => array('949930195584954378')))) === '',
   'a member who HOLDS a role is bounced to the front door, which would eject the whole '
 . 'platform');
ok($runner(array('userData' => array('roles' => array(), 'roles_known' => false))) === '',
   'A MEMBER WHOSE ROLES WE COULD NOT READ WAS TURNED AWAY. A rate limit during a mint '
 . 'rush returns the same empty array as "not a member", so this is the case that '
 . 'bounces real holders off the site -- it must fall through, not redirect');
ok($runner(array('userData' => array('roles' => 'nonsense'))) === 'join.php',
   'a roles value that is not an array is passed to empty() and decides the gate on '
 . 'whatever PHP makes of it');

/*
 * THE LOOP, which is the bug this breaker exists for: join.php tells a
 * Candidate "you are already in" and offers the Launchpad, the Launchpad
 * comes back through here, and if the session is still empty it goes
 * straight back to join.php. Reported as "Trapped here".
 */
$seq = $walk(array('userData' => array('roles' => array(), 'roles_known' => true)), 5);
ok(in_array('', $seq, true),
   'THE GATE NEVER STOPS BOUNCING: ' . implode(',', array_map(function ($x) {
	   return $x === '' ? 'through' : $x; }, $seq))
 . ' -- two of our own pages sending somebody back and forth forever is worse than '
 . 'letting them read the site as a non-member');
ok($seq[0] === 'join.php' && $seq[1] === 'join.php',
   'the breaker fires too early, so a first-time visitor never reaches the front door');
ok($seq[2] === '' && $seq[4] === '',
   'the gate resumed bouncing after letting them through, which is the loop again with '
 . 'a longer period');

echo "\n-- 2. the lookup can tell 'no roles' from 'no answer' --\n";

ok(preg_match('~function getUsersGuildsRoles\([^)]*&\$known~', $oauth_s),
   'getUsersGuildsRoles() does not report whether it got an answer, so every caller is '
 . 'back to guessing from an empty array');
ok(strpos($oauth_s, "'roles_known'") !== false,
   'the login never records whether the roles list can be trusted');
ok(strpos($oauth_s, 'CURLOPT_TIMEOUT') !== false && strpos($oauth_s, 'CURLOPT_CONNECTTIMEOUT') !== false,
   'the roles lookup has no timeout, and it runs inline on the login redirect for four '
 . 'guilds one after another -- one stalled call holds the whole sign-in open');

/* The real status line, lifted and driven. */
if (!preg_match('~(if \(\$result === false \|\|[^\n]*\$known = false;)~', $oauth_s, $m)) {
	ok(false, 'the definitive-answer test could not be found in getUsersGuildsRoles()');
} else {
	$line = $m[1];
	$judge = function ($result, $code) use ($line) {
		$known = true;
		eval($line);
		return $known;
	};
	ok($judge('{}', 200) === true,  'a 200 is not treated as an answer');
	ok($judge('', 404) === true,
	   'a 404 is not treated as an answer -- three of the four guilds are 404 for most '
	 . 'members, so this would mark every ordinary login as unreadable and the gate '
	 . 'would stop turning anyone away at all');
	ok($judge('', 429) === false,
	   'A RATE LIMIT COUNTS AS AN ANSWER. That is the mint-rush case: Discord says slow '
	 . 'down, the roles come back empty, and the member is told they are not a member');
	ok($judge('', 500) === false, 'a 5xx counts as an answer');
	ok($judge(false, 0) === false, 'a request that never completed counts as an answer');
}

echo "\n-- 3. passing the quiz is not a loop --\n";

$grant = fr_block($join_s, "if (isset(\$_SESSION['userData']))");
ok($grant !== '', 'join.php does not update the session after granting the role, so the '
 . 'gate still sees no roles and sends them back to the quiz they just passed');
if ($grant !== '') {
	$apply = function (array $session, $role) use ($grant) {
		$_SESSION = $session;
		$role_candidate = $role;
		eval($grant);
		return $_SESSION;
	};
	$after = $apply(array('userData' => array('roles' => array(), 'roles_known' => true)), '12345');
	ok(in_array('12345', $after['userData']['roles'], true),
	   'the granted role is not in the session afterwards -- this is the loop');
	ok(!empty($after['userData']['roles_known']),
	   'the session is still marked unreadable after a role was granted through it');

	/* The gate must now let that same session through. */
	$went = $runner($after);
	ok($went === '',
	   'a session carrying the role just granted is STILL sent to the front door -- '
	 . 'which is the loop, with an extra step');

	$twice = $apply($after, '12345');
	ok(count($twice['userData']['roles']) === 1,
	   'passing twice added the role twice, so the session grows a duplicate on every '
	 . 'visit to the front door');

	$kept = $apply(array('userData' => array('roles' => array('999'))), '12345');
	ok(in_array('999', $kept['userData']['roles'], true),
	   'granting a role DISCARDED the roles the member already had');

	/* No userData at all: somebody who reached the quiz without signing in. */
	$none = $apply(array(), '12345');
	ok(!isset($none['userData']),
	   'the grant invented a userData key for a visitor with no session, which is a '
	 . 'half-built login');
}

echo "\n-- 4. a wrong answer does not cost somebody the server --\n";
/*
 * THE SAME QUIZ, TWO ROUTES, AND THEY DISAGREED. join.php was written with
 * kicking off and the reason stated; the Discord button kept BotGhost's
 * behaviour, so a wrong answer there removed the member from the server --
 * which removes EVERY role they hold. Welcomed by the bot, holding nothing
 * later, and a rejoin through the invite brings back nothing either.
 */
$rules = harness_strip_comments((string)@file_get_contents(__DIR__ . '/discord-rules-lib.php'));
$joinc = harness_strip_comments((string)@file_get_contents(__DIR__ . '/join.php'));
ok(preg_match("~define\('SK_KICK_ON_WRONG',\s*false\)~", $rules),
   'the Discord rules button KICKS on a wrong answer, which strips every role the member '
 . 'holds -- and a rejoin brings back none of them');
ok(preg_match("~define\('SKJ_KICK_ON_WRONG',\s*false\)~", $joinc),
   'the web quiz kicks on a wrong answer');
ok(preg_match("~define\('SK_KICK_ON_WRONG',\s*false\)~", $rules)
   === preg_match("~define\('SKJ_KICK_ON_WRONG',\s*false\)~", $joinc),
   'THE TWO ROUTES THROUGH THE SAME QUIZ DISAGREE about whether a wrong answer costs you '
 . 'the server. That is how this survived the overhaul: it was turned off in one place');
ok(strpos(harness_strip_comments((string)@file_get_contents(__DIR__ . '/discord-interactions.php')),
   'SK_KICK_ON_WRONG') !== false,
   'the kick path was deleted rather than switched off, so the decision can no longer be '
 . 'reversed by flipping the flag');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
