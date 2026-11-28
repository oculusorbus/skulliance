<?php
/*
 * ajax/arena-tournament-ready.php -- "I am sitting here waiting."
 *
 * The player's own page calls this on a timer while they have the
 * tournament open and have said they are ready. It is what decides a
 * forfeit at the deadline, because standing ready is observable where
 * "turned up" is not -- and because the player can watch their own
 * clock climbing, a forfeit can never be a surprise.
 *
 * Each call credits at most DHCAT_READY_TICK seconds however often it
 * is called, so neither a fast loop nor a tab left open overnight can
 * manufacture a win.
 */
include_once '../db.php';
include '../message.php';
include '../verify.php';
include_once '../dhcarena-lib.php';
include_once '../dhcarena-tournament-db.php';

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Content-Type: application/json');
header('Cache-Control: no-store');

$user_id = (int)($_SESSION['userData']['user_id'] ?? 0);
if ($user_id <= 0) { http_response_code(403); echo '{"ok":false}'; exit; }

$mid = (int)($_POST['match_id'] ?? 0);
$ok  = $mid ? dhcat_ready($conn, $mid, $user_id) : false;

/* Tell them whether the other side is there, which is the only thing
   that makes sitting and waiting worth doing. */
$live = false; $you = 0; $them = 0;
if ($mid) {
	$r = @$conn->query("SELECT * FROM dhc_tournament_matches WHERE id=$mid LIMIT 1");
	if ($r && $r->num_rows) {
		$m = $r->fetch_assoc();
		$live = dhcat_opponent_live($m, $user_id);
		$mineIsA = ((int)$m['a_id'] === $user_id);
		$you  = (int)($mineIsA ? $m['a_ready'] : $m['b_ready']);
		$them = (int)($mineIsA ? $m['b_ready'] : $m['a_ready']);
	}
}
echo json_encode(array('ok' => $ok, 'opponent_here' => $live,
                       'you' => $you, 'them' => $them));
