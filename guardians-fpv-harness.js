/*
 * guardians-fpv-harness.js -- the tower view's projection, LIFTED OUT OF
 * guardians.php AND RUN.
 *
 * REQUESTED, as an experiment: "first person perspective with a field of
 * view. The hoard is coming over the horizon and is spread out. The view
 * is from inside the tower above the wall and the portal is in the
 * distance where the soldiers deploy out of it... an experimental
 * optional view in addition to the current battlefield. Off by default."
 *
 * WHY THIS IS RUN RATHER THAN READ. A projection is only ever wrong by
 * drawing the right things in the wrong places -- nothing throws, nothing
 * is missing, and the picture still looks like a picture. The three ways
 * to get it wrong here are all silent:
 *
 *   AN INVERSION. If size or height stops being monotonic in depth, a
 *   raider at the horizon can be drawn bigger, or lower, than one at the
 *   wall. That reads as the horde arriving backwards.
 *
 *   A HORDE THAT SHAKES. The sim has no sideways, so the spread is
 *   invented from the entity's id. Anything random per frame makes every
 *   attacker vibrate in place, which is the obvious way to write this and
 *   is checked by calling it repeatedly.
 *
 *   PAINTER'S ORDER. Sorted the wrong way, the distant half of the horde
 *   is drawn on top of the near half.
 *
 *   node guardians-fpv-harness.js
 */
'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('FAIL  ' + what); } }

const src = fs.readFileSync(path.join(__dirname, 'guardians.php'), 'utf8');

/* The maths, taken out of the page by its own markers. */
const a = src.indexOf('var FPV_W = 960');
const b = src.indexOf('  var PORTAL_X =', a);
ok(a !== -1 && b !== -1, 'the projection block could not be found in guardians.php');
const code = src.slice(a, b);
ok(code.indexOf('<?php') === -1, 'the block carries PHP, so this is not what the browser runs');

/*
 * A window with just enough in it. matchMedia is the only thing the lifted
 * block touches -- the reduced-motion read -- and it is answered both ways
 * further down, because which half of the damage feedback survives that
 * preference is itself a decision worth driving.
 */
function lift(reduced) {
  const sandbox = { Math, console };
  sandbox.window = { matchMedia: () => ({ matches: !!reduced }) };
  vm.createContext(sandbox);
  vm.runInContext(code, sandbox);
  return sandbox;
}
const sandbox = lift(false);
const { fpvAt, fpvLateral, fpvX, fpvScene, fpvAimLat, fpvAimStep, fpvAimPoint, fpvRay,
        FPV_BARREL_LEN,
        FPV_W, FPV_H, FPV_HORIZON, FPV_GROUND, FPV_STEP, FPV_BOLT_MS,
        FPV_BREACH_MS, FPV_TRAVERSE } = sandbox;

console.log('nearer is always bigger, and always lower');
/*
 * MONOTONIC, ACROSS THE WHOLE LINE. Checked at every step rather than at
 * the two ends: a curve that folds back in the middle passes an
 * ends-only check and draws a horde that grows as it retreats.
 */
let lastS = Infinity, lastY = Infinity, mono = true, monoY = true;
for (let i = 0; i <= 100; i++) {
  const p = fpvAt(i / 100);
  if (p.s >= lastS) mono = false;
  if (p.y >= lastY) monoY = false;
  lastS = p.s; lastY = p.y;
}
ok(mono, 'something further away is drawn the same size or larger than something nearer, so '
       + 'the horde reads as arriving backwards');
ok(monoY, 'something further away is drawn lower on screen than something nearer, which puts '
        + 'the back of the horde in front of the parapet');

console.log('\nthe wall is underfoot and the horizon is the horizon');
const near = fpvAt(0), far = fpvAt(1);
ok(Math.abs(near.s - 1) < 1e-9,
   'an entity at the wall is not drawn at full size, so the scale has no anchor');
ok(Math.abs(near.y - FPV_GROUND * FPV_H) < 1e-9,
   'the wall is not at ground level, so the nearest attacker floats');
ok(far.y > FPV_HORIZON * FPV_H && far.y < FPV_GROUND * FPV_H,
   'the horizon lands at ' + Math.round(far.y) + ', outside the ground plane entirely');
ok(far.y - FPV_HORIZON * FPV_H < (FPV_GROUND - FPV_HORIZON) * FPV_H * 0.15,
   'the far end does not get close to the horizon, so the field has no depth -- it is a row '
 + 'of things in slightly different sizes');
ok(far.s < 0.15,
   'a foe at the horizon is drawn at ' + far.s.toFixed(2) + ' of full size, which is not a '
 + 'speck coming over a hill');
/* NOTHING ABOVE THE HORIZON. The ground plane ends there; anything past it
   is in the sky. */
let sky = false;
for (let i = 0; i <= 200; i++) if (fpvAt(i / 200).y < FPV_HORIZON * FPV_H) sky = true;
ok(!sky, 'something on the ground plane draws above the horizon, which puts it in the sky');
/* And depth is clamped, or a foe spawned past 100 flies. */
ok(fpvAt(5).y === fpvAt(1).y && fpvAt(-3).y === fpvAt(0).y,
   'depth is not clamped, so a position outside 0..100 is drawn off the field');

console.log('\nthe horde spreads out, and holds still while it does');
/*
 * THE SIM HAS NO SIDEWAYS -- every entity is a point on one line -- so the
 * spread is invented from the id. It must be the SAME every frame.
 */
const once = [], twice = [];
for (let id = 0; id < 50; id++) { once.push(fpvLateral(id)); }
for (let id = 0; id < 50; id++) { twice.push(fpvLateral(id)); }
ok(once.every((v, i) => v === twice[i]),
   'the same attacker gets a different sideways offset on the next frame, so the whole horde '
 + 'vibrates in place. This is the obvious way to write it and the reason the offset is a '
 + 'hash of the id rather than a random number');
ok(once.every(v => v >= -1 && v <= 1), 'a lateral offset escaped -1..1');
ok(new Set(once.map(v => v.toFixed(3))).size > 30,
   'only ' + new Set(once.map(v => v.toFixed(3))).size + ' distinct offsets across fifty '
 + 'attackers, so the horde arrives in a few tidy columns rather than spread out');
/* THE LANE CONVERGES. Spread must shrink with distance or the far edge of
   the horde is wider than the near edge, which is the opposite of
   perspective. */
const wNear = Math.abs(fpvX(0, 1) - fpvX(0, -1));
const wFar  = Math.abs(fpvX(1, 1) - fpvX(1, -1));
ok(wFar < wNear * 0.2,
   'the lane is ' + Math.round(wFar) + 'px wide at the horizon against ' + Math.round(wNear)
 + 'px at the wall, so it barely converges and there is no vanishing point');
ok(Math.abs(fpvX(0.5, 0) - FPV_W / 2) < 1e-9,
   'an entity dead centre does not draw down the middle of the lane');
ok(fpvX(0, 1) > fpvX(0, -1), 'the lateral axis is mirrored');

console.log('\nfurthest drawn first, and only what is on the field');
const scene = fpvScene(
  [ { id: 1, pos: 10,  hp: 5, max: 5 },
    { id: 2, pos: 90,  hp: 5, max: 5 },
    { id: 3, pos: 50,  hp: 5, max: 5, tough: true },
    { id: 4, pos: 140, hp: 5, max: 5 } ],       /* not on the field yet */
  [ { slot: 0, pos: 30, hp: 3, max: 3 } ]);
ok(scene.length === 4,
   'the scene holds ' + scene.length + ' things: an attacker still outside the field was '
 + 'drawn, or a guardian was dropped');
ok(!scene.some(x => x.id === 4), 'an attacker that has not reached the field yet is drawn');
let order = true;
for (let i = 1; i < scene.length; i++) if (scene[i].d > scene[i - 1].d) order = false;
ok(order,
   'the scene is not sorted furthest-first, so the back of the horde is painted over the '
 + 'front of it');
ok(scene.some(x => x.foe === false) && scene.some(x => x.foe === true),
   'one side of the fight is missing from the view');
/* Guardian ids must not collide with foe ids, or a guardian inherits an
   attacker's sideways offset and the two sit on top of each other. */
const foeIds = scene.filter(x => x.foe).map(x => x.id);
const ourIds = scene.filter(x => !x.foe).map(x => x.id);
ok(!ourIds.some(i => foeIds.indexOf(i) !== -1),
   'a guardian shares an id with an attacker, so the two are given the same place in the '
 + 'lane and are drawn on top of each other');
ok(scene.filter(x => x.foe)[0].d > scene.filter(x => x.foe).slice(-1)[0].d,
   'depth is not derived from pos');
/* pos 0 is the wall and pos 100 is the horizon, not the other way round. */
const one = fpvScene([{ id: 9, pos: 0, hp: 1, max: 1 }], []);
ok(one[0].d === 0,
   'an attacker AT the wall is given depth ' + one[0].d + '. pos 0 is the wall you are '
 + 'standing on; reading the line the other way puts the whole siege in reverse');

console.log('\nthe cadence is the flat field\'s, not a new one');
/*
 * REQUESTED: "the cadence of everything should match the other
 * battlefield view." Every number is read out of the page's own CSS and
 * compared, so changing one without the other fails here rather than
 * showing the same attacker in two places at once.
 */
const css = src;
const foeTrans = /\.rg-foe \{[^}]*transition:left \.(\d+)s linear/.exec(css);
ok(foeTrans, 'the flat field\'s foe transition could not be read, so this comparison would '
           + 'pass on any value');
ok(foeTrans && FPV_STEP === parseInt(foeTrans[1], 10) * 100,
   'the tower view walks a step in ' + FPV_STEP + 'ms and the flat field glides in '
 + (foeTrans ? foeTrans[1] * 100 : '?') + 'ms, so the same attacker is in two different '
 + 'places in the two views at the same instant');
const tr = /animation:rg-tracer \.(\d+)s linear/.exec(css);
ok(tr, 'the flat field\'s tracer timing could not be read');
ok(tr && FPV_BOLT_MS === parseInt(tr[1], 10) * 10,
   'tower fire flies for ' + FPV_BOLT_MS + 'ms here and ' + (tr ? tr[1] * 10 : '?')
 + 'ms in the flat field, so one shot is two different shots');
const br = /animation:rg-breached ([\d.]+)s/.exec(css);
ok(br && FPV_BREACH_MS === Math.round(parseFloat(br[1]) * 1000),
   'the breach pulse is ' + FPV_BREACH_MS + 'ms here against ' + (br ? br[1] : '?')
 + 's in the flat field, so the two throb out of step');
/* LINEAR, not an ease. An exponential lerp lags and never arrives. */
ok(/from \+ \(it\.d - from\) \* k/.test(css),
   'the interpolation is not a straight linear walk from the last step to this one, which is '
 + 'the one thing `transition: left .1s linear` actually does');
ok(/\(now - fpvStepAt\) \/ FPV_STEP/.test(css),
   'the walk is not measured against the step it belongs to, so it drifts from the field');

console.log('\nthe turret points at the crowd, not down the middle');
/*
 * REQUESTED: "the tower shots should go out in different directions
 * depending on the majority of the hoard on the field."
 */
ok(fpvAimLat([]) === 0,
   'with nothing on the field the turret does not point straight ahead');
/* A crowd on one side must pull the aim to that side. Built from ids whose
   lateral offsets are known, rather than asserting a magic number. */
