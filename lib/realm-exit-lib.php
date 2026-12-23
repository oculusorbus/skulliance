<?php
/**
 * lib/realm-exit-lib.php -- the realms that were shut down, and how far
 * their owners had got first.
 *
 * THE QUESTION. A player said it plainly: "I closed mine down after about
 * a month because I found that I just couldn't maintain it from losing
 * all my stuff." That is one of two very different stories and they need
 * opposite fixes. Either people establish a realm, look at the upgrade
 * prices and never come back -- an onboarding problem -- or they build
 * one, play for weeks, get worn down by raids and quit, which is a
 * balance problem. Nothing on the platform could tell them apart.
 *
 * EVERY DEACTIVATION IS A DECISION. toggleRealmState() is the only thing
 * that sets active = '0' and it matches on the signed-in user's own id,
 * so nothing here is the system pruning: somebody pressed the button.
 * (The Skull Paper says a realm not raided in a month is "subject to
 * being automatically deactivated". Nothing implements that.)
 *
 * THE CREATION DATE IS GONE, AND THAT IS NOT A BUG I CAN READ AROUND.
 * Deactivating OVERWRITES realms.created_date with the time of the
 * deactivation, because that column is what enforces the thirty-day wait
 * before reactivating. So for every realm in this list the one date that
 * would answer "how long did they last" has been replaced by the date
 * they left. How far they got therefore has to be read off what they
 * BUILT and what they DID, which survives:
 *
 *   levels      -- realms_locations, untouched by deactivation. Every
 *                  location starts at 0, so a sum of 0 means they never
 *                  bought a single upgrade.
 *   raids       -- the raids table keeps both sides and its own dates.
 *   levels lost -- raids_locations records every level a raid credited
 *                  or debited, by side, so what raiding COST them is a
 *                  ledger rather than an inference.
 *
 * A deactivated_date column would fix the gap for everyone who leaves
 * from here on. See the note on the admin page.
 */

/** Locations all start at level 0, so this is "never bought anything". */
if (!defined('RX_UNBUILT')) define('RX_UNBUILT', 0);

/**
 * One row per shut-down realm.
 *
 * Returns array() when a table is missing rather than throwing -- this is
 * a read-only screen and mysqli_report is off, so a query naming a column
 * that does not exist returns false and every caller must cope.
 */
function rx_rows($conn) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	$sql = "SELECT r.id, r.name, u.username,
	               r.created_date                  AS left_at,
	               COALESCE(l.levels, 0)           AS levels,
	               COALESCE(o.made, 0)             AS raids_made,
	               COALESCE(d.taken, 0)            AS raids_taken,
	               COALESCE(d.lost, 0)             AS raids_lost,
	               COALESCE(dmg.levels_lost, 0)    AS levels_lost,
	               COALESCE(won.levels_won, 0)     AS levels_won,
	               COALESCE(loot.points, 0)        AS points_lost,
	               o.last_at                       AS last_attack,
	               d.last_at                       AS last_defence
	          FROM realms r
	          INNER JOIN users u ON u.id = r.user_id
	          LEFT JOIN (SELECT realm_id, SUM(level) AS levels
	                       FROM realms_locations GROUP BY realm_id) l
	                 ON l.realm_id = r.id
	          LEFT JOIN (SELECT offense_id, COUNT(*) AS made, MAX(created_date) AS last_at
	                       FROM raids GROUP BY offense_id) o
	                 ON o.offense_id = r.id
	          LEFT JOIN (SELECT defense_id, COUNT(*) AS taken,
	                            SUM(outcome = 1) AS lost, MAX(created_date) AS last_at
	                       FROM raids GROUP BY defense_id) d
	                 ON d.defense_id = r.id
	          LEFT JOIN (SELECT rd.defense_id, SUM(rl.amount) AS levels_lost
	                       FROM raids_locations rl
	                       INNER JOIN raids rd ON rd.id = rl.raid_id
	                      WHERE rl.faction = 'defense' AND rl.type = 'debit'
	                      GROUP BY rd.defense_id) dmg
	                 ON dmg.defense_id = r.id
	          LEFT JOIN (SELECT rd.defense_id, SUM(rl.amount) AS levels_won
	                       FROM raids_locations rl
	                       INNER JOIN raids rd ON rd.id = rl.raid_id
	                      WHERE rl.faction = 'defense' AND rl.type = 'credit'
	                      GROUP BY rd.defense_id) won
	                 ON won.defense_id = r.id
	          LEFT JOIN (SELECT rd.defense_id, SUM(rp.amount) AS points
	                       FROM raids_projects rp
	                       INNER JOIN raids rd ON rd.id = rp.raid_id
	                      GROUP BY rd.defense_id) loot
	                 ON loot.defense_id = r.id
	         WHERE r.active = '0'
	         ORDER BY r.created_date DESC";
	$res = @$conn->query($sql);
	if (!($res instanceof mysqli_result)) return $out;
	while ($row = $res->fetch_assoc()) {
		$row['levels']      = (int) $row['levels'];
		$row['raids_made']  = (int) $row['raids_made'];
		$row['raids_taken'] = (int) $row['raids_taken'];
		$row['raids_lost']  = (int) $row['raids_lost'];
		$row['levels_lost'] = (int) $row['levels_lost'];
		$row['levels_won']  = (int) $row['levels_won'];
		$row['points_lost'] = (int) $row['points_lost'];
		$row['band']        = rx_band($row);
		$row['quit_after']  = rx_quit_after($row);
		$out[] = $row;
	}
	return $out;
}

