<?php
/*
 * dhcarena-tournament-db.php -- the tournament's state.
 *
 * Everything that reasons lives in dhcarena-tournament-lib.php (pure)
 * and dhcarena-schedule-lib.php (pure). This file only reads and
 * writes, so the thinking stays testable without a database.
 *
 * FOUR TABLES. The schema is printed by dhcat_schema_sql() and the
 * admin page refuses to act until they exist -- mysqli returns false
 * for a missing table WITHOUT throwing, so a half-created schema would
 * otherwise report success while discarding every write. Monstrocity's
 * theme links already cost a day to that exact failure.
 */
require_once __DIR__ . '/dhcarena-tournament-lib.php';
require_once __DIR__ . '/dhcarena-schedule-lib.php';
/* dhcat_pool() tests DHCA_CREW_SIZE. Every caller today happens to have
   loaded the Arena lib first; a cron would not, and it would fatal on a
   constant rather than on anything to do with tournaments. */
require_once __DIR__ . '/dhcarena-lib.php';

if (!defined('DHCAT_MIN_PLAYERS')) define('DHCAT_MIN_PLAYERS', 4);
if (!defined('DHCAT_TARGET'))      define('DHCAT_TARGET',      8);
if (!defined('DHCAT_ROUND_HOURS')) define('DHCAT_ROUND_HOURS', 72);
if (!defined('DHCAT_CONFIRM_H'))   define('DHCAT_CONFIRM_H',   24);
/* How far back the activity histogram looks. */
if (!defined('DHCAT_HIST_DAYS'))   define('DHCAT_HIST_DAYS',   60);

/*
 * WHY QUERIES ARE RECORDED.
 *
 * Every query in this file is @-suppressed, because mysqli warnings on
 * a page the owner reads on a phone are worse than useless. But a
 * suppressed failure is indistinguishable from success that did
 * nothing -- which is exactly how "nothing happens when I hit Open
 * enrolment" looked. So failures are kept, and the admin page prints
 * them.
 */
function &dhcat_errbuf() { static $e = array(); return $e; }
function dhcat_q($conn, $sql) {
	$r = @$conn->query($sql);
	if ($r === false) {
		$e =& dhcat_errbuf();
		$e[] = trim(preg_replace('/\s+/', ' ', substr($sql, 0, 120))) . ' -- ' . $conn->error;
	}
	return $r;
}
/** Everything that failed this request, for the admin page to show. */
function dhcat_errors() { $e =& dhcat_errbuf(); return $e; }

