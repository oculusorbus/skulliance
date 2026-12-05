<?php
/*
 * dhcportal-ui.php — the board, the tray and the reveal.
 *
 * SPLIT OUT OF dhcportal.php because the page is markup and this is
 * behaviour, and the page was already long enough that the two were
 * getting read as one thing.
 *
 * THE PIECES ARE ROW-ALIGNED, which is what makes the board drawable
 * with no packing logic at all: a common is a quarter row, an uncommon
 * half, an epic a whole row, a legendary two, a mythic the board. They
 * stack. There is no Tetris here and there must never be.
 */
?>
<style>
<?php /* THE PALETTE COMES FROM dhcf_tier_colours(), not from this file.
         The first version picked these by eye off the launchpad's section
         accents and came out with epic, legendary and mythic rotated --
         legendary is the orange one and mythic is the pink one, which the
         drop modal and the gallery have both known all along. */ ?>
/* --dhcp-read sits between ink and dim: the readout is the page's most
   important line and dim was too quiet for it, but it is still a
   sentence and not a heading. */
.dhcp { --dhcp-ink:#e8eaed; --dhcp-dim:#7a9eb0; --dhcp-read:#c3d2dd; --dhcp-line:#1b3346;
<?php foreach (dhcf_tier_colours() as $dhcp_t => $dhcp_c): ?>
  --dhcp-<?php echo $dhcp_t; ?>:<?php echo $dhcp_c; ?>;
<?php endforeach; ?>
  color: var(--dhcp-ink); }
.dhcp-head h2 { margin: 0 0 6px; text-align: left; }
.dhcp-head p { margin: 0 0 18px; max-width: 70ch; color: var(--dhcp-dim);
  font-size: .9rem; line-height: 1.5; text-align: left; }
.dhcp-note { color: var(--dhcp-dim); font-size: .88rem; text-align: left; }
/* ON THE BANNER, and matching what the Arena and Fighters do there rather
   than what this page does on its own: 11.5px at 1.6 with no measure cap.
   .9rem over a 70ch column beside an 11.5px full-width one reads as a
   different typeface even though both are JetBrains Mono -- which is what
   it was reported as. This file is included after dhc-hero.php, so its own
   .dhcp-head p would otherwise win on order; the values are restated here
   rather than left to the partial's default for that reason.

   --dhcp-dim is also not read over a drawing however good the scrim is,
   and the 18px gap under the paragraph is one the banner's padding already
   provides. All of it scoped to .dhc-hero, so the page reads exactly as it
   did anywhere this heading is not standing on artwork. */
