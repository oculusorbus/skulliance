/*
 * nav-trace-sim-harness.js -- the reporter, LIFTED OUT OF header.php AND RUN.
 *
 * The PHP harness beside this one can only check that the lines are there.
 * Every bug this recorder can have is a bug in what it DECIDES: reporting
 * a link that worked, reporting every reload, never reporting the back
 * navigation that the evidence now points at, or marking an ordinary click
 * as a departure. None of those are visible in the source -- they are the
 * same lines either way -- and all of them are silent, because a recorder
 * that reports nothing looks exactly like a platform with nothing wrong.
 *
 * So the script block is extracted from header.php and executed against a
 * fake browser, once per situation a player can actually be in.
 *
 *   node nav-trace-sim-harness.js
 */
'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('FAIL  ' + what); } }

const header = fs.readFileSync(path.join(__dirname, 'header.php'), 'utf8');
const at = header.indexOf('var STALL_MS = 9000;');
ok(at !== -1, 'the navigation script block could not be found in header.php');
const open = header.indexOf('>', header.lastIndexOf('<script', at)) + 1;
const shut = header.indexOf('</script>', at);
const block = header.slice(open, shut);
ok(block.indexOf('<?php') === -1,
   'the block carries PHP, so what runs here is not what the browser runs');

/** One page load in a fake browser. Returns what it sent and what it stored. */
function load(scene) {
	const sent = [], listeners = {}, store = Object.assign({}, scene.session || {});
	const win = {
		sessionStorage: {
			getItem: k => (k in store ? store[k] : null),
			setItem: (k, v) => { store[k] = String(v); },
			removeItem: k => { delete store[k]; }
		},
		location: { pathname: '/staking/' + scene.here, origin: 'https://skulliance.io', href: '' },
		document: {
			referrer: scene.referrer || '', visibilityState: 'visible',
			addEventListener: () => {}, querySelector: () => null, getElementById: () => null
		},
		performance: { getEntriesByType: () => [{ type: scene.navType }] },
		navigator: { onLine: true, standalone: false },
		fetch: (url, opt) => { sent.push({ url, body: opt.body }); return { catch: () => {} }; },
		setTimeout: () => 0, setInterval: () => 0, clearTimeout: () => {},
		matchMedia: () => ({ matches: false }),
		innerWidth: 390,
		addEventListener: (ev, fn) => { listeners[ev] = fn; },
		Date, JSON, Math, encodeURIComponent, console
	};
	win.window = win;
	vm.createContext(win);
	try { vm.runInContext(block, win); } catch (e) { return { crash: String(e) }; }
	return {
		sent, store, listeners,
		kind: sent.length ? /kind=([a-z]+)/.exec(sent[0].body)[1] : '',
		body: sent.length ? sent[0].body : ''
	};
}
const fresh = () => Date.now() - 900;

console.log('a link that worked is not an event');
let r = load({ here: 'dhcfighters.php', navType: 'navigate',
	session: { 'sk-nav-want': JSON.stringify({ p: 'dhcfighters.php', l: 'DHC Fighters', f: 'realms.php', t: fresh() }) } });
ok(!r.crash, 'the reporter threw on an ordinary page load: ' + r.crash);
ok(r.sent.length === 0,
   'a link that arrived exactly where it pointed was reported, which is every working click '
 + 'on the platform -- the store would fill with them and bury the ones that matter');

console.log('a reload and a forward are not events either');
r = load({ here: 'realms.php', navType: 'reload', session: {} });
ok(r.sent.length === 0, 'a page reload was reported as a navigation');
r = load({ here: 'realms.php', navType: 'prerender', session: {} });
ok(r.sent.length === 0, 'a prerender was reported as a navigation');

console.log('pressed one page, landed on another');
r = load({ here: 'dhcarena.php', navType: 'navigate',
	session: { 'sk-nav-want': JSON.stringify({ p: 'dhcfighters.php', l: 'DHC Fighters', f: 'realms.php', t: fresh() }) } });
ok(r.kind === 'mismatch', 'the reported failure itself was not reported: pressed DHC Fighters, landed on the Arena');
ok(/want=dhcfighters\.php/.test(r.body) && /got=dhcarena\.php/.test(r.body),
   'the report does not carry both pages, which is its entire content');
ok(/label=DHC%20Fighters/.test(r.body), 'the report does not carry what the link said');
ok(/gap=[1-9]/.test(r.body),
   'the report says the navigation took no time at all, so a mis-tap cannot be told from a '
 + 'page that sat there for seconds and then moved on its own');
/* A stale breadcrumb is somebody who left the tab open and came back. */
r = load({ here: 'dhcarena.php', navType: 'navigate',
	session: { 'sk-nav-want': JSON.stringify({ p: 'dhcfighters.php', t: Date.now() - 600000 }) } });
ok(r.kind !== 'mismatch', 'a ten-minute-old breadcrumb was still reported as a misfire');

/*
 * CAUGHT ON THE RECORDER'S FIRST DAY, by the recorder. A player pressed
 * Logout; logout.php sent them to index.php, which carries none of this
 * (it is the cold public page with no db.php); whatever they pressed
 * there took them to the Launchpad eight seconds later, and the Logout
 * breadcrumb was still sitting in sessionStorage to be blamed for it.
 */
