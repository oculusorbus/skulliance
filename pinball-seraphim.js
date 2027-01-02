/*
 * pinball-seraphim.js -- THE CHAMBER ABOVE THE VAULT.
 *
 * WHAT IT IS. Kill the Warden a second time, inside the sealed crypt,
 * and the floor does not resurrect it: the table fades up into a room
 * the player has never seen, where a face the size of the board has to
 * be broken open, stripped of two rings of talons, and shot through
 * the core. Then back to the Vault with the multiball still running.
 *
 * WHY IT IS ITS OWN FILE. The room shares nothing with a deck. No
 * shooter lane, no drop banks, no apron, no orbit; its walls are five
 * hand-traced rails, its bats sit at 2.80 instead of 1.30, and its
 * whole rule set is four counters and a hole. Building it as a fourth
 * turn of the deck loop would have meant teaching that loop to skip
 * almost everything it does.
 *
 * It is still a REGION OF THE SAME WORLD, at the same pitch, one deck
 * above the Vault. That is what makes the transition a camera move
 * rather than a world swap, which is the whole reason the multiball
 * can still be running when the player comes back.
 *
 * THE FIGHT, in the owner's own counts: "You got 4 hits to the face, 4
 * hits to the open face, 8 hits to the outer spinning wheel, 6 on the
 * inner, and then send the ball into the core hole."
 *
 * THE STAKES, and this is the part that was argued about. His first
 * instinct was no fail state at all, then: "what if we set a limit to
 * the amount of times the ball can fall... have the lives tied to the
 * amount of multiballs that were present during the warden battle.
 * That way there's still stakes but some leeway so it's not a 1 and
 * done." Right, with one correction that only showed up in the code:
 * during the sealed raid the Vault's floor is a KICKBACK, so balls
 * cannot drain, and the only way to arrive with fewer than three is to
 * kill the Warden so fast the pending balls have not fed in yet.
 * Counting survivors would hand the slowest kill three lives and the
 * fastest kill one. So it is the raid's own ball count -- three --
 * plus a fourth for lighting the Super Jackpot in that raid, which is
 * shooting well rather than slowly.
 *
 * AND EVERY VISIT STARTS THE SERAPHIM WHOLE.
 *
 * It did not, at first. Damage carried for the whole run, on the
 * reasoning that a trip ending in a drain should still count for
 * something -- and then it was played: "it was jumping past all the
 * sections. Like one hit cleared the head, one hit cleared the open
 * head, one hit was clearing the saw blades."
 *
 * Which is what carried damage HAS to do, and the owner's call on it
 * is the right one: "I feel like the balance is really good against
 * the boss with 3 lives. It's challenging and it's doable... I think
 * they need to beat him fair and square from the beginning on the one
 * chance with the 3 lives."
 *
 * So a drain costs a life and never costs progress WITHIN a visit, and
 * leaving costs all of it. The fight is twenty-two shots long and it
 * is tuned to be winnable in three balls; letting a second trip skip
 * two thirds of it does not make the boss easier, it makes him
 * shorter, and a boss you plough through is not one you beat.
 *
 * NO BALL IS EVER LOST IN HERE. Out of lives returns the player to the
 * Vault with a ball and a save. The game's own three balls are not
 * this room's to spend.
 */