.dhc-hero .dhcp-head p { font-size: 11.5px; line-height: 1.6; max-width: none;
  color: #e8eaed; opacity: .88; margin-bottom: 0; }
.dhcp-warn { margin: 0 0 14px; padding: 9px 11px; font-size: .84rem; text-align: left;
  color: #ffd4d4; background-color: rgba(224,122,122,.1);
  background-image: var(--msp-lift-soft); border: 1px solid rgba(224,122,122,.35); }

/* ---- the rig: Portal, board, spares ---------------------------------- */
/*
 * THREE COLUMNS, and the areas are named so the phone can restack them
 * without the markup caring. On a phone it goes board, Portal, spares:
 * the board is what you came to look at, and the spares list is long
 * enough to bury everything under it if it went first.
 */
/*
 * RATIOS, NOT FIXED TRACKS. Two numbers were wrong before, in opposite
 * directions: a bare 1fr middle column in the platform's 1960px content
 * column gave a 4x4 board with 314px cells, and the 1500px cap that
 * fixed that left a few hundred pixels of dead page either side of the
 * rig.
 *
 * So the tracks are fr ratios inside a cap just under the column's own
 * width. Every track grows and shrinks together, there is nothing left
 * over to pool at the edges, and the board cannot run away again
 * because it only ever gets its share.
 *
 * BOTH ART PANELS ARE 2:3, because both source images are, so a track's
 * width sets its panel's height. That is the real ceiling on the middle
 * column: 1.26fr here puts the board panel near 780x1170, and widening
 * it further buys a taller picture than a screen has room for rather
 * than a better board. The spare width goes to the tray instead, where
 * more of it means more traits in view at once.
 *
 * minmax(0, ...) on each: without it a track floors at its min-content
 * width and the row overflows instead of shrinking.
 */
/*
 * start, NOT stretch -- and stretch was tried and was wrong. The spares
 * panel was ending 500px up the page with empty column under it, so I
 * stretched the tracks to share the board column's height. But a grid
 * row sizes to its items' CONTENT height, and the tray's content is 372
 * traits: seven across is 54 rows, about 4600px. The row grew to that,
 * the page grew with it and the portal column, centred in the track,
 * ended up halfway down it.
 *
 * The tray's height can't come from its contents or from its siblings.
 * It comes from the viewport -- see .dhcp-pick.
 */
.dhcp-rig { display: grid; gap: 20px; align-items: start;
  max-width: 1920px; margin-inline: auto;
  grid-template-columns: minmax(0,.78fr) minmax(0,1.26fr) minmax(0,1fr);
  grid-template-areas: "portal board pick"; }
.dhcp-chute { grid-area: portal; }
.dhcp-mid { grid-area: board; }
.dhcp-pick { grid-area: pick; }

/*
 * THE BOARD, ON THE OPERATOR.
 *
 * WHOLE PICTURE, NOT A CROP. The panel takes the art's own 2:3 and the
 * board is centred inside it, so the operator is seen entire -- head,
 * arms and all -- with the grid laid over the middle of it. The first
 * version cropped to a square and lost most of the figure.
 *
 * background-color FIRST and always: art deploys by FTP outside this
 * repo, so until operator.webp is on the server this is exactly the
 * panel that was here before -- dark ground, no broken frame, nothing
 * moved. The art is an improvement layered on, never a dependency.
 *
 * TOP-ALIGNED, AND THAT IS WHAT LETS THE ART BREATHE. The block sat
 * centred first, which put it across the middle of the figure and meant
 * the scrim had to be heavy from a quarter of the way down to
 * three-quarters -- most of the picture -- for sixteen tiles and four
 * labels to read. Dropping the block to the top confines everything
 * that needs contrast to the top third, so the scrim can fade out by
 * the middle and the lower two-thirds of the operator is seen at full
 * strength. The grid was muddying the art because it was sitting in the
 * middle of it.
 *
 * The scrim is therefore top-weighted and gone by 64%: enough behind
 * the status line and the rows, nothing over the rest.
 */
.dhcp-boardwrap { position: relative; border-radius: 4px; overflow: hidden;
  aspect-ratio: 1024 / 1536;
  display: flex; flex-direction: column; justify-content: flex-start;
  background-color: #071320;
  background-image: url(images/portal/operator.webp);
  background-size: contain; background-position: 50% 50%;
  background-repeat: no-repeat;
  box-shadow: inset 0 0 0 1px rgba(255,255,255,.05); }
.dhcp-boardwrap::before { content: ""; position: absolute; inset: 0;
  pointer-events: none;
  background: linear-gradient(180deg,
    rgba(7,19,32,.70) 0,
    rgba(7,19,32,.52) 30%,
    rgba(7,19,32,.14) 50%,
    rgba(7,19,32,0) 64%); }
.dhcp-board { position: relative; z-index: 1; display: flex;
  flex-direction: column-reverse; gap: 6px; padding: 16px; }
/* column-reverse: row one is the BOTTOM row, because a board fills up
   rather than down and the tier climbs with it. */
.dhcp-row { position: relative; display: grid; grid-template-columns: repeat(4, 1fr);
  gap: 6px; }
.dhcp-rowtag { position: absolute; left: 2px; top: -9px; z-index: 2;
  font-size: .52rem; letter-spacing: .12em; text-transform: uppercase;
  color: var(--dhcp-dim); opacity: .5; transition: opacity .2s, color .2s; }
.dhcp-row.lit .dhcp-rowtag { opacity: 1; color: var(--dhcp-uncommon); }
/*
 * AN EMPTY CELL IS A HAIRLINE, NOT A PANEL. At .5 the sixteen fills
 * stacked on top of the scrim and read as a dark slab laid over the
 * figure. A faint wash is enough to separate the cell from whatever is
 * behind it; the outline is what actually says "slot", so the fill
 * comes down and the outline goes up.
 */
.dhcp-cell { display: block; aspect-ratio: 1; border-radius: 3px;
  background: rgba(4,12,22,.16); box-shadow: inset 0 0 0 1px rgba(255,255,255,.15); }

/* The pieces float over the cells, sized in cell-widths. */
.dhcp-pieces { position: absolute; inset: 16px 16px 14px; z-index: 2; pointer-events: none; }
/*
 * TRANSLUCENT BEHIND A TRAIT, NOT SOLID -- and this is a correction.
 * The first version had no fill at all, on the reasoning that the art
 * is a robot in pieces being worked on and a solid panel behind every
 * trait covers the thing that makes the board look like a workbench.
 * That reasoning is right about an EMPTY cell and wrong about a filled
 * one: trait PNGs are transparent character parts, mostly dark, and
 * against a busy lit picture a placed trait was hard to make out. The
 * rarity ring said a slot was filled; it did not help you see what was
 * in it.
 *
 * So the plate is graded and partial. Enough to lift a dark part off
 * the art behind it, not enough to punch a hole in the picture -- and
 * only under pieces, so the fifteen empty cells still read as grid over
 * art rather than as a slab.
 *
 * contain, not cover: a part floating in its cell reads as a component.
 * cover crops it to a texture.
 */
.dhcp-piece { position: absolute; pointer-events: auto; cursor: pointer;
  border-radius: 3px; padding: 0; border: 0;
  background: linear-gradient(180deg, rgba(12,26,44,.62), rgba(4,12,22,.80));
  transition: transform .26s cubic-bezier(.2,.85,.3,1), opacity .2s linear; }
.dhcp-piece img { width: 100%; height: 100%; object-fit: contain; display: block;
  filter: drop-shadow(0 2px 6px rgba(0,0,0,.75)); }
.dhcp-piece::after { content: ""; position: absolute; inset: 0; pointer-events: none;
  box-shadow: inset 0 0 0 2px var(--c, var(--dhcp-common)); border-radius: 3px; }
.dhcp-piece:hover { transform: scale(1.04); z-index: 3; }

/*
 * THE READOUT IS THE PAGE. Everything else here is something to look
 * at; this line is the only place that says what you are about to get
 * for what you have loaded, and it was .82rem of dim blue-grey floating
 * on the page ground under the panel. It now reads like the answer it
 * is: its own surface, a full-size sentence, and the odds themselves
 * set in a filled pill so the one phrase that decides whether you pull
 * the lever is the loudest thing in the block.
 */
.dhcp-readout { margin-top: 12px; padding: 12px 14px;
  background-color: #0a1929; background-image: var(--msp-lift);
  border: 1px solid var(--dhcp-line); border-radius: 4px;
  font-size: .95rem; line-height: 1.55; color: var(--dhcp-read);
  text-align: left; min-height: 3.1em; }
.dhcp-status { position: relative; z-index: 1; padding: 14px 18px 0;
  font-size: .7rem; letter-spacing: .14em; text-transform: uppercase;
  color: var(--dhcp-read); text-align: left;
  text-shadow: 0 1px 3px rgba(4,12,22,.9); }
.dhcp-readout b { color: var(--dhcp-ink); font-weight: 600; }
/* Filled, not coloured text: coloured text on a dark ground is still
   just text, and this has to beat the sentence around it. Dark ink on
   the fill rather than light, so the pill is the bright object. */
.dhcp-readout .odds { display: inline-block; padding: 1px 10px; border-radius: 999px;
  font-weight: 600; letter-spacing: .03em; white-space: nowrap;
  color: #04121c; background: var(--dhcp-uncommon); }

/* ---- the Portal ----------------------------------------------------- */
.dhcp-chute { display: flex; flex-direction: column; align-items: center; gap: 12px; }
/*
 * THE MOUTH, WHOLE. 2:3, the art's own ratio, so the machinery around
 * the vortex and the flames beneath it are all in frame -- a square
 * crop threw most of the picture away and kept the swirl.
 *
 * Same FTP rule: the colour is the fallback and the art sits on top of
 * it, so a missing upload is a dark well rather than a hole. The canvas
 * draws over both.
 */
.dhcp-vortex { position: relative; width: 100%; aspect-ratio: 1024 / 1536;
  border-radius: 4px; overflow: hidden; background-color: #0a0410;
  background-image: url(images/portal/vortex.webp);
  background-size: contain; background-position: 50% 50%;
  background-repeat: no-repeat;
  box-shadow: inset 0 0 0 1px rgba(255,255,255,.06); }
.dhcp-vortex canvas { position: absolute; inset: 0; width: 100%; height: 100%; }
#dhcpGo { width: 100%; padding: 12px 14px; font: inherit; font-size: .95rem;
  letter-spacing: .08em; text-transform: uppercase; color: #04121c;
  background-color: var(--dhcp-uncommon); background-image: var(--msp-fill);
  border: 0; border-radius: 3px; cursor: pointer; box-shadow: 0 2px 0 rgba(0,0,0,.3); }
#dhcpGo:hover:not(:disabled) { background-color: #2ae0bd; }
#dhcpGo:active:not(:disabled) { background-image: var(--msp-fill-in);
  transform: translateY(2px); box-shadow: 0 0 0 rgba(0,0,0,.3); }
