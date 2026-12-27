/*
 * pinball-sprites.js -- the bat and the ball, cut out of the board art.
 *
 * THESE ARE NOT DRAWN SHAPES. They are the actual pixels of the
 * painting, lifted from the source image at the position the physics
 * says the object occupies, so a flipper is made of the same material
 * as the rail beside it and cannot drift out of style with it.
 *
 * THERE IS ONE BAT AND THE RIGHT ONE IS ITS MIRROR. Cutting both out
 * of the art gave two sprites that did not match -- the right one lost
 * its pivot ring to the flood fill and came out a ragged taper, "the
 * right bat has been truncated, the circle of the piston is blown
 * out". They are mirror images in the painting, so mirroring is both
 * smaller and the only way they are guaranteed to agree.
 *
 * Everything the renderer needs to place them is measured, not
 * eyeballed. `piv` is where the hinge sits INSIDE the sprite, derived
 * from the flipper's own pivot in world units; `rest` is the angle the
 * bat was painted at, so drawing at any other angle is a rotation of
 * exactly (current - rest).
 *
 * SRCW is the width of the art in pixels for six world units, which is
 * the only number needed to scale a sprite to any buffer size.
 *
 * Data URLs rather than image files for the same reason the plate is
 * a .js: this repo deploys its pages by FTP and carries no images, so
 * a board that 404s is a blank table.
 */
(function (global) {
'use strict';

var SRCW = 1333.000000;

var S = {
  batL: { piv: [42, 45], src: [
      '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',
      'RK5CYII='
    ].join('') },
  ball: { piv: null, src: [
      'iVBORw0KGgoAAAANSUhEUgAAADIAAAAzCAYAAADVY1sUAAANgUlEQVR4nO1aWaxdVRn+1p7PPffeXkw6QMGIAxiBGAw0ItJQRDFq',
      'agkKGCTBiCbGhDd988H45JuJ8QHFxIEYmWSyhMEIicGEgPogJpAiD4aYtulw6T3THtZa5vv/tc45ty3lthDUhN2snnPP2Xvt9f3D',
      '93/r3wd49/jfOszbPeH7t2/2xgPGzKbWt2b6mfce+1478Lbe27wdk/zw+9/1KyubYG0L5y2stXDOy4L5nq8cvJkH4JyDsw7Wepg0',
      'wfd+8KO3vA5zphfevOdab63DFVd8HMublrGyaQkdgTiHruvklSD4niDiwffzQJIsAb92Dnj11Vfx4zt/c0ZrOqOLvnPHrX4ybjAc',
      'jvCpa3dheXkJ/f4CrFUATdMEEC3aluAIhF5RINZZcY3zHmmiQIxJsW/fPhw4eBA/++XDp72u7HROvv2WPb7f7+HIoUNoW4u6bnDw',
      'wH7U4xGalU3oWgXC8KIn4uCRcMF8Ez0iXvFAYkLoGaytrWE0HOIzOy/1eVlg71PPbRhQstET91y30zNXTVhUmibIsxReFmThQ07M',
      'jxheOjo42839raNr1WvqOSfXZVkmnvrS7qtnMfkmx4YQf/qTl/mLL/kIzjl7KxYXFzAaDeA6C9u2+NAFF2Ch38fSpmVdrHewzmEy',
      'HmM8HuLYsUFIfvUMj7hg5oXtrFzD6Dtw4IB4ZTxpUBYFqqrCZFzjp796yLzl0Prszh3+rLNWcPa2bThn2xYsLvUFCBfAsGGi84a9',
      'qoRz2TQHEm/hbIMsSQBnmSEyn5+jY/kqAYw3SGFQlaV4tyxKlGWJXq+HSdXg21//sv/Jz+8zZwzkjm/e4g/uPwgC2bplM7Zs2Yyl',
      'xT5GYyZ2ALK8hDzP5cbeO9obZDNvO7RNjSw1cNZIDPu5pRAM84KvGt8GRZHD+4oQZb6FhQVUZYssTXHTF6/x9zz8R3PaOXLHN27x',
      'tFiWpSjLQiaNg5aK7wkiTdN117Lw6UiFkY4/YrJ7b+fO95J3nMvQS4muOc9TAdirCtx0/bX+tIB862s3+rZr0LS1xD0tz1eNdTu7',
      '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'
    ].join('') }
};

var REST = -0.49700000000000005;
var imgs = {}, ready = {};

function img(name) {
  if (imgs[name]) return imgs[name];
  if (!global.Image) return null;
  var i = new global.Image();
  i.onload = function () { ready[name] = true; };
  i.src = 'data:image/png;base64,' + S[name].src;
  imgs[name] = i;
  return i;
}

global.PBSprite = {
  SRCW: SRCW,
  REST: REST,
  /* pixels of source art per world unit */
  perUnit: function () { return SRCW / 6; },
  get: function (name) {
    var i = img(name);
    return (i && ready[name]) ? i : null;
  },
  pivot: function (name) { return S[name].piv; },
  /* warm them so the first frame is not the one that misses */
  preload: function () { img('batL'); img('ball'); }
};

})(typeof window !== 'undefined' ? window : this);
