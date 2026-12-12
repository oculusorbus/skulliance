<?php
/**
 * gauntlets-engine.php -- the Gauntlet fight, resolved.
 *
 * PURE. No database, no session, no output, no globals. It takes a fight
 * state and one action and returns the new state plus a TIMELINE of what
 * happened for the client to animate. Same arrangement as
 * dhcarena-engine.php, and for the same reason: the client sends "attack
 * with weapon 7", this decides everything, and the client decides nothing.
 *
 * WHY THE GAME CHANGED. The old encounter was
 *
 *     effective_wc = min(100, base_wc + consumables + weapon_level + armor_level)
 *
 * followed by one roll. Everything a player brought collapsed into a single
 * integer and a coin flip, which is why a shotgun and a breastplate were
 * mathematically the same item and why the game reads as luck. A single
 * flip also has maximum variance: with three wins needed, a 70% matchup
 * sweeps only 34% of the time. See gauntlets-redesign.md.
 *
 * A multi-round fight averages many small rolls instead of one big one, so
 * variance collapses and what the player brought actually shows.
 *
 * SEEDED AND REPLAYABLE. Every roll comes from the fight's own seed, so a
 * resolution can be replayed exactly -- which is what makes a result
 * auditable and a bug reproducible.
 *
 * EVERY TUNING NUMBER IS IN ONE BLOCK BELOW. They are first guesses made to
 * be moved, not balance. Nothing outside that block should carry a number
 * that decides how the game feels.
 */

/* ===================== TUNING =========================================
 * Move these. Nothing here is sacred and nothing else should hold a
 * number that changes the feel of a fight.
 * ===================================================================== */

/* A squad member's health, and the only pool that persists across a run. */
if (!defined('GAUNT_HP_BASE'))        define('GAUNT_HP_BASE',        120);

/*
 * THE MATCHUP SETS THE OPPONENT'S HEALTH, not yours.
 *
 * gauntletCalculateWinChance() still returns 70 / 50 / 30 from the
 * rock-paper-scissors between effective projects. Rather than throwing
 * that away or turning it into YOUR health -- which collides with a pool
 * that carries across encounters, and makes a fight decided before it
 * starts -- it scales the opponent you are given. A favourable matchup is
 * a smaller enemy, which reads instantly and leaves your own pool alone.
 *
 * THREE PERCENT, AND THAT IS NOT A TYPO. In an attrition fight between
 * otherwise equal fighters, a health edge compounds brutally: measured
 * over 600 fights per setting, 0.85/1.20 produced 98% / 50% / 0%, which
 * is a verdict handed down before the first swing. 0.97/1.03 produces
 * 65% / 50% / 31% -- the same spirit as the 70/50/30 the coin flip used
 * to pay, except now a player can out-fight it.
 *
 * ANYONE WIDENING THESE SHOULD RE-MEASURE RATHER THAN REASON. "Three
 * percent is nothing, make it twenty" is the intuition, and it is wrong
 * by about fifty points of win rate.
 */
if (!defined('GAUNT_FOE_HP_GOOD'))    define('GAUNT_FOE_HP_GOOD',    0.97);
if (!defined('GAUNT_FOE_HP_EVEN'))    define('GAUNT_FOE_HP_EVEN',    1.00);
if (!defined('GAUNT_FOE_HP_BAD'))     define('GAUNT_FOE_HP_BAD',     1.03);

/* Bare hands. Always available, deliberately weak -- a player with no
   items must still be able to play, just slowly. */
if (!defined('GAUNT_BARE_MIN'))       define('GAUNT_BARE_MIN',       7);
if (!defined('GAUNT_BARE_MAX'))       define('GAUNT_BARE_MAX',       11);

/*
 * A weapon's bite: FLAT + level * PER_LEVEL, give or take SPREAD. Weapon
 * levels run 1..10 (melee through artillery), so this is 8 at the bottom
 * and 17 at the top against a 120hp opponent, with bare hands averaging 9.
 *
 * DELIBERATELY COMPRESSED. The first pass had the top weapon at four
 * times bare, which simulated out as a level-4 opponent beating an
 * empty-handed player 100% of the time in five turns -- and fights of
 * four turns have no room for a decision in them. A weapon is a BURST
 * over few swings, not a different league.
 */
