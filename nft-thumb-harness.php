<?php
/**
 * nft-thumb-harness.php -- CLI only. Real files, real resizes, no network.
 *
 * WHY THE PICTURES MATTER THIS MUCH. Three reports, each a step further
 * in: tap Manage on the Barracks, touch nothing, and an iPhone is back on
 * whatever page it was on before. Every soldier card renders the NFT at
 * 1000x941 inside a 64px box -- 570KB on the wire and 3.8MB of decoded
 * bitmap each -- and ten of them in one burst, on a realms page already
 * carrying 153MB of decoded images, is what takes the tab away.
 *
 * SO THE ONLY FAILURE THAT MATTERS HERE IS A SILENT ONE. A thumb that is
 * not actually smaller, a thumb that is never made, a thumb served for a
 * picture that has since changed, or a function that breaks a URL it
 * should have left alone. Each of those looks like success from the
 * outside, so every check below makes a real file and measures it.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/lib/nft-thumb.php';

echo "there is something to resize with\n";
ok(nft_thumb_available(),
   'neither Imagick nor GD is here, so every thumb falls back to the full-size picture and '
 . 'nothing below proves anything');
ok(in_array(nft_thumb_engine(), array('imagick', 'gd'), true), 'no engine was named');
echo "      (engine: " . nft_thumb_engine() . ")\n";

/* A throwaway project/collection pair, cleaned up at the end. */
$proj = 999; $coll = 999;
$dir  = __DIR__ . '/images/nfts/' . $proj . '/' . $coll;
@mkdir($dir, 0775, true);
ok(is_dir($dir), 'the test directory could not be made');
$made = array();
$mk = function ($hex, $w, $h, $ext = 'jpg') use ($dir, &$made) {
	$f = $dir . '/' . $hex . '.' . $ext;
	$im = imagecreatetruecolor($w, $h);
	imagefill($im, 0, 0, imagecolorallocate($im, 12, 120, 90));
	/* Some detail, so a resize cannot be mistaken for a copy. */
	imagefilledellipse($im, (int)($w/2), (int)($h/2), (int)($w/3), (int)($h/3),
	                   imagecolorallocate($im, 240, 80, 40));
	if ($ext === 'png') imagepng($im, $f); else imagejpeg($im, $f, 92);
	$made[] = $f;
	return $f;
};
$url_of = function ($hex, $ext = 'jpg') use ($proj, $coll) {
	return '/staking/images/nfts/' . $proj . '/' . $coll . '/' . $hex . '.' . $ext;
};

echo "\nthe thumb is real, square, and very much smaller\n";
$h1 = str_repeat('a', 32);
$src = $mk($h1, 1000, 941);
$srcBytes = filesize($src);
$out = nft_thumb($url_of($h1));
$thumb = nft_thumb_path($src);
ok(is_file($thumb), 'no thumb was written for a locally cached picture, which is the whole job');
ok(strpos($out, '_' . NFT_THUMB_W . '.jpg') !== false,
   'the returned URL does not point at the thumb, so the page still asks for the full size');
$size = is_file($thumb) ? getimagesize($thumb) : array(0, 0);
ok($size[0] === NFT_THUMB_W && $size[1] === NFT_THUMB_W,
   'the thumb is ' . $size[0] . 'x' . $size[1] . ', not ' . NFT_THUMB_W . ' square -- the card '
 . 'shows these with object-fit: cover, so a non-square thumb is a different crop');
/*
 * THE NUMBER THIS EXISTS FOR. Decoded bitmap, not file size: the file is
 * what travels, the bitmap is what iOS counts.
 */
$srcDecoded   = 1000 * 941 * 4;
$thumbDecoded = $size[0] * $size[1] * 4;
ok($thumbDecoded > 0 && $srcDecoded / $thumbDecoded > 20,
   'the thumb saves only ' . round($srcDecoded / max(1, $thumbDecoded))
 . 'x of decoded memory, where the fault needs about fifty');
ok(is_file($thumb) && filesize($thumb) < $srcBytes,
   'the thumb is not smaller on the wire than the picture it replaces');

echo "\nmade once, then served as a file\n";
$before = filemtime($thumb);
clearstatcache();
$again = nft_thumb($url_of($h1));
ok($again === $out, 'the second call returned a different URL');
ok(filemtime($thumb) === $before,
   'the thumb was rebuilt on a request that already had one, so every page view pays to '
 . 'resize the same pictures again');

