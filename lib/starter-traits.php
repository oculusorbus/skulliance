<?php
/**
 * lib/starter-traits.php -- enough of a Fighter to build on the first day.
 *
 * WHY. A new member's first daily reward pays one trait, and one trait
 * assembles nothing: DHCF_REQUIRED is background, torso and head, so a
 * single piece means opening the assembler, finding you cannot save, and
 * leaving. Asked for in those words -- "I just don't want them to claim a
 * reward and then kind of like forget about it, or maybe go to the fighter
 * section and they only have one trait and they can't assemble anything."
 *
 * So the first claim also hands over the three REQUIRED pieces, and the
 * player can go straight to the assembler and save a Fighter.
 *
 * THIS IS NOT THE WELCOME-BACK PACKAGE. lib/return-gift.php gives a lapsed
 * member one trait of EVERY category -- a whole Fighter with the
 * decoration on. This is the minimum that unblocks assembly, deliberately:
 * the two exist for different people and the returning member's package
 * should stay the better one.
 *
 * COMMONS ONLY. A leg-up, not a jackpot. The rarity a new player earns
 * should still come from playing, and three commons is exactly the floor
 * that makes the assembler usable.
 *
 * ONCE, EVER. The guard is the trait ledger rather than a flag: a brand
 * new member has NO rows in dhc_trait_drops at all, which is what "brand
 * new" means here and cannot drift out of step with what was handed over.
 * It is read BEFORE the claim awards its own streak trait -- read after,
 * every member would look like they already had one.
 */

require_once __DIR__ . '/../dhcfighters-config.php';
require_once __DIR__ . '/return-gift.php';   // return_gift_clashes(), and nothing else

/* The three DHCF_REQUIRED categories, in the order they must be chosen:
   a required piece must never be the one that yields to a clash. */
if (!defined('STARTER_SOURCE')) define('STARTER_SOURCE', 'starter');
if (!defined('STARTER_TIERS'))  define('STARTER_TIERS',  'common');

/** The categories the starter pack covers: exactly what a Fighter requires. */
function starter_slots() {
	return defined('DHCF_REQUIRED') ? array_values(DHCF_REQUIRED)
	                                : array('background', 'torso', 'head');
}

/**
 * Has this member ever been given a trait by anything?
 *
 * Returns true, false, or NULL when the ledger cannot be read -- and null
 * must never be treated as "yes, new". A database hiccup that reads as a
 * brand new member hands three traits to somebody who already has a
 * collection, on every claim, forever.
 */
function starter_is_new($conn, $user_id) {
	$uid = (int)$user_id;
	if ($uid <= 0) return false;
	$r = @$conn->query("SELECT id FROM dhc_trait_drops WHERE user_id = $uid LIMIT 1");
	if (!($r instanceof mysqli_result)) return null;
	/* fetch_assoc(), not num_rows: both answer this, and num_rows is a real
	   declared property on mysqli_result, which makes the guard above
	   impossible to satisfy from a test without constructing a live result.
	   A check that cannot be driven is a check nothing proves. */
	return $r->fetch_assoc() === null;
}

