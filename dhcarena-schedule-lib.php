<?php
/*
 * dhcarena-schedule-lib.php -- when a player is actually around, and
 * whether two of them are ever around at the same time.
 *
 * WHY THIS EXISTS. A live Arena invite lives ten minutes
 * (DHCAL_INVITE_S), so today a challenge only works when both players
 * happen to already be present -- which is the situation where you did
 * not need an invite. A tournament of real-time matches has to pair
 * people whose hours genuinely overlap, or half its brackets contain
 * matches that cannot physically happen.
 *
 * NO TIMEZONE IS EVER ASKED FOR OR STORED. Every timestamp on the
 * platform is written in America/Chicago (db.php), so one consistent
 * clock is all that is needed: a player in Tokyo simply shows up busy
 * at the CT hours that are their evening. The histogram captures their
 * timezone, their working hours and their habits in one object, which
 * is strictly more useful than a timezone field -- a night-shift worker
 * in your own city is a different opponent from a nine-to-five.
 *
 * Everything here is PURE so it can be tested without a database;
 * dhcarena-schedule-harness.php drives it.
 */

/** A player's day as 24 shares that sum to 1. All-zero input stays flat. */
function dhcas_normalise($counts) {
	$out = array_fill(0, 24, 0.0);
	$sum = 0;
	for ($h = 0; $h < 24; $h++) {
		$v = isset($counts[$h]) ? max(0, (float)$counts[$h]) : 0.0;
		$out[$h] = $v;
		$sum += $v;
	}
	if ($sum <= 0) return array_fill(0, 24, 0.0);
	for ($h = 0; $h < 24; $h++) $out[$h] = $out[$h] / $sum;
	return $out;
}

/**
 * How much of the day two players share: histogram intersection, 0 to 1.
 *
 * 0 is "never both around" and 1 is "identical rhythm". The sum of the
 * SMALLER share each hour, which is the standard way to compare two
 * distributions and, unlike a peak comparison, cannot be fooled by one
 * player having a single enormous spike.
 */
function dhcas_overlap($a, $b) {
	$a = dhcas_normalise($a); $b = dhcas_normalise($b);
	$s = 0.0;
	for ($h = 0; $h < 24; $h++) $s += min($a[$h], $b[$h]);
	return $s;
}

/**
 * The hour to suggest, and how strong it is.
 *
 * Returns ['hour' => 0-23, 'strength' => 0..1]. The strength is the
 * shared share AT that hour, not the whole-day overlap: two players can
 * share plenty of the day diffusely and still have no hour that is
 * reliably both of them.
 */
function dhcas_peak($a, $b) {
	$a = dhcas_normalise($a); $b = dhcas_normalise($b);
	$best = 0; $bestv = -1.0;
	for ($h = 0; $h < 24; $h++) {
		$v = min($a[$h], $b[$h]);
		if ($v > $bestv) { $bestv = $v; $best = $h; }
	}
	return array('hour' => $best, 'strength' => max(0.0, $bestv));
}

/*
 * NAME A TIME ONLY WHEN THE PEAK EARNS IT.
 *
 * If the best shared hour is weak, "9pm Thursday" is false precision --
 * it will miss, and a few misses train people to ignore the pings,
 * which costs more than never having named a time at all. Below the
 * threshold the honest output is a window, and the both-online ping
 * does the work instead.
 */
if (!defined('DHCAS_NAME_MIN')) define('DHCAS_NAME_MIN', 0.06);

/** Can a specific hour be suggested for these two, or only a window? */
function dhcas_can_name($a, $b) {
	$p = dhcas_peak($a, $b);
	return $p['strength'] >= DHCAS_NAME_MIN;
}

/** The contiguous band around the peak worth showing as a window. */
function dhcas_window($a, $b) {
	$a = dhcas_normalise($a); $b = dhcas_normalise($b);
	$p = dhcas_peak($a, $b);
	if ($p['strength'] <= 0) return null;
	$floor = $p['strength'] * 0.5;
	$lo = $p['hour']; $hi = $p['hour'];
	/* Walk outwards while the shared share holds up, wrapping midnight:
	   a player active 22:00-02:00 has one evening, not two. */
	for ($i = 1; $i < 24; $i++) {
		$h = ($p['hour'] - $i + 24) % 24;
		if (min($a[$h], $b[$h]) < $floor) break;
		$lo = $h;
	}
	for ($i = 1; $i < 24; $i++) {
		$h = ($p['hour'] + $i) % 24;
		if (min($a[$h], $b[$h]) < $floor) break;
		$hi = $h;
	}
	return array('from' => $lo, 'to' => $hi, 'hour' => $p['hour'],
	             'strength' => $p['strength']);
}