(function (global) {
'use strict';

var Pinball = global.Pinball;
if (!Pinball || !global.planck) return;

var pl = global.planck, Vec2 = pl.Vec2;
var T = Pinball.T, MAT = Pinball.MAT;

/* ------------------------------------------------------------------ *
 * THE ROOM'S NUMBERS
 *
 * Every one of these was set in admin-seraphim.php against the art and
 * is carried in pinball-seraphim-room.js. They are READ rather than
 * copied, so tuning the room in that page and re-exporting is the only
 * way they ever change -- two lists of the same numbers is how the
 * rails and the hitboxes drifted apart the first time.
 * ------------------------------------------------------------------ */
function room() { return global.SX_ROOM || null; }
function num(k, d) {
  var r = room();
  var v = r && r.n ? parseFloat(r.n[k]) : NaN;
  return isFinite(v) ? v : d;
}

var SX = {
  /* Where the bats hang. Far higher up this room than a deck's,
     because the chamber has no lower half -- see the file header.
     MEASURED AGAINST THE RAILS, not chosen: see the note in
     pinball-seraphim-room.js. The room file is what actually sets it. */
  BAT_Y: 2.70,
  /*
   * THERE ARE TWO HOLES IN THIS ROOM AND THEY DO DIFFERENT JOBS.
   *
   * THE FACE'S CORE is the one the rings guard. It is painted into the
   * open-face plate, so it travels with the face wherever the face is
   * hung, and it is what the rings turn about: "the rings need to be
   * perfectly centered over the hole on the face."
   *
   * THE BIG HOLE IN THE BOARD is the way out. It is painted into the
   * room itself, up in the halo ABOVE the face -- the face sits on the
   * shoulders, below it -- and it is what the white circle marks once
   * the Seraphim is gone: "the big hole is what you need to shoot to
   * transition back to the game."
   *
   * I briefly hung the face off the big hole, which moved it off the
   * shoulders. It stays where it was put; only the exit marker was
   * ever in the wrong place.
   */

  /* The face: where it hangs and how big it is. Set in
     admin-seraphim.php against the art, read from the room file. */
  HEAD_W: 1.60,
  HEAD_X: 3.00,
  HEAD_Y: 6.12,
  /*
   * The painted core's position inside that plate, as a fraction of
   * it. Measured off h2.png rather than eyeballed: 3,874 opaque
   * near-black pixels centred at (418.3, 516.3) of 864 x 1152. Left of
   * the plate's centre and high of it, because the face has a jaw
   * under the core and a crown over it.
   */
  CORE_U: 0.4841,
  CORE_V: 0.4482,

  /*
   * The way out, in room-local units. Measured off bg.png the same
   * way: the only round near-black blob in the halo, 78 x 78 pixels at
   * 0.96 roundness, centred at u 0.4964 v 0.2503 of 832 x 1248 and
   * stable at every threshold from 6 to 14. The plate fills the room's
   * window, so u and v are simply fractions of 6.00 by 9.00.
   *
   * EXIT_R is that hole's own 39px radius. The shot is measured
   * against the painted hole rather than a number picked to feel
   * right: the target IS the hole in the picture.
   */
  EXIT_X: 2.978,
  EXIT_Y: 6.747,
  EXIT_R: 0.281,

  /* The counters, in the owner's words. */
  FACE_HITS: 4,
  OPEN_HITS: 4,
  /*
   * FIVE AND FOUR, down from eight and six.
   *
   * "There's a lot of saw blades on the serif. It seems like it keeps
   * getting smaller and smaller and smaller till you can't hardly see
   * it... it's more exhausting to defeat the serif because you're
   * trying to hit the same exact spot in the middle multiple times."
   *
   * Fourteen shots into the same small circle was the longest stretch
   * of one idea on this table, and the ring shrinking by an eighth
   * each time meant the last four were aimed at something barely
   * there. Nine shots, and each one takes a fifth or a quarter of the
   * ring with it -- the same fight, with progress you can see from one
   * hit to the next.
   *
   * It is also what balances the two bosses. The Sarcophagus is
   * eighteen shots now against her fifteen, which is the gap it should
   * have: his is the harder room and hers is the one with three
   * different things to shoot at.
   */
  OUTER_HITS: 5,
  INNER_HITS: 4,
  /* Rings: radius, blade size and how fast they turn at full strength. */
  R_OUT: 0.97, R_IN: 0.63, BLADE: 0.15, SPIN: 3.05,
  /*
   * FOUR, plus one for a Super Jackpot lit during the raid.
   *
   * "I think the serif is actually a bit harder, so maybe we should
   * make it 4 lives for the serif as well. 3's a little bit tight." It
   * is harder: twenty-two shots to his room's thirteen, half of them
   * through rings that are turning, against her four-plus-six and a
   * pair of bumpers you can hardly miss. Three was set before any of
   * that existed to compare it with.
   */
  LIVES: 4,
  /* The hole the ball is served from, and the one it leaves through. */
  SPAWN: [1.526, 6.593],
  /* No two hits on the same thing inside this many seconds. The ball
     rests against a face for several frames at a time and without it
     one touch reads as four. */
  GAP: 0.20
};
/*
 * THE NAMES THE PLAYER SEES, AND WHY THEY ARE NOT THE FILE'S.
 *
 * This boss was called the Seraphim before the art existed. What got
 * drawn is a skull that opens into a single mechanical EYE, guarded by
 * two wheels of blades -- which is not a seraph at all. Wheels covered
 * in eyes are OPHANIM, so the angelic instinct was right and the rank
 * was wrong. He is THE OPHAN.
 *
 * And his room was announced as "the sarcophagus", which is the name of
 * the whole game: "calling the level itself sarcophagus when the game
 * is named that is a little bit ambiguous. Originally I thought that
 * was going to be the only boss, but now we have two sets of bosses."
 * The room is THE OSSUARY.
 *
 * The file names, the `sx` prefix and Pinball.SX keep the old word on
 * purpose. Renaming a hundred identifiers to match a callout is how a
 * rename turns into a bug; the player never reads an identifier.
 */
Pinball.SX = SX;

/**
 * The centre of the painted core, in world units.
 *
 * The plate is drawn HEAD_W wide and centred on (W/2, HEAD_Y), so the
 * hole's offset is its fraction of the plate scaled by that size --
 * and v flips, because the picture measures downward and the world
 * measures up.
 */
/** The painted core inside the face: what the rings guard and turn about. */
Pinball.prototype.sxCore = function () {
  var H = global.SX_HEAD;
  var asp = (H && H.w) ? (H.h / H.w) : 1.3333;
  return [SX.HEAD_X + (SX.CORE_U - 0.5) * SX.HEAD_W,
          T.ROOM_SERAPH * T.PITCH + SX.HEAD_Y + (0.5 - SX.CORE_V) * SX.HEAD_W * asp];
};

/** The big hole in the board, above the face: the way back to the Vault. */
Pinball.prototype.sxExit = function () {
  return [SX.EXIT_X, T.ROOM_SERAPH * T.PITCH + SX.EXIT_Y];
};

function cfg() {
  /* Pulled once per build rather than per frame: these cannot change
     while a game is running, and reading them through the room file
     keeps admin-seraphim.php the one place they are decided. */
  SX.BAT_Y  = num('bty', SX.BAT_Y);
  SX.HEAD_Y = num('hy',  SX.HEAD_Y);
  SX.HEAD_W = num('hs',  SX.HEAD_W);
  SX.R_OUT  = num('ro',  SX.R_OUT);
  SX.R_IN   = num('ri',  SX.R_IN);
  SX.BLADE  = num('br',  SX.BLADE);
  SX.SPIN   = num('spin', SX.SPIN);
  SX.GAP    = num('gap', SX.GAP);
  var r = room();
  if (r && r.spawn && r.spawn.length === 2) SX.SPAWN = r.spawn;
}
cfg();

/* ------------------------------------------------------------------ *
 * THE HEAD'S OUTLINE, as a hit shape.
 *
 * Traced off the plate's alpha and carried with the room. The same 45
 * points admin-seraphim.php tests against, for the same reason: "Hit
 * area isn't very accurate for the head shape", and there is no radius
 * that is right on a head with a jaw, a crown and two horns.
 * ------------------------------------------------------------------ */
function outline(cx, cy, w) {
  var H = global.SX_HEAD;
  if (!H || !H.pts || H.pts.length < 3) return null;
  var asp = H.h / H.w, out = [], i;
  for (i = 0; i < H.pts.length; i++) {
    var u = H.pts[i][0], v = H.pts[i][1];
    /* v runs down the picture and world y runs up, so it flips. */
    out.push([cx + (u - 0.5) * w, cy + (0.5 - v) * w * asp]);
  }
  return out;
}

function inPoly(poly, px, py) {
  var inside = false;
  for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
    var xi = poly[i][0], yi = poly[i][1], xj = poly[j][0], yj = poly[j][1];
    if ((yi > py) !== (yj > py)
        && px < (xj - xi) * (py - yi) / (yj - yi) + xi) inside = !inside;
  }
  return inside;
}

/* The edge the ball came in through, so it leaves along that edge's
   normal instead of straight back the way it arrived. Half of "it's
   not really reacting to the hits, it's pretty static" was every hit
   bouncing identically whatever it struck. */
function normalAt(poly, px, py, cx, cy) {
  var best = 1e9, nx = 0, ny = 1;
  for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
    var ax = poly[j][0], ay = poly[j][1], bx = poly[i][0], by = poly[i][1];
    var ex = bx - ax, ey = by - ay, L2 = ex * ex + ey * ey;
    var t = L2 > 1e-9 ? Math.max(0, Math.min(1, ((px - ax) * ex + (py - ay) * ey) / L2)) : 0;
    var dx = px - (ax + t * ex), dy = py - (ay + t * ey), d2 = dx * dx + dy * dy;
    if (d2 >= best) continue;
    best = d2;
    var L = Math.sqrt(L2) || 1, ox = ey / L, oy = -ex / L;
    if (ox * (px - cx) + oy * (py - cy) < 0) { ox = -ox; oy = -oy; }
    nx = ox; ny = oy;
  }
  return [nx, ny];
}