if (!defined('GAUNT_WPN_FLAT'))       define('GAUNT_WPN_FLAT',       10);
if (!defined('GAUNT_WPN_PER_LEVEL'))  define('GAUNT_WPN_PER_LEVEL',  1);
if (!defined('GAUNT_WPN_SPREAD'))     define('GAUNT_WPN_SPREAD',     3);

/*
 * SWINGS PER RUN, NOT PER FIGHT, AND THE BIG ONES ARE SCARCE.
 *
 * This is the rule that stops "use the best weapon every turn", which
 * would make the choice no choice at all. Spending artillery on encounter
 * one means not having it on encounter three.
 */
if (!defined('GAUNT_WPN_USES_BASE'))  define('GAUNT_WPN_USES_BASE',  7);
if (!defined('GAUNT_WPN_USES_MIN'))   define('GAUNT_WPN_USES_MIN',   2);
/* How many copies of one item can count. Beyond this a bigger stack is
   just a bigger stack -- gear is never consumed, so an uncapped count
   is unlimited ammunition. */
if (!defined('GAUNT_WPN_STACK_MAX'))  define('GAUNT_WPN_STACK_MAX',  3);

/*
 * ARMOUR IS A POOL THAT SOAKS, NOT A PERCENTAGE.
 *
 * A pool depletes visibly, which is the point -- the player can see it
 * running out and decide whether to spend a turn on another piece.
 * Wearing it costs the turn it goes on.
 */
if (!defined('GAUNT_ARM_POOL_PER_LEVEL')) define('GAUNT_ARM_POOL_PER_LEVEL', 14);
/*
 * A SHARE OF EACH HIT, NOT A FLAT CAP, so something always lands.
 *
 * The first version soaked up to level x 2 from every hit, which at
 * level 5 is 10 -- more than a punch. Traced: bare hands against heavy
 * armour dealt literally zero, forever, and the fight could not progress.
 * A player whose attacks do nothing at all has no game, whatever the
 * numbers say.
 */
if (!defined('GAUNT_ARM_SOAK_SHARE'))     define('GAUNT_ARM_SOAK_SHARE',     0.6);

/* Heals restore this share of MAX health -- "heal by", not "restore to",
   or a 25% potion is useless above a quarter health. Keyed by the
   consumable's own percentage. */
if (!defined('GAUNT_HEAL_FRACTION'))  define('GAUNT_HEAL_FRACTION',  0.01);  /* x pct */

/* The opponent heals when it drops below this, if its template allows. */
if (!defined('GAUNT_FOE_HEAL_AT'))    define('GAUNT_FOE_HEAL_AT',    0.40);
if (!defined('GAUNT_FOE_HEAL_PCT'))   define('GAUNT_FOE_HEAL_PCT',   40);

/* A fight that cannot end is a bug, not a stalemate. Two bare-handed
   fighters at ~9 a turn against 120hp need about 27 turns, so this is
   generous and only ever catches a loop. */
if (!defined('GAUNT_MAX_TURNS'))      define('GAUNT_MAX_TURNS',      60);

/*
 * How far above the player's own best gear an opponent may be armed.
 *
 * ZERO: you never face better than you can field. Measured at a margin of
 * one, a player holding literally nothing won 4% against a capped
 * opponent -- and at 4% per encounter they cannot bank the single win
 * that pays the smallest chest, which is the closed loop the chest exists
 * to break. At zero that same player faces their own equal and the fight
 * is even. Opponents get harder as the player does, which is the only
 * difficulty curve that needs no notion of who counts as new.
 */
if (!defined('GAUNT_FOE_CAP_MARGIN')) define('GAUNT_FOE_CAP_MARGIN', 0);

/* How often a slain opponent gives up something they used. Not a
   certainty: three encounters each handing over everything would flood a
   run and make the player's own inventory beside the point. */
/*
 * NO DROP CHANCE ANY MORE. This was 0.55, and one spoil was then picked
 * at random out of everything the opponent had used -- so a fight where
 * they healed themselves in front of you paid nothing 44% of the time,
 * with the victory screen saying nothing about why. REPORTED twice as
 * missing items. The rule is now the one a player can actually predict:
 * whatever they used against you, you take off them.
 */

/* How much salvage taken during a run can swell its chest. Capped so a
   long run of lucky drops cannot mint consumables without limit. */
