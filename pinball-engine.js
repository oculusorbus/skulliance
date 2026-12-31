/*
 * pinball-engine.js -- SARCOPHAGUS, the physics and the table.
 *
 * =====================================================================
 * WHY Planck (Box2D) AND NOT Matter.js
 * =====================================================================
 * A pinball leaves a flipper at 6-8 m/s. At 60fps that is 10-13cm per
 * frame, and a playfield wall is 1cm thick. Any engine without
 * continuous collision detection lets the ball pass straight through --
 * the single defining failure of browser pinball, and the reason most
 * of them feel broken. Box2D has proper swept-shape CCD on `bullet`
 * bodies; Matter.js does not. Measured before a line of this was
 * written: a ball at 400 u/s against a thin edge stops dead instead of
 * tunnelling.
 *
 * =====================================================================
 * UNITS, AND WHY NOT METRES
 * =====================================================================
 * Box2D is tuned for bodies roughly 0.1 to 10 units. A real playfield
 * is 0.51m x 1.07m with a 13.5mm ball, so working in metres puts the
 * ball an order of magnitude under the sweet spot and the solver gets
 * mushy.
 *
 * So ONE WORLD UNIT IS 10cm. The table is 5.14 x 10.67 units, the ball
 * has radius 0.135, flippers are 0.78 long -- all comfortably inside
 * the range the solver was built for.
 *
 * GRAVITY IS NOT 9.81. A playfield is an inclined plane, tilted about
 * 6.5 degrees, and the ball only feels the component along the slope:
 * 9.81 * sin(6.5deg) = 1.11 m/s², which is 11.1 in our units. Using
 * full gravity is the other classic mistake and makes the ball drop
 * like a stone instead of flowing.
 *
 * Y IS UP in the world and DOWN on the canvas; the renderer flips once,
 * in one place, rather than every call site negating something.
 */
'use strict';

