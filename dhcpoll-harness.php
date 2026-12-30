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

echo "the question does not suggest an answer\n";
$poll = dhcpoll_current();
ok(is_array($poll) && !empty($poll['slug']), 'there is no poll defined');

/*
 * A SLIDER, NOT A LIST OF PRICES. Rungs anchor: whatever numbers are printed,
 * people pick from them and cluster near the middle of them, so a ladder can
 * mostly confirm the range we already had in mind.
 */
ok(($poll['type'] ?? '') === 'slider',
   'the poll offers a list of prices again, which tells people what to think before '
 . 'asking them what they think');
ok((int) $poll['max'] >= 100,
   'the ceiling is tight enough to hide somebody who would pay well over the odds, '
 . 'which is exactly the signal a narrow range cannot see -- and a low one quietly '
 . 'tells a generous answer it is off the scale');

/*
 * WHAT THE MONEY BUYS, WHICH IS NOT THE TOKEN. The artist's share is not
 * payment for work already done, it is what commissions the NEXT traits --
 * so the price is really a budget for how fast the collection grows, and
 * somebody pricing it without knowing that is answering a smaller question
 * than the one being asked.
 */
ok(!empty($poll['why']) && stripos($poll['why'], 'commission') !== false,
   'the poll does not say that paying the artist is what commissions new traits, so '
 . 'people price the token rather than the collection');
/*
 * AND IT DOES NOT OVERCLAIM THE PAST. A draft said "every piece in the
 * assembler was commissioned this way", which was wrong twice: the original
 * traits came from the DHC2 collection, and nothing has ever been funded by
 * mint money because the mint has never run. Three batches HAVE been
 * commissioned, with no revenue behind them -- which is both true and the
 * better pitch.
 */
ok(stripos($poll['why'], 'every piece') === false,
   'the poll claims every trait was funded this way, which is false and about money');
ok(strpos($panel, "\$poll['why']") !== false,
   'the commissioning point is defined and never shown');

/*
 * IT STARTS UNSET. A thumb parked at the midpoint is the same anchor as a
 * list with a middle in it.
 */
ok(strpos($panel, "classList.add('touched')") !== false
   && strpos($panel, 'go.disabled = false') !== false,
   'the slider has a value before anybody touches it, so the page has made the '
 . 'suggestion this poll exists to avoid making');

/*
 * "FAIR", NOT "WOULD YOU PAY". The second asks people to guess the lowest
 * number we might accept.
 */
ok(stripos($poll['title'], 'fair') !== false,
   'the question asks what somebody would pay rather than what is fair, which invites '
 . 'them to guess our floor instead of telling us their number');

/*
 * REFUSAL IS NOT A PRICE. Zero means "only if it is free", which is a
 * different person from one who would not do it at any price -- and counting
 * a refusal as zero drags the median down and says "charge less", when what
 * those people are saying is that price is not the lever.
 */
ok(!empty($poll['refuse']['id']),
   'there is no way to say "not at any price", so a refusal has to be entered as a '
 . 'low number and silently becomes one');
ok(strpos($lib, "choice REGEXP '^[0-9]+\$'") !== false,
   'the median is computed over every answer including refusals, which makes it mean '
 . 'nothing');

/*
 * THE MEDIAN, NOT THE MEAN. One person dragging to the ceiling to be
 * generous, or to the floor to make a point, moves an average and barely
 * touches a median.
 */
ok(function_exists('dhcpoll_median'), 'there is no median, so the headline is an average');
ok(dhcpoll_median(array(3, 12, 20, 8, 15)) === 12, 'the median is wrong');
ok(dhcpoll_median(array()) === null, 'an empty poll reports a number anyway');

/*
 * WHERE THE MONEY GOES, MOVING AS THEY DRAG. Most of the price is the
 * artist's and almost nobody knows that, which makes every number people pick
 * a guess about something they have been told nothing about.
 */
ok(strpos($panel, 'dhcpoll-artist') !== false && strpos($panel, 'dhcpoll-treasury') !== false,
   'the slider does not show where the money goes, so people price it blind');
/* Shown to people who have none, too: it is the first most of them will hear
   that holding anything earns one, and hiding it from the people it could
   recruit is the worst of both. */
