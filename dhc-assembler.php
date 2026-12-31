<?php
/**
 * DHC ASSEMBLER -- the shared trait-layering engine.
 *
 * Included by BOTH dhcsandbox.php (public proof of concept, every trait
 * available, no session) and dhcfighters.php (the game, restricted to traits
 * the player actually owns). Extracted so the layering rules -- draw order,
 * the weapon partition, the arms exclusions, the couplings, the assembly
 * offsets -- exist once. Two copies would drift, and every one of those rules
 * was expensive to find.
 *
 * Set before including:
 *   $dhca_mode        'sandbox' (default) or 'fighters' -- what it can do
 *   $dhca_standalone  owns the page, or embedded in platform chrome
 *   $dhca_owned  null for everything, or category => slug => ['copies'=>n,'free'=>n]
 *                to restrict the picker to a player's holdings
 *
 * Emits its own <style>, markup and <script>. The CSS sits in the body for the
 * fighters page, where header.php has already closed <head> -- valid, and
 * cheaper than teaching the platform header about a second stylesheet.
 */
require_once __DIR__ . '/dhcfighters-config.php';   // the layering rules live here
require_once __DIR__ . '/dhc-type.php';             // one typeface for every DHC surface

if (!isset($dhca_mode))  $dhca_mode  = 'sandbox';
if (!isset($dhca_owned)) $dhca_owned = null;
/*
 * MODE IS WHAT IT DOES; STANDALONE IS WHERE IT LIVES. These were one flag, and
 * conflating them meant the sandbox's capabilities -- every trait unlocked,
 * layers draggable -- could only be had together with its own skin and its own
 * full-page layout. Putting the sandbox inside the platform needed exactly one
 * of those halves, so they are two:
 *
 *   $dhca_mode        'sandbox'  = every trait, layers reorderable
 *                     'fighters' = only what you own, fixed order
 *   $dhca_standalone  true  = owns the page: DHC ash-and-ochre, fills the
 *                             viewport, brings its own <body>
 *                     false = embedded in Skulliance chrome: navy palette,
 *                             sized by what is in it
 *
 * Defaults to the old coupling, so anything setting only $dhca_mode is
 * unchanged.
 */
if (!isset($dhca_standalone)) $dhca_standalone = ($dhca_mode === 'sandbox');

// Where the art landed -- dhcf_art_dir() in dhcfighters-config.php, so a host
// page that draws Fighters BEFORE including this file gets the same answer.
// dhcfighters.php does exactly that: its roster is buffered into $dhca_aside
// ahead of this include, and when the detection lived here those cards drew
// with an empty base and an "Undefined variable" warning in their alt text.
$dhc_base = dhcf_art_dir();

// slot key => [label, directory under <base>/<size>/, optional]
/*
 * THE LABELS COME FROM dhcf_slot_label(), not from here. A minted Fighter's
 * metadata files its traits under these same words, permanently, and while
 * they were written out in two places the two disagreed -- the mint said
 * "Effects" where this said "Effects 1", and "Weapon (Back)" where this said
 * "Weapon (behind)".
 */
$dhc_slots = array(
	'background' => array(dhcf_slot_label('background'), 'background', false),
	'weaponBack' => array(dhcf_slot_label('weaponBack'), 'weapon',     true),
	'torso'      => array(dhcf_slot_label('torso'), 'torso',      false),
	// WEAPON BEFORE ARMS. A weapon is gripped, so the hand and forearm belong in
	// front of it -- drawing arms first put the grip over the knuckles. Reported
	// from the sandbox; the guessed order in LAYER-MANIFEST.json had it backwards.
	'weapon'     => array(dhcf_slot_label('weapon'), 'weapon',     true),
	'arms'       => array(dhcf_slot_label('arms'), 'arms',       true),
	// EFFECTS SIT JUST UNDER THE HEAD. They were behind the whole character for a
	// while, which kept them off the face but also buried them behind the body.
	// Here they cross the Fighter and stop short of the face, which is what an
	// attack burst or a comic cover is supposed to do.
	//
	// Effects 2 draws over Effects 1 -- the pair is a bottom/top sandwich, not two
	// interchangeable slots, so which one a trait goes in decides what covers what.
	'effects1'   => array(dhcf_slot_label('effects1'), 'effects',    true),
	'effects2'   => array(dhcf_slot_label('effects2'), 'effects',    true),
	'head'       => array(dhcf_slot_label('head'), 'head',       false),
	'headgear'   => array(dhcf_slot_label('headgear'), 'headgear',   true),
	'companion'  => array(dhcf_slot_label('companion'), 'companion',  true),
);

/*
 * TAB ORDER IS NOT DRAW ORDER, and conflating the two is a trap worth naming.
 * $dhc_slots above is the Z-ORDER: background first because everything sits on
 * it, companion last because it sits over everything. layerOrder() in the JS
 * starts from exactly that sequence, so reordering it to suit the picker would
 * silently change how every Fighter composites.
 *
 * This is the order the CATEGORY TABS are offered in, which is a different
 * question: it follows how a Fighter actually gets built. You start with a body
 * -- torso, head -- pick the scene it stands in, then dress it. Background is
 * third rather than first because choosing a backdrop before there is anything
 * to stand on it tells you nothing.
 *
 * Every key in $dhc_slots must appear here exactly once; the JS falls back to
 * draw order for anything missing rather than dropping a tab.
 */
$dhc_tab_order = array('torso', 'head', 'background', 'effects1', 'effects2',
                       'arms', 'weapon', 'weaponBack', 'headgear', 'companion');

// WHICH WEAPONS BELONG IN WHICH SLOT.
//
// A PARTITION, not a preference: each weapon belongs to exactly one slot. The
// seven below are drawn in front of the body; every other weapon is drawn behind
// it. Neither list offers the other's art, so a weapon can only ever be placed
// where it actually works.
//
// It also resolves the three two-part weapons -- one half of each pair is in
// front, the other necessarily behind:
//
//   DH Spike Blaster 1  front   <->  DH Spike Blaster   back
//   Lil Fren            front   <->  Lil Fren 1         back
//   Mega Taser Cannon 1 front   <->  Mega Taser Cannon  back
//   Scythe Sash         front   <->  Scythe             back
//   Skull Krusher Sash  front   <->  Skull Krusher      back
//
// The two sashes were separated out of their weapons by hand: the scythe and
// the skull krusher are now the weapon alone, behind the body, with the sash
// that carried them a front piece in its own right. The axe lost its torso
// chains in the same pass -- another weapon already supplies those.
/*
 * 2026-10-30: 'electric-morning-star' LEFT THIS LIST and 'skull-and-chains'
 * took its place. The slug used to hold the chains art; the real Electric
 * Morning Star is the mace that hangs from them, and a mace is a back weapon.
 * The two straps join the two sashes as front halves.
 */
/* THE LIST MOVED TO dhcfighters-config.php. The trait-name audit needs the
   same answer -- which half of a pair is the strap -- and the slug does not
   carry it: two of the three pre-split Maxingo weapons put the '-1' on the
   front half and Lil Fren puts it on the back, so a rule reading the suffix
   gets that pair backwards. One list, read from both. */
$dhc_weapon_front = dhcf_weapon_front();

// THE COMIC COVERS ARE EFFECTS 2 ONLY.
//
// A cover is a full-frame treatment over the whole Fighter, so nothing else
// should ever be drawn on top of one -- and two covers at once is meaningless.
// Effects 2 is the upper of the two effects slots and holds exactly one trait,
// so confining the covers to it makes both guarantees structural: there is no
// slot left that could draw above a cover, and no way to select a second one.
//
// Enforced by leaving them out of the Effects 1 list entirely rather than by a
// rule in the renderer. A trait that is never offered cannot be combined wrongly.
//
// DHCF_COVER_EFFECTS, NOT A SECOND LIST. This was its own array of three, and
// it drifted: cover 4 shipped, dhc-layerorder-harness.php's disk check made
// sure the config constant grew to four, and this copy stayed at three -- so
// the fourth cover was offered in Effects 1 and could be drawn under a second
// effect, which is the one thing the rule exists to prevent. There is one
// list of what a cover is, and it is the one the draw order already reads.
$dhc_comic_covers = DHCF_COVER_EFFECTS;

// Display names come from trait-index.json when it is uploaded alongside the
// art; otherwise they are derived from the slug, so the page still reads well
// with nothing but the images present.
$dhc_index = array();
if ($dhc_base !== '' && is_file(__DIR__ . '/' . $dhc_base . '/trait-index.json')) {
	$dhc_index = json_decode(file_get_contents(__DIR__ . '/' . $dhc_base . '/trait-index.json'), true) ?: array();
}
function dhc_title($slug) {
	$s = str_replace('-', ' ', $slug);
	$s = preg_replace_callback('/\b([a-z])/', function ($m) { return strtoupper($m[1]); }, $s);
	return preg_replace('/\b(Dh|Xlon|Mk|Ue|Zx|Vr|Dhc)\b/', '\\1', $s);
}

// Rarity lives in the repo rather than in the art folder, so it is versioned
// with the code and needs no upload. Absent, the page simply shows no tiers.
$dhc_rarity = is_file(__DIR__ . '/dhcrarity.php') ? (require __DIR__ . '/dhcrarity.php') : array();

/*
 * $dhca_preload -- put a specific Fighter on the canvas instead of a random
 * one. Set by dhcfighters.php when editing an existing Fighter, where opening
 * on a random build would throw away the thing being edited.
 */
$dhca_preload = isset($dhca_preload) && is_array($dhca_preload) ? $dhca_preload : null;

/*
 * $dhca_can_download -- show the "Download 1000px PNG" button. Off unless the
 * caller says otherwise, because the sandbox offers every trait in the game
 * and dhc-download.php will only draw pieces the player actually owns: the
 * button would be there and refuse. dhcsandbox.php turns it on for USER 1
 * alone, who is exempt from that ownership check -- the reasoning is on the
 * flag there and on the ?build= branch of the endpoint.
 */
$dhca_can_download = !empty($dhca_can_download);

/*
 * $dhca_can_rank -- show the live "where this build would place" strip, and
 * $dhca_edit_id -- the Fighter being edited, so it can be left out of the
 * pool it is ranked against. Both set by the caller; the strip needs a signed
 * -in session because ajax/dhc-build-stats.php will not answer without one.
 */
$dhca_can_rank = !empty($dhca_can_rank);
$dhca_edit_id  = isset($dhca_edit_id) ? (int)$dhca_edit_id : 0;
/* dhcf_rank_axes() comes from dhcfighters-config.php, required above. */

$dhc_traits = array();
foreach ($dhc_slots as $key => $s) {
	$dir = $s[1];
	$out = array();
	if ($dhc_base !== '') {
		foreach ((array)glob(__DIR__ . '/' . $dhc_base . '/250/' . $dir . '/*.png') as $f) {
			$slug = basename($f, '.png');
			// Filtered at the source: each weapon appears in one slot only.
			if ($key === 'weapon'     && !in_array($slug, $dhc_weapon_front, true)) continue;
			if ($key === 'weaponBack' &&  in_array($slug, $dhc_weapon_front, true)) continue;
			// Covers are offered in the upper effects slot only, so nothing can
			// draw over one and a second cover cannot be selected at all.
			if ($key === 'effects1'   &&  in_array($slug, $dhc_comic_covers, true)) continue;
			/* NOT $name. This file is included at GLOBAL scope, so a bare $name
			   survives the include and header.php prints whatever is left in it
			   as the signed-in player's username -- which is exactly what a page
			   including the assembler BEFORE the header got: a trait called
			   "U. Vigilance Device #2" sitting where a name belongs. Any new
			   variable here is a global; keep them prefixed. */
			$dhc_trait_name = isset($dhc_index[$dir][$slug]['name'])
			                ? $dhc_index[$dir][$slug]['name'] : dhc_title($slug);
			// Rarity is keyed by art directory, so the two weapon slots and the two
			// effects slots share one table -- a trait's tier does not depend on
			// which slot it happens to be offered in.
			$r = isset($dhc_rarity[$dir][$slug]) ? $dhc_rarity[$dir][$slug] : null;
			$out[] = array(
				'slug' => $slug,
				'name' => $dhc_trait_name,
				'tier' => $r ? $r[0] : '',
				'worn' => $r ? $r[1] : 0,     // how many of the 226 fighters wore it
				'rate' => $r ? $r[2] : 0,
			);
		}
	}
	$dhc_traits[$key] = $out;
}
/*
 * ARMLESS TORSO VARIANTS, optional and per-torso.
 *
 * Every torso is drawn WITH arms, so an Augmented Arms trait overlays a limb that
 * is already there and the original shows around it. There is no way to separate
 * them automatically -- the arms are as thick as the body, so neither a lateral
 * mask nor a morphological opening isolates them, and the union of the arm traits
 * swallows 94% of the chest. It needs hand-editing against the layered source.
 *
 * So: if web/<size>/torso-noarms/<slug>.png exists, it is used INSTEAD of the
 * normal torso whenever an arms trait is selected. Checked per torso rather than
 * all-or-nothing, so the set can be filled in one at a time and each one starts
 * working the moment it lands. Nothing breaks while they are missing.
 */