echo "\na picture that changed does not keep its old thumb\n";
/*
 * Art gets re-cached when a collection reveals or an artist replaces a
 * file (ensureNFTImageCached writes the same path), so a thumb older than
 * its source is a picture of something that no longer exists.
 */
touch($thumb, time() - 7200);
touch($src, time() - 60);
clearstatcache();
nft_thumb($url_of($h1));
clearstatcache();
ok(filemtime($thumb) > time() - 30,
   'a thumb older than the picture it came from was served anyway, so a refreshed NFT keeps '
 . 'showing the art it used to have');

echo "\nand anything that is not one of ours is handed straight back\n";
foreach (array(
	'https://ipfs.io/ipfs/QmSomething'            => 'a gateway URL',
	'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4='  => 'an inline SVG',
	'/staking/images/nfts/1/1/../../../../db.php' => 'a path with a traversal in it',
	/* An IMAGE extension on a traversal: the one above is refused by its
	   .php either way, so on its own it proves nothing about the path
	   pattern. This one is only refused because the filename has to be
	   32 hex characters. */
	'/staking/images/nfts/1/1/../../../../secret.jpg' => 'a traversal wearing an image extension',
	'/staking/images/nfts/1/1/not-a-hash-name.jpg'    => 'a cached-shaped path with a free-text name',
	'/staking/images/themes/38.jpg'               => 'an image outside the NFT cache',
	'icons/skull.png'                             => 'the placeholder',
	''                                            => 'an empty string',
) as $in => $what) {
	ok(nft_thumb($in) === $in, $what . ' was rewritten, when it has to be returned untouched');
}
/*
 * A URL of the right shape whose file is not there must not produce a URL
 * for a thumb that cannot exist -- AND must not spend the budget trying.
 * Checking only the return value passes whether or not the source is
 * tested for, because the resize fails anyway; what separates them is
 * whether a page full of missing pictures burns its whole allowance
 * before reaching a real one.
 */
$ghost = $url_of(str_repeat('f', 32));
ok(nft_thumb($ghost) === $ghost,
   'a cached-looking URL with no file behind it was rewritten, which would turn a missing '
 . 'picture into a missing picture at a different address');
$hexReal = str_repeat('c', 32);
$realSrc = $mk($hexReal, 400, 400);
for ($i = 0; $i < NFT_THUMB_BUDGET + 2; $i++) nft_thumb($url_of(str_repeat('f', 32)));
$afterGhosts = nft_thumb($url_of($hexReal));
$made[] = nft_thumb_path($realSrc);
ok($afterGhosts !== $url_of($hexReal),
   'missing pictures spent the resize budget, so a roster with a few uncached NFTs in it '
 . 'leaves the real ones at full size');

/*
 * AND A TRAVERSAL THAT POINTS AT A FILE THAT REALLY EXISTS.
 *
 * Every refusal above is also refused by is_file(), so on their own they
 * prove nothing about the filename rule -- mutation said so: loosening
 * the 32-hex name to anything at all still passed. This one puts a real
 * image where a traversal can reach it, so only the pattern stands
 * between the resizer and writing a thumb outside the NFT cache.
 */
$outside = __DIR__ . '/images/nfts/nft-thumb-harness-probe.jpg';
$pim = imagecreatetruecolor(300, 300);
imagefill($pim, 0, 0, imagecolorallocate($pim, 5, 5, 5));
imagejpeg($pim, $outside, 80);
$escape = '/staking/images/nfts/' . $proj . '/' . $coll . '/../../nft-thumb-harness-probe.jpg';
ok(nft_thumb($escape) === $escape,
   'a traversal to a file that exists was accepted, so the resizer can be pointed at any '
 . 'image on the server and will write its thumb beside it');
ok(!is_file(__DIR__ . '/images/nfts/nft-thumb-harness-probe_' . NFT_THUMB_W . '.jpg'),
   'a thumb was written outside the NFT cache');
@unlink($outside);
@unlink(__DIR__ . '/images/nfts/nft-thumb-harness-probe_' . NFT_THUMB_W . '.jpg');