/** "9pm", "midnight" -- a bare hour, the way a person says it. */
function dhcas_hour_label($h) {
	$h = ((int)$h % 24 + 24) % 24;
	if ($h === 0)  return 'midnight';
	if ($h === 12) return 'noon';
	return ($h % 12 === 0 ? 12 : $h % 12) . ($h < 12 ? 'am' : 'pm');
}

/*
 * ── SHOWING A TIME TO SOMEBODY WHO IS NOT IN CHICAGO ──────────────────
 *
 * The note at the top of this file is about how an hour is DERIVED, and
 * it still holds: one clock, no timezone field, the histogram carries a
 * player's real rhythm. But deriving and displaying are different jobs,
 * and the display had inherited the assumption.
 *
 * Every time on the tournament page was printed bare -- "usually around
 * 1am", "Deadline 2026-12-04 20:21:06" -- with nothing saying which
 * clock. A player in Tokyo reads 1am and sets an alarm sixteen hours
 * wrong. The suggested hour mostly survives that, because it comes from
 * when they are ACTUALLY active and they will likely be around anyway.
 * The deadline does not: it is precise, it is the only thing that
 * forfeits a match, and being wrong about it loses the match.
 *
 * So: label the server clock, and let the browser restate it in the
 * reader's own. Server-rendered text is the fallback and is correct on
 * its own, so this degrades to a labelled CT time with no JavaScript.
 *
 * Still pure -- no database, and the clock is injectable -- so these
 * belong in this file rather than the page.
 */

/** The platform clock, named once. */
function dhcas_tz() { return new DateTimeZone('America/Chicago'); }

/**
 * The next time it will be $hour o'clock in Chicago, as a Unix time.
 *
 * A suggested hour is a recurring slot, not a date, so there is nothing
 * to convert until it is anchored to the next occurrence. $now is
 * injectable for the harness.
 */
function dhcas_next_hour_ts($hour, $now = null) {
	$hour = ((int)$hour % 24 + 24) % 24;
	$now  = ($now === null) ? time() : (int)$now;
	$d = new DateTime('@' . $now);
	$d->setTimezone(dhcas_tz());
	$d->setTime($hour, 0, 0);
	if ($d->getTimestamp() <= $now) $d->modify('+1 day');
	return $d->getTimestamp();
}

/**
 * A timestamp as <time>, carrying UTC for the browser to localise.
 *
 * $text is what a reader without JavaScript sees, so it must already
 * read correctly on its own -- callers pass CT-labelled text.
 */
function dhcas_time_html($ts, $text) {
	return '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', (int)$ts) . '"'
	     . ' data-dhcas-local>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</time>';
}

/** A Chicago-clock timestamp string ("2026-12-04 20:21:06") as Unix time. */
function dhcas_ct_to_ts($s) {
	$d = DateTime::createFromFormat('Y-m-d H:i:s', trim((string)$s), dhcas_tz());
	return $d ? $d->getTimestamp() : null;
}

/**
 * The script that restates every <time data-dhcas-local> in the
 * reader's own clock. Emitted once per request; two pages draw these.
 */
function dhcas_local_script() {
	if (defined('DHCAS_LOCAL_JS_DONE')) return '';
	define('DHCAS_LOCAL_JS_DONE', 1);
	return <<<'HTML'
<script>
/* Restate server times in the reader's clock. The server text is already
   correct and labelled CT, so this only ever improves it -- if anything
   here throws, the page keeps the fallback. */
(function () {
  var els = document.querySelectorAll('time[data-dhcas-local]');
  if (!els.length) return;
  var rtf = null;
  try { rtf = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' }); } catch (e) {}
  els.forEach(function (el) {
    try {
      var d = new Date(el.getAttribute('datetime'));
      if (isNaN(d)) return;
      var tz = '';
      try { tz = new Intl.DateTimeFormat(undefined, { timeZoneName: 'short' })
                   .formatToParts(d).filter(function (p) { return p.type === 'timeZoneName'; })[0].value; } catch (e) {}
      var exact = d.toLocaleString(undefined, {
        weekday: 'short', month: 'short', day: 'numeric',
        hour: 'numeric', minute: '2-digit'
      });
      var rel = '';
      if (rtf) {
        var mins = Math.round((d - Date.now()) / 60000);
        var abs  = Math.abs(mins);
        rel = abs < 60   ? rtf.format(mins, 'minute')
            : abs < 1440 ? rtf.format(Math.round(mins / 60), 'hour')
            :              rtf.format(Math.round(mins / 1440), 'day');
      }
      el.textContent = exact + (tz ? ' ' + tz : '') + (rel ? ' (' + rel + ')' : '');
      el.title = 'Server time: ' + (el.getAttribute('data-ct') || '') + ' Central';
    } catch (e) { /* keep the server-rendered fallback */ }
  });
})();
</script>
HTML;
}
