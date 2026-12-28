/*
 * pinball-audio.js -- CRYPT RAIDER: everything the table sounds like.
 *
 * =====================================================================
 * THERE ARE NO SOUND FILES. THERE IS NOTHING TO DOWNLOAD.
 * =====================================================================
 * Every sound in this file is oscillators, one shared noise buffer and
 * envelopes. That is not a corner being cut -- it is the era. Devil's
 * Crush ran on a HuC6280, which is six wavetable channels with noise on
 * two of them, and createPeriodicWave IS a wavetable oscillator. This
 * is the one retro target that maps onto Web Audio almost exactly, so
 * synthesis is more faithful here than a sample pack would be, not less.
 *
 * What it costs:
 *
 *   download            0 bytes
 *   decoded audio       ONE buffer, 352KB, for the life of the page
 *   AudioContexts       ONE, ever
 *   <audio> elements    NONE
 *
 * Those numbers are the whole reason this file is shaped the way it is.
 * guardians.php documents a tab being killed on an iPhone by a sound
 * bank of 31 live Audio objects holding tens of megabytes of decoded
 * PCM -- reproducibly, at wave 25, because a bank is only built when a
 * weapon first fires and a big realm works through its weapon types.
 * Decoded PCM is roughly 350KB per second per clip. Nothing here can
 * repeat that, because there is nothing to decode.
 *
 * =====================================================================
 * HOW TO WIRE IT -- five one-line edits, listed in full
 * =====================================================================
 *   pinball.php      <script src="pinball-audio.js"></script>
 *                    after pinball-engine.js, and on the first gesture:
 *                      PBAudio.unlock();   // from click/touchend ONLY
 *                    plus, once, after `new Pinball()`:
 *                      PBAudio.attach(game);
 *
 *   handle(e)        first line:   PBAudio.event(e, this);
 *   tick(dt)         near the top: PBAudio.frame(this, dt);
 *   startBonus()     b.dur = PBAudio.countUp(total, mult, lastBall);
 *   Flipper.press()  PBAudio.flipper(on, this.side);
 *
 * Everything else -- impacts, the rolling bed, the chain fuse, the deck
 * key, ball-save expiry -- it works out for itself from the game object
 * it was handed. It never writes to the game and never moves a body.
 *
 * window.PBAudio:
 *   unlock()                 resume the context. CLICK OR TOUCHEND ONLY.
 *   attach(game)             listen to the world; call once
 *   event(e, game)           one engine event
 *   frame(game, dt)          once per rendered frame
 *   countUp(total, mult, last)  -> duration in seconds
 *   mute(b) / muted() / volume(v)
 */
'use strict';

