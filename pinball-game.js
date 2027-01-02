/*
 * pinball-game.js -- SARCOPHAGUS: rendering, input and the loop.
 *
 * Split from pinball-engine.js on purpose. That file is the physics and
 * the table geometry and should be readable as one thing; this is
 * everything the player actually touches. The physics never reaches for
 * a canvas and the renderer never moves a body.
 *
 * =====================================================================
 * THE RENDERER DRAWS THE PHYSICS, IT DOES NOT DRAW A PICTURE OF IT.
 * =====================================================================
 * Every wall on screen is the chain the ball is really colliding with,
 * read back out of the world. That is a deliberate constraint: the
 * moment art and collision are two separate descriptions of the same
 * table, they drift, and the player is left with shots that look open
 * and play closed. Art goes UNDER this, never instead of it.
 */
'use strict';

(function (global) {

var T = global.Pinball ? global.Pinball.T : null;
if (!T) { console.error('pinball: engine did not load'); return; }

/* ------------------------------------------------------------------ *
 * PALETTE -- the platform's, so the table belongs to it.
 * ------------------------------------------------------------------ */
var C = {
  felt:    '#0a141d',
  feltHi:  '#102231',
  rail:    '#2d4a5c',
  railHi:  '#4d7d96',
  teal:    '#00c8a0',
  tealDim: 'rgba(0,200,160,.26)',
  amber:   '#f5a623',
  blood:   '#e0466b',
  bone:    '#e8eaed',
  ball:    '#dfe6ec'
};

/*
 * ONE WORLD UNIT IS 32 NATIVE PIXELS, AND EVERYTHING IS DRAWN AT THAT
 * SIZE AND THEN BLOWN UP.
 *
 * This is the change the whole pixel-art direction rests on, and
 * nothing else in it is visible until it exists. Until now the
 * renderer stroked at a floating-point scale that depended on the
 * window, so NOTHING on this board was ever actually a pixel: every
 * line was an anti-aliased smear at whatever size the phone happened
 * to be. That is the real reason it reads as a wireframe rather than
 * as a game.
 *
 * So the table is drawn into a 192 x 288 buffer -- the cabinet is
 * 6.00 units across and the camera window is 9.00 tall, which at 32
 * px/unit is exactly 192 x 288 -- and that buffer is then scaled to
 * the screen with smoothing off. Integer scales wherever they fit, so
 * one native pixel becomes a clean 2x2 or 3x3 block.
 *
 *   tile 16px = 0.5 world units exactly
 *   ball  2 x 0.135 x 32 = 8.6px, drawn as 9
 *   flipper 0.78 x 32 = 25px
 *
 * Every one of those lands on a whole pixel, which is the only reason
 * 16-bit art holds together.
 */
var PPU = 128;                      /* native pixels per world unit; 128 so a 768x1152 plate draws 1:1 */
/*
 * Everything measured in PIXELS rather than world units scales with
 * PPU, so a stroke written for a 192-wide board does not become a
 * hairline if the buffer ever grows. It is 1 today; it exists because
 * raising PPU is the only way the board can ever carry more detail
 * than 192x288, and every stroke width had to be found and scaled
 * once already.
 */
var LW = PPU / 32;

/* Deck 2's painting carries its slings, posts, inserts and vanes but
   no holes and no drop banks. Deck 1's carries everything; deck 3 is
   a texture and carries nothing, which is what `material` already
   says. Keyed by deck index. */
/*
 * WHERE A STANDUP'S PICTURE SITS RELATIVE TO ITS COLLIDER, in world
 * units. Set live with the alignment tool (see PBAlign) rather than
 * measured off a crop -- every hole and panel on this table that was
 * placed by measuring a JPEG has had to be placed again.
 */
var PANEL_NUDGE = { lidR: [0.055, 0.070] };

/* The floor each letter's target sits on, from STANDUP_LETTER: S and K in the Pit, U in the Crypt, L and L2 on the Vault's slings. */
var LETTER_FLOOR = { S: 0, K: 0, U: 1, L: 2, L2: 2 };

/*
 * AND WHERE A LETTER SITS ON ITS TARGET. Module scope, not a local in
 * drawLetters, because the alignment tool writes into this object and
 * a local would have been a copy it could not reach.
 */
var LETTER_NUDGE = { S: [-0.098, 0.008], K: [0.098, 0.008] };

var ART_OMITS = {
  /*
   * THE PIT OMITS NOTHING. It paints all three of its ports, ring AND
   * well, and the wells are deep -- a vertical brightness profile
   * through the spire drops from 96 at the collar to 4 at the bottom
   * and climbs back, which is a photographed hole and not a dark
   * patch.
   *
   * It used to claim `throat: ['crypt','spire']`, which laid the
   * INTERIOR of level 1's mouth over the interior of its two lock
   * ports. Measured, that sprite landed up and left of the painted
   * collar: it overhung the lip on one side and left the lit collar
   * showing as a bright crescent on the other. "[crop of a crescent]"
   *
   * There was never a registration to fix. A photograph of one hole
   * laid over a painting of a different hole is wrong at every offset;
   * the two have different collars, different lighting and different
   * perspective, and only one of them is where the ball goes. The
   * plate is the object at rest -- if the painting has the hole, the
   * renderer's job there is to draw nothing.
   */
  0: {},
  /*
   * AND ITS STANDUPS. "The panel for U isn't even visible." It was
   * not: on a plated deck a standup is only drawn in the instant its
   * letter flashes, because on the Pit the painting already shows the
   * two shoulders. The Gallery's painting was never derived from its
   * layout -- the comment three screens down says so -- so there is
   * nothing underneath, and the one target that carries a letter on
   * that floor was invisible except for a fifth of a second after you
   * hit it. You cannot aim at that.
   */
  1: { scoop: ['crypt'], drop: true, standup: true },
  /*
   * THE VAULT'S PAINTING CANNOT CONTAIN THE RING, because the ring
   * TURNS. Every other plated object is where the painting says it is;
   * eight pops on an eighteen-second revolution are the one piece of
   * furniture on this table that has no fixed place to be painted in.
   * So the art leaves them out and the engine draws all eight, always,
   * rather than only in the instant one fires.
   */
  2: { bumper: true }
};

/*
 * A FLOOR WITH NO ART AT ALL, ON PURPOSE. Empty again, and that is
 * the point of keeping it: level 3 was flat black while its layout
 * moved -- "remove the background image and just make it black so we
 * can see what's going on" -- and a floor whose geometry is being
 * reworked should be able to go back to that in one entry.
 */
var BLANK = {};

/*
 * A FLOOR DRAWN ON ITS OWN PIXEL GRID, in buffer pixels per block.
 *
 * EMPTY NOW, AND THAT IS THE ART'S DOING. The Vault was briefly a
 * pixel-art board -- its blocks ran about 1.6 buffer pixels and a
 * smooth canvas arc beside them looked like the only thing on the
 * floor that could not have been drawn by the machine the rest of it
 * was pretending to be. So the pops were snapped to a grid to match.
 *
 * All three floors are photographic renders now, at one buffer pixel
 * each. There is no grid left to match, and snapping a bumper to one
 * would make it the odd thing out in the other direction: "no
 * downsampling for these, we're going full hi res."
 *
 * Kept, with its reasoning, because the lesson outlives the setting:
 * the grid to match is the one the ART is on, not the one the engine
 * is nominally on. If a floor ever comes back blocky, this is the one
 * entry that puts its furniture back on the same footing.
 */
var RETRO = {};
var EMPTY_OMITS = {};

function View(canvas, game) {
  this.cv = canvas;
  this.ctx = canvas.getContext('2d');
  this.g = game;
  /* The native buffer. Everything is drawn here; the visible canvas
     only ever receives one blit. */
  this.buf = (global.document && global.document.createElement)
    ? global.document.createElement('canvas') : null;
  this.bctx = this.buf ? this.buf.getContext('2d') : null;
  this.resize();
}

/*
 * THE TABLE IS SCALED TO FIT, ONCE, AND THE BACKING STORE FOLLOWS THE
 * DEVICE. A canvas left at CSS size on a phone is a 2x blur; a canvas
 * sized at devicePixelRatio 3 is 9x the pixels for no visible gain, so
 * it is capped at 2 -- the same cap the Guardians tower view settled on.
 */
View.prototype.resize = function () {
  var cv = this.cv;
  var box = cv.getBoundingClientRect();
  var dpr = Math.min(global.devicePixelRatio || 1, 2);
  /*
   * THE VIEW IS ONE DECK TALL, NOT THE WHOLE TABLE.
   *
   * On a single-deck table those are the same thing and nothing
   * changes. On a stack they are not: fitting three decks on a phone
   * would shrink the ball to a few pixels and make every shot
   * unreadable, which defeats the point of having three. So the view
   * frames a deck and the camera scrolls.
   */
  /*
   * THE WINDOW IS EXACTLY ONE DECK PLUS ITS MARGINS: 10.00 units tall
   * against a deck's 7.50 of play, so 1.25 of the shaft above and 1.25
   * below are always on screen.
   *
   * That margin is the point. You can always see the roof of the deck
   * below you and the floor of the deck above, a fall is legible
   * before it lands, and the boundary is never a hard cut.
   *
   * 6.00 x 10.00 world units is 192 x 320 native pixels, which is
   * exactly 2x on a phone and 3x or 4x above it. Pixel art cannot
   * survive a fractional scale, so the window is a fixed shape and the
   * letterboxing absorbs the difference.
   */
  /*
   * 9.00, not 10.00. The deck is 7.50 of play; the rest is margin, and
   * on the bottom deck most of the margin below it is outhole -- dead
   * screen the player never looks at. Tightening it makes everything
   * eleven per cent bigger on a phone, which is where this is played.
   */
  this.viewH = 9.00;
  /* The native buffer is a fixed shape; the screen fits around it. */
  var NW = Math.round(T.W * PPU), NH = Math.round(this.viewH * PPU);
  if (this.buf && (this.buf.width !== NW || this.buf.height !== NH)) {
    this.buf.width = NW; this.buf.height = NH;
  }
  this.nw = NW; this.nh = NH;
  /*
   * The blit scale. Integer where one fits, because a fractional
   * upscale of pixel art shimmers and resamples away the hard edges
   * that are the entire aesthetic. Below 1x -- a very small window --
   * fall back to fitting, since a blurry table beats a cropped one.
   */
  /*
   * THE BACKING STORE IS AN EXACT MULTIPLE OF THE BOARD, and CSS does
   * the last fraction.
   *
   * It used to size the canvas to the CSS box and then draw the board
   * at Math.floor(fit) centred inside it, so everything between one
   * integer scale and the next became black bars. At 485 device
   * pixels the fit is 2.52 and the board drew at 2x: fifty pixels of
   * nothing down each side, a fifth of a phone screen, reported as
   * "the pinball canvas needs to be full width on mobile".
   *
   * Three ways out and only one of them is free. A fractional blit
   * inside the canvas is the thing the comment above rightly warns
   * about -- it resamples away the hard edges that are the whole
   * aesthetic. Shrinking the ELEMENT to the integer width keeps the
   * bars, just outside the canvas instead of inside it. So: render at
   * the next integer multiple UP, which is always crisp because it is
   * an integer, and let the browser scale the element down to the box
   * by the remaining fraction. A downscale of a stable nearest-
   * neighbour render is the benign direction -- it is what every
   * modern pixel-art game does on a non-integer display, and there is
   * nothing to shimmer because the source never moves between frames.
   *
   * aspect-ratio in the stylesheet is 192/288, which is NW:NH exactly,
   * so the element and the buffer are the same shape and the scale is
   * uniform. Capped at 8x so a desktop cannot allocate a canvas out of
   * proportion to what it shows.
   */
  var want = Math.max(1, Math.round(box.width * dpr));
  /*
   * FLOOR, NOT CEIL, now that the element scales with image-rendering
   * pixelated. Nearest-neighbour is crisp when it ENLARGES and ugly
   * when it shrinks, so the backing store has to sit at or below the
   * element and let CSS do the last step upward. Ceil put it above,
   * which made that last step a downscale.
   */
  this.blit = Math.max(1, Math.min(8, Math.floor(want / NW)));
  var cw = NW * this.blit, ch = NH * this.blit;
  if (cv.width !== cw || cv.height !== ch) { cv.width = cw; cv.height = ch; }
  this.bx = 0;
  this.by = 0;
  /* Inside the buffer the scale is fixed and the origin is zero. */
  this.s = PPU;
  this.ox = 0;
  this.oy = 0;
  if (this.camY === undefined) this.camY = -0.80;
};

/*
 * THE CAMERA. It tracks the LOWEST ball, because that is the one in
 * danger, and it lags deliberately: a camera pinned to the ball makes
 * the ball look still and the table look like it is shaking, which is
 * the classic way to make a fast game unreadable. Lagging it means the
 * ball visibly moves within the frame and the frame follows.
 *
 * It is clamped to the table, so the bottom deck never scrolls below
 * the drain and the top never shows empty space above the apex -- a
 * player needs the drain in shot to judge a save.
 */
/*
 * THE CAMERA SNAPS BETWEEN DECKS, IT DOES NOT SCROLL.
 *
 * A camera that follows the ball continuously puts the flippers off
 * the bottom of a phone screen at exactly the moment the player needs
 * them, and the one thing a game whose complaint is "I don't feel in
 * control" cannot do is hide the controls. Alien Crush and Kirby both
 * chose flip-screen for the same reason.
 *
 * So the window is pinned to a deck, and when the ball changes floor
 * it slides to the new one over a quarter of a second. The ball is in
 * the shaft during the slide and there is nothing up there to hit, so
 * the player loses nothing -- and a typical fall takes about the same
 * 0.24s, so the slide and the fall finish together.
 */
/*
 * Where the camera sits when it is square to a deck. One definition,
 * because the SURFACE has to agree with the CAMERA about this or the
 * board slides out from under the ball -- see clear().
 */
/*
 * HOW BRIGHT A LIT THING IS ALLOWED TO BE.
 *
 * Two rules, both of which came out of one note: "that top left
 * highlight always on is distracting... highlights need to be more
 * subtle, they are too bright and linger extra long."
 *
 *   A SUSTAINED STATE BREATHES; ONLY AN IMPACT FLASHES. The lit Crypt
 *   is lit for as long as the Vault stays open, which can be most of a
 *   ball. Held at one value it stops being a signal and becomes a
 *   bright spot you learn to ignore while it still pulls your eye away
 *   from the ball. A slow swell reads as "alive and waiting" and costs
 *   nothing to look past.
 *
 *   NOTHING SUSTAINED REACHES STEP 4. The top of every ramp is for the
 *   frames of an actual impact. EMBER 4 is #fcd8b4 -- near white, two
 *   pixels wide, burning permanently on a board that is warm near-black
 *   from edge to edge.
 *
 * 1.6 seconds, which is slower than anything else that moves on the
 * table, so it never competes with the ball for attention.
 */
View.prototype.breath = function () {
  var t = (this.g && this.g.clock) || 0;
  return 0.5 - 0.5 * Math.cos(t * (Math.PI * 2) / 1.6);
};

View.prototype.deckWant = function (d) {
  /*
   * THE CHAMBER SITS FLUSH, AND THE 0.80 IS WHY THE HEAD WAS WRONG.
   *
   * A deck's camera drops 0.80 below its floor so a sliver of the deck
   * underneath shows at the bottom edge -- which is right for a stack
   * and fatal here. The plate fills the whole window, so that offset
   * slides the PAINTING down by 0.80 against the world, and every
   * position in the Seraphim's room was measured in admin-seraphim.php
   * against a canvas where the art covers local 0 to 9 exactly.
   *
   * So the face was drawn 0.80 above the halo it belongs in, and the
   * rails were 0.80 above the pipes they trace. "That head is way out
   * of place... not in the position that I put it in."
   *
   * Flush for the chamber means the window is local 0 to 9, which is
   * the admin room's canvas exactly -- and then every number that page
   * exports is already right here, with no offset to remember.
   */
  var want = (d >= T.DECKS) ? d * T.PITCH : d * T.PITCH - 0.80;
  var max = Math.max(0, T.H - this.viewH);
  if (want < -0.80) return -0.80;
  return want > max ? max : want;
};

View.prototype.track = function (dt) {
  var g = this.g, lo = null;
  for (var i = 0; i < g.balls.length; i++) {
    var y = g.balls[i].getPosition().y;
    if (lo === null || y < lo) lo = y;
  }
  var d = (lo === null) ? (this.deck || 0) : deckIndex(lo);
  /*
   * THE CHAMBER DOES NOT MOVE.
   *
   * "The level slides down after every ball loss on the seraphim, it's
   * distracting. Should remain stable so the player can track the
   * falling ball."
   *
   * The camera follows the LOWEST ball, which is right on a stack: a
   * ball falling to the Crypt is the player's problem and the view has
   * to go with it. In here it is wrong twice over. The ball that left
   * the room is not on the floor below -- it is gone, and a life with
   * it -- and the next one is served a fifth of a second later, so the
   * camera dropped to the Vault and climbed back for nothing, every
   * time, under the one ball the player most needs to watch.
   *
   * While the fight is live the room is the view, full stop.
   */
  if (g.inSeraphim && g.inSeraphim()) d = T.ROOM_SERAPH;
  if (g.inQueen && g.inQueen()) d = T.ROOM_QUEEN;
  if (this.aligned != null) d = this.aligned;
  this.deck = d;
  var want = this.deckWant(d);

  if (this.camTo !== want) { this.camFrom = this.camY; this.camTo = want; this.camT = 0; }
  if (this.camY !== want) {
    this.camT = Math.min(1, this.camT + dt / 0.25);
    var e = this.camT < 0.5 ? 2 * this.camT * this.camT
                            : 1 - Math.pow(-2 * this.camT + 2, 2) / 2;   /* ease in-out */
    this.camY = this.camFrom + (want - this.camFrom) * e;
    if (this.camT >= 1) this.camY = want;
  }
};

function deckIndex(y) {
  var d = Math.floor(y / T.PITCH);
  /* ROOMS, not DECKS -- the camera has to be able to follow the ball
     into the Seraphim's chamber, which is a room above the third deck
     and not a fourth deck. See T.ROOMS. */
  var n = T.ROOMS || T.DECKS;
  return d < 0 ? 0 : (d >= n ? n - 1 : d);
}

/*
 * World (y up) to BUFFER pixels (y down). The one place the flip
 * happens, and the one place a world coordinate becomes a pixel.
 */
View.prototype.px = function (x) { return x * PPU; };
View.prototype.py = function (y) { return (this.camY + this.viewH - y) * PPU; };

/*
 * NO GRADIENT. A createLinearGradient emits a couple of hundred
 * colours and is the one thing in this renderer that cannot be made
 * to look 16-bit -- it was the depth cue, and the depth cue is now the
 * deck's own palette instead, which does the same job and does it in
 * five colours.
 */
/*
 * AND THE BUFFER SAMPLES SMOOTHLY NOW, which is a reversal and worth
 * the paragraph.
 *
 * "Why does the bat look tweaked. It's as if the angle is slicing the
 * art in panels... isn't it hi res enough that changing the angle
 * wouldn't trigger that visual anomaly?"
 *
 * It is hi res enough. The resolution was never the problem -- the
 * SAMPLER was. This line said `false`, and a nearest-neighbour blit
 * cannot rotate: every output pixel takes the one source pixel nearest
 * its centre, so a diagonal edge comes out as a staircase and the
 * tread of that staircase changes with the angle. That is the slicing,
 * and it gets WORSE the higher the resolution, because a finer source
 * means more treads per degree of sweep.
 *
 * The flag was right when it was written. Every asset on this table
 * was 192x288 art upscaled four times, and smoothing a 4x upscale is
 * what turns pixel art into mush. Nothing is upscaled any more: all
 * three plates are native 768x1152, the bat is cut from a source built
 * for the blit, and the only transforms left are the bat's rotation,
 * the ball, and the plate's own 0.97 fit -- every one of which is a
 * RESAMPLE and wants a filter.
 *
 * The crisp pass still exists where it is still wanted: present() blits
 * the finished buffer to the canvas with smoothing off, so the frame as
 * a whole is still pixel-doubled rather than blurred.
 */
View.prototype.clear = function () {
  var ctx = this.bctx || this.ctx;
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.imageSmoothingEnabled = true;
  if ('imageSmoothingQuality' in ctx) ctx.imageSmoothingQuality = 'high';
  var P = global.PBPal;
  ctx.fillStyle = P ? P.of('VOID', 0) : '#000000';
  ctx.fillRect(0, 0, this.nw, this.nh);

  /*
   * THE FIELD, as tiles rather than as a flat fill.
   *
   * Three kinds, chosen per cell by a HASH of the cell coordinates --
   * never Math.random(), because the board must be identical every run
   * or it cannot be authored against, screenshotted or diffed. 70%
   * plain masonry, 20% a second seed of it, 10% rubble: enough
   * variation that the eye stops finding the repeat, from one
   * generator.
   *
   * The deck's surface ramp is what makes the three floors tell apart
   * at a glance -- maroon, teal, violet, at three different
   * luminances, so the cue survives on a phone in sunlight and for a
   * colour-blind player. They are the SAME index buffers painted three
   * ways, which is why three floors cost no more than one.
   */
  var d = P ? P.deck(this.deck || 0) : null;
  if (!d || !global.PBTiles) {
    ctx.fillStyle = '#0a141d';
    ctx.fillRect(0, 0, this.nw, this.nh);
    return;
  }

  /*
   * THE PLATE WINS WHERE THERE IS ONE.
   *
   * The Pit's floor is no longer generated -- it is Grok's reskin of
   * this exact board, quantised to 64 colours at the native 192x288
   * and shipped in pinball-plate.js. It lands pixel for pixel because
   * the buffer and the image are the same size by construction.
   *
   * The generated field stays for the decks that have no plate yet,
   * and as the fallback if the plate cannot be built (no canvas, no
   * atob). A board that fails to a blank screen is the one failure
   * this renderer has already shipped once.
   *
   * AND IT SLIDES WITH THE CAMERA, which it did not.
   *
   * The comment here used to say the plate "only paints when the
   * camera is ON that deck and square to it" -- it described the right
   * fix and the code never did it. The plate was always drawn at the
   * window origin while the ball's y came from py(), which follows
   * camY. So for the quarter second of every climb and every fall the
   * board stood still and the BALL slid across it by a whole deck
   * pitch. Reported as "the ball doesn't line up with the hole at the
   * top when transitioning", and it is the one moment in the game when
   * the player is watching that exact spot.
   *
   * Drawing it at the camera's own offset is what the comment wanted
   * and costs one drawImage argument. The deck being left shows in the
   * rest of the window, and the 0.70 of pitch that no plate covers --
   * viewH is 9.00 against a 9.7 pitch -- stays the void colour, which
   * is what the gap between two floors actually is.
   */
  var plated = false;
  if (!BLANK[this.deck || 0] &&
      global.PBPlate && global.PBPlate.has && global.PBPlate.has(this.deck || 0)) {
    var mk = function (w, h) {
      var c = global.document.createElement('canvas');
      c.width = w; c.height = h; return c;
    };
    var d0 = this.deck || 0;
    /*
     * THE FLOOR BELOW SHOWS THROUGH THE HOLES.
     *
     * The owner's idea, and the stack makes it true rather than faked:
     * the decks really are stacked in one world, so what is under a
     * hole in this floor really is the next floor down.
     *
     * It is also the fix for a measured problem. A big flat black area
     * reads as a hole punched in cardboard; level one's black is 364
     * separate pockets with the largest holding about a quarter, while
     * level two's largest single void holds over two thirds of all its
     * black. The same quantity of darkness -- shadow when it is broken
     * up, a hole when it is one mass. Depth turns the mass back into a
     * place.
     *
     * The lower plate is drawn SCALED UP slightly and then dimmed. The
     * scale is parallax: something further away subtends less, so
     * enlarging what is behind the hole and showing only the middle of
     * it is what a window onto a lower floor actually looks like. The
     * dimming is because the light up here does not reach down there.
     */
    var below = (d0 > 0 && global.PBPlate.has(d0 - 1))
              ? global.PBPlate.plate(d0 - 1, mk) : null;
    var cv = below ? global.PBPlate.holed(d0, mk) : global.PBPlate.plate(d0, mk);
    /* The camera's deviation from square, in buffer pixels. Zero
       except during the 0.25s slide between floors. */
    var off = (this.camY - this.deckWant(d0)) * PPU;
    var sliding = (off < -0.5 || off > 0.5);

    if (cv) {
      /*
       * THE DEPTH EFFECT IS FOR THE SQUARE FRAME ONLY. Parallax needs
       * a fixed relationship between the two layers and during a slide
       * there isn't one; a quarter second without parallax is
       * invisible, a quarter second of WRONG parallax is not.
       */
      if (below && !sliding) {
        var k = 1.10, ow = this.nw * k, oh = this.nh * k;
        ctx.drawImage(below, (this.nw - ow) / 2, (this.nh - oh) / 2, ow, oh);
        ctx.fillStyle = 'rgba(0,0,0,0.62)';
        ctx.fillRect(0, 0, this.nw, this.nh);
        var ft2 = this.plateFit(d0);
        ctx.drawImage(cv, ft2[0], ft2[1], ft2[2], ft2[3]);
      } else {
        /* The deck being left fills the rest of the window. Which one
           it is follows from the sign: the camera trails the ball, so
           a negative offset means we are still looking down at the
           floor below. */
        if (sliding) {
          var nd = off < 0 ? d0 - 1 : d0 + 1;
          if (nd >= 0 && nd < T.DECKS && global.PBPlate.has(nd)) {
            var ncv = global.PBPlate.plate(nd, mk);
            if (ncv) {
              ctx.drawImage(ncv, 0, off + (d0 - nd) * T.PITCH * PPU,
                            this.nw, this.nh);
            }
          }
        }
        var ft = this.plateFit(d0);
        ctx.drawImage(global.PBPlate.plate(d0, mk) || cv,
                      ft[0], off + ft[1], ft[2], ft[3]);
      }
      plated = true;
    }
  }
  /*
   * THREE STATES, NOT TWO, BECAUSE A PAINTING CAN SHOW THE BOARD
   * WITHOUT SHOWING THE FURNITURE.
   *
   * `plated` means "the art already shows this object, do not draw
   * it". `rails` means "there is no art here at all, so the guides
   * have to be drawn as well".
   *
   * The Gallery is the case that needed the third state. Its painting
   * is a board -- it has its own rails, hooks and forms, drawn far
   * better than this renderer can -- but it was never derived from
   * the LAYOUT, so it shows no drop banks, slings or standups. Marked
   * plated, those objects were invisible until hit. Marked material,
   * the engine drew its own rails on top of the painted ones and the
   * floor came back covered in pale scribble: "the rails piled on top
   * of the art look awful." Both were right about half of it.
   *
   * So: a deck with ANY plate never has its guides drawn, because the
   * plate is the board. A material deck additionally gets its
   * furniture drawn, because the plate is not the layout.
   */
  this.plated = plated && !(global.PBPlate && global.PBPlate.material &&
                            global.PBPlate.material(this.deck || 0));
  /*
   * WHAT A DECK'S PAINTING LEAVES OUT, so the engine draws that and
   * only that, even at rest.
   *
   * Level 2 needed this and both all-or-nothing answers were wrong.
   * Treated as a bare surface, the engine drew its own slings, posts,
   * lane inserts and vanes on top of the painted ones and everything
   * doubled out of register. Treated as a finished board, the holes
   * and the drop banks vanished, because those are the two things its
   * painting does NOT contain -- "now it's barren again."
   *
   * A painting is not all-or-nothing and the flag should not be
   * either. This says, per floor, which objects the art is missing.
   */
  this.omits = ART_OMITS[this.deck || 0] || EMPTY_OMITS;
  /*
   * AND A MATERIAL DECK DRAWS ITS RAILS. `rails` meant "there is no
   * art here", which was right for a painted board and wrong for a
   * texture: a material deck HAS a plate but that plate contains no
   * guides at all, so skipping them left level 3 with no rails on
   * screen -- "where are the rails".
   */
  this.rails = !plated || !!(global.PBPlate && global.PBPlate.material &&
                             global.PBPlate.material(this.deck || 0));
  if (BLANK[this.deck || 0]) {
    ctx.fillStyle = '#000000';
    ctx.fillRect(0, 0, this.nw, this.nh);
  } else if (!plated) this.field(d);
};

/*
 * 32, NOT 16. The tile period is the single biggest thing deciding
 * whether a generated field reads as a surface or as a repeat: at 16
 * native pixels a 192-wide board shows twelve copies across and the
 * eye finds the grid in under a second, whatever is drawn in it. At 32
 * it shows six, and the organic breaks inside a tile have room to be
 * organic. It costs four times the tile memory, which is four tiny
 * canvases.
 */
var TILE = 32;

View.prototype.field = function (d) {
  var ctx = this.ctx, P = global.PBPal;
  if (!this.tiles) this.tiles = {};
  var self = this;
  function pat(kind, ramp, seed) {
    var key = kind + ramp + seed;
    if (!self.tiles[key]) self.tiles[key] = PBTiles.tile(kind, null, TILE, seed, P.PAL[ramp]);
    return self.tiles[key];
  }
  /* Anchor the grid to the DECK, not to world zero: the camera snaps,
     so each deck's window is its own, and a deck base that is not a
     whole number of tiles would otherwise shear the masonry. */
  var base = (this.deck || 0) * T.PITCH;
  var topY = this.camY + this.viewH;
  var cols = Math.ceil(this.nw / TILE) + 1;
  var rows = Math.ceil(this.nh / TILE) + 1;
  var oy = Math.round((topY - base) * PPU) % TILE;
  for (var r = -1; r < rows; r++) {
    for (var c = 0; c < cols; c++) {
      var wy = base + (topY - base) - (r * TILE + oy) / PPU;
      var inPlay = (wy >= base - 0.2 && wy <= base + T.PLAY + 0.2);
      /*
       * EACH DECK IS ITS OWN MATERIAL, not one masonry tile in three
       * colours.
       *
       * The old `deck` generator put mortar on BOTH axes, and a
       * two-axis seam is a lattice -- which is wallpaper, and which
       * was reported, correctly, as "bricks". Each floor now carries
       * seams on one axis or none:
       *
       *   the Pit      buckled iron plate, horizontal seams, slag
       *   the Crypt    ossuary slab, vertical joints, bone inlay
       *   the Vault    milled brass, no seams, rivets at the corners
       *
       * Same construction -- plate, seam, fixing -- read as a decay
       * story down the stack, so the three still read as one machine.
       */
      var FLOOR = ['pit', 'ossuary', 'vault'];
      var h = hash2(c, r + Math.round(base * 10));
      var kind = FLOOR[this.deck || 0] || 'pit', ramp = d.surface, seed = 7;
      if (!inPlay) { kind = 'shaft'; ramp = 'VOID'; }
      else if (h > 0.94 && (this.deck || 0) === 0) { kind = 'rubble'; seed = 11; }
      else if (h > 0.72) { seed = 23; }
      ctx.drawImage(pat(kind, ramp, seed), c * TILE, r * TILE + oy);

      /*
       * A DECAL ON ABOUT ONE CELL IN TEN, and it is by far the biggest
       * thing that stops a tiled field reading as tiles. The eye
       * latches onto the decal distribution and gives up looking for
       * the grid underneath. Hashed, so the board is identical every
       * run and can be screenshotted and diffed.
       */
      if (inPlay) {
        var hd = hash2(c + 7919, r - 104729);
        if (hd > 0.90) this.decal(c * TILE, r * TILE + oy, hd, d);
      }
    }
  }
};

/*
 * Three decals, drawn rather than generated, because at sixteen pixels
 * a crack and a skull mark are a handful of lines and nothing about
 * them benefits from noise.
 */
View.prototype.decal = function (px, py, h, d) {
  var ctx = this.ctx, P = global.PBPal;
  var dark = P.of(d.surface, 0), lite = P.of(d.surface, 3);
  var k = Math.floor(h * 1000) % 3;
  ctx.fillStyle = dark;
  if (k === 0) {                                   /* a crack */
    ctx.fillRect(px + 3, py + 2, 1, 5);
    ctx.fillRect(px + 4, py + 7, 1, 4);
    ctx.fillRect(px + 5, py + 11, 1, 3);
    ctx.fillRect(px + 2, py + 9, 1, 2);
  } else if (k === 1) {                            /* a chipped block */
    ctx.fillRect(px + 9, py + 4, 4, 3);
    ctx.fillRect(px + 10, py + 7, 2, 2);
    ctx.fillStyle = lite;
    ctx.fillRect(px + 9, py + 3, 4, 1);
  } else {                                         /* a small skull mark */
    ctx.fillRect(px + 5, py + 5, 6, 5);
    ctx.fillRect(px + 6, py + 10, 4, 2);
    ctx.fillStyle = lite;
    ctx.fillRect(px + 6, py + 6, 2, 2);
    ctx.fillRect(px + 9, py + 6, 2, 2);
  }
};

function hash2(x, y) {
  var h = x * 374761393 + y * 668265263;
  h = (h ^ (h >> 13)) * 1274126177;
  return ((h ^ (h >> 16)) >>> 0) / 4294967295;
}

View.prototype.chainPath = function (pts) {
  var ctx = this.ctx, i;
  ctx.beginPath();
  ctx.moveTo(this.px(pts[0].x), this.py(pts[0].y));
  for (i = 1; i < pts.length; i++) ctx.lineTo(this.px(pts[i].x), this.py(pts[i].y));
};

/*
 * THE RAIL RENDERER, and it is where the table stops being a
 * wireframe.
 *
 * Every wall on this board is a Planck chain at an arbitrary angle, so
 * no autotile edge set can express it. Instead each polyline is walked
 * and given a fixed three-pixel cross-section, and -- the part that
 * does the work -- WHICH SIDE IS LIT IS DECIDED PER SEGMENT, from the
 * dot product of its normal with a single light direction up and to
 * the left.
 *
 * That one test gives every rail on the table a consistent top-left
 * highlight automatically, including the dome's concentric arcs, where
 * a bright upper curve and a dark lower one is exactly how a 16-bit
 * artist would have drawn it. It converts geometry that already exists
 * into something that looks drawn, with no new data at all.
 *
 * The shadow is a hard offset, no blur and no alpha. Soft shadows are
 * the fastest way to stop looking like sprite work.
 */
View.prototype.drawRail = function (pts, ramp) {
  var ctx = this.ctx, P = global.PBPal;
  if (!P || pts.length < 2) return;
  var LX = -0.6, LY = -0.8;                 /* the one light, up-left */
  var lo = P.of(ramp, 0), mid = P.of(ramp, 2), hi = P.of(ramp, 4);
  var shadow = P.of('VOID', 0);
  var i, a, b, nx, ny, L, lit;

  /* Pass one: the shadow, offset by whole pixels. */
  ctx.lineCap = 'butt'; ctx.lineJoin = 'miter';
  ctx.strokeStyle = shadow; ctx.lineWidth = (3) * LW;
  ctx.beginPath();
  for (i = 0; i < pts.length; i++) {
    var sx = Math.round(this.px(pts[i].x)) + 2, sy = Math.round(this.py(pts[i].y)) + 3;
    if (i === 0) ctx.moveTo(sx, sy); else ctx.lineTo(sx, sy);
  }
  ctx.stroke();

  /* Pass two: the core. */
  ctx.strokeStyle = mid; ctx.lineWidth = (3) * LW;
  ctx.beginPath();
  for (i = 0; i < pts.length; i++) {
    var cx = Math.round(this.px(pts[i].x)), cy = Math.round(this.py(pts[i].y));
    if (i === 0) ctx.moveTo(cx, cy); else ctx.lineTo(cx, cy);
  }
  ctx.stroke();

  /* Pass three: a one-pixel rim, on whichever side faces the light. */
  ctx.lineWidth = (1) * LW;
  for (i = 0; i + 1 < pts.length; i++) {
    a = pts[i]; b = pts[i + 1];
    var dx = b.x - a.x, dy = b.y - a.y;
    L = Math.hypot(dx, dy); if (!L) continue;
    nx = -dy / L; ny = dx / L;
    lit = (nx * LX + ny * LY) > 0;
    var ox = (lit ? nx : -nx), oy = (lit ? ny : -ny);
    ctx.strokeStyle = lit ? hi : lo;
    ctx.beginPath();
    ctx.moveTo(Math.round(this.px(a.x) + ox * 1.5), Math.round(this.py(a.y) - oy * 1.5));
    ctx.lineTo(Math.round(this.px(b.x) + ox * 1.5), Math.round(this.py(b.y) - oy * 1.5));
    ctx.stroke();
  }
};

View.prototype.drawTable = function () {
  var ctx = this.ctx, t = this.g.table, i;
  var P = global.PBPal;
  var deckRamp = P ? P.deck(this.deck || 0).rail : 'BONE';
  /*
   * ON A PLATED DECK THE RAILS ARE ALREADY PAINTED. Drawing mine on
   * top gave every guide on the board a second, differently-coloured
   * copy a pixel or two off -- the plate was made FROM a screenshot
   * of this geometry, so the two agree closely enough that doubling
   * them reads as a printing error rather than as detail.
   *
   * What still gets drawn over the plate is everything that MOVES or
   * LIGHTS: flippers, the ball, bumpers, slings, targets, scoops.
   * A painting cannot show state.
   *
   * SO THE SKIP IS THE RAIL LOOP ONLY. Returning from the whole
   * function took the posts and the slingshots with it -- they are
   * drawn further down the same function -- and the harness caught
   * it at 0% while I was reading it as "the sling is the same colour
   * as the plate". Two plausible explanations for one zero, and the
   * wrong one cost three edits.
   */
  /* this.rails, not !this.plated: a plate IS the board, drawn or
     painted, and a second set of guides over a painted one is the
     scribble. See the three states above. */
  if (this.rails) for (i = 0; i < t.statics.length; i++) {
    var st = t.statics[i];
    if (!st.pts || st.pts.length < 2) continue;
    /* Metal guides take the deck's own rail ramp -- brown on the Pit,
       pale on the Crypt, gold on the Vault. It is the second largest
       coloured area after the field and it outlines every shot, so it
       is the strongest cue for which floor you are on after the floor
       itself. */
    /*
     * DUCT, not SINEW. Everything outside the guide list used to be
     * drawn in the PIT's rail ramp on every deck -- a red-brown --
     * and nobody saw it because decks one and two are plated and skip
     * this whole block. On the Reliquary, which is a material deck
     * and draws all its own geometry, it made 4,064 pixels of
     * #482424: red walls, red shell, red posts, on a board whose
     * brief is warm charcoal.
     *
     * A wall is not a guide. It takes a structural ramp and the deck's
     * own rail ramp stays for the things that outline a SHOT, which is
     * what that cue is for.
     */
    var ramp = (st.tag === 'orbit' || st.tag === 'spire' ||
                st.tag === 'lane-inner' || st.tag === 'lane-outer' ||
                st.tag === 'inlane' || st.tag === 'vane' ||
                st.tag === 'lane-sill' || st.tag === 'spire-gate') ? deckRamp : 'DUCT';
    this.drawRail(st.pts, ramp);
  }
  /*
   * THE CLIMB GATE IS DRAWN, because the painting does not show it.
   *
   * The apex opening is where the ball leaves one floor for the next,
   * and the art has no hole there at all -- sampled across the gate's
   * own x range the plate is unbroken structure. So the ball passed
   * through something that looked solid, reported as "the ball
   * doesn't line up with the hole at the top when transitioning".
   *
   * It is a throat cut through the roof, dark, with a lit lip either
   * side so it reads as an opening rather than a stain -- and it
   * BURNS while the kicker is firing, which is the one moment the
   * gate is actually open and the one thing no painting could show.
   */
  var Pg = global.PBPal;
  var open = (this.g.spireKick || 0) > 0;
  /*
   * AND ON A PAINTED DECK IT IS DRAWN ONLY WHILE IT IS OPEN.
   *
   * Two things were wrong with the version above, and the second one
   * was mine. "The ball doesn't line up with the top hole when
   * jettisoning to the next level" -- zoomed in, the apex carried TWO
   * flat dark bars with pale caps, one above the other, and the ball
   * passing between them.
   *
   * The loop draws every static tagged 'spire-gate', and the orbit-lane
   * fix added a SECOND one: the rail's half of the same shaft, tagged
   * the same way so it would obey the same one-way rule. One hole, two
   * bars. The rail arc carries its own tag now and pre-solve maps it
   * back, so physics is unchanged and the opening is drawn once.
   *
   * The remaining bar was the older mistake wearing a new hat. A flat
   * SHELL-0 stroke laid across a painting is exactly what the slingshot
   * comment below this one warns about, and what the scoop collar and
   * the scoop lip arc each turned out to be. The painting has real
   * structure at the apex; three pixels of flat grey over it does not
   * make a hole, it makes a bar.
   *
   * The first attempt at this kept a thin flare for the moment the
   * kicker fires. That was still wrong -- "what is that yellow
   * bracket? it's off putting" -- and it was wrong for the same reason
   * as the bar: the painting already has a hole there, and the ball
   * leaving through it IS the animation. Nothing needs to be drawn
   * over the art at all. The gate is drawn only on a deck with no
   * plate, where those arcs are the only hole there is.
   */
  if (Pg && this.g.table.statics && !this.plated) {
    var gy = 0;
    for (i = 0; i < t.statics.length; i++) {
      if (t.statics[i].tag === 'spire-gate' && t.statics[i].pts.length) {
        var gp = t.statics[i].pts;
        /* A FLARE, NOT A SLAB. EMBER 4 at three pixels was the same
           "too bright" this board has already been pulled up on twice;
           the kick lasts a third of a second and one dim pixel across
           the opening is plenty to say it just happened. */
        ctx.strokeStyle = Pg.of(open ? 'EMBER' : 'SHELL', open ? 3 : 0);
        ctx.lineWidth = (open ? 1 : 3) * LW;
        ctx.beginPath();
        ctx.moveTo(this.px(gp[0].x), this.py(gp[0].y));
        for (var gk = 1; gk < gp.length; gk++) {
          ctx.lineTo(this.px(gp[gk].x), this.py(gp[gk].y));
        }
        ctx.stroke();
        /* the two lips, so the dark reads as a cut and not a smudge */
        ctx.fillStyle = Pg.of(open ? 'EMBER' : 'MARROW', open ? 3 : 2);
        ctx.fillRect(Math.round(this.px(gp[0].x)),
                     Math.round(this.py(gp[0].y)) - 1, 1, 3);
        ctx.fillRect(Math.round(this.px(gp[gp.length - 1].x)),
                     Math.round(this.py(gp[gp.length - 1].y)) - 1, 1, 3);
      }
    }
  }

  /* Posts: a rubber sleeve on an iron pin, mounted through the board. */
  var P2 = global.PBPal;
  if (t.posts && P2 && !this.plated) for (i = 0; i < t.posts.length; i++) {
    var po = t.posts[i];
    /* MARROW, not ICHOR. "ICHOR 3-4 means LIT, never a surface, never
       decor" is this palette's own rule and a post at rest is a pin,
       not a lamp. Invisible until a material deck drew its posts. */
    this.disc(po.x, po.y, po.r, 'MARROW', false);
  }

  /* Slingshots: rubber, so they take the live ramp, and they flash a
     whole palette step rather than an alpha wash. */
  if (P2) for (i = 0; i < t.sling.length; i++) {
    var p = t.sling[i].pts, k;
    var litS = (this.g.slingFlash && this.g.slingFlash[i] > 0);
    /* The rubber that just fired recoils; the board does not. Same
       rule as the pops -- see kick(). */
    var ks = litS ? kick(this.g.slingFlash[i], 0.09) : null;
    if (ks) { ctx.save(); ctx.translate(ks[0], ks[1]); }
    /*
     * THE PLATE IS THE OBJECT AT REST. This is the whole rule for a
     * plated deck and it took being shown a zoomed screenshot to see
     * it: every flat grey shape the owner could pick out was one I
     * was painting over a modelled version of the same thing. A flat
     * fill next to a painting always loses, and the answer is not to
     * shade the fill better -- it is not to draw it.
     *
     * So nothing is drawn in its rest state. What gets drawn is what
     * the painting cannot say: a sling FIRING, a target KNOCKED
     * DOWN, a scoop LIT, a shoulder whose letter is collected, the
     * flippers and the ball, which move.
     */
    /*
     * ON A PLATED FLOOR A FIRING SLING IS A GLOW AND NOTHING ELSE.
     * The painting models the wedge; what it cannot say is the kick,
     * and a filled triangle laid over a sculpted one is the sticker
     * this whole file keeps learning not to draw.
     */
    if (this.plated) {
      if (litS) this.polyGlow(p, 'EMBER', 1);
      continue;
    }
    ctx.fillStyle = P2.of('VOID', 0);
    ctx.beginPath();
    ctx.moveTo(Math.round(this.px(p[0].x)) + 2, Math.round(this.py(p[0].y)) + 3);
    for (k = 1; k < p.length; k++) ctx.lineTo(Math.round(this.px(p[k].x)) + 2, Math.round(this.py(p[k].y)) + 3);
    ctx.closePath(); ctx.fill();
    ctx.beginPath();
    ctx.moveTo(Math.round(this.px(p[0].x)), Math.round(this.py(p[0].y)));
    for (k = 1; k < p.length; k++) ctx.lineTo(Math.round(this.px(p[k].x)), Math.round(this.py(p[k].y)));
    ctx.closePath();
    /*
     * A BONE WEDGE WITH A WET RIM, not a teal triangle.
     *
     * The slings were the loudest objects on the board and they were
     * spending the brand colour on two things that never change and
     * that the player is trying to AVOID. The reservation says it
     * plainly: ICHOR 3-4 means lit, and a slingshot at rest is not
     * lit. The rubber takes the chroma, and only while it fires.
     */
    /* Bone wedges, as in the reference sheet -- the only warm mid-dark
       this 36-grid palette has is an olive, and two of them at this
       size read as green, which is one of the colours the direction
       rules out. Bone is both correct and the safer failure. */
    /*
     * A RUBBER EDGE, OR THE SLING IS INVISIBLE.
     *
     * Sampling this object's colour out of the plate made it exactly
     * the shade the plate already has there -- so it was drawn, and
     * it differed from the board by nothing, and the harness read it
     * at 0%. A device the player is constantly being punished by has
     * to be on screen.
     *
     * The body stays the plate's own dark; the RUBBER is the part
     * that reads, which is also how a real slingshot is built: the
     * band is the only bright thing on it, and it flashes when it
     * fires.
     */
    ctx.fillStyle = P2.of('BAT', 1); ctx.fill();
    /* A sling IS an impact, so it may have the top of its ramp -- but
       for 0.09s, and one pixel wide like everything else. */
    ctx.strokeStyle = litS ? P2.of('ICHOR', 3) : P2.of('MARROW', 2);
    ctx.lineWidth = (1) * LW; ctx.stroke();
    if (ks) ctx.restore();
  }
};

/*
 * THE FEATURES. Drawn from the same records the physics was built
 * from, so a target that looks hittable is hittable.
 */
/*
 * A MOUNT AND A HARD SHADOW, on every object.
 *
 * These two cues are the whole difference between a machine and a
 * sticker album, and the failure mode when either is missing is
 * exactly "decals on wallpaper".
 *
 * The MOUNT is drawn into the BOARD, not onto the object: a squashed
 * ellipse in the deck's darkest step, wider than the object and half
 * as tall, so it reads as a hole in the playfield that the thing comes
 * out of. It is the cue people leave out.
 *
 * The SHADOW is the object's own silhouette, flat black, at a constant
 * (+2,+3) offset. No blur, no alpha. The CONSTANCY is the point -- the
 * same offset on every object is what makes the eye infer one light
 * above and to the left, and a soft shadow is the fastest way to stop
 * looking like sprite work.
 */
View.prototype.mount = function (x, y, r) {
  var ctx = this.ctx, P = global.PBPal;
  if (!P) return;
  ctx.fillStyle = P.of(P.deck(this.deck || 0).surface, 0);
  ctx.beginPath();
  ctx.ellipse(Math.round(this.px(x)), Math.round(this.py(y)) + 2,
              Math.round(r * PPU * 1.3), Math.round(r * PPU * 0.5), 0, 0, Math.PI * 2);
  ctx.fill();
};

View.prototype.disc = function (x, y, r, ramp, lit) {
  var ctx = this.ctx, P = global.PBPal;
  if (!P) return;
  var cx = Math.round(this.px(x)), cy = Math.round(this.py(y)), rr = Math.round(r * PPU);
  this.mount(x, y, r);
  ctx.fillStyle = P.of('VOID', 0);                    /* the hard shadow */
  ctx.beginPath(); ctx.arc(cx + 2, cy + 3, rr, 0, Math.PI * 2); ctx.fill();
  ctx.fillStyle = P.of(ramp, lit ? 3 : 1);
  ctx.beginPath(); ctx.arc(cx, cy, rr, 0, Math.PI * 2); ctx.fill();
  /* A rim that is dark on the shadow side and bright on the lit side,
     so the silhouette separates from the board whatever is behind it. */
  ctx.lineWidth = (1) * LW;
  ctx.strokeStyle = P.of(ramp, 0);
  ctx.beginPath(); ctx.arc(cx, cy, rr - 0.5, -0.6, Math.PI * 1.1); ctx.stroke();
  ctx.strokeStyle = P.of(ramp, lit ? 4 : 3);
  ctx.beginPath(); ctx.arc(cx, cy, rr - 0.5, Math.PI * 1.1, Math.PI * 2 - 0.6); ctx.stroke();
};

View.prototype.drawFeatures = function () {
  var ctx = this.ctx, t = this.g.table, i, S = this.s;

  /* Rollover lanes: painted INTO the board -- flush, no shadow, no
     mount, and lit from WITHIN rather than from above. That inversion
     is the whole trick: objects lit from the top-left and inserts lit
     from inside is what makes a board read as a physical machine with
     lamps under the plastic rather than as a drawing. */
  var Pi = global.PBPal;
  if (t.rollovers && Pi) for (i = 0; i < t.rollovers.length; i++) {
    var ro = t.rollovers[i];
    /*
     * AN UNLIT INSERT IS NOT AN OBJECT, IT IS A HOLE IN THE PLASTIC.
     *
     * The plate paints the lanes; drawing a red bezel with a yellow
     * bar in it over them put three flat lozenges across the top of
     * the board that belonged to no material on it. An insert's whole
     * job is to be dark until it means something -- that is why a
     * real one is under the playfield -- so it is simply not there
     * until its lane is collected.
     */
    /*
     * AN UNLIT INSERT IS NEVER DRAWN, on any deck.
     *
     * This was gated on `plated`, so a material deck put the red
     * bezels back across the top of the board -- the "old stuff" still
     * showing on level 3. The reasoning above has nothing to do with
     * whether the art is a painting or a texture: an insert's whole
     * job is to be dark until it means something, because a real one
     * is under the playfield.
     */
    if (!ro.lit) continue;
    var rx = Math.round(this.px(ro.x)), ry = Math.round(this.py(ro.y));
    ctx.strokeStyle = Pi.of('EMBER', 1); ctx.lineWidth = (1) * LW;
    ctx.beginPath(); ctx.ellipse(rx, ry, Math.round(ro.r * PPU * 0.8), Math.round(ro.r * PPU * 1.5), 0, 0, Math.PI * 2); ctx.stroke();
    ctx.fillStyle = Pi.of('EMBER', 3);
    ctx.fillRect(rx - 1, ry - 2, 2, 4);
  }

  /* The spinner: a brass blade, drawn as whole pixels rather than
     through ctx.rotate(), because the hardware could not rotate and a
     rotated sprite resamples into a smear. */
  if (t.spinners && Pi) for (i = 0; i < t.spinners.length; i++) {
    var sp = t.spinners[i];
    /* A spinner at rest is in the plate. What the plate cannot show
       is the blade turning, which is the only time it is worth
       looking at. */
    if (this.plated && !(sp.spin > 0)) continue;
    var sx = Math.round(this.px(sp.x)), sy = Math.round(this.py(sp.y));
    var hl = Math.round(sp.len * PPU / 2);
    var vert = Math.abs(Math.cos(sp.ang)) < 0.5;
    ctx.fillStyle = Pi.of('VOID', 0);
    if (vert) ctx.fillRect(sx - 1 + 2, sy - hl + 3, 3, hl * 2);
    else ctx.fillRect(sx - hl + 2, sy - 1 + 3, hl * 2, 3);
    ctx.fillStyle = Pi.of('BONE', 2);
    if (vert) ctx.fillRect(sx - 1, sy - hl, 3, hl * 2);
    else ctx.fillRect(sx - hl, sy - 1, hl * 2, 3);
    ctx.fillStyle = Pi.of('BONE', 3);
    if (vert) ctx.fillRect(sx - 1, sy - hl, 1, hl * 2);
    else ctx.fillRect(sx - hl, sy - 1, hl * 2, 1);
  }

  /*
   * A PANEL NEVER DRAWS ACROSS A HOLE.
   *
   * The targets are rectangles and some of them overlap the saucer
   * they flank, so a knocked-down panel drew its straight inner edge
   * clean across the round mouth -- "they show the edge of the
   * rectangle when it should be a rounded edge."
   *
   * Clipping is the whole fix and it costs nothing: the drawable
   * region becomes the board MINUS every saucer on it, so the panel's
   * edge follows the hole's curve by construction rather than by
   * anyone computing an arc. The reverse winding plus the even-odd
   * rule is what punches the circles out of the rectangle.
   *
   * It also means this cannot come back if a saucer moves or a new
   * one is added -- there is no geometry here that knows where the
   * holes are, it just asks them.
   */
  ctx.save();
  if (t.scoops && t.scoops.length) {
    ctx.beginPath();
    ctx.rect(0, 0, this.nw, this.nh);
    for (var hs = 0; hs < t.scoops.length; hs++) {
      var hsc = t.scoops[hs];
      var hcx = this.px(hsc.x), hcy = this.py(hsc.y);
      var hcr = hsc.r * PPU * 1.45;         /* the painted mouth, not the sensor */
      ctx.moveTo(hcx + hcr, hcy);
      ctx.arc(hcx, hcy, hcr, 0, Math.PI * 2, true);
    }
    ctx.clip('evenodd');
  }

  /* Drop targets: solid while up, a dark slot once dropped, so the
     bank's progress is readable from across the room. */
  if (t.banks) for (var id in t.banks) {
    var bank = t.banks[id];
    for (i = 0; i < bank.targets.length; i++) {
      var tg = bank.targets[i], p = tg.pts;
      /* A standing target is in the plate already; what the plate
         cannot show is one that has been knocked down. */
      if (this.plated && !tg.down && !this.omits.drop) continue;
      ctx.beginPath();
      ctx.moveTo(this.px(p[0].x), this.py(p[0].y));
      for (var k = 1; k < p.length; k++) ctx.lineTo(this.px(p[k].x), this.py(p[k].y));
      ctx.closePath();
      /* Down is a SLOT, not a faded target: the face is gone and what
         is left is the hole it went into. Up is bone with an iron
         edge, and a one-pixel lit top so a bank of five reads as five
         objects standing up rather than one pale shape. */
      /*
       * OFF THE BOARD'S OWN PALETTE, for the reason the U target is --
       * see plateTone. MARROW 2 was chosen against a board that has
       * since been repainted twice, and the render harness caught it
       * the moment the third set landed: "a drop target bank is on
       * screen, lit 12%". Twelve per cent of an object is twelve per
       * cent there. A standing target is the floor's own bone and a
       * flattened one is its own shadow, whatever the floor is.
       */
      /*
       * ON A PAINTED FLOOR A DROP TARGET IS A PIECE OF THAT FLOOR --
       * see liftPanel. A filled polygon in any colour is a geometric
       * shape laid on a photograph, which is the thing coming off this
       * table everywhere else; a target cut from the board under it is
       * the same metal, lit the same way, standing proud of itself.
       *
       * STANDING, it sits over its own shadow. DOWN, it is the same
       * plate pushed INTO the board: no shadow, dimmed, nudged down
       * and right. Flattened without inventing a colour for it.
       */
      if (this.plated && Pi) {
        var pid = 'drop:' + Math.round(p[0].x * 100) + ':' + Math.round(p[0].y * 100);
        var dp = this.liftPanel(pid, p);
        if (dp) {
          ctx.save();
          if (!tg.down) {
            ctx.fillStyle = 'rgba(0,0,0,0.55)';
            ctx.beginPath();
            ctx.moveTo(this.px(p[0].x) + 3, this.py(p[0].y) + 4);
            for (k = 1; k < p.length; k++) ctx.lineTo(this.px(p[k].x) + 3, this.py(p[k].y) + 4);
            ctx.closePath(); ctx.fill();
          }
          ctx.beginPath();
          ctx.moveTo(this.px(p[0].x), this.py(p[0].y));
          for (k = 1; k < p.length; k++) ctx.lineTo(this.px(p[k].x), this.py(p[k].y));
          ctx.closePath(); ctx.clip();
          if (tg.down) ctx.globalAlpha = 0.45;
          ctx.drawImage(dp.cv, dp.x + (tg.down ? 2 : 0), dp.y + (tg.down ? 3 : 0));
          ctx.restore();
          continue;
        }
      }
      if (tg.down) {
        ctx.fillStyle = this.plateTone(0.08, Pi ? Pi.of('SHELL', 0) : '#05080c'); ctx.fill();
        ctx.strokeStyle = this.plateTone(0.30, Pi ? Pi.of('SHELL', 1) : '#0b1118');
      } else {
        ctx.fillStyle = this.plateTone(0.96, Pi ? Pi.of('MARROW', 2) : '#c8d2d8'); ctx.fill();
        ctx.strokeStyle = this.plateTone(0.10, Pi ? Pi.of('SHELL', 0) : '#243038');
      }
      ctx.lineWidth = (1) * LW; ctx.stroke();
      if (!tg.down && Pi) {
        ctx.fillStyle = this.plateTone(1.00, Pi.of('MARROW', 3));
        var tlo = p[0], thi = p[0];
        for (k = 1; k < p.length; k++) {
          if (p[k].y > tlo.y) tlo = p[k];
          else if (p[k].y === tlo.y && p[k].x > tlo.x) thi = p[k];
        }
        for (k = 0; k < p.length; k++) if (p[k] !== tlo && p[k].y === tlo.y) thi = p[k];
        ctx.fillRect(Math.round(this.px(Math.min(tlo.x, thi.x))),
                     Math.round(this.py(tlo.y)),
                     Math.max(1, Math.round(Math.abs(thi.x - tlo.x) * PPU)), 1);
      }
    }
  }
  ctx.restore();

  /* Standups, lit when their SKULL letter is collected. */
  if (t.standups) for (i = 0; i < t.standups.length; i++) {
    var su = t.standups[i], q = su.pts;
    /*
     * A DRAWN PANEL MAY SIT OFF ITS COLLIDER, and only the drawing
     * moves. "The U overlay needs to move... so that the edge is
     * hugging the edge of the mechanical lung and so the inner edge
     * lines up with the rail."
     *
     * The collider is tuned against the ball and the painting is a
     * composition; where the two want different places, the painting
     * gives way last. So the lifted plate is offset here and the
     * fixture underneath never knows -- a target still catches a ball
     * exactly where it always did.
     */
    var pn = PANEL_NUDGE[Pinball.baseId(su.id)];
    /* A knocked target rocks on its spring, and only that target.
       It rides the same copied point list the art offset uses, so
       nothing else on the board is translated to say it. */
    var kt = (this.g.letterFlash && this.g.letterFlash[su.id] > 0)
      ? kick(this.g.letterFlash[su.id], 0.12) : null;
    if (pn || kt) {
      var ox = (pn ? pn[0] : 0) + (kt ? kt[0] / PPU : 0);
      var oy = (pn ? pn[1] : 0) - (kt ? kt[1] / PPU : 0);
      q = [];
      for (var qq = 0; qq < su.pts.length; qq++) {
        q.push({ x: su.pts[qq].x + ox, y: su.pts[qq].y + oy });
      }
    }
    /*
     * THE SKULL IS A SPRITE, cut out of the owner's own mockup --
     * "where is the skull? can't you cut it out and render it?" A
     * polygon filled from a ramp was a grey blob; the thing the whole
     * floor is about has to look like what it is.
     *
     * Sized from its own collision box, so the picture and the thing
     * the ball hits are the same object.
     */
    if (/^skull/.test(su.id)) {
      /*
       * TWO PAINTINGS, AND THE HALFWAY HIT PICKS THE SECOND. The
       * damage state is a thing the player sees rather than a counter
       * they read -- the eye sockets catch fire and the jaw comes open
       * -- so the switch lives here and nowhere else.
       */
      var SKS = global.PBSprite;
      var gg = this.g, hurt = (gg.wardenHits || 0) >= ((gg.SKULL_HP || 8) >> 1);
      var ksp = SKS && (hurt ? (SKS.get('skullHurt') || SKS.get('skull'))
                             : SKS.get('skull'));
      if (ksp) {
        var qx0 = q[0].x, qx1 = q[0].x, qy0 = q[0].y, qy1 = q[0].y;
        for (var qk = 1; qk < q.length; qk++) {
          if (q[qk].x < qx0) qx0 = q[qk].x; if (q[qk].x > qx1) qx1 = q[qk].x;
          if (q[qk].y < qy0) qy0 = q[qk].y; if (q[qk].y > qy1) qy1 = q[qk].y;
        }
        /*
         * SCALED BY HEIGHT AND CENTRED, not stretched to the collision
         * box. The damaged painting is wider than the skull because
         * the fire sprays past the temples, and fire is not something
         * the ball should bounce off -- so the picture is allowed to
         * overhang the shape sideways, and both states keep the one
         * frame they were cut from.
         */
        var kh = (qy1 - qy0) * PPU, kw = kh * (ksp.width / ksp.height);
        var kcx = this.px((qx0 + qx1) / 2), kcy = this.py(qy1) + kh / 2;
        /*
         * AND IT ROCKS WHEN IT IS STRUCK.
         *
         * "The hits on the warden's skull do not react. The head
         * doesn't shake when you hit the warden." It was drawn at a
         * fixed point whatever was happening to it, so eight hits on
         * the biggest target on the table looked exactly like eight
         * hits on nothing.
         *
         * The engine owns the number -- wardenKnock() -- because the
         * hit is a rule and the renderer only ever reads state. The
         * offset is in world units, so it is the same recoil at every
         * zoom.
         */
        var knk = gg.wardenKnock && gg.wardenKnock();
        if (knk) {
          kcx += knk[0] * PPU;
          kcy -= knk[1] * PPU;
          kw  *= knk[2];
          kh  *= knk[2];
        }
        /*
         * AND IT COMES APART ON SCREEN.
         *
         * The death is drawn as the painting itself in nine wedges,
         * thrown outward from the centre and turned a little as they
         * go -- not a particle system and not a second asset. The
         * reason is that a boss should be destroyed, not replaced by
         * an effect: the thing flying apart has to be recognisably
         * the thing that was standing there, and the only way to
         * guarantee that is to cut the frame you were already
         * drawing.
         *
         * The resurrection is the same function with the spread
         * running backwards, which is why it is one number: the
         * wedges come back to exactly where they left, because they
         * are the same wedges.
         */
        var ph = gg.wphase;
        /* THE CRYPT IS EMPTY FOR THE WHOLE QUAKE. The pieces are
           gone, nothing is drawn, and the only thing happening is the
           board shaking harder every frame -- which is the beat. A
           25%-alpha ghost of the skull hanging there through it would
           undo the one thing the pause is for. */
        if (ph === 'quake') continue;
        if (ph) {
          var spread = (ph === 'die')
            ? 1 - Math.max(0, gg.wtime) / (gg.WARDEN_DIE || 1.5)
            : Math.max(0, gg.wtime) / (gg.WARDEN_RISE || 1.1);
          this.shatter(ksp, kcx, kcy, kw, kh, spread, ph === 'die');
          continue;
        }
        ctx.drawImage(ksp, Math.round(kcx - kw / 2),
                      Math.round(kcy - kh / 2), Math.round(kw), Math.round(kh));
        continue;
      }
    }
    /* The engine's map, not a second copy of it -- this one still
       said coinL and coinR, two targets that stopped existing when
       the Vault was rebuilt. See baseId for the same lesson. */
    var suLetter = Pinball.STANDUP_LETTER[Pinball.baseId(su.id)] || null;
    var litLetter = suLetter && this.g.letters && this.g.letters[suLetter];
    /*
     * ON A PLATED DECK AN UNLIT STANDUP IS NOT DRAWN AT ALL.
     *
     * The plate already paints this -- the cowl either side of the
     * mouth is in the picture, modelled, with its own shading. Two
     * flat polygons laid over it were the only elements on the board
     * the owner could still pick out as flat, and the reason is that
     * they were the only things competing with a painting instead of
     * sitting in it.
     *
     * A painting cannot show STATE, which is the whole reason
     * anything is drawn over it. So the shoulder appears exactly
     * when it has something to say: its SKULL letter is collected.
     * The rest of the time the plate is the art, as it should be.
     */
    /*
     * A COLLECTED LETTER FLASHES, IT DOES NOT STAY LIT.
     *
     * Drawn whenever the letter was held, the rim never went away --
     * reported as "stuck outlines on impact", which is exactly what a
     * permanent outline on a painted board looks like. Standing state
     * belongs in the HUD, where the goal line now reads it; the
     * playfield only ever shows what is happening RIGHT NOW.
     */
    var flash = (this.g.letterFlash && this.g.letterFlash[su.id] > 0);
    if (this.plated && !flash && !this.omits.standup) continue;
    if (!this.omits.standup) litLetter = flash;

    /*
     * A COLLECTED LETTER IS A LAMP, NOT A COAT OF PAINT.
     *
     * Flood-filling the shape in ICHOR made the two biggest objects
     * on the Pit solid brand-teal the moment S and K were collected
     * -- reported from the live page as "the panels are turning
     * green". The reservation says it outright: ICHOR 3-4 means LIT
     * and is never a surface, and a slab is 1.15 by 1.08, which is
     * about as much surface as this board has.
     *
     * On a plated deck the object is already painted underneath, so
     * being lit means an OUTLINE and nothing else. The plate shows
     * through and the teal stays a signal.
     */
    if (this.plated && Pi) {
      ctx.beginPath();
      ctx.moveTo(this.px(q[0].x), this.py(q[0].y));
      for (var jj = 1; jj < q.length; jj++) ctx.lineTo(this.px(q[jj].x), this.py(q[jj].y));
      ctx.closePath();
      /*
       * AND THE RIM IS BONE, NOT TEAL.
       *
       * Cutting the flood fill left a green outline, and the owner's
       * eye is right about it: on a board that is warm near-black
       * from edge to edge, the brand colour reads as a sticker
       * whatever shape it is drawn in. The palette's reservation said
       * ICHOR means LIT, and that rule was written before the board
       * became a painting -- a lit object here is one the LIGHT has
       * found, so it brightens in the material it is made of.
       */
      /*
       * A FLASH IS A GLOW, AND A TARGET THE ART LEAVES OUT STILL GETS
       * A BODY.
       *
       * The rim this replaces was a stroked outline of the collision
       * polygon, which on a five-colour board read as the object
       * lighting up and on a photograph reads as a wireframe laid over
       * a sculpture. The painting already models the target; being hit
       * is the one thing it cannot say, and light says it.
       *
       * The BODY stays where the art has no target to model -- see
       * plateTone -- because that is not a flash, it is the object.
       */
      if (this.omits.standup) {
        var pan = this.liftPanel(su.id, q);
        if (pan) {
          /* its own shadow first, so the plate has somewhere to stand */
          ctx.save();
          ctx.fillStyle = 'rgba(0,0,0,0.55)';
          ctx.beginPath();
          ctx.moveTo(this.px(q[0].x) + 3, this.py(q[0].y) + 4);
          for (var sk = 1; sk < q.length; sk++) {
            ctx.lineTo(this.px(q[sk].x) + 3, this.py(q[sk].y) + 4);
          }
          ctx.closePath(); ctx.fill();
          /* then the lifted plate, clipped to the target's own shape */
          ctx.beginPath();
          ctx.moveTo(this.px(q[0].x), this.py(q[0].y));
          for (sk = 1; sk < q.length; sk++) ctx.lineTo(this.px(q[sk].x), this.py(q[sk].y));
          ctx.closePath(); ctx.clip();
          ctx.drawImage(pan.cv, pan.x, pan.y);
          ctx.restore();
        }
      }
      if (flash) this.polyGlow(q, 'EMBER', 1);
      continue;
    }

    ctx.beginPath();
    ctx.moveTo(this.px(q[0].x), this.py(q[0].y));
    for (var j = 1; j < q.length; j++) ctx.lineTo(this.px(q[j].x), this.py(q[j].y));
    ctx.closePath();
    /*
     * A DARK BODY WITH A LIT FACE -- not a dark body with a lit
     * one-pixel edge, which is what I tried first and which the
     * render harness correctly refused.
     *
     * The harness asks whether a pixel belongs to the floor's palette,
     * and on a near-monochrome board that is a sharper question than
     * it was: VOID now owns the whole neutral dark range, so painting
     * an object in a dark neutral paints it in the GROUND. A single
     * lit pixel along the top is not an answer either -- thirteen
     * pixels in a 169-pixel probe is eight per cent, and an object
     * that is eight per cent visible is eight per cent there.
     *
     * Every object in Grok's sheet is built the same way and it is
     * the oldest trick there is: a dark body, and a LIT FACE taking
     * the top third. Two bands, both of them proper area.
     */
    ctx.fillStyle = Pi ? Pi.of(litLetter ? 'ICHOR' : 'SHELL', litLetter ? 2 : 1)
                       : (litLetter ? '#00c8a0' : '#2a4152');
    ctx.fill();
    /* the lit face: the same silhouette, clipped to its upper third */
    var qy = q[0].y, qlo = q[0].y;
    for (j = 1; j < q.length; j++) { if (q[j].y > qy) qy = q[j].y; if (q[j].y < qlo) qlo = q[j].y; }
    ctx.save();
    ctx.beginPath();
    ctx.rect(0, this.py(qy) - 1, this.nw, Math.max(2, (qy - qlo) * PPU * 0.42));
    ctx.clip();
    ctx.beginPath();
    ctx.moveTo(this.px(q[0].x), this.py(q[0].y));
    for (j = 1; j < q.length; j++) ctx.lineTo(this.px(q[j].x), this.py(q[j].y));
    ctx.closePath();
    ctx.fillStyle = Pi ? Pi.of(litLetter ? 'ICHOR' : 'SHELL', litLetter ? 4 : 3) : '#3c5468';
    ctx.fill();
    ctx.restore();
    /* and the outline, in the ground's own black, so it reads as
       standing proud of the floor rather than painted on it */
    ctx.beginPath();
    ctx.moveTo(this.px(q[0].x), this.py(q[0].y));
    for (j = 1; j < q.length; j++) ctx.lineTo(this.px(q[j].x), this.py(q[j].y));
    ctx.closePath();
    ctx.strokeStyle = Pi ? Pi.of('SHELL', 0) : '#000';
    ctx.lineWidth = (1) * LW; ctx.stroke();
  }

  /*
   * Pop bumpers, in the deck's accent ramp, with the skull cut out of
   * the cap in the ramp's darkest step rather than in a separate
   * colour. The flash is a whole palette step, not an alpha wash --
   * rgba over a tiled board is a different colour over every tile,
   * which is exactly what a five-colour palette exists to prevent.
   */
  var P = global.PBPal;
  if (t.bumpers && P) {
    var selfB = this;
    this.onGrid(RETRO[this.deck || 0], function () { selfB.drawBumpers(t, P); });
  }

  /*
   * The scoops: a hole, and the hole is the point. A real scoop is
   * read as a HOLE because its near lip is lit and its far lip is in
   * shadow -- the eye reads that pair as depth before it reads
   * anything else. So: an iron collar, a lit lower arc, and the void
   * inside. When the scoop will do something the collar goes EMBER and
   * a lamp burns in the throat.
   */
  if (t.scoops && Pi) for (i = 0; i < t.scoops.length; i++) {
    var sc = t.scoops[i];
    /*
     * ONE SCOOP IS THE SHOT, not all of them.
     *
     * This used to read `vaultOpen || lockLit || multiball || mode`
     * and apply it to EVERY scoop in the list. vaultOpen goes true
     * within two seconds of every game, so every hole on the board
     * burned, for almost the whole game, in EMBER -- which is gold,
     * on a board whose brief says explicitly not gold. The engine
     * answers this now, by the same priority the goal line uses, so
     * the lamp and the text cannot disagree.
     */
    /* THE LAMP SITS IN THE PAINTED HOLE, NOT THE PHYSICS ONE --
       "off center!", and measured, it was. The offsets and how they
       were taken are HOLD_NUDGE, which is the engine's own table. */
    var aoff = this.plated ? scoopArt(sc.id) : [0, 0];
    var lid = this.g.litScoop ? this.g.litScoop() : null;
    var live = lid && Pinball.baseId(sc.id) === lid;
    /* The plate paints every hole on this board with its own near
       lip and far lip. Drawing a collar over one only flattens it;
       what it cannot paint is the hole being LIT. */
    /*
     * A HOLE THE ART DOES NOT PAINT GETS A PHOTOGRAPH OF ONE.
     *
     * "No more black color overlays for vestibules. And the main black
     * hole can go away on level 2 because there is now depth
     * underneath in the background."
     *
     * So omits.scoop is a LIST now, not a flag. The Gallery paints its
     * mouth -- a real port with a lip and a shadow in it -- and does
     * not paint its vestibule, and one boolean cannot say that: it
     * either drew a collar over a photographed port or left a lock
     * hole as bare board. Named per shot, each hole gets what it is
     * missing and nothing it is not.
     */
    var sbase = Pinball.baseId(sc.id);
    var omitted = this.omits.scoop === true ||
                  (this.omits.scoop && this.omits.scoop.indexOf &&
                   this.omits.scoop.indexOf(sbase) >= 0);
    if (this.plated) {
      var cxp = this.px(sc.x + aoff[0]), cyp = this.py(sc.y + aoff[1]);
      var thr = this.omits.throat &&
                this.omits.throat.indexOf && this.omits.throat.indexOf(sbase) >= 0;
      if (omitted || thr) {
        /* `hole` brings its own lip, for a saucer the art does not
           draw at all. `throat` is the inside only, for one whose
           ring IS painted and whose depth is not. */
        var hsp = global.PBSprite && global.PBSprite.get(thr ? 'throat' : 'hole');
        if (hsp) {
          var hd = Math.round(sc.r * PPU * (thr ? 1.95 : 2.9));
          ctx.drawImage(hsp, Math.round(cxp - hd / 2), Math.round(cyp - hd / 2), hd, hd);
        }
      }
      /* lit is light, on a painted hole and a lifted one alike */
      if (live) this.hitGlow(sc.x + aoff[0], sc.y + aoff[1], sc.r * 1.7, 'EMBER',
                             0.55 + 0.45 * this.breath());
      continue;
    }
    var cx = Math.round(this.px(sc.x + aoff[0])), cy = Math.round(this.py(sc.y + aoff[1]));
    var cr = Math.max(3, Math.round(sc.r * PPU * 1.35));
    /*
     * A BLACK DISC IS NOT A HOLE, it is a sticker. What makes the eye
     * read depth is the LIP PAIR: the near lip lit, the far lip in
     * shadow, with the dark between them. So the collar is drawn as
     * two arcs of different value rather than one ring, and the throat
     * is only as wide as it has to be -- the old version filled the
     * whole collar with VOID and came out as a black blob the size of
     * the centre slab.
     */
    /*
     * ON A PLATED DECK, LIGHTING A HOLE IS A LAMP AND NOTHING ELSE.
     *
     * The collar below is for a deck with no painting of its own. The
     * first pass at this stopped drawing the SHELL disc and the VOID
     * throat over the painted hole but KEPT the lip arc, and the lip
     * arc was the same mistake one size smaller: "the highlight on the
     * panels around the hole doesn't match the shape, the edge bleeds
     * over the hole."
     *
     * It cannot match. The arc is a circle of radius sc.r * 1.35 about
     * the scoop's physics centre; the painted hole is whatever shape
     * the painting gave it, at whatever size, and the two were never
     * going to agree. The painting already draws that hole's near and
     * far lip better than one stroked arc can. So where there is a
     * plate, the only thing added is the thing a painting cannot say:
     * that the hole is LIT.
     */
    /* Only skip the collar where the PAINTING draws the hole. Where
       it does not -- level 2 -- the full hole has to be built here or
       a lit scoop is a gold dot sitting on bare board. */
    if (this.plated && !this.omits.scoop) {
      var plr = Math.max(1, Math.round(cr * 0.38));
      ctx.fillStyle = Pi.of('EMBER', this.breath() > 0.5 ? 3 : 2);
      ctx.beginPath(); ctx.arc(cx, cy + 1, Math.max(1, plr - 2), 0, Math.PI * 2); ctx.fill();
      continue;
    }
    /* No plate here, so this deck's holes ARE these arcs. */
    ctx.fillStyle = Pi.of('SHELL', 0);           /* the far lip, in shadow */
    ctx.beginPath(); ctx.arc(cx, cy, cr, 0, Math.PI * 2); ctx.fill();
    /* the near lip: one pixel, and a step down from the top of the
       ramp -- see View.prototype.breath */
    ctx.strokeStyle = Pi.of(live ? 'EMBER' : 'DUCT', 3); ctx.lineWidth = (1) * LW;
    ctx.beginPath(); ctx.arc(cx, cy, cr - 1, 0.18, Math.PI - 0.18); ctx.stroke();
    ctx.fillStyle = Pi.of('VOID', 0);            /* the throat */
    ctx.beginPath(); ctx.arc(cx, cy - 1, Math.max(2, cr - 3), 0, Math.PI * 2); ctx.fill();
    if (live) {
      /*
       * A LAMP IN THE THROAT, not a filled disc. Flooding the whole
       * throat with EMBER turned a hole into a coin -- a flat gold
       * circle the size of the collar, which is the single most
       * off-brief thing that can appear on this board. A small lamp
       * deep in the dark reads as a hole with something burning at
       * the bottom of it, which is what it is.
       */
      var lr = Math.max(1, Math.round(cr * 0.38));
      ctx.fillStyle = Pi.of('EMBER', 1);
      ctx.beginPath(); ctx.arc(cx, cy + 1, lr, 0, Math.PI * 2); ctx.fill();
      /* and the core swells between two steps rather than sitting on
         the brightest one for as long as the shot stays lit */
      ctx.fillStyle = Pi.of('EMBER', this.breath() > 0.5 ? 3 : 2);
      ctx.beginPath(); ctx.arc(cx, cy + 1, Math.max(1, lr - 2), 0, Math.PI * 2); ctx.fill();
    }
  }
};

/*
 * A FLIPPER IS TWO FIXTURES NOW, AND THIS HAS TO LOOK FOR THE RIGHT
 * ONE.
 *
 * Box2D PREPENDS fixtures, so getFixtureList() returns the most
 * recently added -- which, once the round tip cap was added, is the
 * CIRCLE. Circles have no m_vertices, so reading .length off it threw,
 * draw() aborted part-way, and every flipper and every ball stopped
 * being drawn. The physics was perfect and the bottom of the table
 * was blank.
 *
 * Nothing caught it: the harnesses never render, and I did not look at
 * the screen before shipping. A screenshot would have taken a minute.
 */
View.prototype.drawFlipper = function (f) {
  var ctx = this.ctx;
  var b = f.body, p = b.getPosition(), a = b.getAngle();

  /*
   * THE BAT IS CUT OUT OF THE PAINTING, not drawn to resemble it.
   *
   * Every attempt to draw a flipper that belonged on this board failed
   * the same way -- "the paddle, ball, and overlays are flat graphics
   * that stick out like sore thumbs" -- because a polygon filled from
   * a five-step ramp cannot carry the grain, the pitting and the
   * bevel that every painted object beside it has. The fix was the
   * owner's: sample them from the art.
   *
   * So the sprite IS the painted bat, lifted at the pixel position the
   * physics says it occupies, and rotated about its own hinge. It is
   * made of the board's material by construction rather than by
   * anyone matching colours to it, and it cannot drift out of style
   * when the art is redrawn.
   *
   * ROTATION IS RELATIVE TO THE ANGLE IT WAS PAINTED AT. The art shows
   * the bat at rest, so drawing at any angle is a turn of exactly
   * (current - rest) about the pivot. The light baked into it turns
   * with the bat, which is what happens to a real one.
   *
   * It falls through to the drawn version whenever the sprite is not
   * there -- no Image, data URL still decoding, first frame -- because
   * a missing flipper is the one thing this cannot ship.
   */
  var SP = global.PBSprite;
  var spr = SP && SP.get('batL');
  if (spr) {
    var piv = SP.pivot('batL');
    var k = PPU / SP.perUnit();            /* source pixels -> buffer pixels */
    /*
     * ONE SPRITE, MIRRORED FOR THE RIGHT HAND.
     *
     * Cutting both bats out of the art gave two that did not match --
     * the right lost its pivot ring to the flood fill and arrived a
     * ragged taper. They ARE mirror images in the painting, so taking
     * one and flipping it is both smaller and the only way the two can
     * be guaranteed to agree.
     *
     * Flipping x also flips the sense of rotation, so the right bat is
     * drawn as the LEFT bat at the mirrored angle -a. At rest that is
     * -(+0.497) = the left's own rest angle, so the turn is zero and
     * the sprite lands exactly as painted -- which is the check that
     * says the mirror is right.
     */
    var mir = f.side < 0 ? 1 : -1;
    ctx.save();
    ctx.translate(this.px(p.x), this.py(p.y));
    ctx.scale(mir, 1);
    ctx.rotate(-(a * mir - SP.REST));
    ctx.scale(k, k);
    ctx.drawImage(spr, -piv[0], -piv[1]);
    ctx.restore();
    return;
  }
  var verts = null, cap = null;
  for (var fx = b.getFixtureList(); fx; fx = fx.getNext()) {
    var sh = fx.getShape();
    if (sh.m_vertices) verts = sh.m_vertices;
    else cap = sh;                       /* the rubber round at the tip */
  }
  if (!verts) return;
  var Pi = global.PBPal;
  var ramp = 'FLIP';
  var self = this;

  /* The bat is drawn three times: once as its own hard shadow, once
     as the body, once as the lit upper edge. A gradient was wrong
     here -- a five-step ramp cannot hold a gradient, so the ramp has
     to be spent as BANDS, and a bat is two bands: struck by the lamp,
     and not. */
  function bat(dx, dy, fill, edge) {
    ctx.save();
    ctx.translate(self.px(p.x) + dx, self.py(p.y) + dy);
    ctx.rotate(-a);                      /* world y flips, so does the angle */
    ctx.beginPath();
    for (var i = 0; i < verts.length; i++) {
      var vx = verts[i].x * self.s, vy = -verts[i].y * self.s;
      if (i === 0) ctx.moveTo(vx, vy); else ctx.lineTo(vx, vy);
    }
    ctx.closePath();
    ctx.fillStyle = fill; ctx.fill();
    if (cap) {
      ctx.beginPath();
      ctx.arc(cap.m_p.x * self.s, -cap.m_p.y * self.s, cap.m_radius * self.s, 0, Math.PI * 2);
      ctx.fill();
    }
    if (edge) {
      ctx.strokeStyle = edge; ctx.lineWidth = (1) * LW;
      ctx.beginPath();
      for (var j = 0; j < verts.length; j++) {
        var ex = verts[j].x * self.s, ey = -verts[j].y * self.s;
        if (j === 0) ctx.moveTo(ex, ey); else ctx.lineTo(ex, ey);
      }
      ctx.closePath(); ctx.stroke();
      if (cap) {
        ctx.beginPath();
        ctx.arc(cap.m_p.x * self.s, -cap.m_p.y * self.s, cap.m_radius * self.s, 0, Math.PI * 2);
        ctx.stroke();
      }
    }
    ctx.restore();
  }

  if (Pi) {
    /*
     * A DARK BODY WITH ONE LIT EDGE, which is the board's own
     * language and the opposite of what this was doing.
     *
     * The bat was filled with the BRIGHTEST step of its ramp and
     * outlined in near-black -- a pale slab with a hard border, which
     * is exactly how it read once the board behind it had real
     * relief: "the paddle, ball, and overlays are flat graphics that
     * stick out like sore thumbs."
     *
     * Every rail in the painting is a dark mass with a single bright
     * line where the light catches its top. The bat gets the same
     * treatment -- mid-tone body, and the lit top edge below does the
     * work of saying where it is. It still lifts a step when held, so
     * the control stays readable, which is the one thing a flipper
     * may never trade away.
     *
     * The drop shadow scales too; at 2 by 3 literal pixels it had
     * vanished under a bat seventy pixels long.
     */
    bat(2 * LW, 3 * LW, Pi.of('SHELL', 0), null);
    bat(0, 0, Pi.of(ramp, f.held ? 3 : 2), Pi.of('SHELL', 0));

    /*
     * THE LIT EDGE IS AN EDGE OF THE BAT, NOT A BOX ON THE SCREEN.
     *
     * It used to be the whole silhouette redrawn one pixel up and
     * clipped to a fixed screen-space rectangle around the pivot. A
     * rectangle does not rotate with the bat, so as the flipper swept
     * the clip cut it somewhere different every frame -- reported as
     * "half of the flipper is dark and the other half is bright
     * green". The green was the second half of the same bug: a held
     * flipper took the ICHOR ramp, which is the brand teal, on a
     * board that has no teal anywhere else.
     *
     * The light comes from above, so the lit edge is simply the
     * polygon edge whose midpoint sits highest in the bat's OWN
     * frame. That rotates with it because it is part of it.
     */
    var hi = -1e9, ha = null, hb = null;
    for (var e = 0; e < verts.length; e++) {
      var v0 = verts[e], v1 = verts[(e + 1) % verts.length];
      var my = (v0.y + v1.y) / 2;
      if (my > hi) { hi = my; ha = v0; hb = v1; }
    }
    ctx.save();
    ctx.translate(this.px(p.x), this.py(p.y));
    ctx.rotate(-a);
    ctx.strokeStyle = Pi.of(ramp, 4); ctx.lineWidth = (1.6) * LW;
    ctx.beginPath();
    ctx.moveTo(ha.x * this.s, -ha.y * this.s);
    ctx.lineTo(hb.x * this.s, -hb.y * this.s);
    ctx.stroke();
    /* and the pivot pin, which is what makes a bat read as BOLTED
       through the board rather than lying on it */
    ctx.fillStyle = Pi.of(ramp, 4);
    ctx.beginPath(); ctx.arc(0, 0, Math.max(2, this.s * 0.085), 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = Pi.of('SHELL', 0);
    ctx.beginPath(); ctx.arc(0, 0, Math.max(1, this.s * 0.042), 0, Math.PI * 2); ctx.fill();
    ctx.restore();
  } else {
    bat(0, 0, '#c8d2d8', '#05080c');
  }
};

/*
 * THE BALL -- the one object the player tracks continuously, so it
 * gets the scarcest thing on the board: it is the ONLY thing allowed
 * to be pure white.
 *
 * Three rules, all of which matter more than they sound:
 *
 *   NO DITHER. A screen-space Bayer pattern on a nine-pixel sprite
 *   that moves shimmers, and the shimmer reads as the physics being
 *   wrong rather than as the drawing being wrong.
 *
 *   THE HIGHLIGHT DOES NOT ROTATE. A rotating highlight on nine pixels
 *   is not rotation, it is noise.
 *
 *   A HARD CONTACT SHADOW at the same offset every other object uses,
 *   because the shadow is what puts the ball ON the playfield rather
 *   than floating over it.
 */
/*
 * WHERE EACH PAINTED HOLE SITS RELATIVE TO ITS SENSOR, in world units.
 * Measured by walking each saucer's own row of the plate at the
 * threshold that isolates the hole -- the width has to come out near
 * 2r or the measure is reading surrounding darkness, which is how an
 * earlier attempt got 140px for a 51px hole.
 *
 *     mouth   painted hole 105px, want  92   off (0.012, 0.035)
 *     spire   painted hole  44px, want  46   off (0.009, 0.031)
 *     crypt   painted hole  49px, want  51   off (0.036, 0.023)
 *
 * AND THEY ARE NOT MOVING WITHOUT A MEASUREMENT THAT REPEATS. Asked
 * again, four ways -- the row-extent above, a circle fitted to the
 * bright lip, a dark disc fitted at the hole's own radius, and the
 * lip's own lowest point -- the spire came back at 0.031, 0.058,
 * 0.063 and 0.034. The spread is the measurement, not the hole: the
 * column shaft below each saucer and the gap between the column walls
 * above it are as dark as the opening itself, so every method draws
 * the boundary somewhere else and each is confident about it.
 *
 * Eight plate pixels is two native ones. It is not worth a number
 * nobody can take twice, and the eye at full size is a better
 * instrument here than any of the four.
 *
 * THE PHYSICS IS NOT MOVED. A sensor's position is load bearing -- the
 * mouth is the arrival device and the spire is in the climb column,
 * which has cost more hours than anything else on this table. A
 * painting being a few pixels out is a drawing problem and gets a
 * drawing fix.
 */
/*
 * WHERE A SAUCER'S PAINTED RING SITS RELATIVE TO ITS SENSOR, read
 * from the engine's own HOLD_NUDGE rather than kept here as a second
 * copy.
 *
 * THE SECOND COPY WAS THE BUG. "Balls are one ball in height above
 * where they should be for all holes and vestibules now." They were,
 * by 0.141, because this table and HOLD_NUDGE both existed and both
 * moved the held ball -- the engine parked it at the measured ring
 * and then the renderer added this on top. Two offsets doing one job,
 * and the ball got both.
 *
 * It also hid from my own verification: the placement harness sets a
 * ball's position directly without setting heldBall, so the renderer
 * never applied this and the screenshots looked right while the game
 * did not.
 *
 * HOLD_NUDGE is the better of the two anyway -- keyed by full id, so
 * it is per DECK, where this was keyed by baseId and gave all three
 * floors the Pit's answer.
 */
function scoopArt(id) {
  var H = global.Pinball && Pinball.HOLD_NUDGE;
  return (H && H[id]) || [0, 0];
}

/*
 * EVERY LETTER TARGET WEARS ITS LETTER.
 *
 * "If you label the elements with the letter, it will make more sense
 * to the player." It is the one thing the board never said. SKULL is
 * spread across three floors and five objects; the goal line tells you
 * which letters you still owe but nothing on the playfield tells you
 * WHICH OBJECT OWES THEM, so the collection reads as something that
 * happens to you rather than something you shoot for.
 *
 * Drawn in its own pass, after every object and under the ball, so it
 * lands whether or not the object below it was drawn -- on a plated
 * floor the painting draws the shoulder and the engine draws nothing,
 * and the letter has to appear all the same.
 *
 * A CLAIMED LETTER GOES AWAY. "I think the letters should disappear
 * when claimed. That will help the player immediately know what
 * letters to target."
 *
 * It is the better answer and it is the third version of this. First
 * it was two values of one ramp, dim while owed and bright once
 * collected; then one value for both, because a letter that brightened
 * for the rest of the ball was standing state painted on a playfield
 * that only shows what is happening right now.
 *
 * Absence is not standing state, it is the ABSENCE of a target. What
 * is left on the board is exactly what is left to hit, so the floor
 * answers the question without the player reading anything -- and
 * when the collection completes and resets, all five come back at
 * once, which is the clearest possible way to say START AGAIN.
 *
 * L2 prints as L. There are two L's in SKULL and the second is only
 * called L2 so the engine can tell them apart.
 */
View.prototype.drawLetters = function () {
  var ctx = this.ctx, P = global.PBPal, t = this.g.table;
  if (!t) return;
  var held = this.g.letters || {};
  var self = this;

  function centre(pts) {
    var x = 0, y = 0;
    for (var i = 0; i < pts.length; i++) { x += pts[i].x; y += pts[i].y; }
    return [x / pts.length, y / pts.length];
  }
  function glyph(wx, wy, key) {
    if (held[key]) return;              /* claimed: the target has nothing left to say */
    var x = Math.round(self.px(wx)), y = Math.round(self.py(wy));
    var sz = Math.max(8, Math.round(0.26 * PPU));
    ctx.save();
    ctx.font = '700 ' + sz + 'px ui-monospace, Menlo, monospace';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.lineJoin = 'round';
    /*
     * JUST ENOUGH OUTLINE TO SEPARATE IT, and no more. "The black
     * border on the SKULL letters is way too thick. There needs to be
     * just enough border to distinguish the letter against similar
     * colors."
     *
     * 2.5 * LW was sized for a five-colour board where a letter could
     * land on a tone almost identical to itself and the outline was
     * the only thing holding it apart. On a photographic board the
     * plate underneath is already darker and busier than the glyph,
     * so the outline's job shrinks to breaking the one case where a
     * stroke of the letter crosses a highlight.
     *
     * 2.5 to 0.9 overshot -- "now too thin. Make it double what it is
     * now" -- so 1.8, which is where it settles: a clear edge on a
     * highlight without the ring of black that made it look like a
     * sticker laid on the plate.
     */
    ctx.lineWidth = Math.max(1, 1.8 * LW);
    ctx.strokeStyle = P ? P.of('VOID', 0) : '#000';
    ctx.strokeText(key.charAt(0), x, y);
    ctx.fillStyle = P ? P.of('MARROW', 2) : '#5c4e3e';
    ctx.fillText(key.charAt(0), x, y);
    ctx.restore();
  }

  /*
   * A LETTER SITS WHERE THE PANEL HAS ROOM, not at the centroid of
   * its collider. "S and K need to move to areas where there is space
   * for them in the metal panel, not wedged against the hole and
   * bracket."
   *
   * The two shoulder targets either side of the Pit's mouth are tall
   * angled plates, 180px of them, and their centroid lands at the
   * BOTTOM where the plate narrows to meet the mouth's collar -- so
   * the glyph was pinched between a bolt and a hole. The flat lit face
   * of each plate is 64px higher and a little outboard, which is the
   * only part of the shape a letter actually fits on.
   *
   * Offsets are in world units off the centroid, keyed by letter.
   *
   * MOVED DOWN AGAIN, 2026-12-30: "Move S and K down so they sit
   * snugly in the panel without overlapping on the bolts or other
   * panels or the hole lip." The +0.516 that put them high and
   * inboard was measured against the board BEFORE the Pit was
   * repainted, and on the painting that replaced it that spot is no
   * longer panel at all -- it is the dark gap where the centre
   * bracket meets the pipe run, so both letters floated above the
   * plate they are supposed to label.
   *
   * Each wing is a trapezoid whose clear metal is widest near the top
   * and is eaten from the inside lower down as the mouth's collar
   * bulges outward, so there is one band that works: below the top
   * bolt, above the collar, and a little OUTBOARD of the centroid to
   * clear the lip. Set with the alignment tool against the live
   * board rather than off a crop, which is the only way this has ever
   * landed -- 0 toggles it, [ and ] walk the list, arrows nudge by a
   * buffer pixel (shift for five) and \ prints the block.
   */
  var i, c;
  if (t.standups) for (i = 0; i < t.standups.length; i++) {
    /* baseId, because a standup on any floor but the first is built
       as 'lidR#1' -- the raw id drew no U on the Gallery at all. */
    var key = Pinball.STANDUP_LETTER[Pinball.baseId(t.standups[i].id)];
    if (!key) continue;
    c = centre(t.standups[i].pts);
    var ln = LETTER_NUDGE[key];
    glyph(c[0] + (ln ? ln[0] : 0), c[1] + (ln ? ln[1] : 0), key);
  }
  if (t.sling) for (i = 0; i < t.sling.length; i++) {
    if (!t.sling[i].letter) continue;
    c = centre(t.sling[i].pts);
    glyph(c[0], c[1], t.sling[i].letter);
  }
};

/* ------------------------------------------------------------------ *
 * THE SERAPHIM
 *
 * Four sprites and a handful of state. The face is stamped at the size
 * and height the room was tuned to; the rings are each ONE image spun
 * about the core rather than a blade tiled around it, which is the
 * mistake that produced a ring of rings the first time.
 *
 * A ring's SCALE is its strength: eight hits strip the outer one and
 * it closes on the core as it goes, which is the owner's "the last
 * ring shrinks to the centre" made literal rather than animated.
 * ------------------------------------------------------------------ */
View.prototype.drawSeraphim = function () {
  var g = this.g, s = g.sx;
  if (!s || !s.live) return;
  var A = global.PBSeraphArt, ctx = this.ctx;
  var T2 = Pinball.T, SX = Pinball.SX;
  /* The FACE's centre, which is where the plates are stamped -- hung
     off the board's hole rather than on the room's midline, so the
     painted core lands on the painted hole. See cfg(). */
  var cx = SX.HEAD_X, cy = T2.DECKS * T2.PITCH + SX.HEAD_Y;
  var sx = this.px(cx), sy = this.py(cy);
  /*
   * And the CORE's, which is NOT the same point -- the painted hole
   * sits left of centre and high of it, because the face has a jaw
   * under the core and a crown over it. Everything that turns about
   * the core, or marks it, uses this. "The rings need to be perfectly
   * centered over the hole on the face."
   */
  var core = g.sxCore ? g.sxCore() : [cx, cy];
  var kx = this.px(core[0]), ky = this.py(core[1]);
  /* And the BIG hole in the board, up in the halo above the face: the
     way out, and the only thing the white circle ever marks. */
  var exit = g.sxExit ? g.sxExit() : core;
  var ex = this.px(exit[0]), ey = this.py(exit[1]);

  /*
   * THE FADE. The chamber rises out of black rather than cutting to
   * it: "the way in which we present and then transition between the
   * levels will be what sells the gravitas of this boss."
   */
  if (s.phase === 'fade') {
    var k = Math.max(0, Math.min(1, s.t / g.SX_FADE));
    ctx.save();
    ctx.fillStyle = 'rgba(0,0,0,' + k.toFixed(3) + ')';
    ctx.fillRect(0, 0, this.px(T2.W), this.py(0));
    ctx.restore();
  }

  /*
   * THE COLLAPSE, and it is drawn over everything else in the room.
   *
   * A shockwave out of the hole the ball went into, and the whole
   * chamber washing out behind it. "It felt a little anticlimactic
   * transitioning back to the warden stage." Two seconds of the room
   * failing, and the last half of it is white.
   */
  if (s.phase === 'won') {
    var wk = Math.max(0, Math.min(1, 1 - (s.t || 0) / g.SX_WIN));
    ctx.save();
    ctx.globalCompositeOperation = 'lighter';
    /* Three waves, staggered, each one leaving the core. */
    for (var wi = 0; wi < 3; wi++) {
      var wp = wk * 1.5 - wi * 0.22;
      if (wp <= 0 || wp >= 1.2) continue;
      var wr = Math.pow(Math.min(1, wp), 0.6) * 5.2 * PPU;
      ctx.lineWidth = Math.max(2, (10 - wi * 2.5) * LW * (1 - Math.min(1, wp)));
      ctx.strokeStyle = 'rgba(255,246,222,' + (0.55 * (1 - Math.min(1, wp))).toFixed(3) + ')';
      ctx.beginPath(); ctx.arc(ex, ey, wr, 0, 7); ctx.stroke();
    }
    /* And the wash, which only arrives in the second half. */
    var wash = Math.max(0, (wk - 0.45) / 0.55);
    if (wash > 0) {
      ctx.fillStyle = 'rgba(255,248,230,' + (wash * wash * 0.92).toFixed(3) + ')';
      ctx.fillRect(0, 0, this.px(T2.W), this.py(0));
    }
    ctx.restore();
    return;                       /* nothing of the boss is left to draw */
  }

  /* The face, while there is one. A hit shoves it a pixel or two off
     centre, which is the cheapest honest way to say it was struck --
     and the complaint was that it was not reacting at all. */
  var jig = s.shake > 0 ? s.shake * 3 : 0;
  var ox = jig ? (Math.random() - 0.5) * jig * PPU / 32 : 0;
  var oy = jig ? (Math.random() - 0.5) * jig * PPU / 32 : 0;

  if (s.phase !== 'core' && A) {
    var shut = A.get('head'), open = A.get('headOpen');
    /* The face's own screen centre, which the wedges draw from while
       being clipped about the CORE -- two different points, and the
       break needs both. */
    var cx2 = sx + ox, cy2 = sy + oy;
    var im0 = (s.phase === 'face' || s.phase === 'fade') ? shut : open;
    var w = SX.HEAD_W * PPU;

    if (s.phase === 'opening' && shut && open) {
      /*
       * IT SPLITS. IT DOES NOT CUT.
       *
       * "The transition from the regular head to the open head is not
       * very dramatic or interesting. It's kind of like a flip that
       * just switches." It was -- one `? :` between two plates, which
       * is a cut, and a cut is the one edit a boss should never get.
       *
       * There are only two paintings, so the split is made out of
       * them: the OPEN face is laid down first, then the CLOSED one is
       * drawn over it in two halves clipped either side of the centre
       * line, and those halves slide apart. What is underneath was
       * always there; the face in front of it is what comes off.
       *
       * The timing is a STRAIN AND A SNAP, not a slide. The first 45%
       * of the beat moves the halves a fifth of the distance -- it is
       * holding, shuddering, the seam lighting up -- and the rest goes
       * in the last half second. Linear would read as a door opening.
       */
      var k = Math.max(0, Math.min(1, s.crack || 0));
      var e = (k < 0.45) ? (k / 0.45) * 0.18
                         : 0.18 + ((k - 0.45) / 0.55) * 0.82;
      var hh = w * (open.height / open.width);

      ctx.drawImage(open, sx + ox - w / 2, sy + oy - hh / 2, w, hh);

      /* The seam: a hot line down the middle, brightest while the
         halves are still holding and gone once they are clear. */
      var seam = (k < 0.45) ? (k / 0.45) : Math.max(0, 1 - (k - 0.45) / 0.35);
      if (seam > 0.01) {
        var gsp = ctx.createLinearGradient(sx - w * 0.07, 0, sx + w * 0.07, 0);
        gsp.addColorStop(0,   'rgba(232,210,160,0)');
        gsp.addColorStop(0.5, 'rgba(255,244,214,' + (0.85 * seam).toFixed(3) + ')');
        gsp.addColorStop(1,   'rgba(232,210,160,0)');
        ctx.save();
        ctx.globalCompositeOperation = 'lighter';
        ctx.fillStyle = gsp;
        ctx.fillRect(kx - w * 0.07, sy + oy - hh * 0.46, w * 0.14, hh * 0.92);
        ctx.restore();
      }

      /* The two halves of the face that is coming off. */
      var shh = w * (shut.height / shut.width);
      var slide = e * w * 0.62, tilt = e * 0.22, fade = Math.max(0, 1 - Math.pow(e, 2.2));
      [-1, 1].forEach(function (side) {
        ctx.save();
        ctx.globalAlpha = fade;
        ctx.beginPath();
        /* Clip to this half BEFORE the slide, so the cut stays on the
           face's own centre line rather than travelling with it. */
        if (side < 0) ctx.rect(sx - w, sy + oy - shh, w, shh * 2);
        else          ctx.rect(sx,     sy + oy - shh, w, shh * 2);
        ctx.clip();
        ctx.translate(sx + ox + side * slide, sy + oy);
        ctx.rotate(side * tilt);
        ctx.drawImage(shut, -w / 2, -shh / 2, w, shh);
        ctx.restore();
      });

      /* Debris off the seam. Deterministic per index, so it is the
         same shower every time rather than noise that re-rolls each
         frame -- and no state to keep anywhere. */
      ctx.save();
      ctx.globalCompositeOperation = 'lighter';
      for (var di = 0; di < 14; di++) {
        var hsh = (di * 2654435761) % 1000 / 1000;
        var ang = (hsh - 0.5) * 1.5 + (di % 2 ? 0 : Math.PI);
        var spd = (0.4 + hsh * 0.9) * e * w * 1.5;
        var dy2 = ((di * 97) % 100 / 100 - 0.5) * shh * 0.8;
        var da = Math.max(0, (1 - e) * (k > 0.4 ? 1 : 0));
        if (da <= 0.01) continue;
        ctx.fillStyle = 'rgba(255,238,200,' + (da * 0.9).toFixed(3) + ')';
        ctx.beginPath();
        ctx.arc(sx + Math.cos(ang) * spd, sy + oy + dy2 + Math.sin(ang) * spd * 0.35,
                Math.max(1, 2.2 * LW * (1 - e)), 0, 7);
        ctx.fill();
      }
      ctx.restore();

    } else if (s.phase === 'breaking' && open) {
      /*
       * IT COMES APART AS A RING OF PETALS.
       *
       * THE FIRST VERSION WAS PIE SLICES AND THAT IS WHY IT LOOKED
       * WRONG. "The boss kill seems quite cluttered and not
       * symmetrical, so it just feels messy." Every slice ran from the
       * core outward, so every slice CONTAINED THE CORE -- and the
       * core is the most recognisable thing on the face. Sliding
       * eleven of them apart drew the iris eleven times. It was not
       * random, it was multiplied, which is worse: the eye keeps
       * finding the same object in the wrong places.
       *
       * So nothing that moves contains the middle. Each piece is an
       * ANNULUS sector with a hole punched in it, and the hole is the
       * same hole, so the core stays single and stays put while the
       * mask around it leaves.
       *
       * AND SYMMETRY IS THE WHOLE LOOK. Eight petals on even angles,
       * ALL travelling the same distance at the same speed, all
       * turning the same amount, all fading together. The randomness
       * was the clutter; this is a thing opening, which is what he
       * described wanting -- "a fireworks display" -- and fireworks
       * are radial and even, not scattered.
       */
      var t = 1 - Math.max(0, s.t) / g.SX_BREAK;
      var fly = Math.pow(t, 1.6);               /* slow lip, then gone */
      var hh2 = w * (open.height / open.width);
      var N = 8;
      var rIn = SX.EXIT_R * PPU * 1.05;         /* the hole stays whole */
      var rOut = w * 2.2;
      var dist2 = fly * w * 1.45;
      var spin = fly * 0.30;
      var alpha = Math.max(0, 1 - Math.pow(t, 2.2));

      ctx.save();
      for (var wi2 = 0; wi2 < N; wi2++) {
        /* Offset by half a sector so the seams land on the diagonals
           rather than on the vertical, where the face's own spine is. */
        var a0 = ((wi2 + 0.5) / N) * Math.PI * 2;
        var a1 = ((wi2 + 1.5) / N) * Math.PI * 2;
        var mid = (a0 + a1) / 2;
        ctx.save();
        ctx.globalAlpha = alpha;
        ctx.beginPath();
        ctx.arc(kx, ky, rOut, a0, a1);
        ctx.arc(kx, ky, rIn, a1, a0, true);
        ctx.closePath();
        ctx.clip();
        ctx.translate(kx + Math.cos(mid) * dist2, ky + Math.sin(mid) * dist2);
        ctx.rotate(spin);
        ctx.translate(-kx, -ky);
        ctx.drawImage(open, cx2 - w / 2, cy2 - hh2 / 2, w, hh2);
        ctx.restore();
      }
      ctx.restore();

      /*
       * AND THE LIGHT IS RADIAL AND EVEN TOO. Two expanding rings and
       * one set of equal spokes out of the core -- a starburst rather
       * than a shower, so what is left on screen is a shape instead of
       * a scatter.
       */
      ctx.save();
      ctx.globalCompositeOperation = 'lighter';
      for (var ri = 0; ri < 2; ri++) {
        var rp = t * 1.35 - ri * 0.18;
        if (rp <= 0 || rp >= 1) continue;
        ctx.lineWidth = Math.max(1.5, (6 - ri * 2) * LW * (1 - rp));
        ctx.strokeStyle = 'rgba(255,244,214,' + (0.6 * (1 - rp)).toFixed(3) + ')';
        ctx.beginPath();
        ctx.arc(kx, ky, Math.pow(rp, 0.6) * w * 2.3, 0, 7);
        ctx.stroke();
      }
      var spokes = 16, sa = Math.max(0, 1 - t * 1.5);
      if (sa > 0.01) {
        ctx.lineWidth = Math.max(1, 2 * LW);
        ctx.strokeStyle = 'rgba(255,238,200,' + (sa * 0.75).toFixed(3) + ')';
        for (var si = 0; si < spokes; si++) {
          var san = (si / spokes) * Math.PI * 2 + Math.PI / spokes;
          var i0 = rIn + fly * w * 0.25, i1 = i0 + fly * w * 1.35;
          ctx.beginPath();
          ctx.moveTo(kx + Math.cos(san) * i0, ky + Math.sin(san) * i0);
          ctx.lineTo(kx + Math.cos(san) * i1, ky + Math.sin(san) * i1);
          ctx.stroke();
        }
      }
      ctx.restore();

    } else if (im0) {
      var h = w * (im0.height / im0.width);
      ctx.drawImage(im0, sx + ox - w / 2, sy + oy - h / 2, w, h);
    }
  }

  /* The rings, each one image, each at its own angle -- they slow
     apart, so one shared angle would show a spent ring keeping pace
     with a live one. */
  if ((s.phase === 'rings' || s.phase === 'summon') && A) {
    /*
     * THEY ARE DRAGGED IN FROM OUTSIDE THE ROOM.
     *
     * "Maybe the saw blade should assemble from different directions
     * off screen... like they were being sucked in and magnetized and
     * pulled to the face, and then they begin spinning violently."
     *
     * Opposite diagonals, so you read two objects arriving rather than
     * one effect switching on, and a cubed approach so the first half
     * of the beat barely moves them and the last few frames are a
     * snatch. A magnet, not a delivery.
     */
    var pull = (s.phase === 'summon') ? Math.max(0, Math.min(1, s.pull || 0)) : 1;
    var come = 1 - Math.pow(pull, 3);
    ring(A.get('ringOut'), SX.R_OUT * s.rO, 1.15, s.angO, come, -0.78, 0.62);
    ring(A.get('ringIn'),  SX.R_IN  * s.rI, 1.15, s.angI, come,  0.80, -0.60);
  }
  function ring(im, radius, scale, ang, come, dirx, diry) {
    if (!im || radius <= 0.01) return;
    come = come || 0;
    /* Bigger and fainter the further out it still is, which reads as
       distance without a second camera. */
    var grow = 1 + come * 1.5;
    var w = 2 * radius * PPU * scale * grow, h = w * (im.height / im.width);
    var travel = come * 7.0 * PPU;
    ctx.save();
    if (come > 0.001) ctx.globalAlpha = Math.max(0, 1 - come * 0.85);
    ctx.translate(kx + dirx * travel, ky - diry * travel);
    ctx.rotate(ang);
    ctx.drawImage(im, -w / 2, -h / 2, w, h);
    ctx.restore();
  }

  /* THE CORE, once there is nothing in front of it. A lit ring rather
     than a label: it is the only thing left to aim at. */
  if (s.phase === 'core') {
    var r = SX.EXIT_R * PPU * (1 + 0.06 * Math.sin(g.clock * 7));
    ctx.save();
    ctx.lineWidth = Math.max(2, 3 * LW);
    ctx.strokeStyle = '#d8c9a8';
    ctx.beginPath(); ctx.arc(ex, ey, r, 0, 7); ctx.stroke();
    ctx.globalAlpha = 0.35;
    ctx.beginPath(); ctx.arc(ex, ey, r * 1.5, 0, 7); ctx.stroke();
    ctx.restore();
  }

};

/*
 * THE LIVES, as pips over the chamber.
 *
 * DRAWN OUTSIDE THE BOARD-WIDE SHAKE, for the same reason the SKULL
 * letters are: "the 3 circle life bars shouldn't vibrate when the head
 * vibrates. It's distracting." Everything inside that transform is a
 * photograph of a thing bolted to a table, and when the table moves it
 * moves. A readout is not bolted to anything -- it is printed over the
 * top, closer to the score than to the boss it counts for -- and a
 * readout that shakes says the SCREEN is shaking.
 *
 * The camera still applies, because py() lives in the projection and
 * not in the transform, so they stay with the room they belong to.
 */
View.prototype.drawSeraphimPips = function () {
  var g = this.g, s = g.sx;
  /* Not during the two beats that are not played: nothing is at stake
     in the fade, and the collapse is a wash the pips would sit on top
     of looking like a readout on a cutscene. */
  if (!s || !s.live || s.phase === 'fade' || s.phase === 'won') return;
  var ctx = this.ctx, T2 = Pinball.T;
  var n = s.livesMax;
  var x0 = this.px(T2.W / 2) - (n - 1) * 7 * LW / 2;
  var y0 = this.py(T2.DECKS * T2.PITCH + 8.45);
  ctx.save();
  for (var i = 0; i < n; i++) {
    ctx.beginPath();
    ctx.arc(x0 + i * 7 * LW, y0, 2.6 * LW, 0, 7);
    ctx.fillStyle = (i < s.lives) ? '#d8c9a8' : 'rgba(216,201,168,.22)';
    ctx.fill();
  }
  ctx.restore();
};

/* ------------------------------------------------------------------ *
 * THE QUEEN AND HER COURT
 *
 * Twenty sprites rather than four, because this fight is about PIECES:
 * a court that dies one at a time, a plate that comes off whole, a
 * body under it and a head with two faces. Everything is drawn from
 * where the engine says it is, so the picture and the hit test cannot
 * disagree -- qnMinionAt() is the one answer to where a minion is, and
 * both of them ask it.
 * ------------------------------------------------------------------ */
/* Her jump scare on a rematch: she comes at the screen upright and grows
   past its edges. Drawn last, over every layer, so nothing hides her. */
View.prototype.drawScare = function () {
  var g = this.g, s = g.qn;
  if (!s || !s.scare || !(s.t > g.QN_FADE)) return;
  var im = global.PBScareArt && global.PBScareArt.get();
  if (!im) return;
  var p = (g.QN_FADE + s.scare - s.t) / s.scare;
  var ctx = this.ctx;
  var H = this.viewH * PPU;
  var h = H * 0.05 * Math.pow(34, Math.pow(p, 2.7));
  var w = h * (im.width / im.height);
  var a = p < 0.95 ? 1 : 1 - (p - 0.95) / 0.05;
  /* One symmetric parabola on the head: up to a crest just inside the top
     edge, then back down only halfway, so the head is at the middle exactly
     when she is closest and the scare ends. */
  var q = Math.min(1, Math.max(0, (p - 0.12) / 0.88)), crest = H * 0.08;
  var tc = 1 / (1 + Math.SQRT1_2);
  var yTop = crest + (H * 0.86 - crest) * Math.pow((q - tc) / tc, 2) - H * 0.35 * Math.pow(q, 4);
  ctx.save();
  ctx.globalAlpha = a;
  ctx.drawImage(im, this.px(Pinball.T.W / 2) - w / 2, yTop, w, h);
  ctx.restore();
};

View.prototype.drawQueen = function () {
  var g = this.g, s = g.qn;
  if (!s || !s.live) return;
  var A = global.PBQueenArt, ctx = this.ctx;
  var T2 = Pinball.T, QX = Pinball.QX;
  if (!A) return;
  var y0 = T2.ROOM_QUEEN * T2.PITCH;
  var self = this;

  /*
   * EVERYTHING IS PLACED THE WAY THE TEMPLATE PLACES IT.
   *
   * Every figure is fitted by its HEIGHT and lets the width follow,
   * because every one of these has an alpha box two thirds wider than
   * the body inside it -- fitting a box would squash all of them. It
   * is the same arithmetic the panel uses, which is what makes the
   * numbers he arranges there mean the same thing here.
   */
  /*
   * AND THE FIGURES GO WHERE THE PANEL PUTS THEM.
   *
   * `fig` is the only way a figure is placed: it takes the piece's
   * name, looks its four numbers up in QX.FIG -- the arrangement read
   * out of admin-queen.php -- and draws it. Nothing here chooses a
   * position, which is the point. When the room is wrong, the panel is
   * where it gets fixed, and the fix arrives as numbers.
   *
   * `mirror` draws the far copy of a piece that stands on both sides:
   * same numbers at (1 - u), flipped the other way round, which is how
   * one cutout serves two figures and they stay a matched pair.
   */
  function fig(key, im, o) {
    if (!im) return;
    var L = QX.FIG && QX.FIG[key];
    if (!L) return;
    o = o || {};
    var h = L.h * 9.00 * PPU;
    var w = h * (im.width / im.height);
    var u = o.mirror ? (1 - L.u) : L.u;
    var flip = o.mirror ? !L.f : !!L.f;
    var kn = o.knock;
    var x = self.px(u * T2.W) + (kn ? kn[0] * PPU : 0);
    var y = self.py((1 - (L.t + (o.drop || 0) + L.h / 2)) * 9.00 + y0)
          - (kn ? kn[1] * PPU : 0);
    ctx.save();
    if (o.alpha !== undefined) ctx.globalAlpha = o.alpha;
    ctx.translate(x, y);
    if (flip) ctx.scale(-1, 1);
    ctx.drawImage(im, -w / 2, -h / 2, w, h);
    ctx.restore();
  }

  function stamp(im, wx, wy, wunits, alpha, rot) {
    if (!im) return;
    var w = wunits * PPU, h = w * (im.height / im.width);
    var x = self.px(wx), y = self.py(wy);
    ctx.save();
    if (alpha !== undefined) ctx.globalAlpha = alpha;
    if (rot) { ctx.translate(x, y); ctx.rotate(rot); ctx.translate(-x, -y); }
    ctx.drawImage(im, x - w / 2, y - h / 2, w, h);
    ctx.restore();
  }

  /*
   * --- the collapse, over everything, WITH HER STILL IN IT ----------
   *
   * This used to return before anything was drawn, so the last thing
   * the player saw was an empty board with a light show on it. The
   * court and the husk stay; the rings and the wash go over them. You
   * beat something, and it is still there when you have.
   */
  if (s.phase === 'won') {
    var ex = g.qnExit();
    var exx = this.px(ex[0]), exy = this.py(ex[1]);
    var wk = Math.max(0, Math.min(1, 1 - (s.t || 0) / g.QN_WIN));
    ctx.save();
    ctx.globalCompositeOperation = 'lighter';
    for (var wi = 0; wi < 3; wi++) {
      var wp = wk * 1.5 - wi * 0.22;
      if (wp <= 0 || wp >= 1.2) continue;
      var wr = Math.pow(Math.min(1, wp), 0.6) * 5.2 * PPU;
      ctx.lineWidth = Math.max(2, (10 - wi * 2.5) * LW * (1 - Math.min(1, wp)));
      ctx.strokeStyle = 'rgba(255,246,222,' + (0.55 * (1 - Math.min(1, wp))).toFixed(3) + ')';
      ctx.beginPath(); ctx.arc(exx, exy, wr, 0, 7); ctx.stroke();
    }
    ctx.restore();
    /* The wash is painted last, after the figures below, so it covers
       them rather than being covered by them. */
    s._wash = Math.max(0, (wk - 0.45) / 0.55);
  } else { s._wash = 0; }

  /* s.shake was read here into an offset nothing ever used -- the
     room's own shake has no picture. Her shake and their knock do. */

  /* --- HER ------------------------------------------------------- */
  /*
   * SHE IS DRAWN IN EVERY BEAT OF THIS ROOM, INCLUDING THE ONES AFTER
   * SHE DIES.
   *
   * The exit and the collapse used to skip her, so the shot for the way
   * out was taken at a bare backdrop. What is left standing is a husk
   * with a hole where its head was, which is a better thing to aim at
   * and a better last look at the fight than an empty board.
   */
  if (true) {
    var hurt = (s.phase === 'core' || s.phase === 'wake'
                || s.phase === 'shatter' || s.phase === 'exit'
                || s.phase === 'won');
    var bodyA = 1, drop = 0;
    /* Her shake, which everything bolted to her shares. */
    var bk = s.bodyShake || 0;
    var bjx = bk ? Math.sin(g.clock * 44) * bk * 0.11 : 0;
    var bjy = bk ? Math.cos(g.clock * 33) * bk * 0.07 : 0;
    if (s.phase === 'shatter') {
      /*
       * SHE DIES WHERE SHE STANDS, AND STAYS THERE.
       *
       * This used to fade her out, which left the player looking at an
       * empty backdrop at the moment of the kill -- "instead of the
       * queen body fading away, can it be a dramatic death animation
       * but leave the body on the screen." So the body keeps its full
       * weight and what happens instead is violence: she convulses,
       * sags a little on her frame, and the light comes out of her.
       * The room she was guarding is still a room with her in it.
       */
      var tt = 1 - Math.max(0, s.t) / g.QN_SHATTER;
      /* The convulsion is violent at the instant it starts and is
         over well before the phase is: she thrashes, then stops. What
         is left after that is the sag, which does not come back. */
      var conv = Math.max(0, 1 - tt * 1.8);
      bjx += Math.sin(g.clock * 53) * conv * conv * 0.18;
      bjy += Math.cos(g.clock * 41) * conv * conv * 0.11;
    }
    /* Carried by state, so every beat after the kill draws her where
       she fell rather than standing her back up -- see s.sag. */
    drop += (s.sag || 0);
    /*
     * THE TWO BODIES SHARE ONE FOOTPRINT. Intact and ruined are the
     * same figure in the same pose, so both are hung between the same
     * two fractions -- the swap changes what she is, never where she
     * is or how big. An overlay that moves on a state change is the
     * thing the whole template pass was about.
     */
    fig(hurt ? 'bodyHurt' : 'body', A.get(hurt ? 'bodyHurt' : 'body'),
        { alpha: bodyA, drop: drop, knock: [bjx, bjy] });

    /*
     * THERE IS NO BREASTPLATE LAYER ANY MORE.
     *
     * It was a separate sprite painted over the chest the body already
     * paints, and once it stopped moving on its own there was nothing
     * left for it to do: composited at game size, body and body+plate
     * are the same picture. What tells the phases apart is the BODY --
     * closed chest, then the open one with the iris burning in it --
     * which is a stronger read than an overlay quietly vanishing.
     *
     * The art stays in the module. Retiring a layer is not the same as
     * throwing the piece away.
     */

    /*
     * THE DOME THAT TOOK IT FLARES, and how brightly says whether it
     * counted. With the plate layer gone this flare and the sound are
     * the whole of "right place, wrong weight" -- a soft hit flares at
     * half and nothing else happens. It went out with the plate in the
     * same edit that retired it, which is how a piece of feedback
     * disappears without anyone deciding to remove it.
     */
    if (s.phase === 'plate' && bk > 0) {
      var soft = (s.ring > 0) ? 0.45 : 1;
      var dm = QX.DOMES[s.ringAt || 0];
      var dx2 = this.px(dm[0]) + bjx * PPU;
      var dy2 = this.py(y0 + dm[1]) - bjy * PPU;
      var dr = QX.DOME_R * PPU * (1.25 + 0.5 * (1 - bk / 0.34));
      var dg = ctx.createRadialGradient(dx2, dy2, 0, dx2, dy2, dr);
      dg.addColorStop(0,   'rgba(255,226,190,' + (0.60 * soft * bk / 0.34).toFixed(3) + ')');
      dg.addColorStop(0.5, 'rgba(226,120,70,'  + (0.26 * soft * bk / 0.34).toFixed(3) + ')');
      dg.addColorStop(1,   'rgba(160,40,30,0)');
      ctx.save();
      ctx.globalCompositeOperation = 'lighter';
      ctx.fillStyle = dg;
      ctx.beginPath(); ctx.arc(dx2, dy2, dr, 0, 7); ctx.fill();
      ctx.restore();
    }

    /*
     * HER FACE LAST, OVER THE BODY.
     *
     * The cutout carries the throat and the top of the collar, which
     * is what joins it to her.
     *
     * The two heads are different shapes, the screaming one taller for
     * its width because the jaw is open, so each is placed on its own
     * numbers rather than squeezed into one box. That is what keeps
     * the skull still while the jaw drops, instead of her appearing to
     * flinch backwards at the moment she comes at you.
     */
    /*
     * AND THE FACE IS THE ANSWER TO BEING HIT.
     *
     * Struck on the head she shows the rage face for a beat and settles
     * -- before the chest is open that is ALL a head hit does, and the
     * face is the whole of the feedback. She stays angry for good once
     * the plate is off, as she always did.
     *
     * Once it is off, there is no head to draw. She fights on without
     * it, which is a better picture of what just happened than any
     * counter.
     */
    if (!s.headOff) {
      var rage = (s.rematch || s.rage > 0 || s.phase === 'core' || s.phase === 'shatter'
                  || (s.phase === 'wake' && s.t < g.QN_WAKE * 0.5));
      fig(rage ? 'headRage' : 'headCalm', A.get(rage ? 'headRage' : 'headCalm'),
          { alpha: bodyA, drop: drop, knock: [bjx, bjy] });
    }

    /*
     * THE WOUND LIGHTS. IT IS NOT RINGED.
     *
     * "What is with the random circle when the queen is battle
     * damaged?" It was the open chest marked with a hoop of bone-white
     * line -- a HUD element laid over a painting, which is the one
     * thing this room is not allowed to look like. It read as random
     * because it was: a circle in a picture that has no other circles
     * drawn in that hand.
     *
     * What is actually happening is that she is open and something is
     * burning in there, so that is what is drawn: light out of the
     * hole, brightest at the middle, dying out before it reaches her
     * edges, breathing slowly rather than blinking. It marks the shot
     * every bit as well -- it is the only lit thing on the board -- and
     * it belongs to the same picture as the rest of her.
     */
    if (s.phase === 'core') {
      var cx = this.px(QX.CORE_X) + bjx * PPU;
      var cy = this.py(y0 + QX.CORE_Y) - bjy * PPU;
      var breathe = 0.74 + 0.26 * Math.sin(g.clock * 3.1);
      /* Sized off the ring drawn round the iris, not off the hit box,
         which is deliberately the more forgiving of the two. */
      var rr = QX.CORE_R * PPU * (1.45 + 0.09 * Math.sin(g.clock * 3.1));
      var gd = ctx.createRadialGradient(cx, cy, 0, cx, cy, rr);
      gd.addColorStop(0,    'rgba(255,241,212,' + (0.52 * breathe).toFixed(3) + ')');
      gd.addColorStop(0.42, 'rgba(216,154,96,'  + (0.24 * breathe).toFixed(3) + ')');
      gd.addColorStop(1,    'rgba(150,54,32,0)');
      ctx.save();
      ctx.globalCompositeOperation = 'lighter';
      ctx.fillStyle = gd;
      ctx.beginPath(); ctx.arc(cx, cy, rr, 0, 7); ctx.fill();
      ctx.restore();
    }
  }

  /* --- THE COURT ------------------------------------------------- */
  for (var i = 0; i < s.court.length; i++) {
    var m = s.court[i];
    if (m.dead) continue;
    /*
     * STANDING WHERE THE TEMPLATE STANDS THEM, full height, running
     * behind the bats exactly as the painting does. No shadow and no
     * tint: they belong to the board, and anything laid under them to
     * make them "read" is an admission that they have been put
     * somewhere they do not belong.
     *
     * The standing plate is one profile, so the far one is its mirror
     * -- one asset, two figures, and they face in at her.
     */
    /*
     * ONE PLATE, MIRRORED. The action poses are not usable -- no heads
     * were generated for them and they land far wider than the
     * template draws a minion -- so a struck one RECOILS instead of
     * changing pose. A swapped pose with different feet is out of
     * register the moment it appears; a recoil cannot be.
     */
    var im = A.get('minion');
    if (!im) continue;
    var kn = g.qnKnock(m);
    var far = (m.side > 0);               /* the far one is the mirror */
    fig('minion', im, { mirror: far, knock: kn });
    /*
     * AND THE HEAD ON TOP OF IT. One cutout for both sides, because
     * the two head renders are not a matched pair -- 923 x 938 against
     * 1002 x 990, framed differently around the skull -- so a single
     * set of numbers could never place both. The head takes the same
     * recoil as the body it sits on, or it comes off the neck every
     * time the minion is struck.
     */
    if (!m.headOff) fig('minionHead', A.get('minionHeadL'), { mirror: far, knock: kn });
  }

  /*
   * --- A STRUCK HEAD LIGHTS UP IN ITS OWN SHAPE ---------------------
   *
   * "Since we know the shape of the heads for the hit box, can we make
   * them glow when hit like when hitting the individual hitboxes on
   * the breastplate?" We do know it: the same traced outline the hit
   * test uses, placed by the same numbers the sprite is placed by. So
   * the glow is not a circle near the head, it is the head -- filled
   * warm from the middle and rimmed along the edge it was hit on.
   *
   * On top of it the cutout is painted again additively, which lights
   * the detail inside the silhouette rather than flooding it flat.
   *
   * Half strength while she is still armoured, the same rule the domes
   * follow: the picture says whether the hit counted.
   */
  function headLight(key, sprite, poly, aspect, mirror, k, kn) {
    if (!(k > 0)) return;
    var L = QX.FIG[key];
    if (!L) return;
    var h = L.h * 9.00 * PPU, w = h * aspect;
    var u = mirror ? (1 - L.u) : L.u;
    var cx = self.px(u * T2.W) + (kn ? kn[0] * PPU : 0);
    var cy = self.py((1 - (L.t + L.h / 2)) * 9.00 + y0) - (kn ? kn[1] * PPU : 0);
    var flip = mirror ? !L.f : !!L.f;
    ctx.save();
    ctx.globalCompositeOperation = 'lighter';
    ctx.beginPath();
    for (var i = 0; i < poly.length; i++) {
      var fx = poly[i][0], fy = poly[i][1];
      if (flip) fx = 1 - fx;
      var px2 = cx - w / 2 + fx * w, py2 = cy - h / 2 + fy * h;
      if (i) ctx.lineTo(px2, py2); else ctx.moveTo(px2, py2);
    }
    ctx.closePath();
    var gd = ctx.createRadialGradient(cx, cy, 0, cx, cy, Math.max(w, h) * 0.6);
    gd.addColorStop(0,   'rgba(255,238,206,' + (0.55 * k).toFixed(3) + ')');
    gd.addColorStop(0.6, 'rgba(228,150,92,'  + (0.26 * k).toFixed(3) + ')');
    gd.addColorStop(1,   'rgba(150,50,30,0)');
    ctx.fillStyle = gd;
    ctx.fill();
    ctx.lineWidth = Math.max(1.5, 2.4 * LW);
    ctx.strokeStyle = 'rgba(255,246,226,' + (0.5 * k).toFixed(3) + ')';
    ctx.stroke();
    var im = A.get(sprite);
    if (im) {
      ctx.globalAlpha = 0.45 * k;
      if (flip) { ctx.translate(cx, cy); ctx.scale(-1, 1); ctx.translate(-cx, -cy); }
      ctx.drawImage(im, cx - w / 2, cy - h / 2, w, h);
    }
    ctx.restore();
  }
  if (!s.headOff) {
    /* The CALM cutout lights, whichever face is showing: the outline
       was traced off that one, and the screaming head is a different
       shape -- painting it into this rect would stretch it. */
    headLight('headCalm', 'headCalm',
              QX.HEAD_POLY, QX.HEAD_ASPECT, false,
              (s.lit || 0) / 0.25 * (s.litSoft ? 0.45 : 1), [bjx, bjy]);
  }
  for (var lt = 0; lt < s.court.length; lt++) {
    if (s.court[lt].headOff) continue;
    headLight('minionHead', 'minionHeadL', QX.MHEAD_POLY, QX.MHEAD_ASPECT,
              lt > 0, (s.court[lt].lit || 0) / 0.25, g.qnKnock(s.court[lt]));
  }

  /*
   * --- HEADS IN THE AIR, AND THE NECKS THEY LEFT --------------------
   *
   * A decapitation is a thing that happens, not a sprite that stops
   * being drawn. The head is thrown clear, tumbling and falling under
   * the same gravity the debris uses, fading out at the end of its
   * life; the neck flashes white for a beat behind it.
   */
  function flyHead(fl, im, hFrac, mirror) {
    if (!fl || !im) return;
    var h = hFrac * 9.00 * PPU, w = h * (im.width / im.height);
    var a = Math.max(0, Math.min(1, (fl.life - fl.t) / 0.5));
    var x = self.px(fl.x), y = self.py(fl.y);
    ctx.save();
    ctx.globalAlpha = a;
    ctx.translate(x, y);
    ctx.rotate(fl.rot);
    if (mirror) ctx.scale(-1, 1);
    ctx.drawImage(im, -w / 2, -h / 2, w, h);
    ctx.restore();
  }
  function neckFlash(k, wx, wy) {
    if (!(k > 0)) return;
    var x = self.px(wx), y = self.py(wy);
    var r = (0.40 + 0.9 * (1 - k / 0.30)) * PPU;
    var gd = ctx.createRadialGradient(x, y, 0, x, y, r);
    gd.addColorStop(0,   'rgba(255,248,236,' + (0.85 * k / 0.30).toFixed(3) + ')');
    gd.addColorStop(0.5, 'rgba(240,170,120,' + (0.35 * k / 0.30).toFixed(3) + ')');
    gd.addColorStop(1,   'rgba(180,60,40,0)');
    ctx.save();
    ctx.globalCompositeOperation = 'lighter';
    ctx.fillStyle = gd;
    ctx.beginPath(); ctx.arc(x, y, r, 0, 7); ctx.fill();
    ctx.restore();
  }
  flyHead(s.headFly, A.get('headRage'), QX.FIG.headRage.h, false);
  for (var fi = 0; fi < s.court.length; fi++) {
    flyHead(s.court[fi].headFly, A.get('minionHeadL'),
            QX.FIG.minionHead.h, fi === 0);
  }
  if (s.neck > 0) {
    var nk = QX.FIG.headCalm;
    neckFlash(s.neck, nk.u * T2.W,
              (1 - (nk.t + nk.h * 0.86)) * 9.00 + y0);
  }
  for (var ni = 0; ni < s.court.length; ni++) {
    if (s.court[ni].neck > 0) {
      var mk = QX.FIG.minionHead;
      var mu = ni > 0 ? (1 - mk.u) : mk.u;
      neckFlash(s.court[ni].neck, mu * T2.W,
                (1 - (mk.t + mk.h * 0.86)) * 9.00 + y0);
    }
  }

  /* --- WEAPONS IN THE AIR ---------------------------------------- */
  if (g.bullets) {
    for (var bi = 0; bi < g.bulletCap; bi++) {
      var bu = g.bullets[bi];
      if (!bu.live || bu.deck !== T2.ROOM_QUEEN) continue;
      var wim = A.weapon(bu.kind);
      if (!wim) continue;
      /* Every weapon is drawn the same width, about twice the ball, with an
         ember halo behind it: the ball is the only plain chrome on the table,
         so the eye finds it without sorting a weapon from it. The spin still
         says how fast each one is going. */
      var wxp = self.px(bu.x), wyp = self.py(bu.y), hr = 0.30 * PPU;
      var hg = ctx.createRadialGradient(wxp, wyp, 0, wxp, wyp, hr);
      hg.addColorStop(0,    'rgba(255,241,212,0.52)');
      hg.addColorStop(0.42, 'rgba(216,154,96,0.24)');
      hg.addColorStop(1,    'rgba(150,54,32,0)');
      ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.fillStyle = hg;
      ctx.beginPath(); ctx.arc(wxp, wyp, hr, 0, 7); ctx.fill(); ctx.restore();
      stamp(wim, bu.x, bu.y, 0.48, 1, bu.t * (6 + bu.kind * 3));
    }
  }

  /* --- DEBRIS ----------------------------------------------------- */
  for (var di = 0; di < s.shards.length; di++) {
    var sh = s.shards[di];
    var sim = A.shard(sh.k);
    if (!sim) continue;
    /* Its own size, and dimmer than the ball: the fade is squared so
       most of a shard's life is spent on the way out rather than at
       full strength. See qnShards for the measurement. */
    var sa = Math.max(0, 1 - sh.t / sh.life);
    stamp(sim, sh.x, sh.y, sh.sz || 0.16, 0.8 * sa * sa, sh.rot);
  }

  /* The collapse's wash, over everything that is still standing. */
  if (s._wash > 0) {
    ctx.save();
    ctx.fillStyle = 'rgba(255,248,230,' + (s._wash * s._wash * 0.92).toFixed(3) + ')';
    ctx.fillRect(0, 0, this.px(T2.W), this.py(0));
    ctx.restore();
  }

  /* --- THE WAY OUT ------------------------------------------------ */
  if (s.phase === 'exit') {
    var ex2 = g.qnExit();
    var r2 = QX.EXIT_R * PPU * (1 + 0.06 * Math.sin(g.clock * 7));
    ctx.save();
    ctx.lineWidth = Math.max(2, 3 * LW);
    ctx.strokeStyle = '#d8c9a8';
    ctx.beginPath(); ctx.arc(this.px(ex2[0]), this.py(ex2[1]), r2, 0, 7); ctx.stroke();
    ctx.globalAlpha = 0.35;
    ctx.beginPath(); ctx.arc(this.px(ex2[0]), this.py(ex2[1]), r2 * 1.5, 0, 7); ctx.stroke();
    ctx.restore();
  }
};

/* Her lives, outside the board shake for the reason the Seraphim's
   are: a readout that shakes says the screen is shaking. */
View.prototype.drawQueenPips = function () {
  var g = this.g, s = g.qn;
  if (!s || !s.live || s.phase === 'fade' || s.phase === 'won') return;
  var ctx = this.ctx, T2 = Pinball.T;
  var n = s.livesMax;
  var x0 = this.px(T2.W / 2) - (n - 1) * 7 * LW / 2;
  /*
   * AT THE FLOOR, NOT AT THE CEILING.
   *
   * The Seraphim's sit at 8.45 because his head hangs below that. Hers
   * does not -- her crown is at 8.94 -- so the same line put the pips
   * across her face. They sit under the bats instead, where the only
   * thing that passes is a ball already on its way out.
   */
  var y0 = this.py(T2.ROOM_QUEEN * T2.PITCH + 0.45);
  ctx.save();
  for (var i = 0; i < n; i++) {
    ctx.beginPath();
    ctx.arc(x0 + i * 7 * LW, y0, 2.6 * LW, 0, 7);
    ctx.fillStyle = (i < s.lives) ? '#d8c9a8' : 'rgba(216,201,168,.22)';
    ctx.fill();
  }
  ctx.restore();
};

/*
 * RUN A DRAW CALLBACK ON THIS FLOOR'S PIXEL GRID.
 *
 * The callback draws exactly as it always did, in buffer coordinates,
 * into a scratch canvas 1/g the size with a 1/g transform on it. The
 * result is blitted back at g with smoothing off, so every curve the
 * callback drew lands on the grid instead of between it.
 *
 * Scratch is transparent, so the blit carries only what was drawn and
 * nothing underneath is touched. It is allocated once and cleared per
 * frame; at a quarter of the window in each axis it is a sixteenth of
 * the pixels, which is cheaper than the drawing it replaces.
 */
View.prototype.onGrid = function (g, draw) {
  if (!g || g < 2) { draw(); return; }
  var w = Math.ceil(this.nw / g), h = Math.ceil(this.nh / g);
  if (!this.gridCv || this.gridCv.width !== w || this.gridCv.height !== h) {
    this.gridCv = global.document.createElement('canvas');
    this.gridCv.width = w; this.gridCv.height = h;
  }
  var g2 = this.gridCv.getContext('2d');
  if (!g2) { draw(); return; }
  g2.setTransform(1, 0, 0, 1, 0, 0);
  g2.clearRect(0, 0, w, h);
  g2.scale(1 / g, 1 / g);
  var keep = this.ctx;
  this.ctx = g2;
  try { draw(); } finally { this.ctx = keep; }
  var sm = keep.imageSmoothingEnabled;
  keep.imageSmoothingEnabled = false;
  keep.drawImage(this.gridCv, 0, 0, w * g, h * g);
  keep.imageSmoothingEnabled = sm;
};

/*
 * THE RING IS DRAWN, NOT PAINTED, AND THAT IS WHY IT WAS TOO SHARP.
 *
 * "I thought the bumpers were already pixelated, weren't you
 * extracting them from the pixelated background?" They were never
 * extracted and they never can be: the ring TURNS, one revolution
 * every eighteen seconds, and a painting cannot hold a thing that
 * moves. It is the one piece of furniture on this table with no fixed
 * place to be painted in, which is why the Vault's art declares
 * omits.bumper and the engine draws all eight on every frame.
 *
 * So they are canvas arcs, and canvas arcs have no resolution. Pulled
 * out here so they can be run through onGrid: the same drawing, laid
 * on the floor's own pixel grid instead of between it.
 */
/*
 * A STRUCK THING MOVES; THE ROOM DOES NOT.
 *
 * "All this vibration stuff is weird when 1 element vibrates all the
 * elements on the screen. Only the element being interacted with
 * should vibrate. Otherwise it looks like a template wide vibration."
 *
 * That is the correct objection to screen shake as a general tool and
 * it is worth stating properly: translating the whole frame says the
 * CABINET was struck. A ball hitting one pop bumper did not strike
 * the cabinet -- it struck the pop bumper. Moving everything to say
 * so moves the bats too, and the bats are the one thing the player's
 * hands are on, so it reads as the controls shaking rather than as a
 * hit landing.
 *
 * So the kick is local now: the object that fired is drawn offset for
 * as long as its own flash lasts, and nothing else on the board
 * knows. The board-wide shake survives in exactly one place, where
 * the thing being struck IS the room -- the Warden coming apart and
 * putting itself back together.
 *
 * Two pixels, decaying with the flash. It is meant to be felt rather
 * than seen; anything larger and the object looks detached from the
 * painting it sits in.
 */
function kick(flash, span) {
  var k = Math.max(0, Math.min(1, (flash || 0) / (span || 0.11)));
  if (k <= 0) return null;
  var a = k * 2.0;
  return [(Math.random() - 0.5) * a, (Math.random() - 0.5) * a];
}

View.prototype.drawBumpers = function (t, P) {
  var bc = this.ctx, i, Pi = P;
  /*
   * THE RING LEAVES THE BOARD WHEN THE WARDEN DOES. "The bumpers
   * flying off in every direction and the whole board shaking... then
   * the resurrection triggers the bumpers to come back."
   *
   * One number does it, the engine's wfly, which runs 0 to 1 on the
   * death and 1 to 0 on the resurrection -- so this is not two
   * animations, it is one journey played in both directions, and the
   * pops land back exactly on the ring they left because they return
   * along the radius they went out on.
   *
   * They fly OUTWARD FROM THE NEST and not in random directions,
   * which is the detail that makes it read as the skull doing it
   * rather than as a physics accident: eight objects leaving one
   * centre at once is an explosion, eight objects leaving in eight
   * unrelated directions is noise. The travel is cubed on the way out
   * so they leave fast and keep going, and the fade is held back
   * until they are well clear, so the eye follows a pop rather than
   * losing it in the first frame.
   */
  var fly = this.g.wfly || 0;
  var dying = this.g.wphase === 'die';
    if (t.bumpers && P) for (i = 0; i < t.bumpers.length; i++) {
      var bm = t.bumpers[i], hot = bm.lit > 0;
      var fx = 0, fy = 0, fa = 1, fr = 1;
      /* the pop's own recoil, and no other object's */
      var kk = hot ? kick(bm.lit, 0.11) : null;
      if (kk) { fx += kk[0] / PPU; fy -= kk[1] / PPU; }
      if (fly > 0 && bm.orbit) {
        var dx = bm.x - bm.orbit.cx, dy = bm.y - bm.orbit.cy;
        var dl = Math.sqrt(dx * dx + dy * dy) || 1;
        /* eased hard: a thrown thing covers most of its distance in
           the first third of the time it is visible */
        var e = dying ? Math.pow(fly, 0.6) : Math.pow(fly, 1.7);
        var reach = e * 5.4;
        fx = (dx / dl) * reach; fy = (dy / dl) * reach;
        fa = 1 - Math.min(1, Math.max(0, (fly - 0.45) / 0.55));
        fr = 1 + e * 0.35;          /* and they tumble toward the eye */
        if (fa <= 0.02) continue;
      }
      /* The plate paints the rosette; what it cannot paint is the
         moment one fires. Same rule as every other object. */
      /*
       * A PAINTED POP THAT FIRES IS A GLOW TOO. Where the art draws
       * the rosette there is nothing to add but the light; where it
       * does not -- the Vault's ring turns, so no painting can hold it
       * -- the disc below is the object and still has to be drawn.
       */
      if (this.plated && !this.omits.bumper) {
        if (hot) this.hitGlow(bm.x + fx, bm.y + fy, bm.r * 1.9, 'EMBER', 1);
        continue;
      }
      if (fly > 0) {
        /*
         * A POP IN FLIGHT IS STILL A POP. It was drawn in EMBER with a
         * glow behind it, on the theory that it was lit by the blast.
         * "They looked cheesy with the yellow overlay since that
         * doesn't match the gold metallic of the platform."
         *
         * Right, and the theory was wrong anyway: these are machined
         * metal rings leaving a dark board, and a thing that lights up
         * as it is thrown reads as a cartoon. Lit from the front, a
         * tumbling object does not change colour -- it changes SIZE
         * and it dims as it goes. The drama is the motion.
         */
        var fb = (bm.orbit && global.PBBlade) ? global.PBBlade.get() : null;
        bc.save();
        bc.globalAlpha = fa;
        if (fb) {
          var fw = bm.r * 2 * 1.62 * fr * PPU;
          var fh = fw * (fb.height / fb.width);
          bc.translate(this.px(bm.x + fx), this.py(bm.y + fy));
          /* Thrown, it keeps turning -- faster, because it is not being
             carried any more and nothing is holding it. */
          bc.rotate(-this.g.clock * 4.1);
          bc.drawImage(fb, -fw / 2, -fh / 2, fw, fh);
        } else {
          this.disc(bm.x + fx, bm.y + fy, bm.r * fr, 'SHELL', false);
        }
        bc.restore();
        continue;
      }
      /*
       * THE RING TURNS ON BLADES, NOT ON DRAWN DISCS.
       *
       * "The bumpers spinning around the warden's skull are just
       * generated pixels, so they look kind of out of place in the game
       * because everything else is textured images." They were: eight
       * drawn discs on a board where every other object is a rendered
       * photograph of a machined thing.
       *
       * So the orbiting ones are the skull star that was made for the
       * Queen's court to throw, tinted toward the Vault's brass -- see
       * pinball-blade-art.js. The pops that do not orbit keep the drawn
       * disc: those sit in a nest the board art paints around, and a
       * photograph dropped into a painting is the same mismatch the
       * other way round.
       *
       * AND EACH ONE TURNS AGAINST THE RING. The ring carries them
       * clockwise; each blade spins counter-clockwise on its own centre,
       * which is both what the blades' sweep asks for and the reason the
       * ring reads as machinery rather than as eight objects being
       * carried past.
       */
      var blade = (bm.orbit && global.PBBlade) ? global.PBBlade.get() : null;
      if (blade) {
        var bw = bm.r * 2 * 1.62 * PPU;            /* the blades reach past the collider */
        var bh = bw * (blade.height / blade.width);
        bc.save();
        bc.translate(this.px(bm.x), this.py(bm.y));
        bc.rotate(-this.g.clock * 2.35);
        bc.drawImage(blade, -bw / 2, -bh / 2, bw, bh);
        bc.restore();
        /* Lit, it is the same object with the light on it rather than
           a different colour of it. */
        if (hot) this.hitGlow(bm.x, bm.y, bm.r * 1.7, 'EMBER', 1);
        continue;
      }

      /* SHELL at rest, not the deck's accent ramp -- the Reliquary's
         accent is ICHOR, so every bumper on that floor sat there teal.
         The accent ramp is for the moment it FIRES. */
      var ramp = hot ? 'EMBER' : 'SHELL';
      this.disc(bm.x, bm.y, bm.r, ramp, hot);
      /*
       * A VALVE, NOT A FACE -- and this is the third design, because the
       * first two both failed the same way for a reason that is not
       * about craft.
       *
       * Two dark spots side by side above a horizontal line is a FACE.
       * The brain assembles that into an expression at eighteen pixels
       * whatever the artist intended, which is why the first version
       * was called a smiley and the second, a proper bone cranium with
       * angular sockets and a nasal aperture, was called an angry emoji.
       * Both were bilateral with two features and a line. Drawing them
       * better does not help; the problem is the arrangement.
       *
       * So: ROTATIONAL SYMMETRY AND ONE CENTRE FEATURE. Six chitin ribs
       * fanning inward from the collar onto a single almond aperture,
       * with a wet pixel in its throat. There is no pair for the face
       * detector to find, and a radial iris is a better pinball object
       * anyway -- it says "this will throw the ball back" rather than
       * "this is looking at you".
       *
       * On a hit the aperture dilates by a pixel and the ribs flash.
       */
      /*
       * BUILT FROM GROK'S FURNITURE SHEET, which settled an argument two
       * attempts had lost. The disc is not a cap with features on it --
       * IT IS MADE OF RIBS. Fourteen bone wedges fanning from the rim
       * onto a lit collar and a single dark almond aperture, with one
       * wet pixel at the edge for "live".
       *
       * There is nothing bilateral anywhere in it, which is the whole
       * point: two dark spots above a line is a FACE at eighteen pixels
       * however carefully it is drawn, and that is why the first version
       * was a smiley and the second an angry emoji. A radial iris gives
       * the face detector nothing to pair.
       */
      var bx = Math.round(this.px(bm.x)), by = Math.round(this.py(bm.y)), br = bm.r * PPU;
      var RIBS = 14;
      bc.fillStyle = P.of(hot ? 'ROSE' : 'SHELL', hot ? 2 : 1);
      bc.beginPath(); bc.arc(bx, by, br, 0, Math.PI * 2); bc.fill();
      for (var k = 0; k < RIBS; k++) {
        var th = (k / RIBS) * Math.PI * 2 + 0.11;
        /* alternate the two bone steps so the fan has a grain rather
           than reading as a solid star */
        /* MARROW both ways. ROSE 2-3 is #6e2420/#a8403a -- fourteen red
           spokes per bumper, which is what made the Reliquary's pops
           read as red starbursts. Bone ribs are bone at rest and bright
           bone when struck; the colour change is the HIT, not the
           object. */
        bc.strokeStyle = P.of('MARROW', hot ? 4 : (k & 1 ? 3 : 2));
        bc.lineWidth = (1) * LW;
        bc.beginPath();
        bc.moveTo(bx + Math.cos(th) * br * 0.96, by + Math.sin(th) * br * 0.96);
        bc.lineTo(bx + Math.cos(th) * br * 0.40, by + Math.sin(th) * br * 0.40);
        bc.stroke();
      }
      /* the lit collar the ribs close onto */
      bc.strokeStyle = P.of('MARROW', hot ? 4 : 3); bc.lineWidth = (1) * LW;
      bc.beginPath(); bc.arc(bx, by, Math.max(2, br * 0.38), 0, Math.PI * 2); bc.stroke();
      /* the aperture, dilating by a pixel on a hit */
      var ar = Math.max(2, Math.round(br * (hot ? 0.34 : 0.26)));
      bc.fillStyle = P.of('SHELL', 0);
      bc.beginPath();
      bc.ellipse(bx, by, Math.max(1, Math.round(ar * 0.58)), ar, 0, 0, Math.PI * 2);
      bc.fill();
      /*
       * ONE WET PIXEL, AND ONLY WHILE IT IS LIVE.
       *
       * This is what the owner meant by "what are the little green dots
       * on the bumper". It was drawn at rest as well as hot, so on a
       * material deck every pop carried a permanent teal speck -- decor
       * in the one ramp this palette reserves for LIT. A pixel that is
       * always on is not a signal.
       */
      if (hot) {
        bc.fillStyle = P.of('ICHOR', 4);
        bc.fillRect(Math.round(bx + br * 0.52), Math.round(by + br * 0.52), 2, 2);
      }
    }
};

/*
 * A COLOUR OUT OF THIS FLOOR'S OWN PAINTING, by percentile.
 *
 * The plate's palette is 256 entries sorted dark to light at build
 * time, so asking for the 80th is asking for "a step above the mid
 * tone OF THIS BOARD" -- which is a different colour on every floor
 * and tracks whatever the art does next.
 *
 * It exists because a fixed palette step cannot. SHELL 3 was picked
 * for the Gallery's target when that board was a pale grey; the board
 * was then tone-matched down to the Pit's exposure and the same step
 * became 2.2x the luminance of the floor under it, and browner --
 * "can you fix the hue of the U sling." The fix is not a better
 * constant. It is not to use a constant.
 */
/*
 * NO DECK IS FITTED. The plates are drawn 1:1 and this is the third
 * and final answer to a question that got two wrong ones first.
 *
 * The first was a seven-landmark least-squares fit on the Pit, which
 * drew that board 2.8% wider and 4.4% taller than the window -- and
 * since those two differ, the painting's own aspect ratio changed.
 * "Level 1 is not dead center. Also, is level 1 narrowed horizontally
 * too?" Yes, by 1.6%, and the owner saw it the same way he saw level
 * 2's 7% a few hours earlier.
 *
 * The second was a two-point fit on the Gallery, which did the same
 * thing harder.
 *
 * Both came off one ring-detection pass, and that pass has now been
 * caught wrong three times -- it put level 2's upper port 10px BELOW
 * its sensor when the painted socket is 33px ABOVE it. A measurement
 * that unreliable has no business scaling a 768x1152 painting that
 * was drawn for a 768x1152 window.
 *
 * So the board is drawn at the size it was painted, and the things
 * that are genuinely out of register are moved ONE AT A TIME, by the
 * element rather than by the board: see HOLD_NUDGE in the engine. A
 * ball that stops a third of an inch low is a ball that stops low; it
 * is not evidence that the whole floor is the wrong size.
 */
View.prototype.plateFit = function () {
  return [0, 0, this.nw, this.nh];
};

View.prototype.plateTone = function (q, fallback) {
  var P = global.PBPlate;
  var pal = (P && P.pal) ? P.pal(this.deck || 0) : null;
  if (!pal || !pal.length) return fallback;
  var i = Math.round((pal.length - 1) * q);
  return pal[i < 0 ? 0 : (i >= pal.length ? pal.length - 1 : i)];
};

/*
 * A HIT IS A LIGHT, NOT A SHAPE.
 *
 * "Overlays on elements when hit aren't really going to look good
 * anymore. We're better off doing a little effect or color overlay
 * than trying to put a geometric shape over anything this hi res."
 *
 * He is right, and what changed is the board. Every flash on this
 * table was a POLYGON -- a rim traced round a standup, a disc over a
 * pop, a filled triangle on a sling -- because the floors were drawn
 * from the same five-colour palette the objects were, and a stroked
 * outline sat in that. On a photograph it is a sticker: the painting
 * already models the object, with its own highlight and its own
 * shadow, and a hard-edged shape laid over it can only disagree.
 *
 * THE RULE THIS REPLACES IS NOT WRONG, IT IS OUT OF DATE. "rgba over a
 * tiled board is a different colour over every tile, which is exactly
 * what a five-colour palette exists to prevent" -- true of a tiled
 * board, and none of these floors is tiled any more. A wash over a
 * photograph is just light falling on it.
 *
 * So a hit is a radial glow in the accent, composited as LIGHT rather
 * than paint, with no edge anywhere in it. It brightens what the
 * painting already drew instead of covering it.
 */
/*
 * A TARGET THE PAINTING LEAVES OUT IS CUT FROM THE PAINTING ANYWAY.
 *
 * "The U panel is particularly problematic now because it is a full
 * on geometric shape. You're better off extracting a panel from the
 * background to place there."
 *
 * Right, and it can be done without any new art at all: the piece of
 * board DIRECTLY UNDER the target already is the right material, lit
 * from the right angle, at the right resolution. Lift it, brighten it
 * a step, and lay it back a pixel up and left over its own shadow,
 * and the target is a plate of this floor standing proud of this
 * floor. Nothing can be out of style with itself.
 *
 * Built once per target and cached -- it is one getImageData at the
 * first frame that needs it, and the plate never changes afterwards.
 */
View.prototype.liftPanel = function (key, pts) {
  this.panels = this.panels || {};
  if (this.panels[key] !== undefined) return this.panels[key];
  this.panels[key] = null;
  var P = global.PBPlate, doc = global.document;
  if (!P || !P.plate || !doc) return null;
  var mk = function (w, h) {
    var c = doc.createElement('canvas'); c.width = w; c.height = h; return c;
  };
  var plate = P.plate(this.deck || 0, mk);
  if (!plate) return null;
  var x0 = pts[0].x, x1 = x0, y0 = pts[0].y, y1 = y0, i;
  for (i = 1; i < pts.length; i++) {
    if (pts[i].x < x0) x0 = pts[i].x; if (pts[i].x > x1) x1 = pts[i].x;
    if (pts[i].y < y0) y0 = pts[i].y; if (pts[i].y > y1) y1 = pts[i].y;
  }
  /* the plate is stored at its own size; map buffer pixels onto it */
  /* through the same fit the blit uses, or a lifted panel comes off
     the wrong part of the board */
  var ff = this.plateFit(this.deck || 0);
  var sx = plate.width / ff[2], sy = plate.height / ff[3];
  var bx = Math.round(this.px(x0)), by = Math.round(this.py(y1));
  var bw = Math.max(2, Math.round((x1 - x0) * PPU));
  var bh = Math.max(2, Math.round((y1 - y0) * PPU));
  var cv = mk(bw, bh), c2 = cv.getContext && cv.getContext('2d');
  if (!c2) return null;
  c2.imageSmoothingEnabled = false;
  c2.drawImage(plate, (bx - ff[0]) * sx, (by - ff[1]) * sy, bw * sx, bh * sy, 0, 0, bw, bh);
  /* a step brighter, so it reads as lifted into the light rather than
     as a patch of floor pasted onto the floor */
  c2.globalCompositeOperation = 'lighter';
  c2.fillStyle = 'rgba(150,140,130,0.26)';
  c2.fillRect(0, 0, bw, bh);
  this.panels[key] = { cv: cv, x: bx, y: by, w: bw, h: bh };
  return this.panels[key];
};

/*
 * NINE WEDGES OF A PAINTING, THROWN OR GATHERED.
 *
 * spread 0 is assembled and 1 is fully apart, so death runs 0 -> 1 and
 * the resurrection runs 1 -> 0 through the same code.
 *
 * Each wedge is the WHOLE sprite drawn through a triangular clip from
 * the centre out past the corners, so the cut edges are the radii of a
 * pie and the pieces fit back together with no seam -- a grid of
 * rectangles would read as a grid, and nothing that breaks breaks into
 * squares. The reach is eased (sqrt out, square in) because debris
 * leaves fast and slows, and a resurrection that arrives at constant
 * speed looks mechanical.
 */
View.prototype.shatter = function (spr, cx, cy, w, h, spread, dying) {
  var ctx = this.bctx || this.ctx, N = 9, i;
  var p = Math.max(0, Math.min(1, spread));
  var ease = dying ? Math.sqrt(p) : p * p;
  var reach = ease * Math.max(w, h) * 0.85;
  var rad = Math.max(w, h);                 /* past every corner */
  ctx.save();
  ctx.globalAlpha = dying ? 1 - p * 0.75 : 0.25 + 0.75 * (1 - p);
  for (i = 0; i < N; i++) {
    var a0 = (i / N) * Math.PI * 2 - Math.PI / 2;
    var a1 = ((i + 1) / N) * Math.PI * 2 - Math.PI / 2;
    var am = (a0 + a1) / 2;
    ctx.save();
    ctx.translate(cx + Math.cos(am) * reach, cy + Math.sin(am) * reach);
    /* alternate the tumble so the field does not rotate as a whole */
    ctx.rotate(ease * 0.55 * (i % 2 ? 1 : -1));
    ctx.beginPath();
    ctx.moveTo(0, 0);
    ctx.lineTo(Math.cos(a0) * rad, Math.sin(a0) * rad);
    ctx.lineTo(Math.cos(am) * rad * 1.6, Math.sin(am) * rad * 1.6);
    ctx.lineTo(Math.cos(a1) * rad, Math.sin(a1) * rad);
    ctx.closePath();
    ctx.clip();
    ctx.drawImage(spr, -w / 2 - Math.cos(am) * reach, -h / 2 - Math.sin(am) * reach, w, h);
    ctx.restore();
  }
  ctx.restore();

  /*
   * THE FLASH SITS AT THE BREAK AND AT THE RETURN, not across the
   * whole sequence -- a light that is on for a second and a half is a
   * lamp, and a light that is on for a fifth of a second is an impact.
   */
  var fl = dying ? 1 - Math.min(1, p / 0.22) : 1 - Math.min(1, (1 - p) / 0.22);
  if (fl > 0.01) {
    var P = global.PBPal, hot = P ? P.of('FLIP', 4) : '#ffffff';
    var g = ctx.createRadialGradient(cx, cy, 0, cx, cy, rad * (dying ? 1.3 : 0.9));
    g.addColorStop(0, hot);
    g.addColorStop(0.35, 'rgba(255,240,220,0.55)');
    g.addColorStop(1, 'rgba(255,240,220,0)');
    ctx.save();
    ctx.globalCompositeOperation = 'lighter';
    ctx.globalAlpha = fl * 0.65;
    ctx.fillStyle = g;
    ctx.beginPath(); ctx.arc(cx, cy, rad * 1.3, 0, Math.PI * 2); ctx.fill();
    ctx.restore();
  }
};

View.prototype.hitGlow = function (wx, wy, wr, ramp, k) {
  var ctx = this.ctx, P = global.PBPal;
  if (!P || !(k > 0)) return;
  var x = this.px(wx), y = this.py(wy), r = Math.max(3, wr * PPU);
  var g = ctx.createRadialGradient(x, y, 0, x, y, r);
  var hot = P.of(ramp, 4), mid = P.of(ramp, 3);
  g.addColorStop(0, hot);
  g.addColorStop(0.30, mid);
  g.addColorStop(1, 'rgba(0,0,0,0)');
  ctx.save();
  ctx.globalCompositeOperation = 'lighter';
  ctx.globalAlpha = Math.min(1, k) * 0.26;
  ctx.fillStyle = g;
  ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2); ctx.fill();
  ctx.restore();
};

/* The centre and radius of a polygon, for a glow that has to sit on
   an object described by its corners. */
View.prototype.polyGlow = function (pts, ramp, k) {
  var x0 = pts[0].x, x1 = x0, y0 = pts[0].y, y1 = y0;
  for (var i = 1; i < pts.length; i++) {
    if (pts[i].x < x0) x0 = pts[i].x; if (pts[i].x > x1) x1 = pts[i].x;
    if (pts[i].y < y0) y0 = pts[i].y; if (pts[i].y > y1) y1 = pts[i].y;
  }
  this.hitGlow((x0 + x1) / 2, (y0 + y1) / 2,
               Math.max(x1 - x0, y1 - y0) * 0.70, ramp, k);
};

View.prototype.drawBall = function (b) {
  var ctx = this.ctx, P = global.PBPal;
  var p = b.getPosition();
  /*
   * AND A HELD BALL GOES WHERE THE HOLE IS PAINTED, not where its
   * sensor is. The lamp has been drawn at the painted hole since that
   * offset was measured; the ball sat four plate pixels below it, and
   * a held ball is parked for a visible beat with the player looking
   * straight at it -- which is the whole reason the offset was
   * measured in the first place. "Bit low."
   *
   * It is the same table and the same reasoning, applied to the other
   * thing that has to agree with the painting.
   */
  /*
   * AND THE HELD BALL IS DRAWN WHERE THE ENGINE PUT IT, full stop.
   * This used to add the art offset again on top of the one the
   * capture already applied, which is the double that put every ball
   * above its hole.
   */
  /*
   * A BALL IN THE TUBE IS IN THE TUBE.
   *
   * "There are tubes between the main hole and the top hole. I think
   * the transition shouldn't be visible, like it's traveling in the
   * tube instead of above the tube."
   *
   * The climb is a straight shot up the column from the mouth at
   * local y 4.30 to the spire at 6.83, and the painting draws a pipe
   * along exactly that line. So the ball was riding ON a tube it is
   * obviously meant to be riding IN -- the one moment on this table
   * where the art and the physics agree about where the ball is and
   * the renderer insisted on showing it anyway.
   *
   * It is hidden between the two ports and nowhere else. The column
   * is sacred and empty by design -- nothing but a transit ever
   * enters x 2.77 to 3.23 -- so there is no case where this swallows
   * a ball in play, and it reappears at the lip of the hole it is
   * arriving at rather than somewhere short of it.
   *
   * Purely a drawing rule. The ball is still there, still simulated,
   * still lands exactly where it would have.
   */
  var ld = p.y - Math.floor(p.y / T.PITCH) * T.PITCH;
  /* The climb column only exists on the two lower floors. */
  if (p.x > 2.77 && p.x < 3.23 && ld > 4.60 && ld < 6.70 && Math.floor(p.y / T.PITCH) < 2) {
    /*
     * ONLY WHILE IT IS ACTUALLY TRAVELLING. A transit is doing twelve
     * units a second; anything that has come to rest in there is not
     * in transit, it is stuck, and an invisible stuck ball is a
     * player staring at a table that appears to have stopped working
     * with no way to tell why. The recovery that fishes it out is
     * slow enough to matter. So below walking pace it is drawn, tube
     * or no tube.
     */
    var vv = b.getLinearVelocity();
    if (vv.x * vv.x + vv.y * vv.y > 9) return;
  }

  var x = Math.round(this.px(p.x)), y = Math.round(this.py(p.y));
  var r = Math.round(T.BALL_R * PPU);

  /* The ball is cut out of the painting too -- see drawFlipper. It
     does not rotate: a rolling highlight on a sphere this size is
     noise, which the drawn version already knew. */
  var SPB = global.PBSprite, bspr = SPB && SPB.get('ball');
  if (bspr) {
    var bk = (r * 2) / bspr.width;
    ctx.save();
    /*
     * THE SHADOW IS TRANSLUCENT AND IT HAS A SOFT EDGE.
     *
     * "If it's a solid black shadow it just looks like a solid black
     * blob following the pinball, and the pinball isn't always on flat
     * surfaces. Sometimes it's on things that have depth and that are
     * curved."
     *
     * A hard VOID disc was right on a five-colour board where the
     * floor was one flat tone and a hard contact shadow was the only
     * cue that the ball was ON it rather than over it. On a
     * photographic board the floor already has its own modelling, and
     * an opaque disc does not darken that modelling -- it REPLACES
     * it, which is why it reads as a sticker rather than as shade.
     *
     * So it is painted as light being blocked instead: a radial fall
     * from 55% black at the contact point to nothing at the rim, drawn
     * a little wider than the ball. Over a pipe the ribs still read
     * through it; over the deep board it still grounds the ball.
     */
    var sx = x + 2 * LW, sy = y + 3 * LW, sr = r * 1.22;
    var sh = ctx.createRadialGradient(sx, sy, 0, sx, sy, sr);
    sh.addColorStop(0,    'rgba(0,0,0,0.55)');
    sh.addColorStop(0.55, 'rgba(0,0,0,0.38)');
    sh.addColorStop(1,    'rgba(0,0,0,0)');
    ctx.fillStyle = sh;
    ctx.beginPath(); ctx.arc(sx, sy, sr, 0, Math.PI * 2); ctx.fill();
    ctx.translate(x, y); ctx.scale(bk, bk);
    ctx.drawImage(bspr, -bspr.width / 2, -bspr.height / 2);
    ctx.restore();
    return;
  }
  if (!P) { ctx.fillStyle = '#dfe6ec'; ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2); ctx.fill(); return; }

  /* A trail, only while it is genuinely moving -- it is how the eye
     keeps hold of the ball in a busy frame, and both games in this
     lineage shipped one for exactly that reason. */
  var v = b.getLinearVelocity(), sp = Math.hypot(v.x, v.y);
  if (sp > 6) {
    var n = Math.min(3, Math.floor(sp / 9));
    for (var i = n; i >= 1; i--) {
      ctx.fillStyle = P.of('BONE', i === 1 ? 2 : 1);
      ctx.beginPath();
      ctx.arc(Math.round(x - v.x * i * 0.009 * PPU), Math.round(y + v.y * i * 0.009 * PPU),
              Math.max(1, r - i), 0, Math.PI * 2);
      ctx.fill();
    }
  }

  /*
   * THE SHADING STEPS SCALE WITH THE BALL, which they did not.
   *
   * Every offset here was a literal pixel: a shadow 2 across, a body
   * inset by 1, a 2x2 specular. At PPU 32 the ball is 4 pixels across
   * and those are the whole sphere. At 128 it is 17 across and they
   * are invisible -- so a ball that was carefully shaded came out as
   * a flat disc with a speck on it, "flat graphics that stick out
   * like sore thumbs" against a board that now has real relief.
   *
   * Four tones instead of three, because at this size there is room
   * for one: rim, terminator, body, and the lit cap. Stepped, never
   * blended -- a gradient is the one thing this palette cannot do.
   */
  ctx.fillStyle = P.of('VOID', 0);                 /* contact shadow */
  ctx.beginPath(); ctx.arc(x + 2 * LW, y + 3 * LW, r, 0, Math.PI * 2); ctx.fill();

  ctx.fillStyle = P.of('BONE', 1);                 /* rim, all the way round */
  ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2); ctx.fill();
  ctx.fillStyle = P.of('BONE', 2);                 /* terminator side */
  ctx.beginPath(); ctx.arc(x, y, Math.max(1, r - LW), 0, Math.PI * 2); ctx.fill();
  ctx.fillStyle = P.of('BONE', 3);                 /* body, lit from upper left */
  ctx.beginPath(); ctx.arc(x - LW * 0.8, y - LW * 0.8, Math.max(1, r - LW * 1.9), 0, Math.PI * 2); ctx.fill();
  ctx.fillStyle = P.of('BONE', 4);                 /* the one white on the table */
  ctx.beginPath(); ctx.arc(x - r * 0.42, y - r * 0.42, Math.max(1, r * 0.26), 0, Math.PI * 2); ctx.fill();
};

