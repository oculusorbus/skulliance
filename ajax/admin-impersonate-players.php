<?php
/**
 * ajax/admin-impersonate-players.php -- the player list, after the page.
 *
 * REPORTED: "View as player doesn't work on mobile for me to check. Same
 * problem as the other admin page for verify player."
 *
 * The same answer, for the same reason. Building the list means reading
 * every account on the platform, and the page had already flushed its
 * header before it started -- so the menu arrived and the content did
 * not. The form renders empty and immediately; the names arrive next.
 *
 * imp_players() got cheaper at the same time, but a page must not depend
 * on a survey of every account being quick. That is the half that cannot
 * be fixed by making it quicker.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../admin-lib.php';
admin_require();
require_once __DIR__ . '/../lib/impersonate-lib.php';

header('Content-Type: application/json');

$ap_rows = array();
foreach (imp_players($conn) as $ap_p) {
	$ap_rows[] = array(
		'id'    => (int) $ap_p['id'],
		'label' => imp_player_label($ap_p),
		/* Lowercased here rather than in the browser: the filter compares
		   against it on every keystroke across two thousand rows. */
		'name'  => strtolower((string) $ap_p['username']),
	);
}

echo json_encode(array('players' => $ap_rows));
