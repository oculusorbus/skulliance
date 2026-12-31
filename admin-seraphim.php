<?php
/*
 * admin-seraphim.php -- the Sarcophagus bonus room, as an experiment.
 *
 * STANDALONE ON PURPOSE. It loads planck and builds its own one-room
 * world; it does not touch pinball-engine.js, does not add a fourth
 * deck, and cannot affect a live game. The owner's call: play with it
 * first, decide whether it earns a place afterwards.
 *
 * WHAT IT IS FOR, in order:
 *
 *   1. THE CLEARANCE, which is the only thing that can kill the idea.
 *      The ball is 0.27 across and this table's hard rule is no gap
 *      between 0.27 and 0.42 -- a ball that fits into a gap it cannot
 *      pass through is a stall. Two counter-rotating rings have three
 *      such gaps, and the readout below computes all three live as the
 *      sliders move, so an illegal ring is visible before it is drawn
 *      to a size.
 *
 *      WORTH SAYING BECAUSE I GOT IT WRONG FIRST: these gaps are NOT
 *      phase-dependent. Both rings are evenly spaced circles, so the
 *      annulus between them and the spacing within each are fixed by
 *      radii and counts alone -- counter-rotation changes which blade
 *      is where, never how much room there is. The geometry is static
 *      and can simply be computed.
 *
 *   2. THE FEEL of the shield slowing under fire, which is the one
 *      part no arithmetic settles.
 *
 * The numbers are the real table's: 6.00 wide, ball radius 0.135,
 * gravity -11.1. Anything tuned here transfers.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();

include 'header.php';
/* The admin nav and its tab, the same as every other page under
   Diagnostics -- admin-harness.php checks for both, and it caught this
   one missing them within a minute of the page shipping. */
admin_chrome('seraphim');
?>
<?php include 'admin-css.php'; ?>

<h1 class="sx-h">SERAPHIM — BONUS ROOM EXPERIMENT</h1>
<p class="sx-lead">Not wired to the game. One room, the real table's units, and the
clearance maths live. <b>Tap or click the left and right halves of the board to
flip.</b> Space serves a ball.</p>

<div class="sx-wrap">
  <div class="sx-stage"><canvas id="sx-cv" width="432" height="648"></canvas></div>

  <div class="sx-side">
    <details class="sx-card" data-k="clear" open>
      <summary>Clearance</summary>
      <p class="sx-note">Ball is 0.270 across. A gap between <b>0.270</b> and <b>0.420</b>
      is the wedge band: wide enough to enter, too narrow to pass.</p>
      <table class="sx-tbl">
        <tr><th>Gap</th><th>Units</th><th></th></tr>
        <tr><td>Outer blade to blade</td><td id="sx-g1">-</td><td id="sx-v1"></td></tr>
        <tr><td>Inner blade to blade</td><td id="sx-g2">-</td><td id="sx-v2"></td></tr>
        <tr><td>Between the rings</td><td id="sx-g3">-</td><td id="sx-v3"></td></tr>
      </table>
      <p id="sx-verdict" class="sx-verdict">-</p>
      <p class="sx-note">The defaults are a legal shield: every gap shut, none in the
      band. My first guess was not -- 14 outer blades at 1.25 leaves 0.276, which is
      inside it by six thousandths. That is the whole reason this readout exists.</p>
    </details>

    <details class="sx-card" data-k="rings">
      <summary>Rings</summary>
      <label>Outer radius <output id="o-ro"></output>
        <input type="range" id="ro" min="0.80" max="2.00" step="0.01" value="1.20"></label>
      <label>Inner radius <output id="o-ri"></output>
        <input type="range" id="ri" min="0.35" max="1.60" step="0.01" value="0.78"></label>
      <label>Blade size <output id="o-br"></output>
        <input type="range" id="br" min="0.06" max="0.30" step="0.005" value="0.15"></label>
      <label>Outer blades <output id="o-no"></output>
        <input type="range" id="no" min="6" max="24" step="1" value="16"></label>
      <label>Inner blades <output id="o-ni"></output>
        <input type="range" id="ni" min="5" max="20" step="1" value="11"></label>
    </details>

    <details class="sx-card" data-k="fight" open>
      <summary>The fight</summary>
      <label>Head hit scale <output id="o-hhs"></output>
        <input type="range" id="hhs" min="0.60" max="1.40" step="0.01" value="1.00"></label>
      <label>Seconds between hits <output id="o-gap"></output>
        <input type="range" id="gap" min="0.00" max="0.60" step="0.02" value="0.20"></label>
      <label><input type="checkbox" id="showhit"> Show the hit areas</label>
      <p class="sx-note">The head's hit area is its own <b>traced outline</b>, not a
      circle - the jaw, the crown and the horn roots, taken off the plate's alpha. The
      scale swells or shrinks that shape about its centre; <b>1.00 is the silhouette
      exactly</b>. Turn the hit areas on to see it.</p>
      <label>Head hits to crack <output id="o-hp"></output>
        <input type="range" id="hp" min="1" max="16" step="1" value="4"></label>
      <p class="sx-note">Four by default, which is what lights the Warden's eyes:
      SKULL_HP is 8 and the fire fires at <code>hp &gt;&gt; 1</code>. The first head
      breaking is the same beat on this floor - a change the player SEES rather than
      a counter they read.</p>
      <label>Spin speed <output id="o-spin"></output>
        <input type="range" id="spin" min="0.05" max="12.0" step="0.05" value="1.20"></label>
      <label>Open head hits before the rings <output id="o-hp2"></output>
        <input type="range" id="hp2" min="0" max="16" step="1" value="4"></label>
      <p class="sx-note">The rings do not arrive the instant the first head cracks.
      The open head takes its own beating first, so the shield reads as something the
      Seraphim calls up once it is actually hurt. Zero deploys them immediately.</p>
      <label>Hits to break the outer ring <output id="o-ohp"></output>
        <input type="range" id="ohp" min="1" max="30" step="1" value="8"></label>
      <label>Hits to break the inner ring <output id="o-ihp"></output>
        <input type="range" id="ihp" min="1" max="30" step="1" value="6"></label>
      <p class="sx-note">A ring slows evenly across its hits and only retracts on the
      last one - the outer first, then the inner. Blades never vanish mid-fight.</p>
      <label>Room timeout <output id="o-secs"></output>
        <input type="range" id="secs" min="20" max="180" step="5" value="75"></label>
    </details>

    <details class="sx-card" data-k="art" open>
      <summary>Art</summary>
      <p class="sx-note">Pick the files straight off your phone or disk - nothing is
      uploaded and nothing needs FTP. The room draws them immediately.</p>
      <label>Background (the headless body)
        <input type="file" id="a-bg" accept="image/*"></label>
      <label>Head, intact
        <input type="file" id="a-h1" accept="image/*"></label>
      <label>Head, open core
        <input type="file" id="a-h2" accept="image/*"></label>
      <label>Outer ring (the whole ring)
        <input type="file" id="a-ro" accept="image/*"></label>
      <label>Inner ring (the whole ring)
        <input type="file" id="a-ri" accept="image/*"></label>
      <p class="sx-note">Each image is a complete ring. It is drawn once and spun as
      a whole - outer one way, inner the other.</p>

      <?php /* The art has to leave this browser before the room can become a
               stage in the game: the plate pipeline and the sprite pipeline
               both read FILES, and these five live in IndexedDB on one
               machine. See ajax/seraphim-art-push.php. */ ?>
      <p class="sx-note"><b>These five live in this browser only.</b> Send them to the
      server and they can be baked into the board and the sprites the game draws -
      and they stop being one cleared cache from gone.</p>
      <button type="button" id="sx-push">Send the art to the server</button>
      <p class="sx-note" id="sx-push-say"></p>
      <label>Outer ring scale <output id="o-ros"></output>
        <input type="range" id="ros" min="0.60" max="2.00" step="0.01" value="1.15"></label>
      <label>Inner ring scale <output id="o-ris"></output>
        <input type="range" id="ris" min="0.60" max="2.00" step="0.01" value="1.15"></label>
      <label>Outer turns
        <select id="dro"><option value="-1" selected>clockwise</option><option value="1">counter-clockwise</option></select></label>
      <label>Inner turns
        <select id="dri"><option value="-1">clockwise</option><option value="1" selected>counter-clockwise</option></select></label>
      <label>Outer start angle <output id="o-rot"></output>
        <input type="range" id="rot" min="-180" max="180" step="5" value="0"></label>
      <label>Inner start angle <output id="o-rit"></output>
        <input type="range" id="rit" min="-180" max="180" step="5" value="0"></label>
      <label>Head size <output id="o-hs"></output>
        <input type="range" id="hs" min="0.80" max="3.20" step="0.02" value="2.16"></label>
      <label>Head centre, up/down <output id="o-hy"></output>
        <input type="range" id="hy" min="5.60" max="8.20" step="0.02" value="6.84"></label>
    </details>

    <details class="sx-card" data-k="bats">
      <summary>Bats</summary>
      <p class="sx-note">Where the flippers sit, so they can be lined up with whatever
      the art puts at the bottom of the board - the same reason the Pit carries its own
      bat lift. Hold them up to check the gap against the picture.</p>
      <label>Height up the board <output id="o-bty"></output>
        <input type="range" id="bty" min="0.60" max="3.20" step="0.02" value="1.30"></label>
      <label>Gap between pivots <output id="o-btg"></output>
        <input type="range" id="btg" min="1.00" max="3.00" step="0.02" value="1.92"></label>
      <label><input type="checkbox" id="bthold"> Hold both up</label>
    </details>

    <details class="sx-card" data-k="draw">
      <summary>Draw rails</summary>
      <p class="sx-note">Drag on the board to draw a rail straight over the art. The
      ball collides with it immediately, so a guess can be tried in the time it takes
      to draw it. Nothing here is saved to the game - copy the points out when one
      works.</p>
      <label>What the board does
        <select id="cmode">
          <option value="play" selected>play - tap to flip</option>
          <option value="draw">draw a rail</option>
          <option value="erase">erase a rail</option>
          <option value="spawn">set the drop point</option>
        </select></label>
      <label>Rail thickness <output id="o-rth"></output>
        <input type="range" id="rth" min="0.02" max="0.20" step="0.01" value="0.07"></label>
      <label>Eraser size <output id="o-ers"></output>
        <input type="range" id="ers" min="0.10" max="1.20" step="0.05" value="0.40"></label>
      <button type="button" id="d-undo">Undo last</button>
      <button type="button" id="d-clear">Clear all</button>
      <button type="button" id="d-copy">Copy points</button>
      <button type="button" id="d-nospawn">Clear drop point</button>
      <p class="sx-note" id="d-count">No rails drawn.</p>
    </details>

    <details class="sx-card" data-k="state" open>
      <summary>State</summary>
      <p class="sx-state"><b id="sx-phase">-</b></p>
      <p class="sx-note" id="sx-tell">-</p>
      <button type="button" id="sx-serve">Serve a ball</button>
      <button type="button" id="sx-reset">Reset the fight</button>
      <p class="sx-note" style="margin-top:10px">Everything below is kept across a
      refresh - sliders, rails, the drop point and the loaded art. This throws all
      of it away.</p>
      <button type="button" id="sx-defaults">Controls to defaults</button>
      <button type="button" id="sx-wipe">Reset everything</button>
      <p class="sx-note" style="margin-top:10px">Jump straight to a state to look at it.
      Judging how something looks should not require surviving to it.</p>
      <button type="button" class="sx-go" data-go="head">Head</button>
      <button type="button" class="sx-go" data-go="exposed">Open head</button>
      <button type="button" class="sx-go" data-go="shield">Shield</button>
      <button type="button" class="sx-go" data-go="open">Open</button>
      <button type="button" class="sx-go" data-go="core">Killed</button>
    </details>
  </div>
