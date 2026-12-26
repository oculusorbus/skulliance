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

64 colours per deck, median-cut, sorted dark to light. That is off
the multiple-of-36 grid the generated decks use, deliberately: that
grid is PC Engine hardware and this is a painting of one, and 32
steps could not hold its shadow end without banding it.
"""
import base64, sys, textwrap
from PIL import Image

W, H, NCOL = 192, 288, 64

# Regions to erase from a deck's art, in native 192x288 pixels, keyed by
# deck index. A reskin that paints the flippers has to have them taken
# out -- a painted bat cannot move, so a live one drawn over it gives
# you two and one is always in the wrong place.
#
# EMPTY, AND THAT IS THE POINT. The first pass did it here, by
# interpolating each row across the gap: right for horizontal ribbing,
# and still a smear you could find if you looked. The owner's call was
# to ask the artist instead, and regenerating the same board with the
# bats removed gives a PAINTED fill -- the ribbing, the spine and the
# shadows continue as if a flipper had never been there. Erasing in
# code stays here as the fallback for art that cannot be regenerated.
ERASE = {}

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
