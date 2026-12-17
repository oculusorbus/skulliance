<?php
/**
 * lib/visitor-sweep.php -- hand the Visitor role out ourselves.
 *
 * WHY. New members arrive with NO ROLE AT ALL when the bot that grants
 * Visitor on join stops working, which it has done repeatedly. Reported as
 * "visitors are pouring in but not getting visitor roles, then bailing",
 * and it compounds in three places:
 *
 *   1. The server is gated on the Visitor role, so they see a locked
 *      building and leave.
 *   2. SK_REQUIRE_VISITOR means the Discord rules button refuses them --
 *      the one thing that would GIVE them a role will not run without one.
 *   3. skulliance.php used to read "no roles" as "not a member" and send
 *      them to the Discord invite. That is fixed in sk_gate_bounce(), but
 *      the role is still missing.
 *
 * THIS IS A SWEEP, NOT A LISTENER. Granting on join needs a gateway
 * connection and there is no long-running bot process here; everything
 * talks to Discord over REST from a page. So the roster is re-read and
 * anybody holding nothing is caught up. It runs when somebody runs it,
 * which is late -- the durable fix is Discord's own default role, under
 * Server Settings, which needs no bot at all. This is for the backlog that
 * built up while nothing was granting, and for whenever it breaks again.
 *
 * IT REFUSES TO GUESS. A roster written before the bot flag was captured
 * cannot tell an application from a member, and handing roles to every bot
 * in the server is not a mistake worth risking to save one refresh --
 * visitor_missing() returns an error rather than a list.
 */

require_once __DIR__ . '/guild-members.php';

/** Granted per run, so one page load cannot sit there for a minute. */
if (!defined('VISITOR_SWEEP_CAP')) define('VISITOR_SWEEP_CAP', 40);

/**
 * Everybody in the roster holding no roles at all.
 *
 * Returns array('ok' => bool, 'error' => string, 'rows' => array of
 * array('id','name','joined')), newest arrival first -- an influx is the
 * case this exists for and it should be the first thing on the screen.
 */
function visitor_missing($cache) {
	$out = array('ok' => false, 'error' => '', 'rows' => array());
	if (!is_array($cache) || empty($cache['ids'])) {
		$out['error'] = 'There is no roster yet. Refresh it first.';
		return $out;
	}
	if (!isset($cache['roles']) || !is_array($cache['roles'])) {
		$out['error'] = 'This roster was written before roles were captured. Refresh it.';
		return $out;
	}
	if (empty($cache['v']) || (int)$cache['v'] < 2) {
		$out['error'] = 'This roster cannot tell members from bots. Refresh it before granting anything.';
		return $out;
	}
	foreach ($cache['ids'] as $id => $_) {
		$id = (string)$id;
		if (guild_member_is_bot($cache, $id)) continue;
		$roles = guild_member_roles($cache, $id);
		/*
		 * null IS NOT EMPTY. A member the roster knows nothing about must
		 * not be read as holding nothing -- that is every long-standing
		 * member dumped into the bucket that means "brand new and stuck".
		 */
		if (!is_array($roles) || $roles) continue;
		$out['rows'][] = array(
			'id'     => $id,
			'name'   => guild_member_name($cache, $id),
			'joined' => guild_member_joined($cache, $id),
		);
	}
	usort($out['rows'], function ($a, $b) { return $b['joined'] - $a['joined']; });
	$out['ok'] = true;
	return $out;
}

/**
 * Grant the Visitor role to up to $cap of them.
 *
 * Returns array('granted','failed','left','ids'). assignRole() already
 * waits out a short 429 and reports a long one as a failure, so a run that
 * hits the rate limit comes back with a count and a remainder rather than
 * half-finished and silent -- press it again.
 *
 * NOT TRANSACTIONAL AND IT DOES NOT NEED TO BE. Granting a role twice is
 * the same as granting it once, so a repeated run is harmless.
 */
function visitor_sweep($rows, $role_visitor, $guild_id, $cap = VISITOR_SWEEP_CAP) {
	$res = array('granted' => 0, 'failed' => 0, 'left' => 0, 'ids' => array());
	$role = preg_replace('/[^0-9]/', '', (string)$role_visitor);
	if ($role === '') { $res['left'] = count($rows); return $res; }
	$cap = max(1, (int)$cap);
	$n = 0;
	foreach ($rows as $r) {
		if ($n >= $cap) { $res['left']++; continue; }
		$n++;
		if (assignRole($r['id'], $role, '', $guild_id)) {
			$res['granted']++;
			$res['ids'][] = $r['id'];
		} else {
			$res['failed']++;
		}
	}
	return $res;
}

