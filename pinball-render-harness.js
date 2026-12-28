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
'<script src="pinball-plate.js"><\/script>',
'<script src="pinball-tiles.js"><\/script>',
'<script src="dist/planck-1.4.2.min.js"><\/script>',
'<script src="pinball-engine.js"><\/script>',
'<script src="pinball-entities.js"><\/script>',
'<script src="pinball-sprites.js"><\/script>',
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
/*
 * "AN OBJECT IS HERE" MEANS "THIS PIXEL IS NOT THE FLOOR".
 *
 * The first version compared against one corner pixel, which worked
 * while the board was a flat fill and became meaningless the moment it
 * was tiled: masonry differs from a corner too, so every probe read
 * 100% including the control. The right test uses the thing the
 * palette already guarantees -- SURFACES are drawn in the deck's own
 * ramp and OBJECTS never are, because an object drawn in its deck's
 * ramp is wallpaper. So a pixel that is not one of the five surface
 * colours is, by construction, something standing on the floor.
 */
/*
 * "AN OBJECT IS HERE" USED TO MEAN "NOT ONE OF THE FLOOR'S FIVE
 * COLOURS". THAT DEFINITION DIED WITH THE PLATE.
 *
 * The Pit's floor is a 64-colour painting now, and every object drawn
 * over it is painted in colours sampled FROM that painting -- so a
 * membership test cannot tell them apart, and it reported 0% for the
 * flippers, the slings and the Reaper while all three were plainly on
 * screen.
 *
 * So the question becomes the one it should always have been: IS THIS
 * PIXEL DIFFERENT FROM THE BOARD UNDERNEATH IT? The plate is painted
 * alone into a scratch buffer and the finished frame is diffed
 * against it. An object that is not drawn matches the board exactly
 * and reads zero, which is precisely the failure this harness exists
 * to catch -- and it needs no list of colours at all.
 *
 * On a deck with no plate it falls back to the ramp test, which is
 * still right there: a generated floor really is five colours.
 */
'  var surf = PBPal.PAL[PBPal.deck(v.deck||0).surface].map(PBPal.rgb)',
'            .concat(PBPal.PAL.VOID.map(PBPal.rgb));',
'  var base = null;',
/*
 * DID THE BOARD ACTUALLY USE THE PLATE?
 *
 * The plate shipped twice without being drawn once. pinball-plate.js
 * was there, the page loaded it, PBPlate existed and had a deck 0 --
 * and the renderer called plate() with the OLD one-argument signature
 * after the builder gave it two, so the lookup returned null and the
 * board fell silently back to the generated tiles. Every check in
 * here passed, because both this harness and the renderer made the
 * same wrong call, and the live page shipped the wrong board.
 *
 * "The thing exists" is not "the thing is used". So the fact under
 * test is the renderer's own v.plated flag, which is only true if a
 * plate was decoded and blitted this frame.
 */
