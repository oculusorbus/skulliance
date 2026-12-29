<?php
/*
 * armless-stamp.php -- full-resolution armless torsos, for minting.
 *
 * THE PROBLEM. Every torso is drawn with its own arms, so an Augmented
 * Arms trait overlays a limb that is already there. The fix is an
 * armless copy of each torso, and those were hand-edited against the
 * 1000px web art -- which is fine for the platform and too small to
 * mint from. The 2500px originals have no armless versions.
 *
 * WHAT THIS DOES. It lifts the cut from the hand-edited 1000px file as
 * an alpha mask, scales that mask to the original's size, and applies it
 * to the 2500px art. The edit itself is not redone: the same shape is
 * stamped onto better pixels.
 *
 * WHY A MASK AND NOT AN UPSCALE. Upscaling the 1000px armless file would
 * mint a 1000px image stretched to 2500. The mask is the only part of
 * that file worth keeping -- WHERE the cut goes. The colour comes from
 * the original every time, so the body keeps its own full-resolution
 * detail and its own crisp silhouette; only the cut line itself is
 * resampled, and the result alpha is the ORIGINAL's alpha multiplied by
 * the mask, so a mask that is slightly soft can erase but never spread.
 *
 * THE TWO TRAPS, both of which this hit while being written:
 *
 *   PALETTE PNGs. Most of the web art is PNG-8. imagecolorat() returns a
 *   palette INDEX on those, not a colour, so a naive read reports every
 *   pixel as different and no pixel as erased. Everything here goes
 *   through px(), which checks.
 *
 *   SHARED FILENAMES. _originals/Heads and _originals/Torsos both hold
 *   C73.png, Mk200.png, Golden_Cyborg.png and six more -- the same
 *   character drawn as a head and as a body. Resolving a torso's source
 *   by filename alone picks up the head for eight of the thirty-two.
 *   The search order below is category-first and is the whole defence.
 *
 * Output goes to dhc/mint/torso-noarms. _originals is kept read-only on
 * purpose, so nothing here ever writes into it.
 *
 * Usage:  php dhc/armless-stamp.php [--dry] [--only=slug] [--out=dir]
 */

$ROOT = __DIR__;                           /* .../dhc */
$OUT  = $ROOT . '/mint/torso-noarms';

$opt = getopt('', array('dry', 'only::', 'out::'));
$DRY = isset($opt['dry']);
$ONLY = isset($opt['only']) ? $opt['only'] : '';
if (!empty($opt['out'])) $OUT = $opt['out'];

/* Where to look for an original, best first. A torso's art lives in
   Torsos; the new-trait drops are searched after that; Heads is last and
   only catches the handful that exist nowhere else. */
$SEARCH = array(
	$ROOT . '/_originals/Torsos',
	$ROOT . '/DHC New traits',
	$ROOT . '/Missing Traits',
	$ROOT . '/New traits Nov 29',
	$ROOT . '/_originals/Heads',
);

/*
 * ALREADY DRAWN ARMLESS AT FULL RESOLUTION -- copied, never stamped. A
 * real export beats a mask lifted from a downscale every time, and the
 * one case where both existed proves it costs nothing to check: the
 * stamp of damaged-dh-cop-1 came within 0.53% of the hand-drawn file,
 * which is the resampling noise floor, but 0.53% of nothing is still
 * less than 0.53% of something.
 *
 * Two conventions are in use and both are honoured:
 *   a no-arms/ subfolder holding the plate under the SAME filename, and
 *   a sibling named "<original> - No Arms.png".
 */
function ready_art($search, $name) {
	$base = preg_replace('/\.[^.]+$/', '', $name);
	$ext  = pathinfo($name, PATHINFO_EXTENSION);
	$want = array($base . ' - No Arms.' . $ext, $base . ' - no arms.' . $ext);
	foreach ($search as $d) {
		if (!is_dir($d)) continue;
		foreach (scandir($d) as $f) {
			if (strcasecmp($f, $name) === 0 && is_dir($d) && basename($d) === 'no-arms') return "$d/$f";
			foreach ($want as $w) if (strcasecmp($f, $w) === 0) return "$d/$f";
		}
	}
	return '';
}

/* ------------------------------------------------------------------ */

function px($im, $x, $y, $pal) {
	$c = imagecolorat($im, $x, $y);
	if ($pal) { $q = imagecolorsforindex($im, $c); return array($q['red'], $q['green'], $q['blue'], $q['alpha']); }
	return array(($c >> 16) & 255, ($c >> 8) & 255, $c & 255, ($c >> 24) & 0x7F);
}

/** A file's alpha as a greyscale image: 255 = opaque, 0 = clear. */
function alpha_plane($im) {
	$w = imagesx($im); $h = imagesy($im); $pal = !imageistruecolor($im);
	$g = imagecreatetruecolor($w, $h);
	imagealphablending($g, false);
	for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) {
		$a = px($im, $x, $y, $pal)[3];
		$v = 255 - (int) round($a * 255 / 127);
		imagesetpixel($g, $x, $y, ($v << 16) | ($v << 8) | $v);
	}
	return $g;
}