/**
 * WHICH STORY THIS REALM IS.
 *
 * Deliberately three, because three is what the decision needs: the
 * first is an onboarding failure, the third is a balance one, and the
 * middle one is neither -- somebody who built a realm and never found
 * the raid screen, which is a signposting problem and was already
 * measured at 31% of active owners.
 */
function rx_band($row) {
	$levels = isset($row['levels']) ? (int) $row['levels'] : 0;
	$made   = isset($row['raids_made']) ? (int) $row['raids_made'] : 0;
	$taken  = isset($row['raids_taken']) ? (int) $row['raids_taken'] : 0;
	if ($levels <= RX_UNBUILT && $made === 0 && $taken === 0) return 'never-built';
	if ($made === 0) return 'built-never-raided';
	return 'played';
}

/** The band, in the words the decision gets made in. */
function rx_band_says($band) {
	/* "Never raided anyone" rather than "built it up and never raided":
	   a realm with no levels that somebody ELSE attacked lands in this
	   band too, and calling that one built up would be a flat lie about
	   the only person here who was driven out before they started. */
	$says = array(
		'never-built'        => 'Established it and never bought an upgrade',
		'built-never-raided' => 'Never raided anyone',
		'played'             => 'Raided somebody, then shut it down',
	);
	return isset($says[$band]) ? $says[$band] : $band;
}

/**
 * Days between the last raid they were in and the day they left, or null
 * when they were never in one.
 *
 * THIS IS THE ONE THAT ANSWERS THE COMPLAINT. "Worn down and quit" looks
 * like a short gap after a raid they lost. "Drifted away" looks like
 * weeks. The creation date is gone, so this is the only timeline left.
 */
function rx_quit_after($row) {
	$last = '';
	foreach (array('last_attack', 'last_defence') as $k) {
		if (!empty($row[$k]) && $row[$k] > $last) $last = $row[$k];
	}
	if ($last === '' || empty($row['left_at'])) return null;
	$gap = strtotime($row['left_at']) - strtotime($last);
	if ($gap === false) return null;
	return (int) floor(max(0, $gap) / 86400);
}

/**
 * Fold the rows into the figures the question is actually about.
 *
 * by_band is the headline. bled is the subset that matters for the
 * reported complaint: people who played, were raided, and lost levels
 * doing it -- and of those, how many left within a week of their last
 * raid.
 */
