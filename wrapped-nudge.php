<?php
/**
 * wrapped-nudge.php -- send a player to their Yearly Recap, once.
 *
 * A recap nobody opens is a recap nobody has. This takes a player who
 * has not seen theirs and puts them in front of it the first time
 * they land on a page after signing in. Once. After that it is in the
 * menu under Stats, and the closing card says so.
 *
 * WHY ITS OWN FILE. The hook lives in skulliance.php, which is
 * included by a hundred and five ajax endpoints as well as by every
 * page. Pulling lib/wrapped-lib.php in there would parse the whole
 * collector library on every one of those requests to answer a
 * question that is almost always "no". This file has no dependencies
 * and the expensive part never runs unless every guard has passed.
 *
 * WHAT IT MUST NEVER DO, in rough order of how badly it would go:
 *
 *   Interrupt a game. Several games are standalone pages that hold
 *   live state in the session -- a redirect mid-run loses it. They
 *   are on the deny list below.
 *
 *   Answer an ajax call with a 302. The caller is expecting JSON and
 *   gets an HTML page, which breaks the feature silently.
 *
 *   Fire twice. Everything is gated on a session flag set BEFORE any
 *   of the work, so a failed write or a missing table cannot put a
 *   player in a redirect loop.
 *
 *   Send somebody to an empty recap. A player who did nothing this
 *   year gets no nudge.
 */

/*
 * HOW MUCH OF A YEAR IS WORTH INTERRUPTING SOMEBODY FOR.
 *
 * Days they showed up, not things they did: a first hour can produce
 * a lot of rows and still be a first hour. See the probe in
 * wrapped_nudge() for why this exists at all.
 */
if (!defined('WRAPPED_NUDGE_MIN_DAYS')) define('WRAPPED_NUDGE_MIN_DAYS', 7);

/**
 * HAS THIS PLAYER SEEN IT, and the two places that can answer.
 *
 * The durable answer is a row in `wrapped_seen`, which is created on
 * first use -- see wrapped_seen_table(). A row there means the PERSON
 * has seen it, on any device, in any session, forever.
 *
 * THE COOKIE IS THE FALLBACK AND IT IS NOT ENOUGH ON ITS OWN. It
 * answers per browser, so without the table a player who reads this
 * on a laptop and then signs in on their phone is sent to it again,
 * as is anyone who clears cookies. It is kept because it costs
 * nothing and covers the one case the table cannot: a database user
 * with no CREATE right.
 *
 * Checked cookie-first because it is free and the table costs a
 * query.
 */
function wrapped_seen_table($conn) {
	static $has = null;
	if ($has !== null) return $has;
	$r = @$conn->query("SHOW TABLES LIKE 'wrapped_seen'");
	if ($r && $r->num_rows > 0) return $has = true;
	/*
	 * IT CREATES ITSELF, and that is the difference between "seen" and
	 * "seen in this browser".
	 *
	 * The cookie alone answers per browser, so a player on their phone
	 * after reading it on a laptop -- or anyone who clears cookies --
	 * gets sent to it a second time. The table is the only thing that
	 * knows a PERSON has seen it, and leaving it behind a migration
	 * meant the weak answer was the one that shipped.
	 *
	 * Attempted once per request and never again once it exists. If
	 * the database user has no CREATE right this fails quietly and the
	 * cookie carries it, which is exactly where we were -- so this can
	 * only improve on that, never break it.
	 */
	@$conn->query("CREATE TABLE IF NOT EXISTS wrapped_seen (
	                 user_id  INT      NOT NULL,
	                 year     SMALLINT NOT NULL,
	                 seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	                 PRIMARY KEY (user_id, year)
	               )");
	$r = @$conn->query("SHOW TABLES LIKE 'wrapped_seen'");
	return $has = ($r && $r->num_rows > 0);
}

