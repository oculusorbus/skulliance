#!/usr/bin/env python3
"""
pinball-plate-add.py -- add ONE deck's art to the plate file in place.

    python3 pinball-plate-add.py 3 /path/to/boss-room.png [width height]

pinball-plate-build.py rebuilds every deck from art-source, which is
right when the whole set changes and wrong when one room is being
added: re-quantising three boards that are already correct risks
moving them for no reason, and the diff is 3.9MB of base64 either way.

So this reuses that script's own `one()` -- the same resample, the same
median-cut, the same dark-to-light sort -- and splices the result into
the DECKS array, replacing an existing entry at that index or appending
a new one.

THE SIZE IS AN ARGUMENT because a new room need not cost what a deck
costs. One byte per pixel, base64'd: 768x1152 is 1.1MB of payload and
576x864 is 648KB, and a room whose detail lives in its sprites does not
need the larger one.
"""
import importlib.util, re, sys, textwrap

if len(sys.argv) < 3:
    print(__doc__)
    raise SystemExit(2)

deck = int(sys.argv[1])
src  = sys.argv[2]
size = (int(sys.argv[3]), int(sys.argv[4])) if len(sys.argv) > 4 else None

spec = importlib.util.spec_from_file_location('plb', 'pinball-plate-build.py')
plb  = importlib.util.module_from_spec(spec)
spec.loader.exec_module(plb)                 # safe: it guards on __main__

if size:
    plb.SIZE[deck] = size

cols, packed, med, w, h = plb.one(src, deck)
print('deck %d  %s  %dx%d  median luminance %d' % (deck, src.split('/')[-1], w, h, med))

pal = ',\n      '.join(', '.join("'%s'" % c for c in cols[i:i + 8])
                       for i in range(0, plb.NCOL, 8))
data = ',\n      '.join("'%s'" % l for l in textwrap.wrap(packed, 100))
vl = '' if deck not in plb.VOID else ' vlum: %d,' % plb.VOID[deck]
entry = ("  { material: %s,%s w: %d, h: %d,\n    pal: [\n      %s\n    ],\n"
         "    data: [\n      %s\n    ].join('') }"
         % ('true' if plb.MATERIAL.get(deck) else 'false', vl, w, h, pal, data))

js = open('pinball-plate.js').read()
a = js.index('var DECKS = [')
b = js.index('\n];', a)
body = js[a + len('var DECKS = ['):b]

# Entries start at column 2 with '{ material:' and are comma-separated at
# the top level. Splitting on that marker is exact: the base64 payload
# cannot contain it.
parts = re.split(r'\n(?=  \{ material:)', body.strip('\n'))
parts = [p.rstrip().rstrip(',') for p in parts if p.strip()]
while len(parts) <= deck:
    parts.append('  null')
parts[deck] = entry

out = js[:a] + 'var DECKS = [\n' + ',\n'.join(parts) + js[b:]
open('pinball-plate.js', 'w').write(out)
print('pinball-plate.js now holds %d decks, %.1fMB' % (len(parts), len(out) / 1e6))
