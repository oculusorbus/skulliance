/*
 * sk-sfx-harness.js -- the sound engine, LIFTED OUT OF sk-sfx.php AND RUN.
 *
 * REPORTED: "Sounds for both Skull Swap and Monstrocity are unpredictable
 * on mobile. Sometimes they load, most of the time they don't, sometimes
 * only certain sounds for matches fire and others don't."
 *
 * Every one of those is the same cause: an <audio> element per sound.
 * iOS unlocks elements INDIVIDUALLY, by playing one inside a trusted
 * gesture -- so whichever cue happened to fire on the first tap worked
 * for the session and the rest stayed silent. It is not a loading
 * problem and it never was.
 *
 * WHICH IS WHY THIS IS RUN RATHER THAN READ. Every property that
 * separates the new engine from the old one is a property of what it
 * DOES at the moment a sound is asked for -- which path it takes,
 * whether two cues can overlap, what happens when the context is
 * suspended, what happens when nothing can decode. None of that is
 * visible in the source, and all of it is silent when wrong.
 *
 *   node sk-sfx-harness.js
 */
'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('FAIL  ' + what); } }

const php = fs.readFileSync(path.join(__dirname, 'sk-sfx.php'), 'utf8');
const open = php.indexOf('<script>');
const shut = php.indexOf('</script>');
ok(open !== -1 && shut !== -1, 'the engine could not be found in sk-sfx.php');
const code = php.slice(open + 8, shut);
ok(code.indexOf('<?php') === -1, 'the block carries PHP, so this is not what the browser runs');

/**
 * A browser with the parts that matter and nothing else: a Web Audio
 * graph that records what was played, an <audio> constructor that
 * records the fallback, and a localStorage.
 */
function makeEnv(opts) {
	opts = opts || {};
	const store = Object.assign({}, opts.seed || {});
	const played = [], elPlays = [], listeners = {};
	let state = opts.suspended ? 'suspended' : 'running';
	let resumed = 0;
	class FakeCtx {
		constructor() { this.destination = {}; }
		get state() { return state; }
		resume() { resumed++; state = 'running'; return Promise.resolve(); }
		createBufferSource() {
			const o = { buffer: null, connect() {}, start(w) { played.push({ buf: o.buffer, when: w }); } };
			return o;
		}
		createGain() { return { gain: { value: 1 }, connect() {} }; }
		decodeAudioData(ab, res, rej) {
			if (opts.decodeFails) { rej(new Error('bad')); return; }
			res({ src: ab.name });
		}
	}
	const sandbox = {
		AudioContext: opts.noWebAudio ? undefined : FakeCtx,
		localStorage: Object.assign({
			getItem: k => (k in store ? store[k] : null),
			setItem: (k, v) => { store[k] = String(v); }
		}, opts.storageThrows ? {
			getItem() { throw new Error('blocked'); },
			setItem() { throw new Error('blocked'); }
		} : {}),
		fetch: opts.fetchFails
			? () => Promise.reject(new Error('offline'))
			: (u) => Promise.resolve({ ok: true, arrayBuffer: () => Promise.resolve({ name: u }) }),
		document: {
			addEventListener: (e, f) => { listeners[e] = f; },
			removeEventListener: () => {},
			createElement: () => ({
				style: {}, classList: { toggle() {} }, setAttribute() {}, appendChild() {},
				addEventListener(e, f) { this['on' + e] = f; }
			})
		},
		Audio: function (src) {
			this.src = src; this.volume = 1; this.currentTime = 0;
			this.play = () => { elPlays.push(src); return { catch() {} }; };
		},
		Promise, console, setTimeout, parseFloat, Math, String, Object
	};
	sandbox.window = sandbox;
	vm.createContext(sandbox);
	vm.runInContext(code, sandbox);
	return {
		sfx: sandbox.window.SkSfx, played, elPlays, store, listeners,
		gesture: (e) => listeners[e || 'pointerdown'] && listeners[e || 'pointerdown'](),
		resumes: () => resumed
	};
}
const settle = () => new Promise(r => setTimeout(r, 20));

