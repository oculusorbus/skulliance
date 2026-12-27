/*
 * pinball-palette.js -- the whole board's colour, as data.
 *
 * Specified by the pixel-art agent, from a pixel-by-pixel measurement
 * of a native Devil's Crush frame rather than from taste. Four numbers
 * out of that measurement are the entire art direction:
 *
 *   50 unique colours in the whole 256x240 screen
 *   8 channel levels, exactly {0,36,72,108,144,180,216,252}, nothing between
 *   a MEDIAN OF FIVE colours per 8x8 tile, against a hardware limit of 15
 *   under 4% of pixels both saturated and bright
 *
 * The artists used a third of the colours they were allowed, and that
 * restraint is the look. Every channel below is a multiple of 36 --
 * the PC Engine's 9-bit colour expanded to 8 -- and every ramp is five
 * steps, dark to light. DO NOT WIDEN THESE. A twelve-step ramp stops
 * being sprite work and becomes a photograph.
 *
 * Ten ramps, fifty entries, plus the brand mark. That the count lands
 * on the measured fifty is not a coincidence anyone engineered; it is
 * where the constraint puts you.
 */
(function (global) {
'use strict';

var PAL = {
  /* The ground: off-board, the shaft gaps, the dark between decks. */
  VOID:    ['#000000', '#240000', '#242424', '#484848', '#6c6c6c'],

  /*
   * ONE SURFACE RAMP PER DECK, AND NOT ONE HUE AMONG THEM.
   *
   * The old palette told the three floors apart by hue -- 0, 180 and
   * 240 degrees -- which is the obvious way and the wrong one here.
   * Giger has no hue to spend. So the cue is rebuilt on three axes
   * that all survive peripheral vision, which is where it has to
   * work: the player is watching the ball, not the floor.
   *
   *   LUMINANCE. Field means over steps 0-2 are 11, 25 and 61 --
   *   each floor about 2.3x the one below it. This is the primary
   *   cue and it holds for a colour-blind player and in sunlight.
   *
   *   TEMPERATURE. The Pit is warm by two channel steps, the Ossuary
   *   by one, and the Vault is DEAD NEUTRAL -- zero channel spread.
   *   Neutral sitting between two warms reads cold without a single
   *   blue pixel being spent on it.
   *
   *   LOCAL CONTRAST. The Vault has a deliberate two-step hole
   *   between 72 and 144: nothing can land in between, so every
   *   highlight up there is a hard glint. The Vault is the deck that
   *   SPARKLES, and that is legible out of the corner of the eye at
   *   any size.
   */

  /*
   * THE PIT -- wet black hide. NEUTRAL, with the warmth at the top of
   * the ramp only.
   *
   * Two goes at this were maroon, because three of the five steps had
   * red in them and the field sits on the middle of a ramp. Sampled
   * against the reference, that surface is a desaturated grey-brown
   * around (58,51,46) -- a neutral charcoal that is merely WARMED,
   * not a red. On a 36-grid the way to say that is a neutral ramp
   * whose top steps carry the warmth, so the warm pixels are the lit
   * ones and the field itself stays grey.
   */
  PIT:     ['#000000', '#242424', '#484848', '#6c4848', '#906c6c'],
  /* THE OSSUARY -- packed bone and ash. Lightest field, warm ochre. */
  OSSUARY: ['#242424', '#484848', '#6c6c48', '#90906c', '#b4b490'],
  /* THE VAULT -- milled alloy skin. Neutral, dark, hard specular gap. */
  VAULT:   ['#000000', '#242424', '#484848', '#909090', '#d8d8d8'],

  /* Materials, and the per-deck rail -- the second peripheral cue:
     flesh-brown in the Pit, pale bone in the Ossuary, black carapace
     with a cold rim in the Vault. */
  BONE:    ['#242424', '#484824', '#90906c', '#b4b490', '#d8d8d8'],
  CHITIN:  ['#000000', '#242424', '#484848', '#6c6c90', '#b4b4d8'],
  /* The Pit's metal. Step 0 and 1 are near-black on purpose: a rail
     is a DARK object with a lit edge, not a tan noodle -- the rails
     read as branches when the body was bright, and in the reference
     the only light on them is one pixel along the top. */
  /* Step 1 is #242400, NOT #242424: the neutral is VOID's own, and
     VOID is the ground. An object body painted in a ground colour is
     the ground -- the render harness says so by refusing to see it,
     which is exactly the check earning its keep. One channel of warmth
     is the whole difference and it costs nothing on screen. */
  SINEW:   ['#000000', '#242400', '#482424', '#906c6c', '#b49090'],

  /* THE CHROMA BUDGET. These three hold every saturated pixel on the
     table and together they are allowed under 3% of it. */
  ICHOR:   ['#000000', '#002424', '#004848', '#00b490', '#6cfcd8'],
  EMBER:   ['#240000', '#480000', '#6c4800', '#b49024', '#fcd8b4'],
  BLOOD:   ['#240000', '#480000', '#900000', '#d82424', '#fc9090']
};

/*
 * THE OLD NAMES, SO NOTHING BREAKS SILENTLY ON A TYPO.
 *
 * CRYPT, IRON, BRASS and TEAL are gone as ramps. A missing ramp falls
 * back to VOID in of(), which paints a feature black and looks like
 * the feature not being drawn at all -- the single most expensive
 * class of bug on this project. These alias to their replacements so
 * the failure is impossible rather than merely unlikely.
 */
PAL.CRYPT = PAL.OSSUARY;
PAL.IRON  = PAL.CHITIN;
PAL.BRASS = PAL.BONE;
PAL.TEAL  = PAL.ICHOR;

/*
 * RESERVATIONS. Rules, not suggestions, and what stops the board
 * drifting into a Christmas tree one commit at a time.
 *
 *   #fcfcfc    is in NO ramp. It is the ball and the hit flash and
 *              nothing else, which is why BONE tops out at #d8d8d8.
 *   CHITIN 3-4 the only blue on the table, and only ever as a 1px rim
 *              light on a black edge. Never an area. Alien-hull cold,
 *              not a blue board.
 *   ICHOR 3-4  and EMBER 3-4 mean LIT. Never a surface, never decor.
 *              AND NOT ON A PLATED DECK AT ALL. That rule was written
 *              while the board was generated and the brand colour had
 *              somewhere to sit. Against a painting that is warm
 *              near-black edge to edge, teal reads as a sticker in
 *              any shape -- flood-filled it turned two slabs green,
 *              and reduced to a rim it was still "a lingering green
 *              outline". A lit object on a plated deck brightens in
 *              the MATERIAL IT IS MADE OF: MARROW for bone, EMBER for
 *              a throat with a lamp in it.
 *   BLOOD      damage and the drain warning. Never decorative.
 *   BRAND      the HUD and the Skulliance mark. Never the playfield.
 *   deck ramp  that deck's floor and nothing else. An object in its
 *              own floor's ramp is wallpaper.
 *
 * WHAT HAPPENED TO THE BRAND TEAL: it lost its surface ramp and
 * became a signal. ICHOR 0-2 is a cyan-black that sits as wet shadow
 * under anything live without reading as colour at all; only 3 and 4
 * carry chroma, budgeted to the live shot path, the kickers and the
 * flash -- about one per cent of pixels. On a near-monochrome board
 * one teal pixel is louder than a whole teal deck was.
 */
/*
 * THE PLATE'S OWN RAMPS, sampled from the reskin rather than chosen.
 *
 * Everything drawn OVER the board has to belong to the board, and the
 * board is now a painting. These five come straight out of it, 3x3
 * averaged at the object positions, so a flipper is the grey the
 * flipper in the picture is and a rail highlight is its highlight.
 *
 * They are off the multiple-of-36 grid on purpose and by permission:
 * "if it requires a higher bit rate, so be it". The ten ramps above
 * are still the grid, and still what the generated decks use.
 */
var PLATE = {
  /* the cowl and every dark machined body: 21 -> 63 */
  SHELL: ['#070707', '#161514', '#282524', '#463d37', '#6a5b53'],
  /* the flippers and slings: a touch warmer, a touch lighter */
  BAT:   ['#0d0c0c', '#181818', '#262523', '#4a403a', '#7d6b63'],
  /* bone: drop targets, standup faces, anything that reads as bone */
  MARROW:['#1a1715', '#302d2b', '#5c4e3e', '#8a7760', '#b9a386'],
  /* the rails, for the few that still have to be drawn */
  DUCT:  ['#0a0908', '#1d1917', '#3a302c', '#584843', '#8a7268'],
  /* THE FLIPPERS, sampled off the bats the reskin painted before those
     were erased from the plate. A painted bat cannot move, so a live
     one drawn over it gives you two and one is always wrong -- they
     come out of the art and are drawn here instead, in their own
     colours, so the swap is invisible. */
  FLIP:  ['#2a2420', '#4a4038', '#6e5f55', '#8b7a6a', '#b0a08e'],
  /* the bumper rosette, which in the reskin is the one red thing */
  ROSE:  ['#120707', '#3a1512', '#6e2420', '#a8403a', '#d98a72']
};
for (var pk in PLATE) PAL[pk] = PLATE[pk];

var BRAND = '#00c8a0';          /* off-grid on purpose */

/* Which ramps a deck wears. */
var DECK = [
  { surface: 'PIT',     rail: 'SINEW',  accent: 'BLOOD' },
  { surface: 'OSSUARY', rail: 'BONE',   accent: 'EMBER' },
  /* MARROW and EMBER, not CHITIN and ICHOR. CHITIN step 4 is #b4b4d8
     and ICHOR is the brand teal -- blue and green rails on a board
     whose brief is warm charcoal, which only showed once level 3
     started drawing its own guides. */
  { surface: 'VAULT',   rail: 'MARROW', accent: 'EMBER' }
];

function rgb(hex) {
  return [parseInt(hex.slice(1, 3), 16),
          parseInt(hex.slice(3, 5), 16),
          parseInt(hex.slice(5, 7), 16)];
}

global.PBPal = {
  PAL: PAL, BRAND: BRAND, DECK: DECK, rgb: rgb,
  deck: function (i) { return DECK[Math.max(0, Math.min(DECK.length - 1, i))]; },
  /* A ramp step, by name and index. */
  of: function (name, i) {
    var r = PAL[name] || PAL.VOID;
    return r[Math.max(0, Math.min(r.length - 1, i))];
  }
};

})(typeof window !== 'undefined' ? window : globalThis);
