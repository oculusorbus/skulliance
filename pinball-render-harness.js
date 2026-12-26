/*
 * pinball-render-harness.js -- does the game actually DRAW?
 *
 * WHY THIS EXISTS, stated plainly so nobody removes it.
 *
 * A build shipped in which the flippers and the ball were not drawn at
 * all. Box2D prepends fixtures, so when a round cap was added to the
 * flipper tip that circle became the first fixture; the renderer read
 * m_vertices off it, got undefined, threw, and draw() aborted part way
 * through. The physics was perfect. The bottom of the table was blank.
 * The owner's first words on seeing it were "there's not even a
 * plunger anymore".
 *
 * Every other harness passed, and every other harness would pass
 * again, because they all measure the SIMULATION and none of them
 * renders a pixel. A whole class of bug -- anything between the world
 * and the screen -- was invisible to all of them.
 *
 * So this one opens the real renderer in a real browser, draws a real
 * frame, and asks two questions:
 *
 *   1. Did draw() throw? (It did, silently, for hours.)
 *   2. Is the thing that should be at these coordinates actually
 *      there, as pixels?
 *
 * It needs Chrome. If Chrome is missing it SKIPS rather than fails,
 * because a harness that cannot run is not a harness that passes --
 * but it says so loudly.
 *
 *   node pinball-render-harness.js
 */
var fs = require('fs'), os = require('os'), path = require('path');
var cp = require('child_process');
var ROOT = __dirname;

var CHROME = [
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/Applications/Chromium.app/Contents/MacOS/Chromium',
  '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'
].filter(function (p) { try { fs.accessSync(p); return true; } catch (e) { return false; } })[0];

if (!CHROME) {
  console.log('SKIP -- no Chrome found. This harness is the only thing that');
  console.log('        looks at the screen; without it, renderer bugs ship.');
  process.exit(0);
}

/*
 * The page under test. It drives the REAL View against the REAL
 * engine -- no stand-ins, because the bug this exists to catch lived
 * in exactly the seam a stand-in would have replaced.
 *
 * Every error is captured rather than allowed to vanish into the
 * console, because the original failure was a silent throw.
 */
var PAGE = [
'<!doctype html><meta charset=utf-8><style>html,body{margin:0;background:#05080c}</style>',
'<canvas id=c width=420 height=700></canvas>',
'<script>window.__err=[];window.onerror=function(m){window.__err.push(String(m));};<\/script>',
'<script src="pinball-palette.js"><\/script>',
'<script src="dist/planck-1.4.2.min.js"><\/script>',
'<script src="pinball-engine.js"><\/script>',
'<script src="pinball-entities.js"><\/script>',
'<script src="pinball-game.js"><\/script>',
'<script>',
'var out={err:window.__err,probe:{}};',
'try{',
'  var cv=document.getElementById("c");',
'  var g=new Pinball(), v=new PinballView(cv,g);',
'  g.newGame(); v.resize(); v.track(1);',
'  for(var i=0;i<90;i++) g.tick(1/240);',
'  v.track(1);',
'  v.draw();                       /* the frame under test */',
'  var T=Pinball.T;',
/*
 * PROBE THE NATIVE BUFFER, not the screen.
 *
 * Everything is drawn into a 192x288 buffer and blitted up, so world
 * coordinates map to BUFFER pixels. Reading the visible canvas at
 * those coordinates samples whatever the upscale happens to put there
 * -- which is how this harness reported a missing right flipper and a
 * lit control patch on a frame that was in fact drawn correctly.
 *
 * And "lit" now means DIFFERENT FROM THE GROUND, not merely bright:
 * the playfield is painted in the deck's own surface ramp instead of
 * near-black, so a brightness threshold reads the floor as an object.
 */
'  var bc = v.bctx, W = v.nw, H = v.nh;',
'  var img = bc.getImageData(0,0,W,H).data;',
'  var g0 = (function(){ var i=((H-6)*W + 6)*4; return [img[i],img[i+1],img[i+2]]; })();',
'  function lit(wx,wy,r){',
'    var x=Math.round(v.px(wx)), y=Math.round(v.py(wy)), n=0, tot=0;',
'    for(var dx=-r;dx<=r;dx++) for(var dy=-r;dy<=r;dy++){',
'      var px=x+dx, py=y+dy;',
'      if(px<0||py<0||px>=W||py>=H) continue;',
'      var i=(py*W+px)*4; tot++;',
'      var dd=Math.abs(img[i]-g0[0])+Math.abs(img[i+1]-g0[1])+Math.abs(img[i+2]-g0[2]);',
'      if(dd>40) n++;',
'    }',
'    return tot? n/tot : 0;',
'  }',
'  var d0=g.decks[0];',
'  out.probe.leftFlipper  = lit(d0.flipL.body.getPosition().x+0.34, d0.flipL.body.getPosition().y-0.19, 5);',
'  out.probe.rightFlipper = lit(d0.flipR.body.getPosition().x-0.34, d0.flipR.body.getPosition().y-0.19, 5);',
'  var b=g.balls[0];',
'  out.probe.ball = b ? lit(b.getPosition().x, b.getPosition().y, 4) : -1;',
'  out.probe.ballAt = b ? [+b.getPosition().x.toFixed(2), +b.getPosition().y.toFixed(2)] : null;',
'  out.probe.sling = lit(1.60, 3.40, 6);',
'  out.probe.reaper = lit(2.64, 4.50, 6);',
'  out.probe.vaultBank = lit(1.50, 4.56, 6);',
'  out.probe.bumper = lit(1.79, 4.50, 7);',
'  out.probe.emptyMid = lit(3.00, 2.70, 4);',
'  out.ready = g.ready; out.balls = g.balls.length;',
'}catch(e){ out.err.push("THREW: "+(e&&e.message)); }',
'document.title=JSON.stringify(out);',
'<\/script>'
].join('\n');

