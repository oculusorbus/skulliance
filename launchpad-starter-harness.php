<?php
/**
 * launchpad-starter-harness.php -- a new account meets six things, not
 * thirty-eight.
 *
 * REPORTED, at length, by somebody on their first evening: "There are WAY
 * too many things to choose from in here!", "I can't find the staking.
 * There are 20 boxes to click! I have no idea what any of them do?", and
 * after connecting a wallet, "now there's a million things to choose from?".
 *
 * WHAT THE TRANSCRIPT ACTUALLY SHOWS is that the answer existed and the page
 * did not have it: he was handed a SEQUENCE by hand -- missions, daily
 * reward, realm, fighter, then a light game -- and followed it happily. That
 * sequence is $lp_starter.
 *
 * THE FOUR WAYS THIS GOES WRONG:
 *
 *   1. It trims the page for an established player. Thirty-eight tiles
 *      vanishing for somebody who uses them is a far worse bug than the one
 *      it fixes.
 *   2. The starter list names a url the catalogue does not have, so the row
 *      silently renders short. A typo must fail here, not in front of a new
 *      member.
 *   3. There is no way out, or the way out is not remembered -- then it is a
 *      cage rather than a default.
 *   4. The admin preview writes something. Looking at the newcomer view
 *      would then spend the one-time wallet prompt on the admin's own
 *      account, so the real thing could never be seen again.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/realm-preview.php';
/* The catalogue is data plus two pure functions and pulls in nothing. */
require_once __DIR__ . '/lib/launchpad-catalogue.php';

echo "-- 1. the starter list is real --\n";
ok(isset($lp_starter) && is_array($lp_starter) && $lp_starter,
   'there is no starter list at all');
ok(count($lp_starter) >= 5 && count($lp_starter) <= 10,
   'the starter list is ' . count($lp_starter) . ' long -- the whole point is that it is '
 . 'short enough to read in one go');
/* The count is RENDERED, not written out. "Six things worth doing first" over
   nine tiles is the kind of wrong that survives for a year. */
$lps_blurb = (string)@file_get_contents(__DIR__ . '/launchpad.php');
ok(!preg_match('~>\s*(Six|Seven|Eight|Nine|Ten|\d+) things worth~i', $lps_blurb),
   'the starter blurb hardcodes a number, which will not match the list the day it changes');
$missing = lp_starter_missing($lp_sections, $lp_starter);
ok($missing === array(),
   'STARTER URLS THAT ARE NOT IN THE CATALOGUE: ' . implode(', ', $missing) . ' -- the row '
 . 'would render short and nothing would say why');
$tiles = lp_starter_items($lp_sections, $lp_starter);
ok(count($tiles) === count($lp_starter),
   'lp_starter_items() returned ' . count($tiles) . ' of ' . count($lp_starter) . ' tiles');
$urls = array_map(function ($t) { return $t[0]; }, $tiles);
ok($urls === array_values($lp_starter),
   'THE ORDER CAME FROM THE CATALOGUE, NOT THE LIST. The sequence is the feature: '
 . implode(' > ', $urls));
ok(in_array('missions.php', $lp_starter, true) && in_array('realms.php', $lp_starter, true)
   && in_array('dhcfighters.php', $lp_starter, true),
   'the three things he was actually told to do -- missions, realm, fighter -- are not all '
 . 'in the starter list');
foreach ($tiles as $t) {
	ok(isset($t[1], $t[2], $t[3]) && $t[2] !== '',
	   'a starter tile is missing its icon, name or blurb: ' . json_encode($t));
}

echo "\n-- 2. who gets the short page --\n";
$lps = harness_strip_comments((string)@file_get_contents(__DIR__ . '/launchpad.php'));
if (!preg_match('~(\$lp_short\s*=\s*\([^;]+;)~', $lps, $m)) {
	ok(false, 'the short-page decision could not be extracted');
} else {
	$src = $m[1];
	$decide = function ($preview, $todo, $showall) use ($src) {
		$lp_preview = $preview; $lp_todo = $todo; $lp_show_all = $showall;
		$lp_short = null; eval($src); return $lp_short;
	};
	ok($decide(false, array('a'), false) === true,
	   'a NEW account (Start Here still has rows) gets the full thirty-eight tiles');
	ok($decide(false, array(), false) === false,
	   'AN ESTABLISHED ACCOUNT GETS THE TRIMMED PAGE. Everything vanishing for somebody who '
	 . 'uses it is a worse bug than the one this fixes');
	ok($decide(false, array('a'), true) === false,
	   'pressing Show everything does not stick, so the short page is a cage');
	ok($decide(true, array(), false) === true,
	   'the admin preview does not force the short page, so there is nothing to evaluate');
}

