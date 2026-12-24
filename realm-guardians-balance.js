// Headless model of the Realm Guardians combat loop, so balance is CHECKED
// rather than guessed at. Mirrors guardians.php's numbers exactly.
function mulberry32(a){return function(){a|=0;a=a+0x6D2B79F5|0;var t=Math.imul(a^a>>>15,1|a);t=t+Math.imul(t^t>>>7,61|t)^t;return((t^t>>>14)>>>0)/4294967296;};}

/*
 * THE FOUR NUMBERS THAT SET HOW LONG A WAVE TAKES, READ OUT OF THE PAGE.
 *
 * Not restated here. A model whose constants are typed in by hand agrees
 * with the game exactly once -- on the day it is written -- and quietly
 * stops being evidence after that. These are parsed from guardians.php,
 * so if somebody retunes the game and not this file, the numbers below
 * follow them; and if a constant is renamed or deleted, this throws
 * rather than reporting on a game that no longer exists.
 */
var fs = require('fs'), path = require('path');
var PAGE = fs.readFileSync(path.join(__dirname, 'guardians.php'), 'utf8');
function shipped(name) {
  var m = new RegExp('var ' + name + '\\s*=\\s*([0-9.]+)\\s*;').exec(PAGE);
  if (!m) throw new Error(name + ' is not in guardians.php any more -- this model is stale');
  return parseFloat(m[1]);
}
var WAVE_BODIES = shipped('WAVE_BODIES'),
    LEAK_MUL    = shipped('LEAK_MUL'),
    TOWER_EVERY = shipped('TOWER_EVERY');

function buildWave(n, rand, spacing, countMul, hpAdd, P) {
  P = P || {};
  var bodies = P.bodies === undefined ? WAVE_BODIES : P.bodies;
  var hpMul  = P.hpMul  === undefined ? 1 : P.hpMul;   /* the game ships at 1 */
  var q = [], count = Math.max(4, Math.round((4 + Math.floor(n * countMul)) * bodies));
  for (var i = 0; i < count; i++) {
    var tough = n >= 3 && rand() < 0.16 + n * 0.015;
    var hp = Math.round(((tough ? 24 : 10) + n * hpAdd) * hpMul);
    q.push({ hp: hp, speed: (tough ? 0.24 : 0.38) + n * 0.006,
             pos: 100 + i * (spacing[0] + rand() * spacing[1]), tough: tough });
  }
  return q;
}

// One wave against a fixed defense. Returns ticks taken, leaks, and the
// damage those leaks did to the wall -- which is the number that was held
// FIXED while the wave was made shorter.
function runWave(n, def, spacing, countMul, hpAdd, P) {
  P = P || {};
  var fire = P.fire === undefined ? TOWER_EVERY : P.fire;
  var leakMul = P.leak === undefined ? LEAK_MUL : P.leak;
  /* SEEDABLE. One seed per wave is a sample of one, and a sample of one
     is how a tuning that was wrong at both ends passed as correct in
     the middle -- see the span() note below. */
  var rand = mulberry32(1234 + n + (P.seed || 0) * 7919);
  var foes = buildWave(n, rand, spacing, countMul, hpAdd, P);
  var dmg = def.armed * (2 + def.wlevel) + (def.garrison - def.armed);
  var next = 0, ticks = 0, leaks = 0, wall = 0, peak = 0, onSum = 0;
  while (foes.length && ticks < 6000) {
    ticks++;
    var on = 0;
    for (var o = 0; o < foes.length; o++) if (foes[o].pos <= 100) on++;
    if (on > peak) peak = on;
    onSum += on;
    if (--next <= 0 && foes.length) {
      next = fire;
      var t = foes[0];
      for (var i = 1; i < foes.length; i++) if (foes[i].pos < t.pos) t = foes[i];
      t.hp -= dmg;
      if (t.hp <= 0) foes.splice(foes.indexOf(t), 1);
    }
    for (var j = foes.length - 1; j >= 0; j--) {
      foes[j].pos -= foes[j].speed;
      if (foes[j].pos <= 0) {
        wall += (foes[j].tough ? 12 : 5) * leakMul;
        foes.splice(j, 1); leaks++;
      }
    }
  }
  return { ticks: ticks, leaks: leaks, wall: wall, peak: peak,
           onField: ticks ? onSum / ticks : 0,
           count: Math.max(4, Math.round((4 + Math.floor(n * countMul)) * (P.bodies === undefined ? WAVE_BODIES : P.bodies))) };
}