View.prototype.draw = function () {
  this.resize();
  var ctx = this.bctx || this.ctx;
  var saveCtx = this.ctx;
  this.ctx = ctx;                       /* everything below draws native */
  /*
   * SCREEN SHAKE, AND IT HAS TO BE APPLIED AFTER THE CLEAR.
   *
   * "Are you unable to shake the board on the skull resurrection? I
   * see no shaking." There was none -- and not only there. This
   * translated the context and then called clear(), whose first line
   * is setTransform(1,0,0,1,0,0). Every shake this table has ever
   * asked for was wiped one statement after it was applied: bumpers,
   * jackpots, the knocker, the Warden's death, all of it.
   *
   * It survived unnoticed because shake is the one effect with no
   * still frame to check. A screenshot of a shaking table and a
   * screenshot of a still one are the same picture; it only exists as
   * a difference BETWEEN frames, which is exactly the kind of thing
   * the render harness was built to catch and was not yet asking
   * about. It is now.
   *
   * clear() runs first and fills the whole buffer with VOID, so the
   * strip the offset uncovers is cabinet black rather than last
   * frame's smear.
   *
   * SMALL, STILL. Two pixels on a bumper, more on a jackpot. The only
   * thing allowed past that is the Warden coming back, which stops
   * the game to do it.
   */
  var sh = this.g.shake || 0;
  this.clear();
  /* The scare sits over the empty board: the floor is drawn, but none of
     her figures or the ball, until she is past the edges. */
  var qs = this.g.qn;
  var scaring = !!(qs && qs.scare && qs.phase === 'fade' && qs.t > this.g.QN_FADE);
  ctx.save();
  if (sh > 0) ctx.translate((Math.random() - 0.5) * sh, (Math.random() - 0.5) * sh);
  this.drawTable();
  this.drawFeatures();
  /* The chamber's own objects, over its board and under the bats and
     the ball. Nothing draws when the fight is not running. */
  /*
   * AND THE BOSS ART IS ASKED FOR HERE, a floor or a fight ahead of
   * when it is needed.
   *
   * The Seraphim's is wanted once the player is on the top floor or has
   * a raid running, because that is the only place the Warden can be
   * killed and the only way into his room. The Queen's is wanted the
   * moment his fight starts, which buys her the thirty seconds of it.
   *
   * Cheap enough to sit in the frame: after the first call it is a
   * property read. See pinball-art-lazy.js.
   */
  if (global.PBArt) {
    var gg = this.g;
    if (gg.floor >= Pinball.T.DECKS - 1 || gg.raidLevel || gg.sx) {
      global.PBArt.need('seraphim');
    }
    if (gg.sx) { global.PBArt.need('queen'); global.PBArt.need('scare'); }
  }
  if (!scaring) {
    this.drawSeraphim();
    this.drawQueen();
  }
  /* Every deck's, not just the bottom one's -- on a stack the player
     can be on any floor, and the others are visible as they scroll by. */
  var hideFlippers = scaring || !!(qs && qs.live && qs.phase === 'won');
  if (!hideFlippers) for (var d = 0; d < this.g.decks.length; d++) {
    this.drawFlipper(this.g.decks[d].flipL);
    this.drawFlipper(this.g.decks[d].flipR);
  }
  if (!scaring) for (var i = 0; i < this.g.balls.length; i++) this.drawBall(this.g.balls[i]);
  if (qs && qs.live && qs.phase === 'fade' && !scaring) {
    ctx.save();
    ctx.fillStyle = 'rgba(0,0,0,' + Math.max(0, Math.min(1, qs.t / this.g.QN_FADE)).toFixed(3) + ')';
    ctx.fillRect(0, 0, this.px(Pinball.T.W), this.py(0));
    ctx.restore();
  }
  ctx.restore();

  /*
   * THE SKULL LETTERS DO NOT SHAKE. "The Ls shouldn't shake on the
   * skull resurrection."
   *
   * They are drawn after the restore, which is to say outside the
   * board-wide offset, and that is the right side of the line for
   * what they are. Everything else in here is a PHOTOGRAPH of a thing
   * bolted to a table -- when the table moves, it moves. A letter is
   * not bolted to anything; it is a readout printed over the top,
   * closer to the score than to the target it names. A readout that
   * shakes says the SCREEN is shaking, which is the whole complaint
   * about board-wide shake restated one element smaller.
   *
   * The camera is unaffected: it lives in px()/py(), not in the
   * transform, so the letters still track the floor they belong to.
   */
  this.drawLetters();
  this.drawSeraphimPips();
  if (!scaring) this.drawQueenPips();
  this.drawScare();

  this.ctx = saveCtx;
  this.present();
};

