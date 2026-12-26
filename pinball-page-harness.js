/*
 * pinball-page-harness.js -- does the actual PAGE work?
 *
 * WHY THIS EXISTS, and it is the third harness written for the same
 * reason in two days.
 *
 * Everything else here tests a piece. The trap harness tests geometry,
 * the render harness tests that draw() paints, the audio harness tests
 * the sound module. All of them passed while the shipped page was
 * frozen on its first frame and the plunger did nothing -- because the
 * one thing nobody tested was the PAGE: the real script tags in the
 * real order, the real init block, the real event listeners, and a
 * real key press.
 *
 * The bug was that the loop booked its next frame AFTER doing its
 * work, so one throw anywhere stopped the game permanently with the
 * controls apparently inert. No harness could see it because no
 * harness ran the loop.
 *
 * So this one lifts the init block STRAIGHT OUT OF pinball.php --
 * never a copy, because a copy drifts and then tests itself -- stands
 * it up in a real browser against the real files, and presses space.
 *
 *   node pinball-page-harness.js
 */
var fs = require('fs'), os = require('os'), path = require('path'), cp = require('child_process');
var ROOT = __dirname;

var CHROME = [
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/Applications/Chromium.app/Contents/MacOS/Chromium',
  '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'
].filter(function (p) { try { fs.accessSync(p); return true; } catch (e) { return false; } })[0];

if (!CHROME) { console.log('SKIP -- no Chrome. The page goes untested.'); process.exit(0); }

/* Lift the page's own init block and its script tags. */
var php = fs.readFileSync(path.join(ROOT, 'pinball.php'), 'utf8');
var init = php.match(/<script>\n\(function \(\) \{\n\tvar cv = document\.getElementById\('pb-canvas'\);([\s\S]*?)\n\}\)\(\);\n<\/script>/);
if (!init) { console.log('FAIL -- could not find the init block in pinball.php'); process.exit(1); }
var srcs = [];
php.replace(/<script src="([^"?]+)[^"]*"><\/script>/g, function (m, f) { srcs.push(f); return m; });
if (!srcs.length) { console.log('FAIL -- no script tags found in pinball.php'); process.exit(1); }

var body = "(function () {\n\tvar cv = document.getElementById('pb-canvas');" + init[1] + "\n})();";

/* The real stats/say/over markup, lifted out of pinball.php. */
var PHP = fs.readFileSync(path.join(ROOT, 'pinball.php'), 'utf8');
var mk = PHP.match(/<div class="pb-stats">[\s\S]*?<div class="pb-goal"[^>]*><\/div>/);
if (!mk) { console.log('FAIL -- could not find the stats block in pinball.php'); process.exit(1); }
var PAGE_MARKUP = mk[0].replace(/<\?php[\s\S]*?\?>/g, '') +
  '<div class="pb-plunge"><i id="pb-plunge"></i></div>' +
  '<div id="pb-over" hidden><b id="pb-final">0</b>' +
  '<h2 id="pb-over-t">GAME OVER</h2><button id="pb-again"></button></div>';