const left  = [], right = [];
for (let id = 0; id < 400 && (left.length < 8 || right.length < 8); id++) {
  const l = fpvLateral(id);
  if (l < -0.5 && left.length  < 8) left.push({ id, pos: 40 });
  if (l >  0.5 && right.length < 8) right.push({ id, pos: 40 });
}
ok(left.length === 8 && right.length === 8, 'could not build the test crowds');
ok(fpvAimLat(left) < -0.4,
   'a horde massed on the left pulls the aim to ' + fpvAimLat(left).toFixed(2)
 + ', so the turret fires down the middle while they come up one side');
ok(fpvAimLat(right) > 0.4, 'a horde massed on the right does not pull the aim right');
ok(Math.abs(fpvAimLat(left.concat(right))) < 0.25,
   'a horde split evenly does not average out to roughly straight ahead');
/*
 * WEIGHTED BY NEARNESS. A wall is defended against what is about to reach
 * it, so eight attackers at the gate must outweigh eight at the horizon.
 */
const nearLeft = left.map(f => ({ id: f.id, pos: 5 }));
const farRight = right.map(f => ({ id: f.id, pos: 95 }));
ok(fpvAimLat(nearLeft.concat(farRight)) < -0.2,
   'an equal number near the wall and far away average out, so the turret ignores what is '
 + 'about to reach it in favour of a headcount');
ok(fpvAimLat([{ id: 1, pos: 140 }]) === 0,
   'an attacker that has not reached the field yet is already being aimed at');

console.log('\nand the turret has mass: it accelerates, settles, never overshoots');
/*
 * REPORTED: "the panning needs to be smoother. It's too jerky. The fps
 * view needs to feel fluid to be believable."
 *
 * THE FRAME RATE WAS NEVER THE PROBLEM. fpvAimPoint() reads S.foes,
 * which only changes on a simulation tick, so the bearing the turret
 * WANTS is a staircase at 10Hz -- and the old traverse walked toward it
 * at a constant rate and then STOPPED DEAD on arrival. Start, stop,
 * start, stop: every individual step smooth, the whole thing juddering.
 *
 * A critically damped spring is a low-pass on that staircase AND has no
 * dead stop, which is why it answers both halves. The checks below are
 * about the SHAPE of the motion, which is the thing that was wrong.
 */
function spring(hz, x0, target, frames, ms) {
  const sb = lift(false);
  const st = { x: x0, v: 0, hz: hz };
  const out = [];
  for (let i = 0; i < frames; i++) out.push(sb.fpvSpring(st, target, ms || 16, -1, 1));
  return out;
}
const YAW_HZ = parseFloat(/var FPV_YAW_HZ   = ([\d.]+);/.exec(css)[1]);

/* It moves, both ways. */
ok(spring(YAW_HZ, 0, 1, 1)[0] > 0, 'the turret will not swing right');
ok(spring(YAW_HZ, 0, -1, 1)[0] < 0, 'the turret will not swing left');
/* At rest on target it stays there. */
ok(spring(YAW_HZ, 0.5, 0.5, 20).every(v => Math.abs(v - 0.5) < 1e-9),
   'a turret already on target drifts off it');

/*
 * NO OVERSHOOT. Critically damped means it eases in and stops; an
 * underdamped spring would hunt either side of the bearing, which on a
 * tower reads as the whole world wobbling.
 */
const sweep = spring(YAW_HZ, -1, 1, 600);
ok(sweep.every(v => v <= 1 + 1e-9),
   'the turret overshoots its bearing, so the field swings past and comes back -- a heavy '
 + 'thing does not hunt');
ok(Math.abs(sweep[sweep.length - 1] - 1) < 0.02, 'the turret never arrives at its bearing');

/*
 * AND NO DEAD STOP, which is the half that actually read as jerky. A
 * constant-rate walker arrives at full speed and is motionless the next
 * frame: the last delta before arrival is the whole step and the one
 * after is zero. A spring's deltas decay smoothly into the target.
 */
const d = [];
for (let i = 1; i < sweep.length; i++) d.push(sweep[i] - sweep[i - 1]);
const peak = Math.max.apply(null, d), at = d.indexOf(peak);
let worst = 0;
for (let i = at + 1; i < d.length; i++)
  if (d[i - 1] > 1e-6) worst = Math.max(worst, 1 - d[i] / d[i - 1]);
ok(worst < 0.25,
   'the swing loses ' + Math.round(worst * 100) + '% of its speed in a single frame, which '
 + 'is a dead stop rather than a settle -- the thing that read as jerky');

/*
 * THE STAIRCASE ITSELF. Driven with a target that jumps ten times a
 * second, the way the real one is, the output must stay continuous.
 */
(function () {
  const sb = lift(false);
  const st = { x: 0, v: 0, hz: YAW_HZ };
  const xs = [];
  for (let f = 0; f < 300; f++) {
    /* a new bearing every 6 frames ~= every sim tick at 60fps */
    const target = (Math.floor(f / 6) % 2) ? 0.6 : -0.6;
    xs.push(sb.fpvSpring(st, target, 16, -1, 1));
  }
  let maxJerk = 0;
  for (let i = 2; i < xs.length; i++)
    maxJerk = Math.max(maxJerk, Math.abs((xs[i] - xs[i - 1]) - (xs[i - 1] - xs[i - 2])));
  ok(maxJerk < 0.01,
     'against a target that jumps every sim tick the bearing changes speed by ' +
     maxJerk.toFixed(4) + ' lane units in one frame, which is visible as a judder');
})();

/* Settling is in a believable band: not a snap, not a minute. */
const t90 = spring(YAW_HZ, 0, 1, 600).findIndex(v => v > 0.9) * 16;
ok(t90 > 250 && t90 < 2500,
   'the turret reaches most of a full sweep in ' + t90 + 'ms, which is either a snap or so '
 + 'slow it never faces the fight');

/*
 * A LONG FRAME MUST NOT FLING IT. The explicit form of this integration
 * goes unstable when dt is large, and dt IS large whenever the tab has
 * been in the background.
 */
ok(spring(YAW_HZ, 0, 1, 40, 5000).every(v => v >= -1 && v <= 1),
   'a very long frame -- a backgrounded tab -- throws the turret out of its own range');
ok(/Math\.min\(0\.05, \(ms \|\| 16\) \/ 1000\)/.test(css),
   'the timestep is not clamped, so one long frame can make the spring explode');
ok(/st\.v \+=[\s\S]{0,120}?st\.x \+= st\.v \* dt;/.test(css),
   'the integration updates position before velocity, which is the explicit form and goes '
 + 'unstable on a long frame');

/* Elevation gets its own, slightly quicker, because it moves less mass. */
ok(/var FPV_PITCH_HZ = ([\d.]+);/.test(css),
   'elevation has no spring of its own, so it snaps while the bearing eases');
ok(parseFloat(/var FPV_PITCH_HZ = ([\d.]+);/.exec(css)[1]) > YAW_HZ,
   'elevation is not quicker than the bearing, though it swings far less mass');
ok(/fpvBarrel  = fpvSpring\(fpvYaw,   aimP\.lat, ms, -1, 1\);/.test(css)
   && /fpvBarrelD = fpvSpring\(fpvPitch, aimP\.d,   ms,  0, 1\);/.test(css),
   'the turret is not actually driven by the springs');

console.log('\ntaking damage is felt, and reduced motion keeps the half that informs');
ok(/fpvHit\(!!f\.tough\)/.test(css),
   'nothing tells the view the wall was hit, so it never flashes');
/* The wall's damage is computed once as `hit` and spent by the wall, the
   shield and the armor alike, so this anchors on the subtraction rather
   than on the arithmetic that produced it. */