/* ------------------------------------------------------------------ *
 * BUILDING THE ROOM
 * ------------------------------------------------------------------ */
var Table = global.PinballTable;

Table.prototype.buildSeraphim = function () {
  cfg();
  var r = room();
  var self = this;

  /*
   * THE FIVE RAILS, exactly as they were drawn.
   *
   * "My rails aren't exact but you get the idea. You need to make them
   * clean... They should be continuous rails, not my hackjob of
   * multiples because I ran out of mouse space to draw longer." They
   * were smoothed and thinned once, in the browser, and committed; this
   * reads that result rather than cleaning them again, so the shape the
   * owner approved is the shape the ball hits.
   *
   * THE FOUR GAPS BETWEEN THEM ARE THE ROOM'S OPENINGS and are not
   * closed here.
   */
  var rails = (r && r.rails) || [];
  for (var i = 0; i < rails.length; i++) {
    var pts = rails[i];
    if (!pts || pts.length < 2) continue;
    var v = [];
    for (var j = 0; j < pts.length; j++) v.push(Vec2(pts[j][0], pts[j][1]));
    this.chain(v, MAT.wall, 'sxrail');
  }

  /*
   * AND A CEILING, which the rails do not provide. They trace the
   * chamber's sides and shoulders off the painting; nothing in the art
   * closes the very top, and a ball that leaves through it is a ball
   * in the empty world above the table with no way back.
   */
  this.chain([Vec2(0, 8.96), Vec2(T.W, 8.96)], MAT.wall, 'sxroof');
  this.chain([Vec2(0.07, 0), Vec2(0.07, 8.96)], MAT.wall, 'sxside');
  this.chain([Vec2(T.W - 0.07, 0), Vec2(T.W - 0.07, 8.96)], MAT.wall, 'sxside');

  /*
   * NO GUIDE OVER THE BAT PIVOTS, AND THE ONE I ADDED WAS THE TRAP.
   *
   * It ran from (1.80, 3.22) to (2.18, 2.98) to stop a ball perching on
   * the flipper's shoulder. Rail one already passes through that space
   * on its way down -- at x 1.80 it is at y 2.943 -- so the guide sat
   * 0.277 above it. The ball is 0.270 across.
   *
   * That is the table's own forbidden band, written down in the engine:
   * NEVER PUT A PASS-OR-BLOCK DECISION WITHIN 0.08 OF THE BALL
   * DIAMETER. Wide enough to enter, too narrow to pass, and a ball that
   * finds it is not stuck on anything -- it is wedged between two
   * things that are each doing their job. "Stuck on rail."
   *
   * So the guides are gone. The rail's own lower end already terminates
   * above the pivot, and the perch it does not cover is handled by the
   * stall watch below, which is the honest answer anyway: a ball that
   * has stopped gets shaken, and if that fails it gets taken. That is
   * what a real machine does and it cannot invent a new gap.
   */

  /*
   * AND NO SCOOP ON THE CORE.
   *
   * There was one, declared with a kick of 0, and that is what ate the
   * ball: a scoop STOPS THE BALL DEAD AND PARKS IT -- the device exists
   * to buy the game a moment off the playfield -- and one with no kick
   * never gives it back. The ball vanished into the middle of the face
   * on the first shot at the rings and the fight could not continue.
   * "Ball got stuck in the hole on the first shot of the saw blades."
   *
   * It was never needed. stepSeraphim() already tests the ball against
   * the core by distance, and only once the face is gone, which is the
   * same shot without a device that can hold anything. The hole in the
   * painting is the target; nothing has to be bolted into it.
   */
};

/* ------------------------------------------------------------------ *
 * THE FIGHT
 * ------------------------------------------------------------------ */

/* How long each beat of the transition runs. Deliberately slow: this
   is the one moment on the table that is allowed to be a cutscene, and
   "the way in which we present and then transition between the levels
   will be what sells the gravitas of this boss." */
Pinball.prototype.SX_FADE  = 1.5;   /* the table dims and the chamber rises */
Pinball.prototype.SX_OPEN  = 1.1;   /* the face cracks and splits */
Pinball.prototype.SX_BREAK = 1.4;   /* it comes apart */
/*
 * THE RINGS ARRIVE, THEY DO NOT APPEAR.
 *
 * "I'm wondering if maybe the saw blade should assemble from different
 * directions off screen... like they were being sucked in and
 * magnetized and pulled to the face, and then they begin spinning
 * violently."
 *
 * Which is the same note as the face opening, one beat later: a thing
 * that switches on has no weight. So they come from outside the room,
 * on opposite diagonals so you see two objects and not one effect,
 * slowly at first and then far too fast -- a magnet, not a delivery --
 * and they are already turning when they land.
 */
Pinball.prototype.SX_SUMMON = 1.30;
/*
 * AND THE KILL IS NOT A HANDOVER.
 *
 * "It felt a little anticlimactic transitioning back to the warden
 * stage. I think that there needs to be more shaking of the screen or
 * something dramatic to indicate that you beat the boss."
 *
 * Right, and it was the one beat with nothing on it: the ball went in
 * and the Vault was simply there again. The room now comes down first
 * -- the table stops, the shake climbs for two full seconds, a
 * shockwave goes out of the core and the whole chamber washes out --
 * and only then does it put the player back. The spectacle is the
 * receipt.
 */