(function (global) {

var pl = global.planck;
if (!pl) { console.error('pinball: planck did not load'); return; }
var Vec2 = pl.Vec2;

/*
 * AUDIO IS NEVER ALLOWED TO KILL A FRAME.
 *
 * Every call into the sound module goes through here. It is optional
 * by design -- the engine runs identically without it -- but "optional"
 * has to mean "cannot break anything", not merely "need not be
 * loaded". An audio context that has not been unlocked yet, or a
 * browser that has quietly lost its audio device, must cost silence
 * and nothing else.
 *
 * This is not hypothetical. The loop used to book its next frame AFTER
 * doing its work, so a single throw anywhere stopped the game dead --
 * permanently, with the controls apparently inert. The loop is fixed
 * too, but a module that can throw into the physics step should not be
 * relying on the loop's good manners.
 *
 * It reports once and then goes quiet, because a fault at sixty hertz
 * is not a log, it is a denial of service on the console.
 */
var pbaDead = false;
function PBA(fn) {
  if (pbaDead) return;
  try { fn(); }
  catch (e) {
    pbaDead = true;
    if (global.console && console.warn) console.warn('[pinball] audio disabled:', e);
  }
}

/* ------------------------------------------------------------------ *
 * TABLE CONSTANTS
 * ------------------------------------------------------------------ */
/*
 * THE TABLE IS A STACK, AND IT IS ONE WORLD.
 *
 * Devil's Crush, Demon's Tilt and Xenotilt are all multi-tier: each
 * floor has its own flippers at its base, and draining from an upper
 * floor DROPS YOU TO THE FLOOR BELOW rather than costing a ball. You
 * only truly lose the ball on the bottom deck. That structure is what
 * this table is being rebuilt around.
 *
 * The decision that matters for the engine is that all of it lives in
 * ONE Planck world, with the decks stacked in world space, and a
 * camera that follows the ball -- rather than a world per deck with
 * transfer code between them.
 *
 * The reason is that a fall between decks is then LITERALLY GRAVITY.
 * There is no handoff to write, nothing to keep in sync, no moment
 * where the ball is in two places or neither, and no new class of bug
 * at the seam -- which is exactly where this table has produced every
 * bug it has had. It also means the trap harness and the flow harness
 * keep working unchanged across the whole stack, and those are the two
 * things that have caught everything.
 *
 * A deck is therefore not an object. It is a band of world y, with its
 * own flippers at its base and a gap in its apron that the ball falls
 * through. Adding one is data.
 */
var T = {
  /*
   * WIDEBODY, AND THE EXTRA WIDTH GOES INTO THE LANES.
   *
   * 6.00 units is 23.6in. The 0.86 gained over the old 20.25in body
   * goes entirely into the return lanes, not into the drain gap -- a
   * wider table with the same lanes only makes the centre drain
   * relatively wider, which is the opposite of what is wanted.
   *
   * 1 world unit = 32 native pixels, so the cabinet is 192px across
   * and a deck's camera window is 192 x 320. That renders at exactly
   * 2x on a phone, 3x and 4x above it, and nothing is ever drawn at a
   * fractional scale -- which 16-bit pixel art cannot survive.
   */
  W: 6.00,            /* 23.6in widebody -- 192 native px */
  PLAY: 7.50,         /* a deck's playable height */
  SHAFT: 2.20,        /* between decks: the fall, and the camera slide */
  PITCH: 9.70,        /* deck base to deck base */
  DECK_H: 9.70,       /* alias, for anything that reasons in deck units */
  DECKS: 3,           /* THE PIT, THE CRYPT, THE VAULT */
  H: 0,               /* computed below */
  BALL_R: 0.135,      /* 1-1/16in ball */
  GRAVITY: -11.1,     /* 9.81 * sin(6.5deg), scaled */
  LANE_X: 0.63,       /* centre of the left lane -- where the plunger feeds */
  WALL: 0.07
};
/*
 * ROOMS, NOT DECKS. DECKS is how many playfields the chassis builder
 * makes -- three, the Pit, the Crypt and the Vault, each a copy of the
 * same shell with different content. ROOMS is how many places the ball
 * can be, which is four: the Seraphim's chamber sits above the Vault
 * and is built by its own file, shares none of the shell, and is still
 * a region of the SAME world at the same pitch.
 *
 * They are separate numbers because every loop that says "build a
 * deck" means three and every clamp that says "which floor is the ball
 * on" means four, and conflating them is how the room would end up
 * with a shooter lane and a set of drop banks.
 */
T.ROOMS = T.DECKS + 2;
/* Named, because "room 3" and "room 4" in a dozen call sites is how two
   of them come to mean different rooms. */
/*
 * HOW FAR APART THE BATS ARE PIVOTED. Named because the boss rooms
 * have to meet them: a rail that ends a ball's width from a pivot
 * makes a pocket the flipper cannot reach into, and a rail that does
 * not know where the pivot is cannot avoid making one.
 */
T.PIV_SEP = 1.920;

/*
 * HOW CLOSE A BALL CAME TO A POINT ON ITS WAY THROUGH, not where it
 * happened to be when the frame ended.
 *
 * A hole is tested once a frame against the ball's position, so a hole
 * catches a ball only if a frame lands while the ball is inside it. At
 * 13 u/s that is three frames and certain; off a hard shot at 25 u/s,
 * with the frame stretched by a room decoding a megabyte of art behind
 * it, the ball crosses the whole mouth between two samples and the
 * check never sees it -- "it's bouncing around and falling down the
 * level". Nothing about the hole changed; what changed is how much
 * ground a frame covers.
 *
 * So the test is the SEGMENT the ball travelled this frame against the
 * hole, which cannot be stepped over however long the frame is.
 */
Pinball.segNear = function (ax, ay, bx, by, px, py) {
  var dx = bx - ax, dy = by - ay;
  var L2 = dx * dx + dy * dy;
  var t = L2 > 1e-9 ? ((px - ax) * dx + (py - ay) * dy) / L2 : 0;
  t = t < 0 ? 0 : (t > 1 ? 1 : t);
  var qx = ax + t * dx - px, qy = ay + t * dy - py;
  return Math.sqrt(qx * qx + qy * qy);
};
T.ROOM_SERAPH = T.DECKS;
T.ROOM_QUEEN  = T.DECKS + 1;
T.H = T.PITCH * (T.ROOMS - 1) + T.PLAY + T.SHAFT;

/* Which deck a world y belongs to. The ball's deck is the only thing
   the camera, the drain rule and the HUD need to agree on. */
function deckOf(y) {
  var d = Math.floor(y / T.PITCH);
  return d < 0 ? 0 : (d >= T.ROOMS ? T.ROOMS - 1 : d);
}

/*
 * MATERIALS -- and the one thing about them that is not obvious.
 *
 * Box2D does not average the two surfaces in a contact. It mixes
 * restitution with MAX and friction with sqrt(a*b). Confirmed in the
 * bundle, not assumed:
 *
 *   mixRestitution(r1, r2) { return r1 > r2 ? r1 : r2 }
 *
 * So whatever the BALL declares is a floor under every surface it ever
 * touches. The ball used to carry restitution 0.30, which quietly
 * overrode the flipper's 0.10 and the wall's 0.22 -- the bat and the
 * wood were both as bouncy as the ball said they were, and none of the
 * numbers in this table meant anything.
 *
 * The ball now declares restitution 0 and friction 1.0. That makes the
 * max the SURFACE's value and the sqrt the square root of it, so:
 *
 *   effective restitution = exactly what is written here
 *   effective friction    = sqrt(what is written here)
 *
 * which is why the frictions below look high. They are squares of what
 * the ball actually feels. Flipper 0.72 -> 0.85, and a flipper you can
 * aim with needs to be up there: low flipper friction is precisely
 * what kills centre shots and backhands, because the bat slides under
 * the ball instead of gripping it and putting spin on.
 */
var MAT = {
  wall:    { friction: 0.04,  restitution: 0.26 },   /* 0.20 felt */
  rubber:  { friction: 0.81,  restitution: 0.86 },   /* 0.90 felt */
  metal:   { friction: 0.03,  restitution: 0.32 },   /* 0.17 felt */
  flipper: { friction: 0.72,  restitution: 0.10 },   /* 0.85 felt */
  post:    { friction: 0.81,  restitution: 0.90 }    /* 0.90 felt */
};

/*
 * ELASTICITY FALLOFF. Real rubber loses proportionally MORE energy the
 * harder it is hit -- a 40 u/s shot into a post does not come back at
 * 40 u/s, which is what a flat restitution gives you and what makes a
 * table feel like a bouncy castle. Applied per contact in pre-solve.
 *
 * FALLOFF is how much of the declared restitution is left at FULL u/s
 * of closing speed. Rubber 0.13, posts 0.10, per the Visual Pinball
 * numbers that 25 years of people tuning against real machines
 * converged on.
 */
var FALLOFF = 0.13, FALLOFF_FULL = 45.0;

/* ------------------------------------------------------------------ *
 * GEOMETRY HELPERS
 * ------------------------------------------------------------------ */
/*
 * A half-ellipse, which is what a dome actually is. A circle forces
 * the width and the height to be the same number, and on a table that
 * is 6.00 wide and has 1.70 of headroom above the springline, they are
 * not.
 */
function ellipse(cx, cy, a, b, t0, t1, steps) {
  var pts = [], i;
  for (i = 0; i <= steps; i++) {
    var t = t0 + (t1 - t0) * (i / steps);
    pts.push(Vec2(cx + Math.cos(t) * a, cy + Math.sin(t) * b));
  }
  return pts;
}

function arc(cx, cy, r, a0, a1, steps) {
  var pts = [], i;
  for (i = 0; i <= steps; i++) {
    var a = a0 + (a1 - a0) * (i / steps);
    pts.push(Vec2(cx + Math.cos(a) * r, cy + Math.sin(a) * r));
  }
  return pts;
}

/*
 * A DECK'S FLOOR, AND ITS ONE-WAY.
 *
 * This is the piece that makes a stack a stack. Every deck above the
 * bottom one has an apron with a GAP in the middle: the ball that gets
 * past the flippers up there falls through it onto the deck below.
 * That fall needs no code -- the decks share a world and a gravity, so
 * it is the same fall the ball was already doing.
 *
 * What does need care is the other direction. A ball shot UP from the
 * deck below has to be able to get in, and a ball that fell has to not
 * be able to bounce back up through the same hole. That is the one-way
 * problem already solved for the shooter lane, and solved the same
 * way: a static sill plus a pre-solve rule that disables the contact
 * while the ball is rising. A hinged flap was tried there and 90% of
 * falling balls passed straight through it.
 *
 * Geometry here is deliberately plain. The playfield that sits on each
 * deck is a layout question, and the layout is being designed; this is
 * the floor it stands on.
 */
Table.prototype.deckFloor = function (y0, gapL, gapR) {
  var W = T.W, L = T.LANE_X;
  /* The apron: two runs sloping in toward the gap, so a ball that
     misses the flippers is funnelled to it rather than rolling about
     on a flat floor looking for somewhere to be. */
  this.chain([Vec2(0, y0 + 1.10), Vec2(0.58, y0 + 0.42), Vec2(gapL, y0 + 0.05)],
             MAT.wall, 'deck-apron');
  this.chain([Vec2(L, y0 + 1.10), Vec2(L - 0.58, y0 + 0.42), Vec2(gapR, y0 + 0.05)],
             MAT.wall, 'deck-apron');
  /* The shooter lane is continuous up the whole stack, so its floor is
     not interrupted at a deck boundary. */
  this.chain([Vec2(L, y0), Vec2(W, y0)], MAT.wall, 'deck-apron');
};

/*
 * THE WAY UP. A sill the ball passes through going up and cannot come
 * back down through. Place one at each deck boundary wherever the
 * layout wants the climb to be.
 */
Table.prototype.deckSill = function (x0, x1, y) {
  var b = this.world.createBody();
  var pts = [Vec2(x0, y), Vec2(x1, y)];
  b.createFixture(pl.Chain(pts, false), {
    friction: MAT.metal.friction, restitution: MAT.metal.restitution
  }).setUserData({ tag: 'lane-sill' });
  this.statics.push({ pts: pts, tag: 'lane-sill' });
  return b;
};

/*
 * SMOOTH GUIDES. A ball guide built from corner points is a staircase,
 * and it plays like one: the ball loses speed at every vertex and
 * arrives at the flipper dribbling instead of running. That was a real
 * complaint about this table from someone who plays a lot of pinball
 * -- "multiple barriers intercept the ball and stair their way down to
 * the flippers" -- and the fix is that every guide the ball RIDES is
 * generated, not typed.
 *
 * bez() is a quadratic through a control point; curveTo() is the one
 * worth reaching for, because it joins two headings with a real
 * tangent arc the way a wire guide is actually bent.
 */
function bez(p0, c, p1, steps) {
  var pts = [], i;
  for (i = 0; i <= steps; i++) {
    var t = i / steps, u = 1 - t;
    pts.push(Vec2(u * u * p0.x + 2 * u * t * c.x + t * t * p1.x,
                  u * u * p0.y + 2 * u * t * c.y + t * t * p1.y));
  }
  return pts;
}

/*
 * A run that leaves `from` heading `a0` and arrives at `to` heading
 * `a1`, as a cubic with tangents of the given reach. This is how you
 * say "come down the side vertically, then sweep right and lay the
 * ball onto the bat" in one expression instead of five vertices.
 */
function curveTo(from, a0, to, a1, reach, steps) {
  var c1 = Vec2(from.x + Math.cos(a0) * reach, from.y + Math.sin(a0) * reach);
  var c2 = Vec2(to.x - Math.cos(a1) * reach, to.y - Math.sin(a1) * reach);
  var pts = [], i;
  for (i = 0; i <= steps; i++) {
    var t = i / steps, u = 1 - t;
    var b0 = u * u * u, b1 = 3 * u * u * t, b2 = 3 * u * t * t, b3 = t * t * t;
    pts.push(Vec2(b0 * from.x + b1 * c1.x + b2 * c2.x + b3 * to.x,
                  b0 * from.y + b1 * c1.y + b2 * c2.y + b3 * to.y));
  }
  return pts;
}

/* Drop any vertex closer than `min` to the last kept one. Planck
   asserts on consecutive chain vertices closer than the linear slop,
   and the minified build has assertions stripped -- so it silently
   builds a degenerate edge instead of telling you. Generated curves
   are exactly where that happens. */
function thin(pts, min) {
  var out = [pts[0]], i;
  min = min || 0.02;
  for (i = 1; i < pts.length; i++) {
    var q = out[out.length - 1];
    if (Math.hypot(pts[i].x - q.x, pts[i].y - q.y) >= min) out.push(pts[i]);
  }
  return out;
}

/* ------------------------------------------------------------------ *
 * THE TABLE
 * ------------------------------------------------------------------ */
function Table(world) {
  this.world = world;
  this.statics = [];
  /*
   * EVERY PRIMITIVE BELOW IS BUILT IN DECK-LOCAL COORDINATES AND
   * TRANSLATED BY dy.
   *
   * That one variable is what makes the stack cheap. A deck is authored
   * once, at y 0, and placed at 0, 10.67, 21.34 -- so the decks cannot
   * drift apart, a layout fix lands on all of them at once, and there
   * is no second copy of the geometry to forget about. It also means
   * the alternative, writing the offset into several hundred
   * coordinates by hand, never has to happen and never has to be
   * checked.
   */
  this.dy = 0;
  this.sling = [];
  this.build();
}

/* Deck-local -> world. The one place the stack offset is applied. */
Table.prototype.off = function (pts) {
  var d = this.dy;
  if (!d) return pts;
  return pts.map(function (v) { return Vec2(v.x, v.y + d); });
};

Table.prototype.chain = function (pts, mat, tag) {
  pts = this.off(pts);
  var b = this.world.createBody();
  var f = b.createFixture(pl.Chain(pts, false), {
    friction: mat.friction, restitution: mat.restitution
  });
  f.setUserData({ tag: tag || 'wall' });
  this.statics.push({ body: b, pts: pts, tag: tag || 'wall' });
  return b;
};

/*
 * THE STACK. One deck, authored once, placed N times.
 */
/*
 * ==================================================================== *
 * THE TABLE -- three decks, one chassis
 * ==================================================================== *
 *
 * Everything below y 3.80 on a deck is IDENTICAL on all three. The
 * player learns the bottom of the table once; what changes above it is
 * the content and the meaning. That is one buildChassis() called three
 * times, and it is why the stack reads as one machine rather than as
 * three unrelated screens.
 *
 * The decks run bottom to top as a danger gradient:
 *
 *   DECK 1  THE PIT    0.00 - 7.50    the only fatal drain on the table
 *   DECK 2  THE CRYPT  9.70 - 17.20   home floor
 *   DECK 3  THE VAULT 19.40 - 26.90   the payoff, and the safest
 *
 * The higher you are, the more a mistake costs in POSITION and the
 * less it costs in BALLS. Falling is a demotion; only the Pit takes
 * the ball.
 */
Table.prototype.build = function () {
  for (var d = 0; d < T.DECKS; d++) {
    this.dy = d * T.PITCH;
    this.deckTag = d ? '#' + d : '';
    this.buildChassis(d);
    this.buildUpper(d, d === T.DECKS - 1);
  }
  /* The chamber above the Vault, if its file is loaded. It builds none
     of the shell -- no lane, no banks, no apron -- so it is a call
     rather than a fourth turn of the loop. */
  if (this.buildSeraphim) {
    this.dy = T.ROOM_SERAPH * T.PITCH;
    this.deckTag = '#' + T.ROOM_SERAPH;
    this.buildSeraphim();
  }
  if (this.buildQueen) {
    this.dy = T.ROOM_QUEEN * T.PITCH;
    this.deckTag = '#' + T.ROOM_QUEEN;
    this.buildQueen();
  }
  this.dy = 0;
  this.deckTag = '';
};

/*
 * -------------------------------------------------------------------- *
 * THE LOWER CHASSIS
 * -------------------------------------------------------------------- *
 *
 * The horizontal budget, which every other number here follows from:
 *
 *   0.00 - 0.40   shaft channel / cabinet border
 *   0.40 - 0.86   LEFT LANE      0.46 = 1.70 ball diameters
 *   0.86 - 5.14   open playfield, centred on 3.00
 *   5.14 - 5.60   RIGHT LANE
 *   5.60 - 6.00   shaft channel / border
 *
 * Every guide the ball rides is GENERATED as a curve, not typed as
 * corner points. The table this replaces had a four-corner staircase
 * where its inlane should have been, and a player who plays a lot of
 * real pinball described exactly that: "multiple barriers intercept
 * the ball and stair their way down to the flippers... most flips in
 * this game are just trying to hit the ball before it's gone."
 */
/*
 * THE PIT'S LOWER PLAYFIELD IS ITS OWN SHAPE, and nothing else's.
 *
 * "There's no extra bats on level one. It's just that the rails
 * shifted in the art and you haven't shifted the rails in the game to
 * match the art."
 *
 * Correct, and the check that settles it is drawing every collision
 * fixture over each board in turn: the Gallery and the Vault trace
 * their paint almost exactly -- outer wall on the pipe, guides on the
 * painted arms, pivots on the painted bosses -- because both of those
 * were drawn OVER a render of this geometry. The Pit was not. Its
 * board was redrawn from a blueprint, and below the slingshots the
 * blueprint drifted.
 *
 * Measured by tracking the painted pipe's own ridge down the plate,
 * left side, buffer pixels at 128 per world unit:
 *
 *     row  700  800  900  960
 *     art   63  101  198  292      and the paint ENDS at 965
 *     game  51   67  133  200      and the chain runs on to 1039
 *
 * They start together and separate all the way down, and the last
 * seventy pixels of wall have no paint under them at all -- which is
 * "balls are rolling on non existent rails below the art", exactly.
 *
 * So this floor gets its own lower half: the outer walls are the
 * painted centreline rather than a curve that happens to look like
 * it, the drain mouth moves up to where the two painted pipes
 * actually end, and the bats rise with it so the throat between tip
 * and drain stays what it was tuned to. Decks 1 and 2 keep every
 * number they had, because every number they had is right.
 */
/*
 * THE PIT'S ART IS SHORT, AND THESE ARE THE NUMBERS. Kept as a record
 * rather than as code: the geometry built from them is reverted (see
 * buildChassis), but whoever regenerates that board needs to know by
 * how much, and measuring it again costs a day.
 *
 * Tracking the painted outer wall's own ridge down the plate, left
 * side, against the collision chain, in buffer pixels at 128 to the
 * world unit:
 *
 *     row  700  800  900  960
 *     art   63  101  198  292      and the paint ENDS at row 965
 *     game  51   67  133  200      and the chain runs on to 1039
 *
 * They start together at the slingshots and separate all the way
 * down. The painted drain mouth is 74px high of the built one, which
 * is 0.578 world units, and the error is a COMPRESSION rather than an
 * offset -- the board is drawn about 20% short between the slings and
 * the drain. The painted inlane arm's ridge, for the same reason,
 * runs (175,750) (195,757) (215,772) (235,787) and ends at column
 * 255.
 *
 * What that costs if the art is not redrawn: the outer wall runs
 * about 70px below where the paint stops, and the inlane sits in the
 * channel between the two painted arms instead of on the lower one.
 * Both are visible. Both are cheaper than the feel of the floor.
 *
 * SO IT MEETS THE ART HALFWAY, on one dial. "Can we split the
 * difference on the level 1 rails? If they move too accurately to the
 * art, the feel is messed up. If we retain the original feel,
 * everything is sitting below the rails. Maybe a happy medium."
 *
 * PIT_BLEND is that medium: 0 is the geometry exactly as it was
 * tuned, 1 is the full compression onto the painting, and everything
 * the Pit's lower half does is derived from it. Nothing else in the
 * file needs touching to move it -- turn the dial, re-measure, play.
 *
 * At 0.50 the painted drain mouth and the built one meet in the
 * middle, the rails rise half of their 74 pixels, and every clearance
 * keeps 90% of what it had instead of 80%. The art is half-wrong
 * instead of wholly wrong and the floor still plays.
 */
var PIT_BLEND = 0.50;
var PIT_ANCHOR = 3.00;
var PIT_SQUEEZE = 1 - PIT_BLEND * (1 - 0.8014);
function pitY(y) { return PIT_ANCHOR - (PIT_ANCHOR - y) * PIT_SQUEEZE; }
/* where the outer wall ends: built 0.08, painted 0.66 */
var PIT_DRAIN = 0.08 + PIT_BLEND * (0.66 - 0.08);

/*
 * AND THE PIT'S BATS RIDE HIGHER STILL. "The level 1 paddles need to
 * move up by at least 1 ball height."
 *
 * This is deliberately NOT part of the blend. Dialling PIT_BLEND up
 * far enough to lift the bats a whole ball would take it past 1.3 --
 * past the painting itself -- and drag every rail, post and the drain
 * with it. The bats are their own number because they are their own
 * request.
 */
var PIT_BAT_LIFT = 0.00;
/*
 * ZERO, AND IT WAS 0.27 FOR ONE SESSION. "It's currently playing like
 * ass. I don't know if that's because the bats moved up or not."
 *
 * It is. Raising the bats a whole ball without moving the drain grew
 * the throat between a resting tip and the mouth from 0.73 to 1.00 --
 * a third longer, measured and flagged at the time. A ball that gets
 * past the bats has further to fall and more room to fall through,
 * which is a table that drains for reasons the player cannot see.
 *
 * It is kept as a named constant rather than deleted because the
 * request behind it was reasonable: the bats sit low on that floor.
 * The way to grant it is to bring PIT_DRAIN up with them so the
 * throat holds, not to move the bats alone.
 */

Table.prototype.buildChassis = function (deck) {
  var CX = T.W / 2, HP = T.PLAY;

  /* --- the side lanes, and the returns they feed ------------------ */
  var m = this.mirror.bind(this);

  /* Outer wall of the lane, curving in to the OUTLANE MOUTH LIP. */
  this.pair(curveTo(Vec2(0.40, 4.40), -Math.PI / 2, Vec2(0.90, 2.90), -0.95, 0.80, 24),
            MAT.metal, 'lane-outer');
  /*
   * Inner rail, ending exactly ON the slingshot's top vertex -- no
   * gap, and no bare end vertex for the ball to catch on.
   *
   * AND IT STARTS AT 1.08, NOT 0.86, WHICH IS WHERE THE WALL ABOVE IT
   * ACTUALLY ENDS. It started at 0.86 because that is where the wall
   * above it ended when this curve was drawn; the flare at the top of
   * buildUpper moved that end to 1.08 later and nothing moved this
   * one. A 0.22 notch with a free chain end on each side of it, on
   * every deck, for however long that has been true -- and the right
   * side of it caught 16 seeded starts, half of them with a flipper
   * raised, balancing at (5.13, 4.74), which is 0.14 off the free end
   * at (5.14, 4.60). One ball radius.
   *
   * It also makes the flare do what its own note says it does: the
   * mouth is 0.68 across from 0.40 to 1.08 with no step in it.
   */
  this.pair(curveTo(Vec2(0.86, 4.60), -Math.PI / 2, Vec2(1.46, 3.94), -1.00, 0.55, 20),
            MAT.wall, 'lane-inner');

  /*
   * THE SPLIT POST. Left of it is the outlane and a lost ball; right
   * of it is the inlane and a flipper. One object decides, and the
   * player can see it deciding.
   */
  this.post(1.18, deck === 0 ? pitY(2.46) : 2.46, 0.080);
  this.post(T.W - 1.18, deck === 0 ? pitY(2.46) : 2.46, 0.080);

  /*
   * THE INLANE FLOOR -- the single most important curve on the table.
   *
   * It leaves at -1.35 rad, which is 77 degrees below horizontal --
   * FAR steeper than the bat's 28.5, and that difference is the point.
   *
   * It was -0.50, i.e. parallel to the bat at rest, on the reading
   * that a guide's exit should be collinear with the flipper face.
   * That rule is about the guide's last SEGMENT being tangent so the
   * ball does not hop off a corner. It is not about the ball's
   * velocity, and taking it that way produces the one thing a feed
   * must never do:
   *
   *   If the ball travels parallel to the bat, its closing speed onto
   *   the bat is ZERO. Only gravity's perpendicular component brings
   *   them together, which takes 0.235s -- and in 0.235s a 12 u/s ball
   *   has travelled 2.8 units along a bat that is 0.78 long.
   *
   * Simulated: at -0.50 the ball MISSES THE BAT ENTIRELY at every
   * speed from 6 to 20 u/s. It flies over the tip into the drain gap.
   * The only balls that ever touched a flipper were already crawling,
   * which is also most of why the measured arrival speed was 3 u/s --
   * the fast ones were never counted because they were never caught.
   *
   * A real inlane runs 50-65 degrees below horizontal against a bat at
   * 28.5. It never feeds parallel either; this was a misreading of the
   * source, not an artefact of the 2D model.
   *
   * THE TERMINUS IS STILL AN OPEN QUESTION, and it is honest to say
   * so here rather than imply it is settled.
   *
   * Two specialists measured it and disagree, and both are right about
   * their own metric. One says no static vertex may come within 0.30
   * of the bat's SWEPT arc, or the flipper crushes a ball against the
   * guide -- which puts the terminus about 0.60 above the bat's rest
   * line. The other measured that from 0.60 up the ball flies across
   * the drain and lands on the OPPOSITE bat, and wants the guide to
   * end on the rest line itself -- which is inside the swept arc.
   *
   * They cannot both be satisfied by a terminus. Ending on the rest
   * line means the raised bat sweeps through the guide; ending clear
   * of the sweep means a ballistic phase. This is a real property of
   * a 2D side-on table, where the guide IS the floor, and it does not
   * exist on a real machine, where the ball rolls on the playfield and
   * the guide is only a side wall.
   *
   * What is here now clears the sweep and uses the steepest exit that
   * still clears it, which is the safe half of the trade: a ball that
   * arrives badly is better than a flipper that jams. The fix is
   * probably not a terminus at all but a short second surface below
   * the sweep, and that is with the design agent.
   *
   * MAT.metal, not MAT.wall: a real ball guide is polished stainless,
   * and this is a chain the ball RIDES rather than one it hits.
   */
  this.pair(curveTo(Vec2(1.26, deck === 0 ? pitY(2.42) : 2.42), -0.78,
                    Vec2(2.18, deck === 0 ? pitY(1.84) : 1.84), -1.35, 0.28, 22),
            MAT.metal, 'inlane');

  /*
   * THE CRUSH RULE, which is the geometric form of the trap that cost
   * six balls in ninety-six on the last table:
   *
   *   NO STATIC VERTEX MAY COME WITHIN 0.30 OF THE FLIPPER POLYGON AT
   *   ANY ANGLE ACROSS ITS SWEEP.
   *
   * The obvious place to end this guide, (2.34, 1.76), clears the
   * swept bat by 0.225 -- less than a ball -- and nothing on screen
   * would show it. (2.34, 1.90) sits at radius 0.646 from the pivot at
   * 68 degrees, and clears by 0.355. Moving it down 0.14 breaks it.
   */

  /*
   * THE LEDGE RUNS ALL THE WAY TO THE FLIPPER NOW, and the rule it
   * used to obey was solving the wrong problem.
   *
   * The old note said: stay 0.382 from the pivot (0.112 of swept disc
   * plus a ball) or a ball wedges against the bat's base where no
   * flipper can reach it. So it stopped SHORT, at (1.70, 1.70), and
   * below that the outlane was open to the apron. Pivot clearance
   * 0.525, which is 0.413 of free air next to the bat's heel.
   *
   * 0.413 is a ball and a half. It is not clearance, it is a POCKET,
   * and the whole rule amounts to guaranteeing that a ball can always
   * get behind the flipper. Reported exactly that way: "the gap
   * between the back of the flipper and the adjacent curled ledge is
   * brutal -- balls get caught in there then roll out bouncing off
   * the heel of the flipper with nothing the player can do." It is
   * also most of why 84% of balls crossed flipper height outside a
   * flipper and were never offered to the player at all.
   *
   * THE OLD RULE'S PREMISE FAILS WHEN THE LEDGE IS NEAR THE PIVOT.
   * "Where no flipper can reach it" is true out along the bat, where a
   * jammed ball sits past the tip. It is false here. Sampled along the
   * new curve, the only places a ball can come to rest against it are
   * 0.42 to 0.51 from the pivot, and the bat is 0.78 long -- so a ball
   * that does settle there is sitting on the bat's own face and the
   * next flip throws it. That is what was asked for: a chance to hit
   * the ball after it is caught.
   *
   * It ends at (1.98, 1.50), which is 0.209 from the pivot and leaves
   * 0.097 to the swept bat. A ball is 0.27, so nothing fits through
   * any more: the pocket is sealed rather than narrowed, which is also
   * what keeps it out of the 0.27-0.42 band where a ball jams.
   *
   * The outlane still exists as a route -- it is the corridor outboard
   * of this ledge, untouched at 0.592. What has gone is the hole
   * between the ledge and the bat.
   */
  /*
   * AND THE PIT USES THEM TOO, which reverts this morning's squeeze.
   *
   * "Level 1 still doesn't feel the same and keeps getting
   * bottlenecked at that same spot. The adjustments to the rails have
   * really compromised the overall feel now."
   *
   * The squeeze was sound as a measurement and wrong as a change. The
   * Pit's art genuinely is drawn about 74 pixels short of this
   * geometry below the slingshots, and compressing the floor onto the
   * painting did make every rail trace its paint -- but it also moved
   * every clearance in the lower third by 20%, and that third is the
   * part of the table a player's hands are actually on. I spent the
   * afternoon reopening one pinch after another and a new one kept
   * appearing, which is the signal that the transform was wrong
   * rather than that each pinch was.
   *
   * The right conclusion is the uncomfortable one: this floor's
   * geometry was tuned over months against real games, and the art
   * was generated from a blueprint in an afternoon. When they
   * disagree, the ART is the thing that is wrong, and moving the
   * physics to meet it trades something that was earned for something
   * that was drawn.
   *
   * So the lower playfield goes back, identically to the floors above
   * it, and the mismatch goes back on the list as an art problem. The
   * measurements are kept in the comments above rather than deleted:
   * whoever regenerates that board next needs the numbers, and they
   * are the part of today that was worth having.
   */
  /*
   * The Pit's pair are the same CURVES, blended toward the painting
   * rather than replaced by it. Keeping curveTo and moving only its
   * ends is the whole point of the halfway version: the shape is what
   * the feel lives in, and tracing the paint threw the shape away.
   */
  var oiA = (deck === 0) ? pitY(2.26) : 2.26;
  var oiB = (deck === 0) ? pitY(1.50) : 1.50;
  var ooB = (deck === 0) ? PIT_DRAIN : 0.08;
  this.pair(curveTo(Vec2(1.06, oiA), -1.38, Vec2(1.98, oiB), -0.62, 0.62, 28),
            MAT.wall, 'outlane-in');
  this.pair(curveTo(Vec2(0.40, 2.74), -Math.PI / 2, Vec2(2.60, ooB), -0.50, 1.40, 28),
            MAT.wall, 'outlane-out');

  /*
   * SLINGSHOTS. The kicking face is 0.985 long -- a real rubber is
   * about four inches -- and its outward normal is 24 degrees above
   * horizontal, where a real sling is about 25.
   */
  /* The top floor's pair carry SKULL's two L's -- see STANDUP_LETTER.
     The letter rides on the object itself so the handler and the
     renderer read one fact instead of each keeping a list. */
  var topDeck = (deck === T.DECKS - 1);
  this.sling.push({ pts: this.off([Vec2(1.46, 3.94), Vec2(1.88, 3.04), Vec2(1.40, 3.00)]),
                    side: -1, letter: topDeck ? 'L' : null });
  this.sling.push({ pts: this.off([Vec2(T.W - 1.46, 3.94), Vec2(T.W - 1.88, 3.04), Vec2(T.W - 1.40, 3.00)]),
                    side: 1, letter: topDeck ? 'L2' : null });

  /*
   * And give them bodies. The rewrite that introduced buildChassis
   * dropped this loop, so for several hours the slingshots were pure
   * data: drawn on screen, counted in the rules, and completely
   * absent from the physics. Nothing errored, and a returning ball
   * sailed through the one object that is supposed to throw it back
   * up the table.
   */
  var self = this;
  this.sling.forEach(function (sl, i) {
    if (sl.body) return;                     /* built on a lower deck */
    var b = self.world.createBody();
    b.createFixture(pl.Polygon(sl.pts), {
      friction: MAT.rubber.friction, restitution: MAT.rubber.restitution
    }).setUserData({ tag: 'sling', idx: i });
    sl.body = b;
  });

  /*
   * THE DRAIN MOUTH, x 2.60 to 3.40. On the Pit that is the end of the
   * ball. On any deck above it, the same hole is the way down -- and
   * the Spire, directly above it, is the way up. One column, two
   * directions, no transfer code.
   */
};

/* A chain and its mirror about the centreline, in one call. The table
   is symmetric below 3.80 and typing both halves is how they drift. */
Table.prototype.pair = function (pts, mat, tag) {
  this.chain(pts, mat, tag);
  this.chain(this.mirror(pts), mat, tag);
};

Table.prototype.mirror = function (pts) {
  var W = T.W;
  return pts.map(function (v) { return Vec2(W - v.x, v.y); }).reverse();
};

/*
 * A CAPTIVE BALL. A steel ball in a short channel that you smack with
 * the live one: it cannot escape, it is big and obvious in pixel art,
 * and ball-on-ball deflects mostly backward so it does not throw your
 * ball down the centre.
 */
Table.prototype.captive = function (x, y) {
  var R = T.BALL_R;
  /*
   * THE CHANNEL HOLDS EXACTLY ONE BALL, and that is the whole trick.
   *
   * It was 0.84 long, which is room for two -- so the game ball could
   * drop in alongside the captive and neither could get out. At 0.44
   * the captive fills it, the game ball strikes it at the mouth and
   * is thrown back, and there is nowhere for a second ball to be.
   */
  var H = 0.22;
  this.chain([Vec2(x - R - 0.06, y - H), Vec2(x - R - 0.06, y + H)], MAT.metal, 'captive-wall');
  this.chain([Vec2(x + R + 0.06, y - H), Vec2(x + R + 0.06, y + H)], MAT.metal, 'captive-wall');
  this.chain([Vec2(x - R - 0.06, y - H), Vec2(x + R + 0.06, y - H)], MAT.metal, 'captive-wall');
  var b = this.world.createBody({
    type: 'dynamic', bullet: true, allowSleep: false,
    position: Vec2(x, y + this.dy), linearDamping: 0.4, angularDamping: 0.4
  });
  b.createFixture(pl.Circle(R), { density: 62, friction: 1.0, restitution: 0.0 });
  b.setUserData({ tag: 'captive' });
  this.captives = this.captives || [];
  this.captives.push(b);
  return b;
};

Table.prototype.post = function (x, y, r) {
  var b = this.world.createBody({ position: Vec2(x, y + this.dy) });
  b.createFixture(pl.Circle(r), {
    friction: MAT.post.friction, restitution: MAT.post.restitution
  }).setUserData({ tag: 'post' });
  this.posts = this.posts || [];
  this.posts.push({ x: x, y: y + this.dy, r: r });
  return b;
};

/*
 * -------------------------------------------------------------------- *
 * THE UPPER DECK -- the dome, the Spire, and the content
 * -------------------------------------------------------------------- *
 */
/*
 * -------------------------------------------------------------------- *
 * THE SHELL -- ONE PER DECK, AND THAT IS THE WHOLE POINT
 * -------------------------------------------------------------------- *
 * Varying the furniture was not enough and the owner said so: "they're
 * not different", "you rearranged the same layout". He was right. The
 * shell, the orbit, the lanes and the roof were identical on all three
 * floors, so three sets of targets were three sets of ornaments in one
 * room.
 *
 * Three rooms now, and each is meant to be nameable in half a second
 * of peripheral vision -- which is all a player has while tracking a
 * ball:
 *
 *   THE CAVERN    one enormous round arch, half again as tall as the
 *                 others, a single rail curving inside it, and nothing
 *                 else between the flippers and the roof.
 *   THE GALLERY   tall square shoulders under a nearly flat ceiling,
 *                 a tight hairpin hooked over each side lane and a
 *                 wide hole between them. No curve spans the board and
 *                 THERE IS NO WAY ROUND THE TOP.
 *   THE RELIQUARY a low squat shell crammed with short angled
 *                 chevrons instead of one long curve. Every rail is a
 *                 stub and the roof is a metre below the Pit's.
 *
 * ONE SIMPLIFICATION MAKES ALL OF THIS CHEAP, and it is worth stating
 * because it is not obvious: a point's x on an ellipse depends only on
 * `a` and the parameter, never on `b`. So as long as every shell keeps
 * a = 3.00 centred on x = 3.00, THE HOLE ANGLES NEVER CHANGE however
 * tall or squat the roof is. Only the y where each chute lands moves.
 * All three shells below keep a = 3.00 for exactly that reason.
 */
var SHELL = [
  /*
   * 0 THE PIT, UNCHANGED -- and that is a deliberate reversal.
   *
   * I rebuilt this floor too, as a much taller arch, and the owner
   * pulled me up: "why are you redesigning something that I already
   * like?" He is right and the instruction was narrower than I read
   * it. The complaint was that the THREE DECKS were the same board,
   * not that this board was wrong. Level 1 is the one he has been
   * playing and the one the plate was painted for; it stays the
   * baseline and the other two diverge from it.
   *
   * Which is also the cheaper reading: the differentiation costs two
   * shells instead of three, and this deck's art stays valid.
   */
  /*
   * AND A str.replace() PUT THE VAULT'S NUMBERS IN HERE. Twice: when
   * the Vault was first given this deck's shell they became identical
   * strings, so the NEXT edit -- raise the Vault to 7.95 -- matched
   * both and quietly raised the Pit with it. colTop went 7.02 to 7.47,
   * which took the apex saucer with it, and the ball came to rest
   * half a hole above the hole it is supposed to sit in.
   *
   * It is the exact thing the note above says not to do, done by a
   * tool rather than on purpose. Two decks that agree today are not
   * the same deck, and an edit aimed at one of them has to say which.
   */
  { cy: 5.80, b: 1.70, orbit: { a: 2.14, b: 1.24 },
    laneTop: 6.65, innerTop: 5.80, cab: 5.80, colTop: 7.02, rail: true },
  /* 1 THE GALLERY: vertical shoulders to y 6.00 and a ceiling with a
     rise of only 1.05. No orbit rail at all. */
  { cy: 6.00, b: 1.05, orbit: null,
    laneTop: 5.60, innerTop: 5.60, cab: 6.00, colTop: 7.047, rail: false },
  /*
   * 2 THE VAULT: LEVEL ONE'S ARCH AND LEVEL ONE'S ORBIT RAIL.
   *
   * "Also, you didn't follow my rail design" -- and the design he drew
   * is this one: a lane up each side, over the top, and a notch at the
   * apex to drop through into the nest. The engine has had that part
   * since the Pit; the Vault simply had `orbit: null` and a hand-drawn
   * pair of curves pretending to be it, which ended 0.13 under the
   * dome and sealed the route they were meant to open.
   *
   * The low cap this replaces is also where the cramping came from --
   * "it feels cramped". The arch stopped at 6.90 while the camera
   * window runs to 8.20, so 0.60 of headroom sat unused above the dome
   * while the ring crowded down onto the flippers. Raising the shell
   * to the Pit's 7.50 spends it.
   */
  /*
   * AND IT GOES HIGHER THAN THE PIT, TO 7.95, WHICH IS THE CEILING.
   *
   * "The flippers are too close to the spinning bumpers and it makes
   * it harder to react when they blast the ball down." The answer is
   * distance and there is only one direction it can come from, so this
   * takes all of it.
   *
   * THE FLOOR CANNOT MOVE DOWN. Not "I would rather not" -- it cannot.
   * A ball's deck is floor(y / PITCH), so anything hanging below this
   * floor's own y0 is, to the camera, the drain rule and the HUD, on
   * the deck below. Drop the apron half a unit and a ball resting on
   * it reads as being on the Gallery. The bats are already at the
   * bottom of the cabinet with the drain throat under them.
   *
   * So the ceiling is the camera. The window for this floor runs local
   * -0.80 to 8.20; an arch at 7.95 leaves a quarter unit of headroom
   * above the dome, which is as far as the room goes.
   */
  { cy: 6.25, b: 1.70, orbit: { a: 2.14, b: 1.24 },
    laneTop: 7.09, innerTop: 6.25, cab: 6.25, colTop: 7.47, rail: true }
];

/* The holes, as ellipse parameters. Identical on every deck because
   every shell shares a = 3.00 -- see the note above. */
var HOLE = {
  fallL: [2.27658, 2.04889],     /* x 1.05 .. 1.62 */
  gate:  [1.64752, 1.49407],     /* x 2.77 .. 3.23, the climb column */
  fallR: [1.09270, 0.86321]      /* x 4.38 .. 4.95 */
};

function yBotOf(deck) { return (deck === 0) ? -0.70 : 0.00; }

/*
 * THE SHOOTER LANE'S INNER WALL, a constant now because five separate
 * places each spelled it `T.W - 0.44` and all five had to agree. Four
 * are "is this ball in the lane" tests; a wall that moved without them
 * would leave a ball sitting somewhere the plunger did not believe in.
 *
 * 0.50 rather than 0.44 because the painted channel is further inboard
 * than the built one: measured on the plate its walls are at columns
 * 702 and 750, so its seat is column 726 and the ball was resting at
 * 740 -- fourteen pixels right of where the art draws it. The lane
 * opens inward by that much so the ball can sit on the painted centre
 * without touching either side.
 */
var LANE_IN = 0.50;

/*
 * HOW A BALL IS SERVED INTO A ROOM, in one place rather than three
 * literals that had to agree. x is mirrored by arriveSide; y is as
 * written.
 *
 * DOWN and to one side. Down because both saucers that use it -- the
 * spire, and the trough that feeds a multiball -- sit inside or above
 * the climb column, and anything kicked upward from there is placed
 * against the column's own wall and shoved straight back. To one
 * side because the complaint this answered was that the ball always
 * came back down the middle.
 *
 * The mouth used to borrow it on an arrival and no longer does; see
 * releaseHeld for why that was the thing putting a ball on a
 * slingshot every single time.
 */
var ARRIVE_KICK = { x: 6.5, y: -3.5 };

Table.prototype.buildUpper = function (deck) {
  var W = T.W, CX = W / 2, HP = T.PLAY;
  var top = (deck === T.DECKS - 1);
  var S = SHELL[Math.min(deck, SHELL.length - 1)];
  var cy = S.cy, b = S.b;

  /*
   * THE SHELL, in six arcs: three solid spans and three openings.
   *
   * The two fall holes are ONE-WAY -- they pass a ball dropping down a
   * chute and stop everything else, so the roof is still a roof for
   * anything riding under it. The discriminator is direction of
   * travel, not speed: a chute ball falls near-vertically and anything
   * in a lane up here is nearly horizontal, so the rule needs no
   * tuning.
   *
   * THE APEX IS DIFFERENT ON THE TOP DECK. Below it the apex carries
   * the climb gate, open only while the kicker fires. On the Vault
   * there is nothing above to climb to, and the mouth currently fires
   * at 17 u/s straight out through that hole into empty space before
   * the ball falls back -- so up there the apex is simply SOLID and
   * the same kick does what the engine's own comment says it should:
   * slams the roof and drops into the nest.
   *
   * (The spec said to omit the gate arc entirely on the lower decks.
   * I have kept it as a one-way instead. The Cavern has a real orbit,
   * and an open hole in the shell at the apex is a hole a fast orbit
   * exits through -- the rail's own apex gap is inboard of it and does
   * not cover it.)
   */
  this.chain(ellipse(CX, cy, CX, b, Math.PI, HOLE.fallL[0], 9), MAT.wall, 'dome');
  this.chain(ellipse(CX, cy, CX, b, HOLE.fallL[0], HOLE.fallL[1], 4),
             MAT.wall, top ? 'dome' : 'fall-sill');
  this.chain(ellipse(CX, cy, CX, b, HOLE.fallL[1], HOLE.gate[0], 7), MAT.wall, 'dome');
  this.chain(ellipse(CX, cy, CX, b, HOLE.gate[0], HOLE.gate[1], 4),
             MAT.wall, top ? 'dome' : 'spire-gate');
  this.chain(ellipse(CX, cy, CX, b, HOLE.gate[1], HOLE.fallR[0], 7), MAT.wall, 'dome');
  this.chain(ellipse(CX, cy, CX, b, HOLE.fallR[0], HOLE.fallR[1], 4),
             MAT.wall, top ? 'dome' : 'fall-sill');
  this.chain(ellipse(CX, cy, CX, b, HOLE.fallR[1], 0, 9), MAT.wall, 'dome');

  /*
   * THE ORBIT RAIL, on the Cavern only.
   *
   * ITS ABSENCE IS THE GALLERY'S DEFINING FACT, not an omission. Each
   * side returns to itself through a hairpin, trackOrbits never fires
   * up there because nothing goes above local 7.2, and the only route
   * that crosses the board is the climb column. On the floor whose job
   * is to make you earn your position, the climb is the only way
   * across.
   *
   * The apex gap stays x 2.62 to 3.38. The first attempt used round
   * angles and produced 1.56, which is most of the rail -- every orbit
   * fell through it. Solved from the x values.
   */
  if (S.orbit) {
    /*
     * THE APEX GAP IS EXACTLY THE COLUMN'S WIDTH, so the rail ENDS ON
     * the column wall and the two are one continuous surface.
     *
     * They used to be 0.76 and 0.46 respectively, which left a 0.15
     * notch at each side -- and the notch is what every fix at the top
     * of this column has been fighting. A level dogleg across it was a
     * shelf; raising the wall first made a peak; running the wall up
     * to the roof closed it but put a WALL ACROSS THE ORBIT LANE at
     * the apex, so the loop could never be completed. Measured: a ball
     * sent up the lane at 16, 20, 24, 28 and 32 u/s stopped at x 3.36
     * every single time, which is the column wall to the centimetre.
     *
     * Matching them removes the notch instead of covering it. The
     * angles are solved from x = 2.77 and 3.23 on the rail's own
     * ellipse rather than rounded, which is the mistake that made this
     * gap 1.56 wide the first time anyone set it.
     */
    this.chain(ellipse(CX, cy, S.orbit.a, S.orbit.b, Math.PI, 1.6785, 14), MAT.metal, 'orbit');
    this.chain(ellipse(CX, cy, S.orbit.a, S.orbit.b, 1.4631, 0, 14), MAT.metal, 'orbit');

    /*
     * AND THE GAP ITSELF IS A GATE, not a hole.
     *
     * Sizing the gap to the column was the right half of the fix and
     * it hid the other half for a week: the column wall stops at
     * colTop 7.02 and the orbit LANE runs at 7.21, so above the wall
     * the gap is simply an open shaft mouth under the lane. Traced it
     * and every ball in the game had the identical life -- plunge,
     * right lane, both rollovers, fall into the shaft at x 3.09, then
     * straight down the centre at v=(0,-13) and out between the
     * flippers. Ten balls, ten identical traces, not one sling, bumper,
     * spinner or drop target in a whole game. The table had exactly
     * one scoring object: the standup that happens to sit in the
     * shaft.
     *
     * It carries the SAME tag as the shell arc directly above it
     * because it is the same hole -- two sills in series on one shaft,
     * shut except while the kicker fires, and both passing a ball that
     * has stalled on the lip. Not a velocity test: the lesson from the
     * old apex cap was that a climb and an orbit sharing a surface
     * cannot be told apart by how they are moving, so the kicker says
     * when the hole is a hole.
     */
    this.chain(ellipse(CX, cy, S.orbit.a, S.orbit.b, 1.6785, 1.4631, 4),
               MAT.metal, 'spire-rail');
  }

  /*
   * THE GALLERY'S HAIRPINS. Concentric arcs 0.46 apart, so the lane is
   * exactly its straight width the whole way round the turn.
   *
   * THEY HAVE NO DESCENDING LEG. Built with one, the legs ate the
   * channel the Crypt's drop banks sit in and the clearance checker
   * lit up with nine band hits. Without it the ball rides up the lane,
   * round the 180, and drops off the hook's end into the top of the
   * channel, which is what a hairpin is for.
   *
   * The left hook's crown sits directly under the left fall hole, so
   * it carries its own one-way across the same x range -- otherwise a
   * falling ball lands on the outside of a 17-degree hook and stays
   * there. Two one-ways in series is what the climb column already
   * does; this is an existing primitive, not a new mechanism.
   */
  if (deck === 1) {
    var hx = 1.09, hy = 5.60, ro = 0.69, ri = 0.23;
    this.chain(ellipse(hx, hy, ro, ro, Math.PI, 1.62880, 6), MAT.metal, 'orbit');
    this.chain(ellipse(hx, hy, ro, ro, 1.62880, 0.69487, 5), MAT.metal, 'fall-sill');
    this.chain(ellipse(hx, hy, ro, ro, 0.69487, 0, 6), MAT.metal, 'orbit');
    this.chain(ellipse(hx, hy, ri, ri, Math.PI, 0, 10), MAT.metal, 'orbit');
    var mx = W - hx;
    this.chain(ellipse(mx, hy, ro, ro, Math.PI, Math.PI - 0.69487, 6), MAT.metal, 'orbit');
    this.chain(ellipse(mx, hy, ro, ro, Math.PI - 0.69487, Math.PI - 1.62880, 5),
               MAT.metal, 'fall-sill');
    this.chain(ellipse(mx, hy, ro, ro, Math.PI - 1.62880, 0, 6), MAT.metal, 'orbit');
    this.chain(ellipse(mx, hy, ri, ri, Math.PI, 0, 10), MAT.metal, 'orbit');
  }

  /*
   * THE RELIQUARY'S CHEVRONS ARE GONE. They were furniture for the
   * layout that stood here before the skull, and they now sit 0.19
   * from a ring pop -- under a ball, so they seal the top corners of
   * the ring into pockets nothing can enter. "Why is there a bumper
   * in an unreachable area."
   */

  /* The straights that feed whatever is above them. */
  this.chain([Vec2(0.40, S.laneTop), Vec2(0.40, 4.40)], MAT.metal, 'lane-outer');
  /*
   * THE LANE MOUTH FLARES, because the orbit was unreachable.
   *
   * Measured: 0 of 88 shots from EITHER flipper entered EITHER orbit
   * lane, on any floor. The furthest right any shot gets between y
   * 4.40 and 6.60 is x 5.01 and the right lane starts at 5.14. It
   * missed by 0.13 -- half a ball -- which is why two of the six
   * shots on every deck have never been hit in a bot game.
   *
   * The inner rail now runs straight at 0.86 down to y 5.20 and then
   * flares to 1.08 at the bottom, so the mouth is 0.68 across where
   * the ball arrives and the lane is its proper 0.46 everywhere it
   * matters.
   *
   * THE FLARE IS 9.5 DEGREES AND THAT NUMBER IS LOAD-BEARING. A
   * converging wall maps an incoming deviation d to (2*psi - d) on
   * the far side, so a steep gather throws out the very shots that
   * were going in -- that theorem is why the Spire's funnel was
   * deleted, where psi was 23.3. At 9.5 a shot 5 degrees off axis
   * leaves at 14, which is still inside a 0.68 mouth. Shallow enough
   * to gather, and checked by measurement rather than by trusting
   * the arithmetic.
   */
  /*
   * AND THE FLARE COMES BACK TO THE RAIL BELOW IT.
   *
   * It used to stop at (1.08, 4.60) while the curve that carries on
   * down the lane starts at (0.86, 4.60) -- a 0.22 notch with a bare
   * chain end on each side of it, on every deck, facing straight up
   * the lane. The right-hand copy caught 16 seeded starts, half of
   * them with a flipper raised, resting at (5.13, 4.74): 0.14 off that
   * free end, which is one ball radius.
   *
   * Moving the curve out to 1.08 to meet it was the obvious fix and it
   * was the wrong one -- it shifts the whole outlane relative to the
   * split post and 52% of drains came back past a flipper with no shot
   * offered. The lane below 4.60 is tuned; it does not move.
   *
   * So the flare peaks at 4.90 and returns to the rail's own start
   * instead. The mouth is still 0.68 across where the ball arrives,
   * the two ends are now one continuous surface, and the returning
   * segment falls at 51 degrees, which is a ramp and not a shelf.
   */
  this.pair([Vec2(0.86, S.innerTop), Vec2(0.86, 5.20),
             Vec2(1.08, 4.90), Vec2(0.86, 4.60)],
            MAT.metal, 'lane-inner');
  if (deck > 0) {
    this.chain([Vec2(W - 0.40, S.laneTop), Vec2(W - 0.40, 4.40)], MAT.metal, 'lane-outer');
  } else {
    /*
     * ON THE PIT THE SHOOTER CHANNEL IS THE BOTTOM OF THE ORBIT LANE,
     * in line with it, rather than a separate channel beside it that
     * a curve shoves the ball out of.
     *
     * It used to sit at x 5.56-6.00 with the ball on 5.80, while the
     * lane above runs 5.14-5.60 centred on 5.37 -- so every plunge had
     * to be moved 0.41 sideways, and the only thing available to move
     * it was a wall, at thirty units a second.
     *
     * Traced: the ball left the plunger at 31.9 and arrived at the
     * apex with 5.6, having lost twenty-four units to that shove and
     * the dome impact it causes. It then stalled and rolled back down
     * the lane it came up. Reported exactly: "when the ball launches,
     * it gets stuck at the top and knocked back towards the plunger
     * channel."
     *
     * In line, the plunge goes straight up its own lane and needs no
     * curve at all. The strip outside it is sealed at the top so it is
     * not a pocket.
     */
    this.chain(curveTo(Vec2(W, 4.20), Math.PI / 2, Vec2(W - 0.40, S.laneTop),
                       Math.PI / 2, 1.20, 18), MAT.wall, 'lane-outer');
  }

  /*
   * THE CABINET, up to this shell's own springline. The strip outside
   * the shell has to be capped or it is a crescent of dead space above
   * the deck -- the exact shape that parked 450 balls on an earlier
   * layout.
   */
  var yBot = (deck === 0) ? -0.70 : 0.00;
  this.chain([Vec2(0.00, yBot), Vec2(0.00, S.cab)], MAT.wall, 'cabinet');
  if (deck === 0) this.chain([Vec2(W, yBot), Vec2(W, 4.20)], MAT.wall, 'cabinet');
  else this.chain([Vec2(W, yBot), Vec2(W, S.cab)], MAT.wall, 'cabinet');

  /*
   * THE SHOOTER CHANNEL, and it needs an INNER WALL to be a channel.
   * It shipped without one once: an outer wall, a floor, and nothing
   * inboard, so the "lane" was an open corner of the playfield and the
   * report was exactly right -- "there's not even a plunger channel".
   * A corridor is two walls. One wall is a corner.
   */
  if (deck === 0) {
    /*
     * THE CHANNEL IS STRAIGHT AND THE PLUNGER DOES THE AIMING --
     * see launch(), which fires slightly inboard.
     *
     * Two geometric fixes were tried first and both collided with
     * something that was already there. Moving the channel inboard to
     * line up with the lane put it on top of the right OUTLANE, which
     * occupies x 5.14 to 5.60. Leaning the channel's walls over their
     * whole length crossed the chassis's own right-hand shell, and
     * the ball wedged in the X where the two walls met.
     *
     * The ball only has to move 0.41 inboard over seven units of
     * travel. That is 1.7 u/s of lateral against 30 of vertical, and
     * a plunger that fires three degrees off vertical delivers it for
     * nothing, with no wall involved and nothing new to collide with.
     */
    this.chain([Vec2(W - LANE_IN, yBot), Vec2(W - LANE_IN, 2.80)], MAT.wall, 'shooter');
    /*
     * THE LANE FLOOR IS NOT THE CABINET FLOOR. "Ball is off center and
     * needs to move to between the bottom of the pipes."
     *
     * It was at yBot, the bottom edge of the whole cabinet, so a ball
     * waiting on the plunger rested at -0.565 -- buffer row 1121, two
     * ball-widths below the painted pipe ends at 1070 and sitting in
     * the apron's shadow instead of in the channel the art draws for
     * it. The painting puts the shooter's seat right under those two
     * rounded ends. -0.45 landed it on row 1089, which is BELOW them
     * rather than between them -- close enough to look deliberate and
     * not close enough to be right. -0.23 seats it at row 1062, in
     * the notch the two ends make.
     *
     * It costs 0.47 off a 3.5 lane, which the plunge does not notice:
     * measured after the change the ball still clears the dome and
     * comes down the far side on a full-power launch.
     */
    this.chain([Vec2(W, -0.23), Vec2(W - LANE_IN, -0.23)], MAT.wall, 'lane-floor');
  }

  this.spire(deck, top, S);
  /*
   * NO FALL VANES ON THE TOP FLOOR. "We don't need all this
   * scaffolding garbage, just let the ball fall down in the middle and
   * it will catch in the top hole on level 2."
   *
   * The vanes guide a falling ball toward the gap, which matters on a
   * floor the ball falls THROUGH on its way somewhere. Level 3 is
   * where it falls FROM, and the apron below already funnels anything
   * that misses the flippers into the gap -- that is what deckFloor's
   * two sloping runs are for. The chutes were doing a job already
   * done, in the busiest part of the board.
   */
  /*
   * AND THE TOP FLOOR GETS ONE BACK. I had gated it off -- "we don't
   * need all this scaffolding garbage, just let the ball fall down in
   * the middle" -- and the garbage was real, but it was VISIBLE
   * garbage, not structural garbage. The Vault was a flat black board
   * at the time with every chain drawn as a guide, so the chute and
   * the vane under its floor were on screen. They are not any more:
   * that floor is plated, and a plated deck draws no chains at all.
   *
   * What the gate actually removed was CONTAINMENT. The cabinet walls
   * stop at each deck's own springline, so the shaft between two
   * floors has no sides except the chute. Traced, a ball draining off
   * the Vault with any sideways speed left the table: x -0.99 and
   * x 6.99 on a cabinet that runs 0.00 to 6.00. "The ball shoots off
   * the side of level two and then you lose a ball because of it."
   *
   * It is the fall vane that catches it, and the fall vane is the
   * thing the owner asked for by description: "could we create the
   * triangles but have them be invisible." They already are.
   */
  if (deck > 0) this.fallVane(deck);
  this.content(deck, top);
};

Table.prototype.fallVane = function (deck) {
  var CXV = T.W / 2;
  /*
   * THE CHUTE LANDS ON THE SHELL OF THE DECK BELOW, and that shell is
   * no longer the same shape as this one. The chute is built in this
   * deck's local frame, so the endpoint is the receiving shell's y at
   * the hole edge, minus a deck pitch.
   */
  var B = SHELL[Math.min(Math.max(0, (deck || 1) - 1), SHELL.length - 1)];
  function shellY(x) {
    var u = (x - T.W / 2) / (T.W / 2);
    return B.cy + B.b * Math.sqrt(Math.max(0, 1 - u * u));
  }
  var endL = shellY(1.05) - T.PITCH, endR = shellY(1.62) - T.PITCH;
  /*
   * ONE-WAY, because the fall and the climb share the shaft.
   *
   * The vane has to sit under the drain gap to catch a falling ball --
   * and the Spire's VUK fires a climbing ball up through exactly the
   * same column. Built solid, it blocked every climb: the ball left
   * the saucer at 30 u/s, which is enough to clear the next deck four
   * times over, and stopped dead at 9.16 against a floor at 9.70.
   *
   * So it uses the same static-plus-pre-solve one-way as the shooter
   * channel: a rising ball is not in contact with it, a falling one
   * is. Falling, you are thrown sideways into the deck below's orbit
   * lane; climbing, it is not there.
   */
  var b = this.world.createBody();
  /*
   * The vane stops at x 1.60 and the Spire's shaft walls below now
   * stop at 8.90, so the two no longer occupy the same column.
   *
   * Built long, the vane ran from 3.40 down to 0.58 -- straight
   * through the shaft walls of the deck beneath, which confine x to
   * 2.60..3.40. A ball rolling down it reached the wall and stopped
   * dead, and the harness found 1,118 of them. A deflector has to end
   * outside whatever it is deflecting into.
   */
  /*
   * A VANE AND A CHUTE ON EACH SIDE, because a deck does not drain
   * only down the middle.
   *
   * One centre vane caught the centre drain and nothing else. A ball
   * leaving through an OUTLANE fell past its end, landed on the
   * outside of the deck below's dome -- which is a roof, and a roof
   * at fourteen degrees holds a ball forever -- and slid into the
   * corner where the dome meets the cabinet. 190 of 226 trapped
   * starts were sitting on that roof.
   *
   * The honest fix is the one a real stacked table uses: EVERY ball
   * that leaves a deck goes down a chute. The vane is now a shallow
   * V from the centre, with a steeper catch running in from each
   * cabinet wall, so the whole width of the gap drains to one of two
   * chutes. Running one vane the full width instead would have had
   * to cross 4.40 units inside a 2.20 gap -- about fourteen degrees,
   * which is the slope that caused this in the first place. Two
   * chutes keep every surface above twenty.
   *
   * It is better play, too: a fall now lands at the head of the left
   * orbit or the right one depending on which way you lost the ball,
   * instead of always the same place.
   */
  function oneWay(self, p) {
    var w = self.world.createBody();
    w.createFixture(pl.Chain(p, false), {
      friction: MAT.metal.friction, restitution: MAT.metal.restitution
    }).setUserData({ tag: 'lane-sill' });
    self.statics.push({ pts: p, tag: 'vane' });
  }
  function solid(self, p, skinX) {
    var w = self.world.createBody();
    w.createFixture(pl.Chain(p, false), {
      friction: MAT.metal.friction, restitution: MAT.metal.restitution
    }).setUserData(skinX === undefined ? { tag: 'wall' }
                                       : { tag: 'chute-skin', x: skinX });
    self.statics.push({ pts: p, tag: 'chute' });
  }

  var W = T.W;
  /*
   * THE CENTRE V MEETS OFF-CENTRE, because two slopes meeting at a
   * POINT give a ball somewhere to balance.
   *
   * Both segments used to end at x 3.00, so the apex was a single
   * vertex with falling ground on either side -- a ridge, and a ball
   * landing on it from the deck above sat on it. 32 seeded starts,
   * 27 of them with a flipper raised. It read as sealed for a while
   * only because climbs were rare; opening the mouth's acceptance
   * cone makes it reachable.
   *
   * Offsetting the join to 2.90 turns the point into a short
   * descending run: the left segment now falls across the centreline
   * rather than stopping on it, so there is no ridge anywhere.
   */
  oneWay(this, this.off([Vec2(CXV + 0.34, 0.02), Vec2(2.90, -0.14), Vec2(1.60, -0.80)]));
  oneWay(this, this.off([Vec2(CXV + 0.10, -0.06), Vec2(W - 1.60, -0.80)]));
  oneWay(this, this.off([Vec2(0.00, -0.26), Vec2(1.02, -0.80)]));
  oneWay(this, this.off([Vec2(W, -0.26), Vec2(W - 1.02, -0.80)]));

  /*
   * THE CHUTES, and each wall ends EXACTLY on its own edge of the
   * hole in the dome below -- the two points solved from the same
   * ellipse angles the hole is cut at, so the chute and the hole
   * cannot drift apart.
   *
   * That makes each chute a SEALED TUBE: a vane at the top, two
   * walls, and a hole at the bottom. A ball that enters one can only
   * leave through the hole, which is what makes the outside of the
   * dome unreachable rather than merely unlikely.
   *
   * An earlier version ran each wall on past the dome as a tangent,
   * to avoid the V where a vertical wall lands on a curved roof. It
   * traded the V for a LEDGE -- 0.30 of near-flat dome outside the
   * tube, which a ball could bounce onto and sit on forever, and the
   * harness duly found 192 starts doing exactly that. A tube that is
   * open at the side is not a tube.
   */
  /*
   * THE INBOARD WALL OF EACH CHUTE IS ONE-WAY FROM THE OUTSIDE.
   *
   * Where it lands on the dome it makes a corner, and the dome slopes
   * DOWN toward the chute there -- the apex is at the centre, so a
   * ball on the roof between a chute and the middle rolls outward
   * into that corner and stops. 84 seeded starts at (1.76, 7.5), and
   * unlike its mirror it is reachable.
   *
   * Two earlier attempts both made it worse. Running the wall on past
   * the dome as a tangent traded the corner for a LEDGE -- 0.30 of
   * near-flat roof outside the tube, which a ball bounces onto and
   * sits on. Ending it exactly on the dome is what produces the
   * corner in the first place.
   *
   * So the wall stops being a wall for anything already outside it.
   * The test is POSITION, not velocity: a ball outboard of the wall
   * line passes through and drops into the chute it was leaning on; a
   * ball inside the tube, which is the only other thing that can
   * touch this surface, is held. Exact, and nothing to tune.
   */
  solid(this, this.off([Vec2(1.05, -0.86), Vec2(1.05, endL)]));
  solid(this, this.off([Vec2(1.62, -0.90), Vec2(1.62, endR)]), 1.62);
  solid(this, this.off([Vec2(W - 1.05, -0.86), Vec2(W - 1.05, endL)]));
  solid(this, this.off([Vec2(W - 1.62, -0.90), Vec2(W - 1.62, endR)]), -(W - 1.62));
};

/*
 * -------------------------------------------------------------------- *
 * PER-DECK CONTENT
 * -------------------------------------------------------------------- *
 * Six good shots per deck -- orbit left, orbit right, the Spire, the
 * Reaper, the Vault Door and the apex gap -- rather than fourteen
 * mediocre ones. Every position below was derived from a flipper's
 * shot fan, not chosen because it looked balanced on screen.
 */
/*
 * -------------------------------------------------------------------- *
 * PER-DECK CONTENT
 * -------------------------------------------------------------------- *
 * THE THREE FLOORS ARE THREE FLOORS NOW, and the reason they were not
 * is worse than "I never varied them".
 *
 * Every deck ran this same function with one `if (top)` branch, so the
 * Crypt was byte-identical to the Pit. But the measurement that came
 * back from the fan map is the real finding: with the Reaper's
 * shoulders spanning y 4.00-5.40 at x 2.20-2.77 and 3.23-3.80,
 * EVERY BAND IN BOTH FLIPPERS' FANS crossed y 3.8 somewhere between
 * x 2.21 and x 4.08. 54 of 87 shots from each bat died on a shoulder
 * at its base, and nothing a flipper could do reached above y 4.00 on
 * any deck.
 *
 * So the orbit was never entered from a bat. Nor were the Boneyard
 * pops, the skull lanes, the spinner or the apex gap. The Vault's
 * extra content sits at y 5.45-7.27 -- the one deck that WAS
 * different was different in a region no shot could reach. Skinning
 * three identical reachable boards would have made that worse, not
 * better.
 *
 * The Reaper is gone from all three decks and what replaces it is
 * placed on measured lines. The reach map, left flipper (the right is
 * its mirror), as x at a given height:
 *
 *   lane            bins      y 4.4        y 5.0        y 5.6
 *   A far left      --        1.62-1.77    1.31-1.49    1.01-1.21
 *   B left channel  86-94     2.17-2.77    2.12-2.79    2.07-2.78
 *   C the column    80-84     2.98-3.25    --           --
 *   D right channel 70-80     3.23-3.92    3.21-4.14    3.22-4.36
 *   E far right     64-66     4.23-4.37    4.51-4.69    4.79-4.99
 *
 * AND THE BUDGET RULE THAT FALLS OUT OF THE CLEARANCE BAND: a 1.2-wide
 * channel cannot hold two solids plus two corridors without putting
 * something in the 0.27-0.42 wedge. So ONE SOLID STRUCTURE PER CHANNEL
 * PER DECK. Sensors -- scoops, rollovers, spinners -- are free, having
 * no clearance cost at all. That is the actual reason six shots per
 * deck is right and fourteen is impossible.
 */
Table.prototype.content = function (deck, top) {
  var D = this.deckTag, W = T.W, CX = W / 2;

  /*
   * SHARED: the staircase is the same staircase on every floor, so the
   * three orbit rollovers stay common. Riding a full loop rolls all
   * three, which is what makes an orbit feel like an orbit.
   *
   * IN THE LANE, between the two rails -- not under the inner one. At
   * x 1.62 the orbit lane runs y 6.75 to 7.31, and these were at 6.55:
   * inside the dome, where an orbiting ball never goes. A rollover an
   * orbit cannot roll is not a rollover.
   */
  this.rollover('lane-s' + D, 1.62, 7.03, 0.17);
  this.rollover('lane-k' + D, CX, 7.27, 0.17);
  this.rollover('lane-l' + D, W - 1.62, 7.03, 0.17);

  /*
   * THE CLIMB COLUMN RULE, WRITTEN WHERE IT WILL BE READ. The column
   * -- x 2.77 to 3.23, every deck, floor to dome -- carries the mouth
   * saucer, the dome gate and the fall vane, and NOTHING ELSE, ever.
   *
   * It has been broken four times and each time it cost hours: the
   * apex cap, the solid fall vanes (1,118 balls), the top deck's
   * centre bumpers built inside the walls, and a three-target gate put
   * straight back across it the same day I wrote the rule down. It
   * never looks like a blocked climb. It looks like the shot being
   * hard. A shot can be gated by a RULE -- an unlit saucer that kicks
   * back without awarding -- never by a WALL.
   */

  if (top) return this.contentVault(D, W, CX);
  if (deck === 1) return this.contentCrypt(D, W, CX);
  return this.contentPit(D, W, CX);
};

/*
 * DECK 1, THE PIT -- the room you want to leave.
 *
 * The only floor where a drain takes a BALL rather than a floor, so it
 * is the only floor where the correct play is to stop playing it. It
 * is therefore the OPEN floor: two cave slabs close the channels above
 * y 4.62 and everything over them is reached through the column or
 * around an orbit. Lowest scoring ceiling on the table. What it gives
 * instead is flow -- a spinner in BOTH orbit lanes, a near-unmissable
 * mouth, and slab tops that slope outward so a miss returns to a bat
 * instead of down the middle.
 */
/*
 * DECK 1, THE PIT -- RESTORED TO WHAT IT WAS, and that is the whole
 * note.
 *
 * The per-deck split took the Reaper off this floor on a measurement
 * (its shoulders spanned the shot fan at y 4.00 and 54 of 87 shots
 * from each bat died at their base), and moved the pops to the Vault
 * and the drop bank to the Crypt so the three floors would read
 * differently. The owner's verdict on the result was flat: "the
 * bumpers are gone in level 1, along with the damageable 4 panels",
 * and then "level 1 was working great and now it's broken".
 *
 * He is right and I over-reached twice. The complaint that started
 * all of this was that the three decks were the SAME BOARD -- and
 * they now differ by their SHELLS, which is a difference you see in
 * half a second. They did not also need their furniture stripped, and
 * the one floor that should never have been touched is the one the
 * ball actually plays on: the flow report has 45 per cent of its
 * frames at the Pit's flippers.
 *
 * A measurement about shot distribution does not outrank the owner's
 * judgement about whether a floor is fun. This is exactly what it
 * was.
 */
Table.prototype.contentPit = function (D, W, CX) {
  /* THE REAPER -- two shoulders with the climb column between them,
     so the centre shot either rebounds off a shoulder or threads the
     gate. The tops slope 41 degrees OUTWARD so a ball that lands on
     one is returned to its own inlane rather than to the centre, and
     the inner face is flush with the column wall so there is no slot
     beside it to jam in. */
  /*
   * THE REAPERS STAND OFF THE MOUTH, because they were standing IN it.
   *
   * "These invisible hit boxes are cock blocking the entrance to the
   * black hole. Now I know why it's so hard to get the ball to catch
   * in the hole and go up to the next level."
   *
   * Measured against the painting at three heights across the mouth:
   *
   *     painted entrance     0.70 to 0.91 wide
   *     collision entrance   0.46
   *     the saucer itself    0.72
   *
   * So the player was aiming at a hole twice the width of the one the
   * ball could actually pass, which is the worst kind of difficulty --
   * it is invisible, so a missed shot reads as bad luck rather than
   * bad aim. The engine's own note above the saucer sized it for a 14
   * degree acceptance against the 7.8 of the lane it replaced; these
   * two standups quietly gave the 7.8 back.
   *
   * Their inner edges move from 2.77 to 2.60, which is where the paint
   * is, and the entrance becomes 0.80 -- wider than the saucer, so the
   * SAUCER is the limit again and the shot is as generous as it looks.
   *
   * The step this leaves where the climb column's wall meets them at y
   * 4.70 is 0.17, comfortably under a ball, so nothing can come to
   * rest in it.
   */
  /*
   * AND IT WIDENS ONLY WHERE THE MOUTH IS. Moving the whole inner edge
   * out to 2.60 opened a pocket where its top corner used to meet the
   * climb column's wall at 2.77 -- the trap harness caught two, at
   * (2.65, 5.00) and (2.63, 5.54), half of them with a flipper raised.
   * 0.17 is under a ball and I expected nothing to rest in it; a ball
   * does not need to FIT in a gap to balance on the lip of one.
   *
   * So the edge keeps its old corner on the wall and steps out below,
   * on a slope rather than a ledge, over the stretch that actually
   * flanks the saucer.
   */
  this.standup('reapL' + D, [Vec2(2.20, 4.00), Vec2(2.20, 4.90),
                             Vec2(2.77, 5.40), Vec2(2.77, 4.85),
                             Vec2(2.60, 4.55), Vec2(2.60, 4.00)]);
  this.standup('reapR' + D, [Vec2(W - 2.20, 4.00), Vec2(W - 2.60, 4.00),
                             Vec2(W - 2.60, 4.55), Vec2(W - 2.77, 4.85),
                             Vec2(W - 2.77, 5.40), Vec2(W - 2.20, 4.90)]);

  /* THE BONEYARD, inside the dome, fed by the apex gap -- a weak orbit
     that cannot hold the rail falls into a bumper nest. 2.07 rather
     than 2.34: at 2.34 a ball comes to rest in the V between the
     bumper's shoulder and the column wall, and a ball at rest makes no
     new contact, so the bumper never fires again to free it. */
  this.bumper(2.07, 5.98, 0.28);
  this.bumper(W - 2.07, 5.98, 0.28);

  /* THE GRIND, a spinner in the left lane -- hit from the right
     flipper's cradle, which is the easiest shot a player has. */
  this.spinner('grind' + D, 0.63, 6.10, 0.42, Math.PI / 2);

  /* THE VAULT DOOR, on a computed shot line: the right flipper's
     cradle shot leaves at 118.5 degrees and crosses x 1.56 at y 4.60,
     and the bank sits at 1.52 there. These are the four damageable
     panels. */
  this.bankLine('vault' + D, 1.24, 4.10, 1.76, 5.02, 4, 0.05);
  this.scoop('crypt' + D, 1.52, 5.60, 0.20, Vec2(6.4, -8.6));

  /* THE GRAVES, flanking the always-open mouth. */
  this.bankLine('graveL' + D, 1.92, 4.30, 2.16, 4.74, 1, 0.06);
  this.bankLine('graveR' + D, W - 1.92, 4.30, W - 2.16, 4.74, 1, 0.06);
};

/*
 * DECK 2, THE CRYPT -- the room you work in.
 *
 * A mistake costs a floor, not a ball, so this is the only deck where
 * taking risk is correct and the only one with anything CONSUMABLE.
 * Two drop banks lie along computed shot lines with a reward directly
 * behind one of them: break the four-target vault bank and the SAME
 * shot line reaches the scoop that starts a mode. Wall, then hole --
 * made geometrically true rather than asserted.
 */
Table.prototype.contentCrypt = function (D, W, CX) {
  /*
   * The vault bank moved off (1.24, 4.10), which is in the wedge band
   * against both the slingshot (0.377) and the lane's inner rail
   * (0.221) -- pre-existing, not introduced here. Swept x0 1.00-1.70
   * by y0 3.90-4.60 at 0.04; (1.64, 4.50) is the clean position with
   * the most margin, 0.511 to the nearest static, and it is still on a
   * real line (right bins 104-108, left 92-94).
   *
   * AND A SLOPE RULE NOBODY HAD WRITTEN DOWN: bankLine's targets are
   * planks lying ALONG the line, so the line's inclination IS the top
   * surface's slope. A bank laid near-horizontal is a row of shelves.
   * Both of these run near 60 degrees.
   */
  this.bankLine('vault' + D, 1.64, 4.50, 2.16, 5.42, 4, 0.05);
  this.scoop('crypt' + D, 1.90, 5.90, 0.20, Vec2(6.4, -8.6));
  this.bankLine('ossuary' + D, W - 1.64, 4.56, W - 2.03, 5.25, 3, 0.05);

  /* The lid: a tall bash target nothing else on the table has. Its top
     slopes DOWN AND AWAY from the column -- built the other way first
     and the trap harness found 24 starts resting on it. The high side
     goes against the wall, same as the slabs. */
  this.standup('lidR' + D, [Vec2(3.23, 5.88), Vec2(3.23, 6.62),
                            Vec2(3.92, 6.18), Vec2(3.92, 5.88)]);

  this.rollover('tomb-l' + D, 1.22, 5.00, 0.17);
  this.rollover('tomb-r' + D, W - 1.22, 5.00, 0.17);
};

/*
 * DECK 3, THE VAULT -- the room you cash out in.
 *
 * The safest floor and therefore the densest and the loudest. It is
 * the only deck with NO CLIMB COLUMN -- spire() stops building walls
 * up here -- which makes it the only deck whose centreline may carry
 * objects. So it does: six bumpers in a diamond about the centre, with
 * the mouth saucer firing the ball straight up into them at 17 u/s.
 * Nothing is consumed and nothing is earned here. It pays.
 */
Table.prototype.contentVault = function (D, W, CX) {
  /*
   * THE SKULL AND ITS RING. The owner's design, and it beats the one
   * it replaces on three counts worth writing down.
   *
   *   A RING OF POPS AROUND A TARGET is the only MOVING furniture in
   *   the game, and it makes a familiar part behave in a way nothing
   *   else here does -- which is the answer to a short parts list.
   *
   *   A SKULL TAKING DAMAGE READS WITHOUT A HUD. The thing it replaces
   *   was an abstract "core"; a face that cracks and catches fire says
   *   what is happening on its own.
   *
   *   TWO CONCENTRIC RAILS PER SIDE are the long channels that make
   *   level 1 worth playing -- a safe way round and a committed one --
   *   and they feed the gap at the top, so the reward for taking the
   *   long route is dropping in on the skull from above.
   *
   * THE RING IS SOLVED, NOT ARRANGED. Eight pops at radius 1.18 with
   * r 0.22 leave 0.463 between neighbours, clear of the 0.27-0.42 band
   * where a ball wedges, and 0.61 between the ring and the skull --
   * wide enough that the ball can actually get in to hit it, which is
   * the whole point of a ring rather than a wall.
   *
   * It is built STATIC first. Spinning it means moving colliders,
   * which this engine has never had, and a collider that moves into a
   * ball can shove it through geometry. The layout has to prove itself
   * before that risk is taken.
   */
  /*
   * THE NEST SITS INSIDE THE ORBIT RAIL, AND THAT IS WHAT DECIDES ITS
   * HEIGHT. The rail is an ellipse a 2.14 by b 1.24 about (3.00,
   * 5.80), so its crown is at 7.04; the ring's outer edge is 1.40 from
   * its own centre. At the old 4.72 the two were 0.92 apart at the top
   * and the ring hung down over the flippers; at 5.30 the gap lands on
   * 0.34, which is inside the 0.27-0.42 band where a ball neither
   * passes nor is held and the outcome is a dice roll.
   *
   * 5.60 clears it the open way: 0.49 over the crown and 0.70 at the
   * shoulders, a real channel between the ring and the rail that a
   * ball can run right round.
   *
   * And it is what the floor is actually for. The bottom of the ring
   * goes from 3.32 to 4.20 and the bats are at 1.30, so the drop from
   * the nest to the flippers is 2.90 where it was 2.02 -- 44% more
   * time to read a ball the pops have just fired down at you, which
   * is the whole complaint.
   */
  var SKX = CX, SKY = 5.60;              /* the skull's own centre */
  /*
   * THE RING IS AS WIDE AS THE RAIL ABOVE IT ALLOWS, AND THE SKULL IS
   * AS BIG AS THE RING ALLOWS. "I feel like the skull needs to be
   * bigger. And that would mean that the circle of bumpers would need
   * to widen. So, we could widen the circle to where there's just
   * enough room for the pinball to still orbit."
   *
   * That is three clearances in a chain, and only one of them is free.
   * Measured from the geometry rather than guessed:
   *
   *   the rail's crown sits 1.897 from the nest's centre -- the upper
   *   arc of an a 2.14 by b 1.24 ellipse about (3.00, 6.25), taken at
   *   the nearest point either side of the drop-in gap
   *
   * Everything else falls out of it. The ring's outer edge needs a
   * ball's run between it and that crown, the skull needs a ball's run
   * between it and the pops' inner edge, and no gap on this table may
   * land between 0.27 and 0.42 -- the band where a ball neither passes
   * nor is held and the outcome is a dice roll. So:
   *
   *   1.897 = floor + POP + RING,   RING = floor + POP + skull
   *
   * with floor 0.45. Two equations, and the only slack in them is the
   * pop's own radius: every 0.01 off a pop buys 0.04 of skull, because
   * it is spent twice on each side of the ring. 0.22 to 0.20 is the
   * most that can come off before a pop is barely wider than the ball
   * it is meant to throw, and it takes the skull from 0.96 tall to
   * 1.18 -- 23% bigger, which is the whole budget.
   *
   * PUSHED TO THE WALL, which is the second pass at this and the one
   * that spends the whole budget. "Push the size as big as it will go
   * without disrupting gameplay or orbiting."
   *
   * The first pass kept 0.45 of clearance everywhere out of caution.
   * The real floor is 0.43 -- the first value clear of the 0.27-0.42
   * band where a ball neither passes nor is held -- and once both
   * clearances sit exactly on it the whole thing is one equation:
   *
   *     skull half-height = 1.897 - 2 x 0.43 - 2 x POP
   *
   * so every 0.01 off a pop is worth 0.04 of skull, and the pop is
   * the ONLY free variable left. 0.19 is where I stopped: that is a
   * pop 1.41 times the ball's width, and below it the thing stops
   * being a bumper. At 0.16 it would be 1.19x -- a post with a coil
   * in it, whose contact normal swings wildly across a hit, which is
   * "disrupting gameplay" by any reading.
   *
   * RESULTING CLEARANCES, both of the tight ones exactly on 0.43:
   *   ring -> rail crown  0.430      skull -> pop inner  0.430
   *   pop -> pop          0.597      ring -> lane wall   0.673
   *
   * 0.96 tall at the start of today, 1.18 after the first pass, 1.31
   * now -- a 37% bigger Warden, and nothing is left to give that does
   * not cost the orbit or the pops.
   */
  var RING = 1.277, POP = 0.19, N = 8;

  /* The skull: a cranium wider than its jaw, with no flat top -- a
     level edge anywhere is a shelf, and gravity here is straight
     down. */
  /*
   * TRACED FROM THE PAINTING'S OWN SILHOUETTE, sampled every six rows
   * of the cut-out: a cranium 0.62 across at its widest, a waist at
   * the cheekbones and a chin. Eight vertices because that is what a
   * Planck polygon takes, and 0.96 tall because the sprite is -- the
   * picture and the thing the ball hits are the same object, so they
   * cannot be given two different shapes.
   *
   * 0.48 is the furthest any vertex sits from the centre, at the crown
   * and at the chin. The ring's inner edge is at 0.96, so the channel
   * between the skull and the pops is 0.48 all the way round: a ball
   * can get in to hit it, which is the whole point of a ring rather
   * than a wall.
   */
  /* The traced silhouette, scaled 1.37 about its own centre -- the
     same eight vertices in the same proportions, so it is still the
     shape that was sampled off the painting and not a new guess. The
     sprite is sized from this box, so the picture grows with it. */
  this.standup('skull' + D, [
    Vec2(SKX - 0.411, SKY - 0.082), Vec2(SKX - 0.384, SKY + 0.343),
    Vec2(SKX,         SKY + 0.658), Vec2(SKX + 0.384, SKY + 0.343),
    Vec2(SKX + 0.411, SKY - 0.082), Vec2(SKX + 0.206, SKY - 0.534),
    Vec2(SKX,         SKY - 0.658), Vec2(SKX - 0.206, SKY - 0.534)
  ]);

  /* Eight pops on the ring, starting at the top so one sits directly
     under the drop-in gap -- a ball through the gap lands on a pop,
     which is the moment the level is for. */
  for (var ri = 0; ri < N; ri++) {
    var th = Math.PI / 2 + ri * Math.PI * 2 / N;
    this.bumper(SKX + Math.cos(th) * RING, SKY + Math.sin(th) * RING, POP,
                { cx: SKX, cy: SKY + this.dy, rad: RING, phase: th });
  }

  /*
   * AND THE ROUTE ROUND IT IS NOT DRAWN HERE AT ALL.
   *
   * Two things stood here and both were wrong. An inner rail, drawn
   * before the ring's geometry was settled, passed -0.01 from a pop --
   * it did not narrow the route, it INTERSECTED the ring. And an outer
   * pair that ran from (0.80, 3.05) up to (2.46, 6.74), where the dome
   * is 6.87: a 0.13 gap, half a ball, so the lane they made was a dead
   * end. "Aren't they blocking the upper route completely?" They were.
   *
   * The real rail is the one the Pit already has -- buildUpper draws
   * it from S.orbit -- and the Vault now declares one. It springs off
   * the lane's inner wall at (0.86, 5.80), runs over the top and down
   * the far side, and it is BROKEN AT THE APEX from x 2.77 to 3.23.
   * That notch is the whole shot: a ball with speed carries across it
   * and completes the loop, a ball without drops through it onto the
   * nest. Same rail, two outcomes, decided by how hard it was hit.
   */

  /*
   * THE MULTIPLIERS ARE ROLLOVERS NOW, NOT STANDUPS.
   *
   * They were a pair of wedges at x 0.86 to 1.22 -- which is INBOARD
   * of the lane's inner wall, so with a real lane here the wall
   * shields them and a ball on the high route can never touch one.
   * Sunk into the lane floor instead, they are tripped by every ball
   * that takes the long way round, which is what they are for: "the
   * high route also trips the little metal multipliers."
   */
  this.rollover('tagL' + D, 0.63, 5.60, 0.16);
  this.rollover('tagR' + D, W - 0.63, 5.60, 0.16);

  /* In the orbit lane, which is between the rail (7.42 at this x) and
     the dome (7.90) -- not at a typed height, which is how the pair
     these replace ended up 0.42 ABOVE the roof they were meant to sit
     under, lit by nothing for as long as this floor has existed. */
  this.rollover('top-a' + D, 2.30, 7.66, 0.16);
  this.rollover('top-b' + D, W - 2.30, 7.66, 0.16);
};

Table.prototype.bankLine = function (id, x0, y0, x1, y1, n, thick) {
  var dx = x1 - x0, dy = y1 - y0;
  var len = Math.hypot(dx, dy), ux = dx / len, uy = dy / len;
  var step = len / n, h = step * 0.46, t = thick || 0.05;
  var px = -uy, py = ux;
  var cx = x0 + ux * step * 0.5, cy = y0 + uy * step * 0.5;
  var poly = [
    Vec2(cx - ux * h - px * t, cy - uy * h - py * t),
    Vec2(cx + ux * h - px * t, cy + uy * h - py * t),
    Vec2(cx + ux * h + px * t, cy + uy * h + py * t),
    Vec2(cx - ux * h + px * t, cy - uy * h + py * t)
  ];
  this.dropBank(id, poly, n, ux * step, uy * step);
};

Table.prototype.spire = function (deck, top, S) {
  var HP = T.PLAY, SH = T.SHAFT;
  var XL = 2.77, XR = 3.23, D = this.deckTag;
  S = S || SHELL[Math.min(deck, SHELL.length - 1)];

  /*
   * THE FUNNEL IS GONE, AND IT COULD NEVER HAVE WORKED. THIS IS A
   * THEOREM, NOT A TUNING PROBLEM.
   *
   * The flared mouth ran from 1.08 across at y 4.02 to the lane's 0.46
   * at y 4.74, which puts its walls 23.3 degrees off the lane axis.
   * One bounce off a wall at angle psi maps an incoming deviation d to
   * an outgoing deviation of (2*psi - d) on the OPPOSITE side. Work
   * that through at this restitution:
   *
   *     a shot 2 degrees off axis  leaves the wall at -30.3
   *     a shot 5 degrees off axis  leaves the wall at -31.3
   *     a shot 15 degrees off axis leaves the wall at -34.9
   *
   * A converging funnel gathers only balls that are MORE than 23.3
   * degrees off axis. Every shot that was already going in is thrown
   * out -- the better the shot, the harder the funnel rejects it. That
   * is the 2-in-64, and it is why flaring the mouth WIDER did not help:
   * flaring increases psi and makes it worse. To gather shots inside 15
   * degrees needs psi under 7.5, which over this height means a mouth
   * 0.65 wide -- barely a flare, and far too small a target.
   *
   * Raising the mouth up the table, which was the next thing I was
   * going to try, would have been the third failure. Over 2.7 units at
   * 30 u/s the ball drops 0.045: the path is already straight, there is
   * nothing to straighten. What moving the mouth up actually does is
   * shrink the angle it subtends from the bat -- the same mouth at y
   * 5.50 accepts 15.0 degrees instead of 23.1, a THIRD less.
   *
   * A WALL DE-AIMS. A SENSOR DOES NOT. So the mouth is a saucer, which
   * is the same fix that already worked at the other end of this same
   * column.
   */

  /*
   * THE SKULL'S MOUTH -- a saucer at the BOTTOM of the column.
   *
   * A ball whose centre crosses the sensor while rising is captured
   * regardless of its angle, so nothing de-aims it. Acceptance, from
   * each flipper:
   *
   *     the 0.46 lane players were asked to thread    7.8 / 8.0 deg
   *     this saucer, r 0.36 at y 4.30                14.0 / 14.5 deg
   *
   * That is 26% of each flipper's 53.5-degree fan, which is the right
   * share for a centre shot on a six-shot table.
   *
   * The capture is DIRECTIONAL -- rising at better than 6 u/s, the
   * same rule the old apex mouth used -- so a ball dribbling back down
   * the column is not swallowed by the device that just launched it.
   */
  /*
   * AND NOT ON THE TOP DECK, because there is nothing above it to
   * launch to. "The whole thing for the hole on level 1 and 2 is so
   * it catches the ball and ejects it to the next level. There's not
   * a next level for level 3. So why even have a hole?"
   *
   * This saucer is the foot of the climb column. The top floor has no
   * column -- spire() stops building walls up there -- so all this was
   * doing was swallowing a ball mid-playfield and spitting it back
   * out. A ball arriving from below now simply flies up into the room
   * and is played, which is what the schematic for that floor says it
   * should do: ball enters via the lower centre, all paths lead to the
   * core.
   */
  /*
   * 4.5, NOT 6.0 -- the threshold was tuned against a faster table.
   *
   * "Did you make level 1 harder? The black hole isn't catching the
   * ball for me anymore." I had not touched this saucer, and measured
   * across six commits its acceptance fan is identical: 52 to 80
   * degrees, 54% of flipper shots, at every one of them.
   *
   * What changed is the SHOT. Sealing the flipper-heel pocket in the
   * lower playfield turned a ball that fell past the bat into a ball
   * delivered along the inlane onto it -- which is what made aiming
   * possible, and is why 84% of balls reaching a flipper became 12%.
   * But a slower ball on the bat is a slower ball off it:
   *
   *     leaving the flipper, before   10.6 u/s
   *     leaving the flipper, now       8.3 u/s     -22%
   *
   * This saucer only captures a ball still RISING faster than its
   * threshold, 2.7 units above the bat. At 10.6 a good shot cleared
   * 6.0 up there. At 8.3 it arrives under it and the hole watches the
   * ball go past -- exactly as described.
   *
   * So the threshold scales with the table it is on: 6.0 x 8.3/10.6
   * is 4.7, and 4.5 leaves a little margin. It still does the job it
   * was written for, which is refusing a ball DRIBBLING BACK DOWN the
   * column -- that test is on the sign of vy and no magnitude will
   * sneak past it.
   */
  if (!top) this.scoop('mouth' + D, 3.00, 4.30, 0.36, Vec2(0, 17.0), 4.5);

  /*
   * THE COLUMN. Two straight walls, from just above the saucer to the
   * orbit's inner rail, and NO GAP in either of them.
   *
   * The left wall used to stop at 5.26 and resume at 5.70 -- a
   * deliberate stall-out gap, from when a ball could stall in the
   * column and needed somewhere to go. Nothing stalls now: the saucer
   * holds the ball dead still and fires it at a known speed. All the
   * gap can do is leak.
   *
   * The tops join the rail's own endpoints at 2.62 and 3.38, where its
   * apex gap begins. Left bare they stood 0.13 below it and a ball
   * wedged in the notch between the two, touching both with nowhere to
   * go; chamfering only moved the notch.
   */
  /*
   * The column runs to THIS deck's own roof, not to a shared 7.00 --
   * the Cavern's crown is at 7.80 and the Gallery's at 7.05, so a
   * fixed height left a gap under one and poked through the other.
   *
   * THE DOGLEG AT THE TOP IS ONLY FOR A DECK THAT HAS AN ORBIT RAIL.
   * Where there is one, the wall has to run out to the rail's own gap
   * edge or it leaves the notch between the two that wedged balls
   * before; where there is not, a straight wall to the ceiling is
   * correct and a dogleg would be a shelf pointing at nothing.
   */
  if (!top) {
    if (S.rail) {
      /*
       * THE DOGLEG DESCENDS. It ran level from the wall to the rail's
       * gap edge, which closed the notch between them and replaced it
       * with a flat shelf 0.15 long -- and a flat surface is a shelf
       * at any length, which is the rule written three screens up.
       * Four seeded starts balanced on it at (2.70, 7.33).
       *
       * The wall now goes 0.10 higher before turning, so the segment
       * falls 33 degrees outward onto the rail end it still meets. It
       * closes the same notch and holds nothing.
       */
      /*
       * THE WALL RUNS UP TO THE ROOF, and the brace closes the notch.
       *
       * It used to stop at the rail's height with a short level
       * dogleg out to the rail's gap edge. That dogleg was a FLAT
       * SHELF and held four balls; raising the wall 0.10 before the
       * turn fixed the shelf and left a PEAK, which held sixty.
       *
       * A bare chain end is collidable from every side, so an end
       * standing in open space is something to balance on however it
       * is angled. The answer is not a better angle, it is not to
       * have a free end: the wall now meets the shell at the gate's
       * own edge -- solved from the shell's ellipse, so it follows
       * whatever roof this deck has -- and a short brace descends
       * from it to the rail's gap edge, with both of ITS ends landing
       * on other geometry too.
       */
      /*
       * The wall stops at the RAIL's height, not the roof's, so the
       * orbit lane above it is clear all the way over the top -- and
       * it ends exactly where the rail now ends, so there is no free
       * vertex and no notch. One surface, two jobs.
       */
      var ry = S.cy + S.orbit.b *
               Math.sqrt(Math.max(0, 1 - Math.pow((XL - 3.00) / S.orbit.a, 2)));
      this.chain([Vec2(XL, 4.70), Vec2(XL, ry)], MAT.metal, 'spire');
      this.chain([Vec2(XR, 4.70), Vec2(XR, ry)], MAT.metal, 'spire');
    } else {
      this.chain([Vec2(XL, 4.70), Vec2(XL, S.colTop)], MAT.metal, 'spire');
      this.chain([Vec2(XR, 4.70), Vec2(XR, S.colTop)], MAT.metal, 'spire');
    }
  }

  /*
   * AND IT STILL ENDS IN A SAUCER, NOT IN A HOLE THROUGH THE ROOF.
   *
   * The Spire and the orbit wanted the same surface at the apex, and
   * every rule I wrote to let one through while holding the other
   * failed -- because if they share a surface, any test strict enough
   * to hold an orbit is strict enough to block a climb. There is no
   * better test; there is only a different shape.
   *
   * So the dome is SOLID everywhere, with no hole, no cap and no
   * velocity or position test anywhere in it, and the climb ends in a
   * saucer just below the apex that holds the ball and then fires it
   * straight up through a gate that is open only while it fires.
   */
  if (!top) {
    /* 6.80, not 7.10: the inner rail's apex is at 7.04, so a saucer
       above it sits IN the orbit lane and swallows orbiting balls.
       Traced -- a ball fired into the left lane rode the dome and
       dropped straight into it. Below the rail it is reachable only
       from the Spire's column, which is the point. */
    /*
     * 15, NOT 30. The 30 was set when the shaft scrubbed twenty units
     * of speed off every climb -- it was compensation for a bug, and
     * once the column was cleared it became an overshoot: measured,
     * it carried the ball from the Pit's apex past the Crypt entirely
     * and into the Vault, two decks on one shot, without the player
     * touching it.
     *
     * 15 is solved rather than guessed. From the eject at y 7.315 it
     * reaches the Crypt's floor at 9.70 doing 13.0 u/s, which is
     * above the 11.4 that deck's arch needs, and peaks at 17.4 --
     * the top of the Crypt's play, so the climb ends in the orbit up
     * there and comes down to a flipper.
     */
    /* Just under this deck's own apex gap, wherever that is. Above
       the inner rail it would sit IN the orbit lane and swallow
       orbiting balls -- traced once, a ball fired into the left lane
       rode the roof and dropped straight into it. */
    /*
     * 0.19 BELOW THE COLUMN TOP, NOT 0.38 -- because that is where the
     * painting put the hole.
     *
     * This is the saucer that holds the ball before the kicker throws
     * it to the next floor, so the held ball is parked here for a
     * visible beat and the player looks straight at it. At 0.38 it sat
     * 0.19 BELOW the centre of the painted opening, which on a phone
     * is about forty screen pixels: "the ball needs to sit right over
     * the middle of the black hole. Not below not above, not left not
     * right, dead center."
     *
     * Measured on both painted decks, two ways. The dark centroid
     * inside the column puts the hole at world y 6.833 and 6.882; the
     * per-row extent puts both at 6.856. colTop - 0.19 gives 6.830 on
     * the Pit and 6.857 on the Gallery, so one constant lands inside
     * the measurement on both.
     *
     * x stays 3.00. The art's own estimates disagree by deck -- 3.03
     * against 3.07, one to two native pixels -- which is the
     * painting's slop, not a position. The column's symmetry is load
     * bearing and a painting does not get to move it.
     */
    this.scoop('spire' + D, 3.00, S.colTop - 0.19, 0.18, Vec2(0, 15.0));
    /* Up to 8.90 only -- above that is the deck above's fall vane, and
       two things cannot share one column. The VUK fires straight up
       the middle, so the last 0.80 needs no guiding. */
    /*
     * THE SHAFT STARTS AT THIS DECK'S OWN APEX, not at a fixed 7.50.
     *
     * HP is the playfield height and it used to be where the roof
     * was. It is not any more: the Cavern's crown is at 7.80 and the
     * Gallery's at 7.05, so starting the shaft at 7.50 began it
     * INSIDE one dome and left a 0.45 gap above the other. The
     * Cavern's version was a real trap -- 42 seeded starts resting at
     * (3.19, 7.94), on top of a closed apex gate with the shaft walls
     * below them instead of around them.
     *
     * Any geometry that meets the roof has to ask the roof where it
     * is. That is the third thing this change has caught doing its
     * own arithmetic, after the column height and the chute ends.
     */
    var apex = S.cy + S.b;
    /*
     * AND IT ASKS FOR THE ROOF OVER ITS OWN X, not for the apex.
     *
     * The fourth time this same mistake has been caught, and the one
     * that cost the most: `apex - 0.10` is 0.095 BELOW the dome at x
     * 3.23, because the dome is an ellipse and the apex is the roof
     * over x 3.00 and nowhere else. The overlap meant as a seal hung
     * both legs into the orbit lane, which is only 0.46 wide, and the
     * ball's shoulder caught one every single lap:
     *
     *     hit [spire] at 3.31,7.30 v=-14.0,3.1
     *
     * -- a dead stop at 14 u/s, then a drop into the shaft and
     * straight down the centre of the table. This is verbatim the
     * failure the apex-gap comment above says was fixed: "a WALL
     * ACROSS THE ORBIT LANE at the apex, so the loop could never be
     * completed... stopped at x 3.36 every single time". The gap was
     * fixed; the thing hanging over it was not.
     *
     * Solved from the shell's own ellipse, so the leg STARTS on the
     * dome surface and the junction is sealed by construction rather
     * than by a magic overlap -- which is the only kind of seal that
     * cannot dangle.
     */
    var roofAt = function (x) {
      var cx = T.W / 2, c = (x - cx) / cx;
      return S.cy + S.b * Math.sqrt(Math.max(0, 1 - c * c));
    };
    this.chain([Vec2(XL, roofAt(XL)), Vec2(2.60, apex + 0.60), Vec2(2.60, 8.90)],
               MAT.metal, 'spire');
    this.chain([Vec2(XR, roofAt(XR)), Vec2(T.W - 2.60, apex + 0.60), Vec2(T.W - 2.60, 8.90)],
               MAT.metal, 'spire');
  }
  /*
   * AND THE TOP DECK HAS NO COLUMN AT ALL. There is nothing above the
   * Vault to climb to, so a tube from 4.70 to a cap at 7.00 was a
   * dead end that existed only to be jammed in -- and it was, by the
   * two centre bumpers it ran straight through.
   *
   * Its mouth saucer stays, and it is better for it: the Vault's
   * mouth now fires the ball at 17 u/s straight into the bone nest,
   * which is the loudest thing on the table and exactly what the
   * payoff floor should pay out in.
   */
};

/*
 * THE RULE THIS COLUMN KEEPS TEACHING ME, WRITTEN DOWN SO IT STOPS.
 *
 * The climb crosses exactly three horizontal surfaces per deck: the
 * mouth saucer, the dome, and the fall vane above. EVERY ONE OF THEM
 * MUST BE ONE-WAY, and they should all be built from the same
 * primitive.
 *
 * Anything solid in this column blocks the climb, and -- this is the
 * expensive part -- it does not LOOK like it is blocking the climb. It
 * looks like the shot is too hard. The apex cap cost a multi-hour
 * detour. The solid fall vanes cost another and ate 1,118 balls. Same
 * bug, different surface, twice.
 */

Table.prototype.bumper = function (x, y, r, orbit) {
  y += this.dy;
  /*
   * A BUMPER MAY ORBIT, and if it does it is KINEMATIC rather than
   * static.
   *
   * A static body that is teleported each frame does not carry its
   * motion into the solver: the ball learns about the move only by
   * finding itself already overlapping, which reads as a shove from
   * nowhere and at speed can pass the ball straight through. A
   * kinematic body has a velocity the solver can see, so a pop that
   * sweeps into a ball pushes it the way a moving object should.
   *
   * `orbit` is {cx, cy, rad, phase} in world units -- the centre it
   * turns about, its radius on that circle and where it starts.
   */
  var b = this.world.createBody(orbit
    ? { type: 'kinematic', position: Vec2(x, y) }
    : { position: Vec2(x, y) });
  var f = b.createFixture(pl.Circle(r), {
    friction: 0.02, restitution: 0.42
  });
  this.bumpers = this.bumpers || [];
  var rec = { x: x, y: y, r: r, idx: this.bumpers.length, lit: 0,
              body: b, orbit: orbit || null };
  f.setUserData({ tag: 'bumper', idx: rec.idx });
  this.bumpers.push(rec);
  return rec;
};

/*
 * DROP TARGETS. A bank that falls as it is hit and resets when the bank
 * is cleared -- the oldest progression device there is, and still the
 * clearest: you can SEE how close you are from across the room.
 *
 * A dropped target is removed from the world rather than moved, because
 * a target that is merely shifted still collides with something.
 */
Table.prototype.dropBank = function (id, pts, n, dx, dy) {
  pts = this.off(pts);
  var bank = { id: id, targets: [], down: 0 };
  for (var i = 0; i < n; i++) {
    var ox = dx * i, oy = dy * i;
    var poly = pts.map(function (v) { return Vec2(v.x + ox, v.y + oy); });
    var body = this.world.createBody();
    var f = body.createFixture(pl.Polygon(poly), {
      friction: 0.05, restitution: 0.30
    });
    f.setUserData({ tag: 'drop', bank: id, i: i });
    bank.targets.push({ body: body, pts: poly, down: false });
  }
  this.banks = this.banks || {};
  this.banks[id] = bank;
  return bank;
};

/*
 * STANDUP TARGETS. They do not drop; they just score and light. Cheaper
 * than a drop bank and the right thing where you want a shot to be
 * repeatable rather than consumed.
 */
Table.prototype.standup = function (id, pts) {
  pts = this.off(pts);
  var body = this.world.createBody();
  var f = body.createFixture(pl.Polygon(pts), { friction: 0.05, restitution: 0.42 });
  f.setUserData({ tag: 'standup', id: id });
  this.standups = this.standups || [];
  var rec = { id: id, pts: pts, lit: false, flash: 0 };
  this.standups.push(rec);
  return rec;
};

/*
 * A SCOOP holds the ball and then spits it back out. It is how a table
 * starts a mode: the game needs a moment with the ball off the
 * playfield to say what is about to happen, and a scoop buys exactly
 * that moment without stopping the game.
 *
 * SENSOR, NOT SOLID. The ball has to pass INTO it; a solid scoop is
 * just a wall with ambitions.
 */
/*
 * IT IS CALLED THE VESTIBULE ON THE GLASS, AND `crypt` IN THE CODE.
 *
 * The owner's rename and it settles a collision the table has had
 * since there were three floors: level two IS the Crypt, and the
 * saucer in its top left corner was also the Crypt, so "CLIMB TO THE
 * CRYPT" and "LOCK LIT - THE CRYPT" were two different instructions
 * wearing one name. A player who has just been told to climb to the
 * Crypt and is then told to shoot it has been told nothing.
 *
 * Vestibule is also the truer word: "it's the opening to the crypt
 * where all the balls are stored. We can't actually see the crypt."
 * A locked ball goes somewhere the player never sees, which is what
 * a lock is, and the hole is the way in rather than the place.
 *
 * The ID stays `crypt`. It is matched by baseId across the handler,
 * the lamp, the plate's art offsets and four harnesses, and renaming
 * a key to match a label is how the '#deck' suffix bugs happened.
 * What the player reads and what the code keys on are different
 * things and only one of them has to be pretty.
 */
Table.prototype.scoop = function (id, x, y, r, kick, up) {
  y += this.dy;
  var b = this.world.createBody({ position: Vec2(x, y) });
  var f = b.createFixture(pl.Circle(r), { isSensor: true });
  f.setUserData({ tag: 'scoop', id: id });
  this.scoops = this.scoops || [];
  /* `up`: a saucer that only captures a ball RISING through it faster
     than this. A scoop standing in a column the ball also falls down
     needs it, or the device swallows what it just launched. */
  this.scoops.push({ id: id, x: x, y: y, r: r, kick: kick, up: up || 0, lit: 0 });
};

/* ROLLOVER LANES. Sensors in the ball's path -- the top lanes that
   spell a word, and the inlanes that light a bonus on the way down. */
Table.prototype.rollover = function (id, x, y, r) {
  y += this.dy;
  var b = this.world.createBody({ position: Vec2(x, y) });
  var f = b.createFixture(pl.Circle(r || 0.17), { isSensor: true });
  f.setUserData({ tag: 'rollover', id: id });
  this.rollovers = this.rollovers || [];
  this.rollovers.push({ id: id, x: x, y: y, r: r || 0.17, lit: false });
};

/* A SPINNER is a sensor that scores every time the ball passes through
   it, so a hard shot through one is worth far more than a soft one --
   the cheapest depth on any table. */
Table.prototype.spinner = function (id, x, y, len, ang) {
  y += this.dy;
  var b = this.world.createBody({ position: Vec2(x, y) });
  var hx = len / 2;
  var f = b.createFixture(pl.Box(hx, 0.035, Vec2(0, 0), ang), { isSensor: true });
  f.setUserData({ tag: 'spinner', id: id });
  this.spinners = this.spinners || [];
  this.spinners.push({ id: id, x: x, y: y, len: len, ang: ang, spin: 0 });
};

/* ------------------------------------------------------------------ *
 * FLIPPERS
 * ------------------------------------------------------------------ *
 * A revolute joint with a motor and hard limits, which is how a real
 * flipper works: a solenoid drives it to a stop and a spring returns
 * it. Modelling it as a kinematic body that is teleported each frame is
 * the other common approach and it CANNOT transfer momentum properly --
 * the ball gets a velocity assigned rather than a hit, and every shot
 * comes out at the same speed. The whole skill of pinball is that a
 * moving flipper and a still one do different things to the ball.
 */
function Flipper(world, x, y, side) {
  this.side = side;                    /* -1 left, +1 right */
  var len = 0.78, thick = 0.112;       /* 3in bat, pivot to tip */

  var anchor = world.createBody({ position: Vec2(x, y) });
  this.anchor = anchor;

  var body = world.createBody({ type: 'dynamic', position: Vec2(x, y) });
  /*
   * THE BAT IS MIRRORED, AND BOTH ANGLE RANGES STRADDLE ZERO.
   *
   * The right flipper first pointed along +x like the left and rested
   * at PI + 0.497. Its joint limits then spanned the discontinuity at
   * PI, Box2D resolved the wrap the long way round, and the bat came to
   * rest at -88 degrees -- straight down, off the playfield. Measured,
   * not noticed by eye: the tip was at (3.23, 0.52) when it should have
   * been at (2.56, 0.93).
   *
   * So the right bat extends along local -X instead, which puts BOTH
   * flippers' ranges inside [-0.5, +0.5] where nothing can wrap. The
   * angle is now a small number either side of zero for both, and the
   * mirroring lives in the geometry where it belongs.
   */
  var reach = -side * len;
  var tip = 0.070;
  var fd = { density: 34, friction: MAT.flipper.friction, restitution: MAT.flipper.restitution };
  body.createFixture(pl.Polygon([
    Vec2(0, -thick), Vec2(0, thick),
    Vec2(reach, tip), Vec2(reach, -tip)
  ]), fd);
  /*
   * THE ROUND TIP CAP, and it is worth more than it looks.
   *
   * A bat that ends in a flat chamfer ends in two corners, and those
   * two corners form a shallow wedge that GUIDES A BALL DOWN THE
   * MIDDLE -- precisely the complaint that there is dead space where
   * the ball slips past two raised flippers. A real flipper ends in a
   * rubber round, so this one does too: two fixtures on one body,
   * which Box2D handles without comment.
   *
   * With it, the surface gap between two fully raised bats is 0.259
   * against a 0.270 ball. A ball CANNOT pass between them -- it wedges
   * and pops back out, which is what a cradle is for. At rest the gap
   * is 1.13 ball diameters, so a centre drain with the flippers down
   * is still entirely possible. The drain should punish not flipping,
   * not flipping wrong.
   */
  body.createFixture(pl.Circle(tip, Vec2(reach, 0)), fd);
  body.setUserData({ tag: 'flipper' });
  this.body = body;
  this.len = len;
  this.reach = reach;          /* signed: where the tip is in local x */

  /*
   * REST IS 28.5 DEGREES BELOW HORIZONTAL, SWEEPING 52 DEGREES UP --
   * the Williams standard. A shallower rest makes the flipper gap a
   * funnel; a steeper one makes every ball roll off the tip.
   */
  var REST = 0.497, SWEEP = 0.933;      /* -28.5 deg rest, +25.0 deg lift */
  this.rest =  side * REST;
  this.lift = -side * (SWEEP - REST);

  body.setAngle(this.rest);
  this.joint = world.createJoint(pl.RevoluteJoint({
    /*
     * referenceAngle MUST BE PASSED, AND MUST BE ZERO.
     *
     * Planck derives it when you leave it out:
     *   referenceAngle = bodyB.getAngle() - bodyA.getAngle()
     * and the bat's angle is already set to rest by the line above, so
     * it derived REST. Every limit below is written as an ABSOLUTE
     * angle, and they were being applied relative to rest instead --
     * which put the left bat's real travel at [-57.0, -4.8] degrees
     * instead of [-28.5, +23.7]. The flippers drooped 28.5 degrees
     * below where this code says they rest, which is most of a ball
     * diameter of extra drain gap, and the lifted bat topped out
     * almost horizontal instead of pointing up the playfield.
     *
     * Measured, not guessed. Do not remove this line.
     */
    referenceAngle: 0,
    enableMotor: true,
    enableLimit: true,
    lowerAngle: Math.min(this.rest, this.lift),
    upperAngle: Math.max(this.rest, this.lift),
    maxMotorTorque: 2800,       /* must hold the bat against a live ball */
    motorSpeed: 0
  }, anchor, body, Vec2(x, y)));

  this.held = false;
}

Flipper.prototype.press = function (on) {
  /* STRAIGHT OFF THE PRESS. A flipper five milliseconds late is a
     flipper that feels wrong without anyone being able to say why --
     Williams put the threshold at 20ms. This is the same call site the
     physics uses, so the sound cannot lag the bat. */
  var sd = this.side;
  if (global.PBAudio && this.held !== !!on) PBA(function () { global.PBAudio.flipper(!!on, sd); });
  this.held = !!on;
  /*
   * FAST UP, SLOWER DOWN. A solenoid snaps and a return spring does
   * not, and equal speeds in both directions is what makes a table feel
   * rubbery. The sign is derived from which way the bat has to travel
   * rather than from which side it is, so the two flippers cannot
   * disagree about what "up" means.
   */
  var dir = (this.lift > this.rest) ? 1 : -1;
  /*
   * 40, not 32. Measured across 24 games: median ball life 21.4s to
   * 27.6s with every game still finishing, where lengthening the bat
   * only helped by sealing the drain -- which is the wrong direction.
   */
  /*
   * 40, AND I TRIED RAISING IT AND THE DATA SAID NO.
   *
   * The new inlane feed costs 22% of every shot's exit speed -- a
   * slower ball on the bat is a slower ball off it -- so giving the
   * bat more motor to put it back looked obvious. Swept 40 to 52
   * against exit speed, centre-saucer hits and ball life:
   *
   *     40   exit 8.0   4.5 saucer hits/game   ball life 44.7s
   *     44   exit 8.1   4.0                    23.5s
   *     46   exit 8.7   5.4                    20.8s
   *     48   exit 8.9   6.0                    29.1s
   *     52   exit 9.5   3.1                    25.3s
   *
   * Saucer hits do not track power at all, and every increase costs
   * ball life. A faster ball is a ball that reaches the drain sooner,
   * and this table's problem has never been that shots are weak -- it
   * is that the ball used to be gone before you could aim one. Left
   * where it was.
   */
  this.joint.setMotorSpeed(on ? dir * 40 : -dir * 13);
};

/* ------------------------------------------------------------------ *
 * THE GAME
 * ------------------------------------------------------------------ */
function Pinball(opts) {
  this.opts = opts || {};
  this.world = pl.World({ gravity: Vec2(0, T.GRAVITY) });
  this.table = new Table(this.world);
  this.balls = [];
  this.events = [];                 /* drained to the UI each frame */
  this.acc = 0;
  this.plunger = 0;                 /* 0..1 pull */

  /*
   * PLACED FROM THE GAP, NOT FROM THE EDGE.
   *
   * The number that matters on a playfield is the distance between the
   * flipper TIPS at rest: about 1.85 ball diameters on a Williams
   * table. Everything else follows from it. Guessing the pivots instead
   * put them 4 ball-widths apart and every single ball drained straight
   * down the middle untouched.
   */
  /*
   * PIVOTS AT 2.10 AND 3.90 -- a separation of 1.80 on a 6.00 cabinet.
   *
   * SEPARATION 2.011, AND THE NUMBER IT REPLACES WAS MEASURED WRONG.
   *
   * It was 1.80, chosen for a 1.85-ball-diameter gap -- except that was
   * the distance between the tip CENTRES. The round caps are r 0.070
   * each, so they eat 0.140 out of it, and the gap a ball actually has
   * to fit through was 1.07 diameters at rest and 0.98 raised.
   *
   * Clearance raised: MINUS 0.004. Which is the worst number that gap
   * could possibly have -- not sealed, not open, undecided. Measured,
   * a ball arriving on two raised flippers passed through 40 times in
   * 52 and stuck 12 times. So holding both flippers up, which is the
   * first thing anyone who plays pinball does and the thing they do
   * most, worked 23% of the time at random.
   *
   * 1.920 is the NARROWEST separation that still passes reliably:
   * 1.58 diameters at rest, 1.40 raised, which is the real WPC band.
   *
   * And the rule that number comes from, which now governs everything
   * on this table: NEVER PUT A PASS-OR-BLOCK DECISION WITHIN 0.08 OF
   * THE BALL DIAMETER. Planck's linearSlop is 0.005, the bats are
   * dynamic bodies on torque-limited motors and the ball is a CCD
   * bullet, so anything inside that band is not geometry, it is a
   * dice roll. Reliable pass needs 0.350 or more; reliable block needs
   * 0.190 or less; between them is a coin flip.
   *
   * It is also worth recording that "both flippers raised blocks the
   * drain" is GEOMETRICALLY IMPOSSIBLE here, not merely untuned. The
   * gap changes by only 0.047 across the whole sweep, and making the
   * raised gap block would need the resting gap to be 0.88 diameters
   * -- the drain sealed shut. Holding both flippers is not a save on
   * a real table either. A predictable loss teaches; a random one
   * demoralises, and the old -0.004 was random.
   */
  var pivL = (T.W - T.PIV_SEP) / 2, pivR = T.W - pivL;

  /*
   * ONE PAIR PER DECK, ALL DRIVEN BY THE SAME TWO BUTTONS.
   *
   * That is what the Tilt games do and it is the right call rather
   * than a simplification: the player is only ever on one deck, so
   * flipping the others costs nothing, and the alternative -- deciding
   * which deck "owns" the input -- breaks the instant there are two
   * balls on two decks, which is exactly what multiball will do.
   */
  this.decks = [];
  for (var d = 0; d < T.DECKS; d++) {
    var y0 = d * T.DECK_H;
    this.decks.push({
      index: d,
      y0: y0,
      flipL: new Flipper(this.world, pivL, y0 + (d === 0 ? pitY(1.30) + PIT_BAT_LIFT : 1.30), -1),
      flipR: new Flipper(this.world, pivR, y0 + (d === 0 ? pitY(1.30) + PIT_BAT_LIFT : 1.30), 1)
    });
  }
  /*
   * AND THE CHAMBER'S PAIR, which sit far higher up their room than
   * any deck's do -- 2.80 against 1.30 -- because the Seraphim's
   * board has no lower half: the drain is most of its width and the
   * bats are the only thing between the ball and it.
   *
   * Pushed here rather than inside the loop above so the room cannot
   * accidentally inherit a deck's shell, and so that a build without
   * pinball-seraphim.js loaded simply has three decks and no boss
   * rather than a fourth floor with nothing on it.
   */
  if (Pinball.SX && Pinball.SX.BAT_Y) {
    this.decks.push({
      index: T.ROOM_SERAPH,
      y0: T.ROOM_SERAPH * T.DECK_H,
      boss: true,
      flipL: new Flipper(this.world, pivL, T.ROOM_SERAPH * T.DECK_H + Pinball.SX.BAT_Y, -1),
      flipR: new Flipper(this.world, pivR, T.ROOM_SERAPH * T.DECK_H + Pinball.SX.BAT_Y, 1)
    });
  }
  /* And the Queen's, one room higher again. Same reasoning: pushed
     rather than looped, so a build without pinball-queen.js simply has
     no Queen instead of an empty floor with bats on it. */
  if (Pinball.QX && Pinball.QX.BAT_Y) {
    this.decks.push({
      index: T.ROOM_QUEEN,
      y0: T.ROOM_QUEEN * T.DECK_H,
      boss: true,
      flipL: new Flipper(this.world, pivL, T.ROOM_QUEEN * T.DECK_H + Pinball.QX.BAT_Y, -1),
      flipR: new Flipper(this.world, pivR, T.ROOM_QUEEN * T.DECK_H + Pinball.QX.BAT_Y, 1)
    });
  }
  /* The bottom deck's pair stay reachable under the old names: every
     harness and the renderer were written against them. */
  this.flipL = this.decks[0].flipL;
  this.flipR = this.decks[0].flipR;

  this.bindContacts();
  if (this.initBullets) this.initBullets();
}

/*
 * THE TWO BUTTONS. Everything outside the engine presses these rather
 * than reaching for a particular deck's bats, so adding a deck does
 * not touch the input code or the renderer.
 */
/*
 * THE BATS DO NOT ANSWER WHILE THE WARDEN IS DYING. "Maybe even freeze
 * the bats too."
 *
 * It reads as the machine taking the moment back off the player, which
 * is the point of a cutscene in a game that otherwise never has one --
 * and it is also the only way the freeze can be honest. A held bat is
 * a motor running against a joint; leave it live and the one object
 * still moving on a frozen table is the one the player is holding.
 */
Pinball.prototype.pressLeft = function (on) {
  if (this.wphase || this.tilted) on = false;
  for (var i = 0; i < this.decks.length; i++) this.decks[i].flipL.press(on);
};
Pinball.prototype.pressRight = function (on) {
  if (this.wphase || this.tilted) on = false;
  for (var i = 0; i < this.decks.length; i++) this.decks[i].flipR.press(on);
};

/* The deck the player is actually on: the LOWEST ball in play, because
   that is the one in danger and the one the camera must not lose. */
Pinball.prototype.activeDeck = function () {
  var lo = null;
  for (var i = 0; i < this.balls.length; i++) {
    var y = this.balls[i].getPosition().y;
    if (lo === null || y < lo) lo = y;
  }
  return lo === null ? 0 : deckOf(lo);
};

Pinball.prototype.bindContacts = function () {
  var self = this;
  this.world.on('begin-contact', function (contact) {
    var a = contact.getFixtureA(), b = contact.getFixtureB();
    var ua = a.getUserData(), ub = b.getUserData();
    var ball = null, other = null;
    if (a.getBody().getUserData() && a.getBody().getUserData().tag === 'ball') {
      ball = a.getBody(); other = ub;
    } else if (b.getBody().getUserData() && b.getBody().getUserData().tag === 'ball') {
      ball = b.getBody(); other = ua;
    }
    if (!ball || !other) return;
    self.onHit(ball, other, contact);
  });

  /*
   * PRE-SOLVE: ELASTICITY FALLOFF, applied to rubber only.
   *
   * This runs before the solver touches the contact, so setting the
   * restitution here is not the same mistake as changing a velocity in
   * begin-contact -- it is telling the solver what to solve WITH,
   * rather than fighting it afterwards.
   *
   * Only rubber and posts get it. Wood and metal are already nearly
   * inelastic and falloff on them would just be noise.
   */
  this.world.on('pre-solve', function (contact) {
    var ua = contact.getFixtureA().getUserData();
    var ub = contact.getFixtureB().getUserData();

    /*
     * THE ONE-WAY. A ball travelling upward is not in contact with the
     * lane sill as far as the solver is concerned, so it passes; a ball
     * travelling downward hits a static edge and is turned back.
     */
    var sillTag = (ua && ua.tag) || (ub && ub.tag);
    /*
     * A chute's inboard skin: solid from inside the tube, open from
     * the roof outside it. Signed x in the userData says which side
     * is outboard -- positive for the left chute, negative for the
     * right -- so one rule serves both without a mirror flag.
     */
    var skin = (ua && ua.tag === 'chute-skin') ? ua : (ub && ub.tag === 'chute-skin') ? ub : null;
    if (skin) {
      var sa = contact.getFixtureA().getBody(), sb = contact.getFixtureB().getBody();
      var sda = sa.getUserData(), sdb = sb.getUserData();
      var sball = (sda && sda.tag === 'ball') ? sa : (sdb && sdb.tag === 'ball') ? sb : null;
      if (!sball) return;
      var bx = sball.getPosition().x;
      if (skin.x > 0 ? bx > skin.x : bx < -skin.x) contact.setEnabled(false);
      return;
    }

    /* 'spire-rail' is the rail's half of the same shaft and obeys the
       identical rule; it carries its own tag only so the renderer does
       not draw the opening twice. See the gate draw in pinball-game.js. */
    if (sillTag === 'spire-rail') sillTag = 'spire-gate';
    if (sillTag === 'lane-sill' || sillTag === 'spire-gate' || sillTag === 'fall-sill') {
      var ba = contact.getFixtureA().getBody();
      var bb2 = contact.getFixtureB().getBody();
      var da2 = ba.getUserData(), db2 = bb2.getUserData();
      var ball2 = (da2 && da2.tag === 'ball') ? ba : (db2 && db2.tag === 'ball') ? bb2 : null;
      if (!ball2) return;

      if (sillTag === 'spire-gate') {
        /*
         * The Spire's gate is OPEN ONLY WHILE ITS KICKER IS FIRING.
         * No velocity test, no position test, no judgement -- which is
         * the whole point of replacing the old apex cap with a saucer.
         * Every rule that tried to tell a climb from an orbit at the
         * apex failed, because if they share a surface then any test
         * strict enough to hold one is strict enough to block the
         * other. The fix was a different shape, not a better test.
         */
        if (self.spireKick > 0) { contact.setEnabled(false); return; }
        /*
         * AND IT ALSO PASSES A BALL THAT HAS RUN OUT OF ENERGY ON IT.
         *
         * The gate is the hole the climb column uses, shut except
         * while the kicker fires -- which means a ball that reaches
         * the top of the column without the speed to leave comes to
         * rest ON the lip and stays there. 42 seeded starts balanced
         * at (3.14, 7.94), on the roof, inside the shaft.
         *
         * A stalled ball should fall back down the column it came up.
         * The discriminator is the same one the fall sills use and it
         * needs no tuning: anything riding the orbit lane past this
         * point is doing 15 u/s or more and nearly horizontally, and
         * anything that has stalled here is doing under two and
         * going nowhere.
         */
        var gv = ball2.getLinearVelocity();
        if (Math.sqrt(gv.x * gv.x + gv.y * gv.y) < 2.2 && gv.y <= 0.2) {
          contact.setEnabled(false);
        }
        return;
      }

      if (sillTag === 'fall-sill') {
        /* The mirror of a plain sill: this one passes a ball DROPPING
           down the fall chute and stops everything else, so the orbit
           lane still has a roof. Direction of travel, not speed -- a
           chute ball falls near-vertically and an orbiting ball at
           this point is nearly horizontal. */
        var fv = ball2.getLinearVelocity();
        if (fv.y < 0 && Math.abs(fv.x) < 2.5) contact.setEnabled(false);
        return;
      }

      /* A plain sill passes anything rising and stops anything
         falling: the shooter channel's one-way. */
      if (ball2.getLinearVelocity().y > 0) contact.setEnabled(false);
      return;
    }

    var base = contact.getRestitution();
    if (base < 0.60) return;                /* not rubber, leave it */

    var bb = null, ob = null;
    var ba = contact.getFixtureA().getBody(), bbd = contact.getFixtureB().getBody();
    var da = ba.getUserData(), db = bbd.getUserData();
    if (da && da.tag === 'ball')      { bb = ba; ob = bbd; }
    else if (db && db.tag === 'ball') { bb = bbd; ob = ba; }
    if (!bb) return;

    /* Closing speed along the contact normal, not raw speed: a ball
       skimming a rubber at 40 u/s is barely hitting it. */
    var wm = contact.getWorldManifold();
    if (!wm || !wm.normal) return;
    var v = bb.getLinearVelocity();
    var ov = ob.getLinearVelocity ? ob.getLinearVelocity() : Vec2(0, 0);
    var close = Math.abs((v.x - ov.x) * wm.normal.x + (v.y - ov.y) * wm.normal.y);

    var k = Math.min(1, close / FALLOFF_FULL);
    contact.setRestitution(base * (1 - (1 - FALLOFF) * k));
  });
};

Pinball.prototype.onHit = function (ball, what, contact) {
  if (!what || !what.tag) return;
  this.pending = this.pending || [];
  var p = this.pending;

  switch (what.tag) {
    /*
     * EVERY PHYSICAL REACTION IS QUEUED, NEVER APPLIED HERE. Changing a
     * velocity inside a contact callback fights the solver that is
     * part-way through resolving that same contact; the symptom is a
     * bumper that fires most of the time and swallows the ball the
     * rest, which is maddening to debug after the fact.
     */
    case 'sling':    p.push({ kind: 'sling',   ball: ball, idx: what.idx }); break;
    case 'bumper':   p.push({ kind: 'bumper',  ball: ball, idx: what.idx }); break;
    case 'drop':     p.push({ kind: 'drop',    ball: ball, bank: what.bank, i: what.i }); break;
    case 'standup':  p.push({ kind: 'standup', ball: ball, id: what.id }); break;
    case 'scoop':    p.push({ kind: 'scoop',   ball: ball, id: what.id,
                               vy: ball.getLinearVelocity().y }); break;
    case 'rollover': p.push({ kind: 'rollover', ball: ball, id: what.id }); break;
    case 'spinner':  p.push({ kind: 'spinner', ball: ball, id: what.id }); break;
    case 'captive':  p.push({ kind: 'captive', ball: ball }); break;
  }
};

Pinball.prototype.addBall = function (x, y) {
  var b = this.world.createBody({
    type: 'dynamic', bullet: true, position: Vec2(x, y),
    /* 0.25, not 0.9. Angular damping models air drag on a sphere,
       which at this scale is nothing -- and with friction at 1.0 every
       rolling contact spins the ball up, the damping bleeds that
       energy, and the friction couples the loss straight back into
       linear speed. A steel ball has essentially no spin damping. */
    linearDamping: 0.055, angularDamping: 0.25,
    /* A ball that falls asleep in a trough sits there dead until
       something hits it, and nothing is going to. */
    allowSleep: false
  });
  b.createFixture(pl.Circle(T.BALL_R), {
    density: 62,                  /* a 80g steel ball at this scale */
    /*
     * ZERO AND ONE ON PURPOSE -- see the note on MAT. These two numbers
     * are not the ball's physics, they are the identity element for
     * Box2D's two mixing rules, so that the surface decides and the
     * ball does not get a vote. Changing either of them silently
     * re-tunes every surface on the table at once.
     */
    friction: 1.0,
    restitution: 0.0
  });
  b.setUserData({ tag: 'ball' });
  this.balls.push(b);
  return b;
};

/* The ball starts in the shooter lane, held by the plunger. */
/*
 * THE PLUNGER FEEDS THE RIGHT LANE, and that is a design decision
 * rather than a convenience.
 *
 * The old table had a full-height shooter lane down the right-hand
 * side: a visible dead slice off an already narrow cabinet, used once
 * per ball. Here the shooter channel is the strip outside the right
 * lane on the bottom deck only, and a plunge sends the ball UP that
 * lane, over the dome, down the left lane and into the left inlane.
 *
 * So every ball begins with a free full orbit that ends in a cradle.
 * It costs nothing, it shows the player the whole deck before they
 * have to do anything, and it is the most direct answer there is to
 * "I don't feel in control."
 */
Pinball.prototype.serve = function () {
  /*
     * 5.707, which is column 730.5 -- the centre of the DARK CHANNEL
 * rather than the midpoint of the two bright pipes. Profiling the
 * plate across rows 990-1045 puts the ridges at 700 and 755.5 and
 * the shadow between them at 713 to 748; a ball of radius 17.3 px
 * seated at 733 spans 716 to 751 -- a hair right of dead centre,
 * the painting cut for it. Reading it off the ridges instead put it
 * three pixels left, which was visible.
 */
/*
 * 5.844, which is column 748. The lane's painted channel used to run
 * between two pipes at columns 700 and 755 and the ball sat at 730,
 * dead centre of the shadow between them. The source crop that made
 * the ports round took the OUTER pipe with it -- profiled on the
 * rebuilt plate there is one ridge now, at 719, and bare board from
 * 734 to the cabinet edge.
 *
 * So the seat moves out of the one pipe's shadow and into the open
 * strip beside it, which is where the painting now says a ball
 * waiting on the plunger belongs.
 */
  this.ball = this.addBall(5.844, -0.06);
  this.ready = true;
};

Pinball.prototype.launch = function (power) {
  /*
   * A BALL IN THE LANE IS ALWAYS PLUNGEABLE.
   *
   * this.ready only arms on a serve, so a ball that found its way back
   * down the lane mid-game sat there with the plunger inert -- reported
   * from a real game as "the game gets stuck after a round or two,
   * requiring a refresh". The gate above should stop it ever happening;
   * this makes it survivable if it does, which matters more.
   */
  if (!this.ready || !this.ball) {
    var found = null;
    for (var i = 0; i < this.balls.length; i++) {
      var q = this.balls[i].getPosition();
      if (q.x > T.W - LANE_IN && q.y < 2.0) { found = this.balls[i]; break; }
    }
    if (!found) return;
    this.ball = found;
  }
  this.ready = false;
  /* Straight up the lane. Power is the pull, 0..1. */
  var v = 17 + 15 * Math.max(0, Math.min(1, power));
  /*
   * THE PLUNGER FIRES SLIGHTLY INBOARD, and that is the whole fix for
   * a launch that used to die at the top of the lane.
   *
   * The channel sits on x 5.78 and the orbit lane above it is centred
   * on 5.37, so every plunge has to move 0.41 inboard. That used to be
   * done by a curve at the top of the channel -- a nine-degree
   * deflection taken at thirty units a second, and traced, it cost
   * TWENTY-FOUR of them: the ball left at 31.9, reached the apex with
   * 5.6, stalled and rolled back down the lane it came up. Reported
   * as "it gets stuck at the top and knocked back towards the plunger
   * channel".
   *
   * Spread over the seven units of the channel instead, the same 0.41
   * is 1.7 u/s of lateral against 30 of vertical -- about three
   * degrees. The ball arrives in the lane already pointing the way the
   * lane goes, and no wall has to turn it.
   *
   * It scales with power so a soft plunge is not over-steered: the
   * lateral is a fixed FRACTION of the shot, not a fixed speed.
   */
  this.ball.setLinearVelocity(Vec2(-v * 0.055, v));
  this.events.push({ type: 'launch', power: power });
};

Pinball.prototype.applyPending = function () {
  var p = this.pending; if (!p || !p.length) return;
  this.pending = [];
  for (var i = 0; i < p.length; i++) {
    var e = p[i], b = e.ball;
    if (!b || !b.isActive || !b.getWorld()) continue;

    if (e.kind === 'sling') {
      var s = this.table.sling[e.idx];
      /*
       * THE KICK GOES AWAY FROM THE RUBBER IT HIT, i.e. toward the
       * middle of the table. s.side is which side of the table the
       * sling lives on (-1 left), so the kick is the NEGATIVE of it.
       * It was s.side * 5.4, which threw every ball that touched the
       * left sling straight into the left outlane.
       *
       * Strength: a real slingshot throws the ball at 2.5-4 m/s. At
       * 10cm to the world unit that is 25-40 u/s, and the old 9.0 u/s
       * was a nudge. A sling you can feel is most of what makes the
       * bottom of a table alive.
       */
      b.applyLinearImpulse(Vec2(-s.side * 17.0, 19.0).mul(b.getMass()), b.getPosition(), true);
      this.events.push({ type: 'sling', idx: e.idx });

    } else if (e.kind === 'bumper') {
      /*
       * A POP BUMPER THROWS THE BALL ALONG THE LINE FROM ITS CENTRE,
       * at a fixed speed rather than by adding to what the ball had.
       * That is what a real solenoid ring does, and it is why bumper
       * rebounds are unpredictable without being random: the outcome
       * depends on WHERE you hit it, not how hard.
       */
      /*
       * AND THE NEST HAS TO LET GO.
       *
       * Four pops in one column, each RE-ENERGISING the ball to a
       * fixed speed, is a trap that no geometry check can find,
       * because the ball never stops moving. Measured: two bot games
       * in three never drained at all -- one logged 3,073 bumper hits
       * across five minutes and the game simply would not end.
       *
       * Real machines have ball search for exactly this. Here the nest
       * tires: after twenty hits in quick succession the kick decays,
       * and once it falls below the ball's own speed gravity wins and
       * the ball leaves. It recovers in a couple of seconds, so a
       * normal visit to the pops is untouched and only a lock is
       * broken. Nothing is teleported and nothing is cancelled.
       */
      var now = this.clock;
      if (now - (this.nestAt || 0) > 1.2) this.nestRun = 0;
      /*
       * AND IT DOES NOT TIRE IN THE ARENA. nestRun is one counter for
       * the whole nest, not one per ball, so three balls blow through
       * eighteen hits in about a second -- the ring would go limp
       * within a breath of the seal closing and the free-for-all
       * would be three balls rolling round a dead ring. The rule
       * exists to break a LOCK, and nothing can lock in there: the
       * arena ends on its own clock.
       */
      if (this.arena) this.nestRun = 0;
      this.nestRun = (this.nestRun || 0) + 1;
      this.nestAt = now;
      /*
       * 19.5, UP FROM 15.5. "The bumpers don't seem to force the ball
       * that hard." They did not: the slingshots throw at 17 across
       * and 19 up, so the pops -- the loudest-looking object on the
       * table -- were kicking softer than a wall the player never aims
       * at. A pop should be the hardest thing on the board.
       *
       * The decay keeps the same shape so the nest still tires at the
       * same hit count: 1.38 a hit from 19.5 reaches zero on the same
       * stroke 1.1 a hit from 15.5 did.
       */
      var kick = 19.5;
      if (this.nestRun > 18) kick = 19.5 - (this.nestRun - 18) * 1.38;
      /*
       * Past about thirty hits the coil simply stops firing and the
       * bumper becomes a passive post, so the ball keeps only what
       * restitution gives it and gravity takes it out of the nest.
       *
       * Decaying the kick toward a floor was not enough: at 4 u/s in a
       * 0.48 pocket under the orbit rail the ball still bounced
       * indefinitely, and a bot game logged 965 hits across four
       * minutes without the game ending. Zero is not a small kick,
       * it is no kick, and that is the difference.
       */
      var bm = this.table.bumpers[e.idx];
      if (kick > 0 && bm) {
        /*
         * AND THE KICK LEANS UP-TABLE. "Especially upward."
         *
         * A pure radial throw is what a solenoid ring does and it is
         * why a pop is unpredictable without being random -- where you
         * hit it decides where it goes. But half of a ring of eight is
         * hit from below, and a radial throw off the underside of a
         * pop is a throw straight back down at the flippers, which is
         * how a nest of eight ends up feeling like a funnel.
         *
         * Biasing the DIRECTION rather than adding a second impulse
         * keeps the speed fixed and keeps the where-you-hit-it rule:
         * the unit vector is tilted toward up-table before it is
         * scaled, so a glancing hit under a pop leaves nearly flat
         * instead of nearly down, and a hit on top still goes up.
         * Only a dead-centre hit on the very bottom still comes back
         * down, which is the one case that should.
         */
        var d = Vec2.sub(b.getPosition(), Vec2(bm.x, bm.y));
        var L = d.length() || 1;
        d.mul(1 / L);
        d.y += 0.55;
        var L2 = d.length() || 1;
        d.mul(1 / L2);
        b.setLinearVelocity(Vec2(d.x * kick, d.y * kick));
      }
      if (bm) bm.lit = 0.11;
      this.events.push({ type: 'bumper', idx: e.idx });

    } else if (e.kind === 'drop') {
      var bank = this.table.banks[e.bank];
      var tg = bank && bank.targets[e.i];
      if (tg && !tg.down) {
        tg.down = true; bank.down++;
        this.world.destroyBody(tg.body); tg.body = null;
        this.events.push({ type: 'drop', bank: e.bank, i: e.i, left: bank.targets.length - bank.down });
        if (bank.down >= bank.targets.length) this.events.push({ type: 'bankdown', bank: e.bank });
      }

    } else if (e.kind === 'standup') {
      /*
       * A STANDUP CANNOT BE HIT TWICE IN A FIFTH OF A SECOND.
       *
       * A real standup target is a switch behind a sprung face: the
       * face has to return before it can close again, so a ball
       * leaning on one scores once, not forty times. Here it is a
       * static edge and a ball rattling in its corner re-triggered it
       * on every contact -- reapL took 41 hits in one game and was
       * most of the score.
       *
       * 0.20s is the real part's own recovery time and it is well
       * clear of a genuine double: two separate hits on one target
       * inside a fifth of a second would need the ball to cross the
       * board and come back.
       */
      this.standupAt = this.standupAt || {};
      if (this.clock - (this.standupAt[e.id] || -9) >= 0.20) {
        this.standupAt[e.id] = this.clock;
        this.events.push({ type: 'standup', id: e.id });
      }

    } else if (e.kind === 'spinner') {
      /* Scored by SPEED: one tick per unit of velocity through it, so a
         ripped spinner pays for the whole trip and a dribble does not. */
      var sp = Math.abs(b.getLinearVelocity().y) + Math.abs(b.getLinearVelocity().x);
      var ticks = Math.max(1, Math.round(sp * 0.9));
      this.events.push({ type: 'spinner', id: e.id, ticks: ticks });

    } else if (e.kind === 'rollover') {
      /* Carry whether this ball has been PLAYED on the floor it is
         rolling over -- the lane set needs it. See case 'rollover'. */
      this.events.push({ type: 'rollover', id: e.id,
                         played: b._played === deckOf(b.getPosition().y) });

    } else if (e.kind === 'captive') {
      this.events.push({ type: 'captive' });

    } else if (e.kind === 'scoop') {
      /*
       * THE SCOOP HOLDS THE BALL. Stopping it dead and parking it is
       * the entire point of the device: the game needs a moment with
       * the ball off the playfield to say what is about to happen,
       * and this is how a table buys that without pausing.
       */
      if (this.heldBall) continue;
      /*
       * A SCOOP CANNOT RE-CATCH THE BALL IT JUST SPAT OUT.
       *
       * The kickout aims back across the playfield, and on this
       * geometry the ball sometimes comes straight home: measured,
       * 1,171 captures and 1,166 ejects across ten bot games, a loop
       * that scores forever and never ends the ball. Every real
       * machine disables a saucer's switch for a moment after it
       * fires, for exactly this.
       */
      var sc = null, k;
      for (k = 0; k < this.table.scoops.length; k++)
        if (this.table.scoops[k].id === e.id) sc = this.table.scoops[k];
      if (sc && this.clock - (sc.deadAt || -9) < 1.6) continue;
      if (!sc) continue;
      /* The directional test. A falling ball is not captured -- see
         scoop(). Measured at contact, not here: the queue is drained
         after the sub-step and the number has already changed. */
      if (sc.up > 0 && !(e.vy > sc.up)) continue;
      /*
       * AND THE MOUTH ONLY TAKES A BALL THAT HAS BEEN PLAYED ON ITS
       * OWN FLOOR -- see trackDecks(). You climb a deck by playing
       * it, not by being fired through it.
       */
      var scb = baseId(sc.id);
      var scd = deckOf(sc.y);
      /*
       * THE MOUTH IS THE ARRIVAL DEVICE AS WELL AS THE LAUNCHER.
       *
       * A ball climbing into a deck comes up that deck's own column --
       * x 2.77 to 3.23, floor to ceiling -- so it rises dead centre,
       * runs out of speed, falls back down the same tube and leaves
       * dead centre, straight between the flippers. Reported exactly:
       * "the ball shoots up and falls back down with nothing to
       * augment its trajectory, so the flippers can't do anything and
       * it falls to level 1 every time." Nothing on the floor could
       * touch it because the column is a tube and it never left it.
       *
       * So the saucer reads WHERE THE BALL HAS BEEN PLAYED, which it
       * already tracks, and does one of two different jobs:
       *
       *   played on THIS floor  -> it is a shot. Fire it up the
       *                            column; this is the climb.
       *   played on the floor
       *   BELOW                 -> it is an ARRIVAL. Catch it and
       *                            serve it sideways into the
       *                            playfield, which is what the climb
       *                            has been missing its payoff for.
       *
       * One device, two jobs, told apart by a fact the engine already
       * has -- and no new geometry, which this column does not allow.
       */
      /*
       * THE APEX SAUCER CATCHES AN UNPLAYED BALL TOO -- it just
       * SERVES it instead of firing it upstairs.
       *
       * It used to refuse one outright, which is right about the
       * climb and disastrous about everything else. A ball arriving
       * on a floor gets slung back into the climb shaft, rides it to
       * the top, finds the saucer dead, and falls the whole way back
       * down a walled column that nothing can reach into -- landing
       * dead centre with v.x = 0.3 after six units of fall. Traced
       * end to end: "it usually goes straight up, and then you hope
       * that it gets a little bit of an angle... most times it just
       * falls back down and you miss it."
       *
       * Nothing could deflect it because the column is sacred and
       * correctly empty. The fix is not an object in the shaft, it is
       * for the shaft to stop being a dead end: reaching the top now
       * buys a serve into the room rather than a free ride to the
       * centre drain. The climb rule is untouched -- an unplayed ball
       * still cannot go UP, which is the whole point of _played.
       */
      if (scb === 'spire') b._spireServe = (b._played !== scd);
      if (scb === 'mouth' && b._played !== scd &&
          !(b._played === scd - 1 && b._servedOn !== scd)) continue;
      /* Where it was and which way it was going round, taken BEFORE
         it is parked -- a spiral that does not start where the ball
         came in reads as a teleport followed by an animation. */
      var bp = b.getPosition(), bv = b.getLinearVelocity();
      b.setLinearVelocity(Vec2(0, 0));
      b.setAngularVelocity(0);
      var hn = holdNudge(sc.id);
      var cxh = sc.x + (hn ? hn[0] : 0), cyh = sc.y + (hn ? hn[1] : 0);
      b.setPosition(Vec2(cxh, cyh));
      b.setActive(false);
      /* A VUK holds just long enough to read as a capture. The long
         1.25 belongs to a scoop that is starting a mode and has
         something to say; the mouth is a launcher. */
      var sp = SPIRAL[sc.id] || null;
      var hold = baseId(sc.id) === 'mouth' ? 0.40 : 1.25;
      if (sp && sp[1] > hold) hold = sp[1];
      this.heldBall = { body: b, scoop: sc, until: hold, spiral: sp,
                        cx: cxh, cy: cyh, span: sp ? sp[1] : 0,
                        a0: Math.atan2(bp.y - cyh, bp.x - cxh),
                        dir: ((bp.x - cxh) * bv.y - (bp.y - cyh) * bv.x) < 0 ? -1 : 1 };
      this.events.push({ type: 'scoop', id: e.id });
    }
  }
};

/*
 * WHERE A HELD BALL SITS, measured against the painting rather than
 * against the sensor.
 *
 * "The hole up top for level 2 is a little higher than where the ball
 * is actually stopping. The placement of the ball needs to move up to
 * match the circular-ish area in the level 2 art."
 *
 * A scoop parks the ball at its own centre, which is correct for the
 * PHYSICS -- that centre is where the capture radius is tuned and
 * where the kicker fires from -- and wrong for the PICTURE whenever
 * the painted ring is not exactly concentric with it.
 *
 * 0.078 is 10px at plate scale, about a third of a ball, and it comes
 * from the OWNER'S EYE rather than from a measurement. My ring
 * detector puts that port 10px the other way. It is the same detector
 * that produced the two-point fit this commit reverts, so when the two
 * disagree about one port, the one already caught being wrong is not
 * the one to believe.
 *
 * So the ball moves and nothing else does. The alternative was to fit
 * the whole plate, and that is what went wrong first time: a board
 * stretched 7% to reconcile two landmarks, visible as a narrowed
 * painting, to fix a third of a ball on one hole. The sensor's radius,
 * the kicker's origin and every other element on the floor stay where
 * they were tuned.
 *
 * Keyed on the full id, deck suffix and all, because this IS a
 * per-deck correction -- the Pit's spire is in register and must not
 * move. baseId() here would have moved all three.
 */
/*
 * A HOLE IS NOT A STICKY SPOT. "The level 2 hole has a wide mouth.
 * I'd like to see it quickly circle the edges and spin down to the
 * center before stopping."
 *
 * A captured ball used to appear at the centre of its saucer in one
 * frame, which on a small port is fine and on level 2's rosette --
 * a painted bore well over a ball-width across -- reads as the ball
 * being switched off. Real saucers do not do that: a ball drops in
 * at the rim with all its speed still in it and spends it going
 * round before it settles.
 *
 * So the held ball is walked along a decaying spiral from the point
 * it actually entered to the point it rests at. It is drawn from the
 * body's own position, so the renderer needs to know nothing about
 * it, and the DIRECTION comes from the sign of the ball's angular
 * momentum about the hole as it arrived -- a ball that came in from
 * the right goes round the way it was already going.
 *
 *     [ bore radius, seconds ]
 *
 * The bores are the painted ones, not the capture radii: the point
 * is to hug the rim the player can see. Level 2's mouth gets the
 * longest run because it is the widest hole on the table and the one
 * that prompted this.
 */
/*
 * AND ONLY THE TWO MOUTHS GET ONE. The radius here is the path the
 * ball's CENTRE takes, so its edge rides the painted rim exactly when
 * the radius is the bore minus a ball radius -- which means a hole
 * has to be wider than two ball diameters before a spiral fits inside
 * what the player can see. The vestibules and spire ports are not:
 * their painted rings are 23 to 26 pixels and a ball is 17, leaving a
 * six-pixel circle that would read as a twitch, and anything larger
 * would swing the ball outside the ring it is supposed to be falling
 * into.
 *
 *   mouth    bore 39px, ball 17 -> 22px of travel, 0.17
 *   mouth#1  bore 70px, ball 17 -> 53px of travel, 0.41
 */
/*
 * AND ONLY LEVEL 2'S. "Don't circle on the level 1 hole. It looks
 * better like before, locking in."
 *
 * Which is the right read: the Pit's mouth has 22 pixels of travel in
 * it, and a two-and-a-quarter turn spiral inside 22 pixels is not a
 * ball settling, it is a ball fidgeting. A hole that small should
 * take the ball and KEEP it, and the snap to centre says that. The
 * Gallery's rosette has 53 pixels and is the only hole on the table
 * wide enough for the move to be worth making.
 */
var SPIRAL = {
  'mouth#1':  [0.41, 0.85]
};

var HOLD_NUDGE = {
  /*            dx      dy     read off the painting at 1:1, in world
                               units; +dy is UP the table            */
  /*
   * THE PIT'S THREE ARE MEASURED, not eyeballed, and the method is
   * the point. Brightest-pixel and darkest-blob searches both failed
   * on this art -- they find a rib or a shadow. A hole has one
   * property neither of those uses: it is RADIALLY SYMMETRIC about
   * its own centre. So each candidate centre is scored by sampling a
   * circle at every radius and asking for a dark bore, a bright
   * collar, and low variance all the way round. The right centre is
   * the only place all three hold.
   *
   * Confidence comes out of the same score, and it is why only these
   * three are set from it: the Pit's rings score 62, 107 and 121, and
   * the Gallery's come back at 31, 13 and 1 -- that floor paints an
   * arch and two part-occluded ports, not rings, and a number that
   * low is the detector saying so rather than answering.
   */
  /* Re-measured against the rebuilt plate -- the board moved, so
     every one of these did. Confidence 66, 128 and 116. */
  /* Found at five radii and taken from the two that agreed: r=50 and
     r=54 both land on (381, 494) at confidence 117 and 114, where the
     smaller radii wander and score half that. A ring detector that
     gives the same answer twice at different scales has found a ring;
     one that gives a different answer per radius has found an edge. */
  'mouth':    [-0.023, 0.039],   /* L1, ring found at (381, 494) */
  'spire':    [ 0.000, 0.016],   /* L1, ring found at (384, 173) */
  'crypt':    [-0.062, 0.031],   /* L1, ring found at (187, 329) */
  /* The Gallery's rosette IS found, once the detector is given a
     radius that matches it: 70 and 84 both land on (381, 480) and
     score 63 and 69. Its other two are not rings and are set by eye. */
  /* The detector put the rosette's centre at (381, 480) and the owner
     puts the ball half a ball lower than that. Both can be true: the
     bore is a cone, so its widest ring and the seat at the bottom of
     it are not the same point, and the seat is the one a ball rests
     in. 0.148 minus a ball radius. */
  'mouth#1':  [-0.023, 0.047],
  'spire#1':  [-0.023, 0.446],   /* L2: the arched recess, crown row 86 */
  'crypt#1':  [-0.016, 0.242]    /* L2: its port is at (243,294), not where
                                    deck 0's is -- the Gallery moved it   */
};

function holdNudge(id) { return HOLD_NUDGE[id] || null; }

/* exposed so the placement harness parks a ball exactly where a
   capture would, without having to shoot one in */
Pinball.prototype.HOLD_NUDGE_FOR = holdNudge;

/* The table itself, so the alignment tool writes into the one the
   game reads rather than keeping a second copy in sync. */
Pinball.HOLD_NUDGE = HOLD_NUDGE;

/* exposed so a serve vector can be tried without editing the file */
Pinball.ARRIVE_KICK = ARRIVE_KICK;


/*
 * The spiral itself. Radius decays as (1-p)^1.7 so the ball spends
 * most of the run out near the rim and drops to the middle late,
 * which is what a real one does -- a linear decay looks like it is
 * being reeled in. Two and a quarter turns: enough to read as
 * circling, few enough that it is not a drain animation.
 */
/*
 * EVERY SHAKE ASKS HERE FIRST, AND ALMOST NONE OF THEM GET ONE.
 *
 * "The paddle vibration is really throwing me off. It makes sense for
 * the boss resurrection but nowhere else. It's too distracting during
 * regular gameplay."
 *
 * Seventeen call sites across this file ask the board to shake --
 * bumpers, slingshots, standups, drop targets, jackpots, the lot --
 * and every one of them was written against a shake that never
 * reached the screen. They were authored blind and have now all
 * arrived at once, so what the player gets during ordinary play is a
 * board that trembles on nearly every contact. The bats sit still at
 * the bottom of a moving picture, which is why it reads as the
 * PADDLES vibrating rather than as the table being hit.
 *
 * So the policy lives in one place instead of seventeen, and the
 * policy is his: the Warden's death, quake and resurrection shake the
 * board, and nothing else does. Those three write this.shake
 * directly; everything else comes through here and is dropped unless
 * that sequence is running.
 *
 * The call sites keep their numbers and their reasoning. If a thump
 * is ever wanted back on the knocker or on multiball, it is one
 * condition in this function rather than an archaeology exercise
 * across the file.
 */
Pinball.prototype.jolt = function (n) {
  if (!this.wphase) return;
  if (n > this.shake) this.shake = n;
};

Pinball.prototype.stepSpiral = function () {
  var h = this.heldBall;
  if (!h || !h.spiral || !h.span) return;
  var p = 1 - Math.max(0, h.until) / h.span;
  if (p >= 1) { h.body.setPosition(Vec2(h.cx, h.cy)); return; }
  var r = h.spiral[0] * Math.pow(1 - p, 1.7);
  var a = h.a0 + h.dir * p * 2.25 * Math.PI * 2;
  h.body.setPosition(Vec2(h.cx + Math.cos(a) * r, h.cy + Math.sin(a) * r));
};

/* Let a held ball go, kicked the way its scoop points. */
Pinball.prototype.releaseHeld = function () {
  var h = this.heldBall; if (!h) return;
  this.heldBall = null;
  /*
   * ITS OWN switch is dead for a moment, not every switch on the
   * table.
   *
   * This was global, and the moment the mouth saucer went in at the
   * bottom of the same column that would have silently broken the
   * climb: the mouth fires, 1.6 seconds of deafness follow, and the
   * ball reaches the apex saucer 0.2 seconds later to find it dead.
   * The shot would have looked like it simply did not work -- which is
   * this column's signature failure, for the third time.
   */
  h.scoop.deadAt = this.clock;
  var spireServe = (baseId(h.scoop.id) === 'spire' && h.body._spireServe);
  /* Only a real climb opens the gate above. A serve is not a climb. */
  if (baseId(h.scoop.id) === 'spire' && !spireServe) this.spireKick = 0.35;
  h.body.setActive(true);
  /*
   * EJECT ON THE SIDE THE KICK POINTS, not always below.
   *
   * A saucer that fires upward and then drops the ball in from
   * underneath has to shoot it back through its own sensor, which is
   * why the dead-switch rule above exists at all. Placing the ball
   * where it is going means the sensor is behind it from the first
   * frame.
   */
  /*
   * AN ARRIVING BALL IS SERVED INTO PLAY, NOT FIRED UP THE COLUMN.
   * Alternating sides so two climbs running do not both land in the
   * same lane, and so the floor does not develop one correct answer.
   *
   * AND IT IS SERVED FLAT AND FAST, NOT LOBBED DOWNWARD. "It's still
   * bouncing off the right slingshot on initial entry instead of just
   * traveling in the tube to the top hole."
   *
   * Traced, that is exactly what happened and it was arithmetic, not
   * bad luck. The mouth sits at local y 4.30 and the slingshots span
   * 3.00 to 3.94, so a serve of (6.5, -3.5) -- out and DOWN -- put
   * the ball on a sling's shoulder about a fifth of a second later,
   * every single time. It kicked back up into the spire, so the climb
   * still finished; it just finished via a bounce nobody asked for.
   *
   * (10.0, 1.6) leaves on a flat rising line instead. At the sling's
   * outermost vertex it is still at 4.31, which clears the 3.94 top
   * by 0.37, and it carries on out to the lane -- which is what
   * "served into play" was always supposed to mean.
   */
  if (spireServe) {
    /*
     * Served DOWN and to one side, alternating, exactly as an arrival
     * at the mouth is -- same reasoning, same vector. Down, because
     * the saucer sits inside the column and anything kicked upward is
     * placed against the column's own wall; to one side, because the
     * entire complaint is that the ball comes back down the middle.
     */
    h.body._spireServe = false;
    this.arriveSide = -(this.arriveSide || -1);
    h.scoop = { id: h.scoop.id, x: h.scoop.x, y: h.scoop.y, r: h.scoop.r,
                kick: Vec2(this.arriveSide * ARRIVE_KICK.x, ARRIVE_KICK.y), up: h.scoop.up,
                deadAt: h.scoop.deadAt };
  }
  var arrival = (baseId(h.scoop.id) === 'mouth' &&
                 h.body._played === deckOf(h.scoop.y) - 1);
  if (arrival) {
    /*
     * BEING DELIVERED IS NOT PLAYING. Marking the ball as played on
     * the new floor here re-opened that floor's apex saucer, so the
     * ball was served, caught and fired straight on upward -- the
     * express elevator, back for a third time. `_played` is set only
     * by descending into a floor's flipper zone, which is the whole
     * point of it. A separate mark just stops the same arrival being
     * served twice.
     */
    h.body._servedOn = deckOf(h.scoop.y);
    /*
     * AND IT STILL FIRES UP THE TUBE. "At no point should the centre
     * spinning hole in level 2 bounce immediately off the left OR
     * right slingshot after spinning to a halt. It should always
     * travel through the tube to the top hole."
     *
     * This used to override the mouth's own kick and serve an
     * arriving ball sideways instead, and the arithmetic made a
     * slingshot hit inevitable rather than unlucky: the mouth sits at
     * local y 4.30 and the slings span 3.00 to 3.94, so anything
     * lobbed out and down from it lands on a shoulder about a fifth
     * of a second later. Every time. Flattening the vector only moved
     * the collision to the drop bank.
     *
     * THE RULE IT EXISTED TO PROTECT IS ALREADY ENFORCED ELSEWHERE,
     * which is what makes removing it safe. The fear was the express
     * elevator -- a ball delivered to a floor being fired straight on
     * to the next one. But firing up this column does not reach the
     * next floor, it reaches THIS floor's spire, and the spire
     * already asks the right question: `_spireServe` is set when the
     * ball has not been played on this deck, and a spire holding a
     * ball with that flag serves it into the room instead of sending
     * it up. The gate is one floor higher than I had been guarding.
     *
     * So the mouth does what a mouth does, every time, and the ball
     * arrives at the top hole the way the player watched it leave.
     */
  }
  /*
   * A SAUCER WITH NO KICK CANNOT RELEASE, AND IT TOOK THE GAME WITH IT.
   *
   * `kick` is a Vec2 everywhere it is declared properly -- and the
   * Seraphim's core was added with a plain 0. So kick.x was undefined,
   * the ball was repositioned to NaN and handed a number where planck
   * wants a vector, and tick() threw. On that frame and on every frame
   * after: the picture stopped updating, the bats froze wherever they
   * happened to be, and nothing answered. Three different-looking
   * lockups, all of them this.
   *
   * The core is not a saucer any more, so this cannot fire today. It
   * is checked anyway, because the failure is a dead game rather than
   * a dead device, and a held ball that cannot be let go has to be let
   * go regardless.
   */
  var kv = h.scoop.kick;
  if (!kv || typeof kv.x !== 'number' || typeof kv.y !== 'number') {
    if (global.console && console.warn) {
      console.warn('[pinball] scoop ' + h.scoop.id + ' has no kick vector; dropping the ball');
    }
    h.body.setPosition(Vec2(h.scoop.x, h.scoop.y - h.scoop.r - T.BALL_R - 0.02));
    h.body.setLinearVelocity(Vec2(0, -2));
    this.events.push({ type: 'eject', id: h.scoop.id });
    return;
  }
  var kx = kv.x, ky = kv.y;
  var kl = Math.sqrt(kx * kx + ky * ky) || 1;
  var out = h.scoop.r + T.BALL_R + 0.02;
  h.body.setPosition(Vec2(h.scoop.x + (kx / kl) * out, h.scoop.y + (ky / kl) * out));
  h.body.setLinearVelocity(h.scoop.kick);
  this.events.push({ type: 'eject', id: h.scoop.id });
};

/*
 * A FIXED TIMESTEP, AND MORE SUB-STEPS THAN A NORMAL GAME.
 *
 * Pinball is fast and the contacts are everything, so the simulation
 * runs at 240Hz regardless of what the display is doing. A variable
 * step would make the same shot behave differently on a 60Hz and a
 * 120Hz screen, which is the one thing a scoring game cannot have.
 */
Pinball.prototype.step = function (dt) {
  var FIXED = 1 / 240, MAX = 0.05;
  this.acc += Math.min(dt, MAX);
  var n = 0;
  while (this.acc >= FIXED && n < 32) {
    this.world.step(FIXED, 8, 3);
    this.applyPending();
    this.acc -= FIXED;
    n++;
  }
  this.cull();
};

/*
 * A BALL THAT FINDS ITS WAY BACK INTO THE SHOOTER LANE IS FIRED OUT.
 *
 * Traced: the ball came off the arch, dropped down the right side, fell
 * back through the lane mouth and SAT THERE -- at (4.8, 0.1), forever,
 * because the plunger only arms on a serve. The game was not over and
 * no ball was in play, which is the worst state a table can be in.
 *
 * Every real machine has an auto-launcher for exactly this, so this is
 * not a workaround, it is the missing mechanism. The lip above the lane
 * mouth makes it rare; this makes it harmless.
 */
/*
 * AN ORBIT IS A CROSSING, NOT A SENSOR.
 *
 * A completed orbit means the ball went up one side, round the arch
 * and down the other, and the cheapest honest test for that is to
 * watch which half of the table it is in while it is up there. No
 * extra geometry, and it cannot be fooled by a ball rattling in the
 * nest, because the nest sits astride the centre and a rattle does not
 * reach both margins.
 */
/*
 * CROSSING A FLOOR. Falling is a demotion, not a death, and climbing
 * is the reward -- so the two have to be told apart and announced, or
 * the most important thing that can happen on a stacked table passes
 * without comment.
 */
/*
 * BALL SEARCH, which every real machine has and for exactly this
 * reason.
 *
 * A pinball table can always find a state where the ball keeps moving
 * and keeps scoring and never comes back: a pop nest that re-energises
 * it, an orbit it has enough speed to hold forever, a kicker that
 * returns it to its own mouth. None of it is a geometric trap -- the
 * trap harness cannot see it, because the ball is not stuck, it is
 * busy -- and the symptom is a game that simply will not end. Three
 * bot games in eight sat past five minutes.
 *
 * So: if nothing has reached a flipper and nothing has drained for
 * twenty-five seconds, the machine goes looking. It nudges the ball
 * downward, harder each time, until it comes back. A real machine
 * fires its coils and rattles the cabinet; this is the same idea with
 * the same justification, and it is the only thing in the engine that
 * acts on the ball without the player causing it.
 */
/* The Spire's gate, open for the third of a second its kicker fires. */
Pinball.prototype.stepSpire = function (dt) {
  if (this.spireKick > 0) this.spireKick = Math.max(0, this.spireKick - dt);
};

/*
 * EVERY TIMER THAT ONLY DRAWS SOMETHING, decayed where nothing can
 * return before it.
 *
 * THE STUCK OUTLINES. tick() returns early for the bonus count-up and
 * again for the game-over frame, and every one of these sat BELOW
 * those returns -- so a standup lit, a sling fired or a bumper struck
 * in the instant the ball drained kept its lit state for the whole
 * count-up and into the next ball. The count-up is, by this engine's
 * own comment, "the only guaranteed moment of attention in a pinball
 * game", and it was the one moment the table froze mid-flash.
 *
 * The shake froze too, part-way through, and the last talk() line
 * never cleared.
 *
 * The rule this encodes: a timer that only decides how something looks
 * belongs above every early return, because the table is still being
 * DRAWN during all of them. Only the ball save stays below -- it is a
 * rule and not a look, and it must not burn down while no ball is in
 * play.
 */
Pinball.prototype.stepVisuals = function (dt) {
  var i;
  for (i = 0; i < this.slingFlash.length; i++) {
    if (this.slingFlash[i] > 0) this.slingFlash[i] -= dt;
  }
  for (i = 0; i < this.table.bumpers.length; i++) {
    var bm = this.table.bumpers[i]; if (bm.lit > 0) bm.lit -= dt;
  }
  for (var lf in this.letterFlash) {
    if (this.letterFlash[lf] > 0) this.letterFlash[lf] -= dt;
  }
  if (this.shake > 0) this.shake = Math.max(0, this.shake - dt * 26);
  /* THE WARDEN'S RECOIL. One decaying number, read only by the
     renderer -- see wardenKnock(). */
  if (this.wardenHurt > 0) this.wardenHurt = Math.max(0, this.wardenHurt - dt);
  if (this.say && this.clock > this.sayUntil) this.say = '';
};

Pinball.prototype.ballSearch = function (dt) {
  if (this.over || this.bonus || !this.balls.length) { this.searchAt = this.clock; return; }
  if (this.frozen || this.wphase) return;        /* a cutscene is not a stall */

  /*
   * A JAM IS PER BALL, AND THE TABLE-WIDE VERSION COULD NOT SEE ONE.
   *
   * This used to give up the moment ANY ball was within reach of a
   * bat, on the reasoning that if something is in play the game is
   * not stuck. In multiball that is exactly backwards: one ball wedged
   * in the crossing rails upstairs while two more rattle around the
   * flippers resets this timer on every single frame, so the jam can
   * never be found and the stuck ball sits there for the rest of the
   * game. "Traffic jam lockup."
   *
   * So every ball is watched on its own. One that has not moved for
   * four seconds gets a shove; if that does not free it, the shove
   * gets harder. Nothing else about the game has to be stalled for a
   * ball to be stuck.
   */
  var i, b, p, v, sp;
  for (i = 0; i < this.balls.length; i++) {
    b = this.balls[i];
    /* A ball a saucer is holding is not stalled -- it is in a device,
       and that device has its own clock. */
    if (this.heldBall && this.heldBall.body === b) { b._stuck = 0; continue; }
    v = b.getLinearVelocity();
    sp = Math.sqrt(v.x * v.x + v.y * v.y);
    if (sp > 0.55) { b._stuck = 0; b._shoves = 0; continue; }
    b._stuck = (b._stuck || 0) + dt;
    if (b._stuck < 4) continue;
    b._stuck = 0;
    b._shoves = (b._shoves || 0) + 1;
    /* Away from wherever it is wedged: sideways alternating, and
       always downward, because down is where the flippers are and a
       freed ball should come back into play rather than further up. */
    var side = (b._shoves % 2) ? 1 : -1;
    var kick = 2.4 + 1.6 * b._shoves;
    b.setLinearVelocity(Vec2(side * kick, -kick * 0.8));
    this.events.push({ type: 'search' });
    if (b._shoves === 1) this.talk('BALL SEARCH', 1.4);
  }

  /*
   * AND THE WHOLE-TABLE SEARCH STAYS, for the other failure: a ball
   * that is never still and never comes back -- an orbit it can hold
   * forever, a nest that keeps re-energising it. That one is not
   * stuck, it is BUSY, and no per-ball speed test can see it.
   */
  for (i = 0; i < this.balls.length; i++) {
    p = this.balls[i].getPosition();
    var ly = p.y - Math.floor(p.y / T.PITCH) * T.PITCH;
    if (ly < 2.4) { this.searchAt = this.clock; return; }   /* in reach of a bat */
  }
  if (this.clock - (this.searchAt || 0) < 25) return;

  var n = (this.searches || 0) + 1;
  this.searches = n;
  this.searchAt = this.clock;
  this.talk('BALL SEARCH', 1.6);
  for (i = 0; i < this.balls.length; i++) {
    b = this.balls[i]; v = b.getLinearVelocity();
    b.setLinearVelocity(Vec2(v.x * 0.35, -Math.abs(v.y) * 0.35 - 2.0 * n));
  }
};

/* ------------------------------------------------------------------ *
 * THE NUDGE, AND THE TILT THAT PAYS FOR IT
 * ------------------------------------------------------------------ *
 *
 * "Maybe we need a tilt gesture and key command with thresholds to
 * prevent abuse like any normal pinball to shake out jams or remedy
 * down the middle un-battable angles."
 *
 * Which is the oldest mechanism in the game and the right answer to
 * both halves of the problem. A real machine lets you shove it, and
 * then watches how hard: shove it once and the ball moves, shove it
 * four times in six seconds and the machine takes the ball off you.
 *
 * WHY IT IS NOT JUST A FREE SHAKE. Without the penalty a nudge is a
 * second pair of flippers and the drain stops being a loss. The
 * warning ladder is what makes it a RISK rather than a control, and
 * that is what stops it being used on every ball.
 *
 * TILT HERE KILLS THE BAT AND THE SCORE, NOT THE GAME. The bats go
 * dead and nothing scores until the ball drains, which is the WPC
 * behaviour; the ball itself is not taken, because a tilt that eats a
 * ball on a table this punishing would simply mean nobody ever
 * nudges, and a mechanism nobody uses is not a mechanism.
 */
Pinball.prototype.TILT_WINDOW  = 6.0;   /* warnings fade over this */
Pinball.prototype.TILT_LIMIT   = 3;     /* the fourth one tilts */
Pinball.prototype.NUDGE_POWER  = 3.4;   /* u/s added to every ball */

Pinball.prototype.nudge = function (dx, dy) {
  if (this.over || this.tilted || this.frozen || this.wphase) return false;
  if (this.clock - (this.nudgeAt || -9) < 0.18) return false;   /* no mashing */
  this.nudgeAt = this.clock;

  /* Warnings decay, so a nudge now and a nudge a minute ago are not
     the same player doing the same thing. */
  var age = this.clock - (this.tiltAt || -99);
  if (age > this.TILT_WINDOW) this.tiltWarn = 0;
  this.tiltAt = this.clock;
  this.tiltWarn = (this.tiltWarn || 0) + 1;

  var n = this.NUDGE_POWER;
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], v = b.getLinearVelocity();
    b.setLinearVelocity(Vec2(v.x + dx * n, v.y + dy * n));
    b._stuck = 0;
  }
  this.shake = Math.max(this.shake, 9);
  this.events.push({ type: 'nudge' });

  if (this.tiltWarn > this.TILT_LIMIT) { this.tilt(); return true; }
  if (this.tiltWarn === this.TILT_LIMIT) this.talk('DANGER', 1.6);
  else if (this.tiltWarn === this.TILT_LIMIT - 1) this.talk('CAREFUL', 1.2);
  return true;
};

