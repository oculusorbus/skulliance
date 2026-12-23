<?php
/**
 * lib/nft-thumb.php -- a 128px copy of an NFT picture, made once.
 *
 * REPORTED THREE TIMES, EACH TIME A STEP FURTHER IN. Tap Manage on the
 * Barracks, touch nothing, and an iPhone is back on whatever page it was
 * on before. Lazy loading moved it from the Barracks to the enlist
 * picker; paging the picker moved it back to the Barracks, arriving
 * sooner -- because a declared box makes the layout settle faster, so
 * the ten image requests fire sooner. The spike never got smaller.
 *
 * MEASURED, which is the only reason this is the right fix: every
 * soldier card renders the NFT at its full size -- 1000x941 -- inside a
 * 64px box. 570KB on the wire and 3.8MB of DECODED BITMAP each. Ten of
 * them is 5.7MB downloaded and 36MB of memory, on top of a realms page
 * already carrying 153MB of decoded images across 227 of them. iOS
 * answers that by throwing the tab away, and what comes back is the
 * previous history entry. loading="lazy" cannot save it: at 64px the
 * whole grid sits inside the browser's own lookahead, so every one of
 * them loads whatever it is marked.
 *
 * A 128px copy is 65KB of bitmap instead of 3.8MB. Fifty-seven times
 * less, for a picture shown at 64.
 *
 * IT CAN ALWAYS FALL BACK TO THE ORIGINAL, and that is the whole design.
 * No GD on this build, an unreadable source, a directory that is not
 * writable, a budget already spent -- every one of those returns the URL
 * it was given. The worst case is exactly today's behaviour, never a
 * broken picture.
 *
 * MADE AT MOST NFT_THUMB_BUDGET TIMES PER REQUEST. Resizing ten 1000px
 * images in one page load is its own stall, so the first render makes a
 * few and hands back originals for the rest; the next load makes a few
 * more. A roster settles over a handful of visits and then costs
 * nothing, because the thumb is a static file the web server sends.
 */

if (!defined('NFT_THUMB_W'))      define('NFT_THUMB_W', 128);
/*
 * TWELVE, NOT FOUR. Making a 128px copy from a file already on disk is
 * tens of milliseconds, and a Barracks page is ten cards -- a budget
 * that runs out halfway leaves the rest at full size, which is the
 * failure this whole thing is about. The budget is here to stop a
 * thousand-card page, not a roster.
 */
if (!defined('NFT_THUMB_BUDGET')) define('NFT_THUMB_BUDGET', 12);
/*
 * AND A WALL CLOCK, WHICH IS THE BUDGET THAT ACTUALLY BINDS.
 *
 * REPORTED: the Barracks took a full minute to open, once, and was
 * instant afterwards. That shape -- expensive the first time, free after
 * -- is this function and nothing else in that request.
 *
 * TWELVE IMAGES AT TWENTY SECONDS EACH IS A FOUR-MINUTE BUDGET. The count
 * was the only ceiling, and nft_thumb_make_imagick() allows each image
 * RESOURCETYPE_TIME of 20 seconds before Imagick gives up on it -- so a
 * handful of awkward pictures could own the request for a minute while
 * the player watched a loading bar. ("Imagick time limit exceeded" has
 * been seen on this platform already.)
 *
 * A COUNT CANNOT BOUND THIS because the cost per image is not bounded:
 * these are somebody else's PNGs at whatever size they minted them. Only
 * a clock can. When it runs out the remaining cards fall back to the
 * original picture -- heavy, visible, and exactly what they did before
 * thumbs existed -- and the next page load makes more.
 */
if (!defined('NFT_THUMB_MS'))     define('NFT_THUMB_MS', 2500);
if (!defined('NFT_THUMB_QUALITY'))define('NFT_THUMB_QUALITY', 82);

/** Is there an image library to resize with at all? Either will do. */
function nft_thumb_available() {
	return nft_thumb_has_imagick() || nft_thumb_has_gd();
}

