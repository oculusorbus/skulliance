<?php
/**
 * wrapped.php -- a player's year on Skulliance.
 *
 * A deck of full-bleed cards you move through, built from whatever
 * that player actually did. lib/wrapped-lib.php decides what there is
 * to say; this file is only how it looks and sounds.
 *
 * REVISITABLE AND NOT A ONE-OFF. ?year= picks any year the player has
 * a record in, so this is a page they can come back to rather than a
 * thing that happened in December.
 *
 * NOT EVERY CARD FOR EVERY PLAYER. A collector that finds nothing
 * returns null and its card never renders -- somebody who only plays
 * Crypt Crawl should not scroll past four zeroes to reach it.
 */
include_once 'db.php';
/*
 * NO skulliance.php, AND THAT IS WHAT MAKES THE LINK PUBLIC.
 *
 * It is the login gate: a visitor with no session and no
 * SessionCookie is redirected to error.php before this file renders a
 * byte, so ?u=<username> returned a 302 to everybody who was not
 * already signed in -- which is everybody a share is aimed at. The
 * page was public in every respect except the one that mattered.
 *
 * profile.php is the precedent and the shape: db.php and its own
 * libraries, no gate, and the session read defensively for the
 * header's sake. Nothing here needs what skulliance.php defines;
 * admin-lib.php is required at the top for adminRights().
 */
include 'message.php';
require_once __DIR__ . '/lib/wrapped-lib.php';
/* Definitions only, no side effects at include time -- the owner's
   rollout panel reports the nudge's own threshold, and reading it
   from the file that owns it is the only way the two cannot drift. */
require_once __DIR__ . '/wrapped-nudge.php';
/* adminRights(), needed before anything renders: ?rearm=1 is gated on
   it and acts at the top of the page. It used to be pulled in beside
   the diagnostics at the bottom, which is too late to guard a
   redirect. */
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/lib/share-x.php';
require_once __DIR__ . '/avatar-lib.php';
require_once __DIR__ . '/dhcfighters-config.php';
/*
 * THE ARENA LIBRARY, AND WITHOUT IT HALF THE DECK IS SILENT.
 *
 * Three Fighter axes and all four Arena opponents come from
 * dhca_performance() and dhca_standouts(). The collectors guard those
 * with function_exists() so a missing library cannot fatal -- which
 * meant that leaving it out here did not break anything, it just
 * quietly dropped every one of those features. The Fighters card
 * showed Rarest alone and the Arena card showed three numbers.
 */
require_once __DIR__ . '/dhcarena-lib.php';
/* dhcf_rank_values() -- the four axes the Collection ranks on. */
if (is_file(__DIR__ . '/dhc-ranks.php')) require_once __DIR__ . '/dhc-ranks.php';
/* And the Bosses library, for dhcb_boss() and dhcb_art() -- without it
   the kill list printed raw boss_keys and drew no art. */
if (is_file(__DIR__ . '/dhcbosses-lib.php')) require_once __DIR__ . '/dhcbosses-lib.php';
/* monstrocity_boss_slug() -- boss name to filename, for the Monstrocity
   boss art. The collector carries the same reduction as a fallback, so
   this only has to be here for the canonical one to win. */
if (is_file(__DIR__ . '/monstrocity-art-lib.php')) {
	require_once __DIR__ . '/monstrocity-art-lib.php';
}
/* monstrocity_char_slug() for the enemy ladder (same library), plus the
   two that resolve art the way their own game resolves it:
   obscuraArtForNft() for the collection faces, and mission_art_url()
   for the quest art. All three are guarded with function_exists in the
   collectors, so a missing file costs a card its pictures, not its
   numbers. */
if (is_file(__DIR__ . '/obscura-lib.php')) require_once __DIR__ . '/obscura-lib.php';
/* $lp_icons -- the Launchpad's name-to-icon map, so a slide heading can
   wear the same icon the tile does. Guarded: wr_ico() returns '' when
   the file is absent, and every heading reads the same without it. */
if (is_file(__DIR__ . '/lib/launchpad-catalogue.php')) {
	require_once __DIR__ . '/lib/launchpad-catalogue.php';
}
if (is_file(__DIR__ . '/missions-lib.php')) require_once __DIR__ . '/missions-lib.php';

/*
 * ?u=<username> MAKES SOMEBODY ELSE'S YEAR READABLE.
 *
 * A shared link has to land on the thing that was shared. Without
 * this the post said "here is my year" and sent everyone to their own
 * -- or, logged out, to the front page.
 *
 * PUBLIC, THE WAY profile.php IS PUBLIC. That page already serves any
 * username to anyone, logged in or not, with game records and
 * leaderboard standings open and only the NFT collection gated on
 * visibility == 2. This is the same class of data, so it takes the
 * same rule instead of a new one. wrapped_public() is where the two
 * exceptions live.
 *
 * THE USERNAME, NOT THE ID, and not a token. It is the identifier
 * profile.php already publishes, it is already in every share, and a
 * token would be a second name for something that has one.
 */
/* header.php reads $name and $avatar_url straight out of scope, and a
   logged-out reader has no session to fill them -- the same two lines
   profile.php sets for the same reason. */
