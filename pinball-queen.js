/*
 * pinball-queen.js -- THE QUEEN AND HER COURT.
 *
 * The room above the Seraphim's, and deliberately NOT another one of
 * it. The Seraphim is one object that stands still while you take it
 * apart; every shot is at the same point and the only thing that
 * changes is a counter. That was right once. Doing it twice would make
 * the second boss a reskin, which is the exact note: "this needs to
 * take it another notch up and not rely on the same approach."
 *
 * SO THIS ONE MOVES AND SHOOTS BACK.
 *
 *   THE COURT IS THE ROOM, NOT THE FIGHT. "I think the minions need to
 *   serve primarily as the lower rails. Their thighs align with the
 *   bats. They can't be destroyed or the game has no rails. They're
 *   more props to flank the queen. The queen is the target."
 *
 *   Which is a better idea than the one it replaces and it fixes the
 *   art at the same time. The minion plates are wide and spread-limbed
 *   -- useless as a figure standing in a template that draws slender
 *   ones, and exactly right as the thing that shapes the lower
 *   playfield. Their inner edge IS the inlane guide: it bulges at the
 *   thigh where a slingshot shoulder belongs, pulls in at the knee and
 *   tapers to the ankle beside the bats. That curve is traced off
 *   their own alpha rather than drawn by hand, so the rail is the
 *   figure and cannot drift from it.
 *
 *   They are indestructible and they are never a target. Nothing
 *   about them changes except that the ball comes off them.
 *
 *   SO THE FIGHT IS HERS ALONE, and it is two verbs.
 *
 *   THE BREASTPLATE IS NOT CHIPPED, IT IS BROKEN. A soft shot rings
 *   off it however many you land -- it only gives above 13 u/s, which
 *   is where a flipper shot separates from a dribble off the rails.
 *   That is a verb this game has never asked for: not "hit it again"
 *   but "set up a real shot", and with the court as rails every shot
 *   at her comes up the middle, which is the hardest lane to hit hard.
 *
 *   THEN SHE WAKES. The plate goes, her face changes, her chest opens
 *   and she throws -- the first thing on this table that attacks the
 *   BALL rather than being in its way. Her open chest is the target
 *   and the weapons are the pressure.
 *
 *   AND THE WAY OUT IS ABOVE HER, the hole in the halo -- the same
 *   device the Seraphim's room ends on, because that one shot is
 *   already learned and making the player learn a second exit would be
 *   novelty for its own sake.
 *
 * TWELVE SHOTS AGAINST THE SERAPHIM'S TWENTY-TWO, and harder per shot:
 * three of them have to be HARD, eight are taken with weapons in the
 * air, and every one of them is up a middle lane the rails make
 * narrow. Shorter and meaner was the lesson from the last one.
 *
 * FOUR LIVES rather than three. The room can take a ball off you
 * through no fault of your aim -- that is what a bullet is for -- so
 * it owes one more than a room that cannot.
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
 * Measured off board.jpg where they could be and set by eye where they
 * could not: the board carries no figures, so where the Queen stands
 * is a decision rather than a measurement. Everything is in room-local
 * units -- the plate fills 6.00 by 9.00 -- so they read straight off
 * the painting.
 * ------------------------------------------------------------------ */
/*
 * EVERY ONE OF THESE IS READ OFF THE TEMPLATE, as fractions of the
 * board, and that is the whole correction.
 *
 * The first version placed the figures by eye in world units and the
 * result was sprites standing in an open field: "you treated the
 * figures as sprites in an open game field. The original template
 * shows you the placement and size of the figures. They need to be
 * attached appropriately to the backdrop in the same position as the
 * template."
 *
 * mockup.jpg and board.jpg are the same scene with and without the
 * court, both 832 x 1248, and the board fills the room's 6.00 x 9.00
 * window. So a figure's place in the painting is a pair of fractions
 * and nothing has to be guessed: U is its centre across, V_TOP and
 * V_BOT the top and bottom of the art, measured down from the top of
 * the board the way the picture is.
 *
 * AND EVERY SPRITE IS SIZED BY ITS HEIGHT, never by its box. The
 * figures' alpha boxes are 0.75 wide-to-tall because their claws
 * spread; the bodies inside them are a third of that. Fitting a box
 * would squash every one of them. Fitting the HEIGHT and letting the
 * width follow puts them exactly where the template draws them --
 * checked by compositing against it side by side.
 */
/*
 * THE ARRANGEMENT, OUT OF THE PANEL.
 *
 * These are not measured off the template by me any more -- they are
 * the numbers the owner arranged in admin-queen.php and read back out
 * of it, piece by piece, which is the only reason they register. Every
 * figure carries its own four: centre across the board, top, height,
 * and whether it is drawn mirrored. All fractions of the board, so
 * they survive any resolution.
 *
 * TO CHANGE THE ROOM, ARRANGE IT IN THE PANEL AND PASTE THE JSON HERE.
 * Nudging a number by hand puts the panel and the room out of step,
 * and then neither one is the authority.
 *
 * Each face and each body state has its own entry on purpose: the
 * screaming head is a different shape from the calm one, and the
 * ruined body from the whole one, so "the same place" for them is not
 * the same numbers.
 */
var QF = {
  body:       { u: 0.5000, t: 0.1320, h: 0.867, f: 0 },
  /* THE SAME FOOTPRINT, to the thousandth. The ruined body is the same
     figure in the same pose -- checked by compositing the two cutouts
     at one height, where shoulders, hips, knees and feet all land on
     the same lines -- so the swap changes what she is, never where she
     is. The numbers it used to carry were compensating for the old
     damaged plate's framing, which is gone. */
  bodyHurt:   { u: 0.5000, t: 0.1320, h: 0.867, f: 0 },
  headCalm:   { u: 0.4942, t: 0.0058, h: 0.245, f: 0 },
  headRage:   { u: 0.4763, t: 0.0174, h: 0.219, f: 0 },
  minion:     { u: 0.1897, t: 0.1812, h: 0.734, f: 0 },
  minionHead: { u: 0.2400, t: 0.0915, h: 0.198, f: 1 }
};