Pinball.prototype.SX_WIN = 2.10;

/** Is the player in the chamber right now? */
Pinball.prototype.inSeraphim = function () { return !!(this.sx && this.sx.live); };

Pinball.prototype.startSeraphim = function () {
  if (this.sx && this.sx.live) return;
  cfg();

  /*
   * LIVES. The raid's own ball count, plus one for a Super Jackpot lit
   * during it -- see the file header for why it is not the number of
   * balls that survived.
   */
  var lives = SX.LIVES + (this.superLit ? 1 : 0);

  this.sx = {
    live: true,
    phase: 'fade',
    t: this.SX_FADE,
    lives: lives,
    livesMax: lives,
    /* WHOLE, EVERY TIME. See the file header. */
    face: 0, open: 0, outer: 0, inner: 0,
    /* Ring strength, 1 down to 0. The art scales with it, which is
       what "the last ring shrinks to the centre" is. */
    rO: 0, rI: 0,
    angO: 0, angI: 0,
    lastHit: -9, lastBlade: -9,
    shake: 0, crack: 0, debris: [],
    /*
     * Where the balls were, so the raid can be given back exactly as
     * it was found. The room borrows them; it does not spend them.
     *
     * PENDING ONES COUNT. A raid feeds its second and third balls in
     * over the next few seconds, so a kill landed quickly arrives here
     * with one ball on the table and two still owed -- and giving back
     * only what was physically there would turn the fastest kill on
     * the table into the one that ends multiball.
     */
    held: Math.min(3, this.balls.length + (this.pendingBalls || 0))
  };

  /*
   * THE RAID STOPS FEEDING. startArena() queues two more balls over the
   * next few seconds, and that queue does not know the floor it is
   * feeding has been left behind -- each one arrived in the VAULT while
   * the fight was running, which the chamber read as its own ball
   * falling out of the room and charged a life for. Lives ticking down
   * on their own, with nothing draining.
   *
   * They are not lost: `held` above already counted them, so they come
   * back on the way out.
   */
  this.pendingBalls = 0;

  /* Everything stops for the fade, the same freeze the Warden's death
     uses and for the same reason: three balls loose in a floor that is
     about to stop existing. Already frozen when the Warden's own death
     ran straight into this, which is the usual path -- freezing twice
     is harmless because the velocities are stored on the first. */
  this.freezeTable();
  this.shake = 22;
  this.events.push({ type: 'sxEnter' });
  this.talk('THE OSSUARY OPENS', 3.2);
  /* If nothing asked for it on the way here -- a jump from the admin
     key, a reload mid-fight -- ask now. It arrives a beat late and the
     figures fade in; the room opens either way. */
  if (global.PBArt) global.PBArt.need('seraphim');
  if (global.PBSeraphArt) global.PBSeraphArt.preload();
};

/** Put one ball in the chamber, out of the hole at the top left. */
Pinball.prototype.sxServe = function () {
  var x = SX.SPAWN[0], y = T.ROOM_SERAPH * T.PITCH + SX.SPAWN[1];
  /* Every other ball leaves the world: the chamber is single-ball by
     design, because the ring choreography reads as chaos with three in
     it and the lives ARE the queue. They are handed back on the way
     out. */
  while (this.balls.length) {
    var b = this.balls.pop();
    this.world.destroyBody(b);
    if (b === this.ball) this.ball = null;
  }
  if (this.sx) { this.sx.still = 0; this.sx.nudged = false; }
  /* NOTHING IS PLUNGED IN HERE. The chamber serves out of a hole, so a
     `ready` left over from the lane would arm a plunger that is two
     decks below and print PULL BACK AND RELEASE over a boss fight. */
  this.ready = false;
  this.plunger = 0;
  this.plungerHeld = false;
  var nb = this.addBall(x, y);
  /*
   * A SERVE THAT PRODUCED NOTHING IS NOT A TURN TAKEN.
   *
   * planck's createBody returns NULL while the world is locked, so
   * addBall can hand back nothing at all -- and an empty room reads as
   * a drain on the very next frame, which reads as another, and three
   * lives are gone in three frames with nothing having happened. Seen
   * once from the console. Marked here and retried by stepSeraphim
   * rather than charged for.
   */
  if (!nb) { if (this.sx) this.sx.owed = true; return; }
  if (this.sx) this.sx.owed = false;
  if (nb) {
    /*
     * IT DROPS. NOTHING PUSHES IT.
     *
     * The serve used to leave the hole at (2.2, -1.0), which is a shove
     * to the right -- and from that hole the arc lands on the middle of
     * the bats every time: "the ball is coming out of the hole and
     * angling directly towards the center of the bats. It needs to fall
     * straight down."
     *
     * He is right about more than the angle. A serve that always ends
     * in the same place is not a serve, it is a cutscene, and the whole
     * point of the ball ARRIVING rather than being placed is that what
     * it hits on the way down is the player's problem to read.
     */
    nb.setLinearVelocity(Vec2(0, 0));
    nb._played = T.ROOM_SERAPH;
    nb._deck = T.ROOM_SERAPH;
  }
  this.floor = T.ROOM_SERAPH;
  if (T.ROOM_SERAPH > this.bestFloor) this.bestFloor = T.ROOM_SERAPH;
};

/**
 * Leave, one way or the other.
 *
 * won: the core was shot. Otherwise the lives ran out, and the only
 * thing that costs is the award and the trip -- the ball comes back.
 */
/**
 * The core is shot. Stop everything and play the collapse; the return
 * itself happens when that finishes, in sxReturn().
 */
Pinball.prototype.sxFell = function () {
  var s = this.sx;
  if (!s || s.phase === 'won') return;
  s.phase = 'won';
  s.t = this.SX_WIN;
  /*
   * THE HOLE TAKES IT, DEAD CENTRE.
   *
   * "The ball doesn't lock dead center when you shoot the core. That's
   * the only thing that's anticlimactic about the ending." It was
   * frozen wherever it happened to be on the frame it crossed the
   * threshold -- which is anywhere inside a 0.28 radius, usually off
   * to one side of the hole and still visibly travelling.
   *
   * A real saucer centres what it catches, and that is the whole
   * reading of this shot: the room does not stop because the ball got
   * near the hole, it stops because the hole HAS the ball. Snapped
   * before the freeze, so the frame the collapse opens on is the one
   * with it sitting in the middle.
   */
  var ex = this.sxExit();
  for (var i = 0; i < this.balls.length; i++) {
    var b = this.balls[i];
    b.setLinearVelocity(Vec2(0, 0));
    b.setAngularVelocity(0);
    b.setPosition(Vec2(ex[0], ex[1]));
  }
  this.freezeTable();
  this.shake = 30;
  this.jolt(12);
  this.events.push({ type: 'sxWin' });
  this.talk('THE OPHAN FALLS', 3.4);
};