(async function () {

console.log('every sound in the set plays, not just the lucky one');
/*
 * THE REPORTED FAULT. With one element per cue, only the ones touched
 * inside a gesture ever worked. Decoded buffers share one context, so
 * the set is all-or-nothing -- and it is all.
 */
let e = makeEnv();
e.sfx.define({
	match: ['sounds/select.ogg', 0.7],
	boom:  ['sounds/bomb_explode.ogg', 0.9],
	win:   ['sounds/voice_levelcomplete.ogg', 1]
});
await settle();
e.sfx.play('match'); e.sfx.play('boom'); e.sfx.play('win');
ok(e.played.length === 3,
   'only ' + e.played.length + ' of three cues went through the graph -- the rest fell back '
 + 'to an <audio> element, which is the path that is unreliable on a phone');
ok(e.elPlays.length === 0,
   'the element fallback was used while Web Audio was available, so nothing has changed');
ok(e.sfx.play('nosuchsound') === undefined && e.played.length === 3,
   'an unknown cue name played something');

console.log('\na cue can overlap itself');
/*
 * One element cannot: the second play restarts the first. A cascade is
 * four matches in a second, and it sounded like one.
 */
e = makeEnv(); e.sfx.define({ m: ['a.ogg', 1] }); await settle();
e.sfx.play('m'); e.sfx.play('m'); e.sfx.play('m');
ok(e.played.length === 3,
   'three rapid cues produced ' + e.played.length + ' sources, so they are cutting each '
 + 'other off rather than layering -- which is what a cascade is');

console.log('\nthe first gesture unlocks it, whatever the gesture was');
/*
 * Unlocking on the first SOUND means the move that triggers the sound is
 * the move that is silent. The listener is on the document.
 */
e = makeEnv({ suspended: true }); e.sfx.define({ m: ['a.ogg', 1] }); await settle();
ok(e.resumes() === 0, 'the context was resumed before any gesture, which browsers refuse');
e.gesture('pointerdown');
ok(e.resumes() > 0, 'a pointer gesture did not resume the context');
e.sfx.play('m');
ok(e.played.length === 1, 'the first cue after a gesture did not play');
for (const g of ['touchstart', 'keydown', 'click']) {
	const f = makeEnv({ suspended: true });
	f.sfx.define({ m: ['a.ogg', 1] }); await settle();
	f.gesture(g);
	ok(f.resumes() > 0, g + ' does not unlock the context, so that is a silent first move');
}

console.log('\nmute and volume are real, and remembered');
e = makeEnv(); e.sfx.define({ m: ['a.ogg', 1] }); await settle();
e.sfx.mute(true); e.sfx.play('m');
ok(e.played.length === 0 && e.elPlays.length === 0, 'a muted game still made a sound');
e.sfx.mute(false); e.sfx.play('m');
ok(e.played.length === 1, 'unmuting did not bring the sound back');
e.sfx.volume(0.25);
ok(e.sfx.volume() === 0.25, 'the volume did not take');
ok(e.store['sk-sfx-vol'] === '0.25' && e.store['sk-sfx-mute'] === '0',
   'the settings are not written down, so a game forgets you muted it every visit');
/*
 * AND READ BACK ON THE NEXT VISIT, which is the half that makes it worth
 * storing. Built with the values already in storage, the way a second
 * page load finds them.
 */
const seeded = makeEnv({ seed: { 'sk-sfx-vol': '0.4', 'sk-sfx-mute': '1' } });
ok(seeded.sfx.volume() === 0.4,
   'a volume saved on a previous visit came back as ' + seeded.sfx.volume() + ', so the '
 + 'slider resets itself every time the page is opened');
ok(seeded.sfx.muted() === true,
   'a game muted on a previous visit comes back loud, which is a game you mute once per visit');
seeded.sfx.define({ m: ['a.ogg', 1] });
seeded.sfx.play('m');
ok(seeded.played.length === 0, 'the remembered mute was read but not applied');
ok(typeof e.sfx.muted() === 'boolean', 'muted() does not answer');
e.sfx.volume(2);  ok(e.sfx.volume() === 1, 'a volume above 1 was accepted');
e.sfx.volume(-1); ok(e.sfx.volume() === 0, 'a negative volume was accepted');

console.log('\nand nothing it depends on is allowed to break the game');
e = makeEnv({ noWebAudio: true }); e.sfx.define({ m: ['a.ogg', 1] }); await settle();
e.sfx.play('m');
ok(e.elPlays.length === 1,
   'with no Web Audio at all the game went silent, where it should simply be what it was '
 + 'before -- an element, unreliable but there');
e = makeEnv({ fetchFails: true }); e.sfx.define({ m: ['a.ogg', 1] }); await settle();
e.sfx.play('m');
ok(e.elPlays.length === 1, 'a sound file that would not load took the cue with it');
e = makeEnv({ decodeFails: true }); e.sfx.define({ m: ['a.ogg', 1] }); await settle();
e.sfx.play('m');
ok(e.elPlays.length === 1, 'a file that would not decode took the cue with it');
e = makeEnv({ storageThrows: true });
ok(e.sfx && typeof e.sfx.play === 'function',
   'a browser with site data blocked -- a private window -- failed to build the engine at '
 + 'all, which would take the game script down with it');
e.sfx.define({ m: ['a.ogg', 1] }); await settle();
e.sfx.play('m'); e.sfx.mute(true); e.sfx.volume(0.3);
ok(true, 'storage that throws did not survive a play, a mute and a volume change');

console.log('\n' + (fails ? fails + ' FAILED' : 'all passed'));
process.exit(fails ? 1 : 0);
}());
