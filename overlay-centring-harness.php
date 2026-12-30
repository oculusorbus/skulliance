<?php
/**
 * overlay-centring-harness.php -- no overlay may centre its own overflow.
 *
 * THE SAME BUG, FOUR TIMES, each reported from a phone and each fixed in
 * its own file:
 *
 *   the Fighter panel      "the modal opened with its top edge off the
 *                          top of the screen"
 *   the collection modal   "it appears off the top of the screen on click
 *                          requiring a scroll up to see it"
 *   Connect Wallet         found while making it eight tiles tall
 *   the trait drop modal   "Arena trait reward modals are showing off
 *                          centre"
 *
 * ONE RULE, STATED ONCE. `align-items:center` on a fixed overlay
 * distributes the excess EQUALLY above and below, and a fixed element has
 * nothing above its top edge -- there is no scrolling up to somewhere that
 * does not exist. Measured in a browser on the Fighter panel: a 1400px
 * panel in an 844px veil lands at top:-278px under `center` and at 0 under
 * `flex-start` or `safe center`.
 *
 * THE FIX IS TWO DECLARATIONS IN ORDER plus a scrollable veil. `safe
 * center` centres while the content fits and behaves as flex-start the
 * moment it does not; a browser too old to parse it keeps the flex-start
 * above it. Dropping the flex-start line puts those browsers back on the
 * initial value, `stretch`, so the ORDER is the mechanism, not a style.
 *
 * WHY THIS FILE EXISTS RATHER THAN A FIFTH COPY of the assertion: the
 * check belongs to the pattern, not to any one modal. A new overlay added
 * tomorrow is covered by adding one line to $VEILS.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

/*
 * file => selector of the fixed, full-viewport overlay.
 *
 * Only overlays that CENTRE something are listed: an overlay that
 * deliberately pins its content to the top has nothing to get wrong.
 */
$VEILS = array(
	array('dhcmint.php',            '#dm-done{',      'the mint celebration'),
	array('dhc-dropmodal.php',      '#dhcdrop-veil{', 'the trait drop modal'),
	array('my-nfts.php',            '.nftd-veil{',    'the NFT panel'),
	array('my-nfts.php',            '.mn-cache-veil{','the save-artwork panel'),
	/* The Fighter panel's veil is in the modal partial, not on the gallery
	   page that opens it -- pointing this at dhcgallery.php found nothing
	   and happily reported three passes about a file with no veil in it. */
	array('dhc-fighter-modal.php',  '#dhcg-veil{',    'the Fighter panel'),
);
/*
 * THE WALLET MODAL IS NOT IN THAT LIST, and it is not an omission. It
 * centres with top:50% and translate(-50%,-50%) rather than with a flex
 * veil, so there is no align-items to get wrong -- what it needs instead
 * is a cap, or the same translate puts half the excess above the screen.
 * That is asserted below as its own pattern.
 */

foreach ($VEILS as $v) {
	list($file, $sel, $label) = $v;
	$src = @file_get_contents(__DIR__ . '/' . $file);
	if ($src === false) { ok(false, "$file could not be read"); continue; }
	$at = strpos($src, $sel);
	if ($at === false) {
		/* The gallery's veil lives in an included partial; follow the
		   selector rather than hardcoding which file holds it. */
		ok(false, "$label: '$sel' is not in $file any more, so nothing below is being checked");
		continue;
	}
	$rule = substr($src, $at, strpos($src, '}', $at) - $at);
	echo "\n-- $label ($file) --\n";

	/*
	 * THE INVARIANT IS "NEVER BARE center", not "always use the pair".
	 *
	 * Plain flex-start is equally correct and the NFT panel uses it: a
	 * top-aligned overlay cannot put anything above the top edge, it just
	 * never centres on a tall screen. Demanding the pair everywhere
	 * failed that panel for doing the right thing a different way, which
	 * is a harness telling a correct file it is wrong.
	 */
	$bare = preg_match('~align-items:\s*center~', $rule);
	ok(!$bare,
	   "$label centres its own overflow, so on any screen it does not fit the top edge goes "
	 . 'above a fixed element and cannot be scrolled to');
	$fs = strpos($rule, 'align-items:flex-start');
	$sc = strpos($rule, 'align-items:safe center');
	ok($fs !== false,
	   "$label has no top-aligned value at all, so a browser that cannot parse the rest "
	 . 'falls back to stretch');
	/* Centring is optional; getting it wrong is not. */
	if ($sc !== false)
		ok($fs < $sc,
		   "$label declares `safe center` BEFORE its flex-start fallback, so the fallback "
		 . 'wins everywhere and the modal never centres');
	ok(preg_match('~overflow(-y)?:\s*auto~', $rule),
	   "$label cannot scroll, so content taller than the veil has nowhere to go even "
	 . 'top-aligned');
}