Pinball.prototype.endSeraphim = function (won) {
  if (!this.sx) return;
  var give = Math.max(1, this.sx.held || 1);
  /* Her door is shut unless the room is live, or an admin opened it
     for this run from the key -- see Pinball.QUEEN_LIVE. */
  var toQueen = (won && this.startQueen && !this.inQueen()
                 && (Pinball.QUEEN_LIVE || this.queenForce));
  var held = this.sx.held;
  this.sx = null;

  if (toQueen) {
    /* STRAIGHT THROUGH. The room she is in is the next one up, and the
       player arrives there having just killed what was keeping them
       out -- see the note in the win branch below. */
    /*
     * AND NOTHING HERE TOUCHES THE ENDING.
     *
     * I moved the camera into her room and destroyed his ball at the
     * end of the collapse, to stop the dead room being held on screen
     * through her fade. It cost the thing that mattered: "I don't like
     * the new animation where the ball falls out of the core hole. It
     * was perfect before." It is his ending; it goes back exactly as
     * it was, and the fade can look after itself.
     */
    this.floor = T.ROOM_SERAPH;
    var v2 = 2000000 * (1 + (this.raidLevel || 0));
    this.add(v2);
    this.bumpMult(15, 'THE OPHAN FALLS');
    this.queenOpen = true;
    this.qnHeld = held;
    this.startQueen();
    return;
  }

  this.floor = T.DECKS - 1;

  /* Back into the Vault, at the nest, with the raid as it was found. */
  while (this.balls.length) {
    var b = this.balls.pop();
    this.world.destroyBody(b);
    if (b === this.ball) this.ball = null;
  }
  for (var i = 0; i < give; i++) {
    var nb = this.addBall(T.W / 2 + (i - 1) * 0.45,
                          (T.DECKS - 1) * T.PITCH + 5.60);
    if (nb) {
      nb.setLinearVelocity(Vec2((i - 1) * 2.0, -3.0));
      nb._played = T.DECKS - 1;
      nb._deck = T.DECKS - 1;
    }
  }
  this.multiball = this.balls.length > 1;
  this.ballSave = Math.max(this.ballSave, 8);
  /* The crypt is open and the Warden will not engage until the floor
     is cleared, exactly as the raid's own end leaves it. */
  this.arena = false;
  this.pendingBalls = 0;
  this.wardenLock = true;
  this.wardenLockAt = this.clock;
  this.wardenHits = 0;

  if (won) {
    var v = 2000000 * (1 + (this.raidLevel || 0));
    this.add(v);
    this.bumpMult(15, 'THE OPHAN FALLS');
    /*
     * AND THE SERAPHIM WAS THE DOOR.
     *
     * Beating it opens the Queen's chamber for the rest of the run, so
     * the next qualifying Warden kill goes one room higher instead of
     * back to this one. The Sarcophagus is a guard, and killing a
     * guard is how you find out what it was guarding.
     *
     * A FLAG ON THE RUN, NOT A SECOND FIGHT BOLTED ON THE END. Sending
     * the player straight up would make one unbroken sequence of
     * thirty-six shots with no breath in it -- and the whole lesson of
     * tuning the Seraphim was that shorter is better. They go back to
     * the Vault, earn another raid, and the door they open is a
     * different one.
     */
    /*
     * AND IT HANDS STRAIGHT OVER. "The queen is accessed after beating
     * the seraph, not the warden."
     *
     * This set a flag and sent the player back to the Vault to earn
     * another Warden kill, on the reasoning that thirty-six unbroken
     * shots is too long. That is a scheduling argument and it loses to
     * a structural one: what is behind the Seraphim is HERS, and
     * making the player go back downstairs and fight the gatekeeper
     * again to reach it says the two rooms are unrelated. They are
     * not. The Sarcophagus guards her.
     *
     * So the core shot opens her door instead of the Vault's, and the
     * balls the chamber borrowed go with the player rather than being
     * handed back two floors down.
     */
    this.queenOpen = true;
    /* The sound and the shout already went with sxFell(); this is the
       landing, two seconds later, and it says where you are. */
    this.shake = Math.max(this.shake, 16);
    this.talk('BACK TO THE CRYPT - THE WARDEN IS WAITING', 4.0);
  } else {
    this.events.push({ type: 'sxOut' });
    /* It heals, and the player has to earn the trip again. Said out
       loud, because a boss that quietly resets is a boss the player
       thinks is bugged the second time they reach it. */
    this.talk('IT HOLDS - IT WILL BE WHOLE AGAIN', 3.4);
  }
};

/* What the room is worth, per hit. Flat and small on purpose: "The
   award payments that you're talking about is fine" but the Seraphim
   must not become a scoring surface. Measured on the live board, points
   per minute already climbs 139x with game length; another jackpot
   ladder up here would blow the top of the leaderboard apart. The boss
   pays in PROGRESS. */
var SX_PTS = { face: 25000, open: 40000, blade: 30000 };

