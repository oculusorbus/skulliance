<?php
/**
 * sk-sfx-wiring-harness.php -- CLI only. Static. No database.
 *
 * sk-sfx-harness.js proves the engine works. This proves the two games
 * reported as unreliable actually use it, and that nothing has crept
 * back which would silently put them on the old path.
 *
 * THE ONE THAT WOULD BE INVISIBLE: the sound URLs. Both games pointed at
 * https://www.skulliance.io/staking/sounds/... while the pages
 * themselves are served from skulliance.io. An <audio> element does not
 * care -- playback is not a cross-origin read -- but fetch() does, and
 * these files carry no access-control header. So an absolute www URL
 * fails CORS, the decode never happens, every cue falls back to the
 * element, and the fix does nothing at all. Measured: all eighteen files
 * answer 200 on the apex host, and none of them send
 * access-control-allow-origin.
 *
 * Relative paths are therefore not a tidying preference here. They are
 * the difference between the engine working and the engine quietly not.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

$games = array('skullswap.php' => 'Skull Swap', 'monstrocity.php' => 'Monstrocity');

echo "both games are on the engine\n";
foreach ($games as $file => $name) {
	$s = (string) @file_get_contents(__DIR__ . '/' . $file);
	ok($s !== '', $file . ' could not be read');
	ok(strpos($s, "include __DIR__ . '/sk-sfx.php'") !== false,
	   $name . ' does not include the engine, so every SkSfx call in it is a no-op and the '
	 . 'game is silent');
	ok(strpos($s, 'SkSfx.define(') !== false, $name . ' never defines its sounds');
	ok(strpos($s, 'SkSfx.play(') !== false, $name . ' never plays through the engine');
	/*
	 * NO ELEMENTS LEFT. One `new Audio` is one cue back on the path that
	 * only works when iOS happens to have unlocked that element.
	 */
	ok(strpos($s, 'new Audio(') === false,
	   $name . ' still builds an <audio> element for a sound. That is the per-element unlock '
	 . 'the whole report is about -- whichever cue fires inside the first gesture works and '
	 . 'the rest stay silent');
	/*
	 * AND ONE CALL SITE. Monstrocity had sixteen this.sounds.X.play()
	 * calls; with those spread about, the mute and the volume have to be
	 * remembered sixteen times.
	 */
	ok(preg_match('~\.sounds\.[A-Za-z]+\.play\(\)~', $s) === 0,
	   $name . ' still plays a cue directly off a sounds map, which goes round the mute and '
	 . 'the volume');
	/* The control exists and is drawn. */
	ok(strpos($s, 'SkSfx.strip(') !== false,
	   $name . ' draws no sound control, so the only way to turn it down is the device volume '
	 . '-- which is the other half of what was reported');
}


echo "\nthe control is where there is room for it\n";
/*
 * REPORTED: "The audio controls for Skull Swap can't go at the top right.
 * It's too cramped and as scores go up, it will create wraps."
 *
 * MEASURED, at 390px with a seven-figure score: #hud is flex with
 * justify-content:space-between and NO flex-wrap, and the two figures both
 * carry white-space:nowrap because a high score must never break in two.
 * A third child between them therefore cannot wrap and cannot push -- it
 * OVERFLOWS. The HUD's content came to 409px inside a 374px box: the score
 * ended at x160 with the matches starting at x160, touching, and the
 * control ran from x297 to x417, forty-three pixels past the glass, with
 * the slider already crushed to its 60px floor.
 *
 * Worse than a wrap, because nothing visibly moves: the control just walks
 * off the edge as the score climbs.
 *
 * It lives under the board now, at the end of the row that already holds
 * GO BACK and HOW TO PLAY -- a row that is width:100% and flex-wrap:wrap,
 * so it has somewhere to go. Measured there: HUD content 374px in a 374px
 * box at the same score, and the row is one line on a desktop and two on a
 * phone with the sound on the second.
 */
