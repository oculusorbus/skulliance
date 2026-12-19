<?php
/*
 * dhcarena-tournament-lib.php -- brackets, seeding and forfeits. PURE.
 *
 * No database, no clock, no randomness that is not handed in, so the
 * whole of the tournament's reasoning can be driven by
 * dhcarena-tournament-harness.php without either.
 *
 * TWO CONSTRAINTS PULL AGAINST EACH OTHER and they are not equal:
 *
 *   OVERLAP IS HARD. A match between two players who are never awake
 *   at the same time cannot be played, and a bracket containing one is
 *   a forfeit nobody chose. Feasibility beats fairness, because an
 *   unplayable match is not fair either.
 *
 *   SEEDING IS SOFT. It is better if the two strongest meet late, but
 *   a slightly lopsided bracket that actually gets played beats a
 *   perfectly seeded one that stalls.
 *
 * So the bracket maximises first-round overlap, subject to keeping the
 * top two seeds in opposite halves. Everything else gives way.
 */

/** Next power of two, floor 4: a bracket smaller than that is a duel. */
function dhcat_bracket_size($n) {
	$n = (int)$n;
	if ($n < 4) return 0;             /* not a tournament */
	$s = 4;
	while ($s < $n) $s *= 2;
	return $s;
}

/**
 * Standard seed positions, so 1 and 2 can only meet in the final.
 * size 4 -> [1,4,2,3]; size 8 -> [1,8,4,5,2,7,3,6].
 */
function dhcat_seed_order($size) {
	$order = array(1, 2);
	for ($s = 2; $s < $size; $s *= 2) {
		$next = array();
		$top  = $s * 2 + 1;
		foreach ($order as $seed) { $next[] = $seed; $next[] = $top - $seed; }
		$order = $next;
	}
	return $order;
}

/** Round-one pairs as slot indices: (0,1), (2,3), ... */
function dhcat_round_pairs($size) {
	$out = array();
	for ($i = 0; $i < $size; $i += 2) $out[] = array($i, $i + 1);
	return $out;
}

/**
 * Lay players into the bracket.
 *
 * $players is ordered STRONGEST FIRST -- the caller decides what
 * strength means. $overlap($a,$b) returns 0..1 for two player ids.
 * Byes fill the tail, and a bye always lands on the strongest seeds,
 * which is both conventional and the reward for a good record.
 *
 * Returns the slot array: player id, or null for a bye.
 */
function dhcat_build($players, $overlap) {
	$n = count($players);
	$size = dhcat_bracket_size($n);
	if (!$size) return array();

	/* Seed -> slot. Seeds beyond the entrant count are byes. */
	$order = dhcat_seed_order($size);
	$slots = array();
	foreach ($order as $i => $seed) $slots[$i] = ($seed <= $n) ? $players[$seed - 1] : null;

	/*
	 * Now improve the first round WITHOUT disturbing the halves: swap
	 * two players only when both sit in the same half of the bracket,
	 * so seed 1 and seed 2 can still only meet at the end. Repeated
	 * best-improvement until nothing helps -- the bracket is at most 16
	 * slots, so this is instant and deterministic.
	 */
	$half = $size / 2;
	/*
	 * THE CONSTRAINT IS THE TOP TWO SEEDS, NOT EVERY PLAYER.
	 *
	 * This first refused any swap across the halves, which sounds like
	 * the same thing and is not: it pins all eight players to the half
	 * they were seeded into, so two players in different halves can
	 * never be paired however well their hours match. Driven end to
	 * end, a pool of four evening players, two morning and two midday
	 * -- which has a perfect four-match answer -- came out with two of
	 * its four matches unplayable. Only seeds 1 and 2 need separating.
	 */
	$legal = function ($slots) use ($players, $half) {
		$p1 = array_search($players[0], $slots, true);
		$p2 = isset($players[1]) ? array_search($players[1], $slots, true) : false;
		if ($p1 === false || $p2 === false) return true;
		return (int)($p1 / $half) !== (int)($p2 / $half);
	};
	$score = function ($slots) use ($size, $overlap) {
		$t = 0.0;
		foreach (dhcat_round_pairs($size) as $p) {
			$a = $slots[$p[0]]; $b = $slots[$p[1]];
			if ($a === null || $b === null) continue;   /* a bye is not a match */
			$t += $overlap($a, $b);
		}
		return $t;
	};
	$best = $score($slots);
	for ($pass = 0; $pass < 50; $pass++) {
		$improved = false;
		for ($i = 0; $i < $size; $i++) {
			for ($j = $i + 1; $j < $size; $j++) {
				/* BYES ARE PINNED, AND SO IS WHOEVER HAS ONE.
				   They are seeded onto the strongest players
				   deliberately; letting the optimiser move one hands a
				   free round to whoever happens to improve the overlap
				   total, which is not a reward for anything.
				   
				   PINNING THE null WAS NOT ENOUGH, and that is the bug
				   this comment described while the code allowed it: the
				   bye stayed in its slot and the top seed was swapped
				   out from beside it, so a 6 player bracket handed its
				   free rounds to seeds 3 and 4. Reported from a live
				   draw as byes sitting on seeds 5 and 6.
				   
				   A slot's round-one partner is its sibling index, which
				   is why this is XOR 1: pairs are (0,1), (2,3) ... so
				   the partner of an even slot is the next one and of an
				   odd slot the previous. */
				if ($slots[$i] === null || $slots[$j] === null) continue;
				if ($slots[$i ^ 1] === null || $slots[$j ^ 1] === null) continue;
				$try = $slots;
				$tmp = $try[$i]; $try[$i] = $try[$j]; $try[$j] = $tmp;
				if (!$legal($try)) continue;
				$s = $score($try);
				if ($s > $best + 1e-9) { $slots = $try; $best = $s; $improved = true; }
			}
		}
		if (!$improved) break;
	}
	return $slots;
}

