<?php
/* admin-harness.php — CLI only. No database, no network.
 *
 * admin-lib.php holds an AUTHORISATION boundary and the only enforcement
 * of the mission economy, so this runs the real file rather than a
 * description of it. Same reasoning as store-edit-harness.php: a test that
 * re-implements the rule it checks passes on the day the rule changes,
 * which is the day it needed to fail.
 *
 * THE TWO PAIRS THAT MUST NOT DRIFT, and the reason this file exists at
 * all: the panel computes a mission's art filename and its still-image
 * extension, and the GAME computes them again in missions-lib.php. If
 * those ever disagree, the panel previews one filename and the player's
 * browser asks for another -- a bug with no error anywhere. Both pairs are
 * asserted equal here against the real missions-lib.php.
 *
 * Usage: php admin-harness.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fail = 0;
function ok($c, $w) { global $fail; if (!$c) { $fail++; echo "  FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/admin-lib.php';

/* missions-lib.php includes nothing, but it does call db.php helpers at
   runtime; only the two pure naming functions are lifted. */
$ml = file_get_contents(__DIR__ . '/missions-lib.php');
function lift($src, $sig) {
	$at = strpos($src, $sig); if ($at === false) return '';
	$i = strpos($src, '{', $at); $d = 0;
	for ($j = $i; $j < strlen($src); $j++) {
		if ($src[$j] === '{') $d++;
		elseif ($src[$j] === '}') { $d--; if (!$d) return substr($src, $at, $j - $at + 1); }
	}
	return '';
}
eval(lift($ml, 'function mission_art_slug('));
eval(lift($ml, 'function mission_art_ext('));

echo "the panel and the game agree on names\n";
foreach (array("Ohh Meed's Bar", 'Enter The Galacticverse', 'Checkmate', 'Arrows of Fate') as $t) {
	ok(admin_mission_slug($t) === mission_art_slug($t),
	   "the panel would preview a different filename than the game asks for, on \"$t\"");
}
foreach (array('png','jpg','gif','mp4','mov') as $x) {
	ok(admin_art_ext($x) === mission_art_ext($x),
	   "the panel and the game disagree about the still image for a .$x mission");
}

echo "\nwho may use the panel\n";
$_SESSION = array();
ok(adminRights()['ok'] === false, 'a logged-out visitor is admitted');
$_SESSION['userData'] = array('user_id' => 2);
ok(adminRights()['ok'] === false, 'an ordinary member is admitted to a panel that creates projects');
$_SESSION['userData'] = array('user_id' => '1');
ok(adminRights()['ok'] === true, 'user 1 is locked out of their own panel');
ok(adminIsSuper() === true, 'adminIsSuper() disagrees with adminRights()');

echo "\na title that cannot be a filename is refused\n";
ok(admin_slug_problem(admin_mission_slug('Temple Gates')) === '', 'a perfectly ordinary title was refused');
ok(admin_slug_problem(admin_mission_slug("Ohh Meed's Bar")) === '', 'an apostrophe was refused; the slug strips those');
foreach (array('Deep: The Descent', 'Rock & Roll', 'Up/Down', 'Café Noir', 'What?') as $t) {
	ok(admin_slug_problem(admin_mission_slug($t)) !== '',
	   "\"$t\" was accepted -- that character goes straight into the art filename");
}
ok(admin_slug_problem('') !== '', 'an empty title was accepted');

echo "\nthe next mission continues the ladder the project already uses\n";
/* Flat 100s (14 live projects) -- level 11 costs 1100. */
$flat = array(200,300,400,500,600,700,800,900,1000);
ok(admin_next_cost($flat, 11) === 1100, 'a flat-100 project did not continue at 100 x level, got ' . admin_next_cost($flat, 11));
/* The wide spread (25 live projects) -- after 1500 comes 2000, not 1600. */
$wide = array(300,500,700,1000,1500);
ok(admin_next_cost($wide, 7) === 2000, 'a wide-spread project dropped off its own ladder, got ' . admin_next_cost($wide, 7));
/* A SHORTER wide project, where "next rung" and "continue by the last
   step" give DIFFERENT answers -- 1000 against 900. The five-rung fixture
   above cannot tell those apart, so on its own it passes with the ladder
   lookup deleted entirely. */
$wide4 = array(300, 500, 700);
ok(admin_next_cost($wide4, 5) === 1000,
   'a four-mission wide project did not take the next rung of the master ladder (1000), got ' . admin_next_cost($wide4, 5));
/* A brand-new project starts on flat 100s. */
ok(admin_next_cost(array(), 2) === 200, 'a new project did not start at 200');
/* Past the master sequence it must never go DOWN. */
$full = admin_wide_ladder();
$next = admin_next_cost($full, 11);
ok($next > end($full), "past the wide ladder the next cost was $next, which is not above " . end($full)
                     . ' -- a mission cheaper than the one below it');
ok($next % 100 === 0, 'the continued step is not a multiple of 100, so the duration stops being whole days');

echo "\nthe derived fields\n";
ok(admin_mission_duration(1500) === 15, 'duration is not cost / 100');
ok(admin_mission_reward(1000, 5, 0) === 1500, 'reward is not cost x (1 + level/10)');
ok(admin_mission_reward(1000, 5, 0) % 10 === 0, 'a reward came out off a multiple of ten');
/* The invariant the whole economy rests on. */
for ($L = 2; $L <= 12; $L++) {
	$c = 100 * $L; $r = admin_mission_reward($c, $L, 0);
	ok(abs(admin_mission_per_day($c, $r, admin_mission_duration($c)) - 10 * $L) < 1e-9,
	   "net per day at level $L is not 10 x level, which is the number the player is shown");
}
/* And with the cap on, the rate stops climbing but the cost does not. */
ok(admin_mission_reward(3000, 30, 10) === 6000, 'the multiplier cap is not being applied');
ok(admin_mission_per_day(3000, admin_mission_reward(3000, 30, 10), 30) === 100.0,
   'a capped mission does not settle at 100 a day');

echo "\nwhat the editor pre-fills\n";
$d = admin_mission_defaults($flat, 11, 0);
ok($d['cost'] === 1100 && $d['duration'] === 11 && $d['reward'] === 2310,
   'the defaults for the next mission are not self-consistent: ' . json_encode($d));
$d1 = admin_mission_defaults(array(), 1);
ok($d1['cost'] === 0 && $d1['reward'] === 10 && $d1['duration'] === 1,
   'level 1 is not defaulting to the free intro every project opens with');

echo "\nsaving a mission\n";
$good = array('title' => 'Temple Gates', 'level' => 5, 'cost' => 500, 'reward' => 750, 'duration' => 5);
ok(admin_validate_mission($good, array(), 0) === array(),
   'a correct mission was refused: ' . implode(' / ', admin_validate_mission($good, array(), 0)));
$bad = $good; $bad['duration'] = 7;
ok(count(admin_validate_mission($bad, array(), 0)) === 1, 'a duration that disagrees with the cost was accepted -- that is The Worm');
$bad = $good; $bad['reward'] = 600;
ok(count(admin_validate_mission($bad, array(), 0)) === 1, 'a hand-typed reward was accepted -- that is Trash Collection');
$bad = $good; $bad['cost'] = 550;
ok(admin_validate_mission($bad, array(), 0) !== array(), 'a cost that is not a multiple of 100 was accepted');
ok(admin_validate_mission($good, array(5), 0) !== array(), 'a duplicate level was accepted');
$l1 = array('title' => 'Intro', 'level' => 1, 'cost' => 200, 'reward' => 240, 'duration' => 2);
ok(admin_validate_mission($l1, array(), 0) !== array(), 'a level 1 that is not the free intro was accepted');

echo "\nand the ladder as a whole\n";
$ladder = array(1 => array('cost'=>0,'reward'=>10,'duration'=>1),
                2 => array('cost'=>200,'reward'=>240,'duration'=>2),
                3 => array('cost'=>300,'reward'=>390,'duration'=>3));
ok(admin_validate_ladder($ladder, 0) === array(),
   'a clean ladder was refused: ' . implode(' / ', admin_validate_ladder($ladder, 0)));
$gap = $ladder; unset($gap[2]);
ok(admin_validate_ladder($gap, 0) !== array(), 'a gap in the ladder was accepted; level 3 would be unreachable');
$no1 = $ladder; unset($no1[1]);
ok(admin_validate_ladder($no1, 0) !== array(), 'a project with no level 1 was accepted');

echo "\ncurrency is an icon filename\n";
ok(admin_currency_icon('DREAD') === 'icons/dread.png', 'the currency icon path does not match what the pages render');
ok(admin_currency_icon('$SCRIP') === 'icons/scrip.png', 'a leading $ is not stripped the way skulliance.php strips it');
ok(admin_currency_problem('DREAD', array('SCRIP','CARBON')) === '', 'an unused currency was refused');
/* Case-insensitive, because skullswap.php groups the board on LOWER(currency). */
ok(admin_currency_problem('dread', array('DREAD')) !== '',
   'a currency differing only in case was allowed -- both projects would share one icon and one Skull Swap tile');
ok(admin_currency_problem('A', array()) !== '', 'a one-character currency was accepted');
ok(admin_currency_problem('MY COIN', array()) !== '', 'a currency with a space was accepted; it becomes a filename');

echo "\nmission art arrives in pairs\n";
ok(admin_art_missing('png', array('png')) === array(), 'a complete png mission was told it was missing a file');
ok(admin_art_missing('mp4', array('mp4')) !== array(),
   'an mp4 with no paired .gif was accepted -- every <img> surface would show a broken tile');
ok(admin_art_missing('mp4', array('mp4','gif')) === array(), 'a complete mp4 pair was refused');
/* THE OTHER HALF OF THE PAIR. Testing only the missing gif passes even
   with the video requirement deleted, because the gif alone still trips
   it -- so the missing .mp4 has to be asked about separately. */
ok(admin_art_missing('mp4', array('gif')) !== array(),
   'an mp4 mission with only its still was accepted -- there would be no video to play');
ok(admin_art_missing('mov', array('mov')) !== array(),
   'mov was accepted; nothing on this host can read one and the game has no branch for it');
ok(!isset(admin_art_kinds()['mov']), 'mov is listed as a renderable format');
/* A REFUSAL THAT NAMES THE FIX. QuickTime is the one people actually
   try, because it is what a phone and a screen recorder produce, and
   "that is not an MP4" leaves them to work the rest out. */
$lib_raw = file_get_contents(__DIR__ . '/admin-lib.php');
/* Matched with \s* because the map is column-aligned -- a literal
   "'image/webp' =>" misses it by two spaces, which is the third time an
   assertion in this file has been wrong about whitespace rather than
   the code being wrong. */
foreach (array('video/quicktime', 'image/webp', 'video/webm', 'image/svg+xml') as $m) {
	ok(preg_match("/'" . preg_quote($m, '/') . "'\s*=>/", $lib_raw) === 1,
	   "an upload of $m gets the generic \"not a PNG, JPG, GIF or MP4\" message instead of being told what to do");
}
ok(stripos($lib_raw, 'H.264') !== false,
   'nothing tells the operator which codec is safe, which is the actual fix');

