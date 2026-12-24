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
const { fpvAt, fpvLateral, fpvX, fpvScene, fpvAimLat, fpvAimStep,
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
ok(/\{ tracer\(f\.pos\); fpvFire\(f\.pos\); \}/.test(css),
   'the tower view does not fire when the flat field does, so one of them shows a shot the '
 + 'other does not');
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
