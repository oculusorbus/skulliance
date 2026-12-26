/*
 * pinball-game.js -- CRYPT RAIDER: rendering, input and the loop.
 *
 * Split from pinball-engine.js on purpose. That file is the physics and
 * the table geometry and should be readable as one thing; this is
 * everything the player actually touches. The physics never reaches for
 * a canvas and the renderer never moves a body.
 *
 * =====================================================================
 * THE RENDERER DRAWS THE PHYSICS, IT DOES NOT DRAW A PICTURE OF IT.
 * =====================================================================
 * Every wall on screen is the chain the ball is really colliding with,
 * read back out of the world. That is a deliberate constraint: the
 * moment art and collision are two separate descriptions of the same
 * table, they drift, and the player is left with shots that look open
 * and play closed. Art goes UNDER this, never instead of it.
 */
'use strict';

(function (global) {

var T = global.Pinball ? global.Pinball.T : null;
if (!T) { console.error('pinball: engine did not load'); return; }

/* ------------------------------------------------------------------ *
 * PALETTE -- the platform's, so the table belongs to it.
 * ------------------------------------------------------------------ */
var C = {
  felt:    '#0a141d',
  feltHi:  '#102231',
  rail:    '#2d4a5c',
  railHi:  '#4d7d96',
  teal:    '#00c8a0',
  tealDim: 'rgba(0,200,160,.26)',
  amber:   '#f5a623',
  blood:   '#e0466b',
  bone:    '#e8eaed',
  ball:    '#dfe6ec'
};

function View(canvas, game) {
  this.cv = canvas;
  this.ctx = canvas.getContext('2d');
  this.g = game;
  this.resize();
}

/*
 * THE TABLE IS SCALED TO FIT, ONCE, AND THE BACKING STORE FOLLOWS THE
 * DEVICE. A canvas left at CSS size on a phone is a 2x blur; a canvas
 * sized at devicePixelRatio 3 is 9x the pixels for no visible gain, so
 * it is capped at 2 -- the same cap the Guardians tower view settled on.
 */
View.prototype.resize = function () {
  var cv = this.cv;
  var box = cv.getBoundingClientRect();
  var dpr = Math.min(global.devicePixelRatio || 1, 2);
  var w = Math.max(1, Math.round(box.width * dpr));
  var h = Math.max(1, Math.round(box.height * dpr));
  if (cv.width !== w || cv.height !== h) { cv.width = w; cv.height = h; }
  /* Fit the whole table, letterboxed, so no shot is ever off-screen. */
  this.s = Math.min(w / T.W, h / T.H);
  this.ox = (w - T.W * this.s) / 2;
  this.oy = (h - T.H * this.s) / 2;
};

/* World (y up) to canvas (y down). The ONE place the flip happens. */
View.prototype.px = function (x) { return this.ox + x * this.s; };
View.prototype.py = function (y) { return this.oy + (T.H - y) * this.s; };

View.prototype.clear = function () {
  var ctx = this.ctx, cv = this.cv;
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.fillStyle = '#05080c';
  ctx.fillRect(0, 0, cv.width, cv.height);

  /* The playfield itself: a soft vertical wash so the top of the table
     reads as further away. Cheap, and it stops the felt looking flat. */
  var gx = ctx.createLinearGradient(0, this.py(T.H), 0, this.py(0));
  gx.addColorStop(0, C.feltHi);
  gx.addColorStop(1, C.felt);
  ctx.fillStyle = gx;
  ctx.fillRect(this.px(0), this.py(T.H), T.W * this.s, T.H * this.s);
};

View.prototype.chainPath = function (pts) {
  var ctx = this.ctx, i;
  ctx.beginPath();
  ctx.moveTo(this.px(pts[0].x), this.py(pts[0].y));
  for (i = 1; i < pts.length; i++) ctx.lineTo(this.px(pts[i].x), this.py(pts[i].y));
};

View.prototype.drawTable = function () {
  var ctx = this.ctx, t = this.g.table, i;
  /* Rails, drawn twice: a wide dark base and a thin bright crown, which
     is what reads as a metal guide rather than a drawn line. */
  for (i = 0; i < t.statics.length; i++) {
    var st = t.statics[i];
    ctx.lineCap = 'round'; ctx.lineJoin = 'round';
    this.chainPath(st.pts);
    ctx.strokeStyle = C.rail; ctx.lineWidth = Math.max(2, this.s * 0.115);
    ctx.stroke();
    this.chainPath(st.pts);
    ctx.strokeStyle = C.railHi; ctx.lineWidth = Math.max(1, this.s * 0.045);
    ctx.stroke();
  }
  /* Slingshots: rubber, so they get the live colour. */
  for (i = 0; i < t.sling.length; i++) {
    var p = t.sling[i].pts;
    ctx.beginPath();
    ctx.moveTo(this.px(p[0].x), this.py(p[0].y));
    for (var k = 1; k < p.length; k++) ctx.lineTo(this.px(p[k].x), this.py(p[k].y));
    ctx.closePath();
    ctx.fillStyle = (this.g.slingFlash && this.g.slingFlash[i] > 0) ? C.bone : C.tealDim;
    ctx.fill();
    ctx.strokeStyle = C.teal; ctx.lineWidth = Math.max(1.5, this.s * 0.05);
    ctx.stroke();
  }
};

View.prototype.drawFlipper = function (f) {
  var ctx = this.ctx;
  var b = f.body, p = b.getPosition(), a = b.getAngle();
  var fx = b.getFixtureList();
  var verts = fx.getShape().m_vertices;
  ctx.save();
  ctx.translate(this.px(p.x), this.py(p.y));
  /* The world's y flips, so an angle flips with it. */
  ctx.rotate(-a);
  ctx.beginPath();
  for (var i = 0; i < verts.length; i++) {
    var vx = verts[i].x * this.s, vy = -verts[i].y * this.s;
    if (i === 0) ctx.moveTo(vx, vy); else ctx.lineTo(vx, vy);
  }
  ctx.closePath();
  var gx = ctx.createLinearGradient(0, -this.s * 0.12, 0, this.s * 0.12);
  gx.addColorStop(0, '#f4f7f9');
  gx.addColorStop(1, '#8fa6b4');
  ctx.fillStyle = f.held ? C.teal : gx;
  ctx.fill();
  ctx.strokeStyle = '#05080c'; ctx.lineWidth = Math.max(1, this.s * 0.022);
  ctx.stroke();
  ctx.restore();
};

View.prototype.drawBall = function (b) {
  var ctx = this.ctx;
  var p = b.getPosition();
  var x = this.px(p.x), y = this.py(p.y), r = T.BALL_R * this.s;
  /* A steel ball is a mirror: a bright highlight up-left, a dark rim,
     and a shadow offset down the table. Three cheap strokes and it
     stops looking like a white circle. */
  ctx.beginPath();
  ctx.arc(x + r * 0.22, y + r * 0.3, r, 0, Math.PI * 2);
  ctx.fillStyle = 'rgba(0,0,0,.45)';
  ctx.fill();

  var gx = ctx.createRadialGradient(x - r * 0.35, y - r * 0.4, r * 0.1, x, y, r);
  gx.addColorStop(0, '#ffffff');
  gx.addColorStop(0.45, C.ball);
  gx.addColorStop(1, '#5d6e7b');
  ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2);
  ctx.fillStyle = gx; ctx.fill();
  ctx.strokeStyle = 'rgba(0,0,0,.6)'; ctx.lineWidth = Math.max(1, r * 0.12);
  ctx.stroke();
};

View.prototype.draw = function () {
  this.resize();
  this.clear();
  this.drawTable();
  this.drawFlipper(this.g.flipL);
  this.drawFlipper(this.g.flipR);
  for (var i = 0; i < this.g.balls.length; i++) this.drawBall(this.g.balls[i]);
};

/* ------------------------------------------------------------------ *
 * INPUT
 * ------------------------------------------------------------------ *
 * FLIPPERS GO STRAIGHT TO THE PHYSICS ON keydown, not via a flag read
 * on the next frame. One frame of latency is 16ms and it is FELT -- a
 * pinball player times a flip to within a few tens of milliseconds, and
 * a table that is late is a table that feels wrong without anyone being
 * able to say why.
 */
function bindInput(game, canvas) {
  var down = {};
  function set(code, on) {
    if (down[code] === on) return;        /* ignore key repeat */
    down[code] = on;
    if (code === 'left')  game.flipL.press(on);
    if (code === 'right') game.flipR.press(on);
    if (code === 'launch') game.plungerHeld = on;
  }
  function keyCode(e) {
    var k = e.key;
    if (k === 'ArrowLeft' || k === 'a' || k === 'A' || k === 'z' || k === 'Z') return 'left';
    if (k === 'ArrowRight' || k === 'd' || k === 'D' || k === '/') return 'right';
    if (k === ' ' || k === 'ArrowDown' || k === 'Enter') return 'launch';
    return null;
  }
  global.addEventListener('keydown', function (e) {
    var c = keyCode(e); if (!c) return; e.preventDefault(); set(c, true);
  });
  global.addEventListener('keyup', function (e) {
    var c = keyCode(e); if (!c) return; e.preventDefault(); set(c, false);
  });

  /* TOUCH: the left half of the screen is the left flipper and the right
     half the right, which is how every pinball app does it and what a
     thumb expects. Multi-touch, so both flippers can be held at once. */
  function touchSide(t) {
    var box = canvas.getBoundingClientRect();
    return (t.clientX - box.left) < box.width / 2 ? 'left' : 'right';
  }
  var active = {};
  function onStart(e) {
    for (var i = 0; i < e.changedTouches.length; i++) {
      var t = e.changedTouches[i];
      active[t.identifier] = touchSide(t);
      set(active[t.identifier], true);
    }
    e.preventDefault();
  }
  function onEnd(e) {
    for (var i = 0; i < e.changedTouches.length; i++) {
      var t = e.changedTouches[i], side = active[t.identifier];
      delete active[t.identifier];
      /* Only release if no other finger is still holding that side. */
      var still = false;
      for (var k in active) if (active[k] === side) still = true;
      if (!still) set(side, false);
    }
    e.preventDefault();
  }
  canvas.addEventListener('touchstart', onStart, { passive: false });
  canvas.addEventListener('touchend', onEnd, { passive: false });
  canvas.addEventListener('touchcancel', onEnd, { passive: false });
}

/* ------------------------------------------------------------------ *
 * THE LOOP
 * ------------------------------------------------------------------ */
function run(game, view) {
  var last = 0;
  function frame(now) {
    if (!last) last = now;
    var dt = (now - last) / 1000; last = now;
    game.tick(dt);
    view.draw();
    global.requestAnimationFrame(frame);
  }
  global.requestAnimationFrame(frame);
}

global.PinballView = View;
global.pinballBindInput = bindInput;
global.pinballRun = run;

})(typeof window !== 'undefined' ? window : globalThis);