ok(strpos($panel, 'You have none yet') !== false,
   'somebody with no discount is told nothing about them, so the poll keeps a reason to '
 . 'hold things secret from exactly the people it would persuade');
ok(strpos($panel, 'does not move') !== false,
   'the panel does not say the discount comes out of the treasury rather than the artist, '
 . 'which is the part people get wrong and which changes their answer');
/*
 * A CAPPED LADDER MUST NOT LIST FIGURES THAT NEVER APPLY. It itemised the
 * RAW contributions, so twelve Diamond Skulls read as "60%" against an
 * applied discount of 25 -- the skulls were worth 5 once the tier and the
 * original collection had taken their share. No part of that 60% existed.
 */
ok(strpos($panel, "\$disc['capped']") !== false,
   'the itemised discount shows raw contributions that the cap eats, so a big holder is '
 . 'quoted a percentage nothing in the maths ever produces');
/* And the raw total is not named either: "these come to 80%, capped at 25%"
   reads as being denied 55 points. */
ok(strpos($panel, "\$disc['raw']") === false,
   'the raw total is shown next to the capped one, which turns the most generous '
 . 'outcome on the platform into a takeaway');
ok(strpos($panel, 'dhcpoll_viewer_discount(') !== false,
   'somebody who is Inner Circle with Diamond Skulls prices a different thing from '
 . 'somebody paying list, and hiding that collects both answers in one column');

/*
 * A SWITCH YOU CANNOT SEE BEHIND IS A SWITCH YOU PRESS NERVOUSLY. Turning the
 * poll on and finding out what it looks like were the same irreversible
 * action, on something that appears on every DHC page at once.
 */
$adm2 = (string) @file_get_contents(__DIR__ . '/admin-dhc-poll.php');
ok(strpos($adm2, 'dhc_poll_panel($conn') !== false && strpos($adm2, ', true)') !== false,
   'there is no way to see the poll before publishing it to everybody');
ok(strpos($panel, '$preview') !== false && strpos($panel, "box.dataset.preview === '1'") !== false,
   'the preview records answers, so checking it over makes the reviewer one of its votes');

/*
 * A FAILED VOTE MUST SAY SO. It used to do nothing at all -- no message, no
 * change, the button simply stopping -- which collects a biased sample and
 * looks broken while doing it.
 */
ok(strpos($panel, "d.error || 'That did not save") !== false,
   'a vote that fails is silent, so the answer is dropped and the person cannot tell');
/* And the thanks line must not promise a route that does not exist. */
ok(strpos($panel, 'Open this again any time') === false,
   'the thanks line promises they can reopen it, and the panel never renders again');
ok(strpos($panel, 'dhcpoll-again') !== false,
   'there is no way to change an answer, though the vote is an upsert precisely so a '
 . 'first instinct is not the measurement');

echo "\nnobody can stuff it\n";
/* The range IS the validation now: a slider is markup and anybody can post
   whatever they like past it. */
ok(strpos(body($lib, 'dhcpoll_vote'), "preg_match('/^\\d{1,4}\$/'") !== false
   && strpos(body($lib, 'dhcpoll_vote'), "\$n > (int) \$poll['max']") !== false,
   'the answer is not checked against the range, so any number lands in the median');
ok(strpos(body($lib, 'dhcpoll_vote'), "\$choice = (string) \$n;") !== false,
   '"07" and "7" are stored as two different answers');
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
/*
 * "NOT NOW" IS A SNOOZE. Somebody closing this is usually mid-something, not
 * refusing, and a permanent hide trades their answer for their convenience
 * once. Answering is what ends it, and that is decided on the server.
 */
ok(strpos($panel, 'SNOOZE_MS') !== false && strpos($panel, 'Date.now() + SNOOZE_MS') !== false,
   'dismissing the poll hides it for ever, so anyone who was simply busy is never asked '
 . 'again');
ok(strpos($panel, "dhcpoll_answer(\$conn, \$poll['slug'], \$userId) !== '') return;") !== false,
   'the panel keeps rendering for people who have already answered, which is clutter they '
 . 'cannot get rid of');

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
