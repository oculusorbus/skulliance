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
	if (isset($cache[$table])) return $cache[$table];
	$out = array();
	$r = @$conn->query("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "`");
	if ($r) while ($c = $r->fetch_assoc()) $out[strtolower($c['Field'])] = true;
	return $cache[$table] = $out;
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
	$now = (int)date('Y');
	if (!in_array($now, $out, true)) $out[] = $now;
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

/**
 * PROVEN PERFORMANCE, not what the traits promise.
 *
 * "Display it by actual performance not just trait derived."
 * dhca_performance() tallies every Fighter's real record and
 * dhca_performance_score() derives the three axes the Arena itself
 * ranks on: `real` (damage it is still around to deal), `live` (% of
 * battles survived) and `dmg` (damage per battle). A Fighter under
 * DHCA_PROFILE_MIN battles has no record worth ranking and is skipped
 * rather than flattered by its trait sheet.
 *
 * Loaded once per request however many cards ask.
 */
function wrapped_perf($conn) {
	static $perf = null;
	if ($perf !== null) return $perf;
	$perf = array();
	if (function_exists('dhca_performance')) {
		try { $perf = dhca_performance($conn); } catch (\Throwable $e) {
			$b =& wrapped_errbuf(); $b[] = 'dhca_performance: ' . $e->getMessage();
			$perf = array();
		}
	}
	return is_array($perf) ? $perf : array();
}

/** The best of $fighter_ids on one proven axis, or null when none is proven. */
function wrapped_best_proven($conn, $ids, $axis = 'real') {
	$perf = wrapped_perf($conn);
	if (!$perf || !$ids) return null;
	$bestId = 0; $bestV = -1;
	foreach ($ids as $fid) {
		$fid = (int)$fid;
		if (!isset($perf[$fid]['all'])) continue;
		$a = $perf[$fid]['all'];
		if (empty($a['proven'])) continue;
		$v = isset($a[$axis]) ? (float)$a[$axis] : 0;
		if ($v > $bestV) { $bestV = $v; $bestId = $fid; }
	}
	return $bestId ? array('fighter_id' => $bestId, 'value' => $bestV) : null;
}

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

/* ------------------------------------------------------------- cards */

/** Who they are, and how much of the year they showed up for. */
function wrapped_card_opening($conn, $uid, $year) {
	$u = wrapped_one($conn, "SELECT username, discord_id, avatar FROM users WHERE id = " . (int)$uid);
	if (!$u) return null;
	$col  = wrapped_when($conn, 'transactions', array('date_created'));
	$days = 0; $first = ''; $last = '';
	if ($col !== '') {
		$w = wrapped_in_year($col, $year);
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
	$axes = array();
	$rar = null;
	foreach ($newest as $r)
		if (!$rar || (int)$r['rarity_score'] > (int)$rar['rarity_score']) $rar = $r;
	if ($rar) $axes[] = array('key' => 'rarest', 'label' => 'Rarest',
		'fighter' => $rar, 'value' => (int)$rar['rarity_score'], 'unit' => 'rarity',
		'proven' => false);

	foreach (array(
		array('real', 'Deadliest',       'dmg/battle held'),
		array('live', 'Toughest',        '% survived'),
		array('dmg',  'Hardest hitting', 'dmg/battle'),
	) as $ax) {
		$hit = wrapped_best_proven($conn, $ids, $ax[0]);
		if (!$hit || !isset($byId[$hit['fighter_id']])) continue;
		$axes[] = array('key' => $ax[0], 'label' => $ax[1],
			'fighter' => $byId[$hit['fighter_id']],
			'value' => (int)round($hit['value']), 'unit' => $ax[2], 'proven' => true);
	}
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
	$foes = array();
	if (function_exists('dhca_standouts')) {
		$labels = array('nemesis' => 'Arch nemesis', 'tormentor' => 'Tormentor',
		                'duck' => 'Sitting duck', 'instigator' => 'Instigator');
		try { $st = dhca_standouts($conn, $uid); } catch (\Throwable $e) {
			$b =& wrapped_errbuf(); $b[] = 'dhca_standouts: ' . $e->getMessage(); $st = array();
		}
		foreach ($labels as $k => $label) {
			if (empty($st[$k])) continue;
			$o = $st[$k];
			$oid = (int)$o['user_id'];
			/* Their deadliest by record, out of the Fighters they hold. */
			$theirs = wrapped_rows($conn, "SELECT id FROM dhc_fighters WHERE user_id = $oid"
				. (wrapped_has($conn, 'dhc_fighters', 'disassembled_at')
				   ? ' AND disassembled_at IS NULL' : ''));
			$tids = array(); foreach ($theirs as $t) $tids[] = (int)$t['id'];
			$hit  = wrapped_best_proven($conn, $tids, 'real');
			$rows = $hit ? wrapped_fighter_rows($conn, array($hit['fighter_id'])) : array();
			$foes[] = array(
				'key' => $k, 'label' => $label,
				'username' => $o['username'], 'discord_id' => $o['discord_id'],
				'avatar' => $o['avatar'],
				'my_wins' => (int)($o['my_wins'] ?? 0),
				'their_wins' => (int)($o['their_wins'] ?? 0),
				'battles' => (int)($o['battles'] ?? 0),
				'fighter' => $hit && isset($rows[$hit['fighter_id']])
				             ? $rows[$hit['fighter_id']] : null,
				'fighter_value' => $hit ? (int)round($hit['value']) : 0,
			);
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

/** When in the day they play, as 24 bars. */
function wrapped_card_clock($conn, $uid, $year) {
	$col = wrapped_when($conn, 'transactions', array('date_created'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$rows = wrapped_rows($conn, "SELECT HOUR(`$col`) AS h, COUNT(*) AS n FROM transactions
	                              WHERE user_id = " . (int)$uid . " AND $w
	                           GROUP BY HOUR(`$col`)");
	if (!$rows) return null;
	$bars = array_fill(0, 24, 0); $peak = 0; $peakH = 0;
	foreach ($rows as $r) {
		$h = max(0, min(23, (int)$r['h'])); $bars[$h] = (int)$r['n'];
		if ($bars[$h] > $peak) { $peak = $bars[$h]; $peakH = $h; }
	}
	return array('card' => 'clock', 'bars' => $bars, 'peak_hour' => $peakH, 'peak' => $peak);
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
	$won = wrapped_has($conn, $table, 'status') ? "SUM(status = 2)" : '0';
	$carb = wrapped_has($conn, $table, 'carbon_earned') ? 'SUM(carbon_earned)' : '0';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, $won AS wins, $carb AS carbon
	                           FROM `$table` WHERE user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['runs'] <= 0) return null;
	return array('card' => 'crypt', 'game' => $table, 'label' => $label, 'url' => $url,
	             'runs' => (int)$r['runs'], 'wins' => (int)$r['wins'],
	             'carbon' => (int)$r['carbon']);
}
function wrapped_card_cryptcrawl($conn, $uid, $year) {
	return wrapped_card_crypt($conn, $uid, $year, 'cryptcrawls', 'Crypt Crawl', 'cryptcrawl.php');
}
function wrapped_card_cryptconquest($conn, $uid, $year) {
	return wrapped_card_crypt($conn, $uid, $year, 'cryptconquests', 'Crypt Conquest',
	                          'cryptconquest.php');
}

/** Obscura: a streak is the whole game, so the streak is the number. */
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
	/*
	 * WHICH COLLECTIONS YOU WERE TESTED ON.
	 *
	 * "No NFTs featured? Like one you were most stumped on?" -- not
	 * recoverable: obscura_runs carries the CURRENT puzzle, not a
	 * history of every guess, so there is no record of which NFT beat
	 * you. Logging that is a schema change, not a query.
	 *
	 * What does exist is the art itself, so the card shows a hand of
	 * the player's own NFTs: Obscura is a test of recognising this
	 * collection, and these are the ones they would know.
	 */
	return array('card' => 'obscura', 'runs' => (int)$r['runs'],
	             'solves' => (int)$r['solves'], 'streak' => (int)$r['streak'],
	             'nfts' => wrapped_nfts($conn, $uid, 10));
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

/** Monstrocity: a level-based run, scored. */
function wrapped_card_monstrocity($conn, $uid, $year) {
	if (!wrapped_has($conn, 'scores', 'user_id')) return null;
	$col = wrapped_when($conn, 'scores', array('date_created'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$lvl = wrapped_has($conn, 'scores', 'level') ? 'MAX(level)' : '0';
	$r = wrapped_one($conn, "SELECT COUNT(*) AS runs, MAX(score) AS best, $lvl AS level,
	                                SUM(score) AS total
	                           FROM scores WHERE user_id = " . (int)$uid . " AND $w");
	if (!$r || (int)$r['runs'] <= 0) return null;
	return array('card' => 'monstrocity', 'runs' => (int)$r['runs'],
	             'best' => (int)$r['best'], 'level' => (int)$r['level'],
	             'total' => (int)$r['total']);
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

/** Raids: fought from both sides, so both are counted. */
function wrapped_card_raids($conn, $uid, $year) {
	if (!wrapped_has($conn, 'raids', 'offense_id')) return null;
	$col = wrapped_when($conn, 'raids', array('created_date'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$sent = (int)wrapped_num($conn, "SELECT COUNT(*) FROM raids
	                                  WHERE offense_id = " . (int)$uid . " AND $w");
	$took = (int)wrapped_num($conn, "SELECT COUNT(*) FROM raids
	                                  WHERE defense_id = " . (int)$uid . " AND $w");
	if ($sent <= 0 && $took <= 0) return null;
	return array('card' => 'raids', 'sent' => $sent, 'taken' => $took);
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
		$rows[$i]['locations'] = $locs;
		foreach ($locs as $l) {
			$rows[$i]['defense'] += (int)$l['defense'];
			$rows[$i]['offense'] += (int)$l['offense'];
		}
	}
	return array('card' => 'realms', 'realms' => $rows);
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
function wrapped_card_source($conn, $uid, $year, $source) {
	if (!wrapped_has($conn, 'dhc_trait_drops', 'source')) return null;
	$col = wrapped_when($conn, 'dhc_trait_drops', array('awarded_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$esc = preg_replace('/[^a-z0-9_]/', '', strtolower($source));
	$rows = wrapped_rows($conn, "SELECT slug, category, COUNT(*) AS n FROM dhc_trait_drops
	                              WHERE user_id = " . (int)$uid . "
	                                AND source = '$esc' AND $w
	                           GROUP BY slug, category ORDER BY n DESC LIMIT 60");
	if (!$rows) return null;
	$n = 0; $pieces = array();
	foreach ($rows as $r) {
		$n += (int)$r['n'];
		$pieces[] = array('slug' => $r['slug'], 'category' => $r['category'],
		                  'n' => (int)$r['n'],
		                  'tier' => wrapped_tier_of($r['category'], $r['slug']),
		                  'name' => wrapped_trait_name($r['category'], $r['slug']));
	}
	$g = function_exists('dhcf_game') ? dhcf_game($esc) : null;
	return array('card' => 'source', 'source' => $esc, 'total' => $n, 'pieces' => $pieces,
	             'label' => ($g && !empty($g['label'])) ? $g['label'] : ucfirst($esc),
	             'trigger' => ($g && !empty($g['trigger'])) ? $g['trigger'] : '',
	             'url' => ($g && !empty($g['url'])) ? $g['url'] : '');
}
function wrapped_card_skullswap($conn, $uid, $year) {
	return wrapped_card_source($conn, $uid, $year, 'skullswap');
}
function wrapped_card_dropship($conn, $uid, $year) {
	return wrapped_card_source($conn, $uid, $year, 'dropship');
}
function wrapped_card_infiltration($conn, $uid, $year) {
	return wrapped_card_source($conn, $uid, $year, 'infiltration');
}
function wrapped_card_dailystreak($conn, $uid, $year) {
	return wrapped_card_source($conn, $uid, $year, 'dailystreak');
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
		'raids' => array('raids', 'offense_id'),
		'realms' => array('realms', 'user_id'),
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
	return array('opening', 'traits', 'fighters', 'arena', 'bosses',
	             'gauntlets', 'portal', 'monstrocity', 'cryptcrawl', 'cryptconquest',
	             'racer', 'obscura', 'guardians', 'raids', 'realms',
	             'skullswap', 'dropship', 'infiltration', 'dailystreak',
	             'earned', 'clock');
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
		if (is_array($c) && $c) $deck[] = $c;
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
	$head  = 'My ' . (int)$year . ' on Skulliance';
	if (!$lines) return $head . '.';
	return $head . ":\n" . implode("\n", array_map(function ($l) { return '- ' . $l; }, $lines));
}
