<?php
/**
 * DHC FIGHTERS
 *
 * The trait game. Earn traits by playing everything else on the platform,
 * assemble them into Fighters, save them, compete on rarity.
 *
 * Unlike dhcsandbox.php -- which is public and deliberately includes nothing --
 * this is a platform page: it needs the session to know whose traits to show,
 * so it takes db.php, skulliance.php and header.php like every other game.
 *
 * The assembler is the same dhc-assembler.php the sandbox uses, handed an
 * ownership filter instead of the full trait list.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/dhcfighters-lib.php';

$dhcf_user = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;

/*
 * EDIT MODE. ?edit=<id> re-opens a saved Fighter for changes instead of
 * building a new one, so tweaking a trait no longer costs the Fighter its
 * number and name -- disassembly is for dumping a character, not editing one.
 *
 * It is a page load rather than a client-side toggle because the trait picker
 * is filtered server-side: the Fighter's own traits are committed to it, and
 * only dhcf_available()'s $ignore_id makes them selectable again. Doing this
 * in JS would mean a second, parallel idea of what is available -- the exact
 * split that let a saved Fighter's traits look placeable once already.
 */
$dhcf_edit = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$dhcf_editing = null;
if ($dhcf_edit > 0 && $dhcf_user) {
	$r = $conn->query(sprintf(
		"SELECT id, serial, name, traits, rarity_score FROM dhc_fighters
		 WHERE id = %d AND user_id = %d AND disassembled_at IS NULL LIMIT 1",
		$dhcf_edit, $dhcf_user));
	if ($r && $r->num_rows) {
		$dhcf_editing = $r->fetch_assoc();
		$dhcf_editing['traits']  = json_decode($dhcf_editing['traits'], true) ?: array();
		$dhcf_editing['display'] = dhcf_display_name($dhcf_editing);
	} else {
		$dhcf_edit = 0;   // gone, disassembled, or not theirs -- fall back to building
	}
}

// With a Fighter open for editing, its own traits count as available to it.
$dhcf_avail    = $dhcf_user ? dhcf_available($conn, $dhcf_user, $dhcf_edit) : array();
$dhcf_roster   = $dhcf_user ? dhcf_fighters($conn, $dhcf_user)  : array();

/*
 * WHAT EACH FIGHTER WILL ACTUALLY BE IN A FIGHT, so the roster can be sorted
 * on it. dhca_build_fighter() is the SAME function the Arena's Crew picker
 * and the battle itself use -- deriving a second opinion here would let this
 * page call a Fighter deadly that the Arena then disagrees with, which is
 * precisely the trap the picker's own comment warns about.
 *
 * dhcarena-engine.php is safe to pull in from here: it is deliberately
 * isolated from the DB and session layers (no $conn, no $_SESSION, no echo),
 * and dhcarena-lib.php already loads it alongside dhcfighters-lib.php, so the
 * two have always coexisted.
 *
 * Rarity score is NOT recomputed -- it is already on the row, and the stored
 * column is what the leaderboard ranks on, so the roster must agree with it.
 */
require_once __DIR__ . '/dhcarena-engine.php';
$dhcf_rar = dhcf_rarity();
foreach ($dhcf_roster as $i => $f) {
	$built = dhca_build_fighter(is_array($f['traits']) ? $f['traits'] : array(),
	                            '', 'f' . $f['id'], $dhcf_rar);
	$dhcf_roster[$i]['pow']  = (int)$built['power'];
	$dhcf_roster[$i]['hp']   = (int)$built['maxHp'];
	$dhcf_roster[$i]['crit'] = (int)round($built['critC'] * 100);
}
$dhcf_next     = dhcf_default_name(dhcf_next_serial($conn));
/*
 * The ladder is ONE panel now, so all-time has a whole column's worth of
 * space under the monthly list rather than a panel of its own. Fetch deep
 * enough to fill it and let CSS decide how much actually shows: how tall the
 * column is depends on how many Fighters the player has (the roster beside it
 * sets the row height) AND on how many cards fit per row at this width, which
 * is not knowable from here. So the count is a ceiling, not a guess.
 *
 * Monthly stays short on purpose -- it IS the short list, and it goes first.
 */
$dhcf_lb_ath   = dhcf_leaderboard($conn, 'ath', 30);
$dhcf_lb_month = dhcf_leaderboard($conn, 'monthly', 10);

// totals for the header strip
$dhcf_owned_n = 0; $dhcf_free_n = 0;
foreach ($dhcf_avail as $cat => $traits) {
	foreach ($traits as $slug => $t) { $dhcf_owned_n += $t['copies']; $dhcf_free_n += $t['free']; }
}
$dhcf_best = 0;
foreach ($dhcf_roster as $f) if ((int)$f['rarity_score'] > $dhcf_best) $dhcf_best = (int)$f['rarity_score'];

/*
 * The collection, platform-wide. dhcgallery.php is where assembled Fighters
 * actually get seen, which is most of the reason to build a distinctive one --
 * but nothing on this page pointed at it. A link carrying a real count is a
 * reason to follow it; "Collection" on its own is not.
 */
$dhcf_coll_n = 0; $dhcf_coll_u = 0;
$dhcf_cres = $conn->query(
	"SELECT COUNT(*) n, COUNT(DISTINCT user_id) u FROM dhc_fighters WHERE disassembled_at IS NULL");
if ($dhcf_cres && ($dhcf_crow = $dhcf_cres->fetch_assoc())) {
	$dhcf_coll_n = (int)$dhcf_crow['n'];
	$dhcf_coll_u = (int)$dhcf_crow['u'];
}

/*
 * PER-CATEGORY PROGRESS, for the games column.
 *
 * "held" counts DISTINCT traits, not copies: the column answers "how much of
 * this category have I seen", which is what tells a player which game to go
 * play. Copies matter for building a second Fighter, and the stats strip above
 * already carries that number.
 */
$dhcf_cat_total = array();
foreach (dhcf_rarity() as $cat => $traits) $dhcf_cat_total[$cat] = count($traits);
$dhcf_cat_held = array();
foreach ($dhcf_avail as $cat => $traits) $dhcf_cat_held[$cat] = count($traits);
$dhcf_distinct = array_sum($dhcf_cat_held);
// What is still claimable today, so the table can say so before a player
// grinds a game that has nothing left to give them.
$dhcf_today = $dhcf_user ? dhcf_drops_today($conn, $dhcf_user) : array();
$dhcf_all      = array_sum($dhcf_cat_total);

// Usernames for the leaderboards, resolved in one pass rather than per row.
$dhcf_names = array();
$dhcf_ids = array();
foreach (array_merge($dhcf_lb_ath, $dhcf_lb_month) as $r) $dhcf_ids[(int)$r['user_id']] = true;
if ($dhcf_ids) {
	$in = implode(',', array_map('intval', array_keys($dhcf_ids)));
	$res = $conn->query("SELECT id, username FROM users WHERE id IN ($in)");
	if ($res) while ($row = $res->fetch_assoc()) $dhcf_names[(int)$row['id']] = $row['username'];
}
function dhcf_user_label($id) {
	global $dhcf_names;
	return isset($dhcf_names[$id]) ? htmlspecialchars($dhcf_names[$id]) : 'player ' . (int)$id;
}

include 'header.php';

// Hand the assembler the player's holdings. Everything the picker offers is
// something they actually hold a free copy of.
$dhca_mode    = 'fighters';
$dhca_owned   = $dhcf_avail;
$dhca_preload = $dhcf_editing ? $dhcf_editing['traits'] : null;
/* The canvas download. Signed-in only -- dhc-download.php will not draw
   traits the player does not own, so a guest's button could only refuse. */
$dhca_can_download = $dhcf_user > 0;
/* The live rank strip. Editing passes the Fighter's own id so it is left
   out of the pool it is ranked against -- otherwise it competes with
   itself and a build about to be the rarest reads as second. */
$dhca_can_rank = $dhcf_user > 0;
$dhca_edit_id  = $dhcf_editing ? (int)$dhcf_editing['id'] : 0;
?>

<style>
/* Page chrome only -- the assembler brings its own styles. */
/* No max-width of its own: the platform's .container already caps at 2000px
   and centres, so clamping again just made this page narrower than the header
   above it. */
.dhcf-wrap{padding:14px;max-width:100%;overflow-x:clip}
/* One row across the full width. The intro takes what it needs and the counts
   sit hard right, so the band is used rather than leaving two thirds empty. */
.dhcf-masthead{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;
  gap:18px 32px;margin:0 0 16px}
.dhcf-intro{flex:1 1 420px;min-width:0}
.dhcf-head{display:flex;flex-wrap:wrap;align-items:baseline;gap:12px;margin:0 0 4px}
.dhcf-head h1{margin:0;font-size:22px;letter-spacing:.02em}
.dhcf-head .sub{font-size:12px;opacity:.7}
/* NO MEASURE CAP. .dhcf-intro already grows to meet the stats, so the empty
   band on a wide screen was inside it: max-width:82ch held the text to a
   readable line and left the rest of the box blank, seven lines tall. Letting
   it wrap the full width turns those seven lines into three.

   Long lines are the point here -- this is a masthead blurb read once, not body
   copy read for minutes, and splitting it into columns chopped one paragraph
   into two that had to be read in order. */
.dhcf-note{font-size:11.5px;opacity:.65;line-height:1.6;margin:0}
/* On the banner: a border with nothing behind it reads as a tile against a
   flat panel and as a floating rectangle against a drawing, and 65% dim
   prose over artwork is not read however good the scrim is. Scoped to
   .dhc-hero so nothing changes anywhere this masthead is not on one. */