if (!defined('GAUNT_CHEST_HAUL_CAP')) define('GAUNT_CHEST_HAUL_CAP', 6);

/* ===================== PRNG ===========================================
 * The fight carries its own seed so a resolution can be replayed exactly.
 * Same generator as dhca_rand() in dhcarena-engine.php -- duplicated
 * rather than shared because that file is the Arena's and pulling it in
 * here would couple two games that have nothing else in common.
 * ===================================================================== */

function gaunt_rand(&$f) {
	$f['seed'] = ($f['seed'] + 0x6D2B79F5) & 0xFFFFFFFF;
	$t = $f['seed'];
	$t = (gaunt_imul($t ^ ($t >> 15), $t | 1)) & 0xFFFFFFFF;
	$t ^= ($t + gaunt_imul($t ^ ($t >> 7), $t | 61)) & 0xFFFFFFFF;
	return (($t ^ ($t >> 14)) & 0xFFFFFFFF) / 4294967296;
}
function gaunt_imul($a, $b) {
	$a &= 0xFFFFFFFF; $b &= 0xFFFFFFFF;
	$ah = ($a >> 16) & 0xFFFF; $al = $a & 0xFFFF;
	return ((($al * $b) + ((($ah * $b) & 0xFFFF) << 16)) & 0xFFFFFFFF);
}
/** Inclusive integer in [$lo,$hi]. */
function gaunt_rint(&$f, $lo, $hi) {
	if ($hi <= $lo) return (int)$lo;
	return (int)$lo + (int)floor(gaunt_rand($f) * (($hi - $lo) + 1));
}

/* ===================== SHAPE ==========================================
 * How many swings a weapon of this level gets for a whole run.
 * ===================================================================== */
/**
 * How many swings a weapon of this level gets for a whole run.
 *
 * HOW MANY YOU HOLD MATTERS, and at first it did not: quantity was only
 * a "do you have any" gate, so one pistol and twenty pistols granted
 * identical swings. REPORTED -- a stack that never shrinks and never
 * helps reads as the run ignoring your inventory altogether.
 *
 * Each copy grants another set of swings, CAPPED, because gear is
 * durable here: it is not consumed, so an uncapped stack would be
 * effectively unlimited ammunition for anyone who has hoarded.
 */
function gaunt_weapon_uses($level, $qty = 1) {
	$level = max(1, (int)$level);
	$base  = max(GAUNT_WPN_USES_MIN, GAUNT_WPN_USES_BASE - $level);
	$stack = max(1, min((int)$qty, GAUNT_WPN_STACK_MAX));
	return $base * $stack;
}

/**
 * CAP THE OPPONENT'S TEMPLATE AGAINST WHAT THE PLAYER CAN FIELD.
 *
 * The kit comes from the opposing PLAYER's inventory, which is what makes
 * a stocked rival a harder fight. Uncapped, that is also the whole
 * difficulty curve: simulated, an empty-handed player against a level-8
 * weapon with armour and a heal wins 0% of the time, and so does a
 * level-6 player. Matchmaking luck would decide whether a run was
 * playable at all.
 *
 * So the rule is simply: YOU NEVER FACE BETTER THAN YOU CAN FIELD, PLUS A
 * MARGIN. It is explainable in one sentence, it scales with the player
 * instead of with the calendar, and it needs no separate notion of who
 * counts as new.
 */
function gaunt_cap_kit($kit, $best_weapon, $best_armor, $player_has_heal) {
	$m = GAUNT_FOE_CAP_MARGIN;
	return array(
		'weapon_level' => min((int)($kit['weapon_level'] ?? 0), max(0, (int)$best_weapon) + $m),
		'armor_level'  => min((int)($kit['armor_level']  ?? 0), max(0, (int)$best_armor)  + $m),
		/* The free +30% health a heal is worth is the single biggest item
		   in the kit, so it is gated on the player holding one at all
		   rather than on a level. */
		'can_heal'     => !empty($kit['can_heal']) && (bool)$player_has_heal,
	);
}

/** The opponent's health for this fight, from the 70/50/30 matchup. */
function gaunt_foe_hp($win_chance) {
	$wc = (int)$win_chance;
	if ($wc >= 70) $mult = GAUNT_FOE_HP_GOOD;
	elseif ($wc <= 30) $mult = GAUNT_FOE_HP_BAD;
	else $mult = GAUNT_FOE_HP_EVEN;
	return (int)round(GAUNT_HP_BASE * $mult);
}

