/*
 * pinball-trap-harness.js -- find every place on the table where a ball
 * can get stuck.
 *
 * WHY THIS EXISTS. Three separate wedges have now been found by
 * accident: one in the shooter lane, one beside the left flipper that a
 * player hit in a real game and had to reload the page to escape, and
 * one in a 0.234-wide channel between a standup and an orbit rail --
 * narrower than the 0.27 ball that has to fit through it. Every one of
 * them was invisible in the source and obvious the moment a ball was
 * actually put there.
 *
 * So this stops guessing. It drops a ball from a grid of points across
 * the whole playfield and asks one question: did it reach the drain?
 * Anything that did not is a trap, and the table is not shippable while
 * one exists, because a trapped ball is a dead game.
 *
 * TWO THINGS THIS HARNESS LEARNED THE HARD WAY, both of which were
 * reading 100% PASS while a real trap sat on the table:
 *
 *   - IT MUST TEST THE FLIPPERS RAISED. The first version held them
 *     down, on the reasoning that nothing should be rescued by luck.
 *     That hid the worst trap on the table: with a bat RAISED, the ball
 *     wedges between its top face and the inlane guide's end vertex and
 *     the motor's torque holds it crushed there forever. Flippers down:
 *     0 traps in 3397. Flippers up: 805. The harness was not wrong
 *     about its own regime; its regime was half the game.
 *
 *   - IT MUST GIVE THE BALL VELOCITY. A ball released from rest falls
 *     straight down and finds only the pockets directly beneath it.
 *     Real balls arrive travelling, and arrive into the narrow gaps
 *     that a vertical drop sails past.
 *
 *   node pinball-trap-harness.js
 *   node pinball-trap-harness.js 0.22      (finer grid, slower)
 */
global.window = global;
global.planck = require('./dist/planck-1.4.2.min.js');
require('./pinball-engine.js');
var Vec2 = planck.Vec2, T = Pinball.T;
require(__dirname + '/pinball-entities.js');

var STEP    = parseFloat(process.argv[2]) || 0.40;
var SECONDS = 12;         /* long enough for a slow roll down the table */
var SETTLE  = 3.0;        /* speed under which we call it parked */

/* Arrival vectors. A ball at rest only ever finds the pockets directly
   under it; a real one arrives travelling. */
var VEL = [[0, 0], [0, -9], [-6, -5], [6, -5], [-9, 0], [9, 0]];
/* Flipper states. 'up' is not a rescue, it is the state the player is
   in half the time, and it is where the worst trap lived. */
var FLIP = [false, true];

var traps = [], tested = 0, drained = 0;

var TOP = Pinball.T.H - 0.45;      /* the whole stack, not one deck */
for (var y = 0.6; y <= TOP; y += STEP) {
  for (var x = 0.25; x <= 5.0; x += STEP) {
    for (var vi = 0; vi < VEL.length; vi++) {
      for (var fi = 0; fi < FLIP.length; fi++) {
        var held = FLIP[fi];
        var g = new Pinball();
        g.newGame();
        g.ready = false;                       /* no plunger rescue */
        var b = g.balls[0];
        if (!b) continue;

        /* A ball placed inside solid geometry is not a trap, it is a
           meaningless start, so skip anything that begins overlapping. */
        b.setPosition(Vec2(x, y));
        b.setLinearVelocity(Vec2(0, 0));
        g.step(1 / 240);
        var moved = b.getPosition();
        if (Math.abs(moved.x - x) > 0.06 || Math.abs(moved.y - y) > 0.06) continue;
        b.setPosition(Vec2(x, y));
        b.setLinearVelocity(Vec2(VEL[vi][0], VEL[vi][1]));

        tested++;
        var gone = false, slow = 0, last = null;
        /*
         * HELD, THEN RELEASED.
         *
         * A ball resting between two raised flippers is a CRADLE, not
         * a trap -- it is the single most basic skill in pinball and
         * the player gets out of it by letting go. Holding the bats up
         * for the whole run reported 92 cradles as traps, which is the
         * harness testing a situation no player is ever in.
         *
         * So the flippers are held for the first 60% and released for
         * the rest. Trapped now means trapped even once the player
         * stops holding, which is the only definition that matters.
         */
        var release = 240 * SECONDS * 0.6;
        for (var i = 0; i < 240 * SECONDS; i++) {
          var hold = held && i < release;
          g.flipL.press(hold); g.flipR.press(hold);
          g.tick(1 / 240);
          if (g.balls.indexOf(b) < 0) { gone = true; break; }
          var p = b.getPosition(), v = b.getLinearVelocity();
          if (Math.hypot(v.x, v.y) < SETTLE) slow++; else slow = 0;
          last = p;
        }
        if (gone) { drained++; continue; }
        /* Still on the table after SECONDS and barely moving: trapped. */
        if (slow > 240 * 2.5 && last) {
          traps.push({ at: [+last.x.toFixed(2), +last.y.toFixed(2)], up: held });
        }
      }
    }
  }
}

