<?php
/*
 * collect-masters.php -- every full-resolution master into one folder.
 *
 * WHY. The 2500px art is scattered across five delivery folders with
 * names nobody chose on purpose -- _originals/Torsos, _originals/Heads,
 * "DHC New traits", "Missing Traits", "New traits Nov 29" -- plus the
 * armless plates this repo generates. Asking anyone to mirror that onto
 * a server by FTP is asking for a mistake, and asking the renderer to
 * search five directories for every layer is how the Heads/Torsos
 * filename collision happened in the first place.
 *
 * So this copies all of it into ONE folder keyed the way the renderer
 * actually thinks:
 *
 *     dhc/mint/masters/<category>/<slug>.<ext>
 *
 * which is the same shape as dhc/web/1000/<category>/<slug>.png. The
 * category is in the PATH, so C73.png being both a head and a torso
 * stops being a trap rather than being worked around.
 *
 * IT COPIES, NEVER MOVES. _originals is read-only on purpose and the
 * delivery folders are the record of what the artist actually sent.
 * This folder is derived and can be deleted and rebuilt at any time.
 *
 * Usage:  php dhc/collect-masters.php [--dry] [--out=dir]
 */

$ROOT = __DIR__;
$opt  = getopt('', array('dry', 'out::'));
$DRY  = isset($opt['dry']);
$OUT  = !empty($opt['out']) ? $opt['out'] : $ROOT . '/mint/masters';

/* Where to look, CATEGORY FIRST. Heads and Torsos both contain C73.png,
   Mk200.png, Golden_Cyborg.png and five more -- the same character drawn
   two ways -- so a filename-only search picks the wrong art for eight
   torsos. This order is the whole defence, and it is the last place it
   is needed: after this run, the category is in the path. */
$PREF = array(
	'torso'           => array('_originals/Torsos'),
	'head'            => array('_originals/Heads'),
	'headgear'        => array('_originals/Headpieces'),
	'arms'            => array('_originals/Augmented Arms'),
	'weapon'          => array('_originals/Weapons'),
	'companion'       => array('_originals/Pets'),
	'companion-front' => array('_originals/Pets'),
	'effects'         => array('_originals/Effects'),
	'background'      => array('_originals/Backgrounds'),
);
$FALL = array('DHC New traits', 'Missing Traits', 'New traits Nov 29',
              '_originals/Torsos', '_originals/Heads', '_originals/Headpieces',
              '_originals/Augmented Arms', '_originals/Weapons', '_originals/Pets',
              '_originals/Effects', '_originals/Backgrounds');

function find_in($root, $dirs, $name) {
	foreach ($dirs as $d) {
		$p = "$root/$d";
		if (!is_dir($p)) continue;
		foreach (scandir($p) as $f) if (strcasecmp($f, $name) === 0) return "$p/$f";
	}
	return '';
}

$idx = json_decode(file_get_contents($ROOT . '/web/trait-index.json'), true);
if (!$idx) { fwrite(STDERR, "no trait index\n"); exit(1); }

$copied = 0; $skipped = 0; $missing = array(); $bytes = 0;

foreach ($idx as $cat => $items) {
	if (!is_array($items)) continue;
	foreach ($items as $slug => $v) {
		$src  = (string) ($v['source'] ?? '');
		$file = $src === '' ? '' : find_in($ROOT, array_merge($PREF[$cat] ?? array(), $FALL), $src);
		if ($file === '') { $missing[] = "$cat/$slug (source: " . ($src ?: 'none recorded') . ')'; continue; }

		/* Keep the real extension: 42 of the 45 backgrounds are JPEG at
		   full size, which is right for opaque art, and renaming them
		   .png would be a lie the loader then has to sniff around. */
		$ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
		$dest = "$OUT/$cat/$slug.$ext";

		if (is_file($dest) && filesize($dest) === filesize($file)) { $skipped++; continue; }
		if (!$DRY) {
			@mkdir(dirname($dest), 0775, true);
			if (!copy($file, $dest)) { $missing[] = "$cat/$slug (copy failed)"; continue; }
		}
		$copied++; $bytes += filesize($file);
	}
}