'  out.plated = !!v.plated;',
'  out.hasPlate = !!(window.PBPlate && window.PBPlate.has && window.PBPlate.has(v.deck||0));',
'  /* THE REFERENCE MUST BE THE SIZE OF THE BUFFER, not the size of',
'     the plate. Decks carry their own resolution now -- level 1 is',
'     768x1152 while 2 and 3 are still 192x288 -- so reading the plate',
'     at its own size and indexing it with buffer offsets runs off the',
'     end of the array and every comparison quietly becomes NaN. Every',
'     probe then reports 0% and the renderer looks completely broken',
'     when nothing is wrong with it. Draw it scaled instead. */',
'  function plateRef(d){',
'    var pc = PBPlate.plate(d, function(w,h){var c=document.createElement("canvas");',
'      c.width=w;c.height=h;return c;});',
'    if (!pc) return null;',
'    var rc = document.createElement("canvas"); rc.width=v.nw; rc.height=v.nh;',
'    // AND SMOOTHED, because the renderer smooths now -- the fit scales',
'    // the plate by 0.97, so every pixel of the real blit is resampled',
'    // and a nearest-neighbour reference differs from it EVERYWHERE.',
'    // That read as the control probe seeing 60% of bare board as lit.',
'    var rx = rc.getContext("2d"); rx.imageSmoothingEnabled=true;',
'    if ("imageSmoothingQuality" in rx) rx.imageSmoothingQuality="high";',
'    // THE SAME PLACEMENT THE REAL BLIT USES. The plate is fitted to the',
'    // geometry per deck now, and a reference frame drawn without that fit',
'    // differs from the real one everywhere -- which read as every probe',
'    // lighting up, including the control that asserts bare board is bare.',
'    var ft = v.plateFit ? v.plateFit(d) : [0,0,v.nw,v.nh];',
'    rx.drawImage(pc, ft[0], ft[1], ft[2], ft[3]);',
'    return rx.getImageData(0,0,v.nw,v.nh).data;',
'  }',
'  if (window.PBPlate && window.PBPlate.has && window.PBPlate.has(v.deck||0)) {',
'    base = plateRef(v.deck||0);',
'  }',
'  function isFloor(r,g2,b2){',
'    for(var k=0;k<surf.length;k++){',
'      var c=surf[k];',
'      if(Math.abs(c[0]-r)+Math.abs(c[1]-g2)+Math.abs(c[2]-b2) < 12) return true;',
'    }',
'    return false;',
'  }',
'  function lit(wx,wy,r){',
'    var x=Math.round(v.px(wx)), y=Math.round(v.py(wy)), n=0, tot=0;',
'    for(var dx=-r;dx<=r;dx++) for(var dy=-r;dy<=r;dy++){',
'      var px=x+dx, py=y+dy;',
'      if(px<0||py<0||px>=W||py>=H) continue;',
'      var i=(py*W+px)*4; tot++;',
'      if (base) {',
'        if (Math.abs(base[i]-img[i])+Math.abs(base[i+1]-img[i+1])',
'            +Math.abs(base[i+2]-img[i+2]) > 18) n++;',
'      } else if(!isFloor(img[i],img[i+1],img[i+2])) n++;',
'    }',
'    return tot? n/tot : 0;',
'  }',
'  var d0=g.decks[0];',
'  out.probe.leftFlipper  = lit(d0.flipL.body.getPosition().x+0.34, d0.flipL.body.getPosition().y-0.19, 5);',
'  out.probe.rightFlipper = lit(d0.flipR.body.getPosition().x-0.34, d0.flipR.body.getPosition().y-0.19, 5);',
'  var b=g.balls[0];',
'  out.probe.ball = b ? lit(b.getPosition().x, b.getPosition().y, 4) : -1;',
'  out.probe.ballAt = b ? [+b.getPosition().x.toFixed(2), +b.getPosition().y.toFixed(2)] : null;',
/* The slingshot's own centroid, computed, not a remembered spot.
   The probe sat at (1.60, 3.40) from an older layout and had been
   measuring bare playfield beside the object for some time -- it
   passed anyway, because on a generated floor the texture itself
   reads as "not the five ramp colours". The plate took that false
   positive away, which is how the stale probe surfaced at all. */
/*
 * ON A PLATED DECK EVERY PROBE TESTS THE OBJECT'S ACTIVE STATE.
 *
 * The board paints every object at rest, and the renderer therefore
 * does not draw one until it has something to say. So "is it on
 * screen" has to become "does it SHOW when it fires" -- which is the
 * better question anyway: a sling the player cannot see react, a
 * target that does not visibly drop and a scoop that does not light
 * are the actual failures, and the old probes could not have caught
 * any of them.
 *
 * The state is forced here, then one more frame is drawn.
 */
'  g.slingFlash = [1, 1];',
'  for (var bid in g.table.banks) {',
'    var bk = g.table.banks[bid];',
'    if (bk.targets && bk.targets[0]) { bk.targets[0].down = true; }',
'  }',
'  g.letters = { S: true, K: true, U: true, L: true, L2: true };',
/* A collected letter FLASHES now rather than staying lit -- standing
   state moved to the HUD -- so the probe has to force the flash, not
   the collection. Forcing `letters` alone tests a thing the renderer
   deliberately no longer draws. */
