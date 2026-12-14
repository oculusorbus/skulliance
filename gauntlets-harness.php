<?PHP
/*
 * GAUNTLETS HARNESS
 *
 *   php gauntlets-harness.php
 *
 * Brace-extracts the real gauntletPlanHand() out of db.php and drives it
 * directly. db.php cannot be included -- it opens a database connection at
 * load -- so the function is lifted the same way the other platform
 * harnesses lift theirs.
 *
 * gauntletPlanHand() is deliberately pure: the caller shuffles, it decides.
 * That split is what makes the draw testable at all, so the shape of the
 * hand is pinned here exactly, with no randomness to work around.
 *
 * Every assertion below was confirmed to FAIL when the line it covers is
 * mutated.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$pass = 0; $fail = 0; $fails = array();
function ok($label, $cond, $detail = '') {
	global $pass, $fail, $fails;
	if ($cond) { $pass++; echo "  ok   $label\n"; }
	else { $fail++; $fails[] = $label; echo "  FAIL $label" . ($detail !== '' ? "  -- $detail" : "") . "\n"; }
}
function section($t) { echo "\n== $t ==\n"; }

/* ---- lift the real function --------------------------------------------- */

$src = file_get_contents(__DIR__ . '/db.php');
function lift($name, $src) {
	$at = strpos($src, 'function ' . $name . '(');
	if ($at === false) { echo "could not find $name in db.php\n"; exit(1); }
	$o = strpos($src, '{', $at); $d = 0;
	for ($i = $o; $i < strlen($src); $i++) {
		if ($src[$i] === '{') $d++;
		elseif ($src[$i] === '}') { $d--; if ($d === 0) return substr($src, $at, $i - $at + 1); }
	}
	echo "unbalanced $name\n"; exit(1);
}
eval(lift('gauntletPlanHand', $src));
eval(lift('gauntletCalculateWinChance', $src));

$notices = array();
set_error_handler(function ($no, $str, $file, $line) use (&$notices) {
	if (!(error_reporting() & $no)) return true;
	$notices[] = "$str @ $file:$line";
	return true;
});

/*
 * TERMINATORS FIRST, BEFORE ANY PLANNER CALL. ORDERING IS THE ASSERTION.
 *
 * Several cases below deliberately ask for more cards than the inventory
 * holds, which is precisely what the no-progress break exists to end. So an
 * in-process timing assertion cannot test that break: with it deleted the
 * call never returns, and the harness does not FAIL, it HANGS -- which is
 * what happened the first time these mutations were run, and it hung again
 * after the check was merely moved earlier within the file but still left
 * below the first unsatisfiable case. Checked here, at the top, a missing
 * terminator is reported before anything can spin.
 */
$planner = lift('gauntletPlanHand', $src);
ok('the no-progress break is present, so an unsatisfiable hand terminates',
   strpos($planner, 'if (!$progress) break;') !== false);
ok('the collection-dealing loop has its own terminator',
   strpos($planner, 'if (!$took) break;') !== false);
if ($fail) {
	/* Refusing to go on is the point: every remaining case would hang. */
	echo "\nA loop terminator is missing -- stopping before the planner is called.\n";
	exit(1);
}

/* Shorthand: inv(collection, project, available) */
function inv($c, $p, $a) { return array('collection_id' => $c, 'project_id' => $p, 'available' => $a); }
function total($plan) { return array_sum($plan); }

/* ---------------------------------------------------------------------------
 * The case that prompted the change
 * ------------------------------------------------------------------------ */
section('the reported hand');

/* A holder of one huge collection and a few small ones. Under the old flat
   `ORDER BY RAND() LIMIT 6` this drew ~5 cards of collection 1 by sheer
   weight of numbers. */
$big = array(inv(1, 3, 200), inv(2, 4, 3), inv(3, 5, 2), inv(4, 6, 1));
$plan = gauntletPlanHand($big, 6);
ok('a 200-card collection no longer floods the hand', $plan[1] <= 2, json_encode($plan));
ok('every other collection the player holds is represented',
   isset($plan[2]) && isset($plan[3]) && isset($plan[4]), json_encode($plan));
ok('the hand is still full', total($plan) === 6, json_encode($plan));
ok('no collection is drawn past what the player owns',
   $plan[4] <= 1 && $plan[3] <= 2 && $plan[2] <= 3, json_encode($plan));

