<?php
/**
 * nft-art-weight-harness.php -- full-size NFT art never goes in a small box.
 *
 * ---------------------------------------------------------------------
 * WHY THIS FILE EXISTS: THE SAME BUG, FOUR TIMES.
 * ---------------------------------------------------------------------
 * ASKED FOR, after the fourth: "Fix it once and for all so that the
 * slowest of connections doesn't lock up the browser."
 *
 * A cached NFT picture on this platform is the artist's file. Measured
 * on the live server: 1000x1050, 1.1-1.4MB on the wire, and about 4.0MB
 * of DECODED bitmap -- decoded size is what matters, because it is what
 * sits in the tab whatever the connection did. Thirty of them is more
 * than a phone tab is given, and the tab is killed with no error in the
 * console and nothing in the server log.
 *
 * It has now been found and fixed in four places, each time by somebody
 * reporting that a screen "kicks me out":
 *
 *   The Barracks     rlHealArt()'s note: "full-size art in a 64px box,
 *                    3.8MB of decoded bitmap each, and ten of them is
 *                    what was taking iPhones off this screen entirely."
 *   The mission      one per IDLE NFT -- a whole collection at once.
 *     roster         38 for the player who reported it.
 *   Realm Guardians  up to forty soldier sprites, beside two canvases
 *                    and a sound bank.
 *   my-nfts          fixed earlier, and the only one that was already
 *                    right when this was written.
 *
 * Four times is not four mistakes, it is a missing rule. THIS IS THE
 * RULE: a screen that can show more than a couple of NFT pictures asks
 * a thumbnailer for them. Not the artist's file.
 *
 * ---------------------------------------------------------------------
 * WHAT IT CHECKS, AND WHAT IT DELIBERATELY DOES NOT.
 * ---------------------------------------------------------------------
 * The thumbnailers are nft_card_src(), nft_thumb() and mn_thumb_art().
 * A file that renders MANY pictures must reach one of them. A file that
 * shows ONE picture large -- a dossier, a lightbox, the yearly recap --
 * should not, and is listed below with the reason, so the list is a
 * record of decisions rather than a pile of exceptions.
 *
 * It reads source rather than rendering, because the fault is a URL
 * choice and that is visible in the text. It is a floor, not a proof:
 * it cannot see a new page nobody adds to the list. What it does catch
 * is the specific regression that has now happened four times -- a
 * known many-picture screen quietly going back to the full-size file.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }
function head($t) { echo "\n$t\n"; }

require_once __DIR__ . '/harness-strip.php';

/*
 * THE SCREENS THAT CAN SHOW MANY, and what each must reach.
 *
 * Named one by one on purpose. A glob over the repo would either miss
 * the next page or flag every single-picture screen, and both of those
 * train somebody to ignore the result.
 */
$many = array(
	'ajax/get-tower.php'      => 'nft_card_src(',
	'ajax/get-crypt.php'      => 'nft_card_src(',
	'ajax/get-armory.php'     => 'nft_card_src(',
	'ajax/get-eligible-nfts.php' => 'nft_card_src(',
	'ajax/get-portal-report.php' => 'nft_card_src(',
	'missions-lib.php'        => 'nft_card_src(',
	'guardians.php'           => 'nft_thumb(',
	'lib/my-nfts-lib.php'     => 'mn_thumb_art(',
);

head('every screen that can show a roster asks for a small copy');
foreach ($many as $file => $need) {
	$src = harness_strip_comments((string) @file_get_contents(__DIR__ . '/' . $file));
	ok($src !== '', $file . ' could not be read');
	if ($src === '') continue;
	ok(strpos($src, $need) !== false,
	   $file . ' no longer calls ' . $need . ') -- it can put a whole roster of full-size '
	 . 'pictures on one screen, which is what takes a phone off it');
}

/*
 * AND THE THUMBNAILERS THEMSELVES STILL SHRINK.
 *
 * Each returns the ORIGINAL when it cannot make a thumb, which is the
 * right failure -- hiding art we hold would be worse than one heavy
 * picture -- and it also means a broken thumbnailer looks exactly like
 * a working one to every check above. So the width is pinned here.
 */
head('a thumb is actually small');
require_once __DIR__ . '/lib/nft-thumb.php';
ok(defined('NFT_THUMB_W') && NFT_THUMB_W > 0 && NFT_THUMB_W <= 256,
   'NFT_THUMB_W is ' . (defined('NFT_THUMB_W') ? NFT_THUMB_W : 'undefined')
 . ' -- a "thumb" at that size is the problem again under a different name');
$thumbLib = harness_strip_comments((string) @file_get_contents(__DIR__ . '/lib/nft-thumb.php'));
ok(strpos($thumbLib, 'function nft_card_src(') !== false,
   'nft_card_src() is gone, and every roster above calls it');
ok(strpos($thumbLib, 'function nft_thumb(') !== false, 'nft_thumb() is gone');
/* THE HEAL FLAG IS THE SECOND HALF. Art that has never been cached has
   no thumb to serve, and the answer is a placeholder the page can fill
   in afterwards -- not the artist's file from a gateway. */
ok(strpos($thumbLib, 'NFT_THUMB_PLACEHOLDER') !== false,
   'there is no placeholder, so a never-cached picture is served full size from a gateway');

/*
 * ONE PICTURE, LARGE, ON PURPOSE. These are not oversights: a dossier
 * and a recap are showing the artwork AS artwork. Listed so that the
 * absence of a thumbnailer in them reads as a decision.
 */
head('the single-picture screens are listed, not forgotten');
$oneBig = array(
	'ajax/nft-dossier.php' => 'one NFT, shown as the artwork it is',
	'lib/wrapped-lib.php'  => 'the yearly recap, a handful of pictures at full width',
	'profile.php'          => 'one avatar and one featured piece',
);
foreach ($oneBig as $file => $why) {
	ok(is_file(__DIR__ . '/' . $file), $file . ' is gone, so this note is stale: ' . $why);
}

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
