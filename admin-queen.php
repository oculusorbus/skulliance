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
.aq-wrap{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start}
.aq-stage{position:relative;flex:0 0 auto;background:#05070b;
  border:1px solid rgba(0,200,160,.25);line-height:0;touch-action:none;
  background-image:url('<?php echo $aq_dir; ?>board.png');background-size:100% 100%}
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
    <div class="aq-stage" id="aq-stage" style="width:460px;height:690px"></div>

    <div class="aq-side">
      <p class="adm-note" id="aq-missing" style="margin:0 0 8px"></p>
      <div class="aq-list" id="aq-pieces"></div>

      <div class="aq-row"><b>Centre across</b>
        <input type="range" id="aq-u" min="0" max="1" step="0.001"><output id="o-u"></output></div>
      <div class="aq-row"><b>Top</b>
        <input type="range" id="aq-t" min="-0.2" max="1" step="0.001"><output id="o-t"></output></div>
      <div class="aq-row"><b>Height</b>
        <input type="range" id="aq-h" min="0.02" max="1.2" step="0.001"><output id="o-h"></output></div>
      <div class="aq-row"><b>Template</b>
        <input type="range" id="aq-tpl-o" min="0" max="1" step="0.01" value="0"><output id="o-tpl"></output></div>

      <p class="adm-note" style="margin:10px 0 6px">
        <b>Height drives width.</b> Every one of these has an alpha box far wider than
        the body inside it, so fitting a box squashes the figure; the width follows
        the height and the picture stays itself.
      </p>
      <button class="adm-btn" type="button" id="aq-dump">Print the numbers</button>
      <button class="adm-btn adm-btn-quiet" type="button" id="aq-reset">Back to what is in the game</button>
      <textarea class="aq-out" id="aq-json" readonly></textarea>
    </div>
  </div>
</div>

