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
    if (p.y < 3.0 && p.x > T.LANE_X + 0.05) return 'LEAK';
  }
  return 'out';
}

var XS = [4.70, 4.80, 4.88, 4.96];
var VY = [-6, -10, -16, -24, -34, -46];
var VX = [-3, 0, 3];
var bad = [], fails = 0;

[240, 120, 60].forEach(function (hz) {
  var leak = 0, tot = 0;
  XS.forEach(function (x) { VY.forEach(function (vy) { VX.forEach(function (vx) {
    tot++;
    if (drop(x, vy, vx, hz) === 'LEAK') { leak++; if (hz === 240) bad.push(x + '/' + vy + '/' + vx); }
  }); }); });
  console.log(hz + 'Hz  ' + leak + '/' + tot + ' fell back into the lane');
  if (leak) fails++;
});
if (bad.length) console.log('  leaking cases (x/vy/vx): ' + bad.join('  '));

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
    if (b && b.getPosition().x < T.LANE_X - 0.2) esc = true;
  }
  if (esc) ok++;
}
console.log('launches that reach the playfield: ' + ok + '/5');
if (ok < 5) fails++;

console.log(fails ? '\nFAIL' : '\nPASS -- the lane is one-way');
process.exit(fails ? 1 : 0);
