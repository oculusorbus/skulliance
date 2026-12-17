<?php
/**
 * visitor-sweep-harness.php -- the Visitor sweep hands roles to the right
 * people and refuses to guess about the rest.
 *
 * WHAT THIS GUARDS. A bulk role grant against a live Discord server is the
 * kind of thing you get one go at: the failure modes are handing roles to
 * every application in the server, or skipping the people it exists for.
 * Both are invisible from reading the page.
 *
 * THE ONE THAT MATTERS MOST is `null` roles. guild_member_roles() returns
 * null for a member a roster knows nothing about, and `empty(null)` is
 * true -- so a cache written before roles were captured would read as
 * EVERY MEMBER HOLDING NOTHING, and the sweep would grant Visitor to the
 * entire server. The library refuses that cache outright; this checks it
 * actually refuses rather than merely intending to.
 *
 * assignRole() IS DRIVEN, NOT STUBBED PAST. It is defined here before the
 * library is loaded, so visitor_sweep() calls this one and the cap, the
 * remainder and the failure counting are real.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

/* Stands in for role.php's. Records every call and can be told to fail. */
$GLOBALS['vs_calls'] = array();
$GLOBALS['vs_fail']  = array();
function assignRole($discord_id, $role_id, $action = '', $guild_id = '944002913443938306') {
	$GLOBALS['vs_calls'][] = array($discord_id, $role_id, $action, $guild_id);
	return !isset($GLOBALS['vs_fail'][$discord_id]);
}
require_once __DIR__ . '/lib/visitor-sweep.php';

function vs_cache($members, $v = 2) {
	$c = array('ids' => array(), 'roles' => array(), 'names' => array(),
	           'bots' => array(), 'joined' => array(), 'v' => $v,
	           'at' => time(), 'count' => count($members));
	foreach ($members as $id => $m) {
		$c['ids'][$id] = true;
		if (array_key_exists('roles', $m)) $c['roles'][$id] = $m['roles'];
		if (!empty($m['bot']))   $c['bots'][$id] = true;
		if (!empty($m['name']))  $c['names'][$id] = $m['name'];
		if (!empty($m['joined']))$c['joined'][$id] = $m['joined'];
	}
	return $c;
}

echo "-- 1. who the sweep is for --\n";

$now = time();
$cache = vs_cache(array(
	'100' => array('roles' => array(),            'name' => 'NewOne',  'joined' => $now - 600),
	'101' => array('roles' => array(),            'name' => 'NewTwo',  'joined' => $now - 60),
	'102' => array('roles' => array('949930195'), 'name' => 'Member',  'joined' => $now - 99999),
	'103' => array('roles' => array(),            'name' => 'SomeBot', 'joined' => $now - 300, 'bot' => true),
	'104' => array('name' => 'Unknown',           'joined' => $now - 400),   /* no roles key at all */
));
$m = visitor_missing($cache);
ok($m['ok'], 'visitor_missing() refused a perfectly good roster: ' . $m['error']);
$ids = array_map(function ($r) { return $r['id']; }, $m['rows']);
ok(in_array('100', $ids, true) && in_array('101', $ids, true),
   'a member holding no roles was not picked up, which is the entire point');
ok(!in_array('102', $ids, true), 'a member who HOLDS a role was swept up with the roleless');
ok(!in_array('103', $ids, true),
   'A BOT WAS INCLUDED. A bulk grant would hand the Visitor role to every application in '
 . 'the server');
ok(!in_array('104', $ids, true),
   'a member the roster knows NOTHING about was read as holding nothing -- null is not an '
 . 'empty list, and reading it as one is how the whole server gets a role');
ok($m['rows'][0]['id'] === '101',
   'the list is not newest first, and an influx is the case this exists for');
ok($m['rows'][0]['name'] === 'NewTwo', 'the name is not carried through, so the page shows ids');

echo "\n-- 2. a roster it cannot trust --\n";

$r = visitor_missing(vs_cache(array('1' => array('roles' => array())), 1));
ok(!$r['ok'] && $r['rows'] === array(),
   'A ROSTER FROM BEFORE THE BOT FLAG WAS ACCEPTED. It cannot tell an application from a '
 . 'member, and the answer to that is a refresh, not a guess');
ok(stripos($r['error'], 'bot') !== false, 'the refusal does not say what is wrong with it');

$r = visitor_missing(null);
ok(!$r['ok'] && $r['rows'] === array(), 'no roster at all produced a list to act on');
$noroles = vs_cache(array('1' => array('name' => 'x')));
unset($noroles['roles']);
$r = visitor_missing($noroles);
ok(!$r['ok'], 'a roster with no roles section at all was accepted, which reads as "nobody '
 . 'holds anything" and grants to the entire server');

echo "\n-- 3. the grant --\n";

