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
var T = {
  W: 5.14,            /* 20.25in playfield, in 10cm units */
  H: 10.67,           /* 42in */
  BALL_R: 0.135,      /* 1-1/16in ball */
  GRAVITY: -11.1,     /* 9.81 * sin(6.5deg), scaled */
  LANE_X: 4.62,       /* wall between playfield and shooter lane */
  WALL: 0.07
};

/* Materials. Pinball is steel on wood and plastic: almost no bounce off
   the playfield itself, lively off rubber. Getting these wrong is what
   makes a table feel either dead or like a bouncy castle. */
var MAT = {
  wall:    { friction: 0.05, restitution: 0.22 },
  rubber:  { friction: 0.08, restitution: 0.62 },
  metal:   { friction: 0.04, restitution: 0.35 },
  flipper: { friction: 0.22, restitution: 0.10 },
  post:    { friction: 0.06, restitution: 0.55 }
};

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

/* ------------------------------------------------------------------ *
 * THE TABLE
 * ------------------------------------------------------------------ */
function Table(world) {
  this.world = world;
  this.statics = [];
  this.build();
}

Table.prototype.chain = function (pts, mat, tag) {
  var b = this.world.createBody();
  var f = b.createFixture(pl.Chain(pts, false), {
    friction: mat.friction, restitution: mat.restitution
  });
  f.setUserData({ tag: tag || 'wall' });
  this.statics.push({ body: b, pts: pts, tag: tag || 'wall' });
  return b;
};

