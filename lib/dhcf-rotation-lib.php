<?php
/**
 * lib/dhcf-rotation-lib.php -- which game pays which trait category today.
 *
 * WHOSE IDEA THIS IS. A player, van wink, in a discussion about Skull
 * Racer: a category tethered to one game is irredeemable to anybody who
 * will not play that game, and the fix is not to change the game for the
 * people who love it. Rotate the categories instead.
 *
 * THE PROBLEM IT REPLACES was a permanent block. Eight categories, eight
 * dedicated games, one each, for ever -- so a player who disliked one game
 * could never get that category except by wildcard. Reported from the far
 * end: somebody who hated the racer, and needed heads.
 *
 * A PERMUTATION, NOT EIGHT DRAWS, and the difference is the whole design.
 * Independent draws would leave some categories unassigned on some days --
 * "no game drops heads today" is a worse bottleneck than the current one,
 * because at least the current one is predictable. A permutation keeps the
 * invariant: every category is reachable every day, just not always where
 * you expect.
 *
 * SEEDED BY THE DATE, so everybody sees the same spread, it can be
 * announced, and it cannot be rerolled by reloading. The same approach the
 * daily digest poster uses for its layout.
 *
 * ITS OWN PRNG, NOT mt_srand(). Seeding the global generator to make this
 * deterministic would make everything else that draws a random number that
 * day deterministic too -- trait rolls included. This one is local by
 * construction.
 */

/** Categories that rotate. The eight with a dedicated game, in a fixed order. */
function dhcf_rotating_categories() {
	return array('background', 'torso', 'head', 'headgear',
	             'effects', 'arms', 'weapon', 'companion');
}

/**
 * The games that take part, in a fixed order.
 *
 * READ FROM DHCF_GAMES rather than written out again, so a ninth dedicated
 * game joins the rotation by existing. Sorted by key so the order does not
 * depend on where somebody inserted it in the config.
 */
function dhcf_rotating_games() {
	$out = array();
	$games = isset($GLOBALS['DHCF_GAMES']) ? $GLOBALS['DHCF_GAMES'] : array();
	foreach ($games as $key => $g) {
		if (empty($g['category']) || $g['category'] === 'wildcard') continue;
		/* A board that follows another one holds no slot of its own --
		   see dhcf_category_for(). */
		if (!empty($g['rotates_as'])) continue;
		$out[] = $key;
	}
	sort($out);
	return $out;
}

/** A small deterministic generator, so nothing global is disturbed. */
function dhcf_rot_rng($seed) {
	$s = (int) $seed;
	return function () use (&$s) {
		/* Numerical Recipes LCG, 32-bit, which is ample for shuffling eight
		   things and has no state outside this closure. */
		$s = (1664525 * $s + 1013904223) & 0x7FFFFFFF;
		return $s;
	};
}

/**
 * Today's assignment: array(game key => category).
 *
 * $day is a Y-m-d string; null means the server's today -- the same clock
 * the daily caps and the digest already use, so "today" means one thing
 * across the platform.
 *
 * FEWER GAMES THAN CATEGORIES IS FINE, and so is more. With eight of each
 * this is a straight permutation. Past eight the extra games wrap around
 * and two of them pay the same category that day, which is strictly better
 * than one of them paying nothing.
 *
 * BOTH LISTS ARE SHUFFLED, which matters only once the wrap exists.
 * Shuffling the categories alone against a list of games in fixed sorted
 * order means the wrap lands on the same index pair every single day -- the
 * ninth game joined and cryptconquest and skullswap were married for good,
 * paying the same category today, tomorrow and every day after. Shuffling
 * the games too moves the collision around, so the duplicate is a different
 * pair each day and no game is permanently redundant.
 */
