<?php
/**
 * dhc-hero.php -- the header banner the DHC pages stand on.
 *
 * WHAT IT IS. A band of artwork at the top of a DHC page with the strip of
 * page links in the top of it and that page's own masthead -- title, blurb,
 * counts -- in the bottom. The Arena had it first; the pattern is here
 * because the second page to want one is the point at which copying it
 * becomes two things to keep in step, and there are six more pages in that
 * strip.
 *
 * WHY A PARTIAL AND NOT A COMPONENT THAT DRAWS EVERYTHING. The mastheads
 * genuinely differ -- the Arena's is a blurb and four counts, the
 * Fighters' carries a collection link and an artist credit beside the
 * title -- so this opens the frame, drops the nav into it and gets out of
 * the way. The page writes its own masthead and calls dhc_hero_close().
 *
 *     dhc_hero_open('dhcarena-hero', 'arena', $is_guest);
 *       ... the page's own <h1> and masthead ...
 *     dhc_hero_close();
 *
 * THE ART LIVES IN images/dhc/ ON THE SERVER, not in the repo, in two
 * sizes: <art>.webp and <art>-sm.webp. A missing file is an empty bordered
 * strip with the masthead on it, which is what these pages looked like
 * before there was any art at all -- so a page is never broken by one.
 */

/**
 * Open the banner: structural CSS once, this page's art, then the frame
 * with the nav in the top of it.
 *
 * $art   filename stem in images/dhc/, without .webp and without -sm
 * $navAt which chip in the strip is the current page -- see dhc-nav.php
 * $guest true on a page a signed-out visitor can reach, so the strip
 *        points the gated entries at sign-in rather than at error.php
 */