$ss = (string) @file_get_contents(__DIR__ . '/skullswap.php');
/*
 * TO THE NEXT SIBLING, NOT TO THE NEXT </div>. The HUD holds the score and
 * the matches, each in its own div, so the first closing tag after the
 * opener belongs to the SCORE -- and a slice that stops there reads eight
 * words of markup and passes whatever follows. Caught by mutation: putting
 * the control straight back in the HUD went through.
 */
$hudAt  = strpos($ss, '<div id="hud">');
$hudEnd = $hudAt === false ? false : strpos($ss, '<div id="game-board"', $hudAt);
ok($hudAt !== false && $hudEnd !== false, 'the Skull Swap HUD could not be found');
$hud = ($hudAt !== false && $hudEnd !== false) ? substr($ss, $hudAt, $hudEnd - $hudAt) : '';
ok(strpos($hud, 'id="score"') !== false && strpos($hud, 'id="matches"') !== false,
   'the HUD slice does not reach both figures, so it is reading a fragment and would pass '
 . 'on a control sitting between them');
ok(strpos($hud, 'ss-sound') === false,
   'the sound control is back in the HUD, between two figures that both grow as the game '
 . 'goes on and neither of which may wrap -- so it is pushed off the right edge rather than '
 . 'down, silently, exactly as the score gets interesting');
$btnAt  = strpos($ss, '<div id="board-btns">');
$btnEnd = $btnAt === false ? false : strpos($ss, "\n         </div>", $btnAt);
ok($btnAt !== false && $btnEnd !== false, 'the row under the board could not be found');
$btns = ($btnAt !== false && $btnEnd !== false) ? substr($ss, $btnAt, $btnEnd - $btnAt) : '';
ok(strpos($btns, 'id="ss-sound"') !== false,
   'the sound control is not in the row under the board, so it is drawn somewhere with no '
 . 'room for it or not drawn at all');
/* LAST in that row: the three play controls are what somebody is looking
   for, so the sound is what should drop to a second line on a phone. */
ok(strpos($btns, 'id="ss-sound"') > strpos($btns, 'id="shape-btn"'),
   'the sound control comes before a play control in the row, so on a phone it is a play '
 . 'control that drops to the second line instead of the sound');
/*
 * AND THE ROW STAYS LEVEL. GO BACK is an <a> whose natural box is 34px and
 * the two buttons are 29px; the default align-items:stretch is what has
 * always squared them up. Setting center -- which looks like the tidy
 * thing to do once a taller control joins -- measured GO BACK visibly
 * taller than HOW TO PLAY.
 */
/* STRIPPED FIRST, because the rule now carries a comment EXPLAINING that
   align-items must not be set -- and a check that matches the prose
   justifying it passes on a stylesheet that sets it. That trap has been
   sprung in this repo more than once. */
require_once __DIR__ . '/harness-strip.php';
$ssc    = harness_strip_comments($ss);
$rowCss = '';
if (preg_match('~#board-btns\s*\{(.*?)\}~s', $ssc, $rm)) $rowCss = $rm[1];
ok($rowCss !== '', 'the row has no stylesheet rule');
ok(strpos($rowCss, 'align-items') === false,
   'the row sets align-items, so each control takes its own height and GO BACK comes out '
 . 'taller than HOW TO PLAY -- the default stretch is what has always levelled them');
ok(strpos($rowCss, 'flex-wrap: wrap') !== false,
   'the row cannot wrap, so a fourth control in it overflows the way the HUD did');


/*
 * MONSTROCITY'S CONTROL SITS ABOVE THE BATTLE LOG, and getting it there is
 * not a matter of moving the markup.
 *
 * .character, .log and .legend are all drawn 225 pixels ABOVE where they
 * flow. A relative offset does not change flow, so a control placed in the
 * markup directly above the log, without the same offset, reads as being
 * above it and DRAWS 225px lower -- inside the log, on its entries.
 * Measured at 1280: with the offset the control is 621-653 and the log
 * 673-896; without it the control lands at 846-898.
 */