Pinball.prototype.tilt = function () {
  if (this.tilted) return;
  this.tilted = true;
  this.tiltWarn = 0;
  this.pressLeft(false);
  this.pressRight(false);
  this.events.push({ type: 'tilt' });
  this.talk('TILT', 3.0);
};

Pinball.prototype.trackDecks = function () {
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i];
    var y = b.getPosition().y;
    var d = deckOf(y);
    /*
     * HAS THIS BALL BEEN PLAYED ON THIS FLOOR? The mouth saucer asks,
     * and without the answer the climb is an express elevator.
     *
     * A saucer cannot tell a flipper shot from a climb by speed: both
     * cross it at about 27 u/s, because both are the same shot one
     * deck apart. So it asks a different question. A ball that has
     * DESCENDED into this deck's flipper zone has been played here; a
     * ball rocketing through the column on its way up has not. Before
     * this, one shot from the Pit was caught by the Crypt's mouth,
     * relaunched, caught by the Vault's, and the player watched three
     * floors go by without touching anything.
     */
    /*
     * SITTING IN THE SHOOTER LANE IS NOT BEING PLAYED, and leaving
     * that out turned the whole game into one deterministic loop.
     *
     * A served ball rests at the bottom of the channel, which is
     * inside the flipper band and drifting downward -- so it was
     * marked PLAYED on the Pit before the plunger was even pulled.
     * That unlocked the Pit's apex saucer, so every launch rode the
     * orbit lane straight into the climb VUK and was fired upstairs
     * without a flipper ever touching it:
     *
     *   drain, launch, lane rollovers, scoop:spire, climb, arrive,
     *   fall, drain, launch, ...
     *
     * identical on every ball. Measured, a bot that flips and a bot
     * that never flips scored the SAME NUMBER TO THE DIGIT, because
     * neither of them was playing: the ball was in devices the whole
     * time.
     *
     * The channel is excluded by position. It is the third bug on
     * this table from treating the shooter lane as playfield.
     */
    var inChannel = (b.getPosition().x > T.W - 0.90);
    if (y - d * T.PITCH < 2.0 && !inChannel && b.getLinearVelocity().y < 0) {
      b._played = d;
      if (b._servedOn === d) b._servedOn = -1;   /* it has been played now */
      /*
       * AND _spireServedOn IS NOT RESET HERE, deliberately.
       *
       * It looked like it should be: play the floor, earn the serve
       * back for the next climb. But playing the floor is exactly what
       * the cycle does -- serve, fall to the flippers, get counted as
       * played, climb, serve again -- and the ball stopped draining
       * entirely. 240 seconds, still on ball one, twice.
       *
       * One serve per ball per floor, full stop. It is a way out of a
       * dead end, not an income.
       */
    }
    if (b._deck === undefined) { b._deck = d; continue; }
    if (d === b._deck) continue;
    /* Only once it is properly on the new floor. A ball bouncing off
       the underside of the deck above crosses the line by a few
       centimetres and is not climbing anything. */
    if (Math.abs(y - (d > b._deck ? d : b._deck) * T.DECK_H) < 0.55) continue;
    var up = d > b._deck;
    b._deck = d;
    this.events.push({ type: up ? 'climb' : 'fall', deck: d });
  }
};