var QX = {
  FIG: QF,
  /* The named fractions the table itself is built from, read off the
     arrangement rather than kept beside it. */
  U_QUEEN: QF.body.u, U_MINION_L: QF.minion.u, U_MINION_R: 1 - QF.minion.u,
  V_BODY_TOP: QF.body.t, V_BODY_BOT: QF.body.t + QF.body.h,
  V_HEAD_TOP: QF.headCalm.t, V_HEAD_BOT: QF.headCalm.t + QF.headCalm.h,
  V_MIN_TOP:  QF.minion.t,  V_MIN_BOT:  QF.minion.t + QF.minion.h,

  /*
   * THE WAY OUT IS WHERE HER HEAD WAS.
   *
   * "The core hole will appear in place of the decapitated head." It
   * is her head's own centre, read off the arrangement rather than
   * picked: u 0.4942, and half her head's height below its top.
   */
  EXIT_X: 2.97, EXIT_Y: 7.85, EXIT_R: 0.30,

  /*
   * WHAT YOU CAN ACTUALLY REACH.
   *
   * The figures run the full height of the board, below the bats and
   * behind them, exactly as the painting does -- but a target under
   * the flippers is not a target. Each hit box is the part of a figure
   * that stands in the playfield, in world units, and nothing below
   * the bats is hittable however much of the art is down there.
   */
  /*
   * MEASURED OFF HER, NOT CHOSEN.
   *
   * The breastplate's box is the middle of where the plate is actually
   * painted: u 0.497 and v 0.149 to 0.415 put its centre at (2.98,
   * 6.46). And the core is the iris in her chest, which the new
   * damaged body has as a real drawn thing rather than a blank -- it
   * sits at 0.465 across and 0.185 down her cutout, which at her
   * placement is (2.79, 6.37). Not the board's centre: she is not
   * quite centred on it, and the shot should be where the hole is.
   */
  PLATE_X: 2.98, PLATE_Y: 6.46, PLATE_HALF_X: 0.80, PLATE_HALF_Y: 0.70,
  /*
   * AND THE PLATE IS TWO BUMPERS, NOT A WALL.
   *
   * "Hitting the breastplate at the beginning of the queen stage
   * typically sends the ball ricocheting straight down the middle with
   * no chance of hitting with bats, wasting most of your lives with
   * each hit." It did: the plate was one box across her chest and it
   * answered every hit with (v.x halved, straight down). A shot up the
   * middle came back down the middle, which is the one line on a
   * pinball table a flipper cannot answer.
   *
   * So the targets are the two domes he circled, measured off his own
   * mark-up of the board, and they behave like pop bumpers: a ball is
   * thrown back OUT, never down the middle, which is the whole point
   * of putting a bumper there rather than a wall.
   */
  DOMES: [[2.57, 6.55], [3.33, 6.55]],
  DOME_R: 0.30,
  DOME_KICK: 11.5,     /* a pop bumper is a kick, not a bounce */
  DOME_OUT: 0.58,      /* the least sideways it may leave, as a fraction */
  CORE_X: 2.79,  CORE_Y: 6.37,  CORE_R: 0.50,
  M_HALF_X: 0.62, M_HALF_Y: 1.45, M_HIT_Y: 5.35,
  /*
   * THE RAIL, traced off the minion's own inner edge: the right-hand
   * side of its silhouette from hip to ankle, as fractions of the
   * sprite's content box. 851 x 1150 of it, so 0.740 wide-to-tall --
   * baked here because the table is built before any art decodes and a
   * rail that waits for an image is a room with no walls in it.
   *
   * Twelve points out of thirty-eight samples, Douglas-Peucker at
   * 0.004, so it is a shape rather than a sampling.
   */
  RAIL_ASPECT: 0.740,
  RAIL: [
    [0.5358,0.4000], [0.5347,0.4150], [0.5828,0.4750], [0.6146,0.5350],
    [0.6463,0.6400], [0.6404,0.6550], [0.5253,0.7900], [0.4924,0.8500],
    [0.4853,0.8800], [0.4900,0.8950], [0.5088,0.9250], [0.5441,0.9550]
  ],

  BAT_Y: 2.70,

  /* FOUR, not three. "That feels much better. I think 3 hits may be too
     few." With the domes throwing the ball back out instead of down the
     middle, the phase got shorter as well as fairer -- three landed
     almost as fast as they were aimed. */
  PLATE_HP: 4,
  /* SIX, not eight. The heart is one of two locks now rather than the
     only one, and a fight with two locks that each take as long as the
     single lock did is a longer fight, not a deeper one. */
  CORE_HP: 6,
  /*
   * HEADS ARE TARGETS, AND THE TARGET IS THE SHAPE OF THE HEAD.
   *
   * "You can stamp the shape of the head image to make them exact."
   * So these are traced off the cutouts' own alpha -- 90 rows down each
   * side, Douglas-Peucker at 0.004 -- as fractions of the sprite's
   * content box, which is what the layout panel places. A box would
   * have put the hit an inch off the horns, which on a head that is
   * mostly horns is most of the head.
   *
   * Baked rather than traced at run time, for the reason the rail is:
   * the table is built before any art has decoded, and a target that
   * waits for an image is a target that is not there for the first
   * shot at it.
   */
  HEAD_ASPECT: 0.7496,          /* 862 x 1150 */
  HEAD_HP: 5,
  HEAD_POLY: [
    [0.4803,0.0609], [0.4014,0.0722], [0.3503,0.0939], [0.2900,0.1383],
    [0.2413,0.2052], [0.2343,0.2383], [0.2390,0.3270], [0.2320,0.3609],
    [0.2436,0.3826], [0.2506,0.4496], [0.2691,0.4826], [0.2668,0.5052],
    [0.3225,0.5826], [0.3248,0.6383], [0.3457,0.6609], [0.3527,0.7052],
    [0.3341,0.7496], [0.3109,0.7722], [0.2715,0.7939], [0.1740,0.8270],
    [0.1810,0.8383], [0.2413,0.8826], [0.3805,0.9165], [0.4223,0.9383],
    [0.5777,0.9383], [0.6218,0.9165], [0.7587,0.8826], [0.8190,0.8383],
    [0.8260,0.8270], [0.7309,0.7939], [0.6914,0.7722], [0.6659,0.7496],
    [0.6497,0.7052], [0.6543,0.6609], [0.6729,0.6383], [0.6729,0.5939],
    [0.6891,0.5609], [0.7332,0.5052], [0.7309,0.4826], [0.7517,0.4496],
    [0.7494,0.4270], [0.7726,0.3496], [0.7680,0.3165], [0.7749,0.2496],
    [0.7610,0.1939], [0.7169,0.1383], [0.6752,0.1052], [0.6032,0.0722],
    [0.5244,0.0609]
  ],
  MHEAD_ASPECT: 0.9840,         /* 923 x 938 */
  /* THREE. It went to six when they were coming off too quickly --
     "I'd like them to last longer and be an additional thing to bump
     off of during the battle" -- and then back, played: six is a lot
     of shots for a side target when the fight is her. They still kick
     the ball like the domes do, so one that is still on is a bumper. */
  MHEAD_HP: 3,
  MHEAD_POLY: [
    [0.4919,0.0160], [0.4139,0.0384], [0.3684,0.0608], [0.3055,0.1055],
    [0.2514,0.1610], [0.2080,0.2271], [0.1863,0.2825], [0.1625,0.4051],
    [0.1647,0.4499], [0.1798,0.4829], [0.1625,0.5277], [0.1885,0.5608],
    [0.1972,0.5938], [0.1993,0.6386], [0.2340,0.7047], [0.2319,0.7388],
    [0.2405,0.7495], [0.4442,0.7601], [0.4529,0.7719], [0.4702,0.8380],
    [0.4355,0.9158], [0.4377,0.9275], [0.4724,0.9275], [0.5439,0.9051],
    [0.6782,0.8166], [0.9036,0.8049], [0.8646,0.7601], [0.7974,0.7047],
    [0.7562,0.6610], [0.7194,0.6055], [0.6977,0.5277], [0.7064,0.4712],
    [0.7237,0.4382], [0.7476,0.4158], [0.7822,0.4051], [0.8191,0.3827],
    [0.8602,0.3380], [0.8732,0.3049], [0.8819,0.2495], [0.8754,0.2047],
    [0.8581,0.1610], [0.8169,0.1055], [0.7519,0.0608], [0.6912,0.0384],
    [0.5699,0.0160]
  ],
  HEAD_KICK: 9.5,
  SAG: 0.055,          /* how far a dead queen settles, as a fraction of the board */
  NUDGE_BUDGET: 4.2,   /* u/s of shove a ball can take in here, see startQueen */
  /* FOUR for the live room. It went to three while the fight was being
     tuned and the court was doing nothing; with the court throwing
     throughout and her weapons landing properly, four is what a player
     meeting this room for the first time gets. */
  LIVES: 4,

  HARD: 13.0,
  GAP: 0.22,
  SPAWN: [1.45, 6.60]
};
Pinball.QX = QX;

/*
 * NOT LIVE. One switch, and it is off.
 *
 * "Pull this level from the live game until we can sort out this mess. I
 * don't want players running into a broken level. Let's get it aligned in
 * admin with a plan for damage and battle before deploying in the game
 * again."
 *
 * The right call: the figures are not placed, the fight has been rewritten
 * twice this session and the second rewrite is untested. A player who
 * reaches a room in that state does not file a bug, they stop playing.
 *
 * WHAT THIS GATES IS THE DOOR, NOT THE ROOM. The chamber is still built
 * and the admin key still opens it, because that is where the alignment
 * work happened. It is open now: the Seraphim's core shot carries the
 * player straight into her chamber, which is the only way in.
 *
 * To close it again: set this false. Nothing else moves, and the admin
 * key keeps working either way.
 */
Pinball.QUEEN_LIVE = true;

/* ------------------------------------------------------------------ *
 * BUILDING THE ROOM
 * ------------------------------------------------------------------ */
var Table = global.PinballTable;

