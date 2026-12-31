<?php
/* gauntlets-fight-harness.php — CLI only. Pure. No database.
 *
 *     php gauntlets-fight-harness.php            assertions
 *     php gauntlets-fight-harness.php balance    simulate and report
 *
 * The engine is pure, so this DRIVES it rather than reading it. Every
 * claim below is about behaviour that no source search could see.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/gauntlets-engine.php';
/* Needles below are also written in the comments next to the code they
   guard, which this repo has had match itself five times. */
require_once __DIR__ . '/harness-strip.php';

$fail = 0;
function ok($c, $w) { global $fail; if (!$c) { $fail++; echo "  FAIL  $w\n"; } }

function kit($w = 0, $a = 0, $h = false) {
	/* A heal is a REAL consumable now, so a kit that can heal names
	   which one -- that is what gaunt_kit_for() builds and what the
	   spoils hand over. */
	/* The id guard keeps this usable in the pure section, which runs
	   before db.php's consumable constants are in scope. */
	$c75 = defined('GAUNTLET_C_75') ? GAUNTLET_C_75 : 2;
	return array('weapon_level' => $w, 'armor_level' => $a, 'can_heal' => (bool)$h,
	             'heal_cid' => $h ? $c75 : 0, 'heal_pct' => $h ? 75 : 0);
}
function bare()        { return array('type' => 'bare'); }
function weapon($lv)   { return array('type' => 'weapon', 'level' => $lv, 'name' => 'W', 'sfx' => 'pistol'); }
function armour($lv)   { return array('type' => 'armor',  'level' => $lv, 'name' => 'A'); }
function heal($pct)    { return array('type' => 'heal',   'pct'   => $pct); }

/** Play a whole fight with a fixed policy. Returns the finished state. */
function play($playerHp, $wc, $kit, $seed, $policy) {
	$f = gaunt_begin(array('hp' => $playerHp, 'max' => GAUNT_HP_BASE), $wc, $kit, $seed);
	$guard = 0;
	while (empty($f['over']) && $guard++ < 200) gaunt_act($f, $policy($f));
	return $f;
}

/* ------------------------------------------------------------------ */
echo "it is deterministic\n";
/* Replayability is what makes a result auditable and a bug reproducible,
   and it is the whole reason the seed rides on the fight. */
$p = function ($f) { return bare(); };
$a = play(GAUNT_HP_BASE, 50, kit(3), 12345, $p);
$b = play(GAUNT_HP_BASE, 50, kit(3), 12345, $p);
ok($a['you']['hp'] === $b['you']['hp'] && $a['win'] === $b['win']
   && count($a['log']) === count($b['log']),
   'the same seed does not replay the same fight');
$c = play(GAUNT_HP_BASE, 50, kit(3), 999, $p);
ok($a['log'] !== $c['log'], 'a different seed produces an identical fight, so the seed is unused');

echo "\nevery fight ends\n";
/* A fight that cannot end is a bug, not a stalemate -- two bare-handed
   fighters is the slowest case there is. */
$slow = play(GAUNT_HP_BASE, 30, kit(0), 7, $p);
ok(!empty($slow['over']), 'a bare-handed fight against a bare-handed foe never terminates');
ok($slow['turn'] <= GAUNT_MAX_TURNS, 'the turn cap did not hold');
ok($slow['win'] === 'you' || $slow['win'] === 'foe', 'a finished fight has no winner');

echo "\nneither side has a structural edge\n";
/*
 * TURN ORDER IS WORTH MORE THAN ANY ITEM IF IT IS NOT ROLLED. With the
 * player always moving first, two identical bare-handed fighters came out
 * 73/27 -- measured. That bias would swamp the 3% matchup and make every
 * other number in the engine a fiction.
 */
$sym = 0;
for ($s = 0; $s < 600; $s++) if (play(GAUNT_HP_BASE, 50, kit(0), $s, $p)['win'] === 'you') $sym++;
$sym = round(100 * $sym / 600);
ok($sym >= 43 && $sym <= 57,
   "two identical bare-handed fighters come out $sym/" . (100 - $sym) . ", so something favours a side");
/*
 * AND THE OPPONENT'S SWINGS ARE RATIONED LIKE THE PLAYER'S. Unlimited,
 * it swings its best weapon every turn while the player counts theirs,
 * and an evenly matched fight stops being even.
 */
$fair = 0;
for ($s = 0; $s < 600; $s++) {
	$f = gaunt_begin(array('hp' => GAUNT_HP_BASE, 'max' => GAUNT_HP_BASE), 50, kit(6), $s);
	$left = gaunt_weapon_uses(6); $g = 0;
	while (empty($f['over']) && $g++ < 300) {
		if ($left > 0) { $left--; gaunt_act($f, weapon(6)); } else gaunt_act($f, bare());
	}
	if ($f['win'] === 'you') $fair++;
}
$fair = round(100 * $fair / 600);
ok($fair >= 40 && $fair <= 60,
   "two equally armed fighters come out $fair/" . (100 - $fair) . "; the opponent is not rationing its swings");

echo "\na fight that cannot end is capped\n";
/* Unreachable in normal play, which is exactly why it needs testing
   directly rather than hoping a slow fight wanders into it. */
$cap = gaunt_begin(array('hp' => 999999, 'max' => 999999), 50, kit(0), 4);
$cap['foe']['hp'] = 999999; $cap['foe']['max'] = 999999;
$g = 0;
while (empty($cap['over']) && $g++ < 500) gaunt_act($cap, bare());
ok(!empty($cap['over']) && $cap['turn'] <= GAUNT_MAX_TURNS,
   'an unwinnable fight ran past the turn cap instead of being decided');

echo "\narmour soaks, wears out, and costs the turn it goes on\n";
/* READ THE TIMELINE, NOT THE END STATE. gaunt_act() plays the player's
   action AND the opponent's reply, so the final pool has already been
   chewed into -- an earlier version of this check asserted the full pool
   afterwards and failed against a working engine. */
$f = gaunt_begin(array('hp' => 100, 'max' => 100), 50, kit(0), 5);
$before = $f['foe']['hp'];
$tl = gaunt_act($f, armour(5));
$put = null; foreach ($tl as $e) if ($e['kind'] === 'armor' && $e['who'] === 'you') $put = $e;
ok($put !== null && (int)$put['pool'] === 5 * GAUNT_ARM_POOL_PER_LEVEL,
   'armour did not go on, or the pool it reports is wrong');
ok($f['you']['armLevel'] === 5, 'the armour level did not stick');
ok($f['foe']['hp'] === $before, 'wearing armour also damaged the opponent, so it costs no turn');
/* It must actually reduce what lands. */
$armoured = gaunt_begin(array('hp' => 100, 'max' => 100), 50, kit(8), 5);
gaunt_act($armoured, armour(5));
$naked = gaunt_begin(array('hp' => 100, 'max' => 100), 50, kit(8), 5);
gaunt_act($naked, bare());
ok($armoured['you']['hp'] > $naked['you']['hp'] - 1,
   'armour did not reduce incoming damage at all');
/* And it is finite -- a pool that never empties is a percentage. */
$g = gaunt_begin(array('hp' => 9999, 'max' => 9999), 50, kit(9), 3);
gaunt_act($g, armour(1));
for ($i = 0; $i < 40 && $g['you']['arm'] > 0; $i++) gaunt_act($g, bare());
ok($g['you']['arm'] === 0 && $g['you']['armLevel'] === 0,
   'the armour pool never empties, so armour is permanent mitigation');

/*
 * AND THE OPPONENT MAY ARMOUR ONCE. Re-applying it whenever the pool
 * emptied is unlimited mitigation -- traced as a mirror match the player
 * lost 100 times in 100, with hits landing for 0.
 */
$rep = gaunt_begin(array('hp' => 99999, 'max' => 99999), 50, kit(0, 4), 8);
$g = 0;
while (empty($rep['over']) && $g++ < 120) gaunt_act($rep, weapon(10));
$puts = 0; foreach ($rep['log'] as $e) if ($e['who'] === 'foe' && $e['kind'] === 'armor') $puts++;
ok($puts <= 1, "the opponent put armour on $puts times in one fight, which is unlimited mitigation");

echo "\nthe opponent is never better equipped than the player\n";
/*
 * THE WHOLE DIFFICULTY CURVE. The kit comes from the rival player's
 * inventory, so uncapped it is matchmaking luck that decides whether a
 * run is playable: an empty-handed player against a level-8 template
 * wins 0% of the time, measured, and cannot bank the single win that
 * pays the smallest chest.
 */
$rich = array('weapon_level' => 9, 'armor_level' => 7, 'can_heal' => true);
$none = gaunt_cap_kit($rich, 0, 0, false);
ok($none['weapon_level'] <= GAUNT_FOE_CAP_MARGIN && $none['armor_level'] <= GAUNT_FOE_CAP_MARGIN,
   'a player holding nothing still faces an armed opponent: ' . json_encode($none));
ok($none['can_heal'] === false,
   'the opponent heals against a player who holds no heal, which is the biggest item in the kit');
$mid = gaunt_cap_kit($rich, 4, 3, true);
ok($mid['weapon_level'] === 4 + GAUNT_FOE_CAP_MARGIN && $mid['armor_level'] === 3 + GAUNT_FOE_CAP_MARGIN,
   'the cap does not track the player\'s own gear: ' . json_encode($mid));
$full = gaunt_cap_kit($rich, 20, 20, true);
ok($full['weapon_level'] === 9 && $full['armor_level'] === 7,
   'the cap lowers an opponent below its real template for a well-equipped player');

echo "\nhealing cannot exceed the maximum\n";
/* Same reason: measure the heal from its own timeline entry, since the
   opponent swings before gaunt_act() returns. */
$h = gaunt_begin(array('hp' => 95, 'max' => 100), 50, kit(0), 11);
$tl = gaunt_act($h, heal(100));
$got = null; foreach ($tl as $e) if ($e['kind'] === 'heal' && $e['who'] === 'you') $got = $e;
ok($got !== null && (int)$got['amount'] === 5,
   'a heal did not stop at the maximum: it restored ' . ($got['amount'] ?? '?') . ' into 5 missing');
/* And it costs the turn, exactly like armour. */
$h2 = gaunt_begin(array('hp' => 50, 'max' => 100), 50, kit(0), 11);
$fb = $h2['foe']['hp'];
gaunt_act($h2, heal(25));
ok($h2['foe']['hp'] === $fb, 'healing also damaged the opponent');
ok($h2['you']['hp'] > 50 - 20, 'the heal did not restore anything meaningful');

echo "\nbigger weapons hit harder\n";
$tot = array();
foreach (array(1, 5, 10) as $lv) {
	$sum = 0;
	for ($s = 0; $s < 60; $s++) {
		$f = gaunt_begin(array('hp' => 9999, 'max' => 9999), 50, kit(0), $s);
		$before = $f['foe']['hp'];
		gaunt_act($f, weapon($lv));
		$sum += $before - $f['foe']['hp'];
	}
	$tot[$lv] = $sum / 60;
}
ok($tot[1] < $tot[5] && $tot[5] < $tot[10],
   'weapon level does not increase damage: ' . json_encode($tot));
/* And bare hands are the weakest thing in the game, or a weapon is a
   downgrade and nobody would ever spend a swing. */
$bareAvg = 0;
for ($s = 0; $s < 60; $s++) {
	$f = gaunt_begin(array('hp' => 9999, 'max' => 9999), 50, kit(0), $s);
	$before = $f['foe']['hp'];
	gaunt_act($f, bare());
	$bareAvg += $before - $f['foe']['hp'];
}
$bareAvg /= 60;
ok($bareAvg < $tot[1], 'bare hands hit at least as hard as the weakest weapon');

echo "\nthe matchup tilts a fight without deciding it\n";
/*
 * THE POINT OF SETTING THE OPPONENT'S HEALTH RATHER THAN YOURS. A
 * favourable matchup should be worth about one good item. If the underdog
 * never wins, this is more deterministic than the coin flip it replaced,
 * which would be a worse game and not a better one.
 */
/* MEASURED BARE AGAINST BARE, deliberately. The matchup changes the
   OPPONENT'S health, so its effect is only visible from a position the
   player can contest -- an earlier version measured it against an
   uncapped level-4 template, where the player loses almost every fight
   whatever the matchup, and the tilt was invisible under the floor. */
$wins = array();
foreach (array(70, 50, 30) as $wc) {
	$w = 0;
	for ($s = 0; $s < 400; $s++)
		if (play(GAUNT_HP_BASE, $wc, kit(0), $s, $p)['win'] === 'you') $w++;
	$wins[$wc] = round(100 * $w / 400);
}
ok($wins[70] > $wins[50] && $wins[50] > $wins[30],
   'the matchup does not tilt the result at all: ' . json_encode($wins));
ok($wins[30] >= 12,
   'the underdog wins only ' . $wins[30] . '% -- worse than the 30% coin flip this replaced');
ok($wins[70] <= 92,
   'a favourable matchup wins ' . $wins[70] . '% of the time, which is a verdict not a tilt');

echo "\nhow many you hold matters\n";
/*
 * REPORTED: the same pistol and katana after every run at the same
 * quantity, with the runs seeming not to use them. Two things, and only
 * one was a bug.
 *
 * The quantity NOT DROPPING is deliberate -- gear is durable here, it
 * wears down across a run and resets after, because permanently
 * destroyed gear is what makes players hoard it and never play one.
 *
 * But quantity doing NOTHING was real: it was a "do you have any" gate,
 * so one pistol and twenty granted identical swings. A stack that
 * neither shrinks nor helps reads as the run ignoring your inventory.
 */
ok(gaunt_weapon_uses(3, 2) > gaunt_weapon_uses(3, 1),
   'holding a second copy of a weapon grants no extra swings');
ok(gaunt_weapon_uses(3, 99) === gaunt_weapon_uses(3, GAUNT_WPN_STACK_MAX),
   'a stack is uncapped, which is unlimited ammunition for gear that is never consumed');
ok(gaunt_weapon_uses(10, 3) < gaunt_weapon_uses(1, 3),
   'the heaviest weapon stops being the scarcest once quantity is counted');
ok(gaunt_weapon_uses(5) === gaunt_weapon_uses(5, 1),
   'the one-argument form changed meaning, which would silently re-arm every opponent');

