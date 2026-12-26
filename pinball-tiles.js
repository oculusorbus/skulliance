/*
 * pinball-tiles.js -- procedural 16-bit tiles for CRYPT RAIDER.
 *
 * THE IDEA, which is the owner's: if the playfield is built from
 * seamless repeating tiles rather than one-off decals, then the board
 * IS the texture. Skinning it becomes a matter of swapping a palette
 * and a handful of tile kinds instead of commissioning art for every
 * surface. And because pixels are just numbers, the tiles can be
 * GENERATED -- which means the whole look can be designed, argued
 * about and thrown away for free, before a single token is spent
 * asking an image model for something it is hard to steer toward.
 *
 * So nothing here loads an image. Every tile is written pixel by pixel
 * into an ImageData and handed back as a canvas ready for
 * createPattern(). It runs in node too, so the seams can be tested
 * rather than eyeballed.
 *
 * THREE THINGS THAT MAKE IT READ AS 16-BIT RATHER THAN AS NOISE:
 *
 *   A TINY PALETTE. Era hardware had a few colours per tile, and the
 *   constraint is most of the look. Ramps of 4-5 steps, not gradients.
 *
 *   ORDERED DITHER. The Mega Drive and SNES faked extra shades with a
 *   fixed crosshatch, not with blending. A 4x4 Bayer threshold gives
 *   exactly that texture, and it tiles for free because the matrix is
 *   indexed by absolute pixel position.
 *
 *   HARD EDGES. No anti-aliasing anywhere. Every pixel is one palette
 *   entry. The scaling is nearest-neighbour at draw time.
 */