/**
 * THE MATCHUP CHANGED MID-ENCOUNTER, which is what Fast Forward is FOR.
 *
 * The Skull Paper has always said it: "Fast Forward swaps your chosen NFT
 * for another card in your hand - worth most when that card is from a
 * different project, since the odds are set by the project matchup."
 * gaunt_fight_swap() replaced the fighter and left `wc` alone, so the odds
 * on screen never moved and neither did the only thing they control.
 * REPORTED as "swapping cards through the whole deck doesn't get you any
 * better than 30%", and with one project in six losing to any given
 * opponent, a whole deck stuck on 30% was never chance.
 *
 * THE OPPONENT KEEPS ITS DAMAGE, which is the rule gaunt_fight_swap()
 * already states: rebuilding the fight would heal them and make Fast
 * Forward an enemy reset. So the BAND moves and the damage dealt moves
 * with it -- their pool becomes the new band less whatever they have
 * already taken. The bands are 3% apart either side of 120, so this is
 * four points of health, not a new fight.
 *
 * Never below 1: a swap must not be able to kill. Dealt 119 of 124 and
 * swapping into a good matchup would otherwise finish them for the price
 * of an item.
 */
function gaunt_rematch(&$f, $win_chance) {
	$wc  = (int)$win_chance;
	$was = (int)($f['wc'] ?? 50);
	if ($wc === $was) return false;
	$f['wc'] = $wc;
	$newMax  = gaunt_foe_hp($wc);
	$delta   = $newMax - (int)$f['foe']['max'];
	$f['foe']['max'] = $newMax;
	$f['foe']['hp']  = max(1, (int)$f['foe']['hp'] + $delta);
	return true;
}

/**
 * Open a fight.
 *
 * $player  ['hp' => carried-over health, 'max' => its maximum]
 * $kit     what the OPPONENT is allowed to do, derived from that player's
 *          inventory -- ['weapon_level'=>int, 'armor_level'=>int,
 *          'can_heal'=>bool]. Nothing of theirs is ever consumed; it is a
 *          template for allowed actions, so a stocked rival is a harder
 *          fight and a dormant account is an easy one.
 */
function gaunt_begin($player, $win_chance, $kit, $seed) {
	$foeHp = gaunt_foe_hp($win_chance);
	return array(
		'seed'  => (int)$seed & 0xFFFFFFFF,
		'turn'  => 0,
		'wc'    => (int)$win_chance,
		'you'   => array(
			'hp'  => max(1, (int)$player['hp']),
			'max' => max(1, (int)$player['max']),
			'arm' => 0,          /* soak pool remaining */
			'armLevel' => 0,
		),
		'foe'   => array(
			'hp'  => $foeHp,
			'max' => $foeHp,
			'arm' => 0,
			'armLevel' => 0,
			'kit' => array(
				'weapon_level' => max(0, (int)($kit['weapon_level'] ?? 0)),
				'armor_level'  => max(0, (int)($kit['armor_level']  ?? 0)),
				'can_heal'     => !empty($kit['can_heal']),
				/*
				 * WHICH REAL ITEMS, not just what tier. The opponent
				 * acts out of the rival player's actual inventory
				 * (consuming nothing of theirs), so the thing you
				 * salvage off them has to be that same real item --
				 * a weapon row, an armour row, a consumable id. The
				 * fight used to carry levels only, which left the
				 * spoils with nothing to name and is why they came
				 * out as an invented "medkit" at a made-up 40%.
				 */
				'weapon_id'    => (int)($kit['weapon_id']   ?? 0),
				'weapon_name'  => (string)($kit['weapon_name'] ?? ''),
				'armor_id'     => (int)($kit['armor_id']    ?? 0),
				'armor_name'   => (string)($kit['armor_name']  ?? ''),
				'heal_cid'     => (int)($kit['heal_cid']    ?? 0),
				'heal_pct'     => (int)($kit['heal_pct']    ?? 0),
				'healed'       => 0,
				/* ONCE. Without this the opponent re-applied armour
				   every time its pool emptied, which is unlimited
				   mitigation -- traced as a mirror match the player
				   lost 100% of the time. The player's armour is
				   limited by what they actually hold. */
				'armored'      => 0,
				/*
				 * THE OPPONENT'S SWINGS ARE SCARCE TOO, from the same
				 * formula as the player's. Without this it swings its
				 * best weapon every single turn for free while the
				 * player is rationing theirs, which made a level-4
				 * template beat a bare-handed player 100% of the time
				 * in five turns. Measured, not guessed -- the balance
				 * report is what found it.
				 */
				'swings'       => $kit['weapon_level'] ? gaunt_weapon_uses($kit['weapon_level']) : 0,
			),
		),
		'log'   => array(),
		/* Reward items the player has committed DURING the fight. Not
		   deducted here -- gauntletResolveEncounter() validates and
		   spends them when the fight closes, so the payout rules stay
		   in the one place they already lived. */
		'staked' => array(),
		'over'  => false,
		'win'   => null,
	);
}

