/*
 * pinball-audio-harness.js -- the audio engine, LIFTED OUT OF THE PAGE
 * AND RUN, in the same shape as sk-sfx-harness.js.
 *
 * WHY THIS IS RUN RATHER THAN READ. Every way audio fails on this
 * platform is silent. A frequency set to zero throws inside a scheduled
 * callback nobody is watching; an exponential ramp to zero throws on
 * the line that writes it; a source with no stop() leaks a voice slot
 * until the cap is full and then the game simply stops making noise.
 * None of that shows up in a screenshot and none of it shows up in a
 * code review.
 *
 *   node pinball-audio-harness.js
 */
'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('FAIL  ' + what); } }

const REPO = __dirname;
const code = fs.readFileSync(path.join(REPO, 'pinball-audio.js'), 'utf8');

/* ------------------------------------------------------------------ *
 * A WEB AUDIO GRAPH THAT RECORDS WHAT WAS ASKED OF IT AND REFUSES THE
 * THINGS A REAL ONE REFUSES.
 * ------------------------------------------------------------------ */
const log = { params: [], sources: [], stopped: 0, started: 0, buffers: 0, voices: 0, maxVoices: 0 };

function Param(name, owner, init) {
  this.name = name; this.owner = owner; this.value = init === undefined ? 0 : init;
  this._rec = (kind, v, t) => {
    const who = typeof owner === 'function' ? owner() : owner;
    log.params.push({ owner: who, name, kind, value: v, when: t });
    /* The real node throws on these. Reproducing the throw is the whole
       point -- a harness that accepts a bad value proves nothing. */
    if (kind === 'exp' && !(v > 0)) {
      throw new RangeError('exponentialRampToValueAtTime: ' + owner + '.' + name +
                           ' target must be > 0, got ' + v);
    }
    if (name === 'frequency' && !(v > 0)) {
      throw new RangeError('frequency ' + owner + ' must be > 0, got ' + v);
    }
    if (!isFinite(v)) throw new RangeError(owner + '.' + name + ' is not finite: ' + v);
    if (t !== undefined && (!isFinite(t) || t < 0)) {
      throw new RangeError(owner + '.' + name + ' scheduled at ' + t);
    }
  };
}
Param.prototype.setValueAtTime = function (v, t) { this._rec('set', v, t); this.value = v; return this; };
Param.prototype.linearRampToValueAtTime = function (v, t) { this._rec('lin', v, t); this.value = v; return this; };
Param.prototype.exponentialRampToValueAtTime = function (v, t) { this._rec('exp', v, t); this.value = v; return this; };
Param.prototype.setTargetAtTime = function (v, t, c) { this._rec('tgt', v, t); this.value = v; return this; };
Param.prototype.cancelScheduledValues = function () { return this; };

function node(kind) {
  return { _kind: kind, connect() { return arguments[0]; }, disconnect() {} };
}

/*
 * THE CLOCK HAS TO MOVE.
 *
 * The first version of this harness left currentTime pinned at zero,
 * which quietly made it test a game in which no sound ever finishes:
 * the engine's voice sweep could never retire a slot, the cap filled on
 * the thirty-third voice, and every cue after that produced nothing at
 * all. Five assertions then "passed" against silence and the count-up
 * checks reported NaN. A frozen clock is not a simplification, it is a
 * different program.
 */
/*
 * BOTH CLOCKS MOVE TOGETHER, and the harness has to own both because
 * the module deliberately uses them for different jobs: it SCHEDULES on
 * the audio clock and ACCOUNTS on the wall clock, precisely so that a
 * stalled audio clock cannot wedge the voice cap. A harness that
 * advanced only one would be testing a machine that cannot exist.
 */
let wall = 0;
function tick(seconds) { ctx.currentTime += seconds; wall += seconds * 1000; }