/*
 * AND THE SAFE AREA, for the overlays that are the viewport.
 *
 * body carries env(safe-area-inset-*) for the document, but a
 * position:fixed element IS the viewport -- notch, status bar and home
 * indicator included -- so it has to pad itself or its first and last rows
 * sit under the furniture. Only asserted for the drop modal, which is the
 * one that opens over a game in full screen.
 */
echo "\n-- the wallet modal, which centres a different way --\n";
$css = harness_strip_comments(file_get_contents(__DIR__ . '/dist/flexbox.css'));
$at  = strpos($css, '#wallet-modal {');
$wm  = $at === false ? '' : substr($css, $at, strpos($css, '}', $at) - $at);
ok($wm !== '', '#wallet-modal has no rule in dist/flexbox.css');
if ($wm !== '') {
	ok(strpos($wm, 'translate(-50%, -50%)') !== false,
	   'the wallet modal no longer centres by translate, so the cap below is guarding the '
	 . 'wrong mechanism');
	ok(strpos($wm, 'max-height') !== false,
	   'a translate-centred modal with no max-height puts half of any excess above the top '
	 . 'of the screen, which is the flex bug by another route');
	ok(preg_match('~overflow-y:\s*auto~', $wm),
	   'and it cannot scroll, so a capped modal simply hides its own tail');
}

echo "\n-- the drop modal pads itself past the notch --\n";
$dm   = file_get_contents(__DIR__ . '/dhc-dropmodal.php');
$rule = substr($dm, strpos($dm, '#dhcdrop-veil{'),
               strpos($dm, '}', strpos($dm, '#dhcdrop-veil{')) - strpos($dm, '#dhcdrop-veil{'));
ok(strpos($rule, 'env(safe-area-inset-top') !== false,
   'the veil does not pad past the status bar, so a modal that fills the screen puts its '
 . 'first row underneath it');
ok(strpos($rule, 'env(safe-area-inset-bottom') !== false,
   'and nothing keeps the buttons clear of the home indicator');
ok(strpos($rule, 'overscroll-behavior:contain') !== false,
   'scrolling the veil to its end scrolls the game behind it');

echo "\n-- and no NEW overlay joins the backlog --\n";
/*
 * A RATCHET, NOT A SWEEP, and the number is a debt marker.
 *
 * Scanning for the pattern finds 31 rules that centre inside a fixed,
 * full-viewport flex box. Most are LOADERS -- a spinner cannot overflow a
 * screen, so `center` is right for them and "fix all 31" would be a
 * change with no reader behind it. The ones that matter hold a panel, and
 * those are listed above by name because somebody checked each.
 *
 * What this stops is the list GROWING: a new modal written from the same
 * instinct fails here on the day it is added, which is the only moment
 * the fix is cheap. Lower the number when you clear one; never raise it.
 */
$scan = 0; $found = array();
foreach (array_merge(glob(__DIR__ . '/*.php'), glob(__DIR__ . '/dist/*.css'),
                     glob(__DIR__ . '/lib/*.php')) as $f) {
	if (strpos($f, 'harness') !== false) continue;
	$body = @file_get_contents($f);
	if ($body === false) continue;
	if (preg_match_all('~([#.][A-Za-z0-9_-]+)\s*\{([^{}]*)\}~', $body, $ms, PREG_SET_ORDER)) {
		foreach ($ms as $m) {
			$flat = preg_replace('~\s+~', '', $m[2]);
			if (strpos($flat, 'position:fixed') === false) continue;
			if (strpos($flat, 'inset:0') === false) continue;
			if (strpos($flat, 'align-items:center') === false) continue;
			$scan++; $found[] = basename($f) . ' ' . $m[1];
		}
	}
}
$CEILING = 31;
ok($scan <= $CEILING,
   'the number of overlays centring inside a fixed full-viewport box went from ' . $CEILING
 . ' to ' . $scan . ": " . implode(', ', array_slice($found, 0, 6))
 . ' -- a new one was written with align-items:center, which puts its top edge off the '
 . 'screen on anything it does not fit');
if ($scan < $CEILING)
	echo "      (down to $scan -- lower \$CEILING in this file to lock it in)\n";

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