section('spread');

$six = array(inv(1,1,9), inv(2,2,9), inv(3,3,9), inv(4,4,9), inv(5,5,9), inv(6,6,9));
$plan = gauntletPlanHand($six, 6);
ok('six collections available -> one card each',
   count($plan) === 6 && max($plan) === 1, json_encode($plan));

$two = array(inv(1,1,10), inv(2,2,10));
$plan = gauntletPlanHand($two, 6);
ok('two collections -> evenly split three and three',
   $plan[1] === 3 && $plan[2] === 3, json_encode($plan));

$four = array(inv(1,1,10), inv(2,2,10), inv(3,3,10), inv(4,4,10));
$plan = gauntletPlanHand($four, 6);
ok('four collections -> 2,2,1,1 rather than 3,3',
   total($plan) === 6 && max($plan) === 2 && min($plan) === 1, json_encode($plan));

section('fallback: variety is preferred, not demanded');

$one = array(inv(7, 2, 20));
$plan = gauntletPlanHand($one, 6);
ok('a player with ONE collection still gets a full hand from it',
   $plan === array(7 => 6), json_encode($plan));

$thin = array(inv(1,1,2), inv(2,2,1));
$plan = gauntletPlanHand($thin, 6);
ok('fewer eligible NFTs than a full hand -> draw them all, do not hang',
   total($plan) === 3 && $plan[1] === 2 && $plan[2] === 1, json_encode($plan));

$exhausted = array(inv(1,1,1), inv(2,2,1), inv(3,3,1));
ok('exactly exhausting every collection terminates',
   total(gauntletPlanHand($exhausted, 6)) === 3);

section('project comes before collection');

/* Two collections of project 1, one of project 2. The project-2 collection
   must be reached on the FIRST lap -- project is what sets the odds, so a
   hand of three collections that are all one project is still a hand with
   one matchup in it. */
$order = array(inv(1,1,9), inv(2,1,9), inv(3,2,9));
$plan  = gauntletPlanHand($order, 2);
ok('a second project is reached before a second collection of the first',
   isset($plan[3]), json_encode($plan));
ok('and only two cards were planned', total($plan) === 2, json_encode($plan));

$lopsided = array(inv(1,1,9), inv(2,1,9), inv(3,1,9), inv(4,1,9), inv(5,2,9));
$plan = gauntletPlanHand($lopsided, 2);
ok('four collections of one project do not crowd out the only other project',
   isset($plan[5]), json_encode($plan));

/* The point of all of it: more than one distinct effective project in hand
   means Fast Forward can actually change the odds. Core projects 1-6 map to
   themselves, so two different core projects are two different matchups. */
ok('two core projects really do give different odds vs the same opponent',
   gauntletCalculateWinChance(1, 5) !== gauntletCalculateWinChance(6, 5),
   gauntletCalculateWinChance(1, 5) . ' vs ' . gauntletCalculateWinChance(6, 5));
ok('and the same core project gives identical odds, which is the old hand',
   gauntletCalculateWinChance(3, 6) === gauntletCalculateWinChance(3, 6));

section('bounds');

ok('empty inventory -> empty plan',       gauntletPlanHand(array(), 6) === array());
ok('size 0 -> empty plan',                gauntletPlanHand($six, 0) === array());
ok('negative size -> empty plan',         gauntletPlanHand($six, -3) === array());
ok('size 1 -> exactly one card',          total(gauntletPlanHand($six, 1)) === 1);
ok('a collection reporting 0 available is never drawn from',
   !isset(gauntletPlanHand(array(inv(1,1,0), inv(2,2,5)), 3)[1]),
   json_encode(gauntletPlanHand(array(inv(1,1,0), inv(2,2,5)), 3)));
ok('all-zero inventory terminates with an empty plan',
   gauntletPlanHand(array(inv(1,1,0), inv(2,2,0)), 6) === array());
ok('string counts from a mysqli row are cast, not compared as text',
   total(gauntletPlanHand(array(array('collection_id'=>'1','project_id'=>'2','available'=>'10')), 6)) === 6);

/* COUNT(*) comes back from mysqli as a STRING. '9' >= 10 is false either way,
   but '9' vs 9 under a loose compare is exactly the class of bug that makes a
   hand silently short, so the cast is pinned rather than assumed. */
