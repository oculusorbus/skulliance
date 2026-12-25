<?php
/**
 * season-chest.php -- is there a present waiting, and whose?
 *
 * Included by header.php, so a holiday chest is available on every page
 * a member can land on. It renders NOTHING unless a window is open, they
 * are signed in, and they have not already taken that one.
 *
 * THIS FILE ONLY DECIDES. The markup, the colours and the reveal are in
 * season-chest-body.php, which admin-season.php includes once per
 * holiday so all eight can be looked at out of season. Splitting them is
 * what makes that possible without a second copy of the modal.
 *
 * THE CHEAP GUARD COMES FIRST, and that is most of the performance
 * story. season_active() walks the calendar comparing timestamps with
 * no database behind it. The anniversary chest is the exception and
 * cannot be anything else -- its window is different for every member
 * -- so it costs one indexed SELECT on users per page view, and only on
 * days when no holiday is already running.
 *
 * THE CLAIM IS SERVER-SIDE AND SO IS THE PRESENT. Nothing on the page
 * decides what is in the box; it asks ajax/season-claim.php and draws
 * the answer. A page that computed its own payload would be a page that
 * could be told to pay more.
 */

if (!defined('SEASON_CHEST_RENDERED')) {
	define('SEASON_CHEST_RENDERED', 1);

	require_once __DIR__ . '/lib/season-chest.php';

	$season_preview = '';          /* only admin-season.php sets this */
	$season_key     = '';
	$season_e       = null;

	$season_uid = isset($_SESSION['userData']['user_id'])
	            ? intval($_SESSION['userData']['user_id']) : 0;

	if ($season_uid > 0 && isset($conn) && $conn) {
		/*
		 * THE CLOCK STILL COMES FIRST, inside season_for_user(): it asks
		 * season_active() -- pure timestamp comparison -- before it
		 * touches the database, and only reaches the anniversary lookup
		 * on a day when no holiday is running. The anniversary costs one
		 * indexed SELECT, which is the price of a window that is
		 * different for every member.
		 */
		$season_hit = season_for_user($conn, $season_uid);
		if ($season_hit) { $season_key = $season_hit[0]; $season_e = $season_hit[1]; }
	}

	if ($season_e) include __DIR__ . '/season-chest-body.php';
}
