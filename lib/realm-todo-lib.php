<?php
/**
 * lib/realm-todo-lib.php -- what each location is waiting for you to do.
 *
 * THE WORRY THIS ANSWERS: "people that are setting up realms ... may be
 * levelling up locations, but I'm not sure that they're actually opening
 * the modals and doing the tasks within the locations."
 *
 * The data agreed. admin-realms.php found three active owners holding 28,
 * 34 and 48 location levels with zero raids between them -- levelling is
 * visible on the tile and everything else is behind a modal nobody opens.
 *
 * SO THE TILE SAYS. A badge per location, counting the thing that is
 * actually outstanding there.
 *
 * COUNTS, NOT BOOLEANS. "3 to claim" is a reason to open the modal;
 * a dot is a decoration. The number is what gets pressed.
 *
 * MATCHED BY NAME, NOT BY ID. Location ids are database rows nothing in
 * the code pins down -- one comment in db.php says "Barracks = location 4"
 * and that is the only place any id is written. Names are what the tile
 * renders and what its icon file is called, so a renamed location shows no
 * badge rather than the wrong one.
 *
 * SILENT WHEN IT CANNOT TELL. Every count is guarded; a query that fails
 * returns no badge, because a location wrongly marked as needing attention
 * is worse than one that quietly does not nag.
 */

/** Unclaimed realms_logs rows of the given types. */
function rt_unclaimed($conn, $realm_id, $types) {
	$realm_id = (int) $realm_id;
	if ($realm_id <= 0 || !($conn instanceof mysqli) || !$types) return 0;
	$esc = array();
	foreach ($types as $t) $esc[] = "'" . $conn->real_escape_string($t) . "'";
	$res = @$conn->query("SELECT COUNT(*) AS n FROM realms_logs
	                       WHERE realm_id = $realm_id AND claimed = 0
	                         AND type IN (" . implode(',', $esc) . ")");
	if (!$res) return 0;
	$row = $res->fetch_assoc();
	return $row ? (int) $row['n'] : 0;
}

/** Soldiers whose resurrection wait is already over. */
function rt_resurrectable($conn, $realm_id) {
	$realm_id = (int) $realm_id;
	if ($realm_id <= 0 || !($conn instanceof mysqli)) return 0;
	/* The same condition resurrectSoldiers() acts on, so the badge cannot
	   offer a button that then does nothing. */
	$hours = function_exists('getCryptResurrectionHours')
	       ? (int) getCryptResurrectionHours($conn, $realm_id) : 0;
	$res = @$conn->query("SELECT COUNT(*) AS n FROM soldiers
	                       WHERE realm_id = $realm_id AND active = 1
	                         AND dead IS NOT NULL
	                         AND DATE_ADD(dead, INTERVAL $hours HOUR) <= NOW()");
	if (!$res) return 0;
	$row = $res->fetch_assoc();
	return $row ? (int) $row['n'] : 0;
}

/**
 * One badge per location name, lower-cased.
 *
 * Returns array('armory' => array('n' => 3, 'what' => 'to claim'), ...).
 * A location with nothing outstanding is ABSENT rather than zero, so the
 * renderer has nothing to decide.
 */
function realm_todo($conn, $realm_id) {
	$out = array();
	$realm_id = (int) $realm_id;
	if ($realm_id <= 0 || !($conn instanceof mysqli)) return $out;

	$add = function ($name, $n, $what) use (&$out) {
		$n = (int) $n;
		if ($n > 0) $out[$name] = array('n' => $n, 'what' => $what);
	};
	/* The three claim piles, each the exact type its own modal claims --
	   see ajax/get-armory.php, get-factory.php and get-mine.php. Reading a
	   different type here would badge a location for something it cannot
	   hand over. */
	$add('armory',  rt_unclaimed($conn, $realm_id, array('weapon', 'armor')), 'to claim');
	$add('factory', rt_unclaimed($conn, $realm_id, array('consumable')),      'to claim');
	$add('mine',    rt_unclaimed($conn, $realm_id, array('carbon')),          'to claim');
	$add('crypt',   rt_resurrectable($conn, $realm_id),                       'to revive');
	return $out;
}

/** The badge for one location row, or null. Name match is case-insensitive. */
function rt_for($todo, $name) {
	$k = strtolower(trim((string) $name));
	return isset($todo[$k]) ? $todo[$k] : null;
}
