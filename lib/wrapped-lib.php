<?php
/**
 * lib/wrapped-lib.php -- a player's year on Skulliance, as data.
 *
 * ONE COLLECTOR PER CARD, and every one of them fails soft. The page
 * renders whatever came back and says nothing about the rest, because
 * this reaches across twenty-odd tables written by a decade of
 * different features and the alternative to a skipped card is a fatal
 * on somebody's year in review.
 *
 * THE DATE COLUMN IS DETECTED, NOT ASSUMED. These tables do not agree
 * with each other: transactions has date_created, trait drops have
 * awarded_at, arena battles have started_at, boss runs have a `day`.
 * wrapped_when() asks the database which one is actually there rather
 * than hardcoding a guess per table, so a card is skipped when a table
 * has no usable clock instead of throwing.
 *
 * NOTHING HERE WRITES. A year in review is a read of things that have
 * already happened; it must not be able to change any of them.
 */

if (!defined('WRAPPED_FIRST_YEAR')) define('WRAPPED_FIRST_YEAR', 2022);

/* ---------------------------------------------------------- plumbing */

/** Failures, for the admin preview to show rather than swallow. */
function &wrapped_errbuf() { static $e = array(); return $e; }
function wrapped_errors() { $e =& wrapped_errbuf(); return $e; }

/** A read that cannot take the page down. Returns rows, or array(). */
function wrapped_rows($conn, $sql) {
	$r = @$conn->query($sql);
	if ($r === false) {
		$e =& wrapped_errbuf();
		$e[] = trim(preg_replace('/\s+/', ' ', substr($sql, 0, 130))) . ' -- ' . $conn->error;
		return array();
	}
	$out = array();
	if ($r && method_exists($r, 'fetch_assoc')) while ($x = $r->fetch_assoc()) $out[] = $x;
	return $out;
}
function wrapped_one($conn, $sql) { $r = wrapped_rows($conn, $sql); return $r ? $r[0] : null; }
function wrapped_num($conn, $sql) {
	$r = wrapped_one($conn, $sql);
	if (!$r) return 0;
	$v = array_values($r);
	return isset($v[0]) ? (float)$v[0] : 0;
}

/** Does this table exist, and which of these columns does it have? */
function wrapped_cols($conn, $table) {
	static $cache = array();
	/*
	 * PER CONNECTION, NOT JUST PER TABLE. On the platform there is one
	 * connection and this never mattered; anything holding two -- the
	 * harness driving a lean schema past a full one, a tool reading a
	 * second database -- got the first one's answer for the second one's
	 * table, silently and with no way to tell it had.
	 *
	 * A WeakMap AND NOT spl_object_id(). That was the first attempt and it
	 * is quietly wrong: an id is only unique among LIVE objects, so once a
	 * connection is freed the next one can be handed the same number and
	 * inherit a dead connection's schema. A WeakMap keys on the object
	 * itself and drops the entry when it goes, which is the behaviour the
	 * id was being used to approximate.
	 */
	if ($cache === array()) $cache = new WeakMap();
	$seen = isset($cache[$conn]) ? $cache[$conn] : array();
	if (isset($seen[$table])) return $seen[$table];
	$out = array();
	$r = @$conn->query("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "`");
	if ($r) while ($c = $r->fetch_assoc()) $out[strtolower($c['Field'])] = true;
	$seen[$table] = $out;
	$cache[$conn] = $seen;
	return $out;
}
function wrapped_has($conn, $table, $col) {
	$c = wrapped_cols($conn, $table);
	return isset($c[strtolower($col)]);
}

/**
 * The clock on a table: the first of these columns it actually has.
 *
 * Returns '' when the table is absent or has none of them, which every
 * collector reads as "skip this card" rather than as a reason to guess.
 */
function wrapped_when($conn, $table, $prefer = array()) {
	/* created_date is NOT a typo for date_created -- raids uses one and
	   transactions the other, and leaving it out of this list is why
	   the Raids card silently never appeared. */
	$cands = array_merge($prefer, array('date_created', 'created_date', 'awarded_at',
		'started_at', 'created_at', 'resolved_date', 'finished_at', 'ended_at',
		'completed_at', 'played_at', 'date', 'day', 'timestamp'));
	foreach ($cands as $c) if (wrapped_has($conn, $table, $c)) return $c;
	return '';
}

/**
 * `col BETWEEN the year`, or '' when there is no clock to filter on.
 *
 * EACH PART OF A QUALIFIED NAME IS QUOTED SEPARATELY. This wrapped the
 * whole string in one pair of backticks, so a caller passing
 * "b.started_at" -- which three of the collectors do, because their
 * queries join -- produced `b.started_at`, a single identifier naming a
 * column with a dot in it. MySQL answered "Unknown column
 * 'b.started_at' in 'where clause'" and those cards silently vanished:
 * the Arena lost its most-fought opponent, and Gauntlets and Earned
 * disappeared entirely.
 */
function wrapped_in_year($col, $year) {
	$y = (int)$year;
	if ($col === '') return '';
	$q = implode('.', array_map(function ($part) {
		return '`' . str_replace('`', '', $part) . '`';
	}, explode('.', $col)));
	return "$q >= '$y-01-01 00:00:00' AND $q <= '$y-12-31 23:59:59'";
}

