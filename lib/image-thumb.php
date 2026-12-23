<?php
/**
 * lib/image-thumb.php -- a small copy of a picture that is already on the
 * server.
 *
 * EXTRACTED FROM mv_thumb() IN lib/music-videos.php, unchanged in
 * substance, because a second surface needed exactly the same thing and
 * two copies of a resizer is two sets of rules about when a thumb is
 * stale. The videos page keeps its own name for it.
 *
 * THE WIDTH IS IN THE FILENAME NOW, which the original did not do. It
 * wrote thumbs/<basename>, so the first caller's width won and a second
 * caller asking for a different size silently got the first one's file.
 * With one caller that was invisible; with two it is a bug waiting.
 *
 * A small copy of a big image, made once and kept.
 *
 * THE REALM THEME ART IS 2000x1500 AND UP TO 1.4MB. Twelve of those behind
 * a 380px tile is ten megabytes to look at a grid: the page sat spinning,
 * and -- worse -- the video a visitor then clicked had to queue behind
 * them for one of the browser's six connections, so it looked like the
 * films were broken when they were only waiting.
 *
 * GENERATED FROM A FILE ALREADY ON THE SERVER, which is the only kind of
 * image this repo can make: the originals arrive by FTP and nothing here
 * can add one. Written once and reused; if the source is ever replaced,
 * a newer mtime rebuilds it.
 *
 * ANY FAILURE RETURNS THE ORIGINAL. An unwritable directory, no GD, a
 * corrupt jpeg -- none of those should cost the page its picture, they
 * should only cost it the saving.
 */

function skl_image_thumb($webroot, $rel, $maxw = 620) {

	$root = rtrim($webroot, '/');
	$src  = $root . '/' . $rel;
	if (!is_file($src) || !function_exists('imagecreatefromjpeg')) return $rel;

	$dir = $root . '/images/themes/thumbs';
	if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return $rel;

	/* The width is part of the name: one source can have several sizes
	   and they must not overwrite each other. */
	$base   = pathinfo($rel, PATHINFO_FILENAME) . '_' . (int) $maxw . '.jpg';
	$out    = $dir . '/' . $base;
	$relOut = 'images/themes/thumbs/' . $base;
	/* Fresh enough? The source changing is the only thing that invalidates
	   it, and comparing mtimes is cheaper than any other answer. */
	if (is_file($out) && @filemtime($out) >= @filemtime($src)) return $relOut;

	$d = @getimagesize($src);
	if (!$d || $d[0] <= 0) return $rel;
	/* Already small enough: copying it would be work for nothing. */
	if ($d[0] <= $maxw) return $rel;

	$im = @imagecreatefromjpeg($src);
	if (!$im) return $rel;
	$w = $maxw;
	$h = (int) round($d[1] * ($maxw / $d[0]));
	$tn = @imagecreatetruecolor($w, $h);
	if (!$tn) return $rel;
	imagecopyresampled($tn, $im, 0, 0, 0, 0, $w, $h, $d[0], $d[1]);
	/* Written to a temp name and renamed, because two visitors can arrive
	   at once and a half-written jpeg is worse than a big one. */
	$tmp = $out . '.' . getmypid() . '.tmp';
	$okw = @imagejpeg($tn, $tmp, 82) && @rename($tmp, $out);
	if (!$okw) { @unlink($tmp); return $rel; }
	return $relOut;
}

/**
 * The realm theme picture at a size something actually shows it.
 *
 * MEASURED ON THE LIVE PAGE: the raid target cards put these in a 90x90
 * slot and were being served the originals -- 2048x1536, twelve megabytes
 * of decoded bitmap EACH, thirteen of them on one player's realms page.
 * That is the same fault the soldier cards had, one surface along, and
 * the same answer.
 *
 * Returns a web path, always. A missing file, an unwritable directory, no
 * GD: every one of those gives back the original, so the worst case is
 * what the page did before.
 */
function theme_thumb($theme_id, $maxw = 180) {
	$id = (int) $theme_id;
	if ($id <= 0) return '';
	$rel = 'images/themes/' . $id . '.jpg';
	return skl_image_thumb(dirname(__DIR__), $rel, $maxw);
}
