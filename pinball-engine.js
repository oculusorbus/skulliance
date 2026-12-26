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
  this.chain([Vec2(0.0, 2.55), Vec2(0.58, 1.55), Vec2(0.58, 0.80)], MAT.wall, 'outlane');
  this.chain([Vec2(P, 2.55), Vec2(P - 0.58, 1.55), Vec2(P - 0.58, 0.80)], MAT.wall, 'outlane');

  /* Inlane guides: the rails that feed a saved ball back to a flipper. */
  this.chain([Vec2(1.00, 2.26), Vec2(1.00, 1.26), Vec2(1.30, 0.92)], MAT.wall, 'inlane');
  this.chain([Vec2(P - 1.00, 2.26), Vec2(P - 1.00, 1.26), Vec2(P - 1.30, 0.92)], MAT.wall, 'inlane');

  /* SLINGSHOTS -- the angled rubbers above each flipper. The kick is
     applied after the step; this is only their shape. */
  this.sling = [
    { pts: [Vec2(0.62, 2.48), Vec2(1.00, 2.26), Vec2(1.00, 1.70)], side: -1 },
    { pts: [Vec2(P - 0.62, 2.48), Vec2(P - 1.00, 2.26), Vec2(P - 1.00, 1.70)], side: 1 }
  ];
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
  var len = 0.78, thick = 0.115;

  var anchor = world.createBody({ position: Vec2(x, y) });
  this.anchor = anchor;

  var body = world.createBody({ type: 'dynamic', position: Vec2(x, y) });
  /* A tapered bat, wider at the pivot. Built as a polygon rather than a
     box so the tip is small enough to make tip shots a real thing. */
  var s = side;
  body.createFixture(pl.Polygon([
    Vec2(0, -thick), Vec2(0, thick),
    Vec2(s * len, thick * 0.52), Vec2(s * len, -thick * 0.52)
  ]), { density: 32, friction: MAT.flipper.friction, restitution: MAT.flipper.restitution });
  body.setUserData({ tag: 'flipper' });
  this.body = body;

  /* The rest angle points down-and-out; the swing is about 52 degrees. */
  var down = side > 0 ? -0.46 : Math.PI + 0.46;
  var up   = side > 0 ? 0.46  : Math.PI - 0.46;
  this.restAngle = down;
  body.setAngle(down);

  var lo = Math.min(down, up), hi = Math.max(down, up);
  this.joint = world.createJoint(pl.RevoluteJoint({
    enableMotor: true,
    enableLimit: true,
    lowerAngle: lo,
    upperAngle: hi,
    maxMotorTorque: 2600,       /* strong enough to hold against a ball */
    motorSpeed: 0
  }, anchor, body, Vec2(x, y)));

  this.up = (side > 0) ? hi : lo;     /* which limit "flipped" means */
  this.down = (side > 0) ? lo : hi;
  this.held = false;
}

Flipper.prototype.press = function (on) {
  this.held = !!on;
  /* FAST UP, SLOWER DOWN. A solenoid snaps; the return spring does not.
     Equal speeds both ways is what makes a table feel rubbery. */
  var dir = (this.side > 0) ? 1 : -1;
  this.joint.setMotorSpeed(on ? dir * 34 : -dir * 14);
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

  this.flipL = new Flipper(this.world, 1.58, 1.26, -1);
  this.flipR = new Flipper(this.world, T.LANE_X - 1.58, 1.26, 1);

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
  if (what.tag === 'sling') {
    /*
     * THE KICK IS APPLIED AFTER THE STEP, not here. Changing a velocity
     * inside a contact callback fights the solver that is mid-way
     * through resolving that very contact, and the result is a ball
     * that sometimes shoots and sometimes sticks.
     */
    this.pending = this.pending || [];
    this.pending.push({ kind: 'sling', ball: ball, idx: what.idx });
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
    var e = p[i];
    if (e.kind === 'sling') {
      var s = this.table.sling[e.idx];
      /* Out and up, away from the sling face. */
      var imp = Vec2(s.side * 5.4, 7.2);
      e.ball.applyLinearImpulse(imp.mul(e.ball.getMass()), e.ball.getPosition(), true);
      this.events.push({ type: 'sling', idx: e.idx });
    }
  }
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
 * GAME STATE
 * ------------------------------------------------------------------ */
Pinball.prototype.newGame = function () {
  this.score = 0;
  this.ballNo = 1;
  this.ballsPerGame = 3;
  this.over = false;
  this.slingFlash = [0, 0];
  this.serve();
};

Pinball.prototype.add = function (n) { this.score += n; };

/*
 * THE PLUNGER IS CHARGED BY HOLDING, which is the whole skill shot.
 * A single-press launch removes the one decision a player gets to make
 * before the ball is in play, and every table since the fifties has
 * made that decision matter.
 */
Pinball.prototype.tick = function (dt) {
  if (this.ready) {
    if (this.plungerHeld) {
      this.plunger = Math.min(1, this.plunger + dt / 0.9);
    } else if (this.plunger > 0) {
      this.launch(this.plunger);
      this.plunger = 0;
    }
  }
  this.step(dt);

  var i;
  for (i = 0; i < this.slingFlash.length; i++) {
    if (this.slingFlash[i] > 0) this.slingFlash[i] -= dt;
  }

  /* Drain the event queue into score and feedback. */
  var ev = this.events; this.events = [];
  for (i = 0; i < ev.length; i++) {
    var e = ev[i];
    if (e.type === 'sling') { this.add(110); this.slingFlash[e.idx] = 0.09; }
    if (e.type === 'drain') this.onDrain();
  }
};

Pinball.prototype.onDrain = function () {
  if (this.balls.length > 0) return;      /* multiball: others still live */
  this.ballNo++;
  if (this.ballNo > this.ballsPerGame) { this.over = true; return; }
  this.plunger = 0;
  this.serve();
};

Pinball.T = T;
Pinball.MAT = MAT;
global.Pinball = Pinball;
global.PinballTable = Table;

})(typeof window !== 'undefined' ? window : globalThis);
