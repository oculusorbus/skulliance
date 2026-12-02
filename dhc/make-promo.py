#!/usr/bin/env python3
"""
make-promo.py -- the Discord card grid announcing a trait delivery.

    python3 dhc/make-promo.py                      # writes dhc/promo.png
    python3 dhc/make-promo.py --out /tmp/x.png

WHY A SCRIPT AND NOT A ONE-OFF. The first of these was made by hand and the
second had to match it from a screenshot. The layout is the same every
delivery and only the trait list changes, so the list lives in TRAITS below
and everything else is derived.

ART COMES FROM web/1000, NOT THE DELIVERY FOLDER, deliberately: the promo
should show exactly what the platform serves. If a piece looks wrong here it
looks wrong in the sandbox too, which makes this a cheap last check before an
announcement goes out.

The checkerboard behind each piece is the same convention the assembler uses
for transparency -- these are cutouts, and on a flat panel a dark piece reads
as a hole.
"""
import os, sys
from PIL import Image, ImageDraw, ImageFont

HERE = os.path.dirname(os.path.abspath(__file__))
WEB  = os.path.join(HERE, 'web', '1000')

# SOUL HARVESTER GETS TWO PANES, one per half. They are tethered -- neither
# is ever obtained without the other, and the strap is ALIASed onto the
# weapon so it has no rarity of its own -- but the sheet is a promo and two
# panes fill the grid evenly where seven left a gap. The pair reads as what
# it is because the panes sit next to each other.
#
# A card takes LAYERS rather than a slug so a composite CAN be drawn as one
# piece when that is wanted; the other six pairs in LAYER-MANIFEST.json would
# use it. Layers draw in the order given, which is their z-order minus the
# torso that normally sits between them.
#
# (layers, display name, category label, tier)
TRAITS = [
    ([('torso', 'black-red-skulliance-tee')],    'Black Red Skulliance Tee',    'torso',     'MYTHIC'),
    ([('torso', 'black-white-skulliance-tee')],  'Black White Skulliance Tee',  'torso',     'MYTHIC'),
    ([('torso', 'red-black-skulliance-tee')],    'Red Black Skulliance Tee',    'torso',     'LEGENDARY'),
    ([('torso', 'yellow-black-skulliance-tee')], 'Yellow Black Skulliance Tee', 'torso',     'LEGENDARY'),
    ([('headgear', 'mycelium-messiah')],         'Mycelium Messiah',            'headgear',  'MYTHIC'),
    ([('weapon', 'soul-harvester')],             'Soul Harvester',              'weapon',    'MYTHIC'),
    ([('weapon', 'soul-harvester-strap')],       'Soul Harvester Strap',        'weapon',    'MYTHIC'),
    ([('companion', 'tardigrade-tank')],         'Tardigrade Tank',             'companion', 'MYTHIC'),
]
TITLE    = 'SEVEN NEW TRAITS'
SUBTITLE = 'DHC2 Fighters   ·   drawn by Maxingo   ·   in the pool now'

BG        = (13, 27, 46)
CARD      = (22, 39, 60)
RULE      = (30, 49, 72)
WHITE     = (255, 255, 255)
SUBTLE    = (143, 160, 179)
CATEGORY  = (125, 141, 160)
TIER_COL  = {'LEGENDARY': (224, 163, 32), 'MYTHIC': (255, 61, 139)}
CHECK_A, CHECK_B = (42, 42, 42), (52, 52, 52)

PER_ROW = 4
CARD_W, ART_H = 400, 400
PAD, GAP      = 46, 22
ACCENT_H      = 4
LABEL_H       = 96

BOLD = '/System/Library/Fonts/Supplemental/Arial Bold.ttf'
REG  = '/System/Library/Fonts/Supplemental/Arial.ttf'
def font(path, size):
    try:    return ImageFont.truetype(path, size)
    except Exception: return ImageFont.load_default()

F_TITLE = font(BOLD, 62)
F_SUB   = font(REG,  23)
F_NAME  = font(BOLD, 23)
F_META  = font(BOLD, 15)


def checker(w, h, square=16):
    """The transparency grid. A cutout on a flat panel reads as a hole."""
    im = Image.new('RGB', (w, h), CHECK_A)
    d  = ImageDraw.Draw(im)
    for y in range(0, h, square):
        for x in range(0, w, square):
            if (x // square + y // square) % 2:
                d.rectangle([x, y, x + square - 1, y + square - 1], fill=CHECK_B)
    return im


def rows(items, per):
    return [items[i:i + per] for i in range(0, len(items), per)]


def main():
    out = '/tmp/promo.png'
    if '--out' in sys.argv:
        out = sys.argv[sys.argv.index('--out') + 1]
    else:
        out = os.path.join(HERE, 'promo.png')

    grid     = rows(TRAITS, PER_ROW)
    card_h   = ART_H + ACCENT_H + LABEL_H
    width    = PAD * 2 + PER_ROW * CARD_W + (PER_ROW - 1) * GAP
    head_h   = 190
    height   = head_h + len(grid) * card_h + (len(grid) - 1) * GAP + PAD

    im = Image.new('RGB', (width, height), BG)
    d  = ImageDraw.Draw(im)

    d.text((PAD, 44), TITLE, font=F_TITLE, fill=WHITE)
    d.text((PAD + 4, 122), SUBTITLE, font=F_SUB, fill=SUBTLE)
    d.line([(PAD, head_h - 28), (width - PAD, head_h - 28)], fill=RULE, width=2)

    y = head_h
    for row in grid:
        # A short last row is centred, the way the five-trait sheet was.
        span = len(row) * CARD_W + (len(row) - 1) * GAP
        x    = (width - span) // 2
        for layers, name, cat, tier in row:
            d.rectangle([x, y, x + CARD_W - 1, y + card_h - 1], fill=CARD)

            art = checker(CARD_W, ART_H)
            for lcat, lslug in layers:
                src = os.path.join(WEB, lcat, lslug + '.png')
                if not os.path.exists(src):
                    ImageDraw.Draw(art).text((16, 16), 'missing: ' + src, fill=(255, 80, 80))
                    continue
                piece = Image.open(src).convert('RGBA').resize((ART_H, ART_H), Image.LANCZOS)
                art.paste(piece, ((CARD_W - ART_H) // 2, 0), piece)
            im.paste(art, (x, y))

            ay = y + ART_H
            d.rectangle([x, ay, x + CARD_W - 1, ay + ACCENT_H - 1], fill=TIER_COL[tier])

            d.text((x + 18, ay + 26), name, font=F_NAME, fill=WHITE)
            d.text((x + 18, ay + 62), tier, font=F_META, fill=TIER_COL[tier])
            cw = d.textlength(cat.upper(), font=F_META)
            d.text((x + CARD_W - 18 - cw, ay + 62), cat.upper(), font=F_META, fill=CATEGORY)

            x += CARD_W + GAP
        y += card_h + GAP

    im.save(out)
    print(f'wrote {out}  {im.size[0]}x{im.size[1]}')


if __name__ == '__main__':
    sys.exit(main())