echo "\nhow big an image may be\n";
/* THE ONE THAT TOOK THE SITE DOWN, 2026-10-05. A 5000x5000 mission
   upload against a flat 256MB Imagick limit: ImageMagick does not fail
   past its limit, it spills the pixel cache to disk and grinds, so the
   request never returned and every navigation behind it fell through
   the service worker's 20s timeout onto offline.html. */
$b5 = admin_image_budget(5000, 5000);
ok($b5['ok'] === true, 'a 5000x5000 upload is refused; it is large but legitimate and should be downscaled, not rejected');
/* 8 bytes a pixel is the Q16 pixel cache ALONE; a resize needs a working
   copy on top. Asserting only the cache size passes a flat 256MB limit,
   which is the exact configuration that hung -- so the bar is 12. */
ok($b5['mem'] >= 25000000 * 12,
   'a 25-megapixel image is given ' . round($b5['mem'] / 1048576) . 'MB. Its Q16 pixel cache alone is ~200MB '
 . 'and a resize needs a working copy, so ImageMagick would spill to disk and the request would hang '
 . 'rather than fail');

/* Small images must not be handed enormous limits either. */
$b1 = admin_image_budget(800, 600);
ok($b1['ok'] === true && $b1['mem'] <= 128 * 1048576,
   'a small image is given ' . round($b1['mem'] / 1048576) . 'MB, far more than it can use');

/* And something genuinely absurd is refused FROM THE HEADER, instantly,
   rather than accepted and ground through swap. */
foreach (array(array(6000, 6000), array(10000, 10000), array(20000, 2000)) as $d) {
	$b = admin_image_budget($d[0], $d[1]);
	ok($b['ok'] === false, "{$d[0]}x{$d[1]} was accepted; past the budget it cannot finish in a request");
	ok(strpos($b['why'], 'megapixel') !== false && preg_match('/\d/', $b['why']) === 1 || strlen($b['why']) > 40,
	   "{$d[0]}x{$d[1]} is refused without telling the operator the limit or what to do");
}
ok(admin_image_budget(0, 0)['ok'] === false, 'a file with no dimensions was accepted');
ok(admin_image_budget(-5, 100)['ok'] === false, 'a negative dimension was accepted');
/* The ceiling must bound even an in-budget image. */
ok(admin_image_budget(5500, 5450)['mem'] <= ADMIN_IMAGE_MAX_MEM * 1048576,
   'the memory grant ignores its own ceiling');

/* And the decision has to happen BEFORE the decode, or it saves nothing. */
$lib_b = preg_replace('!/\*.*?\*/!s', '', file_get_contents(__DIR__ . '/admin-lib.php'));
$wi    = strpos($lib_b, 'function admin_write_image');
$body  = substr($lib_b, $wi, 1800);
ok(strpos($body, 'getimagesize') !== false,
   'admin_write_image() does not read the header first, so an oversized image is only discovered after decoding it');
ok(strpos($body, 'admin_image_budget') < strpos($body, 'readImage'),
   'the budget is checked after readImage(), which is after the allocation that causes the hang');
ok(strpos($body, 'RESOURCETYPE_MEMORY, $budget') !== false,
   'the Imagick memory limit is a fixed number again rather than sized to the image');

echo "\nediting a mission's art: rename, replace, and leave no debt\n";
/* The plan is pure, so every shape of edit is exercised here with no
   filesystem -- which is the only honest way to test something that
   deletes somebody's artwork. */
function plan_is($got, $want_rename, $want_delete, $want_missing, $label) {
	$r = array_map(function($x){ return $x[0] . '>' . $x[1]; }, $got['rename']); sort($r);
	$d = $got['delete']; sort($d);
	$m = $got['missing']; sort($m);
	sort($want_rename); sort($want_delete); sort($want_missing);
	ok($r === $want_rename, "$label: renames were [" . implode(' ', $r) . '], expected [' . implode(' ', $want_rename) . ']');
	ok($d === $want_delete, "$label: deletes were [" . implode(' ', $d) . '], expected [' . implode(' ', $want_delete) . ']');
	ok($m === $want_missing, "$label: missing was [" . implode(' ', $m) . '], expected [' . implode(' ', $want_missing) . ']');
}

/* THE HEADLINE CASE: a retitle with nothing uploaded. The file follows
   the title; the operator should not have to find the art again. */
plan_is(admin_art_plan('old-name', 'new-name', 'png', array('png'), array(), array()),
        array('old-name.png>new-name.png'), array(), array(), 'retitle, png, no upload');

/* An mp4 retitle moves BOTH halves of the pair. */
plan_is(admin_art_plan('old-name', 'new-name', 'mp4', array('mp4', 'gif'), array(), array()),
        array('old-name.gif>new-name.gif', 'old-name.mp4>new-name.mp4'), array(), array(),
        'retitle, mp4 pair, no upload');

/* A retitle where the old art is incomplete must still refuse, not
   half-rename and save a row pointing at a missing video. */
plan_is(admin_art_plan('old-name', 'new-name', 'mp4', array('gif'), array(), array()),
        array('old-name.gif>new-name.gif'), array(), array('mp4'), 'retitle, mp4 missing its video');

/* REPLACING THE ART WITHOUT RETITLING: the upload wins, nothing moves,
   nothing is orphaned. */
plan_is(admin_art_plan('same', 'same', 'png', array('png'), array('png'), array('png')),
        array(), array(), array(), 'same title, new png over the old one');

/* CHANGING FORMAT is where the debt came from. png -> mp4 leaves a
   stale .png behind unless it is cleaned up. */
plan_is(admin_art_plan('same', 'same', 'mp4', array('png'), array('png'), array('mp4', 'gif')),
        array(), array('same.png'), array(), 'same title, png becomes an mp4 pair');

/* ...and the reverse: mp4 -> png must take BOTH old files with it. */
plan_is(admin_art_plan('same', 'same', 'png', array('mp4', 'gif'), array('mp4', 'gif'), array('png')),
        array(), array('same.gif', 'same.mp4'), array(), 'same title, mp4 pair becomes a png');

/* A retitle AND a format change at once: the old pair goes, the new
   file stands alone under the new name. */
plan_is(admin_art_plan('old-name', 'new-name', 'png', array('mp4', 'gif'), array(), array('png')),
        array(), array('old-name.gif', 'old-name.mp4'), array(), 'retitle and reformat together');

/* A retitle where an upload also arrives: the upload wins and the old
   file is cleaned up rather than renamed on top of it. */
plan_is(admin_art_plan('old-name', 'new-name', 'png', array('png'), array(), array('png')),
        array(), array('old-name.png'), array(), 'retitle with a replacement uploaded');

/* A new mission has no old slug and nothing to clean. */
plan_is(admin_art_plan('', 'brand-new', 'png', array(), array(), array('png')),
        array(), array(), array(), 'a brand new mission');
plan_is(admin_art_plan('', 'brand-new', 'mp4', array(), array(), array('mp4')),
        array(), array(), array('gif'), 'a brand new mp4 with no still');

/* THE ONE THAT WOULD LOSE ART: a rename's destination must never also
   be queued for deletion. */
$p = admin_art_plan('old-name', 'new-name', 'gif', array('gif', 'png'), array(), array());
$dests = array(); foreach ($p['rename'] as $r) $dests[] = $r[1];
foreach ($dests as $dst) ok(!in_array($dst, $p['delete'], true),
   "a file is renamed to $dst and then deleted, which loses the art");
ok(in_array('old-name.png', $p['delete'], true), 'the leftover old .png was not cleaned up');

/* An unknown format is refused before anything is planned. */
$bad = admin_art_plan('a', 'b', 'mov', array('mov'), array(), array());
ok($bad['missing'] === array('mov') && $bad['rename'] === array() && $bad['delete'] === array(),
   'an unsupported format produced a rename or a delete instead of a refusal');

echo "\nreordering a ladder\n";
/* Aeoniumsky's shape: a flat-100 project, level 1 free. */
function rowset($levels_costs) {
	$r = array(); $id = 100;
	foreach ($levels_costs as $lv => $cost) {
		$r[$id++] = array('level' => $lv, 'cost' => $cost,
		                  'reward' => $cost ? (int)(($cost * (10 + $lv)) / 10) : 10,
		                  'duration' => $cost ? (int)($cost / 100) : 1);
	}
	return $r;
}
$rows = rowset(array(1 => 0, 2 => 200, 3 => 300, 4 => 400));   // ids 100..103
$ids  = array_keys($rows);

/* THE PROPERTY THAT MAKES A DRAG SAFE: the rungs belong to the project,
   so the same costs exist before and after -- only the mapping moves. */
$rev = array_reverse($ids);
$out = admin_reorder_plan($rows, $rev, 0);
ok($out['errors'] === array(), 'a straight reversal was refused: ' . implode(' / ', $out['errors']));
$before = array(); foreach ($rows as $r) $before[] = (int)$r['cost']; sort($before);
$after  = array(); foreach ($out['plan'] as $p) $after[] = (int)$p['cost']; sort($after);
ok($before === $after,
   'reordering changed the set of costs on the ladder -- it must only change which mission sits on which rung');
$spend_before = array_sum($before); $spend_after = array_sum($after);
ok($spend_before === $spend_after, 'the project pays a different total after a reorder');

/* Level 1 is the free intro WHEREVER it lands. */
$first = $out['plan'][$rev[0]];
ok($first['level'] === 1 && $first['cost'] === 0 && $first['reward'] === 10 && $first['duration'] === 1,
   'the mission dragged to the top did not become the free intro');
/* ...and the old opener picks up rung 2 rather than staying free. */
$last = $out['plan'][$ids[0]];
ok($last['cost'] > 0, 'the old level-1 mission stayed free after being moved down');

/* Every row is contiguous, derived, and clean. */
$levels = array(); foreach ($out['plan'] as $p) $levels[] = $p['level'];
sort($levels);
ok($levels === range(1, count($rows)), 'the new levels are not contiguous from 1');
foreach ($out['plan'] as $id => $p) {
	if ($p['level'] === 1) continue;
	ok($p['reward'] === admin_mission_reward($p['cost'], $p['level'], 0), "row $id: reward is not derived from its new level");
	ok($p['duration'] === admin_mission_duration($p['cost']), "row $id: duration is not cost / 100");
	ok($p['reward'] % 10 === 0, "row $id: reward is off a multiple of ten");
}

/* A WIDE-SPREAD project keeps its own rungs rather than being flattened. */
$wide = rowset(array(1 => 0, 2 => 300, 3 => 500, 4 => 700, 5 => 1000, 6 => 1500));
$wout = admin_reorder_plan($wide, array_reverse(array_keys($wide)), 0);
$wcosts = array(); foreach ($wout['plan'] as $p) $wcosts[] = (int)$p['cost']; sort($wcosts);
ok($wcosts === array(0, 300, 500, 700, 1000, 1500),
   'a wide-spread project was flattened onto 100-steps by a reorder: ' . implode(',', $wcosts));

echo "\nand anything that is not a permutation is refused outright\n";
foreach (array(
	'a missing mission'   => array_slice($ids, 1),
	'a duplicate'         => array($ids[0], $ids[0], $ids[1], $ids[2]),
	'a stranger'          => array($ids[0], $ids[1], $ids[2], 999999),
	'nothing at all'      => array(),
) as $what => $bad) {
	$r = admin_reorder_plan($rows, $bad, 0);
	ok($r['errors'] !== array(), "$what was accepted as an order");
	ok($r['plan'] === array(), "$what produced a plan anyway -- a partial write is worse than a refusal");
}

