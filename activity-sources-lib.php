<?php
/*
 * activity-sources-lib.php -- what the Activity LEADERBOARD counts.
 *
 * NOT TO BE CONFUSED WITH activity-lib.php, which is the activity FEED --
 * logging, channels, the daily digest. This file is only the leaderboard's
 * definition of a play. They were nearly the same file: the first version
 * of this was written straight over activity-lib.php with `cat >`, which
 * destroyed 799 lines of the feed and was caught by its harness rather
 * than by me.
 *
 * WHY IT EXISTS. checkActivityLeaderboard() in db.php owns the definition
 * of a play -- which tables count, what each is worth -- and it ECHOES a
 * leaderboard rather than returning anything, so nothing else can ask it
 * a question. By the time the admin Activity page was wanted, the same
 * map had already been copied into ajax/analytics-trends.php and
 * ajax/analytics-content.php, and skullpaper/MAINTENANCE.md records the
 * rule that keeps them honest: change one, change all three.
 *
 * A fourth copy was the obvious way to build this page and the wrong one.
 * The queries and weights now live here, the leaderboard reads them from
 * here, and the admin page reads them from here.
 *
 * THE DATE FILTER IS A PARAMETER, NOT THREE BRANCHES. db.php had the
 * whole map spelled out once per period -- monthly, weekly, all-time --
 * which is why the column names drifted: skull_racer_runs uses
 * created_at, gauntlets uses ge.resolved_date, raids uses r.created_date,
 * and each of those had to be right in three places. One cutoff string
 * is threaded through one copy now.
 *
 * COLUMN NAMES ARE NOT GUESSABLE AND NOT UNIFORM. Each is taken from that
 * table's own CREATE, the same way the analytics endpoints take theirs.
 * Guessing wrong gives a silent zero for that source rather than an
 * error, because a failed query is skipped.
 */

/**
 * The per-source queries and their weights.
 *
 * $since is a 'Y-m-d' date or '' for all time. A source whose rows have
 * no usable date column simply sees the cutoff applied to the column it
 * does have -- there is no source here without one.
 */
require_once __DIR__ . '/daily-streak-lib.php';   /* dailyStreakAmountSql() */

