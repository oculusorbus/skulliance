<?php
/**
 * lib/nav-trace-lib.php -- where a tap actually landed.
 *
 * REPORTED TWICE ON THE SAME NIGHT. One player: "when I click on manage,
 * in the Barracks, it shows my soldiers for a few seconds, then goes
 * directly to the DHC Arena page". Another, within the hour: "I tried to
 * access the fighters page from the main menu and it took me to a
 * different page also".
 *
 * WHAT THE CODE SAYS IS IMPOSSIBLE. There is no redirect to dhcarena.php
 * anywhere on the platform -- not a header('Location:'), not a scripted
 * navigation, not on realms.php, not on dhcfighters.php. The only way to
 * arrive there is a link to it being followed. So either a tap landed on
 * a link nobody aimed at, or something is navigating that is not in the
 * source I can read. Both are invisible afterwards: the player sees the
 * wrong page and has no way to say what they actually pressed.
 *
 * So the browser records it. header.php writes down the link it is about
 * to follow, and the next page compares that against where it ended up.
 * They disagree, or there was no link at all, and the browser says so.
 *
 * A FILE, NOT A TABLE. There is no schema to run, nothing to migrate, and
 * when the question is answered the whole thing is one unlink -- which is
 * the right shape for something that exists to settle an argument. It
 * lives beside the homepage's cached figures in the system temp
 * directory, capped at NAVTRACE_MAX rows, oldest dropped first.
 *
 * NOTHING HERE TRUSTS ITS INPUT. Every field arrives from a browser, so
 * every field is cut to a safe alphabet and a length before it is
 * written, and the admin page escapes it again on the way out.
 */

if (!defined('NAVTRACE_MAX')) define('NAVTRACE_MAX', 300);

/** One file, beside the homepage's cached figures. */
function navtrace_file() {
	return sys_get_temp_dir() . '/sk-nav-trace.jsonl';
}

/**
 * A browser-supplied string, made safe to store and to print.
 *
 * Deliberately narrow: page names, labels and user agents are all that
 * come through here, and none of them need anything outside this set.
 * Everything else becomes a space rather than being dropped silently,
 * so a mangled value still reads as "something was here".
 */
function navtrace_clean($s, $max = 120) {
	$s = (string) $s;
	$s = preg_replace('~[^A-Za-z0-9 _\-\./#?=&:,;%\(\)\+]~', ' ', $s);
	$s = preg_replace('~\s+~', ' ', $s);
	$s = trim($s);
	if ($max > 0 && strlen($s) > $max) $s = substr($s, 0, $max);
	return $s;
}

/**
 * Write one. Returns false when there is nothing worth writing.
 *
 * "want" and "got" the same is not an event -- it is a link that worked,
 * which is every other click on the platform.
 */
function navtrace_add($row) {
	if (!is_array($row)) return false;
	$kind = isset($row['kind']) ? navtrace_clean($row['kind'], 12) : '';
	if ($kind !== 'mismatch' && $kind !== 'nolink' && $kind !== 'wentback') return false;
	$want = isset($row['want']) ? navtrace_clean($row['want'], 80) : '';
	$got  = isset($row['got'])  ? navtrace_clean($row['got'], 80)  : '';
	if ($got === '') return false;
	if ($kind === 'mismatch' && ($want === '' || $want === $got)) return false;

	$out = array(
		'at'    => time(),
		'kind'  => $kind,
		'who'   => isset($row['who']) ? (int) $row['who'] : 0,
		'name'  => isset($row['name']) ? navtrace_clean($row['name'], 40) : '',
		'want'  => $want,
		'got'   => $got,
		'from'  => isset($row['from']) ? navtrace_clean($row['from'], 80) : '',
		'label' => isset($row['label']) ? navtrace_clean($row['label'], 40) : '',
		'gap'   => isset($row['gap']) ? max(0, min(600000, (int) $row['gap'])) : 0,
		'w'     => isset($row['w']) ? max(0, min(9999, (int) $row['w'])) : 0,
		'app'   => !empty($row['app']) ? 1 : 0,
		'ua'    => isset($row['ua']) ? navtrace_clean($row['ua'], 120) : '',
	);
	$line = json_encode($out);
	if ($line === false) return false;

	$f = navtrace_file();
	if (@file_put_contents($f, $line . "\n", FILE_APPEND | LOCK_EX) === false) return false;
	navtrace_trim($f);
	return true;
}

/**
 * Keep the newest NAVTRACE_MAX and drop the rest.
 *
 * Only when it is actually over, because the rewrite is the expensive
 * half and the common case is a file with a dozen lines in it.
 */
function navtrace_trim($f = null) {
	$f = $f === null ? navtrace_file() : $f;
	$lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	if (!is_array($lines) || count($lines) <= NAVTRACE_MAX) return 0;
	$keep = array_slice($lines, -NAVTRACE_MAX);
	@file_put_contents($f, implode("\n", $keep) . "\n", LOCK_EX);
	return count($lines) - count($keep);
}

/** Newest first, because the one you are reading about just happened. */
function navtrace_read($limit = 200) {
	$limit = max(1, min(NAVTRACE_MAX, (int) $limit));
	$lines = @file(navtrace_file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	if (!is_array($lines)) return array();
	$lines = array_slice($lines, -$limit);
	$out = array();
	foreach ($lines as $l) {
		$r = json_decode($l, true);
		/* A half-written line from a torn append is skipped rather than
		   taking the whole readout down with it. */
		if (is_array($r) && isset($r['got'])) $out[] = $r;
	}
	return array_reverse($out);
}

/** How many are on file, without decoding any of them. */
function navtrace_count() {
	$lines = @file(navtrace_file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	return is_array($lines) ? count($lines) : 0;
}

/** Start again. Returns true if there was anything to remove. */
function navtrace_clear() {
	$f = navtrace_file();
	if (!file_exists($f)) return false;
	return (bool) @unlink($f);
}

/**
 * What a row means, in the founder's words rather than the field names.
 *
 * The two kinds are genuinely different questions and showing them under
 * one heading would hide that: one says a link went somewhere other than
 * where it pointed, the other says a page was reached with nothing
 * having been pressed at all.
 */
function navtrace_says($row) {
	$kind = isset($row['kind']) ? $row['kind'] : '';
	$from = (isset($row['from']) && $row['from'] !== '') ? $row['from'] : 'somewhere on the platform';
	if ($kind === 'mismatch') {
		return 'Pressed a link to ' . $row['want'] . ' and landed on ' . $row['got'] . '.';
	}
	if ($kind === 'wentback') {
		/*
		 * THE BROWSER WENT BACK. This is the row that explains a
		 * destination that is different every time: history is the only
		 * thing on a device that knows where somebody was before, and
		 * nothing on the platform does. A back button, a trackpad swipe,
		 * a mouse side button and a tilt wheel all land here.
		 */
		return 'The browser went BACK from ' . $from . ' to ' . $row['got']
		     . '. Nothing was pressed on the page it left. A back button, a trackpad swipe, '
		     . 'a mouse side button or a tilt wheel all do this.';
	}
	return 'Arrived at ' . $row['got'] . ' from ' . $from
	     . ' without any link being pressed. A form, a redirect, or something navigating on its own.';
}
