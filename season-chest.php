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
 * THE CHEAP GUARD COMES FIRST, and that is the whole performance story.
 * season_active() walks the calendar comparing timestamps with no
 * database behind it, so on every day of the year that is not a holiday
 * this file costs a handful of strtotime calls and returns. Only inside
 * a window does it ask the database anything -- the same discipline
 * wrapped-nudge.php follows, and for the same reason: this is on every
 * page, including the hundred-odd ajax endpoints that include the
 * header.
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
		$season_key = season_active();          /* clock only */
		if ($season_key !== '' && season_eligible($conn, $season_uid, $season_key)) {
			$season_e = season_event($season_key);
		}
	}

	if ($season_e) include __DIR__ . '/season-chest-body.php';
}
