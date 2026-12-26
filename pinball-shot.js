/*
 * pinball-shot.js -- a PNG of the table as it actually renders.
 *
 * The one thing no harness does is look at the screen, and the single
 * most expensive bug on this project (every flipper and the ball
 * silently not drawn) would have been caught by one glance. This takes
 * that glance and saves it, so it can be put in front of a person or
 * handed to an art tool as reference.
 *
 *   node pinball-shot.js [out.png] [deck 0|1|2]
 *
 * Headless Chrome is CONTAINED: throwaway profile, hard timeout, and
 * cleanup in a finally -- a stray headless instance blocks the user's
 * own Chrome from launching and cannot be killed from here.
 */
var fs = require('fs'), os = require('os'), path = require('path');
var cp = require('child_process');
var ROOT = __dirname;

var OUT  = process.argv[2] || path.join(ROOT, 'pinball-shot.png');
var DECK = parseInt(process.argv[3] || '0', 10) || 0;
/* --bare renders the GEOMETRY with no plate, which is what you send to
   the artist to be repainted. A plate is only ever right for the
   layout it was painted from, so the moment the chassis changes the
   old one is stale and has to be shot bare again. */
var BARE = process.argv.indexOf('--bare') >= 0;

var CHROME = [
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/Applications/Chromium.app/Contents/MacOS/Chromium',
  '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'
].filter(function (p) { try { fs.accessSync(p); return true; } catch (e) { return false; } })[0];

if (!CHROME) { console.log('SKIP -- no Chrome found'); process.exit(0); }

/* The real View against the real engine, settled for a moment so the
   board is not caught mid-launch, then parked on the deck asked for. */
var PAGE = [
'<!doctype html><meta charset=utf-8>',
'<style>html,body{margin:0;background:#05080c}canvas{display:block}</style>',
'<canvas id=c width=384 height=576></canvas>',
'<script src="pinball-palette.js"><\/script>',
'<script src="pinball-plate.js"><\/script>',
'<script src="pinball-tiles.js"><\/script>',
'<script src="dist/planck-1.4.2.min.js"><\/script>',
'<script src="pinball-engine.js"><\/script>',
'<script src="pinball-entities.js"><\/script>',
'<script src="pinball-game.js"><\/script>',
'<script>',
'var cv=document.getElementById("c");',
(BARE ? 'window.PBPlate=null;' : ''),
'var g=new Pinball(), v=new PinballView(cv,g);',
'g.newGame(); v.resize();',
'for(var i=0;i<90;i++) g.tick(1/240);',
'/* PARK THE CAMERA AFTER track(), NOT BEFORE IT.',
'   track() recomputes camY from the lowest ball every call, and the',
'   ball is on the Pit -- so setting the camera first and then calling',
'   track() wrote three identical files, and nobody (me included) had',
'   ever actually seen the Crypt or the Vault on screen. */',
'v.track(1);',
'v.deck=' + DECK + '; v.camY=' + DECK + '*Pinball.T.PITCH-0.80;',
'v.camTo=v.camY; v.snap=0;',
'v.draw();',
'<\/script>'
].join('\n');

var page = path.join(ROOT, '.pinball-shot.html');
fs.writeFileSync(page, PAGE);
var profile = fs.mkdtempSync(path.join(os.tmpdir(), 'pbshot-'));
try {
  cp.execSync('"' + CHROME + '" --headless --disable-gpu --no-sandbox' +
    ' --user-data-dir="' + profile + '" --virtual-time-budget=6000' +
    ' --window-size=384,576 --default-background-color=00000000' +
    ' --screenshot="' + OUT + '" "file://' + page + '" 2>/dev/null',
    { encoding: 'utf8', timeout: 90000 });
} catch (e) {
} finally {
  try { fs.rmSync(profile, { recursive: true, force: true }); } catch (e) {}
  try { fs.unlinkSync(page); } catch (e) {}
}

try {
  var st = fs.statSync(OUT);
  console.log('deck ' + DECK + ' -> ' + OUT + '  (' + Math.round(st.size / 1024) + ' KB)');
} catch (e) {
  console.log('FAIL -- no image was written');
  process.exit(1);
}