echo "\nand up/down move exactly one place\n";
$up = admin_reorder_move($rows, $ids[2], 'up');
ok($up === array($ids[0], $ids[2], $ids[1], $ids[3]), 'up did not swap with the row above: ' . implode(',', $up));
$dn = admin_reorder_move($rows, $ids[0], 'down');
ok($dn === array($ids[1], $ids[0], $ids[2], $ids[3]), 'down did not swap with the row below');
ok(admin_reorder_move($rows, $ids[0], 'up') === $ids, 'up at the top of the ladder changed the order');
ok(admin_reorder_move($rows, $ids[3], 'down') === $ids, 'down at the bottom changed the order');
ok(admin_reorder_move($rows, 999999, 'up') === $ids, 'moving a mission that is not here changed the order');
/* Both paths end in the planner, so a move is always a valid permutation. */
ok(admin_reorder_plan($rows, admin_reorder_move($rows, $ids[2], 'up'), 0)['errors'] === array(),
   'the order produced by a move is not accepted by the planner');

/* ---------- the three pages ---------------------------------------- *
 *
 * They include db.php and emit a page, so these are textual -- but each
 * guards something that would be invisible if it broke.
 */
echo "\nthe panel pages\n";
$PAGES = array('admin-projects.php', 'admin-collections.php', 'admin-missions.php', 'admin-blockchains.php');
$src = array();
foreach ($PAGES as $f) {
	ok(is_file(__DIR__ . '/' . $f), "$f is missing");
	$src[$f] = is_file(__DIR__ . '/' . $f) ? preg_replace('!/\*.*?\*/!s', '', file_get_contents(__DIR__ . '/' . $f)) : '';
}

/* And the stylesheet keeps the override, in case one comes back. */
/*
 * AND THE EXEMPTIONS HAVE TO EARN IT. A name on that list skips every
 * rights and layout check in this file, so each one must actually be a
 * shared include: it may not render chrome, and at least one real admin
 * page must include it. Otherwise the list becomes the place a panel
 * goes to stop being checked.
 */
foreach (array('admin-lib.php', 'admin-css.php', 'admin-copy.php') as $inc) {
	$incSrc = @file_get_contents(__DIR__ . '/' . $inc);
	ok($incSrc !== false, "$inc is exempted from the admin page checks but does not exist");
	if ($incSrc === false) continue;
	/* CALLS it, in code -- not its own declaration in admin-lib.php, and
	   not the comment three lines above that declaration explaining what
	   it does. Both of those matched before the stripper went in; the
	   second is the same trap as every other bare search in this repo. */
	$incCode = harness_strip_comments($incSrc);
	$callsChrome = preg_match('/(?<!function )\badmin_chrome\s*\(/', $incCode) === 1;
	ok(!$callsChrome,
	   "$inc is exempted as a shared include but renders admin chrome, so it is a page and "
	 . 'must be checked like one');
	$usedBy = 0;
	foreach (glob(__DIR__ . '/admin-*.php') as $apf2) {
		if (basename($apf2) === $inc || substr(basename($apf2), -12) === '-harness.php') continue;
		if (strpos((string)file_get_contents($apf2), $inc) !== false) $usedBy++;
	}
	ok($usedBy > 0,
	   "$inc is exempted from the admin page checks and no admin page includes it, so it is "
	 . 'either dead or a panel hiding from the sweep');
}

$css_src = file_get_contents(__DIR__ . '/admin-css.php');
ok(preg_match('/\.adm section\s*\{[^}]*opacity:\s*1/', $css_src) === 1,
   'admin-css.php no longer forces .adm section back to opacity 1; a stray <section> would be invisible again');

/*
 * TABLES ON A PHONE.
 *
 * REPORTED with a screenshot: an admin table ran off the right edge and
 * the buttons in its last column were past it. Then: "that's most admin
 * pages actually."
 *
 * Every admin table carries min-width:620px, which is the right call for
 * a table of data and only works if the table scrolls in its OWN box --
 * and nine of the thirteen are not wrapped in .adm-tablewrap, so they
 * took the whole document sideways and the chrome went with them.
 */
ok(strpos($css_src, 'min-width:620px') !== false,
   'the min-width is gone, so admin tables now squeeze six columns into a phone and are '
 . 'unreadable rather than scrollable');
ok(preg_match('/@media \(max-width:620px\)\{[\s\S]{0,400}?\.adm-table\{display:block;overflow-x:auto/', $css_src) === 1,
   'an admin table that is not wrapped in .adm-tablewrap still drags the whole page '
 . 'sideways on a phone -- and only four of the thirteen are wrapped');
ok(strpos($css_src, '.adm{max-width:100%;overflow-x:hidden}') !== false,
   'the admin column can still be pushed wider than the screen by something inside it');
ok(strpos($css_src, '.adm-tablewrap::after') !== false,
   'there is no sign that a cut-off table scrolls, so on a phone -- where there is no '
 . 'scrollbar until you touch it -- it reads as a broken page');
ok(preg_match('/\.adm-table td:last-child,\.adm-table th:last-child\{white-space:nowrap\}/', $css_src) === 1,
   'the last column can wrap, so the action button in it folds into something unreadable '
 . 'at the one width where it is hardest to hit');

$lib_src = preg_replace('!/\*.*?\*/!s', '', file_get_contents(__DIR__ . '/admin-lib.php'));
ok(strpos($lib_src, "include __DIR__ . '/header.php'") === false,
   'admin-lib.php includes header.php from inside a function again -- that runs it in the function scope, '
 . 'with none of the globals it reads');

/* ---------------------------------------------------------------------------
 * EVERY ADMIN PAGE, not the four $PAGES happens to list.
 *
 * $PAGES is a hardcoded set written when there were four admin pages. Six
 * more have been added since and none of them were covered by the per-page
 * checks below -- which is how admin-monstrocity-boss.php shipped passing
 * admin_chrome('monstrocity'), lighting up the Monstrocity tab while you
 * were on Bosses, with nothing to catch it.
 *
 * Derived from the directory so a new page is covered the day it exists.
 * harness_strip_comments(), not the inline regex, because several of these
 * contain accept="image/*" and the naive stripper eats live code from the
 * slash-star in it.
 * ------------------------------------------------------------------------- */
$ALL_ADMIN = array();
foreach (glob(__DIR__ . '/admin-*.php') as $apf) {
	$bn = basename($apf);
	/* SHARED INCLUDES, NOT PANELS. These are pulled INTO admin pages and
	   have no layout, no chrome and no rights check of their own, because
	   the page including them already did all three. Named explicitly
	   rather than detected: "has no admin_require()" is exactly what a
	   real panel that forgot one looks like, so a property test here
	   would hide the thing this sweep exists to catch. Each one is proved
	   to be an include further down. */
	if (in_array($bn, array('admin-lib.php', 'admin-css.php', 'admin-copy.php'), true)) continue;
	/* A HARNESS IS NOT AN ADMIN PAGE. This excluded admin-harness.php by
	   name, which worked until a harness FOR an admin page was written
	   and matched the glob -- it was then told off for not opening the
	   admin layout, which is exactly what a CLI test file should not do.
	   Matched on the suffix so the next one cannot trip it either. */
	if (substr($bn, -12) === '-harness.php') continue;
	$ALL_ADMIN[$bn] = harness_strip_comments(file_get_contents($apf));
}
ok(count($ALL_ADMIN) >= 8,
   'only ' . count($ALL_ADMIN) . ' admin pages found; the sweep below is not covering the panel');

$tabsNow = admin_tabs();
/*
 * THE TWO BOSS TABS SIT TOGETHER, and this is the owner's call rather than
 * a tidying one: they are the only two tabs about bosses, and with Daily
 * Digest, Flyers and Nudges between them the eye had to cross three
 * unrelated tools to get from one to the other.
 *
 * ADJACENCY, NOT AN INDEX. Asserting "dhcbosses is seventh" breaks the day
 * anything is inserted above it and says nothing about what actually
 * matters, which is that the two are neighbours. The array IS the order for
 * BOTH the tab strip and header.php's dropdown, so one check covers both.
 */
$tabKeys = array_keys($tabsNow);
$bAt = array_search('bosses', $tabKeys, true);
$dAt = array_search('dhcbosses', $tabKeys, true);
ok($bAt !== false && $dAt !== false, 'a boss tab is missing from admin_tabs()');
ok($bAt !== false && $dAt !== false && $dAt === $bAt + 1,
   'DHC Bosses no longer sits next to Bosses: ' . implode(' / ', array_slice($tabKeys,
     max(0, (int)$bAt), 5)));
/*
 * TWO KINDS OF ADMIN FILE, AND ONLY ONE OF THEM DRAWS ANYTHING.
 *
 * admin-guild-refresh.php takes a POST, does one thing and redirects.
 * It has no layout to open and must not have one -- a chrome call in
 * front of a Location header is a page of markup where a redirect
 * should be. Swept in as a panel page it was told off for exactly the
 * thing that would be a bug if it did it.
 *
 * Told apart STRUCTURALLY rather than by a name list, so the next
 * action endpoint is classified the day it exists and a real panel
 * cannot opt out of the layout checks by being added to an array: an
 * endpoint is a file that redirects and never pulls in header.php.
 * The rights check below applies to both -- that is the half that
 * matters most on an endpoint, since nothing it does is visible.
 */
$isEndpoint = array();
foreach ($ALL_ADMIN as $apName => $apBody) {
	$redirects = (strpos($apBody, "header('Location:") !== false
	           || strpos($apBody, 'header("Location:') !== false);
	$draws     = (strpos($apBody, "header.php'") !== false
	           || strpos($apBody, 'header.php"') !== false);
	$isEndpoint[$apName] = ($redirects && !$draws);
}
ok(count(array_filter($isEndpoint)) < count($ALL_ADMIN),
   'every admin file now looks like a redirect endpoint, so the layout checks are testing nothing');

foreach ($ALL_ADMIN as $apName => $apBody) {
	ok(strpos($apBody, 'admin_require()') !== false,
	   "$apName does not call admin_require(), so its rights check is its own");
	if ($isEndpoint[$apName]) {
		/* An endpoint must do its work behind the gate, not before it. */
		$g = strpos($apBody, 'admin_require()');
		$l = strpos($apBody, 'Location:');
		ok($g !== false && $l !== false && $g < $l,
		   "$apName redirects before it checks rights");
		ok(strpos($apBody, 'admin_chrome(') === false,
		   "$apName is a redirect endpoint but opens the admin layout, so it renders a page instead");
		continue;
	}
	ok(strpos($apBody, 'admin_chrome(') !== false, "$apName does not open the admin layout");
	/*
	 * AND IT MUST HIGHLIGHT ITSELF. A page may legitimately borrow another's
	 * tab -- the art board is reached from Monstrocity and has no tab of its
	 * own -- so the rule is: the key must be a real tab, and when a tab
	 * points at THIS file, that must be the key it passes.
	 */
	/* [a-z0-9-]+, not [a-z]+. Tab keys are array indices and have always
	   been allowed digits and hyphens -- 'testimonial-ask' is one -- but
	   until now no key with either belonged to a page that reaches this
	   check, so the pattern encoded a convention that was never the rule
	   and reported a correct call as a malformed one. */
	if (preg_match("/admin_chrome\('([a-z0-9-]+)'\)/", $apBody, $cm)) {
		ok(isset($tabsNow[$cm[1]]), "$apName passes admin_chrome('{$cm[1]}'), which is not a tab");
		$ownTab = '';
		foreach ($tabsNow as $tk => $tv) if ($tv[0] === $apName) $ownTab = $tk;
		if ($ownTab !== '')
			ok($cm[1] === $ownTab,
			   "$apName has its own tab '$ownTab' but highlights '{$cm[1]}', so the nav says you "
			 . 'are somewhere you are not');
	} else {
		ok(false, "$apName calls admin_chrome() with something other than a plain tab key");
	}
}

