/*
 * pinball-game.js -- CRYPT RAIDER: rendering, input and the loop.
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
var PPU = 32;                       /* native pixels per world unit */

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
  var w = Math.max(1, Math.round(box.width * dpr));
  var h = Math.max(1, Math.round(box.height * dpr));
  if (cv.width !== w || cv.height !== h) { cv.width = w; cv.height = h; }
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
  var fit = Math.min(w / NW, h / NH);
  this.blit = fit >= 1 ? Math.floor(fit) : fit;
  this.bx = Math.round((w - NW * this.blit) / 2);
  this.by = Math.round((h - NH * this.blit) / 2);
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
View.prototype.track = function (dt) {
  var g = this.g, lo = null;
  for (var i = 0; i < g.balls.length; i++) {
    var y = g.balls[i].getPosition().y;
    if (lo === null || y < lo) lo = y;
  }
  var d = (lo === null) ? (this.deck || 0) : deckIndex(lo);
  this.deck = d;
  var want = d * T.PITCH - 0.80;
  var max = Math.max(0, T.H - this.viewH);
  if (want < -0.80) want = -0.80; else if (want > max) want = max;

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
  return d < 0 ? 0 : (d >= T.DECKS ? T.DECKS - 1 : d);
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
View.prototype.clear = function () {
  var ctx = this.bctx || this.ctx;
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.imageSmoothingEnabled = false;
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
  this.field(d);
};

var TILE = 16;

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
  ctx.strokeStyle = shadow; ctx.lineWidth = 3;
  ctx.beginPath();
  for (i = 0; i < pts.length; i++) {
    var sx = Math.round(this.px(pts[i].x)) + 2, sy = Math.round(this.py(pts[i].y)) + 3;
    if (i === 0) ctx.moveTo(sx, sy); else ctx.lineTo(sx, sy);
  }
  ctx.stroke();

  /* Pass two: the core. */
  ctx.strokeStyle = mid; ctx.lineWidth = 3;
  ctx.beginPath();
  for (i = 0; i < pts.length; i++) {
    var cx = Math.round(this.px(pts[i].x)), cy = Math.round(this.py(pts[i].y));
    if (i === 0) ctx.moveTo(cx, cy); else ctx.lineTo(cx, cy);
  }
  ctx.stroke();

  /* Pass three: a one-pixel rim, on whichever side faces the light. */
  ctx.lineWidth = 1;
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
  for (i = 0; i < t.statics.length; i++) {
    var st = t.statics[i];
    if (!st.pts || st.pts.length < 2) continue;
    /* Metal guides take the deck's own rail ramp -- brown on the Pit,
       pale on the Crypt, gold on the Vault. It is the second largest
       coloured area after the field and it outlines every shot, so it
       is the strongest cue for which floor you are on after the floor
       itself. */
    var ramp = (st.tag === 'orbit' || st.tag === 'spire' ||
                st.tag === 'lane-inner' || st.tag === 'lane-outer' ||
                st.tag === 'inlane' || st.tag === 'vane' ||
                st.tag === 'lane-sill' || st.tag === 'spire-gate') ? deckRamp : 'IRON';
    this.drawRail(st.pts, ramp);
  }
  /* Posts: a rubber sleeve on an iron pin, mounted through the board. */
  var P2 = global.PBPal;
  if (t.posts && P2) for (i = 0; i < t.posts.length; i++) {
    var po = t.posts[i];
    this.disc(po.x, po.y, po.r, 'TEAL', false);
  }

  /* Slingshots: rubber, so they take the live ramp, and they flash a
     whole palette step rather than an alpha wash. */
  if (P2) for (i = 0; i < t.sling.length; i++) {
    var p = t.sling[i].pts, k;
    var litS = (this.g.slingFlash && this.g.slingFlash[i] > 0);
    ctx.fillStyle = P2.of('VOID', 0);
    ctx.beginPath();
    ctx.moveTo(Math.round(this.px(p[0].x)) + 2, Math.round(this.py(p[0].y)) + 3);
    for (k = 1; k < p.length; k++) ctx.lineTo(Math.round(this.px(p[k].x)) + 2, Math.round(this.py(p[k].y)) + 3);
    ctx.closePath(); ctx.fill();
    ctx.beginPath();
    ctx.moveTo(Math.round(this.px(p[0].x)), Math.round(this.py(p[0].y)));
    for (k = 1; k < p.length; k++) ctx.lineTo(Math.round(this.px(p[k].x)), Math.round(this.py(p[k].y)));
    ctx.closePath();
    ctx.fillStyle = P2.of('TEAL', litS ? 4 : 2); ctx.fill();
    ctx.strokeStyle = P2.of('TEAL', litS ? 4 : 1); ctx.lineWidth = 1; ctx.stroke();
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
  ctx.lineWidth = 1;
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
    var rx = Math.round(this.px(ro.x)), ry = Math.round(this.py(ro.y));
    ctx.strokeStyle = Pi.of('EMBER', 1); ctx.lineWidth = 1;
    ctx.beginPath(); ctx.ellipse(rx, ry, Math.round(ro.r * PPU * 0.8), Math.round(ro.r * PPU * 1.5), 0, 0, Math.PI * 2); ctx.stroke();
    ctx.fillStyle = Pi.of('EMBER', 3);
    ctx.fillRect(rx - 1, ry - 2, 2, 4);
  }

  /* The spinner: a brass blade, drawn as whole pixels rather than
     through ctx.rotate(), because the hardware could not rotate and a
     rotated sprite resamples into a smear. */
  if (t.spinners && Pi) for (i = 0; i < t.spinners.length; i++) {
    var sp = t.spinners[i];
    var sx = Math.round(this.px(sp.x)), sy = Math.round(this.py(sp.y));
    var hl = Math.round(sp.len * PPU / 2);
    var vert = Math.abs(Math.cos(sp.ang)) < 0.5;
    ctx.fillStyle = Pi.of('VOID', 0);
    if (vert) ctx.fillRect(sx - 1 + 2, sy - hl + 3, 3, hl * 2);
    else ctx.fillRect(sx - hl + 2, sy - 1 + 3, hl * 2, 3);
    ctx.fillStyle = Pi.of('BRASS', 3);
    if (vert) ctx.fillRect(sx - 1, sy - hl, 3, hl * 2);
    else ctx.fillRect(sx - hl, sy - 1, hl * 2, 3);
    ctx.fillStyle = Pi.of('BRASS', 4);
    if (vert) ctx.fillRect(sx - 1, sy - hl, 1, hl * 2);
    else ctx.fillRect(sx - hl, sy - 1, hl * 2, 1);
  }

  /* Drop targets: solid while up, a dark slot once dropped, so the
     bank's progress is readable from across the room. */
  if (t.banks) for (var id in t.banks) {
    var bank = t.banks[id];
    for (i = 0; i < bank.targets.length; i++) {
      var tg = bank.targets[i], p = tg.pts;
      ctx.beginPath();
      ctx.moveTo(this.px(p[0].x), this.py(p[0].y));
      for (var k = 1; k < p.length; k++) ctx.lineTo(this.px(p[k].x), this.py(p[k].y));
      ctx.closePath();
      /* Down is a SLOT, not a faded target: the face is gone and what
         is left is the hole it went into. Up is bone with an iron
         edge, and a one-pixel lit top so a bank of five reads as five
         objects standing up rather than one pale shape. */
      if (tg.down) {
        ctx.fillStyle = Pi ? Pi.of('VOID', 1) : '#05080c'; ctx.fill();
        ctx.strokeStyle = Pi ? Pi.of('VOID', 2) : '#0b1118';
      } else {
        ctx.fillStyle = Pi ? Pi.of('BONE', 2) : '#c8d2d8'; ctx.fill();
        ctx.strokeStyle = Pi ? Pi.of('IRON', 1) : '#243038';
      }
      ctx.lineWidth = 1; ctx.stroke();
      if (!tg.down && Pi) {
        ctx.fillStyle = Pi.of('BONE', 4);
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

  /* Standups, lit when their SKULL letter is collected. */
  if (t.standups) for (i = 0; i < t.standups.length; i++) {
    var su = t.standups[i], q = su.pts;
    var litLetter = this.g.letters && this.g.letters[({rib1:'S',rib2:'K',rib3:'U',jawL:'L',jawR:'L2'})[su.id]];
    ctx.beginPath();
    ctx.moveTo(this.px(q[0].x), this.py(q[0].y));
    for (var j = 1; j < q.length; j++) ctx.lineTo(this.px(q[j].x), this.py(q[j].y));
    ctx.closePath();
    ctx.fillStyle = Pi ? Pi.of(litLetter ? 'TEAL' : 'IRON', litLetter ? 3 : 2)
                       : (litLetter ? '#00c8a0' : '#2a4152');
    ctx.fill();
    ctx.strokeStyle = Pi ? Pi.of(litLetter ? 'TEAL' : 'IRON', litLetter ? 4 : 3) : '#3c5468';
    ctx.lineWidth = 1; ctx.stroke();
  }

  /*
   * Pop bumpers, in the deck's accent ramp, with the skull cut out of
   * the cap in the ramp's darkest step rather than in a separate
   * colour. The flash is a whole palette step, not an alpha wash --
   * rgba over a tiled board is a different colour over every tile,
   * which is exactly what a five-colour palette exists to prevent.
   */
  var P = global.PBPal;
  if (t.bumpers && P) for (i = 0; i < t.bumpers.length; i++) {
    var bm = t.bumpers[i], hot = bm.lit > 0;
    var ramp = hot ? 'EMBER' : P.deck(this.deck || 0).accent;
    this.disc(bm.x, bm.y, bm.r, ramp, hot);
    /*
     * A SKULL, NOT A SMILEY. Two round eyes and a curved mouth bar is
     * a smiley face at any size -- it was reported as one -- and the
     * reason is that a skull is not a face with the same features in
     * darker colours. The three things that make the read are:
     *
     *   SQUARE SOCKETS, not circles. A circular eye reads as a
     *   pupil; a square one reads as a hole through bone.
     *   SOCKETS SET HIGH AND WIDE, with the cranium bulging above
     *   them -- more than half the height is forehead.
     *   TEETH, not a mouth. A single bar is a smile. Three gaps cut
     *   out of a jaw block is a row of teeth, and the gaps are what
     *   the eye reads, not the teeth.
     *
     * There is no nose: at eighteen pixels a nose triangle is two
     * pixels and only muddies the socket line.
     */
    /*
     * A SKULL, NOT A SMILEY -- and the fix is not darker features, it
     * is an INVERTED VALUE STRUCTURE plus two shapes.
     *
     * A bright cap with dark features is a PAINTED FACE. That is what
     * was on the board and that is what it was reported as. A pale
     * bone dome sunk inside a dark iron collar is a SKULL IN A SOCKET,
     * and the difference costs nothing.
     *
     * Then two shapes do the rest:
     *
     *   SOCKETS THAT TILT INWARD. A smiley's eyes are round and
     *   level. A skull's are angular and lean toward the nose. This
     *   is the single strongest signal at eighteen pixels and it is
     *   one pixel of offset.
     *
     *   A NASAL APERTURE. The old design had none, and it is the
     *   second strongest signal there is -- a 2px inverted triangle
     *   between and below the sockets.
     *
     * AND NO MOUTH. The cranium ends and the bottom of the disc is
     * the collar's shadow, so the jaw reads as being below the cap and
     * out of sight. A solid horizontal bar is a SMILE at every size;
     * the jaw motif lives in the apron and the grates instead.
     */
    var bx = Math.round(this.px(bm.x)), by = Math.round(this.py(bm.y)), br = bm.r * PPU;

    /* the cranium: a dome inside the collar, two steps brighter than
       anything else on the cap */
    ctx.fillStyle = P.of('BONE', hot ? 4 : 3);
    ctx.beginPath(); ctx.arc(bx, by - 1, Math.max(2, br * 0.62), 0, Math.PI * 2); ctx.fill();
    /* the lamp side of the dome */
    ctx.fillStyle = P.of('BONE', 4);
    ctx.beginPath();
    ctx.arc(bx, by - 1, Math.max(2, br * 0.62), Math.PI * 1.05, Math.PI * 1.55); ctx.lineWidth = 1;
    ctx.strokeStyle = P.of('BONE', 4); ctx.stroke();
    /* the collar's shadow across the bottom: this is what puts the jaw
       out of sight without drawing one */
    ctx.fillStyle = P.of('IRON', 1);
    ctx.beginPath(); ctx.arc(bx, by, br, 0.22, Math.PI - 0.22); ctx.lineTo(bx + br, by + br); ctx.fill();

    var ew = Math.max(2, Math.round(br * 0.30));          /* socket width */
    var eh = Math.max(2, Math.round(br * 0.36));          /* socket height */
    var gap = Math.max(1, Math.round(br * 0.16));
    var ey = Math.round(by - br * 0.42);
    ctx.fillStyle = P.of(hot ? 'EMBER' : 'VOID', hot ? 3 : 0);
    /* each socket is a trapezoid: wider at the top, leaning inward at
       the bottom. The lean IS the difference from a smiley. */
    for (var e = 0; e < 2; e++) {
      var sgn = e ? 1 : -1;
      var ox = bx + sgn * gap;
      ctx.beginPath();
      ctx.moveTo(ox - (e ? 0 : ew), ey);
      ctx.lineTo(ox + (e ? ew : 0), ey);
      ctx.lineTo(ox + (e ? ew - 1 : 0) - (e ? 0 : 0), ey + eh);
      ctx.lineTo(ox - (e ? 0 : ew - 1), ey + eh);
      ctx.closePath(); ctx.fill();
    }
    /* the brow catching light at each socket's upper OUTER corner */
    ctx.fillStyle = P.of('BONE', 4);
    ctx.fillRect(bx - gap - ew, ey - 1, 1, 1);
    ctx.fillRect(bx + gap + ew - 1, ey - 1, 1, 1);
    /* the nasal aperture */
    ctx.fillStyle = P.of(hot ? 'EMBER' : 'VOID', hot ? 3 : 0);
    var nh = Math.max(2, Math.round(br * 0.26));
    for (var ny = 0; ny < nh; ny++) {
      var nw = Math.max(1, Math.round((1 - ny / nh) * br * 0.22));
      ctx.fillRect(bx - nw, ey + eh + 1 + ny, nw * 2, 1);
    }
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
    var live = this.g.vaultOpen || this.g.lockLit || this.g.multiball || this.g.mode;
    var cx = Math.round(this.px(sc.x)), cy = Math.round(this.py(sc.y));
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
    ctx.fillStyle = Pi.of('IRON', 0);            /* the far lip, in shadow */
    ctx.beginPath(); ctx.arc(cx, cy, cr, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = Pi.of(live ? 'EMBER' : 'IRON', 4); ctx.lineWidth = 2;
    ctx.beginPath(); ctx.arc(cx, cy, cr - 1, 0.18, Math.PI - 0.18); ctx.stroke();
    ctx.fillStyle = Pi.of('VOID', 0);            /* the throat */
    ctx.beginPath(); ctx.arc(cx, cy - 1, Math.max(2, cr - 3), 0, Math.PI * 2); ctx.fill();
    if (live) {
      ctx.fillStyle = Pi.of('EMBER', 3);
      ctx.beginPath(); ctx.arc(cx, cy + 1, Math.max(1, cr - 3), 0, Math.PI * 2); ctx.fill();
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
  var verts = null, cap = null;
  for (var fx = b.getFixtureList(); fx; fx = fx.getNext()) {
    var sh = fx.getShape();
    if (sh.m_vertices) verts = sh.m_vertices;
    else cap = sh;                       /* the rubber round at the tip */
  }
  if (!verts) return;
  var Pi = global.PBPal;
  var ramp = f.held ? 'TEAL' : 'BONE';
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
      ctx.strokeStyle = edge; ctx.lineWidth = 1;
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
    bat(2, 3, Pi.of('VOID', 0), null);
    bat(0, 0, Pi.of(ramp, 2), Pi.of('VOID', 1));
    /* the lamp side: the same silhouette one pixel up, two steps brighter */
    ctx.save();
    ctx.beginPath();
    ctx.rect(this.px(p.x) - this.s, this.py(p.y) - this.s, this.s * 2, this.s * 0.9);
    ctx.clip();
    bat(0, -1, Pi.of(ramp, 4), null);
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
View.prototype.drawBall = function (b) {
  var ctx = this.ctx, P = global.PBPal;
  var p = b.getPosition();
  var x = Math.round(this.px(p.x)), y = Math.round(this.py(p.y));
  var r = Math.round(T.BALL_R * PPU);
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

  ctx.fillStyle = P.of('VOID', 0);
  ctx.beginPath(); ctx.arc(x + 2, y + 3, r, 0, Math.PI * 2); ctx.fill();

  ctx.fillStyle = P.of('BONE', 2);                 /* terminator side */
  ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2); ctx.fill();
  ctx.fillStyle = P.of('BONE', 3);                 /* body */
  ctx.beginPath(); ctx.arc(x - 1, y - 1, Math.max(1, r - 1), 0, Math.PI * 2); ctx.fill();
  ctx.fillStyle = P.of('BONE', 4);                 /* the one white on the table */
  ctx.fillRect(x - r + 1, y - r + 1, 2, 2);
  ctx.strokeStyle = P.of('BONE', 0);               /* rim, shadow side only */
  ctx.lineWidth = 1;
  ctx.beginPath(); ctx.arc(x, y, r - 0.5, -0.5, Math.PI * 0.9); ctx.stroke();
};

View.prototype.draw = function () {
  this.resize();
  var ctx = this.bctx || this.ctx;
  var saveCtx = this.ctx;
  this.ctx = ctx;                       /* everything below draws native */
  /*
   * SCREEN SHAKE, AND SMALL. Two pixels on a bumper, more on a
   * jackpot. Anything larger stops reading as impact and starts
   * reading as a bug.
   */
  var sh = this.g.shake || 0;
  ctx.save();
  if (sh > 0) ctx.translate((Math.random() - 0.5) * sh, (Math.random() - 0.5) * sh);
  this.clear();
  this.drawTable();
  this.drawFeatures();
  /* Every deck's, not just the bottom one's -- on a stack the player
     can be on any floor, and the others are visible as they scroll by. */
  for (var d = 0; d < this.g.decks.length; d++) {
    this.drawFlipper(this.g.decks[d].flipL);
    this.drawFlipper(this.g.decks[d].flipR);
  }
  for (var i = 0; i < this.g.balls.length; i++) this.drawBall(this.g.balls[i]);
  ctx.restore();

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
function run(game, view) {
  var last = 0, told = false;
  function frame(now) {
    global.requestAnimationFrame(frame);          /* booked first */
    if (!last) last = now;
    var dt = (now - last) / 1000; last = now;
    if (!(dt > 0)) return;
    if (dt > 0.1) dt = 0.1;                       /* a stall must not teleport */
    try {
      game.tick(dt);
      view.track(dt);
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

global.PinballView = View;
global.pinballBindInput = bindInput;
global.pinballRun = run;

})(typeof window !== 'undefined' ? window : globalThis);