Table.prototype.buildQueen = function () {
  var self = this;
  /*
   * THE SERAPHIM'S RAILS, FOR NOW, AND SAID OUT LOUD.
   *
   * Both boards are the same shape -- an arched panel inside a
   * rectangular frame, 6 by 9 -- and those five runs trace that arch.
   * They are not traced off THIS painting, so they will be close
   * rather than exact, and the honest place to fix that is
   * admin-seraphim.php: draw this board's own rails there and export
   * them, the same loop the Seraphim's came through.
   *
   * Reused rather than re-guessed, because a hand-written approximation
   * of a traced shape is worse than the traced shape of a similar one.
   */
  var r = global.SX_ROOM;
  var rails = (r && r.rails) || [];
  for (var i = 0; i < rails.length; i++) {
    var pts = rails[i];
    if (!pts || pts.length < 2) continue;
    var v = [];
    for (var j = 0; j < pts.length; j++) v.push(Vec2(pts[j][0], pts[j][1]));
    this.chain(v, MAT.wall, 'qrail');
  }
  /*
   * THE ORBIT, OFF HIS OWN DRAWING.
   *
   * "The rail should follow the curve of the minions knee, thigh, and
   * behind to create the base of the orbitable rail." So the court is
   * not a pair of walls down the sides any more. It is an ISLAND: one
   * rail a side, starting flush with the back of the bat at the knee,
   * up the thigh, round the behind and the flank, over the shoulder
   * and across the top to meet its mirror above her crown.
   *
   * What that buys is a lane all the way around it -- 0.77 up each
   * side and 0.61 over the top against a 0.270 ball -- so a shot up
   * the side ORBITS: round the top, down the far side and onto the
   * other bat. Her chamber is the inside of the island, open only at
   * the bottom where the bats are, which makes the middle a shot you
   * take deliberately rather than the only place the ball can be.
   *
   * THREE GOES AT THIS STUCK A BALL, and the reason was always the
   * same. An outline is a drawing; a rail is a promise about what a
   * ball can do on it. The leg's own trace bulged in at the hip and
   * back out below it -- down-left then down-right, a 28-degree notch,
   * which is a cup, and a cup holds a ball however wide the room is.
   * So no vertex on these chains closes tighter than 165 degrees on
   * either face, which is checked rather than eyeballed, and the one
   * place a ball can come to rest is the bat.
   */
  var pivX = (T.W - T.PIV_SEP) / 2;
  var SEAL = 0.14;                 /* out from the pivot: > its 0.112 cap */
  /*
   * Knee, thigh, behind, flank, shoulder, over the arm, apex. Mirrored
   * for the far one, because the figure is.
   */
  var ISLAND = [
    [1.90, QX.BAT_Y], [1.46, 3.16], [1.08, 3.95], [0.90, 4.90],
    [0.92, 6.00], [1.08, 6.95], [1.52, 7.76], [2.20, 8.22], [3.00, 8.35]
  ];
  [1, -1].forEach(function (dir) {
    var pts = ISLAND.map(function (q) {
      return Vec2(dir > 0 ? q[0] : T.W - q[0], q[1]);
    });
    pts[0] = Vec2(dir > 0 ? pivX - SEAL : T.W - pivX + SEAL, QX.BAT_Y);
    self.chain(pts, MAT.wall, 'qleg');
  });
  /*
   * AND THE OUTLANE under it, which is what the lane drains into. Its
   * top end sits below the island's, so the mouth between them is the
   * way in; from there it leans further in at every segment and feeds
   * the middle, where the drain is. Without it a ball that comes down
   * the orbit sits in the bottom corner with nothing able to reach it.
   */
  [1, -1].forEach(function (dir) {
    var x0 = (dir > 0) ? 0.07 : T.W - 0.07;
    self.chain([
      Vec2(x0,                 2.45),
      Vec2(x0 + dir * 0.55,    1.15),
      Vec2(x0 + dir * 1.35,    0.42),
      Vec2(x0 + dir * 2.05,    0.14)
    ], MAT.wall, 'qout');
  });

  /* The box the rails do not close. */
  this.chain([Vec2(0, 8.96), Vec2(T.W, 8.96)], MAT.wall, 'qroof');
  this.chain([Vec2(0.07, 0), Vec2(0.07, 8.96)], MAT.wall, 'qside');
  this.chain([Vec2(T.W - 0.07, 0), Vec2(T.W - 0.07, 8.96)], MAT.wall, 'qside');
};

/* ------------------------------------------------------------------ *
 * THE FIGHT
 * ------------------------------------------------------------------ */
Pinball.prototype.QN_FADE    = 1.5;
Pinball.prototype.QN_SCARE   = 2.0;   /* her rematch jump scare, ahead of the fade */
Pinball.prototype.QN_WAKE    = 1.7;   /* the plate goes and she stands up */
/*
 * LONGER, AND IT ENDS SOMEWHERE. "The kill animation should imply
 * something more drawn out. It just needs to relay the kill and then
 * the player can focus on the hole shot." Two and a half seconds of
 * dying, and then a body that stays dead in the position it died in --
 * see s.sag.
 */
Pinball.prototype.QN_SHATTER = 2.5;   /* her body gives out */
Pinball.prototype.QN_WIN     = 2.1;   /* the room comes down */

Pinball.prototype.inQueen = function () { return !!(this.qn && this.qn.live); };

/** The way out, in world units. */
Pinball.prototype.qnExit = function () {
  return [QX.EXIT_X, T.ROOM_QUEEN * T.PITCH + QX.EXIT_Y];
};

/** Where a minion is right now. side is -1 (left) or 1 (right). */
/**
 * How far a struck minion is off its mark: [dx, dy] in world units.
 * Nothing when it has settled, so the renderer skips the branch on
 * the frames that are most of them.
 */
Pinball.prototype.qnKnock = function (m) {
  var k = m.knock || 0;
  if (k <= 0) return null;
  var pr = k / 0.26;
  var amp = 0.075 * pr * pr;
  var osc = Math.sin((1 - pr) * 30);
  return [Math.cos(m.knockAt || 0) * amp * osc,
          Math.sin(m.knockAt || 0) * amp * osc];
};

/**
 * Where a minion is. FIXED, and that is the point.
 *
 * "The minions shouldn't float left to right, they are fixed in place
 * but have alt poses that may or may not work."
 *
 * They were shuttling on a sine, which made them game objects sliding
 * over a painting instead of two figures standing in it. They are part
 * of the tableau: they stand exactly where the template stands them,
 * for the whole fight, and what changes is their POSE.
 *
 * Which leaves the room its difficulty somewhere honest. A moving
 * target is the cheap way to make a shot hard; a fixed one that
 * answers every hit with a weapon in the air is the expensive way, and
 * it is the one that suits a court standing guard over a throne.
 */
Pinball.prototype.qnMinionAt = function (m) {
  var y0 = T.ROOM_QUEEN * T.PITCH;
  return [m.base, y0 + QX.M_HIT_Y];
};