const ctx = {
  currentTime: 0,
  sampleRate: 48000,
  state: 'running',
  destination: node('destination'),
  resume() { return Promise.resolve(); },
  createGain() { const g = node('gain'); g.gain = new Param('gain', 'gain', 1); return g; },
  createWaveShaper() { const w = node('shaper'); w.curve = null; w.oversample = 'none'; return w; },
  createDynamicsCompressor() {
    const c = node('comp');
    ['threshold', 'knee', 'ratio', 'attack', 'release'].forEach(p => c[p] = new Param(p, 'comp', 0));
    return c;
  },
  createBiquadFilter() {
    const f = node('biquad'); f.type = 'lowpass';
    /* The owner carries the filter TYPE, because a lowpass corner at
       2600 and a bandpass centre at 2600 are not remotely the same
       sound -- the first version of this harness conflated them and
       reported the fall and the drain as sharing a cue when they share
       nothing but a number. */
    f.frequency = new Param('frequency', () => 'biquad-' + f.type, 350);
    f.Q = new Param('Q', 'biquad', 1);
    f.gain = new Param('gain', 'biquad', 0);
    return f;
  },
  createOscillator() {
    const o = node('osc');
    o.type = 'sine';
    o.frequency = new Param('frequency', 'osc', 440);
    o.detune = new Param('detune', 'osc', 0);
    o.setPeriodicWave = function (w) { ok(!!w, 'setPeriodicWave was handed nothing'); o._wave = w; };
    o._started = false; o._stopped = false;
    o.start = function (t) { o._started = true; log.started++; log.voices++; if (log.voices > log.maxVoices) log.maxVoices = log.voices; };
    o.stop = function (t) {
      if (t !== undefined && (!isFinite(t) || t < 0)) throw new RangeError('stop at ' + t);
      if (!o._stopped) { o._stopped = true; log.stopped++; log.voices--; }
    };
    log.sources.push(o);
    return o;
  },
  createBufferSource() {
    const s = node('bufsrc');
    s.buffer = null; s.loop = false;
    s.playbackRate = new Param('playbackRate', 'bufsrc', 1);
    s._started = false; s._stopped = false;
    s.start = function (t, off) {
      s._started = true; log.started++; log.voices++;
      if (log.voices > log.maxVoices) log.maxVoices = log.voices;
      ok(s.buffer !== null, 'a buffer source was started with no buffer, which is silence');
    };
    s.stop = function (t) { if (!s._stopped) { s._stopped = true; s._loopStop = s.loop; log.stopped++; log.voices--; } };
    log.sources.push(s);
    return s;
  },
  createBuffer(ch, len, rate) {
    log.buffers++;
    const d = new Float32Array(len);
    return { numberOfChannels: ch, length: len, sampleRate: rate, getChannelData: () => d };
  },
  /* The panner MUST be stubbed, or panned() finds no factory, returns
     its input untouched, and every pan assertion below passes against
     code that is not running. A harness whose subject is absent is the
     "defined is not used" failure in its purest form. */
  createStereoPanner() {
    const p = node('panner');
    /* The engine sets .pan.value directly rather than scheduling it, so
       the recorder has to be a SETTER. A plain Param would have logged
       nothing and the checks below would have read an empty list as
       "no bad pans". */
    let v = 0;
    p.pan = {
      get value() { return v; },
      set value(x) {
        if (!isFinite(x) || x < -1 || x > 1) throw new RangeError('pan out of range: ' + x);
        v = x; log.params.push({ owner: 'panner', name: 'pan', kind: 'set', value: x });
      },
      setValueAtTime() {}, cancelScheduledValues() {}
    };
    return p;
  },
  createPeriodicWave(re, im) {
    ok(re.length === im.length, 'a periodic wave was built from mismatched arrays');
    return { _re: re, _im: im };
  }
};

/* ------------------------------------------------------------------ *
 * A PAGE WITH NOTHING IN IT BUT THE HANDFUL OF THINGS THE ENGINE TOUCHES
 * ------------------------------------------------------------------ */