echo "\nweapon swings are scarce at the top and plentiful at the bottom\n";
ok(gaunt_weapon_uses(10) === GAUNT_WPN_USES_MIN, 'the heaviest weapon is not the scarcest');
ok(gaunt_weapon_uses(1) > gaunt_weapon_uses(10), 'swings do not fall as level rises');
ok(gaunt_weapon_uses(1) <= 10, 'the weakest weapon has more swings than a run could use');

echo "\nthe timeline carries what the client needs to animate\n";
$f = gaunt_begin(array('hp' => 100, 'max' => 100), 50, kit(6), 42);
$entries = gaunt_act($f, weapon(9));
ok(count($entries) >= 1, 'an action produced no timeline at all');
$e = $entries[0];
foreach (array('who', 'kind', 'text', 'sfx') as $k)
	ok(isset($e[$k]), "a timeline entry has no '$k', so the client cannot animate or sound it");
ok($e['who'] === 'you' && $e['kind'] === 'hit', 'the first entry is not the action just taken');
/* The big flag is what picks hitBig over hit. */
/* ON THE PLAYER'S OWN ENTRY. Scanning every entry passed while only the
   opponent's hits carried the flag. */
$mine = null; foreach ($entries as $x) if ($x['who'] === 'you' && $x['kind'] === 'hit') $mine = $x;
ok($mine !== null && isset($mine['big']),
   "the player's own hit carries no big flag, so every hit animates identically");

echo "\nbeating someone armed takes what they were carrying\n";
/*
 * Uncapped, a stocked opponent is pure downside -- a harder fight for
 * the same reward, which is what makes an unlucky draw feel wasted.
 * Dropping what they SWUNG inverts that.
 */
function fought($kit, $seed, $turns = 60) {
	$f = gaunt_begin(array('hp' => 99999, 'max' => 99999), 50, $kit, $seed);
	$g = 0;
	while (empty($f['over']) && $g++ < $turns) gaunt_act($f, bare());
	return $f;
}
$armed = fought(kit(6, 4, true), 11);
$sp = gaunt_spoils($armed);
$kinds = array(); foreach ($sp as $x) $kinds[] = $x['kind'];
ok(in_array('weapon', $kinds, true), 'an opponent who swung a weapon offers no weapon: ' . json_encode($kinds));
ok(in_array('armor', $kinds, true), 'an opponent who wore armour offers no armour');
/* FROM WHAT THEY PLAYED, NOT WHAT THEY HOLD. An opponent with a weapon
   who never got to use it has nothing to take. */
$never = gaunt_begin(array('hp' => 99999, 'max' => 99999), 50, kit(9, 0, false), 3);
ok(gaunt_spoils($never) === array(),
   'an opponent who never acted still drops their inventory, so the drop is not earned');
/* AND THE PLAYER'S OWN ACTIONS ARE NOT SPOILS. A bare-handed opponent
   must yield nothing however much the player swung, armoured or
   healed -- otherwise you loot yourself. */
$mine = gaunt_begin(array('hp' => 99999, 'max' => 99999), 50, kit(0), 5);
gaunt_act($mine, weapon(9)); gaunt_act($mine, armour(5)); gaunt_act($mine, heal(50));
ok(gaunt_spoils($mine) === array(),
   'the player\'s own weapon, armour and heal are being counted as spoils: '
 . json_encode(gaunt_spoils($mine)));
/*
 * A CERTAINTY, and all of it. This used to be a 0.55 roll that then
 * picked ONE of the things the opponent had used, so a fight where
 * they healed themselves in front of you paid nothing 44% of the time
 * and said nothing about why. REPORTED twice as missing items.
 */
$missed = 0;
for ($i = 0; $i < 200; $i++) if (!gaunt_take_spoils(fought(kit(6, 4, true), $i))) $missed++;
ok($missed === 0,
   "a won fight paid no spoils $missed times in 200, so slaying an opponent who used items can still pay nothing");
/* All of it: a foe that swung, armoured up AND healed loses all three. */
$all = gaunt_take_spoils(fought(kit(6, 4, true), 3));
$kinds = array(); foreach ($all as $sp) $kinds[$sp['kind']] = true;
ok(count($kinds) === 3,
   'only some of what the opponent used is taken: ' . implode(',', array_keys($kinds)));
/* Nothing used, nothing taken -- the one case that pays zero. */
ok(gaunt_take_spoils(gaunt_begin(array('hp' => 120, 'max' => 120), 50, kit(0), 5)) === array(),
   'an opponent that used nothing still drops something');

/* ====================================================================
 * THE PERSISTENCE LAYER. Pure parts driven; the rest asserted from
 * source, because they need a database and this harness must not.
 * ==================================================================== */
/* The real ids, pinned against db.php below so the lib and the platform
   cannot drift apart on what a "75% Success" is. */
foreach (array('GAUNTLET_C_100' => 1, 'GAUNTLET_C_75' => 2, 'GAUNTLET_C_50' => 3,
               'GAUNTLET_C_25' => 4, 'GAUNTLET_C_FF' => 5, 'GAUNTLET_C_DOUBLE' => 6,
               'GAUNTLET_C_RANDOM' => 7) as $k => $v) if (!defined($k)) define($k, $v);
require_once __DIR__ . '/gauntlets-fight-lib.php';
$DB  = (string) file_get_contents(__DIR__ . '/db.php');
$ENGSRC = (string) file_get_contents(__DIR__ . '/gauntlets-engine.php');
$LIB = (string) file_get_contents(__DIR__ . '/gauntlets-fight-lib.php');

echo "\nthe consumable ids match the platform's\n";
foreach (array('GAUNTLET_C_100' => 1, 'GAUNTLET_C_75' => 2,
               'GAUNTLET_C_50' => 3, 'GAUNTLET_C_25' => 4) as $k => $v)
	ok(preg_match("~define\\('" . $k . "',\\s*" . $v . "\\)~", $DB) === 1,
	   "$k is not $v in db.php, so the heal map is reading the wrong item");
ok(gaunt_heal_pct(GAUNTLET_C_100) === 100 && gaunt_heal_pct(GAUNTLET_C_25) === 25,
   'the heal percentages do not follow the consumable names');
ok(gaunt_heal_pct(GAUNTLET_C_FF) === 0 && gaunt_heal_pct(GAUNTLET_C_DOUBLE) === 0,
   'Fast Forward or Double Rewards is being treated as a heal');

echo "\nthe weapon sounds match Crypt Crawl's, entry for entry\n";
/*
 * BOTH GAMES READ THE SAME `weapons` TABLE through getAllWeapons(), so
 * the names are already shared. This map is duplicated rather than
 * imported -- including another game's RENDER file to borrow a lookup
 * would couple two pages that have nothing else in common -- and
 * duplication is only safe if it cannot drift, which is what this
 * checks.
 */
$CC = (string) file_get_contents(__DIR__ . '/cryptcrawl-render.php');
$ccMap = array();
if (preg_match('~function cryptcrawlWeaponSfxName.*?static \$map = \[(.*?)\];~s', $CC, $m))
	if (preg_match_all("~'([a-z-]+)'\s*=>\s*'([a-z]+)'~", $m[1], $mm, PREG_SET_ORDER))
		foreach ($mm as $x) $ccMap[$x[1]] = $x[2];
ok(count($ccMap) >= 10, 'could not read Crypt Crawl\'s weapon sound map, so drift cannot be detected');
$drift = array();
foreach ($ccMap as $slug => $sfx) {
	$name = str_replace('-', ' ', $slug);
	if (gaunt_weapon_sfx($name) !== $sfx) $drift[] = $slug;
}
ok(count($drift) === 0, 'the weapon sound map has drifted from Crypt Crawl\'s: ' . implode(', ', $drift));
ok(gaunt_weapon_sfx('Some New Gun') === null,
   'an unmapped weapon does not fall through to null, so a new weapon would fatal');
ok(gaunt_weapon_slug('Machine Gun') === 'machine-gun',
   'the slug does not match the one the icon path uses');

echo "\ngear is durable, consumables are spent\n";
/*
 * THE RULE THE WHOLE ITEM ECONOMY RESTS ON. If weapons and armour were
 * destroyed by use, players would hoard them and never play one -- the
 * 99-unused-elixirs problem -- and the game would be back to having no
 * decisions in it. The OLD gauntletResolveEncounter() did exactly that,
 * so this is a regression somebody could reintroduce by copying it.
 */
/* Granting is fine -- a slain opponent's weapon is now handed over for
   real. TAKING AWAY is what the rule forbids. */
ok(preg_match('~updateGear\([^)]*,\s*-~', $LIB) !== 1,
   'the fight layer takes gear away with updateGear(), which destroys it permanently and makes players hoard it');
ok(substr_count(preg_replace('~/\*.*?\*/~s', '', $LIB), 'updateGear(') === 1,
   'more than one updateGear() call in the fight layer; the spoils grant is meant to be the only one');
ok(preg_match('~updateAmount\(\$conn, \$uid, \$item_id, -1\)~', $LIB) === 1,
   'heals are not actually consumed, so they are infinite');
/* Wear is recorded on the RUN, not on the inventory. */
ok(strpos($LIB, 'gaunt_gear_state_save($conn, $run_id, $gs)') !== false,
   'weapon and armour wear is not written to the run, so it resets every turn');

echo "\nthe server decides, the client renders\n";
ok(strpos($LIB, "if ((int)\$enc['owner'] !== \$uid) return array('ok' => false") !== false,
   'the turn endpoint does not check the fight belongs to the player');
/* THE GUARD ITSELF, not the message it prints. Deleting `left > 0` from
   the match leaves the error string in place and an earlier version of
   this check passed on a weapon with unlimited swings. */
ok(preg_match("~foreach \\(\\\$load\\['weapons'\\] as \\\$w\\).*?\\\$w\\['left'\\] > 0~s", $LIB) === 1,
   'a client can swing a weapon the run has no swings left of');
ok(preg_match("~foreach \\(\\\$load\\['armor'\\] as \\\$a\\).*?\\\$a\\['left'\\] > 0~s", $LIB) === 1,
   'a client can wear armour the run has already spent');
ok(strpos($LIB, "'why' => 'you have none of those'") !== false,
   'a client can heal with a consumable it does not hold');
ok(strpos($LIB, "ge.outcome='pending'") !== false,
   'a resolved encounter can be played again');
/* The seed is derived from the encounter, so reloading cannot re-roll a
   fight into a kinder one. */
ok(strpos($LIB, "crc32('gauntlet:' . \$enc_id)") !== false,
   'the fight seed is not fixed to the encounter, so a reload re-rolls it');

echo "\nthe migration is named, not guessed\n";
foreach (array('gauntlets_nfts', 'gear_state', 'chest', 'fight') as $bit)
	ok(strpos(gaunt_schema_sql(), $bit) !== false, "the printed migration does not mention $bit");
/* Counted off what the checker looks for rather than hard-coded, so
   adding a column cannot leave the printed migration behind. */
ok(substr_count(gaunt_schema_sql(), 'ALTER TABLE') === 4,
   'the migration does not cover every column gaunt_schema_missing() looks for');

/* ====================================================================
 * THE UI LAYER: one renderer, two callers, and the audio outside it.
 * ==================================================================== */
$REN = (string) file_get_contents(__DIR__ . '/gauntlets-fight-render.php');
$UI  = (string) file_get_contents(__DIR__ . '/gauntlets-fight-ui.php');
$AJX = (string) file_get_contents(__DIR__ . '/ajax/gauntlet-fight.php');
/* The page is a shell plus the body it swaps between rounds. Both
   halves together are what used to be gauntlets.php, so the checks
   below read them as one. */
$PG  = (string) file_get_contents(__DIR__ . '/gauntlets.php')
     . (string) file_get_contents(__DIR__ . '/gauntlets-body.php')
     . (string) file_get_contents(__DIR__ . '/gauntlets-actions.php')
     . (string) file_get_contents(__DIR__ . '/gauntlets-state.php');

echo "\nthe music survives a turn\n";
/*
 * THE WHOLE REASON THE AJAX PATH EXISTS. A full reload per turn tears
 * down and rebuilds the <audio> element, restarting the soundtrack on
 * every swing. Crypt Crawl hit this first; the fix is a fragment swap
 * with the audio element OUTSIDE the swapped node.
 */
ok(strpos($UI, '<audio id="gf-music"') !== false, 'there is no music element at all');
$aud = strpos($UI, '<audio id="gf-music"');
$area = strpos($UI, 'gf-area');
ok(strpos($UI, '<div id="gf-area"') === false,
   'the UI include draws #gf-area itself, so the audio would be inside the swapped fragment');
ok(strpos($REN, '<div id="gf-area"') !== false, 'the renderer does not emit #gf-area to swap');
ok(strpos(preg_replace('~/\*.*?\*/~s','',$REN), '<audio') === false,
   'the renderer emits an <audio> element, which the next turn would destroy and restart');
ok(strpos($UI, "old.replaceWith(next)") !== false,
   'the client does not swap the fragment in place');

echo "\none renderer, both callers\n";
ok(strpos($AJX, 'gauntletRenderFight(') !== false, 'the AJAX endpoint does not use the shared renderer');
ok(strpos($PG,  'gauntletRenderFight(') !== false, 'the page does not use the shared renderer');
/* The no-JS path has to post the SAME shape the endpoint parses, or a
   browser without JavaScript plays a different game. */
foreach (array($AJX, $PG) as $i => $src)
	ok(strpos($src, "strpos(\$turn, ':')") !== false,
	   ($i ? 'gauntlets.php' : 'the endpoint') . " does not parse the weapon:id turn format");
ok(strpos($PG, "\$action === 'fight_turn'") !== false,
   'gauntlets.php has no no-JS fallback for taking a turn');
ok(strpos($UI, 'form.submit()') !== false,
   'a failed fetch does not fall back to a real post, so a network blip ends the fight');

echo "\nthe coin flip's furniture is gone\n";
/* The odds bar described a percentage that no longer exists, and the
   reveal overlay dramatised a rand(1,100) that is no longer rolled. */
ok(strpos($PG, 'fight-reveal-overlay') === false,
   'the crossing-swords reveal overlay is still there, dramatising a roll that no longer happens');
ok(strpos($PG, "name=\"action\" value=\"resolve_encounter\"") === false,
   'the old resolve form is still posted, which would roll a result beside the fight');
