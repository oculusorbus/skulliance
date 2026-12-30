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

echo "\n-- the long version --\n";
/*
 * content:encoded is the field RSS already has for a full article, so a
 * reader that wants the whole thing finds it where it expects. It holds
 * MARKDOWN, rendered by Parsedown the way skullpaper.php renders its
 * pages, which is why articles stay to paragraphs, bold and links: those
 * are the same text in a feed reader as on the page.
 */
$withArticle = 0;
foreach ($items as $i) if (news_has_article($i)) $withArticle++;
ok($withArticle >= 1, 'no item has a long version, so Read more can never appear');
ok(strpos($raw, 'xmlns:content="http://purl.org/rss/1.0/modules/content/"') !== false,
   'the content namespace is not declared on <rss>, so every content:encoded element is '
 . 'ignored and every article silently vanishes');

foreach ($items as $i) {
	if (!news_has_article($i)) continue;
	$who = '"' . $i['title'] . '"';
	ok(strlen($i['article']) > strlen($i['body']),
	   "$who has a long version that is no longer than its summary, which is not a long "
	 . 'version');
	$h = news_article_html($i);
	ok(strpos($h, '<p>') !== false, "$who renders to no paragraphs at all");
	/* SAFE MODE IS ON. Trusted content, but a careless paste must never
	   become markup on a public page -- the same call skullpaper.php makes. */
	ok(strpos($h, '<script') === false, "$who rendered a script tag");
}
/* Markdown that tries to be markup comes back escaped, driven rather than
   assumed: this is the whole reason safe mode is on. */
$evil = news_article_html(array('article' => "hello <script>alert(1)</script> there\n\n<iframe src=x>"));
ok(strpos($evil, '<script') === false && strpos($evil, '<iframe') === false,
   'raw HTML in an article reaches the page as markup: ' . substr($evil, 0, 90));

ok(news_article_html(array('article' => '')) === '',
   'an item with no article still renders something');
ok(news_find('2026-12-13-news-page') !== null, 'news_find() cannot find a guid that exists');
ok(news_find('no-such-guid') === null, 'news_find() invents an item for an unknown guid');
ok(news_find('') === null, 'news_find() answers an empty guid');

echo "\n-- the list is paged, and the parse is not --\n";
/*
 * MEASURED BEFORE BUILT. 27 items parse in 0.9ms and a year of daily
 * entries in 7.7ms, so the XML was never the slow part; 553 bytes of
 * markup per panel is, which is 200KB of HTML at a year. The render is
 * paged and the parse is whole, because the month headings, the
 * neighbour links and the article lookup all need the full list.
 */
$pg1 = news_page(1);
ok($pg1['pages'] >= 1 && $pg1['page'] === 1, 'news_page() cannot describe its own paging');
ok(count($pg1['items']) <= NEWS_PER_PAGE,
   'a page carries ' . count($pg1['items']) . ' panels, over the ' . NEWS_PER_PAGE . ' cap');
ok($pg1['total'] === count($items),
   'the page count is taken from a different list than the one being paged');
/* OUT OF RANGE LANDS SOMEWHERE REAL, rather than on an empty page. */
ok(news_page(9999)['page'] === $pg1['pages'], 'a page number past the end does not clamp');
ok(news_page(-5)['page'] === 1, 'a negative page number does not clamp');
ok(news_page(0)['page'] === 1, 'page zero does not clamp');
/* NO ITEM IS LOST OR REPEATED ACROSS THE PAGES. */
$seen = array();
for ($pn = 1; $pn <= $pg1['pages']; $pn++)
	foreach (news_page($pn)['items'] as $it) $seen[] = $it['guid'];
ok(count($seen) === count($items),
   'paging through every page yields ' . count($seen) . ' items out of ' . count($items));
ok(count(array_unique($seen)) === count($seen), 'an item appears on two pages');
ok($seen === array_map(function ($i) { return $i['guid']; }, $items),
   'the paged order is not the feed order, so newest-first breaks across a page boundary');

/* THE LAUNCHPAD READS THE HEAD OF THE FILE, and must agree with the full
   parse -- a shortcut that disagrees is worse than no shortcut. */
