/*
 * pinball-entities.js -- bullets and enemies for SARCOPHAGUS.
 *
 * Attaches to the Pinball prototype, so it loads AFTER pinball-engine.js
 * and before pinball-game.js. Kept out of the engine file because the
 * engine is about the table and this is about what lives on it.
 *
 * ------------------------------------------------------------------
 * BULLETS ARE NOT PHYSICS BODIES, AND THAT IS THE WHOLE DESIGN.
 * ------------------------------------------------------------------
 *
 * The obvious implementation is a small sensor fixture per bullet. It
 * is also the wrong one, for three reasons that each cost something
 * real:
 *
 *   SOLVER COST. Forty bodies appearing and vanishing several times a
 *   second is forty broadphase proxies churning, in a loop that is
 *   already stepping at 240Hz. Bullets do not need collision response,
 *   friction, restitution, mass or continuous collision. They need to
 *   know when they are near the ball.
 *
 *   ALLOCATION. createBody/destroyBody per bullet is garbage on a
 *   timer, and a GC pause in a 240Hz loop lands as a hitch at exactly
 *   the wrong moment.
 *
 *   RISK. Every single ball-trap on this table has come from geometry.
 *   Introducing forty transient fixtures into a world whose safety is
 *   proven by a harness that enumerates STATIC geometry would quietly
 *   invalidate that proof.
 *
 * So a bullet is eleven numbers in a pre-allocated record, moved by
 * hand, and tested against the ball with a distance check. Nothing is
 * allocated after init, nothing touches the solver, and the trap
 * harness stays true.
 *
 * ------------------------------------------------------------------
 * AND THEY CANNOT KILL YOU.
 * ------------------------------------------------------------------
 *
 * This is the rule that licenses having hundreds of them on screen. A
 * bullet scores, nudges the ball, and despawns. It cannot drain the
 * ball, cannot damage anything, cannot trap. The nudge is deliberately
 * bounded: enough to spoil an aimed shot, never enough to kill a ball
 * by itself. The test is that a bullet must not be able to push a ball
 * from a safe path into an outlane.
 */