function dhcf_rotation($day = null) {
	$day  = $day !== null ? (string) $day : date('Y-m-d');
	$cats  = dhcf_rotating_categories();
	$keys  = dhcf_rotating_games();
	$games = isset($GLOBALS['DHCF_GAMES']) ? $GLOBALS['DHCF_GAMES'] : array();
	if (!$keys || !$cats) return array();

	$rand = dhcf_rot_rng(crc32('dhcf-rotation:' . $day));
	$shuffle = function (&$a) use ($rand) {
		/* Fisher-Yates over a copy, so the canonical orders above are
		   untouched. One stream for every draw, so the day decides
		   everything and nothing else is consulted. */
		for ($i = count($a) - 1; $i > 0; $i--) {
			$j = $rand() % ($i + 1);
			$t = $a[$i]; $a[$i] = $a[$j]; $a[$j] = $t;
		}
	};

	/*
	 * TWO PASSES, AND THE ORDER OF THEM IS THE WHOLE POINT.
	 *
	 * Boss Battles, Realm Raids and DHC Arena pay a category of their own
	 * now rather than a wildcard, which is what was asked for -- a player
	 * looking at the menu should see what Realms pays today, not a '*'.
	 * Infiltration is in with them.
	 *
	 * What makes that safe is that they are dealt SECOND. The games anyone
	 * can go and play are dealt first and round-robin over the shuffled
	 * categories, and there are more of them than there are categories, so
	 * every category comes out of pass one with at least one ungated
	 * source. Pass two can then only ever ADD a source to a category; it
	 * can never be the only one.
	 *
	 * ONE SHUFFLE OVER EVERYTHING WAS TRIED FIRST and is the version that
	 * does not work. Nothing was uncovered and the coverage check stayed
	 * green, but on 34 category-days in 400 -- about one a month -- every
	 * source for a category happened to be gated, and a player with no
	 * NFTs, no Realm and no Fighters could not reach it at all. That is
	 * the original bottleneck rebuilt where the coverage check cannot see
	 * it. Dealing in two passes makes it impossible by construction rather
	 * than unlikely, which is the difference between a rule and a hope.
	 */
	$open = array(); $gated = array();
	foreach ($keys as $key) {
		if (!empty($games[$key]['gated'])) $gated[] = $key; else $open[] = $key;
	}
	$shuffle($cats);
	$shuffle($open);
	$shuffle($gated);

	$out = array();
	foreach ($open as $n => $key) $out[$key] = $cats[$n % count($cats)];
	/* A second shuffle for the gated pass, so a gated game is not pinned
	   to whichever open game shares its index. */
	$gcats = $cats; $shuffle($gcats);
	foreach ($gated as $n => $key) $out[$key] = $gcats[$n % count($gcats)];
	return $out;
}

/**
 * What this game pays today.
 *
 * ANYTHING NOT IN THE ROTATION KEEPS ITS OWN CATEGORY -- the sixteen
 * wildcard sources, and any game added without one. A caller must be able
 * to ask about any source and get the right answer, not a special case it
 * has to remember.
 */
function dhcf_category_for($game_key, $day = null) {
	$games = isset($GLOBALS['DHCF_GAMES']) ? $GLOBALS['DHCF_GAMES'] : array();
	/*
	 * ONE GAME, ONE CATEGORY, however many boards it has. Drop Ship is
	 * five entries here -- Drop Ship, Oculus Lounge, Filthy Mermaid,
	 * Dread City and DHC2 Fighters -- because each has its own board and
	 * its own leaderboard, but they are themes of ONE game, switched
	 * between from inside it.
	 *
	 * Given a slot each they would have held five of the twelve, and a
	 * Drop Ship player could reach five categories on a day when a Skull
	 * Racer player could reach one. So the four themes follow the parent
	 * and all five pay whatever Drop Ship pays today.
	 */
	if (!empty($games[$game_key]['rotates_as'])) {
		$game_key = $games[$game_key]['rotates_as'];
	}
	$rot = dhcf_rotation($day);
	if (isset($rot[$game_key])) return $rot[$game_key];
	return isset($games[$game_key]['category']) ? $games[$game_key]['category'] : 'wildcard';
}

/** Which game pays this category today, as a game key, or '' if none does. */
function dhcf_game_for_category($category, $day = null) {
	foreach (dhcf_rotation($day) as $key => $cat) {
		if ($cat === $category) return $key;
	}
	return '';
}

/**
 * The mark for a trait category: one letter, two for headgear.
 *
 * ICONS WERE TRIED FIRST and did not clear the bar as a set. Seven of the
 * eight read fine at 12px -- a skull, a vest, a crown, a sword, a paw, a
 * star, hills -- but ARMS defeated three attempts: a bent line read as a
 * telephone handset, a bicep-and-fist merged into a blob, and two bars
 * read as a pause button. Seven good glyphs and one wrong one is worse
 * than a consistent system, because the odd one out is exactly where a
 * reader's eye snags.
 *
 * ONE LETTER EACH, with HG the single exception, because Head and
 * Headgear both start with H and the shorter word gets the short mark.
 *
 * currentColor, so one set works in the navbar and on a Launchpad tile
 * alike -- a dimmed badge dims its mark with it, rather than a white mark
 * staying bright beside a greyed number.
 */
function dhcf_cat_mark($category) {
	$m = array(
		'head'       => 'H',
		'headgear'   => 'HG',
		'torso'      => 'T',
		'weapon'     => 'W',
		'arms'       => 'A',
		'effects'    => 'E',
		'companion'  => 'C',
		'background' => 'B',
		/* Not a letter: a wildcard is not one of the eight, and giving it
		   one would read as a ninth category nobody can name. */
		'wildcard'   => '*',
	);
	$c = strtolower(trim((string) $category));
	if (!isset($m[$c])) return '';
	return '<span class="dhcf-cat" title="' . htmlspecialchars(ucfirst($c), ENT_QUOTES, 'UTF-8')
	     . '">' . $m[$c] . '</span>';
}