/*
 * The one blit. Smoothing off, integer offset, so a native pixel
 * becomes a clean block rather than a resampled smudge.
 */
View.prototype.present = function () {
  if (!this.buf) return;
  var ctx = this.ctx, cv = this.cv;
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.imageSmoothingEnabled = false;
  ctx.mozImageSmoothingEnabled = false;
  ctx.webkitImageSmoothingEnabled = false;
  ctx.fillStyle = '#000000';
  ctx.fillRect(0, 0, cv.width, cv.height);
  ctx.drawImage(this.buf, 0, 0, this.nw, this.nh,
                this.bx, this.by,
                Math.round(this.nw * this.blit), Math.round(this.nh * this.blit));
};

/* ------------------------------------------------------------------ *
 * INPUT
 * ------------------------------------------------------------------ *
 * FLIPPERS GO STRAIGHT TO THE PHYSICS ON keydown, not via a flag read
 * on the next frame. One frame of latency is 16ms and it is FELT -- a
 * pinball player times a flip to within a few tens of milliseconds, and
 * a table that is late is a table that feels wrong without anyone being
 * able to say why.
 */
function bindInput(game, canvas) {
  var down = {};
  function set(code, on) {
    if (down[code] === on) return;        /* ignore key repeat */
    down[code] = on;
    /* Through the game, not at a particular deck's bats: on a stacked
       table both buttons drive every floor's flippers at once. */
    if (code === 'left')  game.pressLeft(on);
    if (code === 'right') game.pressRight(on);
    if (code === 'launch') game.plungerHeld = on;
  }
  /*
   * THE NUDGE KEYS FLANK THE FLIPPER KEYS. A and D already flip, so Q
   * and E are the shoves either side of them and S is the shove
   * forward -- the hand never leaves the cluster it is already on, and
   * none of the three is a key the game already means something by.
   */
  function nudgeKey(k) {
    if (k === 'q' || k === 'Q') return [-1, 0.25];
    if (k === 'e' || k === 'E') return [1, 0.25];
    if (k === 's' || k === 'S') return [0, 1];
    return null;
  }
  function keyCode(e) {
    var k = e.key;
    if (k === 'ArrowLeft' || k === 'a' || k === 'A' || k === 'z' || k === 'Z') return 'left';
    if (k === 'ArrowRight' || k === 'd' || k === 'D' || k === '/') return 'right';
    /* UP as well as Space, so the whole game is playable one-handed
       from the arrow cluster: left, right and plunge without ever
       reaching across the keyboard. */
    if (k === ' ' || k === 'ArrowUp' || k === 'ArrowDown' ||
        k === 'w' || k === 'W' || k === 'Enter') return 'launch';
    return null;
  }
  global.addEventListener('keydown', function (e) {
    var nk = nudgeKey(e.key);
    if (nk) { e.preventDefault(); game.nudge(nk[0], nk[1]); return; }
    var c = keyCode(e); if (!c) return; e.preventDefault(); set(c, true);
  });
  global.addEventListener('keyup', function (e) {
    var c = keyCode(e); if (!c) return; e.preventDefault(); set(c, false);
  });

  /* TOUCH: the left half of the screen is the left flipper and the right
     half the right, which is how every pinball app does it and what a
     thumb expects. Multi-touch, so both flippers can be held at once. */
  function touchSide(t) {
    var box = canvas.getBoundingClientRect();
    return (t.clientX - box.left) < box.width / 2 ? 'left' : 'right';
  }
  /*
   * AND THE PLUNGER, WITHOUT A BUTTON FOR IT.
   *
   * A phone has no spare thumb and no room for a third control, so the
   * screen means different things at the only two moments that exist:
   * while a ball is sitting in the shooter lane, ANY touch pulls the
   * plunger and letting go fires it; once the ball is in play, the
   * same touches are the flippers.
   *
   * There is never a moment when both readings are plausible -- the
   * ball is either waiting or it is not -- so this needs no mode
   * switch, no button and no explanation.
   */
  var active = {};
  function waiting() {
    return game.ready || (game.ballInLane && game.ballInLane());
  }
  function onStart(e) {
    for (var i = 0; i < e.changedTouches.length; i++) {
      var t = e.changedTouches[i];
      active[t.identifier] = waiting() ? 'launch' : touchSide(t);
      set(active[t.identifier], true);
    }
    e.preventDefault();
  }
  function onEnd(e) {
    for (var i = 0; i < e.changedTouches.length; i++) {
      var t = e.changedTouches[i], side = active[t.identifier];
      delete active[t.identifier];
      /* Only release if no other finger is still holding that side. */
      var still = false;
      for (var k in active) if (active[k] === side) still = true;
      if (!still) set(side, false);
    }
    e.preventDefault();
  }
  canvas.addEventListener('touchstart', onStart, { passive: false });
  canvas.addEventListener('touchend', onEnd, { passive: false });
  canvas.addEventListener('touchcancel', onEnd, { passive: false });

  /*
   * AND ON A PHONE YOU SHAKE THE PHONE.
   *
   * "Maybe we need a tilt gesture..." -- the gesture is the real one.
   * Every touch on the glass already means a flipper, so there is no
   * swipe or multi-touch left to spend on this without taking
   * something away; the accelerometer is the one input the table is
   * not already using, and shoving the machine IS the action.
   *
   * iOS needs permission and will only grant it from inside a user
   * gesture, so the ask rides the first tap on the board. Declining it
   * costs nothing: the keys still work, and nothing else on the table
   * depends on motion.
   */
  var lastShake = 0;
  function onMotion(e) {
    var a = e.accelerationIncludingGravity || e.acceleration;
    if (!a) return;
    var now = (global.performance && performance.now ? performance.now() : Date.now());
    if (now - lastShake < 260) return;
    /* Sideways and forward only. Up and down is the player walking. */
    var ax = a.x || 0, ay = a.y || 0;
    var mag = Math.sqrt(ax * ax + ay * ay);
    if (mag < 11) return;                 /* a deliberate shove, not a wobble */
    lastShake = now;
    game.nudge(ax / mag, Math.max(0, -ay / mag) * 0.6);
  }
  function wantMotion() {
    if (!global.DeviceMotionEvent) return;
    var DM = global.DeviceMotionEvent;
    if (typeof DM.requestPermission === 'function') {
      DM.requestPermission().then(function (r) {
        if (r === 'granted') global.addEventListener('devicemotion', onMotion);
      }).catch(function () {});
    } else {
      global.addEventListener('devicemotion', onMotion);
    }
  }
  canvas.addEventListener('touchstart', function once() {
    canvas.removeEventListener('touchstart', once);
    wantMotion();
  }, { passive: true });
}