function dhcat_tables() {
	return array('dhc_tournament_enrol', 'dhc_tournaments',
	             'dhc_tournament_players', 'dhc_tournament_matches',
	             'dhc_tournament_flags');
}
function dhcat_schema_missing($conn) {
	$miss = array();
	foreach (dhcat_tables() as $t) {
		$r = @$conn->query("SHOW TABLES LIKE '$t'");
		if (!$r || !$r->num_rows) $miss[] = $t;
	}
	return $miss;
}
function dhcat_schema_sql() {
	return
"CREATE TABLE IF NOT EXISTS dhc_tournament_enrol (
  user_id    INT      NOT NULL PRIMARY KEY,
  joined_at  DATETIME NOT NULL,
  paused     TINYINT  NOT NULL DEFAULT 0,
  paused_at  DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dhc_tournaments (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  status     TINYINT  NOT NULL DEFAULT 0,   -- 0 forming, 1 running, 2 done
  size       INT      NOT NULL DEFAULT 0,
  round      INT      NOT NULL DEFAULT 0,
  winner_id  INT      NULL,
  created_at DATETIME NOT NULL,
  started_at DATETIME NULL,
  ended_at   DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dhc_tournament_players (
  tournament_id INT NOT NULL,
  user_id       INT NOT NULL,
  seed          INT NOT NULL DEFAULT 0,
  slot          INT NOT NULL DEFAULT -1,
  confirmed_at  DATETIME NULL,
  out_round     INT NULL,
  PRIMARY KEY (tournament_id, user_id),
  INDEX idx_slot (tournament_id, slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dhc_tournament_matches (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  tournament_id INT NOT NULL,
  round         INT NOT NULL,
  slot          INT NOT NULL,
  a_id          INT NULL,
  b_id          INT NULL,
  winner_id     INT NULL,
  live_id       INT NULL,
  slot_hour     TINYINT NULL,
  a_ack         TINYINT NOT NULL DEFAULT 0,
  b_ack         TINYINT NOT NULL DEFAULT 0,
  a_ready       INT NOT NULL DEFAULT 0,
  b_ready       INT NOT NULL DEFAULT 0,
  a_crew        TEXT NULL,
  b_crew        TEXT NULL,
  deadline      DATETIME NULL,
  status        TINYINT NOT NULL DEFAULT 0,  -- 0 pending, 1 played, 2 forfeit, 3 bye
  pings         VARCHAR(64) NOT NULL DEFAULT '',
  a_seen        DATETIME NULL,
  b_seen        DATETIME NULL,
  UNIQUE KEY uniq_slot (tournament_id, round, slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dhc_tournament_flags (
  k VARCHAR(32)  NOT NULL PRIMARY KEY,
  v VARCHAR(64)  NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
}

/*
 * AND "THE TABLE EXISTS" IS NOT THE SAME AS "THE TABLE IS RIGHT".
 *
 * CREATE TABLE IF NOT EXISTS silently does nothing when a table of
 * that name is already there, whatever its columns are -- so a
 * leftover table from an earlier shape passes the existence check and
 * then every read of it comes back missing keys. That is exactly what
 * happened on the first live run: the admin page reported a
 * tournament and then warned "Undefined array key id".
 *
 * So the check is on COLUMNS, not names, and it says what is actually
 * there rather than leaving it to be guessed from PHP warnings.
 */
function dhcat_expected_columns() {
	return array(
		'dhc_tournament_enrol'   => array('user_id','joined_at','paused'),
		'dhc_tournaments'        => array('id','status','size','round','winner_id','created_at'),
		'dhc_tournament_players' => array('tournament_id','user_id','seed','slot','confirmed_at'),
		'dhc_tournament_matches' => array('id','tournament_id','round','slot','a_id','b_id',
		                                  'winner_id','slot_hour','a_ready','b_ready','pings',
		                                  'a_seen','b_seen','deadline','status'),
		'dhc_tournament_flags'   => array('k','v'),
	);
}

/** Returns table => array('have' => [...], 'missing' => [...]) for the broken ones. */
function dhcat_columns_wrong($conn) {
	$bad = array();
	foreach (dhcat_expected_columns() as $t => $want) {
		$r = @$conn->query("SHOW COLUMNS FROM `$t`");
		if (!$r) continue;                       /* absent: the name check reports it */
		$have = array();
		while ($c = $r->fetch_assoc()) $have[] = $c['Field'];
		$miss = array_values(array_diff($want, $have));
		if ($miss) $bad[$t] = array('have' => $have, 'missing' => $miss);
	}
	return $bad;
}

/*
 * THE ALTER IS NOT IN THAT SCRIPT, DELIBERATELY.
 *
 * Every CREATE above is IF NOT EXISTS, so the script can be run twice
 * safely -- and MySQL has no ADD COLUMN IF NOT EXISTS, so including
 * the ALTER made re-running it fail with #1060 on a column that was
 * already there. It is handed out separately, and only while
 * dhcat_live_missing() says it is actually needed.
 */
function dhcat_live_sql() {
	return "ALTER TABLE dhc_arena_live ADD COLUMN guest_crew TEXT NULL;";
}

/** The live table needs one extra column for the bracket's Crew strip. */
function dhcat_live_missing($conn) {
	$r = @$conn->query("SHOW COLUMNS FROM dhc_arena_live LIKE 'guest_crew'");
	return !($r && $r->num_rows);
}

/* --------------------------------------------------------- the switch */

/*
 * ONE SWITCH THAT TURNS THE WHOLE THING OFF.
 *
 * This is going in front of the community before any of the database
 * paths have ever run, so the thing that matters most is being able
 * to stop it from a phone without a deploy. Everything that writes,
 * pings or hands off asks this first; with it on, the player page
 * says so plainly and the Arena is untouched.
 *
 * It fails SAFE in the unusual direction: if the flags table cannot
 * be read, the tournament stays ON, because a tournament that quietly
 * disables itself mid-round because of a transient query failure is
 * worse than one that keeps running.
 */
function dhcat_off($conn) {
	$r = @$conn->query("SELECT v FROM dhc_tournament_flags WHERE k='off' LIMIT 1");
	if (!$r || !$r->num_rows) return false;
	return (string)$r->fetch_assoc()['v'] === '1';
}
function dhcat_set_off($conn, $off) {
	$v = $off ? '1' : '0';
	@$conn->query("INSERT INTO dhc_tournament_flags (k, v) VALUES ('off', '$v')
	               ON DUPLICATE KEY UPDATE v = '$v'");
}

/* ---------------------------------------------------------- the pool */

/** Standing enrolment: you opt in once and stay in until you pause. */
function dhcat_enrol($conn, $user_id, $on = true) {
	$uid = (int)$user_id;
	if ($on) {
		@$conn->query("INSERT INTO dhc_tournament_enrol (user_id, joined_at, paused)
		               VALUES ($uid, NOW(), 0)
		               ON DUPLICATE KEY UPDATE paused = 0, paused_at = NULL");
	} else {
		@$conn->query("UPDATE dhc_tournament_enrol SET paused = 1, paused_at = NOW()
		                WHERE user_id = $uid");
	}
	return true;
}
function dhcat_enrolled($conn, $user_id) {
	$uid = (int)$user_id;
	$r = @$conn->query("SELECT paused FROM dhc_tournament_enrol WHERE user_id=$uid LIMIT 1");
	if (!$r || !$r->num_rows) return 'out';
	return ((int)$r->fetch_assoc()['paused'] === 1) ? 'paused' : 'in';
}

/**
 * The pool that could be bracketed: enrolled, not paused, owns a Crew,
 * and seen recently. Recency is the same test the rest of the platform
 * uses for "active" (db.php, last_login within a month) -- it is what
 * stops a bracket seeding someone who drifted away in March.
 */
function dhcat_pool($conn) {
	$out = array();
	$r = @$conn->query(
		"SELECT u.id, u.username, u.discord_id, u.avatar, COUNT(f.id) AS fighters
		   FROM dhc_tournament_enrol e
		   INNER JOIN users u       ON u.id = e.user_id
		   INNER JOIN dhc_fighters f ON f.user_id = u.id
		  WHERE e.paused = 0 AND u.last_login >= NOW() - INTERVAL 30 DAY
		  GROUP BY u.id
		 HAVING fighters >= " . DHCA_CREW_SIZE . "
		  ORDER BY u.username ASC");
	if ($r) while ($row = $r->fetch_assoc()) $out[(int)$row['id']] = $row;
	return $out;
}

/* ------------------------------------------------- when people play */

/**
 * A 24-bin activity histogram per user, in America/Chicago.
 *
 * From `transactions`, not from Arena play: every game on the platform
 * writes there, so an active player leaves hundreds of timestamps a
 * month where their Arena history might be a handful. Each row means
 * "this person was awake and on the site at this hour", which is the
 * only signal the pairing needs.
 */
/**
 * WHY THE POOL IS THE SIZE IT IS.
 *
 * dhcat_pool() is one query with three conditions and an @ in front
 * of it, so every way of arriving at zero looks identical: nobody has
 * opted in, everybody who did is paused, they have not signed in for
 * a month, they do not own a Crew -- or the query itself failed. The
 * owner reading "0 eligible" cannot act on any of that.
 *
 * So the same conditions are counted one at a time, plus the number
 * of people who would qualify IF they opted in, which is the figure
 * that says whether to expect anybody at all.
 */
function dhcat_pool_funnel($conn) {
	$one = function ($sql) use ($conn) {
		$r = dhcat_q($conn, $sql);
		return ($r && $r->num_rows) ? (int)array_values($r->fetch_assoc())[0] : 0;
	};
	$cs  = DHCA_CREW_SIZE;
	$crew = "(SELECT user_id FROM dhc_fighters GROUP BY user_id HAVING COUNT(*) >= $cs)";
	return array(
		'enrolled'   => $one("SELECT COUNT(*) AS n FROM dhc_tournament_enrol"),
		'unpaused'   => $one("SELECT COUNT(*) AS n FROM dhc_tournament_enrol WHERE paused = 0"),
		'recent'     => $one("SELECT COUNT(*) AS n FROM dhc_tournament_enrol e
		                      INNER JOIN users u ON u.id = e.user_id
		                      WHERE e.paused = 0 AND u.last_login >= NOW() - INTERVAL 30 DAY"),
		'eligible'   => count(dhcat_pool($conn)),
		/* Everyone who could join today but has not been asked. */
		'addressable'=> $one("SELECT COUNT(*) AS n FROM users u
		                      WHERE u.last_login >= NOW() - INTERVAL 30 DAY
		                        AND u.id IN $crew
		                        AND u.id NOT IN (SELECT user_id FROM dhc_tournament_enrol)"),
	);
}

function dhcat_histograms($conn, $user_ids, $days = DHCAT_HIST_DAYS) {
	$out = array();
	$ids = array_map('intval', array_values($user_ids));
	if (!$ids) return $out;
	foreach ($ids as $id) $out[$id] = array_fill(0, 24, 0);
	$in = implode(',', $ids); $d = (int)$days;
	$r = @$conn->query(
		"SELECT user_id, HOUR(date_created) AS h, COUNT(*) AS n
		   FROM transactions
		  WHERE user_id IN ($in) AND date_created >= NOW() - INTERVAL $d DAY
		  GROUP BY user_id, HOUR(date_created)");
	if ($r) while ($row = $r->fetch_assoc()) {
		$u = (int)$row['user_id'];
		if (isset($out[$u])) $out[$u][(int)$row['h']] = (int)$row['n'];
	}
	return $out;
}

/**
 * Strength for seeding: live-match record first, then Crew quality.
 *
 * dhc_arena_live stores a winner even though the mode awards nothing,
 * so there is a real head-to-head history to seed from without giving
 * live matches any stake they were deliberately built without.
 */
function dhcat_strength($conn, $user_ids) {
	$out = array();
	foreach ($user_ids as $id) $out[(int)$id] = array('w' => 0, 'l' => 0, 'best' => 0);
	$ids = implode(',', array_map('intval', array_values($user_ids)));
	if ($ids === '') return $out;
	$r = @$conn->query(
		"SELECT host_id, guest_id, winner FROM dhc_arena_live
		  WHERE winner IS NOT NULL AND (host_id IN ($ids) OR guest_id IN ($ids))");
	if ($r) while ($m = $r->fetch_assoc()) {
		/*
		 * `winner` IS THE SEAT, 1 for host and 2 for guest -- not a
		 * user id. Comparing it to one is silent nonsense: it is only
		 * ever true for the user whose id happens to be 1 or 2, so
		 * every seed read as a total loss. Caught while wiring the
		 * hand-off, which has the same trap.
		 */
		$seat = (int)$m['winner'];
		$wid  = ($seat === 1) ? (int)$m['host_id']
		      : (($seat === 2) ? (int)$m['guest_id'] : 0);
		if (!$wid) continue;
		foreach (array('host_id', 'guest_id') as $k) {
			$u = (int)$m[$k];
			if (!isset($out[$u])) continue;
			if ($u === $wid) $out[$u]['w']++; else $out[$u]['l']++;
		}
	}
	$r = @$conn->query("SELECT user_id, MAX(rarity_score) AS best FROM dhc_fighters
	                     WHERE user_id IN ($ids) GROUP BY user_id");
	if ($r) while ($f = $r->fetch_assoc()) {
		$u = (int)$f['user_id'];
		if (isset($out[$u])) $out[$u]['best'] = (float)$f['best'];
	}
	return $out;
}

/** Strongest first: win rate, then wins, then Crew. */
function dhcat_rank($strength) {
	$ids = array_keys($strength);
	usort($ids, function ($x, $y) use ($strength) {
		$sx = $strength[$x]; $sy = $strength[$y];
		$rx = ($sx['w'] + $sx['l']) ? $sx['w'] / ($sx['w'] + $sx['l']) : 0;
		$ry = ($sy['w'] + $sy['l']) ? $sy['w'] / ($sy['w'] + $sy['l']) : 0;
		if ($rx !== $ry) return $ry <=> $rx;
		if ($sx['w'] !== $sy['w']) return $sy['w'] <=> $sx['w'];
		return $sy['best'] <=> $sx['best'];
	});
	return $ids;
}

/* ------------------------------------------------------- lifecycle */

function dhcat_current($conn) {
	$r = dhcat_q($conn, "SELECT * FROM dhc_tournaments WHERE status IN (0,1)
	                      ORDER BY id DESC LIMIT 1");
	return ($r && $r->num_rows) ? $r->fetch_assoc() : null;
}
function dhcat_get($conn, $id) {
	$r = @$conn->query("SELECT * FROM dhc_tournaments WHERE id=" . (int)$id . " LIMIT 1");
	return ($r && $r->num_rows) ? $r->fetch_assoc() : null;
}

/** Open enrolment. One forming tournament at a time. */
/**
 * Open enrolment, and say why if it did not.
 *
 * $why comes back with the reason for a 0 so the caller never has to
 * guess between "one is already open" and "the write failed" -- the
 * two were reported identically, and the owner read the second as the
 * button doing nothing at all.
 */
function dhcat_open($conn, &$why = '') {
	$why = '';
	if (dhcat_current($conn)) { $why = 'one is already open'; return 0; }
	if (!dhcat_q($conn, "INSERT INTO dhc_tournaments (status, created_at) VALUES (0, NOW())")) {
		$why = 'the insert failed: ' . $conn->error;
		return 0;
	}
	$id = (int)$conn->insert_id;
	if (!$id) { $why = 'the insert reported no new id -- is dhc_tournaments.id AUTO_INCREMENT?'; return 0; }
	/* A row that the reader cannot find afterwards looks exactly like
	   no row at all, so prove it is visible before claiming success. */
	if (!dhcat_current($conn))
		$why = "wrote #$id, but it cannot be read back -- check dhc_tournaments.status";
	return $id;
}

/** Everyone in the pool is invited to confirm; confirming is the roster. */
/**
 * Does this player owe the forming tournament a confirmation?
 *
 * In the pool, a tournament forming, and not yet confirmed for it.
 *
 * ONE DEFINITION, because two pages ask it: the tournament page, to
 * put the prompt above everything else, and the Arena page, which is
 * where the player actually is. A fourth player joined the pool,
 * was told "You are in the pool" and then "You are in", and never
 * confirmed -- they believed they had entered the tournament. Both
 * surfaces have to agree about what is still owed.
 */
function dhcat_needs_confirm($conn, $user_id) {
	$uid = (int)$user_id;
	if ($uid <= 0 || dhcat_off($conn)) return false;
	if (dhcat_enrolled($conn, $uid) !== 'in') return false;
	$t = dhcat_current($conn);
	if (!$t || (int)($t['status'] ?? -1) !== 0) return false;
	return !in_array($uid, dhcat_confirmed($conn, (int)($t['id'] ?? 0)), true);
}

function dhcat_invite($conn, $tid) {
	$tid = (int)$tid;
	foreach (dhcat_pool($conn) as $uid => $p)
		@$conn->query("INSERT IGNORE INTO dhc_tournament_players (tournament_id, user_id)
		               VALUES ($tid, " . (int)$uid . ")");
}
/**
 * Confirm for a forming tournament, creating the seat if it is missing.
 *
 * WHY THIS IS AN UPSERT AND NOT AN UPDATE. dhcat_invite() is the only
 * other writer of dhc_tournament_players, and it runs ONCE, over the
 * pool as it stood when enrolment opened. Anybody who joins the pool
 * after that moment has no row here -- so the UPDATE matched nothing,
 * confirmed_at was never set, and the "I'm in" button came back
 * unchanged however many times it was pressed, with no error anywhere.
 *
 * That is not an edge case: the first tournament was opened before a
 * single person had joined the pool, which is the normal order of
 * events for the first one of anything.
 *
 * Returns whether the player is confirmed afterwards, so a caller can
 * say something true rather than assuming.
 */
function dhcat_confirm($conn, $tid, $user_id, &$why = '') {
	$tid = (int)$tid; $uid = (int)$user_id; $why = '';
	$t = dhcat_get($conn, $tid);
	if (!$t || (int)($t['status'] ?? -1) !== 0) {
		$why = 'that tournament is not forming any more';
		return false;
	}
	/* The pool is the gate: confirming must not seat somebody who has
	   not opted in, paused, or no longer has a Crew. */
	$pool = dhcat_pool($conn);
	if (!isset($pool[$uid])) {
		$why = 'you are not in the pool, so there is nothing to confirm for';
		return false;
	}
	dhcat_q($conn, "INSERT IGNORE INTO dhc_tournament_players (tournament_id, user_id)
	                VALUES ($tid, $uid)");
	dhcat_q($conn, "UPDATE dhc_tournament_players SET confirmed_at = NOW()
	                 WHERE tournament_id=$tid AND user_id=$uid");
	if (in_array($uid, dhcat_confirmed($conn, $tid), true)) return true;
	$why = 'the seat could not be written';
	return false;
}
function dhcat_confirmed($conn, $tid) {
	$out = array();
	$r = @$conn->query("SELECT user_id FROM dhc_tournament_players
	                     WHERE tournament_id=" . (int)$tid . " AND confirmed_at IS NOT NULL");
	if ($r) while ($row = $r->fetch_assoc()) $out[] = (int)$row['user_id'];
	return $out;
}

/**
 * Draw the bracket from whoever confirmed.
 *
 * The overlap function handed to dhcat_build() is the whole point: it
 * is what stops a bracket pairing someone who plays at breakfast with
 * someone who plays at midnight. Seeding gives way to it, within the
 * halves.
 */
function dhcat_start($conn, $tid) {
	$tid = (int)$tid;
	$t = dhcat_get($conn, $tid);
	if (!$t || (int)$t['status'] !== 0) return 'not forming';
	$ids = dhcat_confirmed($conn, $tid);
	if (count($ids) < DHCAT_MIN_PLAYERS) return 'not enough confirmed';

	$hist = dhcat_histograms($conn, $ids);
	$rank = dhcat_rank(dhcat_strength($conn, $ids));
	$rank = array_values(array_filter($rank, function ($u) use ($ids) { return in_array($u, $ids, true); }));

	$slots = dhcat_build($rank, function ($a, $b) use ($hist) {
		return dhcas_overlap(
			isset($hist[$a]) ? $hist[$a] : array(),
			isset($hist[$b]) ? $hist[$b] : array());
	});
	if (!$slots) return 'bracket too small';
	$size = count($slots);

	foreach ($slots as $i => $uid) {
		if ($uid === null) continue;
		$seed = array_search($uid, $rank, true) + 1;
		@$conn->query("UPDATE dhc_tournament_players SET slot=" . (int)$i . ", seed=" . (int)$seed .
		              " WHERE tournament_id=$tid AND user_id=" . (int)$uid);
	}
	/* Anyone who never confirmed is dropped rather than seeded. */
	@$conn->query("DELETE FROM dhc_tournament_players
	                WHERE tournament_id=$tid AND confirmed_at IS NULL");

	@$conn->query("UPDATE dhc_tournaments SET status=1, size=$size, round=0, started_at=NOW()
	                WHERE id=$tid");
	dhcat_make_round($conn, $tid, 0, $slots, $hist);
	return '';
}

/** Write one round's matches, suggesting an hour where it is earned. */
function dhcat_make_round($conn, $tid, $round, $slots, $hist = null) {
	$tid = (int)$tid; $round = (int)$round;
	if ($hist === null) {
		$ids = array_values(array_filter($slots, function ($x) { return $x !== null; }));
		$hist = $ids ? dhcat_histograms($conn, $ids) : array();
	}
	foreach (dhcat_round_pairs(count($slots)) as $i => $p) {
		$a = $slots[$p[0]]; $b = $slots[$p[1]];
		if ($a === null && $b === null) continue;
		$hour = 'NULL'; $status = 0; $winner = 'NULL';
		if ($a === null || $b === null) {         /* a bye advances at once */
			$status = 3; $winner = (int)($a === null ? $b : $a);
		} else {
			$ha = isset($hist[$a]) ? $hist[$a] : array();
			$hb = isset($hist[$b]) ? $hist[$b] : array();
			if (dhcas_can_name($ha, $hb)) {
				$pk = dhcas_peak($ha, $hb);
				$hour = (int)$pk['hour'];
			}
		}
		@$conn->query(
			"INSERT IGNORE INTO dhc_tournament_matches
			   (tournament_id, round, slot, a_id, b_id, slot_hour, deadline, status, winner_id)
			 VALUES ($tid, $round, " . (int)$i . ", " .
			   ($a === null ? 'NULL' : (int)$a) . ", " .
			   ($b === null ? 'NULL' : (int)$b) . ", $hour, " .
			   "DATE_ADD(NOW(), INTERVAL " . DHCAT_ROUND_HOURS . " HOUR), $status, $winner)");
	}
}

function dhcat_matches($conn, $tid, $round = null) {
	$tid = (int)$tid;
	$w = ($round === null) ? '' : ' AND round=' . (int)$round;
	$out = array();
	$r = @$conn->query("SELECT * FROM dhc_tournament_matches
	                     WHERE tournament_id=$tid$w ORDER BY round ASC, slot ASC");
	if ($r) while ($m = $r->fetch_assoc()) $out[] = $m;
	return $out;
}

/** The slots of a round, in bracket order, as player ids or null. */
function dhcat_round_slots($conn, $tid, $round, $size) {
	$slots = array_fill(0, $size >> $round, null);
	foreach (dhcat_matches($conn, $tid, $round) as $m) {
		$slots[(int)$m['slot'] * 2]     = $m['a_id'] === null ? null : (int)$m['a_id'];
		$slots[(int)$m['slot'] * 2 + 1] = $m['b_id'] === null ? null : (int)$m['b_id'];
	}
	return $slots;
}

/**
 * Close a round if every match in it has a winner, and draw the next.
 * Returns '' when it advanced, or why it did not.
 */
function dhcat_advance_round($conn, $tid) {
	$tid = (int)$tid;
	$t = dhcat_get($conn, $tid);
	if (!$t || (int)$t['status'] !== 1) return 'not running';
	$round = (int)$t['round']; $size = (int)$t['size'];
	$ms = dhcat_matches($conn, $tid, $round);
	if (!$ms) return 'no matches';
	$winners = array();
	foreach ($ms as $m) {
		if ($m['winner_id'] === null) return 'round still open';
		$winners[(int)$m['slot']] = (int)$m['winner_id'];
	}
	$next = array();
	foreach ($ms as $m) $next[(int)$m['slot']] = (int)$m['winner_id'];
	ksort($next);
	$next = array_values($next);

	/*
	 * THE ROUND NUMBER IS THE LOCK, now that this runs unattended.
	 *
	 * Pressed by one admin this was safe by being one caller. Ticked from a
	 * page load it is not: two players refreshing at the same moment both
	 * read "round still open" as false, both bumped the round, and both
	 * called dhcat_make_round() -- building round N+1 twice. The UPDATE is
	 * now conditional on the round we read, and only whoever actually moved
	 * it goes on to draw. Same idiom as dhcal_finish()'s affected_rows guard
	 * around the announce.
	 */
	if (count($next) === 1) {
		@$conn->query("UPDATE dhc_tournaments SET status=2, winner_id=" . (int)$next[0] .
		              ", ended_at=NOW() WHERE id=$tid AND status=1");
		return $conn->affected_rows ? '' : 'already ended';
	}
	@$conn->query("UPDATE dhc_tournaments SET round=" . ($round + 1) .
	              " WHERE id=$tid AND round=$round");
	if (!$conn->affected_rows) return 'already advanced';
	dhcat_make_round($conn, $tid, $round + 1, $next);
	return '';
}

/**
 * Move the tournament along without anybody pressing anything.
 *
 * WHAT THIS DOES AND DELIBERATELY DOES NOT. It sweeps deadlines and
 * advances completed rounds -- the clockwork. It does NOT open enrolment,
 * invite the pool or draw a bracket: those are judgement calls about
 * whether there are enough people yet, and holding out for more than four
 * is a decision the owner makes, not a timer.
 *
 * WHY LAZY AND NOT CRON. There is no scheduler here, and a tournament that
 * only moves when an admin visits is a tournament that stalls on one absent
 * player while the other three wait -- which is the complaint, and a worse
 * one than anything this risks. Players load these pages constantly; that
 * is the clock.
 *
 * THROTTLED, because this writes. dhcarena.php runs it for every signed-in
 * player with a Crew, and three queries per page view to discover there is
 * nothing to do is three too many. One tick per DHCAT_TICK_S across the
 * whole site is ample when a round lasts 72 hours.
 *
 * SAFE TO CALL ANYWHERE. Returns silently when tournaments are off, when
 * none is running, or when the tables do not exist. Callers wrap it in
 * catch (\Throwable) for the same reason dhcal_finish() wraps the hand-off:
 * a bug in here must never take down the page it was called from.
 */
if (!defined('DHCAT_TICK_S')) define('DHCAT_TICK_S', 30);

function dhcat_tick($conn) {
	if (dhcat_off($conn)) return 0;

	/* The throttle is itself the lock. A conditional UPDATE means exactly
	   one of several simultaneous page loads gets to do the work, so the
	   sweep does not run in parallel with itself. */
	$now  = time();
	$cut  = $now - DHCAT_TICK_S;
	@$conn->query("INSERT INTO dhc_tournament_flags (k, v) VALUES ('tick_at', '0')
	                ON DUPLICATE KEY UPDATE k = k");
	@$conn->query("UPDATE dhc_tournament_flags SET v = '$now'
	                WHERE k = 'tick_at' AND CAST(v AS UNSIGNED) <= $cut");
	if (!$conn->affected_rows) return 0;

	$t = dhcat_current($conn);
	if (!$t || (int)$t['status'] !== 1) return 0;
	$tid = (int)$t['id'];

	$did = dhcat_sweep_deadlines($conn, $tid);

	/* A sweep can complete a round, and a round of byes can complete the
	   next one immediately, so advance until it stops moving. Capped
	   because a bug that always reports progress should slow a page down,
	   not hang it. */
	for ($i = 0; $i < 8; $i++) {
		if (dhcat_advance_round($conn, $tid) !== '') break;
		$did++;
	}
	return $did;
}

/**
 * Deadlines. A match past its deadline is decided on the ready clocks,
 * NEVER on a missed suggested hour -- see dhcat_forfeit().
 */
function dhcat_sweep_deadlines($conn, $tid) {
	$tid = (int)$tid;
	$n = 0;
	foreach (dhcat_matches($conn, $tid) as $m) {
		if ($m['winner_id'] !== null || (int)$m['status'] !== 0) continue;
		if (!$m['deadline'] || strtotime($m['deadline']) > time()) continue;
		$seedA = dhcat_seed_of($conn, $tid, (int)$m['a_id']);
		$seedB = dhcat_seed_of($conn, $tid, (int)$m['b_id']);
		$f = dhcat_forfeit((int)$m['a_ready'], (int)$m['b_ready'], $seedA, $seedB);
		$win = ($f['winner'] === 'a') ? (int)$m['a_id']
		     : (($f['winner'] === 'b') ? (int)$m['b_id'] : null);
		/* Neither tried: the better seed goes through rather than the
		   bracket stalling forever on two absent players. */
		if ($win === null) $win = ($seedA <= $seedB) ? (int)$m['a_id'] : (int)$m['b_id'];
		/* AND winner_id IS NULL, for the same reason as above: between the
		   read and this write the pair may have actually played, and a
		   forfeit must never overwrite a real result. */
		@$conn->query("UPDATE dhc_tournament_matches SET winner_id=$win, status=2
		                WHERE id=" . (int)$m['id'] . " AND winner_id IS NULL");
		if ($conn->affected_rows) $n++;
	}
	return $n;
}

function dhcat_seed_of($conn, $tid, $user_id) {
	$r = @$conn->query("SELECT seed FROM dhc_tournament_players
	                     WHERE tournament_id=" . (int)$tid . " AND user_id=" . (int)$user_id . " LIMIT 1");
	return ($r && $r->num_rows) ? (int)$r->fetch_assoc()['seed'] : 9999;
}

/** Record a played result, with the Crews so the bracket can show them. */
function dhcat_record($conn, $match_id, $winner_id, $live_id = 0, $aCrew = '', $bCrew = '') {
	$mid = (int)$match_id;
	$a = $conn->real_escape_string($aCrew); $b = $conn->real_escape_string($bCrew);
	@$conn->query("UPDATE dhc_tournament_matches
	                  SET winner_id=" . (int)$winner_id . ", status=1,
	                      live_id=" . (int)$live_id . ", a_crew='$a', b_crew='$b'
	                WHERE id=$mid AND winner_id IS NULL");
	return $conn->affected_rows > 0;
}

/* ------------------------------------------- the live match hand-off */

/**
 * The pending tournament match between these two, if there is one.
 *
 * Players meet in exactly one live match per round, so a finished
 * live battle between two entrants is unambiguous.
 */
function dhcat_match_between($conn, $u1, $u2) {
	$u1 = (int)$u1; $u2 = (int)$u2;
	$t = dhcat_current($conn);
	if (!$t || (int)$t['status'] !== 1) return null;
	$r = @$conn->query(
		"SELECT * FROM dhc_tournament_matches
		  WHERE tournament_id=" . (int)$t['id'] . " AND winner_id IS NULL
		    AND ((a_id=$u1 AND b_id=$u2) OR (a_id=$u2 AND b_id=$u1))
		  ORDER BY round ASC LIMIT 1");
	return ($r && $r->num_rows) ? $r->fetch_assoc() : null;
}

/** Fighter ids -> what the bracket needs to draw them. */
function dhcat_crew_thumbs($conn, $ids) {
	$out = array();
	if (!is_array($ids) || !$ids) return $out;
	$in = implode(',', array_map('intval', $ids));
	$r = @$conn->query("SELECT id, serial, name FROM dhc_fighters WHERE id IN ($in)");
	if (!$r) return $out;
	$by = array();
	while ($f = $r->fetch_assoc()) $by[(int)$f['id']] = $f;
	/* In the order they were fielded, which is the order they fought. */
	foreach ($ids as $id) {
		$id = (int)$id;
		if (!isset($by[$id])) continue;
		$out[] = array('img'  => 'dhc-card.php?serial=' . (int)$by[$id]['serial'],
		               'name' => (string)$by[$id]['name']);
	}
	return $out;
}

/**
 * A live battle just ended. If those two were due to meet in the
 * tournament, that IS the tournament match.
 *
 * CALLED FROM dhcal_finish(), inside the guard that only lets the
 * request which actually closed the battle act -- so two clients
 * finishing at once cannot record it twice. dhcat_record() is
 * additionally conditional on winner_id still being NULL.
 *
 * NOTE ON `winner`: dhc_arena_live stores the SEAT, 1 for host and 2
 * for guest, not a user id. Reading it as an id is silent nonsense --
 * it was wrong in the first draft of dhcat_strength().
 */
function dhcat_handoff($conn, $row, $hostWon) {
	if (!$row || dhcat_off($conn)) return false;
	$host = (int)$row['host_id']; $guest = (int)$row['guest_id'];
	$m = dhcat_match_between($conn, $host, $guest);
	if (!$m) return false;
	$winner = $hostWon ? $host : $guest;
	$hostCrew  = dhcat_crew_thumbs($conn, json_decode((string)$row['host_crew'], true));
	$guestCrew = dhcat_crew_thumbs($conn, json_decode((string)($row['guest_crew'] ?? ''), true));
	/* a_crew belongs to whoever is in the a slot, not to the host. */
	$aIsHost = ((int)$m['a_id'] === $host);
	return dhcat_record($conn, (int)$m['id'], $winner, (int)$row['id'],
		json_encode($aIsHost ? $hostCrew  : $guestCrew),
		json_encode($aIsHost ? $guestCrew : $hostCrew));
}

/* ------------------------------------------------- the ready clock */

/**
 * "I am sitting here waiting." Called on a timer by the player's own
 * page, and it is what decides a forfeit -- not whether somebody
 * "turned up", which is not observable, and never a missed suggested
 * hour.
 *
 * Each call credits at most DHCAT_READY_TICK seconds however long the
 * page has been open, so a tab left running overnight cannot
 * manufacture a win.
 */
if (!defined('DHCAT_READY_TICK')) define('DHCAT_READY_TICK', 60);

function dhcat_ready($conn, $match_id, $user_id, $seconds = DHCAT_READY_TICK) {
	if (dhcat_off($conn)) return false;
	$mid = (int)$match_id; $uid = (int)$user_id;
	$add = max(0, min((int)$seconds, DHCAT_READY_TICK));
	$r = @$conn->query("SELECT a_id, b_id, winner_id FROM dhc_tournament_matches
	                     WHERE id=$mid LIMIT 1");
	if (!$r || !$r->num_rows) return false;
	$m = $r->fetch_assoc();
	if ($m['winner_id'] !== null) return false;
	$col = ((int)$m['a_id'] === $uid) ? 'a' : (((int)$m['b_id'] === $uid) ? 'b' : '');
	if ($col === '') return false;
	@$conn->query("UPDATE dhc_tournament_matches
	                  SET {$col}_ready = {$col}_ready + $add, {$col}_seen = NOW()
	                WHERE id=$mid");
	return true;
}

/** Is the other player ready right now? Within two ticks counts as now. */
function dhcat_opponent_live($m, $user_id) {
	$uid = (int)$user_id;
	$seen = ((int)$m['a_id'] === $uid) ? $m['b_seen'] : $m['a_seen'];
	if (!$seen) return false;
	return (time() - strtotime($seen)) <= (DHCAT_READY_TICK * 2);
}

/* ------------------------------------------------------- the pings */

/*
 * FOUR KINDS, AND THE BUDGET IS ENFORCED HERE RATHER THAN REMEMBERED.
 *
 * If someone mutes the bot's DMs they are muted for every future
 * tournament too, and you do not get that back -- so the cap is a
 * property of the code, not of whoever writes the next feature. Each
 * kind is recorded on the match the moment it is sent and can never
 * be sent twice.
 *
 *   paired   once, when the round draws
 *   live     once, the first time the opponent is actually sitting there
 *   last     once, with a day left
 *   result   once, when it is decided
 *
 * 'live' is the only one that converts; the others exist so nobody is
 * surprised by a forfeit.
 */
function dhcat_mark_ping($conn, $match_id, $kind) {
	$mid = (int)$match_id;
	$k = preg_replace('~[^a-z]~', '', (string)$kind);
	if ($k === '') return false;
	/* Conditional on it not already being there, so two sweeps racing
	   cannot both decide they are the one sending it. */
	@$conn->query("UPDATE dhc_tournament_matches
	                  SET pings = TRIM(BOTH ',' FROM CONCAT(pings, ',', '$k'))
	                WHERE id=$mid AND NOT FIND_IN_SET('$k', pings)");
	return $conn->affected_rows > 0;
}

function dhcat_dm($conn, $user_id, $text) {
	if (!function_exists('sendDM')) {
		if (is_file(__DIR__ . '/message.php')) { ob_start(); include_once __DIR__ . '/message.php'; ob_end_clean(); }
		if (!function_exists('sendDM')) return false;
	}
	$r = @$conn->query("SELECT discord_id FROM users WHERE id=" . (int)$user_id . " LIMIT 1");
	if (!$r || !$r->num_rows) return false;
	$did = (string)$r->fetch_assoc()['discord_id'];
	if ($did === '') return false;
	/* \Throwable, not Exception: a TypeError inside the sender is an
	   Error, and catching only Exception would let it end the sweep. */
	try { $ok = sendDM($did, $text); } catch (\Throwable $e) { $ok = false; }
	if (!$ok) { $u =& dhcat_unreachbuf(); $u[(int)$user_id] = true; }
	return (bool)$ok;
}
/*
 * WHO COULD NOT BE TOLD.
 *
 * A member can have DMs from server members turned off, and plenty
 * do. The sweep used to report "4 DMs sent" whether or not any of
 * them arrived, so a player who was never reachable looked exactly
 * like a player who ignored their match -- and the deadline then
 * forfeited them for it.
 */
function &dhcat_unreachbuf() { static $u = array(); return $u; }
function dhcat_unreachable() { $u =& dhcat_unreachbuf(); return array_keys($u); }

/**
 * The player's unresolved match in the running tournament, or null.
 *
 * WHY THIS EXISTS. The Arena promo panel knew three things about a
 * player -- out, paused, in the pool -- and nothing about whether they
 * were mid-match. So somebody with a drawn opponent, a suggested hour
 * and a ticking deadline got "You are in the pool. See where it
 * stands.", the blandest line in the set, on the very page they would
 * go to play it. The information existed; only the bracket page asked
 * for it.
 *
 * Returns the raw match row plus the fields the panel needs resolved
 * from this player's side, so callers do not repeat the a/b dance:
 *   opponent_id, opponent, mine_ack, opp_ack.
 */
function dhcat_my_match($conn, $user_id) {
	$user_id = (int)$user_id;
	if (!$user_id) return null;
	$t = dhcat_current($conn);
	if (!$t) return null;

	foreach (dhcat_matches($conn, (int)$t['id']) as $m) {
		if ($m['winner_id'] !== null) continue;          /* already decided */
		if ((int)$m['status'] === 3)  continue;          /* a bye is not a match */
		$a = (int)$m['a_id']; $b = (int)$m['b_id'];
		if ($a !== $user_id && $b !== $user_id) continue;
		if (!$a || !$b) continue;                        /* not drawn yet */

		$isA = ($a === $user_id);
		$m['opponent_id'] = $isA ? $b : $a;
		$m['opponent']    = dhcat_name($conn, $m['opponent_id']);
		$m['mine_ack']    = (int)($isA ? $m['a_ack'] : $m['b_ack']);
		$m['opp_ack']     = (int)($isA ? $m['b_ack'] : $m['a_ack']);
		return $m;
	}
	return null;
}

function dhcat_name($conn, $user_id) {
	$r = @$conn->query("SELECT username FROM users WHERE id=" . (int)$user_id . " LIMIT 1");
	return ($r && $r->num_rows) ? (string)$r->fetch_assoc()['username'] : 'your opponent';
}

/**
 * Send whatever is due across the running tournament. Safe to call
 * often: every send is gated on a flag written the moment it goes.
 */
/**
 * Post the round's pairings to the Arena channel, once.
 *
 * THE DM IS NOT A DELIVERY GUARANTEE. Plenty of members have DMs
 * from server members turned off, and for them every ping this
 * system sends lands nowhere -- they find out they were in a
 * tournament when the deadline forfeits them. A channel post with
 * both players mentioned reaches anyone who is in the server at all,
 * which is everybody who could be in the bracket.
 *
 * ONE POST PER ROUND, NOT ONE PER MATCH. Eight players is four
 * matches, and four near-identical posts in a row is the kind of
 * thing that gets a channel muted -- which would cost the fallback
 * its only advantage over the DM.
 *
 * Flagged in dhc_tournament_flags under a key naming the round, so
 * pressing the button twice cannot post it twice.
 */
function dhcat_announce_round($conn, $tid, $round) {
	if (dhcat_off($conn)) return false;
	if (!function_exists('skl_discordmsg')) return false;
	$tid = (int)$tid; $round = (int)$round;
	$key = "ann:$tid:$round";                        /* fits k VARCHAR(32) */
	/* The flag is claimed by an INSERT that fails on a duplicate, so
	   two presses racing cannot both get through. */
	if (!dhcat_q($conn, "INSERT INTO dhc_tournament_flags (k, v)
	                     VALUES ('" . $conn->real_escape_string($key) . "', '1')"))
		return false;

	$ms = dhcat_matches($conn, $tid, $round);
	if (!$ms) return false;
	$lines = array(); $mentions = array();
	foreach ($ms as $m) {
		$a = (int)$m['a_id']; $b = (int)$m['b_id'];
		if ((int)$m['status'] === 3 || !$a || !$b) continue;   /* a bye is not news */
		$when = ($m['slot_hour'] !== null)
			? ' around ' . dhcas_hour_label((int)$m['slot_hour'])
			: ' whenever you are both on';
		$lines[] = '**' . dhcat_name($conn, $a) . '** vs **' . dhcat_name($conn, $b) . '**' . $when;
		foreach (array($a, $b) as $uid) {
			$d = dhcat_discord_id($conn, $uid);
			if ($d !== '') $mentions[$d] = true;
		}
	}
	if (!$lines) return false;

	/* dhcat_round_name($size, $round) takes the BRACKET size first, not
	   the round, and it reads it off the tournament rather than the
	   match count -- a round with byes has fewer matches than the
	   bracket implies. */
	$tRow  = dhcat_get($conn, $tid);
	$bSize = (int)($tRow['size'] ?? (count($lines) * 2));
	skl_discordmsg(
		dhcat_round_name($bSize, $round) . ' pairings',
		implode("\n", $lines)
		  . "\n\nYou have " . DHCAT_ROUND_HOURS . " hours. Missing the suggested time is not "
		  . "a forfeit, it just rolls over.",
		'',
		'https://www.skulliance.io/staking/dhcarena-tournament.php',
		'dhcarena',
		'', '00c8a0', null, null,
		/* The mentions ride in $content, which is the one part of the
		   message that actually notifies somebody. */
		implode(' ', array_map(function ($d) { return '<@' . $d . '>'; }, array_keys($mentions)))
	);
	return true;
}
function dhcat_discord_id($conn, $user_id) {
	$r = dhcat_q($conn, "SELECT discord_id FROM users WHERE id=" . (int)$user_id . " LIMIT 1");
	return ($r && $r->num_rows) ? (string)$r->fetch_assoc()['discord_id'] : '';
}

function dhcat_notify_sweep($conn, $tid) {
	if (dhcat_off($conn)) return 0;
	$sent = 0;
	/* The channel post first, because it is the one that reaches a
	   player whose DMs are closed. Flagged per round, so this is a
	   no-op on every press after the first. */
	$tNow = dhcat_get($conn, $tid);
	if ($tNow && dhcat_announce_round($conn, $tid, (int)($tNow['round'] ?? 0))) $sent++;
	foreach (dhcat_matches($conn, (int)$tid) as $m) {
		if ((int)$m['status'] === 3) continue;                  /* a bye is not news */
		$a = (int)$m['a_id']; $b = (int)$m['b_id'];
		if (!$a || !$b) continue;

		if ($m['winner_id'] !== null) {
			if (!dhcat_pinged($m, 'result') && dhcat_mark_ping($conn, (int)$m['id'], 'result')) {
				$w = (int)$m['winner_id']; $l = ($w === $a) ? $b : $a;
				$how = ((int)$m['status'] === 2) ? ' on the deadline' : '';
				dhcat_dm($conn, $w, "You advance in the Arena tournament$how. Bracket: "
				    . "https://www.skulliance.io/staking/dhcarena-tournament.php");
				dhcat_dm($conn, $l, "Your Arena tournament run ends here$how. Good games.");
				$sent += 2;
			}
			continue;
		}

		if (!dhcat_pinged($m, 'paired') && dhcat_mark_ping($conn, (int)$m['id'], 'paired')) {
			$when = ($m['slot_hour'] !== null)
				? "You two are both usually around " . dhcas_hour_label((int)$m['slot_hour'])
				  . ", so that is the suggestion. Missing it is not a forfeit, it just rolls to tomorrow."
				: "Your hours do not line up on one slot, so play whenever you are both on.";
			foreach (array(array($a, $b), array($b, $a)) as $pair) {
				dhcat_dm($conn, $pair[0], "Arena tournament: you are drawn against "
				    . dhcat_name($conn, $pair[1]) . ". $when\n"
				    . "https://www.skulliance.io/staking/dhcarena-tournament.php");
				$sent++;
			}
		}

		/* The one that actually converts: they are sitting there NOW. */
		if (!dhcat_pinged($m, 'live')) {
			$aLive = $m['a_seen'] && (time() - strtotime($m['a_seen'])) <= DHCAT_READY_TICK * 2;
			$bLive = $m['b_seen'] && (time() - strtotime($m['b_seen'])) <= DHCAT_READY_TICK * 2;
			if (($aLive || $bLive) && !($aLive && $bLive)
			    && dhcat_mark_ping($conn, (int)$m['id'], 'live')) {
				$there = $aLive ? $a : $b; $away = $aLive ? $b : $a;
				dhcat_dm($conn, $away, dhcat_name($conn, $there)
				    . " is in the Arena waiting for your tournament match right now.\n"
				    . "https://www.skulliance.io/staking/dhcarena.php");
				$sent++;
			}
		}

		if (!dhcat_pinged($m, 'last') && $m['deadline']) {
			$left = strtotime($m['deadline']) - time();
			if ($left > 0 && $left <= 86400 && dhcat_mark_ping($conn, (int)$m['id'], 'last')) {
				foreach (array($a, $b) as $u) {
					dhcat_dm($conn, $u, "A day left to play your Arena tournament match against "
					    . dhcat_name($conn, $u === $a ? $b : $a)
					    . ". After that it is decided on who stood ready.");
					$sent++;
				}
			}
		}
	}
	return $sent;
}
