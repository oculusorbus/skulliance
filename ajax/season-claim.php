<?php
/**
 * ajax/season-claim.php -- take the holiday chest, once.
 *
 * THE ONLY PLACE A PRESENT IS PAID. season-chest.php draws whatever this
 * returns and decides nothing: a page that worked out its own payload
 * would be a page that could be told to pay more.
 *
 * AND IT PICKS THE EVENT ITSELF. The client does not name which chest
 * it is claiming -- season_for_user() does, from the clock and from the
 * member's own join date. Taking a key from the request would let
 * somebody claim Christmas in July, or somebody else's anniversary.
 *
 * EVERY RULE IS IN THE LIBRARY: which window is open, whether they have
 * had theirs, what is in it, and the UNIQUE KEY that makes the claim
 * atomic. So the admin preview and this endpoint cannot come to
 * different conclusions.
 *
 * POST ONLY. A present that can be claimed by following a link is a
 * present that gets claimed by a link prefetcher.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../lib/season-chest.php';

header('Content-Type: application/json');

function season_no($why) {
	echo json_encode(array('claimed' => false, 'why' => $why));
	exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') season_no('post');
if (!isset($_SESSION['userData']['user_id']))          season_no('guest');

$sc_uid = intval($_SESSION['userData']['user_id']);
if ($sc_uid <= 0) season_no('guest');

/*
 * THE SERVER NAMES THE CHEST, not the caller -- and it asks the same
 * question the modal asked, through the same function, so the thing that
 * was shown and the thing that is paid cannot differ.
 */
$sc_hit = season_for_user($conn, $sc_uid);
if (!$sc_hit) season_no('closed');

echo json_encode(season_grant($conn, $sc_uid, $sc_hit[0], false, null, $sc_hit[1]));
