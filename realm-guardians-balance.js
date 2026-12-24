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
    TOWER_EVERY = shipped('TOWER_EVERY'),
    PACE        = shipped('PACE');

/*
 * AND THE PRODUCTION LINES, read the same way -- base and all.
 *
 * Every one of them is `paced(Math.max(floor, base - L('x') * step))`, so the
 * three numbers are pulled out of the page rather than copied here. A model
 * that restates the economy agrees with the game until somebody retunes one
 * of them, which is precisely the day it stops being evidence.
 */
function line(name) {
	/* The rates take an explicit level now, the same way the caps always have,
	   so the HUD can ask what the NEXT one would buy. */
	var re = new RegExp('function ' + name +
		'\\s*\\(l\\)\\s*\\{\\s*return paced\\(Math\\.max\\(([\\d.]+), ([\\d.]+) - ' +
		"lv\\('\\w+', l\\) \\* ([\\d.]+)\\)\\);");
	var m = re.exec(PAGE);
	if (!m) throw new Error(name + ' is not a paced Math.max rate in guardians.php any more '
	                      + '-- this model is stale, or that line stopped being paced');
	var floor = parseFloat(m[1]), base = parseFloat(m[2]), step = parseFloat(m[3]);
	return function (lvl, pace) {
		return Math.max(1, Math.round(Math.max(floor, base - lvl * step) * pace));
	};
}
/*
 * The volley's duration, by the same rule: pulled out of the page, and it
 * must go through paced() or this throws. A fixed-length volley against a
 * shorter wave is a silent 50% buff to the most expensive thing in the game.
 */
