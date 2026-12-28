<?php
/**
 * lib/launchpad-catalogue.php — the platform, as a list, in one place.
 *
 * LIFTED OUT OF launchpad.php BECAUSE A SECOND READER APPEARED.
 * admin-outreach.php builds a post telling a partner community what is on
 * the platform now, and the honest source for that is the same list the
 * Launchpad shows players -- it is the first page after login, so it is
 * kept current because people use it. A hand-written second copy in the
 * outreach tool would be wrong within a month, and wrong in the direction
 * that matters: a post that omits the game somebody would have come back
 * for.
 *
 * This platform has had the same bug four times with gateway lists and
 * chain maps, and admin_tabs() exists for exactly this reason: two copies
 * of a list are one list and one bug.
 *
 * NOTHING BUT THE ARRAY LIVES HERE. No db.php, no session, no output --
 * so any page can require it, including one that has already drawn its
 * header. launchpad.php requires this and then renders it; the outreach
 * tool requires it and reads the names.
 */

/*
 * A FIFTH ELEMENT, OPTIONAL: what the account must already have.
 *
 *   array(url, emoji, name, one-line description [, requirement])
 *
 * Read by player_need_met() in lib/player-state.php, which the Launchpad
 * groups by and the nav marks by. Readers that only want the names --
 * admin-outreach.php builds a partner post from this list -- index 0 to 3
 * and are unaffected.
 *
 * ONLY VERIFIED GATES CARRY ONE. A tile wrongly marked ready costs a click;
 * a tile wrongly marked "needs a Fighter" tells somebody a door is shut
 * that was open, and they believe it. So each requirement below was read
 * out of the destination page, and everything unchecked stays open. Realm
 * Guardians is the case that proves it -- it reads like it needs a realm
 * and explicitly does not: "You have no realm, so you hold the wall with
 * conscripts." The four Drop Ship themes are unmarked for the same reason:
 * nobody has established what they do with an empty roster.
 */

/*
 * The platform, as a player sees it. Mirrors the nav's own grouping (Play /
 * NFTs / Stats / Account) rather than inventing a second taxonomy, so someone
 * who learns this page can still find things in the menu afterwards.
 *
 * EMOJI IS THE FALLBACK, NOT THE PLAN, for the Play section.
 *
 * It was the plan, and for a good reason: images deploy by FTP outside
 * this repo, so new icons would mean uploads that have to land before
 * this page stops looking broken, and this is the first page after
 * login. $lp_icons below resolves that rather than ignoring it. Every
 * entry keeps its emoji, the markup renders the image WITH the emoji
 * behind it, and an icon that has not been uploaded -- or ever is -- is
 * the page exactly as it was. Nothing here is a dependency.
 *
 * KEYED BY NAME, NOT A SIXTH ARRAY ELEMENT. The shape above is a
 * documented contract: readers that only want the names use index 0 to
 * 3, and admin-outreach.php is one of them. A fifth element already
 * means "requirement", so a sixth would have to be reached past it with
 * a placeholder on every entry that has no gate. A separate map costs
 * those readers nothing.
 */
/*
 * THE ART. Every tile on the Launchpad, in three sheets: play/,
 * collect/ and progress/.
 *
 * The COLOUR is not here: a tile wears its section's accent, and those
 * are set on the sections themselves. See the note there -- they are
 * measured out of these same images.
 */
$lp_icons = array(
	'DHC Fighters'     => 'play/dhc-fighters',
	'DHC Arena'        => 'play/dhc-arena',
	'DHC Bosses'       => 'play/dhc-bosses',
	'DHC Drop Ship'    => 'play/dhc-dropship',
	'Missions'         => 'play/missions',
	'Realms'           => 'play/realms',
	'Realm Guardians'  => 'play/guardians',
	'Crypt Crawl'      => 'play/cryptcrawl',
	'Crypt Conquest'   => 'play/cryptconquest',
	'Monstrocity'      => 'play/monstrocity',
	'Boss Battles'     => 'play/bossbattles',
	'Skull Swap'       => 'play/skullswap',
	'Skull Racer'      => 'play/skullracer',
	'Sarcophagus'      => 'play/sarcophagus',
	'Gauntlets'        => 'play/gauntlets',
	'Obscura'          => 'play/obscura',
	'Drop Ship'        => 'play/dropship',
	'Dread City'       => 'play/dreadcity',
	/* play/, though the tile now sits in Progress: this names the sheet the
	   crop came from, and the file on the server is icons/play/infiltration.webp.
	   Renaming it here without moving the upload is a 404 and a tile that
	   silently falls back to its emoji. */
	'Infiltration'     => 'play/infiltration',

	/* ---- Collect ---- */
	'My NFTs'          => 'collect/my-nfts',
	'Store'            => 'collect/store',
	'Auctions'         => 'collect/auctions',
	'Raffles'          => 'collect/raffles',
	'Gallery'          => 'collect/gallery',
	'Collections'      => 'collect/collections',
	'Music Videos'     => 'collect/music-videos',
	'Diamond Skulls'   => 'collect/diamond-skulls',
	'Skulliverse'      => 'collect/skulliverse',
	/* ---- Progress ---- */
	'Leaderboards'     => 'progress/leaderboards',
	'Profile'          => 'progress/profile',
	'Points'           => 'progress/points',
	'Crafting'         => 'progress/crafting',
	'Transactions'     => 'progress/transactions',
	'Wallets'          => 'progress/wallets',
	'Analytics'        => 'progress/analytics',
	'Skull Paper'      => 'progress/skullpaper',
);

