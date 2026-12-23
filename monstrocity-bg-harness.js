/*
 * monstrocity-bg-harness.js -- the theme-art loading rules, LIFTED OUT OF
 * monstrocity.php AND RUN.
 *
 * REPORTED: "Monstrocity background images aren't necessary on mobile.
 * They are generally large and slow down load times and they're not even
 * visible behind the game UI on such a small screen."
 *
 * MEASURED on the live server, and it is worse than the file sizes say:
 * the house theme is 2465x1500, Black Flag 2000x1500 at 3.7MB, Danketsu
 * 2000x2000 -- eleven to fifteen megabytes of DECODED bitmap each, which
 * is width x height x 4 and has nothing to do with how well the PNG
 * compressed. Forty-nine themes carry one. The SAME file is both the body
 * background and the art on every card in the picker.
 *
 * WHY THIS IS RUN RATHER THAN READ. The only thing that keeps a CSS
 * background off the wire is not naming it -- there is no lazy attribute
 * for one, and an element painted over is still fetched and still decoded.
 * So every property that matters here is about WHEN a url is assigned, and
 * a source check cannot see when. The failure is also silent in the worst
 * direction: get it wrong and the pictures still appear, just as slowly as
 * before.
 *
 *   node monstrocity-bg-harness.js
 */
'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('FAIL  ' + what); } }

const src = fs.readFileSync(path.join(__dirname, 'monstrocity.php'), 'utf8');

console.log('the breakpoint is the one the stylesheet already proves');
/*
 * The @media (max-width: 1025px) block gives .game-container
 * min-height:100vh, and its own comment says why: the tray is the
 * full-screen backdrop on mobile, so "no themed body background shows
 * above or around the game". That rule is the PROOF that the picture is
 * invisible below that width -- so the script must skip it at exactly the
 * same number. Two breakpoints, one in CSS and one in JavaScript, leave a
 * band of widths where the background is either skipped and visible or
 * fetched and covered.
 */
const jsBp = /const MC_NARROW_PX = (\d+);/.exec(src);
ok(jsBp, 'the script has no breakpoint constant, so the number is buried in a condition '
       + 'where nothing can compare it with the stylesheet');
