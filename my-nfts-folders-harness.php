<?php
/**
 * my-nfts-folders-harness.php -- the navigation behind My NFTs.
 *
 * WHAT THIS IS GUARDING. The page is three screens that look like one, and
 * which of them you get is decided by two numbers off the query string
 * against what you actually hold. Every interesting case is one nobody has
 * an account for: a staker who holds exactly one collection, a shared link
 * to a project they own nothing in, a collection id with no project beside
 * it. None of those can be found by clicking around, and all of them end
 * with somebody looking at an empty grid with another player's name on it.
 *
 * So the deciding is pure functions over arrays, and this drives them
 * directly. No database, no session, no page.
 *
 * getIPFS() lives in db.php, which cannot be included here -- it opens a
 * connection on include. mn_art() is the only thing in the library that
 * calls it, so a stub stands in for the one test that reaches it.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

function getIPFS($ipfs, $collection_id, $project_id = 0) { return 'GATEWAY:' . $ipfs; }
require_once __DIR__ . '/lib/my-nfts-lib.php';

/* Two projects. One holds two collections, the other one. */
$ROWS = array(
	array('project_id' => 6, 'project_name' => 'Skulliance', 'currency' => 'CARBON',
	      'collection_id' => 11, 'collection_name' => 'Skulls',         'rate' => 2, 'n' => 30),
	array('project_id' => 6, 'project_name' => 'Skulliance', 'currency' => 'CARBON',
	      'collection_id' => 12, 'collection_name' => 'Diamond Skulls', 'rate' => 5, 'n' => 2),
	array('project_id' => 9, 'project_name' => 'Crypties',   'currency' => 'CRYPT',
	      'collection_id' => 21, 'collection_name' => 'Crypties',       'rate' => 1, 'n' => 7),
);
$T = mn_tree_build($ROWS);

echo "-- what they hold, grouped --\n";
ok(count($T) === 2, 'two projects (' . count($T) . ')');
ok(count($T[6]['colls']) === 2 && count($T[9]['colls']) === 1, 'with their collections under them');
ok($T[6]['n'] === 32, 'a project counts its collections (' . $T[6]['n'] . ')');
/*
 * THE RATE IS PER NFT PER NIGHT AND LIVES ON THE COLLECTION. 30 Skulls at 2
 * and 2 Diamond Skulls at 5 is 70, not 7 -- summing rates instead of
 * multiplying them is the shape of mistake that reads fine on a tile.
 */
ok(abs($T[6]['night'] - 70) < 0.001, 'and what they earn a night (' . $T[6]['night'] . ')');
ok(abs($T[6]['colls'][12]['night'] - 10) < 0.001, 'so does each collection');
ok($T[6]['colls'][11]['project_id'] === 6, 'a collection knows its project, which is how its art is found');
ok(mn_tree_total($T) === 39, 'the whole holding is every row (' . mn_tree_total($T) . ')');
$night = mn_tree_night($T);
ok(array_keys($night) === array('CARBON', 'CRYPT'), 'nightly totals are per currency, biggest first');
ok(abs($night['CARBON'] - 70) < 0.001 && abs($night['CRYPT'] - 7) < 0.001, 'and add up');

echo "\n-- founding first, then alphabetical --\n";
/*
 * Fed in deliberately wrong order, and with an id-ordered tail that is the
 * exact opposite of its alphabetical one, so a sort that quietly does
 * nothing cannot pass.
 */
$ORDER = mn_tree_build(array(
	array('project_id' => 31, 'project_name' => 'Zebra',      'currency' => 'ZEB',
	      'collection_id' => 90, 'collection_name' => 'Season 10', 'rate' => 1, 'n' => 1),
	array('project_id' => 31, 'project_name' => 'Zebra',      'currency' => 'ZEB',
	      'collection_id' => 91, 'collection_name' => 'Season 2',  'rate' => 1, 'n' => 1),
	array('project_id' => 1,  'project_name' => 'Aardvark',   'currency' => 'AARD',
	      'collection_id' => 92, 'collection_name' => 'One',        'rate' => 1, 'n' => 1),
	array('project_id' => 32, 'project_name' => 'apricot',    'currency' => 'APR',
	      'collection_id' => 93, 'collection_name' => 'One',        'rate' => 1, 'n' => 1),
	array('project_id' => 6,  'project_name' => 'Yakety',     'currency' => 'YAK',
	      'collection_id' => 94, 'collection_name' => 'One',        'rate' => 1, 'n' => 1),
	array('project_id' => 7,  'project_name' => 'Marmalade',  'currency' => 'MARM',
	      'collection_id' => 95, 'collection_name' => 'One',        'rate' => 1, 'n' => 1),
	array('project_id' => 15, 'project_name' => 'Banana',     'currency' => 'BAN',
	      'collection_id' => 96, 'collection_name' => 'One',        'rate' => 1, 'n' => 1),
));
ok(array_keys($ORDER) === array(6, 1, 32, 15, 7, 31),
   'the founding six lead, 6 before 1, and the rest are by name ('
   . implode(',', array_keys($ORDER)) . ')');
