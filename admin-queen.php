<?php
/*
 * admin-queen.php -- arrange the Queen's chamber against its own template.
 *
 * WHY THIS EXISTS, AND WHY IT EXISTS NOW.
 *
 * I have placed these figures twice by measuring the template and twice
 * been wrong: "the board is still a mess... the queens head is detached
 * because her body is too small and doesn't match the original template.
 * The chestplace is tiny and not matching her chest exactly."
 *
 * The measuring is the problem. The template and the empty board are the
 * same painting with and without the court, so in principle a difference
 * gives their places exactly -- in practice both the figures and the board
 * are near-black, the difference is noise, and every number I have derived
 * from it has been a guess wearing arithmetic.
 *
 * So the owner arranges it. This is the Seraphim room's loop again, which
 * is the one that worked: he drags, the numbers are read back out of his
 * browser, and they are committed as the room's geometry. The tool makes
 * the measurement; I only write it down.
 *
 * THE TEMPLATE IS THE REFERENCE AND IT IS ON SCREEN. mockup.jpg sits under
 * the sprites at an opacity he controls, so "matching the template" is a
 * thing he can SEE rather than a number I claim.
 *
 * EVERY NUMBER HERE IS A FRACTION OF THE BOARD, never a pixel: the board
 * fills the room's 6.00 x 9.00 window, so a fraction is the one form that
 * survives the trip into the game at any resolution.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();

/*
 * NEVER SERVE THIS PAGE FROM CACHE. The whole panel -- the layout, the
 * flips, the readout -- is inline in this document, so a cached copy is
 * a cached tool, and "it still looks wrong" becomes impossible to tell
 * apart from "the fix is not here yet". The build stamp at the top of
 * the page is the other half of that: it says which copy you are on.
 */
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

/*
 * THE ART COMES FROM THE COMMITTED MODULES, not from the server.
 *
 * pinball-queen-art.js already carries every sprite as a data URL -- the
 * game draws from it -- and pinball-queen-template.js carries the board
 * and the mockup for the same reason. So this page has nothing to upload
 * and nothing to 404 on, and the pieces it arranges are literally the
 * pieces the table draws. A layout tool working from a second copy of the
 * art is a layout tool that can be right about the wrong thing.
 */
include 'header.php';
admin_chrome('queenroom');
?>
<?php include 'admin-css.php'; ?>
<script src="pinball-queen-art.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-queen-template.js?v=<?php echo skl_asset_v(); ?>"></script>
<style>
.aq-wrap{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start;justify-content:center}
/*
 * CLIPPED TO THE BOARD. A piece dragged past the edge used to hang
 * outside the frame and the whole thing read as the board sitting off
 * centre -- "the board isn't centered on the admin panel". It was not;
 * the sprites around it were. The room clips the same way, so this is
 * also the truthful preview: anything outside the board is not on the
 * board.
 */
/*
 * THE STAGE FITS THE SCREEN IT IS ON.
 *
 * It was a fixed 460 by 690, which is fine on a desktop and overflows a
 * phone -- and the owner arranges this on a phone. What he got was the
 * board running off the side with the pieces scattered past it: "the
 * board isn't centered on the admin panel."
 *
 * Width from whatever is available, height from the board's own 2:3,
 * and the script reads the RENDERED size rather than trusting a
 * constant -- so the fractions it writes down are the same at every
 * width, which is the entire reason they are fractions.
 */
.aq-board{flex:1 1 320px;display:flex;justify-content:center;min-width:0}
.aq-stage{position:relative;background:#05070b;overflow:hidden;
  width:100%;max-width:460px;aspect-ratio:832/1248;
  border:1px solid rgba(0,200,160,.25);line-height:0;touch-action:none;
  background-size:100% 100%;background-repeat:no-repeat;background-position:center}
.aq-stage img{position:absolute;pointer-events:none;transform-origin:50% 50%}
.aq-stage img.tpl{left:0;top:0;width:100%;height:100%;z-index:50}
.aq-stage .pick{position:absolute;border:1px dashed rgba(0,200,160,.0);z-index:60;
  cursor:grab;touch-action:none}