</div>

<style>
.sx-h { font:bold 1rem/1 'Courier New',monospace; letter-spacing:.3em; color:#c9bca8;
  border:0; padding:0; margin:4px 0 8px; }
.sx-lead { font-size:.84rem; color:#9c8f7c; margin:0 0 14px; }
/* Half the width each: the board on the left, every panel on the right.
   The canvas is sized by HEIGHT rather than width, because width:100% of
   a half column makes a 2:3 board taller than the screen -- and a
   preview you have to scroll is the thing the sticky stage exists to
   prevent. 70vw is about what half a column gives it. */
.sx-wrap { display:flex; gap:16px; align-items:flex-start; }
.sx-stage { flex:0 0 calc(50% - 8px); max-width:calc(50% - 8px); }
#sx-cv { background:#0b0a09; border:1px solid #2a251e; border-radius:4px;
  touch-action:none; display:block; margin:0 auto;
  height:min(86vh, 70vw); width:auto; max-width:100%; }
.sx-side { flex:1 1 calc(50% - 8px); min-width:0; display:flex; flex-direction:column; gap:12px; }
.sx-card { background:#141210; border:1px solid #2a251e; border-radius:4px; padding:12px; }
/*
 * THE PANELS COLLAPSE, and the board stays on screen while they do.
 *
 * Five stacks of sliders push the canvas off the top the moment you
 * reach for one, which makes tuning a picture you cannot see. <details>
 * rather than a scripted accordion: it opens and closes without any
 * JavaScript at all, the browser remembers nothing so the choice is
 * stored below, and it still works if a script fails.
 */
.sx-card > summary { cursor:pointer; list-style:none; user-select:none;
  font:bold .68rem/1 'Courier New',monospace; letter-spacing:.2em; color:#c9bca8;
  text-transform:uppercase; padding:1px 0 1px 15px; position:relative; }
.sx-card > summary::-webkit-details-marker { display:none; }
.sx-card > summary::before { content:'+'; position:absolute; left:0; top:0;
  color:#6b5f50; font-weight:bold; }
.sx-card[open] > summary::before { content:'-'; }
.sx-card[open] > summary { margin-bottom:9px; }
.sx-card > summary:hover { color:#f1e6d2; }
/* Sticky, so the board is still there to look at while a slider moves.
   align-self keeps it from stretching to the full column height, which
   is what stops position:sticky having anything to stick to. */
.sx-stage { position:sticky; top:8px; align-self:flex-start; z-index:2; }
.sx-card label { display:block; font:.66rem/1.6 'Courier New',monospace;
  letter-spacing:.08em; color:#9c8f7c; margin-bottom:9px; }
.sx-card input[type=range] { width:100%; accent-color:#c9bca8; margin:2px 0 0; }
.sx-card select { width:100%; margin:2px 0 0; padding:5px 6px; font:inherit; font-size:.72rem;
  background:#0b0a09; color:#c9bca8; border:1px solid #2a251e; border-radius:4px; }
.sx-card input[type=file] { width:100%; font-size:.66rem; color:#9c8f7c; margin:3px 0 0; }
.sx-card output { color:#e8dcc6; font-weight:bold; }
.sx-card button { margin:4px 6px 0 0; padding:8px 12px; font:inherit; font-size:.72rem;
  cursor:pointer; border-radius:5px; }
.sx-note { font-size:.72rem; color:#6b5f50; margin:0 0 8px; }
.sx-tbl { width:100%; border-collapse:collapse; font:.72rem/1.6 'Courier New',monospace; }
.sx-tbl th { text-align:left; color:#6b5f50; font-weight:normal; }
.sx-tbl td { color:#c9bca8; }
.sx-verdict { margin:8px 0 0; font:bold .74rem/1.4 'Courier New',monospace; }
.sx-ok   { color:#8fbf7f; }
.sx-bad  { color:#e06c6c; }
.sx-state b { font:bold .9rem/1 'Courier New',monospace; letter-spacing:.14em; color:#e8dcc6; }
@media (max-width:820px) {
  .sx-wrap { flex-direction:column; }
  /* On a phone the controls sit UNDER the board, so a full-height canvas
     would be the whole screen and nothing could be reached. Capped, and
     the sticky stage carries a backdrop so panels scrolling behind it
     do not show through. */
  .sx-stage { top:0; flex:0 0 auto; max-width:100%; width:100%;
    background:#0b0a09; padding:4px 0 6px; }
  .sx-side { flex:1 1 auto; }
  #sx-cv { height:46vh; width:auto; max-width:100%; }
}
</style>

<script src="dist/planck-1.4.2.min.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php /* The room's committed baseline -- the rails, the tuned numbers and the
         head's traced outline. See the file's header for why they are no
         longer only in one browser's localStorage. */ ?>
<script src="pinball-seraphim-room.js?v=<?php echo skl_asset_v(); ?>"></script>
<script>
(function () {
  var pl = window.planck, Vec2 = pl.Vec2;
  var cv = document.getElementById('sx-cv'), ctx = cv.getContext('2d');

  /* The real table's units, so anything tuned here transfers. */
  var W = 6.00, H = 9.00, BALL_R = 0.135, BALL_D = BALL_R * 2, GRAV = -11.1;
  var WEDGE_LO = 0.27, WEDGE_HI = 0.42;
  /*
   * WHERE THE HEAD SITS, measured off the art rather than guessed.
   * The background is 832x1248, which is the same 2:3 as this room, and
   * the core hole in Nano's placement reads at about 24% down from the
   * top on the centreline -- so y = 9.00 * 0.76.
   */
  var CX = W / 2, HEAD = Vec2(CX, 6.84);   /* the hy slider moves this to fit the art */
  var PPU = cv.width / W;

  function val(id) { return parseFloat(document.getElementById(id).value); }

  /*
   * WHICH WAY A RING TURNS. +1 is counter-clockwise and -1 clockwise, in
   * both the world and on screen -- the draw converts world y-up to
   * screen y-down, so "visually counter-clockwise" and "mathematically
   * positive" are the same thing here and there is no sign to remember.
   *
   * Default is clockwise outer against counter-clockwise inner, which is
   * the owner's: two rings turning the same way read as one thick ring,
   * and the shear between them is the whole look.
   */
  function dirOf(id) { return parseFloat(document.getElementById(id).value) || 1; }

  /*
   * THE ART, STRAIGHT OFF THE DISK.
   *
   * createObjectURL rather than an upload: the whole point is to look at
   * whatever Nano produced two minutes ago without an FTP round trip in
   * between. Nothing leaves the browser and nothing is stored, so a
   * reload asks again -- which is the right trade while the art changes
   * every few minutes.
   */
  var ART = { bg: null, h1: null, h2: null, ro: null, ri: null };

  /* ---------------------------------------------------------------- *
   * KEEPING THE WORK ACROSS A REFRESH
   *
   * Two stores, because the two kinds of thing are nothing alike.
   *
   * SETTINGS go in localStorage: a dozen numbers and a few strings,
   * trivially small, and wanted synchronously at boot so the sliders
   * are never briefly wrong.
   *
   * ART GOES IN INDEXEDDB, as the original Blob. localStorage holds
   * about 5MB of STRING, and a base64 data URL is a third bigger than
   * the file it encodes -- so two plates at the size these are painted
   * would either blow the quota or force a downscale, and downscaling
   * the art to save it defeats looking at the art. IndexedDB stores
   * binary and has no practical ceiling here.
   * ---------------------------------------------------------------- */
  var SKEY = 'sx-settings-v1';

  function idb(cb) {
    try {
      var r = indexedDB.open('sx-art', 1);
      r.onupgradeneeded = function () { r.result.createObjectStore('img'); };
      r.onsuccess = function () { cb(r.result); };
      r.onerror   = function () { cb(null); };
    } catch (e) { cb(null); }
  }
  function idbPut(key, blob) {
    idb(function (db) {
      if (!db) return;
      try { db.transaction('img', 'readwrite').objectStore('img').put(blob, key); } catch (e) {}
    });
  }
  function idbGet(key, cb) {
    idb(function (db) {
      if (!db) return cb(null);
      try {
        var q = db.transaction('img').objectStore('img').get(key);
        q.onsuccess = function () { cb(q.result || null); };
        q.onerror   = function () { cb(null); };
      } catch (e) { cb(null); }
    });
  }
  function idbClear() {
    idb(function (db) {
      if (!db) return;
      try { db.transaction('img', 'readwrite').objectStore('img').clear(); } catch (e) {}
    });
  }
  function pick(inputId, key) {
    document.getElementById(inputId).addEventListener('change', function (e) {
      var f = e.target.files && e.target.files[0];
      if (!f) { ART[key] = null; return; }
      var img = new Image();
      img.onload = function () { ART[key] = img; };
      img.src = URL.createObjectURL(f);
      idbPut(key, f);          /* the file itself, so a refresh keeps it */
    });
  }
  pick('a-bg', 'bg'); pick('a-h1', 'h1'); pick('a-h2', 'h2');
  pick('a-ro', 'ro'); pick('a-ri', 'ri');

  /*
   * AND A WAY IN THAT IS NOT A FILE PICKER. Once a plate is on the
   * server this takes a URL, and it is also how the room can be driven
   * from outside to check that the drawing works at all -- a file input
   * cannot be set programmatically, so without this there is no way to
   * prove the art renders without a human picking a file.
   */
  window.sxSetArt = function (key, src) {
    if (!(key in ART)) return false;
    var img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = function () { ART[key] = img; };
    img.src = src;
    return true;
  };

  /* ---------------------------------------------------------------- *
   * THE CLEARANCE, computed rather than played for.
   *
   * Three gaps matter and none of them moves with phase:
   *   g1  between neighbouring blades on the outer ring
   *   g2  the same on the inner ring
   *   g3  the annulus between the two rings
   *
   * Each must sit OUTSIDE [0.270, 0.420]. Below the band the ball
   * cannot enter, which is what a shield wants. Above it the ball
   * passes cleanly. Inside it, the ball fits in and cannot get out,
   * and a gap that closes on it between two counter-rotating bodies is
   * the worst version of that.
   * ---------------------------------------------------------------- */
  /* ---------------------------------------------------------------- *
   * THE HEAD'S SHAPE, AS A HIT AREA
   *
   * "Hit area isn't very accurate for the head shape." It was a circle
   * on a head with a jaw, a crown and two horns -- a radius wide
   * enough to cover the jaw also covers a lot of empty sky beside the
   * temples, and one narrow enough to miss the sky cuts the chin off.
   * There is no radius that is right.
   *
   * "The art isolated with a transparent background, so just stamp the
   * outline and match it for the hit box." Which is what this is: the
   * alpha edge of the h1 plate, traced to 45 points, normalised, and
   * carried in pinball-seraphim-room.js so it scales with the art
   * instead of with a number somebody has to remember to keep in step.
   *
   * THE SLIDER SURVIVES AS A SCALE. The shape is right; how generous
   * it is is still a feel question, so hhs multiplies the polygon
   * about the head's centre instead of setting a radius. 1.00 is the
   * silhouette exactly.
   * ---------------------------------------------------------------- */

  /* World-space outline, rebuilt only when the size or height moves. */
  var headPoly = null, headPolyKey = '';
  function headOutline() {
    var H = window.SX_HEAD;
    if (!H || !H.pts || H.pts.length < 3) return null;
    var hs = val('hs'), k = val('hhs'), y = HEAD.y, x = HEAD.x;
    var key = hs + '|' + k + '|' + x + '|' + y;
    if (headPoly && headPolyKey === key) return headPoly;
    /* The plate's own aspect, not the loaded image's: the points were
       measured on THAT picture, and a differently-proportioned plate
       would stretch the outline off its own art. */
    var asp = H.h / H.w;
    var out = new Array(H.pts.length);
    for (var i = 0; i < H.pts.length; i++) {
      var u = H.pts[i][0], v = H.pts[i][1];
      /* Screen y runs down and world y runs up, so v flips. */
      out[i] = [x + (u - 0.5) * hs * k, y + (0.5 - v) * hs * asp * k];
    }
    headPoly = out; headPolyKey = key;
    return out;
  }

  /* Crossing number. Cheap, and 45 points is nothing per frame. */
  function inPoly(poly, px, py) {
    var inside = false;
    for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      var xi = poly[i][0], yi = poly[i][1], xj = poly[j][0], yj = poly[j][1];
      if ((yi > py) !== (yj > py)
          && px < (xj - xi) * (py - yi) / (yj - yi) + xi) inside = !inside;
    }
    return inside;
  }

  /*
   * THE EDGE IT CAME IN THROUGH, so the ball leaves along that edge's
   * normal rather than straight back the way it arrived.
   *
   * "Right now it's not really reacting to the hits, and it's pretty
   * static." Half of that is the head not moving; the other half is
   * that every hit bounced the same way whatever it struck. A ball
   * that hits the jaw from below should come off the jaw.
   */
  function nearestNormal(poly, px, py) {
    var best = 1e9, nx = 0, ny = 1;
    for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      var ax = poly[j][0], ay = poly[j][1], bx = poly[i][0], by = poly[i][1];
      var ex = bx - ax, ey = by - ay, L2 = ex * ex + ey * ey;
      var t = L2 > 1e-9 ? Math.max(0, Math.min(1, ((px - ax) * ex + (py - ay) * ey) / L2)) : 0;
      var dx = px - (ax + t * ex), dy = py - (ay + t * ey);
      var d2 = dx * dx + dy * dy;
      if (d2 >= best) continue;
      best = d2;
      /* Outward normal: the edge normal, flipped to point away from
         the head's centre so a hit always pushes the ball out. */
      var L = Math.sqrt(L2) || 1;
      var ox = ey / L, oy = -ex / L;
      if (ox * (px - HEAD.x) + oy * (py - HEAD.y) < 0) { ox = -ox; oy = -oy; }
      nx = ox; ny = oy;
    }
    return [nx, ny];
  }

  function gaps() {
    var ro = val('ro'), ri = val('ri'), br = val('br'), no = val('no'), ni = val('ni');
    return {
      g1: 2 * ro * Math.sin(Math.PI / no) - 2 * br,
      g2: 2 * ri * Math.sin(Math.PI / ni) - 2 * br,
      g3: (ro - br) - (ri + br)
    };
  }
  function band(g) { return (g > WEDGE_LO && g < WEDGE_HI) ? 'wedge' : (g <= WEDGE_LO ? 'shut' : 'open'); }

  function showGaps() {
    var g = gaps(), bad = 0;
    [['g1','v1',g.g1], ['g2','v2',g.g2], ['g3','v3',g.g3]].forEach(function (r) {
      var b = band(r[2]);
      if (b === 'wedge') bad++;
      document.getElementById('sx-' + r[0]).textContent = r[2].toFixed(3);
      var el = document.getElementById('sx-' + r[1]);
      el.textContent = b === 'wedge' ? 'WEDGE' : (b === 'shut' ? 'shut' : 'passes');
      el.className = b === 'wedge' ? 'sx-bad' : 'sx-ok';
    });
    var v = document.getElementById('sx-verdict');
    if (bad) { v.textContent = bad + ' gap' + (bad === 1 ? '' : 's') + ' in the wedge band - a ball will stick'; v.className = 'sx-verdict sx-bad'; }
    else     { v.textContent = 'Legal. No gap can trap the ball.'; v.className = 'sx-verdict sx-ok'; }
  }

  /* ---------------------------------------------------------------- *
   * THE WORLD
   * ---------------------------------------------------------------- */
  var world, ball = null, flipL = null, flipR = null, head = null, outer = [], inner = [];
  var phase = 'head', hits = 0, started = 0, tell = '';
  /*
   * TWO RINGS, BROKEN IN ORDER, AND NEITHER VANISHES MID-FIGHT.
   *
   * It used to be one spin that every hit chipped at until a threshold
   * retracted both rings together. The owner's version is better and is
   * what a shield should be: the OUTER ring takes every hit until it is
   * spent and withdraws, and only then is the inner one reachable.
   *
   * A ring slows EVENLY across its own hit count -- spin * (1 - hits/hp)
   * -- so it is visibly winding down from the first hit and stops dead
   * on the last. One number to tune per ring instead of a speed, a decay
   * and a threshold that had to be kept in agreement with each other.
   */
  var stage = 'outer';          /* which ring is taking hits */
  var hits2 = 0;                /* hits on the OPEN head, before the rings */
  var hitO = 0, hitI = 0;       /* hits landed on each */
  var rO = 0, rI = 0;           /* how far each ring is extended, 0..1 */
  /*
   * THE RING ANGLE IS ACCUMULATED, not derived from the clock.
   *
   * It used to be `performance.now()/1000 * spin`, which is absolute
   * time multiplied by the current speed -- so the instant a blade hit
   * dropped the spin, every blade JUMPED to wherever that new multiple
   * put it. Slowing the shield is the entire mechanic, so the one
   * moment it mattered was the one moment it teleported.
   */
  var angO = 0, angI = 0;   /* each ring keeps its own, since they slow apart */

  /*
   * A CLOCK, AND A COOLDOWN BETWEEN HITS.
   *
   * The hit tests are distance checks run every tick, and the loop steps
   * at 240Hz -- so a ball that lingers near the head for a tenth of a
   * second registered twenty-four hits. Four to crack the head, four
   * more on the open core and fourteen on the rings went past in a
   * single contact, which is why the shield appeared to deploy the
   * instant the head cracked and why the open head could not be fought
   * at all. Nothing was wrong with the stages; they were all being
   * spent in one frame.
   *
   * 0.20 seconds, which is the engine's own figure -- onStandup carries
   * the same guard for the same reason, and it is long enough that a
   * ball rattling in a pocket cannot farm a target.
   */
  var simT = 0;
  var lastHeadHit = -9, lastBladeHit = -9;

  /*
   * DRAWN RAILS.
   *
   * Every alignment fight on this table has been the same shape: the
   * geometry is authored as numbers, the art is painted separately, and
   * the two are reconciled by guessing an offset and looking. Drawing
   * the rail ON the art inverts that -- the picture is the reference and
   * the numbers come out at the end.
   *
   * Each rail is a list of world points plus a planck chain. Kept
   * together so undo can drop both, and so the points can be copied out
   * when a shape turns out to be worth keeping.
   */
  var rails = [];        /* { pts: [[x,y],..], body } */
  var drawing = null;    /* the rail being drawn right now */
  /*
   * WHERE THE BALL COMES IN. Null means the ordinary feed -- up the
   * middle, the way every other floor does it. Set it and the ball is
   * DROPPED there instead, which is what testing a rail wants: a shot
   * that arrives from the shooter lane tells you nothing about whether
   * a guide two thirds up the board catches a ball falling into it.
   */
  var spawnPt = null;

  function wall(x1, y1, x2, y2) {
    var b = world.createBody();
    b.createFixture(pl.Edge(Vec2(x1, y1), Vec2(x2, y2)), { friction: 0.08, restitution: 0.30 });
    return b;
  }

  /*
   * THE BATS, COPIED FROM THE REAL TABLE RATHER THAN INVENTED.
   *
   * Mine pointed OUTWARD -- pivot inboard, tip toward the side wall --
   * which is not how any of the three decks are built and not how a
   * pinball table works. The engine's Flipper has it as `reach = -side
   * * len`, so the LEFT bat (side -1) reaches to the RIGHT, inward
   * toward the drain, and the right bat mirrors it. Every number below
   * is lifted from there:
   *
   *   len 0.78 pivot to tip, thickness 0.112
   *   pivots at (W - 1.920) / 2 and its mirror, y 1.30
   *   REST 0.497 rad -- 28.5 degrees below horizontal, the Williams
   *   standard; a shallower rest turns the gap into a funnel and a
   *   steeper one rolls every ball off the tip
   *   SWEEP 0.933, so the lift is -side * (SWEEP - REST)
   *
   * AND referenceAngle MUST BE PASSED AND MUST BE ZERO. Planck derives
   * it from the body's current angle when it is left out, and the angle
   * is set to rest first -- so every absolute limit below would be
   * applied relative to rest instead. The engine carries a long note
   * about the day that cost it; this is the same joint.
   *
   * MY EARLIER "FIX" TREATED THE SYMPTOM. The bats rested raised and
   * flapped down, and I inverted the motor signs, which made them rest
   * down while still pointing the wrong way. With the reach corrected
   * the original signs are the right ones.
   */
  var BAT_LEN = 0.78, BAT_TIP = 0.112 / 2, BAT_REST = 0.497, BAT_SWEEP = 0.933;

  function flipper(x, y, side) {
    var reach = -side * BAT_LEN;
    var rest  =  side * BAT_REST;
    var lift  = -side * (BAT_SWEEP - BAT_REST);

    var b = world.createDynamicBody({ position: Vec2(x, y) });
    b.setAngle(rest);
    var fd = { density: 24, friction: 0.72, restitution: 0.10 };
    b.createFixture(pl.Polygon([Vec2(0, BAT_TIP), Vec2(0, -BAT_TIP),
                                Vec2(reach, -BAT_TIP), Vec2(reach, BAT_TIP)]), fd);
    /* A rubber round on the end, not a flat chamfer: two corners make a
       shallow wedge that guides the ball down the middle, which is the
       dead-space complaint the real table already answered. */
    b.createFixture(pl.Circle(Vec2(reach, 0), BAT_TIP), fd);

    var anchor = world.createBody({ position: Vec2(x, y) });
    var j = world.createJoint(pl.RevoluteJoint({
      referenceAngle: 0,
      enableMotor: true, maxMotorTorque: 1100, motorSpeed: 0,
      enableLimit: true,
      lowerAngle: Math.min(rest, lift),
      upperAngle: Math.max(rest, lift)
    }, anchor, b, Vec2(x, y)));
    return { body: b, joint: j, anchor: anchor, side: side, reach: reach, up: false };
  }

  /*
   * The real table's pivots are (W - 1.920) / 2 and its mirror at y 1.30,
   * which is where these start. They are sliders because the art at the
   * bottom of this room is not the art at the bottom of the other three,
   * and the Pit already carries its own bat lift for exactly that reason.
   */
  function buildBats() {
    if (flipL && flipL.body) { world.destroyBody(flipL.body); world.destroyBody(flipL.anchor); }
    if (flipR && flipR.body) { world.destroyBody(flipR.body); world.destroyBody(flipR.anchor); }
    var y = val('bty'), pivL = (W - val('btg')) / 2;
    flipL = flipper(pivL, y, -1);
    flipR = flipper(W - pivL, y, 1);
  }

  function buildRings() {
    outer.forEach(function (b) { world.destroyBody(b); });
    inner.forEach(function (b) { world.destroyBody(b); });
    outer = []; inner = [];
    var br = val('br'), no = val('no'), ni = val('ni');
    function ring(n, into) {
      for (var i = 0; i < n; i++) {
        var b = world.createKinematicBody({ position: Vec2(HEAD.x, HEAD.y) });
        b.createFixture(pl.Circle(br), { friction: 0.05, restitution: 0.92 });
        b.sxA = (i / n) * Math.PI * 2;
        into.push(b);
      }
    }
    ring(no, outer); ring(ni, inner);
  }

  function build() {
    world = pl.World(Vec2(0, GRAV));
    wall(0, 0, 0, H); wall(W, 0, W, H); wall(0, H, W, H);
    /* The apron: a drain mouth in the middle, which is the exit back to
       the Vault. A sealed room is how the Warden pile-up happened. */
    wall(0, 0, 2.10, 0.9); wall(W, 0, W - 2.10, 0.9);
    buildBats();
    buildRings();
    resetFight();
  }

  function resetFight() {
    phase = 'head'; hits = 0; hits2 = 0; started = 0;
    stage = 'outer'; hitO = 0; hitI = 0; rO = 0; rI = 0;
    tell = 'Hit the head. ' + val('hp') + ' to crack it.';
  }
  /*
   * READ LIVE FROM THE SLIDER, never latched.
   *
   * spin used to be copied into a variable when the shield came up, so
   * dragging the speed did nothing until the fight was restarted --
   * which is the one slider whose whole purpose is to be judged by eye
   * while it moves. Every other control here is read at the point it is
   * used; this one was the exception and had no reason to be.
   *
   * Zero outside the shield rather than a separate flag: nothing is
   * turning when there is no ring out, and carrying a latched speed
   * through the other phases is what created the staleness.
   */
  function spinO() {
    if (phase !== 'shield') return 0;
    return val('spin') * Math.max(0, 1 - hitO / Math.max(1, val('ohp')));
  }
  function spinI() {
    if (phase !== 'shield') return 0;
    return val('spin') * Math.max(0, 1 - hitI / Math.max(1, val('ihp')));
  }

  function railBody(pts) {
    if (pts.length < 2) return null;
    var b = world.createBody();
    for (var i = 1; i < pts.length; i++) {
      b.createFixture(pl.Edge(Vec2(pts[i - 1][0], pts[i - 1][1]), Vec2(pts[i][0], pts[i][1])),
                      { friction: 0.08, restitution: 0.30 });
    }
    return b;
  }
  function railCount() {
    var el = document.getElementById('d-count');
    var n = rails.length, p = rails.reduce(function (a, r) { return a + r.pts.length; }, 0);
    el.textContent = n ? (n + ' rail' + (n === 1 ? '' : 's') + ', ' + p + ' points.') : 'No rails drawn.';
  }

  function serve() {
    if (ball) { world.destroyBody(ball); ball = null; }
    /*
     * JETTISONED UP THE MIDDLE, the way every other floor feeds a ball.
     *
     * It was dropped in on the right at 3.4 and arrived about a third of
     * the way down, nowhere near the head -- which made the fight
     * unreachable without luck. stepArena does this properly on the
     * Vault: from the deck floor, hard up the centre, with a little
     * sideways so three balls do not stack into one column.
     *
     * 13.0 RATHER THAN THE ARENA'S 19.0, and the number is solved rather
     * than copied. Apex is start + v^2/2g, so in this room 11.81 exactly
     * reaches the core at 6.84, 14 is already into the ceiling at 9.00,
     * and 13 tops out at 8.17 -- past the head with enough left to
     * strike it rather than die on the way up.
     */
    var at = spawnPt ? Vec2(spawnPt[0], spawnPt[1]) : Vec2(CX, 0.56);
    ball = world.createDynamicBody({ position: at, bullet: true });
    ball.createFixture(pl.Circle(BALL_R), { density: 1, friction: 0.04, restitution: 0.42 });
    /* Dropped from a set point, fed from the floor otherwise. A drop
       with no velocity is the honest test of a guide: it arrives with
       nothing but gravity, which is the hardest case for a rail to
       catch. */
    ball.setLinearVelocity(spawnPt ? Vec2(0, 0)
                                   : Vec2((Math.random() - 0.5) * 1.4, 13.0));
    if (!started) started = performance.now();
  }

  /* ---------------------------------------------------------------- *
   * THE FIGHT
   *
   *   head    the first head is over the hole; hit it to crack it
   *   shield  the second head is open, the rings are out and spinning
   *   open    the rings have retracted, the hole is live
   *   core    the ball went through the core: killed, by the paying exit
   *   out     the timeout or the drain sent the ball back to the Vault
   *
   * THE SHIELD IS A TARGET, NOT A TIMER. Every hit on an outer blade
   * takes a bite out of the spin, so the wait is as long as the player
   * is bad at it rather than a fixed number -- the owner's call and
   * the right one. A timer with nothing to do in it is not pinball.
   * ---------------------------------------------------------------- */
  /*
   * THREE BEATS BEFORE THE SHIELD, not one.
   *
   *   head     the first head, closed, takes hp hits and cracks
   *   exposed  the second head is open and takes hp2 hits of its own
   *   shield   only now do the rings deploy
   *
   * The rings used to arrive the instant the first head cracked, which
   * made them the Seraphim's opening move. Put a beating on the open
   * head first and they read as something it calls up once it is
   * actually hurt -- the owner's, and it gives the art its moment
   * before anything covers it.
   */
  function hitHead() {
    if (phase === 'head') {
      hits++;
      if (hits >= val('hp')) {
        phase = 'exposed'; hits2 = 0;
        if (val('hp2') <= 0) { phase = 'shield'; stage = 'outer'; hitO = 0; hitI = 0;
          tell = 'The head cracks and the rings come straight up.'; return; }
        tell = 'The head cracks - the core is exposed. Keep hitting it.';
      } else {
        tell = 'Head: ' + hits + ' of ' + val('hp') + '.';
      }
      return;
    }
    if (phase === 'exposed') {
      hits2++;
      if (hits2 >= val('hp2')) {
        phase = 'shield'; stage = 'outer'; hitO = 0; hitI = 0;
        tell = 'It throws up the rings. Outer first.';
      } else {
        tell = 'Open head: ' + hits2 + ' of ' + val('hp2') + '.';
      }
    }
  }
  /*
   * A HIT ON WHICHEVER RING IS CURRENTLY THE TARGET. The other one is
   * still there and still turning -- it simply does not take damage yet,
   * which is what makes the outer ring a wall rather than a queue.
   */
  function hitBlade(which) {
    if (phase !== 'shield' || which !== stage) return;
    if (which === 'outer') {
      hitO++;
      if (hitO >= val('ohp')) {
        stage = 'inner';
        tell = 'The outer ring is spent. The inner one is still up.';
      } else {
        tell = 'Outer ' + hitO + ' of ' + val('ohp') + ' - ' + (spinO() / (2 * Math.PI)).toFixed(2) + ' rev/s.';
      }
    } else {
      hitI++;
      if (hitI >= val('ihp')) {
        phase = 'open';
        tell = 'Both rings are down. The core is open.';
      } else {
        tell = 'Inner ' + hitI + ' of ' + val('ihp') + ' - ' + (spinI() / (2 * Math.PI)).toFixed(2) + ' rev/s.';
      }
    }
  }

  function step(dt) {
    simT += dt;
    /* The head sits where the art wants it, which is a slider because
       the art keeps changing and nobody should be editing a constant to
       line a picture up. */
    HEAD = Vec2(CX, val('hy'));
    /* Each ring extends while it still matters and withdraws when it is
       spent -- the outer one leaves the moment the inner becomes the
       target, which is the whole shape of the fight. */
    var wantO = (phase === 'shield' && stage === 'outer') ? 1 : 0;
    var wantI = (phase === 'shield') ? 1 : 0;
    rO += (wantO - rO) * Math.min(1, dt * 2.2);
    rI += (wantI - rI) * Math.min(1, dt * 2.2);
    /* Two angles now, because the rings no longer share a speed. */
    angO += spinO() * dt;
    angI += spinI() * dt;
    var ro = val('ro') * rO, ri = val('ri') * rI;

    function place(list, radius, dir, ang) {
      for (var i = 0; i < list.length; i++) {
        /*
         * ang IS ALREADY THE ACCUMULATED ANGLE, spin included -- it is
         * built as ringAng += spin * dt. Multiplying by spin again here
         * made the BODIES turn at the square of the rate the ART turns
         * at, so the hitboxes drifted away from the blades on screen
         * and faster the quicker it span. Both read the same number now.
         */
        var b = list[i], a = b.sxA + dir * ang;
        var x = HEAD.x + Math.cos(a) * radius, y = HEAD.y + Math.sin(a) * radius;
        var p = b.getPosition();
        /* Kinematic: give it the velocity that carries it there, so the
           solver sees a moving blade rather than a teleport. */
        b.setLinearVelocity(Vec2((x - p.x) / dt, (y - p.y) / dt));
      }
    }
    if (rO > 0.01) place(outer, ro, dirOf('dro'), angO);
    else outer.forEach(function (b) { b.setLinearVelocity(Vec2(0, 0)); b.setPosition(HEAD); });
    if (rI > 0.01) place(inner, ri, dirOf('dri'), angI);
    else inner.forEach(function (b) { b.setLinearVelocity(Vec2(0, 0)); b.setPosition(HEAD); });

    /*
     * THE MOTOR SIGNS WERE BOTH INVERTED, which is why these sat raised
     * and flapped DOWNWARD -- "flapping like bird wings".
     *
     * Work it from the tip. The left bat's tip is at local (-1.24, 0),
     * so its height is -1.24*sin(a): the tip hangs BELOW the pivot at
     * POSITIVE angle, and rises as the angle goes negative. The right
     * bat's tip is at +1.24, so every sign is the other way round.
     *
     * Resting therefore wants -side, and flipping wants +side. It was
     * the other way round on both.
     */
    /* Toward lift when pressed, toward rest when not. With reach the
       right way round these are the signs the real table uses. */
    var hold = document.getElementById('bthold').checked;
    [flipL, flipR].forEach(function (f) {
      f.joint.setMotorSpeed((f.up || hold) ? f.side * -26 : f.side * 11);
    });

    world.step(dt, 8, 3);

    if (ball) {
      var p = ball.getPosition(), d = Vec2.distance(p, HEAD);
      /* The head, as a collision: a simple radial test rather than a
         body, because what is being tested here is the rings. */
      /*
       * THE HEAD'S HIT RADIUS FOLLOWS ITS ART.
       *
       * This was a hardcoded 0.55 while the drawn head is sized by the
       * hs slider -- so scaling the art to fit a plate moved the picture
       * and left the hitbox where it was. A head that is struck off its
       * own face is the same class of fault as the blades drifting from
       * their talons, and just as invisible: the ball simply bounces off
       * nothing, or passes through a jaw.
       *
       * 0.26 of the sprite's width, which is the core and its collar
       * rather than the whole painted head -- the horns and the halo are
       * not meant to be hittable.
       */
      var poly = (phase === 'head' || phase === 'exposed') ? headOutline() : null;
      var onHead = poly
        ? inPoly(poly, p.x, p.y)
        : (phase === 'head' || phase === 'exposed') && d < val('hs') * val('hhs');
      if (onHead && simT - lastHeadHit >= val('gap')) {
        lastHeadHit = simT;
        var v = ball.getLinearVelocity();
        if (poly) {
          /*
           * OFF THE EDGE IT STRUCK. Reflected about the local normal and
           * then given a floor on the outward component, because a
           * glancing hit that leaves the ball crawling along the jaw
           * re-triggers on the next frame the debounce allows and reads
           * as the head eating the ball.
           */
          var n = nearestNormal(poly, p.x, p.y);
          var dot = v.x * n[0] + v.y * n[1];
          var rx = v.x - 2 * dot * n[0], ry = v.y - 2 * dot * n[1];
          var sp = Math.sqrt(rx * rx + ry * ry) || 1;
          var out = rx * n[0] + ry * n[1];
          var kick = Math.max(0, 2.6 - out);
          ball.setLinearVelocity(Vec2(rx * 0.82 + n[0] * kick, ry * 0.82 + n[1] * kick));
        } else {
          ball.setLinearVelocity(Vec2(v.x * -0.7, Math.abs(v.y) * 0.8 + 1.5));
        }
        hitHead();
      }
      if (phase === 'shield') {
        var bandO = val('ro') * rO, bandI = val('ri') * rI, pad = val('br') + BALL_R + 0.02;
        /* Outer first: a ball that reaches the inner ring has already
           passed the outer one, so testing outer first cannot misread
           a grazing hit as an inner one. */
        if (simT - lastBladeHit >= val('gap')) {
          if (rO > 0.01 && Math.abs(d - bandO) < pad) { lastBladeHit = simT; hitBlade('outer'); }
          else if (rI > 0.01 && Math.abs(d - bandI) < pad) { lastBladeHit = simT; hitBlade('inner'); }
        }
      }
      /*
       * TWO WAYS BACK TO THE VAULT, AND THEY ARE NOT WORTH THE SAME.
       *
       * The core is the only thing in the room to aim at and the only
       * exit that has to be earned, so it pays; the bottom is where you
       * end up when you stop. Making both merely "return to the Vault"
       * would mean the room's whole fight changed nothing but a number
       * on the way out.
       */
      if (phase === 'open' && d < 0.30) {
        phase = 'core';
        tell = 'Through the core. Killed it AND took the earned exit - this is the one that pays.';
        world.destroyBody(ball); ball = null;
      }
      if (ball && p.y < -0.4) {
        world.destroyBody(ball); ball = null;
        tell = (phase === 'open')
          ? 'Killed it, then fell out the bottom. Back to the Vault, but the core was the paying exit.'
          : 'Out of the bottom - back to the Vault with nothing. Serve another.';
      }
    }

    if (started && phase !== 'core' && (performance.now() - started) / 1000 > val('secs')) {
      phase = 'out';
      tell = 'Timed out - the room returns you to the Vault. This is the guard that stops a sealed room.';
      if (ball) { world.destroyBody(ball); ball = null; }
    }
  }

  /* ---------------------------------------------------------------- *
   * DRAWING -- geometry only. No art: this is about whether it plays.
   * ---------------------------------------------------------------- */
  function px(v) { return v * PPU; }
  /*
   * A TALON, not a dot.
   *
   * Collision is still a circle -- that is what the clearance maths is
   * about and what the solver likes -- but a ring of circles reads as a
   * string of beads, and the question on the table is whether this
   * LOOKS like the Seraphim. So the body drawn is a hooked claw along
   * the tangent, in the cabinet's bone, over a circle nobody sees.
   */
  function talon(cx, cy, r, ang, dir) {
    ctx.save();
    ctx.translate(cx, cy);
    ctx.rotate(ang + (dir > 0 ? Math.PI / 2 : -Math.PI / 2));
    ctx.beginPath();
    ctx.moveTo(-r * 0.75, -r * 0.55);
    ctx.quadraticCurveTo(r * 1.5, -r * 0.5, r * 1.9, r * 0.95);
    ctx.quadraticCurveTo(r * 0.55, r * 0.15, -r * 0.7, r * 0.6);
    ctx.closePath();
    var g = ctx.createLinearGradient(-r, 0, r * 1.9, 0);
    g.addColorStop(0, '#6b5f50'); g.addColorStop(0.5, '#c9bca8'); g.addColorStop(1, '#f1e6d2');
    ctx.fillStyle = g; ctx.fill();
    ctx.strokeStyle = '#2a251e'; ctx.lineWidth = Math.max(1, r * 0.12); ctx.stroke();
    ctx.restore();
  }

  function draw() {
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.fillStyle = '#0b0a09'; ctx.fillRect(0, 0, cv.width, cv.height);

    /*
     * DRAWN IN SCREEN SPACE, not the flipped world space the physics
     * uses. An image drawn under scale(1,-1) comes out upside down, and
     * flipping it back per draw is two transforms fighting -- so world
     * points are converted once, here, and everything is drawn the right
     * way up.
     */
    function sx(x) { return x * PPU; }
    function sy(y) { return cv.height - y * PPU; }

    if (ART.bg) ctx.drawImage(ART.bg, 0, 0, sx(W), cv.height);
    else {
      ctx.strokeStyle = '#2a251e'; ctx.lineWidth = 2;
      ctx.strokeRect(1, 1, sx(W) - 2, cv.height - 2);
      ctx.fillStyle = '#6b5f50';
      ctx.font = '12px Courier New'; ctx.textAlign = 'center';
      ctx.fillText('load a background', sx(W) / 2, cv.height / 2);
      ctx.textAlign = 'left';
    }

    /* The head, over the core, at the size and height the sliders say.
       Gone entirely once it is dead -- which is what the headless plate
       is for: the core is simply exposed underneath. */
    /* h1 only while the first head is whole; everything after it is the
       open-core head, right up until the kill removes it entirely. */
    var hImg = (phase === 'head') ? ART.h1 : ART.h2;
    if (hImg && phase !== 'core' && phase !== 'out') {
      var hw = val('hs') * PPU, hh = hw * (hImg.height / hImg.width);
      ctx.drawImage(hImg, sx(HEAD.x) - hw / 2, sy(HEAD.y) - hh / 2, hw, hh);
    }

    /*
     * EACH RING IS ONE IMAGE, DRAWN ONCE AND SPUN AS A WHOLE.
     *
     * I had this tiling a single blade around the circle, because
     * "isolated blade" read as one blade rather than one ring. Copying
     * a complete ring N times around a circle produces a ring of rings,
     * which is exactly what it produced.
     *
     * So: one drawImage per ring, rotated about the core, outer one way
     * and inner the other. Sized off the SAME radius the collision
     * circles use, times a scale, because the painted blades overhang
     * the centre line the bodies sit on.
     *
     * The collision is still N circles underneath. It has to be -- the
     * clearance rule is about gaps between bodies, and a single rotating
     * image has no gaps to measure.
     */
    if (rO > 0.01 || rI > 0.01) {
      function ring(img, radius, scale, turn, dir, n, dr, ang) {
        if (img) {
          var w = 2 * radius * PPU * scale, h = w * (img.height / img.width);
          ctx.save();
          ctx.translate(sx(HEAD.x), sy(HEAD.y));
          ctx.rotate(dir * -ang + turn * Math.PI / 180);
          ctx.drawImage(img, -w / 2, -h / 2, w, h);
          ctx.restore();
          return;
        }
        /* No art yet: the drawn talons, one per collision body. */
        var br = val('br') * PPU;
        n.forEach(function (b) {
          var p = b.getPosition();
          talon(sx(p.x), sy(p.y), br, -Math.atan2(p.y - HEAD.y, p.x - HEAD.x), dr);
        });
      }
      /* Each ring is drawn only while it is still out, and at its own
         angle -- they slow apart now, so one shared angle would show the
         spent ring still keeping pace with the live one. */
      if (rO > 0.01) ring(ART.ro, val('ro') * rO, val('ros'), val('rot'), dirOf('dro'), outer, dirOf('dro'), angO);
      if (rI > 0.01) ring(ART.ri, val('ri') * rI, val('ris'), val('rit'), dirOf('dri'), inner, dirOf('dri'), angI);
    }

    if (phase === 'core') {
      ctx.beginPath(); ctx.arc(sx(HEAD.x), sy(HEAD.y), PPU * 0.34, 0, 7);
      ctx.strokeStyle = '#8fbf7f'; ctx.lineWidth = 3; ctx.stroke();
    }

    /*
     * THE HIT AREAS, WHEN ASKED FOR.
     *
     * "It is not letting me hit the main head consistently" is a
     * complaint about something invisible: the ball either touched a
     * circle or it did not, and nothing on screen said where that circle
     * was. Drawing it turns a feel problem into a measurement, the same
     * way the clearance panel did for the rings.
     */
    if (document.getElementById('showhit').checked) {
      ctx.setLineDash([5, 4]); ctx.lineWidth = 1.5;
      if (phase === 'head' || phase === 'exposed') {
        ctx.strokeStyle = '#8fbf7f';
        ctx.beginPath();
        var hp = headOutline();
        if (hp) {
          ctx.moveTo(sx(hp[0][0]), sy(hp[0][1]));
          for (var hi = 1; hi < hp.length; hi++) ctx.lineTo(sx(hp[hi][0]), sy(hp[hi][1]));
          ctx.closePath();
        } else {
          ctx.arc(sx(HEAD.x), sy(HEAD.y), val('hs') * val('hhs') * PPU, 0, 7);
        }
        ctx.stroke();
      }
      if (phase === 'shield') {
        var pad2 = (val('br') + BALL_R + 0.02) * PPU;
        [[val('ro') * rO, rO, '#e8b24a'], [val('ri') * rI, rI, '#c9bca8']].forEach(function (b) {
          if (b[1] <= 0.01) return;
          ctx.strokeStyle = b[2];
          [b[0] * PPU - pad2, b[0] * PPU + pad2].forEach(function (rr) {
            ctx.beginPath(); ctx.arc(sx(HEAD.x), sy(HEAD.y), rr, 0, 7); ctx.stroke();
          });
        });
      }
      ctx.setLineDash([]);
    }

    /*
     * THE DRAWN RAILS, over the art they were drawn on. The one still
     * under the cursor is drawn dimmer, so it reads as not-yet-a-rail.
     */
    function stroke(pts, live) {
      if (pts.length < 2) return;
      ctx.beginPath();
      ctx.moveTo(sx(pts[0][0]), sy(pts[0][1]));
      for (var i = 1; i < pts.length; i++) ctx.lineTo(sx(pts[i][0]), sy(pts[i][1]));
      ctx.lineCap = 'round'; ctx.lineJoin = 'round';
      ctx.lineWidth = val('rth') * PPU + 2;
      ctx.strokeStyle = '#17140f'; ctx.stroke();
      ctx.lineWidth = val('rth') * PPU;
      ctx.strokeStyle = live ? '#8fbf7f' : '#c9bca8'; ctx.stroke();
    }
    rails.forEach(function (r) { stroke(r.pts, false); });
    if (drawing) stroke(drawing.pts, true);

    /* The drop point, as a ring with a cross in it -- a filled dot is
       indistinguishable from the ball sitting on it. */
    if (spawnPt) {
      var px0 = sx(spawnPt[0]), py0 = sy(spawnPt[1]), rr = PPU * 0.22;
      ctx.strokeStyle = '#8fbf7f'; ctx.lineWidth = 2;
      ctx.beginPath(); ctx.arc(px0, py0, rr, 0, 7); ctx.stroke();
      ctx.beginPath();
      ctx.moveTo(px0 - rr, py0); ctx.lineTo(px0 + rr, py0);
      ctx.moveTo(px0, py0 - rr); ctx.lineTo(px0, py0 + rr);
      ctx.stroke();
    }

    /* Flippers and ball on top of everything. */
    [flipL, flipR].forEach(function (f) {
      var p = f.body.getWorldPoint(Vec2(0, 0));
      var t = f.body.getWorldPoint(Vec2(f.reach, 0));
      ctx.beginPath();
      ctx.moveTo(sx(p.x), sy(p.y)); ctx.lineTo(sx(t.x), sy(t.y));
      ctx.lineCap = 'round'; ctx.lineWidth = PPU * 0.17;
      ctx.strokeStyle = '#c9bca8'; ctx.stroke();
      ctx.lineWidth = PPU * 0.09; ctx.strokeStyle = '#2a251e'; ctx.stroke();
    });

    if (ball) {
      var bp = ball.getPosition();
      var g = ctx.createRadialGradient(sx(bp.x) - PPU * 0.04, sy(bp.y) - PPU * 0.05, PPU * 0.02,
                                       sx(bp.x), sy(bp.y), PPU * BALL_R);
      g.addColorStop(0, '#ffffff'); g.addColorStop(0.5, '#cfc6b6'); g.addColorStop(1, '#6b5f50');
      ctx.beginPath(); ctx.arc(sx(bp.x), sy(bp.y), PPU * BALL_R, 0, 7);
      ctx.fillStyle = g; ctx.fill();
    }

    document.getElementById('sx-phase').textContent = phase.toUpperCase();
    document.getElementById('sx-tell').textContent = tell;
  }

  /* ---- input: halves of the board, so it works on a phone ---- */
  function at(e) {
    var r = cv.getBoundingClientRect();
    var t = (e.touches && e.touches[0]) || e;
    return (t.clientX - r.left) < r.width / 2 ? flipL : flipR;
  }
  /* World coordinates from a pointer, which is the whole trick: the
     canvas is drawn in screen space but the bodies live in world space,
     and the stage is scaled by CSS on a phone. */
  function worldAt(e) {
    var r = cv.getBoundingClientRect();
    var t = (e.touches && e.touches[0]) || e;
    var x = (t.clientX - r.left) / r.width * W;
    var y = (1 - (t.clientY - r.top) / r.height) * H;
    return [x, y];
  }
  function mode() { return document.getElementById('cmode').value; }

  /*
   * THE ERASER. Distance from the pointer to each SEGMENT of a rail,
   * not to its points -- a long straight rail has two points metres
   * apart and rubbing the middle of it would find neither.
   */
  function eraseAt(wp) {
    var r2 = val('ers'), hit = false;
    for (var i = rails.length - 1; i >= 0; i--) {
      var pts = rails[i].pts, near = false;
      for (var j = 1; j < pts.length && !near; j++) {
        var ax = pts[j - 1][0], ay = pts[j - 1][1], bx = pts[j][0], by = pts[j][1];
        var dx = bx - ax, dy = by - ay, L2 = dx * dx + dy * dy;
        var t = L2 ? Math.max(0, Math.min(1, ((wp[0] - ax) * dx + (wp[1] - ay) * dy) / L2)) : 0;
        var qx = ax + t * dx, qy = ay + t * dy;
        if (Math.hypot(wp[0] - qx, wp[1] - qy) <= r2) near = true;
      }
      if (near) {
        if (rails[i].body) world.destroyBody(rails[i].body);
        rails.splice(i, 1); hit = true;
      }
    }
    if (hit) { railCount(); saveSoon(); }
    return hit;
  }

  var erasing = false;
  function down(e) {
    e.preventDefault();
    var m = mode();
    if (m === 'draw')  { drawing = { pts: [worldAt(e)], body: null }; return; }
    if (m === 'erase') { erasing = true; eraseAt(worldAt(e)); return; }
    if (m === 'spawn') {
      spawnPt = worldAt(e);
      tell = 'Drop point set at ' + spawnPt[0].toFixed(2) + ', ' + spawnPt[1].toFixed(2) + '.';
      saveSoon();
      serve();
      return;
    }
    at(e).up = true;
  }
  function move(e) {
    if (erasing) { e.preventDefault(); eraseAt(worldAt(e)); return; }
    if (!drawing) return;
    e.preventDefault();
    var p = worldAt(e), last = drawing.pts[drawing.pts.length - 1];
    /* One point every 0.12 units: freehand at frame rate makes hundreds
       of them, and a chain of hundreds is a chain nobody can read or
       paste anywhere useful. */
    if (Math.hypot(p[0] - last[0], p[1] - last[1]) < 0.12) return;
    drawing.pts.push(p);
  }
  function up(e) {
    e.preventDefault();
    if (erasing) { erasing = false; return; }
    if (drawing) {
      if (drawing.pts.length >= 2) {
        drawing.body = railBody(drawing.pts);
        rails.push(drawing);
        railCount(); saveSoon();
      }
      drawing = null;
      return;
    }
    flipL.up = flipR.up = false;
  }
  cv.addEventListener('mousedown', down); cv.addEventListener('mouseup', up);
  cv.addEventListener('mousemove', move);
  cv.addEventListener('touchstart', down, { passive: false });
  cv.addEventListener('touchmove', move, { passive: false });
  cv.addEventListener('touchend', up, { passive: false });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowLeft')  flipL.up = true;
    if (e.key === 'ArrowRight') flipR.up = true;
    if (e.key === ' ') { e.preventDefault(); serve(); }
  });
  document.addEventListener('keyup', function (e) {
    if (e.key === 'ArrowLeft')  flipL.up = false;
    if (e.key === 'ArrowRight') flipR.up = false;
  });

  /*
   * STATE PREVIEW. The fight is a fight, and "is this cool" is a
   * question about the picture rather than about surviving to it -- so
   * each state can be jumped to and looked at.
   */
  Array.prototype.forEach.call(document.querySelectorAll('.sx-go'), function (b) {
    b.addEventListener('click', function () {
      var g = b.getAttribute('data-go');
      phase = g; hits = 0; started = performance.now();
      if (g === 'shield')       { stage = 'outer'; hitO = 0; hitI = 0; hits2 = val('hp2'); }
      else if (g === 'exposed') { rO = 0; rI = 0; hits = val('hp'); hits2 = 0; }
      else if (g === 'open')    { hitO = val('ohp'); hitI = val('ihp'); }
      else { rO = 0; rI = 0; hits = 0; hits2 = 0; hitO = 0; hitI = 0; stage = 'outer'; }
      tell = 'Previewing: ' + g;
    });
  });

  /*
   * REMEMBER WHICH PANELS ARE OPEN. <details> does not survive a reload
   * on its own, and re-opening the same three every visit is the kind of
   * small tax that stops a tool being used.
   */
  Array.prototype.forEach.call(document.querySelectorAll('.sx-card[data-k]'), function (d) {
    var k = 'sx-open-' + d.getAttribute('data-k');
    try {
      var v = localStorage.getItem(k);
      if (v !== null) d.open = (v === '1');
    } catch (e) {}
    d.addEventListener('toggle', function () {
      try { localStorage.setItem(k, d.open ? '1' : '0'); } catch (e) {}
    });
  });

  document.getElementById('d-undo').addEventListener('click', function () {
    var r = rails.pop();
    if (r && r.body) world.destroyBody(r.body);
    railCount(); saveSoon();
  });
  document.getElementById('d-clear').addEventListener('click', function () {
    rails.forEach(function (r) { if (r.body) world.destroyBody(r.body); });
    rails = []; railCount(); saveSoon();
  });
  document.getElementById('d-copy').addEventListener('click', function () {
    /*
     * OUT AS CODE, NOT AS A PICTURE. The point of drawing on the art is
     * to end up with numbers that can be pasted into the table, so the
     * copy is a chain() call per rail in the engine's own shape, rounded
     * to three places -- which is finer than the ball by two orders of
     * magnitude and still readable.
     */
    var out = rails.map(function (r, i) {
      return '/* rail ' + (i + 1) + ' */\nthis.chain([' +
        r.pts.map(function (p) { return 'Vec2(' + p[0].toFixed(3) + ', ' + p[1].toFixed(3) + ')'; }).join(', ') +
        '], MAT.metal, \'rail\');';
    }).join('\n\n');
    if (!out) { tell = 'Nothing drawn to copy.'; return; }
    if (navigator.clipboard) navigator.clipboard.writeText(out).then(
      function () { tell = rails.length + ' rail(s) copied as chain() calls.'; },
      function () { console.log(out); tell = 'Clipboard refused - points are in the console.'; });
    else { console.log(out); tell = 'Points are in the console.'; }
  });
  /* Flippers must not fire while a rail is being drawn, and the two
     share a canvas. Releasing the checkbox also releases the bats, or
     one stays held from the press that turned drawing on. */
  document.getElementById('cmode').addEventListener('change', function () {
    flipL.up = flipR.up = false;
    drawing = null; erasing = false;
    tell = this.value === 'draw'  ? 'Drag on the board to lay a rail.'
         : this.value === 'erase' ? 'Rub over a rail to remove it.'
         : this.value === 'spawn' ? 'Tap the board to drop a ball there.'
         : '';
  });

  document.getElementById('d-nospawn').addEventListener('click', function () {
    spawnPt = null; saveSoon();
    tell = 'Drop point cleared - back to the feed up the middle.';
  });

  document.getElementById('sx-serve').addEventListener('click', serve);
  document.getElementById('sx-reset').addEventListener('click', function () {
    buildRings(); resetFight();
  });

  ['ro','ri','br','no','ni','hp','hp2','hhs','gap','spin','ohp','ihp','secs','hs','hy','ros','ris','rot','rit','rth','ers','bty','btg'].forEach(function (id) {
    var el = document.getElementById(id), out = document.getElementById('o-' + id);
    function sync() {
      /*
       * SPIN IS SHOWN IN REVOLUTIONS, not radians.
       *
       * It is radians per second internally, and 5.0 of those is most of
       * a revolution every second -- which is why the art blurred. A
       * number nobody can picture is a number nobody can tune, so the
       * readout says what the ring is actually doing.
       */
      /* The hit size means nothing as a fraction, so it is also shown in
         the units the rest of the page is measured in. */
      if (id === 'hhs') {
        /* A scale on the traced outline now, not a radius -- 1.00 is the
           silhouette exactly. The old reading said "0.49 (0.78 radius)",
           which described a circle that is no longer what is tested. */
        var pc = Math.round(parseFloat(el.value) * 100);
        out.textContent = parseFloat(el.value).toFixed(2)
          + (pc === 100 ? ' (the outline)' : ' (' + pc + '% of the outline)');
      } else if (id === 'spin') {
        var r = parseFloat(el.value);
        out.textContent = r.toFixed(2) + ' (' + (r / (2 * Math.PI)).toFixed(2) + ' rev/s)';
      } else {
        out.textContent = (id === 'no' || id === 'ni' || id === 'hp' || id === 'hp2' || id === 'secs'
                           || id === 'ohp' || id === 'ihp'
                           || id === 'rot' || id === 'rit')
          ? el.value : parseFloat(el.value).toFixed(2);
      }
      /* Art placement, not clearance -- these never change the geometry. */
      if (id === 'hs' || id === 'hy' || id === 'ros' || id === 'ris'
          || id === 'rot' || id === 'rit' || id === 'rth'
          || id === 'ers' || id === 'bty' || id === 'btg') return;
      showGaps();
    }
    el.addEventListener('input', function () {
      sync();
      if (id === 'br' || id === 'no' || id === 'ni') buildRings();
      if (id === 'bty' || id === 'btg') buildBats();
    });
    sync();
  });

  /* ---------------------------------------------------------------- *
   * SAVE AND RESTORE
   *
   * Everything a session is: every control, the rails that were drawn,
   * and where the ball is dropped. Saved on any change, debounced,
   * because dragging a slider fires input every frame and writing
   * localStorage sixty times a second is a stutter nobody can explain.
   * ---------------------------------------------------------------- */
  var CTRLS = ['ro','ri','br','no','ni','hp','hp2','hhs','gap','spin','ohp','ihp','secs','hs','hy',
               'ros','ris','rot','rit','rth','ers','bty','btg'];
  var SELS  = ['cmode','dro','dri'];
  var CHKS  = ['bthold','showhit'];
  var saveT = 0;

  function saveSoon() {
    clearTimeout(saveT);
    saveT = setTimeout(function () {
      var d = { v: 1, n: {}, s: {}, c: {}, rails: [], spawn: spawnPt };
      CTRLS.forEach(function (id) { d.n[id] = document.getElementById(id).value; });
      SELS.forEach(function (id)  { d.s[id] = document.getElementById(id).value; });
      CHKS.forEach(function (id)  { d.c[id] = document.getElementById(id).checked; });
      d.rails = rails.map(function (r) { return r.pts; });
      try { localStorage.setItem(SKEY, JSON.stringify(d)); } catch (e) {}
    }, 250);
  }

  function restore() {
    var raw = null;
    try { raw = localStorage.getItem(SKEY); } catch (e) {}
    var d = null;
    if (raw) { try { d = JSON.parse(raw); } catch (e) { d = null; } }
    /*
     * THE REPO IS THE BASELINE, THE BROWSER IS THE OVERRIDE.
     *
     * This used to return early with nothing saved, which meant a fresh
     * browser -- or a cleared one, or anybody else opening the page --
     * got an empty board and no rails, while the room he had actually
     * built existed only in one Chrome profile. The design is in
     * pinball-seraphim-room.js now and this falls back to it.
     *
     * Which also fixes "start over": the wipe button removes the key
     * and reloads, so it lands HERE, and starting over now means back
     * to the committed room rather than back to nothing.
     */
    if (!d || d.v !== 1) d = window.SX_ROOM || null;
    if (!d) return;

    CTRLS.forEach(function (id) {
      if (!d.n || d.n[id] === undefined) return;
      var v = d.n[id];
      /*
       * hhs CHANGED MEANING, so an old value cannot be restored as a new
       * one. It used to be a fraction of the sprite width setting a
       * RADIUS (0.10-0.60); it is now a scale on the traced outline
       * (0.60-1.40). A stored 0.49 would clamp to 0.60 and silently
       * shrink the head's hit area by 40%, which is the same class of
       * bug the outline was added to fix.
       */
      if (id === 'hhs' && parseFloat(v) < 0.60) v = '1.00';
      document.getElementById(id).value = v;
    });
    SELS.forEach(function (id) {
      if (d.s && d.s[id] !== undefined) document.getElementById(id).value = d.s[id];
    });
    CHKS.forEach(function (id) {
      if (d.c && d.c[id] !== undefined) document.getElementById(id).checked = !!d.c[id];
    });
    /* The geometry has to be rebuilt from the restored numbers, not left
       at whatever the markup defaulted to. */
    buildBats(); buildRings();
    if (d.spawn && d.spawn.length === 2) spawnPt = d.spawn;
    (d.rails || []).forEach(function (pts) {
      if (!pts || pts.length < 2) return;
      rails.push({ pts: pts, body: railBody(pts) });
    });
    railCount();

    /* And the art, which lives in the other store. */
    ['bg','h1','h2','ro','ri'].forEach(function (k) {
      idbGet(k, function (blob) {
        if (!blob) return;
        var img = new Image();
        img.onload = function () { ART[k] = img; };
        img.src = URL.createObjectURL(blob);
      });
    });
  }

  /*
   * BACK TO DEFAULTS WITHOUT LOSING THE WORK.
   *
   * "Reset everything" throws away the art and the rails, which is far
   * too blunt when the only thing wrong is that a session restored a
   * direction you were experimenting with. The markup IS the record of
   * what the defaults are -- the selects carry `selected` and the ranges
   * carry `value` -- so they are read back off the DOM rather than
   * duplicated into a table that would then have two truths to keep in
   * step.
   */
  document.getElementById('sx-defaults').addEventListener('click', function () {
    CTRLS.forEach(function (id) {
      var el = document.getElementById(id);
      el.value = el.getAttribute('value');
    });
    SELS.forEach(function (id) {
      var el = document.getElementById(id);
      var d = el.querySelector('option[selected]');
      if (d) el.value = d.value;
    });
    CHKS.forEach(function (id) {
      var el = document.getElementById(id);
      el.checked = el.hasAttribute('checked');
    });
    buildBats(); buildRings();
    CTRLS.concat(SELS).forEach(function (id) {
      document.getElementById(id).dispatchEvent(new Event('input', { bubbles: true }));
    });
    saveSoon();
    tell = 'Controls back to defaults - outer clockwise, inner counter. Art and rails kept.';
  });

  /*
   * HAND THE PLATES BACK.
   *
   * Reads each blob straight out of IndexedDB -- the original file, not a
   * canvas re-encode, so what lands on the server is what was picked --
   * and posts them one at a time so a failure names the plate it was on
   * rather than the batch.
   */
  document.getElementById('sx-push').addEventListener('click', function () {
    var btn = this, say = document.getElementById('sx-push-say');
    var keys = ['bg', 'h1', 'h2', 'ro', 'ri'];
    var names = { bg: 'background', h1: 'head', h2: 'open head',
                  ro: 'outer ring', ri: 'inner ring' };
    btn.disabled = true;
    say.textContent = 'Reading...';
    var done = [], missing = [], failed = [];

    function next(i) {
      if (i >= keys.length) {
        btn.disabled = false;
        var out = [];
        if (done.length)    out.push('Sent: ' + done.join(', ') + '.');
        if (missing.length) out.push('Not loaded here: ' + missing.join(', ') + '.');
        if (failed.length)  out.push('Failed: ' + failed.join(', ') + '.');
        say.textContent = out.join(' ') || 'Nothing to send.';
        return;
      }
      var k = keys[i];
      idbGet(k, function (blob) {
        if (!blob) { missing.push(names[k]); return next(i + 1); }
        say.textContent = 'Sending ' + names[k] + '...';
        var fd = new FormData();
        fd.append('key', k);
        fd.append('file', blob, k + '.png');
        fetch('ajax/seraphim-art-push.php', {
          method: 'POST', credentials: 'same-origin', body: fd
        }).then(function (r) { return r.json(); }).then(function (d) {
          if (d && d.ok) done.push(names[k] + ' (' + d.w + 'x' + d.h + ')');
          else failed.push(names[k] + ' - ' + ((d && d.why) || 'no answer'));
          next(i + 1);
        }).catch(function (e) {
          failed.push(names[k] + ' - ' + e);
          next(i + 1);
        });
      });
    }
    next(0);
  });

  document.getElementById('sx-wipe').addEventListener('click', function () {
    if (!confirm('Clear every setting, every rail and all the loaded art, and start over?')) return;
    try {
      localStorage.removeItem(SKEY);
      Object.keys(localStorage).forEach(function (k) {
        if (k.indexOf('sx-open-') === 0) localStorage.removeItem(k);
      });
    } catch (e) {}
    idbClear();
    /* A beat, so the clear is in flight before the page goes. */
    setTimeout(function () { location.reload(); }, 150);
  });

  build();
  restore();
  /* Anything that can change a setting also saves it. */
  CTRLS.concat(SELS).forEach(function (id) {
    document.getElementById(id).addEventListener('input', saveSoon);
    document.getElementById(id).addEventListener('change', saveSoon);
  });
  CHKS.forEach(function (id) { document.getElementById(id).addEventListener('change', saveSoon); });

  /*
   * AND THE READOUTS CATCH UP WITH THE RESTORED VALUES.
   *
   * restore() writes .value straight onto the inputs, which moves the
   * slider and changes nothing else -- so every <output> beside one kept
   * showing the number in the markup. The page said OUTER RADIUS 1.20
   * over a slider set to 0.97 for as long as this room has existed, and
   * the readout is the half anybody actually reads.
   *
   * After the listeners, not inside restore(), because this IS the
   * listener firing -- doing it earlier would reach nothing.
   */
  CTRLS.concat(SELS).forEach(function (id) {
    document.getElementById(id).dispatchEvent(new Event('input', { bubbles: true }));
  });

  var last = 0;
  (function frame(now) {
    requestAnimationFrame(frame);
    if (!last) last = now;
    var dt = (now - last) / 1000; last = now;
    if (!(dt > 0)) return;
    if (dt > 0.05) dt = 0.05;
    /* Fixed 240Hz inside a variable frame, the same as the real loop. */
    var acc = dt;
    while (acc > 0) { var s = Math.min(1 / 240, acc); step(s); acc -= s; }
    draw();
  })(0);
}());
</script>

</html>
