/*
 * guardians-maxed-harness.js -- which locations are a sunk cost, LIFTED OUT
 * OF guardians.php AND RUN.
 *
 * REQUESTED: "in order for players to have a fighting chance, they need to
 * know that certain locations are a sunk cost beyond a certain level.
 * Disabling the upgrade button steers them to the locations that actually
 * move the needle. It's still up to them to decide the order. Clearly mark
 * locations as maxed out when they are maxed out and disable upgrade."
 *
 * WHY THIS IS RUN RATHER THAN READ. Getting this wrong is worse than not
 * having it, and every way of getting it wrong is silent:
 *
 *   MAXING SOMETHING THAT STILL PAYS. Mark the Tower maxed and the game tells
 *   a player to stop buying the only thing that increases their firepower.
 *   Nothing throws; the button simply stops appearing.
 *
 *   MISSING A SUNK COST. The whole point. The Factory floored at level 12 and
 *   took 20,520 CARBON in one run regardless.
 *
 *   FORGETTING IT IS LIVE STATE. A full cache makes a capped location worth
 *   upgrading again. If "maxed" is computed from a level threshold rather than
 *   from the pools, the button never comes back and the player is locked out
 *   of the one upgrade that WOULD have helped.
 *
 *   node guardians-maxed-harness.js
 */
'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');

let fails = 0;
function ok(cond, what) { if (!cond) { fails++; console.log('FAIL  ' + what); } }

const src = fs.readFileSync(path.join(__dirname, 'guardians.php'), 'utf8');

/* The pace, and then the economy: two slices, by their own markers. */
function slice(from, to, label) {
	const a = src.indexOf(from), b = src.indexOf(to, a);
	ok(a !== -1 && b !== -1, 'the ' + label + ' block could not be found in guardians.php');
	return (a === -1 || b === -1) ? '' : src.slice(a, b);
}
/* TIGHT. Slicing from PACE all the way to L() swallows `var S = {}` and
   wipes the realm this harness just put on the table -- which it did, once. */
const PACED_FN = '  function paced(ticks) { return Math.max(1, Math.round(ticks * PACE)); }';
const paceA = src.indexOf('  var PACE =');
const paceB = src.indexOf(PACED_FN);
ok(paceA !== -1 && paceB !== -1, 'the PACE block could not be found in guardians.php');
const pace = (paceA === -1 || paceB === -1) ? ''
           : src.slice(paceA, paceB + PACED_FN.length);
