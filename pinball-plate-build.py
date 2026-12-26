#!/usr/bin/env python3
"""
pinball-plate-build.py -- turn a reskin into the board.

The playfield art is not generated any more and it is not an image
file either: it is a palette and a byte per pixel, base64'd into
pinball-plate.js. This is the script that puts it there, so the step
is repeatable rather than a thing I once did by hand.

    python3 pinball-plate-build.py deck0.png deck1.png deck2.png

Each argument is one deck's art, bottom first. Any size: it is
resampled to the renderer's native 192x288 buffer, which is the whole
reason it lands pixel for pixel -- the buffer and the plate are the
same shape by construction, so there is no scaling at draw time.

256 colours per deck, median-cut, sorted dark to light.

WHY 256 AND NOT 64: measured, and the payload is IDENTICAL. The data
is one byte per pixel at any palette size up to 256, so 64 colours
costs exactly the same bytes as 256 and the only difference is the
palette array itself, about 1.7KB. At 64 the mean per-channel error
against the source was 1.57 with 1.9% of pixels off by more than 8;
at 256 it is 0.80 and 0.5%. 256 is also where it naturally stops --
it is exactly what one byte addresses, and 257 would need two.

It is off the multiple-of-36 grid the generated decks use,
deliberately: that grid is PC Engine hardware and this is a painting
of one. 241 colours on screen is what that hardware could actually
do, so this is not even extravagant by the period's standards.
"""
import base64, sys, textwrap
from PIL import Image

W, H, NCOL = 192, 288, 256

# Regions to erase from a deck's art, in native 192x288 pixels, keyed
# by deck index: (x0, y0, x1, y1) and an axis, 'h' or 'v'.
#
# ANYTHING THE ART PAINTS THAT THE GAME ALSO DRAWS HAS TO COME OUT.
# A painted object cannot move, so the player sees two and one of them
# is always lying. The flippers were the first case and the artist
# repainted the board without them, which is the better fix and the
# one to prefer. This is the fallback for what is left over.
ERASE = {
    # Nothing: the artist now works to a standing rule that no
    # finished board contains a ball or a flipper bat, because every
    # moving part is drawn by the engine on top of the artwork. This
    # stays as the fallback for art that cannot be regenerated.
}


def inpaint(im, box):
    """Rebuild a rectangle by interpolating ACROSS the grain.

    Right for THESE textures and not in general. The floor is
    horizontal ribbing, so a row is very nearly constant in x and
    interpolating between the clean pixel either side of a gap
    reproduces the rib at exactly the right height; a patch copied
    from elsewhere would have to land on the same rib phase and
    nothing guarantees that.

    The axis matters and it is the GRAIN that decides it, not the
    shape of the box. A vertical channel like the shooter lane is
    constant down a COLUMN and not along a row, so interpolating the
    wrong way there smears the lane's own walls into the middle of it.

    A little hashed jitter goes back on top, because a perfectly
    smooth span inside a grainy floor reads as a smear even when the
    tone is right.
    """
    x0, y0, x1, y1 = box[:4]
    axis = box[4] if len(box) > 4 else 'h'
    px = im.load()
    if axis == 'v':
        for x in range(x0, x1):
            a = px[x, max(0, y0 - 1)]
            b = px[x, min(im.height - 1, y1 - 1 if y1 >= im.height else y1)]
            span = y1 - y0
            for i in range(span):
                t = (i + 1) / (span + 1)
                j = (x * 7919 ^ (y0 + i) * 104729) & 7
                px[x, y0 + i] = tuple(
                    min(255, max(0, int(a[k] + (b[k] - a[k]) * t) + j - 4))
                    for k in range(3))
        return
    for y in range(y0, y1):
        a = px[max(0, x0 - 1), y]
        b = px[min(im.width - 1, x1), y]
        span = x1 - x0
        for i in range(span):
            t = (i + 1) / (span + 1)
            j = ((x0 + i) * 7919 ^ y * 104729) & 7
            px[x0 + i, y] = tuple(
                min(255, max(0, int(a[k] + (b[k] - a[k]) * t) + j - 4))
                for k in range(3))


def one(path, deck=0):
    im = Image.open(path).convert('RGB').resize((W, H), Image.LANCZOS)
    for box in ERASE.get(deck, []):
        inpaint(im, box)
    q = im.quantize(colors=NCOL, method=Image.MEDIANCUT, dither=Image.NONE)
    raw, idx = q.getpalette()[:NCOL*3], list(q.getdata())
    lum = lambda i: 0.299*raw[i*3] + 0.587*raw[i*3+1] + 0.114*raw[i*3+2]
    order = sorted(range(NCOL), key=lum)
    remap = {o: n for n, o in enumerate(order)}
    cols = ['#%02x%02x%02x' % tuple(raw[o*3:o*3+3]) for o in order]
    idx = [remap[i] for i in idx]
    med = round(sorted(lum(order[i]) for i in idx)[len(idx)//2])
    return cols, base64.b64encode(bytes(idx)).decode('ascii'), med

decks = []
for n, path in enumerate(sys.argv[1:]):
    cols, packed, med = one(path, n)
    print('deck %d  %-40s median luminance %d' % (n, path.split('/')[-1], med))
    pal = ',\n      '.join(', '.join("'%s'" % c for c in cols[i:i+8])
                           for i in range(0, NCOL, 8))
    data = ',\n      '.join("'%s'" % l for l in textwrap.wrap(packed, 100))
    decks.append("  { pal: [\n      %s\n    ],\n    data: [\n      %s\n    ].join('') }" % (pal, data))

HEAD = open('pinball-plate.js').read().split('(function (global)')[0]
body = """(function (global) {
'use strict';

var W = %d, H = %d, BITS = %d;

/* One entry per deck, bottom first. A deck with no entry falls back
   to the generated tiles, which is how the stack was built before any
   of this existed and is still the fallback if a plate cannot be
   decoded (no canvas, no atob). A board that fails to a blank screen
   is the one failure this renderer has already shipped once. */
var DECKS = [
%s
];

var cache = [];

function plate(deck, make) {
  deck = deck || 0;
  if (cache[deck]) return cache[deck];
  var d = DECKS[deck];
  if (!d) return null;
  var bin = global.atob ? global.atob(d.data) : null;
  if (!bin) return null;
  var cv = make(W, H);
  var ctx = cv.getContext && cv.getContext('2d');
  if (!ctx) return null;
  var img = ctx.createImageData(W, H), px = img.data, rgb = [];
  for (var i = 0; i < d.pal.length; i++) {
    var h = d.pal[i];
    rgb.push([parseInt(h.slice(1, 3), 16), parseInt(h.slice(3, 5), 16),
              parseInt(h.slice(5, 7), 16)]);
  }
  for (var p = 0, j = 0; p < W * H; p++, j += 4) {
    var c = rgb[bin.charCodeAt(p) & %d];
    px[j] = c[0]; px[j + 1] = c[1]; px[j + 2] = c[2]; px[j + 3] = 255;
  }
  ctx.putImageData(img, 0, 0);
  cache[deck] = cv;
  return cv;
}

global.PBPlate = {
  W: W, H: H, BITS: BITS, DECKS: DECKS,
  has: function (d) { return !!DECKS[d || 0]; },
  pal: function (d) { var x = DECKS[d || 0]; return x ? x.pal : []; },
  plate: plate
};

})(typeof window !== 'undefined' ? window : globalThis);
""" % (W, H, NCOL, ',\n'.join(decks), NCOL - 1)

open('pinball-plate.js', 'w').write(HEAD + body)
print('wrote pinball-plate.js  (%d decks)' % len(decks))