/**
 * THE FIRST SIX THINGS, in the order a new player should meet them.
 *
 * WHERE THIS LIST CAME FROM. A new member said "there are 20 boxes to
 * click! I have no idea what any of them do?" and, once he was connected,
 * "now there's a million things to choose from?". The Launchpad renders
 * thirty-eight tiles at equal weight. The answer he was given in Discord
 * was a SEQUENCE -- missions, daily reward, realm, fighter, then one of
 * the light games -- and that sequence is this array. The knowledge
 * existed; the page did not have it.
 *
 * URLS, NOT POSITIONS. The items are positional arrays and their order
 * inside a section changes; matching on the url means reordering the
 * catalogue cannot silently empty the starter set.
 *
 * A URL HERE THAT IS NOT IN $lp_sections IS A TYPO, not a feature --
 * launchpad-starter-harness.php fails on one rather than letting the
 * starter grid quietly come back one tile short.
 */
$lp_starter = array(
	'missions.php',        // where he was told to start, and it pays daily
	'realms.php',          // "then establish a realm"
	'dhcfighters.php',     // "then try assembling a fighter"
	'skullswap.php',       // "a lightweight game"
	'skullracer.php',      // "if you're into old skool racers"
	'gauntlets.php',       // one more that needs only NFTs, no build step
	/* Three more so the row fills the width on a desktop rather than
	   stopping half way across, which read as a page that had not finished
	   loading. */
	'monstrocity.php',
	'monstrocity.php#boss',
	/* Infiltration is a tile here and NOT on any public page -- the
	   Launchpad is behind the login, which is the whole reason the
	   catalogue allows it. It must stay out of the Skull Paper and the news
	   feed; see the note on its catalogue entry. */
	'infiltration.php',
);