<script>
(function () {
  'use strict';
  var stage = document.getElementById('aq-stage');
  var SW = 460, SH = 690;                       /* the stage, in screen px */
  var A = global_art(), TP = window.PBQueenTemplate;
  function global_art() { return window.PBQueenArt; }
  if (!A || !TP) {
    stage.innerHTML = '<p style="color:#ff5c5c;padding:12px;line-height:1.5">'
      + 'The art modules did not load.</p>';
    return;
  }
  stage.style.backgroundImage = 'url(' + TP.url('board') + ')';

  /* One <img> per piece, built from the module rather than written into
     the markup, so adding a sprite to the game adds it here too. */
  function mk(id, src, z) {
    var im = new Image();
    im.id = 'aq-' + id; im.src = src; im.alt = '';
    im.style.zIndex = z;
    stage.appendChild(im);
    return im;
  }

  /*
   * WHAT THE GAME CURRENTLY BELIEVES. Seeded from pinball-queen.js so the
   * page opens on the live layout and the first thing he sees is the thing
   * he is complaining about, rather than a blank arrangement.
   */
  var LAYOUT = {
    body:     { u: 0.499, t: 0.192, h: 0.709 },
    bodyHurt: { u: 0.499, t: 0.192, h: 0.709 },
    plate:    { u: 0.499, t: 0.236, h: 0.120 },
    headCalm: { u: 0.499, t: 0.048, h: 0.157 },
    headRage: { u: 0.499, t: 0.048, h: 0.157 },
    minion:   { u: 0.192, t: 0.124, h: 0.761 }
  };
  var START = JSON.parse(JSON.stringify(LAYOUT));
  var ORDER = ['body','bodyHurt','plate','headCalm','headRage','minion'];
  var LABEL = {
    body: 'Body', bodyHurt: 'Damaged', plate: 'Breastplate',
    headCalm: 'Head calm', headRage: 'Head rage', minion: 'Minion'
  };
  var cur = 'body';

  try {
    var saved = localStorage.getItem('aq-layout-v1');
    if (saved) {
      var j = JSON.parse(saved);
      for (var k in LAYOUT) if (j[k]) LAYOUT[k] = j[k];
    }
  } catch (e) {}

  ['body','bodyHurt','minion','minion2','headCalm','headRage','plate'].forEach(function (k) {
    var key = (k === 'minion2') ? 'minion' : k;
    mk(k, A.get(key) ? A.get(key).src : '', k === 'plate' ? 30
         : (k.indexOf('head') === 0 ? 20 : 10));
  });
  var tplImg = mk('tpl', TP.url('mockup'), 50);
  tplImg.className = 'tpl';
  tplImg.style.opacity = 0;

  function el(k) { return document.getElementById('aq-' + k); }

  /*
   * ONE PLACE DECIDES WHERE A PIECE SITS, and the game's renderer does the
   * same arithmetic -- centre across, top down, height as fractions of the
   * board, width following the sprite's own aspect. If these two ever
   * disagree the whole tool is worthless, so they are written the same way
   * on purpose.
   */
  function layout(k) {
    var im = el(k), L = LAYOUT[k];
    if (!im || !L || !im.naturalWidth) return;
    var nat = im.naturalWidth && im.naturalHeight ? im.naturalWidth / im.naturalHeight : 1;
    var h = L.h * SH, w = h * nat;
    im.style.height = h + 'px';
    im.style.width  = w + 'px';
    im.style.left   = (L.u * SW - w / 2) + 'px';
    im.style.top    = (L.t * SH) + 'px';
    im.style.zIndex = (k === 'plate' ? 30 : (k.indexOf('head') === 0 ? 20 : 10));
    im.style.display = (visible(k) ? 'block' : 'none');
    if (k === 'minion') {
      var m2 = document.getElementById('aq-minion2');
      m2.style.height = h + 'px'; m2.style.width = w + 'px';
      m2.style.left = ((1 - L.u) * SW - w / 2) + 'px';
      m2.style.top  = (L.t * SH) + 'px';
      m2.style.transform = 'scaleX(-1)';
      m2.style.zIndex = 10;
      m2.style.display = 'block';
    }
  }

  /* Only one body and one head at a time, or the stage is a pile. */
  function visible(k) {
    if (k === 'bodyHurt') return cur === 'bodyHurt';
    if (k === 'body')     return cur !== 'bodyHurt';
    if (k === 'headRage') return cur === 'headRage';
    if (k === 'headCalm') return cur !== 'headRage';
    return true;
  }

  function redraw() { ORDER.forEach(layout); }

  /* --- the piece list ------------------------------------------------ */
  var list = document.getElementById('aq-pieces');
  ORDER.forEach(function (k) {
    var b = document.createElement('button');
    b.type = 'button'; b.textContent = LABEL[k];
    b.onclick = function () { cur = k; sync(); redraw(); };
    b.dataset.k = k;
    list.appendChild(b);
  });

  /* --- sliders -------------------------------------------------------- */
  var U = el('u'), Tp = el('t'), Hh = el('h');
  function sync() {
    var L = LAYOUT[cur];
    U.value = L.u; Tp.value = L.t; Hh.value = L.h;
    document.getElementById('o-u').textContent = (+L.u).toFixed(3);
    document.getElementById('o-t').textContent = (+L.t).toFixed(3);
    document.getElementById('o-h').textContent = (+L.h).toFixed(3);
    [].forEach.call(list.children, function (b) {
      b.className = (b.dataset.k === cur) ? 'on' : '';
    });
  }
  function onSlide() {
    var L = LAYOUT[cur];
    L.u = +U.value; L.t = +Tp.value; L.h = +Hh.value;
    sync(); redraw(); save();
  }
  [U, Tp, Hh].forEach(function (s) { s.addEventListener('input', onSlide); });

  var tplO = document.getElementById('aq-tpl-o');
  tplO.addEventListener('input', function () {
    document.getElementById('aq-tpl').style.opacity = tplO.value;
    document.getElementById('o-tpl').textContent = (+tplO.value).toFixed(2);
  });

  /* --- dragging ------------------------------------------------------- */
  var drag = null;
  stage.addEventListener('pointerdown', function (e) {
    var r = stage.getBoundingClientRect();
    drag = { x: e.clientX, y: e.clientY, u: LAYOUT[cur].u, t: LAYOUT[cur].t };
    stage.setPointerCapture(e.pointerId);
    e.preventDefault();
  });
  stage.addEventListener('pointermove', function (e) {
    if (!drag) return;
    LAYOUT[cur].u = drag.u + (e.clientX - drag.x) / SW;
    LAYOUT[cur].t = drag.t + (e.clientY - drag.y) / SH;
    sync(); redraw();
  });
  stage.addEventListener('pointerup', function () { drag = null; save(); });
  stage.addEventListener('pointercancel', function () { drag = null; save(); });

  function save() {
    try { localStorage.setItem('aq-layout-v1', JSON.stringify(LAYOUT)); } catch (e) {}
  }

  /* --- what is missing ------------------------------------------------ */
  function reportMissing() {
    var miss = [];
    ORDER.forEach(function (k) {
      var im = el(k);
      if (!im || !im.naturalWidth) miss.push(LABEL[k] || k);
    });
    document.getElementById('aq-missing').innerHTML = miss.length
      ? '<b class="aq-miss">Still decoding:</b> ' + miss.join(', ')
      : '<b class="ok-dot">All pieces loaded.</b>';
  }

  /* --- the answer ----------------------------------------------------- */
  document.getElementById('aq-dump').addEventListener('click', function () {
    var out = ['/* Measured in admin-queen.php against the template. */'];
    out.push('V_HEAD_TOP: ' + LAYOUT.headCalm.t.toFixed(3)
           + ', V_HEAD_H: ' + LAYOUT.headCalm.h.toFixed(3));
    out.push('V_BODY_TOP: ' + LAYOUT.body.t.toFixed(3)
           + ', V_BODY_H: ' + LAYOUT.body.h.toFixed(3));
    out.push('V_PLATE_TOP: ' + LAYOUT.plate.t.toFixed(3)
           + ', V_PLATE_H: ' + LAYOUT.plate.h.toFixed(3));
    out.push('V_MIN_TOP: ' + LAYOUT.minion.t.toFixed(3)
           + ', V_MIN_H: ' + LAYOUT.minion.h.toFixed(3));
    out.push('U_QUEEN: ' + LAYOUT.body.u.toFixed(3)
           + ', U_MINION_L: ' + LAYOUT.minion.u.toFixed(3)
           + ', U_MINION_R: ' + (1 - LAYOUT.minion.u).toFixed(3));
    out.push('');
    out.push(JSON.stringify(LAYOUT, null, 1));
    document.getElementById('aq-json').value = out.join('\n');
  });
  document.getElementById('aq-reset').addEventListener('click', function () {
    LAYOUT = JSON.parse(JSON.stringify(START));
    sync(); redraw(); save();
  });

  /* Images decode late; lay out again when each one lands. */
  ORDER.concat(['minion2','tpl']).forEach(function (k) {
    var im = el(k); if (!im) return;
    im.addEventListener('load', function () { redraw(); reportMissing(); });
    im.addEventListener('error', function () { reportMissing(); });
  });
  /* The module decodes lazily, so ask again until every piece has a
     natural size to lay out against. */
  var tries = 0;
  (function warm() {
    var ready = true;
    ['body','bodyHurt','minion','headCalm','headRage','plate'].forEach(function (k) {
      var key = k, im = el(k), got = A.get(key);
      if (got && im && !im.src) im.src = got.src;
      if (!im || !im.naturalWidth) ready = false;
    });
    var m2 = el('minion2'), mm = A.get('minion');
    if (m2 && !m2.src && mm) m2.src = mm.src;
    redraw(); reportMissing();
    if (!ready && tries++ < 60) setTimeout(warm, 120);
  }());
  sync();
}());
</script>
</html>