#dhcpGo:disabled { opacity: .4; cursor: default; box-shadow: none; }
#dhcpGo:focus-visible { outline: 2px solid #04121c; outline-offset: -4px; }
.dhcp-say { margin: 0; font-size: .78rem; color: var(--dhcp-dim); text-align: center;
  min-height: 1.2em; }

/* ---- your spares ---------------------------------------------------- */
/*
 * AS TALL AS THE SCREEN, AND IT FOLLOWS YOU. This is the one panel
 * whose contents have no natural end -- 372 traits and climbing -- so
 * it is the one panel that has to be told how tall to be, and the only
 * honest answer is the window. Capped at the viewport it is never the
 * thing that sets the page height, and sticky it stays beside the board
 * while you scroll instead of leaving the top of the page.
 *
 * dvh after vh: dvh is what a phone's retracting address bar actually
 * leaves, vh is the fallback for anything that does not know dvh.
 */
.dhcp-pick { display: flex; flex-direction: column;
  position: sticky; top: 14px;
  max-height: calc(100vh - 28px); max-height: calc(100dvh - 28px);
  background-color: #0a1929; background-image: var(--msp-lift);
  border: 1px solid var(--dhcp-line); border-radius: 4px; padding: 14px; }
.dhcp-pick h3 { margin: 0 0 10px; font-size: .74rem; letter-spacing: .14em;
  text-transform: uppercase; color: var(--dhcp-dim); text-align: left; }