echo "\nthe card never asks for art we do not hold\n";
/*
 * "The page should load even if his NFTs aren't cached" -- and by page he
 * meant the Barracks dialog. Art that has never been through the image
 * cache comes back from getIPFS() as an IPFS URL, so the card pulled
 * FULL-SIZE art off somebody else's host into a 64px box. That is the
 * same spike the thumbs exist to remove and the one case they cannot
 * touch, because nft_thumb() can only shrink a picture we hold.
 *
 * So a picture we do not hold is drawn as the placeholder and the row
 * carries the id, for the dialog to cache afterwards. RUN, because every
 * branch here is a different answer that looks the same in the source.
 */
$hexHeld = str_repeat('e', 32);
$mk($hexHeld, 1000, 941);
list($cs, $heal) = nft_card_src($url_of($hexHeld));
ok(strpos($cs, '_' . NFT_THUMB_W . '.jpg') !== false && $heal === false,
   'art we hold is not served as a thumb, or is marked as needing caching when it does not');

list($cs, $heal) = nft_card_src('https://ipfs.filebase.io/ipfs/bafybeig7i6sgj5szte');
ok($cs === NFT_THUMB_PLACEHOLDER,
   'a gateway URL is still handed to the card, which is full-size art from somebody else\'s '
 . 'host in a 64px box -- the exact thing that takes an iPhone off the dialog');
ok($heal === true, 'art we do not hold is not flagged for caching, so it never arrives');

list($cs, $heal) = nft_card_src($url_of(str_repeat('0', 32)));
ok($cs === NFT_THUMB_PLACEHOLDER && $heal === true,
   'a cached-shaped URL with no file behind it renders a broken picture instead of asking for '
 . 'the art');

list($cs, $heal) = nft_card_src('data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=');
ok(strpos($cs, 'data:image') === 0 && $heal === false,
   'an inline SVG was replaced by the placeholder. It is already tiny and there is nothing to '
 . 'cache, so hiding it loses artwork for no gain');

list($cs, $heal) = nft_card_src('');
ok($cs === NFT_THUMB_PLACEHOLDER && $heal === false,
   'an empty source asks the server to cache nothing, over and over');

echo "\nthe per-request budget is real\n";
/*
 * Resizing a whole roster in one page load is its own stall, so a request
 * makes a few and hands back originals for the rest. Without the budget
 * the first load of a big Barracks is ten resizes deep.
 */
$left = 0;
for ($i = 0; $i < NFT_THUMB_BUDGET + 3; $i++) {
	$hex = str_pad(dechex(0xb0 + $i), 32, '0', STR_PAD_LEFT);
	$f = $mk($hex, 600, 600);
	$r = nft_thumb($url_of($hex));
	if ($r === $url_of($hex)) $left++;
	$made[] = nft_thumb_path($f);
}
ok($left >= 3,
   'the budget did not stop at ' . NFT_THUMB_BUDGET . ' resizes in one request -- ' . $left
 . ' of the extras were refused, and a page that resizes a whole roster at once trades one '
 . 'stall for another');

echo "\nthe healer does not lock the player out of their own site\n";
echo "\nthe request-wide clock, which is the budget that actually binds\n";
/*
 * REPORTED: the Barracks took a full minute to open, once, and was
 * instant afterwards. That shape -- expensive the first time, free after
 * -- is this function and nothing else in that request.
 *
 * TWELVE IMAGES AT TWENTY SECONDS EACH WAS A FOUR-MINUTE BUDGET. The
 * count was the only ceiling, and the Imagick path allows each picture
 * RESOURCETYPE_TIME before giving up on it, so a handful of awkward
 * images could own the request while the player watched a loading bar.
 * "Imagick time limit exceeded" has been seen on this platform already.
 *
 * A COUNT CANNOT BOUND THIS: the cost per image is not bounded, because
 * these are somebody else's PNGs at whatever size they minted them. The
 * numbers are read OUT and multiplied here rather than matched, so
 * raising either one has to be a decision about how long a page may stall
 * and not a number changed in isolation.
 */
$lib = (string) @file_get_contents(__DIR__ . '/lib/nft-thumb.php');
ok($lib !== '', 'lib/nft-thumb.php could not be read');
ok(defined('NFT_THUMB_MS'),
   'there is no wall-clock budget, so the only ceiling is a COUNT of images -- and a count '
 . 'cannot bound work whose cost per item is somebody else\'s choice of resolution');
$perImage = preg_match('~RESOURCETYPE_TIME, (\d+)\)~', $lib, $m) ? (int)$m[1] : 0;
ok($perImage > 0, 'the per-image Imagick time limit could not be read');
ok($perImage <= 5,
   'one picture may hold the request for ' . $perImage . ' seconds. Three of those is the '
 . 'minute that was reported, and no player waits that long for a modal');
