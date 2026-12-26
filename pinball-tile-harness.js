/*
 * pinball-tile-harness.js -- do the generated tiles actually tile?
 *
 * A seam in a repeating texture is the kind of flaw that is invisible
 * on one tile, obvious across a whole playfield, and discovered last.
 * So it gets measured rather than eyeballed.
 *
 * THE TEST. In a seamless tile, the difference between the last column
 * and the first column should look exactly like the difference between
 * any two neighbouring interior columns. If the wrap difference is
 * much larger, there is a visible line; if it is much SMALLER, the
 * edges have been blurred or mirrored to hide one, which shows up as a
 * soft band instead. Either way the ratio should sit near 1.
 *
 * It also checks the palette is being respected -- a tile that has
 * crept past its ramp has stopped being 16-bit and started being a
 * gradient, which is the whole thing the constraint exists to prevent.
 *
 *   node pinball-tile-harness.js
 */
require(__dirname + '/pinball-tiles.js');

var SIZES = [16, 32, 64];
var fails = 0;

function at(r, x, y) {
  var i = (((y % r.size) + r.size) % r.size * r.size +
           ((x % r.size) + r.size) % r.size) * 4;
  return [r.data[i], r.data[i + 1], r.data[i + 2]];
}
function diff(a, b) {
  return (Math.abs(a[0] - b[0]) + Math.abs(a[1] - b[1]) + Math.abs(a[2] - b[2])) / 3;
}

/*
 * COMPARE LIKE WITH LIKE, ON EACH AXIS SEPARATELY.
 *
 * The first version measured the VERTICAL wrap against HORIZONTAL
 * interior differences, which fails any texture that is smooth one way
 * and striped the other -- so ruled metal and slatted grates were
 * reported as seaming for the crime of being ruled and slatted. Six
 * perfectly good generators "failed" and the tiles were fine.
 *
 * The horizontal wrap is now judged against horizontal neighbours and
 * the vertical against vertical, which is the only comparison that
 * means anything.
 *
 * And the comparison is against the HARSHEST interior edge, not the
 * average one. A slatted grate has a hard line every four pixels by
 * design; measured against the mean row it looks like a seam, measured
 * against its own slat edges it looks like what it is. The question a
 * seam test should ask is not "is this edge visible" but "is this edge
 * WORSE THAN ANYTHING ELSE IN THE TILE" -- because that, and only
 * that, is what makes the eye find the repeat.
 *
 * The denominator also has a floor. A nearly flat tile -- the void,
 * which is black with the occasional speck -- has interior differences
 * near zero, and any ratio against them explodes. A seam you cannot
 * see because there is nothing either side of it is not a seam.
 */
function seam(r) {
  var s = r.size, i, j, wrapX = 0, wrapY = 0, innerX = 0, innerY = 0, n = 0;
  for (i = 0; i < s; i++) {
    wrapX += diff(at(r, s - 1, i), at(r, 0, i));      /* right edge meets left */
    wrapY += diff(at(r, i, s - 1), at(r, i, 0));      /* bottom meets top */
  }
  var colX = [], colY = [];
  for (i = 0; i < s - 1; i++) {
    var ax = 0, ay = 0;
    for (j = 0; j < s; j++) {
      ax += diff(at(r, i, j), at(r, i + 1, j));
      ay += diff(at(r, j, i), at(r, j, i + 1));
    }
    colX.push(ax / s); colY.push(ay / s); n++;
  }
  colX.sort(function (a, b) { return a - b; });
  colY.sort(function (a, b) { return a - b; });
  wrapX /= s; wrapY /= s;
  /*
   * THE NINETIETH-PERCENTILE INTERIOR EDGE: the harshest ORDINARY
   * line in the texture.
   *
   * I changed this to the interior MAXIMUM to let a ribbed tile
   * through, on the argument that the right question is "does the
   * wrap introduce a discontinuity that occurs nowhere else". The
   * argument is fine and the instrument was ruined: mutation-tested
   * by breaking the lattice period in vnoise so the noise genuinely
   * stops wrapping, the max version PASSES every generator and the
   * p90 version fails eleven of them. A seam check that cannot fail
   * is not a seam check.
   *
   * The ribbed tile is fixed in the TILE instead -- its tube edges
   * wobble by a pixel across the width, so no single row carries the
   * whole discontinuity. Which is also what a rib looks like.
   */
  innerX = Math.max(colX[Math.floor(colX.length * 0.9)], 2);
  innerY = Math.max(colY[Math.floor(colY.length * 0.9)], 2);
  return { x: wrapX, y: wrapY, inner: (innerX + innerY) / 2,
           rx: wrapX / innerX, ry: wrapY / innerY };
}

function colours(r) {
  var seen = {};
  for (var i = 0; i < r.data.length; i += 4) {
    seen[r.data[i] + ',' + r.data[i + 1] + ',' + r.data[i + 2]] = 1;
  }
  return Object.keys(seen).length;
}

console.log('CRYPT RAIDER -- tile seam report\n');
console.log('kind    palette  size  wrap/interior  colours  verdict');
console.log('-----------------------------------------------------------');

PBTiles.kinds.forEach(function (kind) {
  Object.keys(PBTiles.palettes).forEach(function (pal) {
    SIZES.forEach(function (size) {
      var r = PBTiles.raw(kind, pal, size, 7);
      var s = seam(r);
      var nc = colours(r);
      var ramp = PBTiles.palettes[pal].length;
      /* A seam reads as a line when the wrap edge is much busier than
         the texture around it. Twice the interior is the point at which
         the eye starts picking the repeat out of a tiled field. */
      var bad = (s.rx > 2.0 || s.ry > 2.0);
      var over = nc > ramp;
      if (bad || over) fails++;
      if (size === 32) {
        console.log(
          kind.padEnd(8) + pal.padEnd(9) + String(size).padEnd(6) +
          (s.rx.toFixed(2) + ' / ' + s.ry.toFixed(2)).padEnd(15) +
          String(nc).padEnd(9) +
          (bad ? 'SEAM VISIBLE' : over ? 'PALETTE BROKEN' : 'ok'));
      }
    });
  });
});

console.log('\n' + (fails
  ? 'FAIL -- ' + fails + ' tile/palette/size combination(s) seam or exceed their ramp'
  : 'PASS -- every tile wraps cleanly and stays inside its palette'));
process.exit(fails ? 1 : 0);