Pinball.prototype.sxHitFace = function (ball, poly) {
  var s = this.sx, p = ball.getPosition();
  /* The FACE's centre: the normal has to point away from the shape the
     outline describes, not away from the hole in the middle of it. */
  var cx = SX.HEAD_X, cy = T.ROOM_SERAPH * T.PITCH + SX.HEAD_Y;
  var v = ball.getLinearVelocity();
  var n = normalAt(poly, p.x, p.y, cx, cy);
  var dot = v.x * n[0] + v.y * n[1];
  var rx = v.x - 2 * dot * n[0], ry = v.y - 2 * dot * n[1];
  /* A floor on the outward component: a glancing hit that leaves the
     ball crawling along the jaw re-triggers every time the debounce
     allows and reads as the face eating the ball. */
  var outw = rx * n[0] + ry * n[1];
  var kick = Math.max(0, 2.8 - outw);
  ball.setLinearVelocity(Vec2(rx * 0.82 + n[0] * kick, ry * 0.82 + n[1] * kick));

  s.shake = 1;
  this.jolt(5);

  if (s.phase === 'face') {
    s.face++;
    this.add(SX_PTS.face);
    this.events.push({ type: 'sxFace', n: s.face, of: SX.FACE_HITS });
    if (s.face >= SX.FACE_HITS) {
      s.phase = 'opening';
      s.t = this.SX_OPEN;
      s.crack = 0;
      this.shake = 16;
      this.events.push({ type: 'sxOpening' });
      this.talk('IT SPLITS', 2.4);
    } else {
      this.talk('THE FACE - ' + s.face + '/' + SX.FACE_HITS, 1.4);
    }
    return;
  }
  s.open++;
  this.add(SX_PTS.open);
  this.events.push({ type: 'sxOpen', n: s.open, of: SX.OPEN_HITS });
  if (s.open >= SX.OPEN_HITS) {
    s.phase = 'summon';
    s.t = this.SX_SUMMON;
    s.pull = 0;
    s.rO = 1; s.rI = 1;
    this.shake = 10;
    this.events.push({ type: 'sxSummon' });
    this.talk('SOMETHING IS BEING PULLED IN', 2.6);
  } else {
    this.talk('THE CORE - ' + s.open + '/' + SX.OPEN_HITS, 1.4);
  }
};

Pinball.prototype.sxHitBlade = function (ball, which) {
  var s = this.sx, p = ball.getPosition();
  /* A blade is on a ring, and the rings turn about the CORE. */
  var core = this.sxCore(), cx = core[0], cy = core[1];
  /* Off the ring, radially: a talon is a sling, and "rings ricochet
     like slings" is the one note the owner gave about how they feel. */
  var dx = p.x - cx, dy = p.y - cy, L = Math.sqrt(dx * dx + dy * dy) || 1;
  var v = ball.getLinearVelocity();
  var sp = Math.max(9, Math.sqrt(v.x * v.x + v.y * v.y));
  ball.setLinearVelocity(Vec2(dx / L * sp * 0.92, dy / L * sp * 0.92));

  this.add(SX_PTS.blade);
  this.jolt(4);
  s.shake = 0.8;

  if (which === 'outer') {
    s.outer++;
    s.rO = Math.max(0, 1 - s.outer / SX.OUTER_HITS);
    this.events.push({ type: 'sxBlade', ring: 'outer', n: s.outer, of: SX.OUTER_HITS });
    if (s.outer >= SX.OUTER_HITS) this.talk('THE OUTER RING IS GONE', 2.2);
    else this.talk('OUTER - ' + s.outer + '/' + SX.OUTER_HITS, 1.2);
    return;
  }
  s.inner++;
  s.rI = Math.max(0, 1 - s.inner / SX.INNER_HITS);
  this.events.push({ type: 'sxBlade', ring: 'inner', n: s.inner, of: SX.INNER_HITS });
  if (s.inner >= SX.INNER_HITS) {
    /* THE LAST RING SHRINKS TO THE CENTRE AND THE FACE DISINTEGRATES.
       One beat, not two: the ring vanishing INTO the core is what
       breaks the face, which is why the break timer starts here. */
    s.phase = 'breaking';
    s.t = this.SX_BREAK;
    this.freezeTable();          /* the pieces are the shot, not the ball */
    this.shake = 38;
    this.jolt(12);
    this.events.push({ type: 'sxBreak' });
    this.talk('IT COMES APART', 2.6);
  } else {
    this.talk('INNER - ' + s.inner + '/' + SX.INNER_HITS, 1.2);
  }
};

/**
 * One tick of the chamber. Called from the engine's own tick, before
 * anything else looks at the ball.
 */
