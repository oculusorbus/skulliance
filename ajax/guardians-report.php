<?php
/**
 * ajax/guardians-report.php -- what the tab was doing when it died.
 *
 * ---------------------------------------------------------------------
 * WHY GUESSING HAD TO STOP.
 * ---------------------------------------------------------------------
 * REPORTED, over a whole morning: "It keeps freezing and booting me...
 * it kicks me out after about 15 seconds every time", with Safari's own
 * "A problem repeatedly occurred" -- the tab being killed.
 *
 * Three things were found and fixed on the way to this file, and each
 * of them was real: a sound bank of 31 audio objects, a chest modal
 * that covered every page with no way out, and rosters serving 4MB
 * pictures into 60px boxes. NONE of them was his fault, and the last
 * guess died when he said what he was holding: an iPhone 17. That
 * device does not fall over for a hundred megabytes, and a run driven
 * here at wave 75 -- harder than his 25 -- sits flat at 60MB with no
 * slow frames at all.
 *
 * So the measurements say the game is healthy and his phone says it is
 * not, and the gap between those two is the only thing left worth
 * having. He cannot open a console on a phone, and a crash takes the
 * console with it anyway.
 *
 * THIS IS THE BLACK BOX. The page leaves a breadcrumb as it goes down
 * -- sendBeacon survives a page being torn away, which is the whole
 * reason the browser has it -- and the admin screen reads them back.
 *
 * ---------------------------------------------------------------------
 * WHAT IT WILL NOT DO.
 * ---------------------------------------------------------------------
 * It is capped, it is per-user, and it stores NOTHING that is not about
 * the run: no addresses, no holdings, nothing from the session beyond
 * the id that owns the row. A diagnostic that quietly becomes tracking
 * is a worse thing than the bug it was chasing.
 *
 * It also never answers anything but 204. There is nothing a client
 * needs from this, and a reporter that can fail loudly is a reporter
 * that can take the page down a second way.
 */
include_once __DIR__ . '/../db.php';

/* Nothing to say back, ever. Set before any early exit so every path
   agrees. */
http_response_code(204);

$uid = intval($_SESSION['userData']['user_id'] ?? 0);
if ($uid <= 0) exit;

/*
 * BEACONS ARRIVE AS A BODY, not as a form: sendBeacon posts a Blob and
 * PHP does not populate $_POST for an arbitrary content type. Read the
 * raw body and accept a form post too, so the same endpoint works from
 * a plain fetch while testing.
 */
$raw = file_get_contents('php://input');
$in  = array();
if ($raw !== '' && $raw[0] === '{') {
	$j = json_decode($raw, true);
	if (is_array($j)) $in = $j;
} else {
	$in = $_POST;
}
if (!$in) exit;

$g = function ($k, $max = 120) use ($in) {
	$v = isset($in[$k]) ? (string) $in[$k] : '';
	/* Control characters out, length capped. Everything here is written
	   by a page we serve, which is exactly the reason not to trust it. */
	$v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v);
	return trim(mb_substr($v, 0, $max));
};
$n = function ($k) use ($in) { return isset($in[$k]) ? (int) $in[$k] : 0; };

$why   = $g('why', 40);              /* 'hidden' | 'error' | 'reject' | 'manual' */
$note  = $g('note', 400);            /* an error message, when there is one */
$wave  = $n('wave');
$tick  = $n('tick');
$heap  = $n('heap');                 /* MB, where the browser says */
$nodes = $n('nodes');
$imgs  = $n('imgs');
$secs  = $n('secs');                 /* seconds the page had been open */
$fpv   = $n('fpv') ? 1 : 0;
$sfx   = $n('sfx') ? 1 : 0;
$music = $n('music') ? 1 : 0;
$ua    = $g('ua', 200);
$vw    = $n('vw');
$vh    = $n('vh');
$dpr   = $g('dpr', 8);

if ($why === '') exit;

/*
 * THE TABLE MAKES ITSELF, because this is a diagnostic and it should
 * cost nobody a migration to turn on. mysqli_report is off platform
 * wide, so a failure here is a false return and not an exception --
 * which is the behaviour this wants: a black box that cannot record is
 * still not allowed to break the page it is recording.
 */
@$conn->query("CREATE TABLE IF NOT EXISTS guardians_reports (
  id           INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  why          VARCHAR(40)  NOT NULL DEFAULT '',
  note         VARCHAR(400) NOT NULL DEFAULT '',
  wave         INT NOT NULL DEFAULT 0,
  tick         INT NOT NULL DEFAULT 0,
  heap_mb      INT NOT NULL DEFAULT 0,
  nodes        INT NOT NULL DEFAULT 0,
  imgs         INT NOT NULL DEFAULT 0,
  secs_open    INT NOT NULL DEFAULT 0,
  fpv          TINYINT NOT NULL DEFAULT 0,
  sfx          TINYINT NOT NULL DEFAULT 0,
  music        TINYINT NOT NULL DEFAULT 0,
  vw           INT NOT NULL DEFAULT 0,
  vh           INT NOT NULL DEFAULT 0,
  dpr          VARCHAR(8) NOT NULL DEFAULT '',
  ua           VARCHAR(200) NOT NULL DEFAULT '',
  date_created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id), INDEX (date_created)
)");

/*
 * ONE PLAYER CANNOT FILL THE TABLE. A page that beacons on every
 * visibility change is a page that beacons a lot, and the interesting
 * rows are the last few rather than all of them.
 */
$cap = $conn->query("SELECT COUNT(*) AS n FROM guardians_reports
                      WHERE user_id = $uid AND date_created >= (NOW() - INTERVAL 1 HOUR)");
if ($cap && ($row = $cap->fetch_assoc()) && (int) $row['n'] >= 60) exit;

$e = function ($v) use ($conn) { return $conn->real_escape_string($v); };
@$conn->query("INSERT INTO guardians_reports
  (user_id, why, note, wave, tick, heap_mb, nodes, imgs, secs_open, fpv, sfx, music, vw, vh, dpr, ua)
  VALUES ($uid, '" . $e($why) . "', '" . $e($note) . "', $wave, $tick, $heap, $nodes, $imgs,
          $secs, $fpv, $sfx, $music, $vw, $vh, '" . $e($dpr) . "', '" . $e($ua) . "')");
exit;