ok(array_column($ORDER, 'name') === array('Yakety', 'Aardvark', 'apricot', 'Banana', 'Marmalade', 'Zebra'),
   'which puts apricot between Aardvark and Banana -- case is not a sort key');
/* 7 and 15 are neither founding nor partner to db.php, so they have no
   order of their own to keep; they sort by name with everything else. */
ok(array_search(15, array_keys($ORDER)) < array_search(7, array_keys($ORDER)),
   'and a project db.php counts as neither still sorts by name');
ok(array_column($ORDER[31]['colls'], 'name') === array('Season 2', 'Season 10'),
   'collections too, naturally: Season 2 before Season 10');

echo "\n-- which screen a request lands on --\n";
$at = mn_level('', 0, $T);
ok($at['level'] === 'projects', 'nothing chosen is the folder grid');
$at = mn_level('6', 0, $T);
ok($at['level'] === 'collections' && $at['project'] === 6, 'a project is its collections');
$at = mn_level('6', 12, $T);
ok($at['level'] === 'nfts' && $at['collection'] === 12, 'a collection is the pictures');
ok($at['auto'] === false, 'and nothing was skipped to get there');

echo "\n-- and what it does with an id they do not hold --\n";
/*
 * All three of these arrive as a shared link or a typed address bar, and
 * the old page obeyed two of them: it drew an empty grid with a filter chip
 * naming a collection belonging to somebody else.
 */
$at = mn_level('7', 0, $T);
ok($at['level'] === 'projects' && $at['project'] === 0, 'a project they own nothing in drops to the grid');
$at = mn_level('6', 99, $T);
ok($at['level'] === 'collections' && $at['project'] === 6,
   'a collection they own nothing in drops to the project');
$at = mn_level('', 12, $T);
ok($at['collection'] === 0, 'a collection with no project beside it is not a place');
$at = mn_level('core', 0, $T);
ok($at['level'] === 'projects', "'core' is the old control's word for more than one project");
$at = mn_level('', 0, array());
ok($at['level'] === 'projects' && $at['project'] === 0, 'and an empty holding decides nothing');

echo "\n-- a level with one child is skipped --\n";
/*
 * A folder you click to be shown one folder is a click that exists to be
 * clicked. The collection dropdown already refused to draw itself for a
 * single collection; this is that rule at both levels.
 */
$one = mn_tree_build(array($ROWS[0], $ROWS[1]));            /* one project, two collections */
$at  = mn_level('', 0, $one);
ok($at['level'] === 'collections' && $at['project'] === 6 && $at['auto'],
   'one project: straight to its collections');
$solo = mn_tree_build(array($ROWS[2]));                      /* one project, one collection */
$at   = mn_level('', 0, $solo);
ok($at['level'] === 'nfts' && $at['project'] === 9 && $at['collection'] === 21 && $at['auto'],
   'one collection in it: straight to the pictures');
$at = mn_level('9', 0, $solo);
ok($at['level'] === 'nfts' && $at['collection'] === 21,
   'and asking for the project lands in the same place');
/* Two projects, so there is a grid worth showing: nothing is skipped. */
$at = mn_level('', 0, $T);
ok($at['auto'] === false, 'but a real choice is never made for them');

echo "\n-- the flat view is still reachable, and still filterable --\n";
$at = mn_level('', 0, $T, true);
ok($at['level'] === 'nfts' && $at['project'] === 0 && $at['collection'] === 0,
   'view=all on its own is every NFT');
/*
 * IT USED TO THROW THE FILTER AWAY, which made "view all as one grid" a
 * wall with no way to narrow it -- so it was not, as offered, the page the
 * folders replaced. It carries the same two filters that page had.
 */