ok(news_latest() == $items[0],
   'the head-of-file read returns a different item than the full parse, so the Launchpad '
 . 'and the News page would disagree about what is newest');
$lib_src = (string)@file_get_contents(__DIR__ . '/lib/news-lib.php');
ok(strpos($lib_src, 'NEWS_HEAD_BYTES') !== false,
   'news_latest() parses the whole archive again to show one headline');
ok(strpos($lib_src, '$items = news_items(1, $path);') !== false,
   'the head read has no full-parse fallback, so an item longer than the window or a '
 . 'reordered file would leave the Launchpad with nothing');
/* ONE SHAPER, or the two readers drift. */
/* AND THE PAGE ACTUALLY PAGES. Everything above tests the library; this
   is the only thing that notices news.php rendering the whole archive
   through it. */
$np_pg = (string)@file_get_contents(__DIR__ . '/news.php');
ok(strpos($np_pg, 'news_page(isset($_GET[\'p\'])') !== false,
   'news.php does not page the list, so every panel is rendered on one screen however '
 . 'many there are');
ok(strpos($np_pg, 'class="news-pager"') !== false,
   'there is no pager, so pages past the first are unreachable');
ok(strpos($np_pg, "news.php?p=") !== false, 'the pager does not link to another page');

ok(substr_count($lib_src, 'function news_shape(') === 1
   && substr_count($lib_src, 'news_shape(') >= 3,
   'the two readers build their item arrays separately, which is how the Launchpad and the '
 . 'News page come to disagree about the same entry');

echo "\n-- stepping through the record --\n";
/*
 * NEWER AND OLDER, not previous and next. "Previous" means the opposite
 * thing depending on whether you are thinking about the file (newest
 * first) or about time, and the reader is thinking about time. The feed's
 * order means the NEWER item is the one BEFORE this in the list, which is
 * the only thing in news_neighbours() worth getting wrong.
 */
$first = $items[0];
$last  = $items[count($items) - 1];
$nb_first = news_neighbours($first['guid']);
$nb_last  = news_neighbours($last['guid']);
ok($nb_first['newer'] === null, 'the newest item claims something newer than itself');
ok($nb_first['older'] !== null && $nb_first['older']['guid'] === $items[1]['guid'],
   'the newest item does not step to the second one');
ok($nb_last['older'] === null, 'the oldest item claims something older than itself');
ok($nb_last['newer'] !== null
   && $nb_last['newer']['guid'] === $items[count($items) - 2]['guid'],
   'the oldest item does not step back to the one above it');
/* The direction, pinned by DATE rather than by position, because the two
   agreeing is exactly what the inversion gets wrong. */
foreach ($items as $n => $i) {
	if ($i['ts'] === null) continue;
	$nb = news_neighbours($i['guid']);
	if ($nb['newer'] && $nb['newer']['ts'] !== null)
		ok($nb['newer']['ts'] >= $i['ts'],
		   '"' . $i['title'] . '" points at an OLDER item as newer -- the feed is '
		 . 'newest-first, so newer is the one before it');
	if ($nb['older'] && $nb['older']['ts'] !== null)
		ok($nb['older']['ts'] <= $i['ts'],
		   '"' . $i['title'] . '" points at a NEWER item as older');
}
ok(news_neighbours('no-such-guid') === array('newer' => null, 'older' => null),
   'an unknown id invents neighbours');

$np_nav = (string)@file_get_contents(__DIR__ . '/news.php');
ok(strpos($np_nav, 'news_neighbours(') !== false, 'the article page has no navigation');
/* THE MARKUP, not the stylesheet. `is-empty` appears in the CSS too, so
   grepping the raw file for the bare class passed with the empty cell
   deleted from the template. */
ok(strpos($np_nav, 'class="news-nav-link is-empty"') !== false,
   'with no newer item the older link slides to the left, so the control you are reaching '
 . 'for moves at the ends of the run');

