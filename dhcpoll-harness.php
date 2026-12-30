<?php
/**
 * dhcpoll-harness.php -- the in-platform poll.
 *
 * WHAT THIS IS GUARDING. A poll is cheap to build and easy to make
 * meaningless, and every check here is about a way the ANSWER could come out
 * wrong rather than a way the code could crash.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fail = 0;
function ok($c, $w) { global $fail; if (!$c) { $fail++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }
function body($src, $name) {
	$at = strpos($src, 'function ' . $name . '(');
	if ($at === false) return '';
	$open = strpos($src, '{', $at); $d = 0;
	for ($i = $open; $i < strlen($src); $i++) {
		if ($src[$i] === '{') $d++;
		else if ($src[$i] === '}') { $d--; if (!$d) return substr($src, $at, $i - $at + 1); }
	}
	return '';
}

require_once __DIR__ . '/lib/dhcpoll-lib.php';
$lib   = (string) file_get_contents(__DIR__ . '/lib/dhcpoll-lib.php');
$panel = (string) file_get_contents(__DIR__ . '/dhc-poll.php');
$nav   = (string) file_get_contents(__DIR__ . '/dhc-nav.php');
$hero  = (string) file_get_contents(__DIR__ . '/dhc-hero.php');

echo "the question is answerable\n";
$poll = dhcpoll_current();
ok(is_array($poll) && !empty($poll['slug']), 'there is no poll defined');
ok(count($poll['options']) >= 3, 'a poll with two options is a yes/no about a price');

/*
 * THE REFUSAL OPTION IS THE IMPORTANT ONE. Without it the poll cannot tell
 * "too expensive" from "not interested at any price", and those call for
 * opposite decisions -- one says lower the price, the other says price is not
 * the lever.
 */
$ids = array_map(function ($o) { return $o['id']; }, $poll['options']);
ok(in_array('no', $ids, true),
   'there is no "I would not mint" option, so a refusal is indistinguishable from a '
 . 'vote for the cheapest price');

/* And the admin page must read it apart rather than averaging it in. */
$adm = (string) file_get_contents(__DIR__ . '/admin-dhc-poll.php');
ok(strpos($adm, "\$dp_res['by']['no']") !== false,
   'the results page does not separate the refusers, so "would not mint" drags the '
 . 'average down and reads as a vote for cheaper');

echo "\nnobody can stuff it\n";
ok(strpos(body($lib, 'dhcpoll_vote'), 'foreach ($poll[\'options\']') !== false,
   'the choice is not checked against the poll, so any string becomes a bar on the chart');
ok(strpos($lib, 'PRIMARY KEY (slug, user_id)') !== false,
   'one person can vote many times');
ok(strpos(body($lib, 'dhcpoll_vote'), 'ON DUPLICATE KEY UPDATE') !== false,
   'a second answer from the same person fails instead of replacing the first -- people '
 . 'reconsider, and a poll that locks the first instinct measures the instinct');
$ep = (string) file_get_contents(__DIR__ . '/ajax/dhc-poll-vote.php');
ok(strpos($ep, 'dhcpoll_is_open(') !== false, 'a closed poll still takes answers');
ok(strpos($ep, "user_id <= 0") !== false, 'a signed-out visitor can vote');

echo "\nthe answer is attributable\n";
/*
 * "What would you pay" from somebody with eleven Fighters and from somebody
 * with none are different facts. Recorded AT VOTE TIME because the roster
 * moves, so reading it back later would answer about today instead.
 */
ok(strpos($ep, 'dhcpoll_fighter_count(') !== false,
   'the vote does not record whether the voter holds anything to mint');
ok(strpos($lib, 'SUM(fighters > 0)') !== false,
   'the results cannot be split by whether the voter holds a Fighter, which is the only '
 . 'column that is evidence about the price');

echo "\nit does not anchor the answer\n";
ok(strpos($panel, "\$mine === '' ? ' hidden' : ''") !== false,
   'the running total is shown before voting, which tells people the right answer');
ok(strpos($panel, "\$poll['note']") !== false,
   'the discount is not shown before voting, so people price a mint they would not pay');

echo "\nit is asked once, everywhere, and never twice\n";
ok(strpos($panel, 'static $drawn') !== false,
   'the panel can be drawn twice on one page');
ok(strpos($nav, 'dhc_poll_panel(') !== false,
   'the poll is not on the one file every DHC page includes, so it has to be added '
 . 'to each page by hand and will be missed');
ok(strpos($nav, 'empty($dhcnav_in_hero)') !== false,
   'the poll renders inside the banner frame on the pages that have one, on top of '
 . 'the artwork');
ok(strpos($hero, 'dhc_poll_panel(') !== false && strpos($hero, '$dhcnav_in_hero = true') !== false,
   'the banner pages never render the poll at all');
ok(strpos($panel, 'localStorage') !== false && strpos($panel, 'shut') !== false,
   'closing the panel does not stick, and a panel that reappears is one people learn '
 . 'to close without reading');

echo "\nnothing is shown to a guest or when it is off\n";
ok(strpos(body($panel, 'dhc_poll_panel'), 'dhcpoll_is_open($conn)') !== false,
   'the panel draws when the poll is closed');
ok(strpos(body($panel, 'dhc_poll_panel'), '$userId <= 0') !== false,
   'a signed-out visitor is asked a question they cannot answer');
ok(strpos($nav, '!$dhcnav_guest') !== false, 'the strip renders it for guests');
ok(dhcpoll_is_open_default_closed(), 'the poll is open by default');

function dhcpoll_is_open_default_closed() {
	$src = (string) file_get_contents(__DIR__ . '/lib/dhcpoll-lib.php');
	return strpos($src, "=== 'yes'") !== false;
}

echo $fail ? "\n$fail FAILED\n" : "\nall poll checks passed\n";
exit($fail ? 1 : 0);