$name = '';
$avatar_url = '';
if (isset($_SESSION['userData'])) {
	$name = (string)($_SESSION['userData']['username'] ?? '');
	$avatar_url = avatar_url($_SESSION['userData']['discord_id'] ?? '',
	                         $_SESSION['userData']['avatar'] ?? '');
}
$viewer_id = intval($_SESSION['userData']['user_id'] ?? 0);
$wr_who = isset($_GET['u']) ? trim((string)$_GET['u']) : '';
$wr_owner = null;
if ($wr_who !== '') {
	$esc = $conn->real_escape_string($wr_who);
	$r = $conn->query("SELECT id, username, visibility FROM users
	                    WHERE username = '$esc' LIMIT 1");
	$wr_owner = ($r && $r->num_rows) ? $r->fetch_assoc() : null;
	if (!$wr_owner) { header('Location: index.php'); exit; }
}
$user_id  = $wr_owner ? (int)$wr_owner['id'] : $viewer_id;
$wr_is_me = ($user_id > 0 && $user_id === $viewer_id);
if ($user_id <= 0) { header('Location: index.php'); exit; }

/*
 * NOTHING TO SHOW YET, which is reachable and used not to be.
 *
 * wrapped_years() holds the current year back until December, so a
 * player whose only year is this one -- anybody who joined in it --
 * has an empty list for eleven months. That used to read $years[0]
 * off an empty array and build a deck for year zero.
 */
$years = wrapped_years($conn, $user_id);
if (!$years) {
	$name = ''; $avatar_url = '';
	if (isset($_SESSION['userData'])) {
		$name = (string)($_SESSION['userData']['username'] ?? '');
		$avatar_url = avatar_url($_SESSION['userData']['discord_id'] ?? '',
		                         $_SESSION['userData']['avatar'] ?? '');
	}
	$page_title_override = 'Yearly Recap';
	include 'header.php';
	echo '<div class="row"><div class="main" style="text-align:left;max-width:640px;'
	   . 'margin:0 auto;padding:40px 20px">'
	   . '<h2>Your Yearly Recap</h2>'
	   . '<p style="color:#9fb6c4;line-height:1.6">It opens in December, once there is a '
	   . 'full year to look back on. Keep playing - everything you do between now and '
	   . 'then is in it.</p>'
	   . '<p style="margin-top:18px"><a class="button" href="launchpad.php">Back to the '
	   . 'Launchpad</a></p>'
	   . '</div></div></div></div></body></html>';
	$conn->close();
	exit;
}
$year  = isset($_GET['year']) ? (int)$_GET['year'] : (int)$years[0];
if (!in_array($year, $years, true)) $year = (int)$years[0];

/*
 * ?rearm=1 -- FORGET, THEN LEAVE.
 *
 * Handled here, before anything else, and it redirects away rather
 * than rendering: clearing the row and then standing on the one page
 * that records it is self-defeating, and dropping the owner back on
 * the deck proves nothing anyway -- they got there by clicking a
 * link.
 *
 * It puts them on the Launchpad, which is where a player's day
 * starts. If the rollout works they do not stay there: the nudge
 * fires on that request and sends them to their recap by the real
 * path, with ?first=1 on the URL to prove which mechanism moved
 * them.
 */
if (isset($_GET['rearm']) && $user_id === $viewer_id && $viewer_id > 0
    && function_exists('adminRights') && !empty(adminRights()['ok'])
    && function_exists('wrapped_rearm')) {
	wrapped_rearm($conn, $user_id, (int)date('Y'));
	header('Location: launchpad.php');
	exit;
}

/*
 * A LINK CRAWLER GETS THE HEAD AND NOTHING ELSE.
 *
 * It reads the meta and discards the body, so building twenty-five
 * collectors for it spends five and a half seconds on output that is
 * thrown away -- and five seconds is close enough to an unfurl
 * timeout to be the difference between a card and no card.
 *
 * THE META IS IDENTICAL, byte for byte: same wr_meta() call the page
 * makes, same canonical. The only thing withheld is a deck that was
 * never going to be read. It needs a warm blurb, so the first crawl
 * of a recap nobody has opened still takes the long way round and
 * leaves one behind.
 */
if (wr_is_unfurler() && ($wr_warm = wr_meta_get($user_id, $year)) !== '') {
	$wr_me = $wr_owner ? (string)$wr_owner['username']
	                   : (string)($_SESSION['userData']['username'] ?? 'A player');
	$wr_lk = 'wrapped.php?u=' . rawurlencode($wr_me) . '&year=' . (int)$year;
	header('Content-Type: text/html; charset=utf-8');
	echo "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\">\n",
	     '<title>', htmlspecialchars($wr_me . "'s " . (int)$year . ' on Skulliance'),
	     "</title>\n", wr_meta($wr_me, $year, $wr_lk, $wr_warm),
	     "</head>\n<body><p>",
	     htmlspecialchars($wr_me . "'s " . (int)$year . ' on Skulliance.'),
	     ' <a href="', htmlspecialchars($wr_lk), '">Open the recap</a>.',
	     "</p></body></html>\n";
	$conn->close();
	exit;
}

/*
 * SEEN, BECAUSE THEY ARE LOOKING AT IT.
 *
 * Recorded here rather than at the moment the nudge redirects, which
 * was recording an intention: if the redirect landed on an error the
 * player had still never seen their recap and would never be sent
 * again. It also covers somebody who found it from the Stats menu
 * under their own steam -- they have seen it, so they should not be
 * interrupted with it later.
 *
 * Their own, this year, once. Reading somebody else's shared link
 * says nothing about whether you have seen your own.
 */
if ($wr_is_me && $year === (int)date('Y') && function_exists('wrapped_mark_seen')) {
	wrapped_mark_seen($conn, $user_id, $year);
}

$deck = wrapped_build($conn, $user_id, $year);
if (!$wr_is_me) {
	$deck = wrapped_public($deck, $wr_owner && (int)$wr_owner['visibility'] === 2);
}

/* Art root, resolved the way the assembler resolves it. */
$ART = '';
foreach (array('dhc/web','web','dhc','traits') as $c) {
	if (is_dir(__DIR__ . '/' . $c . '/1000')) { $ART = $c; break; }
}
/** One trait's art, or '' when the category has no folder. */
function wr_art($ART, $cat, $slug, $size = 250) {
	if ($ART === '' || $cat === '' || $slug === '') return '';
	return $ART . '/' . (int)$size . '/' . rawurlencode($cat) . '/' . rawurlencode($slug) . '.png';
}
/**
 * One Fighter, drawn in layers, the way every other DHC surface draws
 * one. dhcf_layer_order() returns SLOT names and the slot is not
 * always the folder, which is what dhcf_slot_category() is for.
 */
function wr_fighter($ART, $row, $size = 1000) {
	if (!$row || empty($row['traits'])) return '';
	$tr = json_decode((string)$row['traits'], true);
	if (!is_array($tr) || !function_exists('dhcf_layer_order')) return '';
	$out = '';
	foreach (dhcf_layer_order($tr) as $k) {
		if (empty($tr[$k])) continue;
		$u = wr_art($ART, (string)dhcf_slot_category($k), (string)$tr[$k], $size);
		if ($u === '') continue;
		$out .= '<img loading="lazy" alt="" src="' . htmlspecialchars($u)
		      . '" onerror="this.remove()">';
	}
	return $out === '' ? '' : '<div class="shot">' . $out . '</div>';
}
/** A player's Discord avatar, or the skull. */
function wr_av($discord_id, $avatar) {
	return ($discord_id && $avatar) ? avatar_url($discord_id, $avatar) : 'icons/skull.png';
}
function wr_fname($row) {
	if (!$row) return '';
	return ($row['name'] !== null && $row['name'] !== '')
		? (string)$row['name'] : ('DHC' . (string)$row['serial']);
}
/**
 * A CURRENCY AS ITS ICON, not as the word.
 *
 * "carbon icon" -- three times, on three cards that printed the string
 * CARBON next to the figure while every other payout on the platform
 * draws icons/<currency>.png. The word stays in the alt text and as
 * the fallback, so a missing icon degrades to what was there before
 * rather than to a bare number.
 */
function wr_cur($cur, $n, $fmt = true) {
	$cur = strtoupper(trim((string)$cur));
	$out = '<b>' . ($fmt ? number_format((float)$n) : htmlspecialchars((string)$n)) . '</b>';
	if ($cur === '') return $out;
	/* One nowrap token, so the icon cannot drop to its own line and
	   take the sentence's full stop down with it. */
	return '<span class="wr-amt">' . $out . ' <img class="wr-coin" alt="'
	     . htmlspecialchars($cur) . '" title="'
	     . htmlspecialchars($cur) . '" src="icons/' . htmlspecialchars(strtolower($cur))
	     . '.png" onerror="this.replaceWith(document.createTextNode(\'' . htmlspecialchars($cur)
	     . '\'))"></span>';
}
/**
 * A LAP OR RACE TIME, read the way a racer reads one.
 *
 * "Show minutes and seconds, not just seconds." A race is minutes
 * long, so 214.37s is arithmetic the reader has to do; 3:34.37 is a
 * time. Hundredths stay -- they are what separates two laps -- and a
 * sub-minute time keeps the bare seconds rather than being padded to
 * 0:48.21, which reads as a stopwatch nobody started.
 */
function wr_time($sec) {
	$sec = (float)$sec;
	if ($sec <= 0) return '';
	if ($sec < 60) return number_format($sec, 2) . 's';
	$m = (int)floor($sec / 60);
	$r = $sec - $m * 60;
	return $m . ':' . ($r < 10 ? '0' : '') . number_format($r, 2);
}
/**
 * THE LAUNCHPAD'S OWN ICON, beside the slide's name.
 *
 * "Most of these slides have a launchpad icon that could be paired
 * with the title." $lp_icons in lib/launchpad-catalogue.php is the one
 * map from a game's name to its icon, and icons/<path>.webp is where
 * the Launchpad itself reads them from -- so this takes both rather
 * than keeping a second list that would drift the first time one was
 * renamed.
 *
 * THE ICON IS OPTIONAL BY DESIGN. Images deploy by FTP outside this
 * repo, so an upload that has not landed must leave the heading
 * exactly as it was -- an <img> with onerror, never a background,
 * which is the same reasoning the Launchpad's own tiles carry.
 */
function wr_ico($name) {
	global $lp_icons;
	if (empty($lp_icons[$name])) return '';
	return '<img class="wr-gi" alt="" src="icons/'
	     . htmlspecialchars($lp_icons[$name]) . '.webp" onerror="this.remove()">';
}
/**
 * HOW MANY COLUMNS A PILE OF TILES WANTS.
 *
 * The grids that hold art are .wr-fit grids: a definite height, rows
 * of minmax(0,1fr), and pictures that contain themselves inside
 * whatever cell that leaves. The one number CSS cannot work out for
 * itself is the column count -- it depends on how many tiles there
 * are, which only the collector knows.
 *
 * Roughly square, leaning wide, because the box is wider than it is
 * tall: four across for a dozen, six for thirty. Capped either side
 * so one trophy is not drawn the height of the card and forty are
 * still big enough to see.
 */
/**
 * The style attribute a .wr-fit grid needs: columns, and the row
 * count that follows from them.
 *
 * THE ROWS MATTER AS MUCH AS THE COLUMNS. Rows used to be 1fr, which
 * is right only when the cell is the thing that must scale -- with
 * two rows in a tall card each took half of it and the tiles, which
 * shrink-wrap, floated a couple of hundred pixels apart. Three rows
 * happened to look fine, which is why it read as "only when there
 * are two rows". Rows are content-height now and the block is
 * centred, so the art fills the row it is given instead.
 */
function wr_grid($n, $min = 2, $max = 7) {
	$c = wr_cols($n, $min, $max);
	return '--c:' . $c . ';--r:' . max(1, (int)ceil(max(1, (int)$n) / $c));
}
function wr_cols($n, $min = 2, $max = 7) {
	$n = max(1, (int)$n);
	/* Rows first, then columns to match: picking columns directly left
	   ragged last rows (four tiles came out three-and-one). The 1.7 is
	   the box being wider than it is tall. */
	$rows = max(1, (int)round(sqrt($n / 1.7)));
	return max($min, min($max, (int)ceil($n / $rows)));
}
/**
 * THE UNFURL'S WHOLE HEAD, in one place.
 *
 * Built by a function because two paths emit it: the page, and the
 * early exit for a link crawler below. Two copies would drift the
 * first time one was touched, and the one that drifts is the one
 * nobody can see without posting a link somewhere.
 *
 * og:image points at wrapped-card.php, which draws THIS player's
 * Fighter and their rarest traits. THE NUMBERS LIVE IN THE TEXT --
 * there is no TTF in this repo, so the card is art and X renders the
 * title and description at full size beside it.
 *
 * CANONICAL IS THE SHARED URL, not the bare page: every recap is a
 * different player's year, and collapsing them onto one URL -- right
 * for the Arena, where the page is the same game every time -- would
 * tell a crawler these are all one document.
 */
function wr_meta($me, $year, $link, $desc) {
	$base  = 'https://www.skulliance.io/staking/';
	$url   = $base . $link;
	/* The .jpg form, not ?u=&year=. Both work; this one ends in a file
	   extension and carries no query string, which is one less thing
	   for a link crawler to be fussy about. */
	$img   = $base . 'wrapped-card.php/' . rawurlencode($me) . '-' . (int)$year . '.jpg';
	$title = $me . "'s " . (int)$year . ' on Skulliance';
	$alt   = $me . "'s deadliest DHC Fighter beside the rarest traits they earned in "
	       . (int)$year;
	$h = htmlspecialchars($title); $d = htmlspecialchars($desc);
	$u = htmlspecialchars($url);
	return '
<meta name="description" content="' . $d . '">
<meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1">
<link rel="canonical" href="' . $u . '">
<meta property="og:type" content="website">
<meta property="og:site_name" content="Skulliance">
<meta property="og:url" content="' . $u . '">
<meta property="og:title" content="' . $h . '">
<meta property="og:description" content="' . $d . '">
<meta property="og:image" content="' . $img . '">
<meta property="og:image:alt" content="' . htmlspecialchars($alt) . '">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:locale" content="en_US">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="' . $h . '">
<meta name="twitter:description" content="' . $d . '">
<meta name="twitter:image" content="' . $img . '">
';
}

/*
 * THE BLURB, KEPT, so a crawler does not have to build a deck.
 *
 * The page spends about five and a half seconds assembling
 * twenty-five collectors, and a link crawler reads the <head> and
 * throws the rest away. Five seconds is uncomfortably close to an
 * unfurl timeout, and the cost is paid again on every re-crawl by
 * every service.
 *
 * Only the description needs the deck, so only that is stored --
 * beside the rendered cards, keyed the same way, including this
 * file's mtime so a wording change invalidates it.
 */
function wr_meta_file($uid, $year) {
	return __DIR__ . '/dhcrenders/wrapped-meta-'
	     . substr(md5($uid . '|' . $year . '|' . (int)@filemtime(__FILE__)), 0, 20) . '.txt';
}
function wr_meta_get($uid, $year) {
	$f = wr_meta_file($uid, $year);
	if (!is_file($f) || filemtime($f) < time() - 86400) return '';
	return (string)@file_get_contents($f);
}
function wr_meta_put($uid, $year, $desc) {
	$d = __DIR__ . '/dhcrenders';
	@mkdir($d, 0755, true);
	if (is_dir($d) && is_writable($d)) @file_put_contents(wr_meta_file($uid, $year), $desc);
}
/** The services that read a <head> and never a <body>. */
function wr_is_unfurler() {
	$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
	if ($ua === '') return false;
	foreach (array('Twitterbot', 'facebookexternalhit', 'Discordbot', 'Slackbot',
	               'LinkedInBot', 'WhatsApp', 'TelegramBot', 'Embedly', 'redditbot',
	               'Bluesky', 'Mastodon', 'SkypeUriPreview', 'vkShare') as $bot)
		if (stripos($ua, $bot) !== false) return true;
	return false;
}
function wr_card($deck, $name) {
	foreach ($deck as $c) if ($c['card'] === $name) return $c;
	return null;
}
$open = wr_card($deck, 'opening');
$me   = $open ? $open['username'] : 'You';

$shareBody = wrapped_share_text($deck, $year, $me);
/*
 * THE SHARED LINK CARRIES WHOSE YEAR IT IS. Without ?u= the post sent
 * every reader to their own recap, or, logged out, to the front page.
 * ?year= goes with it so a shared 2026 does not open as 2027 in
 * January.
 */
$wr_link = 'wrapped.php?u=' . rawurlencode($me) . '&year=' . (int)$year;

/*
 * THE UNFURL, which is the whole reason the link is shareable.
 *
 * $extra_head is header.php's hook -- the same one dhcarena.php uses
 * for its battle cards. og:image points at wrapped-card.php, which
 * draws THIS player's Fighter and traits rather than the one stock
 * picture every shared recap used to carry.
 *
 * THE NUMBERS LIVE IN THE TEXT, not on the image: there is no TTF in
 * this repo, so the card is art and X renders the title and
 * description at full size next to it.
 *
 * CANONICAL IS THE SHARED URL, not the bare page: every recap is a
 * different player's year, so collapsing them onto one URL -- which
 * is right for the Arena, where the page is the same game -- would
 * tell a crawler these are all the same document.
 */
$wr_title = $me . "'s " . (int)$year . ' on Skulliance';
$wr_desc  = wrapped_share_blurb($deck, $year, $me);
/* The blurb is the only part of this that needed the deck, so it is
   kept for the next crawler -- see wr_meta() and the early exit. */
wr_meta_put($user_id, $year, $wr_desc);
$extra_head = wr_meta($me, $year, $wr_link, $wr_desc);
$page_title_override = $wr_title;
/* The deck is a full-screen experience and the install modal lands on
   top of the first slide -- including for a player the nudge has just
   sent here, which is the worst possible first impression of it. */
$hide_pwa_prompt = true;
include 'header.php';
?>
<style>
/*
 * ITS OWN WORLD. Every other page on the platform is a dense dark
 * dashboard; this one is a deck you move through, so it takes the
 * most of the viewport per card. The palette
 * is the platform's, pushed to its loud end -- it is the one page
 * allowed to shout.
 */
/*
 * NO NESTED SCROLLER. This was an inner overflow-y:auto box 88vh tall,
 * and on a phone the touch gesture scrolls whichever container is
 * under the finger -- which was the PAGE, not the deck. Reported as
 * "nothing happens, even scrolling". The document scrolls now and the
 * cards snap against it, so there is only one thing that can move.
 *
 * AND NO NEGATIVE MARGINS. `margin: 0 -14px` was meant to break out of
 * a 14px gutter and instead made the page 28px wider than the phone,
 * which is the horizontal scroll that came with it. Full bleed is done
 * with width, inside a wrapper that clips.
 */
/*
 * THE DECK IS THE VIEWPORT, AND THE PAGE DOES NOT SCROLL.
 *
 * "1 swipe should take you to the next slide, not fight you or show
 * part exposed." That only works if there is exactly ONE scroller and
 * a card is exactly as tall as it. Everything before this had two:
 * the document scrolled, the deck sat inside it under a header, so a
 * card was never quite a screen and the snap point was never quite
 * the top -- which is both the part-exposed card and the fight on the
 * way up.
 *
 * So the deck is fixed to the viewport, it is the only thing that
 * scrolls, and html/body are pinned. A nested scroller was tried
 * before and failed for the opposite reason: it was 88vh inside a
 * page that ALSO scrolled, so the touch went to the page. With the
 * page unable to scroll there is nothing else for it to go to.
 *
 * The site header is covered. That is deliberate for a deck you move
 * through a card at a time, and the burger is position:fixed so the
 * nav is still there.
 */
html.wr-on, html.wr-on body{height:100%;overflow:hidden}
.wr{--ink:#05090f;--panel:#0a1929;--line:#1b3346;--bone:#e8eaed;--dim:#7a9eb0;
  --ochre:#00c8a0;--hot:#e0466b;--gold:#e0b500;
  position:relative;width:100%;max-width:100%;background:var(--ink);color:var(--bone);
  text-align:left;overflow:clip}
.wr *{box-sizing:border-box;max-width:100%}
/* mandatory + scroll-snap-stop:always is the "one swipe, one slide"
   rule: the browser may not skip a card however hard the flick. */
/*
 * THE DECK PAYS THE SAFE-AREA INSETS ITSELF.
 *
 * flexbox.css puts padding-top: env(safe-area-inset-top) on BODY --
 * but position:fixed is laid out against the viewport, not against
 * body's padding box, so this escaped it completely and the first
 * card ran under the status bar. In the installed PWA there is no
 * browser chrome above it, so that is the whole notch. Reported as
 * "top still hidden", in the PWA.
 *
 * Insets on the deck rather than padding on the cards, because the
 * card must stay exactly as tall as the scroller -- that equality is
 * what makes one swipe move exactly one slide. Same answer
 * #burger-icon reaches for the same reason.
 */
html.wr-on .wr-deck{position:fixed;z-index:3;
  /* BELOW THE NAVBAR AND NO WIDER THAN THE CONTAINER.
     .navbar is position:relative at z-index:200, so a deck at z-index 3
     starting at top:0 renders behind it -- and .container caps at
     2000px while a fixed element spans the whole window, so on a
     monitor wider than that the deck was wider than the header too.
     --wr-top is measured from #navbar by the script below, because the
     navbar is a bar on a desktop and a burger on a phone and its
     height is not a number worth hardcoding. */
  /* THE DECK RUNS TO THE PHYSICAL BOTTOM EDGE, and the CARD pays the
     bottom inset as padding. Insetting the deck itself left a band of
     page background under every slide -- the gradient stopped short
     of the screen, which reads as a gutter rather than as a safe
     area. Padding is inside the card's height, so the card is still
     exactly as tall as the scroller and one swipe still moves exactly
     one slide. */
  top:calc(env(safe-area-inset-top, 0px) + var(--wr-top, 0px));
  bottom:0;
  left:env(safe-area-inset-left, 0px);right:env(safe-area-inset-right, 0px);
  /* THE CAP MATCHES .container's, and it is not decoration: without it
     the deck ran wider than the header and sat behind it, which is how
     it was reported. The gutter it leaves on a very wide monitor is
     the header's gutter too. */
  max-width:2000px;margin-inline:auto;
  overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain;
  scroll-snap-type:y mandatory;-webkit-overflow-scrolling:touch;
  scrollbar-width:none;background:var(--ink)}
html.wr-on .wr-deck::-webkit-scrollbar{display:none}
.wr-deck{width:100%;max-width:100%}
/* svh, not vh: a phone's address bar changes vh mid-scroll and the
   snap points move under the finger. */
/* THE FALLBACK FIRST, then the modern unit. These were the other way
   round, so 100vh won and a phone's address bar moved the snap points
   mid-scroll -- the opposite of what svh is for. */
/* TOP-ALIGNED, NOT CENTRED. A card is a full viewport tall and the
   site header sits above the first one, so centring put the opening
   headline about a screen below the fold -- reported as "nothing on
   the initial slide, all black". Reading from near the top also suits
   the tall cards, where a centred heap pushed its own heading off. */
/*
 * OPACITY 1, EXPLICITLY, AND THIS IS THE WHOLE BUG.
 *
 * flexbox.css:1850 is `section { opacity: 0; transition: .9s }` -- a
 * reveal-on-scroll that waits for a script to add `.active` as the
 * element passes #revealPoint. Every card here is a <section>, so all
 * nine inherited it, the script never fired for them, and the deck
 * rendered perfectly at zero opacity: a black page with a working dot
 * rail, which is exactly how it was reported. Scrolling worked the
 * whole time and there was simply nothing to see.
 *
 * Set here rather than renaming the element, because <section> is the
 * right tag and the next person to use one on a bespoke page needs
 * this written down where they will hit it.
 */
/*
 * A CARD FITS THE SCREEN WITH THE HEADER ABOVE IT.
 *
 * At a full 100svh the first card ran past the fold -- the header
 * takes its own slice and the card took the rest plus the header's
 * worth again. 86svh leaves room for the site header on the first
 * card and for the sticky bar on all of them, and still gives each
 * card almost the whole screen.
 */
/* CENTRED, NOT IN THE CORNER. "Everything being in the left corner
   feels diminished where there is not a lot of content to fill the
   rest of the space." It was top-aligned to escape the header pushing
   the first card below the fold; the deck starts below the header now,
   so the card owns its whole area and the content can sit in it. */
/*
 * MOBILE FIRST, AND THAT IS THE WHOLE POINT OF THIS BLOCK.
 *
 * What is written here is the phone. Wider screens are enhancements
 * below, in min-width queries. It was the other way round -- a
 * desktop card with a growing stack of max-width overrides trying to
 * squeeze it onto a phone -- and the cost was a dozen separate vh
 * caps, each one guessed at after a screenshot, each one clipping
 * something in a slightly different place.
 *
 * ONE RULE REPLACES ALL OF THEM: a card is exactly one viewport tall
 * and never scrolls; inside it, text takes the height it needs and
 * the art takes what is left over, divided by .wr-fit into cells
 * nothing can overflow. No component carries a height of its own.
 */
.wr-s{opacity:1;transition:none;min-height:100vh;min-height:100svh;
  position:relative;display:flex;flex-direction:column;
  /* SAFE CENTRE, which is both answers at once. Plain `center` on a
     card taller than the screen pushes the heading off the TOP where
     it can never be recovered; plain flex-start leaves a text-only
     card sitting in the corner of a mostly empty screen -- measured
     at 61% empty on the opening slide. `safe` centres while it fits
     and falls back to the start edge the moment it does not. */
  justify-content:safe center;
  /* The right pad clears the dot rail, which is fixed over the card
     at the screen edge -- content ran right up under it and the
     whole deck read as cramped. */
  padding:clamp(44px,6.5vh,64px) 30px clamp(20px,3vh,32px) 16px;
  padding-bottom:calc(clamp(20px,3vh,32px) + env(safe-area-inset-bottom, 0px));
  gap:14px;overflow:hidden;width:100%;
  /* THE WASH IS THE SECTION'S OWN BACKGROUND. It used to be a ::before
     pinned over the whole card at z-index:-2 and filled with an opaque
     --ink; anything that stops that negative index resolving leaves an
     opaque black rectangle on top of the content, which is exactly how
     this was reported -- "all black except for the scroll nav". A
     background cannot paint over the element it belongs to. */
  background:radial-gradient(120% 90% at 20% 0%,
             var(--wash,rgba(0,200,160,.22)),transparent 62%),var(--ink)}
/* Exactly the scroller's height, so a snap lands on a whole card and
   never a sliver of the next one. */
html.wr-on .wr-s{height:100%;min-height:0;
  scroll-snap-align:start;scroll-snap-stop:always}
/* A SLIDE'S NAME, not a caption. At 10px it read as a footnote above
   the figure -- "itty bitty" on Earned, When you play, Meanwhile and
   the closing card, all of which have no icon to anchor it. */
.wr-k{font-size:12px;letter-spacing:.2em;text-transform:uppercase;color:var(--ochre);
  margin:0 0 10px}

.wr-h{font-family:"Archivo Black",Impact,sans-serif;font-weight:400;text-transform:none;
  font-size:clamp(22px,7vw,38px);line-height:1.02;margin:0 0 12px;color:var(--bone);
  border-bottom:0;padding-bottom:0;letter-spacing:-.01em;text-wrap:balance}
.wr-p{font-size:clamp(13px,1.6vw,16px);line-height:1.6;color:var(--dim);margin:0;max-width:none}
.wr-p b{color:var(--bone)}
/* The one enormous number a card is about. tabular so it does not
   jitter while it counts up. */
.wr-big{font-family:"Archivo Black",Impact,sans-serif;font-weight:400;
  font-size:clamp(46px,15vw,86px);line-height:.86;letter-spacing:-.03em;
  font-variant-numeric:tabular-nums;color:var(--ochre);margin:6px 0 10px;
  text-shadow:0 0 44px rgba(0,200,160,.35)}
.wr-big.hot{color:var(--hot);text-shadow:0 0 44px rgba(224,70,107,.35)}
.wr-big.gold{color:var(--gold);text-shadow:0 0 44px rgba(224,181,0,.3)}
.wr-sub{display:flex;flex-wrap:wrap;gap:8px 18px;margin-top:12px}
.wr-sub div{min-width:0}
.wr-sub b{display:block;font-size:clamp(17px,5vw,24px);font-variant-numeric:tabular-nums;
  line-height:1.1}
.wr-sub span{font-size:9.5px;letter-spacing:.14em;text-transform:uppercase;color:var(--dim)}
/*
 * TWO COLUMNS WHERE THERE IS SOMETHING TO PUT IN THE SECOND.
 *
 * "Everything being in the left corner feels diminished where there is
 * not a lot of content to fill the rest of the space." The figure and
 * its sentence sit left; the art -- traits, Fighters, opponents, NFTs
 * -- fills the rest. Stacks on a phone, where there is only one
 * column anyway.
 */
/* A COLUMN ON A PHONE: the figure takes what it needs, the art takes
   the rest. It becomes two columns at 860px, not the other way
   round. */
.wr-lay{display:flex;flex-direction:column;align-items:stretch;gap:14px;
  width:100%;min-width:0;flex:1 1 auto;min-height:0}
.wr-say{flex:0 0 auto;width:100%;min-width:0}
/* Anything that is not the text block divides the remaining height,
   which is what stops a grid taking only what its tiles need and
   leaving the bottom of the card empty. */
.wr-lay > :not(.wr-say){flex:1 1 auto;min-height:0;min-width:0;overflow:hidden}
/*
 * SIZED TO ITS COLUMN AND TO ITS OWN LENGTH.
 *
 * A long number cannot wrap, so a viewport-relative size overflows the
 * column whenever the figure is long enough -- which is why "28,149"
 * and "9,820,189" ran under the art beside them after a clamp that was
 * tuned against a shorter one. Guessing a smaller clamp only moves the
 * digit count at which it breaks.
 *
 * --n is the rendered character count, set by the counter as it paints
 * (and on load for the figures that do not count), so the type is
 * divided by the width the glyphs actually need. 100cqw is the say
 * column, not the window. The clamp above stays as the value browsers
 * without container queries get.
 */
@supports (container-type: inline-size) {
  .wr-lay .wr-say{container-type:inline-size}
  /* Divided by the character count, so a long figure shrinks rather
     than running out of its column. --n is set by the counter. */
  .wr-lay .wr-big{font-size:min(var(--wr-bigmax,86px),
                                calc(100cqw / (var(--n,4) + .6) * 1.62))}
}

/* ================= 860px and up: two columns ================= */

/* The weekday letters do not fit three months across a phone. */
.wr-mon .dw{display:none}

/* Rare traits, at size and named. */
.wr-show{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:12px;
  align-content:center}
.wr-tr{margin:0;width:clamp(92px,13vw,150px);text-align:center}
.wr-tr img{width:100%;aspect-ratio:1;object-fit:contain;
  filter:drop-shadow(0 5px 14px rgba(0,0,0,.7))}
.wr-tr figcaption b{display:block;font-size:11px;color:var(--bone);line-height:1.3;
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wr-tr figcaption span{display:block;font-size:9px;letter-spacing:.12em;
  text-transform:uppercase;color:var(--dim)}
.wr-tr.t-mythic figcaption span{color:#ff6bd6}
.wr-tr.t-legendary figcaption span{color:var(--gold)}
/* The four Fighter axes. */
.wr-axes{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:14px;
  align-content:center}
/* MATCHED TO .wr-foe, because the two slides sit next to each other and
   the Fighters looked like thumbnails beside them. Flex rather than a
   fixed width so four of them fill the row instead of leaving it. */
.wr-ax{margin:0;flex:1 1 clamp(150px,21%,320px);min-width:0;max-width:360px;
  text-align:center}
.wr-ax .shot{position:relative;width:100%;aspect-ratio:1}
.wr-ax .shot img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain}
.wr-ax figcaption .ax{display:block;font-size:10px;letter-spacing:.14em;
  text-transform:uppercase;color:var(--ochre)}
.wr-ax figcaption b{display:block;font-size:clamp(13px,1.5vw,16px);color:var(--bone);
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wr-ax figcaption span{display:block;font-size:clamp(10px,1.1vw,12px);color:var(--dim)}
/* Arena opponents. */
/* BIGGER, because there was a card's worth of vertical space going
   spare under four small pills. Each opponent is a column: the face
   and chips on top, their Fighter drawn underneath at size. */
.wr-foes{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:12px;align-content:center;
}
/* max-width, because flex-grow on a single item takes the whole row:
   one raid opponent rendered as a thousand-pixel realm backdrop with
   its name pushed off the bottom of the card. */
/* SQUARE CORNERS. The platform does not use rounded rectangles; the
   only radii left in this deck are 50% on avatars and dots, which are
   circles by intent, and the 2-3px the platform's own buttons use. */
.wr-foe{flex:1 1 clamp(170px,19%,250px);min-width:0;max-width:300px;
  display:flex;flex-direction:column;
  gap:10px;align-items:stretch;
  border:1px solid var(--line);border-radius:3px;padding:12px;background:var(--panel2)}
.wr-foe.f-tormentor{border-color:rgba(196,35,72,.55)}
.wr-foe.f-nemesis{border-color:rgba(122,62,216,.55)}
.wr-foe.f-duck{border-color:rgba(224,181,0,.45)}
.wr-foe.f-instigator{border-color:rgba(224,123,31,.5)}
/* STACKED ON A PHONE. Side by side, a 38px avatar and a username and
   a record in a 170px tile is three things fighting for one line, and
   they spilled out of it. */
.wr-foe .who{display:flex;flex-direction:column;gap:6px;align-items:center;
  text-align:center;min-width:0;flex:0 0 auto}
.wr-foe .who > div{min-width:0;max-width:100%}

.wr-foe .av{width:38px;height:38px;min-height:0;border-radius:50%;flex:0 0 auto;
  object-fit:cover;aspect-ratio:1}
.wr-foe .tag{display:block;font-size:8px;letter-spacing:.08em;text-transform:uppercase;
  overflow:hidden;text-overflow:ellipsis;
  color:var(--dim)}
.wr-foe b{display:block;font-size:11.5px;overflow:hidden;text-overflow:ellipsis;
  white-space:nowrap;max-width:14ch}
.wr-foe .rec{font-size:10px;color:var(--dim);font-variant-numeric:tabular-nums}
.wr-foe .their{display:flex;flex-direction:column;gap:4px;align-items:stretch;flex:1 1 auto}
/* BOUNDED BY ITS SHARE OF THE GRID. aspect-ratio:1 on a full-width
   box takes whatever height the column implies, which on a phone was
   taller than the whole tile had -- so the tile overflowed and its
   avatar was clipped off the top. It gives up height to its row
   now, the same as every other picture in a fit grid. */
/* NO aspect-ratio. A square on a full-width box demands a height the
   tile does not have, so it drew over the record line above it. It
   takes the height left in the tile and the picture contains itself
   in whatever shape that is. */
.wr-foe .their .shot{position:relative;width:100%;flex:1 1 auto;min-height:58px;
  margin-inline:auto}
.wr-foe .their .shot img{object-position:center}
.wr-foe .their .shot img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain}
.wr-foe .their .fn{font-size:11px;color:var(--bone);line-height:1.35;text-align:center}
/* Sits on the art, so the attribution travels with the picture. */
.wr-foe .their .shot .cred{position:absolute;left:0;right:0;bottom:0;padding:16px 8px 7px;
  font-size:11px;color:var(--bone);line-height:1.3;text-align:left;
  background:linear-gradient(to top,rgba(5,9,15,.92),transparent)}
.wr-foe .their .shot .cred i{display:block;font-style:normal;font-size:8.5px;
  letter-spacing:.1em;text-transform:uppercase;color:var(--dim)}
/* ON A PHONE THE CAPTION IS JUST THE OWNER. A realm's name under a
   username under a record, over a picture 110px wide, is four things
   in a space for one -- it spilled out of the box and over the art.
   The avatar and the username above already say whose it is. */
@media (max-width:699px){
  .wr-foe .their .shot .cred{display:none}
  .wr-foe .rec{font-size:9px}
  .wr-foe .who{gap:3px}
  /* "YOU RAIDED THEM" above every single tile on a slide headed
     Raids is a line the art does not need. */
  .wr-foe .tag{display:none}
  .wr-foe{padding:7px;gap:4px}
}
.wr-foe .their i{display:block;font-style:normal;font-size:8.5px;letter-spacing:.1em;
  text-transform:uppercase;color:var(--dim)}
.wr-foe b{max-width:none}
/* Bosses taken down. */
/* Portal, split by rarity. */
/* THE ART IS THE POINT, SO IT IS DRAWN AT SIZE. These were 62px at
   most, in a column with several hundred pixels going spare --
   "why so small on portal when you have more real estate?". The
   label sits on the same line as its row so the vertical space pays
   for pictures rather than for headings. */
/* ROWS OF 1fr, so five tiers divide the card rather than running 500px
   past the bottom of it. The art inside shrinks with its row. */
.wr-tiers{flex:1 1 auto;min-width:0;min-height:0;display:grid;
  grid-auto-rows:minmax(0,1fr);gap:clamp(8px,1.4vh,18px);overflow:hidden}
.wr-tier{display:flex;align-items:center;gap:10px;min-width:0;min-height:0;
  overflow:hidden}
.wr-tier .hd{margin:0;flex:0 0 68px;font-size:8.5px;letter-spacing:.1em;
  text-transform:uppercase;color:var(--dim);line-height:1.4}
.wr-tier .hd span{display:block;color:var(--bone);font-size:13px;letter-spacing:0}
.wr-tier.t-mythic .hd{color:#ff6bd6}
.wr-tier.t-legendary .hd{color:var(--gold)}
.wr-tier .row{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:8px}
.wr-tier .row{min-height:0;overflow:hidden;align-content:center}
.wr-tier .row img{width:clamp(34px,11.5vw,64px);height:auto;max-height:100%;
  aspect-ratio:1;object-fit:contain;filter:drop-shadow(0 4px 10px rgba(0,0,0,.65))}
/*
 * THE PORTAL ON A PHONE. Stacking each tier's label above its row --
 * which is what the old rule did -- doubled the height of a card that
 * already holds five tiers, and a slide is exactly one viewport tall
 * with its overflow hidden, so the bottom two tiers were simply gone.
 *
 * So the label stays BESIDE the row and gets narrow, the art comes
 * down to phone size, and the vortex steps aside: it is decoration,
 * and it was taking a third of the screen above the content.
 */

/* Gauntlet opponents: the NFT and whose it is. */
.wr-nfts{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:12px;align-content:center;
}
/* Matched to the boss and axis cards -- the art is why the slide is
   worth scrolling to, and these were thumbnails next to them. */
.wr-nft{margin:0;flex:1 1 clamp(150px,20%,290px);min-width:0;max-width:330px}
/* NO FRAME. A border around every piece turned a hand of art into a
   grid of boxes, and in a fit grid the box is taller than the art
   inside it. The picture is the thing. */
.wr-nft img{width:100%;aspect-ratio:1;object-fit:cover}
.wr-nft figcaption b{display:block;font-size:clamp(10.5px,1.4vw,15px);margin-top:5px;overflow:hidden;
  text-overflow:ellipsis;white-space:nowrap}
.wr-nft figcaption span{display:block;font-size:clamp(10px,1.1vw,12.5px);color:var(--dim)}
.wr-nft .own{display:flex;align-items:center;justify-content:center;gap:5px;
  min-width:0;overflow:hidden}
.wr-nft .own a,.wr-nft .own span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wr-nft .own img{width:20px;height:20px;border-radius:50%;aspect-ratio:auto;border:0}
/*
 * THE SCATTERED TRAIT HEAP IS GONE. It styled an earlier version of
 * the Portal card -- "maybe like a big pile of every trait you sent
 * thru the portal" -- which .wr-tiers replaced when the Portal was
 * split by rarity. Nothing emitted .wr-pile any more, so the rules
 * sat here doing nothing until a NEW .wr-pile was written below them
 * and silently inherited a 46vh clip, a left pad and a -10px image
 * margin that rotated every third picture.
 */
/* Bars: the day's clock and the source split, same component. */
.wr-bars{display:flex;align-items:flex-end;gap:3px;height:clamp(90px,16vh,160px);margin-top:20px}
.wr-bars i{flex:1 1 0;min-width:0;background:linear-gradient(180deg,var(--ochre),rgba(0,200,160,.18));
  border-radius:2px 2px 0 0;min-height:2px}
.wr-bars i.on{background:linear-gradient(180deg,#fff,var(--ochre))}
.wr-rows{margin-top:18px;display:flex;flex-direction:column;gap:9px}
.wr-row{display:flex;align-items:center;gap:12px}
.wr-row .nm{flex:0 0 auto;font-size:12px;width:clamp(96px,16vw,190px);overflow:hidden;
  text-overflow:ellipsis;white-space:nowrap;display:flex;align-items:center;gap:7px}
.wr-row .nm img{width:20px;height:20px;object-fit:contain;flex:0 0 auto}
/* The headline currency, with its icon at size beside the figure. */
.wr-cur{display:flex;align-items:center;gap:clamp(12px,2vw,26px);min-width:0}
.wr-cur .big{width:clamp(56px,8vw,112px);height:clamp(56px,8vw,112px);object-fit:contain;
  flex:0 0 auto;filter:drop-shadow(0 5px 16px rgba(0,0,0,.6))}
.wr-cur > div{min-width:0}
/* Twelve months, one skull per day played. */
/* Twelve months, bounded: rows of 1fr and day cells that take their
   size from the column, so the grid shrinks rather than running off
   the card. */
/* The months are as tall as a month; the grid packs them from the top
   rather than spreading twelve of them over the whole card. */
.wr-cal{display:grid;gap:8px 10px;width:100%;margin-top:14px;min-height:0;
  flex:0 1 auto;overflow:hidden;align-content:start;
  grid-template-columns:repeat(3,minmax(0,1fr));grid-auto-rows:auto}
/*
 * A MONTH IS SIZED BY ITS CELL, NOT BY ITS WIDTH.
 *
 * The day squares took their size from the column -- aspect-ratio:1
 * on a seventh of a 600px column is an 86px square, six rows of which
 * is 516px in a row only 250px tall. So the months were enormous AND
 * cut off at the same time, which is exactly how it looked.
 *
 * A DAY CELL IS SQUARE AND THE MONTH IS CAPPED, which bounds it from
 * the other side: seven cells plus gaps at 210px is a 28px square,
 * and six rows of those is 180px -- small enough to fit whatever row
 * the twelve-month grid hands it, at any width. Capping the month is
 * the only lever that works, because a square cell takes its size
 * from the column and the column is as wide as the screen allows.
 */
.wr-mon{min-width:0;min-height:0;overflow:hidden;display:flex;flex-direction:column;
  justify-content:flex-start;max-width:210px}
.wr-mon .mh{margin:0 0 5px;font-size:9.5px;letter-spacing:.14em;text-transform:uppercase;
  color:var(--ochre)}
/* The weekday letters are grid items too, so the block is 7 wide and
   up to SEVEN rows -- one header plus six weeks. The header sizes
   itself and the weeks divide what is left. */
/* ROWS AT THEIR NATURAL HEIGHT. minmax(0,1fr) made the six week rows
   divide whatever the month's cell happened to be, so the days were
   the right size but flung a hundred pixels apart -- a month that
   read as six unrelated stripes. A week row is as tall as a day. */
.wr-mon .mg{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:2px;
  grid-auto-rows:auto;flex:0 0 auto;min-height:0}
.wr-mon .dw{font-size:7.5px;text-align:center;color:var(--dim);opacity:.6;line-height:1.4;
  flex:0 0 auto}
.wr-mon .dy{aspect-ratio:1;min-width:0;min-height:0;border-radius:2px;
  background:rgba(255,255,255,.05);display:flex;align-items:center;
  justify-content:center}
.wr-mon .dy.pad{background:none}
.wr-mon .dy.on{background:rgba(0,200,160,.14)}
.wr-mon .dy img{width:74%;height:74%;max-width:74%;max-height:74%;
  object-fit:contain;display:block}

/*
 * WHAT USED TO BE HERE: a @media (max-width:700px) block of thirty
 * overrides -- a smaller clamp for every figure, a narrower floor for
 * every tile, and a 48vh cap on eleven panels. Every line of it was a
 * correction to a desktop rule, and every one of the caps clipped
 * something. The base rules above are the phone now, so there is
 * nothing left for it to correct.
 */
.wr-hand{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:10px;align-content:center;
}
.wr-hand .wr-nft{flex:1 1 clamp(130px,16%,230px);max-width:260px}
/* Theme art behind a card, dimmed so the type still reads over it. */
/*
 * THE REALM'S THEME ART, IN THE RIGHT COLUMN.
 *
 * It was a full-bleed background first, which took two goes to get
 * wrong in both directions: at z-index:-1 inside a parent that opens
 * no stacking context it painted behind that parent's opaque
 * background and was invisible; lifted out of that, it was the
 * loudest thing on the deck and put type over a busy painting. Every
 * other slide puts its art in a framed right-hand column, and so does
 * this one now.
 */
.wr-realmart{flex:1 1 auto;min-width:0;display:flex;justify-content:center;
  align-items:center}
.wr-realmart img{max-width:100%;max-height:100%;object-fit:contain;
  border:1px solid var(--line);box-shadow:0 18px 60px rgba(0,0,0,.55)}
.wr-s > .wr-lay,.wr-s > .wr-say{position:relative;z-index:1}
.wr-fac{display:flex;align-items:center;gap:8px;margin:0 0 4px;font-size:13px;
  color:var(--bone)}
.wr-fac img{width:26px;height:26px;object-fit:contain}
.wr-locs{min-width:0}
.wr-loc{display:flex;align-items:center;gap:10px;padding:8px 0;max-width:520px;
  border-bottom:1px solid var(--line)}
.wr-loc b{flex:1 1 auto;min-width:0;font-size:clamp(13px,1.7vw,17px);overflow:hidden;
  text-overflow:ellipsis;white-space:nowrap}
.wr-loc .ty{font-size:9px;letter-spacing:.12em;text-transform:uppercase;color:var(--dim)}
.wr-loc .lv{font-size:12px;color:var(--ochre);font-variant-numeric:tabular-nums}
/*
 * A currency icon on the text baseline beside its figure. NAMED
 * .wr-coin AND NOT .wr-cur: the Earned card already owned .wr-cur as
 * the flex block holding its big icon and figure, so a height:1.15em
 * meant for an inline glyph collapsed that whole block to sixteen
 * pixels and the number sat on top of the chart.
 */
.wr-coin{height:1.15em;width:auto;vertical-align:-.18em;margin-left:.1em}
/* The figure and its icon are one token: left to wrap, the icon drops
   to its own line and the sentence's full stop follows it down. */
.wr-amt{white-space:nowrap}
.wr-sub .wr-coin{height:.8em;vertical-align:baseline}
/* Ground fought over, and the locations inside a realm: icon + name. */
.wr-ground{display:flex;flex-wrap:wrap;gap:10px;margin-top:22px}
.wr-ground div{display:flex;align-items:center;gap:8px;padding:7px 12px 7px 8px;
  border:1px solid var(--line);border-radius:999px;background:rgba(255,255,255,.03);
  font-size:12px;color:var(--bone)}
.wr-ground img{width:22px;height:22px;object-fit:contain;flex:0 0 auto}
.wr-ground span{color:var(--dim);font-variant-numeric:tabular-nums}
.wr-loc .ic{width:24px;height:24px;object-fit:contain;flex:0 0 auto}
/*
 * A BOSS, ITS ART, AND WHAT YOU DID TO IT. One card shape for both
 * boss slides -- DHC's and Monstrocity's -- because they used to be
 * two treatments under the SAME class names, and the second set of
 * rules silently restyled the first slide into something that drew a
 * 64px thumbnail in a 400px card. The art is the reason to look at
 * either slide, so it is the biggest thing on the card.
 */
.wr-bosses{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:16px;
  align-content:center}
.wr-bosses > .wr-k{flex:1 0 100%;margin:0}
.wr-boss{flex:1 1 clamp(170px,22%,320px);min-width:0;max-width:360px;display:flex;
  flex-direction:column;gap:7px;padding:12px;border:1px solid var(--line);
  background:rgba(255,255,255,.03);text-align:center}
.wr-boss .pic{width:100%;aspect-ratio:1;display:flex;align-items:center;
  justify-content:center;overflow:hidden}
.wr-boss .pic img{width:100%;height:100%;object-fit:contain;
  filter:drop-shadow(0 10px 22px rgba(0,0,0,.6))}
.wr-boss b{font-size:clamp(13px,1.5vw,17px);color:var(--bone);line-height:1.3;
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wr-boss .dmg,.wr-boss .x{font-size:clamp(17px,2.4vw,26px);color:var(--hot);
  font-variant-numeric:tabular-nums;line-height:1}
.wr-boss .x{color:var(--ochre)}
.wr-boss .met{font-size:9px;letter-spacing:.12em;text-transform:uppercase;color:var(--dim)}
/*
 * A LADDER OF LEVELS -- Monstrocity's enemies, Crypt Crawl's rooms,
 * Crypt Conquest's kingdoms. Same shape for all three: the art the
 * level is played against, the level number, and how many times it
 * was beaten.
 */
.wr-lad{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:12px;align-content:center;
}
.wr-lad > .wr-k{flex:1 0 100%;margin:0}
.wr-rung{flex:1 1 clamp(120px,14%,190px);min-width:0;max-width:220px;position:relative;
  border:1px solid var(--line);overflow:hidden;
  background:rgba(255,255,255,.03)}
/* CONTAIN, NOT COVER. missions.php crops because it has a lot to fit
   in a list; here every other slide shows square art whole, and a
   cropped one next to them reads as a mistake. */
.wr-rung .art{display:block;width:100%;aspect-ratio:1;object-fit:contain;
  background:rgba(0,0,0,.3)}
.wr-rung.obj .art{object-fit:contain;background:rgba(0,0,0,.35)}
.wr-rung .lv{position:absolute;top:7px;left:7px;font-size:9px;letter-spacing:.1em;
  text-transform:uppercase;color:var(--bone);background:rgba(5,9,15,.78);
  border-radius:999px;padding:3px 8px}
.wr-rung .cap{display:flex;align-items:baseline;justify-content:space-between;gap:8px;
  padding:7px 9px 9px}
.wr-rung .cap b{font-size:11.5px;color:var(--bone);overflow:hidden;
  text-overflow:ellipsis;white-space:nowrap;min-width:0}
.wr-rung .cap span{font-size:12px;color:var(--ochre);font-variant-numeric:tabular-nums;
  flex:0 0 auto}
/* The Portal's own vortex, under the figure. IT DOES NOT SPIN: the
   file is a framed rectangular panel, not a disc, so rotating it turns
   the whole frame on the diagonal rather than turning the vortex. */
/* Decoration, and it takes a third of a phone screen, so it only
   appears once there is room for it. */
.wr-vortex{display:none;margin-top:22px;max-width:min(100%,300px);position:relative}

.wr-vortex img{display:block;width:100%;height:auto}
/*
 * THE CLOSING CARD IS SET ON THE LAUNCHPAD'S BACKDROP.
 *
 * Part of the card's own background stack rather than an <img> behind
 * it -- a child at a negative z-index paints behind its parent's
 * background, which is how the realm art stayed invisible for a day.
 * Order: a dark veil, the card's wash, the photograph, the ink.
 *
 * THE VEIL IS NOT OPTIONAL. This is a busy painting and the card is
 * almost entirely type; without it the goodbye is unreadable over the
 * brightest part of the image.
 */
.wr-close{background:
  linear-gradient(180deg,rgba(5,9,15,.80),rgba(5,9,15,.92) 70%),
  radial-gradient(120% 90% at 20% 0%,var(--wash,rgba(0,200,160,.3)),transparent 62%),
  url(images/launchpad-hero.jpg) center/cover no-repeat,
  var(--ink)}
/*
 * WHAT SHIPPED: a month rail and the thing, one per row.
 *
 * MULTICOL, NOT GRID, and that is the whole point. An auto-fit grid
 * fills ROW first, so a chronological list laid out in three columns
 * reads Apr-Jun-Aug across and then Aug-Sep-Sep on the next line --
 * every column out of order. CSS columns flow down and then across,
 * which is how a list of months is read.
 */
/*
 * A GRID OF COLUMNS, FILLED DOWNWARDS.
 *
 * Multicol kept the reading order right but had no way to guarantee
 * the list FIT -- the last months were simply cut off the bottom on a
 * phone. grid-auto-flow:column with an explicit row count fills down
 * then across exactly as multicol did, and because --r comes from the
 * item count every entry has a row. Rows are 1fr, so they share
 * whatever height the card has left.
 */
.wr-ship{flex:1 1 auto;min-width:0;min-height:0;display:grid;overflow:hidden;
  grid-auto-flow:column;grid-template-rows:repeat(var(--r,9),auto);
  /* CENTRED, not start. Rows have a minimum height of their own now,
     which is what stopped them being sliced -- start was belt and
     braces for that and it left the list pinned to the top of a card
     with nine hundred pixels of nothing under it. */
  grid-auto-columns:minmax(0,1fr);gap:0 16px;align-content:safe center}
/* Rows of a definite height, aligned on their own centre line. They
   were auto-height inside a centred grid with the overflow hidden,
   so a row that did not quite fit was sliced across the middle and
   the half that survived sat against the row above it. */
/*
 * ONE LINE, NEVER SLICED.
 *
 * A fixed row height with the overflow hidden drew the border across
 * the middle of the name, and in a 170px phone column the month and
 * the name were ending up on separate lines inside a box only tall
 * enough for one. The row is as tall as its line now and the name
 * gives up its tail to an ellipsis instead of a second line.
 */
.wr-ship .row{min-width:0;padding:5px 0;align-items:center;flex-wrap:nowrap;gap:8px}
.wr-ship b{flex:1 1 auto;min-width:0;font-size:clamp(11.5px,3.2vw,15px);line-height:1.25;
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wr-ship .mo{flex:0 0 26px;line-height:1.25}
.wr-ship .row{break-inside:avoid}
.wr-ship .row{display:flex;align-items:baseline;gap:12px;padding:7px 0;
  border-bottom:1px solid var(--line)}
.wr-ship .mo{flex:0 0 34px;font-size:9px;letter-spacing:.14em;text-transform:uppercase;
  color:var(--dim)}
.wr-ship b{font-size:clamp(14px,1.8vw,19px);color:var(--bone);min-width:0;
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

/*
 * THE LAUNCHPAD ICON IN FRONT OF A SLIDE'S NAME.
 *
 * SIZED IN PIXELS, NOT IN em. .wr-k is a 10px uppercase eyebrow, so
 * 1.9em of it was a 19px icon -- too small to make out what the
 * picture even was, which is the whole reason it is there.
 *
 * :has() rather than a class on fourteen headings, and the platform
 * already uses it (see #mcm-plinth in missions-claim-modal.php). The
 * inline-block fallback below is what a browser without :has() gets,
 * and it is the same icon slightly worse aligned -- not a hole, which
 * is the thing that matters when the file may not have been uploaded
 * yet.
 */
.wr-gi{height:clamp(56px,7vw,96px);width:auto;vertical-align:middle;
  margin-right:10px;
  filter:drop-shadow(0 4px 14px rgba(0,0,0,.65))}
/*
 * ABOVE THE NAME, NOT BESIDE IT.
 *
 * Beside it, the icon could only be as tall as a line of 10px
 * uppercase type would tolerate, which is how it ended up unreadable
 * twice -- first at 19px, then at 38. Stacked, its size is bounded by
 * the column rather than by the eyebrow, so it can be the thing you
 * recognise the game by before you have read a word.
 */
/* WITH AN ICON ABOVE IT, THE EYEBROW IS THE GAME'S NAME, and at the
   10px every other eyebrow uses it read as a caption under a very
   large picture. Bigger, and spaced to match. */
.wr-k:has(.wr-gi){display:flex;flex-direction:column;align-items:flex-start;gap:8px;
  line-height:1.1;font-size:13px;letter-spacing:.18em}

.wr-k:has(.wr-gi) .wr-gi{margin-right:0;flex:0 0 auto}

/* A game's own art, filling the right-hand column. */
.wr-art{flex:1 1 auto;min-width:0;display:flex;justify-content:center;align-items:center}
.wr-art img{max-width:100%;max-height:100%;object-fit:contain;
  border:1px solid var(--line);box-shadow:0 18px 60px rgba(0,0,0,.55)}
/*
 * A GRID THAT SHRINKS TO FIT, because images must never be cut off.
 *
 * Every art grid here used to be a wrapping flex row with a minimum
 * tile width, plus a max-height that hid whatever did not fit -- so a
 * player with twelve bosses or twenty-eight Monstrocity levels had
 * rows sliced in half, and the fix each time was another breakpoint
 * guessing at a smaller minimum.
 *
 * This is the general answer. The column count comes from the tile
 * count (wr_cols), the rows are minmax(0,1fr) inside a box of definite
 * height, and every picture is object-fit:contain in the cell it is
 * given. Forty tiles make forty small pictures rather than twelve big
 * ones and a cliff. Nothing is clipped, nothing bleeds, and there is
 * no minimum width left to be wrong about.
 */
.wr-fit{display:grid;gap:clamp(6px,1vw,14px);min-width:0;min-height:0;
  grid-template-columns:repeat(var(--c,4),minmax(0,1fr));
  /* AUTO ROWS, CENTRED BLOCK. 1fr rows divide the whole card between
     them, so two rows of shrink-wrapped tiles sat at the top and
     bottom with a chasm in the middle -- and a heading above them
     was left stranded at the very top. Content-height rows sit
     together and the group centres as one. */
  /* SAFE centre, for the same reason the cards use it: a grid whose
     rows do not fit is clipped at BOTH ends by a plain centre, which
     took the top off the first row -- the half-avatars on Raids. */
  /*
   * ROWS OF 1fr AND THE PICTURE FILLS ITS ROW -- the only rule that
   * holds at every width. Both failures either side of it are worth
   * writing down. Rows of 1fr with a tile that SHRINK-WRAPS leaves a
   * chasm between two rows, because the row is taller than the tile.
   * Auto rows with the picture bounded by its share of the grid
   * fixes that and depends on 100cqh -- and wherever
   * container-type:size does not resolve a definite height, that
   * calc goes NEGATIVE, every image collapses to nothing and the
   * whole deck lands on top of itself. Which is what it did on a
   * phone.
   */
  grid-auto-rows:minmax(0,1fr);align-content:stretch;justify-items:stretch;
  flex:1 1 auto;height:100%;max-height:100%;overflow:hidden}
/* CENTRED IN ITS CELL, and the picture capped.
   Rows are 1fr of the whole card, so with only three or four tiles a
   cell is enormous: left to fill it the art blew up and the caption
   was pushed to the far bottom edge, orphaned from the thing it
   names. The cell still shrinks when there are forty -- that is the
   point of 1fr -- it just will not grow past a sensible size. */
/*
 * THE CELL IS 1fr, THE TILE IS NOT.
 *
 * Without align-self the tile stretched to fill its row, and a tile
 * with a border and a background is then a very tall box with its
 * picture marooned in the middle of it -- reported on Arena, DHC
 * Bosses, Crypt Conquest and Raids, all four of which draw a bordered
 * card. Shrink-wrapped and centred in the row instead: the rows still
 * divide the card, so the art still scales, but the box is only as
 * tall as what is in it.
 */
/*
 * STRETCH, NOT CENTRE, ACROSS. align-items:center made every child
 * shrink-wrap, and several of these tiles hold a box that is
 * width:100% of its parent -- an opponent's realm art, a Fighter's
 * layer stack. width:100% of a shrink-wrapped parent is a circular
 * definition and resolves to ZERO, so those boxes measured 0x0 and
 * the caption that sits on them fell back onto the text underneath.
 * Measured on the Raids card: .their and .shot both 0 wide.
 *
 * Centring is text-align's job here; the cross axis has to stretch.
 */
.wr-fit > *{min-width:0;min-height:0;margin:0;display:flex;flex-direction:column;
  justify-content:safe center;align-items:stretch;text-align:center;gap:5px;
  align-self:stretch;height:auto;max-height:100%}
/* A heading inside one spans it and keeps its OWN height. Without
   the grid-template-rows:auto it was handed a minmax(0,1fr) row like
   any tile -- a label floating a whole tile-height above the grid it
   belongs to. grid-template-rows sizes the first row; grid-auto-rows
   still sizes the rest. */
.wr-fit:has(> .wr-k){grid-template-rows:auto}
/* align-self:end AND no bottom margin: the heading was a label with
   the grid's whole row-gap plus its own 14px under it, which read as
   text thrown at the top of the slide rather than as a caption for
   what follows. */
.wr-fit > .wr-k{grid-column:1 / -1;display:block;height:auto;align-self:end;
  margin:0;justify-self:start}
/* A FLOOR UNDER THE PICTURE. The caption, the figure and the little
   uppercase line are all flex:0 0 auto, so in a short row they take
   what they need and the picture -- the only flexible thing left --
   is squeezed to a speck. It was about twenty pixels on the
   Monstrocity bosses. It keeps 58px whatever the text wants. */
.wr-fit .pic,.wr-fit figure > img,.wr-fit > img{flex:1 1 auto;width:100%;
  min-height:58px}
/* It fills whatever its row gives it. No cap, because the row IS the
   cap: a fraction of a card that is itself one viewport tall. */
.wr-fit img{width:100%;height:100%;object-fit:contain;min-height:0;flex:1 1 auto}
/* A caption never takes height from the picture it belongs to. */
.wr-fit figcaption,.wr-fit .cap,.wr-fit b,.wr-fit span{flex:0 0 auto;min-height:0;
  text-align:center;max-width:100%}
/*
 * ON A PHONE A DENSE GRID DROPS ITS CAPTIONS.
 *
 * Twenty-eight Monstrocity levels across a 390px screen leaves each
 * tile about 70px: a name is then three letters and an ellipsis,
 * which tells the reader nothing and costs the picture a third of
 * its height. Past twelve tiles the words go and the art gets the
 * room -- the count is already on the tile's own badge.
 */
@media (max-width:699px){
  .wr-fit[style*="--c:5"] figcaption,.wr-fit[style*="--c:6"] figcaption,
  .wr-fit[style*="--c:7"] figcaption,
  .wr-fit[style*="--c:5"] .cap,.wr-fit[style*="--c:6"] .cap,
  .wr-fit[style*="--c:7"] .cap{display:none}
  /* AND THE BADGE GOES WITH THEM. "Lv 17 - Leader" is pinned over the
     top-left of the art, and on a tile a seventh of a phone wide it
     covers the whole picture. The ladder is in level order, so the
     number is the one thing the slide can afford to lose. */
  .wr-fit[style*="--c:4"] .lv,.wr-fit[style*="--c:5"] .lv,
  .wr-fit[style*="--c:6"] .lv,.wr-fit[style*="--c:7"] .lv{display:none}
}
/* One block per game, on the Traits from games slide. */
/* Nineteen games at a fixed 230px minimum is a column 2,200px long on
   a phone -- measured. Columns come from the count like every other
   art grid, rows are 1fr of the card, and each block's own art row
   shrinks inside the cell it gets. */
/*
 * TWO COLUMNS ON A PHONE, WHATEVER --c SAYS.
 *
 * --c is a square-ish count for the grid's shape, which at eighteen
 * games is five across -- and five columns of a 390px screen is
 * seventy pixels, in which "Monstrocity" is "M..." and "Crypt Crawl"
 * is "Cry...". A row of single letters beside a number is not a
 * list of games. Two columns, and the names are names.
 */
.wr-games{flex:1 1 auto;min-width:0;min-height:0;display:grid;
  grid-template-columns:repeat(2,minmax(0,1fr));
  grid-auto-rows:minmax(0,1fr);gap:10px 16px;overflow:hidden}
@media (min-width:700px){
  .wr-games{grid-template-columns:repeat(var(--c,2),minmax(0,1fr))}
}
.wr-games .g{min-width:0;min-height:0;display:flex;flex-direction:column;overflow:hidden}
.wr-games .g .row{flex:1 1 auto;min-height:0;overflow:hidden;align-content:flex-start}
.wr-games .row img{height:auto;max-height:100%;aspect-ratio:1}
.wr-games .hd{display:flex;align-items:baseline;gap:10px;margin:0 0 7px;
  border-bottom:1px solid var(--line);padding-bottom:5px}
.wr-games .hd b{flex:1 1 auto;min-width:0;font-size:12px;color:var(--bone);
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wr-games .hd span{font-size:14px;color:var(--ochre);font-variant-numeric:tabular-nums}
.wr-games .row{display:flex;flex-wrap:wrap;gap:6px}
.wr-games .row img{width:clamp(38px,4.6vw,58px);height:clamp(38px,4.6vw,58px);
  object-fit:contain;filter:drop-shadow(0 3px 8px rgba(0,0,0,.6))}
/* Replies, in the player's own words. */
.wr-said{margin-top:0;display:flex;flex-direction:column;gap:10px;min-height:0;
  overflow:hidden;justify-content:center}
.wr-said blockquote{margin:0;padding:10px 14px;border-left:2px solid var(--ochre);
  background:rgba(255,255,255,.03);
  font-size:clamp(12px,1.4vw,15px);line-height:1.5;color:var(--bone)}
.wr-said cite{display:block;margin-top:5px;font-style:normal;font-size:9px;
  letter-spacing:.12em;text-transform:uppercase;color:var(--dim)}
/* The daily chest, opened, with what it paid beside it. */
.wr-chest{flex:1 1 auto;min-width:0;display:flex;justify-content:center;align-items:center;
  position:relative}
/*
 * COMPOSED THE WAY THE CLAIM ITSELF COMPOSES IT -- see .mcm-chest in
 * missions-claim-modal.php, which is the reference for this.
 *
 * THE LAYERS SHARE ONE BOX. Both files are the same artwork at the
 * same size, pre-aligned, so the glow is inset:0 over the chest with
 * object-fit:contain and nothing else. The first cut blew it up to
 * 136% on a negative inset and screen-blended it, which slid the
 * flames off the opening and painted them across the lid.
 *
 * AND THE PULSE IS OPACITY ONLY, 1 to .82. Scaling the glow moves
 * light that is drawn to sit in a particular place; the modal does not
 * scale it at rest either.
 */
.wr-chest .box{position:relative;width:min(100%,420px);max-height:100%;aspect-ratio:210 / 217}
.wr-chest img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;
  pointer-events:none}
.wr-chest .glow{animation:wr-breathe 3.6s ease-in-out infinite}
@keyframes wr-breathe{0%,100%{opacity:1}50%{opacity:.82}}
@media (prefers-reduced-motion: reduce){.wr-chest .glow{animation:none}}
.wr-pts{display:flex;flex-direction:column;gap:2px;margin-top:20px;max-width:560px}
.wr-pt{display:flex;align-items:center;gap:12px;padding:9px 0;
  border-bottom:1px solid var(--line)}
.wr-pt img{width:28px;height:28px;object-fit:contain;flex:0 0 auto}
.wr-pt b{flex:1 1 auto;min-width:0;font-size:clamp(13px,1.7vw,17px);color:var(--bone);
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wr-pt .amt{font-size:clamp(14px,1.9vw,19px);color:var(--jade);
  font-variant-numeric:tabular-nums}
.wr-pt.top .amt{color:var(--ochre)}
.wr-cart{flex:1 1 auto;min-width:0;display:flex;flex-wrap:wrap;gap:16px;
  justify-content:center;align-items:center}
.wr-cart figure{margin:0;flex:1 1 clamp(150px,26%,300px);min-width:0;max-width:330px;
  min-height:0;max-height:100%;display:flex;flex-direction:column;gap:8px}
/* The cartridge is portrait where the two covers are not, so without
   a height bound of its own it ran past the bottom of the card. */
.wr-cart figure.cart{flex:1 1 clamp(120px,22%,240px)}
.wr-cart figcaption{font-size:9px;letter-spacing:.14em;text-transform:uppercase;
  color:var(--dim);text-align:center}
/* The cartridge is a tall object, not a flat cover, so it is not
   boxed the way the two covers are. */
.wr-cart figure.cart img{border:0;box-shadow:none;background:none}
/* flex:1 1 auto with min-height:0, so the picture gives up height to
   fit its figure rather than being cut off below the caption. */
.wr-cart img{width:100%;flex:1 1 auto;min-height:0;max-height:100%;object-fit:contain;
  filter:drop-shadow(0 14px 38px rgba(0,0,0,.7))}
.wr-row .tr{flex:1 1 auto;height:9px;background:rgba(255,255,255,.07);border-radius:2px;overflow:hidden}
.wr-row .tr i{display:block;height:100%;background:var(--ochre);border-radius:2px}
.wr-row .vl{flex:0 0 auto;font-size:12px;color:var(--dim);font-variant-numeric:tabular-nums;
  min-width:58px;text-align:right}
.wr-hero{display:flex;flex-wrap:wrap;gap:22px;align-items:center;margin-top:12px}
.wr-hero .shot{position:relative;width:clamp(140px,24vw,250px);aspect-ratio:1;flex:0 0 auto}
.wr-hero .shot img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain}
.wr-av{width:52px;height:52px;border-radius:50%;border:2px solid var(--ochre);display:block}
/* Chrome: the rail of dots, the audio toggle, the share. */
.wr-dots{position:fixed;top:50%;transform:translateY(-50%);z-index:7;
  right:calc(var(--wr-gut) + env(safe-area-inset-right, 0px) + 8px);
  display:flex;flex-direction:column;gap:7px;pointer-events:auto}

.wr-dots b{width:7px;height:7px;border-radius:50%;background:rgba(255,255,255,.22);
  display:block;cursor:pointer;border:0;padding:0}
.wr-dots b.on{background:var(--ochre);transform:scale(1.4)}
/*
 * THE CONTROLS ARE ICONS, TOP RIGHT.
 *
 * They were a full-width bar pinned to the bottom, which spent a strip
 * of every card on three things you touch once. Sound, share and the
 * year sit in the corner now and the card gets its whole area back.
 */
/*
 * PINNED TO THE CONTAINER'S EDGE, NOT THE WINDOW'S.
 *
 * These are position:fixed, so they are laid out against the viewport
 * -- and .container caps at 2000px and centres. On a monitor wider
 * than that the icons sat out in the margin beyond the header, which
 * is the same mistake the deck itself made.
 *
 * --wr-gut is the distance from the window edge to the container
 * edge: zero while the window is narrower than the cap, and half the
 * overflow once it is wider. No wrapper element needed.
 */
/*
 * ON :root, NOT ON .wr.
 *
 * The icon rail is reparented to <body> so nothing can clip it, and
 * the moment it left .wr it stopped inheriting this -- var(--wr-gut)
 * resolved to nothing, the whole calc() for `right` became invalid,
 * and the rail fell back to its static position on the LEFT of the
 * page. A variable two fixed rails depend on belongs above both of
 * them.
 */
:root{--wr-gut:calc(50% - min(1000px, 50vw))}
/* ABOVE THE BURGER (99), not below it. --wr-burger keeps the two from
   touching, but when that measurement was wrong the rail went under
   the menu button and the controls were reported missing. Losing an
   argument with the burger should cost an overlap, never the only way
   to mute the track or change the year. */
/*
 * BASE IS THE PHONE: in the row WITH the burger, immediately left of
 * it. Below it the rail hung into the content and read as part of the
 * slide rather than as chrome.
 *
 * 50px IS A CONSTANT, NOT A MEASUREMENT. flexbox.css sizes
 * #burger-icon at exactly 50x39, fixed to the safe-area top and
 * right, and that box is the whole reason --wr-burger existed --
 * measured on every load, wrong every time, and the failure mode was
 * the controls disappearing. A number from the stylesheet that owns
 * the button cannot drift the way a measurement of an image that has
 * not loaded yet can. The +8 is the gap between them; the +2 on top
 * centres a 34px control against the 39px button.
 */
.wr-top{position:fixed;z-index:120;
  top:calc(env(safe-area-inset-top, 0px) + 2px);
  right:calc(env(safe-area-inset-right, 0px) + 58px);
  display:flex;gap:5px;align-items:center}

/*
 * ON A PHONE THEY SIT UNDER THE BURGER, still top right.
 *
 * The burger owns the top-right corner under 700px -- position:fixed
 * at the safe-area top and right, 50x39 -- and this rail tried to sit
 * BESIDE it by measuring its width into --wr-burger. That measurement
 * has been wrong every time and the symptom is always the same: no
 * way to mute the track, change the year or share.
 *
 * Underneath it, there is no width to negotiate. 62px clears a 39px
 * button and its inset with room to spare, and it is a constant
 * rather than a measurement precisely because the measurement is what
 * kept failing.
 */

.wr-ic{display:inline-flex;align-items:center;justify-content:center;
  width:34px;height:34px;padding:0;border-radius:50%;cursor:pointer;
  border:1px solid var(--line);background:rgba(5,9,15,.62);color:var(--bone);
  font:inherit;font-size:14px;line-height:1;text-decoration:none;
  -webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px)}
.wr-ic.on{border-color:var(--ochre);color:var(--ochre)}
@media (hover:hover){.wr-ic:hover{border-color:var(--ochre);color:var(--ochre)}}
/* The year is a select dressed as one of the icons: a native control,
   because a custom one here would be a menu nobody can reach by
   keyboard for the sake of matching three circles. */
.wr-yr{height:36px;border-radius:18px;padding:0 10px;cursor:pointer;
  border:1px solid var(--line);background:rgba(5,9,15,.62);color:var(--bone);
  font:inherit;font-size:12px;-webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px)}
a.wr-btn,button.wr-btn{display:inline-flex;align-items:center;gap:7px;width:auto;
  background:var(--ochre);color:#07111d;border:0;border-radius:3px;padding:10px 18px;
  font-size:12.5px;font-weight:700;letter-spacing:.03em;text-decoration:none;cursor:pointer;
  font-family:inherit;text-align:center}
button.wr-btn.ghost,a.wr-btn.ghost{background:rgba(255,255,255,.08);color:var(--bone);
  border:1px solid var(--line)}
@media (hover:hover){a.wr-btn:hover,button.wr-btn:hover{background:#2de0bd;color:#07111d}
  button.wr-btn.ghost:hover,a.wr-btn.ghost:hover{background:rgba(255,255,255,.16);color:var(--bone)}}
.wr-yr{background:rgba(255,255,255,.06);color:var(--bone);border:1px solid var(--line);
  border-radius:3px;padding:9px 12px;font:inherit;font-size:12.5px}
.wr-hint{font-size:10.5px;letter-spacing:.1em;text-transform:uppercase;color:var(--dim)}

/*
 * NO SCROLL SNAP.
 *
 * It was on the root, at `proximity`, and the first card's snap point
 * sits below the site header -- so scrolling up to see the header put
 * the nearest snap point behind you and the page pulled you straight
 * back down. Reported as "scrolling up to see pops you back down
 * automatically", which is snap working exactly as specified and
 * being wrong for this page.
 *
 * The deck reads fine as tall full-bleed sections. Smooth scrolling
 * stays, because the dot rail and the arrow keys use it.
 */
html.wr-on{scroll-behavior:smooth}
/* NOT `body{overflow-x:clip}`. overflow on one axis computes the other
   to auto, so that rule made body a scroll container and took the
   document snap with it -- the same trap that was just removed from
   .wr. The .wr wrapper clips on both axes and contains everything. */
@media (prefers-reduced-motion:reduce){
  html.wr-on{scroll-behavior:auto}
}


/* ==================================================================
 * WIDER SCREENS -- EVERY min-width BLOCK, AND THEY LIVE AT THE END.
 *
 * They were interleaved with the base rules, and a base rule declared
 * AFTER an enhancement beats it: same specificity, later wins. Nine
 * selectors were being silently reverted that way -- which is why the
 * calendar kept its three giant phone columns on a 2000px monitor
 * however many times the desktop rule was corrected, and why several
 * other "the fix did not apply" reports were true.
 *
 * Anything that enhances a wider screen goes below this line.
 * ================================================================== */
@media (min-width:860px){.wr-k{font-size:14px;margin:0 0 12px}}
@media (min-width:860px){
  .wr-s{padding:clamp(60px,9vh,96px) clamp(40px,5vw,64px) clamp(34px,6vh,64px)
            clamp(24px,5vw,64px);
    padding-bottom:calc(clamp(34px,6vh,64px) + env(safe-area-inset-bottom, 0px))}
  .wr-lay{flex-direction:row;align-items:stretch;gap:clamp(20px,4vw,56px)}
  /* The text block stops being full width and centres itself against
     the art beside it. */
  .wr-say{flex:0 1 clamp(260px,32%,460px);width:auto;align-self:center}
  .wr-big{font-size:clamp(64px,19vw,190px)}
  .wr-lay .wr-big{--wr-bigmax:116px;font-size:clamp(44px,8.4vw,116px)}
  .wr-h{font-size:clamp(28px,6vw,58px)}
  .wr-sub{gap:10px 26px;margin-top:18px}
  .wr-sub b{font-size:clamp(20px,3.4vw,30px)}
  .wr-gi{height:clamp(56px,7vw,96px)}
  .wr-ship{gap:0 26px;grid-template-rows:repeat(var(--rw,6),auto)}
  .wr-ship .mo{flex:0 0 34px}
  /* The Portal's tiers and the calendar get the room they have. */
  .wr-tier{gap:14px}
  .wr-tier .hd{flex:0 0 clamp(76px,9vw,116px);font-size:10px;letter-spacing:.14em}
  .wr-tier .hd span{font-size:15px}
  /* HEIGHT-DRIVEN on a wide screen. Five tiers each own a fifth of
     the card, and the art was taking a fixed 104px of a row three
     times that -- "really tiny... they don't have to be". */
  .wr-tier .row img{width:auto;height:100%;max-height:150px;max-width:150px}
  .wr-tier .row{gap:10px}
  .wr-cal{gap:clamp(10px,1.6vw,20px);
    grid-template-columns:repeat(auto-fit,minmax(clamp(132px,13vw,190px),1fr))}
  .wr-ic{width:36px;height:36px}
  .wr-dots{gap:7px}
}
@media (min-width:520px){.wr-mon .dw{display:block}}
@media (min-width:860px){
  .wr-foe .who{flex-direction:row;gap:9px;text-align:left;flex:1 1 auto}
}
@media (min-width:860px){.wr-vortex{display:block}}
@media (min-width:860px){.wr-k:has(.wr-gi){font-size:15px;gap:10px}}
@media (min-width:700px){
  /* No burger up here -- the nav is a bar -- so the rail sits in the
     corner proper, inside the container's own gutter. */
  .wr-top{top:calc(env(safe-area-inset-top, 0px) + var(--wr-top, 0px) + 10px);
    right:calc(var(--wr-gut) + env(safe-area-inset-right, 0px) + 10px);gap:6px}
}
</style>

<?php /*
 * OUTSIDE .wr, AND THAT IS THE WHOLE FIX.
 *
 * .wr is overflow:clip and -- because the deck inside it is
 * position:fixed and out of flow -- it is ZERO PIXELS TALL. Chrome
 * lets a fixed descendant escape that; WebKit clips it. So on every
 * iPhone these three controls were drawn into a zero-height clip
 * rectangle and simply were not on the page, while desktop Chrome
 * showed them perfectly and every theory about z-index, about the
 * burger, and about which corner they sat in was tested against a
 * browser that did not have the bug.
 *
 * The dot rail never had the problem because it lives inside
 * .wr-deck, which is itself fixed and therefore its own containing
 * block. A sibling of .wr has no clipping ancestor at all.
 */ ?>
<?php /* Over the deck, not inside a card: one set of controls for all
         of them, and nothing scrolls away. */ ?>
<div class="wr-top" id="wr-top">
	<button type="button" class="wr-ic" id="wr-sound" aria-pressed="false"
	        aria-label="Sound" title="Sound">&#9654;</button>
	<?php echo shareOnXButton($shareBody, $wr_link, 'wr-ic', '', '𝕏'); ?>
	<?php if (count($years) > 1): ?>
	<select class="wr-yr" id="wr-year" aria-label="Year">
	<?php foreach ($years as $y): ?>
		<option value="<?php echo (int)$y; ?>"<?php
			echo $y === $year ? ' selected' : ''; ?>><?php echo (int)$y; ?></option>
	<?php endforeach; ?>
	</select>
	<?php endif; ?>
</div>
<div class="wr">
<div class="wr-deck" id="wr-deck">

	<?php /* ---------------------------------------------------- open */ ?>
	<?php /* ?first=1 is set by the nudge, and only by it: this line is
	         for the one visit the player did not choose to make. */ ?>
	<?php $wr_first = isset($_GET['first']) && $wr_is_me; ?>
	<section class="wr-s" style="--wash:rgba(0,200,160,.26)">
		<?php if ($open): ?>
			<?php $av = ($open['discord_id'] && $open['avatar'])
				? avatar_url($open['discord_id'], $open['avatar']) : 'icons/skull.png'; ?>
			<img class="wr-av" src="<?php echo htmlspecialchars($av); ?>" alt=""
			     onerror="this.remove()">
		<?php endif; ?>
		<p class="wr-k" style="margin-top:14px"><?php echo (int)$year; ?> on Skulliance</p>
		<h2 class="wr-h"><?php echo htmlspecialchars($me); ?>,<br>here is your year.</h2>
		<?php if ($open && $open['days'] > 0): ?>
			<p class="wr-p">You turned up on <b><?php echo number_format($open['days']); ?></b>
			   separate days.</p>
		<?php endif; ?>
		<?php if ($wr_first): ?>
		<?php /* They did not come here, they were brought. Say why once,
		         and say where it lives from now on. */ ?>
		<p class="wr-p" style="margin-top:18px">Your <?php echo (int)$year; ?> on
		   Skulliance, put together from everything you did. It is yours to keep -
		   find it again under <b>Stats &rsaquo; Yearly Recap</b>.</p>
		<?php endif; ?>
		<p class="wr-hint" style="margin-top:28px">Scroll &darr;</p>
	</section>

	<?php /* --------------------------------------------- the calendar */ ?>
	<?php if ($open && !empty($open['seen'])): ?>
	<section class="wr-s" style="--wash:rgba(0,200,160,.2)">
		<p class="wr-k">Every day you turned up</p>
		<h2 class="wr-h" style="font-size:clamp(20px,3vw,32px)"><?php
			echo number_format($open['days']); ?> days of <?php
			echo (int)date('L', mktime(0,0,0,1,1,$year)) ? 366 : 365; ?>.</h2>
		<?php
		/*
		 * TWELVE GRIDS, ONE SKULL PER DAY PLAYED.
		 *
		 * Built from the date list rather than from a count, so the card
		 * shows the SHAPE of the year -- the weeks somebody was away read
		 * as plainly as the ones they were not.
		 *
		 * Each month starts on its real weekday: a grid that ignored that
		 * would put the skulls on the wrong days, which is the one thing
		 * a calendar has to get right.
		 */
		$skull = '/staking/pwa/skulliance-logo-icon.png';
		?>
		<div class="wr-cal">
		<?php for ($m = 1; $m <= 12; $m++):
			$first1 = mktime(0, 0, 0, $m, 1, $year);
			$dim    = (int)date('t', $first1);
			/* 0 = Monday, to match the Mon-first header below. */
			$lead   = ((int)date('N', $first1)) - 1; ?>
			<div class="wr-mon">
				<p class="mh"><?php echo date('M', $first1); ?></p>
				<div class="mg">
					<?php foreach (array('M','T','W','T','F','S','S') as $dow): ?>
						<span class="dw"><?php echo $dow; ?></span>
					<?php endforeach; ?>
					<?php for ($i = 0; $i < $lead; $i++): ?><span class="dy pad"></span><?php endfor; ?>
					<?php for ($d = 1; $d <= $dim; $d++):
						$key = sprintf('%04d-%02d-%02d', $year, $m, $d);
						$on  = isset($open['seen'][$key]); ?>
						<span class="dy<?php echo $on ? ' on' : ''; ?>"
						      title="<?php echo htmlspecialchars(date('j M', mktime(0,0,0,$m,$d,$year))); ?>">
							<?php if ($on): ?><img loading="lazy" alt="" src="<?php
								echo htmlspecialchars($skull); ?>" onerror="this.remove()"><?php endif; ?>
						</span>
					<?php endfor; ?>
				</div>
			</div>
		<?php endfor; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /*
	 * THE ORDER IS THE STORY, and these blocks render in file order --
	 * wrapped_collectors() only decides what gets BUILT. Five acts:
	 *
	 *   1. the Collection -- traits earned, Fighters built, the Portal,
	 *      and where those traits came from
	 *   2. what you did with them -- Arena, Bosses, Gauntlets
	 *   3. the arcade -- everything with a score
	 *   4. your realm -- the place, what defends it, what attacks it
	 *   5. the ledger -- missions out, the daily claim, the total, the clock
	 *
	 * Before this, Earned sat in the middle of the DHC run, the daily
	 * claim between raids and missions, and the realm itself AFTER the
	 * two cards that are about it.
	 */ ?>
	<?php /* ------------------------------------------ 1. the Collection */ ?>
	<?php if ($co = wr_card($deck, 'collection')): ?>
	<?php /* WHAT YOU HOLD, not what you got this year: `nfts` records
	         the holding, never when it was acquired, so there is no
	         honest way to scope this to a year. */ ?>
	<section class="wr-s" style="--wash:rgba(122,62,216,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('My NFTs'); ?>Your collection</p>
			<div class="wr-big" data-count="<?php echo (int)$co['top']['n']; ?>">0</div>
			<h2 class="wr-h" style="font-size:clamp(20px,3.4vw,38px);margin-top:10px">
				<?php echo htmlspecialchars((string)$co['top']['name']); ?></h2>
			<?php if (!empty($co['top']['project'])): ?>
			<p class="wr-fac">
				<?php if ($co['top']['icon'] !== ''): ?>
				<img loading="lazy" alt="" onerror="this.remove()"
				     src="<?php echo htmlspecialchars((string)$co['top']['icon']); ?>">
				<?php endif; ?>
				<?php echo htmlspecialchars((string)$co['top']['project']); ?></p>
			<?php endif; ?>
			<p class="wr-p" style="margin-top:12px">your deepest collection, out of
			   <b><?php echo number_format((int)$co['held']); ?></b> NFTs you hold.</p>
			<?php if (count($co['rows']) > 1): ?>
			<div class="wr-pts">
			<?php foreach (array_slice($co['rows'], 0, 6) as $i => $cr): ?>
				<div class="wr-pt<?php echo $i === 0 ? ' top' : ''; ?>">
					<?php if ($cr['icon'] !== ''): ?>
					<img loading="lazy" alt="" onerror="this.remove()"
					     src="<?php echo htmlspecialchars((string)$cr['icon']); ?>">
					<?php endif; ?>
					<b><?php echo htmlspecialchars((string)$cr['name']); ?></b>
					<span class="amt"><?php echo number_format($cr['n']); ?></span>
				</div>
			<?php endforeach; ?>
			</div>
			<?php endif; ?>
		</div>
		<?php if (!empty($co['faces'])): ?>
		<div class="wr-hand wr-fit" style="<?php echo wr_grid(count($co['faces']), 2, 5); ?>">
		<?php foreach ($co['faces'] as $fc): ?>
			<figure class="wr-nft">
				<img loading="lazy" alt="" onerror="this.closest('figure').remove()"
				     src="<?php echo htmlspecialchars($fc['img']); ?>">
				<?php if ($fc['name'] !== ''): ?>
				<figcaption><b><?php echo htmlspecialchars($fc['name']); ?></b></figcaption>
				<?php endif; ?>
			</figure>
		<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($t = wr_card($deck, 'traits')): ?>
	<section class="wr-s" style="--wash:rgba(224,181,0,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<?php /* The Fighters tile's icon: a trait is a DHC Fighters
			         thing, and the Launchpad has no tile of its own for
			         traits. Shared with the Fighters slide on purpose --
			         the two are one subject. */ ?>
			<p class="wr-k"><?php echo wr_ico('DHC Fighters'); ?>Traits earned</p>
			<div class="wr-big gold" data-count="<?php echo (int)$t['total']; ?>">0</div>
			<?php $rare = 0;
			      foreach (array('mythic','legendary') as $tk)
			        $rare += (int)($t['by_tier'][$tk] ?? 0); ?>
			<p class="wr-p"><?php echo $rare > 0
				? 'Of those, <b>' . number_format($rare) . '</b> were legendary or better.'
				: 'Every one of them earned by playing.'; ?></p>
		</div>
		<?php /* The rare ones at size, named -- a heap of commons says you
		         played a lot, the mythics say what you got for it. */ ?>
		<div class="wr-show wr-fit" style="<?php echo wr_grid(count($t['showcase']), 2, 5); ?>">
		<?php foreach ($t['showcase'] as $pc):
		        $src = wr_art($ART, (string)$pc['category'], (string)$pc['slug'], 250);
		        if ($src === '') continue; ?>
			<figure class="wr-tr t-<?php echo htmlspecialchars($pc['tier']); ?>">
				<img loading="lazy" alt="" src="<?php echo htmlspecialchars($src); ?>"
				     onerror="this.closest('figure').remove()">
				<figcaption>
					<b><?php echo htmlspecialchars($pc['name']); ?></b>
					<span><?php echo htmlspecialchars($pc['tier']); ?><?php
						echo (int)$pc['n'] > 1 ? ' &times;' . (int)$pc['n'] : ''; ?></span>
				</figcaption>
			</figure>
		<?php endforeach; ?>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php /* --------------------------------------------- where from */ ?>
	<?php if ($t && !empty($t['by_source'])): ?>
	<section class="wr-s" style="--wash:rgba(0,200,160,.18)">
		<p class="wr-k">Where they came from</p>
		<?php $top = array_slice($t['by_source'], 0, 7, true);
		      $max = max($top) ?: 1;
		      $topKey = array_key_first($top);
		      $g = function_exists('dhcf_game') ? dhcf_game((string)$topKey) : null; ?>
		<h2 class="wr-h"><?php echo htmlspecialchars($g && !empty($g['label'])
			? $g['label'] : ucfirst((string)$topKey)); ?> paid you the most traits.</h2>
		<?php /* "Paid you most" read as points or currency -- the platform
		         pays both, and this card counts neither. Say which. */ ?>
		<div class="wr-rows">
		<?php foreach ($top as $src => $n):
		        $gg = function_exists('dhcf_game') ? dhcf_game((string)$src) : null;
		        $lbl = $gg && !empty($gg['label']) ? $gg['label'] : ucfirst((string)$src); ?>
			<div class="wr-row">
				<span class="nm"><?php echo htmlspecialchars($lbl); ?></span>
				<span class="tr"><i style="width:<?php echo round($n / $max * 100, 1); ?>%"></i></span>
				<span class="vl"><?php echo number_format($n); ?></span>
			</div>
		<?php endforeach; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* ------------------------------------------------ fighters */ ?>
	<?php if ($f = wr_card($deck, 'fighters')): ?>
	<section class="wr-s" style="--wash:rgba(122,62,216,.22)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('DHC Fighters'); ?>DHC Fighters</p>
			<div class="wr-big" data-count="<?php echo (int)$f['built']; ?>">0</div>
			<p class="wr-p">assembled this year.</p>
			<?php /* The four axes the Collection ranks on, from the traits.
			         Performance was tried and skewed: a Fighter with few
			         battles reads "100% survived" and one took two axes off
			         a handful of fights. */ ?>
			<p class="wr-p" style="margin-top:10px">Ranked the way the Collection ranks
			   them, from what their traits are worth.</p>
		</div>
		<div class="wr-axes wr-fit" style="<?php echo wr_grid(count($f['axes']), 2, 4); ?>">
		<?php foreach ($f['axes'] as $ax): ?>
			<figure class="wr-ax">
				<?php echo wr_fighter($ART, $ax['fighter']); ?>
				<figcaption>
					<span class="ax"><?php echo htmlspecialchars($ax['label']); ?></span>
					<b><?php echo htmlspecialchars(wr_fname($ax['fighter'])); ?></b>
					<span><?php echo number_format($ax['value']); ?>
						<?php echo htmlspecialchars($ax['unit']); ?></span>
				</figcaption>
			</figure>
		<?php endforeach; ?>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php /* ------------------------------------------------- the Portal */ ?>
	<?php if ($pt = wr_card($deck, 'portal')): ?>
	<section class="wr-s" style="--wash:rgba(122,62,216,.24)">
		<div class="wr-lay">
		<div class="wr-say">
			<?php /* The Portal's own vortex, the art the machine is drawn
			         with on dhcportal.php. The left column was a number
			         and a line of text over several hundred empty pixels. */ ?>
			<p class="wr-k">The Portal</p>
			<div class="wr-big" data-count="<?php echo (int)$pt['total']; ?>">0</div>
			<p class="wr-p">traits it handed back, rarest first.</p>
			<div class="wr-vortex">
				<img loading="lazy" alt="" onerror="this.closest('div').remove()"
				     src="images/portal/vortex.webp">
			</div>
		</div>
		<div class="wr-tiers">
		<?php foreach ($pt['tiers'] as $tier => $grp): ?>
			<div class="wr-tier t-<?php echo htmlspecialchars($tier); ?>">
				<p class="hd"><?php echo htmlspecialchars(ucfirst($tier)); ?>
					<span>&times;<?php echo (int)$grp['n']; ?></span></p>
				<div class="row">
				<?php $cap = 0; foreach ($grp['pieces'] as $pc):
				        if ($cap++ >= 10) break;
				        $src = wr_art($ART, (string)$pc['category'], (string)$pc['slug'], 250);
				        if ($src === '') continue; ?>
					<img loading="lazy" alt="" title="<?php echo htmlspecialchars($pc['name']); ?>"
					     src="<?php echo htmlspecialchars($src); ?>" onerror="this.remove()">
				<?php endforeach; ?>
				</div>
			</div>
		<?php endforeach; ?>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php /* ------------------------------------------ traits from games */ ?>
	<?php /*
	 * TOGETHER, NOT ONE PER CARD. Each game's drops were drawn as a
	 * strip on that game's own slide, which read as clutter under
	 * content that was about something else: "maybe they should be
	 * separated. Traits from games. Then games themselves."
	 *
	 * wrapped_card_drops() asks the LEDGER rather than a hand-written
	 * card-to-game map, so every source that paid is here -- Skull
	 * Swap, the Drop Ship themes, Infiltration and the daily streak
	 * included, which the map left out. Every slide after this one is
	 * about the game rather than about what it paid.
	 */ ?>
	<?php if ($dr = wr_card($deck, 'drops')): ?>
	<section class="wr-s" style="--wash:rgba(224,123,31,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k">Traits from games</p>
			<div class="wr-big gold" data-count="<?php echo (int)$dr['total']; ?>">0</div>
			<p class="wr-p">traits the games paid you, across
			   <b><?php echo count($dr['games']); ?></b> of them. Biggest payer first.</p>
		</div>
		<div class="wr-games" style="<?php echo wr_grid(count($dr['games']), 2, 5); ?>">
		<?php foreach ($dr['games'] as $dp): ?>
			<div class="g">
				<p class="hd"><b><?php echo htmlspecialchars((string)$dp['label']); ?></b>
					<span><?php echo number_format((int)$dp['total']); ?></span></p>
				<div class="row">
				<?php $c = 0; foreach ($dp['pieces'] as $pc):
				        if ($c >= 6) break;
				        $u = wr_art($ART, (string)$pc['category'], (string)$pc['slug'], 250);
				        if ($u === '') continue; $c++; ?>
					<img loading="lazy" alt="" onerror="this.remove()"
					     title="<?php echo htmlspecialchars((string)$pc['name']); ?>"
					     src="<?php echo htmlspecialchars($u); ?>">
				<?php endforeach; ?>
				</div>
			</div>
		<?php endforeach; ?>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php /* --------------------------------------- 2. what you did with it */ ?>
	<?php if ($a = wr_card($deck, 'arena')): ?>
	<section class="wr-s" style="--wash:rgba(224,70,107,.22)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('DHC Arena'); ?>DHC Arena</p>
			<div class="wr-big hot" data-count="<?php echo (int)$a['wins']; ?>">0</div>
			<p class="wr-p">wins, from <b><?php echo number_format($a['sent']); ?></b>
			   Crews sent, and <b><?php echo number_format($a['held']); ?></b> defences held.</p>
			<?php if ($a['chain'] > 0): ?>
			<p class="wr-p">Best chain <b>&times;<?php echo (int)$a['chain']; ?></b>.</p>
			<?php endif; ?>
		</div>
		<?php if (!empty($a['foes'])): ?>
		<?php /* The people, with their deadliest by record -- which is the
		         Fighter you would actually meet, not their prettiest. */ ?>
		<div class="wr-foes wr-fit" style="<?php echo wr_grid(count($a['foes']), 2, 4); ?>">
		<?php foreach ($a['foes'] as $fo): ?>
			<div class="wr-foe f-<?php echo htmlspecialchars($fo['key']); ?>">
				<div class="who">
					<img class="av" loading="lazy" alt=""
					     src="<?php echo htmlspecialchars(wr_av($fo['discord_id'], $fo['avatar'])); ?>"
					     onerror="this.remove()">
					<div>
						<?php /* Escaped ONCE, per tag. Escaping the joined string
						         as well turned the separator into &amp;middot;
						         and printed "&MIDDOT" between the two chips. */ ?>
						<span class="tag"><?php echo implode(' &middot; ',
							array_map('htmlspecialchars', $fo['tags'])); ?></span>
						<b><?php echo htmlspecialchars($fo['username']); ?></b>
						<span class="rec"><?php echo (int)$fo['my_wins']; ?>&ndash;<?php
							echo (int)$fo['their_wins']; ?>
							over <?php echo (int)$fo['battles']; ?></span>
					</div>
				</div>
				<?php if (!empty($fo['fighter'])): ?>
				<div class="their">
					<?php echo wr_fighter($ART, $fo['fighter'], 1000); ?>
					<span class="fn"><?php echo htmlspecialchars(wr_fname($fo['fighter'])); ?>
						<i>their deadliest</i></span>
				</div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* -------------------------------------------------- bosses */ ?>
	<?php if ($b = wr_card($deck, 'bosses')): ?>
	<section class="wr-s" style="--wash:rgba(0,168,130,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('DHC Bosses'); ?>DHC Bosses</p>
			<div class="wr-big" data-count="<?php echo (int)$b['dealt']; ?>">0</div>
			<p class="wr-p">damage dealt, over <b><?php echo number_format($b['runs']); ?></b>
			   Crews<?php echo $b['wave'] > 0
				? ', reaching wave <b>' . number_format($b['wave']) . '</b>' : ''; ?>.</p>
		</div>
		<?php if (!empty($b['bosses'])): ?>
		<div class="wr-bosses wr-fit" style="<?php echo wr_grid(count($b['bosses'])); ?>">
			<p class="wr-k">Taken down</p>
			<?php foreach ($b['bosses'] as $bo):
			        /* No art, no card -- a bordered blank says nothing. */
			        if ($bo['art'] === '') continue; ?>
			<div class="wr-boss">
				<div class="pic"><img loading="lazy" alt=""
				     onerror="this.closest('.wr-boss').remove()"
				     src="<?php echo htmlspecialchars($bo['art']); ?>"></div>
				<b><?php echo htmlspecialchars($bo['name']); ?></b>
				<span class="x">&times;<?php echo (int)$bo['n']; ?></span>
				<span class="met">taken down</span>
			</div>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* ----------------------------------------------- gauntlets */ ?>
	<?php if ($gn = wr_card($deck, 'gauntlets')): ?>
	<section class="wr-s" style="--wash:rgba(224,123,31,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Gauntlets'); ?>Gauntlets</p>
			<div class="wr-big gold" data-count="<?php echo (int)$gn['wins']; ?>">0</div>
			<p class="wr-p">fights won, out of
			   <b><?php echo number_format($gn['fights']); ?></b>.</p>
		</div>
		<?php if (!empty($gn['foes'])): ?>
		<?php /* The actual cards you fought, and whose they are -- a
		         Gauntlet opponent is somebody else's NFT standing in. */ ?>
		<div class="wr-nfts wr-fit" style="<?php echo wr_grid(count($gn['foes']), 2, 5); ?>">
			<p class="wr-k" style="flex:1 1 100%;margin:0 0 4px">Who you kept meeting</p>
			<?php foreach ($gn['foes'] as $fo): ?>
			<figure class="wr-nft">
				<?php /* DROP THE WHOLE FIGURE, not just the image. Removing the
				         img alone left a bordered empty box among the cards,
				         which reads as a missing opponent rather than as a
				         missing picture. */ ?>
				<img loading="lazy" alt="" src="<?php echo htmlspecialchars($fo['img']); ?>"
				     onerror="this.closest('figure').remove()">
				<figcaption>
					<b><?php echo htmlspecialchars($fo['nft_name'] !== ''
						? $fo['nft_name'] : ('#' . $fo['nft_id'])); ?></b>
					<?php if ($fo['username'] !== ''): ?>
					<span class="own">
						<img loading="lazy" alt=""
						     src="<?php echo htmlspecialchars(wr_av($fo['discord_id'], $fo['avatar'])); ?>"
						     onerror="this.remove()">
						<?php echo htmlspecialchars($fo['username']); ?></span>
					<?php endif; ?>
					<span>&times;<?php echo (int)$fo['n']; ?></span>
				</figcaption>
			</figure>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* ------------------------------------------------ 3. the arcade */ ?>
	<?php /* One card each, and only when the player actually played it.
	         Somebody who never opened Obscura should not scroll past a
	         zero to reach the rest of their year. */ ?>

	<?php if ($mo = wr_card($deck, 'monstrocity')): ?>
	<section class="wr-s" style="--wash:rgba(0,200,160,.2)">
		<div class="wr-lay">
		<div class="wr-say">
		<p class="wr-k"><?php echo wr_ico('Monstrocity'); ?>Monstrocity</p>
		<div class="wr-big" data-count="<?php echo (int)$mo['best']; ?>">0</div>
		<?php /* `attempts` is the run count; a row is a reward cycle, and
		         the two were being reported as the same thing. */ ?>
		<p class="wr-p">your best score, over
		   <b><?php echo number_format(max($mo['runs'], $mo['cycles'])); ?></b> runs<?php
			echo $mo['level'] > 0 ? ', reaching level <b>' . (int)$mo['level'] . '</b>' : ''; ?>.
		   <?php /* Monstrocity pays monthly leaderboard placements, and a
		            transaction records the currency but never the game --
		            so no per-run CARBON exists to put here. */ ?>
		   Rewarded on the monthly leaderboard.</p>
		</div>
		<?php if (!empty($mo['ladder'])): ?>
		<?php /* The ladder is fixed: level N is always the Nth entry in
		         the roster both the game and the asset endpoint read, and
		         a cycle that reached level N beat everything under it. */ ?>
		<div class="wr-lad wr-fit" style="<?php echo wr_grid(count($mo['ladder'])); ?>">
			<p class="wr-k">Everyone you went through</p>
			<?php foreach ($mo['ladder'] as $rg): ?>
			<div class="wr-rung obj">
				<img class="art" loading="lazy" alt=""
				     onerror="this.closest('.wr-rung').remove()"
				     src="<?php echo htmlspecialchars($rg['art']); ?>">
				<span class="lv">Lv <?php echo (int)$rg['level']; ?><?php
					echo $rg['tier'] === 'leader' ? ' &middot; Leader' : ''; ?></span>
				<span class="cap"><b><?php echo htmlspecialchars($rg['name']); ?></b>
					<span>&times;<?php echo number_format($rg['n']); ?></span></span>
			</div>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($mb = wr_card($deck, 'mboss')): ?>
	<?php /* "We should have a slide for monstrocity bosses, damage
	         inflicted and boss images." All three come off `encounters`
	         joined to `bosses` -- the rows distributeBounties() pays
	         against. */ ?>
	<section class="wr-s" style="--wash:rgba(224,70,107,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Boss Battles'); ?>Monstrocity bosses</p>
			<div class="wr-big hot" data-count="<?php echo (int)$mb['damage']; ?>">0</div>
			<p class="wr-p">damage inflicted, across
			   <b><?php echo number_format($mb['fights']); ?></b>
			   encounter<?php echo $mb['fights'] === 1 ? '' : 's'; ?> with
			   <b><?php echo number_format(count($mb['bosses'])); ?></b>
			   boss<?php echo count($mb['bosses']) === 1 ? '' : 'es'; ?>.</p>
			<?php $hard = $mb['bosses'][0]; ?>
			<div class="wr-sub">
				<div><b><?php echo htmlspecialchars((string)$hard['name']); ?></b>
				    <span>Took the most from you</span></div>
				<?php if ($hard['best'] > 0): ?>
				<div><b><?php echo number_format($hard['best']); ?></b>
				    <span>Your biggest single hit</span></div>
				<?php endif; ?>
			</div>
		</div>
		<div class="wr-bosses wr-fit" style="<?php echo wr_grid(count($mb['bosses'])); ?>">
		<?php foreach ($mb['bosses'] as $bs):
		        if ($bs['art'] === '') continue; ?>
			<div class="wr-boss">
				<div class="pic"><img loading="lazy" alt=""
				     onerror="this.closest('.wr-boss').remove()"
				     src="<?php echo htmlspecialchars($bs['art']); ?>"></div>
				<b><?php echo htmlspecialchars((string)$bs['name']); ?></b>
				<span class="dmg"><?php echo number_format($bs['dmg']); ?></span>
				<span class="met">damage &middot;
					<?php echo number_format($bs['fights']); ?> fought</span>
			</div>
		<?php endforeach; ?>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($sw = wr_card($deck, 'swap')): ?>
	<?php /* Skull Swap, the GAME. What it paid in traits is on the
	         Traits from games slide with every other source. The
	         backdrop is the board's own, the file skullswap.php
	         paints behind the game. */ ?>
	<section class="wr-s" style="--wash:rgba(224,181,0,.18)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Skull Swap'); ?>Skull Swap</p>
			<div class="wr-big gold" data-count="<?php echo (int)$sw['best']; ?>">0</div>
			<p class="wr-p">your best score, over
			   <b><?php echo number_format($sw['plays']); ?></b> swaps.</p>
		</div>
		<div class="wr-art">
			<img loading="lazy" alt="" onerror="this.closest('div').remove()"
			     src="images/skullswap-bg.webp">
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php foreach (array('cryptcrawl', 'cryptconquest') as $ck):
	        $cc = null;
	        foreach ($deck as $d)
	          if ($d['card'] === 'crypt' && $d['game'] === $ck . 's') { $cc = $d; break; }
	        if (!$cc) continue; ?>
	<section class="wr-s" style="--wash:rgba(224,70,107,.18)">
		<div class="wr-lay">
		<div class="wr-say">
		<p class="wr-k"><?php echo wr_ico((string)$cc['label'])
			. htmlspecialchars((string)$cc['label']); ?></p>
		<div class="wr-big hot" data-count="<?php echo (int)$cc['runs']; ?>">0</div>
		<?php /* The full stop is INSIDE the last clause, not appended after
		         it: appended, it followed the currency icon onto its own
		         line and sat alone under the sentence. */ ?>
		<p class="wr-p">runs<?php echo $cc['wins'] > 0
			? ', <b>' . number_format($cc['wins']) . '</b> of them cleared' : ''; ?><?php
			echo $cc['carbon'] > 0
			? ', for ' . wr_cur('CARBON', $cc['carbon']) . ' CARBON.' : '.'; ?></p>
		<?php if ($cc['best'] > 0): ?>
		<p class="wr-p" style="margin-top:10px">Deepest run:
		   <b><?php echo number_format($cc['best']); ?></b>.</p>
		<?php endif; ?>
		</div>
		<?php if (!empty($cc['levels'])): ?>
		<?php /* Each depth draws the backdrop the game itself paints behind
		         it -- cryptcrawlRoomThemeFile() and
		         cryptconquestKingdomThemeFile(), both under images/themes. */ ?>
		<div class="wr-lad wr-fit" style="<?php echo wr_grid(count($cc['levels'])); ?>">
			<p class="wr-k">How deep you got, and how often</p>
			<?php foreach ($cc['levels'] as $lv): ?>
			<?php /* A band, because consecutive depths share a backdrop. */
			      $word = $cc['game'] === 'cryptcrawls' ? 'Room' : 'Kingdom';
			      $span = ((int)$lv['to'] > (int)$lv['level'])
			            ? $word . 's ' . (int)$lv['level'] . '-' . (int)$lv['to']
			            : $word . ' ' . (int)$lv['level']; ?>
			<div class="wr-rung">
				<img class="art" loading="lazy" alt=""
				     onerror="this.closest('.wr-rung').remove()"
				     src="<?php echo htmlspecialchars($lv['art']); ?>">
				<span class="cap"><b><?php echo htmlspecialchars($span); ?></b>
					<span>&times;<?php echo number_format($lv['n']); ?></span></span>
			</div>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endforeach; ?>

	<?php if ($rc = wr_card($deck, 'racer')): ?>
	<section class="wr-s" style="--wash:rgba(224,181,0,.18)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Skull Racer'); ?>Skull Racer</p>
			<div class="wr-big gold"><?php echo $rc['best_lap'] > 0
				? wr_time($rc['best_lap']) : number_format($rc['runs']); ?></div>
			<p class="wr-p"><?php echo $rc['best_lap'] > 0
				? 'your fastest lap' : 'races run'; ?>, over
			   <b><?php echo number_format($rc['runs']); ?></b> races<?php
				echo $rc['laps'] > 0
				? ' and <b>' . number_format($rc['laps']) . '</b> laps' : ''; ?>.</p>
			<div class="wr-sub">
				<?php if ($rc['best_race'] > 0): ?>
				<div><b><?php echo wr_time($rc['best_race']); ?></b>
				    <span>Fastest race</span></div>
				<?php endif; ?>
				<?php if ($rc['carbon'] > 0): ?>
				<div><?php echo wr_cur('CARBON', $rc['carbon']); ?><span>Carbon earned</span></div>
				<?php endif; ?>
			</div>
		</div>
		<?php /* THE BOX, BOTH SIDES, AND THE CARTRIDGE. All three ship
		         with the game and skullracergame.php already shows the
		         covers off; the card had only the cartridge, which is
		         the smallest of the three pieces of art. Each removes
		         itself if it does not load, so a missing file costs one
		         panel rather than the row. */ ?>
		<div class="wr-cart">
			<figure><img loading="lazy" alt="Skull Racer box art, front cover"
			     onerror="this.closest('figure').remove()"
			     src="/staking/racing/images/skullracer.jpg">
				<figcaption>Front</figcaption></figure>
			<figure><img loading="lazy" alt="Skull Racer box art, back cover"
			     onerror="this.closest('figure').remove()"
			     src="/staking/racing/images/backcover.jpg">
				<figcaption>Back</figcaption></figure>
			<figure class="cart"><img loading="lazy" alt="Skull Racer cartridge"
			     onerror="this.closest('figure').remove()"
			     src="/staking/racing/images/front-cartridge.png">
				<figcaption>Cartridge</figcaption></figure>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($ob = wr_card($deck, 'obscura')): ?>
	<section class="wr-s" style="--wash:rgba(0,168,130,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Obscura'); ?>Obscura</p>
			<div class="wr-big" data-count="<?php echo (int)$ob['solves']; ?>">0</div>
			<?php /* COLLECTIONS, not NFTs, and not the player's own. The
			         game crops a random piece out of the whole catalogue
			         and asks which collection it came from. */ ?>
			<p class="wr-p">crops placed to the right collection<?php
				echo $ob['streak'] > 0
				? ', on a best streak of <b>' . number_format($ob['streak']) . '</b>' : ''; ?>.</p>
			<p class="wr-p" style="margin-top:10px">Obscura crops a piece out of the whole
			   catalogue and asks which collection it came from.</p>
		</div>
		<?php if (!empty($ob['collections'])): ?>
		<?php /* The catalogue, not the wallet. WHICH collections this
		         player actually named correctly is not recorded --
		         obscura_runs holds the current puzzle and clears
		         seen_collections when a run ends. */ ?>
		<div class="wr-hand wr-fit" style="<?php echo wr_grid(count($ob['collections']), 2, 5); ?>">
		<p class="wr-k" style="margin:0">Collections in the deck</p>
		<?php foreach ($ob['collections'] as $cl): ?>
			<figure class="wr-nft">
				<img loading="lazy" alt="" onerror="this.closest('figure').remove()"
				     src="<?php echo htmlspecialchars($cl['img']); ?>">
				<figcaption><b><?php echo htmlspecialchars($cl['name']); ?></b>
					<span><?php echo htmlspecialchars($cl['project']); ?></span></figcaption>
			</figure>
		<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* -------------------------------------------------- 4. your realm */ ?>
	<?php if ($rl = wr_card($deck, 'realms')): ?>
	<?php foreach ($rl['realms'] as $rm): ?>
	<section class="wr-s" style="--wash:rgba(0,200,160,.18)">
		<?php /* BESIDE THE FIGURE, NOT BEHIND THE WHOLE CARD. Full bleed
		         at a third opacity was still the loudest thing on the
		         deck -- "a full background feels too much compared to
		         how other slides look" -- and it put dark type over a
		         busy painting. It sits in the right column now, framed,
		         exactly like the racer cartridge and the Portal vortex. */ ?>
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Realms'); ?>Realms</p>
			<h2 class="wr-h"><?php echo htmlspecialchars((string)$rm['name']); ?></h2>
			<?php if (!empty($rm['faction'])): ?>
			<p class="wr-fac">
				<?php if ($rm['icon'] !== ''): ?>
				<img loading="lazy" alt="" onerror="this.remove()"
				     src="<?php echo htmlspecialchars($rm['icon']); ?>">
				<?php endif; ?>
				<?php echo htmlspecialchars((string)$rm['faction']); ?></p>
			<?php endif; ?>
			<div class="wr-sub">
				<div><b><?php echo number_format(count($rm['locations'])); ?></b>
				    <span>Locations</span></div>
				<?php if ($rm['defense'] > 0): ?>
				<div><b><?php echo number_format($rm['defense']); ?></b><span>Defense</span></div>
				<?php endif; ?>
				<?php if ($rm['offense'] > 0): ?>
				<div><b><?php echo number_format($rm['offense']); ?></b><span>Offense</span></div>
				<?php endif; ?>
			</div>
			<?php if (!empty($rm['locations'])): ?>
		<div class="wr-locs">
			<p class="wr-k" style="margin:22px 0 8px">Strongest ground</p>
			<?php foreach (array_slice($rm['locations'], 0, 6) as $lo): ?>
			<div class="wr-loc">
				<?php /* icons/locations/<name>.png, the same art realms.php
				         builds its own location icons from. */ ?>
				<img class="ic" loading="lazy" alt=""
				     onerror="this.src='icons/skull.png'"
				     src="<?php echo htmlspecialchars((string)$lo['icon']); ?>">
				<?php /* `locations`.name is stored lowercase; it is a place
				         name on the page. */ ?>
				<b><?php echo htmlspecialchars(ucwords((string)$lo['name'])); ?></b>
				<span class="ty"><?php echo htmlspecialchars((string)$lo['type']); ?></span>
				<span class="lv">Lv <?php echo (int)$lo['level']; ?></span>
			</div>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
		<?php if ($rm['theme_img'] !== ''): ?>
		<div class="wr-realmart">
			<img loading="lazy" alt="" onerror="this.closest('div').remove()"
			     src="<?php echo htmlspecialchars($rm['theme_img']); ?>">
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endforeach; ?>
	<?php endif; ?>

	<?php if ($gu = wr_card($deck, 'guardians')): ?>
	<section class="wr-s" style="--wash:rgba(0,200,160,.22)">
		<p class="wr-k"><?php echo wr_ico('Realm Guardians'); ?>Realm Guardians</p>
		<div class="wr-big" data-count="<?php echo (int)$gu['wave']; ?>">0</div>
		<p class="wr-p">the furthest wave you held, over
		   <b><?php echo number_format($gu['runs']); ?></b> defences.</p>
	</section>
	<?php endif; ?>

	<?php if ($rd = wr_card($deck, 'raids')): ?>
	<?php /* "Against whom, where? How successful?" -- all three were in
	         the table and none of them were on the card. */ ?>
	<section class="wr-s" style="--wash:rgba(224,70,107,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<?php /* The Launchpad has no Raids tile, and raids ARE realms
			         -- same icon, so the two slides read as one subject. */ ?>
			<p class="wr-k"><?php echo wr_ico('Realms'); ?>Raids</p>
			<div class="wr-big hot" data-count="<?php echo (int)$rd['sent']['n']; ?>">0</div>
			<p class="wr-p">raids sent<?php echo $rd['took']['n'] > 0
				? ', and <b>' . number_format($rd['took']['n'])
				  . '</b> taken on the chin' : ''; ?>.</p>
			<div class="wr-sub">
				<?php if ($rd['sent']['won'] > 0): ?>
				<div><b><?php echo number_format($rd['sent']['won']); ?></b>
				    <span>Realms you took</span></div>
				<?php endif; ?>
				<?php if ($rd['sent']['lost'] > 0): ?>
				<div><b><?php echo number_format($rd['sent']['lost']); ?></b>
				    <span>Repelled</span></div>
				<?php endif; ?>
				<?php if ($rd['took']['lost'] > 0): ?>
				<div><b><?php echo number_format($rd['took']['lost']); ?></b>
				    <span>You held off</span></div>
				<?php endif; ?>
				<?php $tot = $rd['sent']['won'] + $rd['sent']['lost'];
				      if ($tot > 0): ?>
				<div><b><?php echo round($rd['sent']['won'] / $tot * 100); ?>%</b>
				    <span>Strike rate</span></div>
				<?php endif; ?>
			</div>
			<?php if (!empty($rd['ground'])): ?>
			<?php /* "What do these numbers mean?" -- they were a bare
			         count on a bare icon. A row in raids_locations is one
			         LEVEL, so the figure is levels knocked off that kind
			         of location, and the heading now says so. */ ?>
			<p class="wr-k" style="margin:20px 0 0">Levels you knocked off them</p>
			<div class="wr-ground">
			<?php foreach ($rd['ground'] as $gr): ?>
				<div><img loading="lazy" alt=""
				          onerror="this.src='icons/skull.png'"
				          src="<?php echo htmlspecialchars($gr['icon']); ?>"><?php
					echo htmlspecialchars(ucwords((string)$gr['name'])); ?>
					<span><?php echo number_format($gr['n']); ?> lv</span></div>
			<?php endforeach; ?>
			</div>
			<?php endif; ?>
		</div>
		<?php if (!empty($rd['foes'])): ?>
		<div class="wr-foes wr-fit" style="<?php echo wr_grid(count($rd['foes']), 2, 3); ?>">
		<?php foreach ($rd['foes'] as $fo): ?>
			<div class="wr-foe">
				<div class="who">
					<img class="av" loading="lazy" alt=""
					     onerror="this.src='icons/skull.png'"
					     src="<?php echo htmlspecialchars(wr_av($fo['discord_id'],
					                                            $fo['avatar'])); ?>">
					<div style="min-width:0">
						<span class="tag"><?php echo $fo['hit'] >= $fo['back']
							? 'You raided them' : 'They raided you'; ?></span>
						<b><?php echo htmlspecialchars($fo['username']); ?></b>
						<span class="rec"><?php
							$bits = array();
							if ($fo['hit'] > 0)  $bits[] = $fo['hit'] . ' sent';
							if ($fo['back'] > 0) $bits[] = $fo['back'] . ' back';
							echo htmlspecialchars(implode(' / ', $bits)); ?></span>
					</div>
				</div>
				<?php if ($fo['realm'] !== '' && $fo['theme_img'] !== ''): ?>
				<?php /* THE ART IS ATTRIBUTED ON THE ART. The realm name used
				         to sit in a caption under it -- "that's not my
				         current theme, so whose is it?" -- which is correct
				         as long as the caption is visible, and it was pushed
				         off the card the moment a lone opponent grew to the
				         full row. A label over the image cannot be
				         separated from it. */ ?>
				<div class="their">
					<div class="shot"><img loading="lazy" alt=""
					     onerror="this.closest('.their').remove()"
					     style="object-fit:cover"
					     src="<?php echo htmlspecialchars($fo['theme_img']); ?>">
						<span class="cred"><i><?php
							echo htmlspecialchars($fo['username']); ?>&rsquo;s realm</i>
							<?php echo htmlspecialchars($fo['realm']); ?></span>
					</div>
				</div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* --------------------------------------------------- 5. the ledger */ ?>
	<?php if ($ms = wr_card($deck, 'missions')): ?>
	<?php /* "We don't have a missions slide for missions proper." There
	         was a trait-source card for what missions PAID and nothing
	         for the missions themselves. */ ?>
	<section class="wr-s" style="--wash:rgba(0,168,130,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Missions'); ?>Missions</p>
			<div class="wr-big" data-count="<?php echo (int)$ms['runs']; ?>">0</div>
			<p class="wr-p">missions sent<?php echo $ms['done'] > 0
				? ', <b>' . number_format($ms['done']) . '</b> of them completed' : ''; ?><?php
				echo $ms['level'] > 0
				? ', up to a level <b>' . (int)$ms['level'] . '</b> quest' : ''; ?>.</p>
		</div>
		<?php if (!empty($ms['quests'])): ?>
		<?php /* THE QUESTS, WITH THEIR OWN ART. This used to be a bare
		         title list beside the eight NFTs sent out most -- which
		         on an established account is the same handful of skulls
		         on everything. The quests are what varied. */ ?>
		<div class="wr-lad wr-fit" style="<?php echo wr_grid(count($ms['quests'])); ?>">
			<p class="wr-k">The ones you ran</p>
			<?php foreach ($ms['quests'] as $q): ?>
			<div class="wr-rung">
				<?php if ($q['art'] !== ''): ?>
				<img class="art" loading="lazy" alt=""
				     onerror="this.closest('.wr-rung').remove()"
				     src="<?php echo htmlspecialchars((string)$q['art']); ?>">
				<?php endif; ?>
				<span class="lv">Lv <?php echo (int)$q['level']; ?></span>
				<span class="cap"><b><?php echo htmlspecialchars((string)$q['title']); ?></b>
					<span>&times;<?php echo number_format($q['n']); ?></span></span>
			</div>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($dy = wr_card($deck, 'daily')): ?>
	<?php /* "Daily rewards should have its own slide and showcase the
	         opened chest. Highlight what points they got the most of." */ ?>
	<section class="wr-s" style="--wash:rgba(224,181,0,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k">Daily rewards</p>
			<div class="wr-big gold" data-count="<?php echo (int)$dy['claims']; ?>">0</div>
			<p class="wr-p">chests opened<?php echo $dy['streaks'] > 0
				? ', <b>' . number_format($dy['streaks'])
				  . '</b> of them a seventh day' : ''; ?>.</p>
			<?php if (!empty($dy['points'])): ?>
			<div class="wr-pts">
			<?php foreach ($dy['points'] as $i => $pt): ?>
				<div class="wr-pt<?php echo $i === 0 ? ' top' : ''; ?>">
					<?php if ($pt['icon'] !== ''): ?>
					<img loading="lazy" alt="" onerror="this.remove()"
					     src="<?php echo htmlspecialchars($pt['icon']); ?>">
					<?php endif; ?>
					<b><?php echo htmlspecialchars((string)($pt['currency'] !== null
						&& $pt['currency'] !== '' ? $pt['currency']
						: ($pt['project'] ?? 'Points'))); ?></b>
					<span class="amt"><?php echo number_format($pt['total']); ?></span>
				</div>
			<?php endforeach; ?>
			</div>
			<p class="wr-p" style="margin-top:14px">Most of all:
			   <b><?php echo htmlspecialchars((string)($dy['points'][0]['currency'] !== null
				&& $dy['points'][0]['currency'] !== '' ? $dy['points'][0]['currency']
				: 'points')); ?></b>.</p>
			<?php endif; ?>
		</div>
		<?php /* The chest, open -- the same art the claim itself shows. */ ?>
		<div class="wr-chest">
			<?php /* GLOW LAST, so it paints OVER the chest -- the same DOM
			         order the claim modal uses. Behind it, the light that
			         is drawn spilling out of the open lid is covered by
			         the lid it is supposed to be spilling past. */ ?>
			<div class="box">
				<img loading="lazy" alt="" onerror="this.closest('.wr-chest').remove()"
				     src="images/chest/open.webp">
				<img class="glow" loading="lazy" alt="" onerror="this.remove()"
				     src="images/chest/glow.webp">
			</div>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php if ($inf = wr_card($deck, 'infil')): ?>
	<?php /* Infiltration quotes the player back: own_text is the reply
	         with our prompt stripped, verified ones only. */ ?>
	<section class="wr-s" style="--wash:rgba(122,62,216,.2)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k"><?php echo wr_ico('Infiltration'); ?>Infiltration</p>
			<div class="wr-big" data-count="<?php echo (int)$inf['replies']; ?>">0</div>
			<p class="wr-p">replies that landed.</p>
			<?php /* NO HERO ART HERE. It is the same purple X the slide's
			         own icon already shows, only bigger -- two pictures of
			         one thing, which reads as a mistake. */ ?>
		</div>
		<?php if (!empty($inf['said'])): ?>
		<div class="wr-said">
			<p class="wr-k">Things you said</p>
			<?php foreach ($inf['said'] as $sd): ?>
			<blockquote><?php echo htmlspecialchars($sd['text']); ?>
				<?php if ($sd['target'] !== ''): ?>
				<cite><?php echo htmlspecialchars($sd['target']); ?></cite>
				<?php endif; ?>
			</blockquote>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* --------------------------------------------------- the total */ ?>
	<?php if ($e = wr_card($deck, 'earned')): ?>
	<section class="wr-s" style="--wash:rgba(224,181,0,.18)">
		<p class="wr-k"><?php echo wr_ico('Points'); ?>Earned</p>
		<?php $c0 = $e['currencies'][0]; ?>
		<?php /* THE CURRENCY'S OWN ICON. icons/<currency>.png is the
		         platform's convention -- the claim modal, the feed and Drop
		         Ship all resolve it the same way -- so a payout here looks
		         like the same payout everywhere else. An icon that does not
		         resolve removes itself and the name still reads. */ ?>
		<div class="wr-cur">
			<img class="big" loading="lazy" alt="" onerror="this.remove()"
			     src="icons/<?php echo htmlspecialchars(strtolower((string)$c0['currency'])); ?>.png">
			<div>
				<div class="wr-big gold" data-count="<?php echo (int)$c0['total']; ?>">0</div>
				<p class="wr-p"><b><?php echo htmlspecialchars((string)$c0['currency']); ?></b>,
				   across <?php echo number_format((int)$c0['n']); ?> payouts.</p>
			</div>
		</div>
		<?php if (count($e['currencies']) > 1):
		        $mx = (float)$c0['total'] ?: 1; ?>
		<div class="wr-rows">
		<?php foreach (array_slice($e['currencies'], 1, 6) as $cu): ?>
			<div class="wr-row">
				<span class="nm">
					<img loading="lazy" alt="" onerror="this.remove()"
					     src="icons/<?php echo htmlspecialchars(strtolower((string)$cu['currency'])); ?>.png">
					<?php echo htmlspecialchars((string)$cu['currency']); ?></span>
				<span class="tr"><i style="width:<?php
					echo round((float)$cu['total'] / $mx * 100, 1); ?>%"></i></span>
				<span class="vl"><?php echo number_format((float)$cu['total']); ?></span>
			</div>
		<?php endforeach; ?>
		</div>
		<?php endif; ?>
		<?php if (!empty($e['best_day'])): ?>
		<p class="wr-p" style="margin-top:16px">Your best single day was
		   <b><?php echo htmlspecialchars(date('j M', strtotime((string)$e['best_day']['d']))); ?></b>.</p>
		<?php endif; ?>
	</section>
	<?php endif; ?>

	<?php /* --------------------------------------------------- clock */ ?>
	<?php if ($ck = wr_card($deck, 'clock')): ?>
	<section class="wr-s" style="--wash:rgba(0,200,160,.2)">
		<p class="wr-k">When you play</p>
		<?php $h = (int)$ck['peak_hour'];
		      $lbl = date('ga', mktime($h, 0, 0, 1, 1, 2000)); ?>
		<h2 class="wr-h">You are a <?php echo htmlspecialchars($lbl); ?> player.</h2>
		<?php /* SAY WHAT IS COUNTED. "Every hour you were on the platform"
		         was both vague and untrue -- it was one query against
		         transactions, i.e. payouts, most of which a cron writes.
		         It is every play now, across every game, and the card
		         names the figure rather than leaving the bars to be
		         read as something they are not. */ ?>
		<p class="wr-p"><b><?php echo number_format((int)$ck['total']); ?></b> things you did
		   this year, by the hour you did them - every game, raids, missions, the Portal
		   and your daily claim. Server time.</p>
		<div class="wr-bars">
		<?php $mx = max($ck['bars']) ?: 1;
		      foreach ($ck['bars'] as $i => $n): ?>
			<i class="<?php echo $i === $h ? 'on' : ''; ?>"
			   style="height:<?php echo max(2, round($n / $mx * 100)); ?>%"></i>
		<?php endforeach; ?>
		</div>
	</section>
	<?php endif; ?>

	<?php /* --------------------------------------------- what shipped */ ?>
	<?php $shipped = wrapped_shipped($year); if ($shipped): ?>
	<?php /* Hand-kept in wrapped_shipped(), taken from the first commit
	         that added each feature's own page. A year with no list
	         draws no card. */ ?>
	<section class="wr-s" style="--wash:rgba(0,168,130,.22)">
		<div class="wr-lay">
		<div class="wr-say">
			<p class="wr-k">Meanwhile</p>
			<div class="wr-big" data-count="<?php echo count($shipped); ?>">0</div>
			<p class="wr-p">things we shipped in <?php echo (int)$year; ?>, while you
			   were playing.</p>
		</div>
		<div class="wr-ship" style="--r:<?php echo (int)ceil(count($shipped) / 2); ?>;--rw:<?php
			echo (int)ceil(count($shipped) / 3); ?>">
		<?php /* The month is on EVERY row. It used to be printed only when
		         it changed, which works in one column and breaks the
		         moment the list is split: a column starting mid-month
		         opens with a blank rail. */ ?>
		<?php foreach ($shipped as $sh): ?>
			<div class="row">
				<span class="mo"><?php echo htmlspecialchars($sh[0]); ?></span>
				<b><?php echo htmlspecialchars($sh[1]); ?></b>
			</div>
		<?php endforeach; ?>
		</div>
		</div>
	</section>
	<?php endif; ?>

	<?php /* --------------------------------------------------- close */ ?>
	<section class="wr-s wr-close" style="--wash:rgba(0,200,160,.3)">
		<p class="wr-k">That was <?php echo (int)$year; ?></p>
		<h2 class="wr-h">Thank you for playing.</h2>
		<p class="wr-p" style="margin-bottom:6px">Your participation helps build a vibrant
		   community. See you in <?php echo (int)$year + 1; ?>.<br>
		   <b>&mdash; Skulliance</b></p>
		<?php /* WHERE TO FIND IT AGAIN. A player is sent here once, on
		         their first page after signing in, and will not be sent
		         again -- so the only other way back is the menu, and the
		         only place that can say so is this card. */ ?>
		<p class="wr-p" style="margin-top:14px;color:var(--dim)">Come back to this any
		   time under <b>Stats &rsaquo; Yearly Recap</b>.</p>
		<div class="wr-sub">
		<?php foreach (array_slice(wrapped_share_lines($deck, $year), 0, 4) as $l): ?>
			<div><b><?php echo htmlspecialchars(strtok($l, ' ')); ?></b>
			    <span><?php echo htmlspecialchars(trim(substr($l, strlen(strtok($l, ' '))))); ?></span></div>
		<?php endforeach; ?>
		</div>
		<div class="grp" style="display:flex;gap:9px;flex-wrap:wrap;margin-top:26px">
			<?php /* The raw glyph, not &#120143;: shareOnXButton() escapes
			         its label, so an entity prints as itself. */ ?>
			<?php echo shareOnXButton($shareBody, $wr_link, 'wr-btn', '',
			                          '𝕏 Share your year'); ?>
			<?php /* Back to the top, because the deck is a fixed scroller and
			         there is no page scrollbar to drag back with. */ ?>
			<button type="button" class="wr-btn ghost" id="wr-restart">&#8593;
				Start over</button>
		</div>
	</section>

<?php
/*
 * WHAT DID NOT RENDER, AND WHY -- for the owner only.
 *
 * Every collector fails soft, which is right for a player and useless
 * for working out what is wrong: a card that guessed a column wrong
 * just is not there. This page reads across twenty-odd tables written
 * by a decade of different features and was built without a database
 * to try it against, so the first few loads need to say what broke
 * rather than leaving it to be described second-hand.
 *
 * On the page and not in a log, because the owner is usually holding
 * a phone.
 */
/* Owner only, AND only on their own recap: ?u= makes this page
   readable by anyone, and a diagnostic listing table names is not
   something to print over somebody else's year. */
$wr_rights = ($wr_is_me && function_exists('adminRights'))
	? adminRights() : array('ok' => false);
$wr_errs   = wrapped_errors();
$wr_missing = array_diff(wrapped_collectors(),
                         array_map(function ($c) { return $c['card']; }, $deck));
/*
 * THE ROLLOUT'S OWN STATE, for the owner, on the page.
 *
 * `wrapped_seen` creates itself on first use -- but "it should have
 * worked" is not something anybody can check, and the owner is
 * usually on a phone and cannot open a database client. If the
 * database user has no CREATE right this is where that shows up,
 * rather than in a silent fallback to per-browser cookies that looks
 * fine until somebody opens their recap twice on two devices.
 */
$wr_roll = array();
if (!empty($wr_rights['ok'])) {

	$t = @$conn->query("SHOW TABLES LIKE 'wrapped_seen'");
	$wr_roll['table'] = ($t && $t->num_rows > 0);
	if ($wr_roll['table']) {
		$c = @$conn->query("SELECT COUNT(*) AS n, COUNT(DISTINCT user_id) AS u
		                      FROM wrapped_seen WHERE year = " . (int)date('Y'));
		$row = ($c && $c->num_rows) ? $c->fetch_assoc() : array('n' => 0, 'u' => 0);
		$wr_roll['rows'] = (int)$row['n'];
		$wr_roll['users'] = (int)$row['u'];
	}
	$wr_roll['month'] = (int)date('n');
}
if (!empty($wr_rights['ok'])): ?>
<section class="wr-s" style="--wash:rgba(0,168,130,.18)">
	<p class="wr-k" style="color:#ffc46b">Admin only &mdash; the rollout</p>
	<p class="wr-p" style="font-size:12.5px;margin-top:6px">
		<b>wrapped_seen</b>:
		<?php if ($wr_roll['table']): ?>
			exists &mdash; <b><?php echo number_format($wr_roll['users']); ?></b>
			<?php echo $wr_roll['users'] === 1 ? 'player has' : 'players have'; ?>
			been sent their <?php echo (int)date('Y'); ?> recap.
		<?php else: ?>
			<b style="color:#ff8aa6">not created</b>. It makes itself on the first nudge,
			so either none has fired yet or the database user has no CREATE right &mdash;
			in which case "seen" is remembered per browser only, and a player gets sent
			again on a second device.
		<?php endif; ?>
	</p>
	<p class="wr-p" style="font-size:12.5px;margin-top:8px">
		<b>Nudge</b>: <?php echo $wr_roll['month'] === 12
			? 'live &mdash; December, so players are being sent here once each.'
			: 'dormant &mdash; it only fires in December. The page stays open all year.'; ?>
	</p>
	<p class="wr-p" style="font-size:12.5px;margin-top:8px">
		<b>Bar</b>: <?php echo (int)(defined('WRAPPED_NUDGE_MIN_DAYS')
			? WRAPPED_NUDGE_MIN_DAYS : 7); ?> separate days of activity this year, so a
		new player is not pulled out of onboarding.
	</p>
	<div class="grp" style="display:flex;gap:9px;flex-wrap:wrap;margin-top:14px">
		<a class="wr-btn ghost" href="wrapped.php?rearm=1">Forget that I have seen it</a>
	</div>
	<p class="wr-p" style="font-size:11.5px;margin-top:8px;color:var(--dim)">Deletes your
	   row and drops you on the Launchpad. If the rollout works you will not stay there
	   &mdash; the nudge will send you straight back here with <b>?first=1</b> on the
	   URL, which is how you know it was the nudge and not the link. Your account
	   only.</p>
</section>
<?php endif; ?>
<?php
if (!empty($wr_rights['ok']) && ($wr_errs || $wr_missing)): ?>
<section class="wr-s" style="--wash:rgba(224,123,31,.18)">
	<p class="wr-k" style="color:#ffc46b">Admin only &mdash; what this year could not draw</p>
	<?php if ($wr_missing): ?>
		<?php /* It used to say only WHICH cards were missing, which left
		         three indistinguishable causes and several rounds of
		         guessing. It now says which one it is. */ ?>
		<?php foreach (wrapped_diagnose($conn, $user_id, $year, $wr_missing) as $wc => $wy): ?>
			<p class="wr-p" style="font-size:11.5px;margin-top:5px">
				<b><?php echo htmlspecialchars($wc); ?></b> &mdash;
				<?php echo htmlspecialchars($wy); ?></p>
		<?php endforeach; ?>
	<?php endif; ?>
	<?php foreach ($wr_errs as $e): ?>
		<p class="wr-p" style="font-size:11px;font-family:monospace;color:#9fd8ff;margin-top:6px"><?php
			echo htmlspecialchars($e); ?></p>
	<?php endforeach; ?>
</section>
<?php endif; ?>

	<div class="wr-dots" id="wr-dots"></div>
</div>

</div>

<?php include 'sk-audio.php'; ?>
<script>
(function () {
	var deck = document.getElementById('wr-deck');
	if (!deck) return;
	/* Opted in from script: with no JS the cards are just tall sections
	   that scroll normally, which is the better failure. */
	document.documentElement.classList.add('wr-on');
	/*
	 * HOW FAR DOWN THE DECK STARTS, measured rather than hardcoded.
	 * .navbar is a bar on a desktop and collapses to a burger on a
	 * phone, so its height is 51px, or 0, or something else after the
	 * next change to the header. Re-measured on resize and on
	 * orientation change.
	 */
	/*
	 * THE RAIL IS REPARENTED TO <body>, BELT AND BRACES.
	 *
	 * It is already emitted outside .wr -- which is overflow:clip and
	 * zero pixels tall, and WebKit clips fixed descendants out of
	 * that where Chrome does not. This makes it true at runtime as
	 * well, so no wrapper anyone adds later can take the only
	 * controls on the page away again. Cheap, and it has now been the
	 * bug four times.
	 */
	(function freeRail() {
		var r = document.getElementById('wr-top');
		if (r && r.parentNode !== document.body) document.body.appendChild(r);
	})();

	(function navTop() {
		var nav = document.getElementById('navbar');
		function set() {
			var h = 0;
			if (nav) {
				var r = nav.getBoundingClientRect();
				/* Only what is actually above the deck: once the page is
				   pinned the navbar cannot scroll away, so its height is
				   its offset. A burger that floats over the page has no
				   height here and correctly contributes nothing. */
				h = Math.max(0, Math.round(r.height));
			}
			document.documentElement.style.setProperty('--wr-top', h + 'px');
			/*
			 * --wr-burger IS GONE. It measured the menu button so the
			 * control rail could sit beside it, and it was wrong every
			 * single time -- the rail is simply below the burger now,
			 * where there is no width to get wrong. Nothing reads it,
			 * so nothing sets it.
			 */

		}
		set();
		/*
		 * AND AGAIN WHEN THE PAGE IS ACTUALLY LAID OUT. set() ran once,
		 * inline, and then only on resize -- so whatever the burger
		 * measured at parse time was what the icon rail cleared for the
		 * rest of the session. On a phone the burger is the element
		 * those icons have to sit clear of, and a measurement taken
		 * before it has its box puts them underneath it, where its
		 * z-index of 99 against this rail's 8 means they are simply not
		 * there.
		 */
		addEventListener('load', set);
		addEventListener('resize', set);
		addEventListener('orientationchange', set);
		if (nav && 'ResizeObserver' in window) new ResizeObserver(set).observe(nav);
	})();
	var cards = Array.prototype.slice.call(deck.querySelectorAll('.wr-s'));

	/* ---- the dot rail ------------------------------------------- */
	var rail = document.getElementById('wr-dots');
	cards.forEach(function (c, i) {
		var b = document.createElement('b');
		b.setAttribute('role', 'button'); b.setAttribute('tabindex', '0');
		b.setAttribute('aria-label', 'Card ' + (i + 1));
		b.addEventListener('click', function () {
			c.scrollIntoView({ behavior: 'smooth' }); ping('card');
		});
		rail.appendChild(b);
	});
	function markDot(i) {
		var ds = rail.children;
		for (var k = 0; k < ds.length; k++) ds[k].className = (k === i ? 'on' : '');
	}

	/* ---- sound --------------------------------------------------
	 * OFF UNTIL ASKED. A page that starts playing music on load is a
	 * page people close. The button is the gesture that unlocks audio
	 * on iOS as well, so one tap does both.
	 */
	var track = null, on = false;
	var SFX = {};
	function ping(name) {
		if (!on) return;
		var a = SFX[name];
		if (!a) { a = SFX[name] = new Audio('audio/sounds/' + name + '.mp3'); a.preload = 'auto'; }
		try { a.currentTime = 0; var p = a.play(); if (p && p.catch) p.catch(function(){}); }
		catch (e) {}
		if (window.SkAudio && SkAudio.ready) SkAudio.ready(a);
	}
	var btn = document.getElementById('wr-sound');
	function mkTrack() {
		if (track) return track;
		track = new Audio('audio/tracks/Crypt Crawl Triumph.mp3');
		track.loop = true; track.preload = 'auto';
		if (window.SkAudio && SkAudio.ready) SkAudio.ready(track);
		return track;
	}
	function paintSound() {
		btn.setAttribute('aria-pressed', on ? 'true' : 'false');
		btn.innerHTML = on ? '&#10073;&#10073;' : '&#9654;';
		btn.classList.toggle('on', on);
		btn.title = on ? 'Mute' : 'Sound';
	}
	/*
	 * TRIED ON LOAD, AND THE ICON TELLS THE TRUTH EITHER WAY.
	 *
	 * Autoplay was asked for, and every browser blocks audio that no
	 * gesture started -- the promise from play() simply rejects. So it
	 * is attempted, and if it is refused the icon stays on the play
	 * glyph and the first tap starts it. Pretending it is playing when
	 * it is not would be worse than not trying.
	 */
	(function autostart() {
		var t = mkTrack();
		function started() { on = true; paintSound(); }
		function blocked() {
			on = false; paintSound();
			/*
			 * AND THEN ON THE FIRST GESTURE, whatever it is.
			 *
			 * Autoplay was asked for twice. Every browser refuses audio
			 * that no gesture started, and nothing in this file can
			 * change that -- but the FIRST touch, key or scroll counts as
			 * one, so the track starts then rather than waiting for
			 * somebody to find the sound button. Capture phase and
			 * once:true, so it cannot swallow a click or fire twice.
			 */
			var kick = function () {
				if (on) return;
				if (window.SkAudio && SkAudio.unlock) SkAudio.unlock();
				var q = t.play();
				if (q && q.then) q.then(started).catch(function () {});
				else started();
			};
			['pointerdown', 'touchstart', 'keydown', 'wheel'].forEach(function (ev) {
				addEventListener(ev, kick, { capture: true, once: true, passive: true });
			});
			if (deck) deck.addEventListener('scroll', kick, { once: true, passive: true });
		}
		var p = t.play();
		if (p && p.then) p.then(started).catch(blocked);
		else if (t.paused) blocked(); else started();
	})();
	btn.addEventListener('click', function () {
		/* The gesture that unlocks the audio context, which iOS requires
		   before anything will play. Documented as cheap and safe to call
		   on any gesture, so it goes here rather than being guessed at. */
		if (window.SkAudio && SkAudio.unlock) SkAudio.unlock();
		on = !on;
		paintSound();
		var t = mkTrack();
		if (on) { var p = t.play(); if (p && p.catch) p.catch(function(){}); ping('victory'); }
		else t.pause();
	});

	/* ---- counting up, once, when a card arrives ------------------
	 * The number is the card. It counts from zero the first time you
	 * reach it and then stays put -- re-running it on every scroll
	 * back makes the deck feel like it is reloading.
	 */
	function countUp(el) {
		if (el.dataset.done) return;
		el.dataset.done = '1';
		var to = parseInt(el.getAttribute('data-count') || '0', 10) || 0;
		/* --n is the FINAL length, set once up front: sizing off the
		   number as it counts would shrink the type live. */
		el.style.setProperty('--n', to.toLocaleString().length);
		if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) {
			el.textContent = to.toLocaleString(); return;
		}
		var t0 = null, dur = Math.min(1500, 450 + to.toString().length * 180);
		function step(ts) {
			if (t0 === null) t0 = ts;
			var k = Math.min(1, (ts - t0) / dur);
			var e = 1 - Math.pow(1 - k, 3);
			el.textContent = Math.round(to * e).toLocaleString();
			if (k < 1) requestAnimationFrame(step);
		}
		requestAnimationFrame(step);
	}

	/* The figures that are NOT counters -- a lap time, a boss name --
	   never pass through countUp, so they get their --n here or they
	   keep the 4-character default and overflow the column. */
	document.querySelectorAll('.wr-big').forEach(function (el) {
		if (el.hasAttribute('data-count')) return;
		var t = (el.textContent || '').trim();
		if (t) el.style.setProperty('--n', t.length);
	});

	var seen = -1;
	if ('IntersectionObserver' in window) {
		var io = new IntersectionObserver(function (es) {
			es.forEach(function (en) {
				if (!en.isIntersecting) return;
				var i = cards.indexOf(en.target);
				markDot(i);
				/* NO SOUND ON A SLIDE CHANGE. It fired on every card and
				   the owner asked for it gone: a noise you did not ask
				   for, once per scroll, is not atmosphere. */
				if (i !== seen) seen = i;
				var n = en.target.querySelector('[data-count]');
				if (n) countUp(n);
				/* The last card's reveal is keyed off this, so it plays
				   on arrival rather than twenty slides earlier. */
				en.target.classList.add('seen');
			});
		}, { root: deck, threshold: 0.55 });
		cards.forEach(function (c) { io.observe(c); });
	} else {
		cards.forEach(function (c) {
			var n = c.querySelector('[data-count]'); if (n) countUp(n);
			c.classList.add('seen');
		});
		markDot(0);
	}

	/* ---- keyboard ------------------------------------------------ */
	/* On the document, since that is what moves. Bound to the deck it
	   only fired when the deck itself had focus, which it never did. */
	document.addEventListener('keydown', function (ev) {
		var t = ev.target;
		if (t && /^(INPUT|SELECT|TEXTAREA)$/.test(t.tagName)) return;
		var d = ev.key === 'ArrowDown' || ev.key === 'PageDown' ? 1
		      : ev.key === 'ArrowUp' || ev.key === 'PageUp' ? -1 : 0;
		if (!d) return;
		var i = Math.max(0, Math.min(cards.length - 1, (seen < 0 ? 0 : seen) + d));
		cards[i].scrollIntoView({ behavior: 'smooth' });
		ev.preventDefault();
	});

	var again = document.getElementById('wr-restart');
	if (again) again.addEventListener('click', function () {
		cards[0].scrollIntoView({ behavior: 'smooth' });
	});

	var yr = document.getElementById('wr-year');
	if (yr) yr.addEventListener('change', function () {
		/* Keep ?u=: changing the year on somebody else's recap used to
		   bounce the reader onto their own. */
		var q = new URLSearchParams(location.search);
		q.set('year', yr.value);
		location.search = '?' + q.toString();
	});
})();
</script>
