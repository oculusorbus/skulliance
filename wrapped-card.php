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

$who = isset($_GET['u']) ? trim((string)$_GET['u']) : '';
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
$dir   = __DIR__ . '/dhcrenders';
$key   = substr(md5('wrapped|' . $uid . '|' . $year . '|' . date('Y-m-d')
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
if ($bgf === '') {
	$p = __DIR__ . '/images/skulliancebackground.png';
	if (is_file($p)) $bgf = $p;
}
if ($bg = wrc_load($bgf)) {
	$bw = imagesx($bg); $bh = imagesy($bg);
	$sc = max(WRC_W / $bw, WRC_H / $bh);
	$dw = (int)round($bw * $sc); $dh = (int)round($bh * $sc);
	imagecopyresampled($im, $bg, (int)((WRC_W - $dw) / 2), (int)((WRC_H - $dh) / 2),
	                   0, 0, $dw, $dh, $bw, $bh);
	imagedestroy($bg);
	/* Four passes of a 72%-alpha black, which lands near 90% coverage --
	   enough that the art reads as a place and not as a photograph
	   competing with the Fighter in front of it. */
	$veil = imagecolorallocatealpha($im, 5, 9, 15, 36);
	for ($i = 0; $i < 4; $i++) imagefilledrectangle($im, 0, 0, WRC_W, WRC_H, $veil);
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
$FH = (int)round(WRC_H * 0.96);
$FX = (int)round(WRC_W * 0.055);
$FY = (int)round((WRC_H - $FH) / 2);
$drew = false;
if ($fighter && function_exists('dhcf_layer_order')) {
	$tr = json_decode((string)$fighter['traits'], true);
	if (is_array($tr)) {
		$lay = imagecreatetruecolor($FH, $FH);
		imagealphablending($lay, false);
		imagesavealpha($lay, true);
		imagefilledrectangle($lay, 0, 0, $FH, $FH,
		                     imagecolorallocatealpha($lay, 0, 0, 0, 127));
		imagealphablending($lay, true);
		foreach (dhcf_layer_order($tr) as $slot) {
			if (empty($tr[$slot])) continue;
			$cat = function_exists('dhcf_slot_category')
				? (string)dhcf_slot_category($slot) : (string)$slot;
			$src = wrc_load(wrc_art($ART, $cat, (string)$tr[$slot], 1000));
			if (!$src) continue;
			imagecopyresampled($lay, $src, 0, 0, 0, 0, $FH, $FH,
			                   imagesx($src), imagesy($src));
			imagedestroy($src);
			$drew = true;
		}
		if ($drew) imagecopy($im, $lay, $FX, $FY, 0, 0, $FH, $FH);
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
$GX = (int)round(WRC_W * 0.50);
$GW = WRC_W - $GX - (int)round(WRC_W * 0.045);
$COLS = 4; $ROWS = 3;
$cell = (int)floor(min($GW / $COLS, (WRC_H * 0.86) / $ROWS));
$gx0 = $GX + (int)round(($GW - $cell * $COLS) / 2);
$gy0 = (int)round((WRC_H - $cell * $ROWS) / 2);
$n = 0;
foreach ($pieces as $pc) {
	if ($n >= $COLS * $ROWS) break;
	$src = wrc_load(wrc_art($ART, (string)$pc['category'], (string)$pc['slug'], 1000));
	if (!$src) continue;
	$x = $gx0 + ($n % $COLS) * $cell;
	$y = $gy0 + (int)floor($n / $COLS) * $cell;
	$pad = (int)round($cell * 0.06);
	imagecopyresampled($im, $src, $x + $pad, $y + $pad,
	                   0, 0, $cell - $pad * 2, $cell - $pad * 2,
	                   imagesx($src), imagesy($src));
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
