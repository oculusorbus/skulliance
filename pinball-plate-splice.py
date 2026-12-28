#!/usr/bin/env python3
"""pinball-plate-splice.py -- rebuild ONE deck's plate entry in place.

    python3 pinball-plate-splice.py 2 art-source/level3-832x1248.jpg

WHY THIS EXISTS. pinball-plate-build.py takes every deck's source at
once and rewrites the whole file, and two of the three sources have
already been lost -- the README says so, and it is why level 1 could
not simply be rebuilt when a higher resolution was asked for. Running
the full build today would therefore DELETE the two decks whose art it
cannot find. One deck's art changing should not cost the other two.

It does not reimplement anything. It executes the build script's
CONFIGURATION AND FUNCTIONS -- everything above `decks = []` -- so
SIZE, CROP, ERASE, MATERIAL, the inpainter and the quantiser are
literally the same objects a full rebuild would use and cannot drift
from them. The cut is at that line because everything below it is the
build's own main: reading argv and writing the file.

(Importing the module instead is what you try first and it is a trap:
the main runs at import time, with an empty argv, and writes a plate
file containing no decks at all.)
"""
import base64, re, sys, textwrap

SRC = 'pinball-plate-build.py'
OUT = 'pinball-plate.js'

text = open(SRC).read()
head = text[:text.index('\ndecks = []')]
B = {}
exec(compile(head, SRC, 'exec'), B)

deck = int(sys.argv[1])
cols, packed, med, w, h = B['one'](sys.argv[2], deck)
pal = ',\n      '.join(', '.join("'%s'" % c for c in cols[i:i + 8])
                       for i in range(0, B['NCOL'], 8))
data = ',\n      '.join("'%s'" % l for l in textwrap.wrap(packed, 100))
vl = '' if deck not in B['VOID'] else ' vlum: %d,' % B['VOID'][deck]
entry = ("  { material: %s,%s w: %d, h: %d,\n    pal: [\n      %s\n    ],\n"
         "    data: [\n      %s\n    ].join('') }"
         % ('true' if B['MATERIAL'].get(deck) else 'false', vl, w, h, pal, data))

s = open(OUT).read()
starts = [m.start() for m in re.finditer(r"\n  \{ material: ", s)]
if deck >= len(starts):
    raise SystemExit('deck %d is not in %s (%d decks)' % (deck, OUT, len(starts)))
end = starts[deck + 1] if deck + 1 < len(starts) else s.index("\n];", starts[deck])
# A MIDDLE DECK'S ENTRY IS FOLLOWED BY A COMMA, and `end` points at the
# next entry's own newline, so the comma that separated them is inside
# the region being replaced. Splicing deck 1 without putting it back
# produced two object literals side by side and a plate file that would
# not parse.
tail = ',' if deck + 1 < len(starts) else ''
open(OUT, 'w').write(s[:starts[deck]] + "\n" + entry + tail + s[end:])
print('deck %d rebuilt  %dx%d  median luminance %d  payload %.0f KB'
      % (deck, w, h, med, len(packed) / 1024))