$lp_sections = array(
	'Play' => array(
		/*
		 * MEASURED, AND DELIBERATELY SEPARATED. Each section's accent is
		 * a hue that genuinely appears in that section's own artwork --
		 * amber is the torchlight and sparks through Play, magenta is the
		 * Store's neon and the Raffle ticket, violet is what Progress is
		 * almost entirely made of. Of every triple where each hue is
		 * really present in its own sheet, this is the one furthest
		 * apart: 60 degrees between each, which is as much separation as
		 * art this consistently violet allows.
		 */
		'accent' => '#e6a449',
		'blurb'  => 'Every game on the platform. Most pay CARBON just for finishing a run.',
		'items'  => array(
			/*
			 * DHC LEADS THE LIST. It is four surfaces of one activity -- build
			 * a Fighter, fight a rival with it, fight the community's bosses
			 * with it, field it as a soldier -- and it is the thing a new
			 * player is most likely to be here for. Everything below is a
			 * game you can play on its own; these four feed each other, so
			 * they read as a block rather than four entries scattered through
			 * an alphabet.
			 */
			array('dhcfighters.php',     '🧬', 'DHC Fighters',    'Earn traits, build Fighters, rank up'),
			array('dhcarena.php',        '🏟️', 'DHC Arena',       'Send a Crew of 3 against a rival', 'fighter'),   // dhcarena.php's own empty state is "No Fighters yet"
			array('dhcbosses.php',       '☠️', 'DHC Bosses',      '3 shared bosses, 1 health bar each', 'fighter'),   // its header: a Crew of three, same as Arena
			/* ?project_id=5 for the same reason every Drop Ship entry below
			   carries one: they are a single codebase switched by a session
			   value, so without it each tile opens whichever game the session
			   was last left on. */
			array('dropship/dashboard.php?project_id=5', '🚀', 'DHC Drop Ship', 'Field your Fighters as soldiers'),

			array('missions.php',        '🗺️', 'Missions',        'Send NFTs on timed runs for points', 'nft'),   // missions send NFTs; an item-only load-out still needs some at home
			array('realms.php',          '🏰', 'Realms',          'Build a realm, raid your rivals', 'nft'),   // "You must own at least 1 NFT from ..."
			array('guardians.php',       '🛡️', 'Realm Guardians', 'Hold your realm against the horde'),
			array('cryptcrawl.php',      '💀', 'Crypt Crawl',     'Solo dungeon card game'),
			array('cryptconquest.php',   '👑', 'Crypt Conquest',  'Regicide-style card game'),
			array('monstrocity.php',     '👾', 'Monstrocity',     'Match 3 RPG campaign'),
			array('monstrocity.php#boss', '🐉', 'Boss Battles',    'Co-op community boss fights'),
			array('skullswap.php',       '🔄', 'Skull Swap',      'Match 3 score chase'),
			array('skullracer.php',      '🏁', 'Skull Racer',     'Pseudo-3D arcade racer'),
			array('pinball.php',         '⚰️', 'Sarcophagus',     'Three-deck pinball table'),
			array('gauntlets.php',       '🥊', 'Gauntlets',       'NFT roguelike run', 'nft'),   // every run is keyed on an nft_id
			array('obscura.php',         '🔍', 'Obscura',         'Name the collection from a sliver'),

			// dashboard.php, NOT the bare directory. `dropship/` serves index.php,
			// which is an unconditional redirect to the Skulliance login -- so a
			// player who was ALREADY logged in got bounced to a login page. The
			// nav link in header.php has always pointed at dashboard.php, which is
			// why that one worked and this one did not.
			// ?project_id= on EVERY one of them, not just the Lounge. They are one
			// codebase switched by a session value, so without it each tile opened
			// whichever game the session was last left on -- click Oculus Lounge,
			// then Drop Ship, and you got the Lounge again. dropship.php validates
			// the id against getProjects(). The ids are the ones in
			// dropshipArtThemes(): 1 Drop Ship, 2 Dread City, 3 Filthy Mermaid,
			// 4 Oculus Lounge.
			array('dropship/dashboard.php?project_id=1', '🪖', 'Drop Ship',      'NFT battler'),
			array('dropship/dashboard.php?project_id=2', '🌃', 'Dread City',     'NFT battler, Dread City theme'),
			// FILTHY MERMAID AND OCULUS LOUNGE ARE NOT LISTED HERE.
			// Both are reskins reachable from inside Drop Ship, and
			// the Lounge is NSFW -- neither needs to be the first
			// thing a player meets on the page they land on after
			// logging in. They still work: the ?project_id= links are
			// unchanged and the game's own picker reaches all four.

			/*
			 * LAST IN THE SECTION, after the Drop Ship themes. The owner's
			 * placement: it is the odd one out, because everything above it
			 * is something you play on this site and this is something you
			 * do on X.
			 *
			 * Play is still the right section -- it is where somebody looks
			 * for "what can I do that earns a trait" -- and it has no other
			 * home: it cannot go in dhc-nav.php, because that strip is
			 * included on the PUBLIC Arena page and this must not be put in
			 * front of anonymous visitors. The Launchpad is behind the login
			 * (logged out it redirects to error.php), so a tile here is safe
			 * where a nav entry there would not be.
			 */
		),
	),
	'Collect' => array(
		'accent' => '#e6498a',
		'blurb'  => 'Your NFTs, and the places to get more of them.',
		'items'  => array(
			array('my-nfts.php',         '🎒', 'My NFTs',         'Everything you have staked'),
			array('store.php',           '🏪', 'Store',           'Free member claims'),
			array('auctions.php',        '🔨', 'Auctions',        'Bid on NFTs'),
			array('raffles.php',         '🎟️', 'Raffles',         'Ticketed draws'),
			array('gallery.php',         '🖼️', 'Gallery',         'Browse the collections'),
			array('collections.php',     '📚', 'Collections',     'Every supported project'),
			array('musicvideos.php',     '🎬', 'Music Videos',    'Made with the projects\' art'),
			array('diamond-skulls.php',  '💎', 'Diamond Skulls',  'Delegation rewards'),
			array('skulliverse.php',     '🌌', 'Skulliverse',     'The wider universe'),
		),
	),
	'Progress' => array(
		'accent' => '#8a49e6',
		'blurb'  => 'Where you stand, and what your points are worth.',
		'items'  => array(
			array('leaderboards.php',    '🏆', 'Leaderboards',    'Every board, with who leads it'),
			array('profile.php',         '🪪', 'Profile',         'Your public page'),
			array('points.php',          '⚡', 'Points',          'What you have earned'),
			array('crafting.php',        '⚗️', 'Crafting',        'Burn CARBON for DIAMOND'),
			array('transactions.php',    '🧾', 'Transactions',    'Your full history'),
			array('wallets.php',         '👛', 'Wallets',         'Connected addresses'),
			array('analytics.php',       '📊', 'Analytics',       'Platform-wide numbers'),
			array('skullpaper.php',      '📖', 'Skull Paper',     'How all of it works'),
			/* MOVED OUT OF PLAY, which is a layout fix and not a reclassification:
			   Infiltration is a game sitting in the section about where you
			   stand. Play had grown to nineteen tiles and Progress was one
			   short of filling its last row at full width, so this evens both.
			   Its icon path still reads play/ on purpose -- see the note on
			   $lp_icons, where the prefix names the SHEET a crop came from and
			   not the section the tile is shown in. */
			array('infiltration.php',    '🎯', 'Infiltration',    'Target, infiltrate, climb the rarity ladder'),
		),
	),
);