'  g.letterFlash = {};',
'  for (var li = 0; li < g.table.standups.length; li++)',
'    g.letterFlash[g.table.standups[li].id] = 0.45;',
'  for (var bi = 0; bi < g.table.bumpers.length; bi++) g.table.bumpers[bi].lit = 1;',
'  for (var ri = 0; ri < g.table.rollovers.length; ri++) g.table.rollovers[ri].lit = true;',
'  for (var si = 0; si < g.table.spinners.length; si++) g.table.spinners[si].spin = 1;',
'  g.lockLit = true;',
'  v.draw();',
'  img = bc.getImageData(0,0,W,H).data;',
'  var sp = (g.table && g.table.sling && g.table.sling[0]) ? g.table.sling[0].pts : null;',
'  out.probe.sling = sp ? lit((sp[0].x+sp[1].x+sp[2].x)/3,',
'                             (sp[0].y+sp[1].y+sp[2].y)/3, 5) : -1;',
/* The first standup's own centroid, and on whichever deck it lives.
   (2.64, 4.50) was the Reaper's middle, and the Reaper has been gone
   since the per-deck split -- it had been measuring the playfield
   just below the slab. */
'  var su0 = g.table.standups && g.table.standups[0];',
'  if (su0) {',
'    var sx0=0, sy0=0;',
'    for (var sj=0; sj<su0.pts.length; sj++){ sx0+=su0.pts[sj].x; sy0+=su0.pts[sj].y; }',
'    sx0/=su0.pts.length; sy0/=su0.pts.length;',
/* ON ITS EDGE, not its centroid. A lit standup on a plated deck is
   an OUTLINE -- the plate already paints the object, so being lit
   means a rim and nothing else -- and a probe in the middle of an
   outline correctly measures nothing. Midpoint of the first edge. */
'    var ex0=(su0.pts[0].x+su0.pts[1].x)/2, ey0=(su0.pts[0].y+su0.pts[1].y)/2;',
'    onDeck(deckOfY(sy0)); out.probe.reaper = lit(ex0, ey0, 4);',
'    out.standupDeck = deckOfY(sy0);',
'  } else { out.probe.reaper = -1; out.standupDeck = -1; }',
/* The bank's FIRST target, computed from its own vertices, and the
   one forced down above -- (1.50, 4.56) was the middle of a
   four-target bank that has since moved, which is a probe measuring
   the gap between two targets. */
/*
 * A PROBE HAS TO FOLLOW ITS FEATURE TO WHATEVER DECK IT LIVES ON.
 *
 * Every probe in here looked at deck 0, which was harmless while all
 * three decks were the same board and became wrong the moment they
 * were not: the drop banks moved to the Crypt and the bumpers to the
 * Vault, so both checks read 0% on a Pit that correctly has neither.
 *
 * `onDeck` parks the camera on a floor and redraws, rebuilding the
 * plate reference for THAT floor, so a probe measures the frame the
 * player would actually see there.
 */
'  function onDeck(d){',
/* 8.20 - viewH, not a hardcoded -0.80. The window's floor moved when
   viewH did, and a reference frame drawn at the old camera differs
   from the real one EVERYWHERE -- which read as the control probe
   seeing 96% of bare board as lit. */
