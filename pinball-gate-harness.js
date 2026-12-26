/*
 * pinball-gate-harness.js -- the shooter lane must be one-way.
 *
 * A ball that finds its way back down the shooter lane is the worst
 * state this table can be in: no ball in play, the game not over, and
 * on the deployed build the plunger did not even re-arm. It was
 * reported by a player as "the game gets stuck after a round or two,
 * requiring a refresh", and a bot logged sixty-nine re-entries in two
 * minutes.
 *
 * WHAT IT ASSERTS CHANGED WITH THE TABLE, and the change is worth
 * recording rather than hiding.
 *
 * The old shooter lane ran the full height of the cabinet and was
 * sealed by a one-way, so "a ball got back in" was a dead end and the
 * harness demanded zero. The new one is a short channel outside the
 * right lane that MERGES into it, so a ball that finds its way back
 * down simply arrives at the plunger -- which is an outhole return,
 * not a dead end, and the plunger re-arms for it.
 *
 * So the requirement is no longer "it can never happen". It is "if it
 * happens, the player can always plunge out of it". A harness that
 * kept demanding the old property would have failed a table that is
 * behaving correctly, and the temptation to just loosen the number
 * until it passes is exactly how a real check turns into a rubber
 * stamp.
 *
 * Two things this harness exists to stop me doing again:
 *
 *   - A HINGED FLAP. It is the obvious answer and it cannot work. A
 *     thin dynamic body gets none of the continuous-collision
 *     protection that keeps a bullet ball inside static walls, so 90%
 *     of falling balls passed straight through it. Every flap setting
 *     heavy enough to stop a fall was too heavy to let a launch out.
 *   - BELIEVING A SMALL SAMPLE. My first flap test passed 9 of 9 and I
 *     shipped it. It had only sampled slow falls, which is the one
 *     band a flap handles. Hence the grid below.
 *
 *   node pinball-gate-harness.js
 */
var R = __dirname + '/';
global.window = global;
global.planck = require(R + 'dist/planck-1.4.2.min.js');
require(R + 'pinball-engine.js');
var Vec2 = planck.Vec2, T = Pinball.T;

/* Drop a ball from just inside the top of the lane and see where it
   ends up. The ball is tracked BY IDENTITY: a drain re-serves into the
   lane, and counting that as a leak is a mistake I made once already. */
function drop(x, vy, vx, hz) {
  var g = new Pinball();
  g.newGame();
  g.ready = false;
  var b = g.balls[0];
  b.setPosition(Vec2(x, 8.15));
  b.setLinearVelocity(Vec2(vx, vy));
  for (var i = 0; i < hz * 3; i++) {
    g.tick(1 / hz);
    if (g.balls.indexOf(b) < 0) return 'out';       /* drained: fine */
    var p = b.getPosition();
    if (p.y < 0.60 && p.x > T.W - 0.44) return 'LEAK';
  }
  return 'out';
}

var XS = [T.W - 0.32, T.W - 0.20, T.W - 0.10];
var VY = [-6, -10, -16, -24, -34, -46];
var VX = [-3, 0, 3];
var fails = 0;

[240, 120, 60].forEach(function (hz) {
  var back = 0, tot = 0;
  XS.forEach(function (x) { VY.forEach(function (vy) { VX.forEach(function (vx) {
    tot++;
    if (drop(x, vy, vx, hz) === 'LEAK') back++;
  }); }); });
  console.log(hz + 'Hz  ' + back + '/' + tot + ' returned to the plunger');
});

/* The property that matters: a ball sitting in the channel is always
   plungeable. Put one there deliberately and prove it gets out. */
var g = new Pinball();
g.newGame();
g.ready = false;
var ball = g.balls[0];
ball.setPosition(Vec2(T.W - 0.20, 0.10));
ball.setLinearVelocity(Vec2(0, 0));
/*
 * Checked before stepping, because the AUTO-LAUNCHER fires a parked
 * ball on the very first tick -- which is correct behaviour and makes
 * the question meaningless if you step first. (The first version of
 * this check ran a full second and then wondered why the ball was at
 * the top of the table.)
 *
 * So the channel actually has two independent guarantees: the plunger
 * re-arms for a ball sitting in it, AND the auto-launcher fires one
 * that has been sitting too long. Both are asserted here.
 */
var armed = g.ballInLane();
g.tick(1 / 240);
var autoFired = Math.abs(ball.getLinearVelocity().y) > 10;
g.plungerHeld = true;
for (i = 0; i < 240; i++) g.tick(1 / 240);
g.plungerHeld = false;
var out = false;
for (i = 0; i < 240 * 5; i++) {
  g.tick(1 / 240);
  if (g.balls.indexOf(ball) < 0) break;
  if (ball.getPosition().x < T.W - 0.80) out = true;
}
console.log('a ball parked in the channel re-arms the plunger: ' + armed);
console.log('the auto-launcher also fires it:                  ' + autoFired);
console.log('and a plunge gets it out:                         ' + out);
if (!armed || !out || !autoFired) fails++;

/* And it still has to let every launch out, or the fix is worse. */
var ok = 0;
for (var k = 0; k <= 4; k++) {
  var g = new Pinball(); g.newGame();
  g.plungerHeld = true;
  for (var i = 0; i < k * 60 + 6; i++) g.tick(1 / 240);
  g.plungerHeld = false;
  var esc = false;
  for (i = 0; i < 240 * 5; i++) {
    g.tick(1 / 240);
    var b = g.balls[0];
    if (b && b.getPosition().x < T.W - 0.80) esc = true;
  }
  if (esc) ok++;
}
console.log('launches that reach the playfield: ' + ok + '/5');
if (ok < 5) fails++;

console.log(fails ? '\nFAIL' : '\nPASS -- a ball can always get out of the shooter channel');
process.exit(fails ? 1 : 0);