Pinball.prototype.stepSeraphim = function (dt) {
  var s = this.sx;
  if (!s || !s.live) return;

  if (s.shake > 0) s.shake = Math.max(0, s.shake - dt * 4);

  /*
   * --- THE FADE RUNS FIRST, AND NOTHING ELSE RUNS DURING IT ----------
   *
   * THE BALLS ARE STILL IN THE VAULT while the table is dimming -- that
   * is the whole point of the beat, the raid frozen where it was -- and
   * every check below reads a ball two decks under the room as one that
   * has fallen out of it. So the drain fired, destroyed a Vault ball,
   * and RETURNED before the fade timer could advance; the next frame
   * destroyed the next one, and the fade never ended.
   *
   * A permanently black board with a head floating on it. "Blank screen
   * on pressing 4 now."
   */
  /*
   * THE COLLAPSE. Before the ball checks, for the same reason the fade
   * is: the table is frozen and the one ball left is about to stop
   * existing, so nothing below here has anything true to say about it.
   */
  if (s.phase === 'won') {
    s.t -= dt;
    var wk = 1 - Math.max(0, s.t) / this.SX_WIN;
    /* Climbing the whole way and hardest at the end -- the room is
       failing, not settling. */
    this.shake = Math.max(this.shake, 8 + 34 * wk * wk);
    if (s.t <= 0) this.endSeraphim(true);
    return;
  }
  /* A JUMP STRAIGHT PAST THE FADE still has to thaw and serve -- the
     admin key sets the phase, and everything the fade would have done
     is this branch's job whether or not it ran. */
  if (s.phase !== 'fade' && this.frozen && !this.balls.length) {
    this.thawTable();
    this.sxServe();
  }
  if (s.phase === 'fade') {
    s.t -= dt;
    if (s.t <= 0) {
      this.thawTable();
      this.sxServe();
      s.phase = 'face';
      this.talk('BREAK THE FACE', 2.6);
      this.events.push({ type: 'sxBegin' });
    }
    return;
  }

  /*
   * --- THE BALL IS CHECKED BEFORE THE OTHER BEATS, NOT AFTER ---------
   *
   * The opening and the breaking each hold the fight for about a
   * second and used to return before any of this ran, so a ball that
   * drained or stalled during one of them was not noticed until the
   * beat finished -- and a drain during a beat fell two decks into the
   * Vault with the boss fight still notionally running.
   */
  var y0 = T.ROOM_SERAPH * T.PITCH;
  var b = this.balls[0];

  /*
   * THE CHAMBER'S OWN DRAIN, caught HERE rather than by the engine's
   * cull. The room's floor is twenty-nine units up, so a ball that
   * gets past the bats is not draining -- it is falling into the
   * Vault, two decks below, with the boss fight still notionally
   * running. It has to be taken at the moment it leaves the room.
   */
  /*
   * A BALL WITH NO POSITION IS A HUNG FIGHT, not a lost one.
   *
   * Planck can put a body into NaN -- a bad teleport, a degenerate
   * contact -- and when it does, EVERY test in here quietly answers
   * false: it is not inside the face, not near a ring, and not below
   * the floor either, so the room never ends and the game cannot be
   * finished. Found while driving the fight from the console. The
   * drain is the honest reading: the ball is gone.
   */
  if (b && !(isFinite(b.getPosition().x) && isFinite(b.getPosition().y))) {
    this.world.destroyBody(b);
    this.balls.splice(0, 1);
    if (b === this.ball) this.ball = null;
    this.sxDrained();
    return;
  }
  if (b && b.getPosition().y < y0 - 0.30) {
    this.world.destroyBody(b);
    this.balls.splice(0, 1);
    if (b === this.ball) this.ball = null;
    this.sxDrained();
    return;
  }
  /* A serve that could not be made is retried, not charged for. */
  if (!b && s.owed) { this.sxServe(); return; }
  /* And a ball lost any other way -- the engine's cull, a seam -- is
     the same loss and must not leave the room empty and unwinnable. */
  if (!b) { this.sxDrained(); return; }

  /*
   * A BALL THAT HAS STOPPED IS A DEAD GAME, AND THIS ROOM HAS NO WAY
   * OUT OF ONE.
   *
   * "Game locked up on spinning blades." On a deck a stalled ball is
   * recoverable -- the ball search nudges it, and failing that it
   * eventually drains and the next one is served. In here neither
   * happens: nothing is below the ball to fall to, the fight cannot
   * end until the core is shot, and the player is left watching two
   * rings turn forever with nothing to press.
   *
   * So the chamber watches for it. Two seconds under a crawl and it is
   * nudged; three more and it is read as the drain it has become, which
   * costs a life and serves the next ball. A life is the right price:
   * it is what a ball that stopped being in play costs everywhere else
   * on this table.
   *
   * THIS IS THE ONLY THING BETWEEN A PERCH AND A DEAD GAME, now that
   * the pivot guides are gone -- they solved one perch by inventing a
   * wedge. A nudge cannot invent a gap, which is why it is the right
   * tool and a wall is not.
   */
  var vv = b.getLinearVelocity();
  var speed = Math.sqrt(vv.x * vv.x + vv.y * vv.y);
  if (speed < 0.45) {
    s.still = (s.still || 0) + dt;
    if (s.still > 2 && !s.nudged) {
      s.nudged = true;
      b.setLinearVelocity(Vec2((Math.random() - 0.5) * 7, -4.5));
      this.jolt(4);
      this.talk('SHAKE IT LOOSE', 1.6);
    } else if (s.still > 5) {
      this.world.destroyBody(b);
      this.balls.splice(0, 1);
      if (b === this.ball) this.ball = null;
      this.sxDrained();
      return;
    }
  } else {
    s.still = 0;
    s.nudged = false;
  }


  /* --- the beats that are not played ----------------------------- */
  if (s.phase === 'opening') {
    s.t -= dt;
    var was = s.crack || 0;
    s.crack = 1 - Math.max(0, s.t) / this.SX_OPEN;
    /*
     * THE BOARD STRAINS, THEN SNAPS.
     *
     * The shake follows the same curve the halves do: a hard tremor
     * while the face is still holding -- something trying to get out
     * -- then one spike at the moment it gives, then nothing. A flat
     * shake across the beat would say "an effect is playing"; this
     * says the face is being forced.
     */
    this.shake = Math.max(this.shake, s.crack < 0.45 ? 6 + 10 * (s.crack / 0.45) : 4);
    if (was < 0.45 && s.crack >= 0.45) {
      this.shake = 30;
      this.jolt(9);
      this.events.push({ type: 'sxSnap' });
    }
    if (s.t <= 0) { s.phase = 'open'; this.talk('THE CORE IS SHOWING', 2.2); }
    return;
  }
  if (s.phase === 'summon') {
    s.t -= dt;
    s.pull = 1 - Math.max(0, s.t) / this.SX_SUMMON;
    /*
     * ALREADY TURNING ON THE WAY IN, and turning too fast when they
     * land -- the overspeed is what makes the arrival violent rather
     * than tidy. It bleeds off over the first second of the fight.
     */
    var sp = SX.SPIN * (0.25 + 2.1 * s.pull * s.pull);
    s.angO += dt * sp;
    s.angI -= dt * sp;
    /* The pull tightens all the way to the snap. */
    this.shake = Math.max(this.shake, 3 + 9 * s.pull * s.pull);
    if (s.t <= 0) {
      s.phase = 'rings';
      s.pull = 1;
      s.spinUp = 1.9;                  /* decays in stepSeraphim's rings beat */
      this.shake = 34;
      this.jolt(10);
      this.events.push({ type: 'sxRings' });
      this.talk('THE RINGS ARE OUT - STRIP THEM', 2.8);
    }
    return;
  }
  if (s.phase === 'breaking') {
    s.t -= dt;
    /*
     * THE BOARD GOES WITH IT. The break used to set shake once and let
     * it decay inside a quarter of a second, so the rest of the beat
     * played on a still table -- the same fault the Warden's death had
     * and for the same reason. Hardest at the instant it gives, easing
     * as the pieces get further away.
     */
    var bk = 1 - Math.max(0, s.t) / this.SX_BREAK;
    this.shake = Math.max(this.shake, 34 * Math.max(0, 1 - bk * 1.1) + 4);
    if (s.t <= 0) {
      s.phase = 'core';
      this.thawTable();
      this.talk('SHOOT THE CORE', 3.0);
      this.events.push({ type: 'sxCoreLit' });
    }
    return;
  }

  /* --- the rings turn, and slow as they are stripped -------------- */
  if (s.phase === 'rings') {
    /* "If you run the fight you can see how they slow down, the code
       is already working" -- the same curve the room uses: strength
       drives speed, so a ring on its last blade is barely turning.
       The arrival's overspeed sits on top of it and bleeds away. */
    s.spinUp = Math.max(1, (s.spinUp || 1) - dt * 1.1);
    s.angO += dt * SX.SPIN * s.spinUp * (0.35 + 0.65 * s.rO);
    s.angI -= dt * SX.SPIN * s.spinUp * (0.35 + 0.65 * s.rI);
  }

  var p = b.getPosition();
  /* The FACE's centre, for the silhouette test -- the outline was
     traced against the whole plate. Hung off the hole; see cfg(). */
  var fx = SX.HEAD_X, fy = T.ROOM_SERAPH * T.PITCH + SX.HEAD_Y;
  /* And the CORE's, which is not the same point. */
  var core = this.sxCore(), cx = core[0], cy = core[1];
  var dx = p.x - cx, dy = p.y - cy;
  var dist = Math.sqrt(dx * dx + dy * dy);

  if (s.phase === 'face' || s.phase === 'open') {
    var poly = outline(fx, fy, SX.HEAD_W);
    var on = poly ? inPoly(poly, p.x, p.y) : dist < SX.HEAD_W * 0.5;
    if (on && this.clock - s.lastHit >= SX.GAP) {
      s.lastHit = this.clock;
      this.sxHitFace(b, poly || [[fx, fy]]);
    }
    return;
  }

  if (s.phase === 'rings') {
    var pad = SX.BLADE + T.BALL_R + 0.02;
    /*
     * THE CORE SPITS OUT ANYTHING THAT REACHES IT WHILE THE RINGS ARE
     * UP. "Another lockup" -- the ball came to rest dead centre, which
     * is inside both rings and therefore touching nothing: no blade to
     * hit, no floor to fall through, two rings turning around it
     * forever.
     *
     * Throwing it back out is also the only reading that makes sense
     * of the fiction. The rings are the thing PROTECTING the core; a
     * ball that gets to the middle while they are still turning has
     * not earned it, and the core is what says so.
     */
    if (dist < SX.R_IN * s.rI - pad) {
      var ex = (p.x - cx), ey = (p.y - cy);
      var eL = Math.sqrt(ex * ex + ey * ey);
      if (eL < 0.05) { ex = 0; ey = -1; eL = 1; }   /* dead centre: downward */
      b.setLinearVelocity(Vec2(ex / eL * 13, ey / eL * 13));
      this.jolt(5);
      this.talk('THE CORE THROWS IT BACK', 1.6);
      return;
    }
    if (this.clock - s.lastBlade >= SX.GAP) {
      /* Outer first: a ball at the inner ring has already crossed the
         outer one, so testing outer first cannot misread a graze. */
      if (s.rO > 0.01 && Math.abs(dist - SX.R_OUT * s.rO) < pad) {
        s.lastBlade = this.clock; this.sxHitBlade(b, 'outer');
      } else if (s.rI > 0.01 && Math.abs(dist - SX.R_IN * s.rI) < pad) {
        s.lastBlade = this.clock; this.sxHitBlade(b, 'inner');
      }
    }
    return;
  }

  if (s.phase === 'core') {
    /* THE WAY OUT IS THE BOARD'S HOLE, not the face's -- the face is
       gone by now, and the hole left in the painting is the one the
       white circle has been marking. */
    var ex = this.sxExit();
    var edx = p.x - ex[0], edy = p.y - ex[1];
    if (Math.sqrt(edx * edx + edy * edy) < SX.EXIT_R) this.sxFell();
  }
};

