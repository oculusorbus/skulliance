/*
 * pinball-resume-harness.js -- a run survives the phone being locked.
 *
 * WHOSE IDEA. Not an idea, a loss: the owner was thirty billion into an
 * epic run on his phone, took a call, locked the screen, and came back
 * to a game that had started again from ball one.
 *
 * iOS discards a backgrounded web view whenever it wants the memory and
 * the PWA returns by RELOADING, so there was nothing to pause -- the
 * page was gone. Only the counters are kept; a Planck world is not
 * something to serialise and is not what was lost.
 *
 * THE BALL IN PLAY IS FORFEIT, and that is the check that matters most
 * here. Hand the ball back and backgrounding the app becomes a free
 * retry on any ball going badly, which is infinite balls for the price
 * of a swipe.
 *
 *   node pinball-resume-harness.js
 */
global.window = global;
var R = '/Users/jeremiahbarber/Documents/GitHub/skulliance/';
global.planck = require(R + 'dist/planck-1.4.2.min.js');
require(R + 'pinball-engine.js');

function newG() { var g = new Pinball(); g.newGame(); return g; }
var fails = 0;
function ok(c, w) { if (!c) { fails++; console.log('FAIL  ' + w); } else console.log('ok    ' + w); }

// 1. a fresh, untouched game is not worth saving
ok(newG().snapshot() === null, 'an untouched game writes no snapshot');

// 2. a run in progress snapshots, and forfeits the ball in play
var g = newG();
g.score = 30000000000; g.ballNo = 2; g.skulls = 7; g.raidLevel = 4;
g.wardenRage = 9; g.bestFloor = 2; g.clock = 400; g.playMult = 31; g.locks = 2; g.lockLit = true;
var snap = g.snapshot();
ok(snap && snap.score === 30000000000, 'the score is kept: ' + (snap && snap.score));
ok(snap.ball === 3, 'the ball in play is forfeit, so it resumes on the next one (' + snap.ball + ')');

// 3. restoring brings the run back on a fresh engine
var g2 = newG();
var how = g2.restoreRun(snap);
ok(how === 'play', 'a run with balls left resumes');
ok(g2.score === 30000000000, 'score survived');
ok(g2.ballNo === 3 && !g2.over, 'resumes on ball 3');
ok(g2.skulls === 7 && g2.wardenRage === 9 && g2.raidLevel === 4, 'skulls, wardens and raids survived');
ok(g2.bestFloor === 2, 'deepest floor survived');
ok(g2.playMult === 31, 'the multiplier survived, which is most of the arc');

// 4. interrupted on the LAST ball: the run is over and must be bankable
var g3 = newG(); g3.score = 5e9; g3.ballNo = 3;
var last = g3.snapshot();
ok(last.ball === 4, 'last ball forfeits past the end');
var g4 = newG();
ok(g4.restoreRun(last) === 'over', 'an interruption on the last ball ends the run');
ok(g4.over === true && g4.score === 5e9, 'and it is bankable with its score intact');
ok(g4.ballsPerGame === 3, 'balls played still reads 3, so the save is not refused');

// 5. a finished game writes nothing
var g5 = newG(); g5.score = 1e6; g5.over = true;
ok(g5.snapshot() === null, 'a finished game writes no snapshot');

// 6. junk is refused
ok(newG().restoreRun(null) === '', 'null is refused');
ok(newG().restoreRun({ v: 99, score: 1e12 }) === '', 'an unknown version is refused');

console.log('');
console.log('-- pause --');

/* ---- pause, which the page's button drives ----
 *
 * P pauses on a keyboard and a phone has no keyboard, so the long runs
 * -- the ones worth pausing -- had no way to stop. The flag is the
 * render loop's and stays there; run() just hands the page a way in.
 */
(function () {
  var g = new Pinball(); g.newGame();
  var view = { draw: function () {}, clear: function () {} };
  /* run() installs the pause methods; it also books a rAF, so give it one. */
  var booked = 0;
  global.requestAnimationFrame = function () { booked++; };
  require(R + 'pinball-game.js');
  global.pinballRun(g, view);
  ok(typeof g.togglePause === 'function', 'run() exposes togglePause for the button');
  ok(g.paused() === false, 'a game starts unpaused');
  ok(g.togglePause() === true && g.paused() === true, 'the button can pause');
  ok(g.togglePause() === false && g.paused() === false, 'and resume');
  ok(g.setPaused(true) === true && g.setPaused(true) === true, 'setting it twice is not a toggle');
})();
/* THE EXIT CHECK IS LAST, and it was not: the recovery block ended with
   its own process.exit(1), so every pause check below it could fail
   without the harness failing. A suite that stops counting half way
   through is worse than one that does not run. */
console.log('');
if (fails) { console.log(fails + ' check(s) FAILED'); process.exit(1); }
console.log('all run-recovery and pause checks passed');
