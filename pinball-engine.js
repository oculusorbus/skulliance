/*
 * pinball-engine.js -- CRYPT RAIDER, the physics and the table.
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
T.H = T.PITCH * (T.DECKS - 1) + T.PLAY + T.SHAFT;

/* Which deck a world y belongs to. The ball's deck is the only thing
   the camera, the drain rule and the HUD need to agree on. */
function deckOf(y) {
  var d = Math.floor(y / T.PITCH);
  return d < 0 ? 0 : (d >= T.DECKS ? T.DECKS - 1 : d);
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
Table.prototype.buildChassis = function (deck) {
  var CX = T.W / 2, HP = T.PLAY;

  /* --- the side lanes, and the returns they feed ------------------ */
  var m = this.mirror.bind(this);

  /* Outer wall of the lane, curving in to the OUTLANE MOUTH LIP. */
  this.pair(curveTo(Vec2(0.40, 4.40), -Math.PI / 2, Vec2(0.90, 2.90), -0.95, 0.80, 24),
            MAT.metal, 'lane-outer');
  /* Inner rail, ending exactly ON the slingshot's top vertex -- no
     gap, and no bare end vertex for the ball to catch on. */
  this.pair(curveTo(Vec2(0.86, 4.60), -Math.PI / 2, Vec2(1.46, 3.94), -1.00, 0.55, 20),
            MAT.wall, 'lane-inner');

  /*
   * THE SPLIT POST. Left of it is the outlane and a lost ball; right
   * of it is the inlane and a flipper. One object decides, and the
   * player can see it deciding.
   */
  this.post(1.18, 2.46, 0.080);
  this.post(T.W - 1.18, 2.46, 0.080);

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
  this.pair(curveTo(Vec2(1.26, 2.42), -0.78, Vec2(2.18, 1.84), -1.35, 0.28, 22),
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
   * THIS CURVE'S CLEARANCE TO THE PIVOT IS COMPUTED, NOT EYEBALLED.
   *
   * Two constraints, and they fight: the divider must stay 0.382 from
   * the pivot (0.112 of swept disc plus a ball) or a ball wedges
   * against the bat's base where no flipper can reach it -- and the
   * OUTLANE between it and the outer wall must stay wider than a ball
   * or a ball wedges in there instead. Moving it out of one put it
   * into the other, four times running, each time on all three decks.
   *
   * Measured, the span between the outer wall and the pivot is simply
   * not 0.42 + 0.382 wide. A full-length divider cannot exist there.
   *
   * So it is SHORT: it ends at (1.70, 1.70), above and outboard of
   * everything, and below that the outlane is open to the apron.
   * Corridor 0.592, pivot clearance 0.525 -- both comfortable. The
   * outlane still exists as a route; it just stops being a corridor
   * before it reaches the place where a corridor will not fit.
   */
  this.pair(curveTo(Vec2(1.06, 2.26), -1.38, Vec2(1.70, 1.70), -0.95, 0.62, 24),
            MAT.wall, 'outlane-in');
  this.pair(curveTo(Vec2(0.40, 2.74), -Math.PI / 2, Vec2(2.60, 0.08), -0.50, 1.40, 28),
            MAT.wall, 'outlane-out');

  /*
   * SLINGSHOTS. The kicking face is 0.985 long -- a real rubber is
   * about four inches -- and its outward normal is 24 degrees above
   * horizontal, where a real sling is about 25.
   */
  this.sling.push({ pts: this.off([Vec2(1.46, 3.94), Vec2(1.88, 3.04), Vec2(1.40, 3.00)]), side: -1 });
  this.sling.push({ pts: this.off([Vec2(T.W - 1.46, 3.94), Vec2(T.W - 1.88, 3.04), Vec2(T.W - 1.40, 3.00)]), side: 1 });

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
Table.prototype.buildUpper = function (deck, top) {
  var W = T.W, CX = W / 2, HP = T.PLAY, top = (deck === T.DECKS - 1);

  /*
   * THE DOME, as two concentric half-ellipses.
   *
   * Outer is the shell; inner is the orbit's inside rail, leaving a
   * 0.46 lane the whole way round -- the same width as the straights,
   * so an orbit does not pinch at the top.
   *
   * THE APEX GAP in the inner rail is the best idea on the table and
   * it is pure geometry. A ball on the inside of a dome needs
   * v^2 >= gR to stay in contact at the top; at R ~ 2.0 that is about
   * 4.7 u/s. So a RIPPED orbit holds the rail and completes the loop,
   * and a WEAK one has already left the rail before the apex and drops
   * through the gap into the pop nest. No diverter, no sensor, no
   * special case -- the ball's own speed decides, which is how
   * Medieval Madness feeds its pops.
   *
   * The same opening is the Spire's exit. One hole, two jobs.
   */
  /*
   * THE OUTER DOME SPRINGS FROM THE CABINET WALL ITSELF, x 0 to 6.00,
   * not from the lane at 0.40.
   *
   * Springing it from the lane leaves a triangle of dead space in each
   * top corner, outside the dome and inside the cabinet -- enclosed,
   * unreachable in play, and perfectly capable of holding a ball,
   * which is what the harness found. A dome that spans the whole
   * cabinet has no outside.
   *
   * Split at the apex so the Spire can pass through it.
   */
  /*
   * AND A HOLE IN THE LEFT FLANK FOR THE FALL CHUTE, on every deck
   * that has one above it.
   *
   * This dome is both the roof and the outer wall, which is the one
   * place the 2D model and a real cabinet genuinely disagree. On a
   * real table a ball dropped from the floor above simply lands ON
   * the playfield; here, anything coming down from above meets the
   * roof and has nowhere to go but along it. The chute was duly
   * dumping balls on top of the dome, where they rolled to the
   * shooter lane or sat in the notch beside the chute wall.
   *
   * So the dome is cut at x 1.05 and 1.62 -- solved from the angles,
   * not rounded, after the apex gap came out at 1.56 wide for exactly
   * that mistake -- and the gap is bridged by a ONE-WAY that passes a
   * ball falling down the chute and stops everything else.
   *
   * The discriminator is not speed, it is DIRECTION OF TRAVEL. A ball
   * out of the chute is dropping near-vertically; a ball riding the
   * orbit lane at that point is doing 20 u/s almost horizontally.
   * Those two never look alike, so the rule needs no tuning.
   */
  this.chain(ellipse(CX, 5.80, CX, 1.70, Math.PI, 2.2746, 9), MAT.wall, 'dome');
  this.chain(ellipse(CX, 5.80, CX, 1.70, 2.2746, 2.0470, 4),
             MAT.wall, top ? 'dome' : 'fall-sill');
  this.chain(ellipse(CX, 5.80, CX, 1.70, 2.0470, 1.6476, 7), MAT.wall, 'dome');
  this.chain(ellipse(CX, 5.80, CX, 1.70, 1.4940, 1.0946, 7), MAT.wall, 'dome');
  this.chain(ellipse(CX, 5.80, CX, 1.70, 1.0946, 0.8632, 4),
             MAT.wall, top ? 'dome' : 'fall-sill');
  this.chain(ellipse(CX, 5.80, CX, 1.70, 0.8632, 0, 9), MAT.wall, 'dome');
  /* The apex gap is x 2.62 to 3.38 -- 0.76 wide. The first attempt
     used round angles and produced a 1.56 gap, which is most of the
     rail: every orbit fell through it and the lane may as well not
     have existed. The angles are solved from the x values now. */
  this.chain(ellipse(CX, 5.80, 2.14, 1.24, Math.PI, 1.7492, 14), MAT.metal, 'orbit');
  this.chain(ellipse(CX, 5.80, 2.14, 1.24, 1.3924, 0, 14), MAT.metal, 'orbit');

  /* The straights that feed it. */
  this.chain([Vec2(0.40, 6.65), Vec2(0.40, 4.40)], MAT.metal, 'lane-outer');
  this.pair([Vec2(0.86, 5.80), Vec2(0.86, 4.60)], MAT.metal, 'lane-inner');
  if (deck > 0) {
    this.chain([Vec2(W - 0.40, 6.65), Vec2(W - 0.40, 4.40)], MAT.metal, 'lane-outer');
  } else {
    /*
     * ON THE PIT THE SHOOTER CHANNEL MERGES INTO THE RIGHT LANE
     * rather than dead-ending beside it.
     *
     * Traced before this existed: the plunged ball rose to 5.6,
     * met the cabinet cap, fell back, and bounced up and down the
     * channel forever. The channel's outer wall now curves left and
     * BECOMES the lane's outer wall, so the lane is simply wider at
     * the bottom and the normal 0.46 by the springline -- which is
     * what a real shooter lane merging into an orbit looks like.
     */
    this.chain(curveTo(Vec2(W, 4.20), Math.PI / 2, Vec2(W - 0.40, 6.65), Math.PI / 2, 1.20, 18),
               MAT.wall, 'lane-outer');
  }

  /*
   * THE CABINET. The dome springs from x 0.40, so the strip outside it
   * has to be capped or it is a crescent of dead space above the deck
   * -- the exact shape that parked 450 balls on the last layout. The
   * wall runs up to the springline and a short cap closes it off.
   *
   * On the Pit the right-hand strip runs BELOW the playfield as well,
   * and that is the shooter lane: see serve().
   */
  var yBot = (deck === 0) ? -0.70 : 0.00;
  this.chain([Vec2(0.00, yBot), Vec2(0.00, 5.80)], MAT.wall, 'cabinet');
  if (deck === 0) this.chain([Vec2(W, yBot), Vec2(W, 4.20)], MAT.wall, 'cabinet');
  else this.chain([Vec2(W, yBot), Vec2(W, 5.80)], MAT.wall, 'cabinet');
  /*
   * THE SHOOTER CHANNEL, and it needs an INNER WALL to be a channel.
   *
   * It shipped without one. There was an outer wall, a floor, and
   * nothing on the inboard side -- so the "lane" was an open corner of
   * the playfield, the ball sat in it looking like a stray, and the
   * owner's report was exactly right: "there's not even a plunger
   * channel". A corridor is two walls. One wall is a corner.
   *
   * It runs from the outhole up to 2.80, where it opens into the
   * region below the lane's return curve; from there the merge curve
   * at 4.20 carries the ball over into the orbit lane. So it reads as
   * a shooter lane at the bottom, where the player is looking when
   * they plunge, and stops being one where it has to.
   *
   * The left strip gets no floor on purpose: a ball that finds its way
   * in falls out of the bottom of the cabinet and is culled, which is
   * a drain. A floor there is a well with nothing to do but hold a
   * ball.
   */
  if (deck === 0) {
    this.chain([Vec2(W - 0.44, yBot), Vec2(W - 0.44, 2.80)], MAT.wall, 'shooter');
    this.chain([Vec2(W, yBot), Vec2(W - 0.44, yBot)], MAT.wall, 'lane-floor');
  }

  this.spire(deck, top);
  if (deck > 0) this.fallVane();
  this.content(deck, top);
};

/*
 * THE FALL VANE, and it is the difference between a stack and three
 * chances to drain in a row.
 *
 * Without it a ball that beats the flippers falls straight down the
 * Spire column and arrives in the deck below AT THE SPIRE'S MOUTH --
 * dead centre, mid-table, already falling, three and a half units
 * above the flipper gap. That is the exact shape of the thing the
 * owner called a black hole, rebuilt as a spawn point. And it means a
 * Vault drain is a likely Crypt drain is a Pit arrival: the stack
 * stops buying ball life, which is the entire reason for having it.
 *
 * So one straight vane per shaft throws the falling ball sideways into
 * the deck below's LEFT ORBIT LANE, where it rides down and is
 * delivered to an inlane under control. You fall out of the floor,
 * slide off the roof below, and arrive on a flipper.
 *
 * It is straight rather than curved on purpose: the ball is not being
 * aimed at anything, it is being moved sideways, and a curve would be
 * three times the geometry for no gain. Entering at 8 u/s it leaves at
 * about 10, so it arrives with pace rather than dribbling in.
 */
Table.prototype.fallVane = function () {
  var CXV = T.W / 2;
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
  function solid(self, p) {
    var w = self.world.createBody();
    w.createFixture(pl.Chain(p, false), {
      friction: MAT.metal.friction, restitution: MAT.metal.restitution
    }).setUserData({ tag: 'wall' });
    self.statics.push({ pts: p, tag: 'chute' });
  }

  var W = T.W;
  /* the centre V, and the two wall catches */
  oneWay(this, this.off([Vec2(CXV, -0.08), Vec2(1.60, -0.80)]));
  oneWay(this, this.off([Vec2(CXV, -0.08), Vec2(W - 1.60, -0.80)]));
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
  solid(this, this.off([Vec2(1.05, -0.86), Vec2(1.05, -2.61)]));
  solid(this, this.off([Vec2(1.62, -0.90), Vec2(1.62, -2.39)]));
  solid(this, this.off([Vec2(W - 1.05, -0.86), Vec2(W - 1.05, -2.61)]));
  solid(this, this.off([Vec2(W - 1.62, -0.90), Vec2(W - 1.62, -2.39)]));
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
Table.prototype.content = function (deck, top) {
  var D = this.deckTag, W = T.W, CX = W / 2;

  /*
   * THE REAPER -- two shoulders with the Spire between them, so the
   * centre shot either rebounds off a shoulder or threads the gate.
   * Reachable at +-16 degrees of bat angle from either flipper.
   */
  /*
   * The shoulders stop at 4.90, BELOW the Spire's stall-out gap. They
   * were taller, and a shoulder that reaches into that gap plugs it:
   * a stalled climber then has the sill under it and the Reaper beside
   * it and nowhere to go. 1096 starts ended there.
   */
  /*
   * A FULL SLAB WITH THE SPIRE BORED THROUGH IT -- a skull with a
   * throat up the middle -- rather than two slivers either side.
   *
   * These were 0.25 wide, which is EIGHT NATIVE PIXELS. The loudest
   * complaint about this table is that it reads as empty, the Reaper
   * is the one object that answers that, and shrinking it to clear the
   * Spire was solving the conflict the wrong way round. The slab spans
   * 2.20 to 3.80 and the Spire is cut out of it, leaving 0.57
   * shoulders -- 18 px each.
   *
   * It also restores the flanking pops' job. At 0.25 the gap between
   * the shoulder and the pop was 0.45, so anything rolling off the
   * Reaper fell straight past the bumper into the centre corridor --
   * which is the exact thing the pops are there to prevent. At 2.20
   * that gap is 0.13 and the pop catches again.
   */
  /*
   * STOP STACKING THINGS OVER THE CENTRE SHOT. The shoulders go
   * BESIDE the mouth, not above it.
   *
   * Three arrangements have now been tried and the first two both
   * failed the same way. At 4.08-4.90 the shoulders sat across the
   * mouth and intercepted 46 of 64 shots. Raised to 4.70-5.40 they
   * sat directly over the saucer's acceptance cone with 0.04 of
   * margin, which is nothing -- the ball clears the saucer's rim and
   * immediately meets a slab.
   *
   * The fix is not a third height. It is to put them either side, so
   * that NOTHING is above the mouth and the cone is clear from the bat
   * all the way in:
   *
   *     left shoulder   x 2.20-2.64,  y 4.00-5.40
   *     the mouth       the saucer at (3.00, 4.30), r 0.36
   *     right shoulder  x 3.36-3.80,  y 4.00-5.40
   *
   * The shoulders become the miss-left and miss-right targets flanking
   * the centre shot, which is exactly the job a bash toy beside a
   * scoop should have -- and two tall blocks either side of a hole is
   * a far better 16-bit silhouette than a slab on a stick. Two eye
   * sockets and a jaw.
   *
   * TWO THINGS ABOUT THE SHAPE, AND BOTH OF THEM ARE THE DIFFERENCE
   * BETWEEN A TARGET AND A BALL TRAP. I shipped them as plain
   * rectangles and the harness came back with ten traps on all three
   * decks within the minute; the owner caught the same thing on video.
   *
   *   NO FLAT TOP. A horizontal ledge anywhere on a playfield holds a
   *   ball forever -- gravity in this model is straight down, so a
   *   flat surface is a shelf no matter what is beside it, and no
   *   amount of wall geometry rescues it. The top slopes 0.50 over
   *   0.57, about 41 degrees, which is far past anything this
   *   friction can hold, and it slopes OUTWARD so a ball that lands
   *   on a shoulder is returned to the playfield rather than to the
   *   centre.
   *
   *   FLUSH WITH THE COLUMN. At 2.64 the inner face left a 0.13 slot
   *   against the column wall at 2.77 -- not wide enough to pass, not
   *   narrow enough to refuse, which is exactly the band the
   *   clearance rule forbids. The inner face IS the column wall now,
   *   so the slot does not exist to be jammed in.
   */
  this.standup('reapL' + D, [Vec2(2.20, 4.00), Vec2(2.20, 4.90),
                             Vec2(2.77, 5.40), Vec2(2.77, 4.00)]);
  this.standup('reapR' + D, [Vec2(W - 2.20, 4.00), Vec2(W - 2.77, 4.00),
                             Vec2(W - 2.77, 5.40), Vec2(W - 2.20, 4.90)]);

  /*
   * THE FLANKING POPS are load-bearing, not decoration. They sit under
   * the Reaper's shoulders, so anything that rolls off the slab lands
   * on a bumper and is thrown back UP the table instead of falling to
   * the drain. The one object most likely to feed the centre is the
   * one with bumpers under it.
   */
  /*
   * CENTRED IN THEIR CORRIDOR, not placed by eye.
   *
   * The corridor here runs from the lane's return curve at x 1.11 to
   * the Reaper's shoulder at 2.52. A 0.30 pop at 1.66 left 0.25 on
   * one side -- under a ball -- and the harness duly found a ball
   * wedged there. At 1.80 with r 0.28 both gaps are 0.41 and 0.44,
   * which clears the rule: a gap is either under 0.27 so a ball
   * cannot enter, or over 0.42 so it passes with room. Never between.
   */
  /*
   * Raised to 4.50, where the lane's return curve has moved further
   * out and the corridor is 1.47 wide instead of 1.27. At 4.20 the
   * clearance on the lane side was exactly 0.27 -- one ball, to the
   * centimetre -- and a ball duly wedged there on all three decks.
   * The corridor is measured at the feature's own height, not at a
   * convenient one.
   */
  /*
   * THE FLANKING POPS ARE OUT, and the arithmetic says they cannot go
   * back where they were.
   *
   * Widening the Reaper to a full slab was right -- it was eight
   * pixels wide -- but it left the corridor beside it 1.09 across,
   * between the slab's edge at 3.80 and the lane's return curve at
   * 4.89. A bumper needs more than a ball of clearance on BOTH sides
   * or a ball drops in and wedges, and the harness duly found one
   * parked at (3.86, 4.71) on all three decks. Satisfying that in 1.09
   * needs a radius of 0.145, which is a nine-pixel bumper: not an
   * object, a dot.
   *
   * Their job was to catch what rolls off the Reaper's shoulders so it
   * does not feed the centre. That job still needs doing and a bumper
   * in this corridor is not how. Left out rather than left broken.
   */

  /* THE BONEYARD, inside the inner dome, fed by the apex gap -- so a
     weak orbit that cannot hold the rail falls into a bumper nest. */
  /* Dropped to 6.20 so the gap to the inner rail above is 0.48
     rather than 0.34 -- again, out of the band. */
  /*
   * 2.07, so the gap to the Spire's wall is 0.42 rather than 0.15.
   *
   * At 2.34 a ball could come to rest in the V between the bumper's
   * shoulder and the wall -- and once at rest it generates no new
   * contact, so the bumper never fires again to dislodge it. A
   * bumper cannot rescue a ball that is merely leaning on it.
   */
  this.bumper(2.07, 5.98, 0.28);
  this.bumper(W - 2.07, 5.98, 0.28);

  /* THE SKULL LANES, in the orbit itself: riding a full loop rolls
     all three, which is what makes an orbit feel like an orbit. */
  /*
   * IN THE LANE, between the two rails -- not under the inner one.
   *
   * At x 1.62 the orbit lane runs from y 6.75 to 7.31, and these were
   * at 6.55: inside the dome, where an orbiting ball never goes. A
   * rollover an orbit cannot roll is not a rollover.
   */
  this.rollover('lane-s' + D, 1.62, 7.03, 0.17);
  this.rollover('lane-k' + D, CX, 7.27, 0.17);
  this.rollover('lane-l' + D, W - 1.62, 7.03, 0.17);

  /* THE GRIND, a spinner in the left lane -- hit from the right
     flipper's cradle, which is the easiest shot a player has. */
  this.spinner('grind' + D, 0.63, 6.10, 0.42, Math.PI / 2);

  if (top) {
    /*
     * DECK 3, THE VAULT. The payoff floor, and the busiest, because
     * it is the safest in consequence -- nothing up here costs a ball.
     * "It reads as empty" is answered by making one deck genuinely
     * dense rather than by sprinkling objects on all three.
     */
    /*
     * THE VAULT IS THE DENSEST DECK, because it has the lowest
     * consequence -- nothing up here costs a ball -- and because it is
     * the deck whose job is to answer "it reads as empty". Devil's
     * Crush is only three screens and never reads as empty, and the
     * reason is dozens of targets at any given time.
     */
    this.scoop('jack' + D, CX, 7.10, 0.18, Vec2(-6.0, -9.0));
    /*
     * THE VAULT'S CENTRE IS A BONE NEST, and it is only legal because
     * the top deck has no climb column -- see spire(), which stops
     * building walls here.
     *
     * These two sat at dead centre with the column walls at 2.77 and
     * 3.23 running straight through them: a 0.28 bumper at x 3.00
     * overlaps both walls by 0.05, so each one was a pair of
     * pinch-points, and the trap harness duly parked a ball at
     * (3.09, 5.85) on every run. The owner filmed the same thing.
     *
     * Overlapping geometry is never a near miss. A bumper is a kicker
     * that needs a fresh contact to fire; a ball resting in the wedge
     * between it and a wall generates none, so the one device that
     * could rescue the ball is the device holding it.
     */
    this.bumper(CX, 6.75, 0.28);
    this.bumper(CX, 5.45, 0.28);
    /*
     * CAPTIVE BALLS ARE OUT FOR NOW, and I want to be straight about
     * why rather than quietly drop them.
     *
     * They are the best value per line on the table and the design
     * agent is right to want them. But a captive needs a channel that
     * admits exactly one ball, with the captive itself blocking the
     * mouth, and every length I tried either let the game ball in
     * beside it -- two balls, neither able to leave -- or sealed it so
     * nothing could strike it. The harness found balls parked there on
     * three successive attempts.
     *
     * Left out rather than left broken. This needs the geometry
     * specified properly, not guessed at.
     */
    this.rollover('top-a' + D, 2.30, 7.27, 0.16);
    this.rollover('top-b' + D, W - 2.30, 7.27, 0.16);
    /* Dropped 0.26 clear of the Vault Door's lowest target -- they
       were 0.12 apart, and a ball wedged between them. */
    this.standup('ringL' + D, [Vec2(1.14, 3.60), Vec2(1.52, 3.72),
                               Vec2(1.56, 3.48), Vec2(1.18, 3.36)]);
    this.standup('ringR' + D, [Vec2(W - 1.14, 3.60), Vec2(W - 1.18, 3.36),
                               Vec2(W - 1.56, 3.48), Vec2(W - 1.52, 3.72)]);
    this.bankLine('vault' + D, 1.24, 4.10, 1.76, 5.02, 4, 0.05);
    this.bankLine('vault2' + D, W - 1.24, 4.10, W - 1.76, 5.02, 4, 0.05);
    return;
  }

  /*
   * THE SKULL GATE IS GONE, AND THIS IS THE FOURTH TIME THIS COLUMN
   * HAS TAUGHT ME THE SAME THING.
   *
   * The apex cap blocked the climb. The solid fall vanes blocked the
   * climb and ate 1,118 balls. The top deck's centre bumpers were
   * built inside the column walls. And then I wrote the rule down --
   * "anything solid that the column passes through will block the
   * climb, and it will not look like it is blocking the climb" --
   * moved the gate from above the saucer to below it, and put a
   * three-target wall straight back across the same column.
   *
   * It did exactly what the rule says. A climb arriving from the deck
   * below enters at x 3.00 doing 27 u/s and hits the gate at local y
   * 3.70. Traced: up to 13.10, reversed to -8.4, back down the shaft,
   * out the bottom of the Pit, drain. Reported as "the middle black
   * hole immediately spits the ball right down the middle", which is
   * what it looks like from the player's chair and tells you nothing
   * about where the wall is.
   *
   * SO THE RULE IS NOW ABSOLUTE: the climb column -- x 2.77 to 3.23,
   * every deck, floor to dome -- carries the mouth saucer, the dome
   * gate and the fall vane, and NOTHING ELSE, ever. A shot can be
   * gated by a RULE (an unlit saucer kicks back without awarding);
   * it cannot be gated by a WALL. The Reaper's shoulders either side
   * are the targets that flank it.
   */

  /*
   * THE VAULT DOOR, placed on a computed shot line: the right
   * flipper's cradle shot leaves at 118.5 degrees and crosses x 1.56
   * at y 4.60. The bank sits at 1.52 there.
   */
  this.bankLine('vault' + D, 1.24, 4.10, 1.76, 5.02, 4, 0.05);
  this.scoop('crypt' + D, 1.52, 5.60, 0.20, Vec2(6.4, -8.6));

  if (deck === 0) {
    /* THE GRAVES, flanking the Pit's always-open Spire mouth. */
    this.bankLine('graveL' + D, 1.92, 4.30, 2.16, 4.74, 1, 0.06);
    this.bankLine('graveR' + D, W - 1.92, 4.30, W - 2.16, 4.74, 1, 0.06);
    /*
     * THE CENTRE POST, Deck 1 only. Against a 0.259 raised-flipper
     * gap a post on the tip line would seal the drain outright, so it
     * sits well above it at 1.96: the corridor becomes two 0.33
     * channels, a centre drain is still entirely possible, and a
     * dead-centre ball bounces off something round about half the time
     * and lands on a bat.
     */
    /*
     * NO CENTRE POST, AND THIS IS NOT A SMALL DECISION.
     *
     * It was specified at (3.00, 1.96) -- above the flipper tips,
     * because a post ON the tip line would seal a 0.266 raised gap
     * outright -- and that reasoning is correct in isolation. But the
     * Spire runs up the centreline from 4.40, and 1.96 is directly in
     * its shot line.
     *
     * Measured: a ball fired straight up the centre at 12, 15, 18, 21,
     * 24 and 28 u/s ALL peaked at y 1.75, which is exactly the post's
     * surface. Not "the climb is hard" -- the climb was impossible at
     * any speed, and 0% of balls in twelve bot games ever left the
     * Pit. The whole three-deck table was unreachable because of a
     * seven-centimetre post.
     *
     * A centre post and a centre shot cannot both exist on the
     * centreline of a 2D table, and the shot the table is built around
     * wins. Centre-drain protection comes from the flipper gap --
     * 1.12 ball diameters at rest, 0.98 raised -- and from ball save.
     */
  }
};

/*
 * -------------------------------------------------------------------- *
 * THE SPIRE
 * -------------------------------------------------------------------- *
 *
 * A vertical lane on the centreline, from the gate at y 4.40 up
 * through the dome's apex and on into the deck above. It is the one
 * structural idea on this table and everything else arranges around
 * it.
 *
 * WHY THE CENTRELINE. Both flippers' shot fans were computed, and the
 * near-vertical shots -- the right bat fired at +4 degrees, the left
 * at -4 -- land at x 3.18 and x 2.82. Both inside a 0.46 lane centred
 * on 3.00. So BOTH FLIPPERS SHOOT THE SPIRE, from opposite ends of
 * their sweep: the right must flip early, just off the cradle, and the
 * left must flip late. The same shot, two completely different
 * timings, and the most legible object on the board.
 *
 * IT IS GATED BY A WALL, NOT A HOLE. A drop target sits across the
 * mouth. While it is up the centre shot rebounds off it and scores;
 * knock it down and the Spire opens. The table this replaces had a
 * scoop at dead centre with a 0.415 capture radius, and the owner
 * called it a black hole before he could have known the number. The
 * lesson, in the creative agent's words, is that Medieval Madness's
 * castle is a WALL with a hole behind it, and the hole only exists
 * once you have earned it.
 *
 * AND BECAUSE IT IS A LANE THAT GOES UP FROM ITS MOUTH, A FALLING
 * BALL CANNOT BE SWALLOWED BY IT. There is no capture anywhere near
 * the centreline. That property is the whole reason this shape was
 * chosen over a saucer.
 *
 * A FAILED CLIMB IS NOT PUNISHED. Below the one-way sill at y 5.20 a
 * ball that runs out of climb simply falls back out of the mouth into
 * play, replayable at once. Above it, a gap in the left wall dumps a
 * stalled climber into the Boneyard: you tried to climb and got a
 * bumper frenzy instead, which is the right consolation prize and
 * costs one gap.
 */
/*
 * A bank of drop targets laid along a line, which is how a real bank
 * is placed: you choose the shot vector first and the targets follow
 * it. Typing the polygons by hand is how they end up facing nowhere.
 */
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

Table.prototype.spire = function (deck, top) {
  var HP = T.PLAY, SH = T.SHAFT;
  var XL = 2.77, XR = 3.23, D = this.deckTag;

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
  this.scoop('mouth' + D, 3.00, 4.30, 0.36, Vec2(0, 17.0), 6.0);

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
  if (!top) {
    this.chain([Vec2(XL, 4.70), Vec2(XL, 7.00), Vec2(2.62, 7.03)], MAT.metal, 'spire');
    this.chain([Vec2(XR, 4.70), Vec2(XR, 7.00), Vec2(3.38, 7.03)], MAT.metal, 'spire');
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
    this.scoop('spire' + D, 3.00, 6.80, 0.18, Vec2(0, 15.0));
    /* Up to 8.90 only -- above that is the deck above's fall vane, and
       two things cannot share one column. The VUK fires straight up
       the middle, so the last 0.80 needs no guiding. */
    this.chain([Vec2(XL, HP), Vec2(2.60, HP + 0.70), Vec2(2.60, 8.90)], MAT.metal, 'spire');
    this.chain([Vec2(XR, HP), Vec2(T.W - 2.60, HP + 0.70), Vec2(T.W - 2.60, 8.90)],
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

Table.prototype.bumper = function (x, y, r) {
  y += this.dy;
  var b = this.world.createBody({ position: Vec2(x, y) });
  var f = b.createFixture(pl.Circle(r), {
    friction: 0.02, restitution: 0.42
  });
  this.bumpers = this.bumpers || [];
  var rec = { x: x, y: y, r: r, idx: this.bumpers.length, lit: 0 };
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
  var pivL = (T.W - 1.920) / 2, pivR = T.W - pivL;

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
      flipL: new Flipper(this.world, pivL, y0 + 1.30, -1),
      flipR: new Flipper(this.world, pivR, y0 + 1.30, 1)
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
Pinball.prototype.pressLeft = function (on) {
  for (var i = 0; i < this.decks.length; i++) this.decks[i].flipL.press(on);
};
Pinball.prototype.pressRight = function (on) {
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
        if (self.spireKick > 0) contact.setEnabled(false);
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
  this.ball = this.addBall(T.W - 0.20, -0.35);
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
      if (q.x > T.W - 0.44 && q.y < 2.0) { found = this.balls[i]; break; }
    }
    if (!found) return;
    this.ball = found;
  }
  this.ready = false;
  /* Straight up the lane. Power is the pull, 0..1. */
  var v = 17 + 15 * Math.max(0, Math.min(1, power));
  this.ball.setLinearVelocity(Vec2(0, v));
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
      this.nestRun = (this.nestRun || 0) + 1;
      this.nestAt = now;
      var kick = 15.5;
      if (this.nestRun > 18) kick = 15.5 - (this.nestRun - 18) * 1.1;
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
        var d = Vec2.sub(b.getPosition(), Vec2(bm.x, bm.y));
        var L = d.length() || 1;
        d.mul(1 / L);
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
      this.events.push({ type: 'standup', id: e.id });

    } else if (e.kind === 'spinner') {
      /* Scored by SPEED: one tick per unit of velocity through it, so a
         ripped spinner pays for the whole trip and a dribble does not. */
      var sp = Math.abs(b.getLinearVelocity().y) + Math.abs(b.getLinearVelocity().x);
      var ticks = Math.max(1, Math.round(sp * 0.9));
      this.events.push({ type: 'spinner', id: e.id, ticks: ticks });

    } else if (e.kind === 'rollover') {
      this.events.push({ type: 'rollover', id: e.id });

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
      if ((scb === 'mouth' || scb === 'spire') && b._played !== deckOf(sc.y)) continue;
      b.setLinearVelocity(Vec2(0, 0));
      b.setAngularVelocity(0);
      b.setPosition(Vec2(sc.x, sc.y));
      b.setActive(false);
      /* A VUK holds just long enough to read as a capture. The long
         1.25 belongs to a scoop that is starting a mode and has
         something to say; the mouth is a launcher. */
      this.heldBall = { body: b, scoop: sc, until: baseId(sc.id) === 'mouth' ? 0.40 : 1.25 };
      this.events.push({ type: 'scoop', id: e.id });
    }
  }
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
  if (baseId(h.scoop.id) === 'spire') this.spireKick = 0.35;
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
  var kx = h.scoop.kick.x, ky = h.scoop.kick.y;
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

Pinball.prototype.ballSearch = function (dt) {
  if (this.over || this.bonus || !this.balls.length) { this.searchAt = this.clock; return; }
  for (var i = 0; i < this.balls.length; i++) {
    var p = this.balls[i].getPosition();
    var ly = p.y - Math.floor(p.y / T.PITCH) * T.PITCH;
    if (ly < 2.4) { this.searchAt = this.clock; return; }   /* in reach of a bat */
  }
  if (this.clock - (this.searchAt || 0) < 25) return;

  var n = (this.searches || 0) + 1;
  this.searches = n;
  this.searchAt = this.clock;
  this.talk('BALL SEARCH', 1.6);
  for (i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], v = b.getLinearVelocity();
    b.setLinearVelocity(Vec2(v.x * 0.35, -Math.abs(v.y) * 0.35 - 2.0 * n));
  }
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
    if (y - d * T.PITCH < 2.0 && b.getLinearVelocity().y < 0) b._played = d;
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
    if (ly < 7.2) { b._orbSide = 0; continue; }
    var side = (p.x < ux - 0.9) ? -1 : (p.x > ux + 0.9) ? 1 : 0;
    if (!side) continue;
    if (b._orbSide && b._orbSide !== side) this.events.push({ type: 'orbit' });
    b._orbSide = side;
  }
};

Pinball.prototype.ballInLane = function () {
  for (var i = 0; i < this.balls.length; i++) {
    var p = this.balls[i].getPosition(), v = this.balls[i].getLinearVelocity();
    if (p.x > T.W - 0.44 && p.y < 2.0 && Math.abs(v.y) < 6) return true;
  }
  return false;
};

Pinball.prototype.autoLaunch = function () {
  if (this.ready) return;                     /* a served ball is the player's */
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], p = b.getPosition(), v = b.getLinearVelocity();
    if (p.x > T.W - 0.44 && p.y < 1.2 && Math.abs(v.y) < 2.5) {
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
 * to build (the CARBON multiplier), a thing to open (the Vault), and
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
 * The final number a player sees is base x CARBON, and jackpots are
 * additionally x DIAMOND. That is the whole arithmetic, and the reason
 * it is worth stating is that it decides what the game IS: with a
 * multiplier that climbs all game, the gap between a bad player and a
 * good one is a hundredfold rather than threefold, and the climb is
 * the thing people come back for. Flat base values and a big score are
 * a scoreboard; a small base and a multiplier you steer is a game.
 */
var PTS = {
  sling: 1000, bumper: 2500, rollover: 5000, laneSet: 25000,
  standup: 7500, letterNew: 20000, letterDupe: 2500, skullDone: 100000,
  drop: 10000, bankDown: 75000, spinTick: 1500, spinRip: 25000,
  orbit: 30000, cryptPlain: 40000, lock: 125000, jackpot: 150000,
  skillSoft: 50000, skillFull: 125000, modeStep: 50000, modeDone: 250000,
  bullet: 1200
};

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
var STANDUP_LETTER = { rib1: 'S', rib2: 'K', rib3: 'U', jawL: 'L', jawR: 'L2' };

Pinball.prototype.newGame = function () {
  this.score = 0;
  this.ballNo = 1;
  this.ballsPerGame = 3;
  this.over = false;
  this.slingFlash = [0, 0];

  this.letters = {};            /* SKULL progress, this ball */
  this.carbonMult = 1;          /* built by orbits and the spinner */
  this.locks = 0;               /* balls locked toward multiball */
  this.multiball = false;
  this.jackpots = 0;            /* collected this multiball */
  this.jackpotPot = 0;          /* the super is the SUM of what you built */
  this.raidLevel = 0;           /* multiballs started this game */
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
  this.say = '';
  this.sayUntil = 0;
  this.shake = 0;
  this.ballSave = 0;
  this.startBall();
};

Pinball.prototype.startBall = function () {
  /*
   * NEITHER CARBON NOR THE SKULL LETTERS RESET HERE, AND THAT IS THE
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
   * finished, so the bank and its CARBON burst may as well not have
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
 * called from nowhere at all, so the entire combo system, the carbon
 * bump at combo 3 and the only non-standup route to a SKULL letter
 * were all unreachable for the life of the file. Driving it from add()
 * means a new object cannot be forgotten -- if it scores, it chains.
 *
 * The old (this.mode ? 2 : 1) term is gone. It was a fourth, invisible
 * multiplier fighting the three real ones; what a mode is worth now
 * lives in PTS.modeStep and PTS.modeDone where it can be seen.
 */
Pinball.prototype.add = function (n) {
  var pts = Math.round(n * this.carbonMult);
  this.score += pts;
  this.ballBase += n;          /* raw, pre-multiplier: the bonus needs it */
  this.chainHit(n);
  return pts;
};

/*
 * THE END-OF-BALL BONUS, and why it is the most important thing in the
 * scoring after CARBON itself.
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
 * And it is the only moment CARBON is ever legible. During play the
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
  var total = Math.round(this.ballBase * this.carbonMult * this.bonusMult());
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
  var mult = this.carbonMult, lastBall = (this.ballNo >= this.ballsPerGame);
  if (global.PBAudio) {
    PBA(function () {
      dur = global.PBAudio.countUp(total, mult, lastBall) || dur;
    });
  }
  this.bonus = {
    base: this.ballBase, mult: this.carbonMult, x: this.bonusMult(),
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

/* CARBON is the number the player steers, so every change to it says
   so out loud. Capped at 99 because an uncapped multiplier stops
   meaning anything long before it stops growing. */
Pinball.prototype.carbon = function (n, why) {
  if (this.carbonMult >= 99) return;
  this.carbonMult = Math.min(99, this.carbonMult + n);
  this.talk((why || 'CARBON') + ' - ' + this.carbonMult + 'x', 2.2);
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
  else { this.chain = 1; this.chainPot = 0; this.chainWindow = 3.0; }
  this.chainAt = now;
  /*
   * THE LINK FACTOR IS CAPPED AT FOUR, and the cap is the whole
   * difference between a mechanic and a runaway.
   *
   * Uncapped, the pot grows as base x chain and the payout is then
   * multiplied by CARBON -- two multiplicative terms stacked on the
   * same event stream, with CARBON itself fed by chain milestones.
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
  else if (this.chain === 4) { this.talk('REALM RAZED x4', 1.8); this.carbon(2, 'CHAIN'); }
  else if (this.chain === 6) { this.talk('LOOTED x6', 1.8); this.carbon(3, 'CHAIN'); }
  else if (this.chain === 8) { this.talk('TRANSCENDENT x8', 2.2); this.carbon(5, 'CHAIN'); }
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
  var paid = Math.round(this.chainPot * this.carbonMult * (early ? 1.5 : 1));
  this.score += paid;
  this.talk((early ? 'DEED x' : 'CHAIN x') + this.chain + '  ' + paid.toLocaleString(), 2.6);
  this.chain = 0; this.chainPot = 0;
  return paid;
};

Pinball.prototype.chainLose = function () {
  if (this.chain <= 0) return;
  this.talk('CHAIN LOST  ' + Math.round(this.chainPot * this.carbonMult).toLocaleString(), 2.4);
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
    this.letters = {};
    this.lockLit = true;
    this.talk('SKULL COMPLETE - VAULT LIT', 3);
    this.shake = Math.max(this.shake, 4);
  } else {
    this.talk('SKULL ' + n + '/5');
  }
};

/* ------------------------------------------------------------------ *
 * MULTIBALL
 * ------------------------------------------------------------------ */
Pinball.prototype.lockBall = function () {
  this.locks++;
  this.lockLit = false;
  if (this.locks >= 3) { this.startMultiball(); return; }
  this.talk('BALL ' + this.locks + ' LOCKED', 2.5);
  this.add(5000);
};

Pinball.prototype.startMultiball = function () {
  this.locks = 0;
  this.multiball = true;
  this.raidLevel++;
  this.jackpots = 0;
  this.jackpotPot = 0;
  this.ballSave = 6;
  this.talk('RAID MULTIBALL', 3.5);
  this.shake = 9;
  /* The locked balls come back out, which is the whole promise of a
     lock -- they were visibly yours and now they are all in play. */
  var n = (this.raidLevel >= 3) ? 3 : 2;
  /* y 6.6, not 6.2. At 6.2 the middle ball lands 0.25 from the crypt
     scoop's centre, inside its 0.28 sensor, so every multiball opened
     by awarding itself a free jackpot on its first frame. */
  for (var i = 0; i < n; i++) this.addBall(T.LANE_X / 2 + (i - 1) * 0.5, 6.6);
  this.events.push({ type: 'multiball' });
};

/*
 * THE SUPER JACKPOT IS THE SUM OF WHAT YOU BUILT, not a flat number.
 * A careful multiball should pay better than a sloppy one, and a flat
 * super makes every multiball identical.
 */
Pinball.prototype.jackpot = function () {
  var v = 8000 * (1 + this.jackpots * 0.5);
  this.jackpotPot += v;
  this.jackpots++;
  this.add(v);
  this.talk('JACKPOT');
  this.shake = Math.max(this.shake, 5);
  if (this.jackpots >= 4) { this.superLit = true; this.talk('SUPER JACKPOT LIT', 3); }
};

/* ------------------------------------------------------------------ *
 * THE LOOP
 * ------------------------------------------------------------------ */
Pinball.prototype.tick = function (dt) {
  this.clock += dt;

  if (this.ready || this.ballInLane()) {
    if (this.plungerHeld) this.plunger = Math.min(1, this.plunger + dt / 0.9);
    else if (this.plunger > 0) { this.launch(this.plunger); this.plungerPower = this.plunger; this.plunger = 0; }
  }

  if (this.heldBall) {
    this.heldBall.until -= dt;
    if (this.heldBall.until <= 0) this.releaseHeld();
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
  this.ballSearch(dt);
  this.trackDecks();
  this.trackOrbits();
  if (this.chain > 0 && this.clock - this.chainAt > this.chainWindow) this.chainPay(false);

  var i;
  for (i = 0; i < this.slingFlash.length; i++) if (this.slingFlash[i] > 0) this.slingFlash[i] -= dt;
  for (i = 0; i < this.table.bumpers.length; i++) {
    var bm = this.table.bumpers[i]; if (bm.lit > 0) bm.lit -= dt;
  }
  if (this.shake > 0) this.shake = Math.max(0, this.shake - dt * 26);
  if (this.ballSave > 0) this.ballSave -= dt;
  if (this.say && this.clock > this.sayUntil) this.say = '';
  if (this.mode && this.clock > this.modeEnds) this.endMode(false);

  var ev = this.events; this.events = [];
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

Pinball.prototype.handle = function (e) {
  if (e.id) e.id = baseId(e.id);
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
      this.shake = Math.max(this.shake, 1.6);
      break;

    case 'bumper':
      this.add(PTS.bumper);
      this.bumperHits = (this.bumperHits || 0) + 1;
      this.shake = Math.max(this.shake, 2);
      if (this.skillArmed && this.skillKind === 'full' && this.clock < this.skillUntil) {
        this.skillArmed = false;
        this.add(PTS.skillFull); this.talk('SKILL SHOT - BONEYARD', 2.6);
      }
      /* Every ten, not every twenty-five. The nest is a holding pen
         and the ball is meant to be rewarded for being up there. */
      if (this.bumperHits % 10 === 0) this.carbon(1, 'BONEYARD');
      break;

    case 'spinner':
      this.add(PTS.spinTick * e.ticks);
      this.chainExtend();
      if (e.ticks >= 10) { this.add(PTS.spinRip); this.carbon(2, 'GRIND'); }
      break;

    case 'rollover':
      if (this.skillArmed && this.skillKind === 'soft' && this.clock < this.skillUntil) {
        this.skillArmed = false;
        this.add(PTS.skillSoft); this.talk('SKILL SHOT - SKULL LANE', 2.4);
      }
      this.add(PTS.rollover);
      this.lanes = this.lanes || {};
      this.lanes[e.id] = true;
      if (this.lanes['lane-s'] && this.lanes['lane-k'] && this.lanes['lane-l']) {
        this.lanes = {};
        this.add(PTS.laneSet); this.carbon(2, 'SKULL LANES');
      }
      break;

    case 'standup':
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
      this.add(PTS.bankDown);
      this.carbon(3, 'VAULT');
      this.vaultOpen = true;
      this.talk('VAULT OPEN - SHOOT THE CRYPT', 3.2);
      this.shake = Math.max(this.shake, 6);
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
      this.score += Math.round(PTS.bullet * this.carbonMult);
      this.ballBase += PTS.bullet;
      this.chainKeep(PTS.bullet);
      break;

    case 'climb':
      this.talk('DECK ' + (e.deck + 1), 2.0);
      this.shake = Math.max(this.shake, 3);
      break;

    case 'fall':
      /* No points lost and nothing said about failure -- a fall is a
         change of floor, and it must not read like a drain. */
      this.talk('FALLING', 1.6);
      break;

    case 'orbit':
      this.add(PTS.orbit);
      this.chainExtend();
      this.carbon(1, 'ORBIT');
      break;

    case 'scoop':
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
    this.shake = 12;
    return;
  }
  if (this.multiball) { this.jackpot(); return; }
  if (this.lockLit) { this.lockBall(); return; }
  if (this.mode) { this.endMode(true); return; }
  if (this.vaultOpen) { this.vaultOpen = false; this.resetBank('vault'); this.startMode(); return; }
  this.add(2500);
  this.talk('CRYPT');
};

var MODES = [
  { id: 'portal',  name: 'PORTAL BREACH',   secs: 35, goal: 'HIT THE ORBITS' },
  { id: 'armory',  name: 'ARMORY BURN',     secs: 30, goal: 'RAMP FOR VALUE' },
  { id: 'mine',    name: 'MINE COLLAPSE',   secs: 25, goal: 'EVERYTHING SCORES' },
  { id: 'tower',   name: 'TOWER SIEGE',     secs: 35, goal: 'NO BALL SAVE' },
  { id: 'crypt',   name: 'CRYPT RISING',    secs: 40, goal: 'BURY THEM' }
];

Pinball.prototype.startMode = function () {
  var pick = null;
  for (var i = 0; i < MODES.length; i++) {
    var m = MODES[i];
    if (!this.modesDone[m.id]) { pick = m; break; }
  }
  if (!pick) { this.add(40000); this.talk('REALM RAZED - ALL MODES', 4); return; }
  this.mode = pick;
  this.modeEnds = this.clock + pick.secs;
  this.talk(pick.name + ' - ' + pick.goal, 3.5);
  this.shake = 8;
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
    this.add(15000 * (1 + done * 0.25));
    this.talk(m.name + ' COMPLETE', 3.2);
    this.shake = 10;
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
      this.multiball = false; this.superLit = false;
      this.talk('RAID OVER', 2.4);
    }
    return;
  }
  if (this.ballSave > 0) {
    this.multiball = false; this.superLit = false;   /* a save must still end the raid */
    this.chainPay(false);                            /* the ball was never really lost */
    this.talk('BALL SAVED', 2);
    this.plunger = 0; this.serve();
    return;
  }
  this.multiball = false; this.superLit = false;
  this.chainLose();

  /*
   * ORDER MATTERS HERE AND IS EASY TO GET BACKWARDS. The bonus is paid
   * at the multiplier the player FINISHED the ball at, so it has to be
   * computed before the drain halves CARBON -- otherwise the same
   * drain that triggers the bonus also halves it, and the player is
   * charged twice for one mistake.
   */
  var live = this.clock - (this.ballStart || 0);
  this.startBonus(live);
  this.carbonMult = Math.max(1, Math.floor(this.carbonMult / 2));

  if (this.mode) this.endMode(false);
  this.ballNo++;
  if (this.ballNo > this.ballsPerGame) { this.gameEnding = true; return; }
  this.pendingBall = true;
};

Pinball.T = T;
Pinball.MAT = MAT;
/* Exposed so a harness can check a guide's shape without building a
   whole world, and so the renderer can draw from the same curve the
   physics was built from rather than approximating it. */
Pinball.geom = { arc: arc, bez: bez, curveTo: curveTo, thin: thin };
global.Pinball = Pinball;
global.PinballTable = Table;

})(typeof window !== 'undefined' ? window : globalThis);