function wrapped_has_seen($conn, $uid, $year) {
	$ck = 'wr_seen_' . (int)$year;
	if (isset($_COOKIE[$ck])) return true;
	if (!wrapped_seen_table($conn)) return false;
	$r = @$conn->query("SELECT 1 FROM wrapped_seen
	                     WHERE user_id = " . (int)$uid . " AND year = " . (int)$year . " LIMIT 1");
	return ($r && $r->num_rows > 0);
}

/** Both stores, because either may be the one that answers next time. */
function wrapped_mark_seen($conn, $uid, $year) {
	/* A year, so the nudge comes back for next year's recap. Lax rather
	   than strict on purpose: this suppresses a greeting, it does not
	   protect anything. */
	@setcookie('wr_seen_' . (int)$year, '1',
	           array('expires' => time() + 31536000, 'path' => '/',
	                 'samesite' => 'Lax'));
	if (!wrapped_seen_table($conn)) return;
	@$conn->query("INSERT IGNORE INTO wrapped_seen (user_id, year)
	               VALUES (" . (int)$uid . ", " . (int)$year . ")");
}

/**
 * The pages a nudge must not interrupt.
 *
 * A DENY LIST, NOT AN ALLOW LIST, because the owner's ask was "from
 * wherever they are on the platform" and an allow list would quietly
 * mean "from the four pages somebody remembered". Everything here is
 * a game that holds a run in progress, a page that is itself a
 * redirect, or the recap.
 */
function wrapped_nudge_denied($script) {
    $deny = array(
        'wrapped.php', 'wrapped-card.php',
        'index.php', 'error.php', 'logout.php', 'login.php', 'join.php',
        'verify.php', 'role.php', 'version.php',
        /* Live runs: a 302 in the middle of one loses it. */
        'monstrocity.php', 'match3rpg.php', 'skullswap.php',
        'cryptcrawl.php', 'cryptcrawlgame.php',
        'cryptconquest.php', 'cryptconquestgame.php',
        'skullracer.php', 'skullracergame.php',
        'obscura.php', 'guardians.php', 'gauntlets.php',
        'dhcarena.php', 'dhcbosses.php', 'dhcfighters.php', 'dhcportal.php',
    );
    return in_array($script, $deny, true);
}

/**
 * PUT THE NUDGE BACK, for the owner, on their own account.
 *
 * A rollout you cannot watch happen is a rollout you are taking on
 * trust. This clears the three things that remember a player has
 * been sent -- the row, the cookie and the session flag -- so the
 * owner can walk through the real path as a real player, as many
 * times as they want.
 *
 * THEIR OWN ACCOUNT ONLY. It takes the id from the session and never
 * from the request, so there is no id to tamper with; the worst an
 * admin can do with it is see their own recap again.
 */
function wrapped_rearm($conn, $uid, $year) {
	$uid = (int)$uid; $year = (int)$year;
	if ($uid <= 0) return;
	@$conn->query("DELETE FROM wrapped_seen
	                WHERE user_id = $uid AND year = $year");
	@setcookie('wr_seen_' . $year, '', array('expires' => time() - 3600, 'path' => '/'));
	unset($_COOKIE['wr_seen_' . $year], $_SESSION['wr_nudged_' . $year]);
}

/**
 * Decide, and redirect if it is the right moment. Returns nothing;
 * exits when it redirects.
 */
function wrapped_nudge($conn) {
	if (PHP_SAPI === 'cli' || headers_sent()) return;
	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
	if (empty($_SESSION['logged_in'])) return;
	$uid = (int)($_SESSION['userData']['user_id'] ?? 0);
	if ($uid <= 0) return;

	/*
	 * IS THIS REQUEST EVEN A CANDIDATE -- asked BEFORE the session
	 * flag is spent, and that ordering is the bug this fixes.
	 *
	 * The flag used to be set first, reasoning that nothing after it
	 * could then loop. But almost no request is a candidate: the
	 * first of a session is as likely to be an ajax poll, an asset,
	 * or a page carrying a query string. Whichever it happened to be
	 * burned the flag, and that player was never nudged again for the
	 * rest of the session. On the first live test that was every
	 * player, and the table never got created because no nudge ever
	 * reached the code that makes it.
	 *
	 * Three signals for "a real page", because each has a false
	 * positive alone: a fetch() often omits X-Requested-With, and a
	 * browser does not ask for a document with a wildcard Accept.
	 */
	$script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
	if (strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/ajax/') !== false) return;
	if (strcasecmp((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0) return;
	if (stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') === false) return;
	if (!empty($_SERVER['HTTP_SEC_FETCH_DEST'])
	    && $_SERVER['HTTP_SEC_FETCH_DEST'] !== 'document') return;
	if (wrapped_nudge_denied($script)) return;
	/* Any query string at all means they were going somewhere
	   specific -- a shared link, a filtered board, a form result. */
	if (!empty($_SERVER['QUERY_STRING'])) return;

	/*
	 * DECEMBER ONLY. It is an end-of-year ritual, and a ritual that
	 * can happen in March is not one -- being pulled out of what you
	 * were doing to look back on a year that is seven months from
	 * over is an interruption with nothing behind it.
	 *
	 * The page itself stays open all year: anybody can read any year
	 * of theirs from Stats whenever they like, and a shared link
	 * works in any month. This governs only whether we go and get
	 * somebody.
	 */
	if ((int)date('n') !== 12) return;

	/*
	 * NOW spend it: once per session, still before any query or
	 * redirect, so a thrown statement or a missing table cannot loop.
	 *
	 * KEYED ON THE YEAR, which also releases any session still
	 * carrying the old burnt flag.
	 */
	$year = (int)date('Y');
	$flag = 'wr_nudged_' . $year;
	if (!empty($_SESSION[$flag])) return;
	$_SESSION[$flag] = 1;

	if (wrapped_has_seen($conn, $uid, $year)) return;

	/*
	 * AND THEY HAVE TO HAVE A YEAR WORTH SEEING.
	 *
	 * "Any activity at all" is the wrong test and it fails on exactly
	 * the person it matters most for: somebody who signed up this
	 * morning has a welcome credit or a first daily claim, which is a
	 * transaction row -- so their reward for joining would be being
	 * yanked out of onboarding into a recap of nothing.
	 *
	 * DISTINCT DAYS, because that is what the opening card itself
	 * reports ("you turned up on N separate days") and it cannot be
	 * faked by a busy first hour. Seven is a week of showing up: low
	 * enough that anyone with a real year clears it without thinking,
	 * high enough that nobody meets it by accident on day one. A new
	 * player is not marked as seen either, so they get the nudge later
	 * in the year once they have earned one.
	 */
	$r = @$conn->query("SELECT COUNT(DISTINCT DATE(date_created)) AS d FROM transactions
	                     WHERE user_id = $uid AND YEAR(date_created) = $year");
	$days = ($r && ($row = $r->fetch_assoc())) ? (int)$row['d'] : 0;
	if ($days < WRAPPED_NUDGE_MIN_DAYS) return;

	wrapped_mark_seen($conn, $uid, $year);
	header('Location: wrapped.php?first=1');
	exit;
}
