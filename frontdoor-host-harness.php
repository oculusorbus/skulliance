<?php
/**
 * frontdoor-host-harness.php -- one host, and one question about being
 * signed in.
 *
 * TWO FAULTS THAT COMBINED INTO ONE LOOP, both reported within minutes of
 * each other by members arriving from the PERPs mint:
 *
 *   "how to stake? this onboarding is so confusing, it keeps taking me
 *    back here"
 *   "Continue to your dashboard, click it and it brings me to discord
 *    screen that says open app, that brings me here"
 *
 * 1. TWO HOSTS, ONE COOKIE. www.skulliance.io and skulliance.io are
 *    separate origins and the login cookie is host-only -- it carries no
 *    domain, so a session made on one is invisible on the other. The OAuth
 *    redirect_uri registered with Discord is the BARE host, and the mint
 *    was promoted with a www link, so every new arrival signed in on www,
 *    was returned to bare, and was signed out again the moment they went
 *    back to the link they came from.
 *
 * 2. THE HOMEPAGE AND THE GATE ASKED DIFFERENT QUESTIONS. index.php tested
 *    userData.user_id; skulliance.php tests `logged_in`. A session with the
 *    first and not the second was shown "Continue to your dashboard" and
 *    bounced on pressing it -- a button offered to somebody it could not
 *    work for.
 *
 * Neither is visible from a passing page, and the second is invisible even
 * to a browser that happens to have a healthy session.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

echo "-- the homepage asks what the gate asks --\n";
$ix = harness_strip_comments((string)@file_get_contents(__DIR__ . '/index.php'));
ok($ix !== '', 'index.php could not be read');
ok(preg_match('~\$ix_signed_in\s*=\s*isset\(\$_SESSION\[.logged_in.\]\)~', $ix),
   'index.php decides "signed in" without checking `logged_in`, which is the key the login '
 . 'gate actually requires -- it will offer Continue to somebody the gate then bounces');
ok(strpos($ix, "!empty(\$_SESSION['userData']['user_id'])") !== false,
   'index.php no longer requires a user id, so a half-restored session gets a dashboard link');
/* The restore must MERGE. A bare assignment wiped whole sessions, which
   skulliance.php records at length. */
ok(strpos($ix, 'array_merge((array)$_SESSION, $ix_restore)') !== false,
   'index.php restores the SessionCookie by assignment rather than merging, which wipes '
 . 'every other key the session was holding');
ok(strpos($ix, 'is_array($ix_restore)') !== false,
   'index.php merges the SessionCookie without checking it decoded, so a stale or tampered '
 . 'cookie nulls the session');

/* The gate's own side of the agreement, so a change there fails here too. */
$sk = harness_strip_comments((string)@file_get_contents(__DIR__ . '/skulliance.php'));
ok(strpos($sk, "if(!isset(\$_SESSION['logged_in'])){") !== false,
   'the login gate no longer keys on `logged_in`, so index.php is now testing the wrong '
 . 'thing again -- the two have to move together');

echo "\n-- one host, and it is the one Discord was told about --\n";
$ht = (string)@file_get_contents(__DIR__ . '/.htaccess');
ok($ht !== '', '.htaccess could not be read');
ok(preg_match('~RewriteCond\s+%\{HTTP_HOST\}\s+\^www\\\\\.skulliance\\\\\.io\$~i', $ht),
   'nothing sends www to the bare host, so a visitor who arrives on the promoted www link '
 . 'signs in on one origin and browses on another');
ok(preg_match('~RewriteRule\s+\^\(\.\*\)\$\s+https://skulliance\.io/staking/\$1~', $ht),
   'the canonical redirect does not target https://skulliance.io/staking/');
/* THE DIRECTION IS NOT ARBITRARY: it has to match the redirect_uri Discord
   already has registered, or the OAuth round trip breaks for everybody. */
$ix_raw = (string)@file_get_contents(__DIR__ . '/index.php');
ok(preg_match('~redirect_uri=https%3A%2F%2Fskulliance\.io%2Fstaking%2Fprocess-oauth\.php~', $ix_raw),
   'the OAuth redirect_uri is not the bare host any more, so the canonical redirect now '
 . 'points away from the host Discord returns people to');
/* 302 while the direction is still a decision. A 301 is cached forever and
   cannot be taken back. */
ok(strpos($ht, '[R=302,L,QSA]') !== false,
   'the host redirect is permanent (301) -- browsers cache that forever, so choosing www '
 . 'later would be unfixable for everyone who has already visited');
ok(strpos($ht, '<IfModule mod_rewrite.c>') !== false,
   'the rewrite is not guarded by IfModule, so a host without mod_rewrite 500s on every '
 . 'request instead of simply not redirecting');

echo "\n-- and process-oauth stays on whichever host it finished on --\n";
$po = harness_strip_comments((string)@file_get_contents(__DIR__ . '/process-oauth.php'));
ok(!preg_match('~header\(.location:\s*https?://~i', $po),
   'process-oauth.php redirects to an absolute URL, which pins everybody to one host '
 . 'regardless of where they started and defeats the point of the canonical redirect');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