/*
 * IMAGICK FIRST, AND NOT AS A PREFERENCE. lib/image-cache-lib.php already
 * resizes with it on this server, from web contexts as well as the CLI
 * worker -- so it is the one image library this platform has PROVEN it
 * has, where GD is an assumption the shell would answer wrongly (the
 * shell php is a different build from the one serving the site). GD stays
 * as the fallback for a host that has it the other way round.
 */
function nft_thumb_has_imagick() { return class_exists('Imagick'); }
function nft_thumb_has_gd() {
	return function_exists('imagecreatetruecolor') && function_exists('imagecopyresampled')
	    && function_exists('imagejpeg');
}

/** Which one made the last thumb, for the admin readout. */
function nft_thumb_engine() {
	if (nft_thumb_has_imagick()) return 'imagick';
	if (nft_thumb_has_gd())      return 'gd';
	return 'none';
}

/**
 * Imagick's half. Bounded the way image-cache-lib.php bounds its own --
 * an unbounded resize of somebody's 8000px artwork is how a page render
 * turns into a stall.
 */
function nft_thumb_make_imagick($source, $thumb, $w) {
	try {
		$im = new Imagick();
		$im->setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
		$im->setResourceLimit(Imagick::RESOURCETYPE_MAP, 256 * 1024 * 1024);
		/*
		 * FIVE SECONDS, WAS TWENTY. This is the ceiling on ONE picture, and
		 * twenty of them is longer than any player will wait for a modal --
		 * three awkward images at the old limit is the minute that was
		 * reported. Five is still far above a normal resize (milliseconds)
		 * and well under the point where somebody decides the page is
		 * broken. The request-wide clock below is the real bound; this stops
		 * a single picture eating all of it.
		 */
		if (defined('Imagick::RESOURCETYPE_TIME')) $im->setResourceLimit(Imagick::RESOURCETYPE_TIME, 5);
		$im->readImage($source);
		/* The first frame only: an animated GIF would otherwise write every
		   frame and come back as a file nothing can show at this size. */
		$im = $im->coalesceImages();
		$im->setIteratorIndex(0);
		$flat = $im->getImage();
		/* Centre crop to a square, which is the framing object-fit: cover
		   already gives these in the markup. */
		$flat->cropThumbnailImage($w, $w);
		$flat->setImageFormat('jpeg');
		$flat->setImageCompressionQuality(NFT_THUMB_QUALITY);
		/* A white ground so a transparent PNG does not flatten to black. */
		$flat->setImageBackgroundColor('white');
		if (method_exists($flat, 'mergeImageLayers')) {
			$flat = $flat->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
			$flat->setImageFormat('jpeg');
			$flat->setImageCompressionQuality(NFT_THUMB_QUALITY);
		}
		$tmp = $thumb . '.' . getmypid() . '.tmp';
		$ok = $flat->writeImage($tmp);
		$flat->clear(); $im->clear();
		if (!$ok || !is_file($tmp)) { @unlink($tmp); return false; }
		if (!@rename($tmp, $thumb)) { @unlink($tmp); return false; }
		return true;
	} catch (Throwable $e) {
		error_log('nft_thumb: imagick failed on ' . basename($source) . ' -- ' . $e->getMessage());
		return false;
	}
}

/**
 * The cached-image path a URL points at, or '' if it is not one of ours.
 *
 * DELIBERATELY NARROW. Only ever /staking/images/nfts/<digits>/<digits>/
 * <32 hex>.<ext> -- the shape getIPFS() builds. A data: URI, an IPFS
 * gateway, an artist's own host and anything with a traversal in it all
 * come back empty and are left alone.
 */
function nft_thumb_source($url) {
	$url = (string) $url;
	$path = parse_url($url, PHP_URL_PATH);
	if (!is_string($path) || $path === '') return '';
	if (!preg_match('~^/staking/images/nfts/(\d+)/(\d+)/([0-9a-f]{32})\.(jpe?g|png|gif|webp)$~i',
	                $path, $m)) return '';
	$abs = dirname(__DIR__) . '/images/nfts/' . $m[1] . '/' . $m[2] . '/' . $m[3] . '.' . $m[4];
	return is_file($abs) ? $abs : '';
}

