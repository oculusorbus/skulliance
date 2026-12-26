<?php
include_once 'db.php';
include 'message.php';
// Verify includes Webhooks
include 'verify.php';
include 'skulliance.php';
include 'header.php';
require_once __DIR__ . '/realms-lib.php';   // the locations panel, as data
require_once __DIR__ . '/lib/realm-preview.php';  // the admin's newcomer view

/*
 * FULL-SCREEN LOADER, FLUSHED BEFORE A SINGLE QUERY RUNS.
 *
 * Realms is a heavy page -- seven locations, each priced by its own quote,
 * plus the map data, the raid lists and the soldier roster -- and it showed
 * nothing at all until the whole lot landed. Worse, the panel painted
 * unstyled on the way (the item icons have no width of their own), so the
 * first thing a player saw was a screenful of giant circles.
 *
 * Same loader as missions.php, for the same reasons, including the ones its
 * header argues at length: the bar FILLS rather than sweeping, because a bar
 * creeping toward an end reads as a page arriving and a shuttle reads as
 * nothing happening. It eases out to 90% and is driven to 100% on arrival,
 * so it completes rather than vanishing mid-stride.
 *
 * Printed here, immediately after header.php, and flushed -- everything
 * below this line is work the player would otherwise be staring at a blank
 * screen through.
 */
?>
<?php
/*
 * PRELOAD THE SEVEN ITEM ICONS.
 *
 * They were <img> tags -- the same seven files fetched once in the strip and
 * once per location, 56 requests for 7 images, and on a phone a different one
 * failed to arrive on every load. As CSS backgrounds that is 7 requests, but
 * a background-image is fetched at LOWER priority than an in-viewport <img>,
 * and this page carries 162 images of which 52 are eager. So the count
 * problem was fixed and the icons went to the back of the queue instead --
 * same symptom, different cause, which is why it looked unfixed.
 *
 * Preloading puts them back at the front while keeping the single fetch.
 */
foreach (realm_con_names() as $rl_pcid => $rl_pcname) {
	echo '<link rel="preload" as="image" href="icons/'
	   . htmlspecialchars(realm_con_icon($rl_pcname), ENT_QUOTES) . '">' . "\n";
}
?>
<style>
#rl-loader { position: fixed; inset: 0; background: #07111d; z-index: 9999;
  display: flex; flex-direction: column; align-items: center; justify-content: center;
  gap: 18px; transition: opacity .35s ease;
  padding-top: env(safe-area-inset-top, 0px); box-sizing: border-box; }
#rl-loader.gone { opacity: 0; pointer-events: none; }
@keyframes rl-pulse { 0%,100% { opacity: .35; transform: scale(.94); } 50% { opacity: 1; transform: scale(1); } }
@keyframes rl-fill { to { width: 90%; } }
#rl-loader .rl-l-mark { animation: rl-pulse 1.2s ease-in-out infinite; }
#rl-loader .rl-l-rail { width: 200px; height: 3px; border-radius: 2px;
  background: rgba(255,255,255,.08); overflow: hidden; }
#rl-loader .rl-l-rail i { display: block; width: 0; height: 100%; border-radius: 2px;
  background: #00c8a0; animation: rl-fill 9s ease-out forwards; }
#rl-loader.gone .rl-l-rail i { animation: none; width: 100%; transition: width .18s ease-out; }
#rl-loader .rl-l-text { font-size: .72rem; letter-spacing: .14em; text-transform: uppercase;
  color: rgba(255,255,255,.35); }
</style>
<div id="rl-loader">
	<div class="rl-l-mark"><img src="/staking/pwa/skulliance-logo-icon.png" alt="" width="35" height="48"></div>
	<div class="rl-l-rail"><i></i></div>
	<div class="rl-l-text">Loading realms</div>
</div>
<?php
/* Push it to the browser NOW. */
if (ob_get_level() > 0) @ob_flush();
@flush();

/*
 * THE PAGE STYLESHEET IS PRINTED HERE, ABOVE THE MARKUP.
 *
 * It used to sit ~600 lines below the content it styles, so the browser
 * painted the whole locations panel unstyled first: the seven item icons
 * have no width of their own and rendered at full size, filling the screen
 * until the stylesheet arrived. The old panel got away with it because its
 * images carried inline width attributes; the rebuilt one styles them with
 * classes, which is correct and made the flash impossible to miss.
 *
 * Same fix, same reason as missions.php. Kept as a single block so it can
 * be moved back in one line if it ever needs to be.
 */
?>
<style>
/* ── LOCATIONS PANEL ──────────────────────────────────────────────────────
 *
 * Squared, to match missions and profile. The old panel was pill buttons and
 * 12px panel radii inside loud cyan/magenta category boxes, printed the same
 * loadout twice -- four name tags above seven slots wearing ticks -- and put
 * three buttons on every row with Unstock orphaned on a line of its own.
 *
 * NAMESPACED .rl-*. This page shares a stylesheet with everything else and
 * flexbox.css already owns names like .top; a bare .slot or .group here would
 * be the same mistake.
 */
.rl-head { display:flex; align-items:center; gap:12px; padding:0 0 12px;
  border-bottom:1px solid rgba(0,200,160,.15); margin-bottom:12px; }
.rl-logo { width:96px; opacity:.9; margin:0; }
.rl-head-acts { margin-left:auto; display:flex; gap:6px; }

/* The platform's button, squared and sized for a dense panel. .button and
   .small-button both arrive from flexbox.css carrying width and shadow this
   layout does not want. */
.rl-btn { font:inherit; font-size:.72rem; letter-spacing:.08em; text-transform:uppercase;
  padding:7px 12px; border:1px solid rgba(0,200,160,.35); border-radius:0;
  background:rgba(0,200,160,.06); color:#00c8a0; cursor:pointer; width:auto;
  box-shadow:none; margin:0; line-height:1; white-space:nowrap; }
