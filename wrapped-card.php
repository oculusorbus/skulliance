<?php
/**
 * wrapped-card.php?u=<username>&year=N -- the picture X and Discord put
 * on a shared Yearly Recap: that player's deadliest Fighter standing
 * over their rarest traits, on their own realm.
 *
 * WHY. A shared recap carried wrapped.php's stock card, which is the
 * same image for every player who has ever posted one. The post said
 * "here is my year" over a picture of nobody's.
 *
 * NO TEXT ON THE IMAGE. There is no TTF in this repo -- see
 * dhc-arena-card.php and dhc-card.php, both of which went text-free for
 * exactly this -- and GD's bitmap fonts at 1200px look like a mistake.
 * X and Discord render og:title and og:description at full size beside
 * the card, and that is where the numbers already are.
 *
 * PUBLIC, AND IT EXPOSES NOTHING THE PAGE DOES NOT. wrapped.php?u= is
 * public the way profile.php is; this draws from the same deck and
 * takes the same gate -- a player whose visibility is not 2 gets their
 * Fighter and their traits, which are DHC art and already on the public
 * Collection, and never a piece of their NFT wallet.
 *
 * NOTHING MAY PRINT BEFORE THE IMAGE: display_errors is on
 * platform-wide and a notice in front of the JPEG header is a corrupt
 * image the crawler caches for a week.
 */
ob_start();
include_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/wrapped-lib.php';
require_once __DIR__ . '/dhcfighters-config.php';
if (is_file(__DIR__ . '/dhc-ranks.php')) require_once __DIR__ . '/dhc-ranks.php';
ob_end_clean();

const WRC_W = 1200;
const WRC_H = 630;

function wrc_fail($code = 404) {
	http_response_code($code);
	header('Content-Type: text/plain; charset=utf-8');
	header('Cache-Control: public, max-age=300');
	echo 'No card.';
	exit;
}
function wrc_send($file) {
	header('Content-Type: image/jpeg');
	header('Content-Length: ' . filesize($file));
	/* A year in progress changes, so this is not immutable the way a
	   finished battle's card is. A day is long enough that a crawler
	   is not re-rendering a 25-collector deck on every unfurl, and
	   short enough that December's card is not stuck on January. */
	header('Cache-Control: public, max-age=86400');
	readfile($file);
	exit;
}
if (!function_exists('imagecreatetruecolor')) wrc_fail(503);

/*
 * ALSO ADDRESSABLE AS A .jpg, WITH NO QUERY STRING.
 *
 *   wrapped-card.php/oculusorbus-2026.jpg
 *
 * Same endpoint, same output. It exists because an og:image that is
 * a .php with a query on it is the one structural difference between
 * this and an ordinary picture, and some link crawlers are fussier
 * about that than the specification says they should be. A URL that
 * ends in .jpg removes the question entirely.
 *
 * ?u= still works -- nothing that already points at it breaks.
 */
$who = isset($_GET['u']) ? trim((string)$_GET['u']) : '';
if ($who === '' && !empty($_SERVER['PATH_INFO'])) {
	$pi = trim((string)$_SERVER['PATH_INFO'], '/');
	$pi = preg_replace('/\.(jpe?g|png|webp)$/i', '', $pi);
	/* <username>-<year>, and a username may itself contain hyphens, so
	   the YEAR is taken off the end and the rest is the name. */
	if (preg_match('/^(.*)-(\d{4})$/', $pi, $m)) {
		$who = $m[1];
		if (!isset($_GET['year'])) $_GET['year'] = (int)$m[2];
	} else {
		$who = $pi;
	}
}
if ($who === '') wrc_fail(400);
$esc = $conn->real_escape_string($who);
$ur = $conn->query("SELECT id, username FROM users WHERE username = '$esc' LIMIT 1");
if (!$ur) wrc_fail(503);
$usr = $ur->fetch_assoc();
if (!$usr) wrc_fail();
$uid = (int)$usr['id'];

$years = wrapped_years($conn, $uid);
$year  = isset($_GET['year']) ? (int)$_GET['year'] : (int)$years[0];
if (!in_array($year, $years, true)) $year = (int)$years[0];

/*
 * CACHED ON THE DAY, not on the deck.
 *
 * Building the deck is twenty-odd collectors and well over a hundred
 * queries; a crawler that unfurls a popular post a few hundred times
 * would run all of it a few hundred times. The key carries the date so
 * the card follows the year as it fills, without the deck being built
 * to decide whether the deck has changed.
 */