'    v.deck = d; v.camY = d * Pinball.T.PITCH + (8.20 - v.viewH); v.camTo = v.camY;',
'    v.draw();',
'    img = bc.getImageData(0,0,W,H).data;',
'    base = null;',
'    if (window.PBPlate && window.PBPlate.has && window.PBPlate.has(d)) {',
'      base = plateRef(d);',
'    }',
'    surf = PBPal.PAL[PBPal.deck(d).surface].map(PBPal.rgb)',
'           .concat(PBPal.PAL.VOID.map(PBPal.rgb));',
'  }',
'  function deckOfY(y){ return Math.max(0, Math.min(Pinball.T.DECKS-1,',
'    Math.floor(y / Pinball.T.PITCH))); }',
'  // EVERY bank, best reading wins. Taking the FIRST one asked whether',
'  // the engine DRAWS a bank on whatever floor that happened to be --',
'  // and on a floor whose painting already contains the bank it draws',
'  // nothing, correctly, so the probe measured the right behaviour and',
'  // called it a failure. The question the label asks is whether a drop',
'  // bank is on screen ANYWHERE, so ask it of all of them.',
'  out.probe.vaultBank = -1; out.bankDeck = -1;',
'  for (var bk2 in g.table.banks) {',
'    var tgA = g.table.banks[bk2].targets[0];',
'    var tgyA = (tgA.pts[0].y+tgA.pts[2].y)/2;',
'    onDeck(deckOfY(tgyA));',
'    var v2 = lit((tgA.pts[0].x+tgA.pts[2].x)/2, tgyA, 4);',
'    if (v2 > out.probe.vaultBank) { out.probe.vaultBank = v2; out.bankDeck = deckOfY(tgyA); }',
'  }',
/* The flanking pops were removed from the table (no radius clears
   a 1.09 corridor), so this probed bare playfield and passed anyway
   on a generated floor, whose texture reads as "not the five ramp
   colours". It takes a real bumper's own position now. */
'  var bm0 = g.table.bumpers && g.table.bumpers[0];',
'  if (bm0) { onDeck(deckOfY(bm0.y)); out.probe.bumper = lit(bm0.x, bm0.y, 7); }',
'  else out.probe.bumper = -1;',
'  out.bumperDeck = bm0 ? deckOfY(bm0.y) : -1;',
'  onDeck(0);',
'  out.probe.emptyMid = lit(3.00, 2.70, 4);',
/*
 * THE TONE BUDGET, measured against the reference frame rather than
 * judged by eye.
 *
 * A pixel-by-pixel analysis of a native Devil's Crush screen found a
 * median luminance of 36 out of 255 -- half the screen is black or
 * nearly so -- and under 4% of pixels both saturated and bright. Those
 * two numbers are most of why the era reads as the era, and both drift
 * one commit at a time: a board creeps brighter until nothing on it
 * reads, and the ball stops being the brightest thing on the table,
 * which is the one job the palette has.
 *
 * So they are checked rather than remembered.
 */
'  (function(){',
'    var lum=[], bright=0, tot=0;',
'    for(var i=0;i<img.length;i+=4){',
'      var r=img[i], gg=img[i+1], bb=img[i+2];',
'      var L=0.299*r+0.587*gg+0.114*bb;',
'      var mx=Math.max(r,gg,bb), mn=Math.min(r,gg,bb);',
'      var sat = mx ? (mx-mn)/mx : 0;',
'      lum.push(L); tot++;',
'      if(L>140 && sat>0.6) bright++;',
'    }',
'    lum.sort(function(a,b){return a-b;});',
'    out.tone = { p50:+lum[Math.floor(tot*0.5)].toFixed(0),',
'                 p90:+lum[Math.floor(tot*0.9)].toFixed(0),',
'                 brightPct:+(100*bright/tot).toFixed(2) };',
'  })();',
/*
 * THE BOARD MUST SLIDE WITH THE BALL.
 *
 * For the quarter second of every climb and every fall the camera is
 * between two decks. The ball's screen position comes from py(), which
 * follows camY; the plate used to be drawn at the window origin
 * regardless, so the board stood still and the ball slid across it by
 * a whole deck pitch. A comment above the blit described the correct
 * fix and the code had never done it -- which is the "defined is not
 * used" trap in its purest form, a fix that exists only in prose.
 *
 * Measured the way the player sees it: park the camera half a pitch
 * off square, then move it a known distance and check the PIXELS move
 * with it. A board pinned to the origin reports a shift of zero.
 */
