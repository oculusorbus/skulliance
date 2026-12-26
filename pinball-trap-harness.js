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
 * the whole playfield, with the flippers held DOWN so nothing is
 * rescued by luck, and asks one question: did it reach the drain?
 * Anything that did not is a trap, and the table is not shippable while
 * one exists, because a trapped ball is a dead game.
 *
 *   node pinball-trap-harness.js
 *   node pinball-trap-harness.js 0.22      (finer grid, slower)
 */
global.window = global;
global.planck = require('./dist/planck-1.4.2.min.js');
require('./pinball-engine.js');
var Vec2 = planck.Vec2;

var STEP    = parseFloat(process.argv[2]) || 0.34;
var SECONDS = 14;         /* long enough for a slow roll down the table */
var SETTLE  = 3.0;        /* speed under which we call it parked */

var traps = [], tested = 0, drained = 0;

for (var y = 0.6; y <= 10.2; y += STEP) {
  for (var x = 0.25; x <= 5.0; x += STEP) {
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

    tested++;
    var gone = false, slow = 0, last = null;
    for (var i = 0; i < 240 * SECONDS; i++) {
      g.flipL.press(false); g.flipR.press(false);
      g.tick(1 / 240);
      if (!g.balls.length || g.balls[0] !== b) { gone = true; break; }
      var p = b.getPosition(), v = b.getLinearVelocity();
      if (Math.hypot(v.x, v.y) < SETTLE) slow++; else slow = 0;
      last = p;
    }
    if (gone) { drained++; continue; }
    /* Still on the table after SECONDS and barely moving: trapped. */
    if (slow > 240 * 2.5 && last) {
      traps.push({ from: [x, y], at: [+last.x.toFixed(2), +last.y.toFixed(2)] });
    }
  }
}

/* Cluster the resting points, because one trap catches many starts. */
var seen = [];
traps.forEach(function (t) {
  for (var i = 0; i < seen.length; i++) {
    if (Math.hypot(seen[i].at[0] - t.at[0], seen[i].at[1] - t.at[1]) < 0.45) {
      seen[i].n++; return;
    }
  }
  seen.push({ at: t.at, n: 1 });
});

console.log('tested ' + tested + ' start points, ' + drained + ' drained, ' +
            traps.length + ' trapped');
if (!seen.length) {
  console.log('PASS -- no ball-trapping geometry found');
  process.exit(0);
}
console.log('FAIL -- ' + seen.length + ' distinct trap(s):');
seen.sort(function (a, b) { return b.n - a.n; }).forEach(function (s) {
  console.log('  (' + s.at[0] + ', ' + s.at[1] + ')  catches ' + s.n + ' start point(s)');
});
process.exit(1);
