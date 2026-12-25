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
/*
 * HOW MANY PANELS A PAGE CARRIES.
 *
 * Twenty, which is roughly a month of entries at the rate this moves, so
 * the month headings stay meaningful inside a page instead of one page
 * ending mid-November.
 */
if (!defined('NEWS_PER_PAGE')) define('NEWS_PER_PAGE', 20);
/*
 * How much of the file news_latest() reads to find the first item. Twenty
 * kilobytes is comfortably more than the longest entry written so far
 * (the longest article is about 2.5KB) plus the channel header, and the
 * full parse is the fallback when it is not enough -- so this number can
 * only cost a little speed, never correctness.
 */
if (!defined('NEWS_HEAD_BYTES')) define('NEWS_HEAD_BYTES', 20480);

/**
 * Every item, newest first, as plain arrays.
 *
 * Returns array of ['title','body','date','ts','category','link','guid'].
 * $limit of 0 means all of them.
 */
/**
 * The instant "now" is measured against, and a seam for the harness.
 *
 * A function rather than time() inline, because the one thing worth
 * proving about scheduling is what happens on either side of the line,
 * and that cannot be tested against a clock that only moves forwards.
 * NEWS_NOW is honoured when set, so a test can stand anywhere it likes.
 */
function news_now() {
	return defined('NEWS_NOW') ? (int) NEWS_NOW : time();
}