Pinball.prototype.startQueen = function () {
  if (this.qn && this.qn.live) return;
  var lives = QX.LIVES;
  this.qn = {
    live: true, phase: 'fade', t: this.QN_FADE, clock: 0,
    lives: lives, livesMax: lives,
    plate: 0, core: 0, bodyShake: 0, ringAt: 0,
    /* Her head, and whether it is still on. It only takes damage once
       the chest is open -- "the queen can't be decapitated until her
       chest is open. Unlike the minions who can be decapitated at any
       point." Struck before that she only gets angry. */
    head: 0, headOff: false, rage: 0, neck: 0, headFly: null, lit: 0, litSoft: 0,
    sag: 0,                           /* how far she has gone down, for good */
    /* Two of them, mirrored, out of step so they never line up. */
    /* Two of them, standing where the template stands them. */
    court: [
      { side: -1, base: QX.U_MINION_L * T.W, hp: 1, knock: 0, dead: 0,
        roused: false, head: 0, headOff: false, neck: 0, headFly: null, lit: 0 },
      { side:  1, base: QX.U_MINION_R * T.W, hp: 1, knock: 0, dead: 0,
        roused: false, head: 0, headOff: false, neck: 0, headFly: null, lit: 0 }
    ],
    lastHit: -9, lastPlate: -9, lastHead: -9, volleyAt: 0, lostAt: -9,
    courtAt: 2.2, courtWho: 0,        /* the court's own rhythm */
    shake: 0, shards: [],
    /* The raid's balls, carried through both chambers. The Seraphim
       hands its own count over when it opens her door rather than
       giving them back two floors down. */
    held: this.qnHeld || Math.min(3, this.balls.length + (this.pendingBalls || 0))
  };
  this.qnHeld = 0;
  this.pendingBalls = 0;
  /*
   * A BOSS ROOM SPENDS MORE. The per-ball nudge budget is a backstop
   * against a dense pattern adding up to a drain; at the table's 1.5 a
   * single volley of her weighted weapons would exhaust it and the
   * rest of the fight would go back to being a light show. Raised for
   * her room only, and put back when it ends.
   */
  this.nudgeBudget = QX.NUDGE_BUDGET;
  this.freezeTable();
  this.shake = 24;
  this.events.push({ type: 'qnEnter' });
  this.talk("THE CHAMBERS", 3.2);
  /* If nothing asked for it on the way here -- a jump from the admin
     key, a reload mid-fight -- ask now. It arrives a beat late and the
     figures fade in; the room opens either way. */
  if (global.PBArt) global.PBArt.need('queen');
  if (global.PBQueenArt) global.PBQueenArt.preload();
};

/** One ball, out of the hole at the top left. */
Pinball.prototype.qnServe = function () {
  if (this.qn) { this.qn.still = 0; this.qn.nudged = false; }
  var y0 = T.ROOM_QUEEN * T.PITCH;
  while (this.balls.length) {
    var b = this.balls.pop();
    this.world.destroyBody(b);
    if (b === this.ball) this.ball = null;
  }
  var nb = this.addBall(QX.SPAWN[0], y0 + QX.SPAWN[1]);
  if (!nb) { if (this.qn) this.qn.owed = true; return; }
  if (this.qn) { this.qn.owed = false; this.qn.dropping = true; }
  nb.setLinearVelocity(Vec2(0, 0));           /* it drops; nothing pushes it */
  nb._played = T.ROOM_QUEEN;
  nb._deck = T.ROOM_QUEEN;
  this.ready = false; this.plunger = 0; this.plungerHeld = false;
  this.floor = T.ROOM_QUEEN;
  if (T.ROOM_QUEEN > this.bestFloor) this.bestFloor = T.ROOM_QUEEN;
};

/*
 * THE FIGHT ENDS WHEN THE COURT IS HEADLESS. Her exit only closes the
 * room while a court member still has its head; until then she gets up
 * and the whole fight starts again with the lives that are left. Nothing
 * is refilled, so each rematch is paid for in balls.
 */
Pinball.prototype.qnCourtWhole = function () {
  var c = this.qn.court;
  for (var i = 0; i < c.length; i++) if (!c[i].headOff) return true;
  return false;
};

/* Admin: her body is down and the hole is open with both of her court
   still standing, so the next shot into the hole is the real rematch. */
Pinball.prototype.qnAdmitExit = function () {
  if (!this.inQueen()) this.startQueen();
  var s = this.qn;
  s.phase = 'exit';
  s.t = 0;
  s.plate = QX.PLATE_HP;
  s.core = QX.CORE_HP;
  s.headOff = true;
  s.sag = QX.SAG;
  for (var c = 0; c < s.court.length; c++) {
    s.court[c].dead = 0; s.court[c].hp = 1; s.court[c].headOff = false;
    s.court[c].head = 0; s.court[c].roused = true;
  }
  this.thawTable();
  this.qnServe();
  this.talk('THE WAY OUT IS ABOVE HER', 3.0);
};

Pinball.prototype.qnRise = function () {
  var s = this.qn;
  while (this.balls.length) {
    var b = this.balls.pop();
    this.world.destroyBody(b);
    if (b === this.ball) this.ball = null;
  }
  s.rematch = true;
  s.phase = 'fade';
  s.scare = this.QN_SCARE;
  s.t = this.QN_FADE + s.scare;
  s.plate = 0; s.core = 0; s.head = 0; s.headOff = false;
  s.rage = 0; s.neck = 0; s.headFly = null; s.lit = 0; s.litSoft = 0;
  s.bodyShake = 0; s.sag = 0;
  this.talk('SHE RISES', 2.4);
  this.events.push({ type: 'qnScare' });
};

Pinball.prototype.endQueen = function (won) {
  if (!this.qn) return;
  this.nudgeBudget = 0;               /* back to the table's own */
  var give = Math.max(1, this.qn.held || 1);
  this.qn = null;
  this.clearBullets && this.clearBullets(T.ROOM_QUEEN);
  this.floor = T.DECKS - 1;

  while (this.balls.length) {
    var b = this.balls.pop();
    this.world.destroyBody(b);
    if (b === this.ball) this.ball = null;
  }
  for (var i = 0; i < give; i++) {
    var nb = this.addBall(T.W / 2 + (i - 1) * 0.45, (T.DECKS - 1) * T.PITCH + 5.60);
    if (nb) {
      nb.setLinearVelocity(Vec2((i - 1) * 2.0, -3.0));
      nb._played = T.DECKS - 1;
      nb._deck = T.DECKS - 1;
    }
  }
  this.multiball = this.balls.length > 1;
  this.ballSave = Math.max(this.ballSave, 8);
  this.arena = false;
  this.pendingBalls = 0;
  this.wardenLock = true;
  this.wardenLockAt = this.clock;
  this.wardenHits = 0;

  /* Win or lose, the next Warden kill goes back down to the Ossuary. */
  this.queenOpen = false;
  if (won) {
    var v = 5000000 * (1 + (this.raidLevel || 0));
    this.add(v);
    this.bumpMult(20, 'THE QUEEN IS DEAD');
    this.shake = Math.max(this.shake, 18);
    this.talk('BACK TO THE CRYPT', 4.0);
  } else {
    this.events.push({ type: 'qnOut' });
    this.talk('THE COURT HOLDS - SHE WILL BE WHOLE AGAIN', 3.4);
  }
};

/* Flat and small, for the reason the Seraphim's are: the boss pays in
   progress, not in points. Points per minute on this table already
   climbs 139x with game length. */
/* ------------------------------------------------------------------ *
 * HEADS AS TARGETS
 *
 * A head is hit when the BALL'S CENTRE is inside the traced outline of
 * the head as it is actually drawn -- same numbers the renderer places
 * it with, so the picture and the hit test cannot disagree. That is the
 * rule the whole room is built on and the only reason any of this
 * registers.
 * ------------------------------------------------------------------ */

function inPoly(poly, px, py) {
  var inside = false;
  for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
    var xi = poly[i][0], yi = poly[i][1], xj = poly[j][0], yj = poly[j][1];
    if ((yi > py) !== (yj > py)
        && px < (xj - xi) * (py - yi) / (yj - yi) + xi) inside = !inside;
  }
  return inside;
}

/**
 * Is (wx, wy) inside the piece `key` as placed, in world units?
 *
 * `mirror` is the far copy of a two-sided piece, drawn at (1 - u) and
 * flipped the other way round -- so the outline, which was traced off
 * the cutout as drawn, has to be read flipped with it.
 */
function inHead(key, poly, aspect, mirror, wx, wy, y0) {
  var L = QF[key];
  if (!L) return false;
  var h = L.h * 9.00, w = h * aspect;
  var u = mirror ? (1 - L.u) : L.u;
  var x0 = u * T.W - w / 2;
  var top = (1 - L.t) * 9.00 + y0;
  var fx = (wx - x0) / w, fy = (top - wy) / h;
  if (fx < 0 || fx > 1 || fy < 0 || fy > 1) return false;
  var flip = mirror ? !L.f : !!L.f;
  if (flip) fx = 1 - fx;
  return inPoly(poly, fx, fy);
}

/** Where a piece's middle is in world units, for shards and shake. */
function headAt(key, mirror, y0) {
  var L = QF[key];
  var u = mirror ? (1 - L.u) : L.u;
  return [u * T.W, (1 - (L.t + L.h / 2)) * 9.00 + y0];
}