/*
 * THE KEY CARRIES THIS FILE'S OWN mtime.
 *
 * It was user + year + date, so a change to how the card is DRAWN
 * did not invalidate anything: the veil bug was fixed, deployed, and
 * every card kept serving the black version until the date rolled
 * over. A render cache keyed on the inputs but not on the renderer
 * is a cache that lies after every deploy.
 */
$dir   = __DIR__ . '/dhcrenders';
$key   = substr(md5('wrapped|' . $uid . '|' . $year . '|' . date('Y-m-d')
                    . '|' . (int)@filemtime(__FILE__)
                    . '|' . WRC_W . 'x' . WRC_H), 0, 24);
$cache = $dir . '/wrapped-' . $key . '.jpg';
if (is_file($cache) && filesize($cache) > 0) wrc_send($cache);

$deck = wrapped_build($conn, $uid, $year);
if (!$deck) wrc_fail();

/* Art root, resolved the way the assembler resolves it. */
$ART = '';
foreach (array('dhc/web', 'web', 'dhc', 'traits') as $c) {
	if (is_dir(__DIR__ . '/' . $c . '/1000')) { $ART = $c; break; }
}

/** A trait's file on disk, or '' when the category has no folder. */
function wrc_art($ART, $cat, $slug, $size = 1000) {
	if ($ART === '' || $cat === '' || $slug === '') return '';
	$f = __DIR__ . '/' . $ART . '/' . (int)$size . '/' . $cat . '/' . $slug . '.png';
	return is_file($f) ? $f : '';
}
/**
 * THE TIGHT BOX AROUND WHAT IS ACTUALLY DRAWN.
 *
 * Trait art is a 1000x1000 canvas with the piece composed where it
 * sits on a Fighter -- a pair of eyes occupies a couple of hundred
 * pixels near the top and the rest is transparent. Dropped into a
 * cell whole, it reads as a speck in an empty box, which is exactly
 * how the first version of this card came out.
 *
 * Sampled every 6px rather than per pixel: this runs over a dozen
 * images and the box only has to be close, since it is padded after.
 */
function wrc_bbox($im) {
	$w = imagesx($im); $h = imagesy($im);
	$x0 = $w; $y0 = $h; $x1 = -1; $y1 = -1;
	for ($y = 0; $y < $h; $y += 6) {
		for ($x = 0; $x < $w; $x += 6) {
			if (((imagecolorat($im, $x, $y) >> 24) & 0x7F) > 100) continue;  // transparent
			if ($x < $x0) $x0 = $x;
			if ($y < $y0) $y0 = $y;
			if ($x > $x1) $x1 = $x;
			if ($y > $y1) $y1 = $y;
		}
	}
	if ($x1 < 0) return array(0, 0, $w, $h);
	$px = (int)round($w * 0.02);
	$x0 = max(0, $x0 - $px); $y0 = max(0, $y0 - $px);
	$x1 = min($w - 1, $x1 + $px); $y1 = min($h - 1, $y1 + $px);
	return array($x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1);
}

/** Draw $src into the box at its own aspect, centred, never cropped. */
function wrc_fit($dst, $src, $bx, $by, $bw, $bh, $box = null) {
	if (!$box) $box = array(0, 0, imagesx($src), imagesy($src));
	list($sx, $sy, $sw, $sh) = $box;
	if ($sw <= 0 || $sh <= 0) return;
	$k = min($bw / $sw, $bh / $sh);
	$dw = max(1, (int)round($sw * $k)); $dh = max(1, (int)round($sh * $k));
	imagecopyresampled($dst, $src, (int)round($bx + ($bw - $dw) / 2),
	                   (int)round($by + ($bh - $dh) / 2), $sx, $sy, $dw, $dh, $sw, $sh);
}

/** Load whatever GD can read, by sniffing rather than by extension. */
function wrc_load($file) {
	if ($file === '' || !is_file($file)) return null;
	$im = @imagecreatefromstring((string)@file_get_contents($file));
	return $im ?: null;
}
function wrc_card($deck, $name) {
	foreach ($deck as $c) if ($c['card'] === $name) return $c;
	return null;
}

/* ------------------------------------------------------- the canvas */
$im = imagecreatetruecolor(WRC_W, WRC_H);
imagealphablending($im, true);
imagesavealpha($im, false);
imagefilledrectangle($im, 0, 0, WRC_W, WRC_H, imagecolorallocate($im, 5, 9, 15));

/*
 * THE REALM BEHIND IT, dimmed hard. images/themes/<id>.jpg is the same
 * file realms.php paints behind the realm itself, so the card is set
 * somewhere that belongs to this player rather than on a flat panel.
 * Covered, not stretched: the art is portrait and the card is wide.
 */