$mc  = (string) @file_get_contents(__DIR__ . '/monstrocity.php');
$mcc = harness_strip_comments($mc);

echo "\nMonstrocity's control is above the battle log, and rides with it\n";
$atSound = strpos($mcc, 'id="mc-sound"');
$atLog   = strpos($mcc, '<details class="log"');
$atField = strpos($mcc, '<div class="battlefield">');
ok($atSound !== false && $atLog !== false && $atField !== false,
   'the control, the log or the battlefield could not be found in monstrocity.php');
ok($atSound > $atField && $atSound < $atLog,
   'the sound control is not between the battlefield and the battle log, so it is not where '
 . 'it was asked to be');
/*
 * THE TWO OFFSETS ARE READ OUT AND COMPARED rather than matched against a
 * literal, so changing one forces the other. The same rule
 * monstrocity-panels-harness.php applies to the legend's -225 compensation,
 * and for the same reason: a magic number repeated in two rules drifts.
 */
$mcOff = null; $logOff = null;
/* `top:` AND NOT `margin-top:`. Both rules carry a margin-top:20px, and an
   unanchored match read that instead -- the comparison then reported the
   log as offset by 20 and failed against a correct stylesheet. */
$topRe = '~(?<![-a-z])top:\s*(-?\d+)px~';
if (preg_match('~\.mc-sound\s*\{(.*?)\}~s', $mcc, $m1)
    && preg_match($topRe, $m1[1], $m1b)) $mcOff = (int)$m1b[1];
if (preg_match('~\n\s*\.log\s*\{(.*?)\}~s', $mcc, $m2)
    && preg_match($topRe, $m2[1], $m2b)) $logOff = (int)$m2b[1];
ok($mcOff !== null, 'the sound control has no vertical offset of its own, so it draws 225px '
 . 'below where it reads -- inside the log rather than above it');
ok($logOff !== null, 'the log rule could not be read, so this comparison would pass on '
 . 'anything');
ok($mcOff !== null && $logOff !== null && $mcOff === $logOff,
   'the control is offset by ' . var_export($mcOff, true) . ' and the log by '
 . var_export($logOff, true) . '. They are drawn against the same baseline, so any gap '
 . 'between those two numbers is a gap between the control and the log it sits on');
/*
 * AND THE PAGE'S OWN BUTTON RULES HAVE TO BE HELD OFF. There is a bare
 * `button` selector setting min-width:150px and a later one setting
 * background-color with !important, so the mute control -- twenty pixels of
 * glyph -- rendered as a teal slab wider than the slider beside it, with
 * the speaker lost in the middle. Seen in a render, which is the only place
 * it is visible.
 */
ok(preg_match('~#mc-sound \.sksfx-btn\s*\{(.*?)\}~s', $mcc, $m3) === 1,
   'nothing holds the page\'s generic button styling off the mute control, so it is painted '
 . 'as a 150px teal slab with the speaker lost in it');
$btn = isset($m3[1]) ? $m3[1] : '';
ok(strpos($btn, '!important') !== false,
   'the reset does not use !important, so the page\'s own !important button colour wins and '
 . 'the control is teal again');
ok(strpos($btn, 'min-width') !== false,
   'the reset does not clear min-width, so the button keeps the generic 150px and the '
 . 'control is wider than the slider it sits beside');
/* The control must NOT be left at the top of the tray as well. */
ok(substr_count($mcc, 'id="mc-sound"') === 1,
   'the control is drawn more than once, so one of the two gets the engine\'s strip and the '
 . 'other is an empty box');

echo "\nthe sound URLs are relative, which is what makes the decode possible\n";
/*
 * An absolute https://www.skulliance.io/... URL is a DIFFERENT ORIGIN
 * from the page, and these files send no CORS header. fetch() fails,
 * decodeAudioData never runs, and every cue silently falls back to the
 * element. The games would look fixed and behave exactly as before.
 */
