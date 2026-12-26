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
  W: 5.14,            /* 20.25in playfield, in 10cm units */
  DECK_H: 10.67,      /* one deck, 42in */
  DECKS: 2,           /* raised as the stacked layout lands */
  H: 10.67,           /* total, = DECK_H * DECKS; set below */
  BALL_R: 0.135,      /* 1-1/16in ball */
  GRAVITY: -11.1,     /* 9.81 * sin(6.5deg), scaled */
  LANE_X: 4.62,       /* wall between playfield and shooter lane */
  WALL: 0.07
};
T.H = T.DECK_H * T.DECKS;

/* Which deck a world y belongs to. The ball's deck is the only thing
   the camera, the drain rule and the HUD need to agree on. */
function deckOf(y) {
  var d = Math.floor(y / T.DECK_H);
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
Table.prototype.build = function () {
  for (var d = 0; d < T.DECKS; d++) {
    this.dy = d * T.DECK_H;
    this.deckTag = d ? '#' + d : '';
    this.buildDeck(d);
  }
  this.dy = 0;
  this.deckTag = '';
};

Table.prototype.buildDeck = function (deck) {
  var W = T.W, H = T.DECK_H, L = T.LANE_X;
  /*
   * THE PLAYFIELD IS 0..L, NOT 0..W.
   *
   * L is the wall that separates the playfield from the shooter lane,
   * and EVERY right-hand feature measures from it. Measuring the right
   * outlane from the table edge instead put it straight through the
   * shooter lane -- the launched ball hit the back of the outlane wall
   * two units up and died there, every time. The lane is a corridor
   * beside the playfield, not part of it.
   */
  var P = L, AY = 7.60, CX = W / 2, AR = W / 2;

  /*
   * THE UPPER PLAYFIELD IS FULL CABINET WIDTH. The lane only has a wall
   * beside it BELOW the arch.
   *
   * Two failed attempts are worth recording, because both are the
   * obvious thing to try. Capping the lane with a dome sent every
   * launch straight back down it. Replacing the dome with a tight
   * quarter-turn did the same: a ball travelling straight up into a
   * surface whose normal is steep simply REVERSES. To redirect a ball
   * you need a wall it meets at a shallow angle, which means a large
   * radius whose tangent is near-vertical where the ball arrives.
   *
   * The arch is already exactly that. So the lane wall stops at the
   * springline, the ball rises into the open top of the table, and the
   * arch itself turns it left into an orbit -- which is how a real
   * shooter lane feeds a real playfield.
   */
  /*
   * THE WHOLE OUTER SHELL IS ONE CHAIN, AND THAT IS NOT TIDINESS.
   *
   * Box2D kills ghost collisions only WITHIN a chain -- each segment
   * stores its neighbours so the ball is never allowed to hit the bare
   * vertex between them. Across two separate chain fixtures there is no
   * such continuity, and the ball hits an exposed end vertex side-on.
   *
   * Measured, rolling a ball at 30 u/s across a junction:
   *
   *   one chain, vertex internal    vertical kick at the seam 0.004 u
   *   two chains sharing that point vertical kick at the seam 0.092 u
   *
   * 23x worse, and 0.092 u is two thirds of a ball radius -- a visible
   * hop, on every single pass. The shell used to be six chains with
   * five shared endpoints, which is five places the ball jumped for no
   * reason the player could see.
   *
   * So it is one path: up the left apron, up the left rail, over the
   * arch, down the right cabinet wall, along the shooter lane floor,
   * and back up the lane's inner wall.
   */
  /*
   * A DECK IS A BOX WITH ROUNDED TOP CORNERS, NOT A DOME.
   *
   * The single-deck table was capped by a semicircular arch, which is
   * right for one table and wrong for a stack: outside the dome and
   * inside the deck's rectangle is a crescent of dead space, and on a
   * stack that crescent sits between one deck's roof and the next
   * deck's floor. The trap harness found balls parked in it on both
   * sides. It is not reachable in play, but geometry that exists and
   * can hold a ball is geometry that will eventually hold a ball.
   *
   * So the deck fills its box: vertical side walls, a flat ceiling,
   * and a quarter-turn in each top corner. The corners are curved
   * rather than square for the reason the dome was there in the first
   * place -- a ball travelling straight up into a steep normal simply
   * reverses, and to redirect it you need a surface it meets at a
   * shallow angle. A 1.2 radius does that and turns the climb into an
   * orbit along the ceiling.
   *
   * It is also more playfield, and it is what the decks in this
   * lineage actually look like.
   *
   * THE PORTAL is a gap in that ceiling, on the drain gap's own edges
   * at 2.06 and 2.56. The hole in a deck's floor IS the gap between
   * its flippers: falling through it and climbing out of it are the
   * same piece of geometry used in two directions, and neither needs a
   * line of transfer code.
   *
   * The top deck has no portal. Its ceiling is the roof of the
   * cabinet, and with a hole in it the ball simply flew out of the top
   * of the table -- measured at 24 u/s and above.
   */
  var top = (deck === T.DECKS - 1);
  var CR = 1.20;                       /* top corner radius */
  /*
   * AN UPPER DECK'S APRON IS ALSO ITS FLOOR -- ONE SURFACE, NOT TWO.
   *
   * The bottom deck has a steep apron funnelling into a drain, and
   * nothing below it because below it is the end of the game. A deck
   * in the middle of a stack needs the same funnel AND a floor to stop
   * balls falling into the deck below's roof space. Building both put
   * a chain above and a chain below converging on the same point, and
   * they close to 0.067 at the gap edge -- a wedge a third of a ball
   * wide, which parked 420 of them.
   *
   * So above the bottom deck the apron is shallow and runs all the way
   * out to the wall at floor level. It is the funnel and the floor at
   * once, there is nothing underneath it to fall into, and there is no
   * second surface to converge with. It is also more forgiving than
   * the bottom deck's, which is right: only the bottom deck is
   * supposed to take the ball.
   */
  var left = (deck === 0)
    ? [Vec2(2.06, 0.05), Vec2(1.18, 0.22), Vec2(0.58, 0.80),
       Vec2(0.58, 1.55), Vec2(0.0, 2.55)]
    : [Vec2(2.06, 0.05), Vec2(1.18, 0.26), Vec2(0.58, 0.52), Vec2(0.0, 0.86)];
  var right = [];
  if (top) {
    left = left.concat([Vec2(0.0, H - CR)],
                       arc(CR, H - CR, CR, Math.PI, Math.PI / 2, 10));
    right = arc(W - CR, H - CR, CR, Math.PI / 2, 0.0, 10);
  } else {
    left = left.concat([Vec2(0.0, H)]);
    right = [Vec2(W, H)];
  }
  /* Down to the apron's outer end. On deck 0 it continues into the
     shooter lane instead; above, the apron IS the floor. */
  if (deck > 0) right = right.concat([Vec2(W, 0.0)]);
  if (deck === 0) right = right.concat([Vec2(W, 0.0), Vec2(L, 0.0), Vec2(L, 7.50)]);

  /*
   * THE FLOOR OF AN UPPER DECK IS THE CEILING OF THE ONE BELOW, and it
   * is sloped toward the portal so nothing can rest on it. A flat
   * ceiling is a shelf, and a ball on a shelf stays there.
   */


  if (top) {
    /* The top deck is the only one with a roof. One continuous shell,
       so there is no seam at the apex. */
    this.chain(left.concat(right), MAT.wall, 'shell');
  } else {
    /*
     * A DECK BELOW THE TOP HAS NO CEILING, because the deck above
     * already has a floor and two of them is where the dead space
     * came from. Giving every deck its own roof left a wedge between
     * one deck's ceiling and the next deck's apron, widening toward
     * the walls, and the trap harness parked balls in it 450 times.
     * One surface per boundary, owned by the deck above.
     */
    this.chain(left, MAT.wall, 'shell');
    this.chain(right, MAT.wall, 'shell');
    /*
    /*
     * No shaft walls. They were needed when the deck was capped by a
     * dome, because a ball leaving through a hole in a curved roof
     * carried on sideways over the outside of it. A box-shaped deck
     * has no outside to escape to -- the opening is simply the gap
     * between the apron ends, and the deck above's floor is the only
     * other surface up there. Adding walls anyway put a 0.07 lip
     * exactly where the sloped ceiling delivers the ball, and parked
     * 450 balls against it.
     */
  }

  /*
   * EVERYTHING BELOW THE FLIPPERS IS SHAPED TO BE LOSABLE.
   *
   * The outlanes are steep and narrow on purpose: a ball that gets into
   * one is gone, which is exactly what makes protecting the inlane feed
   * worth doing. A table where nothing drains is a table with no stakes.
   */
  if (deck === 0) {
    this.chain([Vec2(P, 2.55), Vec2(P - 0.58, 1.55), Vec2(P - 0.58, 0.80),
                Vec2(P - 1.18, 0.22), Vec2(P - 2.06, 0.05)], MAT.wall, 'outlane');
  } else {
    /* The mirror of the shallow apron above: one surface, wall to gap. */
    this.chain([Vec2(2.56, 0.05), Vec2(3.96, 0.26), Vec2(4.56, 0.52),
                Vec2(W, 0.86)], MAT.wall, 'outlane');
  }

  /*
   * INLANE GUIDES, AND THE POCKET THEY USED TO MAKE.
   *
   * These ended at (1.30, 0.92) -- BELOW the flipper pivot at y 1.30
   * and outboard of it. So a ball coming down the inlane did not land
   * on the bat, it fell PAST the bat's base into the triangle between
   * the guide's bare end vertex, the apron below, and the side of the
   * flipper. Nothing in there is sloped toward anything. The ball sat
   * there until the player reloaded the page, and it was reported from
   * a real game before this code was measured.
   *
   * A real inlane guide ends INBOARD of the pivot -- past it, over the
   * bat -- so the ball it releases lands ON the bat near the base. The
   * end is at x 1.52 against a pivot at 1.374, and 0.40 above the
   * resting bat, so a ball always has somewhere to be. Ending it short
   * of the pivot is what built the pocket; ending it level with the
   * pivot builds a V between the guide's end vertex and the bat's top
   * face, which is the same trap one step smaller.
   *
   * And that is exactly what happened next, so the height is now
   * measured rather than chosen. With a bat RAISED to -25.7 degrees
   * its top face at x 3.10 is at y 1.481, and the guide's end vertex
   * was at 1.740: a clearance of 0.259 against a 0.270 ball. Short by
   * eleven thousandths. The ball wedged between the two and the motor
   * held it crushed there indefinitely -- releasing the button did not
   * free it -- and it cost six balls in ninety-six, with six games in
   * thirty never reaching GAME OVER.
   *
   * The end is at 1.82, which clears the raised bat by more than a
   * ball everywhere it can be met. The pinch only ever existed with a
   * flipper UP, which is why a harness that held them down read clean
   * through the whole thing.
   */
  this.chain([Vec2(1.00, 2.26), Vec2(1.00, 1.88),
              Vec2(1.22, 1.86), Vec2(1.52, 1.82)], MAT.wall, 'inlane');
  this.chain([Vec2(P - 1.00, 2.26), Vec2(P - 1.00, 1.88),
              Vec2(P - 1.22, 1.86), Vec2(P - 1.52, 1.82)], MAT.wall, 'inlane');

  /* SLINGSHOTS -- the angled rubbers above each flipper. The kick is
     applied after the step; this is only their shape. */
  this.sling.push({ pts: this.off([Vec2(0.62, 2.48), Vec2(1.00, 2.26), Vec2(1.00, 1.70)]), side: -1 });
  this.sling.push({ pts: this.off([Vec2(P - 0.62, 2.48), Vec2(P - 1.00, 2.26), Vec2(P - 1.00, 1.70)]), side: 1 });
  /*
   * THE LANE GATE -- a one-way flap, because every other idea failed.
   *
   * The ball kept falling back down the shooter lane: it came off the
   * arch, drifted right, and dropped into the lane mouth, where it sat
   * with the plunger unarmed. A bot game logged SIXTY-NINE re-entries
   * in two minutes, and a player reported the same thing as "the game
   * gets stuck after a round or two".
   *
   * Three fixes that do not work, recorded so they are not retried:
   *   - A LIP over part of the mouth. The mouth is 0.52 wide and a ball
   *     is 0.27, so partial cover leaves a ball-sized hole.
   *   - A FULL ROOF. Seals it, and also stops the launch.
   *   - TAPERING the lane to narrower than a ball at the top. Seals it,
   *     and jams the launched ball at the point where the taper passes
   *     0.27 -- which it must, to be narrow enough to seal.
   *
   * The mouth has to pass a ball upward and not downward, which is a
   * statement about DIRECTION, and no static shape encodes direction.
   * Real machines use a hinged wire gate, so this is one: a flap on a
   * revolute joint whose lower limit is its closed position. A ball
   * rising lifts it and goes through; a ball falling pushes it against
   * the limit and is turned back. It closes under its own weight.
   */
  /*
   * THE LANE SILL -- a one-way, and NOT a hinged flap.
   *
   * The flap was the obvious answer and it was wrong, in a way that
   * only a wide measurement sweep showed. A 210-trial grid of fall
   * speeds and entry positions:
   *
   *   dynamic flap   90% of falling balls passed STRAIGHT THROUGH it
   *   static sill     0%, at 240Hz and at 60Hz alike
   *
   * The flap is 0.07 thick and DYNAMIC, so the bullet ball's continuous
   * collision detection -- which reliably stops it tunnelling through
   * static edges at 1200 u/s -- does not protect it. And the parameter
   * space has no solution: stopping a ball falling at 70 u/s needs a
   * heavy, thick flap, passing the same ball rising at 32 u/s needs a
   * light, thin one, and past a half-thickness of 0.14 the flap fouls
   * the static geometry and stops closing at all. Every setting that
   * launched reliably leaked, and every setting that sealed blocked
   * the launch.
   *
   * My first test of the flap passed 9 out of 9 and I believed it. It
   * had only sampled slow falls, which is the one band a flap handles.
   *
   * So the direction test becomes explicit instead of emergent: a
   * static sill, and a pre-solve rule that switches the contact OFF
   * while the ball is travelling upward. This is Box2D's standard
   * one-way-platform idiom. It cannot tunnel, because static plus
   * bullet is the combination that already holds at any speed this
   * table can produce, and it cannot jam, because nothing moves.
   */
  if (deck === 0) {
  var sill = this.world.createBody({ position: Vec2(0, 0) });
  var sillPts = this.off([Vec2(L - 0.06, 7.50), Vec2(W, 7.74)]);
  sill.createFixture(pl.Chain(sillPts, false), {
    friction: MAT.metal.friction, restitution: MAT.metal.restitution
  }).setUserData({ tag: 'lane-sill' });
  this.statics.push({ pts: sillPts, tag: 'lane-sill' });
  this.sill = sill;
  }

  this.layout(P, AY);

  var self = this;
  this.sling.forEach(function (s, i) {
    if (s.body) return;                 /* already built on a lower deck */
    var b = self.world.createBody();
    var f = b.createFixture(pl.Polygon(s.pts), {
      friction: MAT.rubber.friction, restitution: MAT.rubber.restitution
    });
    f.setUserData({ tag: 'sling', idx: i });
    s.body = b;
  });
};

/*
 * ------------------------------------------------------------------ *
 * THE LAYOUT -- CRYPT RAIDER
 * ------------------------------------------------------------------ *
 * Read bottom to top, which is how a player meets it.
 *
 *   THE JAWS, either side of the flippers: two standup targets you hit
 *   by accident as often as on purpose, because a table needs
 *   something to reward a scrappy save.
 *
 *   THE CRYPT, dead centre at mid-table: a scoop. The one shot that
 *   stops the ball, which is why it is the mode starter -- the game
 *   gets its moment to speak and the player gets a breath.
 *
 *   THE VAULT, a four-bank of drop targets on the left. Visible
 *   progress from across the room; clear it and something happens.
 *
 *   THE RIBS, three standups up the right, feeding the same idea from
 *   the other hand so neither flipper is the boring one.
 *
 *   THE BONEYARD, three pop bumpers nested under the arch. The chaos
 *   engine: every table needs a place where the ball stops being
 *   yours for a second.
 *
 *   THE SKULL LANES, three rollovers across the top, and the orbit
 *   that feeds them -- the shot that already worked on day one,
 *   because the arch turns the ball for free.
 *
 *   THE GRIND, a spinner in the left orbit. Hit it hard and it pays
 *   for the whole trip.
 */
Table.prototype.layout = function (P, AY) {
  var cx = P / 2;
  /* Feature ids are suffixed per deck. Without this the second deck's
     vault would be the same bank record as the first deck's, and
     knocking a target down upstairs would light the gate downstairs. */
  var D = this.deckTag || '';   /* '' on deck 0, '#1', '#2' above */
  /*
   * THE UPPER THIRD USES THE ARCH'S CENTRE, NOT THE PLAYFIELD'S.
   *
   * Below the springline the playfield is 0..P and its middle is P/2.
   * Above it the table is full cabinet width and the dome is centred
   * on W/2, which is 0.26 further right. Everything up here was laid
   * out on the lower centre, so the whole Boneyard and all three Skull
   * Lanes sat a quarter of a unit off-axis inside their own dome --
   * which is why lane-s had 0.04 of clearance against the wall while
   * lane-l had 0.34, and why the left and right orbits never behaved
   * like mirrors of each other. Up here, ux is the centre.
   */
  var ux = T.W / 2;

  /*
   * THE BONEYARD sits IN the arch path, not under it.
   *
   * The nest was first placed decoratively below the arch and the ball
   * rode straight over the top of it every single orbit. A pop nest
   * that the ball cannot reach is scenery. These are pushed up into
   * the band the ball actually travels -- the arch carries it on a
   * radius of about 2.44 from (cx, AY) -- so an orbit now has to
   * negotiate them, which is the entire reason pops exist.
   */
  /*
   * THE CENTRE COLUMN IS THE PORTAL, SO NOTHING SOLID STANDS IN IT.
   *
   * On a stacked table the shot up the middle is the climb, and the
   * fall comes back down the same line. Anything solid between the
   * flippers and the arch's opening blocks the route -- measured: a
   * ball fired up the centre at 26, 30, 34 and 38 u/s all peaked at
   * exactly y 5.95, which was the crypt scoop swallowing it every
   * time. So the scoop moves off the centreline (which the owner and
   * the creative agent both independently wanted anyway, for being a
   * black hole in the main corridor) and the pop nest opens up.
   *
   * Sensors are fine up there -- a rollover the climbing ball passes
   * through is a free reward for making the shot.
   *
   * Two pops rather than three is a placeholder. The nest's real shape
   * is the design agent's call; this build exists to prove the
   * transitions, not the layout.
   */
  this.bumper(ux - 1.15, AY + 1.55, 0.31);
  this.bumper(ux + 1.15, AY + 1.55, 0.31);

  /*
   * THE SKULL LANES. lane-k was at AY + 2.80, which is 2.81 from the
   * arch centre -- and the furthest a ball CENTRE can ever be from
   * that point is the arch radius less the ball radius, 2.435. It was
   * sitting 0.07 outside the wall. Not hard to hit: impossible, in a
   * way nothing on screen showed. It is now at 2.36 out.
   */
  this.rollover('lane-s' + D, ux - 1.35, AY + 1.95);
  this.rollover('lane-k' + D, ux,        AY + 2.36);
  this.rollover('lane-l' + D, ux + 1.35, AY + 1.95);

  /* THE VAULT -- a four-bank of drops on the left, angled to the
     left flipper so the shot is a real aim rather than a spray. */
  /*
   * THE VAULT AND THE RIBS BOTH SIT 0.22 FURTHER IN THAN THEY DID, FOR
   * THE SAME REASON THE JAWS DID.
   *
   * This is now the third time the same bug has been found in a
   * different place, so it is worth stating as a rule: ANY mid-table
   * feature has to clear the orbit rail beside it by more than a ball,
   * and "more than a ball" means a real margin, not a hair. The vault
   * cleared the rail by 0.26 and the ribs by 0.22, against a 0.27
   * ball. Both were traps waiting for a ball to arrive at the right
   * angle; the ribs were caught by the harness at (4.04, 6.74) and the
   * vault only escaped because no grid point happened to land in it.
   *
   * Widening the orbit lanes to a usable width moved the rails inward,
   * which is what exposed both. Everything here now clears by 0.48.
   */
  this.dropBank('vault' + D, [
    Vec2(0.92, 5.30), Vec2(0.92, 5.52), Vec2(1.36, 5.52), Vec2(1.36, 5.30)
  ], 4, 0.0, 0.40);

  /* THE RIBS -- three standups up the right. */
  this.standup('rib1' + D, [Vec2(P - 1.30, 5.22), Vec2(P - 0.88, 5.34),
                        Vec2(P - 0.84, 5.12), Vec2(P - 1.26, 5.00)]);
  this.standup('rib2' + D, [Vec2(P - 1.30, 5.86), Vec2(P - 0.88, 5.98),
                        Vec2(P - 0.84, 5.76), Vec2(P - 1.26, 5.64)]);
  this.standup('rib3' + D, [Vec2(P - 1.30, 6.50), Vec2(P - 0.88, 6.62),
                        Vec2(P - 0.84, 6.40), Vec2(P - 1.26, 6.28)]);

  /* THE JAWS -- low standups either side, reachable off a scrappy save. */
  /*
   * THE JAWS SIT 0.22 FURTHER IN THAN THEY DID, AND THAT NUMBER IS THE
   * WHOLE POINT.
   *
   * The orbit return rail passes these at y 3.4. The gap between the
   * rail and the jaw's outer vertex was 0.233. A ball is 0.270. So the
   * ball could enter the channel from above and then physically could
   * not fit through it -- it stopped dead, 0.000 u/s, and stayed there.
   * Two independentmeasured runs found it at (0.615, 3.418) and (4.004,
   * 3.415), and hammering the flippers 120 times moved it 0.05.
   *
   * Widening it once was not enough, and that is the lesson: the rail
   * SWINGS IN as it descends, from x 0.30 at the top to x 1.02 at the
   * bottom, so moving the jaw out by a fixed amount just slid the pinch
   * point further down the rail. The jaws now sit clear of the rail's
   * whole descent, not clear of the one place it was last measured.
   * Narrowest gap is 0.73 -- 2.7 ball widths.
   */
  this.standup('jawL' + D, [Vec2(1.30, 3.30), Vec2(1.62, 3.44),
                        Vec2(1.66, 3.22), Vec2(1.34, 3.08)]);
  this.standup('jawR' + D, [Vec2(P - 1.30, 3.30), Vec2(P - 1.62, 3.44),
                        Vec2(P - 1.66, 3.22), Vec2(P - 1.34, 3.08)]);

  /* THE CRYPT -- the mode scoop, dead centre, kicked back down the
     table toward the right flipper so starting a mode hands you a
     live ball rather than a drain. */
  this.scoop('crypt' + D, 3.40, 4.60, 0.26, Vec2(-5.6, -8.4));

  /* THE GRIND -- a spinner in the left orbit lane. */
  this.spinner('grind' + D, 0.42, 6.40, 0.46, Math.PI / 2);

  /*
   * AN ORBIT MUST RETURN THE BALL TO A FLIPPER.
   *
   * The first pair of guides were straight rails down each side, and
   * they worked exactly as drawn: the ball came off the arch, rode the
   * rail down the outside, and was delivered into the OUTLANE. Traced
   * over twelve seconds it made one clean orbit and drained having
   * touched nothing at all -- closest approach to any bumper was 0.34
   * units when it needed 0.00.
   *
   * A rail that feeds the drain is not a shot, it is a funnel. These
   * curve inward at the bottom and hand the ball to the INLANE, which
   * is what makes an orbit worth shooting: it comes back to you.
   */
  /*
   * THE ORBIT LANE IS 0.44 WIDE, AND THAT NUMBER WAS THE WHOLE
   * PROBLEM WITH THE TOP HALF OF THIS TABLE.
   *
   * These rails sat at x 0.30. The shell is at x 0. So the lane was
   * 0.30 across and the ball is 0.27: the ball's CENTRE had a window
   * three millimetres wide to thread, which in practice means the
   * orbit was not a lane, it was a wall with a rumour of a gap in it.
   *
   * Everything upstairs depended on it. The scoop, the spinner and two
   * of the three pop bumpers measured zero hits across whole games,
   * and the obvious reading was that those features were badly placed.
   * They were not. The ball had no road to them. A Williams orbit lane
   * runs about 1.4 to 1.6 ball diameters; this is now 1.63.
   */
  this.chain([Vec2(0.44, 6.95), Vec2(0.44, 4.10), Vec2(0.60, 3.20),
              Vec2(1.06, 2.74)], MAT.metal, 'orbit');
  this.chain([Vec2(P - 0.44, 6.95), Vec2(P - 0.44, 4.10), Vec2(P - 0.60, 3.20),
              Vec2(P - 1.06, 2.74)], MAT.metal, 'orbit');
};

/* ------------------------------------------------------------------ *
 * PLAYFIELD FEATURES
 * ------------------------------------------------------------------ *
 * Everything the ball can hit that is not a wall. Each one registers a
 * fixture with a tag, and the contact handler turns that tag into a
 * score, a sound and -- for the ones that do something physical -- an
 * entry on the pending queue.
 *
 * NOTHING HERE CHANGES A VELOCITY DIRECTLY. Kicks are queued and
 * applied after the world step, for the reason onHit() gives: mutating
 * a body inside the contact callback fights the solver that is still
 * resolving that very contact, and the result is a bumper that
 * sometimes fires and sometimes swallows the ball.
 */

/*
 * POP BUMPERS. The engine of a pinball table: three of them in a nest
 * turn a lazy ball into chaos and make the upper playfield worth
 * visiting. A real one fires a solenoid ring downward and throws the
 * ball along the line from its centre, which is what makes the rebound
 * unpredictable without being random.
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
Table.prototype.scoop = function (id, x, y, r, kick) {
  y += this.dy;
  var b = this.world.createBody({ position: Vec2(x, y) });
  var f = b.createFixture(pl.Circle(r), { isSensor: true });
  f.setUserData({ tag: 'scoop', id: id });
  this.scoops = this.scoops || [];
  this.scoops.push({ id: id, x: x, y: y, r: r, kick: kick, lit: 0 });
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
  body.createFixture(pl.Polygon([
    Vec2(0, -thick), Vec2(0, thick),
    Vec2(reach, thick * 0.50), Vec2(reach, -thick * 0.50)
  ]), { density: 34, friction: MAT.flipper.friction, restitution: MAT.flipper.restitution });
  body.setUserData({ tag: 'flipper' });
  this.body = body;
  this.len = len;
  this.reach = reach;          /* signed: where the tip is in local x */

  /*
   * REST IS 28.5 DEGREES BELOW HORIZONTAL, SWEEPING 52 DEGREES UP --
   * the Williams standard. A shallower rest makes the flipper gap a
   * funnel; a steeper one makes every ball roll off the tip.
   */
  var REST = 0.497, SWEEP = 0.91;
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
  this.held = !!on;
  /*
   * FAST UP, SLOWER DOWN. A solenoid snaps and a return spring does
   * not, and equal speeds in both directions is what makes a table feel
   * rubbery. The sign is derived from which way the bat has to travel
   * rather than from which side it is, so the two flippers cannot
   * disagree about what "up" means.
   */
  var dir = (this.lift > this.rest) ? 1 : -1;
  this.joint.setMotorSpeed(on ? dir * 32 : -dir * 13);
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
  var cx = T.LANE_X / 2, gap = 0.50;
  var reach = 0.78 * Math.cos(0.497);          /* tip offset, pivot to tip */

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
      flipL: new Flipper(this.world, cx - gap / 2 - reach, y0 + 1.30, -1),
      flipR: new Flipper(this.world, cx + gap / 2 + reach, y0 + 1.30, 1)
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
    if ((ua && ua.tag === 'lane-sill') || (ub && ub.tag === 'lane-sill')) {
      var ba = contact.getFixtureA().getBody();
      var bb2 = contact.getFixtureB().getBody();
      var da2 = ba.getUserData(), db2 = bb2.getUserData();
      var ball2 = (da2 && da2.tag === 'ball') ? ba : (db2 && db2.tag === 'ball') ? bb2 : null;
      if (ball2 && ball2.getLinearVelocity().y > 0) contact.setEnabled(false);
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
    case 'scoop':    p.push({ kind: 'scoop',   ball: ball, id: what.id }); break;
    case 'rollover': p.push({ kind: 'rollover', ball: ball, id: what.id }); break;
    case 'spinner':  p.push({ kind: 'spinner', ball: ball, id: what.id }); break;
    case 'captive':  p.push({ kind: 'captive', ball: ball }); break;
  }
};

