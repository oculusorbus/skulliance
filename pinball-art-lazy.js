/*
 * pinball-art-lazy.js -- the boss rooms' art, fetched when it is nearly
 * needed rather than on the way in.
 *
 * WHAT THIS IS FOR. The two chambers ship their figures as data URLs
 * inside their own modules: 366 KB for the Seraphim and 1.2 MB for the
 * Queen. Both used to load with the page, so every visitor paid a
 * megabyte and a half to see a table most of them will never climb off
 * -- and paid it before the first ball, on whatever connection they
 * happened to have.
 *
 * WHAT IT IS NOT. It is not a cache, a bundler or a dependency graph.
 * It appends one script tag per room, once, and that is the whole of
 * it. The browser's own cache handles the rest, which is why the URLs
 * still carry ?v= exactly as the page's own tags did.
 *
 * THE RULES FILES STILL LOAD EAGERLY, and they have to: the table is
 * built in the Pinball constructor and it asks Pinball.SX and
 * Pinball.QX for where the bats go and where the rails meet them. Those
 * files are small. It is the pictures that are heavy.
 *
 * AND NOTHING WAITS FOR IT. Every drawing path in both rooms already
 * copes with art that has not decoded -- A.get() answers null and the
 * figure simply is not painted yet -- because that was already true on
 * the first frames of a cold load. So the worst case of asking too late
 * is a figure that fades in a beat after the room does, not a room that
 * fails to open.
 */
(function (global) {
	'use strict';

	var WANTED = {};
	var V = global.PB_ASSET_V || '';

	/*
	 * Ask for a room's art. Safe to call every frame: the first call
	 * starts the fetch and every later one is a property read.
	 *
	 * `name` is the room's prefix -- 'seraphim' or 'queen' -- which is
	 * also its file name, so there is no table here mapping one to the
	 * other and no second place to update when a third room arrives.
	 */
	function need(name) {
		if (WANTED[name]) return;
		WANTED[name] = true;
		var s = document.createElement('script');
		s.src = 'pinball-' + name + '-art.js' + (V ? '?v=' + encodeURIComponent(V) : '');
		s.async = true;
		/* A failure is not worth breaking a game over: the room opens
		   without its figures and the rest of the table is unaffected.
		   Cleared from WANTED so the next trigger can try again, which
		   on a flaky connection is the difference between one dropped
		   request and a chamber with nothing in it. */
		s.onerror = function () { WANTED[name] = false; };
		document.head.appendChild(s);
	}

	global.PBArt = { need: need, wanted: WANTED };
}(typeof window !== 'undefined' ? window : this));
