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

# A deck may carry its own resolution. The art for a floor is whatever
# art exists for it, and those are not the same size: level 1 was
# redrawn at 832x1248 while 2 and 3 are still the original 192x288.
# Blowing the old ones up to match would cost 1.1MB of payload each for
# no detail whatsoever, so each deck is stored at the size its source
# can actually justify and the renderer scales it at draw time.
#
# One byte per pixel, base64'd, so the cost is linear in area:
#     192 x  288     72 KB per deck
#     384 x  576    288 KB
#     576 x  864    648 KB
#     768 x 1152   1152 KB
SIZE = {0: (768, 1152)}

# A deck whose art does not fill its own frame. Level 2's board stops 6
# pixels short of the right edge and touches the left, so the whole
# board sat 3px left of centre -- "there's a gap to the right of level
# 2, that is why the background is off center and why the holes in the
# middle are off center". Measured by scanning the board's bright frame
# rather than any non-background pixel, which is what hid it the first
# time I looked: the dark surround DOES reach both edges.
#
# Box is (left, top, right, bottom) in the source image's own pixels,
# cropped before the resize so the board fills the plate.
CROP = {1: (0, 0, 186, 288)}

# Regions to erase from a deck's art, in native 192x288 pixels, keyed
# by deck index: (x0, y0, x1, y1) and an axis, 'h' or 'v'.
#
# ANYTHING THE ART PAINTS THAT THE GAME ALSO DRAWS HAS TO COME OUT.
# A painted object cannot move, so the player sees two and one of them
# is always lying. The flippers were the first case and the artist
# repainted the board without them, which is the better fix and the
# one to prefer. This is the fallback for what is left over.
ERASE = {
    # Level 2's painted flipper bats. The artist has now agreed to the
    # no-moving-parts rule twice and painted bats both times, so the
    # rule is enforced here instead of asked for.
    #
    # They sit on pure black, which makes this the easy case: the
    # interpolation pulls black in from either side, the void simply
    # gets wider, and the depth pass then shows the floor below
    # through it. Nothing can smear because there is nothing to smear.
    1: [
        (56, 218, 90, 242, 'v'),
        (102, 218, 136, 242, 'v'),
    ],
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


# Per-deck 16-bit enforcement. `levels` posterises each channel to that
# many steps with a 4x4 ordered dither; `None` leaves the art alone.
#
# WHY THIS EXISTS, AND WHY IT IS NOT NEEDED ON EVERY DECK: the 256-
# colour palette reproduces whatever it is given, faithfully. Given
# art that is already hard-edged and dithered that is exactly right.
# Given a SMOOTH render it faithfully reproduces the smoothness, and
# the board stops looking like a TurboGrafx-16 and starts looking like
# a PlayStation -- which is what happened to level two, reported as
# "kind of looks like a 3D render compared to level 1".
#
# Asking the generator for hard aliased edges and ordered dithering is
# in every prompt and it is not reliable; it ignored the no-ball rule
# in the same image. So the era is enforced here, where it cannot be
# ignored: posterise to a small number of steps per channel, and let a
# Bayer matrix carry the values in between, which is precisely what
# the hardware did and what pinball-tiles.js already does.
# Decks whose art is a MATERIAL rather than a painted board.
#
# Asking the generator to preserve a layout is the part it cannot do
# reliably -- every regeneration drifts, and on level three it drifted
# until the playfield was gone altogether and what came back was four
# sockets on a glossy panel. Asking it for a SURFACE is the part it
# does well every time.
#
# So a material deck gets the art as a background and the engine draws
# every rail and every object on top, exactly as it did before plates
# existed. The look is still the artist's; only the geometry stops
# being its responsibility. It is also the safe fallback for any
# future deck whose layout changes, because a material cannot go out
# of register with anything.
# Deck 2 joined deck 3 here. Its painting is a beautiful Giger field but
# it was never derived from the Gallery's LAYOUT -- unlike the Pit's,
# which is a reskin of a screenshot of the real board -- so the drop
# banks, the slings and the standup have no painted counterparts. On a
# plated deck the engine only draws an object when its state CHANGES,
# so those objects were invisible until you hit them and then appeared
# one at a time: "they're like crumbly and assembling and generating on
# the fly... so much of what you're interacting with you can't even see
# on this level."
# Deck 2 came back off this list. Its art is a painted BOARD -- the
# slings, posts, lane inserts and drop banks are all in the painting --
# so telling the engine the art was a mere surface made it draw its own
# copy of every one of them, slightly out of register with the painted
# ones: "the triangles don't match the placement on the background, the
# little circles just below on the top rail also don't match".
#
# Only deck 3 is a true material, where the art is an industrial
# texture that shows no furniture at all.
MATERIAL = {2: True}

STYLE = {
    # EMPTY, AND THE MEASUREMENT IS WHY. Level two came back looking
    # like a PlayStation render next to level one, and my first
    # instinct was that it had too many colours -- so I posterised it
    # to seven steps per channel with a Bayer dither.
    #
    # Then I measured level one, which is the board that looks right:
    # 135 distinct channel values, mean step 1.0. It is CONTINUOUS
    # TONE. It is not restricted at all, and it is not 16-bit by
    # palette in any sense.
    #
    # What makes it read as 16-bit is how it is DRAWN -- hard-edged
    # forms carrying structure at the pixel scale -- and posterising
    # cannot manufacture that. It only added dither noise: local
    # contrast went from level one's 9.6 to 16.4, nearly double, so
    # the cure was further from the target than the disease.
    #
    # The fix for a smooth render is the prompt, not the pipeline.
}

BAYER = [[0, 8, 2, 10], [12, 4, 14, 6], [3, 11, 1, 9], [15, 7, 13, 5]]


def posterise(im, levels):
    """Crush to `levels` steps per channel, with an ordered dither.

    The dither is what stops posterising from banding: a value between
    two steps becomes a fixed crosshatch of both, which is how a
    16-bit machine faked shades it did not have. A screen-space Bayer
    matrix is the era's own answer and it costs one add per pixel.
    """
    px = im.load()
    step = 255.0 / (levels - 1)
    for y in range(im.height):
        row = BAYER[y & 3]
        for x in range(im.width):
            t = (row[x & 3] / 16.0 - 0.5) * step
            px[x, y] = tuple(
                max(0, min(255, int(round((px[x, y][k] + t) / step)) * int(step)))
                for k in range(3))


def one(path, deck=0):
    w, h = SIZE.get(deck, (W, H))
    im = Image.open(path).convert('RGB')
    if deck in CROP:
        im = im.crop(CROP[deck])
    im = im.resize((w, h), Image.LANCZOS)
    for box in ERASE.get(deck, []):
        inpaint(im, box)
    st = STYLE.get(deck)
    if st and st.get('levels'):
        posterise(im, st['levels'])
    q = im.quantize(colors=NCOL, method=Image.MEDIANCUT, dither=Image.NONE)
    raw, idx = q.getpalette()[:NCOL*3], list(q.getdata())
    # A posterised image has fewer distinct colours than the palette
    # can hold, so PIL hands back a SHORT palette. Pad it rather than
    # index off the end -- the spare entries are never referenced.
    if len(raw) < NCOL * 3:
        raw = raw + [0] * (NCOL * 3 - len(raw))
    lum = lambda i: 0.299*raw[i*3] + 0.587*raw[i*3+1] + 0.114*raw[i*3+2]
    order = sorted(range(NCOL), key=lum)
    remap = {o: n for n, o in enumerate(order)}
    cols = ['#%02x%02x%02x' % tuple(raw[o*3:o*3+3]) for o in order]
    idx = [remap[i] for i in idx]
    med = round(sorted(lum(order[i]) for i in idx)[len(idx)//2])
    return cols, base64.b64encode(bytes(idx)).decode('ascii'), med, w, h

decks = []
for n, path in enumerate(sys.argv[1:]):
    cols, packed, med, dw, dh = one(path, n)
    print('deck %d  %-40s median luminance %d' % (n, path.split('/')[-1], med))
    pal = ',\n      '.join(', '.join("'%s'" % c for c in cols[i:i+8])
                           for i in range(0, NCOL, 8))
    data = ',\n      '.join("'%s'" % l for l in textwrap.wrap(packed, 100))
    decks.append("  { material: %s, w: %d, h: %d,\n    pal: [\n      %s\n    ],\n    data: [\n      %s\n    ].join('') }"
                 % ('true' if MATERIAL.get(n) else 'false', dw, dh, pal, data))

HEAD = open('pinball-plate.js').read().split('(function (global)')[0]
body = """(function (global) {
'use strict';

var W = %d, H = %d, BITS = %d, NMASK = BITS - 1;

/* One entry per deck, bottom first. A deck with no entry falls back
   to the generated tiles, which is how the stack was built before any
   of this existed and is still the fallback if a plate cannot be
   decoded (no canvas, no atob). A board that fails to a blank screen
   is the one failure this renderer has already shipped once. */
var DECKS = [
%s
];

var cache = [], hcache = [];

/*
 * THE VOID THRESHOLD. A plate pixel darker than this is treated as a
 * HOLE IN THE FLOOR rather than as paint, and the deck below shows
 * through it.
 *
 * The owner's idea and it is the right one: a big flat black area
 * reads as a hole punched in cardboard, but the same area with the
 * floor below visible at the bottom of it reads as CAVERNOUS. The
 * stack is already one world with the decks stacked in world space,
 * so this is not an effect -- the thing under the hole really is the
 * next floor down.
 *
 * It also explains the complaint precisely. Measured: level one's
 * black is 364 separate pockets of which the largest holds about a
 * quarter; level two's largest single void holds over two thirds of
 * all its black. The same quantity of darkness reads as SHADOW when
 * it is broken up and as a HOLE when it is one mass, and depth is
 * what turns the mass back into a place.
 */
var VOID_LUM = 13;

function build(deck, make, holes) {
  var d = DECKS[deck];
  if (!d) return null;
  var bin = global.atob ? global.atob(d.data) : null;
  if (!bin) return null;
  var cv = make(W, H);
  var ctx = cv.getContext && cv.getContext('2d');
  if (!ctx) return null;
  var img = ctx.createImageData(W, H), px = img.data, rgb = [], lum = [];
  for (var i = 0; i < d.pal.length; i++) {
    var h = d.pal[i];
    var c = [parseInt(h.slice(1, 3), 16), parseInt(h.slice(3, 5), 16),
             parseInt(h.slice(5, 7), 16)];
    rgb.push(c);
    lum.push(0.299 * c[0] + 0.587 * c[1] + 0.114 * c[2]);
  }
  for (var p = 0, j = 0; p < W * H; p++, j += 4) {
    var ix = bin.charCodeAt(p) & NMASK, c = rgb[ix];
    px[j] = c[0]; px[j + 1] = c[1]; px[j + 2] = c[2];
    px[j + 3] = (holes && lum[ix] < VOID_LUM) ? 0 : 255;
  }
  ctx.putImageData(img, 0, 0);
  return cv;
}

function plate(deck, make) {
  deck = deck || 0;
  if (cache[deck] === undefined) cache[deck] = build(deck, make, false);
  return cache[deck];
}

/* The same plate with its voids punched out, for drawing OVER the
   floor below. Built only when something asks for it. */
function holed(deck, make) {
  deck = deck || 0;
  if (hcache[deck] === undefined) hcache[deck] = build(deck, make, true);
  return hcache[deck];
}

global.PBPlate = {
  W: W, H: H, BITS: BITS, DECKS: DECKS, VOID_LUM: VOID_LUM,
  has: function (d) { return !!DECKS[d || 0]; },
  pal: function (d) { var x = DECKS[d || 0]; return x ? x.pal : []; },
  /* true when this deck's art is a surface rather than a painted
     board, so the renderer must draw the geometry over it */
  material: function (d) { var x = DECKS[d || 0]; return !!(x && x.material); },
  plate: plate, holed: holed
};

})(typeof window !== 'undefined' ? window : globalThis);
""" % (W, H, NCOL, ',\n'.join(decks))

open('pinball-plate.js', 'w').write(HEAD + body)
print('wrote pinball-plate.js  (%d decks)' % len(decks))