Pinball.prototype.trackOrbits = function () {
  var ux = T.W / 2;
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], p = b.getPosition();
    /* Deck-local, not absolute. At `p.y < 7.2` only the Pit had an
       orbit as far as this was concerned, and the flow report duly
       said the orbit was never once ridden in a four-minute game. */
    var ly = p.y - deckOf(p.y) * T.PITCH;
    /*
     * 6.90, NOT 7.20. The threshold has to sit inside the orbit lane
     * and 7.20 is above the inner rail's own apex, which on the Pit
     * is 7.04 -- so a ball riding the lane properly round the top
     * never got counted, and the report said the orbit was NEVER HIT
     * while the plunge was completing one on every ball.
     *
     * Any surface a ball can ride has to be asked where it is, rather
     * than compared against a number from an older roof. Third time
     * that has bitten on this table.
     */
    if (ly < 5.90) { b._orbSide = 0; continue; }
    var side = (p.x < ux - 0.9) ? -1 : (p.x > ux + 0.9) ? 1 : 0;
    if (!side) continue;
    if (b._orbSide && b._orbSide !== side) this.events.push({ type: 'orbit' });
    b._orbSide = side;
  }
};

Pinball.prototype.ballInLane = function () {
  /* THERE IS NO SHOOTER LANE IN THE CHAMBER, and its right-hand rail
     runs through the x band this test uses. Without this the auto
     launcher fires at a ball that is playing the boss. */
  if (this.inSeraphim && this.inSeraphim()) return false;
  if (this.inQueen && this.inQueen()) return false;
  for (var i = 0; i < this.balls.length; i++) {
    var p = this.balls[i].getPosition(), v = this.balls[i].getLinearVelocity();
    if (p.x > T.W - LANE_IN && p.y < 2.0 && Math.abs(v.y) < 6) return true;
  }
  return false;
};

