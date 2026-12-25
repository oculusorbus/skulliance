<?php
/**
 * lib/impersonate-lib.php -- see the platform as one player sees it.
 *
 * WHY. Three fixes in a row for "the Barracks throws me off the page"
 * were shipped without anyone on this side ever seeing the fault: it
 * only happens to a player whose NFTs are set up a particular way, on a
 * phone. Every diagnosis so far came from reading his messages and
 * measuring a DIFFERENT account. This is the shortest route to the
 * actual screen.
 *
 * WHAT IT IS. The admin's session takes on another player's identity --
 * their user id, their Discord id, their roles -- so every page reads
 * their NFTs, their realm and their soldiers. It is a real session, not
 * a preview: that is the point, and it is also the risk.
 *
 * SO: ANYTHING DONE WHILE IT IS ON REALLY HAPPENS, TO THEM. Points
 * spent are their points. A raid started is their raid. The banner says
 * so and never goes away while it is on, because the one failure mode
 * that matters here is forgetting.
 *
 * TWO THINGS ARE HELD BACK, and both are things a player's own session
 * would do that an impersonated one must not:
 *
 *   THE SESSION COOKIE IS NOT REWRITTEN. skulliance.php writes a
 *   six-month SessionCookie on every load from whatever userData is in
 *   the session. Left alone, one page view as somebody else would stamp
 *   THEIR identity into the admin's browser, and the next restore from
 *   that cookie would sign the admin in as them -- after the
 *   impersonation had been stopped, with nothing on screen to say so.
 *
 *   DISCORD ROLES ARE NOT WRITTEN. The gate reconciles roles from the
 *   session on every page load and DELETES any it cannot justify. Those
 *   calls would land on the real player's Discord account, from a
 *   reading taken on somebody else's machine. Looking at an account must
 *   not be able to change what that person can see in Discord.
 *
 * ADMIN ONLY, AND CHECKED AT THE POINT OF USE. imp_start() takes the
 * admin id it is to record and refuses unless that id is 1 -- the same
 * test admin_require() makes, repeated here rather than assumed, because
 * this is the one function on the platform that hands out another
 * person's session.
 */

if (!defined('IMP_ADMIN_ID')) define('IMP_ADMIN_ID', 1);

/*
 * THE SESSION IS A PARAMETER, defaulting to the real one.
 *
 * Every decision in this file is a decision about an array, and a
 * function that can only read $_SESSION can only be tested by faking a
 * session -- which is the one thing a harness for this must not have to
 * get right. Callers in the platform pass nothing and get $_SESSION.
 */

/** Is this session currently wearing somebody else's identity? */
function imp_active($session = null) {
	$s = $session === null ? (isset($_SESSION) ? $_SESSION : array()) : $session;
	return !empty($s['imp_admin']['user_id']);
}

/** The admin behind the mask, or 0. */
function imp_admin_id($session = null) {
	$s = $session === null ? (isset($_SESSION) ? $_SESSION : array()) : $session;
	return !empty($s['imp_admin']['user_id']) ? (int) $s['imp_admin']['user_id'] : 0;
}

/** Who is being viewed as, for the banner. */
function imp_as_name($session = null) {
	$s = $session === null ? (isset($_SESSION) ? $_SESSION : array()) : $session;
	if (empty($s['imp_admin']['user_id'])) return '';
	return isset($s['userData']['username']) ? (string) $s['userData']['username']
	     : (isset($s['userData']['name']) ? (string) $s['userData']['name'] : '');
}

/**
 * The session fields that make up an identity here.
 *
 * ONE LIST, because start and stop have to agree exactly: a field
 * swapped in and not swapped back is an admin left carrying a stranger's
 * Discord id.
 */
function imp_identity_keys() {
	return array('user_id', 'discord_id', 'username', 'name', 'avatar', 'roles',
	             'roles_known', 'VIP');
}

