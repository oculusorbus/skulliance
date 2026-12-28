<?php
/**
 * dhcf-rotation-harness.php -- the trait categories rotate, and every day
 * every category is reachable.
 *
 * WHOSE IDEA. A player, van wink, in a discussion about Skull Racer: a
 * category tethered to one game is irredeemable to anybody who will not
 * play that game, and the answer is not to change the game for the people
 * who love it.
 *
 * THE ONE INVARIANT THAT MATTERS is COVERAGE: every category pays from at
 * least one game, every day. Lose that and "no game drops heads today" is
 * a worse bottleneck than the permanent one it replaced, because at least
 * the permanent one was predictable.
 *
 * This used to be checked as a PERMUTATION, which was the same thing only
 * while eight games faced eight categories. Sarcophagus made it nine, the
 * ninth game wraps onto a category a second time, and the permutation check
 * failed while naming a consequence that was not true -- it reported that
 * some category paid from no game on a day when all eight were covered. A
 * check that fails for the wrong reason teaches you to ignore it, so it now
 * asserts the thing it was always protecting, plus the two properties that
 * matter once a duplicate exists at all: the duplicate must move, and no
 * game may be shut out of a category for good.
 *
 * AND IT MUST BE THE SAME FOR EVERYONE. Seeded by the date, so the spread
 * can be announced, cannot be rerolled by reloading, and two players
 * comparing notes see the same thing.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/dhcfighters-config.php';

echo "-- 1. every category is covered, every day --\n";
$cats  = dhcf_rotating_categories();
$games = dhcf_rotating_games();
ok(count($games) >= count($cats),
   count($games) . ' rotating games against ' . count($cats) . ' categories -- fewer games '
 . 'than categories cannot cover them all, whatever the shuffle does');

/* 400 days, which is more than a year, so a seasonal bug cannot hide. */
$bad = array(); $pairs = array(); $reach = array();
for ($i = 0; $i < 400; $i++) {
	$day = date('Y-m-d', strtotime("2026-01-01 +$i day"));
	$rot = dhcf_rotation($day);
	$vals = array_values($rot);
	$miss = array_diff($cats, $vals);
	if ($miss && count($bad) < 3) $bad[] = $day . ': nothing pays ' . implode(',', $miss);
	/* Which games shared a category today, and which categories each game
	   has ever been able to pay. */
	$by = array();
	foreach ($rot as $k => $v) { $by[$v][] = $k; $reach[$k][$v] = 1; }
	foreach ($by as $v => $ks) {
		if (count($ks) > 1) { sort($ks); $pairs[implode('+', $ks)] = ($pairs[implode('+', $ks)] ?? 0) + 1; }
	}
}
ok(!$bad,
   'A DAY WHERE A CATEGORY PAYS FROM NO GAME AT ALL: ' . implode(' | ', $bad)
 . ' -- the bottleneck this whole rotation exists to remove');

/*
 * THE DUPLICATE MUST MOVE. Shuffling the categories against games held in
 * fixed sorted order put the wrap on the same index pair every single day:
 * the ninth game arrived and cryptconquest and skullswap paid the same
 * category 400 days out of 400. Nothing was uncovered, so the coverage
 * check above was silent, and one of the two was redundant forever.
 */
/*
 * A QUARTER OF THE DAYS, not a fixed count. This read `<= 40`, which was
 * calibrated when nine games produced exactly one colliding pair a day.
 * Sixteen games produce eight pairs a day out of 120 possible ones, so
 * the expected count per pair roughly trebled and an ordinary spread
 * tripped a check about a PINNED pair. Same stale-constant failure as the
 * counts in profile-harness and rewards-harness.
 *
 * The thing actually worth asserting does not depend on how many games
 * there are: a pair that shares a category on most days is married, and
 * one that shares on a minority of them is just the shuffle. The bug this
 * replaced sat at 400 of 400.
 */
$worst = $pairs ? max($pairs) : 0;
ok($worst <= 100,
   'ONE GROUP OF GAMES SHARES A CATEGORY ' . $worst . ' DAYS OUT OF 400 ('
 . ($pairs ? array_search($worst, $pairs) : 'none') . ', ' . round($worst / 4) . '% of days) '
 . '-- the wrap is pinned to a fixed group instead of moving, so those games are '
 . 'permanently redundant with each other');