$strs = array(array('collection_id'=>'3','project_id'=>'1','available'=>'2'),
              array('collection_id'=>'4','project_id'=>'1','available'=>'2'));
ok('all-string rows plan correctly', total(gauntletPlanHand($strs, 4)) === 4,
   json_encode(gauntletPlanHand($strs, 4)));

/* WHAT THE intval() IS ACTUALLY FOR. A numeric string compares numerically
   in PHP 8, so '2' and 2 behave identically and the cast looks decorative.
   A NON-numeric value is where they diverge: `0 >= 'lots'` compares as
   strings and is false, so an uncast planner would keep drawing from a
   collection forever. COUNT(*) never returns that, but the planner is a
   public function and this is the line that makes it safe to call. */
ok('a non-numeric availability is treated as zero, not as infinite',
   gauntletPlanHand(array(inv(1,1,'lots'), inv(2,2,4)), 3) === array(2 => 3),
   json_encode(gauntletPlanHand(array(inv(1,1,'lots'), inv(2,2,4)), 3)));


section('performance');

/* 6 collections x 9 available = 54, satisfiable, so it exits on the
   $taken < $size condition and never depends on the break. */
$t0 = microtime(true);
gauntletPlanHand($six, 54);
ok('a large satisfiable hand stays fast', (microtime(true) - $t0) < 1.0);

section('db.php wiring');