$GLOBALS['vs_calls'] = array();
$rows = $m['rows'];
$s = visitor_sweep($rows, '555', '944002913443938306');
ok($s['granted'] === 2 && $s['failed'] === 0 && $s['left'] === 0,
   'the sweep reported ' . $s['granted'] . ' granted / ' . $s['failed'] . ' failed / '
 . $s['left'] . ' left for two roleless members');
ok(count($GLOBALS['vs_calls']) === 2, 'the sweep made ' . count($GLOBALS['vs_calls'])
 . ' Discord calls for two members');
ok($GLOBALS['vs_calls'][0][1] === '555', 'the sweep granted the wrong role id');
ok($GLOBALS['vs_calls'][0][2] === '',
   'the sweep sent a delete action -- that would REMOVE the role it is meant to add');
ok($GLOBALS['vs_calls'][0][3] === '944002913443938306', 'the sweep used the wrong guild');

/* THE CAP, which is what stops one page load sitting there for a minute. */
$GLOBALS['vs_calls'] = array();
$many = array();
for ($i = 0; $i < 10; $i++) $many[] = array('id' => (string)(200 + $i), 'name' => '', 'joined' => 0);
$s = visitor_sweep($many, '555', '1', 4);
ok($s['granted'] === 4 && $s['left'] === 6,
   'the cap did not hold: ' . $s['granted'] . ' granted, ' . $s['left'] . ' reported left');
ok(count($GLOBALS['vs_calls']) === 4,
   'the cap counted right but still made ' . count($GLOBALS['vs_calls']) . ' calls');

/* A FAILURE IS COUNTED, NOT SWALLOWED. assignRole() returns false for a
   long rate limit, and a run that silently reports success is worse than
   one that reports nothing. */
$GLOBALS['vs_calls'] = array();
$GLOBALS['vs_fail'] = array('201' => true);
$s = visitor_sweep($many, '555', '1', 4);
ok($s['granted'] === 3 && $s['failed'] === 1,
   'a refused grant was counted as ' . $s['granted'] . ' granted / ' . $s['failed'] . ' failed');
ok(!in_array('201', $s['ids'], true), 'a member who was NOT granted the role is listed as granted');
$GLOBALS['vs_fail'] = array();

/* No role configured: do nothing at all rather than call Discord with ''. */
$GLOBALS['vs_calls'] = array();
$s = visitor_sweep($rows, '', '1');
ok(count($GLOBALS['vs_calls']) === 0 && $s['granted'] === 0,
   'with no Visitor role configured the sweep still called Discord, with an empty role id');
ok($s['left'] === count($rows), 'the people it could not help are not reported as still to do');

echo "\n-- 4. the front-door fallback --\n";

/*
 * THE DECISION, every branch. join.php's skj_member() returns an array for
 * "in the server", false for a definite 404 and null for "could not tell",
 * and those three must not collapse into two anywhere.
 */
ok(visitor_decide(array('roles' => array())) === 'grant',
   'a member holding nothing is not offered the role, which is the entire fallback');
ok(visitor_decide(array('roles' => array('123'))) === 'has',
   'a member who already holds a role would be granted Visitor again -- that undoes the '
 . 'swap at the end of the quiz and hands a Candidate their Visitor role back');
ok(visitor_decide(false) === 'outside',
   'somebody who is not in the server at all is treated as a member to be fixed up');
ok(visitor_decide(null) === 'unknown',
   'A LOOKUP THAT FAILED WAS TREATED AS AN ANSWER. Rate limits are exactly what a rush '
 . 'produces, and acting on one is how everybody gets a role or nobody does');
ok(visitor_decide(array('user' => array('id' => '1'))) === 'unknown',
   'a member object with no roles key read as an EMPTY role list -- the two cannot share '
 . 'an answer');

/* visitor_ensure(), driven against a session. */
$GLOBALS['vs_calls'] = array();
$sess = array('userData' => array('discord_id' => '900', 'roles' => array()));
$r = visitor_ensure('900', array('roles' => array()), '555', '1', $sess);
ok($r === 'grant', "visitor_ensure() answered '$r' for a member holding nothing");
ok(count($GLOBALS['vs_calls']) === 1 && $GLOBALS['vs_calls'][0][1] === '555',
   'the Visitor role was not granted at the front door');
ok(in_array('555', $sess['userData']['roles'], true),
   'THE SESSION WAS NOT TOLD. sk_gate_bounce() reads the session and nothing re-reads it '
 . 'until the next login, so the site would keep bouncing somebody who now holds the role');
ok(!empty($sess['userData']['roles_known']),
   'the session is still marked unreadable after a role was granted through it');
ok(!empty($sess['skj_visitor_checked']), 'the check is not recorded, so it runs on every load');

/* ONCE PER SESSION. */
$GLOBALS['vs_calls'] = array();
$r = visitor_ensure('900', array('roles' => array()), '555', '1', $sess);
ok($r === 'done' && count($GLOBALS['vs_calls']) === 0,
   'the fallback asked Discord again on the next page load of the same session');