foreach ($PAGES as $f) {
	$b = $src[$f];
	/* Drawn by admin_chrome(), re-checked before any write. A page that
	   gates once and then trusts itself is one early return from an
	   unguarded write. */
	ok(strpos($b, 'admin_require()') !== false, "$f does not call admin_require(), so its rights check is its own");
	ok(strpos($b, 'admin_chrome(') !== false, "$f does not open the admin layout");
	/* HEADER AT GLOBAL SCOPE. `include` inside a function body runs the
	   included file in THAT function's scope, and header.php reads $name
	   and $avatar_url which skulliance.php sets globally -- so including
	   it from inside admin_chrome() handed it an empty scope and rendered
	   the logged-out branch. The page must include it itself. */
	ok(preg_match("/^include 'header\\.php';/m", $b) === 1,
	   "$f does not include header.php at global scope");
	ok(strpos($b, 'adminIsSuper()') !== false, "$f never re-checks rights inside its write block");
	ok(strpos($b, "REQUEST_METHOD'] === 'POST'") !== false, "$f has no POST gate");
	/* THE LAYOUT BUG THAT MADE THE FIRST VERSION LOOK BROKEN. header.php
	   leaves a .container OPEN; opening a second one, or using the
	   .column class that does not exist in dist/flexbox.css, leaves the
	   content with no box. */
	ok(strpos($b, 'class="container"') === false,
	   "$f opens its own .container -- header.php already left one open and nesting them is what broke the layout");
	/* THE ONE THAT MADE THE WHOLE PANEL INVISIBLE. dist/flexbox.css has a
	   BARE ELEMENT rule -- `section { opacity: 0 }`, revealed by adding
	   .active from a scroll observer in skulliance.js. Admin pages do not
	   load that script, so a <section> here renders at full size with
	   nothing painted inside it: in the DOM, correctly laid out, and
	   completely invisible. No error, nothing in the console, and every
	   control in it unclickable because there is nothing to see. */
	ok(strpos($b, '<section') === false,
	   "$f uses a <section>, which dist/flexbox.css hides with opacity:0 until skulliance.js adds .active -- "
	 . 'these pages do not load it, so the content renders invisible');
	ok(strpos($b, 'class="column"') === false,
	   "$f uses .column, which does not exist in dist/flexbox.css (only .col1of2 and .col1of3 do)");
	/* A failed write must say so. mysqli_report is OFF platform-wide, so
	   query() returns false rather than throwing, and a silent redirect
	   back to the form looks exactly like success. */
	ok(strpos($b, '$conn->error') !== false, "$f redirects without ever checking whether the write succeeded");
}

/* THE WHOLE POINT of the missions page: the form displays reward and
   duration and must not SEND them, or a hand-edited field walks past the
   validator and recreates Trash Collection by hand. */
$mi = $src['admin-missions.php'];
ok(strpos($mi, "_POST['reward']") === false,
   'admin-missions.php reads reward from the POST; it has to be derived or the form can be edited');
ok(strpos($mi, "_POST['duration']") === false, 'admin-missions.php reads duration from the POST');
ok(preg_match('/\$duration\s*=\s*admin_mission_duration\(/', $mi) === 0,
   'the save handler calls admin_mission_duration() directly again');
/* DERIVED, but no longer by calling the raw helper here: both the form
   and the save path go through admin_mission_derive(), because calling
   the helpers directly is precisely what made level 1 unsaveable. The
   assertion is the property -- derived, not posted -- not the spelling. */
ok(preg_match('/\$d\s*=\s*admin_mission_derive\(/', $mi) === 1,
   'the mission reward and duration are not derived through admin_mission_derive()');
ok(preg_match('/\$reward\s*=\s*admin_mission_reward\(/', $mi) === 0,
   'the save handler calls admin_mission_reward() directly again -- that is the level-1 bug, '
 . 'where the form showed 10/1 and the POST computed 0/0');

ok(strpos($mi, 'admin_validate_mission(') !== false, 'the mission write does not call the validator');
/* EDITING ART: rename, replace, no debt. The order is the safety, so
   the harness pins the order and not just the calls. */
ok(strpos($mi, 'admin_art_plan(') !== false, 'the mission write does not plan its file changes');
ok(strpos($mi, 'admin_art_apply_renames(') !== false, 'a retitle no longer moves the art, so it asks for a re-upload');
ok(strpos($mi, 'admin_art_apply_deletes(') !== false, 'nothing cleans up, so images/missions/ gains an orphan per rename');
ok(strpos($mi, '$Q_before') !== false, 'the save does not read the row before editing it, so it cannot know the old filename');
/* DELETES AFTER THE WRITE. Before it, an edit that fails validation
   takes the artwork with it. */
$i_write  = strpos($mi, '$wrote =');
$i_delete = strpos($mi, 'admin_art_apply_deletes(');
$i_rename = strpos($mi, 'admin_art_apply_renames(');
ok($i_rename !== false && $i_write !== false && $i_rename < $i_write,
   'the renames happen after the row is written, so a failed rename leaves a row pointing at nothing');
ok($i_delete !== false && $i_write !== false && $i_delete > $i_write,
   'files are deleted BEFORE the row is written -- a save that fails validation would take the art with it');
/* And a failed write puts the renames back. */
ok(preg_match('/if \(!\$wrote\)\s*\{[^}]*admin_art_apply_renames/s', $mi) === 1,
   'a refused write leaves the files renamed for a title that was never saved');

/* REORDERING. Both routes must end in the planner, and the save must be
   scoped to the project -- a stray id in the posted order would
   otherwise renumber somebody else's ladder. */
ok(strpos($mi, 'admin_reorder_plan(') !== false, 'the reorder write does not go through the planner');
ok(strpos($mi, 'admin_reorder_move(') !== false, 'the up/down buttons do not go through the shared move helper');
ok(preg_match('/UPDATE quests SET level[^;]*AND project_id/s', $mi) === 1,
   'the reorder UPDATE is not scoped to the project; a stray id could renumber another ladder');
/* The mission-save block must not also run on a reorder post, or a drag
   would try to save a mission with no title. */
ok(strpos($mi, "!== 'reorder'") !== false,
   'the mission save does not stand down for a reorder post');
/* The up/down buttons are plain submits, so the ladder is reorderable
   with the script absent -- the lesson from the picker. */
ok(preg_match('/name="up_<\?php/', $mi) === 1 && preg_match('/name="down_<\?php/', $mi) === 1,
   'the up/down buttons are gone, leaving drag as the only way to reorder');
ok(strpos($mi, 'type="submit" name="up_') !== false,
   'the up button is not a real submit, so it needs JS to do anything');

$pr = $src['admin-projects.php'];
ok(strpos($pr, 'admin_currency_problem(') !== false, 'the project write does not check the currency is free');
/* A NEW project defaults its discord_id to the admin, because a blank one
   means nobody can edit that project's store listings. An EXISTING blank
   must be left alone -- substituting there reassigns the listings. */
ok(defined('ADMIN_DEFAULT_DISCORD') && ADMIN_DEFAULT_DISCORD !== '',
   'ADMIN_DEFAULT_DISCORD is not set, so a new project gets an unowned store');
ok(preg_match('/\$P \? \$P\[.discord_id.\] : ADMIN_DEFAULT_DISCORD/', $pr) === 1,
   'the Discord id is not defaulted for new projects only -- a ?? on the column would also overwrite '
 . 'an existing blank, which reassigns who can edit that project\'s store listings');
/* adm_accept_upload() lives in admin-lib.php now, shared by both
   uploading pages, so the type check is asserted there. */
$lib = file_get_contents(__DIR__ . '/admin-lib.php');
ok(strpos($lib, 'finfo_file') !== false,
   'uploads trust the browser-supplied type; this writes into a directory the server serves');
ok(strpos($lib, 'move_uploaded_file') !== false, 'uploads are not moved with move_uploaded_file()');
ok(strpos($pr, 'adm_accept_upload(') !== false, 'the project page never accepts an icon upload');

$co = $src['admin-collections.php'];
/* Greping for the NAME is not enough: putting `false &&` in front of the
   whole condition leaves the string in the file and the check dead. Tie
   it to the chain branch it guards. */
ok(preg_match('/\$chain === 3 &&[^;]*sol_base58_decode/s', $co) === 1,
   'the Solana branch no longer decodes the address -- base58 has no checksum, so a truncated one is still legal-looking');
ok(preg_match('/FROM collections WHERE policy/', $co) === 1,
   'the collections page does not check the on-chain id is unused; two rows would claim the same NFTs');

/* ---------- every chain the platform has, not three ----------------- *
 *
 * $CHAINS was a literal array(1 => Cardano, 2 => XRPL, 3 => Solana) and
 * `if (!isset($CHAINS[$chain]))` rejects everything else as "Unknown
 * chain" -- so this page could not register a Polygon or Robinhood Chain
 * collection AT ALL. It is read from the blockchains table now, which is
 * the same fix the Monstrocity admin made for the same stale list.
 *
 * DRIVEN, because a grep for the query cannot tell whether the page would
 * ACCEPT chain 5: the whole validation block is lifted and run against a
 * fake blockchains table.
 */
echo "\nthe collections page knows every chain\n";
$co3 = file_get_contents(__DIR__ . '/admin-collections.php');
$al3 = file_get_contents(__DIR__ . '/admin-lib.php');
ok(preg_match('/FROM blockchains/', $al3) === 1,
   'nothing reads the blockchains table, so the chain list is hardcoded somewhere and a '
 . 'new chain cannot be registered without editing a file');
/* The three survive as the FALLBACK, which is correct, so the needle has
   to be the unguarded assignment at the start of a line -- the fallback
   is preceded by `if (!$CHAINS) `. */
ok(preg_match('/^\\$CHAINS\\s*=\\s*array\\(1 =>/m', $co3) === 0,
   'the hardcoded three are back in the page as the primary list');

/*
 * DRIVEN THROUGH THE REAL FUNCTIONS, not through a copy of them.
 *
 * The first version of this section re-implemented the page's validation
 * here as ac_validate(), and FOUR mutations to admin-collections.php
 * passed: deleting the EVM chain read, deleting the address check,
 * deleting the lowercasing, and loosening the pattern. Every one of those
 * assertions was testing the harness's own copy. The decisions live in
 * admin-lib.php now and are called here exactly as the page calls them --
 * the same lesson the boss-collections harness records.
 */