/** Load the identity fields for one player, or null. */
function imp_load_user($conn, $user_id) {
	if (!($conn instanceof mysqli)) return null;
	$user_id = (int) $user_id;
	if ($user_id <= 0) return null;
	/*
	 * `username AS name`, NOT `name`. There is no name column on users --
	 * the platform spells it this way everywhere else and the session key
	 * is what made it look like one. With mysqli_report off, asking for a
	 * column that does not exist returns FALSE rather than throwing, so
	 * this read "No player with that id" for every player on the
	 * platform. The screen was built, deployed and used before anything
	 * said otherwise.
	 */
	$res = @$conn->query("SELECT id, username, username AS name, discord_id, avatar
	                        FROM users WHERE id = $user_id LIMIT 1");
	/*
	 * AND THE TWO FAILURES ARE TOLD APART. A query that could not run and
	 * a player who is not there are the same null to the caller, and the
	 * message for the second one sent me looking in the wrong place.
	 */
	if (!($res instanceof mysqli_result)) {
		error_log('impersonate: the player lookup query failed -- ' . $conn->error);
		return null;
	}
	$row = $res->fetch_assoc();
	if (!is_array($row) || empty($row['id'])) return null;
	return array(
		'user_id'    => (int) $row['id'],
		'discord_id' => (string) $row['discord_id'],
		'username'   => (string) $row['username'],
		'name'       => isset($row['name']) ? (string) $row['name'] : (string) $row['username'],
		'avatar'     => (string) $row['avatar'],
	);
}

/**
 * Put the mask on. Returns '' on success or the reason it refused.
 *
 * $session is passed by reference so the whole decision can be driven in
 * a harness without a live session -- callers hand it $_SESSION.
 */
function imp_start($conn, &$session, $user_id, $admin_id) {
	if ((int) $admin_id !== IMP_ADMIN_ID) {
		return 'Only the owner account can view as another player.';
	}
	if (!empty($session['imp_admin']['user_id'])) {
		return 'Already viewing as somebody. Stop that first.';
	}
	$user_id = (int) $user_id;
	if ($user_id === (int) $admin_id) return 'That is your own account.';
	$who = imp_load_user($conn, $user_id);
	if ($who === null) return 'No player with that id.';

	/*
	 * THE ADMIN'S OWN IDENTITY IS KEPT WHOLE, not rebuilt from the
	 * database on the way back. Anything else in the session -- a
	 * half-finished form, a cached offer -- is left exactly where it is,
	 * because only the identity is being swapped.
	 */
	$keep = array();
	foreach (imp_identity_keys() as $k) {
		if (isset($session['userData'][$k])) $keep[$k] = $session['userData'][$k];
	}
	$session['imp_admin'] = array(
		'user_id'  => (int) $admin_id,
		'userData' => $keep,
		'since'    => time(),
	);

	foreach (imp_identity_keys() as $k) unset($session['userData'][$k]);
	foreach ($who as $k => $v) $session['userData'][$k] = $v;
	/* Their roles are read fresh by the gate; starting from none is the
	   honest state rather than carrying the admin's across. */
	$session['userData']['roles'] = array();
	$session['userData']['roles_known'] = false;
	return '';
}

/** Take it off. Returns true if there was something to take off. */
function imp_stop(&$session) {
	if (empty($session['imp_admin']['user_id'])) return false;
	$keep = isset($session['imp_admin']['userData']) ? (array) $session['imp_admin']['userData'] : array();
	foreach (imp_identity_keys() as $k) unset($session['userData'][$k]);
	foreach ($keep as $k => $v) $session['userData'][$k] = $v;
	unset($session['imp_admin']);
	return true;
}

/**
 * The banner, on every page, for as long as it is on.
 *
 * FIXED AND LOUD ON PURPOSE. The failure mode here is not a bug, it is
 * forgetting -- doing something ordinary while wearing somebody else's
 * account. It says whose account it is and what that means, and the way
 * out is in it.
 */
function imp_banner($session = null) {
	if (!imp_active($session)) return '';
	$who = htmlspecialchars(imp_as_name($session), ENT_QUOTES, 'UTF-8');
	return '<div id="imp-bar" role="status">'
	     . '<span class="imp-who">Viewing as <strong>' . $who . '</strong></span>'
	     . '<span class="imp-warn">Anything you do here is theirs</span>'
	     . '<a class="imp-out" href="admin-impersonate.php?stop=1">Back to my account</a>'
	     . '</div>';
}

/**
 * EVERY PLAYER, FOR THE PICKER.
 *
 * Typing a name from memory is how you end up viewing as the wrong
 * account, and the database already knows who everybody is. Sorted by
 * name rather than by id, because the list is read by somebody looking
 * for a person.
 *
 * It carries the two facts that decide who is worth looking at for the
 * faults this exists to chase: how many NFTs they hold -- the spike is
 * a function of roster size -- and whether they have a realm at all,
 * since the Barracks is inside one.
 *
 * COUNTED WITH SUBQUERIES rather than joins: two LEFT JOINs against the
 * same user multiply each other's rows, and the counts would come back
 * as each other's products.
 */
function imp_players($conn, $limit = 2000) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	$limit = max(1, min(5000, (int) $limit));

	/*
	 * ---------------------------------------------------------------
	 * THREE QUERIES, NOT FOUR THOUSAND.
	 * ---------------------------------------------------------------
	 * REPORTED: "View as player doesn't work on mobile for me to check.
	 * Same problem as the other admin page for verify player."
	 *
	 * It was the same problem, and the same shape of it. This used to
	 * carry a correlated COUNT subquery per count, which MySQL runs once
	 * per row of the outer query -- two thousand users meant four
	 * thousand counts over `nfts`, a table with a row for every NFT on
	 * the platform. The page had already flushed its header by then, so
	 * the menu appeared and the content never did.
	 *
	 * Each count is now one grouped pass, merged by user id in PHP. The
	 * reason it is not two LEFT JOINs in the users query stands and is
	 * worth keeping on the record: joining nfts and realms to the same
	 * user multiplies the rows against each other and both counts come
	 * back as the other one's product -- a player with 26 NFTs and a
	 * realm reads as 26 realms, which looks plausible enough to believe.
	 * Separate passes keyed by id cannot do that to each other.
	 * ---------------------------------------------------------------
	 */
	$nfts = array();
	$r = @$conn->query("SELECT user_id, COUNT(*) AS c FROM nfts
	                     WHERE user_id > 0 GROUP BY user_id");
	if ($r instanceof mysqli_result) {
		while ($x = $r->fetch_assoc()) $nfts[(int) $x['user_id']] = (int) $x['c'];
	}

	$realms = array();
	$r = @$conn->query("SELECT user_id, COUNT(*) AS c FROM realms
	                     WHERE active = '1' AND user_id > 0 GROUP BY user_id");
	if ($r instanceof mysqli_result) {
		while ($x = $r->fetch_assoc()) $realms[(int) $x['user_id']] = (int) $x['c'];
	}

	$res = @$conn->query("SELECT u.id, u.username
	                        FROM users u
	                       WHERE u.username != ''
	                       ORDER BY LOWER(u.username) ASC
	                       LIMIT $limit");
	if (!($res instanceof mysqli_result)) return $out;
	while ($row = $res->fetch_assoc()) {
		$id = (int) $row['id'];
		$out[] = array(
			'id'       => $id,
			'username' => (string) $row['username'],
			'nfts'     => isset($nfts[$id]) ? $nfts[$id] : 0,
			'realm'    => isset($realms[$id]) && $realms[$id] > 0,
		);
	}
	return $out;
}

/** One option's label: the name, and what they have to look at. */
function imp_player_label($p) {
	$bits = array($p['username']);
	$bits[] = $p['nfts'] . ' NFT' . ((int) $p['nfts'] === 1 ? '' : 's');
	if (!empty($p['realm'])) $bits[] = 'realm';
	return implode(' - ', $bits);
}
