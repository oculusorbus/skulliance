<?php
/**
 * activity-attribution-harness.php -- an announce about a player has to say
 * which player.
 *
 * THE REPORT. The platform's most active player opened the daily digest and
 * read "I did 1 thing on Skulliance yesterday", every day.
 *
 * WHY. The digest counts rows in `activity` where user_id is you, and a row
 * only carries a user id if the announce said so. discordmsg()'s $actor_id
 * defaults to null, which means "work it out from the session" -- right for
 * the common case, where a player's own click fires the announce, and wrong
 * for every announce that happens somewhere else:
 *
 *   endRaid() resolves lazily from getRaids(), on whichever of the two
 *   sides opens their raids list first. A raid you WON, resolved because
 *   the loser looked first, was recorded as a thing the loser did.
 *
 *   dhcf_commit_drop() grants traits from raids (both sides), boss
 *   settlement (cron, no session), the Portal's gifts and the welcome-back
 *   package. The trait landed on whoever's request happened to award it.
 *
 * Neither is a missing feature. Both are rows that exist, naming the wrong
 * person, which is why nothing looked broken from the outside.
 *
 * WHAT THIS CHECKS. Not "an actor is passed somewhere in the file" -- the
 * call sites that matter are named, and each is read as a call: the actor
 * has to be in the eleventh argument, which is where discordmsg() takes it.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

/** Every discordmsg() call in a file, as a list of its top-level arguments. */
function aah_calls($src) {
	$out = array();
	foreach (array('discordmsg', 'skl_discordmsg') as $fn) {
		$at = 0;
		while (($p = strpos($src, $fn . '(', $at)) !== false) {
			$at = $p + 1;
			/* Skip a longer name ending in this one, and prose. */
			if ($p > 0 && preg_match('/[A-Za-z0-9_]/', $src[$p - 1])) continue;
			$i = $p + strlen($fn) + 1; $d = 1; $j = $i; $q = null;
			while ($j < strlen($src) && $d) {
				$ch = $src[$j];
				if ($q !== null) { if ($ch === $q && $src[$j-1] !== '\\') $q = null; }
				else if ($ch === '"' || $ch === "'") $q = $ch;
				else if ($ch === '(') $d++;
				else if ($ch === ')') $d--;
				$j++;
			}
			$body = substr($src, $i, $j - $i - 1);
			/* Top-level commas only: arrays and nested calls are arguments. */
			$args = array(); $d = 0; $cur = ''; $q = null;
			for ($k = 0; $k < strlen($body); $k++) {
				$ch = $body[$k];
				if ($q !== null) { $cur .= $ch; if ($ch === $q && $body[$k-1] !== '\\') $q = null; continue; }
				if ($ch === '"' || $ch === "'") { $q = $ch; $cur .= $ch; continue; }
				if ($ch === '(' || $ch === '[') $d++;
				if ($ch === ')' || $ch === ']') $d--;
				if ($ch === ',' && $d === 0) { $args[] = trim($cur); $cur = ''; continue; }
				$cur .= $ch;
			}
			$args[] = trim($cur);
			$out[] = array('line' => substr_count(substr($src, 0, $p), "\n") + 1, 'args' => $args);
		}
	}
	return $out;
}

require_once __DIR__ . '/harness-strip.php';

/*
 * The announces that CANNOT infer their actor, and the variable each one
 * must name. Every entry is a real bug that was found, not a rule applied
 * on principle -- these are the paths that run outside the subject's own
 * request.
 */
$must = array(
	'db.php' => array(
		'💀 Attacker Victory' => '$off_user_id',   /* lazily resolved by either side */
		'🛡️ Defense Holds'    => '$def_user_id',
	),
	'dhcfighters-notify.php' => array(
		'found '     => '$user_id',                /* raids, bosses, Portal, welcome-back */
		'assembled ' => '$user_id',
	),
	'obscura-lib.php'   => array('🔍 Obscura Run Ended' => '$user_id'),
	'guardians-lib.php' => array("'guardians'"          => '$user_id'),
);

foreach ($must as $file => $wanted) {
	$src   = harness_strip_comments(file_get_contents(__DIR__ . '/' . $file));
	$calls = aah_calls($src);
	foreach ($wanted as $needle => $var) {
		$found = null;
		foreach ($calls as $c) {
			if (strpos($c['args'][0], $needle) !== false) { $found = $c; break; }
			/* Some titles are built from a variable; fall back to any
			   argument mentioning the needle. */
			foreach ($c['args'] as $a) if (strpos($a, $needle) !== false) { $found = $c; break 2; }
		}
		if (!$found) { ok(false, "$file: no announce matching \"$needle\" -- the check is stale"); continue; }
		$label = $file . ':' . $found['line'];
		ok(count($found['args']) >= 11,
		   "$label passes " . count($found['args']) . ' arguments, so it has no actor and the '
		 . 'announce lands on whoever\'s session is open');
		if (count($found['args']) >= 11) {
			ok(strpos($found['args'][10], $var) !== false,
			   "$label names " . $found['args'][10] . ' as the actor, not ' . $var);
		}
	}
}

