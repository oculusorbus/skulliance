<?php
/**
 * verify-window-harness.php -- roles are not reconciled from a table the
 * verifier has just emptied.
 *
 * THE BUG. The nightly cron calls removeUsers(), which sets nfts.user_id = 0
 * for everyone about to be re-verified, then puts it back one wallet at a
 * time over the whole pass. skulliance.php reads that same table on every
 * my-nfts.php and dashboard.php load through verifyMembershipNFTs() and
 * DELETES any Discord role the answer does not justify. A player loading
 * either page mid-pass lost every membership role, from a reading of a
 * table that was empty because we emptied it -- reported at 2:49am as
 * having to re-verify to get back into Discord.
 *
 * Nothing about it is visible afterwards: ownership comes back minutes
 * later and only the roles are missing.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/verify-window.php';

echo "-- when a pass counts as open --\n";
$now = 1800000000;
ok(skl_verify_window_is_open(0, $now) === false, 'no marker is not a pass');
ok(skl_verify_window_is_open($now - 5, $now) === true, 'a pass that started five seconds ago is open');
ok(skl_verify_window_is_open($now - 60 * 40, $now) === true,
   'a pass forty minutes in is open -- a full night of wallets takes longer than a moment');
/*
 * AND IT EXPIRES. A pass that dies between opening the window and closing
 * it must not switch role removal off for good; that failure is silent and
 * permanent, where the one it protects against is nightly and recoverable.
 */
ok(skl_verify_window_is_open($now - SKL_VERIFY_WINDOW_MAX - 1, $now) === false,
   'a marker older than the cap still suppresses roles, so a crashed pass disables '
 . 'reconciliation for good');
ok(SKL_VERIFY_WINDOW_MAX >= 3600 && SKL_VERIFY_WINDOW_MAX <= 6 * 3600,
   'the cap is not between an hour and six (' . SKL_VERIFY_WINDOW_MAX . 's)');
/* Of the two ways to read a clock that disagrees, only one strips roles. */
ok(skl_verify_window_is_open($now + 30, $now) === true,
   'a marker from the future reads as expired, which is the reading that costs '
 . 'somebody their roles');

echo "\n-- the marker round-trips --\n";
@unlink(skl_verify_window_path());
ok(skl_verify_window_active() === false, 'with no marker a pass is reported as running');
ok(skl_verify_window_open() === true, 'the marker cannot be written -- dhcrenders/ is not writable?');
ok(skl_verify_window_active() === true, 'the marker was written and is not seen');
skl_verify_window_close();
ok(skl_verify_window_active() === false, 'closing the window leaves it open');
/* A file somebody truncated still means a pass wrote it. */
@file_put_contents(skl_verify_window_path(), '');
ok(skl_verify_window_active() === true,
   'an empty marker is ignored, so a half-written one would strip roles mid-pass');
@unlink(skl_verify_window_path());

echo "\n-- both halves are wired up --\n";
$sk = harness_strip_comments(file_get_contents(__DIR__ . '/skulliance.php'));
/*
 * The guard has to be on the SAME condition as the role block, not merely
 * present in the file: a check somewhere above that does not gate this
 * branch reads exactly like one that does.
 */
ok(preg_match('~if\(sizeof\(getAddressesDiscord\(\$conn\)\) != 0 && !skl_verify_window_active\(\)~', $sk),
   'the role block is no longer gated on the window, so a page load mid-pass strips roles again');
ok(strpos($sk, "require_once __DIR__ . '/lib/verify-window.php';") !== false,
   'skulliance.php does not load the library whose function it calls');

/* Every pass that clears ownership has to say so, and say when it stops. */
$passes = array('verify.php', 'verify-xrpl.php', 'verify-solana.php', 'verify-polygon.php');
foreach ($passes as $f) {
	$src = harness_strip_comments(file_get_contents(__DIR__ . '/' . $f));
	if (strpos($src, 'removeUsers(') === false) continue;      /* not a clearing pass */
	ok(strpos($src, 'skl_verify_window_open()') !== false,
	   $f . ' clears ownership without opening the window, so roles are decided from '
	 . 'its empty table');
	ok(strpos($src, 'skl_verify_window_close()') !== false,
	   $f . ' never closes the window, so roles stay frozen until the cap expires');
	/* OPEN BEFORE THE CLEAR, which is the whole ordering: a window opened
	   after removeUsers() leaves exactly the gap it exists to cover. */
	ok(strpos($src, 'skl_verify_window_open()') < strpos($src, 'removeUsers('),
	   $f . ' opens the window AFTER it clears ownership, which leaves the gap open');
}

echo "\n-- the interactive clear too --\n";
/*
 * THE WALLET CONNECT HAS THE SAME HAZARD AND FIRES WHILE SOMEBODY WATCHES.
 * removeUser() zeroes one person's rows for one chain and verifyNFTs()
 * restores them; a connect is slow enough that an impatient refresh lands
 * inside it, and that refresh is a second request reading what the first
 * has just cleared.
 *
 * Guarded INSIDE removeUser(), not at the call sites: there are six of
 * them across five files and the next one will not remember.
 */
$db = harness_strip_comments(file_get_contents(__DIR__ . '/db.php'));
$ru = substr($db, strpos($db, 'function removeUser($conn'), 600);
ok(strpos($ru, 'skl_verify_window_open()') !== false,
   'removeUser() clears ownership without opening the window, so a refresh during a '
 . 'wallet connect can still strip roles');
ok(strpos($ru, 'skl_verify_window_open()') < strpos($ru, 'UPDATE nfts'),
   'removeUser() opens the window after its own UPDATE, which leaves the gap open');
ok(strpos($ru, "require_once __DIR__ . '/lib/verify-window.php';") !== false,
   'removeUser() calls into the library without loading it');
/*
 * AND THE CALL SITES THAT RESTORE IMMEDIATELY LET GO IMMEDIATELY. Without
 * this the window lasts the rest of the request -- harmless, but it means
 * the page that just connected a wallet cannot reconcile the roles it
 * exists to grant.
 */
foreach (array('wallet-ajax.php', 'skulliance.php') as $f) {
	$src = harness_strip_comments(file_get_contents(__DIR__ . '/' . $f));
	if (strpos($src, 'removeUser($conn') === false) continue;
	ok(substr_count($src, 'skl_verify_window_close()') >= substr_count($src, 'verifyNFTs($conn'),
	   $f . ' restores ownership ' . substr_count($src, 'verifyNFTs($conn') . ' time(s) and closes '
	 . 'the window ' . substr_count($src, 'skl_verify_window_close()') . ', so one path holds it '
	 . 'for the rest of the request');
}
/* The shutdown close is what covers a restore that throws. */
$lib = harness_strip_comments(file_get_contents(__DIR__ . '/lib/verify-window.php'));
ok(strpos($lib, "register_shutdown_function('skl_verify_window_close')") !== false,
   'nothing closes the window when a request dies mid-restore, leaving it to the cap');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
