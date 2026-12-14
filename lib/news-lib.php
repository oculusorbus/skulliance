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
		/*
		 * THE LONG VERSION, in content:encoded -- the field RSS already has
		 * for exactly this, so a reader that wants the whole article finds
		 * it where it expects to rather than in an element of our own.
		 *
		 * It holds MARKDOWN, rendered by Parsedown the way the Skull Paper
		 * is. The spec says this field is HTML, and prose written as
		 * paragraphs is the same text either way, which is why the rule in
		 * CLAUDE.md keeps articles to paragraphs, bold and links: those
		 * read correctly in a feed reader AND render properly here. A table
		 * or a heading would be the one place the two disagree.
		 */
		$article = '';
		$cns = $it->children('http://purl.org/rss/1.0/modules/content/');
		if ($cns && isset($cns->encoded)) $article = trim((string)$cns->encoded);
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
			'article'  => $article,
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

/**
 * One item by its guid, or null.
 *
 * BY GUID, because it is the only thing in the feed that is required to be
 * unique and is already written for every item. A title can repeat and an
 * index would renumber every article's address the next time something is
 * inserted above it.
 */
function news_find($guid, $path = null) {
	$guid = (string)$guid;
	/* Also a fast path: no item carries an empty guid, so the loop below
	   already answers null for one. It states the precondition. */
	if ($guid === '') return null;
	foreach (news_items(0, $path) as $i) if ($i['guid'] === $guid) return $i;
	return null;
}

/**
 * The items either side of this one, as array('newer' => …, 'older' => …).
 *
 * The feed is newest-first, so the NEWER item is the one BEFORE this in the
 * list and the older one is after. That inversion is the only thing in here
 * worth getting wrong, which is why the names are newer/older rather than
 * prev/next: "previous" means the opposite thing depending on whether you
 * are thinking about the file or about time.
 *
 * ACROSS EVERY ITEM, not only the ones with a long article. This is a
 * record, and stepping through it should not silently skip the entries that
 * were a sentence long -- an item with no article still has a page, which
 * shows its summary.
 */
function news_neighbours($guid, $path = null) {
	$out = array('newer' => null, 'older' => null);
	$items = news_items(0, $path);
	foreach ($items as $n => $i) {
		if ($i['guid'] !== (string)$guid) continue;
		/* The bounds are stated rather than relied on: `$items[$n - 1] ?? null`
		   would be equally correct, which mutation confirmed, and says less
		   about which end of the list each direction lives at. */
		if ($n > 0)                    $out['newer'] = $items[$n - 1];
		if ($n + 1 < count($items))    $out['older'] = $items[$n + 1];
		break;
	}
	return $out;
}

/** Does this item have more to read than the summary? */
function news_has_article($item) {
	return !empty($item['article']);
}

/**
 * The article as HTML.
 *
 * SAFE MODE, the same call skullpaper.php makes and for the same reason:
 * the content is trusted, and escaping raw HTML anyway costs nothing and
 * means a careless paste can never become markup on a public page.
 */
function news_article_html($item) {
	/* A FAST PATH, not a guard: Parsedown answers '' for '' anyway, which
	   mutation confirmed. It skips loading the parser for the common case. */
	if (empty($item['article'])) return '';
	require_once dirname(__DIR__) . '/lib/Parsedown.php';
	$pd = new Parsedown();
	$pd->setSafeMode(true);
	return $pd->text($item['article']);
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