/*
 * AND THE TWO-SIDED ONE IS THE RIGHT WAY ROUND. The actor is the winner
 * and the counterparty is the other side, which is what puts a raid you
 * lost in your "involving" tab rather than your "things I did" -- see the
 * three-scope note in activity_recent().
 */
$db    = harness_strip_comments(file_get_contents(__DIR__ . '/db.php'));
$calls = aah_calls($db);
foreach ($calls as $c) {
	if (strpos($c['args'][0], '💀 Attacker Victory') !== false) {
		ok(count($c['args']) >= 12 && strpos($c['args'][11], '$def_user_id') !== false,
		   'an attacker win does not record the defender as the counterparty, so it never '
		 . 'reaches their "involving" feed');
	}
	if (strpos($c['args'][0], '🛡️ Defense Holds') !== false) {
		ok(count($c['args']) >= 12 && strpos($c['args'][11], '$off_user_id') !== false,
		   'a defended raid does not record the attacker as the counterparty');
	}
}

/*
 * THE BATCH BUTTONS SAY HOW MANY THEY LAUNCHED.
 *
 * "Start All Free" posts ONE embed for every ready mission -- 41 of them in
 * the report that prompted this -- so counting posts told that player they
 * had done one thing. The count is already in the sentence the embed
 * builds; it is passed as the weight rather than parsed back out of prose,
 * which would break the first time the wording changed.
 */
$batch = array('🚀 Start All Free' => '$sf_count',
               '🤖 Start All Auto' => '$am_count',
               '⚡ Start Max Maxi'  => '$mm_count');
foreach ($batch as $needle => $var) {
	$found = null;
	foreach (aah_calls($db) as $c) if (strpos($c['args'][0], $needle) !== false) { $found = $c; break; }
	if (!$found) { ok(false, "no announce matching \"$needle\" -- the check is stale"); continue; }
	ok(count($found['args']) >= 13,
	   "db.php:{$found['line']} passes " . count($found['args']) . ' arguments, so the batch has '
	 . 'no weight and every mission in it counts as one thing');
	if (count($found['args']) >= 13) {
		ok(strpos($found['args'][12], $var) !== false,
		   "db.php:{$found['line']} weighs the batch by " . trim($found['args'][12])
		 . ', not ' . $var);
	}
}

/*
 * AND THE ROW IS WRITTEN WHILE THE CONNECTION IS STILL OPEN. It used to be
 * written after the post, from a shutdown handler, by which point the page
 * had usually called $conn->close() -- so the announce went out and the row
 * did not. 174 files here close the connection.
 */
$wh = harness_strip_comments(file_get_contents(__DIR__ . '/webhooks.php'));
$sendAt = strpos($wh, 'function skl_discord_send');
$sendEnd = strpos($wh, 'function skl_discordmsg');
ok($sendAt !== false && strpos(substr($wh, $sendAt, max(0, $sendEnd - $sendAt)), 'activity_log(') === false,
   'the activity row is written again from skl_discord_send(), which runs after the page has '
 . 'closed its database connection');

/*
 * AND THE DIGEST SUMS THE WEIGHT RATHER THAN COUNTING ROWS. Passing it at
 * the announce is only half: a digest still doing COUNT(*) would store 41
 * and report 1, which is the bug with extra steps.
 */
$alib = harness_strip_comments(file_get_contents(__DIR__ . '/activity-lib.php'));
$pdAt = strpos($alib, 'function activity_player_digest');
$pd   = $pdAt === false ? '' : substr($alib, $pdAt, 2500);
ok($pd !== '' && strpos($pd, 'activity_weight_sql(') !== false,
   'the player digest counts rows instead of summing what each one stands for, so a batch '
 . 'of 41 missions still reads as 1');

/* The digest reads what these write. If that ever stops being user_id,
   everything above is checking the wrong column. */
$lib = harness_strip_comments(file_get_contents(__DIR__ . '/activity-lib.php'));
ok(strpos($lib, 'AND a.user_id = $user_id') !== false,
   'the player digest no longer counts rows by user_id, so attribution is not what decides '
 . 'what a player is told they did');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