.aq-stage .pick.on{border-color:rgba(0,200,160,.9)}
.aq-side{flex:1 1 320px;min-width:300px}
.aq-row{display:flex;align-items:center;gap:8px;margin:0 0 6px}
.aq-row b{flex:0 0 7.5rem;font-size:.72rem;letter-spacing:.06em}
.aq-row input[type=range]{flex:1 1 auto}
.aq-row output{flex:0 0 4.5rem;text-align:right;font-variant-numeric:tabular-nums;
  font-size:.74rem;color:#00c8a0}
.aq-list{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}
.aq-list button{font:inherit;font-size:.68rem;padding:7px 10px;cursor:pointer;
  border:1px solid rgba(0,200,160,.3);background:transparent;color:#9fb6c8}
.aq-list button.on{background:#00c8a0;border-color:#00c8a0;color:#07111d}
.aq-sel{position:absolute;z-index:70;pointer-events:none;display:none;
  border:1px solid rgba(0,200,160,.95);box-shadow:0 0 0 1px rgba(0,0,0,.6)}
.aq-grip{position:absolute;z-index:71;width:26px;height:26px;display:none;
  background:rgba(0,200,160,.92);border:2px solid #07111d;border-radius:4px;
  pointer-events:none}
.aq-out{width:100%;min-height:15rem;font:12px/1.5 ui-monospace,Menlo,monospace;
  background:#050c14;color:#8fa6b8;border:1px solid rgba(0,200,160,.18);padding:10px}
.aq-miss{color:#ff5c5c}
</style>

<h1 class="adm-h1">THE QUEEN'S CHAMBER - LAYOUT</h1>
<p class="adm-note">
  Drag a piece to move it, or use the sliders. <b>Template</b> fades the original
  mockup in over the top, so matching it is something you can see rather than
  something I claim. Everything is a fraction of the board, which is the only form
  that survives into the game.
  &middot; <a href="pinball.php">the table</a>
</p>

<div class="adm-card">
  <div class="aq-wrap">
    <div class="aq-board">
      <div class="aq-stage" id="aq-stage"></div>
    </div>

    <div class="aq-side">
      <p class="adm-note" id="aq-missing" style="margin:0 0 10px"></p>
      <p class="adm-note" style="margin:0 0 10px;opacity:.75">
        Build <?php echo htmlspecialchars(skl_asset_v()); ?> &middot;
        heads mirrored to face inward. If this stamp does not change after a
        push, you are on a cached copy.</p>

      <p class="adm-note" style="margin:0 0 10px">
        <b>Touch a figure to pick it up.</b> Drag to move it, drag the corner
        handle to resize it. Arrow keys nudge, shift-arrow resizes, F flips it,
        M matches the other side, R starts that piece over.
      </p>

      <div class="aq-list" id="aq-pieces"></div>

      <?php
      /*
       * SLIDERS FIRST, DRAG SECOND -- the Seraphim room's shape, because
       * that is the one that worked: "up down left right scale worked
       * pretty well if I have the sliders and they respond instantly."
       *
       * They move the piece on `input`, not on release, so the figure
       * tracks the thumb. Dragging the figure writes back into them, so
       * neither control is ever telling a different story from the other.
       */
      ?>
      <div class="aq-row"><b>Match sides</b>
        <button type="button" class="adm-btn" id="aq-link"
                style="flex:1 1 auto">Match sides: on</button>
        <output id="o-l"></output></div>
      <div class="aq-row"><b>Facing</b>
        <button type="button" class="adm-btn adm-btn-quiet" id="aq-flip"
                style="flex:1 1 auto">Flip</button>
        <output id="o-f"></output></div>
      <div class="aq-row"><b>Left / right</b>
        <input type="range" id="aq-u" min="-0.1" max="1.1" step="0.001">
        <output id="o-u"></output></div>
      <div class="aq-row"><b>Up / down</b>
        <input type="range" id="aq-t" min="-0.3" max="1.1" step="0.001">
        <output id="o-t"></output></div>
      <div class="aq-row"><b>Scale</b>
        <input type="range" id="aq-h" min="0.02" max="1.3" step="0.001">
        <output id="o-h"></output></div>

      <?php
      /*
       * THE GUIDE IS A LAYER WITH A SWITCH, not a button you hold.
       *
       * "Give me the reference image as a layer that can be switched on
       * over the backdrop so I can align the figures to the guide then
       * hide the guide." Aligning is two-handed work -- a slider in one
       * hand and a figure under the other -- and anything that needs a
       * third hand to keep the reference visible is not a reference.
       *
       * It sits OVER the figures rather than under them, so what he is
       * matching is a silhouette laid on top of his placement. The
       * slider is what ON means; the switch is on or off.
       */
      ?>
      <div class="aq-row">
        <button class="adm-btn" type="button" id="aq-tplbtn">Guide: off</button>
        <span class="adm-note" style="margin:0 0 0 8px;font-size:.68rem">or press G</span>
      </div>
      <div class="aq-row"><b>Guide opacity</b>
        <input type="range" id="aq-tpl-o" min="0.05" max="1" step="0.01" value="0.6">
        <output id="o-tpl">0.60</output></div>

      <p class="adm-note" style="margin:12px 0 6px"><b>Where everything is.</b>
        Live, as fractions of the board. Nothing to press -- this is the answer.</p>
      <textarea class="aq-out" id="aq-json" readonly></textarea>
      <?php
      /*
       * TWO RESETS, because "start this piece over" and "start the
       * whole board over" are not the same ask. Matching sides copies
       * one head onto the other, so a head that was already dragged
       * somewhere wrong takes its partner with it -- and the only way
       * out of that was to throw away the entire arrangement.
       */
      ?>
      <button class="adm-btn adm-btn-quiet" type="button" id="aq-reset1">Start this piece over</button>
      <button class="adm-btn adm-btn-quiet" type="button" id="aq-reset">Start the whole board over</button>
    </div>
  </div>
</div>

<script>
(function (global) {
  'use strict';
  var stage = document.getElementById('aq-stage');
  var A = global.PBQueenArt, TP = global.PBQueenTemplate;
  if (!A || !TP) { stage.innerHTML = '<p style="color:#ff5c5c;padding:12px">Art did not load.</p>'; return; }
  stage.style.backgroundImage = 'url(' + TP.url('board') + ')';

  /*
   * ONE PIECE, ONE RECORD. u is its centre across the board, t the top
   * of its art, h its height -- every one a fraction of the board,
   * because that is the only form that survives into the game at any
   * size. The game's renderer does this same arithmetic; if the two
   * ever disagreed the tool would be measuring something the table does
   * not draw.
   */
  var LAYOUT = {
    body:     { u: 0.499, t: 0.192, h: 0.709 },
    bodyHurt: { u: 0.499, t: 0.192, h: 0.709 },
    plate:    { u: 0.499, t: 0.236, h: 0.120 },
    headCalm: { u: 0.499, t: 0.048, h: 0.157 },
    headRage: { u: 0.499, t: 0.048, h: 0.157 },
    minion:   { u: 0.192, t: 0.124, h: 0.761 },
    /*
     * THE MINION HEADS ARE THEIR OWN PIECES. They were left out of the
     * art module entirely -- "you're missing minion head cutouts" --
     * which is the same mistake as giving the Queen a fixed head: a
     * head that cannot be placed on its own cannot be aligned to the
     * template, and cannot change later either.
     *
     * One per side, because they are drawn facing opposite ways and
     * the court looks inward at her. Mirroring one would turn both to
     * face the same wall.
     *
     * Each head stays on the minion whose letter it carries, and each
     * is MIRRORED (`f: 1`), because both cutouts look away from the
     * board and the court has to look at her. Position was never the
     * problem -- facing was, and swapping sides only moved the stare
     * to the other wall. Flip, don't swap.
     */
    minionHeadL: { u: 0.192, t: 0.124, h: 0.175, f: 1 },
    minionHeadR: { u: 0.808, t: 0.124, h: 0.175, f: 1 }
  };
  var START = JSON.parse(JSON.stringify(LAYOUT));
  var LABEL = { body:'Body', bodyHurt:'Damaged', plate:'Breastplate',
                headCalm:'Head calm', headRage:'Head rage', minion:'Minion',
                minionHeadL:'Head, left minion', minionHeadR:'Head, right minion' };
  /* Top of the stack first, so a tap on an overlap picks the thing the
     eye thinks it picked. */
  var Z = ['plate','headRage','headCalm','minionHeadL','minionHeadR',
           'minion','bodyHurt','body'];
  var cur = 'body';

  /*
   * TWO SIDES, ONE SET OF SLIDERS. The minion bodies were already a
   * mirrored pair -- minion2 is drawn at (1 - u) off minion's own
   * numbers -- but the heads are separate pieces, so arranging the
   * court meant doing every slide twice and landing a pixel off.
   *
   * With Match sides on, moving one head writes the mirror of it into
   * the other: u becomes 1 - u, everything else copies across. The
   * flip copies UNCHANGED, which looks wrong written down and is
   * right on the board -- the two cutouts are already a mirrored pair,
   * so giving them the same flip is what makes them face the same way
   * relative to her, not the same way as each other.
   */
  var PAIR = { minionHeadL: 'minionHeadR', minionHeadR: 'minionHeadL' };
  var link = true;
  try { var lv = localStorage.getItem('aq-link'); if (lv !== null) link = (lv === '1'); } catch (e) {}
  function mirror(k) {
    var o = PAIR[k]; if (!link || !o) return;
    var a = LAYOUT[k], b = LAYOUT[o];
    b.u = +(1 - a.u).toFixed(4); b.t = a.t; b.h = a.h; b.f = a.f;
  }
  function changed() { mirror(cur); sync(); redraw(); save(); }

  try { var sv = localStorage.getItem('aq-layout-v2');
        if (sv) { var j = JSON.parse(sv); for (var k in LAYOUT) if (j[k]) LAYOUT[k] = j[k]; } } catch (e) {}
  /*
   * A saved layout from the one build that had the heads on the wrong
   * minions would outrank the fix above. Swap them back, but only if
   * they are still sitting exactly where that build dropped them --
   * once he has moved either one, his placement wins.
   */
  (function () {
    var a = LAYOUT.minionHeadL, b = LAYOUT.minionHeadR;
    if (a.u === 0.808 && b.u === 0.192 && a.t === 0.124 && b.t === 0.124
        && a.h === 0.175 && b.h === 0.175) { a.u = 0.192; b.u = 0.808; }
    /* Saves written before the flip existed have no `f` at all. */
    Object.keys(LAYOUT).forEach(function (k) {
      if (LAYOUT[k].f === undefined) LAYOUT[k].f = START[k].f || 0;
    });
  }());

  var SW = 460, SH = 690;
  function measure() {
    var r = stage.getBoundingClientRect();
    if (r.width > 20) { SW = r.width; SH = r.height; }
  }

  /*
   * ALPHA HIT-TESTING, because these figures overlap almost everywhere
   * and a box test would hand back the Queen every time the owner
   * reaches for a minion's arm. Each sprite is rasterised once into a
   * small offscreen canvas and the mask is read from that.
   */
  var MASK = {}, MW = 64;
  function maskOf(name, im) {
    if (MASK[name]) return MASK[name];
    var mh = Math.max(1, Math.round(MW * im.naturalHeight / im.naturalWidth));
    var c = document.createElement('canvas');
    c.width = MW; c.height = mh;
    var x = c.getContext('2d');
    x.drawImage(im, 0, 0, MW, mh);
    MASK[name] = { w: MW, h: mh, d: x.getImageData(0, 0, MW, mh).data };
    return MASK[name];
  }
  function solid(name, fx, fy) {        /* fx, fy are 0..1 inside the sprite */
    var im = el(name); if (!im || !im.naturalWidth) return false;
    var m = maskOf(name, im);
    if (LAYOUT[name] && LAYOUT[name].f) fx = 1 - fx;   /* mirrored on screen */
    var px = Math.min(m.w - 1, Math.max(0, Math.floor(fx * m.w)));
    var py = Math.min(m.h - 1, Math.max(0, Math.floor(fy * m.h)));
    return m.d[(py * m.w + px) * 4 + 3] > 40;
  }

  function el(k) { return document.getElementById('aq-' + k); }
  function L_(k) { return LAYOUT[k] || {}; }
  function visible(k) {
    if (k === 'bodyHurt') return cur === 'bodyHurt';
    if (k === 'body')     return cur !== 'bodyHurt';
    if (k === 'headRage') return cur === 'headRage';
    if (k === 'headCalm') return cur !== 'headRage';
    return true;
  }
  function rect(k, mirror) {
    var im = el(k), L = LAYOUT[k];
    if (!im || !im.naturalWidth) return null;
    var h = L.h * SH, w = h * (im.naturalWidth / im.naturalHeight);
    var u = mirror ? (1 - L.u) : L.u;
    return { x: u * SW - w / 2, y: L.t * SH, w: w, h: h };
  }

  function mk(id, src, z) {
    var im = new Image();
    im.id = 'aq-' + id; im.src = src; im.alt = ''; im.style.zIndex = z;
    stage.appendChild(im);
    return im;
  }
  /*
   * EVERY HEAD PAINTS OVER EVERY BODY. The cutouts carry a few inches
   * of neck and shoulder that repeat the body art underneath, which is
   * what lets a head sit at any angle and still join -- but only in
   * that order. Underneath, the body's own neck prints through the
   * seam. The plate is armour and stays on top of both.
   */
  var ZI = { body: 10, bodyHurt: 10, minion: 10, minion2: 10,
             minionHeadL: 20, minionHeadR: 20,
             headCalm: 20, headRage: 20, plate: 30 };
  Object.keys(ZI).forEach(function (k) {
    mk(k, A.src(k === 'minion2' ? 'minion' : k), ZI[k]);
  });
  var tplImg = mk('tpl', TP.url('mockup'), 50);
  tplImg.className = 'tpl'; tplImg.style.opacity = 0;

  /* The selection frame and its one handle. */
  var sel = document.createElement('div');
  sel.className = 'aq-sel'; stage.appendChild(sel);
  var grip = document.createElement('div');
  grip.className = 'aq-grip'; stage.appendChild(grip);

  function redraw() {
    Object.keys(LAYOUT).forEach(function (k) {
      var im = el(k), r = rect(k, false);
      if (!im || !r) return;
      im.style.left = r.x + 'px'; im.style.top = r.y + 'px';
      im.style.width = r.w + 'px'; im.style.height = r.h + 'px';
      im.style.transform = L_(k).f ? 'scaleX(-1)' : 'none';
      im.style.display = visible(k) ? 'block' : 'none';
    });
    var m2 = el('minion2'), r2 = rect('minion', true);
    if (m2 && r2) {
      m2.style.left = r2.x + 'px'; m2.style.top = r2.y + 'px';
      m2.style.width = r2.w + 'px'; m2.style.height = r2.h + 'px';
      m2.style.transform = 'scaleX(-1)'; m2.style.display = 'block';
    }
    var rc = rect(cur, false);
    if (rc) {
      sel.style.left = rc.x + 'px'; sel.style.top = rc.y + 'px';
      sel.style.width = rc.w + 'px'; sel.style.height = rc.h + 'px';
      sel.style.display = 'block';
      grip.style.left = (rc.x + rc.w - 13) + 'px';
      grip.style.top  = (rc.y + rc.h - 13) + 'px';
      grip.style.display = 'block';
    }
    report();
  }

  /* --- direct manipulation ------------------------------------------ */
  var drag = null;
  function at(e) {
    var r = stage.getBoundingClientRect();
    return { x: e.clientX - r.left, y: e.clientY - r.top };
  }
  function pick(p) {
    for (var i = 0; i < Z.length; i++) {
      var k = Z[i];
      if (!visible(k)) continue;
      var r = rect(k, false);
      if (!r) continue;
      if (p.x < r.x || p.x > r.x + r.w || p.y < r.y || p.y > r.y + r.h) continue;
      if (solid(k, (p.x - r.x) / r.w, (p.y - r.y) / r.h)) return k;
    }
    /* The mirrored minion answers for the real one. */
    var rm = rect('minion', true);
    if (rm && p.x >= rm.x && p.x <= rm.x + rm.w && p.y >= rm.y && p.y <= rm.y + rm.h
        && solid('minion', 1 - (p.x - rm.x) / rm.w, (p.y - rm.y) / rm.h)) return 'minion';
    return null;
  }
  stage.addEventListener('pointerdown', function (e) {
    measure();
    var p = at(e);
    var rc = rect(cur, false);
    var onGrip = rc && Math.abs(p.x - (rc.x + rc.w)) < 26 && Math.abs(p.y - (rc.y + rc.h)) < 26;
    if (!onGrip) {
      var hit = pick(p);
      if (hit) { cur = hit; sync(); }
    }
    drag = { mode: onGrip ? 'size' : 'move', p: p, L: JSON.parse(JSON.stringify(LAYOUT[cur])) };
    stage.setPointerCapture(e.pointerId);
    redraw();
    e.preventDefault();
  });
  stage.addEventListener('pointermove', function (e) {
    if (!drag) return;
    var p = at(e), L = LAYOUT[cur];
    if (drag.mode === 'move') {
      L.u = drag.L.u + (p.x - drag.p.x) / SW;
      L.t = drag.L.t + (p.y - drag.p.y) / SH;
    } else {
      /* The handle drags the bottom-right corner: height follows the
         pointer and the width goes with it, because a figure stretched
         on one axis is not the figure any more. */
      L.h = Math.max(0.02, drag.L.h + (p.y - drag.p.y) / SH);
    }
    changed();
    e.preventDefault();
  });
  function stop() { drag = null; save(); }
  stage.addEventListener('pointerup', stop);
  stage.addEventListener('pointercancel', stop);

  global.addEventListener('keydown', function (e) {
    var step = e.shiftKey ? 0.01 : 0.002, L = LAYOUT[cur], used = true;
    if (e.key === 'ArrowLeft')       L.u -= step;
    else if (e.key === 'ArrowRight') L.u += step;
    else if (e.key === 'ArrowUp')    { if (e.shiftKey) L.h -= step; else L.t -= step; }
    else if (e.key === 'ArrowDown')  { if (e.shiftKey) L.h += step; else L.t += step; }
    else if (e.key === 'f' || e.key === 'F') { L.f = L.f ? 0 : 1; }
    else if (e.key === 'm' || e.key === 'M') { setLink(!link); used = false; }
    else if (e.key === 'r' || e.key === 'R') { resetOne(); used = false; }
    else if (e.key === 'g' || e.key === 'G') { setGuide(!guide); }
    else used = false;
    if (used) { e.preventDefault(); changed(); }
  });

  /* --- the piece list, for reaching something buried ----------------- */
  var list = document.getElementById('aq-pieces');
  Object.keys(LABEL).forEach(function (k) {
    var b = document.createElement('button');
    b.type = 'button'; b.textContent = LABEL[k]; b.dataset.k = k;
    b.onclick = function () { cur = k; sync(); redraw(); };
    list.appendChild(b);
  });
  var SU = el('u'), ST = el('t'), SH_ = el('h');
  function sync() {
    [].forEach.call(list.children, function (b) {
      b.className = (b.dataset.k === cur) ? 'on' : '';
    });
    var L = LAYOUT[cur];
    SU.value = L.u; ST.value = L.t; SH_.value = L.h;
    document.getElementById('o-f').textContent = L.f ? 'mirrored' : 'as drawn';
    var ol = document.getElementById('o-l');
    if (ol) ol.textContent = PAIR[cur] ? 'paired' : 'single';
    var r1 = document.getElementById('aq-reset1');
    if (r1) r1.textContent = (link && PAIR[cur])
      ? 'Start both heads over' : 'Start ' + LABEL[cur].toLowerCase() + ' over';
    document.getElementById('o-u').textContent = (+L.u).toFixed(3);
    document.getElementById('o-t').textContent = (+L.t).toFixed(3);
    document.getElementById('o-h').textContent = (+L.h).toFixed(3);
  }
  /* On input, not on change: the figure has to track the thumb. */
  [SU, ST, SH_].forEach(function (sl) {
    sl.addEventListener('input', function () {
      var L = LAYOUT[cur];
      L.u = +SU.value; L.t = +ST.value; L.h = +SH_.value;
      document.getElementById('o-u').textContent = L.u.toFixed(3);
      document.getElementById('o-t').textContent = L.t.toFixed(3);
      document.getElementById('o-h').textContent = L.h.toFixed(3);
      mirror(cur); redraw(); save();   /* not sync(): don't write back
         into the slider the thumb is still holding. */
    });
  });

  /* --- the template, held rather than toggled ------------------------ */
  var tplO = document.getElementById('aq-tpl-o');
  var btn = document.getElementById('aq-tplbtn');
  var guide = false;
  try { guide = localStorage.getItem('aq-guide') === '1'; } catch (e) {}
  function paintGuide() {
    tplImg.style.opacity = guide ? tplO.value : 0;
    btn.textContent = 'Guide: ' + (guide ? 'on' : 'off');
    btn.className = guide ? 'adm-btn' : 'adm-btn adm-btn-quiet';
    document.getElementById('o-tpl').textContent = (+tplO.value).toFixed(2);
  }
  function setGuide(on) {
    guide = !!on;
    try { localStorage.setItem('aq-guide', guide ? '1' : '0'); } catch (e) {}
    paintGuide();
  }
  var lbtn = document.getElementById('aq-link');
  function setLink(on) {
    link = !!on;
    try { localStorage.setItem('aq-link', link ? '1' : '0'); } catch (e) {}
    lbtn.textContent = 'Match sides: ' + (link ? 'on' : 'off');
    lbtn.className = link ? 'adm-btn' : 'adm-btn adm-btn-quiet';
    document.getElementById('o-l').textContent = PAIR[cur] ? 'paired' : 'single';
    if (link) { mirror(cur); redraw(); save(); }
  }
  lbtn.addEventListener('click', function () { setLink(!link); });
  document.getElementById('aq-flip').addEventListener('click', function () {
    var L = LAYOUT[cur]; L.f = L.f ? 0 : 1; changed();
  });
  tplO.addEventListener('input', function () { if (!guide) setGuide(true); else paintGuide(); });
  btn.addEventListener('click', function () { setGuide(!guide); });
  paintGuide();

  /* --- the answer, always on screen ---------------------------------- */
  function report() {
    var o = [];
    o.push('U_QUEEN: ' + LAYOUT.body.u.toFixed(3));
    o.push('U_MINION_L: ' + LAYOUT.minion.u.toFixed(3)
         + ', U_MINION_R: ' + (1 - LAYOUT.minion.u).toFixed(3));
    o.push('V_BODY_TOP: ' + LAYOUT.body.t.toFixed(3) + ', V_BODY_H: ' + LAYOUT.body.h.toFixed(3));
    o.push('V_HEAD_TOP: ' + LAYOUT.headCalm.t.toFixed(3) + ', V_HEAD_H: ' + LAYOUT.headCalm.h.toFixed(3));
    o.push('V_PLATE_TOP: ' + LAYOUT.plate.t.toFixed(3) + ', V_PLATE_H: ' + LAYOUT.plate.h.toFixed(3));
    o.push('V_MIN_TOP: ' + LAYOUT.minion.t.toFixed(3) + ', V_MIN_H: ' + LAYOUT.minion.h.toFixed(3));
    o.push('MIRRORED: ' + Object.keys(LAYOUT).filter(function (k) {
      return LAYOUT[k].f; }).join(', ') || 'MIRRORED: none');
    o.push('V_MHEAD_TOP: ' + LAYOUT.minionHeadL.t.toFixed(3)
         + ', V_MHEAD_H: ' + LAYOUT.minionHeadL.h.toFixed(3)
         + ', U_MHEAD_L: ' + LAYOUT.minionHeadL.u.toFixed(3)
         + ', U_MHEAD_R: ' + LAYOUT.minionHeadR.u.toFixed(3));
    o.push(''); o.push(JSON.stringify(LAYOUT));
    document.getElementById('aq-json').value = o.join('\n');
  }
  function save() { try { localStorage.setItem('aq-layout-v2', JSON.stringify(LAYOUT)); } catch (e) {} }
  /*
   * Put the selected piece back where the game has it. With sides
   * matched, that is both halves of the pair -- resetting one and
   * leaving the other sitting wrong is how you end up resetting it
   * again two drags later.
   */
  function resetOne() {
    var ks = [cur]; if (link && PAIR[cur]) ks.push(PAIR[cur]);
    ks.forEach(function (k) { LAYOUT[k] = JSON.parse(JSON.stringify(START[k])); });
    sync(); redraw(); save();
  }
  document.getElementById('aq-reset1').addEventListener('click', resetOne);
  document.getElementById('aq-reset').addEventListener('click', function () {
    LAYOUT = JSON.parse(JSON.stringify(START)); sync(); redraw(); save();
  });
  function missing() {
    var m = [];
    Object.keys(LABEL).forEach(function (k) {
      var im = el(k); if (!im || !im.naturalWidth) m.push(LABEL[k]);
    });
    document.getElementById('aq-missing').innerHTML = m.length
      ? '<b style="color:#ff5c5c">Still decoding:</b> ' + m.join(', ')
      : '<b class="ok-dot">All pieces loaded.</b>';
  }

  setLink(link);
  measure(); sync();
  var tries = 0;
  (function warm() {
    measure(); redraw(); missing();
    var ready = Object.keys(LABEL).every(function (k) {
      var im = el(k); return im && im.naturalWidth;
    });
    if (!ready && tries++ < 80) setTimeout(warm, 120);
  }());
  global.addEventListener('resize', function () { measure(); redraw(); });
}(window));
</script>
</html>