/*
 * WHO SWINGS FIRST IS ROLLED, and that is not a detail.
 *
 * With the player always acting first, two identical bare-handed
 * fighters came out 73/27 to the player -- measured. A turn-order bias
 * that large swamps the matchup, which is only meant to be worth about
 * 0.85 to 1.20 on the opponent's health, and it would make every other
 * number in this file a lie. Rolled from the fight's own seed, so it is
 * still replayable.
 */
function gaunt_init_first(&$f) {
	if (isset($f['first'])) return;
	$f['first'] = (gaunt_rand($f) < 0.5) ? 'foe' : 'you';
	if ($f['first'] === 'foe') {
		gaunt_say($f, 'foe', 'init', 'moves first', array('sfx' => ''));
		gaunt_foe_turn($f);
		gaunt_check_over($f);
	}
}

/* ===================== RESOLUTION ===================================== */

/** Push one timeline entry. The client animates from these and nothing else. */
function gaunt_say(&$f, $who, $kind, $text, $extra = array()) {
	$e = array('who' => $who, 'kind' => $kind, 'text' => $text);
	foreach ($extra as $k => $v) $e[$k] = $v;
	$f['log'][] = $e;
}

/**
 * Land damage on a side, armour first.
 *
 * ARMOUR SOAKS A SHARE OF EACH HIT AND LOSES THAT MUCH POOL, so it wears
 * out faster against heavy weapons -- which is the behaviour people
 * expect and the reason it is a pool rather than a percentage. A share
 * rather than a flat cap, so a weak attack is blunted but never nullified.
 */
function gaunt_damage(&$f, $side, $amount) {
	$amount = max(0, (int)$amount);
	$soaked = 0;
	if ($f[$side]['arm'] > 0 && $amount > 0) {
		$cap    = (int)floor($amount * GAUNT_ARM_SOAK_SHARE);
		$soaked = max(0, min($f[$side]['arm'], $cap));
		$f[$side]['arm']    -= $soaked;
		$amount             -= $soaked;
		if ($f[$side]['arm'] <= 0) $f[$side]['armLevel'] = 0;
	}
	$f[$side]['hp'] = max(0, $f[$side]['hp'] - $amount);
	return array('dealt' => $amount, 'soaked' => $soaked);
}

function gaunt_check_over(&$f) {
	/*
	 * THE FALL IS AN EVENT, not just a state. Without an entry on the
	 * timeline the client has nothing to hang the death on -- the
	 * portrait would simply be grey on the next render with no moment
	 * of it happening, and no cue.
	 */
	if ($f['you']['hp'] <= 0) {
		$f['over'] = true; $f['win'] = 'foe';
		gaunt_say($f, 'you', 'down', 'is down', array('sfx' => 'ko'));
	}
	elseif ($f['foe']['hp'] <= 0) {
		$f['over'] = true; $f['win'] = 'you';
		gaunt_say($f, 'foe', 'down', 'is down', array('sfx' => 'ko'));
	}
	elseif ($f['turn'] >= GAUNT_MAX_TURNS) {
		/* Whoever is further ahead on remaining share takes it. A draw is
		   not a state the run can hold, and a fight that never ends is a
		   bug rather than a stalemate. */
		$f['over'] = true;
		$yr = $f['you']['hp'] / max(1, $f['you']['max']);
		$fr = $f['foe']['hp'] / max(1, $f['foe']['max']);
		$f['win'] = ($yr >= $fr) ? 'you' : 'foe';
	}
	return $f['over'];
}