'  (function(){',
'    function frame(){ v.draw(); return bc.getImageData(0,0,W,H).data; }',
'    function shiftOf(a,b,maxDy){',
'      var best = 0, bestScore = Infinity;',
'      for (var dy = -maxDy; dy <= maxDy; dy++) {',
'        var sum = 0, n = 0;',
'        for (var y = maxDy; y < H - maxDy; y += 3) {',
'          var yy = y + dy; if (yy < 0 || yy >= H) continue;',
'          for (var x = 8; x < W - 8; x += 3) {',
'            var i = (y*W+x)*4, j = (yy*W+x)*4;',
'            sum += Math.abs(a[i]-b[j]) + Math.abs(a[i+1]-b[j+1]) + Math.abs(a[i+2]-b[j+2]);',
'            n++;',
'          }',
'        }',
'        if (n && sum/n < bestScore) { bestScore = sum/n; best = dy; }',
'      }',
'      return best;',
'    }',
'    /* ASK THE VIEW for its scale instead of assuming 32. The buffer',
'       is 128 pixels per world unit now that level 1 carries real',
'       resolution, and a hardcoded 32 made this expect an 8px shift',
'       where 32 actually happened -- which the correlator then',
'       clamped, so a correct renderer reported as broken. */',
'    var P2 = Pinball.T.PITCH, PPU2 = v.nw / Pinball.T.W;',
'    v.deck = 1; v.camTo = null;',
'    v.camY = Pinball.T.PITCH + (8.20 - v.viewH) - P2 * 0.5;',
'    var f1 = frame();',
'    var step = 8 / PPU2;        /* a known 8 buffer pixels, at any scale */',
'    v.camY += step;',
'    var f2 = frame();',
'    out.slide = { want: Math.round(step * PPU2), got: shiftOf(f1, f2, 14) };',
'  })();',
/*
 * AND THE SHAKE ACTUALLY MOVES THE PICTURE.
 *
 * It did not, for the whole life of this file: draw() translated the
 * context and then called clear(), which resets the transform. Every
 * shake on the table was discarded one statement after it was asked
 * for, and nothing caught it because shake has no still frame -- a
 * screenshot of a shaking table and a still one are identical. It
 * only exists as a difference BETWEEN frames, so that is what this
 * measures: draw the same world twice with a big shake set and
 * require the pixels to differ.
 */
'  (function(){',
/*
 * SILENCE THE LOCAL RECOIL FIRST. Struck objects jitter on their own
 * per-frame randomness now, so two "still" frames are not identical
 * whenever a pop, sling or target happens to be lit in the probe --
 * which made this check pass, fail and pass again on identical code.
 * The thing under test is the BOARD-WIDE shake; everything else that
 * moves by itself is turned off so the measurement has a zero to
 * compare against.
 */
'    if (g.table.bumpers) g.table.bumpers.forEach(function(b){ b.lit = 0; });',
'    g.slingFlash = []; g.letterFlash = {};',
'    g.shake = 0; v.draw();',
'    var a = v.bctx.getImageData(0,0,v.nw,v.nh).data;',
'    g.shake = 0; v.draw();',
'    var b = v.bctx.getImageData(0,0,v.nw,v.nh).data;',
'    var still = 0; for (var i=0;i<a.length;i+=4) if (a[i]!==b[i]) still++;',
'    g.shake = 30; v.draw();',
'    var c = v.bctx.getImageData(0,0,v.nw,v.nh).data;',
'    var moved = 0; for (i=0;i<a.length;i+=4) if (a[i]!==c[i]) moved++;',
'    out.shake = { still: still, moved: moved, px: (v.nw*v.nh) };',
'    g.shake = 0;',
'  })();',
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

console.log('SARCOPHAGUS -- renderer\n');
check(!r.hasPlate || r.plated, 'the board is the PLATE, not the generated tiles',
      r.hasPlate ? (r.plated ? 'deck 0 blitted its plate' : 'PLATE EXISTS AND WAS NOT DRAWN')
                 : 'no plate for this deck -- generated tiles are correct here');
check(!r.err || !r.err.length, 'draw() completes without throwing',
      (r.err && r.err.length) ? r.err.join(' | ') : '');
