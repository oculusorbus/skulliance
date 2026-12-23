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
