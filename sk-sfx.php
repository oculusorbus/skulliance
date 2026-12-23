<?php
/*
 * sk-sfx.php -- one-shot game sounds that actually fire on a phone, and a
 * way to turn them down.
 *
 * REPORTED: "Sounds for both Skull Swap and Monstrocity are unpredictable
 * on mobile. Sometimes they load, most of the time they don't, sometimes
 * only certain sounds for matches fire and others don't." And: there is
 * no way to mute or adjust them, so the only control is the phone's own
 * volume.
 *
 * WHY THOSE TWO AND NOT THE ARENA. Both build one <audio> element per
 * sound and call play() on it. On iOS an <audio> element is unlocked
 * individually, by being played inside a trusted gesture -- so the one or
 * two that happen to fire on the first tap work for the rest of the
 * session and every other one stays silent. That is exactly "only certain
 * sounds fire", and it is not a loading problem: the files are fine.
 *
 * The Arena decodes each cue into an AudioBuffer and plays it through the
 * graph instead. One context, unlocked once, and every sound in the set
 * works from then on -- which is why its audio has never been reported.
 * This is that engine on its own, so the next game does not have to
 * rediscover it.
 *
 * TWO MORE THINGS THE ELEMENT PATH GETS WRONG, both of which read as
 * "unreliable" rather than as a bug:
 *
 *   ONE ELEMENT CANNOT OVERLAP ITSELF. A match sound during a cascade
 *   restarts the first one instead of layering, and `currentTime = 0`
 *   on a playing element is a seek -- which on mobile Safari can reject
 *   the play() that follows.
 *
 *   MOBILE SAFARI LIMITS CONCURRENT ELEMENTS. A board that fires four
 *   cues in a second runs into it; buffer sources have no such cap.
 *
 * VOLUME GOES THROUGH A GAIN NODE, because iOS ignores
 * HTMLMediaElement.volume outright -- see sk-audio.php, which found that
 * the hard way. On the buffer path it is a gain node already.
 *
 * ANY FAILURE FALLS BACK TO THE ELEMENT. No Web Audio, a decode that
 * fails, a file that 404s: the sound plays the old way or not at all, and
 * the game carries on. Silence is the worst outcome here, never an error.
 *
 * window.SkSfx:
 *   define(map)   { name: [url, gain] }  -- gain 0-1, per sound
 *   play(name)    one shot, overlapping
 *   mute(bool) / muted()
 *   volume(v) / volume()   0-1, remembered per browser
 *   unlock()      resume the context; called on the first gesture anyway
 *   strip(el, opts)  draw the mute + volume control into el
 *
 * Include once per page, before the game script.
 */
if (defined('SK_SFX_DONE')) return;
define('SK_SFX_DONE', 1);
?>
<style>
/* The control. Deliberately small and quiet: it sits beside a game, not
   in it, and nobody came to look at a volume slider. */
.sksfx { display: inline-flex; align-items: center; gap: 8px;
         padding: 5px 9px; border-radius: 3px;
         background: rgba(0,0,0,.3); border: 1px solid rgba(255,255,255,.12); }
.sksfx-btn { background: none; border: 0; padding: 2px 4px; cursor: pointer;
             font-size: 1rem; line-height: 1; color: inherit; }
