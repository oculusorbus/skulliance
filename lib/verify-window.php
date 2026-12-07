<?php
/**
 * lib/verify-window.php -- "a verification pass is rewriting ownership".
 *
 * THE BUG THIS EXISTS FOR, reported by a player at 2:49am: "For some reason
 * I had to verify again to get in the discord."
 *
 * The nightly cron calls removeUsers(), which sets nfts.user_id = 0 for
 * EVERYONE about to be re-verified, and then relies on verifyNFTs() putting
 * it all back -- one Koios round trip per wallet, across every active
 * holder. For the length of that pass, a player who has not been reached
 * yet owns nothing as far as the database is concerned.
 *
 * And skulliance.php, on every my-nfts.php and dashboard.php load, reads
 * exactly that table through verifyMembershipNFTs() and DELETES any Discord
 * role the answer does not justify. So loading either page while the pass
 * is running strips every membership role the player has, from a reading of
 * an empty table that is empty because we emptied it.
 *
 * Nothing about it looks like a fault afterwards: ownership is restored
 * minutes later, the page then looks correct, and the roles are simply
 * gone.
 *
 * WHAT THIS DOES. The pass marks itself open before it clears anything and
 * closed once ownership is back. While it is open, skulliance.php leaves
 * roles alone -- it does not add either, since the same empty read is what
 * would be deciding. The next page load after the pass reconciles normally,
 * so a player who genuinely sold up is still caught, just not at 3am.
 *
 * A FILE, NOT A TABLE. It needs no migration, it is one stat() on a path
 * the platform already writes to, and the cron and the web SAPI share a
 * filesystem but not much else. dhcrenders/ is the repo's established
 * writable, gitignored directory -- dhc-ranks.php caches there for the same
 * reason.
 *
 * AND IT EXPIRES. A pass that dies between opening the window and closing
 * it must not switch role removal off for good; after SKL_VERIFY_WINDOW_MAX
 * the marker is ignored whatever it says. Three hours is far longer than a
 * pass takes and far shorter than a night.
 */

if (!defined('SKL_VERIFY_WINDOW_MAX')) define('SKL_VERIFY_WINDOW_MAX', 10800);  /* 3h */

function skl_verify_window_path() {
	return dirname(__DIR__) . '/dhcrenders/verify-pass.open';
}

/**
 * Is a pass that started at $started still open at $now?
 *
 * Pure, so the harness can put every case through it -- including the ones
 * that need a clock that has gone backwards -- without a disk or a cron.
 */
function skl_verify_window_is_open($started, $now, $max = SKL_VERIFY_WINDOW_MAX) {
	$started = (int)$started; $now = (int)$now; $max = (int)$max;
	if ($started <= 0) return false;
	/*
	 * A MARKER FROM THE FUTURE READS AS OPEN, which is the answer that does
	 * not cost anybody their roles -- and it falls out of the subtraction
	 * rather than needing a branch: a negative age is below any cap. An
	 * explicit `if ($now <= $started) return true;` was here and the
	 * harness could not tell it from its own absence, which is the
	 * definition of a line that is not doing anything. The assertion
	 * stays, because the BEHAVIOUR matters however it is arrived at.
	 *
	 * It still self-heals: however far ahead the marker is stamped, $now
	 * catches up and the age goes past the cap.
	 */
	return ($now - $started) < $max;
}

/** Called by the cron before it clears a single row. */
function skl_verify_window_open() {
	$p = skl_verify_window_path();
	@mkdir(dirname($p), 0775, true);
	$ok = @file_put_contents($p, (string)time(), LOCK_EX);
	/* A pass that fatals still has to let go. The expiry above is the
	   backstop for a process that dies without unwinding at all. */
	if ($ok !== false) register_shutdown_function('skl_verify_window_close');
	return $ok !== false;
}

/** Called once ownership has been written back. Safe to call twice. */
function skl_verify_window_close() {
	@unlink(skl_verify_window_path());
}

/**
 * Should a page leave Discord roles alone right now?
 *
 * Deliberately fails OPEN in the direction of doing nothing: an unreadable
 * marker is treated as no pass running, because the alternative is a
 * platform that never reconciles a role again and nobody noticing.
 */
function skl_verify_window_active() {
	$p = skl_verify_window_path();
	$raw = @file_get_contents($p);
	if ($raw === false) return false;
	$started = (int)trim($raw);
	/* An empty or junk file still means SOMETHING wrote it; fall back to
	   the mtime rather than ignoring it. */
	if ($started <= 0) $started = (int)@filemtime($p);
	return skl_verify_window_is_open($started, time());
}
