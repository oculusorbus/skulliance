<?php
/**
 * news-harness.php -- the News page and the feed behind it.
 *
 * WHAT THIS IS REALLY GUARDING is a file edited by hand on most commits.
 * news.xml is not generated: somebody writes an item into it, and the two
 * ways that goes wrong are both silent.
 *
 *   A MALFORMED FEED. simplexml returns false and every caller sees an
 *   empty list, so the News page says "no news just yet" and the Launchpad
 *   strip disappears -- which looks exactly like "nothing has happened
 *   lately". The first draft of news.xml did precisely this: the house
 *   style uses a double hyphen everywhere, and XML forbids one inside a
 *   comment.
 *
 *   A pubDate THAT LIES. RFC 822 allows a day name and PHP's strtotime
 *   BELIEVES it over the date: "Sat, 13 Dec 2026" is read as the Saturday
 *   AFTER the 13th, so the very first item dated itself six days into the
 *   future and the page showed 19 December. Caught here rather than by
 *   somebody noticing a wrong date on a live page.
 *
 * AND THE LAUNCHPAD MUST SURVIVE BOTH. It is the first page after login and
 * says in its own header that it must never be the thing that breaks, so a
 * feed that cannot be read has to render nothing rather than warn, fatal or
 * show an error.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/news-lib.php';

echo "-- the feed itself --\n";
ok(is_file(__DIR__ . '/news.xml'), 'news.xml is not there, so the page has nothing to read');
$raw = (string)@file_get_contents(__DIR__ . '/news.xml');

/* PARSED, not pattern-matched: "it contains <item>" is true of a file that
   will not load. */
libxml_use_internal_errors(true);
$xml = simplexml_load_string($raw);
$errs = libxml_get_errors();
libxml_clear_errors();
ok($xml !== false, 'news.xml does not parse, so every reader of it sees an empty feed and '
                 . 'the page reads as "nothing has happened": '
                 . ($errs ? trim($errs[0]->message) : ''));
ok($xml !== false && isset($xml->channel->item),
   'the feed has no items at all');
/* The double-hyphen trap, named so the next person does not rediscover it. */
ok(!preg_match('~<!--(?:(?!-->).)*--(?:(?!>).)~s', $raw),
   'a comment in news.xml contains a double hyphen, which XML forbids -- the whole file '
 . 'stops parsing and the page goes silent');

echo "\n-- every item says what it is --\n";
$items = news_items();
ok(count($items) >= 1, 'news_items() read ' . count($items) . ' items out of the feed');
foreach ($items as $n => $i) {
	$who = 'item ' . ($n + 1) . ' (' . ($i['title'] !== '' ? $i['title'] : 'untitled') . ')';
	ok($i['title'] !== '', "$who has no title");
	ok($i['body']  !== '', "$who has no body, so the page shows a headline and nothing else");
	ok($i['ts'] !== null, "$who has no readable pubDate, so it is listed with no date on it");
	/*
	 * THE WEEKDAY MUST MATCH THE DATE. strtotime trusts the day name and
	 * moves the date to suit it, silently.
	 */
	if ($i['ts'] !== null && preg_match('~^([A-Za-z]{3}),\s*(\d{1,2}\s+[A-Za-z]{3}\s+\d{4})~', $i['date'], $m)) {
		/*
		 * COMPARE THE CALENDAR DATE, NOT THE DAY NAME. Comparing
		 * date('D', $ts) to the written day name passes for exactly the
		 * input it exists to catch: strtotime MOVED the timestamp to a
		 * day that matches the name, so the two always agree. The number
		 * in the string is the thing that was lied about.
		 */
		$said = strtotime($m[2] . ' 00:00:00 +0000');
		ok($said !== false && date('Y-m-d', $i['ts']) === gmdate('Y-m-d', $said),
		   "$who says '" . $i['date'] . "' but resolves to " . date('j F Y', $i['ts'])
		 . ' -- that day name is not that date, and strtotime believes the NAME, '
		 . 'moving the item to the next one that matches');
	}
	/* Written for the community, not for a commit log. */
	ok(!preg_match('~\b(refactor|null|regex|mutation|harness|SQL|CSS|API)\b~i', $i['title']),
	   "$who has a developer word in its TITLE; these are written for somebody who does "
	 . 'not read code');
	ok(strlen($i['body']) >= 80,
	   "$who has a " . strlen($i['body']) . '-character body, which is a changelog line '
	 . 'rather than an explanation');
}

echo "\n-- the date survives a server that is not in UTC --\n";
/*
 * DRIVEN UNDER A REAL TIMEZONE, because the bug was invisible on a UTC
 * laptop and live on the server. Every pubDate carries +0000, so the date
 * an item NAMES is the UTC one; date() renders in the server's zone, and
 * the live box is in a negative offset where midnight UTC is the previous
 * evening. The first item, written for the 13th, showed as 12 December.
 */
$tz_was = date_default_timezone_get();
foreach (array('America/New_York', 'Pacific/Auckland') as $tz) {
	date_default_timezone_set($tz);
	foreach (news_items() as $i) {
		if ($i['ts'] === null) continue;
		if (!preg_match('~(\d{1,2}\s+[A-Za-z]{3}\s+\d{4})~', $i['date'], $m)) continue;
		$want = gmdate('j F Y', strtotime($m[1] . ' 00:00:00 +0000'));
		ok(news_when($i) === $want,
		   "under $tz the item dated '" . $m[1] . "' renders as '" . news_when($i)
		 . "' -- a feed date is UTC, so rendering it in the server's zone moves it a day");
		ok(news_iso($i) === gmdate('Y-m-d', strtotime($m[1] . ' 00:00:00 +0000')),
		   "under $tz its machine-readable date is " . news_iso($i));
	}
}
date_default_timezone_set($tz_was);