/*
 * CATEGORY TABS, the way the assembler browses traits. The first build
 * dumped all eight categories into one grid, which is unusable past a
 * few dozen pieces -- and inventing a third way to browse the same
 * traits would be worse than either.
 */
.dhcp-tabs { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 8px; }
.dhcp-tabs button { padding: 5px 8px; font: inherit; font-size: .64rem;
  letter-spacing: .06em; text-transform: uppercase; cursor: pointer;
  color: var(--dhcp-dim); background: rgba(255,255,255,.04);
  border: 1px solid transparent; border-radius: 2px; }
.dhcp-tabs button[aria-selected="true"] { color: #04121c;
  background: var(--dhcp-uncommon); border-color: var(--dhcp-uncommon); }
.dhcp-tabs button .n { opacity: .6; margin-left: 4px; }
/* The rarity filter matters more here than anywhere else: "show me my
   commons" is the whole clear-out. */
.dhcp-rar { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 10px; }
.dhcp-rar button { width: 22px; height: 22px; padding: 0; cursor: pointer;
  border: 2px solid var(--c, var(--dhcp-common)); border-radius: 50%;
  background: transparent; }
.dhcp-rar button[aria-pressed="true"] { background: var(--c, var(--dhcp-common)); }
/*
 * THE TRAY TAKES WHATEVER THE PANEL HAS LEFT. It was a fixed 420px box
 * scrolling 372 traits nine-across while the column it sits in ran on
 * for another 500px, so the list was cramped and the page was empty in
 * the same place.
 *
 * min-height is load-bearing: a flex item's default is auto, which
 * floors it at content height and makes overflow-y do nothing. It has
 * to be a small number, not a comfortable one -- it is a floor on a box
 * that is being squeezed by the window, so anything generous here is
 * just the panel overflowing the screen on a short viewport.
 *
 * 72px chips: at 54 the grid fitted nine across and the art inside each
 * one was smaller than the count badge on it. Seven across reads.
 */