const timers = [];
const sandbox = {
  AudioContext: function () { return ctx; },
  console,
  Math, Date, isFinite, Float32Array, RangeError,
  setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
  clearTimeout: () => {},
  setInterval: () => 0,
  performance: { now: () => wall },
  addEventListener: () => {},
  removeEventListener: () => {},
  document: {
    /* A stub element, not null: the page wires listeners to real ids and
       the engine itself paints the deck selector. */
    getElementById: () => ({
      addEventListener: () => {}, querySelectorAll: () => [],
      classList: { toggle: () => {} }, textContent: '', value: '0', hidden: false
    }),
    addEventListener: () => {},
    querySelectorAll: () => []
  },
  window: null
};
sandbox.window = sandbox;
sandbox.globalThis = sandbox;
vm.createContext(sandbox);
vm.runInContext(code, sandbox, { filename: 'pinball-audio.js' });

const A = sandbox.PBAudio;
ok(!!A, 'the module did not expose window.PBAudio');
A.boot();
A.mute(false);
A.volume(1);

/* ================================================================== *
 * 1. EVERY CUE RUNS, ON EVERY DECK, WITHOUT THROWING
 * ================================================================== *
 * The deck transpose multiplies every frequency in the engine, so a
 * cue that is fine on deck 1 and silent or out of range on deck 3 is
 * exactly the bug this cannot see by reading.
 */
const CUES = {
  'flipper up':      () => A.flipper(1, -1),
  'flipper down':    () => A.flipper(0, -1),
  'flipper reflip':  () => { A.flipper(1, 1); A.flipper(1, 1); },
  'plunger':         () => A.plungerPull(0.6),
  'launch':          () => A.event({ type: 'launch', power: 1 }),
  'autolaunch':      () => A.event({ type: 'autolaunch' }),
  'hit wood':        () => A.hit('wood', 30, 3),
  'hit metal':       () => A.hit('metal', 30, 0.2),
  'hit rubber':      () => A.hit('rubber', 30, 5.8),
  'hit at rest':     () => A.hit('wood', 0, 3),
  'gate':            () => A.gate(),
  'knocker':         () => A.knocker(),
  'roll stop':       () => A.roll(0, true),
  'roll fast':       () => A.roll(60, true),
  'roll in shaft':   () => A.roll(60, false),
  'bumper cold':     () => A.event({ type: 'bumper', idx: 0 }, { chain: 0 }),
  'bumper hot':      () => A.event({ type: 'bumper', idx: 0 }, { chain: 7 }),
  'sling L':         () => A.event({ type: 'sling', idx: 0 }),
  'sling R':         () => A.event({ type: 'sling', idx: 1 }),
  'drop first':      () => A.event({ type: 'drop', bank: 'vault', left: 3 }),
  'drop last':       () => A.event({ type: 'drop', bank: 'vault', left: 0 }),
  'bankdown':        () => A.event({ type: 'bankdown' }),
  'standup S':       () => A.event({ type: 'standup', id: 'rib1' }),
  'standup L2':      () => A.event({ type: 'standup', id: 'jawR' }),
  'standup unknown': () => A.event({ type: 'standup', id: 'nope' }),
  'spinner rip':     () => A.event({ type: 'spinner', ticks: 34 }),
  'spinner dribble': () => A.event({ type: 'spinner', ticks: 1 }),
  'rollover':        () => A.event({ type: 'rollover', id: 'lane-k' }),
  'scoop':           () => A.event({ type: 'scoop', id: 'crypt' }),
  'eject':           () => A.event({ type: 'eject', id: 'crypt' }),
  'orbit':           () => A.event({ type: 'orbit' }),
  'bullet':          () => A.event({ type: 'bullet' }),
  'fall to pit':     () => A.event({ type: 'fall', deck: 0 }),
  'fall to crypt':   () => A.event({ type: 'fall', deck: 1 }),
  'climb to vault':  () => A.event({ type: 'climb', deck: 2 }),
  'modestart':       () => A.event({ type: 'modestart' }),
  'multiball':       () => A.event({ type: 'multiball' }),
  'drain':           () => A.event({ type: 'drain' }),
  'mult':          () => A.bumpMult(),
  'diamond':         () => A.diamond(),
  'jackpot':         () => A.jackpot(1),
  'super jackpot':   () => A.superJackpot(),
  'mode done':       () => A.modeDone(),
  'mode lost':       () => A.modeLost(),
  'ball save':       () => A.ballSave(),
  'game over':       () => A.gameOver(),
  'countup 1x':      () => A.countUp(50000, 1, false),
  'countup 99x':     () => A.countUp(50000000, 99, true),
  'countup zero':    () => A.countUp(0, 1, false),
  /*
   * THE WARDEN'S DEATH AND RESURRECTION, and they were missing.
   *
   * wardenRise shipped with `gap *= 0.80; t += gap;` and no floor --
   * a geometric series converging on 0.52 against a loop testing for
   * 0.80, so it never terminated and allocated two Web Audio nodes an
   * iteration. It wedged the tab the moment the boss tried to stand
   * up, and a wedged main thread cannot process a reload either.
   *
   * Every cue in this table was already run on every deck. These two
   * were not in the table, which is the whole reason it shipped.
   */
  'warden dies':     () => A.event({ type: 'wardenDie' }),
  'warden quakes':   () => A.event({ type: 'wardenQuake' }),
  'warden rises':    () => A.event({ type: 'wardenRise' }),
  'unknown event':   () => A.event({ type: 'nonesuch' })
};

