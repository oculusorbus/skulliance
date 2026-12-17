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
ok(preg_match('~\$theme_id\s*=\s*\(isset\(\$core_projects\[\$faction_id\]\)\s*&&\s*\$faction_id\s*!==\s*7\)~', $rl),
   'the theme is no longer derived from the posted faction');
ok(strpos($rl, 'createRealm($conn, $_POST[\'realm\'], $faction_id, $theme_id)') !== false,
   'the theme is not handed to createRealm(), so the realm is written with one theme and '
 . 'corrected afterwards -- a window where it exists wearing neither');

echo "\n-- and only a real faction counts --\n";
/*
 * The guard is a whitelist, not a cast. A posted project id that is NOT on
 * the faction list points the realm at images/themes/<id>.jpg, which for a
 * number nobody offers is simply not there -- and 15 is a live example: it
 * is the one id in the range with no art on the server.
 */
ok(strpos($rl, '$faction_id !== 7') !== false,
   '7 is accepted as a faction theme, and 7 is the HOUSE theme -- realms-onboarding.php '
 . 'unsets it from the faction list precisely because nobody joins it');
ok(strpos($rl, 'getProjects($conn, "core")') !== false,
   'the faction is validated against something other than the core project list, which is '
 . 'the list the member was actually offered');
ok(strpos($rl, 'getProjects($conn, "partner")') === false
   || strpos($rl, '$partner_projects') === false,
   'partner projects are still in play for the starting theme, and no member can pick one '
 . 'as their faction');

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

echo "\n-- changing it later still works --\n";
/* The complaint was about the DEFAULT, not the choice: an owner who wants
   a different banner must still be able to set one. */
ok(strpos($rl, 'updateRealmTheme($conn, $realm_id, $_POST[\'filterby\'])') !== false,
   'the theme picker is gone, so the starting theme is now the only one an owner can ever '
 . 'have');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
