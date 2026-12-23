/*
 * monstrocity-bg-harness.js -- when the themed backdrop is fetched.
 *
 * REPORTED: "Monstrocity background images aren't necessary on mobile.
 * They are generally large and slow down load times and they're not even
 * visible behind the game UI on such a small screen." And then, narrowing
 * it after I went too far: "the themes can show on the selector screen,
 * just not as the background image on the game for mobile."
 *
 * MEASURED on the live server, and worse than the file sizes say: the
 * house theme is 2465x1500, Black Flag 2000x1500 at 3.7MB, Danketsu
 * 2000x2000 -- eleven to fifteen megabytes of DECODED bitmap each, which
 * is width x height x 4 and has nothing to do with how well the PNG
 * compressed. Forty-nine themes carry one, and the SAME file is both the
 * in-game backdrop and the art on every card in the picker.
 *
 * WHY THIS IS RUN RATHER THAN READ. The only thing that keeps a CSS
 * background off the wire is NOT NAMING IT -- there is no lazy attribute
 * for one, and an element painted over is still fetched and still decoded.
 * So the whole property is about which widths name the url, and the
 * failure is silent in the worst direction: get it wrong and the page
 * still looks right, just as slow as before.
 *
 *   node monstrocity-bg-harness.js
 */
'use strict';
const fs = require('fs');
const path = require('path');

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('FAIL  ' + what); } }

const src = fs.readFileSync(path.join(__dirname, 'monstrocity.php'), 'utf8');

console.log('the breakpoint is the one the stylesheet already proves');
/*
 * The @media (max-width: 1025px) block gives .game-container
 * min-height:100vh, and its own comment says why: the tray is the
 * full-screen backdrop on mobile, so "no themed body background shows
 * above or around the game". That rule is the PROOF the picture is
 * invisible below that width -- so the script must skip it at exactly the
 * same number. Two breakpoints, one in CSS and one in JavaScript, leave a
 * band of widths where the backdrop is either skipped and visible or
 * fetched and covered.
 */
const jsBp = /const MC_NARROW_PX = (\d+);/.exec(src);
ok(jsBp, 'the script has no breakpoint constant, so the number is buried in a condition '
       + 'where nothing can compare it with the stylesheet');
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
   'the script skips the backdrop below ' + (jsBp && jsBp[1]) + 'px and the tray only '
 + 'covers it below ' + cssBp + 'px. Between those two widths the backdrop is either '
 + 'missing where it would have been seen, or loaded where nothing can see it');

console.log('\nthe in-game backdrop is never named on a phone');
/*
 * NEVER SET, rather than set and hidden. There is no way to tell a browser
 * that a background it has been handed will be painted over.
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
 * was still there to match -- caught by mutation.
 */
ok(/MC_NARROW\.addEventListener\('change'/.test(src),
   'nothing re-evaluates when the window crosses the breakpoint, so rotating a tablet to '
 + 'landscape leaves the backdrop missing where it is now visible, and rotating back '
 + 'leaves a picture loaded behind an opaque panel');
ok(/MC_NARROW\.addListener\(/.test(src),
   'there is no addListener fallback, so an iPad on Safari under 14 -- which has no '
 + 'addEventListener on a media query -- never re-evaluates when it is rotated');

console.log('\nand the selector still paints every card as it is built');
/*
 * THE OWNER'S CALL, after I deferred these: "the themes can show on the
 * selector screen, just not as the background image on the game for
 * mobile." The selector is where the art is the POINT -- it is how
 * somebody picks a theme -- so it is not a place to trade instant for
 * cheap. Pinned here so a later tidy-up does not quietly take it away
 * again.
 *
 * WORTH KNOWING, AND NOT A BUG: forty-nine of those same 2000x1500 files
 * are what the picker loads, which is the bulk of this page. If it ever
 * has to be lighter the answer is a SMALLER FILE -- lib/image-thumb.php,
 * the way the realms theme cards were done -- and not a later one.
 */
ok(/option\.style\.backgroundImage = `url\(\$\{backgroundUrl\}\)`/.test(src),
   'the theme cards no longer paint their art as they are built. The selector is where the '
 + 'art is the whole point, and deferring it there was asked to be undone');
ok(!/option\.dataset\.bg/.test(src),
   'the selector is parking its art on the element instead of showing it');
ok(!/IntersectionObserver/.test(src),
   'the deferred-loading machinery is still in the file with nothing using it');

console.log('\n' + (fails ? fails + ' FAILED' : 'all passed'));
process.exit(fails ? 1 : 0);
