# Source art for the pinball plates

The board art is shipped as indexed bytes in `pinball-plate.js`, built
by `pinball-plate-build.py`. That build is lossy and one-way, so the
SOURCES live here -- the previous set was lost, which is why level 1
could not simply be rebuilt at a higher resolution when it was asked
for.

Images are normally never committed to this repo (they deploy by FTP).
These are the exception, deliberately: they are build inputs, not page
assets, and losing them again costs far more than the few hundred KB.

    level1-832x1248.jpg   level 1, redrawn at 832x1248 by Grok from the
                          192x288 original. Verified against the shipped
                          plate: the centre hole sits within 1.0 px and
                          the crypt hole within 0.2 px at plate scale,
                          so the physics still lines up.

To rebuild:

    python3 pinball-plate-build.py <level1> <level2> <level3>

`SIZE` in that script sets the per-deck output resolution. It is
192x288 for every deck today; a deck only deserves more when its source
has more, because the payload is one byte per pixel and grows with area.