console.log('every cue runs on every deck');
/*
 * AND EVERY CUE RETURNS PROMPTLY, which is a separate assertion from
 * "it does not throw" and the one that would have caught wardenRise.
 *
 * A cue builds its whole voice list synchronously on the main thread,
 * so a cue that is slow is a dropped frame and a cue that does not
 * return is a dead browser. 60ms is far above anything here -- the
 * heaviest real cue measures under 3 -- and is a ceiling on
 * pathology, not a performance target.
 *
 * It cannot catch a true infinite loop, because this harness would
 * hang with it. That is acceptable: a harness that never finishes is
 * a loud failure, and the loop itself now carries its own floor AND
 * its own iteration cap.
 */
for (let d = 0; d < 3; d++) {
  A.setDeck(d);
  for (const name in CUES) {
    const t0 = Date.now();
    try { CUES[name](); }
    catch (e) { fails++; console.log('FAIL  deck ' + (d + 1) + ' / ' + name + ': ' + e.message); }
    const took = Date.now() - t0;
    if (took > 60) {
      fails++;
      console.log('FAIL  deck ' + (d + 1) + ' / ' + name + ' took ' + took +
                  'ms to build its voices. A cue runs synchronously on the main ' +
                  'thread, so this is a dropped frame at best and a hung tab at worst');
    }
    tick(4);                       /* these cues happen seconds apart */
  }
}

/* ================================================================== *
 * 2. NOTHING IS OUT OF BAND
 * ================================================================== */
console.log('every frequency is inside the audible band');
const nyq = ctx.sampleRate / 2;
let badHi = 0, badLo = 0, loudest = 0;
for (const p of log.params) {
  if (p.name === 'frequency') {
    if (p.value > nyq) badHi++;
    if (p.value < 18) badLo++;
  }
  /* VOICE envelopes only. A voice ramps its gain exponentially; the
     duck ramps the BUSES linearly back to their resting level, and
     counting that as a voice reported scoreBus at 0.85 as a sound too
     loud to mix against. */
  if (p.name === 'gain' && p.owner === 'gain' && p.kind === 'exp') {
    loudest = Math.max(loudest, p.value);
  }
}
ok(badHi === 0, badHi + ' frequencies are above Nyquist, which aliases into a buzz rather than ' +
                'being inaudible');
ok(badLo === 0, badLo + ' frequencies are below 18Hz, which is a DC thump on a phone speaker ' +
                'and eats headroom for a sound nobody can hear');
/*
 * ONE VOICE MAY NOT BE ABLE TO CLIP THE BUS ON ITS OWN -- WITH ONE
 * NAMED EXCEPTION.
 *
 * A blanket ceiling was the first version of this check and it failed
 * the knocker, correctly by its own logic and wrongly in fact: the
 * knocker is SUPPOSED to be ten to twenty dB above everything else.
 * That is the entire sound. Players describe it as the thing that makes
 * heads turn, and machines are modified to make it louder.
 *
 * So the check is not "nothing is loud". It is "exactly one thing is
 * loud, and it is the one we meant". Loosening the number instead would
 * have let any future cue drift up there unnoticed.
 */