function activity_sources($since = '') {
	/*
	 * THE CUTOFF IS A DATE OR IT IS NOTHING.
	 *
	 * These strings are concatenated straight into SQL, and db.php used to
	 * wrap its week start in real_escape_string() -- which this function
	 * has no connection to call. Every caller passes a date built by PHP
	 * today, so nothing is reachable; a shape check costs nothing and
	 * means the next caller cannot make it reachable either. Anything
	 * that is not YYYY-MM-DD, optionally with a time, is treated as no
	 * cutoff rather than being quoted and hoped for.
	 *
	 * THE TIME HALF IS LOAD-BEARING. gauntletGetWeekStart() returns a full
	 * 'Y-m-d H:i:s' because the platform's week turns at 4pm Thursday, not
	 * midnight. A date-only pattern here looked tidy and silently rejected
	 * it -- which would have quietly turned the public WEEKLY leaderboard
	 * into an all-time one, with no error anywhere.
	 */
	if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', (string)$since)) $since = '';
	$d = $since !== '' ? "'" . $since . "'" : '';
	/* Each entry names the column the cutoff applies to, because they are
	   all different and all easy to get wrong. */
	$f = function ($col) use ($d) { return $d === '' ? '' : "AND $col >= $d"; };

	$w_t  = $f('date_created');       // transactions -- see 'daily' below
	$w_m  = $f('created_date');       // missions
	$w_ge = $f('ge.resolved_date');   // gauntlets_encounters
	$w_r  = $f('r.created_date');     // raids
	$w_e  = $f('date_created');       // encounters
	$w_ss = $f('date_created');       // scores (skull swap)
	$w_s  = $f('date_created');       // scores (monstrocity)
	$w_cc = $f('date_created');       // cryptcrawls
	$w_cq = $f('date_created');       // cryptconquests
	$w_sr = $f('created_at');         // skull_racer_runs -- NOT date_created
	$w_ob = $f('date_created');       // obscura_scores
	$w_gd = $f('date_created');       // guardians_scores
	$w_ab = $f('started_at');         // dhc_arena_battles -- NOT date_created
	$w_df = $f('created_at');         // dhc_fighters

	/*
	 * ONE DEFINITION OF A PLAY. Completed runs only for the two card
	 * games, resolved encounters only for Gauntlets, SUM(attempts) rather
	 * than COUNT(*) for the two match-3s, finished runs for Obscura.
	 * These are the same rules db.php applied; they are simply written
	 * once now.
	 */
	return array(
		/*
		 * A COMPLETED STREAK, NOT A CLAIM. The amounts are tier 7 of
		 * getRewardTiers(), which is why they come from
		 * dailyStreakAmountSql() and not from a literal: the ladder was
		 * raised 100x and the literal 30 would have gone on reporting
		 * yesterday's totals forever. This counts the seventh day and
		 * nothing before it. Somebody who claims six
		 * days running scores zero here, which is the intent: the daily
		 * reward is the habit and finishing the streak is the
		 * achievement.
		 *
		 * It was labelled "Daily claims" on the Activity page, which is
		 * what the query looks like at a glance and not what it does.
		 */
		'daily'       => array("SELECT user_id, COUNT(*) AS cnt FROM transactions WHERE bonus = 1 AND " . dailyStreakAmountSql() . " $w_t GROUP BY user_id", 1),
		'mission'     => array("SELECT user_id, COUNT(*) AS cnt FROM missions WHERE status IN (1,2) $w_m GROUP BY user_id", 5),
		'skullswap'   => array("SELECT user_id, SUM(attempts) AS cnt FROM scores WHERE project_id = 0 $w_ss GROUP BY user_id", 5),
		'gauntlet'    => array("SELECT g.user_id, COUNT(*) AS cnt FROM gauntlets_encounters ge INNER JOIN gauntlets g ON g.id = ge.run_id WHERE ge.outcome != 'pending' $w_ge GROUP BY g.user_id", 5),
		'crawl'       => array("SELECT user_id, COUNT(*) AS cnt FROM cryptcrawls WHERE status IN ('won','lost') $w_cc GROUP BY user_id", 5),
		'conquest'    => array("SELECT user_id, COUNT(*) AS cnt FROM cryptconquests WHERE status IN ('won','lost') $w_cq GROUP BY user_id", 5),
		'racer'       => array("SELECT user_id, COUNT(*) AS cnt FROM skull_racer_runs WHERE 1=1 $w_sr GROUP BY user_id", 5),
		/* Same 5 points a race is worth, and for the same reason: both are
		   a few minutes of arcade play that ends on its own. created_at
		   here too, not date_created -- see the note at the top. */
		'sarcophagus' => array("SELECT user_id, COUNT(*) AS cnt FROM sarcophagus_runs WHERE 1=1 $w_sr GROUP BY user_id", 5),
		'obscura'     => array("SELECT user_id, COUNT(*) AS cnt FROM obscura_scores WHERE active = 0 $w_ob GROUP BY user_id", 5),
		'guardians'   => array("SELECT user_id, COUNT(*) AS cnt FROM guardians_scores WHERE 1=1 $w_gd GROUP BY user_id", 5),
		'raid'        => array("SELECT re.user_id, COUNT(*) AS cnt FROM raids r INNER JOIN realms re ON re.id = r.offense_id WHERE r.outcome IN (1,2) $w_r GROUP BY re.user_id", 15),
		'boss'        => array("SELECT user_id, COUNT(*) AS cnt FROM encounters WHERE 1=1 $w_e GROUP BY user_id", 25),
		'monstrocity' => array("SELECT user_id, SUM(attempts) AS cnt FROM scores WHERE project_id = 36 $w_s GROUP BY user_id", 50),
		/*
		 * THE TWO DHC BOARDS WERE SIMPLY MISSING.
		 *
		 * Not a decision -- Activity predates both, and the analytics
		 * trends picked them up (ajax/analytics-trends.php has 'dhcarena'
		 * and 'dhcfighters') while this list never did. So the most
		 * visibly active thing on the platform counted for nothing here.
		 *
		 * ARENA CREDITS THE ATTACKER ONLY, matching 'raid' above, which
		 * credits the offense realm and not the defender. A defender's
		 * Crew is garrisoned and fights without them choosing to, so
		 * paying both sides would reward being attacked. FINISHED
		 * BATTLES ONLY: outcome 0 is still running.
		 *
		 * WEIGHT 5, the ordinary "played something" rate -- a battle is
		 * one sitting, like a race or a run.
		 *
		 * A FIGHTER IS WORTH MORE because assembling one is deliberate
		 * and permanent, and invalid ones are excluded: a Fighter
		 * stranded by a later rules change was still built, but counting
		 * it would let a rules change inflate everyone's history.
		 */
		'arena'       => array("SELECT attacker_id AS user_id, COUNT(*) AS cnt FROM dhc_arena_battles WHERE outcome != 0 $w_ab GROUP BY attacker_id", 5),
		'fighter'     => array("SELECT user_id, COUNT(*) AS cnt FROM dhc_fighters WHERE invalid = 0 $w_df GROUP BY user_id", 15),
	);
}