ok(/S\.hp -= hit;\s*\n[\s\S]{0,400}?fpvHit\(/.test(css),
   'the flash is not driven from the moment the wall actually loses health');
ok(/var hit = Math\.round\(\(f\.tough \? 12 : 5\) \* LEAK_MUL\);/.test(css),
   'the breach damage is not taken from LEAK_MUL, so the wave-length tuning and what a '
 + 'leak costs have come apart');
/*
 * THE STREAK IS DRAWN FROM THE SHOT, not from an attacker crossing the
 * Portal.
 *
 * REPORTED as a question that revealed the picture was lying: "if the
 * tower hits harder but only fires when the enemy gets past the portal,
 * how does that hurt the enemies deploying a volley early?" It does not
 * only fire there -- it fires every six ticks at the nearest attacker at
 * any distance -- but the only fire ever DRAWN was one edge-triggered
 * flash per attacker at the Portal mark, so the Portal read as the
 * Tower's range. About a third of the real shots were visible, all of
 * them bunched on one line.
 */
ok(/if \(target\.pos <= 100\) \{ tracer\(target\.pos\); fpvFire\(\); \}/.test(css),
   'the tower fire is not drawn from the shot that was actually taken, so the picture does '
 + 'not show where or how often the Tower really fires');
ok(/target\.hp -= towerDamage\(\);[\s\S]{0,900}?tracer\(target\.pos\)/.test(css),
   'the streak is drawn somewhere other than the firing block, so it can show a shot that '
 + 'did not happen or miss one that did');
ok(!/wasBeyondPortal/.test(css),
   'the Portal-crossing flash is still there. It was the ONLY tower fire anybody saw, which '
 + 'made the Portal look like the Tower\'s range and made volleys look wasted until '
 + 'something crossed the line');
ok(/tracer\(target\.pos\); fpvFire\(\);/.test(css),
   'the two views do not fire from the same event, so one shows a shot the other does not');
/*
 * THE SHAKE IS WHAT REDUCED MOTION TAKES, AND THE FLASH IS WHAT IT KEEPS.
 * A shaking viewport is the thing that makes people ill; the red wash is
 * information, and dropping it would leave somebody who asked for less
 * movement with no idea they were being hit.
 */
ok(/if \(!FPV_REDUCED\) fpvShake/.test(css),
   'the shake is not gated on prefers-reduced-motion, so a viewport lurches for somebody who '
 + 'asked it not to');
ok(/fpvFlash = Math\.min\(1, fpvFlash \+/.test(css)
   && !/if \(!FPV_REDUCED\) fpvFlash/.test(css),
   'the flash is suppressed for reduced motion too, which leaves that player with no signal '
 + 'at all that the wall is being hit');
const red = lift(true);
ok(red.FPV_REDUCED === true && sandbox.FPV_REDUCED === false,
   'the reduced-motion preference is not actually read, so the gate above is inert');
/* Impulses must fall to zero on their own: a flag someone forgets to clear
   leaves the screen red for the rest of the run. */
ok(/fpvFlash = Math\.max\(0, fpvFlash - decay\)/.test(css)
   && /fpvShake = Math\.max\(0, fpvShake - decay\)/.test(css),
   'the hit effects are flags rather than decaying impulses, so one missed reset leaves the '
 + 'view red or shaking for the rest of the siege');
ok(/var decay = ms \/ FPV_BOLT_MS;/.test(css),
   'the decay is not tied to the shared .26s rhythm, so a hit and a shot run at different '
 + 'speeds');
/* THE SHAKE IS THE CAMERA. Shaking the contents inside a steady frame
   reads as the world wobbling in a window. */
ok(/var shk = fpvShake \* fpvShake;[\s\S]{0,320}?if \(shk > 0\) \{[\s\S]{0,200}?g\.translate\(/
     .test(css),
   'the shake does not move the camera, so the parapet stays rock steady while the field '
 + 'jumps around behind it');
/* AND IT MOVES THE CAMERA BEFORE THE WORLD IS DRAWN. A translate issued
   after the field is painted shakes nothing. */
ok(css.indexOf('g.translate((Math.random()') < css.indexOf('g.clearRect(-FPV_BLEED'),
   'the camera is shaken after the frame is painted, so the shake does nothing at all');

console.log('\nit reads as a weapon being held, not one bolted down');
/*
 * REPORTED, twice. First: "the turret moves like the hand on a clock. It
 * does not project a realistic angle or match the angle the bullets are
 * flying at." Then, after it was projected properly but still looked
 * wrong: "the turret barrel still looks like it's angling upward
 * compared to the land horizon", and "the player would be holding and
 * aiming the turret. So it should be more in line with the player's
 * vision, not an accessory."
 *
 * Three separate faults, and the checks below pin each of them.
 */
function muzzleAt(lat, d) {
  const sb = lift(false);
  sb.fpvBarrel = lat; sb.fpvBarrelD = d;
  return sb.fpvMuzzle();
}
const hyPx = FPV_HORIZON * FPV_H, gunY = FPV_GUN_Y_OF(css) * FPV_H;
function FPV_GUN_Y_OF(c) { return parseFloat(/var FPV_GUN_Y = ([\d.]+);/.exec(c)[1]); }

/*
 * ONE: IT MUST NOT CLIMB. The muzzle used to sit on the GROUND PLANE at a
 * depth that scaled with the aim -- so as the aim reached out, the ground
 * rose toward the horizon and dragged the muzzle up with it. Measured at
 * the time: 47% of the way to the horizon aiming near, 72% aiming far.
 * That is a mortar.
 */
/*
 * THE HONEST CONSTRAINT IS WHERE THE MUZZLE SITS, not how long the
 * barrel is on screen. The original complaint was a barrel ANGLING UP --
 * which it was, because the muzzle rode the ground plane toward the
 * horizon. Now that the barrel is centred and tapers ten to one, length
 * reads as depth rather than elevation; what must never happen is the
 * mouth drifting up into the sky.
 */
[0.2, 0.55, 0.95].forEach(function (d) {
  const below = (muzzleAt(0, d).y - hyPx) / ((FPV_GROUND - FPV_HORIZON) * FPV_H);
  ok(below > 0.25,
     'aimed at depth ' + d + ' the mouth sits only ' + Math.round(below * 100) + '% of the '
   + 'ground band below the horizon, so the barrel is pointing at the sky');
  ok(below < 0.95,
     'aimed at depth ' + d + ' the mouth is practically on the breech, so there is no barrel '
   + 'to see');
});
/* The barrel is a FIXED length in the world: it must not grow as the
   target recedes, which is what put it into the steep part of the
   projection. */
ok(muzzleAt(0, 0.2).d === muzzleAt(0, 0.95).d,
   'the barrel gets longer as the aim reaches further out, so it grows into the part of the '
 + 'projection where perspective is steepest');
/* It still ELEVATES a little with the aim, which is what a gun does. */
ok(muzzleAt(0, 0.95).y < muzzleAt(0, 0.2).y,
   'the barrel does not elevate at all as the aim reaches out, so depth is no part of the '
 + 'angle');

/*
 * TWO: YOU ARE SITTING IN IT, LOOKING DOWN IT. Settled after two wrong
 * readings -- a pintle gun rising out of the bottom middle (you standing
 * beside it) and a weapon slung in from the lower right (you carrying
 * it). It is neither: "the player sits inside and controls/rotates from
 * within the tower... the barrel as if it's in their line of sight."
 *
 * So the barrel IS the eyeline. Centred, and the depth comes from the
 * TAPER rather than from any angle.
 */
const gunX = parseFloat(/var FPV_GUN_X = ([\d.]+);/.exec(css)[1]);
ok(Math.abs(gunX - 0.5) < 0.02,
   'the barrel is off to one side, so it reads as a gun beside you or carried by you rather '
 + 'than one you are sitting behind and looking along');
ok(FPV_GUN_Y_OF(css) > 1,
   'the breech is inside the frame, so it sits in the middle of the view instead of being '
 + 'just below it where your own gun would be');
/* THE TURRET AROUND YOU. Without it the barrel floats in the open and
   the one thing asked for -- being INSIDE something -- is missing. */
/*
 * THE SHELL, not just a lip. "The turret sits inside of a modern shell
 * with a viewport. The lip should not just be on the bottom, it should
 * be on the left/right/top with a stylized shape."
 *
 * Drawn as the NEGATIVE of the aperture -- the whole canvas minus the
 * slot, filled evenodd -- so the plate is whatever the slot is not and
 * the two cannot disagree about where the edge is. Four separate bars
 * would seam at the corners and could not take an angled shape.
 */
ok(/function fpvViewport\(g\)/.test(css),
   'there is no armoured shell around the view, so the barrel hangs in open air and you are '
 + 'not inside anything');
ok(/g\.fill\('evenodd'\)/.test(css),
   'the surround is not cut from the plate as a negative, so the slot and the armour can '
 + 'disagree about where the edge is');
ok(/function aperture\(\)/.test(css) && (css.match(/aperture\(\);/g) || []).length >= 3,
   'the aperture is described more than once rather than reused, so the plate, the bevel and '
 + 'the shadow can drift apart');
/* A lip on all four sides, not only the bottom. */
ok(/var L = FPV_W \* 0\.035, R = FPV_W - L;/.test(css),
   'the slot has no left and right lip, so the shell is open at the sides');
ok(/var T = FPV_H \* [\d.]+, B = FPV_H \* [\d.]+;/.test(css),
   'the slot has no top lip');
/* ANGLED, which is the whole of "modern and edgy": cut corners are what
   make armour read as armour rather than as a picture frame. */
ok(/var cx = FPV_W \* 0\.10, cy = FPV_H \* 0\.17;/.test(css),
   'the aperture has square corners, so it is a picture frame rather than an armoured slot');
ok(/fpvViewport\(g\);/.test(css), 'the shell is never drawn');
/* THE GRIP DOES NOT MOVE. Only what it points at does. */
ok(/var bx = FPV_W \* FPV_GUN_X, by = FPV_H \* FPV_GUN_Y;/.test(css),
   'the grip is no longer a fixed point, so the whole weapon slides across the screen as it '
 + 'traverses');

/*
 * THREE: THE BARREL IS PROJECTED, NOT ROTATED. The original was a
 * rectangle turned in the picture plane about a pivot below the frame --
 * literally a clock hand. It is a quad built between the grip and the
 * projected muzzle now. The RECEIVER is allowed to rotate: it is a box
 * square to the barrel, and squaring it is what makes the barrel appear
 * to come out of it.
 */
/* A FIXED SPAN, not up to fpvHud -- that function is defined BEFORE this
   one, so slicing between them gave an empty string and both checks
   below passed on nothing. Caught because the barrel checks failed
   against code that was correct. */
const turretAt = css.indexOf('function fpvTurret');
const turret = css.slice(turretAt, turretAt + 3200);
/*
 * THE BODY is a quad between the grip and the projected muzzle. The
 * RINGS are allowed to rotate -- a cross-section of a cylinder is an
 * ellipse square to the axis, and squaring it is exactly what makes the
 * barrel read as a tube rather than a wedge. So the check is on the
 * body, not on the function.
 */
ok(!/g\.rotate\(/.test(turret),
   'the barrel is rotated in the picture plane, which is the clock hand that was reported');
/*
 * ONE TAPERED BODY, AND NOTHING ELSE ON IT.
 *
 * It was briefly built out of cross-sections -- a fume extractor, a
 * band, a rimmed mouth, each an ellipse square to the axis. That is how
 * a barrel is really shaped and at this size it read as A STACK OF
 * ELLIPSES: the rings are a large fraction of the barrel's length, so
 * they stop being detail on a tube and become the tube. Reverted on the
 * owner's call -- the plain wedge was better.
 */
ok(!/function ring\(/.test(turret),
   'the barrel is built from cross-section rings again, which at this size reads as a stack '
 + 'of ellipses rather than as one barrel');
/* THE DECLARATION, not the words. The comment in that function explains
   why the extractor was removed, and a prose search matched its own
   justification -- the oldest trap in this repo's harnesses. */
ok(!/var feT = /.test(turret),
   'the fume extractor is back on a barrel too short to carry it');
ok((turret.match(/g\.ellipse\(/g) || []).length === 0,
   'there are ellipses on the barrel, which is what made it read as stacked discs');
/*
 * WHAT SURVIVED THE 3D ATTEMPT IS THE SHADING, and it should. The wedge
 * used to carry a highlight stroked down ONE edge -- reported as "not
 * symmetrical with a line on the right side". A cylinder is lit
 * symmetrically about its axis, which is a gradient ACROSS the barrel.
 */
ok(/body\.addColorStop\(0\.00, '#091420'\)/.test(turret)
   && /body\.addColorStop\(1\.00, '#091420'\)/.test(turret),
   'the barrel is not shaded symmetrically about its axis, so one edge is lit and the other '
 + 'is not');
ok(/body\.addColorStop\(0\.50, '#24445e'\)/.test(turret),
   'there is no bright centre line, so the barrel is a flat slab rather than something round');
/* BUILT IS NOT USED -- the third time that gap has turned up in this
   file. Defining the gradient and then filling a flat colour leaves the
   slab exactly as it was. */
ok(/g\.fillStyle = body; g\.fill\(\);/.test(turret),
   'the shading is built and then not used as the fill, so the barrel is still a flat slab');
ok(!/A highlight down one side/.test(css),
   'the single-sided highlight is back, which is the asymmetry that was reported');
ok(/g\.moveTo\(bx \+ nx \* wNear, by \+ ny \* wNear\)/.test(turret),
   'the barrel is not built as a quad between the grip and the projected muzzle');
/*
 * THE TAPER IS THE WHOLE EFFECT. Looking along a barrel, what says it
 * recedes is not its angle -- it has almost none -- but that the near end
 * fills the bottom of the frame and the far end is a small mouth. The
 * first centred attempt tapered about three to one and read as a pole.
 */
ok(/var wNear = FPV_BREECH_W, wFar = Math\.max\(7, FPV_BREECH_W \* 0\.14/.test(turret),
   'the barrel does not taper hard enough to read as receding, so it is a pole standing in '
 + 'the middle of the view');
const breechW = parseFloat(/var FPV_BREECH_W = (\d+);/.exec(css)[1]);
ok(breechW > FPV_W * 0.08,
   'the breech is ' + breechW + ' half-widths across, which is too narrow to read as the end '
 + 'of a barrel a foot from your face');
/* near : far must be a big ratio at any aim depth. */
[0.15, 0.55, 0.95].forEach(function (d) {
  const far = Math.max(7, breechW * 0.14 * (0.45 + 0.55 * muzzleAt(0, d).s));
  ok(breechW / far > 5,
     'at aim depth ' + d + ' the barrel is only ' + (breechW / far).toFixed(1) + ':1 from '
   + 'breech to mouth, which is a tube rather than a barrel going away from you');
});

console.log('\nthe muzzle tracks the aim, and the fire leaves it');
/*
 * THE TOWER SWIVELS; THE GUN DOES NOT MOVE.
 *
 * REQUESTED: "instead of the barrel wiggling around to shoot at
 * different angles, could the whole viewport and turret move as if the
 * top of the entire tower swivels? The barrel would stay in place but
 * the view of the field would shift."
 *
 * Which is what actually happens, and it replaces the traverse checks
 * that used to live here: you are bolted inside the thing that rotates,
 * so the gun is the ONE thing that never moves in your view.
 */
[-1, -0.4, 0, 0.4, 1].forEach(function (lat) {
  ok(Math.abs(muzzleAt(lat, 0.55).x - FPV_W / 2) < 1e-9,
     'aimed at lateral ' + lat + ' the barrel has moved off centre. The turret is what '
   + 'turns, and the gun is bolted to it');
});
/* It still ELEVATES: depth is the half of the angle a gunner really sees. */
ok(muzzleAt(0, 0.95).y < muzzleAt(0, 0.2).y,
   'the barrel does not elevate as the aim reaches out, so nothing about it moves at all');

/*
 * A YAW IS A PAN, AND THE PAN HAS TO LAND THE TARGET UNDER THE GUN.
 *
 * REPORTED: "the turret fire doesn't seem to connect very often with the
 * enemies on the field. It rotates and fires off in empty parts of the
 * field... it feels like wasted ammunition and that their volley is not
 * dealing the extra damage they paid for."
 *
 * It was true, and nothing here caught it, because every check in this
 * section tested the pan against ITSELF -- the shape of the expression,
 * the direction of the sign, the size of the bleed. None of them asked
 * the only question that matters: after the world has been panned, is
 * the thing being aimed at where the shot is drawn?
 *
 * The old pan was `lateral x 0.17 x width`, flat in depth, on the
 * reasoning that a yaw shifts every point equally. A yaw does -- by
 * f x tan(angle) -- but a lane lateral is not an angle, and the angle to
 * a given lane position depends entirely on how far away it is. So it
 * lined up at exactly one depth (0.19, right on the wall) and was out by
 * up to 119px at the horizon, which is where the fight is.
 */
const panAt = (lat, d) => sandbox.fpvPan(lat, d);
ok(typeof sandbox.fpvPan === 'function', 'there is no pan function to drive');
/* THE WHOLE THING, DRIVEN: aim anywhere, and the aim point must land on
   the centre line, which is where the rail is drawn. */
let panWorst = 0, panWorstAt = '';
for (const lat of [-1, -0.75, -0.3, 0, 0.3, 0.75, 1]) {
  for (let d = 0; d <= 1.0001; d += 0.05) {
    const landed = fpvX(d, lat) + panAt(lat, d);
    const off = Math.abs(landed - FPV_W / 2);
    if (off > panWorst) { panWorst = off; panWorstAt = 'lateral ' + lat + ' depth ' + d.toFixed(2); }
  }
}
ok(panWorst < 1e-9,
   'the tower fire misses what it is aimed at by up to ' + Math.round(panWorst) + 'px (at '
 + panWorstAt + '). The rail is drawn up the middle of the view, so whatever is being aimed '
 + 'at has to be panned TO the middle, or every shot is drawn going into empty field');
/* AND THE PAN DEPENDS ON THE DEPTH. This is the regression guard: a pan
   computed from the lateral alone passes every other check here. */
ok(Math.abs(panAt(1, 0.15) - panAt(1, 0.85)) > 50,
   'the pan is the same at the near end of the field as at the far end, so it is being '
 + 'worked out from a lane position as though that were an angle -- which is the bug this '
 + 'whole block exists to stop coming back');
/* It is the SAME fpvX the horde is placed with, so the two cannot drift. */
ok(/function fpvPan\(lat, d\) \{ return -\(fpvX\(d, lat\) - FPV_W \/ 2\); \}/.test(css),
   'the pan is derived from its own arithmetic rather than from fpvX, so where the world '
 + 'puts a target and where the gun thinks it is can drift apart');
ok(/var panX = fpvPan\(fpvBarrel, fpvBarrelD\);/.test(css),
   'the draw does not pan by the aim it is actually holding -- both axes of it');
/* Turning right must slide the field LEFT. */
ok(panAt(1, 0.5) < 0 && panAt(-1, 0.5) > 0,
   'the world pans the same way the turret turns, so the view moves away from what is being '
 + 'aimed at');
ok(/g\.save\(\);\s*\n\s*g\.translate\(panX, 0\);/.test(css),
   'the pan is not applied as a transform, so each object would have to carry it and they '
 + 'can drift apart');
ok(/g\.restore\(\);\s*\/\* end of the field[^\n]*\n\s*fpvTurret\(g\);/.test(css),
   'the pan is still in force when the gun is drawn, so the one thing bolted to you slides '
 + 'across the screen');
/* AND THE WORLD IS DRAWN WIDER THAN THE WIDEST PAN, or turning exposes
   the end of the sky and the end of the parapet. The widest pan is now a
   target at full lateral on the wall, not a constant. */
const widest = Math.max(Math.abs(panAt(1, 0)), Math.abs(panAt(-1, 0)));
ok(sandbox.FPV_BLEED >= widest,
   'the field is drawn ' + Math.round(sandbox.FPV_BLEED) + 'px wider than the view against '
 + 'a widest pan of ' + Math.round(widest) + 'px, so turning far enough exposes the edge of '
 + 'the sky and the end of the parapet');
ok(/var FPV_BLEED = FPV_SPREAD \* FPV_W \+ \d+;/.test(css),
   'the bleed is a number somebody has to remember to raise rather than being read from the '
 + 'same spread the pan is');

/* The shot leaves the barrel straight out, not off to a world lateral. */
ok(/var head = fpvRay\(0, 1, uu\);/.test(css),
   'the shot still carries a sideways component, so it curves away from the gun that fired '
 + 'it');
ok(/g\.translate\(-panX, 0\);/.test(css),
   'the bolts are drawn in the panned field rather than against the gun, so they drift off '
 + 'the barrel as the turret turns');

/*
 * AND THE BOLT LEAVES THE MUZZLE. A straight line in the world from the
 * gun to a target at (lat, d) passes through (u*lat, u*d); the bolt
 * starts at the u the muzzle sits at rather than at the grip, so it is
 * never drawn passing through the weapon.
 */
const startPt = fpvRay(0, 1, sandbox.FPV_BARREL_D), endPt2 = fpvRay(0, 1, 1);
ok(startPt.d === sandbox.FPV_BARREL_D,
   'the bolt does not start at the barrel\'s own depth, so it is drawn leaving the weapon '
 + 'somewhere other than the muzzle');
ok(startPt.d > 0 && startPt.d < 0.5,
   'the bolt starts at ' + startPt.d.toFixed(2) + ' of the way out, which is either at the '
 + 'grip or most of the way down the field');
ok(startPt.d < endPt2.d, 'the shot does not travel away from the gun');
ok(/var u0 = FPV_BARREL_D;/.test(css),
   'the bolt does not start at the muzzle, so it is drawn passing through the weapon');
/*
 * AND IT RUNS ALL THE WAY OUT.
 *
 * REQUESTED: "it would be more realistic if the turret rails shot all the
 * way into the horizon instead of trying to stop before the enemies. The
 * rails will go right through the enemies and that is fine."
 *
 * The bolt used to carry the depth of what it was fired at, and the only
 * thing that depth ever did was END THE STREAK EARLY -- the start was
 * already the muzzle for every shot. So the bolt now carries nothing but
 * its own age, and a target depth coming back is the regression.
 */
ok(endPt2.d === 1,
   'the shot does not reach the horizon, so it still stops somewhere short of the end of '
 + 'the field');
ok(/fpvBolts\.push\(\{ t: 0 \}\);/.test(css),
   'the bolt carries something besides its own age -- a target it is meant to stop at, or a '
 + 'lateral nothing reads');
ok(!/bo\.d/.test(css),
   'the bolt is still drawn to a depth of its own, so it stops where the thing it killed '
 + 'was standing');
ok(!/fpvMuzzleU/.test(css),
   'the muzzle ratio is still here with nothing calling it: u is depth now, so the muzzle '
 + 'is just the barrel\'s depth');
/* IT GOES THROUGH WHATEVER IS IN THE WAY. Drawn after the horde, or a
   rail passing through an attacker would be hidden behind them. */
ok(css.indexOf('for (i = fpvBolts.length - 1; i >= 0; i--)')
   > css.indexOf('var scene = fpvScene('),
   'the tower fire is drawn under the horde, so a rail that goes through an attacker '
 + 'disappears behind them');
/*
 * A ROUND TRAVELLING, NOT A LINE SWITCHED ON.
 *
 * The whole rail was drawn at once for one version -- tail held at the
 * muzzle while the head ran out -- and REPORTED: "that doesn't look
 * natural. It looks like a line going straight up. Your original
 * trajectory was just fine. It just stopped shy of opponents."
 *
 * The gun points down the middle and the world pans, so the muzzle and
 * the vanishing point SHARE AN X: anything drawn between them is a
 * vertical bar. A short streak walking that line reads as a round going
 * away from you because the eye follows the movement; the same line held
 * still has nothing to follow. So the streak trails the head rather than
 * being anchored, and the only thing that changed from the original is
 * where it stops.
 */
ok(/var tail = fpvRay\(0, 1, Math\.max\(u0, uu - 0\.18\)\);/.test(css),
   'the streak is anchored at the muzzle rather than trailing the head, which draws a line '
 + 'standing straight up the middle instead of a round going away from you');
ok(/var uu = u0 \+ \(1 - u0\) \* u;/.test(css),
   'the round does not cover the lane over its own lifetime, so it arrives early and then '
 + 'sits at the horizon');
const boltSlice = css.slice(css.indexOf('for (i = fpvBolts.length - 1; i >= 0; i--)'),
                            css.indexOf('BREACHED: the same 1.1s'));
ok(boltSlice.length > 400, 'the bolt loop could not be found');
ok(/g\.moveTo\(tail\.x, tail\.y - 26 \* tail\.s\);[\s\S]{0,120}?g\.stroke\(\);/.test(boltSlice),
   'the streak is built and never drawn');

console.log('\nthe aim has a depth, which is the other half of the angle');
ok(typeof fpvAimPoint === 'function', 'the aim is still sideways-only');
ok(fpvAimPoint([]).d > 0.3 && fpvAimPoint([]).d < 0.8,
   'with nothing on the field the gun aims at depth ' + fpvAimPoint([]).d + ', which points '
 + 'it at your own feet or at the sky rather than out at the field');
const nearCrowd = [{ id: 3, pos: 10 }, { id: 10, pos: 12 }];
const farCrowd  = [{ id: 3, pos: 85 }, { id: 10, pos: 88 }];
ok(fpvAimPoint(nearCrowd).d < fpvAimPoint(farCrowd).d,
   'the gun aims at the same depth whether the horde is at the gate or on the horizon, so it '
 + 'never visibly depresses or elevates');
/* Covered by the spring checks above, which assert both axes are driven
   and that elevation has its own frequency. */

console.log('\neverybody wears their own face, and the ring says whose side');
/*
 * REQUESTED: "can the soldiers have their avatars too? The green outline
 * should be enough to distinguish from the enemy?" It is -- the ring is
 * already drawn teal for yours and red for theirs, so the art inside it
 * is free to be the art.
 */
ok(/var art = UNITS\.length \? UNITS\[\(it\.slot \| 0\) % UNITS\.length\] : null;/.test(css),
   'guardians are drawn as flat discs rather than wearing their own NFT art');
ok(/fpvImg\(art && art\.img \? art\.img : UNIT_FALLBACK\)/.test(css),
   'a guardian with no art falls back to a bare coloured ring, which reads as art that '
 + 'failed to load rather than as a guardian');
/* The ring is what separates the sides, and it must still do that. */
ok(/g\.strokeStyle = it\.foe \? \(it\.tough \? '#c39bd3' : '#c0392b'\) : '#00c8a0';/.test(css),
   'the ring no longer distinguishes your guardians from the horde, which is the only thing '
 + 'telling them apart now that both wear faces');
/* Same list, same indexing as the flat field, so one guardian is one
   face in both views. */
ok(/UNITS\[un2\.slot % UNITS\.length\]/.test(css),
   'the flat field indexes its guardian art some other way, so the same guardian can be two '
 + 'different faces in the two views');

console.log('\nthe Portal is its own icon out in the field');
/* "Can the portal in fps be the portal icon instead of the oval?" */
ok(/fpvImg\('icons\/locations\/portal\.png'\)/.test(css),
   'the Portal is still a drawn oval rather than the icon every other screen uses for it');
ok(/\} else \{\s*\n\s*g\.strokeStyle = 'rgba\(0,200,160,\.85\)'/.test(css),
   'there is no fallback if the icon is missing, so the Portal would simply vanish -- and it '
 + 'is the one landmark out there');

console.log('\nthe machine lights up with what the player spent');
/*
 * REQUESTED: "the barrel should glow when a volley is active and the
 * amount of glow should mirror the power of the volley. The glow colour
 * should be the same colour as the volley bar. Also the viewport should
 * glow to mirror the wall reinforcement."
 *
 * ONE AMBER, AND NOT A NEW ONE. It has to be the colour the shelf and
 * the wall already use, or the tower view disagrees with the button the
 * player pressed.
 */
const barM = /\.rg-item-boost \{[^}]*background:(#[0-9a-f]{6})/i.exec(css);
ok(barM, 'the volley countdown bar has no colour to match');
const wallM = /#rg-wall\.rg-fortified \{ background:linear-gradient\(180deg,(#[0-9a-f]{6})/i.exec(css);
ok(wallM, 'the fortified wall has no colour to match');
const amberM = /var FPV_AMBER = '(#[0-9a-f]{6})';/i.exec(css);
ok(amberM, 'the view has no glow colour of its own to compare');
ok(amberM && barM && amberM[1].toLowerCase() === barM[1].toLowerCase(),
   'the barrel glows ' + (amberM ? amberM[1] : '?') + ' and the volley bar is '
 + (barM ? barM[1] : '?') + ', so the view disagrees with the button that was pressed');
ok(amberM && wallM && amberM[1].toLowerCase() === wallM[1].toLowerCase(),
   'the viewport glow and the fortified wall are different colours, though they are the same '
 + 'fact');

/* THE AMOUNT MIRRORS THE POWER: a +25% barely warms, a +100% is lit. */
function boostOf(boostFor, boost) {
  const sb = lift(false);
  sb.S = { boostFor: boostFor, boost: boost, shield: 0 };
  return sb.fpvBoost();
}
ok(boostOf(0, 1) === 0, 'the barrel glows with no volley running');
ok(boostOf(10, 0.25) === 0.25 && boostOf(10, 1) === 1,
   'the glow does not track the volley power, so a +25% looks like a +100%');
ok(boostOf(10, 0.25) < boostOf(10, 0.5)
   && boostOf(10, 0.5) < boostOf(10, 0.75)
   && boostOf(10, 0.75) < boostOf(10, 1),
   'the four volleys do not glow four different amounts');
ok(boostOf(10, 5) === 1 && boostOf(10, -2) === 0, 'the glow escapes 0..1');
ok(/var boost = fpvBoost\(\);\s*\n\s*if \(boost > 0\) \{/.test(css),
   'the barrel does not read the volley at all');

/* THE VIEWPORT MIRRORS THE WALL, on the same condition the flat field
   uses for .rg-fortified -- a live volley or a shield banked. */
function fortOf(shield, boostFor, boost) {
  const sb = lift(false);
  sb.S = { shield: shield, boostFor: boostFor, boost: boost };
  return sb.fpvFortify();
}
ok(fortOf(0, 0, 0) === 0, 'the shell glows with nothing reinforcing the wall');
ok(fortOf(1, 0, 0) > 0 && fortOf(3, 0, 0) === 1,
   'banked shields do not light the shell, or do not scale with how many');
ok(fortOf(1, 0, 0) < fortOf(2, 0, 0),
   'two shields look exactly like one');
ok(fortOf(9, 0, 0) === 1, 'the shell glow escapes 0..1 on a deep stack of shields');
ok(fortOf(0, 10, 1) === 1,
   'a live volley does not light the shell, though the flat field calls that fortified too');
ok(/wallEl\.classList\.toggle\('rg-fortified', S\.boostFor > 0 \|\| S\.shield > 0\)/.test(css),
   'the flat field decides "fortified" some other way now, so the two views can disagree '
 + 'about whether the wall is braced');

/* ON THE RIM, NOT OVER THE VIEW: washing the slot would tint the field. */
ok(/var fort = fpvFortify\(\);\s*\n\s*if \(fort > 0\) \{[\s\S]{0,400}?aperture\(\); g\.stroke\(\);/.test(css),
   'the shell glow is not stroked on the aperture rim, so it either does not happen or it is '
 + 'washed over the field you are looking at');

console.log('\nthe stats are in the view, so nothing has to be scrolled to');
/*
 * REQUESTED: "since the stats like wave, wall, and carbon are up top, the
 * fps view pushes everything else down... we need to incorporate those
 * stats in the fps view so they can be seen with that view activated
 * without having to scroll up to see where the wall stands or what wave
 * you're on."
 *
 * A COPY, NOT A MOVE: the flat HUD is the only one there is when this
 * view is off.
 */
ok(/function fpvHud\(g\)/.test(css), 'the readout function is gone');
/* DEFINED IS NOT CALLED. Deleting the call leaves the function, and the
   order check below only happened to notice -- caught by mutation. */
ok(/\n    fpvHud\(g\);/.test(css), 'the readout is never drawn, so the view shows no stats');
ok(/<span>Wave <strong id="rg-wave">/.test(css),
   'the flat HUD has been moved rather than copied, so turning the view off leaves no stats '
 + 'anywhere');
/* WAVE and CARBON go through pair(); WALL is drawn inline with its bar. */
['WAVE', 'CARBON'].forEach(function (w) {
  ok(css.indexOf("pair('" + w + "'") !== -1,
     'the view does not show ' + w + ', which was named as one of the three worth having');
});
ok(css.indexOf("fillText('WALL'") !== -1,
   'the view does not show WALL, which was named as one of the three worth having');
/* READ FROM S, not scraped out of the DOM: two readouts of one number
   that get it from different places is how they come to disagree. */
ok(/String\(S\.wave \|\| 0\)/.test(css) && /S\.carbon \|\| 0/.test(css)
   && /Math\.round\(S\.hp \|\| 0\)/.test(css),
   'the readout reads the page instead of the simulation, so it can disagree with the HUD '
 + 'above it');
/* THE WALL GETS A BAR. The question is "where the wall stands", and three
   digits answer that worse than a bar does. */
ok(/g\.fillRect\(bx, by, bw \* frac, bh\)/.test(css),
   'the wall is a number with no bar, so how close it is to falling has to be worked out '
 + 'rather than seen');
ok(/frac > 0\.5 \? '#00c8a0' : \(frac > 0\.25 \? '#ffc800' : '#c0392b'\)/.test(css),
   'the wall bar does not change colour as it empties, so a wall in trouble looks like a '
 + 'wall that is fine');
/*
 * OVER THE FLASH, NOT UNDER IT. Drawn first, the wall number was tinted
 * red exactly when the wall number matters most -- which is the moment
 * the readout exists for. Seen in a render.
 */
ok(css.indexOf('fpvHud(g);') > css.indexOf("'rgba(192,57,43,' + (0.42 * fpvFlash)"),
   'the readout is drawn under the damage flash, so it washes out at the one moment somebody '
 + 'is looking at it');
/*
 * IN THE LIP. "The fps stats should fall within the lip of the tower
 * viewport" -- so it is instrumentation on the armour above the slot,
 * and the top plate is sized to hold it rather than the other way round.
 * Both numbers are read out and compared, so moving either one without
 * the other fails here instead of hanging the figures over the field.
 */
/*
 * THE BOTTOM LIP NOW. "The stats should go along the bottom lip of the
 * viewport, not the top" -- and it is the better side: a gunner's
 * instruments sit under the slot, and the top of the view is where the
 * horizon and the far end of the field are.
 *
 * Both numbers are read out of the source and compared, so moving the
 * lip or the row without the other fails here rather than hanging the
 * figures over the field.
 */
const lipB = parseFloat(/var T = FPV_H \* [\d.]+, B = FPV_H \* ([\d.]+);/.exec(css)[1]) * FPV_H;
const rowM = /var pad = (\d+), base = FPV_H - (\d+);/.exec(css);
ok(rowM, 'the readout is not a single instrument row measured from the floor, so it cannot '
       + 'sit in the bottom lip');
const rowTop = rowM ? FPV_H - parseInt(rowM[2], 10) - 15 : -1;   /* cap height above baseline */
ok(rowM && rowTop > lipB,
   'the readout starts at ' + Math.round(rowTop) + 'px and the bottom lip only begins at '
 + Math.round(lipB) + 'px, so the figures hang out of the armour and over the field');
ok(rowM && FPV_H - parseInt(rowM[2], 10) + 5 < FPV_H,
   'the readout runs off the bottom edge of the view');
/* And the mantlet dip must clear the row rather than reach down into it. */
const dipM = /var mW = FPV_W \* [\d.]+, mH = FPV_H \* ([\d.]+);/.exec(css);
ok(dipM && lipB + parseFloat(dipM[1]) * FPV_H < rowTop,
   'the mantlet dips down into the instrument row, so the barrel housing and the figures '
 + 'are drawn on top of each other');

console.log('\nit runs the full width, and stays sharp doing it');
/*
 * REQUESTED: "make tower view full width like the other battlefield."
 *
 * #rg-game > * caps every child at 720px and centres it, and #rg-field is
 * the one rule that opts out -- "ONLY THE FIELD GOES FULL WIDTH ... the
 * strip is the one thing that gains from the room, because it is the
 * approach the horde crosses". The tower view IS that approach, drawn as
 * the approach, so it belongs in the same exception.
 */
ok(/#rg-game > \*, \.rg-intro \{ max-width:720px/.test(css),
   'the cap this has to escape is gone, so this check is describing a stylesheet that no '
 + 'longer exists');
const esc = /#rg-field, #rg-fpv-wrap, #rg-fpv-toggle \{ max-width:none !important; \}/.exec(css);
ok(esc,
   'the tower view is not in the full-width exception, so it is a letterbox capped at 720px '
 + 'in the middle of the page while the field below it runs the whole width');
/*
 * AND IT HAS TO BE DRAWN AT THE SIZE IT IS SHOWN AT. The drawing space is
 * a fixed 960x320 and CSS stretches it; left there, a wide monitor gets a
 * 960px image blown up, and a retina panel blows it up twice.
 */
ok(/fpvCv\.width !== bw \|\| fpvCv\.height !== bh/.test(css),
   'the canvas backing store is never resized, so at full width the view is a 960px image '
 + 'stretched across the page');
ok(/devicePixelRatio/.test(css),
   'the device pixel ratio is ignored, so the view is soft on every retina screen');
/* THE ONE THAT OPENS THE FRAME, specifically. There are two setTransform
   calls and a loose match found the closing one while the opening one had
   been reset to identity -- caught by mutation. The opening call is the
   one every coordinate below depends on. */
ok(/g\.setTransform\(fpvSX, 0, 0, fpvSY, 0, 0\);\s*\n\s*\/\* THE SHAKE IS THE CAMERA/.test(css),
   'the draw does not open by scaling to the backing store, so everything is drawn in 960x320 '
 + 'into a much larger canvas and the scene is cropped to a corner of it');
ok((css.match(/g\.setTransform\(fpvSX, 0, 0, fpvSY, 0, 0\)/g) || []).length === 2,
   'the frame does not both open and close on the scaled transform, so the shake offset '
 + 'leaks into the next frame');
ok(/if \(fpvOn\) fpvResize\(\);/.test(css),
   'the view is not measured when it is switched on -- and a hidden element has no size, so '
 + 'measuring any earlier reads zero');
ok(/addEventListener\('resize', fpvResize\)/.test(css),
   'nothing re-measures on a window resize, so the view is drawn at the width the page '
 + 'happened to have when it was opened');
ok(/if \(!w \|\| !h\) return;/.test(css),
   'a zero-sized measurement is used anyway, which divides the scale by nothing');
/* The 3:1 aspect is what keeps both axes scaling by the same number; a box
   of another shape would stretch the scene. */
ok(/#rg-fpv \{[^}]*aspect-ratio:3\/1/.test(css),
   'the canvas no longer pins its aspect ratio, so at full width the drawing is stretched on '
 + 'one axis');

console.log('\nit is off until asked for, and costs nothing while off');
const page = src;
/*
 * ON BY DEFAULT NOW, and hidden by a control that is not a checkbox:
 * "make it a default but hidable with an elegant UI that isn't a
 * checkbox". It started off because it was an experiment; it is the main
 * view.
 */
ok(!/id="rg-fpv-wrap" hidden/.test(page),
   'the view is still hidden in the markup, so it is off by default');
ok(/localStorage\.getItem\('rg-fpv'\) !== '0'/.test(page),
   'anything but an explicit "off" has to leave the view on, or a first visit shows nothing');
ok(/catch \(e\) \{ return true; \}/.test(page),
   'a browser with site data blocked falls back to OFF rather than to the default');
/* SCOPED TO THE VIEW'S OWN MARKUP. The page has an unrelated checkbox --
   "Start from scratch" -- and a whole-page search for one failed against
   a view that had none. */
const fpvMarkup = page.slice(page.indexOf('THE CONTROL IS ON THE MACHINE'),
                             page.indexOf('<div id="rg-field">'));
ok(fpvMarkup.length > 200, 'the view markup could not be found');
ok(!/type="checkbox"/.test(fpvMarkup),
   'the control is still a checkbox, which is a form field beside a war machine');
/*
 * ONE CONTROL, ATTACHED TO THE TOP OF THE VIEW.
 *
 * REQUESTED: "lose the x close button and allow the tower view panel to
 * be an arrow open close indicator. Attach the toggle panel to the top
 * of the view."
 *
 * It was a close cross on the armour plus a separate bar to bring it
 * back -- two controls for one state, and the cross sat ON the machine
 * where it read as part of the machine rather than part of the page.
 */
ok(/<button type="button" id="rg-fpv-toggle"/.test(page),
   'there is no toggle, so there is no way to open or close the view');
ok(!/id="rg-fpv-hide"/.test(page) && !/id="rg-fpv-show"/.test(page),
   'the old close cross or the old reveal bar is still there, so one state has two controls');
/* THE ARROW IS THE INDICATOR, and it turns rather than being swapped for
   a different character -- one glyph, one rotation, no second string to
   keep in step. */
ok(/<span class="rg-fpv-arrow" aria-hidden="true">&#9650;<\/span>/.test(page),
   'the arrow is gone, so nothing says which way the panel will go');
ok(/arrow\.style\.transform = fpvOn \? 'rotate\(0deg\)' : 'rotate\(180deg\)'/.test(page),
   'the arrow does not turn with the state, so it points the same way open or shut');
/* AND IT SAYS SO WITHOUT THE ARROW TOO. */
ok(/aria-expanded="true" aria-controls="rg-fpv-wrap"/.test(page),
   'the toggle does not announce what it controls or whether it is open');
ok(/lid\.setAttribute\('aria-expanded', fpvOn \? 'true' : 'false'\)/.test(page),
   'aria-expanded is set once in the markup and never updated, so it is wrong the moment '
 + 'anybody presses it');
/* ATTACHED: the lid's bottom edge is the view's top edge. */
ok(/#rg-fpv-toggle \{[^}]*border-bottom:0;[^}]*border-radius:7px 7px 0 0;/.test(page),
   'the toggle is not joined to the top of the view, so the two read as separate things');
ok(/#rg-fpv \{[^}]*border-top:0; border-bottom:0; border-radius:0;/.test(page),
   'the view keeps an edge of its own above or below it, which reads as a seam between it '
 + 'and the thing it is joined to');
/* Shut, it has to be a complete shape rather than a bar missing an edge. */
ok(/#rg-fpv-toggle\.rg-shut \{ border-bottom:1px solid[^}]*border-radius:7px;/.test(page),
   'closed, the toggle keeps its open-state edges and reads as a broken box');
ok(/lid\.classList\.toggle\('rg-shut', !fpvOn\)/.test(page),
   'nothing switches the toggle between its open and closed shapes');
/* AND IT IS WIRED. Every check above reads how the lid DRAWS itself; none
   of them notices if pressing it does nothing. */
ok(/fpvLid\.addEventListener\('click', function \(\) \{ fpvSet\(!fpvOn\); \}\)/.test(page),
   'the toggle is not bound to anything, so pressing it leaves the view exactly as it was');
/*
 * WELDED TO THE FIELD BELOW.
 *
 * REQUESTED: "close the gap... we need the precious real estate", and
 * then "remove this gap so that the linear view feels like a radar on the
 * fps view." 4px is small and is still a seam: two panels with a line of
 * page showing between them. Zero, with the facing edges taken off, is
 * one instrument.
 */
ok(/#rg-fpv-wrap \{ position:relative; margin:0; \}/.test(page),
   'there is still a gap under the tower view, so the flat field reads as a second picture '
 + 'rather than as the readout along the bottom of this one');
ok(/#rg-fpv-wrap:not\(\[hidden\]\) \+ #rg-field \{ border-top:0; border-radius:0 0 8px 8px; \}/
     .test(page),
   'the field keeps its own top border and rounding under the view, so the two are joined '
 + 'but still read as two panels');
/* AND IT TAKES THEM BACK WHEN THE VIEW IS SHUT. The join is keyed on the
   wrap NOT being hidden, so a closed view leaves a field with its top
   edge missing and nothing above it. */
ok(/#rg-fpv-wrap:not\(\[hidden\]\)/.test(page)
   && !/#rg-fpv-wrap \+ #rg-field/.test(page),
   'the field gives up its top edge whether or not the view is open, so with the view shut '
 + 'it is a box missing a side');
ok(/if \(!fpvOn \|\| !fpvCtx \|\| \(fpvWrap && fpvWrap\.hidden\)\) return;/.test(page),
   'the frame still draws when the view is hidden, so a canvas nobody is looking at is '
 + 'painted sixty times a second on somebody\'s phone');
ok(/cancelAnimationFrame\(fpvRaf\)/.test(page),
   'turning the view off does not stop the animation loop');
/*
 * A VIEW, NOT A SECOND SIMULATION. It may read S and must write nothing
 * -- the flat field below is the game, and this cannot be allowed to
 * change a run.
 */
const fpvBlock = page.slice(page.indexOf('function fpvDraw'), page.indexOf('var fieldEl   ='));
ok(!/S\.(foes|sortied|wave|hp|dead)\s*(=[^=]|\+\+|--|\+=|-=)/.test(fpvBlock),
   'the view writes to the simulation. It is a window onto the siege and must not be able '
 + 'to change one');
ok(/PORTAL_X \/ 100/.test(page),
   'the Portal is drawn at a number of its own rather than at PORTAL_X, so where you see it '
 + 'and where guardians actually step through can drift apart');

console.log('\nthe last stand goes off on the horizon, once, and leaves nothing behind');
/*
 * THE LAST STAND, SEEN FROM THE TOWER.
 *
 * REQUESTED: "when a nuke modal goes off and pauses the game, initiate a
 * nuclear explosion on the horizon when the modal is closed and the game
 * resumes."
 *
 * DRIVEN, NOT READ. The blast is a sequence -- light, then cloud, then the
 * ground wave -- and every way of getting a sequence wrong is silent: a
 * term that never reaches zero leaves a fireball on the horizon for the
 * rest of the siege, a cloud on a sine wave sinks back into the ground,
 * and a shake that lands with the flash turns a distant detonation into
 * one going off in the player's face. None of that throws.
 */
const { fpvNukeAt, FPV_NUKE_MS, FPV_NUKE_FLASH, FPV_NUKE_WAVE, FPV_NUKE_HIT } = sandbox;
ok(typeof fpvNukeAt === 'function', 'there is no detonation curve to drive');
if (typeof fpvNukeAt === 'function') {
  const LIT = ['flash', 'fire', 'glow', 'cloud', 'ringA', 'hit', 'shake'];

  /* NOTHING SURVIVES THE CLOCK. The counter stops at zero, so whatever a
     term is worth at u = 1 is what stays painted on the horizon. */
  for (const u of [1, 1.4, 99]) {
    const e = fpvNukeAt(u);
    for (const key of LIT)
      ok(e[key] === 0,
         'the detonation still has ' + key + ' at u=' + u + ', so it never actually ends '
       + 'and the horizon stays lit for the rest of the siege');
  }

  /* AT THE INSTANT IT GOES OFF there is light and nothing else: no cloud
     yet, and nothing has reached the tower. */
  const z = fpvNukeAt(0);
  ok(z.flash === 1, 'the blast does not start with its brightest light');
  ok(z.rise === 0 && z.cap === 0 && z.cloud === 0,
     'the mushroom cloud is already standing at the moment of detonation');
  ok(z.shake === 0,
     'the ground wave arrives at the same instant as the light, which is a blast going off '
   + 'in the player\'s face rather than one on the horizon');

  /* THE LIGHT COMES BEFORE THE SOUND, which is both what happens at
     distance and the thing that makes it read as far away. */
  ok(FPV_NUKE_FLASH < FPV_NUKE_WAVE,
     'the flash outlasts the arrival of the ground wave, so the sky is still white when the '
   + 'tower starts shaking');
  let flashEnd = 0, shakeStart = 1;
  for (let i = 0; i <= 1000; i++) {
    const u = i / 1000, e = fpvNukeAt(u);
    if (e.flash > 0) flashEnd = u;
    if (e.shake > 0 && u < shakeStart) shakeStart = u;
  }
  ok(flashEnd < shakeStart,
     'the flash and the shake overlap, so the two arrive together and the distance is lost');

  /* THE CLOUD ONLY EVER CLIMBS AND SPREADS. Checked at every step, not at
     the ends: a curve that dips in the middle passes an ends-only check
     and draws a cloud that sinks back down and rises again. */
  let prev = fpvNukeAt(0);
  let climbs = true, spreads = true, approaches = true, ringLo = 2;
  for (let i = 1; i <= 400; i++) {
    const e = fpvNukeAt(i / 400);
    if (e.rise < prev.rise - 1e-12) climbs = false;
    if (e.cap  < prev.cap  - 1e-12) spreads = false;
    if (e.ringA > 0 && e.ring > prev.ring + 1e-12) approaches = false;
    if (e.ringA > 0) ringLo = Math.min(ringLo, e.ring);
    prev = e;
  }
  ok(climbs,  'the column sinks back down partway through, so the cloud is on a sine wave');
  ok(spreads, 'the head of the cloud draws back in, which no cloud does');
  ok(approaches,
     'the shock front retreats toward the horizon instead of running at the wall');
  ok(ringLo < 0.25,
     'the shock front fades out in the far distance, so it never reads as coming at you');
  ok(fpvNukeAt(0).ring === 1,
     'the shock front does not start at the horizon, where the blast is');

  /*
   * AND IT IS STILL THERE WHEN IT GETS HERE.
   *
   * REPORTED: "I don't see a wave after the explosion that goes across the
   * field then shakes the tower one more time." It was faded out AS it
   * travelled, so it was faintest at the one moment it was closest,
   * biggest and about to hit -- which is the moment it exists for.
   */
  let nearA = 0, farA = 0;
  for (let i = 0; i <= 1000; i++) {
    const e = fpvNukeAt(i / 1000);
    if (e.ringA > 0 && e.ring < 0.15) nearA = Math.max(nearA, e.ringA);
    if (e.ringA > 0 && e.ring > 0.70) farA  = Math.max(farA,  e.ringA);
  }
  ok(nearA >= farA && nearA > 0.9,
     'the shock front dims as it closes, so it is faintest at the one moment it is about '
   + 'to reach the wall');

  /*
   * TWO BLOWS, NOT ONE RUMBLE. The crack of it gets to the tower long
   * before the air does, and what finally arrives hits harder, because it
   * is the thing that actually reaches the wall.
   */
  let peak1 = 0, peak1At = 0, peak2 = 0, peak2At = 0, trough = 1;
  for (let i = 0; i <= 1000; i++) {
    const u = i / 1000, sh = fpvNukeAt(u).shake;
    if (u < FPV_NUKE_HIT) { if (sh > peak1) { peak1 = sh; peak1At = u; } }
    else                  { if (sh > peak2) { peak2 = sh; peak2At = u; } }
  }
  for (let i = Math.round(peak1At * 1000); i <= Math.round(peak2At * 1000); i++)
    trough = Math.min(trough, fpvNukeAt(i / 1000).shake);
  ok(peak1 > 0 && peak2 > 0,
     'there is only one shake in the whole detonation, so the wave crosses the field and '
   + 'arrives at nothing');
  ok(trough < peak1 * 0.25 && trough < peak2 * 0.25,
     'the two shakes run into each other, so it reads as one long rumble rather than a blow, '
   + 'a pause, and a second blow');
  ok(peak2 > peak1,
     'the arrival of the front is a smaller jolt than the distant crack was, so the thing '
   + 'that actually reaches the wall is the gentler of the two');

  /* AND THE SECOND BLOW IS THE ARRIVAL, not a number that happens to sit
     near it: the front must still be travelling the instant before. */
  ok(fpvNukeAt(FPV_NUKE_HIT - 0.01).ringA > 0 && fpvNukeAt(FPV_NUKE_HIT + 0.01).ringA === 0,
     'the front does not end where it reaches the wall, so the shake it causes is unrelated '
   + 'to anything on screen');
  ok(peak2At > FPV_NUKE_HIT && peak2At < FPV_NUKE_HIT + 0.08,
     'the second shake is not the front arriving -- it lands somewhere else in the sequence');
  ok(fpvNukeAt(FPV_NUKE_HIT + 0.01).hit > 0 && fpvNukeAt(FPV_NUKE_HIT - 0.01).hit === 0,
     'nothing crosses the parapet when the front reaches it, so the wall is shaken by '
   + 'something invisible');

  /* THE FIREBALL IS THE FIRST THING AND THE SHORTEST. It is swallowed by
     its own cloud long before the cloud has gone. */
  let fireEnd = 0, cloudEnd = 0;
  for (let i = 0; i <= 1000; i++) {
    const u = i / 1000, e = fpvNukeAt(u);
    if (e.fire  > 0) fireEnd  = u;
    if (e.cloud > 0) cloudEnd = u;
  }
  ok(fireEnd < cloudEnd,
     'the fireball outlives the cloud it is inside, so it burns on in open sky');

  /* AND IT MUST NOT READ AS A HIT. Everything else in this view runs on
     the flat field's own .26s; this is the one event the flat field
     cannot show, and at a tracer's length it would look like one. */
  ok(FPV_NUKE_MS >= FPV_BOLT_MS * 4,
     'the detonation runs at about the length of a tracer, so the wall falling looks like '
   + 'one more shot going out');
}

/* ON RESUME, NOT ON DETONATION. The frames keep running while the modal
   holds the siege, so arming it at lastStand() plays the whole blast
   behind the card the player is still reading. */
const okSlice = page.slice(page.indexOf('nukeOk.addEventListener'),
                           page.indexOf('var LAST_STAND_HP'));
ok(/fpvDetonate\(\);/.test(okSlice),
   'dismissing the last-stand modal does not set anything off, so the player reads about a '
 + 'detonation and turns back to an empty horizon');
const standSlice = page.slice(page.indexOf('function lastStand()'),
                              page.indexOf('if (pauseBtn)'));
ok(!/fpvDetonate\(\)/.test(standSlice),
   'the blast is armed when the modal opens, so it plays out behind the dialog and is over '
 + 'before the player can see it');
/* THE BANG GOES WITH THE PICTURE. It used to play when the modal
   appeared, which put the sound seconds before the explosion. */
ok(/sfxPlay\('demolition'/.test(okSlice),
   'the bang does not play with the explosion it belongs to');
/*
 * AND IT IS HEARD TWICE, BECAUSE IT IS FELT TWICE. The detonation on
 * dismissal, which everybody gets whether this view is open or not, and
 * the front ARRIVING, which belongs to the animation and is fired from
 * it. Exactly two: a third call site is a bang at some moment nobody
 * designed.
 */
ok((page.match(/sfxPlay\('demolition'/g) || []).length === 2,
   'the demolition sound does not play exactly twice -- either the arrival of the front is '
 + 'silent, or there is a bang at a moment nobody designed');
const drawSlice = page.slice(page.indexOf('function fpvDraw'), page.indexOf('var fieldEl   ='));
ok(/sfxPlay\('demolition'/.test(drawSlice),
   'the front reaches the wall in silence, so the blow that shakes the tower is the only '
 + 'one you cannot hear');
/*
 * A LATCH, NOT A WINDOW. `u >= FPV_NUKE_HIT` is true for EVERY frame of
 * the last third of the blast -- roughly twenty of them -- so without
 * something to spend, the arrival fires once per frame and sounds like a
 * machine gun. This is the one mistake here that is loud rather than
 * silent, and it is still worth pinning.
 */
ok(/if \(nuke && fpvNukeBang && nukeU >= FPV_NUKE_HIT\) \{\s*\n\s*fpvNukeBang = false;/
     .test(drawSlice),
   'the arrival bang is not spent when it fires, so it retriggers on every frame for the '
 + 'rest of the blast');
ok(/function fpvDetonate\(\) \{[\s\S]{0,220}?fpvNukeBang = true;/.test(page),
   'the bang is never re-armed, so the arrival is heard once per page load at best');
ok(/nukeU >= FPV_NUKE_HIT/.test(drawSlice),
   'the arrival bang is timed by a number of its own rather than by the moment the front '
 + 'lands, so the sound and the blow can drift apart');

/* ARMED ONLY IF SOMEBODY IS LOOKING. The counter runs down inside the
   frame and the frame does not run while the lid is shut, so arming it
   closed stores a detonation that goes off whenever the view is next
   opened -- which could be ten waves later. */
const detSlice = page.slice(page.indexOf('function fpvDetonate()'),
                            page.indexOf('function fpvDetonate()') + 220);
ok(/if \(!fpvOn \|\| !fpvCtx \|\| \(fpvWrap && fpvWrap\.hidden\)\) return;/.test(detSlice),
   'the blast can be armed while the view is shut, so it lies in wait and goes off the next '
 + 'time the player opens it');
ok(/fpvNuke = Math\.max\(0, fpvNuke - ms\);/.test(page),
   'the detonation clock is not counted down against real time, so it runs at the frame '
 + 'rate or never ends');
ok(/var nukeU = 1 - fpvNuke \/ FPV_NUKE_MS;/.test(page)
   && /var nuke = fpvNuke > 0 \? fpvNukeAt\(nukeU\) : null;/.test(page),
   'the draw does not read the curve, so the sequence above is decoration');

/* IN THE WORLD, AND FURTHEST FIRST. It is beyond the horde, so the horde
   is silhouetted against it; and it is inside the pan, so it slides past
   the gun like the Portal rather than being bolted to the barrel. */
const blastAt = page.indexOf('var nx = FPV_W / 2, stemH');
ok(blastAt !== -1 && blastAt < page.indexOf('var scene = fpvScene('),
   'the blast is drawn over the horde, so it reads as going off between the player and the '
 + 'field rather than beyond it');
ok(blastAt > page.indexOf('g.translate(panX, 0);')
   && blastAt < page.indexOf('g.restore();   /* end of the field'),
   'the blast is drawn outside the pan, so swinging the turret leaves the mushroom cloud '
 + 'stuck to the gun');
/* The shock front stands on the same ground the horde walks on. */
ok(/var ra = fpvAt\(nuke\.ring\);/.test(page) && /fpvX\(nuke\.ring, 1\)/.test(page),
   'the shock front is placed by hand rather than on the ground plane, so it can float '
 + 'above the field or sink through it');
/* A WALL OF DUST, NOT A WIRE HOOP. A lone stroke crossing the field reads
   as a hoop; the ground behind the near edge is dirtied as well. */
ok(/g\.fillStyle = dust;/.test(page),
   'the front is a bare outline, so what crosses the field is a wire hoop rather than a '
 + 'wall of dust');
ok(/if \(nuke && nuke\.hit > 0\) \{/.test(page)
   && page.indexOf('if (nuke && nuke.hit > 0) {') > page.indexOf('mid + k * merGap'),
   'nothing washes over the parapet as the front crosses it, or it is drawn under the '
 + 'merlons -- a front that breaks politely against the wall');

/* REDUCED MOTION, THE SAME SPLIT AS A HIT -- except the white flash is
   SOFTENED rather than kept at full strength, because unlike the red wash
   of a hit it carries nothing the modal has not already said in words. */
ok(/if \(nuke && !FPV_REDUCED\) shk \+=/.test(page),
   'the detonation shakes the viewport for somebody who asked for less movement');
ok(/FPV_REDUCED \? 0\.30 : 0\.92/.test(page),
   'the detonation flash is the same near-white strobe for everybody');
ok(/if \(nuke && nuke\.flash > 0\) \{/.test(page),
   'the detonation flash is gated on something other than the blast itself');

/*
 * ---------------------------------------------------------------------
 * AND IT CAN GIVE UP ON ITSELF.
 * ---------------------------------------------------------------------
 * REPORTED: "Realm Guardians is bugging out! It keeps freezing and
 * booting me. I'm able to resume, but it kicks me out after about 15
 * seconds every time... I've reloaded 20 times." The screenshot was
 * Safari's "A problem repeatedly occurred" -- the tab being killed.
 *
 * The player had no say in it. This view defaulted to OFF while it was
 * an experiment and now defaults to ON, so a phone that cannot carry a
 * full-width animated canvas got switched into it by a deploy. And
 * reloading cannot help, because the setting is REMEMBERED: every reload
 * walks back into the thing that killed the tab.
 *
 * These checks are the way out, and the reason each one is here is that
 * leaving any of them out leaves a player stuck in the same loop.
 */
ok(/var FPV_LIVE = 'rg-fpv-live';/.test(page),
   'there is no marker for "the canvas was running when the tab died", so a device that '
 + 'cannot draw this view reloads straight back into it forever');
ok(/if \(fpvCrashed\(\)\) \{ fpvMark\(false\); return false; \}/.test(page),
   'fpvLoad() does not check the marker, or does not clear it as it reads -- an uncleared '
 + 'marker means the view can never be turned back on');
ok(/fpvMark\(fpvOn\);/.test(page),
   'the marker is never written when the view opens, so the note that is supposed to '
 + 'survive a crash is never left in the first place');
/* THE ORDERLY EXITS MUST CLEAR IT, or an ordinary tab close reads as a
   crash and the view closes itself on somebody it works perfectly for. */
ok(/addEventListener\('pagehide', function \(\) \{ fpvMark\(false\); \}\);/.test(page),
   'closing the tab normally leaves the marker set, so the view turns itself off for '
 + 'everybody on their next visit');
ok(/if \(document\.hidden\) fpvMark\(false\); else if \(fpvOn\) fpvMark\(true\);/.test(page),
   'backgrounding the tab is treated as a crash, or is cleared and never restored -- iOS '
 + 'discards backgrounded tabs routinely and that is not the failure being caught');
/* AND THE PLAYER IS TOLD. A view that closed itself silently is
   indistinguishable from a setting that did not stick, so they open it
   again and crash again. */
ok(/var fpvDied = fpvCrashed\(\);/.test(page)
   && page.indexOf('var fpvDied = fpvCrashed();') < page.indexOf('fpvSet(fpvLoad());'),
   'the crash flag is read after fpvLoad() has already cleared it, so it always reads '
 + 'false and the player is never told why the view is shut');
ok(/if \(fpvDied\) \{/.test(page) && /The tower view was closed/.test(page),
   'the view closes itself without saying so, which is indistinguishable from a setting '
 + 'that did not stick -- the player opens it again and crashes again');

/*
 * ---------------------------------------------------------------------
 * THE SOUND BANK IS BOUNDED.
 * ---------------------------------------------------------------------
 * REPORTED: "It started kicking at wave 25 the first time. The 2nd time,
 * exactly at the same point, Wave 25" -- Safari killing the tab on an
 * iPhone, on a 246Mbps/6ms connection.
 *
 * Measured in his own resumed run: 31 audio objects live, ten distinct
 * effects at THREE copies each plus music, every one preloaded and
 * decoded. Artillery is 145KB, demolition 131KB, flamethrower 121KB --
 * seconds of audio apiece, and decoded PCM is roughly 350KB per second.
 *
 * It lands on an exact wave because a bank is only built the first time
 * a weapon actually fires: a big varied garrison works through its
 * weapon types as it sorties, so the banks accumulate and the ceiling
 * falls on the same wave every run. Chrome has no such ceiling, which is
 * why none of this was visible on a desktop.
 */
ok(/var SFX_COPIES    = 2;/.test(page),
   'the sound bank keeps three copies of every effect again. Three copies of a dozen '
 + 'multi-second clips is tens of megabytes of decoded audio on a phone');
ok(/var SFX_MAX_BANKS = 10;/.test(page),
   'there is no ceiling on how many sound banks a run can build, so a realm carrying more '
 + 'kinds of gun allocates more audio until the tab dies');
ok(/function sfxEvict\(\)/.test(page) && /while \(sfxOrder\.length > SFX_MAX_BANKS\)/.test(page),
   'nothing drops a bank once the cap is reached, so the cap is a number that is never '
 + 'enforced -- defined is not used');
ok(/sfxEvict\(\);/.test(page) && page.indexOf('sfxEvict();') > page.indexOf('sfxPool[name] = { list: pool'),
   'the eviction never runs after a new bank is added, which is the only moment the cap '
 + 'can ever be exceeded');
/* LRU, not "drop whatever". Evicting the bank that is firing every
   second means rebuilding it every second. */
ok(/function sfxTouch\(name\)/.test(page)
   && /if \(sfxPool\[name\]\) \{ sfxTouch\(name\); return sfxPool\[name\]; \}/.test(page),
   'a bank that is used constantly is not marked as recently used, so the cap evicts the '
 + 'busiest sound and rebuilds it on the next shot');
/* AND THE SRC IS LEFT ALONE ON THE WAY OUT -- blanking it fires an
   'error' on the element, which is the trap musicLoad() documents. */
ok(!/bank\.list\[i\]\.src = ''/.test(page),
   'eviction blanks the src, which fires an error event on the element -- the exact trap '
 + 'the music loader documents a few hundred lines down');

/*
 * AND THE MUSIC IS GATED THE SAME WAY AS THE EFFECTS.
 *
 * The tracks are 1.9-4.4MB each and the playlist advances by itself --
 * forty megabytes in audio/tracks. The effects were gated for phones;
 * the music never was, so a handset downloaded and decoded a song
 * nobody asked for while the game was trying to start.
 */
ok(/var stored = localStorage\.getItem\('rg-music'\);/.test(page),
   'the music preference is read inline again, so the phone default cannot be applied');
ok(/stored === null && window\.matchMedia &&\s*\n\s*\(window\.matchMedia\('\(max-width:560px\)'\)\.matches \|\|\s*\n\s*window\.matchMedia\('\(pointer:coarse\)'\)\.matches\)\) musicOn = false;/.test(page),
   'the music is not defaulted off on a touch device, so a phone pulls megabytes of audio '
 + 'nobody asked for while the game is starting');

echo_phone_test();
function echo_phone_test() {
  /*
   * AND THE "IS THIS A PHONE" TEST DOES NOT ROTATE. `(max-width:560px)`
   * alone is a PORTRAIT phone: turn the handset sideways, which is what
   * you do with a battlefield that runs left to right, and an iPhone
   * reports 900-odd pixels, reads as a desktop, and gets the full sound
   * bank -- the thing that was killing the tab.
   */
  ok(/\(pointer:coarse\)/.test(page),
     'the phone default is decided by viewport width alone, so a phone held sideways reads '
   + 'as a desktop and switches the sound back on');
  ok(/stored === null &&/.test(page),
     'the phone default overrides an explicit choice, so turning sound on on a phone no '
   + 'longer sticks');
}

/*
 * ---------------------------------------------------------------------
 * THE SEND-OFF CAN BE PUT AWAY.
 * ---------------------------------------------------------------------
 * REPORTED: "This should have the option to click outside and/or close.
 * Not everyone is going to want to play again or share. Some may just
 * want to close and review the aftermath of the game they just toiled
 * over for half an hour or more."
 *
 * Again and Share were the only two exits, and neither of them is "let
 * me look at what just happened" -- which after half an hour is the
 * likeliest thing somebody wants, and the modal is sitting directly on
 * top of it.
 */
ok(/id="rg-defeat-close"/.test(page),
   'the defeat modal has no close control, so the only ways out are playing again or '
 + 'posting to X');
ok(/if \(e\.target === defeatEl\) closeDefeat\(false\);/.test(page),
   'clicking the backdrop does not close the result');
/* AND ONLY THE BACKDROP. A click inside the card bubbles to the same
   listener with a different target -- selecting the wave number to copy
   it is a click too, and it must not dismiss the thing being read. */
var backdropFn = page.slice(page.indexOf("defeatEl.addEventListener('click'"),
                            page.indexOf("defeatEl.addEventListener('click'") + 220);
ok(backdropFn.indexOf('if (e.target === defeatEl)') !== -1,
   'the backdrop handler closes on any click that reaches it, so selecting text inside the '
 + 'card dismisses the result being read');
ok(/if \(e\.key !== 'Escape' && e\.key !== 'Esc'\) return;/.test(page),
   'Escape does not close the result');
/* ESCAPE MUST NOT BE STOLEN FROM THE RETREAT CONFIRM, which is a
   different question with its own answer and can be open over this. */
ok(/if \(confirmEl && !confirmEl\.hidden\) return;/.test(page),
   'Escape closes the defeat modal even while the retreat confirm is the thing on screen, '
 + 'so the wrong dialog answers');
/* FOCUS GOES SOMEWHERE DELIBERATE, and not the same place both times:
   somebody who pressed Again is about to press Hold again; somebody who
   dismissed it closed it to LOOK at something. */
ok(/function closeDefeat\(focusBegin\)/.test(page)
   && /if \(focusBegin && beginBtn\) beginBtn\.focus\(\);/.test(page),
   'every way of closing the result dumps focus in the same place, so dismissing it to read '
 + 'the board still puts the cursor on a button');
ok(/defeatOk\.addEventListener\('click', function \(\) \{ closeDefeat\(true\); \}\)/.test(page),
   'Again no longer moves focus to the button it is handing over to');
/* AND NOTHING IS LOST BY CLOSING: Begin is relabelled and un-hidden
   BEFORE the modal is shown, so the page behind it is already playable. */
ok(page.indexOf("beginBtn.textContent = 'Hold again';") < page.indexOf('showDefeat();'),
   'the Begin button is restored after the modal opens, so closing the modal can leave a '
 + 'page with no way to start again');

/*
 * ---------------------------------------------------------------------
 * THE BLACK BOX.
 * ---------------------------------------------------------------------
 * Three real faults were found and fixed chasing "it keeps freezing and
 * booting me", and none of them was his. The last theory died when he
 * said he was on an iPhone 17 -- which does not fall over for the
 * weight that was being cut. His own save, driven at a 383px viewport
 * from wave 25 to 32, sits flat at 53MB with no slow frames and no
 * errors; so does a run at wave 75 on a desktop.
 *
 * The measurements say healthy and his phone says otherwise, and these
 * checks protect the only thing that can close that gap.
 */
ok(/function rgReport\(why, note\)/.test(page),
   'there is no crash reporter, so the only evidence left is somebody describing a tab '
 + 'that has already gone');
ok(/navigator\.sendBeacon\('ajax\/guardians-report\.php'/.test(page),
   'the report is not sent with sendBeacon -- a fetch started as the page is torn away is '
 + 'cancelled with the document, which is exactly the moment worth hearing about');
/* THE TWO EVENTS THAT CATCH A CRASH FROM EITHER SIDE. */
ok(/addEventListener\('error', function \(e\) \{\s*\n\s*rgReport\('error'/.test(page),
   'a thrown error is not reported, and a thrown error is the one thing that would name a '
 + 'file and a line on his device');
ok(/if \(document\.hidden && S && S\.running\) rgReport\('hidden', ''\);/.test(page),
   'nothing is sent when the page goes away, which is the breadcrumb a killed tab usually '
 + 'does manage to leave');
/* AND IT CANNOT BECOME THE PROBLEM. */
ok(/if \(rgSaidIt >= 2 \|\| !navigator\.sendBeacon\) return;/.test(page),
   'the reporter is unbounded, so a flapping visibilitychange turns the black box into the '
 + 'thing filling the air');
ok(/try \{[\s\S]{0,1200}?\} catch \(e\) \{\}/.test(page.slice(page.indexOf('function rgReport'))),
   'the reporter can throw, which would make a crash reporter a second way to break the page');

console.log('\n' + (fails ? fails + ' FAILED' : 'all passed'));
process.exit(fails ? 1 : 0);