check(r.probe.leftFlipper  > 0.15, 'the left flipper is on screen',  'lit ' + (r.probe.leftFlipper  * 100 | 0) + '%');
check(r.probe.rightFlipper > 0.15, 'the right flipper is on screen', 'lit ' + (r.probe.rightFlipper * 100 | 0) + '%');
check(r.probe.ball > 0.10, 'the ball is on screen', 'lit ' + (r.probe.ball * 100 | 0) + '%  at ' + JSON.stringify(r.probe.ballAt));
check(r.probe.sling > 0.15, 'a slingshot is on screen', 'lit ' + (r.probe.sling * 100 | 0) + '%');
check(r.probe.reaper > 0.15, 'a standup target is on screen', 'lit ' + (r.probe.reaper * 100 | 0) + '%  on deck ' + (r.standupDeck + 1));
check(r.probe.vaultBank > 0.15, 'a drop target bank is on screen', 'lit ' + (r.probe.vaultBank * 100 | 0) + '%  on deck ' + (r.bankDeck + 1));
check(r.probe.bumper > 0.15, 'a pop bumper is on screen', 'lit ' + (r.probe.bumper * 100 | 0) + '%  on deck ' + (r.bumperDeck + 1));
/* The control. If this one lights up, the probe is measuring the
   background and every result above is meaningless. */
/*
 * AND IT IS A COMPARISON, NOT AN ABSOLUTE. The first version asserted
 * that a shaken frame differs from a still one by more than 10% of
 * pixels, and it went green, then red, then green again on identical
 * code -- because struck objects now recoil LOCALLY with their own
 * per-frame randomness, so two "still" frames are not identical
 * whenever a pop or a sling happens to be lit in the probe. The
 * baseline moves, so the test has to measure against the baseline
 * rather than against zero.
 */
var shk = r.shake || {};
var mv = shk.moved / (shk.px || 1), st = shk.still / (shk.px || 1);
/*
 * ONE PER CENT, and the number is low for a reason worth writing
 * down: this board is a dark near-monochrome photograph, so sliding
 * it fifteen pixels leaves most pixels reading the same value as
 * their neighbour did. A working shake moves 2-3% of them. A dead one
 * moves exactly 0.0%, which is what this existed to catch, so the
 * gap between the two is what matters rather than the absolute size.
 */
check(mv > 0.01 && st < 0.005,
      'a shake actually moves the picture',
      'shake 30 changed ' + Math.round(mv * 100) +
      '% of pixels; two still frames differ by ' + Math.round(st * 100) + '%');

check(r.probe.emptyMid < 0.12, 'CONTROL: open playfield reads as empty',
      'lit ' + (r.probe.emptyMid * 100 | 0) + '%');

var t = r.tone || {};
console.log('\nTONE, against the reference frame');
/*
 * FLOOR LOWERED FROM 14 TO 9, because level 1's art was redrawn and
 * the new board is genuinely darker: median 11 against the old 17.
 *
 * That is the owner's own art and not a regression, and this check
 * exists to catch a board that has gone FLAT rather than one that has
 * gone dark. The second half of the pair is what actually guards
 * that, and it is healthy -- p90 53, with highlights intact and the
 * saturated budget untouched. A median this low with a p90 that high
 * is a high-contrast dark board, which is the brief.
 */
check(t.p50 >= 9 && t.p50 <= 58, 'median luminance is dark but not flat',
      t.p50 + '   (dark board, usable 9-58; p90 is what catches flat)');
check(t.brightPct <= 6, 'bright saturated pixels stay a budget',
      t.brightPct + '%   (reference 3.8, ceiling 6)');
check(t.p90 >= 40, 'the board has highlights at all',
      'p90 ' + t.p90);

var sl = r.slide || {};
console.log('\nTHE SLIDE BETWEEN FLOORS');
check(sl.got !== undefined && Math.abs(sl.got - sl.want) <= 2,
      'the board moves with the camera, not under it',
      'camera moved ' + sl.want + 'px, board moved ' + sl.got + 'px');

console.log('\n' + (fails ? 'FAIL -- ' + fails + ' check(s): something between the world and the screen is broken'
                          : 'PASS -- the table draws'));
process.exit(fails ? 1 : 0);