/*
 * A MAP, NOT A LIST: torso slug => the slug whose plate it uses. Most map to
 * themselves; a torso in DHCF_ARMLESS_ALIAS borrows another's, and the JS
 * builds the filename from the value, so a list of "has a plate" would send it
 * after a file that does not exist.
 */
$dhc_noarms = array();
if ($dhc_base !== '') {
	$have = array();
	foreach ((array)glob(__DIR__ . '/' . $dhc_base . '/1000/torso-noarms/*.png') as $f) {
		$have[basename($f, '.png')] = true;
	}
	foreach (array_keys($have) as $slug) $dhc_noarms[$slug] = $slug;
	/* Only for a torso the sandbox actually offers, and only when the plate it
	   borrows is really on disk -- an alias pointing at missing art would make
	   the torso vanish rather than fall back to its own. */
	foreach (DHCF_ARMLESS_ALIAS as $torso => $plate) {
		if (isset($dhc_traits['torso'][$torso]) && isset($have[$plate])) {
			$dhc_noarms[$torso] = $plate;
		}
	}
}

$dhc_total = 0;
foreach (array('background','torso','arms','head','headgear','weapon','companion','effects1') as $k) {
	$dhc_total += count($dhc_traits[$k]);
}
/*
 * OWNERSHIP FILTER. In fighters mode the picker shows only what the player
 * holds, with the copies they have free. Done here rather than in JS so an
 * unowned trait is never sent to the browser at all -- the grid cannot offer
 * what it was never given.
 */
if ($dhca_owned !== null) {
	foreach ($dhc_traits as $slotKey => $list) {
		$dir  = $dhc_slots[$slotKey][1];
		$keep = array();
		foreach ($list as $t) {
			if (empty($dhca_owned[$dir][$t['slug']])) continue;
			$own = $dhca_owned[$dir][$t['slug']];
			$t['copies'] = (int)$own['copies'];
			$t['free']   = (int)$own['free'];
			$keep[] = $t;
		}
		$dhc_traits[$slotKey] = $keep;
	}
}
?>

<!--
  Typefaces travel with the assembler rather than with one page's head, so
  anything including it gets the faces its CSS asks for. Without these the
  Fighters page fell back to Impact for every heading, button and tab.
-->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<?php /* The font link moved to dhc-type.php: loading it here gave the real
         faces to the two pages that include this file and left the other
         seven DHC pages on the fallbacks, off an identical stack. */ ?>
<?php /* One typeface for every DHC surface -- see dhc-type.php. Emitted
         before this page's own rules so a page can still override. */
       dhc_type_styles(); ?>
<style>
<?php if ($dhca_standalone): ?>
/* THE SANDBOX KEEPS ITS OWN SKIN. It is a public, DHC-branded tool handed to
   an artist outside the platform, so it wears the collection's colours -- hot
   ash and ochre -- rather than Skulliance navy. */
:root{
  --ink:#100d0d; --panel:#191414; --panel2:#221b1b; --line:#312727;
  --bone:#ece7dc; --dim:#9b9086; --blood:#d0463a; --ochre:#e0a13c; --teal:#4fa39c;
}
<?php else: ?>
/* EMBEDDED: SKULLIANCE PALETTE, sampled from the platform's own stylesheet
   rather than approximated -- #07111d ground, #00c8a0 accent (its most-used
   colour by a distance), #7a9eb0 muted text. The brown-and-ochre set the
   sandbox uses reads as a foreign object bolted onto a navy interface.
   --ochre keeps its name because the assembler's CSS refers to it throughout;
   only the value changes, so there is one place to edit rather than fifty. */
:root{
  --ink:#07111d; --panel:#0a1929; --panel2:#0d1e2e; --line:#1b3346;
  --bone:#e8eaed; --dim:#7a9eb0; --blood:#00c8a0; --ochre:#00c8a0; --teal:#00a882;
}
<?php endif; ?>
*{box-sizing:border-box}
<?php if ($dhca_standalone): ?>
/* STANDALONE ONLY. The sandbox owns its whole page, so it takes the viewport
   and lays the shell out against it. Embedded in the platform these same rules
   force a viewport-tall block in the middle of a normal page -- which is where
   the dead gap on DHC Fighters came from. */
html,body{margin:0;height:100%}
body{
  background:var(--ink); color:var(--bone);
  font:14px/1.5 "JetBrains Mono",ui-monospace,Menlo,monospace;
  -webkit-font-smoothing:antialiased;
}
<?php else: ?>
/* EMBEDDED. Typography only -- no page-level background, height or margin, so
   the assembler sits in the host page's flow like any other block. */
.shell,.dhcf-wrap{color:var(--bone);
  font:14px/1.5 "JetBrains Mono",ui-monospace,Menlo,monospace;
  -webkit-font-smoothing:antialiased}
<?php endif; ?>
/* SCOPED. This was `h1,h2,h3,.btn,.tab` with no scope at all, so including
   the assembler restyled every heading on the host page -- and masked the
   fact that the Fighter panel had no font rule of its own, because the leak
   happened to cover it on this page and not on the Collection. Headings now
   come from dhc-type.php; what is left here is the two classes that are
   genuinely the assembler's. */
.shell .btn,.shell .tab,.dhcf-wrap .btn,.dhcf-wrap .tab{
  font-family:"Archivo Black",Impact,sans-serif;font-weight:400}
a{color:var(--ochre)}

.top{display:flex;align-items:baseline;gap:16px;flex-wrap:wrap;
  padding:14px 20px;border-bottom:1px solid var(--line);background:var(--panel)}
.top h1{font-size:17px;margin:0;letter-spacing:.02em}
.top .sub{font-size:11px;color:var(--dim)}
.top .spacer{flex:1}
.badge{font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--ink);
  background:var(--ochre);padding:3px 8px;border-radius:2px}

/* THE STAGE TAKES WHAT THE CANVAS NEEDS, THE PICKER TAKES THE REST.
   The canvas is width:min(66vh,100%), so on a wide screen it stops at 66vh and
   a 1fr stage left the surplus as dead margin either side of it while the
   picker stayed pinned at 380px. Sizing the stage track to the canvas instead
   hands that surplus to the picker, which spends it on more thumbnail columns.

   --stage is 66vh (the cap on .frame and .stack) plus .stage's 22px padding
   either side; change either and this follows. minmax(0,...) rather than a
   flat width so a tall narrow window can still shrink the stage below the
   canvas cap, and minmax(380px,1fr) keeps the picker usable when it does --
   that is the case this used to handle by never growing at all. */
/* --stage is declared on .dhcf-wrap as well as on .shell so a HOST PAGE can
   line its own columns up with the assembler's split. dhcfighters.php does:
   the panels below the shell used to divide 50/50 while the stage/picker
   seam above them sat at --stage, so two vertical lines ran down the page a
   couple of hundred pixels apart. Same value in both places, so .shell is
   unaffected whether it inherits one or declares its own (dhcsandbox.php has
   no .dhcf-wrap at all). */
.dhcf-wrap{--stage:calc(66vh + 44px)}
.shell{--stage:calc(66vh + 44px);
  display:grid;grid-template-columns:minmax(0,var(--stage)) minmax(380px,1fr);gap:0;<?php
  // Only the standalone page has a viewport to fill. Embedded, the shell is
  // sized by what is in it, and the picker scrolls inside its own column.
  echo $dhca_standalone ? 'height:calc(100% - 52px)' : 'height:auto;max-height:none'; ?>}
@media (max-width:900px){.shell{grid-template-columns:1fr;height:auto}}
<?php if (!$dhca_standalone): ?>
/* Embedded, THE STAGE SETS THE HEIGHT and the picker is taken out of row
   sizing altogether by being absolutely positioned.
 *
 * Every in-flow arrangement fails one way or the other: size the row to
 * content and 42 thumbnails stretch it to two and a half screens; give it a
 * fixed height and the canvas is trapped in a scroller. Out of flow, the
 * picker contributes nothing to the row, so the shell is exactly as tall as
 * the canvas plus its buttons and draw order -- nothing to scroll past, no
 * dead space -- and the picker fills that height with its grid scrolling
 * inside.
 */
.shell{border:1px solid var(--line);border-radius:3px;position:relative;align-items:stretch}
.stage{overflow:visible;min-height:0}
/* Out of flow, so the width has to be computed rather than inherited from the
   track. This is the second track's own sizing written out: the grid gives it
   the remainder above a 380px floor, and so does this. The plain 380px first
   is the fallback for anything without max(). */
.picker{position:absolute;top:0;right:0;bottom:0;
  width:380px;
  width:max(380px, 100% - var(--stage));
  display:flex;flex-direction:column;min-height:0}
.grid{flex:1;min-height:0;overflow:auto}
/* The host's aside takes at most half the column so the thumbnails it sits
   under keep a usable share, and scrolls inside itself rather than pushing
   the picker past the shell it is absolutely positioned inside.
 *
 * PINNED TO THE BOTTOM with margin-top:auto. .grid is flex:1 and so already
 * absorbs the slack today, which puts the aside at the foot of the column by
 * side effect -- but only for as long as that stays true. The aside holds the
 * same roster whatever tab is open, so its top edge must not move when you
 * click from a slot with 42 thumbnails to one with 6; stating it here means
 * the next change to .grid cannot start it bouncing. */
.picker > .dhcf-aside{flex:0 1 auto;max-height:50%;min-height:0;margin-top:auto;
  display:flex;flex-direction:column}
@media (max-width:900px){
  /*
   * ONE COLUMN, AND NOTHING SCROLLS INSIDE ANYTHING.
   *
   * The picker used to be capped at min(78vh,720px) with .grid scrolling
   * inside it. On a desktop that is right -- the picker is a column beside a
   * canvas and has a height to fill. Stacked on a phone it is just a short
   * window onto a long list: you scroll the page to the traits, then scroll a
   * second time INSIDE them, and the host's aside below was being clipped by
   * its own 50% cap on top of that, so Fighters past the second row could not
   * be reached at all. Two nested scrollers and hidden content, to save
   * length on the one device where length is free.
   *
   * So: no cap, no inner scroller, every trait and every Fighter laid out and
   * reachable with the page scroll alone. max-height:none has to be stated on
   * the aside HERE rather than in the host page -- this stylesheet is emitted
   * at the include point, which is after the host's own <style>, so an
   * equal-specificity override there loses the cascade. That is exactly how
   * the clipping survived a first attempt at fixing it.
   */
  .picker{position:static;width:auto;max-height:none}
  /* Stacked there is no column to pin to, so the bottom pin goes too. */
  .picker > .dhcf-aside{max-height:none;margin-top:0;overflow:visible}
  /* .grid is NOT unset here: the picker section further down redeclares it
     with its own overflow:auto, which would win. Its mobile rule lives
     immediately after that declaration instead. */
}
<?php endif; ?>

/* ---- stage ---- */
.stage{display:flex;flex-direction:column;align-items:center;justify-content:flex-start;
  padding:22px;gap:14px;min-width:0;overflow:auto}
.frame{position:relative;width:min(66vh,100%);aspect-ratio:1;background:var(--panel2);
  border:1px solid var(--line);box-shadow:0 18px 60px rgba(0,0,0,.55)}
.frame img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;
  image-rendering:auto;pointer-events:none}
.frame .empty{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;
  color:var(--dim);font-size:12px;text-align:center;padding:30px;line-height:1.7}
.bar{display:flex;gap:8px;flex-wrap:wrap;justify-content:center}
.btn{background:var(--panel2);color:var(--bone);border:1px solid var(--line);
  padding:9px 15px;font-size:12px;cursor:pointer;border-radius:2px;letter-spacing:.03em}
.btn:hover{border-color:var(--ochre);color:var(--ochre)}
.btn:focus-visible{outline:2px solid var(--ochre);outline-offset:2px}
.btn.primary{background:var(--blood);border-color:var(--blood);color:var(--ink)}
.btn.primary:hover{filter:brightness(1.12)}

/* ---- stack readout ---- */
/* WHERE THIS BUILD WOULD PLACE. Same width as the stack below it so the
   column reads as one panel, and four equal cells so the numbers line up and
   a rank that moves is visible as movement rather than as reflow. */
.ranks{width:min(66vh,100%);border:1px solid var(--line);background:var(--panel);
  display:grid;grid-template-columns:repeat(4,1fr)}
.ranks.off{display:none}
.ranks .rk{padding:8px 10px;border-right:1px solid var(--line);min-width:0}
.ranks .rk:last-child{border-right:0}
.ranks .rk b{display:block;font-size:16px;color:var(--bone);font-weight:400;
  font-variant-numeric:tabular-nums;line-height:1.15}