/*
 * EXTENDS mysqli_result ON PURPOSE. adm_chains() guards with `$r
 * instanceof mysqli_result` -- which is right, because with
 * mysqli_report off a failed query returns false rather than throwing --
 * and a plain stub fails that test, so the library silently took its
 * fallback and five assertions here passed for the wrong reason. The
 * parent constructor is never called: only fetch_assoc() is used, and
 * loosening the library to suit the harness would be testing a weaker
 * guard than the one that ships.
 */
class AcRes extends mysqli_result {
	private $r; private $i = 0;
	public function __construct($r) { $this->r = $r; }
	public function fetch_assoc(): array|false|null { return $this->r[$this->i++] ?? null; }
}
class AcConn {
	public $chains = array();
	public function query($q) {
		if (strpos($q, 'SELECT id, name FROM blockchains') !== false)
			return $this->chains ? new AcRes($this->chains) : false;
		if (strpos($q, 'FROM blockchains') !== false) {
			$out = array();
			foreach ($this->chains as $c)
				if (in_array($c['slug'], array('polygon','robinhood','ethereum','base','arbitrum'), true))
					$out[] = array('id' => $c['id']);
			return $out ? new AcRes($out) : false;
		}
		return new AcRes(array());
	}
	public function real_escape_string($x) { return addslashes($x); }
}
/* The real table as it stands today. */
$ac_rows = array(
	array('id' => 1, 'name' => 'Cardano',         'slug' => 'cardano'),
	array('id' => 2, 'name' => 'XRP Ledger',      'slug' => 'xrpl'),
	array('id' => 3, 'name' => 'Solana',          'slug' => 'solana'),
	array('id' => 4, 'name' => 'Polygon',         'slug' => 'polygon'),
	array('id' => 5, 'name' => 'Robinhood Chain', 'slug' => 'robinhood'),
);
$acc = new AcConn(); $acc->chains = $ac_rows;
$PERPS = '0x09d540a877a1bd07e4808e54e9de33e634cd5119';

/* AcRes is not a mysqli_result, and adm_chains() tests for one, so the
   fake has to be accepted some other way -- it is not. Rather than
   loosen the library for the harness, the fake answers are fed in
   through the same shape the page sees: a result object. */
$CH = adm_chains($acc);
$EV = adm_evm_chains($acc);
ok(isset($CH[5]) && $CH[5] === 'Robinhood Chain',
   'Robinhood Chain is not in the chain dropdown, so there is no way to pick it');
ok(isset($CH[4]), 'Polygon is not in the chain dropdown either');
ok($EV === array(4, 5),
   'the EVM chains were not recognised from the table (' . implode(',', $EV) . ')');

$pol = $PERPS;
ok(!adm_chain_policy_errors($CH, $EV, 5, $pol),
   'the page refuses a Robinhood Chain collection outright: '
 . implode(' ', adm_chain_policy_errors($CH, $EV, 5, $pol)));

/* STORED LOWERCASE, or the duplicate check is a string comparison that
   two spellings of one contract both pass. */
$pol = '0x' . strtoupper(substr($PERPS, 2));
ok(!adm_chain_policy_errors($CH, $EV, 5, $pol) && $pol === $PERPS,
   'a checksummed or uppercase contract is stored as typed (' . $pol . '), so the same '
 . 'collection can be added twice');
/* And a Cardano policy is NOT lowercased by this -- chain 1 is not EVM,
   and 56 hex is already matched case-insensitively by the page. */
$pol = strtoupper(str_repeat('ab', 28));
adm_chain_policy_errors($CH, $EV, 1, $pol);
ok($pol === strtoupper(str_repeat('ab', 28)),
   'a Cardano policy was rewritten by the EVM branch');

/* AND IT STILL REFUSES RUBBISH in the EVM field. */
foreach (array('abc', substr($PERPS, 0, 20), str_repeat('a', 56), '',
               $PERPS . '00', '0x' . str_repeat('g', 40)) as $bad) {
	$pol = $bad;
	ok((bool)adm_chain_policy_errors($CH, $EV, 5, $pol),
	   'chain 5 accepted "' . $bad . '" as a contract address');
}
/* A chain that is not in the table is still unknown. */
$pol = $PERPS;
ok((bool)adm_chain_policy_errors($CH, $EV, 9, $pol), 'an unregistered chain id was accepted');

/*
 * A CHAIN THE FALLBACK DOES NOT KNOW, because array(4, 5) IS the right
 * answer for today's table -- so `$r = false` in adm_evm_chains() is an
 * equivalent mutant against the five rows above and survived. A sixth row
 * that the fallback cannot produce is what separates reading the table
 * from guessing it, which is the whole point of the change.
 */
$acc3 = new AcConn();
$acc3->chains = array_merge($ac_rows, array(
	array('id' => 7, 'name' => 'Base', 'slug' => 'base'),
	array('id' => 8, 'name' => 'Someone Else', 'slug' => 'notevm'),
));
ok(adm_evm_chains($acc3) === array(4, 5, 7),
   'a newly added EVM chain is not recognised (' . implode(',', adm_evm_chains($acc3))
 . ') -- the ids are coming from the fallback rather than the table, which is what '
 . 'needing a code edit per chain looks like');
$CH3 = adm_chains($acc3);
ok(isset($CH3[7]) && isset($CH3[8]) && count($CH3) === 7,
   'a newly added chain is missing from the dropdown');
$pol = $PERPS;
ok(!adm_chain_policy_errors($CH3, adm_evm_chains($acc3), 7, $pol),
   'a collection on a newly added EVM chain is refused');
/* A registered chain that is NOT EVM passes through here untouched --
   there is no contract shape to check and nothing to lowercase. The
   per-chain id rules for Cardano, XRPL and Solana stay in the page. */
$pol = 'MiXeDcAsE:2000';
ok(!adm_chain_policy_errors($CH3, adm_evm_chains($acc3), 8, $pol) && $pol === 'MiXeDcAsE:2000',
   'a non-EVM chain had its on-chain id rewritten or refused by the EVM branch');

/* The fallback keeps the page working when the table cannot be read. */
$acc2 = new AcConn();
ok(count(adm_chains($acc2)) === 3 && adm_evm_chains($acc2) === array(4, 5),
   'with blockchains unreadable the page has no chains at all rather than falling back');

/* THE PAGE HAS TO CALL IT. The checks above are about admin-lib.php; this
   is the one thing only the page can be wrong about. */
ok(preg_match('/adm_chain_policy_errors\(\$CHAINS, \$EVM_CHAINS, \$chain, \$policy\)/', $co3) === 1,
   'admin-collections.php does not run the chain and contract check, so every assertion '
 . 'above is about a function the page never calls');
ok(strpos($co3, 'adm_chains($conn)') !== false && strpos($co3, 'adm_evm_chains($conn)') !== false,
   'the page builds its chain lists some other way again');

/* ---------- the marketplace template ------------------------------- *
 *
 * The MARKETPLACE is per chain and now lives in blockchains; the
 * IDENTIFIER is per collection and stays on collections. Four live XRPL
 * collections have four different slugs, so the slug can never become a
 * chain setting -- these pin the split in both directions.
 */
echo "\nthe marketplace link\n";
$db = preg_replace('!/\*.*?\*/!s', '', file_get_contents(__DIR__ . '/db.php'));
ok(strpos($db, "'marketplace_url' => 1") !== false,
   "getChainSetting() does not whitelist marketplace_url, so the column reads as its default and is silently ignored");
ok(preg_match("/function collectionMarketUrl\(.*\\\$conn = null\)/", $db) === 1,
   'collectionMarketUrl() no longer accepts $conn, so it cannot consult the chain row');
ok(preg_match('/getChainSetting\(\$conn, \$bid, .marketplace_url./', $db) === 1,
   'collectionMarketUrl() never reads marketplace_url from the chain');
/* The template comes out of a database column, so a stray % in one must
   not reach sprintf -- same trap nftExplorerUrl() already documents. */
ok(strpos($db, 'str_replace(\'%s\', rawurlencode($id), $tpl)') !== false,
   'the marketplace template is interpolated with sprintf; a stray % in the column is a ValueError, '
 . 'which is a broken page rather than a broken link');
/* A template without its placeholder points every collection at one page. */
$bc = preg_replace('!/\*.*?\*/!s', '', file_get_contents(__DIR__ . '/admin-blockchains.php'));
ok(strpos($bc, "strpos(\$v, '%s') === false") !== false,
   'admin-blockchains.php accepts a template with no %s, which links every collection to the same page');
/* Asserted against the VISIBLE prose, not a comment -- $bc has comments
   stripped, and the point is that an admin reading the page is told
   where the slug lives, not that the source mentions it. */
$bc_flat = preg_replace('/\s+/', ' ', $bc);   // the prose wraps across lines in the source
ok(stripos($bc_flat, 'marketplace slug lives on the collection') !== false,
   'admin-blockchains.php does not tell the reader where a collection slug actually lives, '
 . 'which is exactly the confusion that prompted this split');
/* And the slug stays on the collection. */
$co2 = preg_replace('!/\*.*?\*/!s', '', file_get_contents(__DIR__ . '/admin-collections.php'));
ok(strpos($co2, 'name="marketplace_slug"') !== false,
   'the collection form lost its marketplace_slug field; four live XRPL collections have four different slugs');

/* The old tabbed page stays as a redirect rather than a 404. */
$old = file_get_contents(__DIR__ . '/admin.php');
ok(strpos($old, 'admin-projects.php') !== false && stripos($old, 'Location:') !== false,
   'admin.php no longer redirects, so an old bookmark 404s');

/* And the nav offers all of them.
 *
 * THROUGH admin_tabs(), NOT AS LITERAL MARKUP. This used to grep header.php
 * for each filename, which was right only while the dropdown was written out
 * by hand -- and that hand-written copy is exactly what went stale when a
 * page was added to admin_chrome()'s tab strip and not to the nav. The
 * dropdown is generated from admin_tabs() now, so the filenames are
 * deliberately absent from header.php and the thing to assert is that the
 * list drives the nav and still names every page. */
$hd = file_get_contents(__DIR__ . '/header.php');
/* The dropdown is grouped now, so it reads admin_tab_groups() -- the same
   list the tab strip reads, which is the property worth holding. */
ok(strpos($hd, 'foreach (admin_tab_groups() as $group => $tabs)') !== false,
   'the Admin dropdown is not generated from the grouped tab list');
ok(strpos($hd, "require_once __DIR__ . '/admin-lib.php';") !== false,
   'header.php does not load admin-lib.php, so the tab list is undefined in the nav');
require_once __DIR__ . '/admin-lib.php';

/* ---------------------------------------------------------------------------
 * THE PANEL IS GROUPED, AND THERE IS ONLY ONE LIST
 *
 * It reached twenty-eight tabs in a flat strip that wrapped onto two lines
 * with nothing saying which of them were the same kind of thing. The groups
 * are now the authority and admin_tabs() flattens them.
 *
 * THE NEAR MISS THIS GUARDS. The obvious shape was a flat array plus a map
 * of key => group, and that is a tab belonging to no group the first time
 * somebody adds one and forgets the other -- invisible, because the flat
 * strip would still show it. Here a tab cannot exist outside a group,
 * because the group is where it is written, and these assertions are what
 * stops that being quietly undone.
 */
