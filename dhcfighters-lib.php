<?php
/**
 * DHC FIGHTERS -- core library
 *
 * The "game" is: earn traits by playing everything else on the platform,
 * assemble them into Fighters, save them, and compete on how rare your best
 * one is. This file owns the rules that decide what drops, what it is worth,
 * and what a Fighter is called.
 *
 * Include AFTER db.php (needs $conn) and skulliance.php (needs the session).
 * Pure logic and queries only -- no output, so AJAX endpoints and pages can
 * both use it.
 */

require_once __DIR__ . '/dhcfighters-config.php';

/* ------------------------------------------------------------------ *
 * RARITY AND SCORING
 * ------------------------------------------------------------------ */

/** The rarity table, keyed category => slug => [tier, worn, rate]. */
function dhcf_rarity() {
	static $r = null;
	if ($r === null) {
		$r = is_file(__DIR__ . '/dhcrarity.php') ? (require __DIR__ . '/dhcrarity.php') : array();
	}
	return $r;
}

/**
 * Parse a ?trait= filter into a canonical "category:slug", or '' for anything
 * that is not a real trait.
 *
 * CATEGORY AND SLUG BOTH, never the slug alone. Nine slugs exist in two
 * categories at once -- dh-alien-punk, golden-cyborg, silver-cyborg, mk100,
 * mk200, c73, dh-cop-2, inferno-wasp-guardian, planet-8tz-specter -- and they
 * are different traits with different art, different rarity and separate
 * ledger rows. dhcf_committed() keys on "category|slug" for exactly this
 * reason; a slug-only filter would pool two traits and report a count
 * belonging to neither.
 *
 * VALIDATED, NOT MERELY SANITISED. A sanitised-but-unknown pair would render
 * an empty grid under a chip naming a trait that does not exist, which reads
 * as "nobody has this" rather than "there is no such thing". Checked against
 * the rarity table, which is the list of traits that can exist at all.
 */
function dhcf_trait_filter($raw) {
	$raw = (string)$raw;
	if (strpos($raw, ':') === false) return '';
	list($cat, $slug) = explode(':', $raw, 2);
	$cat  = preg_replace('/[^a-z0-9-]/', '', strtolower($cat));
	$slug = preg_replace('/[^a-z0-9-]/', '', strtolower($slug));
	if ($cat === '' || $slug === '') return '';
	return dhcf_trait_info($cat, $slug) ? $cat . ':' . $slug : '';
}

/**
 * Is this Fighter wearing the filtered trait?
 *
 * $parts is the per-trait list the Collection already builds for every row
 * (slot, cat, slug, name, tier, worn, rate, pts). Matching on cat+slug means
 * both weapon slots and both effects slots count, which is wanted: a Fighter
 * carrying the trait in either slot IS wearing it, and which of the two it
 * sits in is an assembly detail nobody is asking about.
 */
function dhcf_traits_include($parts, $filter) {
	if ($filter === '') return true;
	if (strpos($filter, ':') === false) return true;
	list($cat, $slug) = explode(':', $filter, 2);
	foreach ((array)$parts as $p) {
		if (isset($p['cat'], $p['slug']) && $p['cat'] === $cat && $p['slug'] === $slug) return true;
	}
	return false;
}

function dhcf_trait_info($category, $slug) {
	$r = dhcf_rarity();
	return isset($r[$category][$slug]) ? $r[$category][$slug] : null;
}

/**
 * POINTS FOR ONE TRAIT.
 *
 * Logarithmic, deliberately. A linear 1/rate would let a single 0.14% mythic
 * outweigh nine other traits combined, so every Fighter would be "one jackpot
 * plus filler". On a log curve the rarest trait is worth about 2.5x the most
 * common one instead of 300x, which means filling a slot always helps and
 * chasing rarity still pays -- both axes matter.
 *
 *   0.14% mythic   -> 285      2.80% uncommon -> 155
 *   1.00% mythic   -> 200      4.89% common   -> 131
 *   1.29% legendary-> 189      7.33% common   -> 113
 *   1.70% epic     -> 177
 */
function dhcf_trait_points($rate) {
	$rate = (float)$rate;
	if ($rate <= 0) $rate = 0.01;           // never divide by zero on missing data
	return (int)round(100 * log10(100 / $rate));
}

/**
 * A Fighter's rarity score: the sum of its filled slots.
 *
 * Recomputable from the traits alone, which is the point -- rarity is a VIEW,
 * not a stored fact. When the maths changes, rescore; nothing in the ledger
 * moves. The stored column is a cache for leaderboard sorting.
 */
function dhcf_score($traits) {
	$total = 0;
	foreach ($traits as $slot => $slug) {
		if ($slug === '' || $slug === null) continue;
		$cat  = dhcf_slot_category($slot);
		$info = dhcf_trait_info($cat, $slug);
		if ($info) $total += dhcf_trait_points($info[2]);
	}
	return $total;
}

/**
 * Canonical fingerprint of a trait set.
 *
 * Sorted by slot before hashing, so the same pieces always produce the same
 * hash no matter what order they were picked in -- two players who assembled
 * an identical Fighter by different routes must be recognisable as having
 * built the same thing.
 */
function dhcf_traits_hash($traits) {
	$pairs = array();
	foreach ($traits as $slot => $slug) {
		if ($slug === '' || $slug === null) continue;
		$pairs[] = $slot . ':' . $slug;
	}
	sort($pairs);
	return sha1(implode('|', $pairs));
}

/**
 * Does anybody already hold this exact configuration?
 *
 * A TRAIT SET CAN ONLY EXIST ONCE. Two Fighters wearing identical pieces are
 * the same character twice, and the whole point of assembling one is that it is
 * yours -- so the second one is refused rather than recorded as a copy.
 *
 * It costs almost nothing in practice. A fully dressed Fighter is one of about
 * 89 billion combinations, so an accidental clash is not a real event; the only
 * thing this actually stops is somebody deliberately rebuilding a Fighter they
 * saw and liked. Where it CAN bite is the minimum legal Fighter -- background,
 * torso and head and nothing else -- which is one of only 36,750, and which is
 * what a player with almost no traits is forced to build. Hence the message
 * below naming the clash and what to do about it, rather than a flat refusal.
 *
 * Disassembly frees the combination: the row keeps its history but stops
 * holding the claim, exactly as it already stops holding the traits.
 *
 * @return int  the id of the Fighter holding it, or 0 if it is free
 */
function dhcf_hash_taken($conn, $hash, $exclude_id = 0) {
	$sql = sprintf("SELECT id FROM dhc_fighters
	                WHERE traits_hash = '%s' AND disassembled_at IS NULL%s
	                LIMIT 1",
		$conn->real_escape_string($hash),
		$exclude_id ? ' AND id <> ' . (int)$exclude_id : '');
	$res = $conn->query($sql);
	if (!$res || !$res->num_rows) return 0;
	return (int)$res->fetch_assoc()['id'];
}

/** Who holds it, for a refusal that can say so. */
function dhcf_hash_holder($conn, $hash, $exclude_id = 0) {
	$sql = sprintf("SELECT f.serial, u.username FROM dhc_fighters f
	                INNER JOIN users u ON u.id = f.user_id
	                WHERE f.traits_hash = '%s' AND f.disassembled_at IS NULL%s
	                LIMIT 1",
		$conn->real_escape_string($hash),
		$exclude_id ? ' AND f.id <> ' . (int)$exclude_id : '');
	$res = $conn->query($sql);
	if (!$res || !$res->num_rows) return null;
	return $res->fetch_assoc();
}


/**
 * Score with the originality bonus applied.
 *
 * EVERY FIGHTER GETS IT NOW, because every Fighter is original: a trait set can
 * only exist once, enforced in dhcf_save_fighter() and dhcf_update_fighter().
 * There was a dhcf_is_first_build() here that asked whether anybody had beaten
 * this player to the configuration; with duplicates refused outright the answer
 * is always yes, and a question with one answer is not a question.
 *
 * The bonus is KEPT rather than folded away, even though it is now a flat scale
 * on every score. Removing it would lower every stored rarity_score by the same
 * proportion -- no change in ranking, but every row in dhc_fighters would be
 * stale until dhcf-rescore.php had run over the lot, and that is real risk for
 * a cosmetic tidy.
 */
function dhcf_score_with_bonus($conn, $user_id, $traits, $exclude_id = 0) {
	$base  = dhcf_score($traits);
	$bonus = (int)round($base * DHCF_ORIGINALITY_BONUS);
	return array('hash' => dhcf_traits_hash($traits), 'base' => $base,
	             'bonus' => $bonus, 'total' => $base + $bonus);
}

/* ------------------------------------------------------------------ *
 * NAMING
 * ------------------------------------------------------------------ */

/**
 * Next serial number, continuing the collection's own numbering.
 *
 * The minted collection runs DHC2F001..DHC2F420 (226 actually minted, so the
 * range has gaps, and the unminted numbers inside it are NOT reused -- they
 * belong to the collection if it ever completes). Assemblies therefore start
 * after the top of the range, at DHCF_SERIAL_START.
 */
/**
 * The lowest number not currently in use, from DHCF_SERIAL_START up.
 *
 * Was MAX(serial)+1, which retired a number permanently the moment its Fighter
 * was disassembled -- 422 and 423 were burned that way inside the first week,
 * by one player disassembling and reassembling before editing existed. Now
 * that a Fighter can be edited in place, disassembly means deleting a
 * character outright, and a character that no longer exists has no claim on a
 * number.
 *
 * Disassembly releases the serial (see dhcf_delete_fighter), so the gap it
 * leaves is the next number handed out. Numbering stays dense and the
 * collection's count means what it looks like it means.
 *
 * Reading every serial rather than asking SQL for the first gap: the set is a
 * few hundred at most, and the loop is obvious where the SQL for it is not.
 */