echo "\n-- newest first, because both readers take item one --\n";
$prev = null; $desc = true;
foreach ($items as $i) {
	if ($i['ts'] === null) continue;
	if ($prev !== null && $i['ts'] > $prev) $desc = false;
	$prev = $i['ts'];
}
ok($desc, 'the items are not in newest-first order, so the News page lists them wrongly '
        . 'AND the Launchpad features the wrong one');

echo "\n-- a broken feed costs nobody their page --\n";
ok(news_items(0, __DIR__ . '/does-not-exist.xml') === array(),
   'a missing feed does not read as empty');
/*
 * A FRESH PATH PER READ. news_items() caches by file, so calling it twice
 * on the same temp file answers the second from the cache -- which meant
 * the output check below ran against no work at all and passed with the
 * libxml guard deleted.
 */
$mk = function ($body) {
	static $n = 0;
	$f = sys_get_temp_dir() . '/news-probe-' . getmypid() . '-' . (++$n) . '.xml';
	file_put_contents($f, $body);
	return $f;
};
$broken = $mk("<rss><channel><item><title>oops");
ok(news_items(0, $broken) === array(), 'a malformed feed does not read as empty');
@unlink($broken);

$broken2 = $mk("<rss><channel><item><title>oops");
ob_start(); news_items(0, $broken2); $noise = ob_get_clean();
ok($noise === '',
   'reading a malformed feed PRINTS something (' . trim(preg_replace('~\s+~', ' ', $noise))
 . ') -- libxml warnings land in the middle of a page that has not sent its headers yet');
@unlink($broken2);

/*
 * AN ITEM WITH NO USABLE DATE. The live feed is asserted to have good dates
 * on every item, so it cannot exercise this -- and 0 would be 1970, which
 * sorts as the OLDEST item rather than reading as "no date".
 */
$nodate = $mk('<?xml version="1.0"?><rss version="2.0"><channel><title>t</title>'
            . '<item><title>Undated</title><description>' . str_repeat('x', 90)
            . '</description><pubDate>not a date at all</pubDate></item></channel></rss>');
$ni = news_items(0, $nodate);
ok(count($ni) === 1, 'the undated fixture did not read back as one item');
ok($ni && $ni[0]['ts'] === null,
   'an unreadable pubDate becomes ' . var_export($ni[0]['ts'] ?? null, true)
 . ' rather than null -- 0 is 1970, which dates the item to the Nixon era and sorts it '
 . 'as the oldest thing on the page');
ok($ni && news_when($ni[0]) === '',
   'an undated item is rendered with a date anyway: ' . news_when($ni[0]));
@unlink($nodate);
ok(news_latest(__DIR__ . '/does-not-exist.xml') === null,
   'news_latest() returns something other than null for a feed that is not there');

echo "\n-- the page and the strip --\n";
$np = harness_strip_comments((string)@file_get_contents(__DIR__ . '/news.php'));
ok($np !== '', 'news.php is not there');
ok(strpos($np, "include_once 'skulliance.php'") === false
   && strpos($np, "include 'skulliance.php'") === false,
   'news.php pulls in the login gate, so an update worth linking to cannot be linked to');
ok(strpos($np, 'news_items(') !== false, 'the page does not read the feed through the library');
/*
 * READ AFTER THE INCLUDE. header.php runs in the including page's scope and
 * its loop variables overwrite whatever the caller was holding -- that has
 * already cost this platform a whole fake database fault by clobbering a
 * $t. The first draft of this page held $news across the include.
 */
$ihdr = strpos($np, "include 'header.php'");
$iread = strpos($np, 'news_items(');
ok($ihdr !== false && $iread !== false && $iread > $ihdr,
   'news.php reads the feed BEFORE including header.php, which runs in this page\'s scope '
 . 'and can overwrite the variable holding it');
/* PER FIELD. Counting htmlspecialchars() calls passed with the BODY
   unescaped, because the title and the date still had theirs. */
foreach (array('title', 'body', 'category') as $fld) {
	ok(strpos($np, "htmlspecialchars(\$i['" . $fld . "'])") !== false,
	   "news.php renders an item's $fld unescaped, and news.xml is a file somebody "
	 . 'hand-edits');
}

$lp = harness_strip_comments((string)@file_get_contents(__DIR__ . '/launchpad.php'));
ok(strpos($lp, 'news_latest()') !== false, 'the Launchpad does not feature the latest item');
ok(strpos($lp, "if (\$lp_news)") !== false,
   'the Launchpad renders the strip unconditionally, so a feed that will not read leaves '
 . 'an empty box on the first page after login');
ok(strpos($lp, 'href="news.php"') !== false, 'the strip does not link anywhere');
ok(strpos($lp, 'All news') !== false, 'there is no way through to the full list');

$hd = harness_strip_comments((string)@file_get_contents(__DIR__ . '/header.php'));
$ilp = strpos($hd, 'href="launchpad.php"');
$inw = strpos($hd, 'href="news.php"');
ok($inw !== false, 'News is not in the member navbar');
ok($ilp !== false && $inw !== false && $inw > $ilp && ($inw - $ilp) < 400,
   'News is not directly after Launchpad in the navbar');
$sh = (string)@file_get_contents(__DIR__ . '/site-header.php');
ok(strpos($sh, '/staking/news.php') !== false,
   'the public header does not link News, so a public page cannot reach a public page');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