/* -------------------------------------------------------------------------
 * THE FALLBACK: grant Visitor when somebody turns up at the quiz without it.
 *
 * The sweep above runs when somebody runs it. This runs when the person who
 * needs it opens the front door, which is the moment that actually matters
 * -- they are standing there, in the stuck state, having found their own way
 * to the one page that still works.
 *
 * WHY THEY NEED IT IF join.php DOES NOT CHECK FOR IT. The web quiz is open
 * to anybody; the SERVER is not. Without Visitor they pass the quiz looking
 * at a locked building, and the swap at the end (add Candidate, remove
 * Visitor) removes a role they never had. Granting it on arrival means the
 * server opens immediately, and somebody who abandons the quiz halfway is
 * still inside rather than still outside -- which is the reported behaviour:
 * "pouring in but not getting visitor roles, then bailing".
 *
 * ASKED PER MEMBER, NOT READ FROM THE SESSION. $_SESSION's roles are a
 * snapshot taken at login and MERGED ACROSS FOUR GUILDS, so a role held in
 * the Ritual guild would read as "has roles here" and skip somebody who
 * holds nothing in this one. One request answers it exactly.
 */

/**
 * What to do about them: 'grant', 'has', 'outside' or 'unknown'.
 *
 * TAKES THE MEMBER join.php ALREADY FETCHED. That page's skj_member() does
 * this lookup for its own reasons and returns the three answers apart --
 * array for "in the server", false for a definite 404, null for "could not
 * tell". A second fetcher here would be one more request per page view AND
 * a second place for the same three-way distinction to drift, which is the
 * mistake this file would be making at exactly the moment it is covering
 * for somebody else's.
 *
 * SEPARATE FROM ANY REQUEST ON PURPOSE. This is the whole decision and it
 * is four comparisons, so the harness can drive every branch -- including
 * the ones that only happen when Discord is having a bad day.
 */
function visitor_decide($member) {
	if ($member === false) return 'outside';      /* not in the server at all */
	if (!is_array($member)) return 'unknown';     /* 429, 5xx, nothing at all */
	/* A member object with no roles key is not an empty role list -- it is a
	   response we could not read, and the two must not share an answer. */
	if (!isset($member['roles']) || !is_array($member['roles'])) return 'unknown';
	return $member['roles'] ? 'has' : 'grant';
}

/**
 * Make sure somebody at the front door holds Visitor.
 *
 * Returns the decision string. ONCE PER SESSION, and only once a DEFINITIVE
 * answer comes back: a rate limit must leave it to be tried again on the
 * next page rather than marking them checked forever.
 */
function visitor_ensure($discord_id, $member, $role_visitor, $guild_id, &$session) {
	if (!empty($session['skj_visitor_checked'])) return 'done';
	$role = preg_replace('/[^0-9]/', '', (string)$role_visitor);
	if ($role === '' || (string)$discord_id === '') return 'unknown';

	$what = visitor_decide($member);
	if ($what === 'unknown') return $what;        /* no flag: ask again next time */

	if ($what === 'grant') {
		if (!assignRole($discord_id, $role, '', $guild_id)) return 'unknown';
		visitor_session_roles($session, array($role));
	} elseif ($what === 'has') {
		/*
		 * THE LOOP. A member holding Candidate reached this page, was
		 * correctly told "you are already in", pressed Go to the Launchpad,
		 * and arrived straight back here -- because the SESSION still held
		 * the empty roles list it was given at login, and sk_gate_bounce()
		 * reads the session. Reported as "Trapped here".
		 *
		 * We have just asked Discord what they hold. Using the answer costs
		 * nothing and is the only thing in this request that actually knows.
		 */
		visitor_session_roles($session, $member['roles']);
	}
	$session['skj_visitor_checked'] = 1;
	return $what;
}

/**
 * Fold roles we have just confirmed into the session.
 *
 * MERGED, NEVER REPLACED. The session's list is the union of FOUR guilds
 * (process-oauth.php), and $roles here is one guild's worth -- overwriting
 * would strip somebody's Ritual roles the moment they opened the front
 * door. Adding what we learned cannot remove what we did not ask about.
 */
function visitor_session_roles(&$session, $roles) {
	if (!is_array($roles)) return;
	if (!isset($session['userData']) || !is_array($session['userData'])) {
		$session['userData'] = array();
	}
	if (!isset($session['userData']['roles']) || !is_array($session['userData']['roles'])) {
		$session['userData']['roles'] = array();
	}
	foreach ($roles as $r) {
		$r = (string)$r;
		if ($r !== '' && !in_array($r, $session['userData']['roles'], true)) {
			$session['userData']['roles'][] = $r;
		}
	}
	/* Confirmed against Discord in this request, so it is right by
	   construction whatever the lookup managed at login. */
	$session['userData']['roles_known'] = true;
}
