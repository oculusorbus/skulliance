/* dhcarena-board-harness.js — CLI only. No browser, no network.
 *
 *     node dhcarena-board-harness.js
 *
 * paintBoard() used to replace the whole grid's innerHTML on every
 * cascade step. Reported on iOS: a long chain flickers and then the
 * screen goes black until the page is reloaded, while two or three
 * steps are always fine.
 *
 * Every cell's glyph is a `-webkit-mask` with a `filter: drop-shadow`
 * on it, and both are compositing triggers on WebKit — so each rebuild
 * threw away 49 decoded masks and 49 layers and built them again.
 *
 * It updates the nodes in place now, and THE INVARIANT IS THAT THE TWO
 * PATHS AGREE: whatever the grid looks like after an update must be
 * exactly what a fresh build would have produced. If they ever diverge
 * the board silently shows the wrong gems, which is far worse than the
 * bug being fixed.
 */
const fs = require('fs'), path = require('path');
let fail = 0;
const ok = (c, what) => { if (!c) { fail++; console.log('  FAIL  ' + what); } };

/* ---- the smallest DOM paintBoard actually touches -------------------- */
class El {
  constructor(tag){ this.tag=tag; this.children=[]; this._cls=''; this._style=new Map();
                    this._text=''; this._html=null; }
  get className(){ return this._cls; } set className(v){ this._cls=v; }
  get style(){ const m=this._style; return {
    setProperty:(k,v)=>m.set(k,v), getPropertyValue:(k)=>m.has(k)?m.get(k):'',
    set gridTemplateColumns(v){ m.set('grid-template-columns', v); },
    get gridTemplateColumns(){ return m.get('grid-template-columns')||''; },
    /* previewDrag() writes these straight onto a cell. The old rebuild
       destroyed the node and took them with it; now the node survives. */
    set transform(v){ m.set('transform', v); },  get transform(){ return m.get('transform')||''; },
    set transition(v){ m.set('transition', v); },get transition(){ return m.get('transition')||''; },
    set zIndex(v){ m.set('z-index', v); },       get zIndex(){ return m.get('z-index')||''; } }; }
  querySelectorAll(sel){
    const want = sel.replace('.','') , out = [];
    const walk = (n) => n.children.forEach(c => {
      if (c._cls.split(/\s+/).includes(want)) out.push(c);
      walk(c);
    });
    walk(this);
    return out;
  }
  set innerHTML(h){ this._html=h; this.children = parse(h); }
  get innerHTML(){ return this._html !== null ? this._html : this.children.map(serialize).join(''); }
  querySelector(sel){
    const want = sel.replace('.','');
    const walk = (n) => {
      for (const c of n.children) {
        if (c._cls.split(/\s+/).includes(want)) return c;
        const d = walk(c); if (d) return d;
      }
      return null;
    };
    return walk(this);
  }
}
/* A parser for exactly the markup paintBoard emits, and nothing else. */
function parse(html){
  const out = [];
  const cellRe = /<div class="([^"]*)" data-i="(\d+)" style="--gc:([^"]*)"><span class="bglow"><div class="g"><span class="em">([\s\S]*?)<\/span><\/div><\/span><\/div>/g;
  let m;
  while ((m = cellRe.exec(html))) {
    const cell = new El('div'); cell._cls = m[1]; cell._style.set('--gc', m[3]);
    const glow = new El('span'); glow._cls = 'bglow';
    const g    = new El('div');  g._cls = 'g';
    const em   = new El('span'); em._cls = 'em'; em._html = m[4];
    g.children=[em]; glow.children=[g]; cell.children=[glow];
    out.push(cell);
  }
  return out;
}
function serialize(n){
  if (n._cls === 'em') return '<span class="em">' + (n._html || '') + '</span>';
  if (n._cls === 'g')  return '<div class="g">' + n.children.map(serialize).join('') + '</div>';
  if (n._cls === 'bglow') return '<span class="bglow">' + n.children.map(serialize).join('') + '</span>';
  return '<div class="' + n._cls + '" data-i="" style="--gc:' + n._style.get('--gc') + '">'
       + n.children.map(serialize).join('') + '</div>';
}
/* A stable picture of the grid, for comparing the two paths. */
const snapshot = (grid) => grid.children.map(c => {
  const em = c.querySelector('.em');
  return c._cls + '|' + c._style.get('--gc') + '|' + (em ? em.innerHTML : '');
}).join('\n');

/* ---- paintBoard, lifted out of the page ------------------------------ */
const src = fs.readFileSync(path.join(__dirname, 'dhcarena.php'), 'utf8');
const a = src.indexOf('function paintBoard(');
const b = src.indexOf('function paintChrome(');
ok(a > -1 && b > a, 'paintBoard() could not be lifted out of dhcarena.php');
const body = src.slice(a, b);
ok(!/gridEl\.innerHTML = h;\s*\n\s*paintBombKey/.test(body),
   'paintBoard() still replaces the whole grid on every call, which is the iOS bug');

/* The handful of globals it reads. */
const N = 7, BOMB_CROSS = 1, BOMB_BOARD = 2;
const SHAPE = ['s0','s1','s2','s3','s4','s5','s6'];
let S = { board: [], bomb: [] };
const gemInfo = (side, v) => ({ icon: v % 2 ? 'blade' : null, emoji: '*' });
const iconUrl = (n) => 'icons/' + n + '.svg';
const paintBombKey = () => {};
let gridEl = new El('div');
/* The real clearOffsets(), lifted too rather than reimplemented -- it is
   the drag's own undo and paintBoard is meant to call exactly it. */
const coA = src.indexOf('function clearOffsets(');
const coBody = src.slice(coA, src.indexOf('function previewDrag('));
ok(coA > -1 && coBody.length > 0, 'clearOffsets() could not be lifted out of dhcarena.php');

const paintBoard = new Function('N','BOMB_CROSS','BOMB_BOARD','SHAPE','gemInfo','iconUrl',
  'paintBombKey','getS','getGrid',
  'var gridEl;' + coBody + body
  + '; return function(d,s){ S = getS(); gridEl = getGrid(); return paintBoard(d,s); };'
)(N, BOMB_CROSS, BOMB_BOARD, SHAPE, gemInfo, iconUrl, paintBombKey, () => S, () => gridEl);

const randomBoard = (seed) => {
  let x = seed, board = [], bomb = [];
  const r = () => (x = (x * 1103515245 + 12345) & 0x7fffffff) / 0x7fffffff;
  for (let i = 0; i < N * N; i++) {
    board.push(Math.floor(r() * 7));
    bomb.push(r() < 0.08 ? (r() < 0.5 ? BOMB_CROSS : BOMB_BOARD) : 0);
  }
  return { board, bomb };
};

console.log('the two paths agree, step after step');
{
  /* A fresh grid rebuilt from scratch, versus one updated in place --
     the same sequence of boards through both. */
  let built = new El('div'), updated = new El('div');
  let diverged = 0, rebuilds = 0;
  for (let step = 1; step <= 40; step++) {
    S = randomBoard(step * 7919);
    const drop = step % 3 === 0, settle = step % 5 === 0;

    gridEl = built; built = new El('div'); gridEl = built;   /* always a cold grid */
    paintBoard(drop, settle);
    const fresh = snapshot(built);

    gridEl = updated;
    const before = updated.children.length;
    paintBoard(drop, settle);
    if (updated.children.length !== before) rebuilds++;
    if (snapshot(updated) !== fresh) diverged++;
  }
  ok(diverged === 0,
     diverged + ' of 40 steps rendered differently in place than from scratch, so the '
     + 'board shows gems that are not on it');
  ok(rebuilds === 1,
     'the grid was rebuilt ' + rebuilds + ' time(s) over 40 steps; it should build once '
     + 'and update thereafter, which is the whole point of the change');
}

console.log('\nthe nodes survive, which is what keeps the masks decoded');
{
  let grid = new El('div'); gridEl = grid;
  S = randomBoard(1); paintBoard(false, false);
  const first = grid.children.slice();
  for (let step = 2; step <= 12; step++) { S = randomBoard(step * 31); paintBoard(true, false); }
  let kept = 0;
  for (let i = 0; i < first.length; i++) if (grid.children[i] === first[i]) kept++;
  ok(kept === N * N,
     'only ' + kept + ' of ' + (N * N) + ' cells survived twelve steps; a replaced cell '
     + 'throws away its decoded mask and its layer, which is the iOS failure');
}

console.log('\na board that changes size still rebuilds');
{
  let grid = new El('div'); gridEl = grid;
  S = randomBoard(5); paintBoard(false, false);
  ok(grid.children.length === N * N, 'the first build did not produce one cell per square');
  grid.children.pop();                       /* as if the grid had been resized */
  S = randomBoard(6); paintBoard(false, false);
  ok(grid.children.length === N * N,
     'a grid with the wrong number of cells was updated in place instead of rebuilt, so '
     + 'the board stays the wrong size');
}

console.log('\na repaint clears what the drag left on the cells');
{
  /*
   * REPORTED immediately after the rebuild was removed: "i grab and move
   * tiles and then tiles elsewhere switch/move... a match was there then
   * changed."
   *
   * previewDrag() slides cells by writing style.transform, transition
   * and zIndex onto them. `gridEl.innerHTML = h` destroyed those nodes
   * and took the leftovers with them, so a transform that was never
   * cleared was invisible. Reusing the nodes means it SURVIVES -- and a
   * tile sitting one cell over looks exactly like a board that
   * rearranged itself.
   */
  let grid = new El('div'); gridEl = grid;
  S = randomBoard(3); paintBoard(false, false);          /* cold build */

  /* Mid-drag: three cells shoved sideways, as previewDrag leaves them. */
  [0, 5, 23].forEach(i => {
    grid.children[i].style.transform = 'translateX(40px) scale(1.06)';
    grid.children[i].style.transition = 'transform .12s';
    grid.children[i].style.zIndex = '5';
  });
  grid.children[7].className += ' sel';

  S = randomBoard(4); paintBoard(false, false);           /* the move resolves */

  let stuck = grid.children.filter(c => c.style.transform !== ''
                                     || c.style.transition !== ''
                                     || c.style.zIndex !== '').length;
  ok(stuck === 0,
     stuck + ' cell(s) kept the offset the drag left on them, so tiles stay displaced '
     + 'after the move resolves -- which reads as the board moving on its own');
  ok(!grid.children[7].className.split(/\s+/).includes('sel'),
     'the selected class survived the repaint, so a cell stays lit after its move');
  /* And it uses the drag's own undo rather than a second copy of it. */
  ok(/clearOffsets\(\);/.test(body),
     'paintBoard() clears the offsets with its own inline copy instead of calling '
     + 'clearOffsets(), so the two can disagree about what a drag leaves behind');
}

console.log('\nthe battle log cannot grow without limit');
{
  /* Only emptied between battles, so a long one -- the case the black
     screen was reported on -- grew it forever. */
  ok(/while \(l\.childElementCount > LOG_MAX\) l\.removeChild\(l\.firstElementChild\);/.test(src),
     'logLine() still appends without ever trimming, so a long battle grows the DOM all the '
     + 'way through it');
  const cap = /var LOG_MAX = (\d+);/.exec(src);
  ok(cap && +cap[1] > 0 && +cap[1] <= 400,
     'the log cap is missing or too loose to be a cap at all');
  /* The oldest go, not the newest: the box is scrolled to the bottom. */
  ok(/removeChild\(l\.firstElementChild\)/.test(src) && !/removeChild\(l\.lastElementChild\)/.test(src),
     'the log drops its newest lines, which are the ones being read');
}

console.log('\n' + (fail ? fail + ' board check(s) FAILED\n' : 'all board checks passed\n'));
process.exit(fail ? 1 : 0);
