<?php
/**
 * news.php -- what changed on the platform, in plain words.
 *
 * PUBLIC, like skullpaper.php and for the same reason: an update worth
 * writing down is worth being able to link to. A signed-in member gets the
 * normal navbar; everyone else gets the logged-out header and the same
 * content. No login gate, so nothing here may touch a logged-in-only
 * global.
 *
 * FED BY news.xml, which is RSS 2.0 and is served as itself at
 * /staking/news.xml -- so this page is a nicer view of a feed anybody can
 * subscribe to, rather than the only way to read it.
 *
 * The items are written by whoever commits the change they describe; the
 * rule for what earns one is in CLAUDE.md.
 */
include_once 'db.php';
require_once __DIR__ . '/lib/news-lib.php';

/* Light up the personalised navbar for a signed-in visitor without
   requiring one -- skullpaper.php's pattern, including the merge rather
   than assign, for the reason skulliance.php records. */
if (!isset($_SESSION['logged_in']) && isset($_COOKIE['SessionCookie'])) {
	$cookie = json_decode($_COOKIE['SessionCookie'], true);
	if (is_array($cookie)) { $_SESSION = array_merge((array)$_SESSION, $cookie); }
}
if (isset($_SESSION['userData']) && is_array($_SESSION['userData'])) {
	$name = $_SESSION['userData']['name'] ?? null;
	/*
	 * BUILT FROM THE HASH, NOT READ AS A URL.
	 *
	 * REPORTED: "the news page doesn't display the user avatar in the
	 * menu for some reason." This read $_SESSION['userData']['avatar_url'],
	 * and there is no such key: the session carries `avatar`, which is a
	 * Discord avatar HASH, next to `discord_id`. So $avatar_url was null
	 * on every load, header.php's `if (isset($avatar_url))` was false,
	 * and the navbar rendered the name with no picture beside it.
	 *
	 * Nothing errored, which is why it sat here -- the page looked
	 * logged-out-ish in one corner and correct everywhere else.
	 *
	 * This is skullpaper.php's version, which is where the whole pattern
	 * above was copied from; the comment came across and the two lines
	 * that do the work did not. avatar_url() lives in avatar-lib.php,
	 * which db.php already requires.
	 */
	$sk_did    = $_SESSION['userData']['discord_id'] ?? null;
	$sk_avatar = $_SESSION['userData']['avatar'] ?? null;
	if ($name !== null && $sk_did && $sk_avatar) {
		$avatar_url = avatar_url($sk_did, $sk_avatar);
	}
}

include 'header.php';
/*
 * READ AFTER THE INCLUDE, NOT BEFORE.
 *
 * header.php runs in this page's scope and its own loop variables
 * overwrite whatever the caller was holding -- that has cost this platform
 * a whole fake database fault once, when it clobbered a $t. Nothing short
 * -named survives the include, so the feed is read on the far side of it.
 */
/*
 * ONE PAGE OF PANELS, not the whole archive.
 *
 * Measured before building this: the XML is not what gets slow (27 items
 * parse in 0.9ms, a year of daily entries in 7.7ms). The RENDERED PAGE is
 * -- about 553 bytes of markup per panel, so a year of entries would be
 * 200KB of HTML on a phone before a word of it is read. The parse stays
 * whole because the month headings, the neighbour links and the article
 * lookup all need the full list; only the render is paged.
 */
$sk_news    = news_page(isset($_GET['p']) ? (int)$_GET['p'] : 1);
$sk_news_items = $sk_news['items'];
/*
 * ONE ARTICLE, BY GUID. Unknown or absent falls through to the list rather
 * than to an error: a stale link somebody shared should land them on the
 * news, not on an apology.
 */
