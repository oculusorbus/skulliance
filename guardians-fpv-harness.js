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

console.log('\nand it takes time to get there');
/*
 * REQUESTED: "the tower has a barrel... we should see it rotating back and
 * forth." A barrel that snaps is a barrel nobody sees rotate.
 */
ok(fpvAimStep(0, 1, 16) > 0 && fpvAimStep(0, 1, 16) < 1,
   'the barrel reaches the far side of the lane within a single frame, so the traverse is '
 + 'never seen');
ok(fpvAimStep(0, 1, 16) < fpvAimStep(0, 1, 50),
   'the traverse does not depend on elapsed time, so it runs at whatever the frame rate is');
ok(fpvAimStep(0, -1, 16) < 0, 'the barrel will not swing left');
ok(Math.abs(fpvAimStep(0, 1, 1e6)) <= 1, 'the barrel rotates past the edge of the lane');
ok(fpvAimStep(0.5, 0.5, 16) === 0.5, 'a barrel already on target drifts off it');
/* A full sweep should take a handful of steps: fast enough to answer a
   push, slow enough to read as a turret. */
const sweep = 2 / FPV_TRAVERSE;
ok(sweep > FPV_STEP * 2 && sweep < FPV_STEP * 10,
   'a full sweep of the lane takes ' + Math.round(sweep) + 'ms, which is either so fast it '
 + 'is a snap or so slow the turret never faces the fight');
/* THE SHOT LEAVES FROM THE BARREL, not from the aim: a shot taken
   mid-swing must go where the barrel actually points. */
ok(/lat: fpvBarrel/.test(css),
   'tower fire is aimed from the wanted direction rather than from where the barrel has '
 + 'actually swung to, which makes the rotation decorative and puts the shot somewhere the '
 + 'gun is not pointing');

console.log('\ntaking damage is felt, and reduced motion keeps the half that informs');
ok(/fpvHit\(!!f\.tough\)/.test(css),
   'nothing tells the view the wall was hit, so it never flashes');