var page = path.join(ROOT, '.render-harness.html');
fs.writeFileSync(page, PAGE);

var profile = fs.mkdtempSync(path.join(os.tmpdir(), 'pbrender-'));
var dom = '';
try {
  dom = cp.execSync('"' + CHROME + '" --headless --disable-gpu --no-sandbox' +
    ' --user-data-dir="' + profile + '" --dump-dom --virtual-time-budget=6000' +
    ' "file://' + page + '" 2>/dev/null', { encoding: 'utf8', timeout: 90000 });
} catch (e) {
  dom = (e.stdout || '').toString();
} finally {
  /* Always clean up: a stray headless profile blocks the user's own
     Chrome from launching, and I cannot kill it for them. */
  try { fs.rmSync(profile, { recursive: true, force: true }); } catch (e) {}
  try { fs.unlinkSync(page); } catch (e) {}
}

var m = dom.match(/<title>([\s\S]*?)<\/title>/);
if (!m) { console.log('FAIL -- the page produced no result at all'); process.exit(1); }
var r;
try { r = JSON.parse(m[1].replace(/&quot;/g, '"').replace(/&amp;/g, '&')); }
catch (e) { console.log('FAIL -- unreadable result: ' + m[1].slice(0, 200)); process.exit(1); }

var fails = 0;
function check(ok, label, detail) {
  if (!ok) fails++;
  console.log((ok ? '  ok   ' : '  FAIL ') + label + (detail ? '   ' + detail : ''));
}

console.log('CRYPT RAIDER -- renderer\n');
check(!r.err || !r.err.length, 'draw() completes without throwing',
      (r.err && r.err.length) ? r.err.join(' | ') : '');
check(r.probe.leftFlipper  > 0.15, 'the left flipper is on screen',  'lit ' + (r.probe.leftFlipper  * 100 | 0) + '%');
check(r.probe.rightFlipper > 0.15, 'the right flipper is on screen', 'lit ' + (r.probe.rightFlipper * 100 | 0) + '%');
check(r.probe.ball > 0.10, 'the ball is on screen', 'lit ' + (r.probe.ball * 100 | 0) + '%  at ' + JSON.stringify(r.probe.ballAt));
check(r.probe.sling > 0.15, 'a slingshot is on screen', 'lit ' + (r.probe.sling * 100 | 0) + '%');
check(r.probe.reaper > 0.15, 'a Reaper shoulder is on screen', 'lit ' + (r.probe.reaper * 100 | 0) + '%');
check(r.probe.vaultBank > 0.15, 'the Vault Door bank is on screen', 'lit ' + (r.probe.vaultBank * 100 | 0) + '%');
check(r.probe.bumper > 0.15, 'a pop bumper is on screen', 'lit ' + (r.probe.bumper * 100 | 0) + '%');
/* The control. If this one lights up, the probe is measuring the
   background and every result above is meaningless. */
check(r.probe.emptyMid < 0.12, 'CONTROL: open playfield reads as empty',
      'lit ' + (r.probe.emptyMid * 100 | 0) + '%');

console.log('\n' + (fails ? 'FAIL -- ' + fails + ' check(s): something between the world and the screen is broken'
                          : 'PASS -- the table draws'));
process.exit(fails ? 1 : 0);