$sk_one = isset($_GET['a']) ? news_find((string)$_GET['a']) : null;
?>
<div class="row">
  <div class="col1of1 news-wrap">

    <?php if ($sk_one): ?>
      <?php /* ---- ONE ARTICLE ---- */ ?>
      <p class="news-back"><a href="news.php">&larr; All news</a></p>
      <article class="news-panel news-full">
        <h1><?php echo htmlspecialchars($sk_one['title']); ?></h1>
        <p class="news-meta">
          <?php $w = news_when($sk_one); if ($w !== ''): ?>
            <time datetime="<?php echo htmlspecialchars(news_iso($sk_one)); ?>"><?php
              echo htmlspecialchars($w); ?></time>
          <?php endif; ?>
          <?php if ($sk_one['category'] !== ''): ?>
            <span class="news-tag"><?php echo htmlspecialchars($sk_one['category']); ?></span>
          <?php endif; ?>
        </p>
        <?php if (news_has_article($sk_one)): ?>
          <?php /*
                 * THE SUMMARY IS NOT REPEATED HERE. It is written to
                 * introduce the item in the list, and every article opens
                 * by saying the same thing in longer form -- printing both
                 * made the page stutter, with paragraph one restating the
                 * line directly above it. The article stands on its own.
                 *
                 * Parsedown in safe mode, so this is the one place on the
                 * page that prints markup rather than escaping it.
                 */ ?>
          <div class="news-article"><?php echo news_article_html($sk_one); ?></div>
        <?php else: ?>
          <?php /* No long version written: the summary IS the article, and
                   a page with only a headline on it would be a dead end. */ ?>
          <p class="news-lede"><?php echo htmlspecialchars($sk_one['body']); ?></p>
        <?php endif; ?>
      </article>

      <?php
      /*
       * NEWER AND OLDER, not previous and next: "previous" means the
       * opposite thing depending on whether you are thinking about the
       * file (which is newest-first) or about time. The reader is
       * thinking about time.
       *
       * Laid out so newer is always on the left and older on the right,
       * whichever of them exists -- the pair must not swap sides at the
       * ends of the run, or the arrow you are reaching for moves.
       */
      $sk_nb = news_neighbours($sk_one['guid']);
      ?>
      <?php if ($sk_nb['newer'] || $sk_nb['older']): ?>
      <nav class="news-nav" aria-label="More news">
        <?php if ($sk_nb['newer']): ?>
          <a class="news-nav-link is-newer" href="news.php?a=<?php
             echo htmlspecialchars(urlencode($sk_nb['newer']['guid'])); ?>">
            <span class="news-nav-dir">&larr; Newer</span>
            <span class="news-nav-title"><?php
              echo htmlspecialchars($sk_nb['newer']['title']); ?></span>
          </a>
        <?php else: ?>
          <?php /* An empty cell, so the older link stays on the right at
                   the top of the run instead of sliding left. */ ?>
          <span class="news-nav-link is-empty" aria-hidden="true"></span>
        <?php endif; ?>
        <?php if ($sk_nb['older']): ?>
          <a class="news-nav-link is-older" href="news.php?a=<?php
             echo htmlspecialchars(urlencode($sk_nb['older']['guid'])); ?>">
            <span class="news-nav-dir">Older &rarr;</span>
            <span class="news-nav-title"><?php
              echo htmlspecialchars($sk_nb['older']['title']); ?></span>
          </a>
        <?php endif; ?>
      </nav>
      <?php endif; ?>

      <p class="news-back"><a href="news.php">&larr; All news</a></p>

    <?php elseif (!$sk_news_items): ?>
      <h1>News</h1>
      <?php /* A feed that will not read is not an error page. Something has
               gone wrong behind the scenes and nothing a visitor can do
               about it, so it says so once and plainly. */ ?>
      <p class="news-empty">No news just yet. Check back soon.</p>

    <?php else: ?>
      <h1>News</h1>
      <p class="news-sub">What has changed on Skulliance, and what it means for you.
         <a href="<?php echo NEWS_FEED_URL; ?>">Follow it in a feed reader</a>.</p>

      <?php
      /*
       * GROUPED BY MONTH once there is a history to read. A flat list of
       * two dozen panels is a wall; the month headings give the eye
       * somewhere to land and make the gaps meaningful. Undated items
       * (which only happen when a pubDate cannot be read) fall through
       * without a heading rather than inventing one.
       */
      $sk_month = null;
      ?>
      <?php foreach ($sk_news_items as $i): ?>
        <?php
        $sk_m = empty($i['ts']) ? null : gmdate('F Y', $i['ts']);
        if ($sk_m !== null && $sk_m !== $sk_month):
          $sk_month = $sk_m; ?>
          <h2 class="news-month"><?php echo htmlspecialchars($sk_month); ?></h2>
        <?php endif; ?>
        <?php
        /*
         * THE WHOLE PANEL IS THE LINK when there is more to read, so the
         * target is the panel rather than four words at the bottom of it.
         * An item with no article is a plain panel: a link that goes
         * nowhere new is worse than no link.
         */
        $sk_more = news_has_article($i);
        $sk_href = 'news.php?a=' . urlencode($i['guid']);
        ?>
        <?php if ($sk_more): ?><a class="news-panel is-link" href="<?php echo htmlspecialchars($sk_href); ?>"><?php
        else: ?><div class="news-panel"><?php endif; ?>
          <h3><?php echo htmlspecialchars($i['title']); ?></h3>
          <p class="news-meta">
            <?php $w = news_when($i); if ($w !== ''): ?>
              <time datetime="<?php echo htmlspecialchars(news_iso($i)); ?>"><?php
                echo htmlspecialchars($w); ?></time>
            <?php endif; ?>
            <?php if ($i['category'] !== ''): ?>
              <span class="news-tag"><?php echo htmlspecialchars($i['category']); ?></span>
            <?php endif; ?>
          </p>
          <p class="news-body"><?php echo htmlspecialchars($i['body']); ?></p>
          <?php if ($sk_more): ?>
            <span class="news-more">Read more &rarr;</span>
          <?php endif; ?>
        <?php if ($sk_more): ?></a><?php else: ?></div><?php endif; ?>
      <?php endforeach; ?>

      <?php /* OLDER ON THE RIGHT, NEWER ON THE LEFT, the same way round as
               the article nav, so the two do not disagree about which
               direction is which. */ ?>
      <?php if ($sk_news['pages'] > 1): ?>
      <nav class="news-pager" aria-label="More news">
        <?php if ($sk_news['page'] > 1): ?>
          <a class="news-pager-link" href="news.php?p=<?php echo $sk_news['page'] - 1; ?>">&larr; Newer</a>
        <?php else: ?>
          <span class="news-pager-link is-empty" aria-hidden="true"></span>
        <?php endif; ?>
        <span class="news-pager-at">Page <?php echo $sk_news['page']; ?> of <?php
          echo $sk_news['pages']; ?></span>
        <?php if ($sk_news['page'] < $sk_news['pages']): ?>
          <a class="news-pager-link" href="news.php?p=<?php echo $sk_news['page'] + 1; ?>">Older &rarr;</a>
        <?php else: ?>
          <span class="news-pager-link is-empty" aria-hidden="true"></span>
        <?php endif; ?>
      </nav>
      <?php endif; ?>
    <?php endif; ?>

  </div>
