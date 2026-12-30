<?php
/**
 * dhc-nav.php — the strip that ties the three DHC pages together.
 *
 * Build a Fighter, look at what everyone has built, fight with it. Those are
 * one activity, and they were three pages you had to find: the Collection was
 * not in the platform nav at all, and getting from the Arena back to the
 * assembler meant opening a menu or knowing a link was buried in a paragraph.
 *
 * ONE FILE, INCLUDED ON EVERY DHC PAGE, so the strip cannot drift into four
 * slightly different strips. Set $dhcnav_at before including:
 *
 *     $dhcnav_at = 'fighters' | 'collection' | 'mint' | 'arena' | 'bosses'
 *                | 'tournament' | 'rivalries' | 'siege' | 'portal' | 'sandbox';
 *     include 'dhc-nav.php';
 *
 * SIGNED OUT, ONE OF THE THREE IS A TRAP. The Arena and the Collection are
 * public; dhcfighters.php still includes skulliance.php, which redirects an
 * anonymous visitor to error.php. Linking a guest straight into that is the
 * exact wall the public Arena removed, so for a guest that one points at the
 * sign-in page and says why. Set $dhcnav_guest = true on any page a guest can
 * reach -- the flag on each item below is what decides, not the caller, so
 * opening another page to the public is one 1 changed to a 0 here.
 *
 * Relative hrefs, never absolute: the login cookie is host-only, so an
 * absolute www link can hop hosts and silently sign the player out.
 */
$dhcnav_at    = isset($dhcnav_at) ? $dhcnav_at : '';
$dhcnav_guest = !empty($dhcnav_guest);

/*
 * [href, label, hint, gated, mobile_only]
 *
 * THE FIFTH FIELD IS WHY THIS IS NOT A FLAT LIST. "Where traits drop"
 * is a column of dhcfighters.php, so on a desktop it is already on screen and
 * a link to it would be clutter. On a phone that page stacks and the list
 * sits below the assembler, the canvas, the draw order and twenty roster
 * cards -- and "what can I still pull today" is the single most-repeated
 * question a trait hunter has, several times a day. So the shortcut exists
 * only where the scrolling does.
 *
 * It is an ANCHOR into that page, not a page of its own: a second URL, a
 * second menu entry and a second copy of the panel's markup, all to show a
 * list that is already rendered, is a worse trade than a hash.
 *
 * Label is the noun and the hint is the verb, like every other entry here --
 * Fighters/build, Collection/browse, Arena/fight. Hence Games/review rather
 * than "Status", which is neither.
 */