(function (global) {

var PBAudio = {};
global.PBAudio = PBAudio;

/* The platform's keys, deliberately: a player who muted Skull Swap
   meant it, and a game that forgets is a game they mute every visit. */
var KEY_V = 'sk-sfx-vol', KEY_M = 'sk-sfx-mute';

var ctx = null;
var master, clip, comp, mechBus, scoreBus, musicBus;
var noiseBuf = null;
var waves = {};
var vol = 1, off = false;
var live = 0, peak = 0, stolen = 0, made = 0;
var VOICE_CAP = 32;
var voices = [];

try {
  var sv = global.localStorage ? localStorage.getItem(KEY_V) : null;
  if (sv !== null && sv !== '') vol = Math.max(0, Math.min(1, parseFloat(sv) || 0));
  off = (global.localStorage && localStorage.getItem(KEY_M)) === '1';
} catch (e) {}

/* ------------------------------------------------------------------ *
 * THE KEY
 * ------------------------------------------------------------------ *
 * Minor pentatonic, and the reason is practical rather than musical:
 * it is the only scale where any two members sounded together are
 * consonant. When forty things fire inside one second and none of them
 * can be told to wait, that property is the difference between a dense
 * table and a horrible one.
 *
 * ALTITUDE IS PITCH. The three decks get three keys -- THE PIT low, THE
 * CRYPT a fifth up, THE VAULT an octave up -- and every sound on a deck
 * is transposed into its key. So one bumper hit tells the player which
 * floor they are on with their eyes still on the ball, which on a
 * stacked table is the thing they most need and least have.
 */
var PENT = [0, 3, 5, 7, 10, 12, 15, 17, 19, 22, 24, 27, 29, 31, 34, 36];
var DECK_ROOT = [110.00, 164.81, 220.00];   /* PIT A2, CRYPT E3, VAULT A3 */
var deck = 0;

function st(s) { return Math.pow(2, s / 12); }
function root() { return DECK_ROOT[deck]; }

/*
 * THE DECK TRANSPOSE FOLDS DOWN.
 *
 * Multiplying every frequency by the deck ratio puts a Vault spinner
 * click at 4.4kHz, which on a phone speaker is not "higher", it is
 * painful. Each voice declares the ceiling above which it stops rising
 * and the transpose drops an octave instead.
 */
function dk(f, ceiling) {
  var r = DECK_ROOT[deck] / DECK_ROOT[0], out = f * r, top = ceiling || 2200;
  while (out > top && r > 1) { out /= 2; r /= 2; }
  return out;
}

/* ------------------------------------------------------------------ *
 * THE GRAPH
 * ------------------------------------------------------------------ *
 *   mech  ----------------------> clip -> master -> destination
 *   score -> comp --------------> clip
 *   music -> comp --------------> clip
 *
 * THE MECHANICAL BUS DOES NOT PASS THROUGH THE COMPRESSOR, and that is
 * the one structural decision here worth defending. A
 * DynamicsCompressorNode has lookahead in every implementation that
 * does the job properly, and Williams' own 1995 write-up of the DCS
 * board puts the threshold plainly: "delays as short as 20
 * milliseconds between action and sound can make an arcade game seem
 * sluggish." A late flipper is a flipper that feels wrong without
 * anyone being able to say why.
 *
 * So the ceiling on the latency-critical path is a WaveShaper soft clip
 * instead, which is a pure function of the sample and therefore has no
 * latency at all. oversample stays 'none' for the same reason --
 * oversampling resamples, and resampling is delay. The aliasing that
 * buys is inaudible on 20ms transients and era-appropriate anyway.
 */
function boot() {
  if (ctx) return ctx;
  var AC = global.AudioContext || global.webkitAudioContext;
  if (!AC) return null;
  try { ctx = new AC({ latencyHint: 'interactive' }); }
  catch (e) { try { ctx = new AC(); } catch (e2) { return null; } }

  clip = ctx.createWaveShaper();
  clip.curve = softCurve(1.6);
  clip.oversample = 'none';
  master = ctx.createGain();
  master.gain.value = 0.8 * (off ? 0 : vol);
  clip.connect(master); master.connect(ctx.destination);

  comp = ctx.createDynamicsCompressor();
  comp.threshold.value = -16; comp.knee.value = 6; comp.ratio.value = 8;
  comp.attack.value = 0.004; comp.release.value = 0.12;
  comp.connect(clip);

  mechBus  = ctx.createGain(); mechBus.gain.value  = 0.95; mechBus.connect(clip);
  scoreBus = ctx.createGain(); scoreBus.gain.value = 0.85; scoreBus.connect(comp);
  musicBus = ctx.createGain(); musicBus.gain.value = 0.55; musicBus.connect(comp);

  /* THE ONE BUFFER. Two seconds of noise, generated once, shared by
     every noise voice this page will ever play. */
  var n = Math.floor(ctx.sampleRate * 2);
  noiseBuf = ctx.createBuffer(1, n, ctx.sampleRate);
  var d = noiseBuf.getChannelData(0);
  for (var i = 0; i < n; i++) d[i] = Math.random() * 2 - 1;

  buildWaves();
  startRoll();
  return ctx;
}

function softCurve(k) {
  var N = 1024, c = new Float32Array(N);
  for (var i = 0; i < N; i++) {
    var x = (i / (N - 1)) * 2 - 1;
    c[i] = Math.tanh(x * k) / Math.tanh(k);
  }
  return c;
}

/* The wavetables. A PSG channel is 32 five-bit samples; this is the
   same idea through PeriodicWave, built once because a PeriodicWave is
   immutable and expensive to rebuild. */
function harm(list) {
  var n = 1, k;
  for (k in list) n = Math.max(n, (+k) + 1);
  var re = new Float32Array(n), im = new Float32Array(n);
  for (k in list) im[+k] = list[k];
  return ctx.createPeriodicWave(re, im, { disableNormalization: false });
}
function buildWaves() {
  waves.p2 = harm({ 1: 1, 2: 0.22 });
  waves.p3 = harm({ 1: 1, 2: 0.30, 3: 0.44 });
  waves.p4 = harm({ 1: 1, 2: 0.18, 3: 0.50, 4: 0.14, 5: 0.30 });
  waves.p5 = harm({ 1: 1, 3: 0.56, 5: 0.36, 7: 0.24, 9: 0.16 });
  var h, pulse = {};
  for (h = 1; h <= 16; h++) pulse[h] = Math.abs(Math.sin(Math.PI * h * 0.25)) / h * 1.6;
  waves.pulse = harm(pulse);                      /* 25% -- the lead */
  var thin = {};
  for (h = 1; h <= 20; h++) thin[h] = Math.abs(Math.sin(Math.PI * h * 0.125)) / h * 2.0;
  waves.thin = harm(thin);                        /* 12.5% -- blips */
  /* Inharmonic partials: the whole of what makes metal sound like
     metal rather than like a note. */
  waves.bell  = harm({ 1: 1, 3: 0.44, 5: 0.28, 7: 0.17, 11: 0.09 });
  waves.organ = harm({ 1: 1, 2: 0.5, 3: 0.33, 4: 0.25, 6: 0.16, 8: 0.12 });
}

/* ------------------------------------------------------------------ *
 * STRUCK METAL
 * ------------------------------------------------------------------ *
 *
 * "The original art was 16 bit retro so all the chip tune type of
 * sounds made sense... now we're going for the ultra realistic HR
 * Giger style and it just feels weird having the arcade sounds."
 *
 * He is right, and the fix is not EQ. What made this table sound like
 * an arcade was two decisions, both of them correct in 2026 and both
 * of them now wrong:
 *
 *   A SQUARE WAVE LEAD on every scoring event. waves.pulse and
 *   waves.thin are 25% and 12.5% duty cycles -- that is the NES, and
 *   no amount of filtering disguises it.
 *
 *   A PENTATONIC SCALE under everything. Bumpers, drops, standups,
 *   rollovers and spinners all picked a degree out of PENT, so the
 *   table played a TUNE as you hit it. That is a 1990s DMD machine,
 *   and it is the single biggest thing between this and a room with a
 *   machine in it.
 *
 * What replaces them is modal synthesis, which is how a struck solid
 * actually works: the blow excites the object's own resonances, and
 * those are INHARMONIC -- not 2x and 3x the fundamental but 2.756x and
 * 5.404x for a plate, 2.572x and 4.644x for a bar. That ratio set is
 * the whole difference between "a note" and "a piece of metal". Each
 * mode decays at its own rate, the high ones fastest, which is why a
 * real clank turns from bright to dull as it rings out.
 *
 * In front of the modes goes a TRANSIENT: a few milliseconds of
 * filtered noise standing in for the contact itself. The ear reads
 * attack before it reads pitch, and a modal ring with no transient
 * sounds like a synthesiser imitating metal rather than metal.
 *
 * Pitch still carries information -- a bumper climbs as the combo
 * builds, a drop target falls as the bank empties -- but it moves by a
 * few PER CENT rather than by scale degrees, so it reads as the
 * mechanism tightening rather than as a melody.
 */
var PLATE = [1.000, 2.756, 5.404, 8.933, 13.34];   /* a struck plate */
var BAR   = [1.000, 2.572, 4.644, 6.984, 9.933];   /* a struck bar   */

function metal(o) {
  if (!ctx || off) return;
  var modes = o.modes || PLATE;
  var n = Math.min(modes.length, o.n || 4);
  var d = o.d || 0.20, g0 = o.g == null ? 0.12 : o.g;
  var pn = o.pan, at = o.at || 0, pr = o.prio || 6;
  /* the contact, before any of the ringing */
  if (o.bright !== 0) {
    noise({ type: 'highpass', f: Math.min(9000, o.f * 5), q: 0.7,
            d: 0.006, g: g0 * (o.bright == null ? 1.1 : o.bright),
            a: 0.0004, at: at, prio: pr, pan: pn });
  }
  for (var i = 0; i < n; i++) {
    /* Each mode is detuned a little on its own, which is what stops
       four hits in a row being the identical object four times. */
    var f = o.f * modes[i] * jit(1, o.spread == null ? 22 : o.spread);
    if (f > 11000) break;
    tone({ w: 'sine', f: f,
           a: 0.0012,
           d: d / (1 + i * 0.75),           /* the top modes die first */
           g: g0 / (1 + i * 1.25),
           bus: mechBus, prio: Math.max(3, pr - i), pan: pn, at: at });
  }
}

/*
 * A COIL FIRING, or any heavy thing arriving. A sine dropped fast in
 * pitch is the body of an impact; the noise over it is the surface it
 * landed on. Kept on mechBus, which is the bus that does not get
 * ducked out from under the player's hands.
 */
function thud(o) {
  if (!ctx || off) return;
  var at = o.at || 0, pr = o.prio || 8;
  tone({ w: 'sine', f: o.f || 150, f2: (o.f2 || (o.f || 150) * 0.34),
         a: 0.0015, d: o.d || 0.10, pd: (o.d || 0.10) * 0.72,
         g: o.g == null ? 0.30 : o.g, bus: mechBus, prio: pr, pan: o.pan, at: at });
  if (o.slap !== 0) {
    noise({ type: 'bandpass', f: o.sf || 1700, q: 0.9, d: 0.016,
            g: (o.g == null ? 0.30 : o.g) * (o.slap == null ? 0.8 : o.slap),
            a: 0.0006, prio: pr, pan: o.pan, at: at });
  }
}

/*
 * A MECHANISM MOVING rather than being struck: a motor, a ball running
 * a tube, a plate sliding. All air and bearing noise, no transient and
 * no pitch -- which is exactly what the old versions of these cues had
 * a square-wave arpeggio laid over.
 */
function servo(o) {
  if (!ctx || off) return;
  noise({ type: o.type || 'bandpass', f: o.f, f2: o.f2, fd: o.fd || (o.d * 0.8),
          q: o.q == null ? 1.6 : o.q, d: o.d, g: o.g == null ? 0.14 : o.g,
          a: o.a || 0.02, at: o.at || 0, prio: o.prio || 6, pan: o.pan });
}

/* ------------------------------------------------------------------ *
 * VOICES
 * ------------------------------------------------------------------ *
 * THE COUNT IS SWEPT AGAINST THE CLOCK. IT IS NOT DRIVEN BY onended.
 *
 * This was written the obvious way first -- increment on start,
 * decrement in onended -- and it passed a stubbed test. Fired through
 * every cue on three decks in a REAL browser it reached 826 live voices
 * against a cap of 32, having stolen 794, because onended had not fired
 * once.
 *
 * onended is not a guarantee. It is queued on the main thread, so it is
 * late under load; it never arrives at all for a source whose context
 * is suspended, which is every backgrounded tab; and its ordering
 * against a stolen voice's own stop() is undefined. Build the cap on it
 * and the counter only ever climbs -- and a counter that only climbs
 * means the engine reaches its cap and goes PERMANENTLY SILENT, with no
 * error anywhere.
 *
 * That is the same shape as the bank that killed the tab in Guardians:
 * a resource that is only ever acquired. So the slot is released by the
 * clock, which cannot fail to tick, and onended is kept purely as an
 * early disconnect.
 */
/*
 * THE SLOT IS RELEASED ON THE WALL CLOCK, NOT THE AUDIO CLOCK.
 *
 * This is the second time this bookkeeping has been wrong and the two
 * failures are the same failure.
 *
 * Version one decremented in onended. A real browser reached 826 live
 * voices against a cap of 32 because onended had not fired once -- it
 * is queued on the main thread, so it is late under load, and it never
 * arrives at all for a suspended context.
 *
 * Version two released against ctx.currentTime, and that stalls too.
 * MEASURED: a headless Chrome with no audio device reports
 * `state === "running"` while currentTime stays at exactly 0.0000 over
 * 1.5 seconds of wall time. That is not an exotic case -- it is a
 * machine with no sound card, and it is also the shape of WebKit bug
 * 323104, where audio output dies for a whole tab and stays dead. In
 * both, the audio clock is frozen while everything claims to be fine,
 * so every voice's endsAt stays in the future forever, the cap fills,
 * and the game goes PERMANENTLY SILENT with no error.
 *
 * performance.now() cannot stall. So: SCHEDULING uses ctx.currentTime,
 * because that is the only clock that is sample-accurate and audio must
 * be scheduled on it -- but ACCOUNTING uses wall time, because the only
 * requirement there is that it keeps moving.
 */
function wallNow() {
  return (global.performance && global.performance.now)
    ? global.performance.now() / 1000
    : Date.now() / 1000;
}
function sweep() {
  var now = wallNow(), w = 0;
  for (var i = 0; i < voices.length; i++) if (voices[i].endsAt > now) voices[w++] = voices[i];
  voices.length = w;
  live = w;
  return w;
}
function claim(prio, g) {
  if (sweep() < VOICE_CAP) return true;
  var worst = -1, wv = 1e9;
  for (var i = 0; i < voices.length; i++) {
    var v = voices[i];
    if (v.prio < prio && v.g < wv) { wv = v.g; worst = i; }
  }
  /* Never refuse the new one in favour of an old one of equal weight:
     the sound the player just caused is the one they are listening
     for. Only something genuinely less important gets stolen. */
  if (worst === -1) return false;
  try { voices[worst].kill(); } catch (e) {}
  voices.splice(worst, 1);
  live = voices.length; stolen++;
  return true;
}
function track(node, gainNode, prio, g, dur) {
  made++;
  var rec = {
    prio: prio, g: g, endsAt: wallNow() + (dur || 0.2),
    kill: function () {
      try {
        gainNode.gain.cancelScheduledValues(ctx.currentTime);
        gainNode.gain.setTargetAtTime(0, ctx.currentTime, 0.004);
      } catch (e) {}
      try { node.stop(ctx.currentTime + 0.03); } catch (e) {}
    }
  };
  voices.push(rec);
  live = voices.length; if (live > peak) peak = live;
  node.onended = function () {
    var at = voices.indexOf(rec);
    if (at !== -1) { voices.splice(at, 1); live = voices.length; }
    try { gainNode.disconnect(); } catch (e) {}
  };
  if (dur) { try { node.stop(ctx.currentTime + dur + 0.05); } catch (e) {} }
}

/*
 * PANNING, AND IT IS NOT A GARNISH.
 *
 * Per-channel stereo was the HuC6280's party trick -- independent
 * left/right attenuation per channel in 1.5dB steps, which the NES
 * could not do at all. So panning a PC Engine homage is era-correct.
 *
 * It is also the cheapest answer to density. Forty things at once mask
 * each other, and masking is a SPECTRUM problem, not a volume one --
 * turning everything down does not fix it. Two sounds in the same band
 * at opposite sides of the field are both audible where the same two in
 * the centre are mush. Panning by playfield x also means the player
 * hears WHERE, not only WHAT.
 *
 * Equal-power StereoPanner, never PannerNode: HRTF costs real CPU and
 * buys nothing for a flat table seen from above. Note also that old
 * Visual Pinball scripts raise pan to the tenth power -- do not copy
 * that; the engine itself undoes it, and real pan is near-linear in
 * table position.
 */
function panned(input, pan) {
  if (pan === undefined || pan === null || !ctx.createStereoPanner) return input;
  var p = ctx.createStereoPanner();
  p.pan.value = Math.max(-1, Math.min(1, pan));
  input.connect(p);
  return p;
}
var TW = 6.00;   /* table width; refreshed from the engine on attach */
function panAt(x) { return Math.max(-0.75, Math.min(0.75, (x / TW - 0.5) * 1.5)); }

/*
 * PITCH JITTER. The same voice retriggered twenty times is the
 * machine-gun artefact and it is what makes a busy table sound cheap. A
 * few percent of random detune per hit and the ear stops hearing "that
 * sound again" and starts hearing "lots of those".
 *
 * Applied to IMPACTS ONLY, never to anything carrying information: a
 * the multiplier award that drifts in pitch is one the player cannot learn.
 */
function jit(f, cents) {
  var c = cents === undefined ? 45 : cents;
  return f * Math.pow(2, (Math.random() * 2 - 1) * c / 1200);
}

/* ------------------------------------------------------------------ *
 * THE TWO PRIMITIVES
 * ------------------------------------------------------------------ */
function tone(o) {
  if (!ctx || off) return;
  var prio = o.prio || 5, peakG = o.g == null ? 0.2 : o.g;
  if (!claim(prio, peakG)) return;
  var t = ctx.currentTime + (o.at || 0);
  var osc = ctx.createOscillator();
  if (o.w && waves[o.w]) osc.setPeriodicWave(waves[o.w]); else osc.type = o.w || 'sine';
  osc.frequency.setValueAtTime(Math.max(20, o.f), t);
  /* Exponential, because pitch is logarithmic -- a linear glide spends
     most of its time in the top octave and sounds like a mistake. */
  if (o.f2 && o.f2 !== o.f) {
    osc.frequency.exponentialRampToValueAtTime(Math.max(20, o.f2), t + (o.pd || o.d));
  }
  var g = ctx.createGain();
  g.gain.setValueAtTime(0.0001, t);
  g.gain.exponentialRampToValueAtTime(Math.max(0.0002, peakG), t + Math.max(0.001, o.a || 0.003));
  /* exponentialRamp CANNOT reach zero -- it throws. The classic Web
     Audio trap. Ramp to a floor, then let the stop cut it. */
  g.gain.exponentialRampToValueAtTime(0.0001, t + Math.max(0.01, (o.a || 0.003) + (o.d || 0.1)));
  var tail = g;
  if (o.lp) {
    var f = ctx.createBiquadFilter();
    f.type = 'lowpass'; f.frequency.setValueAtTime(o.lp, t);
    if (o.lp2) f.frequency.exponentialRampToValueAtTime(Math.max(60, o.lp2), t + (o.d || 0.1));
    f.Q.value = o.q == null ? 0.7 : o.q;
    g.connect(f); tail = f;
  }
  osc.connect(g);
  panned(tail, o.pan).connect(o.bus || scoreBus);
  osc.start(t);
  var life = (o.a || 0.003) + (o.d || 0.1) + 0.02;
  osc.stop(t + life);
  track(osc, g, prio, peakG, (o.at || 0) + life);
}

function noise(o) {
  if (!ctx || off) return;
  var prio = o.prio || 5, peakG = o.g == null ? 0.2 : o.g;
  if (!claim(prio, peakG)) return;
  var t = ctx.currentTime + (o.at || 0);
  var src = ctx.createBufferSource();
  src.buffer = noiseBuf; src.loop = !!o.loop;
  var f = ctx.createBiquadFilter();
  f.type = o.type || 'bandpass';
  f.frequency.setValueAtTime(Math.max(40, o.f), t);
  if (o.f2) f.frequency.exponentialRampToValueAtTime(Math.max(40, o.f2), t + (o.fd || o.d));
  f.Q.value = o.q == null ? 1.0 : o.q;
  var g = ctx.createGain();
  g.gain.setValueAtTime(0.0001, t);
  g.gain.exponentialRampToValueAtTime(Math.max(0.0002, peakG), t + Math.max(0.0008, o.a || 0.001));
  g.gain.exponentialRampToValueAtTime(0.0001, t + Math.max(0.006, (o.a || 0.001) + o.d));
  src.connect(f); f.connect(g);
  panned(g, o.pan).connect(o.bus || mechBus);
  /* A random offset into the shared buffer, so two hits in one frame
     are not the identical waveform -- which reads as a flam, not two
     hits. This is what makes one buffer sound like many samples. */
  src.start(t, Math.random() * 1.5);
  var life = (o.a || 0.001) + o.d + 0.02;
  src.stop(t + life);
  track(src, g, prio, peakG, (o.at || 0) + life);
}

function duck(amount, hold, release) {
  if (!ctx) return;
  var t = ctx.currentTime;
  [scoreBus, musicBus].forEach(function (b) {
    var rest = (b === scoreBus) ? 0.85 : 0.55;
    b.gain.cancelScheduledValues(t);
    b.gain.setValueAtTime(b.gain.value, t);
    b.gain.linearRampToValueAtTime(amount, t + 0.03);
    b.gain.setValueAtTime(amount, t + 0.03 + (hold || 0.2));
    b.gain.linearRampToValueAtTime(rest, t + 0.03 + (hold || 0.2) + (release || 0.25));
  });
  /* The mechanical bus is NEVER ducked. The ball is still moving and
     the player is still responsible for it. */
}

/* ================================================================== *
 * THE ROLLING BALL -- one voice, for the life of the page
 * ================================================================== *
 * The cheapest big win in this file. A continuous speed-tracked rumble
 * is most of what makes a ball feel like a heavy object you are
 * responsible for rather than a sprite being moved, and it costs ONE
 * looping source created once and never again.
 *
 * ON THE CONTACT GATE, AND WHY THIS TABLE DOES NOT NEED ONE.
 *
 * Visual Pinball Engine gates its rolling loop on real supporting
 * contacts, so that "airborne balls, side walls, covers and captured
 * balls do not produce a rolling loop". I was going to port that and it
 * is wrong here. VPE simulates in three dimensions, where a ball on a
 * ramp genuinely leaves the surface. THIS IS A TOP-DOWN SIMULATION:
 * there is no Z, the ball is always on the playfield, and gravity is
 * the component along the slope. A contact test would be answering a
 * question the geometry cannot ask.
 *
 * The honest equivalent is the SHAFT. A deck is PLAY tall and then
 * there is SHAFT of nothing before the next one, and a ball crossing
 * that band is the one moment on this table when it really is falling
 * through air rather than rolling on wood. So the gate is a band of y,
 * it needs nothing from the engine, and a held ball is excluded because
 * an inactive body reports no velocity worth having.
 */
var rollSrc = null, rollG = null, rollLP = null, rollGrain = null;
function startRoll() {
  rollSrc = ctx.createBufferSource();
  rollSrc.buffer = noiseBuf; rollSrc.loop = true;
  rollLP = ctx.createBiquadFilter();
  rollLP.type = 'lowpass'; rollLP.frequency.value = 200; rollLP.Q.value = 0.6;
  var body = ctx.createBiquadFilter();
  body.type = 'peaking'; body.frequency.value = 95; body.Q.value = 0.8; body.gain.value = 7;
  rollG = ctx.createGain(); rollG.gain.value = 0.0001;
  rollSrc.connect(rollLP); rollLP.connect(body); body.connect(rollG);
  rollG.connect(mechBus);
  /* The mylar hiss, tapped off the SAME source so it is still one
     buffer and one voice, not two. */
  var hp = ctx.createBiquadFilter();
  hp.type = 'bandpass'; hp.frequency.value = 1700; hp.Q.value = 3.5;
  rollGrain = ctx.createGain(); rollGrain.gain.value = 0.0001;
  rollSrc.connect(hp); hp.connect(rollGrain); rollGrain.connect(mechBus);
  rollSrc.start(0);
}
function roll(speed, rolling) {
  if (!ctx || !rollG) return;
  var t = ctx.currentTime;
  if (rolling === false || off) speed = 0;
  /*
   * THE CURVES ARE MEASURED, NOT CHOSEN, and they are not the same
   * curve as impacts. Shipping Visual Pinball tables state them
   * outright: rolling gain goes as speed CUBED and rolling pitch as
   * speed SQUARED, while impact gain goes as speed squared with a
   * LINEAR pitch offset. Rolling is deliberately steeper, and that is
   * what makes a dawdling ball nearly silent instead of laying a
   * constant rumble under the whole game.
   *
   * QUANTISED TO AN INTEGER FIRST. That looks like a bug and is not: a
   * gain recomputed from a continuously varying float every frame is a
   * zipper. The real tables do the same.
   *
   * AND THE LOWPASS IS THE PART EVERYONE ELSE OMITS. Every VPX table
   * changes gain and pitch only, but the physical model of rolling
   * (van den Doel, Kry & Pai, "FoleyAutomatic", SIGGRAPH 2001) is a
   * surface profile played at a rate proportional to speed PLUS a
   * speed-dependent lowpass -- a ball bridges the small bumps and only
   * feels the long ones. It costs one BiquadFilterNode and it is the
   * difference between a ball rolling and a hiss getting louder.
   */
  var q = Math.floor(Math.max(0, speed));
  var s = Math.min(1, q / 45);
  rollG.gain.setTargetAtTime(0.0001 + s * s * s * 0.105, t, 0.05);
  rollGrain.gain.setTargetAtTime(0.0001 + s * s * s * 0.026, t, 0.05);
  rollLP.frequency.setTargetAtTime(170 + s * s * 1250, t, 0.06);
  rollSrc.playbackRate.setTargetAtTime(0.72 + s * s * 0.70, t, 0.08);
}

/* ================================================================== *
 * THE MECHANICAL LAYER
 * ================================================================== */

/*
 * THE FLIPPER HAS FOUR SOUNDS, NOT TWO.
 *
 * Two is what it looks like from the input side and it is wrong. Visual
 * Pinball Engine layers ATTACK and UP on a full actuation, substitutes
 * REFLIP when the button is hit again before the bat has returned, and
 * plays DOWN on release only after the bat has travelled far enough to
 * have somewhere to come back from.
 *
 * REFLIP is the one nobody implements and the one that matters. A
 * player cradling a ball and tapping for a short hop is reflipping
 * constantly; if every tap fires the full coil slam, the bottom of the
 * table becomes a machine gun and the player can no longer hear the one
 * thing they are listening for, which is whether they caught it.
 *
 * ATTACK is the coil inrush, broadband with no pitch at all. UP is the
 * bat arriving at its stop, a pitched thunk through three quarters of
 * an inch of plywood. Separately they are a click and a cardboard box.
 */
var flipState = [{ held: false, at: 0 }, { held: false, at: 0 }];
function flipper(on, side) {
  if (!ctx) return;
  var k = (side > 0) ? 1 : 0, s = flipState[k], now = ctx.currentTime;
  var pn = (side > 0) ? 0.30 : -0.30;
  if (on) {
    /* How far the bat had left to travel: a full stroke from rest is
       1, a reflip from a bat still mostly up is a fraction. */
    var tr = (s.held || (now - s.at) < 0.09) ? 0.3 : 1;
    s.held = true; s.at = now;
    noise({ type: 'bandpass', f: jit(1900, 90), q: 1.1, d: 0.028,
            g: 0.16 + 0.18 * tr, a: 0.0008, prio: 9, pan: pn });
    noise({ type: 'highpass', f: 4200, q: 0.7, d: 0.010, g: 0.12,
            a: 0.0005, prio: 9, pan: pn });
    tone({ w: 'triangle', f: jit(168) / (0.55 + 0.45 * tr), f2: 112, a: 0.001,
           d: 0.020 + 0.028 * tr, pd: 0.03, g: 0.07 + 0.13 * tr,
           bus: mechBus, prio: 9, pan: pn });
  } else {
    if (!s.held) return;
    s.held = false; s.at = now;
    /* The return spring. It matters far more than it sounds like it
       should: with no release the control reads as a toggle rather
       than as a button, and that is half of "I don't feel in control". */
    noise({ type: 'bandpass', f: jit(950, 70), q: 1.3, d: 0.035, g: 0.13,
            a: 0.001, prio: 8, pan: pn });
    tone({ w: 'triangle', f: 96, f2: 72, a: 0.001, d: 0.055, pd: 0.04,
           g: 0.09, bus: mechBus, prio: 8, pan: pn });
  }
}

/*
 * BALL ON A SURFACE. The difference between the materials is entirely
 * in the filter and the partials, not in the envelope.
 *
 *   WOOD   a low band and a pitched thunk: the playfield resonating.
 *   METAL  INHARMONIC partials. 2810 / 4127 / 6390 are multiples of
 *          nothing -- a harmonic stack at the same frequencies is a
 *          note, and a note is a bell, not a post.
 *   RUBBER a short downward pitch bend, because rubber is a spring and
 *          a spring detunes as it releases.
 */
function hit(mat, v, x) {
  if (!ctx) return;
  var n = Math.max(0, Math.min(1, (v || 20) / 38));
  var s = Math.max(0.10, n * n);          /* gain  ~ v^2 */
  var pch = 1 + n * 0.22;                 /* pitch ~ v, linear */
  var pn = (x === undefined) ? undefined : panAt(x);
  if (mat === 'metal') {
    var j = jit(1, 60) * pch;
    noise({ type: 'highpass', f: 4800, q: 0.7, d: 0.008, g: 0.20 * s, a: 0.0005, prio: 7, pan: pn });
    tone({ w: 'sine', f: 2810 * j, a: 0.001, d: 0.150, g: 0.075 * s, bus: mechBus, prio: 7, pan: pn });
    tone({ w: 'sine', f: 4127 * j, a: 0.001, d: 0.110, g: 0.050 * s, bus: mechBus, prio: 7, pan: pn });
    tone({ w: 'sine', f: 6390 * j, a: 0.001, d: 0.060, g: 0.028 * s, bus: mechBus, prio: 6, pan: pn });
  } else if (mat === 'rubber') {
    noise({ type: 'bandpass', f: jit(1200, 150) * pch, q: 1.0, d: 0.010,
            g: 0.14 * s, a: 0.0006, prio: 7, pan: pn });
    tone({ w: 'triangle', f: jit(190) * pch, f2: 128, a: 0.001, d: 0.075, pd: 0.055,
           g: 0.19 * s, bus: mechBus, prio: 7, pan: pn });
  } else {
    noise({ type: 'bandpass', f: jit(430, 120) * pch, q: 1.4, d: 0.030,
            g: 0.22 * s, a: 0.0008, prio: 7, pan: pn });
    tone({ w: 'triangle', f: jit(dk(118, 400)) * pch, f2: dk(92, 400), a: 0.001,
           d: 0.045, pd: 0.03, g: 0.16 * s, bus: mechBus, prio: 7, pan: pn });
  }
}

/*
 * THE KNOCKER, and it is the one sound here that players themselves
 * name as the best in pinball.
 *
 * A solenoid with a nylon-tipped plunger strikes a metal bracket
 * screwed to the side of the cabinet -- "the same design as the good
 * old chime unit, only the plunger moves vertically" -- and owners
 * deliberately leave the screws a little loose because it is LOUDER
 * that way. Players describe a "big loud THWACK" that makes "people's
 * heads turn".
 *
 * THREE RULES, ALL TEMPTING TO BREAK:
 *
 *   ONE VARIANT, NEVER RANDOMISED. Real sound packs carry thirteen
 *   metal-impact samples and eleven drains, and exactly ONE knocker.
 *   Being identical every time is part of its power. So there is no
 *   jitter anywhere in here.
 *
 *   NEVER LAYERED. It is the only thing happening at that instant and
 *   everything else ducks hard around it.
 *
 *   MONO AND CENTRED. It is the cabinet, not a thing on the playfield,
 *   so it has no position.
 *
 * Modern Stern machines replaced the real knocker with a sample to save
 * cost and the hobby treats that as a downgrade. It earns its one job.
 */
function knocker() {
  if (!ctx) return;
  duck(0.18, 0.15, 0.30);
  noise({ type: 'bandpass', f: 2300, q: 0.7, d: 0.016, g: 0.62, a: 0.0004, prio: 10 });
  noise({ type: 'highpass', f: 5200, q: 0.7, d: 0.006, g: 0.22, a: 0.0003, prio: 10 });
  tone({ w: 'triangle', f: 184, f2: 96, a: 0.001, d: 0.300, pd: 0.16,
         g: 0.40, bus: mechBus, prio: 10 });
  tone({ w: 'sine', f: 118, f2: 74, a: 0.002, d: 0.360, pd: 0.20,
         g: 0.26, bus: mechBus, prio: 10 });
}

function gate() {
  noise({ type: 'bandpass', f: 4200, q: 3.0, d: 0.008, g: 0.11, a: 0.0004, prio: 6 });
  noise({ type: 'bandpass', f: 3600, q: 3.0, d: 0.007, g: 0.07, a: 0.0004, at: 0.045, prio: 5 });
  noise({ type: 'bandpass', f: 4800, q: 3.0, d: 0.006, g: 0.05, a: 0.0004, at: 0.075, prio: 5 });
}

/* The plunger: a real one is near-silent, so this is honest invention.
   The pitch IS the power, because the power is the only decision the
   player gets before the ball is live. */
var plungeOsc = null, plungeG = null;
function plungerPull(p) {
  if (!ctx || off) return;
  if (!plungeOsc) {
    plungeOsc = ctx.createOscillator();
    plungeOsc.setPeriodicWave(waves.thin);
    plungeOsc.frequency.value = 110;
    plungeG = ctx.createGain(); plungeG.gain.value = 0.0001;
    plungeOsc.connect(plungeG); plungeG.connect(mechBus);
    plungeOsc.start();
    plungeG.gain.setTargetAtTime(0.055, ctx.currentTime, 0.03);
  }
  plungeOsc.frequency.setTargetAtTime(110 * st(p * 14), ctx.currentTime, 0.04);
}
function plungerStop() {
  if (!plungeOsc) return;
  var o = plungeOsc, g = plungeG;
  plungeOsc = null; plungeG = null;
  g.gain.setTargetAtTime(0.0001, ctx.currentTime, 0.02);
  o.stop(ctx.currentTime + 0.12);
}
function launch(power) {
  plungerStop();
  var p = Math.max(0, Math.min(1, power || 1));
  noise({ type: 'bandpass', f: 2400, q: 0.9, d: 0.030, g: 0.42, a: 0.0008, prio: 9 });
  tone({ w: 'sine', f: 78, f2: 42, a: 0.002, d: 0.100, pd: 0.07, g: 0.34,
         bus: mechBus, prio: 9 });
  noise({ type: 'bandpass', f: 1100, f2: 320, fd: 0.26, q: 2.2, d: 0.26,
          g: 0.10 + p * 0.12, a: 0.02, prio: 6 });
}

/* ================================================================== *
 * THE PLAYFIELD
 * ================================================================== */

/*
 * THE POP BUMPER, and the most important parameter in the file.
 *
 * A thumper is a hollow descending boing and a 25% pulse with an
 * exponential pitch sweep is almost exactly it. What makes the table
 * feel like it is responding to the PLAYER rather than to physics is
 * that the start pitch climbs a pentatonic ladder with the chain count.
 *
 * That is not a flourish, it is the oldest and clearest feedback device
 * in the medium, and a real machine was patched to add it: the Baywatch
 * 4.02 ROM notes read "the game now plays ASCENDING SOUNDS DEPENDING ON
 * HOW MANY DROPS ARE KNOCKED DOWN. Previously the game chose random
 * sounds." A shipping table replaced random reward noises with a pitch
 * ladder that encodes count, because the count is the information.
 *
 * NO JITTER ON THE PITCH HERE. The ladder IS the message; a bumper
 * whose pitch wobbles is a bumper whose ladder cannot be heard. Only
 * the noise transient is jittered.
 */
function bumper(step, x) {
  if (!ctx) return;
  /*
   * A pop bumper is a solenoid yanking a ring down onto the playfield,
   * so it is three things in ten milliseconds: the coil, the skirt
   * slapping the board, and the ring itself left singing.
   *
   * The combo climbs the RING by 3.2% a hit instead of walking a
   * pentatonic scale. Eight hits is a little over a tone in total --
   * enough that a long run audibly tightens, not enough to be a tune.
   */
  var k = Math.max(0, Math.min(10, step | 0));
  var pn = (x === undefined) ? undefined : panAt(x);
  thud({ f: 168, f2: 54, d: 0.105, g: 0.33, sf: 1500, slap: 0.75, prio: 8, pan: pn });
  metal({ f: dk(392, 900) * (1 + k * 0.032), d: 0.26, g: 0.15, n: 4,
          modes: PLATE, prio: 8, pan: pn });
}

/* Hard-panned to the rubber that fired: the player's hands are on two
   buttons and knowing WHICH side kicked is information they can act on. */
function sling(idx) {
  /* A kicker arm snapping out against a rubber: all attack, almost no
     ring, because the rubber damps the arm the instant it hits. */
  var pn = idx ? 0.55 : -0.55;
  noise({ type: 'bandpass', f: jit(2300, 110), q: 1.3, d: 0.013, g: 0.36,
          a: 0.0005, prio: 9, pan: pn });
  thud({ f: 196, f2: 74, d: 0.055, g: 0.24, slap: 0, prio: 8, pan: pn });
  metal({ f: 745, d: 0.085, g: 0.085, n: 3, modes: BAR, bright: 0.5,
          prio: 6, pan: pn });
}

/* A drop target is CONSUMED, so its note goes DOWN -- progress here is
   a bank emptying, and a falling series is what empty sounds like. */
function drop(i) {
  /* Punched down into the playfield and bottoming out: the strike,
     then the mechanism hitting its stop 24ms later. The bank emptying
     drops the pitch 5% a target -- a thing getting looser, which is
     what an emptying bank is. */
  var k = Math.max(0, Math.min(3, i | 0));
  noise({ type: 'bandpass', f: 3100, q: 2.4, d: 0.011, g: 0.30, a: 0.0005, prio: 8 });
  metal({ f: 560 * (1 - k * 0.05), d: 0.14, g: 0.12, n: 3, modes: BAR, prio: 7 });
  thud({ f: 128, f2: 62, d: 0.05, g: 0.17, sf: 700, slap: 0.6, at: 0.024, prio: 7 });
}

/* The bank clearing RESOLVES. Four notes down and then one that goes up
   and stays, because a reward that fades out reads as a failure. */
function bankDown() {
  /* The whole bank resetting: a reset motor running, three targets
     thrown back up, and a big plate left ringing under it. The reward
     is the RING, which outlasts the mechanism -- a thing that is still
     sounding after it has stopped moving reads as significant. */
  duck(0.5, 0.35, 0.35);
  servo({ type: 'lowpass', f: 420, f2: 1700, d: 0.20, q: 1.0, g: 0.20, a: 0.01, prio: 8 });
  [0, 0.055, 0.108].forEach(function (t, k) {
    thud({ f: 150 - k * 14, f2: 58, d: 0.07, g: 0.22, sf: 1300, slap: 0.6,
           at: t, prio: 7 });
  });
  metal({ f: dk(238, 600), d: 0.95, g: 0.165, n: 5, modes: PLATE,
          bright: 0.4, at: 0.10, prio: 8 });
}

/* S-K-U-L-L are scale degrees, so the number of letters collected is
   audible -- hitting them in order is a rising pentatonic run. */
var SKULL_DEGREE = { rib1: 0, rib2: 1, rib3: 2, jawL: 3, jawR: 4 };
function standup(id) {
  /* A steel tab on a spring. The five SKULL targets still differ --
     they have to, or collecting them tells you nothing -- but by 7%
     of tab length each rather than by scale degree, so it is five
     sizes of the same object instead of five notes of a melody. */
  var i = SKULL_DEGREE[id];
  if (i === undefined) i = 2;
  metal({ f: dk(835, 1900) * (1 - i * 0.07), d: 0.17, g: 0.135, n: 4,
          modes: BAR, bright: 1.2, prio: 7 });
}

/*
 * THE SPINNER, and the thing a naive implementation gets wrong.
 *
 * A spinner is not a sound, it is a RATE: discrete clicks slowing down
 * with the pitch climbing. The wrong way to build it is thirty play()
 * calls from the game loop, because then the rate depends on the frame
 * rate and a dropped frame is an audible stumble in the one sound whose
 * entire content is its timing. So the whole ladder is scheduled into
 * the audio clock in one go, from the tick count the physics already
 * worked out.
 */
function spinner(ticks) {
  /* A spinner is a RATE and nothing else, so it is now only the
     ratchet -- the melodic line that used to ride on top of it was the
     clearest piece of arcade left on the table. The pitch of the click
     still climbs as the vane slows, because the vane really does ring
     higher as it loses the ball's energy. */
  var n = Math.max(2, Math.min(34, ticks | 0));
  var t = 0, gap = 0.045;
  for (var i = 0; i < n; i++) {
    var k = i / n;
    noise({ type: 'bandpass', f: 2700 + k * 2300, q: 4.2, d: 0.006,
            g: 0.125 * (1 - k * 0.45), a: 0.0004, at: t, prio: 5 });
    metal({ f: (1180 + k * 420), d: 0.022, g: 0.05 * (1 - k * 0.5), n: 2,
            modes: BAR, bright: 0, at: t, prio: 4 });
    t += gap;
    gap *= 1.085;                   /* slowing, like a real reel */
  }
  /* A long spin ends on the vane settling, not on a fanfare. */
  if (n >= 18) metal({ f: dk(300, 700), d: 0.70, g: 0.14, n: 4, modes: PLATE,
                       bright: 0.4, at: t, prio: 7 });
}

function rollover(id) {
  /* A wire leaf switch flicking shut. It is the smallest event on the
     table and it should barely be a sound at all. */
  var i = (id === 'lane-s') ? 0 : (id === 'lane-k') ? 1 : 2;
  noise({ type: 'bandpass', f: 4300 - i * 300, q: 3.4, d: 0.005, g: 0.11,
          a: 0.0004, prio: 5 });
  metal({ f: 1580 * (1 - i * 0.05), d: 0.055, g: 0.055, n: 2, modes: BAR,
          bright: 0, prio: 5 });
}
function laneSet() {
  /* The set completing is a LATCH -- something heavy dropping into
     place and holding. One event, not an arpeggio of four. */
  thud({ f: 142, f2: 56, d: 0.09, g: 0.26, sf: 1200, slap: 0.7, prio: 8 });
  metal({ f: dk(348, 800), d: 0.62, g: 0.145, n: 4, modes: PLATE,
          bright: 0.5, at: 0.015, prio: 7 });
}

/* A capture is a SWALLOW, so the ball disappearing sounds like it went
   somewhere rather than like it stopped existing. */
function scoop() {
  /* The ball disappearing down a steel tube and being caught: bearing
     roar falling away, then the catch. The descending arpeggio that
     used to say "it went down" is replaced by the thing that actually
     says it, a filter closing. */
  servo({ type: 'lowpass', f: 1800, f2: 190, d: 0.24, q: 1.4, g: 0.26, a: 0.004, prio: 8 });
  thud({ f: 96, f2: 44, d: 0.16, g: 0.26, sf: 600, slap: 0.4, at: 0.14, prio: 8 });
  metal({ f: dk(188, 460), d: 0.55, g: 0.075, n: 3, modes: PLATE,
          bright: 0, at: 0.14, prio: 6 });
  duck(0.52, 0.45, 0.30);
}
function kickout() {
  noise({ type: 'bandpass', f: 1600, q: 0.8, d: 0.028, g: 0.48, a: 0.0008, prio: 9 });
  tone({ w: 'sine', f: 62, f2: 38, a: 0.002, d: 0.130, pd: 0.09, g: 0.36, bus: mechBus, prio: 9 });
  noise({ type: 'bandpass', f: 800, f2: 1900, fd: 0.14, q: 2.0, d: 0.16, g: 0.11, a: 0.01, prio: 6 });
}
function orbit() {
  /* A ball running a steel rail all the way round. What the ear
     actually hears is the rail's own resonance being dragged up and
     then released -- so: a bandpass riding up with the ball, and the
     rail ringing once it is gone. No notes. */
  servo({ f: 480, f2: 3100, d: 0.34, q: 3.0, g: 0.155, a: 0.03, prio: 7 });
  metal({ f: dk(262, 620), d: 0.80, g: 0.13, n: 4, modes: PLATE,
          bright: 0.3, at: 0.26, prio: 7 });
}

/* ================================================================== *
 * THE DECKS -- THE PIT, THE CRYPT, THE VAULT
 * ================================================================== */

/*
 * A FALL IS NOT A CRASH.
 *
 * A thud means damage, and falling a floor is a demotion, not a death.
 * So: a descending sweep with no transient at the front of it, air
 * under it, and a SOFT ARRIVAL -- a low note in the new deck's key at a
 * third of the volume, which says "you are here now" without saying
 * "you broke something".
 *
 * THE HARD RULE: the fall and the drain share no sound whatsoever. If a
 * demotion sounds like a death the player learns neither, and on this
 * table only THE PIT takes a ball -- so a fall from the Vault to the
 * Crypt must not feel like losing one.
 */
function fall(toDeck) {
  if (!ctx) return;
  var nd = Math.max(0, Math.min(DECK_ROOT.length - 1, toDeck));
  var from = DECK_ROOT[deck] * 4, to = DECK_ROOT[nd] * 4 * 0.5;
  /* Descending air and bearing noise with no transient at the front
     of it, and the new floor announced by a drone rather than a note. */
  servo({ type: 'lowpass', f: 2400, f2: 420, d: 0.46, q: 1.0, g: 0.20, a: 0.05, prio: 8 });
  tone({ w: 'sine', f: from * 0.5, f2: to * 0.5, a: 0.04, d: 0.44, pd: 0.40,
         g: 0.17, bus: mechBus, prio: 7 });
  noise({ type: 'bandpass', f: 900, f2: 260, fd: 0.40, q: 1.2, d: 0.42, g: 0.07, a: 0.06, prio: 5 });
  setDeck(nd);
  tone({ w: 'sine', f: DECK_ROOT[nd], a: 0.10, d: 0.60, g: 0.14, at: 0.42,
         bus: mechBus, prio: 7 });
}

/*
 * A CLIMB IS A REWARD, so it is the inverse and then some: brighter,
 * louder, and it RESOLVES onto a held note with a bell left ringing in
 * the new deck's key. A rise that fades out is an attempt; a rise that
 * lands on a sustained note is an arrival. Going up the Spire should
 * feel like the best thing that has happened this ball.
 */
function climb(toDeck) {
  if (!ctx) return;
  var nd = Math.max(0, Math.min(DECK_ROOT.length - 1, toDeck));
  var f = DECK_ROOT[deck] * 4;
  /* A lift arriving: shaft noise rising, a latch taking the weight,
     and the new floor's own plate left ringing over a drone. */
  servo({ f: 380, f2: 3200, d: 0.30, q: 2.6, g: 0.17, a: 0.03, prio: 7 });
  thud({ f: 148, f2: 52, d: 0.12, g: 0.26, sf: 1400, slap: 0.7, at: 0.22, prio: 8 });
  setDeck(nd);
  metal({ f: DECK_ROOT[nd] * 1.9, d: 1.05, g: 0.185, n: 5, modes: PLATE,
          bright: 0.5, at: 0.23, prio: 9 });
  tone({ w: 'sine', f: DECK_ROOT[nd], a: 0.06, d: 1.00, g: 0.14, at: 0.24,
         bus: mechBus, prio: 6 });
}

/* ================================================================== *
 * BULLETS -- counted, not played
 * ================================================================== *
 * At a forty-bullet cap, one tick per bullet is forty voices a second
 * of broadband hiss that masks every sound in the game carrying
 * information. Masking is a SPECTRUM problem, so turning them down does
 * not fix it.
 *
 * So bullets are counted. Every 90ms one voice fires whose brightness,
 * length and gain encode how many landed in that window. Forty becomes
 * about eleven voices a second and -- the part that matters -- it
 * sounds like a volley rather than like a fault.
 */
var bulletPend = 0, bulletTimer = null;
function bullet() {
  if (!ctx) return;
  bulletPend++;
  if (!bulletTimer) bulletTimer = global.setTimeout(flushBullets, 90);
}
function flushBullets() {
  bulletTimer = null;
  var n = bulletPend; bulletPend = 0;
  if (!n) return;
  var k = Math.min(1, n / 12);
  noise({ type: 'bandpass', f: jit(2600 + k * 2600, 200), q: 2.4 - k * 1.4,
          d: 0.008 + k * 0.020, g: 0.035 + k * 0.075, a: 0.0004, prio: 2,
          pan: (Math.random() * 2 - 1) * 0.6 });
  if (n > 4) {
    metal({ f: jit(2050, 140), d: 0.026, g: 0.035 * k, n: 2, modes: BAR,
            bright: 0, prio: 2, pan: (Math.random() * 2 - 1) * 0.6 });
  }
  if (bulletPend) bulletTimer = global.setTimeout(flushBullets, 90);
}

/* ================================================================== *
 * AWARDS -- the multiplier AND DIAMOND ARE IDENTITIES
 * ================================================================== *
 * These are the ONLY sounds here not transposed by deck and not
 * jittered. They are the two numbers the player is meant to learn, and
 * a cue that moves around cannot be learned. Everything else drifts;
 * these are the fixed points it drifts against.
 */
function bumpMult() {
  /* A ratchet taking up one more tooth and locking. It is still a
     FIXED identity -- never dk(), never jittered -- but the identity
     is now a mechanism rather than a three-note motif. */
  [0, 0.055, 0.110].forEach(function (t, k) {
    noise({ type: 'bandpass', f: 2900 + k * 260, q: 4.0, d: 0.008,
            g: 0.17, a: 0.0004, at: t, prio: 8 });
  });
  thud({ f: 112, f2: 52, d: 0.11, g: 0.21, sf: 900, slap: 0.5, at: 0.155, prio: 8 });
  metal({ f: 440, d: 0.46, g: 0.14, n: 4, modes: BAR, bright: 0.5,
          spread: 0, at: 0.155, prio: 8 });
}
function diamond() {
  var f = 1480;                                 /* FIXED. */
  /* A small bright chime, struck. Still FIXED -- no deck transpose,
     no jitter, no detune -- because it is an identity the player is
     meant to learn, and spread:0 is what keeps it identical. */
  metal({ f: f, d: 0.80, g: 0.17, n: 4, modes: BAR, bright: 1.1,
          spread: 0, prio: 8 });
}

function jackpot(n) {
  /* A struck plate the size of a door, and the stack climbs it by 6%
     a jackpot. The old version ran a five-note major arpeggio, which
     is the single most 1990s thing a pinball machine can do. */
  duck(0.45, 0.35, 0.4);
  var k = Math.min(4, n || 1);
  servo({ f: 700, f2: 4200, d: 0.20, q: 2.0, g: 0.24, a: 0.008, prio: 9 });
  thud({ f: 74, f2: 46, d: 0.30, g: 0.30, slap: 0, prio: 9 });
  metal({ f: DECK_ROOT[deck] * 1.9 * (1 + (k - 1) * 0.06), d: 0.90, g: 0.19,
          n: 5, modes: PLATE, prio: 9 });
}

function superJackpot() {
  /* The biggest thing the table owns, so it is the biggest OBJECT the
     table owns: a cathedral plate tolled three times, each strike
     lower than the last, over a sub that holds the whole way through.
     A rising pentatonic run used to live here; a bell that keeps
     getting deeper is more frightening and it is the right genre. */
  duck(0.12, 1.5, 0.9);
  tone({ w: 'sine', f: 46, a: 0.01, d: 1.9, g: 0.42, bus: mechBus, prio: 10 });
  servo({ type: 'lowpass', f: 260, f2: 6000, d: 0.60, q: 0.9, g: 0.28, a: 0.10, prio: 10 });
  [0, 0.42, 0.88].forEach(function (t, k) {
    thud({ f: 120 - k * 16, f2: 44, d: 0.22, g: 0.26, sf: 900, slap: 0.5,
           at: t, prio: 10 });
    metal({ f: 196 * (1 - k * 0.12), d: 1.5 - k * 0.1, g: 0.20, n: 5,
            modes: PLATE, bright: 0.5, at: t, prio: 10 });
  });
}

function multiball() {
  /* Three balls released is three RELEASES -- a trough coil firing
     three times, each one heavier, and the floor opening under them.
     What it lands on is a held low fifth rather than an organ triad:
     a sustained drone is atmosphere, an arpeggio is a jingle. */
  duck(0.3, 1.2, 0.6);
  for (var i = 0; i < 3; i++) {
    thud({ f: 158 - i * 10, f2: 50, d: 0.14, g: 0.28 + i * 0.03,
           sf: 1500, slap: 0.7, at: i * 0.30, prio: 9 });
    metal({ f: 430 - i * 22, d: 0.30, g: 0.12, n: 3, modes: BAR,
            at: i * 0.30, prio: 8 });
  }
  var f = DECK_ROOT[deck];
  tone({ w: 'sine', f: f, a: 0.05, d: 1.30, g: 0.20, at: 0.90, bus: mechBus, prio: 9 });
  tone({ w: 'sine', f: f * 1.4983, a: 0.06, d: 1.25, g: 0.13, at: 0.92, prio: 8 });
  tone({ w: 'sine', f: 56, a: 0.01, d: 1.20, g: 0.32, at: 0.88, bus: mechBus, prio: 9 });
}

/*
 * THE WARDEN COMES APART. "Audio should be a factor in making the
 * death and the resurrection more impactful. It needs to feel like an
 * event."
 *
 * Built as a DEMOLITION rather than as a hit, which is the difference
 * between a bumper and a boss: a hit is one transient, and a thing
 * being destroyed is a transient followed by a second of consequence.
 * Four layers, in the order the ear expects them --
 *
 *   the shear    a hard band of noise swept down, which is metal
 *                letting go rather than metal being struck
 *   the sub      58Hz dropping to 31 over most of a second, the part
 *                that is felt rather than heard; it is what makes a
 *                phone speaker sound like a bigger room
 *   the debris   eight short bandpassed cracks scattered across 0.6s,
 *                one per pop leaving the ring, pitched up as they get
 *                further out so they read as travelling
 *   the groan    a detuned pair an octave down, held, which is the
 *                thing itself rather than the wreckage
 *
 * It ducks hard and for a long time. Everything else on the table is
 * frozen anyway, so there is nothing for the mix to protect.
 */
function wardenDie() {
  if (!ctx) return;
  duck(0.5, 1.4, 0.8);
  noise({ type: 'bandpass', f: 2600, f2: 220, fd: 0.42, q: 0.8, d: 0.46,
          g: 0.60, a: 0.0006, prio: 10 });
  noise({ type: 'highpass', f: 6400, q: 0.7, d: 0.030, g: 0.34, a: 0.0004, prio: 10 });
  tone({ w: 'sine', f: 58, f2: 31, a: 0.002, d: 1.15, pd: 0.85,
         g: 0.46, bus: mechBus, prio: 10 });
  tone({ w: 'triangle', f: 132, f2: 44, a: 0.002, d: 0.70, pd: 0.42,
         g: 0.30, bus: mechBus, prio: 10 });
  for (var i = 0; i < 8; i++) {
    var t = 0.04 + i * 0.072;
    noise({ type: 'bandpass', f: 900 + i * 320, q: 4.5, d: 0.055 + (8 - i) * 0.004,
            g: 0.17, a: 0.0006, at: t, prio: 8 });
  }
  var f = DECK_ROOT[deck];
  [0, -1].forEach(function (c2, k) {
    tone({ w: 'sine', f: f * 0.5 * (1 + c2 * 0.004), a: 0.05, d: 1.05, g: 0.17,
           at: 0.10 + k * 0.02, bus: mechBus, prio: 9 });
  });
}

/*
 * AND IT PUTS ITSELF BACK TOGETHER. The exact inverse shape: where
 * the death opens with its loudest moment and decays, this one starts
 * at nothing and ARRIVES -- a rising sweep under a tightening stutter,
 * landing on one struck chord at the instant the pieces meet.
 *
 * The stutter accelerates, 0.13s between clicks down to 0.04, because
 * an accelerating rhythm is the oldest way there is to tell an ear
 * that something is about to happen. The landing is a fifth and an
 * octave over the deck's own root, so the resurrection resolves into
 * the key the floor is already playing in rather than announcing a
 * new one.
 */
function wardenRise() {
  if (!ctx) return;
  duck(0.45, 1.1, 0.7);
  noise({ type: 'bandpass', f: 180, f2: 2800, fd: 0.80, q: 1.4, d: 0.85,
          g: 0.26, a: 0.03, prio: 9 });
  tone({ w: 'sine', f: 34, f2: 72, a: 0.04, d: 0.86, pd: 0.70,
         g: 0.34, bus: mechBus, prio: 9 });
  var t = 0, gap = 0.13;
  while (t < 0.80) {
    noise({ type: 'bandpass', f: 1500 + t * 2600, q: 6.0, d: 0.030,
            g: 0.10 + t * 0.10, a: 0.0005, at: t, prio: 7 });
    gap *= 0.80; t += gap;
  }
  var f = DECK_ROOT[deck] * 2;
  [0, 7, 12].forEach(function (sm) {
    tone({ w: 'sine', f: f * st(sm), a: 0.004, d: 0.80, g: 0.21, at: 0.84,
           bus: mechBus, prio: 10 });
  });
  metal({ f: f, d: 1.20, g: 0.16, n: 5, modes: PLATE, bright: 0.6,
          at: 0.85, prio: 9 });
  noise({ type: 'bandpass', f: 2200, q: 0.9, d: 0.10, g: 0.30, a: 0.0006,
          at: 0.84, prio: 10 });
  tone({ w: 'sine', f: 62, a: 0.002, d: 0.70, g: 0.34, at: 0.84, bus: mechBus, prio: 10 });
}

function modeStart() {
  /* Something large being switched on. A breaker closing, then the
     room it powers coming up to speed underneath -- a drone that
     arrives rather than a four-note motif. */
  duck(0.3, 0.6, 0.5);
  servo({ type: 'lowpass', f: 5200, f2: 380, d: 0.24, q: 1.0, g: 0.24, a: 0.004, prio: 9 });
  thud({ f: 134, f2: 48, d: 0.13, g: 0.27, sf: 1100, slap: 0.6, prio: 9 });
  metal({ f: dk(226, 520), d: 0.55, g: 0.13, n: 4, modes: PLATE, bright: 0.4, prio: 8 });
  var f = DECK_ROOT[deck];
  tone({ w: 'sine', f: f, a: 0.18, d: 0.95, g: 0.15, at: 0.10, bus: mechBus, prio: 8 });
  tone({ w: 'sine', f: f * 1.1892, a: 0.22, d: 0.90, g: 0.075, at: 0.12, prio: 7 });
}
function modeDone() {
  /* Finished, not celebrated: two plates struck a beat apart, the
     second an octave down, and allowed to ring out together. */
  duck(0.35, 0.6, 0.5);
  [0, 0.17].forEach(function (t, k) {
    thud({ f: 126 - k * 18, f2: 46, d: 0.14, g: 0.22, sf: 1000, slap: 0.5,
           at: t, prio: 9 });
    metal({ f: dk(304, 700) * (k ? 0.5 : 1), d: 1.0, g: 0.165, n: 5,
            modes: PLATE, bright: 0.45, at: t, prio: 9 });
  });
}
/* A mode lost is UNRESOLVED and that is all it is. No fail fanfare: a
   loud failure sound is a reward for failing. The Baywatch ROM used a
   "quick descending" cue for a missed skill shot and nothing more. */
function modeLost() {
  /* Power dropping out of something. No fail fanfare, as before -- a
     filter closing on a drone says unresolved without rewarding it. */
  var f = DECK_ROOT[deck];
  tone({ w: 'sine', f: f, f2: f * 0.74, a: 0.02, d: 0.60, pd: 0.55, g: 0.13,
         bus: mechBus, prio: 6 });
  servo({ type: 'lowpass', f: 1400, f2: 260, d: 0.50, q: 0.9, g: 0.09, a: 0.04, prio: 5 });
}

function ballSave() {
  /* A gate throwing and the ball coming back: the one cue that should
     read as RELIEF, so it is warm and low rather than bright. */
  var f = DECK_ROOT[deck];
  thud({ f: 130, f2: 54, d: 0.10, g: 0.22, sf: 1000, slap: 0.6, prio: 8 });
  tone({ w: 'sine', f: f, a: 0.03, d: 0.55, g: 0.15, bus: mechBus, prio: 8 });
  tone({ w: 'sine', f: f * 1.4983, a: 0.04, d: 0.60, g: 0.095, at: 0.08, prio: 8 });
}
/* The ball-save ring is invisible to somebody watching a ball near the
   drain, so its expiry has to be heard. Three notes down. */
function saveExpiring() {
  /* Three taps on a shortening bar, each lower and deader than the
     last. It has to be heard over a ball near the drain without being
     mistaken for an award, which a descending metal tap manages and a
     descending melody does not. */
  [0, 0.13, 0.26].forEach(function (t, k) {
    metal({ f: 1240 * (1 - k * 0.14), d: 0.13 - k * 0.025, g: 0.12,
            n: 3, modes: BAR, bright: 0.8, at: t, prio: 7 });
  });
}

/*
 * THE DRAIN. It shares NOTHING with a fall.
 *
 * Everything ducks to silence in 60ms, and the silence IS the sound --
 * it is the one moment in the game when the table stops talking. Then
 * one low descending sweep and the dry rattle of the trough, and then
 * four hundred milliseconds of nothing before the bonus starts. That
 * gap is doing the work: it is the only rest the player's ears get, and
 * it is what makes the count-up that follows land.
 */
function drain() {
  if (!ctx) return;
  roll(0);
  var t = ctx.currentTime;
  [scoreBus, musicBus].forEach(function (b) {
    var rest = (b === scoreBus) ? 0.85 : 0.55;
    b.gain.cancelScheduledValues(t);
    b.gain.setValueAtTime(b.gain.value, t);
    b.gain.linearRampToValueAtTime(0.0001, t + 0.06);
    b.gain.setValueAtTime(0.0001, t + 1.4);
    b.gain.linearRampToValueAtTime(rest, t + 1.7);
  });
  tone({ w: 'triangle', f: 165, f2: 41, a: 0.006, d: 0.72, pd: 0.62, g: 0.28,
         bus: mechBus, lp: 900, lp2: 220, prio: 10 });
  noise({ type: 'lowpass', f: 1400, f2: 300, fd: 0.30, q: 0.8, d: 0.34, g: 0.12,
          a: 0.004, at: 0.10, prio: 8 });
  [0.30, 0.37, 0.46].forEach(function (at, k) {
    noise({ type: 'bandpass', f: 2600 - k * 500, q: 2.6, d: 0.012,
            g: 0.16 - k * 0.04, a: 0.0005, at: at, prio: 8 });
  });
}

function gameOver() {
  /* The machine shutting down: four plates struck slower and lower,
     then a drone settling to nothing. A descending square-wave line
     was the single most arcade-cabinet sound in the file and it was
     the last thing a player heard. */
  duck(0.2, 1.8, 1.0);
  [0, 0.28, 0.56, 0.84].forEach(function (t, k) {
    thud({ f: 118 - k * 14, f2: 42, d: 0.20, g: 0.20, sf: 820, slap: 0.4,
           at: t, prio: 9 });
    metal({ f: 212 * (1 - k * 0.09), d: 1.1, g: 0.135, n: 4, modes: PLATE,
            bright: 0.35, at: t, prio: 9 });
  });
  servo({ type: 'lowpass', f: 900, f2: 160, d: 1.10, q: 0.8, g: 0.10, a: 0.10,
          at: 1.0, prio: 7 });
  tone({ w: 'sine', f: 110, f2: 82, a: 0.05, d: 1.70, pd: 1.5, g: 0.15,
         at: 1.1, bus: mechBus, prio: 9 });
  tone({ w: 'sine', f: 55, a: 0.04, d: 1.9, g: 0.23, at: 1.1, bus: mechBus, prio: 9 });
}

/* ================================================================== *
 * THE CHAIN FUSE
 * ================================================================== *
 * Urgency, not a countdown. A countdown tells you how much time is left
 * and that requires counting, which requires looking; urgency tells you
 * how worried to be, which is continuous and needs no attention. Gorgar
 * (1979), the first talking pinball machine, had a heartbeat that sped
 * up as the ball stayed alive -- this is that, forty-seven years later.
 *
 * ONE VOICE, gated by a scheduled envelope ladder, not fourteen
 * one-shots a second. The rate and the pitch rise are both written into
 * the audio clock, so the acceleration is exact on a frame that drops.
 *
 * PROMINENCE SCALES WITH THE POT, and that rule decides whether anyone
 * keeps listening. If every chain sounds equally urgent the player
 * tunes it out inside three balls.
 */
var fuse = null;
function fuseStart(pot, links, window_) {
  if (!ctx || off) return;
  fuseCut();
  var W = window_ || 3.0;
  var norm = Math.min(1, Math.log(1 + pot / 4000) / Math.log(1 + 400000 / 4000));
  var g0 = 0.015 + 0.27 * norm;
  /* The chain length raises the fuse 6% a link instead of walking it
     up a pentatonic scale -- a tightening alarm, not a melody. */
  var base = DECK_ROOT[deck] * 2 * (1 + 0.06 * Math.max(0, Math.min(5, links - 1)));
  var t = ctx.currentTime;

  /*
   * A SAWTOOTH BEHIND A LOW FILTER, not a 12.5% pulse. This was the
   * last chiptune voice in the file and the most exposed one: it is
   * HELD, so there is nowhere for a square wave to hide. Filtered
   * saw at this pitch is an industrial alarm, which is what a fuse
   * burning down should be.
   */
  var osc = ctx.createOscillator();
  osc.type = 'sawtooth';
  osc.frequency.setValueAtTime(base, t);
  var env = ctx.createGain(); env.gain.value = 0.0001;
  var lp = ctx.createBiquadFilter();
  lp.type = 'lowpass'; lp.frequency.setValueAtTime(820, t); lp.Q.value = 2.2;
  osc.connect(lp); lp.connect(env); env.connect(scoreBus);
  osc.start(t);

  /* 3Hz while there is time, accelerating to 14Hz and rising a minor
     third across the last 40% of the window. */
  var calm = W * 0.6, at = 0;
  while (at < W) {
    var into = Math.max(0, (at - calm) / (W - calm));
    var rate = 3.0 + 11.0 * into, tt = t + at;
    env.gain.setValueAtTime(0.0001, tt);
    env.gain.exponentialRampToValueAtTime(g0 * (0.7 + 0.5 * into), tt + 0.004);
    env.gain.exponentialRampToValueAtTime(0.0001, tt + Math.min(0.055, 1 / rate * 0.6));
    osc.frequency.setValueAtTime(base * st(into * 3), tt);
    lp.frequency.setValueAtTime(1200 + into * 2600, tt);
    at += 1 / rate;
  }
  osc.stop(t + W + 0.4);
  fuse = { osc: osc, env: env, base: base, links: links };
}
/*
 * LOSING IT IS A CUT, NOT A SOUND.
 *
 * Cancel the schedule, ramp to zero over eight milliseconds -- short
 * enough to read as a stop, long enough not to click -- and never play
 * the resolve. Unresolved is what losing something sounds like, and a
 * fail jingle would be a reward for draining.
 */
function fuseCut() {
  if (!fuse) return;
  var n = fuse; fuse = null;
  var t = ctx.currentTime;
  try {
    n.env.gain.cancelScheduledValues(t);
    n.env.gain.setValueAtTime(n.env.gain.value, t);
    n.env.gain.linearRampToValueAtTime(0.0001, t + 0.008);
    n.osc.stop(t + 0.05);
  } catch (e) {}
}
/* Paying out RESOLVES: the fuse's own pitch arrives on the octave and
   the pot is paid as a fast ladder. */
function fusePay() {
  if (!fuse) return;
  var n = fuse; fuse = null;
  var t = ctx.currentTime;
  try {
    n.env.gain.cancelScheduledValues(t);
    n.env.gain.setValueAtTime(n.env.gain.value, t);
    n.env.gain.linearRampToValueAtTime(0.0001, t + 0.012);
    n.osc.stop(t + 0.06);
  } catch (e) {}
  /* The pot pays as a counter RUNNING -- mechanical ticks, not a
     ladder of notes -- and lands on one plate when it stops. */
  var f = n.base;
  thud({ f: 126, f2: 50, d: 0.12, g: 0.24, sf: 1200, slap: 0.6, prio: 8 });
  metal({ f: f * 0.5, d: 0.40, g: 0.14, n: 4, modes: PLATE, prio: 8 });
  var ticks = Math.min(16, 4 + n.links * 2);
  for (var i = 0; i < ticks; i++) {
    noise({ type: 'bandpass', f: 3100 + (i % 4) * 180, q: 4.4, d: 0.006,
            g: 0.085, a: 0.0004, at: 0.14 + i * 0.045, prio: 6 });
  }
  metal({ f: f, d: 0.80, g: 0.13, n: 4, modes: PLATE, bright: 0.5,
          at: 0.14 + ticks * 0.045, prio: 7 });
}

/* ================================================================== *
 * THE COUNT-UP -- the most important forty lines in the file
 * ================================================================== *
 * Three times a game, hands off the controls, eyes on the screen. It is
 * the only guaranteed moment of attention in a pinball game and the
 * only time the multiplier is legible.
 *
 * THE TICK'S PITCH AND BRIGHTNESS ARE SET BY the multiplier AND HELD FOR THE
 * WHOLE RUN. Not rising through the count -- a rising series says "this
 * is getting bigger", which is addition, and what this has to say is
 * "everything here was multiplied by this much". So the multiplier is a
 * TIMBRE the player comes to recognise, and the LENGTH of the run is
 * the size of the bonus.
 *
 * Two things make the mapping work where a raw frequency would not.
 *
 *   IT IS LOGARITHMIC AND BOUNDED. 1x to 99x maps onto two and a half
 *   octaves, because pitch is logarithmic and a linear map spends nine
 *   tenths of its range in the last octave and makes 99x a dog whistle.
 *
 *   IT IS SNAPPED TO THE SCALE. An arbitrary frequency is not
 *   memorable; a note is. Snapped, 19x and 20x are the same note, which
 *   is the right resolution -- nobody needs to hear 19 against 20, they
 *   need to hear 8 against 40.
 *
 * AND BRIGHTNESS CARRIES IT MORE THAN PITCH DOES, which is the part
 * worth defending hardest. Recognising an absolute pitch is a rare
 * skill; recognising that something is brighter than it was is
 * universal. So the harmonic count rises with the multiplier too, and that is
 * the channel most players will actually read.
 *
 *   the multiplier    Hz   partials  ticks  duration
 *      1x    330      2        21     1.50s
 *      4x    588      3        29     2.07s
 *     19x    989      5        38     2.71s
 *     99x   1762      5 odd    44     3.14s
 */
function multTone(c) {
  var cc = Math.max(1, Math.min(99, c || 1));
  var span = Math.log(cc) / Math.log(99);
  var want = 30 * span, best = PENT[0], bd = 1e9;
  for (var i = 0; i < PENT.length; i++) {
    var d = Math.abs(PENT[i] - want);
    if (d < bd) { bd = d; best = PENT[i]; }
  }
  return {
    f: 330 * st(best),
    w: span < 0.25 ? 'p2' : span < 0.5 ? 'p3' : span < 0.78 ? 'p4' : 'p5'
  };
}

/*
 * Returns the DURATION the engine should run the count-up for, so the
 * digits and the ticks are the same length by construction rather than
 * by two numbers agreeing.
 *
 * The whole ladder is scheduled into the audio clock in one call. It is
 * deterministic once the total and the multiplier are known, and
 * driving it from requestAnimationFrame instead would make a dropped
 * frame an audible stumble in the one sound whose entire content is its
 * timing.
 */
function countUp(total, playMult, lastBall) {
  if (!ctx) return 1.6;
  var tn = multTone(playMult);
  /* Length is the reward: ticks scale with the log of the total, so a
     big ball runs longer. Bounded, because an unbounded count-up on a
     huge score is a player sitting on their hands. */
  var ticks = Math.round(4 * Math.log(1 + Math.max(0, total) / 2000) / Math.log(2));
  ticks = Math.max(8, Math.min(44, ticks));
  var gap = 1 / 14, g = 0.15;                 /* rate is FIXED at 14Hz */

  duck(0.45, ticks * gap + 0.4, 0.4);

  for (var i = 0; i < ticks; i++) {
    var at = i * gap;
    /*
     * AND THIS TICK STAYS A SINGLE OSCILLATOR, which is the one place
     * the metal sweep was reverted.
     *
     * It was rebuilt as a struck tab and the audio harness rejected
     * it immediately: a modal hit emits four or five inharmonic
     * partials with their own detune, so one tick became five pitches
     * and a run became thirty. The harness's rule is that the count
     * must hold ONE pitch -- a pitch that climbs reads as addition,
     * and the bonus is multiplication.
     *
     * It is also not the sound he was objecting to. tn.w is p2 to p5,
     * which are mild harmonic stacks built by buildWaves, not the 25%
     * and 12.5% pulses; the chiptune in this file was `pulse`, `thin`
     * and the pentatonic scale under the playfield, and all of those
     * are gone. A bonus tally in a real machine IS a run of identical
     * electronic ticks.
     */
    tone({ w: tn.w, f: tn.f, a: 0.0015, d: 0.042, g: g, lp: 5200, prio: 10, at: at });
    /*
     * BALL THREE DOUBLES, AND DOUBLING IS AN OCTAVE.
     *
     * Not a volume change -- loud is "more of the same", and this is
     * not more of the same, it is twice. A square an octave below the
     * tick, under the whole run, is the only way to say that in one
     * channel, and it makes the last ball SOUND like the last ball
     * from the very first tick.
     */
    if (lastBall) {
      tone({ w: 'sine', f: tn.f * 0.25, f2: tn.f * 0.18, a: 0.002, d: 0.060,
             pd: 0.05, g: g * 0.75, bus: mechBus, prio: 10, at: at });
    }
  }
  /* IT HAS TO SOUND FINISHED. A count that merely stops reads as a
     cut-off and the player waits for something that is not coming. */
  var end = ticks * gap + 0.03;
  thud({ f: 132, f2: 52, d: 0.14, g: g * 1.5, sf: 1100, slap: 0.6, at: end, prio: 10 });
  metal({ f: tn.f * 0.5, d: 1.05, g: g * 1.5, n: 5, modes: PLATE,
          bright: 0.5, at: end, prio: 10 });
  if (lastBall) {
    tone({ w: 'sine', f: tn.f * 0.25, a: 0.02, d: 0.95, g: g * 1.1, at: end + 0.10,
           bus: mechBus, prio: 10 });
  }
  return ticks * gap + 0.14;
}

/* ================================================================== *
 * ATTACHING TO THE GAME
 * ================================================================== */

var G = null;                 /* the game, for frame() */
var T = null;                 /* its table constants */

function setDeck(d) {
  deck = Math.max(0, Math.min(DECK_ROOT.length - 1, d | 0));
}

/*
 * THE IMPACT LAYER LISTENS TO THE WORLD DIRECTLY.
 *
 * The engine emits no event for a plain ball-against-wall contact --
 * onHit() only queues the things that DO something -- so the material
 * layer has nowhere to hang off the event stream. It does not need one:
 * Planck supports more than one begin-contact listener (verified, both
 * fire), so this adds its own and leaves the engine's untouched.
 *
 * MATERIAL IS READ FROM THE FIXTURE'S RESTITUTION, NOT FROM A TAG LIST.
 * The restitution IS the material -- 0.86/0.90 is rubber, 0.32 metal,
 * 0.26 wood -- and a tag list would drift the moment the table grows a
 * new piece of geometry, which it has done repeatedly. This is the same
 * rule the renderer follows: read the physics, do not keep a second
 * description of it.
 */
function classify(fx) {
  var r = fx.getRestitution ? fx.getRestitution() : 0.26;
  if (r >= 0.60) return 'rubber';
  if (r >= 0.30) return 'metal';
  return 'wood';
}

PBAudio.attach = function (game) {
  if (!game || !game.world) return;
  G = game;
  T = game.constructor && game.constructor.T ? game.constructor.T : (global.Pinball ? global.Pinball.T : null);
  if (T && T.W) TW = T.W;

  game.world.on('begin-contact', function (contact) {
    if (!ctx || off) return;
    var fa = contact.getFixtureA(), fb = contact.getFixtureB();
    var ba = fa.getBody(), bb = fb.getBody();
    var da = ba.getUserData(), db = bb.getUserData();
    var ball = null, other = null, otherFx = null;
    if (da && da.tag === 'ball')      { ball = ba; other = bb; otherFx = fb; }
    else if (db && db.tag === 'ball') { ball = bb; other = ba; otherFx = fa; }
    if (!ball) return;
    if (otherFx.isSensor && otherFx.isSensor()) return;      /* lanes, scoops */

    var ud = otherFx.getUserData();
    var tag = ud && ud.tag;
    /* The things that have their own cue already: do not double up. */
    if (tag === 'bumper' || tag === 'sling' || tag === 'drop' || tag === 'standup') return;

    var ov = other.getLinearVelocity ? other.getLinearVelocity() : null;
    var v = ball.getLinearVelocity();
    var dx = v.x - (ov ? ov.x : 0), dy = v.y - (ov ? ov.y : 0);
    var speed = Math.sqrt(dx * dx + dy * dy);
    /* A graze is not a hit. Below this the table would chatter
       constantly as the ball rides a guide. */
    if (speed < 4.5) return;

    var mat = (tag === 'flipper') ? 'wood' : classify(otherFx);
    hit(mat, speed, ball.getPosition().x);
  });
};

/*
 * ONE ENGINE EVENT. Call from the top of Pinball.prototype.handle().
 *
 * It reads `game` for the state an event does not carry -- the chain
 * count for the bumper ladder, the multiplier for an award -- and never
 * writes to it.
 */
PBAudio.event = function (e, game) {
  if (!ctx || off || !e) return;
  var g = game || G;
  switch (e.type) {
    case 'launch':      launch(e.power); break;
    case 'autolaunch':  launch(1); break;
    case 'sling':       sling(e.idx); break;
    case 'bumper':
      /* The ladder climbs with the live chain, so a run of bumpers in
         one chain ascends and a cold nest does not. */
      bumper(g ? Math.min(7, g.chain || 0) : 0,
             e.x !== undefined ? e.x : undefined);
      break;
    case 'rollover':    rollover(e.id); break;
    case 'standup':     standup(e.id); break;
    case 'drop':        drop(3 - (e.left === undefined ? 3 : e.left)); break;
    case 'bankdown':    bankDown(); break;
    case 'spinner':     spinner(e.ticks); break;
    case 'scoop':       scoop(); break;
    case 'eject':       kickout(); break;
    case 'orbit':       orbit(); break;
    case 'bullet':      bullet(); break;
    case 'bulletfire':  bullet(); break;
    case 'climb':       climb(e.deck); break;
    case 'fall':        fall(e.deck); break;
    case 'modestart':   modeStart(); break;
    case 'wardenDie':   wardenDie(); break;
    case 'wardenRise':  wardenRise(); break;
    case 'multiball':   multiball(); break;
    case 'drain':       drain(); break;
    case 'knock':       knocker(); break;
  }
};

/*
 * THE CONTINUOUS LAYER. Call once per rendered frame, after tick().
 *
 * Everything here is state the engine already holds and does not emit:
 * how fast the ball is going, whether the chain window is closing, what
 * floor the player is on, whether the ball save is about to lapse. None
 * of it is an event, all of it is information the player needs, and all
 * of it is read-only.
 */
var lastChain = 0, lastSaveWarn = 0, lastDeck = -1, lastCarbon = 1, lastMB = false;
PBAudio.frame = function (game, dt) {
  if (!ctx || off) return;
  var g = game || G; if (!g) return;

  /* ---- the deck key ------------------------------------------- */
  var lo = null, fastest = 0, anyRolling = false;
  for (var i = 0; i < g.balls.length; i++) {
    var b = g.balls[i];
    if (b.isActive && !b.isActive()) continue;       /* held in a scoop */
    var p = b.getPosition(), v = b.getLinearVelocity();
    var sp = Math.sqrt(v.x * v.x + v.y * v.y);
    if (lo === null || p.y < lo) lo = p.y;
    /* THE SHAFT GATE. A deck is PLAY tall and then there is SHAFT of
       nothing. A ball inside that band is genuinely falling, not
       rolling, and it is the only place on this table where that is
       true -- so it is the whole of the contact test a top-down sim
       can honestly make. */
    if (T) {
      var intoDeck = p.y - Math.floor(p.y / T.PITCH) * T.PITCH;
      if (intoDeck <= T.PLAY) { anyRolling = true; if (sp > fastest) fastest = sp; }
    } else { anyRolling = true; if (sp > fastest) fastest = sp; }
  }
  roll(fastest, anyRolling);

  if (lo !== null && T) {
    var d = Math.floor(lo / T.PITCH);
    d = d < 0 ? 0 : (d > 2 ? 2 : d);
    /* fall()/climb() already moved the key; this catches every other
       way the active ball can change floor, such as a multiball drain
       leaving the survivor upstairs. */
    if (d !== lastDeck) { lastDeck = d; setDeck(d); }
  }

  /* ---- the plunger ---------------------------------------------- *
   * The pull is a rising tone whose PITCH IS THE POWER, because the
   * power is the only decision the player gets before the ball is live
   * and a meter they are not looking at cannot tell them about it. */
  if (g.plunger > 0) plungerPull(g.plunger);
  else if (plungeOsc && !g.plungerHeld) plungerStop();

  /*
   * ---- the chain fuse ------------------------------------------
   *
   * THE TICKING IS GONE, AND THE RESOLVE STAYS.
   *
   * fuseStart built a 3Hz pulse train accelerating to 14Hz, pitched
   * off DECK_ROOT so it rose a step per floor. On paper that is
   * Gorgar's heartbeat. In the hand it was "a ticking audio sound
   * that plays constantly through the level, and when you go to
   * another level it gets a little higher pitched -- really annoying
   * when you're trying to play."
   *
   * The reason it never stopped is in the rules, not the mixer: every
   * scoring event feeds the chain, and the window is 2.6 to 4.2
   * seconds. On a table where something is nearly always being hit,
   * "while a chain is running" is the same as "always", so the
   * urgency it was meant to carry had nothing to contrast against.
   * A sound that is always playing cannot mean anything is happening.
   *
   * fusePay stays. Cashing a chain is an EVENT and still resolves on
   * the octave; what has gone is the bed underneath it.
   */
  var chain = g.chain || 0;
  if (chain === 0 && lastChain > 0) {
    /* Paid or lost. The engine pays when the window lapses and loses on
       a drain, and those must not sound alike -- an absent resolve is
       what losing something sounds like. */
    if (g.balls.length === 0) fuseCut(); else fusePay();
  }
  lastChain = chain;

  /* ---- THE PLAY MULTIPLIER ---------------------------------------------------- */
  var cm = g.playMult || 1;
  if (cm > lastCarbon) bumpMult();
  lastCarbon = cm;

  /* ---- multiball ------------------------------------------------- */
  if (g.multiball && !lastMB) multiball();
  lastMB = !!g.multiball;

  /* ---- the ball save about to lapse ------------------------------ */
  var bs = g.ballSave || 0;
  if (bs > 0 && bs < 1.6 && g.clock - lastSaveWarn > 3) {
    lastSaveWarn = g.clock;
    saveExpiring();
  }
};

/* ================================================================== *
 * UNLOCK, MUTE, VOLUME
 * ================================================================== */

/*
 * UNLOCK FROM click OR touchend. NOTHING ELSE.
 *
 * WebKit's gesture list is explicit and short: touchend, click,
 * doubleclick, keydown. touchstart and pointerdown are NOT on it, so a
 * context unlocked from one of those is silently still suspended on an
 * iPhone -- the game ships, the owner plays it on his phone, and it
 * makes no sound with no error anywhere to say why.
 *
 * The game binds touchstart on the canvas for the flippers, which is
 * correct for latency and useless for unlocking. So this must be called
 * from a separate click/touchend handler, once.
 *
 * The silent-buffer kick is largely obsolete since Safari 16.4 but it
 * costs one voice and covers older WebKit, so it stays.
 */
PBAudio.unlock = function () {
  var c = boot(); if (!c) return;
  try { if (c.state === 'suspended') c.resume(); } catch (e) {}
  try {
    var s = c.createBufferSource();
    s.buffer = noiseBuf;
    var g = c.createGain(); g.gain.value = 0.0001;
    s.connect(g); g.connect(c.destination);
    s.start(0); s.stop(c.currentTime + 0.01);
  } catch (e) {}
};

/*
 * THE SILENT SWITCH IS LEFT ALONE BY DEFAULT.
 *
 * On iOS, Safari runs web audio under an ambient session, so with the
 * hardware mute switch on there is NO SOUND. That is not a bug in this
 * file and it is the single most common "my game is silent on iPhone"
 * report. Since Safari 16.4 it can be overridden -- but 'playback' also
 * ducks and interrupts whatever the player was listening to, and
 * somebody who flipped that switch meant it. So it is opt-in, and the
 * game offers it rather than assuming it.
 */
PBAudio.ignoreSilentSwitch = function (on) {
  try {
    if (global.navigator && 'audioSession' in global.navigator) {
      global.navigator.audioSession.type = on ? 'playback' : 'auto';
      return true;
    }
  } catch (e) {}
  return false;
};

function applyGain() {
  if (master) master.gain.setTargetAtTime(0.8 * (off ? 0 : vol), ctx.currentTime, 0.02);
}
PBAudio.mute = function (m) {
  if (m === undefined) return off;
  off = !!m;
  if (off) { roll(0); fuseCut(); }
  try { localStorage.setItem(KEY_M, off ? '1' : '0'); } catch (e) {}
  applyGain();
};
PBAudio.muted = function () { return off; };
PBAudio.volume = function (v) {
  if (v === undefined) return vol;
  vol = Math.max(0, Math.min(1, parseFloat(v) || 0));
  try { localStorage.setItem(KEY_V, String(vol)); } catch (e) {}
  applyGain();
};

/*
 * THE TAB GOING AWAY MUST RELEASE THE AUDIO HARDWARE. A suspended
 * context holds no render thread and no output device, and a
 * backgrounded game that keeps one is what iOS kills. The rolling voice
 * is the specific risk: it is a loop that never stops on its own.
 */
if (global.document && global.document.addEventListener) {
  global.document.addEventListener('visibilitychange', function () {
    if (!ctx) return;
    if (global.document.hidden) { roll(0); try { ctx.suspend(); } catch (e) {} }
    else { try { ctx.resume(); } catch (e) {} }
  });
}

/* Exposed for the harness, for an admin page, and for a bug report. */
PBAudio.stats = function () {
  return { live: live, peak: peak, stolen: stolen, made: made,
           buffers: noiseBuf ? 1 : 0, deck: deck,
           state: ctx ? ctx.state : 'none' };
};
PBAudio.setDeck = setDeck;
PBAudio.countUp = countUp;
PBAudio.knocker = knocker;
PBAudio.plungerPull = plungerPull;
PBAudio.flipper = flipper;
PBAudio.roll = roll;
PBAudio.hit = hit;
PBAudio.gate = gate;
PBAudio.jackpot = jackpot;
PBAudio.superJackpot = superJackpot;
PBAudio.diamond = diamond;
PBAudio.bumpMult = bumpMult;
PBAudio.modeDone = modeDone;
PBAudio.modeLost = modeLost;
PBAudio.ballSave = ballSave;
PBAudio.gameOver = gameOver;
PBAudio.boot = boot;

})(typeof window !== 'undefined' ? window : globalThis);