ok(strpos($PG, 'odds-bar-fill') === false, 'the odds bar is still rendered');

echo "\nthe endpoint stays light\n";
/* Payouts, Discord and leaderboards belong to the encounter resolving,
   not to a swing -- the same rule ajax/cryptcrawl-action.php states. */
foreach (array('discordmsg', 'checkGauntlet', 'Leaderboard') as $slow)
	ok(strpos($AJX, $slow) === false, "the turn endpoint does $slow, which does not belong on a swing");

echo "\nthe fight degrades without art or sound\n";
ok(substr_count($REN, "onerror=") >= 2, 'a missing portrait breaks the fight instead of falling back');
ok(strpos($UI, 'prefers-reduced-motion') !== false, 'the shake and the floating numbers ignore reduced motion');
ok(strpos($UI, "catch (e) {}") !== false || strpos($UI, 'catch(function(){})') !== false,
   'audio failures are not swallowed, so a blocked autoplay could break the turn');

echo "\nthe cues point at files that exist\n";
/*
 * REPORTED: no punch or weapon sounds. The path was /staking/sounds/,
 * which 404s -- the files are under audio/sounds/, and the wrong prefix
 * came from reading the tail of a grep hit rather than the line. Every
 * cue failed silently, because a missing Audio src throws nothing.
 *
 * Checked against where Crypt Crawl actually loads them from, so this
 * cannot be "fixed" back to a path that does not exist.
 */
$CC2 = (string) file_get_contents(__DIR__ . '/cryptcrawl.php');
preg_match('~src="([a-z/]*sounds/)fist\.mp3"~', $CC2, $cm);
ok(isset($cm[1]), 'could not find where Crypt Crawl loads its sounds from');
ok(isset($cm[1]) && strpos($UI, '/staking/' . $cm[1]) !== false,
   'the fight loads sounds from a different directory than Crypt Crawl does: expected '
 . ($cm[1] ?? '?'));
ok(strpos($UI, "var SND  = '/staking/sounds/'") === false,
   'the sound path is back to /staking/sounds/, which 404s on every cue');

echo "\nonly this turn is animated\n";
/*
 * data-tl used to carry the whole six-entry tail, so every turn
 * replayed the previous five shakes and sounds and a fight grew
 * steadily noisier. It carries the entries from THIS exchange only.
 */
ok(strpos($REN, 'json_encode(array_values($just))') !== false,
   'data-tl carries the log tail again, so each turn replays the last five');
ok(strpos($REN, 'foreach ($just as $e) if (!empty($e[\'sfx\']))') !== false,
   'the cue list is built from the tail rather than this turn');
ok(strpos($AJX, "\$res['timeline']") !== false,
   'the endpoint does not hand the turn\'s own timeline to the renderer');

echo "\nthe choices are grouped\n";
/* One flex row of everything a player owns is a wall to re-read every
   turn, and the three kinds do different things. */
foreach (array('Attack', 'Defend', 'Recover') as $g)
	ok(strpos($REN, "'" . $g . "'") !== false, "the $g group is gone from the action list");
ok(strpos($REN, 'gf-group-label') !== false, 'the groups render without labels');

echo "\nthe backdrop is the opponent\'s world, when there is art for it\n";
ok(strpos($LIB, 'function gaunt_theme_bg') !== false, 'there is no backdrop lookup');
/* EVERY project has a backdrop. Monstrocity backgrounds only exist for
   the projects that got battlefield art drawn, so keying the arena on
   them alone left half the encounters on a flat dark panel. Realms'
   theme tiles are keyed by project_id and cover the whole roster. */
$tb = substr($LIB, (int)strpos($LIB, 'function gaunt_theme_bg'), 2200);
ok(strpos($tb, '/staking/images/themes/\' . $pid . \'.jpg') !== false,
   'a project with no Monstrocity background falls through to no backdrop at all');
/* The flag is what says the image exists -- without it the fight would
   point at a 404 and show nothing, which is worse than no backdrop. */
ok(substr_count(preg_replace('~/\*.*?\*/~s', '', $LIB), 'background = 1') === 1,
   'the one backdrop lookup skips the background flag, which is what says the image exists');
/*
 * ONE LOOKUP, AND IT IS THE COLLECTION'S. Monstrocity backgrounds are
 * drawn per COLLECTION. Matching on project_id or project_name as well
 * -- which this used to do -- hands a collection with no art of its
 * own whatever a SIBLING collection in the same project happens to
 * have, which is why Monstrocity art kept appearing where the Realms
 * tile was wanted. Reported exactly that way.
 */
ok(strpos($LIB, 'monstrocity_theme_collections tc') !== false,
   'the backdrop no longer matches on the collection, which is the only link that is the NFT\'s own');
ok(strpos($LIB, 'WHERE project_id = $pid') === false
   && strpos($LIB, "WHERE project_name = '\$esc'") === false,
   'the backdrop matches a Monstrocity theme by project again, so one collection\'s art leaks onto another\'s');
/*
 * DRIVEN, NOT MATCHED. The checks above prove the SQL is present; they
 * cannot prove it is reached. A stub connection answers the one query
 * this function makes, so the three real outcomes are exercised.
 */
class GfThemeConn {
	public $hit;                      /* does the collection have art? */
	public function __construct($hit) { $this->hit = $hit; }
	public function query($sql)        { return $this->hit ? new GfThemeRes() : new GfThemeNone(); }
	public function real_escape_string($s) { return $s; }
}
class GfThemeRes  { public $num_rows = 1; public function fetch_assoc() { return array('slug' => 'hellknights'); } }
class GfThemeNone { public $num_rows = 0; public function fetch_assoc() { return array(); } }

ok(gaunt_theme_bg(new GfThemeConn(true), 'Any', 11, 101)
   === '/staking/images/monstrocity/hellknights/monstrocity.png',
   'a collection WITH Monstrocity art does not get it');
ok(gaunt_theme_bg(new GfThemeConn(false), 'Any', 12, 102) === '/staking/images/themes/12.jpg',
   'a collection with NO Monstrocity art does not fall back to the Realms tile');
ok(gaunt_theme_bg(new GfThemeConn(false), 'Any', 0, 103) === '',
   'a backdrop is invented when there is no project to key one on');

/* And then the Realms tile, for everything with no art of its own. */
ok((int)strpos($tb, 'monstrocity_theme_collections') < (int)strpos($tb, 'images/themes/'),
   'the realms tile is consulted before the collection art, which drops the battlefield backdrops');
ok(strpos($REN, 'data-bg=') !== false,
   'the fragment does not say why it has no backdrop, so the next report needs a bisect');
ok(strpos($REN, 'gf-has-bg') !== false, 'the renderer never applies the backdrop class');
ok(strpos($UI, '.gf-has-bg::before') !== false, 'the backdrop has no styling, so it will not show');

/* The loadout has to actually pass the count through, or the cap above
   is arithmetic nothing calls. */
ok(preg_match_all('~gaunt_weapon_uses\\(\\$lv, \\$qty\\)~', $LIB) === 2,
   'a loadout branch does not pass how many you hold, so quantity is ignored there');
ok(substr_count($LIB, "'qty' => \$qty") === 2,
   'the offered actions do not carry the quantity, so the UI cannot explain it');

echo "\nthe reward items are usable again\n";
/*
 * REPORTED as a question -- are consumables actually used? Heals and
 * Fast Forward always were. Double Rewards and Random Reward were NOT:
 * their only entry point was the loadout screen, and I deleted it with
 * the coin flip. They change the PAYOUT, not the fight, so they are
 * staked mid-fight now -- which is better than the screen they lost,
 * because committing one while you can see how it is going is a read
 * rather than a blind bet.
 */
$st = gaunt_begin(array('hp' => 100, 'max' => 120), 50, kit(0), 9);
$before = $st['foe']['hp'];
gaunt_act($st, array('type' => 'stake', 'id' => GAUNTLET_C_DOUBLE, 'name' => 'Double'));
ok(in_array(GAUNTLET_C_DOUBLE, $st['staked'], true), 'staking records nothing');
ok($st['foe']['hp'] === $before, 'staking also damaged the opponent, so it costs no turn');
gaunt_act($st, array('type' => 'stake', 'id' => GAUNTLET_C_DOUBLE, 'name' => 'Double'));
ok(count($st['staked']) === 1, 'the same reward item can be staked twice');
/* And the payout has to actually receive them. */
ok(strpos($LIB, '$staked = isset($f[' . "'staked'" . '])') !== false
   && preg_match('~gauntletResolveEncounter\\(\\$conn, \\(int\\)\\$user_id, \\(int\\)\\$enc_id,\\s*\\$staked~', $LIB) === 1,
   'what was staked never reaches gauntletResolveEncounter(), so doubling does nothing');

echo "\na fallen fighter falls visibly\n";
$dead = gaunt_begin(array('hp' => 1, 'max' => 120), 50, kit(9), 4);
$g = 0; while (empty($dead['over']) && $g++ < 40) gaunt_act($dead, bare());
$downs = array();
foreach ($dead['log'] as $e) if ($e['kind'] === 'down') $downs[] = $e;
ok(count($downs) === 1, 'a fight ends without a single down event, so nothing cues the death');
ok(($downs[0]['sfx'] ?? '') === 'ko', 'the fall has no cue');
ok(($downs[0]['who'] ?? '') === 'you', 'the down event names the wrong side');
/* BOTH SIDES. Testing only the one that happened to fall left the
   other branch uncovered, and deleting it passed. */
$kill = gaunt_begin(array('hp' => 9999, 'max' => 9999), 50, kit(0), 6);
$g = 0; while (empty($kill['over']) && $g++ < 200) gaunt_act($kill, weapon(10));
$fd = array(); foreach ($kill['log'] as $e) if ($e['kind'] === 'down') $fd[] = $e;
ok(count($fd) === 1 && $fd[0]['who'] === 'foe',
   'a slain opponent produces no down event, so nothing greys them out');
/* The cue lives in the OTHER sound library -- .ogg under sounds/, not
   .mp3 under audio/sounds/ -- and is the one DHC Arena plays on a KO. */
ok(strpos($UI, "OGG = { ko: 'skullcoinlose' }") !== false,
   'the fall cue is not DHC Arena\'s knockout sound, or is being looked for in the mp3 library');
ok(strpos($UI, ".gf-side.is-down .gf-portrait img") !== false,
   'a fallen fighter is not greyed out');
/* `down` names the side that FELL; every other entry names the actor.
   Without the short-circuit the slump lands on whoever is standing. */
ok(preg_match("~e\\.kind === 'down'[\\s\\S]{0,420}return;~", $UI) === 1,
   'the down entry does not short-circuit, so the death animates on the wrong side');

echo "\na loss costs a fighter, not the run\n";
/*
 * It used to end on the FIRST loss, which is what made a bad third
 * encounter cost the whole run. The rest of the game was already
 * built for this: the deck marks a spent card, labels a dead one
 * "Down", refuses to Fast Forward into one, and carries health
 * between rounds. Only gauntletIsRunOver() was never changed, and
 * gauntlets-redesign.md described the new rule as though it had been.
 */
$over = substr($DB, (int)strpos($DB, 'function gauntletIsRunOver'), 1800);
$over = substr($over, 0, (int)strpos($over, "\n}"));
ok(strpos($over, "outcome='loss'") === false,
   'a single loss ends the run again, so a bad encounter still costs the whole thing');
ok(strpos($over, 'GAUNTLET_MAX_WINS') !== false,
   'a swept run no longer ends, so three wins does not finish it');
ok(strpos($over, 'gn.nft_id NOT IN (SELECT e.player_nft_id') !== false
   && strpos($over, 'FROM gauntlets_nfts gn') !== false,
   'the run does not end on running out of fighters, so it can never end on a loss at all');
/*
 * THE LEGACY ZERO. hp is seeded to GAUNT_HP_BASE at run start, so
 * hp <= 0 means dead -- but a run started before that column existed
 * carries 0 for every card, and reading those as corpses would kill a
 * live run the moment this deploys.
 */
ok(strpos($over, 'OR NOT EXISTS (SELECT 1 FROM gauntlets_nfts z') !== false,
   'hp is trusted even on a run that predates the column, which ends live runs on deploy');
/* And the player has to be told which of the two happened. */
ok(strpos($PG, 'Your fighter is down and out for this run. Send another.') !== false,
   'a loss still tells the player their run is over when it is not');
ok(strpos($PG, 'Your last fighter is down. The run ends here.') !== false,
   'the final loss does not say the run is over');
ok(strpos($PG, "\$swept ? 'Gauntlet Swept!' : 'Out of Fighters'") !== false,
   'the end screen does not say whether the deck ran out or the run was swept');
/* $run is only assigned in the win branch above it. */
ok(strpos($PG, "\$lr = \$conn->query(\"SELECT run_id FROM gauntlets_encounters WHERE id=\$enc_id LIMIT 1\");") !== false,
   'the loss branch reads $run, which is only set inside the win branch');

echo "\nonly a swept run opens a chest at all\n";
/*
 * THE GATE AND THE CONTENTS HAVE TO AGREE. gaunt_chest_contents()
 * tiers its pool by wins, which reads as though one and two win runs
 * pay something -- and that tier table was described to the owner as
 * live when it is not. The gate is a sweep, so $wins at the only call
 * site is always GAUNTLET_MAX_WINS and the lower tiers are unreachable.
 * Reported as "are you implying that a defeat after 1 round yields a
 * chest?". No, and this is what keeps the answer true.
 */
$libNoC  = preg_replace('~/\*.*?\*/~s', '', $LIB);
$pendSrc = substr($libNoC, (int)strpos($libNoC, 'function gaunt_chest_pending'), 320);
ok(strpos($pendSrc, '>= GAUNTLET_MAX_WINS') !== false,
   'the chest opens on fewer than three wins, so a wiped run is rewarded');
/* Claim refuses before contents is ever reached. */
$claimSrc = substr($libNoC, (int)strpos($libNoC, 'function gaunt_chest_claim'), 900);
ok(strpos($claimSrc, 'if (!gaunt_chest_pending($conn, $rid)) return array();') !== false,
   'the claim does not re-check the gate, so a direct post could open a chest on a loss');
ok(strpos($claimSrc, 'gaunt_chest_contents(gaunt_run_wins($conn, $rid)') !== false,
   'the claim passes something other than the run wins, so the tiering cannot be reasoned about');