/* ---------------------------------------------------------------------------
 * EVERY UPLOAD FORM DETECTS A DISCARDED POST
 *
 * REPORTED: adding missions for a new project, "the form keeps locking up
 * on submission" and the mission never appears. A POST over post_max_size
 * is discarded entirely before the script runs -- no $_POST, no $_FILES, no
 * error code anywhere, because $_FILES does not exist to carry one. The
 * page reads an empty form and reports whichever field it checks first, or,
 * on a page that checks nothing first, reports nothing at all: you press
 * Save and it sits there.
 *
 * .user.ini has named this failure since the theme uploader hit it, and
 * admin-monstrocity.php detected it. admin-missions.php did not -- which is
 * the whole reason the same cause read as a mystery on that page.
 *
 * SWEPT, not named. The next page that accepts a file is the one that will
 * forget, so the rule is "any admin page touching $_FILES".
 */
/*
 * A BUTTON THAT REFUSES STILL HAS TO REACT.
 *
 * REPORTED: "I hit add mission, the button doesn't even react. Nothing is
 * happening. There is no visual feedback." A submit the browser refuses is
 * SILENT -- title and description are required, and when Chrome cannot
 * focus the invalid control it blocks the submit, logs to a console nobody
 * has open on a phone, and draws nothing. Indistinguishable from a dead
 * page, which is exactly how it was read.
 */
/*
 * A FAILED RESIZE MUST NOT COST THE UPLOAD.
 *
 * The resize is an optimisation. It spent four rounds of this behaving
 * like a gate -- budget too small, then disk banned, then the clock too
 * tight, then CPU -- and every one of those refused the upload outright
 * on a host where the file would have rendered perfectly well unresized.
 * admin_write_image() already said as much for a host with NO Imagick:
 * "Still better than refusing: an unoptimised image renders."
 */
echo "\na resize that fails keeps the original\n";
ok(function_exists('admin_keep_original'), 'the fallback is gone; a failed resize refuses the upload again');
$ktmp = tempnam(sys_get_temp_dir(), 'adm');
file_put_contents($ktmp, str_repeat('x', 2048));
$kdst = sys_get_temp_dir() . '/adm-harness-kept.jpg';
@unlink($kdst);
$kres = admin_keep_original($ktmp, $kdst, 'time limit exceeded');
ok($kres === '', 'a failed resize still reports an error, so the mission cannot be saved');
ok(is_file($kdst) && filesize($kdst) === 2048, 'the original was not kept, so the art is missing');
ok(strpos(adm_image_note(), 'original size') !== false
   && strpos(adm_image_note(), 'time limit exceeded') !== false,
   'the reason is swallowed, so a silently unoptimised file looks like a clean save');
@unlink($ktmp); @unlink($kdst);
/* But a fallback that cannot write either is a real error -- that one
   must not be reported as success. */
ok(admin_keep_original('/nonexistent/src', '/nonexistent/dst', 'x') !== '',
   'a copy that fails is reported as a successful save');
adm_image_note('');
/* AND THE PATHS THAT ACTUALLY FAIL MUST USE IT. Testing the helper alone
   passed with admin_write_image()'s catch still returning a bare error --
   which is the exact path every one of these uploads took. */
$albody = harness_strip_comments((string) file_get_contents(__DIR__ . '/admin-lib.php'));
ok(preg_match('~catch \(Throwable \$ex\) \{[\s\S]{0,1400}?return admin_keep_original\(~', $albody) === 1,
   'admin_write_image() catches a failed resize and still refuses the upload');
ok(preg_match('~if \(\$ok\) return .{0,4};\s*return admin_keep_original\(~', $albody) === 1,
   'a write that returns false refuses the upload instead of keeping the original');
/* And the page has to SHOW it, as a warning rather than an error. */
$mis2 = harness_strip_comments((string) file_get_contents(__DIR__ . '/admin-missions.php'));
ok(strpos($mis2, "\$MSG['warn'][]") !== false && strpos($mis2, 'adm_image_note()') !== false,
   'admin-missions.php never surfaces the unoptimised note, so it is saved and nobody is told');

echo "\nthe mission form reacts to a press it refuses\n";
$mis = harness_strip_comments((string) file_get_contents(__DIR__ . '/admin-missions.php'));
ok(strpos($mis, "addEventListener('invalid'") !== false && strpos($mis, ', true)') !== false,
   'nothing listens for a refused field, so a blocked submit is still silent '
 . '(and `invalid` does not bubble, so it has to be captured)');
ok(strpos($mis, 'mission-blocked') !== false,
   'there is nowhere on the page to say why a save was refused');
ok(strpos($mis, "'Saving...'") !== false,
   'the button does not change on submit, so a slow upload looks like nothing happening');
/* The disable has to be deferred, or the browser drops the button from the
   POST -- and a named submit button then stops being submitted at all. */
ok(preg_match('~setTimeout\(function \(\) \{ btn\.disabled = true; \}, 0\);~', $mis) === 1,
   'the submit button is disabled synchronously, which removes it from the POST');

echo "\nevery admin upload form detects a discarded POST\n";
$uploaders = array();
foreach (glob(__DIR__ . '/admin-*.php') as $af) {
	$bn = basename($af);
	if ($bn === 'admin-lib.php') continue;          /* the helper, not a form */
	/* NOT $src -- this harness already holds its page sources in $src and
	   reusing the name here clobbered the lot, taking out a check four
	   hundred lines further down. */
	$upsrc = harness_strip_comments((string) file_get_contents($af));
	if (strpos($upsrc, '$_FILES') === false) continue;
	$uploaders[] = $bn;
	/* THE CALL, not the word. Checking for 'post_discarded' passed with the
	   call replaced by `$post_discarded = false;` -- the variable name
	   survived and the detection did not. */
	ok(preg_match('~(adm|monstrocity)_post_discarded\s*\(~', $upsrc) === 1,
	   "$bn accepts an upload but never calls the discarded-POST detector, so an "
	 . 'oversized form fails in silence');
}
ok(count($uploaders) >= 3,
   'only ' . count($uploaders) . ' upload pages found; the sweep is reading nothing');

/* ONE IMPLEMENTATION. It lived in monstrocity-themes-lib.php, which is why
   a missions page could not reach it without pulling in a games library. */
require_once __DIR__ . '/admin-lib.php';
ok(function_exists('adm_post_discarded'), 'the shared detector is gone');
ok(adm_post_discarded('POST', array(), 2500000) === true,
   'a discarded POST is not detected');
ok(adm_post_discarded('POST', array('title' => 'x'), 900) === false,
   'an ordinary POST is reported as discarded, which would block every save');
ok(adm_post_discarded('POST', array(), 0) === false,
   'a genuinely empty POST with no body is reported as discarded');
ok(adm_post_discarded('GET', array(), 500) === false, 'a GET is reported as discarded');
$mon = harness_strip_comments((string) file_get_contents(__DIR__ . '/monstrocity-themes-lib.php'));
ok(strpos($mon, 'adm_post_discarded(') !== false,
   'monstrocity-themes-lib.php carries a second copy of the detector again');
/* The message has to name BOTH limits and what was sent: they are different
   numbers and which one was hit decides what you do about it. */
$msg = adm_post_discarded_message(2500000, 'mission image');
ok(strpos($msg, '2.4MB') !== false && strpos($msg, 'post_max_size') === false
   && strpos($msg, (string) ini_get('post_max_size')) !== false
   && strpos($msg, (string) ini_get('upload_max_filesize')) !== false,
   'the message does not report what was sent and both real limits: ' . $msg);

echo "\nthe admin panel is grouped, from one list\n";
$groups = admin_tab_groups();
$flat   = admin_tabs();
ok(count($groups) >= 4, 'the panel is no longer grouped, or has collapsed to one group');
$fromGroups = array();
foreach ($groups as $gname => $gtabs) {
	ok($gname !== '' && count($gtabs) > 0, "the '$gname' group is empty, so it draws a heading over nothing");
	foreach ($gtabs as $k => $t) {
		ok(!isset($fromGroups[$k]), "the tab '$k' is in more than one group");
		$fromGroups[$k] = $t;
	}
}
/* FLATTENED, NOT COPIED. If admin_tabs() ever becomes a second hand-written
   list again this is what catches it, and it catches it on the first tab
   that exists in only one of the two. */
ok($fromGroups == $flat,
   'admin_tabs() is not the groups flattened; a tab exists in one and not the other: '
   . implode(', ', array_keys(array_merge(
       array_diff_key($fromGroups, $flat), array_diff_key($flat, $fromGroups)))));
ok(count($flat) === count($fromGroups),
   'flattening the groups loses or duplicates a tab -- two groups share a key');
/* AND BOTH RENDERERS WALK THE GROUPS. Either one left on the flat list is a
   nav that silently stops being grouped in one of the two places it shows. */
$lib = file_get_contents(__DIR__ . '/admin-lib.php');
ok(preg_match('~function admin_chrome\([^)]*\)\s*\{[\s\S]{0,900}admin_tab_groups\(\)~', $lib) === 1,
   'the tab strip no longer walks the groups, so the panel is flat again');
$navPages = array();
foreach (admin_tabs() as $t) $navPages[] = $t[0];
foreach ($PAGES as $f) ok(in_array($f, $navPages, true), "the admin menu no longer offers $f");
/* AND EVERY TAB POINTS AT A FILE THAT EXISTS. $PAGES is only the four pages
   with write paths; the read-only builders (flyers, digest, the avatar wall)
   are deliberately not in it, so nothing checked their filenames at all -- a
   typo in admin_tabs() is a menu item that 404s and no test would notice. */
foreach (admin_tabs() as $key => $t) {
	/* THE PATH, NOT THE WHOLE TARGET. A tab may legitimately carry a
	   query string -- 'onboarding' points at realms.php?preview=newcomer,
	   which is Realms drawn the way a newcomer sees it -- and is_file()
	   on the whole string says it does not exist. That failure has been
	   standing since the tab was added, which is exactly how a real typo
	   would have gone unnoticed in the noise. */
	$tabPath = parse_url($t[0], PHP_URL_PATH);
	ok(is_file(__DIR__ . '/' . $tabPath),
	   "the admin tab '$key' points at {$t[0]}, which does not exist");
}

/* ---------------------------------------------------------------------------
 * THE AVATAR WALL (admin-collage.php)
 *
 * Read-only like the digest and the flyer builder, so the write-path checks
 * above do not apply. What it CAN get silently wrong is the canvas.
 * ------------------------------------------------------------------------- */
$cgSrc = file_get_contents(__DIR__ . '/admin-collage.php');
/* BOTH comment styles. Stripping only /* *\/ left "// admin_require();" in
   the source, so a commented-out gate still satisfied a strpos for it -- the
   mutation that removes the admin check passed. */
$cgNo  = preg_replace('!/\*.*?\*/!s', '', $cgSrc);
$cgNo  = preg_replace('~(?<![:/])//[^\n]*~', '', $cgNo);

/* crossOrigin AFTER src is ignored: the images still draw, the canvas is
   silently tainted, and the only symptom is toDataURL() throwing once all 399
   have loaded -- the worst possible place to discover it. Asserted by ORDER,
   because both lines being present is exactly the broken version. */