</div>

<style>
/* Scoped under .news-wrap. flexbox.css centres a bare `a` and every block
   it can reach, and makes a bare button a full-width slab, so alignment is
   re-stated here rather than inherited. */
.news-wrap{max-width:820px;margin:0 auto;padding:18px 16px 44px;text-align:left}
.news-wrap h1{font-size:1.5rem;letter-spacing:.06em;text-transform:uppercase;
  margin:0 0 4px;text-align:left;color:#e8eaed}
.news-sub{margin:0 0 20px;color:#7a9eb0;font-size:.85rem;text-align:left}
.news-sub a{color:#00c8a0;text-decoration:none}
.news-sub a:hover{text-decoration:underline}
.news-empty{color:#7a9eb0;text-align:left}

/* The month a run of panels belongs to. Quiet: a signpost, not a headline,
   and it must not outweigh the panels under it. */
.news-month{font-size:.68rem;letter-spacing:.2em;text-transform:uppercase;
  color:#5a7888;margin:26px 0 10px;text-align:left}
.news-month:first-of-type{margin-top:0}

/*
 * ONE PANEL PER ITEM. The same ink as every other panel on the platform so
 * this page does not read as a different site: #0a1929 on the page ground,
 * a #1b3346 rule, teal only on the thing you can act on.
 *
 * display:block on the anchor, because a panel that IS a link is still a
 * panel -- and flexbox.css centres a bare `a`, which would centre every
 * line inside it.
 */
.news-panel{display:block;background:#0a1929;border:1px solid #1b3346;
  border-radius:4px;padding:16px 18px;margin:0 0 12px;text-align:left;
  text-decoration:none;color:inherit;position:relative}
.news-panel h3{font-size:1.02rem;margin:0 0 6px;color:#e8eaed;text-align:left;
  line-height:1.35}
/* Only the ones that go somewhere react to the pointer. A panel that lifts
   under the cursor and then does nothing is a worse lie than a flat one. */
.news-panel.is-link{transition:border-color .15s,background .15s}
.news-panel.is-link:hover{border-color:#00c8a0;background:#0c1f33}
.news-panel.is-link:hover h3{color:#fff}
.news-panel.is-link:focus-visible{outline:2px solid #00c8a0;outline-offset:2px}

.news-meta{margin:0 0 9px;font-size:.7rem;letter-spacing:.1em;
  text-transform:uppercase;color:#5a7888;text-align:left}
.news-tag{border:1px solid #1b3346;padding:2px 7px;margin-left:8px}
.news-body{margin:0;line-height:1.65;color:#c8d8e8;text-align:left;font-size:.9rem}
.news-more{display:inline-block;margin-top:11px;font-size:.72rem;
  letter-spacing:.12em;text-transform:uppercase;color:#00c8a0}
.news-panel.is-link:hover .news-more{color:#fff}

/*
 * ---- newer / older ----
 *
 * Two columns that become two stacked panels on a phone, with the newer
 * one first in both -- the reading order is the same as the visual one, so
 * a screen reader and a thumb get the same answer.
 */
.news-nav{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:14px 0 18px}
.news-nav-link{display:block;background:#0a1929;border:1px solid #1b3346;
  border-radius:4px;padding:12px 14px;text-decoration:none;color:inherit;
  text-align:left;transition:border-color .15s,background .15s;min-width:0}
.news-nav-link.is-older{text-align:right}
.news-nav-link.is-empty{background:none;border:0;padding:0}
.news-nav-link:hover{border-color:#00c8a0;background:#0c1f33}
.news-nav-dir{display:block;font-size:.66rem;letter-spacing:.16em;
  text-transform:uppercase;color:#5a7888;margin-bottom:5px}
.news-nav-link:hover .news-nav-dir{color:#00c8a0}
/* The title wraps rather than truncating: a headline cut mid-word tells
   you less than a headline on two lines. */
.news-nav-title{display:block;font-size:.82rem;color:#c8d8e8;line-height:1.4}
.news-nav-link:hover .news-nav-title{color:#fff}
@media (max-width:620px){
  .news-nav{grid-template-columns:1fr}
  .news-nav-link.is-older{text-align:left}
  .news-nav-link.is-empty{display:none}
}

/*
 * ---- the pager ----
 *
 * Three cells so the page counter stays centred whichever ends of the run
 * are present: an absent Newer or Older leaves its cell behind rather
 * than letting the others slide across.
 */
.news-pager{display:flex;align-items:center;justify-content:space-between;gap:12px;
  margin:22px 0 0;padding-top:16px;border-top:1px solid #11253a}
.news-pager-link{flex:0 0 auto;font-size:.76rem;letter-spacing:.1em;
  text-transform:uppercase;color:#7a9eb0;text-decoration:none;
  border:1px solid #1b3346;border-radius:4px;padding:8px 13px;background:#0a1929}
.news-pager-link:hover{border-color:#00c8a0;color:#00c8a0}
.news-pager-link.is-empty{border:0;background:none;padding:8px 0;min-width:1px}
.news-pager-at{flex:1 1 auto;text-align:center;font-size:.7rem;letter-spacing:.14em;
  text-transform:uppercase;color:#5a7888}

/* ---- one article ---- */
.news-back{margin:0 0 14px;text-align:left;font-size:.8rem}
.news-back a{color:#7a9eb0;text-decoration:none}
.news-back a:hover{color:#00c8a0}
.news-full{padding:22px 24px 26px}
.news-full h1{font-size:1.35rem;letter-spacing:.02em;text-transform:none;
  margin:0 0 8px;line-height:1.3}
/* The summary, set apart from the article as the lede it is. */
.news-lede{margin:0 0 4px;color:#e8eaed;font-size:.95rem;line-height:1.6;
  text-align:left}
.news-article{color:#c8d8e8;line-height:1.72;font-size:.92rem;text-align:left;
  margin-top:4px}
.news-article p{margin:14px 0;text-align:left}
.news-article strong{color:#e8eaed}
.news-article a{color:#00c8a0}
.news-article ul,.news-article ol{margin:14px 0;padding-left:22px;text-align:left}
.news-article li{margin:6px 0}
.news-article code{background:#07111d;border:1px solid #1b3346;padding:1px 5px;
  font-size:.86em}
/* An article may quote a figure or a line of markup; neither may push the
   page sideways. */
.news-article pre{overflow-x:auto;background:#07111d;border:1px solid #1b3346;
  padding:10px 12px}

@media (max-width:700px){
  .news-wrap{padding:14px 13px 34px}
  .news-wrap h1{font-size:1.2rem}
  .news-panel{padding:14px 15px}
  .news-full{padding:18px 16px 22px}
  .news-full h1{font-size:1.15rem}
}
</style>
</body>
<script type="text/javascript" src="skulliance.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php $conn->close(); ?>
</html>