$at = mn_level('6', 12, $T, true);
ok($at['level'] === 'nfts' && $at['project'] === 6 && $at['collection'] === 12,
   'and it keeps a project and collection they hold');
$at = mn_level('7', 99, $T, true);
ok($at['project'] === 0 && $at['collection'] === 0,
   'while still dropping ones they do not');
/* A level with one child is worth skipping when you asked for folders and
   never when you asked for everything. */
$at = mn_level('', 0, $solo, true);
ok($at['collection'] === 0 && $at['auto'] === false,
   'and nothing is auto-descended into, because everything is what was asked for');

echo "\n-- the pile on the front of a tile --\n";
$TH = array(11 => array('a1','a2','a3','a4','a5','a6'), 12 => array('b1','b2'), 21 => array('c1'));
$st = mn_stack($T[6], $TH);
ok(count($st) === MN_STACK_MAX, 'five cards when there are five to take (' . count($st) . ')');
/*
 * ONE FROM EACH COLLECTION BEFORE A SECOND FROM ANY. The pile is a picture
 * of what is in the folder, and five near-identical pieces out of whichever
 * collection sorts first is a worse picture of that than five unlike ones.
 */
/*
 * AND IN THE ORDER THE COLLECTIONS THEMSELVES ARE IN, which is by name --
 * so Diamond Skulls (12) leads Skulls (11) here, the same order the tiles
 * are in one level down. The pile is a preview of that screen; taking them
 * in id order would make it a preview of nothing.
 */
ok(array_column($st, 'ipfs') === array('b1','a1','b2','a2','a3'),
   'taken round-robin across the collections (' . implode(',', array_column($st, 'ipfs')) . ')');
ok($st[1]['collection_id'] === 11 && $st[1]['project_id'] === 6,
   'each one carries where it lives, which is how it is resolved');
$st = mn_stack($T[6]['colls'][11], $TH);
ok(array_column($st, 'ipfs') === array('a1','a2','a3','a4','a5'),
   'a collection tile shows its own, in order');
$st = mn_stack($T[9], $TH);
ok(count($st) === 1, 'a folder with one picture in it gets one card');
$st = mn_stack($T[6], array());
ok($st === array(), 'and one with none gets none rather than a warning');

echo "\n-- writing down where we are --\n";
ok(mn_url() === 'my-nfts.php', 'the root is the bare page');
ok(mn_url(6) === 'my-nfts.php?filterby=6', 'a project');
ok(mn_url(6, 12) === 'my-nfts.php?filterby=6&collection=12', 'a collection, inside it');
ok(mn_url(6, 12, false, 3) === 'my-nfts.php?filterby=6&collection=12&page=3',
   'and a page of it keeps both -- the bug this function exists to make impossible');
ok(mn_url(6, 12, false, 1) === 'my-nfts.php?filterby=6&collection=12',
   'page one is not a page, it is the place');
ok(mn_url(0, 0, true) === 'my-nfts.php?view=all', 'the flat view');
ok(mn_url(6, 12, true) === 'my-nfts.php?view=all&filterby=6&collection=12',
   'which carries its filters, or a narrowed wall is not a link you can send');
ok(mn_url(6, 12, true, 2) === 'my-nfts.php?view=all&filterby=6&collection=12&page=2',
   'and keeps them through the pager, same as everywhere else');

echo "\n-- resolving a picture --\n";
ok(mn_local_index(999999, 999999) === array(), 'a directory that is not there is empty, not an error');
ok(mn_art('Qm123', 11, 6) === 'GATEWAY:Qm123',
   'a picture with no local copy falls through to getIPFS');
ok(mn_art('Qm123', 11, 6, true) === 'GATEWAY:Qm123',
   'and so does a miss on the bulk path');
/*
 * AND A HIT COMES BACK AS A LOCAL URL. This is the half of getIPFS() that
 * mn_art() reimplements, so it is the half that can drift: the repo root IS
 * /staking/, and getting that wrong builds a path that is right on disk and
 * 404s in a browser -- which is invisible until somebody loads the page,
 * because the miss path still returns something that renders.
 */