/*
 * ROUND OR SQUARE, AND THE DEFAULT IS ROUND.
 *
 * Discord's CDN serves the original SQUARE image; the circles are
 * border-radius in Discord's own client, and this wall was clipping
 * every tile to one. That throws away the corners of art somebody
 * chose, which for pixel and framed pieces is most of the picture.
 * The clip has to be conditional, and it has to still exist -- the
 * wall has always looked round and that stays the default.
 */
ok(strpos($cgNo, "\$cg_square") !== false, 'the avatar wall has no square option');
ok(strpos($cgNo, 'name="square"') !== false, 'the square option has no control to set it');
ok(strpos($cgNo, 'var SQUARE') !== false, 'the square option never reaches the canvas');
ok(preg_match('~if \(SQUARE\)\s*\{\s*c\.drawImage~s', $cgNo) === 1,
   'square still goes through the circular clip');
ok(preg_match('~\} else \{[^}]*c\.arc\(~s', $cgNo) === 1,
   'the circular clip is gone, so round is no longer available');
ok(strpos($cgNo, "!empty(\$_GET['square'])") !== false,
   'the square option is not read from the query string, so the form cannot set it');

$xo = strpos($cgNo, "im.crossOrigin = 'anonymous'");
$sr = strpos($cgNo, 'im.src = src');
ok($xo !== false && $sr !== false && $xo < $sr,
   'crossOrigin is set after src (or missing), so the canvas taints and the export fails '
 . 'only after every avatar has loaded');
/* ORDER, not presence: try { ... toDataURL ... } catch. Checking that the
   words "toDataURL" and "catch" both appear passes when the try has been
   removed and the catch left dangling. */
$tTry = strpos($cgNo, 'try {');
$tUrl = strpos($cgNo, 'canvas.toBlob');
$tCat = strpos($cgNo, 'catch (e)');
ok($tTry !== false && $tUrl !== false && $tCat !== false && $tTry < $tUrl && $tUrl < $tCat,
   'the export is not wrapped in try/catch, so a tainted canvas throws with no '
 . 'explanation after every avatar has loaded');
/* A wall this size base64s to tens of megabytes, and a data URL puts every
   one of them in an href attribute. The blob must also be revoked before a
   redraw replaces it, or repeated draws leak the whole PNG each time. */
ok(strpos($cgNo, 'canvas.toDataURL') === false,
   'the avatar wall exports as a data URL, which at this size means a '
 . 'multi-megabyte href attribute');
ok(strpos($cgNo, 'revokeObjectURL') !== false,
   'the previous blob is never revoked, so every redraw leaks a full-size PNG');

/* ---------------------------------------------------------------------------
 * A DOWNLOAD IS NOT A NAVIGATION (header.php)
 *
 * Tested here rather than in a header harness because the two pages that own
 * a download link are both admin pages, and this is where they are covered.
 *
 * THE BUG: header.php intercepts link clicks to show the full-screen loader.
 * Its "is this internal" test reads "anything without an http:// prefix is
 * internal", so a data: URL qualified. It called preventDefault() -- killing
 * the download -- and then set location.href to the data URL, which Chrome
 * refuses to navigate to at the top level, and refuses SILENTLY. So nothing
 * was requested, no page load ever arrived to dismiss the loader, and nine
 * seconds later it reported that the connection was stuck. Reported on the
 * avatar wall; admin-flyers.php had it too and had simply never been tried.
 * ------------------------------------------------------------------------- */
$hdSrc = file_get_contents(__DIR__ . '/header.php');
$hdNo  = preg_replace('!/\*.*?\*/!s', '', $hdSrc);
$hdNo  = preg_replace('~(?<![:/])//[^\n]*~', '', $hdNo);
/* ORDER: the bail-out is worthless after preventDefault() has already
   cancelled the save. Presence alone passes the broken arrangement. */
$hDl  = strpos($hdNo, "a.hasAttribute('download')");
$hPd  = strpos($hdNo, 'e.preventDefault()');
ok($hDl !== false && $hPd !== false && $hDl < $hPd,
   'the nav loader does not let <a download> through before preventDefault(), so '
 . 'clicking a download cancels it and hangs the loader for nine seconds');
/* data:, blob:, mailto:, tel: -- every scheme that is not a page. Order
   again, for the same reason: bailing out after preventDefault() is too
   late to be a bail-out. */
$hSc = strpos($hdNo, '!/^https?:/i.test(href)');
ok($hSc !== false && $hPd !== false && $hSc < $hPd,
   'the nav loader still treats every non-http scheme (data:, blob:, mailto:, tel:) '
 . 'as an internal page load');
/* Both download pages must actually carry the attribute the exemption keys
   on, or the fix above protects nothing. */
foreach (array('admin-collage.php', 'admin-flyers.php') as $dlPage) {
	$ds = file_get_contents(__DIR__ . '/' . $dlPage);
	ok(preg_match('/\bdownload\s*=/', $ds) === 1 || strpos($ds, 'a.download') !== false,
	   $dlPage . ' has no download attribute, so the nav-loader exemption does not apply to it');
}
/* It draws avatars through the shared builder, so an animated hash is .gif
   and a row that cannot make a URL gets the placeholder. */
ok(strpos($cgNo, 'avatar_url(') !== false,
   'the avatar wall hand-builds its URLs instead of calling avatar_url()');
ok(strpos($cgNo, 'admin_require();') !== false,
   'the avatar wall is not gated to the admin');
/* Zero matching accounts must not reach the grid maths: ceil(sqrt(0)) is 0
   and the modulo divides by it. TWO guards, because there are two ways to
   arrive at zero tiles: no rows matched, or every row's avatar 404'd. */
ok(strpos($cgNo, 'if (!n)') !== false,
   'an empty result reaches the grid arithmetic, where cols is 0 and i % cols divides by zero');
ok(strpos($cgNo, 'if (!kept.length)') !== false,
   'a wall where every avatar failed to load reaches the grid arithmetic with zero tiles');

/*
 * "If they won't render, leave them out."
 *
 * A dead avatar hash is a well-formed URL on a row that looks fine, so the
 * only way to know a tile will draw is to have loaded it. That makes the
 * ORDER the property: every image resolves, THEN the canvas is sized. The
 * first version sized from USERS.length and substituted icons/skull.png for
 * each failure, which filled about a third of the wall with placeholders.
 *
 * Asserted by order rather than presence because the broken version contains
 * all the same tokens -- it just runs them the other way round, and sizing a
 * canvas for 399 tiles when 260 will draw leaves blank rows at the bottom.
 */
$cgLoad = strpos($cgNo, 'Promise.all(USERS.map');
$cgSize = strpos($cgNo, 'canvas.width =');
ok($cgLoad !== false && $cgSize !== false && $cgLoad < $cgSize,
   'the canvas is sized before the avatars have loaded, so tiles that never render '
 . 'still reserve their square and the wall ends in blank rows');
/* The grid must derive from the kept count. Matching "Math.sqrt(" alone
   passes the version that squares USERS.length. */
ok(preg_match('/cols\s*=\s*Math\.ceil\(Math\.sqrt\(m\)\)/', $cgNo) === 1,
   'the grid is not sized from the number of avatars that actually loaded');
/* The substitution itself must be gone, not merely unreachable. */
ok(strpos($cgNo, 'SKULL') === false,
   'the avatar wall can still fall back to the skull placeholder, which the owner '
 . 'asked to have left out entirely');
/* And no-hash rows -- whose placeholder URL loads perfectly well, so the
   canvas cannot drop them -- must be excluded in SQL instead. */
ok(preg_match('/\$where\s*=\s*array\([^)]*avatar\s*<>\s*\x27\x27/', $cgNo) === 1,
   'accounts with no avatar hash are not excluded in SQL, so they draw as skulls '
 . 'that no client-side check can catch');
ok(preg_match('/user_id\'\]\s*===?\s*1/', $hd) === 1, 'the Admin nav is not gated to user 1');

/* ---------------------------------------------------------------------------
 * THE STORE SUBMISSION HANDLER MUST NOT EAT OTHER FORMS
 *
 * skulliance.php is included by every page, and its store-item handler used
 * to engage on `isset($_POST['name'])` ALONE. Any form anywhere with a field
 * called "name" was therefore treated as a store submission: the Monstrocity
 * boss form posts a boss name and raised "Please fill out all the fields in
 * the item submission form" on a save that had already succeeded.
 *
 * The alert was the mild end of it. A form posting name, image_url, price,
 * quantity and project_id together would have CREATED A STORE LISTING and
 * announced it to Discord from a page with nothing to do with the store.
 * ------------------------------------------------------------------------- */
$sk   = file_get_contents(__DIR__ . '/skulliance.php');
$skNo = preg_replace(array('~^[ \t]*/\*.*?\*/~ms', '~(?<![:/])//[^\n]*~'), '', $sk);
/* Read the guard rather than matching PHP inside a regex inside a string --
   the first attempt at this escaped wrong and failed against a condition
   that was perfectly correct. */
$gAt   = strpos($skNo, "if(isset(\$_POST['name']");
$gEnd  = $gAt === false ? false : strpos($skNo, '{', $gAt);
$guard = ($gAt !== false && $gEnd !== false) ? substr($skNo, $gAt, $gEnd - $gAt) : '';
ok($guard !== '', 'could not find the store submission guard in skulliance.php');
foreach (array('image_url', 'price', 'quantity') as $needField) {
	ok(strpos($guard, "\$_POST['" . $needField . "']") !== false,
	   'the store handler engages without requiring $_POST[' . $needField . '] to be present, so '
	 . 'any form on the platform with a field called "name" is taken as a store submission');
}
ok(strpos($sk, 'fill out all the fields in the item submission form') !== false,
   'the store form lost its own empty-field warning');

/* And no admin page may post the full store field set by accident. */
foreach (glob(__DIR__ . '/admin-*.php') as $afFile) {
	if (substr(basename($afFile), -12) === '-harness.php') continue;
	$afSrc = file_get_contents($afFile);
	$hasAll = true;
	foreach (array('name', 'image_url', 'price', 'quantity') as $afF)
		if (strpos($afSrc, 'name="' . $afF . '"') === false) { $hasAll = false; break; }
	ok(!$hasAll, basename($afFile) . ' posts every field the store handler looks for, so '
	           . 'submitting it would create a store listing');
}

echo "\nlevel 1 can actually be saved\n";

/*
 * THE BUG: the save handler derived reward and duration by calling
 * admin_mission_reward() and admin_mission_duration() directly, while
 * the FORM displayed admin_mission_defaults(), which special-cases the
 * free intro. At level 1 the first pair gives 0 and 0, the second gives
 * 10 and 1, and admin_validate_mission() then refused the save with
 * "Level 1 is the free intro" -- a true message about values the user
 * never typed. Level 1 was unsaveable on every project.
 *
 * The old assertion here REQUIRED the handler to call the raw helpers,
 * so the harness was enforcing the bug's shape. It checked the spelling
 * of the derivation rather than the property, which is that reward and
 * duration are derived and not posted.
 */
$d1x = admin_mission_derive(0, 1);
ok($d1x['cost'] === 0 && $d1x['reward'] === 10 && $d1x['duration'] === 1,
   'level 1 does not derive the free intro: ' . json_encode($d1x));