/* And the same thing read from the other side: no game may be shut out. */
$thin = array();
foreach ($reach as $k => $cs) { if (count($cs) < count($cats)) $thin[] = $k . ' (' . count($cs) . ')'; }
ok(!$thin,
   'A GAME NEVER PAYS EVERY CATEGORY across 400 days: ' . implode(', ', $thin)
 . ' -- a player who only plays that game can never reach the categories it skips');

/*
 * AND NO CATEGORY IS EVER REACHABLE ONLY THROUGH A GATED GAME.
 *
 * Three entries carry 'gated' => true: Boss Battles needs an NFT, Realm
 * Raids needs a Realm and a trained army, DHC Arena costs three assembled
 * Fighters to enter. The flag is read by no code at all -- it was a design
 * note, and the design it noted was "these pay wildcards, so being unable
 * to play them costs you a bonus and never a slot".
 *
 * That reasoning is what nearly got lost when the rotation was widened.
 * Putting those three in alongside everything else looked harmless,
 * because every category had two or three sources a day and the coverage
 * check above stayed green -- but on 34 category-days out of 3200, about
 * one day a month, every source for a category was one of the three. A
 * player with no NFTs, no Realm and no Fighters could not reach that
 * category at all that day, which is the exact bottleneck this whole
 * rotation exists to remove, rebuilt in a form the old check could not
 * see.
 *
 * So the rule is asserted rather than remembered. Anything flagged gated
 * must stay out of the rotation, AND what remains has to cover all eight
 * on its own.
 */
$gated = array();
foreach ($GLOBALS['DHCF_GAMES'] as $gk => $gg) if (!empty($gg['gated'])) $gated[$gk] = true;
ok(count($gated) > 0, 'nothing is flagged gated any more, so the check below proves nothing');
/*
 * GATED GAMES ARE IN THE ROTATION NOW, and are allowed to be: the owner
 * wanted Boss Battles and DHC Arena to show what they pay today rather
 * than a '*'. What keeps that safe is WHEN they are dealt, not whether
 * they are dealt -- dhcf_rotation() assigns the on-demand games first
 * and round-robins them over the shuffled categories, so every category
 * leaves pass one with an ungated source and pass two can only add to
 * it. The check below is the one that matters, and it is now an
 * invariant of the algorithm rather than a property of today's spread.
 */
$open_only = array_values(array_diff($games, array_keys($gated)));
ok(count($open_only) >= count($cats),
   'only ' . count($open_only) . ' on-demand games for ' . count($cats) . ' categories '
 . '-- pass one cannot cover them all, so a gated game would end up the only source '
 . 'for one of them');
$ungated_bad = array();
for ($i = 0; $i < 400; $i++) {
	$day = date('Y-m-d', strtotime("2026-01-01 +$i day"));
	$free = array();
	foreach (dhcf_rotation($day) as $k => $v) if (empty($gated[$k])) $free[$v] = true;
	foreach ($cats as $c) {
		if (empty($free[$c]) && count($ungated_bad) < 3) $ungated_bad[] = $day . ': ' . $c;
	}
}
ok(!$ungated_bad,
   'A CATEGORY REACHABLE ONLY THROUGH GATED GAMES: ' . implode(' | ', $ungated_bad)
 . ' -- a player with no NFTs, no Realm and no Fighters cannot get it that day');

echo "\n-- 2. the same for everyone, and stable --\n";
ok(dhcf_rotation('2026-06-01') === dhcf_rotation('2026-06-01'),
   'two calls on the same date disagree, so the spread could be rerolled by reloading');
ok(dhcf_rotation('2026-06-01') !== dhcf_rotation('2026-06-02'),
   'consecutive days produce the same spread, so nothing actually rotates');
$seen = array();
for ($i = 0; $i < 60; $i++) $seen[] = json_encode(dhcf_rotation(date('Y-m-d', strtotime("2026-03-01 +$i day"))));
ok(count(array_unique($seen)) > 20,
   'only ' . count(array_unique($seen)) . ' distinct spreads in 60 days -- the shuffle is '
 . 'barely shuffling');

