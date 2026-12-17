<?php
/**
 * realms-faction-theme-harness.php -- a new realm wears its own faction.
 *
 * REPORTED: "when a user establishes a realm and selects a faction, the
 * theme should match the faction, not be random."
 *
 * It was worse than random in one direction and not random at all in
 * another. createRealm() hardcoded theme_id 7 -- the HOUSE theme, which is
 * not a faction anybody can join and is explicitly unset from the faction
 * list in realms-onboarding.php -- and realms.php then overwrote it with
 * array_rand() across every core AND partner project. So the member picked
 * a faction, and the realm came out carrying somebody else's banner, often
 * a partner project they had no connection to.
 *
 * theme_id and project_id are BOTH project ids, and the realm's picture is
 * images/themes/<theme_id>.jpg, so matching them is the entire fix.
 *
 * WHAT IS CHECKED HERE is the mapping and its guards, because the failure
 * is silent: a realm with the wrong banner looks exactly like a realm with
 * the right one unless you know which faction its owner chose.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

$rl = harness_strip_comments((string)@file_get_contents(__DIR__ . '/realms.php'));
$db = harness_strip_comments((string)@file_get_contents(__DIR__ . '/db.php'));
ok($rl !== '' && $db !== '', 'realms.php or db.php could not be read');

echo "-- the theme is the faction --\n";
ok(strpos($rl, 'array_rand($all_projects, 1)') === false,
   'the starting theme is still drawn at random across every project, so the faction the '
 . 'member chose has no bearing on the banner they get');
ok(strpos($rl, 'createRealm($conn, $_POST[\'realm\'], $faction_id, $theme_id)') !== false,
   'the theme is not handed to createRealm(), so the realm is written with one theme and '
 . 'corrected afterwards -- a window where it exists wearing neither');

/*
 * THE MAPPING IS RUN, NOT MATCHED. The first version of this file asserted
 * the shape of the expression with a regex, which passed happily while the
 * expression was WRONG -- it validated against core projects only, and the
 * picker offers partners too, so every partner faction produced the house
 * theme. A regex cannot see that; an id put in one end and a theme out the
 * other can.
 */
$at = strpos($rl, '$faction_ids = realmFactionIds($conn);');
$to = strpos($rl, 'createRealm(', $at === false ? 0 : $at);
$map = ($at === false || $to === false) ? '' : substr($rl, $at, $to - $at);
ok($map !== '', 'the faction-to-theme mapping could not be found, so nothing below ran '
 . 'against the code realms.php uses');

/*
 * ONLY THE DATABASE IS STUBBED. The first version of this stubbed
 * realmFactionIds() itself, and mutation caught it: dropping partners from
 * the union inside the real function changed nothing, because the real
 * function was never running. getProjects() is the only thing replaced
 * here, mirroring the WHERE clauses db.php actually uses -- core is
 * id <= 7, partner is id > 7 excluding 15, and 15 is excluded because it is
 * the one id with no artwork on the server.
 */
function getProjects($conn, $type = "") {
	$out = array();
	for ($i = 1; $i <= 20; $i++) {
		if ($type === 'core'    && $i > 7) continue;
		if ($type === 'partner' && ($i <= 7 || $i === 15)) continue;
		$out[$i] = array('name' => 'P' . $i);
	}
	return $out;
}
foreach (array('function realmFactions(', 'function realmFactionIds(') as $needle) {
	$a = strpos($db, $needle);
	$b = $a === false ? false : strpos($db, "\n}", $a);
	ok($a !== false && $b !== false, trim($needle, '(') . ' could not be lifted from db.php');
	if ($a !== false && $b !== false) eval(substr($db, $a, $b - $a + 2));
}

/* The real lines. 6 is a core faction, 12 a partner, 15 the id with no art. */
$theme_for = function ($posted) use ($map) {
	$conn = null;
	$_POST = array('faction' => $posted);
	$theme_id = null; $faction_id = null;
	eval($map);
	return $theme_id;
};

ok(count(realmFactionIds(null)) === 18,
   'the faction list holds ' . count(realmFactionIds(null)) . ' projects, not the 18 the '
 . 'picker offers (1-6 core, 8-20 partner less 15)');
