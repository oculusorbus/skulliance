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
SIZE = {0: (768, 1152), 1: (768, 1152), 2: (768, 1152)}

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
# EMPTY, AND LEVEL 2'S ENTRY IS GONE ON PURPOSE. It used to crop six
# pixels off that board's right edge, because the 192x288 source it had
# then stopped short of its own frame. The owner still had the original
# -- the README said it was lost and the README was wrong -- and at
# 832x1248 it needs no crop at all: measured against the geometry, its
# lane walls land on columns 50 and 713 of a wanted 51 and 717, and
# every rail, hook, sling and apron line traces the collision chains.
CROP = {}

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
    # Level 2's painted bats, re-measured on the full-resolution source.
    # This pair has a proper pivot ring at the inboard end, so the
    # capsule starts there rather than at the taper.
    1: [
        ('cap', 257, 890, 344, 940, 19, 11),
        ('cap', 511, 890, 424, 940, 19, 11),
    ],

    # Level 3's painted bats, in its own 768x1152 frame. Third board,
    # third set of painted flippers. The grain around them is a swirl
    # rather than a rib, but they sit on near-black on every side, so
    # interpolating across a row pulls black in from both and the void
    # simply gets wider -- the easy case the note above describes.
    2: [
        # A CAPSULE, DIMMED, NOT A RECTANGLE INTERPOLATED ACROSS.
        # Interpolating these pulled the apron rail sideways into a
        # 140px streak and left a flat block with four visible corners:
        # the grain here is a diagonal swirl, so there is no axis that
        # is the grain. The bats also run within a few pixels of the
        # apron rail at their inboard ends, so no rectangle can hold
        # one without holding part of the other.
        #
        # Multiplying a feathered capsule down to the surround has
        # neither problem. It has no edge to see, it cannot smear
        # because it moves nothing, and where it does overlap the rail
        # it only shades it.
        # Fourth board, fourth set of painted flippers. Re-measured
        # for this one: the pair runs from (222, 962) to (328, 1018).
        ('cap', 222, 962, 328, 1018, 18, 11),
        ('cap', 546, 962, 440, 1018, 18, 11),
    ],
}


def dimcap(im, x0, y0, x1, y1, r, feather):
    """Multiply a feathered capsule down to the surrounding tone.

    For a painted object that has to go but sits on a grain no
    interpolation can follow. Nothing is moved and nothing is
    reconstructed; the thing is simply put back into shadow, which is
    what the rest of that part of the board already is.
    """
    px = im.load()
    dx, dy = x1 - x0, y1 - y0
    L2 = float(dx * dx + dy * dy) or 1.0
    lo = int(min(y0, y1) - r - feather), int(max(y0, y1) + r + feather)
    cols = range(max(0, int(min(x0, x1) - r - feather)),
                 min(im.width, int(max(x0, x1) + r + feather) + 1))
    for y in range(max(0, lo[0]), min(im.height, lo[1] + 1)):
        for x in cols:
            t = ((x - x0) * dx + (y - y0) * dy) / L2
            t = 0.0 if t < 0 else (1.0 if t > 1 else t)
            d = ((x - (x0 + dx * t)) ** 2 + (y - (y0 + dy * t)) ** 2) ** 0.5
            if d >= r + feather:
                continue
            a = 1.0 if d <= r else (r + feather - d) / float(feather)
            k = 1.0 - 0.90 * a
            px[x, y] = tuple(int(v * k) for v in px[x, y])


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
# AND NOTHING IS A MATERIAL ANY MORE. Level 3 got a painted board of
# its own, traced from the engine's own render, so the lane walls, the
# orbit rail with its flare, the slings and the posts are all in the
# painting and in register with the geometry -- which is the condition
# the Pit has always met and the reason it is plated.
MATERIAL = {}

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

# Decks whose art is tone-matched to another deck's, by index.
#
# "Treat it up to make it fit with the other levels." Level 3 came back
# from the generator two and a half stops under level 1: median
# luminance 2 against 11, and 73% of the board below the renderer's
# void threshold against level 1's 54%.
#
# That second number is not a matter of taste. A plate pixel darker
# than VOID_LUM is treated as a HOLE and the floor below is drawn
# through it, which is what stops a big black mass reading as a hole
# punched in cardboard. At 73% the whole board was a hole: level 2
# showed through the entire playfield, scaled and dimmed, and level 3
# was a ghost over the top of it.
#
# So the curve is MATCHED rather than guessed: the source's luminance
# histogram is mapped onto the reference deck's, and the mapping is
# applied to RGB as a GAIN so the hue survives it. Level 1 is the
# reference because it is the board the owner has been playing.
# EMPTY, AND THE VAULT'S REMOVAL IS THE POINT. Its first painting came
# back two and a half stops under the Pit and had to be lifted onto the
# Pit's curve or the void threshold ate it. Its replacement is a
# deliberately HARDER print -- "making the last level look more retro
# so that we could leave the other two stages alone" -- and measured, a
# histogram match costs that board its edge hardness, 7.3 down to 5.7.
# It keeps its own exposure, and VOID below is what adapts instead.
# LEVEL 2 IS MATCHED TO LEVEL 1, and seeing the three side by side is
# what settled it. At full resolution that board measures median
# luminance 48 against the Pit's 11 and the Vault's 2 -- a pale grey
# board between two near-black ones, which is what "the level 2
# background feels the most out of place" was actually looking at. The
# resolution was the thing you notice second.
#
# It costs edge hardness, 9.3 down toward the Pit's 5.9, and that is
# the right trade HERE: the Gallery is the floor between the other
# two, not the one whose brief is crispness.
#
# The Vault is NOT matched, for exactly that reason -- a deliberately
# harder print, where the same match measured 7.3 down to 5.7.
TONE = {1: 0}