// A realm whose power lands it at wave n: start = floor(power/5), and location
// levels are roughly power spread across seven locations.
function defenseAtWave(n) {
  var power = n * 5;
  var locLevels = Math.max(1, Math.round(power * 0.55 / 7));
  var wlevel = Math.max(1, Math.round(power * 0.1 / 4));
  var army = Math.max(3, Math.round(power * 0.25));
  var garrison = Math.min(3 + locLevels, army);
  return { garrison: garrison, armed: garrison, wlevel: wlevel, army: army };
}

function report(label, spacing, countMul, hpAdd, P) {
  console.log('\n' + label);
  console.log('wave  foes  garrison  wlevel   seconds   leaked');
  [5, 10, 15, 20, 30].forEach(function (n) {
    var d = defenseAtWave(n);
    var r = runWave(n, d, spacing, countMul, hpAdd, P);
    var foes = r.count;
    console.log(
      String(n).padEnd(6) + String(foes).padEnd(6) +
      String(d.garrison).padEnd(10) + String(d.wlevel).padEnd(9) +
      (r.ticks / 10).toFixed(1).padEnd(10) + r.leaks);
  });
}

/*
 * The real question: starting at YOUR wave with YOUR realm, how many waves do
 * you survive? Defense is fixed for the run (only in-run upgrades help, modelled
 * as a modest DPS creep), while the waves keep climbing. The design wants you to
 * gain a few waves per run and then stall at your ceiling -- that stall IS the
 * ratchet. Dying at start+3..+6 is the target; start+0 means no progress is
 * possible, start+15 means no ceiling exists.
 */
function runLadder(start, spacing, countMul, hpAdd, P) {
  var d = defenseAtWave(start);
  var wall = 100, n = start, waves = 0;
  while (wall > 0 && waves < 30) {
    // In-run upgrades: roughly one garrison slot every three waves.
    var cur = { garrison: d.garrison + Math.floor(waves / 3),
                armed:    d.armed + Math.floor(waves / 3),
                wlevel:   d.wlevel };
    var r = runWave(n, cur, spacing, countMul, hpAdd, P);
    wall -= r.wall;               // what those leaks actually cost the wall
    wall = Math.min(100, wall + 8); // a fortify between waves
    n++; waves++;
  }
  return waves;
}

function ladder(label, spacing, countMul, hpAdd, P) {
  var out = [];
  [5, 10, 15, 20, 30].forEach(function (s) {
    out.push('start ' + s + ' -> +' + runLadder(s, spacing, countMul, hpAdd, P));
  });
  console.log(label.padEnd(46) + out.join('   '));
}

/*
 * THE HISTORICAL ROWS ARE PINNED, not left to follow the constants above.
 * They are the record of an EARLIER decision -- the spacing and count
 * rework -- and a row labelled "BEFORE" that quietly re-runs itself under
 * today's numbers is not a record of anything.
 */
var THEN = { bodies: 1, hpMul: 1, leak: 1, fire: 6 };

console.log('WAVES SURVIVED PAST YOUR STARTING WAVE (target: +3 to +6)');
ladder('BEFORE  (7-13 spacing, x1.5, +4hp)', [7, 6], 1.5, 4, THEN);
ladder('AFTER   (2.2-4 spacing, x1.9, +5hp)', [2.2, 1.8], 1.9, 5, THEN);
ladder('CAND A  (x2.1, +7hp)', [2.2, 1.8], 2.1, 7, THEN);
ladder('CAND B  (x2.3, +9hp)', [2.0, 1.6], 2.3, 9, THEN);
ladder('THEN     (x1.75, +4hp, auto-reinforce)', [2.2, 1.8], 1.75, 4, THEN);
ladder('SHIPPED  (same ladder, half the bodies)', [2.2, 1.8], 1.75, 4);