ok(!isset(realmFactionIds(null)[7]) && !isset(realmFactionIds(null)[15]),
   'the house theme or the id with no artwork is in the list a realm can be founded under');

ok($theme_for('6') === 6, 'a core faction does not produce its own theme');
ok($theme_for('12') === 12,
   'A PARTNER FACTION FALLS BACK TO THE HOUSE THEME. The picker offers partners in the '
 . 'same select as core projects, so this is an ordinary choice, and it was the reported '
 . 'bug: two realms in a row came out wearing theme 7');
ok($theme_for('20') === 20, 'another partner faction does not produce its own theme');

echo "\n-- and only a real faction counts --\n";
/*
 * The guard is a whitelist, not a cast. A posted project id that is NOT on
 * the faction list points the realm at images/themes/<id>.jpg, which for a
 * number nobody offers is simply not there -- and 15 is a live example: it
 * is the one id in the range with no art on the server.
 */
ok($theme_for('7') === 7,
   '7 came through as a faction theme. It is the HOUSE theme and the picker never offers '
 . 'it, so it must only ever be the fallback');
ok($theme_for('15') === 7,
   '15 was accepted, and it is the one id in the range with NO images/themes/15.jpg -- '
 . 'the realm would wear a broken image');
ok($theme_for('999') === 7, 'a project id nobody was offered was accepted');
ok($theme_for('') === 7 && $theme_for('nonsense') === 7,
   'a non-numeric faction was accepted, and (int) makes it 0');
ok(strpos($rl, 'realmFactionIds($conn)') !== false,
   'the faction is validated against something other than the list the picker renders '
 . 'from -- two lists is what caused this');

echo "\n-- createRealm stopped trusting its input --\n";
$cr = $db;
$at = strpos($cr, 'function createRealm(');
$fn = $at === false ? '' : substr($cr, $at, 900);
ok($fn !== '', 'createRealm() could not be found');
ok(strpos($fn, '$faction  = (int)$faction;') !== false,
   'createRealm() interpolates the posted faction into its INSERT without casting it');
ok(strpos($fn, '$theme_id = (int)$theme_id;') !== false,
   'createRealm() does not cast the theme id either');
ok(preg_match("~VALUES \\('\"\\.mysqli_real_escape_string~", $fn),
   'the realm name is no longer escaped on the way in');
ok(strpos($fn, "'7')\";") === false,
   'createRealm() still hardcodes the house theme, so the caller cannot decide');
ok(preg_match('~function createRealm\(\$conn, \$realm, \$faction, \$theme_id = 7\)~', $fn),
   'createRealm() does not take a theme, or its fallback is no longer the house theme');

echo "\n-- one list, rendered and validated from the same call --\n";
$ro = harness_strip_comments((string)@file_get_contents(__DIR__ . '/realms-onboarding.php'));
ok(strpos($ro, 'realmFactions($conn)') !== false,
   'the picker builds its own faction list again, which is exactly how it came to offer '
 . 'partners that the validator then refused');
ok(strpos($ro, "getProjects(\$conn, 'partner')") === false
   && strpos($ro, "getProjects(\$conn, 'core')") === false,
   'realms-onboarding.php still calls getProjects() directly, so there are two lists '
 . 'again and they can drift apart the same way');
ok(strpos($ro, 'unset($ro_core_factions[7])') === false,
   'the picker drops 7 itself as well -- it is dropped in realmFactions(), and doing it '
 . 'twice means one of them can stop');
$fl = harness_strip_comments((string)@file_get_contents(__DIR__ . '/db.php'));
ok(preg_match('~function realmFactions\(~', $fl) && preg_match('~function realmFactionIds\(~', $fl),
   'realmFactions()/realmFactionIds() are not in db.php');
ok(preg_match('~function realmFactions\(.{0,400}unset\(\$core\[7\]\)~s', $fl),
   'realmFactions() no longer drops the house theme, so 7 becomes a pickable faction');

echo "\n-- changing it later still works --\n";
/* The complaint was about the DEFAULT, not the choice: an owner who wants
   a different banner must still be able to set one. */
ok(strpos($rl, 'updateRealmTheme($conn, $realm_id, $_POST[\'filterby\'])') !== false,
   'the theme picker is gone, so the starting theme is now the only one an owner can ever '
 . 'have');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