ok(NFT_THUMB_MS <= 4000,
   'the whole-request ceiling is ' . NFT_THUMB_MS . 'ms, which is longer than somebody will '
 . 'wait before deciding the page is broken');
/*
 * THE WORST CASE IS THE PRODUCT, and it is the number that was wrong.
 * Twelve times twenty is 240 seconds; the clock is what makes the real
 * ceiling the clock plus one image.
 */
$worst = NFT_THUMB_MS + $perImage * 1000;
ok($worst <= 10000,
   'the worst a cold page can spend making thumbs is ' . round($worst / 1000) . 's (the '
 . 'request clock plus the one picture already running when it expires). It was '
 . (NFT_THUMB_BUDGET * 20) . 's, which is where the reported minute came from');
/* CHECKED BEFORE THE WORK. Testing after it still lets the last picture
   run its full per-image limit past the deadline. */
ok(preg_match('~if \(\(microtime\(true\) - \$began\) \* 1000 >= NFT_THUMB_MS\) return \$url;\s*\n\s*\$spent\+\+;~', $lib) === 1,
   'the clock is not checked immediately before the resize, so a picture can start after the '
 . 'deadline and run its whole per-image limit past it');

/*
 * REPORTED AS A PAGE THAT WOULD NOT OPEN, with the platform's own stall
 * notice: "the request is most likely stuck rather than refused". It was
 * stuck, and not on anything slow -- the page returned its HTML in 217ms
 * when asked directly.
 *
 * PHP holds an exclusive lock on the session file for a whole request.
 * ajax/cache-nft-image.php races IPFS gateways and then resizes what
 * comes back, up to half a minute by its own budget, and the realms
 * screen asks it for missing artwork one NFT at a time -- so a staker
 * whose art is not cached has a queue of these, and every page load they
 * attempt meanwhile waits behind the lock.
 *
 * The file never reads the session at all, so closing it costs nothing.
 */
$heal = (string) @file_get_contents(__DIR__ . '/ajax/cache-nft-image.php');
ok($heal !== '', 'the caching endpoint could not be read');
ok(strpos($heal, 'session_write_close()') !== false,
   'the caching endpoint holds the session lock for its whole run. It can take thirty seconds '
 . 'and the page fires one per missing picture, so the player cannot open anything until they '
 . 'drain');
$closeAt = strpos($heal, 'session_write_close()');
$workAt  = strpos($heal, 'cacheNFTImage(');
ok($closeAt !== false && $workAt !== false && $closeAt < $workAt,
   'the session is released after the slow work rather than before it, which is the same as '
 . 'not releasing it');
ok(strpos($heal, '$_SESSION') === false,
   'the endpoint reads the session after closing it, which is a warning and an empty array');

echo "\nthe soldier screens actually use it\n";
foreach (array('ajax/get-barracks.php', 'ajax/get-armory.php', 'ajax/get-crypt.php',
               'ajax/get-tower.php', 'ajax/get-portal-report.php',
               'ajax/get-eligible-nfts.php') as $f) {
	$s = (string) @file_get_contents(__DIR__ . '/' . $f);
	ok($s !== '', $f . ' could not be read');
	ok(strpos($s, 'nft-thumb.php') !== false,
	   $f . ' does not require the thumbnailer, so it renders the full-size picture');
	ok(preg_match('~list\(\$img_src, \$img_heal\) = nft_card_src\(getIPFS\(~', $s) === 1,
	   $f . ' still hands a raw getIPFS() URL to the card -- for uncached art that is full-size '
	 . 'art from a gateway in a 64px box, which is what the dialog dies on');
	ok(strpos($s, 'data-heal') !== false,
	   $f . ' does not mark the pictures it could not show, so the dialog cannot ask for them '
	 . 'and they stay placeholders for good');
	ok(strpos($s, 'data-nft-id') !== false,
	   $f . ' does not carry the nft id, so there is nothing to ask the cache endpoint for');
}

/*
 * AND THE MISSIONS ROSTER, which is the biggest of the lot.
 *
 * REPORTED: "Once there's a full bar of soldier icons, it just can't
 * handle it!" The Barracks fix above was for TEN cards. The mission
 * drawer draws one per IDLE NFT in the project, so it can ask for a
 * whole collection in one go -- 38 for the player who reported it,
 * measured at 1000x1050 and ~4MB of decoded bitmap each.
 *
 * It is a JSON payload rather than markup, so the heal flag rides in
 * the squad row and the drawer puts it on the <img>.
 */
