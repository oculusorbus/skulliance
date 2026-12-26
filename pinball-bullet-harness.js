/*
 * pinball-bullet-harness.js -- the bullet layer must be cheap, bounded,
 * and incapable of killing you.
 *
 * Three claims are made in pinball-entities.js and all three are the
 * sort that are true until they quietly are not:
 *
 *   NOTHING IS ALLOCATED after init. A pool that secretly grows is a
 *   GC pause in a 240Hz loop.
 *   A BULLET CANNOT DRAIN THE BALL. The nudge is bounded so that no
 *   accumulation of hits can push a ball from a safe path to a drain.
 *   THE CAP HOLDS under a boss spray, and bullets actually expire.
 *
 *   node pinball-bullet-harness.js
 */
var R = __dirname + '/';
global.window = global;
global.planck = require(R + 'dist/planck-1.4.2.min.js');
require(R + 'pinball-engine.js');
require(R + 'pinball-entities.js');
var Vec2 = planck.Vec2, T = Pinball.T;
var fails = 0;
function ok(cond, label, detail) {
  if (!cond) fails++;
  console.log((cond ? '  ok   ' : '  FAIL ') + label + (detail ? '   ' + detail : ''));
}

console.log('CRYPT RAIDER -- bullet layer\n');

/* --- the cap holds, and over-firing is silently dropped --- */
var g = new Pinball(); g.newGame(); g.initBullets(40);
for (var i = 0; i < 500; i++) g.fireBullet(2.3, 5.0, 1, -1, 0.06);
ok(g.bulletsLive === 40, 'cap holds under a 500-bullet spray', 'live=' + g.bulletsLive);

/* --- the pool never grows --- */
var before = g.bullets.length;
for (i = 0; i < 2000; i++) { g.stepBullets(1 / 60); g.fireBullet(2.3, 5.0, 2, -2, 0.06); }
ok(g.bullets.length === before, 'pool array never grows', before + ' -> ' + g.bullets.length);

/* --- bullets expire rather than squatting --- */
var g2 = new Pinball(); g2.newGame(); g2.initBullets(40);
for (i = 0; i < 40; i++) g2.fireBullet(2.3, 5.0, 0.001, 0, 0.06);   /* nearly still */
for (i = 0; i < 60 * 6; i++) g2.stepBullets(1 / 60);
ok(g2.bulletsLive === 0, 'a nearly-stationary bullet still expires', 'live=' + g2.bulletsLive);

/* --- THE ONE THAT MATTERS: does the bullet layer shorten a ball? ---
   The first version of this check fired at a ball launched straight up
   the centre, and read 4 of 24 drained against a control of 0. That
   looked damning and was meaningless: a ball going straight up the
   middle comes straight back DOWN the middle, into the centre drain
   gap, and survives only while it stays perfectly centred. It is the
   least safe path on the table, not a safe one, so any perturbation
   at all killed it and the test was measuring its own setup.

   The honest question is whether bullets shorten a REAL ball. So: bot
   games, identical seeds, with and without a continuous storm. */
/*
 * AND IT HAS TO BE AVERAGED, AND THE BOT HAS TO FLIP.
 *
 * Two faults, and together they made this check report noise with a
 * straight face. It ran ONE game per condition, so the whole test
 * rested on a single ball; and the flip gate was `p.x < T.LANE_X`,
 * which only presses a flipper while the ball is INSIDE the shooter
 * lane, where there are no flippers. The bot had never flipped.
 *
 * Swept across budgets 1.5 / 1.1 / 0.9 it returned 9%, 100% and
 * -103% -- a measurement that moves 200 points on a small change to
 * the thing it is measuring is not measuring it. See the note in
 * balance-models-need-many-seeds: one seed and one total hid a
 * tuning that was wrong at both ends.
 */
function botLife(storm) {
  var all = [];
  for (var g = 0; g < 8; g++) all.push(oneLife(storm, g));
  all.sort(function (a, b) { return a - b; });
  return all[all.length >> 1];          /* median, not mean */
}
function oneLife(storm, seed) {
  var lives = [], G = new Pinball();
  G.newGame(); G.initBullets(40);
  var start = 0, n = G.balls.length;
  for (var i = 0; i < 240 * 150 && !G.over; i++) {
    if (G.ready || G.ballInLane()) G.plungerHeld = (G.plunger < 0.85);
    else G.plungerHeld = false;
    for (var j = 0; j < G.balls.length; j++) {
      var bl = G.balls[j], p = bl.getPosition(), v = bl.getLinearVelocity();
      var bd = Math.max(0, Math.min(T.DECKS - 1, Math.floor(p.y / T.PITCH)));
      /* deck-local, outside the shooter lane, and it misses one
         approach in six so a miss can still cost something */
      if (p.y - bd * T.PITCH < 1.9 && v.y < 0 && p.x > T.LANE_X &&
          ((i + seed * 97) % 6) !== 0) {
        if (p.x < T.W / 2) G.flipL.press(true); else G.flipR.press(true);
      }
    }
    if (storm && i % 10 === 0 && G.balls.length) {
      var q = G.balls[0].getPosition();
      G.fireRadial(q.x + 1.1, q.y + 0.8, 10, 10, 0.06, i * 0.07 + seed);
    }
    G.tick(1 / 240);
    G.flipL.press(false); G.flipR.press(false);
    if (G.balls.length < n) { lives.push((i - start) / 240); start = i; }
    n = G.balls.length;
  }
  var sum = 0;
  for (i = 0; i < lives.length; i++) sum += lives[i];
  return lives.length ? sum / lives.length : 0;
}
var quiet = botLife(false), loud = botLife(true);
var drop = quiet ? (quiet - loud) / quiet : 0;
ok(drop < 0.25, 'a continuous bullet storm costs under 25% of ball life',
   'quiet ' + quiet.toFixed(1) + 's vs storm ' + loud.toFixed(1) + 's  (' +
   (drop * 100).toFixed(0) + '% shorter)');

/* --- the nudge is bounded --- */
var G3 = new Pinball(); G3.newGame(); G3.ready = false; G3.initBullets(40);
var bb = G3.balls[0];
bb.setPosition(Vec2(2.3, 6.0)); bb.setLinearVelocity(Vec2(0, 30));
var v0 = bb.getLinearVelocity(); var worst = 0;
for (i = 0; i < 400; i++) {
  var pp = bb.getPosition();
  G3.fireBullet(pp.x + 0.2, pp.y, -40, 0, 0.06);
  var vA = bb.getLinearVelocity(); var ax = vA.x, ay = vA.y;
  G3.stepBullets(1 / 240);
  var vB = bb.getLinearVelocity();
  var d = Math.hypot(vB.x - ax, vB.y - ay);
  if (d > worst) worst = d;
}
ok(worst <= 1.21, 'single-hit velocity change stays under the 1.2 u/s clamp',
   'worst=' + worst.toFixed(3));

/* --- bullets do not cross decks --- */
var G4 = new Pinball(); G4.newGame(); G4.initBullets(40);
G4.fireBullet(2.3, T.DECK_H * 0.5, 0, -60, 0.06);   /* aimed at the floor */
for (i = 0; i < 240; i++) G4.stepBullets(1 / 240);
ok(G4.bulletsLive === 0, 'a bullet leaving its deck despawns', 'live=' + G4.bulletsLive);

console.log('\n' + (fails ? 'FAIL -- ' + fails + ' check(s)' : 'PASS -- the bullet layer is bounded and harmless'));
process.exit(fails ? 1 : 0);