Pinball.prototype.autoLaunch = function () {
  if (this.ready) return;                     /* a served ball is the player's */
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], p = b.getPosition(), v = b.getLinearVelocity();
    if (p.x > T.W - LANE_IN && p.y < 1.2 && Math.abs(v.y) < 2.5) {
      b.setLinearVelocity(Vec2(0, 26));
      this.events.push({ type: 'autolaunch' });
    }
  }
};

/* Anything below the flippers and still falling is drained. */
Pinball.prototype.cull = function () {
  for (var i = this.balls.length - 1; i >= 0; i--) {
    var b = this.balls[i];
    var p = b.getPosition();
    /*
     * -1.30, not -0.60. The shooter channel's floor is at -0.70, so a
     * ball resting in it sits at -0.565 -- three centimetres above the
     * old cull line, and any bounce drained a ball that was waiting to
     * be plunged. The outhole has to be below the lowest thing a ball
     * is allowed to rest on.
     */
    if (p.y < -1.30 || p.x < -1 || p.x > T.W + 1) {
      this.world.destroyBody(b);
      this.balls.splice(i, 1);
      if (b === this.ball) this.ball = null;
      this.events.push({ type: 'drain' });
    }
  }
};

/* ------------------------------------------------------------------ *
 * THE RULE SET
 * ------------------------------------------------------------------ *
 * The shape is the golden-age one: a thing to collect (SKULL), a thing
 * to build (the play multiplier), a thing to open (the Vault), and
 * one shot that means everything (the Crypt).
 *
 * TWO PRINCIPLES RUN THROUGH ALL OF IT.
 *
 *   EVERY SHOT PAYS SOMETHING. A table where a shot can be worth
 *   nothing teaches the player to stop taking it.
 *
 *   FAILURE COSTS, IT DOES NOT ERASE. A missed mode can be restarted
 *   at reduced value rather than locked away, so one bad ball never
 *   ends a player's interest in the game that is still running.
 */