echo "\n-- 3. nothing global is disturbed --\n";
/*
 * Seeding mt_srand() to make this deterministic would make every other
 * random draw that day deterministic too -- trait rarity included, which
 * is drawn from weighted tables on the same request.
 */
/* COMMENT-STRIPPED. The library's own header explains that it does NOT
   seed the global generator, and naming the thing it avoids tripped the
   check looking for it -- the second time in this repo a check has matched
   the prose that justifies it. */
require_once __DIR__ . '/harness-strip.php';
$src = harness_strip_comments(file_get_contents(__DIR__ . '/lib/dhcf-rotation-lib.php'));
ok(strpos($src, 'mt_srand') === false && strpos($src, 'srand(') === false,
   'THE ROTATION SEEDS THE GLOBAL GENERATOR. Everything else drawing a random number in '
 . 'that request becomes predictable too, and trait rarity is drawn from a weighted table '
 . 'on exactly these requests');
mt_srand(12345);
$a = mt_rand();
mt_srand(12345);
dhcf_rotation('2026-07-04');
$b = mt_rand();
ok($a === $b, 'calling the rotation changed the global random sequence');

echo "\n-- 4. every category is reachable, and findable --\n";
foreach ($cats as $c) {
	$k = dhcf_game_for_category($c, '2026-05-05');
	ok($k !== '' && isset($GLOBALS['DHCF_GAMES'][$k]),
	   "no game pays '$c' on a sample day, so a player needing one has nowhere to go");
}
ok(dhcf_game_for_category('nonsense') === '', 'an unknown category invents a game');

echo "\n-- 5. wildcards do not rotate --\n";
ok(dhcf_category_for('dailystreak') === 'wildcard',
   'a WILDCARD source was dragged into the rotation -- it pays any category by design, '
 . 'and pinning it to one would quietly remove the floor that covers everybody while they '
 . 'wait for their category to come round');
$wild = 0;
foreach ($GLOBALS['DHCF_GAMES'] as $k => $g)
	if (($g['category'] ?? '') === 'wildcard' && dhcf_category_for($k) !== 'wildcard') $wild++;
ok($wild === 0, $wild . ' wildcard sources now pay a fixed category');
ok(dhcf_category_for('not_a_game') === 'wildcard',
   'an unknown source resolves to something other than wildcard, so a new game added '
 . 'without a category would silently pay a specific one');

echo "\n-- 6. it is actually used --\n";
$claim = file_get_contents(__DIR__ . '/ajax/dhc-claim-drop.php');
ok(strpos($claim, "dhcf_category_for(\$key)") !== false,
   'THE AWARD STILL USES THE STATIC CATEGORY. This is the ONE place a game trait is '
 . 'actually granted -- everything else is display, so nothing rotates until this line '
 . 'does');
ok(strpos($claim, "\$game['category']") === false,
   'the old static category is still read at the award site');
$page = file_get_contents(__DIR__ . '/dhcfighters.php');
ok(strpos($page, 'dhcf_category_for($gkey)') !== false,
   'the "where traits drop" list shows the permanent pairing, so it sends players at the '
 . 'wrong game every day');
ok(stripos($page, 'changes every day') !== false,
   'nothing on the page says the spread rotates -- a list that quietly pays something '
 . 'different each day reads as a bug the first time somebody notices');
/* ALIGNED TO THE PANEL. The heading and every row pad 12px horizontally;
   the note shipped with none and sat flush to the panel edge while
   everything around it was inset. Matched to the same gutter rather than
   to a number that looked right. */
preg_match('~\.dhcf-games h2\{[^}]*padding:\s*\d+px\s+(\d+)px~', $page, $hm);
preg_match('~\.dhcf-rot\{[^}]*padding:\s*\d+px\s+(\d+)px~', $page, $rm);
ok(isset($hm[1], $rm[1]) && $hm[1] === $rm[1],
   'the rotation note is inset ' . ($rm[1] ?? 'none') . ' against the panel heading\'s '
 . ($hm[1] ?? '?') . ' -- it sits flush to the edge while everything around it is '
 . 'indented');

