<?php
/**
 * ajax/nav-trace.php -- the browser reporting where it actually ended up.
 *
 * NO skulliance.php. This is the one endpoint that must never redirect:
 * it is called from the page that has just loaded, by code whose whole
 * job is to describe a navigation that went wrong, and a login gate
 * bouncing it would turn the report into another navigation. db.php
 * resumes the session and nothing else here reads the database.
 *
 * SIGNED IN ONLY, and throttled to one report every ten seconds per
 * session: the file this writes to is on disk and public endpoints that
 * append to disk are an invitation. A signed-out visitor gets silence
 * rather than an error -- there is nothing for them to fix.
 */
include '../db.php';
require_once __DIR__ . '/../lib/nav-trace-lib.php';

header('Content-Type: text/plain');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo 'post only'; exit; }
if (!isset($_SESSION['userData']['user_id'])) { echo 'ignored'; exit; }

$now  = time();
$last = isset($_SESSION['nav_trace_at']) ? (int) $_SESSION['nav_trace_at'] : 0;
if ($now - $last < 10) { echo 'throttled'; exit; }
$_SESSION['nav_trace_at'] = $now;

$ok = navtrace_add(array(
	'kind'  => isset($_POST['kind'])  ? $_POST['kind']  : '',
	'want'  => isset($_POST['want'])  ? $_POST['want']  : '',
	'got'   => isset($_POST['got'])   ? $_POST['got']   : '',
	'from'  => isset($_POST['from'])  ? $_POST['from']  : '',
	'label' => isset($_POST['label']) ? $_POST['label'] : '',
	'gap'   => isset($_POST['gap'])   ? $_POST['gap']   : 0,
	'w'     => isset($_POST['w'])     ? $_POST['w']     : 0,
	'app'   => isset($_POST['app'])   ? $_POST['app']   : 0,
	'ua'    => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '',
	'who'   => (int) $_SESSION['userData']['user_id'],
	/* username first, name second: both are in the session on this
	   platform and username is the handle the admin screens print. */
	'name'  => isset($_SESSION['userData']['username']) ? $_SESSION['userData']['username']
	         : (isset($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : ''),
));

echo $ok ? 'ok' : 'ignored';
if (isset($conn) && $conn) $conn->close();