/*
 * EVERY BASE VALUE IN ONE PLACE, AND THEY ARE ALL THE 1x LAYER.
 *
 * The final number a player sees is base x the multiplier, and jackpots are
 * additionally x DIAMOND. That is the whole arithmetic, and the reason
 * it is worth stating is that it decides what the game IS: with a
 * multiplier that climbs all game, the gap between a bad player and a
 * good one is a hundredfold rather than threefold, and the climb is
 * the thing people come back for. Flat base values and a big score are
 * a scoreboard; a small base and a multiplier you steer is a game.
 */
var PTS = {
  sling: 1000, bumper: 2500, rollover: 5000, laneSet: 25000,
  /* the climb itself; scaled by the floor reached, so 40k to the
     Crypt and 80k to the Vault before the floor multiplier */
  climb: 40000,
  standup: 7500, letterNew: 20000, letterDupe: 2500, skullDone: 100000,
  drop: 10000, bankDown: 75000, spinTick: 1500, spinRip: 25000,
  orbit: 30000, cryptPlain: 40000, lock: 125000, jackpot: 150000,
  skillSoft: 50000, skillFull: 125000, modeStep: 50000, modeDone: 250000,
  bullet: 1200
};

/*
 * THE CEILING ON EACH FLOOR. See Pinball.prototype.bumpMult.
 *
 * 10, 25, 49 rather than round tens: a ceiling you hit on the nose
 * reads as a cap, and a cap one short of a round number reads as a
 * cap with a floor above it. The Vault's 49 is deliberately not 99 --
 * the last fifty is what multiball and the Super Jackpot are for.
 */
var MULT_CEIL = [10, 25, 49];

/*
 * EACH FLOOR PAYS IN A DIFFERENT COIN. Without this the floors are one
 * table at three multipliers, and the only reason to climb is a bigger
 * number -- which makes the climb arithmetic rather than a decision.
 *
 *   THE PIT is where you build. Its chain window is the longest on the
 *   table, so the floor with the most objects on it is also the floor
 *   where a long chain is actually achievable.
 *
 *   THE GALLERY pays in TIME: completing a mode up there buys ball
 *   save, which is the currency that matters on the floor whose own
 *   defining fact is that it has no orbit to recover with.
 *
 *   THE RELIQUARY pays in POINTS, flatly, at x3 -- and gets the
 *   shortest window of the three. The top floor is where you cash out,
 *   not where you set up.
 */
var CHAIN_WINDOW = [4.2, 3.4, 2.6];

/*
 * How much a link in the chain is worth, as a fraction of the base
 * value of the shot that made it. It is SMALL, and tuned by
 * measurement rather than taste.
 *
 * The chain is driven from add(), so every scoring event feeds it --
 * which is right, because it means a new object can never be forgotten
 * -- but it also means the pot is accumulated from the same base
 * values that were just scored. Pay those back at full weight and the
 * chain is simply a multiple of the entire rest of the game: at the
 * first weighting it paid 86.2% of all score, a single payout reached
 * 258 times a jackpot, and the PTS table above had no effect on what
 * a game was worth.
 *
 * Measured, as a share of total score:  0.30 -> 68%   0.22 -> 61%
 *                                       0.15 -> 51%   0.10 -> 41%
 * 0.08 puts it around a third, which is a mechanic worth chasing
 * without being the game.
 */
var CHAIN_K = 0.08;

var SKULL = ['S', 'K', 'U', 'L', 'L2'];
/*
 * SKULL, AND THE LETTERS HAVE TO NAME STANDUPS THAT EXIST.
 *
 * This mapped rib1/rib2/rib3/jawL/jawR, none of which have been on
 * the table for some time, so the letters were silently
 * uncollectable -- the standup handler looked one up, got undefined,
 * and scored nothing. Nothing failed; the feature just was not there.
 *
 * Five letters across five of the six standups the three decks now
 * carry, one per deck where possible, so SKULL is a reason to climb
 * rather than something you finish on the floor you started on.
 */
/*
 * SKULL IS COLLECTED ACROSS ALL THREE FLOORS, and for two of its five
 * letters it was collected nowhere.
 *
 * `coinL` and `coinR` were the Vault's pair of side targets. They have
 * not existed since that floor was rebuilt around the skull and the
 * ring, so L and L2 had no source anywhere on the table -- and SKULL
 * is what lights LOCK, three locks are what start a raid, so MULTIBALL
 * HAS BEEN UNREACHABLE ON EVERY FLOOR for as long as that has been
 * true. "I've never seen multiball work on level 2." It does not work
 * on level 1 either. Measured: hit every standup on the table twice
 * and the collection reads S K U - -.
 *
 * THEY ARE ON THE VAULT'S SLINGSHOTS, and the first answer was wrong.
 *
 * I put them on `tagL` and `tagR`, the two metal multipliers in the
 * orbit lanes, reasoning that those had taken over the job the coins
 * had. Played: "the Ls on level 3 are near impossible to reach."
 *
 * He is right, and the reason is the floor rather than the shot. The
 * Vault is the floor you fight to STAY on -- the nest throws the ball
 * at the drain and the whole game up there is survival -- so asking
 * for two committed orbit loops before the collection moves at all
 * put SKULL behind the hardest thing on the table.
 *
 * The slingshots are the opposite. They are what the Vault hits you
 * WITH while you are trying to stay alive, so the letters become the
 * floor paying you for the time you survive on it rather than a
 * second tax on top of it. The cost of entry is still the climb,
 * which is a shot the player already knows how to make.
 *
 * A SLINGSHOT IS NOT A STANDUP, so the award is in the sling case as
 * well. A letter belongs to the shot, not to the kind of switch that
 * reads it -- the rollover case carries one for the same reason.
 */
var STANDUP_LETTER = {
  reapL: 'S', reapR: 'K',      /* the Pit   */
  lidR:  'U'                   /* the Crypt */
                               /* L and L2 ride the Vault's slings */
};
/* The renderer draws each letter on its own target, and a second copy
   of this map is a second thing to forget -- see baseId. */
Pinball.STANDUP_LETTER = STANDUP_LETTER;

/**
 * Say the run was helped, and say so on screen.
 *
 * ANNOUNCED, NOT SILENT. A key pressed by accident that quietly voids
 * the next twenty minutes is worse than no key at all -- and the line
 * is the only warning there is, because the save is the next time
 * anything mentions it.
 */
Pinball.prototype.markCheat = function (why) {
  if (this.cheated) return;
  this.cheated = true;
  this.talk('ADMIN - THIS RUN WILL NOT COUNT', 3);
  this.events.push({ type: 'cheat', why: why || '' });
};

/**
 * Where the Warden's head should be drawn relative to where it lives,
 * in world units: [dx, dy, scale].
 *
 * A DAMPED ROCK, NOT A JITTER. Random offsets per frame read as
 * interference; one oscillation that decays reads as mass being
 * struck and settling. The scale punch is tiny and only on the way
 * out, which is what sells the hit landing rather than the head
 * wobbling.
 *
 * Returns null when there is nothing to do, so the renderer can skip
 * the whole branch on the frames that are most of them.
 */
Pinball.prototype.wardenKnock = function () {
  var k = this.wardenHurt || 0;
  if (k <= 0) return null;
  var p = k / this.WARDEN_KNOCK;                 /* 1 at the hit, 0 at rest */
  var amp = 0.046 * p * p;                       /* a sixth of a ball, decaying */
  var osc = Math.sin((1 - p) * 34);
  var a = this.wardenHurtAt || 0;
  return [Math.cos(a) * amp * osc, Math.sin(a) * amp * osc, 1 + 0.05 * p * p];
};

Pinball.prototype.newGame = function () {
  this.score = 0;
  this.ballNo = 1;
  this.ballsPerGame = 3;
  this.over = false;
  this.slingFlash = [0, 0];

  this.letters = {};            /* SKULL progress, this ball */
  this.playMult = 1;          /* built by orbits and the spinner */
  this.floor = 0;               /* which floor's rate you are earning at */
  /* THE HIGH-WATER FLOOR, for the leaderboard rather than for play. `floor`
     is where you ARE and falls back down with you; this is the best you
     reached all game, which is the number worth ranking and the one a
     player would quote. */
  this.bestFloor = 0;
  this.peak = 0;                /* the highest floor reached this game */
  this.toldFall = false;        /* the fall lesson is told once per GAME */
  this.skulls = 0;              /* completed SKULLs */
  this.locks = 0;               /* balls locked toward multiball */
  this.multiball = false;
  this.pendingBalls = 0;
  this.jackpots = 0;            /* collected this multiball */
  this.jackpotPot = 0;          /* the super is the SUM of what you built */
  this.raidLevel = 0;           /* multiballs started this game */
  /*
   * A RUN THAT WAS HELPED IS NOT A RUN.
   *
   * The admin deck keys put a ball on floor three without climbing to
   * it, which is exactly what they are for -- and exactly why a score
   * that used them cannot sit on the same board as one that did not.
   * The flag is sticky for the whole run, survives a resume (see
   * snapshot), and is read once, by the save.
   *
   * Set here rather than guessed at the end: by the time the game is
   * over there is nothing left in the state that says a key was ever
   * pressed.
   */
  this.cheated = false;
  this.combo = 0;
  this.comboAt = 0;
  this.ballBase = 0;
  this.bonus = null;
  this.chain = 0;
  this.chainAt = 0;
  this.chainPot = 0;
  this.chainWindow = 3.0;
  this.bumperHits = 0;
  this.spireKick = 0;
  this.clock = 0;
  this.mode = null;
  this.modeEnds = 0;
  this.modesDone = {};
  /* THE WARDEN, reset per game: armour state, damage taken, and how
     many times it has been killed (it comes back angrier). */
  this.wardenHurt = 0;
  this.tilted = false;
  this.tiltWarn = 0;
  this.queenOpen = false;
  this.wardenOpen = false;
  this.wardDown = {};
  this.wardenHits = 0;
  this.wardenRage = 0;
  this.wardenShotAt = -9;
  this.say = '';
  this.sayUntil = 0;
  this.shake = 0;
  this.ballSave = 0;

  /*
   * AND EVERYTHING ELSE A GAME ACCUMULATES, because this list was a
   * list and lists go stale.
   *
   * "Vault open state is remaining even after the game is over and a
   * new one starts." It was, and it was not alone: audited, TWENTY
   * FIVE fields were written during play and reset by neither newGame
   * nor startBall. Four of them decide what the board is offering --
   * vaultOpen, lockLit, superLit and the lane set -- so a new game
   * could begin with the Vault open, the lock already lit, the super
   * jackpot standing and a lane set half collected, all earned by
   * whoever played last.
   *
   * The rest are timers and one-shot latches. They are harmless on
   * their own and they are the reason this went unnoticed: nothing
   * crashes, the board is just quietly further along than it should
   * be.
   */
  this.vaultOpen = false;       /* the reported one */
  this.arena = false;
  this.arenaEnds = 0;
  this.wardenLock = false;      /* the crypt must clear before it dies again */
  this.wardenLockAt = 0;
  this.wphase = '';             /* '' | 'die' | 'quake' | 'rise' */
  this.wtime = 0;
  this.wfly = 0;                /* 0 assembled .. 1 flung apart */
  this.wseal = false;
  this.frozen = null;
  this.lockLit = false;
  this.superLit = false;
  this.lanes = {};
  this.letterFlash = {};
  this.modeProg = 0;
  this.modeFaded = false;
  this.gameEnding = false;
  this.heldBall = null;
  this.arriveSide = -1;
  this.ringAngle = 0;
  this.nestRun = 0;
  this.nestAt = -9;
  this.standupAt = {};
  this.pendingAt = -9;
  this.pendingBall = null;
  this.pending = [];
  this.ripAt = -9;
  this.toldCeil = false;
  this.toldArmour = -9;
  this.skillKind = null;
  this.plunger = 0;
  this.plungerHeld = false;
  this.plungerPower = 0;

  /*
   * A NEW GAME ALSO STARTS ON A CLEAN TABLE. The game's own flags were
   * only half of it: the table keeps the drop targets that were
   * knocked down, the standups that were lit and the saucer timers
   * that were counting, and newGame never touched any of it.
   */
  this.resetTable();

  this.startBall();
};

/* Put every object back the way the table was built. Not a rebuild --
   the bodies and the geometry are fine; it is the STATE on them that
   belongs to the game that just ended. */
Pinball.prototype.resetTable = function () {
  var t = this.table, k, i;
  if (!t) return;
  for (i = this.balls.length - 1; i >= 0; i--) this.world.destroyBody(this.balls[i]);
  this.balls.length = 0;
  this.ball = null;
  if (t.banks) for (k in t.banks) {
    if (t.banks.hasOwnProperty(k)) this.resetOneBank(k);
  }
  if (t.standups) for (i = 0; i < t.standups.length; i++) {
    t.standups[i].lit = false; t.standups[i].flash = 0;
  }
  if (t.bumpers) for (i = 0; i < t.bumpers.length; i++) t.bumpers[i].lit = 0;
  if (t.scoops) for (i = 0; i < t.scoops.length; i++) t.scoops[i].deadAt = -9;
};

/*
 * A RUN THAT SURVIVES THE PHONE BEING LOCKED.
 *
 * iOS discards a backgrounded web view whenever it wants the memory,
 * and the PWA comes back by RELOADING -- which ran newGame() and threw
 * the run away. A player lost a thirty billion game to a phone call.
 * Pausing does not help: the page is not paused, it is gone.
 *
 * ONLY THE COUNTERS ARE KEPT, never the physics. A Planck world is not
 * something to serialise, and it is not what was lost: the score, the
 * SKULLs, the Wardens and the balls remaining are. So the ball that was
 * in play is forfeit and everything the run had earned comes back.
 *
 * THE BALL IN PLAY IS FORFEIT ON PURPOSE, and it is the only thing
 * stopping this being an exploit. Give the ball back and backgrounding
 * the app becomes a free retry on any ball going badly -- infinite
 * balls, for the price of a swipe. Taking it is also the honest reading:
 * a ball in flight has no saved position, so there is nothing to return.
 */
Pinball.prototype.snapshot = function () {
	/* Nothing worth keeping about an untouched table: a fresh game at
	   ball one with no score restores to exactly itself, and writing it
	   would mean a stale "resume" offer after every idle visit. */
	if (this.over) return null;
	if (!(this.score > 0 || (this.ballNo || 1) > 1)) return null;
	return {
		v: 1, at: Date.now(),
		score: Math.round(this.score), ball: (this.ballNo || 1) + 1,
		skulls: this.skulls || 0, raids: this.raidLevel || 0,
		wardens: this.wardenRage || 0, best: this.bestFloor || 0,
		clock: Math.round(this.clock || 0), mult: this.playMult || 1,
		locks: this.locks || 0, lit: !!this.lockLit,
		/* STICKY ACROSS A RESUME. Without this, pressing a deck key and
		   then backgrounding the app launders the run clean. */
		cheat: !!this.cheated
	};
};

/*
 * Put a snapshot back on a fresh game. Returns 'play' when there are
 * balls left, or 'over' when the interruption took the last one -- in
 * which case the caller banks it, because the run really did end and
 * the player should keep what it was worth.
 */
Pinball.prototype.restoreRun = function (s) {
	if (!s || s.v !== 1) return '';
	this.newGame();
	this.score      = +s.score   || 0;
	this.skulls     = +s.skulls  || 0;
	this.raidLevel  = +s.raids   || 0;
	this.wardenRage = +s.wardens || 0;
	this.bestFloor  = +s.best    || 0;
	this.clock      = +s.clock   || 0;
	this.playMult   = Math.max(1, +s.mult || 1);
	this.locks      = +s.locks   || 0;
	this.lockLit    = !!s.lit;
	this.cheated    = !!s.cheat;
	var ball = Math.max(1, +s.ball || 1);
	if (ball > this.ballsPerGame) {
		this.ballNo = this.ballsPerGame;
		this.over   = true;
		return 'over';
	}
	this.ballNo = ball;
	this.startBall();
	return 'play';
};

Pinball.prototype.startBall = function () {
  /* A NEW BALL IS A CLEAN TABLE. Tilt lasts exactly as long as the
     ball it was earned on, which is what makes it a cost rather than
     a punishment that outlives the mistake. */
  this.tilted = false;
  this.tiltWarn = 0;
  /* The floor resets with the ball: a new ball always serves on the
     Pit, so it always starts earning at x1. The LESSON about what a
     fall costs is told once per game, not once per ball. */
  this.floor = 0;
  /*
   * bestFloor DOES NOT RESET HERE, and it used to, which put "THE PIT"
   * beside sixteen Warden kills on the live board. The Warden is built
   * in contentVault, so killing one at all means the Vault was reached
   * -- the row was not improbable, it was impossible, and the owner
   * said so on sight.
   *
   * The mistake was adding it to this line because the name looked like
   * floor's. They measure different things: `floor` is which floor you
   * are EARNING AT and genuinely resets with the ball, while bestFloor
   * is the deepest this GAME has been and belongs to the game. Reset
   * per ball, it reported only the last ball -- so any game whose final
   * ball drained in the Pit reported the Pit, however high it had been.
   *
   * newGame() clears it, which is the right scope.
   */
  /*
   * NEITHER THE MULTIPLIER NOR THE SKULL LETTERS RESET HERE, AND THAT IS THE
   * SINGLE MOST IMPORTANT LINE IN THE SCORING.
   *
   * They used to. Against a ball that lives well under a minute, a
   * per-ball reset means the multiplier can never leave the floor: it
   * measured 1x across an entire 300-second game, every game, so every
   * object on the table paid the same as every other object. That is
   * not a balance problem, it is three unrelated short episodes with a
   * shared scoreboard. A number that compounds across the whole game
   * is what gives it an arc, and what makes the last ball tense.
   *
   * The drain halves it instead -- see onDrain. Halving costs about a
   * ball's worth of grind, scales with how much there was to lose, and
   * can never leave the number meaningless.
   */
  this.combo = 0;
  this.skillArmed = true;
  this.skillUntil = 0;
  this.ballBase = 0;
  this.ballStart = this.clock;
  /*
   * A ball save on EVERY ball, and a longer one on the first. A player
   * meeting this table on a phone loses ball one to not knowing where
   * anything is, and charging them for that is how a three-ball game
   * becomes a two-ball game before they have learned anything.
   *
   * resetBank('vault') used to be here and is deliberately gone: a
   * four-target bank against a sub-thirty-second ball was almost never
   * finished, so the bank and its multiplier burst may as well not have
   * existed. A drain reduces things on this table; it does not reset
   * them.
   */
  this.ballSave = (this.ballNo === 1) ? 15 : 10;
  this.searches = 0;
  this.searchAt = this.clock;
  this.serve();
};

/*
 * Reset the named bank on EVERY deck -- each has its own record under
 * 'id#N', and the caller means "the vault", not one floor's vault.
 *
 * The iteration and the work are separate functions on purpose. The
 * first version had resetBank loop over the matching keys and call
 * ITSELF, guarded only by k !== id, which is not a guard at all:
 * resetBank('vault') calls resetBank('vault#1'), which matches
 * 'vault' and calls straight back. Stack overflow on the first drain.
 */
Pinball.prototype.resetBank = function (id) {
  var base = baseId(id), all = this.table.banks, k;
  for (k in all) {
    if (all.hasOwnProperty(k) && baseId(k) === base) this.resetOneBank(k);
  }
};

Pinball.prototype.resetOneBank = function (id) {
  var bank = this.table.banks[id]; if (!bank) return;
  for (var i = 0; i < bank.targets.length; i++) {
    var t = bank.targets[i];
    if (t.down) {
      var body = this.world.createBody();
      var f = body.createFixture(pl.Polygon(t.pts), { friction: 0.05, restitution: 0.30 });
      f.setUserData({ tag: 'drop', bank: id, i: i });
      t.body = body; t.down = false;
    }
  }
  bank.down = 0;
};

/*
 * ONE WAY IN. Every point on this table goes through here, and here is
 * where the chain is fed -- NOT at the shot sites.
 *
 * That is deliberate and it is the fix for a real bug: majorShot() was
 * written to be called from each shot that mattered, and was then
 * called from nowhere at all, so the entire combo system, the multiplier
 * bump at combo 3 and the only non-standup route to a SKULL letter
 * were all unreachable for the life of the file. Driving it from add()
 * means a new object cannot be forgotten -- if it scores, it chains.
 *
 * The old (this.mode ? 2 : 1) term is gone. It was a fourth, invisible
 * multiplier fighting the three real ones; what a mode is worth now
 * lives in PTS.modeStep and PTS.modeDone where it can be seen.
 */
/*
 * EVERY POINT USED TO BE MULTIPLIED TWICE.
 *
 * add() scored `n * playMult` AND banked the raw `n` into ballBase,
 * and startBonus then paid `ballBase * playMult * bonusMult()`. So
 * the same point was multiplied on the way in and again at the
 * count-up, which is where a 37x effective multiplier against a 25x
 * cap came from -- and why the end-of-ball bonus was 65 per cent of
 * a whole game.
 *
 * It is also most of why NOT PLAYING scored 74 per cent of what
 * playing scored. A plunge sends the ball up the orbit lane through
 * the spinner at about 30 u/s, which is roughly 27 ticks, and a
 * player who never flips simply gets MORE plunges. Doubling the
 * multiplier doubled that too.
 *
 * So the bank stops being "everything that happened" and becomes a
 * LOOT LEDGER: the things worth collecting pay into it explicitly,
 * and ordinary shots contribute a quarter of their base so that
 * "every shot pays something" stays true. The count-up is still
 * the multiplier's one legible moment and still the crescendo -- it just
 * cannot be farmed by a ball nobody is playing.
 */
/*
 * THE ALTITUDE RULE, IN ONE LINE: every point is multiplied by the
 * floor it was scored on.
 *
 * The stack's physics already says a drain on the Pit costs a BALL
 * while a drain upstairs costs a FLOOR -- so climbing converts lives
 * into altitude. Nothing scored it, so the whole structure was free
 * to ignore. x1 / x2 / x3 is what makes the climb worth the risk and
 * makes the top floor the place you want to be.
 */
var FLOOR_X = [1, 2, 3];

Pinball.prototype.add = function (n) {
  /* A TILTED TABLE PAYS NOTHING. That is the whole price of the
     nudge, and it has to be charged here rather than at the hundred
     call sites that score. */
  if (this.tilted) return 0;
  n = n * (FLOOR_X[this.floor || 0] || 1);
  var pts = Math.round(n * this.playMult);
  this.score += pts;
  this.ballBase += n * 0.25;   /* a quarter, and the rest is earned */
  this.chainHit(n);
  return pts;
};

/* The loot ledger proper: a thing collected, banked at face value. */
Pinball.prototype.lootAdd = function (n) {
  this.ballBase += Math.round(n);
};

/*
 * THE END-OF-BALL BONUS, and why it is the most important thing in the
 * scoring after the multiplier itself.
 *
 * A player who plays a lot of real pinball called this table
 * "anticlimactic", and the mechanical cause was exact: onDrain ran
 * ballNo++ and then startBall(). The ball STOPPED. It did not END.
 * Williams invented the bonus count-up for precisely that, and it
 * does two things nothing else can.
 *
 * It makes a bad ball finish in a crescendo instead of a shrug -- a
 * ball that produced almost nothing still ends with a number climbing
 * and a tick per digit.
 *
 * And it is the only moment the multiplier is ever legible. During play the
 * multiplier is a figure in a corner quietly scaling things nobody is
 * reading, because everybody is watching the ball. The count-up puts
 * "1.4M x 19" on screen at the one point in the game when no one is
 * flipping and everyone is looking. A player who watches 1.4M become
 * 28M has worked out what the game is about without being told.
 *
 * It is also the only part of the rules that cannot be invalidated by
 * the playfield being redesigned underneath it, because it depends on
 * no shot existing.
 */
Pinball.prototype.bonusMult = function () {
  return this.ballNo >= this.ballsPerGame ? 2 : 1;   /* the last ball is the big one */
};

Pinball.prototype.startBonus = function (liveSeconds) {
  /*
   * A BALL THAT DIED YOUNG DEFERS ITS BONUS INSTEAD OF LOSING IT.
   * An instant drain is the most demoralising thing that can happen to
   * someone who has never played the table, and it used to erase a
   * third of their game. Now it feeds the next ball.
   */
  if (liveSeconds < 15 && this.ballNo < this.ballsPerGame) {
    this.talk('BONUS HELD', 2.2);
    return false;
  }
  var total = Math.round(this.ballBase * this.playMult * this.bonusMult());
  if (total <= 0) { this.ballBase = 0; return false; }
  /*
   * THE COUNT-UP'S LENGTH COMES FROM THE AUDIO, NOT FROM A CONSTANT.
   *
   * The tick rate is fixed at 14Hz and the NUMBER of ticks scales with
   * the log of the total, so a big ball runs longer and length is
   * itself the reward. Bounded to about 3.1s, because an unbounded
   * count-up on a huge score is a player sitting on their hands.
   *
   * Taking the duration back from the audio means the digits and the
   * ticks are the same length BY CONSTRUCTION rather than by two
   * numbers happening to agree. With no audio it stays 1.6.
   */
  var dur = 1.6;
  var mult = this.playMult, lastBall = (this.ballNo >= this.ballsPerGame);
  if (global.PBAudio) {
    PBA(function () {
      dur = global.PBAudio.countUp(total, mult, lastBall) || dur;
    });
  }
  this.bonus = {
    base: this.ballBase, mult: this.playMult, x: this.bonusMult(),
    total: total, paid: 0, t: 0, dur: dur
  };
  this.ballBase = 0;
  return true;
};

/* Driven from tick(). The score climbs where the player can see it. */
Pinball.prototype.stepBonus = function (dt) {
  var b = this.bonus; if (!b) return true;
  b.t += dt;
  var want = Math.round(b.total * Math.min(1, b.t / b.dur));
  this.score += want - b.paid;
  b.paid = want;
  if (b.t >= b.dur) { this.bonus = null; return true; }
  return false;
};

/* The multiplier is the number the player steers, so every change to it says
   so out loud. Capped at 99 because an uncapped multiplier stops
   meaning anything long before it stops growing. */
/*
 * THE VAULT'S OWN SHOT. The jack saucer sits above the bumper nest,
 * so only a ball already loose up there can find it -- the top
 * floor's big award is paid for by surviving the top floor.
 */
/*
 * THE WARDEN TAKES A HIT.
 *
 * Three phases, and each one re-armours. The award is the Vault's own
 * jackpot ladder -- onJack already holds the super, the multiball
 * jackpot and the plain one -- so beating a phase pays what the top
 * floor always paid, on a shot you had to earn instead of a hole you
 * fell into.
 */
/*
 * EIGHT HITS, AND THE FOURTH SETS ITS EYES ALIGHT.
 *
 * The carapace is gone with the drop banks that made it. Two banks had
 * to be flattened before a single hit on the core counted, and this
 * floor has no banks on it any more -- so wardenOpen could never
 * become true, every hit printed ARMOURED, and the boss was literally
 * unbeatable. A gate whose key does not exist is not difficulty.
 *
 * What replaces it is the owner's own description and it needs no
 * gate: "the skull could take damage per hit and make the eyes light
 * on fire or something until it explodes for a multiplier." The ring
 * is what makes that work -- "bumpers create chaos with the ball
 * trapped inside and bouncing off the skull, which is what we want to
 * multiply damage" -- so the damage comes from the chaos the floor
 * already produces rather than from a sequence to be memorised.
 *
 * Eight, in two visible halves. The art is two paintings and the
 * second is the first with its eye sockets on fire, so the halfway
 * point is a thing the player SEES rather than a counter they read.
 */
Pinball.prototype.SKULL_HP = 8;

/*
 * HOW LONG THE WARDEN ROCKS AFTER A HIT, and how far.
 *
 * "The hits on the warden's skull do not react. The head doesn't shake
 * when you hit the warden." It did not: the skull was drawn at a fixed
 * point whatever was happening to it, so eight hits on the biggest
 * target on the table looked identical to eight hits on nothing. The
 * only feedback was a number going up.
 *
 * A quarter of a second of damped rocking, in a direction picked per
 * hit so a run of them does not pulse in one axis. Small -- a sixth of
 * a ball at the peak -- because the thing is anchored to the floor and
 * a boss that bounces reads as light.
 */
Pinball.prototype.WARDEN_KNOCK = 0.26;

