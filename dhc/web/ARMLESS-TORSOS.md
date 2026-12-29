# Armless torso variants — what to export

Each torso is drawn with its own arms, so an Augmented Arms trait overlays a
limb that is already there. There is no way to separate them in code (the arms
are as thick as the body), so these need hand-editing against the layered source.

## Where they go

```
web/1000/torso-noarms/<slug>.png     1000 x 1000
web/250/torso-noarms/<slug>.png       250 x 250
```

Same filename as the torso it replaces. The sandbox checks **per torso** — drop
in one and it works immediately for that torso, with the rest unaffected. The
draw-order readout says `armless` or `arms underneath` so you can see which
version is being used.

It is only substituted when an Arms trait is selected. With no arms chosen the
normal torso is used, so these never need to look right on their own.

## Export settings

- **PNG with transparency.** Erased arms must be fully transparent, not white.
- **Do not move or resize anything** — the remaining body must sit exactly where
  it does in the original, or it will drift against every other layer.
- 1000×1000 and 250×250, both from the full-resolution source.
- PNG-8 / 256 colours is what the rest of the set uses and is visually
  indistinguishable here — but plain PNG-24 is fine too, it is just larger.

## The 25 files

Ordered by how much it matters: the first group is used most often in the minted
collection, so they are worth doing first.

```
amplified-dreadnought.png
bone-robot.png
c-4589-mechanic.png
c38.png
c73.png
cyber-venom-predator.png
data-explorer.png
dh-alien-punk.png
dh-cop.png
dh-cop-2.png
dynamo.png
golden-cyborg.png
inferno-wasp-guardian.png
mk100.png
mk200.png
nebula-demon.png
planet-8tz-specter.png
planet-p-386-punk.png
red-cyborg.png
silver-cyborg.png
skeletal-robot.png
t39-planet-alien-flesh.png
v12-raider.png
virtual-raider.png
zx350-centinel.png
```

## Which arm traits actually need this

Measured across all 25 torsos — how much torso arm still shows after the arm
trait is applied:

| arm trait | leftover | note |
|---|---|---|
| *14 full-pair traits* | 10–23% | reads as armour over a limb; lowest priority |
| head-chopper | 41% | single arm, left only |
| infested-robo-limb | 49% | single arm, left only |
| perforator-arm-replacement | 89% | single arm, right only |

The three single-arm traits are the ones that look wrong today, and no armless
torso fully fixes them — they replace one arm, so the opposite arm should
*stay*. If you want those to work properly they need a left-only and
right-only variant as well, which is why they are worth deciding on separately
rather than exporting 75 files up front.

## Full resolution, for minting

The platform runs on the 1000px art and that is where these edits were made.
Minting wants the 2500px originals, which have no armless versions.

`php dhc/armless-stamp.php` builds them. It lifts the cut from the
hand-edited 1000px file as an alpha mask, scales the mask to 2500, and applies
it to the original. **The edit is not redone and the art is never upscaled** --
the same shape is stamped onto better pixels, so the body keeps its own
full-resolution line work and its own crisp silhouette. Only the cut line
itself is resampled, and the result's alpha is the original's alpha multiplied
by the mask, so a slightly soft mask can erase but never spread.

Output: `dhc/mint/torso-noarms/`, named after the **source** file so it sits
beside the originals it came from. `_originals` is read-only on purpose and
nothing writes into it.

Flags: `--dry` to report without writing, `--only=slug` for one, `--out=dir`
to put them somewhere else.

Re-run it whenever a torso's 1000px armless edit changes or a new torso lands.

### Two traps it already walks around

- **Palette PNGs.** Most web art is PNG-8, where `imagecolorat()` returns a
  palette index rather than a colour. Reading it as RGBA reports every pixel
  as changed and none as erased.
- **Shared filenames.** `_originals/Heads` and `_originals/Torsos` both hold
  `C73.png`, `Mk200.png`, `Golden_Cyborg.png` and five more -- the same
  character drawn as a head and as a body. Resolving a torso's source by
  filename alone picks up the **head** for eight of the thirty-two. The search
  order is category-first and that is the whole defence.

### Checked against the hand edits

Each output was scaled back to 1000 and its silhouette compared with the edit
it came from. All 27 land within 2.3%, and the four tees -- which are straight
copies of hand-drawn 2500px armless art, not stamped -- sit at 0.5%, so that is
the resampling noise floor rather than error.

### Measured against hand-drawn truth

`damaged-dh-cop-1` was drawn armless at full resolution **after** the stamper
was written, which made it the one case where a stamped file and a real one
both existed. Stamped from the 1000px plate and compared with the hand-drawn
2500px file:

- silhouette difference **0.53%** -- the same noise floor as the copied tees
- colour difference where both are solid **0.000%**

The zero is the part worth keeping: colour comes from the original and is never
touched, so a stamp can only ever get the *edge* slightly wrong, never the art.
It is copied rather than stamped now, because 0.53% of nothing beats 0.53% of
something.

### Still outstanding

- The three single-arm traits (`head-chopper`, `infested-robo-limb`,
  `perforator-arm-replacement`) still want left-only and right-only torso
  variants, as described above. The stamper will build those too once the
  1000px edits exist -- point `--out` at a different folder.
