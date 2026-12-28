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

    level3-832x1248.jpg   level 3, drawn over a render of the engine's
                          own geometry, so the lane walls, the orbit
                          rail with its flare, the slings and the posts
                          are all in register. Tone-matched to level 1
                          at build time (TONE in the build script) and
                          its painted flipper bats dimmed out (ERASE).

    level3-skull-1024.jpg
    level3-skull-hurt-1024.jpg
                          the Warden, clean and burning. Cut to sprites
                          by hand, both from ONE frame -- x 184..838,
                          y 41..960 of the 1024 square -- so the two
                          states register. Cut to their own bounding
                          boxes they do not: the damaged one is 56px
                          wider where the fire sprays past the temples.

    level2-832x1248.jpg   level 2, and it was NEVER LOST -- this file
                          said it was and this file was wrong. The
                          owner had the original; it arrived when the
                          Gallery was the last floor still running at
                          192x288 and reading soft beside the other
                          two. Needs no crop: measured against the
                          geometry its lane walls land on columns 50
                          and 713 of a wanted 51 and 717, and every
                          rail, sling and apron line traces the
                          collision chains. Tone-matched to level 1
                          and its painted bats dimmed, both at build
                          time.

To rebuild ONE deck, which is what you almost always want:

    python3 pinball-plate-splice.py 2 art-source/level3-832x1248.jpg

The full build takes every deck's source at once and rewrites the whole
file:

    python3 pinball-plate-build.py <level1> <level2> <level3>

**It will delete level 2.** That source is gone and the full build has
no way to carry a deck it was not handed. The splice exists for exactly
that reason -- it executes the build script's own configuration and
functions, so SIZE, CROP, ERASE, TONE and the quantiser are the same
objects a full rebuild would use and cannot drift from them.

`SIZE` sets the per-deck output resolution. All three decks are
768x1152 now, which is 1.1MB of plate each and a 3.9MB file. That is
the whole cost of the art and it is worth knowing before a fourth
floor is added: the payload is one byte per pixel and grows with area.

`TONE` matches a deck's luminance histogram onto another deck's.
Level 2 uses it; level 3 does NOT, because it is a deliberately harder
print and the match measured 7.3 edge hardness down to 5.7. `VOID`
sets a deck's own hole threshold instead, which is how level 3 keeps
its exposure without the renderer punching two thirds of it away.