/**
 * The requirement declared for a URL, or '' when there is none.
 *
 * HERE SO THE NAV AND THE LAUNCHPAD CANNOT DISAGREE. The nav's link list
 * lives in header.php and is written out by hand; this is the lookup that
 * lets it mark the same things this page marks, without a second table of
 * requirements that would drift from the first one inside a month.
 *
 * Matched on the path only -- the nav carries query strings and anchors
 * that the catalogue does not, and vice versa.
 */
function lp_need_for_url($url) {
	global $lp_sections;
	static $map = null;
	if ($map === null) {
		$map = array();
		foreach ((array)$lp_sections as $sec) {
			foreach ($sec['items'] as $it) {
				if (empty($it[4])) continue;
				$map[strtok((string)$it[0], '?#')] = $it[4];
			}
		}
	}
	$path = strtok((string)$url, '?#');
	return isset($map[$path]) ? $map[$path] : '';
}

/**
 * Catalogue items split into what this account can do and what it cannot.
 *
 * READY FIRST, LOCKED AFTER, ORIGINAL ORDER WITHIN EACH. Not three new
 * sections: the Play / Collect / Progress grouping mirrors the nav, which
 * is the thing somebody learns and then uses for the next year, and
 * replacing it with buckets that collapse into one the moment an account is
 * set up would be churn rather than design.
 */
function lp_split_items($items, $state) {
	$ready = array();
	$later = array();
	foreach ((array)$items as $it) {
		$need = isset($it[4]) ? $it[4] : '';
		if (player_need_met($need, $state)) $ready[] = $it;
		else                                $later[] = $it;
	}
	return array($ready, $later);
}

/**
 * The starter tiles, in starter order, as whole catalogue items.
 *
 * Returns array of items (the same positional shape the grid renders), so
 * the trimmed Launchpad draws them with exactly the same code -- art,
 * gating chip and all -- rather than a second renderer that can drift.
 *
 * ORDER COMES FROM $lp_starter, not from the catalogue. The point of the
 * list is the sequence.
 */
function lp_starter_items($sections, $starter) {
	$by_url = array();
	foreach ((array)$sections as $sec) {
		foreach ((array)$sec['items'] as $it) {
			if (isset($it[0]) && !isset($by_url[$it[0]])) $by_url[$it[0]] = $it;
		}
	}
	$out = array();
	foreach ((array)$starter as $url) {
		if (isset($by_url[$url])) $out[] = $by_url[$url];
	}
	return $out;
}

/** Which starter urls are not in the catalogue at all. Empty is the only
 *  acceptable answer; the harness asserts it. */
function lp_starter_missing($sections, $starter) {
	$have = array();
	foreach ((array)$sections as $sec)
		foreach ((array)$sec['items'] as $it)
			if (isset($it[0])) $have[$it[0]] = true;
	$out = array();
	foreach ((array)$starter as $url) if (!isset($have[$url])) $out[] = $url;
	return $out;
}