/* ------------------------------------------------------------------ *
 * THE LOOP
 * ------------------------------------------------------------------ */
/*
 * THE LOOP SCHEDULES ITSELF FIRST AND CATCHES EVERYTHING.
 *
 * It used to call requestAnimationFrame AFTER the work, so a single
 * throw anywhere in tick, track or draw meant the next frame was never
 * scheduled and the game stopped dead -- permanently, with no error
 * visible to the player and the controls apparently doing nothing.
 * That is exactly how this shipped: one bad frame and the plunger
 * "did not work", because nothing was running to notice the key.
 *
 * A game loop is the one piece of code that must survive its own
 * bugs. The next frame is booked before anything can fail, the work
 * is wrapped, and a fault is reported once rather than every frame at
 * sixty hertz.
 *
 * dt is clamped as well: a tab left in the background returns a
 * multi-second first frame, and feeding that to the physics teleports
 * the ball through the table.
 */
/*
 * AND P FREEZES IT. "P key should pause the game, that way I can
 * screenshot things that catch my eye that are transient."
 *
 * It stops the SIMULATION and keeps drawing, which is the distinction
 * that makes it useful for what he wants it for: a frozen frame still
 * gets the camera, the lamps and the say line, so what you screenshot
 * is the game and not a stale buffer. A pause that also stopped
 * drawing would hand him a blank canvas on any browser that discards
 * one.
 *
 * `last` is cleared on resume so the first frame back is not a
 * multi-second dt. The loop already clamps that, but the clamp exists
 * to survive a backgrounded tab, not to be relied on.
 */
