<?php
/*
 * polish-dhc.php — the DHC pages' half of the gradient layer.
 *
 * WHY THESE PAGES NEEDED THEIR OWN. Same reason missions.php did: every
 * DHC surface is declared in an INLINE <style> block, which is later in
 * the document than any <link>, so dist/polish.css can never outrank it.
 * This is included immediately after each of those blocks.
 *
 * AND ONE OF THEM WAS NOT A SURFACE AT ALL. .dhcf-panel had a border and
 * no background, so it was a rectangle drawn on the page rather than a
 * panel sitting on it. There was nothing for a gradient to light. It
 * gets the platform's panel colour here, which is the colour its own
 * token already resolves to.
 *
 * THE TOKENS LINE UP EXACTLY, which is why this is short: the DHC pages
 * call #07111d --ink, #0a1929 --panel, #0d1e2e --panel2 and #1b3346
 * --line. Those are the platform's page, panel, field and hairline. So
 * every rule below reads the token and the platform rule it mirrors
 * stays true -- including that --panel2 is a FIELD and stays flat.
 *
 * HOW TO ROLL IT BACK. Delete the include lines. ?polish=0 turns it off
 * without one, the same flag header.php and missions-polish.php read.
 */
if (isset($_GET['polish']) && $_GET['polish'] === '0') return;
if (defined('DHC_POLISH')) return;
define('DHC_POLISH', 1);
?>
<style>
/* ---- Panels -------------------------------------------------------- */
/* Each keeps its own token, so a page that retunes --panel (the Arena's
   battle board does) is retuned here too rather than pinned to a hex. */
.dhcg-card,
.dhcf-card,
.dhcf-stat,
.arena-wrap .a-card,
.arena-wrap .a-panel,
.arena-wrap .a-stat,
.arena-wrap .a-foe,
.arena-wrap .panel,
.arena-wrap .fc-box,
.arena-wrap .logbox,
.arena-wrap .a-feed { background: var(--msp-lift, none), var(--panel, #0a1929); }

/* IT HAD A BORDER AND NO FILL. A bordered rectangle with the page
   showing through is not a panel, and there was nothing here for the
   platform layer to light even if it could have reached it. */
.dhcf-panel { background: var(--msp-lift, none), var(--panel, #0a1929); }

/*
 * THE ART WELLS AND THE BOARD STAY FLAT. .dhcg-art, .dhcf-card .art and
 * .arena-wrap .boardwrap are --panel2, which is the platform's field
 * colour: holes cut INTO a panel rather than surfaces on one. Lighting a
 * recess from above is what makes a gradient pass look cheap.
 */

/* ---- Controls ------------------------------------------------------ */
/* Outline buttons on a panel that now has a gradient read as holes
   unless they carry a faint fill of their own. */
.dhcf-pager button,
.arena-wrap .a-pager button,
.arena-wrap .tok { background: var(--msp-ghost, none), var(--panel, #0a1929); }
.dhcf-pager button:hover,
.arena-wrap .a-pager button:hover { background: var(--msp-ghost, none), rgba(0,200,160,0.12); }
/*
 * THE ARENA'S TWO BUTTONS, AND I HAD THEM BACKWARDS.
 *
 * `.btn` is the QUIET one -- var(--panel2), the field colour, with a
 * hairline border. The X share link is one of these. I read it as the
 * primary and painted it brand green, so a share button that is black
 * everywhere else on the platform was green only here.
 *
 * `.btn.go` is the primary, and its colour is var(--blood) -- which the
 * Arena retunes per surface: teal in the lobby, #e0466b inside
 * #arenaBattle. "Back to the Arena" is one of these, so it is red. My
 * :active rule pinned #00a882, which made it flip from red to green on
 * press. Both are fixed by the rule I set myself and then broke here:
 * keep the colour the page chose and add layers ON TOP of it.
 */
/*
 * ---------------------------------------------------------------------
 * background-image, NOT the background SHORTHAND. The rule above, kept.
 * ---------------------------------------------------------------------
 * REPORTED: "When clicking the enter the arena button, the button turns
 * solid green instead of changing color while maintaining font
 * readability."
 *
 * The shorthand sets background-COLOR as well as the layers, so naming
 * var(--blood) here did not keep the colour the page chose -- it
 * replaced it. The lobby's primary is deliberately a TRANSLUCENT wash,
 * `rgba(0,200,160,.12)` with its text in the same green, and
 * `.arena-wrap .btn.go:active` matches at the same specificity as the
 * rule that sets that wash while landing later in the cascade. So a
 * press swapped the translucent fill for a SOLID #00c8a0 and left the
 * text at #00c8a0: green on green, unreadable for exactly as long as a
 * finger was down.
 *
 * Only the layer is set now, so background-color is never touched and
 * every surface keeps whatever it chose -- the lobby's wash, the teal
 * primary, the #e0466b inside #arenaBattle. This is what the paragraph
 * above always said this file does, and the shorthand was the one thing
 * stopping it being true.
 */
.arena-wrap .btn { background-image: var(--msp-ghost, none); }
/* Hover is the page's own: it moves the border and the text to --ochre
   and deliberately leaves the fill alone, so nothing is overridden. */
.arena-wrap .btn.go { background-image: var(--msp-fill, none); }
.arena-wrap .btn.go:hover { background-image: var(--msp-fill, none); }
.arena-wrap .btn.go:active { background-image: var(--msp-fill-in, none); }
</style>