/* Cluster the resting points, because one trap catches many starts. */
var seen = [];
traps.forEach(function (t) {
  for (var i = 0; i < seen.length; i++) {
    if (Math.hypot(seen[i].at[0] - t.at[0], seen[i].at[1] - t.at[1]) < 0.45) {
      seen[i].n++; if (t.up) seen[i].up++; return;
    }
  }
  seen.push({ at: t.at, n: 1, up: t.up ? 1 : 0 });
});

/*
 * A POCKET A BALL CANNOT REACH IS NOT A TRAP.
 *
 * This harness seeds a grid, which is what makes it good -- it finds
 * pockets nobody thought to look for. It also means it reports
 * pockets that are SEALED: the gap between two decks contains the
 * fall chutes, and the chutes are closed tubes, so the space either
 * side of them has no opening at all. 430 starts were parked in there
 * and every one had been placed there by this script.
 *
 * So each distinct resting point is now asked a second question, by a
 * different instrument: across fourteen full bot games, does a ball
 * in actual play ever get within half a unit of it? If it never does,
 * the pocket is reported and explained but does not fail the run.
 *
 * This is the one place a harness is allowed to forgive something,
 * and only because the forgiveness is itself measured.
 */
var REACH = [];
(function () {
  for (var gi = 0; gi < 14; gi++) {
    var g = new Pinball(); g.newGame();
    for (var st = 0; st < 240 * 150 && !g.over; st++) {
      if (g.ready || g.ballInLane()) g.plungerHeld = (g.plunger < 0.85);
      else g.plungerHeld = false;
      for (var bi = 0; bi < g.balls.length; bi++) {
        var bb = g.balls[bi], pp = bb.getPosition(), vv = bb.getLinearVelocity();
        var dd = Math.max(0, Math.min(T.DECKS - 1, Math.floor(pp.y / T.PITCH)));
        if (pp.y - dd * T.PITCH < 1.75 && vv.y < 0 && pp.x > T.LANE_X) {
          if (pp.x < T.W / 2) g.flipL.press(true); else g.flipR.press(true);
        }
        if ((st & 7) === 0) REACH.push([pp.x, pp.y]);
      }
      g.tick(1 / 240);
      g.flipL.press(false); g.flipR.press(false);
    }
  }
})();
/*
 * REACHABILITY IS A REGION QUESTION, NOT A DISTANCE ONE.
 *
 * The first version asked whether a ball in play ever came within
 * half a unit of the resting point, and it got the two sides of the
 * table different answers for the same geometry: (1.76, 7.5) sealed
 * and its exact mirror (4.24, 7.5) reachable. Both sit on the OUTSIDE
 * of the dome. What differed was traffic on the orbit lane, which
 * runs INSIDE the dome at the same x and about 0.4 below -- close
 * enough to pass a distance test while being on the other side of a
 * solid wall.
 *
 * The dome is the divider, so the dome is the test. A point above it
 * can only be reached by something else above it.
 */
function aboveDome(x, ly) {
  var u = (x - T.W / 2) / (T.W / 2);
  if (u <= -1 || u >= 1) return false;
  return ly > 5.80 + 1.70 * Math.sqrt(1 - u * u) + 0.08;
}
function reachable(at) {
  var d = Math.max(0, Math.min(T.DECKS - 1, Math.floor(at[1] / T.PITCH)));
  var ly = at[1] - d * T.PITCH;
  var outside = aboveDome(at[0], ly);
  for (var i = 0; i < REACH.length; i++) {
    var rd = Math.max(0, Math.min(T.DECKS - 1, Math.floor(REACH[i][1] / T.PITCH)));
    var rly = REACH[i][1] - rd * T.PITCH;
    /* a sample only counts if it is on the same side of the dome */
    if (aboveDome(REACH[i][0], rly) !== outside) continue;
    if (Math.hypot(REACH[i][0] - at[0], REACH[i][1] - at[1]) < 0.50) return true;
  }
  return false;
}
var sealed = [];
seen = seen.filter(function (s) {
  if (reachable(s.at)) return true;
  sealed.push(s); return false;
});

console.log('tested ' + tested + ' launches, ' + drained + ' drained, ' +
            traps.length + ' trapped');
if (sealed.length) {
  console.log('  ' + sealed.length + ' resting point(s) are in SEALED space -- a ball in');
  console.log('  play never came within 0.50 of any of them across 14 games:');
  sealed.sort(function (a, b) { return b.n - a.n; }).forEach(function (s) {
    console.log('    (' + s.at[0] + ', ' + s.at[1] + ')  ' + s.n + ' seeded start(s)');
  });
}
if (!seen.length) {
  console.log('PASS -- no ball-trapping geometry found');
  process.exit(0);
}
console.log('FAIL -- ' + seen.length + ' distinct trap(s):');
seen.sort(function (a, b) { return b.n - a.n; }).forEach(function (s) {
  console.log('  (' + s.at[0] + ', ' + s.at[1] + ')  catches ' + s.n +
              ' start(s), ' + s.up + ' of them with a flipper raised');
});
process.exit(1);
