<?php
/**
 * ajax/dhcarena-feed.php -- one more page of the Arena's outgoing or
 * incoming battle feed.
 *
 * READ ONLY. It changes nothing, pays nothing and announces nothing, so it
 * does none of the work ajax/dhcarena-action.php guards against. What it
 * does share with that file is the login handling, and for the reason
 * recorded there: skulliance.php redirects an unidentified visitor to
 * error.php with a 302, which a fetch() follows into HTML and JSON.parse
 * then fails on -- so the guest answer has to come BEFORE that include,
 * and the SessionCookie merge-restore has to come before the guest check
 * or every PWA user is treated as a guest.
 *
 * THE ROWS ARE RENDERED HERE, NOT IN THE BROWSER, through the same
 * dhca_battle_rows_html() the page itself calls. A load-more that builds
 * its own markup drifts from the rows already on screen, and the drift
 * only appears after somebody clicks.
 */
include '../db.php';
require_once __DIR__ . '/../dhc-json.php';

if (session_status() === PHP_SESSION_ACTIVE
    && !isset($_SESSION['logged_in'])
    && isset($_COOKIE['SessionCookie'])) {
	$ck = json_decode($_COOKIE['SessionCookie'], true);
	if (is_array($ck)) $_SESSION = array_merge((array)$_SESSION, $ck);
}
if (empty($_SESSION['userData']['user_id']))
	dhc_json(array('ok' => false, 'message' => 'Not signed in.'));

include '../skulliance.php';
require_once __DIR__ . '/../dhcarena-lib.php';

$user_id = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;
if ($user_id <= 0) dhc_json(array('ok' => false, 'message' => 'Not signed in.'));

/*
 * THE SIDE IS A CHOICE OF TWO, not a string that reaches a query. It picks
 * which COLUMN of dhc_arena_battles is compared against the session's own
 * user id, so anything other than these two words is 'out' -- there is no
 * third feed to ask for, and no way to ask about somebody else's battles.
 */
$side   = (isset($_GET['side']) && $_GET['side'] === 'in') ? 'in' : 'out';
$before = isset($_GET['before']) ? (int)$_GET['before'] : 0;

/*
 * THE ART DIRECTORY COMES FROM dhca_art_root(), THE SAME CALL THE PAGE
 * MAKES. The first draft of this file re-listed the candidate directories
 * inline and got two of the four, which on a server using either of the
 * other two would have drawn Crews on the page and blank tiles in
 * everything loaded after it -- visible only after a click.
 */
$ART = dhca_art_root(__DIR__ . '/..');

$feed = dhca_recent_battles($conn, $user_id, $side, DHCA_FEED_PAGE, $before);
$rows = $feed['rows'];

dhc_json(array(
	'ok'   => true,
	'html' => dhca_battle_rows_html($rows, $ART),
	'more' => !empty($feed['more']),
	/* The cursor for the NEXT page: the oldest id on this one. Sent back
	   rather than worked out in the browser, which would have to parse the
	   markup it was just handed to find it. */
	'last' => $rows ? (int)$rows[count($rows) - 1]['id'] : 0,
));