function news_items($limit = 0, $path = null) {
	static $cache = array();
	$file = $path !== null ? $path : NEWS_FEED_PATH;
	/* Keyed by the clock as well as the file: the gate below depends on
	   "now", so a cache keyed on the path alone would answer a later
	   question with an earlier answer. Costs nothing in a web request,
	   where news_now() is constant. */
	$file = $file . '@' . news_now();
	if (isset($cache[$file])) {
		return $limit > 0 ? array_slice($cache[$file], 0, (int)$limit) : $cache[$file];
	}
	$out = array();
	/* A FAST PATH, NOT A GUARD: mutation proved the behaviour is identical
	   without it, because simplexml returns false for a file that is not
	   there and the check below answers empty anyway. It stays because it
	   says what this function tolerates, and because it skips a parse. */
	$real = $path !== null ? $path : NEWS_FEED_PATH;
	if (!is_file($real) || !is_readable($real)) return $cache[$file] = $out;

	/* Captured, not printed. simplexml warns on malformed input and a
	   warning inside a page is output in the middle of someone's markup. */
	$prev = libxml_use_internal_errors(true);
	$xml  = simplexml_load_file($real);
	libxml_clear_errors();
	libxml_use_internal_errors($prev);
	if (!$xml || !isset($xml->channel->item)) return $cache[$file] = $out;

	$now = news_now();
	foreach ($xml->channel->item as $it) {
		$one = news_shape($it);
		if ($one === null) continue;
		/*
		 * A DATE IN THE FUTURE MEANS SCHEDULED, NOT PUBLISHED.
		 *
		 * REPORTED: "You're ruining Christmas with the news article
		 * spoiling the surprise." The Christmas chest item was written
		 * ahead and dated the 25th, which is the obvious way to queue an
		 * announcement -- and nothing here read the date, so it went
		 * public the moment it was committed, listing everything in the
		 * chest a day early.
		 *
		 * So the date now means what it looks like it means. An item
		 * dated ahead is held, appears on its own date with no deploy,
		 * and the rest of the feed is untouched -- everything already
		 * written is in the past and reads exactly as it did.
		 *
		 * AN UNREADABLE DATE STILL PUBLISHES. news_shape() leaves ts
		 * empty when it cannot parse one, and holding those back would
		 * turn a typo in a date into a silently missing article -- the
		 * failure that is hardest to notice. A bad date is loud on the
		 * page; a vanished item is not.
		 */
		if (!empty($one['ts']) && $one['ts'] > $now) continue;
		$out[] = $one;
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
 * One <item> as a plain array, or null when there is nothing in it.
 *
 * ONE SHAPER FOR BOTH READERS. news_items() walks the whole file and
 * news_latest() parses a single item out of its head; if each built its
 * own array the Launchpad and the News page would eventually disagree
 * about the same item, which is the kind of bug nobody reports because
 * each page looks right on its own.
 */
function news_shape($it) {
	$title = trim((string)$it->title);
	$body  = trim((string)$it->description);
	if ($title === '' && $body === '') return null;   /* an empty item is not news */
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
		return array(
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

/**
 * One page of items, newest first, plus how many pages there are.
 *
 * WHY THE PAGE AND NOT THE PARSE. Measured on the real feed: 27 items
 * parse in 0.9ms and a year of daily items parses in 7.7ms, so the XML is
 * not what gets slow. The RENDERED PAGE is -- at 553 bytes of markup per
 * panel, a year of items is 200KB of HTML sent to a phone before a word of
 * it is read. Paging the render is the fix; paging the parse would be
 * solving the cheap half.
 *
 * Returns array('items' => …, 'page' => …, 'pages' => …), with the page
 * clamped into range so a hand-typed ?p=900 lands on the last page rather
 * than on nothing.
 */
function news_page($page = 1, $per = NEWS_PER_PAGE, $path = null) {
	$all   = news_items(0, $path);
	$per   = max(1, (int)$per);
	$pages = max(1, (int)ceil(count($all) / $per));
	$page  = max(1, min((int)$page, $pages));
	return array(
		'items' => array_slice($all, ($page - 1) * $per, $per),
		'page'  => $page,
		'pages' => $pages,
		'total' => count($all),
	);
}

/**
 * The newest item, or null. What the Launchpad features.
 *
 * READS THE HEAD OF THE FILE, NOT THE WHOLE OF IT. The Launchpad is the
 * page everybody lands on after signing in, and parsing a growing archive
 * to show one headline is a cost that only ever goes up. The first
 * complete <item> is enough, so only that is read and parsed.
 *
 * IT FALLS BACK TO THE FULL PARSE, which is what makes this safe rather
 * than clever: if the head of the file does not contain a whole item --
 * a long one, a reordered file, anything unexpected -- the ordinary path
 * answers instead. The shortcut can be slower than hoped; it cannot be
 * wrong.
 */
function news_latest($path = null) {
	$file = $path !== null ? $path : NEWS_FEED_PATH;
	if (is_file($file) && is_readable($file)) {
		$head = (string)@file_get_contents($file, false, null, 0, NEWS_HEAD_BYTES);
		/* The FIRST item in the window. strrpos here would find the last
		   one the window happens to contain, which the fallback below
		   quietly corrects -- mutation proved it, which is the fallback
		   doing its job rather than a reason to relax about the index. */
		$a = strpos($head, '<item>');
		$b = $a === false ? false : strpos($head, '</item>', $a);
		if ($a !== false && $b !== false) {
			/* Rebuilt as a document of its own, with the channel's
			   namespaces, or content:encoded is unreadable in the
			   fragment. */
			$frag = '<?xml version="1.0" encoding="UTF-8"?>'
			      . '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">'
			      . '<channel>' . substr($head, $a, $b + 7 - $a) . '</channel></rss>';
			$prev = libxml_use_internal_errors(true);
			$xml  = simplexml_load_string($frag);
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
			if ($xml && isset($xml->channel->item)) {
				$one = news_shape($xml->channel->item);
				/*
				 * AND THE FAST PATH OBEYS THE SAME RULE. This reads the
				 * FIRST item in the file, which -- the file being
				 * newest-first -- is exactly where a scheduled item sits.
				 * Without this the Launchpad would feature the one
				 * article the News page is deliberately holding back,
				 * which is the spoiler wearing a bigger hat.
				 *
				 * Falling through rather than returning null hands the
				 * job to news_items(), which is gated and walks the whole
				 * file, so the Launchpad features the newest PUBLISHED
				 * item instead of nothing.
				 */
				if ($one !== null && (empty($one['ts']) || $one['ts'] <= news_now())) return $one;
			}
		}
	}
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