/*
 * THE ARMLESS PLATES, which are not in the trait index at all --
 * dhc-assembler.php finds them by globbing the directory, deliberately,
 * so the set can be filled in one at a time. They are keyed by the
 * TORSO slug they replace, which is already what this folder wants.
 */
$na = $ROOT . '/mint/torso-noarms';
$byName = array();
foreach ($idx['torso'] ?? array() as $slug => $v) {
	if (!empty($v['source'])) $byName[strtolower($v['source'])] = $slug;
}
foreach (@glob("$na/*.{png,PNG,jpg,JPG,jpeg}", GLOB_BRACE) ?: array() as $f) {
	$slug = $byName[strtolower(basename($f))] ?? '';
	if ($slug === '') { $missing[] = 'torso-noarms/' . basename($f) . ' (no torso uses this filename)'; continue; }
	$ext  = strtolower(pathinfo($f, PATHINFO_EXTENSION));
	$dest = "$OUT/torso-noarms/$slug.$ext";
	if (is_file($dest) && filesize($dest) === filesize($f)) { $skipped++; continue; }
	if (!$DRY) {
		@mkdir(dirname($dest), 0775, true);
		if (!copy($f, $dest)) { $missing[] = "torso-noarms/$slug (copy failed)"; continue; }
	}
	$copied++; $bytes += filesize($f);
}

/*
 * THE TWO DERIVED LAYERS, which are not traits and are not in the index.
 *
 * companion-front is the front half of a two-part companion -- the
 * claws that land over the face -- shipped as a separate delivery file.
 * dhc-assembler.php pairs it by slug across a directory that is not a
 * slot, so the mapping has to be stated.
 */
$FRONTS = array(
	'demon-companion' => 'Demon companion front.PNG',
);
foreach ($FRONTS as $slug => $name) {
	if (!is_file("$ROOT/web/1000/companion-front/$slug.png")) continue;   /* not in the set */
	$file = find_in($ROOT, $FALL, $name);
	if ($file === '') { $missing[] = "companion-front/$slug (source: $name)"; continue; }
	$ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
	$dest = "$OUT/companion-front/$slug.$ext";
	if (is_file($dest) && filesize($dest) === filesize($file)) { $skipped++; continue; }
	if (!$DRY) { @mkdir(dirname($dest), 0775, true); copy($file, $dest); }
	$copied++; $bytes += filesize($file);
}
foreach (@glob("$ROOT/web/1000/companion-front/*.png") ?: array() as $f) {
	$slug = basename($f, '.png');
	if (!isset($FRONTS[$slug])) $missing[] = "companion-front/$slug (no master mapped -- add it to \$FRONTS)";
}

/*
 * neckfill is the one layer with NO full-resolution master and never
 * had one: the 1000px block is AUTHORED by hand (see dhc-neckfill.php,
 * which only derives the 250px from it). It is a flat black shape that
 * sits UNDER the torso, so only its top edge is ever visible and
 * upscaling it is honest rather than lossy. Copied at 1000 and scaled
 * by the renderer, which is why it is called out here rather than
 * silently included.
 */
$nf = "$ROOT/web/1000/neckfill/neckfill.png";
if (is_file($nf)) {
	$dest = "$OUT/neckfill/neckfill.png";
	if (is_file($dest) && filesize($dest) === filesize($nf)) { $skipped++; }
	else {
		if (!$DRY) { @mkdir(dirname($dest), 0775, true); copy($nf, $dest); }
		$copied++; $bytes += filesize($nf);
	}
} else {
	$missing[] = 'neckfill/neckfill (the authored 1000px block is missing)';
}

printf("%s %d file(s), %d already there, %.0f MB\n",
       $DRY ? 'would copy' : 'copied', $copied, $skipped, $bytes / 1048576);
if (!$DRY) {
	printf("output: %s\n", $OUT);
	$tot = 0;
	foreach (@glob("$OUT/*", GLOB_ONLYDIR) ?: array() as $d) {
		$n = count(@glob("$d/*") ?: array());
		$tot += $n;
		printf("  %-18s %3d\n", basename($d), $n);
	}
	printf("  %-18s %3d\n", 'TOTAL', $tot);
}
if ($missing) {
	echo "\nNOT FOUND:\n";
	foreach ($missing as $m) echo "  - $m\n";
}