$dir = __DIR__ . '/images/nfts/999999/999998';
@mkdir($dir, 0775, true);
$f = $dir . '/' . md5('QmLocal') . '.png';
@file_put_contents($f, 'x');
if (is_file($f)) {
	$u = mn_art('QmLocal', 999998, 999999, true);
	ok(strpos($u, '/staking/images/nfts/999999/999998/' . md5('QmLocal') . '.png') === 0,
	   'a local copy comes back as the path a browser can fetch (' . $u . ')');
	ok(strpos($u, '?v=') !== false,
	   'with the mtime on it, so a re-upload is not hidden by a cached copy');
	ok(mn_local_index(999999, 999998) !== array(), 'the directory was read once into an index');
	@unlink($f); @rmdir($dir); @rmdir(dirname($dir));
} else {
	ok(false, 'could not write a fixture image to test the local path');
}

echo "\n-- a folder tile is a thumbnail, not the artwork --\n";
/*
 * WHAT THIS IS GUARDING, measured on the real projects screen before any of
 * it existed: 184 pictures, 498MB, of which 33 GIFs were 394MB and every
 * one of them animating. A tile was loading the full artwork to draw it 90
 * pixels wide.
 *
 * THE FIXTURE IS A REAL ANIMATED GIF, three frames, 327 bytes, inline as
 * base64 rather than a file in the repo. A still GIF would pass every
 * assertion below while proving nothing about the case that matters, which
 * is whether GD can take one frame out of a moving picture.
 */
$ANIM = base64_decode(
  'R0lGODlhMAAgAIEAANwoPAAAAAAAAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQADAAAACwAAAAAMAAgAAAIQQABCB'
. 'xIsKDBgwgTKlzIsKHDhxAjSpxIsaLFixgzatzIsaPHjyBDihxJsqTJkyhTqlzJsqXLlzBjypxJs6bNmQEBACH5BAEM'
. 'AAEALAAAAAAwACAAgShQ3AAAAAAAAAAAAAhBAAEIHEiwoMGDCBMqXMiwocOHECNKnEixosWLGDNq3Mixo8ePIEOKHE'
. 'mypMmTKFOqXMmypcuXMGPKnEmzps2ZAQEAIfkEAQwAAQAsAAAAADAAIACBKNx4AAAAAAAAAAAACEEAAQgcSLCgwYMI'
. 'EypcyLChw4cQI0qcSLGixYsYM2rcyLGjx48gQ4ocSbKkyZMoU6pcybKly5cwY8qcSbOmzZkBAQA7');
ok(substr_count($ANIM, "\x21\xF9") === 3, 'the fixture really is animated (3 frames)');

$P = 999997; $C = 999996;
$dir  = __DIR__ . '/images/nfts/' . $P . '/' . $C;
$tdir = __DIR__ . '/images/nfts/thumbs/' . MN_THUMB_PX . '/' . $P . '/' . $C;

/*
 * SWEPT BEFORE, NOT ONLY AFTER.
 *
 * A run that dies partway leaves fixtures and thumbnails behind, and the
 * next run then finds a thumbnail already made -- which silently skips the
 * branch half of these assertions are about, and reports it as a pass or a
 * fatal depending on luck. A harness that only tells the truth after a
 * clean exit is not one.
 */
function mn_h_sweep($P, $C) {
	foreach (glob(__DIR__ . '/images/nfts/thumbs/*/' . $P . '/' . $C . '/*') as $f) @unlink($f);
	foreach (glob(__DIR__ . '/images/nfts/thumbs/*/' . $P . '/' . $C) as $d) { @rmdir($d); @rmdir(dirname($d)); }
	foreach (glob(__DIR__ . '/images/nfts/thumbs/*') as $d) @rmdir($d);
	@rmdir(__DIR__ . '/images/nfts/thumbs');
	foreach (glob(__DIR__ . '/images/nfts/' . $P . '/' . $C . '/*') as $f) @unlink($f);
	@rmdir(__DIR__ . '/images/nfts/' . $P . '/' . $C);
	@rmdir(__DIR__ . '/images/nfts/' . $P);
}
mn_h_sweep($P, $C);
@mkdir($dir, 0775, true);
$cid_gif = 'QmAnimated';
$gifPath = $dir . '/' . md5($cid_gif) . '.gif';
@file_put_contents($gifPath, $ANIM);
/* Written BEFORE the first lookup: mn_local_index() reads a directory once
   and remembers it, so a file that appears later in the same request is not
   there as far as this process is concerned. */
$big = imagecreatetruecolor(900, 450);
imagejpeg($big, $dir . '/' . md5('QmBig') . '.jpg', 90);
$big = null;