/** Who advances from a finished round: pairs of slots collapse upward. */
function dhcat_advance($slots, $winners) {
	$next = array();
	foreach (dhcat_round_pairs(count($slots)) as $i => $p) {
		$a = $slots[$p[0]]; $b = $slots[$p[1]];
		if ($a === null && $b === null) { $next[$i] = null; continue; }
		if ($a === null) { $next[$i] = $b; continue; }   /* bye */
		if ($b === null) { $next[$i] = $a; continue; }
		$next[$i] = isset($winners[$i]) ? $winners[$i] : null;
	}
	return $next;
}

/*
 * FORFEIT, AND WHY IT IS NOT "WHO TURNED UP".
 *
 * "Showed up" is not observable -- a player can open the page and
 * close it. What IS observable is how long each of them stood ready,
 * which the player can see climbing and can therefore never be
 * surprised by. At the deadline the one who was ready longer advances.
 *
 * A MISSED SUGGESTED SLOT IS NOT A FORFEIT. Only the round deadline
 * is. The named time is help, and the moment it carries a penalty it
 * becomes the obligation this whole design is avoiding.
 */
if (!defined('DHCAT_READY_MIN')) define('DHCAT_READY_MIN', 120);  /* 2 min counts as trying */

function dhcat_forfeit($readyA, $readyB, $seedA, $seedB) {
	$a = max(0, (int)$readyA); $b = max(0, (int)$readyB);
	$tried = ($a >= DHCAT_READY_MIN) || ($b >= DHCAT_READY_MIN);
	if (!$tried)      return array('winner' => null, 'why' => 'neither');
	if ($a > $b)      return array('winner' => 'a', 'why' => 'ready');
	if ($b > $a)      return array('winner' => 'b', 'why' => 'ready');
	/* Dead heat: the better record goes through. */
	return array('winner' => ($seedA <= $seedB ? 'a' : 'b'), 'why' => 'seed');
}

/** Round names, counting back from the final. */
function dhcat_round_name($size, $round) {
	$left = $size >> $round;
	if ($left <= 1) return 'Winner';
	if ($left == 2) return 'Final';
	if ($left == 4) return 'Semi-finals';
	if ($left == 8) return 'Quarter-finals';
	return 'Round of ' . $left;
}

/*
 * THE PING BUDGET, as a fact about the code rather than a habit.
 *
 * If someone mutes the bot they are muted for every future tournament
 * too, and that does not come back. Four kinds, each sent once per
 * match: 'paired' when the round draws, 'live' the first time the
 * opponent is actually sitting there, 'last' with a day to go, and
 * 'result' when it is decided. 'live' is the only one that converts;
 * the rest exist so nobody is surprised by a forfeit.
 *
 * Pure, so the harness can hold the number to four without a database.
 */
function dhcat_ping_kinds() { return array('paired', 'live', 'last', 'result'); }

/** Has this kind already gone for this match? */
function dhcat_pinged($m, $kind) {
	$sent = array_filter(explode(',', (string)(isset($m['pings']) ? $m['pings'] : '')));
	return in_array($kind, $sent, true);
}