function find_source($search, $name) {
	foreach ($search as $d) {
		if (!is_dir($d)) continue;
		foreach (scandir($d) as $f) if (strcasecmp($f, $name) === 0) return "$d/$f";
	}
	return '';
}

/* ------------------------------------------------------------------ */

$idx = json_decode(file_get_contents($ROOT . '/web/trait-index.json'), true);
if (empty($idx['torso'])) { fwrite(STDERR, "no torso index\n"); exit(1); }

if (!$DRY && !is_dir($OUT) && !mkdir($OUT, 0775, true)) { fwrite(STDERR, "cannot make $OUT\n"); exit(1); }

$done = $copied = $skipped = 0; $problems = array();
printf("%-30s %-9s %7s %7s  %s\n", 'SLUG', 'SOURCE', 'ERASED', 'KEPT', 'NOTE');

foreach ($idx['torso'] as $slug => $v) {
	if ($ONLY !== '' && $slug !== $ONLY) continue;
	$name = (string) ($v['source'] ?? '');
	$orig = find_source($SEARCH, $name);

	if ($orig === '') {
		$problems[] = "$slug: original \"$name\" is not on disk";
		printf("%-30s %-9s %7s %7s  %s\n", $slug, '-', '-', '-', 'NO ORIGINAL');
		continue;
	}

	/* Hand-drawn armless art at full size wins over anything derived. */
	$ready = ready_art(array_merge($SEARCH, array($ROOT . '/New traits Nov 29/no-arms')), $name);
	if ($ready !== '') {
		if (!$DRY) copy($ready, $OUT . '/' . basename($orig));
		printf("%-30s %-9s %7s %7s  %s\n", $slug, '2500', '-', '-', 'copied, already armless');
		$copied++;
		continue;
	}

	$maskFile = $ROOT . "/web/1000/torso-noarms/$slug.png";
	if (!is_file($maskFile)) {
		$problems[] = "$slug: no armless edit at web/1000/torso-noarms/$slug.png";
		printf("%-30s %-9s %7s %7s  %s\n", $slug, '2500', '-', '-', 'NO ARMLESS EDIT');
		$skipped++;
		continue;
	}

	$O = @imagecreatefrompng($orig);
	$M = @imagecreatefrompng($maskFile);
	if (!$O || !$M) { $problems[] = "$slug: could not read an image"; continue; }

	$w = imagesx($O); $h = imagesy($O);

	/* The mask, grown to the original's size. */
	$plane = alpha_plane($M);
	$big = imagecreatetruecolor($w, $h);
	imagealphablending($big, false);
	imagecopyresampled($big, $plane, 0, 0, 0, 0, $w, $h, imagesx($plane), imagesy($plane));

	$out = imagecreatetruecolor($w, $h);
	imagealphablending($out, false);
	imagesavealpha($out, true);
	imagefilledrectangle($out, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($out, 0, 0, 0, 127));

	$pal = !imageistruecolor($O);
	$erased = 0; $kept = 0;

	for ($y = 0; $y < $h; $y++) {
		for ($x = 0; $x < $w; $x++) {
			$m = imagecolorat($big, $x, $y) & 255;
			if ($m <= 24) continue;                      /* cut away */

			list($r, $g, $b, $a) = px($O, $x, $y, $pal);
			if ($a >= 127) continue;                     /* nothing there anyway */

			if ($m >= 232) {                             /* untouched body */
				imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, $r, $g, $b, $a));
				$kept++;
				continue;
			}
			/* The cut line. Scale the original's own alpha by the mask so
			   the edit can only ever remove coverage, never add it. */
			$k = ($m - 24) / 208.0;
			$na = 127 - (int) round((127 - $a) * $k);
			if ($na >= 127) continue;
			imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, $r, $g, $b, $na));
			$kept++;
		}
	}

	/* How much of the torso the cut took, for the report. */
	$palM = !imageistruecolor($M);
	$wm = imagesx($M);
	$T = @imagecreatefrompng($ROOT . "/web/1000/torso/$slug.png");
	if ($T) {
		$palT = !imageistruecolor($T);
		for ($y = 0; $y < $wm; $y += 2) for ($x = 0; $x < $wm; $x += 2) {
			if (px($T, $x, $y, $palT)[3] < 127 && px($M, $x, $y, $palM)[3] >= 127) $erased++;
		}
		$erased *= 4;
	}

	if (!$DRY) imagepng($out, $OUT . '/' . basename($orig), 6);
	printf("%-30s %-9s %7d %7d  %s\n", $slug, $w . 'px', $erased, $kept, $DRY ? 'dry run' : 'written');
	$done++;
}

echo "\nstamped $done   copied $copied   skipped $skipped\n";
if (!$DRY) echo "output: $OUT\n";
if ($problems) { echo "\nNEEDS A DECISION:\n"; foreach ($problems as $p) echo "  - $p\n"; }