/* And the docblock must not claim otherwise -- that is what went wrong. */
$cdoc = substr($ENGSRC, (int)strpos($ENGSRC, "What a SWEPT run's chest holds") - 40, 900);
ok(strpos($cdoc, 'ONLY A SWEEP OPENS ONE') !== false,
   'the chest docblock no longer says a sweep is required, which is how the tiers got described as live');

echo "\nthe chest scales with wins and only opens once\n";
ok(gaunt_chest_contents(0, 0, 1) === array(), 'a run with no wins still pays a chest');
/* WITH A HAUL, which is the case the guard actually exists for: at
   zero wins and zero haul the loop runs zero times anyway, so testing
   only that passes with the guard deleted. */
ok(gaunt_chest_contents(0, 6, 1) === array(),
   'a run that won nothing still pays for the salvage it took');
$one = array_sum(gaunt_chest_contents(1, 0, 5));
$three = array_sum(gaunt_chest_contents(3, 0, 5));
ok($one >= 1, 'a single win pays nothing, which is the closed loop the chest exists to break');
ok($three > $one, 'three wins pays no more than one, so the sweep is not worth chasing');
/* Only a sweep reaches the full heal; one win pays the common filler. */
/* Across many seeds: one draw from a pool misses the rare tier by luck
   often enough to pass a pool that wrongly contains it. */
$leaked = false;
for ($i = 0; $i < 300; $i++) {
	$c = gaunt_chest_contents(1, 0, $i);
	if (isset($c[GAUNTLET_C_100]) || isset($c[GAUNTLET_C_75])) { $leaked = true; break; }
}
ok(!$leaked, 'a one-win chest can pay a rare heal, so wins buy quantity but not quality');

/*
 * AND IT IS NOT ALL HEALS. Every chest ever opened was Success
 * percentages, because the pool was those four items and nothing else
 * -- reported as "why are gauntlet chests only ever percent heals".
 * Across 400 sweeps every consumable a player can hold must appear.
 */
$seen = array();
for ($i = 0; $i < 400; $i++)
	foreach (gaunt_chest_contents(3, 0, $i) as $cid => $q) $seen[$cid] = true;
foreach (array(GAUNTLET_C_100 => '100%', GAUNTLET_C_75 => '75%', GAUNTLET_C_50 => '50%',
               GAUNTLET_C_25 => '25%', GAUNTLET_C_FF => 'Fast Forward',
               GAUNTLET_C_DOUBLE => 'Double Rewards', GAUNTLET_C_RANDOM => 'Random Reward') as $cid => $nm)
	ok(isset($seen[$cid]), "a swept run never pays $nm, so the chest is still one kind of item");
/* The tier rule still holds for the new items too: the stakes are not
   filler, and Random Reward is the sweep's own. */
$oneSeen = array();
for ($i = 0; $i < 400; $i++)
	foreach (gaunt_chest_contents(1, 0, $i) as $cid => $q) $oneSeen[$cid] = true;
ok(!isset($oneSeen[GAUNTLET_C_DOUBLE]) && !isset($oneSeen[GAUNTLET_C_RANDOM]),
   'a one-win chest pays a stake item, so wins no longer buy quality');
ok(isset($oneSeen[GAUNTLET_C_FF]),
   'Fast Forward never turns up in a one-win chest, so the common tier is heals only again');

/* GEAR STAYS OUT. Weapons and armour are durable and shared with
   Realms, so paying them from a thrice-daily activity is an economy
   change in another game -- and gaunt_cap_kit() arms the opponent to
   the player's best, so it would partly cancel itself out. */
$chestFn = substr($ENGSRC, (int)strpos($ENGSRC, 'function gaunt_chest_contents'), 1800);
ok(strpos($chestFn, 'updateGear') === false && strpos($chestFn, "'weapon'") === false,
   'the chest mints gear, which is durable and shared with Realms');
ok(array_sum(gaunt_chest_contents(3, 6, 5)) > $three,
   'salvage taken during the run does not swell the chest');
ok(array_sum(gaunt_chest_contents(3, 999, 5)) === array_sum(gaunt_chest_contents(3, GAUNT_CHEST_HAUL_CAP, 5)),
   'the haul bonus is uncapped, which mints consumables without limit');
/* NOT the payout flag. */
ok(strpos($LIB, "UPDATE gauntlets SET chest=1 WHERE id=\$rid AND chest=0") !== false,
   'the chest does not claim atomically, so a double submit pays twice');
ok(strpos(preg_replace('~/\\*.*?\\*/~s', '', $LIB), 'SET reward') === false,
   'the chest writes gauntlets.reward, which is the batch payout\'s flag -- the cron would skip the run');

/* A chest on a DEFEAT screen is a reward for losing. `> 0` meant any
   run that took one opponent down before being wiped still showed one. */
$LIBNC = preg_replace('~/\*.*?\*/~s', '', $LIB);
$pend  = substr($LIBNC, (int)strpos($LIBNC, 'function gaunt_chest_pending'), 320);
ok(strpos($pend, '>= GAUNTLET_MAX_WINS') !== false,
   'the chest opens on any single win, so a wiped run still shows one on the defeat screen');
ok(strpos($pend, 'gaunt_run_wins($conn, $rid) > 0') === false,
   'gaunt_chest_pending still falls through to the one-win test');

echo "\nboth fighters are the same size whatever they are called\n";
/* `margin: 0 auto` makes a grid item fit-content sized, so each side
   sized off its OWN name: the fighter with the longer name got the
   bigger portrait. Measured on a 393pt phone at 160.7pt vs 138pt. */
$side = preg_match('~\.gf-side\s*\{[^}]*\}~', $UI, $m) ? $m[0] : '';
ok($side !== '', 'the .gf-side rule is gone');
ok(strpos($side, 'width: 100%') !== false,
   'the sides are fit-content, so the longer NFT name makes that portrait bigger than the other');
ok(preg_match('~margin:\s*0\s+auto~', $side) !== 1,
   'an auto inline margin is back on .gf-side, which re-sizes each side to its own content');
ok(strpos($side, 'max-width: min(190px, 42vw)') !== false,
   'the side cap is gone, so two half-page portraits push the fight below the fold');

echo "\nspoils are real inventory, not a separate salvage pile\n";
/*
 * They used to be held in the run state and offered as their own
 * "salvage" category that vanished with the run, which made a real
 * weapon taken off a real player look like a temporary token of one.
 * REPORTED as "why are you categorizing earned items separately as
 * salvage and not actually adding them to their inventory".
 */
ok(strpos($LIB, 'if (!gaunt_grant_drop($conn, $uid, $drop)) continue;') !== false,
   'a won fight still files its spoils into the run-scoped salvage pile');
/*
 * AND SILENTLY. The spoils all land at the end of a round, and now
 * that you take everything the opponent used that was up to three
 * equip clacks stacked on the knockout. REPORTED: "don't play the
 * equip sounds when rewarding items at the end of a round."
 */
ok(strpos($LIB, "\$entry = array('who' => 'you', 'kind' => 'loot',\n\t\t\t\t'text' => 'Salvaged their ' . \$word);") !== false,
   'the spoils entry still carries a sound, so a round ends in a pile of equip clacks');
/* The knockout keeps its cue -- that is the one sound the moment needs.
   Driven, not matched: play a fight out and read the entry. */
$koFight = play(GAUNT_HP_BASE, 50, kit(0), 4, function () { return weapon(9); });
$koSfx = '';
foreach ($koFight['log'] as $e) if (($e['kind'] ?? '') === 'down') $koSfx = $e['sfx'] ?? '';
ok($koSfx === 'ko',
   'the knockout lost its sound along with the spoils (got "' . $koSfx . '")');
ok(strpos($LIB, "\$gs['loot'][] = array(") === false,
   'the run state is still being appended to, so spoils die with the run');
ok(strpos($LIB, 'updateAmount($conn, $uid, $cid, 1);') !== false,
   'a salvaged consumable is not actually added to the player\'s consumables');
/* The chest is sized by the haul, which used to be count($gs['loot']).
   With nothing going into loot any more, that count is always 0 and
   every chest silently shrinks to its floor. */
ok(strpos($LIB, "\$gs['haul'] = (int)(\$gs['haul'] ?? 0) + \$got;") !== false,
   'the run no longer counts what it took, so the chest shrinks to its floor');
ok(strpos($LIB, "return (int)(\$gs['haul'] ?? 0) + count(\$gs['loot']);") !== false,
   'gaunt_run_haul does not read the new counter, so the haul bonus is lost');
/* Nothing invented may reach an inventory. */
ok(strpos($LIB, 'if ($cid < 1) return false;') !== false
   && strpos($LIB, 'if ($item_id < 1) return false;') !== false,
   'a drop with no real row behind it is still granted, which mints an item');
ok(preg_match("~if \\(\\\$item_id < 0\\) \\\$gs\\['loot'\\]~", $LIB) === 1,
   'spending salvage does not come out of the run state');