.dhc-hero .dhcf-masthead{margin:0}
.dhc-hero .dhcf-note{opacity:.88}
.dhc-hero .dhcf-head .sub{opacity:.9}
.dhc-hero .dhcf-stat{background:rgba(5,10,16,.74);
  border-color:rgba(232,234,237,.16);-webkit-backdrop-filter:blur(3px);backdrop-filter:blur(3px)}
.dhcf-note b{opacity:.95}
.dhcf-note a{color:var(--ochre)}
.dhcf-note p{margin:0}
/* Desktop: a <details> that is open with no summary IS the paragraph it
   replaced, down to the pixel. */
.dhcf-note > summary{display:none}
@media (max-width:700px){
  .dhcf-note > summary{display:block;cursor:pointer;list-style:none;
    font-size:10px;letter-spacing:.1em;text-transform:uppercase;opacity:.75;
    padding:2px 0}
  .dhcf-note > summary::-webkit-details-marker{display:none}
  /* A caret, because a summary with the marker suppressed and nothing in its
     place does not read as something you can open. */
  .dhcf-note > summary::after{content:' +';opacity:.6}
  .dhcf-note[open] > summary::after{content:' \2212';}
  .dhcf-note[open] > p{padding-top:4px}
}
/* flex:0 1 auto + min-width:0, NOT 0 0 auto. A flex item that cannot shrink
   keeps its single-line max-content width, so wrap never engages and five
   tiles push the page sideways on a phone. Allowing it to shrink is what lets
   its own flex-wrap do its job. */
.dhcf-stats{display:flex;flex-wrap:wrap;gap:8px;margin:0;flex:0 1 auto;min-width:0}
/* Sized by content rather than a fixed floor, so tiles pack tighter as the
   screen narrows instead of forcing a scroll. */
.dhcf-stat{border:1px solid var(--line);border-radius:3px;padding:7px 12px;
  min-width:0;flex:0 1 auto}
.dhcf-stat b,.dhcf-stat span{white-space:nowrap}
@media (max-width:520px){
  /* Two clean rows on a phone rather than a ragged three. */
  .dhcf-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));width:100%}
  .dhcf-stat{padding:6px 8px}
  .dhcf-stat b{font-size:15px}
}
/* The only tile in the row that is a destination rather than a statistic, so
   it is the only one wearing the accent -- that is what separates a link from
   the counts sitting beside it. */
a.dhcf-stat{text-decoration:none;color:inherit;border-color:var(--ochre)}
a.dhcf-stat:hover{background:rgba(0,200,160,.09)}
a.dhcf-stat b{color:var(--ochre)}
a.dhcf-stat span{opacity:.85}
/* Edit mode: the bar is doing something different from a normal save, and it
   should look like it before the player clicks. */
.dhcf-save.editing{border-color:var(--ochre)}
.dhcf-editing{font-size:12px;opacity:.8}
.dhcf-editing b{opacity:1}
/* A HOLLOW BUTTON, not a quiet link. Leaving edit mode is the way out of a
   state the whole page is in, and a player who wants to build something new
   should not have to notice a 11px grey word to find it. Same box as Update
   Fighter beside it -- filled is the thing you came to do, outlined is the
   way back -- rather than a second filled button competing with it. */
.dhcf-cancel{font:inherit;font-size:11px;letter-spacing:.08em;text-transform:uppercase;
  padding:8px 16px;cursor:pointer;border-radius:2px;text-decoration:none;
  background:transparent;border:1px solid var(--ochre);color:var(--ochre);
  display:inline-flex;align-items:center}
.dhcf-cancel:hover{background:var(--ochre);color:var(--ink)}
/* NO DOWNLOAD ARROW ON THE CARD. It used to sit in the corner of the art,
   which was the right place for it while the roster was a full-width panel
   of 150px cards. In the picker column the cards are half that and run seven
   to a row, so twenty arrows read as noise over the artwork -- and the route
   is already there: select a Fighter and Download 1000px PNG is on the
   canvas beside it, operating on exactly what you are looking at.
   dhc-download.php is untouched and still serves the file. */
.dhcf-stat b{display:block;font-size:17px;font-variant-numeric:tabular-nums}
.dhcf-stat span{font-size:9.5px;letter-spacing:.12em;text-transform:uppercase;opacity:.6}
/* Reference block, below everything you actually operate. It answers "what
   should I play next", which is worth having on the page but never worth
   pushing the assembler down the screen for. */
/* It is a .dhcf-panel now, which already supplies the border, the radius and
   the clip -- and it sits IN the panels grid, so the standalone block's own
   top margin would show up as a gap only this column had. */
.dhcf-games{overflow:hidden;scroll-margin-top:12px}
/* One game per row in a column, rather than the two-up grid it used across
   the full page width. auto-fill at 240px would still manage two columns in a
   wide panel and the rows read better as a list. */
.dhcf-games ul{display:block}
.dhcf-games li+li{border-top:0}
.dhcf-games h2{margin:0;padding:9px 12px;font-size:10px;letter-spacing:.16em;text-transform:uppercase;
  opacity:.7;border-bottom:1px solid var(--line);display:flex;justify-content:space-between;gap:8px}
.dhcf-games h2 span{opacity:.6;letter-spacing:0;font-variant-numeric:tabular-nums}
.dhcf-games ul{list-style:none;margin:0;padding:4px 0}
.dhcf-games li{display:grid;grid-template-columns:1fr auto;gap:2px 10px;padding:7px 12px;position:relative}
.dhcf-games li{border-top:1px solid var(--line)}
.dhcf-games .g{font-size:12px;color:inherit;text-decoration:none}
.dhcf-games .g:hover{color:var(--ochre);text-decoration:underline}
.dhcf-games li:hover{background:rgba(0,200,160,.05)}
.dhcf-games .c{grid-column:1;font-size:9.5px;opacity:.55;text-transform:uppercase;letter-spacing:.08em}
.dhcf-games .c em{font-style:normal;opacity:.75;text-transform:none;letter-spacing:0;display:block}
.dhcf-games .n{grid-row:1/3;align-self:center;font-size:14px;font-variant-numeric:tabular-nums}
.dhcf-games .n i{font-style:normal;font-size:10px;opacity:.45}
.dhcf-games .left{grid-column:1;font-size:9px;letter-spacing:.06em;text-transform:uppercase;
  color:var(--teal);opacity:.85}
