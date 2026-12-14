<?php
/**
 * lib/news-lib.php -- the platform news feed, read once and shaped once.
 *
 * ONE READER FOR TWO PAGES. news.php lists everything and the Launchpad
 * features the newest; if each parsed the file its own way they would
 * eventually disagree about which item is newest, which is the kind of bug
 * nobody reports because each page looks right on its own.
 *
 * THE FEED IS RSS 2.0 AND IS SERVED AS ITSELF. news.xml sits in the web root
 * and anybody can subscribe to it, so the format is not an internal detail
 * to be changed casually.
 *
 * NEWS NEVER BREAKS A PAGE. The Launchpad is the first thing that loads
 * after login and must never be the thing that fails, so a missing,
 * unreadable or malformed feed returns an empty list here and both callers
 * simply show nothing. libxml errors are captured rather than printed: a
 * warning echoed from inside a page is output before the headers that page
 * had not sent yet.
 */

if (!defined('NEWS_FEED_PATH')) define('NEWS_FEED_PATH', dirname(__DIR__) . '/news.xml');
/* The feed as the public sees it, for the "subscribe" line. */
if (!defined('NEWS_FEED_URL'))  define('NEWS_FEED_URL',  '/staking/news.xml');

/**
 * Every item, newest first, as plain arrays.
 *
 * Returns array of ['title','body','date','ts','category','link','guid'].
 * $limit of 0 means all of them.
 */
function news_items($limit = 0, $path = null) {
	static $cache = array();
	$file = $path !== null ? $path : NEWS_FEED_PATH;
	if (isset($cache[$file])) {
		return $limit > 0 ? array_slice($cache[$file], 0, (int)$limit) : $cache[$file];
	}
	$out = array();
	/* A FAST PATH, NOT A GUARD: mutation proved the behaviour is identical
	   without it, because simplexml returns false for a file that is not
	   there and the check below answers empty anyway. It stays because it
	   says what this function tolerates, and because it skips a parse. */
	if (!is_file($file) || !is_readable($file)) return $cache[$file] = $out;

	/* Captured, not printed. simplexml warns on malformed input and a
	   warning inside a page is output in the middle of someone's markup. */
	$prev = libxml_use_internal_errors(true);
	$xml  = simplexml_load_file($file);
	libxml_clear_errors();
	libxml_use_internal_errors($prev);
	if (!$xml || !isset($xml->channel->item)) return $cache[$file] = $out;

	foreach ($xml->channel->item as $it) {
		$title = trim((string)$it->title);
		$body  = trim((string)$it->description);
		if ($title === '' && $body === '') continue;   /* an empty item is not news */
		$date = trim((string)$it->pubDate);
		$ts   = $date !== '' ? strtotime($date) : false;
		$out[] = array(
			'title'    => $title,
			'body'     => $body,
			'date'     => $date,
			/* false, not 0: 0 is 1970 and would sort as the oldest item
			   rather than as "no date given". */
			'ts'       => ($ts === false) ? null : $ts,
			'category' => trim((string)$it->category),
			'link'     => trim((string)$it->link),
			'guid'     => trim((string)$it->guid),
		);
	}
	/*
	 * THE FILE'S ORDER IS THE ORDER, deliberately. Sorting by pubDate here
	 * would mean a typo in one date silently reshuffles the page, and the
	 * file is written newest-first by hand. The harness checks the dates
	 * actually descend, which catches the typo where it can be fixed.
	 */
	$cache[$file] = $out;
	return $limit > 0 ? array_slice($out, 0, (int)$limit) : $out;
}

/** The newest item, or null. What the Launchpad features. */
function news_latest($path = null) {
	$items = news_items(1, $path);
	return $items ? $items[0] : null;
}

/**
 * "13 December 2026", or '' when the item carries no usable date.
 *
 * gmdate, NOT date, and this is not pedantry. Every pubDate in the feed
 * carries an explicit +0000, so the date it NAMES is the UTC one -- and the
 * live server runs in a negative-offset timezone, where midnight UTC is the
 * previous evening. The first item, written for the 13th, rendered as
 * "12 December" on the live page while reading correctly on a UTC laptop:
 * a wrong date that no local check could see.
 */
function news_when($item) {
	return empty($item['ts']) ? '' : gmdate('j F Y', $item['ts']);
}

/** The same instant as YYYY-MM-DD, for a <time datetime>. UTC, as above. */
function news_iso($item) {
	return empty($item['ts']) ? '' : gmdate('Y-m-d', $item['ts']);
}