function rx_summary($rows) {
	$out = array(
		'total' => count($rows), 'by_band' => array(),
		'raided' => 0, 'lost_levels' => 0, 'left_within_a_week' => 0,
		'levels_lost' => 0, 'points_lost' => 0, 'net_levels' => 0,
	);
	foreach (array('never-built', 'built-never-raided', 'played') as $b) $out['by_band'][$b] = 0;
	foreach ($rows as $r) {
		if (isset($out['by_band'][$r['band']])) $out['by_band'][$r['band']]++;
		if ($r['raids_taken'] > 0) $out['raided']++;
		if ($r['levels_lost'] > 0) {
			$out['lost_levels']++;
			if ($r['quit_after'] !== null && $r['quit_after'] <= 7) $out['left_within_a_week']++;
		}
		$out['levels_lost'] += $r['levels_lost'];
		$out['points_lost'] += $r['points_lost'];
		$out['net_levels']  += $r['levels_won'] - $r['levels_lost'];
	}
	return $out;
}

/**
 * The same read for the realms still standing, so the exits can be put
 * against something. Without it "nine realms were raided before they
 * closed" has no denominator and means nothing.
 */
function rx_living($conn) {
	$out = array('total' => 0, 'raided' => 0, 'lost_levels' => 0);
	if (!($conn instanceof mysqli)) return $out;
	$sql = "SELECT COUNT(*) AS total,
	               SUM(CASE WHEN d.taken > 0 THEN 1 ELSE 0 END) AS raided,
	               SUM(CASE WHEN dmg.levels_lost > 0 THEN 1 ELSE 0 END) AS lost_levels
	          FROM realms r
	          LEFT JOIN (SELECT defense_id, COUNT(*) AS taken FROM raids GROUP BY defense_id) d
	                 ON d.defense_id = r.id
	          LEFT JOIN (SELECT rd.defense_id, SUM(rl.amount) AS levels_lost
	                       FROM raids_locations rl
	                       INNER JOIN raids rd ON rd.id = rl.raid_id
	                      WHERE rl.faction = 'defense' AND rl.type = 'debit'
	                      GROUP BY rd.defense_id) dmg
	                 ON dmg.defense_id = r.id
	         WHERE r.active = '1'";
	$res = @$conn->query($sql);
	if (!($res instanceof mysqli_result) || !$res->num_rows) return $out;
	$row = $res->fetch_assoc();
	return array(
		'total'       => (int) $row['total'],
		'raided'      => (int) $row['raided'],
		'lost_levels' => (int) $row['lost_levels'],
	);
}

/**
 * The sentence the page leads with.
 *
 * WRITTEN FROM THE NUMBERS, never alongside them -- a headline typed by
 * hand goes stale the first time the data moves, and this screen exists
 * to be believed. Says only what the counts support, and says plainly
 * when they support nothing yet.
 */
function rx_verdict($sum) {
	$n = (int) $sum['total'];
	if ($n === 0) return 'No realm has been shut down. There is nothing to explain yet.';
	$never  = (int) $sum['by_band']['never-built'];
	$built  = (int) $sum['by_band']['built-never-raided'];
	$played = (int) $sum['by_band']['played'];
	if ($n < 5) {
		return 'Only ' . $n . ' realm' . ($n === 1 ? ' has' : 's have') . ' been shut down, which '
		     . 'is too few to read a pattern into. The rows below are the whole story.';
	}
	$lead = '';
	if ($never >= $played && $never >= $built) {
		$lead = 'Most were abandoned before anything was built: ' . $never . ' of ' . $n
		      . ' never bought a single upgrade. That is an onboarding problem, not a balance one.';
	} elseif ($played >= $never && $played >= $built) {
		$lead = 'Most had been played: ' . $played . ' of ' . $n . ' had raided somebody before '
		      . 'they shut the realm down. These are people who understood it and left anyway.';
	} else {
		$lead = 'Most never raided anyone: ' . $built . ' of ' . $n . '. They did not quit the '
		      . 'game, they never found the half of it that pays.';
	}
	if ($sum['lost_levels'] > 0) {
		$lead .= ' ' . $sum['lost_levels'] . ' of them had levels taken off by raiders';
		if ($sum['left_within_a_week'] > 0) {
			$lead .= ', and ' . $sum['left_within_a_week'] . ' left within a week of the last raid '
			       . 'they were in';
		}
		$lead .= '.';
	}
	return $lead;
}