/** Where the thumb for a source file lives. Beside it, so one directory. */
function nft_thumb_path($source, $w = NFT_THUMB_W) {
	$dir  = dirname($source);
	$base = pathinfo($source, PATHINFO_FILENAME);
	return $dir . '/' . $base . '_' . (int) $w . '.jpg';
}

/** That path as a URL the browser can ask for, with a cache-buster. */
function nft_thumb_url_for($thumb) {
	$rel = strstr($thumb, '/images/nfts/');
	if ($rel === false) return '';
	$mtime = @filemtime($thumb);
	return '/staking' . $rel . ($mtime ? '?v=' . $mtime : '');
}

/**
 * Make one. Returns true if the thumb is now on disk.
 *
 * Square and cropped from the centre, because the markup shows these
 * with object-fit: cover -- a letterboxed thumb would be a different
 * picture from the one the page has always drawn.
 */
function nft_thumb_make($source, $thumb, $w = NFT_THUMB_W) {
	if (!nft_thumb_available()) return false;
	$w = max(16, min(512, (int) $w));
	if (nft_thumb_has_imagick() && nft_thumb_make_imagick($source, $thumb, $w)) return true;
	if (!nft_thumb_has_gd()) return false;
	$info = @getimagesize($source);
	if (!is_array($info) || empty($info[0]) || empty($info[1])) return false;
	list($sw, $sh) = $info;

	$src = null;
	switch ($info[2]) {
		case IMAGETYPE_JPEG: if (function_exists('imagecreatefromjpeg')) $src = @imagecreatefromjpeg($source); break;
		case IMAGETYPE_PNG:  if (function_exists('imagecreatefrompng'))  $src = @imagecreatefrompng($source);  break;
		case IMAGETYPE_GIF:  if (function_exists('imagecreatefromgif'))  $src = @imagecreatefromgif($source);  break;
		case IMAGETYPE_WEBP: if (function_exists('imagecreatefromwebp')) $src = @imagecreatefromwebp($source); break;
	}
	if (!$src) return false;

	$dst = @imagecreatetruecolor($w, $w);
	if (!$dst) { @imagedestroy($src); return false; }
	/* A white ground, so a transparent PNG does not come out black when it
	   is flattened into a JPEG. */
	$white = @imagecolorallocate($dst, 255, 255, 255);
	if ($white !== false) @imagefill($dst, 0, 0, $white);

	/* Centre crop to a square, the same framing object-fit: cover gives. */
	$side = min($sw, $sh);
	$sx = (int) (($sw - $side) / 2);
	$sy = (int) (($sh - $side) / 2);
	$ok = @imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $w, $w, $side, $side);
	@imagedestroy($src);
	if (!$ok) { @imagedestroy($dst); return false; }

	/* Written to a temporary name and renamed, so a request that dies
	   halfway cannot leave a truncated JPEG for everybody else to serve. */
	$tmp = $thumb . '.' . getmypid() . '.tmp';
	$made = @imagejpeg($dst, $tmp, NFT_THUMB_QUALITY);
	@imagedestroy($dst);
	if (!$made) { @unlink($tmp); return false; }
	if (!@rename($tmp, $thumb)) { @unlink($tmp); return false; }
	return true;
}

/**
 * THE ONE FUNCTION CALLERS USE. Hand it what getIPFS() returned and get
 * back either a thumb URL or the same string.
 *
 * Never throws, never returns an empty string for a non-empty input, and
 * never returns a URL for a file that is not there.
 */
