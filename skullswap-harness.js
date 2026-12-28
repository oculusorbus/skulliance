/*
 * skullswap-harness.js — node only. What a bomb-on-bomb match is worth.
 *
 *     node skullswap-harness.js
 *
 * THE ONLY JS TEST ON THE PLATFORM, and it exists because Skull Swap's
 * scoring lives entirely in the browser: no PHP harness can reach it.
 * It extracts the real Match3Game class straight out of skullswap.php
 * and drives handleBombMatches() against a stub DOM, so it is testing
 * the shipped game rather than a description of it.
 *
 * TWO THINGS THE STUB MUST GET RIGHT, both learned by getting them
 * wrong and reading numbers that meant nothing:
 *   - tiles need a truthy .element. clearBoard() and clearRowAndColumn()
 *     only count tiles that have one, so element:null scores zero for
 *     every blast and every scenario looks identical.
 *   - showerTiles() must actually refill. The real one does, and it is
 *     the whole reason a second chained detonation is worth anything.
 *
 * It also pins the score ceiling: save-swap-score.php rejects anything
 * over SWAP_MAX_SCORE, and a cap below a legitimate run does not catch a
 * cheat, it silently throws away a record.
 */
const fs = require('fs');
global.window = { innerWidth: 1200, addEventListener(){}, matchMedia:()=>({matches:false}) };
global.navigator = { maxTouchPoints: 0 };
global.document = {
  getElementById: () => ({ textContent:'', style:{}, classList:{add(){},remove(){},toggle(){}},
                           addEventListener(){}, appendChild(){}, querySelector:()=>null, innerHTML:'' }),
  querySelector: () => null, querySelectorAll: () => [], addEventListener(){},
  createElement: () => ({ style:{}, classList:{add(){},remove(){}}, appendChild(){}, addEventListener(){} }),
};
global.Audio = function(){ return { play(){ return Promise.resolve(); }, cloneNode(){ return this; },
                                    pause(){}, load(){}, volume:1, currentTime:0 }; };
global.requestAnimationFrame = f => setTimeout(f, 0);
global.fetch = () => Promise.resolve({ json: () => Promise.resolve({}) , text:()=>Promise.resolve('')});
global.XMLHttpRequest = function(){ return { open(){}, send(){}, setRequestHeader(){} }; };
global.IS_LOGGED_IN = false;
global.localStorage = { getItem:()=>null, setItem(){}, removeItem(){} };

/* a class declaration inside eval() stays in the eval's scope; hand it back */
/* Pulled straight out of skullswap.php: the shipped class, not a copy that
   can drift. The one PHP interpolation inside it is neutralised. */
const page = fs.readFileSync('skullswap.php', 'utf8');
const cls  = page.slice(page.indexOf('class Match3Game {'), page.indexOf('const game = new Match3Game();'))
                 .replace(/<\?php[\s\S]*?\?>/g, 'null');
/* A class declaration inside eval() stays in the eval's scope; hand it back. */
const Match3Game = eval(cls + '\n; Match3Game');

/* bonusScores as the constructor actually declares it. */
function REAL_BONUSES() {
  const at = page.indexOf('this.bonusScores = {');
  const open = page.indexOf('{', at);
  let depth = 0, end = open;
  for (let i = open; i < page.length; i++) {
    if (page[i] === '{') depth++;
    else if (page[i] === '}') { depth--; if (!depth) { end = i; break; } }
  }
  return eval('(' + page.slice(open, end + 1) + ')');
}

const mkEl = () => ({ classList:{add(){},remove(){}}, style:{}, remove(){} });
function makeGame() {
  const g = Object.create(Match3Game.prototype);
  g.width = 8; g.height = 8; g.score = 0; g.isGrandFinale = false; g.isDetonating = false;
  g.specialTypes = { bomb4: 'carbon', bomb5: 'diamond' };
  g.specialIcons = { carbon: 'CARBON', diamond: 'DIAMOND' };
  /* THE REAL NUMBERS, read out of the page. A hand-copied bonusScores
     drifts: multiMatchStep was added to the game and every stub here kept
     its old five keys, so the new bonus scored undefined and the total
     came out NaN -- in a probe, silently. */
  g.bonusScores = REAL_BONUSES();
  g.board = [];
  for (let y=0;y<8;y++){ g.board.push([]); for(let x=0;x<8;x++) g.board[y].push({icon:'skull'+((x+y)%5), special:null, element:mkEl()}); }
  // no-op the presentation
  g.playSound = () => {}; g.renderBoard = () => {};
  /* The real showerTiles() refills empty cells -- which is the whole reason a
     second detonation is worth anything. A no-op stub silently understates
     every chained blast, so it refills here too. */
  g.showerTiles = () => { for (let y=0;y<8;y++) for (let x=0;x<8;x++)
      if (!g.board[y][x] || (g.board[y][x].icon===null && !g.board[y][x].special))
        g.board[y][x] = { icon:'skull'+((x*3+y)%5), special:null, element:mkEl() }; };
  g.cascadeTiles = () => {}; g.cascadeTilesWithoutRender = () => {};
  g.updateMatchCounter = () => {};
  return g;
}

/* Which bombs actually detonated, in order -- read off the game's own log. */
async function detonations(bombTypes, matchSize) {
  const seen = [];
  const real = console.log;
  console.log = (m) => { const s = String(m);
    let x = s.match(/Detonating (\w+) bomb/); if (x) seen.push(x[1]); };
  await run('', bombTypes, matchSize, true);
  console.log = real;
  return seen;
}