.dhcp-tray { display: grid; grid-template-columns: repeat(auto-fill, minmax(72px, 1fr));
  gap: 10px; flex: 1 1 auto; min-height: 120px; overflow-y: auto;
  align-content: start; padding-right: 6px; }
.dhcp-empty { margin: 8px 0 0; font-size: .78rem; color: var(--dhcp-dim); text-align: left; }
.dhcp-chip { position: relative; aspect-ratio: 1; cursor: pointer; padding: 0; border: 0;
  border-radius: 3px; background: rgba(255,255,255,.03);
  transition: transform .14s ease, opacity .2s linear; }
.dhcp-chip img { width: 100%; height: 100%; object-fit: contain; display: block; }
.dhcp-chip::after { content: ""; position: absolute; inset: 0;
  box-shadow: inset 0 0 0 2px var(--c, var(--dhcp-common)); border-radius: 3px; }
.dhcp-chip:hover { transform: translateY(-2px); }
/* The size a piece will take, so the trade is visible before it is made. */
.dhcp-chip .sz { position: absolute; left: 3px; bottom: 3px; z-index: 2;
  font-size: .5rem; letter-spacing: .06em; padding: 1px 4px; border-radius: 2px;
  background: rgba(4,12,22,.85); color: var(--c, var(--dhcp-common)); }