$rl = wrc_card($deck, 'realms');
$bgf = '';
if ($rl && !empty($rl['realms'][0]['theme_img'])) {
	$p = __DIR__ . '/' . $rl['realms'][0]['theme_img'];
	if (is_file($p)) $bgf = $p;
}
/* The Launchpad's hero is the fallback, and it is in the repo's own
   image set rather than a theme id that may not have art yet -- the
   first card came out on flat black because the realm lookup found
   nothing and the old fallback was missing too. */
if ($bgf === '') {
	foreach (array('/images/launchpad-hero.jpg', '/images/skulliancebackground.png') as $c) {
		if (is_file(__DIR__ . $c)) { $bgf = __DIR__ . $c; break; }
	}
}
if ($bg = wrc_load($bgf)) {
	$bw = imagesx($bg); $bh = imagesy($bg);
	$sc = max(WRC_W / $bw, WRC_H / $bh);
	$dw = (int)round($bw * $sc); $dh = (int)round($bh * $sc);
	imagecopyresampled($im, $bg, (int)((WRC_W - $dw) / 2), (int)((WRC_H - $dh) / 2),
	                   0, 0, $dw, $dh, $bw, $bh);
	imagedestroy($bg);
	/*
	 * ONE PASS, AND THE ARITHMETIC MATTERS. This was four passes of a
	 * 72%-opaque black, described in the comment as "near 90%". Four
	 * of them compound: 1 - 0.28^4 is 99.4% coverage, which is not a
	 * dimmed photograph, it is a black rectangle -- and that is
	 * exactly how the card came out, with the backdrop apparently
	 * missing when it had loaded fine.
	 *
	 * 58% leaves the place readable behind the art without competing
	 * with it.
	 */
	$veil = imagecolorallocatealpha($im, 5, 9, 15, 53);
	imagefilledrectangle($im, 0, 0, WRC_W, WRC_H, $veil);
}

/*
 * THE FIGHTER, COMPOSITED THE WAY EVERY OTHER DHC SURFACE COMPOSITES
 * ONE. dhcf_layer_order() returns SLOT names and a slot is not always
 * its folder, which is what dhcf_slot_category() is for -- the same
 * two calls wrapped.php's own wr_fighter() makes.
 *
 * The deadliest one, because that is the Fighter a player would pick to
 * show somebody.
 */
$fighter = null;
$fc = wrc_card($deck, 'fighters');
if ($fc && !empty($fc['axes'])) {
	foreach (array('might', 'rarest', 'tough', 'power') as $ax) {
		foreach ($fc['axes'] as $a) {
			if (($a['key'] ?? '') === $ax && !empty($a['fighter']['traits'])) {
				$fighter = $a['fighter']; break 2;
			}
		}
	}
	if (!$fighter) {
		$a0 = reset($fc['axes']);
		if (!empty($a0['fighter']['traits'])) $fighter = $a0['fighter'];
	}
}
/*
 * COMPOSED AT FULL RESOLUTION, THEN FITTED. The layers are stacked on
 * a 1000px canvas -- the size the art is drawn at -- and the finished
 * Fighter is cropped to its own ink and scaled into the left panel.
 * Scaling each layer into a 605px box first and hoping the result sat
 * inside the card is what cut its feet off.
 */
$PAD = (int)round(WRC_H * 0.07);
$FX = $PAD; $FY = $PAD;
$FW = (int)round(WRC_W * 0.40) - $PAD;
$FH = WRC_H - $PAD * 2;
$drew = false;
if ($fighter && function_exists('dhcf_layer_order')) {
	$tr = json_decode((string)$fighter['traits'], true);
	if (is_array($tr)) {
		$lay = imagecreatetruecolor(1000, 1000);
		imagealphablending($lay, false);
		imagesavealpha($lay, true);
		imagefilledrectangle($lay, 0, 0, 1000, 1000,
		                     imagecolorallocatealpha($lay, 0, 0, 0, 127));
		imagealphablending($lay, true);
		foreach (dhcf_layer_order($tr) as $slot) {
			if (empty($tr[$slot])) continue;
			$cat = function_exists('dhcf_slot_category')
				? (string)dhcf_slot_category($slot) : (string)$slot;
			$src = wrc_load(wrc_art($ART, $cat, (string)$tr[$slot], 1000));
			if (!$src) continue;
			imagecopyresampled($lay, $src, 0, 0, 0, 0, 1000, 1000,
			                   imagesx($src), imagesy($src));
			imagedestroy($src);
			$drew = true;
		}
		if ($drew) wrc_fit($im, $lay, $FX, $FY, $FW, $FH, wrc_bbox($lay));
		imagedestroy($lay);
	}
}