/**
 * One exchange: the player's action, then the opponent's reply if it is
 * still standing. Returns the entries added this turn.
 *
 * $act  ['type' => 'bare'|'weapon'|'armor'|'heal',
 *        'level' => weapon/armour level, 'pct' => heal percentage,
 *        'name' => what to call it, 'sfx' => the cue to play]
 */
function gaunt_act(&$f, $act) {
	if (!empty($f['over'])) return array();
	$from = count($f['log']);
	gaunt_init_first($f);
	if (!empty($f['over'])) return array_slice($f['log'], $from);
	$f['turn']++;
	$type = (string)($act['type'] ?? 'bare');
	$name = (string)($act['name'] ?? '');

	if ($type === 'stake') {
		/*
		 * COMMITTING A REWARD ITEM, and it costs the turn like anything
		 * else. That cost is the whole decision: free, you would always
		 * play the doubler the moment a fight looked won and there would
		 * be nothing to weigh. Paid for in tempo, staking while ahead can
		 * still lose you the fight -- which is what makes being ahead
		 * worth something.
		 */
		$cid = (int)($act['id'] ?? 0);
		if ($cid > 0 && !in_array($cid, $f['staked'], true)) $f['staked'][] = $cid;
		gaunt_say($f, 'you', 'stake', ($name !== '' ? $name : 'Staked'),
			array('sfx' => 'equip'));

	} elseif ($type === 'armor') {
		$lv = max(1, (int)($act['level'] ?? 1));
		$f['you']['arm']      = $lv * GAUNT_ARM_POOL_PER_LEVEL;
		$f['you']['armLevel'] = $lv;
		gaunt_say($f, 'you', 'armor', ($name !== '' ? $name : 'Armour') . ' on',
			array('sfx' => 'equip', 'pool' => $f['you']['arm']));

	} elseif ($type === 'heal') {
		$pct  = max(1, (int)($act['pct'] ?? 25));
		$gain = (int)round($f['you']['max'] * $pct * GAUNT_HEAL_FRACTION);
		$before = $f['you']['hp'];
		$f['you']['hp'] = min($f['you']['max'], $f['you']['hp'] + $gain);
		gaunt_say($f, 'you', 'heal', '+' . ($f['you']['hp'] - $before),
			array('sfx' => 'heal', 'amount' => $f['you']['hp'] - $before));

	} else {
		if ($type === 'weapon') {
			$lv  = max(1, (int)($act['level'] ?? 1));
			$mid = GAUNT_WPN_FLAT + $lv * GAUNT_WPN_PER_LEVEL;
			$dmg = gaunt_rint($f, $mid - GAUNT_WPN_SPREAD, $mid + GAUNT_WPN_SPREAD);
			$sfx = (string)($act['sfx'] ?? 'melee');
		} else {
			$dmg = gaunt_rint($f, GAUNT_BARE_MIN, GAUNT_BARE_MAX);
			$sfx = 'fist';
			$name = 'Bare hands';
		}
		$r = gaunt_damage($f, 'foe', $dmg);
		gaunt_say($f, 'you', 'hit', '-' . $r['dealt'],
			array('sfx' => $sfx, 'amount' => $r['dealt'], 'soaked' => $r['soaked'],
			      'name' => $name, 'big' => ($r['dealt'] >= 25)));
	}

	if (gaunt_check_over($f)) return array_slice($f['log'], $from);

	gaunt_foe_turn($f);
	gaunt_check_over($f);
	return array_slice($f['log'], $from);
}

/**
 * The opponent's reply, chosen from its template.
 *
 * Deliberately simple and deliberately not stupid: heal when badly hurt,
 * put armour on once, otherwise swing. It does not need to be clever --
 * the interest is in the player's resource decisions, and an opponent
 * that outplays you with hidden information is not fun, it is unfair.
 */