const LOUD_OK = ['knocker'];
console.log('only the knocker is allowed to be the loudest thing');
{
  const perCue = {};
  for (const name in CUES) {
    const before = log.params.length;
    tick(4);
    try { CUES[name](); } catch (e) { continue; }
    let g = 0;
    for (let i = before; i < log.params.length; i++) {
      const p = log.params[i];
      if (p.name === 'gain' && p.owner === 'gain' && p.kind === 'exp') g = Math.max(g, p.value);
    }
    perCue[name] = g;
  }
  const over = Object.keys(perCue).filter(k => perCue[k] > 0.55);
  const unexpected = over.filter(k => !LOUD_OK.includes(k));
  ok(unexpected.length === 0,
     'these cues exceed 0.55 and are not on the loud list: ' +
     unexpected.map(k => k + ' @' + perCue[k].toFixed(2)).join(', ') +
     '. Either they are too loud, or the loud list needs to say why they are not');
  LOUD_OK.forEach(function (k) {
    ok(perCue[k] > 0.55,
       '"' + k + '" is on the loud list but only reaches ' + (perCue[k] || 0).toFixed(2) +
       '. It is meant to be the loudest thing in the game; if it is not, the entry is stale');
  });
  ok(loudest <= 0.70,
     'a single voice peaks at ' + loudest.toFixed(2) + ' -- past the point the soft clipper ' +
     'can hold without audibly squashing everything underneath it');
}

/* ================================================================== *
 * 3. NO SOURCE IS LEFT RUNNING
 * ================================================================== *
 * This is the one that would have caught the Guardians crash in
 * miniature: a source with no stop() never ends, never fires onended,
 * and never gives its voice slot back.
 */
console.log('every source is stopped');
const leaked = log.sources.filter(s => s._started && !s._stopped);
/* The rolling ball, the plunger, the stun layer and the deck harmony
   layers are DELIBERATELY long-lived. Everything else must stop. */
ok(leaked.length <= 6,
   leaked.length + ' sources were started and never stopped. Each one is a voice slot that ' +
   'never comes back, and when the cap fills the game goes silent with no error');

/* ================================================================== *
 * 4. ONE BUFFER. FOREVER.
 * ================================================================== *
 * Guardians died on 31 live Audio objects holding tens of megabytes of
 * decoded PCM. This is the assertion that says it cannot happen here.
 */
console.log('the engine holds exactly one audio buffer');
ok(log.buffers === 1,
   'the engine allocated ' + log.buffers + ' AudioBuffers. It must be exactly one: a shared ' +
   'noise buffer is 352KB and a buffer per sound is how a tab gets killed on a phone');

/* ================================================================== *
 * 5. THE FALL AND THE DRAIN SHARE NOTHING
 * ================================================================== *
 * The rule from the design side, and the only one here that is about
 * meaning rather than about mechanics: if a demotion and a death sound
 * alike the player learns neither.
 */
console.log('a fall and a drain share no sound');
function signature(fn) {
  const before = log.params.length;
  const start = log.sources.length;
  fn();
  const sig = new Set();
  for (let i = before; i < log.params.length; i++) {
    const p = log.params[i];
    if (p.name === 'frequency' && p.kind === 'set') {
      sig.add(p.owner + ':' + Math.round(p.value));
    }
  }
  return sig;
}
tick(4); A.setDeck(1);
const sigFall = signature(() => A.event({ type: 'fall', deck: 0 }));
tick(4); A.setDeck(1);
const sigDrain = signature(() => A.event({ type: 'drain' }));
const shared = [...sigFall].filter(x => sigDrain.has(x));
ok(shared.length === 0,
   'the fall and the drain share ' + shared.length + ' identical starting frequencies (' +
   shared.join(', ') + '). A demotion that sounds like a death teaches the player that a ' +
   'fall costs them a ball');