echo "\n-- the page and the strip --\n";
$np = harness_strip_comments((string)@file_get_contents(__DIR__ . '/news.php'));
ok($np !== '', 'news.php is not there');
ok(strpos($np, "include_once 'skulliance.php'") === false
   && strpos($np, "include 'skulliance.php'") === false,
   'news.php pulls in the login gate, so an update worth linking to cannot be linked to');
/* THROUGH THE LIBRARY, by whichever of its readers -- news_page() when the
   list is paged, news_items() when it is not. The needle names the library,
   not one function, or renaming the call fails a check about parsing. */
ok(strpos($np, 'news_page(') !== false || strpos($np, 'news_items(') !== false,
   'the page does not read the feed through the library');
/*
 * READ AFTER THE INCLUDE. header.php runs in the including page's scope and
 * its loop variables overwrite whatever the caller was holding -- that has
 * already cost this platform a whole fake database fault by clobbering a
 * $t. The first draft of this page held $news across the include.
 */
$ihdr = strpos($np, "include 'header.php'");
$iread = strpos($np, 'news_page(');
if ($iread === false) $iread = strpos($np, 'news_items(');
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

/* ONE PANEL PER ITEM, and only the ones that go somewhere are links. A
   panel that lifts under the cursor and then does nothing is a worse lie
   than a flat one. */
ok(substr_count($np, 'class="news-panel') >= 2, 'the items are not rendered as panels');
/* The LINKED panels have to be distinguishable, or the hover state lands
   on panels that go nowhere. */
ok(strpos($np, 'class="news-panel is-link"') !== false,
   'a panel with an article is not marked as a link, so nothing can style the one state '
 . 'that is clickable differently from the one that is not');
ok(strpos($np, "news.php?a=' . urlencode(\$i['guid'])") !== false,
   'the panel does not link to the article by guid -- a title can repeat and an index '
 . 'renumbers every link the next time something is inserted above it');
ok(strpos($np, '$sk_more = news_has_article($i)') !== false,
   'every panel is a link, including the ones with nothing more to read');
ok(strpos($np, "isset(\$_GET['a']) ? news_find(") !== false,
   'the page cannot show a single article');
/* A stale shared link lands on the news, not on an apology. */
ok(strpos($np, 'if ($sk_one):') !== false && strpos($np, 'elseif (!$sk_news_items):') !== false,
   'an unknown article id does not fall through to the list');
/* The summary is the lede for the LIST. Printing it above an article that
   opens by saying the same thing made the page stutter. */
/* STRUCTURE, NOT A COMMENT. The first version of this looked for the
   explanation in the source, and $np is comment-stripped -- so it asserted
   against text that had already been removed. The property is that the
   lede is in the ELSE: the article renders, or the summary does, never
   both. */
$one_branch = substr($np, strpos($np, 'news_has_article($sk_one)'), 700);
$i_art  = strpos($one_branch, 'news-article');
$i_lede = strpos($one_branch, 'news-lede');
ok($i_art !== false && $i_lede !== false && $i_art < $i_lede,
   'the article view prints the summary above the article again, so paragraph one restates '
 . 'the line directly above it');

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

echo "\n-- a date in the future means scheduled, not published --\n";
/*
 * REPORTED: "You're ruining Christmas with the news article spoiling the
 * surprise." The chest item was written ahead and dated the 25th, which
 * is the obvious way to queue an announcement -- and nothing read the
 * date, so it went public the moment it was committed and listed
 * everything in the chest a day early.
 *
 * DRIVEN ON BOTH SIDES OF THE LINE, in a scratch feed of its own, since
 * the only thing worth proving is what changes as the clock crosses it
 * and that cannot be tested against a clock that only moves forwards.
 */
$nh_dir = sys_get_temp_dir() . '/news-sched-' . getmypid();
@mkdir($nh_dir, 0777, true);
$nh_feed = $nh_dir . '/news.xml';
$nh_when = strtotime('2026-12-25 06:00:00 +0000');
file_put_contents($nh_feed,
  '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
. '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>'
. '<title>t</title><link>l</link><description>d</description>'
. '<item><title>Scheduled</title><link>l</link>'
. '<guid isPermaLink="false">sched</guid>'
. '<pubDate>' . gmdate('D, d M Y H:i:s', $nh_when) . ' +0000</pubDate>'
. '<description>Held until its own date.</description></item>'
. '<item><title>Published</title><link>l</link>'
. '<guid isPermaLink="false">pub</guid>'
. '<pubDate>' . gmdate('D, d M Y H:i:s', $nh_when - 86400) . ' +0000</pubDate>'
. '<description>Already out.</description></item>'
. '<item><title>No date at all</title><link>l</link>'
. '<guid isPermaLink="false">nodate</guid>'
. '<description>Carries no pubDate.</description></item>'
. '</channel></rss>');