/** Which starter categories this member has already been given. */
function starter_granted($conn, $user_id) {
	$uid = (int)$user_id;
	if ($uid <= 0) return null;
	$src = $conn->real_escape_string(STARTER_SOURCE);
	/* NO DATE WINDOW, unlike the return gift: that one can be earned again
	   after another lapse, this one cannot be earned twice at all. */
	$r = @$conn->query("SELECT category FROM dhc_trait_drops
	                     WHERE user_id = $uid AND source = '$src'");
	if (!($r instanceof mysqli_result)) return null;
	$out = array();
	while ($row = $r->fetch_assoc()) $out[$row['category']] = true;
	return $out;
}

/**
 * Which three pieces this member gets, as category => slug.
 *
 * HASHED PER MEMBER, so two people joining the same day do not assemble
 * the same Fighter, and so the answer is stable: asking twice during a
 * half-finished grant picks up exactly where it left off.
 *
 * CLASH-CHECKED through the return gift's own rule, because a head that
 * cannot be worn with the torso already chosen is not a usable package --
 * and that rule is knowledge about the art, which should live in one
 * place rather than two.
 */
function starter_traits($discord_id) {
	$id = preg_replace('/[^0-9]/', '', (string)$discord_id);
	if ($id === '') return array();
	if (!function_exists('dhcf_rarity')) return array();
	$rarity = dhcf_rarity();
	if (!$rarity) return array();
	$tiers = array_flip(explode(',', STARTER_TIERS));

	$out = array();
	foreach (starter_slots() as $cat) {
		if (empty($rarity[$cat])) continue;
		$best = ''; $bestScore = '';
		foreach ($rarity[$cat] as $slug => $info) {
			/* $info is [tier, count, rate]. */
			if (!isset($tiers[$info[0]])) continue;
			if (function_exists('return_gift_clashes')
			    && return_gift_clashes($cat, $slug, $out)) continue;
			$score = hash('sha256', $id . '|starter|' . $cat . '|' . $slug);
			if ($bestScore === '' || strcmp($score, $bestScore) < 0) {
				$bestScore = $score; $best = $slug;
			}
		}
		if ($best !== '') $out[$cat] = $best;
	}
	return $out;
}

/**
 * Give the starter pack if this member has never had a trait.
 *
 * Returns the drops committed, newest first, for the claim to reveal.
 * An empty array means nothing was owed, which is the ordinary case for
 * everybody who is not on their first claim.
 *
 * MUST BE CALLED BEFORE THE CLAIM AWARDS ITS OWN TRAIT. See starter_is_new().
 */
function starter_grant($conn, $user_id, $discord_id) {
	$uid = (int)$user_id;
	if ($uid <= 0) return array();
	if (!function_exists('dhcf_commit_drop') || !function_exists('dhcf_trait_info')) return array();

	$had = starter_granted($conn, $uid);
	if ($had === null) {
		error_log('starter-traits: cannot read the trait ledger, not granting');
		return array();
	}
	/* ALREADY HAD SOME. Finish the package rather than starting again or
	   skipping it -- the same self-healing the return gift has, for the
	   same reason: a request that died halfway through must not leave
	   somebody with two of the three pieces they need. */
	if (!$had) {
		$new = starter_is_new($conn, $uid);
		/* The null branch is for the LOG, not the logic: `!== true` already
		   refuses an unreadable ledger, which mutation confirmed. It stays
		   because a grant silently not happening is the one failure nobody
		   would ever report. */
		if ($new === null) {
			error_log('starter-traits: cannot tell whether user ' . $uid . ' is new, not granting');
			return array();
		}
		if ($new !== true) return array();
	}

	$want = starter_traits($discord_id);
	if (!$want) return array();

	$given = array();
	foreach ($want as $cat => $slug) {
		if (isset($had[$cat])) continue;
		$info = dhcf_trait_info($cat, $slug);
		if (!$info) continue;
		/*
		 * $announce FALSE. Three posts in a row for somebody nobody in the
		 * server has met yet is a wall, and the reveal the player sees on
		 * the claim is the part that matters. The ledger row and the
		 * reveal are unaffected.
		 *
		 * THE RETURN VALUE DECIDES. dhcf_commit_drop() answers null when
		 * its INSERT fails, and recording a trait as given on the strength
		 * of having called it is the one failure that actively lies.
		 */
		$drop = dhcf_commit_drop($conn, $uid, $cat, $slug, $info,
		                         STARTER_SOURCE, 'first daily reward', false);
		if ($drop === null) {
			error_log('starter-traits: could not commit ' . $cat . '/' . $slug
			        . ' for user ' . $uid);
			continue;
		}
		$given[] = $drop;
	}
	if ($given && count($given) !== count($want) - count($had)) {
		error_log('starter-traits: short package for user ' . $uid . ' -- gave '
		        . count($given) . ' of ' . (count($want) - count($had)));
	}
	return $given;
}