function nft_thumb($url, $w = NFT_THUMB_W) {
	static $spent = 0;
	static $began = null;
	if ($began === null) $began = microtime(true);
	$url = (string) $url;
	if ($url === '') return $url;

	$source = nft_thumb_source($url);
	if ($source === '') return $url;              /* not one of ours */

	$thumb = nft_thumb_path($source, $w);
	/*
	 * A STALE THUMB IS WORSE THAN NONE. The source is re-cached when art
	 * is refreshed (see ensureNFTImageCached), so a thumb older than its
	 * source is a picture of something that changed.
	 */
	if (is_file($thumb) && @filemtime($thumb) >= @filemtime($source)) {
		$out = nft_thumb_url_for($thumb);
		return $out !== '' ? $out : $url;
	}

	if ($spent >= NFT_THUMB_BUDGET) return $url;  /* next page load makes more */
	/*
	 * CHECKED BEFORE THE WORK, NOT AFTER. Testing afterwards still lets the
	 * last picture run its full RESOURCETYPE_TIME past the deadline, which
	 * on a page of awkward art is most of the delay being fixed.
	 */
	if ((microtime(true) - $began) * 1000 >= NFT_THUMB_MS) return $url;
	$spent++;
	if (!nft_thumb_make($source, $thumb, $w)) return $url;
	$out = nft_thumb_url_for($thumb);
	return $out !== '' ? $out : $url;
}

/**
 * How far along a collection is, for the admin screen: how many cached
 * NFT pictures have a thumb beside them.
 *
 * Counts files rather than asking the database, because the thumbs ARE
 * files and a count from anywhere else could disagree with what the
 * browser is actually being sent.
 */
function nft_thumb_progress($limit = 20000) {
	$root = dirname(__DIR__) . '/images/nfts';
	$out = array('sources' => 0, 'thumbs' => 0, 'available' => nft_thumb_available());
	if (!is_dir($root)) return $out;
	$suffix = '_' . NFT_THUMB_W . '.jpg';
	foreach ((array) @glob($root . '/*/*/*.*') as $f) {
		if ($out['sources'] + $out['thumbs'] >= $limit) break;
		if (substr($f, -strlen($suffix)) === $suffix) { $out['thumbs']++; continue; }
		if (preg_match('~/[0-9a-f]{32}\.(jpe?g|png|gif|webp)$~i', $f)) $out['sources']++;
	}
	return $out;
}

/* The stand-in for art we do not hold. Already on every page. */
if (!defined('NFT_THUMB_PLACEHOLDER')) define('NFT_THUMB_PLACEHOLDER', 'icons/skull.png');

/**
 * WHAT A 64px CARD SHOULD ACTUALLY ASK FOR.
 *
 * nft_thumb() can only shrink a picture we hold. For art that has never
 * been through the image cache -- a collection just added, a gateway
 * that was slow the night it was fetched -- getIPFS() hands back an IPFS
 * URL, and the card then pulls FULL-SIZE art off somebody else's host
 * into a 64px box. That is the same 3.8MB-per-picture spike the thumbs
 * exist to remove, and it is the one case thumbs cannot touch.
 *
 * So the card stops asking for it. A picture we do not hold is drawn as
 * the placeholder and the row carries the nft id, so the page can ask
 * the server to cache it afterwards and swap the real one in. THE PAGE
 * LOADS EITHER WAY, which is the whole point: art is not a thing a
 * screen should fail to open over.
 *
 * Returns array($src, $need_cache).
 */
function nft_card_src($url, $w = NFT_THUMB_W) {
	$url = (string) $url;
	if ($url === '') return array(NFT_THUMB_PLACEHOLDER, false);
	/*
	 * NOTHING TO RESIZE WITH IS THE ONE CASE THAT KEEPS THE ORIGINAL.
	 * With no Imagick and no GD, every card would be a placeholder for
	 * good -- a worse page than a heavy one, and nothing here could ever
	 * fix it. Behave exactly as before and let the size be the problem.
	 */
	if (!nft_thumb_available()) return array($url, false);

	$source = nft_thumb_source($url);
	if ($source === '') {
		/* An inline SVG is already tiny and is not a file we can cache. */
		if (strpos($url, 'data:image') === 0) return array($url, false);
		return array(NFT_THUMB_PLACEHOLDER, true);
	}

	$thumbed = nft_thumb($url, $w);
	if ($thumbed !== $url) return array($thumbed, false);
	/*
	 * We hold it but could not shrink it -- a corrupt file, or the
	 * budget spent on a page with more cards than the cap. Showing the
	 * original is what this did before thumbs existed, and hiding art we
	 * actually have would be a worse trade than one heavy picture.
	 */
	return array($url, false);
}