ok(strpos($LIB, "if (\$item_id < 0) {
			/* Salvage, so nothing leaves the inventory. */") !== false,
   'a salvaged heal is deducted from the player\'s real consumables');
ok(preg_match("~if \\(!empty\\(\\\$it\\['loot'\\]\\)\\).{0,80}gf-loot~s", $REN) === 1,
   'salvage is not marked, so it looks like owned gear the player keeps');

echo "\na dead fighter stays dead\n";
/*
 * THE BUG THIS EXISTS FOR. gauntlets_nfts.hp defaults to 0, so a
 * freshly dealt card and a corpse look identical. The first version
 * resolved that by reading 0 as full health -- which RESURRECTED
 * anything that died: a member killed in encounter one came back whole
 * for encounter two, undoing the entire reason health carries across a
 * run.
 */
ok(strpos($LIB, 'return ($f && $f->num_rows) ? 0 : GAUNT_HP_BASE;') !== false,
   'zero health is read as full again, so a fighter killed in one encounter is whole in the next');
ok(strpos($LIB, 'return $hp > 0 ? $hp : GAUNT_HP_BASE;') === false,
   'the resurrecting fallback is back');
/* And new runs are seeded, so the ambiguity stops arising at all. */
/* Inside gauntletStartRun and actually reachable -- a plain search
   finds the statement even when it has been branched out. */
$gsr = strpos($DB, 'function gauntletStartRun');
$gsr_end = strpos($DB, "\n}", $gsr);
ok($gsr !== false && preg_match('~if \\(\\$gn_id\\) @\\$conn->query\\("UPDATE gauntlets_nfts SET hp~',
        substr($DB, $gsr, $gsr_end - $gsr)) === 1,
   'a dealt hand is not seeded at full health, so every card is ambiguous until it fights');

echo "\na drop is visible, not just audible\n";
/*
 * REPORTED: "where are the items when slaying an opponent?" They were
 * dropping. They were invisible. The entry went into the returned
 * $timeline -- which only feeds data-tl, so the client played a sound
 * and animated nothing readable -- and never into $fight['log'], which
 * is what a player can actually see. The victory screen is built from
 * a separate session payload and knew nothing about salvage at all.
 */
ok(strpos($LIB, '$fight[' . "'log'" . '][] = $entry;') !== false,
   'the drop never reaches the readable log, so it plays a sound and vanishes');
ok(strpos($LIB, '$fight[' . "'drop'" . '] = $word;') !== false,
   'the fight does not record what was taken, so the victory screen cannot name it');
/* Saved immediately: the drop happens AFTER the turn's normal save, so
   without a second write it is lost on the next read. */
$dropblk = substr($LIB, strpos($LIB, 'if (!empty($fight[' . "'over'" . ']) && ($fight['));
/* Wide enough for the whole win block; it has grown twice. */
$dropblk = substr($dropblk, 0, 2600);
ok(strpos($dropblk, 'gaunt_fight_save($conn, $e, $fight);') !== false,
   'the drop is not persisted after it is added, so it is lost on the next read');
ok(strpos($PG, "'drop'       => " . '$gf_drop,') !== false,
   'the victory screen is not told what dropped');
ok(strpos($PG, 'foreach ($rr_drops as $rd):') !== false,
   'the victory screen does not list the salvage');
ok(strpos($LIB, '$fight[\'drops\'][] = array(\'label\' => $word, \'icon\' => $dico);') !== false,
   'the fight records no list of what was taken, so the victory screen can only name one item');
/* With a picture, the same one the salvage wears in the loadout. */
ok(strpos($PG, "htmlspecialchars(\$rr_ico !== '' ? \$rr_ico : 'skull')") !== false,
   'the salvage line is words only, where every other reward on that screen has an icon');
/* A MISSING FILE MUST SHOW SOMETHING. Hiding the img turned a bad path
   into "no icon" with nothing to chase; the currency beside it has
   always fallen back to the skull. */
$rrBody = (string) file_get_contents(__DIR__ . '/gauntlets-body.php');
$rrBlk  = substr($rrBody, (int)strpos($rrBody, '$rr_drops as $rd'), 1100);
ok(strpos($rrBlk, 'onerror="this.src=\'icons/skull.png\'"') !== false,
   'a drop icon that fails to load hides itself instead of falling back');
/* Chosen once, where the drop is recorded, so the victory screen and
   the loadout cannot disagree about what was taken. */
ok(strpos($PG, "\$last_result['drop_icon']") !== false,
   'the victory screen picks its own icon again, which can disagree with the loadout');
ok(strpos($LIB, '$fight[\'drop_icon\'] = $dico;') !== false,
   'the drop is stored without an icon, so the victory screen has nothing real to draw');
ok(strpos($LIB, "return \$pct > 0 ? (\$pct . '-success') : '';") !== false,
   'a salvaged heal has no real consumable icon');

echo "\nno control is left looking disabled by a stale hover\n";
/* A tap leaves :hover stuck on a phone. .gf-btn:hover:not(:disabled) is
   0-3-0 and outranked .gf-go (0-1-0) AND .gf-go:hover (0-2-0), so after
   one tap Continue wore the generic hover fill with .gf-go's dark ink:
   measured #1a4663 behind #07111d on the reported screenshot. */
$uiNoHover = preg_replace(array('~/\*.*?\*/~s', '~@media \(hover: hover\) \{.*?\n\}~s'),
                          array('', ''), $UI);
ok(strpos($uiNoHover, ':hover') === false,
   'a :hover rule sits outside @media (hover: hover), so one tap leaves it stuck on a phone');
ok(strpos($UI, '.gf-go:hover:not(:disabled)') !== false,
   'the primary button hover is less specific than the generic one, so the generic fill repaints it');

echo "\nthe music survives the first refused play\n";
/* play() is always refused on load -- nothing has been tapped yet. */
ok(strpos($UI, 'if (cur === key && playing && !el.paused) return;') !== false,
   'the track guard trusts `cur` alone, so a refused first play silences the whole fight');
/* The handler also repaints the button now; what this pins is that the
   flag is set from the RESOLUTION, not from the request. */
ok(preg_match('~pr\.then\(function \(\) \{ playing = true;~', $UI) === 1
   && preg_match('~function \(\) \{ playing = false;~', $UI) === 1,
   'nothing records whether the track actually started, so a refusal cannot be retried');
ok(strpos($UI, "document.addEventListener('pointerdown', unlock, true);") !== false,
   'the only retry is inside the fetch .then(), where the tap\'s gesture token is already spent');

echo "\nthe masthead gets out of the way of a phone fight\n";
/* Desktop has the room and keeps them -- 'It's fine on browser'. */
ok(strpos($PG, '($state === \'encounter\') ? \' hide-in-fight\' : \'\'') !== false,
   'the masthead is hidden outside a live fight too, so the page loses its title');
$mq = preg_match_all('~@media \(max-width: 600px\) \{(.*?)\n\}~s', $PG, $mm)
	? implode("\n", $mm[1]) : '';
ok(strpos($mq, '.hide-in-fight { display: none; }') !== false,
   'the masthead is hidden at every width, not just on a phone where the room is short');
/* Read BEFORE resolving -- resolving is what closes the encounter. */
ok(strpos($PG, '$gf_closing = gaunt_fight_get($conn, $enc_id);')
   < strpos($PG, '$outcome = gauntletResolveFight($conn, $user_id, $enc_id);'),
   'the salvage is read after the encounter resolves rather than before');

echo "\na count and a remaining action cannot be confused\n";
/*
 * REPORTED: "I have 2 pistols and 1 tactical katana in realms, why do
 * I have 8 and 5 in gauntlets?" The arithmetic was right -- a level-3
 * pistol is 4 swings and two copies is 8 -- but a bare number beside
 * an item reads as how many you own. The label was the bug.
 *
 * So: an x is always a COUNT, a word is always REMAINING ACTIONS, and
 * never the other way round.
 */
/* Both badges read "uses" -- one unit for weapons and armour alike,
   and the same word as gaunt_weapon_uses(), which computes it. */
ok(substr_count($REN, "use<?php echo (int)" . '$' . "it['left'] === 1 ? '' : 's'") === 2,
   'a weapon or armour badge is a bare number again, which reads as a quantity');
ok(strpos($REN, '> swings</em>') === false && strpos($REN, 'swings left this run') === false,
   'the weapon badge says "swings" again, so weapons and armour are counted in different units');
ok(substr_count($REN, '<i class="gf-qty">') === 2 && strpos($UI, '.gf-qty ') !== false,
   'how many of a weapon you hold is not shown, so the swing total looks arbitrary');
/* Heals and stakes genuinely ARE counts, so they keep the x. */
ok(substr_count($REN, '>&times;<?php echo (int)$it[\'have\']') === 2,
   'the heal or stake badge no longer reads as a count');
/* Salvage is not something you hold -- it ends with the run. */
ok(strpos($REN, "'how many you hold' : 'salvaged this run'") !== false,
   'a salvaged medkit claims to be something you own, when it dies with the run');

echo "\nthe opponent fights out of its own real inventory\n";
/*
 * The opponent's actions come from the rival player's REAL items, and
 * those same items are what you take off them. The fight used to carry
 * tiers only, which left the spoils nothing to name -- so they came out
 * as an invented "medkit" healing an invented 40%. REPORTED as "where
 * the heck are you getting medkits from".
 */
function gf_kit($pct, $cid) {
	return array('weapon_level' => 0, 'armor_level' => 0, 'can_heal' => $cid > 0,
	             'heal_cid' => $cid, 'heal_pct' => $pct);
}
function gf_heal_gain($pct, $cid) {
	$f = gaunt_begin(array('hp' => 120, 'max' => 120), 50, gf_kit($pct, $cid), 7);
	$f['foe']['hp'] = (int)round($f['foe']['max'] * 0.2);   /* below the heal gate */
	$before = $f['foe']['hp'];
	gaunt_foe_turn($f);
	return $f['foe']['hp'] - $before;
}
$g75  = gf_heal_gain(75,  GAUNTLET_C_75);
$g100 = gf_heal_gain(100, GAUNTLET_C_100);
ok($g75 > 0 && $g100 > $g75,
   'the opponent heals the same amount whatever consumable it holds, so the number is invented');
/* 75% of a 120 pool is 90, and from 24hp that does not clip the cap --
   so this is the raw figure the consumable is worth, not a clamp. */
ok($g75 === (int)round(120 * 75 * GAUNT_HEAL_FRACTION),
   'a 75% Success in the opponent\'s hands does not heal what a 75% Success is worth');

/* No real consumable behind it means no heal spoil at all, rather than
   a stand-in. Old fights saved before the kit carried one land here. */
$fs = gaunt_begin(array('hp' => 120, 'max' => 120), 50, gf_kit(0, 0), 7);
$fs['log'] = array(array('who' => 'foe', 'kind' => 'heal'));
$heals = 0;
foreach (gaunt_spoils($fs) as $sp) if ($sp['kind'] === 'heal') $heals++;
ok($heals === 0, 'a heal with no real consumable behind it still drops something invented');

$fr = gaunt_begin(array('hp' => 120, 'max' => 120), 50,
	array('weapon_level' => 3, 'armor_level' => 0, 'can_heal' => true,
	      'weapon_id' => 12, 'weapon_name' => 'Tactical Katana',
	      'heal_cid' => GAUNTLET_C_75, 'heal_pct' => 75), 7);
$fr['log'] = array(array('who' => 'foe', 'kind' => 'hit', 'sfx' => 'tacticalkatana'),
                   array('who' => 'foe', 'kind' => 'heal'));
$byKind = array();
foreach (gaunt_spoils($fr) as $sp) $byKind[$sp['kind']] = $sp;
ok(($byKind['weapon']['name'] ?? '') === 'Tactical Katana'
   && (int)($byKind['weapon']['item_id'] ?? 0) === 12,
   'the salvaged weapon does not name the real row it came off');
ok((int)($byKind['heal']['cid'] ?? 0) === GAUNTLET_C_75,
   'the salvaged heal is not a real consumable the player could own');

/* The cap decides the TIER; the pick must then be a row the opponent
   actually owns at or below it, not their best one relabelled. */
ok(strpos($LIB, 'AND t.level <= $lv') !== false,
   'gaunt_best_item ignores the cap, so the opponent fields gear it is not allowed to');
ok(strpos($LIB, 'if (getCurrentAmount($conn, (int)$user_id, $cid) > 0) return (int)$cid;') !== false,
   'gaunt_best_heal does not return the consumable actually owned');

echo "\nsalvaged medkits stack instead of multiplying into rows\n";
/* Two 40% medkits rendered two identical "Heal 40% x1" buttons, which
   reads as items being minted. REPORTED exactly that way. */
ok(strpos($LIB, 'if (isset($loot_heal[$key])) { $out[\'heals\'][$loot_heal[$key]][\'have\']++; continue; }') !== false,
   'each salvaged medkit still gets its own button, so two of a kind read as duplicates');
ok(strpos($LIB, '\'cid\' => $cid, \'pct\' => $pct, \'have\' => 1,') !== false,
   'the stacked medkit does not start its count at one');
/* Weapons must NOT be folded together: each carries its own uses. */
ok(strpos($LIB, '$out[\'weapons\'][] = array(\'type\' => \'weapon\', \'id\' => $id, \'loot\' => true,') !== false
   && strpos($LIB, '$loot_wpn') === false,
   'salvaged weapons were stacked too, which sums pools of uses that are not interchangeable');
/* TWO of them: the weapon branch and the heal branch. Matching the
   markup alone passes on the weapon's tag whatever the heal does. */
ok(substr_count($REN, 'class="gf-loot"') === 2,
   'a salvaged heal carries no salvage tag, so it is indistinguishable from an owned consumable');

echo "\nthe deck shows what each card is carrying\n";
/*
 * Picking who to send is the same judgement Fast Forward asks for, and
 * was just as blind: health persists across a run, so a card that
 * fought and survived is not the card it was.
 */
ok(strpos($PG, 'gaunt_hand_hp($conn, intval($active_run[') !== false,
   'the hand is not annotated with health, so the deck is picked blind');
ok(strpos($PG, "gf_bar((int)" . '$' . "card['hp'], (int)" . '$' . "card['max'], 'hand')") !== false,
   'the hand cards show no health bar');
/*
 * USED AND DOWN ARE DIFFERENT THINGS. Fast Forward swaps the fighter
 * WITHOUT writing an encounter row, so a card can be hurt -- even
 * killed -- without ever being marked used.
 */
ok(strpos($PG, "<span class=\"played-label\">Down</span>") !== false,
   'a downed card is not distinguished from a used one');
ok(strpos($PG, '$out  = !empty($card[' . "'played'" . ']) || !empty($card[' . "'down'" . ']);') !== false,
   'a downed card is still selectable, and sending one loses the encounter instantly');
/*
 * ONCE, AND IN THE SHELL. The fight's CSS, its <audio> and its script
 * are loaded by gauntlets.php and never by the body -- the body is
 * what gets swapped between rounds, and a second <audio> arriving in a
 * fragment is both a duplicate player and the restart the swap exists
 * to prevent. Every state still gets the CSS because the shell is
 * always there.
 */
$SHELL = (string) file_get_contents(__DIR__ . '/gauntlets.php');
$BODY  = (string) file_get_contents(__DIR__ . '/gauntlets-body.php');
ok(substr_count($SHELL, "include __DIR__ . '/gauntlets-fight-ui.php';") === 1,
   'the shell does not include the fight UI exactly once, so the deck renders unstyled or the player is doubled');
ok(strpos($BODY, 'gauntlets-fight-ui.php') === false,
   'the swapped body carries the fight UI, so every round change rebuilds the <audio> and restarts the music');
ok(strpos(preg_replace('~/\*.*?\*/~s', '', $BODY), '<audio') === false,
   'there is an <audio> element inside the part of the page that gets replaced');

echo "\nboth encounter queries feed the renderer everything it reads\n";
/*
 * TWO QUERIES, ONE RENDERER. gauntletGetPendingEncounter() builds the
 * first paint and ajax/gauntlet-fight.php builds every turn after it.
 * The second is leaner on purpose, so a field the renderer reads can
 * exist on the first paint and vanish the moment a swing swaps the
 * arena in -- which is exactly what happened to the opponent's avatar
 * and name: present on load, gone on the first attack.
 *
 * Derived rather than listed, so a field added to the renderer
 * tomorrow is covered without anyone remembering to come back here.
 */
$encKeys = array();
if (preg_match_all('~\$enc\[\'([a-z_]+)\'\]~', $REN, $em)) $encKeys = array_unique($em[1]);
ok(count($encKeys) >= 8, 'the renderer\'s encounter fields could not be read (' . count($encKeys) . ')');

/* The page's side is the query PLUS the $gf_enc the body builds from
   it, which is where the two images are attached. */
$pendSql = substr($DB, (int)strpos($DB, 'function gauntletGetPendingEncounter'), 2000)
         . (string) file_get_contents(__DIR__ . '/gauntlets-body.php');
/* Through the post-fetch assignments too: getIPFS() and the facing are
   attached to $enc there, not selected. */
$ajxSql  = substr($AJX, 0, (int)strpos($AJX, '$enc = $q->fetch_assoc();') + 1200);
$missPend = array(); $missAjx = array();
foreach ($encKeys as $k) {
	/* Either selected under that alias, or assigned onto $enc after. */
	if (strpos($pendSql, $k) === false) $missPend[] = $k;
	if (strpos($ajxSql,  $k) === false) $missAjx[]  = $k;
}
ok(!$missPend, 'the page query does not supply: ' . implode(', ', $missPend));
ok(!$missAjx,  'the turn query does not supply: ' . implode(', ', $missAjx)
             . ' -- those fields vanish from the arena on the first swing');
/* Selecting ou.* without joining users is a SQL error on every turn
   rather than a silent empty, but it is a cheap thing to pin. */
foreach (array('$AJX' => $AJX, '$DB' => $pendSql) as $what => $sql) {
	if (strpos($sql, 'ou.username') === false) continue;
	ok(strpos($sql, 'users ou') !== false,
	   "$what selects ou.* without joining users, which errors the whole query");
}

echo "\nevery choice carries its own picture, and names its owner\n";
/* REPORTED: "icons are not shown under recover and stake on the battle
   screen." Only ATTACK had them; armour, heals and stakes had none. */
ok(substr_count($REN, "icons/<?php echo htmlspecialchars(\$it['slug']); ?>.png") === 4,
   'armour, heals or stakes are still drawn without their icon');
ok(substr_count($LIB, "'slug' => 'shield'") === 2,
   'an armour entry (owned or salvaged) carries no icon slug');
/* Three: the owned heals, the salvaged heals and the two stakes. */
ok(substr_count($LIB, "'slug' => gaunt_consumable_slug(\$cid)") === 3,
   'a heal or stake entry carries no icon slug for the button to draw');
/* Every one of the seven consumables resolves, not just the heals. */
foreach (array(GAUNTLET_C_100 => '100-success', GAUNTLET_C_75 => '75-success',
               GAUNTLET_C_50 => '50-success', GAUNTLET_C_25 => '25-success',
               GAUNTLET_C_FF => 'fast-forward', GAUNTLET_C_DOUBLE => 'double-rewards',
               GAUNTLET_C_RANDOM => 'random-reward') as $cid => $want) {
	ok(gaunt_consumable_slug($cid) === $want,
	   "consumable $cid resolves to '" . gaunt_consumable_slug($cid) . "', not '$want'");
}
/* Points, not currency -- that is what the stake actually pays. */
ok(strpos($LIB, "GAUNTLET_C_RANDOM => 'Random points'") !== false,
   'the random stake still says "currency", which is not what it pays');

/* WHO you are fighting, in the arena rather than only in the history. */
ok(strpos($REN, 'function gf_owner(') !== false,
   'there is no owner line, so a fight does not say who is behind the card');
ok(substr_count($REN, 'gf_owner(') === 3,
   'the owner line is drawn for only one side of the fight');
ok(strpos($REN, "\$enc['opponent_username']") !== false,
   'the opponent owner is not read from the encounter');
ok(preg_match('~\.gf-owner span\s*\{[^}]*text-overflow:\s*ellipsis~s', $UI) === 1,
   'the owner name can wrap, which pushes the arena down a phone screen');

echo "\nthe fighters face each other where the theme says which way they look\n";
/*
 * A Monstrocity theme records its art's facing, positionally against
 * its collection list. Now that collections are attached to themes,
 * the arena can infer it. THE RULE IS MONSTROCITY'S OWN
 * (monstrocity.php): flip player one when its art faces Left, player
 * two when its art faces Right -- the left fighter looks right, the
 * right fighter looks left.
 */
ok(gaunt_facing_at('Left', 0) === 'Left', 'a single orientation is not read');
/* ONE VALUE APPLIES TO EVERY COLLECTION, which is the special case the
   Monstrocity client already makes -- not just the first one. */
ok(gaunt_facing_at('Right', 3) === 'Right',
   'a single orientation stops applying past the first collection');
ok(gaunt_facing_at('Left,Right', 1) === 'Right', 'the list is not read positionally');
ok(gaunt_facing_at('Left,Right', 9) === '', 'an index past the list invents a facing');
ok(gaunt_facing_at('', 0) === '', 'an empty orientations string invents a facing');

ok(gaunt_flip_for('Left',  'you') === true,  'a left-facing player is not turned to face the opponent');
ok(gaunt_flip_for('Right', 'you') === false, 'a right-facing player is flipped away from the opponent');
ok(gaunt_flip_for('Right', 'foe') === true,  'a right-facing opponent is not turned to face the player');
ok(gaunt_flip_for('Left',  'foe') === false, 'a left-facing opponent is flipped away from the player');
/* Seeded, replayable fights: guessing would face the same encounter two
   ways on two loads. */
foreach (array('', 'Random') as $unknown)
	foreach (array('you', 'foe') as $side)
		ok(gaunt_flip_for($unknown, $side) === false,
		   "a '$unknown' facing is guessed at on the $side side instead of being left alone");

/* THE DOWNED STATE SETS ITS OWN TRANSFORM, so the flip has to compose
   with it rather than be replaced by it -- hence a variable. */
/* On the PORTRAIT rule specifically -- the slump keyframes contain the
   same string, so a loose search passes with the base rule deleted. */
ok(preg_match('~\.gf-portrait img \{[^}]*transform: scaleX\(var\(--gf-flip, 1\)\)~s', $UI) === 1,
   'the flip is not applied to the portrait');
/* The is-down RULE, not the keyframes -- both end in the same string. */
ok(preg_match('~\.gf-side\.is-down \.gf-portrait img \{[^}]*scaleX\(var\(--gf-flip, 1\)\)~s', $UI) === 1,
   'the downed transform drops the flip, so a fallen fighter turns back around');
ok(strpos($UI, '100% { transform: scale(.96) rotate(-2deg) scaleX(var(--gf-flip, 1)); } }') !== false,
   'the slump keyframes drop the flip, so a fighter spins as it falls');
ok(substr_count($REN, "echo 'style=\"--gf-flip:-1\"'") === 2,
   'only one side of the arena can be flipped');
/*
 * THE RENDERER MUST NOT QUERY. It has no $conn -- it is handed an $enc
 * and prints it -- and reaching for one was a fatal on the live page
 * the moment a fight drew: "Call to a member function query() on
 * null". Both callers have a connection and resolve the facing onto
 * $enc, the same way they already do for the portraits.
 */
ok(strpos(preg_replace('~/\*.*?\*/~s', '', $REN), '$conn') === false,
   'the renderer reaches for a database connection it does not have');
$bodySrc = (string) file_get_contents(__DIR__ . '/gauntlets-body.php');
foreach (array('gauntlets-body.php' => $bodySrc, 'ajax/gauntlet-fight.php' => $AJX) as $f => $src) {
	ok(preg_match('~gaunt_flip_for\(\s*gaunt_nft_facing\(~', $src) === 1,
	   "$f does not resolve which way the fighters face");
	ok(strpos($src, "'you')") !== false && strpos($src, "'foe')") !== false,
	   "$f resolves the facing for only one side");
}
/* Not filtered on background: a theme with no battlefield art still
   knows which way its NFTs look. */
$facing = substr($LIB, (int)strpos($LIB, 'function gaunt_nft_facing'), 900);
ok(strpos($facing, 'background = 1') === false,
   'the facing lookup requires a battlefield background, so themed art with no backdrop never turns');

echo "\nsharp edges and the platform's own button fill\n";
/*
 * REPORTED: "everything is rounded in Gauntlets ... the buttons also
 * don't have gradients either". Every other screen is square-cornered
 * and carries the lit solid from polish.css.
 */
$SHELL2 = (string) file_get_contents(__DIR__ . '/gauntlets.php');
foreach (array('gauntlets.php' => $SHELL2, 'gauntlets-fight-ui.php' => $UI) as $f => $css) {
	/* Matched then filtered, NOT a negative lookahead: \s* backtracks
	   and hands the space back, so (?!50%) passes on " 50%". */
	$bare = 0;
	if (preg_match_all('~border-radius:\s*([^;}]+)~', $css, $rm))
		foreach ($rm[1] as $v) if (trim($v) !== '50%') $bare++;
	/* 50% is kept: an avatar is a circle on every screen here, see
	   dist/flexbox.css. Anything else is a rounded rectangle. */
	ok($bare === 0, "$f still rounds $bare rectangle(s)");
}
/* The fill comes from polish.css -- but polish.css can be turned off
   with ?polish=0, and a var() that resolves to nothing invalidates the
   WHOLE background, which would leave the buttons transparent rather
   than merely unpolished. So each token carries the literal. */
foreach (array('--gf-fill:', '--gf-press:', '--gf-ghost:') as $tok) {
	$i = strpos($SHELL2, $tok);
	ok($i !== false, "$tok is not defined, so the buttons have no fill");
	if ($i === false) continue;
	/* Scoped to this declaration only -- a 220 char window ran straight
	   into the NEXT token and found its fallback instead. */
	$decl = substr($SHELL2, $i, (int)strpos($SHELL2, ';', $i) - $i);
	ok(strpos($decl, 'linear-gradient') !== false,
		"$tok has no literal fallback, so ?polish=0 makes the buttons transparent");
}
/* BOTH of them: .btn-fight and .btn-start. Testing for one match
   passes with the other still flat. */
ok(substr_count($SHELL2, 'background: var(--gf-fill), #00c8a0;') === 2,
   'one of the page\'s two solid buttons is a flat fill again');
ok(strpos($UI, 'background: var(--gf-fill), #00c8a0;') !== false,
   'Continue is a flat fill again');
ok(strpos($UI, 'background: var(--gf-ghost), #123349;') !== false,
   'the action buttons lost the quieter ramp an outline control gets');
/* The Fast Forward button sits right under the hint. */
ok(preg_match('~\.gf-hint\s*\{[^}]*margin:\s*10px 0 1[0-9]px~', $UI) === 1,
   'the hint has no space under it, so it reads as one block with the Fast Forward button');

echo "\nthe matchup is on screen, and is worth what it says\n";
/*
 * REPORTED: "all the health is the same at 120, so I don't know if the
 * original spread based on the projects is applying." It was applying
 * -- as the OPPONENT's starting health, 116/120/124 against a flat
 * 120 -- but nothing named it. Measured over 4000 mirrored fights per
 * matchup, that health edge is worth 70.1% / 49.6% / 30.2%, which is
 * the 70/50/30 the run history has always printed. The spread is
 * correct; it was invisible.
 */
ok(strpos($REN, '$gf_wc  = (int)($fight[\'wc\'] ?? 50);') !== false,
   'the fight screen does not read the matchup, so the spread stays invisible');
ok(strpos($REN, 'class="gf-match is-') !== false
   && preg_match('~\.gf-match\s*\{[^}]*justify-content:\s*center~s', $UI) === 1,
   'the matchup is read but never drawn');
ok(preg_match('~\.gf-match\.is-good i\s*\{~', $UI) === 1
   && preg_match('~\.gf-match\.is-bad\s+i\s*\{~', $UI) === 1,
   'a strong and a weak matchup look the same, so the chip says nothing at a glance');
/* Under the arena, not inside the VS column: that column is `auto` in
   a 1fr/auto/1fr grid, so width in there comes out of the portraits. */
ok(strpos($REN, '<div class="gf-match') > strpos($REN, '</div>
  </div>'),
   'the matchup chip sits inside the arena grid, where it squeezes the portraits');

/* THE NUMBERS THEMSELVES. These are tuned, not arbitrary: widening the
   spread to 0.88/1.12 measured 96.7% / 3.6%, which is a foregone
   conclusion rather than a matchup. Pinned so a later "make it matter
   more" cannot quietly pass. */
ok(abs(GAUNT_FOE_HP_GOOD - 0.97) < 0.0001 && abs(GAUNT_FOE_HP_BAD - 1.03) < 0.0001,
   'the matchup multipliers moved; at 0.94 a strong matchup wins 82% and at 0.88 it wins 97%');
ok(gaunt_foe_hp(70) === 116 && gaunt_foe_hp(50) === 120 && gaunt_foe_hp(30) === 124,
   'the opponent health spread is no longer 116/120/124');

echo "\nthe opened chest is lit, not a cut-out\n";
/*
 * REPORTED: "the chest open doesn't look good because it doesn't have
 * the glow". It was one open.webp with a drop shadow. The daily
 * reward settles on three layers and so does this: the art, the
 * chest's own light over it, and a pool on the floor underneath --
 * which is what stops it floating, since a glowing object seats
 * itself by lighting what it stands on.
 */
ok(strpos($BODY, 'images/chest/glow.webp') !== false,
   'the opened chest has no glow layer, so it is a flat cut-out');
ok(strpos($UI, '.gchest-art::before') !== false,
   'the opened chest casts no light on the floor, so it floats');
ok(strpos($UI, 'aspect-ratio: 480 / 497') !== false,
   'the chest layers are not held to the art\'s own shape, so they stretch');
/* The pool must be its OWN sized box: a full-bleed layer gets clipped
   to the block and reads as a hard edge. missions-claim-modal.php has
   the same note for the same reason. */
/*
 * AND IT NEEDS ROOM TO FADE. missions-claim-modal.php puts a 320x118
 * pool under a 210x217 chest -- 152% of its width, 54% of its height,
 * and those numbers were tuned by eye. I first shipped 108% x 24%,
 * barely wider than the chest, so the gradient had nowhere to fall off
 * and its own box edge read as a hard line left, right and below.
 */
$pool = preg_match('~\.gchest-art::before\s*\{([^}]*)\}~s', $UI, $pm) ? $pm[1] : '';
ok($pool !== '', 'the floor pool is gone');
preg_match('~width:\s*(\d+)%~', $pool, $pw);
preg_match('~height:\s*(\d+)%~', $pool, $ph);
ok(!empty($pw[1]) && (int)$pw[1] >= 140,
   'the floor pool is only ' . (empty($pw[1]) ? '?' : $pw[1]) . '% as wide as the chest; it needs room to fade');
ok(!empty($ph[1]) && (int)$ph[1] >= 45,
   'the floor pool is only ' . (empty($ph[1]) ? '?' : $ph[1]) . '% as tall as the chest; it needs room to fade');
/* The last stop must be transparent AND land inside the box, or the
   gradient is still going when the element ends. */
ok(preg_match('~rgba\(0,200,160,0\)\s*(\d+)%\)~', $pool, $ps) === 1 && (int)$ps[1] <= 85,
   'the pool gradient is not fully transparent before its own edge, so the box shows as a line');
/*
 * AND BLURRED, WHICH IS WHAT ACTUALLY SETTLES IT. Widening the box and
 * ending the gradient inside it was still reported as hard on the left
 * and right, and I could not reproduce that from here at any size --
 * so the fix stopped being a number to tune. A blurred layer has no
 * boundary to find whatever the stops say.
 */
ok(preg_match('~filter:\s*blur\((\d+)px\)~', $pool, $pb) === 1 && (int)$pb[1] >= 8,
   'the floor pool is not blurred, so its own box edge can show as a line again');
ok(strpos($UI, '.gchest-glow { animation: none; }') !== false,
   'the chest glow keeps pulsing for a player who asked for reduced motion');

echo "\nthe soundtrack survives a round\n";
/*
 * REPORTED: "the music should play when opening gauntlets and not get
 * interrupted between rounds ... rounds move too quick for that ...
 * only win music on gauntlet ends after the third win."
 */
$UIF = (string) file_get_contents(__DIR__ . '/gauntlets-fight-ui.php');
$AJP = (string) file_get_contents(__DIR__ . '/ajax/gauntlet-page.php');
$ST  = (string) file_get_contents(__DIR__ . '/gauntlets-state.php');

/* No health bands. Those were the restarts mid-fight. */
$UIFNC = preg_replace('~/\*.*?\*/~s', '', $UIF);
ok(strpos($UIFNC, 'frantic') === false && strpos($UIFNC, 'doom') === false,
   'the track still changes with the fighter\'s health, which reads as the song restarting');
/* The mood is the PAGE's, worked out server-side, and only a finished
   run moves it off the theme. */
ok(strpos($ST, 'function gaunt_page_mood') !== false,
   'nothing decides the page mood, so the fight picks the track again');
ok(strpos($ST, "if (\$state !== 'run_over') return 'theme';") !== false,
   'a mood other than the theme can be chosen mid-run, so a round change cuts the music');
ok(strpos($ST, "return \$wins >= GAUNTLET_MAX_WINS ? 'win' : 'lose';") !== false,
   'the win track is not gated on sweeping the gauntlet');
ok(strpos($UIF, "var m = page ? page.getAttribute('data-mood') : '';") !== false,
   'the player does not read the page mood, so the server\'s decision is ignored');

/* Started on open, not on the first swing. */
/* The INTENT, not two adjacent lines: the area guard covers wire() only,
   and music() runs whether or not a fight is on screen. Pinning the
   exact pair broke the moment a third call joined boot(). */
$bootFn = substr($UIF, (int)strpos($UIF, 'function boot() {'), 320);
$bootFn = substr($bootFn, 0, (int)strpos($bootFn, "\n  }"));
ok(strpos($bootFn, 'if (area) wire(area);') !== false,
   'boot() no longer guards wire() on there being an arena');
ok(preg_match('~^\s*music\(moodFrom\(\)\);~m', $bootFn) === 1,
   'the music only starts once there is a fight on screen');
ok(strpos($UIF, 'window.GF_BOOT = boot;') !== false,
   'the fight cannot be re-wired after a body swap, so a swapped-in arena is dead');

/* The round change must not navigate. */
ok(strpos($PG, "fetch('ajax/gauntlet-page.php'") !== false,
   'a round change still posts and redirects, which tears the player down');
ok(strpos($PG, 'if (window.GF_BOOT) GF_BOOT();') !== false,
   'the swapped body is never handed to the fight script');
ok(strpos($PG, "if (!f || f.id === 'gf-form') return;") !== false,
   'the page swap swallows the fight\'s own turn form');
/*
 * .submit() FIRES NO SUBMIT EVENT, so anything using it walks straight
 * past the delegated handler and reloads the page -- which restarts
 * the soundtrack. Both of the page's programmatic submits (the card
 * picker and Fast Forward) must go through GAUNT_POST first. Fast
 * Forward was missed on the first pass and found by auditing for this.
 */
ok(substr_count($PG, 'if (!window.GAUNT_POST || !GAUNT_POST(f))') === 2,
   'one of the two programmatic submits (card pick, Fast Forward) does not route through the swap');
ok(preg_match('~getElementById\(.(?:pick|ff)-form.\)\.submit\(\)~', $PG) !== 1,
   'a form is submitted directly by id, which fires no submit event and reloads the page');
ok(strpos($PG, "var f = document.getElementById('ff-form');") !== false,
   'Fast Forward still calls .submit() on the form directly, which reloads the page mid-run');
ok(preg_match('~getElementById\(.ff-form.\)\.submit\(\)~', $PG) !== 1,
   'Fast Forward submits the form directly, bypassing the swap');
/* One implementation of the actions, included by both. */
ok(strpos($AJP, "require __DIR__ . '/../gauntlets-actions.php';") !== false,
   'the endpoint does not run the page\'s own action code, so the two can drift');
ok(strpos($AJP, "require __DIR__ . '/../gauntlets-body.php';") !== false,
   'the endpoint does not render the page\'s own body');
ok(strpos($AJP, 'gauntlets-fight-ui.php') === false,
   'the endpoint ships the fight UI, so every swap adds another <audio> to the page');
/* The no-JS path has to keep working on its own. */
ok(strpos($PG, "header('Location: gauntlets.php');") !== false,
   'the post-and-redirect fallback is gone, so a player without JavaScript cannot act');
ok(strpos($PG, '.catch(function () { form.submit(); });') !== false,
   'a failed swap leaves the player stuck instead of falling back to a real post');
ok(strpos($UI, "if (defined('GF_UI_DONE')) return;") !== false,
   'the fight UI is not guarded, so including it twice duplicates the audio element');

echo "\na swapped fighter brings its own health\n";
/*
 * REPORTED: health stayed depleted after a swap. gauntletFastForward()
 * rewrites gauntlets_encounters.player_nft_id and nothing else -- the
 * live fight is a JSON blob on the SAME ROW and kept the old fighter's
 * pool, so the swap appeared to do nothing at all.
 */
ok(strpos($LIB, 'function gaunt_fight_swap') !== false,
   'nothing replaces the fighter in a live fight, so a swap keeps the old health');
ok(strpos($PG, 'gaunt_fight_swap($conn, $enc_id,') !== false,
   'the page does not swap the fighter after a successful Fast Forward');
/*
 * AND THE OPPONENT KEEPS ITS DAMAGE. Rebuilding the fight would heal
 * them, which turns Fast Forward into "reset the enemy" -- chip down,
 * swap, repeat, for the price of an item that exists to fix a bad
 * draw. Only the player's side may be touched.
 */
$swapfn = substr($LIB, strpos($LIB, 'function gaunt_fight_swap'));
$swapfn = substr($swapfn, 0, strpos($swapfn, "\n}\n") + 2);
ok(strpos($swapfn, "\$f['foe']") === false,
   'the swap writes the opponent\'s side, so Fast Forward heals them and can be farmed');
ok(strpos($swapfn, "\$f['you']['arm']      = 0;") !== false,
   'a fresh fighter inherits the previous one\'s armour');
ok(strpos($swapfn, "if (!\$f || !empty(\$f['over'])) return false;") !== false,
   'a finished fight can be swapped into');

echo "\nFast Forward shows what it is swapping to\n";
/* Health carries, so the swap is entirely a judgement about the
   replacement's condition -- offering it blind offers nothing. */
ok(strpos($LIB, 'function gaunt_hand_hp(') !== false
   && strpos($PG, 'gaunt_hand_hp($conn,') !== false
   && strpos($AJX, 'gaunt_hand_hp($conn,') !== false,
   'the hand is not annotated with health by both callers, so Fast Forward is a blind swap');
ok(strpos($REN, 'gf_bar((int)' . '$' . "card['hp']") !== false,
   'the replacement cards show no health bar');
ok(strpos($REN, 'ff-down') !== false, 'a downed replacement is not marked');
ok(strpos($REN, 'if (empty(' . '$' . "card['down'])): ?>onclick=") !== false,
   'a downed replacement is still clickable, and swapping to one loses the fight instantly');
/* The client decides nothing: the server has to refuse it too. */
ok(strpos($DB, 'gaunt_nft_hp($conn, $rid, $new_id) <= 0) return false;') !== false,
   'gauntletFastForward() accepts a downed fighter, so the greying out is cosmetic');

echo "\nFast Forward is a choice, not a footnote\n";
/*
 * It swaps the fighter you were dealt, which is a run concern -- but it
 * is still a thing the player DOES, so it belongs with the other
 * choices rather than below the battle log. Extracted into its own
 * renderer because both callers have to emit it: without that the AJAX
 * fragment drops it and Fast Forward vanishes after the first swing.
 */
ok(strpos($REN, 'function gauntletRenderFastForward') !== false,
   'Fast Forward is not a shared renderer, so the fragment will lose it after one turn');
ok(strpos($AJX, 'gauntletRenderFastForward(') !== false,
   'the turn endpoint does not re-render Fast Forward, so it disappears mid-fight');
ok(strpos($PG, 'gauntletRenderFastForward(') !== false, 'the page does not render Fast Forward');
ok(strpos($REN, 'if ($extra !== ' . "''" . ') echo $extra;') < strpos($REN, '<ul class="gf-log">'),
   'Fast Forward renders below the battle log again');
/* And only while there is a fight to swap out of. */
ok(strpos($REN, 'if ($extra !== ' . "''" . ') echo $extra;') > strpos($REN, 'id="gf-form"'),
   'Fast Forward renders above the action buttons rather than beside them');
/*
 * AND ONLY WHILE THERE IS A FIGHT. The slot has to sit INSIDE the
 * not-over branch: outside it, a finished encounter still offers a
 * card swap for a fight that is already decided. Checked by position
 * against the branch's own end, because "is it above the log" is true
 * either way.
 */
/* Anchored on the hint, which is the last thing inside the branch --
   searching for the next `endif` found one belonging to the group
   loop instead. */
$gf_hint  = strpos($REN, 'class="gf-hint"');
$gf_endif = $gf_hint === false ? false : strpos($REN, '<?php endif; ?>', $gf_hint);
$gf_extra_at = strpos($REN, 'if ($extra !== ' . "''" . ') echo $extra;');
ok($gf_endif !== false && $gf_extra_at > $gf_hint && $gf_extra_at < $gf_endif,
   'Fast Forward renders outside the live-fight branch, so a finished encounter still offers a swap');
ok(strpos($REN, 'if ((int)$ff_count < 1 || !count($ff_hand)) return \'\';') !== false,
   'Fast Forward renders with nothing to swap to');

echo "\nthe log sits under the choices, and the result is one button\n";
/* Above them the log pushed the buttons down the page as it filled, and
   the control a player reaches for every turn should not move. */
ok(strpos($REN, '<ul class="gf-log">') > strpos($REN, 'id="gf-form"'),
   'the log is back above the action buttons, so they move as it fills');
ok(strpos($REN, 'class="gf-done"') !== false,
   'the result form uses the grouped-action layout again, which stretches one button full width');
ok(strpos($UI, '.gf-done .gf-btn { min-width') !== false, 'the Continue button has no width of its own');

/* ====================================================================
 * AND THIS FILE CHECKS ITSELF.
 *
 * Four times in one sitting I wrote a needle as a PHP DOUBLE-QUOTED
 * string containing a $variable -- "$fight['log'][] = $entry;" -- which
 * PHP interpolates away before strpos ever sees it. The needle becomes
 * a fragment or an empty string, so the check matches nothing, and
 * because strpos returns false and false == 0 some of those checks
 * PASSED FOR THE WRONG REASON while reading green.
 *
 * A green check that cannot fail is worse than no check, so the shape
 * is banned mechanically rather than by remembering.
 * ==================================================================== */
echo "\nand no check is quietly looking for an empty string\n";
$self  = (string) file_get_contents(__FILE__);
$bad   = array();
foreach (explode("\n", $self) as $ln => $line) {
	/* A double-quoted literal with an unescaped $ followed by a letter
	   or { -- \$ is fine, that is a deliberate escape. */
	if (preg_match('~(?:strpos|substr_count|preg_match|preg_match_all)\s*\([^,]*,\s*"[^"]*(?<!\\\\)\$[A-Za-z_{]~', $line))
		$bad[] = ($ln + 1);
}
ok(count($bad) === 0,
   'these lines pass a double-quoted needle containing a live $variable, which PHP '
 . 'interpolates away before the search: line(s) ' . implode(', ', $bad));

echo "\nFast Forward actually changes the odds\n";
/*
 * REPORTED: "swapping cards through the whole deck doesn't get you any
 * better than 30% ... If it's not a proper rendering of the other card's
 * odds, then there's no point in using fast forward to try and get a
 * better set of odds."
 *
 * It was not a rendering fault and it was not chance. gauntletCalculateWinChance()
 * is rock-paper-scissors over six projects, so against any one opponent
 * exactly one project pays 30, one pays 70 and the other four pay 50 --
 * a whole deck stuck on 30 cannot happen. gaunt_fight_swap() rewrote the
 * incoming fighter's health and left `wc` as the outgoing card's, and `wc`
 * is the only thing the matchup controls: it sets the opponent's health
 * band through gaunt_foe_hp(). So the number on screen AND the advantage
 * behind it both belonged to the card that had been swapped out.
 *
 * gaunt_rematch() is the pure half, driven here. The database half --
 * reading both effective_project_id values fresh rather than from the
 * blob -- is in gaunt_fight_swap().
 */
function ffs($wc, $foe_hp = null) {
	$f = gaunt_begin(array('hp' => 120, 'max' => GAUNT_HP_BASE), $wc, kit(0), 1);
	if ($foe_hp !== null) $f['foe']['hp'] = $foe_hp;
	return $f;
}

/* THE BAD DRAW THE ITEM EXISTS FOR: 30% swapped into a 70% card. */
$f = ffs(30);
ok(gaunt_rematch($f, 70) === true, 'gaunt_rematch() reports no change on a real swap');
ok($f['wc'] === 70,
   'the fight still reads ' . $f['wc'] . '% after swapping into a 70% card, which is the '
 . 'whole complaint -- Fast Forward would be pointless');
ok($f['foe']['max'] === gaunt_foe_hp(70),
   "the opponent's health band stayed on the old matchup (" . $f['foe']['max'] . ' vs '
 . gaunt_foe_hp(70) . '), so the odds moved on screen and nothing moved in the fight');
ok($f['foe']['max'] < gaunt_foe_hp(30),
   'a better matchup did not produce a smaller opponent, which is how the matchup is '
 . 'expressed at all');

/* AND THE OTHER WAY. A player can swap into a worse matchup -- the deck is
   what it is -- and that has to cost them, or Fast Forward is free upside. */
$f = ffs(70);
gaunt_rematch($f, 30);
ok($f['foe']['max'] === gaunt_foe_hp(30) && $f['wc'] === 30,
   'swapping into a worse card left the easier opponent in place');

/* THE RULE gaunt_fight_swap() ALREADY STATED: the opponent keeps its
   damage. Rebuilding the fight would heal them, which turns the item into
   "reset the enemy" -- chip them down, swap, repeat. */
$f = ffs(30, 40);                      /* 124-hp foe, chipped to 40 */
$dealt = $f['foe']['max'] - 40;
gaunt_rematch($f, 70);
ok($f['foe']['max'] - $f['foe']['hp'] === $dealt,
   'the damage already dealt was not carried across the re-band (' . $dealt . ' before, '
 . ($f['foe']['max'] - $f['foe']['hp']) . ' after) -- healing the opponent makes Fast '
 . 'Forward an enemy reset');
ok($f['foe']['hp'] < 40,
   'the better matchup did not shrink their remaining pool, so the swap bought nothing');

/* A SWAP WITHIN THE SAME PROJECT IS NOT A CHANGE, and must not be logged
   as one or pretend to re-band anything. */
$f = ffs(50);
$before = $f['foe'];
ok(gaunt_rematch($f, 50) === false,
   'an unchanged matchup reports as a change, so the log would claim the odds moved when '
 . 'they did not');
ok($f['foe'] === $before, 'an unchanged matchup still rewrote the opponent');

/* NEVER LETHAL. Dealt 119 of 124 and swapping into a good matchup would
   otherwise take them to -1 and hand over the fight for the price of an item. */
$f = ffs(30, 1);
gaunt_rematch($f, 70);
ok($f['foe']['hp'] >= 1,
   'a swap took the opponent to ' . $f['foe']['hp'] . ' -- an item that can finish a '
 . 'fight outright is not a re-draw');

/*
 * AND THE LIVE SWAP, DRIVEN END TO END.
 *
 * Source checks were tried here first and are not good enough: the needle
 * `gaunt_rematch(` still matches `if (false && gaunt_rematch(...))`, and
 * `FROM gauntlets_nfts` still matches `FROM gauntlets_nftsX`. Both
 * mutations survived. gauntlets-fight-lib.php requires nothing but the
 * engine and reaches the database only through $conn->query(), so the
 * whole path runs against a fake connection and the assertions are about
 * behaviour instead of spelling.
 *
 * gauntletCalculateWinChance() is LIFTED out of db.php rather than
 * stubbed -- a stub would let the swap read the wrong rows and still
 * pass, which is the bug.
 */
require_once __DIR__ . '/gauntlets-fight-lib.php';
$dbsrc = file_get_contents(__DIR__ . '/db.php');
$wat   = strpos($dbsrc, 'function gauntletCalculateWinChance');
if ($wat !== false && !function_exists('gauntletCalculateWinChance')) {
	$i = strpos($dbsrc, '{', $wat); $d = 0; $end = $i;
	for ($n = strlen($dbsrc); $i < $n; $i++) {
		if ($dbsrc[$i] === '{') $d++;
		elseif ($dbsrc[$i] === '}' && --$d === 0) { $end = $i; break; }
	}
	eval(substr($dbsrc, $wat, $end - $wat + 1));
}
ok(function_exists('gauntletCalculateWinChance'),
   'gauntletCalculateWinChance() could not be lifted out of db.php');

/* The two rows the swap has to consult, and the blob it rewrites. The
   project ids are the real chain: $beats[6] === 1, so project 6 beats 1
   (70%) and 1 loses to 6 (30%). */
class FfRes {
	private $rows; private $i = 0;
	public function __construct($rows) { $this->rows = $rows; }
	public function __get($k) { return $k === 'num_rows' ? count($this->rows) : null; }
	public function fetch_assoc() { return $this->rows[$this->i++] ?? null; }
}
/*
 * ROW-AWARE ON PURPOSE, and strict about the table.
 *
 * A fake that answers any query mentioning the right column cannot see the
 * mistake that matters: reading the OUTGOING card's project instead of the
 * incoming one leaves the odds exactly where they were, which IS the
 * reported bug. So the WHERE is parsed and the answer depends on which
 * card was asked about. An unknown table returns false the way mysqli
 * does, because a query against a misspelled table degrades silently into
 * the old behaviour rather than erroring -- both of those mutations
 * survived a source-grep version of these checks.
 */
class FfConn {
	/* 55 is the card being swapped OUT, 77 the one coming in. */
	public $fight; public $eff = array(); public $opp_eff; public $hp;
	public $saved = 0; public $asked = array();
	public function query($q) {
		$this->asked[] = $q;
		$one = preg_replace('~\s+~', ' ', trim($q));
		if (!preg_match('~\b(?:FROM|UPDATE) (gauntlets_nfts|gauntlets_encounters)\b~', $one, $t))
			return false;
		$tbl = $t[1];
		$nft = preg_match('~\bnft_id=(\d+)~', $one, $m) ? (int)$m[1] : 0;
		$run = preg_match('~\brun_id=(\d+)~', $one, $m) ? (int)$m[1] : 0;
		$eid = preg_match('~\bid=(\d+)~', $one, $m) ? (int)$m[1] : 0;

		if (strpos($one, 'UPDATE gauntlets_encounters SET fight=') === 0) {
			if ($eid !== 9) return false;
			$this->saved++;
			preg_match("~fight='(.*)' WHERE~s", $one, $m);
			/* real_escape_string only had to survive JSON, so the only
			   thing to undo is its quoting of the quotes. */
			$this->fight = json_decode(str_replace(array('\\"', "\\'"), array('"', "'"), $m[1]), true);
			return true;
		}
		if (strpos($one, 'SELECT fight ') === 0)
			return $eid === 9
				? new FfRes(array(array('fight' => json_encode($this->fight))))
				: new FfRes(array());
		if ($tbl === 'gauntlets_nfts') {
			/* Both reads on this table are scoped to one card in one run.
			   Unscoped is not "the first row", it is a bug. */
			if ($run !== 3 || !$nft || !array_key_exists($nft, $this->eff)) return new FfRes(array());
			if (strpos($one, 'SELECT hp ') === 0)
				return new FfRes(array(array('hp' => $this->hp)));
			if (strpos($one, 'effective_project_id') !== false)
				return $this->eff[$nft] === null ? new FfRes(array())
					: new FfRes(array(array('effective_project_id' => $this->eff[$nft])));
			return new FfRes(array());
		}
		if (strpos($one, 'opponent_effective_project_id') !== false)
			return ($eid === 9 && $this->opp_eff !== null)
				? new FfRes(array(array('opponent_effective_project_id' => $this->opp_eff)))
				: new FfRes(array());
		return new FfRes(array());
	}
	public function real_escape_string($s) { return addslashes($s); }
}
/* $old_eff is the project of the card being swapped OUT. It is in the same
   table, and reading it instead of the new one is the failure mode -- so
   the two are always different in the cases below. */
function ffswap($opp_eff, $new_eff, $wc_now, $foe_hp = null, $hp = 95, $old_eff = 1) {
	$c = new FfConn();
	$c->fight = ffs($wc_now, $foe_hp);
	$c->eff = array(55 => $old_eff, 77 => $new_eff);
	$c->opp_eff = $opp_eff;
	$c->hp = $hp;
	gaunt_fight_swap($c, 9, 3, 77);
	return $c;
}

/* THE REPORTED CASE. Opponent is project 6; you were dealt project 1,
   which loses to it -- 30%. Swap to project 5, which 6 does not beat and
   which does not beat 6: 50%. */
$c = ffswap(6, 5, 30);
ok((int)$c->fight['wc'] === 50,
   'after the swap the fight still reads ' . (int)$c->fight['wc'] . '% -- the swap is not '
 . "recomputing the matchup from the new card, which is the whole report");
ok((int)$c->fight['foe']['max'] === gaunt_foe_hp(50),
   "and the opponent's health band is still the old card's (" . (int)$c->fight['foe']['max']
 . ' vs ' . gaunt_foe_hp(50) . ')');
ok($c->saved === 1, 'the swap did not write the fight back exactly once');

/* Swapping into the one project that BEATS theirs: 70%, the best the
   deck can do, and the reason to spend the item. */
$c = ffswap(1, 6, 30);
ok((int)$c->fight['wc'] === 70 && (int)$c->fight['foe']['max'] === gaunt_foe_hp(70),
   'swapping into the card that beats them did not reach 70% (' . (int)$c->fight['wc'] . ')');

/* THE PLAYER'S SIDE IS STILL REPLACED -- the fix must not have cost the
   earlier one. */
ok((int)$c->fight['you']['hp'] === 95 && (int)$c->fight['you']['arm'] === 0,
   "the incoming fighter did not take over the player's side");

/* SAME PROJECT, SAME ODDS. Nothing is rewritten and nothing is claimed. */
$c = ffswap(6, 1, 30, null, 95, 5);
ok((int)$c->fight['wc'] === 30,
   'a swap within the same matchup moved the odds to ' . (int)$c->fight['wc'] . '%');
$swaplog = array_filter($c->fight['log'], function ($e) {
	return strpos($e['text'] ?? '', 'Matchup') !== false; });
ok(!$swaplog, 'the log claims the matchup moved when it did not');

/* IT HAS TO READ BOTH ROWS. Either one missing and the fight must be left
   alone rather than re-banded off a default. */
$c = ffswap(null, 5, 30);
ok((int)$c->fight['wc'] === 30,
   'with the opponent row unreadable the swap re-banded anyway, to '
 . (int)$c->fight['wc'] . '% -- a matchup guessed from a failed query is worse than a '
 . 'stale one');
$c = ffswap(6, null, 30);
ok((int)$c->fight['wc'] === 30,
   'with the new card row unreadable the swap re-banded anyway');

/* A FINISHED FIGHT IS NOT SWAPPABLE, matchup or otherwise. */
$c = new FfConn();
$c->fight = ffs(30); $c->fight['over'] = true; $c->fight['win'] = 'foe';
$c->eff = array(55 => 1, 77 => 6); $c->opp_eff = 1; $c->hp = 95;
ok(gaunt_fight_swap($c, 9, 3, 77) === false && $c->saved === 0,
   'a fight that is already over accepted a swap');

echo "\n" . ($fail ? "FAILED: $fail check(s)\n" : "all fight checks passed\n");

/* ------------------------------------------------------------------ */
if (($argv[1] ?? '') === 'balance') {
	echo "\n=== balance ===\n";
	$greedy = function ($f) { return weapon(6); };
	$rows = array(
		'bare vs bare'            => array(kit(0),            $p),
		'bare vs lv4'             => array(kit(4),            $p),
		'bare vs lv8+armour+heal' => array(kit(8, 5, true),   $p),
		'lv6 vs lv4'              => array(kit(4),            $greedy),
		'lv6 vs lv8+armour+heal'  => array(kit(8, 5, true),   $greedy),
	);
	printf("  %-26s %5s %6s %6s\n", '', 'win%', 'turns', 'hp');
	foreach ($rows as $label => $cfg) {
		$w = 0; $t = 0; $hp = 0; $N = 400;
		for ($s = 0; $s < $N; $s++) {
			$f = play(100, 50, $cfg[0], $s, $cfg[1]);
			if ($f['win'] === 'you') { $w++; $hp += $f['you']['hp']; }
			$t += $f['turn'];
		}
		printf("  %-26s %4d%% %6.1f %6.1f\n", $label, round(100 * $w / $N),
		       $t / $N, $w ? $hp / $w : 0);
	}
}
/* ---------------------------------------------------------------------------
 * A PLAYER WHOSE FIGHTERS ARE SPENT MUST BE TOLD SO, AND TOLD WHY.
 *
 * REPORTED: a player with 38 NFTs staked was told "No available NFTs to draw a
 * hand. Use your NFTs in staking first." He had staked them, could see them
 * staked, and reported it as a bug -- and the first guess from this side was a
 * verification fault, because the message named the one cause that was not
 * his. His fighters had all been played that week, which is the documented
 * rotation working exactly as designed. Nothing was broken except the
 * sentence, and it cost him a day and a half.
 * ------------------------------------------------------------------------- */
echo "\nan empty hand says WHICH empty\n";
$gw  = strpos($DB, 'function gauntletWhyNoHand');
ok($gw !== false, 'gauntletWhyNoHand() is gone, so the two reasons are indistinguishable again');
$gwb = $gw === false ? '' : substr($DB, $gw, 1800);
ok(strpos($gwb, "'rested'") !== false && strpos($gwb, "'none'") !== false,
   'the two causes are not separated -- owning nothing and having spent everything are '
 . 'different problems with different answers');
ok(strpos($gwb, 'gauntletPickHandNFTs($conn, $uid, GAUNTLET_HAND_SIZE, array())') !== false,
   'the check does not re-draw with the weekly exclusion lifted, so it cannot tell which it is');
/*
 * AND THE THIRD ANSWER, WHICH IS THE ONE ALMOST EVERY PLAYER NEEDS.
 *
 * It only ever returned 'rested' or 'none'. There was no 'ok', so a player
 * who could be dealt a perfectly good hand was told their fighters were
 * resting -- and gauntlets-body.php DISABLES New Run on anything that is
 * not 'ok', so the game was shut to everyone who had played one encounter.
 * Found on a live account with 952 eligible NFTs left to deal.
 *
 * The real draw has to come FIRST, and asserted in that order: asking the
 * lifted question first and the real one second gives the same two answers
 * it always gave.
 */
ok(strpos($gwb, "'ok'") !== false,
   "gauntletWhyNoHand() cannot answer 'ok', so a player with a hand is told they have none "
 . 'and the New Run button stays disabled');
$gw_real = strpos($gwb, 'gauntletPickHandNFTs($conn, $uid, GAUNTLET_HAND_SIZE, $used)');
$gw_lift = strpos($gwb, 'gauntletPickHandNFTs($conn, $uid, GAUNTLET_HAND_SIZE, array())');
ok($gw_real !== false && $gw_lift !== false && $gw_real < $gw_lift,
   'the real draw is not tried before the lifted one, so the ordinary case never gets an answer');

$GA = (string) @file_get_contents(__DIR__ . '/gauntlets-actions.php');
ok(strpos($GA, 'gauntletWhyNoHand(') !== false, 'the start-run failure still names one cause for both');
ok(strpos($GA, 'Use your NFTs in staking first') === false,
   'the message still tells a player who has already staked to go and stake');

$GB = (string) @file_get_contents(__DIR__ . '/gauntlets-body.php');
ok(strpos($GB, 'gauntletWhyNoHand(') !== false,
   'the page does not say the hand is empty until the button has been pressed');
ok(strpos($GB, "\$gb_dry ? ' disabled' : ''") !== false,
   'New Run is still pressable when there is provably no hand to deal');

/*
 * AND IT SAYS WHEN. "They come back when the weekly rewards pay out" is true
 * and useless -- the player asked "when will I get them back", and a date he
 * cannot work out is the same as no answer.
 *
 * COMPUTED IN America/Chicago, NOT AS AN OFFSET. Central is UTC-6 in winter
 * and UTC-5 in summer, so a fixed offset is right for half the year and an
 * hour out for the other half -- and the wrong half is the one nobody checks,
 * because the countdown still looks plausible.
 */
ok(strpos($DB, 'function gauntletNextReset') !== false, 'nothing knows when the week turns over');
$nr = substr($DB, (int) strpos($DB, 'function gauntletNextReset'), 1200);
ok(strpos($nr, "America/Chicago") !== false,
   'the reset time is a fixed offset, which is an hour wrong for half the year');
ok(strpos($nr, "setTimezone(new DateTimeZone('UTC'))") !== false,
   'the reset is not returned in UTC, so it depends on the server clock -- which is not UTC here');
ok(strpos($nr, "'next thursday'") !== false, 'the weekly cutoff is no longer Thursday');
ok(strpos($nr, 'setTime(16, 0, 0)') !== false, 'the cutoff is no longer 4pm');

ok(strpos($GB, 'gaunt-countdown') !== false, 'the page does not show when fighters return');
ok(strpos($GB, 'gauntletNextResetTs()') !== false, 'the countdown has no target');
ok(strpos($GB, '$gb_d > 0 ?') !== false,
   'the countdown is rendered only by JavaScript, so it flashes a placeholder and says '
 . 'nothing at all without a script');

exit($fail ? 1 : 0);
