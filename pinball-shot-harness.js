/*
 * pinball-shot-harness.js -- what can a player actually HIT?
 *
 * The design agent called this the most valuable harness still
 * missing, and it is right: it would have found the centre post in a
 * single run. That post sat in the Spire's shot line and made the
 * table's signature shot -- and with it the entire three-deck
 * structure -- impossible at every speed, and nothing caught it
 * because no instrument asked "where does a flipped ball go?"
 *
 * Bot games cannot answer that. A bot that flips when the ball is low
 * never AIMS, so it reports 0% of balls reaching the upper decks
 * whether the climb is impossible or merely difficult. That is a fact
 * about the bot.
 *
 * So this sweeps the real control variable. On a real table nobody
 * times a 29ms stroke; what a player actually controls is WHERE THE
 * BALL SITS ALONG THE BAT when the flip begins -- near the tip it
 * separates early and goes cross-table, near the base it stays in
 * contact and goes near-side. This places a ball at 16 positions
 * along each bat, fires, and records the first feature it reaches.
 *
 *   node pinball-shot-harness.js
 */
var R = __dirname + '/';
global.window = global;
global.planck = require(R + 'dist/planck-1.4.2.min.js');
require(R + 'pinball-engine.js');
require(R + 'pinball-entities.js');
var Vec2 = planck.Vec2, T = Pinball.T;

var POSITIONS = 16, DELAYS = [0, 0.04, 0.08, 0.12];

function shoot(side, frac, delay) {
  var g = new Pinball();
  g.newGame();
  g.ready = false;
  var fl = side < 0 ? g.flipL : g.flipR;
  var b = g.balls[0];

  /* Rest the ball on the bat at `frac` of its length, then let it
     settle so it is genuinely sitting there rather than dropped. */
  var piv = fl.body.getPosition(), a = fl.body.getAngle();
  b.setPosition(Vec2(piv.x + fl.reach * frac * Math.cos(a) - fl.reach * 0.02,
                     piv.y + fl.reach * frac * Math.sin(a) + 0.20));
  b.setLinearVelocity(Vec2(0, 0));
  var i;
  for (i = 0; i < Math.round(240 * (0.25 + delay)); i++) g.tick(1 / 240);
  if (g.balls.indexOf(b) < 0) return 'lost before the flip';

  var hit = null;
  var h = g.handle.bind(g);
  g.handle = function (e) {
    if (!hit && e.type !== 'drain' && e.type !== 'launch' && e.type !== 'autolaunch' &&
        e.type !== 'bullet' && e.type !== 'climb' && e.type !== 'fall') {
      hit = e.type + (e.id ? ':' + String(e.id).replace(/#\d+$/, '') : '');
    }
    h(e);
  };
  if (side < 0) g.pressLeft(true); else g.pressRight(true);
  /* Entering the Spire is not an EVENT until the saucer, so a shot
     that threads the mouth and stalls looks identical to one that
     never got near it. Watch the column directly. */
  var entered = false, peak = 0;
  for (i = 0; i < 240 * 4; i++) {
    g.tick(1 / 240);
    if (i === 30) { g.pressLeft(false); g.pressRight(false); }
    if (g.balls.indexOf(b) < 0) break;
    var p = b.getPosition();
    if (p.x > 2.80 && p.x < 3.20 && p.y > 4.80) { entered = true; if (p.y > peak) peak = p.y; }
    if (p.y > T.PITCH + 0.8) { hit = hit || 'THE CRYPT'; break; }
    if (hit) break;
  }
  if (!hit && entered) return 'into the Spire, stalled at ' + peak.toFixed(1);
  if (hit === 'scoop:spire') return 'THE SPIRE';
  return hit || 'nothing';
}

['left', 'right'].forEach(function (name) {
  var side = name === 'left' ? -1 : 1;
  var tally = {};
  console.log('\n' + name.toUpperCase() + ' FLIPPER -- first feature reached, by where the ball sat');
  for (var p = 0; p < POSITIONS; p++) {
    var frac = 0.18 + (p / (POSITIONS - 1)) * 0.78;
    var row = [];
    for (var d = 0; d < DELAYS.length; d++) {
      var r = shoot(side, frac, DELAYS[d]);
      row.push(r);
      tally[r] = (tally[r] || 0) + 1;
    }
    /* Print the most common outcome for this position. */
    var best = {}, top = row[0];
    row.forEach(function (x) { best[x] = (best[x] || 0) + 1; if (best[x] > (best[top] || 0)) top = x; });
    console.log('  ' + (frac * 100).toFixed(0).padStart(3) + '% along the bat  ->  ' + top);
  }
  console.log('  --- totals ---');
  Object.keys(tally).sort(function (a, b) { return tally[b] - tally[a]; })
    .forEach(function (k) { console.log('     ' + String(tally[k]).padStart(3) + '  ' + k); });
});