function run(game, view) {
  var last = 0, told = false, held = false;

  /*
   * PAUSE IS A METHOD NOW, NOT JUST A KEY.
   *
   * It lived entirely inside this closure behind a keydown handler,
   * which is fine on a keyboard and no use at all on the device most
   * of this game is played on: "no way to pause in a long run on the
   * go". The state still lives here -- it is the loop's -- but the
   * page can reach it, so a button can do what P does.
   */
  function setPaused(on) {
    on = !!on;
    if (on === held) return held;
    held = on;
    if (!held) last = 0;          /* so the first frame back is not a multi-second dt */
    if (game.talk) game.talk(held ? 'PAUSED' : '', held ? 999 : 0.01);
    /*
     * AND WHATEVER ELSE IS MAKING NOISE.
     *
     * Freezing the simulation stops every sound that comes FROM the
     * simulation, because nothing fires while nothing steps -- but the
     * soundtrack is a media element with its own clock and the rolling
     * loop is a sustained voice, and neither of them cares that the
     * table stopped. A paused game that keeps playing its music is not
     * paused, it is muted in one direction.
     *
     * The hook rather than a direct call, because the music belongs to
     * the page and this file has no business knowing it exists -- and
     * because the P key and the button both arrive here, so one hook
     * covers both.
     */
    if (global.PBAudio && PBAudio.roll && held) PBAudio.roll(0);
    if (typeof global.pbOnPause === 'function') global.pbOnPause(held);
    return held;
  }
  game.setPaused  = setPaused;
  game.togglePause = function () { return setPaused(!held); };
  game.paused      = function () { return held; };

  if (global.document) {
    global.document.addEventListener('keydown', function (e) {
      if (e.key !== 'p' && e.key !== 'P') return;
      var t = e.target, tag = t && t.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || (t && t.isContentEditable)) return;
      setPaused(!held);
    });
  }
  function frame(now) {
    global.requestAnimationFrame(frame);          /* booked first */
    if (!last) last = now;
    var dt = (now - last) / 1000; last = now;
    if (!(dt > 0)) return;
    if (dt > 0.1) dt = 0.1;                       /* a stall must not teleport */
    try {
      if (!held && !game.cutscene) { game.tick(dt); view.track(dt); }
      view.draw();
    } catch (e) {
      if (!told) {
        told = true;
        if (global.console && console.error) console.error('[pinball] frame failed:', e);
      }
    }
  }
  global.requestAnimationFrame(frame);
}