REF = {0: 'art-source/level1-832x1248.jpg'}

# Per-deck void threshold, written into the plate and read by the
# renderer. A pixel darker than this is a hole with the floor below
# drawn through it, and the default 13 was set against the Pit.
#
# The Vault's retro print has more true black AND brighter highlights,
# so 13 punched 65.7% of it away. 4 gives 54.1%, which is where the Pit
# sits and where the Vault's own first painting landed after it was
# lifted -- the same amount of floor showing through, bought without
# touching a pixel of the art.
VOID = {2: 4}


def tone_match(im, ref_path):
    """Map this image's luminance distribution onto the reference's."""
    ref = Image.open(ref_path).convert('L').resize(im.size, Image.LANCZOS)
    src = im.convert('L')

    def cdf(g):
        h = g.histogram()[:256]
        n = float(sum(h))
        out, run = [], 0
        for v in h:
            run += v
            out.append(run / n)
        return out

    cs, cr = cdf(src), cdf(ref)
    lut, j = [], 0
    for i in range(256):
        while j < 255 and cr[j] < cs[i]:
            j += 1
        lut.append(j)

    sp, p = src.load(), im.load()
    for y in range(im.height):
        for x in range(im.width):
            a = sp[x, y]
            b = lut[a]
            if a == b:
                continue
            # a GAIN, not a replacement: scaling all three channels by
            # the same factor moves the tone and leaves the hue alone.
            # Below a few counts there is no ratio to take, so the lift
            # is added flat and the pixel is grey anyway.
            c = p[x, y]
            if a >= 4:
                k = b / float(a)
                p[x, y] = tuple(min(255, int(v * k + 0.5)) for v in c)
            else:
                p[x, y] = tuple(min(255, v + b - a) for v in c)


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
    if deck in TONE:
        tone_match(im, REF[TONE[deck]])
    for box in ERASE.get(deck, []):
        if box[0] == 'cap':
            dimcap(im, *box[1:])
        else:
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
    vl = '' if n not in VOID else ' vlum: %d,' % VOID[n]
    decks.append("  { material: %s,%s w: %d, h: %d,\n    pal: [\n      %s\n    ],\n    data: [\n      %s\n    ].join('') }"
                 % ('true' if MATERIAL.get(n) else 'false', vl, dw, dh, pal, data))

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
  /*
   * EACH DECK IS ITS OWN SIZE, and the height is called ph because the
   * palette loop below declares `var h` for a hex colour. A height
   * named h is silently reassigned to "#1a1a1a" before the pixel loop
   * reads it, pw * ph becomes NaN, `p < NaN` is false, the loop never
   * runs and the board renders pure black -- with nothing thrown, the
   * canvas the right size, and build() returning in four milliseconds
   * looking perfectly healthy. It cost an evening.
   *
   * It is repeated HERE because this template writes that file: the
   * fix was made in the output and not in the thing that generates it,
   * so the next full rebuild would have put the bug straight back.
   */
  /*
   * AND THE VOID THRESHOLD IS THE BOARD'S, NOT THE RENDERER'S.
   *
   * A pixel darker than this is a HOLE and the floor below is drawn
   * through it, and 13 was chosen against the Pit's exposure. Give a
   * floor a harder print -- more true black, brighter highlights --
   * and the same number punches two thirds of it away.
   *
   * The alternative was to reshape the ART to fit the constant, which
   * is what the Vault's first painting had done to it. Measured, a
   * histogram match to the Pit drops that floor's edge hardness from
   * 7.3 to 5.7: it buys the tone by spending the crispness, which on
   * the floor whose whole brief is "more retro" is the one thing not
   * to spend. A threshold is a property of the board's exposure. It
   * belongs to the board.
   */
  var pw = d.w || W, ph = d.h || H;
  var vl = (d.vlum === undefined) ? VOID_LUM : d.vlum;
  var cv = make(pw, ph);
  var ctx = cv.getContext && cv.getContext('2d');
  if (!ctx) return null;
  var img = ctx.createImageData(pw, ph), px = img.data, rgb = [], lum = [];
  for (var i = 0; i < d.pal.length; i++) {
    var h = d.pal[i];
    var c = [parseInt(h.slice(1, 3), 16), parseInt(h.slice(3, 5), 16),
             parseInt(h.slice(5, 7), 16)];
    rgb.push(c);
    lum.push(0.299 * c[0] + 0.587 * c[1] + 0.114 * c[2]);
  }
  for (var p = 0, j = 0; p < pw * ph; p++, j += 4) {
    var ix = bin.charCodeAt(p) & NMASK, c = rgb[ix];
    px[j] = c[0]; px[j + 1] = c[1]; px[j + 2] = c[2];
    px[j + 3] = (holes && lum[ix] < vl) ? 0 : 255;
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