/*
 * THE RAREST TRAITS BESIDE IT, mythic and legendary first -- the
 * collector already sorts by tier, so this takes them in order.
 *
 * A grid rather than a heap: at this size overlapping art reads as a
 * mess, and the point of the right-hand half is "look what they have".
 */
$pieces = array();
$tc = wrc_card($deck, 'traits');
if ($tc && !empty($tc['showcase'])) $pieces = $tc['showcase'];
if (!$pieces) {
	$dr = wrc_card($deck, 'drops');
	if ($dr) foreach ($dr['games'] as $g)
		foreach ($g['pieces'] as $pc) $pieces[] = $pc;
}
/*
 * THE TRAITS FILL THEIR CELLS, each cropped to its own ink first --
 * see wrc_bbox(). Without that a mythic pair of eyes is forty pixels
 * of detail adrift in a 150px square, which is how the first card
 * came out: a big Fighter and a scatter of specks.
 */
$GX = (int)round(WRC_W * 0.42);
$GW = WRC_W - $GX - $PAD;
$COLS = 4; $ROWS = 3;
$gap  = (int)round(WRC_W * 0.012);
$cw = (int)floor(($GW - $gap * ($COLS - 1)) / $COLS);
$ch = (int)floor((WRC_H - $PAD * 2 - $gap * ($ROWS - 1)) / $ROWS);
$cell = min($cw, $ch);
$gx0 = $GX + (int)round(($GW - ($cell * $COLS + $gap * ($COLS - 1))) / 2);
$gy0 = (int)round((WRC_H - ($cell * $ROWS + $gap * ($ROWS - 1))) / 2);

/*
 * A SCRIM UNDER THE TRAITS, for the same reason the Fighter does not
 * need one: it brings its own dark panel, and the traits are loose
 * cut-outs with nothing behind them. Over a busy realm -- a crypt, a
 * spider web, a row of spires -- they stopped reading as the
 * player's traits and became part of the scenery.
 *
 * Drawn to the grid's own bounds with a small bleed, and only where
 * there are traits to cover. Soft enough that the realm still shows
 * through, dark enough that a cut-out has an edge again.
 */
if ($pieces) {
	$bl = (int)round($cell * 0.22);
	$sw = $cell * $COLS + $gap * ($COLS - 1);
	$sh = $cell * $ROWS + $gap * ($ROWS - 1);
	$scrim = imagecolorallocatealpha($im, 5, 9, 15, 58);
	imagefilledrectangle($im, $gx0 - $bl, $gy0 - $bl,
	                     $gx0 + $sw + $bl, $gy0 + $sh + $bl, $scrim);
}
$n = 0;
foreach ($pieces as $pc) {
	if ($n >= $COLS * $ROWS) break;
	$src = wrc_load(wrc_art($ART, (string)$pc['category'], (string)$pc['slug'], 1000));
	if (!$src) continue;
	$x = $gx0 + ($n % $COLS) * ($cell + $gap);
	$y = $gy0 + (int)floor($n / $COLS) * ($cell + $gap);
	$pad = (int)round($cell * 0.07);
	wrc_fit($im, $src, $x + $pad, $y + $pad, $cell - $pad * 2, $cell - $pad * 2,
	        wrc_bbox($src));
	imagedestroy($src);
	$n++;
}
if (!$drew && $n === 0) wrc_fail();

/*
 * THE SKULL, bottom right, so the card is recognisably ours at
 * thumbnail size. Small: it is a mark, not the subject.
 */
$mark = wrc_load(__DIR__ . '/pwa/skulliance-logo-icon.png');
if ($mark) {
	$mh = (int)round(WRC_H * 0.11);
	$mw = (int)round(imagesx($mark) * ($mh / imagesy($mark)));
	imagecopyresampled($im, $mark, WRC_W - $mw - 34, WRC_H - $mh - 28,
	                   0, 0, $mw, $mh, imagesx($mark), imagesy($mark));
	imagedestroy($mark);
}

@mkdir($dir, 0755, true);
if (is_dir($dir) && is_writable($dir)) {
	@imagejpeg($im, $cache, 86);
	if (is_file($cache) && filesize($cache) > 0) { imagedestroy($im); wrc_send($cache); }
}
/* Unwritable cache directory is not a reason to serve no card. */
header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=3600');
imagejpeg($im, null, 86);
imagedestroy($im);