/*
 * AND NOTHING IN HERE IS ALLOWED TO WARN.
 *
 * This is the one part of the library that touches the filesystem, where
 * the usual failure is not a wrong answer but a right answer with an
 * "Undefined array key" printed above it -- which on a page means a warning
 * rendered into the markup, and on an image endpoint means a corrupt file.
 * Errors the library suppresses on purpose still reach a custom handler, so
 * those are filtered out by error_reporting() rather than counted.
 */
$warned = array();
set_error_handler(function ($no, $str) use (&$warned) {
	if (error_reporting() & $no) $warned[] = $str;
	return true;
});

if (is_file($gifPath)) {
	$u = mn_thumb_art($cid_gif, $C, $P);
	ok(strpos($u, '/staking/images/nfts/thumbs/' . MN_THUMB_PX . '/' . $P . '/' . $C . '/') === 0,
	   'an animated GIF comes back as a thumbnail (' . $u . ')');
	$tf = __DIR__ . substr(strtok($u, '?'), strlen('/staking'));
	$ti = @getimagesize($tf);
	ok($ti && $ti[2] === IMAGETYPE_JPEG, 'which is a JPEG, a format that cannot animate');
	ok($ti && $ti[0] === 48 && $ti[1] === 32,
	   'at its own size, because 48x32 is already under the cap ('
	   . ($ti ? $ti[0] . 'x' . $ti[1] : '?') . ')');
	ok(filesize($tf) < 8192, 'and small (' . filesize($tf) . ' bytes)');

	/* Asked again it is not remade -- the mtime in the URL is the file's. */
	$again = mn_thumb_art($cid_gif, $C, $P);
	ok($again === $u, 'a second ask reuses it rather than making it again');

	/*
	 * AND A RE-UPLOADED ORIGINAL IS NOT MASKED BY THE OLD THUMBNAIL. The
	 * cache keys on the CID, so a replaced file keeps the same name and
	 * nothing but the mtime says it changed.
	 */
	@touch($gifPath, time() + 10);
	clearstatcache();
	$fresh = mn_thumb_art($cid_gif, $C, $P);
	ok($fresh !== $u, 'a newer original gets a new thumbnail');

	/* Oversized sources are brought down to the cap, never up. */
	$ub = mn_thumb_art('QmBig', $C, $P);
	$tb = __DIR__ . substr(strtok($ub, '?'), strlen('/staking'));
	$bi = @getimagesize($tb);
	ok($bi && max($bi[0], $bi[1]) === MN_THUMB_PX,
	   'a 900x450 original is capped at ' . MN_THUMB_PX . ' on its long side ('
	   . ($bi ? $bi[0] . 'x' . $bi[1] : '?') . ')');

	/* Nothing local, nothing to shrink: the gateway URL stands. */
	ok(mn_thumb_art('QmNotHere', $C, $P) === 'GATEWAY:QmNotHere',
	   'a picture with no local copy is left alone');

	/*
	 * TWO SCREENS, TWO SIZES, TWO FILES. The folder tiles want 320 and the
	 * grid of actual NFTs wants 640; a cache with one name for both serves
	 * whichever size was asked for first, and the mistake shows up as a
	 * soft grid or a needlessly heavy tile, never as an error.
	 */
	$ug = mn_thumb_art('QmBig', $C, $P, MN_GRID_PX);
	ok(strpos($ug, '/images/nfts/thumbs/' . MN_GRID_PX . '/') !== false,
	   'the grid size is cached under its own size (' . $ug . ')');
	ok($ug !== $ub, 'and is a different file from the tile size');
	$gi = @getimagesize(__DIR__ . substr(strtok($ug, '?'), strlen('/staking')));
	ok($gi && max($gi[0], $gi[1]) === MN_GRID_PX,
	   'and capped at ' . MN_GRID_PX . ' rather than at the tile size ('
	   . ($gi ? $gi[0] . 'x' . $gi[1] : '?') . ')');

	/*
	 * AND WHAT DOES NOT FIT IN THIS REQUEST IS COME BACK FOR.
	 *
	 * Eight a request is all a visitor should wait for, and a screen with
	 * 184 pictures then needs twenty-three visits to settle -- during
	 * which it is still the page somebody complained about. Out of budget
	 * is the one failure worth queueing: the file is there and readable.
	 */
	ok(mn_thumb_defers('cli') === false,
	   'a CLI run queues nothing -- there is no response to defer past');
	ok(mn_thumb_defers('litespeed') === true, 'a web request does');
	$GLOBALS['mn_thumb_cli'] = 1;                    /* the harness switch */
	$GLOBALS['mn_thumb_made'] = MN_THUMB_MAX;        /* spend it */
	unset($GLOBALS['mn_thumb_queue']);
	ok(mn_thumb_budget_left() === false, 'the budget can run out');
	$u2 = mn_thumb_art('QmBig', $C, $P, 123);
	ok(strpos($u2, '/images/nfts/thumbs/') === false,
	   'past it, the tile falls back to the original rather than waiting');
	$q = isset($GLOBALS['mn_thumb_queue']) ? $GLOBALS['mn_thumb_queue'] : array();
	ok(count($q) === 1,
	   'and the one it could not make is queued for after the response (' . count($q) . ')');
	/* Keyed on the destination: five tiles can want the same picture. */
	mn_thumb_art('QmBig', $C, $P, 123);
	$q = isset($GLOBALS['mn_thumb_queue']) ? $GLOBALS['mn_thumb_queue'] : array();
	ok(count($q) === 1, 'queued once however many tiles ask (' . count($q) . ')');
	$GLOBALS['mn_thumb_made'] = 0;
	unset($GLOBALS['mn_thumb_queue'], $GLOBALS['mn_thumb_max'],
	      $GLOBALS['mn_thumb_secs'], $GLOBALS['mn_thumb_cli']);

	restore_error_handler();
	ok(!$warned, 'and none of that raised a warning ('
	   . ($warned ? implode(' | ', array_slice($warned, 0, 2)) : 'none') . ')');

	mn_h_sweep($P, $C);
} else {
	restore_error_handler();
	ok(false, 'could not write a fixture image to test thumbnails');
}