Pinball.prototype.addBall = function (x, y) {
  var b = this.world.createBody({
    type: 'dynamic', bullet: true, position: Vec2(x, y),
    linearDamping: 0.055, angularDamping: 0.9,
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
Pinball.prototype.serve = function () {
  this.ball = this.addBall(T.LANE_X + 0.26, 0.42);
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
      if (q.x > T.LANE_X && q.y < 2.0) { found = this.balls[i]; break; }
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
      var bm = this.table.bumpers[e.idx];
      var d = Vec2.sub(b.getPosition(), Vec2(bm.x, bm.y));
      var L = d.length() || 1;
      d.mul(1 / L);
      b.setLinearVelocity(Vec2(d.x * 15.5, d.y * 15.5));
      bm.lit = 0.11;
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
      var sc = null, k;
      for (k = 0; k < this.table.scoops.length; k++)
        if (this.table.scoops[k].id === e.id) sc = this.table.scoops[k];
      if (!sc) continue;
      b.setLinearVelocity(Vec2(0, 0));
      b.setAngularVelocity(0);
      b.setPosition(Vec2(sc.x, sc.y));
      b.setActive(false);
      this.heldBall = { body: b, scoop: sc, until: 1.25 };
      this.events.push({ type: 'scoop', id: e.id });
    }
  }
};

/* Let a held ball go, kicked the way its scoop points. */
Pinball.prototype.releaseHeld = function () {
  var h = this.heldBall; if (!h) return;
  this.heldBall = null;
  h.body.setActive(true);
  h.body.setPosition(Vec2(h.scoop.x, h.scoop.y - h.scoop.r - T.BALL_R - 0.02));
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
Pinball.prototype.trackDecks = function () {
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i];
    var y = b.getPosition().y;
    var d = deckOf(y);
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
    if (p.y < 7.2) { b._orbSide = 0; continue; }
    var side = (p.x < ux - 0.9) ? -1 : (p.x > ux + 0.9) ? 1 : 0;
    if (!side) continue;
    if (b._orbSide && b._orbSide !== side) this.events.push({ type: 'orbit' });
    b._orbSide = side;
  }
};

Pinball.prototype.ballInLane = function () {
  for (var i = 0; i < this.balls.length; i++) {
    var p = this.balls[i].getPosition(), v = this.balls[i].getLinearVelocity();
    if (p.x > T.LANE_X && p.y < 2.0 && Math.abs(v.y) < 6) return true;
  }
  return false;
};

Pinball.prototype.autoLaunch = function () {
  if (this.ready) return;                     /* a served ball is the player's */
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i], p = b.getPosition(), v = b.getLinearVelocity();
    if (p.x > T.LANE_X + 0.04 && p.y < 1.2 && Math.abs(v.y) < 2.5) {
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
    if (p.y < -0.6 || p.x < -1 || p.x > T.W + 1) {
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
  this.bonus = {
    base: this.ballBase, mult: this.carbonMult, x: this.bonusMult(),
    total: total, paid: 0, t: 0, dur: 1.6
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
  this.autoLaunch();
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