ok(!/var S = \{/.test(pace), 'the pace slice reaches past paced() and would clobber S');
const economy = slice('  function L(k)', '  /* ---- END MAXED OUT', 'economy')
              + '\n';
ok(/function locMaxed\(k\)/.test(economy), 'locMaxed is not inside the lifted block');
ok(economy.indexOf('<?php') === -1, 'the block carries PHP, so this is not what the browser runs');

/*
 * A realm on the table, and nothing else. Everything the lifted code touches
 * is S -- levels and the four pools -- which is the point: being maxed is
 * live state, not a number somebody worked out once.
 */
function realm(lvl, held) {
	const sandbox = { Math, console };
	sandbox.S = {
		lvl: lvl,
		reserve: new Array(held.reserve || 0).fill(0),
		wpool:   new Array(held.weapons || 0).fill(0),
		apool:   new Array(held.armor   || 0).fill(0),
		items:   new Array(held.items   || 0).fill(0),
	};
	vm.createContext(sandbox);
	vm.runInContext(pace + economy, sandbox);
	return sandbox;
}
const EMPTY = { reserve: 0, weapons: 0, armor: 0, items: 0 };
const KEYS = ['tower', 'barracks', 'armory', 'crypt', 'portal', 'factory', 'mine'];

console.log('the three that never stop paying');
/*
 * TOWER, MINE AND PORTAL ARE LINEAR IN LEVEL FOREVER -- the Tower's cap is the
 * garrison and the garrison is the damage, the Mine pays its own level every
 * delivery, and sortieSize is ceil(L/2). Marking any of them maxed would send
 * a player away from the only upgrades that move the needle.
 */
for (const k of ['tower', 'mine', 'portal']) {
	let everMaxed = 0;
	for (let l = 1; l <= 400; l++) {
		const lvl = {}; KEYS.forEach(x => lvl[x] = l);
		if (realm(lvl, EMPTY).locMaxed(k)) everMaxed = l;
	}
	ok(everMaxed === 0,
	   'the ' + k + ' is reported maxed at level ' + everMaxed + '. It is linear in level '
	 + 'forever, and telling a player to stop buying it is the opposite of helping');
}

console.log('\nand the four that stop, at the level their rate floors');
/*
 * Each of these bottoms out at a Math.max floor. The level is READ by
 * bisection rather than restated here, so if a floor is ever retuned the
 * harness reports the new one instead of failing on a stale constant.
 */
/*
 * These are the PACED floors, which come in a level earlier than the raw
 * formulas suggest: paced() rounds to whole ticks, so the Barracks' last two
 * steps (reinforce 5 ticks then 4) both round to 3 and the level between them
 * stops buying anything. That is honest -- those levels really do nothing now
 * -- and it is exactly the sort of thing a constant typed from the formula
 * would have got wrong, so these are the measured numbers.
 */
const EXPECT_FLOOR = { barracks: 10, armory: 13, factory: 12, crypt: 18 };
for (const k of Object.keys(EXPECT_FLOOR)) {
	let firstMaxed = 0;
	for (let l = 1; l <= 400 && !firstMaxed; l++) {
		const lvl = {}; KEYS.forEach(x => lvl[x] = l);
		if (realm(lvl, EMPTY).locMaxed(k)) firstMaxed = l;
	}
	ok(firstMaxed > 0,
	   'the ' + k + ' is never reported maxed at any level, so a player can pour CARBON '
	 + 'into it forever for nothing');
	ok(firstMaxed === EXPECT_FLOOR[k],
	   'the ' + k + ' goes maxed at level ' + firstMaxed + ', not ' + EXPECT_FLOOR[k]
	 + '. Either a rate floor moved, or the test is reading the wrong thing');
	/* And it must NOT be maxed one level below that. */
	const below = {}; KEYS.forEach(x => below[x] = firstMaxed - 1);
	ok(!realm(below, EMPTY).locMaxed(k),
	   'the ' + k + ' reports maxed at level ' + (firstMaxed - 1) + ', where its rate is '
	 + 'still improving -- that is a real upgrade being refused');
}

console.log('\na full cache un-maxes a location, on the same frame');
/*
 * THE LIVE-STATE RULE. A capped-out location is worth upgrading again the
 * moment its pool actually fills, because then the level DOES create room.
 * Computing this from a level threshold would lock the player out of the one
 * upgrade that would have helped.
 */
const high = {}; KEYS.forEach(k => high[k] = 60);
const caps = realm(high, EMPTY);
ok(caps.locMaxed('barracks') && caps.locMaxed('armory') && caps.locMaxed('factory'),
   'a level-60 realm with empty caches is not reporting those three as maxed, so the '
 + 'premise of the next three checks is wrong');
ok(!realm(high, { reserve: caps.reserveCap() }).locMaxed('barracks'),
   'the Barracks stays maxed with the reserve actually full, where the next level is the '
 + 'only thing that makes room');
ok(!realm(high, { weapons: caps.weaponCap() }).locMaxed('armory'),
   'the Armory stays maxed with the weapon cache full');
ok(!realm(high, { armor: caps.armorCap() }).locMaxed('armory'),
   'the Armory stays maxed with the armor cache full -- armor is the scarcer of the two '
 + 'and the one a wall actually runs out of');
ok(!realm(high, { items: caps.itemCap() }).locMaxed('factory'),
   'the Factory stays maxed with the item shelf full');
/* The Crypt has no cap to fill, so nothing un-maxes it. */
ok(realm(high, { reserve: 999, weapons: 999, armor: 999, items: 999 }).locMaxed('crypt'),
   'the Crypt is un-maxed by some pool filling up. One rite empties the whole Crypt; '
 + 'there is no cache here for a level to create room in');

console.log('\nthe realm this was reported from');
/*
 * The owner's own realm, from the screenshot that prompted this: Tower 29,
 * Barracks 50, Armory 42, Crypt 34, Portal 34, Factory 33, Mine 35, holding
 * 70 in reserve, 38 weapons, no armor and no items. Four of seven locations
 * were already inert before the siege began, and the interface showed seven
 * identical buttons.
 */
const his = realm(
	{ tower: 29, barracks: 50, armory: 42, crypt: 34, portal: 34, factory: 33, mine: 35 },
	{ reserve: 70, weapons: 38, armor: 0, items: 0 });
const maxed = KEYS.filter(k => his.locMaxed(k)).sort();
ok(JSON.stringify(maxed) === JSON.stringify(['armory', 'barracks', 'crypt', 'factory']),
   'on the realm that prompted this the maxed set is [' + maxed.join(', ') + '], not the '
 + 'four that were measured as inert');
ok(!his.locMaxed('tower') && !his.locMaxed('mine'),
   'the two locations that realm most needed to buy are being marked as a sunk cost');

console.log('\nthe button says which, and the card is marked too');
/* A GREYED BUTTON ALONE READS AS "YOU CANNOT AFFORD THIS", which would send a
   player off to earn CARBON for a purchase that does nothing. */
ok(/var maxed = locMaxed\(k\);/.test(src)
   && /b\.disabled = maxed \|\| S\.carbon < upgradeCost\(k\);/.test(src),
   'the upgrade button is not disabled when the location is maxed');
ok(/b\.textContent = maxed \? 'Maxed'/.test(src),
   'the button still quotes a price for an upgrade that buys nothing');

/*
 * AND A THIRD STATE: A LEVEL THAT BUYS ONLY ROOM SAYS SO.
 *
 * REPORTED: "weapons upgrade froze at 13 for the entirety! And Barracks
 * froze at lvl 31! They didn't offer the upgrade after that. Very
 * strange."
 *
 * Nothing was frozen and both numbers were right -- but the Barracks'
 * RATES bottom out at ten, so everything he bought from 10 to 31 was
 * reserve room and nothing else, under a button that said "Upgrade" the
 * whole way. Twenty-one levels with no visible progress is hard to tell
 * apart from a fault, which is exactly what he reported it as.
 */
ok(/function locRateFloored\(k\)/.test(src),
   'nothing can tell a level that buys speed from one that buys only room, so both are '
 + 'offered as "Upgrade" and a player cannot see which they are paying for');
ok(/var roomOnly = !maxed && locRateFloored\(k\);/.test(src),
   'the room-only case is never computed for the button');
ok(/roomOnly \? 'More room \(' \+ upgradeCost\(k\) \+ '\)'/.test(src),
   'a level that buys only storage still reads as an upgrade to output');
/* THE TWO ARE NOT THE SAME TEST. locMaxed() also requires the pool to
   have spare room; locRateFloored() is about the RATE alone, which is
   what makes it stable while the pool fills and empties. */
ok(!/function locRateFloored\(k\)[\s\S]{0,600}?S\.reserve\.length/.test(src),
   'locRateFloored() looks at how full a pool is, so it flickers as the game plays and the '
 + 'button changes its mind mid-siege');
ok(/card\.classList\.toggle\('rg-loc-maxed', maxed\)/.test(src),
   'only the button is marked, so the card reads as unaffordable rather than as finished');
ok(/\.rg-loc\.rg-loc-maxed \.rg-loc-name::after \{\s*\n\s*content:'MAXED'/.test(src),
   'there is no visible MAXED mark on the card');
/* AND THE ACTION REFUSES. A disabled button is a picture, not a rule. */
ok(/if \(locMaxed\(k\)\) return;\s*\n\s*if \(S\.carbon >= upgradeCost\(k\)\)/.test(src),
   'the upgrade still goes through if the button is bypassed, so "maxed" is decoration');

console.log('\nand a Free Level never lands on a maxed location');
/*
 * ASKED: "are free levels only applying to non maxed locations?" They were
 * not -- the item drew uniformly from all seven, so on a developed realm with
 * four of them floored it had better than an even chance of changing nothing,
 * while still flashing the card and writing a log line. The same waste the
 * MAXED mark exists to stop, hidden behind an animation.
 */
ok(/var pool = \[\];\s*\n\s*for \(var ui = 0; ui < UPGRADABLE\.length; ui\+\+\)\s*\n\s*if \(!locMaxed\(UPGRADABLE\[ui\]\)\) pool\.push\(UPGRADABLE\[ui\]\);/
     .test(src),
   'the Free Level still draws from every location, so on a developed realm it is more '
 + 'likely than not to be spent on one that cannot improve');
ok(/var k = pool\[Math\.floor\(rand\(\) \* pool\.length\)\];/.test(src),
   'the Free Level picks out of the full list rather than out of the filtered pool');
ok(!/var k = UPGRADABLE\[Math\.floor\(rand\(\)/.test(src),
   'the old uniform draw is still there');
/* AND THE POOL CAN NEVER BE EMPTY, which is what makes the filter safe: the
   three that never max are always in it. Driven rather than argued. */
for (const l of [1, 10, 13, 18, 60, 400]) {
	const lvl = {}; KEYS.forEach(x => lvl[x] = l);
	const sb = realm(lvl, { reserve: 0, weapons: 0, armor: 0, items: 0 });
	const open = KEYS.filter(k => !sb.locMaxed(k));
	ok(open.length >= 3,
	   'at level ' + l + ' only ' + open.length + ' locations are un-maxed, so a Free Level '
	 + 'could run out of anywhere to go');
	ok(open.includes('tower') && open.includes('mine') && open.includes('portal'),
	   'at level ' + l + ' the Free Level pool is missing one of the three that never max');
}

console.log('\n' + (fails ? fails + ' FAILED' : 'all passed'));
process.exit(fails ? 1 : 0);