/*
 * IMAGICK IS TRIED FIRST AND CANNOT BE EXECUTED HERE (this machine has no
 * ext/imagick, and the server's extension list is not knowable from a
 * harness), so what is checkable is the ORDER and the fallback -- which is
 * the part that matters: GD returns false for an animated WebP, not a
 * first frame, so a server without Imagick must still come out of this
 * with a working page and a tile that keeps its original.
 */
/*
 * READ WITH THE COMMENTS GONE. This file explains at length why it does
 * NOT call imagedestroy(), and a search for the word found the sentence
 * saying so -- which is an assertion that passes while the call is absent
 * and goes on passing after somebody puts it back. harness-strip.php is
 * the repo's stripper; it has caught this exact mistake before.
 */
require_once __DIR__ . '/harness-strip.php';
$mnlib_src = harness_strip_comments(file_get_contents(__DIR__ . '/lib/my-nfts-lib.php'));
ok(strpos($mnlib_src, '$ok = mn_thumb_imagick($src, $tmp, $px);') <
   strpos($mnlib_src, 'if (!$ok) $ok = mn_thumb_gd($src, $tmp, $px);'),
   'Imagick is tried before GD');
ok(strpos($mnlib_src, "if (!class_exists('Imagick')) return false;") !== false,
   'and simply declines when the extension is not there');
ok(strpos($mnlib_src, 'readImage($src . \'[0]\')') !== false,
   'reading frame zero only, so a 200-frame loop costs one frame of memory');
ok(strpos($mnlib_src, 'imagedestroy') === false,
   'and nothing calls imagedestroy(), which prints a deprecation in 8.5');

echo "\n-- the page draws what the library decided --\n";
$src = file_get_contents(__DIR__ . '/my-nfts.php');
ok(strpos($src, '$mn_nodes = ($mn_view === \'projects\') ? $mn_tree : $mn_pnode[\'colls\'];') !== false,
   'the folder grid is the tree at whichever level it is on');
/* Paint order IS the stacking order. A z-index ladder would have to be kept
   in step with the offsets by hand; reversing the list cannot drift. */
ok(strpos($src, 'array_reverse($mn_stack, true)') !== false,
   'the pile is drawn back to front, so no z-index has to agree with it');
ok(preg_match('/style="--n:<\?php echo max\(1, count\(\$mn_stack\)\)/', $src),
   'and the tile says how many cards are on it, which is what re-centres the fan');
ok(strpos($src, 'if ($mn_user && $mn_tree && $mn_view !== \'nfts\')') !== false,
   'a staker holding nothing gets the empty state, not an empty folder grid');
ok(strpos($src, "mn_thumb_art(\$t['ipfs'], \$t['collection_id'], \$t['project_id'])") !== false,
   'and the pile is drawn from thumbnails, not from 498MB of artwork');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