/**
 * DROP SHIP, WHICH IS IN A DIFFERENT DATABASE AND HAS NO DATES.
 *
 * It cannot be one of the $sources above for two reasons: it lives
 * behind dropShipDbConnection() rather than the platform's $conn, so no
 * single statement can reach it; and `results` carries no date column at
 * all -- a run is filed against a game ROUND, which is why analytics
 * gives the two specialty games "This Round / All Time" instead of a
 * trend.
 *
 * THE DATE IS ON transactions, NOT results. Drop Ship's logCredit()
 * writes one credit row per player per completed game, carrying
 * result_id, and transactions.date_created is real -- it is what the
 * in-game history renders. Joining back through result_id gives a dated
 * record of participation without touching results at all.
 *
 * SO THE UNIT IS A GAME, NOT A RUN, and the label says so. Runs are not
 * countable even in principle: logScore() REPLACES a player's row rather
 * than appending, so only their latest survives.
 *
 * KEYED ON discord_id, the only identifier the two databases share --
 * Drop Ship's user ids are its own. That is the same key the weekly
 * payout POST uses to find a Skulliance account.
 *
 * SILENT WHEN UNREACHABLE. dropShipDbConnection() returns null if the
 * credentials are missing or the host is down, and this returns an empty
 * map -- the Activity page then shows everything else rather than
 * failing. A missing specialty game is a worse page; an error is a dead
 * one.
 */
