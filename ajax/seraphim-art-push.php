<?php
/**
 * ajax/seraphim-art-push.php -- get the Seraphim art off one browser.
 *
 * WHY THIS EXISTS. admin-seraphim.php takes its five plates through a
 * file input and keeps them in that browser's IndexedDB, which was right
 * while the page was a sketchpad: the art is megabytes, it was changing
 * hourly, and nothing else needed it.
 *
 * It stopped being right the moment the room became a stage in the game.
 * The board, the two heads and the two rings existed in exactly one
 * Chrome profile -- not in the repo, not on the server, not anywhere a
 * second person or a second machine could reach -- and the next step
 * (baking the board into a plate and the heads and rings into sprites)
 * cannot start without the files. The same lesson the room's geometry
 * taught an hour earlier, with bigger files.
 *
 * SO THE BROWSER HANDS THEM BACK. The page reads each blob out of
 * IndexedDB and posts it here; this writes it under images/seraphim/
 * where every other image on the platform lives.
 *
 * NARROW ON PURPOSE. Admin only, five fixed names, images only, and the
 * file is DECODED AND RE-ENCODED rather than moved -- what lands on disk
 * is pixels this server drew, so nothing that merely looks like a PNG
 * can arrive by this route.
 */
include_once '../db.php';
include_once '../skulliance.php';
require_once __DIR__ . '/../admin-lib.php';

header('Content-Type: application/json');

$sa_rights = adminRights();
if (empty($sa_rights['ok'])) {
	http_response_code(403);
	echo json_encode(array('ok' => false, 'why' => 'admin only'));
	exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	http_response_code(405);
	echo json_encode(array('ok' => false, 'why' => 'POST only'));
	exit;
}

/* The five plates the room draws with, and nothing else. */
$sa_keys = array('bg', 'h1', 'h2', 'ro', 'ri');
$key = isset($_POST['key']) ? (string) $_POST['key'] : '';
if (!in_array($key, $sa_keys, true)) {
	echo json_encode(array('ok' => false, 'why' => 'unknown plate'));
	exit;
}
if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
	echo json_encode(array('ok' => false, 'why' => 'no file'));
	exit;
}

$tmp = $_FILES['file']['tmp_name'];
$sz  = @getimagesize($tmp);
if (!$sz || empty($sz[0]) || empty($sz[1])) {
	echo json_encode(array('ok' => false, 'why' => 'not an image'));
	exit;
}
/* 40 megapixels is far past anything painted for a 6-unit-wide table and
   is the point at which decoding it would be the attack rather than the
   file. */
if ($sz[0] * $sz[1] > 40000000) {
	echo json_encode(array('ok' => false, 'why' => 'image is too large'));
	exit;
}

$im = null;
switch ($sz[2]) {
	case IMAGETYPE_PNG:  $im = @imagecreatefrompng($tmp);  break;
	case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($tmp); break;
	case IMAGETYPE_WEBP: $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : null; break;
	case IMAGETYPE_GIF:  $im = @imagecreatefromgif($tmp);  break;
}
if (!$im) {
	echo json_encode(array('ok' => false, 'why' => 'could not decode that image'));
	exit;
}

/* ALPHA SURVIVES. Four of the five are cut-outs with transparent
   backgrounds, and that transparency is the whole reason the head can be
   stamped over the board -- a flattened one would arrive as a head on a
   grey rectangle. */
imagealphablending($im, false);
imagesavealpha($im, true);

$dir = dirname(__DIR__) . '/images/seraphim';
if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
	echo json_encode(array('ok' => false, 'why' => 'could not make images/seraphim'));
	exit;
}
$path = $dir . '/' . $key . '.png';
if (!@imagepng($im, $path, 6)) {
	imagedestroy($im);
	echo json_encode(array('ok' => false, 'why' => 'could not write the file'));
	exit;
}
imagedestroy($im);

echo json_encode(array(
	'ok'   => true,
	'key'  => $key,
	'w'    => (int) $sz[0],
	'h'    => (int) $sz[1],
	'bytes'=> (int) @filesize($path),
	'url'  => 'images/seraphim/' . $key . '.png'
));