echo "\n-- 7. the daily spread is readable from the menu --\n";
/*
 * The badge beside each game in the navbar and on the Launchpad tiles is
 * what people actually check. With the categories rotating it has to say
 * WHICH one, or you have to go to the Fighters page to find out.
 *
 * Icons were tried and dropped: seven of eight read at 12px and arms
 * defeated three attempts, and a set that is seven-eighths consistent is
 * worse than letters, because the odd one out is where the eye snags.
 */
$marks = array();
foreach (dhcf_rotating_categories() as $c) {
	$m = dhcf_cat_mark($c);
	ok($m !== '', "no mark for '$c', so that game's badge says nothing about what it pays");
	preg_match('~>([A-Z]+)<~', $m, $mm);
	$marks[$c] = isset($mm[1]) ? $mm[1] : '';
	ok(strlen($marks[$c]) >= 1 && strlen($marks[$c]) <= 2,
	   "the mark for '$c' is '" . $marks[$c] . "' -- more than two characters stops being a "
	 . 'mark and starts crowding the number beside it');
}
ok(count(array_unique($marks)) === count($marks),
   'TWO CATEGORIES SHARE A MARK: ' . json_encode($marks) . ' -- Head and Headgear both '
 . 'start with H, which is why one of them is two letters');
ok($marks['headgear'] === 'HG' && $marks['head'] === 'H',
   'the shorter word did not get the shorter mark');
ok(strpos(dhcf_cat_mark('head'), 'title="Head"') !== false,
   'the mark carries no tooltip -- a letter is a reminder to somebody who knows the set '
 . 'and nothing at all to somebody who does not');
ok(dhcf_cat_mark('nonsense') === '', 'an unknown category invents a mark');
ok(dhcf_cat_mark('wildcard') !== '' && strpos(dhcf_cat_mark('wildcard'), '*') !== false,
   'wildcard has no mark, or has a letter -- it is not one of the eight and a letter '
 . 'would read as a ninth category nobody can name');

$lib = file_get_contents(__DIR__ . '/dhcfighters-lib.php');
ok(strpos($lib, "'cat'  => dhcf_category_for(\$key)") !== false,
   'the badge data does not carry TODAY\'s category, so the mark cannot follow the '
 . 'rotation');
ok(strpos($lib, 'dhcf_cat_mark($cat)') !== false,
   'the badge does not render the mark, so none of this reaches the menu');
$hdr = file_get_contents(__DIR__ . '/header.php');
ok(strpos($hdr, '.dhcf-cat{') !== false, 'the mark has no style in the navbar');
ok(strpos($hdr, 'monospace') !== false,
   'the mark is not monospaced -- H, T and W at proportional widths make the numbers '
 . 'beside them jitter down a column of badges');
/*
 * AND IT HAS TO WIN. `.navbar span` in flexbox.css sets padding 14px 20px
 * on every span inside the menu -- two element-and-class selectors, which
 * outrank a single class, so a bare `.dhcf-cat` rule is present and
 * ignored. The drop count beside it carries its own `padding: 0` and the
 * note above that one calls it "the whole bug"; the mark shipped without
 * one. Measured on the live menu: a 46x37 box around a 9px letter,
 * clipped out of sight by the count's overflow:hidden, pushing the
 * dropdown 40px wider than its content needs.
 *
 * Both halves are checked -- scoped under .navbar so it outranks, and
 * actually zeroing the padding rather than merely existing.
 */
ok(preg_match('~\.navbar \.dhcf-cat\s*\{[^}]*padding:\s*0~', $hdr) === 1,
   'the mark\'s padding is not zeroed under .navbar, so `.navbar span` wins and every '
 . 'letter in the menu is a 46x37 box around a 9px glyph');

$lp = file_get_contents(__DIR__ . '/launchpad.php');
ok(strpos($lp, '.lp-tile-name .dhcf-cat') !== false,
   'the Launchpad tiles do not size the mark, so it renders at navbar size on a much '
 . 'bigger badge');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
