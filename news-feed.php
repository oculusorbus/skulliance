<?php
/**
 * news-feed.php -- news.xml, with the scheduled items held back.
 *
 * ---------------------------------------------------------------------
 * WHY THE FEED CANNOT JUST BE A FILE ANY MORE.
 * ---------------------------------------------------------------------
 * REPORTED: "You're ruining Christmas with the news article spoiling the
 * surprise."
 *
 * lib/news-lib.php now holds an item until its own pubDate, which fixed
 * the News page and the Launchpad. It could not fix this: news.xml sits
 * in the web root and Apache serves it as a static file, so the raw feed
 * still carried the whole Christmas article -- the chest's contents,
 * item by item -- to anybody who opened /staking/news.xml or subscribed
 * to it. A gate that only covers the HTML is not a gate.
 *
 * So .htaccess points news.xml at this, and the URL does not change.
 * Every existing subscriber keeps working and keeps the same address.
 *
 * ---------------------------------------------------------------------
 * IT EDITS BYTES, IT DOES NOT REBUILD THE DOCUMENT.
 * ---------------------------------------------------------------------
 * The obvious implementation -- parse with simplexml, emit a new feed --
 * would have to get CDATA, entities and the content: namespace right on
 * the way back out, and every one of those is a way to corrupt an
 * article that is currently correct. This finds each <item> block, reads
 * its pubDate, and drops whole blocks that are not due. Everything that
 * survives is the exact bytes that were in the file.
 *
 * IT NEVER BREAKS THE FEED. If the file cannot be read, if the regex
 * finds nothing, if anything at all is unexpected, it serves the file
 * unchanged -- which is what Apache would have done anyway. The worst
 * case is the behaviour we had before, not a 500 and not an empty feed.
 */

require_once __DIR__ . '/lib/news-lib.php';

$nf_raw = @file_get_contents(NEWS_FEED_PATH);
if ($nf_raw === false || $nf_raw === '') {
	http_response_code(404);
	header('Content-Type: text/plain; charset=UTF-8');
	echo "Not found.\n";
	exit;
}

$nf_now  = news_now();
$nf_out  = $nf_raw;
$nf_held = 0;

/*
 * Non-greedy, so each match is ONE item. `s` so an item spanning lines
 * matches, which every item in this file does.
 */
if (preg_match_all('~[ \t]*<item>.*?</item>\s*~s', $nf_raw, $nf_m)) {
	foreach ($nf_m[0] as $nf_block) {
		if (!preg_match('~<pubDate>([^<]+)</pubDate>~', $nf_block, $nf_d)) continue;
		$nf_ts = strtotime(trim($nf_d[1]));
		/*
		 * UNREADABLE DATES STAY IN, for the reason news_items() gives:
		 * a typo in a pubDate must show up as a wrong date on the page,
		 * not as an article that silently stopped existing.
		 */
		if ($nf_ts === false || $nf_ts <= $nf_now) continue;
		$nf_out = str_replace($nf_block, '', $nf_out);
		$nf_held++;
	}
}

/*
 * A SANITY CHECK ON OUR OWN WORK. If the edit left something that is not
 * a feed any more, serve the original: a subscriber seeing an article
 * early is a smaller failure than every subscriber seeing a parse error.
 */
$nf_prev = libxml_use_internal_errors(true);
$nf_ok   = simplexml_load_string($nf_out) !== false;
libxml_clear_errors();
libxml_use_internal_errors($nf_prev);
if (!$nf_ok) { $nf_out = $nf_raw; $nf_held = 0; }

header('Content-Type: application/xml; charset=UTF-8');
/* Short, because the whole point is that an item appears on its own date
   without anybody deploying anything. A long cache would hold the
   embargo past the moment it was supposed to lift. */
header('Cache-Control: public, max-age=300');
if ($nf_held > 0) header('X-News-Scheduled: ' . $nf_held);
echo $nf_out;
