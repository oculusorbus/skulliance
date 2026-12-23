<?php
/**
 * Which collections a Boss Battles boss accepts fighters from.
 *
 * WHY THIS EXISTS: `bosses.collection_id` is a single column, so a boss drew
 * its roster from exactly one collection. That was fine while every project
 * had one collection on one chain. Projects now have collections on Cardano,
 * Solana, XRPL and Polygon, and a holder on the wrong chain simply could not
 * fight their own project's boss -- `canFight` tested one policy and the
 * roster fetch posted one policy.
 *
 * MANY COLLECTIONS, SO A JOIN TABLE, NOT A COLUMN -- the same shape and the
 * same reasoning as `monstrocity_theme_collections`, which solved this for
 * themes. One boss keeps ONE shared health pool and ONE bounty, which is the
 * point of a boss; the alternative was a duplicate boss per chain, each with
 * its own pool, the same art, and a separate leaderboard row.
 *
 * `bosses.collection_id` STAYS and still works. A boss with nothing attached
 * behaves exactly as it always did, so this is additive: no existing boss
 * changes until somebody ticks a box.
 */

/**
 * Does the link table exist?
 *
 * ASKED OUT LOUD for the same reason monstrocity_theme_links_table() asks:
 * NOTHING IN THE CODEBASE CREATES IT. It is a manual step out of
 * monstrocity-schema.md, and mysqli does not throw for a missing table -- the
 * query just returns false. Without this check the feature degrades to
 * silence, the admin's ticks vanish, and the form still says "Saved."
 */
function monstrocity_boss_links_table($conn) {
	static $have = null;
	if ($have === null) {
		$r = $conn->query("SHOW TABLES LIKE 'boss_collections'");
		$have = (bool)($r && $r->num_rows);
	}
	return $have;
}

/**
 * array(boss_id => array('policy', ...)); bosses with nothing attached are
 * simply absent, and the caller falls back to their own collection_id.
 *
 * Two plain reads rather than GROUP_CONCAT: that truncates at
 * group_concat_max_len without saying so, which here would mean a holder
 * quietly unable to field their NFTs. Same call made in
 * monstrocity_theme_policies().
 */