function gaunt_foe_turn(&$f) {
	$kit = $f['foe']['kit'];

	/* ARMOUR FIRST, as any sensible player would. Leaving it until after
	   the heal check meant the opponent spent the opening turns naked and
	   lost a mirror match 99 times in 100 -- measured. */
	if ($kit['armor_level'] > 0 && $f['foe']['armLevel'] === 0 && $kit['armored'] < 1) {
		$lv = $kit['armor_level'];
		$f['foe']['kit']['armored'] = 1;
		$f['foe']['arm']      = $lv * GAUNT_ARM_POOL_PER_LEVEL;
		$f['foe']['armLevel'] = $lv;
		gaunt_say($f, 'foe', 'armor', 'Armour on',
			array('sfx' => 'equip', 'pool' => $f['foe']['arm']));
		return;
	}

	if ($kit['can_heal'] && $kit['healed'] < 1
	    && $f['foe']['hp'] < $f['foe']['max'] * GAUNT_FOE_HEAL_AT) {
		/* The real consumable's percentage. GAUNT_FOE_HEAL_PCT is only a
		   floor for a fight saved before the kit carried one. */
		$hpct = (int)($kit['heal_pct'] ?? 0);
		if ($hpct < 1) $hpct = GAUNT_FOE_HEAL_PCT;
		$gain = (int)round($f['foe']['max'] * $hpct * GAUNT_HEAL_FRACTION);
		$before = $f['foe']['hp'];
		$f['foe']['hp'] = min($f['foe']['max'], $f['foe']['hp'] + $gain);
		$f['foe']['kit']['healed'] = 1;
		gaunt_say($f, 'foe', 'heal', '+' . ($f['foe']['hp'] - $before),
			array('sfx' => 'heal', 'amount' => $f['foe']['hp'] - $before));
		return;
	}

	if ($kit['weapon_level'] > 0 && $f['foe']['kit']['swings'] > 0) {
		$lv  = $kit['weapon_level'];
		$f['foe']['kit']['swings']--;
		$mid = GAUNT_WPN_FLAT + $lv * GAUNT_WPN_PER_LEVEL;
		$dmg = gaunt_rint($f, $mid - GAUNT_WPN_SPREAD, $mid + GAUNT_WPN_SPREAD);
		$sfx = 'melee';
	} else {
		$dmg = gaunt_rint($f, GAUNT_BARE_MIN, GAUNT_BARE_MAX);
		$sfx = 'fist';
	}
	$r = gaunt_damage($f, 'you', $dmg);
	gaunt_say($f, 'foe', 'hit', '-' . $r['dealt'],
		array('sfx' => $sfx, 'amount' => $r['dealt'], 'soaked' => $r['soaked'],
		      'big' => ($r['dealt'] >= 25)));
}

/* ===================== WHAT THEY WERE CARRYING ========================
 * Pure, so the drop can be tested without a database.
 * ===================================================================== */

/**
 * What the opponent actually PLAYED in this fight, as droppable salvage.
 *
 * From what they played, not from their inventory: the drop is earned
 * against the thing that hurt you, and an opponent who never got to
 * swing drops nothing. That is also what makes a well-armed rival worth
 * fighting -- uncapped, a stocked opponent is pure downside, a harder
 * fight for the same reward. Beating them should arm you.
 */
function gaunt_spoils($fight) {
	$out = array();
	$kit = $fight['foe']['kit'] ?? array();
	$used = array('weapon' => false, 'armor' => false, 'heal' => false);
	foreach (($fight['log'] ?? array()) as $e) {
		if (($e['who'] ?? '') !== 'foe') continue;
		if ($e['kind'] === 'hit' && !empty($kit['weapon_level'])
		    && ($e['sfx'] ?? '') !== 'fist') $used['weapon'] = true;
		if ($e['kind'] === 'armor') $used['armor'] = true;
		if ($e['kind'] === 'heal')  $used['heal']  = true;
	}
	/* Each spoil names the REAL item it came off: a weapons row, an
	   armor row, a consumable. Nothing here is invented. */
	if ($used['weapon'] && !empty($kit['weapon_level']))
		$out[] = array('kind' => 'weapon', 'level' => (int)$kit['weapon_level'],
		               'item_id' => (int)($kit['weapon_id'] ?? 0),
		               'name'    => (string)($kit['weapon_name'] ?? ''),
		               'uses' => max(1, (int)round(gaunt_weapon_uses($kit['weapon_level']) / 2)));
	if ($used['armor'] && !empty($kit['armor_level']))
		$out[] = array('kind' => 'armor', 'level' => (int)$kit['armor_level'],
		               'item_id' => (int)($kit['armor_id'] ?? 0),
		               'name'    => (string)($kit['armor_name'] ?? ''),
		               'uses' => 1);
	if ($used['heal'] && !empty($kit['heal_cid']))
		$out[] = array('kind' => 'heal', 'cid' => (int)$kit['heal_cid'],
		               'pct' => (int)($kit['heal_pct'] ?: GAUNT_FOE_HEAL_PCT), 'uses' => 1);
	return $out;
}

