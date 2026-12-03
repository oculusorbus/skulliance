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
	$cands = array_merge($prefer, array('date_created', 'awarded_at', 'started_at',
		'created_at', 'resolved_date', 'finished_at', 'ended_at', 'completed_at',
		'played_at', 'date', 'day', 'timestamp'));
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
	return array('card' => 'opening', 'username' => $u['username'],
	             'discord_id' => $u['discord_id'], 'avatar' => $u['avatar'],
	             'days' => $days, 'first' => $first, 'last' => $last);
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
	                           ORDER BY n DESC, slug ASC LIMIT 400");
	if (!$rows) return null;
	$total = 0; $bySource = array(); $byCat = array();
	foreach ($rows as $r) {
		$n = (int)$r['n']; $total += $n;
		$s = (string)$r['source']; if ($s === '') $s = 'other';
		$bySource[$s] = (isset($bySource[$s]) ? $bySource[$s] : 0) + $n;
		$c = (string)$r['category'];
		$byCat[$c] = (isset($byCat[$c]) ? $byCat[$c] : 0) + $n;
	}
	arsort($bySource); arsort($byCat);
	return array('card' => 'traits', 'total' => $total, 'pieces' => $rows,
	             'by_source' => $bySource, 'by_category' => $byCat);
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
	                           GROUP BY slug, category ORDER BY n DESC LIMIT 120");
	if (!$rows) return null;
	$n = 0; foreach ($rows as $r) $n += (int)$r['n'];
	return array('card' => 'portal', 'total' => $n, 'pieces' => $rows);
}

/** The Fighters they assembled, and the best of them. */
function wrapped_card_fighters($conn, $uid, $year) {
	if (!wrapped_has($conn, 'dhc_fighters', 'rarity_score')) return null;
	$col = wrapped_when($conn, 'dhc_fighters', array('created_at'));
	if ($col === '') return null;
	$w = wrapped_in_year($col, $year);
	$live = wrapped_has($conn, 'dhc_fighters', 'disassembled_at')
	      ? ' AND disassembled_at IS NULL' : '';
	$n = (int)wrapped_num($conn, "SELECT COUNT(*) FROM dhc_fighters
	                               WHERE user_id = " . (int)$uid . " AND $w");
	if ($n <= 0) return null;
	$best = wrapped_one($conn, "SELECT id, serial, name, traits, rarity_score
	                              FROM dhc_fighters
	                             WHERE user_id = " . (int)$uid . " AND $w$live
	                          ORDER BY rarity_score DESC LIMIT 1");
	return array('card' => 'fighters', 'built' => $n, 'best' => $best);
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
	$foe = wrapped_one($conn, "SELECT u.username, COUNT(*) AS n
	                             FROM dhc_arena_battles b
	                       INNER JOIN users u ON u.id = b.defender_id
	                            WHERE b.attacker_id = " . (int)$uid . "
	                              AND b.defender_id <> " . (int)$uid . " AND b.$col IS NOT NULL
	                              AND " . wrapped_in_year('b.' . $col, $year) . "
	                         GROUP BY u.username ORDER BY n DESC LIMIT 1");
	return array('card' => 'arena', 'sent' => $sent,
	             'wins' => $r ? (int)$r['wins'] : 0, 'held' => $held,
	             'chain' => $chain, 'foe' => $foe);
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
	$kills = wrapped_has($conn, 'dhc_boss_runs', 'killed')
	       ? (int)wrapped_num($conn, "SELECT COUNT(*) FROM dhc_boss_runs
	                                   WHERE user_id = " . (int)$uid . " AND killed > 0 AND $w") : 0;
	return array('card' => 'bosses', 'runs' => (int)$r['runs'],
	             'dealt' => (int)$r['dealt'], 'wave' => (int)$r['wave'], 'kills' => $kills);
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
	return array('card' => 'gauntlets', 'fights' => (int)$r['fights'], 'wins' => (int)$r['wins']);
}

/**
 * THE DECK. Every collector, in the order they are told.
 *
 * A collector returning null is dropped silently: not every player
 * does everything, and a card reading zero is worse than no card.
 */
function wrapped_collectors() {
	return array('opening', 'traits', 'fighters', 'arena', 'bosses',
	             'gauntlets', 'portal', 'earned', 'clock');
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
