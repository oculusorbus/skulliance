/*
 * pinball-shot-harness.js -- THE FAN MAP. What can a player hit, and
 * at what angle does he have to hit it?
 *
 * This started as a tally: fire 64 shots, count where they landed.
 * That instrument found the centre post, which earned it, and then it
 * cost two iterations, which it did not -- because a COUNT cannot tell
 * "the target is small" from "the target is blocked" from "nothing in
 * the fan points at it". Those three need three different fixes and
 * they all read as the same low number.
 *
 * So the unit is no longer the shot, it is the ANGLE. Every shot is
 * binned by the direction the ball actually left the bat, and the map
 * prints the first feature reached per bin across the whole sweep. A
 * bin reading "nothing" is a hole in the table. A run of bins longer
 * than about 8 degrees reading the same feature is a shot nobody
 * needs. Both are visible at a glance and neither is visible in a
 * tally.
 *
 * What a player actually controls is WHERE THE BALL SITS ALONG THE BAT
 * when the flip begins -- near the tip it separates early and goes
 * cross-table, near the base it stays in contact and goes near-side --
 * so that is still the swept variable. The angle is the consequence,
 * and the consequence is what the table answers.
 *
 *   node pinball-shot-harness.js
 */
var R = __dirname + '/';
global.window = global;
global.planck = require(R + 'dist/planck-1.4.2.min.js');
require(R + 'pinball-engine.js');
require(R + 'pinball-entities.js');
var Vec2 = planck.Vec2, T = Pinball.T;

var POSITIONS = 22, DELAYS = [0, 0.04, 0.08, 0.12];
var BIN = 2;                                  /* degrees per bin */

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
  if (g.balls.indexOf(b) < 0) return null;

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

  /*
   * THE EXIT ANGLE is read at the frame the ball is moving fastest in
   * the first tenth of a second after the stroke begins. That is the
   * moment of separation: before it the bat is still accelerating the
   * ball, after it the ball is only losing energy to the lane. Reading
   * it at a fixed time instead gets the wrong frame for a ball resting
   * near the base, which stays in contact nearly twice as long.
   */
  var best = 0, ang = null, entered = false, peak = 0;
  for (i = 0; i < 240 * 4; i++) {
    g.tick(1 / 240);
    if (i === 30) { g.pressLeft(false); g.pressRight(false); }
    if (g.balls.indexOf(b) < 0) break;
    var v = b.getLinearVelocity(), sp = Math.sqrt(v.x * v.x + v.y * v.y);
    if (i < 24 && sp > best) { best = sp; ang = Math.atan2(v.y, v.x) * 180 / Math.PI; }
    var p = b.getPosition();
    if (p.x > 2.80 && p.x < 3.20 && p.y > 4.80) { entered = true; if (p.y > peak) peak = p.y; }
    if (p.y > T.PITCH + 0.8) { hit = hit || 'THE CRYPT'; break; }
    if (hit) break;
  }
  if (ang === null || best < 3) return null;        /* never really struck */
  if (!hit && entered) hit = 'the column, stalled at ' + peak.toFixed(1);
  if (hit === 'scoop:mouth') hit = 'THE MOUTH';
  if (hit === 'scoop:spire') hit = 'THE SPIRE';
  return { ang: ang, speed: best, hit: hit || 'nothing' };
}

/* The target allocation this is read against. A centre shot wants the
   middle of the fan; a flipper's own slingshot owns the near limit and
   that is correct -- the sling IS the near edge of the fan on every
   real table, which is why nobody shoots there. */
function expect(side, a) {
  var off = side < 0 ? 180 - a : a;             /* degrees from the near side */
  if (off < 65) return 'cross-table orbit';
  if (off < 82) return 'the far shoulder / drops';
  if (off < 96) return 'THE MOUTH';
  if (off < 108) return 'the near shoulder';
  return 'its own sling -- dead by design';
}

var holes = 0, flats = 0;

['left', 'right'].forEach(function (name) {
  var side = name === 'left' ? -1 : 1;
  var bins = {}, tally = {}, n = 0;
  for (var p = 0; p < POSITIONS; p++) {
    var frac = 0.18 + (p / (POSITIONS - 1)) * 0.78;
    for (var d = 0; d < DELAYS.length; d++) {
      var r = shoot(side, frac, DELAYS[d]);
      if (!r) continue;
      n++;
      tally[r.hit] = (tally[r.hit] || 0) + 1;
      var k = Math.floor(r.ang / BIN) * BIN;
      (bins[k] = bins[k] || []).push(r);
    }
  }

  console.log('\n' + name.toUpperCase() + ' FLIPPER -- the fan, ' + BIN +
              ' degrees per bin, ' + n + ' shots');
  console.log('   angle    n   speed   first feature reached            wanted');
  var keys = Object.keys(bins).map(Number).sort(function (a, b) { return a - b; });
  var runFeat = null, runLen = 0;
  for (var i = 0; i < keys.length; i++) {
    var k = keys[i], row = bins[k];
    var c = {}, top = row[0].hit, sp = 0;
    row.forEach(function (x) {
      c[x.hit] = (c[x.hit] || 0) + 1;
      if (c[x.hit] > (c[top] || 0)) top = x.hit;
      sp += x.speed;
    });
    var want = expect(side, k + BIN / 2);
    var flag = '';
    if (top === 'nothing') { flag = '  <-- HOLE'; holes++; }
    if (top === runFeat) { runLen += BIN; } else { runFeat = top; runLen = BIN; }
    if (runLen > 8 && top !== 'nothing') flag = '  <-- ' + runLen + ' deg of the same shot';
    console.log('  ' + String(k).padStart(4) + '..' + String(k + BIN).padStart(4) +
                String(row.length).padStart(4) +
                (sp / row.length).toFixed(0).padStart(7) + '   ' +
                top.padEnd(32) + want + flag);
  }
  console.log('  --- totals ---');
  Object.keys(tally).sort(function (a, b) { return tally[b] - tally[a]; })
    .forEach(function (k) { console.log('     ' + String(tally[k]).padStart(3) + '  ' + k); });
});

console.log('\n' + (holes ? holes + ' angle bin(s) reach nothing at all' :
                            'every angle in both fans reaches something'));
