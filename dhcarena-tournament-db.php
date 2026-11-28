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

if (!defined('DHCAT_MIN_PLAYERS')) define('DHCAT_MIN_PLAYERS', 4);
if (!defined('DHCAT_TARGET'))      define('DHCAT_TARGET',      8);
if (!defined('DHCAT_ROUND_HOURS')) define('DHCAT_ROUND_HOURS', 72);
if (!defined('DHCAT_CONFIRM_H'))   define('DHCAT_CONFIRM_H',   24);
/* How far back the activity histogram looks. */
if (!defined('DHCAT_HIST_DAYS'))   define('DHCAT_HIST_DAYS',   60);

function dhcat_tables() {
	return array('dhc_tournament_enrol', 'dhc_tournaments',
	             'dhc_tournament_players', 'dhc_tournament_matches');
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
  UNIQUE KEY uniq_slot (tournament_id, round, slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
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
		foreach (array('host_id', 'guest_id') as $k) {
			$u = (int)$m[$k];
			if (!isset($out[$u])) continue;
			if ((int)$m['winner'] === $u) $out[$u]['w']++; else $out[$u]['l']++;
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
	$r = @$conn->query("SELECT * FROM dhc_tournaments WHERE status IN (0,1)
	                     ORDER BY id DESC LIMIT 1");
	return ($r && $r->num_rows) ? $r->fetch_assoc() : null;
}
function dhcat_get($conn, $id) {
	$r = @$conn->query("SELECT * FROM dhc_tournaments WHERE id=" . (int)$id . " LIMIT 1");
	return ($r && $r->num_rows) ? $r->fetch_assoc() : null;
}

/** Open enrolment. One forming tournament at a time. */
function dhcat_open($conn) {
	if (dhcat_current($conn)) return 0;
	@$conn->query("INSERT INTO dhc_tournaments (status, created_at) VALUES (0, NOW())");
	return (int)$conn->insert_id;
}

/** Everyone in the pool is invited to confirm; confirming is the roster. */
function dhcat_invite($conn, $tid) {
	$tid = (int)$tid;
	foreach (dhcat_pool($conn) as $uid => $p)
		@$conn->query("INSERT IGNORE INTO dhc_tournament_players (tournament_id, user_id)
		               VALUES ($tid, " . (int)$uid . ")");
}
function dhcat_confirm($conn, $tid, $user_id) {
	@$conn->query("UPDATE dhc_tournament_players SET confirmed_at = NOW()
	                WHERE tournament_id=" . (int)$tid . " AND user_id=" . (int)$user_id);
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

	if (count($next) === 1) {
		@$conn->query("UPDATE dhc_tournaments SET status=2, winner_id=" . (int)$next[0] .
		              ", ended_at=NOW() WHERE id=$tid");
		return '';
	}
	@$conn->query("UPDATE dhc_tournaments SET round=" . ($round + 1) . " WHERE id=$tid");
	dhcat_make_round($conn, $tid, $round + 1, $next);
	return '';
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
		@$conn->query("UPDATE dhc_tournament_matches SET winner_id=$win, status=2
		                WHERE id=" . (int)$m['id']);
		$n++;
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