/* ------------------------------------------------------------------ *
 * THE ALIGNMENT TOOL
 * ------------------------------------------------------------------ *
 *
 * WHY THIS EXISTS, and it is the same reason the render harness does.
 *
 * Every element on this table that was placed by measuring the art
 * has had to be placed again, several of them three times. A ball
 * "10px below its socket" turned out to be 33px above it; a
 * seven-landmark fit stretched a whole board; a ring detector found
 * the wrong ring on two floors out of three. The failure is not
 * carelessness, it is the art: this is a photographic biomechanical
 * painting in which a dark recess, a shadow between two pipes and a
 * ball's own contact shadow are the same pixels, and no threshold
 * tells them apart.
 *
 * A person looking at the screen tells them apart instantly. So the
 * person gets the controls:
 *
 *   [ and ]   step through every adjustable element
 *   arrows    move the selected one by one buffer pixel
 *   shift     by five
 *   \         print the whole table, ready to paste
 *
 * It parks a ball in each saucer as you select it, so what you are
 * aiming is the thing you will actually see in play, and it writes
 * into the same three tables the game reads -- no second source of
 * truth and nothing to copy across by hand except the final paste.
 *
 * Admin only, bound in the page beside the deck-jump keys.
 */
function alignList(g) {
  var out = [], t = g.table, i, b;
  if (t && t.scoops) for (i = 0; i < t.scoops.length; i++) {
    b = Pinball.baseId(t.scoops[i].id);
    if (b === 'mouth' || b === 'crypt' || b === 'spire') {
      out.push({ kind: 'hold', id: t.scoops[i].id, sc: t.scoops[i] });
    }
  }
  ['S', 'K', 'U', 'L', 'L2'].forEach(function (k) {
    out.push({ kind: 'letter', id: k });
  });
  if (t && t.standups) for (i = 0; i < t.standups.length; i++) {
    if (Pinball.STANDUP_LETTER[Pinball.baseId(t.standups[i].id)]) {
      out.push({ kind: 'panel', id: t.standups[i].id,
                 base: Pinball.baseId(t.standups[i].id) });
    }
  }
  return out;
}