(function (global) {
'use strict';

/* ------------------------------------------------------------------ *
 * PALETTES
 * ------------------------------------------------------------------ *
 * Ordered dark to light. The Skulliance teal is the one fixed point;
 * everything else is built to sit with it. Keeping each ramp to five
 * steps is deliberate -- the moment a ramp has twelve steps it stops
 * looking like sprite work and starts looking like a photograph.
 */
var PAL = {
  crypt:  ['#0a141d', '#13222e', '#1d3340', '#2a4654', '#3a5b6b'],  /* cold stone */
  bone:   ['#1a1f24', '#3d4148', '#6b6f73', '#9aa0a2', '#d6d9d2'],  /* skull, ribs */
  rust:   ['#1a1210', '#33231c', '#55372a', '#7a4f36', '#a06a44'],  /* old iron */
  teal:   ['#02241f', '#044a3c', '#077a63', '#00a884', '#00c8a0'],  /* the brand */
  ember:  ['#200d06', '#4d1d08', '#8a3a0d', '#c66a16', '#f5a623'],  /* lit inserts */
  void:   ['#04070a', '#070d13', '#0b141d', '#101c27', '#162530']   /* the ground */
};

/* 4x4 Bayer. Values 0..15, used as a per-pixel threshold so a value
   halfway between two palette steps becomes a checker of both. */
var BAYER = [
  0, 8, 2, 10,
  12, 4, 14, 6,
  3, 11, 1, 9,
  15, 7, 13, 5
];

/* ------------------------------------------------------------------ *
 * WRAPPING NOISE
 * ------------------------------------------------------------------ *
 * The seam is the whole problem with generated tiles, and the fix is
 * not to blend the edges afterwards -- it is to never create a seam.
 * The lattice is taken modulo the period, so the noise lives on a
 * torus and the right edge IS the left edge by construction. No
 * mirroring, no cross-fade, no edge artefacts to find later.
 */
function hash(x, y, seed) {
  var h = x * 374761393 + y * 668265263 + seed * 1274126177;
  h = (h ^ (h >> 13)) * 1274126177;
  return ((h ^ (h >> 16)) >>> 0) / 4294967295;
}

function smooth(t) { return t * t * (3 - 2 * t); }

function vnoise(x, y, px, py, seed) {
  var xi = Math.floor(x), yi = Math.floor(y);
  var xf = x - xi, yf = y - yi;
  var x0 = ((xi % px) + px) % px, x1 = (x0 + 1) % px;
  var y0 = ((yi % py) + py) % py, y1 = (y0 + 1) % py;
  var u = smooth(xf), v = smooth(yf);
  var a = hash(x0, y0, seed), b = hash(x1, y0, seed);
  var c = hash(x0, y1, seed), d = hash(x1, y1, seed);
  var top = a + (b - a) * u, bot = c + (d - c) * u;
  return top + (bot - top) * v;
}

/*
 * Octaves at doubling lattice frequency, with SEPARATE X and Y
 * stretch. The stretch factors must be INTEGERS, and that is the whole
 * discipline of this file.
 *
 * The temptation is to write fbm(x * 0.35, y * 2.2, ...) when you want
 * a surface brushed finer vertically than horizontally. It looks right
 * and it quietly destroys the seam: scaling the coordinate changes the
 * period the noise repeats on to size/0.35, which is not the tile, so
 * the right edge no longer matches the left. It was doing exactly that
 * here, and the harness caught it on the plate tile at 64px -- a seam
 * twice as strong as the texture around it. At 32px the dithering had
 * been hiding it.
 *
 * Stretching the LATTICE instead keeps the period a whole number of
 * tiles, so the wrap survives any amount of anisotropy.
 */
function fbm(x, y, size, seed, oct, fx, fy) {
  fx = fx || 1; fy = fy || 1;
  var sum = 0, amp = 1, norm = 0, p = 2;
  for (var i = 0; i < oct; i++) {
    sum += vnoise(x * p * fx / size, y * p * fy / size,
                  p * fx, p * fy, seed + i * 101) * amp;
    norm += amp; amp *= 0.5; p *= 2;
  }
  return sum / norm;
}

/* A wave whose period divides the tile exactly. Same trap as above:
   Math.sin(y * 1.7) does not wrap on any tile size. */
function band(v, size, cycles) {
  return Math.sin(v / size * Math.PI * 2 * cycles);
}

/* ------------------------------------------------------------------ *
 * DRAWING
 * ------------------------------------------------------------------ */
function makeCanvas(w, h) {
  if (global.document && global.document.createElement) {
    var c = global.document.createElement('canvas');
    c.width = w; c.height = h;
    return c;
  }
  return { width: w, height: h, _data: new Uint8ClampedArray(w * h * 4) };
}

function hex(s) {
  return [parseInt(s.slice(1, 3), 16), parseInt(s.slice(3, 5), 16), parseInt(s.slice(5, 7), 16)];
}

/*
 * value 0..1 -> a palette entry, with the Bayer matrix deciding which
 * of the two nearest steps this particular pixel takes. That is the
 * crosshatch the era is made of.
 */
/* Which ramp STEP this pixel takes -- the Bayer threshold decides
   between the two nearest, which is the crosshatch the era is made
   of, and it tiles for free because the matrix is indexed by absolute
   pixel position. */
function pickIndex(n, v, x, y) {
  var f = Math.max(0, Math.min(1, v)) * n;
  var i = Math.floor(f);
  if (i >= n) return n;
  var t = (BAYER[(y & 3) * 4 + (x & 3)] + 0.5) / 16;
  return (f - i) > t ? i + 1 : i;
}

function pick(pal, v, x, y) {
  var n = pal.length - 1;
  var f = Math.max(0, Math.min(1, v)) * n;
  var i = Math.floor(f);
  var frac = f - i;
  if (i >= n) return pal[n];
  var t = (BAYER[(y & 3) * 4 + (x & 3)] + 0.5) / 16;
  return pal[frac > t ? i + 1 : i];
}

/* ------------------------------------------------------------------ *
 * THE TILE KINDS
 * ------------------------------------------------------------------ *
 * Each is a function of (x, y, size, seed) returning 0..1, which the
 * palette then quantises. Keeping them as scalar fields means a new
 * surface is a few lines and a palette, not a new pipeline.
 */
var KIND = {
  /*
   * DECK -- the main masonry, about 70% of every floor.
   *
   * Two courses per tile, not four: at a 16px tile, four courses is a
   * 4px block, which is 1.25cm of playfield. Real masonry, and it also
   * reads from across a phone.
   *
   * The per-brick jitter is the cheapest anti-repetition device there
   * is, because it works BELOW the tile scale -- real masonry is made
   * of blocks of slightly different stone, and one ramp step of
   * variation helps even in a run of identical tiles.
   */
  deck: function (x, y, s, seed) {
    var bh = s / 2, bw = s;
    var row = Math.floor(y / bh);
    var off = (row & 1) ? s / 2 : 0;
    var bx = (x + off) % bw, by = y % bh;
    var mortar = (bx < 1 || by < 1);
    /*
     * THE FIELD LIVES IN THE BOTTOM HALF OF ITS RAMP, and that is a
     * measurement rather than a mood.
     *
     * The reference frame's median luminance is 36 out of 255 -- half
     * the screen is black or nearly so -- and under 4% of it is both
     * bright and saturated. A board drawn across the full ramp is not
     * a darker version of that, it is a different thing: everything
     * competes, nothing reads, and the ball stops being the brightest
     * object on the table, which is the one job the palette has.
     *
     * So the masonry spans roughly steps 0 to 2 of 4, and steps 3 and
     * 4 are reserved for things that are LIT.
     */
    var v = 0.26 + fbm(x, y, s, seed, 3) * 0.40;
    v += (1 - by / bh) * 0.10 - 0.05;             /* one light, from above */
    v += (hash(Math.floor((x + off) / bw), row, seed) - 0.5) * 0.10;
    return mortar ? v * 0.40 : v;
  },

  /* ------------------------------------------------------------ *
   * THE THREE FLOORS
   * ------------------------------------------------------------ *
   * THE ONE RULE THAT KILLS "BRICKS": no surface on this table may
   * have a seam on BOTH axes.
   *
   * `deck` above tests `bx < 1 || by < 1` -- mortar on x AND y -- and
   * two-axis mortar is a lattice. A lattice is wallpaper, and it is
   * wallpaper however good the noise laid over it is. That is the
   * actual mechanism behind "bricks aren't on brand": not the colour,
   * not the noise, the lattice.
   *
   * So each floor gets seams on ONE axis, or none at all, and the
   * three are the same construction -- plate, seam, fixing -- told as
   * a decay story. The Pit is where the machine broke; the Vault is
   * where it is still intact.
   *
   * AND THEY ALL LIVE ON STEPS 0 AND 1. The old field returned
   * v 0.16-0.76, which lands on steps 2 and 3 -- so the bulk of the
   * screen was the ramp's MIDDLE, everything competed with everything,
   * and the ball stopped being the brightest object on the table,
   * which is the one job the palette has. The reference frame's median
   * luminance is 36 of 255. Steps 0-1 is what that means in numbers.
   */

  /*
   * THE PIT -- a vertebral run under wet black hide. Seams on X only
   * (that is, one horizontal trough per tile and NO vertical division
   * anywhere), so the eye reads a spine running across the floor.
   */
  pit: function (x, y, s, seed) {
    /* lattice stretched 4x in y: the grain brushes horizontally */
    var f = fbm(x, y, s, seed, 3, 1, 4);
    /*
     * THE FIELD CENTRES ON STEP 2, NOT ON STEP 1, and this is the
     * number the render harness decides.
     *
     * The art direction asked for a field mean of 11, and taken
     * literally that put the whole floor on PIT step 1 (#240000,
     * luminance 11) -- so the frame's MEDIAN came out at 11 against a
     * measured Devil's Crush reference of 36. That is not dark, it is
     * unlit: half the screen at or below luminance 11 means the floor
     * has stopped being a surface and become an absence.
     *
     * Centring on step 2 puts the median at 37 and keeps the ladder,
     * because the ladder lives in the PALETTE and not here: the three
     * floors' step 2 is 37, 104 and 72, so the Pit is still the
     * darkest deck by a factor of three with the dither doing the
     * rest.
     */
    /* Two octaves at different stretches, so the grain lies down along
       x without the second one simply reinforcing the first. The level
       is set against the render harness's tone budget, not by eye:
       0.34 puts the frame's median at 39 against a measured Devil's
       Crush reference of 36. */
    /* Less noise, more tube. The grain is evidence of a surface; the
       tube is the surface. At a third of the value sitting in noise
       the ribs read as texture over brick rather than as anatomy. */
    var v = 0.30 + f * 0.13 + fbm(x, y, s, seed + 17, 2, 2, 1) * 0.07 - 0.04;

    /*
     * THE RIBS ARE BACK, AND THE DIFFERENCE BETWEEN A RIB AND A BRICK
     * COURSE IS THE CROSS-SECTION, NOT THE SPACING.
     *
     * Three attempts banded -- brick courses, a ruled spine, a broken
     * spine -- and I concluded that any once-per-tile horizontal
     * feature reads as masonry. Grok's reskin of this exact board says
     * otherwise, and it is right: its floor is nothing BUT horizontal
     * ribs and it reads as a ribcage at a glance. Three things make
     * that work, and all three were missing:
     *
     *   A ROUND PROFILE, NOT AN EDGE. A brick course is a hard dark
     *   mortar line with flat faces either side. A rib is a cosine --
     *   it has no line in it anywhere, so there is no edge for the eye
     *   to rule off against. This is the whole difference.
     *
     *   LOW CONTRAST. The rib moves about one palette step, not three.
     *   Masonry announces its joints; a body does not.
     *
     *   NO VERTICAL BREAK, EVER, at any amplitude. The moment the
     *   horizontal line is interrupted the eye starts looking for the
     *   interruptions and finds the grid through them -- which is what
     *   the "broken spine" version did to itself.
     *
     * Three ribs per tile, so the period is about eleven pixels rather
     * than thirty-two, which is the proportion in the reference.
     */
    /*
     * TUBES, NOT WAVES. A pure cosine at low amplitude is a ripple;
     * what the reference actually draws is a stack of rounded tubes,
     * and a tube has three parts the ripple has none of:
     *
     *   a LIT CROWN, one pixel, at the top edge of each tube
     *   a FALLOFF down its body, bright to dark
     *   a DARK SEAM where the next tube begins
     *
     * The seam is a hard edge and that is allowed here, where it was
     * not allowed for masonry, because it is one edge per TUBE rather
     * than one per tile -- four per tile at an eight-pixel pitch,
     * which the eye reads as anatomy rather than as courses.
     *
     * FOUR, NOT THREE, and that is the tile harness's call rather
     * than mine. At three the period is 10.667 pixels, so the tube
     * edge at the tile's own boundary lands exactly on a pixel row
     * while the two interior edges fall between rows and soften --
     * the wrap was 2.4x harder than anything inside the tile, which
     * is a seam you can see across the board. An integer period makes
     * every edge identical, including the one at the join.
     */
    /*
     * AND THE TUBE EDGES WOBBLE A PIXEL ACROSS THE WIDTH.
     *
     * A dead-straight edge spanning every column puts the entire
     * discontinuity into one row-pair, which is a hard line the seam
     * harness is right to object to -- and which looks like a pipe,
     * not a rib. One pixel of noise-driven offset per column spreads
     * it over three rows and costs nothing. The offset is a function
     * of x alone and x wraps, so the tile still tiles.
     */
    var per = s / 2;
    var wob = Math.floor(fbm(x, 0, s, seed + 9, 2, 1, 1) * 2.9);
    var ry = (y + wob) % per;
    v += (1 - ry / per) * 0.30 - 0.13;
    if (ry < 1) v += 0.14;                        /* the lit crown */
    else if (ry > per - 1.3) v -= 0.14;           /* the seam beneath */
    /* WET. A sparse checker of the step above on the crests, which is
       how the era drew a wet surface -- not a blend, a dither. */
    if (f > 0.70 && ((x + y) & 1) === 0) v += 0.10;

    /* SLAG, three blobs placed on the torus so one that runs off an
       edge comes back on the other. A blob clipped at the boundary is
       a seam visible from across the room. */
    /* TWO blobs, not three. At a 16px period three of them repeat
       into a visible dot lattice -- which is the brick bug wearing a
       different hat, and the eye finds it just as fast. */
    for (var i = 0; i < 2; i++) {
      var bx = hash(i, 7, seed) * s, by = hash(i, 11, seed) * s;
      var r = 2 + hash(i, 13, seed) * 1.4;
      var dx = Math.abs(x - bx); if (dx > s / 2) dx = s - dx;
      var dy = Math.abs(y - by); if (dy > s / 2) dy = s - dy;
      var d = Math.sqrt(dx * dx + dy * dy);
      if (d < r) v += 0.22 * (1 - d / r);
      else if (d < r + 1.2 && x > bx && y > by) v -= 0.10;   /* its shadow */
    }
    return v;
  },

  /*
   * THE OSSUARY -- long bones packed vertically on end. The Pit's
   * construction turned ninety degrees, which is what links three
   * floors into one machine, with seams on Y only.
   */
  ossuary: function (x, y, s, seed) {
    /*
     * ASH FIRST, BONE SECOND. The spec put this floor's field at a
     * mean of 61 against the Pit's 11, and taken at face value that
     * landed 77% of its pixels on step 2 -- #6c6c48 -- so the whole
     * deck came out a pale olive-green, which is one of the four
     * colours the owner named as wrong.
     *
     * Measured against the other two floors rather than against a
     * number in isolation: the field sits on step 1, the neutral
     * #484848, with step 2 as the warm breaker and step 3 reserved
     * for the knuckle crowns. Ash with bone in it, not bone with ash
     * in it. Ladder: Pit 47, Vault 36, Ossuary 72 -- the Ossuary is
     * still plainly the light deck, and it is no longer the loud one.
     */
    var v = 0.17 + fbm(x, y, s, seed, 3, 3, 1) * 0.14;   /* grain runs down */

    var w = s / 4;                                /* four shafts per tile */
    var col = Math.floor(x / w);
    var jit = Math.floor(hash(col, 2, seed) * 2.2) - 1;  /* no ruled grid */
    var across = x - col * w - jit;

    /*
     * THE EPIPHYSIS is what kills the Y rhythm. Each shaft swells at
     * a height of its own, chosen by hash and deliberately NOT
     * aligned with its neighbours, so the eye cannot find a
     * horizontal line even though the shafts terminate.
     */
    var kn = Math.floor(hash(col, 5, seed) * (s - 4));
    var fat = (y >= kn && y < kn + 3) ? 1 : 0;

    if (across <= 0) v -= 0.22;                   /* the gap beside it */
    else if (across === 1) v += 0.26;             /* its lit edge */
    else {
      /* a ROUND cross-section: this is what makes it bone and not
         planking, and it costs one cosine */
      v += 0.10 * Math.cos((across / w - 0.5) * Math.PI) + 0.04;
      if (fat) v += 0.08;
    }
    if (fat && across === 1) v += 0.16;           /* the knuckle crown */

    /* a stain weeping down from a knuckle */
    if (hash(col, 8, seed) < 0.30 && y > kn + 3 && y < kn + 9 && across === 2) v -= 0.10;
    return v;
  },

  /*
   * THE VAULT -- milled alloy skin over the biomechanics. NO seam on
   * either axis. The boss is the only rhythm and it sits at the tile
   * CORNER, shared by all four neighbours, which is the whole trick:
   * a boss grid reads as engineering at exactly the periodicity a
   * mortar grid reads as masonry.
   */
  vault: function (x, y, s, seed) {
    var v = 0.30 + fbm(x, y, s, seed, 3, 1, 4) * 0.16;  /* brushed, near flat */

    var dx = Math.min(x, s - x), dy = Math.min(y, s - y);
    var d = Math.sqrt(dx * dx + dy * dy);
    if (d < 2.2) v += 0.24;                       /* the raised boss */
    /*
     * AND AN ALMOND VENT INSIDE IT, going into black. It carries NO
     * highlight, which is the point: a bright spot inside a dark
     * opening is a pupil, and a pair of pupils is a face. There is
     * one vent per boss and it is radially placed, so there is
     * nothing for the face detector to pair it with.
     */
    if (dx <= 1 && dy <= 2 && d < 2.6) v = 0.01;
    /* the glint: the 72-to-144 hole in the ramp means this can only
       land as a hard specular, never as a soft shoulder */
    if (d > 1.6 && d < 2.4 && x < s / 2 && y < s / 2) v += 0.30;

    /* CONDUITS -- cable runs under the skin, BROKEN along their
       length so they never form a seam. */
    var lane = (y === Math.round(s / 3)) ? 1 : (y === Math.round(2 * s / 3)) ? 2 : 0;
    if (lane && hash(Math.floor(x / 4), lane, seed) > 0.35) v -= 0.16;
    else if (lane === 0 && (y === Math.round(s / 3) + 1 || y === Math.round(2 * s / 3) + 1)
             && hash(Math.floor(x / 4), y < s / 2 ? 1 : 2, seed) > 0.35) v += 0.12;
    return v;
  },

  /* RUBBLE -- broken stone, for variation cells and for the Pit,
     whose floor is supposed to be failing. */
  rubble: function (x, y, s, seed) {
    var a = fbm(x, y, s, seed, 4);
    var b = fbm(x, y, s, seed + 31, 3, 2, 2);
    var edge = 1 - Math.abs(2 * a - 1);           /* ridged: cell walls */
    var v = 0.10 + b * 0.28;
    if (edge > 0.82) v *= 0.42;
    /* band(), not a sawtooth. (y % (s/2)) wraps arithmetically but
       jumps hard at every boundary, which draws a visible line across
       the tile twice over -- including at the seam. */
    v += band(y, s, 2) * 0.09;
    return v;
  },

  /* APRON -- the band below the flippers. Ruled metal, two steps
     darker than the deck, so each floor visibly bottoms out. */
  apron: function (x, y, s, seed) {
    return 0.38 + band(y, s, 4) * 0.10 + fbm(x, y, s, seed, 2, 1, 3) * 0.22;
  },

  /* SHAFT -- the walls between decks. Stretched vertically so it reads
     as falling, and the SAME palette on every deck, which is what
     makes the floor-colour change at a boundary read as a transition
     rather than as a glitch. */
  shaft: function (x, y, s, seed) {
    return 0.16 + fbm(x, y, s, seed, 3, 4, 1) * 0.30 + band(x, s, 3) * 0.06;
  },

  /* GRATE -- slats over nothing. The drain, the outlanes. */
  grate: function (x, y, s, seed) {
    var slat = (y % 4) < 2;
    if (!slat) return 0.06;
    return 0.42 + fbm(x, y, s, seed, 2, 1, 2) * 0.18 + ((y % 4) === 0 ? 0.16 : 0);
  },

  /* VOID -- outside the cabinet. Near black with a speck you can only
     just see, because nothing should be perfectly flat. */
  voidf: function (x, y, s, seed) {
    return 0.02 + (hash(x, y, seed) > 0.996 ? 0.5 : 0);
  },

  /* Cut stone. Running bond, because stacked bond reads as a grid and
     a grid reads as a texture map rather than as masonry. */
  stone: function (x, y, s, seed) {
    var bh = s / 4;                               /* 4 courses per tile */
    var row = Math.floor(y / bh);
    var off = (row & 1) ? s / 4 : 0;              /* half-brick offset */
    var bx = (x + off) % (s / 2);
    var by = y % bh;
    var mortar = (bx < 1 || by < 1);
    var v = 0.30 + fbm(x, y, s, seed, 3) * 0.55;
    /* lighter at the top of each block, darker at the base: one light
       source, which is what stops it looking like static */
    v += (1 - by / bh) * 0.18 - 0.09;
    return mortar ? v * 0.42 : v;
  },

  /* Riveted plate. Horizontal brushing plus a rivet at each corner --
     corners, so the rivet is shared across the seam and the plate
     reads as continuous ironwork rather than as repeated squares. */
  plate: function (x, y, s, seed) {
    var v = 0.42 + fbm(x, y, s, seed, 3, 1, 4) * 0.40;   /* brushed along x */
    v += band(y, s, 8) * 0.04;
    var dx = Math.min(x, s - x), dy = Math.min(y, s - y);
    var d = Math.sqrt(dx * dx + dy * dy);
    if (d < 2.6) v = 0.92 - d * 0.14;             /* rivet head */
    else if (d < 3.4) v *= 0.55;                  /* its shadow */
    return v;
  },

  /* Bone. Long grain with pits, no straight lines anywhere. */
  bone: function (x, y, s, seed) {
    var g = fbm(x, y, s, seed, 4, 1, 3);                /* long grain */
    var pit = fbm(x, y, s, seed + 77, 2, 3, 3);
    var v = 0.46 + g * 0.46;
    if (pit > 0.76) v *= 0.58;
    return v;
  },

  /* The ground the playfield sits on. Almost flat on purpose: it is
     the quietest thing on screen and everything else has to read
     against it. */
  floor: function (x, y, s, seed) {
    var v = 0.26 + fbm(x, y, s, seed, 3) * 0.26;
    /* The weave used to be (x + y*2) % 16, which draws a diagonal
       lattice at a hardcoded pitch -- a visible grid, which is the one
       thing a tile must never be. A hashed speck has no period. */
    if (hash(x, y, seed) > 0.985) v += 0.08;
    return v;
  },

  /* A lit insert surface -- used under anything that flashes. */
  glow: function (x, y, s, seed) {
    var v = 0.52 + fbm(x, y, s, seed, 2, 2, 2) * 0.46;
    var r = Math.min(x, s - x, y, s - y);
    return v * (0.55 + Math.min(1, r / (s * 0.30)) * 0.45);
  }
};

/* ------------------------------------------------------------------ *
 * PUBLIC
 * ------------------------------------------------------------------ */
/*
 * INDEX AND PAINT ARE SEPARATE, which is how the hardware did it and
 * why palette animation is free.
 *
 * index() computes the tile once as PALETTE POSITIONS -- the shape of
 * the thing, with no colour in it at all. paint() turns positions into
 * pixels. So changing a tile's colour is not a regeneration, it is a
 * 256-byte repaint, and that one split is what makes all of the
 * following cost nothing:
 *
 *   a colour cycle          paint() N times with rotated ramps
 *   lit versus unlit        one index buffer, two ramps
 *   a hit flash             one index buffer, an all-white ramp
 *   three decks             THE SAME index buffers, three ramps
 *
 * That last one is why a stacked table can have three distinct floors
 * for the price of one tileset.
 */
function index(kind, size, seed) {
  size = size || 32; seed = seed || 1;
  var fn = KIND[kind] || KIND.floor;
  var n = (PAL.crypt.length - 1);
  var out = new Uint8Array(size * size);
  for (var y = 0; y < size; y++) {
    for (var x = 0; x < size; x++) {
      out[y * size + x] = pickIndex(n, fn(x, y, size, seed), x, y);
    }
  }
  return { idx: out, size: size };
}

function paint(ix, pal) {
  var size = ix.size, n = pal.length - 1;
  var out = new Uint8ClampedArray(size * size * 4);
  for (var i = 0, j = 0; i < ix.idx.length; i++, j += 4) {
    var c = pal[Math.min(n, ix.idx[i])];
    out[j] = c[0]; out[j + 1] = c[1]; out[j + 2] = c[2]; out[j + 3] = 255;
  }
  return { data: out, size: size };
}

function raw(kind, palName, size, seed) {
  var pal = (PAL[palName] || PAL.crypt).map(hex);
  return paint(index(kind, size, seed), pal);
}

/* A canvas ready for ctx.createPattern(tile, 'repeat'). */
/* An explicit ramp may be passed instead of a palette name, which is
   how the board paints one index buffer in three deck colours. */
function tile(kind, palName, size, seed, ramp) {
  var r = ramp ? paint(index(kind, size, seed), ramp.map(hex))
               : raw(kind, palName, size, seed);
  var cv = makeCanvas(r.size, r.size);
  if (cv.getContext) {
    var ctx = cv.getContext('2d');
    var img = ctx.createImageData(r.size, r.size);
    img.data.set(r.data);
    ctx.putImageData(img, 0, 0);
  } else {
    cv._data.set(r.data);
  }
  return cv;
}

global.PBTiles = {
  tile: tile, raw: raw, index: index, paint: paint,
  palettes: PAL, kinds: Object.keys(KIND),
  /* so the renderer can switch the whole board's mood in one call */
  pattern: function (ctx, kind, pal, size, seed) {
    return ctx.createPattern(tile(kind, pal, size, seed), 'repeat');
  }
};

})(typeof window !== 'undefined' ? window : globalThis);