(function (global) {
'use strict';

if (!global.Pinball) return;
var Pinball = global.Pinball;
var T = Pinball.T;
var pl = global.planck;
var Vec2 = pl.Vec2;

/* Desktop and mobile caps. Only the ACTIVE deck simulates bullets, so
   the whole budget is always available rather than divided by three. */
var CAP_DESKTOP = 40, CAP_MOBILE = 20;
var BULLET_TTL = 4.0;        /* nothing lives forever; a drifting bullet
                                quietly turns a 40-cap into 40 squatters */
var NUDGE_FRAC = 0.08;       /* of the ball's own speed */
/*
 * 0.95, not 1.2. The ceiling was set against an eighteen-second ball.
 * Sealing the flipper-heel pocket in the lower playfield more than
 * doubled that -- quiet ball life went 18.2s to 42.2s -- and a longer
 * ball spends more of itself where bullets can reach it, so the SAME
 * ceiling started costing 31% of a ball under the storm test against
 * a 25% budget. The budget is the honest number here; the ceiling is
 * the thing that was tuned to a board that no longer exists.
 */
var NUDGE_MAX  = 0.95;       /* u/s, hard ceiling per hit */

/*
 * AND A BUDGET, as a backstop rather than as a fix.
 *
 * Clamping a single nudge says nothing about a dense pattern landing
 * dozens of hits a second, so each ball carries a spend that decays:
 * over budget, further bullets still score and still feed the chain,
 * they simply stop pushing.
 *
 * Being straight about what this is worth: under the densest storm the
 * harness fires, the spend peaks around 0.73 against a budget of 1.5,
 * so IT DOES NOT CURRENTLY BIND. It is a rail for patterns denser than
 * anything yet designed, not a thing that is doing work today. The
 * measured cost of a continuous storm is 14% of ball life, which is
 * the intended trade -- a bullet is a scoring event with a positional
 * consequence -- and it comes from the per-hit clamp, not from here.
 */
var NUDGE_BUDGET = 1.5;      /* u/s of accumulated delta-v */
/* A boss weapon is heavy and bounces the ball back off itself. Of the
   speed that closes between the two, this much comes back; the rest is
   lost to the impact. */
var BOUNCE_E = 0.5;
/* The least a heavy hit sends the ball off at, per unit of weight. A ball
   that is already leaving faster than that keeps its speed. */
var BOUNCE_MIN = 2.5;
var NUDGE_DECAY  = 2.6;      /* budget recovered per second */

function isMobile() {
  return !!(global.navigator && /Mobi|Android|iPhone|iPad/i.test(global.navigator.userAgent || ''));
}

Pinball.prototype.initBullets = function (cap) {
  this.bulletCap = cap || (isMobile() ? CAP_MOBILE : CAP_DESKTOP);
  this.bullets = new Array(this.bulletCap);
  for (var i = 0; i < this.bulletCap; i++) {
    /* Allocated once, reused forever. `live` is the only thing that
       changes about a dead bullet. */
    this.bullets[i] = { live: false, x: 0, y: 0, vx: 0, vy: 0, r: 0.06, deck: 0,
                        t: 0, kind: 0, push: 1 };
  }
  this.bulletsLive = 0;
};

/*
 * Fire one. Returns false when the pool is full, and the CALLER is
 * expected not to care -- a pattern that silently drops its 41st
 * bullet looks identical to one that fired it, and is the only
 * behaviour that keeps the cap meaningful under a boss spray.
 */
/*
 * `push` is the bullet's weight against a ball's, 1 being the table's
 * ordinary bullet. Above 1 the bullet is a heavy object and BOUNCES the
 * ball rather than nudging it; see the note on THE BOUNCE below.
 */
Pinball.prototype.fireBullet = function (x, y, vx, vy, r, kind, push) {
  if (!this.bullets) this.initBullets();
  for (var i = 0; i < this.bulletCap; i++) {
    var b = this.bullets[i];
    if (b.live) continue;
    b.live = true; b.x = x; b.y = y; b.vx = vx; b.vy = vy;
    b.r = r || 0.06; b.t = 0; b.kind = kind || 0;
    b.push = push || 1;
    b.deck = Math.floor(y / T.DECK_H);
    this.bulletsLive++;
    return true;
  }
  return false;
};

/* Helpers for the patterns. Kept here so a boss is a table of numbers
   rather than a pile of trigonometry. */
Pinball.prototype.fireRadial = function (x, y, n, speed, r, phase) {
  for (var i = 0; i < n; i++) {
    var a = (phase || 0) + i * Math.PI * 2 / n;
    this.fireBullet(x, y, Math.cos(a) * speed, Math.sin(a) * speed, r);
  }
};

Pinball.prototype.fireArc = function (x, y, n, speed, r, aim, spread, kind, push) {
  for (var i = 0; i < n; i++) {
    var a = aim + (n === 1 ? 0 : (i / (n - 1) - 0.5) * spread);
    this.fireBullet(x, y, Math.cos(a) * speed, Math.sin(a) * speed, r, kind, push);
  }
};

/* An aimed shot leads nothing -- it fires at where the ball IS. Leading
   the ball is what turns a readable pattern into an unfair one. */
Pinball.prototype.fireAimed = function (x, y, speed, r) {
  var b = this.nearestBall(x, y);
  if (!b) return;
  var p = b.getPosition();
  var dx = p.x - x, dy = p.y - y, d = Math.hypot(dx, dy) || 1;
  this.fireBullet(x, y, dx / d * speed, dy / d * speed, r);
};

Pinball.prototype.nearestBall = function (x, y) {
  var best = null, bd = Infinity;
  for (var i = 0; i < this.balls.length; i++) {
    var p = this.balls[i].getPosition();
    var d = (p.x - x) * (p.x - x) + (p.y - y) * (p.y - y);
    if (d < bd) { bd = d; best = this.balls[i]; }
  }
  return best;
};

/*
 * The whole bullet simulation. Called once per tick from the engine
 * loop, NOT per physics substep -- bullets do not need 240Hz and
 * running them there would be the one thing that makes them expensive.
 */
Pinball.prototype.stepBullets = function (dt) {
  var R = T.BALL_R, k;
  /* The budget recovers whether or not anything is being shot at. */
  for (k = 0; k < this.balls.length; k++) {
    var bl = this.balls[k];
    if (bl._nudge) bl._nudge = Math.max(0, bl._nudge - NUDGE_DECAY * dt);
  }
  /* Where every ball was when this last looked, which is what the
     sweep above measures from. Kept even when nothing is in the air,
     or the first bullet of a volley sweeps from a stale position. */
  for (k = 0; k < this.balls.length; k++) {
    var bk = this.balls[k], bp = bk.getPosition();
    bk._bx0 = (bk._bx === undefined) ? bp.x : bk._bx;
    bk._by0 = (bk._by === undefined) ? bp.y : bk._by;
    bk._bx = bp.x; bk._by = bp.y;
  }
  if (!this.bullets || !this.bulletsLive) return;
  for (var i = 0; i < this.bulletCap; i++) {
    var b = this.bullets[i];
    if (!b.live) continue;

    b.x += b.vx * dt;
    b.y += b.vy * dt;
    b.t += dt;

    /* Expire: age, leaving the table, or crossing a deck boundary.
       Bullets do not cross decks -- a bullet whose source the player
       cannot see is unreadable, and the deck boundary is the most
       important line on a stacked table. Nothing should blur it. */
    if (b.t > BULLET_TTL ||
        b.x < -0.4 || b.x > T.W + 0.4 || b.y < -0.4 || b.y > T.H + 0.4 ||
        Math.floor(b.y / T.DECK_H) !== b.deck) {
      b.live = false; this.bulletsLive--;
      continue;
    }

    for (var j = 0; j < this.balls.length; j++) {
      var ball = this.balls[j];
      var p = ball.getPosition();
      var rr = R + b.r;
      /*
       * SWEPT, BECAUSE A SAMPLED TEST MISSES THE FAST ONES.
       *
       * "I'm still not sure that the flying 3 shots actually effect the
       * ball if hit. It seems to just passthrough as visual noise."
       * They did pass through, and the arithmetic says how often: this
       * ran once a DISPLAY frame while the physics runs at 240Hz, so a
       * ball at 20 u/s moves 0.33 between two tests against a contact
       * radius of 0.275. Anything quick enough to be worth dodging was
       * quick enough to be missed, and a slow frame made it worse.
       *
       * So both paths across the frame are swept against each other --
       * the ball from where it was last sampled to where it is, the
       * bullet from where it was before it moved. The ball's own
       * sampled position is kept rather than reconstructed from its
       * velocity, because a ball that bounced mid-frame did not travel
       * in the straight line its velocity claims.
       */
      var ax0 = (ball._bx0 === undefined) ? p.x : ball._bx0;
      var ay0 = (ball._by0 === undefined) ? p.y : ball._by0;
      var bx0 = b.x - b.vx * dt, by0 = b.y - b.vy * dt;
      var dx = ax0 - bx0, dy = ay0 - by0;
      var rx = (p.x - ax0) - (b.x - bx0), ry = (p.y - ay0) - (b.y - by0);
      var qa = rx * rx + ry * ry;
      var qb = 2 * (dx * rx + dy * ry);
      var qc = dx * dx + dy * dy - rr * rr;
      var touched = (qc <= 0);
      if (!touched && qa > 1e-12) {
        var disc = qb * qb - 4 * qa * qc;
        if (disc >= 0) {
          var sq = Math.sqrt(disc);
          var t1 = (-qb - sq) / (2 * qa), t2 = (-qb + sq) / (2 * qa);
          touched = (t1 >= 0 && t1 <= 1) || (t2 >= 0 && t2 <= 1)
                 || (t1 < 0 && t2 > 1);
        }
      }
      if (!touched) continue;

      /*
       * THE NUDGE. An ordinary bullet adds a fraction of the ball's own
       * speed, clamped, so no accumulation of them can ever add up to a
       * drain.
       *
       * THE BOUNCE. A boss's weapon is a heavy object, and the ball
       * reflects off it: the speed that closes between the two comes back
       * as a push away from the impact. Only a closing pair is touched,
       * so a ball already moving away is left alone, and the budget does
       * not apply because the rebound is bounded by how fast the weapon
       * was coming in.
       */
      var v = ball.getLinearVelocity();
      var w = b.push || 1;
      if (w > 1) {
        var nx = p.x - b.x, ny = p.y - b.y, nl = Math.hypot(nx, ny) || 1;
        nx /= nl; ny /= nl;
        var vn = v.x * nx + v.y * ny;
        var closing = (b.vx - v.x) * nx + (b.vy - v.y) * ny;
        var out = vn + (1 + BOUNCE_E) * Math.max(closing, 0) * w / (1 + w);
        out = Math.max(out, BOUNCE_MIN * w);
        var dv = out - vn;
        ball.setLinearVelocity(Vec2(v.x + nx * dv, v.y + ny * dv));
      } else {
        var spent = ball._nudge || 0;
        var budget = this.nudgeBudget || NUDGE_BUDGET;
        if (spent < budget) {
          var sp = Math.hypot(v.x, v.y);
          var want = sp * NUDGE_FRAC;
          var mag = Math.min(want, NUDGE_MAX, budget - spent);
          var d = Math.hypot(b.vx, b.vy) || 1;
          ball.setLinearVelocity(Vec2(v.x + b.vx / d * mag, v.y + b.vy / d * mag));
          ball._nudge = spent + mag;
        }
      }

      this.events.push({ type: 'bullet', kind: b.kind });
      b.live = false; this.bulletsLive--;
      break;
    }
  }
};

Pinball.prototype.clearBullets = function (deck) {
  if (!this.bullets) return 0;
  var n = 0;
  for (var i = 0; i < this.bulletCap; i++) {
    var b = this.bullets[i];
    if (!b.live) continue;
    if (deck !== undefined && b.deck !== deck) continue;
    b.live = false; this.bulletsLive--; n++;
  }
  return n;
};

})(typeof window !== 'undefined' ? window : globalThis);
