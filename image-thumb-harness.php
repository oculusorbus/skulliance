<?php
/**
 * image-thumb-harness.php -- CLI only. Real files, real resizes, no network.
 *
 * MEASURED ON THE LIVE PAGE, as one player sees it: the raid target cards
 * put the realm theme picture in a 90x90 slot and were served the
 * original -- 2048x1536, TWELVE MEGABYTES of decoded bitmap each, and
 * thirteen of them loaded on one realms page. That is the same fault the
 * soldier cards had, one surface along, and it is the biggest thing left
 * on that page now the NFTs are thumbed.
 *
 * The resizer itself is not new: lib/music-videos.php has had one since
 * the videos grid hit the same wall. It moved to lib/image-thumb.php so
 * there is one set of rules about when a thumb is stale rather than two,
 * and this file holds that move to account.
 *
 * WHAT MUST NOT GO WRONG, and all of it is silent:
 *   a thumb that is not actually smaller;
 *   a thumb served for a picture that has since been replaced;
 *   two callers at different sizes sharing one file;
 *   any failure costing the page its picture instead of just the saving.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/lib/image-thumb.php';

$root = sys_get_temp_dir() . '/skl-thumb-harness-' . getmypid();
@mkdir($root . '/images/themes', 0775, true);
ok(is_dir($root . '/images/themes'), 'the test tree could not be made');
$mk = function ($name, $w, $h) use ($root) {
	$f = $root . '/images/themes/' . $name;
	$im = imagecreatetruecolor($w, $h);
	imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 160));
	imagefilledellipse($im, (int)($w/2), (int)($h/2), (int)($w/3), (int)($h/3),
	                   imagecolorallocate($im, 240, 120, 40));
	imagejpeg($im, $f, 92);
	return $f;
};

echo "the copy is real and very much smaller\n";
$src = $mk('30.jpg', 2048, 1536);
$out = skl_image_thumb($root, 'images/themes/30.jpg', 180);
ok($out !== 'images/themes/30.jpg', 'no thumb was made for an oversized picture');
$abs = $root . '/' . $out;
ok(is_file($abs), 'the returned path does not exist on disk');
$d = is_file($abs) ? getimagesize($abs) : array(0, 0);
ok($d[0] === 180, 'the thumb is ' . $d[0] . 'px wide, not the 180 asked for');
ok($d[1] === 135,
   'the aspect ratio was not kept (' . $d[0] . 'x' . $d[1] . '), so the card shows a '
 . 'different crop from the one it showed before');
/* The number this exists for: decoded bitmap, not file size. */
$saved = (2048 * 1536) / max(1, $d[0] * $d[1]);
ok($saved > 50,
   'the thumb saves only ' . round($saved) . 'x of decoded memory, where a 90px slot being '
 . 'handed a 2048px picture needs about a hundred');

echo "\nmade once, and rebuilt only when the picture changes\n";
$was = filemtime($abs);
clearstatcache();
$again = skl_image_thumb($root, 'images/themes/30.jpg', 180);
ok($again === $out, 'the second call returned a different path');
clearstatcache();
ok(filemtime($abs) === $was,
   'the thumb was rebuilt for a request that already had one, so every page view pays to '
 . 'resize the same pictures again');
/* The art arrives by FTP and can be replaced in place. */
touch($abs, time() - 7200);
touch($src, time() - 60);
clearstatcache();
skl_image_thumb($root, 'images/themes/30.jpg', 180);
clearstatcache();
ok(filemtime($abs) > time() - 30,
   'a thumb older than the picture it came from was served anyway, so a replaced theme keeps '
 . 'showing the art it used to have');

echo "\ntwo sizes are two files\n";
/*
 * THE ONE THING THAT CHANGED IN THE MOVE. mv_thumb() wrote
 * thumbs/<basename>, so the first caller's width won and anybody asking
 * for another size silently got that one. With one caller it was
 * invisible; the raid cards want 180 and 480 on the same picture.
 */