/**
 * A ball lost in the chamber. Costs a life and never costs progress.
 * Returns true when the room has handled it, so the engine's own drain
 * rule leaves the game's balls alone.
 */
Pinball.prototype.sxDrained = function () {
  var s = this.sx;
  if (!s || !s.live) return false;
  if (s.phase === 'fade') return true;        /* nothing is in play yet */
  /*
   * ONE LIFE PER HALF SECOND, AT MOST.
   *
   * Every way the room can lose a ball is tested once per frame, so
   * anything that leaves the room empty for more than one frame spends
   * the whole stack before the player sees a single pip go out. A
   * drain is an event, not a state; this makes it one.
   */
  if (this.clock - (s.lostAt || -9) < 0.5) return true;
  s.lostAt = this.clock;

  s.lives--;
  this.events.push({ type: 'sxLife', left: s.lives });
  if (s.lives <= 0) { this.endSeraphim(false); return true; }
  this.talk(s.lives + (s.lives === 1 ? ' BALL LEFT' : ' BALLS LEFT'), 2.8);
  this.sxServe();
  return true;
};

/**
 * THE STANDING INSTRUCTION, while the fight runs.
 *
 * Every other line the HUD can print is about a deck -- a lock, a raid
 * clock, a skull to break -- and none of them is true in here. The room
 * says what it wants and how far through it you are, because the counts
 * are the whole mechanic and a player who cannot see them is guessing.
 */
Pinball.prototype.sxGoal = function () {
  var s = this.sx;
  if (!s || !s.live) return '';
  if (s.phase === 'fade')     return 'THE OSSUARY OPENS';
  if (s.phase === 'face')     return 'BREAK THE FACE  ' + s.face + '/' + SX.FACE_HITS;
  if (s.phase === 'opening')  return 'IT SPLITS';
  if (s.phase === 'open')     return 'THE CORE  ' + s.open + '/' + SX.OPEN_HITS;
  if (s.phase === 'summon')   return 'IT IS ARMING ITSELF';
  if (s.phase === 'rings') {
    return (s.outer < SX.OUTER_HITS)
      ? 'STRIP THE OUTER RING  ' + s.outer + '/' + SX.OUTER_HITS
      : 'STRIP THE INNER RING  ' + s.inner + '/' + SX.INNER_HITS;
  }
  if (s.phase === 'breaking') return 'IT COMES APART';
  if (s.phase === 'core')     return 'SHOOT THE CORE';
  if (s.phase === 'won')      return 'THE OPHAN FALLS';
  return '';
};

/* What the HUD calls this floor. */
Pinball.SX_NAME = 'THE SARCOPHAGUS';

})(typeof window !== 'undefined' ? window : globalThis);