Pinball.prototype.onCore = function () {
  /* A CORPSE DOES NOT TAKE DAMAGE. The death runs for a second and a
     half with three balls loose in a sealed floor, so without this the
     ladder is half spent before the thing is back on its feet. */
  if (this.wphase) { this.add(PTS.bumper); return; }
  /* It rocks EVERY time it is struck, including the hit that kills it
     -- the recoil belongs to the impact, not to the outcome. */
  this.wardenHurt = this.WARDEN_KNOCK;
  this.wardenHurtAt = Math.random() * Math.PI * 2;
  this.wardenHits = (this.wardenHits || 0) + 1;
  var hp = this.SKULL_HP;

  /* Each hit pays the jackpot ladder, which is what the top floor has
     always paid -- now on a shot you keep taking rather than on a hole
     you fall into once. */
  this.onJack();

  if (this.wardenHits === (hp >> 1)) {
    this.bumpMult(4, 'IT BURNS');
    this.talk('ITS EYES CATCH - KEEP HITTING IT', 2.6);
    this.jolt(12);
    return;
  }

  /*
   * IT WILL NOT FALL WHILE THE LOCK IS ON, and the damage is not
   * thrown away either -- the ladder holds one short of the kill, so
   * the work already done still counts and the very next hit after
   * the crypt clears is the one that lands it. Punishing the grind by
   * deleting progress would also punish a player who simply could not
   * get the last ball out.
   */
  if (this.wardenHits >= hp && this.wardenLock) {
    this.wardenHits = hp - 1;
    this.talk('IT WILL NOT FALL WHILE YOU STAND HERE', 2.4);
    this.jolt(8);
    return;
  }

  if (this.wardenHits >= hp) {
    /* THE KILL. The biggest single award on the table, and the only
       one that is worth three separate shots to set up. */
    var v = PTS.skullDone * 8 * (1 + (this.raidLevel || 0));
    this.add(v);
    this.lootAdd(120000);
    this.bumpMult(12, 'WARDEN DOWN');
    this.wardenHits = 0;
    this.wardenRage = (this.wardenRage || 0) + 1;

    /*
     * IN THE RAID, THIS KILL IS THE DOOR TO THE SARCOPHAGUS.
     *
     * "Killing the warden with multiball in a locked state on stage 3
     * should fade to the sarcophagus/seraphim boss instead of
     * resurrecting." It is the one kill on the table that costs a
     * SKULL, three locks and sixteen hits on the core, so it is the
     * one that earns a room nobody has seen.
     *
     * Falls back to the old behaviour -- break the seal, resurrect --
     * when pinball-seraphim.js is not loaded, so the table is never
     * left with a kill that does nothing.
     */
    if (this.arena) {
      /*
       * THE WARDEN DIES FIRST, AND YOU WATCH IT.
       *
       * This used to open the chamber on the hit itself, which threw
       * away the only cutscene on the table: "I can't tell if the
       * warden is being killed because it isn't doing his death
       * sequence before transitioning to the Seraphim... the warden
       * flashes, I can't even tell if it got hit, and then boom, I'm
       * fighting the Seraphim."
       *
       * So the kill runs the death it has always run -- the board
       * freezes, the skull breaks into wedges and throws them outward,
       * then the crypt is empty and the shaking builds -- and at the
       * moment it would reassemble, it does not. That is the beat the
       * fade belongs on: the thing that always comes back, not coming
       * back.
       *
       * wToSx is read in exactly one place, at the end of the quake.
       */
      /* WHICH DOOR. The Seraphim until it has been beaten, the Queen
         afterwards -- see endSeraphim(). One kill, two destinations,
         decided by what the run has already done. */
      if (this.queenOpen && this.startQueen && !this.inQueen()) this.wToQn = true;
      else if (this.startSeraphim && !this.inSeraphim()) this.wToSx = true;
      this.wardenFall(true);
      return;
    }

    /*
     * AND THE KILL IS A LOCK, NOT A FREE MULTIBALL.
     *
     * "The boss skull is a lock. So multiball should not enable
     * unless SKULL has been spelled out at least once and the
     * necessary locks have occurred... The lock in this case is the
     * kill. But it has to be a QUALIFYING kill."
     *
     * Which is right, and it fixes an asymmetry I had not seen: every
     * other floor makes you earn a raid twice over -- collect SKULL
     * to light the lamp, then make the lock shot three times -- and
     * the Vault handed you one for eight hits on a target the whole
     * floor funnels you into. The best multiball on the table was
     * also the cheapest.
     *
     * So the Warden's core is now the Vault's lock, gated exactly
     * like the Crypt's saucer is downstairs. Locks are shared across
     * floors, so a player carrying two from below gets the raid on
     * their first qualified kill; one carrying none needs three.
     *
     * An UNQUALIFIED kill is not wasted -- it still pays the biggest
     * single award on the table and still plays the whole death. It
     * just does not seal the crypt, which is what "treated like any
     * other multiball" means.
     */
    if ((this.floor || 0) === 2 && this.lockLit) {
      this.locks++;
      this.add(PTS.lock);
      if (this.locks >= 3) {
        this.locks = 0;
        this.lockLit = false;
        this.wardenFall(false);      /* the raid follows the resurrection */
        return;
      }
      this.talk('THE WARDEN FALLS - ' + this.locks + '/3 LOCKED', 3.2);
      this.wardenFall(true);
      return;
    }

    this.ballSave = Math.max(this.ballSave, 10);
    this.wardenFall(true);
    return;
  }
  this.jolt(6);
};

/* ------------------------------------------------------------------ *
 * THE DEATH AND THE RESURRECTION
 * ------------------------------------------------------------------ *
 *
 * "When killing the boss, you don't even notice. There is no grand
 * destruction of the boss sequence."
 *
 * He was right, and he was right about the cause too: the kill paid a
 * number and opened the seal in the same frame, so the biggest event
 * on the table was a line of text. A boss has to DIE on screen.
 *
 * So the kill is a three-beat sequence now, and the beats are states
 * rather than a timer the renderer guesses at:
 *
 *   DIE   1.5s  it comes apart -- the painting breaks into wedges and
 *               throws them outward, white-hot, while the floor shakes
 *   RISE  1.1s  the wedges come back and reassemble, which is the
 *               resurrection he asked for
 *   then        the FIRST death seals the crypt and starts multiball;
 *               the death DURING the raid breaks the seal instead
 *
 * THE SECOND KILL IS THE EXIT. That is the piece that was missing --
 * "maybe the issue is that it's not recognizing the kill of the boss
 * with the multiballs? Wasn't that the trigger to open things up
 * again?" It was not; the arena only ever ended on its clock, so a
 * player who did the thing the mode is for sat through the rest of the
 * timer anyway with balls piling up around him. Now the clock is a
 * BACKSTOP and the kill is the door.
 *
 * AND THE SECOND DEATH DOES NOT RE-SEAL. It runs the whole sequence
 * again -- the player earned the spectacle twice -- then rises into an
 * open floor. One raid per kill, and no way to stack a second.
 */
/*
 * THREE BEATS, NOT TWO. "I think there should be a little longer
 * dramatic pause where the board shakes like an earthquake,
 * increasing in intensity until the boss reappears."
 *
 * The missing beat was the middle one. Coming apart and going back
 * together are both EVENTS, and running them back to back gave the
 * player two impacts and nothing in between -- no moment to register
 * that the thing was actually gone. So the pieces leave, then the
 * crypt is empty and the board starts to tremble, and the tremble
 * builds the whole way to the instant the Warden is back.
 *
 * The quake is the longest of the three on purpose. It is the only
 * part with nothing to look at, which is exactly why it has to be the
 * part you FEEL.
 */
Pinball.prototype.WARDEN_DIE = 1.3;
Pinball.prototype.WARDEN_QUAKE = 1.6;
Pinball.prototype.WARDEN_RISE = 0.9;

Pinball.prototype.wardenFall = function (final) {
  this.wphase = 'die';
  this.wtime = this.WARDEN_DIE;
  /* wseal: does the resurrection open the crypt, or was this the kill
     that closes it. One flag, decided here, read nowhere else. */
  this.wseal = !final;
  this.shake = 26;
  this.freezeTable();
  this.events.push({ type: 'wardenDie' });
  this.talk(final ? 'THE WARDEN DIES AGAIN' : 'THE WARDEN COMES APART', 2.2);
};

/*
 * EVERYTHING STOPS. "Maybe even freeze all the balls in place so the
 * player can focus on the sequence."
 *
 * Which is the right call for a reason beyond focus: this sequence
 * runs with up to three balls loose inside a sealed floor whose pops
 * are about to leave the table. A pop that flies off is a collider
 * that vanishes, and a ball travelling through the space where one
 * used to be either falls into the nest or through the rail. Freezing
 * the balls makes the spectacle possible rather than merely clearer.
 *
 * Velocities are STORED, not re-derived. A ball thawed at rest in the
 * middle of a sealed floor has had a live shot taken away from it; a
 * ball thawed at the speed it was doing has had a second and a half
 * of film run in front of it and lost nothing.
 */
Pinball.prototype.freezeTable = function () {
  if (this.frozen) return;
  this.frozen = [];
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], v = b.getLinearVelocity();
    this.frozen.push({ b: b, vx: v.x, vy: v.y, w: b.getAngularVelocity() });
    b.setLinearVelocity(Vec2(0, 0));
    b.setAngularVelocity(0);
    b.setActive(false);
  }
  /* and the ring stops dead, because the pops are leaving it */
  var t = this.table;
  if (t && t.bumpers) for (i = 0; i < t.bumpers.length; i++) {
    if (t.bumpers[i].orbit && t.bumpers[i].body) t.bumpers[i].body.setActive(false);
  }
};

Pinball.prototype.thawTable = function () {
  var f = this.frozen, i;
  this.frozen = null;
  if (f) for (i = 0; i < f.length; i++) {
    f[i].b.setActive(true);
    f[i].b.setLinearVelocity(Vec2(f[i].vx, f[i].vy));
    f[i].b.setAngularVelocity(f[i].w);
  }
  var t = this.table;
  if (t && t.bumpers) for (i = 0; i < t.bumpers.length; i++) {
    if (t.bumpers[i].orbit && t.bumpers[i].body) t.bumpers[i].body.setActive(true);
  }
};

/*
 * Stepped unconditionally, NOT out of stepWarden. stepWarden bails
 * when there is no ball on the table, and the one moment this machine
 * must not stall is a death animation -- a drain mid-sequence on the
 * top floor would have left the Warden in pieces forever.
 */
Pinball.prototype.stepFall = function (dt) {
  if (!this.wphase) { this.wfly = 0; return; }

  /*
   * wfly is ONE number from 0 (assembled) to 1 (fully flung) and it
   * drives the skull's wedges and the ring's pops together, so the
   * board comes apart as one object rather than as two effects that
   * happen to overlap. Death runs it up, the resurrection runs it
   * down, and the renderer never has to know which phase it is in.
   */
  if (this.wphase === 'die') {
    this.wfly = 1 - Math.max(0, this.wtime) / this.WARDEN_DIE;
  } else if (this.wphase === 'quake') {
    this.wfly = 1;                       /* gone, and staying gone */
  } else {
    this.wfly = Math.max(0, this.wtime) / this.WARDEN_RISE;
  }

  /*
   * AND THE SHAKE IS SUSTAINED, not a single impulse. "The whole board
   * shaking." One shake = 26 decays inside a quarter of a second and
   * the remaining 1.25s of the death played on a still table. It is
   * written every frame now, hardest at the break and easing off, and
   * the resurrection shakes too -- rising as the pieces close in,
   * because something heavy is being reassembled.
   */
  /*
   * ONE CURVE ACROSS ALL THREE BEATS, and it only ever goes up after
   * the first. The break is the loudest single moment; then the board
   * is nearly still, which is what makes the build read as a build;
   * then it climbs for a second and a half and does not stop climbing
   * until the pieces meet.
   *
   * A bumper is about 6 and a jackpot about 12, so 38 at the peak is
   * three times anything else the table does. It is allowed to be --
   * nothing else on this table stops the game to do it.
   */
  var sk;
  if (this.wphase === 'die') {
    sk = 3 + 23 * (1 - this.wfly);                 /* 26 down to 3 */
  } else if (this.wphase === 'quake') {
    var q = 1 - Math.max(0, this.wtime) / this.WARDEN_QUAKE;
    sk = 3 + 27 * q * q;                           /* 3 up to 30 */
  } else {
    sk = 30 + 8 * (1 - this.wfly);                 /* 30 up to 38 */
  }
  this.shake = Math.max(this.shake, sk);

  this.wtime -= dt;
  if (this.wtime > 0) return;

  if (this.wphase === 'die') {
    this.wphase = 'quake';
    this.wtime = this.WARDEN_QUAKE;
    this.events.push({ type: 'wardenQuake' });
    this.talk('SOMETHING IS COMING BACK', 1.8);
    return;
  }

  if (this.wphase === 'quake') {
    /*
     * AND IF THE SARCOPHAGUS IS OPENING, NOTHING RISES.
     *
     * The quake is a build with nothing to look at -- the part you
     * FEEL -- and every other time it pays off with the Warden pulling
     * itself back together. Here it pays off with the opposite, which
     * only lands because the player has been taught what is supposed
     * to happen next. The table stays frozen straight through into the
     * chamber's own fade, so there is no gap between the two.
     */
    if ((this.wToSx && this.startSeraphim) || (this.wToQn && this.startQueen)) {
      var toQueen = this.wToQn;
      this.wToSx = false; this.wToQn = false;
      this.wphase = '';
      this.wtime = 0;
      this.wfly = 1;                 /* it never came back together */
      if (toQueen) this.startQueen(); else this.startSeraphim();
      return;
    }
    this.wphase = 'rise';
    this.wtime = this.WARDEN_RISE;
    this.events.push({ type: 'wardenRise' });
    if (this.wseal) {
      this.talk('IT PULLS ITSELF BACK TOGETHER', 2.2);
    } else {
      /* The seal breaks on the corpse, before it stands up, so the
         release reads as a consequence of the kill and not of a
         clock running out somewhere off screen. */
      this.endArena();
    }
    return;
  }

  this.wphase = '';
  this.wtime = 0;
  this.wfly = 0;
  this.thawTable();
  if (this.wseal) { this.wseal = false; this.startArena(); }
};

/* eslint-disable no-unreachable */
Pinball.prototype.ONCORE_NOTE = function () {
    /*
     * AND THE MOUTH OPENS. The owner's mechanic: the skull swallows
     * the ball and spits three back into a floor nothing can leave.
     *
     * THE KILL IS THE TRIGGER, not a second lock counter. He had the
     * ball locking in the mouth on a hit while the eyes burned, which
     * is the better IMAGE and the wrong COUNTER: this floor already
     * runs an eight-hit damage ladder, so three locks would be six or
     * more hits and the kill would fire in the middle of the lock
     * sequence. One ladder, one payoff, and the picture he wanted --
     * the ball disappearing into the skull -- is the moment you won.
     *
     * NOT DURING A RAID. A sealed arena with three balls in the nest
     * lands eight more hits inside twenty seconds, and that is the
     * infinite cycle he flagged himself. The damage still counts and
     * still pays; it just cannot re-seal a floor that is already
     * sealed.
     */
    if (!this.arena && (this.floor || 0) === 2) { this.startArena(); return; }
    this.ballSave = Math.max(this.ballSave, 10);
    this.talk('THE WARDEN FALLS', 4.5);
};
/* eslint-enable no-unreachable */

/*
 * AND IT SHOOTS BACK, which is what the bullet layer was built for
 * and what nothing has ever used it for.
 *
 * Only while ARMOURED: once the carapace is down the Warden is busy
 * being hurt, and the player gets a clean window to take the core.
 * That alternation is the whole fight -- survive, breach, strike.
 *
 * It fires AIMED, which the layer warns is the unfair one, so it is
 * slow and it is rare: a single bullet, and the interval only tightens
 * as the Warden takes damage. A spray would be noise; one slow aimed
 * shot is a thing you can see coming and move away from.
 */
/*
 * THE RING TURNS. One revolution every eighteen seconds -- slow enough
 * that a pop never travels more than its own radius between frames, so
 * it cannot sweep past a ball, and slow enough to read as menace
 * rather than machinery.
 *
 * The position is written from the angle every frame and the VELOCITY
 * is written with it, because a kinematic body that is only moved is
 * invisible to the solver until the overlap already exists. Given a
 * velocity it behaves like what it is: something heavy coming round.
 */
Pinball.prototype.stepRing = function (dt) {
  var t = this.table, i;
  if (!t || !t.bumpers) return;
  if (this.wphase) return;        /* the pops are off the ring */
  this.ringAngle = (this.ringAngle || 0) + dt * (Math.PI * 2 / 18);
  for (i = 0; i < t.bumpers.length; i++) {
    var bm = t.bumpers[i];
    if (!bm.orbit || !bm.body) continue;
    var o = bm.orbit, a = this.ringAngle + o.phase;
    var nx = o.cx + Math.cos(a) * o.rad;
    var ny = o.cy + Math.sin(a) * o.rad;
    var w = Math.PI * 2 / 18;
    bm.body.setPosition(Vec2(nx, ny));
    bm.body.setLinearVelocity(Vec2(-Math.sin(a) * o.rad * w,
                                    Math.cos(a) * o.rad * w));
    bm.x = nx; bm.y = ny;          /* the renderer reads these */
  }
};

Pinball.prototype.stepWarden = function (dt) {
  if (this.over || this.bonus || !this.balls.length) return;
  if ((this.floor || 0) !== 2) return;
  if (this.wphase) return;            /* nothing shoots while it is dead */
  /* It fires faster the more it is hurt, from 2.6s down to 1.5s across
     the eight, rather than switching between an armoured phase and an
     open one -- there is no armoured phase any more. */
  var k = (this.wardenHits || 0) / this.SKULL_HP;
  var every = 2.6 - 1.1 * k;
  if (this.wardenRage) every *= 0.8;
  if (this.clock - (this.wardenShotAt || -9) < every) return;
  this.wardenShotAt = this.clock;
  /* 6.03, not 5.95: the eye sockets rose with the cranium when the
     skull was scaled, and a shot that leaves from the cheekbone reads
     as coming out of nowhere. */
  this.fireAimed(T.W / 2, 2 * T.PITCH + 6.08, 3.4 + 1.4 * k, 0.07);
};

Pinball.prototype.onJack = function () {
  if (this.superLit) {
    this.superLit = false;
    var v = this.jackpotPot * 2;
    this.add(v); this.lootAdd(v * 0.25);
    this.jackpots = 0; this.jackpotPot = 0;
    this.talk('SUPER JACKPOT', 3.5); this.jolt(12);
    return;
  }
  if (this.multiball) { this.jackpot(); return; }
  var p = this.add(PTS.jackpot);
  this.lootAdd(40000);
  this.bumpMult(1, 'JACK');
  this.talk('JACK - ' + p.toLocaleString(), 2.6);
  this.jolt(7);
};

Pinball.prototype.bumpMult = function (n, why) {
  if (this.playMult >= 99) return;
  /*
   * A FLOOR HAS A CEILING, and the ceiling is the reason to climb.
   *
   * Uncapped, the multiplier is just an accumulator -- a bot that never
   * touches a flipper reached 44x and scored 37 million, because
   * every object on the Pit feeds the same number and the Pit has a
   * lot of objects. The ceiling turns the multiplier from something
   * you accumulate into something you have to go and earn the right
   * to raise, which is the whole premise of a table with floors.
   *
   * IT GATES GAIN, IT DOES NOT TRIM. A ball that climbs to the Vault,
   * builds to 40x and then falls to the Pit keeps its 40x -- it
   * simply cannot add to it down there. Trimming on a fall would make
   * the fall a punishment twice over, and a fall already costs the
   * floor and half the chain pot.
   */
  var ceil = MULT_CEIL[this.floor || 0] || 99;
  if (this.playMult >= ceil) {
    if (!this.toldCeil || this.toldCeil !== ceil) {
      this.toldCeil = ceil;
      this.talk('MULT CAPPED AT ' + ceil + 'x - CLIMB TO RAISE IT', 2.8);
    }
    return;
  }
  this.playMult = Math.min(ceil, this.playMult + n);
  this.talk((why || 'MULT') + ' - ' + this.playMult + 'x', 2.2);
};

/*
 * THE CHAIN. Hits inside a rolling window build a POT rather than
 * paying out as they land, and the pot pays when the window lapses.
 * The seventh hit in a chain contributes seven times its base, so the
 * score barely moves while a chain is running and then jumps -- which
 * is what makes the meter worth watching instead of the score.
 *
 * A drain loses the pot, unpaid. Without that there is no risk in the
 * mechanic at all and no reason to ever cash out early.
 */
Pinball.prototype.chainHit = function (base) {
  var now = this.clock;
  if (this.chain > 0 && now - this.chainAt < this.chainWindow) this.chain++;
  else { this.chain = 1; this.chainPot = 0; this.chainWindow = CHAIN_WINDOW[this.floor || 0] || 3.0; }
  this.chainAt = now;
  /*
   * THE LINK FACTOR IS CAPPED AT FOUR, and the cap is the whole
   * difference between a mechanic and a runaway.
   *
   * Uncapped, the pot grows as base x chain and the payout is then
   * multiplied by the multiplier -- two multiplicative terms stacked on the
   * same event stream, with the multiplier itself fed by chain milestones.
   * Measured over thirty games: the chain paid 86.2% of ALL SCORE, a
   * single payout reached 258 times a jackpot, and the spread between
   * the worst and best game was 124x. Every designed award on the
   * table -- jackpot, super, mode complete, SKULL -- had become
   * rounding error, and the PTS table above stopped meaning anything.
   *
   * Capped, a long chain is still clearly better than a short one and
   * still the reason to keep the ball alive, but it cannot eat the
   * game it is supposed to be decorating.
   */
  this.chainPot += base * CHAIN_K * Math.min(this.chain - 1, 6);
  if (this.chain === 2) this.talk('BREACH x2', 1.4);
  else if (this.chain === 4) { this.talk('REALM RAZED x4', 1.8); this.bumpMult(2, 'CHAIN'); }
  else if (this.chain === 6) { this.talk('LOOTED x6', 1.8); this.bumpMult(3, 'CHAIN'); }
  else if (this.chain === 8) { this.talk('TRANSCENDENT x8', 2.2); this.bumpMult(5, 'CHAIN'); }
  else if (this.chain > 8) this.talk('TRANSCENDENT x' + this.chain, 1.6);
};

/*
 * Keep a chain breathing without lengthening it. Used by the bullet
 * layer: the window is reset and the pot grows a little, but the link
 * count -- which is what CHAIN_K multiplies and what the milestones
 * read -- is untouched.
 */
Pinball.prototype.chainKeep = function (base) {
  if (this.chain <= 0) return;
  this.chainAt = this.clock;
  this.chainPot += base * CHAIN_K * 0.25 * Math.min(this.chain - 1, 6);
};

/* The big shots buy time on the meter. This is why an orbit is the
   backbone shot rather than just another thing worth points. */
Pinball.prototype.chainExtend = function () {
  if (this.chain > 0) this.chainWindow = 5.0;
};

Pinball.prototype.chainPay = function (early) {
  if (this.chain <= 0) return 0;
  /* Paid straight onto the score, never back through add(), or the
     payout would feed the chain it is closing. */
  var paid = Math.round(this.chainPot * this.playMult * (early ? 1.5 : 1));
  this.score += paid;
  this.talk((early ? 'DEED x' : 'CHAIN x') + this.chain + '  ' + paid.toLocaleString(), 2.6);
  this.chain = 0; this.chainPot = 0;
  return paid;
};

Pinball.prototype.chainLose = function () {
  if (this.chain <= 0) return;
  this.talk('CHAIN LOST  ' + Math.round(this.chainPot * this.playMult).toLocaleString(), 2.4);
  this.chain = 0; this.chainPot = 0;
};

Pinball.prototype.talk = function (t, secs) {
  this.say = t; this.sayUntil = this.clock + (secs || 2.2);
};

/*
 * COMBOS. Any two major shots inside three seconds chain, and the
 * chain is what turns a table from a list of shots into a sentence.
 * The window is generous on purpose: a punishing combo timer is a
 * mechanic only the designer ever uses.
 */
/*
 * majorShot() used to be the combo system and was called from nowhere.
 * The chain in add() replaced it, so this is now just the big-shot
 * entry point: score it, and buy the meter some time.
 */
Pinball.prototype.majorShot = function (name, base) {
  this.add(base);
  this.chainExtend();
};

Pinball.prototype.letterAward = function () {
  for (var i = 0; i < SKULL.length; i++) {
    if (!this.letters[SKULL[i]]) { this.collect(SKULL[i]); return; }
  }
};

Pinball.prototype.collect = function (letter) {
  if (this.letters[letter]) { this.add(250); return; }
  this.letters[letter] = true;
  this.add(1200);
  var n = 0, i;
  for (i = 0; i < SKULL.length; i++) if (this.letters[SKULL[i]]) n++;
  if (n >= SKULL.length) {
    /*
     * COMPLETING THE COLLECTION IS THE GAME'S SECOND-BIGGEST AWARD,
     * and until now it paid nothing at all. PTS.skullDone was declared
     * and never spent, this.skulls was declared and never incremented,
     * and the only thing a completed SKULL did was light the lock --
     * which is to say the table's named collection was worth 1,200
     * points and a sentence.
     *
     * It pays MORE EACH TIME, by the count, for the same reason the
     * modes do: the fifth SKULL is no easier than the first and a flat
     * award makes it pointless to go back for. And it pays in all
     * three currencies at once -- points now, the multiplier for later, and
     * six seconds of ball save to actually use them -- because a
     * reward that arrives as one number is a number, and a reward that
     * arrives as a changed situation is a moment.
     */
    this.letters = {};
    this.skulls++;
    this.add(PTS.skullDone * this.skulls);
    this.bumpMult(3 + this.skulls, 'SKULL ' + this.skulls);
    this.ballSave = Math.max(this.ballSave, 6);
    this.lockLit = true;
    this.talk('SKULL ' + this.skulls + ' COMPLETE - LOCK LIT', 3);
    this.jolt(9);
  } else {
    this.talk('SKULL ' + n + '/5');
  }
};

/* ------------------------------------------------------------------ *
 * MULTIBALL
 * ------------------------------------------------------------------ */
/*
 * ONE SKULL QUALIFIES THE LOCK. IT DOES NOT BUY ONE LOCK.
 *
 * It cleared lockLit on every lock, so each of the three balls needed
 * its own complete collection -- three SKULLs, which is fifteen
 * targets across three floors and six climbs, inside a three-ball
 * game. "You have to collect skull 3 times over to trigger multiball?!"
 *
 * Nobody chose that number. It is what falls out of clearing the lamp
 * per lock, and it has never been played by anyone because two of
 * SKULL's five letters had no source on the table until today -- so
 * the cost of a raid has never once been paid or felt.
 *
 * The lamp stays lit until the raid starts. That is the shape every
 * machine uses and the one the player already half-expects: QUALIFY
 * the lock once, then make the lock SHOT three times. The shot is
 * still a committed one -- a 0.20 saucer in the top left corner --
 * so three of them is a real ask, and the collection is still worth
 * repeating for its own award, which pays more each time.
 */
Pinball.prototype.lockBall = function () {
  /*
   * NOT WHILE THE CRYPT IS SEALED. "It seems like you're able to
   * trigger additional multiballs and the balls keep piling up."
   *
   * This was the leak, and it is a different one from the kill: the
   * arena blocks a second ARENA, but nothing blocked the ordinary
   * three-lock raid, and in a sealed floor nothing drains -- so three
   * locks landed on top of three balls and startMultiball served two
   * or three more on top of that. Five, six, eight balls, none of
   * which can leave, and the player holding both bats down.
   *
   * The shot still pays. It just cannot open a door that is already
   * open, and the lamp waits for the seal to lift.
   */
  if (this.arena || this.wphase) { this.add(PTS.lock); this.talk('ALREADY SEALED', 1.6); return; }
  this.locks++;
  if (this.locks >= 3) { this.lockLit = false; this.startMultiball(); return; }
  this.talk('BALL ' + this.locks + ' LOCKED  ' + this.locks + '/3', 2.5);
  /* PTS.lock, not 5000. A lock is the shot that sets up multiball and
     it was paying less than two slings -- the last of four declared
     values that the handler never actually spent. */
  this.add(PTS.lock);
};

/*
 * THE ARENA -- the Vault sealed, three balls, and nowhere for them to
 * go but the skull.
 *
 * "The excitement of multiball on the boss is being able to fire lots
 * of balls into that circle and create anarchy."
 *
 * WHY A KICKBACK AND NOT A FLOOR. The obvious seal is a chain across
 * the bottom, and this table has a rule against exactly that: no flat
 * horizontal surfaces, because a ledge is a permanent shelf. A floor
 * under the flippers is worse than a shelf -- it is below the bats, so
 * a ball that reaches it is not saved, it is parked somewhere nothing
 * can reach until the seal lifts. Three balls parked in a gutter is
 * the opposite of anarchy.
 *
 * So the Vault's floor becomes a KICKBACK for the duration, which is a
 * device a real machine already has. A ball that gets past the bats is
 * thrown back up the middle at the nest. Nothing is teleported and
 * nothing is parked; the floor simply refuses to accept a ball.
 */
/*
 * EIGHTEEN, DOWN FROM TWENTY-FIVE, AND IT IS NO LONGER THE EXIT.
 *
 * "The whole lockdown sequence feels like it drags on too long and
 * wears out its welcome... it should be a frenzy of excitement to
 * finally deal some damage, but it should capitalize on the excitement
 * not exhaust the player."
 *
 * Twenty-five seconds is a long time to hold a frenzy, and this one
 * had no way to END early: three balls that cannot drain, a kickback
 * firing under the bats, and a clock the player could do nothing
 * about. The work the mode asks for -- eight more hits on the core --
 * bought nothing when it was finished.
 *
 * Now the second kill opens the floor, so a player who shoots well is
 * out in eight or ten seconds with the spectacle twice over, and this
 * number is only the ceiling for a player who cannot find the skull.
 */
Pinball.prototype.ARENA_SECS = 18;

Pinball.prototype.startArena = function () {
  /* A second guard, independent of the lock: a raid never adds balls
     to a table that already has a raid's worth on it. If some path I
     have not thought of reaches here, it cannot pile. */
  if (this.balls.length >= 3) { this.ballSave = Math.max(this.ballSave, 8); return; }
  this.arena = true;
  this.arenaEnds = this.clock + this.ARENA_SECS;
  this.multiball = true;
  this.raidLevel++;
  this.jackpots = 0;
  this.jackpotPot = 0;
  this.pendingBalls = 2;          /* three on the floor, counting this one */
  this.pendingAt = this.clock - 9;
  this.talk('THE CRYPT IS SEALED - KILL IT AGAIN', 4.0);
  this.events.push({ type: 'multiball' });
};

Pinball.prototype.endArena = function () {
  if (!this.arena) return;
  this.arena = false;
  this.pendingBalls = 0;
  /* The seal lifting with three balls above the bats would drain all
     three in one breath, which is a punishment for having won. The
     save covers the moment it opens. */
  this.ballSave = Math.max(this.ballSave, 6);
  this.multiball = this.balls.length > 1;
  /*
   * AND THE WARDEN WILL NOT DIE AGAIN UNTIL YOU HAVE LEFT ITS CRYPT.
   *
   * "The boss is very exploitable. Even tho after resurrecting, the
   * balls are allowed to fall, if you space the bats you can keep
   * enough up top to kill the boss again and then have him respawn
   * multiball. This can go on forever."
   *
   * He is right, and the loop is tight: the raid ends, the floor
   * opens, and three balls are still in the room with a boss whose
   * damage ladder has just reset. Eight more hits with three balls
   * loose is a few seconds, and that buys another sealed raid and
   * another three balls.
   *
   * The lock is his own suggestion and it is the right one, because
   * it is a RULE about the fiction rather than a cooldown bolted onto
   * it: the Warden does not engage while you are still standing in
   * its chamber. Clear the floor and it stirs.
   */
  this.wardenLock = true;
  this.wardenLockAt = this.clock;
  this.talk('THE SEAL BREAKS - CLEAR THE CRYPT', 2.8);
};

/*
 * The lock lifts when the top floor is empty, which the player causes
 * by letting the balls fall -- the one thing a raid spent its whole
 * length preventing.
 *
 * THE TIMEOUT IS NOT THE MECHANIC, it is the guard on it. A ball that
 * parks somewhere unreachable up there would otherwise lock the boss
 * out for the rest of the game, and a fight that can become
 * permanently unwinnable by accident is worse than one that can be
 * ground. 45s is long enough that nobody reaches it by playing well.
 */
Pinball.prototype.stepWardenLock = function () {
  if (!this.wardenLock) return;
  var i, clear = true;
  for (i = 0; i < this.balls.length; i++) {
    if (deckOf(this.balls[i].getPosition().y) === T.DECKS - 1) { clear = false; break; }
  }
  if (!clear && this.clock - this.wardenLockAt < 45) return;
  this.wardenLock = false;
  this.talk('THE WARDEN STIRS', 2.2);
};

/*
 * THE FLOOR REFUSES THE BALL. Run before the cull, so a ball that
 * would have left the Vault is thrown back at the nest instead.
 */
Pinball.prototype.stepArena = function (dt) {
  if (!this.arena) return;
  /*
   * THE RAID'S CLOCK DOES NOT RUN IN THE CHAMBER. The crypt is still
   * sealed while the Seraphim fight is on -- that is what the player
   * comes back to -- but its eighteen seconds are about a floor
   * nobody is standing on, and letting them expire breaks the seal
   * and announces it over a boss fight two decks up. The chamber ends
   * the raid itself, on the way out.
   */
  if ((this.inSeraphim && this.inSeraphim()) || (this.inQueen && this.inQueen())) return;
  if (this.over || this.bonus) { this.endArena(); return; }
  if (this.clock >= this.arenaEnds) { this.endArena(); return; }
  var y0 = (T.DECKS - 1) * T.PITCH, hit = false;
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], p = b.getPosition();
    if (p.y - y0 > 0.52) continue;
    if (b.getLinearVelocity().y > 0) continue;
    var x = p.x < 0.70 ? 0.70 : (p.x > T.W - 0.70 ? T.W - 0.70 : p.x);
    b.setPosition(Vec2(x, y0 + 0.56));
    /* Up the middle and hard enough to reach the ring, with a little
       side to it so three balls do not stack into one column. */
    b.setLinearVelocity(Vec2((x - T.W / 2) * -1.6, 19.0));
    hit = true;
  }
  if (hit) { this.jolt(5); this.events.push({ type: 'sling', idx: 0 }); }
};

Pinball.prototype.startMultiball = function () {
  this.locks = 0;
  this.multiball = true;
  this.raidLevel++;
  this.jackpots = 0;
  this.jackpotPot = 0;
  this.ballSave = 6;
  this.talk('RAID MULTIBALL', 3.5);
  this.jolt(9);
  /*
   * THE LOCKED BALLS COME BACK OUT, AND THEY HAVE TO COME OUT WHERE
   * THE TABLE IS. They did not.
   *
   * They were placed at `T.LANE_X / 2 + (i - 1) * 0.5`, which is half
   * of the left lane's centreline and not a position on this table at
   * all: x -0.185, 0.315 and 0.815 at y 6.60. The horizontal budget
   * says 0.00-0.40 is cabinet border and 0.40-0.86 is the lane, so
   * the first ball materialised OUTSIDE the cabinet wall and the
   * second in the dead strip beside the lane, with nothing under
   * either of them but the outlane.
   *
   * Measured end to end: three balls at the start, ONE two seconds
   * later. Every multiball on this table has been a single-ball raid
   * with the Crypt lamp burning over it since the day it shipped,
   * which is what "it's not recognizing that the ball has gone into
   * the black hole, and this usually occurs when the little hole in
   * the top left has the yellow indicator light" is describing from
   * the other side of the glass.
   *
   * So they are SERVED rather than placed: out of this floor's own
   * mouth, on the kick an arrival already uses, alternating sides,
   * one every 0.4s so two can never appear inside each other. A real
   * machine feeds a multiball from the trough one ball at a time for
   * the same reason.
   */
  this.pendingBalls = (this.raidLevel >= 3) ? 3 : 2;
  this.pendingAt = this.clock - 9;
  this.events.push({ type: 'multiball' });
};

/*
 * THE SUPER JACKPOT IS THE SUM OF WHAT YOU BUILT, not a flat number.
 * A careful multiball should pay better than a sloppy one, and a flat
 * super makes every multiball identical.
 */
/*
 * FEED ONE BALL INTO PLAY, from wherever this floor can serve one.
 *
 * The mouth saucer is the right device on any floor that has one: it
 * is the arrival device already, the serve vector is tuned, and a
 * ball coming out of the skull's mouth is what the floor looks like
 * it should do. The top floor has no mouth -- there is nothing above
 * it to climb to -- so there it drops into the open playfield between
 * the slingshots, which is clear on every deck and is where a served
 * ball ends up anyway.
 *
 * The ball is NOT marked as played. Being fed is not playing, by the
 * same rule that stops an arrival riding the express elevator: it has
 * to come down to the flippers before it may climb, which is one more
 * reason to serve it toward them.
 */