.rl-btn:hover { background:rgba(0,200,160,.16); }
.rl-btn:disabled { opacity:.45; cursor:default; }
.rl-btn.sm { font-size:.64rem; padding:5px 8px; letter-spacing:.05em; }
.rl-btn.go { background:#00c8a0; color:#07111d; border-color:#00c8a0; font-weight:bold; }
/* Help reads as help: it leads the row and carries a marker. */
.rl-btn.help { display:inline-flex; align-items:center; gap:6px; }
.rl-btn.help span { display:inline-flex; align-items:center; justify-content:center;
  width:15px; height:15px; border:1px solid currentColor; font-size:.62rem; line-height:1; }
/* And Deactivate stops competing with it. */
.rl-btn.quiet { border-color:rgba(255,255,255,.14); color:rgba(255,255,255,.45);
  background:none; }
.rl-btn.quiet:hover { border-color:#ff5c5c; color:#ff5c5c; background:rgba(255,92,92,.06); }
.rl-btn.go:hover { background:#25e3bd; }

/* The two numbers that actually decide a raid. */
.rl-boosts { display:flex; flex-wrap:wrap; gap:14px; align-items:baseline;
  padding:9px 11px; margin-bottom:12px; border:1px solid rgba(255,255,255,.08);
  background:rgba(255,255,255,.03); font-size:.75rem; }
.rl-boosts b { color:#00c8a0; font-size:1rem; margin-right:3px; }
.rl-boosts-note { opacity:.45; font-size:.68rem; flex-basis:100%; }

.rl-inv { border:1px solid rgba(255,255,255,.08); background:rgba(255,255,255,.03);
  padding:9px 11px; margin-bottom:16px; }
.rl-inv-head { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:8px; }
.rl-inv-head strong { font-size:.72rem; letter-spacing:.14em; text-transform:uppercase; opacity:.7; }
.rl-inv-acts { margin-left:auto; display:flex; gap:6px; flex-wrap:wrap; }

/* One slot style for the inventory strip and every location's kit. */
/* 28px and a 4px gap so all seven fit one row beside Stock/Manage in the
   left column's real width (~380px of content). At 34px they wrapped 5+2,
   which pushed the buttons onto a third line and made every card taller
   than the information in it. Measured, not guessed. */
.rl-slots { display:flex; gap:4px; flex-wrap:wrap; }
.rl-slot { position:relative; width:28px; height:28px; flex:none; display:block;
  border:1px solid rgba(255,255,255,.12); background:rgba(0,0,0,.25); }
.rl-slot img { width:100%; height:100%; object-fit:contain; display:block; padding:3px;
  box-sizing:border-box; }
/* ONE REQUEST PER ICON, NOT EIGHT. The strip and all seven locations draw
   the same seven files; as <img> that was 56 requests for 7 images, and on a
   phone a different one dropped on every load. As a background each is
   fetched once and reused, and a miss leaves an empty slot rather than a
   broken-image glyph. Generated from realm_con_names() so the list cannot
   drift from the markup. */
.rl-ico { position:absolute; inset:3px; display:block;
  background-repeat:no-repeat; background-position:center; background-size:contain; }
<?php foreach (realm_con_names() as $rl_cid => $rl_cname): ?>
.rl-ico-<?php echo (int)$rl_cid; ?> { background-image:url(icons/<?php
	echo htmlspecialchars(realm_con_icon($rl_cname), ENT_QUOTES); ?>); }
<?php endforeach; ?>
.rl-slot.none { opacity:.3; }
.rl-slot.has { cursor:pointer; }
.rl-slot.has:hover { border-color:#00c8a0; }
.rl-slot.on { border-color:#00c8a0; background:rgba(0,200,160,.14); cursor:pointer; }
.rl-slot i { position:absolute; right:-2px; bottom:-2px; font-style:normal; font-size:.6rem;
  line-height:1; padding:1px 3px; background:#07111d; border:1px solid rgba(255,255,255,.16);
  color:#c8dce8; }
.rl-slot i.on { background:#00c8a0; color:#07111d; border-color:#00c8a0; }

/* Category. A label and a hairline, not a coloured box round everything. */
.rl-group { margin:0 0 18px; }
.rl-group h4 { margin:0 0 8px; font-size:.68rem; letter-spacing:.16em; text-transform:uppercase;
  opacity:.5; border-bottom:1px solid rgba(255,255,255,.08); padding-bottom:5px; }

.rl-loc { border:1px solid rgba(255,255,255,.09); background:rgba(255,255,255,.02);
  padding:10px 11px; margin-bottom:8px; }
.rl-loc-top { display:flex; align-items:flex-start; gap:10px; width:100%;
  text-align:left; background:none; border:0; padding:0; margin:0; color:inherit;
  font:inherit; }
.rl-loc-top.can { cursor:pointer; }
.rl-loc-top.can:hover .rl-loc-id strong { text-decoration:underline; }
.rl-loc-top.can:focus-visible { outline:2px solid #00c8a0; outline-offset:2px; }
.rl-loc-icon { width:40px; height:40px; flex:none; opacity:.9; object-fit:contain; margin:0; }
.rl-loc-id { flex:1; min-width:0; }
.rl-loc-id strong { display:block; font-size:.86rem; letter-spacing:.06em; color:#00c8a0; }
.rl-loc-sub { display:block; font-size:.7rem; opacity:.6; margin-top:2px; }
.rl-loc-sub em { opacity:.55; font-style:normal; }
/*
 * THE OUTSTANDING-WORK BADGE.
 *
 * Ochre, not teal: teal on this page means a thing you have (an equipped
 * item, a level) and this is a thing you have NOT done. The same ochre the
 * Launchpad's nudge uses, for the same reason -- it is an invitation, not
 * a fault, so it must not read as the red of something broken.
 *
 * Beside the level rather than over the icon: the icon is a button and a
 * badge sitting on it is something to miss-tap on a phone.
 */
.rl-loc-todo { flex:none; display:inline-flex; align-items:baseline; gap:4px;
  font-size:.64rem; letter-spacing:.04em; text-transform:uppercase;
  color:#e6a449; background:rgba(230,164,73,.12); border:1px solid rgba(230,164,73,.35);
  /* SQUARE. The locations panel has no rounded corners anywhere and the
     harness enforces it; a 3px radius here was caught by that rule. */
  padding:2px 6px; }
.rl-loc-todo b { font-size:.78rem; font-variant-numeric:tabular-nums; }
.rl-loc-lv { flex:none; font-size:.72rem; opacity:.75; font-variant-numeric:tabular-nums; }
.rl-loc-lv b { font-size:.9rem; color:#c8dce8; font-weight:normal; }
/* Past the ceiling is a badge of honour, not an error. */
.rl-loc-lv.over b { color:#ffc800; }

.rl-loc-offer { display:flex; align-items:center; gap:9px; flex-wrap:wrap;
  margin:9px 0 0; padding-top:9px; border-top:1px solid rgba(255,255,255,.06); }
.rl-price { font-size:.7rem; opacity:.6; font-variant-numeric:tabular-nums; }
.rl-short { font-size:.7rem; color:#ffc800; opacity:.85; }
.rl-cap { font-size:.7rem; opacity:.6; }
.rl-run { font-size:.72rem; color:#00c8a0; }
.rl-run + .countdown { font-size:.78rem; font-variant-numeric:tabular-nums; color:#c8dce8; }
.rl-run-note { font-size:.68rem; opacity:.45; }

.rl-loc-acts { display:flex; gap:6px; flex:none; margin-left:auto; }

/* ── RAID ROWS ──────────────────────────────────────────────────────────
   One line per raid. The rich card is still rendered next to each row,
   hidden, and opens in a modal -- see openRaidDetail(). */
.rr { position:relative; display:flex; align-items:center; gap:8px; flex-wrap:wrap;
  border:1px solid rgba(255,255,255,.09); background:rgba(255,255,255,.02);
  padding:8px 10px 8px; margin-bottom:6px; }
/*
 * THE CAP WAS NEVER ACTUALLY CAPPING. getRaids() marks the rows past the
 * fifth with the `hidden` attribute, and hidden is enforced by a UA rule --
 * which ANY author `display` beats, including the flex two lines up. So all
 * ten rows rendered and "Show all 10" removed a button that did nothing.
 * Reported exactly that way. hidden is a silent API in the same manner
 * classList is: nothing throws, the attribute is just ignored.
 */
.rr[hidden] { display:none; }
/*
 * THE WHOLE ROW IS THE BUTTON.
 *
 * .rr-main is flex:1 1 240px, so on a PENDING row -- which also carries the
 * boost pills and a Replay plus a Retreat -- it gets squeezed to the left
 * quadrant and the rest of the row is dead to the touch. Completed rows have
 * less beside them, so they felt fine, which is why this read as random.
 * Stretching a pseudo-element over the row makes the whole thing the hit
 * area without a second click handler or a wrapping anchor, and the real
 * controls are lifted back above it.
 */
.rr-main::after { content:''; position:absolute; inset:0; }
.rr-tags, .rr-acts { position:relative; z-index:1; }
.rr:hover { background:rgba(0,200,160,.05); border-color:rgba(0,200,160,.3); }
.rr:has(.rr-main:focus-visible) { border-color:#00c8a0; }
.rr-bar { position:absolute; left:0; right:0; top:0; height:2px;
  background:rgba(255,255,255,.07); }
.rr-bar i { display:block; height:100%; background:#00c8a0; }
.rr-main { flex:1 1 240px; min-width:0; display:flex; align-items:center; gap:9px;
  background:none; border:0; padding:0; margin:0; color:inherit; font:inherit;
  text-align:left; cursor:pointer; }
.rr:hover .rr-who b { text-decoration:underline; }
/* The outline has to be the ROW's, since the button is now the whole row and
   an outline on its own 240px box would sit in the middle of it. */
.rr-main:focus-visible { outline:none; }
.rr-av { width:30px; height:30px; flex:none; border-radius:50%; object-fit:cover;
  background:var(--panel2,#0d1f2d); margin:0; }
.rr-who { flex:1; min-width:0; display:block; }
.rr-who b { display:block; font-size:.82rem; font-weight:normal; color:#00c8a0;
  overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.rr-who i { display:block; font-style:normal; font-size:.68rem; opacity:.5;
  overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.rr-meta { flex:none; text-align:right; }
.rr-pct { display:block; font-size:.9rem; color:#c8dce8; font-variant-numeric:tabular-nums; }
.rr-badge { display:block; font-size:.7rem; letter-spacing:.08em; text-transform:uppercase; }
.rr-badge.rc-victory { color:#00c8a0; }
.rr-badge.rc-defeat  { color:#ff5c5c; }
.rr-when { display:block; font-size:.68rem; opacity:.5; font-variant-numeric:tabular-nums; }
.rr-when .countdown { font-size:.68rem; }
/* Shares the second line with the buttons rather than claiming one of its
   own -- three lines per row for two facts was most of what the compact
   view was meant to save. */
.rr-tags { flex:1 1 140px; min-width:0; font-size:.66rem; opacity:.45;
  align-self:center; }
.rr-acts { flex:none; display:flex; gap:6px; margin-left:auto; }
.rr-btn { font:inherit; font-size:.66rem; letter-spacing:.06em; text-transform:uppercase;
  padding:5px 9px; border:1px solid rgba(0,200,160,.35); border-radius:0; width:auto;
  background:rgba(0,200,160,.06); color:#00c8a0; cursor:pointer; box-shadow:none;
  margin:0; line-height:1; white-space:nowrap; }
.rr-btn:hover { background:rgba(0,200,160,.16); }
.rr-btn.quiet { border-color:rgba(255,255,255,.14); color:rgba(255,255,255,.45);
  background:none; }
.rr-btn.quiet:hover { border-color:#ff5c5c; color:#ff5c5c; background:rgba(255,92,92,.06); }
/* The section header is a heading now, not a control. */
/* SIZED FOR A CONTROL IT NO LONGER IS. flexbox.css gives .rc-section-label
   1.6rem at weight 300 and .rc-section-title a pointer cursor and a hover
   fade, because the heading used to BE the toggle that collapsed each raid
   list. The lists do not collapse any more, so it is a label, and it should
   read like the other panel headings on this page (.ri-head h2, .ra-head h2
   are both 1.05rem/.04em) instead of shouting over them. Caps stay -- the
   rest of the page uses them.
   Scoped here rather than in flexbox.css because raids.php shares this
   renderer and is a different context: a full-history page where the
   heading is the only thing on it. */
.rc-section-title { cursor:default; display:flex; align-items:baseline; gap:8px; }
.rc-section-title:hover { opacity:1; }
.rc-section-label { font-size:1.05rem; font-weight:normal; letter-spacing:.04em; }
.rc-section-count { font-size:.7rem; opacity:.4; font-variant-numeric:tabular-nums; }
.rr-showall { margin-top:2px; }
.rr-showall .rr-btn { width:100%; justify-content:center; text-align:center; }
#raid-detail-body .rc-card { margin:0; }

/* ── REALM IDENTITY ─────────────────────────────────────────────────────── */
/* flexbox.css puts text-align:center on .main, and this panel lives inside
   one -- the labels, the helper lines and the saved message all came out
   centred. Same leak the missions rebuild hit. */
.ri, .ri * { text-align:left; }
/* ── ATTACK PANEL HEADER ───────────────────────────────────────────────
   Title and Sort By on one row inside the panel. The <h2> used to sit
   OUTSIDE .content.realms while #filter-nfts floated right INSIDE it, so on
   a wide monitor they ended up on different lines at opposite ends of a
   1900px panel with nothing tying them together. Same shape as .ri-head. */
/* THE SORT CONTROL WAS UNDER THE PINNED NAV. flexbox.css pulls
   #filtered-content up 40px and #filter-nfts a further 35 -- 75px in total,
   which on this page lifts the Sort By select clean out of its own header
   row and behind the sticky .rl-nav, leaving a sliver of its bottom edge
   showing. Those two rules are shared with store/my-nfts/showcase/
   collections, so they cannot be changed where they are declared; they are
   zeroed HERE, scoped to this page, the same fix and the same two rules the
   leaderboards page needed. flexbox.css already zeroes both under 700px,
   which is why this only ever showed on desktop. Ids, because an id beats
   .ra-sort, and this <style> comes after flexbox.css so equal specificity
   still wins. */
#filtered-content { top: 0; }
#filter-nfts { top: 0; }
.ra-head { display:flex; align-items:center; gap:12px; flex-wrap:wrap;
  padding:0 0 12px; border-bottom:1px solid rgba(0,200,160,.15);
  margin:0 0 12px; }
.ra-head h2 { margin:0; font-size:1.05rem; letter-spacing:.04em; }
.ra-sort { margin:0 0 0 auto; display:flex; align-items:center; gap:8px; }
.ra-sort label { margin:0; font-size:.72rem; letter-spacing:.06em;
  text-transform:uppercase; color:#7a9eb0; white-space:nowrap; }
.ra-sort label strong { font-weight:normal; }
/* #filterRealms arrives from flexbox.css with its own width; in a header row
   it only needs to be as wide as its longest option. */
.ra-sort select#filterRealms { width:auto; min-width:150px; margin:0;
  font-size:.78rem; padding:6px 10px; }
@media (max-width:700px){
  .ra-sort { margin-left:0; width:100%; }
  .ra-sort select#filterRealms { flex:1; min-width:0; }
}
.ri-head { display:flex; align-items:center; gap:10px; margin:0 0 10px; }
.ri-head h2 { margin:0; font-size:1.05rem; letter-spacing:.04em; display:flex;
  align-items:center; gap:8px; }
.ri-edit { background:none; border:0; padding:0; cursor:pointer; line-height:0; }
.ri-edit img { width:18px; opacity:.55; margin:0; }
.ri-edit:hover img { opacity:1; }
.ri-art { border:1px solid rgba(255,255,255,.09); background:rgba(0,0,0,.2); line-height:0; }
.ri-art img { width:100%; display:block; }
/* Two settings, side by side, each saying what it changes. They were stacked
   under the image with bold labels, which read as a form to fill in. */
.ri-controls { display:flex; gap:12px; flex-wrap:wrap; margin-top:12px; }
.ri-field { flex:1 1 220px; min-width:0; display:block; }
.ri-field > span { display:block; font-size:.68rem; letter-spacing:.14em;
  text-transform:uppercase; opacity:.55; margin-bottom:5px; }
/* TWO FIGHTS WITH flexbox.css, BOTH WORTH KNOWING.
   #filterNFTs is an ID there -- 190px wide, 20px bold, 30px tall -- so a
   class selector loses to it and the Theme select came out twice the size
   of the Faction one with its own label clipped. Matched with the ancestor
   class instead, which wins 1-1-0 over 1-0-0 without !important.
   .dropdown is `width: 300px !important`, which nothing but !important can
   beat -- so these selects simply do not carry that class. It bought them
   nothing that is not set here anyway. */
.ri-field select,
.ri-controls #filterNFTs, .ri-controls #faction {
  width:100%; font:inherit; font-size:.8rem; font-weight:normal; height:auto;
  padding:7px 9px; background:var(--panel2,#0d1f2d); color:#c8dce8;
  border:1px solid rgba(255,255,255,.14); border-radius:0; text-align:left; }
.ri-field select:focus { outline:1px solid #00c8a0; outline-offset:-1px; }
.ri-field i { display:block; font-style:normal; font-size:.68rem; opacity:.4; margin-top:5px; }
.ri-field.saving select { opacity:.5; }
.ri-msg { margin:10px 0 0; font-size:.74rem; padding:7px 9px;
  border:1px solid rgba(0,200,160,.3); color:#00c8a0; background:rgba(0,200,160,.06); }
.ri-msg.bad { border-color:rgba(255,92,92,.35); color:#ff8f8f; background:rgba(255,92,92,.07); }

/* The one destructive control on the page, at the foot and on its own. */
.rl-danger { margin-top:22px; padding-top:14px; border-top:1px solid rgba(255,255,255,.07);
  display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.rl-danger span { font-size:.68rem; opacity:.4; flex:1 1 200px; }

/* NO BURGER DODGE HERE ANY MORE. This header used to reserve 64px on the
   right because the burger is fixed at the top of the screen and the panel
   started up there with it. The section nav took that band: the burger sits
   from the top inset down 39px, .rl-nav covers 0 to inset+38 at z-index 20
   and is opaque, and the two only ever render together (both are inside the
   same $realm_status branch). So anything scrolling through that strip is
   behind the nav, not exposed under the burger, and the Guide button was
   being shifted left to avoid a collision that can no longer happen.
   The nav itself still dodges -- see .rl-nav below -- because it shares the
   band with the burger rather than scrolling under it. */
/* Slots left, Manage right, on one row. */
.rl-loc-kit { margin-top:9px; display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.rl-loc-kit .rl-slots { flex:1 1 auto; }
.rl-loc-kit .rl-btn { flex:none; }
/* Stock and Manage as ONE unit, pushed right and wrapping together. Kept
   out of the slots' flex line so the seven icons never break onto two rows,
   which is what splitting these two apart was originally protecting. */
.rl-loc-kit .rl-loc-acts { flex:none; margin-left:auto; display:flex; gap:6px; align-items:center; }

/* Phones: the actions still sit right, at their own size. They used to go
   full width on their own line, which turned Stock into a banner. */
@media (max-width:640px){
  .rl-loc-acts { margin-left:auto; }
}
@keyframes lp { 0%,100%{opacity:.3;transform:scale(.92)} 50%{opacity:1;transform:scale(1)} }
@keyframes lb { to { width:90%; } }
/* No bottom bar to clear any more -- just the home indicator. */
#locations, #realm, #raids, #realms {
  padding-bottom: calc(24px + env(safe-area-inset-bottom, 0px)); }
/* ── THE MAP SITS UNDER THE NAV, NOT BELOW A GUTTER ────────────────────
 * The map is full-bleed art with its own backdrop, and it was inheriting
 * the page's panel padding on top of that: .main's 20px and
 * #container-wrapper's 20px, under the nav's own 14px margin. 54px of navy
 * nothing before the picture started, on every width.
 *
 * It was invisible until now because the script block used to pull #map up
 * by 100px -- a nudge I removed with the others as a leftover from the days
 * when each section carried an <h2> outside its panel. For #map it was not
 * that: it was masking this. Removing the padding is the fix the nudge was
 * standing in for, and it does not move anything else on the page.
 */
#map > .main { padding-top: 0; }
#map #container-wrapper { padding-top: 0; }
@media (max-width: 700px) { #map > .main { padding-left: 0; padding-right: 0; } }

/* ── SECTION NAV ────────────────────────────────────────────────────────
   Sticky at the top, matching missions.php. The bottom icon bar it replaces
   is documented where the nav is rendered. */
/*
 * THE CONTAINING BLOCK, which is the whole reason the first cut of this
 * unpinned itself halfway down a section.
 *
 * flexbox.css gives .container height:100% -- exactly one viewport tall,
 * with the page's content simply overflowing it. A position:sticky child is
 * clamped to its containing block, so the nav pinned for the first screenful
 * and then scrolled away with the rest of the page. It looked like sticky
 * "not working on long pages", which is the opposite of what was happening:
 * it worked perfectly, inside a box one screen tall.
 *
 * missions.php never showed this because .ms-nav sits inside .main, which is
 * a flex child with auto height. Nothing else on realms uses that 100%:
 * min-height:100% is what actually keeps a short page filling the screen and
 * it is still there, and .container paints no background.
 */
.container { height: auto; }
.rl-nav {
  /* top:0, NOT top:env(inset). body carries padding-top:env(safe-area-inset-top),
     so at rest the nav already starts below the status bar -- but that padding
     SCROLLS AWAY, and the band it leaves is transparent. Page content rode up
     through it and collided with the clock and the battery. Pinning at 0 and
     paying the inset as the bar's own padding means the bar's background owns
     that band at every scroll position, with the links still below it. */
  /* NEGATIVE TOP MARGIN, equal to the inset. The bar is the first thing on
     this page, and body's padding-top:env(inset) put an empty band above it
     at rest -- dead space on load that vanished the moment you scrolled and
     the bar pinned to 0. Pulling the bar up by exactly that inset means its
     resting position IS its pinned position: no band, and no jump when the
     pin takes over. Everything after it comes up with it, which is right,
     because the bar now pays the inset itself.
     Not needed on missions: its nav is not the first thing on the page, so
     that padding is separating a real panel from the status bar there. */
  position: sticky; top: 0; z-index: 20;
  display: flex; gap: 2px; flex-wrap: wrap;
  background: #07111d; border-bottom: 1px solid rgba(0,200,160,.18);
  /* The negative top goes IN the shorthand. Written as its own margin-top
     above this line it was silently reset to 0 by the shorthand that
     followed, which is the whole bug class this page keeps hitting. */
  margin: calc(-1 * env(safe-area-inset-top, 0px)) 0 14px;
  padding: calc(4px + env(safe-area-inset-top, 0px)) 0 4px; }
.rl-nav a {
  display: flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 0;
  font-size: .74rem; color: #7a9eb0; text-decoration: none; white-space: nowrap;
  border-bottom: 2px solid transparent; }
.rl-nav a:hover { color: #e8eaed; background: rgba(0,200,160,.06); }
.rl-nav a.on { color: #00c8a0; border-bottom-color: #00c8a0; }
@media (max-width: 700px) {
  /* Dodge the burger, which is fixed at the top right. */
  .rl-nav { padding-right: 56px; overflow-x: auto; flex-wrap: nowrap; }
  .rl-nav a { padding: 8px 11px; }
}

/*
 * SOLDIER CARDS -- RESTORED. I deleted this entire run by accident in
 * 19ed0d81 while cutting the #quick-menu blocks out of this sheet: the bar's
 * rules and these sat next to each other and I took the lot. Nothing threw
 * and nothing looked wrong on the page itself, because every one of these
 * classes only renders INSIDE a Manage modal -- so the damage showed up as
 * "managing locations has blown out nft images, unusable on mobile", which
 * is what .soldier-nft-img losing width:64px does to a 1000px NFT.
 *
 * .soldiers-grid losing display:grid is the other half: the cards stopped
 * being a grid and stacked one per row, which is why the modal below is
 * endless. The @media (max-width:500px) block that sets this grid to three
 * columns survived the cut and was overriding a grid that no longer existed.
 */
.soldiers-stat-row { display:flex; gap:12px; flex-wrap:wrap; margin-bottom:12px; }
.soldiers-stat { background:rgba(255,255,255,0.06); border-radius:8px; padding:10px 14px; flex:1; min-width:100px; }
.soldiers-stat-label { display:block; font-size:0.72rem; opacity:0.5; letter-spacing:0.04em; text-transform:uppercase; margin-bottom:3px; }
.soldiers-stat-value { display:block; font-size:1.1rem; font-weight:bold; color:#00c8a0; }
.soldiers-grid { display:grid; grid-template-columns:repeat(5,1fr); gap:10px; margin-top:8px; }
.soldier-card { background:rgba(255,255,255,0.05); border:1px solid rgba(255,255,255,0.1); border-radius:8px; padding:8px; text-align:center; font-size:0.75rem; display:flex; flex-direction:column; align-items:center; gap:4px; }
.soldier-card.selected { border-color:#00c8a0; background:rgba(0,200,160,0.1); }
.soldier-card.soldier-ready { border-color:#00c8a0; }
.soldier-card.soldier-dead { opacity:0.7; }
.soldier-nft-img { width:64px; height:64px; object-fit:cover; border-radius:6px; }
.soldier-name { font-size:0.7rem; opacity:0.8; text-align:center; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:10ch; }
.soldier-status { font-size:0.68rem; padding:2px 6px; border-radius:4px; background:rgba(255,255,255,0.08); }
.soldier-status.status-ready { background:rgba(0,200,160,0.2); color:#00c8a0; }
.soldier-status.status-deployed { background:rgba(74,144,217,0.2); color:#4a90d9; }
.soldier-status.status-training { background:rgba(255,200,0,0.15); color:#ffc800; }
.soldier-status.status-dead { background:rgba(255,60,60,0.15); color:#ff6060; }
/* Crypt coffin cards */
#crypt-soldiers-grid .soldier-status { background:none; }
.coffin-wrapper {
    background: url('icons/coffin.png') center bottom / contain no-repeat;
}
.coffin-card {
    background: rgba(30, 10, 10, 0.7);
    border: 1px solid rgba(150, 50, 50, 0.4);
    border-radius: 8px;
    padding: 32.5px;
    text-align: center;
    font-size: 0.75rem;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    margin-bottom: -4px;
}
#crypt-soldiers-grid { grid-template-columns:repeat(4,1fr); }
.coffin-card.soldier-ready {
    border-color:rgba(0,200,160,0.5);
    background:rgba(0,40,30,0.7);
    box-shadow:0 0 10px rgba(0,200,160,0.15);
}
@keyframes resurrect-ascend {
    0%   { transform:translateY(0) scale(1);   opacity:1; filter:brightness(1); }
    30%  { transform:translateY(-8px) scale(1.05); opacity:1; filter:brightness(1.8) drop-shadow(0 0 8px #00c8a0); }
    60%  { transform:translateY(-30px) scale(0.95); opacity:0.7; filter:brightness(2.5) drop-shadow(0 0 16px #ffffff); }
    100% { transform:translateY(-80px) scale(0.6); opacity:0; filter:brightness(4) drop-shadow(0 0 24px #ffffff); }
}
.coffin-wrapper.ascending {
    background-image: none;
    animation: resurrect-ascend 0.9s ease-in forwards;
    pointer-events:none;
}
.soldier-status.status-reserve { background:rgba(180,100,255,0.15); color:#b464ff; }
.soldier-badge { font-size:0.62rem; padding:1px 5px; border-radius:3px; background:rgba(255,150,0,0.2); color:#ffa040; }
.partner-badge { background:rgba(150,100,255,0.2); color:#b08aff; }
.soldier-gear-row { display:flex; flex-direction:column; align-items:center; gap:4px; margin-top:4px; }
.soldier-gear-slot { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:2px; font-size:0.7rem; opacity:0.85; height:52px; }
.soldier-gear-slot img.icon { margin-right:0; }
.gear-label { font-size:0.65rem; opacity:0.7; }
.gear-empty { font-size:0.65rem; opacity:0.4; display:flex; align-items:flex-start; justify-content:center; height:52px; padding-top:2px; }
/* Compact gear row (armory/tower cards) */
.soldier-gear-compact { display:flex; flex-direction:row; gap:6px; justify-content:center; margin-top:4px; width:100%; }
.gear-compact-slot { display:flex; flex-direction:column; align-items:center; gap:2px; flex:1; }
.gear-compact-empty { font-size:0.65rem; opacity:0.3; }
/* Tower header and action rows */
.tower-garrison-header { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px; margin-bottom:8px; }
.tower-garrison-controls { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.tower-deploy-row { margin-top:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; }
@media (max-width:500px) {
    .soldiers-grid { grid-template-columns:repeat(3,1fr); }
    #crypt-soldiers-grid { grid-template-columns:repeat(2,1fr); }
    .gear-inventory-row { flex-direction:column !important; }
    .soldiers-stat-row { display:grid; grid-template-columns:repeat(2,1fr); }
    .soldiers-stat { padding:7px 10px; min-width:0; }
    .soldiers-stat-label { font-size:0.66rem; }
    .soldiers-stat-value { font-size:0.95rem; }
    .tower-garrison-header { flex-direction:column; align-items:flex-start; }
    .tower-deploy-row { justify-content:flex-end; }
}
.soldier-gear-controls { display:flex; flex-direction:column; gap:4px; width:100%; margin-top:4px; }
.soldier-gear-controls .dropdown { font-size:0.7rem; padding:2px 4px; width:100%; }
.soldiers-table { border-collapse:collapse; }
.soldiers-table th, .soldiers-table td { padding:4px 10px; text-align:left; border-bottom:1px solid rgba(255,255,255,0.08); }
.soldiers-table th { font-size:0.72rem; opacity:0.55; font-weight:normal; text-transform:uppercase; }
.deploy-axis { display:flex; align-items:center; gap:12px; }
.deploy-axis-label { font-size:0.78rem; opacity:0.6; text-transform:uppercase; letter-spacing:0.05em; width:110px; flex-shrink:0; }
.deploy-tier-group { display:flex; gap:6px; flex:1; }
.deploy-tier-btn { flex:1; padding:6px 4px; font-size:0.78rem; background:rgba(255,255,255,0.06); border:1px solid rgba(255,255,255,0.15); border-radius:6px; color:#fff; cursor:pointer; transition:background 0.15s,border-color 0.15s; }
.deploy-tier-btn:hover { background:rgba(255,255,255,0.1); }
.deploy-tier-btn.active { background:rgba(0,200,160,0.18); border-color:#00c8a0; color:#00c8a0; font-weight:bold; }

/* ── Raid Launch Animation ───────────────────────────────────── */
#raid-anim-overlay {
    position:fixed; inset:0; z-index:2000;
    background-color:#07111d;
    background-image: url('images/darkworld.png');
    background-size:cover; background-position:center;
    display:none; flex-direction:column; align-items:center; justify-content:center;
    gap:16px; opacity:0; transition:opacity .3s ease;
}
#raid-anim-overlay::before {
    content:''; position:absolute; inset:0;
    background:rgba(7,17,29,.78); pointer-events:none;
}
#raid-anim-overlay.active { opacity:1; }
#raid-anim-field {
    display:flex; flex-direction:row; align-items:center; justify-content:center;
    gap:0; width:100%; max-width:900px; padding:0 10px; box-sizing:border-box;
    position:relative; z-index:1;
}
.rla-loading { display:none; }
.rla-side {
    display:flex; flex-direction:row; align-items:center; justify-content:center;
    gap:6px; flex:1; opacity:0; transition:opacity .5s ease, transform .5s ease;
}
.rla-side.rla-atk { transform:translateX(-20px); }
.rla-side.rla-def { transform:translateX(20px); }
.rla-side.revealed { opacity:1; transform:translateX(0); }
.rla-realm-wrap {
    display:flex; flex-direction:column; align-items:center; gap:5px; flex-shrink:0;
}
.rla-realm-img {
    width:90px; height:90px; object-fit:cover; border-radius:8px;
    border:1px solid rgba(255,255,255,.12);
}
.rla-realm-name {
    font-size:.62rem; color:rgba(255,255,255,.45); text-align:center;
    max-width:90px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;
}
.rla-loc-col { display:flex; flex-direction:column; gap:5px; flex-shrink:0; }
.rla-loc-icon { width:26px; height:26px; border-radius:5px; overflow:hidden; flex-shrink:0; }
.rla-loc-icon img { width:100%; height:100%; object-fit:cover; display:block; }
.rla-loc-icon.rla-shielded img { filter:drop-shadow(0 0 6px rgba(0,200,160,.9)); }
.rla-portal-icon {
    display:flex; flex-direction:column; align-items:center; gap:3px; flex-shrink:0;
}
.rla-portal-icon img { width:38px; height:38px; object-fit:contain; display:block; }
.rla-portal-icon.rla-shielded img { filter:drop-shadow(0 0 6px rgba(0,200,160,.9)); }
.rla-portal-label { font-size:.55rem; color:rgba(255,255,255,.3); letter-spacing:.05em; text-transform:uppercase; }
.rla-soldiers-col { display:grid; grid-template-columns:repeat(2, 28px); gap:2px; flex-shrink:0; align-content:start; min-width:58px; }
.rla-soldier { width:28px; height:28px; border-radius:4px; overflow:hidden; flex-shrink:0; background:url('icons/skull.png') center/cover no-repeat; }
.rla-soldier img { width:100%; height:100%; object-fit:cover; display:block; }
.rla-def .rla-soldier { opacity:.75; }
.rla-status {
    font-size:1rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase;
    color:#00c8a0; min-height:1.4em; text-align:center;
    animation:rla-status-pop .35s cubic-bezier(.18,.89,.32,1.28) both;
    position:relative; z-index:1;
}
@keyframes rla-status-pop { from { opacity:0; transform:scale(.7); } to { opacity:1; transform:scale(1); } }
@keyframes rla-crash { 0%,100%{transform:translate(0,0)} 15%{transform:translate(-6px,-2px)} 30%{transform:translate(6px,2px)} 45%{transform:translate(-5px,1px)} 60%{transform:translate(4px,-2px)} 75%{transform:translate(-2px,1px)} }
.rla-crash { animation: rla-crash .5s ease both; }
.rla-btn-row {
    position:absolute; bottom:24px; left:50%; transform:translateX(-50%);
    display:flex; gap:10px; z-index:1;
}
.rla-skip-btn {
    background:none; border:1px solid rgba(255,255,255,.15); color:rgba(255,255,255,.3);
    padding:5px 16px; border-radius:20px; font-size:.72rem; cursor:pointer;
    letter-spacing:.06em; text-transform:uppercase; transition:color .15s,border-color .15s;
}
.rla-skip-btn:hover { color:#e8eaed; border-color:rgba(255,255,255,.4); }
@media (max-width:600px) {
    #raid-anim-field { padding:0 4px; }
    .rla-side { gap:3px; }
    .rla-realm-img { width:46px; height:46px; }
    .rla-realm-name { max-width:46px; font-size:.52rem; }
    .rla-portal-icon img { width:22px; height:22px; }
    .rla-portal-label { font-size:.46rem; }
    .rla-soldiers-col { grid-template-columns:repeat(1, 18px); min-width:18px; gap:1px; }
    .rla-soldier { width:18px; height:18px; }
    .rla-loc-col { gap:3px; }
    .rla-loc-icon { width:14px; height:14px; border-radius:3px; }
}
@media (min-width:1200px) {
    #raid-anim-overlay { gap:22px; }
    #raid-anim-field { max-width:1140px; }
    .rla-side { gap:8px; }
    .rla-realm-img { width:114px; height:114px; }
    .rla-realm-name { max-width:114px; font-size:.7rem; }
    .rla-loc-col { gap:7px; }
    .rla-loc-icon { width:32px; height:32px; }
    .rla-portal-icon img { width:48px; height:48px; }
    .rla-soldiers-col { grid-template-columns:repeat(2, 36px); min-width:74px; gap:3px; }
    .rla-soldier { width:36px; height:36px; border-radius:5px; }
    .rla-status { font-size:1.2rem; }
    #raid-anim-result { min-width:220px; max-width:380px; padding:16px 28px; }
    .rla-result-row { font-size:.88rem; }
    .rla-result-icon { width:18px; height:18px; }
}
@media (min-width:1600px) {
    #raid-anim-overlay { gap:28px; }
    #raid-anim-field { max-width:1500px; }
    .rla-side { gap:12px; }
    .rla-realm-img { width:144px; height:144px; border-radius:10px; }
    .rla-realm-name { max-width:144px; font-size:.82rem; }
    .rla-loc-col { gap:9px; }
    .rla-loc-icon { width:40px; height:40px; border-radius:7px; }
    .rla-portal-icon img { width:62px; height:62px; }
    .rla-soldiers-col { grid-template-columns:repeat(2, 46px); min-width:94px; gap:5px; }
    .rla-soldier { width:46px; height:46px; border-radius:6px; }
    .rla-status { font-size:1.45rem; }
    #raid-anim-result { min-width:270px; max-width:460px; padding:18px 32px; gap:9px; }
    .rla-result-row { font-size:1rem; }
    .rla-result-icon { width:20px; height:20px; }
}
@media (min-width:1920px) {
    #raid-anim-overlay { gap:34px; }
    #raid-anim-field { max-width:1760px; }
    .rla-side { gap:16px; }
    .rla-realm-img { width:172px; height:172px; border-radius:12px; }
    .rla-realm-name { max-width:172px; font-size:.94rem; }
    .rla-loc-col { gap:11px; }
    .rla-loc-icon { width:48px; height:48px; border-radius:9px; }
    .rla-portal-icon img { width:76px; height:76px; }
    .rla-soldiers-col { grid-template-columns:repeat(2, 56px); min-width:114px; gap:6px; }
    .rla-soldier { width:56px; height:56px; border-radius:7px; }
    .rla-status { font-size:1.65rem; }
    #raid-anim-result { min-width:310px; max-width:540px; padding:20px 36px; gap:10px; }
    .rla-result-row { font-size:1.1rem; }
    .rla-result-icon { width:22px; height:22px; }
}
@media (min-width:2560px) {
    #raid-anim-overlay { gap:42px; }
    #raid-anim-field { max-width:2360px; }
    .rla-side { gap:20px; }
    .rla-realm-img { width:220px; height:220px; border-radius:16px; }
    .rla-realm-name { max-width:220px; font-size:1.1rem; }
    .rla-loc-col { gap:14px; }
    .rla-loc-icon { width:60px; height:60px; border-radius:11px; }
    .rla-portal-icon img { width:96px; height:96px; }
    .rla-soldiers-col { grid-template-columns:repeat(2, 70px); min-width:142px; gap:8px; }
    .rla-soldier { width:70px; height:70px; border-radius:9px; }
    .rla-status { font-size:2rem; }
    #raid-anim-result { min-width:380px; max-width:660px; padding:24px 44px; gap:12px; }
    .rla-result-row { font-size:1.25rem; }
    .rla-result-icon { width:26px; height:26px; }
}
/* ── Result replay: soldier deaths ──────────────────────────── */
@keyframes rla-death-shake {
    0%,100% { transform:translate(0,0) scale(1); }
    10%  { transform:translate(-4px,-2px) scale(1.14); }
    30%  { transform:translate( 4px, 3px) scale(1.20); }
    50%  { transform:translate(-4px,-1px) scale(1.14); }
    70%  { transform:translate( 3px, 2px) scale(1.07); }
    90%  { transform:translate(-2px,-1px) scale(1.03); }
}
.rla-dying { animation:rla-death-shake .52s ease both; position:relative; z-index:2; }
.rla-dead { filter:drop-shadow(0 0 7px rgba(255,40,40,.98)) brightness(.62) grayscale(.25); }
/* ── Result card — position:absolute, top set by JS to sit just below status text ── */
#raid-anim-result {
    position:absolute; z-index:2;
    left:50%;
    display:flex; flex-direction:column; align-items:center; gap:7px;
    padding:13px 22px; background:rgba(7,17,29,.92);
    border:1px solid rgba(0,200,160,.22); border-radius:12px;
    min-width:180px; max-width:310px;
    opacity:0; transform:translateX(-50%) translateY(8px) scale(.82);
    transition:opacity .45s ease, transform .45s ease;
    pointer-events:none;
}
#raid-anim-result.visible { opacity:1; transform:translateX(-50%) translateY(0) scale(1); pointer-events:auto; }
/* ── Realm and location glows ────────────────────────────────── */
.rla-realm-win  .rla-realm-img { filter:drop-shadow(0 0 14px rgba(0,200,160,.95)); transition:filter .6s ease; }
.rla-realm-lose .rla-realm-img { filter:drop-shadow(0 0 14px rgba(255,60,60,.9));  transition:filter .6s ease; }
.rla-glow-green img { filter:drop-shadow(0 0 8px rgba(0,200,160,.9)); transition:filter .6s ease; }
.rla-glow-red   img { filter:drop-shadow(0 0 8px rgba(255,60,60,.9)); transition:filter .6s ease; }

.rla-result-badge { font-size:1.05rem; font-weight:700; letter-spacing:.05em; margin-bottom:2px; }
.rla-result-badge.rla-victory { color:#00c8a0; }
.rla-result-badge.rla-defeat  { color:#ff5c5c; }
.rla-result-row { display:flex; align-items:center; gap:7px; font-size:.78rem; color:rgba(255,255,255,.82); }
.rla-result-deaths { color:rgba(255,90,90,.80); font-size:.72rem; }
.rla-result-icon { width:16px; height:16px; object-fit:contain; flex-shrink:0; }
.rla-result-divider { width:100%; height:1px; background:rgba(255,255,255,.08); margin:3px 0; }
/* ── Play All button row ─────────────────────────────────────── */
.rc-anim-all-row { display:flex; justify-content:flex-end; padding:4px 0 6px; }
/* ── SQUARED, PAGE-WIDE ───────────────────────────────────────────────────
 *
 * The locations panel was built square; everything else on Realms was still
 * round, because the radii do not live here -- they come from
 * dist/flexbox.css, which every page shares. realms.php's own stylesheet
 * had exactly two rounded rules in it (the loader rail, twice).
 *
 * SCOPED BY BEING HERE. This <style> is inline in realms.php, so it applies
 * to this page and nowhere else -- squaring .content or .button in
 * flexbox.css would reshape every page on the platform in one commit.
 * missions.php set the precedent for doing it locally; this is the same
 * move, widened to the families Realms actually renders:
 * the raid cards (rc-), the raid targets (rtc-), the modals, the soldier and
 * coffin cards, and the raid animation's chrome.
 *
 * LAST IN THE SHEET ON PURPOSE. Equal specificity means source order
 * decides, and .soldier-card, .coffin-card and the fifteen .rla-* rules are
 * all declared further down this same <style>. With this block at the top
 * they simply won -- measured: .soldier-card still came back 8px.
 *
 * TWO THINGS STAY ROUND ON PURPOSE: anything at 50% is a circular avatar,
 * and the loader's 3px progress rail keeps its 2px cap -- that is a rounded
 * line, not a rounded panel. Neither is matched below.
 *
 * NOTHING HERE CHANGES BEHAVIOUR. The raid animation's timing, sequencing
 * and markup are untouched; only its corners are.
 */
.content,
.button, .small-button, .dropdown,
select, input[type=text], textarea,
#filterNFTs, #filterRealms,
.selected,
.rc-card, .rc-avatar, .rc-card-body,
.rc-action-col, .rc-action-row,
.rtc-avatar, .rtc-theme, .rtc-action,
.raid-target-card, .raid-button,
.raid-con-row, .raid-con-summary,
.raid-gear-icon, .raid-config-label,
.mc-card, .mc-currency-icon, .mc-items .icon,
.soldiers-stat, .soldier-card, .soldier-nft-img,
.soldier-status, .coffin-card,
.rla-realm-img, .rla-side, .rla-status,
.rla-result-card, .rla-skip-btn, .rla-loading,
.rla-loc-icon, .rla-portal-icon, .rla-soldier,
.popup-image, .popup-stat, .popup-avatar,
#confirm-modal, #confirm-modal .modal-box,
/* THE PILLS THE FIRST SWEEP MISSED. The sweep took the rtc- CARDS and left
   the rtc- PILLS, which is most of what is actually on screen in the Attack
   list: every location chip (20px, a true pill), every balance chip (12px),
   the +10% avg badge (10px), the garrison slots (5px) and the 14px trait
   thumbnails inside the chips (2px). */
.rtc-loc-pill, .rtc-loc-pill-icon, .rtc-loc-cat-boost,
.rtc-balance-pill, .rtc-garrison-slot, .rtc-garrison-slot img,
.rtc-stat, .rtc-status-msg,
.ra-sort select#filterRealms,
[data-tooltip]::after { border-radius: 0; }
/*
 * THE NEWCOMER-PREVIEW BAR.
 *
 * Loud on purpose. The whole point of the preview is that the page lies
 * about whether you have a realm, and a quiet note would leave the owner
 * one refresh away from thinking his realm had vanished.
 */
.rl-preview {
	display: block;
	margin: 0 0 14px;
	padding: 12px 16px;
	border: 1px solid rgba(255,190,80,0.45);
	border-left: 4px solid rgba(255,190,80,0.9);
	border-radius: 8px;
	background: rgba(255,170,60,0.10);
	color: #ffd79a;
	text-align: left;
	line-height: 1.5;
}
.rl-preview strong { color: #ffc266; }
/* flexbox.css centres bare anchors and colours them; both are re-stated
   here or this link inherits the page's link colour and sits centred in
   the middle of the sentence. */
.rl-preview a {
	display: inline;
	text-align: left;
	color: #ffd79a;
	text-decoration: underline;
	margin-left: 6px;
}

/* Avatars stay circular -- they are portraits, not panels. */
.rc-avatar, .rtc-avatar,
.popup-avatar { border-radius: 50%; }
</style>
<?php

/*
 * WHAT THE PAGE DRAWS AND WHAT THE PAGE ALLOWS ARE TWO DIFFERENT THINGS.
 *
 * $realm_status_real is the truth: does this account own a realm. Every
 * WRITE on this page keys off it.
 *
 * $realm_status is what gets DRAWN, and an admin previewing the newcomer
 * view forces it false. The two have to be separate variables, because
 * the realm-creation handler below is guarded by `if(!$realm_status)` --
 * so a preview that simply lied to the whole page would let the owner
 * submit the Create Realm form and hand himself a second realm. It is
 * the same split the admin nav already states: the nav decides what to
 * draw, the page decides what to allow.
 */
$realm_status_real = checkRealm($conn);
$realm_preview = realm_preview_requested($_GET, $_SESSION);
$realm_status = $realm_preview ? false : $realm_status_real;
/*
 * SET ONCE, AT PAGE SCOPE.
 *
 * $realm_id used to be assigned inside the locations panel, three nested
 * blocks down, and the RIGHT column -- the realm image, the Theme dropdown
 * and the Faction dropdown -- read it afterwards. It worked only because
 * the panel is included at global scope and leaked it.
 *
 * Moving the panel into a partial took the leak with it, and the right
 * column silently degraded: isset($realm_id) was false, so $image was never
 * set, the theme image fell through to its hardcoded '7' (a DIFFERENT theme,
 * which reads exactly like the saved one was changed -- it was not, nothing
 * writes a theme outside the $_POST['filterby'] branch), isset($image) was
 * false so the Theme dropdown was not rendered at all, and
 * getRealmFaction($conn, null) matched nothing so the Faction select showed
 * whichever option happened to be first.
 */
$realm_id = $realm_status ? getRealmID($conn) : 0;
/*
 * And everything else the REST of the page reads out of the locations panel.
 *
 * All of this used to be assigned inside the panel and picked up later by
 * markup hundreds of lines below it -- the modal icon map, the Portal level
 * in two raid dialogs. Moving the panel into a partial took the lot, and
 * $levels[1] inside the big <script> block printed a PHP warning into the
 * middle of the JavaScript, which is a syntax error, which kills the WHOLE
 * block -- the quick menu and every function in it included.
 *
 * That failure is invisible from the page text, too: the warning lands
 * inside a <script>, so document.body.innerText showed zero warnings while
 * the page was thoroughly broken.
 *
 * Read once, here, while the connection is open and before anything needs
 * them. realms-harness.php checks that nothing in the script block reads a
 * variable that is not defined up here.
 */
$loc_icon_map = array();
foreach (getLocationInfo($conn) as $loc_id => $loc) {
	$loc_icon_map[intval($loc_id)] = 'icons/locations/' . $loc['name'] . '.png';
}
$levels = $realm_status ? getRealmLocationLevels($conn) : array();
/*
 * These three were assigned in the tail block, AFTER the markup that reads
 * them: #enlist-selected-count prints $barracks_slots_open at roughly line
 * 1050 and it was not assigned until ~1109, so the Enlist modal has always
 * opened on "0 of 0 slots selected". Pre-dates the panel rebuild; found by
 * realms-harness.php's read-before-write pass while chasing $levels.
 */
$nft_project_tree    = getUserNFTProjectTree($conn);
$barracks_cap        = $realm_id ? getDeploymentCap($conn, $realm_id) : 0;
$barracks_slots_open = $realm_id
	? max(0, $barracks_cap - getTotalSoldierSlotCost($conn, $realm_id)) : 0;

if(isset($_POST['realm']) && isset($_POST['faction'])){
	/* THE REAL STATUS, NOT THE DRAWN ONE. In the admin preview
	   $realm_status is false on purpose; keying the write off it would
	   create a second realm for an owner who already has one. */
	if(!$realm_status_real){
		/*
		 * THE THEME IS THE FACTION YOU PICKED.
		 *
		 * This was array_rand() over every core AND partner project, so a
		 * member chose a faction and the realm came out wearing a banner
		 * belonging to somebody else entirely -- frequently a partner
		 * project they had nothing to do with. REPORTED as exactly that:
		 * "the theme should match the faction, not be random".
		 *
		 * theme_id and project_id are both project ids, so matching them
		 * is the whole fix. It is also only the STARTING theme: the
		 * picker further down this file still lets an owner change it,
		 * which is the part worth keeping -- the complaint was about the
		 * default, not the choice.
		 *
		 * VALIDATED AGAINST THE PICKER'S OWN LIST, not trusted and not
		 * against a list of its own.
		 *
		 * The first cut checked the posted value against CORE projects
		 * only -- but realms-onboarding.php offers Partner Factions in the
		 * same select, so every member who chose a partner fell straight
		 * through to the house theme. Two realms in a row came out wearing
		 * it. The bug was not the fallback, it was that the form and the
		 * validator each had their own idea of what a faction is;
		 * realmFactionIds() is now the only one, and the picker renders
		 * from the same call.
		 */
		$faction_ids = realmFactionIds($conn);
		$faction_id = (int)$_POST['faction'];
		$theme_id = isset($faction_ids[$faction_id]) ? $faction_id : 7;
		/* ONE WRITE, not two. createRealm() used to insert the house theme
		   and be corrected a line later, which left a window where the
		   realm existed wearing neither. */
		createRealm($conn, $_POST['realm'], $faction_id, $theme_id);
		$realm_id = getRealmID($conn);
		$realm_name = ucfirst(getRealmName($conn));
		$title = $realm_name;
		$description = $realm_name." has been established by:\r\n\r\n".getUsername($conn)." <@".$_SESSION['userData']['discord_id'].">";
		$imageurl = "https://www.skulliance.io/staking/images/themes/".$theme_id.".jpg";
		$thumbnail = avatar_url($_SESSION['userData']["discord_id"], $_SESSION['userData']["avatar"]);
		discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "", $thumbnail);
	}
}

if(isset($_POST['realmText'])){
	if($realm_status){
		$realm_id = getRealmID($conn);
		updateRealmName($conn, $realm_id, $_POST['realmText']);
	}
}

if(isset($_SESSION['userData']['user_id'])){
// Run completed raid resolution first so endRaid updates consumables before locations panel renders
$outgoing_completed = getRaids($conn, "outgoing", "completed");
$incoming_completed = getRaids($conn, "incoming", "completed");
?>
<!-- The flexible grid (content) -->
<?php if($realm_preview){ ?>
<div class="row">
	<div class="main">
		<div class="rl-preview" role="status">
			<strong>Newcomer preview.</strong>
			This is Realms exactly as somebody with no realm sees it &mdash; the
			sections you normally land on are gone because they are gone for them.
			Nothing here can write: submitting Create Realm does nothing while the
			preview is on, so you can click through it safely.
			<a href="realms.php">Back to my realm</a>
		</div>
	</div>
</div>
<?php } ?>

<?php if($realm_status){ ?>
<?php /*
 * THE SECTION NAV, AT THE TOP AND STICKY.
 *
 * This was a fixed bar at the BOTTOM of the screen, and in a standalone PWA
 * it would not stay there: measured from a screen recording, it sat ~46px
 * higher whenever the page content was short. Between the iPhone home
 * indicator, a `bottom:0` that a deliberate rule was lifting off the floor,
 * and a safe-area inset that had to be height rather than padding to centre
 * anything, it took five passes and still misbehaved on the device.
 *
 * missions.php has had a sticky nav at the TOP of its content since its own
 * rebuild and has none of these problems -- nothing below the fold, no
 * indicator to dodge, no fixed positioning to lose. Same pattern here, and
 * the two pages now look and behave alike.
 *
 * It still SWITCHES panels rather than scrolling to them, because realms
 * shows one section at a time and the map is far too heavy to leave
 * rendered. Only the control moved.
 */ ?>
<?php /*
 * ORDER IS ACTION FIRST, REFERENCE LAST. Locations and Attack are the two
 * places you actually do something, so they lead and they sit next to each
 * other -- which also makes them one swipe apart on a phone. Then Raids, then
 * Realm (settings), then the Map, which is pure reference.
 *
 * The two that are never a destination of their own are dropped at the width
 * where they ride along: Realm on a wide screen (it renders beside the
 * locations), Map on a narrow one (it renders under the realm panel). So the
 * real strip is Locations/Attack/Raids/Realm on a phone and
 * Locations/Attack/Raids/Map on a desktop.
 */ ?>
<?php
/*
 * WHICH SECTION A REALM OPENS ON.
 *
 * Locations, for everybody, since the page was built -- so the upgrade
 * screen IS the landing experience and raiding is something you have to go
 * looking for. Measured in admin-realms.php: 9 of 29 still-active owners
 * have never raided, and three of them hold 28, 34 and 48 location levels.
 * That is not a preference for upgrades, it is never having seen the other
 * half of the feature.
 *
 * SO AN OWNER WHO HAS NEVER RAIDED LANDS ON THE RAID PANEL, once, and
 * everybody else lands where they always have. It is not a tutorial and it
 * cannot be got stuck in: the nav is right there and the moment they raid
 * for the first time this stops happening forever.
 *
 * COUNTED FROM THE ATTACKING SIDE. offense_id, not defense_id -- being
 * raided is not finding the raid panel, and conflating them would quietly
 * exempt the most-attacked newcomers from the one nudge aimed at them.
 */
$rl_never_raided = false;
if (!empty($realm_id)) {
	$rl_rr = @$conn->query("SELECT COUNT(*) AS n FROM raids WHERE offense_id = " . (int)$realm_id);
	/* A failed query must not open the raid panel at an established player;
	   false is the reading that changes nothing. */
	if ($rl_rr && ($rl_rw = $rl_rr->fetch_assoc())) $rl_never_raided = ((int)$rl_rw['n'] === 0);
}
?>
<nav class="rl-nav" id="rl-nav">
	<?php /* THE LABELS SAY WHICH IS THE VERB.
	         Four of these five were nouns about realms -- Attack opened a
	         panel headed "Realms", next to a nav item called Realm which is
	         your own, next to Raids which is your history. Measured in
	         admin-realms.php: three owners with 28, 34 and 48 location
	         levels and ZERO raids, all active. That is not somebody who
	         chose upgrades, it is somebody who never found the other half.
	         data-sec is untouched -- the swipe nav and every check key on
	         it, and only the words a player reads have changed. */ ?>
	<a href="#locations" data-sec="locations" class="on" onclick="return rlNav('locations')">Locations</a>
	<a href="#realms" data-sec="realms" onclick="return rlNav('realms')">Raid a Realm</a>
	<a href="#raids" data-sec="raids" onclick="return rlNav('raids')">My Raids</a>
	<a href="#realm" data-sec="realm" onclick="return rlNav('realm')">Realm</a>
	<a href="#map" data-sec="map" onclick="return rlNav('map')">Map</a>
</nav>
<?php } ?>
<?php
/*
 * NO REALM, NO TWO-COLUMN LAYOUT.
 *
 * This page used to greet a newcomer inside the logged-in shell: the
 * Create Realm form squeezed into the narrow left column, with the
 * right two thirds of the screen empty, because every panel that fills
 * it needs a realm to exist. The first sight of Realms was a small
 * form beside a large nothing.
 *
 * It gets the whole page now, and argues for itself. See
 * realms-onboarding.php.
 */
if(!$realm_status){
	include __DIR__ . '/realms-onboarding.php';
}else{ ?>
<div class="row" id="row0">
	  <div class="side" id="locations">
		<div class="content realm">
			<?php
			$projects = getProjects($conn, "core");
			if($realm_status){
				if(checkRealmState($conn) == 1){
					/* One panel, one partial. realm_location_panel() calls
					   getRealmLocationsUpgrades() itself -- which is what
					   completes a due upgrade -- so it is not called twice here.
					   The <ul> wrapper and its -51px nudge are gone with the
					   <li> rows they were holding up. */
					$rl_panel = realm_location_panel($conn);
					$rl_guide = true;
					include __DIR__ . '/realms-locations.php';
				}else{
					$realm_id = getRealmID($conn);
					echo "<h2>Realm Status</h2>";
					$activation = checkRealmActivation($conn);
					if($activation == "true"){
						echo '<input class="button" type="button" value="Reactivate Realm" onclick="reactivateRealm('.$realm_id.');">';
					}else{
						echo '<p>Your Realm cannot be reactivated until '.date('F j, Y', strtotime($activation)).'</p>';
					}
				}
			}else{
				/* UNREACHABLE, AND SAYING SO IS THE POINT. This row only
				   renders WITH a realm now, so the Create Realm form that
				   used to sit here cannot be reached -- it is
				   realms-onboarding.php, which gets the whole page. Left as
				   an empty branch rather than deleted outright, so the next
				   reader of checkRealmState() above can see that its third
				   case is answered somewhere else. */
			}
			?>
		</div>
	  </div>
	  <?php /* data-wrap: this .main is a WRAPPER round #realm, and .main
	           carries 20px of padding. Hiding #realm on its own left the
	           wrapper behind as 40px of empty gutter -- see rlPanel(). */ ?>
	  <div class="main" data-wrap="realm">
		<div id="realm">
		<a name="realm-image" id="realm-image"></a>
		<div class="content realm">
		<?php
		/*
		 * THE POST HANDLERS STAY. They are the no-JS path and createRealm()
		 * shares the same $_POST names; the dropdowns themselves now go
		 * through ajax/realm-identity.php and do not reload the page.
		 */
		if(isset($_POST['filterby'])){
			$image = $_POST['filterby'];
			if(verifyRealmTheme($conn, $_POST['filterby']) || $_POST['filterby'] == 0){
				updateRealmTheme($conn, $realm_id, $_POST['filterby']);
			}else{
				$project_info = getProjectInfo($conn, $_POST['filterby']);
				alert("You must own at least 1 NFT from ".$project_info["name"]." in order to save this theme. Purchase an NFT and refresh your wallet(s) to try again.");
			}
		}else{
			if(isset($realm_id)){
				$image = getRealmThemeID($conn, $realm_id);
			}
		}
		if(isset($_POST['faction'])){
			if(verifyRealmFaction($conn, $_POST['faction'])){
				updateRealmFaction($conn, $realm_id, $_POST['faction']);
			}else{
				$project_info = getProjectInfo($conn, $_POST['faction']);
				alert("You must own at least 1 NFT from ".$project_info["name"]." in order to join this Faction. Purchase an NFT and refresh your wallet(s) to try again.");
			}
		}
		if($realm_status){
			include __DIR__ . '/realms-identity.php';
		}
		?>
		</div>
		</div>
	</div>
</div>
<?php } /* close: if(!$realm_status) ... else */ ?>

<?php if($realm_status){ ?>
<div class="row" data-wrap="raids">
	<div class="main">
		<?php
			/* THE STATS PANEL IS GONE. getTotalFactionRaids() and
			   getTotalRaids() drew a month-to-date scoreboard -- score,
			   total raids, in progress, success and failure rates -- that
			   nobody was reading, including the person who built it. The
			   raid LIST below is operational and stays. Both functions are
			   left in db.php; nothing else calls them, but removing a
			   reporting function is a separate decision from removing the
			   panel that showed it. */
			echo '<div id="raids">';
			/* ONE COPY, shared with ajax/get-raids.php, and pending leads --
			   see realms-raids.php. $outgoing_completed / $incoming_completed
			   were rendered near the top of this file on purpose (they
			   resolve finished raids), so they are handed in rather than
			   re-run. */
			$rr_out_done = $outgoing_completed;
			$rr_in_done  = $incoming_completed;
			include __DIR__ . '/realms-raids.php';
			echo "</div>";
		?>
	</div>
</div>
<?php } ?>

<?php if($realm_status){ ?>
<?php
/*
 * THE SAME FIVE VIEWS AS realms-map.php, FOR USER 1 ONLY.
 *
 * Built on the standalone public map first, which is not where the owner
 * actually looks at the map -- this is. The modes and the gate are the
 * same two calls, deliberately: a second definition of what "inactive"
 * means is a second thing to keep in step.
 *
 * GATED SERVER-SIDE. The mode is discarded for everybody else, so
 * ?realms=all typed by hand shows a member exactly what it shows them
 * today. Hiding the control is not the permission.
 */
require_once __DIR__ . '/admin-lib.php';
$rm_admin = adminIsSuper();
$rm_modes = realm_map_modes($conn);
$rm_mode  = 'active';
if ($rm_admin && isset($_GET['realms']) && isset($rm_modes[(string) $_GET['realms']])) {
	$rm_mode = (string) $_GET['realms'];
}
?>
<div class="row" id="map" style="display:none">	
	<div class="main">
<?php if ($rm_admin): ?>
		<?php /* Navigates rather than re-rendering: window.csvData is
		         emitted by PHP at the foot of this page, so asking the
		         server again IS the refresh.
		         NO #map ON THE ACTION. A GET form replaces the query and
		         drops the fragment, so that hash never arrived and the
		         page opened on Locations instead. The ?realms= parameter
		         is what reopens this tab now -- see rlHash below. */ ?>
		<form method="get" action="realms.php" class="rm-filter">
			<label for="rm-mode">Show</label>
			<select id="rm-mode" name="realms" onchange="this.form.submit()">
<?php foreach ($rm_modes as $rm_k => $rm_v): ?>
				<option value="<?php echo htmlspecialchars($rm_k); ?>"<?php
					echo $rm_k === $rm_mode ? ' selected' : ''; ?>><?php
					echo htmlspecialchars($rm_v['label']); ?></option>
<?php endforeach; ?>
			</select>
			<noscript><button type="submit">Show</button></noscript>
			<span class="rm-filter-note">Only you can see this.</span>
		</form>
<?php endif; ?>
	    <div id="container-wrapper">
	        <div id="container"></div>
	    </div>
	    <div class="popup-overlay" id="popup-overlay">
	        <div class="popup-content">
	            <button class="popup-close" id="popup-close">&#x2715;</button>
	            <img class="popup-image" id="popup-image" src="" alt="Realm Image">
	            <div class="popup-footer">
	                <img class="popup-avatar" id="popup-avatar" src="" alt="Avatar">
	                <div class="popup-info">
	                    <p class="popup-user" id="popup-user"></p>
	                    <p class="popup-realm" id="popup-realm"></p>
	                </div>
	            </div>
	            <div class="popup-stats">
	                <div class="popup-stat">
	                    <img class="popup-stat-icon" id="popup-faction-icon" src="" alt="">
	                    <span id="popup-faction-name"></span>
	                </div>
	                <div class="popup-stat">
	                    <span class="popup-stat-label">Avg Level</span>
	                    <span class="popup-stat-value" id="popup-avg-level"></span>
	                </div>
	                <div id="popup-raid-chips"></div>
	            </div>
	            <!-- The dossier: levels, garrison and named raids, filled by
	                 map.js from ajax/realm-dossier.php when the card opens. -->
	            <div class="popup-dossier" id="popup-dossier"></div>
	        </div>
	    </div>
	</div>
</div>
<div class="row" id="realms">
	<div class="main">
		<a name="realms" id="realms"></a>
		<?php
		if(checkRealm($conn) && checkRealmState($conn) == 1){
			/* ONE COPY, shared with ajax/get-realms.php -- see the partial. */
			include __DIR__ . '/realms-attack.php';
		}
		?>
	</div>
</div>
<?php } ?>
<?php
}else{
	echo "<div class='row'>";
	echo "<div class='side'>";
	echo "<h2>Connect Wallet</h2>";
	echo "<div class='content' id='player-stats'>";
	renderWalletConnection("missions");
	echo "</div>";
	echo "</div>";
	echo "<div class='main'>";
	echo "<h2>Welcome to Skulliance</h2>";
	echo "<p>Please connect a Cardano wallet to view realms.<br><br>Once you begin staking your NFTs, you will need to become a Skulliance member before you can claim items from the store.<br><br><a href='info.php'>View info on how to become a member of Skulliance.</a></p>";
	echo "</div>";
	echo "</div>";
} 
?>
<?php /* The bottom icon bar is gone; see .rl-nav at the top of the page. */ ?>
	<!-- Inventory Info Modal -->
	<div id="inventory-info-overlay" onclick="closeInventoryInfoModal()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:1006;"></div>
	<div id="inventory-info-modal" class="modal" style="display:none;z-index:1007;" onclick="closeInventoryInfoModal()">
		<div class="raid-modal-content" style="max-width:560px;max-height:80vh;overflow-y:auto;" onclick="event.stopPropagation()">
			<div class="raid-modal-header">
				<h2 style="margin:0;font-size:1rem;letter-spacing:0.04em;">Location Consumables Guide</h2>
				<button class="raid-modal-close" onclick="closeInventoryInfoModal()" aria-label="Close">&times;</button>
			</div>
			<p style="font-size:0.78rem;opacity:0.55;margin:0 0 14px;">Each location holds one of each consumable type. Offense locations: Armory, Barracks, Crypt, and Portal (Transport). Defense locations: Tower, Factory, and Mine.</p>
			<div class="inv-info-grid">
				<div class="inv-info-item">
					<img class="icon" src="icons/100-success.png" onerror="this.src='icons/skull.png'"/>
					<div>
						<strong>+4% Success</strong>
						<p>Adds 4% to the success chance for this location's type (offense/defense). Averaged across all locations in the group, up to 10% total. Survives until the location takes real damage.</p>
					</div>
				</div>
				<div class="inv-info-item">
					<img class="icon" src="icons/75-success.png" onerror="this.src='icons/skull.png'"/>
					<div>
						<strong>+3% Success</strong>
						<p>Adds 3% to the success chance for this location's type (offense/defense). Averaged across all locations in the group, up to 10% total. Survives until the location takes real damage.</p>
					</div>
				</div>
				<div class="inv-info-item">
					<img class="icon" src="icons/50-success.png" onerror="this.src='icons/skull.png'"/>
					<div>
						<strong>+2% Success</strong>
						<p>Adds 2% to the success chance for this location's type (offense/defense). Averaged across all locations in the group, up to 10% total. Survives until the location takes real damage.</p>
					</div>
				</div>
				<div class="inv-info-item">
					<img class="icon" src="icons/25-success.png" onerror="this.src='icons/skull.png'"/>
					<div>
						<strong>+1% Success</strong>
						<p>Adds 1% to the success chance for this location's type (offense/defense). Averaged across all locations in the group, up to 10% total. Survives until the location takes real damage.</p>
					</div>
				</div>
				<div class="inv-info-item">
					<img class="icon" src="icons/fast-forward.png" onerror="this.src='icons/skull.png'"/>
					<div>
						<strong>Fast Forward</strong>
						<p>Halves the upgrade duration for this location (rounded up, minimum 1 day). Burns when the upgrade completes or if the location takes real damage before it does.</p>
					</div>
				</div>
				<div class="inv-info-item">
					<img class="icon" src="icons/double-rewards.png" onerror="this.src='icons/skull.png'"/>
					<div>
						<strong>Double Rewards</strong>
						<p>Acts as a damage shield. When this location would take a hit, the shield absorbs it — only Double Rewards is consumed and all other consumables on this location survive intact. Burns on use.</p>
					</div>
				</div>
				<div class="inv-info-item">
					<img class="icon" src="icons/random-reward.png" onerror="this.src='icons/skull.png'"/>
					<div>
						<strong>Random Reward</strong>
						<p>When all locations of the same type (offense/defense) are stocked, a successful raid or defense triggers a free level credit to a random location. All Random Rewards in that group are consumed when triggered.</p>
					</div>
				</div>
			</div>
			<div class="raid-modal-footer">
				<input type="button" class="small-button" value="Close" onclick="closeInventoryInfoModal()"/>
			</div>
		</div>
	</div>

	<!-- Raid Detail Modal -->
	<?php /* The rich raid card, shown over the page. The card markup is
	         already in the document next to each compact row (hidden), so
	         this moves it in rather than re-rendering or re-fetching it --
	         no second copy of a 250-line renderer to keep in step. */ ?>
	<div id="raid-detail-overlay" onclick="closeRaidDetail()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.78);z-index:1010;"></div>
	<div id="raid-detail-modal" class="modal" style="display:none;z-index:1011;" onclick="closeRaidDetail()">
		<div class="raid-modal-content" style="max-width:640px;max-height:88vh;overflow-y:auto;" onclick="event.stopPropagation()">
			<div class="raid-modal-header">
				<h2 style="margin:0;font-size:1rem;letter-spacing:0.04em;">Raid</h2>
				<button class="raid-modal-close" onclick="closeRaidDetail()" aria-label="Close">&times;</button>
			</div>
			<div id="raid-detail-body"></div>
		</div>
	</div>

	<!-- Guide Modal -->
	<div id="guide-modal-overlay" onclick="closeGuideModal()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.75);z-index:1000;"></div>
	<div id="guide-modal" class="modal" style="display:none;z-index:1001;" onclick="closeGuideModal()">
		<div class="raid-modal-content" style="max-width:640px;max-height:85vh;overflow-y:auto;font-size:0.85rem;line-height:1.55;" onclick="event.stopPropagation()">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;">
				<h2 style="margin:0;font-size:1.1rem;letter-spacing:0.05em;color:#00c8a0;">Realm &amp; Raids Guide</h2>
				<button class="raid-modal-close" onclick="closeGuideModal()" aria-label="Close">&times;</button>
			</div>
			<div style="display:flex;flex-direction:column;gap:18px;">
				<div style="background:rgba(0,200,160,0.07);border:1px solid rgba(0,200,160,0.2);border-radius:8px;padding:14px 16px;">
					<div style="font-weight:600;color:#00c8a0;margin-bottom:6px;">&#127984; Your Realm</div>
					<p style="margin:0;opacity:0.8;">Your Realm is your base of operations. Build and upgrade locations to grow your power, defend against raiders, and earn rewards every night. Join a faction for your favorite project and earn even more rewards with the help of your fellow community members.</p>
				</div>
				<div style="background:rgba(74,144,217,0.07);border:1px solid rgba(74,144,217,0.2);border-radius:8px;padding:14px 16px;">
					<div style="font-weight:600;color:#4a90d9;margin-bottom:8px;">&#128205; Locations</div>
					<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
						<div><span style="opacity:0.55;font-size:0.78rem;">BARRACKS</span><br/>Enlist soldiers and train them for deployment. Higher level = faster training.</div>
						<div><span style="opacity:0.55;font-size:0.78rem;">ARMORY</span><br/>Generates gear drops nightly. Equip weapons &amp; armor to boost soldier power.</div>
						<div><span style="opacity:0.55;font-size:0.78rem;">TOWER</span><br/>Garrison trained soldiers here to defend your realm. Up to 10 defenders, +1% defense per soldier.</div>
						<div><span style="opacity:0.55;font-size:0.78rem;">PORTAL</span><br/>Launch raids against other realms. Higher level = more simultaneous raids &amp; larger squads.</div>
						<div><span style="opacity:0.55;font-size:0.78rem;">CRYPT</span><br/>Fallen soldiers rest here. Higher level = faster resurrection time.</div>
						<div><span style="opacity:0.55;font-size:0.78rem;">MINE &amp; FACTORY</span><br/>Passive resource generation. Upgrade to increase nightly yields of CARBON and consumables.</div>
					</div>
				</div>
				<div style="background:rgba(255,150,50,0.07);border:1px solid rgba(255,150,50,0.2);border-radius:8px;padding:14px 16px;">
					<div style="font-weight:600;color:#ff9632;margin-bottom:6px;">&#9876;&#65039; Raids</div>
					<p style="margin:0 0 8px;opacity:0.8;">Send soldiers through your Portal to raid other realms. Win to loot points from their realm. Lose and your soldiers can fall, and your own locations take damage.</p>
					<p style="margin:0;opacity:0.8;">Each raid pits your squad against the defender's Tower garrison. Gear levels and consumables tip the odds. Soldiers who die go to the Crypt and must wait to be resurrected before fighting again.</p>
				</div>
				<div style="background:rgba(180,100,255,0.07);border:1px solid rgba(180,100,255,0.2);border-radius:8px;padding:14px 16px;">
					<div style="font-weight:600;color:#b464ff;margin-bottom:8px;">&#129514; Consumables</div>
					<div style="display:flex;flex-direction:column;gap:6px;">
						<div style="display:flex;gap:10px;align-items:flex-start;"><img class="icon" src="icons/fast-forward.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;flex-shrink:0;margin-top:2px;"/><span><strong>Fast Forward</strong>: Halves location upgrades, training time (Barracks) or resurrection time (Crypt) while active.</span></div>
						<div style="display:flex;gap:10px;align-items:flex-start;"><img class="icon" src="icons/double-rewards.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;flex-shrink:0;margin-top:2px;"/><span><strong>Double Rewards</strong>: Acts as a shield. Absorbs one incoming raid hit and is consumed on use.</span></div>
						<div style="display:flex;gap:10px;align-items:flex-start;"><img class="icon" src="icons/random-reward.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;flex-shrink:0;margin-top:2px;"/><span><strong>Random Reward</strong>: When all locations of the same side (offense/defense) are stocked and a raid is won, grants a free level-up to a random location.</span></div>
						<div style="display:flex;gap:10px;align-items:flex-start;"><img class="icon" src="icons/100-success.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;flex-shrink:0;margin-top:2px;"/><span><strong>+4% Success</strong>: Adds 4% to the raid success chance for this location's side (offense/defense). Averaged across all locations in the group, up to +10% total.</span></div>
						<div style="display:flex;gap:10px;align-items:flex-start;"><img class="icon" src="icons/75-success.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;flex-shrink:0;margin-top:2px;"/><span><strong>+3% Success</strong>: Adds 3% to the raid success chance for this location's side.</span></div>
						<div style="display:flex;gap:10px;align-items:flex-start;"><img class="icon" src="icons/50-success.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;flex-shrink:0;margin-top:2px;"/><span><strong>+2% Success</strong>: Adds 2% to the raid success chance for this location's side.</span></div>
						<div style="display:flex;gap:10px;align-items:flex-start;"><img class="icon" src="icons/25-success.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;flex-shrink:0;margin-top:2px;"/><span><strong>+1% Success</strong>: Adds 1% to the raid success chance for this location's side.</span></div>
					</div>
				</div>
				<div style="background:rgba(255,200,0,0.06);border:1px solid rgba(255,200,0,0.18);border-radius:8px;padding:14px 16px;">
					<div style="font-weight:600;color:#ffc800;margin-bottom:6px;">&#128161; Getting Started</div>
					<ol style="margin:0;padding-left:18px;opacity:0.8;display:flex;flex-direction:column;gap:4px;">
						<li>Activate your Realm and upgrade your Barracks to unlock soldier training.</li>
						<li>Enlist NFTs as soldiers and train them: trained soldiers can be deployed to the Tower garrison or sent on raids.</li>
						<li>Upgrade your Armory to generate gear (weapons/armor), then equip your soldiers for better odds in combat.</li>
						<li>Garrison your best soldiers in the Tower to protect your defensive locations from incoming raids.</li>
						<li>Once your Portal is upgraded, launch more raids to loot points from rival realms.</li>
					</ol>
				</div>
			</div>
			<div class="raid-modal-footer" style="margin-top:20px;">
				<button class="small-button" onclick="closeGuideModal()">Close</button>
			</div>
		</div>
	</div>

	<!-- Location Modal (Portal / Barracks / Crypt / Tower / Mine / Factory / Armory) -->
	<div id="location-modal-overlay" onclick="closeLocationModal()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:1000;"></div>
	<div id="location-modal" class="modal" style="display:none;z-index:1001;" role="dialog" aria-modal="true" onclick="closeLocationModal()">
		<div class="raid-modal-content" style="max-width:600px;max-height:85vh;overflow-y:auto;" id="location-modal-inner" onclick="event.stopPropagation()">
			<div class="raid-modal-header" id="location-modal-header">
				<h2 style="margin:0;font-size:1rem;letter-spacing:0.04em;" id="location-modal-title">Loading...</h2>
				<button class="raid-modal-close" onclick="closeLocationModal()" aria-label="Close">&times;</button>
			</div>
			<div id="location-modal-body" style="padding:4px 0 8px;">
				<div style="text-align:center;padding:20px;opacity:0.5;">Loading...</div>
			</div>
			<div class="raid-modal-footer" id="location-modal-footer" style="display:none;">
				<input type="button" class="small-button" value="Close" onclick="closeLocationModal()"/>
			</div>
		</div>
	</div>

	<!-- Deployment Configuration Modal -->
	<div id="deploy-config-overlay" onclick="closeDeployConfig()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.75);z-index:1004;"></div>
	<div id="deploy-config-modal" class="modal" style="display:none;z-index:1005;" role="dialog" aria-modal="true" onclick="closeDeployConfig()">
		<div class="raid-modal-content" style="max-width:480px;max-height:85vh;overflow-y:auto;" onclick="event.stopPropagation()">
			<div class="raid-modal-header">
				<h2 style="margin:0;font-size:1rem;letter-spacing:0.04em;">Deployment Configuration</h2>
				<button class="raid-modal-close" onclick="closeDeployConfig()" aria-label="Close">&times;</button>
			</div>
			<div style="display:flex;flex-direction:column;gap:14px;padding:4px 0 10px;">
				<div class="deploy-axis">
					<div class="deploy-axis-label">Force Size</div>
					<div class="deploy-tier-group">
						<button class="deploy-tier-btn" data-axis="amount" data-value="blitz" onclick="setDeployTier('amount','blitz')">Blitz</button>
						<button class="deploy-tier-btn" data-axis="amount" data-value="tactical" onclick="setDeployTier('amount','tactical')">Tactical</button>
						<button class="deploy-tier-btn" data-axis="amount" data-value="recon" onclick="setDeployTier('amount','recon')">Recon</button>
					</div>
				</div>
				<div class="deploy-axis">
					<div class="deploy-axis-label">Weapon Priority</div>
					<div class="deploy-tier-group">
						<button class="deploy-tier-btn" data-axis="weapon" data-value="aggressive" onclick="setDeployTier('weapon','aggressive')">Aggressive</button>
						<button class="deploy-tier-btn" data-axis="weapon" data-value="balanced" onclick="setDeployTier('weapon','balanced')">Balanced</button>
						<button class="deploy-tier-btn" data-axis="weapon" data-value="stealth" onclick="setDeployTier('weapon','stealth')">Stealth</button>
					</div>
				</div>
				<div class="deploy-axis">
					<div class="deploy-axis-label">Armor Priority</div>
					<div class="deploy-tier-group">
						<button class="deploy-tier-btn" data-axis="armor" data-value="heavy" onclick="setDeployTier('armor','heavy')">Heavy</button>
						<button class="deploy-tier-btn" data-axis="armor" data-value="medium" onclick="setDeployTier('armor','medium')">Medium</button>
						<button class="deploy-tier-btn" data-axis="armor" data-value="light" onclick="setDeployTier('armor','light')">Light</button>
					</div>
				</div>
				<div id="deploy-preview" style="font-size:0.82rem;opacity:0.65;text-align:center;min-height:1.2em;"></div>
			</div>
			<div class="raid-modal-footer">
				<label style="font-size:0.8rem;opacity:0.65;margin-right:auto;"><input type="checkbox" id="deploy-save-config" checked> Save configuration</label>
				<button class="button" onclick="confirmDeployConfig()">Continue</button>
				<button class="small-button" onclick="closeDeployConfig()">Cancel</button>
			</div>
			<div style="margin-top:16px;border-top:1px solid rgba(255,255,255,0.06);padding-top:14px;display:flex;flex-direction:column;gap:8px;">
				<div style="font-size:0.68rem;text-transform:uppercase;letter-spacing:0.08em;opacity:0.4;margin-bottom:2px;">Raid Mechanics</div>
				<div style="background:rgba(255,255,255,0.03);border-radius:8px;padding:10px 12px;">
					<div style="font-size:0.72rem;color:#00c8a0;margin-bottom:6px;font-weight:600;">⚔️ Offense Score</div>
					<div style="font-size:0.75rem;opacity:0.65;line-height:1.6;">Your <strong style="color:#c8dce8;">Armory</strong>, <strong style="color:#c8dce8;">Barracks</strong>, and <strong style="color:#c8dce8;">Crypt</strong> levels drive your raid power, weighted by how fully you've filled your Barracks with trained soldiers. Consumables can tip a close matchup.</div>
				</div>
				<div style="display:flex;gap:8px;">
					<div style="flex:1;background:rgba(255,255,255,0.03);border-radius:8px;padding:10px 12px;">
						<div style="font-size:0.72rem;color:#ff9944;margin-bottom:5px;font-weight:600;">💀 On Victory</div>
						<div style="font-size:0.75rem;opacity:0.65;line-height:1.5;">Raiders' combined weapon levels raise garrison death chance (<strong style="color:#c8dce8;">+3%</strong> per level). Garrison armor resists: <strong style="color:#c8dce8;">-4%</strong> per armor level.</div>
					</div>
					<div style="flex:1;background:rgba(255,255,255,0.03);border-radius:8px;padding:10px 12px;">
						<div style="font-size:0.72rem;color:#ff6b6b;margin-bottom:5px;font-weight:600;">🛡️ On Defeat</div>
						<div style="font-size:0.75rem;opacity:0.65;line-height:1.5;">Each raider rolls individually. <strong style="color:#c8dce8;">70%</strong> base death chance, reduced by <strong style="color:#c8dce8;">5%</strong> per armor level (min <strong style="color:#c8dce8;">5%</strong>).</div>
					</div>
				</div>
			</div>
		</div>
	</div>

	<!-- Raid Soldier Selection Modal -->
	<div id="raid-soldiers-overlay" onclick="closeRaidSoldierModal()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.75);z-index:1004;"></div>
	<div id="raid-soldiers-modal" class="modal" style="display:none;z-index:1005;" role="dialog" aria-modal="true" onclick="closeRaidSoldierModal()">
		<div class="raid-modal-content" style="max-width:560px;max-height:82vh;overflow-y:auto;" onclick="event.stopPropagation()">
			<div class="raid-modal-header">
				<h2 style="margin:0;font-size:1rem;">Select Soldiers for Raid</h2>
				<button class="raid-modal-close" onclick="closeRaidSoldierModal()" aria-label="Close">&times;</button>
			</div>
			<p style="font-size:0.78rem;opacity:0.55;margin:0 0 10px;">Select up to <?php echo min(intval(isset($levels[1]) ? $levels[1] : 0), 10); ?> trained soldiers from your Barracks (max 10 per raid). Their equipped weapon and armor will go on this raid.</p>
			<div id="raid-soldiers-grid"><div style="text-align:center;padding:20px;opacity:0.5;">Loading...</div></div>
			<div class="raid-modal-footer">
				<span id="raid-soldiers-count" style="font-size:0.8rem;opacity:0.65;margin-right:auto;">0 / 10 selected</span>
				<button class="button" onclick="confirmRaidSoldierSelection()">Continue</button>
				<button class="small-button" onclick="skipRaidSoldierSelection()">Skip</button>
				<button class="small-button" onclick="closeRaidSoldierModal()">Cancel</button>
			</div>
		</div>
	</div>

	<!-- Enlist Picker Modal (child of barracks) -->
	<div id="enlist-modal-overlay" onclick="closeEnlistPicker()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:1002;"></div>
	<div id="enlist-modal" class="modal" style="display:none;z-index:1003;" role="dialog" aria-modal="true" onclick="closeEnlistPicker()">
		<div class="raid-modal-content" style="max-width:580px;max-height:80vh;overflow-y:auto;" onclick="event.stopPropagation()">
			<div class="raid-modal-header">
				<h2 style="margin:0;font-size:1rem;">Enlist Soldiers</h2>
				<button class="raid-modal-close" onclick="closeEnlistPicker()" aria-label="Close">&times;</button>
			</div>
			<p style="font-size:0.78rem;opacity:0.55;margin:0 0 8px;">Select NFTs to enlist. Partner NFTs cost 2 slots each.</p>
			<select id="enlist-project-filter" style="display:none;width:100%;margin-bottom:6px;background:#1a1a1a;color:#fff;border:1px solid rgba(255,255,255,0.2);border-radius:6px;padding:5px 8px;font-size:0.82rem;" onchange="filterEnlistByProject(this.value)">
				<option value="">All Projects</option>
			</select>
			<select id="enlist-collection-filter" style="display:none;width:100%;margin-bottom:6px;background:#1a1a1a;color:#fff;border:1px solid rgba(255,255,255,0.2);border-radius:6px;padding:5px 8px;font-size:0.82rem;" onchange="filterEnlistByCollection(this.value)">
				<option value="">All Collections</option>
			</select>
			<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
				<span id="enlist-selected-count" style="font-size:0.8rem;opacity:0.65;">0 of <?php echo intval($barracks_slots_open); ?> slots selected</span>
				<input type="button" id="enlist-select-all-btn" class="small-button" value="Select All" onclick="selectAllEligible()"/>
			</div>
			<div id="enlist-picker-body"><div style="text-align:center;padding:20px;opacity:0.5;">Loading...</div></div>
			<div class="raid-modal-footer">
				<input type="button" class="button" value="Enlist Selected" onclick="confirmEnlist()"/>
				<input type="button" id="enlist-clear-all-btn" class="small-button" value="Clear All" onclick="clearAllEnlist()" style="display:none;"/>
				<input type="button" class="small-button" value="Cancel" onclick="closeEnlistPicker()"/>
			</div>
		</div>
	</div>

	<!-- Raid Consumables Modal -->
	<div id="raid-consumables-overlay" onclick="closeRaidConsumablesModal()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:1008;"></div>
	<div id="raid-consumables-modal" class="modal" style="display:none;z-index:1009;" onclick="closeRaidConsumablesModal()">
		<div class="raid-modal-content" onclick="event.stopPropagation()">
			<div class="raid-modal-header">
				<h2 style="margin:0;font-size:1rem;letter-spacing:0.04em;">Customize Raid Consumables</h2>
				<button class="raid-modal-close" onclick="closeRaidConsumablesModal()" aria-label="Close">&times;</button>
			</div>
			<p style="font-size:0.78rem;opacity:0.55;margin:0 0 14px;">Select which consumables to use. Checked items will be consumed on launch.</p>
			<div id="raid-con-modal-items" class="raid-con-item-grid"></div>
			<div id="raid-con-modal-summary" class="raid-con-summary"></div>
			<div class="raid-modal-footer">
				<label style="font-size:0.8rem;opacity:0.65;margin-right:auto;"><input type="checkbox" id="raid-con-save-config" checked> Save configuration</label>
				<input type="button" class="button" id="raid-con-modal-start-btn" value="Start Raid" onclick="startRaidFromModal()"/>
				<input type="button" class="small-button" value="Cancel" onclick="closeRaidConsumablesModal()"/>
			</div>
		</div>
	</div>

</div>
</div>

<!-- ── Raid Launch Animation Overlay ───────────────────────── -->
<div id="raid-anim-overlay" aria-hidden="true">
	<div id="raid-anim-field">
		<div id="raid-anim-loading" class="rla-loading">Preparing raid&hellip;</div>
		<div id="rla-attacker" class="rla-side" style="display:none"></div>
		<div id="rla-defender" class="rla-side" style="display:none"></div>
	</div>
	<div id="raid-anim-status" class="rla-status"></div>
	<div id="raid-anim-result" class="rla-result-card"></div>
	<div class="rla-btn-row">
		<button class="rla-skip-btn" onclick="dismissRaidAnimation()">Skip</button>
		<button id="rla-skip-all-btn" class="rla-skip-btn" style="display:none" onclick="skipAllRaidAnimations()">Skip All</button>
	</div>
</div>

</body>
<?php
getFactionsRealmsMapData($conn, isset($rm_mode) ? $rm_mode : 'active');
getActiveRaidsMapData($conn);
if($realm_status && isset($_SESSION['userData']['user_id'])){
	echo "<script>window.myRealmId = ".(int)getRealmID($conn).";</script>";
$_raidDeployConfig = isset($_SESSION['raidDeployConfig']) ? $_SESSION['raidDeployConfig'] : array('amount'=>'tactical','weapon'=>'balanced','armor'=>'medium');
}
// Close DB Connection
$conn->close();
?>
<script type="module" src="wallet.js?v=<?php echo skl_asset_v(); ?>"></script>
<script type="text/javascript" src="skulliance.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php /* map-kit.js FIRST: map.js uses its globals at parse time for its own
         top-level const initialisers, and the Rivalries map on the Arena
         loads the same kit. Swap the order and the realm map dies with an
         undefined-function error before it draws anything. */ ?>
<script type="text/javascript" src="map-kit.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php /* map-world.js before map.js for the same reason as map-kit: map.js
         calls mwWorld() to build the continent. It is pure geometry with no
         DOM, so a load failure costs the coastline and nothing else --
         worldLayout() checks the function exists and falls back to the old
         packing. */ ?>
<script type="text/javascript" src="map-world.js?v=<?php echo skl_asset_v(); ?>"></script>
<script type="text/javascript" src="map.js?v=<?php echo skl_asset_v(); ?>"></script>
<script type="text/javascript" src="swipe-nav.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php
/*
 * TAKING THE LOADER DOWN, DEFINED ONCE AND EMITTED TWICE.
 *
 * THE BUG. This lived inside the if($realm_status) block below -- which
 * runs to the END OF THE FILE -- so it was the one thing that lifts the
 * full-screen loader and it never rendered for a player who has no realm
 * yet. They got a locked overlay with the rail easing out around 90%,
 * on every device, with a perfectly good Create Realm form sitting
 * underneath it. Reported by a new player who went to Realms to make one,
 * which is exactly who cannot have a realm.
 *
 * WHY IT IS NOT SIMPLY HOISTED OUT. The comment it carried is right: it is
 * inside that block deliberately, because everything below is ONE <script>
 * and a PHP warning printed into any of it is a parse error that stops the
 * lot -- which has happened twice. Keeping the removal in there makes that
 * failure VISIBLE as a stuck loader rather than a silently half-dead page.
 * A separate <script> tag is parsed independently and would have taken the
 * loader down over the wreckage.
 *
 * So the canary stays for a player who HAS a realm, and the else branch
 * below covers the player who does not -- for whom that block, and its
 * entire failure mode, does not exist.
 */
$rl_loader_off = "(function () {\n"
               . "\t\tvar l = document.getElementById('rl-loader');\n"
               . "\t\tif (!l) return;\n"
               . "\t\tl.classList.add('gone');\n"
               . "\t\tsetTimeout(function () { l.remove(); }, 450);\n"
               . "\t}());";
?>
<?php if(!$realm_status){ ?>
<script type='text/javascript'>
	<?php echo $rl_loader_off; ?>
</script>
<?php } ?>
<?php if($realm_status){ ?>
<script type='text/javascript'>
	/* THE PAGE IS HERE, so the loader goes. Not on window.load -- that waits
	   on the map's artwork and every location icon, and the page is usable
	   long before the last one decodes.

	   FIRST STATEMENT IN THE BLOCK ON PURPOSE -- see the note above where
	   this is defined. A PHP warning anywhere below is a parse error that
	   stops this whole script, and then the loader staying up is the
	   symptom. */
	<?php echo $rl_loader_off; ?>

	document.getElementById('back-to-top-button').style.zIndex = "-1";
	/*
	 * NO NUDGES ANY MORE, ON ANY SECTION.
	 *
	 * #map -100, #raids -55, #realms -95 and #realm -25 all existed for the
	 * same reason: each section used to carry an <h2> OUTSIDE its .content,
	 * and the nudge pulled the panel back up over it. Not one of those
	 * headings is outside a panel now -- the realm name went into the realm
	 * panel, the raid lists render their own headings inside .content.raids,
	 * the map never had one, and the Attack title has just moved inside
	 * .content.realms with the Sort By control. What is left is four
	 * sections lifted up under the nav for no reason; #realms at -95 is most
	 * of why that panel's title looked wrong.
	 *
	 * The #realm one is worth repeating: I removed it once, "measured" that
	 * it made things worse, and put it back -- against a browser tab still
	 * showing the OLD page, which of course still had the heading outside.
	 * Reload before measuring.
	 *
	 * The -25px existed to pull this column up over an <h2> that sat
	 * OUTSIDE .content -- 44px of heading plus its margin, in a column
	 * whose sibling starts its panel immediately. The realm name is
	 * inside the panel now, so both columns begin at .main/.side's own
	 * 20px padding and line up on their own; the nudge just lifted the
	 * right one 25px clear of the left and clipped the title.
	 *
	 * I removed this once, "measured" that it made things worse, and
	 * put it back -- against a browser tab still showing the OLD page,
	 * which of course still had the heading outside. Reload before
	 */

	/*
	 * ONE PLACE THAT KNOWS THE NAV.
	 *
	 * What was here instead was twenty unguarded
	 * getElementById('<section>-icon') calls against the bottom icon bar.
	 * Every one of them was a dereference with nothing checking it, so the
	 * day an icon was renamed or removed the very first statement of this
	 * 1,500-line block threw and the page came back as one long stack of
	 * panels with no working buttons -- twice. These three helpers return
	 * or do nothing instead, and every later caller goes through them.
	 */
	function rlNavLink(sec){
		var nav = document.getElementById('rl-nav');
		return nav ? nav.querySelector('a[data-sec="' + sec + '"]') : null;
	}
	function rlMark(sec){
		var nav = document.getElementById('rl-nav');
		if (!nav) return;
		[].forEach.call(nav.querySelectorAll('a[data-sec]'), function(a){
			a.classList.toggle('on', a.getAttribute('data-sec') === sec);
		});
	}
	/*
	 * A PANEL AND WHATEVER WRAPS IT GO TOGETHER.
	 *
	 * #realm and #raids are not top-level: each sits inside a .main (and
	 * #realm inside #row0's .main), and .main carries 20px of padding. So
	 * hiding the panel alone left its wrapper behind as 40px of empty
	 * gutter -- twice, which is 80px of navy nothing stacked above whichever
	 * section you were actually looking at. Reported as a gap before the
	 * map, that being the section which most often follows both.
	 *
	 * The ids stay on the INNER divs, because that is what the refresh
	 * endpoints write innerHTML into; the wrappers are marked instead.
	 */
	function rlPanel(sec, on){
		var el = document.getElementById(sec);
		if (el) el.style.display = on ? 'block' : 'none';
		var wrap = document.querySelector('[data-wrap="' + sec + '"]');
		if (wrap) wrap.style.display = on ? '' : 'none';
	}

	/* ONE panel is not a destination of its own: on a wide screen the realm
	   rides alongside the locations, so its link comes out. The MAP used to
	   come out on a phone for the same reason -- it rode under the realm
	   panel -- but it could not actually render there, because map.css hid
	   it outright below 768px. It composes at a fixed design width and
	   scales to the screen now, so it is a destination like the rest and
	   sits last, being the one thing on this page you only look at. */
	var rlWide = $(window).width() > 700;
	if (rlWide) { var hide = rlNavLink('realm'); if (hide) hide.style.display = 'none'; }

	/*
	 * A SECTION IN THE HASH OPENS THAT SECTION.
	 *
	 * The nav's own links are #locations/#realms/#raids/#realm/#map, but
	 * only #realm-image and #realm-name were ever honoured on load -- so an
	 * incoming link to #raids landed on Locations, and so did a refresh or
	 * a Back after clicking a tab. DHC Fighters' trait-drop list pointed at
	 * the old standalone raids.php instead, which renders the raid lists
	 * with none of this page's CSS; that page now redirects here, and this
	 * is what makes the destination correct rather than merely styled.
	 *
	 * Whitelisted against the nav's own data-sec values: a hash is user
	 * input and rlPanel() takes it as a selector.
	 */
	var rlHash = (window.location.hash || '').replace('#', '');
	var rlSections = ['locations', 'realms', 'raids', 'realm', 'map'];

	/*
	 * ?realms= OPENS THE MAP, BECAUSE A GET FORM THROWS THE FRAGMENT AWAY.
	 *
	 * REPORTED: "Changing the filter reloads to a blank page. I have to
	 * refresh. Navigate back to the map to see it."
	 *
	 * The view filter is a GET form whose action was realms.php#map, and
	 * a browser submitting a GET form REPLACES the whole query and drops
	 * the hash -- the URL that comes back is realms.php?realms=all with
	 * no #map on it at all. So the branch below saw no section, fell to
	 * the default, and opened Locations: the map you were looking at,
	 * gone, after an action whose entire purpose was to change the map.
	 *
	 * Keyed on the PARAMETER rather than on the fragment, so it does not
	 * depend on a hash surviving a round trip it does not survive.
	 */
	if (/[?&]realms=/.test(window.location.search || '')) rlHash = 'map';

	if(window.location.hash == "#realm-image" || window.location.hash == "#realm-name"){
		rlPanel('locations', rlWide);
		rlPanel('realm', true);
		rlMark(rlWide ? 'locations' : 'realm');
	}else if(rlSections.indexOf(rlHash) !== -1){
		/* Same path a tab click takes, so an arrival and a click cannot end
		   up in different states. */
		rlNav(rlHash);
	}else{
		rlPanel('locations', true);
		if(!rlWide) rlPanel('realm', false);
		rlMark('locations');
	}
	/*
	 * EXCEPT THE ONE JUST OPENED.
	 *
	 * These three ran unconditionally, AFTER the branch above had already
	 * chosen a section -- so arriving at #map, #raids or #realms marked
	 * the tab and then immediately hid the panel behind it. The nav said
	 * Map and the page showed nothing, which is what "reloads to a blank
	 * page" was: not the filter, and not the fragment, but the section
	 * being closed a line after it was opened.
	 *
	 * It defeated the hash handling above for three of its five sections,
	 * and had done since those lines were written -- the comment there
	 * describes a fix that only ever worked for #realm and #locations.
	 *
	 * They are still needed: neither the #realm-image branch nor the
	 * default one closes these, and a section left open underneath is the
	 * empty-gutter bug the wrappers exist for. So they hide everything
	 * except what was chosen.
	 */
	['map', 'raids', 'realms'].forEach(function (s) {
		if (s !== rlHash) rlPanel(s, false);
	});

	/*
	 * SWIPE BETWEEN SECTIONS ON A PHONE.
	 *
	 * The nav is a five-wide horizontal scroller down there; a swipe gets
	 * to the far end without reaching for it. swipe-nav.js clicks the next
	 * visible link rather than calling toggleSections itself, so this adds
	 * no second idea of what a section change is -- and the link it skips
	 * on a narrow screen (Map, which rides under the realm) is skipped here
	 * too, because it is display:none and has no offsetParent.
	 *
	 * Nothing happens while a modal is up: the manage dialogs, the raid
	 * detail card and the launch animation all sit over the page, and
	 * swapping the page under them is never what the swipe meant.
	 */
	if (window.SkullSwipe) SkullSwipe.init('rl-nav', {
		blocked: function () {
			var els = document.querySelectorAll(
				'.modal, .popup-overlay, #raid-detail-modal, #raid-detail-overlay, #raid-anim-overlay');
			for (var i = 0; i < els.length; i++) if (els[i].offsetParent !== null) return true;
			return false;
		}
	});

<?php if ($rl_never_raided): ?>
	/*
	 * NEVER RAIDED: OPEN ON THE RAID PANEL.
	 *
	 * Through rlNav, the same call the nav links make, rather than a second
	 * way of switching sections -- the panels load over ajax and reinventing
	 * that here is how the two would drift.
	 *
	 * NOT WHEN THEY ARRIVED SOMEWHERE SPECIFIC. A #hash means they followed
	 * a link to a section, and overriding that would be worse than the
	 * problem being fixed. And it is skipped on a fresh ?establish, where
	 * the realm is seconds old and there is nothing to raid with yet.
	 */
	if (!window.location.hash && typeof rlNav === 'function') rlNav('realms');
<?php endif; ?>
	
	/*
	 * THEME AND FACTION, WITHOUT A PAGE RELOAD.
	 *
	 * Both used to submit a form: the theme through a hidden
	 * #filterNFTsForm, the faction with an inline factionsForm.submit().
	 * This page is heavy enough to need a loading screen, so changing one
	 * dropdown meant re-running seven priced locations, the map data, the
	 * raid lists and the roster, and losing your scroll position, to alter
	 * one image or one row. A refusal was worse: the page came back with a
	 * JS alert() over it.
	 *
	 * The server still decides. ajax/realm-identity.php re-checks ownership
	 * with the same verifyRealmTheme()/verifyRealmFaction() the form handler
	 * used, and takes the realm from the session rather than the request.
	 */
	function setRealmIdentity(what, value, sel){
		var field = sel.closest('.ri-field');
		var msg   = document.getElementById('ri-msg');
		var prev  = sel.getAttribute('data-was') || '';
		if (field) field.classList.add('saving');
		sel.disabled = true;
		if (msg) msg.hidden = true;

		var body = 'what=' + encodeURIComponent(what) + '&value=' + encodeURIComponent(value);
		fetch('ajax/realm-identity.php', {
			method: 'POST', credentials: 'same-origin',
			headers: {'Content-Type': 'application/x-www-form-urlencoded'},
			body: body
		}).then(function(r){ return r.json(); })
		  .then(function(j){
			sel.disabled = false;
			if (field) field.classList.remove('saving');
			if (!j || !j.ok) {
				/* PUT THE DROPDOWN BACK. A refused change that leaves the
				   select showing the thing you cannot have reads as saved. */
				if (prev !== '') sel.value = prev;
				if (msg) { msg.textContent = (j && j.message) || 'That did not save.';
				           msg.className = 'ri-msg bad'; msg.hidden = false; }
				return;
			}
			sel.setAttribute('data-was', sel.value);
			if (j.image) {
				var img = document.getElementById('ri-image');
				/* Cache-bust: the filename is the project id, so the browser
				   would otherwise reuse a theme you just changed away from. */
				if (img) img.src = j.image + '?v=' + Date.now();
			}
			if (msg) { msg.textContent = j.message || 'Saved.';
			           msg.className = 'ri-msg'; msg.hidden = false;
			           setTimeout(function(){ msg.hidden = true; }, 2600); }
		  })
		  .catch(function(){
			sel.disabled = false;
			if (field) field.classList.remove('saving');
			if (prev !== '') sel.value = prev;
			if (msg) { msg.textContent = 'Could not reach the server.';
			           msg.className = 'ri-msg bad'; msg.hidden = false; }
		  });
	}
	/* Remember what each select was on, so a refusal can put it back. */
	(function(){
		['filterNFTs','faction'].forEach(function(id){
			var el = document.getElementById(id);
			if (el) el.setAttribute('data-was', el.value);
		});
	}());

	/*
	 * THE RAID DETAIL MODAL.
	 *
	 * The full card is already in the page beside each compact row, inside a
	 * hidden .rc-detail. This CLONES it into the modal rather than moving it,
	 * so the row keeps its own copy and re-opening works after the list is
	 * refreshed. Everything inside is loading=lazy, so a card nobody opens
	 * never fetches its theme art or avatars.
	 */
	/* The list shows its first few and keeps the rest one press away. The
	   sections used to collapse instead, which hid everything including the
	   raid you came to look at. */
	/* The nav links carry real hrefs so they work without JS and can be
	   opened in a new tab; this stops the jump and switches instead. */
	function rlNav(section){
		toggleSections(section);
		return false;
	}

	function showAllRaidRows(btn){
		var list = btn.closest('.content.raids');
		if (!list) return;
		[].forEach.call(list.querySelectorAll('.rr-more'), function(r){ r.hidden = false; });
		btn.parentNode.remove();
	}

	function openRaidDetail(raidId){
		var src = document.getElementById('raid-detail-' + raidId);
		var body = document.getElementById('raid-detail-body');
		if (!src || !body) return;
		body.innerHTML = src.innerHTML;
		/* The clone carries ids that now exist twice -- strip them so nothing
		   getElementById's its way into the copy instead of the original. */
		[].forEach.call(body.querySelectorAll('[id]'), function(el){ el.removeAttribute('id'); });
		document.getElementById('raid-detail-overlay').style.display = 'block';
		document.getElementById('raid-detail-modal').style.display = 'block';
		/* Countdowns in the clone are driven by the same tick that drives the
		   originals, which walks .countdown[data-deadline] -- nothing to wire. */
	}
	function closeRaidDetail(){
		document.getElementById('raid-detail-overlay').style.display = 'none';
		document.getElementById('raid-detail-modal').style.display = 'none';
		document.getElementById('raid-detail-body').innerHTML = '';
	}
	document.addEventListener('keydown', function(e){
		if (e.key === 'Escape' && document.getElementById('raid-detail-modal').style.display === 'block') closeRaidDetail();
	});

	function toggleSections(selection){
		window.scrollTo(0, 0);
		var sections = ['locations','map','realm','raids','realms'];
		/* Through rlPanel, so the wrappers come down with their panels --
		   writing style.display straight onto the section here is exactly
		   what left the empty gutters behind. */
		sections.forEach(function(s){ rlPanel(s, false); });
		if(!document.getElementById(selection)) return;
		rlMark(selection);

		// Map: just toggle visibility — reinitializing the SVG map via AJAX is not supported
		if(selection === 'map'){
			rlPanel('map', true);
			return;
		}

		var loadingHtml = '<div style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;min-height:70vh;">'
			+ '<div style="animation:lp 1.2s ease-in-out infinite;"><img src="/staking/pwa/skulliance-logo-icon.png" alt="" width="26" height="36"></div>'
			+ '<div style="width:180px;height:3px;background:rgba(255,255,255,.08);border-radius:2px;overflow:hidden;">'
			+   '<div style="height:100%;background:#00c8a0;width:0%;animation:lb 4s ease-out forwards;"></div>'
			+ '</div>'
			+ '<div style="font-size:.75rem;color:rgba(255,255,255,.35);letter-spacing:.1em;text-transform:uppercase;">Loading</div>'
			+ '</div>';

		/* rlPanel, NOT container.style.display. #realm and #raids each sit
		   inside a wrapper that rlPanel hides with them, so showing the
		   panel directly left the wrapper down and the section rendered
		   into something invisible -- which is exactly what happened when
		   the wrappers were introduced and only the HIDE path was routed
		   through the helper. Every show and every hide goes through it. */
		var container = document.getElementById(selection);
		rlPanel(selection, true);
		container.innerHTML = loadingHtml;

		$.get('ajax/get-' + selection + '.php', function(html){
			container.innerHTML = html;
			if(typeof _checkStockButtonStates === 'function') _checkStockButtonStates();
		}).fail(function(){
			container.innerHTML = '<p style="padding:20px;opacity:0.5;text-align:center;">Failed to load section.</p>';
		});

		// Desktop: locations shows realm panel alongside it
		if($(window).width() > 700 && selection === 'locations'){
			var realmEl = document.getElementById('realm');
			rlPanel('realm', true);
			realmEl.innerHTML = loadingHtml;
			$.get('ajax/get-realm.php', function(html){
				realmEl.innerHTML = html;
			});
		}
		/* The map no longer rides under the realm panel on a phone. It was
		   put there when it had no link of its own, and it was invisible
		   there anyway -- map.css hid #map below 768px. It has its own tab
		   now. */
	}
	_checkStockButtonStates();

	/* ── RAID SOLDIER SELECTION ──────────────────────────── */
	// Intercept openRaidConsumablesModal to show soldier picker first
	var _portalLevel              = Math.min(<?php echo intval(isset($levels[1]) ? $levels[1] : 0); ?>, 10);
	var _nftProjectTree           = <?php echo json_encode($nft_project_tree); ?>;
	var _barracksOpenSlots        = <?php echo intval($barracks_slots_open); ?>;
	var _raidSoldierSelectedIds   = [];
	var _raidSoldiersDefenseId    = null;
	var _raidSoldiersDuration     = null;
	var _raidSoldiersButton       = null;
	var _raidSoldiersConsumables  = null;

	/* ── DEPLOYMENT CONFIG ────────────────────────────────── */
	var _deployConfig   = <?php echo json_encode($_raidDeployConfig); ?>;
	var _deployRaiders  = [];

	function openDeployConfig(defenseId, duration, mode, raidButton) {
		_raidSoldiersDefenseId   = defenseId;
		_raidSoldiersDuration    = duration;
		_raidSoldiersConsumables = mode;
		_raidSoldiersButton      = raidButton || null;
		_applyDeployConfigUI();
		document.getElementById('deploy-config-overlay').style.display = 'block';
		document.getElementById('deploy-config-modal').style.display   = 'flex';
		$.getJSON('ajax/get-available-raiders.php', function(raiders) {
			_deployRaiders = raiders || [];
			_updateDeployPreview();
		});
	}

	function closeDeployConfig() {
		document.getElementById('deploy-config-overlay').style.display = 'none';
		document.getElementById('deploy-config-modal').style.display   = 'none';
		_deployRaiders = [];
	}

	function _applyDeployConfigUI() {
		document.querySelectorAll('.deploy-tier-btn').forEach(function(btn) {
			var axis = btn.dataset.axis, val = btn.dataset.value;
			btn.classList.toggle('active', _deployConfig[axis] === val);
		});
		_updateDeployPreview();
	}

	function setDeployTier(axis, val) {
		_deployConfig[axis] = val;
		document.querySelectorAll('.deploy-tier-btn[data-axis="' + axis + '"]').forEach(function(b) {
			b.classList.toggle('active', b.dataset.value === val);
		});
		_updateDeployPreview();
	}

	function _updateDeployPreview() {
		var selected = _autoSelectSoldiers(_deployRaiders, _deployConfig, _portalLevel);
		var withWeapon = selected.filter(function(id) {
			var s = _deployRaiders.find(function(r) { return r.soldier_id == id; });
			return s && s.weapon_id;
		}).length;
		var withArmor = selected.filter(function(id) {
			var s = _deployRaiders.find(function(r) { return r.soldier_id == id; });
			return s && s.armor_id;
		}).length;
		var total = _deployRaiders.length;
		var msg = total === 0
			? 'No trained soldiers available.'
			: 'Sending ' + selected.length + ' soldier' + (selected.length !== 1 ? 's' : '') +
			  ' &mdash; ' + withWeapon + ' armed, ' + withArmor + ' armored';
		document.getElementById('deploy-preview').innerHTML = msg;
	}

	function _autoSelectSoldiers(raiders, config, portalLevel) {
		if (!raiders || raiders.length === 0) return [];
		var count;
		if      (config.amount === 'blitz')    count = portalLevel;
		else if (config.amount === 'tactical') count = Math.ceil(portalLevel / 2);
		else                                   count = Math.ceil(portalLevel / 3);

		var wSum = 0, aSum = 0, wCount = 0, aCount = 0;
		raiders.forEach(function(s) {
			if (s.weapon_level) { wSum += parseFloat(s.weapon_level); wCount++; }
			if (s.armor_level)  { aSum += parseFloat(s.armor_level);  aCount++; }
		});
		var wMean = wCount > 0 ? wSum / wCount : 5;
		var aMean = aCount > 0 ? aSum / aCount : 5;

		function wScore(s) {
			var lv = s.weapon_level ? parseFloat(s.weapon_level) : null;
			if (config.weapon === 'aggressive') return lv !== null ? (10 - lv) : 999;
			if (config.weapon === 'balanced')   return lv !== null ? (Math.abs(lv - wMean) * 10 + (lv < wMean ? 0 : 1)) : 999;
			/* stealth */                        return lv !== null ? (lv - 1) : 999;
		}
		function aScore(s) {
			var lv = s.armor_level ? parseFloat(s.armor_level) : null;
			if (config.armor === 'heavy')  return lv !== null ? (10 - lv) : 999;
			if (config.armor === 'medium') return lv !== null ? (Math.abs(lv - aMean) * 10 + (lv < aMean ? 0 : 1)) : 999;
			/* light */                     return lv !== null ? (lv - 1) : 999;
		}

		var sorted = raiders.slice().sort(function(a, b) {
			var ws = wScore(a) - wScore(b);
			if (ws !== 0) return ws;
			var as_ = aScore(a) - aScore(b);
			if (as_ !== 0) return as_;
			return new Date(a.date_created) - new Date(b.date_created);
		});
		return sorted.slice(0, count).map(function(s) { return s.soldier_id; });
	}

	function confirmDeployConfig() {
		if (document.getElementById('deploy-save-config').checked) {
			$.post('ajax/save-raid-deploy-config.php', _deployConfig);
		}
		_raidSoldierSelectedIds = _autoSelectSoldiers(_deployRaiders, _deployConfig, _portalLevel);
		closeDeployConfig();
		_proceedAfterSoldierPick();
	}

	// Intercept direct startRaid (raid card with pre-set consumables)
	var _origStartRaid = typeof startRaid === 'function' ? startRaid : null;
	startRaid = function(raidButton, defenseID, duration) {
		var allEl = document.getElementById('raid-all-items-' + defenseID);
		var mode  = allEl ? (allEl.dataset.mode || 'default') : 'default';
		if (mode === 'saved') {
			// Both soldier and item configs are saved — skip modals, launch directly
			_raidSoldiersDefenseId   = defenseID;
			_raidSoldiersDuration    = duration;
			_raidSoldiersConsumables = 'direct';
			_raidSoldiersButton      = raidButton || null;
			$.getJSON('ajax/get-available-raiders.php', function(raiders) {
				_deployRaiders = raiders || [];
				if (_deployRaiders.length === 0) {
					openNotify('No trained soldiers available.<br>Enlist and train soldiers in your Barracks before raiding.');
					_deployRaiders = []; _raidSoldiersDefenseId = null;
					return;
				}
				_raidSoldierSelectedIds = _autoSelectSoldiers(_deployRaiders, _deployConfig, _portalLevel);
				_deployRaiders          = [];
				_proceedAfterSoldierPick();
			});
		} else {
			openDeployConfig(defenseID, duration, 'direct', raidButton);
		}
	};

	var _origOpenRaidConsumablesModal = typeof openRaidConsumablesModal === 'function' ? openRaidConsumablesModal : null;
	openRaidConsumablesModal = function(realmId, duration) {
		openDeployConfig(realmId, duration, 'modal', null);
	};

	function _renderRaidSoldierGrid(raiders) {
		var grid = document.getElementById('raid-soldiers-grid');
		if (!raiders || raiders.length === 0) {
			grid.innerHTML = '<p style="opacity:0.55;font-size:0.85rem;text-align:center;">No trained soldiers available. Enlist and train soldiers in Barracks first.</p>';
			return;
		}
		var html = '<div class="soldiers-grid">';
		raiders.forEach(function(s) {
			var weaponInfo = s.weapon_name ? ('Lv' + s.weapon_level + ' ' + s.weapon_name) : 'No Weapon';
			var armorInfo  = s.armor_name  ? ('Lv' + s.armor_level  + ' ' + s.armor_name)  : 'No Armor';
			html += '<div class="soldier-card raid-soldier-pick" data-soldier-id="' + s.soldier_id + '" onclick="toggleRaidSoldierSelect(this)">';
			html += '<img class="soldier-nft-img" src="' + (s.ipfs || 'icons/skull.png') + '" onerror="this.src=\'icons/skull.png\'" />';
			html += '<div class="soldier-name">' + s.nft_name + '</div>';
			html += '<div class="soldier-status" style="font-size:0.65rem;">' + weaponInfo + '</div>';
			html += '<div class="soldier-status" style="font-size:0.65rem;">' + armorInfo + '</div>';
			html += '</div>';
		});
		html += '</div>';
		grid.innerHTML = html;
		_updateRaidSoldierCount();
	}

	function toggleRaidSoldierSelect(el) {
		var sid = parseInt($(el).data('soldier-id'));
		var idx = _raidSoldierSelectedIds.indexOf(sid);
		if (idx >= 0) {
			_raidSoldierSelectedIds.splice(idx, 1);
			$(el).removeClass('selected');
		} else {
			if (_raidSoldierSelectedIds.length >= _portalLevel) {
				openNotify('Maximum ' + _portalLevel + ' soldiers per raid (Portal level ' + _portalLevel + ').');
				return;
			}
			_raidSoldierSelectedIds.push(sid);
			$(el).addClass('selected');
		}
		_updateRaidSoldierCount();
	}

	function _updateRaidSoldierCount() {
		document.getElementById('raid-soldiers-count').textContent = _raidSoldierSelectedIds.length + ' / ' + _portalLevel + ' selected';
	}

	function confirmRaidSoldierSelection() {
		document.getElementById('raid-soldiers-overlay').style.display = 'none';
		document.getElementById('raid-soldiers-modal').style.display   = 'none';
		_proceedAfterSoldierPick();
	}

	function skipRaidSoldierSelection() {
		_raidSoldierSelectedIds = [];
		document.getElementById('raid-soldiers-overlay').style.display = 'none';
		document.getElementById('raid-soldiers-modal').style.display   = 'none';
		_proceedAfterSoldierPick();
	}

	function closeRaidSoldierModal() {
		document.getElementById('raid-soldiers-overlay').style.display = 'none';
		document.getElementById('raid-soldiers-modal').style.display   = 'none';
		_raidSoldiersDefenseId  = null;
		_raidSoldiersDuration   = null;
		_raidSoldierSelectedIds = [];
		_raidSoldiersConsumables = null;
		_raidSoldiersButton     = null;
	}

	function _proceedAfterSoldierPick() {
		if (_raidSoldiersConsumables === 'direct') {
			// Direct startRaid path — build soldiers param and launch immediately
			var soldiersParam = '';
			_raidSoldierSelectedIds.forEach(function(sid) { soldiersParam += '&soldiers[]=' + sid; });
			var btn = _raidSoldiersButton;
			var defId = _raidSoldiersDefenseId;
			var dur   = _raidSoldiersDuration;
			var allEl = document.getElementById('raid-all-items-' + defId);
			var mode  = allEl ? (allEl.dataset.mode || 'default') : 'default';
			if (mode !== 'saved') {
				// No saved config — force consumables modal
				_raidSoldiersConsumables = 'modal';
				if (_origOpenRaidConsumablesModal) _origOpenRaidConsumablesModal(defId, dur);
				return;
			}
			var savedIds = allEl.dataset.savedIds ? allEl.dataset.savedIds.split(',').map(Number).filter(Boolean) : [];
			var consumablesParam = '';
			savedIds.forEach(function(id) { consumablesParam += '&consumables[]=' + id; });
			var capturedSoldierIds = _raidSoldierSelectedIds.slice();
			_raidSoldierSelectedIds = [];
			var xhttp = new XMLHttpRequest();
			xhttp.open('GET', 'ajax/start_raid.php?defense_id=' + defId + '&duration=' + dur + consumablesParam + soldiersParam, true);
			xhttp.send();
			showRaidAnimation(defId, capturedSoldierIds, function(data) {
				var conRow = document.getElementById('raid-con-row-' + defId);
				if (conRow) conRow.style.display = 'none';
				if (data != '' && btn) btn.outerHTML = data;
			});
			xhttp.onreadystatechange = function() {
				if (xhttp.readyState == XMLHttpRequest.DONE && xhttp.status == 200) {
					_raidAnimGotResponse(xhttp.responseText);
				}
			};
		} else {
			// Consumables modal path
			if (_origOpenRaidConsumablesModal && _raidSoldiersDefenseId) {
				_origOpenRaidConsumablesModal(_raidSoldiersDefenseId, _raidSoldiersDuration);
			}
		}
	}

	// Override startRaidFromModal to include soldiers param
	startRaidFromModal = function() {
		var defenseID = _raidModalDefenseId;
		var duration  = _raidModalDuration;
		if (!defenseID) return;
		var checks = document.querySelectorAll('#raid-con-modal-items .raid-con-check:checked');
		var consumablesParam = '';
		var savedCids = [];
		checks.forEach(function(ch) {
			consumablesParam += '&consumables[]=' + ch.getAttribute('data-id');
			savedCids.push(parseInt(ch.getAttribute('data-id')));
		});
		var saveEl  = document.getElementById('raid-con-save-config');
		var saveParam = (!saveEl || saveEl.checked) ? '&save_config=1' : '';
		if (saveParam) _updateAllRaidConfigCheckboxes(savedCids);
		var soldiersParam = '';
		_raidSoldierSelectedIds.forEach(function(sid) { soldiersParam += '&soldiers[]=' + sid; });
		var capturedSoldierIds = _raidSoldierSelectedIds.slice();
		closeRaidConsumablesModal();
		var raidButton = document.getElementById('raid-btn-' + defenseID);
		var xhttp = new XMLHttpRequest();
		xhttp.open('GET', 'ajax/start_raid.php?defense_id=' + defenseID + '&duration=' + duration + consumablesParam + saveParam + soldiersParam, true);
		xhttp.send();
		showRaidAnimation(defenseID, capturedSoldierIds, function(data) {
			var conRow = document.getElementById('raid-con-row-' + defenseID);
			if (conRow) conRow.style.display = 'none';
			if (data != '' && raidButton) raidButton.outerHTML = data;
		});
		xhttp.onreadystatechange = function() {
			if (xhttp.readyState == XMLHttpRequest.DONE && xhttp.status == 200) {
				_raidAnimGotResponse(xhttp.responseText);
			}
		};
		_raidSoldierSelectedIds = [];
	};

	/* ── LOCATION MODALS ─────────────────────────────────── */
	var _locModalTitles    = {1:'Portal',2:'Armory',3:'Tower',4:'Barracks',5:'Factory',6:'Crypt',7:'Mine'};
	var _locModalEndpoints = {1:'get-portal-report',2:'get-armory',3:'get-tower',4:'get-barracks',5:'get-factory',6:'get-crypt',7:'get-mine'};
	<?php /* Built at the top of the page, NOT here: $conn->close() runs
	         hundreds of lines above this point, and a query against a closed
	         connection prints a PHP error straight into the middle of this
	         script. That is a JS syntax error, and a syntax error anywhere in
	         a <script> stops the WHOLE block -- this one runs from line ~1078
	         to ~2618, so it took the quick menu, the panel switcher and every
	         function defined below it down with it. */ ?>
	var _locModalIcons     = <?php echo json_encode($loc_icon_map); ?>;
	var _barracksPage = 1;
	var _armoryPage   = 1;
	var _portalPage   = 1;

	function openLocationModal(loc_id) {
		var title    = _locModalTitles[loc_id]    || 'Location';
		var endpoint = _locModalEndpoints[loc_id] || null;
		if (!endpoint) return;
		var iconSrc  = _locModalIcons[loc_id];
		var iconHtml = iconSrc ? '<img src="' + iconSrc + '" style="width:22px;height:22px;object-fit:contain;vertical-align:middle;margin-right:8px;opacity:0.9;" onerror="this.style.display=\'none\'">' : '';
		document.getElementById('location-modal-title').innerHTML = iconHtml + title;
		var _soldierModals = [1, 2, 3, 4, 6];
		document.getElementById('location-modal-body').innerHTML = _soldierModals.indexOf(loc_id) !== -1 ? _skullLoaderHTML : '<div style="text-align:center;padding:20px;opacity:0.5;">Loading...</div>';
		document.getElementById('location-modal-footer').style.display = 'flex';
		document.getElementById('location-modal-overlay').style.display = 'block';
		document.getElementById('location-modal').style.display          = 'flex';
		var params = '';
		if (loc_id === 1) params = '?page=' + _portalPage;
		if (loc_id === 4) params = '?page=' + _barracksPage;
		if (loc_id === 2) params = '?page=' + _armoryPage;
		if (loc_id === 3) { if (window._currentLocModal !== 3) { _towerPage = 1; _towerSelectedIds = []; } params = '?page=' + _towerPage; }
		$.ajax({
			url: 'ajax/' + endpoint + '.php' + params,
			cache: false,
			success: function(html) {
				document.getElementById('location-modal-body').innerHTML = html;
				rlHealArt(document.getElementById('location-modal-body'));
				if (loc_id === 3) {
					$('#tower-available-grid .tower-pick').each(function() {
						if (_towerSelectedIds.indexOf(parseInt($(this).data('soldier-id'))) !== -1)
							$(this).addClass('selected');
					});
					_updateTowerSelectCount();
				}
			},
			error: function() {
				document.getElementById('location-modal-body').innerHTML = '<p style="opacity:0.5;text-align:center;">Failed to load.</p>';
			}
		});
		window._currentLocModal = loc_id;
	}

	/*
	 * ART WE DO NOT HOLD YET, FETCHED AFTER THE DIALOG IS OPEN.
	 *
	 * A soldier whose picture has never been through the image cache used
	 * to be drawn straight from an IPFS gateway -- full-size art in a 64px
	 * box, 3.8MB of decoded bitmap each, and ten of them is what was
	 * taking iPhones off this screen entirely. The card shows the
	 * placeholder instead now and carries data-heal, so the dialog OPENS
	 * whatever state the cache is in, which is the whole point: art is not
	 * a thing a screen should fail to open over.
	 *
	 * Then this asks the server to cache them, ONE AT A TIME. The endpoint
	 * races IPFS gateways and is rate-limited and busy-guarded on its own
	 * side; firing ten at once would be told no nine times. Each one that
	 * lands swaps its own picture in, and anything that does not simply
	 * stays a placeholder until the nightly pass gets it.
	 */
	function rlHealArt(root) {
		var pending = [].slice.call((root || document).querySelectorAll('img[data-heal="1"]'));
		if (!pending.length) return;
		var at = 0;
		(function next() {
			if (at >= pending.length) return;
			var img = pending[at++];
			img.removeAttribute('data-heal');
			var id = parseInt(img.getAttribute('data-nft-id'), 10) || 0;
			if (!id) { next(); return; }
			$.getJSON('ajax/cache-nft-image.php', {nft_id: id})
			 .done(function (r) {
				/* r.card, not r.url: the file it just wrote is full-size
				   art and this slot is 64px. The server decides which one
				   exists -- the first version rewrote the filename here,
				   which is a 404 every time the thumb could not be made. */
				if (r && r.success && (r.card || r.url)) img.src = r.card || r.url;
			 })
			 .always(function () { setTimeout(next, 250); });
		})();
	}

	function closeLocationModal() {
		document.getElementById('location-modal-overlay').style.display = 'none';
		document.getElementById('location-modal').style.display          = 'none';
		window._currentLocModal = null;
	}

	function refreshLocationModal() {
		if (window._currentLocModal) openLocationModal(window._currentLocModal);
	}

	var _skullLoaderHTML = '<div class="modal-skull-loader"><div class="lsk"><img src="/staking/pwa/skulliance-logo-icon.png" alt="" width="23" height="32"></div><div class="lbar-wrap"><div class="lbar"></div></div></div>';

	// gridSelector: optional CSS selector for just the soldiers grid — shows loader there only.
	// Omit for a full-body loader (used on initial modal open).
	function _reloadModalBody(endpoint, params, callback, gridSelector) {
		var body = document.getElementById('location-modal-body');
		if (gridSelector) {
			var grid = body.querySelector(gridSelector);
			if (grid) {
				grid.style.display         = 'flex';
				grid.style.alignItems      = 'center';
				grid.style.justifyContent  = 'center';
				grid.style.minHeight       = '160px';
				grid.innerHTML = _skullLoaderHTML;
			}
		} else {
			body.innerHTML = _skullLoaderHTML;
		}
		$.get('ajax/' + endpoint + '.php' + (params || ''), function(html) {
			body.innerHTML = html;
			rlHealArt(body);
			if (callback) callback();
		}).fail(function() {
			body.innerHTML = '<p style="opacity:0.5;text-align:center;">Failed to load.</p>';
		});
	}

	function goBarracksPage(page) {
		_barracksPage = page;
		_reloadModalBody(_locModalEndpoints[4], '?page=' + page, null, '#barracks-soldiers-grid');
	}

	function goPortalPage(page) {
		_portalPage = page;
		_reloadModalBody(_locModalEndpoints[1], '?page=' + page, null, '#portal-soldiers-grid');
	}

	function goArmoryPage(page) {
		_armoryPage = page;
		_reloadModalBody(_locModalEndpoints[2], '?page=' + page, null, '#armory-soldiers-grid');
	}

	/* ── BARRACKS ─────────────────────────────────────────── */
	function removeSoldier(soldier_id) {
		openConfirm('Remove this soldier from the Barracks?', function() {
			$.post('ajax/remove-soldier.php', {soldier_id: soldier_id}, function(resp) {
				try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
				if (r.success) { refreshLocationModal(); }
				else { openNotify('Could not remove soldier. They may be deployed.'); }
			});
		});
	}

	var _dischargeMessages = {
		barracks: 'PERMANENTLY discharge this soldier from your army? Their gear will be returned to inventory and they will be removed from your forces entirely. This cannot be undone unless you re-enlist them.',
		tower:    'PERMANENTLY discharge this soldier from your army — not just the garrison. If you only want to move them back to reserve, use the Remove button instead. Their gear will be returned to inventory. This cannot be undone unless you re-enlist them.',
		portal:   'PERMANENTLY discharge this soldier mid-raid? They will be immediately pulled from the active raid and removed from your army entirely. Their gear will be returned to inventory. This cannot be undone unless you re-enlist them.'
	};
	var _dischargeAllMessages = {
		1: 'PERMANENTLY discharge ALL soldiers currently in reserve? This will not affect soldiers in the Tower or on active Raids. All gear will be returned to inventory. This cannot be undone.',
		2: 'PERMANENTLY discharge ALL garrison soldiers from your army — not just remove them from the Tower. To move them back to reserve instead, use Remove All. All gear will be returned to inventory. This cannot be undone.',
		3: 'PERMANENTLY discharge ALL soldiers currently on raids? They will be immediately pulled from active raids and removed from your army entirely. All gear will be returned to inventory. This cannot be undone.'
	};

	function dischargeSoldier(soldier_id, context) {
		var msg = _dischargeMessages[context] || _dischargeMessages['barracks'];
		openConfirm(msg, function() {
			$.post('ajax/discharge-soldier.php', {soldier_id: soldier_id}, function(resp) {
				try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
				if (r.success) { refreshLocationModal(); }
				else { openNotify('Could not discharge soldier.'); }
			});
		});
	}

	function dischargeAllSoldiers(location) {
		var msg = _dischargeAllMessages[location] || 'PERMANENTLY discharge ALL soldiers? All gear will be returned to inventory. This cannot be undone.';
		openConfirm(msg, function() {
			$.post('ajax/discharge-all-soldiers.php', {location: location}, function(resp) {
				try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
				if (r.success) {
					openNotify(r.discharged + ' soldier' + (r.discharged != 1 ? 's' : '') + ' discharged.');
					refreshLocationModal();
				} else { openNotify('Could not discharge soldiers.'); }
			});
		});
	}

	function autoFillBarracks() {
		$.getJSON('ajax/get-barracks-slots.php', function(s) {
			if (typeof s.open !== 'undefined') _barracksOpenSlots = s.open;
		}).always(function() {
		/*
		 * IDS, NOT MARKUP. This used to fetch the picker's HTML and read
		 * the slot costs out of it with $('<div>').html(html) -- which
		 * builds every <img> tag and starts every download, detached or
		 * not. So Auto Fill pulled the full-size art for every eligible
		 * NFT a player owns in order to read two numbers off it, and at
		 * 570KB and 3.8MB of decoded bitmap each that is what took an
		 * iPhone off the page. ?ids=1 answers with JSON and no pictures.
		 */
		$.getJSON('ajax/get-eligible-nfts.php', {ids: 1}, function(list) {
			var ids = [];
			var remaining = _barracksOpenSlots;
			if (remaining <= 0) { openNotify('No open slots available.'); return; }
			$.each(list || [], function(_, n) {
				var cost = parseInt(n.slots) || 1;
				if (remaining >= cost) {
					ids.push(n.nft_id);
					remaining -= cost;
				}
			});
			if (ids.length === 0) { openNotify('No eligible NFTs available to enlist.'); return; }
			$.post('ajax/enlist-soldier.php', {nft_ids: ids}, function(resp) {
				try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
				if (r.success) {
					openNotify(r.enlisted + ' soldier' + (r.enlisted != 1 ? 's' : '') + ' enlisted.');
					refreshLocationModal();
				}
			});
		});
		}); // always
	}

	var _enlistSelectedIds = [];
	var _enlistSlotMap     = {}; // nft_id -> slot cost (1 or 2)

	function _enlistUsedSlots() {
		return _enlistSelectedIds.reduce(function(sum, id) { return sum + (_enlistSlotMap[id] || 1); }, 0);
	}

	function openEnlistPicker() {
		_enlistSelectedIds = [];
		_enlistSlotMap     = {};
		document.getElementById('enlist-picker-body').innerHTML = '<p style="text-align:center;padding:20px;opacity:0.5;">Select a project above to view eligible NFTs.</p>';
		document.getElementById('enlist-project-filter').value  = '';
		document.getElementById('enlist-collection-filter').style.display = 'none';
		document.getElementById('enlist-collection-filter').value = '';
		document.getElementById('enlist-modal-overlay').style.display = 'block';
		document.getElementById('enlist-modal').style.display          = 'flex';
		_buildEnlistProjectFilter();
		$.getJSON('ajax/get-barracks-slots.php', function(r) {
			if (typeof r.open !== 'undefined') _barracksOpenSlots = r.open;
			_updateEnlistCount();
		}).fail(function() { _updateEnlistCount(); });
	}

	function closeEnlistPicker() {
		document.getElementById('enlist-modal-overlay').style.display = 'none';
		document.getElementById('enlist-modal').style.display          = 'none';
	}

	function _buildEnlistProjectFilter() {
		var sel = document.getElementById('enlist-project-filter');
		var coreHtml = '', partners = [];
		for (var pid in _nftProjectTree) {
			var opt = '<option value="' + pid + '">' + _nftProjectTree[pid].name + '</option>';
			if (_nftProjectTree[pid].group === 'core') coreHtml += opt;
			else partners.push({name: _nftProjectTree[pid].name || '', html: opt});
		}
		/*
		 * PARTNERS ALPHABETICALLY, core left alone. Core is six projects
		 * in an order people already know; partners are a list that grows
		 * every time one signs, and in id order that means newest last
		 * and no way to find a name you are looking for. localeCompare
		 * with sensitivity:'base' so case and accents do not make two
		 * groups out of one alphabet.
		 */
		partners.sort(function (a, b) {
			return a.name.localeCompare(b.name, undefined, {sensitivity: 'base'});
		});
		var partnerHtml = partners.map(function (p) { return p.html; }).join('');
		sel.innerHTML = '<option value="">All Projects</option>';
		if (coreHtml)    sel.innerHTML += '<optgroup label="Core Projects">'    + coreHtml    + '</optgroup>';
		if (partnerHtml) sel.innerHTML += '<optgroup label="Partner Projects">' + partnerHtml + '</optgroup>';
		sel.style.display = Object.keys(_nftProjectTree).length > 0 ? 'block' : 'none';
	}

	function filterEnlistByProject(pid) {
		var colSel = document.getElementById('enlist-collection-filter');
		colSel.innerHTML = '<option value="">All Collections</option>';
		colSel.value = '';
		if (pid && _nftProjectTree[pid]) {
			var cols = _nftProjectTree[pid].collections;
			cols.forEach(function(c) {
				colSel.innerHTML += '<option value="' + c.id + '">' + c.name + '</option>';
			});
			colSel.style.display = cols.length > 1 ? 'block' : 'none';
		} else {
			colSel.style.display = 'none';
		}
		_loadEligibleNFTs(pid, '');
	}

	function filterEnlistByCollection(cid) {
		var pid = document.getElementById('enlist-project-filter').value;
		_loadEligibleNFTs(pid, cid);
	}

	/* Where the picker is, so the pager can ask for the next one without
	   the project and collection filters having to be re-read. */
	var _enlistPage = 1, _enlistPid = '', _enlistCid = '';
	function goEnlistPage(n) { _loadEligibleNFTs(_enlistPid, _enlistCid, n); }

	function _loadEligibleNFTs(pid, cid, page) {
		if (!pid) {
			document.getElementById('enlist-picker-body').innerHTML = '<p style="text-align:center;padding:20px;opacity:0.5;">Select a project above to view eligible NFTs.</p>';
			_updateEnlistCount();
			return;
		}
		_enlistPid = pid; _enlistCid = cid;
		_enlistPage = parseInt(page || 1) || 1;
		document.getElementById('enlist-picker-body').innerHTML = _skullLoaderHTML;
		$.get('ajax/get-eligible-nfts.php', {project_id: pid, collection_id: cid, page: _enlistPage}, function(html) {
			document.getElementById('enlist-picker-body').innerHTML = html;
			rlHealArt(document.getElementById('enlist-picker-body'));
			// cache slot costs and re-apply existing selections
			$('#enlist-picker-body .enlist-candidate').each(function() {
				var id = parseInt($(this).data('nft-id'));
				_enlistSlotMap[id] = parseInt($(this).data('slots')) || 1;
				if (_enlistSelectedIds.indexOf(id) !== -1) $(this).addClass('selected');
			});
			_updateEnlistCount();
		});
	}

	function toggleEnlistSelect(el) {
		var id   = parseInt($(el).data('nft-id'));
		var cost = parseInt($(el).data('slots')) || 1;
		_enlistSlotMap[id] = cost;
		var idx  = _enlistSelectedIds.indexOf(id);
		if (idx === -1) {
			if (_enlistUsedSlots() + cost > _barracksOpenSlots) {
				openNotify('Not enough open slots. Deselect an NFT or reduce your selection.');
				return;
			}
			_enlistSelectedIds.push(id);
			$(el).addClass('selected');
		} else {
			_enlistSelectedIds.splice(idx, 1);
			$(el).removeClass('selected');
		}
		_updateEnlistCount();
	}

	function _updateEnlistCount() {
		document.getElementById('enlist-selected-count').textContent = _enlistUsedSlots() + ' of ' + _barracksOpenSlots + ' slots selected';
		// Select All / Deselect All scoped to current listing
		var visibleIds = [];
		$('#enlist-picker-body .enlist-candidate').each(function() { visibleIds.push(parseInt($(this).data('nft-id'))); });
		var anyVisibleSelected = visibleIds.some(function(id) { return _enlistSelectedIds.indexOf(id) !== -1; });
		var btn = document.getElementById('enlist-select-all-btn');
		if (btn) btn.value = anyVisibleSelected ? 'Deselect All' : 'Select All';
		// Clear All visible only when cross-collection selections exist
		var clearBtn = document.getElementById('enlist-clear-all-btn');
		if (clearBtn) clearBtn.style.display = _enlistSelectedIds.length > 0 ? 'inline-block' : 'none';
	}

	function selectAllEligible() {
		var candidates = $('#enlist-picker-body .enlist-candidate');
		var anySelected = candidates.filter('.selected').length > 0;
		if (anySelected) {
			// deselect only the current listing
			candidates.each(function() {
				var id  = parseInt($(this).data('nft-id'));
				var idx = _enlistSelectedIds.indexOf(id);
				if (idx !== -1) _enlistSelectedIds.splice(idx, 1);
				$(this).removeClass('selected');
			});
			_updateEnlistCount();
			return;
		}
		var remaining = _barracksOpenSlots - _enlistUsedSlots();
		if (remaining <= 0) return;
		candidates.each(function() {
			var id   = parseInt($(this).data('nft-id'));
			var cost = parseInt($(this).data('slots')) || 1;
			_enlistSlotMap[id] = cost;
			if (_enlistSelectedIds.indexOf(id) === -1 && remaining >= cost) {
				_enlistSelectedIds.push(id);
				$(this).addClass('selected');
				remaining -= cost;
			}
		});
		_updateEnlistCount();
	}

	function clearAllEnlist() {
		_enlistSelectedIds = [];
		$('#enlist-picker-body .enlist-candidate').removeClass('selected');
		_updateEnlistCount();
	}

	function confirmEnlist() {
		var ids = _enlistSelectedIds;
		if (ids.length === 0) { openNotify('Select at least one NFT to enlist.'); return; }
		$.post('ajax/enlist-soldier.php', {nft_ids: ids}, function(resp) {
			try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
			if (r.success) {
				closeEnlistPicker();
				openNotify(r.enlisted + ' soldier' + (r.enlisted != 1 ? 's' : '') + ' enlisted and now in training.');
				refreshLocationModal();
			}
		});
	}

	/* ── CRYPT ────────────────────────────────────────────── */
	function resurrectAllSoldiers() {
		var readyCards = document.querySelectorAll('#crypt-soldiers-grid .coffin-wrapper:has(.coffin-card.soldier-ready)');
		// Remove coffin background immediately then ascend
		readyCards.forEach(function(wrapper, i) {
			setTimeout(function() {
				wrapper.style.backgroundImage = 'none';
				wrapper.classList.add('ascending');
			}, i * 120);
		});
		var ascendEnd = readyCards.length > 0 ? (readyCards.length - 1) * 120 + 950 : 0;
		setTimeout(function() {
			$.post('ajax/resurrect-soldiers.php', {}, function(resp) {
				try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
				/* The Crypt tile carries the same badge as the claim
				   piles, and resurrecting is this location's claim. */
				if (r.success) { rlTodoClear(window._currentLocModal); openNotify('Soldiers have been resurrected and returned to Reserve.'); refreshLocationModal(); }
				else { openNotify('No soldiers ready for resurrection yet.'); }
			});
		}, ascendEnd);
	}

	/* ── TOWER ────────────────────────────────────────────── */
	var _towerSelectedIds = [];
	var _towerPage        = 1;

	function goTowerPage(page) {
		_towerPage = page;
		_reloadModalBody(_locModalEndpoints[3], '?page=' + page, function() {
			// re-apply cross-page selections to newly rendered cards
			$('#tower-available-grid .tower-pick').each(function() {
				if (_towerSelectedIds.indexOf(parseInt($(this).data('soldier-id'))) !== -1)
					$(this).addClass('selected');
			});
			_updateTowerSelectCount();
		}, '#tower-available-grid');
	}

	function toggleTowerSelect(el) {
		var sid  = parseInt($(el).data('soldier-id'));
		var grid = document.getElementById('tower-available-grid');
		var max  = grid ? parseInt(grid.dataset.max) : 10;
		var idx  = _towerSelectedIds.indexOf(sid);
		if (idx >= 0) {
			_towerSelectedIds.splice(idx, 1);
			$(el).removeClass('selected');
		} else {
			if (_towerSelectedIds.length >= max) {
				openNotify('Only ' + max + ' garrison slot' + (max !== 1 ? 's' : '') + ' remaining.');
				return;
			}
			_towerSelectedIds.push(sid);
			$(el).addClass('selected');
		}
		_updateTowerSelectCount();
	}

	function selectAllTower() {
		var grid = document.getElementById('tower-available-grid');
		if (!grid) return;
		var max       = parseInt(grid.dataset.max);
		var pagePicks = $(grid).find('.tower-pick');
		var anySelected = pagePicks.filter('.selected').length > 0;
		if (anySelected) {
			// deselect current page only
			pagePicks.each(function() {
				var sid = parseInt($(this).data('soldier-id'));
				var idx = _towerSelectedIds.indexOf(sid);
				if (idx !== -1) _towerSelectedIds.splice(idx, 1);
				$(this).removeClass('selected');
			});
		} else {
			pagePicks.each(function() {
				var sid = parseInt($(this).data('soldier-id'));
				if (_towerSelectedIds.indexOf(sid) === -1 && _towerSelectedIds.length < max) {
					_towerSelectedIds.push(sid);
					$(this).addClass('selected');
				}
			});
		}
		_updateTowerSelectCount();
	}

	function clearAllTower() {
		_towerSelectedIds = [];
		$('#tower-available-grid .tower-pick').removeClass('selected');
		_updateTowerSelectCount();
	}

	function _updateTowerSelectCount() {
		var grid = document.getElementById('tower-available-grid');
		var max  = grid ? parseInt(grid.dataset.max) : 10;
		var el   = document.getElementById('tower-select-count');
		if (el) el.textContent = _towerSelectedIds.length + ' of ' + max + ' slots selected';
		// Toggle Select All / Deselect All label
		var pagePicks = $('#tower-available-grid .tower-pick');
		var anyVisibleSelected = pagePicks.filter('.selected').length > 0;
		var btn = document.getElementById('tower-select-all-btn');
		if (btn) btn.textContent = anyVisibleSelected ? 'Deselect All' : 'Select All';
		// Show Clear All only when cross-page selections exist
		var clearBtn = document.getElementById('tower-clear-all-btn');
		if (clearBtn) clearBtn.style.display = _towerSelectedIds.length > 0 ? 'inline-block' : 'none';
	}

	function deployToTower() {
		if (_towerSelectedIds.length === 0) { openNotify('Select at least one soldier.'); return; }
		$.post('ajax/tower-action.php', {action:'assign_bulk', soldier_ids: _towerSelectedIds}, function(resp) {
			try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
			_towerSelectedIds = [];
			if (r.success) refreshLocationModal();
			else openNotify('Could not deploy soldiers. Tower may be full.');
		});
	}

	function removeFromTower(soldier_id) {
		$.post('ajax/tower-action.php', {action:'remove', soldier_id:soldier_id}, function() { refreshLocationModal(); });
	}

	function removeAllFromTower() {
		$.post('ajax/tower-action.php', {action:'remove_bulk'}, function() { refreshLocationModal(); });
	}

	/* ── GEAR EQUIP / UNEQUIP ─────────────────────────────── */
	function equipGearItem(type, item_id) {
		var sel = document.getElementById('equip-target-' + type + '-' + item_id);
		var soldier_id = sel ? sel.value : '';
		if (!soldier_id) { openNotify('Select a soldier first.'); return; }
		$.post('ajax/gear-action.php', {action:'equip', soldier_id:soldier_id, item_id:item_id, type:type}, function(resp) {
			try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
			if (r.success) { refreshLocationModal(); } else { openNotify('Could not equip gear.'); }
		});
	}

	function unequipGearItem(soldier_id, type) {
		$.post('ajax/gear-action.php', {action:'unequip', soldier_id:soldier_id, type:type}, function(resp) {
			try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
			if (r.success) { refreshLocationModal(); } else { openNotify('Could not unequip gear.'); }
		});
	}

	function autoEquipGear() {
		$.post('ajax/auto-equip.php', {}, function(resp) {
			try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
			if (r.success) {
				var msg = r.equipped + ' gear item' + (r.equipped != 1 ? 's' : '') + ' equipped!';
				if (r.stripped > 0) msg += '<br>' + r.stripped + ' gear item' + (r.stripped != 1 ? 's' : '') + ' returned to inventory!';
				openNotify(msg); refreshLocationModal();
			}
			else { openNotify('Nothing new to equip.'); }
		});
	}

	/* ── REALM LOG CLAIM ──────────────────────────────────── */
	/* ── PORTAL ANIMATION ENGINE ─────────────────────────────────────────────
	 * Shared between raid launch (direction='raid'), retreat (direction='retreat'),
	 * and completed-raid replay (direction='result').
	 * Public:   showRaidAnimation(), showRetreatAnimation(), showRaidResultAnimation(),
	 *           showRaidViewAnimation(), showAllRaidAnimations()
	 * Internal: _startPortalAnim, _renderPortalSides, _runPortalSequence,
	 *           _runResultSequence, _buildResultCardHtml
	 * ─────────────────────────────────────────────────────────────────────── */
	var _raidAnim = { done:false, html:null, applyFn:null, timers:[], direction:'raid' };
	var _raidAnimQueue = null; // { ids:[], isCompleted:bool } when a Play All sequence is active
	var _raidAnimGen   = 0;    // incremented on each new animation + on dismiss to cancel in-flight fetches

	function showRaidAnimation(defId, soldierIds, applyFn) {
		_startPortalAnim({ defId:defId, soldierIds:soldierIds, direction:'raid', applyFn:applyFn });
	}

	function showRetreatAnimation(raidId, applyFn, onReady) {
		_startPortalAnim({ raidId:raidId, direction:'retreat', applyFn:applyFn, onReady:onReady });
	}

	function showRaidResultAnimation(raidId, applyFn) {
		_startPortalAnim({ raidId:raidId, direction:'result', applyFn:applyFn || null });
	}

	function showRaidViewAnimation(raidId, applyFn) {
		_startPortalAnim({ raidId:raidId, direction:'raid', applyFn:applyFn || null });
	}

	function showAllRaidAnimations(btn) {
		var container = btn.closest('[id$="-raids-container"]');
		if (!container) return;
		var cards = container.querySelectorAll('[data-raid-id]');
		var ids = [];
		cards.forEach(function(c){ ids.push(parseInt(c.dataset.raidId, 10)); });
		var isCompleted = container.id.indexOf('-completed-') !== -1;
		_playRaidAnimQueue(ids, isCompleted);
	}

	function _playRaidAnimQueue(ids, isCompleted) {
		if (!ids.length) {
			_raidAnimQueue = null;
			_updateSkipAllBtn(false);
			return;
		}
		_raidAnimQueue = { ids: ids, isCompleted: isCompleted };
		_updateSkipAllBtn(true);
		var id = ids.shift();
		var next = function(){ setTimeout(function(){ _playRaidAnimQueue(ids, isCompleted); }, 50); };
		if (isCompleted) { showRaidResultAnimation(id, next); }
		else             { showRaidViewAnimation(id, next); }
	}

	function skipAllRaidAnimations() {
		if (_raidAnimQueue) { _raidAnimQueue.ids.length = 0; } // empty queue so next callback exits
		_updateSkipAllBtn(false);
		dismissRaidAnimation();
	}

	function _updateSkipAllBtn(show) {
		var btn = document.getElementById('rla-skip-all-btn');
		if (btn) btn.style.display = show ? 'inline-block' : 'none';
	}

	function _startPortalAnim(config) {
		var myGen = ++_raidAnimGen;
		_raidAnim = { done:false, html:null, applyFn:config.applyFn, timers:[], direction:config.direction };
		// Replay directions carry no XHR payload — mark html ready immediately so
		// skip can advance the queue without waiting for the fetch to resolve.
		if (config.direction === 'result' || (config.direction === 'raid' && config.raidId)) {
			_raidAnim.html = '';
		}

		var overlay    = document.getElementById('raid-anim-overlay');
		var loading    = document.getElementById('raid-anim-loading');
		var atk        = document.getElementById('rla-attacker');
		var def        = document.getElementById('rla-defender');
		var statusEl   = document.getElementById('raid-anim-status');
		var resultCard = document.getElementById('raid-anim-result');

		loading.textContent = config.direction === 'result'  ? 'Loading replay\u2026'
		                    : config.direction === 'retreat' ? 'Preparing retreat\u2026'
		                    : 'Preparing raid\u2026';
		loading.style.display = 'flex';
		atk.style.display = 'none'; def.style.display = 'none';
		atk.innerHTML = ''; def.innerHTML = '';
		statusEl.textContent = ''; statusEl.style.color = '';
		if (resultCard) { resultCard.innerHTML = ''; resultCard.classList.remove('visible'); }
		overlay.style.display = 'flex';
		if (!overlay.classList.contains('active')) {
			requestAnimationFrame(function(){ overlay.classList.add('active'); });
		}

		var url;
		if (config.direction === 'result') {
			url = 'ajax/get-raid-result.php?raid_id=' + config.raidId;
		} else {
			url = config.raidId
				? 'ajax/get-raid-preview.php?raid_id=' + config.raidId
				: 'ajax/get-raid-preview.php?defense_id=' + config.defId
					+ (config.soldierIds || []).map(function(id){ return '&soldiers[]=' + id; }).join('');
		}

		fetch(url)
			.then(function(r){ return r.json(); })
			.then(function(data){
				if (_raidAnimGen !== myGen) return; // skip was pressed — abort silently
				if (!data.success || !data.attacker || !data.defender) return;
				loading.style.display = 'none';
				var soldierCount    = (data.attacker.soldiers || []).length;
				var defSoldierCount = (data.defender.soldiers || []).length;

				var resultData = null;
				if (config.direction === 'result') {
					resultData = {
						outcome:          data.outcome,
						perspective:      data.perspective,
						loot:             data.loot,
						location_changes: data.location_changes || [],
						attackers:        data.attacker.soldiers || [],
						defenders:        data.defender.soldiers || [],
					};
					_raidAnim.html = ''; // no separate XHR needed — signal ready immediately
				} else if (config.direction === 'raid' && config.raidId) {
					_raidAnim.html = ''; // view-only replay — no start_raid XHR will fire
				}

				_renderPortalSides(data.attacker, data.defender, config.direction);
				_runPortalSequence(soldierCount, defSoldierCount, config.direction, resultData);
				if (config.onReady) config.onReady();

				var minTime;
				if (config.direction === 'result') {
					var deadCount   = resultData.attackers.filter(function(s){ return s.dead; }).length
					                + resultData.defenders.filter(function(s){ return s.dead; }).length;
					var afterDeaths = 1200 + deadCount * 700 + 300;
					var afterMarch  = afterDeaths + 1200 + soldierCount * 320 + 650;
					minTime = afterMarch + 3500;
				} else {
					minTime = 1200 + soldierCount * 320 + 650 + 1200;
				}
				var minTimer = setTimeout(function(){ _raidAnim.done = true; _tryApplyRaidResult(); }, minTime);
				_raidAnim.timers.push(minTimer);
			})
			.catch(function(){});
	}

	function _escHtml(s) {
		return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
	}

	function _renderPortalSides(attacker, defender, direction) {
		function locIconHtml(loc) {
			var sh  = loc.has_shield ? ' rla-shielded' : '';
			var src = (_locModalIcons && _locModalIcons[loc.location_id])
				? _locModalIcons[loc.location_id] : 'icons/skull.png';
			return '<div class="rla-loc-icon' + sh + '" data-loc-name="' + _escHtml(loc.name) + '" title="' + _escHtml(loc.name) + '">'
				+ '<img src="' + src + '" onerror="this.src=\'icons/skull.png\'">'
				+ '</div>';
		}
		function locColHtml(locs) {
			if (!locs || !locs.length) return '';
			return '<div class="rla-loc-col">' + locs.map(locIconHtml).join('') + '</div>';
		}
		function soldierColHtml(soldiers, id) {
			var html = '<div class="rla-soldiers-col"' + (id ? ' id="' + id + '"' : '') + '>';
			if (soldiers && soldiers.length) {
				soldiers.forEach(function(s){
					var sidAttr = s.id ? ' data-soldier-id="' + s.id + '"' : '';
					html += '<div class="rla-soldier"' + sidAttr + '>'
						+ '<img src="' + _escHtml(s.img_url) + '" onerror="this.src=\'icons/skull.png\'" title="' + _escHtml(s.name) + '">'
						+ '</div>';
				});
			}
			return html + '</div>';
		}
		function portalHtml(loc) {
			var sh   = (loc && loc.has_shield) ? ' rla-shielded' : '';
			var name = (loc && loc.name) ? loc.name : 'portal';
			var src  = (_locModalIcons && _locModalIcons[1]) ? _locModalIcons[1] : 'icons/skull.png';
			return '<div class="rla-portal-icon' + sh + '" data-loc-name="' + _escHtml(name) + '">'
				+ '<img src="' + src + '" onerror="this.src=\'icons/skull.png\'">'
				+ '<div class="rla-portal-label">Portal</div>'
				+ '</div>';
		}
		function realmWrapHtml(realm) {
			return '<div class="rla-realm-wrap">'
				/* THE THUMB FIRST, THE ORIGINAL SECOND, THE SKULL LAST.
				   This one builds its own URL from a theme id, so it cannot
				   ask the server which file exists -- a two-step fallback
				   gets the small copy when the cards have already made it
				   and the real picture when they have not, instead of
				   dropping straight to the placeholder. */
				+ '<img class="rla-realm-img" src="images/themes/thumbs/' + _escHtml(realm.theme_id) + '_180.jpg"'
				+ ' onerror="if(!this.dataset.full){this.dataset.full=1;this.src=\'images/themes/'
				+ _escHtml(realm.theme_id) + '.jpg\';}else{this.src=\'icons/skull.png\';}">'
				+ '<div class="rla-realm-name">' + _escHtml(realm.name) + '</div>'
				+ '</div>';
		}

		var atkDef    = attacker.locations.filter(function(l){ return l.location_type==='defense'; });
		var atkOff    = attacker.locations.filter(function(l){ return l.location_type==='offense' && l.location_id!=1; });
		var atkPortal = attacker.locations.find(function(l){ return l.location_id==1; });
		var defDef    = defender.locations.filter(function(l){ return l.location_type==='defense'; });
		var defOff    = defender.locations.filter(function(l){ return l.location_type==='offense' && l.location_id!=1; });
		var defPortal = defender.locations.find(function(l){ return l.location_id==1; });

		var atkEl = document.getElementById('rla-attacker');
		var defEl = document.getElementById('rla-defender');

		if (direction === 'raid') {
			// Soldiers march from attacker into atk portal; transit emerges at def portal
			atkEl.className = 'rla-side rla-atk';
			atkEl.innerHTML = locColHtml(atkDef)
				+ realmWrapHtml(attacker)
				+ locColHtml(atkOff)
				+ soldierColHtml(attacker.soldiers, 'rla-march-col')
				+ '<div class="rla-soldiers-col"></div>'
				+ portalHtml(atkPortal);

			defEl.className = 'rla-side rla-def';
			defEl.innerHTML = portalHtml(defPortal)
				+ '<div id="rla-transit-col" class="rla-soldiers-col"></div>'
				+ soldierColHtml(defender.soldiers)
				+ locColHtml(defDef)
				+ realmWrapHtml(defender)
				+ locColHtml(defOff);
		} else {
			// Retreat: soldiers march from defender into def portal; transit emerges at atk portal
			atkEl.className = 'rla-side rla-atk';
			atkEl.innerHTML = locColHtml(atkDef)
				+ realmWrapHtml(attacker)
				+ locColHtml(atkOff)
				+ '<div id="rla-transit-col" class="rla-soldiers-col"></div>'
				+ '<div class="rla-soldiers-col"></div>'
				+ portalHtml(atkPortal);

			defEl.className = 'rla-side rla-def';
			defEl.innerHTML = portalHtml(defPortal)
				+ soldierColHtml(attacker.soldiers, 'rla-march-col')
				+ soldierColHtml(defender.soldiers)
				+ locColHtml(defDef)
				+ realmWrapHtml(defender)
				+ locColHtml(defOff);
		}

		atkEl.style.display = 'flex'; defEl.style.display = 'flex';

		// Transit portal: where transit soldiers are pinned before emerging
		var transitPortalEl = direction === 'raid'
			? defEl.querySelector('.rla-portal-icon')
			: atkEl.querySelector('.rla-portal-icon');

		// Frame N: populate transit col and pin each soldier to transit portal
		requestAnimationFrame(function(){
			var transitCol = document.getElementById('rla-transit-col');
			if (transitPortalEl && transitCol && attacker.soldiers) {
				attacker.soldiers.forEach(function(s){
					var div = document.createElement('div');
					div.className = 'rla-soldier';
					if (s.id) div.dataset.soldierId = s.id;
					div.style.cssText = 'opacity:0; transition:none;';
					var img = document.createElement('img');
					img.src = s.img_url || 'icons/skull.png';
					img.onerror = function(){ this.src = 'icons/skull.png'; };
					div.appendChild(img);
					transitCol.appendChild(div);
				});
				requestAnimationFrame(function(){
					var pr = transitPortalEl.getBoundingClientRect();
					transitCol.querySelectorAll('.rla-soldier').forEach(function(el){
						var sr = el.getBoundingClientRect();
						var dx = Math.round((pr.left + pr.width  / 2) - (sr.left + sr.width  / 2));
						var dy = Math.round((pr.top  + pr.height / 2) - (sr.top  + sr.height / 2));
						el.style.transform = 'translate(' + dx + 'px,' + dy + 'px) scale(.15)';
					});
					setTimeout(function(){
						atkEl.classList.add('revealed');
						defEl.classList.add('revealed');
					}, 30);
				});
			} else {
				setTimeout(function(){
					atkEl.classList.add('revealed');
					defEl.classList.add('revealed');
				}, 30);
			}
		});
	}

	function _runPortalSequence(soldierCount, defSoldierCount, direction, resultData) {
		if (direction === 'result') { _runResultSequence(soldierCount, resultData); return; }
		var statusEl = document.getElementById('raid-anim-status');
		var isRaid   = direction === 'raid';

		// Phase 1: opening status
		var t1 = setTimeout(function(){
			statusEl.style.animation = 'none'; void statusEl.offsetWidth; statusEl.style.animation = '';
			statusEl.textContent = isRaid ? '\u2694\uFE0F Raid Launched!' : '\uD83C\uDFF3\uFE0F Retreating\u2026';
		}, 700);
		_raidAnim.timers.push(t1);

		// Phase 2: march + tandem emerge (500ms portal travel delay)
		var marchPortalSel = isRaid ? '#rla-attacker .rla-portal-icon' : '#rla-defender .rla-portal-icon';
		var marchers       = document.querySelectorAll('#rla-march-col .rla-soldier');
		var marchPortal    = document.querySelector(marchPortalSel);

		marchers.forEach(function(el, i){
			var t = setTimeout(function(){
				// Enter march portal
				var sr = el.getBoundingClientRect();
				var pr = marchPortal ? marchPortal.getBoundingClientRect() : null;
				if (pr) {
					var dx = Math.round((pr.left + pr.width  / 2) - (sr.left + sr.width  / 2));
					var dy = Math.round((pr.top  + pr.height / 2) - (sr.top  + sr.height / 2));
					el.style.transition = 'transform .6s ease-in, opacity .45s ease-in .18s';
					el.style.transform  = 'translate(' + dx + 'px,' + dy + 'px) scale(.15)';
					el.style.opacity    = '0';
				}
				// Exit transit portal after travel delay
				var rIdx = i;
				var tEmerge = setTimeout(function(){
					var transit = document.querySelectorAll('#rla-transit-col .rla-soldier')[rIdx];
					if (transit) {
						transit.style.opacity    = '1';
						transit.style.transition = 'transform .6s cubic-bezier(.18,.89,.32,1.1)';
						transit.style.transform  = 'translate(0,0) scale(1)';
					}
				}, 500);
				_raidAnim.timers.push(tEmerge);
			}, 1200 + i * 320);
			_raidAnim.timers.push(t);
		});

		// Phase 3: end sequence
		var afterMarch = 1200 + marchers.length * 320 + 650;
		var t2 = setTimeout(function(){
			statusEl.style.animation = 'none'; void statusEl.offsetWidth; statusEl.style.animation = '';

			if (isRaid) {
				var transitCol = document.getElementById('rla-transit-col');
				var defEl      = document.getElementById('rla-defender');
				var defSolCol  = document.querySelector('#rla-defender .rla-soldiers-col:not(#rla-transit-col):not(#rla-march-col)');
				// Attackers shake first
				if (transitCol) transitCol.classList.add('rla-crash');
				statusEl.textContent = defSoldierCount > 0 ? '\u2694\uFE0F Battle Begins!' : '\uD83D\uDC80 Realm Breached!';
				// Defenders react 180ms later
				var tReact = setTimeout(function(){
					if (defSolCol) defSolCol.classList.add('rla-crash');
					if (defEl) defEl.querySelectorAll('.rla-realm-wrap, .rla-loc-col').forEach(function(el){
						el.classList.add('rla-crash');
					});
				}, 180);
				_raidAnim.timers.push(tReact);
			} else {
				statusEl.textContent = '\u2705 Soldiers Returned!';
			}
		}, afterMarch);
		_raidAnim.timers.push(t2);
	}

	/* ── Completed-raid result sequence ─────────────────────────────────────
	 * Phases: open → deaths (shake+skull+glow) → soldiers return → dead disappear → card
	 * ──────────────────────────────────────────────────────────────────────── */
	function _runResultSequence(soldierCount, resultData) {
		var statusEl  = document.getElementById('raid-anim-status');
		var deadAtk   = (resultData.attackers || []).filter(function(s){ return s.dead; });
		var deadDef   = (resultData.defenders || []).filter(function(s){ return s.dead; });
		var allDeaths = deadAtk.concat(deadDef);
		var DEATH_MS  = 700;

		// Phase 1 — opening status
		var t1 = setTimeout(function(){
			statusEl.style.animation = 'none'; void statusEl.offsetWidth; statusEl.style.animation = '';
			statusEl.textContent = '\u2694\uFE0F Battle Complete';
			statusEl.style.color = '';
		}, 400);
		_raidAnim.timers.push(t1);

		// Phase 1.5a — attackers shake (final strike before deaths)
		var tAtk = setTimeout(function(){
			document.querySelectorAll('#rla-march-col .rla-soldier').forEach(function(el){
				el.classList.remove('rla-crash'); void el.offsetWidth; el.classList.add('rla-crash');
			});
		}, 600);
		_raidAnim.timers.push(tAtk);

		// Phase 1.5b — defenders + realm + locs react
		var tDef = setTimeout(function(){
			document.querySelectorAll('#rla-defender .rla-soldiers-col:not(#rla-march-col) .rla-soldier').forEach(function(el){
				el.classList.remove('rla-crash'); void el.offsetWidth; el.classList.add('rla-crash');
			});
			var defRealm = document.querySelector('#rla-defender .rla-realm-wrap');
			if (defRealm) { defRealm.classList.remove('rla-crash'); void defRealm.offsetWidth; defRealm.classList.add('rla-crash'); }
			document.querySelectorAll('#rla-defender .rla-loc-col').forEach(function(el){
				el.classList.remove('rla-crash'); void el.offsetWidth; el.classList.add('rla-crash');
			});
		}, 900);
		_raidAnim.timers.push(tDef);

		// Phase 2 — death sequence: each soldier shakes, image becomes skull, red glow persists
		allDeaths.forEach(function(soldier, i){
			var tDeath = setTimeout(function(){
				// Attackers are in march-col; defenders in their own col (not march-col)
				var el = document.querySelector(
					'#rla-march-col [data-soldier-id="' + soldier.id + '"],' +
					'#rla-defender .rla-soldiers-col:not(#rla-march-col) [data-soldier-id="' + soldier.id + '"]'
				);
				if (!el) return;
				el.classList.add('rla-dying');
				var tImg = setTimeout(function(){
					var img = el.querySelector('img');
					if (img) { img.src = 'icons/skull.png'; img.onerror = null; }
					el.classList.remove('rla-dying');
					el.classList.add('rla-dead');
					el.style.filter = 'drop-shadow(0 0 7px rgba(255,40,40,.98)) brightness(.62) grayscale(.25)';
				}, 420);
				_raidAnim.timers.push(tImg);
			}, 1200 + i * DEATH_MS);
			_raidAnim.timers.push(tDeath);
		});

		// Phase 3 — soldiers return status
		var afterDeaths = 1200 + allDeaths.length * DEATH_MS + 300;
		var t3 = setTimeout(function(){
			statusEl.style.animation = 'none'; void statusEl.offsetWidth; statusEl.style.animation = '';
			statusEl.textContent = '\uD83C\uDFF3\uFE0F Soldiers Returning\u2026';
			statusEl.style.color = '';
		}, afterDeaths);
		_raidAnim.timers.push(t3);

		// Phase 4 — march back through portals (same mechanics as retreat)
		var marchPortal = document.querySelector('#rla-defender .rla-portal-icon');
		var marchers    = document.querySelectorAll('#rla-march-col .rla-soldier');

		marchers.forEach(function(el, i){
			var sid    = el.dataset ? el.dataset.soldierId : null;
			var isDead = deadAtk.some(function(s){ return String(s.id) === String(sid); });

			var tMarch = setTimeout(function(){
				var sr = el.getBoundingClientRect();
				var pr = marchPortal ? marchPortal.getBoundingClientRect() : null;
				if (pr) {
					var dx = Math.round((pr.left + pr.width  / 2) - (sr.left + sr.width  / 2));
					var dy = Math.round((pr.top  + pr.height / 2) - (sr.top  + sr.height / 2));
					el.style.transition = 'transform .6s ease-in, opacity .45s ease-in .18s';
					el.style.transform  = 'translate(' + dx + 'px,' + dy + 'px) scale(.15)';
					el.style.opacity    = '0';
				}
				var rIdx = i;
				var tEmerge = setTimeout(function(){
					var transit = document.querySelectorAll('#rla-transit-col .rla-soldier')[rIdx];
					if (transit) {
						if (isDead) {
							// Dead soldiers arrive home already as skulls, still glowing
							var tImg = transit.querySelector('img');
							if (tImg) { tImg.src = 'icons/skull.png'; tImg.onerror = null; }
							transit.classList.add('rla-dead');
							transit.style.filter = 'drop-shadow(0 0 7px rgba(255,40,40,.98)) brightness(.62) grayscale(.25)';
						}
						transit.style.opacity    = '1';
						transit.style.transition = 'transform .6s cubic-bezier(.18,.89,.32,1.1)';
						transit.style.transform  = 'translate(0,0) scale(1)';
					}
				}, 500);
				_raidAnim.timers.push(tEmerge);
			}, afterDeaths + 1200 + i * 320);
			_raidAnim.timers.push(tMarch);
		});

		// Phase 5 — dead soldiers on both sides disappear (sent to crypt), show result card
		var afterMarch = afterDeaths + 1200 + soldierCount * 320 + 650;
		var t5 = setTimeout(function(){
			// Fade out dead attackers at their home realm (transit-col)
			marchers.forEach(function(marchEl, idx){
				var sid    = marchEl.dataset ? marchEl.dataset.soldierId : null;
				var isDead = deadAtk.some(function(s){ return String(s.id) === String(sid); });
				if (!isDead) return;
				var transit = document.querySelectorAll('#rla-transit-col .rla-soldier')[idx];
				if (transit) {
					transit.style.transition = 'opacity .7s ease, transform .7s ease';
					transit.style.opacity    = '0';
					transit.style.transform  = 'scale(.25) translateY(-10px)';
				}
			});

			// Fade out dead defenders at their realm — they go to the crypt too
			deadDef.forEach(function(s){
				var el = document.querySelector('#rla-defender .rla-soldiers-col:not(#rla-march-col) [data-soldier-id="' + s.id + '"]');
				if (el) {
					el.style.transition = 'opacity .7s ease, transform .7s ease';
					el.style.opacity    = '0';
					el.style.transform  = 'scale(.25) translateY(-10px)';
				}
			});

			// Outcome
			var won = (resultData.outcome == 1 && resultData.perspective === 'outgoing')
			       || (resultData.outcome == 2 && resultData.perspective === 'incoming');
			statusEl.style.animation = 'none'; void statusEl.offsetWidth; statusEl.style.animation = '';
			statusEl.textContent = won ? '\uD83C\uDFC6 Victory!' : '\uD83D\uDCA5 Defeated';
			statusEl.style.color  = won ? '#00c8a0' : '#ff5c5c';

			// Show result summary card just below the status text
			var resultCard = document.getElementById('raid-anim-result');
			if (resultCard) {
				var statusRect = statusEl.getBoundingClientRect();
				resultCard.style.top = (statusRect.bottom + 10) + 'px';
				resultCard.innerHTML = _buildResultCardHtml(resultData);
				void resultCard.offsetWidth; // force reflow so transition fires
				resultCard.classList.add('visible');
			}
		}, afterMarch);
		_raidAnim.timers.push(t5);

		// Phase 5.5 — realm image glows + location upgrade/downgrade glows
		var t55 = setTimeout(function(){
			// Winning realm glows green, losing realm glows red
			var atkWon = (resultData.outcome == 1);
			var atkWrap = document.querySelector('#rla-attacker .rla-realm-wrap');
			var defWrap = document.querySelector('#rla-defender .rla-realm-wrap');
			if (atkWrap) atkWrap.classList.add(atkWon ? 'rla-realm-win' : 'rla-realm-lose');
			if (defWrap) defWrap.classList.add(atkWon ? 'rla-realm-lose' : 'rla-realm-win');

			// Location upgrade (credit=green) / downgrade (debit=red)
			(resultData.location_changes || []).forEach(function(c){
				var side = c.faction === 'offense' ? '#rla-attacker' : '#rla-defender';
				var el   = document.querySelector(side + ' [data-loc-name="' + c.location_name + '"]');
				if (el) el.classList.add(c.type === 'credit' ? 'rla-glow-green' : 'rla-glow-red');
			});
		}, afterMarch + 600);
		_raidAnim.timers.push(t55);
	}

	function _buildResultCardHtml(resultData) {
		var won = (resultData.outcome == 1 && resultData.perspective === 'outgoing')
		       || (resultData.outcome == 2 && resultData.perspective === 'incoming');
		var html = '';

		// Loot (only exists when offense wins)
		if (resultData.loot && resultData.outcome == 1) {
			var sign     = resultData.perspective === 'outgoing' ? '+' : '\u2212';
			var amt      = Number(resultData.loot.amount).toLocaleString();
			var currency = (resultData.loot.currency || '').toUpperCase();
			html += '<div class="rla-result-row">'
			      + '<img class="rla-result-icon" src="icons/' + currency.toLowerCase() + '.png" onerror="this.src=\'icons/skull.png\'">'
			      + '<span>' + sign + amt + ' ' + _escHtml(currency) + '</span></div>';
		}

		// Location changes relevant to the current player's faction
		var myFaction = resultData.perspective === 'outgoing' ? 'offense' : 'defense';
		(resultData.location_changes || [])
			.filter(function(c){ return c.faction === myFaction; })
			.forEach(function(c){
				var sign = c.type === 'debit' ? '\u2212' : '+';
				var _locLabel = c.location_name.charAt(0).toUpperCase() + c.location_name.slice(1);
				html += '<div class="rla-result-row">'
				      + '<img class="rla-result-icon" src="icons/locations/' + _escHtml(c.location_name) + '.png" onerror="this.src=\'icons/skull.png\'">'
				      + '<span>' + sign + c.amount + ' ' + _escHtml(_locLabel) + ' Lv</span></div>';
			});

		// Soldier death counts summary
		var atkDeaths = (resultData.attackers || []).filter(function(s){ return s.dead; }).length;
		var defDeaths = (resultData.defenders || []).filter(function(s){ return s.dead; }).length;
		if (atkDeaths > 0 || defDeaths > 0) {
			html += '<div class="rla-result-divider"></div>';
			if (atkDeaths > 0)
				html += '<div class="rla-result-row rla-result-deaths">\u2620\uFE0F '
				      + atkDeaths + ' Attacker' + (atkDeaths > 1 ? 's' : '') + ' to Crypt</div>';
			if (defDeaths > 0)
				html += '<div class="rla-result-row rla-result-deaths">\u2620\uFE0F '
				      + defDeaths + ' Defender' + (defDeaths > 1 ? 's' : '') + ' to Crypt</div>';
		}

		return html;
	}

	function _portalAnimGotResponse(html) {
		_raidAnim.html = html;
		_tryApplyRaidResult();
	}
	// Alias so existing XHR callbacks in this file continue to work
	var _raidAnimGotResponse = _portalAnimGotResponse;

	function _tryApplyRaidResult() {
		if (_raidAnim.html !== null && _raidAnim.done) {
			var fn         = _raidAnim.applyFn;
			var html       = _raidAnim.html;
			var overlay    = document.getElementById('raid-anim-overlay');
			var resultCard = document.getElementById('raid-anim-result');
			var statusEl   = document.getElementById('raid-anim-status');
			var timers = _raidAnim.timers.slice();
			timers.forEach(clearTimeout);
			_raidAnim = { done:false, html:null, applyFn:null, timers:[], direction:'raid' };
			// Keep overlay visible when a Play All queue is active — avoids flash between animations
			if (!_raidAnimQueue) {
				if (overlay) { overlay.classList.remove('active'); setTimeout(function(){ overlay.style.display='none'; }, 350); }
			}
			if (resultCard) { resultCard.innerHTML = ''; resultCard.classList.remove('visible'); }
			if (statusEl)   { statusEl.style.color = ''; }
			overlay && overlay.querySelectorAll('.rla-realm-win,.rla-realm-lose,.rla-glow-green,.rla-glow-red').forEach(function(el){
				el.classList.remove('rla-realm-win','rla-realm-lose','rla-glow-green','rla-glow-red');
			});
			if (fn) fn(html);
			/*
			 * AND REPAINT THE LOCATIONS, because a resolved raid is the
			 * one thing that changes them without the player touching
			 * anything.
			 *
			 * Reported: you open Realms, the panel says your locations
			 * are fine, a raid resolves in front of you, and the damage
			 * only appears after a reload -- so the page shows a state
			 * that stopped being true while you were reading it.
			 *
			 * ajax/get-locations.php already existed for exactly this and
			 * nothing had ever called it. The server-side ordering was
			 * right (resolution runs before the panel renders on load),
			 * so the hole was only ever the raids that land AFTER the
			 * page is already up.
			 */
			refreshLocationsPanel();
		}
	}

	/*
	 * THE WHOLE PANEL, FROM THE ONE ENDPOINT THAT RENDERS IT.
	 *
	 * Not a patch of the levels: a raid can change location levels, the
	 * consumables stocked in them, whether anything is repairable and
	 * whether the Manage controls apply -- and realms-locations.php
	 * decides all of that together. Replacing the fragment keeps the page
	 * and its refresh incapable of disagreeing, which is the reason that
	 * partial was factored out in the first place.
	 *
	 * SILENT ON FAILURE. This fires after an animation the player is
	 * already watching; a stale panel is what they had before, and an
	 * error toast over a raid result would be worse than the staleness.
	 */
	function refreshLocationsPanel() {
		var host = document.getElementById('locations');
		if (!host) return;
		fetch('ajax/get-locations.php', {credentials: 'same-origin'})
			.then(function (r) { return r.ok ? r.text() : null; })
			.then(function (html) {
				if (html === null || html === '') return;
				host.innerHTML = html;
				/* The modal reads its contents from the panel it was opened
				   from, so if one is open it has just gone stale too. */
				if (window._currentLocModal && typeof refreshLocationModal === 'function') {
					refreshLocationModal();
				}
			})
			.catch(function () {});
	}

	function dismissRaidAnimation() {
		++_raidAnimGen; // cancel any in-flight fetch so it won't schedule new timers
		// Preserve applyFn/html so skip still processes the result when XHR responds
		var savedFn   = _raidAnim.applyFn;
		var savedHtml = _raidAnim.html;
		var overlay    = document.getElementById('raid-anim-overlay');
		var resultCard = document.getElementById('raid-anim-result');
		var statusEl   = document.getElementById('raid-anim-status');
		var timers = _raidAnim.timers.slice();
		timers.forEach(clearTimeout);
		_raidAnim = { done:true, html:savedHtml, applyFn:savedFn, timers:[], direction:'raid' };
		// If more animations are queued, keep the overlay open — the next animation
		// starts immediately and hiding+reopening just creates an unwanted flash.
		var moreQueued = _raidAnimQueue && _raidAnimQueue.ids.length > 0;
		if (!moreQueued) {
			if (overlay) { overlay.classList.remove('active'); setTimeout(function(){ overlay.style.display='none'; }, 350); }
		}
		if (resultCard) { resultCard.innerHTML = ''; resultCard.classList.remove('visible'); }
		if (statusEl)   { statusEl.style.color = ''; }
		/*
		 * THE TESTIMONIAL ASK GOES HERE AND NOWHERE ELSE.
		 *
		 * Somebody who has just watched themselves take a realm is in
		 * the one mood where "why do you keep playing" has an answer
		 * ready. On arrival it is an interruption; here it is a
		 * question at the end of a good thing.
		 *
		 * Only when the queue is empty, or it would land on top of the
		 * next animation. The server has already decided whether this
		 * player is asked at all -- the function does not exist on the
		 * page unless they are.
		 */
		if (!moreQueued && typeof window.skTestimonialOffer === 'function') {
			setTimeout(window.skTestimonialOffer, 600);
		}
		overlay && overlay.querySelectorAll('.rla-realm-win,.rla-realm-lose,.rla-glow-green,.rla-glow-red').forEach(function(el){
			el.classList.remove('rla-realm-win','rla-realm-lose','rla-glow-green','rla-glow-red');
		});
		_tryApplyRaidResult();
	}

	/*
	 * THE TILE UNDERNEATH THE MODAL.
	 *
	 * The outstanding-work badge is rendered server-side with the panel, so
	 * claiming a pile cleared the modal and left the badge sitting there
	 * until a reload. Reported as exactly that: "after claiming the
	 * indicators on locations don't go away without a refresh."
	 *
	 * REMOVED, NOT ZEROED. Every claim path on this page takes the whole
	 * pile for that location -- claimRealmLogs() claims every unclaimed row
	 * of the types it is given, and resurrectSoldiers() raises everybody
	 * whose wait is up -- so what is left is nothing, and nothing is what
	 * realm_todo() renders as no badge at all. A "0 to claim" badge would
	 * be the one thing the server never produces.
	 *
	 * Takes the location id because that is what the tile is keyed on and
	 * what _currentLocModal already holds.
	 */
	function rlTodoClear(loc_id) {
		if (!loc_id) return;
		var row = document.getElementById('loc-row-' + loc_id);
		var badge = row ? row.querySelector('.rl-loc-todo') : null;
		if (badge && badge.parentNode) badge.parentNode.removeChild(badge);
	}

	function claimRealmLogs(types) {
		$.ajax({
			url: 'ajax/claim-realm-logs.php',
			type: 'POST',
			data: {types: types},
			cache: false,
			success: function(resp) {
				try { var r = JSON.parse(resp); } catch(e) { var r = {success:false}; }
				if (r.success) {
					// No success modal: the location modal refresh below
					// already shows the claimed gear/items/CARBON, so an
					// extra OK-to-dismiss dialog was pure friction.
					var loc = window._currentLocModal;
					/* Before reopening, so the tile is right even if the
					   modal refresh fails. */
					rlTodoClear(loc);
					if (loc) openLocationModal(loc);
				} else {
					// Kept: nothing changes visually in this case, so
					// without feedback the button would feel dead.
					openNotify('Nothing to claim.');
				}
			}
		});
	}
</script>
<?php } ?>
</html>