r = load({ here: 'launchpad.php', navType: 'navigate', referrer: 'https://skulliance.io/staking/index.php',
	session: { 'sk-nav-want': JSON.stringify({ p: 'logout.php', l: 'Logout', f: 'realms.php', t: Date.now() - 8300 }) } });
ok(r.sent.length === 0,
   'a journey that went through a page carrying none of this was blamed on the last link '
 + 'pressed before it -- the referrer says they did not come straight here');
/* But a redirect keeps the ORIGINAL referrer, so a real misfire through
   a server redirect still has to be reported. */
r = load({ here: 'dhcarena.php', navType: 'navigate', referrer: 'https://skulliance.io/staking/realms.php',
	session: { 'sk-nav-want': JSON.stringify({ p: 'dhcfighters.php', l: 'DHC Fighters', f: 'realms.php', t: fresh() }) } });
ok(r.kind === 'mismatch',
   'a misfire whose referrer still matches the page the link was on was suppressed, which '
 + 'is the exact case this exists to catch');
/* An OFF-PLATFORM referrer is not evidence either. It is what a sign-in
   hop leaves behind, and `discord.com/x`.split('/').pop() is a page name
   that matches nothing -- read as a journey it would suppress every row
   that passed through Discord. */
r = load({ here: 'launchpad.php', navType: 'navigate', referrer: 'https://discord.com/oauth2/authorize',
	session: { 'sk-nav-want': JSON.stringify({ p: 'dhcarena.php', l: 'DHC Arena', f: 'realms.php', t: fresh() }) } });
ok(r.kind === 'mismatch',
   'an off-platform referrer was read as the page they came from, so anything that passed '
 + 'through a sign-in hop is thrown away');

/* No referrer at all is not evidence either way. */
r = load({ here: 'dhcarena.php', navType: 'navigate', referrer: '',
	session: { 'sk-nav-want': JSON.stringify({ p: 'dhcfighters.php', l: 'DHC Fighters', f: 'realms.php', t: fresh() }) } });
ok(r.kind === 'mismatch', 'a missing referrer was treated as proof the player went somewhere else');

console.log('the browser going back is the third kind');
r = load({ here: 'guardians.php', navType: 'back_forward',
	session: { 'sk-nav-left': JSON.stringify({ p: 'realms.php', t: fresh() }) } });
ok(r.kind === 'wentback',
   'a back navigation was not reported. It is the only thing that can send a player to a '
 + 'DIFFERENT page each time, because it goes wherever they came from');
ok(/got=guardians\.php/.test(r.body) && /from=realms\.php/.test(r.body),
   'the back report does not say which two pages it moved between');
r = load({ here: 'realms.php', navType: 'back_forward',
	session: { 'sk-nav-left': JSON.stringify({ p: 'realms.php', t: fresh() }) } });
ok(r.sent.length === 0, 'going back to the page you were already on was reported');
/* An hour-old departure is somebody who left a tab open and pressed back
   on their way through yesterday's history, not the thing being chased. */
r = load({ here: 'guardians.php', navType: 'back_forward',
	session: { 'sk-nav-left': JSON.stringify({ p: 'realms.php', t: Date.now() - 600000 }) } });
ok(r.sent.length === 0,
   'a ten-minute-old departure was still reported as a back navigation, which turns every '
 + 'idle tab into a row');
r = load({ here: 'guardians.php', navType: 'back_forward', session: {} });
ok(r.sent.length === 0,
   'a back navigation with no record of the page it left was reported anyway, with nothing '
 + 'in it to read');

console.log('arriving with nothing pressed at all');
r = load({ here: 'dhcarena.php', navType: 'navigate', referrer: 'https://skulliance.io/staking/realms.php', session: {} });
ok(r.kind === 'nolink', 'a page reached with no link press was not reported');
r = load({ here: 'realms.php', navType: 'navigate', referrer: 'https://skulliance.io/staking/realms.php', session: {} });
ok(r.sent.length === 0, 'a page that posted back to itself was reported as a mystery navigation');
r = load({ here: 'realms.php', navType: 'navigate', referrer: 'https://discord.com/channels/x', session: {} });
ok(r.sent.length === 0,
   'arriving from outside the platform was reported -- every link in Discord would file one');

console.log('leaving: the absence of a click is the signal');
r = load({ here: 'realms.php', navType: 'navigate', session: {} });
ok(typeof r.listeners.pagehide === 'function',
   'nothing runs as the page goes away, so a back navigation leaves no record to report');
r.listeners.pagehide();
ok('sk-nav-left' in r.store,
   'leaving a page with nothing pressed recorded nothing, which is exactly the case this '
 + 'exists for');
/* And the ordinary case: a link WAS pressed, so there is no departure. */
r = load({ here: 'realms.php', navType: 'navigate', session: {} });
r.store['sk-nav-want'] = JSON.stringify({ p: 'dhcarena.php', l: 'DHC Arena', f: 'realms.php', t: Date.now() });
r.listeners.pagehide();
ok(!('sk-nav-left' in r.store),
   'an ordinary link click records a departure as well, so every click on the platform would '
 + 'come back as a back navigation on the next page');

console.log('');
console.log(fails ? fails + ' FAILED' : 'all passed');
process.exit(fails ? 1 : 0);
