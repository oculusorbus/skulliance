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

    level1-nb5-815x1223.jpg
                          LEVEL 1, REGENERATED AGAINST THE GEOMETRY,
                          and the first version of that board whose
                          rails trace their collision chains.

                          Levels 2 and 3 were always right because they
                          were drawn OVER a render of the table. Level
                          1 was drawn from a description, and measured,
                          its art was not merely offset but internally
                          INCONSISTENT with the table: in one region
                          its painted outer wall needed the art moved
                          DOWN 84px while its painted inlane needed it
                          moved UP 22px. No transform satisfies both,
                          which is why four attempts to move the
                          PHYSICS onto the art each fixed one rail and
                          broke another.

                          Generated against pinball-blueprint.js, then
                          CROPPED TWICE -- never resized.

                          48 ROWS OFF THE BOTTOM. The generator would
                          not leave 864x1152, so the owner composited
                          its output over the previous board to recover
                          the height, giving 864x1259. Measured against
                          the three ports, the board that file should
                          contain occupies its rows -12 to 1211: twelve
                          short at the top, forty-eight surplus at the
                          bottom. The twelve that do not exist are
                          filled by mirroring the top edge.

                          49 COLUMNS OFF THE WIDTH, 24 each side. At
                          864 across for 6.00 world units the art is
                          144 px per unit, while 1223 down for 9.00 is
                          136 -- non-square pixels, which the build's
                          resize turns into ports 6% taller than wide.
                          815 is the width at which the two scales
                          match. Cropping HEIGHT makes that worse, not
                          better; every row removed raises the vertical
                          scale further.

                          CROP, NOT RESIZE, and the owner was right to
                          insist on both. A stretch resamples every row
                          and the build resamples them again on the way
                          to 768x1152 -- two passes of interpolation
                          for what one pass gets. The finished plate's
                          mouth bore measures 66 x 68, ratio 0.971.

                          Every HOLD_NUDGE on this deck was re-measured
                          afterwards: the board moved, so all three
                          did.

    A NOTE ON THE WINDOW, kept because it cost two commits.

                          WHY THE WINDOW CANNOT FIX THE PIXEL ASPECT.
                          This art is 144 px per world unit across and
                          136 down -- non-square -- so its ports come
                          out 6% tall unless something gives. Shrinking
                          the camera window from 9.00 world units to
                          8.4922 makes the two scales match, and it is
                          wrong, because it confuses two different
                          facts about the source:

                            its pixel ASPECT   144 across, 136 down
                            its content RANGE  9.00 world units

                          The generator drew to a guide rendered at
                          864x1152 where 1152 rows covered 9.00 units,
                          so the artwork spans 9.00 units of board.
                          Squeezing that into an 8.4922-unit window
                          compressed every rail upward by 5.6%, which
                          is visible as the ball running well below the
                          painted rails in the lower third.

                          The window can fix the aspect only by
                          breaking the range. Cropping the width fixes
                          the aspect and leaves the range alone, which
                          is why this file is 815 wide and not 864.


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