var respiteTicks = (function () {
	var m = /S\.betweenWaves = paced\(Math\.max\((\d+), (\d+) - S\.wave\)\);/.exec(PAGE);
	if (!m) {
		if (/S\.betweenWaves = Math\.max\(/.test(PAGE))
			throw new Error('the between-wave respite is not paced -- a rest that keeps its '
			              + 'old length while production runs faster hands back more than it '
			              + 'used to, and the owner asked for shorter breaks, not longer ones');
		throw new Error('the between-wave respite could not be found in guardians.php');
	}
	var floor = parseFloat(m[1]), base = parseFloat(m[2]);
	return function (wave, pace) {
		return Math.max(1, Math.round(Math.max(floor, base - wave) * pace));
	};
})();

/*
 * CARBON FROM KILLS is priced PER BODY, not per tick, so it is paced by the
 * body count rather than by PACE -- half as many arrive, so each is worth
 * twice as much. Read from the page for the same reason as everything else:
 * a model that recomputed it would agree with itself while the game paid half.
 */
var killCarbon = (function () {
	var m = /S\.carbon \+= Math\.round\(\((?:f\.tough \? )?(\d+) : (\d+)\) \/ WAVE_BODIES\);/
		.exec(PAGE);
	if (!m) {
		if (/S\.carbon \+= f\.tough \? \d+ : \d+;/.test(PAGE))
			throw new Error('kill CARBON is not scaled to the body count -- halving the horde '
			              + 'halves what a wave pays out, which is a pay cut hiding inside a '
			              + 'timing change');
		throw new Error('the kill CARBON award could not be found in guardians.php');
	}
	return { tough: parseFloat(m[1]), normal: parseFloat(m[2]) };
})();

var volleyTicks = (function () {
	var m = /S\.boostFor = paced\(Math\.round\(pct \* (\d+)\)\);/.exec(PAGE);
	if (!m) {
		if (/S\.boostFor = Math\.round\(pct \* \d+\);/.test(PAGE))
			throw new Error('the volley duration is not paced -- a fixed-length volley '
			              + 'against a shorter wave covers more of it, which is a buff '
			              + 'nobody asked for arriving inside a timing change');
		throw new Error('the volley duration could not be found in guardians.php');
	}
	var per = parseFloat(m[1]);
	return function (pace) { return Math.max(1, Math.round(Math.round(1 * per) * pace)); };
})();

var LINES = {
	barracks:  line('barracksRate'),
	armory:    line('armoryRate'),
	forge:     line('forgeRate'),
	factory:   line('factoryRate'),
	mine:      line('mineRate'),
	portal:    line('portalRate'),
	crypt:     line('cryptRate'),
	reinforce: line('reinforceRate'),
};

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
/*
 * ---- WHAT A WAVE DELIVERS -------------------------------------------
 *
 * REPORTED, after the waves were shortened: "the dead time is what
 * allowed a player to recover from the wave that just happened. With the
 * shorter time frame, realms are getting bludgeoned with no chance to
 * restock their management. I just played a round with a head start for
 * my realm in the 70s and I got nuked after 1 round."
 *
 * THIS TABLE IS WHY THAT HAPPENED AND WHY IT CANNOT HAPPEN AGAIN. The
 * section above measures what a wave COSTS the player. Nothing measured
 * what a wave PAYS them -- and every production line in the game is
 * denominated in ticks, so shortening a wave cut all of them by a third
 * while the horde hit exactly as hard and the prices stayed put.
 *
 * The reference is THE ORIGINAL LONG GAME. Every number below is a
 * percentage of what a wave delivered before any of this, and the whole
 * point of pacing is that they all come out at 100: same wave, same pay,
 * shorter clock.
 */
var REALM_LVL = 28;    /* a realm around wave 70; every rate is at its floor */
var REF_WAVE  = 70;
function delivered(pace, waveSecs, gapTicks, bodies) {
	var ticks = waveSecs * 10 + gapTicks;
	var out = {};
	for (var k in LINES) out[k] = ticks / LINES[k](REALM_LVL, pace);
	/* Every attacker is tough by wave 70: the roll is 0.16 + n*0.015. */
	var count = Math.max(4, Math.round((4 + Math.floor(REF_WAVE * 1.75)) * bodies));
	out.kills = count * Math.round(killCarbon.tough / bodies);
	out.carbon = out.mine * REALM_LVL + out.kills;      /* mine, plus what it kills */
	/* What fraction of a wave a +100% volley covers -- READ FROM THE PAGE,
	   not recomputed here. Working it out from PACE meant the model agreed
	   with itself while the volley sat unpaced in the game, which is exactly
	   the shape of the bug this whole table exists to catch. */
	out.volley = volleyTicks(pace) / (waveSecs * 10);
	return out;
}
var thenD = delivered(1, then.secs / 15, respiteTicks(REF_WAVE, 1), 1);
var nowD  = delivered(PACE, now.secs / 15, respiteTicks(REF_WAVE, PACE), WAVE_BODIES);
console.log('\nWHAT A WAVE DELIVERS, against the original long game  (realm level '
	+ REALM_LVL + ')');
console.log('  line         THEN            SHIPPED         of the original');
var keys = ['barracks', 'armory', 'forge', 'factory', 'mine', 'portal', 'crypt',
            'reinforce', 'kills', 'carbon', 'volley'];
/*
 * REINFORCE IS REPORTED BUT NOT ALARMED ON, and the reason is stated rather
 * than left as a convenient exclusion: its timer is never the binding
 * constraint. The Tower refills from the Barracks only while there is a
 * recruit in reserve AND the garrison is under its cap, so what limits the
 * wall is barracksRate and garrisonCap. At a strong realm this line delivers
 * 141 refills a wave against a garrison of about 31. Its floor is 4 ticks, so
 * pacing it rounds 2.56 to 3 and the ratio comes out coarse -- on a line
 * nobody can feel.
 */
var ALARM_EXEMPT = { reinforce: 1 };
var offBy = 100, offName = 'nothing';
keys.forEach(function (k) {
	var a = thenD[k], b = nowD[k], pc = 100 * b / a;
	if (!ALARM_EXEMPT[k] && Math.abs(pc - 100) > Math.abs(offBy - 100)) {
		offBy = pc; offName = k;
	}
	var shown = (k === 'volley')
		? (a * 100).toFixed(0) + '% of a wave'
		: a.toFixed(1);
	var shownNow = (k === 'volley')
		? (b * 100).toFixed(0) + '% of a wave'
		: b.toFixed(1);
	console.log('  ' + k.padEnd(13) + shown.padEnd(16) + shownNow.padEnd(16)
		+ Math.round(pc) + '%' + (ALARM_EXEMPT[k] ? '   (not alarmed -- see note)' : ''));
});
console.log('\n  worst drift: ' + offName + ' at ' + Math.round(offBy)
	+ '% of the original.');
if (Math.abs(offBy - 100) > 12) {
	console.log('  *** THAT IS A PAY CUT (or a raise) HIDING INSIDE A TIMING CHANGE. ***');
	console.log('  *** PACE is ' + PACE + '; the wave length ratio is '
		+ (now.secs / then.secs).toFixed(2) + '. They have to agree. ***');
}
/* And the pace must BE the wave-length ratio, or the two drift apart on the
   next retune even if the table happens to read well today. */
var ratio = now.secs / then.secs;
console.log('\n  PACE is ' + PACE.toFixed(2) + ' and waves run at '
	+ ratio.toFixed(2) + ' of their old length'
	+ (Math.abs(PACE - ratio) < 0.05 ? ' -- in step.'
	   : ' -- OUT OF STEP. Repace, or the economy drifts from the clock.'));

console.log('\n  The trade, stated: the clock comes down and the wall takes about the same');
console.log('  punishment at both ends. What pays for it is how many attackers are on');
console.log('  screen at once. Nothing in the sweep held all three.');