$dhcnav_items = array(
	'fighters'   => array('dhcfighters.php', 'Fighters',   'build',  1, 0),
	'status'     => array('dhcfighters.php#drops', 'Games', 'review', 1, 1),
	'collection' => array('dhcgallery.php',  'Collection', 'browse', 0, 0),
	/*
	 * AFTER COLLECTION, BECAUSE THAT IS THE ORDER IT HAPPENS IN: you build
	 * one, you look at what you have, you decide one of them is worth
	 * keeping for good. It sits with Fighters and Collection -- the "what is
	 * mine" half of the strip -- rather than with the places you fight.
	 *
	 * THE LABEL DOES NOT SAY CARDANO, and that is deliberate rather than
	 * squeamish. This strip renders on the Collection, the Arena, Rivalries
	 * and the Siege, all of which a signed-out stranger can reach, and the
	 * platform's standing rule is to keep crypto wording off public pages --
	 * the funnel is meant to show art first and chain second. The mint page
	 * itself says Cardano in its first sentence, where the only people
	 * reading are signed in and have chosen to be there.
	 *
	 * `own` is the verb, and it is the honest one: minting is not a feature
	 * you use, it is how a Fighter stops being a row in our database. It is
	 * gated, because a guest has nothing to mint.
	 */
	'mint'       => array('dhcmint.php',     'Mint',       'own',    1, 0),
	'arena'      => array('dhcarena.php',    'Arena',      'fight',  0, 0),
	/* NEXT TO THE ARENA, because it is the Arena: dhcbosses.php is the same
	   file with $DHC_MODE set, and what a player is choosing between here is
	   who they are fighting, not which game they are opening. It replaced a
	   pointer panel in the Arena's setup column -- a whole panel spent on one
	   link, in the column where the Crew is picked. A tab is what it was. */
	'bosses'     => array('dhcbosses.php',   'Bosses',     'battle', 0, 0),
	/*
	 * THE TENTH CHIP, AND THE NOTE ABOVE SAYS THE ANSWER TO GROWTH IS
	 * FEWER ENTRIES. This one is taken anyway because of what it is:
	 * a player in a bracket has a match with a deadline on it, and the
	 * route back to it was a Discord DM. Everything else on this strip
	 * is somewhere you choose to go; this is somewhere you are expected.
	 *
	 * Next to Arena and Bosses because it is the third answer to "who
	 * am I fighting", and gated because a guest has no Crew to enter
	 * with -- the sign-in redirect the flag produces is the honest
	 * destination.
	 */
	'tournament' => array('dhcarena-tournament.php', 'Tournament', 'compete', 1, 0),
	/* Public, like the Arena and the Collection: it is a picture of what the
	   Arena has been doing, and every name and avatar on it is already on a
	   leaderboard. Label is the noun and hint the verb, like the rest. */
	'rivalries'  => array('rivalries.php',   'Rivalries',  'watch',  0, 0),
	/* NEXT TO RIVALRIES, because they are the same kind of object: one is
	   players against each other and one is everyone against the same crew,
	   and both are pictures rather than places to play. That is also why
	   neither is in header.php's Play list -- see the note there.
	   The hint is `track` and not a second `watch`: you come back to this
	   one across the week as the bars come down, which is a different
	   relationship than watching a feud. */
	'siege'      => array('siege.php',       'Siege',      'track',  0, 0),
	/* AFTER THE PLACES YOU FIGHT AND BEFORE THE ONES YOU WATCH would be
	   tidier, but it goes here because of what it does to a trait pile
	   rather than what it does to a Fighter: you come to it with the
	   leftovers of everything above. Hint is `gamble`, which is the only
	   honest word for it -- nothing about the Portal is a safe trade and
	   the tab should not imply otherwise. */
	'portal'     => array('dhcportal.php',   'Portal',     'gamble', 0, 0),
	'sandbox'    => array('dhcsandbox.php',  'Sandbox',    'experiment', 0, 0),
);
?>
<style>
/* Scoped to its own class and written with fallbacks, because it lands on three
   pages that each declare their own --ochre. */
.dhcnav{display:flex;gap:6px;margin:0 0 14px;flex-wrap:nowrap;overflow-x:auto;
  -webkit-overflow-scrolling:touch;scrollbar-width:none}
.dhcnav::-webkit-scrollbar{display:none}
/* Desktop never shows the Games shortcut: the list it jumps to is already a
   column of the page it jumps into. */