.dhcf-games .left.out{color:#ff5c5c;opacity:.9}
.dhcf-games .bar{grid-column:1/-1;height:3px;background:var(--line);border-radius:2px;overflow:hidden}
.dhcf-games .bar i{display:block;height:100%;background:var(--ochre)}
/*
 * The rotation note. Quiet: it explains the list rather than competing
 * with it, and it must not look like a warning.
 *
 * THE 12px IS THE PANEL'S OWN GUTTER, not a number picked to look right.
 * .dhcf-games h2 and li both pad 12px horizontally, and this sat between
 * them with none -- flush to the panel edge while everything above and
 * below it was inset. Reported as exactly that.
 */
.dhcf-rot{margin:0;padding:9px 12px;font-size:.78rem;line-height:1.5;color:#8fa8b8;
  text-align:left;border-bottom:1px solid var(--line)}
.dhcf-rot b{color:#c8d8e2}
.dhcf-games li.done .bar i{background:var(--teal)}
.dhcf-games li.done .n{color:var(--teal)}
/* SIX UP ON A BIG SCREEN. The twelve sources fall into two clean rows of six
   instead of the three ragged rows auto-fill gives at a 240px minimum, which
   is what pushes the panels below it off the fold on a desktop.

   Fixed count rather than a smaller auto-fill minimum, because "six" is the
   point -- auto-fill would give five or seven depending on the window and the
   rows would go ragged again. minmax(0,1fr) rather than 1fr so a long trigger
   line wraps inside its track instead of widening it and breaking the six.

   1400px is where .main (flex:70% of the row, less its 20px padding and the
   wrapper's 14px) leaves each of six tracks enough width for the count and the
   "n of n left today" line. Below it the auto-fill above still applies.

   Two rows is a property of there being twelve sources, not of this rule --
   add a thirteenth and it becomes three. */
@media (min-width:1400px){
  .dhcf-games ul{grid-template-columns:repeat(6,minmax(0,1fr))}
  .dhcf-games li{padding:7px 9px}
}
/* TWO columns now, not three: the roster moved up into the picker's dead
   space, leaving the trait-drop list and the ladder to share the row.
 *
 * AND THEY SPLIT WHERE THE ASSEMBLER SPLITS. An auto-fit grid divided these
 * two 50/50 while the stage/picker seam directly above them sits at
 * --stage, so the page ran two vertical rules a couple of hundred pixels
 * apart, one below the other.
 *
 * NO COLUMN GAP, because the edge that has to line up is the RIGHT panel's
 * LEFT edge against the picker's left edge -- those two boxes are the same
 * column of the page and the eye follows them as one line. With a 14px
 * gutter that is impossible: the gutter puts the right panel 14px past
 * wherever the left one ends, so either the left panel's right edge meets
 * the picker's border or the right panel's left edge does, never both. An
 * earlier pass aligned the left one, which is why this still read as
 * crooked -- the misaligned edge was the one being looked at.
 *
 * .shell solves it the same way and always has: gap:0, stage and picker
 * sharing an edge with a single border between them. This row now mirrors
 * that, so the two blocks read as one grid rather than two.
 *
 * The +1px is .shell's own border: its first track starts at x+1 while this
 * panel's border box starts at x. Measured: .shell 14, .stage 15, panel 14.
 * .dhcf-games drops its right border so the seam stays ONE rule and not two
 * touching -- the surviving rule is the ladder's left border, landing on the
 * same pixels as the picker's.
 *
 * Same 900px breakpoint as .shell, so the two collapse together rather than
 * one stacking while the other is still split.
 */
.dhcf-panels{display:grid;
  grid-template-columns:minmax(0,calc(var(--stage) + 1px)) minmax(0,1fr);
  column-gap:0;row-gap:14px;margin-top:18px}
.dhcf-panels > .dhcf-games{border-right:0}
@media (max-width:900px){
  /* Stacked, they are not columns at all and each needs its own frame. */
  .dhcf-panels{grid-template-columns:1fr;row-gap:14px}
  .dhcf-panels > .dhcf-games{border-right:1px solid var(--line)}
}

/* ---- the roster, inside the picker column ---------------------------------
   It is a .dhcf-panel for its internals (header, cards, pager) but it is no
   longer a panel in a grid: the picker already supplies the frame, so the
   outer border would double every edge against it. */
.picker > .dhcf-aside{border:0;border-radius:0;border-top:1px solid var(--line)}
.picker > .dhcf-aside > .body{flex:1;min-height:0;overflow-y:auto;padding:8px 10px}
/* Smaller cards here than on a full-width panel. This is a character select
   in a ~380-600px column, not the gallery -- at the roster's own 150px floor
   it managed two per row and the pager did all the work. */
.picker > .dhcf-aside .dhcf-roster{grid-template-columns:repeat(auto-fill,minmax(96px,1fr));gap:7px}
.picker > .dhcf-aside .dhcf-card .acts{gap:3px;padding:0 5px 5px}
.picker > .dhcf-aside .dhcf-card .acts button{font-size:8px;padding:3px 2px}
.picker > .dhcf-aside .dhcf-card .acts .dhcf-scrap{padding:3px 4px}
.picker > .dhcf-aside .dhcf-card .acts .dhcf-scrap svg{width:10px;height:10px}
.picker > .dhcf-aside .dhcf-card .meta{padding:4px 6px}
.picker > .dhcf-aside .dhcf-card .nm{font-size:10px}
.picker > .dhcf-aside .dhcf-card .sc{font-size:9px}
.picker > .dhcf-aside .dhcf-card .sc.st{font-size:8px}
@media (max-width:900px){
  /* Single column: the whole roster laid out, nothing scrolling inside it.
     The cap and the pin are lifted in dhc-assembler.php's own mobile block,
     NOT here -- that stylesheet is emitted at the include point, after this
     one, so an equal-specificity rule here loses the cascade and the
     clipping survives. This only has to clear the body's own scroller. */
  .picker > .dhcf-aside > .body{overflow:visible;max-height:none}
}
/* ---- the ladder column ----------------------------------------------------
   Grid items stretch, so this panel is already exactly as tall as the roster
   beside it -- which is as tall as the player's own Fighter count makes it.
   The monthly list takes the space it needs and all-time takes the REST, so
   the column fills rather than ending in dead space or pushing the page
   taller. min-height:0 on both the body and the scroller is the part that is
   easy to miss: a flex child's default min-height is auto, so without it the
   all-time table refuses to shrink and overflows the panel instead of
   scrolling inside it. */
.dhcf-ladder{display:flex;flex-direction:column}
.dhcf-ladder .body{flex:1;min-height:0;display:flex;flex-direction:column;gap:12px}
.dhcf-ladder .lb-sec h3{margin:0 0 5px;font-size:9px;letter-spacing:.14em;text-transform:uppercase;
  opacity:.5;font-weight:normal}
.dhcf-ladder .lb-ath{flex:1;min-height:0;overflow-y:auto}
/* The sub-heading has to stay put while its own list scrolls under it. */
.dhcf-ladder .lb-ath h3{position:sticky;top:0;background:var(--ink);padding-bottom:4px;z-index:1}
@media (max-width:900px){
  /* 900, not 760: that is where .shell and .dhcf-panels both go single
     column, and between the two numbers the ladder was already stacked --
     no column height left to fill -- while still scrolling inside itself.
     A nested scroller in a page that already scrolls is a trap, and one on
     a block that is no longer a column is a trap for nothing. */
  .dhcf-ladder .lb-ath{overflow:visible;max-height:none}
}
.dhcf-panel{border:1px solid var(--line);border-radius:3px;overflow:hidden}
.dhcf-panel h2{margin:0;padding:9px 12px;font-size:10px;letter-spacing:.16em;text-transform:uppercase;
  opacity:.65;border-bottom:1px solid var(--line);display:flex;flex-wrap:wrap;
  justify-content:space-between;gap:2px 10px}
.dhcf-panel h2 a{color:var(--ochre);text-decoration:none;opacity:.9;letter-spacing:.08em;white-space:nowrap}
.dhcf-panel h2 a:hover{text-decoration:underline}
.dhcf-panel .body{padding:10px 12px}
.dhcf-roster{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}
/* PAGING. A card is eight <img> layers, so a staker with two hundred Fighters
   was being handed sixteen hundred images in one panel. Off-page cards are
   display:none rather than removed -- a browser does not fetch images inside a
   display:none subtree, so the pages you are not looking at cost nothing, and
   nothing has to be rebuilt to page back to them. */
.dhcf-card.off{display:none}
.dhcf-pager{display:flex;align-items:center;justify-content:center;gap:10px;margin-top:10px;
  font-size:11px;opacity:.7}
.dhcf-pager button{background:var(--panel2);color:var(--bone);border:1px solid var(--line);
  border-radius:3px;padding:3px 10px;font:inherit;cursor:pointer}
.dhcf-pager button:disabled{opacity:.35;cursor:default}
.dhcf-pager button:not(:disabled):hover{border-color:var(--ochre);color:var(--ochre)}
.dhcf-card{border:1px solid var(--line);border-radius:3px;overflow:hidden;position:relative}
/* The one being edited, marked on the card as well as in the save bar --
   the bar is at the top of the page and the roster is beside the picker, so
   on a tall page they are nowhere near each other. */
.dhcf-card.editing{border-color:var(--ochre)}
.dhcf-card.editing .art::after{content:'EDITING';position:absolute;left:0;right:0;bottom:0;
  background:var(--ochre);color:var(--ink);font-size:8px;letter-spacing:.14em;
  text-align:center;padding:2px 0}
.dhcf-card .art{position:relative;aspect-ratio:1;background:var(--panel2);overflow:hidden;
  display:block;width:100%;padding:0;border:0;cursor:pointer}
.dhcf-card .art:hover{outline:1px solid var(--ochre);outline-offset:-1px}
.dhcf-card .art:focus-visible{outline:2px solid var(--ochre);outline-offset:-2px}
.dhcf-card .art img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain}
.dhcf-card .meta{padding:6px 8px}
.dhcf-card .nm{font-size:11.5px;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dhcf-card .sc{font-size:10px;opacity:.6;font-variant-numeric:tabular-nums}
.dhcf-card .sc.st{display:block;font-size:9px;opacity:.45;letter-spacing:.04em}
/* Sits in the panel's <h2>, which is a flex row ending in the collection
   link -- margin-left:auto on the link already pushes that to the right, so
   this only has to not stretch. */
.dhcf-sort{display:inline-flex;align-items:center;gap:6px;margin-left:14px;font-size:9.5px;
  letter-spacing:.12em;text-transform:uppercase;opacity:.6;font-weight:normal}
.dhcf-sort select{font:inherit;font-size:10px;letter-spacing:.04em;text-transform:none;
  background:var(--panel2);color:inherit;border:1px solid var(--line);border-radius:0;
  padding:3px 6px}
.dhcf-sort select:hover{border-color:var(--ochre)}
@media (max-width:560px){
  .dhcf-sort{margin-left:0;width:100%}
  .dhcf-sort select{flex:1;min-width:0}
}
.dhcf-card .firstb{color:var(--ochre);opacity:1;font-size:8.5px;letter-spacing:.12em;
  border:1px solid var(--ochre);border-radius:999px;padding:1px 5px;margin-left:4px}
.dhcf-card .acts{display:flex;gap:5px;padding:0 8px 8px}
/* The trash button does not share the 1fr the two word buttons take -- it is
   as wide as its icon, which is what gives Edit and Rename room to stay
   words. */
.dhcf-card .acts .dhcf-scrap{flex:0 0 auto;display:inline-flex;align-items:center;
  justify-content:center;padding:3px 6px}
.dhcf-card .acts .dhcf-scrap svg{width:11px;height:11px;display:block;
  fill:none;stroke:currentColor;stroke-width:1.3;stroke-linecap:round;stroke-linejoin:round}
/* Minted: the number is on chain, so there is nothing to release. Dimmed and
   not-allowed rather than hidden -- a control that vanishes reads as a bug,
   and the title says why it is off. */
.dhcf-card .acts .dhcf-scrap[disabled]{opacity:.32;cursor:not-allowed}
.dhcf-card .acts button{flex:1;font:inherit;font-size:9px;letter-spacing:.08em;text-transform:uppercase;
  padding:4px;cursor:pointer;background:none;border:1px solid var(--line);border-radius:2px;color:inherit}
.dhcf-card .acts button:hover{border-color:var(--ochre);color:var(--ochre)}
.dhcf-lb{width:100%;border-collapse:collapse;font-size:12px}
.dhcf-lb th{text-align:left;font-size:9px;letter-spacing:.12em;text-transform:uppercase;opacity:.55;padding:4px 6px}
.dhcf-lb td{padding:5px 6px;border-top:1px solid var(--line);font-variant-numeric:tabular-nums}
.dhcf-lb .r{width:26px;opacity:.6}
/* Breathing room when a Fighter card scrolls the assembler to the top -- see
   the .art click handler. Flush against the viewport edge reads as cut off. */
.dhcf-wrap .shell{scroll-margin-top:12px}
/* margin BELOW now, not above: it leads the assembler rather than trailing
   it. The .dhcf-stats strip above supplies its own spacing. */
.dhcf-save{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:12px 0}
.dhcf-save input{flex:1;min-width:170px;font:inherit;font-size:12px;padding:7px 9px;border-radius:2px;
  background:var(--ink);border:1px solid var(--line);color:inherit}
.dhcf-save button{font:inherit;font-size:11px;letter-spacing:.08em;text-transform:uppercase;padding:8px 16px;
  cursor:pointer;border-radius:2px;background:var(--ochre);border:1px solid var(--ochre);color:var(--ink)}
.dhcf-save button:hover{filter:brightness(1.12)}
.dhcf-save button:disabled{background:transparent;border-color:var(--line);color:var(--dim);cursor:not-allowed;filter:none}
.dhcf-say{font-size:11.5px;min-height:16px;opacity:.85}
</style>
<?php /* The gradient layer. It has to come after this page's inline
         stylesheet: a <link> cannot outrank one. One line to revert. */ ?>
<?php include __DIR__ . '/polish-dhc.php'; ?>

<div class="dhcf-wrap">

<?php /* The banner, with the page strip in the top of it and this masthead
         in the bottom -- see dhc-hero.php. */ ?>
<?php require_once __DIR__ . '/dhc-hero.php'; dhc_hero_open('dhcfighters-hero', 'fighters'); ?>

  <div class="dhcf-masthead">
    <div class="dhcf-intro">
      <div class="dhcf-head">
        <h1>DHC Fighters</h1>
        <span class="sub"><?php echo dhcf_collection_link(); ?> &middot; art by <?php echo dhcf_artist_link(); ?></span>
      </div>
      <?php /* ONE paragraph. The subtitle above already says "art by Maxingo", so a
               second sentence establishing that was repeating itself, and the rights
               notice does not need its own block to be read -- it needs to be short,
               unambiguous, and to point somewhere. */ ?>
      <?php /* COLLAPSED ON A PHONE, not removed. It is six lines of prose above
               the thing people came to use, and on a narrow screen that is the
               whole first screenful. But it is not only prose: the second half
               is the rights notice -- what you assemble is not an NFT, earning
               a trait is not ownership -- and that does not get quietly
               dropped on the device most people read the page on. A <details>
               puts it one tap away instead of none.
               Open in the markup and closed by the script below, so with no
               JavaScript at all a phone gets the full text rather than a
               notice it cannot reach. The summary is hidden on desktop, where
               this renders exactly as the paragraph it was. */ ?>
      <details class="dhcf-note" id="dhcfNote" open>
        <summary>What this is, and what it is not</summary>
        <p>
        Earn traits by playing across the platform, then assemble and save Fighters &mdash; your
        best fighter's rarity score sets your place on the leaderboard, and everything you save
        joins the <a href="dhcgallery.php">Fighter Collection</a> for every staker to browse.
        Rarity comes from the original NFT collection: how many of the 226 minted Fighters
        actually wear that trait. <?php echo dhcf_artist_link(); ?> shared
        the art so this could be built, and what you assemble here is <b>not an NFT</b> &mdash; it
        cannot be minted, and earning a trait gives you no ownership of the artwork. The genuine,
        ownable Fighters are from the <?php echo dhcf_collection_link('official NFT collection'); ?>.
        </p>
      </details>
      <script>
        /* Inline and immediately after the element, so it collapses before
           first paint rather than flashing the full text and then folding.
           The listener is for rotation and for a desktop window dragged
           narrow: without it the state is decided once at load and a phone
           turned sideways keeps whichever one it started with. Once a reader
           has opened or closed it themselves, their choice is left alone. */
        (function () {
          var n = document.getElementById('dhcfNote');
          if (!n || !window.matchMedia) return;
          var mq = window.matchMedia('(max-width:700px)');
          var touched = false;
          n.addEventListener('toggle', function () { touched = true; });
          function sync() { if (!touched) { n.open = !mq.matches; } }
          sync();
          if (mq.addEventListener) mq.addEventListener('change', sync);
          else if (mq.addListener) mq.addListener(sync);
        })();
      </script>
    </div>

    <div class="dhcf-stats">
      <div class="dhcf-stat"><b><?php echo (int)$dhcf_owned_n; ?></b><span>Traits held</span></div>
      <div class="dhcf-stat"><b><?php echo (int)$dhcf_free_n; ?></b><span>Unused</span></div>
      <div class="dhcf-stat"><b><?php echo count($dhcf_roster); ?></b><span>Fighters</span></div>
      <div class="dhcf-stat"><b><?php echo number_format($dhcf_best); ?></b><span>Best score</span></div>
      <div class="dhcf-stat"><b><?php echo htmlspecialchars($dhcf_next); ?></b><span>Next number</span></div>
      <a class="dhcf-stat" href="dhcgallery.php"
         title="Every Fighter assembled on the platform &mdash; <?php
           echo number_format($dhcf_coll_n) . ' built by ' . number_format($dhcf_coll_u)
              . ' staker' . ($dhcf_coll_u === 1 ? '' : 's'); ?>"><b><?php echo number_format($dhcf_coll_n); ?></b><span>Collection &rsaquo;</span></a>
    </div>
  </div>
  <?php dhc_hero_close(); ?>

  <?php
  /*
   * THE ROSTER GOES IN THE PICKER COLUMN, not in the grid below.
   *
   * The picker is as tall as the stage beside it -- canvas, buttons, ranks
   * and the whole draw-order list -- and one slot's worth of thumbnails
   * almost never reaches the bottom of that. On Torso it left most of a
   * screen of empty panel. The roster is the right thing to put there: it is
   * the character select, and choosing who to work on then dressing them is
   * one movement, not two parts of the page.
   *
   * Buffered into a string and handed to the assembler rather than included
   * after it, because dhc-assembler.php has to stay something dhcsandbox.php
   * can include with no roster, no session and no database. See $dhca_aside
   * there.
   */
  /* dhcf_art_dir(), not the assembler's own $dhc_base: that is set inside
     dhc-assembler.php, which has not run yet at this point. Reading it here
     is what put "Undefined variable $dhc_base" into the alt text of every
     roster card. Same function the assembler itself now calls. */
  $dhc_base = dhcf_art_dir();
  ob_start();
  ?>
    <div class="dhcf-panel dhcf-aside">
      <h2>Your Fighters<?php if (count($dhcf_roster) > 1): ?><label class="dhcf-sort"><span>Sort</span><select id="dhcfSort">
            <option value="newest">Newest</option>
            <option value="oldest">Oldest</option>
            <option value="rarest">Rarest</option>
            <option value="commonest">Least rare</option>
            <option value="deadliest">Deadliest</option>
            <option value="toughest">Toughest</option>
            <?php /* THE FOURTH AXIS, which this list was missing. dhcf_rank_axes()
                     names four -- Rarest, Deadliest, Toughest, Hardest hitting --
                     and the Collection offers all four; this offered three. It went
                     unnoticed because Deadliest used to sort on POW alone, so the
                     missing axis was the one quietly being served under the wrong
                     name. Fixing that left the page with no way to sort on POW at
                     all, which is what makes this the other half of the same
                     change. */ ?>
            <option value="hardest">Hardest hitting</option>
            <option value="name">Name</option>
          </select></label><?php endif; ?><a href="dhcgallery.php?mine=1">In the collection &rsaquo;</a></h2>
      <div class="body">
        <?php if (!$dhcf_roster): ?>
          <p style="font-size:12px;opacity:.6;margin:2px 0">Nothing saved yet.</p>
        <?php else: ?>
        <div class="dhcf-roster">
          <?php foreach ($dhcf_roster as $f): ?>
            <?php /* Every sortable fact as a data attribute. The sort is
                     client-side because the roster is already fully rendered
                     and paged in the browser -- see the pager comment in the
                     script block -- and a round trip to reorder cards that
                     are all here already would be pure latency. */ ?>
            <div class="dhcf-card<?php echo ($dhcf_edit === (int)$f['id']) ? ' editing' : ''; ?>" data-id="<?php echo (int)$f['id']; ?>"
                 data-score="<?php echo (int)$f['rarity_score']; ?>"
                 data-pow="<?php echo (int)$f['pow']; ?>"
                 data-hp="<?php echo (int)$f['hp']; ?>"
                 data-created="<?php echo (int)strtotime($f['created_at']); ?>"
                 data-name="<?php echo htmlspecialchars($f['display'], ENT_QUOTES); ?>"
                 data-traits="<?php echo htmlspecialchars(json_encode($f['traits']), ENT_QUOTES); ?>">
              <?php /*
                * CLICKING A FIGHTER EDITS IT. It used to only LOAD the build
                * onto the canvas, which looked identical to editing and was
                * not: the traits were still committed to that Fighter, so the
                * picker greyed them out and Save refused. You then had to
                * find the Edit link to do the thing you had already asked
                * for.
                *
                * Worse, the two states could disagree. Editing Fighter A and
                * then clicking Fighter B swapped the canvas to B's build
                * while the page was still editing A -- so Save would have
                * made A into a copy of B, and failed on the duplicate trait
                * set with a message about something the player never asked
                * to do.
                *
                * One meaning now: click a Fighter and you are editing that
                * Fighter. A real button, not a div with a handler, so it is
                * reachable by keyboard like the control it is.
                */ ?>
              <button type="button" class="art" data-edit="<?php echo (int)$f['id']; ?>"
                      title="Edit <?php echo htmlspecialchars($f['display']); ?>"<?php
                      echo ($dhcf_edit === (int)$f['id']) ? ' aria-current="true"' : ''; ?>>
                <?php
                  /* dhcf_layer_order(), not dhcf_slots(): the raw slot order
                     ignores every exception, so a Fighter wearing Code Sea
                     Predator or Xlon's Black Fire rendered one way here, another
                     on the canvas, and a third in Discord. One function decides
                     draw order everywhere. */
                  foreach (dhcf_layers($f['traits'], __DIR__ . '/' . $dhc_base) as $L) {
                      $st = trim(($L['nudge'] ? 'transform:translateY(' . $L['nudge'] . '%);' : '')
                                 . dhcf_layer_clip_css($L['clip']));
                      echo '<img loading="lazy" alt=""'
                         . ($st ? ' style="' . $st . '"' : '')
                         . ' src="' . htmlspecialchars($dhc_base . '/250/' . $L['cat'] . '/' . $L['slug'] . '.png') . '">';
                  }
                ?>
              </button>
              <div class="meta">
                <span class="nm"><?php echo htmlspecialchars($f['display']); ?></span>
                <?php /* No FIRST badge: a trait set can only exist once now, so
                         every Fighter would wear one and a badge everything has
                         says nothing. See dhcf_save_fighter(). */ ?>
                <?php /* POW and HP are on the card because otherwise "sort by
                         deadliest" reorders the grid on a number the player
                         cannot see, which reads as the sort being broken. */ ?>
                <span class="sc"><?php echo number_format((int)$f['rarity_score']); ?> pts</span>
                <span class="sc st"><?php echo (int)$f['pow']; ?> POW &middot; <?php echo (int)$f['hp']; ?> HP</span>
              </div>
              <?php /* NO EDIT LINK. Clicking the Fighter IS editing it -- see the
                       note on .art above. A second control for the thing the
                       whole card already does was the source of the confusion
                       rather than a way out of it. */ ?>
              <div class="acts">
                <button type="button" class="dhcf-rename">Rename</button>
                <?php /* An icon, because the word does not fit. "Disassemble" was
                         already the longest label in a three-control row, and in
                         the picker column the cards are ~96px wide -- it rendered
                         as "DISA". A clipped word is worse than no word: it reads
                         as a layout fault and says nothing about what the button
                         does. An inline SVG rather than the 🗑 emoji, which is a
                         different shape, weight and colour on every platform and
                         would not take currentColor on hover. The name survives
                         in title and aria-label, and the confirm still spells
                         out what disassembly costs. */ ?>
                <?php /* MINTED FIGHTERS CANNOT BE DISASSEMBLED. Their number is on
                         chain, and releasing it would hand the same asset name to
                         whatever gets built next. The server refuses it either way;
                         this is so the button says so before it is pressed. */
                      $f_minted = !empty($f['minted']);
                      $f_scrap_label = $f_minted
                        ? htmlspecialchars($f['display']) . ' is minted, so it cannot be disassembled'
                        : 'Disassemble ' . htmlspecialchars($f['display']); ?>
                <button type="button" class="dhcf-scrap" title="<?php echo $f_scrap_label; ?>"
                        <?php if ($f_minted) echo 'disabled data-minted="1" '; ?>
                        aria-label="<?php echo $f_scrap_label; ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M6.5 1.5h3M2.5 3.5h11M4.5 3.5l.7 10a1 1 0 0 0 1 .95h3.6a1 1 0 0 0 1-.95l.7-10M6.8 6.3v5.4M9.2 6.3v5.4"/></svg></button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="dhcf-pager" id="dhcfPager" style="display:none">
          <button type="button" id="dhcfPrev">&lsaquo; Prev</button>
          <span id="dhcfPageLbl"></span>
          <button type="button" id="dhcfNext">Next &rsaquo;</button>
        </div>
        <?php endif; ?>
      </div>
    </div>

  <?php
  $dhca_aside = ob_get_clean();
  ?>

  <?php /* ABOVE THE ASSEMBLER, NOT BELOW IT. It used to sit under the shell,
           which on a wide screen put it beneath the draw-order list on one
           side and twenty roster cards on the other -- the one control the
           whole page exists to reach, in the busiest place on it. Here it is
           the first thing under the header, on its own line, with nothing
           else competing. It still acts on whatever is on the canvas; being
           above it changes nothing but where you look for it. */ ?>
  <div class="dhcf-save<?php echo $dhcf_editing ? ' editing' : ''; ?>">
    <?php if ($dhcf_editing): ?>
      <?php /* No name field: an edit keeps the Fighter's name, which is most of
               the reason to edit rather than rebuild. Rename is its own button
               on the card. */ ?>
      <span class="dhcf-editing">Editing <b><?php echo htmlspecialchars($dhcf_editing['display']); ?></b>
        &middot; keeps its number and name</span>
      <button type="button" id="dhcfSave" data-edit="<?php echo (int)$dhcf_editing['id']; ?>">Update Fighter</button>
      <a class="dhcf-cancel" href="dhcfighters.php">Cancel</a>
    <?php else: ?>
      <?php /*
       * THE AUTOFILL ATTRIBUTES ARE A BUG FIX, NOT TIDINESS.
       *
       * Reported: on a phone, typing a name drops the page to the very
       * bottom after EVERY keystroke, so the name has to be typed blind
       * and the player scrolls back up to save. That is enough friction
       * to stop anybody naming a Fighter on a phone at all.
       *
       * iOS decides a text field wants Contacts autofill from its id,
       * its name and its placeholder -- and this one is id="dhcfName"
       * with a placeholder that opens on the word "Name", which is
       * about as strong a signal as it is possible to send. The
       * AutoFill strip then appears and disappears above the keyboard
       * as the suggestion changes, the visual viewport resizes under
       * it, and Safari re-runs its scroll-the-focused-field-into-view
       * on a page whose height just moved.
       *
       * autocomplete="off" alone is routinely ignored for fields that
       * LOOK like a person's name, so the heuristic is answered rather
       * than argued with: the field is declared a one-off value
       * (autocomplete="off" plus a name that is not a person's), the
       * correction machinery that drives the strip is turned off, and
       * the placeholder no longer opens on "Name".
       *
       * autocapitalize stays on words -- that one is wanted here.
       */ ?>
      <input type="text" id="dhcfName" name="dhcf-callsign" maxlength="48"
             autocomplete="off" autocorrect="off" spellcheck="false"
             autocapitalize="words" enterkeyhint="done"
             placeholder="Call this Fighter something (optional &mdash; defaults to <?php echo htmlspecialchars($dhcf_next); ?>)">
      <button type="button" id="dhcfSave">Save Fighter</button>
    <?php endif; ?>
    <span class="dhcf-say" id="dhcfSay"></span>
  </div>

  <?php include __DIR__ . '/dhc-assembler.php'; ?>

  <?php
    /* The Collection's own Fighter panel, shown here the moment a save
       lands so the thing you just built can be looked at, downloaded and
       posted without going to find it. NOT deep-linked: this page does not
       own the ?fighter= URL, and rewriting the address to dhcgallery.php
       would send a refresh somewhere else. */
    $dhcm_user = $dhcf_user; $dhcm_base = $dhc_base; $dhcm_deeplink = false;
    include __DIR__ . '/dhc-fighter-modal.php';
  ?>

  <div class="dhcf-panels">

    <?php /* SECOND, between the roster and the ladder. It was a full-width
             block below the panels, so on a wide screen you scrolled past
             two half-empty ladders to reach the one thing that answers
             "what should I play next" -- and putting it third would have
             left it last in reading order for the same reason. It sits
             beside the roster because the two are read together: what you
             have, and where the next piece comes from. */ ?>
    <?php /* id="drops" is the DHC strip's mobile-only Games shortcut target
             -- see dhc-nav.php. scroll-margin-top keeps the panel heading
             clear of the top edge when it lands. */ ?>
    <div class="dhcf-panel dhcf-games" id="drops">

      <?php
        /*
         * WHERE TRAITS COME FROM -- shown always, not just to an empty
         * account. It is the answer to "what should I play next", which a
         * player with 40 traits asks more often than one with none, and the
         * counts turn it from a legend into a progress list.
         */
      ?>
      <h2>Where traits drop
        <span><?php echo (int)$dhcf_distinct; ?>/<?php echo (int)$dhcf_all; ?></span>
      </h2>
      <?php /* SAID OUT LOUD. A list that quietly pays something different
               every day reads as a bug the first time somebody notices. */ ?>
      <p class="dhcf-rot">Which game pays which trait <b>changes every day</b>.
         This is today's spread; come back tomorrow for a different one.</p>
      <ul>
      <?php foreach ($GLOBALS['DHCF_GAMES'] as $gkey => $g):
          // A source flagged 'unlisted' still pays, and is still counted and
          // capped like any other -- it just does not belong in a list of games
          // to go and play. See DHCF_GAMES['dailystreak'].
          if (!empty($g['unlisted'])) continue;
          /* TODAY'S category, not the game's permanent one -- the eight
             rotate daily so no category is stuck behind a game somebody
             will not play. A player reads this list to decide what to go
             and play right now, so showing the static pairing would send
             them at the wrong game. */
          $cat   = dhcf_category_for($gkey);
          $wild  = ($cat === 'wildcard');
          $held  = $wild ? $dhcf_distinct : (isset($dhcf_cat_held[$cat])  ? $dhcf_cat_held[$cat]  : 0);
          $tot   = $wild ? $dhcf_all      : (isset($dhcf_cat_total[$cat]) ? $dhcf_cat_total[$cat] : 0);
          $pct   = $tot ? round($held / $tot * 100) : 0;
          $done  = ($tot && $held >= $tot);
        ?>
        <li<?php echo $done ? ' class="done"' : ''; ?>>
          <?php /* One click to the game that pays this category -- relative, because
                   the login cookie is host-only and an absolute link would drop the
                   session for anyone on the other hostname. */ ?>
          <a class="g" href="<?php echo htmlspecialchars($g['url']); ?>"><?php
             echo htmlspecialchars($g['label']); ?></a>
          <span class="c"><?php echo $wild ? 'any trait' : htmlspecialchars($cat); ?>
            <em><?php echo htmlspecialchars($g['trigger']); ?></em></span>
          <span class="n"><?php echo (int)$held; ?><i>/<?php echo (int)$tot; ?></i></span>
          <?php
            /* Drops left today. A trait hunter grinding a game that has nothing
               left to give is the frustration this whole table exists to
               prevent, so it says so rather than letting them find out by
               getting nothing. Counted off the same CURDATE() boundary the
               claim endpoint enforces. */
            $cap  = dhcf_cap($gkey);
            $used = isset($dhcf_today[$gkey]) ? $dhcf_today[$gkey] : 0;
            $left = max(0, $cap - $used);
            // A source whose real limit is not a daily count says so instead --
            // quoting "3 left today" for the 7-day streak promises three today.
            $note = isset($g['limit_note']) ? $g['limit_note'] : '';
            // CAP 0 IS NO DAILY CEILING, so $left is 0 and the plain
            // arithmetic below would read it as "none left today" -- telling
            // a player the one game with no limit is the one that is out.
            $uncapped = ($cap <= 0);
          ?>
          <span class="left<?php echo ($note || $left || $uncapped) ? '' : ' out'; ?>"><?php
            if ($note)       echo htmlspecialchars($note);
            elseif ($uncapped) echo 'no daily limit';
            elseif ($left)   echo $left . ' of ' . $cap . ' left today';
            else             echo 'none left today';
          ?></span>
          <span class="bar"><i style="width:<?php echo (int)$pct; ?>%"></i></span>
        </li>
      <?php endforeach; ?>
      </ul>
    </div>

    <?php /* ONE ladder panel, LAST. It used to be two panels side by side,
             which pushed "Where traits drop" below the fold on a desktop --
             and the two lists are the same four columns of the same table,
             so reading as two separate things was never right either.
             Monthly leads inside it because it is the short list and the
             live one; all-time fills whatever height the roster column
             creates. Last of the three because it is the only one that is
             about other people. */ ?>
    <div class="dhcf-panel dhcf-ladder">
      <h2>Ladder &mdash; best Fighter</h2>
      <div class="body">
        <div class="lb-sec">
          <h3>This month</h3>
          <?php echo dhcf_board_html($dhcf_lb_month); ?>
        </div>
        <div class="lb-sec lb-ath">
          <h3>All time</h3>
          <?php echo dhcf_board_html($dhcf_lb_ath); ?>
        </div>
      </div>
    </div>

  </div>
</div>

<?php
function dhcf_board_html($rows) {
	if (!$rows) return '<p style="font-size:12px;opacity:.6;margin:2px 0">No Fighters saved yet.</p>';
	$h = '<table class="dhcf-lb"><tr><th class="r">#</th><th>Player</th><th>Best</th><th>Fighters</th></tr>';
	$i = 0;
	foreach ($rows as $r) {
		$i++;
		$h .= '<tr><td class="r">' . $i . '</td><td>' . dhcf_user_label((int)$r['user_id']) . '</td>'
		    . '<td>' . number_format((int)$r['best_score']) . '</td>'
		    . '<td>' . (int)$r['fighters'] . '</td></tr>';
	}
	return $h . '</table>';
}
?>

<script>
(function () {
  /* ---- roster paging ----------------------------------------------------
     Hidden, not removed: every card carries its traits in a data attribute and
     its own Edit / Rename / Disassemble wiring, and rebuilding the grid per
     page would mean re-attaching all of it for no gain. */
  /* 20, not 12. In the picker column the cards sit at a 96px floor and run
     seven or more to a row, so a dozen was two rows and a pager -- more
     paging than choosing. */
  var PER_PAGE = 20, rpage = 0;
  var rcards = [].slice.call(document.querySelectorAll('.dhcf-card'));
  var rpager = document.getElementById('dhcfPager');
  function rpaint() {
    var n = Math.max(1, Math.ceil(rcards.length / PER_PAGE));
    if (rpage >= n) rpage = n - 1;
    if (rpage < 0) rpage = 0;
    rcards.forEach(function (c, i) {
      c.classList.toggle('off', Math.floor(i / PER_PAGE) !== rpage);
    });
    if (!rpager) return;
    rpager.style.display = n > 1 ? 'flex' : 'none';
    document.getElementById('dhcfPageLbl').textContent =
      'Page ' + (rpage + 1) + ' of ' + n + ' · ' + rcards.length + ' Fighters';
    document.getElementById('dhcfPrev').disabled = (rpage === 0);
    document.getElementById('dhcfNext').disabled = (rpage === n - 1);
  }
  if (rpager) {
    document.getElementById('dhcfPrev').addEventListener('click', function () { rpage--; rpaint(); });
    document.getElementById('dhcfNext').addEventListener('click', function () { rpage++; rpaint(); });
  }

  /* ---- roster sorting ---------------------------------------------------
     Reorders the same cards rather than re-rendering: they carry their own
     wiring and their own 250px layer stack, so moving the nodes keeps both.
     Every order ends with the same two tiebreaks, so equal Fighters never
     shuffle between sorts and the grid cannot appear to change at random. */
  /* Which Fighter this page is editing, 0 when building a new one. Server
     side it is $dhcf_edit; the card click reads it so clicking the one you
     are already editing does not reload and discard the canvas. */
  var EDITING = <?php echo (int)$dhcf_edit; ?>;

  /*
   * ARRIVING TO EDIT PUTS YOU AT THE ASSEMBLER, not at the top of the
   * document. Clicking a Fighter is a navigation now, and a fresh page load
   * starts above the header, the stats strip and the save bar -- so the
   * thing you just clicked would be off screen and you would scroll down to
   * find it. That is the same complaint the old canvas-swap scroll fixed,
   * and it came back the moment the click became a page change.
   *
   * No smooth behaviour: this is where the page should already have been,
   * not a journey. 'auto' lands before first paint rather than animating
   * from a position nobody chose to be at.
   */
  if (EDITING) {
    var shell = document.querySelector('.shell');
    if (shell) shell.scrollIntoView({ block: 'start' });
  }

  var rgrid = document.querySelector('.dhcf-roster');
  var rsort = document.getElementById('dhcfSort');
  var SORT_KEY = 'dhcf.roster.sort';

  function rnum(c, k) { var v = parseFloat(c.getAttribute('data-' + k)); return isNaN(v) ? 0 : v; }
  function rname(c) { return (c.getAttribute('data-name') || '').toLowerCase(); }
  function tiebreak(a, b) {
    return (rnum(b, 'score') - rnum(a, 'score')) || (rnum(b, 'created') - rnum(a, 'created'));
  }
  var ORDERS = {
    /* The server already hands them over newest-first, but say so explicitly
       -- the default must survive being switched away from and back. */
    newest:    function (a, b) { return rnum(b, 'created') - rnum(a, 'created') || tiebreak(a, b); },
    oldest:    function (a, b) { return rnum(a, 'created') - rnum(b, 'created') || tiebreak(a, b); },
    rarest:    function (a, b) { return rnum(b, 'score') - rnum(a, 'score') || tiebreak(a, b); },
    /* The one that answers "which should I work on": least rare FIRST. */
    commonest: function (a, b) { return rnum(a, 'score') - rnum(b, 'score') || tiebreak(a, b); },
    /*
     * HP x POW, WHICH IS WHAT DEADLIEST MEANS EVERYWHERE ELSE.
     *
     * This sorted on POW alone, so a word meant one thing on this page and
     * another on the Collection, in the Arena's Crew picker and in the rank
     * chips on the canvas above -- all three of which read it from
     * dhcf_rank_values(), where might = maxHp * power. POW alone is the
     * HARDEST HITTING axis; this list does not offer that one, so the
     * mislabelling had nothing to contradict it on screen.
     *
     * dhcfighters-config.php names the four axes in one place for exactly
     * this reason, in as many words: "Deadliest" meaning one thing on the
     * Collection and another on the canvas is the failure it prevents. The
     * roster sort was the one that never went through it.
     *
     * Computed here rather than read from a data-might attribute because
     * both halves are already on the card and a third attribute carrying
     * their product is a third thing that can disagree with them.
     */
    deadliest: function (a, b) {
      return (rnum(b, 'hp') * rnum(b, 'pow')) - (rnum(a, 'hp') * rnum(a, 'pow'))
          || tiebreak(a, b);
    },
    toughest:  function (a, b) { return rnum(b, 'hp') - rnum(a, 'hp') || tiebreak(a, b); },
    /* POW alone -- the `power` axis in dhcf_rank_axes(). This is what
       Deadliest used to do under the wrong label. */
    hardest:   function (a, b) { return rnum(b, 'pow') - rnum(a, 'pow') || tiebreak(a, b); },
    name:      function (a, b) { return rname(a).localeCompare(rname(b)) || tiebreak(a, b); }
  };

  function rapply(key, remember) {
    var cmp = ORDERS[key] || ORDERS.newest;
    rcards.sort(cmp);
    /* appendChild MOVES an existing node, so this reorders in place. */
    if (rgrid) rcards.forEach(function (c) { rgrid.appendChild(c); });
    rpage = 0;
    rpaint();
    /* Storage throws in a private window and can simply be unavailable; the
       sort has to work either way, so this is best-effort on both sides. */
    if (remember) { try { localStorage.setItem(SORT_KEY, key); } catch (e) {} }
  }

  if (rsort) {
    var saved = null;
    try { saved = localStorage.getItem(SORT_KEY); } catch (e) {}
    if (saved && ORDERS[saved]) { rsort.value = saved; rapply(saved, false); }
    rsort.addEventListener('change', function () { rapply(rsort.value, true); });
  }

  rpaint();

  /*
   * LAND ON THE ANCHOR, AND STILL BE THERE AFTER THE PAGE SETTLES.
   *
   * The DHC strip's mobile Games chip points at dhcfighters.php#drops, and
   * arriving from another page left you at the top of the page instead of at
   * the panel. The first attempt at this was honest about being a mitigation
   * rather than a diagnosis -- I could not reproduce it. Here is the
   * diagnosis, and it is an ORDERING BUG, which is why it only ever happened
   * to some people.
   *
   * The server renders EVERY roster card. rpaint() then hides all but one
   * page of 20 (.dhcf-card.off{display:none}), and it runs HERE, well after
   * the old landing code ran further up this same script. So the landing
   * measured a document containing the whole roster, scrolled down to where
   * #drops was in THAT document, and then rpaint() deleted most of the
   * height above it -- the browser clamps scrollTop to the new maximum and
   * you arrive at the top.
   *
   * With 20 Fighters or fewer nothing is hidden, nothing shrinks, and the
   * anchor works. That is exactly why it reproduced for a player with a deep
   * roster and not for me.
   *
   * So: land AFTER rpaint(), and then keep landing while the target is still
   * moving, because the roster art has no intrinsic size and each image that
   * resolves adds height above the panel. Bounded, and ABANDONED THE MOMENT
   * THE READER SCROLLS -- a retry loop that fights the person reading the
   * page is worse than the bug it fixes.
   */
  (function () {
    var hash = window.location.hash;
    if (!hash || hash.length < 2) return;
    var el;
    /* A hash is user-controllable and need not be a valid selector. */
    try { el = document.querySelector(hash); } catch (e) { return; }
    if (!el) {
      /* "The hash was there and the panel was not" is a completely different
         bug from "the scroll was undone", and telling them apart is the
         whole point of the readout. */
      if (window.location.search.indexOf('landdebug=1') > -1) {
        var miss = document.createElement('div');
        miss.setAttribute('style', 'position:fixed;left:6px;right:6px;bottom:6px;z-index:99999;'
          + 'background:#07111d;border:1px solid #e0705f;color:#e0705f;font:11px ui-monospace,'
          + 'monospace;padding:8px;border-radius:3px');
        miss.textContent = 'hash ' + JSON.stringify(hash) + ' but no element matches it';
        document.addEventListener('DOMContentLoaded', function () { document.body.appendChild(miss); });
      }
      return;
    }

    var done = false, until = Date.now() + 2000;
    function stop() { done = true; }
    /* Only a scroll the READER started counts. Our own scrollIntoView also
       fires scroll events, so the flag is set around each one. */
    var ours = false;
    window.addEventListener('wheel', stop, { passive: true });
    window.addEventListener('touchstart', stop, { passive: true });
    window.addEventListener('keydown', stop);
    window.addEventListener('scroll', function () { if (!ours) stop(); }, { passive: true });

    function land() {
      if (done) return;
      /* Correct only when it has actually drifted, so a frame where nothing
         moved costs one getBoundingClientRect and no scroll. */
      if (Math.abs(el.getBoundingClientRect().top) > 2) {
        ours = true;
        el.scrollIntoView({ block: 'start' });
        /* Cleared after the scroll event this generates has been dispatched. */
        setTimeout(function () { ours = false; }, 0);
      }
      /* NO EARLY EXIT ON "it looks right now". The whole failure mode is a
         layout that is correct at one moment and not at the next, so
         stopping the moment it looks settled is stopping exactly when the
         old version did. It runs to the deadline, or until the reader takes
         over -- about 120 frames of one rect read, which is nothing. */
      if (Date.now() < until) requestAnimationFrame(land);
      else stop();
    }
    land();
    /* The watch does NOT depend on this firing: if load has already gone by
       the time this script runs, the rAF loop above still corrects. That is
       the difference from the previous version, whose only correction was
       this listener. */
    window.addEventListener('load', function () {
      if (done) return;
      until = Math.max(until, Date.now() + 400);
      requestAnimationFrame(land);
    });

    /*
     * ?landdebug=1 PRINTS WHAT HAPPENED, because this is the third attempt
     * at this bug and the first two were reasoned from the source and
     * shipped wrong. It only ever reproduced on somebody else's phone, and
     * a phone is where a console is least reachable, so the readout goes on
     * the page.
     *
     * Nothing renders without the parameter, and it reports only geometry.
     */
    if (window.location.search.indexOf('landdebug=1') > -1) {
      var dbg = document.createElement('div');
      dbg.setAttribute('style', 'position:fixed;left:6px;right:6px;bottom:6px;z-index:99999;'
        + 'background:#07111d;border:1px solid #2a4a63;color:#c7d3dc;font:11px/1.45 ui-monospace,'
        + 'monospace;padding:8px;border-radius:3px;white-space:pre-wrap');
      document.body.appendChild(dbg);
      var t0 = Date.now();
      (function tick() {
        dbg.textContent =
            'hash ' + JSON.stringify(window.location.hash)
          + '\ntarget found: yes'
          + '\nscrollY ' + Math.round(window.pageYOffset)
          + '  panel top ' + Math.round(el.getBoundingClientRect().top)
          + '\ndoc height ' + document.documentElement.scrollHeight
          + '  viewport ' + window.innerHeight
          + '\nroster cards ' + document.querySelectorAll('.dhcf-card').length
          + ' of which hidden ' + document.querySelectorAll('.dhcf-card.off').length
          + '\nwatch ' + (done ? 'stopped' : 'running') + '  t+' + (Date.now() - t0) + 'ms';
        if (Date.now() - t0 < 8000) setTimeout(tick, 200);
      })();
    }
  })();

  var say = document.getElementById('dhcfSay');
  /*
   * ONE LINE, TWO WRITERS. syncSave() puts a dim "needs a background" note
   * there; msg() puts a save result there. They used to arbitrate by
   * SNIFFING style.opacity -- syncSave only cleared its own note if the
   * opacity still read '.6' -- which is not state, it is a guess about who
   * wrote last, and it is wrong as soon as anything else touches the
   * element. A note left behind that way sits under an ENABLED Save button
   * telling you a background is missing while one is plainly on the canvas.
   *
   * A flag instead, so each writer knows whether the text is still theirs.
   */
  var sayIsNote = false;

  function msg(t, good) {
    say.textContent = t;
    say.style.color = good ? 'var(--ochre)' : '#ff5c5c';
    say.style.opacity = '';
    sayIsNote = false;
  }

  /* The assembler exposes its current selection on window.DHC_SELECTION -- the
     save button reads it rather than the DOM, so what gets stored is exactly
     what the renderer was told to draw. */
  /* Mirrors DHCF_REQUIRED server-side. The server is the authority; this exists
     so the button can say what is missing instead of letting you click into a
     rejection. */
  var REQUIRED = <?php echo json_encode(DHCF_REQUIRED); ?>;
  var saveBtn  = document.getElementById('dhcfSave');

  /* Declared here rather than beside the watcher further down, because
     syncSave() reads nameTaken and runs on load: a `var` that is hoisted but
     not yet assigned is undefined, which is not '' and would disable Save on
     a fresh page. And after saveBtn, which editingId reads. */
  var nameEl    = document.getElementById('dhcfName');
  var editingId = saveBtn ? saveBtn.getAttribute('data-edit') : '';
  var nameTaken = '';

  function missingRequired() {
    var sel = (window.DHC_SELECTION && window.DHC_SELECTION()) || {};
    return REQUIRED.filter(function (slot) { return !sel[slot]; });
  }

  /* Kept in step with the canvas: every paint re-checks, so the button state
     always describes the Fighter actually on screen. */
  function syncSave() {
    var missing = missingRequired();
    // Unaffordable traits block a save too, not just missing slots. Randomize
    // could otherwise leave a build on the canvas that looked saveable and was
    // refused by the server -- the button has to reflect what will happen.
    var issues = (window.DHC_SELECTION_ISSUES && window.DHC_SELECTION_ISSUES()) || [];

    saveBtn.disabled = missing.length > 0 || issues.length > 0 || nameTaken !== '';

    var note = '';
    if (missing.length) note = 'Needs a ' + missing.join(', ') + ' to save.';
    else if (issues.length) note = issues[0].why;
    /* Last, so a half-built Fighter is told what it still needs before it is
       told about the name -- the parts are the blocking problem, the name is
       the one they can fix while they keep building. */
    else if (nameTaken !== '') note = nameTaken;

    saveBtn.title = note || 'Save this Fighter';
    if (note) {
      say.textContent = note;
      say.style.color = '';
      say.style.opacity = '.6';
      sayIsNote = true;
    } else if (sayIsNote) {
      say.textContent = ''; say.style.opacity = ''; sayIsNote = false;
    }
  }
  syncSave();
  /*
   * RE-CHECK ON MORE THAN CLICKS. A click covers picking a trait and hitting
   * Randomize, but not a build arriving from ?build= or from an edit
   * preload, not a keyboard pick, and not the layer drag. Anything that can
   * change what is on the canvas has to be able to leave the note and the
   * button agreeing with it -- otherwise the first wrong state sticks until
   * the player happens to click something.
   */
  document.addEventListener('click',   function () { setTimeout(syncSave, 0); });
  /*
   * NOT FOR THE NAME FIELD. This listener is here to catch a trait
   * picked with the keyboard, and a keystroke in the name box can
   * never change what is on the canvas -- so re-running the whole
   * check, and rewriting the note under the save bar, on every letter
   * of a name is work that can only ever move the layout under a
   * focused input on a phone. Costs nothing to skip.
   */
  document.addEventListener('keyup',   function (e) {
    if (e.target && e.target.id === 'dhcfName') return;
    setTimeout(syncSave, 0);
  });
  document.addEventListener('change',  function () { setTimeout(syncSave, 0); });
  document.addEventListener('dragend', function () { setTimeout(syncSave, 0); });
  /* And once more after everything has settled, for a canvas the assembler
     filled in during its own init rather than in response to anything. */
  window.addEventListener('load', function () { setTimeout(syncSave, 0); });

  /*
   * IS THE NAME FREE? Asked as it is typed.
   *
   * Fighter names are unique and the server is where that is enforced, in
   * the same transaction as the trait-combination check. But a rule only
   * discovered at the moment of saving is a rule that costs the player the
   * whole build first -- they pick nine traits, name it, press Save and are
   * told the name belongs to somebody else. So the answer is fetched while
   * they are still in the field, and the Save button carries it.
   *
   * Debounced, and every reply checks the field still holds the name it
   * asked about: two requests in flight can land out of order, and the
   * slower one must not overwrite the newer answer.
   */
  var nameTimer = null;
  if (nameEl) {
    nameEl.addEventListener('input', function () {
      if (nameTimer) clearTimeout(nameTimer);
      /* Clear immediately. Holding a stale refusal while they edit the name
         keeps the button disabled against a name nobody has yet checked. */
      if (nameTaken !== '') { nameTaken = ''; syncSave(); }
      var asked = nameEl.value;
      if (asked.trim() === '') return;
      nameTimer = setTimeout(function () {
        fetch('ajax/dhc-name-available.php', {
          method: 'POST', credentials: 'same-origin',
          headers: {'Content-Type': 'application/x-www-form-urlencoded'},
          body: 'name=' + encodeURIComponent(asked) +
                (editingId ? '&id=' + encodeURIComponent(editingId) : '')
        }).then(function (r) { return r.json(); })
          .then(function (d) {
            if (nameEl.value !== asked) return;          /* a newer answer wins */
            nameTaken = (d && d.ok && !d.available) ? d.short : '';
            syncSave();
          })
          .catch(function () { /* advisory: the save still checks */ });
      }, 400);
    });
  }

  saveBtn.addEventListener('click', function () {
    var sel = (window.DHC_SELECTION && window.DHC_SELECTION()) || {};
    if (!Object.keys(sel).length) { msg('Pick some traits first.', false); return; }
    var missing = missingRequired();
    if (missing.length) { msg('A Fighter needs a ' + missing.join(', ') + '.', false); return; }
    var issues = (window.DHC_SELECTION_ISSUES && window.DHC_SELECTION_ISSUES()) || [];
    if (issues.length) { msg(issues[0].why, false); return; }
    var btn = saveBtn; btn.disabled = true;

    /* Editing an existing Fighter or creating a new one -- same canvas, same
       validation, different endpoint. The id on the button is the whole
       difference, and it is only there in edit mode. */
    var editId = editingId;
    var url    = editId ? 'ajax/dhc-update-fighter.php' : 'ajax/dhc-save-fighter.php';
    var body   = 'traits=' + encodeURIComponent(JSON.stringify(sel)) +
                 (editId ? '&id=' + encodeURIComponent(editId)
                         : '&name=' + encodeURIComponent(nameEl ? nameEl.value : ''));
    msg(editId ? 'Updating...' : 'Saving...', true);

    fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: body
    }).then(function (r) { return r.json(); })
      .then(function (d) {
        btn.disabled = false;
        if (d.ok) {
          // The originality bonus is worth naming, or it just looks like the
          // score came out higher than the traits explain.
          var line;
          if (editId) {
            line = d.display + ' updated — ' + d.score + ' pts';
          } else {
            /* No "first to build this" any more: a trait set can only exist
               once, so saying it of every save says nothing. */
            line = 'Saved as ' + d.display + ' — ' + d.score + ' pts';
          }
          msg(line, true);

          /*
           * SHOW WHAT WAS JUST BUILT. The page used to reload 900ms later,
           * which threw away the one moment the player most wants to look
           * at the thing -- and left Download and Share somewhere they had
           * to go and find. Same panel as the Collection, opened here.
           *
           * The reload still happens, on close, because the roster and the
           * trait counts behind the panel are now stale. Closing it is the
           * natural end of "I made this", so it is a better place for the
           * page change than a timer the player cannot see.
           *
           * A failure to fetch the panel must not strand them: fall back to
           * exactly the old behaviour.
           */
          var after = function () {
            if (editId) location.href = 'dhcfighters.php';
            else location.reload();
          };
          if (!d.serial || !window.DHC_MODAL) { setTimeout(after, 900); return; }
          fetch('ajax/dhc-fighter.php?serial=' + encodeURIComponent(d.serial), {
            credentials: 'same-origin'
          }).then(function (r) { return r.json(); })
            .then(function (p) {
              if (!p || !p.ok || !p.fighter) { setTimeout(after, 900); return; }
              window.DHC_MODAL.onClose = after;
              window.DHC_MODAL.open(p.fighter);
            })
            .catch(function () { setTimeout(after, 900); });
        }
        else { msg(d.message || 'Could not save.', false); syncSave(); }
      })
      .catch(function () { btn.disabled = false; msg('Network error.', false); });
  });

  /*
   * Click a saved Fighter to EDIT it. A navigation, not a canvas swap: the
   * server has to free that Fighter's own traits back to it (see
   * dhcf_available's $ignore_id) before the picker can offer them, and that
   * is the whole difference between looking at a build and being able to
   * save one.
   *
   * Already editing this one? Then there is nothing to do, and reloading
   * would throw away whatever changes are on the canvas.
   */
  document.querySelectorAll('.dhcf-card .art').forEach(function (art) {
    art.addEventListener('click', function () {
      var id = art.getAttribute('data-edit');
      if (!id || String(id) === String(EDITING)) return;
      location.href = 'dhcfighters.php?edit=' + encodeURIComponent(id);
    });
  });

  /*
   * RENAME. Fighter names are unique, so this can be refused -- and before
   * the rule existed the handler ignored the answer entirely, which meant a
   * name that could not be saved looked exactly like one that was until the
   * next page load put the old one back.
   *
   * On a refusal it reopens the prompt seeded with what they typed, with the
   * reason above it. Starting from blank after being told no is the part
   * that makes a unique-name rule feel like an argument.
   */
  function renameFighter(card, seed, why) {
    var label = 'Name for this Fighter (blank to use its number):';
    var name  = prompt(why ? why + '\n\n' + label : label, seed);
    if (name === null) return;
    fetch('ajax/dhc-rename-fighter.php', {
      method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: 'id=' + card.dataset.id + '&name=' + encodeURIComponent(name)
    }).then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok) { card.querySelector('.nm').textContent = d.display; return; }
        renameFighter(card, name, d.message || 'Could not save that name.');
      })
      .catch(function () { alert('Network error.'); });
  }

  document.querySelectorAll('.dhcf-rename').forEach(function (b) {
    b.addEventListener('click', function () {
      var card = b.closest('.dhcf-card');
      renameFighter(card, card.querySelector('.nm').textContent, '');
    });
  });

  document.querySelectorAll('.dhcf-scrap').forEach(function (b) {
    b.addEventListener('click', function () {
      var card = b.closest('.dhcf-card');
      /* Names Edit explicitly. Until it existed, disassembly was the only way
         to change a Fighter at all, so reaching for it to tweak one is the
         habit players arrive with -- and this is the point where it costs them
         the number permanently. */
      if (!confirm('Disassemble ' + card.querySelector('.nm').textContent +
                   '?\n\nThis removes the character for good. Its traits return to your ' +
                   'unused pile and its number goes back in the pool.\n\n' +
                   'To change it instead, use Edit — that keeps the number and name.')) return;
      fetch('ajax/dhc-delete-fighter.php', {
        method: 'POST', credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'id=' + card.dataset.id
      }).then(function (r) { return r.json(); })
        .then(function (d) {
          /* A minted Fighter cannot be disassembled -- its number is on chain
             and releasing it would hand the same asset name to a different
             character. The refusal used to land here and do nothing, so the
             button looked broken rather than refused. */
          if (d.ok) { location.reload(); return; }
          alert(d.message || 'Could not disassemble that Fighter.');
        })
        .catch(function () { alert('Network error.'); });
    });
  });
})();
</script>

<script type="text/javascript" src="skulliance.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php
$conn->close();
?>
</html>