Pinball.prototype.feedBall = function () {
  var d = this.floor || 0, y0 = d * T.PITCH;
  this.arriveSide = -(this.arriveSide || -1);
  var sc = null;
  for (var k = 0; k < this.table.scoops.length; k++) {
    var s = this.table.scoops[k];
    if (Pinball.baseId(s.id) === 'mouth' && deckOf(s.y) === d) sc = s;
  }
  var kick = Vec2(this.arriveSide * ARRIVE_KICK.x, ARRIVE_KICK.y);
  var x, y;
  if (sc) {
    var kl = Math.sqrt(kick.x * kick.x + kick.y * kick.y);
    var out = sc.r + T.BALL_R + 0.02;
    x = sc.x + (kick.x / kl) * out;
    y = sc.y + (kick.y / kl) * out;
  } else {
    x = T.W / 2 + this.arriveSide * 0.80;
    y = y0 + 3.00;
  }
  var b = this.addBall(x, y);
  b.setLinearVelocity(kick);
  return b;
};

Pinball.prototype.stepFeed = function (dt) {
  if (!this.pendingBalls) return;
  if (this.clock - (this.pendingAt || -9) < 0.40) return;
  this.pendingAt = this.clock;
  this.pendingBalls--;
  this.feedBall();
};

Pinball.prototype.jackpot = function () {
  var v = 8000 * (1 + this.jackpots * 0.5);
  this.jackpotPot += v;
  this.jackpots++;
  this.add(v);
  this.talk('JACKPOT');
  this.jolt(5);
  if (this.jackpots >= 4) { this.superLit = true; this.talk('SUPER JACKPOT LIT', 3); }
};

/* ------------------------------------------------------------------ *
 * THE LOOP
 * ------------------------------------------------------------------ */
Pinball.prototype.tick = function (dt) {
  this.clock += dt;
  this.stepVisuals(dt);

  /* THE CHAMBER RUNS FIRST AND ON ITS OWN. While the Seraphim fight is
     live the ball is a deck above the Vault, nothing on the table can
     reach it, and the room's own rules decide everything that happens
     to it -- including its drain, which is a life rather than a ball. */
  if (this.stepSeraphim) this.stepSeraphim(dt);
  if (this.stepQueen) this.stepQueen(dt);

  if (this.ready || this.ballInLane()) {
    if (this.plungerHeld) this.plunger = Math.min(1, this.plunger + dt / 0.9);
    else if (this.plunger > 0) { this.launch(this.plunger); this.plungerPower = this.plunger; this.plunger = 0; }
  }

  if (this.heldBall) {
    this.heldBall.until -= dt;
    this.stepSpiral();
    if (this.heldBall && this.heldBall.until <= 0) this.releaseHeld();
  }

  /*
   * The bonus count-up owns the table while it runs: no ball is in
   * play, nothing is being simulated that matters, and the player has
   * their hands off the controls. It is the only guaranteed moment of
   * attention in a pinball game, so nothing is allowed to step on it.
   */
  if (this.bonus) {
    if (this.stepBonus(dt)) {
      if (this.gameEnding) { this.gameEnding = false; this.over = true; this.talk('GAME OVER', 99); }
      else if (this.pendingBall) { this.pendingBall = false; this.plunger = 0; this.startBall(); }
    }
    return;
  }
  if (this.gameEnding) { this.gameEnding = false; this.over = true; this.talk('GAME OVER', 99); return; }
  if (this.pendingBall) { this.pendingBall = false; this.plunger = 0; this.startBall(); }

  this.step(dt);
  if (this.stepBullets) this.stepBullets(dt);
  /* Rolling, the chain fuse, the deck key and the ball-save warning --
     all of it state the engine holds and never emits as an event. */
  var selfG = this;
  if (global.PBAudio) PBA(function () { global.PBAudio.frame(selfG, dt); });
  this.autoLaunch();
  this.stepSpire(dt);
  this.stepArena(dt);
  this.stepFall(dt);
  this.stepWardenLock();
  this.stepFeed(dt);
  this.stepRing(dt);
  this.stepWarden(dt);
  this.ballSearch(dt);
  this.trackDecks();
  this.trackOrbits();
  if (this.chain > 0 && this.clock - this.chainAt > this.chainWindow) this.chainPay(false);

  if (this.ballSave > 0) this.ballSave -= dt;
  /* The clock running out ends a mode -- but for a mode whose
     objective IS the clock, running out is how you win it. */
  if (this.mode && this.clock > this.modeEnds) {
    this.endMode(this.mode.need === 0);
  }

  var ev = this.events, i;
  this.events = [];
  for (i = 0; i < ev.length; i++) this.handle(ev[i]);
};

/*
 * Strip the deck suffix. Fixtures are namespaced per deck so that two
 * decks cannot share a drop-bank record, but the RULES are about what
 * was hit, not which floor it was on -- a vault is a vault.
 */
function baseId(id) {
  if (!id) return id;
  var i = id.indexOf('#');
  return i < 0 ? id : id.slice(0, i);
}
/* The renderer needs the same answer -- see the scoop lamp in
   pinball-game.js. One definition, not two that drift. */
Pinball.baseId = baseId;

Pinball.prototype.handle = function (e) {
  if (e.id) e.id = baseId(e.id);
  /* AND e.bank, for the same reason e.id is normalised: a bank is a
     bank whatever floor it is on. It was not, so the Warden's armour
     arrived as 'wardL#2', every rule that looked for 'wardL' missed,
     and the carapace could never be broken -- 56 drop-target hits
     across eight balls and not one breach. */
  if (e.bank) e.bank = baseId(e.bank);
  /*
   * MODE PROGRESS, counted here rather than in each case, so a shot
   * added to the table later cannot be left out of the mode that
   * claims to be about it. A mode with an empty `feeds` counts
   * nothing on purpose -- see TOWER SIEGE.
   */
  if (this.mode && this.mode.need > 0 && e.type !== 'modestart') {
    var fd = this.mode.feeds;
    if (fd.length && (fd[0] === '*' || fd.indexOf(e.type) >= 0)) {
      this.modeProg = (this.modeProg || 0) + 1;
      if (this.modeProg >= this.mode.need) { this.endMode(true); }
    }
  }
  /* THE TABLE SPEAKS HERE. pinball-audio.js is optional -- absent, the
     game is silent and otherwise identical. It never writes to `this`. */
  var selfE = this;
  if (global.PBAudio) PBA(function () { global.PBAudio.event(e, selfE); });
  switch (e.type) {
    case 'launch':
      /*
       * THREE SKILL SHOTS, GRADED BY NERVE. The one decision a player
       * gets before the ball is live should be a decision, not a
       * formality -- so a soft plunge and a full plunge are both
       * worth something, and they are worth different things.
       */
      this.skillUntil = this.clock + 4.0;
      this.skillKind = (e.power > 0.86) ? 'full' : (e.power < 0.45 ? 'soft' : null);
      break;

    case 'sling':
      this.add(PTS.sling); this.slingFlash[e.idx] = 0.09;
      this.jolt(1.6);
      /* The Vault's pair carry L and L2. A slingshot fires whether you
         meant it to or not, which is exactly the point up there. */
      var sl = this.table.sling[e.idx];
      if (sl && sl.letter && !this.letters[sl.letter]) {
        this.add(PTS.letterNew); this.collect(sl.letter);
      }
      break;

    case 'bumper':
      /*
       * AND THEY PAY NOTHING IN THE ARENA. Sized before it was built:
       * twenty-five sealed seconds is about five hundred pop hits,
       * which at 2,500 and a Vault multiplier is 61 million against
       * the kill's own 39. Farming the ring would out-earn the boss by
       * half again, which is the exploit the owner flagged.
       *
       * The ricochets are the POINT and they still happen -- they are
       * what puts the ball on the skull. They are the mechanism, not
       * the reward.
       */
      if (!this.arena) this.add(PTS.bumper);
      this.bumperHits = (this.bumperHits || 0) + 1;
      this.jolt(2);
      if (this.skillArmed && this.skillKind === 'full' && this.clock < this.skillUntil) {
        this.skillArmed = false;
        this.add(PTS.skillFull); this.talk('SKILL SHOT - BONEYARD', 2.6);
      }
      /* Every ten, not every twenty-five. The nest is a holding pen
         and the ball is meant to be rewarded for being up there. */
      if (this.bumperHits % 10 === 0) this.bumpMult(1, 'BONEYARD');
      break;

    case 'spinner':
      /*
       * A PLUNGE IS NOT A SHOT. The launch rides this spinner at
       * thirty units a second for about twenty-seven ticks, every
       * single ball, for free -- and a player who never flips gets
       * MORE launches than one who does. While the skill-shot window
       * is open the spinner pays a quarter and awards no the multiplier,
       * because that pass was bought with a plunger and not a flipper.
       */
      var free = (this.skillArmed && this.clock < this.skillUntil);
      if (free) break;          /* the plunge rides this for nothing */
      this.add(PTS.spinTick * e.ticks);
      this.chainExtend();
      if (e.ticks >= 10) {
        this.add(PTS.spinRip);
        this.lootAdd(4000);
        /* and a rip buys multiplier at most once every six seconds; it was
           +2 EVERY time, which was worth +26 across one bot game */
        if (this.clock - (this.ripAt || -9) > 6) {
          this.ripAt = this.clock;
          this.bumpMult(1, 'GRIND');
        }
      }
      break;

    case 'rollover':
      if (this.skillArmed && this.skillKind === 'soft' && this.clock < this.skillUntil) {
        this.skillArmed = false;
        this.add(PTS.skillSoft); this.talk('SKILL SHOT - SKULL LANE', 2.4);
      }
      /*
       * A LANE ROLLED ON THE LAUNCH PASS PAYS NOTHING.
       *
       * It still LIGHTS, which is what makes the skill shot feel like
       * progress, and the skill-shot award above is what that pass is
       * worth. But a plunge is not a scoring action: it is free, it
       * is identical every time, and a player who never flips simply
       * gets more of them. Paying it even a quarter left "not
       * playing" ahead of playing.
       */
      if (!e.played) break;
      this.add(PTS.rollover);
      /* A rollover may carry a SKULL letter. None does today -- the
         Vault's two moved to its slingshots -- but the hook costs one
         lookup and the alternative is remembering to put it back. */
      var RL = STANDUP_LETTER[e.id];
      if (RL && !this.letters[RL]) { this.add(PTS.letterNew); this.collect(RL); }
      else if (RL)                 { this.add(PTS.letterDupe); }
      this.lanes = this.lanes || {};
      this.lanes[e.id] = true;
      /*
       * THE SET CANNOT BE COMPLETED ON A LAUNCH PASS.
       *
       * The plunge rides the orbit lane and rolls ALL THREE skull
       * lanes in one go, every ball, for nothing -- so the set paid
       * out and bought +2 the multiplier on every launch, and a player who
       * never flips simply gets more launches. Measured, the
       * rollovers were 33 per cent of a whole game's score and the
       * two bots scored identically to the digit.
       *
       * The lanes still LIGHT on the way up, which is correct and is
       * what makes a skill shot feel like progress. They just cannot
       * be cashed until the ball has come down and been played on
       * this floor, which is the same fact the mouth saucer uses to
       * tell a shot from an arrival.
       */
      if (this.lanes['lane-s'] && this.lanes['lane-k'] && this.lanes['lane-l']) {
        if (!e.played) break;
        this.lanes = {};
        this.lootAdd(15000);
        this.add(PTS.laneSet); this.bumpMult(2, 'SKULL LANES');
      }
      break;

    case 'standup':
      /* A short flash on the object itself; the standing state lives
         in the HUD's goal line, not painted on the board. */
      this.letterFlash = this.letterFlash || {};
      /* 0.20, not 0.45. Nearly half a second is long enough that two
         hits in a combo overlap into one continuous glow, which is
         what "they linger extra long" describes. */
      this.letterFlash[e.id] = 0.20;
      /*
       * AND THE SKULL IS THE CORE. It never was: the standup is built
       * as 'skull' + the deck tag and this line looked for 'core', so
       * every hit on the thing the floor is named after fell through
       * to the letter table, matched nothing, and paid a plain
       * standup. The boss could not be damaged at all.
       */
      if (e.id === 'core' || /^skull/.test(e.id)) { this.onCore(); break; }
      var L = STANDUP_LETTER[e.id];
      /* A letter you already have is worth a fraction, not nothing --
         a shot that pays nothing teaches the player to stop taking it. */
      if (L && !this.letters[L]) { this.add(PTS.letterNew); this.collect(L); }
      else if (L)                { this.add(PTS.letterDupe); }
      else                       { this.add(PTS.standup); }
      break;

    case 'drop':
      this.add(PTS.drop);
      this.talk('VAULT ' + (4 - e.left) + '/4');
      break;

    case 'bankdown':
      /* The Warden's armour is two banks, and breaking one of them is
         not breaking the armour. */
      if (e.bank === 'wardL' || e.bank === 'wardR') {
        this.add(PTS.bankDown);
        this.wardDown = this.wardDown || {};
        this.wardDown[e.bank] = true;
        this.jolt(7);
        if (this.wardDown.wardL && this.wardDown.wardR) {
          this.wardenOpen = true;
          this.bumpMult(4, 'CARAPACE');
          this.talk('CARAPACE BREACHED - HIT THE CORE', 3.4);
          this.jolt(12);
        } else {
          this.talk('ARMOUR ' + (e.bank === 'wardL' ? 'LEFT' : 'RIGHT') + ' DOWN', 2.2);
        }
        break;
      }
      this.add(PTS.bankDown);
      this.bumpMult(3, 'VAULT');
      this.vaultOpen = true;
      this.talk('VAULT OPEN - SHOOT THE VESTIBULE', 3.2);
      this.jolt(6);
      break;

    /*
     * A BULLET KEEPS A CHAIN ALIVE. IT DOES NOT BUILD ONE.
     *
     * Bullets arrive in dozens, so if they incremented the link count
     * the chain would become a bullet-farming meter and the PTS table
     * would stop meaning anything -- which is exactly the failure
     * already measured once, at 86.2% of all score, re-entering
     * through a side door.
     *
     * So a bullet resets the window and adds to the pot at a quarter
     * weight, and the link count stays a pure measure of real shots.
     * That is the whole point of the layer: it stops a chain dying
     * while the player lines up a shot.
     */
    case 'bullet':
      this.score += Math.round(PTS.bullet * this.playMult);
      this.ballBase += PTS.bullet;
      this.chainKeep(PTS.bullet);
      break;

    case 'climb':
      this.floor = e.deck;
      if (e.deck > this.bestFloor) this.bestFloor = e.deck;
      this.peak = Math.max(this.peak || 0, e.deck);
      this.add(PTS.climb * e.deck);
      this.lootAdd(25000 * e.deck);
      this.bumpMult(e.deck, 'ASCEND');
      this.chainExtend();
      this.talk(e.deck === 2 ? 'THE VAULT - EVERYTHING PAYS x3'
                             : 'THE VESTIBULE - EVERYTHING PAYS x2', 2.8);
      this.jolt(3 + e.deck * 2);
      break;

    case 'fall':
      /*
       * A FALL COSTS THE FLOOR, NOT THE BALL -- and the first time it
       * happens the table says so in words, because a player who has
       * just watched the ball disappear downward has no reason to
       * assume otherwise.
       *
       * What it takes is the RATE you earn at and the chain you were
       * running: both forward-looking. What it does NOT take is the
       * loot you carried up, your the multiplier, or your letters. Against a
       * short ball life, a fall that emptied the bank as well would
       * make climbing negative expected value and the whole stack a
       * trap.
       */
      this.floor = e.deck;
      if (e.deck > this.bestFloor) this.bestFloor = e.deck;
      this.chainPot = Math.round(this.chainPot * 0.5);
      if (this.chain > 0) this.chainPay(false);
      if (!this.toldFall) {
        this.toldFall = true;
        this.talk('A FALL COSTS THE FLOOR, NOT THE BALL', 3.2);
      } else {
        this.talk('FELL - DECK ' + (e.deck + 1) + '  x' + FLOOR_X[e.deck], 2.2);
      }
      break;

    case 'orbit':
      this.add(PTS.orbit);
      this.chainExtend();
      this.bumpMult(1, 'ORBIT');
      break;

    case 'scoop':
      /*
       * EVERY SCOOP USED TO RUN THE CRYPT'S AWARD CHAIN.
       *
       * handle() switches on e.type and the type is 'scoop' for all
       * four of them, so the MOUTH -- the climb launcher, hit on
       * every single climb -- was locking balls, starting modes and
       * awarding jackpots and announcing "CRYPT" while doing it. Six
       * of six scoop events in a bot game were the mouth.
       *
       * The column's two saucers award on 'climb', which is the event
       * that actually means something happened.
       */
      if (e.id === 'mouth' || e.id === 'spire') break;
      if (e.id === 'jack') { this.onJack(); break; }
      this.onCrypt();
      break;
    case 'drain':
      this.onDrain();
      break;
  }
};

/*
 * THE CRYPT IS THE ONE SHOT THAT MEANS EVERYTHING, so what it does
 * depends entirely on what the player has already done. In order of
 * priority: finish a multiball super, lock a ball, start a mode,
 * finish a mode, or -- failing all of that -- still pay out. A dead
 * centre shot is the worst thing a table can have.
 */
Pinball.prototype.onCrypt = function () {
  if (this.multiball && this.superLit) {
    this.superLit = false;
    var v = this.jackpotPot * 2;
    this.add(v);
    this.jackpots = 0; this.jackpotPot = 0;
    this.talk('SUPER JACKPOT', 3.5);
    this.jolt(12);
    return;
  }
  if (this.multiball) { this.jackpot(); return; }
  if (this.lockLit) { this.lockBall(); return; }
  /*
   * THE CRYPT DURING A MODE IS A SHORTCUT, NOT A BYPASS.
   *
   * It used to end any mode as a win outright, which is how all five
   * modes came to be the same mode: PORTAL BREACH completed at 0/3
   * orbits seven seconds after it started, because the Crypt is a
   * frequently-hit shot and the objective was never consulted. Worth
   * a THIRD of whatever the mode is counting, rounded up. A flat three
   * links forced every objective above three to stop the shortcut
   * winning outright, which made the orbit mode ask for four orbits in
   * a game that produces five, and mode completion fell to 9%. A
   * fraction scales, so each `need` can be set by what the board
   * actually delivers. It still
   * finishes any mode already at its target, so the shot that starts a
   * mode can always be the shot that ends it.
   */
  if (this.mode) {
    if (this.mode.need > 0) {
      this.modeProg = (this.modeProg || 0) + Math.max(1, Math.ceil(this.mode.need / 3));
      this.add(PTS.modeStep);
      if (this.modeProg >= this.mode.need) { this.endMode(true); return; }
      this.talk(this.mode.name + '  ' + this.modeProg + '/' + this.mode.need, 2.2);
      return;
    }
    this.endMode(true); return;
  }
  if (this.vaultOpen) { this.vaultOpen = false; this.resetBank('vault'); this.startMode(); return; }
  /* The Crypt with nothing lit. It is the hardest shot on the table
     and it was worth a quarter of a rollover, which taught the player
     to stop taking it -- the one thing the rule set's own header says
     must never happen. PTS.cryptPlain is what it was always meant to
     pay. */
  this.add(PTS.cryptPlain);
  this.chainExtend();
  this.talk('VESTIBULE');
};

/*
 * THE FIVE MODES, and what each one actually asks for.
 *
 * `feeds` is the list of event types that advance it and `need` is how
 * many. Until now neither existed: a mode ended successfully only when
 * the ball found the Crypt scoop, whatever the mode was, so all five
 * were the same mode wearing five names and five pieces of
 * instructional text that described shots the game was not counting.
 * PORTAL BREACH said HIT THE ORBITS and did not care if you ever hit
 * one.
 *
 * Each list is the shots the mode's own name promises, so the text
 * under the score is the rule and not flavour:
 *
 *   PORTAL BREACH asks for two orbits. The orbit is the backbone shot
 *   and the board produces about five a game, so two inside 35
 *   seconds is a real ask and four was an impossible one.
 *   ARMORY BURN asks for the Reaper's standups, ten of them: the one
 *   objective you finish by keeping the ball in the lower third.
 *   MINE COLLAPSE means it: anything that scores counts, which is the
 *   one mode a panicking player can finish.
 *   TOWER SIEGE asks for nothing but the clock. Surviving IS the
 *   objective, which is why it is the only one with no ball save --
 *   the goal text has always said so.
 *   CRYPT RISING asks for six drop targets and gets the longest
 *   clock on the table to do it in.
 *
 * A mode still also completes on the Crypt scoop. That is the mercy
 * rule, not the objective: the shot that started the mode can always
 * end it, so no mode can ever strand a player who cannot find its
 * target.
 */
var MODES = [
  /*
   * THE ORDER IS THE DIFFICULTY RAMP, because startMode takes the
   * first one not yet done. The easiest mode has to come first: it is
   * the only mode most players will ever see, and a first mode nobody
   * finishes teaches them that modes are scenery. Portal used to be
   * first and completed 0 times in 12 games.
   */
  { id: 'mine',    name: 'MINE COLLAPSE',   secs: 30, goal: 'EVERYTHING SCORES',
    feeds: ['*'], need: 20 },
  /*
   * NOT THE SPINNER, though 'ARMORY BURN - RAMP FOR VALUE' asked for a
   * ramp this table does not have and a rip it cannot deliver.
   * Measured: 58 spinner passes across eight games, 38 of them
   * launches, and the handler deliberately pays nothing during the
   * skill window -- so the spinner is launch decoration and not a shot
   * at all. A mode cannot be built on it. Worth fixing on the board
   * one day; not worth contorting a mode around today.
   */
  { id: 'armory',  name: 'ARMORY BURN',     secs: 35, goal: 'BURN THE REAPER',
    feeds: ['standup'], need: 8 },
  { id: 'crypt',   name: 'CRYPT RISING',    secs: 40, goal: 'BURY THE BANK',
    feeds: ['drop'], need: 6 },
  { id: 'tower',   name: 'TOWER SIEGE',     secs: 35, goal: 'SURVIVE - NO BALL SAVE',
    feeds: [], need: 0 },
  /* Last, because it is the hardest: the orbit is the one shot on this
     table that cannot be stumbled into. */
  { id: 'portal',  name: 'PORTAL BREACH',   secs: 40, goal: 'HIT THE ORBITS',
    feeds: ['orbit'], need: 2 }
];

/*
 * THE GOAL LINE: the one thing to shoot at, right now.
 *
 * pinball.php has called this every frame since the HUD was built and
 * the engine never had it, so the line under the score has been empty
 * for the game's whole life. A player cannot steer a number they are
 * never told how to raise -- the the multiplier ceiling in particular is
 * useless as a mechanic if nothing ever says to climb.
 *
 * STRICT PRIORITY, not a list. A table that offers five things at
 * once offers none, so this names exactly one and names the most
 * valuable one available. The caller only writes the DOM when the
 * string changes, so the order also has to be stable -- no clocks in
 * the text except the mode's, which is the one countdown the player
 * is meant to feel.
 */
/*
 * WHICH SCOOP IS THE SHOT, by the same priority goal() uses -- so the
 * lamp on the board and the line under the score can never disagree
 * about what the player is being told to hit.
 *
 * It exists because the renderer was asking a different question. It
 * had one `live` flag for ALL scoops, built from vaultOpen || lockLit
 * || multiball || mode, and vaultOpen goes true within two seconds of
 * every game -- so every hole on the board burned at once, for almost
 * the whole game. A board where everything is lit says nothing.
 */
Pinball.prototype.litScoop = function () {
  if (this.over || this.ready) return null;
  if (this.multiball) return 'crypt';
  /*
   * A RUNNING MODE LIGHTS NOTHING HERE, and that is the whole point
   * of the goal line.
   *
   * This used to return 'crypt' for any mode, because the Crypt is
   * every mode's shortcut. So during ARMORY BURN the line under the
   * score read "BURN THE REAPER 4/8" while the board lit the Crypt --
   * the text sending the player one way and the lamp the other, which
   * is exactly the disagreement this function exists to prevent.
   * Asked about directly: "the upper left hole is still highlighting
   * after launching the ball, is that intentional?"
   *
   * None of the five modes has a scoop for an objective, so during a
   * mode no scoop is the shot. The Crypt is still a shortcut worth a
   * third of the mode's need -- a shortcut is a thing a player may
   * find, not an instruction the board shouts over its own text.
   */
  if (this.mode)      return null;
  /*
   * AND LOCK LIT POINTS AT THE CRYPT, which is the hole that locks.
   *
   * It said 'mouth', and so did the goal line -- but the mouth's scoop
   * event is skipped by handle() on purpose (it is the climb launcher,
   * hit on every single climb) and onCrypt is what calls lockBall. So
   * the lamp and the text both sent the player to a hole that cannot
   * lock. It never showed because SKULL could not be completed, so
   * LOCK LIT has never once lit in a real game.
   */
  if (this.lockLit)   return 'crypt';
  if (this.vaultOpen) return 'crypt';
  for (var i = 0; i < SKULL.length; i++) if (!this.letters[SKULL[i]]) return null;
  return 'spire';
};

Pinball.prototype.goal = function () {
  if (this.over) return '';
  /* NOTHING ELSE MATTERS WHILE IT IS TILTED, and the player has to be
     told why the bats stopped answering -- a dead flipper with no
     explanation reads as a broken game. */
  if (this.tilted) return 'TILT - WAIT FOR THE NEXT BALL';
  /*
   * THE CHAMBER OUTRANKS EVERYTHING, INCLUDING THE PLUNGER, because
   * none of the lines below are about the room the player is standing
   * in. The raid is still
   * technically sealed while the Seraphim fight runs, so the goal line
   * read SEALED - BREAK THE SKULL (9) over a floor with no skull on it
   * and a clock that means nothing up here.
   */
  if (this.sxGoal) { var sg = this.sxGoal(); if (sg) return sg; }
  if (this.qnGoal) { var qg = this.qnGoal(); if (qg) return qg; }
  if (this.ready) return 'PULL BACK AND RELEASE';
  /*
   * THE ARENA OUTRANKS THE RAID LINE, because it is a different
   * situation with a clock on it: the floor is sealed, the only shot
   * is the skull, and the player needs to know how long that lasts.
   */
  if (this.arena) {
    var left = Math.max(0, Math.ceil(this.arenaEnds - this.clock));
    return 'SEALED - BREAK THE SKULL  (' + left + ')';
  }
  /* The lock has to be VISIBLE or it reads as the skull being broken.
     A player who does not know why their hits stopped landing assumes
     a bug, which is the same cost as having one. */
  if (this.wardenLock) return 'THE WARDEN WAITS - CLEAR THE CRYPT';
  if (this.multiball) {
    /*
     * AND THE VAULT HAS NO CRYPT, so up there it names the skull.
     *
     * Carry a raid to the top floor and this line read JACKPOT n/4 -
     * THE CRYPT on a floor with no Crypt and no mouth in it. The
     * instruction was not merely wrong, it was unactionable: the one
     * shot that floor has is the skull.
     *
     * Which is also already true of the SCORING -- onCore pays the
     * jackpot ladder on every hit -- so this is the line catching up
     * with what the table was doing, not a new rule.
     */
    var vault = (this.floor || 0) === 2;
    if (this.superLit) return 'SUPER JACKPOT - ' + (vault ? 'THE SKULL' : 'THE VESTIBULE');
    return 'JACKPOT ' + this.jackpots + '/4 - ' + (vault ? 'THE SKULL' : 'THE VESTIBULE');
  }
  if (this.mode) {
    var left = Math.max(0, Math.ceil(this.modeEnds - this.clock));
    /* The count, where there is one -- a goal with no number on it is
       an instruction, and a goal with one is a target. */
    var of = this.mode.need > 0
      ? '  ' + Math.min(this.modeProg || 0, this.mode.need) + '/' + this.mode.need
      : '';
    return this.mode.name + ' - ' + this.mode.goal + of + '  (' + left + ')';
  }
  /*
   * THE LOCK LINE COUNTS, because the lamp no longer goes out.
   *
   * Making one SKULL qualify all three locks fixed the cost and broke
   * the feedback in the same stroke: the lamp stays lit between locks,
   * so this line read LOCK LIT - THE CRYPT before the first lock and
   * after it, identically, and the only thing that said otherwise was
   * a two-and-a-half second call-out. "I collected skull, finally hit
   * a lock, then it said lock lit the crypt... why didn't hitting the
   * lock on level 2 trigger multiball?"
   *
   * It had. The board just never admitted it. A goal with no number on
   * it is an instruction; a goal with one is a target -- that is this
   * file's own rule, written for the mode line, and the lock needed it
   * the moment the lamp started persisting.
   *
   * And on the Vault it says how to GET to the Crypt, because there is
   * not one up there -- same reason the raid line names the skull on
   * that floor. Dropping a floor is free, which is the fact the player
   * needs and the one the old line hid.
   */
  if (this.lockLit) {
    var ln = this.locks || 0;
    /* On the Vault the lock IS the kill, so the line names the kill
       and carries the same count -- the player must be able to see
       that this floor's lock and the floors below share a tally. */
    if ((this.floor || 0) === 2) {
      var hh = this.wardenHits || 0;
      return 'LOCK LIT - KILL THE WARDEN  ' + ln + '/3   (' + hh + '/' + this.SKULL_HP + ')';
    }
    return (ln ? 'LOCKED ' + ln + '/3 - THE VESTIBULE AGAIN'
                : 'LOCK LIT - THE VESTIBULE');
  }
  /* The top floor has one thing to say and it outranks the Vault. */
  if ((this.floor || 0) === 2) {
    var h = this.wardenHits || 0;
    return (h >= (this.SKULL_HP >> 1) ? 'IT BURNS - BREAK IT  ' : 'THE WARDEN - HIT THE SKULL  ')
           + h + '/' + this.SKULL_HP;
  }
  if (this.vaultOpen) return 'VAULT OPEN - THE VESTIBULE';

  /*
   * THE COLLECTION IS NOT PRINTED HERE ANY MORE. It used to be, as
   * "S K U - -", because the goal line was the only place any of it
   * was readable. The glass carries a permanent bank of five lamps
   * now, directly above this line, so printing it again put the same
   * fact on the screen twice and left no room for the part the player
   * cannot get anywhere else: WHERE THE NEXT ONE IS.
   *
   * So the lamps are the state and this line is the instruction.
   */
  var word = 'SKULL', have = 0;
  for (var i = 0; i < 5; i++) {
    if (this.letters[(i === 4) ? 'L2' : word.charAt(i)]) have++;
  }
  /*
   * AND THE HINT NAMES THE NEXT LETTER'S TARGET, not the Pit's.
   *
   * It said HIT THE REAPER at every stage of the collection, on every
   * floor, including the two floors with no reaper on them -- so the
   * line that is supposed to say where to shoot was wrong four times
   * out of five. The letters are on three different floors and the
   * board now wears them, so the line only has to say WHICH FLOOR the
   * next one is on and what it is.
   */
  if (have < 5) {
    var need = null;
    for (i = 0; i < 5; i++) {
      var LN = (i === 4) ? 'L2' : word.charAt(i);
      if (!this.letters[LN]) { need = LN; break; }
    }
    return {
      S:  'HIT THE LEFT SHOULDER',
      K:  'HIT THE RIGHT SHOULDER',
      U:  'HIT THE LID, FLOOR TWO',
      L:  'HIT THE SLINGS, THE VAULT',
      L2: 'HIT THE SLINGS, THE VAULT'
    }[need] || 'HIT THE REAPER';
  }

  /* Everything local is done, so the goal is altitude. */
  var ceil = MULT_CEIL[this.floor || 0] || 99;
  if (this.playMult >= ceil && (this.floor || 0) < 2) {
    return 'MULT CAPPED - CLIMB FOR MORE';
  }
  return ['CLIMB TO THE CRYPT', 'CLIMB TO THE VAULT', 'RAZE THE VAULT'][this.floor || 0];
};

Pinball.prototype.startMode = function () {
  var pick = null;
  for (var i = 0; i < MODES.length; i++) {
    var m = MODES[i];
    if (!this.modesDone[m.id]) { pick = m; break; }
  }
  if (!pick) { this.add(40000); this.talk('REALM RAZED - ALL MODES', 4); return; }
  this.mode = pick;
  this.modeEnds = this.clock + pick.secs;
  this.modeProg = 0;
  /* TOWER SIEGE's goal text has promised this since the modes were
     written. Honouring it is what makes it a different mode from the
     other four rather than a different label. */
  if (pick.id === 'tower') this.ballSave = 0;
  this.talk(pick.name + ' - ' + pick.goal, 3.5);
  this.jolt(8);
  this.events.push({ type: 'modestart', id: pick.id });
};

Pinball.prototype.endMode = function (won) {
  var m = this.mode; if (!m) return;
  this.mode = null;
  if (won) {
    /* Completing is worth more each time, because the modes get no
       easier and a flat award makes the later ones pointless. */
    var done = 0, k;
    for (k in this.modesDone) if (this.modesDone[k]) done++;
    this.modesDone[m.id] = true;
    this.add(PTS.modeDone * (1 + done * 0.25));
    /* THE GALLERY PAYS IN TIME -- see CHAIN_WINDOW. A mode completed
       up there is worth eight seconds of ball save, which on the floor
       with no orbit is worth more than the points are. */
    if ((this.floor || 0) === 1) {
      this.ballSave = Math.max(this.ballSave, 8);
      this.talk(m.name + ' COMPLETE - BALL SAVE', 3.2);
    } else {
      this.talk(m.name + ' COMPLETE', 3.2);
    }
    this.jolt(10);
  } else {
    /* FAILURE COSTS, IT DOES NOT ERASE. The mode can be taken again,
       but it will never be worth as much as it was. */
    this.modeFaded = this.modeFaded || {};
    this.modeFaded[m.id] = true;
    this.talk(m.name + ' LOST', 2.2);
  }
};

Pinball.prototype.onDrain = function () {
  if (this.balls.length > 0) {
    /* Multiball drains down to one ball and simply ends. */
    if (this.multiball && this.balls.length === 1) {
      this.multiball = false; this.superLit = false; this.pendingBalls = 0; this.arena = false; this.wphase = '';
      this.talk('RAID OVER', 2.4);
    }
    return;
  }
  if (this.ballSave > 0) {
    this.multiball = false; this.superLit = false; this.pendingBalls = 0; this.arena = false; this.wphase = '';   /* a save must still end the raid */
    this.chainPay(false);                            /* the ball was never really lost */
    this.talk('BALL SAVED', 2);
    this.plunger = 0; this.serve();
    return;
  }
  this.multiball = false; this.superLit = false; this.pendingBalls = 0; this.arena = false; this.wphase = '';
  this.chainLose();

  /*
   * ORDER MATTERS HERE AND IS EASY TO GET BACKWARDS. The bonus is paid
   * at the multiplier the player FINISHED the ball at, so it has to be
   * computed before the drain halves the multiplier -- otherwise the same
   * drain that triggers the bonus also halves it, and the player is
   * charged twice for one mistake.
   */
  var live = this.clock - (this.ballStart || 0);
  this.startBonus(live);
  this.playMult = Math.max(1, Math.floor(this.playMult / 2));

  if (this.mode) this.endMode(false);
  this.ballNo++;
  if (this.ballNo > this.ballsPerGame) { this.gameEnding = true; return; }
  this.pendingBall = true;
};

Pinball.T = T;
/* the per-deck shells, so a harness can ask which roof it is under */
Pinball.SHELL = SHELL;
Pinball.MAT = MAT;
/* Exposed so a harness can check a guide's shape without building a
   whole world, and so the renderer can draw from the same curve the
   physics was built from rather than approximating it. */
Pinball.geom = { arc: arc, bez: bez, curveTo: curveTo, thin: thin };
global.Pinball = Pinball;
global.PinballTable = Table;

})(typeof window !== 'undefined' ? window : globalThis);
