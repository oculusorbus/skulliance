<?php
/**
 * ajax/sarcophagus-finalize.php — saves one finished Sarcophagus game and
 * pays its flat CARBON credit.
 *
 * Sarcophagus is entirely client-side: pinball.php loads the engine and the
 * renderer and there is no per-shot server round-trip, so this is the only
 * server interaction a game ever makes. Called by a fetch() from the page's
 * own game-over handler, AFTER the card is already on screen -- the same
 * "the client has already rendered the result, this request is purely
 * afterward" shape as ajax/skullracer-finalize.php.
 *
 * UNLIKE the racer's, this one answers. The racer's fetch is genuinely
 * fire-and-forget and returns 204; this returns the CARBON credited so the
 * game-over card can say what the game was worth, and say nothing at all if
 * the player is signed out rather than quietly implying they earned
 * something. A soft launch is exactly when a player needs to be told their
 * score counted.
 *
 * Guest sessions: sarcophagusFinalizeRun() no-ops on user_id <= 0, the same
 * "plays fine, does not count" convention as every other board here.
 *
 * POST: score, balls, floor, skulls, raids, wardens, secs, token
 */
include_once '../db.php';
include '../message.php';
include '../verify.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
	session_start();
}
if (session_status() === PHP_SESSION_ACTIVE
    && !isset($_SESSION['logged_in'])
    && isset($_COOKIE['SessionCookie'])) {
	$cookieData = json_decode($_COOKIE['SessionCookie'], true);
	if (is_array($cookieData)) {
		/* MERGE, never replace -- a raw assign here wipes every other key
		   this session holds. See skulliance.php's own note. */
		$_SESSION = array_merge((array)$_SESSION, $cookieData);
	}
}
$user_id = isset($_SESSION['userData']['user_id']) ? intval($_SESSION['userData']['user_id']) : 0;

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	http_response_code(405);
	echo json_encode(array('ok' => false, 'why' => 'POST only'));
	exit;
}

if ($user_id <= 0) {
	echo json_encode(array('ok' => false, 'why' => 'signed out', 'carbon' => 0));
	exit;
}

$run_id = 0; $why = '';
$carbon = sarcophagusFinalizeRun(
	$conn,
	$user_id,
	$_POST['score']   ?? 0,
	$_POST['balls']   ?? 0,
	$_POST['floor']   ?? 0,
	$_POST['skulls']  ?? 0,
	$_POST['raids']   ?? 0,
	$_POST['wardens'] ?? 0,
	$_POST['secs']    ?? 0,
	$_POST['token']   ?? '',
	$run_id,
	$why
);

/*
 * A personal best is worth saying out loud, and it is the one thing the
 * player cannot work out from the card in front of them -- their own
 * previous best is not on screen. Asked only when a row was actually
 * written, and excluding that row, or every game would be its own best.
 */
$best = $carbon > 0
	&& sarcophagusIsNewBest($conn, $user_id, $run_id, (float) ($_POST['score'] ?? 0));

echo json_encode(array(
	'ok'     => $carbon > 0,
	'carbon' => (int) $carbon,
	'best'   => (bool) $best,
	/*
	 * THE REASON, IN WORDS THE CARD CAN PRINT. This used to answer a flat
	 * 'refused' for every rejection, on the reasoning that none of them
	 * were a player's to act on. That was wrong about the common one: a
	 * game under twenty seconds IS the player's to act on, and saying
	 * nothing turned "my score did not count" into something neither of
	 * us could diagnose without instrumenting the page.
	 */
	'why'    => $carbon > 0 ? '' : ($why !== '' ? $why : 'refused')
));