.ranks .rk i{display:block;font-style:normal;font-size:8.5px;letter-spacing:.12em;
  text-transform:uppercase;color:var(--dim);margin-top:2px;
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ranks .rk s{display:block;text-decoration:none;font-size:9.5px;color:var(--dim);
  opacity:.75;font-variant-numeric:tabular-nums}
/* Top three are worth noticing without reading the number.
   NAMESPACED: flexbox.css already owns a bare `.top`, and it is
   `display:flex; gap:16px; padding:14px 20px` -- a plain .top here laid the
   three lines of the cell out in a row, and only on the cells in the top
   three, which are the ones that matter most. Caught by previewing against
   the real stylesheet rather than a stand-in. */
.ranks .rk.rk-top b{color:var(--ochre)}
.ranks.busy{opacity:.55}
/* Phones: four across is 60px a cell, which truncates every label. */
@media (max-width:620px){ .ranks{grid-template-columns:repeat(2,1fr)}
  .ranks .rk:nth-child(2){border-right:0}
  .ranks .rk:nth-child(-n+2){border-bottom:1px solid var(--line)} }
.stack{width:min(66vh,100%);border:1px solid var(--line);background:var(--panel)}
.stack h3{margin:0;padding:9px 12px;font-size:10px;letter-spacing:.16em;text-transform:uppercase;
  color:var(--dim);border-bottom:1px solid var(--line)}
.stack ol{margin:0;padding:6px 0;list-style:none;font-size:11.5px}
.stack li{display:flex;gap:10px;padding:3px 12px;color:var(--dim)}
.stack li b{color:var(--bone);font-weight:400;min-width:112px}
.stack li.off{opacity:.34}
.stack li .n{color:var(--teal)}
.stack li[draggable]{cursor:grab;user-select:none}
.stack li[draggable]:hover{background:var(--panel2)}
.stack li.dragging{opacity:.4;cursor:grabbing}
.stack li.over{box-shadow:inset 0 2px 0 var(--ochre)}
.stack li .grip{color:var(--line);letter-spacing:-2px}
.stack li[draggable]:hover .grip{color:var(--ochre)}
/* visibility toggle: pushed to the right edge of its row */
.stack li{align-items:center}
.stack li span:nth-of-type(3){flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.stack li .eye{background:none;border:0;color:var(--line);font:inherit;font-size:12px;
  line-height:1;padding:2px 3px;cursor:pointer;border-radius:2px;flex:none}
.stack li .eye:hover{color:var(--ochre)}
.stack li .eye:focus-visible{outline:1px solid var(--ochre);outline-offset:1px}
/* Tier on the draw order, so what a Fighter is actually made of reads off the
   same list you arrange it in -- until now that meant clicking back through
   every category tab to check. Right-aligned against the eye so the column of
   dots scans vertically; the name keeps flex:1 and ellipsises into it.

   Hidden below 520px. The stack is width:min(66vh,100%), so on a phone it is
   the container's ~360px and the badge costs about 70px of that -- the names
   are what you are reading at a glance there, and they truncate first. */
.stack li .rar{display:flex;align-items:center;gap:4px;flex:none;font-style:normal;
  font-size:8.5px;line-height:1;letter-spacing:.04em;text-transform:uppercase;
  white-space:nowrap;color:var(--tier,var(--dim))}
.stack li .rar i{width:5px;height:5px;border-radius:50%;flex:none;
  background:var(--tier,var(--line))}
/* A hidden layer still has a trait in it, so it still has a tier -- muted and
   struck through with the rest of the row rather than lighting up a colour for
   something that is not being drawn. (An empty slot renders no badge at all.) */
.stack li.hid .rar{color:var(--dim);text-decoration:line-through}
@media (max-width:520px){.stack li .rar{display:none}}
.stack li .eye[aria-pressed="true"]{color:var(--blood)}
/* Hidden reads differently from empty: struck through, not just faded, so a
   hidden layer is never mistaken for a slot with nothing in it. */
.stack li.hid b,.stack li.hid span:nth-of-type(3){text-decoration:line-through;opacity:.5}
.stack h3{display:flex;justify-content:space-between;align-items:center;gap:10px}
.stack h3 button{background:none;border:1px solid var(--line);color:var(--dim);
  font:inherit;font-size:9px;letter-spacing:.1em;padding:3px 7px;cursor:pointer;border-radius:2px}
.stack h3 button:hover{border-color:var(--ochre);color:var(--ochre)}
.stack h3 .custom{color:var(--ochre)}

/* ---- picker ---- */
.picker{border-left:1px solid var(--line);background:var(--panel);display:flex;
  flex-direction:column;min-height:0}
@media (max-width:900px){.picker{border-left:0;border-top:1px solid var(--line)}}
.tabs{display:flex;flex-wrap:wrap;gap:1px;padding:10px;border-bottom:1px solid var(--line)}
.tab{background:var(--panel2);border:1px solid transparent;color:var(--dim);font-size:10.5px;
  padding:6px 9px;cursor:pointer;letter-spacing:.04em;border-radius:2px}
.tab:hover{color:var(--bone)}
/* Dark ink on the accent, not white. #00c8a0 is a light mint -- white on it
   is the worst contrast pairing in the interface, and the platform's own
   buttons already put dark text on this colour. The sandbox keeps white,
   where --blood is a deep red and white is correct. */
.tab[aria-selected="true"]{background:var(--blood);color:<?php echo $dhca_standalone ? '#fff' : 'var(--ink)'; ?>}
.tab .dot{color:var(--ochre)}
/* On the SELECTED tab the accent is the background, so an accent-coloured dot
   vanishes into it -- mint on mint in fighters mode. Inheriting the tab's own
   text colour keeps it visible in both skins: dark ink on the mint accent,
   white on the sandbox's red. */
.tab[aria-selected="true"] .dot{color:inherit;opacity:.75}
/* grid-auto-rows:max-content is load-bearing, not tidying. Without it the
   implicit rows were sized shorter than the cells' own content -- 61px against a
   112px thumbnail -- so the name underneath fell outside the cell and
   overflow:hidden clipped it away entirely. Every category had names; none of
   them were visible. */
.grid{flex:1;overflow:auto;padding:10px;display:grid;
  grid-template-columns:repeat(auto-fill,minmax(88px,1fr));gap:8px;
  align-content:start;grid-auto-rows:max-content}
<?php if (!$dhca_standalone): ?>
/* EVERY TRAIT LAID OUT ON A PHONE, no scroller inside the list. Stacked, the
   picker has no column height to fill, so flex:1 and overflow:auto only
   produce a short window onto a long list -- scroll the page to the traits,
   then scroll again inside them. On a desktop the same two declarations are
   correct and are left alone: the picker IS a column there, beside a canvas,
   with a height to fill.
 *
 * THIS HAS TO SIT AFTER THE DECLARATION ABOVE, not with the other mobile
 * rules higher up the file: that block comes first in source and this rule
 * re-sets overflow at the same specificity, so the earlier one lost and the
 * inner scroller survived. Measured, not assumed -- the computed overflow-y
 * at 400px was still "auto". */
@media (max-width:900px){
  .grid{flex:none;overflow:visible;max-height:none}
}
<?php endif; ?>
.cell{background:var(--panel2);border:1px solid var(--line);cursor:pointer;padding:0;
  display:flex;flex-direction:column;border-radius:2px;overflow:hidden}
.cell:hover{border-color:var(--ochre)}
.cell:focus-visible{outline:2px solid var(--ochre);outline-offset:1px}
.cell[aria-pressed="true"]{border-color:var(--blood);box-shadow:inset 0 0 0 1px var(--blood)}
.cell img{width:100%;aspect-ratio:1;object-fit:contain;background:
  repeating-conic-gradient(#1b1616 0% 25%,#221b1b 0% 50%) 50%/12px 12px}
.cell span{font-size:9.5px;line-height:1.3;padding:5px 6px;color:var(--dim);
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.cell[aria-pressed="true"] span{color:var(--bone)}
.cell.none img{background:var(--panel2);position:relative}
.cell.none{border-style:dashed}
.cell.none[aria-pressed="true"]{border-style:solid}
/* A trait the current build rules out. Dimmed and unclickable rather than
   hidden -- it still has to be findable, or its absence reads as a bug. */
/* ---- rarity ----
   One hue per tier, used for the cell badge, the filter pills and the swatch
   in the legend, so a colour always means the same thing wherever it appears. */
<?php if ($dhca_standalone): ?>
.t-common{--tier:#8b8178}
.t-uncommon{--tier:#4f9d84}
.t-epic{--tier:#7d6bb0}
.t-legendary{--tier:#c8913c}
.t-mythic{--tier:#c2445c}
<?php else: ?>
/* Tier ramp re-pitched for a navy ground. Common borrows the platform's own
   muted blue-grey so it recedes; uncommon is the brand mint; epic, legendary
   and mythic climb violet, amber and magenta. Five hues that stay separable
   at badge size and none of which fight the interface. */
.t-common{--tier:#7a9eb0}
.t-uncommon{--tier:#00c8a0}
.t-epic{--tier:#8b7bd8}
.t-legendary{--tier:#f5a623}
.t-mythic{--tier:#ff4f8b}
<?php endif; ?>
.cell .rar{display:flex;align-items:center;gap:4px;padding:0 6px 5px;font-size:8.5px;
  line-height:1.2;color:var(--tier,var(--dim));letter-spacing:.04em;
  text-transform:uppercase;white-space:nowrap;overflow:hidden}
.cell .rar i{width:5px;height:5px;border-radius:50%;background:var(--tier,var(--line));
  flex:none;font-style:normal}
.cell .rar b{font-weight:400;color:var(--dim);margin-left:auto;letter-spacing:0;
  text-transform:none;font-variant-numeric:tabular-nums}
/* filter row */
.rarbar{display:flex;flex-wrap:wrap;gap:5px;padding:8px 10px 0}
.rarbar button{background:none;border:1px solid var(--line);color:var(--dim);font:inherit;
  font-size:9px;letter-spacing:.09em;text-transform:uppercase;padding:3px 8px;cursor:pointer;
  border-radius:999px;display:flex;align-items:center;gap:5px}
.rarbar button:hover{border-color:var(--tier,var(--ochre));color:var(--tier,var(--ochre))}
.rarbar button[aria-pressed="true"]{border-color:var(--tier,var(--ochre));
  color:var(--tier,var(--bone));background:rgba(255,255,255,.04)}
.rarbar button i{width:5px;height:5px;border-radius:50%;background:var(--tier,var(--dim));
  flex:none;font-style:normal}
.rarbar button .c{color:var(--dim);font-size:8.5px;letter-spacing:0}
.rarbar .sort{margin-left:auto;border-style:dashed}
.rarbar .sort:hover{border-color:var(--ochre);color:var(--ochre)}
.cell.blocked{opacity:.32;cursor:not-allowed;filter:grayscale(1)}
.cell.blocked:hover{border-color:var(--line)}
.cell.blocked img{background:var(--panel2)}
.conflict{margin:0 0 8px;padding:7px 9px;font-size:10.5px;line-height:1.5;
  border:1px solid var(--blood);background:rgba(208,70,58,.09);color:var(--bone);
  border-radius:2px;grid-column:1/-1}
.warn{margin:22px;padding:18px;border:1px solid var(--blood);background:rgba(208,70,58,.09);
  font-size:12.5px;line-height:1.7;border-radius:2px}
.warn code{color:var(--ochre)}
</style>
<div class="shell">
  <div class="stage">
    <div class="frame" id="frame">
      <div class="empty" id="empty">Pick a background and a torso to begin &mdash;<br>or hit Randomize.</div>
    </div>
    <div class="bar">
      <button class="btn primary" id="rand">Randomize</button>
      <button class="btn" id="randFull">Randomize (everything)</button>
      <button class="btn" id="clear">Clear</button>
      <button class="btn" id="share">Copy link to this build</button>
      <?php /* Beside the share button because it is the same kind of action:
               both take the arrangement currently on the canvas somewhere
               else. $dhca_can_download is set by dhcfighters.php for any
               signed-in player, and by dhcsandbox.php for user 1 only -- the
               sandbox has every trait unlocked whether you hold it or not, and
               dhc-download.php will only draw pieces you own unless you are
               the account that posts the Collection. */ ?>
      <?php if (!empty($dhca_can_download)): ?>
      <button class="btn" id="getpng">Download 1000px PNG</button>
      <?php endif; ?>
    </div>
    <?php if ($dhca_can_rank): ?>
    <?php /* Filled by ajax/dhc-build-stats.php on every change to the canvas.
             Rendered empty and hidden so the page does not jump when the
             first answer lands. */ ?>
    <div class="ranks off" id="ranks" aria-live="polite">
      <?php foreach (dhcf_rank_axes() as $rk => $rlabel): ?>
      <span class="rk" data-k="<?php echo htmlspecialchars($rk); ?>">
        <b>&ndash;</b><i><?php echo htmlspecialchars($rlabel); ?></i><s></s>
      </span>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="stack">
      <h3><span id="stackTitle">Draw order &mdash; back to front</span>
          <button type="button" id="resetOrder" hidden>Reset order</button></h3>
      <ol id="stackList"></ol>
    </div>
  </div>

  <div class="picker">
    <div class="tabs" id="tabs" role="tablist"></div>
    <div class="rarbar" id="rarbar"></div>
    <div class="grid" id="grid" role="tabpanel"></div>
    <?php
      /*
       * OPTIONAL ASIDE, filled by the host page. The picker is as tall as the
       * stage beside it (canvas + buttons + draw order), and one slot's worth
       * of thumbnails rarely reaches the bottom of that -- on Torso it leaves
       * most of a screen empty. dhcfighters.php puts the Fighter roster in
       * there, which is the one thing a player wants next to the picker
       * anyway: choose a character, then dress it.
       *
       * A STRING, not an include: the host builds it with its own data and
       * its own markup, so the assembler stays something dhcsandbox.php can
       * include without owning a roster, a session or a database. Unset
       * everywhere else, so nothing renders.
       */
      if (!empty($dhca_aside)) echo $dhca_aside;
    ?>
  </div>
</div>
<script>
(function () {
  var BASE   = <?php echo json_encode($dhc_base); ?>;
  var SLOTS  = <?php echo json_encode(array_map(function ($k, $s) {
      return array('key'=>$k,'label'=>$s[0],'dir'=>$s[1],'optional'=>$s[2]);
  }, array_keys($dhc_slots), $dhc_slots)); ?>;
  /* The picker's order. SLOTS stays in draw order -- layerOrder() depends on
     it -- so the tabs get their own sequence rather than a reshuffled SLOTS. */
  var TAB_ORDER = <?php echo json_encode($dhc_tab_order); ?>;
  var TRAITS = <?php echo json_encode($dhc_traits); ?>;
  var NOARMS = <?php echo json_encode($dhc_noarms, JSON_FORCE_OBJECT); ?>;   // torso slug => whose armless plate it uses

  /*
   * PER-TRAIT VERTICAL NUDGE, in pixels of the 1000px master, positive = down.
   *
   * A couple of weapons sit too high to meet the body. Tuned by eye by Oculus
   * Orbus over several passes, and against more than one torso -- the numbers
   * grew once torsos other than the usual one were checked, so they are not
   * "what looks right on a C-4589 Mechanic" but what clears the awkward ones
   * too.
   *
   * Applied at ASSEMBLY time rather than baked into the art, so the source files
   * stay as Maxingo drew them and the number is visible and adjustable here. It
   * is a percentage of the rendered height rather than a pixel count, so it
   * holds at whatever size the canvas happens to be -- a hardcoded 10px would
   * drift the moment the canvas was not exactly 1000 wide.
   *
   * Thumbnails are left alone; this is about how pieces meet in a build.
   */
  // The sash is tuned separately from its weapon. They are halves of one piece
  // but they meet the body at different points -- the sash lies on the chest,
  // the weapon hangs behind -- so the later correction that dropped the weapons
  // another 10px does not apply to it.
  var NUDGE = <?php echo json_encode(DHCF_NUDGE); ?>;

  /*
   * COMPANIONS NORMALLY DRAW LAST -- a pet or drone floats in front of the
   * Fighter. Code Sea Predator is the exception: it wraps the body rather
   * than sitting in front of it, so the arms belong above it.
   *
   * The DH Vision Shoulder Cam used to be here too, on the same reasoning,
   * and came off. Dropping a companion below Arms drops it below the Effects
   * slots, the head and the headgear as well -- and headgear drawn over a
   * shoulder cam looked worse than a shoulder cam drawn in front.
   *
   * Handled by reordering the draw sequence rather than adding an eleventh slot
   * for two traits. layerOrder() is the one definition of what draws when, and
   * both the canvas and the draw-order readout use it, so the readout can
   * never disagree with what you are looking at.
   */
  var COMPANION_UNDER = <?php echo json_encode(DHCF_COMPANION_UNDER); ?>;
  /* Companions that are ATTACHED rather than floating: body behind the torso,
     claws over the head. One trait, two pieces of art. See
     DHCF_COMPANION_TWO_PART -- this is that list, not a second copy. */
  var COMPANION_TWO_PART = <?php echo json_encode(array_values(DHCF_COMPANION_TWO_PART)); ?>;
  /* The five exceptions to where its halves go. All from DHCF_TWOPART_* --
     the sandbox is where they were found, so the sandbox has to show them. */
  var TP_BODY_OVER_TORSO   = <?php echo json_encode(array_values(DHCF_TWOPART_BODY_OVER_TORSO)); ?>;
  var TP_HANDS_UNDER_ARMS  = <?php echo json_encode(array_values(DHCF_TWOPART_HANDS_UNDER_ARMS)); ?>;
  var TP_OVER_ARMS         = <?php echo json_encode(array_values(DHCF_TWOPART_OVER_ARMS)); ?>;
  var TP_HANDS_OVER_GEAR   = <?php echo json_encode(array_values(DHCF_TWOPART_HANDS_OVER_HEADGEAR)); ?>;
  /* Arms that draw in FRONT of one particular headgear -- the samurai pair.
     Keyed by headgear, listing the arms. See DHCF_ARMS_OVER_HEADGEAR. */
  var ARMS_OVER_GEAR       = <?php echo json_encode(DHCF_ARMS_OVER_HEADGEAR); ?>;
  var COMPANION_BLOCKED    = <?php echo json_encode(DHCF_COMPANION_EXCLUDED_BY_HEAD); ?>;
  function companionBlocked(head, comp) {
    if (!head || !comp) return false;
    var l = COMPANION_BLOCKED[head];
    return !!l && l.indexOf(comp) !== -1;
  }
  /* Two-part AND actually drawable: a head that refuses it must take BOTH
     halves, or the claws are left gripping nothing. */
  function companionTwoPart() {
    return !!sel.companion && COMPANION_TWO_PART.indexOf(sel.companion) !== -1
           && !companionBlocked(sel.head, sel.companion);
  }
  /* Which slot the claws are drawn immediately after. */
  function twoPartHandsAfter() {
    return (sel.headgear && TP_HANDS_OVER_GEAR.indexOf(sel.headgear) !== -1) ? 'headgear' : 'head';
  }
  function armsOverHeadgear() {
    return !!(sel.headgear && sel.arms
              && ARMS_OVER_GEAR[sel.headgear]
              && ARMS_OVER_GEAR[sel.headgear].indexOf(sel.arms) !== -1);
  }

  /*
   * ...and the cost of that reordering. "Below Arms" also means below the
   * Effects slots, because that is the slot order -- so a comic cover, which
   * is a frame and not an effect, was drawn OVER these two while it drew
   * under every ordinary companion. No position in a flat stack is below
   * Arms and above Effects, so the cover moves down instead of the companion
   * moving up. See DHCF_COMPANION_OVER_COVER for why the shoulder cam is not
   * in this list.
   */
  /* Arms to the very front when the shoulder cam is on -- the only way to be
     above the head AND under the arms at once. See DHCF_ARMS_OVER_COMPANION. */
  var ARMS_OVER_COMPANION = <?php echo json_encode(DHCF_ARMS_OVER_COMPANION); ?>;
  /* The arms that are exempt from that hoist, keyed by companion -- Turret
     Blue Cyborg Limbs swallow the Code Sea Predator rather than crossing in
     front of it. See DHCF_ARMS_UNDER_COMPANION. */
  var ARMS_UNDER_COMPANION = <?php echo json_encode(DHCF_ARMS_UNDER_COMPANION); ?>;
  /* Headgear that draws in FRONT of a particular companion -- the Saber Tech
     pipe nests over the shoulder cam it would otherwise pass behind. Keyed by
     headgear. See DHCF_HEADGEAR_OVER_COMPANION. */
  var HEADGEAR_OVER_COMPANION = <?php echo json_encode(DHCF_HEADGEAR_OVER_COMPANION); ?>;
  var COVER_EFFECTS = <?php echo json_encode(DHCF_COVER_EFFECTS); ?>;
  var COMPANION_OVER_COVER = <?php echo json_encode(DHCF_COMPANION_OVER_COVER); ?>;

  /* Exceptions, reported from testing: these weapons are drawn against the
     torso's own arms -- held in them, or posed to rest on them. An Arms trait
     replaces those arms with a different pose, so the weapon ends up floating
     with nothing supporting it. They are mutually exclusive with Arms. This is
     a rule about the art, not about draw order, so no amount of reordering
     fixes it and it is enforced on selection instead.

     Enforced both ways. Whichever slot is filled first blocks the other, and
     the way out is always the None tile, so no build can become unescapable. */
  var ARMS_EXCLUSIVE = <?php echo json_encode(DHCF_ARMS_EXCLUSIVE); ?>;
  /* Arms drawn UNDER the torso. They cannot cover the native arm an exclusive
     weapon rests on, so they are the one kind that may wear one. Mirrors
     dhcf_arms_weapon_clash() in dhcfighters-config.php -- the server checks
     the same rule on save, so a disagreement here is a refused save, not a
     broken Fighter. */
  var ARMS_BEHIND_TORSO = <?php echo json_encode(DHCF_ARMS_BEHIND_TORSO); ?>;
  // head slug -> headgear it will not carry. See DHCF_HEADGEAR_EXCLUDED_BY_HEAD.
  var HEADGEAR_BLOCKED = <?php echo json_encode(DHCF_HEADGEAR_EXCLUDED_BY_HEAD); ?>;
  function headgearBlocked(head, gear) {
    if (!head || !gear) return false;
    var list = HEADGEAR_BLOCKED[head];
    return !!list && list.indexOf(gear) !== -1;
  }

  function armsExclusive(slug) { return ARMS_EXCLUSIVE.indexOf(slug) !== -1; }
  /* The pair, not the weapon alone. See ARMS_BEHIND_TORSO above. */
  function armsWeaponClash(arms, weapon) {
    if (!arms || !weapon) return false;
    if (ARMS_EXCLUSIVE.indexOf(weapon) === -1) return false;
    if (ARMS_BEHIND_TORSO.indexOf(arms) !== -1) return false;
    return true;
  }

  /*
   * COUPLED WEAPONS. Three relationships, and they are NOT the same one:
   *
   *   Axe      -> Electric Morning Star   one-way. The axe always brings the
   *                                       morning star, but the morning star is
   *                                       a weapon in its own right and stands
   *                                       alone perfectly well.
   *   Scythe  <-> Scythe Sash             tethered. Two halves of one weapon;
   *   Krusher <-> Skull Krusher Sash      neither reads on its own, and a sash
   *                                       with nothing hanging from it is not a
   *                                       trait, so picking either brings both
   *                                       and dropping either drops both.
   *
   * `mutual` is the whole difference: it decides both whether the partner is
   * pulled in when you pick the second piece, and whether removing one removes
   * the other. For the one-way link the morning star is only cleared if the axe
   * put it there -- if you chose it yourself first, it is yours to keep.
   */
  var COUPLE = [
    /*
     * TWO BACK WEAPONS HANG THE SAME CHAINS, which is why this is one-way and
     * the chains are not tethered to either. Picking the axe or the mace
     * brings the chains; picking the chains commits you to neither, and they
     * stay yours when whichever brought them is taken off.
     *
     * Two rows may share a `front`. Safe because every branch that looks a
     * couple up by its front half requires `mutual`, and these are not: the
     * lookup returning the axe's row for the chains changes nothing.
     */
    { back: 'axe',                   front: 'skull-and-chains', mutual: false },
    { back: 'electric-morning-star', front: 'skull-and-chains', mutual: false },
<?php
    /*
     * The mutual pairs come from DHCF_TETHERED rather than a second hand-kept
     * list. The drop has to award both halves together for the same reason the
     * assembler places both together, so the two must name the same pairs --
     * and DHCF_TETHERED is keyed both ways, so take the back half's entries
     * only (the sash is the front) to emit each pair once.
     */
    foreach (DHCF_TETHERED as $back => $front) {
        /* Which half is the front is asked of the front-weapon list, not of
           the name. It used to test for a '-sash' suffix, and the straps added
           on 2026-10-30 end in '-strap' -- so both directions of each new pair
           would have been emitted, giving two COUPLE rows per weapon with back
           and front swapped in one of them. */
        if (in_array($back, $dhc_weapon_front, true)) continue;
        printf("    { back: %s, front: %s, mutual: true  },
",
            json_encode($back), json_encode($front));
    }
?>
  ];
  var coupledIn = {};   // slot => true when a coupling, not the user, filled it

  function coupleFor(key, slug) {
    for (var i = 0; i < COUPLE.length; i++) {
      var c = COUPLE[i];
      if (key === 'weaponBack' && slug === c.back)  return c;
      if (key === 'weapon'     && slug === c.front) return c;
    }
    return null;
  }

  /* Pull in the partner when one half is chosen. */
  function applyCouple(key, slug) {
    var c = coupleFor(key, slug);
    if (!c) return;
    if (key === 'weaponBack') {
      // The axe stands on its own when arms rule its partner out, rather than
      // the arms ruling out the axe. The coupling is what the axe prefers, not
      // a condition of wearing it.
      if (!c.mutual && armsWeaponClash(sel.arms, c.front)) return;
      // Already wearing it by choice? Then it stays yours, and removing the axe
      // later leaves it be. Only a partner the coupling actually put there is
      // the coupling's to take away.
      if (sel.weapon !== c.front) { sel.weapon = c.front; coupledIn.weapon = true; }
    } else if (c.mutual) {
      sel.weaponBack = c.back; coupledIn.weaponBack = true;
    }
  }

  /* Drop the partner when a half is cleared or replaced. `was` is the outgoing
     slug, which is what decides whether a coupling was in force at all. */
  function releaseCouple(key, was) {
    var c = coupleFor(key, was);
    if (!c) return;
    if (key === 'weaponBack' && sel.weapon === c.front) {
      // tethered halves always go together; the morning star only if the axe brought it
      if (c.mutual || coupledIn.weapon) { delete sel.weapon; delete coupledIn.weapon; }
    } else if (key === 'weapon' && c.mutual && sel.weaponBack === c.back) {
      delete sel.weaponBack; delete coupledIn.weaponBack;
    }
  }

  /* One place both the grid and the None tile go through, so a selection can
     never be made without its coupling being considered. */
  function choose(key, slug) {
    var was = sel[key];
    if (was === slug) return;
    if (was) releaseCouple(key, was);
    if (slug) { sel[key] = slug; delete coupledIn[key]; applyCouple(key, slug); }
    else delete sel[key];
  }

  /*
   * PERMANENT, and no longer a workaround.
   *
   * This started as a stopgap for the missing armless torsos. With those now
   * hand-made, the Perforator was tried over an armless body and the arm
   * cutoffs are not clean enough to carry it -- so it stays BEHIND the torso,
   * where it reads as an accent flanking the body rather than a replacement
   * for its arms. That is a design decision about how the piece looks, not a
   * gap waiting to be filled, which is why it no longer retires itself.
   *
   * It follows that a behind-torso arm must NOT trigger the armless swap: the
   * torso needs to keep its own arms for the accent to sit behind. See where
   * NOARMS is applied.
   */
  var ARMS_BEHIND_TORSO = <?php echo json_encode(DHCF_ARMS_BEHIND_TORSO); ?>;

  /*
   * SINGLE-SIDED ARMS. Head Chopper replaces one arm, so the armless torso
   * would delete the other. The torso is drawn twice instead: the armless
   * variant, then the normal torso clipped to the half this arm does not
   * cover, restoring that limb. See DHCF_ONE_ARM in dhcfighters-config.php.
   */
  var ONE_ARM = <?php echo json_encode(DHCF_ONE_ARM); ?>;
  var ONE_ARM_SPLIT = <?php echo (int)DHCF_ONE_ARM_SPLIT; ?>;
  var ARMS_OVER_TORSO = <?php echo json_encode(DHCF_ARMS_OVER_TORSO); ?>;

  /*
   * Mirror of dhcf_armless_mode(). 'full' | 'hybrid' | 'none' -- see the PHP,
   * which is the definition; this exists because the canvas cannot call it.
   */
  function armlessMode() {
    if (!sel.arms || hidden.arms) return 'none';
    if (ARMS_BEHIND_TORSO.indexOf(sel.arms) !== -1) return 'none';
    if (ARMS_OVER_TORSO.indexOf(sel.arms) !== -1) return 'none';
    if (ONE_ARM[sel.arms]) return 'hybrid';
    return 'full';
  }

  /* NOARMS is a MAP (torso => whose plate it uses), so membership is a key
     test, not indexOf. One helper because three places ask. */
  function armlessPlate(torso) {
    return (torso && Object.prototype.hasOwnProperty.call(NOARMS, torso))
         ? NOARMS[torso] : '';
  }

  /** Which half of the normal torso to put back, or '' when not applicable. */
  function oneArmKeep() {
    if (armlessMode() !== 'hybrid') return '';
    if (!armlessPlate(sel.torso)) return '';   // no armless variant: nothing was removed
    return ONE_ARM[sel.arms] || '';
  }


  /*
   * EFFECTS THAT BELONG BEHIND THE BODY.
   *
   * Effects normally draw just under the head, crossing the Fighter. These are
   * the ones that read as something the character is standing in rather than
   * something happening in front of them, so they drop to just behind the
   * torso -- still over the background and the rear weapon, but under the body.
   *
   * Per effects slot, so the trait behaves the same in Effects 1 or Effects 2,
   * and an ordinary effect in the other slot stays up under the head. With one
   * in both slots their relative order is preserved.
   */
  var EFFECTS_BEHIND_TORSO = <?php echo json_encode(DHCF_EFFECTS_BEHIND_TORSO); ?>;

  function effectBehindTorso(key) {
    return !!sel[key] && EFFECTS_BEHIND_TORSO.indexOf(sel[key]) !== -1;
  }

  // No armless-variant escape hatch any more. It used to retire itself the
  // moment a torso had an armless variant -- but every torso has one now, so
  // that clause would make this permanently false and draw the Perforator in
  // front, which is the look being avoided. It also disagreed with PHP:
  // dhcf_layer_order() has no such condition, so the canvas and the Discord
  // render would have drawn the same Fighter two different ways.
  function armsBehindTorso() {
    return !!sel.arms && ARMS_BEHIND_TORSO.indexOf(sel.arms) !== -1;
  }

  function traitBySlug(key, slug) {
    var l = TRAITS[key] || [];
    for (var i = 0; i < l.length; i++) if (l[i].slug === slug) return l[i];
    return null;
  }

  /* Why this trait cannot be picked right now, or null if it can. One function
     so the greyed-out cells, the tooltip and the banner can never disagree. */
  function blockedReason(key, slug) {
    /*
     * NO FREE COPIES. Traits are consumable: a copy committed to a saved
     * Fighter is spent until that Fighter is disassembled. The picker used to
     * offer anything the player OWNED, so a trait already wearing on a saved
     * Fighter still looked available -- it could be placed, and only the save
     * would refuse it, with a message about traits "already used" for a build
     * the player had just assembled.
     *
     * Copies placed in OTHER slots of the build in progress count too: the
     * same effect in both effects slots legitimately spends two.
     */
    var t = traitBySlug(key, slug);
    if (t && typeof t.free === 'number') {
      /*
       * A COPY SOMEWHERE ELSE ONLY COUNTS IF IT IS THE SAME TRAIT, and a slug
       * is only unique within a category. Nine slugs are both a head and a
       * torso -- dh-alien-punk, golden-cyborg, silver-cyborg, mk100, mk200,
       * c73, dh-cop-2, inferno-wasp-guardian, planet-8tz-specter -- and they
       * are different traits with different art and separate ledger rows.
       * Matching on slug alone meant placing the alien punk head greyed out
       * the alien punk torso with "your only copy is already placed".
       *
       * s.dir IS the category: weapon and weaponBack share 'weapon', effects1
       * and effects2 share 'effects', which is also exactly when a second copy
       * SHOULD be counted.
       */
      var cat = null;
      SLOTS.forEach(function (s) { if (s.key === key) cat = s.dir; });
      var elsewhere = 0;
      SLOTS.forEach(function (s) {
        if (s.key !== key && s.dir === cat && sel[s.key] === slug) elsewhere++;
      });
      if (t.free - elsewhere <= 0) {
        if (t.free <= 0) {
          return t.copies > 1
            ? 'All ' + t.copies + ' of your copies are in saved Fighters. Disassemble one to free a copy.'
            : 'Your only copy is in a saved Fighter. Disassemble it to free this trait.';
        }
        return 'Your ' + (t.copies > 1 ? t.copies + ' copies are' : 'only copy is')
             + ' already placed on this Fighter.';
      }
    }

    if (key === 'headgear' && headgearBlocked(sel.head, slug))
      return nameOf('headgear', slug) + ' has no head to sit on with '
           + nameOf('head', sel.head) + ' selected. Change the Head first.';
    if (key === 'head' && headgearBlocked(slug, sel.headgear))
      return nameOf('head', slug) + ' cannot carry '
           + nameOf('headgear', sel.headgear) + '. Set Headgear to None first.';
    /* Same boundary for a companion a head refuses -- the Demon has nowhere to
       grip on a Beheaded Cyborg. Blocked from both directions, so whichever
       slot is filled first rules the other out and None is always the way back. */
    if (key === 'companion' && companionBlocked(sel.head, slug))
      return nameOf('head', sel.head) + ' cannot carry '
           + nameOf('companion', slug) + '. Set Head to None first.';
    if (key === 'head' && companionBlocked(slug, sel.companion))
      return nameOf('head', slug) + ' cannot carry '
           + nameOf('companion', sel.companion) + '. Set Companion to None first.';

    if (key === 'weapon' && armsWeaponClash(sel.arms, slug))
      return nameOf('weapon', slug) + ' is drawn against the torso’s own arms, so it cannot be '
           + 'combined with ' + nameOf('arms', sel.arms) + '. Set Arms to None first.';
    if (key === 'arms' && armsWeaponClash(slug, sel.weapon))
      return nameOf('arms', slug) + ' covers the torso’s arms, which are what support '
           + nameOf('weapon', sel.weapon) + '. Set Weapon to None first.';
    return null;
  }

  function nameOf(key, slug) {
    var l = TRAITS[key] || [];
    for (var i = 0; i < l.length; i++) if (l[i].slug === slug) return l[i].name;
    return slug;
  }

  /* Last line of defence for selections that did not come from a click --
     Randomize and a hand-edited or older shared link. The weapon yields,
     because Arms is the slot with more to look at. */
  function dropConflicts() {
    // The weapon yields to the arms; anything that brought it stays. An axe with
    // no morning star is a fine Fighter, so only the blocked half is dropped.
    if (armsWeaponClash(sel.arms, sel.weapon)) {
      delete sel.weapon; delete coupledIn.weapon;
    }
    // A sash is never a trait on its own, and neither half of a tethered pair
    // survives without the other -- a hand-edited link could have arrived that way.
    COUPLE.forEach(function (c) {
      if (!c.mutual) return;
      if (sel.weapon === c.front && sel.weaponBack !== c.back) sel.weaponBack = c.back;
      if (sel.weaponBack === c.back && sel.weapon !== c.front) sel.weapon = c.front;
    });
  }

  /*
   * REORDERING IS A SANDBOX TOOL, NOT A PLAYER FEATURE.
   *
   * Dragging exists to hunt layering exceptions -- every rule we have was
   * found by rearranging the stack and watching the canvas. A saved Fighter
   * stores WHICH traits, never their order, precisely so the layering rules
   * can keep improving and apply retroactively to everything already saved.
   *
   * So on the Fighters page dragging is off. Left on, a player could arrange
   * a stack, save it, and get back something ordered differently -- the
   * canvas promising something the save never kept.
   */
  var ALLOW_REORDER = <?php echo $dhca_mode === 'sandbox' ? 'true' : 'false'; ?>;

  var customOrder = null;   // array of slot keys once the user has dragged

  function layerOrder() {
    if (customOrder) {
      // Dragged order wins outright, including over the shoulder-cam rule. The
      // point of dragging is to test arrangements the rules do not produce, so
      // silently re-applying an exception on top would defeat it.
      var byKey = {};
      SLOTS.forEach(function (s) { byKey[s.key] = s; });
      var out = [];
      customOrder.forEach(function (k) { if (byKey[k]) out.push(byKey[k]); });
      SLOTS.forEach(function (s) { if (out.indexOf(s) === -1) out.push(s); });
      return out;
    }
    var order = SLOTS.slice();
    if (sel.companion && COMPANION_UNDER.indexOf(sel.companion) !== -1) {
      var ci = order.map(function (s) { return s.key; }).indexOf('companion');
      var ai = order.map(function (s) { return s.key; }).indexOf('arms');
      if (ci > -1 && ai > -1) order.splice(ai, 0, order.splice(ci, 1)[0]);
    }
    /* An attached companion goes behind the TORSO, not merely behind the arms
       -- it is standing behind the Fighter, not hovering beside it. Three
       exceptions, mirroring dhcf_layer_order(): some torsos it must sit in
       front of (wings), some arms the whole demon sits in front of, and some
       arms that have to cover the CLAWS -- which means lifting that arm above
       the head, since the claws draw there and arms normally do not. */
    /* Hoisted out of the two-part block below: the samurai rule further down
       needs the same move, and a second copy of this arithmetic is exactly how
       the canvas drifts from dhcf_layer_order(). */
    var mv = function (what, anchor, after) {
      var k = order.map(function (s) { return s.key; });
      var w = k.indexOf(what), a = k.indexOf(anchor);
      if (w < 0 || a < 0) return;
      var item = order.splice(w, 1)[0];
      var at = order.map(function (s) { return s.key; }).indexOf(anchor);
      order.splice(after ? at + 1 : at, 0, item);
    };
    if (companionTwoPart()) {
      if (sel.arms && TP_OVER_ARMS.indexOf(sel.arms) !== -1)            mv('companion', 'arms', true);
      else if (sel.torso && TP_BODY_OVER_TORSO.indexOf(sel.torso) !== -1) mv('companion', 'torso', true);
      else                                                              mv('companion', 'torso', false);
      if (sel.arms && TP_HANDS_UNDER_ARMS.indexOf(sel.arms) !== -1)     mv('arms', 'head', true);
    }
    if (armsBehindTorso()) {
      var k = order.map(function (s) { return s.key; });
      var a = k.indexOf('arms'), t = k.indexOf('torso');
      // a > t, so pulling arms out does not shift the torso index
      if (a > -1 && t > -1 && a > t) order.splice(t, 0, order.splice(a, 1)[0]);
    }
    // Arms last for the shoulder cam. Before the behind-torso rule below,
    // which would otherwise be undone, and skipping arms that belong behind
    // the body in the first place.
    if (sel.companion && sel.arms
        && ARMS_OVER_COMPANION.indexOf(sel.companion) !== -1
        && ARMS_BEHIND_TORSO.indexOf(sel.arms) === -1
        && !(ARMS_UNDER_COMPANION[sel.companion]
             && ARMS_UNDER_COMPANION[sel.companion].indexOf(sel.arms) !== -1)) {
      var ka = order.map(function (s) { return s.key; });
      var ai2 = ka.indexOf('arms');
      if (ai2 > -1) order.push(order.splice(ai2, 1)[0]);
      // And the headgear back on top of the arms: a shoulder mount has no
      // reason to be in front of a helmet, and head < companion < arms <
      // headgear satisfies all three wants at once. See the PHP.
      var kh = order.map(function (s) { return s.key; });
      var hi2 = kh.indexOf('headgear');
      if (hi2 > -1) order.push(order.splice(hi2, 1)[0]);
    }
    /* The saber pipe over the shoulder cam. After the arms-over-companion
       rule above, so the arms stay in front of both -- see
       DHCF_HEADGEAR_OVER_COMPANION. */
    if (sel.headgear && sel.companion
        && HEADGEAR_OVER_COMPANION[sel.headgear]
        && HEADGEAR_OVER_COMPANION[sel.headgear].indexOf(sel.companion) !== -1) {
      // Only forward, never back -- the hoist above may already have put the
      // headgear last, and moving it to just-after-companion from there puts
      // it behind the arms again. Same guard as PHP.
      var kc = order.map(function (s) { return s.key; });
      var hc = kc.indexOf('headgear'), cc = kc.indexOf('companion');
      if (hc > -1 && cc > -1 && hc < cc) mv('headgear', 'companion', true);
    }
    /* THE SAMURAI PAIR. Last of the arm moves, so it beats the demon's
       hands-under-arms move when both apply -- headgear < claws < arms is the
       only order that satisfies every rule at once, and it needs the arms
       after the headgear. See DHCF_ARMS_OVER_HEADGEAR. */
    if (armsOverHeadgear() && ARMS_BEHIND_TORSO.indexOf(sel.arms) === -1) {
      /* Only forward, never back -- the shoulder-cam rule may already have
         pushed the arms past the companion, and moving them to just-after
         headgear from there would undo it. Same guard as PHP. */
      var kg = order.map(function (s) { return s.key; });
      var ag = kg.indexOf('arms'), gg = kg.indexOf('headgear');
      if (ag > -1 && gg > -1 && ag < gg) mv('arms', 'headgear', true);
    }
    // A comic cover drops below a companion that was demoted above. After the
    // companion move, so it targets where the companion actually landed;
    // before the behind-torso rule, which is more specific and still wins.
    if (sel.companion && COMPANION_OVER_COVER.indexOf(sel.companion) !== -1) {
      ['effects1', 'effects2'].forEach(function (key) {
        if (!sel[key] || COVER_EFFECTS.indexOf(sel[key]) === -1) return;
        var k = order.map(function (s) { return s.key; });
        var e = k.indexOf(key), c = k.indexOf('companion');
        // e > c here, so pulling the effect out does not shift the companion
        if (e > -1 && c > -1 && e > c) order.splice(c, 0, order.splice(e, 1)[0]);
      });
    }
    ['effects1', 'effects2'].forEach(function (key) {
      if (!effectBehindTorso(key)) return;
      var k = order.map(function (s) { return s.key; });
      var e = k.indexOf(key), t = k.indexOf('torso');
      // e > t, so pulling the effect out does not shift the torso index
      if (e > -1 && t > -1 && e > t) order.splice(t, 0, order.splice(e, 1)[0]);
    });
    return order;
  }

  /* The first TAB, not the first layer: SLOTS[0] is 'background' because that
     is what draws first, which is not where anybody starts building. */
  var sel = {}, hidden = {}, active = (TAB_ORDER[0] || SLOTS[0].key), dragKey = null;
  var frame = document.getElementById('frame');
  var empty = document.getElementById('empty');
  var tabsEl = document.getElementById('tabs');
  var gridEl = document.getElementById('grid');
  var stackEl = document.getElementById('stackList');

  function url(dir, slug, size) { return BASE + '/' + size + '/' + dir + '/' + slug + '.png'; }
  function slotByKey(k) { for (var i=0;i<SLOTS.length;i++) if (SLOTS[i].key===k) return SLOTS[i]; }

  /* ---- render the composite. One <img> per slot, kept in DOM order so the
         browser paints them back-to-front exactly as SLOTS is declared. ---- */
  function paint() {
    SLOTS.forEach(function (s) {
      var id = 'L-' + s.key, el = document.getElementById(id);
      // A hidden layer keeps its selection but is not drawn at all -- removing
      // the <img> rather than setting opacity, so nothing can be half-visible.
      if (!sel[s.key] || hidden[s.key]) { if (el) el.remove(); return; }
      // Same for headgear this head will not carry: there is no skull under it
      // to sit on, so it would float. Reachable on a Fighter saved before the
      // rule existed, which is why the canvas drops it rather than trusting the
      // picker to have prevented it.
      if (s.key === 'headgear' && headgearBlocked(sel.head, sel.headgear)) {
        if (el) el.remove(); return;
      }
      if (!el) {
        el = document.createElement('img');
        el.id = id; el.alt = '';
        frame.appendChild(el);
      }
      // Swap in the armless torso when arms are on and a variant exists for it.
      var dir = s.dir;
      // Hidden arms must bring the torso's own arms back, or hiding the arms
      // layer would leave an armless torso and nothing to explain it.
      // armsBehindTorso() excluded: those arms are an accent drawn behind the
      // body, so the torso must keep its own arms. Swapping in the armless
      // variant would strip them and leave the accent reading as the arms --
      // exactly the full-replacement look it is drawn behind to avoid.
      // A borrowed plate has a different FILENAME to the torso using it.
      var plate = (s.key === 'torso' && armlessMode() !== 'none')
                ? armlessPlate(sel[s.key]) : '';
      if (plate) dir = 'torso-noarms';
      var want = url(dir, plate || sel[s.key], 1000);
      if (el.getAttribute('src') !== want) el.setAttribute('src', want);
      var n = NUDGE[sel[s.key]] || 0;
      el.style.transform = n ? 'translateY(' + (n / 10) + '%)' : '';
    });

    /*
     * The single-sided-arm restore layer: the NORMAL torso, clipped to the half
     * the arm does not cover, sitting directly on top of the armless one. Its
     * own element rather than a second pass over the torso slot, because it has
     * to be inserted into the layer order at the torso's position and removed
     * cleanly the moment the selection stops needing it.
     */
    var keep = oneArmKeep();
    var rest = document.getElementById('L-torsokeep');
    if (!keep) {
      if (rest) rest.remove();
    } else {
      if (!rest) {
        rest = document.createElement('img');
        rest.id = 'L-torsokeep'; rest.alt = '';
        frame.appendChild(rest);
      }
      var rwant = url('torso', sel.torso, 1000);
      if (rest.getAttribute('src') !== rwant) rest.setAttribute('src', rwant);
      rest.style.clipPath = keep === 'right'
        ? 'inset(0 0 0 ' + ONE_ARM_SPLIT + '%)'
        : 'inset(0 ' + (100 - ONE_ARM_SPLIT) + '% 0 0)';
      var rn = NUDGE[sel.torso] || 0;
      rest.style.transform = rn ? 'translateY(' + (rn / 10) + '%)' : '';
    }
    /*
     * THE NECK FILL: one flat black shape under the torso, closing the gap
     * where a head does not reach the edge of the socket. Without it the
     * BACKGROUND shows through that gap and the head reads as detached.
     *
     * Its own element like the other derived layers, and placed by the reorder
     * pass below rather than by where it is created. ONLY WITH A HEAD ON:
     * with no head the socket is open sky rather than a hole, and the shape
     * dhc-neckfill.php computes is not safe there -- see the note on
     * the same rule in dhcf_layers().
     */
    var nfill = document.getElementById('L-neckfill');
    if (!sel.torso || !sel.head) {
      if (nfill) nfill.remove();
    } else {
      if (!nfill) {
        nfill = document.createElement('img');
        nfill.id = 'L-neckfill'; nfill.alt = '';
        frame.appendChild(nfill);
      }
      var nwant = url('neckfill', 'neckfill', 1000);
      if (nfill.getAttribute('src') !== nwant) nfill.setAttribute('src', nwant);
      /* Rides with the TORSO's visibility, not its own: it exists to back the
         torso's socket, so a hidden torso must not leave a black plate behind. */
      nfill.style.display = hidden.torso ? 'none' : '';
    }
    /*
     * The attached companion's front half: its claws, over the head. Its own
     * element for the same reason the torso restore layer has one -- it has to
     * be placed at a point in the order that is not its slot, and removed the
     * moment the selection stops needing it.
     */
    var twoPart = companionTwoPart();
    var cfront  = document.getElementById('L-companionfront');
    if (!twoPart) {
      if (cfront) cfront.remove();
    } else {
      if (!cfront) {
        cfront = document.createElement('img');
        cfront.id = 'L-companionfront'; cfront.alt = '';
        frame.appendChild(cfront);
      }
      var cwant = url('companion-front', sel.companion, 1000);
      if (cfront.getAttribute('src') !== cwant) cfront.setAttribute('src', cwant);
      /* Follows the companion's own hide toggle: one trait, one switch. */
      cfront.style.display = hidden.companion ? 'none' : '';
    }
    // keep DOM order == layer order, regardless of the order things were picked
    layerOrder().forEach(function (s) {
      // the neck fill goes UNDER the torso, so it is appended before it
      if (s.key === 'torso') {
        var nf = document.getElementById('L-neckfill');
        if (nf) frame.appendChild(nf);
      }
      var el = document.getElementById('L-' + s.key);
      if (el) frame.appendChild(el);
      // the restore layer rides with the torso, directly above it
      if (s.key === 'torso') {
        var r = document.getElementById('L-torsokeep');
        if (r) frame.appendChild(r);
      }
      // the claws ride with the head -- or with the headgear, for the helmets
      // they have to sit in front of. See twoPartHandsAfter().
      if (s.key === twoPartHandsAfter()) {
        var cf = document.getElementById('L-companionfront');
        if (cf) frame.appendChild(cf);
      }
    });
    // "Nothing picked" and "everything hidden" both leave a blank canvas, and
    // they are not the same problem -- say which one you are looking at.
    var picked = Object.keys(sel).length;
    var drawn  = Object.keys(sel).filter(function (k) { return !hidden[k]; }).length;
    empty.style.display = drawn ? 'none' : 'flex';
    empty.textContent = !picked ? 'Pick traits to build a Fighter'
                                : 'Every layer is hidden — use the ● toggles to bring them back';
    paintStack();
    writeHash();
    <?php if ($dhca_can_rank): ?>refreshRanks();<?php endif; ?>
  }

  <?php if ($dhca_can_rank): ?>
  /*
   * WHERE THIS BUILD WOULD PLACE, live, on the four axes the Collection
   * sorts by. The point is to answer it while the answer can still change
   * your mind -- saving spends the traits, so "what did that piece actually
   * do" was a question you could only ask afterwards.
   *
   * THE NUMBERS ARE COMPUTED SERVER-SIDE and this only draws them. Health
   * comes from the torso and power from the weapon by way of
   * dhca_build_fighter(), the Arena's own builder; working them out again in
   * here would put a second opinion about what a trait is worth next to the
   * one the Arena actually fights with, which is the same class of bug as a
   * second opinion about draw order.
   *
   * DEBOUNCED, because paint() runs on every single pick and a player
   * clicking down a list of 60 heads would otherwise open 60 requests. 250ms
   * is under the time it takes to look at what changed.
   *
   * SEQUENCED, because the debounce does not stop two requests being in
   * flight after a pause -- and the slower one must not overwrite the newer
   * answer with a stale rank. Only the latest sequence number is allowed to
   * paint.
   */
  var ranksEl   = document.getElementById('ranks');
  var rankTimer = null, rankSeq = 0;
  var EDIT_ID   = <?php echo (int)$dhca_edit_id; ?>;

  function refreshRanks() {
    clearTimeout(rankTimer);
    rankTimer = setTimeout(askRanks, 250);
  }

  function askRanks() {
    var n = 0; for (var k in sel) if (sel[k]) n++;
    if (!n) { ranksEl.classList.add('off'); return; }
    var seq  = ++rankSeq;
    var body = 'traits=' + encodeURIComponent(JSON.stringify(sel));
    if (EDIT_ID) body += '&edit=' + EDIT_ID;
    ranksEl.classList.add('busy');
    fetch('ajax/dhc-build-stats.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body
    }).then(function (r) { return r.json(); })
      .then(function (j) {
        if (seq !== rankSeq) return;          // a newer build already answered
        ranksEl.classList.remove('busy');
        if (!j || !j.ok || !j.axes) { ranksEl.classList.add('off'); return; }
        ranksEl.classList.remove('off');
        Object.keys(j.axes).forEach(function (k) {
          var cell = ranksEl.querySelector('.rk[data-k="' + k + '"]');
          if (!cell) return;
          var a = j.axes[k];
          cell.querySelector('b').textContent = '#' + a.rank;
          cell.querySelector('s').textContent = 'of ' + a.of + ' \u00b7 '
            + a.value.toLocaleString();
          cell.classList.toggle('rk-top', a.rank <= 3);
          cell.title = a.label + ': this build would be ' + a.rank + ' of ' + a.of
                     + ' saved Fighters, at ' + a.value.toLocaleString() + '.';
        });
      })
      .catch(function () {
        /* Offline, signed out mid-session, or the endpoint is unhappy. The
           strip is a preview of something you can simply save and find out,
           so it goes quiet rather than shouting. */
        if (seq === rankSeq) {
          ranksEl.classList.remove('busy'); ranksEl.classList.add('off');
        }
      });
  }


  <?php endif; ?>

  function paintStack() {
    stackEl.innerHTML = '';
    layerOrder().forEach(function (s, i) {
      var li = document.createElement('li');
      var chosen = sel[s.key];
      if (!chosen) li.className = 'off';
      var name = '—', tier = '';
      if (chosen) {
        var list = TRAITS[s.key] || [];
        for (var j=0;j<list.length;j++) if (list[j].slug===chosen) {
          name = list[j].name; tier = list[j].tier || '';
        }
      }
      // Same t-<tier> hook the picker cells use, so the row's dot reads from
      // the one hue table rather than a second copy of it.
      if (tier) li.classList.add('t-' + tier);
      var tag = '';
      if (s.key === 'headgear' && chosen && headgearBlocked(sel.head, chosen))
        tag = ' <em style="color:var(--ochre);font-style:normal">not drawn &mdash; no head</em>';
      if (s.key === 'companion' && chosen && COMPANION_UNDER.indexOf(chosen) !== -1)
        tag = ' <em style="color:var(--teal);font-style:normal">behind arms</em>';
      if ((s.key === 'effects1' || s.key === 'effects2') && chosen && effectBehindTorso(s.key))
        tag = ' <em style="color:var(--teal);font-style:normal">behind torso</em>';
      if (s.key === 'arms' && chosen && armsBehindTorso())
        tag = ' <em style="color:var(--teal);font-style:normal">behind torso &mdash; accent</em>';
      if (s.key === 'torso' && chosen && sel.arms && armlessMode() !== 'none')
        tag = armlessPlate(chosen)
            ? ' <em style="color:var(--teal);font-style:normal">armless'
              + (armlessPlate(chosen) !== chosen ? ' (' + armlessPlate(chosen) + ')' : '')
              + '</em>'
            : ' <em style="color:var(--ochre);font-style:normal">arms underneath</em>';
      if (hidden[s.key]) li.classList.add('hid');
      /*
       * The tier rides as an <em>, deliberately not a <span>: the name cell is
       * selected as span:nth-of-type(3), so adding a fourth span here would
       * renumber the row the moment ALLOW_REORDER drops the grip and hand the
       * name's flex:1 and ellipsis to the badge instead.
       */
      li.innerHTML = (ALLOW_REORDER ? '<span class="grip">&#8942;&#8942;</span>' : '') +
                     '<span class="n">' + (i+1) +
                     '</span><b>' + s.label + '</b><span>' + name + tag + '</span>' +
                     (tier ? '<em class="rar"><i></i>' + tier + '</em>' : '');
      /*
       * Per-layer visibility. Distinct from None: None empties the slot, this
       * keeps the trait selected and simply stops drawing it, so you can look
       * at what a layer is covering and put it straight back. That is the whole
       * question with the arms-over-torso and weapon-over-body cases -- how much
       * of the thing underneath is actually hidden -- and toggling was the only
       * way to answer it without losing the build you were testing.
       */
      var eye = document.createElement('button');
      eye.type = 'button'; eye.className = 'eye';
      eye.setAttribute('aria-pressed', hidden[s.key] ? 'true' : 'false');
      eye.title = (hidden[s.key] ? 'Show ' : 'Hide ') + s.label;
      eye.innerHTML = hidden[s.key] ? '&#9676;' : '&#9679;';
      eye.addEventListener('click', function (e) {
        e.stopPropagation();
        if (hidden[s.key]) delete hidden[s.key]; else hidden[s.key] = true;
        paint();
      });
      // Dragging must start from the row, never from the button underneath it.
      eye.draggable = false;
      eye.addEventListener('dragstart', function (e) { e.preventDefault(); e.stopPropagation(); });
      li.appendChild(eye);
      /*
       * DRAGGABLE, because finding the exceptions is the job. The rules we have
       * were all discovered by looking at a wrong composite -- weapons over arms,
       * effects over faces, the shoulder cam floating -- so the fastest way to
       * find the next one is to let a person rearrange the stack directly and
       * watch the canvas update.
       */
      li.dataset.key = s.key;
      if (ALLOW_REORDER) {
        li.draggable = true;
        li.tabIndex = 0;
        li.title = 'Drag to reorder, or focus and press Alt + up/down';
      }
      li.addEventListener('dragstart', function (e) {
        dragKey = s.key; li.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        try { e.dataTransfer.setData('text/plain', s.key); } catch (err) {}
      });
      li.addEventListener('dragend', function () {
        dragKey = null; li.classList.remove('dragging');
        [].forEach.call(stackEl.children, function (c) { c.classList.remove('over'); });
      });
      li.addEventListener('dragover', function (e) {
        if (!dragKey || dragKey === s.key) return;
        e.preventDefault(); e.dataTransfer.dropEffect = 'move';
        li.classList.add('over');
      });
      li.addEventListener('dragleave', function () { li.classList.remove('over'); });
      li.addEventListener('drop', function (e) {
        e.preventDefault(); li.classList.remove('over');
        if (dragKey && dragKey !== s.key) moveLayer(dragKey, s.key);
      });
      li.addEventListener('keydown', function (e) {
        if (!e.altKey || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) return;
        e.preventDefault();
        var keys = layerOrder().map(function (x) { return x.key; });
        var at = keys.indexOf(s.key), to = at + (e.key === 'ArrowUp' ? -1 : 1);
        if (to < 0 || to >= keys.length) return;
        moveLayer(s.key, keys[to]);
        var el = stackEl.querySelector('[data-key="' + s.key + '"]');
        if (el) el.focus();
      });
      stackEl.appendChild(li);
    });
    var custom = !!customOrder;
    document.getElementById('resetOrder').hidden = !custom;
    document.getElementById('stackTitle').innerHTML = custom
      ? 'Draw order &mdash; <span class="custom">rearranged</span>'
      : 'Draw order &mdash; back to front';
  }

  /* Move `key` to where `target` currently sits, then repaint from the new order. */
  function moveLayer(key, target) {
    var keys = layerOrder().map(function (s) { return s.key; });
    var from = keys.indexOf(key), to = keys.indexOf(target);
    if (from < 0 || to < 0) return;
    keys.splice(to, 0, keys.splice(from, 1)[0]);
    customOrder = keys;
    paint();
  }

  /* ---- picker ---- */
  /* Clears first: this is called again on every selection to repaint the
     dot markers, and an append-only version stacked a fresh set of ten tabs
     on each click. Idempotent here rather than relying on callers to reach
     for a separate refresh helper -- there is now only one function to call. */
  /* SLOTS in tab order. Anything TAB_ORDER forgets is appended in draw order,
     so a slot added to $dhc_slots and not to $dhc_tab_order still gets a tab
     instead of becoming unreachable. */
  function tabSlots() {
    var byKey = {}; SLOTS.forEach(function (s) { byKey[s.key] = s; });
    var out = [];
    TAB_ORDER.forEach(function (k) { if (byKey[k]) out.push(byKey[k]); });
    SLOTS.forEach(function (s) { if (out.indexOf(s) === -1) out.push(s); });
    return out;
  }
  function buildTabs() {
    tabsEl.innerHTML = '';
    tabSlots().forEach(function (s) {
      var b = document.createElement('button');
      b.className = 'tab'; b.type = 'button'; b.setAttribute('role','tab');
      b.dataset.key = s.key;
      b.innerHTML = s.label + (sel[s.key] ? ' <span class="dot">&bull;</span>' : '');
      b.setAttribute('aria-selected', s.key === active ? 'true' : 'false');
      b.addEventListener('click', function () { active = s.key; buildTabs(); buildGrid(); });
      tabsEl.appendChild(b);
    });
  }

  /* ---- rarity filter, applied on top of whichever category tab is open ---- */
  var TIERS = ['common', 'uncommon', 'epic', 'legendary', 'mythic'];
  var rarityFilter = null;
  var rarbarEl = document.getElementById('rarbar');

  /* Rarest first by default -- the interesting traits are the ones you rarely
     see, and alphabetical buried them. TIERS is ordered commonest-first, so its
     index reversed gives the rank; rate breaks ties inside a tier, name breaks
     ties inside that. Untiered traits sort last either way, so a missing rarity
     table degrades to alphabetical rather than to something arbitrary. */
  var sortRarest = true;

  function sortByRarity(list) {
    return list.slice().sort(function (a, b) {
      var ai = TIERS.indexOf(a.tier), bi = TIERS.indexOf(b.tier);
      if (ai < 0 || bi < 0) return ai === bi ? a.name.localeCompare(b.name) : (ai < 0 ? 1 : -1);
      if (ai !== bi)           return sortRarest ? bi - ai : ai - bi;
      if (a.rate !== b.rate)   return sortRarest ? a.rate - b.rate : b.rate - a.rate;
      return a.name.localeCompare(b.name);
    });
  }

  function buildRarBar() {
    rarbarEl.innerHTML = '';
    var list = TRAITS[active] || [];
    if (!list.length || !list[0].tier) return;    // no rarity data loaded
    var all = document.createElement('button');
    all.type = 'button'; all.textContent = 'All';
    all.setAttribute('aria-pressed', rarityFilter ? 'false' : 'true');
    all.addEventListener('click', function () { rarityFilter = null; buildGrid(); });
    rarbarEl.appendChild(all);
    TIERS.forEach(function (tier) {
      // Count within THIS category, so the number tells you what the filter will
      // actually show rather than how many exist collection-wide.
      var n = list.filter(function (t) { return t.tier === tier; }).length;
      if (!n) return;
      var b = document.createElement('button');
      b.type = 'button'; b.className = 't-' + tier;
      b.innerHTML = '<i></i>' + tier + ' <span class="c">' + n + '</span>';
      b.setAttribute('aria-pressed', rarityFilter === tier ? 'true' : 'false');
      b.addEventListener('click', function () {
        rarityFilter = (rarityFilter === tier) ? null : tier;
        buildGrid();
      });
      rarbarEl.appendChild(b);
    });
    var sort = document.createElement('button');
    sort.type = 'button'; sort.className = 'sort';
    sort.innerHTML = sortRarest ? 'Rarest first &#9650;' : 'Commonest first &#9660;';
    sort.title = 'Sort by ' + (sortRarest ? 'commonest' : 'rarest') + ' first';
    sort.addEventListener('click', function () { sortRarest = !sortRarest; buildGrid(); });
    rarbarEl.appendChild(sort);
  }

  function buildGrid() {
    var s = slotByKey(active), list = TRAITS[active] || [];
    buildRarBar();          // safe: the bar's handlers call back into buildGrid, not vice versa
    gridEl.innerHTML = '';
    // Every category gets None, including Background, Torso and Head. This is a
    // sandbox for inspecting layers -- being able to drop the torso and see what
    // sits behind it is the point, so nothing is mandatory.
    var none = document.createElement('button');
    none.className = 'cell none'; none.type = 'button'; none.title = 'Remove from canvas';
    none.setAttribute('aria-pressed', !sel[active] ? 'true' : 'false');
    none.innerHTML = '<img alt=""><span>None</span>';
    none.addEventListener('click', function () { choose(active, null); buildTabs(); paint(); buildGrid(); });
    gridEl.appendChild(none);
    /*
     * WHY SOME TILES ARE GREY, said once at the top rather than leaving the
     * reader to hover one and find out.
     *
     * IT USED TO QUOTE THE FIRST BLOCKED TILE'S OWN REASON, verbatim and
     * with no count: open the Torso tab with one committed torso among
     * forty free ones and it announced "Your only copy is in a saved
     * Fighter. Disassemble it to free this trait." That reads as a
     * statement about the trait you just picked, or about the build on the
     * canvas -- which is why it looked like a bug on a fresh page with a
     * random build of traits the player plainly had. It was describing a
     * tile they had not looked at.
     *
     * So: count them, and say which of the two things is true. Nothing
     * blocked, no banner. */
    var blockedCount = 0;
    var blockedWhy = null;
    var shown = 0;
    sortByRarity(list).forEach(function (t) {
      if (rarityFilter && t.tier !== rarityFilter) return;   // secondary filter
      shown++;
      var why = blockedReason(active, t.slug);
      var b = document.createElement('button');
      b.className = 'cell' + (why ? ' blocked' : '') + (t.tier ? ' t-' + t.tier : '');
      b.type = 'button';
      b.title = why || (t.name + (t.tier ? ' — ' + t.tier + ', ' + t.rate + '% drop'
              + (t.worn ? ' (' + t.worn + ' of the 226 original fighters)'
                        : ' (in no original fighter)') : ''));
      if (why) { b.disabled = true; blockedCount++; if (!blockedWhy) blockedWhy = why; }
      b.setAttribute('aria-pressed', sel[active] === t.slug ? 'true' : 'false');
      var i = document.createElement('img');
      i.loading = 'lazy'; i.alt = t.name; i.src = url(s.dir, t.slug, 250);
      var sp = document.createElement('span'); sp.textContent = t.name;
      b.appendChild(i); b.appendChild(sp);
      if (t.tier) {
        var r = document.createElement('span');
        r.className = 'rar';
        // In fighters mode the copy count matters more than the drop rate --
        // it is what decides whether you can build a second Fighter with it.
        var right = (typeof t.free === 'number')
          ? (t.free + (t.copies > 1 ? '/' + t.copies : '') + ' free')
          : t.rate + '%';
        r.innerHTML = '<i></i>' + t.tier + '<b>' + right + '</b>';
        b.appendChild(r);
      }
      b.addEventListener('click', function () {
        choose(active, t.slug); buildTabs(); paint(); buildGrid();
      });
      gridEl.appendChild(b);
    });
    if (rarityFilter && !shown) {
      var none2 = document.createElement('p');
      none2.className = 'conflict';
      none2.textContent = 'No ' + rarityFilter + ' traits in ' + s.label + '.';
      gridEl.appendChild(none2);
    }
    if (blockedCount) {
      var n = document.createElement('p');
      n.className = 'conflict';
      /*
       * EVERYTHING BLOCKED: quote the reason. It is true of the whole tab,
       * there is nothing to pick, and the reason is the only useful thing
       * to say -- this is the case the banner was written for, and it is
       * usually a conflict ("no head to sit on") rather than ownership.
       *
       * SOME BLOCKED: a COUNT, and no cause. Quoting one tile's reason was
       * the bug: one committed torso among forty free ones announced "Your
       * only copy is in a saved Fighter", which reads as a statement about
       * the trait you are wearing. And a cause cannot be generalised
       * anyway -- blockedReason() returns ownership, head/headgear
       * conflicts and arms/weapon exclusivity, so "already in saved
       * Fighters" would simply be wrong on the Headgear tab. The specific
       * reason stays on each greyed tile's own tooltip, which is where
       * someone asking about a particular one looks.
       */
      n.textContent = (blockedCount >= shown && blockedWhy)
        ? blockedWhy
        : blockedCount + ' of ' + shown + ' unavailable with this build. Hover one to see why.';
      gridEl.insertBefore(n, gridEl.firstChild);
    }
  }

  /* ---- shuffle ---- */
  /* Weighted by drop rate, so Randomize actually demonstrates the rarity curve
     instead of showing a mythic as often as a common. Falls back to a flat pick
     when no rarity data is loaded. */
  /* Only what is actually placeable. In fighters mode a trait whose copies are
     all committed to saved Fighters must never be drawn -- Randomize used to
     put them on the canvas at load, which looked like a build the player could
     save and the server would then refuse. Copies already placed in this build
     count against the total, so a single copy cannot fill two slots. */
  function placeable(k) {
    return (TRAITS[k] || []).filter(function (t) {
      if (typeof t.free !== 'number') return true;      // sandbox: unrestricted
      var used = 0;
      SLOTS.forEach(function (s) { if (sel[s.key] === t.slug) used++; });
      return (t.free - used) > 0;
    });
  }

  function pick(k) {
    var l = placeable(k);
    if (!l.length) return null;
    var total = 0, i;
    for (i = 0; i < l.length; i++) total += (l[i].rate || 0);
    if (total <= 0) return l[Math.floor(Math.random()*l.length)].slug;
    var r = Math.random() * total;
    for (i = 0; i < l.length; i++) { r -= (l[i].rate || 0); if (r <= 0) return l[i].slug; }
    return l[l.length-1].slug;
  }
  /*
   * HOW OFTEN A SLOT IS ACTUALLY FILLED, measured across the 226 minted
   * Fighters rather than guessed. The guessed numbers this replaces had every
   * optional slot at 45%, which dressed each shuffle in one of everything --
   * real Fighters are much sparer than that. Weapons in particular appear in
   * only a quarter of them.
   *
   * Background, Torso and Head are always filled and are not listed. On chain
   * Torso and Head are 97.8% and Background 66.8%, but all three are the body
   * of the character here, and a shuffle that hands you a headless torso on no
   * background is not a useful starting point.
   */
  var FILL = { arms: 0.296, headgear: 0.447, companion: 0.177, effects1: 0.522,
  // Effects 2 is CONDITIONAL on Effects 1, so this is 13.3/52.2 rather than the
  // 13.3% it works out to overall. Using the flat figure here would multiply by
  // the Effects 1 roll and land at 7%.
               effects2: 0.255 };
  var WEAPON_FILL = 0.248;

  /* The other half of a two-part weapon, or null. Derived from the suffix the
     halves are named with -- "-1" for the three Maxingo delivered split, "-sash"
     for the scythe and skull krusher -- so a new split weapon following either
     convention pairs up without code changes. */
  function weaponPartner(slug, intoKey) {
    var tries = [];
    ['-1', '-sash'].forEach(function (suf) {
      tries.push(slug.slice(-suf.length) === suf ? slug.slice(0, -suf.length) : slug + suf);
    });
    var list = TRAITS[intoKey] || [];
    for (var i = 0; i < list.length; i++)
      if (tries.indexOf(list[i].slug) !== -1) return list[i].slug;
    return null;
  }

  function randomize(all) {
    sel = {};
    hidden = {};   // a fresh shuffle starts fully visible
    SLOTS.forEach(function (s) {
      if (s.key === 'weapon' || s.key === 'weaponBack') return;   // handled together below
      if (!s.optional) { var v = pick(s.key); if (v) sel[s.key] = v; return; }
      // Effects 2 never appears without Effects 1 in the collection -- not once
      // in 226 -- so it is a second effect on top of a first, not a slot of its own.
      if (s.key === 'effects2' && !all && !sel.effects1) return;
      if (all || Math.random() < (FILL[s.key] || 0.3)) { var x = pick(s.key); if (x) sel[s.key] = x; }
    });
    /*
     * ONE weapon, from both slots' pools together. Rolling each slot separately
     * gave a Fighter a front weapon and an unrelated back weapon at the same
     * time, and skipping the back slot entirely -- the old behaviour -- meant
     * the seven back-only weapons never turned up at all.
     */
    if (all || Math.random() < WEAPON_FILL) {
      var pool = ['weapon', 'weaponBack'][Math.random() < 0.5 ? 0 : 1];
      // Arms repose the torso's arms, so the weapons that rely on them are out
      // of the running once arms are on rather than picked and then discarded.
      var cands = placeable(pool).filter(function (t) {
        return !armsWeaponClash(sel.arms, t.slug);
      });
      if (cands.length) {
        var total = 0, i;
        for (i = 0; i < cands.length; i++) total += (cands[i].rate || 1);
        var r = Math.random() * total, chosen = cands[cands.length - 1].slug;
        for (i = 0; i < cands.length; i++) { r -= (cands[i].rate || 1); if (r <= 0) { chosen = cands[i].slug; break; } }
        sel[pool] = chosen;
        // Couplings first -- a sash must never be rolled on its own, and the axe
        // brings the morning star unless arms have ruled it out.
        applyCouple(pool, chosen);
        var otherKey = pool === 'weapon' ? 'weaponBack' : 'weapon';
        if (!sel[otherKey]) {
          var mate = weaponPartner(chosen, otherKey);
          if (mate) sel[otherKey] = mate;   // the "-1" halves Maxingo delivered split
        }
      }
    }
    dropConflicts();
    buildTabs(); paint(); buildGrid();
  }

  /* ---- share a build in the url, so a combination can be sent to someone ---- */
  function writeHash() {
    var parts = [];
    SLOTS.forEach(function (s) { if (sel[s.key]) parts.push(s.key + '=' + sel[s.key]); });
    // A rearranged stack travels in the link too, so a finding can be sent as a
    // url rather than described in prose.
    if (customOrder) parts.push('order=' + customOrder.join(','));
    var hid = Object.keys(hidden).filter(function (k) { return hidden[k]; });
    if (hid.length) parts.push('hide=' + hid.join(','));
    history.replaceState(null, '', parts.length ? '#' + parts.join('&') : location.pathname);
  }
  function readHash() {
    var h = location.hash.replace(/^#/, '');
    if (!h) return false;
    var got = false;
    h.split('&').forEach(function (p) {
      var kv = p.split('=');
      if (kv[0] === 'order' && kv[1]) {
        // Ignored off the sandbox: a link carrying a rearranged stack would
        // otherwise reintroduce exactly the divergence dragging was disabled
        // to prevent.
        if (ALLOW_REORDER) { customOrder = kv[1].split(','); got = true; }
        return;
      }
      if (kv[0] === 'hide' && kv[1]) {
        kv[1].split(',').forEach(function (k) { if (slotByKey(k)) hidden[k] = true; });
        got = true; return;
      }
      var s = slotByKey(kv[0]);
      if (!s || !kv[1]) return;
      var list = TRAITS[kv[0]] || [];
      for (var i=0;i<list.length;i++) if (list[i].slug === kv[1]) { sel[kv[0]] = kv[1]; got = true; }
    });
    dropConflicts();   // links shared before the rule existed still open cleanly
    return got;
  }

  document.getElementById('rand').addEventListener('click', function () { randomize(false); });
  document.getElementById('randFull').addEventListener('click', function () { randomize(true); });
  if (ALLOW_REORDER) document.getElementById('resetOrder').addEventListener('click', function () {
    customOrder = null; paint();
  });
  document.getElementById('clear').addEventListener('click', function () {
    sel = {}; hidden = {}; buildTabs(); paint(); buildGrid();
  });
  document.getElementById('share').addEventListener('click', function () {
    var btn = this, was = btn.textContent;
    writeHash();
    var done = function () { btn.textContent = 'Link copied'; setTimeout(function(){ btn.textContent = was; }, 1600); };
    if (navigator.clipboard) navigator.clipboard.writeText(location.href).then(done, done); else done();
  });

  <?php if ($dhca_can_download): ?>
  /*
   * DOWNLOAD THE BUILD ON THE CANVAS, not a saved row -- most of the time
   * there is no saved row, and the button next to it shares the canvas too.
   *
   * location.assign rather than fetch+blob: the response carries
   * Content-Disposition: attachment, so the browser saves it and never
   * navigates, and the canvas the player spent ten minutes on stays exactly
   * where it is. A blob would also mean holding a 700KB PNG in memory to
   * achieve the same thing.
   *
   * The server re-checks that every trait is one this player owns, so this
   * is a convenience, not the gate.
   */
  /* Mirrors DHCF_REQUIRED, exactly as dhcfighters.php's save button does. The
     server is the authority -- dhc-download.php refuses an incomplete build,
     because otherwise ?build={"head":"x"} is a way to walk the trait art out
     one clean 1000px layer at a time -- and this exists so the button says
     what is missing instead of navigating into a refusal. */
  var DL_REQUIRED = <?php echo json_encode(DHCF_REQUIRED); ?>;

  document.getElementById('getpng').addEventListener('click', function () {
    var btn = this, was = btn.textContent;
    var missing = DL_REQUIRED.filter(function (k) { return !sel[k]; });
    if (missing.length) {
      btn.textContent = 'Needs a ' + missing.join(', ');
      setTimeout(function () { btn.textContent = was; }, 2200);
      return;
    }
    btn.textContent = 'Building PNG\u2026';
    /* The wait is the render, ~125ms cold and cached after that, but the
       button should not look stuck if the server is slow. */
    setTimeout(function () { btn.textContent = was; }, 2500);
    location.assign('dhc-download.php?build=' + encodeURIComponent(JSON.stringify(sel)));
  });
  <?php endif; ?>

  buildTabs();
  var PRELOAD = <?php echo json_encode($dhca_preload); ?>;
  if (PRELOAD) {
    // Editing: the saved Fighter IS the starting point. A share link in the
    // URL does not override it -- you asked for this Fighter by id.
    loadTraits(PRELOAD);
  } else if (!readHash()) {
    randomize(false);
  } else {
    buildTabs(); paint();
  }

  /* The one thing the outside world can ask for: what is currently on the
     canvas. Returned as a copy so a caller cannot mutate the live selection,
     and read from `sel` rather than the DOM so a save stores exactly what was
     drawn. */
  /**
   * Anything in the current build that cannot legally be placed, as
   * [{slot, slug, why}]. Runs the SAME blockedReason() the greyed cells use,
   * so the Save button and the picker can never disagree about what is
   * allowed -- and the server re-checks regardless.
   */
  window.DHC_SELECTION_ISSUES = function () {
    var out = [];
    SLOTS.forEach(function (s) {
      if (!sel[s.key]) return;
      var why = blockedReason(s.key, sel[s.key]);
      if (why) out.push({ slot: s.key, slug: sel[s.key], why: why });
    });
    return out;
  };

  /**
   * Load a saved Fighter onto the canvas.
   *
   * Used by the EDIT preload. It used to also back "click a Fighter to view
   * it on the canvas", where the Save button refusing was correct because
   * you were looking rather than rebuilding -- that is gone: clicking a
   * Fighter now navigates to ?edit= and the server frees its own traits
   * back to it first. A caller that loads a build WITHOUT doing that gets a
   * canvas the Save button will refuse, which is no longer a state the
   * interface can reach on purpose.
   *
   * Unknown slugs are skipped rather than trusted, so a Fighter naming art the
   * player no longer holds loads the parts that still exist instead of
   * breaking.
   */
  /* A function DECLARATION, not an expression assigned to window: the init
     below runs before that assignment would have happened, and preloading an
     edit needs exactly this. */
  function loadTraits(traits) {
    if (!traits) return;
    sel = {};
    hidden = {};
    customOrder = null;
    SLOTS.forEach(function (s) {
      var slug = traits[s.key];
      if (slug && traitBySlug(s.key, slug)) sel[s.key] = slug;
    });
    buildTabs(); paint(); buildGrid();
  }

  window.DHC_LOAD = loadTraits;

  window.DHC_SELECTION = function () {
    var out = {};
    SLOTS.forEach(function (s) { if (sel[s.key]) out[s.key] = sel[s.key]; });
    return out;
  };
  buildGrid();
})();
</script>