/**
 * Off a head, and never straight back down the middle -- the rule the
 * breastplate's domes taught. Softer than the domes: a head is a head,
 * not a rubber, and a shot that rattles the skull should still lose
 * some of what it arrived with.
 */
Pinball.prototype.qnKickOff = function (ball, cx, cy, speed) {
  var p = ball.getPosition();
  var ux = p.x - cx, uy = p.y - cy;
  var L = Math.sqrt(ux * ux + uy * uy) || 1;
  ux /= L; uy /= L;
  var side = (p.x < T.W / 2) ? -1 : 1;
  if (ux * side < 0.42) {
    ux = side * 0.42;
    uy = (uy < 0 ? -1 : 1) * Math.sqrt(1 - 0.42 * 0.42);
  }
  var k = Math.sqrt(ux * ux + uy * uy) || 1;
  ball.setLinearVelocity(Vec2(ux / k * speed, uy / k * speed));
};

var QN_PTS = { minion: 30000, plate: 60000, core: 80000,
               head: 45000, behead: 150000, mhead: 35000, mbehead: 120000 };

/* ------------------------------------------------------------------ *
 * THROWING
 * ------------------------------------------------------------------ */
/**
 * A minion puts a weapon in the air.
 *
 * Aimed at the ball rather than led, which is the bullet system's own
 * rule: leading is what turns a readable pattern into an unfair one.
 * The four weapons differ in SPEED AND SIZE rather than in behaviour,
 * so a glance at what is coming tells you how long you have.
 */
/*
 * AND THEY BOUNCE THE BALL. "Do the projectiles actually effect the
 * ball? Seems like they just pass through it, making them less of a
 * threat and more of just a visual distraction." And then: the ball
 * does not bounce back off the projectile, it just carries on.
 *
 * They always connected -- a bullet dies on contact -- but the push was
 * a nudge in the bullet's direction, so a head-on hit only shaved a
 * little off the ball's speed. Hers are a boss's weapons and are heavy
 * enough to reverse a ball that is coming at them: the orb is the
 * slowest thing in the room and hits like a thrown anvil, the shuriken
 * is fast and stings. `push` is that weight against a ball's.
 */
var WEAPON = [
  { speed: 5.2, r: 0.17, push: 2.2 },   /* the saw disc: big and slow */
  { speed: 8.6, r: 0.10, push: 1.5 },   /* the shuriken: fast and small */
  { speed: 6.4, r: 0.14, push: 1.9 },   /* the spiked ring */
  { speed: 4.4, r: 0.19, push: 2.8 }    /* the orb: an anvil with a grudge */
];

Pinball.prototype.qnThrow = function (x, y, kind) {
  var w = WEAPON[kind & 3];
  var b = this.nearestBall(x, y);
  if (!b) return;
  var p = b.getPosition();
  var dx = p.x - x, dy = p.y - y, d = Math.sqrt(dx * dx + dy * dy) || 1;
  this.fireBullet(x, y, dx / d * w.speed, dy / d * w.speed, w.r, kind & 3, w.push);
  this.events.push({ type: 'qnThrow', kind: kind & 3 });
};

/* ------------------------------------------------------------------ *
 * HITS
 * ------------------------------------------------------------------ */
Pinball.prototype.qnHitMinion = function (ball, m, i) {
  var s = this.qn;
  var at = this.qnMinionAt(m);
  var p = ball.getPosition();
  var v = ball.getLinearVelocity();
  /* Off the figure, away from its centre -- it is a body, not a wall. */
  var dx = p.x - at[0], dy = p.y - at[1], L = Math.sqrt(dx * dx + dy * dy) || 1;
  var sp = Math.max(9, Math.sqrt(v.x * v.x + v.y * v.y));
  ball.setLinearVelocity(Vec2(dx / L * sp * 0.86, dy / L * sp * 0.86));

  /*
   * IT ROCKS, AND IT DOES NOT DIE.
   *
   * "I think the minions need to serve primarily as the lower rails.
   * There thighs align with the bats. They can't be destroyed or the
   * game has no rails. They're more props to flank the queen. The
   * queen is the target." So a hit costs them nothing and gains the
   * player nothing but points and an answer -- the figure rocks and
   * throws, and the fight is still her.
   *
   * It rocks rather than changing pose: there are action plates and
   * they are not usable -- no heads were generated for them, and at
   * the template's height they land 2.7 times wider than the template
   * draws a minion. A struck figure that recoils says the same thing,
   * costs no art, and cannot be out of register with the first, which
   * a swapped pose with different feet always is. Damped, not
   * jittered, for the reason the Warden's is: one swing that decays
   * reads as mass being hit and settling.
   */
  m.knock = 0.26;
  m.knockAt = Math.random() * Math.PI * 2;
  this.add(QN_PTS.minion);
  /* It throws BECAUSE it was hit, which is what makes hitting one a
     decision rather than a free counter -- unless its head is off, and
     then it has nothing to aim with. */
  if (!m.headOff) this.qnThrow(at[0], at[1], (i * 2 + (s.plate || 0)) & 3);
  this.events.push({ type: 'qnMinion', hp: m.hp });
  this.talk('THE COURT ANSWERS', 1.3);
};

/**
 * Her head, struck.
 *
 * ARMOURED UNTIL THE CHEST IS OPEN. Before that a hit on the head does
 * nothing but make her look at you -- the rage face for a beat and
 * back. It is feedback, not progress, and it keeps the order of the
 * fight intact: the plate is still the first thing that has to go.
 */
/*
 * ONE RULE FOR SHAKING, FROM HERE DOWN.
 *
 * "When you initially hit the queen on the breastplate, the minions
 * shake too. I don't think the minions should shake when hitting the
 * queen and vice versa."
 *
 * Right, and the cause was not her: jolt() raises the BOARD shake,
 * which translates the whole canvas, so every hit on anything moved
 * everything. A hit on a figure now moves that figure only -- her
 * bodyShake, their knock -- and the board is shaken by room events:
 * arriving, her waking, her coming apart, and losing a ball. The room
 * moves when the room moves.
 */
Pinball.prototype.qnHitHead = function (ball, open) {
  var s = this.qn, y0 = T.ROOM_QUEEN * T.PITCH;
  var at = headAt('headCalm', false, y0);
  this.qnKickOff(ball, at[0], at[1], QX.HEAD_KICK);
  s.rage = 0.9;                       /* the brief angry face */
  /* AND THE HEAD ITSELF LIGHTS, in its own shape -- the outline is
     traced, so the glow can be the head rather than a circle near it.
     Half strength while she is still armoured, the same way a soft
     hit on a dome flares at half: the picture says whether it
     counted. */
  s.lit = 0.25;
  s.litSoft = open ? 0 : 1;
  s.bodyShake = Math.max(s.bodyShake, 0.30);

  if (!open) {
    this.events.push({ type: 'qnHeadRing' });
    this.talk('SHE LOOKS AT YOU', 1.3);
    return;
  }

  s.head++;
  this.add(QN_PTS.head);
  this.events.push({ type: 'qnHead', n: s.head, of: QX.HEAD_HP });
  if (s.head < QX.HEAD_HP) {
    this.talk('HER HEAD - ' + s.head + '/' + QX.HEAD_HP, 1.4);
    return;
  }

  /*
   * OFF, AND IT GOES SOMEWHERE.
   *
   * A counter reaching zero is not a decapitation. The head is thrown
   * clear -- tumbling, falling, fading as it goes -- the neck flashes
   * white for a beat, and the shards come with it. The sprite already
   * exists; letting it leave is most of the drama for none of the art.
   */
  s.headOff = true;
  s.neck = 0.30;
  s.headFly = { x: at[0], y: at[1], vx: (Math.random() - 0.5) * 3.4,
                vy: 5.6 + Math.random() * 1.8, rot: 0,
                spin: (Math.random() < 0.5 ? -1 : 1) * (4 + Math.random() * 3),
                t: 0, life: 1.9 };
  s.bodyShake = 0.72;
  this.add(QN_PTS.behead);
  this.qnShards(at[0], at[1], 9);
  this.events.push({ type: 'qnBehead' });
  this.talk('HER CROWN COMES OFF', 2.4);
  this.qnCheckOpen();
};