function dhcf_next_serial($conn) {
	$start = DHCF_SERIAL_START;
	$used  = array();
	$res = $conn->query("SELECT serial FROM dhc_fighters WHERE serial IS NOT NULL");
	if ($res) while ($row = $res->fetch_assoc()) $used[(int)$row['serial']] = true;

	/*
	 * AND EVERY NUMBER THAT HAS EVER BEEN MINTED, whether or not the Fighter
	 * is still here.
	 *
	 * dhcf_delete_fighter() refuses to disassemble a minted Fighter, so in
	 * ordinary use this adds nothing. It is here because that guard protects
	 * one route and this protects the NUMBER: an admin deletion, a restored
	 * backup, a row removed by hand, and the Fighter table alone no longer
	 * knows that DHC2F449 is on chain. Reissuing it would put a second
	 * character behind an asset name somebody owns, which is not a thing that
	 * can be undone -- so the authority for "spoken for" is dhc_mints, which
	 * keeps the serial and has no cascade.
	 *
	 * mainnet only. Preprod is a rehearsal and must not burn real numbers.
	 */
	$r = @$conn->query("SELECT serial FROM dhc_mints
	                    WHERE network = 'mainnet' AND state IN ('submitted','confirmed')");
	if ($r) while ($row = $r->fetch_assoc()) $used[(int)$row['serial']] = true;

	$n = $start;
	while (isset($used[$n])) $n++;
	return $n;
}

/** The default name for a serial, e.g. 'DHC2F421'. */
function dhcf_default_name($serial) {
	return DHCF_SERIAL_PREFIX . str_pad((string)$serial, DHCF_SERIAL_PAD, '0', STR_PAD_LEFT);
}

/** What a Fighter is actually called -- the override if set, else the serial. */
function dhcf_display_name($row) {
	$n = isset($row['name']) ? trim((string)$row['name']) : '';
	if ($n !== '') return $n;
	// A disassembled Fighter has released its serial, so there is no number to
	// fall back to. Nothing displays those rows, but a bare 'DHC2F000' leaking
	// into a log or an error is worse than saying what it is.
	if (!isset($row['serial']) || $row['serial'] === null) return 'a disassembled Fighter';
	return dhcf_default_name((int)$row['serial']);
}

/**
 * What a downloaded Fighter is called on disk. See dhc-download.php.
 *
 * Serial first so a folder of them sorts, given name after it, reduced to
 * something every filesystem and every upload form will take -- this string
 * is usually what gets typed into the post the download exists for.
 */
function dhcf_download_filename($row) {
	$num  = isset($row['serial']) && $row['serial'] !== null
	      ? dhcf_default_name((int)$row['serial']) : 'DHC-Fighter';
	$safe = preg_replace('/[^A-Za-z0-9]+/', '-', dhcf_display_name($row));
	$safe = trim(preg_replace('/-+/', '-', (string)$safe), '-');
	/* An unnamed Fighter's display name IS the serial, so appending it would
	   produce DHC2F0123-DHC2F0123.png. */
	if ($safe === '' || strcasecmp($safe, $num) === 0) return $num . '.png';
	return $num . '-' . $safe . '.png';
}

/* ------------------------------------------------------------------ *
 * AWARDING A TRAIT
 * ------------------------------------------------------------------ */

/**
 * Draw one trait from a category, weighted by tier.
 *
 * Two stages, because the two things are tuned separately: the TIER comes from
 * the table the trigger earned (topping a board rolls on a better one than a
 * routine run), and only then is a trait picked from within that tier. Picking
 * straight from the flat per-trait rates would make placement barely matter,
 * since common traits dominate the pool by count.
 *
 * $category  one of the trait directories, or 'wildcard' for any category
 * $tiers     tier => weight, e.g. DHCF_TIERS['placement_1']
 */
function dhcf_draw($category, $tiers) {
	$r = dhcf_rarity();

	// wildcard: pool every category together
	$pool = array();
	if ($category === 'wildcard') {
		foreach ($r as $cat => $traits) {
			foreach ($traits as $slug => $info) $pool[] = array($cat, $slug, $info);
		}
	} elseif (isset($r[$category])) {
		foreach ($r[$category] as $slug => $info) $pool[] = array($category, $slug, $info);
	}

	// Suspended traits leave the DRAW, never ownership. Filtered here rather
	// than at each call site so no source can hand one out -- including the
	// wildcard, which pools every category and would route straight past a
	// per-category guard.
	if (DHCF_SUSPENDED) {
		$pool = array_values(array_filter($pool, function ($p) {
			return !in_array($p[1], DHCF_SUSPENDED, true);
		}));
	}
	if (!$pool) return null;

	// bucket by tier, then weight the buckets that actually have traits in them
	$byTier = array();
	foreach ($pool as $p) $byTier[$p[2][0]][] = $p;

	$total = 0; $avail = array();
	foreach ($tiers as $tier => $w) {
		if (!empty($byTier[$tier]) && $w > 0) { $avail[$tier] = $w; $total += $w; }
	}
	if ($total <= 0) return null;

	$roll = mt_rand(1, 100000) / 100000 * $total;
	$pickedTier = null;
	foreach ($avail as $tier => $w) { $roll -= $w; if ($roll <= 0) { $pickedTier = $tier; break; } }
	if ($pickedTier === null) $pickedTier = array_key_last($avail);

	$bucket = $byTier[$pickedTier];
	return $bucket[mt_rand(0, count($bucket) - 1)];   // [category, slug, info]
}

/**
 * Award a trait and write it to the ledger. Returns the awarded row, or null.
 *
 * $source        game key, see DHCF_GAMES
 * $source_detail free text for the audit trail ('won', 'wave 41', boss name)
 * $tierTable     which tier weights to roll on
 */
/**
 * What the reveal modal is handed for one trait.
 *
 * SPLIT OUT OF dhcf_award() so a drop replayed from the ledger is the same
 * shape as one just awarded. The referral payout happens during the
 * ARRIVING player's request, so the inviter's reveal has to be rebuilt on
 * their next login from dhc_trait_drops -- and a second opinion about this
 * shape is exactly the bug class that has cost this codebase twice already.
 * One builder, both callers.
 *
 * $info is dhcf_trait_info()'s [tier, worn, rate]; passed in when the caller
 * already has it, looked up when it does not.
 */
function dhcf_drop_payload($conn, $user_id, $cat, $slug, $info = null, $source = '') {
	if ($info === null) $info = dhcf_trait_info($cat, $slug);
	if (!$info) return null;
	return array(
		'category' => $cat,
		'slug'     => $slug,
		'tier'     => $info[0],
		'worn'     => $info[1],
		'rate'     => $info[2],
		'points'   => dhcf_trait_points($info[2]),
		'name'     => dhcf_trait_name($cat, $slug),
		'is_new'   => dhcf_count_owned($conn, $user_id, $slug) <= 1,
		/*
		 * WHERE IT CAME FROM, carried on the payload rather than looked up by
		 * whoever renders it. This payload is the ONE shape a drop takes --
		 * the modal reveals it, the held queue stores it across page loads,
		 * and the X post is built from it -- so a field it does not carry is
		 * a field the share cannot mention.
		 *
		 * 'from' is resolved here and not in the browser because the phrasing
		 * lives in the registry next to the label, and three of the sources
		 * are not games and need their own wording.
		 */
		'source'   => (string)$source,
		'from'     => $source !== '' ? dhcf_earned_from($source) : '',
		/*
		 * THE SAME THING, EXCEPT WHERE IT MAY NOT BE SAID IN PUBLIC.
		 *
		 * 'from' is what the modal shows, behind the login. 'share_from' is
		 * what the Share on X post is allowed to name, and a game marked
		 * 'quiet_share' empties it -- Infiltration must not have its own
		 * mechanic posted to X beside the posts it runs on.
		 *
		 * A separate key rather than a condition in the modal, because the
		 * decision belongs next to the game it is about, in DHCF_GAMES.
		 */
		'share_from' => ($source !== '' && !dhcf_game_quiet_share($source))
		                ? dhcf_earned_from($source) : '',
		/* The game's own X account, for the post only -- the reveal shows the
		   plain name. Empty for everything Skulliance makes itself, whose
		   post already tags @skulliance in its tail. */
		'tag'      => $source !== '' ? dhcf_earned_tag($source) : '',
	);
}

function dhcf_award($conn, $user_id, $category, $source, $source_detail = '', $tierTable = null) {
	$user_id = (int)$user_id;
	if ($user_id <= 0) return null;
	if ($tierTable === null) $tierTable = DHCF_TIERS['run'];

	/*
	 * THE DAILY CAP LIVES HERE, not only in the claim endpoint.
	 *
	 * It used to be enforced solely in ajax/dhc-claim-drop.php, which the games
	 * go through -- but missions and the reward streak call this function
	 * directly from db.php and were bounded by nothing at all. A staker with
	 * MAXI could clear ten missions across every level in a day and take ten
	 * traits, while a player topping a leaderboard was held to three.
	 *
	 * Enforcing it at the single point where a trait is actually created means
	 * no source can be added later that quietly skips it. The endpoint keeps
	 * its own check so it can return a message the modal can explain; this is
	 * the guarantee underneath it.
	 */
	$cap = dhcf_cap($source);
	if ($cap > 0) {
		/*
		 * Counts DRAWS, not rows. A tethered weapon writes two rows for one
		 * draw (see DHCF_TETHERED), and counting those would quietly halve the
		 * cap for anyone whose luck ran to scythes. The second half carries
		 * DHCF_PAIRED_MARK in source_detail and is excluded here.
		 */
		$sql = sprintf("SELECT COUNT(*) AS c FROM dhc_trait_drops
		                WHERE user_id = %d AND source = '%s' AND awarded_at >= CURDATE()
		                  AND (source_detail IS NULL OR source_detail NOT LIKE '%s%%')",
			$user_id, $conn->real_escape_string($source),
			$conn->real_escape_string(DHCF_PAIRED_MARK));
		$res = $conn->query($sql);
		// FAIL CLOSED. Written as `if ($res && ... >= $cap) return null` this
		// awards anyway when the count cannot be read -- a failed query would
		// silently lift the cap for as long as it kept failing, which is the
		// opposite of what a limit is for. A missed trait is recoverable; an
		// uncapped one is already in the ledger.
		if (!$res) {
			error_log('dhcf_award: cap check failed for ' . $source . ' -- ' . $conn->error);
			return null;
		}
		$row = $res->fetch_assoc();
		if (!$row || (int)$row['c'] >= $cap) return null;
	}

	$drawn = dhcf_draw($category, $tierTable);
	if (!$drawn) return null;
	list($cat, $slug, $info) = $drawn;

	$drop = dhcf_commit_drop($conn, $user_id, $cat, $slug, $info, $source, $source_detail);
	if (!$drop) return null;

	/*
	 * BOTH HALVES OR NEITHER. A tethered weapon is one weapon in two art files,
	 * and the assembler will not place either without the other -- so handing
	 * out a lone sash hands out something the player owns and cannot build
	 * with, refused at save with a shortfall message naming a trait they have
	 * never held. One draw, both pieces.
	 *
	 * Awarded even when they already hold the partner: duplicates are ordinary
	 * here (the ledger is append-only and a second copy lets them build a
	 * second Fighter), and a rule that sometimes pays the partner would be
	 * harder to explain than one that always does.
	 *
	 * Deliberately AFTER the primary row and outside the cap: the cap has
	 * already been paid for this draw, and dhcf_cap_count() skips rows marked
	 * this way. A failure here costs the partner, never the drop.
	 */
	/*
	 * THE PARTNER IS dhcf_commit_drop()'S JOB NOW, not this function's. It
	 * was here, which meant it only happened on a DRAW -- and three paths
	 * grant traits without drawing: the Portal's win, the Portal's gifts
	 * and the welcome-back package all call dhcf_commit_drop() directly.
	 * So winning a tethered half from the Portal handed out exactly one
	 * half of a weapon that cannot be built with, which is how a player
	 * ended up holding four Lil Fren straps against three Lil Frens.
	 *
	 * Pairing is a property of GRANTING a trait, not of rolling for one.
	 */
	return $drop;
}

/**
 * WHO IS HOLDING HALF A TETHERED WEAPON. Reads; writes nothing.
 *
 * A tethered weapon is one weapon in two art files and the assembler will
 * not save a Fighter wearing one without the other. Worse, the picker only
 * offers what a player OWNS while the coupling places a partner whatever
 * they own -- so an orphaned half looks like a weapon that attaches
 * correctly and then cannot be saved, with nothing in the grid to explain
 * it. Reported exactly that way: "the attachment is working but the
 * individual strap isn't available."
 *
 * Orphans exist because a pair is only paid as a pair from the moment it
 * is TETHERED. Every weapon tethered after it started dropping leaves
 * everybody who drew it beforehand short, which is why this is the third
 * repair of its kind.
 *
 * COUNTS, NOT PRESENCE: two guns and one strap is owed a second strap, or
 * they can build one Fighter and not the other.
 *
 * Extracted from dhc-trait-migrate.php so the admin page and the CLI ask
 * the same question. The CLI is no use to somebody holding a phone.
 *
 * @return array list of array('pair','slug','partner','category','user_id','username','owed')
 */
function dhcf_tether_orphans($conn) {
	$rar = dhcf_rarity();
	$catOf = array();
	foreach ($rar as $cat => $rows) foreach ($rows as $slug => $_) $catOf[$slug] = $cat;

	/* Keyed both ways, so fold to one entry per pair. */
	$pairs = array();
	foreach (DHCF_TETHERED as $x => $y) {
		$k = $x < $y ? "$x|$y" : "$y|$x";
		$pairs[$k] = true;
	}

	$out = array();
	foreach (array_keys($pairs) as $k) {
		list($x, $y) = explode('|', $k);
		/* The category is read off the rarity table rather than assumed to
		   be 'weapon' -- nothing about a tether says it must be. */
		if (!isset($catOf[$x], $catOf[$y])) continue;
		$cat = $catOf[$x];
		$res = @$conn->query(sprintf(
			"SELECT d.user_id, u.username,
			        SUM(d.slug = '%s') AS a, SUM(d.slug = '%s') AS b
			   FROM dhc_trait_drops d
			   LEFT JOIN users u ON u.id = d.user_id
			  WHERE d.category = '%s' AND d.slug IN ('%s', '%s')
			  GROUP BY d.user_id, u.username",
			$conn->real_escape_string($x), $conn->real_escape_string($y),
			$conn->real_escape_string($cat),
			$conn->real_escape_string($x), $conn->real_escape_string($y)));
		while ($res && ($row = $res->fetch_assoc())) {
			$d = (int)$row['a'] - (int)$row['b'];
			if ($d === 0) continue;
			$out[] = array(
				'pair'     => $x . ' / ' . $y,
				'slug'     => $d > 0 ? $y : $x,       /* the half they are SHORT of */
				'partner'  => $d > 0 ? $x : $y,
				'category' => $cat,
				'user_id'  => (int)$row['user_id'],
				'username' => (string)$row['username'],
				'owed'     => abs($d),
			);
		}
	}
	return $out;
}

/**
 * Hand out the missing halves dhcf_tether_orphans() found. Writes.
 *
 * SILENT BY DESIGN. It goes through dhcf_commit_drop() so each row is
 * shaped exactly like the one the draw writes for a tethered partner, but
 * with announcing OFF: a backfill is not news, and one Discord post per
 * piece for art the player has effectively been holding all along is noise.
 *
 * @return array array($pieces, $players)
 */
function dhcf_tether_repair($conn, $orphans) {
	$pieces = 0; $players = array();
	foreach ($orphans as $o) {
		$info = dhcf_trait_info($o['category'], $o['slug']);
		if (!$info) continue;
		for ($i = 0; $i < (int)$o['owed']; $i++) {
			dhcf_commit_drop($conn, (int)$o['user_id'], $o['category'], $o['slug'],
				$info, 'backfill', DHCF_PAIRED_MARK . $o['partner'], false);
			$pieces++;
		}
		$players[(int)$o['user_id']] = true;
	}
	return array($pieces, count($players));
}

/**
 * Write one ledger row and deliver its moment: park the reveal for the player
 * who earned it, and announce it.
 *
 * Split out of dhcf_award() so a tethered partner gets exactly the same
 * treatment as the trait that pulled it in -- its own row, its own reveal, its
 * own announcement -- without going back through the draw or the daily cap,
 * neither of which it should pay twice.
 */
/*
 * $announce FALSE POSTS NOTHING TO DISCORD, and exists for exactly one
 * caller: the welcome-back package awards one trait of every category
 * at once, and eight embeds in a row is a wall rather than a welcome.
 * That caller sends a single post of its own with the assembled
 * Fighter instead. The LEDGER ROW AND THE REVEAL ARE UNAFFECTED -- only
 * the announcement is skipped, which is the one part that is safe to
 * lose. Defaults to true, so every existing caller is unchanged.
 */
/**
 * Traits awarded while nobody was looking, replayed on the next visit.
 *
 * WHY THE SESSION QUEUE IS NOT ENOUGH. dhcf_commit_drop() parks a reveal in
 * $_SESSION, which works for every drop a player earns while they are on
 * the site. It cannot work for one awarded by a CRON: the weekly DHC Bosses
 * settle runs from the command line, there is no session to park in, and
 * the guard that scopes the queue to the earning player correctly refuses
 * to park it anywhere.
 *
 * So the first ever Bosses payout reached players only through Discord.
 * The traits were in the ledger and on their Fighters, and the platform
 * said nothing at all -- which for the one mechanic built on a weekly
 * reveal is most of the reward missing.
 *
 * FENCED ON THE ROW, NOT ON THE LOGIN, and the first version got this
 * wrong in a way that locked players out of the platform.
 *
 * It used to select `awarded_at > last_login`, reasoning that anything
 * awarded since a player was last here cannot have been shown to them.
 * True, but last_login is only written ONCE A DAY (skulliance.php guards
 * the UPDATE on `last_login < NOW() - INTERVAL 1 DAY`, which the invite
 * and lapsed-package paths both need). So the fence does not move when a
 * player navigates -- it sits at their FIRST page load of the day, all
 * day. Any drop awarded after that point satisfies `awarded_at >` it on
 * EVERY subsequent page load, and the reveal queue was refilled on every
 * one: a modal that reopened faster than it could be dismissed, on every
 * page, for the rest of the day. The repay run awarded 43 traits to 7
 * players who were already on the site, so all 7 hit it at once.
 *
 * It needed the new column after all. dhc_trait_drops.revealed_at is the
 * fence now: NULL means owed, a timestamp means shown, and it can only be
 * stamped once.
 *
 *   ALTER TABLE dhc_trait_drops ADD COLUMN revealed_at DATETIME NULL;
 *
 * Until that runs this returns nothing and logs once. Inert is the right
 * failure: the traits are in the ledger and on the Fighters either way,
 * and the alternative failure was a player unable to use the site.
 *
 * CLAIM, THEN READ. The rows are stamped FIRST and then selected back by
 * that stamp, rather than selected and then stamped. It needs no id column
 * (there is no CREATE TABLE in the repo to take the key name from), and
 * two tabs arriving together claim disjoint sets instead of both showing
 * the same drops. If the request dies between the two statements the
 * reveal is lost and the trait is not -- the safe direction.
 *
 * SOURCES ARE NAMED, NOT INFERRED. Replaying "everything since last login"
 * would double up on referral traits, which ref_replay() already handles,
 * and on anything a future caller parks itself. A source lands here only
 * when it genuinely has no session to park in.
 */
function dhcf_replay_unattended($conn, $user_id) {
	$user_id = (int)$user_id;
	if (!($conn instanceof mysqli) || $user_id <= 0) return array();
	if (session_status() !== PHP_SESSION_ACTIVE) return array();

	/* Asked once per request. A missing column is a deploy that has not had
	   its ALTER run yet, not an error worth logging on every page load. */
	static $has_col = null;
	if ($has_col === null) {
		$c = $conn->query("SHOW COLUMNS FROM dhc_trait_drops LIKE 'revealed_at'");
		$has_col = (bool)($c && $c->num_rows);
		if (!$has_col) {
			error_log('dhcf_replay_unattended: dhc_trait_drops.revealed_at is missing, '
			        . 'so cron-awarded traits will not be revealed on the platform. '
			        . 'ALTER TABLE dhc_trait_drops ADD COLUMN revealed_at DATETIME NULL;');
		}
	}
	if (!$has_col) return array();

	$sources = defined('DHCF_UNATTENDED_SOURCES')
		? DHCF_UNATTENDED_SOURCES : array('dhcbosses');
	if (!$sources) return array();
	$in = array();
	foreach ($sources as $src) $in[] = "'" . $conn->real_escape_string($src) . "'";
	$in = implode(',', $in);

	/* Bounded by the same cap the session queue uses: a full boss week can
	   owe twenty-one, and a reveal queue is a nicety rather than a ledger.
	   What is not claimed here stays NULL and is offered again next visit. */
	$lim = (int)(defined('DHCF_UNSEEN_MAX') ? DHCF_UNSEEN_MAX : 12);

	/* CLAIM. Oldest first, so a player who is owed more than the cap sees
	   them in the order they were earned across however many visits. */
	$stamp = date('Y-m-d H:i:s');
	$ok = $conn->query("UPDATE dhc_trait_drops SET revealed_at = '$stamp'
	                     WHERE user_id = $user_id
	                       AND source IN ($in)
	                       AND revealed_at IS NULL
	                  ORDER BY awarded_at ASC LIMIT $lim");
	if (!$ok || $conn->affected_rows <= 0) return array();

	/* READ BACK exactly what this request claimed. */
	$r = $conn->query("SELECT category, slug, source FROM dhc_trait_drops
	                    WHERE user_id = $user_id
	                      AND revealed_at = '$stamp'
	                 ORDER BY awarded_at ASC");
	if (!$r) return array();

	$out = array();
	while ($row = $r->fetch_assoc()) {
		/* Through the one function that builds a drop payload, so a replayed
		   reveal cannot drift from a live one. A row whose payload will not
		   build stays claimed on purpose: it would not build next time
		   either, and leaving it NULL would offer it again forever. */
		$d = dhcf_drop_payload($conn, $user_id, $row['category'], $row['slug'], null, $row['source']);
		if ($d) { $d['why'] = 'away'; $out[] = $d; }
	}
	return $out;
}

function dhcf_commit_drop($conn, $user_id, $cat, $slug, $info, $source, $source_detail = '', $announce = true, $reveal = true) {
	$sql = sprintf(
		"INSERT INTO dhc_trait_drops (user_id, category, slug, tier, drop_rate, source, source_detail, awarded_at)
		 VALUES (%d, '%s', '%s', '%s', %.3f, '%s', '%s', NOW())",
		$user_id,
		$conn->real_escape_string($cat),
		$conn->real_escape_string($slug),
		$conn->real_escape_string($info[0]),
		(float)$info[2],
		$conn->real_escape_string($source),
		$conn->real_escape_string(substr($source_detail, 0, 120))
	);
	if (!$conn->query($sql)) {
		error_log('dhcf_award: ' . $conn->error);
		return null;
	}

	$drop = dhcf_drop_payload($conn, $user_id, $cat, $slug, $info, $source);

	/*
	 * HELD FOR REVEAL. A trait is awarded by this function, not by the modal --
	 * so a player who clicks away from a win screen still gets it, but may
	 * never SEE it. The reveal is most of the point, so the drop is parked in
	 * the session and shown on whatever page they land on next. The browser
	 * clears it once it has actually been displayed.
	 *
	 * ONLY FOR THE PLAYER WHO EARNED IT. Every caller used to be awarding to
	 * the session user, so parking unconditionally was harmless -- raids are
	 * not: endRaid() resolves lazily on whoever opens the raids list first,
	 * which is routinely the OTHER player. Without this check the defender
	 * would get a reveal modal for a trait the attacker had just won, and
	 * would never see their own. The ledger row is already written either way;
	 * what is session-scoped is the reveal, so it is scoped to the right
	 * session or skipped.
	 */
	/*
	 * AND ONLY IF NOBODY ELSE IS ALREADY SHOWING IT. $reveal is the
	 * reveal-side twin of $announce: a caller that runs its own win
	 * screen passes false, because the queue is what dhc-dropmodal.php
	 * flushes on the next page it is included from -- which is every
	 * page -- and the player would watch the same trait arrive twice.
	 * The Portal is the first caller with its own reveal; everything
	 * else still wants the generic one, which is why this defaults true.
	 */
	if ($reveal
	    && session_status() === PHP_SESSION_ACTIVE
	    && isset($_SESSION['userData']['user_id'])
	    && (int)$_SESSION['userData']['user_id'] === $user_id) {
		if (!isset($_SESSION['dhcf_unseen']) || !is_array($_SESSION['dhcf_unseen'])) {
			$_SESSION['dhcf_unseen'] = array();
			// When the queue was opened. A reveal owed from minutes ago is worth
			// showing; one owed from last week is a clear that went missing, and
			// skulliance.php drops it rather than replaying it forever. See the
			// prune there for why that failure mode is not hypothetical.
			$_SESSION['dhcf_unseen_at'] = time();
		}
		// Bounded: a reveal queue is a nicety, not a ledger. The ledger is the
		// database, and it already has every one of these.
		//
		// SIZED TO THE BIGGEST SINGLE PAYOUT PLUS ROOM, and it has been wrong
		// twice. Five was too small once an invite paid three at a time and two
		// could land between visits; nine was too small the moment the
		// welcome-back package started paying one of every category, which is
		// eight -- and a returning player can be owed invite traits in the same
		// breath. Over the cap the trait is still theirs and still in the
		// ledger; they just never see it, which is the part that matters, and
		// nothing anywhere looks wrong. See DHCF_UNSEEN_MAX.
		if (count($_SESSION['dhcf_unseen']) < DHCF_UNSEEN_MAX) $_SESSION['dhcf_unseen'][] = $drop;
	}

	// Announced from here rather than from the endpoint, so every award posts
	// no matter which caller made it. The ledger row is already written; the
	// notifier swallows its own failures and never reaches back into this.
	/*
	 * EVERY CALLER ANNOUNCES, INCLUDING DROP SHIP. This used to be skippable
	 * via a DHCF_NO_NOTIFY constant, because loading the notifier from inside
	 * a Drop Ship request declared this app's discordmsg() and made Drop
	 * Ship's own include a fatal "cannot redeclare". That is fixed at the
	 * source now: webhooks.php defines skl_discordmsg() and only aliases the
	 * bare name when SKL_WEBHOOKS_NO_ALIAS is not set, so a foreign app gets
	 * the sender without the collision and the flag is gone.
	 */
	/*
	 * DHCF_NO_NOTIFY IS BACK, and narrower than it was. It was removed once
	 * discordmsg() stopped colliding, on the understanding that loading the
	 * notifier inside a foreign app was then safe. It was not: both apps'
	 * credentials files also declare a getWebhook(), with DIFFERENT
	 * signatures, so pulling webhooks.php in here made Drop Ship's own
	 * later include a fatal -- and took its play page down, for every
	 * project, the moment anybody earned a drop.
	 *
	 * The caller sets this only while that clash is still possible. THE
	 * DROP ITSELF IS UNAFFECTED: it is committed above either way, and what
	 * is skipped is the announcement, which is the right thing to lose.
	 */
	if (!$announce) {
		/* Deliberate, and the caller is posting its own. */
	} elseif (defined('DHCF_NO_NOTIFY') && DHCF_NO_NOTIFY) {
		error_log('dhcf_commit_drop: announcement skipped for ' . $source . ' (DHCF_NO_NOTIFY)');
	} elseif (is_file(__DIR__ . '/dhcfighters-notify.php')) {
		// Buffered around the REQUIRE as well as the call: loading the notifier
		// pulls in webhooks.php, which pulls in its credentials file, and any
		// warning from that chain would land in the middle of an AJAX endpoint's
		// JSON. display_errors is on platform-wide, so this is not theoretical.
		ob_start();
		require_once __DIR__ . '/dhcfighters-notify.php';
		dhcf_notify_drop($conn, $user_id, $drop, $source);
		ob_end_clean();
	}

	/*
	 * BOTH HALVES OR NEITHER, FOR EVERY CALLER.
	 *
	 * A tethered weapon is one weapon in two art files, and the assembler
	 * will not place either without the other -- so granting a lone sash
	 * grants something the player owns and cannot build with, refused at
	 * save with a shortfall naming a trait they have never held.
	 *
	 * This lived in dhcf_award(), so it only ran on a DRAW. The Portal's
	 * win, the Portal's gifts and the welcome-back package all grant
	 * traits without drawing, and all three called straight in here --
	 * each one able to hand out half a weapon. Found from the ledger: four
	 * Lil Fren straps against three Lil Frens, which no sequence of
	 * ordinary drops can produce.
	 *
	 * THE MARK IS THE RECURSION GUARD. The partner's own row carries
	 * DHCF_PAIRED_MARK, and a row written under that mark does not pair
	 * again -- so this goes exactly one level deep however it is reached,
	 * and the backfill in dhcf_tether_repair(), which already writes under
	 * the mark, cannot double-award.
	 *
	 * Awarded even when they already hold the partner: duplicates are
	 * ordinary here, and a rule that sometimes pays the partner would be
	 * harder to explain than one that always does.
	 *
	 * AFTER the primary row and after the announcement, deliberately: a
	 * failure here costs the partner, never the drop.
	 */
	if (strpos((string) $source_detail, DHCF_PAIRED_MARK) !== 0) {
		$partner = dhcf_tethered_partner($slug);
		if ($partner !== '') {
			/* Same category by definition -- both halves are the same art
			   directory, and the rarity table is keyed by directory. */
			$pinfo = dhcf_trait_info($cat, $partner);
			if ($pinfo) {
				dhcf_commit_drop($conn, $user_id, $cat, $partner, $pinfo, $source,
					DHCF_PAIRED_MARK . $slug, $announce, $reveal);
			}
		}
	}

	return $drop;
}

/** How many copies of a slug a player holds (duplicates are separate rows). */
function dhcf_count_owned($conn, $user_id, $slug) {
	$sql = sprintf("SELECT COUNT(*) AS c FROM dhc_trait_drops WHERE user_id = %d AND slug = '%s'",
		(int)$user_id, $conn->real_escape_string($slug));
	$res = $conn->query($sql);
	if ($res && $row = $res->fetch_assoc()) return (int)$row['c'];
	return 0;
}

/* ------------------------------------------------------------------ *
 * INVENTORY AND FIGHTERS
 * ------------------------------------------------------------------ */

/**
 * TRAITS ARE CONSUMABLE.
 *
 * Owning a trait is not the same as having one free. Committing an Axe to a
 * Fighter spends it; building a second Fighter with an Axe needs a second Axe.
 * Disassembling or swapping a trait out returns it to the pool.
 *
 * That makes duplicates the point rather than dead weight -- a second copy of
 * a common is what lets you keep the first Fighter and still build another --
 * so the collection never stops being worth drawing from.
 *
 * Availability is DERIVED, never stored: owned (ledger rows) minus committed
 * (traits inside saved Fighters). Nothing can drift out of sync because there
 * is only one number, computed from two immutable-ish sources.
 */

/** Copies awarded, category => slug => count. */
function dhcf_owned($conn, $user_id) {
	$out = array();
	$sql = sprintf("SELECT category, slug, COUNT(*) AS copies, MIN(awarded_at) AS first_at
	                FROM dhc_trait_drops WHERE user_id = %d GROUP BY category, slug", (int)$user_id);
	$res = $conn->query($sql);
	if ($res) {
		while ($row = $res->fetch_assoc()) {
			$out[$row['category']][$row['slug']] = array(
				'copies' => (int)$row['copies'],
				'first'  => $row['first_at'],
			);
		}
	}
	return $out;
}

/**
 * Copies currently locked inside saved Fighters, "category|slug" => count.
 *
 * KEYED BY CATEGORY AND SLUG, because a slug is only unique WITHIN a category.
 * Nine slugs exist as both a head and a torso -- dh-alien-punk, golden-cyborg,
 * silver-cyborg, mk100, mk200, c73, dh-cop-2, inferno-wasp-guardian and
 * planet-8tz-specter -- and they are different traits with different art,
 * different rarity and separate ledger rows. Counting them by slug alone made
 * the alien punk HEAD spend the alien punk TORSO: own one of each, wear the
 * head, and the body reported zero copies free and could not be placed.
 *
 * $ignore_id skips one Fighter, which is how editing works: the build being
 * changed must not count itself as competition for its own traits.
 */
function dhcf_committed($conn, $user_id, $ignore_id = 0) {
	$counts = array();
	// disassembled_at IS NULL: a disassembled Fighter holds nothing. Its row
	// survives so its history cannot be rebuilt as if new, but its traits are
	// free again and must not read as committed.
	/*
	 * MINTING SPENDS THE TRAITS, AND SELLING DOES NOT GIVE THEM BACK.
	 *
	 * This counted only Fighters the user CURRENTLY owns, which was right
	 * until a Fighter could be sold. The moment ownership follows a token to
	 * a buyer, the seller's Fighter leaves this query and their nine traits
	 * free up on their own -- no edit, no disassembly, nothing to catch.
	 * Build, mint, sell, and the same nine traits mint again, forever.
	 *
	 * So a confirmed mint keeps counting against whoever BUILT it, wherever
	 * the Fighter has got to since. dhc_mints.built_by is set once when the
	 * row is opened and never follows a sale, which is exactly the fact
	 * needed here: user_id answers "who holds it", built_by answers "whose
	 * traits are in it", and those stopped being the same question.
	 *
	 * The second query is guarded rather than joined because dhc_mints is
	 * created on demand -- a platform that has never opened the mint page
	 * must still be able to count what a player is wearing.
	 */
	$sql = sprintf("SELECT id, traits FROM dhc_fighters
	                WHERE user_id = %d AND disassembled_at IS NULL%s",
		(int)$user_id, $ignore_id ? ' AND id <> ' . (int)$ignore_id : '');
	$res = $conn->query($sql);
	if ($res) {
		while ($row = $res->fetch_assoc()) {
			$t = json_decode($row['traits'], true) ?: array();
			// counted per occurrence: the same effect in both effects slots
			// legitimately spends two copies
			foreach ($t as $slot => $slug) {
				if ($slug === '' || $slug === null) continue;
				$k = dhcf_slot_category($slot) . '|' . $slug;
				$counts[$k] = (isset($counts[$k]) ? $counts[$k] : 0) + 1;
			}
		}
	}
	/* Minted Fighters this player built but no longer owns. Their traits were
	   spent at the mint and are not coming back. */
	$mine = @$conn->query(sprintf(
		"SELECT f.id, f.traits FROM dhc_mints m
		 INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		 WHERE m.built_by = %d AND m.state = 'confirmed'
		   AND f.user_id <> %d AND f.disassembled_at IS NULL%s",
		(int)$user_id, (int)$user_id, $ignore_id ? ' AND f.id <> ' . (int)$ignore_id : ''));
	if ($mine) {
		while ($row = $mine->fetch_assoc()) {
			$t = json_decode($row['traits'], true) ?: array();
			foreach ($t as $slot => $slug) {
				if ($slug === '' || $slug === null) continue;
				$k = dhcf_slot_category($slot) . '|' . $slug;
				$counts[$k] = (isset($counts[$k]) ? $counts[$k] : 0) + 1;
			}
		}
	}

	return $counts;
}

/** What the player can still place: category => slug => free copies. */
function dhcf_available($conn, $user_id, $ignore_id = 0) {
	$owned     = dhcf_owned($conn, $user_id);
	$committed = dhcf_committed($conn, $user_id, $ignore_id);
	$out = array();
	foreach ($owned as $cat => $traits) {
		foreach ($traits as $slug => $info) {
			$k    = $cat . '|' . $slug;
			$free = $info['copies'] - (isset($committed[$k]) ? $committed[$k] : 0);
			$out[$cat][$slug] = array(
				'copies' => $info['copies'],
				'free'   => $free > 0 ? $free : 0,
				'first'  => $info['first'],
			);
		}
	}
	return $out;
}

/**
 * Which traits in a layout the player cannot currently afford. Empty = fine.
 * Returned keyed by "category|slug", carrying both so the caller can name the
 * trait without having to guess its category back.
 *
 * PER CATEGORY, for the reason in dhcf_committed(). Summing by slug counted an
 * alien punk head and an alien punk torso as two copies of one trait, and then
 * measured that against whichever category happened to be found first.
 */
function dhcf_shortfall($available, $traits) {
	$need = array();
	foreach ($traits as $slot => $slug) {
		if ($slug === '' || $slug === null) continue;
		$cat = dhcf_slot_category($slot);
		$k   = $cat . '|' . $slug;
		if (!isset($need[$k])) $need[$k] = array('cat' => $cat, 'slug' => $slug, 'n' => 0);
		$need[$k]['n']++;
	}
	$short = array();
	foreach ($need as $k => $w) {
		$free = isset($available[$w['cat']][$w['slug']]['free'])
		      ? (int)$available[$w['cat']][$w['slug']]['free'] : 0;
		if ($free < $w['n'])
			$short[$k] = array('cat' => $w['cat'], 'slug' => $w['slug'],
			                   'need' => $w['n'], 'free' => $free);
	}
	return $short;
}

/** Saved fighters for a player, newest first. */
function dhcf_fighters($conn, $user_id) {
	$out = array();
	$sql = sprintf("SELECT * FROM dhc_fighters
	                WHERE user_id = %d AND disassembled_at IS NULL
	                ORDER BY created_at DESC", (int)$user_id);
	$res = $conn->query($sql);
	$minted = dhcf_minted_ids($conn, $user_id);
	if ($res) {
		while ($row = $res->fetch_assoc()) {
			$row['traits']  = json_decode($row['traits'], true) ?: array();
			$row['display'] = dhcf_display_name($row);
			/* So the card can grey Disassemble rather than refuse the click.
			   NOT a column on this table: dhc_mints already records it, and a
			   second copy of the truth is a second thing that can be wrong --
			   a flag that failed to write after a successful submit would let
			   a minted Fighter be disassembled, which is the one outcome the
			   whole guard exists to prevent. One query for the roster. */
			$row['minted']  = isset($minted[(int)$row['id']]);
			$out[] = $row;
		}
	}
	return $out;
}

/**
 * This player's Fighters that are on chain, as an id => true set.
 *
 * One query for a whole roster rather than one per card. Mainnet only, and
 * only states that actually reached the chain -- see
 * dhcf_minted_serial_locked(), which is the authority this mirrors for display.
 */
function dhcf_minted_ids($conn, $user_id) {
	$set = array();
	$r = @$conn->query(sprintf("SELECT fighter_id FROM dhc_mints
	                            WHERE user_id = %d AND network = 'mainnet'
	                              AND state IN ('submitted','confirmed')", (int)$user_id));
	if ($r) while ($row = $r->fetch_assoc()) $set[(int)$row['fighter_id']] = true;
	return $set;
}

function dhcf_clean_traits($traits) {
	$clean = array();
	foreach (dhcf_slots() as $slot) {
		if (!empty($traits[$slot])) $clean[$slot] = (string)$traits[$slot];
	}
	return $clean;
}

/**
 * Save a new Fighter, spending its traits. Returns [ok, message, row].
 *
 * Wrapped in a transaction because availability is derived from the very table
 * being written: two saves racing each other would both read the same free
 * copies and both commit them. The UNIQUE key on serial covers the numbering
 * race separately -- a collision just retries with the next number.
 */
function dhcf_save_fighter($conn, $user_id, $traits, $name = '') {
	$user_id = (int)$user_id;
	if ($user_id <= 0) return array(false, 'Not signed in.', null);

	$clean = dhcf_clean_traits($traits);
	if (!$clean) return array(false, 'Nothing to save.', null);

	// Enforced here, not only in the browser: the page is a suggestion.
	// Same boundary as the missing-parts check: the page is a suggestion. A
	// stale tab, or one opened before this rule landed, must not commit a
	// pairing the renderers will then refuse to draw.
	if (!empty($clean['head']) && !empty($clean['headgear'])
	    && dhcf_headgear_blocked($clean['head'], $clean['headgear'])) {
		return array(false, dhcf_trait_name('headgear', $clean['headgear']) . ' cannot be worn with '
			. dhcf_trait_name('head', $clean['head']) . '.', null);
	}

	/* THE SAME BOUNDARY, AND IT WAS MISSING. DHCF_ARMS_EXCLUSIVE lived only in
	   dhc-assembler.php's JavaScript, so unlike the headgear rule beside it the
	   arms/weapon pairing was advisory -- a stale tab or a hand-edited link
	   could commit a Fighter whose weapon rests on arms that are not there, and
	   the Collection, the Arena and the Discord embed would all draw it wrong. */
	if (dhcf_arms_weapon_clash(
			isset($clean['arms']) ? $clean['arms'] : '',
			isset($clean['weapon']) ? $clean['weapon'] : '')) {
		return array(false, dhcf_trait_name('weapon', $clean['weapon'])
			. ' is drawn against the torso\'s own arms, so it cannot be worn with '
			. dhcf_trait_name('arms', $clean['arms']) . '.', null);
	}

	/* And the same for a head that refuses a companion. The Demon grips the
	   torso and the bare skull with its claws, so a head that is missing or
	   armoured over leaves the claws holding nothing; dhcf_layers() drops the
	   companion in that case, which would silently charge a player for a trait
	   that never appears. Refuse the save instead. */
	if (!empty($clean['head']) && !empty($clean['companion'])
	    && dhcf_companion_blocked($clean['head'], $clean['companion'])) {
		return array(false, dhcf_trait_name('companion', $clean['companion'])
			. ' has nothing to hold onto on a '
			. dhcf_trait_name('head', $clean['head']) . '.', null);
	}

	$missing = dhcf_missing_required($clean);
	if ($missing) {
		/* WITH SOMEWHERE TO GO. The bare refusal sent a new member back to
		   Discord to ask "how do you get more to build 3??" -- the answer is
		   one game per missing slot and it is already in the config. */
		return array(false, 'A Fighter needs a ' . implode(', ', $missing) . '.'
		                  . dhcf_missing_hint($missing), null);
	}

	$name  = dhcf_clean_name($name);
	$json  = json_encode($clean);

	$conn->begin_transaction();
	try {
		$short = dhcf_shortfall(dhcf_available($conn, $user_id), $clean);
		if ($short) {
			$conn->rollback();
			$names = array();
			foreach ($short as $s) $names[] = dhcf_trait_name($s['cat'], $s['slug']);
			return array(false, 'You have already used: ' . implode(', ', $names), null);
		}

		/*
		 * UNIQUE, and checked INSIDE the transaction for the same reason the
		 * originality bonus is: two players saving the same configuration at the
		 * same moment must not both succeed. A read outside the transaction is a
		 * race with a friendly-looking outcome -- both told yes, one of them
		 * wrong.
		 */
		/*
		 * AND THE NAME, checked here for exactly the reason the combination
		 * below is: two players naming a Fighter the same thing in the same
		 * second must not both be told yes. Before the save, so the player
		 * never gets as far as owning a name they cannot keep.
		 */
		if ($name !== '') {
			$held = dhcf_name_holder($conn, $name);
			if ($held) { $conn->rollback(); return array(false, dhcf_name_taken_message($held), null); }
		}

		$taken = dhcf_hash_holder($conn, dhcf_traits_hash($clean));
		if ($taken) {
			$conn->rollback();
			return array(false, 'That exact combination already exists — '
				. DHCF_SERIAL_PREFIX . str_pad((string)(int)$taken['serial'], DHCF_SERIAL_PAD, '0', STR_PAD_LEFT)
				. ', built by ' . $taken['username']
				. '. Change any one piece and this Fighter is yours alone.', null);
		}

		for ($try = 0; $try < 5; $try++) {
			$serial = dhcf_next_serial($conn);
			$newest = dhcf_newest_trait_at($conn, $user_id, $clean);
			// Inside the transaction: two players saving the same configuration at
			// once must not both be told they were first.
			$sc     = dhcf_score_with_bonus($conn, $user_id, $clean);
			$score  = $sc['total'];
			$sql = sprintf(
				"INSERT INTO dhc_fighters (user_id, serial, name, traits, traits_hash, rarity_score, rules_version, newest_trait_at, created_at, updated_at)
				 VALUES (%d, %d, %s, '%s', '%s', %d, '%s', %s, NOW(), NOW())",
				$user_id, $serial,
				$name === '' ? 'NULL' : "'" . $conn->real_escape_string($name) . "'",
				$conn->real_escape_string($json),
				$conn->real_escape_string($sc['hash']), $score,
				$conn->real_escape_string(DHCF_RULES_VERSION),
				$newest === null ? 'NOW()' : "'" . $conn->real_escape_string($newest) . "'"
			);
			if ($conn->query($sql)) {
				$id = $conn->insert_id;
				$conn->commit();
				$saved = array(
					'id'      => $id,
					'serial'  => $serial,
					'name'    => $name,
					'display' => $name !== '' ? $name : dhcf_default_name($serial),
					'score'   => $score,
					'base'    => $sc['base'],
					'bonus'   => $sc['bonus'],
					'traits'  => $clean,
				);
				// After the commit, never before: an announcement for a save
				// that then rolled back would be a lie, and the render is slow
				// enough to be worth keeping outside the transaction.
				/* Same escape hatch as dhcf_commit_drop()'s: a foreign app
				   that cannot load the notifier must not be made to. */
				if (!(defined('DHCF_NO_NOTIFY') && DHCF_NO_NOTIFY)
				    && is_file(__DIR__ . '/dhcfighters-notify.php')) {
					ob_start();
					require_once __DIR__ . '/dhcfighters-notify.php';
					dhcf_notify_fighter($conn, $user_id, $saved);
					ob_end_clean();
				}
				return array(true, 'Saved.', $saved);
			}
			if ($conn->errno !== 1062) break;   // 1062 = serial taken, retry
		}
		$conn->rollback();
		error_log('dhcf_save_fighter: ' . $conn->error);
		return array(false, 'Could not save.', null);
	} catch (Exception $e) {
		$conn->rollback();
		error_log('dhcf_save_fighter: ' . $e->getMessage());
		return array(false, 'Could not save.', null);
	}
}

/**
 * The most recent award date among the traits a layout uses.
 *
 * This is what the monthly board ranks on, NOT when the Fighter was saved.
 * Saving keys the wrong thing: disassemble in September, rebuild the identical
 * Fighter on the 1st, and a created_at window hands it the new month for no
 * new play. Trait recency cannot be laundered that way -- to place in a month
 * you must have earned something in it.
 *
 * MAX over the awards of each slug, so holding several copies dates the
 * Fighter by the newest one.
 */
function dhcf_newest_trait_at($conn, $user_id, $traits) {
	$slugs = array();
	foreach ($traits as $slot => $slug) {
		if ($slug === '' || $slug === null) continue;
		$slugs[] = "'" . $conn->real_escape_string($slug) . "'";
	}
	if (!$slugs) return null;
	$sql = sprintf("SELECT MAX(awarded_at) AS m FROM dhc_trait_drops
	                WHERE user_id = %d AND slug IN (%s)", (int)$user_id, implode(',', $slugs));
	$res = $conn->query($sql);
	if ($res && $row = $res->fetch_assoc()) return $row['m'];
	return null;
}

/** Which category a slug belongs to, by searching the rarity table. */
/**
 * FIRST category holding this slug -- which is a guess, and wrong for the nine
 * slugs that are both a head and a torso (see dhcf_committed()). Use the
 * category you already have wherever there is one; this remains only for
 * callers that genuinely have nothing but a slug.
 */
function dhcf_category_of($slug) {
	foreach (dhcf_rarity() as $cat => $traits) if (isset($traits[$slug])) return $cat;
	return '';
}

/** Change a Fighter's traits, releasing the old set and spending the new. */
function dhcf_update_fighter($conn, $user_id, $fighter_id, $traits) {
	$user_id = (int)$user_id; $fighter_id = (int)$fighter_id;
	$clean = dhcf_clean_traits($traits);
	if (!$clean) return array(false, 'Nothing to save.', null);
	// Same boundary as the missing-parts check: the page is a suggestion. A
	// stale tab, or one opened before this rule landed, must not commit a
	// pairing the renderers will then refuse to draw.
	if (!empty($clean['head']) && !empty($clean['headgear'])
	    && dhcf_headgear_blocked($clean['head'], $clean['headgear'])) {
		return array(false, dhcf_trait_name('headgear', $clean['headgear']) . ' cannot be worn with '
			. dhcf_trait_name('head', $clean['head']) . '.', null);
	}

	/* THE SAME BOUNDARY, AND IT WAS MISSING. DHCF_ARMS_EXCLUSIVE lived only in
	   dhc-assembler.php's JavaScript, so unlike the headgear rule beside it the
	   arms/weapon pairing was advisory -- a stale tab or a hand-edited link
	   could commit a Fighter whose weapon rests on arms that are not there, and
	   the Collection, the Arena and the Discord embed would all draw it wrong. */
	if (dhcf_arms_weapon_clash(
			isset($clean['arms']) ? $clean['arms'] : '',
			isset($clean['weapon']) ? $clean['weapon'] : '')) {
		return array(false, dhcf_trait_name('weapon', $clean['weapon'])
			. ' is drawn against the torso\'s own arms, so it cannot be worn with '
			. dhcf_trait_name('arms', $clean['arms']) . '.', null);
	}

	/* And the same for a head that refuses a companion. The Demon grips the
	   torso and the bare skull with its claws, so a head that is missing or
	   armoured over leaves the claws holding nothing; dhcf_layers() drops the
	   companion in that case, which would silently charge a player for a trait
	   that never appears. Refuse the save instead. */
	if (!empty($clean['head']) && !empty($clean['companion'])
	    && dhcf_companion_blocked($clean['head'], $clean['companion'])) {
		return array(false, dhcf_trait_name('companion', $clean['companion'])
			. ' has nothing to hold onto on a '
			. dhcf_trait_name('head', $clean['head']) . '.', null);
	}

	$missing = dhcf_missing_required($clean);
	if ($missing) {
		/* WITH SOMEWHERE TO GO. The bare refusal sent a new member back to
		   Discord to ask "how do you get more to build 3??" -- the answer is
		   one game per missing slot and it is already in the config. */
		return array(false, 'A Fighter needs a ' . implode(', ', $missing) . '.'
		                  . dhcf_missing_hint($missing), null);
	}

	/*
	 * A MINTED FIGHTER CHANGES ON CHAIN OR NOT AT ALL.
	 *
	 * The owner's rule, and it is better than the prohibition it replaced.
	 * Stripping a Fighter of its good traits before listing it is not
	 * forbidden here -- it is made self-defeating, because saving the change
	 * rewrites the datum and re-renders the art, so the token on the
	 * marketplace shows exactly the gutted Fighter the buyer would receive.
	 * Nobody strips one in order to sell it.
	 *
	 * It also makes the chain truthful BY CONSTRUCTION rather than by
	 * tracking: the database and the datum cannot drift apart if changing one
	 * requires changing the other.
	 */
	if (function_exists('dhcmint_is_minted')) {
		$minted = dhcmint_is_minted($conn, $fighter_id);
		if ($minted) {
			if (!dhcmint_holds_nft($conn, $user_id, $fighter_id)) {
				return array(false, 'This Fighter is minted and its NFT is not in a wallet you have '
					. 'registered - if it is listed for sale, cancel the listing first. A minted '
					. 'Fighter can only be changed by whoever holds it.', null);
			}
			/*
			 * CHANGING IT IS ALLOWED, AND THEN THE TOKEN OWES AN UPDATE.
			 *
			 * This used to refuse outright and tell the player to "use Update
			 * on the mint page" -- a page with no Update on it. The only way
			 * to change a minted Fighter was to be an admin on the rehearsal
			 * page, so the advice was a loop with no exit.
			 *
			 * The save goes through now and dhcmint_mark_stale() below flags
			 * the mint, which is what that function and the datum_stale column
			 * were built for. CIP-68 exists precisely so a token can follow
			 * its subject; refusing the edit threw that away to keep the two
			 * in step, when the whole point is that they can be PUT back in
			 * step.
			 *
			 * THE WINDOW IS THE COST AND IT IS DELIBERATE. Between the save
			 * and the update transaction, the chain describes what this
			 * Fighter WAS. That is visible to the player, announced, and
			 * listed for review -- and on preprod it is the thing being
			 * tested. Before mainnet opens, decide whether a changed Fighter
			 * should also go back through approval: the art changes, which is
			 * exactly what the review exists to look at.
			 */
		}
	}

	$conn->begin_transaction();
	try {
		// ignore this fighter's own commitments -- it is being replaced, so the
		// traits it currently holds are available to it
		$short = dhcf_shortfall(dhcf_available($conn, $user_id, $fighter_id), $clean);
		if ($short) {
			$conn->rollback();
			$names = array();
			foreach ($short as $s) $names[] = dhcf_trait_name($s['cat'], $s['slug']);
			return array(false, 'You have already used: ' . implode(', ', $names), null);
		}
		/* Same uniqueness rule as a new save, excluding this Fighter -- editing
		   one into the shape it already has must not refuse itself. */
		$taken = dhcf_hash_holder($conn, dhcf_traits_hash($clean), $fighter_id);
		if ($taken) {
			$conn->rollback();
			return array(false, 'That exact combination already exists — '
				. DHCF_SERIAL_PREFIX . str_pad((string)(int)$taken['serial'], DHCF_SERIAL_PAD, '0', STR_PAD_LEFT)
				. ', built by ' . $taken['username']
				. '. Change any one piece and this Fighter is yours alone.', null);
		}

		$newest = dhcf_newest_trait_at($conn, $user_id, $clean);
		$sc     = dhcf_score_with_bonus($conn, $user_id, $clean, $fighter_id);
		$sql = sprintf("UPDATE dhc_fighters SET traits = '%s', traits_hash = '%s', rarity_score = %d,
		                rules_version = '%s', newest_trait_at = %s, updated_at = NOW()
		                WHERE id = %d AND user_id = %d",
			$conn->real_escape_string(json_encode($clean)),
			$conn->real_escape_string($sc['hash']), $sc['total'],
			$conn->real_escape_string(DHCF_RULES_VERSION),
			$newest === null ? 'NOW()' : "'" . $conn->real_escape_string($newest) . "'",
			$fighter_id, $user_id);
		if (!$conn->query($sql)) { $conn->rollback(); return array(false, 'Could not save.', null); }
		$conn->commit();

		/*
		 * A MINTED FIGHTER THAT CHANGES LEAVES THE CHAIN BEHIND.
		 *
		 * The datum still describes what this Fighter WAS, which is not
		 * dangerous but is no longer true -- and nothing else would ever
		 * notice. Flagged here rather than discovered later, because this is
		 * the only moment that knows a change happened.
		 *
		 * Flagged, not fixed: rewriting the datum costs a transaction fee and
		 * needs a wallet to pay it, so it is the owner's move. admin-mint.php
		 * lists what is outstanding.
		 */
		if (function_exists('dhcmint_mark_stale')) dhcmint_mark_stale($conn, $fighter_id);

		return array(true, 'Saved.', array('id' => $fighter_id, 'score' => $sc['total'], 'traits' => $clean));
	} catch (Exception $e) {
		$conn->rollback();
		return array(false, 'Could not save.', null);
	}
}

/**
 * Disassemble: delete the Fighter and return every trait it held.
 *
 * The traits come back automatically because availability is derived -- with
 * the row gone, nothing counts those copies as committed. No inventory write,
 * so no way for the two to disagree. The serial goes back into the pool for
 * the same reason: nothing holds it any more.
 *
 * A REAL delete. It used to mark the row instead, on the grounds that keeping
 * it stopped a Fighter being disassembled and rebuilt as though newly made --
 * but that protection never lived here. The monthly board ranks on
 * newest_trait_at, which dhcf_newest_trait_at() reads from dhc_trait_drops,
 * the append-only ledger of when each trait was AWARDED. Rebuilding the same
 * Fighter reproduces the same timestamp, and the ledger is never deleted. The
 * originality check ignores disassembled rows too. So the row was carrying
 * history and nothing else, and the table reads better holding only Fighters
 * that exist.
 *
 * dhc_trait_drops still records everything that was ever earned, so what a
 * player holds is always reconstructible even though what they built is not.
 */
function dhcf_delete_fighter($conn, $user_id, $fighter_id) {
	/*
	 * UNLESS IT HAS BEEN MINTED, in which case the number is not the
	 * platform's to give away any more.
	 *
	 * THE COMMENT ON ajax/dhc-delete-fighter.php SAYS THE SERIAL IS
	 * "RELEASED, NOT RETIRED" AND THAT DELETING A CHARACTER "COSTS THE
	 * COLLECTION NOTHING". That was true, and minting makes it false:
	 * dhcf_next_serial() hands out the lowest unused number, so freeing 449
	 * means the next Fighter anyone builds becomes 449 -- while DHC2F449 is
	 * sitting in somebody's wallet pointing at a character that no longer
	 * exists. Two different Fighters would claim one asset name, and the
	 * second could not be minted at all.
	 *
	 * ONLY A MINT THAT REACHED THE CHAIN COUNTS. draft, pinned, built and
	 * failed put nothing anywhere, so they must not strand a Fighter.
	 */
	if (dhcf_minted_serial_locked($conn, (int)$fighter_id)) return false;

	$sql = sprintf("DELETE FROM dhc_fighters WHERE id = %d AND user_id = %d",
		(int)$fighter_id, (int)$user_id);
	return $conn->query($sql) && $conn->affected_rows > 0;
}

/**
 * Has this Fighter been minted on mainnet? Then its number is permanent.
 *
 * Tolerant of dhc_mints not existing: the mint tables are created on demand
 * from admin-mint.php, and a platform that has never opened that page must
 * still be able to disassemble a Fighter.
 */
function dhcf_minted_serial_locked($conn, $fighter_id) {
	$sql = sprintf("SELECT 1 FROM dhc_mints
	                WHERE fighter_id = %d AND network = 'mainnet'
	                  AND state IN ('submitted','confirmed') LIMIT 1", (int)$fighter_id);
	$r = @$conn->query($sql);
	return $r && $r->num_rows > 0;
}

/**
 * Rename, or clear the override by passing ''. Returns [ok, message].
 *
 * IT USED TO RETURN A BARE BOOLEAN AND NEVER REFUSE ANYTHING, which is how
 * the platform ended up able to hold two Fighters with the same name. The
 * name is going into on-chain metadata beside the serial, so a duplicate is
 * no longer only a cosmetic collision -- it is two permanent records
 * claiming to be the same character.
 */
function dhcf_rename_fighter($conn, $user_id, $fighter_id, $name) {
	$name = dhcf_clean_name($name);
	if ($name !== '') {
		$held = dhcf_name_holder($conn, $name, (int)$fighter_id);
		if ($held) return array(false, dhcf_name_taken_message($held));
	}
	$sql = sprintf("UPDATE dhc_fighters SET name = %s, updated_at = NOW() WHERE id = %d AND user_id = %d",
		$name === '' ? 'NULL' : "'" . $conn->real_escape_string($name) . "'",
		(int)$fighter_id, (int)$user_id);
	if (!$conn->query($sql)) return array(false, 'Could not save that name.');
	return array(true, '');
}

/*
 * ------------------------------------------------------------------
 * FIGHTER NAMES ARE UNIQUE. The three functions below are the whole rule.
 *
 * WHY IT MATTERS MORE THAN IT USED TO. A given name was decoration while a
 * Fighter lived only in this database -- two "Reaper"s were a curiosity.
 * Minting changes that: the name travels into the token's metadata and
 * cannot be edited afterwards, so two Fighters sharing one is two permanent
 * records claiming to be the same character. The rule is enforced at the
 * earliest point a name is chosen rather than at the mint, because by the
 * mint the player has lived with the name for weeks and being told to
 * change it then is the worse moment to find out.
 *
 * A DISASSEMBLED FIGHTER DOES NOT HOLD ITS NAME, the same way it does not
 * hold its serial or its trait combination (see dhcf_hash_holder). The
 * character no longer exists; reserving a word for it forever would be
 * hoarding.
 * ------------------------------------------------------------------
 */

/**
 * The one form a name is stored and compared in.
 *
 * Canonicalising on the way IN is what lets the comparison stay a plain
 * case-insensitive match: collapse runs of whitespace here and "Red  Reaper"
 * can never be stored as a second "Red Reaper". Doing it the other way --
 * storing whatever was typed and normalising in SQL -- means an expression
 * per comparison and one of them being forgotten.
 *
 * mb_ereg_replace, not preg_replace, so a non-breaking space pasted in from
 * somewhere else collapses too; \s in PCRE without /u does not match one.
 */
function dhcf_clean_name($name) {
	$name = (string) $name;
	if (function_exists('mb_ereg_replace')) {
		$name = (string) mb_ereg_replace('[[:space:]]+', ' ', $name);
	} else {
		$name = preg_replace('/\s+/u', ' ', $name);
	}
	return trim(mb_substr($name, 0, 48));
}

/**
 * Who already has this name, or null. Excludes one Fighter so renaming a
 * Fighter to what it is already called does not refuse itself.
 *
 * TWO WAYS A NAME CAN BE TAKEN, and only the first is obvious:
 *
 *   1. Another live Fighter is called it.
 *   2. It is another live Fighter's NUMBER. Nothing stores "DHC2F000421" in
 *      the name column -- dhcf_display_name() derives it from the serial --
 *      so a player typing that string would shadow a Fighter that has no
 *      given name at all, and two cards in the Collection would read the
 *      same with nothing in either row to explain it.
 *
 * Returns the serial and username, like dhcf_hash_holder, so the refusal can
 * say which Fighter and whose.
 */
function dhcf_name_holder($conn, $name, $exclude_id = 0) {
	$name = dhcf_clean_name($name);
	if ($name === '') return null;

	$sql = sprintf("SELECT f.serial, u.username FROM dhc_fighters f
	                INNER JOIN users u ON u.id = f.user_id
	                WHERE LOWER(TRIM(f.name)) = LOWER('%s') AND f.disassembled_at IS NULL%s
	                LIMIT 1",
		$conn->real_escape_string($name),
		$exclude_id ? ' AND f.id <> ' . (int)$exclude_id : '');
	$res = $conn->query($sql);
	if ($res && $res->num_rows) return $res->fetch_assoc();

	/* Case 2. The prefix is config, so this reads it rather than spelling it. */
	$pat = '/^' . preg_quote(DHCF_SERIAL_PREFIX, '/') . '0*(\d+)$/i';
	if (preg_match($pat, $name, $m)) {
		$sql = sprintf("SELECT f.serial, u.username FROM dhc_fighters f
		                INNER JOIN users u ON u.id = f.user_id
		                WHERE f.serial = %d AND f.disassembled_at IS NULL%s
		                LIMIT 1",
			(int)$m[1], $exclude_id ? ' AND f.id <> ' . (int)$exclude_id : '');
		$res = $conn->query($sql);
		if ($res && $res->num_rows) return $res->fetch_assoc();
	}
	return null;
}

/** The refusal, worded the same wherever it is raised. */
function dhcf_name_taken_message($held) {
	return 'That name is taken — ' . dhcf_default_name((int)$held['serial'])
		. ', built by ' . $held['username'] . '. Fighter names are unique, so pick another.';
}

/**
 * Every name held by more than one live Fighter. For admin-dhc-names.php.
 *
 * Grouped on the canonical form rather than the stored one so a pair that
 * differs only in case or spacing is reported as the duplicate it is --
 * rows predating dhcf_clean_name() were never canonicalised on the way in.
 */
function dhcf_duplicate_names($conn) {
	$seen = array(); $out = array();
	$res = $conn->query("SELECT f.id, f.serial, f.name, u.username
	                     FROM dhc_fighters f INNER JOIN users u ON u.id = f.user_id
	                     WHERE f.name IS NOT NULL AND TRIM(f.name) <> ''
	                       AND f.disassembled_at IS NULL
	                     ORDER BY f.serial ASC");
	if (!$res) return array();
	while ($r = $res->fetch_assoc()) {
		$k = mb_strtolower(dhcf_clean_name($r['name']));
		if ($k === '') continue;
		$seen[$k][] = $r;
	}
	foreach ($seen as $k => $rows) if (count($rows) > 1) $out[$k] = $rows;
	return $out;
}

/**
 * Drops awarded today, source => count. One query rather than ten.
 *
 * CURDATE() is server midnight, which is the same boundary the claim endpoint
 * counts against -- so what the interface promises and what the server allows
 * cannot drift apart.
 */
/**
 * HOW MANY TRAITS A GAME STILL HAS FOR YOU TODAY, keyed by its own URL.
 *
 * THE QUESTION THIS ANSWERS IS NOT THE ONE dhcfighters.php ANSWERS. That
 * page's table is a reference: every game, the category it pays, what you
 * hold of it, how far the set has filled. Useful, and too much to read
 * before deciding what to play. The owner was opening it before every
 * session, clicking through to the games tab, and reading fourteen rows
 * to learn one thing per row: if I play this, do I get a trait.
 *
 * So this is that one thing and nothing else. No totals, no categories,
 * no unlock progress -- a count, against the same CURDATE() boundary the
 * claim endpoint enforces.
 *
 * KEYED BY URL BECAUSE THAT IS WHAT THE READERS HAVE. The Play menu is
 * hand-written anchors and the Launchpad catalogue is a list of URLs;
 * neither knows a DHCF game key, and teaching both of them one would be
 * a third list to keep in step.
 *
 * ONLY GAMES WITH A REAL DAILY COUNT. DHC Bosses pays when the week
 * closes and Drop Ship only when you take the lead -- a number against
 * either would be a lie, and those rows carry limit_note for exactly
 * that reason on the full table.
 *
 * MEMOISED, because the navbar draws on every page and this is one query.
 *
 * @return array url => array('left','cap')
 */
function dhcf_drops_glance($conn, $user_id) {
	static $memo = null, $memo_for = null;
	$uid = (int) $user_id;
	if ($memo !== null && $memo_for === $uid) return $memo;

	$out = array();
	if ($uid > 0) {
		$today = dhcf_drops_today($conn, $uid);
		foreach ($GLOBALS['DHCF_GAMES'] as $key => $g) {
			if (!empty($g['unlisted'])) continue;
			if (empty($g['url']))       continue;
			/* A limit that is not a daily count cannot be shown as one. */
			if (!empty($g['limit_note'])) continue;
			$cap = dhcf_cap($key);
			if ($cap <= 0) continue;
			$used = isset($today[$key]) ? (int) $today[$key] : 0;
			/* 'cat' is TODAY'S category for this game, not its permanent
			   one -- the badge shows the daily spread, so it has to follow
			   the rotation like everything else does. 'wildcard' for the
			   sources that pay any category. */
			$out[$g['url']] = array('left' => max(0, $cap - $used), 'cap' => $cap,
			                        'cat'  => dhcf_category_for($key));
		}
	}
	$memo = $out; $memo_for = $uid;
	return $out;
}

/**
 * The glance as one character.
 *
 * A NUMBER RATHER THAN "2 of 3", which is the owner's call and the right
 * one: beside a menu entry the denominator is noise -- it is the same 3
 * on every row -- and the question is only ever "is there one for me".
 * Zero is drawn too, and is the whole point: an empty space beside a
 * game is indistinguishable from a game that never pays.
 *
 * THE CIRCLED NUMERALS, U+2460 and friends, and the height they cost is
 * the stylesheet's problem rather than this function's.
 *
 * Worth recording, because one obvious fix does not work and one less
 * obvious one does. FONT FALLBACK IGNORES font-family: a face without
 * U+2460 is substituted for one that has it -- on Apple platforms the
 * colour emoji face -- so pinning the family pins something that was
 * never going to render the character. That face's LINE BOX is what grew
 * every row carrying a count to half as tall again as its neighbours.
 *
 * But font-size DOES reach a substituted glyph, and a box with an
 * explicit height has a line box of its own that the glyph's metrics
 * cannot push. So the characters are kept and contained -- see
 * .dhcf-glance in dist/flexbox.css.
 *
 * Drawing a digit and ringing it in CSS was tried in between. It worked
 * on height and came out as an ellipse, because the width was being
 * taken from somewhere this rule did not control.
 */
function dhcf_drops_glyph($n) {
	$g = array('⓪', '①', '②', '③', '④', '⑤', '⑥', '⑦', '⑧', '⑨', '⑩');
	$n = max(0, (int) $n);
	return isset($g[$n]) ? $g[$n] : (string) $n;
}

/**
 * The badge for one URL, or '' when that URL has nothing to say.
 *
 * Returns markup, so it is safe to echo straight into a menu. The title
 * carries the sentence the glyph compresses, for anyone who hovers and
 * for a screen reader -- the glyph alone reads as "circled digit two".
 */
function dhcf_drops_badge($conn, $user_id, $url) {
	$all = dhcf_drops_glance($conn, $user_id);
	if (!isset($all[$url])) return '';
	$left = (int) $all[$url]['left'];
	$cap  = (int) $all[$url]['cap'];
	$txt  = $left > 0
		? $left . ' of ' . $cap . ' trait drops left today'
		: 'no trait drops left today';
	/* WHICH CATEGORY, BESIDE HOW MANY LEFT. The spread rotates daily and
	   this badge is the thing people actually check, so the mark saves a
	   trip to the Fighters page to find out what today pays. Named in the
	   tooltip as well as marked, because a letter is a reminder for
	   somebody who knows the set and nothing at all for somebody who does
	   not. */
	$cat  = isset($all[$url]['cat']) ? $all[$url]['cat'] : '';
	$mark = function_exists('dhcf_cat_mark') ? dhcf_cat_mark($cat) : '';
	if ($mark !== '' && $cat !== '' && $cat !== 'wildcard') {
		$txt = ucfirst($cat) . ' today. ' . $txt;
	}
	return '<span class="dhcf-glance' . ($left > 0 ? '' : ' out')
	     . '" title="' . htmlspecialchars($txt) . '" aria-label="' . htmlspecialchars($txt)
	     . '">' . $mark . dhcf_drops_glyph($left) . '</span>';
}

/**
 * Badge every game link in a block of menu HTML, from the data.
 *
 * WHY THIS EXISTS. The badge used to be echoed by hand beside each <a>,
 * seventeen call sites, and adding a game meant remembering to add an
 * eighteenth. Twice it was not remembered: Drop Ship never had one in
 * its life, and Sarcophagus only got one because it was added by hand on
 * the same evening the game shipped. A list you have to remember to
 * update is a list that goes stale, and the menu is the one surface
 * where a missing badge reads as "this game pays nothing".
 *
 * So the menu is now derived from dhcf_drops_glance(), which already
 * decides from the config which URLs have something to say -- it skips
 * anything unlisted, anything whose limit is not a daily count, and
 * anything with no cap. Link a game in the menu and it badges itself.
 * Link something that is not a game and nothing happens.
 *
 * MATCHED ON THE EXACT href, so a URL that is a prefix of another cannot
 * steal its badge -- monstrocity.php and monstrocity.php#boss are
 * different games and the longer one is matched first for the same
 * reason. Injected before the closing tag of that anchor only, so an
 * anchor containing markup of its own keeps it.
 */
function dhcf_badge_nav($conn, $user_id, $html) {
	$all = dhcf_drops_glance($conn, $user_id);
	if (!$all) return $html;
	/* Longest href first: '...monstrocity.php#boss' must not be matched by
	   the rule for 'monstrocity.php'. */
	$urls = array_keys($all);
	usort($urls, function ($a, $b) { return strlen($b) - strlen($a); });
	foreach ($urls as $url) {
		$badge = dhcf_drops_badge($conn, $user_id, $url);
		if ($badge === '') continue;
		/* The anchor for exactly this href, up to its own </a>. */
		$re = '~(<a\s[^>]*href="' . preg_quote($url, '~') . '"[^>]*>)(.*?)(</a>)~s';
		$html = preg_replace_callback($re, function ($m) use ($badge) {
			/* Already badged (a hand-written call survived): leave it. */
			if (strpos($m[2], 'dhcf-glance') !== false) return $m[0];
			return $m[1] . $m[2] . $badge . $m[3];
		}, $html, 1);
	}
	return $html;
}

function dhcf_drops_today($conn, $user_id) {
	$out = array();
	// Excludes tethered second halves, exactly as the cap in dhcf_award() does.
	// This is what draws the "N of N left today" line, so counting a paired row
	// here would tell a player they had spent a drop they still have.
	$sql = sprintf("SELECT source, COUNT(*) AS c FROM dhc_trait_drops
	                WHERE user_id = %d AND awarded_at >= CURDATE()
	                  AND (source_detail IS NULL OR source_detail NOT LIKE '%s%%')
	                GROUP BY source",
		(int)$user_id, $conn->real_escape_string(DHCF_PAIRED_MARK));
	$res = $conn->query($sql);
	if ($res) while ($row = $res->fetch_assoc()) $out[$row['source']] = (int)$row['c'];
	return $out;
}

/* ------------------------------------------------------------------ *
 * LEADERBOARD
 * ------------------------------------------------------------------ */

/**
 * Top fighters. $period 'ath' or 'monthly'.
 *
 * Ranked on the single best Fighter a player has, with total fighters saved as
 * the tie-break -- so the board rewards one exceptional build, and volume only
 * separates players who already match on quality.
 */
function dhcf_leaderboard($conn, $period = 'ath', $limit = 25) {
	/*
	 * MONTHLY = a Fighter BUILT this month that carries a trait EARNED this
	 * month. Both, not either, because each condition alone has a hole and
	 * they are different holes:
	 *
	 *   created_at alone     -- disassemble September's winner on the 1st,
	 *                           rebuild it identically, get a fresh date and
	 *                           the new month for no new play.
	 *   newest_trait_at alone-- keep September's winner, slot in any trait
	 *                           earned in October, and it is back on the board
	 *                           without being a new character at all.
	 *
	 * Requiring both closes each with the other. Re-entering with last month's
	 * champion now costs a disassembly AND a fresh drop -- the same price as
	 * building a new character, which is the point: the monthly board resets so
	 * newer players get a shot, and last month's winner should not re-enter on
	 * an edit.
	 *
	 * Editing an old Fighter still improves it for ALL-TIME. That board has no
	 * window and never needed one.
	 *
	 * Disassembled Fighters are gone from the table entirely, so no period has
	 * to exclude them any more.
	 */
	$where = ($period === 'monthly')
		? "WHERE f.disassembled_at IS NULL
		     AND f.created_at      >= DATE_FORMAT(NOW(), '%Y-%m-01')
		     AND f.newest_trait_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
		: "WHERE f.disassembled_at IS NULL";
	$sql = "SELECT f.user_id,
	               MAX(f.rarity_score) AS best_score,
	               COUNT(*)            AS fighters
	        FROM dhc_fighters f
	        $where
	        GROUP BY f.user_id
	        ORDER BY best_score DESC, fighters DESC
	        LIMIT " . (int)$limit;
	$rows = array();
	$res = $conn->query($sql);
	if ($res) while ($row = $res->fetch_assoc()) $rows[] = $row;
	return $rows;
}

/**
 * Recompute every stored score. For after the rarity maths changes.
 *
 * Includes disassembled Fighters on purpose: their scores are unused today,
 * but leaving a stale number on a row that history can still be read from
 * would make the record disagree with the rules that produced it.
 */
/**
 * THE IMAGE LAYERS FOR A FIGHTER, in draw order -- one answer for every still
 * renderer (the gallery grid, the roster cards, anything else that draws a
 * saved Fighter from PHP).
 *
 * The live canvas has its own copy in JS because it redraws on every click,
 * and the Discord render composites with GD rather than <img> tags; all three
 * ask dhcf_armless_mode() the same question, so they agree.
 *
 * Each entry: cat, slug, nudge (percent, for translateY) and clip ('' | 'left'
 * | 'right'), where clip marks the single-sided-arm restore layer -- the normal
 * torso showing through on the side the arm does not cover.
 *
 * $webroot is the filesystem path to the art root (the folder holding 1000/),
 * needed only to see whether a torso has an armless variant. Pass '' to skip
 * that test and always use the plain torso.
 */
function dhcf_layers($traits, $webroot = '') {
	/*
	 * THE PAIRING RULES ARE RESOLVED ONCE, in dhcf_effective_traits(), and
	 * both this and dhcmint_metadata() read the result. They used to each
	 * apply their own answer and the metadata's was wrong -- a refused
	 * headgear was missing from the picture and named in the token.
	 *
	 * The per-slot checks below are kept as well, deliberately: this function
	 * is called directly from a dozen places with hand-built arrays, and a
	 * belt that only works when somebody remembered the braces is not a belt.
	 */
	if (function_exists('dhcf_effective_traits')) $traits = dhcf_effective_traits($traits);

	$arms = isset($traits['arms']) ? $traits['arms'] : '';
	$mode = dhcf_armless_mode($arms);
	$out  = array();

	$head = isset($traits['head']) ? $traits['head'] : '';

	/* BOTH HALVES OR NEITHER. The companion slot is dropped below when a head
	   refuses it, and the claws are a derived layer that would otherwise
	   survive the drop -- leaving a pair of hands gripping nothing. */
	$twoPart = !empty($traits['companion'])
	           && dhcf_companion_two_part($traits['companion'])
	           && !dhcf_companion_blocked($head, $traits['companion']);

	foreach (dhcf_layer_order($traits) as $slot) {
		if (empty($traits[$slot])) continue;
		// Headgear this head refuses is dropped rather than drawn. A Fighter
		// saved before the rule existed still carries the pairing, and the
		// traits stay the player's either way -- what changes is the picture.
		if ($slot === 'headgear' && dhcf_headgear_blocked($head, $traits[$slot])) continue;
		/* Same rule for a companion a head refuses -- the Demon has no room on
		   a Beheaded Cyborg. Dropped rather than assumed impossible: a Fighter
		   saved before the rule existed still carries the pairing, and its
		   traits are not at risk, only the picture. */
		if ($slot === 'companion' && dhcf_companion_blocked($head, $traits[$slot])) continue;
		$slug  = $traits[$slot];
		$cat   = dhcf_slot_category($slot);
		$nudge = isset(DHCF_NUDGE[$slug]) ? (float)DHCF_NUDGE[$slug] / 10 : 0;

		/* A weapon whose base has to tuck behind THIS torso's shoulder.
		   Added to the flat nudge rather than replacing it, so a trait
		   with both keeps its own offset and gains the per-pair one. */
		if (dhcf_slot_category($slot) === 'weapon' && !empty($traits['torso'])
		    && isset(DHCF_WEAPON_TORSO_NUDGE[$slug][$traits['torso']])) {
			$nudge += (float) DHCF_WEAPON_TORSO_NUDGE[$slug][$traits['torso']] / 10;
		}

		/* A torso may borrow another's armless plate when the two differ only
		   in the arms -- see DHCF_ARMLESS_ALIAS. The borrowed slug is what the
		   path is built from, so it has to be resolved here and not just
		   tested for. */
		$noarms  = $slot === 'torso' ? dhcf_armless_slug($slug) : $slug;
		$armless = ($slot === 'torso' && $mode !== 'none' && $webroot !== ''
		            && is_file($webroot . '/1000/torso-noarms/' . $noarms . '.png'));

		/*
		 * THE NECK FILL, IMMEDIATELY UNDER THE TORSO.
		 *
		 * Some heads do not reach the edge of the torso's neck socket, and the
		 * gap left over is a hole in the character's outline -- so the
		 * BACKGROUND comes through it and the head reads as detached. One flat
		 * black shape behind the torso closes it for every torso at once.
		 *
		 * UNDER the torso is what makes one shared shape workable: everything
		 * it spills sideways or downwards is hidden by the torso itself, so
		 * only its top edge has to be right. dhc-neckfill.php
		 * computes it as the region that is never open sky for ANY
		 * torso/arms/head combination in the game.
		 *
		 * ONLY WITH A HEAD ON. With no head the socket is open sky rather than
		 * a hole, and a black plate in it is just a black plate -- the
		 * generator leaves the no-head case out of its safety set for exactly
		 * this reason, so the layer must not be drawn without one.
		 */
		if ($slot === 'torso' && !empty($traits['head']) && $webroot !== ''
		    && is_file($webroot . '/1000/neckfill/neckfill.png')) {
			$out[] = array('cat' => 'neckfill', 'slug' => 'neckfill',
			               'nudge' => 0, 'clip' => '');
		}

		$out[] = array('cat' => $armless ? 'torso-noarms' : $cat,
		               'slug' => $armless ? $noarms : $slug,
		               'nudge' => $nudge, 'clip' => '');

		/* put back the arm a single-sided trait does not cover -- from the
		   torso's OWN art, never the borrowed plate's, so a damaged torso
		   restores its damaged arm */
		if ($armless && $mode === 'hybrid') {
			$out[] = array('cat' => 'torso', 'slug' => $slug, 'nudge' => $nudge,
			               'clip' => DHCF_ONE_ARM[$arms]);
		}

		/*
		 * THE ATTACHED COMPANION'S FRONT HALF. Same shape as the arm restore
		 * above: one trait, a second derived layer, pairing by slug across a
		 * directory that is not a slot. Emitted right after the HEAD, so the
		 * claws land over the face and under any headgear -- see
		 * DHCF_COMPANION_TWO_PART for why that position and not another.
		 */
		if ($twoPart && $slot === dhcf_twopart_hands_after($traits)) {
			$out[] = array('cat' => 'companion-front', 'slug' => $traits['companion'],
			               'nudge' => 0, 'clip' => '');
		}
	}

	/*
	 * A Fighter with no head still wears the claws. The loop above hangs them
	 * off the head layer, which is the right anchor when there is one and no
	 * anchor at all when there is not -- and a headless Fighter is a real
	 * saved state, not a hypothetical. Appended last in that case, which is
	 * where the companion slot would have put them anyway.
	 */
	if ($twoPart && empty($traits[dhcf_twopart_hands_after($traits)])) {
		$out[] = array('cat' => 'companion-front', 'slug' => $traits['companion'],
		               'nudge' => 0, 'clip' => '');
	}
	return $out;
}

/** CSS for a layer's clip, '' when it is not clipped. */
function dhcf_layer_clip_css($clip) {
	if ($clip === 'right') return 'clip-path:inset(0 0 0 ' . DHCF_ONE_ARM_SPLIT . '%)';
	if ($clip === 'left')  return 'clip-path:inset(0 ' . (100 - DHCF_ONE_ARM_SPLIT) . '% 0 0)';
	return '';
}

/**
 * What a rescore WOULD change, without writing anything.
 *
 * SPLIT OUT so the CLI and the admin page cannot disagree about the damage.
 * They showed the same numbers only because the loop was copied, and a
 * second opinion about this shape is the bug class that has cost this
 * codebase twice already.
 *
 * Returns ['rows','live','gone','hashfix','changed'] where changed is a
 * list of [id, user_id, old, new] sorted by the size of the move.
 */
function dhcf_rescore_preview($conn) {
	$out = array('rows' => 0, 'live' => 0, 'gone' => 0, 'hashfix' => 0, 'changed' => array());
	$res = $conn->query("SELECT id, user_id, traits, rarity_score, traits_hash, disassembled_at
	                       FROM dhc_fighters");
	if (!$res) return $out;
	$rows = array();
	while ($r = $res->fetch_assoc()) $rows[] = $r;

	foreach ($rows as $r) {
		$out['rows']++;
		if ($r['disassembled_at'] !== null) $out['gone']++;
		$t   = json_decode($r['traits'], true) ?: array();
		$new = (int)dhcf_score_with_bonus($conn, (int)$r['user_id'], $t, (int)$r['id'])['total'];
		$old = (int)$r['rarity_score'];
		if ($new !== $old) $out['changed'][] = array((int)$r['id'], (int)$r['user_id'], $old, $new);
		if (dhcf_traits_hash($t) !== $r['traits_hash']) $out['hashfix']++;
	}
	$out['live'] = $out['rows'] - $out['gone'];
	usort($out['changed'], function ($a, $b) { return abs($b[3] - $b[2]) <=> abs($a[3] - $a[2]); });
	return $out;
}

/**
 * Drop the cached rank pools. Returns how many files went.
 *
 * NECESSARY AFTER A RESCORE AND EASY TO MISS. dhcf_rank_pool() keys its
 * cache on COUNT(*) and MAX(updated_at), on the reasoning that nothing but
 * a Fighter being saved, edited or disassembled can change the pool. A
 * rescore breaks that assumption: it rewrites rarity_score on every row and
 * touches neither the count nor updated_at, so the stamp is unmoved and the
 * stale pool is served until somebody happens to save a Fighter.
 *
 * Clearing here rather than bumping updated_at on purpose -- that column is
 * when the PLAYER last changed their Fighter, and a maintenance pass has no
 * business rewriting it.
 */
function dhcf_rank_cache_clear() {
	$n = 0;
	foreach ((array)glob(__DIR__ . '/dhcrenders/rankpool-*.json') as $f) {
		if (@unlink($f)) $n++;
	}
	return $n;
}

function dhcf_rescore_all($conn) {
	$n = 0;
	// Hashes first, so the originality pass below compares against a table
	// where every row's fingerprint is already canonical -- rescoring against
	// half-written hashes would hand the bonus to the wrong builder.
	$res = $conn->query("SELECT id, traits FROM dhc_fighters");
	$rows = array();
	if ($res) while ($row = $res->fetch_assoc()) $rows[] = $row;
	foreach ($rows as $row) {
		$t = json_decode($row['traits'], true) ?: array();
		$conn->query(sprintf("UPDATE dhc_fighters SET traits_hash = '%s' WHERE id = %d",
			$conn->real_escape_string(dhcf_traits_hash($t)), (int)$row['id']));
	}
	$res = $conn->query("SELECT id, user_id, traits FROM dhc_fighters");
	if ($res) {
		while ($row = $res->fetch_assoc()) {
			$t  = json_decode($row['traits'], true) ?: array();
			$sc = dhcf_score_with_bonus($conn, (int)$row['user_id'], $t, (int)$row['id']);
			$conn->query(sprintf("UPDATE dhc_fighters SET rarity_score = %d WHERE id = %d",
				$sc['total'], (int)$row['id']));
			$n++;
		}
	}
	return $n;
}