function Align(game, view) {
  this.g = game; this.v = view;
  this.items = alignList(game);
  this.i = 0;
}
Align.prototype.cur = function () { return this.items[this.i]; };
Align.prototype.vec = function () {
  var it = this.cur();
  if (!it) return [0, 0];
  if (it.kind === 'hold')   return Pinball.HOLD_NUDGE[it.id] || [0, 0];
  if (it.kind === 'letter') return LETTER_NUDGE[it.id] || [0, 0];
  return PANEL_NUDGE[it.base] || [0, 0];
};
Align.prototype.put = function (xy) {
  var it = this.cur();
  if (!it) return;
  if (it.kind === 'hold')        Pinball.HOLD_NUDGE[it.id] = xy;
  else if (it.kind === 'letter') LETTER_NUDGE[it.id] = xy;
  else                           PANEL_NUDGE[it.base] = xy;
};
Align.prototype.say = function () {
  var it = this.cur(), xy = this.vec();
  if (!it) return;
  this.g.talk(it.kind.toUpperCase() + ' ' + it.id + '   ' +
              (xy[0] >= 0 ? '+' : '') + xy[0].toFixed(3) + '  ' +
              (xy[1] >= 0 ? '+' : '') + xy[1].toFixed(3), 9);
};
/* Selecting a saucer parks a ball in it and jumps the camera to its
   floor, because an offset you cannot see is an offset you cannot
   judge. */