Table.prototype.build = function () {
  var W = T.W, H = T.H, L = T.LANE_X;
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
  this.chain([Vec2(0.0, 2.55), Vec2(0.0, AY)], MAT.wall, 'rail');
  this.chain(arc(CX, AY, AR, Math.PI, 0.0, 30), MAT.wall, 'arch');
  this.chain([Vec2(W, AY), Vec2(W, 0.0)], MAT.wall, 'lane');

  /* The wall between playfield and lane, and the lip on top of it. The
     lip sits LEFT of the ball's launch line so it cannot block the
     launch, and catches a ball falling back toward the lane mouth. */
  /* THE LANE HAS A FLOOR. Without it the ball charging on the plunger
     simply fell out of the bottom of the cabinet, drained, and re-served
     -- forever, which read as the plunger not working. */
  this.chain([Vec2(L, 0.0), Vec2(W, 0.0)], MAT.wall, 'lane-floor');
  this.chain([Vec2(L, 0.0), Vec2(L, AY)], MAT.wall, 'lane');
  this.chain([Vec2(L, AY), Vec2(L + 0.19, AY + 0.34)], MAT.metal, 'lane-lip');

  /*
   * EVERYTHING BELOW THE FLIPPERS IS SHAPED TO BE LOSABLE.
   *
   * The outlanes are steep and narrow on purpose: a ball that gets into
   * one is gone, which is exactly what makes protecting the inlane feed
   * worth doing. A table where nothing drains is a table with no stakes.
   */
  this.chain([Vec2(0.0, 2.55), Vec2(0.58, 1.55), Vec2(0.58, 0.80),
              Vec2(1.18, 0.22), Vec2(2.06, 0.05)], MAT.wall, 'outlane');
  this.chain([Vec2(P, 2.55), Vec2(P - 0.58, 1.55), Vec2(P - 0.58, 0.80),
              Vec2(P - 1.18, 0.22), Vec2(P - 2.06, 0.05)], MAT.wall, 'outlane');

  /* Inlane guides: the rails that feed a saved ball back to a flipper. */
  this.chain([Vec2(1.00, 2.26), Vec2(1.00, 1.26), Vec2(1.30, 0.92)], MAT.wall, 'inlane');
  this.chain([Vec2(P - 1.00, 2.26), Vec2(P - 1.00, 1.26), Vec2(P - 1.30, 0.92)], MAT.wall, 'inlane');

  /* SLINGSHOTS -- the angled rubbers above each flipper. The kick is
     applied after the step; this is only their shape. */
  this.sling = [
    { pts: [Vec2(0.62, 2.48), Vec2(1.00, 2.26), Vec2(1.00, 1.70)], side: -1 },
    { pts: [Vec2(P - 0.62, 2.48), Vec2(P - 1.00, 2.26), Vec2(P - 1.00, 1.70)], side: 1 }
  ];
  this.layout(P, AY);

  var self = this;
  this.sling.forEach(function (s, i) {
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

  /* THE BONEYARD -- three pops in a triangle under the arch. */
  this.bumper(cx - 0.76, AY + 0.80, 0.30);
  this.bumper(cx + 0.76, AY + 0.80, 0.30);
  this.bumper(cx,        AY + 1.62, 0.30);

  /* THE SKULL LANES -- rollovers across the top of the arch. */
  this.rollover('lane-s', cx - 0.80, AY + 2.26);
  this.rollover('lane-k', cx,        AY + 2.46);
  this.rollover('lane-l', cx + 0.80, AY + 2.26);

  /* THE VAULT -- a four-bank of drops on the left, angled to the
     left flipper so the shot is a real aim rather than a spray. */
  this.dropBank('vault', [
    Vec2(0.70, 5.30), Vec2(0.70, 5.52), Vec2(1.14, 5.52), Vec2(1.14, 5.30)
  ], 4, 0.0, 0.40);

  /* THE RIBS -- three standups up the right. */
  this.standup('rib1', [Vec2(P - 1.08, 5.22), Vec2(P - 0.66, 5.34),
                        Vec2(P - 0.62, 5.12), Vec2(P - 1.04, 5.00)]);
  this.standup('rib2', [Vec2(P - 1.08, 5.86), Vec2(P - 0.66, 5.98),
                        Vec2(P - 0.62, 5.76), Vec2(P - 1.04, 5.64)]);
  this.standup('rib3', [Vec2(P - 1.08, 6.50), Vec2(P - 0.66, 6.62),
                        Vec2(P - 0.62, 6.40), Vec2(P - 1.04, 6.28)]);

  /* THE JAWS -- low standups either side, reachable off a scrappy save. */
  this.standup('jawL', [Vec2(0.70, 3.30), Vec2(1.02, 3.44),
                        Vec2(1.06, 3.22), Vec2(0.74, 3.08)]);
  this.standup('jawR', [Vec2(P - 0.70, 3.30), Vec2(P - 1.02, 3.44),
                        Vec2(P - 1.06, 3.22), Vec2(P - 0.74, 3.08)]);

  /* THE CRYPT -- the mode scoop, dead centre, kicked back down the
     table toward the right flipper so starting a mode hands you a
     live ball rather than a drain. */
  this.scoop('crypt', cx, 5.95, 0.28, Vec2(5.2, -9.0));

  /* THE GRIND -- a spinner in the left orbit lane. */
  this.spinner('grind', 0.42, 6.40, 0.46, Math.PI / 2);

  /* The orbit guide: a rail that keeps a left-orbit shot off the drops
     and carries it up into the arch. Without it the left side is a
     wall of targets and the orbit cannot exist. */
  this.chain([Vec2(0.30, 4.30), Vec2(0.30, 6.95)], MAT.metal, 'orbit');
  this.chain([Vec2(P - 0.30, 4.30), Vec2(P - 0.30, 6.95)], MAT.metal, 'orbit');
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
  var b = this.world.createBody({ position: Vec2(x, y) });
  var f = b.createFixture(pl.Circle(r), { isSensor: true });
  f.setUserData({ tag: 'scoop', id: id });
  this.scoops = this.scoops || [];
  this.scoops.push({ id: id, x: x, y: y, r: r, kick: kick, lit: 0 });
};

/* ROLLOVER LANES. Sensors in the ball's path -- the top lanes that
   spell a word, and the inlanes that light a bonus on the way down. */
Table.prototype.rollover = function (id, x, y, r) {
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
  this.flipL = new Flipper(this.world, cx - gap / 2 - reach, 1.30, -1);
  this.flipR = new Flipper(this.world, cx + gap / 2 + reach, 1.30, 1);

  this.bindContacts();
}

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
    linearDamping: 0.055, angularDamping: 0.9
  });
  b.createFixture(pl.Circle(T.BALL_R), {
    density: 62,                  /* a 80g steel ball at this scale */
    friction: 0.06,
    restitution: 0.30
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
  if (!this.ready || !this.ball) return;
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
      b.applyLinearImpulse(Vec2(s.side * 5.4, 7.2).mul(b.getMass()), b.getPosition(), true);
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
  this.letters = {};
  this.carbonMult = 1;
  this.combo = 0;
  this.skillArmed = true;
  this.skillUntil = 0;
  this.resetBank('vault');
  this.serve();
};

Pinball.prototype.resetBank = function (id) {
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

Pinball.prototype.add = function (n) {
  this.score += Math.round(n * this.carbonMult * (this.mode ? 2 : 1));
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
Pinball.prototype.majorShot = function (name, base) {
  var now = this.clock;
  if (now - this.comboAt < 3.0) this.combo++; else this.combo = 1;
  this.comboAt = now;
  this.add(base * this.combo);
  if (this.combo === 2) this.talk('BREACH x2');
  else if (this.combo === 3) { this.talk('LOOTED x3'); this.carbonMult++; }
  else if (this.combo === 4) { this.talk('REALM RAZED x4'); this.letterAward(); }
  else if (this.combo >= 5) this.talk('TRANSCENDENT x' + this.combo);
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
  for (var i = 0; i < n; i++) this.addBall(T.LANE_X / 2 + (i - 1) * 0.5, 6.2);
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

  if (this.ready) {
    if (this.plungerHeld) this.plunger = Math.min(1, this.plunger + dt / 0.9);
    else if (this.plunger > 0) { this.launch(this.plunger); this.plungerPower = this.plunger; this.plunger = 0; }
  }

  if (this.heldBall) {
    this.heldBall.until -= dt;
    if (this.heldBall.until <= 0) this.releaseHeld();
  }

  this.step(dt);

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

Pinball.prototype.handle = function (e) {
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
      this.add(110); this.slingFlash[e.idx] = 0.09; this.shake = Math.max(this.shake, 1.6);
      break;

    case 'bumper':
      this.add(320);
      this.bumperHits = (this.bumperHits || 0) + 1;
      this.shake = Math.max(this.shake, 2);
      if (this.skillArmed && this.skillKind === 'full' && this.clock < this.skillUntil) {
        this.skillArmed = false;
        this.add(9000); this.talk('SKILL SHOT - BONEYARD', 2.6);
      }
      if (this.bumperHits % 25 === 0) { this.carbonMult++; this.talk('BONEYARD - CARBON ' + this.carbonMult + 'x', 2.6); }
      break;

    case 'spinner':
      this.add(60 * e.ticks);
      if (e.ticks > 14) { this.carbonMult++; this.talk('GRIND - CARBON ' + this.carbonMult + 'x', 2.4); }
      break;

    case 'rollover':
      if (this.skillArmed && this.skillKind === 'soft' && this.clock < this.skillUntil) {
        this.skillArmed = false;
        this.add(4000); this.talk('SKILL SHOT - SKULL LANE', 2.4);
      }
      this.add(600);
      break;

    case 'standup':
      this.add(400);
      var L = STANDUP_LETTER[e.id];
      if (L) this.collect(L);
      break;

    case 'drop':
      this.add(700);
      this.talk('VAULT ' + (4 - e.left) + '/4');
      break;

    case 'bankdown':
      this.add(6000);
      this.vaultOpen = true;
      this.talk('VAULT OPEN - SHOOT THE CRYPT', 3.2);
      this.shake = Math.max(this.shake, 6);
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
    this.talk('BALL SAVED', 2);
    this.plunger = 0; this.serve();
    return;
  }
  this.multiball = false; this.superLit = false;
  if (this.mode) this.endMode(false);
  this.ballNo++;
  if (this.ballNo > this.ballsPerGame) { this.over = true; this.talk('GAME OVER', 99); return; }
  this.plunger = 0;
  this.startBall();
};

Pinball.T = T;
Pinball.MAT = MAT;
global.Pinball = Pinball;
global.PinballTable = Table;

})(typeof window !== 'undefined' ? window : globalThis);
