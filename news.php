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
	$name       = $_SESSION['userData']['name'] ?? null;
	$avatar_url = $_SESSION['userData']['avatar_url'] ?? null;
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
$sk_news_items = news_items();
?>
<div class="row">
  <div class="col1of1 news-wrap">

    <h1>News</h1>
    <p class="news-sub">What has changed on Skulliance, and what it means for you.
       <a href="<?php echo NEWS_FEED_URL; ?>">Follow it in a feed reader</a>.</p>

    <?php if (!$sk_news_items): ?>
      <?php /* A feed that will not read is not an error page. Something has
               gone wrong behind the scenes and nothing a visitor can do
               about it, so it says so once and plainly. */ ?>
      <p class="news-empty">No news just yet. Check back soon.</p>
    <?php else: ?>
      <?php
      /*
       * GROUPED BY MONTH once there is a history to read. A flat list of
       * two dozen items is a dump; the month headings give the eye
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
        <article class="news-item">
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
        </article>
      <?php endforeach; ?>
    <?php endif; ?>

  </div>
</div>

<style>
/* Scoped under .news-wrap. flexbox.css centres a bare `a` and every block
   it can reach, so alignment is re-stated here rather than inherited. */
.news-wrap{max-width:860px;margin:0 auto;padding:18px 16px 40px;text-align:left}
.news-wrap h1{font-size:1.5rem;letter-spacing:.06em;text-transform:uppercase;
  margin:0 0 4px;text-align:left}
.news-sub{margin:0 0 22px;color:#7a9eb0;font-size:.85rem;text-align:left}
.news-sub a{color:#00c8a0;text-decoration:none}
.news-sub a:hover{text-decoration:underline}
.news-empty{color:#7a9eb0;text-align:left}
.news-item{border-top:1px solid #1b3346;padding:18px 0 2px;text-align:left}
.news-item:first-of-type{border-top:0;padding-top:0}
.news-item h3{font-size:1.05rem;margin:0 0 6px;color:#e8eaed;text-align:left}
/* The month a run of items belongs to. Quiet: it is a signpost, not a
   headline, and it must not outweigh the items under it. */
.news-month{font-size:.68rem;letter-spacing:.2em;text-transform:uppercase;
  color:#5a7888;margin:30px 0 0;text-align:left}
.news-month:first-of-type{margin-top:0}
/* The item directly under a month heading keeps the heading's spacing and
   drops its own rule, or the two draw a double line. */
.news-month + .news-item{border-top:0;padding-top:10px}
.news-meta{margin:0 0 8px;font-size:.72rem;letter-spacing:.1em;
  text-transform:uppercase;color:#5a7888;text-align:left}
.news-tag{border:1px solid #1b3346;padding:2px 7px;margin-left:8px}
.news-body{margin:0;line-height:1.65;color:#c8d8e8;text-align:left}
@media (max-width:700px){
  .news-wrap{padding:14px 14px 32px}
  .news-wrap h1{font-size:1.25rem}
}
</style>
</body>
<script type="text/javascript" src="skulliance.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php $conn->close(); ?>
</html>