function dhc_hero_open($art, $navAt, $guest = false) {
	static $styled = false;
	if (!$styled):
		$styled = true;
?>
<style>
/* ==========================================================================
   THE BANNER.

   THE BOX IS THE PICTURE'S OWN SHAPE. A fixed height with the art cropped
   to fit means the top of the painting is only ever seen by whoever
   happens to be at the right window size. 42.857% is 912/2128, which is
   what these are drawn at.

   WHICH COSTS A THIRD OF THE PAGE'S WIDTH IN HEIGHT -- around 1070px on a
   2560 monitor. So everything that used to be stacked above and below it
   stands ON it: the page strip in the top of the frame, the masthead in
   the bottom. The page gets the whole painting and keeps the vertical
   space those bands used to take on their own.

   A SPACER IN A GRID, NOT aspect-ratio. A grid row is as tall as the
   tallest thing in it, so the banner is the picture's full height when the
   words fit inside it and as much as the words need when they do not --
   which is a phone, where 390px of width buys 167px of picture and a blurb
   alone wants more than that. aspect-ratio would have clipped the
   overflow instead of growing.

   THREE ROWS, AND ONE CELL WAS THE FIRST TRY. Both overlays in a single
   cell is wrong for the mirror of that reason: a cell is as tall as the
   TALLER of the things in it, not their sum, so three rows of wrapped nav
   chips and a four-line blurb get drawn on top of each other on a phone.
   The spacer spans all three rows; the middle 1fr absorbs the slack.

   THE SCRIMS ARE ON THE WORDS, NOT THE FRAME. A gradient fixed to the
   frame has to guess how much of it the text covers and is wrong at both
   ends -- a four-line blurb on a phone and a one-line blurb on a desktop
   are not the same band. On the blocks that hold the text they are exactly
   as tall as the text is.

   AND THE CHIPS AND TILES NEEDED FILLING IN. .dhcnav a and the count tiles
   are a border and nothing else, which reads as a tile against a flat
   panel and as floating rectangles against a drawing.

   Written with its own colours rather than var(--bone) and var(--line):
   this lands on pages that each declare their own, the same reason
   dhc-nav.php gives for doing it that way.
   ========================================================================== */
.dhc-hero{display:grid;grid-template-rows:auto 1fr auto;overflow:hidden;
  margin:0 0 16px;border:1px solid #1b3346;border-radius:3px;
  background-color:#0a1929;background-image:var(--hero);
  background-size:cover;background-position:top center;background-repeat:no-repeat}
.dhc-hero::before{content:'';grid-area:1 / 1 / 4 / 2;padding-top:42.857%}
.dhc-hero-top{grid-row:1;grid-column:1;min-width:0;padding:11px 12px 26px;
  background:linear-gradient(180deg,
    rgba(5,10,16,.93) 0%,rgba(5,10,16,.62) 54%,rgba(5,10,16,0) 100%)}
.dhc-hero-top .dhcnav{margin:0}
.dhc-hero-top .dhcnav a{background:rgba(5,10,16,.74);
  -webkit-backdrop-filter:blur(3px);backdrop-filter:blur(3px)}
.dhc-hero-in{grid-row:3;grid-column:1;min-width:0;padding:34px 16px 14px;
  background:linear-gradient(0deg,
    rgba(5,10,16,.95) 0%,rgba(5,10,16,.88) 48%,rgba(5,10,16,.55) 80%,rgba(5,10,16,0) 100%)}
/* h1 OR h2. The Arena and Fighters lead with an h1; the Portal's heading
   is an h2 because the page has no h1 at all, and changing a page's
   heading level to suit a banner is the banner deciding something that is
   not its business. */
.dhc-hero-in h1,.dhc-hero-in h2{margin:0 0 7px;line-height:1;
  font-size:clamp(21px,3.2vw,38px);letter-spacing:.02em;color:#e8eaed;
  text-shadow:0 2px 16px rgba(2,6,11,.95),0 1px 2px rgba(2,6,11,.9)}
/* Whatever the page's masthead row is called, it is already inside a
   padded frame and must not add another gap under itself. */
.dhc-hero-in > :last-child{margin-bottom:0}
/*
 * WHAT A BLURB ON A BANNER LOOKS LIKE, as a default the pages can take.
 *
 * The Arena and Fighters both arrived at 11.5px at 1.6 and no measure cap
 * -- the Fighters file says why in its own words: this is a masthead blurb
 * read once, not body copy read for minutes, and a cap holds the text to a
 * readable line while leaving the rest of the box blank. The Portal came in
 * at 14.4px with a 70ch cap, which is right on a flat page and reads as a
 * different font beside the other two.
 *
 * Lifted off its page colour too: dim prose over artwork is not read
 * however good the scrim is.
 */
.dhc-hero-in p{font-size:11.5px;line-height:1.6;max-width:none;
  color:#e8eaed;opacity:.88}
@media (max-width:1000px){
  .dhc-hero-top{padding:9px 10px 20px}
  .dhc-hero-in{padding:26px 12px 12px}
}
/*
 * PAST 1500px, THREE QUARTERS OF THE PICTURE.
 *
 * The banner is the art's own shape, which is what stops it cropping --
 * and on a wide monitor that shape is enormous: 42.857% of 2530px is
 * 1085px of header before the page starts. Three quarters of the height
 * is 32.143%, so a 2560 window gets around 813px instead.
 *
 * WHICH IS A CROP, AND DELIBERATELY ONE. cover keeps the image at full
 * width in a shorter box, so the bottom quarter goes over the edge --
 * these are drawn as a floor under a far wall, and the bottom quarter is
 * the nearest, emptiest stretch of floor. The top is where the room is.
 * That is also why background-position is top: this cuts from the bottom
 * at every width, so the part that disappears is always the same part.
 *
 * ONLY ABOVE 1500. Narrower than that the full height is not a problem to
 * solve, and cropping it would throw away a picture that fits.
 *
 * After the base rule, not before it: a media query does not raise
 * specificity, and this page has already had one phone rule land above
 * the thing it was overriding and quietly do nothing.
 */
@media (min-width:1500px){
  .dhc-hero::before{padding-top:32.143%}
}
</style>
<?php endif; ?>
<?php
	/*
	 * The art, per page. Separate from the block above because that one is
	 * printed once however many banners a request draws, and because the
	 * small file has to be a RULE rather than an inline style: an inline
	 * --hero would outrank the media query and every phone would download
	 * the big one.
	 *
	 * STAMPED WITH THE FILE'S OWN mtime. These go up by FTP, under names
	 * that do not change -- so replacing a header with a better one leaves
	 * every browser that has seen the page showing the old picture, for as
	 * long as it holds the cache, with nothing to say why. The mtime makes
	 * a new upload a new URL. Statted on the server where the files are;
	 * if there is no local copy the stem goes out bare, which is what a
	 * missing file would do anyway.
	 */
	$dhch_bust = function ($file) {
		$mt = @filemtime(__DIR__ . '/' . $file);
		return $file . ($mt ? '?v=' . $mt : '');
	};
	$dhch_big = $dhch_bust('images/dhc/' . $art . '.webp');
	$dhch_sm  = $dhch_bust('images/dhc/' . $art . '-sm.webp');
?>
<style>
.dhc-hero{--hero:url('<?php echo $dhch_big; ?>')}
@media (max-width:1000px){.dhc-hero{--hero:url('<?php echo $dhch_sm; ?>')}}
</style>
<div class="dhc-hero">
  <div class="dhc-hero-top">
<?php
	/* dhc-nav.php reads these three out of its including scope, which is
	   this function's -- it declares everything else it needs itself. */
	$dhcnav_at    = $navAt;
	$dhcnav_guest = $guest;
	/* The strip is INSIDE the banner frame here, standing on the artwork, so
	   the poll panel must not be drawn with it -- it would land on top of the
	   painting. dhc_hero_close() renders it below the frame instead. */
	$dhcnav_in_hero = true;
	include __DIR__ . '/dhc-nav.php';
?>
  </div>
  <div class="dhc-hero-in">
<?php
}

function dhc_hero_close() {
	echo "  </div>\n</div>\n";

	/*
	 * AND THE POLL, now that the frame is shut and we are back in normal
	 * flow. Every DHC page gets it from dhc-nav.php; the ones with a banner
	 * get it here instead, because there it would be drawn over the art.
	 * dhc_poll_panel() draws at most once per request either way.
	 */
	global $conn;
	if (isset($conn) && $conn) {
		require_once __DIR__ . '/dhc-poll.php';
		dhc_poll_panel($conn, (int) ($_SESSION['userData']['user_id'] ?? 0));
	}
}