/* The media block that makes the tray full-screen. */
let cssBp = null;
const mediaRe = /@media \(max-width: (\d+)px\) \{/g;
let m;
while ((m = mediaRe.exec(src)) !== null) {
  const block = src.slice(m.index, m.index + 4000);
  if (/\.game-container\s*\{[^}]*min-height: 100vh/.test(block)) { cssBp = m[1]; break; }
}
ok(cssBp !== null,
   'the rule that makes the tray a full-screen backdrop could not be found, so this '
 + 'comparison would pass on any number at all');
ok(jsBp && cssBp && jsBp[1] === cssBp,
   'the script skips the background below ' + (jsBp && jsBp[1]) + 'px and the tray only '
 + 'covers it below ' + cssBp + 'px. Between those two widths the background is either '
 + 'missing where it would have been seen, or loaded where nothing can see it');

console.log('\nthe body background is never named on a phone');
/*
 * NEVER SET, rather than set and hidden. There is no way to tell a browser
 * that a background it has been given will be painted over.
 */
const sb = /setBackground\(\) \{[\s\S]*?\n\t\t\t\}/.exec(src);
ok(sb, 'setBackground() could not be found');
const body = sb ? sb[0] : '';
ok(/if \(themeData && themeData\.background && !MC_NARROW\.matches\)/.test(body),
   'setBackground() still assigns the body background at every width, so a phone fetches '
 + 'and decodes a 2000x1500 picture to put it behind an opaque full-screen tray');
ok(/backgroundImage = 'none'/.test(body),
   'the else branch no longer clears the background, so a theme without one keeps whatever '
 + 'the last theme left behind');
/*
 * BOTH LISTENER FORMS, CHECKED SEPARATELY. An alternation over the two
 * passed while the modern one was broken, because the deprecated fallback
 * was still there to match -- caught by mutation. addEventListener is what
 * every current browser uses; addListener is the Safari-under-14 path and
 * is the only one some old iPads have.
 */
ok(/MC_NARROW\.addEventListener\('change'/.test(src),
   'nothing re-evaluates when the window crosses the breakpoint, so rotating a tablet to '
 + 'landscape leaves the background missing where it is now visible, and rotating back '
 + 'leaves a picture loaded behind an opaque panel');
ok(/MC_NARROW\.addListener\(/.test(src),
   'there is no addListener fallback, so an iPad on Safari under 14 -- which has no '
 + 'addEventListener on a media query -- never re-evaluates when it is rotated');

console.log('\nand the picker does not fetch forty-nine of them at once');
ok(/option\.dataset\.bg = /.test(src),
   'the theme card still assigns its background as it is built, so every card in the '
 + 'picker fetches its full-size art immediately -- about sixty megabytes of it, on a '
 + 'screen showing four cards');
ok(!/option\.style\.backgroundImage = `url\(/.test(src),
   'a theme card is still given a background at build time');
ok(/loading="lazy"/.test(src.slice(src.indexOf('option.dataset.bg'), src.indexOf('option.dataset.bg') + 900)),
   'the card logos are not lazy either, so the picker still makes fifty requests before '
 + 'anything is scrolled to');

/*
 * AND THE OBSERVER ITSELF, RUN. Whether a card is painted before it is in
 * view is not visible in the source: the url is in the file either way.
 */
function lift() {
  const a = src.indexOf('const mcCardObs');
  const b = src.indexOf('const themes = [', a);
  return src.slice(a, b);
}
function env(withIO) {
  const observed = [], unobserved = [];
  let cb = null, opts = null;
  const sandbox = { console };
  sandbox.window = sandbox;
  if (withIO) {
    sandbox.IntersectionObserver = function (fn, o) {
      cb = fn; opts = o;
      this.observe = (el) => observed.push(el);
      this.unobserve = (el) => unobserved.push(el);
    };
  }
  vm.createContext(sandbox);
  vm.runInContext(lift(), sandbox);
  return {
    watch: sandbox.mcWatchCard, observed, unobserved,
    fire: (els) => cb(els.map(el => ({ isIntersecting: true, target: el })),
                      { unobserve: (el) => unobserved.push(el) }),
    opts: () => opts
  };
}
const card = (bg) => ({ dataset: bg ? { bg: bg } : {}, style: {} });

console.log('\nnothing is painted until the card is nearly on screen');
let e = env(true);
const cards = [card('a.png'), card('b.png'), card('c.png')];
cards.forEach(e.watch);
ok(cards.every(c => !c.style.backgroundImage),
   'a card was given its background the moment it was built, which is the whole bug: the '
 + 'url is what fetches the picture');
ok(e.observed.length === 3, 'the cards are not being watched, so they never get a background');
e.fire([cards[0]]);
ok(cards[0].style.backgroundImage === 'url(a.png)',
   'a card that scrolled into view did not get its background, so the picker is blank');
ok(!cards[1].style.backgroundImage && !cards[2].style.backgroundImage,
   'one card coming into view painted the others too, so the saving is gone');
/* ONE-SHOT: fifty cards is fifty live entries otherwise. */
ok(e.unobserved.length === 1,
   'a card that has already been painted is still being watched; the picker can hold fifty '
 + 'of them and a background that is set has nothing left to do');
/* The margin is what makes it arrive before the card rather than under the reader. */
ok(e.opts() && parseInt(e.opts().rootMargin, 10) >= 100,
   'the observer has no useful rootMargin, so the art fades in under the reader instead of '
 + 'arriving before the card does');

console.log('\na theme with no art is not watched, and a browser without the observer still works');
e = env(true);
const plain = card(null);
e.watch(plain);
ok(e.observed.length === 0, 'a card with no background art is being watched for one');
e = env(false);
const c2 = card('d.png');
e.watch(c2);
ok(c2.style.backgroundImage === 'url(d.png)',
   'a browser with no IntersectionObserver shows no theme art at all. It should get exactly '
 + 'what it got before -- every background at once, slower and complete; a saving that '
 + 'fails by showing nothing is worse than the problem');

console.log('\n' + (fails ? fails + ' FAILED' : 'all passed'));
process.exit(fails ? 1 : 0);