/* news_now() is the seam. A separate process per side, because
   news_items() caches and NEWS_NOW is a constant. */
function nh_run($at, $feed) {
	$php = escapeshellarg(PHP_BINARY);
	$lib = escapeshellarg(__DIR__ . '/lib/news-lib.php');
	$f   = escapeshellarg($feed);
	$code = 'define("NEWS_NOW", ' . (int)$at . '); define("NEWS_FEED_PATH", ' . $f . ');'
	      . 'require ' . $lib . ';'
	      . '$t = array(); foreach (news_items(0, ' . $f . ') as $i) $t[] = $i["title"];'
	      . '$l = news_latest(' . $f . ');'
	      . 'echo json_encode(array("items" => $t, "latest" => $l ? $l["title"] : null));';
	return json_decode(shell_exec($php . ' -r ' . escapeshellarg($code)), true);
}

$before = nh_run($nh_when - 60, $nh_feed);
$after  = nh_run($nh_when, $nh_feed);

ok(is_array($before) && is_array($after), 'the scheduling probe did not run');
if (is_array($before) && is_array($after)) {
	ok(!in_array('Scheduled', $before['items'], true),
	   'an item dated in the future is listed before its date -- which is the Christmas '
	 . 'chest being announced early, exactly as reported');
	ok(in_array('Published', $before['items'], true),
	   'a past item vanished along with the future one, so the gate is eating the feed');
	/* A BAD DATE MUST NOT VANISH. news_shape() leaves ts null when it
	   cannot parse one; holding those would turn a typo into a silently
	   missing article, which is the hardest failure to notice. */
	ok(in_array('No date at all', $before['items'], true),
	   'an item with no readable date is held back, so a typo in a pubDate makes an '
	 . 'article disappear silently instead of showing up with a wrong date');
	ok(in_array('Scheduled', $after['items'], true),
	   'the item never appears even once its date has arrived, so it is not scheduled, '
	 . 'it is deleted');
	/* AND THE LAUNCHPAD OBEYS IT TOO. news_latest() reads the FIRST item
	   in the file, which is exactly where a scheduled item sits. */
	ok($before['latest'] === 'Published',
	   'the Launchpad features the item the News page is holding back -- the spoiler in a '
	 . 'bigger hat, since the Launchpad is the first thing seen after login');
	ok($after['latest'] === 'Scheduled',
	   'once its date arrives the Launchpad still does not feature it');
}
@unlink($nh_feed); @rmdir($nh_dir);

/*
 * THE CHRISTMAS ITEM IS DELIBERATELY NOT IN THE FEED.
 *
 * It was pulled after it went live: "I don't want to spoil the
 * surprise." The article enumerated the chest's exact contents AND
 * announced the whole year of chests behind it, so reading it did the
 * reveal's job for it -- for this chest and for the seven after it.
 *
 * The scheduling it was written to prove is checked above against a
 * feed of its own, so that machinery is still covered with no real
 * article standing in for it. This check is here so nobody puts the
 * announcement back without it being a decision.
 */
$nh_raw = (string) @file_get_contents(__DIR__ . '/news.xml');
ok(strpos($nh_raw, '2026-12-25-christmas-chest') === false,
   'the Christmas chest announcement is back in the feed. It lists what is in the chest '
 . 'and that there is one for every holiday after it, which is the reveal done in advance');
ok(stripos($nh_raw, 'four of the best consumables') === false,
   'the feed names the chest contents somewhere, which is the spoiler whatever item it '
 . 'is attached to');