/**
 * A minion's head, struck. No gate on this one: "unlike the minions who
 * can be decapitated at any point."
 *
 * AND A HEADLESS ONE STOPS THROWING, which is what makes these worth
 * shooting. The body stays -- it is the rail, and a rail that dies is a
 * room with no walls in it -- so what the player buys with a difficult
 * shot is quiet on that side for the rest of the fight.
 */
Pinball.prototype.qnHitMinionHead = function (ball, i) {
  var s = this.qn, y0 = T.ROOM_QUEEN * T.PITCH;
  var m = s.court[i];
  var at = headAt('minionHead', i > 0, y0);
  this.qnKickOff(ball, at[0], at[1], QX.HEAD_KICK);
  m.knock = 0.26;
  m.knockAt = Math.random() * Math.PI * 2;
  m.lit = 0.25;
  m.knock = 0.30;

  m.head++;
  this.add(QN_PTS.mhead);
  this.events.push({ type: 'qnMHead', n: m.head, of: QX.MHEAD_HP });
  if (m.head < QX.MHEAD_HP) { this.talk('IT REELS', 1.2); return; }

  m.headOff = true;
  m.neck = 0.26;
  m.knock = 0.40;
  m.headFly = { x: at[0], y: at[1], vx: (i > 0 ? -1 : 1) * (1.6 + Math.random() * 2.2),
                vy: 4.4 + Math.random() * 1.6, rot: 0,
                spin: (i > 0 ? -1 : 1) * (5 + Math.random() * 3),
                t: 0, life: 1.7, mirror: i > 0 };
  this.add(QN_PTS.mbehead);
  this.qnShards(at[0], at[1], 6);
  this.events.push({ type: 'qnMBehead' });
  this.talk('THAT ONE THROWS NOTHING NOW', 2.2);
};

/**
 * Two locks, and the way out opens when both are off.
 *
 * "Decapitating and destroying the heart activates the core hole to
 * exit." So neither one finishes her on its own, and the order is the
 * player's: heart first and she fights on headless-no, crownless and
 * hollow either way, which is a better picture than a counter running
 * down.
 */
Pinball.prototype.qnCheckOpen = function () {
  var s = this.qn;
  if (!s || s.phase !== 'core') return false;
  if (!s.headOff || s.core < QX.CORE_HP) return false;
  s.phase = 'shatter';
  s.t = this.QN_SHATTER;
  this.freezeTable();
  this.shake = 40;
  this.qnShards((QX.U_QUEEN * T.W), T.ROOM_QUEEN * T.PITCH + QX.CORE_Y, 12);
  this.events.push({ type: 'qnShatter' });
  this.talk('SHE COMES APART', 3.0);
  return true;
};

Pinball.prototype.qnHitPlate = function (ball, speed, which) {
  var s = this.qn;
  var y0 = T.ROOM_QUEEN * T.PITCH;
  var p = ball.getPosition();
  var d = QX.DOMES[which || 0];
  var cx = d[0], cy = y0 + d[1];

  /*
   * THROWN BACK OUT, NEVER DOWN THE MIDDLE.
   *
   * Radially off the dome like any bumper -- but with the sideways
   * half of that direction forced out past DOME_OUT and away from the
   * centre line. Without the floor, a ball that arrives dead centre
   * leaves dead centre, and the straight-down-the-middle return is
   * exactly the drain nobody can save.
   *
   * It is a KICK, not a bounce: the speed leaving is the bumper's, not
   * whatever the ball brought. That is what makes the pair of them a
   * place a ball rattles around in rather than a surface it dies on.
   */
  var ux = p.x - cx, uy = p.y - cy;
  var L = Math.sqrt(ux * ux + uy * uy) || 1;
  ux /= L; uy /= L;
  var side = (d[0] < T.W / 2) ? -1 : 1;          /* out is away from her */
  if (ux * side < QX.DOME_OUT) {
    ux = side * QX.DOME_OUT;
    var rest = Math.sqrt(Math.max(0, 1 - QX.DOME_OUT * QX.DOME_OUT));
    uy = (uy < 0 ? -rest : rest);
  }
  var kl = Math.sqrt(ux * ux + uy * uy) || 1;
  ball.setLinearVelocity(Vec2(ux / kl * QX.DOME_KICK, uy / kl * QX.DOME_KICK));

  /*
   * AND SHE RINGS WITH IT -- body, plate and head together.
   *
   * The plate had its own shake and it looked wrong for a reason worth
   * recording: "it reveals the shift in the line art from the body
   * underneath." The plate is painted over the same chest the body
   * paints, so moving one and not the other tears the drawing apart.
   * Anything bolted to her moves when she is hit.
   */
  s.bodyShake = Math.max(s.bodyShake, 0.34);
  s.ringAt = which;

  if (speed < QX.HARD) {
    /*
     * IT RINGS. Nothing else happens, and the sound says so -- this
     * is the one place on the table where a shot can be right in aim
     * and wrong in weight.
     */
    s.ring = 0.35;
    this.events.push({ type: 'qnRing' });
    this.talk('NOT HARD ENOUGH', 1.6);
    return;
  }
  s.plate++;
  this.add(QN_PTS.plate);
  s.bodyShake = 0.46;              /* harder than a ring, still hers */
  this.qnShards(cx, cy, 3);
  this.events.push({ type: 'qnPlateHit', n: s.plate, of: QX.PLATE_HP });
  if (s.plate < QX.PLATE_HP) { this.talk('IT CRACKS', 1.8); return; }

  /* The plate is gone and she stands up. */
  s.phase = 'wake';
  s.t = this.QN_WAKE;
  this.freezeTable();
  this.shake = 34;                 /* a room beat: she stands up */
  this.qnShards(QX.PLATE_X, y0 + QX.PLATE_Y, 8);   /* the whole plate goes */
  this.events.push({ type: 'qnWake' });
  this.talk('SHE WAKES', 3.0);
};

Pinball.prototype.qnHitCore = function (ball) {
  var s = this.qn;
  var y0 = T.ROOM_QUEEN * T.PITCH;
  var p = ball.getPosition();
  var v = ball.getLinearVelocity();
  var dx = p.x - QX.CORE_X, dy = p.y - (y0 + QX.CORE_Y);
  var L = Math.sqrt(dx * dx + dy * dy) || 1;
  var sp = Math.max(10, Math.sqrt(v.x * v.x + v.y * v.y));
  ball.setLinearVelocity(Vec2(dx / L * sp * 0.88, dy / L * sp * 0.88));

  s.core++;
  this.add(QN_PTS.core);
  /*
   * AND SHE TAKES IT, VISIBLY.
   *
   * "Hitting the exposed heart doesn't shake like when hitting the
   * breastplate." It did not: the plate's shake was the plate's, and
   * once it was off there was nothing left to shake -- the better hit,
   * on the thing actually keeping her alive, read as the weaker one.
   *
   * Her whole figure takes it now, head with body, because the heart
   * is not a separate object bolted to her. A shade longer than the
   * plate's, too: armour rings and stops, a body keeps moving.
   */
  s.bodyShake = 0.42;
  this.events.push({ type: 'qnCore', n: s.core, of: QX.CORE_HP });
  if (s.core < QX.CORE_HP) {
    this.talk('SHE FEELS IT - ' + s.core + '/' + QX.CORE_HP, 1.4);
    return;
  }
  /* The heart is done. She only comes apart when the head is off too. */
  if (!this.qnCheckOpen()) {
    this.talk('THE HEART IS OUT - TAKE HER HEAD', 2.6);
    this.events.push({ type: 'qnHeartDone' });
  }
};

