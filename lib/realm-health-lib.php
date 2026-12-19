<?php
/**
 * lib/realm-health-lib.php -- do realms get used, or just built?
 *
 * THE QUESTION, asked by the owner and never measured: "players that setup
 * realms will just a) abandon them b) focus only on location upgrades
 * c) completely miss that there's raid capability because it's such a tiny
 * menu item."
 *
 * All three are answerable from data already stored -- realms, their
 * location levels, the raids table and the activity wall -- and none of
 * them had ever been asked. A worry with no number attached gets argued
 * about; a number gets fixed.
 *
 * THE CLASSIFIERS ARE PURE AND THE IO IS NOT, the same split the missions
 * admin uses, so the rules can be tested without a database.
 */

/**
 * Days since activity, as a bucket name.
 *
 * THE LAST BUCKET IS NOT "NEVER", however much the null looks like it.
 * The activity wall is pruned at 120 days (see platform-activity.md), so
 * an owner quiet for longer falls off it entirely and arrives here as
 * null -- indistinguishable from somebody who has genuinely never done
 * anything. The first run of this page reported 36 of 68 realms as never
 * seen, and several of those owners have hundreds of raids behind them.
 *
 * So it is labelled for what it actually means. The two cases cannot be
 * told apart from this data and the label must not pretend otherwise.
 */
function rh_bucket($days) {
	if ($days === null) return 'over 120 days';
	$days = (int) $days;
	if ($days <= 1)  return 'today';
	if ($days <= 7)  return 'this week';
	if ($days <= 30) return 'this month';
	return 'gone quiet';
}

/** The buckets in the order they should be read, worst last. */
function rh_bucket_order() {
	return array('today', 'this week', 'this month', 'gone quiet', 'over 120 days');
}

/**
 * What stage a realm has reached.
 *
 * 'raided'    -- has launched at least one raid. The feature was found.
 * 'upgraded'  -- has put a level into a location but never raided. This is
 *                the owner's worry (b), and it is also the DESIGNED path
 *                for a while: you need an army before you can take one
 *                anywhere. It only becomes a problem if realms sit here.
 * 'built'     -- a realm exists and nothing has happened in it.
 */
function rh_stage($raid_count, $total_levels) {
	if ((int) $raid_count > 0)   return 'raided';
	if ((int) $total_levels > 0) return 'upgraded';
	return 'built';
}

function rh_stage_order() { return array('raided', 'upgraded', 'built'); }

/**
 * One row per realm: owner, levels put in, raids launched, days since the
 * owner last did ANYTHING on the platform.
 *
 * ACTIVITY, NOT RAIDS, FOR THE QUIET MEASURE. A realm whose owner plays
 * every day but never raids is a Realms problem; one whose owner has not
 * opened the site in a month is not, and the fix for the two is nothing
 * alike. Reading last-seen from the activity wall tells them apart.
 *
 * LEFT JOINs throughout: a realm with no levels and no raids is precisely
 * the row this exists to count, and an INNER JOIN would drop it.
 */
function rh_rows($conn) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	$sql = "SELECT r.id, r.name, u.id AS user_id, u.username,
	               COALESCE(l.levels, 0)  AS levels,
	               COALESCE(o.raids, 0)   AS raids,
	               a.last_seen
	          FROM realms r
	          INNER JOIN users u ON u.id = r.user_id
	          LEFT JOIN (SELECT realm_id, SUM(level) AS levels
	                       FROM realms_locations GROUP BY realm_id) l
	                 ON l.realm_id = r.id
	          LEFT JOIN (SELECT offense_id, COUNT(*) AS raids
	                       FROM raids GROUP BY offense_id) o
	                 ON o.offense_id = r.id
	          LEFT JOIN (SELECT user_id, MAX(created_at) AS last_seen
	                       FROM activity GROUP BY user_id) a
	                 ON a.user_id = u.id
	         WHERE r.active = '1'";
	$res = @$conn->query($sql);
	if (!$res) return $out;                 /* no activity table yet: say nothing */
	while ($row = $res->fetch_assoc()) {
		$seen = $row['last_seen'];
		$days = $seen ? (int) floor((time() - strtotime($seen)) / 86400) : null;
		$out[] = array(
			'realm'  => (string) $row['name'],
			'who'    => (string) $row['username'],
			'levels' => (int) $row['levels'],
			'raids'  => (int) $row['raids'],
			'days'   => $days,
			'stage'  => rh_stage($row['raids'], $row['levels']),
			'bucket' => rh_bucket($days),
		);
	}
	return $out;
}

/**
 * Fold the rows into the three figures that answer the question.
 *
 * Returns total, by_stage, by_bucket, and -- the one that matters --
 * `stuck`: realms whose owner is still ACTIVE and has still never raided.
 * A realm that never raided because its owner left is an onboarding
 * problem; one whose owner is here every week and still has not found the
 * Attack panel is a navigation problem. Only the second is this page's
 * business.
 */
function rh_summary($rows) {
	$out = array('total' => 0, 'by_stage' => array(), 'by_bucket' => array(),
	             'stuck' => 0, 'stuck_pct' => 0.0, 'active' => 0);
	foreach (rh_stage_order()  as $k) $out['by_stage'][$k]  = 0;
	foreach (rh_bucket_order() as $k) $out['by_bucket'][$k] = 0;
	foreach ((array) $rows as $r) {
		$out['total']++;
		if (isset($out['by_stage'][$r['stage']]))   $out['by_stage'][$r['stage']]++;
		if (isset($out['by_bucket'][$r['bucket']])) $out['by_bucket'][$r['bucket']]++;
		/* Still around: seen inside the last week. */
		$live = ($r['days'] !== null && $r['days'] <= 7);
		if ($live) {
			$out['active']++;
			if ($r['stage'] !== 'raided') $out['stuck']++;
		}
	}
	$out['stuck_pct'] = $out['active'] ? round(100 * $out['stuck'] / $out['active'], 1) : 0.0;
	return $out;
}