echo "\n-- 3. the way out, and the way in --\n";
ok(strpos($lps, "launchpad.php?all=1") !== false, 'there is no Show everything link');
ok(preg_match('~isset\(\$_GET\[\x27all\x27\]\)\)?\s*\$_SESSION\[\x27lp_show_all\x27\] = 1;~', $lps),
   'Show everything is not remembered, so every page load drops them back to six tiles');
ok(preg_match('~\$lp_tile_total~', $lps),
   'the link does not say how much more there is, which is the one number that makes it '
 . 'worth pressing');
ok(strpos($lps, 'lp_starter_items($lp_sections, $lp_starter)') !== false,
   'the page does not build its starter row from the catalogue');

echo "\n-- 4. one renderer, not two --\n";
ok(is_file(__DIR__ . '/launchpad-tile.php'), 'the tile partial does not exist');
ok(substr_count($lps, "include __DIR__ . '/launchpad-tile.php'") === 2,
   'the two grids do not BOTH go through the tile partial, so the short page and the full '
 . 'page can drift -- and the one that drifts is the one new members see');
$tile = (string)@file_get_contents(__DIR__ . '/launchpad-tile.php');
ok(strpos($tile, 'lp-tile') !== false && strpos($tile, 'onerror') !== false,
   'the partial lost the tile markup or its art fallback');

echo "\n-- 5. the preview is admin-only and writes nothing --\n";
$sess1 = array('userData' => array('user_id' => 1));
$sess9 = array('userData' => array('user_id' => 9));
ok(sk_preview_requested(array('preview' => 'newcomer'), $sess1, 'newcomer') === true,
   'the admin cannot open the preview');
ok(sk_preview_requested(array('preview' => 'newcomer'), $sess9, 'newcomer') === false,
   'ANY SIGNED-IN PLAYER CAN FORCE THE NEWCOMER VIEW, which would tell an established '
 . 'member their account is empty');
ok(sk_preview_requested(array(), $sess1, 'newcomer') === false,
   'the preview fires without being asked for');
ok(preg_match('~\$lp_wallet_prompt && !\$lp_preview\) \$_SESSION\[\x27lp_wallet_seen\x27\] = 1;~', $lps),
   'THE PREVIEW SPENDS THE ADMIN\'S OWN ONE-TIME WALLET PROMPT. One look at the newcomer '
 . 'view and the real thing can never be seen again');
ok(preg_match('~\$lp_show_all = !\$lp_preview~', $lps),
   'a previous Show everything leaks into the preview, so it renders the full page and '
 . 'shows nothing of what a newcomer sees');
ok(strpos($lps, 'lp-preview') !== false,
   'the preview does not say it is a preview -- a page lying about who you are must never '
 . 'be mistaken for the real one');

echo "\n-- 6. it is reachable --\n";
$al = (string)@file_get_contents(__DIR__ . '/admin-lib.php');
ok(strpos($al, "launchpad.php?preview=newcomer") !== false,
   'the preview is not linked from the admin nav, so it may as well not exist');

echo "\n-- 7. the wallet control says what it is for --\n";
$hdr = (string)@file_get_contents(__DIR__ . '/header.php');
ok(preg_match('~id="wallet-nav-btn"[^>]*aria-label="[^"]*stake~i', $hdr),
   'the wallet icon has no accessible name mentioning staking -- "I can\'t find the '
 . 'staking" was literally unanswerable, the word appears nowhere');
ok(preg_match('~id="wallet-nav-btn"[^>]*title="[^"]*stake~i', $hdr),
   'hovering the icon does not mention staking either');

echo "\n-- 8. the strips sit above the art --\n";
/*
 * They rendered after the banner closed but still inside .lp-stage, where
 * the art is absolutely positioned across the whole box -- so a bordered
 * strip landed in the middle of a landscape. "They just feel odd in the
 * middle of the screen."
 */