/* ================================================================== *
 * 6. THE COUNT-UP IS A DIFFERENT TIMBRE AT EVERY CARBON VALUE THAT
 *    MATTERS, AND THE SAME ONE THROUGHOUT A RUN
 * ================================================================== */
console.log('the multiplier reads as pitch and brightness');
function countSig(mult) {
  const before = log.params.length;
  tick(8);
  A.countUp(200000, mult, false);
  const freqs = [];
  for (let i = before; i < log.params.length; i++) {
    const p = log.params[i];
    if (p.owner === 'osc' && p.name === 'frequency' && p.kind === 'set') freqs.push(Math.round(p.value));
  }
  return freqs;
}
A.setDeck(0);
const sigs = [1, 4, 8, 19, 40, 99].map(m => ({ m, f: countSig(m) }));
/* The tick pitch must not move WITHIN a run -- that would make it read
   as addition, which is the thing the design explicitly rejects. */
for (const s of sigs) {
  const ticks = s.f.filter(f => f > 200);
  const distinct = new Set(ticks);
  ok(distinct.size <= 4,
     'the count-up at ' + s.m + 'x uses ' + distinct.size + ' different tick pitches. A pitch ' +
     'that climbs through the count says "getting bigger", which is addition; CARBON is ' +
     'multiplication and has to be one held timbre');
}
/* And it must be clearly different BETWEEN runs, or the whole idea does
   not work. A semitone is not enough to recognise; a fourth is. */
for (let i = 1; i < sigs.length; i++) {
  const a = Math.max(...sigs[i - 1].f), b = Math.max(...sigs[i].f);
  const semis = 12 * Math.log2(b / a);
  ok(semis >= 3,
     sigs[i - 1].m + 'x and ' + sigs[i].m + 'x are only ' + semis.toFixed(1) + ' semitones ' +
     'apart. Nobody can recognise that difference, so the multiplier is not being communicated');
}

/* ================================================================== *
 * 7. THE FUSE SCALES WITH THE POT
 * ================================================================== */
/*
 * A LIVE CHAIN MAKES NO SOUND OF ITS OWN.
 *
 * This used to assert the opposite: that the chain fuse's gain scaled
 * with the pot, so a big chain sounded more urgent than a small one.
 * The premise was that a fuse is occasional. It is not -- every
 * scoring event feeds the chain and the window is 2.6 to 4.2 seconds,
 * so on a table where something is nearly always being hit, "while a
 * chain is running" means "always", and the player heard a 3Hz tick
 * rising a step per floor for the whole game. Reported as "really
 * annoying when you're trying to play".
 *
 * So the check is inverted, and it is the stronger one: holding a
 * chain alive across many frames must schedule NO sustained voice at
 * all. The payout still sounds -- that is an event, and events are
 * what this layer is for.
 */
console.log('a live chain is silent; only the payout sounds');
function chainVoices(pot, links, frames) {
  /* Count SOURCES started, not params scheduled: frame() legitimately
     writes a few params every tick for the rolling bed and the busses,
     and a bed that is already running is not a new voice. The fuse was
     an oscillator, and an oscillator is what must not appear. */
  const before = log.started;
  tick(8);
  for (let f = 0; f < frames; f++) {
    A.frame({ balls: [], chain: links, chainPot: pot, chainWindow: 3.0,
              chainAt: 0, clock: f * 0.016, carbonMult: 1, ballSave: 0 }, 0.016);
  }
  return log.started - before;
}
const vSmall = chainVoices(4000, 2, 60);
const vBig = chainVoices(360000, 8, 60);
ok(vSmall === 0,
   'a small chain held for a second scheduled ' + vSmall + ' voices. A chain that is ' +
   'always running must not make a sound that is always playing');
ok(vBig === 0,
   'a big chain held for a second scheduled ' + vBig + ' voices. Scaling the tick with ' +
   'the pot was the old fix and it still ticked');

/* ================================================================== *
 * 7b. PANNING IS ACTUALLY HAPPENING, AND NOTHING IS FULLY IN ONE EAR
 * ================================================================== */