Align.prototype.deck = function (it) {
  if (it.kind === 'hold') return Math.floor(it.sc.y / Pinball.T.PITCH);
  if (it.kind === 'letter') return LETTER_FLOOR[it.id];
  return LETTER_FLOOR[Pinball.STANDUP_LETTER[it.base]];
};
Align.prototype.show = function () {
  var it = this.cur(); if (!it) return;
  var g = this.g, d = this.deck(it);
  g.floor = d;
  this.v.aligned = d;
  if (it.kind === 'hold' && g.balls.length) {
    var b = g.balls[0], xy = this.vec();
    b.setActive(true);
    b.setLinearVelocity(planck.Vec2(0, 0));
    b.setAngularVelocity(0);
    b.setPosition(planck.Vec2(it.sc.x + xy[0], it.sc.y + xy[1]));
    b.setActive(false);              /* it must not fall while you aim */
  }
  this.say();
};
Align.prototype.step = function (n) {
  this.i = (this.i + n + this.items.length) % this.items.length;
  this.show();
};
Align.prototype.nudge = function (dx, dy) {
  var xy = this.vec(), k = 1 / 128;      /* one buffer pixel */
  this.put([ +(xy[0] + dx * k).toFixed(4), +(xy[1] + dy * k).toFixed(4) ]);
  this.show();
};
Align.prototype.dump = function () {
  var h = [], l = [], p = [], k;
  for (k in Pinball.HOLD_NUDGE) h.push("  '" + k + "': [" +
      Pinball.HOLD_NUDGE[k].map(function (n) { return n.toFixed(3); }).join(', ') + "]");
  for (k in LETTER_NUDGE) l.push('  ' + k + ': [' +
      LETTER_NUDGE[k].map(function (n) { return n.toFixed(3); }).join(', ') + ']');
  for (k in PANEL_NUDGE) p.push('  ' + k + ': [' +
      PANEL_NUDGE[k].map(function (n) { return n.toFixed(3); }).join(', ') + ']');
  var txt = 'HOLD_NUDGE = {\n' + h.join(',\n') + '\n};\n\n' +
            'LETTER_NUDGE = {\n' + l.join(',\n') + '\n};\n\n' +
            'PANEL_NUDGE = {\n' + p.join(',\n') + '\n};';
  if (global.console) console.log(txt);
  this.g.talk('PRINTED TO THE CONSOLE', 4);
  return txt;
};

global.PinballAlign = Align;
global.PinballView = View;
global.pinballBindInput = bindInput;
global.pinballRun = run;

})(typeof window !== 'undefined' ? window : globalThis);