$msLib = (string) @file_get_contents(__DIR__ . '/missions-lib.php');
ok($msLib !== '', 'missions-lib.php could not be read');
ok(strpos($msLib, 'lib/nft-thumb.php') !== false,
   'missions-lib.php does not require the thumbnailer, so the drawer renders full-size art');
ok(preg_match('~list\(\$sq_img, \$sq_heal\) =\s*nft_card_src\(getIPFS\(~', $msLib) === 1,
   'the mission squad still hands a raw getIPFS() URL to the drawer -- one per idle NFT, '
 . 'full-size, which is what takes a phone off the page');
ok(preg_match("~'heal'\s*=>~", $msLib) === 1,
   'the squad row carries no heal flag, so uncached art can never fill itself in');

$msPage = (string) @file_get_contents(__DIR__ . '/missions.php');
/* ANCHORED ON THE EMITTER, not the bare attribute: msHealArt() SELECTS
   on img[data-heal="1"], so a check for the plain string matches the
   reader and passes with the writer deleted. */
ok(strpos($msPage, '(s.heal ? \' data-heal="1"\' : \'\')') !== false,
   'the drawer drops the heal flag, so the roster cannot ask for the art it could not show');
ok(strpos($msPage, 'function msHealArt(') !== false,
   'nothing heals the drawer art, so a never-cached picture stays a placeholder for good');
ok(strpos($msPage, 'setTimeout(next, 250)') !== false,
   'the heal fires every request at once -- the cache endpoint is rate-limited and would '
 . 'refuse all but the first');
ok(strpos($msPage, 'r.card || r.url') !== false,
   'the heal swaps in r.url first, which is the FULL-SIZE file it just wrote, into a 60px box');
ok(preg_match('~width="128" height="128"~', $msPage) === 1,
   'the drawer icons have no intrinsic size, so the browser lays out the grid once per image');

/*
 * AND REALM GUARDIANS, which is the worst case of the three.
 *
 * REPORTED: "realms still kicks me almost immediately... I didn't have
 * any trouble playing it until the 'faster' update." The pacing is not
 * what did it: this page took up to FORTY full-size NFTs as unit
 * sprites a few dozen pixels across, beside two canvases and a sound
 * bank, on a phone.
 *
 * NO THUMB MEANS NO ART here, which is this file's own existing rule --
 * its comment already says a unit that cannot render is worse than a
 * plain marker -- so the worst case is forty 128px JPEGs rather than
 * forty full-size PNGs.
 */
require_once __DIR__ . '/harness-strip.php';
/* COMMENTS STRIPPED. guardians.php explains at the top WHY it loads the
   thumbnailer, so an unstripped check matches the explanation and passes
   with the require commented out -- which is exactly how it behaved the
   first time this was mutated. */
$rgSrc = harness_strip_comments((string) @file_get_contents(__DIR__ . '/guardians.php'));
ok($rgSrc !== '', 'guardians.php could not be read');
ok(strpos($rgSrc, "require_once __DIR__ . '/lib/nft-thumb.php';") !== false,
   'guardians.php does not require the thumbnailer, so unit art is the full-size file');
ok(strpos($rgSrc, '$small = nft_thumb($full);') !== false,
   'the unit art is not thumbnailed -- forty 1000x1050 PNGs is over a hundred megabytes of '
 . 'decoded bitmap next to the canvases');
ok(strpos($rgSrc, 'if ($small === $full) continue;') !== false,
   'a picture that could not be shrunk is shipped at full size anyway, so one spent budget '
 . 'puts the whole roster back to where it was');
/* AND THE RAW PATH IS NOT HANDED STRAIGHT TO THE UNIT. */
$rgUnit = substr($rgSrc, strpos($rgSrc, '$rg_units[] = array('), 220);
ok(strpos($rgUnit, "'img'  => $small") !== false || strpos($rgUnit, "'img'  => \$small") !== false,
   'the unit takes something other than the shrunk URL');

/* Put the tree back exactly as it was. */
foreach ($made as $f) @unlink($f);
@array_map('unlink', (array) glob($dir . '/*'));
@rmdir($dir);
@rmdir(dirname($dir));
ok(!is_dir($dir), 'the test directory was left behind under images/nfts');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