$pos_bars  = strpos($lps_blurb, 'class="lp-bars"');
$pos_stage = strpos($lps_blurb, '<div class="lp-stage">');
ok($pos_bars !== false, 'there is no bar above the art');
ok($pos_bars !== false && $pos_stage !== false && $pos_bars < $pos_stage,
   'THE STRIPS ARE STILL INSIDE THE STAGE, so they render on top of the hero art '
 . 'instead of pushing it down');
ok(substr_count($lps_blurb, 'if ($lp_news || $lp_infil)') === 2,
   'the bar is not opened AND closed on the same condition, so an account with neither '
 . 'a news item nor an open Infiltration gets an empty box -- and .lp-bars + .lp-stage '
 . 'then cancels the stage bleed, leaving a gap under the navbar');
$pos_infil_calc = strpos($lps_blurb, '$lp_infil = infil_latest_open');
ok($pos_infil_calc !== false && $pos_infil_calc < $pos_bars,
   'the Infiltration lookup happens AFTER the bar decides whether to open, so the test '
 . 'reads an undefined variable and an Infiltration strip can never open the bar alone');
ok(preg_match('~\.lp-bars \+ \.lp-stage \{ margin-top: 0~', $lps_blurb),
   'the stage keeps its upward bleed under the bar, dragging the art up beneath the strips');
ok(preg_match('~\.lp-bars \{[^}]*padding: 0;~s', $lps_blurb),
   'THE BAR PADS ITS OWN BLEED BACK IN. .col1of3 is 20px and --lp-bleed is the same 20px, '
 . 'so bleeding out and padding in lands the strips exactly where they started -- inset '
 . 'from the art band below them for no reason, now that they are not sitting on it');
ok(preg_match('~max-width: 700px\)[^}]*\.lp-bars \{ padding-right~s', $lps_blurb),
   'THE BAR RUNS UNDER THE MOBILE BURGER. Below 700px #burger-icon is position:fixed top '
 . 'right, which is exactly where "All news" and "Reply" now sit');

echo "\n-- 9. the gutter, and the bleed that must match it --\n";
/*
 * "All the text on the mobile view of the launchpad hugs the side of the
 * screen way too closely. For the entire page." flexbox.css gives
 * `#row1 .col1of3` FOUR pixels of padding under 700px, which nineteen
 * pages share -- so this is scoped here rather than changed globally.
 *
 * AND THE BLEED HAS TO TRACK IT. The stage and the bar cancel the column's
 * padding to reach the edge of the page; cancel MORE than it and they hang
 * off the side and a phone gets a horizontal scrollbar.
 */
ok(preg_match('~#row1 \.col1of3\.lp-col \{ padding: (\d+)px~', $lps_blurb, $gm),
   'the Launchpad does not set its own mobile gutter, so it inherits the 4px that made '
 . 'every line of text hug the edge');
$gut = isset($gm[1]) ? (int)$gm[1] : 0;
ok($gut >= 12, "the mobile gutter is {$gut}px, which is still a hug rather than a margin");
ok(preg_match('~\.lp-col \{ --lp-bleed: (\d+)px~', $lps_blurb, $bm1),
   'the bleed is not declared on the column');
/* The LAST declaration in the file is the mobile one. */
preg_match_all('~\.lp-col \{ --lp-bleed: (\d+)px~', $lps_blurb, $all);
$mob = (int)end($all[1]);
ok($mob === $gut,
   "THE MOBILE BLEED ({$mob}px) DOES NOT MATCH THE MOBILE GUTTER ({$gut}px). They cancel "
 . 'each other to reach the page edge -- a mismatch hangs the art and the bar off the '
 . 'side and gives a phone a horizontal scrollbar');
ok(strpos($lps_blurb, 'var(--lp-bleed, 20px)') === false,
   'something still falls back to a hardcoded 20px bleed. The bars sit OUTSIDE .lp-stage '
 . 'now, so a fallback is what they would silently use on a phone -- 20px against a '
 . 'narrower column is overflow');
ok(preg_match('~class="col1of3 lp-col"~', $lps_blurb),
   'the column has no lp-col hook, so neither the gutter nor the bleed can be scoped to '
 . 'this page');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