var PAGE = [
'<!doctype html><meta charset=utf-8><style>html,body{margin:0;background:#05080c}',
'#pb-canvas{display:block;width:420px;height:630px}</style>',
/*
 * THE MARKUP COMES OUT OF pinball.php, IT IS NOT INVENTED HERE.
 *
 * This harness used to hand-write the elements the init block needs,
 * including `<b id="pb-deck">`, which the real page HAS NEVER HAD. So
 * it was green on a page that threw on its first frame and every frame
 * after -- and because the throw happened part way through the draw
 * override, everything below it silently stopped: the plunger meter,
 * the GAME OVER card, and every talk() line the engine has ever
 * produced. The table was mute for its whole life and the one
 * instrument that could have noticed was testing a different page.
 *
 * A harness that builds its own page cannot test the page. It lifts
 * the real stats block now, by the same approach it already uses to
 * lift the init script.
 */
PAGE_MARKUP,
'<div id="pb-over" hidden><h2 id="pb-over-t"></h2><b id="pb-final">0</b><button id="pb-again">x</button></div>',
'<canvas id="pb-canvas" width="420" height="630"></canvas>',
/*
 * A CONTROLLABLE requestAnimationFrame, installed BEFORE the page's
 * scripts, so the game's own loop is exercised through its real path.
 *
 * Headless Chrome never fires rAF, so an earlier version of this
 * harness called tick() by hand -- which tested the engine and the
 * wiring but NOT the loop, and therefore could not see the bug it was
 * written for: a loop that booked its next frame after its work, so
 * one throw froze the game forever. Mutation-testing it proved the
 * blind spot: the broken loop passed.
 *
 * Now pump() runs whatever the loop actually scheduled. If the loop
 * stops scheduling, the clock stops, and the harness says so.
 */
'<script>',
'window.__err=[];window.onerror=function(m,s,l){window.__err.push(m+" @"+l);};',
'window.__q=[]; window.__t=0;',
'window.requestAnimationFrame=function(fn){ window.__q.push(fn); return window.__q.length; };',
'window.cancelAnimationFrame=function(){};',
'window.pump=function(n){ for(var i=0;i<n;i++){ var q=window.__q; window.__q=[];',
'  if(!q.length) return i; window.__t+=16.67;',
'  for(var j=0;j<q.length;j++){ try{ q[j](window.__t); }catch(e){ window.__err.push("rAF threw: "+e.message); } } }',
'  return n; };',
'<\/script>'
].concat(srcs.map(function (f) { return '<script src="' + f + '"><\/script>'; }))
 .concat([
'<script>', body, '<\/script>',
/*
 * Headless Chrome does not run requestAnimationFrame, so the loop is
 * driven by hand at a fixed step. That tests everything the loop does
 * -- the engine, the HUD wrapper, the audio hooks -- without depending
 * on a frame callback this environment will not deliver.
 */
'<script>',
/* Track the FURTHEST the ball ever got, not where it happens to be
   when the clock stops -- a ball that launched, played and drained is
   back at the plunger, which looks identical to one that never left. */
'var minX=99, maxY=-99;',
/* drive() now runs the GAME'S OWN LOOP, whatever it scheduled. */
'function drive(n){ var g=window.PB;',
'  for(var i=0;i<n;i++){ var ran=window.pump(1); if(!ran) break;',
'    var b=g.balls[0]; if(b){ var p=b.getPosition(); if(p.x<minX)minX=p.x; if(p.y>maxY)maxY=p.y; } } }',
'setTimeout(function(){',
'  var out={err:window.__err.slice(), steps:{}};',
'  try{',
'    var g=window.PB;',
'    out.steps.booted = !!g;',
'    out.steps.served = g && g.balls.length === 1 && g.ready === true;',
'    drive(30);',
'    out.clockEarly = +g.clock.toFixed(2);',
'    out.steps.ticking = g.clock > 0.3;',
'    out.queued = window.__q.length;',
'    out.steps.keepsScheduling = window.__q.length > 0;',
'    window.dispatchEvent(new KeyboardEvent("keydown",{key:" ",bubbles:true}));',
'    drive(45);',
'    out.plunger = +g.plunger.toFixed(2);',
'    out.steps.charges = g.plunger > 0.4;',
'    window.dispatchEvent(new KeyboardEvent("keyup",{key:" ",bubbles:true}));',
'    drive(4);',
'    out.launchV = g.balls[0] ? +g.balls[0].getLinearVelocity().y.toFixed(1) : 0;',
'    out.steps.launches = out.launchV > 10;',
'    drive(360);',
'    out.reached = [+minX.toFixed(2), +maxY.toFixed(2)];',
'    out.steps.inPlay = minX < 4.6 && maxY > 5.0;',
'    out.flipRest = +g.flipL.body.getAngle().toFixed(3);',
'    window.dispatchEvent(new KeyboardEvent("keydown",{key:"ArrowLeft",bubbles:true}));',
'    out.heldAfterKey = g.flipL.held;',
'    drive(20);',
'    out.flipUp = +g.flipL.body.getAngle().toFixed(3);',
'    out.steps.flips = (out.flipUp - out.flipRest) > 0.6;',
'    window.dispatchEvent(new KeyboardEvent("keyup",{key:"ArrowLeft",bubbles:true}));',
'    window.dispatchEvent(new KeyboardEvent("keydown",{key:"ArrowUp",bubbles:true}));',
'    out.steps.upArrow = g.plungerHeld === true;',
'  }catch(e){ out.threw = e.message; }',
'  out.err = window.__err.slice();',
'  document.title = JSON.stringify(out);',
'}, 700);',
'<\/script>'
]).join('\n');

var page = path.join(ROOT, '.page-harness.html');
fs.writeFileSync(page, PAGE);
var profile = fs.mkdtempSync(path.join(os.tmpdir(), 'pbpage-'));
var dom = '';
try {
  dom = cp.execSync('"' + CHROME + '" --headless --disable-gpu --no-sandbox --user-data-dir="' +
    profile + '" --dump-dom --virtual-time-budget=15000 "file://' + page + '" 2>/dev/null',
    { encoding: 'utf8', timeout: 90000 });
} catch (e) { dom = (e.stdout || '').toString(); }
finally {
  try { fs.rmSync(profile, { recursive: true, force: true }); } catch (e) {}
  try { fs.unlinkSync(page); } catch (e) {}
}

var m = dom.match(/<title>([\s\S]*?)<\/title>/);
if (!m) { console.log('FAIL -- the page produced nothing'); process.exit(1); }
var r;
try { r = JSON.parse(m[1].replace(/&quot;/g, '"').replace(/&amp;/g, '&')); }
catch (e) { console.log('FAIL -- unreadable: ' + m[1].slice(0, 300)); process.exit(1); }

var fails = 0;
function ok(cond, label, detail) {
  if (!cond) fails++;
  console.log((cond ? '  ok   ' : '  FAIL ') + label + (detail ? '   ' + detail : ''));
}
console.log('CRYPT RAIDER -- the page, driven as a player drives it\n');
ok(!r.threw, 'the init block runs', r.threw || '');
ok(!r.err || !r.err.length, 'no uncaught errors', (r.err || []).join(' | '));
ok(r.steps.booted, 'the game object exists');
ok(r.steps.served, 'a ball is served and the plunger is armed');
ok(r.steps.ticking, 'the loop advances the clock', 'clock ' + r.clockEarly + 's');
ok(r.steps.keepsScheduling, 'the loop keeps booking the next frame',
   r.queued + ' frame(s) queued -- 0 means the game has frozen');
ok(r.steps.charges, 'SPACE charges the plunger', 'reached ' + r.plunger);
ok(r.steps.launches, 'releasing SPACE launches the ball', r.launchV + ' u/s');
ok(r.steps.inPlay, 'the ball reaches the playfield',
   'furthest in x ' + (r.reached ? r.reached[0] : '?') + ', highest y ' + (r.reached ? r.reached[1] : '?'));
ok(r.steps.flips, 'LEFT ARROW moves the left flipper',
   'rest ' + r.flipRest + ' -> ' + r.flipUp + ' rad, held=' + r.heldAfterKey);
ok(r.steps.upArrow, 'UP ARROW also works the plunger');

console.log('\n' + (fails ? 'FAIL -- ' + fails + ' check(s). The page is not playable.'
                          : 'PASS -- the page is playable'));
process.exit(fails ? 1 : 0);