function activity_dropship($days = 30) {
	if (!function_exists('dropShipDbConnection')) return array();
	$ds = dropShipDbConnection();
	if (!$ds) return array();
	$days  = max(1, (int)$days);
	$since = date('Y-m-d', strtotime('-' . $days . ' day'));
	$res = @$ds->query(
		"SELECT u.discord_id, COUNT(*) AS cnt
		   FROM transactions t
		   INNER JOIN users u ON u.id = t.user_id
		  WHERE t.result_id > 0 AND t.type = 'credit'
		    AND t.date_created >= '" . $ds->real_escape_string($since) . "'
		    AND u.discord_id <> ''
		  GROUP BY u.discord_id");
	if (!$res) return array();
	$out = array();
	while ($r = $res->fetch_assoc()) {
		$out[(string)$r['discord_id']] = (int)$r['cnt'];
	}
	return $out;
}

/** Human labels for the sources, for a legend or a tooltip. */
function activity_labels() {
	return array(
		'daily' => 'Daily Streaks', 'mission' => 'Missions', 'skullswap' => 'Skull Swap',
		'gauntlet' => 'Gauntlets', 'crawl' => 'Crypt Crawl', 'conquest' => 'Crypt Conquest',
		'racer' => 'Skull Racer', 'sarcophagus' => 'Sarcophagus',
		'obscura' => 'Obscura', 'guardians' => 'Realm Guardians',
		'raid' => 'Raids', 'boss' => 'Boss Battles', 'monstrocity' => 'Monstrocity',
		'arena' => 'DHC Arena', 'fighter' => 'Fighters Built',
		'dropship' => 'Drop Ship Games',
	);
}

/**
 * Everybody's activity over the last $days, heaviest first.
 *
 * Returns array of rows: user_id, username, discord_id, avatar, total,
 * and a 'by' map of source => count. Users with no rows do not appear.
 *
 * A FAILED QUERY IS SKIPPED, not fatal -- the same bargain db.php makes.
 * A source missing its date column reports zero for a windowed view while
 * all-time looks fine, which is worth knowing when a number looks wrong.
 */
function activity_totals($conn, $days = 30) {
	$days  = max(1, (int)$days);
	$since = date('Y-m-d', strtotime('-' . $days . ' day'));
	$src   = activity_sources($since);

	/* 'dropship' is not in $src -- it comes from another database -- but it
	   has to exist in every row's breakdown or a card would show it for
	   some players and omit it for others. */
	$blank = array_fill_keys(array_keys($src), 0);
	$blank['dropship'] = 0;
	$rows  = array();
	foreach ($src as $key => $q) {
		$res = @$conn->query($q[0]);
		if (!$res) continue;
		while ($r = $res->fetch_assoc()) {
			$uid = (int)$r['user_id'];
			if ($uid <= 0) continue;
			if (!isset($rows[$uid])) $rows[$uid] = array('by' => $blank, 'total' => 0);
			$n = (int)$r['cnt'];
			$rows[$uid]['by'][$key] += $n;
			$rows[$uid]['total']    += $n * $q[1];
		}
	}
	/*
	 * DROP SHIP IS MERGED BY discord_id, AFTER the platform sources.
	 *
	 * It is the only identifier the two databases share, so the user
	 * lookup below has to happen first -- and a player who has ONLY
	 * played Drop Ship has no row yet, which is exactly the person this
	 * was added for. Their id is found by the same discord_id and a row
	 * is created for them.
	 */
	$ds_counts = function_exists('activity_dropship') ? activity_dropship($days) : array();
	if ($ds_counts) {
		$esc = array();
		foreach (array_keys($ds_counts) as $did) $esc[] = "'" . $conn->real_escape_string($did) . "'";
		$dr = @$conn->query("SELECT id, discord_id FROM users WHERE discord_id IN (" . implode(',', $esc) . ")");
		if ($dr) while ($d = $dr->fetch_assoc()) {
			$uid = (int)$d['id'];
			$n   = (int)$ds_counts[(string)$d['discord_id']];
			if ($n <= 0) continue;
			if (!isset($rows[$uid])) $rows[$uid] = array('by' => $blank, 'total' => 0);
			$rows[$uid]['by']['dropship'] += $n;
			/* Weight 5, the ordinary "played something" rate. */
			$rows[$uid]['total']          += $n * 5;
		}
	}
	if (!$rows) return array();

	$ids = implode(',', array_map('intval', array_keys($rows)));
	$ur  = @$conn->query("SELECT id, username, discord_id, avatar FROM users WHERE id IN ($ids)");
	$out = array();
	if ($ur) while ($u = $ur->fetch_assoc()) {
		$uid = (int)$u['id'];
		if (!isset($rows[$uid])) continue;
		$out[] = array(
			'user_id'    => $uid,
			'username'   => (string)$u['username'],
			'discord_id' => (string)$u['discord_id'],
			'avatar'     => (string)$u['avatar'],
			'total'      => $rows[$uid]['total'],
			'by'         => $rows[$uid]['by'],
		);
	}
	usort($out, function ($a, $b) {
		if ($b['total'] !== $a['total']) return $b['total'] - $a['total'];
		return strcasecmp($a['username'], $b['username']);
	});
	return $out;
}

/**
 * THE SAME DATA, TURNED INSIDE OUT: one row per game, not per player.
 *
 * Takes what activity_totals() returned and pivots it. NO QUERY OF ITS
 * OWN, deliberately -- a player's 'by' map already names every source
 * they touched, so the participants of a game are exactly the players
 * whose count for it is above zero. Going back to the database for a
 * per-game roster would be a SECOND definition of a play, which is the
 * one mistake this whole file exists to stop (see the header).
 *
 * ORDERED BY HOW MANY PEOPLE PLAYED IT, not by how much was played.
 * That is the question the games view asks: which games the platform
 * actually turns up for. Ordering by actions instead would let one
 * player with four hundred races put the racer above a game fifty
 * people played once, and the row of avatars -- which IS the bar -- would
 * then disagree with the order it was sorted into.
 *
 * Within a game the players are heaviest first, so the front of the row
 * is who plays it most.
 *
 * A GAME NOBODY TOUCHED DOES NOT APPEAR. 'by' is filled from a blank map
 * of every source, so every source is present on every player's row at
 * zero; without the > 0 test the view would list every game on the
 * platform with an empty line beside it.
 *
 * Returns an array of array(key, players, actions), where each player is
 * their activity_totals() row minus 'by', plus 'cnt' -- their count for
 * THAT game, not their platform total.
 */
function activity_games($rows) {
	$games = array();
	foreach ($rows as $r) {
		if (empty($r['by']) || !is_array($r['by'])) continue;
		foreach ($r['by'] as $key => $n) {
			$n = (int)$n;
			if ($n <= 0) continue;
			if (!isset($games[$key])) {
				$games[$key] = array('key' => $key, 'players' => array(), 'actions' => 0);
			}
			$p = $r;
			unset($p['by']);
			$p['cnt'] = $n;
			$games[$key]['players'][] = $p;
			$games[$key]['actions']  += $n;
		}
	}
	foreach ($games as $k => $g) {
		usort($games[$k]['players'], function ($a, $b) {
			if ($b['cnt'] !== $a['cnt']) return $b['cnt'] - $a['cnt'];
			return strcasecmp((string)$a['username'], (string)$b['username']);
		});
	}
	$out = array_values($games);
	/* Players, then actions, then the key -- the last one only so that two
	   equally played games do not swap places between page loads. */
	usort($out, function ($a, $b) {
		$pa = count($a['players']);
		$pb = count($b['players']);
		if ($pb !== $pa) return $pb - $pa;
		if ($b['actions'] !== $a['actions']) return $b['actions'] - $a['actions'];
		return strcmp((string)$a['key'], (string)$b['key']);
	});
	return $out;
}
