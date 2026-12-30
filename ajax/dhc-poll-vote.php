<?php
/**
 * ajax/dhc-poll-vote.php -- record one answer.
 *
 * THE CHOICE IS VALIDATED AGAINST THE POLL, in dhcpoll_vote(), not here: a
 * value that is safe to store is not the same as a value that means
 * something, and the poll definition is the only thing that knows which is
 * which. One row per person per poll, changeable.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../dhc-json.php';
require_once __DIR__ . '/../lib/dhcpoll-lib.php';
require_once __DIR__ . '/../dhc-poll.php';

$user_id = (int) ($_SESSION['userData']['user_id'] ?? 0);
$slug    = (string) ($_POST['slug'] ?? '');
$choice  = (string) ($_POST['choice'] ?? '');

if ($user_id <= 0)          dhc_json(array('ok' => false, 'error' => 'not signed in'));
if (!dhcpoll_is_open($conn)) dhc_json(array('ok' => false, 'error' => 'that poll is closed'));

/* Recorded WITH the vote, because the roster moves and "what would you pay"
   from somebody holding eleven Fighters is a different fact from the same
   answer by somebody holding none. */
$fighters = dhcpoll_fighter_count($conn, $user_id);

if (!dhcpoll_vote($conn, $slug, $user_id, $choice, $fighters)) {
	dhc_json(array('ok' => false, 'error' => 'that is not one of the options'));
}

$poll = dhcpoll_current();
$res  = dhcpoll_results($conn, $slug);
$conn->close();

dhc_json(array('ok' => true, 'choice' => $choice, 'html' => dhc_poll_bars($poll, $res)));
