<?php
/*
 * admin-mint-preview.php -- the composite that would actually be minted.
 *
 * WHY NOT THE CARD. admin-mint-queue.php stacked the 1000px web art with CSS,
 * which is the right picture drawn from the wrong files: the mint renders from
 * dhc/mint/masters, a separate set at full resolution, and the whole point of
 * the review is to catch art that collides. A piece that overlaps only in the
 * master would be invisible in a preview built from the web art, and the
 * review would pass the one thing it exists to catch.
 *
 * SO THIS RUNS THE REAL PIPELINE. dhcmint_render() at 2500, exactly as a mint
 * would, then scaled down for a screen. Nothing is pinned and no quota is
 * touched -- rendering is free, it is STORING that costs, and the storing
 * happens after the yes.
 *
 * CACHED BY TRAIT HASH. A 2500px composite of ten layers is a few seconds of
 * work, and a reviewer scrolls a queue. Keyed on the traits rather than the
 * Fighter, so re-kitting one produces a different picture and an identical
 * build produces a cache hit even across different Fighters.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/dhcfighters-lib.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';
admin_require();

$fid = (int) ($_GET['fighter'] ?? 0);
$w   = max(200, min(2500, (int) ($_GET['w'] ?? 900)));

$r = @$conn->query(sprintf(
	"SELECT id, serial, traits, traits_hash FROM dhc_fighters WHERE id = %d LIMIT 1", $fid));
if (!$r || !$r->num_rows) { http_response_code(404); exit; }
$f = $r->fetch_assoc();

$traits = json_decode((string) $f['traits'], true);
if (!is_array($traits) || !$traits) { http_response_code(404); exit; }

/*
 * &layers=1 -- THE STACK, IN WORDS.
 *
 * Layer order is decided by half a dozen pairwise rules that move slots past
 * each other, and when a composite looks wrong the question is always "what
 * is actually on top of what". Reading that off the picture is guesswork;
 * reading it off the renderer is not. Same function the mint calls, so this
 * is the real answer and not a second opinion.
 */
if (!empty($_GET['layers'])) {
	header('Content-Type: text/plain; charset=utf-8');
	$eff = function_exists('dhcf_effective_traits') ? dhcf_effective_traits($traits) : $traits;
	echo "fighter $fid  (DHC2F" . (int) $f['serial'] . ")\n\nTRAITS AS SAVED\n";
	foreach ($traits as $k => $v) if ($v !== '') echo sprintf("  %-12s %s\n", $k, $v);
	echo "\nAFTER THE PAIRING RULES\n";
	foreach ($eff as $k => $v) {
		$was = isset($traits[$k]) ? $traits[$k] : '';
		echo sprintf("  %-12s %s%s\n", $k, $v === '' ? '(dropped)' : $v,
		             $was === $v ? '' : '   <-- changed, was ' . ($was === '' ? '(none)' : $was));
	}
	echo "\nDRAWN IN THIS ORDER, BACK TO FRONT\n";
	$n = 0;
	foreach (dhcf_layers($traits, __DIR__ . '/dhc/web') as $L) {
		echo sprintf("  %2d. %-14s %s%s%s\n", ++$n, $L['cat'], $L['slug'],
		             $L['nudge'] ? '   nudge ' . $L['nudge'] . '%' : '',
		             $L['clip'] ? '   clipped ' . $L['clip'] : '');
	}
	exit;
}

/*
 * THE RULES ARE PART OF THE KEY, not just the traits.
 *
 * Layer order is decided by dhcfighters-config.php, so fixing a pairing in
 * there produces a different picture from identical traits -- and a cache
 * keyed on traits alone keeps serving the broken one. Which is exactly when
 * a reviewer is looking: right after the fix, to see whether it worked.
 */
$key   = substr((string) ($f['traits_hash'] ?: md5((string) $f['traits'])), 0, 32)
       . '-' . substr(md5((string) @filemtime(__DIR__ . '/dhcfighters-config.php')), 0, 6);
$dir   = sys_get_temp_dir() . '/sk-mintpreview';
$cache = $dir . '/' . $key . '-' . $w . '.webp';
@mkdir($dir, 0775, true);

if (!is_file($cache)) {
	$full = $dir . '/' . $key . '-full.webp';
	if (!is_file($full)) {
		$res = dhcmint_render($traits, (int) $f['serial'], $full, 2500);
		if (empty($res['ok'])) {
			/*
			 * A MISSING MASTER IS THE MOST USEFUL THING THIS CAN TELL YOU, so
			 * it is drawn rather than returned as a broken image: a reviewer
			 * looking at a queue needs to see WHICH Fighter cannot be
			 * rendered, and a 404 in an <img> says nothing at all.
			 */
			$im = imagecreatetruecolor($w, $w);
			imagefill($im, 0, 0, imagecolorallocate($im, 26, 21, 8));
			$msg = 'CANNOT RENDER';
			imagestring($im, 5, 12, 12, $msg, imagecolorallocate($im, 232, 177, 76));
			$y = 34;
			foreach (array_slice((array) ($res['missing'] ?? array()), 0, 12) as $m) {
				imagestring($im, 3, 12, $y, substr($m, 0, 60), imagecolorallocate($im, 200, 216, 232));
				$y += 15;
			}
			header('Content-Type: image/png');
			imagepng($im);
			exit;
		}
	}
	$src = @imagecreatefromwebp($full);
	if (!$src) { http_response_code(500); exit; }
	$small = imagescale($src, $w, $w, IMG_BICUBIC);
	imagewebp($small ?: $src, $cache, 88);
}

header('Content-Type: image/webp');
header('Cache-Control: private, max-age=600');
readfile($cache);