/** Which years this player has anything at all in. Newest first. */
function wrapped_years($conn, $user_id) {
	$uid = (int)$user_id;
	$out = array();
	$col = wrapped_when($conn, 'transactions', array('date_created'));
	if ($col !== '') {
		foreach (wrapped_rows($conn, "SELECT DISTINCT YEAR(`$col`) AS y FROM transactions
		                               WHERE user_id = $uid AND `$col` IS NOT NULL") as $r)
			if ((int)$r['y'] >= WRAPPED_FIRST_YEAR) $out[] = (int)$r['y'];
	}
	/*
	 * THE CURRENT YEAR IS NOT READABLE UNTIL DECEMBER.
	 *
	 * The recap is an end-of-year ritual and a year in progress is a
	 * spoiler for it -- reading your own 2027 in March, and again in
	 * June, is how it stops being an occasion. Past years stay open
	 * for good: those are finished and revisiting them is the whole
	 * point of the page being permanent.
	 *
	 * ONE PLACE, because it has to hold for every way in: the menu,
	 * a typed ?year=, and a shared ?u= link that somebody could
	 * otherwise use to publish a half-finished year.
	 */
	$now = (int)date('Y');
	if ((int)date('n') === 12) {
		if (!in_array($now, $out, true)) $out[] = $now;
	} else {
		$out = array_values(array_filter($out, function ($y) use ($now) {
			return $y < $now;
		}));
	}
	rsort($out);
	return $out;
}

/* ----------------------------------------------------- shared lookups */

/** Tier order, rarest first, for grouping a pile by rarity. */
function wrapped_tiers() {
	return array('mythic', 'legendary', 'epic', 'uncommon', 'common');
}

/**
 * A trait's tier, from the same table the assembler reads.
 *
 * dhc_trait_drops stores the slug, not the rarity -- rarity is a
 * property of the trait, not of the drop -- so showcasing "the
 * rarest things you earned" means asking dhcf_trait_info() per slug.
 * Memoised: a pile repeats slugs.
 */
function wrapped_tier_of($cat, $slug) {
	static $memo = array();
	$k = $cat . '|' . $slug;
	if (isset($memo[$k])) return $memo[$k];
	$t = '';
	if (function_exists('dhcf_trait_info')) {
		$i = dhcf_trait_info((string)$cat, (string)$slug);
		if (is_array($i) && isset($i[0])) $t = strtolower((string)$i[0]);
	}
	return $memo[$k] = $t;
}
function wrapped_trait_name($cat, $slug) {
	return function_exists('dhcf_trait_name')
		? (string)dhcf_trait_name((string)$cat, (string)$slug) : (string)$slug;
}

/*
 * THE PROVEN-PERFORMANCE HELPERS ARE GONE.
 *
 * The two proven-performance helpers ranked Fighters on
 * dhca_performance() -- what they actually did -- which is the better
 * measure in principle and was what the owner asked for. In practice
 * it skewed on small samples: a Fighter reads "100% survived" off a
 * handful of battles, and one took both deadliest and hardest hitting.
 * The axes are dhcf_rank_values() now, so this had no callers left,
 * and scaffolding nothing calls is worse than no scaffolding.
 */

/** id, serial, name and traits for a set of Fighters, for drawing them. */
function wrapped_fighter_rows($conn, $ids) {
	$clean = array();
	foreach ((array)$ids as $i) { $i = (int)$i; if ($i > 0) $clean[$i] = true; }
	if (!$clean) return array();
	$rows = wrapped_rows($conn, "SELECT id, serial, name, traits, rarity_score, user_id
	                               FROM dhc_fighters
	                              WHERE id IN (" . implode(',', array_keys($clean)) . ")");
	$out = array();
	foreach ($rows as $r) $out[(int)$r['id']] = $r;
	return $out;
}

/**
 * A player's own NFTs, drawn.
 *
 * "This whole experience needs to get creative on how to incorporate
 * the wealth of images we have available." The nfts table is the
 * largest pile of art on the platform and the deck was using none of
 * it. getIPFS() is the same resolver every other page uses.
 *
 * Rarest-looking first is not a thing the table knows, so it is
 * ordered by collection and id -- stable, which matters because the
 * opening card should not reshuffle on every reload.
 */
function wrapped_nfts($conn, $uid, $limit = 24) {
	if (!wrapped_has($conn, 'nfts', 'user_id') || !function_exists('getIPFS')) return array();
	$rows = wrapped_rows($conn, "SELECT n.id, n.name, n.ipfs, n.collection_id,
	                                    c.project_id, c.name AS collection
	                               FROM nfts n
	                          LEFT JOIN collections c ON c.id = n.collection_id
	                              WHERE n.user_id = " . (int)$uid . "
	                           ORDER BY n.collection_id ASC, n.id ASC
	                              LIMIT " . (int)$limit);
	$out = array();
	foreach ($rows as $r) {
		if (empty($r['ipfs'])) continue;
		try { $img = (string)getIPFS($r['ipfs'], $r['collection_id'], $r['project_id']); }
		catch (\Throwable $e) { continue; }
		if ($img === '') continue;
		$out[] = array('id' => (int)$r['id'], 'name' => (string)$r['name'],
		               'img' => $img, 'collection' => (string)($r['collection'] ?? ''));
	}
	return $out;
}

/**
 * "TURNED UP" HAS TO MEAN THEY DID SOMETHING.
 *
 * The opening card counted distinct days with any transactions row, and
 * every night the staking cron writes one per holder through logCredit()
 * whether or not they opened the site. So the figure was days the platform
 * PAID them, which for a steady holder is every night they held -- a
 * player who holds and never logs in reads as a 365-day streak.
 *
 * Reported by a player seeing 323 of 365 and saying "I'm doubting I'm that
 * consistent". They were right and the number was wrong.
 *
 * WHAT A NIGHTLY CREDIT LOOKS LIKE: type 'credit', every reference column
 * zero, and bonus 0. logCredit()'s defaults are exactly that, so the shape
 * identifies it without a new column and -- the part that matters for a
 * recap -- it identifies it RETROSPECTIVELY, across a year already
 * written. A flag added today would describe nothing before today.
 *
 * SO EVERYTHING ELSE COUNTS, which is the right way round: a debit is
 * always something they spent, a credit carrying a mission, location, raid
 * or gauntlet is something they played, crafting is something they made,
 * and bonus = 1 is the daily claim -- per MAINTENANCE.md the only thing on
 * the platform that sets it, and the purest "turned up" there is.
 *
 * The automatic credits this also excludes are correct to exclude: an
 * auction refund when somebody outbids you, a monthly Monstrocity
 * placement paid by cron. Neither is a day you were here. The bid and the
 * run that earned them were, and both left their own rows.
 *
 * COLUMN BY COLUMN, because this table has grown over a decade and a
 * recap must not fatal on a deployment that is missing one.
 */
function wrapped_active_sql($conn) {
	$auto = array("type = 'credit'");
	foreach (array('bonus', 'crafting', 'mission_id', 'location_id',
	               'raid_id', 'gauntlet_encounter_id') as $c) {
		if (wrapped_has($conn, 'transactions', $c)) $auto[] = "COALESCE(`$c`, 0) = 0";
	}
	/* Only credits carry no item; a debit is a purchase either way. */
	if (wrapped_has($conn, 'transactions', 'item_id')) $auto[] = "COALESCE(`item_id`, 0) = 0";
	return 'NOT (' . implode(' AND ', $auto) . ')';
}

/* ------------------------------------------------------------- cards */

/** Who they are, and how much of the year they showed up for. */
function wrapped_card_opening($conn, $uid, $year) {
	$u = wrapped_one($conn, "SELECT username, discord_id, avatar FROM users WHERE id = " . (int)$uid);
	if (!$u) return null;
	$col  = wrapped_when($conn, 'transactions', array('date_created'));
	$days = 0; $first = ''; $last = '';
	if ($col !== '') {
		/* Days they DID something, not days the cron paid them -- see
		   wrapped_active_sql(). */
		$w = wrapped_in_year($col, $year) . ' AND ' . wrapped_active_sql($conn);
		$r = wrapped_one($conn, "SELECT COUNT(DISTINCT DATE(`$col`)) AS d,
		                                MIN(`$col`) AS f, MAX(`$col`) AS l
		                           FROM transactions WHERE user_id = " . (int)$uid . " AND $w");
		if ($r) { $days = (int)$r['d']; $first = (string)$r['f']; $last = (string)$r['l']; }
	}
	/*
	 * EVERY DAY THEY TURNED UP, as dates.
	 *
	 * "Show 12 months of calendar grids and skull icons on every day
	 * that I showed up." The count on its own is a number; the calendar
	 * is the year. One row per active day, which for a heavy player is
	 * about 350 strings -- cheap, and the card needs the shape of it
	 * rather than the total.
	 */
	$seen = array();
	if ($col !== '') {
		foreach (wrapped_rows($conn, "SELECT DISTINCT DATE(`$col`) AS d FROM transactions
		                               WHERE user_id = " . (int)$uid . " AND $w") as $d)
			$seen[(string)$d['d']] = true;
	}
	return array('card' => 'opening', 'username' => $u['username'],
	             'discord_id' => $u['discord_id'], 'avatar' => $u['avatar'],
	             'days' => $days, 'first' => $first, 'last' => $last,
	             'seen' => $seen, 'nfts' => wrapped_nfts($conn, $uid, 24));
}

/**
 * EVERY TRAIT THEY EARNED, as a pile.
 *
 * The slugs come back so the page can draw the actual art rather than
 * a number -- which is the whole request: a heap of the things you
 * won, not "214".
 */
function wrapped_card_traits($conn, $uid, $year) {
	if (!wrapped_has($conn, 'dhc_trait_drops', 'slug')) return null;
	$col = wrapped_when($conn, 'dhc_trait_drops', array('awarded_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$rows = wrapped_rows($conn, "SELECT slug, category, source, COUNT(*) AS n
	                               FROM dhc_trait_drops
	                              WHERE user_id = " . (int)$uid . " AND $w
	                           GROUP BY slug, category, source
	                           ORDER BY n DESC, slug ASC LIMIT 600");
	if (!$rows) return null;
	/*
	 * ONE ENTRY PER TRAIT, WITH A QUANTITY.
	 *
	 * The query groups by source as well as slug, because "where they
	 * came from" needs that -- but the showcase does not: the same
	 * trait earned from the Arena and again from the bosses came back
	 * as two rows and drew the same picture twice, side by side, each
	 * saying one. Reported exactly that way. The tallies are summed
	 * per source, the showcase is keyed on the trait itself.
	 *
	 * Note that "Cyber Voodoo" and "Cyber Voodoo 1" are DIFFERENT
	 * traits that happen to look alike -- those are not duplicates and
	 * must both still show.
	 */
	$total = 0; $bySource = array(); $byTier = array(); $byTrait = array();
	foreach ($rows as $r) {
		$n = (int)$r['n']; $total += $n;
		$src = (string)$r['source']; if ($src === '') $src = 'other';
		$bySource[$src] = (isset($bySource[$src]) ? $bySource[$src] : 0) + $n;
		$tier = wrapped_tier_of($r['category'], $r['slug']);
		if ($tier === '') $tier = 'common';
		$byTier[$tier] = (isset($byTier[$tier]) ? $byTier[$tier] : 0) + $n;
		$k = $r['category'] . '|' . $r['slug'];
		if (isset($byTrait[$k])) { $byTrait[$k]['n'] += $n; continue; }
		$byTrait[$k] = array('slug' => $r['slug'], 'category' => $r['category'],
		                     'tier' => $tier, 'n' => $n,
		                     'name' => wrapped_trait_name($r['category'], $r['slug']));
	}
	$best = array_values($byTrait);
	arsort($bySource);
	/*
	 * THE SHOWCASE IS THE RARE ONES.
	 *
	 * "Just showcase some of the rarest traits earned. Legendary and
	 * Mythic maybe." A heap of two hundred commons says you played a
	 * lot; the four mythics say what you got for it. Ordered by tier
	 * and drawn large, with a count of everything else beside them.
	 */
	$order = array_flip(wrapped_tiers());
	usort($best, function ($x, $y) use ($order) {
		$a = isset($order[$x['tier']]) ? $order[$x['tier']] : 99;
		$b = isset($order[$y['tier']]) ? $order[$y['tier']] : 99;
		if ($a !== $b) return $a - $b;
		return $y['n'] - $x['n'];
	});
	$showcase = array();
	foreach ($best as $t)
		if (in_array($t['tier'], array('mythic', 'legendary'), true)) $showcase[] = $t;
	/* Nothing legendary all year is itself a result; show the best of
	   what there was rather than an empty card. */
	if (!$showcase) $showcase = array_slice($best, 0, 8);
	return array('card' => 'traits', 'total' => $total,
	             'showcase' => array_slice($showcase, 0, 12),
	             'by_source' => $bySource, 'by_tier' => $byTier);
}

/** What the Portal handed back. The burn itself is not recorded. */
function wrapped_card_portal($conn, $uid, $year) {
	if (!wrapped_has($conn, 'dhc_trait_drops', 'source')) return null;
	$col = wrapped_when($conn, 'dhc_trait_drops', array('awarded_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$rows = wrapped_rows($conn, "SELECT slug, category, COUNT(*) AS n FROM dhc_trait_drops
	                              WHERE user_id = " . (int)$uid . "
	                                AND source IN ('portal','portalgift') AND $w
	                           GROUP BY slug, category ORDER BY n DESC LIMIT 300");
	if (!$rows) return null;
	/*
	 * SPLIT BY RARITY, MYTHIC FIRST. What the Portal is for is the
	 * chance of something good, so the card is ordered by how good --
	 * one mythic at the top reads as the whole point, where the same
	 * trait buried in a flat pile reads as nothing.
	 */
	$n = 0; $tiers = array();
	foreach ($rows as $r) {
		$n += (int)$r['n'];
		$t = wrapped_tier_of($r['category'], $r['slug']); if ($t === '') $t = 'common';
		if (!isset($tiers[$t])) $tiers[$t] = array('n' => 0, 'pieces' => array());
		$tiers[$t]['n'] += (int)$r['n'];
		$tiers[$t]['pieces'][] = array('slug' => $r['slug'], 'category' => $r['category'],
		                               'n' => (int)$r['n'],
		                               'name' => wrapped_trait_name($r['category'], $r['slug']));
	}
	$ordered = array();
	foreach (wrapped_tiers() as $t) if (isset($tiers[$t])) $ordered[$t] = $tiers[$t];
	return array('card' => 'portal', 'total' => $n, 'tiers' => $ordered);
}

/** The Fighters they assembled, and the best of them. */
function wrapped_card_fighters($conn, $uid, $year) {
	if (!wrapped_has($conn, 'dhc_fighters', 'rarity_score')) return null;
	$col = wrapped_when($conn, 'dhc_fighters', array('created_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$live = wrapped_has($conn, 'dhc_fighters', 'disassembled_at')
	      ? ' AND disassembled_at IS NULL' : '';
	$built = (int)wrapped_num($conn, "SELECT COUNT(*) FROM dhc_fighters
	                                   WHERE user_id = " . (int)$uid . " AND $w");
	if ($built <= 0) return null;
	/*
	 * RAREST IS OF THE ONES BUILT THIS YEAR; THE RECORD IS OF ALL OF
	 * THEM. A Fighter assembled last December that spent this year
	 * winning is this year's deadliest, and scoping the axes to
	 * created_at would leave it out -- the card would then name the
	 * best of a dozen new builds rather than the best thing they own.
	 */
	$newest = wrapped_rows($conn, "SELECT id, serial, name, traits, rarity_score
	                                 FROM dhc_fighters
	                                WHERE user_id = " . (int)$uid . " AND $w$live");
	$mine = wrapped_rows($conn, "SELECT id, serial, name, traits, rarity_score
	                               FROM dhc_fighters
	                              WHERE user_id = " . (int)$uid . $live);

	$byId = array(); $ids = array();
	foreach ($mine as $r) { $byId[(int)$r['id']] = $r; $ids[] = (int)$r['id']; }
	foreach ($newest as $r) $byId[(int)$r['id']] = $r;

	/*
	 * FOUR AXES, AND THREE OF THEM ARE EARNED.
	 *
	 * "Show rarest, deadliest, toughest, and hardest hitting. And for
	 * the latter, display it by actual performance not just trait
	 * derived."
	 *
	 * Rarest is a property of the build, so it comes off rarity_score.
	 * The other three come from dhca_performance() -- what the Fighter
	 * actually did: `real` is damage it is still around to deal,
	 * `live` the share of battles it walked away from, `dmg` damage per
	 * battle. A Fighter under DHCA_PROFILE_MIN battles has no record to
	 * rank and is left out rather than flattered by its trait sheet.
	 */
	/*
	 * TRAIT-DERIVED, AND THAT IS A REVERSAL.
	 *
	 * These were ranked on dhca_performance() -- what the Fighter
	 * actually did -- which is the better measure in principle and was
	 * asked for. In practice it skewed: with DHCA_PROFILE_MIN battles
	 * a Fighter can read "100% survived", and one Fighter took both
	 * deadliest and hardest hitting off a handful of fights. The owner
	 * looked at it and called it: "I think these are skewed from too
	 * few uses of the fighter."
	 *
	 * So the four axes are the four dhcf_rank_axes() already defines,
	 * computed the way the Collection and the assembler compute them:
	 * rarest from rarity_score, might = hp x power, tough = hp, power =
	 * damage. Every Fighter has them, so nothing is decided by sample
	 * size.
	 */
	$rarity = function_exists('dhcf_rarity') ? dhcf_rarity() : array();
	$vals = array();
	foreach ($newest as $r) {
		$tr = json_decode((string)$r['traits'], true);
		if (!is_array($tr) || !function_exists('dhcf_rank_values')) continue;
		try { $rv = dhcf_rank_values($tr, (int)$r['rarity_score']); }
		catch (\Throwable $e) { continue; }
		$vals[(int)$r['id']] = $rv;
	}
	$axes = array();
	foreach (array(
		array('rarest', 'Rarest',          'rarity'),
		array('might',  'Deadliest',       'health x damage'),
		array('tough',  'Toughest',        'health'),
		array('power',  'Hardest hitting', 'damage'),
	) as $ax) {
		$bestId = 0; $bestV = -1;
		foreach ($vals as $fid => $rv) {
			$v = isset($rv[$ax[0]]) ? (float)$rv[$ax[0]] : 0;
			if ($v > $bestV) { $bestV = $v; $bestId = $fid; }
		}
		if (!$bestId || !isset($byId[$bestId])) continue;
		$axes[] = array('key' => $ax[0], 'label' => $ax[1], 'fighter' => $byId[$bestId],
		                'value' => (int)round($bestV), 'unit' => $ax[2], 'proven' => false);
	}
	$rar = null;
	foreach ($newest as $r)
		if (!$rar || (int)$r['rarity_score'] > (int)$rar['rarity_score']) $rar = $r;

	return array('card' => 'fighters', 'built' => $built, 'axes' => $axes,
	             'best' => $rar);
}

/** The Arena: how often, how well, and the one they could not shake. */
function wrapped_card_arena($conn, $uid, $year) {
	$col = wrapped_when($conn, 'dhc_arena_battles', array('started_at'));
	if ($col === '' || !wrapped_has($conn, 'dhc_arena_battles', 'attacker_id')) return null;
	$w = wrapped_in_year($col, $year);
	$r = wrapped_one($conn, "SELECT COUNT(*) AS n, SUM(outcome = 1) AS wins
	                           FROM dhc_arena_battles
	                          WHERE attacker_id = " . (int)$uid . " AND outcome <> 0 AND $w");
	$sent = $r ? (int)$r['n'] : 0;
	$held = (int)wrapped_num($conn, "SELECT COUNT(*) FROM dhc_arena_battles
	                                  WHERE defender_id = " . (int)$uid . "
	                                    AND outcome = 2 AND $w");
	if ($sent <= 0 && $held <= 0) return null;
	$chain = wrapped_has($conn, 'dhc_arena_battles', 'best_chain')
	       ? (int)wrapped_num($conn, "SELECT MAX(best_chain) FROM dhc_arena_battles
	                                   WHERE attacker_id = " . (int)$uid . " AND $w") : 0;

	/*
	 * THE PEOPLE, NOT THE TALLY.
	 *
	 * "Show your opponents... like arch nemesis, tormentor, instigator,
	 * sitting duck and feature their avatar and their deadliest fighter
	 * by actual performance."
	 *
	 * dhca_standouts() is the same call the rival picker makes, so the
	 * four chips here are the four chips there -- a year in review that
	 * named a different nemesis from the Arena would be its own bug.
	 * ALL TIME, not this year: a grudge does not reset in January, and
	 * the function has no year argument because the Arena does not
	 * think in them.
	 */
	/*
	 * ONE CARD PER PERSON, however many chips they hold.
	 *
	 * The nemesis is very often also the tormentor -- whoever you fight
	 * most is usually whoever you have the most record against -- and
	 * drawing that as two cards printed the same face, name and Fighter
	 * twice side by side. The rival picker handles it by putting both
	 * chips on one card and this does the same.
	 *
	 * The Fighter shown is their best by TRAITS, for the same reason the
	 * owner reversed his own axes: a record over few battles skews, and
	 * an opponent's sample is smaller still.
	 */
	$foes = array();
	if (function_exists('dhca_standouts')) {
		$labels = array('nemesis' => 'Arch nemesis', 'tormentor' => 'Tormentor',
		                'duck' => 'Sitting duck', 'instigator' => 'Instigator');
		try { $st = dhca_standouts($conn, $uid); } catch (\Throwable $e) {
			$b =& wrapped_errbuf(); $b[] = 'dhca_standouts: ' . $e->getMessage(); $st = array();
		}
		$by = array();
		foreach ($labels as $k => $label) {
			if (empty($st[$k])) continue;
			$o = $st[$k]; $oid = (int)$o['user_id'];
			if (isset($by[$oid])) { $by[$oid]['tags'][] = $label; continue; }
			$by[$oid] = array(
				'tags' => array($label),
				'username' => $o['username'], 'discord_id' => $o['discord_id'],
				'avatar' => $o['avatar'],
				'my_wins' => (int)($o['my_wins'] ?? 0),
				'their_wins' => (int)($o['their_wins'] ?? 0),
				'battles' => (int)($o['battles'] ?? 0),
				'key' => $k,
			);
		}
		$rarity = function_exists('dhcf_rarity') ? dhcf_rarity() : array();
		foreach ($by as $oid => $row) {
			$row['fighter'] = null; $row['fighter_value'] = 0;
			$theirs = wrapped_rows($conn,
				"SELECT id, serial, name, traits, rarity_score FROM dhc_fighters
				  WHERE user_id = $oid"
				. (wrapped_has($conn, 'dhc_fighters', 'disassembled_at')
				   ? ' AND disassembled_at IS NULL' : ''));
			$bestV = -1;
			foreach ($theirs as $t) {
				$tr = json_decode((string)$t['traits'], true);
				if (!is_array($tr) || !function_exists('dhcf_rank_values')) continue;
				try { $rv = dhcf_rank_values($tr, (int)$t['rarity_score']); }
				catch (\Throwable $e) { continue; }
				$v = isset($rv['might']) ? (float)$rv['might'] : 0;
				if ($v > $bestV) { $bestV = $v; $row['fighter'] = $t; }
			}
			if ($bestV > 0) $row['fighter_value'] = (int)round($bestV);
			$foes[] = $row;
		}
	}
	return array('card' => 'arena', 'sent' => $sent,
	             'wins' => $r ? (int)$r['wins'] : 0, 'held' => $held,
	             'chain' => $chain, 'foes' => $foes);
}

/** The bosses: damage is the number people remember. */
function wrapped_card_bosses($conn, $uid, $year) {
	if (!wrapped_has($conn, 'dhc_boss_runs', 'user_id')) return null;
	$col = wrapped_when($conn, 'dhc_boss_runs', array('started_at', 'day'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$dealt = wrapped_has($conn, 'dhc_boss_runs', 'dealt') ? 'SUM(dealt)' : '0';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, $dealt AS dealt, MAX(wave) AS wave
	                           FROM dhc_boss_runs WHERE user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['runs'] <= 0) return null;

	/*
	 * WHICH BOSSES, AND HOW MANY TIMES EACH.
	 *
	 * "For bosses taken down, show each boss and how many times the
	 * player took them down." The kill is recorded on dhc_boss_day --
	 * boss_key, killed_by, killed_at -- not on the run, because a boss
	 * is killed once by whoever lands the blow. dhcb_boss() turns the
	 * key into the name and art the Bosses page already draws.
	 */
	$kills = array();
	if (wrapped_has($conn, 'dhc_boss_day', 'killed_by')) {
		$kcol = wrapped_when($conn, 'dhc_boss_day', array('killed_at', 'day'));
		$kw   = $kcol === '' ? '1=1' : wrapped_in_year($kcol, $year);
		foreach (wrapped_rows($conn, "SELECT boss_key, COUNT(*) AS n FROM dhc_boss_day
		                               WHERE killed_by = " . (int)$uid . "
		                                 AND killed_at IS NOT NULL AND $kw
		                            GROUP BY boss_key ORDER BY n DESC") as $k) {
			$bk = function_exists('dhcb_boss') ? dhcb_boss((string)$k['boss_key']) : null;
			$kills[] = array('key' => (string)$k['boss_key'], 'n' => (int)$k['n'],
			                 'name' => ($bk && !empty($bk['name'])) ? $bk['name']
			                           : (string)$k['boss_key'],
			                 /* dhcb_art() is the same path the Bosses page draws. */
			                 'art'  => function_exists('dhcb_art')
			                           ? (string)dhcb_art((string)$k['boss_key']) : '',
			                 'rank' => $bk && isset($bk['rank']) ? (int)$bk['rank'] : 0);
		}
	}
	$total = 0; foreach ($kills as $k) $total += $k['n'];
	return array('card' => 'bosses', 'runs' => (int)$r['runs'],
	             'dealt' => (int)$r['dealt'], 'wave' => (int)$r['wave'],
	             'kills' => $total, 'bosses' => $kills);
}

/** Everything earned, by project currency. */
function wrapped_card_earned($conn, $uid, $year) {
	$col = wrapped_when($conn, 'transactions', array('date_created'));
	if ($col === '') return null;
	$w = wrapped_in_year("t.$col", $year);
	$rows = wrapped_rows($conn, "SELECT p.currency, SUM(t.amount) AS total, COUNT(*) AS n
	                               FROM transactions t
	                         INNER JOIN projects p ON p.id = t.project_id
	                              WHERE t.user_id = " . (int)$uid . "
	                                AND t.type = 'credit' AND $w
	                           GROUP BY p.currency ORDER BY total DESC LIMIT 12");
	if (!$rows) return null;
	$best = wrapped_one($conn, "SELECT DATE(`$col`) AS d, SUM(amount) AS total
	                              FROM transactions
	                             WHERE user_id = " . (int)$uid . " AND type = 'credit'
	                               AND " . wrapped_in_year($col, $year) . "
	                          GROUP BY DATE(`$col`) ORDER BY total DESC LIMIT 1");
	return array('card' => 'earned', 'currencies' => $rows, 'best_day' => $best);
}

/**
 * WHEN YOU PLAY -- and it has to be PLAYS, not payouts.
 *
 * This was one query against `transactions`, which is every credit and
 * debit on the account. Most of those are not the player doing
 * anything: staking distributions, leaderboard payouts and bounty
 * splits are written by crons, all at the same hour, against everyone
 * at once. So the card confidently named a peak hour that was really
 * the hour the server pays people, and called it "every hour you were
 * on the platform".
 *
 * It is now an hour histogram over the things a player DID, taken from
 * the platform's own definition of a play in activity-sources-lib.php
 * -- the same fourteen sources the Activity leaderboard counts, with
 * that file's hard-won column names, since no two of these tables
 * agree on what the clock column is called.
 *
 * TRANSACTIONS SURVIVE ONLY AS bonus = 1, the daily claim, which is a
 * button somebody presses. Every other credit is excluded on purpose.
 *
 * A source whose table is missing is skipped, not fatal, and the card
 * reports how many sources it managed to read so a thin answer is
 * visible as a thin answer.
 */
function wrapped_card_clock($conn, $uid, $year) {
	$uid = (int)$uid;
	/* table, clock column, user column, extra WHERE, optional join.
	   Column names from activity-sources-lib.php: skull_racer_runs is
	   created_at and NOT date_created, dhc_arena_battles is started_at,
	   raids and missions are created_date. */
	$src = array(
		array('transactions', 'date_created', 'user_id', "type = 'credit' AND bonus = 1", ''),
		array('missions', 'created_date', 'user_id', 'status IN (1,2)', ''),
		array('scores', 'date_created', 'user_id', '1=1', ''),
		array('cryptcrawls', 'date_created', 'user_id', "status IN ('won','lost')", ''),
		array('cryptconquests', 'date_created', 'user_id', "status IN ('won','lost')", ''),
		array('skull_racer_runs', 'created_at', 'user_id', '1=1', ''),
		array('obscura_scores', 'date_created', 'user_id', '1=1', ''),
		array('guardians_scores', 'date_created', 'user_id', '1=1', ''),
		array('guardians_runs', 'started_at', 'user_id', '1=1', ''),
		array('encounters', 'date_created', 'user_id', '1=1', ''),
		array('dhc_fighters', 'created_at', 'user_id', '1=1', ''),
		array('dhc_trait_drops', 'awarded_at', 'user_id', '1=1', ''),
	);
	$bars = array_fill(0, 24, 0); $read = 0;
	foreach ($src as $sx) {
		list($tbl, $col, $ucol, $and) = array($sx[0], $sx[1], $sx[2], $sx[3]);
		if (!wrapped_has($conn, $tbl, $ucol) || !wrapped_has($conn, $tbl, $col)) continue;
		$w = wrapped_in_year($col, $year);
		$rows = wrapped_rows($conn, "SELECT HOUR(`$col`) AS h, COUNT(*) AS n
		                               FROM `$tbl`
		                              WHERE `$ucol` = $uid AND $and AND $w
		                           GROUP BY HOUR(`$col`)");
		if ($rows === array()) continue;
		$read++;
		foreach ($rows as $r) $bars[max(0, min(23, (int)$r['h']))] += (int)$r['n'];
	}
	/* The three that need a join to reach a user. */
	$joined = array(
		array("SELECT HOUR(e.resolved_date) AS h, COUNT(*) AS n
		         FROM gauntlets_encounters e
		         INNER JOIN gauntlets g ON g.id = e.run_id
		        WHERE g.user_id = $uid AND e.outcome <> 'pending'
		          AND %s GROUP BY HOUR(e.resolved_date)",
		      'gauntlets_encounters', 'resolved_date', 'e.resolved_date'),
		array("SELECT HOUR(ra.created_date) AS h, COUNT(*) AS n
		         FROM raids ra
		         INNER JOIN realms my ON my.id = ra.offense_id
		        WHERE my.user_id = $uid AND %s GROUP BY HOUR(ra.created_date)",
		      'raids', 'created_date', 'ra.created_date'),
		array("SELECT HOUR(b.started_at) AS h, COUNT(*) AS n
		         FROM dhc_arena_battles b
		        WHERE b.attacker_id = $uid AND %s GROUP BY HOUR(b.started_at)",
		      'dhc_arena_battles', 'started_at', 'b.started_at'),
	);
	foreach ($joined as $j) {
		if (!wrapped_has($conn, $j[1], $j[2])) continue;
		$rows = wrapped_rows($conn, sprintf($j[0], wrapped_in_year($j[3], $year)));
		if ($rows === array()) continue;
		$read++;
		foreach ($rows as $r) $bars[max(0, min(23, (int)$r['h']))] += (int)$r['n'];
	}
	$peak = 0; $peakH = 0; $total = 0;
	foreach ($bars as $h => $n) {
		$total += $n;
		if ($n > $peak) { $peak = $n; $peakH = $h; }
	}
	if ($total <= 0) return null;
	return array('card' => 'clock', 'bars' => $bars, 'peak_hour' => $peakH,
	             'peak' => $peak, 'total' => $total, 'sources' => $read);
}

/** Gauntlets swept. */
function wrapped_card_gauntlets($conn, $uid, $year) {
	if (!wrapped_has($conn, 'gauntlets_encounters', 'run_id')) return null;
	$col = wrapped_when($conn, 'gauntlets_encounters', array('resolved_date'));
	if ($col === '') return null;
	$w = wrapped_in_year("e.$col", $year);
	$r = wrapped_one($conn, "SELECT COUNT(*) AS fights, SUM(e.outcome = 'win') AS wins
	                           FROM gauntlets_encounters e
	                     INNER JOIN gauntlets g ON g.id = e.run_id
	                          WHERE g.user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['fights'] <= 0) return null;

	/*
	 * WHO YOU KEPT RUNNING INTO.
	 *
	 * "Show NFTs of the opponents you battled most, including the
	 * avatar of the owner." The encounter stores opponent_nft_id, so
	 * the card can draw the actual card you fought and say whose it
	 * is -- a Gauntlet is somebody else's NFT standing in for them.
	 * getIPFS() is the same image the rest of the platform draws.
	 */
	$foes = array();
	if (wrapped_has($conn, 'gauntlets_encounters', 'opponent_nft_id')) {
		foreach (wrapped_rows($conn,
			"SELECT e.opponent_nft_id AS nft_id, COUNT(*) AS n,
			        n.name AS nft_name, n.ipfs, n.collection_id, c.project_id,
			        u.id AS owner_id, u.username, u.discord_id, u.avatar
			   FROM gauntlets_encounters e
			   INNER JOIN gauntlets g      ON g.id = e.run_id
			   INNER JOIN nfts n           ON n.id = e.opponent_nft_id
			    LEFT JOIN collections c    ON c.id = n.collection_id
			    LEFT JOIN users u          ON u.id = n.user_id
			  WHERE g.user_id = " . (int)$uid . " AND $w
			  GROUP BY e.opponent_nft_id, n.name, n.ipfs, n.collection_id, c.project_id,
			           u.id, u.username, u.discord_id, u.avatar
			  ORDER BY n DESC LIMIT 8") as $f) {
			$img = '';
			if (function_exists('getIPFS') && !empty($f['ipfs'])) {
				try { $img = (string)getIPFS($f['ipfs'], $f['collection_id'], $f['project_id']); }
				catch (\Throwable $e) { $img = ''; }
			}
			/* NO ART, NO CARD. An empty src does not reliably fire onerror
			   -- browsers resolve "" against the page rather than failing --
			   so a dead NFT sat in the row as an empty bordered box. The
			   opponent still counts toward the figures above; it just has
			   nothing to show. */
			if ($img === '') continue;
			$foes[] = array('nft_id' => (int)$f['nft_id'], 'n' => (int)$f['n'],
			                'nft_name' => (string)$f['nft_name'], 'img' => $img,
			                'username' => (string)($f['username'] ?? ''),
			                'discord_id' => (string)($f['discord_id'] ?? ''),
			                'avatar' => (string)($f['avatar'] ?? ''));
		}
	}
	return array('card' => 'gauntlets', 'fights' => (int)$r['fights'],
	             'wins' => (int)$r['wins'], 'foes' => $foes);
}

/* --------------------------------------------- the rest of the platform */

/*
 * EVERY OTHER GAME, EACH ONLY IF IT WAS PLAYED.
 *
 * "Overall the year end review is missing important platform
 * elements... If any of these are relevant to the player, they should
 * be included."
 *
 * One collector apiece rather than a generic one, because none of
 * these tables agree about anything: the column that records a result
 * is status, outcome, score, streak, wave or a time, and what is worth
 * saying about a run differs with the game. What they share is the
 * shape -- read, return null if there is nothing, never throw.
 */

/** Crypt Crawl and Crypt Conquest: same table shape, different game. */
function wrapped_card_crypt($conn, $uid, $year, $table, $label, $url) {
	if (!wrapped_has($conn, $table, 'user_id')) return null;
	$col = wrapped_when($conn, $table);
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	/*
	 * `status` IS A STRING, and this compared it to the number 2.
	 * Both games write 'active' / 'won' / 'lost' -- every leaderboard
	 * query in db.php reads SUM(status = 'won') -- so the comparison
	 * was either always false or, on an ENUM, counting whichever label
	 * happens to sit at index 2. The cleared count was not a count of
	 * anything.
	 */
	$won = wrapped_has($conn, $table, 'status') ? "SUM(status = 'won')" : '0';
	$carb = wrapped_has($conn, $table, 'carbon_earned') ? 'SUM(carbon_earned)' : '0';
	/* How deep a run got. The two games name it differently. */
	$depth = '';
	foreach (array('rooms_cleared', 'enemies_defeated') as $c) {
		if (wrapped_has($conn, $table, $c)) { $depth = $c; break; }
	}
	$dsel = ($depth !== '') ? "MAX(`$depth`)" : '0';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, $won AS wins, $carb AS carbon,
	                                $dsel AS best
	                           FROM `$table` WHERE user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['runs'] <= 0) return null;

	/*
	 * EVERY DEPTH REACHED, WITH THE ART THAT DEPTH IS PLAYED AGAINST.
	 *
	 * Both games already map a depth to a backdrop -- Crypt Crawl's
	 * cryptcrawlRoomThemeFile() and Crypt Conquest's
	 * cryptconquestKingdomThemeFile(), both returning a file under
	 * images/themes/ -- and the game itself paints it behind the run.
	 * So "theme backgrounds for levels with counts of how many times
	 * beat" is the art that is already there, keyed on a number the
	 * table already stores.
	 *
	 * BEATEN, NOT REACHED: a run that got to depth 7 beat 1 through 6,
	 * so the count for a depth is every run that got at least that far.
	 */
	$levels = array();
	$fn = ($table === 'cryptcrawls') ? 'cryptcrawlRoomThemeFile'
	                                 : 'cryptconquestKingdomThemeFile';
	if ($depth !== '' && (int)$r['best'] > 0 && function_exists($fn)) {
		$hit = array();
		foreach (wrapped_rows($conn, "SELECT `$depth` AS d, COUNT(*) AS n
		                                FROM `$table` WHERE user_id = " . (int)$uid . "
		                                 AND $w GROUP BY `$depth`") as $row) {
			$hit[(int)$row['d']] = (int)$row['n'];
		}
		/*
		 * CONSECUTIVE DEPTHS SHARE A BACKDROP, so they share a card.
		 *
		 * Neither theme function is one-image-per-level: the pool is
		 * smaller than the ladder and the mapping repeats, which drew
		 * "Room 14 x26" beside an identical "Room 15 x25". Runs of
		 * depths on the same file collapse into one band labelled with
		 * its range.
		 *
		 * THE COUNT IS THE BAND'S FIRST LEVEL -- the number of runs that
		 * reached the band at all. Per-level counts only fall as you go
		 * deeper, so the first is the whole band's reach and the last
		 * would undercount it.
		 */
		$best = min((int)$r['best'], 40);
		for ($d = 1; $d <= $best; $d++) {
			$n = 0;
			foreach ($hit as $reached => $c) if ($reached >= $d) $n += $c;
			if ($n <= 0) continue;
			try { $art = (string)$fn($d); } catch (\Throwable $e) { continue; }
			if ($art === '') continue;
			$k = count($levels) - 1;
			if ($k >= 0 && $levels[$k]['art'] === 'images/themes/' . $art) {
				$levels[$k]['to'] = $d;
				continue;
			}
			$levels[] = array('level' => $d, 'to' => $d, 'n' => $n,
			                  'art' => 'images/themes/' . $art);
		}
	}
	return array('card' => 'crypt', 'game' => $table, 'label' => $label, 'url' => $url,
	             'runs' => (int)$r['runs'], 'wins' => (int)$r['wins'],
	             'carbon' => (int)$r['carbon'], 'best' => (int)$r['best'],
	             'levels' => $levels);
}
function wrapped_card_cryptcrawl($conn, $uid, $year) {
	return wrapped_card_crypt($conn, $uid, $year, 'cryptcrawls', 'Crypt Crawl', 'cryptcrawl.php');
}
function wrapped_card_cryptconquest($conn, $uid, $year) {
	return wrapped_card_crypt($conn, $uid, $year, 'cryptconquests', 'Crypt Conquest',
	                          'cryptconquest.php');
}

/**
 * OBSCURA IS A TEST OF COLLECTIONS, NOT OF YOUR OWN WALLET.
 *
 * The first version of this card showed a hand of the PLAYER'S OWN
 * NFTs and called it "art from your own wallet" -- which is not what
 * the game does. obscuraPickPuzzle() samples the whole `nfts` table at
 * random, crops one piece, and asks WHICH COLLECTION it came from,
 * with decoy collections drawn from everything that holds NFTs. The
 * player's holdings never enter into it.
 *
 * So the number is collections identified, and the art beside it is
 * the catalogue they were tested against -- one representative piece
 * per collection, resolved the way Obscura resolves its own art
 * (obscuraLocalArt(), the local cache the crop is cut from), falling
 * back to getIPFS() if that library is not loaded.
 *
 * WHICH ONES THEY GOT RIGHT IS NOT RECORDED. obscura_runs holds only
 * the CURRENT puzzle, and seen_collections is a per-run no-repeat list
 * that is wiped when the run ends. Logging each answer is the change
 * that would make this card personal.
 */
function wrapped_card_obscura($conn, $uid, $year) {
	if (!wrapped_has($conn, 'obscura_scores', 'user_id')) return null;
	$col = wrapped_when($conn, 'obscura_scores');
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$sol = wrapped_has($conn, 'obscura_scores', 'solves') ? 'SUM(solves)' : '0';
	$str = wrapped_has($conn, 'obscura_scores', 'streak') ? 'MAX(streak)' : '0';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, $sol AS solves, $str AS streak
	                           FROM obscura_scores WHERE user_id = " . (int)$uid . " AND $w");
	if (!$r || ((int)$r['runs'] <= 0 && (int)$r['solves'] <= 0)) return null;

	$cols = array();
	foreach (wrapped_rows($conn,
		"SELECT c.id, c.name, p.name AS project, MIN(n.id) AS nft_id
		   FROM collections c
		   INNER JOIN nfts n ON n.collection_id = c.id
		   INNER JOIN projects p ON p.id = c.project_id
		  GROUP BY c.id, c.name, p.name ORDER BY RAND() LIMIT 24") as $c) {
		$img = '';
		if (function_exists('obscuraArtForNft')) {
			try { $img = (string)obscuraArtForNft($conn, (int)$c['nft_id']); }
			catch (\Throwable $e) { $img = ''; }
		}
		if ($img === '') continue;
		$cols[] = array('id' => (int)$c['id'], 'name' => (string)$c['name'],
		                'project' => (string)$c['project'], 'img' => $img);
		if (count($cols) >= 10) break;
	}
	return array('card' => 'obscura', 'runs' => (int)$r['runs'],
	             'solves' => (int)$r['solves'], 'streak' => (int)$r['streak'],
	             'collections' => $cols);
}

/** Skull Racer: the fastest lap is what a racer remembers. */
function wrapped_card_racer($conn, $uid, $year) {
	if (!wrapped_has($conn, 'skull_racer_runs', 'user_id')) return null;
	$col = wrapped_when($conn, 'skull_racer_runs', array('created_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$lap  = wrapped_has($conn, 'skull_racer_runs', 'fastest_lap') ? 'MIN(fastest_lap)' : '0';
	$laps = wrapped_has($conn, 'skull_racer_runs', 'laps') ? 'SUM(laps)' : '0';
	/* THE RACE AS WELL AS THE LAP. total_time is the whole race; a
	   fastest lap on its own does not say how a race went. NULLIF so a
	   zero-time row -- a run that never finished -- cannot win. */
	$race = wrapped_has($conn, 'skull_racer_runs', 'total_time')
	      ? 'MIN(NULLIF(total_time, 0))' : '0';
	$carb = wrapped_has($conn, 'skull_racer_runs', 'carbon_earned') ? 'SUM(carbon_earned)' : '0';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, $lap AS best, $laps AS laps,
	                                $race AS race, $carb AS carbon
	                           FROM skull_racer_runs WHERE user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['runs'] <= 0) return null;
	return array('card' => 'racer', 'runs' => (int)$r['runs'],
	             'best_lap' => (float)$r['best'], 'best_race' => (float)$r['race'],
	             'laps' => (int)$r['laps'], 'carbon' => (int)$r['carbon']);
}

/**
 * Monstrocity: a level-based run, scored.
 *
 * TWO GAMES SHARE THE `scores` TABLE, which this was not accounting
 * for. Monstrocity rows are project_id = 36 and Skull Swap rows are
 * project_id = 0 -- see the two leaderboard queries in db.php, one
 * filtered on each -- so an unfiltered count reported a Skull Swap
 * high score as a Monstrocity one.
 *
 * AND A ROW IS NOT A RUN. saveMonstrocityScore() upserts: one row per
 * player per reward cycle, with `attempts` counting the completions
 * inside it and reward = 1 marking a cycle already paid out. So
 * COUNT(*) is cycles played and SUM(attempts) is runs.
 *
 * WHERE THE CARBON IS, and why it is not on this card: Monstrocity
 * does not pay per run. It pays monthly leaderboard placements, via
 * logCredit() into `transactions`, and that row records the currency
 * and nothing about where the credit came from -- no game key, no
 * score id, every source column zero. There is no query that separates
 * a Monstrocity payout from a staking one. Crypt Crawl and Skull Racer
 * show CARBON because their own run rows store it; this one cannot
 * without a schema change.
 */
function wrapped_card_monstrocity($conn, $uid, $year) {
	if (!wrapped_has($conn, 'scores', 'user_id')) return null;
	$col = wrapped_when($conn, 'scores', array('date_created'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$lvl = wrapped_has($conn, 'scores', 'level') ? 'MAX(level)' : '0';
	$att = wrapped_has($conn, 'scores', 'attempts') ? 'SUM(attempts)' : '0';
	$pj  = wrapped_has($conn, 'scores', 'project_id') ? " AND project_id = 36" : '';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS cycles, $att AS runs, MAX(score) AS best,
	                                $lvl AS level, SUM(score) AS total
	                           FROM scores WHERE user_id = " . (int)$uid . "$pj AND $w");
	if (!$r || (int)$r['cycles'] <= 0) return null;

	/*
	 * EVERY ENEMY BEATEN ON THE WAY TO THE BEST LEVEL.
	 *
	 * The ladder is fixed and server-side: monstrocity.php walks
	 * opponentsConfig in order, so level N is always the Nth entry --
	 * the fourteen base characters first, then the same fourteen as
	 * Leaders. The roster is monstrocity-default-characters.php, the
	 * one file both the game and the asset endpoint read, and art is
	 * images/monstrocity/monstrocity/<base|leader>/<slug>.png.
	 *
	 * TIMES BEATEN: a cycle that reached level N beat 1 through N-1, so
	 * the count for a level is every cycle that got at least that far.
	 * It cannot be finer than that -- `scores` keeps one row per reward
	 * cycle with the BEST level in it, not a row per run.
	 */
	$ladder = array();
	$file = dirname(__DIR__) . '/monstrocity-default-characters.php';
	if ((int)$r['level'] > 0 && is_file($file) && function_exists('monstrocity_char_slug')) {
		$roster = @include $file;
		if (is_array($roster) && $roster) {
			$hit = array();
			foreach (wrapped_rows($conn, "SELECT level AS l, COUNT(*) AS n FROM scores
			                               WHERE user_id = " . (int)$uid . "$pj AND $w
			                            GROUP BY level") as $row) {
				$hit[(int)$row['l']] = (int)$row['n'];
			}
			$n_base = count($roster);
			$best = min((int)$r['level'], $n_base * 2);
			for ($lv = 1; $lv <= $best; $lv++) {
				$c = $roster[($lv - 1) % $n_base];
				$tier = ($lv > $n_base) ? 'leader' : 'base';
				$beat = 0;
				foreach ($hit as $reached => $k) if ($reached >= $lv) $beat += $k;
				if ($beat <= 0) continue;
				$ladder[] = array(
					'level' => $lv, 'n' => $beat, 'tier' => $tier,
					'name' => (string)$c['name'],
					'art' => 'images/monstrocity/monstrocity/' . $tier . '/'
					       . monstrocity_char_slug((string)$c['name']) . '.png');
			}
		}
	}
	return array('card' => 'monstrocity', 'cycles' => (int)$r['cycles'],
	             'runs' => (int)$r['runs'], 'best' => (int)$r['best'],
	             'level' => (int)$r['level'], 'total' => (int)$r['total'],
	             'ladder' => $ladder);
}

/**
 * MONSTROCITY BOSSES -- the raid boss, not the DHC one.
 *
 * Two different boss systems share the word. wrapped_card_bosses()
 * above is DHC's (dhc_boss_day, one kill per day). This is
 * Monstrocity's: `encounters` logs a row per player per boss with the
 * damage they put in, and distributeBounties() pays out against
 * exactly those rows. So "damage inflicted" is recorded per boss and
 * was nowhere on the page.
 *
 * ART is one flat folder shared by every theme --
 * images/monstrocity/bosses/<slug>.<extension> -- with the extension
 * stored on the boss row, because not all of them are png. The slug is
 * the boss name reduced the way monstrocity_boss_slug() reduces it;
 * get-bosses.php open-codes the same reduction, and the fallback here
 * matches it so a missing art library costs the slide its images and
 * not its numbers.
 */
function wrapped_card_mboss($conn, $uid, $year) {
	if (!wrapped_has($conn, 'encounters', 'damage_dealt')) return null;
	if (!wrapped_has($conn, 'bosses', 'name')) return null;
	$col = wrapped_when($conn, 'encounters', array('date_created'));
	if ($col === '') return null;
	$w   = wrapped_in_year('e.' . $col, $year);
	$ext = wrapped_has($conn, 'bosses', 'extension') ? 'b.extension' : "'png'";
	$thm = wrapped_has($conn, 'bosses', 'theme') ? 'b.theme' : "''";
	$rows = wrapped_rows($conn,
		"SELECT b.id, b.name, $ext AS ext, $thm AS theme, p.name AS project,
		        COUNT(*) AS fights, SUM(e.damage_dealt) AS dmg, MAX(e.damage_dealt) AS best
		   FROM encounters e
		   INNER JOIN bosses b ON b.id = e.boss_id
		   LEFT JOIN projects p ON p.id = b.project_id
		  WHERE e.user_id = " . (int)$uid . " AND $w
		  GROUP BY b.id, b.name, $ext, $thm, p.name
		  ORDER BY dmg DESC LIMIT 12");
	if (!$rows) return null;
	$total = 0; $fights = 0;
	foreach ($rows as $i => $r) {
		$total  += (int)$r['dmg'];
		$fights += (int)$r['fights'];
		$name = (string)$r['name'];
		if (function_exists('monstrocity_boss_slug')) {
			$slug = monstrocity_boss_slug($name);
		} else {
			$slug = strtolower($name);
			$slug = preg_replace(array('/\s+/', "/'/", '/[^a-z0-9\-]+/', '/-+/'),
			                     array('-', '', '-', '-'), $slug);
			$slug = trim($slug, '-');
		}
		$e = preg_replace('/[^a-z0-9]/', '', strtolower((string)$r['ext']));
		$rows[$i]['art'] = ($slug !== '')
			? 'images/monstrocity/bosses/' . $slug . '.' . ($e !== '' ? $e : 'png') : '';
		$rows[$i]['dmg'] = (int)$r['dmg'];
		$rows[$i]['best'] = (int)$r['best'];
		$rows[$i]['fights'] = (int)$r['fights'];
	}
	return array('card' => 'mboss', 'bosses' => $rows,
	             'damage' => $total, 'fights' => $fights);
}

/** Realm Guardians: waves held is the score. */
function wrapped_card_guardians($conn, $uid, $year) {
	if (!wrapped_has($conn, 'guardians_runs', 'user_id')) return null;
	$col = wrapped_when($conn, 'guardians_runs', array('started_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, MAX(wave) AS best
	                           FROM guardians_runs WHERE user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['runs'] <= 0) return null;
	return array('card' => 'guardians', 'runs' => (int)$r['runs'], 'wave' => (int)$r['best']);
}

/**
 * Raids: fought from both sides, so both are counted.
 *
 * offense_id AND defense_id ARE REALM IDS, NOT USER IDS. This counted
 * `WHERE offense_id = $uid`, which matched raids whose attacking realm
 * happened to carry the same id as the player -- a number that looked
 * entirely plausible and meant nothing. Every raid query in db.php
 * joins realms to reach a user; so does this one now.
 *
 * "Against whom, where? How successful?" -- all three are recorded and
 * none were being read. outcome is 1 = taken, 2 = repelled, 0 = still
 * running (the three the raid leaderboard sums). The defending realm
 * names the opponent, and raids_locations names the ground each raid
 * was fought over.
 */
function wrapped_card_raids($conn, $uid, $year) {
	if (!wrapped_has($conn, 'raids', 'offense_id')) return null;
	if (!wrapped_has($conn, 'realms', 'user_id')) return null;
	$col = wrapped_when($conn, 'raids', array('created_date'));
	if ($col === '') return null;
	$w   = wrapped_in_year('ra.' . $col, $year);
	$uid = (int)$uid;
	$oc  = wrapped_has($conn, 'raids', 'outcome');
	/* One pass per side. $mine is the realm that is the player's. */
	$tally = function ($mine) use ($conn, $uid, $w, $oc) {
		$won  = $oc ? "SUM(ra.outcome = 1)" : '0';
		$lost = $oc ? "SUM(ra.outcome = 2)" : '0';
		$open = $oc ? "SUM(ra.outcome = 0)" : '0';
		$r = wrapped_one($conn, "SELECT COUNT(*) AS n, $won AS won, $lost AS lost,
		                                $open AS still
		                           FROM raids ra
		                     INNER JOIN realms my ON my.id = ra.$mine
		                          WHERE my.user_id = $uid AND $w");
		return $r ? array('n' => (int)$r['n'], 'won' => (int)$r['won'],
		                  'lost' => (int)$r['lost'], 'still' => (int)$r['still'])
		          : array('n' => 0, 'won' => 0, 'lost' => 0, 'still' => 0);
	};
	$sent = $tally('offense_id');
	$took = $tally('defense_id');
	if ($sent['n'] <= 0 && $took['n'] <= 0) return null;

	/*
	 * WHO. Both sides in one list, because the player's year is "me and
	 * this person", not two separate rankings -- the same neighbour is
	 * usually on both. `hit` is raids sent at them, `back` is theirs.
	 */
	$foes = array();
	foreach (array('offense_id' => 'hit', 'defense_id' => 'back') as $mine => $key) {
		$their = ($mine === 'offense_id') ? 'defense_id' : 'offense_id';
		$won = $oc ? "SUM(ra.outcome = 1)" : '0';
		$rows = wrapped_rows($conn,
			"SELECT u.id, u.username, u.discord_id, u.avatar, th.name AS realm,
			        th.theme_id, COUNT(*) AS n, $won AS won
			   FROM raids ra
			   INNER JOIN realms my ON my.id = ra.$mine
			   INNER JOIN realms th ON th.id = ra.$their
			   INNER JOIN users  u  ON u.id  = th.user_id
			  WHERE my.user_id = $uid AND u.id <> $uid AND $w
			  GROUP BY u.id, u.username, u.discord_id, u.avatar, th.name, th.theme_id
			  ORDER BY n DESC LIMIT 8");
		foreach ($rows as $r) {
			$oid = (int)$r['id'];
			if (!isset($foes[$oid])) {
				$foes[$oid] = array('id' => $oid, 'username' => (string)$r['username'],
				                    'discord_id' => $r['discord_id'], 'avatar' => $r['avatar'],
				                    'realm' => (string)$r['realm'],
				                    'theme_img' => ((int)$r['theme_id'] > 0)
				                        ? 'images/themes/' . (int)$r['theme_id'] . '.jpg' : '',
				                    'hit' => 0, 'back' => 0, 'took' => 0, 'held' => 0);
			}
			$foes[$oid][$key] = (int)$r['n'];
			/* Raids I won against them, and raids of theirs that landed. */
			if ($key === 'hit') $foes[$oid]['took'] = (int)$r['won'];
			else                $foes[$oid]['held'] = (int)$r['n'] - (int)$r['won'];
		}
	}
	$foes = array_values($foes);
	usort($foes, function ($a, $b) {
		return ($b['hit'] + $b['back']) - ($a['hit'] + $a['back']);
	});
	$foes = array_slice($foes, 0, 6);

	/*
	 * WHERE, AND IN WHICH DIRECTION.
	 *
	 * raids_locations logs a row per location level a raid moved:
	 * faction says whose realm it sat in, and `type` says which way it
	 * went. Both appear against the defender -- 'debit' is a level the
	 * attacker knocked off, 'credit' is one the defender GAINED when
	 * they repelled -- so filtering on faction alone counted a player's
	 * losses alongside their wins and called the total "tower x112".
	 * amount is always 1 at every call site, so a row is a level.
	 */
	$where = array();
	if (wrapped_has($conn, 'raids_locations', 'raid_id')) {
		$ty = wrapped_has($conn, 'raids_locations', 'type') ? " AND rx.type = 'debit'" : '';
		$where = wrapped_rows($conn,
			"SELECT l.name, l.type, COUNT(*) AS n
			   FROM raids_locations rx
			   INNER JOIN raids ra ON ra.id = rx.raid_id
			   INNER JOIN realms my ON my.id = ra.offense_id
			   INNER JOIN locations l ON l.id = rx.location_id
			  WHERE my.user_id = $uid AND rx.faction = 'defense'$ty AND $w
			  GROUP BY l.name, l.type ORDER BY n DESC LIMIT 7");
		foreach ($where as $i => $r) {
			$where[$i]['icon'] = 'icons/locations/' . (string)$r['name'] . '.png';
			$where[$i]['n'] = (int)$r['n'];
		}
	}
	return array('card' => 'raids', 'sent' => $sent, 'took' => $took,
	             'foes' => $foes, 'ground' => $where);
}

/**
 * Realms: not a run, a place -- so it reports what was built, and the
 * realm's own theme art is what makes the card worth looking at.
 */
function wrapped_card_realms($conn, $uid, $year) {
	if (!wrapped_has($conn, 'realms', 'user_id')) return null;
	$rows = wrapped_rows($conn, "SELECT r.id, r.name, r.theme_id, r.project_id,
	                                    p.name AS faction, p.currency
	                               FROM realms r
	                          LEFT JOIN projects p ON p.id = r.project_id
	                              WHERE r.user_id = " . (int)$uid . " LIMIT 6");
	if (!$rows) return null;
	/*
	 * A REALM IS A PLACE, SO THE CARD SHOWS THE PLACE.
	 *
	 * "No realm theme image? Faction? Faction icon? Most powerful
	 * location? ... So much is going on inside a realm to feature."
	 *
	 * The theme art is images/themes/<theme_id>.jpg, the path
	 * realms.php builds for its own preview. The faction is the
	 * realm's project -- getRealmFaction() returns exactly project_id
	 * -- and its icon is the currency icon, which is the convention
	 * every other payout on the platform uses.
	 */
	foreach ($rows as $i => $r) {
		$rid = (int)$r['id'];
		$rows[$i]['theme_img'] = ((int)$r['theme_id'] > 0)
			? 'images/themes/' . (int)$r['theme_id'] . '.jpg' : '';
		$rows[$i]['icon'] = !empty($r['currency'])
			? 'icons/' . strtolower((string)$r['currency']) . '.png' : '';
		$rows[$i]['locations'] = array();
		$rows[$i]['defense'] = 0; $rows[$i]['offense'] = 0;
		if (!wrapped_has($conn, 'realms_locations', 'realm_id')) continue;
		$def = wrapped_has($conn, 'realms_locations', 'defense') ? 'rl.defense' : '0';
		$off = wrapped_has($conn, 'realms_locations', 'offense') ? 'rl.offense' : '0';
		$locs = wrapped_rows($conn,
			"SELECT l.name, l.type, rl.level, $def AS defense, $off AS offense
			   FROM realms_locations rl
			   INNER JOIN locations l ON l.id = rl.location_id
			  WHERE rl.realm_id = $rid
			  ORDER BY rl.level DESC, l.name ASC LIMIT 12");
		/* icons/locations/<name>.png -- the same file realms.php builds
		   its own location icons from, keyed on the location's name. */
		foreach ($locs as $j => $l) {
			$locs[$j]['icon'] = 'icons/locations/' . (string)$l['name'] . '.png';
		}
		$rows[$i]['locations'] = $locs;
		foreach ($locs as $l) {
			$rows[$i]['defense'] += (int)$l['defense'];
			$rows[$i]['offense'] += (int)$l['offense'];
		}
	}
	return array('card' => 'realms', 'realms' => $rows);
}

/**
 * MISSIONS PROPER, not just the traits they happened to pay.
 *
 * There was a trait-source card for 'maxingo' and no Missions card at
 * all, which is the game itself missing while its side effect was
 * reported on. A mission is a quest run with NFTs sent on it, so the
 * card is the quests and the NFTs: missions(quest_id, user_id,
 * status), missions_nfts(mission_id, nft_id), quests(title, level,
 * reward).
 */
function wrapped_card_missions($conn, $uid, $year) {
	if (!wrapped_has($conn, 'missions', 'user_id')) return null;
	$col = wrapped_when($conn, 'missions', array('created_date'));
	if ($col === '') return null;
	$w = wrapped_in_year("m.$col", $year);
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, SUM(m.status = 2) AS done,
	                                MAX(q.level) AS level
	                           FROM missions m
	                      LEFT JOIN quests q ON q.id = m.quest_id
	                          WHERE m.user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['runs'] <= 0) return null;

	/*
	 * THE QUESTS THEMSELVES, WITH THEIR ART. The card used to put the
	 * NFTs sent out beside the list, which showed the same eight skulls
	 * every player sends on everything -- "show mission art and titles
	 * instead of nfts sent". A quest's art is
	 * images/missions/<slug>.<ext>, slug derived from the title by
	 * mission_art_slug() and the extension stored on the quest row;
	 * mp4 quests fall back to their gif still, which is what the
	 * mission list itself draws.
	 */
	$quests = wrapped_rows($conn, "SELECT q.title, q.level, q.extension, COUNT(*) AS n
	                                 FROM missions m
	                           INNER JOIN quests q ON q.id = m.quest_id
	                                WHERE m.user_id = " . (int)$uid . " AND $w
	                             GROUP BY q.title, q.level, q.extension
	                             ORDER BY n DESC LIMIT 12");
	foreach ($quests as $i => $q) {
		$quests[$i]['n'] = (int)$q['n'];
		$quests[$i]['art'] = '';
		if (!function_exists('mission_art_slug') || !function_exists('mission_art_url')) continue;
		$ext = function_exists('mission_art_ext')
			? mission_art_ext((string)$q['extension']) : (string)$q['extension'];
		if ($ext === '') continue;
		try { $quests[$i]['art'] = (string)mission_art_url(
			mission_art_slug((string)$q['title']), $ext); }
		catch (\Throwable $e) { $quests[$i]['art'] = ''; }
	}

	/*
	 * THE NFT PILE IS GONE FROM THIS CARD. It drew the eight crew sent
	 * out most, which on any established account is the same handful of
	 * skulls that go on everything -- the quests are what varied. The
	 * query that built it is deleted rather than disabled; the Gauntlets
	 * and Obscura cards still carry worked examples of reading
	 * missions_nfts-shaped joins if it is ever wanted back.
	 */
	return array('card' => 'missions', 'runs' => (int)$r['runs'],
	             'done' => (int)$r['done'], 'level' => (int)$r['level'],
	             'quests' => $quests);
}

/** Skull Swap, Drop Ship and Infiltration leave their mark in the
 *  trait ledger rather than a table of their own, so that is where
 *  they are counted from. */
/**
 * ONE CARD EACH, NOT ONE BAR CHART FOR FOUR GAMES.
 *
 * These were lumped into a single "and everywhere else" card with a
 * row apiece, which the owner called a cop out and was right to:
 * Skull Swap, Drop Ship and Infiltration are separate games and a bar
 * saying 59 is exactly the stat-in-the-corner this deck was meant to
 * stop doing. Each gets its own card, its own figure and the thing it
 * actually pays for, from dhcf_game().
 *
 * They are counted off dhc_trait_drops.source because none of them
 * has a results table of its own -- the trait ledger is where they
 * leave their mark.
 */
/**
 * THE TRAITS ONE SOURCE PAID -- the pile, with no card around it.
 *
 * Extracted from the old per-source card because almost every game on
 * the platform yields DHC traits and only four of them had a card
 * saying so. The other eleven already have a card of their own, so
 * what they paid belongs ON that card rather than as eleven more
 * slides. wrapped_build() attaches this to every card whose game is
 * in the ledger; see wrapped_card_drops().
 */
function wrapped_trait_pile($conn, $uid, $year, $source) {
	if (!wrapped_has($conn, 'dhc_trait_drops', 'source')) return null;
	$col = wrapped_when($conn, 'dhc_trait_drops', array('awarded_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	/* $source may be several keys -- see wrapped_card_dropship(). */
	$keys = array();
	foreach ((array)$source as $k) {
		$e = preg_replace('/[^a-z0-9_]/', '', strtolower($k));
		if ($e !== '') $keys[] = "'" . $e . "'";
	}
	if (!$keys) return null;
	$esc = trim($keys[0], "'");
	$in = 'source IN (' . implode(',', $keys) . ')';
	$rows = wrapped_rows($conn, "SELECT slug, category, COUNT(*) AS n FROM dhc_trait_drops
	                              WHERE user_id = " . (int)$uid . "
	                                AND $in AND $w
	                           GROUP BY slug, category ORDER BY n DESC LIMIT 200");
	if (!$rows) return null;
	$n = 0; $pieces = array();
	foreach ($rows as $r) {
		$n += (int)$r['n'];
		$pieces[] = array('slug' => $r['slug'], 'category' => $r['category'],
		                  'n' => (int)$r['n'],
		                  'tier' => wrapped_tier_of($r['category'], $r['slug']),
		                  'name' => wrapped_trait_name($r['category'], $r['slug']));
	}
	/*
	 * RARITY ORDER, AND THE SQL CANNOT DO IT.
	 *
	 * "Why not in rarity order?" -- because the only ORDER BY available
	 * here is the count. dhc_trait_drops stores the slug and nothing
	 * else about the trait: rarity is a property of the trait, so it
	 * arrives from dhcf_trait_info() one slug at a time, after the rows
	 * are already back. So the sort happens in PHP, on the tier that
	 * wrapped_tier_of() resolved, with the count as the tie-break.
	 *
	 * LIMIT 200, not 60: "seems like some are missing" was true twice
	 * over -- the page drew ten of them, and a rarity sort over a
	 * count-ordered top 60 would have hidden a lone Mythic below the
	 * cut. The limit still exists because the list is distinct slugs,
	 * not drops, and that is bounded by the trait set.
	 */
	$rank = array_flip(wrapped_tiers());
	usort($pieces, function ($a, $b) use ($rank) {
		$ra = isset($rank[$a['tier']]) ? $rank[$a['tier']] : 99;
		$rb = isset($rank[$b['tier']]) ? $rank[$b['tier']] : 99;
		if ($ra !== $rb) return $ra - $rb;
		return $b['n'] - $a['n'];
	});
	$g = function_exists('dhcf_game') ? dhcf_game($esc) : null;
	return array('source' => $esc, 'total' => $n, 'pieces' => $pieces,
	             'label' => ($g && !empty($g['label'])) ? $g['label'] : ucfirst($esc),
	             'trigger' => ($g && !empty($g['trigger'])) ? $g['trigger'] : '',
	             'category' => ($g && !empty($g['category'])) ? $g['category'] : '',
	             'url' => ($g && !empty($g['url'])) ? $g['url'] : '');
}

/**
 * THE COLLECTION YOU HOLD THE MOST OF.
 *
 * NOT YEAR-SCOPED, and that is deliberate: `nfts` records what is held
 * now, not when it was acquired, so there is no honest way to say
 * "this year". The card says what you hold, which is the question
 * anyway -- "the project and collection you hold the most NFTs of".
 *
 * Art through getIPFS(), the same resolver every other NFT on the
 * platform draws with.
 */
function wrapped_card_collection($conn, $uid, $year) {
	if (!wrapped_has($conn, 'nfts', 'user_id')) return null;
	$rows = wrapped_rows($conn,
		"SELECT c.id, c.name, p.name AS project, p.currency, COUNT(*) AS n
		   FROM nfts n
		   INNER JOIN collections c ON c.id = n.collection_id
		   LEFT JOIN projects p ON p.id = c.project_id
		  WHERE n.user_id = " . (int)$uid . "
		  GROUP BY c.id, c.name, p.name, p.currency
		  ORDER BY n DESC LIMIT 8");
	if (!$rows) return null;
	$held = (int)wrapped_num($conn,
		"SELECT COUNT(*) FROM nfts WHERE user_id = " . (int)$uid);
	foreach ($rows as $i => $r) {
		$rows[$i]['n'] = (int)$r['n'];
		$rows[$i]['icon'] = !empty($r['currency'])
			? 'icons/' . strtolower((string)$r['currency']) . '.png' : '';
	}
	/* A hand of the top collection's own pieces, so the card is art
	   rather than a bar chart. */
	$top = $rows[0];
	$face = array();
	if (function_exists('getIPFS')) {
		foreach (wrapped_rows($conn,
			"SELECT n.id, n.name, n.ipfs, n.collection_id, c.project_id
			   FROM nfts n
			   INNER JOIN collections c ON c.id = n.collection_id
			  WHERE n.user_id = " . (int)$uid . " AND n.collection_id = " . (int)$top['id'] . "
			    AND n.ipfs <> '' ORDER BY n.id ASC LIMIT 12") as $f) {
			try { $img = (string)getIPFS($f['ipfs'], $f['collection_id'], $f['project_id']); }
			catch (\Throwable $e) { continue; }
			if ($img === '') continue;
			$face[] = array('img' => $img, 'name' => (string)$f['name']);
			if (count($face) >= 8) break;
		}
	}
	return array('card' => 'collection', 'held' => $held, 'top' => $top,
	             'rows' => $rows, 'faces' => $face);
}

/**
 * EVERY GAME THAT PAID A TRAIT, IN ONE PLACE.
 *
 * "If you're going to lump together traits for games, then maybe we
 * should put all the games in there instead of highlighting just
 * some." The first cut worked off a hand-written card-to-game map, so
 * it covered the eleven games with a card of their own and silently
 * left out Skull Swap, the five Drop Ship themes, Infiltration and
 * the daily streak -- the four that had their own trait slide.
 *
 * SO IT ASKS THE LEDGER, NOT A MAP. One GROUP BY over the year's
 * drops names every source that actually paid, and DHCF_GAMES is used
 * only to put a label on it. A game added later appears here the
 * first time it drops a trait, with no edit at all.
 *
 * THE FIVE DROP SHIP THEMES FOLD INTO ONE ROW, the same way
 * wrapped_card_dropship() folds them: they share a dashboard and pay
 * the same drop, so five rows of the same thing is noise.
 */
function wrapped_card_drops($conn, $uid, $year) {
	if (!wrapped_has($conn, 'dhc_trait_drops', 'source')) return null;
	$col = wrapped_when($conn, 'dhc_trait_drops', array('awarded_at'));
	if ($col === '') return null;
	$rows = wrapped_rows($conn, "SELECT source, COUNT(*) AS n FROM dhc_trait_drops
	                              WHERE user_id = " . (int)$uid . "
	                                AND " . wrapped_in_year($col, $year) . "
	                           GROUP BY source ORDER BY n DESC");
	if (!$rows) return null;
	/* Which sources collapse into one row, and under whose name. */
	$fold = array(); $dsLabel = 'Drop Ship';
	if (!empty($GLOBALS['DHCF_GAMES']) && is_array($GLOBALS['DHCF_GAMES'])) {
		foreach ($GLOBALS['DHCF_GAMES'] as $k => $g) {
			if (!empty($g['url']) && strpos((string)$g['url'], 'dropship/') === 0) {
				$fold[$k] = 'dropship';
			}
		}
	}
	/*
	 * A SOURCE IS NOT NECESSARILY A GAME. dhc_trait_drops records where
	 * a trait came from, and some of those are housekeeping -- the
	 * 'backfill' source drew a row headed "Backfill" on a slide about
	 * games. DHCF_GAMES is the list of things a player can actually
	 * play, so a source with no entry there is not one.
	 *
	 * This keeps the reason the collector reads the ledger rather than
	 * a map: a new GAME still appears the first time it drops a trait,
	 * because shipping a game means adding it to DHCF_GAMES. What it
	 * stops is a source that was never a game appearing at all.
	 */
	$games = !empty($GLOBALS['DHCF_GAMES']) && is_array($GLOBALS['DHCF_GAMES'])
		? $GLOBALS['DHCF_GAMES'] : array();
	$want = array();
	foreach ($rows as $r) {
		$src = (string)$r['source'];
		if ($games && !isset($games[$src])) continue;
		$k = isset($fold[$src]) ? $fold[$src] : $src;
		$want[$k] = isset($want[$k]) ? $want[$k] + (int)$r['n'] : (int)$r['n'];
	}
	if (!$want) return null;
	arsort($want);
	$out = array(); $tot = 0;
	foreach ($want as $k => $n) {
		$keys = array($k);
		foreach ($fold as $f => $to) if ($to === $k) $keys[] = $f;
		$pile = wrapped_trait_pile($conn, $uid, $year, $keys);
		if (!$pile || empty($pile['pieces'])) continue;
		if ($k === 'dropship') $pile['label'] = $dsLabel;
		$tot += (int)$pile['total'];
		$out[] = $pile;
	}
	if (!$out) return null;
	return array('card' => 'drops', 'games' => $out, 'total' => $tot);
}


/**
 * SKULL SWAP, THE GAME. Not a trait pile -- wrapped_card_drops()
 * reports what every source paid, and this reports the game.
 *
 * It keeps its score in `scores` alongside Monstrocity, told apart by
 * project_id: 0 here, 36 there. Same upsert shape too -- one row per
 * reward cycle, `attempts` counting the plays inside it.
 */
function wrapped_card_skullswap($conn, $uid, $year) {
	if (!wrapped_has($conn, 'scores', 'user_id')) return null;
	$col = wrapped_when($conn, 'scores', array('date_created'));
	if ($col === '') return null;
	$att = wrapped_has($conn, 'scores', 'attempts') ? 'SUM(attempts)' : '0';
	$pj  = wrapped_has($conn, 'scores', 'project_id') ? ' AND project_id = 0' : '';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS cycles, $att AS plays, MAX(score) AS best
	                           FROM scores WHERE user_id = " . (int)$uid . "$pj
	                            AND " . wrapped_in_year($col, $year));
	if (!$r || (int)$r['cycles'] <= 0) return null;
	return array('card' => 'swap', 'plays' => max((int)$r['plays'], (int)$r['cycles']),
	             'best' => (int)$r['best']);
}

/**
 * INFILTRATION, WITH THE REPLIES THEMSELVES.
 *
 * "Infiltration could highlight some of your comments." The text is
 * recorded -- infil_submissions.own_text is the player's own words
 * with our prompt stripped -- and only the verified ones are theirs
 * to be shown. Nothing here leaves the page: Infiltration is private
 * and the deck's share text never includes it.
 */
function wrapped_card_infiltration($conn, $uid, $year) {
	$c = array('card' => 'infil', 'said' => array(), 'replies' => 0);
	if (!wrapped_has($conn, 'infil_submissions', 'own_text')) return null;
	$col = wrapped_when($conn, 'infil_submissions', array('created_at'));
	if ($col === '') return null;
	$w = wrapped_in_year('s.' . $col, $year);
	$lab = wrapped_has($conn, 'infil_targets', 'label') ? 't.label' : "''";
	$rows = wrapped_rows($conn,
		"SELECT s.own_text, $lab AS target
		   FROM infil_submissions s
		   LEFT JOIN infil_targets t ON t.id = s.target_id
		  WHERE s.user_id = " . (int)$uid . " AND s.state = 'verified'
		    AND s.own_text <> '' AND $w
		  ORDER BY CHAR_LENGTH(s.own_text) DESC LIMIT 6");
	$said = array();
	foreach ($rows as $r) {
		$txt = trim((string)$r['own_text']);
		if ($txt === '') continue;
		if (function_exists('mb_strlen') && mb_strlen($txt) > 180) {
			$txt = rtrim(mb_substr($txt, 0, 177)) . '...';
		}
		$said[] = array('text' => $txt, 'target' => (string)$r['target']);
	}
	$c['replies'] = (int)wrapped_num($conn,
		"SELECT COUNT(*) FROM infil_submissions s
		  WHERE s.user_id = " . (int)$uid . " AND s.state = 'verified' AND $w");
	if ($c['replies'] <= 0) return null;
	$c['said'] = $said;
	return $c;
}

/**
 * THE DAILY REWARD ITSELF, not the traits it happens to drop.
 *
 * wrapped_card_dailystreak() above is a trait-source card: the DHC
 * traits the streak paid. The reward is mostly POINTS, and those were
 * nowhere -- "Daily rewards should have its own slide ... Highlight
 * what points they got the most of."
 *
 * HOW A CLAIM IS IDENTIFIED. There is no daily-reward table. A claim is
 * a credit with bonus = 1, which is the marker daily-streak-lib.php
 * documents as the only thing on the platform that sets it. A finished
 * seven-day streak is a claim whose amount is a tier-7 payout, and
 * dailyStreakAmountSql() owns that list -- including the pre-100x
 * ladder's 30 -- so this does not hardcode the number and does not
 * stop counting when the ladder next moves.
 *
 * project_id on a transaction is the CURRENCY, so "what points they got
 * the most of" is a sum per project, biggest first.
 */
function wrapped_card_daily($conn, $uid, $year) {
	if (!wrapped_has($conn, 'transactions', 'bonus')) return null;
	$col = wrapped_when($conn, 'transactions', array('date_created'));
	if ($col === '') return null;
	$w   = wrapped_in_year('t.' . $col, $year);
	$uid = (int)$uid;
	$rows = wrapped_rows($conn,
		"SELECT p.name AS project, p.currency, SUM(t.amount) AS total, COUNT(*) AS claims
		   FROM transactions t
		   LEFT JOIN projects p ON p.id = t.project_id
		  WHERE t.user_id = $uid AND t.type = 'credit' AND t.bonus = 1 AND $w
		  GROUP BY p.name, p.currency ORDER BY total DESC LIMIT 8");
	if (!$rows) return null;
	$claims = 0;
	foreach ($rows as $i => $r) {
		$claims += (int)$r['claims'];
		$rows[$i]['total'] = (int)$r['total'];
		$rows[$i]['claims'] = (int)$r['claims'];
		$rows[$i]['icon'] = !empty($r['currency'])
			? 'icons/' . strtolower((string)$r['currency']) . '.png' : '';
	}
	/* Weeks carried all the way to day seven. */
	$streaks = 0;
	if (function_exists('dailyStreakAmountSql')) {
		$streaks = (int)wrapped_num($conn,
			"SELECT COUNT(*) FROM transactions t
			  WHERE t.user_id = $uid AND t.type = 'credit' AND t.bonus = 1
			    AND " . dailyStreakAmountSql('t.amount') . " AND $w");
	}
	return array('card' => 'daily', 'claims' => $claims, 'streaks' => $streaks,
	             'points' => $rows);
}

/**
 * WHAT SHIPPED THAT YEAR.
 *
 * HAND-KEPT, AND IT HAS TO BE. Nothing in the database records when a
 * feature arrived; the only authority is the repository, and a page
 * cannot ask git. So each entry here was taken from the first commit
 * that added that feature's own page --
 * `git log --diff-filter=A -1 -- <file>` -- rather than from memory,
 * and the month is that commit's month.
 *
 * WHEN YOU SHIP SOMETHING, ADD IT HERE. A year with no list simply
 * does not draw the card, which is the right failure: an empty
 * "what shipped" slide is worse than no slide.
 *
 * INFILTRATION IS DELIBERATELY ABSENT and must stay absent. It is not
 * public and this page is a player's to share.
 */
function wrapped_shipped($year) {
	$all = array(
		2026 => array(
			array('Apr', 'Gauntlets'),
			array('Jun', 'The Skull Paper'),
			array('Aug', 'Crypt Crawl'),
			array('Aug', 'Crypt Conquest'),
			array('Sep', 'DHC Fighters'),
			array('Sep', 'DHC Arena'),
			array('Sep', 'The DHC Gallery'),
			array('Sep', 'Skull Racer'),
			array('Sep', 'Obscura'),
			array('Sep', 'Realm Guardians'),
			array('Sep', 'Drop Ship'),
			array('Sep', 'The Launchpad'),
			array('Oct', 'DHC Bosses'),
			array('Oct', 'Activity'),
			array('Oct', 'Rivalries'),
			array('Nov', 'The Portal'),
			array('Nov', 'Arena Tournaments'),
			array('Dec', 'Yearly Recap'),
		),
	);
	return isset($all[(int)$year]) ? $all[(int)$year] : array();
}

/**
 * WHY A CARD DID NOT DRAW -- for the owner, and nobody else.
 *
 * "No card: cryptcrawl, cryptconquest, guardians, raids" with no query
 * errors beneath it, which left three possibilities and no way to
 * tell them apart: the table is not there, it has no column this can
 * use as a clock, or the player simply did not play it. That is three
 * round trips of guessing per card, and we have now done several.
 *
 * So it answers the question directly, per card: the table, whether it
 * exists, which clock was detected, and how many rows that player has
 * in the year. A card with rows and no clock is a bug; a card with a
 * clock and no rows is a thing they did not do.
 */
function wrapped_card_tables() {
	return array(
		'traits' => array('dhc_trait_drops', 'user_id'),
		'fighters' => array('dhc_fighters', 'user_id'),
		'arena' => array('dhc_arena_battles', 'attacker_id'),
		'bosses' => array('dhc_boss_runs', 'user_id'),
		'gauntlets' => array('gauntlets_encounters', ''),
		'portal' => array('dhc_trait_drops', 'user_id'),
		'monstrocity' => array('scores', 'user_id'),
		'cryptcrawl' => array('cryptcrawls', 'user_id'),
		'cryptconquest' => array('cryptconquests', 'user_id'),
		'racer' => array('skull_racer_runs', 'user_id'),
		'obscura' => array('obscura_scores', 'user_id'),
		'guardians' => array('guardians_runs', 'user_id'),
		/* These four read dhc_trait_drops filtered by source, and the
		   diagnostic reported "no table mapped" for every one of them
		   while their cards were drawing perfectly well -- a hole in
		   the diagnostic, not in the collectors. The daily reward
		   card is the one that reads transactions. */
		'collection' => array('nfts', 'user_id'),
		'drops' => array('dhc_trait_drops', 'user_id'),
		'skullswap' => array('scores', 'user_id'),
		'infiltration' => array('infil_submissions', 'user_id'),
		'daily' => array('transactions', 'user_id'),
		'mboss' => array('encounters', 'user_id'),
		'raids' => array('raids', 'offense_id'),
		'realms' => array('realms', 'user_id'),
		'missions' => array('missions', 'user_id'),
		'earned' => array('transactions', 'user_id'),
		'clock' => array('transactions', 'user_id'),
	);
}
function wrapped_diagnose($conn, $uid, $year, $missing) {
	$map = wrapped_card_tables();
	$out = array();
	foreach ($missing as $card) {
		if (!isset($map[$card])) { $out[$card] = 'no table mapped -- see the collector'; continue; }
		list($table, $ucol) = $map[$card];
		$cols = wrapped_cols($conn, $table);
		if (!$cols) { $out[$card] = "table `$table` does not exist"; continue; }
		$clock = wrapped_when($conn, $table);
		if ($clock === '') {
			$out[$card] = "`$table` exists (" . count($cols) . ' columns) but has no column this '
			            . 'can use as a clock: ' . implode(', ', array_slice(array_keys($cols), 0, 14));
			continue;
		}
		$n = 'n/a';
		if ($ucol !== '' && isset($cols[strtolower($ucol)])) {
			$n = (int)wrapped_num($conn, "SELECT COUNT(*) FROM `$table`
			                               WHERE `$ucol` = " . (int)$uid . "
			                                 AND " . wrapped_in_year($clock, $year));
		}
		$out[$card] = "`$table` ok, clock `$clock`, rows this year: $n"
		            . ($n === 0 ? ' -- nothing played' : '');
	}
	return $out;
}

/**
 * THE DECK. Every collector, in the order they are told.
 *
 * A collector returning null is dropped silently: not every player
 * does everything, and a card reading zero is worse than no card.
 */
function wrapped_collectors() {
	/*
	 * THE SAME FIVE ACTS wrapped.php renders in -- the Collection, what
	 * you did with it, the arcade, your realm, the ledger. This list
	 * only decides what gets BUILT and in what order the deck array
	 * comes out (which is the order the four trait-source cards draw
	 * in, and the order the diagnostic reports); the slides themselves
	 * are in file order over there. Keeping the two the same is what
	 * stops a card being collected in one place and read in another.
	 */
	return array('opening',
	             'collection', 'traits', 'fighters', 'portal',
	             'drops', 'skullswap', 'infiltration',
	             'arena', 'bosses', 'gauntlets',
	             'monstrocity', 'mboss', 'cryptcrawl', 'cryptconquest',
	             'racer', 'obscura',
	             'realms', 'guardians', 'raids',
	             'missions', 'daily', 'earned', 'clock');
}
/**
 * WHAT A VISITOR MAY SEE OF SOMEBODY ELSE'S YEAR.
 *
 * wrapped.php?u=<username> is public, which follows profile.php: game
 * records and leaderboard standings are already public there, and
 * only the NFT collection is gated, on visibility == 2. This page is
 * the same class of data, so it takes the same two rules rather than
 * inventing a third.
 *
 * TWO THINGS NEVER LEAVE THE OWNER'S OWN VIEW:
 *
 *   Infiltration. It is not a public feature and never goes on a page
 *   anybody can open -- the card is dropped outright, not emptied,
 *   so a visitor cannot tell it exists.
 *
 *   Their NFTs, unless visibility == 2. The same gate profile.php and
 *   gallery.php require before showing anyone's holdings. The counts
 *   stay; the pictures go.
 *
 * Everything else -- what they scored, who they raided, what the
 * games paid them -- is already on the leaderboards.
 */
function wrapped_public($deck, $show_nfts) {
	$out = array();
	foreach ($deck as $c) {
		if ($c['card'] === 'infil') continue;
		if (!$show_nfts) {
			/* Every key that holds somebody's own NFT art. The pieces
			   are dropped and the card is kept, so "1,220 recognised"
			   still reads without publishing a wallet. */
			foreach (array('faces', 'nfts', 'foes') as $k) {
				if ($c['card'] === 'arena' || $c['card'] === 'raids') continue;
				if (isset($c[$k])) $c[$k] = array();
			}
		}
		$out[] = $c;
	}
	return $out;
}

function wrapped_build($conn, $user_id, $year) {
	$uid = (int)$user_id; $year = (int)$year;
	$deck = array();
	foreach (wrapped_collectors() as $name) {
		$fn = 'wrapped_card_' . $name;
		if (!function_exists($fn)) continue;
		/* \Throwable, not Exception: a TypeError in one collector must
		   not take the other eight with it. */
		try { $c = $fn($conn, $uid, $year); } catch (\Throwable $e) {
			$b =& wrapped_errbuf(); $b[] = $name . ' threw ' . get_class($e) . ': ' . $e->getMessage();
			$c = null;
		}
		if (!is_array($c) || !$c) continue;
		$deck[] = $c;
	}
	return $deck;
}

/* ------------------------------------------------------------- share */

/** One line per card, for the X post. Plain text, no markup. */
function wrapped_share_lines($deck, $year) {
	$out = array();
	foreach ($deck as $c) {
		switch ($c['card']) {
			case 'traits':    $out[] = number_format($c['total']) . ' traits earned'; break;
			case 'fighters':  $out[] = number_format($c['built']) . ' Fighters built'; break;
			case 'arena':     $out[] = number_format($c['wins']) . ' Arena wins'; break;
			case 'bosses':    if ($c['dealt'] > 0)
			                      $out[] = number_format($c['dealt']) . ' damage to the bosses';
			                  break;
			case 'gauntlets': $out[] = number_format($c['wins']) . ' Gauntlet fights won'; break;
		}
	}
	return $out;
}
function wrapped_share_text($deck, $year, $username = '') {
	$lines = array_slice(wrapped_share_lines($deck, $year), 0, 4);
	/*
	 * IT ASKS SOMEBODY TO LOOK. "My 2026 on Skulliance:" is a filing
	 * label -- it says what the post is and gives nobody a reason to
	 * open it. The link now goes to the player's own recap, which
	 * anyone can read without an account, so the text says so.
	 */
	$head = 'See my ' . (int)$year . ' on Skulliance';
	if (!$lines) return $head . '.';
	return $head . ":\n" . implode("\n", array_map(function ($l) { return '- ' . $l; }, $lines))
	     . "\n\nWhat did yours look like?";
}

/**
 * The one-line summary under the share card's title. Plain text.
 *
 * SEPARATE FROM THE POST BODY because it does a different job: the
 * body is what the player says, this is what the unfurl says to a
 * stranger scrolling past, and it is the only place the numbers appear
 * at all -- the card itself carries no text, there being no TTF here.
 */
function wrapped_share_blurb($deck, $year, $username = '') {
	$lines = array_slice(wrapped_share_lines($deck, $year), 0, 4);
	$who = $username !== '' ? $username : 'A player';
	if (!$lines) return $who . "'s year on Skulliance.";
	return ucfirst(implode(' / ', $lines)) . '. Open ' . $who . "'s " . (int)$year
	     . ', then go and make your own.';
}