.sksfx-btn.off { opacity: .4; }
.sksfx-vol { width: 86px; cursor: pointer; accent-color: var(--sksfx-accent, #00c8a0); }
/* The slider goes first when the row will not fit: the mute button is the
   control people actually reach for, and the hardware keys still work. */
@media (max-width: 420px) { .sksfx-vol { width: 60px; } }
</style>
<script>
window.SkSfx = (function () {
	var KEY_V = 'sk-sfx-vol', KEY_M = 'sk-sfx-mute';
	var defs = {}, ctx = null, buf = {}, el = {}, ready = false;
	var vol = 1, off = false, unlocked = false;

	/* Remembered per browser. A game that forgets you muted it is a game
	   you mute once per visit. */
	try {
		var sv = localStorage.getItem(KEY_V);
		if (sv !== null && sv !== '') vol = Math.max(0, Math.min(1, parseFloat(sv) || 0));
		off = localStorage.getItem(KEY_M) === '1';
	} catch (e) {}

	function context() {
		if (ctx) return ctx;
		var AC = window.AudioContext || window.webkitAudioContext;
		if (!AC) return null;
		try { ctx = new AC(); } catch (e) { ctx = null; }
		return ctx;
	}

	/*
	 * DECODED ONCE, UP FRONT. fetch + decodeAudioData per sound, which is
	 * what makes every cue in the set playable rather than only the ones
	 * that happened to be touched during a gesture.
	 */
	function load(name) {
		var c = context(); if (!c || !defs[name] || buf[name]) return;
		try {
			fetch(defs[name][0], {credentials: 'omit'})
				.then(function (r) { return r.ok ? r.arrayBuffer() : Promise.reject(0); })
				.then(function (ab) {
					return new Promise(function (res, rej) { c.decodeAudioData(ab, res, rej); });
				})
				.then(function (b) { buf[name] = b; ready = true; })
				.catch(function () {});
		} catch (e) {}
	}

	function define(map) {
		if (!map) return;
		Object.keys(map).forEach(function (k) {
			defs[k] = (typeof map[k] === 'string') ? [map[k], 1] : map[k];
			load(k);
		});
	}

	function unlock() {
		var c = context(); if (!c) return;
		try { if (c.state === 'suspended') c.resume(); } catch (e) {}
		unlocked = true;
		/* Anything that failed to decode before the context existed. */
		Object.keys(defs).forEach(function (k) { if (!buf[k]) load(k); });
	}

	/*
	 * UNLOCKED ON THE FIRST GESTURE ANYWHERE ON THE PAGE, not on the
	 * first sound. The first cue in these games is usually the first move
	 * -- so waiting for one means the move that triggers it is the move
	 * that is silent.
	 */
	['pointerdown', 'touchstart', 'keydown', 'click'].forEach(function (ev) {
		document.addEventListener(ev, function once() {
			unlock();
			['pointerdown', 'touchstart', 'keydown', 'click'].forEach(function (e2) {
				document.removeEventListener(e2, once, true);
			});
		}, true);
	});

	function play(name) {
		if (off) return;
		var def = defs[name]; if (!def) return;
		var g = def[1] == null ? 1 : def[1];
		var c = ctx;
		if (c && buf[name]) {
			try {
				if (c.state === 'suspended') c.resume();
				/* A fresh source every time, so cues overlap instead of
				   cutting each other off -- the whole point of a cascade. */
				var src = c.createBufferSource(); src.buffer = buf[name];
				var gain = c.createGain(); gain.gain.value = g * vol;
				src.connect(gain); gain.connect(c.destination);
				src.start(0);
				return;
			} catch (e) {}
		}
		/* THE FALLBACK. No Web Audio, or the decode has not landed yet. */
		try {
			var a = el[name]; if (!a) a = el[name] = new Audio(def[0]);
			if (window.SkAudio && SkAudio.ready && SkAudio.ready()) SkAudio.set(a, g * vol);
			else a.volume = g * vol;
			a.currentTime = 0;
			var pr = a.play(); if (pr && pr.catch) pr.catch(function () {});
		} catch (e) {}
	}

	function setVol(v) {
		vol = Math.max(0, Math.min(1, parseFloat(v) || 0));
		try { localStorage.setItem(KEY_V, String(vol)); } catch (e) {}
	}
	function setMute(m) {
		off = !!m;
		try { localStorage.setItem(KEY_M, off ? '1' : '0'); } catch (e) {}
	}

	/* The control, drawn into whatever the game gives it. */
	function strip(host, opts) {
		if (!host) return null;
		opts = opts || {};
		var wrap = document.createElement('div');
		wrap.className = 'sksfx';
		var btn = document.createElement('button');
		btn.type = 'button'; btn.className = 'sksfx-btn';
		btn.setAttribute('aria-label', 'Mute sound');
		var sl = document.createElement('input');
		sl.type = 'range'; sl.min = 0; sl.max = 1; sl.step = 0.05;
		sl.className = 'sksfx-vol'; sl.value = vol;
		sl.setAttribute('aria-label', 'Sound volume');
		function paint() {
			btn.textContent = off || vol === 0 ? '\u{1F507}' : '\u{1F50A}';
			btn.classList.toggle('off', off || vol === 0);
			sl.value = vol;
		}
		btn.addEventListener('click', function () {
			setMute(!off);
			/* Unmuting at zero is a button that appears to do nothing. */
			if (!off && vol === 0) setVol(0.5);
			paint();
			unlock();
			if (!off && opts.test) play(opts.test);
		});
		sl.addEventListener('input', function () {
			setVol(sl.value);
			if (vol > 0 && off) setMute(false);
			paint();
		});
		/* The slider is a gesture too, and the one most likely to come
		   first on a page somebody opened to adjust the sound. */
		sl.addEventListener('change', function () { unlock(); if (opts.test) play(opts.test); });
		wrap.appendChild(btn); wrap.appendChild(sl);
		host.appendChild(wrap);
		paint();
		return wrap;
	}

	return {
		define: define, play: play, unlock: unlock, strip: strip,
		mute: function (m) { if (m === undefined) return off; setMute(m); },
		muted: function () { return off; },
		volume: function (v) { if (v === undefined) return vol; setVol(v); },
		ready: function () { return ready; }
	};
}());
</script>