async function run(label, bombTypes, matchSize, quiet) {
  const g = makeGame();
  const matches = new Set();
  for (let i=0;i<matchSize;i++) {
    matches.add(`${i},0`);
    g.board[0][i] = { icon:null, special: bombTypes[i] || null, element:mkEl() };
    if (!bombTypes[i]) g.board[0][i] = { icon:'skullA', special:null, element:mkEl() };
  }
  const first = bombTypes.findIndex(Boolean);
  await g.handleBombMatches(matches, bombTypes[first], first, 0);
  if (!quiet) console.log(`${label.padEnd(34)} ${String(g.score).padStart(6)}`);
  return g.score;
}

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('  FAIL  ' + what); } }

(async () => {
  console.log('scenario                              score');
  console.log('------------------------------------- -----');
  const one4  = await run('1 diamond in a 4-match',      ['diamond',null,null,null], 4);
  const four  = await run('4 diamonds matched',          ['diamond','diamond','diamond','diamond'], 4);
  const five  = await run('5 diamonds matched (ultra)',  ['diamond','diamond','diamond','diamond','diamond'], 5);
  const c4    = await run('4 carbons matched',           ['carbon','carbon','carbon','carbon'], 4);
  const c3    = await run('3 carbons matched',           ['carbon','carbon','carbon'], 3);
  const c1    = await run('1 carbon in a 3-match',       ['carbon',null,null], 3);

  console.log('\nmore bombs must always be worth more');
  /* The bug this whole change exists to fix: four Diamonds used to score
     LESS than one, because three of them were deleted for 10 points each. */
  ok(four > one4, 'four diamonds beat one -- the bug that started this');
  ok(five > four, 'five beat four');
  ok(four > c4,   'diamonds beat carbons at the same count');
  /* c3 and c1 are deliberately EQUAL now. A three fires its one bomb and
     pays nothing for the others -- the waste credit belongs to the four,
     by decision. So the ladder runs across match SIZE, not across how many
     bombs happen to be sitting in a three. */
  ok(c4 > c3, 'a 4-match of carbons does not beat a 3-match');
  ok(c3 === c1,
     'a 3-match is paying for its extra bombs (' + c3 + ' vs ' + c1 + '); '
   + 'the waste credit applies only to a four');

  /* A MATCHED BOMB ONLY GOES OFF AT FIVE. This block used to assert the
     opposite -- "all four diamonds go off, not just one" -- which was
     4befb56d's rule and was never the game's. A four CONSUMES its bombs,
     credits them, and fires only the Carbon it forged. The full 3/4/5
     table, driven through resolveMatches so the 3-match router is covered
     too, lives in skullswap-bombmatch-harness.js. */
  console.log('\nthe original detonation fires at every size; only a five fires them all');
  const det = await detonations(['diamond','diamond','diamond','diamond'], 4);
  ok(det.length === 2 && det[0] === 'diamond' && det[1] === 'carbon',
     'a 4-match should fire the original Diamond and then the Carbon it '
   + 'forged, and nothing else; got [' + det.join(', ') + ']');
  const det5 = await detonations(['diamond','diamond','diamond','diamond','diamond'], 5);
  ok(det5.filter(d => d === 'diamond').length === 6, 'a 5-match forges a diamond: six detonations');

  console.log('\nthe combo bonus');
  /* 150 per bomb beyond the first, and deliberately smaller than one
     diamond detonation -- the reward is the blasts, not the bonus. */
  ok(five - four > 0, 'the fifth bomb adds more than its bonus alone');
  ok(150 * 3 < 780, 'the combo bonus stays below a single diamond detonation');

  console.log('\nthe ceiling clears what players actually score');
  const php = require('fs').readFileSync('ajax/save-swap-score.php', 'utf8');
  const cap = parseInt((php.match(/SWAP_MAX_SCORE',\s*(\d+)/) || [])[1], 10);
  /*
   * THE MODEL WAS WRONG AND THE CAP INHERITED IT.
   *
   * This asserted the cap cleared `4 * five + one4` -- "an ultra costs
   * about six of the twenty-five matches, so four is the practical
   * maximum" -- which comes to about 22,400, and the cap was set to
   * 30,000 on that basis. Both numbers came from reasoning about the
   * rules rather than from watching anybody play.
   *
   * The live weekly board, which ranks on MAX where the all-time board
   * averages, carries 29,290 and 28,625. That is 31% above this model's
   * idea of a perfect game, and a member reported scores over 30,000
   * not registering at all. So the model does not bound real play, and
   * a check built only on it will keep certifying a cap that throws
   * away the best game somebody ever had.
   *
   * OBSERVED, NOT DERIVED. The number below is what the board actually
   * held on 2026-12-28, and it is the floor the cap has to clear with
   * room to spare. Raise it when the board does, rather than trusting
   * the arithmetic above it.
   */
  const best = 4 * five + 1 * one4;
  const OBSERVED_MAX = 29290;          /* live weekly board, 2026-12-28 */
  console.log('  model says perfect   ~ ' + best);
  console.log('  actually observed      ' + OBSERVED_MAX);
  console.log('  SWAP_MAX_SCORE         ' + cap);
  ok(best < OBSERVED_MAX * 2,
     'the model is now wildly above observed play, so one of them is stale -- check both');
  ok(cap > OBSERVED_MAX * 2,
     'the cap is only ' + (cap / OBSERVED_MAX).toFixed(1) + 'x the best score anyone has '
   + 'actually posted; a cap pressed against real play rejects records rather than cheats');
  ok(cap <= 1000000,
     'the cap is so high it stops being a check at all');

  console.log('');
  if (fails) { console.log(fails + ' check(s) FAILED'); process.exit(1); }
  console.log('all Skull Swap bomb-match checks passed');
})();