echo "\n-- the signed-in navbar gets a face --\n";
/*
 * REPORTED: "the news page doesn't display the user avatar in the menu
 * for some reason."
 *
 * It read $_SESSION['userData']['avatar_url'], and there is no such key.
 * The session carries `avatar`, a Discord avatar HASH, next to
 * `discord_id`; the URL is built from the two by avatar_url(). So the
 * variable was null on every load, header.php's isset() was false, and
 * the navbar showed a name with no picture. Nothing errored, which is
 * why it sat there.
 *
 * PINNED AGAINST skullpaper.php, which is where news.php copied the
 * whole logged-in-navbar pattern from -- the comment came across and
 * the two lines that do the work did not. Checking they still agree is
 * worth more than checking either one alone.
 */
require_once __DIR__ . '/harness-strip.php';
/* COMMENTS STRIPPED FIRST. The fix in news.php explains itself by
   QUOTING the key it stopped using, so an unstripped check matches the
   explanation and fails on the corrected file -- which is exactly what
   it did the first time it ran. */
$nv_news = harness_strip_comments((string) @file_get_contents(__DIR__ . '/news.php'));
$nv_sp   = harness_strip_comments((string) @file_get_contents(__DIR__ . '/skullpaper.php'));
ok($nv_news !== '' && $nv_sp !== '', 'news.php or skullpaper.php could not be read');
ok(strpos($nv_news, "\$_SESSION['userData']['avatar_url']") === false,
   'news.php reads an avatar_url key off the session again. There is no such key -- the '
 . 'session has `avatar`, which is a hash -- so the navbar renders a name with no face');
foreach (array('news.php' => $nv_news, 'skullpaper.php' => $nv_sp) as $nv_f => $nv_src) {
	ok(preg_match('~\$_SESSION\[.userData.\]\[.avatar.\]~', $nv_src) === 1,
	   $nv_f . ' no longer reads the avatar hash out of the session');
	ok(strpos($nv_src, 'avatar_url($') !== false,
	   $nv_f . ' no longer builds the avatar URL from the hash and the discord id');
}
/* AND IT IS CONDITIONAL ON ACTUALLY HAVING ONE: a member with no avatar
   must fall through to header.php's placeholder rather than being handed
   a URL built from an empty hash. */
ok(preg_match('~if \(\$name !== null && \$sk_did && \$sk_avatar\)~', $nv_news) === 1,
   'news.php builds an avatar URL without checking there is a hash to build it from, so a '
 . 'member with no avatar gets a broken image instead of the placeholder');


/*
 * AND THE SAME CHECK AGAINST THE RAW FILE, because the parsed list cannot
 * see the items most likely to be wrong.
 *
 * news.php drops anything dated in the future, and a lying weekday is
 * exactly what puts an item there: "Tue, 30 Dec 2026" resolves to 5 January
 * 2027, so that item was published, hidden from the live page, and invisible
 * to every check in this file -- which only ever iterated what the parser
 * returned. The newest item on the platform sat unseen and everything
 * reported green.
 */
$raw_xml = (string) @file_get_contents(__DIR__ . '/news.xml');
if (preg_match_all('~<pubDate>\s*([A-Za-z]{3}),\s*(\d{1,2}\s+[A-Za-z]{3}\s+\d{4})[^<]*</pubDate>~',
                   $raw_xml, $pm, PREG_SET_ORDER)) {
	foreach ($pm as $k => $m) {
		$named = strtotime($m[0] === '' ? '' : $m[1] . ', ' . $m[2] . ' 00:00:00 +0000');
		$plain = strtotime($m[2] . ' 00:00:00 +0000');
		ok($named !== false && $plain !== false && gmdate('Y-m-d', $named) === gmdate('Y-m-d', $plain),
		   'news.xml pubDate #' . ($k + 1) . " says '" . $m[1] . ', ' . $m[2]
		 . "' which resolves to " . gmdate('j F Y', (int) $named)
		 . ' -- the day name is not that date, and an item pushed into the future is '
		 . 'dropped by news.php without appearing anywhere');
	}
	ok(count($pm) > 0, 'no pubDate could be read out of news.xml at all');
}

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