ok(/S\.hp -= f\.tough \? 12 : 5;\s*\n[\s\S]{0,400}?fpvHit\(/.test(css),
   'the flash is not driven from the moment the wall actually loses health');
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
ok(/if \(target\.pos <= 100\) \{ tracer\(target\.pos\); fpvFire\(target\.pos\); \}/.test(css),
   'the tower fire is not drawn from the shot that was actually taken, so the picture does '
 + 'not show where or how often the Tower really fires');
ok(/target\.hp -= towerDamage\(\);[\s\S]{0,900}?tracer\(target\.pos\)/.test(css),
   'the streak is drawn somewhere other than the firing block, so it can show a shot that '
 + 'did not happen or miss one that did');
ok(!/wasBeyondPortal/.test(css),
   'the Portal-crossing flash is still there. It was the ONLY tower fire anybody saw, which '
 + 'made the Portal look like the Tower\'s range and made volleys look wasted until '
 + 'something crossed the line');
ok(/fpvFire\(target\.pos\)/.test(css) && /tracer\(target\.pos\)/.test(css),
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
ok(/if \(fpvShake > 0\) \{[\s\S]{0,200}?g\.translate\(/.test(css),
   'the shake does not move the camera, so the parapet stays rock steady while the field '
 + 'jumps around behind it');

console.log('\nthe turret points in three dimensions, not round a clock face');
/*
 * REPORTED: "the turret moves like the hand on a clock. It does not
 * project a realistic angle or match the angle the bullets are flying at.
 * It needs to look like a real turret as far as positioning and angle in
 * this environment."
 *
 * BOTH HALVES WERE ONE MISTAKE. The barrel was a rectangle rotated in the
 * PICTURE PLANE about a pivot below the frame, which is literally a clock
 * hand; and the bolts held a constant lateral and ran straight up the
 * lane, so they left in a direction the gun was not pointing. It is now a
 * line in the WORLD from the mount to a point with a depth, and the bolts
 * fly along the same line.
 */
ok(typeof fpvRay === 'function', 'there is no world-space ray, so the barrel is still drawn '
                               + 'in screen space');
/* A TURRET FORESHORTENS. Aimed up the middle it points away from you and
   covers almost no screen; swung to the side it lies across the view. A
   clock hand is the same length at every angle, which is the tell. */
const bx = FPV_W / 2, by = FPV_H * 1.02;
/*
 * THE MUZZLE GOES WHERE THE GUN IS AIMED, which is the property that
 * actually distinguishes a projected barrel from a rotated rectangle.
 *
 * NOT "it gets longer when it swings" -- that was my first assertion and
 * it is false for correct perspective: the muzzle sits a fixed fraction
 * along the line in the WORLD, so its lateral travel is that same
 * fraction of the target's, and a 30%-length barrel swings modestly on
 * screen. The check was encoding what I expected to see rather than what
 * the geometry does, and it failed against code that was right.
 */
const leftM  = fpvRay(-1, 0.55, FPV_BARREL_LEN);
const midM   = fpvRay(0,  0.55, FPV_BARREL_LEN);
const rightM = fpvRay(1,  0.55, FPV_BARREL_LEN);
ok(leftM.x < midM.x && midM.x < rightM.x,
   'the muzzle does not move with the aim, so the barrel points the same way whatever the '
 + 'gun is tracking');
ok(Math.abs(midM.x - bx) < 1e-9, 'aimed straight ahead the barrel is not pointing straight '
                               + 'ahead');
ok(Math.abs(rightM.x - bx) > 30,
   'the muzzle shifts by only ' + Math.round(Math.abs(rightM.x - bx)) + 'px across the whole '
 + 'lane, so the traverse is invisible');
/* AND IT RISES AS IT REACHES FURTHER OUT: aiming at the horizon puts the
   muzzle up toward it, aiming at the gate drops it. A clock hand pivoting
   in the picture plane does the opposite -- it sweeps an arc at constant
   radius. */
ok(fpvRay(0, 0.95, FPV_BARREL_LEN).y < fpvRay(0, 0.15, FPV_BARREL_LEN).y,
   'the barrel does not raise toward the horizon when the gun reaches further out, so depth '
 + 'is not part of the angle at all');
/* And the far end must be narrower than the near end: the taper IS the
   foreshortening you read. */
ok(fpvRay(0, 0.9, FPV_BARREL_LEN).s < fpvRay(0, 0.2, FPV_BARREL_LEN).s,
   'the muzzle is drawn the same size however far away it is aimed, so the barrel never '
 + 'appears to point away from you');
/* THE MOUNT DOES NOT MOVE. It is bolted to the tower you are standing in;
   only what it points at moves. */
ok(/var bx = FPV_W \/ 2, by = FPV_H \* 1\.02;/.test(css),
   'the turret mount is no longer a fixed point under the eye, so the whole gun slides '
 + 'across the screen as it traverses');
ok(!/g\.rotate\(/.test(css.slice(css.indexOf('function fpvTurret'), css.indexOf('function fpvTurret') + 2600)),
   'the barrel is still rotated in the picture plane, which is exactly the clock hand that '
 + 'was reported');

console.log('\nand the fire leaves along the barrel');
/*
 * A straight line in the world from the gun at (0,0) to a target at
 * (lat, d): at fraction u the shot is at (u*lat, u*d). Project each and
 * the bolt fans out along the barrel instead of running up the lane.
 */
const tgtLat = 0.8, tgtD = 0.9;
const muzzle = fpvRay(tgtLat, tgtD, FPV_BARREL_LEN);
const mid    = fpvRay(tgtLat, tgtD, 0.6);
const endPt  = fpvRay(tgtLat, tgtD, 1);
ok(muzzle.d < mid.d && mid.d < endPt.d, 'the shot does not travel away from the gun');
/* OFF-CENTRE ALL THE WAY. A bolt aimed hard right must be right of centre
   at every point of its flight, not just at the end. */
let offCentre = true;
for (let u = FPV_BARREL_LEN; u <= 1.0001; u += 0.05)
  if (fpvRay(tgtLat, tgtD, u).x <= FPV_W / 2) offCentre = false;
ok(offCentre,
   'a shot aimed to one side passes back through the middle of the lane, so it is running up '
 + 'the lane rather than along the barrel');
/*
 * IT MUST FAN OUT, NOT RUN PARALLEL. This is the exact reported bug and
 * the off-centre check above does NOT catch it -- a bolt holding a
 * constant lateral is off-centre the whole way too, just along the wrong
 * line. The difference is that a real shot leaves the gun near the middle
 * and spreads to the target's lateral, so at half flight it has travelled
 * only half the sideways distance. Caught by mutation.
 */
ok(Math.abs(fpvRay(1, 0.9, 0.5).x - fpvX(0.9 * 0.5, 1)) > 1,
   'the bolt holds its full sideways offset from the moment it is fired, so it runs up the '
 + 'lane parallel to the middle instead of fanning out along the barrel -- which is the '
 + 'reported mismatch between where the gun points and where the fire goes');
/* The lane offset grows along the flight: a tenth of the way out it has
   gone a tenth of the way across. */
const laneAt = u => (fpvRay(1, 0.9, u).x - FPV_W / 2) / (FPV_SPREAD_OF(fpvRay(1, 0.9, u).d));
function FPV_SPREAD_OF(d) { return 0.46 * FPV_W * fpvAt(d).s; }
ok(laneAt(0.4) < laneAt(0.9) - 0.1,
   'the shot does not spread further from the centre line as it travels, so it is not '
 + 'following a straight line out from the gun');
/* AND IT STARTS AT THE MUZZLE, not at the breech beside your head. */
ok(/var uu = FPV_BARREL_LEN \+ \(1 - FPV_BARREL_LEN\) \* u;/.test(css),
   'the bolt starts at the gun rather than at the mouth of the barrel, so it is drawn passing '
 + 'through the weapon');
ok(/var head = fpvRay\(bo\.lat, bo\.d, uu\);/.test(css),
   'the bolt is not plotted along the world ray, so it cannot match the barrel');
ok(!/fpvX\(hd, bo\.lat\)/.test(css),
   'the old constant-lateral flight path is still there');
/* THE BARREL AND THE BOLT MUST USE THE SAME FUNCTION, or they drift the
   first time either is touched. */
ok(/function fpvMuzzle\(\) \{\s*\n\s*return fpvRay\(fpvBarrel, fpvBarrelD, FPV_BARREL_LEN\);/.test(css),
   'the muzzle is worked out separately from the ray the bolts fly, so the two can disagree '
 + 'about where the gun is pointing');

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
ok(/fpvBarrelD = fpvAimStep\(fpvBarrelD, aimP\.d, ms\)/.test(css),
   'the barrel does not traverse in depth, so half the angle snaps while the other half '
 + 'eases');

console.log('\nthe lane runs all the way to the horizon');
/*
 * REPORTED as "dead land space where the land lines end prematurely",
 * with the band circled. It was not the sky: depth 1 is the furthest an
 * ATTACKER can be (pos 100), not the furthest the GROUND goes. At d=1 the
 * scale is still 0.1, which leaves a tenth of the ground band between the
 * end of the lane lines and the horizon -- about 23px of ground with no
 * lane drawn on it, which reads as unfinished.
 *
 * The vanishing point is where scale reaches zero: the lateral term goes
 * with it, so both edges meet at the centre of the horizon. Drawing to
 * that point is exact, not an extrapolation.
 */
ok(/g\.lineTo\(FPV_W \/ 2, hy\);/.test(css),
   'the lane edges stop at the furthest attacker rather than at the horizon, leaving a band '
 + 'of ground with no lane drawn on it');
/*
 * AND THEY FADE BEFORE THEY MEET. Running them to the true vanishing
 * point closed the band and was geometrically right, and still looked
 * wrong -- reported as "it goes to a single point which feels weird". It
 * does: nothing ever happens up there, since the horde stops at d=1, so
 * a hard apex is a dead triangle that pulls the eye to the one part of
 * the picture with nothing in it. The stroke fades out instead, so the
 * lane reads as continuing past what you can see.
 */
ok(/var lane = g\.createLinearGradient\(0, fpvAt\(0\)\.y, 0, hy\);/.test(css),
   'the lane edges are a flat stroke, so they converge on a hard point at the horizon -- '
 + 'correct perspective and bad drawing');
ok(/lane\.addColorStop\(1,\s*'rgba\(255,255,255,0\)'\)/.test(css),
   'the lane stroke does not reach zero alpha at the horizon, so the apex is still drawn');
/* BUILT IS NOT USED. Defining the gradient and then stroking a flat
   colour leaves the hard apex exactly as it was -- the same
   defined-but-never-called gap the readout check had, caught the same
   way. */
ok(/g\.strokeStyle = lane;/.test(css),
   'the fade is built and then not used as the stroke, so the lane still converges on a hard '
 + 'point');
ok(/haze\.addColorStop\(0, 'rgba\(120,160,190,\.18\)'\)/.test(css),
   'there is no haze on the horizon, so the ground meets the sky on a hard line and the far '
 + 'end reads as a cut rather than a distance');
ok(!/g\.lineTo\(fpvX\(1, e\), fpvAt\(1\)\.y\);/.test(css),
   'the old short lane edge is still there');
/* The gap this closes, computed rather than asserted as a magic number:
   at d=1 the ground is still a tenth of the way from the horizon. */
const shortfall = fpvAt(1).y - FPV_HORIZON * FPV_H;
ok(shortfall > 5,
   'this check is describing a projection where d=1 already reaches the horizon, so it '
 + 'proves nothing');
/* Both edges must meet, or the lane is a wedge that never closes. */
ok(Math.abs(fpvX(0, -1) - FPV_W / 2) > 100 && Math.abs(fpvX(0, 1) - FPV_W / 2) > 100,
   'the lane has no width at the near end');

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
/* IN THE SKY, which is the only empty part of the picture: the horizon is
   at 0.42 and the furthest attacker draws just below it. */
/*
 * AND IT STILL CLEARS THE HORIZON, which is the check that forced the
 * readout to become one row when the sky was cut to a third. The numbers
 * are read out of the source rather than restated, so shrinking the sky
 * again fails here instead of quietly putting the readout over the field.
 */
const baseM = /var pad = (\d+), base = (\d+);/.exec(css);
ok(baseM, 'the readout is not pinned to the top strip');
const hudBottom = baseM ? parseInt(baseM[2], 10) + 5 : 999;   /* + descender */
ok(hudBottom < FPV_HORIZON * FPV_H,
   'the readout reaches ' + hudBottom + 'px, past the horizon at '
 + Math.round(FPV_HORIZON * FPV_H) + ' -- so it covers the far end of the field, which is '
 + 'where the horde comes from');
/*
 * THE SKY IS NOT DEAD SPACE. It held 134px of a 320px view with nothing
 * in it but the readout, taking half the height from the field. Pinned
 * so it cannot creep back: the ground plane must own most of the view.
 */
const skyH = FPV_HORIZON * FPV_H, groundH = (FPV_GROUND - FPV_HORIZON) * FPV_H;
ok(groundH > skyH * 3,
   'the sky is ' + Math.round(skyH) + 'px against ' + Math.round(groundH) + 'px of field, so '
 + 'a good part of the view is empty air');
/* And not so little that the readout has nowhere to sit. */
ok(skyH > hudBottom + 6,
   'there is not enough sky left for the readout to sit in without touching the horizon');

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
ok(/id="rg-fpv-wrap" hidden/.test(page),
   'the view is not hidden in the markup, so it is on by default -- it was asked for off');
ok(/localStorage\.getItem\('rg-fpv'\) === '1'/.test(page),
   'the remembered setting is not read as an explicit opt-in, so anything other than a '
 + 'stored "off" turns it on');
ok(/catch \(e\) \{ return false; \}/.test(page),
   'a browser with site data blocked does not fall back to OFF');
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

console.log('\n' + (fails ? fails + ' FAILED' : 'all passed'));
process.exit(fails ? 1 : 0);