ok('the flat ORDER BY RAND() draw is gone from gauntletStartRun',
   strpos($src, 'ORDER BY RAND()
		LIMIT " . GAUNTLET_HAND_SIZE') === false);
ok('gauntletStartRun draws through the spreader',
   strpos($src, '$rows = gauntletPickHandNFTs($conn, $uid, GAUNTLET_HAND_SIZE, $used);') !== false);
ok('already-played NFTs are still excluded',
   strpos($src, '$used = gauntletGetUsedNFTIds($conn, $uid);') !== false);
/* The claim is that the per-collection pick is RANDOM, so the needle ends
   at ORDER BY RAND(). Pinning the whole WHERE made it break the day a
   second filter was added to that clause -- the profile flag -- which is
   an assertion failing for a change it has no opinion about. */
ok('the per-collection draw is still random',
   preg_match('/WHERE n\.user_id = \$uid AND n\.collection_id = \$cid \$exclude[^\n]*\s*\n\s*ORDER BY RAND\(\)/', $src) === 1);
ok('the exclusion is applied to BOTH queries, not just the inventory one',
   substr_count(lift('gauntletPickHandNFTs', $src), '$exclude') >= 3);
ok('the inventory is shuffled before planning',
   strpos(lift('gauntletPickHandNFTs', $src), 'shuffle($inventory);') !== false);
ok('the drawn hand is shuffled so it is not laid out collection by collection',
   strpos(lift('gauntletPickHandNFTs', $src), 'shuffle($out);') !== false);
ok('exclude ids are intval-ed into the IN list',
   strpos(lift('gauntletPickHandNFTs', $src), "foreach (\$exclude_ids as \$x) \$ids[] = intval(\$x);") !== false);
ok('an empty draw still returns false from startRun',
   strpos($src, 'if (!$rows) return false;') !== false);

/*
 * A FULL-SCREEN OVERLAY AND THE SCROLL POSITION
 *
 * REPORTED: picking a card lower down the list, or opening the items
 * panel, made the fight overlay and the loader "load off centre towards
 * the top". The CSS was never the cause -- both are position:fixed
 * inset:0 with justify-content:center, and rendered against the real
 * stylesheets while scrolled 900px down they measure full-viewport with
 * their content dead centre. The scroll position was.
 *
 * Every move here POSTs and reloads. You scrolled down to reach the card,
 * so the browser restores that scroll on the next page -- and this page
 * STREAMS, flushing the loader before the rest of the document exists, so
 * the fixed layer is laid out and then the page jumps underneath it.
 */
$gt = (string) file_get_contents(__DIR__ . '/gauntlets.php')
    . (string) file_get_contents(__DIR__ . '/gauntlets-body.php')
    . (string) file_get_contents(__DIR__ . '/gauntlets-actions.php')
    . (string) file_get_contents(__DIR__ . '/gauntlets-state.php');
ok('scroll restoration is off',
   strpos($gt, "history.scrollRestoration = 'manual'") !== false,
   'the browser restores a mid-list scroll onto a page that opens with a full-screen loader');
ok('overlays reset the scroll and pin the page',
   preg_match('~function lockForOverlay\(\)\s*\{\s*window\.scrollTo\(0, 0\);\s*document\.body\.style\.overflow = .hidden.;~', $gt) === 1,
   'lockForOverlay() no longer does both halves -- scrolling alone still lets a touch '
 . 'move the page behind the overlay, locking alone keeps whatever offset it inherited');
/* Each full-screen overlay has to use it. Named rather than counted: a
   count passes with the one that was actually reported left out.
   startFight() USED TO BE HERE. It threw up a "crossing swords" overlay
   to dramatise a single rand(1,100); the fight is a turn-based exchange
   rendered inline now, so there is no full-screen layer to lock and
   nothing to replace the entry with. */
foreach (array(
	'showLoader'  => 'function showLoader(msg) {',
) as $what => $anchor) {
	$at = strpos($gt, $anchor);
	ok("$what locks the page", $at !== false
	   && strpos($gt, 'lockForOverlay();', $at) !== false
	   && strpos($gt, 'lockForOverlay();', $at) - $at < 400,
	   "$what shows a full-screen overlay without resetting the scroll under it");
}
/* AND IT IS GIVEN BACK. A page left at overflow:hidden is worse than the
   bug -- the whole page stops scrolling. Both exits are checked. */
ok('the loader gives the page back',
   preg_match('~loader\.style\.display = .none.;[\s\S]{0,400}unlockAfterOverlay\(\);~', $gt) === 1,
   'the loader hides without unlocking, so the page can never scroll again');
ok('the result reveal gives the page back',
   preg_match('~rr\.style\.display = .none.; unlockAfterOverlay\(\);~', $gt) === 1,
   'dismissing the result leaves the page locked');
/* The loader must NOT unlock while the result reveal is still up -- it is
   printed server-side and outlives the loader by up to four seconds. */
ok('the loader does not unlock under the result reveal',
   strpos($gt, "if (!document.getElementById('result-reveal')") !== false,
   'the loader unlocks unconditionally, so the result reveal spends four seconds '
 . 'over a page that can scroll behind it');

restore_error_handler();
echo "\n-------------------------------------------\n";
/* ------------------------------------------------------------------ *
 * SWEEPING A GAUNTLET PAYS A TRAIT, ONCE PER SWEEP
 *
 * REPORTED: "I just played 3 successful rounds in a row but only
 * received 1 trait. And the indicator is showing 2 traits left."
 *
 * Two faults, both from the AJAX refactor that stopped a round being a
 * page load:
 *
 *   The claim was a <script> in gauntlets.php, and the shell is loaded
 *   ONCE -- a round resolves by swapping #g-area, so it never ran
 *   again. The session flag sat there until some later full page load.
 *
 *   And the flag was `= 1`, a boolean, so even when it did fire it
 *   could only ever pay one however many sweeps were waiting.
 * ------------------------------------------------------------------ */
{
	$acts  = (string) file_get_contents(__DIR__ . '/gauntlets-actions.php');
	$body  = (string) file_get_contents(__DIR__ . '/gauntlets-body.php');
	$shell = (string) file_get_contents(__DIR__ . '/gauntlets.php');
	$strip = function ($x) { return preg_replace('#/\*.*?\*/#s', '', $x); };
	$actsC = $strip($acts); $bodyC = $strip($body); $shellC = $strip($shell);

	ok('a sweep increments a count, not a flag',
	   strpos($actsC, "\$_SESSION['dhcf_gauntlet_win'] =\n\t\t\t\t\t\t(int)(\$_SESSION['dhcf_gauntlet_win'] ?? 0) + 1;") !== false,
	   'two sweeps before the claim runs collapse into one trait');
	ok('the flag is never assigned a bare 1',
	   preg_match("/dhcf_gauntlet_win'\]\s*=\s*1\s*;/", $actsC) !== 1,
	   'it is a boolean again, so only one sweep can ever pay');

	/* The body carries it, which is the only part both paths render. */
	ok('the pending count rides with the body',
	   strpos($bodyC, 'id="g-trait-payload"') !== false
	   && strpos($bodyC, 'data-wins="') !== false,
	   'the claim cannot reach the AJAX path at all');
	ok('and is consumed exactly once, as it is emitted',
	   strpos($bodyC, "unset(\$_SESSION['dhcf_gauntlet_win']);") !== false,
	   'the same sweep pays twice, or never clears');
	/* NOT inside the chest branch: a trait must not depend on opening one. */
	$payAt   = strpos($bodyC, 'id="g-trait-payload"');
	$chestAt = strpos($bodyC, 'id="g-chest-payload"');
	ok('the payload is not nested in the chest branch',
	   $payAt !== false && $chestAt !== false && $payAt < $chestAt,
	   'a sweep pays nothing unless the chest is also claimed');

	/* The shell claims once per sweep, after every swap. */
	ok('the shell no longer guards the claim on the session',
	   strpos($shellC, "if (!empty(\$_SESSION['dhcf_gauntlet_win']))") === false,
	   'the claim is still in a block that only a full page load renders');
	ok('the claim runs again after each body swap',
	   strpos($shellC, 'fireTraitDrop(fireChestReveal());') !== false,
	   'a round resolved by AJAX never claims');
	ok('one DHC_DROP per sweep',
	   strpos($shellC, 'for (var k = 0; k < wins; k++)') !== false,
	   'several pending sweeps still pay one trait');
	/* Scoped to fireTraitDrop: fireChestReveal has its own
	   removeAttribute, so an unscoped needle passed with the trait
	   guard deleted. */
	$ftd = substr($shellC, (int)strpos($shellC, 'function fireTraitDrop('), 700);
	ok('and it cannot replay on a later swap',
	   strpos($ftd, "n.removeAttribute('id');") !== false,
	   'the same sweep is claimed again every time the body changes');

	/* Ordering: the chest is what the player is looking at. */
	ok('the trait waits for the chest it came with',
	   strpos($shellC, 'var base = chestShown ? 2600 : 400;') !== false,
	   'the trait reveal lands on top of the chest modal');
	ok('fireChestReveal reports whether it fired',
	   strpos($shellC, 'SK_REVEAL_SHOW(p); return true;') !== false,
	   'the trait cannot tell whether a chest opened, because the id is already gone');
}

section('the fight does not change height between turns');
/*
 * THE FIELD MOVING UNDER THE PLAYER, which was reported twice: once as a
 * screen recording of the gameplay field shifting, and again as "the armor
 * stats under the health bar is shifting the UI and creating background
 * movement as well as shifting buttons down".
 *
 * Every turn replaces the whole of #gf-area with a fresh server render, so
 * ANY element that renders conditionally on fight state changes the page's
 * height the moment that state flips -- and .gf-has-bg paints its backdrop
 * `cover` over all of .gf, so a height change re-crops and zooms the
 * picture at the same time. The battle log had this and was fixed with a
 * fixed height; the armour row had it too, because it only existed while
 * armour was above zero and armour soaks damage every single turn.
 *
 * DRIVEN, NOT GREPPED. The claim is that two renders of the same fight
 * differing ONLY in armour produce the same structure, and no source
 * search can see that. The renderer is pure -- no $conn, by its own
 * contract -- so it is included and called.
 */
require_once __DIR__ . '/gauntlets-fight-render.php';
$_SESSION['userData'] = array('username' => 'Tester', 'discord_id' => '', 'avatar' => '');

function gfh_fight($you_arm, $foe_arm) {
	return array(
		'you' => array('hp' => 84, 'max' => 120, 'arm' => $you_arm),
		'foe' => array('hp' => 71, 'max' => 116, 'arm' => $foe_arm),
		'wc'  => 50, 'over' => false, 'staked' => array(),
		'log' => array(array('who' => 'you', 'kind' => 'hit', 'text' => 'swung', 'name' => 'Pistol')),
	);
}
/* No discord_id/avatar on purpose: gf_owner() only reaches avatar_url()
   when both are set, and db.php is not loaded here. */
$gfh_enc = array('id' => 9, 'player_img' => 'a.png', 'player_nft_name' => 'Mine',
	'opponent_img' => 'b.png', 'opponent_nft_name' => 'Theirs',
	'opponent_username' => 'Rival', 'opponent_discord_id' => '', 'opponent_avatar' => '',
	'player_flip' => 0, 'opponent_flip' => 0);
$gfh_load = array(
	'bare'    => array('type' => 'bare', 'name' => 'Bare hands', 'sfx' => 'fist', 'icon' => 'fist'),
	'weapons' => array(array('type' => 'weapon', 'id' => 3, 'name' => 'Pistol', 'level' => 2,
	                         'left' => 4, 'qty' => 1, 'slug' => 'pistol', 'sfx' => 'pistol')),
	'armor'   => array(array('type' => 'armor', 'id' => 5, 'name' => 'Vest', 'level' => 1,
	                         'left' => 2, 'qty' => 1, 'slug' => 'shield', 'sfx' => 'equip')),
	'heals'   => array(array('type' => 'heal', 'id' => 7, 'pct' => 50, 'have' => 1,
	                         'sfx' => 'heal', 'slug' => 'heal50')),
	'stakes'  => array(),
);
function gfh_render($fight) {
	global $gfh_enc, $gfh_load;
	ob_start();
	gauntletRenderFight($gfh_enc, $fight, $gfh_load, array(), 'bg.png');
	return ob_get_clean();
}
/* The skeleton: every tag in order, with nothing but its class, so the
   comparison is about what occupies layout and not about the numbers
   printed inside it. is-none is dropped because that class is exactly
   what the fix adds and is not a box of its own. */
function gfh_skeleton($html) {
	$out = array();
	if (preg_match_all('~<([a-z][a-z0-9]*)\b([^>]*)>~i', $html, $m, PREG_SET_ORDER)) {
		foreach ($m as $t) {
			$cls = preg_match('~class="([^"]*)"~i', $t[2], $c) ? $c[1] : '';
			$cls = trim(str_replace('is-none', '', $cls));
			$out[] = strtolower($t[1]) . '.' . preg_replace('~\s+~', ' ', $cls);
		}
	}
	return $out;
}

$gfh_with = gfh_render(gfh_fight(7, 4));
$gfh_none = gfh_render(gfh_fight(0, 0));
$gfh_one  = gfh_render(gfh_fight(7, 0));

ok('armour at zero renders the same boxes as armour at seven',
   gfh_skeleton($gfh_with) === gfh_skeleton($gfh_none),
   'the two renders differ by ' . abs(count(gfh_skeleton($gfh_with)) - count(gfh_skeleton($gfh_none)))
   . ' element(s) -- a box appearing or vanishing between turns changes the height of the '
   . 'fight, which moves the buttons and re-crops the backdrop');
ok('one side running out of armour does not change the boxes either',
   gfh_skeleton($gfh_with) === gfh_skeleton($gfh_one),
   'the two sides are grid items in one row, so the row is as tall as the taller of them');
ok('both armour rows are always in the markup',
   substr_count($gfh_none, 'class="gf-armour') === 2,
   'found ' . substr_count($gfh_none, 'class="gf-armour') . ' of 2 with no armour on either side');
ok('the empty armour row is marked, not dropped',
   substr_count($gfh_none, 'gf-armour is-none') === 2 && strpos($gfh_with, 'is-none') === false,
   'is-none is what the stylesheet hides, so it has to be on the row at zero and off it '
   . 'when there is armour to show');
/* AND HIDDEN BY visibility. display:none would reintroduce the whole bug
   with the markup still present, which no structural check above can see. */
$gfh_css = file_get_contents(__DIR__ . '/gauntlets-fight-ui.php');
ok('the empty armour row is hidden with visibility, not display',
   preg_match('~\.gf-armour\.is-none\s*\{[^}]*visibility:\s*hidden~', $gfh_css)
   && !preg_match('~\.gf-armour\.is-none\s*\{[^}]*display:\s*none~', $gfh_css),
   'display:none collapses the box and the fight shifts again, markup or no markup');
/* The log's own fix, re-asserted here because it is the same property and
   the same reported symptom. */
ok('the battle log still reserves its full height',
   preg_match('~\.gf-log\s*\{[^}]*height:\s*\d+px~', $gfh_css)
   && !preg_match('~\.gf-log\s*\{[^}]*max-height~', $gfh_css),
   'a max-height log grows a line per move and takes the backdrop with it');

echo "pass: $pass   fail: $fail\n";
if ($notices) { echo "NOTICES:\n"; foreach (array_unique($notices) as $n) echo "  $n\n"; }
if ($fails) { echo "failed:\n"; foreach ($fails as $f) echo "  - $f\n"; }
exit($fail || $notices ? 1 : 0);