.dhcnav a.only-mobile{display:none}
@media (max-width:700px){
  /* WRAPPED, NOT A SIDEWAYS SCROLLER. The chips do not fit a phone in one
     row, and a horizontal scroller hides whichever ones overflow behind a
     gesture nobody is told about -- the same trap the trait grid had.
     Wrapping costs a row and shows all of them. The strip sits below the
     navbar in normal flow, so nothing here can reach the burger.

     It was five chips when this was written and is ten now (eleven on a
     phone, where Games appears), which is three or four rows on a narrow
     one. Still every chip visible, which is the property that matters; if
     it grows again the answer is fewer entries, not a scroller. */
  .dhcnav{flex-wrap:wrap;overflow-x:visible}
  .dhcnav a{flex:1 1 auto;align-items:center}
  .dhcnav a.only-mobile{display:flex}
}
.dhcnav a{flex:0 0 auto;display:flex;flex-direction:column;gap:1px;
  border:1px solid var(--line,#1b2836);border-radius:3px;padding:6px 14px;
  text-decoration:none;color:var(--bone,#c9d6e2);background:var(--panel2,#0d1826);
  line-height:1.25;transition:border-color .15s,color .15s}
.dhcnav a b{font-size:12px;font-weight:600;letter-spacing:.02em;white-space:nowrap}
.dhcnav a span{font-size:9px;letter-spacing:.12em;text-transform:uppercase;opacity:.5;
  white-space:nowrap}
.dhcnav a:hover{border-color:var(--ochre,#00c8a0);color:var(--ochre,#00c8a0)}
/* The page you are on is stated, not merely highlighted -- on a strip this
   small a colour change alone reads as a hover that got stuck. */
.dhcnav a.on{border-color:var(--ochre,#00c8a0);color:var(--ochre,#00c8a0);
  background:rgba(0,200,160,.08);cursor:default}
.dhcnav a.on span{opacity:.75}
.dhcnav a.locked{opacity:.62}
.dhcnav a.locked span{color:var(--ochre,#00c8a0);opacity:.8}
/*
 * THE BURGER COMES DOWN TO THE STRIP, ON DHC PAGES ONLY.
 *
 * #burger-icon is position:fixed at top: env(safe-area-inset-top), so it
 * sits at the very top of the safe area. This strip is the first thing
 * inside a page wrapper that pads itself -- .dhcf-wrap, .dhcg-wrap,
 * .dhcs-wrap and .riv-wrap are all 14px -- so the strip starts 14px lower
 * and the burger floated above its centre.
 *
 * THIS IS WHAT THE OLD 15px BODY SHAVE WAS REALLY FOR. flexbox.css used to
 * pay `env(safe-area-inset-top) - 15px` on body in standalone, which pulled
 * ALL page content up by about this gutter and made the burger line up here
 * by accident -- at the cost of putting every page's first element under
 * the status bar. The shave is gone; this is the same correction applied to
 * the one element that actually needed moving.
 *
 * SCOPED BY INCLUSION. dhc-nav.php is only pulled in by the pages that
 * carry this strip, so the rule reaches those and nothing else. Realms and
 * Missions keep the burger at the inset, where it lines up with their 39px
 * sticky bars.
 *
 * 14px AND NOT A PER-PAGE VALUE: four of the five wrappers are 14, the
 * Arena is 12, and chasing the last two pixels with a selector per page is
 * exactly the whack-a-mole that produced the 15.
 */
@media (max-width:700px){
  #burger-menu #burger-icon{ top: calc(env(safe-area-inset-top, 0px) + 14px); }
}
@media (max-width:420px){
  .dhcnav a{padding:5px 11px}
  .dhcnav a b{font-size:11.5px}
}
</style>
<nav class="dhcnav" aria-label="DHC Fighters, Collection and Arena">
<?php foreach ($dhcnav_items as $key => $it):
	/* Hidden with CSS rather than skipped in PHP: one menu, one markup, and
	   no server-side guess about what device is asking. */
	list($href, $label, $hint, $gated, $mobile) = $it;
	$here   = ($key === $dhcnav_at);
	$locked = ($dhcnav_guest && $gated && !$here);
	$to     = $locked ? 'index.php' : $href;

	/*
	 * AN ANCHOR INTO THE PAGE YOU ARE ALREADY ON MUST BE JUST THE HASH.
	 *
	 * "dhcfighters.php#drops" only jumps in place when everything before the
	 * "#" matches the current URL EXACTLY. It does not while editing
	 * (?edit=12), and any mismatch makes it a navigation instead -- which
	 * reloads the assembler, the trait index, the roster art and two
	 * leaderboards to reach a list already rendered further down the same
	 * document. In the installed PWA that reload was reported as never
	 * finishing at all.
	 *
	 * Derived rather than special-cased on 'status': any future item that
	 * points a fragment at its own page gets the same treatment, and nothing
	 * has to remember to add it.
	 */
	$hash = strpos($href, '#');
	if (!$locked && $hash !== false
	    && isset($dhcnav_items[$dhcnav_at])
	    && $dhcnav_items[$dhcnav_at][0] === substr($href, 0, $hash)) {
		$to = substr($href, $hash);
	}
	$cls    = trim(($here ? 'on' : ($locked ? 'locked' : '')) . ($mobile ? ' only-mobile' : ''));
	$title  = $locked
		? $label.' — sign in to '.$hint
		: ($here ? 'You are here' : $label.' — '.$hint);
?>
  <a href="<?php echo $here ? '#' : htmlspecialchars($to); ?>"<?php
	echo $cls ? ' class="'.$cls.'"' : '';
	echo $here ? ' aria-current="page"' : '';
	?> title="<?php echo htmlspecialchars($title); ?>"><b><?php echo $label; ?></b><span><?php
	echo $locked ? 'sign in' : $hint; ?></span></a>
<?php endforeach; ?>
</nav>
<?php
/*
 * THE POLL, UNDER THE STRIP.
 *
 * Here because this is the one file every DHC page already includes exactly
 * once -- the same reason the strip itself lives in one file. On the pages
 * whose nav sits INSIDE the banner frame it would be drawn over the artwork,
 * so dhc-hero.php sets $dhcnav_in_hero and renders it after closing the frame
 * instead. dhc_poll_panel() is idempotent either way.
 *
 * It renders nothing at all unless a poll is open and this person has not
 * answered it.
 */
if (empty($dhcnav_in_hero) && isset($conn) && !$dhcnav_guest) {
	require_once __DIR__ . '/dhc-poll.php';
	dhc_poll_panel($conn, (int) ($_SESSION['userData']['user_id'] ?? 0));
}
?>