/** Debris, which the renderer draws and the engine owns. */
/*
 * DEBRIS THAT CANNOT BE MISTAKEN FOR THE BALL.
 *
 * "The hardest part about the game now is all the falling schrapnel. It
 * makes it hard to distinguish between the ball and all the scraps that
 * are falling everywhere."
 *
 * Measured, and he is being generous: a shard was drawn 0.34 across
 * against a BALL OF 0.27. The debris was bigger than the thing the
 * player is tracking, as bright, and up to ninety of them could be on
 * screen at once. Of course it read as a hazard -- it looked more like
 * a ball than the ball did.
 *
 * So a shard is now a fragment: a third to two thirds of the ball's
 * width, never more, dimmer than it, gone inside a second, and thirty
 * at the very most. The ball stays the biggest, brightest, longest-
 * lived round thing in the room, which is the only rule that matters
 * here.
 */
Pinball.prototype.qnShards = function (x, y, n) {
  var s = this.qn;
  if (!s) return;
  for (var i = 0; i < n; i++) {
    var a = Math.random() * Math.PI * 2;
    var sp = 1.6 + Math.random() * 4.2;
    s.shards.push({ x: x, y: y, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp,
                    rot: Math.random() * 6.28, spin: (Math.random() - 0.5) * 9,
                    t: 0, life: 0.55 + Math.random() * 0.45,
                    sz: 0.09 + Math.random() * 0.09,
                    k: (Math.random() * 6) | 0 });
  }
  /* A hard ceiling, because a room that throws debris on every hit can
     otherwise accumulate it faster than it sheds it. */
  if (s.shards.length > 30) s.shards.splice(0, s.shards.length - 30);
};

/* ------------------------------------------------------------------ *
 * THE TICK
 * ------------------------------------------------------------------ */
Pinball.prototype.stepQueen = function (dt) {
  var s = this.qn;
  if (!s || !s.live) return;
  var y0 = T.ROOM_QUEEN * T.PITCH;
  s.clock += dt;
  if (s.shake > 0) s.shake = Math.max(0, s.shake - dt * 4);
  if (s.ring > 0)  s.ring  = Math.max(0, s.ring - dt * 3);
  if (s.bodyShake > 0)  s.bodyShake  = Math.max(0, s.bodyShake - dt * 2.1);
  if (s.rage > 0)       s.rage       = Math.max(0, s.rage - dt);
  if (s.neck > 0)       s.neck       = Math.max(0, s.neck - dt * 3);
  if (s.lit > 0)        s.lit        = Math.max(0, s.lit - dt * 4);
  for (var li = 0; li < s.court.length; li++) {
    if (s.court[li].lit > 0) {
      s.court[li].lit = Math.max(0, s.court[li].lit - dt * 4);
    }
  }
  /* The heads that have left: thrown clear, falling, spinning. Same
     gravity the shards use, because they are the same event. */
  var flies = [s.headFly, s.court[0].headFly, s.court[1].headFly];
  for (var fi = 0; fi < flies.length; fi++) {
    var fl = flies[fi];
    if (!fl) continue;
    fl.t += dt;
    fl.x += fl.vx * dt; fl.y += fl.vy * dt;
    fl.vy -= 7.0 * dt;
    fl.rot += fl.spin * dt;
    if (fl.t > fl.life) {
      if (fi === 0) s.headFly = null; else s.court[fi - 1].headFly = null;
    }
  }
  for (var ni = 0; ni < s.court.length; ni++) {
    if (s.court[ni].neck > 0) {
      s.court[ni].neck = Math.max(0, s.court[ni].neck - dt * 3);
    }
  }

  /* Debris, wherever we are in the fight. */
  for (var d = s.shards.length - 1; d >= 0; d--) {
    var sh = s.shards[d];
    sh.t += dt;
    if (sh.t >= sh.life) { s.shards.splice(d, 1); continue; }
    sh.x += sh.vx * dt; sh.y += sh.vy * dt;
    sh.vy -= 7.0 * dt;                 /* they fall */
    sh.rot += sh.spin * dt;
  }

  /* --- the beats that are not played ----------------------------- */
  if (s.phase === 'fade') {
    s.t -= dt;
    if (s.scare && s.t > this.QN_FADE) this.shake = Math.max(this.shake, 14);
    if (s.t <= 0) {
      this.thawTable();
      s.scare = 0;
      this.qnServe();
      /* STRAIGHT AT HER. The court used to be the first phase, and
         it cannot be any more: they are the rails now, and a rail
         that dies is a room with no walls in it. They also carried
         QX.MINION_HP, which does not exist -- "KILL THE COURT NaN
         LEFT", a phase that could never end. */
      s.phase = 'plate';
      this.talk('BREAK THE PLATE - HIT IT HARD', 3.0);
      this.events.push({ type: 'qnBegin' });
    }
    return;
  }
  if (s.phase === 'won') {
    s.t -= dt;
    var wk = 1 - Math.max(0, s.t) / this.QN_WIN;
    this.shake = Math.max(this.shake, 8 + 34 * wk * wk);
    if (s.t <= 0) {
      if (this.qnCourtWhole()) this.qnRise(); else this.endQueen(true);
    }
    return;
  }

  /* --- the ball, and whether there still is one ------------------- */
  var b = this.balls[0];
  if (b && !(isFinite(b.getPosition().x) && isFinite(b.getPosition().y))) {
    this.world.destroyBody(b); this.balls.splice(0, 1);
    if (b === this.ball) this.ball = null;
    this.qnDrained(); return;
  }
  if (b && b.getPosition().y < y0 - 0.30) {
    this.world.destroyBody(b); this.balls.splice(0, 1);
    if (b === this.ball) this.ball = null;
    this.qnDrained(); return;
  }
  if (!b && s.owed) { this.qnServe(); return; }
  if (!b) { this.qnDrained(); return; }

  /* A ball that has stopped is a dead room -- see the Seraphim's. */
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
      this.world.destroyBody(b); this.balls.splice(0, 1);
      if (b === this.ball) this.ball = null;
      this.qnDrained(); return;
    }
  } else { s.still = 0; s.nudged = false; }

  /* --- the two timed beats that still need the ball watched ------- */
  if (s.phase === 'wake') {
    s.t -= dt;
    this.shake = Math.max(this.shake, 6 + 18 * (1 - Math.max(0, s.t) / this.QN_WAKE));
    if (s.t <= 0) {
      s.phase = 'core';
      this.thawTable();
      /* The court comes back, in their throwing poses, circling. */
      /* THEY STAND BACK UP, in their throwing poses, in the same
         places. Not a second wave arriving -- the same two, roused. */
      for (var c = 0; c < s.court.length; c++) {
        s.court[c].dead = 0; s.court[c].hp = 1; s.court[c].roused = true;
      }
      s.volleyAt = s.clock + 1.6;
      this.talk('THE COURT RETURNS - HIT HER CHEST', 3.2);
      this.events.push({ type: 'qnCoreLit' });
    }
    return;
  }
  if (s.phase === 'shatter') {
    s.t -= dt;
    /*
     * SHE GOES DOWN AND STAYS DOWN.
     *
     * "She initially starts to fall slowly but then pops back for the
     * hole to reveal... the player was expecting something else and
     * then it was abandoned mid animation." The fall was computed from
     * the phase timer, so when the timer ran out the number went back
     * to zero and she stood up again at the exact moment she was
     * supposed to be dead.
     *
     * So the sag is STATE, not a function of a countdown: it eases
     * toward its resting depth, never comes back, and every beat after
     * this one draws her at it. A death that un-happens is worse than
     * no death animation at all.
     */
    var gone = 1 - Math.max(0, s.t) / this.QN_SHATTER;
    s.sag += (QX.SAG - s.sag) * Math.min(1, dt * 2.4);
    this.shake = Math.max(this.shake, 34 * Math.max(0, 1 - gone * 1.1) + 4);
    if (s.t <= 0) {
      s.phase = 'exit';
      this.thawTable();
      this.clearBullets && this.clearBullets(T.ROOM_QUEEN);
      this.talk('THE WAY OUT IS ABOVE HER', 3.0);
      this.events.push({ type: 'qnExitLit' });
    }
    return;
  }

  var p = b.getPosition();

  /* A serve lands inside the left minion's head outline, so a drop is
     not a hit until the ball has fallen clear of the hole. */
  if (s.dropping && p.y < y0 + QX.SPAWN[1] - 0.5) s.dropping = false;

  /*
   * --- HEADS, BEFORE BODIES -----------------------------------------
   *
   * Tested first because they sit on top of everything else and a head
   * inside a body's box would otherwise never be reached. Traced
   * outlines rather than boxes: these are mostly horns and jaw, and a
   * box round a horn is a hit on empty air.
   */
  if ((s.phase === 'plate' || s.phase === 'core') && !s.dropping) {
    if (this.clock - s.lastHead >= QX.GAP) {
      for (var hi = 0; hi < s.court.length; hi++) {
        if (s.court[hi].headOff) continue;
        if (inHead('minionHead', QX.MHEAD_POLY, QX.MHEAD_ASPECT,
                   hi > 0, p.x, p.y, y0)) {
          s.lastHead = this.clock;
          this.qnHitMinionHead(b, hi);
          return;
        }
      }
      if (!s.headOff
          && inHead('headCalm', QX.HEAD_POLY, QX.HEAD_ASPECT,
                    false, p.x, p.y, y0)) {
        s.lastHead = this.clock;
        this.qnHitHead(b, s.phase === 'core');
        return;
      }
    }
  }

  /* --- the court ------------------------------------------------- */
  if ((s.phase === 'plate' || s.phase === 'core') && !s.dropping) {
    for (var i = 0; i < s.court.length; i++) {
      var m = s.court[i];
      if (m.knock > 0) m.knock = Math.max(0, m.knock - dt);
      if (m.dead) continue;
      var at = this.qnMinionAt(m);
      if (Math.abs(p.x - at[0]) < QX.M_HALF_X && Math.abs(p.y - at[1]) < QX.M_HALF_Y
          && this.clock - s.lastHit >= QX.GAP) {
        s.lastHit = this.clock;
        /* AFTER SHE WAKES THE COURT IS A HAZARD, NOT A TARGET. They
           are back on one hit each and they throw when struck, but
           killing them again does not advance anything -- the fight is
           her now, and a player who spends the phase clearing adds is
           a player who has not noticed. */
        this.qnHitMinion(b, m, i);
        return;
      }
    }
  }

  /* --- her ------------------------------------------------------- */
  if (s.phase === 'plate') {
    /*
     * THE COURT IS WORKING, NOT WATCHING.
     *
     * The Seraphim's difficulty was a hazard you had to shoot PAST --
     * blades turning in front of the thing you wanted. Hers had none
     * until the plate was already off: the minions threw only when
     * struck, so a player who simply never hit one was never shot at,
     * and the first half of the fight was a free run at two bumpers.
     *
     * Now they throw on a rhythm from the moment the room opens, one
     * after the other, and the rhythm tightens with every crack in the
     * plate: 3.4 seconds at the start and 1.9 by the last one. The
     * shot is aimed at the ball, so standing still is the wrong
     * answer, and a single weapon is always dodgeable -- the pressure
     * is the rate, not the shot.
     */
    if (s.clock >= s.courtAt) {
      var gap = 3.4 - 0.5 * Math.min(s.plate, QX.PLATE_HP);
      s.courtAt = s.clock + gap;
      s.courtWho = (s.courtWho + 1) & 1;
      var mm = s.court[s.courtWho];
      if (mm && !mm.headOff) {        /* a headless one throws nothing */
        var mAt = this.qnMinionAt(mm);
        this.qnThrow(mAt[0], mAt[1], (s.courtWho * 2 + s.plate) & 3);
      }
    }
    for (var di = 0; di < QX.DOMES.length; di++) {
      var dd = QX.DOMES[di];
      var ddx = p.x - dd[0], ddy = p.y - (y0 + dd[1]);
      if (ddx * ddx + ddy * ddy < QX.DOME_R * QX.DOME_R
          && this.clock - s.lastPlate >= QX.GAP) {
        s.lastPlate = this.clock;
        this.qnHitPlate(b, speed, di);
        break;
      }
    }
    return;
  }

  if (s.phase === 'core') {
    var cdx = p.x - QX.CORE_X, cdy = p.y - (y0 + QX.CORE_Y);
    if (s.core < QX.CORE_HP
        && Math.sqrt(cdx * cdx + cdy * cdy) < QX.CORE_R
        && this.clock - s.lastPlate >= QX.GAP) {
      s.lastPlate = this.clock;
      this.qnHitCore(b);
      return;
    }
    /* AND SHE THROWS. A spread rather than an aimed shot, because by
       now there are two of them aiming and a third aimed shot would
       simply be unavoidable. */
    /* AND SHE SPEEDS UP AS SHE GOES. 2.4 seconds between volleys at the
       first heart hit, 1.3 at the last: a boss that fights hardest when
       it is nearly dead is the one people remember clearing. */
    if (s.clock >= s.volleyAt) {
      s.volleyAt = s.clock + (2.4 - 1.1 * (s.core / QX.CORE_HP));
      var bb = this.nearestBall(QX.CORE_X, y0 + QX.CORE_Y);
      if (bb) {
        var bp = bb.getPosition();
        var aim = Math.atan2(bp.y - (y0 + QX.CORE_Y), bp.x - QX.CORE_X);
        this.fireArc(QX.CORE_X, y0 + QX.CORE_Y, 3, 5.6, 0.14, aim, 0.75, 2,
                     WEAPON[2].push);
        this.events.push({ type: 'qnVolley' });
      }
    }
    return;
  }

  if (s.phase === 'exit') {
    var ex = this.qnExit();
    var edx = p.x - ex[0], edy = p.y - ex[1];
    if (Math.sqrt(edx * edx + edy * edy) < QX.EXIT_R) {
      s.phase = 'won';
      s.t = this.QN_WIN;
      for (var q = 0; q < this.balls.length; q++) {
        var qb = this.balls[q];
        qb.setLinearVelocity(Vec2(0, 0));
        qb.setAngularVelocity(0);
        qb.setPosition(Vec2(ex[0], ex[1]));
      }
      this.freezeTable();
      this.shake = 32;
      this.jolt(12);
      this.events.push({ type: 'qnWin' });
      this.talk('THE QUEEN IS DEAD', 3.4);
    }
  }
};