@media (max-width: 1400px) {
  /* Two columns before one: the Portal and the board belong together and
     the spares list is the thing that wants the full width to browse. */
  .dhcp-rig { grid-template-columns: minmax(0,.8fr) minmax(0,1.2fr);
    grid-template-areas: "portal board" "pick pick"; }
  /* Full-width band under the other two now, not a side column: there
     is nothing beside it to stay level with, so it stops sticking. The
     viewport cap stays -- that is what keeps 372 traits from setting
     the page height, which is a different job. */
  .dhcp-pick { position: static; }
}
@media (max-width: 720px) {
  /* BOARD FIRST. It is what the page is for, and the spares list is long
     enough to push everything else off the screen if it leads. */
  .dhcp-rig { grid-template-columns: minmax(0,1fr);
    grid-template-areas: "board" "portal" "pick"; }
  .dhcp-chute { max-width: 300px; margin: 0 auto; }
  /* Shorter than the window on a phone, so the page can still be
     scrolled past the spares rather than the list catching every swipe
     that lands on it. */
  .dhcp-pick { max-height: 70vh; max-height: 70dvh; }
}
@media (prefers-reduced-motion: reduce) {
  .dhcp-piece, .dhcp-chip { transition: none; }
}
</style>
<script>
(function () {
	var D = window.DHCP;
	if (!D || !document.getElementById('dhcpBoard')) return;

	var boardEl = document.getElementById('dhcpBoard');
	var piecesEl = document.getElementById('dhcpPieces');
	var trayEl  = document.getElementById('dhcpTray');
	var readEl  = document.getElementById('dhcpReadout');
	var statEl  = document.getElementById('dhcpStatus');
	var sayEl   = document.getElementById('dhcpSay');
	var goEl    = document.getElementById('dhcpGo');
	var busy = false;

	var LABEL = { run:'standard odds', placement_10:'improved odds',
	              placement_3:'strong odds', placement_1:'best odds' };
	var TIERNAME = { common:'Common', uncommon:'Uncommon', epic:'Epic',
	                 legendary:'Legendary', mythic:'Mythic' };

	/*
	 * TWO SIZES, PICKED BY HOW BIG THE THING WILL BE DRAWN.
	 *
	 * The board column is a 1fr between two fixed ones, so on a wide
	 * screen a cell is around 175px and a piece spanning the row is near
	 * 700px. A 250px source upscaled that far is visibly soft, and the
	 * pieces that span the row are exactly the ones a player has paid
	 * the most to put there.
	 *
	 * NOT 1000 FOR EVERYTHING. A tray chip is 54px and a board full of
	 * commons is sixteen cells at ~175px; pulling 1000px art for those
	 * is bandwidth spent on pixels nobody can see. So: 250 for the tray
	 * and for single-cell pieces, 1000 for anything wider than a cell.
	 */
	function art(p, onBoard) {
		var px = (onBoard && size(p) > 1) ? 1000 : 250;
		return D.art + '/' + px + '/' + p.category + '/' + p.slug + '.png';
	}
	function size(p) { return D.sizes[p.tier] || 1; }

	/*
	 * WHERE A PIECE SITS, derived rather than stored.
	 *
	 * Pieces are laid in order and every one is row-aligned, so a running
	 * slot count is the only state needed: a piece starting at slot n
	 * occupies column n%4 of row floor(n/4) and is as wide as it needs to
	 * be. Nothing can straddle awkwardly because nothing is allowed a
	 * size that does not divide a row.
	 */
	function layout(pieces) {
		/*
		 * LAID LARGEST FIRST, AND THAT IS NOT COSMETIC.
		 *
		 * This used to lay them in the order they were clicked, on the
		 * reasoning in the library that every piece is row-aligned so
		 * nothing can leave a notch. That is only true if the sizes
		 * arrive in non-increasing order, and a player clicks in whatever
		 * order they like: drop two commons and then a legendary and the
		 * legendary starts at column 2, is four columns wide, and hangs
		 * two columns off the edge of the board.
		 *
		 * Enumerated rather than reasoned about: of the 628 boards that
		 * fit in sixteen slots, 422 straddled. Sorted largest first, none
		 * do -- the sizes are 1, 2, 4, 8 and 16, so a 4-wide piece always
		 * starts on a multiple of four, a 2-wide always on an even slot,
		 * and a 1 fits anywhere.
		 *
		 * PURELY VISUAL. Slots, rows and the table are sums over the same
		 * set whichever order it is in, and the eject rule is the
		 * server's. Nothing about what the board is worth moves.
		 *
		 * Stable within a size: a copy of slice() first, because sort()
		 * mutates and this array is the live board.
		 */
		var seq = pieces.slice().sort(function (a, b) { return size(b) - size(a); });
		var out = [], at = 0;
		seq.forEach(function (p) {
			var s = size(p);
			out.push({ piece: p, at: at, w: Math.min(s, D.cols), h: Math.ceil(s / D.cols) });
			at += s;
		});
		return out;
	}

	function drawBoard(pieces) {
		var cell = 'calc((100% - ' + (D.cols - 1) * 6 + 'px) / ' + D.cols + ')';
		piecesEl.innerHTML = '';
		layout(pieces).forEach(function (L) {
			var p = L.piece;
			var col = L.at % D.cols, row = Math.floor(L.at / D.cols);
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'dhcp-piece';
			b.style.setProperty('--c', 'var(--dhcp-' + p.tier + ')');
			b.style.width  = 'calc(' + cell + ' * ' + L.w + ' + ' + (L.w - 1) * 6 + 'px)';
			b.style.height = 'calc(' + cell + ' * ' + L.h + ' + ' + (L.h - 1) * 6 + 'px)';
			b.style.left   = 'calc((' + cell + ' + 6px) * ' + col + ')';
			/* bottom, not top: the board fills upward. */
			b.style.bottom = 'calc((' + cell + ' + 6px) * ' + row + ')';
			b.title = TIERNAME[p.tier] + ', click to take it off';
			b.innerHTML = '<img src="' + art(p, true) + '" alt="" loading="lazy" '
			            + 'onerror="this.style.display=\'none\'">';
			b.addEventListener('click', function () { send('remove', p.drop_id); });
			piecesEl.appendChild(b);
		});

		var slots = pieces.reduce(function (n, p) { return n + size(p); }, 0);
		var rows = Math.min(D.rows, Math.floor(slots / D.cols));
		Array.prototype.forEach.call(boardEl.querySelectorAll('.dhcp-row'), function (r, i) {
			r.classList.toggle('lit', i < rows);
		});

		var table = rows > 0 ? D.tables[rows - 1] : null;
		statEl.textContent = slots + ' of ' + D.slots + ' slots filled';
		goEl.disabled = rows < 1 || busy;
		if (rows < 1) {
			readEl.innerHTML = '<b>' + slots + ' of ' + D.slots + ' slots.</b> '
			                 + 'A row is four slots. Fill one and the Portal will take it.';
			sayEl.textContent = 'Fill at least one row.';
		} else {
			var left = (rows < D.rows) ? ((rows + 1) * D.cols - slots) : 0;
			readEl.innerHTML = '<b>' + rows + ' row' + (rows === 1 ? '' : 's') + ' filled.</b> '
			  + 'Rolling on <span class="odds">' + LABEL[table] + '</span>'
			  + (left > 0 ? ' ' + left + ' more slot' + (left === 1 ? '' : 's') + ' for the next row.'
			              : ' This is the best the Portal has.');
			sayEl.textContent = pieces.length + ' piece' + (pieces.length === 1 ? '' : 's') + ' in.';
		}
	}

	/*
	 * THE PICKER. Category tabs and a rarity filter, which is how the
	 * assembler browses the same traits -- the first build dumped all
	 * eight categories into one grid and it is unusable past a few dozen
	 * pieces. Inventing a third way to browse would be worse than either.
	 */
	var tabsEl = document.getElementById('dhcpTabs');
	var rarEl  = document.getElementById('dhcpRar');
	var emptyEl = document.getElementById('dhcpEmpty');
	/*
	 * 'all' IS THE DEFAULT AND THAT IS THE POINT. The Portal opens on the
	 * whole pile laid out, because seeing the scale of your own junk is
	 * half of what makes a clear-out worth starting -- the tabs narrow
	 * it if you want, they are not a wall to click through first.
	 */
	var cat = 'all', rar = null;
	var TIERS = ['common', 'uncommon', 'epic', 'legendary', 'mythic'];
	var CATNAME = { arms:'Arms', background:'Background', companion:'Companion',
	                effects:'Effects', head:'Head', headgear:'Headgear',
	                torso:'Torso', weapon:'Weapon' };

	/*
	 * What is left in the tray, i.e. not already on the board. D.tray is
	 * the WHOLE pile -- the server does not pre-subtract it -- so this is
	 * the only place the board is taken out, and taking a piece off the
	 * board puts it straight back here.
	 *
	 * Matched on drop_ids, not drop_id. A tethered pair is one piece with
	 * two ids, and the two lists reach it in different orders: the tray
	 * is built from rows ordered by id, the board from the order the
	 * player staged them. So the pair's primary id can differ between the
	 * two, and comparing primaries alone would leave a staged pair
	 * sitting in the tray as well.
	 */
	function ids(p) { return p.drop_ids && p.drop_ids.length ? p.drop_ids : [p.drop_id]; }
	function spare() {
		var on = {};
		D.board.forEach(function (p) { ids(p).forEach(function (i) { on[i] = true; }); });
		return D.tray.filter(function (p) {
			return !ids(p).some(function (i) { return on[i]; });
		});
	}

	function drawTabs(list) {
		var counts = { all: list.length };
		list.forEach(function (p) { counts[p.category] = (counts[p.category] || 0) + 1; });
		/* Categories the player actually holds, in a stable order. A tab
		   for a category they own none of is a dead end. */
		var cats = Object.keys(CATNAME).filter(function (c) { return counts[c]; });
		if (cats.indexOf(cat) < 0 && cat !== 'all') cat = 'all';

		tabsEl.innerHTML = '';
		[['all', 'All']].concat(cats.map(function (c) { return [c, CATNAME[c]]; }))
			.forEach(function (pair) {
				var b = document.createElement('button');
				b.type = 'button'; b.setAttribute('role', 'tab');
				b.setAttribute('aria-selected', pair[0] === cat ? 'true' : 'false');
				b.innerHTML = pair[1] + '<span class="n">' + (counts[pair[0]] || 0) + '</span>';
				b.addEventListener('click', function () { cat = pair[0]; render(); });
				tabsEl.appendChild(b);
			});

		rarEl.innerHTML = '';
		TIERS.forEach(function (t) {
			if (!list.some(function (p) { return p.tier === t; })) return;
			var b = document.createElement('button');
			b.type = 'button';
			b.style.setProperty('--c', 'var(--dhcp-' + t + ')');
			b.title = TIERNAME[t];
			b.setAttribute('aria-label', TIERNAME[t]);
			b.setAttribute('aria-pressed', rar === t ? 'true' : 'false');
			b.addEventListener('click', function () { rar = (rar === t) ? null : t; render(); });
			rarEl.appendChild(b);
		});
	}

	function drawTray() {
		var list = spare();
		drawTabs(list);
		var shown = list.filter(function (p) {
			return (cat === 'all' || p.category === cat) && (!rar || p.tier === rar);
		});
		trayEl.innerHTML = '';
		emptyEl.hidden = shown.length > 0;
		if (!list.length) emptyEl.textContent = 'Nothing spare. Everything you hold is on a Fighter.';
		else if (!shown.length) emptyEl.textContent = 'Nothing spare in that filter.';
		shown.forEach(function (p) {
			var sz = size(p);
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'dhcp-chip';
			b.style.setProperty('--c', 'var(--dhcp-' + p.tier + ')');
			b.title = TIERNAME[p.tier] + ' ' + (CATNAME[p.category] || p.category)
			        + ', takes ' + sz + ' slot' + (sz === 1 ? '' : 's');
			b.innerHTML = '<img src="' + art(p) + '" alt="" loading="lazy" '
			            + 'onerror="this.style.display=\'none\'">'
			            + '<span class="sz">' + sz + '</span>';
			b.addEventListener('click', function () { send('add', p.drop_id); });
			trayEl.appendChild(b);
		});
	}

	function render() { drawBoard(D.board); drawTray(); }

	function send(action, dropId) {
		if (busy) return;
		busy = true; goEl.disabled = true;
		fetch('ajax/dhcportal-stage.php', {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'action=' + encodeURIComponent(action) + '&drop_id=' + encodeURIComponent(dropId || 0)
		}).then(function (r) { return r.json(); }).then(function (d) {
			busy = false;
			if (d.board) D.board = d.board;
			if (!d.ok && d.why) sayEl.textContent = d.why;
			/*
			 * THE EJECT RULE, SAID OUT LOUD. The board silently shrinking
			 * is the version of this that reads as a bug, so the pieces
			 * the Portal handed back are named.
			 */
			if (d.returned && d.returned.length) {
				sayEl.textContent = d.returned.length + ' piece'
				  + (d.returned.length === 1 ? '' : 's') + ' came back: you did not need '
				  + (d.returned.length === 1 ? 'it' : 'them') + '.';
			}
			if (d.dropped) {
				sayEl.textContent = d.dropped + ' piece' + (d.dropped === 1 ? '' : 's')
				  + ' came off: you built with ' + (d.dropped === 1 ? 'it' : 'them') + '.';
			}
			render();
		}, function () { busy = false; sayEl.textContent = 'That did not reach the Portal.'; render(); });
	}

	goEl.addEventListener('click', function () {
		if (busy || !D.board.length) return;
		busy = true; goEl.disabled = true;
		sayEl.textContent = 'Feeding the Portal...';
		var fed = D.board.slice();
		fetch('ajax/dhcportal-jettison.php', {
			method: 'POST', credentials: 'same-origin'
		}).then(function (r) { return r.json(); }).then(function (d) {
			busy = false;
			if (!d.ok) {
				sayEl.textContent = d.why || 'The Portal refused.';
				if (d.reload) { setTimeout(function () { location.reload(); }, 1400); }
				else { goEl.disabled = false; }
				return;
			}
			D.board = [];
			/* The tray loses what went in; the page reloads after the
			   reveal rather than trying to reconcile it here. */
			window.DHCP_REVEAL(fed, d);
		}, function () {
			busy = false; goEl.disabled = false;
			sayEl.textContent = 'That did not reach the Portal. Nothing was taken.';
		});
	});

	render();
})();
</script>
<?php include __DIR__ . '/dhcportal-reveal.php'; ?>