console.log('panning is applied and never hard');
const pans = log.params.filter(p => p.name === 'pan');
ok(pans.length > 0,
   'not one voice was panned. panned() returns its input untouched when the context has no ' +
   'createStereoPanner, so this assertion would silently pass against dead code');
const hard = pans.filter(p => Math.abs(p.value) > 0.8);
ok(hard.length === 0,
   hard.length + ' voices are panned past 0.8. A sound fully in one ear reads as a fault, ' +
   'not as a position -- and on a phone held in landscape it is simply missing');
/* The two slingshots must not pan to the same place, or the one piece
   of information the pan is carrying down there is lost. */
{
  const before = log.params.length;
  tick(4);
  A.event({ type: 'sling', idx: 0 });
  const left = log.params.slice(before).filter(p => p.name === 'pan').map(p => p.value);
  const mid = log.params.length;
  tick(4);
  A.event({ type: 'sling', idx: 1 });
  const right = log.params.slice(mid).filter(p => p.name === 'pan').map(p => p.value);
  ok(left.length && right.length && Math.sign(left[0]) !== Math.sign(right[0]),
     'both slingshots pan to the same side, so the player cannot hear which one fired');
}

/* ================================================================== *
 * 8. THE VOICE CAP HOLDS UNDER A STORM
 * ================================================================== */
/*
 * AND NOTE WHAT THIS STUB DELIBERATELY NEVER DOES: it never calls
 * onended. That is the regression. The engine's first version released
 * a voice slot only in onended, and a real browser reached 826 live
 * voices against a cap of 32 because the event had not fired once. The
 * cap is only real if it holds with onended absent, so this harness
 * refuses to provide it.
 */
console.log('the voice cap holds with onended never firing');
log.maxVoices = log.voices;
A.setDeck(2);
for (let i = 0; i < 200; i++) {
  A.event({ type: 'bumper', idx: 0 }, { chain: i % 8 });
  A.event({ type: 'sling', idx: i % 2 });
  A.hit('metal', 30, 3);
  A.event({ type: 'bullet' });
  A.hit('wood', 22, 1);
}
ok(log.maxVoices <= 40,
   'a storm reached ' + log.maxVoices + ' simultaneous voices against a cap of 32. The cap ' +
   'is the only thing between a bullet-hell layer and a wall of noise');

/* ================================================================== *
 * 9. THE VOICE CAP SURVIVES A FROZEN AUDIO CLOCK
 * ================================================================== *
 * MEASURED IN A REAL BROWSER: headless Chrome with no audio device
 * reports state === 'running' while ctx.currentTime stays at exactly
 * 0.0000 across 1.5s of wall time. A machine with no sound card does
 * the same, and so does WebKit bug 323104, where a tab's audio output
 * dies and stays dead.
 *
 * If the voice accounting rides the audio clock, every voice's end time
 * stays in the future forever, the cap fills on the 33rd sound, and the
 * game goes permanently silent with nothing in the console. This is the
 * second clock this bookkeeping has been wrong about -- onended was the
 * first -- so it is worth an assertion rather than a comment.
 */
console.log('the voice cap survives a frozen audio clock');
{
  const frozenAt = ctx.currentTime;
  const before = log.params.length;
  /* Wall time advances; the audio clock does NOT. */
  for (let i = 0; i < 300; i++) {
    wall += 50;                       /* 50ms per cue, audio clock pinned */
    A.hit('wood', 30, 3);
  }
  ok(ctx.currentTime === frozenAt, 'the harness failed to pin the audio clock');
  ok(log.params.length > before + 200,
     'with the audio clock frozen the engine stopped producing voices. The cap is being ' +
     'released on a clock that can stall, so a machine with no sound card -- or WebKit bug ' +
     '323104 -- silences the game permanently with no error');
  ok(log.maxVoices <= 40,
     'voices reached ' + log.maxVoices + ' with the audio clock frozen');
}

console.log(fails ? '\n' + fails + ' FAILED' : '\nall checks passed');
process.exit(fails ? 1 : 0);