/* AN UNKNOWN ANSWER LEAVES IT OPEN -- no flag, no grant, try again later. */
$GLOBALS['vs_calls'] = array();
$s2 = array('userData' => array('discord_id' => '901', 'roles' => array()));
$r = visitor_ensure('901', null, '555', '1', $s2);
ok($r === 'unknown' && count($GLOBALS['vs_calls']) === 0, 'a failed lookup still granted a role');
ok(empty($s2['skj_visitor_checked']),
   'a rate limit marked them checked FOREVER, so the one load that could have fixed them '
 . 'is the one that gave up');

/* A MEMBER WHO ALREADY HAS ROLES IS LEFT ALONE, but is not asked about again. */
$GLOBALS['vs_calls'] = array();
$s3 = array('userData' => array('discord_id' => '902', 'roles' => array('999')));
$r = visitor_ensure('902', array('roles' => array('999')), '555', '1', $s3);
ok($r === 'has' && count($GLOBALS['vs_calls']) === 0, 'an existing member was granted Visitor');
ok(!empty($s3['skj_visitor_checked']), 'a definite answer was not recorded');

/*
 * "TRAPPED HERE". A Candidate whose SESSION still holds the empty roles
 * list it was given at login: join.php tells them they are already in, the
 * Launchpad button goes through sk_gate_bounce(), and the empty session
 * sends them straight back to join.php. We have just asked Discord what
 * they hold -- not using the answer is what closed the loop.
 */
$GLOBALS['vs_calls'] = array();
$trapped = array('userData' => array('discord_id' => '905', 'roles' => array(), 'roles_known' => true));
$r = visitor_ensure('905', array('roles' => array('candidate-role')), '555', '1', $trapped);
ok($r === 'has', "a Candidate was read as '$r'");
ok(in_array('candidate-role', $trapped['userData']['roles'], true),
   'THE SESSION STILL HOLDS NOTHING for a member Discord says holds a role. This is the '
 . '"Trapped here" loop: the front door says you are already in, and the Launchpad sends '
 . 'you back to the front door');
ok(count($GLOBALS['vs_calls']) === 0,
   'confirming an existing role made a Discord call -- it is in the member object already');

/* MERGED, NOT REPLACED: the session list spans four guilds and this is one. */
$multi = array('userData' => array('discord_id' => '906', 'roles' => array('ritual-role')));
visitor_ensure('906', array('roles' => array('skulliance-role')), '555', '1', $multi);
ok(in_array('ritual-role', $multi['userData']['roles'], true),
   'a role from ANOTHER GUILD was stripped out of the session by the front door -- the '
 . 'session list is the union of four guilds and this answer covers one');
ok(in_array('skulliance-role', $multi['userData']['roles'], true),
   'the role we just confirmed was not added');

/* A REFUSED GRANT IS NOT RECORDED AS SUCCESS. */
$GLOBALS['vs_fail'] = array('903' => true);
$s4 = array('userData' => array('discord_id' => '903', 'roles' => array()));
$r = visitor_ensure('903', array('roles' => array()), '555', '1', $s4);
ok($r === 'unknown' && empty($s4['skj_visitor_checked']),
   'a grant Discord refused was recorded as done, so it is never retried');
ok(!in_array('555', $s4['userData']['roles'], true),
   'the session claims a role that was never actually granted');
$GLOBALS['vs_fail'] = array();

/* No role configured: do nothing, say nothing happened. */
$s5 = array('userData' => array('roles' => array()));
ok(visitor_ensure('904', array('roles' => array()), '', '1', $s5) === 'unknown',
   'with no Visitor role configured the fallback still reported a decision');

echo "\n-- 5. join.php uses it, and uses its own lookup --\n";
$j = file_get_contents(__DIR__ . '/join.php');
ok(strpos($j, 'visitor_ensure(') !== false,
   'join.php does not call the fallback, so none of the above reaches anybody');
ok(preg_match('~visitor_ensure\([^;]*\$skj_member~s', $j),
   'join.php fetches the member a SECOND time for this -- one more request per page view, '
 . 'and a second place for the three-way in/out/unknown distinction to drift');
ok(substr_count($j, 'curl_init') === 1,
   'join.php has more than one Discord fetcher in it now');

echo "\n-- 6. the page --\n";
$src = file_get_contents(__DIR__ . '/admin-visitors.php');
ok(strpos($src, 'admin_require()') !== false, 'admin-visitors.php is not behind admin_require()');
ok(preg_match('~REQUEST_METHOD.{0,80}POST~s', $src),
   'the grant is not POST-only, so opening the page fires it and so does a browser prefetch');
ok(strpos($src, '303') !== false,
   'the page does not redirect after the POST, so a reload replays the grant');
ok(stripos($src, 'Server Settings') !== false,
   'the page never mentions the fix that removes the need for it -- Discord can assign a '
 . 'role to every new member itself, with no bot to keep alive');
ok(substr_count($src, 'htmlspecialchars') >= 4,
   'names come from Discord and are rendered unescaped');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