$dx = admin_mission_derive(900, 1);
ok($dx['cost'] === 0 && $dx['reward'] === 10 && $dx['duration'] === 1,
   'a cost posted on level 1 reaches the table: ' . json_encode($dx));

/* THE ROUND TRIP, which is the point: whatever derive() produces must
   satisfy the validator, at every level. */
foreach (array(1, 2, 3, 7, 14, 20, 46) as $lv) {
	$cost = ($lv <= 1) ? 0 : 100 * $lv;
	$dd   = admin_mission_derive($cost, $lv, 0);
	$ee   = admin_validate_mission(array('title' => 'Probe ' . $lv, 'level' => $lv,
		'cost' => $dd['cost'], 'reward' => $dd['reward'], 'duration' => $dd['duration']), array(), 0);
	ok(!$ee, "level $lv derives values its own validator rejects: " . implode(' | ', $ee));
}

/* The form shows defaults(); the handler calls derive(). At level 1 they
   must agree or the panel displays something it will not write. */
$defx = admin_mission_defaults(array(), 1);
ok($defx['cost'] === $d1x['cost'] && $defx['reward'] === $d1x['reward']
   && $defx['duration'] === $d1x['duration'],
   'what the form displays for level 1 is not what the save path writes');

echo "\nan animated gif costs per FRAME, not once\n";

/*
 * THE BUG: admin_image_budget() measured one frame. coalesceImages()
 * expands EVERY frame to the full canvas, so a 555 x 778 GIF at 58
 * frames needs ~191MB and the budget handed Imagick the 64MB floor.
 * Past its limit Imagick spills to DISK rather than failing, so the
 * admin form churned until the service worker gave up at 20s and served
 * offline.html. The same failure as the 5000x5000 upload, in the one
 * dimension the fix for that did not measure.
 */
$one = admin_image_budget(555, 778, 1);
$many = admin_image_budget(555, 778, 58);
ok($one['ok'] && $many['ok'], 'a 58-frame 555x778 gif is refused outright');
ok($many['mem'] > $one['mem'],
   'the budget does not grow with frame count: 1 frame got ' . (int)($one['mem'] / 1048576)
 . 'MB and 58 frames got ' . (int)($many['mem'] / 1048576) . 'MB');
/* Linearity, measured ABOVE the 64MB floor -- at 555x778 a single frame
   needs only 7MB, so the floor hides the scaling and a ratio taken there
   says nothing. 2000x2000 clears it. */
$f2 = admin_image_budget(2000, 2000, 2);
$f8 = admin_image_budget(2000, 2000, 8);
ok($f8['mem'] === $f2['mem'] * 4,
   'the budget is not linear in frames above the floor: 2 frames ' . (int)($f2['mem'] / 1048576)
 . 'MB, 8 frames ' . (int)($f8['mem'] / 1048576) . 'MB');
ok($many['mem'] >= 555 * 778 * 8 * 58,
   'the budget is below what coalescing 58 frames actually needs, which means a disk spill');

/* And past the ceiling it must REFUSE with something actionable, not
   hand out a number it knows is too small. */
$huge = admin_image_budget(1920, 1080, 400);
ok(!$huge['ok'], 'a 400-frame HD gif was accepted; that is several GB of coalesce');
ok(strpos($huge['why'], 'frames') !== false,
   'the refusal does not mention frames, so the operator cannot tell what to change');

echo "\ncounting frames without decoding\n";

/* A GIF announces each frame with a Graphic Control Extension. The count
   is a byte scan, because asking Imagick means doing the allocation we
   are trying to decide about. */
$tmp = tempnam(sys_get_temp_dir(), 'gifx');
file_put_contents($tmp, "GIF89a" . str_repeat("\x21\xf9\x04\x00\x00\x00\x00\x00", 7));
ok(admin_frame_count($tmp) === 7, 'frame counting is wrong: got ' . admin_frame_count($tmp) . ', expected 7');
file_put_contents($tmp, "\x89PNG\r\n\x1a\n" . str_repeat("\x21\xf9\x04", 5));
ok(admin_frame_count($tmp) === 1, 'a PNG is being counted as multi-frame on a byte coincidence');
file_put_contents($tmp, "GIF89a");
ok(admin_frame_count($tmp) === 1, 'a GIF with no frames counted as 0, which would divide the budget to nothing');
@unlink($tmp);
ok(admin_frame_count('/no/such/file') === 1, 'a missing file does not fall back to one frame');

echo "\nand the cheapest work is none\n";

/* An animated gif already inside the display width needs no resize, so
   coalescing it is the entire cost for none of the benefit. */
$al = file_get_contents(__DIR__ . '/admin-lib.php');
ok(preg_match('/\$frames\s*>\s*1\s*&&\s*\$w\s*>\s*0\s*&&\s*\$w\s*<=\s*\$max_width/', $al) === 1,
   'admin_write_image() no longer short-circuits a multi-frame image that needs no resize');
ok(preg_match('/admin_image_budget\(\s*\$w\s*,\s*\$h\s*,\s*\$frames\s*\)/', $al) === 1,
   'admin_write_image() is not passing the frame count to the budget');

echo "\nthe edit form shows the art it is about to describe\n";

/*
 * Rewriting a description means describing a picture, and the picture
 * was in another tab. These are structural checks on admin-missions.php
 * rather than a render, because the value is in WHICH url it builds and
 * WHEN it builds it.
 */
$mi = $src['admin-missions.php'];

/* THROUGH mission_art_url(), not a hand-built path. The game renders
   through that function, so anything else can preview a file the
   player's browser never asks for -- and it carries the ?v=<mtime>
   without which a just-replaced image shows the old one for a week,
   which is exactly the state this panel is used to fix. */
ok(strpos($mi, 'mission_art_url($q_slug') !== false,
   'the art preview builds its own path instead of using mission_art_url(), so it can disagree '
 . 'with the game and will show a stale image after a re-upload');
ok(preg_match("/<img src=\"<\?php echo htmlspecialchars\(mission_art_url/", $mi) === 1,
   'the preview image src is not escaped through htmlspecialchars');

/* EDIT ONLY. On a new mission there is nothing to show and an empty
   frame is worse than no frame. */
ok(preg_match('/if \(\$Q\):\s*\n\s*\$q_slug/', $mi) === 1,
   'the art block is not gated on $Q, so adding a mission renders an empty preview');

/* An mp4 is TWO uploads and either can be the broken one: the video the
   player watches and the .gif every tile uses as its still. */
ok(substr_count($mi, '<figure>') >= 2,
   'the preview shows one file; an mp4 mission has two and either can be missing');
ok(strpos($mi, "mission_art_url(\$q_slug, 'mp4')") !== false,
   'an mp4 mission does not preview the video itself');
/* preload=metadata paints a black box; the .gif is already the still
   every tile uses, so it is the poster. A preview showing nothing until
   it is pressed is not a reference. */
ok(strpos($mi, 'poster=') !== false,
   'the video preview has no poster, so it renders as a black rectangle');
ok(strpos($mi, 'admin_art_missing(') !== false,
   'a mission with art missing says nothing about it, which is the case the preview is most useful for');

/* It must not claim a file exists without looking. */
ok(substr_count($mi, 'is_file($q_dir') >= 2,
   'the preview renders a tag without checking the file is there, so a missing image is a broken icon');

/* The styles have to exist or the preview is a full-size image in the
   middle of a form. */
$css = $src['admin-css.php'] ?? file_get_contents(__DIR__ . '/admin-css.php');
/* The SIZED rule, not just any rule naming the selector: the
   narrow-screen block contains ".adm-art img,.adm-art video{max-width:100%}"
   too, so a looser check passes with the main rule renamed away -- which
   is exactly what it did the first time. */
ok(preg_match('/\.adm-art img,\.adm-art video\{[^}]*max-width:\s*\d+px/', $css) === 1,
   'the preview has no pixel size cap; a 2000px mission image renders full size inside the form');
ok(preg_match('/\.adm-art img,\.adm-art video\{[^}]*max-height:\s*\d+px/', $css) === 1,
   'the preview has no height cap, so a tall image pushes the description field off screen');

/*
 * ===== INLINE SCRIPTS MUST NOT REACH FOR ELEMENTS THAT ARE NOT THERE ====
 *
 * SHIPPED, AND THE WHOLE PAGE DIED. admin-bossrez.php lost a <select>
 * when the layer stack replaced it, and two references to it survived --
 * getElementById returned null, the listener threw at parse-and-run time,
 * and every control on the page went inert. php -l cannot see it, the
 * page still returns 200, and nothing in the markup looks wrong.
 *
 * So: every getElementById('x') in an admin page's inline script must
 * have an id="x" somewhere in that same page. Cheap, and it catches the
 * exact shape of the thing that shipped.
 */
echo "\ninline scripts only reach for elements that exist\n";
foreach (glob(__DIR__ . '/admin-*.php') as $ajf) {
	$ajs = (string) file_get_contents($ajf);
	if (strpos($ajs, 'getElementById') === false) continue;
	$aname = basename($ajf);

	/* document.getElementById only. A page that reaches INTO an iframe
	   does so on another document and is asking about another page's
	   markup, which this check has no business judging. */
	preg_match_all("~document\\.getElementById\\('([A-Za-z0-9_-]+)'\\)~", $ajs, $m_want);
	if (!count($m_want[1])) continue;

	/*
	 * THE IDS A PAGE CAN SEE INCLUDE THE ONES ITS PARTIALS BRING. Both
	 * of the first two findings here were this: admin-chest.php includes
	 * the REAL missions-chest.php rather than copying its markup, and
	 * admin-viewport.php reaches for the back-to-top button that
	 * header.php draws. Exempting those pages would have been the lazy
	 * fix and would have blinded the check on exactly the pages that
	 * compose partials, which is most of them.
	 */
	$sources = array($ajs);
	preg_match_all("~(?:include|require)(?:_once)?\\s*(?:__DIR__\\s*\\.\\s*)?'/?([A-Za-z0-9_./-]+\\.php)'~",
	               $ajs, $m_inc);
	foreach (array_unique($m_inc[1]) as $incf) {
		$ipath = __DIR__ . '/' . ltrim($incf, '/');
		if (is_file($ipath)) $sources[] = (string) file_get_contents($ipath);
	}
	$all = implode("\n", $sources);

	preg_match_all('~id="([A-Za-z0-9_-]+)"~', $all, $m_have);
	/* Ids the page builds at runtime rather than writing in the markup --
	   a template string assigned to .id counts as present. */
	preg_match_all("~\\.id\\s*=\\s*'([A-Za-z0-9_-]+)'~", $all, $m_set);
	preg_match_all("~id='([A-Za-z0-9_-]+)'~", $all, $m_have2);

	$have = array_merge($m_have[1], $m_set[1], $m_have2[1]);
	$missing = array_values(array_unique(array_diff($m_want[1], $have)));
	ok(count($m_want[1]) === 0 || count($missing) === 0,
	   $aname . " reaches for #" . implode(', #', $missing)
	   . " and nothing on the page has that id, so the script throws and every control goes inert");
}

echo "\n" . ($fail ? "FAILED ($fail)\n" : "all admin-lib checks passed\n");
exit($fail ? 1 : 0);
