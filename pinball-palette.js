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
  /* The ground, shared by all three decks. */
  VOID:  ['#000000', '#000024', '#002424', '#242448', '#484848'],

  /*
   * One surface ramp per deck: same construction, three hues at 0, 180
   * and 240 degrees. The same board, three floors.
   *
   * On a stacked table, which floor you are on is the most important
   * thing on the screen, and the player is watching the ball -- so it
   * has to work in peripheral vision, which reads large-area hue and
   * luminance and not much else. The dominant-colour distances are
   * Pit-Crypt 125, Pit-Vault 102, Crypt-Vault 72, and the field
   * luminances differ too (58 / 86 / 44), so the cue survives on a
   * phone in sunlight and for a colour-blind player.
   */
  PIT:   ['#240000', '#480024', '#6c2424', '#904848', '#b46c6c'],
  CRYPT: ['#002424', '#244848', '#246c6c', '#489090', '#6cb4b4'],
  VAULT: ['#000024', '#000048', '#24246c', '#484890', '#6c6cb4'],

  /* Materials. Also the per-deck rail metal, which is the strongest
     secondary cue for which floor you are on: brown, white, gold. */
  BONE:  ['#242424', '#484848', '#909090', '#b4b4b4', '#fcfcfc'],
  IRON:  ['#240000', '#482424', '#6c4824', '#906c48', '#d8b490'],
  BRASS: ['#240000', '#482400', '#906c00', '#d8b400', '#fcfc90'],

  /* The bright budget. These are the ONLY ramps allowed above
     luminance 140 over any meaningful area. */
  TEAL:  ['#002424', '#006c48', '#00b46c', '#00d890', '#6cfcd8'],
  EMBER: ['#240000', '#6c2400', '#b46c00', '#fcb424', '#fcfc90'],
  BLOOD: ['#240000', '#6c0000', '#d80000', '#fc6c00', '#fcd8d8']
};

/*
 * RESERVATIONS. These are rules, not suggestions, and they are what
 * stop the board drifting into a Christmas tree one commit at a time.
 *
 *   #fcfcfc   the ball, and hit flashes. Nothing else on the table.
 *   BLOOD     damage, danger, the drain warning. Never decorative.
 *   TEAL 3-4  "this is live and you can shoot it". Never a surface.
 *   BRAND     the HUD and the Skulliance mark. Never the playfield.
 *   deck ramp surfaces only -- an object drawn in its own deck's ramp
 *             becomes wallpaper.
 */
var BRAND = '#00c8a0';          /* off-grid on purpose */

/* Which ramps a deck wears. */
var DECK = [
  { surface: 'PIT',   rail: 'IRON',  accent: 'BLOOD' },
  { surface: 'CRYPT', rail: 'BONE',  accent: 'EMBER' },
  { surface: 'VAULT', rail: 'BRASS', accent: 'BRASS' }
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