report('BEFORE  (spacing 7-13, count x1.5, hp +4/wave)', [7, 6], 1.5, 4, THEN);
report('AFTER   (spacing 2.2-4, count x1.9, hp +5/wave)', [2.2, 1.8], 1.9, 5, THEN);
// The model gives the player NO agency -- no upgrades, sorties or fortifies
// mid-wave -- so real difficulty is lower than these rows. Push past "just
// about challenging" on paper to land on challenging in the hand.
report('CANDIDATE A (count x2.1, hp +7/wave)', [2.2, 1.8], 2.1, 7, THEN);
report('CANDIDATE B (count x2.3, hp +9/wave)', [2.0, 1.6], 2.3, 9, THEN);

/*
 * ---- HOW LONG A RUN TAKES -------------------------------------------
 *
 * REPORTED: "a decent player is going about 80 rounds and that is taking
 * over an hour... I'd rather have more players than a long grind that
 * gets abandoned."
 *
 * The thing being held fixed is WALL PRESSURE -- the damage a wave does
 * to the wall over its whole length. If that moves, the tuning did not
 * shorten the game, it changed it. Everything else was swept against it.
 */
/*
 * AVERAGED, AND SPLIT EARLY FROM LATE. Both of those are scar tissue.
 *
 * The first tuning of this change was measured with ONE seed per wave and
 * ONE total, and it reported 98% of the old wall pressure -- which was
 * two opposite errors cancelling. Averaged over forty seeds and split at
 * wave 50, the same tuning was taking NO damage below wave 50 and three
 * to five times the old damage above it. A total cannot see that, and a
 * sample of one cannot see anything: at a single seed, waves 60 and 70
 * both reported exactly zero wall damage, which is not a difficulty
 * curve, it is a coin landing twice.
 *
 * So: many seeds, and the two halves reported apart. A tuning is only
 * holding the pressure if it holds BOTH ENDS.
 */
var SEEDS = 24;
function span(P) {
  var early = 0, late = 0, secs = 0, field = 0, waves = 0;
  for (var n = 10; n <= 80; n += 5) {
    var w = 0, t = 0, f = 0;
    for (var s = 0; s < SEEDS; s++) {
      var o = Object.assign({ seed: s }, P);
      var r = runWave(n, defenseAtWave(n), [2.2, 1.8], 1.75, 4, o);
      w += r.wall; t += r.ticks / 10; f += r.onField;
    }
    w /= SEEDS; t /= SEEDS; f /= SEEDS;
    if (n < 50) early += w; else late += w;
    secs += t; field += f; waves++;
  }
  return { early: early, late: late, secs: secs, field: field / waves };
}
var then = span(THEN), now = span({});
function pct(a, b) { return Math.round(100 * a / b) + '%'; }
console.log('\nHOW LONG A RUN TAKES   (waves 10-80, ' + SEEDS + ' seeds each)');
console.log('             play time      wall damage, waves 10-45    waves 50-80    horde on screen');
console.log('  THEN       ' + (Math.round(then.secs) + 's').padEnd(15)
  + (Math.round(then.early) + ' (100%)').padEnd(28)
  + (Math.round(then.late) + ' (100%)').padEnd(15) + then.field.toFixed(1));
console.log('  SHIPPED    ' + (Math.round(now.secs) + 's  ' + pct(now.secs, then.secs)).padEnd(15)
  + (Math.round(now.early) + ' (' + pct(now.early, then.early) + ')').padEnd(28)
  + (Math.round(now.late) + ' (' + pct(now.late, then.late) + ')').padEnd(15) + now.field.toFixed(1));
console.log('\n  THE ONE LINE OF ARITHMETIC THIS TURNS ON: shots needed to clear a wave go as');
console.log('  bodies x toughness; shots available go as the wave\'s LENGTH over the firing');
console.log('  interval, and the length is itself proportional to the bodies. The bodies');
console.log('  cancel. So the leak rate is set by toughness x interval and nothing else --');
console.log('  which is why halving the horde is free, and why making it tougher is not.');
console.log('\n  The trade, stated: the clock comes down and the wall takes about the same');
console.log('  punishment at both ends. What pays for it is how many attackers are on');
console.log('  screen at once. Nothing in the sweep held all three.');