function monstrocity_boss_policies($conn) {
	$out = array();
	if (!monstrocity_boss_links_table($conn)) return $out;
	$res = $conn->query(
		/* IS NOT NULL as well as <> '': a NULL policy makes `c.policy <> ''`
		   evaluate to NULL, which is not TRUE, so the row drops out anyway --
		   but silently. Both stated. A collection with no policy id can never
		   match an NFT, so it must not count as an attachment. */
		'SELECT bc.boss_id, c.policy
		   FROM boss_collections bc
		   JOIN collections c ON c.id = bc.collection_id
		  WHERE c.policy IS NOT NULL AND c.policy <> \'\'
		  ORDER BY bc.boss_id ASC, bc.sort_order ASC, c.id ASC');
	if (!$res) return $out;
	while ($r = $res->fetch_assoc()) {
		$id = (int)$r['boss_id'];
		if (!isset($out[$id])) $out[$id] = array();
		if (!in_array($r['policy'], $out[$id], true)) $out[$id][] = $r['policy'];
	}
	return $out;
}

/**
 * Every policy one boss accepts, best-known first.
 *
 * THE BOSS'S OWN collection_id IS ALWAYS INCLUDED, whatever is attached. A
 * boss cannot be made unfightable by its own holders through a half-finished
 * edit in the admin, and an existing boss with no links keeps exactly the one
 * policy it has always had.
 */
function monstrocity_boss_policy_list($own_policy, $linked) {
	$out = array();
	$own_policy = trim((string)$own_policy);
	if ($own_policy !== '') $out[] = $own_policy;
	foreach ((array)$linked as $p) {
		$p = trim((string)$p);
		if ($p !== '' && !in_array($p, $out, true)) $out[] = $p;
	}
	return $out;
}

/**
 * Collection ids ticked for a boss, in order.
 */
function monstrocity_boss_links($conn, $boss_id) {
	$out = array();
	if (!monstrocity_boss_links_table($conn)) return $out;
	$r = $conn->query('SELECT collection_id FROM boss_collections
	                    WHERE boss_id = ' . (int)$boss_id . '
	                    ORDER BY sort_order ASC, collection_id ASC');
	if ($r) while ($x = $r->fetch_assoc()) $out[] = (int)$x['collection_id'];
	return $out;
}

/**
 * How many NFTs this player holds against each policy.
 *
 * The boss list already asked which policies a player holds, to decide
 * canFight. This asks HOW MANY, which is the thing the ordering below needs
 * and the only reason the query is not still a DISTINCT.
 *
 * Keyed on the policy exactly as the collections table stores it, because
 * that is also where the bosses' own policies come from, so the two sides
 * cannot disagree about case. A lowercase key is written alongside it for
 * anything that has been normalised on the way through.
 *
 * @return array policy => count
 */
function monstrocity_policy_counts($conn, $user_id) {
	$out = array();
	$uid = (int)$user_id;
	if ($uid <= 0 || !($conn instanceof mysqli)) return $out;
	$res = @$conn->query(
		'SELECT c.policy AS policy, COUNT(*) AS n
		   FROM nfts n
		   INNER JOIN collections c ON c.id = n.collection_id
		  WHERE n.user_id = ' . $uid . '
		    AND c.policy IS NOT NULL AND c.policy <> \'\'
		  GROUP BY c.policy');
	/* A failed query answers the same as "holds nothing", and both leave the
	   list in exactly the order it already had. The alternative -- guessing
	   -- would reshuffle somebody's picker on a hiccup. */
	if (!$res) return $out;
	while ($r = $res->fetch_assoc()) {
		$p = trim((string)$r['policy']);
		if ($p === '') continue;
		$out[$p] = (int)$r['n'];
		$lc = strtolower($p);
		if (!isset($out[$lc])) $out[$lc] = (int)$r['n'];
	}
	return $out;
}

/**
 * The bosses a player holds the most of, first.
 *
 * REQUESTED: "the order of monstrocity bosses should be ordered by project
 * based on the user's holdings. They shouldn't have to sift through the
 * entire page or use the dropdown just to get to the bosses they can
 * actually battle. The project bosses they own the most of should show at
 * the top."
 *
 * BY PROJECT, AND THE PROJECTS STAY WHOLE. This is not a sort of bosses --
 * it is a sort of GROUPS of bosses. get-bosses.php's own ORDER BY comment
 * says why, and it is the trap here: "this list is shown unfiltered by
 * default, so without project and collection leading the sort every
 * project's bosses interleave by difficulty and the picker is a jumble."
 * Ordering boss by boss on a holdings count would reintroduce exactly that
 * jumble, with the added confusion that two bosses of the same project
 * would be separated by somebody else's.
 *
 * So each project's bosses keep their existing order and their adjacency,
 * and only the projects move.
 *
 * A POLICY IS COUNTED ONCE PER PROJECT. Several of a project's bosses
 * usually accept the same collections -- that is what the boss_collections
 * link is for -- and summing per boss would multiply a holding by however
 * many bosses happened to list it.
 *
 * THE TIEBREAK IS EXPLICIT, AND ON PHP 8 IT IS BELT AND BRACES. usort has
 * been stable since 8.0 and this platform is PHP 8 throughout, so dropping
 * it would change nothing -- mutation confirmed. It stays because the
 * comparator should be total on its own terms rather than borrowing a
 * guarantee from the sort it is handed to. First appearance in the incoming
 * list is the SQL order, which is the order this had before holdings
 * existed -- so a player who holds nothing sees exactly what they always
 * saw, and that part IS load-bearing and is asserted.
 *
 * @param array $bosses  rows carrying projectId (or projectName) and policies
 * @param array $counts  policy => how many the player holds
 */
function monstrocity_boss_order_by_holdings($bosses, $counts) {
	/* A FAST PATH, not a guard: the loops below already answer an empty list
	   with an empty list, which mutation confirmed. It stays because it is
	   the shape of the "no bosses configured" case and says so. */
	if (!$bosses) return $bosses;

	$groups = array(); $first = array();
	foreach ($bosses as $i => $b) {
		/* projectId where there is one; the name is the fallback, because a
		   row without an id must still group with its own kind rather than
		   each becoming a project of one. */
		$k = isset($b['projectId']) && $b['projectId'] !== null && $b['projectId'] !== ''
		     ? 'i' . (int)$b['projectId']
		     : 'n' . (isset($b['projectName']) ? (string)$b['projectName'] : '');
		if (!isset($groups[$k])) { $groups[$k] = array(); $first[$k] = $i; }
		$groups[$k][] = $b;
	}

	$held = array();
	foreach ($groups as $k => $rows) {
		$seen = array(); $n = 0;
		foreach ($rows as $b) {
			$pl = isset($b['policies']) && is_array($b['policies']) ? $b['policies'] : array();
			/* A boss with no linked collections still has its own policy,
			   which is what `policy` carries. */
			if (!$pl && isset($b['policy'])) $pl = array($b['policy']);
			foreach ($pl as $p) {
				$p = trim((string)$p);
				if ($p === '' || isset($seen[$p])) continue;
				$seen[$p] = true;
				if (isset($counts[$p]))                     $n += (int)$counts[$p];
				elseif (isset($counts[strtolower($p)]))     $n += (int)$counts[strtolower($p)];
			}
		}
		$held[$k] = $n;
	}

	$keys = array_keys($groups);
	usort($keys, function ($a, $b) use ($held, $first) {
		if ($held[$a] !== $held[$b]) return $held[$b] - $held[$a];   // most first
		return $first[$a] - $first[$b];                              // else as it came
	});

	$out = array();
	foreach ($keys as $k) foreach ($groups[$k] as $b) $out[] = $b;
	return $out;
}