/** A ball lost in the chamber. Costs a life, never progress. */
Pinball.prototype.qnDrained = function () {
  var s = this.qn;
  if (!s || !s.live) return false;
  if (s.phase === 'fade' || s.phase === 'won') return true;
  if (this.clock - (s.lostAt || -9) < 0.5) return true;
  s.lostAt = this.clock;
  s.lives--;
  this.clearBullets && this.clearBullets(T.ROOM_QUEEN);
  this.events.push({ type: 'qnLife', left: s.lives });
  if (s.lives <= 0) { this.endQueen(false); return true; }
  this.talk(s.lives + (s.lives === 1 ? ' BALL LEFT' : ' BALLS LEFT'), 2.6);
  this.qnServe();
  return true;
};

/** The standing instruction, while the fight runs. */
Pinball.prototype.qnGoal = function () {
  var s = this.qn;
  if (!s || !s.live) return '';
  if (s.phase === 'fade')    return "THE CHAMBERS";
  if (s.phase === 'plate')   return 'BREAK THE PLATE - HIT IT HARD  '
                                  + s.plate + '/' + QX.PLATE_HP;
  if (s.phase === 'wake')    return 'SHE WAKES';
  if (s.phase === 'core') {
    /* BOTH LOCKS, ALWAYS BOTH SHOWN. A player who has finished one and
       is still shooting it is a player the readout failed. */
    var heart = s.core + '/' + QX.CORE_HP;
    var head  = s.headOff ? 'OFF' : (s.head + '/' + QX.HEAD_HP);
    return 'HEART ' + heart + '   HEAD ' + head;
  }
  if (s.phase === 'shatter') return 'SHE COMES APART';
  if (s.phase === 'exit')    return 'SHOOT THE HALO';
  if (s.phase === 'won')     return 'THE QUEEN IS DEAD';
  return '';
};

Pinball.QN_NAME = "THE CHAMBERS";

})(typeof window !== 'undefined' ? window : globalThis);