/**
 * Which of the spoils actually drops. A chance, not a certainty -- three
 * encounters each handing over everything would flood a run and make the
 * player's own inventory beside the point.
 *
 * Seeded from the fight, so it is replayable like everything else and a
 * reload cannot re-roll a better drop.
 */
function gaunt_take_spoils($fight) {
	return gaunt_spoils($fight);
}

/* ===================== THE CHEST =====================================
 * Pure, so what a run pays can be tested without a database.
 * ===================================================================== */

/**
 * What a SWEPT run's chest holds.
 *
 * ONLY A SWEEP OPENS ONE. gaunt_chest_pending() requires
 * `wins >= GAUNTLET_MAX_WINS`, and gaunt_chest_claim() refuses before
 * it ever reaches here, so a run that took one opponent down and was
 * then lost pays nothing. It used to pay on any single win, which put
 * a chest on the defeat screen -- a reward for losing -- and that was
 * reported and fixed.
 *
 * THE TIERS BELOW THEREFORE NEVER FIRE TODAY. $wins is always
 * GAUNTLET_MAX_WINS at the only call site. They are kept because they
 * are the whole mechanism for paying partial runs, which is a real
 * option -- the closed loop for the under-equipped is real (no items,
 * no win; no win, no chest; no chest, no items) -- but it is NOT what
 * ships. This comment used to argue for it as though it did, which is
 * how a tier table for one and two wins ended up being described to
 * the owner as live. The harness pins the gate against this function
 * so the two cannot drift again.
 *
 * AND WHAT YOU TOOK OFF OPPONENTS COUNTS. Salvage itself dies with the
 * run; the fact that you took it does not. A run spent beating armed
 * rivals pays better than one spent beating empty ones, which is the
 * other half of making a dangerous draw worth having.
 *
 * Returns consumable_id => quantity.
 */
function gaunt_chest_contents($wins, $haul, $seed) {
	$wins = max(0, (int)$wins);
	if ($wins < 1) return array();          /* no win, no chest */
	$haul = max(0, min(GAUNT_CHEST_HAUL_CAP, (int)$haul));

	$f = array('seed' => (int)$seed ^ 0xC4E57);
	$n = $wins + (int)floor($haul / 2);     /* how many items */

	/*
	 * The tier a run can reach is bought with wins. One win pays the
	 * common filler; only a sweep can produce the full heal, which is
	 * what keeps three wins worth chasing once the cliff is gone.
	 *
	 * ALL SEVEN CONSUMABLES, NOT JUST THE FOUR HEALS. The pool was the
	 * Success items alone, so every chest ever opened was percentages
	 * -- reported exactly that way. Fast Forward and the two stakes are
	 * real items a player spends here, and a chest of nothing but heals
	 * feeds the one thing that already decides fights (see the heal
	 * cliff in skullpaper/MAINTENANCE.md); variety makes it pay for the
	 * run rather than just topping up the thing that trivialises it.
	 *
	 * GEAR IS DELIBERATELY NOT HERE. Weapons and armour are DURABLE --
	 * nothing consumes them, and they are shared with Realms -- so
	 * minting them from an activity run three times a day is an
	 * economy change in another game, not a tuning change in this one.
	 * It is also self-defeating: gaunt_cap_kit() caps the OPPONENT at
	 * the player's best gear, so paying out weapons arms the enemy too.
	 */
	$pool = array(GAUNTLET_C_25, GAUNTLET_C_FF);
	if ($wins >= 2) { $pool[] = GAUNTLET_C_50; $pool[] = GAUNTLET_C_DOUBLE; }
	if ($wins >= 3) { $pool[] = GAUNTLET_C_75; $pool[] = GAUNTLET_C_100;
	                  $pool[] = GAUNTLET_C_RANDOM; }

	$out = array();
	for ($i = 0; $i < $n; $i++) {
		$cid = $pool[gaunt_rint($f, 0, count($pool) - 1)];
		$out[$cid] = (int)($out[$cid] ?? 0) + 1;
	}
	return $out;
}