$small = skl_image_thumb($root, 'images/themes/30.jpg', 180);
$big   = skl_image_thumb($root, 'images/themes/30.jpg', 480);
ok($small !== $big,
   'both widths resolved to the same file, so one caller is being served the other\'s size');
$ds = getimagesize($root . '/' . $small);
$db = getimagesize($root . '/' . $big);
ok($ds[0] === 180 && $db[0] === 480,
   'the two sizes are ' . $ds[0] . ' and ' . $db[0] . ', so the name carries the width but '
 . 'the file does not');

echo "\nand every failure costs the saving, never the picture\n";
ok(skl_image_thumb($root, 'images/themes/nope.jpg', 180) === 'images/themes/nope.jpg',
   'a missing source returned something other than what it was given, so the page would ask '
 . 'for a file that cannot exist');
/* Already small enough: copying it would be work for nothing. */
$mk('tiny.jpg', 120, 90);
ok(skl_image_thumb($root, 'images/themes/tiny.jpg', 180) === 'images/themes/tiny.jpg',
   'a picture already smaller than the target was copied anyway');
/* An unwritable thumbs directory must not take the art down with it. */
$lock = $root . '/images/themes/thumbs';
@chmod($lock, 0555);
$ro = skl_image_thumb($root, 'images/themes/30.jpg', 999);
@chmod($lock, 0775);
ok($ro === 'images/themes/30.jpg' || strpos($ro, '999') !== false,
   'an unwritable thumbs directory returned neither a thumb nor the original');

echo "\ntheme_thumb() is the realms page's door to it\n";
ok(theme_thumb(0) === '', 'a theme id of zero produced a path');
ok(theme_thumb(-5) === '', 'a negative theme id produced a path');
ok(theme_thumb(99999) === 'images/themes/99999.jpg',
   'a theme with no file on disk did not fall back to the original path, so its onerror never '
 . 'gets the chance to put the placeholder in');

echo "\nthe pages that measured badly now ask for the small one\n";
$db = (string) @file_get_contents(__DIR__ . '/db.php');
ok($db !== '', 'db.php could not be read');
ok(strpos($db, "lib/image-thumb.php") !== false, 'db.php does not pull in the resizer');
ok(preg_match("~rtc-theme' src='\"\\.theme_thumb\\(~", $db) === 1,
   'the raid target cards still ask for the full-size theme -- a 90x90 slot being handed '
 . '2048x1536, which is where the thirteen loads measured on the live page came from');
ok(preg_match("~rc-theme-img.*theme_thumb\\(~", $db) === 1,
   'the raid cards still ask for the full-size theme');
ok(preg_match("~url\\(\"\\.theme_thumb\\(\\\$tid, 480\\)~", $db) === 1,
   'the raid card columns still background themselves with the full-size theme. That one is '
 . 'CSS, so loading="lazy" never reached it at all');
$rl = (string) @file_get_contents(__DIR__ . '/realms.php');
ok(strpos($rl, "images/themes/thumbs/' + _escHtml(realm.theme_id) + '_180.jpg") !== false,
   'the launch animation still builds a full-size theme URL');
ok(strpos($rl, "this.dataset.full") !== false,
   'that one has no second fallback, so a theme whose thumb has not been made yet drops '
 . 'straight to the placeholder instead of showing the real picture');
/* And the videos page keeps working through the same function. */
$mv = (string) @file_get_contents(__DIR__ . '/lib/music-videos.php');
ok(strpos($mv, 'skl_image_thumb($webroot, $rel, $maxw)') !== false,
   'mv_thumb() no longer forwards to the shared resizer, so there are two of them again');

/* Clean up the tree. */
foreach ((array) @glob($root . '/images/themes/thumbs/*') as $f) @unlink($f);
@rmdir($root . '/images/themes/thumbs');
foreach ((array) @glob($root . '/images/themes/*') as $f) @unlink($f);
@rmdir($root . '/images/themes'); @rmdir($root . '/images'); @rmdir($root);
ok(!is_dir($root), 'the test tree was left behind in the temp directory');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