foreach ($games as $file => $name) {
	$s = (string) @file_get_contents(__DIR__ . '/' . $file);
	$at = strpos($s, 'SkSfx.define(');
	$block = $at === false ? '' : substr($s, max(0, $at - 1800), 2000);
	ok($block !== '', $name . ': the sound definition could not be found');
	ok(strpos($block, 'skulliance.io/staking/sounds/') === false,
	   $name . ' defines its sounds with an absolute URL. The page is served from the apex '
	 . 'host and those files carry no access-control header, so fetch() is refused, the '
	 . 'decode never happens and every cue drops back to the element path');
	ok(preg_match("~'sounds/[a-z0-9_]+\\.ogg'~", $block) === 1
	   || substr_count($block, "'sounds/") > 1,
	   $name . ' does not use relative sound paths');
}

echo "\nevery cue a game asks for is one it defined\n";
/*
 * A MISSPELLED CUE IS SILENCE WITH NO ERROR -- the same symptom as the
 * bug being fixed, which is the worst thing to be unable to tell apart.
 * Monstrocity names sixteen cues across the file and Skull Swap twelve;
 * one typo in either is a sound that never fires and nothing anywhere
 * saying so.
 *
 * The files themselves cannot be checked here: sounds/ is FTP-deployed
 * and not in the repo (audio/sounds/ is the tracked one). All eighteen
 * were confirmed 200 on the live host when this was written.
 */
foreach ($games as $file => $name) {
	$s = (string) @file_get_contents(__DIR__ . '/' . $file);
	/* The keys of the definition map. */
	$at = strpos($s, 'SkSfx.define(');
	$defined = array();
	if ($at !== false) {
		$open = strrpos(substr($s, 0, $at), '{');
		$block = $open === false ? '' : substr($s, $open, $at - $open);
		if (preg_match_all('~^\s*([A-Za-z][A-Za-z0-9]*)\s*:\s*\[~m', $block, $dm)) {
			foreach ($dm[1] as $k) $defined[$k] = true;
		}
	}
	ok(count($defined) >= 10,
	   $name . ' defines only ' . count($defined) . ' cues, so this check is reading the wrong '
	 . 'block and would pass on anything');
	/* Every name actually asked for. */
	$asked = array();
	if (preg_match_all("~playSound\(\s*'([A-Za-z0-9]+)'~", $s, $pm)) {
		foreach ($pm[1] as $k) $asked[$k] = true;
	}
	ok(count($asked) > 0, $name . ' never asks for a cue by name');
	foreach (array_keys($asked) as $k) {
		ok(isset($defined[$k]),
		   $name . " plays '" . $k . "', which is not in its sound definition -- that is "
		 . 'silence with no error, which looks exactly like the fault being fixed');
	}
}

echo "\nthe engine ships with what it needs\n";
$lib = (string) @file_get_contents(__DIR__ . '/sk-sfx.php');
ok($lib !== '', 'sk-sfx.php could not be read');
ok(strpos($lib, 'decodeAudioData') !== false,
   'the engine no longer decodes buffers, which is the entire difference from the path that '
 . 'was unreliable');
ok(strpos($lib, "addEventListener(ev, function once()") !== false,
   'nothing unlocks the context on a gesture, so the first move of the game is silent');
ok(strpos($lib, 'createBufferSource') !== false, 'the buffer path is gone');
ok(strpos($lib, 'new Audio(def[0])') !== false,
   'the element fallback is gone -- a browser with no Web Audio would have no sound at all '
 . 'rather than the sound it had before');
ok(strpos($lib, 'localStorage') !== false, 'the settings are not remembered between visits');
/* Included twice on one page would define the engine twice and lose the
   first one's state. */
ok(strpos($lib, "if (defined('SK_SFX_DONE')) return;") !== false,
   'the file can be included twice, which rebuilds the engine and drops whatever the first '
 . 'copy had loaded');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
