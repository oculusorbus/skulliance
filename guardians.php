<?php
/* nft_thumb(): a 128px copy for a sprite a few dozen pixels across.
   The full file is ~4MB of decoded bitmap and this page can want
   forty of them, next to two canvases and a sound bank. */
require_once __DIR__ . '/lib/nft-thumb.php';

/*
 * REALM GUARDIANS -- tower defense built on the player's own realm.
 *
 * Answers one question: is keeping locations stocked under a wave clock fun?
 * All seven locations are live now, and the baseline comes from the player's
 * REAL realm. See realm-guardians.md for the full design.
 *
 * ---------------------------------------------------------------------------
 * IT CANNOT DAMAGE REALMS OR RAIDS. THAT IS STRUCTURAL, NOT A PROMISE.
 * ---------------------------------------------------------------------------
 * Every query below is a SELECT. There is no INSERT, UPDATE, DELETE, REPLACE,
 * TRUNCATE, ALTER or DROP anywhere in this file, and no migration.
 *
 * It takes a SNAPSHOT and plays with copies. A guardian dying in a siege is a
 * number decrementing in a JS object -- it does not touch `soldiers`, does not
 * set `dead`, does not consume a weapon from `gear`, and does not change a
 * location level. Play it a hundred times and your realm is exactly as you left
 * it. That guarantee is the whole reason this can ship next to raids.
 *
 * Nothing UNSCOPED links here any more: it is in the nav, tiled on the
 * Launchpad, and it has a monthly leaderboard. Persistence, scoring and the
 * Discord post live in guardians-lib.php -- including the migrations, which
 * are NOT in this file. See that file's header for the trust boundary a
 * client-simulated game creates the moment CARBON is on the board.
 *
 * ---------------------------------------------------------------------------
 * WHY THE SIMULATION IS DETERMINISTIC
 * ---------------------------------------------------------------------------
 * Fixed timestep, seeded PRNG, no Math.random, actions recorded with their tick.
 * The real version has to accept a result on a board that pays CARBON, and the
 * only honest way is replaying the player's inputs server-side rather than
 * trusting a reported score. Building it any other way now means throwing it
 * away later -- the Skull Racer ghost-trace lesson, applied before it bites.
 */
include 'db.php';
include 'message.php';

/*
 * PUBLIC, deliberately. It does NOT include skulliance.php (which redirects
 * anonymous visitors to error.php) or the heavy verify.php -- the same pattern
 * skullpaper.php and profile.php use. db.php gives a session and $conn.
 *
 * A logged-out visitor plays the conscript baseline: every realm query below is
 * already inside `if ($rg_me > 0)`, so no realm simply means no head start.
 * Nothing is saved and nothing is scored for them, which is stated on the board
 * rather than discovered when the run ends.
 *
 * The horde is other members' avatars and usernames, and that is no new
 * exposure: profile.php is itself public and shows both. It gates NFTs on
 * visibility == 2, not identity.
 *
 * array_merge, never a raw assign -- a raw assign here can wipe another page's
 * session state. See skulliance.php's own fix for the incident that established
 * that rule.
 */
if (!isset($_SESSION['logged_in']) && isset($_COOKIE['SessionCookie'])) {
	$cookie = json_decode($_COOKIE['SessionCookie'], true);
	if (is_array($cookie)) { $_SESSION = array_merge((array)$_SESSION, $cookie); }
}
// Lights up the personalised navbar for a logged-in visitor; anonymous
// visitors get header.php's default logged-out state.
if (isset($_SESSION['userData']) && is_array($_SESSION['userData'])) {
	$name = $_SESSION['userData']['name'] ?? null;
	$rg_did = $_SESSION['userData']['discord_id'] ?? null;
	$rg_av  = $_SESSION['userData']['avatar'] ?? null;
	if ($name !== null && $rg_did && $rg_av) {
		$avatar_url = avatar_url($rg_did, $rg_av);
	}
}
include 'header.php';
// Persistence only. The realm snapshot below stays SELECT-only; every write
// this game makes is to its own two tables and happens in guardians-lib.php,
// reached through ajax/guardians-save.php.
include_once 'guardians-lib.php';

$rg_me = intval($_SESSION['userData']['user_id'] ?? 0);

// A siege already in progress, if there is one. Never scored -- it only puts
// the player back where they were.
$rg_saved = function_exists('guardiansLoadRun') ? guardiansLoadRun($conn, $rg_me) : null;

/*
 * `soldiers.location` IS A STATE, NOT A `locations.id`.
 *
 * This cost a bug worth recording. Reading the Tower's row out of
 * realms_locations gives a locations.id, and matching soldiers against it looks
 * entirely reasonable -- but the column means something else, so the garrison
 * came back wrong (reported as 20 against 10 actually stationed).
 *
 * The real values, from db.php:
 *   1  reserve / barracks   -- createSoldier() inserts with location 1
 *   2  Tower garrison       -- deploy sets 2 (db.php:10238), the raid defence
 *                              garrison reads 2 (db.php:10730)
 *   3  out on a raid        -- commit sets 3 (db.php:10667), and it is reset to
 *                              1 when the raid resolves (db.php:7922)
 *
 * `soldiers.raid_id` is NOT the signal for "raiding" either -- raid membership
 * lives in raids_soldiers, and location 3 is what the platform itself checks.
 */
define('RG_LOC_RESERVE', 1);
define('RG_LOC_TOWER',   2);
define('RG_LOC_RAID',    3);

/* ---------------------------------------------------------------------------
 * THE SNAPSHOT. Read-only, and the only reason this file touches the database.
 * --------------------------------------------------------------------------- */
$rg_levels = array('tower'=>0,'barracks'=>0,'armory'=>0,'crypt'=>0,'portal'=>0,'factory'=>0,'mine'=>0);
$rg_army = 0; $rg_armed = 0; $rg_cache = 0; $rg_wlevel = 1; $rg_realm_name = '';
$rg_has_realm = false;
$rg_units = array();   // the player's own soldiers, as NFT art
$rg_acache = 0;        // unissued armor pieces
// Each guardian's ACTUAL kit: {w: weapon level, a: armor level}, 0 for neither.
$rg_kit_tower = array(); $rg_kit_raid = array(); $rg_kit_reserve = array();
// The unissued cache, expanded by quantity into a pool of levels.
$rg_wpool = array(); $rg_apool = array();
// The weapon and armor catalogues, so a forged tier becomes a real item.
$rg_wcat = array(); $rg_acat = array();
$rg_crypt = 0;         // enlisted NFTs currently dead -- they start in the Crypt
/*
 * The realm's theme, used as the page backdrop. Defaults to 7 rather than to
 * nothing: a player with no realm -- a guest, or a member who has not built one
 * -- otherwise got a flat page while everyone else got artwork, which made the
 * public game look like a stripped-down version rather than the same game
 * without a head start. It is only ever a backdrop, so borrowing one costs
 * nothing and claims nothing.
 */
define('RG_DEFAULT_THEME', 7);
$rg_theme = RG_DEFAULT_THEME;
$rg_garrison = 0; $rg_g_armed = 0; $rg_g_armored = 0;   // already on the wall
$rg_raiders  = 0; $rg_r_armed = 0; $rg_r_armored = 0;   // already in the field
$rg_alevel = 1;        // best armor level, decides how much a breach is absorbed

if ($rg_me > 0) {
	$rr = $conn->query("SELECT id, name, theme_id FROM realms WHERE user_id = $rg_me AND active = 1 LIMIT 1");
	if ($rr && $rr->num_rows > 0) {
		$rrow = $rr->fetch_assoc();
		$rg_realm_id = intval($rrow['id']);
		$rg_realm_name = (string)$rrow['name'];
		$rg_has_realm = true;
		// A realm's own theme wins. theme_id 0 means it has not chosen one, so
		// the default stands rather than blanking the page.
		$rg_theme = intval($rrow['theme_id'] ?? 0) ?: RG_DEFAULT_THEME;

		// Levels by NAME, not by hardcoded location id -- ids are data, and a
		// reordered locations table should not silently rewire the game.
		$lr = $conn->query("SELECT l.name, rl.level FROM realms_locations rl
		                    INNER JOIN locations l ON l.id = rl.location_id
		                    WHERE rl.realm_id = $rg_realm_id");
		if ($lr) while ($l = $lr->fetch_assoc()) {
			$k = strtolower(trim($l['name']));
			if (array_key_exists($k, $rg_levels)) $rg_levels[$k] = intval($l['level']);
		}

		// The army: enlisted NFTs still alive. Same conditions the realm itself
		// uses everywhere -- dead IS NULL AND active = 1.
		$sr = $conn->query("SELECT COUNT(*) AS cnt FROM soldiers
		                    WHERE realm_id = $rg_realm_id AND dead IS NULL AND active = 1");
		if ($sr && $sr->num_rows) $rg_army = intval($sr->fetch_assoc()['cnt']);

		$ar = $conn->query("SELECT COUNT(*) AS cnt FROM soldiers
		                    WHERE realm_id = $rg_realm_id AND dead IS NULL AND active = 1
		                    AND weapon_id > 0");
		if ($ar && $ar->num_rows) $rg_armed = intval($ar->fetch_assoc()['cnt']);

		/*
		 * THE DEAD COUNT TOO -- they start in the Crypt.
		 *
		 * The roster query above filters on `dead IS NULL`, so a realm with 100
		 * enlisted NFTs but seven in the crypt reported 93 and the player was
		 * right to notice the shortfall. Those seven are not gone; they are
		 * exactly what the Crypt is for. They now seed the in-game Crypt, so the
		 * Raise button has something to work with from the first wave.
		 *
		 * Soldiers away on raids need no special handling: they are alive and
		 * active, so the roster query already counts them. Nothing here filters
		 * on raid_id or location, deliberately -- a guardian on a raid is still
		 * one of yours.
		 */
		$cr = $conn->query("SELECT COUNT(*) AS cnt FROM soldiers
		                    WHERE realm_id = $rg_realm_id AND dead IS NOT NULL AND active = 1");
		if ($cr && $cr->num_rows) $rg_crypt = intval($cr->fetch_assoc()['cnt']);

		/*
		 * THE GARRISON IS ALREADY ON THE WALL.
		 *
		 * Soldiers stationed at the realm's Tower were being counted as reserve,
		 * so a siege opened with an empty wall and the player had to deploy
		 * troops that were, in their realm, already standing there. They now
		 * start in the garrison.
		 *
		 * Their gear comes with them: a soldier's weapon_id and armor_id are
		 * their OWN equipment, distinct from the unissued cache in `gear`, so
		 * seeding them armed and armored costs the cache nothing.
		 */
		/*
		 * EVERY SOLDIER'S ACTUAL KIT, not a headcount and a single MAX level.
		 *
		 * The first pass counted "how many carry something" and then applied the
		 * best level in the CACHE to all of them, so a level-1 pistol and a
		 * level-10 launcher were worth exactly the same and the cache's best
		 * item flattered every soldier who had anything at all.
		 *
		 * Each row is one guardian's real equipment: w = their weapon's level,
		 * a = their armor's level, 0 for neither. Damage and survival are
		 * computed per guardian from these, so a well-kitted army genuinely
		 * outfights a nominally-armed one.
		 *
		 * LEFT JOINs because weapon_id/armor_id are 0 for the unequipped, and an
		 * INNER JOIN would silently drop exactly the soldiers being counted.
		 */
		$rg_kit_sql = "SELECT soldiers.location AS loc,
		                      COALESCE(w.level,0) AS wl, COALESCE(w.name,'') AS wn,
		                      COALESCE(a.level,0) AS al, COALESCE(a.name,'') AS an
		               FROM soldiers
		               LEFT JOIN weapons w ON w.id = soldiers.weapon_id
		               LEFT JOIN armor   a ON a.id = soldiers.armor_id
		               WHERE soldiers.realm_id = $rg_realm_id
		                 AND soldiers.dead IS NULL AND soldiers.active = 1
		               ORDER BY COALESCE(w.level,0) DESC, COALESCE(a.level,0) DESC
		               LIMIT 400";
		$kr = $conn->query($rg_kit_sql);
		if ($kr) while ($k2 = $kr->fetch_assoc()) {
			// The NAME travels with the level. It is what picks both the icon a
			// guardian wears and the sound their weapon makes -- without it every
			// guardian wore the cache's best weapon and fired a random noise.
			$kit = array('w' => intval($k2['wl']), 'wn' => (string)$k2['wn'],
			             'a' => intval($k2['al']), 'an' => (string)$k2['an']);
			$loc = intval($k2['loc']);
			if     ($loc === RG_LOC_TOWER) $rg_kit_tower[]   = $kit;
			elseif ($loc === RG_LOC_RAID)  $rg_kit_raid[]    = $kit;
			else                           $rg_kit_reserve[] = $kit;
		}

		/*
		 * BREAK UP THE GEAR GRADIENT.
		 *
		 * The ORDER BY above exists for one reason: if a realm has more than 400
		 * soldiers, LIMIT has to keep the best rather than an arbitrary 400. But
		 * it also hands each bucket over sorted by weapon level, with armor as
		 * the tiebreaker -- so any batch read off the FRONT is the top weapon
		 * tier to a man (identically armed) while their armor, the secondary
		 * key, still varies. It reads as a bug in the weapon lookup and is
		 * really the sort order showing through.
		 *
		 * Two buckets are read as batches and both need this: the raid line,
		 * which is drawn across the field all at once, and the reserve, which a
		 * Strike shifts a handful off the front of. The Tower bucket is left
		 * alone deliberately -- it wants the best soldiers first, because they
		 * man the wall up to the cap.
		 *
		 * Stride through the sorted list instead of reading it front to back.
		 * Deterministic -- no shuffle(), no rand() -- so the snapshot a replay
		 * reconstructs is byte-identical to this one.
		 */
		$rg_destride = function ($rows) {
			if (count($rows) <= 2) return $rows;
			$stride = max(2, (int)round(sqrt(count($rows))));
			$mixed = array();
			for ($off = 0; $off < $stride; $off++) {
				for ($i = $off; $i < count($rows); $i += $stride) $mixed[] = $rows[$i];
			}
			return $mixed;
		};
		$rg_kit_raid    = $rg_destride($rg_kit_raid);
		$rg_kit_reserve = $rg_destride($rg_kit_reserve);

		/*
		 * SOLDIERS ON RAIDS ARE ALREADY IN THE FIELD.
		 *
		 * They are out attacking somebody right now, which is exactly what a
		 * sortie is -- so they open the siege having already stepped through the
		 * Portal rather than waiting in the barracks. raid_id is the explicit
		 * signal; `location IN(2,3)` in db.php conflates deployment states and
		 * would be a guess.
		 */
		$rr3 = $conn->query("SELECT COUNT(*) AS cnt,
		                            COALESCE(SUM(CASE WHEN weapon_id > 0 THEN 1 ELSE 0 END),0) AS armed,
		                            COALESCE(SUM(CASE WHEN armor_id  > 0 THEN 1 ELSE 0 END),0) AS armored
		                     FROM soldiers
		                     WHERE realm_id = $rg_realm_id AND location = " . RG_LOC_RAID . "
		                       AND dead IS NULL AND active = 1");
		if ($rr3 && $rr3->num_rows) {
			$r3 = $rr3->fetch_assoc();
			$rg_raiders   = intval($r3['cnt']);
			$rg_r_armed   = intval($r3['armed']);
			$rg_r_armored = intval($r3['armored']);
		}

		{
			$tr = $conn->query("SELECT COUNT(*) AS cnt,
			                           COALESCE(SUM(CASE WHEN weapon_id > 0 THEN 1 ELSE 0 END),0) AS armed,
			                           COALESCE(SUM(CASE WHEN armor_id  > 0 THEN 1 ELSE 0 END),0) AS armored
			                    FROM soldiers
			                    WHERE realm_id = $rg_realm_id AND location = " . RG_LOC_TOWER . "
			                      AND dead IS NULL AND active = 1");
			if ($tr && $tr->num_rows) {
				$t = $tr->fetch_assoc();
				$rg_garrison  = intval($t['cnt']);
				$rg_g_armed   = intval($t['armed']);
				$rg_g_armored = intval($t['armored']);
			}
		}

		/*
		 * THE GUARDIANS THEMSELVES. Soldiers are enlisted NFTs, so the units
		 * riding out of the Portal wear their real artwork -- your skulls going
		 * out against their faces. Symmetry with the avatar horde, and it costs
		 * nothing: the art is already cached on this server.
		 *
		 * LOCAL CACHE ONLY, the same rule Obscura settled on: getIPFS() falls
		 * back to a public gateway that is slow and often fails outright, and a
		 * unit that never renders is worse than a plain marker. Files under 1KB
		 * are treated as truncated. No art simply means plain markers.
		 */
		$ur = $conn->query("SELECT nfts.ipfs, nfts.name, nfts.collection_id, collections.project_id
		                    FROM soldiers
		                    INNER JOIN nfts ON nfts.id = soldiers.nft_id
		                    INNER JOIN collections ON collections.id = nfts.collection_id
		                    WHERE soldiers.realm_id = $rg_realm_id
		                      AND soldiers.dead IS NULL AND soldiers.active = 1
		                    LIMIT 40");
		/*
		 * -----------------------------------------------------------
		 * THE 128px COPY, OR A PLAIN MARKER. NEVER THE FULL FILE.
		 * -----------------------------------------------------------
		 * REPORTED: "realms still kicks me almost immediately... I
		 * didn't have any trouble playing it until the 'faster'
		 * update."
		 *
		 * The pacing change is not what did it. These are the same
		 * 1000x1050 PNGs the mission roster was serving -- 1.1-1.4MB
		 * each and about 4.0MB of DECODED bitmap -- and this loop took
		 * forty of them, as sprites a few dozen pixels across, into a
		 * page that is also running two canvases and a sound bank. At
		 * the 38 NFTs restored to him this morning that is well over
		 * a hundred megabytes of images alone, which is past what a
		 * phone tab is given.
		 *
		 * HIS SOLDIERS CAME BACK TODAY. Before this morning his realm
		 * had almost no enlisted PERPs, so this loop found almost no
		 * art and the game was light. Restoring his NFTs filled the
		 * garrison, and the faster waves put those units on screen
		 * sooner -- which is why it looked like the pacing.
		 *
		 * NO THUMB MEANS NO ART, deliberately, and it is this file's
		 * own rule rather than a new one: the note above already says
		 * a unit that cannot render is worse than a plain marker. So
		 * the worst case here is forty 128px JPEGs, about 2MB decoded,
		 * instead of forty full-size PNGs. Thumbs accumulate anyway --
		 * the Barracks, the Armory and the mission roster all make
		 * them for these same NFTs.
		 */
		if ($ur) while ($u = $ur->fetch_assoc()) {
			$ipfs = (string)$u['ipfs'];
			if ($ipfs === '' || strpos($ipfs, 'data:image/svg+xml;base64') === 0) continue;
			$pid = intval($u['project_id']); $cid = intval($u['collection_id']);
			$hit = glob(__DIR__ . '/images/nfts/' . $pid . '/' . $cid . '/' . md5($ipfs) . '.*');
			if (empty($hit) || @filesize($hit[0]) < 1024) continue;
			$full = '/staking/images/nfts/' . $pid . '/' . $cid . '/' . md5($ipfs) . '.'
			      . pathinfo($hit[0], PATHINFO_EXTENSION);
			$small = nft_thumb($full);
			/* nft_thumb() hands back what it was given when it could not
			   shrink it -- a spent budget, no Imagick, a corrupt file.
			   That is the case this skips rather than ships. */
			if ($small === $full) continue;
			$rg_units[] = array(
				'name' => (string)($u['name'] ?? ''),
				'img'  => $small,
			);
		}
	}

	// The weapon cache is per USER, not per realm -- gear is inventory.
	$gr = $conn->query("SELECT COALESCE(SUM(g.quantity),0) AS qty,
	                           COALESCE(MAX(w.level),1) AS lvl
	                    FROM gear g
	                    INNER JOIN weapons w ON w.id = g.item_id
	                    WHERE g.user_id = $rg_me AND g.type = 'weapon' AND g.quantity > 0");
	if ($gr && $gr->num_rows) {
		$g = $gr->fetch_assoc();
		$rg_cache  = intval($g['qty']);
		$rg_wlevel = max(1, intval($g['lvl']));
	}

	/*
	 * The best weapon in the cache, worn by armed guardians on the field.
	 *
	 * Icon path is built exactly as cryptcrawl-render.php:379 builds it --
	 * icons/<lowercase name, spaces to dashes>.png -- which is also what the
	 * Armory modal in Realms uses. All ten verified 200 before shipping; note
	 * the dashes matter ("Machine Gun" is machine-gun.png, and machinegun.png
	 * is a 404).
	 */
	/*
	 * THE CACHE IS A POOL OF VARIED GEAR, not a quantity and a best level.
	 *
	 * Unissued gear has its own spread of levels, and issuing it should hand out
	 * what is actually in there -- a mix -- rather than pretending every piece
	 * is the best one owned. Expanded by quantity so a stack of five level-2
	 * weapons really is five draws at level 2, and capped so a large inventory
	 * cannot bloat the page.
	 */
	$pr = $conn->query("SELECT g.type, COALESCE(w.level, a.level, 1) AS lvl,
	                           COALESCE(w.name, a.name, '') AS nm, g.quantity
	                    FROM gear g
	                    LEFT JOIN weapons w ON g.type = 'weapon' AND w.id = g.item_id
	                    LEFT JOIN armor   a ON g.type = 'armor'  AND a.id = g.item_id
	                    WHERE g.user_id = $rg_me AND g.quantity > 0
	                      AND g.type IN ('weapon','armor')");
	if ($pr) while ($pw = $pr->fetch_assoc()) {
		$piece = array('lvl' => max(1, intval($pw['lvl'])), 'name' => (string)$pw['nm']);
		$qty = min(200, intval($pw['quantity']));
		for ($i = 0; $i < $qty; $i++) {
			if ($pw['type'] === 'weapon') { if (count($rg_wpool) < 300) $rg_wpool[] = $piece; }
			else                          { if (count($rg_apool) < 300) $rg_apool[] = $piece; }
		}
	}
	// Best first, so issuing draws the good stuff before the dregs -- which is
	// what a quartermaster would do and keeps the early waves feeling equipped.
	$rg_bylvl = function ($x, $y) { return $y['lvl'] - $x['lvl']; };
	usort($rg_wpool, $rg_bylvl);
	usort($rg_apool, $rg_bylvl);

	/*
	 * ARMOR. Soldiers carry armor_id as well as weapon_id, and gear holds the
	 * unissued pieces -- so protection is already part of the realm and was
	 * simply missing here. Weapons decide how hard a guardian hits; armor
	 * decides whether they walk away from a breach.
	 */
	$rr2 = $conn->query("SELECT COALESCE(SUM(g.quantity),0) AS qty,
	                            COALESCE(MAX(a.level),1) AS lvl
	                     FROM gear g
	                     INNER JOIN armor a ON a.id = g.item_id
	                     WHERE g.user_id = $rg_me AND g.type = 'armor' AND g.quantity > 0");
	if ($rr2 && $rr2->num_rows) {
		$r2 = $rr2->fetch_assoc();
		$rg_acache = intval($r2['qty']);
		$rg_alevel = max(1, intval($r2['lvl']));
	}
}

/*
 * The catalogues, so gear FORGED in-game gets a real item rather than a bare
 * tier number. A rolled tier looks up the weapon or armor of that level, so
 * the icon it wears and the sound it makes are the platform's own.
 *
 * OUTSIDE the realm gate: this is the platform's reference data, not anything
 * about one player. It used to be read only when the player had a realm, which
 * meant a conscript's catPick() found nothing and their forge could never
 * produce a single item -- the Armory bar filled forever and handed back null.
 */
$cwr = $conn->query("SELECT name, level FROM weapons ORDER BY level ASC");
if ($cwr) while ($cw = $cwr->fetch_assoc()) {
	$rg_wcat[] = array('name' => (string)$cw['name'], 'lvl' => intval($cw['level']));
}
$car = $conn->query("SELECT name, level FROM armor ORDER BY level ASC");
if ($car) while ($ca = $car->fetch_assoc()) {
	$rg_acat[] = array('name' => (string)$ca['name'], 'lvl' => intval($ca['level']));
}

/*
 * THE CONSCRIPT FLOOR. No realm means no enlisted soldiers and nothing to
 * deploy -- not a weak position, an empty one. Without this the entry-level
 * siege is unplayable rather than merely hard, and the game recruits nobody.
 *
 * This is also what the "from scratch" toggle switches a realm-holder to, so
 * it is built as a standalone baseline rather than as a mutation of $rg_*.
 *
 * The starting cache is REAL pieces off the bottom of the catalogue, not a
 * bare count. It used to set $rg_cache = 2 while leaving the pool empty, so
 * the blurb promised two weapons the quartermaster did not have and the HUD
 * showed zero -- the numbers disagreed with the game.
 */
$rg_floor_lvls = array('tower'=>1,'barracks'=>1,'armory'=>1,'crypt'=>1,'portal'=>1,'factory'=>1,'mine'=>1);
$rg_floor_pool = function ($cat, $n) {
	$out = array();
	if (empty($cat)) return $out;
	$first = $cat[0];   // catalogue is ordered by level ASC, so this is tier 1
	for ($i = 0; $i < $n; $i++) $out[] = array('lvl' => intval($first['lvl']), 'name' => (string)$first['name']);
	return $out;
};
$rg_scratch = array(
	'levels' => $rg_floor_lvls,
	'army'   => 4,  'armed'  => 1,
	'cache'  => 2,  'acache' => 1,
	'wlevel' => 1,  'alevel' => 1,
	'start'  => 1,  'crypt'  => 0,
	'wpool'  => $rg_floor_pool($rg_wcat, 2),
	'apool'  => $rg_floor_pool($rg_acat, 1),
	// No realm means no enlisted NFTs: nobody on the wall, nobody raiding, and
	// an empty reserve. The Barracks is the only source of guardians.
	'kitTower' => array(), 'kitRaid' => array(), 'kitReserve' => array(),
	'garrison' => 0, 'garmed' => 0, 'garmored' => 0,
	'raiders'  => 0, 'ramed'  => 0, 'rarmored' => 0,
);

if (!$rg_has_realm) {
	$rg_levels = $rg_floor_lvls;
	$rg_army   = $rg_scratch['army'];
	$rg_armed  = $rg_scratch['armed'];
	$rg_cache  = $rg_scratch['cache'];
	$rg_acache = $rg_scratch['acache'];
	$rg_wpool  = $rg_scratch['wpool'];
	$rg_apool  = $rg_scratch['apool'];
}

/*
 * THE FACTORY ROLLS REAL CONSUMABLES, using the platform's OWN odds.
 *
 * getFactoryOdds() lives in db.php:10499 and is what the Realms factory modal
 * shows players, so this CALLS it rather than copying the table -- one source,
 * and a balance change there reaches the game for free.
 */
$rg_fodds = function_exists('getFactoryOdds')
	? getFactoryOdds(max(1, $rg_levels['factory']))
	: array(1 => 100);
$rg_con_names = array(
	1 => 'Random Reward', 2 => '25% Success', 3 => 'Fast Forward', 4 => '50% Success',
	5 => '75% Success',   6 => 'Double Rewards', 7 => '100% Success',
);
/*
 * WHAT THE BUTTON SAYS, AND WHAT THE ITEM IS.
 *
 * Realms names these consumables for what they do THERE -- "Double Rewards" is
 * a rewards multiplier on a location. In a siege, with the horde on the wall,
 * that name tells you nothing about whether to press it. So each button leads
 * with what it does HERE and carries the Realms name underneath, which keeps
 * the two learnable as the same object without making the button cryptic at
 * the exact moment it matters.
 *
 * Order is crisis-first and FIXED -- the same item is always in the same place,
 * so it can be found by position once learned rather than read every time.
 */
$rg_con_ui = array(
	6 => array('Wall Shield',  'Absorbs one breach, whole'),
	7 => array('Volley +100%', '+10 wall, +100% for 10s'),
	5 => array('Volley +75%',  '+7.5 wall, +75% for 7.5s'),
	4 => array('Volley +50%',  '+5 wall, +50% for 5s'),
	2 => array('Volley +25%',  '+2.5 wall, +25% for 2.5s'),
	3 => array('Rush Lines',   'Finishes every line, funds the Mine'),
	1 => array('Free Level',   '+1 to a random location that can use it'),
);
/*
 * Two fixed rows, not one grid that wraps wherever the width happens to put it.
 * The four Volleys are ONE item at four strengths -- they are read as a set and
 * compared against each other, so they belong on a line together. The other
 * three do genuinely different things and get a line of three.
 */
$rg_con_rows = array(
	'volleys' => array(7, 5, 4, 2),
	'rest'    => array(6, 3, 1),
);
$rg_build_items = function ($odds) use ($rg_con_names, $rg_con_ui) {
	$out = array();
	foreach ($odds as $cid => $pct) {
		if (!isset($rg_con_names[$cid])) continue;
		$out[] = array(
			'id'   => intval($cid),
			'pct'  => intval($pct),
			'name' => $rg_con_names[$cid],
			'ui'   => $rg_con_ui[$cid][0],
			'blurb'=> $rg_con_ui[$cid][1],
			// Same icon construction the factory modal uses (ajax/get-factory.php:38).
			'icon' => 'icons/' . strtolower(str_replace(array('%', ' '), array('', '-'), $rg_con_names[$cid])) . '.png',
		);
	}
	return $out;
};
$rg_items = $rg_build_items($rg_fodds);
// The scratch baseline runs a level-1 Factory, so it must roll the level-1
// odds rather than inherit the player's table.
$rg_scratch['items'] = $rg_build_items(
	function_exists('getFactoryOdds') ? getFactoryOdds(1) : array(1 => 100)
);

/*
 * A realm is fast-forward: investment sets where on the ladder you begin.
 *
 * Location levels ALONE were not enough. Weapon level multiplies every armed
 * guardian's damage (see towerDamage), and army size decides how many you can
 * field at once -- so a player with a modest realm and a good cache was landing
 * far below their real strength and steamrolling the early waves. All three now
 * feed the score, with weapons weighted heavily because their effect is
 * multiplicative rather than additive.
 */
$rg_total = array_sum($rg_levels);
/*
 * Power counts the READY army, not the crypt.
 *
 * The dead are real guardians and they do prepopulate the in-game Crypt -- but
 * they sit behind a CARBON gate, so they are a resource you may spend into
 * rather than strength you start holding. Counting them would raise the starting
 * wave for a player whose army is largely in the ground, which is backwards.
 * Deliberate, and it also leaves the balance the last playtest approved intact.
 */
$rg_power = $rg_total + $rg_army + ($rg_wlevel * 4);
$rg_start_wave = $rg_has_realm ? max(1, intval(floor($rg_power / 5))) : 1;

/*
 * MUSIC. Discovered, not hardcoded.
 *
 * The tracks live in audio/tracks/ alongside Crypt Crawl's. Unlike images they
 * ARE committed, but the exact filename is still not something to hardcode --
 * spaces, dashes and capitalisation all vary between them, and guessing one
 * wrong fails silently, which is the worst way for this to break.
 *
 * This runs ON the server where the files are, so it just looks. Names are
 * normalised to letters only before matching, which makes it indifferent to
 * "Stand Your Ground.mp3", "stand-your-ground.mp3" or "Stand_Your_Ground.mp3",
 * and it keeps working if the files are renamed later.
 *
 * Anything not matched is simply absent -- no player renders, nothing breaks.
 */
$rg_tracks = array();
/*
 * DECLARATION ORDER IS THE PICKER ORDER, and the first entry is the track that
 * plays by default -- so this list is a decision, not a lookup table.
 *
 * It used to be neither: the loop below emitted matches in glob() order, which
 * is alphabetical by FILENAME, so "Guardians of the Realm" led only because G
 * sorts before S and this array's own order was silently ignored. Mechanical
 * Pulse landed third for the same accidental reason (G < M < S) via the
 * catch-all branch further down, labelled from its filename. Adding a track
 * called anything earlier in the alphabet would have quietly changed which
 * music a player hears first.
 *
 * Guardians of the Realm stays first because that is what plays today.
 */
$rg_want = array(
	'guardiansoftherealm'  => 'Guardians of the Realm',
	'standyourground'      => 'Stand Your Ground',
	'mechanicalpulse'      => 'Mechanical Pulse',
	'frontlineassault'     => 'Frontline Assault',
	'warmachineawakens'    => 'War Machine Awakens',
);
$rg_named = array();
foreach ((array)glob(__DIR__ . '/audio/tracks/*.[mM][pP]3') as $rg_f) {
	$rg_base = pathinfo($rg_f, PATHINFO_FILENAME);
	$rg_key  = strtolower(preg_replace('/[^a-zA-Z]/', '', $rg_base));
	// rawurlencode the FILENAME only -- directory separators must survive,
	// spaces in the name must not.
	$rg_url  = 'audio/tracks/' . rawurlencode($rg_base . '.' . pathinfo($rg_f, PATHINFO_EXTENSION));

	/*
	 * SUBSTRING, not equality. An exact match required the file to reduce to
	 * precisely "standyourground", so anything decorated -- "RG - Stand Your
	 * Ground", "Stand Your Ground (final)", a version number -- silently
	 * matched nothing, which is exactly how this failed the first time.
	 */
	$rg_hit = '';
	foreach ($rg_want as $rg_k => $rg_label) {
		if (strpos($rg_key, $rg_k) !== false) { $rg_hit = $rg_k; break; }
	}
	if ($rg_hit !== '') {
		// Keyed by the WANT key rather than appended, so $rg_want's declaration
		// order decides the display order below instead of glob()'s alphabet.
		$rg_named[$rg_hit] = array('name' => $rg_want[$rg_hit], 'url' => $rg_url);
		continue;
	}

	/*
	 * Anything else in the folder that isn't Crypt Crawl's score. Belt and
	 * braces: if a title were saved under a name nothing above predicts, it
	 * still turns up in the picker rather than leaving an empty control.
	 * Better a track labelled by its filename than no player at all. These sort
	 * after the named ones, which is fine -- anything landing here is unplanned
	 * by definition.
	 */
	if (strpos($rg_key, 'cryptcrawl') === false) {
		$rg_tracks[] = array('name' => $rg_base, 'url' => $rg_url);
	}
}
/*
 * Emitted in $rg_want's order -- see the note on that array. A title that isn't
 * in the folder is simply skipped, so a missing file shifts the rest up rather
 * than leaving a gap or a dead option in the picker. Unplanned discoveries
 * follow the named ones.
 */
$rg_ordered = array();
foreach ($rg_want as $rg_k => $rg_label) {
	if (isset($rg_named[$rg_k])) $rg_ordered[] = $rg_named[$rg_k];
}
$rg_tracks = array_merge($rg_ordered, $rg_tracks);

// The horde wears real member avatars. Public everywhere already (podiums,
// profiles), so this exposes nothing new -- and being overrun by names from
// your own Discord is a story. The player is excluded from their own horde.
$rg_horde = array();
$hr = $conn->query("SELECT username, discord_id, avatar FROM users
                    WHERE discord_id != '' AND avatar != '' AND id != $rg_me
                    ORDER BY RAND() LIMIT 80");
if ($hr) while ($h = $hr->fetch_assoc()) {
	$rg_horde[] = array(
		'name' => $h['username'],
		// Carried so the defeat post can name the staker whose avatar actually
		// broke the wall. Digits only by construction here, and re-filtered
		// server-side before it is ever put in a Discord message -- a mention
		// string built from client input is an injection vector otherwise.
		'did'  => preg_replace('/[^0-9]/', '', (string)$h['discord_id']),
		'img'  => avatar_url($h['discord_id'], $h['avatar']),
	);
}
?>

<?php
/*
 * The theme spans the ROW -- the same width as the main menu header -- rather
 * than the game column inside it. On the game panel it was only as wide as the
 * board (820px) and read as a card floating on the page; across the row it
 * reads as the backdrop the whole page is standing in.
 *
 * Art on a ::before so it can never paint over content, gradient baked into the
 * same value so the wash travels with the image, and everything real layered
 * above it. Same construction Crypt Crawl uses (.cc-theme-bg,
 * cryptcrawl.php:188), just anchored to the wider container.
 */
$rg_theme_img = $rg_theme > 0
	? "linear-gradient(180deg, rgba(7,17,26,.72), rgba(7,17,26,.90)), url('/staking/images/themes/" . $rg_theme . ".jpg')"
	: '';
?>
<div class="row<?php echo $rg_theme_img !== '' ? ' rg-themed' : ''; ?>" id="row1"<?php
	if ($rg_theme_img !== '') echo ' style="--rg-theme-img:' . htmlspecialchars($rg_theme_img) . '"';
?>>
  <!--
    max-width:none is the load-bearing part. Removing this page's own 820px cap
    was not enough: dist/flexbox.css:2388 caps EVERY .col1of3 at 900px
    platform-wide, so the board stayed boxed. That rule is shared by every page
    on the site and must not be edited, so it is overridden inline here and
    nowhere else.

    The navbar carries no max-width of its own, so full width IS the header's
    width -- which is what makes the board and the theme behind it line up.
  -->
  <div class="col1of3" style="margin:0 auto;flex:1 1 100%;max-width:none;">

	<h2 class="rg-intro">Realm Guardians</h2>
	<div class="rg-blurb rg-intro">
		<?php if ($rg_has_realm): ?>
			<?php
			/*
			 * The full roster, not just the ready half. A realm with 100 enlisted
			 * NFTs and seven in the crypt used to read "93 guardians", which looks
			 * like the game losing track of them. The dead are shown, and they
			 * start in the Crypt rather than being omitted.
			 */
			$rg_roster = $rg_army + $rg_crypt;
			// Where they actually are, since they no longer all start in one pile.
			$rg_where = array();
			if ($rg_garrison > 0) $rg_where[] = $rg_garrison . ' on the Tower';
			if ($rg_raiders  > 0) $rg_where[] = $rg_raiders . ' out raiding';
			$rg_ready = max(0, $rg_army - $rg_garrison - $rg_raiders);
			if ($rg_ready > 0)    $rg_where[] = $rg_ready . ' in reserve';
			if ($rg_crypt > 0)    $rg_where[] = $rg_crypt . ' in the Crypt';
			?>
			<span id="rg-blurb-realm">Defending <strong><?php echo htmlspecialchars($rg_realm_name); ?></strong> &mdash;
			<?php echo $rg_roster; ?> guardians<?php
				if (!empty($rg_where)) echo ' (' . implode(', ', $rg_where) . ')';
			?>,
			<?php echo $rg_cache; ?> weapons and <?php echo $rg_acache; ?> armor in the cache,
			<?php echo $rg_total; ?> total location levels.
			Power <?php echo $rg_power; ?> starts you at wave <?php echo $rg_start_wave; ?>.</span>
			<!-- Swapped in by the "start from scratch" toggle. The blurb has to
			     follow the baseline or it describes a realm this run is not using. -->
			<span id="rg-blurb-scratch" hidden>Holding the wall with <strong>conscripts</strong> &mdash;
			no enlisted guardians, every location at level 1, 2 weapons and 1 armor in the
			cache. Starting at wave 1, the same place a player with no realm starts.</span>
		<?php elseif ($rg_me > 0): ?>
			You have no realm, so you hold the wall with conscripts. Build a realm and you
			start further up the same ladder.
		<?php else: ?>
			<!-- Said BEFORE the run, not after it. Discovering at the end of an hour
			     that none of it counted is the worst possible moment to find out. -->
			You are playing as a guest, so you hold the wall with conscripts &mdash; and
			nothing is saved or scored. <a href="index.php">Log in</a> to defend your own
			realm, keep a run across sessions, and play for the monthly board.
		<?php endif; ?>
		<br><em>Nothing here is saved and nothing is spent. Your realm is untouched no matter how this goes.</em>
	</div>

	<div id="rg-game">

		<div class="rg-hud">
			<span>Wave <strong id="rg-wave">0</strong></span>
			<span>Wall <strong id="rg-hp">100</strong></span>
			<span>CARBON <strong id="rg-carbon">0</strong></span>
			<span id="rg-status">Press Begin</span>
			<!-- A run can last an hour and nothing is saved. Being interrupted must
			     not cost that, so the siege can be put down and picked up. -->
			<button type="button" id="rg-pause" title="Pause the siege" aria-pressed="false" hidden>&#9208;&#65039;</button>
			<!-- Withdraw from this siege and go back to the pre-run board, where the
			     baseline can be changed before starting again. Confirmed, because it
			     throws away up to an hour. -->
			<button type="button" id="rg-retreat" title="Sound the retreat and set up a new siege" hidden>&#8635;</button>
			<button type="button" id="rg-sound" title="Mute effects" aria-pressed="true">&#128266;</button>
			<?php if (!empty($rg_tracks)): ?>
				<!-- Music gets its own switch and its own volume: the point of
				     having it here is judging it AGAINST the gunfire, which is
				     impossible if one control kills both. -->
				<button type="button" id="rg-music" title="Mute music" aria-pressed="true">&#127925;</button>
				<select id="rg-track" title="Track">
					<?php foreach ($rg_tracks as $i => $t): ?>
						<option value="<?php echo $i; ?>"><?php echo htmlspecialchars($t['name']); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="range" id="rg-vol" min="0" max="100" value="70" title="Music volume">
			<?php endif; ?>
		</div>

		<!--
			The field reads as a place now, not an abstract track. The Tower
			stands ON the wall at the left, which is where its fire comes from,
			and the Portal sits out in the field where guardians actually step
			through it -- sorties spawn at exactly that mark rather than at an
			arbitrary offset, so "ride out through the Portal" is something you
			watch rather than something the log claims.
		-->
		<!--
			THE FIRST-PERSON VIEW, OFF UNTIL SOMEBODY ASKS FOR IT.

			REQUESTED as an experiment: "first person perspective with a field
			of view. The hoard is coming over the horizon and is spread out.
			The view is from inside the tower above the wall and the portal is
			in the distance where the soldiers deploy out of it... an
			experimental optional view in addition to the current battlefield."

			IT IS A VIEW, NOT A SECOND GAME. The siege is one dimension -- every
			foe and guardian owns a `pos` from 100 (the horizon) down to 0 (the
			wall under your feet) -- and that line is exactly what a corridor
			looks like from one end of it. So this reads the same S.foes and
			S.sortied the field below does and projects them; it decides
			nothing, and turning it off cannot change a run.

			ABOVE the field rather than instead of it, because the flat view is
			the one you can actually read a fight from. This is the window.
		-->
		<!--
			THE CONTROL IS ON THE MACHINE, NOT BESIDE IT.

			REQUESTED: default on, "hidable with an elegant UI that isn't a
			checkbox". A checkbox beside a war machine is a form field; this
			is a button sitting on the armour plate, in the corner of the
			viewport, where a control in a cockpit would be. It is a real
			<button> so it still takes focus and announces itself -- elegant
			is about where it sits and what it looks like, not about giving
			up on being a control.

			And when the view is down, one slim bar brings it back rather
			than a tickbox that has to be found and read.
		-->
		<!--
			ONE CONTROL, ATTACHED TO THE TOP OF THE VIEW.

			It was a close cross in the corner of the viewport plus a
			separate bar to bring it back -- two controls for one state, and
			the cross sat ON the armour where it read as part of the machine
			rather than as part of the page.

			This is one button that never moves: it is the lid of the panel,
			and the arrow says which way it will go. aria-expanded carries the
			same state to anybody who cannot see the arrow.
		-->
		<button type="button" id="rg-fpv-toggle" aria-expanded="true" aria-controls="rg-fpv-wrap">
			<span class="rg-fpv-arrow" aria-hidden="true">&#9650;</span>
			<span class="rg-fpv-word">Tower view</span>
		</button>
		<div id="rg-fpv-wrap">
			<canvas id="rg-fpv" width="960" height="320"
			        aria-label="The siege from the tower"></canvas>
		</div>

		<div id="rg-field">
			<div id="rg-wall"></div>
			<!-- Shields stack and never expire, and the wall glows the same for one
			     as for five -- so the count is the only way to know what is banked. -->
			<span id="rg-wall-shields" hidden></span>
			<img id="rg-tower-icon" src="icons/locations/tower.png" alt="Tower"
			     title="The Tower. Its garrison fires from here." onerror="this.style.display='none'">
			<img id="rg-portal-icon" src="icons/locations/portal.png" alt="Portal"
			     title="The Portal. Striking guardians step through here." onerror="this.style.display='none'">
			<div id="rg-sortie"></div>
			<div id="rg-enemies"></div>
			<!-- Tower fire. Purely decorative, desktop only, and empty on mobile
			     and for anyone who asked for reduced motion. -->
			<div id="rg-tracers"></div>
		</div>

		<div id="rg-locations">
			<div class="rg-loc">
				<div class="rg-loc-name"><img class="rg-icon" src="icons/locations/tower.png" alt="" onerror="this.style.display='none'">Tower <span class="rg-lvl" id="rg-lvl-tower">1</span></div>
				<div class="rg-loc-stat"><strong id="rg-garrison">0</strong>/<span id="rg-garrison-cap">4</span> garrison &middot; <span id="rg-armed">0</span> armed &middot; <span id="rg-armored">0</span> armored</div>
				<button type="button" class="rg-act" data-act="deploy" title="Send every spare guardian from the Barracks to the Tower now, arming and armoring them from the cache">Deploy</button>
				<button type="button" class="rg-act rg-up" data-act="up-tower">Upgrade</button>
			</div>
			<div class="rg-loc">
				<div class="rg-loc-name"><img class="rg-icon" src="icons/locations/barracks.png" alt="" onerror="this.style.display='none'">Barracks <span class="rg-lvl" id="rg-lvl-barracks">1</span></div>
				<div class="rg-loc-stat"><strong id="rg-reserve">0</strong> in reserve</div>
				<div class="rg-bar" title="Time until the Barracks trains the next guardian"><i id="rg-bar-barracks"></i></div>
					<div class="rg-cap" id="rg-cap-barracks">training next guardian</div>
				<button type="button" class="rg-act rg-up" data-act="up-barracks">Upgrade</button>
			</div>
			<div class="rg-loc">
				<div class="rg-loc-name"><img class="rg-icon" src="icons/locations/armory.png" alt="" onerror="this.style.display='none'">Armory <span class="rg-lvl" id="rg-lvl-armory">1</span></div>
				<div class="rg-loc-stat"><strong id="rg-weapons">0</strong> weapons &middot; <span id="rg-armor">0</span> armor</div>
				<div class="rg-bar" title="Time until the Armory forges the next weapon"><i id="rg-bar-armory"></i></div>
					<div class="rg-cap" id="rg-cap-armory">forging next weapon</div>
					<div class="rg-bar" title="Time until the Armory forges the next piece of armor"><i id="rg-bar-forge"></i></div>
					<div class="rg-cap" id="rg-cap-forge">forging next armor</div>
				<button type="button" class="rg-act rg-up" data-act="up-armory">Upgrade</button>
			</div>
			<div class="rg-loc">
				<div class="rg-loc-name"><img class="rg-icon" src="icons/locations/crypt.png" alt="" onerror="this.style.display='none'">Crypt <span class="rg-lvl" id="rg-lvl-crypt">1</span></div>
				<div class="rg-loc-stat"><strong id="rg-dead">0</strong> dead</div>
				<div class="rg-bar" title="Time until the Crypt can perform the rite again"><i id="rg-bar-crypt"></i></div>
					<div class="rg-cap" id="rg-cap-crypt">preparing the rite</div>
				<button type="button" class="rg-act" data-act="raise" title="Empty the Crypt — every guardian in it comes back at once. Free; it only needs time, and a higher Crypt needs less of it. Waiting longer means more of them return in one rite.">Raise</button>
				<button type="button" class="rg-act rg-up" data-act="up-crypt">Upgrade</button>
			</div>
			<div class="rg-loc">
				<div class="rg-loc-name"><img class="rg-icon" src="icons/locations/portal.png" alt="" onerror="this.style.display='none'">Portal <span class="rg-lvl" id="rg-lvl-portal">1</span></div>
				<div class="rg-loc-stat"><strong id="rg-sortied">0</strong> in the field</div>
				<div class="rg-bar" title="Portal cooldown -- Strike is ready when full"><i id="rg-bar-portal"></i></div>
					<div class="rg-cap" id="rg-cap-portal">strike ready when full</div>
				<button type="button" class="rg-act" data-act="sortie" title="Send guardians out through the Portal to meet the horde in the open, before it reaches your wall. They fight with no Tower behind them.">Strike</button>
				<button type="button" class="rg-act rg-up" data-act="up-portal">Upgrade</button>
			</div>
			<div class="rg-loc">
				<div class="rg-loc-name"><img class="rg-icon" src="icons/locations/factory.png" alt="" onerror="this.style.display='none'">Factory <span class="rg-lvl" id="rg-lvl-factory">1</span></div>
				<div class="rg-loc-stat"><strong id="rg-items">0</strong> items</div>
				<div class="rg-bar" title="Time until the Factory builds the next item"><i id="rg-bar-factory"></i></div>
					<div class="rg-cap" id="rg-cap-factory">building next item</div>
				<button type="button" class="rg-act rg-up" data-act="up-factory">Upgrade</button>
			</div>
		</div>

		<!--
			THE FACTORY SHELF.

			Items used to be a QUEUE spent by one "Fortify" button: you got
			whatever the Factory happened to build next, which made the one
			action in the game you could not choose. Playtest: "I find myself
			with the hordes all up on my wall and I'm mashing items hoping for a
			miracle." Hoping is the giveaway -- that is a slot machine, not a
			decision, and everything else in this game is a decision.

			TWO ROWS, and deliberately not one auto-flowing grid. The four
			Volleys are the same item at four strengths, so they read as a set
			and belong on a line of their own; the other three do genuinely
			different things and spread across a line of three. An auto-fit grid
			put four on one row and three on the next by accident of width,
			which looked the same at 720px and fell apart everywhere else.
		-->
		<div id="rg-shelf">
			<div class="rg-shelf-head">Factory items &mdash; <span id="rg-shelf-count">0</span> held</div>
			<?php foreach ($rg_con_rows as $rg_rowname => $rg_rowids): ?>
				<div class="rg-shelf-grid rg-shelf-<?php echo $rg_rowname; ?>">
					<?php foreach ($rg_rowids as $rg_cid): $rg_cu = $rg_con_ui[$rg_cid]; ?>
						<button type="button" class="rg-item" data-act="item-<?php echo intval($rg_cid); ?>" disabled
						        title="<?php echo htmlspecialchars($rg_con_names[$rg_cid] . ' — ' . $rg_cu[1]); ?>">
							<img src="icons/<?php echo strtolower(str_replace(array('%', ' '), array('', '-'), $rg_con_names[$rg_cid])); ?>.png"
							     alt="" onerror="this.style.display='none'">
							<span class="rg-item-name"><?php echo htmlspecialchars($rg_cu[0]); ?>
								<b data-count="<?php echo intval($rg_cid); ?>">(0)</b></span>
							<span class="rg-item-blurb"><?php echo htmlspecialchars($rg_cu[1]); ?></span>
							<?php if ($rg_rowname === 'volleys'): ?>
							<!-- Volleys are the only items with a DURATION, and any of them
							     overwrites whatever is already running -- so all four share
							     one countdown showing when the current boost expires. -->
							<i class="rg-item-boost"></i>
							<?php endif; ?>
						</button>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
		</div>

		<!--
			THE MINE, and the button that starts a run, in ONE panel.

			Begin had a cell of its own for a while. It is pressed twice a run --
			once at the start, once after a loss -- so a whole panel of its own
			was space bought at the wrong price, especially on a phone where
			every row costs a scroll. The Mine is the natural host: it is the
			shortest card, it is the one nothing is decided on mid-siege, and it
			is already the bottom of the board.
		-->
		<div id="rg-mine-row" class="rg-loc">
			<div class="rg-loc-name"><img class="rg-icon" src="icons/locations/mine.png" alt="" onerror="this.style.display='none'">Mine <span class="rg-lvl" id="rg-lvl-mine">1</span></div>
			<div class="rg-mine-body">
				<div class="rg-mine-stats">
					<div class="rg-loc-stat">CARBON &middot; <span id="rg-mine-rate">+0/s</span></div>
					<div class="rg-bar" title="CARBON banked toward the Mine's next level. Full means you can afford it — and it falls back when you spend on another location."><i id="rg-bar-mine"></i></div>
						<div class="rg-cap" id="rg-cap-mine">CARBON to the next Mine level</div>
					<button type="button" class="rg-act rg-up" data-act="up-mine">Upgrade</button>
				</div>
				<div class="rg-mine-start">
					<!-- Only rendered when there is actually a siege to go back to, so
					     the common case is still one unambiguous button. -->
					<?php if ($rg_saved): ?>
					<button type="button" id="rg-resume">Resume &mdash; wave <?php echo intval($rg_saved['wave']); ?></button>
					<?php endif; ?>
					<button type="button" id="rg-begin"><?php echo $rg_saved ? 'Start over' : 'Begin the Siege'; ?></button>
					<?php if ($rg_has_realm): ?>
					<!-- Only shown to someone who HAS a realm to switch off. Without one
					     the game is already the scratch baseline, and a toggle that does
					     nothing is worse than no toggle. -->
					<label id="rg-scratch-wrap" title="Ignore your realm and hold the wall with conscripts: every location at level 1, no enlisted guardians, a level-1 cache. Your realm is untouched either way.">
						<input type="checkbox" id="rg-scratch"> Start from scratch
					</label>
					<?php endif; ?>
				</div>
			</div>
		</div>

		<!--
			WHAT THE PLAYER IS FOR.

			Playtest: "I'm trying to understand what my role is and what the
			strategy is. Otherwise I'm just button mashing the second things
			activate." That is a fair description of a game that never says what
			it wants. The locations run themselves; the player is an allocator,
			and the tension is one finite pool of CARBON against four uses.
			Saying so out loud costs nothing and is the difference between
			mashing and playing.
		-->
		<details id="rg-help">
			<summary>What am I actually deciding?</summary>
			<div>
				<p><strong>The locations run themselves.</strong> The Barracks trains guardians,
				the Armory forges weapons, the Factory builds items, the Mine pays CARBON, and
				the Tower reinforces itself from the Barracks and fires on its own. Every
				progress bar is one of those timers filling. You never have to click to keep
				the wall manned.</p>
				<p><strong>Your job is choosing where the effort goes.</strong> Three of the
				four actions are free &mdash; what they cost is time, bodies, or a thing you
				only have one of:</p>
				<ul>
					<li><strong>Upgrade</strong> (costs CARBON) &mdash; permanently improve a rate
					or a cap for the rest of this run. This is the only thing CARBON buys, and it
					compounds, so an early level is worth several late ones.</li>
					<li><strong>Raise</strong> (free, costs time) &mdash; empties the Crypt:
					<em>every</em> guardian in it comes back at once. The Crypt holds your dead
					indefinitely, so none are ever lost, and a higher Crypt shortens the wait
					between rites. Because one rite returns everyone, raising the instant it is
					ready spends the whole cycle on whoever happens to be dead &mdash; holding on
					returns everyone who falls in the meantime for the same wait. The judgement
					is whether your wall lives long enough to be worth banking.</li>
					<li><strong>Strike</strong> (free, costs guardians and gear) &mdash; kill
					attackers in the open before they reach the wall. Trades bodies for wall
					damage you never take.</li>
					<li><strong>Factory items</strong> (free, but each is spent for good)
					&mdash; the shelf under the board. Which one you pick is the decision;
					see below.</li>
				</ul>
				<p><strong>The strategy:</strong> spend CARBON early, while a level still has a
				whole run to pay you back, and lean on the free actions once waves outpace
				production. Holding CARBON does nothing &mdash; unspent CARBON is a wave you
				didn't survive.</p>

				<p><strong>The seven items, and when they are worth spending.</strong> The
				Factory builds them on its own and holds a limited number, so a shelf full of
				items you are saving is a Factory that has stopped producing.</p>
				<ul>
					<li><strong>Wall Shield</strong> &mdash; the next attacker to reach your wall
					is thrown back and does <em>no</em> damage at all. Stacks, and never expires:
					three of them is three breaches cancelled. <em>The strongest thing you can
					hold when the wall is about to be hit</em>, and worth most against the big
					attackers, who hit for 12 where the rest hit for 5.</li>
					<li><strong>Rush Lines</strong> &mdash; every production line that has room
					finishes at once: a recruit, a weapon, a piece of armor, another item, and
					both cooldowns refilled. A line that is already capped out delivers nothing,
					so the cards that actually produced are the ones that flash. The Mine is the
					exception that always pays: its bar measures the next Mine level rather than
					the next coin, so a rush hands you the CARBON that level costs &mdash; yours
					to spend there or anywhere else. <em>The Portal and the Crypt cannot be
					blocked either</em>, so this always buys an immediate Strike and a ready
					rite. Best used the moment you want guardians out and the cooldown says
					no.</li>
					<li><strong>Volley +100% / +75% / +50% / +25%</strong> &mdash; each patches
					the wall and makes the Tower hit that much harder. Both the patch and the
					duration scale with the magnitude, on the same rule: the number on the tin
					over ten. So +100% is 10 wall and ten seconds; +25% is 2.5 wall and 2.5
					seconds. Two things
					worth knowing: the patch is capped at a full wall, so spending one at 100
					wastes it &mdash; and the Tower fires one shot at one attacker every 0.6s,
					so once your guardians already kill an attacker per shot, hitting harder
					kills no faster. <em>Late in a run these are mostly a wall repair</em>
					&mdash; and because the patch scales too, a +100% is worth four +25%s
					once the extra damage has stopped mattering.</li>
					<li><strong>Free Level</strong> &mdash; one random location gains a level for
					nothing. It never picks a location that is already maxed out, so it is
					never wasted. It is the only item that compounds, and the only one with no effect
					on the fight in front of you. <em>Spend these early</em>, while a level still
					has a whole run to pay you back &mdash; and spend them to clear shelf space
					rather than sitting on them.</li>
				</ul>
			</div>
		</details>

		<div id="rg-log"></div>
	</div>

	<!--
		THE LAST STAND, and it lives OUTSIDE #rg-game on purpose.

		It is a full-screen overlay, and `#rg-game > *` gives every child
		max-width:720px with auto margins to centre the board. That rule applied
		to the overlay itself, and an element's own max-width clamps it even when
		it is position:fixed -- so the "full screen" backdrop was a 720px column
		floating in the middle of the page. Measured before the fix: x=641,
		width=720 in a 2017px viewport.
	-->
	<div id="rg-nuke" hidden role="dialog" aria-modal="true" aria-labelledby="rg-nuke-title">
		<div class="rg-nuke-card">
			<div class="rg-nuke-emoji" aria-hidden="true">&#9762;&#65039;</div>
			<h3 id="rg-nuke-title">Nuke Detonated</h3>
			<p>The wall was breached and your realm has detonated a nuclear bomb,
			sweeping <strong><span id="rg-nuke-count">0</span></strong> from the field.</p>
			<p class="rg-nuke-sub">Your realm is safe for now, but whatever is beyond the
			edge of the blast is still coming.</p>
			<button type="button" id="rg-nuke-ok">Hold the line</button>
		</div>
	</div>

	<!--
		THE SEND-OFF.

		Every realm falls -- that is the design, not a failure state -- so the
		end of a run is the one moment the game gets to say what was achieved
		rather than what went wrong. It led with the Begin button reappearing,
		which reads as "again?" when the honest reading is "you held 37 waves".

		THE WAVE REACHED IS THE HEADLINE, and the waves held is the line under
		it -- the same two numbers the board now ranks and ties on, in the same
		order, so the screen that tells you how you did and the screen that
		ranks you cannot tell different stories. It led with waves held while
		the board ranked on waves held; both moved together.
	-->
	<div id="rg-defeat" hidden role="dialog" aria-modal="true" aria-labelledby="rg-defeat-title">
		<div class="rg-nuke-card">
			<!--
			  THREE WAYS OUT, because neither of the two buttons below is
			  what everybody wants next.

			  REPORTED: "Not everyone is going to want to play again or
			  share. Some may just want to close and review the aftermath
			  of the game they just toiled over for half an hour or more."
			  The modal sits over the final board -- the garrison, the
			  wall, what every location ended at -- and that is the thing
			  a long run is actually about.

			  NOTHING IS LOST BY CLOSING. The run is already recorded by
			  the time this appears, the Begin button has already been
			  relabelled "Hold again" behind it, and the board link is a
			  plain href. So the X, the backdrop and Escape all just put
			  the result away.
			-->
			<button type="button" id="rg-defeat-close" aria-label="Close">&times;</button>
			<div class="rg-nuke-emoji" aria-hidden="true">&#127993;</div>
			<h3 id="rg-defeat-title">The realm has fallen</h3>
			<p class="rg-defeat-hero"><strong id="rg-defeat-wave">1</strong>
				<span>wave reached</span></p>
			<p>You began at wave <strong id="rg-defeat-start">1</strong> and held
			<strong id="rg-defeat-held">0</strong> waves to get there.</p>
			<p class="rg-nuke-sub"><span id="rg-defeat-lost">0</span> guardians lost
			over <span id="rg-defeat-time">0m</span>.
			<span id="rg-defeat-scored"></span></p>
			<!-- Straight to the board this run just went on, not the hub: the
			     question in the player's head at this exact moment is "where did
			     that put me", and one more click to find out is one too many.
			     ?filterby= is read from GET (skulliance.php:848), so a plain
			     link works and needs no form. -->
			<?php if ($rg_me > 0): ?>
			<a class="rg-defeat-board" href="leaderboards.php?filterby=monthly-guardians">See the monthly board</a>
			<?php else: ?>
			<!-- The board is behind the login gate, so sending a guest there would be
			     a door in their face at the worst moment. Point at the door itself. -->
			<a class="rg-defeat-board" href="index.php">Log in to play for the monthly board</a>
			<?php endif; ?>
			<div class="rg-defeat-actions">
				<button type="button" id="rg-defeat-ok">Again</button>
				<!-- SHARE ON X. The href here is a real fallback, not a placeholder:
				     showDefeat() overwrites it with this run's numbers, but if that
				     ever fails the link still goes somewhere useful rather than
				     nowhere. Shown to guests too -- a guest run is not scored, but
				     sharing it is the one thing they can still do that helps, and
				     the target page works logged out.
				     &#120143; is the entity, not a literal glyph, matching how every
				     other icon in this file's markup is written. -->
				<a id="rg-share-x" href="https://skulliance.io/staking/guardiansgame.php"
				   target="_blank" rel="noopener">&#120143; Share</a>
			</div>
		</div>
	</div>

	<!-- Retreat confirmation. Outside #rg-game for the same reason the nuke
	     modal is: the board's centring rule would clamp a full-screen overlay
	     to 720px. -->
	<div id="rg-confirm" hidden role="dialog" aria-modal="true" aria-labelledby="rg-confirm-title">
		<div class="rg-nuke-card">
			<div class="rg-nuke-emoji" aria-hidden="true">&#9888;&#65039;</div>
			<h3 id="rg-confirm-title">Sound the retreat?</h3>
			<p>You withdraw, the siege ends, and nothing is scored. You will be able to
			set up a new one &mdash; from your realm, or from scratch.</p>
			<p class="rg-nuke-sub">The siege is held until you choose.</p>
			<button type="button" id="rg-confirm-yes">Retreat</button>
			<button type="button" id="rg-confirm-no">Keep fighting</button>
		</div>
	</div>

  </div>
</div>

<style>
/* The themed band, on the ROW so it spans the same width as the main menu
   header rather than only the board. Art on a ::before so it can never paint
   over the content, inset slightly so it fills the rounded corners without
   exposing an edge, overflow clipped. Everything real sits above it. */
/* Full screen height whatever the board's height is -- a short run left the art
   as a shallow band with dead page under it. dvh first for mobile, where the
   browser chrome makes vh refer to the tallest state and overshoot. */
#row1.rg-themed {
  position:relative; overflow:hidden; border-radius:14px; padding:18px 0;
  min-height:100vh;
  min-height:100dvh;
  align-content:flex-start;   /* content stays at the top; the art fills down */
}
#row1.rg-themed::before {
  content:''; position:absolute; inset:-3%;
  background-image:var(--rg-theme-img);
  background-size:cover; background-position:center;
  z-index:0;
}
#row1.rg-themed > * { position:relative; z-index:1; }
/* The panels need to stay legible on top of artwork. */
#row1.rg-themed .rg-loc { background:rgba(13,30,48,.93); }
#row1.rg-themed #rg-field { background:rgba(10,25,41,.93); }
/* The intro is small grey text and the themes are busy artwork, so it needs its
   own ground to sit on rather than relying on the wash alone. Only when themed;
   over the flat background it would be a box around nothing. */
/* The HUD, the help panel, the log and the shelf headings need the same ground
   for the same reason: all four are small, low-contrast text -- and in the
   HUD's case small icons -- sitting DIRECTLY on the artwork, while everything
   around them (locations, field, shelf items) already carries a solid card of
   its own. They were the only unreadable things left on a themed board.
   box-sizing, or `max-width:720px` plus padding renders these 28px wider than
   the locations grid they are stacked with and breaks the column edge. */
#row1.rg-themed h2.rg-intro,
#row1.rg-themed .rg-blurb,
#row1.rg-themed .rg-hud,
#row1.rg-themed #rg-help,
#row1.rg-themed #rg-log,
#row1.rg-themed .rg-shelf-head {
  box-sizing:border-box;
  background:rgba(7,17,29,.78);
  border-radius:10px;
  padding:10px 14px;
  backdrop-filter:blur(2px);
}
/* The HUD is a fixed-height strip rather than prose, so it takes a tighter pad;
   a shelf heading is one uppercase word and shrink-wraps to it. */
#row1.rg-themed .rg-hud { padding:6px 12px; }
#row1.rg-themed .rg-shelf-head { display:inline-block; padding:3px 9px; border-radius:7px; }
/* Before the first line is logged there is nothing in here, and the log already
   reserves 3.2em of height -- so without this the board opens with an empty
   panel floating under it. A box around nothing, again. */
#row1.rg-themed #rg-log:empty { background:none; backdrop-filter:none; padding:0; }
/* Block, not inline-block: shrink-wrapping made the title a small left-hugging
   box while everything below it sat in the 720px column. */
#row1.rg-themed h2.rg-intro { margin-bottom:10px; }
#row1.rg-themed .rg-blurb { margin-top:0; }
.rg-blurb { font-size:.82rem; color:rgba(255,255,255,.5); margin:-6px 0 16px; line-height:1.5; }
.rg-blurb strong { color:#00c8a0; }
/* NOWRAP, and a fixed height. The status message changes length constantly
   ("Wave 41 incoming" / "Wave held -- regroup"), and with wrapping enabled that
   pushed the volume slider onto a second row, which shifted the whole board down
   mid-fight. The message now truncates instead of reflowing, and the bar's
   height is reserved so nothing below it can move. */
.rg-hud {
  display:flex; gap:14px; font-size:.78rem; color:rgba(255,255,255,.55);
  margin-bottom:10px; flex-wrap:nowrap; align-items:center;
  min-height:28px; overflow:hidden;
}
.rg-hud strong { color:#00c8a0; font-size:1rem; }
/* Fixed-size items keep their place; only the message flexes and clips. */
.rg-hud > span:not(#rg-status), .rg-hud > button, .rg-hud > select, .rg-hud > input { flex:0 0 auto; }
#rg-status {
  flex:1 1 auto; min-width:0; text-align:right; color:#ffcc44;
  white-space:nowrap; overflow:hidden; text-overflow:ellipsis;
}
#rg-sound, #rg-music, #rg-pause, #rg-retreat { background:none; border:0; font-size:1rem; cursor:pointer; padding:0 2px; line-height:1; }
#rg-pause[hidden], #rg-retreat[hidden] { display:none; }
/* A <select> sizes itself to its WIDEST option, and "Guardians of the Realm" is
   wide. Capped, or it dictates the width of the whole bar. */
#rg-track { background:#0d1e30; color:rgba(255,255,255,.75); border:1px solid rgba(255,255,255,.15);
            border-radius:5px; font-size:.72rem; padding:3px 5px; max-width:130px; }
#rg-vol { width:70px; accent-color:#00c8a0; vertical-align:middle; }
/* On a phone the HUD is already tight; the volume slider is the first thing
   that can go, since the mute button covers the urgent case. */
/* The HUD cannot wrap any more (that was shifting the board), so on a phone it
   must FIT instead. The track picker is the widest item -- a <select> sizes to
   its longest option -- and the volume slider is the least urgent, so both go;
   the mute buttons cover everything that matters. Without this the bar forced
   the page wider than the screen. */
@media (max-width:560px) {
  #rg-vol, #rg-track { display:none; }
  .rg-hud { gap:9px; font-size:.72rem; }
  .rg-hud strong { font-size:.88rem; }
  /*
   * THE STATUS MESSAGE GOES ON A PHONE -- reported live as pushing the board
   * off the side of the screen depending on what it said.
   *
   * font-size:0, NOT display:none, and the difference is load-bearing. This is
   * the flex item that absorbs the bar's slack (`flex:1 1 auto`), so it is also
   * what holds the mute and pause controls against the right edge. Take it out
   * of the layout and the whole control cluster slides left into the middle of
   * the bar -- measured at 390px wide: controls ended at x=293 instead of 390.
   * At font-size:0 it keeps that job while its CONTENT contributes no width at
   * all, which is the actual goal: the bar's width stops depending on the
   * message. Every other item is `flex:0 0 auto`, so this was the only variable
   * left in it.
   *
   * The alternative of pinning `margin-left:auto` to the first button does not
   * work here: pause and retreat are `hidden` until a run starts, so no single
   * button is reliably first, and putting it on two of them splits the free
   * space between the autos and separates the cluster.
   *
   * It still renders for screen readers and JS keeps writing to it, so nothing
   * downstream needs to know.
   *
   * Nothing is actually lost. All four messages are covered elsewhere on the
   * same screen: "Wave N incoming" is the Wave counter two items to the left
   * and the log line written on the same tick; "Wave held -- regroup" is that
   * counter having stopped climbing; "Paused" greys the whole field out; and
   * "The wall is breached" is immediately followed by the defeat modal. It
   * still renders for screen readers and JS keeps writing to it, so nothing
   * downstream has to know it is hidden.
   */
  #rg-status { font-size:0; }
}

/* ---- FIELD SCALE ----------------------------------------------------------
   The field is the one part of the board worth looking AT -- it carries the
   NFT art, the avatars and the gear badges, and at 26px none of that reads.
   Doubled for a browser, and left exactly as it was on a phone, where the
   screen is the constraint rather than the pixels.
   Kept as variables rather than a dozen duplicated rules so the mobile block
   overrides ONE set of numbers instead of re-stating every selector. */
#rg-game { --rg-u:52px; --rg-tough:68px; --rg-badge:24px; --rg-off:-12px;
           --rg-barh:4px; --rg-tower:52px; --rg-portal:60px;
           --rg-tracer-w:24px; --rg-tracer-h:4px; --rg-field-h:160px; }
#rg-field { position:relative; height:var(--rg-field-h); background:#0a1929; border:1px solid rgba(255,255,255,.08); border-radius:8px; overflow:hidden; margin-bottom:12px; }
/* The first-person window. aspect-ratio rather than a fixed height so the
   canvas keeps its shape at every width; the backing store is a constant
   960x320 and the browser scales it, which is also why nothing below has to
   know the element's real size. */
/* WELDED TO THE FIELD BELOW IT.
   REQUESTED: "remove this gap so that the linear view feels like a radar
   on the fps view." It was 4px, which is small and still a seam -- two
   panels with a line of page showing between them. At zero, with the
   edges between them taken off, the flat field stops being a second
   picture and becomes the instrument along the bottom of the first. */
#rg-fpv-wrap { position:relative; margin:0; }
/* ...and only while the view is actually open: shut, the field is on its
   own again and takes its own top edge back. */
#rg-fpv-wrap:not([hidden]) + #rg-field { border-top:0; border-radius:0 0 8px 8px; }
/* SQUARE AT THE TOP, because the toggle sits on it: the two are one
   panel and a rounded corner under a flat bar reads as a seam. */
#rg-fpv { display:block; width:100%; aspect-ratio:3/1; border:1px solid rgba(255,255,255,.08);
  border-top:0; border-bottom:0; border-radius:0; background:#070e18; }
/*
 * THE LID. One control for one state, the full width of the panel it
 * opens, with its bottom edge against the view so the two read as one
 * thing. The arrow is the whole indicator -- it points the way the panel
 * will go.
 */
#rg-fpv-toggle { display:flex; align-items:center; justify-content:center; gap:9px;
  width:100%; margin:0; padding:5px 0; cursor:pointer;
  background:linear-gradient(180deg, rgba(20,34,46,.95), rgba(10,20,30,.95));
  border:1px solid rgba(150,185,210,.2); border-bottom:0; border-radius:7px 7px 0 0;
  color:rgba(190,215,235,.6); font-size:10px; letter-spacing:.16em; text-transform:uppercase;
  transition:color .15s, border-color .15s, background .15s; }
#rg-fpv-toggle:hover { color:#e8eef4; border-color:rgba(150,185,210,.45);
  background:linear-gradient(180deg, rgba(26,44,60,.95), rgba(14,26,38,.95)); }
#rg-fpv-toggle:focus-visible { outline:2px solid rgba(0,200,160,.8); outline-offset:-2px; }
.rg-fpv-arrow { display:inline-block; font-size:9px; line-height:1;
  transition:transform .18s ease; }
/* Closed, the lid is the whole panel: it rounds all four corners, takes
   its bottom border back, and keeps the gap to the field below. */
#rg-fpv-toggle.rg-shut { border-bottom:1px solid rgba(150,185,210,.2);
  border-radius:7px; margin-bottom:4px; }
#rg-wall.rg-fortified { background:linear-gradient(180deg,#ffcc44,#c79a1e) !important; box-shadow:0 0 14px rgba(255,204,68,.8); }
/* ---- THE WALL TAKING A HIT ------------------------------------------------
   Fires only when the wall NET loses health -- a shield refunds the hit in full
   and armor absorbs part of it, and flashing for those would cry wolf for the
   two outcomes that are the system working.
   !important beats .rg-fortified above, which is otherwise !important itself
   and would swallow the flash exactly when a shield is up. */
/* The colour is on the RULE, not in the keyframe: !important inside @keyframes
   is ignored per spec, so declaring it there would have lost to .rg-fortified's
   own !important background -- exactly while a volley was up and damage was
   landing. Same specificity, later in the file, so this wins. */
@keyframes rg-hit {
  0%   { box-shadow:0 0 18px rgba(255,77,77,.95); }
  100% { box-shadow:0 0 0 rgba(255,77,77,0); }
}
#rg-wall.rg-hit { background:#ff4d4d !important; animation:rg-hit .4s ease-out; }
@media (prefers-reduced-motion: reduce) {
  #rg-wall.rg-hit { animation:none; }
}

/* ---- PAST THE PORTAL ------------------------------------------------------
   Nothing stands between them and the wall once they are inside this line, and
   the field said nothing about it -- the only warning was counting dots. The
   whole strip breathes red while any attacker is in there. inset, so it reads
   as the ground being threatened rather than a border being drawn. */
@keyframes rg-breached {
  0%, 100% { box-shadow:inset 0 0 22px rgba(192,57,43,.30); }
  50%      { box-shadow:inset 0 0 42px rgba(192,57,43,.72); }
}
#rg-field.rg-breached { animation:rg-breached 1.1s ease-in-out infinite;
                        border-color:rgba(192,57,43,.55); }
@media (prefers-reduced-motion: reduce) {
  #rg-field.rg-breached { animation:none; box-shadow:inset 0 0 30px rgba(192,57,43,.5); }
}
#rg-wall { position:absolute; left:0; top:0; bottom:0; width:10px; background:linear-gradient(180deg,#00c8a0,#007a61); }
#rg-enemies, #rg-sortie { position:absolute; inset:0; }
/* The Tower sits on the wall; the Portal stands out in the field at PORTAL_X.
   Both are markers, not obstacles -- pointer-events off so they never eat a tap
   meant for a foe, and behind the units so guardians walk in front of them. */
#rg-tower-icon, #rg-portal-icon { position:absolute; pointer-events:none; opacity:.9; z-index:0; }
/* Vertically centred, level with the Portal -- the two are the same kind of
   thing (a place on the field), so they should sit on the same line rather than
   one hugging the floor. */
#rg-tower-icon  { left:14px; top:50%; transform:translateY(-50%); width:var(--rg-tower); height:var(--rg-tower); object-fit:contain; }
#rg-portal-icon { left:25%; top:50%; transform:translate(-50%,-50%); width:var(--rg-portal); height:var(--rg-portal);
                  object-fit:contain; opacity:.55; filter:drop-shadow(0 0 6px rgba(0,200,160,.7)); }
#rg-sortie, #rg-enemies { z-index:1; }
/* ---- Tower fire ----------------------------------------------------------
   A tracer leaves the Tower whenever an attacker crosses the Portal, so the
   garrison visibly does something instead of the wall just losing height.
   Decorative: the layer takes no pointer events, holds nothing the sim reads,
   and is never populated at all on phones (see TRACERS in the script). Animated
   on transform/opacity only -- both composited, so no layout runs per shot. */
#rg-tracers { position:absolute; inset:0; pointer-events:none; z-index:2; }
.rg-tracer { position:absolute; top:50%; margin-top:calc(var(--rg-tracer-h) / -2); width:var(--rg-tracer-w); height:var(--rg-tracer-h); border-radius:1px;
             background:linear-gradient(90deg, rgba(255,214,102,0), #ffd666);
             animation:rg-tracer .26s linear forwards; will-change:transform, opacity; }
@keyframes rg-tracer {
  from { transform:translateX(0);              opacity:1; }
  to   { transform:translateX(var(--rg-dx,0)); opacity:0; }
}
/* The muzzle end, so the shot reads as coming FROM the Tower. */
#rg-tower-icon.rg-firing { filter:drop-shadow(0 0 6px rgba(255,214,102,.95)); }
.rg-foe { position:absolute; top:50%; transform:translateY(-50%); box-sizing:border-box; width:var(--rg-u); height:var(--rg-u); border-radius:50%; background:#c0392b; border:2px solid #c0392b; transition:left .1s linear; }
.rg-foe img { width:100%; height:100%; border-radius:50%; display:block; object-fit:cover; }
.rg-foe.rg-tough { width:var(--rg-tough); height:var(--rg-tough); border-color:#c39bd3; box-shadow:0 0 8px rgba(195,155,211,.6); }
.rg-foe i { position:absolute; left:0; bottom:var(--rg-off); height:var(--rg-barh); background:#ff6b6b; }
/* Sortied guardians sit above the line so they read as yours, not theirs. */
/* Your guardians: their own NFT art, ringed in the platform green so they read
   as yours at a glance against the red horde. */
/* Identical footprint to a foe -- border-box so the border sits INSIDE, or a
   2px border silently makes one 4px bigger than the other.
   THE ART IS THE POINT. These are 26px circles carrying somebody's NFT, and the
   status ring is only worth anything if you can still tell whose face it is
   round. Everything decorative is therefore drawn at the EDGE or OUTSIDE it:
   a 1px border rather than 2px, the kit ring as an outset shadow instead of a
   second inner ring, and the badges pushed off the circle so they clip a
   corner rather than sitting on the face. Four heavy rings on 26px left about
   twenty usable pixels of artwork. */
.rg-unit { position:absolute; top:16%; box-sizing:border-box; width:var(--rg-u); height:var(--rg-u); border-radius:50%; background:#0a1929; border:1px solid rgba(0,200,160,.9); box-shadow:0 0 5px rgba(0,200,160,.45); transition:left .1s linear; }
.rg-unit img { width:100%; height:100%; border-radius:50%; display:block; object-fit:cover; }
.rg-unit.rg-armed { border-color:rgba(255,204,68,.95); box-shadow:0 0 6px rgba(255,204,68,.55); }
/* The weapon they carry, badged clear of the face. */
.rg-unit b { position:absolute; right:var(--rg-off); bottom:var(--rg-off); width:var(--rg-badge); height:var(--rg-badge); background:#07111d; border-radius:50%; display:block; padding:1px; }
/* Armor on the other shoulder, so a guardian can visibly carry both. */
.rg-unit u { position:absolute; left:var(--rg-off); bottom:var(--rg-off); width:var(--rg-badge); height:var(--rg-badge); background:#07111d; border-radius:50%; display:block; padding:1px; }
.rg-unit b img, .rg-unit u img { width:100%; height:100%; object-fit:contain; border-radius:0; }
/* Life bar, mirroring the horde's -- theirs red, yours the platform green, so
   the two lines of bars read as two sides rather than one crowd. */
.rg-unit i { position:absolute; left:0; bottom:var(--rg-off); height:var(--rg-barh); background:#00c8a0; }
/* Armored guardians get a steel halo. Drawn OUTSIDE the circle, so it reads
   as "fully kitted" next to the gold border without stealing another pixel of
   the artwork. */
.rg-unit.rg-prot { box-shadow:0 0 0 1px rgba(190,200,215,.85), 0 0 7px rgba(190,200,215,.45); }
.rg-unit.rg-armed.rg-prot { box-shadow:0 0 0 1px rgba(190,200,215,.85), 0 0 6px rgba(255,204,68,.55); }

/*
 * THREE ACROSS, AND TIGHT. The field wants the full width -- more room to watch
 * the horde come -- but the controls do not: spreading seven panels across a
 * wide monitor turns every decision into a mouse journey. Capped and centred so
 * the six locations stay a compact 3x2 block under a wide field, with the Mine
 * as a full-width row beneath them.
 */
/*
 * ONLY THE FIELD GOES FULL WIDTH. Everything else -- HUD included -- stays a
 * tight centred column. The strip is the one thing that gains from the room,
 * because it is the approach the horde crosses; spreading the controls, HUD,
 * log and help across a wide monitor just turns every decision into a mouse
 * journey.
 */
#rg-game > *, .rg-intro { max-width:720px; margin-left:auto; margin-right:auto; }
/* THE TOWER VIEW GOES WITH IT. Same reason, more so: it is the approach
   the horde crosses, drawn as the approach. Capped at 720 it was a letterbox
   in the middle of the page while the field below it ran the full width. */
#rg-field, #rg-fpv-wrap, #rg-fpv-toggle { max-width:none !important; }

#rg-locations { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:8px; }
.rg-loc { background:#0d1e30; border:1px solid rgba(255,255,255,.1); border-radius:8px; padding:9px 10px; }
.rg-loc.rg-wide { grid-column:1 / -1; }
/*
 * MAXED OUT. A location whose next level would buy nothing.
 *
 * REQUESTED: "clearly mark locations as maxed out when they are maxed out and
 * disable upgrade." MARKED AS WELL AS DISABLED, because a greyed button on its
 * own reads as "you cannot afford this" -- which is the opposite of what is
 * true, and would send a player off to earn CARBON for a purchase that does
 * nothing. The chip says which it is.
 *
 * The chip is a ::after on the name rather than seven more spans in the
 * markup: there is nothing to keep in sync that way, and a card that stops
 * being maxed loses it on the same frame.
 */
.rg-loc.rg-loc-maxed { border-color:rgba(150,185,210,.16); background:#0b1724; }
.rg-loc.rg-loc-maxed .rg-loc-name::after {
  content:'MAXED'; margin-left:auto; font-size:.6rem; letter-spacing:.1em;
  color:rgba(255,255,255,.4); border:1px solid rgba(255,255,255,.18);
  border-radius:3px; padding:1px 5px; }
/* The stat line stays readable -- it is still telling you what you HAVE. Only
   the invitation to spend is dimmed. */
.rg-loc.rg-loc-maxed .rg-act.rg-up-maxed {
  opacity:.45; font-style:italic; cursor:default; }
/* The Mine panel carries Begin. Stats on the left, the start control on the
   right, so the panel is one row deep instead of two stacked blocks -- the
   whole reason Begin lives here rather than in a cell of its own. */
#rg-mine-row .rg-mine-body { display:flex; align-items:center; gap:14px; }
#rg-mine-row .rg-mine-stats { flex:1 1 auto; min-width:0; }
#rg-mine-row .rg-mine-stats .rg-act { margin-bottom:0; }
#rg-mine-row .rg-mine-start { flex:0 0 auto; display:flex; flex-direction:column;
                              align-items:center; gap:3px; }
#rg-mine-row .rg-mine-start #rg-begin { margin:0; }
#rg-mine-row .rg-mine-start #rg-scratch-wrap { margin:0; }
.rg-loc-name { font-size:.72rem; text-transform:uppercase; letter-spacing:.06em; color:rgba(255,255,255,.5); display:flex; align-items:center; gap:6px; }
/* The realm's own location art (icons/locations/<name>.png -- the same files
   realms.php:106 uses, all verified 200). Hidden rather than broken if one is
   ever missing, since assets ship by FTP and a 404 must not leave a torn icon. */
.rg-icon { width:20px; height:20px; object-fit:contain; opacity:.85; flex:0 0 auto; }
.rg-lvl { color:#ffcc44; }
.rg-loc-stat { font-size:.8rem; margin:3px 0 7px; }
.rg-loc-stat strong { color:#fff; font-size:1rem; }
.rg-bar { height:3px; background:rgba(255,255,255,.08); border-radius:2px; overflow:hidden; margin-bottom:7px; }
.rg-bar i { display:block; height:100%; width:0; background:#00c8a0; }
/* A HELD line: full, and going nowhere until something makes room. Amber, not
   green, so "waiting on me" is distinguishable at a glance from "working" --
   a full green bar and a stalled green bar looked identical. */
.rg-bar i.rg-bar-full { background:#ffcc44; }
.rg-act { background:#00c8a0; color:#04121d; font-weight:bold; border:0; border-radius:5px; padding:7px 9px; font-size:.74rem; cursor:pointer; margin:0 3px 3px 0; }
.rg-act.rg-up { background:rgba(255,255,255,.12); color:rgba(255,255,255,.75); }
.rg-act:disabled { opacity:.32; cursor:default; }
/* The Factory button renames itself to whatever item is next, and those names
   are different lengths ("Double Rewards" against "100% Success"). Pinned to
   the widest so the card does not resize under the cursor every time the
   Factory finishes something -- the same reason the HUD readouts are pinned. */
.rg-act[data-act="fortify"] { min-width:118px; text-align:center; }
/* Bar captions. A progress bar with no label is a mystery, and there are five
   of them on this board. */
.rg-cap { font-size:.6rem; color:rgba(255,255,255,.35); margin:-4px 0 6px; letter-spacing:.02em; }
#rg-help { margin-top:14px; font-size:.8rem; color:rgba(255,255,255,.6); }
#rg-help summary { cursor:pointer; color:#00c8a0; font-weight:bold; font-size:.82rem; }
#rg-help div { padding:8px 0 0; line-height:1.6; }
#rg-help ul { margin:6px 0; padding-left:18px; }
#rg-help li { margin-bottom:5px; }
#rg-help strong { color:rgba(255,255,255,.85); }
#rg-log { margin-top:12px; font-size:.78rem; color:rgba(255,255,255,.45); min-height:3.2em; line-height:1.5; }
#rg-log b { color:#ff6b6b; }
/* On the Mine row now rather than in a banner under the log, but CENTRED on
   its own line instead of sitting inline beside Upgrade -- the button that
   starts the game is not one of the Mine's controls and should not read as
   one. Its own block, so it keeps the centre of the wide row whatever the
   Upgrade button next to it is doing. */
#rg-begin { display:block; margin:8px auto 2px; background:#00c8a0; color:#04121d; font-weight:bold; border:0; border-radius:6px; padding:9px 22px; font-size:.84rem; cursor:pointer; }
/* Under Begin and centred with it -- it is a choice ABOUT the run you are
   about to start, so it belongs next to the button that starts it. */
#rg-scratch-wrap { display:block; text-align:center; font-size:.72rem; color:rgba(255,255,255,.5); cursor:pointer; user-select:none; }
/* REQUIRED, not decoration: the id selector above outranks the browser's own
   [hidden] rule, so without this the element stays on screen with hidden set --
   which is the exact bug this pairing exists to fix. Same reason #rg-begin and
   #rg-pause each carry one. */
#rg-scratch-wrap[hidden] { display:none; }
#rg-scratch-wrap input { vertical-align:middle; margin-right:4px; cursor:pointer; }
#rg-scratch-wrap:has(input:disabled) { opacity:.35; cursor:default; }
#rg-begin[hidden] { display:none; }
/* Resume leads when there is a siege to go back to, so it gets the green and
   Begin drops to the quiet treatment -- the common case for someone returning
   to this page is that they meant to carry on, not start again.
   [hidden] guard for the same reason every other one here has it: the id
   selector sets display and outranks the browser's own [hidden]. */
#rg-resume { display:block; margin:8px auto 2px; background:#00c8a0; color:#04121d;
             font-weight:bold; border:0; border-radius:6px; padding:9px 22px;
             font-size:.84rem; cursor:pointer; }
#rg-resume[hidden] { display:none; }
#rg-resume + #rg-begin { background:rgba(255,255,255,.12); color:rgba(255,255,255,.75);
                         padding:6px 14px; font-size:.74rem; }

/* ---- THE FACTORY SHELF ----------------------------------------------------
   Seven buttons, always in the same order, whether or not you hold any. A menu
   that hides its empty slots cannot be learned by position, and being able to
   reach for the right item without reading is the entire point of the change.
   Auto-fit rather than a fixed column count, so it is a comfortable grid on a
   monitor and two columns on a phone without a second breakpoint. */
/* `margin:0 auto 12px`, and the auto is LOAD-BEARING. `#rg-game > *` centres
   every child with margin-left/right:auto, and a `margin` SHORTHAND here resets
   both to 0 -- which pinned the whole shelf to the left edge of the page while
   everything else stayed in the centred column. Verified in the live page:
   shelf left 21px against the locations grid's 641px, both 720px wide. */
#rg-shelf { margin:0 auto 12px; }
#rg-shelf[hidden] { display:none; }
.rg-shelf-head { font-size:.7rem; text-transform:uppercase; letter-spacing:.06em;
                 color:rgba(255,255,255,.45); margin:0 0 6px; }
/* Fixed counts, not auto-fit: the row split is a MEANING (four strengths of one
   item, then three different ones), so it must not depend on the width. */
.rg-shelf-grid { display:grid; gap:6px; }
.rg-shelf-grid + .rg-shelf-grid { margin-top:6px; }
.rg-shelf-volleys { grid-template-columns:repeat(4, 1fr); }
.rg-shelf-rest    { grid-template-columns:repeat(3, 1fr); }
.rg-item { display:grid; grid-template-columns:22px 1fr; grid-template-rows:auto auto;
           gap:1px 8px; align-items:center; text-align:left;
           background:#0d1e30; border:1px solid rgba(255,255,255,.1); border-radius:7px;
           padding:7px 9px; cursor:pointer; color:inherit; font:inherit; }
.rg-item img { grid-row:1 / span 2; width:22px; height:22px; object-fit:contain; }
.rg-item-name { font-size:.76rem; font-weight:bold; color:#fff; line-height:1.2; }
.rg-item-name b { color:#00c8a0; font-weight:bold; }
.rg-item-blurb { font-size:.66rem; color:rgba(255,255,255,.45); line-height:1.25; }
/* Holding one lights it up: at a glance the shelf shows what is available
   without reading a single count. */
.rg-item.rg-item-have { border-color:rgba(0,200,160,.55); background:#0e2637; }
/* Dimmed by COLOUR, not by opacity on the whole button. The shelf sits over the
   realm's theme art, and fading the button faded its background too -- the
   artwork came through the card and the text stopped being readable. It is a
   reference you read before you need it, so an unheld item still has to be
   legible. */
.rg-item:disabled { cursor:default; background:rgba(13,30,48,.85); border-color:rgba(255,255,255,.08); }
.rg-item:disabled .rg-item-name  { color:rgba(255,255,255,.55); }
.rg-item:disabled .rg-item-blurb { color:rgba(255,255,255,.32); }
.rg-item:disabled .rg-item-name b { color:rgba(255,255,255,.45); }
.rg-item:disabled img { opacity:.4; }
/* The volley countdown. Drains along the bottom of all four, because any of
   them overwrites whatever is running -- see paintShelf(). */
.rg-item { position:relative; overflow:hidden; }
.rg-item-boost { position:absolute; left:0; bottom:0; height:3px; width:0;
                 background:#ffcc44; transition:width .1s linear; }
/* Pressing THIS one would replace a stronger boost with a weaker one and reset
   the clock. Marked rather than disabled -- overwriting is sometimes right,
   just never when it is a downgrade. */
.rg-item.rg-item-worse { border-color:rgba(255,204,68,.45); }
.rg-item.rg-item-worse .rg-item-name { color:rgba(255,204,68,.75); }

/* The free level applies ITSELF, so the card that gained it says so -- the log
   named it, but the log keeps three lines and this fires mid-fight. */
@keyframes rg-boon { 0% { box-shadow:0 0 0 0 rgba(255,204,68,.85); }
                     100% { box-shadow:0 0 0 14px rgba(255,204,68,0); } }
.rg-loc.rg-boon { border-color:rgba(255,204,68,.9); animation:rg-boon 1s ease-out 2; }
@media (prefers-reduced-motion: reduce) { .rg-loc.rg-boon { animation:none; } }

/* Shields banked, on the wall itself. They stack and never expire, and the wall
   glows identically for one or five, so the number is the only real signal. */
#rg-wall-shields { position:absolute; left:14px; top:6px; z-index:2; font-size:.7rem;
                   font-weight:bold; color:#04121d; background:#00c8a0;
                   border-radius:9px; padding:1px 7px; pointer-events:none;
                   white-space:nowrap; }
#rg-wall-shields[hidden] { display:none; }

/* ---- THE LAST STAND -------------------------------------------------------
   Fixed rather than absolute: it announces something that just happened to the
   whole board, and on a phone the board is taller than the screen -- anchoring
   it to the page would put the announcement wherever you happened to be
   scrolled. [hidden] guard is REQUIRED, because the rule below sets display and
   an id selector outranks the browser's own [hidden]. */
#rg-nuke, #rg-confirm, #rg-defeat { position:fixed; inset:0; z-index:50; display:flex; align-items:center;
           justify-content:center; padding:20px; background:rgba(4,10,18,.82);
           /* Belt and braces. The markup now sits OUTSIDE #rg-game so the
              board's centring rule cannot reach it, but an element's own
              max-width clamps it even when position:fixed -- which is exactly
              how this shipped as a 720px column in the middle of the page.
              Stated here so a future container rule cannot quietly redo it. */
           max-width:none; margin:0; }
#rg-nuke[hidden], #rg-confirm[hidden], #rg-defeat[hidden] { display:none; }
.rg-nuke-card { max-width:340px; text-align:center; background:#12263a;
                border:1px solid rgba(255,204,68,.55); border-radius:12px;
                padding:20px 22px; box-shadow:0 0 40px rgba(255,204,68,.28); }
.rg-nuke-emoji { font-size:2.6rem; line-height:1; margin-bottom:8px; }
/* text-align is stated on the children, not just inherited from the card: the
   platform stylesheet aligns headings left, which beats inheritance and left
   the title hanging off to one side of a centred card. Measured: card computed
   `center`, the h3 inside it computed `left`. */
.rg-nuke-card h3 { margin:0 0 8px; font-size:1rem; color:#ffcc44; letter-spacing:.04em;
                   text-transform:uppercase; text-align:center; }
.rg-nuke-card p { margin:0 0 8px; font-size:.82rem; color:rgba(255,255,255,.8); line-height:1.5;
                  text-align:center; }
.rg-nuke-card p.rg-nuke-sub { font-size:.74rem; color:rgba(255,255,255,.45); margin-bottom:14px; }
.rg-nuke-card strong { color:#fff; }
#rg-nuke-ok, #rg-confirm-yes, #rg-defeat-ok { background:#ffcc44; color:#1a1200; font-weight:bold; border:0;
              border-radius:6px; padding:9px 20px; font-size:.82rem; cursor:pointer; }
/* Cancel is the quiet one and gets focus, so the safe choice is both the
   default and the less eye-catching -- the loud button should not be the
   one that throws an hour away. */
#rg-confirm-no { background:rgba(255,255,255,.14); color:rgba(255,255,255,.85);
                 border:0; border-radius:6px; padding:9px 16px; font-size:.82rem;
                 cursor:pointer; margin-left:8px; }
#rg-retreat { font-size:1.05rem; }


/* The send-off wears the horde's colour, not the Tower's -- this is their
   moment. The card is otherwise the one every modal here uses. */
#rg-defeat .rg-nuke-card { border-color:rgba(192,57,43,.6); box-shadow:0 0 40px rgba(192,57,43,.3);
                           position:relative; }
#rg-defeat h3 { color:#e8705f; }
/* THE WAY OUT, top right where a dismiss lives. Quiet enough not to
   compete with the number, big enough to hit with a thumb: the glyph is
   small but the box is 40px, which is the part that gets tapped. */
#rg-defeat-close { position:absolute; top:2px; right:2px; width:40px; height:40px;
                   display:flex; align-items:center; justify-content:center;
                   background:transparent; border:0; border-radius:8px; padding:0;
                   color:rgba(255,255,255,.45); font-size:1.5rem; line-height:1;
                   cursor:pointer; }
#rg-defeat-close:hover,
#rg-defeat-close:focus-visible { color:#fff; background:rgba(255,255,255,.08); }
/* The number IS the message, so it gets the room. */
.rg-defeat-hero { margin:2px 0 12px !important; line-height:1; }
.rg-defeat-hero strong { display:block; font-size:2.8rem; color:#fff; letter-spacing:-.02em; }
.rg-defeat-hero span { display:block; font-size:.68rem; text-transform:uppercase;
                       letter-spacing:.18em; color:rgba(255,255,255,.45); margin-top:4px; }
/* Its own line above the button, and quieter than it: leaving the page is the
   secondary action here, playing again is the primary one. */
.rg-defeat-board { display:block; margin:0 0 12px; font-size:.76rem; color:#00c8a0;
                   text-decoration:underline; }
/* Flex with wrap rather than a margin between them: on a narrow phone the two
   drop onto separate lines and stay centred, where inline-block plus
   margin-left would leave the second one hanging off-centre. */
.rg-defeat-actions { display:flex; gap:8px; justify-content:center; flex-wrap:wrap; }
/* Quiet, like #rg-confirm-no: playing again is the primary action and should
   stay the loud one. colour and text-decoration are stated rather than
   inherited because the platform stylesheet styles bare <a> and would
   otherwise underline this and repaint it mid-card. */
#rg-share-x { display:inline-block; background:rgba(255,255,255,.14);
              color:rgba(255,255,255,.85); border-radius:6px; padding:9px 16px;
              font-size:.82rem; text-decoration:none; line-height:1.2; }
#rg-share-x:hover { background:rgba(255,255,255,.22); color:#fff; text-decoration:none; }

/* ---- PAUSED ---------------------------------------------------------------
   Unmistakable at a glance. Someone coming back to their phone after twenty
   minutes needs to see instantly that the game is held and nothing was lost --
   a small icon change in the HUD is not enough to carry that. The field dims
   and the horde stops mid-approach, so the state reads as "held", not "over". */
#rg-game.rg-paused #rg-field { filter:grayscale(.7) brightness(.55); }
#rg-game.rg-paused #rg-field::after {
  content:'PAUSED'; position:absolute; inset:0; display:flex;
  align-items:center; justify-content:center;
  font-size:.9rem; font-weight:bold; letter-spacing:.28em;
  color:rgba(255,255,255,.92); text-shadow:0 2px 6px rgba(0,0,0,.9);
  pointer-events:none; z-index:3;
}
/* Only while held: a steady pulse on the resume control, so the way back into
   the game is the thing that draws the eye. */
#rg-game.rg-paused #rg-pause { animation:rg-pulse 1.4s ease-in-out infinite; }
@keyframes rg-pulse { 0%,100% { opacity:1; } 50% { opacity:.45; } }
@media (prefers-reduced-motion: reduce) {
  #rg-game.rg-paused #rg-pause { animation:none; }
}

/* ---- DOUBLE-TAP ZOOM ------------------------------------------------------
   This game is tapped FAST -- deploy, raise, strike, fortify, upgrade -- and a
   phone reads two quick taps near the same spot as "zoom in", so a decent burst
   of tapping left the board magnified and half off-screen. It is native
   behaviour, but it is not immovable: touch-action switches it off.

   `manipulation` and not `none`: none would also kill scrolling, and this page
   scrolls past the board to the log. manipulation disables double-tap zoom and
   keeps panning AND pinch-zoom, so nobody loses the ability to magnify the
   field deliberately -- it only stops the accidental version.

   NOT user-scalable=no in the viewport meta, which is the other common answer:
   header.php is shared by every page on the platform, so that would disable
   pinch zoom everywhere, and iOS Safari has ignored it since 10 anyway.

   Set on the container: touch-action on an ancestor restricts its descendants,
   so this covers every control inside the board. The controls repeat it because
   they are the elements actually being hammered. */
#rg-game { touch-action:manipulation; }
#rg-game button, #rg-game label, #rg-game input { touch-action:manipulation; }
/* A fast repeat tap on a control can also start a text selection or a callout
   on iOS. Controls only -- the log stays selectable. */
#rg-game button, #rg-scratch-wrap { -webkit-user-select:none; user-select:none; }

/* The lessons Obscura paid for: fits a phone, nothing pinned over the board. */
@media (max-width:760px) { #rg-locations { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media (max-width:560px) {
  /* The shelf sits between the field and the controls, so on a phone its
     one-line descriptions are seven lines pushing the game off the screen. The
     names and counts stay; the descriptions go, because "What am I actually
     deciding?" carries the full explanation and the tooltip carries the short
     one. */
  .rg-item-blurb { display:none; }
  /*
   * FOUR VOLLEYS ON ONE ROW, THREE ON THE OTHER -- the same shape as the
   * desktop shelf, and for the same reason: the row split is a MEANING (four
   * strengths of one item, then three different ones). auto-fit was overriding
   * the fixed counts here, so at a phone's width it fitted three per row and
   * left the fourth volley orphaned on a line of its own, which read as a
   * different kind of item.
   *
   * gap:4px only -- the counts are inherited from the rules above rather than
   * restated, so there is one definition of the split.
   */
  .rg-shelf-grid { gap:4px; }
  /*
   * Stacked instead of side by side, because a quarter of a phone is about
   * 90px and an icon beside a label does not fit in it. The button grows
   * DOWNWARD to hold the same content, which is the trade: taller buttons,
   * but the four stay together and stay comparable at a glance.
   */
  .rg-item { padding:6px 3px; grid-template-columns:1fr; grid-template-rows:auto auto;
             gap:2px; justify-items:center; text-align:center; }
  .rg-item img { grid-row:1; grid-column:1; width:18px; height:18px; }
  .rg-item-name { font-size:.62rem; line-height:1.15; text-align:center; }
  /* The count drops to its own line rather than being squeezed onto the name. */
  .rg-item-name b { display:block; }

  /* The BLURB goes, not the title. Most people reaching this from the nav are
     on a phone, and a page that opens with no heading at all reads as broken;
     the title alone is one compact line. */
  .rg-blurb.rg-intro { display:none; }
  h2.rg-intro { font-size:1.05rem; margin:0 0 8px; }
  /* ---- TIGHT. Seven location cards, a two-row item shelf and a HUD do not
     fit a phone at desktop spacing, and this game is played by REACTING -- a
     control you have to scroll to find is a control you do not use. Everything
     below is space bought back: the gaps between sections, the padding inside
     the cards, the bar captions, and the item descriptions.
     The captions ("training next guardian") go because the bar directly above
     each one already says it, and there are five of them. ---- */
  /* The field goes back to its phone size: one set of numbers, not a
     re-statement of every selector above. */
  #rg-game { --rg-u:26px; --rg-tough:34px; --rg-badge:12px; --rg-off:-6px;
             --rg-barh:2px; --rg-tower:26px; --rg-portal:30px;
             --rg-tracer-w:12px; --rg-tracer-h:2px; --rg-field-h:56px; }
  #rg-field { margin-bottom:6px; }
  #rg-locations { gap:4px; }
  .rg-loc { padding:5px 6px; border-radius:6px; }
  .rg-loc-name { font-size:.62rem; gap:4px; }
  .rg-loc-name .rg-icon { width:12px; height:12px; }
  .rg-loc-stat { font-size:.7rem; margin:2px 0 4px; }
  .rg-loc-stat strong { font-size:.88rem; }
  .rg-cap { display:none; }
  .rg-bar { margin-bottom:4px; }
  .rg-act { padding:6px 7px; font-size:.7rem; margin:0 2px 2px 0; }
  /* No space between sections -- the board reads as one block on a phone. */
  #rg-shelf { margin:6px auto 6px; }
  .rg-shelf-head { font-size:.6rem; margin-bottom:3px; }
  .rg-shelf-grid { gap:3px; }
  .rg-shelf-grid + .rg-shelf-grid { margin-top:3px; }
  #rg-begin { padding:7px 14px; font-size:.76rem; }
  #rg-scratch-wrap { font-size:.62rem; }
  /* Stays side by side on a phone too -- stacking it is the extra row this
     whole arrangement exists to avoid. */
  #rg-mine-row { margin-top:4px; }
  #rg-mine-row .rg-mine-body { gap:8px; }
  #rg-help { font-size:.78rem; margin-top:2px; }
  #rg-log { font-size:.68rem; }
  /* The themed grounds keep their backing but not their desktop padding. The
     HUD matters most: it is nowrap and already has to FIT, so every pixel it
     spends on padding is one its contents do not get. Prefixed with
     `#row1.rg-themed` because that is what the rules above are -- a bare
     `.rg-hud` in here loses to two ids and a class however late it appears. */
  #row1.rg-themed .rg-hud { padding:4px 8px; }
  #row1.rg-themed #rg-help,
  #row1.rg-themed #rg-log { padding:7px 10px; }
  #row1.rg-themed h2.rg-intro { padding:6px 10px; }
  #row1.rg-themed .rg-shelf-head { padding:2px 7px; }
  body::after { content:none !important; display:none !important; }
  #quick-menu { display:none !important; }
  #back-to-top-button { display:none !important; }
  #rg-game { padding-bottom:calc(env(safe-area-inset-bottom, 0px) + 12px); }
  /* Belt and braces: nothing in here may make the page scroll sideways. */
  #rg-game, #rg-locations, #rg-field { max-width:100%; }
  #rg-game { overflow-x:hidden; }
}
</style>

<script>
(function () {
  var game = document.getElementById('rg-game');
  if (!game) return;

  /* The snapshot, handed over from PHP. COPIES -- nothing written back. */
  var SNAPSHOT = {
    levels: <?php echo json_encode($rg_levels); ?>,
    army:   <?php echo intval($rg_army); ?>,
    armed:  <?php echo intval($rg_armed); ?>,
    cache:  <?php echo intval($rg_cache); ?>,
    wlevel: <?php echo intval($rg_wlevel); ?>,
    start:  <?php echo intval($rg_start_wave); ?>,
    acache: <?php echo intval($rg_acache); ?>,
    kitTower:  <?php echo json_encode($rg_kit_tower); ?>,
    kitRaid:   <?php echo json_encode($rg_kit_raid); ?>,
    kitReserve:<?php echo json_encode($rg_kit_reserve); ?>,
    wpool:  <?php echo json_encode($rg_wpool); ?>,
    items:  <?php echo json_encode($rg_items); ?>,
    apool:  <?php echo json_encode($rg_apool); ?>,
    wcat:   <?php echo json_encode($rg_wcat); ?>,
    acat:   <?php echo json_encode($rg_acat); ?>,
    crypt:  <?php echo intval($rg_crypt); ?>,
    garrison:<?php echo intval($rg_garrison); ?>,
    garmed: <?php echo intval($rg_g_armed); ?>,
    garmored:<?php echo intval($rg_g_armored); ?>,
    raiders:<?php echo intval($rg_raiders); ?>,
    ramed:  <?php echo intval($rg_r_armed); ?>,
    rarmored:<?php echo intval($rg_r_armored); ?>,
    alevel: <?php echo intval($rg_alevel); ?>
  };

  /*
   * FROM SCRATCH. The same conscript floor a player with no realm gets, offered
   * to everyone as a toggle -- an established realm is a big head start, and
   * there is no way to feel the early game once you have one.
   *
   * It is a whole baseline rather than a flag, so nothing downstream has to know
   * which mode it is in: REALM points at one object or the other and reset()
   * reads it exactly the same way. The catalogues are shared because they are
   * the platform's reference data, not the player's.
   */
  /*
   * A siege already in progress, handed over from the server. Convenience
   * only: it is never scored, so a tampered snapshot buys nothing but a nicer
   * place to resume from. Null when there is nothing to go back to.
   */
  var SAVED = <?php echo $rg_saved ? $rg_saved['state'] : 'null'; ?>;

  /*
   * Anonymous visitors play the whole game and keep none of it. Every call in
   * post() is skipped rather than fired and rejected -- the endpoint would
   * answer not_logged_in, but a run should not spend a request per ten seconds
   * finding that out.
   */
  var LOGGED_IN = <?php echo $rg_me > 0 ? 'true' : 'false'; ?>;

  var SCRATCH = <?php echo json_encode($rg_scratch); ?>;
  SCRATCH.wcat = SNAPSHOT.wcat;
  SCRATCH.acat = SNAPSHOT.acat;

  var HAS_REALM = <?php echo $rg_has_realm ? 'true' : 'false'; ?>;
  var scratchOn = false;
  // Whichever baseline is live. Reassigned by the toggle; read everywhere else.
  var REALM = SNAPSHOT;
  // CANDIDATES, not the horde. A Discord avatar url 404s whenever someone has
  // changed their picture since we cached the hash, and the fallback turned the
  // field into a wall of identical skulls. Only verified faces get used.
  var CANDIDATES = <?php echo json_encode($rg_horde); ?>;
  var VERIFIED = [], HORDE = [];
  var UNITS = <?php echo json_encode($rg_units); ?>;   // your soldiers, as NFT art
  // The platform's own placeholder, used wherever a face is missing.
  var UNIT_FALLBACK = 'icons/skull.png';

  /* Deterministic core: seeded PRNG, fixed timestep, no Math.random. */
  var SEED = 20260909;
  function mulberry32(a) {
    return function () {
      a |= 0; a = a + 0x6D2B79F5 | 0;
      var t = Math.imul(a ^ a >>> 15, 1 | a);
      t = t + Math.imul(t ^ t >>> 7, 61 | t) ^ t;
      return ((t ^ t >>> 14) >>> 0) / 4294967296;
    };
  }
  var rand = mulberry32(SEED);
  // Where the Portal stands on the field, in percent. The icon is positioned at
  // the same figure in CSS, so guardians step out of it rather than near it.
  /*
   * REALMS' OWN GEAR DROP TABLE, keyed off Armory level.
   *
   * Copied from ajax/get-armory.php:151-163, which is what the Armory modal
   * shows players -- so a drop in here behaves like a drop out there rather
   * than like a number this game invented. Levels 9+ share the top curve.
   *
   * It also gives the Armory upgrade a real payoff: raising it mid-siege shifts
   * the whole distribution up, so later gear is genuinely better rather than
   * merely more frequent.
   */
  var TIER_ODDS = {
    1: {1:55, 2:30, 3:15},
    2: {1:55, 2:30, 3:15},
    3: {1:35, 2:30, 3:20, 4:10, 5:5},
    4: {1:35, 2:30, 3:20, 4:10, 5:5},
    5: {1:15, 2:18, 3:20, 4:18, 5:15, 6:8, 7:5, 8:1},
    6: {1:15, 2:18, 3:20, 4:18, 5:15, 6:8, 7:5, 8:1},
    7: {1:8, 2:10, 3:14, 4:16, 5:18, 6:16, 7:10, 8:5, 9:2, 10:1},
    8: {1:8, 2:10, 3:14, 4:16, 5:18, 6:16, 7:10, 8:5, 9:2, 10:1},
    9: {1:5, 2:8, 3:12, 4:15, 5:20, 6:18, 7:12, 8:6, 9:3, 10:1}
  };
  // Seeded, so a forged item is part of the reproducible run like everything
  // else -- a server replaying the inputs must roll the same gear.
  function rollTier() {
    var lvl = Math.max(1, L('armory'));
    var odds = TIER_ODDS[lvl >= 9 ? 9 : lvl] || {1:100};
    var total = 0, t;
    for (t in odds) total += odds[t];
    var pick = rand() * total, acc = 0;
    for (t in odds) { acc += odds[t]; if (pick <= acc) return parseInt(t, 10); }
    return 1;
  }

  /* ===================================================================
     THE FIRST-PERSON VIEW.

     A PROJECTION OF THE SIEGE, NOT A SECOND SIMULATION. Everything below
     reads S and draws; it writes nothing, decides nothing, and switching
     it off mid-run changes no outcome. The flat field underneath stays
     the thing you read a fight from.

     THE SIEGE IS ALREADY ONE-DIMENSIONAL, which is why this is possible
     at all: every foe and guardian owns a `pos` from 100 down to 0, and
     0 is the wall. Stand at 0 facing up the line and that IS a corridor
     seen from one end -- so `pos` becomes depth and the projection is a
     dozen lines of arithmetic rather than a renderer.

     THE ONE THING THE SIM DOES NOT HAVE IS A SIDEWAYS. The horde arrives
     "spread out" in the request and the line has no width to spread
     across, so the spread is INVENTED here -- derived from the entity's
     own id, so it is the same every frame. A random offset per frame
     would read as every attacker vibrating, which is the obvious way to
     get this wrong and the reason fpvLateral() is a hash and not
     Math.random().
     =================================================================== */
  var FPV_W = 960, FPV_H = 320;
  /* Where the eye sits. The horizon is high because you are up on a wall
     looking down a field, and the ground meets the bottom edge just in
     front of the parapet. */
  var FPV_HORIZON = 0.42;        /* of the canvas height */
  var FPV_GROUND  = 0.92;
  /* How hard distance bites. Larger pushes the far end further away; 9
     puts the horizon at about a tenth of full size, which is enough for a
     foe at 100 to read as a speck and still be visible. */
  var FPV_K = 9;
  var FPV_SPREAD = 0.46;         /* half-width of the lane, at the wall */
  /*
   * THE CADENCES ARE THE FLAT FIELD'S, NOT NEW ONES.
   *
   * REQUESTED: "the cadence of everything should match the other
   * battlefield view." So every number here is read off that view rather
   * than chosen:
   *
   *   .rg-foe  transition: left .1s linear   -> FPV_STEP, and LINEAR, which
   *            is why the interpolation below is not an ease. An
   *            exponential lerp lags behind and never quite arrives, so the
   *            same attacker would sit in two different places in the two
   *            views at the same instant.
   *   .rg-tracer animation: .26s linear      -> FPV_BOLT_MS
   *   @keyframes rg-breached  1.1s ease-in-out infinite -> FPV_BREACH_MS
   *
   * TICK is 100, which is where .1s came from in the first place -- so the
   * step is taken from TICK and the stylesheet is the cross-check.
   */
  var FPV_STEP      = 100;   /* = TICK; one simulation step */
  var FPV_BOLT_MS   = 260;   /* = .rg-tracer */
  var FPV_BREACH_MS = 1100;  /* = @keyframes rg-breached */

  /**
   * Depth 0..1 (0 at the wall, 1 at the horizon) -> how big and where.
   *
   * ONE FUNCTION, so the ground, the portal, the horde and the guardians
   * cannot disagree about where a given depth lands. s is the scale a
   * thing at that depth is drawn at, and everything else follows from it.
   */
  function fpvAt(d) {
    d = d < 0 ? 0 : (d > 1 ? 1 : d);
    var s  = 1 / (1 + d * FPV_K);
    var hy = FPV_HORIZON * FPV_H;
    return { s: s, y: hy + (FPV_GROUND * FPV_H - hy) * s };
  }

  /**
   * A stable sideways offset in -1..1 for an entity id.
   *
   * THE SAME ID MUST ALWAYS ANSWER THE SAME NUMBER. This is called every
   * frame; anything random here is a horde that shakes.
   */
  function fpvLateral(id) {
    var h = (id | 0) * 2654435761 % 2147483647;
    if (h < 0) h += 2147483647;
    return ((h % 2000) / 1000) - 1;
  }

  /** Screen x for an entity at depth d with lateral l. */
  function fpvX(d, l) {
    return FPV_W / 2 + l * FPV_SPREAD * FPV_W * fpvAt(d).s;
  }

  /*
   * Pictures are loaded once and kept. The flat field learned this the
   * hard way -- rebuilding the nodes re-decoded every avatar each tick and
   * read as flashing placeholders -- and a canvas has the same problem
   * with a fresh Image per frame.
   */
  var fpvImgs = {};
  function fpvImg(src) {
    if (!src) return null;
    var im = fpvImgs[src];
    if (im === undefined) {
      im = new Image();
      im.onerror = function () { fpvImgs[src] = null; };
      im.src = src;
      fpvImgs[src] = im;
    }
    return (im && im.complete && im.naturalWidth) ? im : null;
  }

  /**
   * Everything to draw, furthest first.
   *
   * PAINTER'S ORDER IS NOT OPTIONAL: these overlap, and sorted the other
   * way a raider at the horizon is drawn on top of one at the wall.
   */
  /* ---- what the tower feels: hits, shake, and its own fire ---------
   *
   * REQUESTED: "flash red when taking damage and shake when the wall is
   * damaged", and "see the tower fire coming out at the enemies".
   *
   * ALL THREE ARE DRIVEN BY EVENTS THE SIEGE ALREADY HAS, not by the view
   * guessing from state. The wall losing health and the Tower taking a
   * shot are both moments the simulation already knows about -- the flat
   * field draws a tracer from the same call -- so the two views cannot
   * disagree about when something happened.
   *
   * IMPULSES THAT DECAY, not flags that get cleared. A flag has to be
   * turned off by somebody, and whoever forgets leaves the screen red.
   * These are numbers that fall to zero on their own, so the worst case
   * of a missed call is one effect that does not play.
   */
  var fpvFlash = 0;     /* 0..1, red overlay */
  var fpvShake = 0;     /* 0..1, camera offset */
  var fpvBolts = [];    /* tower fire in flight */
  var fpvNuke  = 0;     /* ms LEFT of the last stand's detonation */
  var fpvNukeBang = false;  /* the arrival bang, still owed */

  /**
   * The wall took a hit. `heavy` is a tough attacker, which hurts more and
   * is worth more of a jolt.
   *
   * REDUCED MOTION TAKES THE SHAKE, NOT THE FLASH. A shaking viewport is
   * the thing that makes people ill; a red wash is information, and
   * removing it would leave somebody who asked for less movement with no
   * idea they were being hit. Same split the tracers already make.
   */
  function fpvHit(heavy) {
    fpvFlash = Math.min(1, fpvFlash + (heavy ? 1 : 0.7));
    if (!FPV_REDUCED) fpvShake = Math.min(1, fpvShake + (heavy ? 1 : 0.65));
  }

  /* ---- THE LAST STAND, SEEN FROM THE TOWER -------------------------------
   *
   * REQUESTED: "when a nuke modal goes off and pauses the game, initiate a
   * nuclear explosion on the horizon when the modal is closed and the game
   * resumes."
   *
   * ON RESUME, NOT ON DETONATION. The siege is held while the modal is up,
   * but this view's frames are not -- the canvas keeps animating behind the
   * dialog. Armed at lastStand() the whole blast would play out behind the
   * card the player is still reading, and dismissing it would reveal an
   * empty horizon. So the modal announces it and the field shows it, in
   * that order.
   *
   * IT GETS A CADENCE OF ITS OWN, and it is the only thing in this view
   * that does. Every other rhythm here is read off the flat field's CSS
   * because the same event is drawn in both places and they must not
   * disagree -- but the flat field has no horizon to put a mushroom cloud
   * on, so there is nothing to match. What it must NOT match is a hit:
   * 260ms of anything reads as a big tracer, and this is the moment the
   * wall fell.
   */
  var FPV_NUKE_MS    = 2900;   /* eleven tracers long, because it is not one */
  var FPV_NUKE_FLASH = 0.07;   /* of that: the light, and only the light */
  var FPV_NUKE_WAVE  = 0.10;   /* ...then the crack of it reaches the tower */
  var FPV_NUKE_HIT   = 0.62;   /* ...and then the front itself does */

  /**
   * The whole detonation as a function of how far through it is, 0..1.
   *
   * ONE PURE FUNCTION, so the shape of the blast can be driven and checked
   * without a canvas -- the same reason fpvAt() and fpvRay() are pure. The
   * draw below reads these numbers and does nothing else with the clock.
   *
   * THREE ARRIVALS, IN THE ORDER THEY TRAVEL. Light, then sound, then the
   * blast front itself -- and each one is slower than the last, which is
   * the whole of why this reads as happening FAR AWAY rather than in the
   * player's face:
   *
   *   u 0            the sky goes white, and nothing has reached you
   *   u FPV_NUKE_WAVE  the crack arrives: a jolt, and the flash is over
   *   u ..             the front rolls up the field, in plain sight
   *   u FPV_NUKE_HIT   it reaches the wall and hits HARDER than the crack
   *
   * REPORTED: "I don't see a wave after the explosion that goes across the
   * field then shakes the tower one more time." The front was there and
   * was faded out as it travelled, so it was dimmest at the one moment it
   * mattered -- arriving -- and there was a single shake envelope with no
   * second impact in it. It now holds full strength the whole way in and
   * the arrival is its own blow.
   *
   * EVERY BRIGHTNESS IS ZERO AT u = 1 -- flash, fire, glow, cloud, ringA
   * and shake all land on nothing. Something still lit when its clock runs
   * out is a fireball painted on the horizon for the rest of the siege,
   * and nothing would ever come along to clear it. The other three say
   * WHERE things are rather than how bright, and are free to end wherever
   * they have got to.
   */
  function fpvNukeAt(u) {
    u = u < 0 ? 0 : (u > 1 ? 1 : u);
    var fade = 1 - u;                       /* nothing outlives the clock */

    /* The flash: everything, instantly, then gone. */
    var fl = u >= FPV_NUKE_FLASH ? 0 : (1 - u / FPV_NUKE_FLASH);

    /* The fireball: up in a tenth of it, swallowed by its own cloud. */
    var fire = u < 0.10 ? u / 0.10 : Math.max(0, 1 - (u - 0.10) / 0.55);

    /* The column climbs and the head spreads, and NEITHER EVER COMES BACK
       DOWN -- a cloud that sinks again is a cloud on a sine wave. These
       two are geometry, not light; `cloud` is what fades them out. */
    var rise = 1 - (1 - u) * (1 - u);
    var cap  = u <= 0.18 ? 0 : (u - 0.18) / 0.82;

    /* THE FRONT, running at you along the ground: 1 at the horizon, 0
       underfoot. It is GONE AT THE MOMENT IT ARRIVES rather than before
       -- it does not fade out in the middle distance, it passes over you.
       Faded as it travelled, it was faintest exactly where it was closest
       and biggest, which is the one place it had to be seen. */
    var ring  = u >= FPV_NUKE_HIT ? 0 : 1 - u / FPV_NUKE_HIT;
    var ringA = (u < 0.02 || u >= FPV_NUKE_HIT) ? 0
              : Math.min(1, (u - 0.02) / 0.05);

    /* THE CRACK, then THE BLOW. Two impulses, not one envelope: the sound
       gets to you long before the air does, and what finally arrives is
       the harder of the two because it is the thing that actually reaches
       the wall. One envelope over the whole run is a rumble that starts
       loud and tails off, which is a different event entirely. */
    var crack = u <= FPV_NUKE_WAVE ? 0
              : Math.min(1, (u - FPV_NUKE_WAVE) / 0.03)
                * Math.max(0, 1 - (u - FPV_NUKE_WAVE) / 0.26);
    var blow  = u <= FPV_NUKE_HIT ? 0
              : Math.min(1, (u - FPV_NUKE_HIT) / 0.02)
                * Math.max(0, 1 - (u - FPV_NUKE_HIT) / (1 - FPV_NUKE_HIT));

    /* AND THE DUST GOES OVER THE PARAPET as it passes. Short: it is the
       front crossing the wall, not weather. */
    var hit = u <= FPV_NUKE_HIT ? 0
            : Math.max(0, 1 - (u - FPV_NUKE_HIT) / 0.26);

    return { flash: fl * fl, fire: fire, rise: rise, cap: cap * cap,
             cloud: Math.min(1, u / 0.12) * fade,
             ring: ring, ringA: ringA, glow: Math.min(1, u / 0.04) * fade,
             hit: hit * hit, shake: Math.max(crack * 0.5, blow) };
  }

  /**
   * The Tower fired at something at `posPct`.
   *
   * THE BOLT LEAVES FROM UNDER THE EYE because that is where you are: the
   * Tower stands on the wall and you are in it, so its fire starts at the
   * parapet in front of you and goes out, getting smaller. In the flat
   * field the same shot is drawn left to right.
   */
  /*
   * THE BARREL. Where the Tower is actually pointing, in the same -1..1
   * lane units everything else uses.
   *
   * REQUESTED: "the tower has a barrel, so I guess we should see it
   * rotating back and forth for the various shots."
   *
   * SHOTS LEAVE FROM WHERE IT IS POINTING, NOT FROM WHERE IT WANTS TO BE.
   * The barrel eases toward the crowd and fpvFire() reads its CURRENT
   * angle -- so a shot taken mid-swing goes where the barrel was, and the
   * traverse is something you watch rather than something that happens
   * between frames. Snapping it to the aim on every shot would make the
   * rotation decorative and the two would disagree on screen.
   */
  var fpvBarrel = 0;        /* current lateral, -1..1 */
  var fpvBarrelD = 0.55;    /* current aim depth, 0..1 -- the other half of the angle */
  /*
   * THE BARREL IS A FIXED LENGTH IN THE WORLD, AT A FIXED HEIGHT.
   *
   * REPORTED: "the turret barrel still looks like it's angling upward
   * compared to the land horizon." Measured, and it was: the muzzle
   * climbed 47% of the way to the horizon aiming near and 72% aiming far.
   * That is a mortar, not a gun.
   *
   * TWO CAUSES, BOTH FROM PINNING THE MUZZLE TO THE GROUND PLANE at a
   * depth that scaled with the aim:
   *
   *   THE GROUND RISES TOWARD THE HORIZON, so a muzzle sitting on it rose
   *   with it. A real barrel sits at the height of the gun and stays
   *   there; it does not follow the dirt away from you.
   *
   *   AND THE DEPTH SCALED WITH THE AIM. A fraction of the distance to
   *   the target means the barrel grows as the target recedes, into
   *   exactly the region where perspective is steepest.
   *
   * So the muzzle is now at a FIXED depth -- the barrel is the same
   * length whatever it is aiming at -- and at a height that only
   * ELEVATES slightly as the aim reaches out, which is what a gun
   * actually does. The lateral is scaled by the same fixed depth over the
   * aim depth, so a distant target to one side is a shallow angle and a
   * close one is a wide swing, which is also what a gun actually does.
   */
  /* The muzzle's depth. Longer than a stub: sitting in a turret you see a
     good length of your own gun, and the barrel needs enough screen to
     taper across or the strong taper just makes a cone. */
  var FPV_BARREL_D = 0.12;
  /*
   * YOU ARE SITTING IN THE TURRET, LOOKING DOWN THE BARREL.
   *
   * REQUESTED, after two wrong readings of it: "the tower has a mounted
   * turret that the player sits inside and controls/rotates from within.
   * Imagine a player sitting inside of the turret... The player needs to
   * see the barrel as if it's in their line of sight and they're
   * controlling it from inside the base of the turret."
   *
   * SO IT IS CENTRED, AND IT IS FORESHORTENED. Both earlier attempts put
   * the barrel somewhere the eye is not: a pintle gun rising out of the
   * bottom middle (you standing beside it) and then a weapon slung in
   * from the lower right (you carrying it). This is neither -- the barrel
   * IS the line of sight, so it runs away from you down the middle of the
   * view.
   *
   * THE TAPER IS THE WHOLE EFFECT. Looking along a barrel, what tells you
   * it recedes is not its angle -- it has almost none -- it is that the
   * near end fills the bottom of the frame and the far end is a small
   * mouth. The first centred version tapered about three to one and read
   * as a pole; this is nearer ten to one.
   */
  var FPV_GUN_X = 0.50;      /* of the width -- dead centre: it is your eyeline */
  var FPV_GUN_Y = 1.05;      /* of the height -- the breech, just below the frame */
  var FPV_BREECH_W = 96;     /* half-width where it meets you */
  /*
   * HOW FAR THE WORLD SLIDES WHEN THE TURRET TURNS.
   *
   * REQUESTED: "instead of the barrel wiggling around to shoot at
   * different angles, could the whole viewport and turret move as if the
   * top of the entire tower swivels? The barrel would stay in place but
   * the view of the field would shift."
   *
   * That is what actually happens, and it is the better picture: you are
   * bolted inside the thing that rotates, so the gun is the ONE thing
   * that never moves in your view and everything else swings past it.
   *
   * A YAW IS A PAN, and the pan is exactly as far as the thing being
   * aimed at has to move to reach the middle of the slot.
   *
   * REPORTED: "the turret fire doesn't seem to connect very often with
   * the enemies on the field. It rotates and fires off in empty parts of
   * the field... it feels like wasted ammunition and that their volley is
   * not dealing the extra damage they paid for."
   *
   * IT WAS, AND THE REASON IS WORTH KEEPING. The pan used to be a flat
   * `lateral x 0.17 x width`, on the reasoning that a camera yaw shifts
   * every point by the same number of pixels whatever its distance. That
   * is true of a yaw -- but the shift is f x tan(angle), and the number
   * being fed in was NOT an angle. `fpvBarrel` is a position across the
   * lane in -1..1, and the angle to a point at a given lane position
   * depends entirely on how far away it is.
   *
   * So the pan was right at exactly one depth and wrong everywhere else.
   * Measured: it lined up at depth 0.19 -- right on top of the wall --
   * and the error grew with distance to 119px at the horizon, which is a
   * quarter of the half-width of the view. The fight happens out in the
   * field, so nearly every shot was drawn missing.
   *
   * The fix is to stop deriving the pan and just ASK WHERE THE TARGET IS.
   * fpvX() is the one function that places everything out there; the pan
   * is whatever it takes to bring its answer to the middle. That cannot
   * disagree with where the horde is drawn, because it is the same call.
   */
  function fpvPan(lat, d) { return -(fpvX(d, lat) - FPV_W / 2); }
  /* The world is drawn wider than the view by at least the widest pan,
     or turning exposes the edge of the sky and the end of the parapet.
     The widest pan is a target at full lateral right on the wall, which
     is fpvX(0, 1) -- so the bleed is read from the same numbers rather
     than from a constant somebody has to remember to raise. */
  var FPV_BLEED = FPV_SPREAD * FPV_W + 60;
  /* How far below the eye the muzzle sits, as a multiple of the ground's
     own drop. Over 1 because the weapon is held below the line of sight,
     which is what keeps it out of the middle of the view. */
  var FPV_GUN_DROP = 1.18;
  /* How much of that it gives back as the aim reaches out: the elevation.
     Small, deliberately. It was 0.30 and the barrel still climbed 56% of
     the way to the horizon aiming far, which is the complaint this is
     answering -- a gun elevates a little, it does not rear up. */
  var FPV_GUN_ELEV = 0.20;
  /*
   * THE TURRET HAS MASS. It does not step, it accelerates and settles.
   *
   * REPORTED: "the panning needs to be smoother. It's too jerky." It was,
   * and the cause was not the frame rate -- it was that the TARGET is a
   * STAIRCASE. fpvAimPoint() reads S.foes, which only changes on a
   * simulation tick, so the bearing it wants jumps ten times a second;
   * and the old traverse walked toward it at a constant rate and then
   * STOPPED DEAD on arrival. Start, stop, start, stop, at 10Hz -- every
   * individual step smooth and the whole thing juddering.
   *
   * A CRITICALLY DAMPED SPRING answers both halves at once. It is a
   * low-pass on the target, so the staircase comes out as one continuous
   * curve; it accelerates away and decelerates in, so there is no dead
   * stop; and critically damped means it never overshoots and never
   * oscillates, which a heavy turret should not. Frequency is the only
   * feel knob: lower is heavier.
   */
  /*
   * THE MACHINE LIGHTS UP WITH WHAT THE PLAYER SPENT.
   *
   * REQUESTED: "the barrel should glow when a volley is active and the
   * amount of glow should mirror the power of the volley. The glow colour
   * should be the same colour as the volley bar. Also the viewport should
   * glow to mirror the wall reinforcement."
   *
   * ONE AMBER, AND IT IS NOT A NEW ONE. #ffcc44 is already the volley
   * countdown bar (.rg-item-boost) and already the fortified wall
   * (#rg-wall.rg-fortified) -- the same colour means the same thing in
   * all three places, and picking a fresh one here would have made the
   * tower view disagree with the shelf a player pressed the button on.
   */
  var FPV_AMBER = '#ffcc44';

  /** How hard the guns are hitting right now: 0, or the volley's own power. */
  function fpvBoost() {
    return (S && S.boostFor > 0) ? Math.max(0, Math.min(1, S.boost || 0)) : 0;
  }

  /**
   * How reinforced the wall is: 0..1.
   *
   * THE SAME CONDITION THE FLAT FIELD USES for .rg-fortified -- a live
   * volley or a shield banked -- so the wall and the viewport cannot
   * disagree about whether the wall is braced. Shields stack and never
   * expire, so they are the stronger signal and three of them reads as
   * full.
   */
  function fpvFortify() {
    if (!S) return 0;
    var sh = Math.min(1, Math.max(0, (S.shield || 0) / 3));
    return Math.max(sh, fpvBoost());
  }

  var FPV_YAW_HZ   = 0.75;  /* the bearing: heavy, a tower is a big thing */
  var FPV_PITCH_HZ = 1.10;  /* elevation moves a smaller mass, so a bit quicker */
  var fpvYaw   = { x: 0,    v: 0, hz: 0.75 };
  var fpvPitch = { x: 0.55, v: 0, hz: 1.10 };

  /**
   * One step of a critically damped spring, in place.
   *
   * SEMI-IMPLICIT -- velocity first, then position -- because the plain
   * explicit form goes unstable when a frame is long, and a frame IS long
   * whenever the tab has been in the background. dt is clamped for the
   * same reason: coming back to a tab must not fling the turret.
   */
  function fpvSpring(st, target, ms, lo, hi) {
    var dt = Math.max(0.001, Math.min(0.05, (ms || 16) / 1000));
    var w  = 2 * Math.PI * st.hz;
    st.v += (-(w * w) * (st.x - target) - 2 * w * st.v) * dt;
    st.x += st.v * dt;
    if (st.x < lo) { st.x = lo; st.v = 0; }
    if (st.x > hi) { st.x = hi; st.v = 0; }
    return st.x;
  }

  /*
   * THE ROUND DOES NOT STOP AT WHAT IT HIT.
   *
   * REQUESTED: "it would be more realistic if the turret rails shot all
   * the way into the horizon instead of trying to stop before the
   * enemies. The rails will go right through the enemies and that is
   * fine. The bullets are powerful enough to rip through them and keep
   * going."
   *
   * So the bolt carries NOTHING about its target. It had a depth, and the
   * only thing that depth ever did was end the streak early -- the start
   * was already the muzzle for every shot, at the barrel's own depth. A
   * rail that stops where the thing it killed was standing is a rail
   * being polite about it.
   *
   * Which leaves the bolt with nothing but its own age, and that is the
   * point: every shot out of this gun is the same shot.
   */
  function fpvFire() {
    if (fpvBolts.length >= 12) return;   /* a heavy wave is a burst, not one each */
    fpvBolts.push({ t: 0 });
  }

  /**
   * Where the horde actually is, across the lane: the mean of the sideways
   * offsets of everything still on the field, in -1..1.
   *
   * REQUESTED: "the tower shots should go out in different directions
   * depending on the majority of the hoard on the field."
   *
   * THE MEAN, NOT THE NEAREST. Aiming at one attacker makes the Tower look
   * like it is duelling; the mean swings toward whichever side the mass of
   * them is on, which is what "the majority" means and what reads as the
   * Tower answering a push.
   *
   * WEIGHTED BY NEARNESS, because a wall is defended against what is about
   * to reach it. Something at the horizon counts for a fraction of
   * something at the gate, so the aim follows the threat rather than the
   * headcount.
   *
   * Empty field answers 0 -- straight down the middle, which is where a
   * Tower with nothing to shoot at should be pointing.
   */
  function fpvAimLat(foes) { return fpvAimPoint(foes).lat; }

  /**
   * The point in the world the Tower is pointing AT -- lateral and depth.
   *
   * DEPTH MATTERS AS MUCH AS SIDEWAYS, and leaving it out is what made the
   * barrel swing like a clock hand. A turret seen from behind does not
   * rotate in the picture plane; it FORESHORTENS. Aimed up the middle it
   * is short and steep because it points away from you, and aimed off to
   * one side it lies across the screen. That only falls out if the barrel
   * is a line in the world from the mount to a point with a DEPTH, which
   * is what this returns.
   *
   * Nothing on the field points it out at mid-range rather than at your
   * own feet, which is where depth 0 would put it.
   */
  function fpvAimPoint(foes) {
    var sl = 0, sd = 0, wt = 0;
    for (var i = 0; i < foes.length; i++) {
      var p = foes[i].pos;
      if (p > 100 || p < 0) continue;
      var w = 1 - (p / 100) * 0.85;          /* 1 at the wall, .15 at the horizon */
      sl += fpvLateral(foes[i].id) * w;
      sd += (p / 100) * w;
      wt += w;
    }
    return wt > 0 ? { lat: sl / wt, d: sd / wt } : { lat: 0, d: 0.55 };
  }

  /**
   * Where the barrel's mouth is. A fixed-length stub, elevating with the
   * aim rather than riding the ground up toward the horizon.
   */
  function fpvMuzzle() {
    var hy = FPV_HORIZON * FPV_H, drop = FPV_GROUND * FPV_H - hy;
    var s  = fpvAt(FPV_BARREL_D).s;
    /*
     * DEAD CENTRE, ALWAYS. The turret is what turns, and you are inside
     * it -- so the gun is the one thing in this picture that never moves
     * relative to you, and the field swings past it instead. The barrel
     * used to carry the aim sideways, which is what a gun does when the
     * frame is fixed; it is not what a gunner sees.
     */
    return {
      x: FPV_W / 2,
      y: hy + drop * s * (FPV_GUN_DROP - FPV_GUN_ELEV * fpvBarrelD),
      s: s, d: FPV_BARREL_D
    };
  }
  /** Where a bolt starts: the same depth the muzzle sits at. */

  /**
   * Wave, wall and CARBON, drawn into the view.
   *
   * REQUESTED: "since the stats like wave, wall, and carbon are up top,
   * the fps view pushes everything else down... we need to incorporate
   * those stats in the fps view so they can be seen with that view
   * activated without having to scroll up."
   *
   * IT IS A COPY, NOT A MOVE. The flat HUD stays exactly where it is --
   * it is the only one there is when this view is off, and the two read
   * from the same S on the same frame so they cannot disagree.
   *
   * IN THE SKY, which is the one part of this picture with nothing in it:
   * the horizon sits at 0.42 and the furthest attacker draws just below
   * it, so the top strip is free at every stage of a wave. Nothing here
   * can cover something you need to see.
   *
   * THE WALL GETS A BAR as well as a number, because the question being
   * asked is "where the wall stands" -- and a bar answers that at a
   * glance in a way three digits do not.
   */
  function fpvHud(g) {
    /*
     * ONE ROW, ON THE PLATE.
     *
     * REQUESTED: "the fps stats should fall within the lip of the tower
     * viewport." So this is instrumentation on the armour above the
     * slot, not a label floating over the field -- and the top lip is
     * sized to hold it rather than the other way round. The stacked
     * version needed 58px and would have hung into the view.
     */
    /*
     * ALONG THE BOTTOM LIP. It sat on the top plate first; the owner's
     * call, and the better side -- instruments belong under the slot, and
     * the top of the view is where the horizon and the far end of the
     * field are.
     *
     * The baseline is measured from the BOTTOM of the canvas, so it stays
     * in the lip if the lip moves.
     */
    var pad = 22, base = FPV_H - 13;   /* text baseline, up from the floor */
    g.textBaseline = 'alphabetic';

    function pair(label, value, x, align) {
      g.textAlign = align;
      g.font = '600 10px Arial, sans-serif';
      g.fillStyle = 'rgba(255,255,255,.45)';
      var lw = g.measureText(label).width;
      g.font = '700 19px Arial, sans-serif';
      var vw = g.measureText(value).width;
      var lx = align === 'right' ? x - vw - 7 : x;
      var vx = align === 'right' ? x : x + lw + 7;
      g.font = '600 10px Arial, sans-serif';
      g.textAlign = 'left';
      g.fillStyle = 'rgba(255,255,255,.45)';
      g.fillText(label, align === 'right' ? lx - lw : lx, base);
      g.font = '700 19px Arial, sans-serif';
      g.fillStyle = '#e8eef4';
      g.textAlign = align === 'right' ? 'right' : 'left';
      g.fillText(value, vx, base);
    }

    pair('WAVE', String(S.wave || 0), pad, 'left');
    pair('CARBON', String(S.carbon || 0), FPV_W - pad, 'right');

    /* THE WALL, in the middle where the eye already is: label, bar and
       figure on the same line. The bar is the part that answers "how
       close is it to falling" at a glance. */
    var hp = Math.max(0, Math.round(S.hp || 0));
    var max = S.maxhp || 100;
    var frac = Math.max(0, Math.min(1, hp / max));
    var bw = 170, bh = 8, by = base - 13;
    var txt = hp + ' / ' + Math.round(max);
    g.font = '700 15px Arial, sans-serif';
    var tw = g.measureText(txt).width;
    g.font = '600 10px Arial, sans-serif';
    var lw2 = g.measureText('WALL').width;
    var total = lw2 + 8 + bw + 8 + tw;
    var sx = (FPV_W - total) / 2;

    g.textAlign = 'left';
    g.fillStyle = 'rgba(255,255,255,.45)';
    g.fillText('WALL', sx, base);

    var bx = sx + lw2 + 8;
    g.fillStyle = 'rgba(0,0,0,.45)';
    g.fillRect(bx, by, bw, bh);
    /* The same thresholds the foe bars and the breach glow already use, so
       "the wall is in trouble" looks the same wherever it is shown. */
    g.fillStyle = frac > 0.5 ? '#00c8a0' : (frac > 0.25 ? '#ffc800' : '#c0392b');
    g.fillRect(bx, by, bw * frac, bh);
    g.strokeStyle = 'rgba(255,255,255,.18)';
    g.lineWidth = 1;
    g.strokeRect(bx + 0.5, by + 0.5, bw - 1, bh - 1);

    g.font = '700 15px Arial, sans-serif';
    g.fillStyle = '#e8eef4';
    g.fillText(txt, bx + bw + 8, base);

    g.textAlign = 'left';
  }

  /**
   * A straight line in the WORLD from the gun to a target, projected.
   *
   * The gun sits at lateral 0, depth 0 -- directly under you -- so a shot
   * at (lat, d) passes through (u*lat, u*d). Projecting each of those
   * points is what makes a bolt leave the muzzle and fan outward along the
   * barrel instead of running up the lane at a fixed offset, which is what
   * it did before and is why the fire never matched where the gun pointed.
   */
  function fpvRay(lat, d, u) {
    var dd = d * u;
    return { x: fpvX(dd, lat * u), y: fpvAt(dd).y, s: fpvAt(dd).s, d: dd };
  }

  var FPV_REDUCED = !!(window.matchMedia
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

  function fpvScene(foes, sortied) {
    var out = [], i;
    for (i = 0; i < foes.length; i++) {
      if (foes[i].pos > 100) continue;         /* not on the field yet */
      out.push({ d: Math.max(0, foes[i].pos) / 100, id: foes[i].id, foe: true,
                 hp: foes[i].hp, max: foes[i].max, tough: !!foes[i].tough });
    }
    for (i = 0; i < sortied.length; i++) {
      out.push({ d: Math.max(0, sortied[i].pos) / 100, id: 100000 + (sortied[i].slot | 0),
                 foe: false, hp: sortied[i].hp, max: sortied[i].max || sortied[i].hp,
                 slot: sortied[i].slot });
    }
    out.sort(function (a, b) { return b.d - a.d; });
    return out;
  }

  var PORTAL_X = 25;
  var TICK = 100;

  /*
   * THE PACE. One number, and everything measured in TICKS goes through it.
   *
   * REPORTED, after the waves were shortened: "the dead time is what allowed a
   * player to recover from the wave that just happened. With the shorter time
   * frame, realms are getting bludgeoned with no chance to restock their
   * management. I just played a round with a head start for my realm in the
   * 70s and I got nuked after 1 round."
   *
   * Exactly right, and it was a bug rather than a balance opinion. EVERY
   * PRODUCTION LINE IN THIS GAME IS DENOMINATED IN TICKS, and the wave-length
   * change touched none of them -- so a wave got 64% as long and delivered 65%
   * as much of everything, while the horde hit just as hard and the prices
   * stayed where they were. Measured at a strong realm: CARBON per wave fell
   * from 3064 to 1997. That is not a timing change, it is a pay cut.
   *
   * THE OWNER'S FRAME, AND IT IS THE RIGHT ONE: "shorter enemy waves should be
   * paired with shorter breaks and the production across the board adjusted to
   * accommodate the faster play time... if done elegantly, we may be able to
   * maintain the feel of the longer grind." Which is this: if every
   * tick-priced number moves by the same factor, it is the SAME GAME PLAYED
   * FASTER rather than a different game. A wave delivers what it always did,
   * the rest between waves delivers what it always did, and only the wall
   * clock is shorter.
   *
   * 0.64 is not a taste: it is the measured ratio of the new wave length to
   * the old one, and realm-guardians-balance.js checks that it still matches
   * -- so retuning wave length again without repacing fails there rather than
   * quietly repeating this.
   */
  var PACE = 0.64;
  /* Ticks per unit, paced. Never below 1, or a line delivers every tick. */
  function paced(ticks) { return Math.max(1, Math.round(ticks * PACE)); }
  var actionLog = [];

  var S = {};
  function reset() {
    S = {
      running:false, over:false, paused:false, nuked:false, tick:0, wave:REALM.start - 1,
      hp:100, maxhp:100, carbon:0,
      // The reserve is what is LEFT: everyone alive who is not already on the
      // wall or out on a raid. Without this the same guardian would be counted
      // twice and the army would appear to grow at the whistle.
      // reserve/garrison hold GUARDIANS ({w,a}), not counts -- see equip().
      reserve:[],
      weapons:REALM.cache, armor:REALM.acache, dead:REALM.crypt,
      /*
       * S.dead is CRYPT OCCUPANCY -- it starts at the realm's existing dead and
       * the rite empties it, so it answers "who is waiting to come back", not
       * "how many did I lose". Reporting it as losses undercounted a 43-minute
       * run to 30, because every Raise reset the number.
       *
       * lostTotal only ever increments, and starts at zero: the realm's
       * pre-existing dead fell in Realms, not in this siege.
       */
      lostTotal:0, rushPending:false,
      garrison:[], items:[], shield:0, boost:0, boostFor:0, boostMax:0, sortied:[], emerging:[],
      wpool:REALM.wpool.slice(), apool:REALM.apool.slice(),
      lvl:JSON.parse(JSON.stringify(REALM.levels)),
      prod:{ barracks:0, armory:0, forge:0, factory:0, mine:0, portal:0, reinforce:0, crypt:0 },
      bought:{ tower:0, barracks:0, armory:0, crypt:0, portal:0, factory:0, mine:0 },
      foes:[], nextAttack:0, betweenWaves:0, fireIdx:0
    };

    /*
     * OPEN WHERE THE REALM ACTUALLY STANDS -- and do it in reset(), so it shows
     * on page load rather than only once Begin is pressed. The board should
     * describe your realm the moment you arrive.
     *
     * Tower soldiers (location 2) man the wall. They are already standing there,
     * so starting with an empty wall asked the player to deploy them twice.
     * Anything over the garrison cap falls back to the reserve rather than
     * vanishing.
     *
     * Soldiers on raids (location 3) are ALREADY OUT, so they stand in the field
     * beyond the Portal rather than queueing to emerge -- they left before you
     * got here. Spread outward from the Portal so a group reads as a group.
     *
     * Both keep their own kit: soldiers.weapon_id / armor_id is that soldier's
     * equipment, distinct from the unissued cache in `gear`, so seating them
     * armed and armored costs the cache nothing.
     */
    // Each guardian arrives with the kit they actually carry in the realm.
    var cap = garrisonCap();
    for (var g = 0; g < REALM.kitTower.length; g++) {
      var kt = { w: REALM.kitTower[g].w, wn: REALM.kitTower[g].wn,
                 a: REALM.kitTower[g].a, an: REALM.kitTower[g].an };
      if (S.garrison.length < cap) S.garrison.push(kt); else S.reserve.push(kt);
    }
    for (var v = 0; v < REALM.kitReserve.length; v++) {
      S.reserve.push({ w: REALM.kitReserve[v].w, wn: REALM.kitReserve[v].wn,
                       a: REALM.kitReserve[v].a, an: REALM.kitReserve[v].an });
    }
    /*
     * Spread the raid line across the ground it actually has. A fixed 3% step
     * clamped to 96 piled every raider past the twenty-fourth onto the same
     * pixel, so a big raid party showed as a short line and a clump at the
     * edge. Step down as the party grows instead: 3% apart when there is room,
     * tighter when there is not, never stacked.
     */
    var rn = REALM.kitRaid.length, rspan = 96 - (PORTAL_X + 2);
    var rstep = rn > 1 ? Math.min(3, rspan / (rn - 1)) : 0;
    for (var r = 0; r < rn; r++) {
      var kr = REALM.kitRaid[r];
      S.sortied.push({
        pos:   PORTAL_X + 2 + r * rstep,
        w: kr.w, wn: kr.wn, a: kr.a, an: kr.an,
        hp:    unitHp(kr), max: unitHp(kr),
        slot:  unitSeq++
      });
    }
  }

  /* ---- Kit, and what it is worth ---------------------------------------
   * A guardian's weapon LEVEL decides how hard they hit and their armor LEVEL
   * how much they can absorb -- not a yes/no flag with the cache's best level
   * applied to everyone, which made a level-1 pistol worth a level-10 launcher.
   * --------------------------------------------------------------------- */
  /* ---- Factory consumables ---------------------------------------------
   * The Factory rolls the SAME seven items Realms uses, at the odds
   * getFactoryOdds() gives for its level, and each does here what it does
   * there rather than being a generic "fortify":
   *
   *   Double Rewards  a damage shield -- absorbs the next hit, consumed doing it
   *   Random Reward   a free level to a random location
   *   Fast Forward    halves the wait: every production timer completes now
   *   N% Success      effectiveness for a spell, at the magnitude it names
   *
   * Rolled with the seeded PRNG so a run stays reproducible.
   * -------------------------------------------------------------------- */
  function rollItem() {
    if (!REALM.items.length) return null;
    var total = 0, i;
    for (i = 0; i < REALM.items.length; i++) total += REALM.items[i].pct;
    if (total <= 0) return REALM.items[0];
    var pick = rand() * total, acc = 0;
    for (i = 0; i < REALM.items.length; i++) {
      acc += REALM.items[i].pct;
      if (pick <= acc) return REALM.items[i];
    }
    return REALM.items[REALM.items.length - 1];
  }
  /*
   * There is no help MAP here any more. Every item's name and one-line
   * description live in $rg_con_ui in the PHP above, which is what renders the
   * shelf buttons -- so the text a player reads and the text this file carries
   * cannot drift apart, because there is only one of them.
   */
  /*
   * Flash the card a location lives on. The Armory owns two lines -- weapons
   * and the forge -- so 'forge' points at the same card as 'armory'; anything
   * else is its own key.
   */
  var LOC_CARD = { barracks:'barracks', armory:'armory', forge:'armory',
                   factory:'factory', mine:'mine', portal:'portal',
                   crypt:'crypt', tower:'tower' };
  function flashLoc(key) {
    var id = LOC_CARD[key] || key;
    var lvlEl = document.getElementById('rg-lvl-' + id);
    var card  = lvlEl && lvlEl.closest ? lvlEl.closest('.rg-loc') : null;
    if (!card) return;
    card.classList.remove('rg-boon');
    void card.offsetWidth;            // restart the animation if it re-fires
    card.classList.add('rg-boon');
    setTimeout(function () { card.classList.remove('rg-boon'); }, 2000);
  }

  var UPGRADABLE = ['tower','barracks','armory','crypt','portal','factory','mine'];
  function useItem(it) {
    if (!it) return;
    if (it.id === 6) {                       // Double Rewards -- damage shield
      S.shield++;
      log('A shield goes up over the wall.');
    } else if (it.id === 1) {                // Random Reward -- free level
      /*
       * ONLY WHERE A LEVEL IS ACTUALLY WORTH SOMETHING.
       *
       * ASKED: "are free levels only applying to non maxed locations?" They
       * were not. It drew uniformly from all seven, so on a developed realm --
       * four of seven already floored -- a Free Level had better than an even
       * chance of landing somewhere it changed nothing. And it still flashed
       * the card and still wrote a line in the log, so it looked like a
       * reward either way. That is the same waste the MAXED mark was added to
       * stop, hidden behind an animation.
       *
       * The pool can never be empty: the Tower, the Mine and the Portal are
       * never maxed. The fallback is belt and braces, not a real branch.
       */
      var pool = [];
      for (var ui = 0; ui < UPGRADABLE.length; ui++)
        if (!locMaxed(UPGRADABLE[ui])) pool.push(UPGRADABLE[ui]);
      if (!pool.length) pool = UPGRADABLE;
      var k = pool[Math.floor(rand() * pool.length)];
      S.lvl[k]++;
      log('Random Reward: ' + k + ' rises to ' + S.lvl[k] + ' for nothing.');
      /*
       * The level applies ITSELF -- it is not a free press of an Upgrade
       * button -- and the log said which one, but the log keeps three lines and
       * this fires mid-fight, so it was routinely missed. The card that gained
       * it flashes, which is where the player is already looking.
       */
      flashLoc(k);
    } else if (it.id === 3) {                // Fast Forward -- halve the wait
      S.prod.barracks = barracksRate();
      S.prod.armory   = armoryRate();
      S.prod.forge    = forgeRate();
      S.prod.factory  = factoryRate();
      S.prod.mine     = mineRate();
      S.prod.portal   = portalRate();
      S.prod.crypt    = cryptRate();   // a resurrection readied too
      /*
       * THE MINE'S LINE IS ITS NEXT LEVEL, so rushing it has to move THAT.
       *
       * Every other line hands you the thing its bar was filling toward -- a
       * recruit, a weapon, an item. The Mine's bar stopped measuring the next
       * coin when it started measuring the next upgrade, so setting its timer
       * paid one tick's CARBON and moved the bar by a sliver. The item claimed
       * to expedite a line and visibly did nothing to it.
       *
       * It now tops CARBON up to whatever the Mine's next level costs, which is
       * exactly "the thing that line was filling toward", and the bar goes all
       * the way across. Deliberately NOT an automatic upgrade: the CARBON is
       * yours to spend, and spending it on the Tower instead is a real choice
       * that buying the level for you would take away.
       *
       * Self-scaling, which is why it does not need a balance number of its
       * own: upgradeCost is 45 + 55 per level already bought, so this is worth
       * one upgrade whatever stage you are at -- about 1.4s of income from a
       * developed Mine early, about 10s by the sixth level.
       */
      var mineNeed = upgradeCost('mine');
      if (S.carbon < mineNeed) S.carbon = mineNeed;
      /*
       * Armed for the NEXT tick, because "rushed" is not the same as "told to
       * hurry". A line that is capped out holds at full and delivers nothing,
       * so which lines actually produced is only known once produce() has run.
       * The Portal and the Crypt are cooldowns rather than production, so they
       * are always genuinely readied and can be flashed immediately.
       */
      S.rushPending = true;
      flashLoc('portal');
      flashLoc('crypt');
      log('Fast Forward: every line that had room finishes at once, and the Mine funds its next level.');
    } else {                                 // 25/50/75/100% Success
      var pct = { 2:0.25, 4:0.50, 5:0.75, 7:1.00 }[it.id] || 0.25;
      S.boost = pct;
      /*
       * The duration scales with the magnitude: seconds are the percentage
       * over ten, so +25% runs 2.5s and +100% runs 10s. They were a flat six
       * seconds each, which made the four nearly interchangeable -- the only
       * difference was a number that, as measured earlier, often converts to no
       * extra kills at all once a volley already one-shots.
       *
       * Scaling the time as well makes the rare ones genuinely rarer in effect
       * rather than just in name, and it is the ratio a player can hold in
       * their head: the number on the tin is the number of tenths of a second.
       */
      /* PACED, so a volley covers the same SLICE OF A WAVE it always did.
         Left alone it would have gone from covering about a sixth of a wave
         to about a quarter -- a 50% buff to the most expensive thing in the
         game, arriving by accident inside a timing change. The mnemonic
         below is the casualty: the number on the tin is no longer the
         number of tenths of a second, it is that times the pace. */
      S.boostFor = paced(Math.round(pct * 100));
      S.boostMax = S.boostFor;   // what the countdown on the shelf divides by
      /*
       * The patch scales too, on the same rule as the duration: the number on
       * the tin over ten. So +100% is 10 wall and +25% is 2.5. A flat 8 made
       * the low ones a BETTER deal than the high ones per item -- identical
       * healing, and a boost that at most power levels converts to no extra
       * kills at all -- which is backwards for the rarer drop.
       *
       * Deliberately not rounded: 7.5 is what the button promises, and the HUD
       * rounds for display rather than the model quietly losing half a point
       * every time.
       */
      S.hp = Math.min(S.maxhp, S.hp + pct * 10);
      log(it.name + ': the guns bite ' + Math.round(pct * 100) + '% harder.');
    }
  }

  /*
   * A gear NAME decides two things, and the two use different spellings:
   *
   *   icon   icons/<lowercase, spaces to DASHES>.png   "machine-gun.png"
   *   sound  audio/sounds/<lowercase, spaces REMOVED>.mp3  "machinegun.mp3"
   *
   * Both were verified against the live server. machinegun.png is a 404 and
   * machine-gun.mp3 is a 404 -- they are genuinely different conventions, so
   * deriving one from the other with a single rule silently produces nothing.
   */
  function gearIcon(name) {
    if (!name) return '';
    return 'icons/' + String(name).toLowerCase().replace(/%/g, '').replace(/\s+/g, '-') + '.png';
  }
  /*
   * The SAME whitelist cryptcrawlWeaponSfxName() keeps (cryptcrawl-render.php:21).
   * Deriving the basename works for every weapon that has a sound today, but a
   * weapon added to the table tomorrow would derive a name with no file behind
   * it and fire a 404 on every shot. Crypt Crawl answers a miss with null and
   * skips the weapon layer; here a miss falls back to the unarmed bank, so a
   * guardian holding something unrecognised still makes a sound.
   */
  var WEAPON_SFX = {
    'melee': 'melee', 'tactical-katana': 'tacticalkatana', 'pistol': 'pistol',
    'grenade': 'grenade', 'sniper-rifle': 'sniperrifle', 'machine-gun': 'machinegun',
    'demolition': 'demolition', 'flamethrower': 'flamethrower',
    'rocket-launcher': 'rocketlauncher', 'artillery': 'artillery'
  };
  function gearSfx(name) {
    if (!name) return '';
    var slug = String(name).toLowerCase().replace(/%/g, '').replace(/\s+/g, '-');
    return WEAPON_SFX[slug] || '';
  }
  // Forged gear becomes a real item of that tier, so it wears and sounds like
  // something rather than being an anonymous level.
  function catPick(cat, tier) {
    if (!cat || !cat.length) return null;
    var best = cat[0];
    for (var i = 0; i < cat.length; i++) {
      if (Math.abs(cat[i].lvl - tier) < Math.abs(best.lvl - tier)) best = cat[i];
    }
    return { lvl: best.lvl, name: best.name };
  }

  function soldierDamage(s) { return s.w > 0 ? 2 + s.w : 1; }
  function unitHp(s)        { return (s.w > 0 ? 6 : 4) + (s.a > 0 ? 2 + s.a : 0); }
  function armedCount()     { var n = 0; for (var i = 0; i < S.garrison.length; i++) if (S.garrison[i].w > 0) n++; return n; }
  function armoredCount()   { var n = 0; for (var i = 0; i < S.garrison.length; i++) if (S.garrison[i].a > 0) n++; return n; }
  // Issue from the cache to anyone short of kit. Best first: a quartermaster
  // hands out the good stuff, and it keeps early waves feeling equipped.
  /*
   * WHAT A SOLDIER IS HANDED FOLLOWS THE ARMORY'S OWN DROP TABLE.
   *
   * This used to shift() the front of the pool, which is kept best-first -- so
   * a Strike of five drew the five best pieces, and consecutive entries in a
   * sorted list are usually the SAME item. Every guardian rode out identically
   * armed, which read as "default gear" and made the Armory level invisible
   * once you owned one good weapon.
   *
   * The quartermaster now rolls a tier on TIER_ODDS for the current Armory
   * level -- the same table the Armory modal shows players and the same one
   * the forge rolls on -- and issues the nearest piece actually in the cache.
   * So the spread of gear going out the Portal is the spread the Armory
   * advertises, a higher Armory really does put better kit on more soldiers,
   * and a cache holding a mix issues that mix instead of its top five.
   *
   * Seeded, like every other roll, so a replay issues the same gear.
   */
  function drawFor(pool) {
    if (!pool.length) return null;
    var tier = rollTier(), bi = 0;
    for (var i = 1; i < pool.length; i++) {
      if (Math.abs(pool[i].lvl - tier) < Math.abs(pool[bi].lvl - tier)) bi = i;
    }
    return pool.splice(bi, 1)[0];
  }
  function equip(s) {
    if (s.w === 0) { var pw = drawFor(S.wpool); if (pw) { s.w = pw.lvl; s.wn = pw.name; } }
    if (s.a === 0) { var pa = drawFor(S.apool); if (pa) { s.a = pa.lvl; s.an = pa.name; } }
    return s;
  }
  /*
   * Trade a guardian up, and only up. Takes the best piece in the cache that
   * beats what they carry; the worn one is left behind rather than returned,
   * because a cache that never shrinks is a cache the Armory can never forge
   * into. Returns true when something was actually issued.
   */
  function upgradeFrom(unit, lvlKey, nameKey, pool) {
    if (!unit || !pool.length) return false;
    var bi = -1;
    for (var i = 0; i < pool.length; i++) {
      if (pool[i].lvl > unit[lvlKey] && (bi < 0 || pool[i].lvl > pool[bi].lvl)) bi = i;
    }
    if (bi < 0) return false;
    var piece = pool.splice(bi, 1)[0];
    unit[lvlKey] = piece.lvl;
    unit[nameKey] = piece.name;
    return true;
  }
  function poolIn(pool, piece, cap) {
    if (!piece || pool.length >= cap) return;
    pool.push(piece);
    pool.sort(function (x, y) { return y.lvl - x.lvl; });   // best first
  }


  /* Every level is a RATE or a CAP -- never one power number. That is the whole
     point of mapping realm locations onto a siege. */
  function L(k) { return Math.max(1, S.lvl[k] || 1); }
  /*
   * RATES TAKE AN EXPLICIT LEVEL TOO, exactly as the caps already do and for
   * exactly the same reason: so the HUD can ask "would the NEXT upgrade
   * actually change anything?" The caps could answer that and the rates could
   * not, which is half of why a location could sit there inviting purchases
   * that bought nothing at all.
   */
  function lv(k, l) { return l === undefined ? L(k) : l; }
  function garrisonCap()  { return 3 + L('tower'); }
  function reserveCap(l)  { return 6 + (l === undefined ? L('barracks') : l) * 3; }
  /*
   * Caps take an explicit level so the HUD can ask "would the NEXT upgrade
   * actually create room?" -- see paintBar. Telling a player to upgrade when
   * upgrading cannot help is worse than saying nothing.
   */
  function weaponCap(l)   { return 4 + (l === undefined ? L('armory') : l) * 3; }
  function itemCap(l)     { return 1 + Math.ceil((l === undefined ? L('factory') : l) / 2); }
  function barracksRate(l) { return paced(Math.max(12, 62 - lv('barracks', l) * 5)); }
  function armoryRate(l)   { return paced(Math.max(16, 72 - lv('armory', l) * 5)); }
  // Armor comes slower than weapons and is capped lower: it is the resource
  // that turns a breach into a scratch, so it should never be abundant.
  function forgeRate(l)    { return paced(Math.max(34, 150 - lv('armory', l) * 9)); }
  function armorCap(l)    { return 2 + Math.ceil((l === undefined ? L('armory') : l) / 2); }
  function factoryRate(l)  { return paced(Math.max(60, 240 - lv('factory', l) * 16)); }
  function mineRate(l)     { return paced(Math.max(6, 26 - lv('mine', l) * 2)); }
  function portalRate(l)   { return paced(Math.max(40, 170 - lv('portal', l) * 12)); }
  // How fast the Tower refills itself from the Barracks. Faster with Barracks
  // level, so investing there is felt as resilience rather than a bigger number.
  function reinforceRate(l)  { return paced(Math.max(4, 20 - lv('barracks', l) * 1.5)); }
  function sortieSize()   { return Math.max(1, Math.ceil(L('portal') / 2)); }
  /*
   * THE CRYPT COSTS TIME, NOT CARBON.
   *
   * Raising used to be bought with CARBON, priced down by Crypt level. It reads
   * better as a production line like every other location: the Crypt works up
   * to a rite, the bar shows how far along it is, and the Crypt LEVEL is what
   * shortens the wait. Nothing is bought; the rite is either ready or it is not.
   *
   * ONE RITE EMPTIES THE WHOLE CRYPT, which is what makes the wait a decision
   * rather than a queue. Raising the moment it is ready spends the cycle on
   * whoever happens to be dead; holding on returns everyone who falls in the
   * meantime for the same wait. So the question is whether the wall survives
   * long enough to be worth banking -- and the cost of being wrong is real,
   * because a cycle spent on one body is a cycle not spent on ten.
   *
   * The rate is longer than it was when the rite returned a single guardian
   * (was max(25, 180 - level*10)), because the payload is now the whole Crypt.
   *
   * The Crypt holds unlimited dead, so this line can never be blocked by
   * capacity -- only by having nobody left to bring back.
   */
  function cryptRate(l)    { return paced(Math.max(50, 320 - lv('crypt', l) * 15)); }
  /*
   * Quadratic, not linear. At 18*level a wave's kills paid for two or three
   * upgrades, so defense compounded faster than the ladder climbed and the run
   * became unloseable by wave four. Now each level costs meaningfully more than
   * the last, so upgrading is a choice against raising the dead rather than
   * something you do with spare change.
   */
  /*
   * Priced on what you have bought THIS RUN, not on the absolute level.
   *
   * Keying off absolute level meant a realm-fed player started every location
   * at level 10+, so an upgrade cost over a thousand from wave one -- while
   * whichever locations their realm had neglected stayed cheap. Reported
   * exactly that way: "upgrade buttons rarely appear and it's usually only
   * crypt or factory", ending a run on 1781 unspent CARBON.
   *
   * Now the first upgrade of a run is affordable whatever your realm looks
   * like, and each one after costs more. Spending is a live decision again
   * instead of a lottery.
   */
  /* ---- MAXED OUT (lifted and RUN by guardians-maxed-harness.js) -----------
   *
   * REQUESTED: "in order for players to have a fighting chance, they need to
   * know that certain locations are a sunk cost beyond a certain level.
   * Disabling the upgrade button steers them to the locations that actually
   * move the needle. It's still up to them to decide the order. Clearly mark
   * locations as maxed out when they are maxed out and disable upgrade."
   *
   * WHY THIS EXISTS. Every rate in this game bottoms out at a Math.max floor,
   * and a realm-fed player arrives PAST most of those floors before the siege
   * starts. Measured on the owner's own realm -- Barracks 50, Armory 42,
   * Factory 33, Crypt 34 -- all four were floored at levels 10, 12/13, 12 and
   * 18 respectively, so every upgrade bought cap and nothing else, and the
   * caps were nowhere near binding. Reconstructed from the prices in one run:
   * 20,520 CARBON into the Factory and 11,350 into the Armory, roughly half
   * the run's entire spend, for no effect whatsoever. The interface showed
   * seven identical cards with seven identical buttons throughout.
   *
   * THE RULE: an upgrade is worth something if it SPEEDS A LINE UP, or if it
   * CREATES ROOM IN A POOL THAT IS CURRENTLY FULL. Nothing else counts. Note
   * the "currently" -- this is live state, not a level threshold. The moment a
   * cache does fill up, that location stops being maxed and its button comes
   * back, which is why the test is written against the pools rather than
   * against a number somebody worked out once.
   *
   * TOWER AND MINE ARE NEVER MAXED, and that is the whole point of the
   * feature: the Tower's cap IS your firepower (garrisonCap feeds the
   * garrison, and towerDamage sums the garrison) and the Mine pays its own
   * level in CARBON every delivery. Both are linear in level forever. The
   * Portal is never maxed either -- sortieSize is ceil(L/2), so it grows every
   * other level rather than stopping.
   */
  function locMaxed(k) {
    var now = L(k), next = now + 1;
    switch (k) {
      /* Linear in level, forever. */
      case 'tower': case 'mine': case 'portal':
        return false;
      case 'barracks':
        return barracksRate(next) === barracksRate(now)
            && reinforceRate(next) === reinforceRate(now)
            && S.reserve.length < reserveCap();
      case 'armory':
        return armoryRate(next) === armoryRate(now)
            && forgeRate(next) === forgeRate(now)
            && S.wpool.length < weaponCap()
            && S.apool.length < armorCap();
      case 'factory':
        return factoryRate(next) === factoryRate(now)
            && S.items.length < itemCap();
      /* One rite empties the whole Crypt, so past the rate floor a level buys
         nothing at all -- there is no cap here to create room in. */
      case 'crypt':
        return cryptRate(next) === cryptRate(now);
    }
    return false;
  }
  /*
   * IS THE NEXT LEVEL BUYING ANY SPEED, or only room?
   *
   * REPORTED: "weapons upgrade froze at 13 for the entirety! And
   * Barracks froze at lvl 31! They didn't offer the upgrade after that.
   * Very strange."
   *
   * Neither was frozen and both numbers are right. The Armory's two
   * rates bottom out together at 13, so 13 really is its last useful
   * level. The Barracks' rates bottom out at TEN -- everything he bought
   * from 10 to 31 was reserve room, nothing else -- and the upgrade kept
   * being offered because room was still worth something, then stopped
   * the moment his reserve dropped below the cap.
   *
   * That is correct and it is unreadable. "Maxed" with no reason reads
   * as a fault, and twenty-one levels that quietly bought only room read
   * as progress that was not happening. So the button says which of the
   * two it is.
   */
  function locRateFloored(k) {
    var now = L(k), next = now + 1;
    switch (k) {
      case 'tower': case 'mine': case 'portal': return false;
      case 'barracks':
        return barracksRate(next) === barracksRate(now)
            && reinforceRate(next) === reinforceRate(now);
      case 'armory':
        return armoryRate(next) === armoryRate(now)
            && forgeRate(next) === forgeRate(now);
      case 'factory': return factoryRate(next) === factoryRate(now);
      case 'crypt':   return cryptRate(next) === cryptRate(now);
    }
    return false;
  }
  /* ---- END MAXED OUT ---------------------------------------------------- */

  function upgradeCost(k) { return 45 + 55 * (S.bought[k] || 0); }
  // Weapon LEVEL matters, not just count -- a better cache hits harder.
  function towerDamage()  {
    // Summed per guardian from their OWN weapon level.
    var d = 0;
    for (var i = 0; i < S.garrison.length; i++) d += soldierDamage(S.garrison[i]);
    // Success-family consumables read as combat effectiveness here, at the
    // magnitude their name promises (25/50/75/100%).
    if (S.boostFor > 0) d = Math.round(d * (1 + S.boost));
    return d;
  }

  var el = {};
  ['wave','hp','carbon','reserve','weapons','dead','garrison','garrison-cap','armed','status',
   'sortied','items','mine-rate','armor','armored',
   'lvl-tower','lvl-barracks','lvl-armory','lvl-crypt','lvl-portal','lvl-factory','lvl-mine',
   'bar-barracks','bar-armory','bar-forge','bar-factory','bar-mine','bar-portal','bar-crypt',
   'cap-barracks','cap-armory','cap-forge','cap-factory','cap-mine','cap-portal','cap-crypt']
    .forEach(function (k) { el[k] = document.getElementById('rg-' + k); });
  var foesEl = document.getElementById('rg-enemies');
  var sortieEl = document.getElementById('rg-sortie');
  var logEl = document.getElementById('rg-log');
  var beginBtn = document.getElementById('rg-begin');

  /* ---- Tower fire ------------------------------------------------------
   * DESKTOP ONLY, on purpose. A late wave puts dozens of attackers across the
   * Portal within a second or two, and that is exactly the moment a phone is
   * already animating a screen full of avatars -- adding a burst of elements
   * there costs frames on the device least able to spare them. The whole
   * feature is therefore switched off below the mobile breakpoint rather than
   * merely made cheaper, and off again for anyone who asked for reduced
   * motion. Nothing downstream depends on it: tracers live outside S, so a
   * run plays and replays identically whether or not a single one is drawn.
   */
  var tracersEl = document.getElementById('rg-tracers');
  /* ---- the first-person window: toggle, and the draw ---------------- */
  var fpvWrap = document.getElementById('rg-fpv-wrap');
  var fpvCv   = document.getElementById('rg-fpv');
  var fpvCtx  = (fpvCv && fpvCv.getContext) ? fpvCv.getContext('2d') : null;
  var fpvOn   = false, fpvRaf = 0;
  /*
   * WHERE EACH THING WAS AT THE LAST STEP, so the draw can walk it to
   * where it is now -- LINEARLY, over exactly one tick.
   *
   * This is `transition: left .1s linear` done by hand, because that is
   * what the flat field does and the two have to agree. The first version
   * eased exponentially toward the target, which looks fine on its own and
   * puts the same attacker in two different places in the two views at the
   * same instant.
   *
   * View only: the number being walked toward is always the sim's.
   */
  var fpvPrev = {};    /* id -> depth at the previous step */
  var fpvNow  = {};    /* id -> depth at the current step */
  var fpvStepAt = 0;   /* when that step landed */

  function fpvSave(on) { try { localStorage.setItem('rg-fpv', on ? '1' : '0'); } catch (e) {} }

  /*
   * -------------------------------------------------------------------
   * THE TOWER VIEW HAS TO BE ABLE TO GIVE UP ON ITSELF.
   * -------------------------------------------------------------------
   * REPORTED: "Realm Guardians is bugging out! It keeps freezing and
   * booting me. I'm able to resume, but it kicks me out after about 15
   * seconds every time... I've reloaded 20 times." The screenshot is
   * Safari's own "A problem repeatedly occurred", which is the tab being
   * killed -- not a logout, not a server error.
   *
   * He had no say in it. The view defaulted to OFF while it was an
   * experiment and now defaults to ON, so a player whose phone cannot
   * carry a full-width animated canvas got switched into it by a deploy,
   * and RELOADING CANNOT HELP: the setting is remembered, so every
   * reload walks straight back into the thing that killed the tab.
   *
   * So the page leaves a note while the canvas is running and tears it
   * up on the way out. A note still there at the next open means the tab
   * died with the view on, and the view starts closed with a line saying
   * why. The player can open it again -- this hides nothing and decides
   * nothing permanently -- but they get a playable game first.
   *
   * ONE STRIKE, NOT THREE. A tab that dies this way dies in seconds and
   * takes the run's last ten seconds with it; making somebody prove it
   * three times is three more crashes for no new information.
   * -------------------------------------------------------------------
   */
  var FPV_LIVE = 'rg-fpv-live';
  function fpvMark(on) {
    try {
      if (on) localStorage.setItem(FPV_LIVE, '1');
      else    localStorage.removeItem(FPV_LIVE);
    } catch (e) {}
  }
  function fpvCrashed() {
    try { return localStorage.getItem(FPV_LIVE) === '1'; } catch (e) { return false; }
  }
  /* The note is torn up on any orderly way out, including a tab that is
     merely being hidden -- iOS discards backgrounded tabs routinely, and
     that is not the failure this is looking for. */
  window.addEventListener('pagehide', function () { fpvMark(false); });
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) fpvMark(false); else if (fpvOn) fpvMark(true);
  });

  function fpvLoad() {
    /*
     * ON BY DEFAULT NOW. It started off because it was an experiment; it
     * is the main view.
     *
     * ONLY AN EXPLICIT '0' TURNS IT OFF, so a storage read that throws --
     * a private window -- lands on the default rather than on the state
     * somebody last chose in a different browser. The old reading had the
     * same shape the other way round.
     */
    if (fpvCrashed()) { fpvMark(false); return false; }
    try { return localStorage.getItem('rg-fpv') !== '0'; } catch (e) { return true; }
  }

  /*
   * THE BACKING STORE FOLLOWS THE ELEMENT.
   *
   * The canvas draws in a fixed 960x320 space -- every constant above is
   * in those units -- and CSS stretches it to whatever width the page
   * gives it. Left at 960 across a wide monitor that is a 960px image
   * blown up, which is soft, and softer again on a retina panel where one
   * CSS pixel is two real ones.
   *
   * So the store is sized to the box times the device ratio, and the draw
   * is scaled to match. The aspect stays 3:1 (the stylesheet pins it), so
   * both axes scale by the same number and nothing is stretched.
   */
  var fpvSX = 1, fpvSY = 1;
  function fpvResize() {
    if (!fpvCv || !fpvCtx) return;
    var w = fpvCv.clientWidth, h = fpvCv.clientHeight;
    if (!w || !h) return;                       /* hidden; nothing to size to */
    var dpr = Math.min(window.devicePixelRatio || 1, 2);   /* 3x buys nothing here */
    var bw = Math.round(w * dpr), bh = Math.round(h * dpr);
    if (fpvCv.width !== bw || fpvCv.height !== bh) { fpvCv.width = bw; fpvCv.height = bh; }
    fpvSX = bw / FPV_W; fpvSY = bh / FPV_H;
  }
  if (window.addEventListener) window.addEventListener('resize', fpvResize);

  function fpvSet(on) {
    fpvOn = !!on;
    /* The note that survives a tab death. See fpvCrashed(). */
    fpvMark(fpvOn);
    if (fpvWrap) fpvWrap.hidden = !fpvOn;
    /*
     * THE LID SAYS WHICH WAY IT WILL GO, and says it three ways at once:
     * the arrow turns, aria-expanded carries the same thing to anybody
     * who cannot see it, and the class closes the panel's bottom edge so
     * a shut lid is a complete shape rather than a bar with its border
     * missing.
     */
    var lid = document.getElementById('rg-fpv-toggle');
    if (lid && fpvCtx) {
      lid.setAttribute('aria-expanded', fpvOn ? 'true' : 'false');
      lid.classList.toggle('rg-shut', !fpvOn);
      var arrow = lid.querySelector('.rg-fpv-arrow');
      if (arrow) arrow.style.transform = fpvOn ? 'rotate(0deg)' : 'rotate(180deg)';
    }
    fpvSave(fpvOn);
    /* AFTER unhiding: a hidden element has no size to measure. */
    if (fpvOn) fpvResize();
    if (fpvOn) { if (!fpvRaf) fpvRaf = requestAnimationFrame(fpvFrame); }
    else if (fpvRaf) { cancelAnimationFrame(fpvRaf); fpvRaf = 0; }
  }

  function fpvFrame(now) {
    fpvRaf = fpvOn ? requestAnimationFrame(fpvFrame) : 0;
    /* HIDDEN MEANS NO WORK. A canvas nobody is looking at is still a
       canvas being painted sixty times a second on somebody's phone. */
    if (!fpvOn || !fpvCtx || (fpvWrap && fpvWrap.hidden)) return;
    fpvDraw(now || (window.performance ? performance.now() : Date.now()));
  }

  /**
   * Set it off.
   *
   * ONLY IF SOMEBODY IS LOOKING. fpvNuke counts down inside the frame, and
   * the frame does not run while the view is shut -- so arming it with the
   * lid down would store a detonation that goes off whenever the player
   * next opens the view, which could be ten waves later. A blast nobody
   * saw is not owed to them.
   */
  function fpvDetonate() {
    if (!fpvOn || !fpvCtx || (fpvWrap && fpvWrap.hidden)) return;
    fpvNuke = FPV_NUKE_MS;
    fpvNukeBang = true;
  }

  /**
   * Snapshot the field at a simulation step.
   *
   * Called from step(), so the draw has a FROM and a TO to walk between --
   * which is the whole of matching the flat field's `transition .1s
   * linear`. Without it the canvas would jump ten times a second while the
   * field below glided.
   */
  function fpvStep(now) {
    if (!fpvOn) return;
    fpvPrev = fpvNow; fpvNow = {};
    var i;
    for (i = 0; i < (S.foes || []).length; i++)
      fpvNow[S.foes[i].id] = Math.max(0, S.foes[i].pos) / 100;
    for (i = 0; i < (S.sortied || []).length; i++)
      fpvNow[100000 + (S.sortied[i].slot | 0)] = Math.max(0, S.sortied[i].pos) / 100;
    fpvStepAt = now;
  }

  var fpvLast = 0;
  function fpvDraw(now) {
    var g = fpvCtx, i;
    var ms = fpvLast ? Math.min(100, now - fpvLast) : 16;
    fpvLast = now;
    var hy = FPV_HORIZON * FPV_H;

    /* How far through the current step we are: 0..1, LINEAR, exactly as
       `transition: left .1s linear` walks the flat field. */
    var k = fpvStepAt ? Math.max(0, Math.min(1, (now - fpvStepAt) / FPV_STEP)) : 1;

    /* The turret follows the crowd whether or not it is firing -- in both
       axes, because the angle you read is as much the depth as the
       sideways. */
    var aimP = fpvAimPoint(S.foes || []);
    fpvBarrel  = fpvSpring(fpvYaw,   aimP.lat, ms, -1, 1);
    fpvBarrelD = fpvSpring(fpvPitch, aimP.d,   ms,  0, 1);

    /* Impulses fall to zero on their own. Tied to the tracer's own .26s so
       a hit and a shot share one rhythm. */
    var decay = ms / FPV_BOLT_MS;
    fpvFlash = Math.max(0, fpvFlash - decay);
    fpvShake = Math.max(0, fpvShake - decay);

    /* The last stand runs on its own, much longer clock. Counted DOWN, so
       the one thing a dropped frame or a backgrounded tab can do is end it
       early -- never leave it running. */
    fpvNuke = Math.max(0, fpvNuke - ms);
    var nukeU = 1 - fpvNuke / FPV_NUKE_MS;
    var nuke = fpvNuke > 0 ? fpvNukeAt(nukeU) : null;

    /*
     * AND IT IS HEARD TWICE, because it is felt twice.
     *
     * REQUESTED: "the nuke sound should fire again on the fps animation
     * too." The first bang goes with the dismissal, out in the siege,
     * where everybody gets it whether this view is open or not. This one
     * is the front ARRIVING -- it belongs to the animation, so it is
     * fired from the animation, on the same frame as the blow that shakes
     * the tower and the dust that goes over the merlons. Louder: the
     * first was a long way off and this one is at the wall.
     *
     * A LATCH, NOT A WINDOW. `u >= FPV_NUKE_HIT` is true for every frame
     * of the last third of the blast, so without something to spend, this
     * would retrigger about twenty times and the arrival would sound like
     * a machine gun. Set when the blast is armed, spent here.
     */
    if (nuke && fpvNukeBang && nukeU >= FPV_NUKE_HIT) {
      fpvNukeBang = false;
      sfxPlay('demolition', 0.42);
    }

    /* Everything below is written in 960x320; this maps it onto whatever
       the element actually is. */
    g.setTransform(fpvSX, 0, 0, fpvSY, 0, 0);
    /* THE SHAKE IS THE CAMERA, so everything moves together -- the horde,
       the portal and the parapet. Shaking only the contents would read as
       the world wobbling inside a steady window. */
    /* THE DETONATION SHAKES HARDER AND FOR LONGER than any hit, and it is
       added to whatever the wall is already feeling rather than replacing
       it -- the horde does not stop arriving because the sky lit up. */
    var shk = fpvShake * fpvShake;
    if (nuke && !FPV_REDUCED) shk += nuke.shake * nuke.shake * 1.7;
    if (shk > 0) {
      var amp = shk * 14;
      g.translate((Math.random() * 2 - 1) * amp, (Math.random() * 2 - 1) * amp * 0.6);
    }
    g.clearRect(-FPV_BLEED, -20, FPV_W + FPV_BLEED * 2, FPV_H + 40);

    /*
     * THE TOWER SWIVELS, SO THE WORLD SLIDES PAST A FIXED GUN.
     *
     * Everything from here to the parapet is the FIELD, drawn translated
     * by the yaw. Everything after it -- the barrel, the shell, the
     * instruments -- is bolted to the turret you are sitting in and is
     * drawn without the pan, because none of it moves relative to you.
     *
     * One translate instead of a lateral term on every object: a yaw is a
     * pan, and doing it in the transform means the ground, the lane, the
     * Portal, the horde and the wall all swing together and cannot drift
     * apart.
     */
    var panX = fpvPan(fpvBarrel, fpvBarrelD);
    g.save();
    g.translate(panX, 0);

    /* Sky, then ground. */
    var sky = g.createLinearGradient(0, 0, 0, hy);
    sky.addColorStop(0, '#060b14'); sky.addColorStop(1, '#17293d');
    g.fillStyle = sky; g.fillRect(-FPV_BLEED, -20, FPV_W + FPV_BLEED * 2, hy + 20);
    var grd = g.createLinearGradient(0, hy, 0, FPV_H);
    grd.addColorStop(0, '#16222e'); grd.addColorStop(1, '#070d15');
    g.fillStyle = grd; g.fillRect(-FPV_BLEED, hy, FPV_W + FPV_BLEED * 2, FPV_H - hy + 20);

    /*
     * THE LAST STAND, ON THE HORIZON.
     *
     * FURTHEST FIRST, like everything else out here: it goes down before
     * the lane, the Portal and the horde, so whatever is still standing on
     * the field is silhouetted against it rather than buried under it.
     * That is also what sells the distance -- a blast drawn over the horde
     * is a blast between you and them.
     *
     * IT IS IN THE WORLD, so it is inside the pan: swing the turret and
     * the cloud slides past the gun exactly as the Portal does. Drawn
     * after the restore it would be pinned to the barrel, which is a
     * mushroom cloud mounted on your own machine.
     */
    if (nuke) {
      var nx = FPV_W / 2, stemH = hy * 0.74;
      var topY = hy - stemH * nuke.rise;

      /* The sky and the far ground keep the light long after the fireball
         has gone. One wash over the horizon line, not two. */
      if (nuke.glow > 0) {
        var ng = g.createRadialGradient(nx, hy, 0, nx, hy, FPV_W * 0.5);
        ng.addColorStop(0, 'rgba(255,170,70,' + (0.55 * nuke.glow).toFixed(3) + ')');
        ng.addColorStop(0.45, 'rgba(255,120,40,' + (0.20 * nuke.glow).toFixed(3) + ')');
        ng.addColorStop(1, 'rgba(255,120,40,0)');
        g.fillStyle = ng;
        g.fillRect(-FPV_BLEED, -20, FPV_W + FPV_BLEED * 2, FPV_H * 0.75);
      }

      /* THE COLUMN, then the head. The stem is a quad rather than a rect
         because a nuclear column is wider where it leaves the ground. */
      if (nuke.cloud > 0) {
        var bw = 20, tw = 11 + 10 * nuke.cap;
        var col = g.createLinearGradient(0, topY, 0, hy);
        col.addColorStop(0, 'rgba(126,96,86,' + (0.85 * nuke.cloud).toFixed(3) + ')');
        col.addColorStop(0.7, 'rgba(198,122,66,' + (0.80 * nuke.cloud).toFixed(3) + ')');
        col.addColorStop(1, 'rgba(255,176,80,' + (0.75 * nuke.cloud).toFixed(3) + ')');
        g.fillStyle = col;
        g.beginPath();
        g.moveTo(nx - bw, hy); g.lineTo(nx - tw, topY);
        g.lineTo(nx + tw, topY); g.lineTo(nx + bw, hy);
        g.closePath(); g.fill();

        /* The head. Two lobes about one centre -- the bright underside
           the fireball is still lighting, and the darker roll above it. */
        var crx = 24 + 104 * nuke.cap, cry = crx * 0.46;
        var head = g.createLinearGradient(0, topY - cry, 0, topY + cry);
        head.addColorStop(0, 'rgba(110,84,76,' + (0.88 * nuke.cloud).toFixed(3) + ')');
        head.addColorStop(0.55, 'rgba(206,124,62,' + (0.88 * nuke.cloud).toFixed(3) + ')');
        head.addColorStop(1, 'rgba(255,186,96,' + (0.70 * nuke.cloud).toFixed(3) + ')');
        g.fillStyle = head;
        g.beginPath();
        g.ellipse(nx, topY, crx, cry, 0, 0, Math.PI * 2);
        g.fill();
        g.beginPath();
        g.ellipse(nx, topY - cry * 0.55, crx * 0.68, cry * 0.72, 0, 0, Math.PI * 2);
        g.fill();
      }

      /* THE FIREBALL, inside the column and climbing with it. White in the
         middle, because that is the only thing in this picture hotter than
         the tower's own fire. */
      if (nuke.fire > 0) {
        var fy = hy - stemH * nuke.rise * 0.62, fr = 26 + 62 * nuke.fire;
        var fb = g.createRadialGradient(nx, fy, 0, nx, fy, fr);
        fb.addColorStop(0, 'rgba(255,255,245,' + nuke.fire.toFixed(3) + ')');
        fb.addColorStop(0.35, 'rgba(255,222,120,' + (0.92 * nuke.fire).toFixed(3) + ')');
        fb.addColorStop(0.7, 'rgba(255,138,60,' + (0.55 * nuke.fire).toFixed(3) + ')');
        fb.addColorStop(1, 'rgba(255,100,30,0)');
        g.fillStyle = fb;
        g.beginPath();
        g.ellipse(nx, fy, fr, fr, 0, 0, Math.PI * 2);
        g.fill();
      }

      /*
       * THE SHOCK FRONT, RUNNING AT YOU ALONG THE GROUND.
       *
       * Placed with fpvAt() and fpvX() like everything else that stands on
       * the field, so it rides the same ground plane the horde walks and
       * cannot float above it or sink through it. It is the one part of
       * this that says the blast is coming toward the wall rather than
       * sitting on the skyline.
       */
      if (nuke.ringA > 0) {
        var ra = fpvAt(nuke.ring);
        var rw = (fpvX(nuke.ring, 1) - nx) * 1.25;
        var rh = Math.max(2, 26 * ra.s);
        /* THE NEAR HALF ONLY. A whole ellipse is a ring lying on the
           ground and reads as a halo around the blast; the half that
           bulges toward you is a FRONT, and a front is the thing that is
           about to arrive. */
        /* A BODY BEHIND THE EDGE. A stroke on its own is a wire hoop
           crossing the field; what is coming is a wall of dust, so the
           ground behind the near edge is dirtied as well. */
        var dust = g.createLinearGradient(0, ra.y - rh, 0, ra.y + rh * 1.6);
        dust.addColorStop(0, 'rgba(188,132,74,0)');
        dust.addColorStop(1, 'rgba(214,158,92,' + (0.45 * nuke.ringA).toFixed(3) + ')');
        g.fillStyle = dust;
        g.beginPath();
        g.ellipse(nx, ra.y, rw, rh * 1.5, 0, 0, Math.PI);
        g.fill();
        g.strokeStyle = 'rgba(255,205,125,' + (0.85 * nuke.ringA).toFixed(3) + ')';
        g.lineWidth = Math.max(1.5, 7 * ra.s);
        g.lineCap = 'round';
        g.shadowColor = 'rgba(255,170,80,' + (0.9 * nuke.ringA).toFixed(3) + ')';
        g.shadowBlur = 20 * ra.s + 5;
        g.beginPath();
        g.ellipse(nx, ra.y, rw, rh, 0, 0, Math.PI);
        g.stroke();
        g.shadowBlur = 0;
      }
    }

    /* The lane edges, converging on the vanishing point: without them
       there is no distance, only things getting smaller. */
    g.strokeStyle = 'rgba(255,255,255,.07)'; g.lineWidth = 1;
    for (var e = -1; e <= 1; e += 2) {
      g.beginPath();
      g.moveTo(fpvX(0, e), fpvAt(0).y);
      g.lineTo(fpvX(1, e), fpvAt(1).y);
      g.stroke();
    }

    /* The Portal, at PORTAL_X -- the same constant the sortie spawns on,
       so where you see it and where guardians step through cannot drift. */
    var pa = fpvAt(PORTAL_X / 100), pr = 54 * pa.s;
    var hal = g.createRadialGradient(FPV_W / 2, pa.y - pr * 0.6, 0,
                                     FPV_W / 2, pa.y - pr * 0.6, pr * 2.6);
    hal.addColorStop(0, 'rgba(0,200,160,.5)');
    hal.addColorStop(1, 'rgba(0,200,160,0)');
    g.fillStyle = hal;
    g.fillRect(FPV_W / 2 - pr * 3, pa.y - pr * 3.4, pr * 6, pr * 4.4);
    /*
     * THE PORTAL'S OWN ICON, not a drawn oval. It is the same picture the
     * flat field puts on the mark and the same one the Realm screens use,
     * so the thing you step through looks like itself in every view.
     *
     * The glow stays behind it: the icon is a flat sprite and the halo is
     * what sits it in the field. Falls back to the oval if the file is
     * not there yet -- a missing image must not leave the Portal
     * invisible, since where guardians come from is the one landmark out
     * there.
     */
    var pico = fpvImg('icons/locations/portal.png');
    if (pico) {
      var pw = pr * 1.9, ph = pw * (pico.naturalHeight / pico.naturalWidth || 1);
      g.drawImage(pico, FPV_W / 2 - pw / 2, pa.y - ph, pw, ph);
    } else {
      g.strokeStyle = 'rgba(0,200,160,.85)'; g.lineWidth = Math.max(1, 3 * pa.s);
      g.beginPath();
      g.ellipse(FPV_W / 2, pa.y - pr * 0.6, pr * 0.62, pr, 0, 0, Math.PI * 2);
      g.stroke();
    }

    /* The horde and the guardians, furthest first. */
    var scene = fpvScene(S.foes || [], S.sortied || []);
    for (i = 0; i < scene.length; i++) {
      var it = scene[i];
      /* FROM the last step TO this one, linearly. A thing with no previous
         position is new, and is simply drawn where it is. */
      var from = fpvPrev[it.id];
      var d = (from === undefined) ? it.d : from + (it.d - from) * k;

      var at = fpvAt(d);
      var lat = it.foe ? fpvLateral(it.id) : fpvLateral(it.id) * 0.5;
      var x = fpvX(d, lat);
      var r = (it.foe ? (it.tough ? 30 : 23) : 25) * at.s;
      if (r < 0.7) continue;

      g.fillStyle = 'rgba(0,0,0,.33)';
      g.beginPath();
      g.ellipse(x, at.y + r * 0.1, r * 0.9, r * 0.3, 0, 0, Math.PI * 2);
      g.fill();

      /*
       * GUARDIANS WEAR THEIR OWN FACES TOO.
       *
       * REQUESTED: "can the soldiers have their avatars too? The green
       * outline should be enough to distinguish from the enemy?" -- and
       * it is: the ring is already the thing that says whose side
       * somebody is on, drawn teal for yours and red for theirs, so the
       * art inside it is free to be the art.
       *
       * The same UNITS list the flat field reads, indexed by slot the
       * same way, so one guardian is the same face in both views. A
       * guest, or a member who has enlisted nothing, falls back to the
       * skull rather than to a bare ring -- a coloured circle reads as
       * art that failed to load.
       */
      var who, im;
      if (it.foe) {
        who = foeIdentity({ id: it.id });
        im  = fpvImg(who.img);
      } else {
        var art = UNITS.length ? UNITS[(it.slot | 0) % UNITS.length] : null;
        im = fpvImg(art && art.img ? art.img : UNIT_FALLBACK);
      }
      g.save();
      g.beginPath(); g.arc(x, at.y - r, r, 0, Math.PI * 2); g.closePath();
      if (im) { g.clip(); g.drawImage(im, x - r, at.y - r * 2, r * 2, r * 2); }
      else    { g.fillStyle = it.foe ? '#c0392b' : '#00c8a0'; g.fill(); }
      g.restore();
      g.strokeStyle = it.foe ? (it.tough ? '#c39bd3' : '#c0392b') : '#00c8a0';
      g.lineWidth = Math.max(1, 2 * at.s);
      g.beginPath(); g.arc(x, at.y - r, r, 0, Math.PI * 2); g.stroke();

      if (r > 7 && it.max) {
        var frac = Math.max(0, Math.min(1, it.hp / it.max));
        g.fillStyle = 'rgba(0,0,0,.55)';
        g.fillRect(x - r, at.y - r * 2.45, r * 2, Math.max(2, 3 * at.s));
        g.fillStyle = it.foe ? '#ff6b6b' : '#00c8a0';
        g.fillRect(x - r, at.y - r * 2.45, r * 2 * frac, Math.max(2, 3 * at.s));
      }
    }
    /* Anything that died stops being tracked, or the maps grow all run. */
    var alive = {};
    for (i = 0; i < scene.length; i++) alive[scene[i].id] = 1;
    for (var kk in fpvPrev) if (!alive[kk]) delete fpvPrev[kk];

    /*
     * TOWER FIRE, GOING OUT. The bolt leaves the muzzle in front of you and
     * travels to its target over .26s, LINEAR -- the same duration and the
     * same easing as .rg-tracer in the flat field, so one shot is one shot
     * in both views.
     */
    /* Bolts belong to the gun, so the pan comes off for them. */
    g.save();
    g.translate(-panX, 0);
    for (i = fpvBolts.length - 1; i >= 0; i--) {
      var bo = fpvBolts[i];
      bo.t += ms;
      var u = bo.t / FPV_BOLT_MS;
      if (u >= 1) { fpvBolts.splice(i, 1); continue; }
      /* ALONG THE BARREL, not up the lane. The bolt walks the same world
         line fpvRay() draws the barrel on, so it leaves the muzzle
         pointing where the gun points -- the old version held a constant
         lateral and ran straight out, which is the half of the report
         about the fire not matching the angle. Starts at the muzzle
         rather than at the breech.

         AND IT RUNS TO THE HORIZON. Because the ray goes the whole depth
         of the field, u IS depth here -- so the muzzle is simply the
         barrel's own depth, the SAME constant fpvMuzzle() places the
         muzzle at, rather than a ratio worked out from a target the bolt
         no longer knows about. */
      var u0 = FPV_BARREL_D;
      /*
       * A ROUND TRAVELLING, NOT A LINE SWITCHED ON.
       *
       * Drawing the whole rail at once -- tail held at the muzzle while
       * the head ran out -- was tried and REPORTED: "that doesn't look
       * natural. It looks like a line going straight up. Your original
       * trajectory was just fine. It just stopped shy of opponents."
       *
       * And it is: the gun points down the middle and the world pans, so
       * the muzzle and the vanishing point share an x. Anything drawn
       * between them IS a vertical bar. A short streak walking that line
       * reads as a round going away from you, because the eye follows the
       * movement; the same line held still has nothing to follow and is
       * just a bar. So the streak is back exactly as it was, and the only
       * thing that changed is where it STOPS.
       */
      var uu = u0 + (1 - u0) * u;
      /*
       * STRAIGHT AWAY FROM YOU, at lateral 0.
       *
       * The gun is aimed at whatever the turret is facing, and the turret
       * IS your view -- so down the barrel, the round goes straight out
       * from the middle. It used to carry the aim's lateral, which made
       * sense when the barrel swung inside a fixed frame; with the world
       * panning instead, a sideways component would be the shot curving
       * away from the gun that fired it.
       */
      var head = fpvRay(0, 1, uu);
      var tail = fpvRay(0, 1, Math.max(u0, uu - 0.18));
      /* Bright and thick enough to read against the ground at distance.
         The first pass scaled the width by the depth it had REACHED, so a
         shot at the horizon was a hairline nobody saw -- the width now
         falls off far more gently than the world does. */
      g.strokeStyle = 'rgba(255,214,102,' + (0.95 * (1 - u * 0.4)).toFixed(3) + ')';
      g.lineCap = 'round';
      g.lineWidth = Math.max(2, 7 * (0.35 + 0.65 * head.s));
      g.shadowColor = 'rgba(255,214,102,.8)';
      g.shadowBlur = 8 * head.s + 2;
      g.beginPath();
      g.moveTo(tail.x, tail.y - 26 * tail.s);
      g.lineTo(head.x, head.y - 26 * head.s);
      g.stroke();
      g.shadowBlur = 0;
    }
    g.restore();

    /*
     * BREACHED: the same 1.1s ease-in-out pulse @keyframes rg-breached
     * gives the flat field, as a vignette rather than an inset box-shadow.
     */
    if (fieldEl && fieldEl.classList.contains('rg-breached')) {
      var ph = (Math.sin((now % FPV_BREACH_MS) / FPV_BREACH_MS * Math.PI * 2 - Math.PI / 2) + 1) / 2;
      var vg = g.createRadialGradient(FPV_W / 2, FPV_H / 2, FPV_H * 0.25,
                                      FPV_W / 2, FPV_H / 2, FPV_W * 0.62);
      vg.addColorStop(0, 'rgba(192,57,43,0)');
      vg.addColorStop(1, 'rgba(192,57,43,' + (0.30 + 0.42 * ph).toFixed(3) + ')');
      g.fillStyle = vg; g.fillRect(-FPV_BLEED, -20, FPV_W + FPV_BLEED * 2, FPV_H + 40);
    }

    /* The parapet, and the turret you are standing behind. The WALL is
       part of the field -- the top of the tower swivels, the wall it
       stands on does not -- so it is still inside the pan. */
    var pgd = g.createLinearGradient(0, FPV_H * 0.86, 0, FPV_H);
    pgd.addColorStop(0, 'rgba(10,18,28,0)');
    pgd.addColorStop(0.35, 'rgba(10,18,28,.95)');
    pgd.addColorStop(1, '#070d15');
    g.fillStyle = pgd; g.fillRect(-FPV_BLEED, FPV_H * 0.86, FPV_W + FPV_BLEED * 2, FPV_H * 0.14 + 20);
    /*
     * THE MERLONS ARE CENTRED. They used to start at -20 and step 96
     * across, so where a gap fell was an accident of the canvas width and
     * the two halves of the wall never matched -- reported as the stripes
     * not being symmetrical. Stepping OUT from the middle makes the wall
     * read as built rather than tiled, and it stays symmetrical at any
     * width.
     */
    g.fillStyle = '#0d1c2b';
    var merW = 54, merGap = 96, mid = FPV_W / 2 - merW / 2;
    var merN = Math.ceil((FPV_W / 2 + FPV_BLEED) / merGap) + 1;
    for (var k = -merN; k <= merN; k++)
      g.fillRect(mid + k * merGap, FPV_H * 0.9, merW, FPV_H * 0.1 + 20);
    g.strokeStyle = 'rgba(255,255,255,.07)';
    g.beginPath(); g.moveTo(-FPV_BLEED, FPV_H * 0.9); g.lineTo(FPV_W + FPV_BLEED, FPV_H * 0.9); g.stroke();

    /* AND THE FRONT CROSSING THE WALL. Over the merlons, because it is
       going over them -- a dust wash that stopped at the parapet would be
       a front that politely broke against it. */
    if (nuke && nuke.hit > 0) {
      var dw = g.createLinearGradient(0, FPV_H * 0.58, 0, FPV_H);
      dw.addColorStop(0, 'rgba(206,152,88,0)');
      dw.addColorStop(1, 'rgba(226,170,104,' + (0.5 * nuke.hit).toFixed(3) + ')');
      g.fillStyle = dw;
      g.fillRect(-FPV_BLEED, FPV_H * 0.58, FPV_W + FPV_BLEED * 2, FPV_H * 0.42 + 20);
    }
    g.restore();   /* end of the field; everything below turns with you */
    fpvTurret(g);

    /* TAKING DAMAGE, over everything: the wash covers the parapet too --
       a red flash behind the furniture reads as something happening out
       in the field, not to you. */
    if (fpvFlash > 0) {
      g.fillStyle = 'rgba(192,57,43,' + (0.42 * fpvFlash).toFixed(3) + ')';
      g.fillRect(-20, -20, FPV_W + 40, FPV_H + 40);
    }

    /*
     * AND THE LIGHT OF THE DETONATION, over the world for the same reason
     * -- it washes the parapet because it is out there, not on the glass.
     *
     * REDUCED MOTION GETS A GENTLER ONE RATHER THAN NONE. The red wash of
     * a hit is kept at full strength for that player because it is the
     * only signal that the wall is being hurt; this one is not carrying
     * any information the modal did not already give them in words, and a
     * near-white strobe is exactly the thing somebody asking for less
     * movement is asking to be spared. So it is softened, not removed:
     * they still see the sky light up.
     */
    if (nuke && nuke.flash > 0) {
      var nf = nuke.flash * (FPV_REDUCED ? 0.30 : 0.92);
      g.fillStyle = 'rgba(255,244,214,' + nf.toFixed(3) + ')';
      g.fillRect(-20, -20, FPV_W + 40, FPV_H + 40);
    }

    /*
     * THE SHELL GOES OVER THE FLASH. The world washes red when the wall
     * is hit; the armour you are sitting in does not, which is what makes
     * the flash read as something happening OUT THERE rather than as a
     * filter over the whole picture.
     */
    fpvViewport(g);

    /* THE READOUT GOES OVER EVERYTHING, including the plate -- it reads
       as instruments on the shell rather than as a label floating in the
       field. Rendered under the flash, the wall number was tinted red at
       exactly the moment the wall number matters most. */
    fpvHud(g);
    g.setTransform(fpvSX, 0, 0, fpvSY, 0, 0);
  }

  /**
   * The turret, seen from behind, pointing at what it is aiming at.
   *
   * REPORTED: "the turret moves like the hand on a clock. It does not
   * project a realistic angle or match the angle the bullets are flying
   * at."
   *
   * BOTH HALVES WERE THE SAME MISTAKE. The barrel was a rectangle rotated
   * in the PICTURE PLANE about a pivot below the frame -- which is exactly
   * a clock hand, and is not what a gun pointing away from you does. A
   * real one foreshortens: aimed up the middle you see almost none of it
   * because it points away, and aimed off to one side it lies across the
   * view.
   *
   * So the barrel is no longer rotated at all. It is a line in the WORLD
   * from the mount to a point at (lat, depth), projected -- which is the
   * same fpvRay() the bolts fly along, so the fire leaves the muzzle in
   * the direction the gun is actually pointing. One line, two users, and
   * they cannot disagree.
   *
   * TAPERED, because perspective: the breech is beside you and the muzzle
   * is out in the field, so the far end is narrower. That taper is the
   * foreshortening you actually read, more than the angle is.
   */
  /**
   * The armoured shell you are sitting in, and the slot you see out of.
   *
   * REQUESTED: "the tower is not just an open air platform with the
   * turret on top. The turret sits inside of a modern shell with a
   * viewport. The lip should not just be on the bottom, it should be on
   * the left/right/top with a stylized shape for the view with nice
   * angles to make it look modern and edgy... make it feel like you're
   * sitting inside of a war machine in a reinforced armored tower."
   *
   * DRAWN AS THE NEGATIVE OF THE APERTURE. The armour is one fill with
   * the 'evenodd' rule -- the whole canvas, minus the slot -- so the
   * plate is whatever the slot is not and the two can never disagree
   * about where the edge is. Adding four separate bars would leave seams
   * at the corners and would not take an angled shape at all.
   *
   * THE SHAPE IS AN OCTAGON, not a rectangle: cut corners are what make
   * armour read as armour rather than as a picture frame, and they are
   * the whole of the "angular" the request asked for. The bottom edge
   * dips around the mantlet, so the barrel comes out THROUGH the shell
   * rather than in front of it.
   */
  function fpvViewport(g) {
    var L = FPV_W * 0.035, R = FPV_W - L;
    /*
     * THE BOTTOM LIP IS THE DEEP ONE, because that is where the readout
     * went: "the stats should go along the bottom lip of the viewport,
     * not the top." It is the better side for it -- a gunner's
     * instruments sit under the slot, not over it, and the top of the
     * view is where the horizon and the far end of the field are.
     *
     * The slot keeps the same height; the depth simply moved from one
     * side to the other.
     */
    var T = FPV_H * 0.085, B = FPV_H * 0.84;
    var cx = FPV_W * 0.10, cy = FPV_H * 0.17;    /* corner cuts */
    /* The dip is shallower now: it has to clear the instrument row below
       it rather than reach down into it. */
    var mW = FPV_W * 0.17, mH = FPV_H * 0.055;   /* the mantlet dip */

    /*
     * NO beginPath() IN HERE. It is used twice as a SUBPATH -- once after
     * the outer rectangle, for the evenodd cut -- and starting a new path
     * inside it threw that rectangle away, so the fill painted the slot
     * instead of the surround and the whole view went black. Each caller
     * opens its own path.
     */
    function aperture() {
      g.moveTo(L + cx, T);
      g.lineTo(R - cx, T);
      g.lineTo(R, T + cy);
      g.lineTo(R, B - cy);
      g.lineTo(R - cx * 0.55, B);
      /* the dip the barrel passes through */
      g.lineTo(FPV_W / 2 + mW, B);
      g.lineTo(FPV_W / 2 + mW * 0.62, B + mH);
      g.lineTo(FPV_W / 2 - mW * 0.62, B + mH);
      g.lineTo(FPV_W / 2 - mW, B);
      g.lineTo(L + cx * 0.55, B);
      g.lineTo(L, B - cy);
      g.lineTo(L, T + cy);
      g.closePath();
    }

    /* THE PLATE. Outer rectangle plus the aperture, filled evenodd, so
       only the surround is painted and the view is untouched. */
    g.save();
    g.beginPath();
    g.rect(-40, -40, FPV_W + 80, FPV_H + 80);
    aperture();   /* a second subpath on the same path: the hole */
    var plate = g.createLinearGradient(0, 0, 0, FPV_H);
    plate.addColorStop(0,    '#16222e');
    plate.addColorStop(0.45, '#0e1a25');
    plate.addColorStop(1,    '#070e16');
    g.fillStyle = plate;
    g.fill('evenodd');
    g.restore();

    /* THE BEVEL. Light along the top of the slot and dark along the
       bottom, so the plate reads as having thickness. Symmetric left to
       right, because a slot is. */
    g.beginPath(); aperture();
    g.strokeStyle = 'rgba(150,185,210,.26)'; g.lineWidth = 2.5; g.stroke();
    g.beginPath(); aperture();
    g.strokeStyle = 'rgba(0,0,0,.55)'; g.lineWidth = 1; g.stroke();

    /*
     * THE SHELL LIGHTS WHEN THE WALL IS BRACED.
     *
     * REQUESTED alongside the barrel: "the viewport should glow to mirror
     * the wall reinforcement." Same amber, because it is the same fact --
     * #rg-wall.rg-fortified already wears it on the flat field, and the
     * condition behind it is the same one, so the two cannot disagree
     * about whether the wall is braced.
     *
     * ON THE RIM, NOT OVER THE VIEW. The slot is what you are looking
     * through; washing it amber would tint the whole field. The armour
     * around it is free to glow, and that is where you feel a thing you
     * are sitting inside.
     */
    var fort = fpvFortify();
    if (fort > 0) {
      g.save();
      g.shadowColor = FPV_AMBER;
      g.shadowBlur = 30 * fort;
      g.strokeStyle = 'rgba(255,204,68,' + (0.55 * fort).toFixed(3) + ')';
      g.lineWidth = 3;
      g.beginPath(); aperture(); g.stroke();
      g.beginPath(); aperture(); g.stroke();
      g.restore();
    }

    /*
     * PANEL SEAMS AND BOLTS, mirrored about the centre. They are what
     * stop the surround reading as a flat mask: an armoured box is made
     * of plates, and plates have joins and fasteners.
     */
    g.strokeStyle = 'rgba(255,255,255,.055)'; g.lineWidth = 1;
    [-1, 1].forEach(function (sgn) {
      var ex = FPV_W / 2 + sgn * FPV_W * 0.5;
      g.beginPath();
      g.moveTo(ex, 0);
      g.lineTo(FPV_W / 2 + sgn * (L + cx) * 0.98, T * 0.55);
      g.stroke();
      g.beginPath();
      g.moveTo(FPV_W / 2 + sgn * FPV_W * 0.30, 0);
      g.lineTo(FPV_W / 2 + sgn * FPV_W * 0.30, T);
      g.stroke();
    });
    g.fillStyle = 'rgba(190,215,235,.16)';
    for (var i = 0; i < 9; i++) {
      var t = i / 8;
      var bxp = L + cx * 0.4 + (R - L - cx * 0.8) * t;
      g.beginPath(); g.arc(bxp, T * 0.46, 2.6, 0, Math.PI * 2); g.fill();
    }
    [-1, 1].forEach(function (sgn) {
      for (var j = 0; j < 4; j++) {
        var yy = T + cy * 0.5 + (B - T - cy) * (j / 3);
        g.beginPath();
        g.arc(FPV_W / 2 + sgn * (FPV_W / 2 - L * 0.46), yy, 2.6, 0, Math.PI * 2);
        g.fill();
      }
    });

    /* THE MANTLET the barrel comes through, sitting in the dip. A rounded
       block so the slot does not simply stop at a straight edge. */
    var my2 = B + mH * 0.1;
    g.fillStyle = '#101d29';
    g.beginPath();
    g.moveTo(FPV_W / 2 - mW * 1.05, FPV_H + 20);
    g.lineTo(FPV_W / 2 - mW * 0.95, my2);
    g.quadraticCurveTo(FPV_W / 2, my2 - mH * 0.55, FPV_W / 2 + mW * 0.95, my2);
    g.lineTo(FPV_W / 2 + mW * 1.05, FPV_H + 20);
    g.closePath();
    g.fill();
    g.strokeStyle = 'rgba(150,185,210,.18)'; g.lineWidth = 2; g.stroke();
  }

  function fpvTurret(g) {
    /* Dead centre: the barrel is your eyeline, not something beside you. */
    var bx = FPV_W * FPV_GUN_X, by = FPV_H * FPV_GUN_Y;
    var mz = fpvMuzzle();
    var mx = mz.x, my = mz.y;

    var dx = mx - bx, dy = my - by;
    var len = Math.sqrt(dx * dx + dy * dy) || 1;
    var nx = -dy / len, ny = dx / len;        /* across the barrel */
    /* TEN TO ONE, not three. The near end is the breech a foot from your
       face; the far end is the mouth, out in the field. */
    var wNear = FPV_BREECH_W, wFar = Math.max(7, FPV_BREECH_W * 0.14 * (0.45 + 0.55 * mz.s));

    /*
     * ONE TAPERED BODY, SHADED ACROSS ITS WIDTH. Nothing else.
     *
     * It was briefly built out of cross-sections -- a fume extractor, a
     * band, a rimmed mouth, each an ellipse square to the axis. That is
     * how a barrel is actually shaped and it read as a STACK OF
     * ELLIPSES: at this size the rings are a large fraction of the
     * barrel's length, so they stop being detail on a tube and become
     * the tube. Reverted to the plain wedge, which was better.
     *
     * WHAT STAYS FROM THAT ATTEMPT IS THE SHADING. The wedge used to
     * carry a highlight stroked down ONE edge, which is the asymmetry
     * that was reported -- "not symmetrical with a line on the right
     * side". A cylinder is lit symmetrically about its axis: dark at
     * both silhouette edges, bright along the centre line. That is a
     * gradient ACROSS the barrel, it costs nothing, and it is the one
     * piece of the 3D attempt that was an improvement.
     */
    var body = g.createLinearGradient(bx - nx * wNear, by - ny * wNear,
                                      bx + nx * wNear, by + ny * wNear);
    body.addColorStop(0.00, '#091420');
    body.addColorStop(0.18, '#15293c');
    body.addColorStop(0.50, '#24445e');
    body.addColorStop(0.82, '#15293c');
    body.addColorStop(1.00, '#091420');

    function barrelPath() {
      g.beginPath();
      g.moveTo(bx + nx * wNear, by + ny * wNear);
      g.lineTo(mx + nx * wFar,  my + ny * wFar);
      g.lineTo(mx - nx * wFar,  my - ny * wFar);
      g.lineTo(bx - nx * wNear, by - ny * wNear);
      g.closePath();
    }

    barrelPath();
    g.fillStyle = body; g.fill();
    g.strokeStyle = 'rgba(0,0,0,.5)'; g.lineWidth = 1.5; g.stroke();

    /*
     * A VOLLEY IS IN THE METAL. The glow is proportional to the volley's
     * own power -- a +25% barely warms and a +100% is lit -- and it is
     * drawn as a wash over the body plus a halo around it, in the amber
     * the countdown bar on the shelf is already using.
     *
     * The pulse is on the breach rhythm, the one period this view
     * already has, so nothing in the picture beats to its own time.
     */
    var boost = fpvBoost();
    if (boost > 0) {
      var pulse = 0.82 + 0.18 *
        (Math.sin((fpvLast % FPV_BREACH_MS) / FPV_BREACH_MS * Math.PI * 2) + 1) / 2;
      var lit = boost * pulse;
      g.save();
      barrelPath();
      g.globalCompositeOperation = 'lighter';
      g.fillStyle = 'rgba(255,204,68,' + (0.30 * lit).toFixed(3) + ')';
      g.fill();
      g.restore();
      /* The halo, outside the metal. */
      g.save();
      g.shadowColor = FPV_AMBER;
      g.shadowBlur = 26 * lit;
      g.strokeStyle = 'rgba(255,204,68,' + (0.75 * lit).toFixed(3) + ')';
      g.lineWidth = 2;
      barrelPath(); g.stroke();
      barrelPath(); g.stroke();      /* twice: the blur compounds */
      g.restore();
    }

    /* The mouth: one line square to the barrel, which is all it needs.
       An ellipse here was the first of the stack. */
    g.strokeStyle = 'rgba(255,255,255,.20)';
    g.lineWidth = Math.max(1, 2 * mz.s);
    g.beginPath();
    g.moveTo(mx + nx * wFar, my + ny * wFar);
    g.lineTo(mx - nx * wFar, my - ny * wFar);
    g.stroke();
  }





  var fieldEl   = document.getElementById('rg-field');
  var towerEl   = document.getElementById('rg-tower-icon');
  var TRACERS = (function () {
    if (!tracersEl || !fieldEl || !window.matchMedia) return false;
    if (window.matchMedia('(max-width:560px)').matches) return false;
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return false;
    // A coarse pointer is a touch device however wide the viewport claims to be.
    if (window.matchMedia('(pointer: coarse)').matches) return false;
    return true;
  })();
  /*
   * Where the shot leaves the Tower. Measured off the icon rather than hard
   * coded: it was 40px because the icon was 26px wide at left:14px, and the
   * icon is twice that on a browser now -- a constant would have tracers
   * starting in the middle of the tower.
   */
  var liveTracers = 0, flashTimer = 0;
  function muzzleX() {
    if (!towerEl || !fieldEl) return 40;
    return towerEl.getBoundingClientRect().right - fieldEl.getBoundingClientRect().left;
  }
  function tracer(posPct) {
    // Capped: past a certain density they stop reading as individual shots and
    // only cost paint, so a heavy wave draws a burst, not one per attacker.
    if (!TRACERS || liveTracers >= 10) return;
    var w = fieldEl.clientWidth;
    if (!w) return;
    var mx = muzzleX();
    var dx = (w * posPct / 100) - mx;
    if (dx <= 0) return;              // already past the muzzle; nothing to draw
    var t = document.createElement('i');
    t.className = 'rg-tracer';
    t.style.left = mx + 'px';
    t.style.setProperty('--rg-dx', dx + 'px');
    liveTracers++;
    t.addEventListener('animationend', function () {
      if (t.parentNode) t.parentNode.removeChild(t);
      liveTracers--;
    });
    tracersEl.appendChild(t);
    if (towerEl) {
      towerEl.classList.add('rg-firing');
      clearTimeout(flashTimer);
      flashTimer = setTimeout(function () { towerEl.classList.remove('rg-firing'); }, 90);
    }
  }
  // A finished run leaves nothing hanging in the air.
  function tracersClear() {
    if (!tracersEl) return;
    while (tracersEl.firstChild) tracersEl.removeChild(tracersEl.firstChild);
    liveTracers = 0;
    if (towerEl) towerEl.classList.remove('rg-firing');
  }

  /* ---- The cacophony. Crypt Crawl's weapon sounds, reused from audio/sounds/.
     Each guardian fires THEIR OWN weapon -- a wall of pistols sounds different
     from a wall of launchers -- and the unarmed swing fists, so an empty Armory
     is AUDIBLE before the counter is read. Cosmetic: never touches the sim. ---- */
  var UNARMED_SFX = ['fist','melee','tacticalkatana'];
  var sfxOn = true, sfxPool = {}, sfxCursor = 0;
  /*
   * ONE MULTIPLIER OVER THE WHOLE BANK -- effects were overpowering the music.
   *
   * Applied here at playback rather than by editing the eleven per-sound
   * numbers at the call sites, and rather than re-mastering the mp3s. Those
   * numbers are a balance tuned by ear -- machine-gun fire against a death cry
   * against the wave cue -- and rewriting them by hand would lose that
   * relationship the first time one got rounded differently. Scaling at the
   * single point they all pass through keeps every sound in exactly the same
   * place relative to the others and moves the bank as a unit, so this is one
   * number to turn if it is still not right.
   *
   * EFFECTS ONLY. Music is a separate channel with its own mute and its own
   * slider, precisely so the two can be judged against each other, and nothing
   * here may touch it.
   *
   * Worth knowing if this gets revisited: the source files are NOT level
   * matched -- measured mean volume runs from machinegun at -5.0 dB to fist at
   * -22.0 dB, a 17 dB spread, while both play at gain 0.09. So how loud the
   * wall sounds still depends on what the garrison is holding, and a wall of
   * machine guns is the loudest case in the game. Fixing THAT means per-sample
   * compensation, not a global trim like this one.
   */
  var SFX_GAIN = 0.75;
  /*
   * -------------------------------------------------------------------
   * THE SOUND BANK IS BOUNDED. IT USED NOT TO BE, AND IT KILLED A TAB.
   * -------------------------------------------------------------------
   * REPORTED: "It started kicking at wave 25 the first time. The 2nd
   * time, exactly at the same point, Wave 25." Safari's own "A problem
   * repeatedly occurred" -- the tab being killed -- on an iPhone, with
   * 246Mbps and 6ms latency, so not the connection he was asked about.
   *
   * MEASURED IN HIS OWN RESUMED RUN: 31 audio objects live, 10 distinct
   * effects at three copies each plus the music track. These are not
   * blips -- artillery is 145KB, demolition 131KB, flamethrower 121KB,
   * several seconds apiece, and preload:'auto' means every copy is
   * fetched and DECODED up front. Decoded PCM is roughly 350KB per
   * second per clip, so three copies of a dozen weapons is tens of
   * megabytes of audio sitting next to two canvases on a phone.
   *
   * WHY IT LANDS ON AN EXACT WAVE. A bank is only built the first time
   * a weapon actually fires. A big varied garrison works through its
   * weapon types as it sorties, so the banks accumulate wave by wave and
   * the ceiling is crossed at the same point every run -- which is what
   * "exactly at the same point, Wave 25" is describing, and why a
   * reload could never help. It is also why it is him: a realm with
   * three weapon types never builds more than three banks. His realm
   * got its 38 NFTs back today, and a bigger realm carries more kinds
   * of gun.
   *
   * Chrome never complained, which is the trap -- it has no such
   * ceiling, so the whole thing is invisible on a desktop.
   *
   * TWO COPIES, NOT THREE, and never more than SFX_MAX_BANKS of them.
   * Two still overlaps: sfxVolley() spaces its shots 70ms apart, and the
   * only thing lost is a third simultaneous firing of the SAME weapon.
   * Past the cap the least-recently-used bank is dropped -- rebuilding
   * it later costs a fetch from cache, which is a beat of silence rather
   * than a dead tab.
   * -------------------------------------------------------------------
   */
  var SFX_COPIES    = 2;
  var SFX_MAX_BANKS = 10;
  var sfxOrder = [];          /* bank names, least recently used first */

  function sfxTouch(name) {
    var at = sfxOrder.indexOf(name);
    if (at !== -1) sfxOrder.splice(at, 1);
    sfxOrder.push(name);
  }
  function sfxEvict() {
    while (sfxOrder.length > SFX_MAX_BANKS) {
      var old = sfxOrder.shift();
      var bank = sfxPool[old];
      if (!bank) continue;
      for (var i = 0; i < bank.list.length; i++) {
        /* Paused and let go. The src is deliberately NOT blanked: that
           fires an 'error' on the element, which is the trap musicLoad()
           documents a few hundred lines down. Dropping the last
           reference is what frees the decoded audio. */
        try { bank.list[i].pause(); } catch (e) {}
      }
      delete sfxPool[old];
    }
  }

  function sfxLoad(name) {
    if (sfxPool[name]) { sfxTouch(name); return sfxPool[name]; }
    var pool = [];
    for (var i = 0; i < SFX_COPIES; i++) {
      var a = new Audio('audio/sounds/' + name + '.mp3');
      // Cosmetic -- sfxPlay() sets the real volume on every play. Scaled anyway
      // so a preloaded element is never briefly louder than the bank.
      a.preload = 'auto'; a.volume = 0.10 * SFX_GAIN; pool.push(a);
    }
    sfxPool[name] = { list: pool, i: 0 };
    sfxTouch(name);
    sfxEvict();
    return sfxPool[name];
  }
  function sfxPlay(name, vol) {
    if (!sfxOn) return;
    var p = sfxLoad(name), a = p.list[p.i];
    p.i = (p.i + 1) % p.list.length;
    // Clamped: volume outside 0..1 throws, and a future call site passing
    // something bolder than 0.34 should quietly cap rather than kill the sound.
    var v = Math.max(0, Math.min(1, (vol === undefined ? 0.10 : vol) * SFX_GAIN));
    try { a.currentTime = 0; a.volume = v; a.play().catch(function () {}); } catch (e) {}
  }
  /*
   * THE SOUND IS THE GUARDIAN'S OWN WEAPON, and only fires when they do.
   *
   * It used to draw at random from a bank of every weapon in the game, so the
   * wall made noises for guns nobody was carrying. Now each shot is the actual
   * weapon of the guardian taking it -- a Machine Gun sounds like a machine gun
   * and a bare-handed guardian sounds like fists -- which also means the
   * cacophony tells you what your army is actually holding.
   *
   * Shooters rotate through the garrison so the volley is not always the same
   * two guardians, and the count is still capped: enough to read as a firefight
   * without being unlistenable.
   */
  function sfxVolley() {
    if (!sfxOn || !S.garrison.length) return;
    var shots = Math.min(2, Math.max(1, Math.ceil(S.garrison.length / 3)));
    for (var i = 0; i < shots; i++) {
      var g = S.garrison[(S.fireIdx + i) % S.garrison.length];
      var name = g.w > 0 ? gearSfx(g.wn) : UNARMED_SFX[(sfxCursor++) % UNARMED_SFX.length];
      if (!name) name = UNARMED_SFX[0];
      (function (n, d) { setTimeout(function () { sfxPlay(n, 0.10); }, d); })(name, i * 70);
    }
    S.fireIdx = (S.fireIdx + shots) % S.garrison.length;
  }

  /* ---- Music. Separate channel from the weapon effects, deliberately: the
     whole reason it is here is to hear one against the other. Autoplay policy
     is satisfied because nothing starts before the Begin button. ---- */
  var TRACKS = <?php echo json_encode($rg_tracks); ?>;
  var music = null, musicOn = true, trackIdx = 0, musicVol = 0.70;

  function musicLoad(i) {
    if (!TRACKS.length) return;
    var was = music && !music.paused;
    // Pause the outgoing track but do NOT blank its src: clearing src fires an
    // 'error' on the old element, and its handler used to null the shared
    // `music` reference -- which by then pointed at the NEW track. Switching
    // tracks silently killed playback. The handler below now checks identity,
    // so a late event from a discarded element cannot touch the current one.
    if (music) music.pause();
    trackIdx = i % TRACKS.length;
    var a = new Audio(TRACKS[trackIdx].url);
    // NOT loop: one track on repeat meant only ever hearing one of the two.
    // Playing to the end and advancing turns them into a playlist.
    a.loop = false;
    a.addEventListener('ended', function () { if (music === a) { musicLoad(trackIdx + 1); if (music) music.play().catch(function () {}); } });
    a.volume = musicVol;
    // A missing or unplayable track must not take the game with it.
    a.addEventListener('error', function () { if (music === a) music = null; });
    music = a;
    // Keep the picker showing what is actually playing -- the playlist advances
    // on its own, so the dropdown was lying about the current track.
    if (trackSel) trackSel.value = String(trackIdx);
    if (was && musicOn) music.play().catch(function () {});
  }
  function musicStart() {
    if (!TRACKS.length || !musicOn) return;
    if (!music) musicLoad(trackIdx);
    if (music) music.play().catch(function () {});
  }
  function musicStop() { if (music) music.pause(); }

  /*
   * Pre-flight the avatars. Each candidate is loaded once at page open; only
   * the ones that actually decode make it into VERIFIED. Doing it here rather
   * than server-side keeps the page free of eighty HEAD requests, and it warms
   * the browser cache as a side effect, so verified faces appear instantly.
   *
   * The horde is frozen from VERIFIED when a siege begins, so faces cannot
   * reshuffle mid-run as stragglers resolve. If nothing verifies, foes render
   * as plain markers -- an anonymous attacker beats a row of identical skulls.
   */
  CANDIDATES.forEach(function (c) {
    var im = new Image();
    im.onload  = function () { if (im.naturalWidth > 0) VERIFIED.push(c); };
    im.onerror = function () {};   // silently dropped
    im.src = c.img;
  });

  var foeSeq = 0, unitSeq = 0;
  // One element per foe/unit, kept for its lifetime -- see render().
  var foeNodes = {}, unitNodes = {};
  function foeIdentity(f) {
    if (!HORDE.length) return { name:'A raider', img:'' };   // plain marker, never a skull
    return HORDE[f.id % HORDE.length];
  }
  function escAttr(s) {
    return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;')
                    .replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }
  function log(msg, bad) {
    logEl.innerHTML = (bad ? '<b>' + msg + '</b>' : msg) + '<br>' +
      logEl.innerHTML.split('<br>').slice(0, 2).join('<br>');
  }

  /*
   * TUNING NOTE, from the first real playtest.
   *
   * The complaint was "I upgrade a little and the wave disappears -- I'm not
   * inclined to deploy more." The cause was not that the defense was too
   * strong. It was SPACING: foes were spawned 7-13 apart, so a 25-strong wave
   * strung out over 340 units of approach and arrived roughly one every two and
   * a half seconds. A single-target volley kills one in well under a second, so
   * the Tower never once fell behind. No mass, no leaks, nothing to react to.
   *
   * They now arrive as a COLUMN. Spacing is a third of what it was, so the wave
   * reaches the wall faster than one gun can chew through it, and the pressure
   * comes from being outnumbered rather than from any single attacker being
   * tough. That is where the frenetic part of a tower defense actually lives.
   */
  /*
   * HOW LONG A WAVE TAKES, AND WHY IT IS THESE FOUR NUMBERS.
   *
   * REPORTED: "a decent player is going about 80 rounds and that is taking
   * over an hour... I'd rather have more players than a long grind that
   * gets abandoned."
   *
   * MEASURED, in realm-guardians-balance.js: waves 1 to 80 came to 83
   * minutes, which matches the report. The time was NOT dead air -- only
   * 6% of a late wave had fewer than three attackers on the field. It was
   * BODY COUNT. Wave 80 sent 144 attackers at a field that only ever holds
   * about 33 at once, so the other 111 were queued behind the horizon
   * walking in, and the Tower's damage over a wave came out almost exactly
   * equal to the horde's total health -- the queue and the chewing were
   * binding at the same time.
   *
   * SO: HALF THE BODIES, the Tower firing less often to match, and each
   * one that gets through hitting the wall half again as hard. The wall
   * takes the same punishment over a wave as it always did -- that is the
   * number that was held fixed while everything else was swept -- and the
   * wave is over in about two thirds of the time.
   *
   * EACH ATTACKER IS EXACTLY AS TOUGH AS IT WAS, and that is a correction,
   * not an omission. The first attempt made them 30% tougher and the Tower
   * 20% faster, on the reasoning that a thinner horde needs more weight
   * behind it. Averaged over forty seeds per wave, that tuning did not
   * hold the pressure at all -- it BACK-LOADED it. Waves up to 50 took
   * essentially no damage while waves 60 to 80 took three to five times
   * what they used to. The single-seed number that made it look correct
   * (98%) was two opposite errors cancelling in a sum.
   *
   * The reason is one line of arithmetic: shots needed to clear a wave go
   * as bodies x toughness, and shots available go as the wave's LENGTH
   * over the firing interval -- and the length is itself proportional to
   * the bodies. The bodies cancel, so the leak rate is set by toughness x
   * interval and NOTHING ELSE. Hold that product and the fight is the
   * fight it always was; move it, and the shortfall lands all at once at
   * whatever wave the Tower stops keeping up.
   *
   * WHAT IT COSTS, stated plainly because it was weighed and not
   * overlooked: the horde is thinner on screen, about 10.8 attackers at
   * once against 13.1. Being outnumbered is where the frenetic part
   * lives, so that is the trade, and nothing in the sweep held the clock,
   * the pressure AND the crowd at the same time.
   *
   * WHAT IS DELIBERATELY UNTOUCHED: the wave ladder and `start = power/5`.
   * A wave number still means what it always meant, so "waves held" is on
   * the same scale and the monthly board stays comparable.
   */
  var WAVE_BODIES = 0.5;   /* of the bodies a wave used to send */
  var TOWER_EVERY = 8;     /* ticks between Tower shots. Was 6 */
  var LEAK_MUL    = 1.5;   /* what one getting through now costs the wall */

  function buildWave(n) {
    /* Never below four: a wave of one or two is not a wave, and the floor
       only ever binds in the opening rounds of a realm with no power. */
    var q = [], count = Math.max(4, Math.round((4 + Math.floor(n * 1.75)) * WAVE_BODIES));
    for (var i = 0; i < count; i++) {
      var tough = n >= 3 && rand() < 0.16 + n * 0.015;
      var hp = (tough ? 24 : 10) + n * 4;
      q.push({ id:foeSeq++, hp:hp, max:hp,
               speed:(tough ? 0.24 : 0.38) + n * 0.006,
               // Tight. This one number is the difference between a siege and
               // a queue.
               pos:100 + i * (2.2 + rand() * 1.8), tough:tough });
    }
    return q;
  }

  function startWave() {
    S.wave++;
    S.foes = buildWave(S.wave);
    el.status.textContent = 'Wave ' + S.wave + ' incoming';
    log('Wave ' + S.wave + ' approaches &mdash; ' + S.foes.length + ' of them.');
    /*
     * Crypt Crawl's last-stand cue, announcing the wave. It is the one moment
     * in a run that deserves a sound of its own: the wall has held, the field
     * is briefly empty, and the next lot are coming. Louder than the weapon
     * chatter (0.20 against 0.09-0.16) because it fires roughly once a minute
     * rather than several times a second, and it has to carry over a wall
     * already firing.
     *
     * Cosmetic, like every other cue -- sfxPlay is a no-op when effects are
     * muted, and nothing here touches the simulation.
     */
    sfxPlay('laststand', 0.20);
  }

  function step() {
    /*
     * PAUSED. Gated here rather than by clearing the interval, so there is
     * exactly one timer for the life of a run and no way to start a second by
     * resuming twice. A no-op every 100ms costs nothing next to the running
     * game, and a hidden tab is throttled by the browser anyway.
     *
     * S.tick does not advance while paused, so the action log -- which is
     * [tick, action] pairs -- replays identically whether the player paused or
     * not. Pause is invisible to a server verifying the run.
     */
    if (S.paused) return;
    S.tick++;
    // Snapshot on a tick count rather than a wall clock, so a paused or
    // backgrounded siege is not writing rows while nothing is happening.
    if (S.tick % SAVE_EVERY === 0) saveRun();
    if (S.boostFor > 0) S.boostFor--;

    /*
     * PRODUCTION, AND THE BARS THAT REPORT IT.
     *
     * A bar completes when something ARRIVES, and not before. Every one of
     * these lines used to reset its timer whether or not it had produced
     * anything, so a full cache still showed a bar sweeping to 100% over and
     * over -- animation standing in for activity, and the one place a player
     * looks to answer "is this location doing anything for me?" was answering
     * yes while the answer was no.
     *
     * Blocked lines now HOLD at full instead of cycling. That is honest twice
     * over: the bar is not lying about output, and a stalled bar is a visible
     * signal that a cap is the thing limiting you -- which is exactly when the
     * Upgrade button underneath it is worth pressing. Holding at the threshold
     * also means production resumes the instant room appears, with no partial
     * timer lost.
     *
     * `produce()` takes the line's timer, its rate, and a function that returns
     * true when it actually delivered. One rule, six lines, no chance of a
     * seventh being added that quietly cycles on empty.
     */
    function produce(key, rate, deliver) {
      if (S.prod[key] < rate) S.prod[key]++;
      if (S.prod[key] >= rate) {
        if (deliver()) {
          S.prod[key] = 0;
          // Only on the tick a Rush armed, and only for a line that actually
          // DELIVERED -- a capped line was told to hurry and produced nothing,
          // and lighting it up would be the same lie the old bars told.
          if (S.rushPending) flashLoc(key);
        } else {
          S.prod[key] = rate;   // held: full, and waiting on space
        }
      }
    }

    // A raw recruit: no kit until the Armory can issue some.
    produce('barracks', barracksRate(), function () {
      if (S.reserve.length >= reserveCap()) return false;
      S.reserve.push({ w:0, wn:'', a:0, an:'' });
      return true;
    });
    /*
     * The Armory forges BOTH. It was producing weapons only, so armor was
     * whatever the cache started with and then gone for good -- reported as
     * "the armory doesn't seem to be generating armor, only weapons".
     * Armor comes slower than weapons, which is what keeps it a resource worth
     * spending carefully rather than a permanent second health bar.
     */
    // Forged gear rolls its tier from the realm's own drop table.
    produce('armory', armoryRate(), function () {
      if (S.wpool.length >= weaponCap()) return false;
      poolIn(S.wpool, catPick(REALM.wcat, rollTier()), weaponCap());
      return true;
    });
    produce('forge', forgeRate(), function () {
      if (S.apool.length >= armorCap()) return false;
      poolIn(S.apool, catPick(REALM.acat, rollTier()), armorCap());
      return true;
    });
    produce('factory', factoryRate(), function () {
      if (S.items.length >= itemCap()) return false;
      var ni = rollItem();
      if (!ni) return false;
      S.items.push(ni);
      return true;
    });
    // The Mine has no cap, so its bar was always honest and stays a plain timer.
    produce('mine', mineRate(), function () { S.carbon += L('mine'); return true; });
    // The Portal is a COOLDOWN, not a production line: full means Strike is
    // ready, and it already held there rather than cycling.
    if (S.prod.portal < portalRate()) S.prod.portal++;
    // The Crypt is the same shape: it prepares a guardian and waits to be
    // asked. It fills whether or not anyone is dead, so a loss late in a run
    // is not also a wait -- the Crypt has been standing ready.
    if (S.prod.crypt < cryptRate()) S.prod.crypt++;
    // One tick only. Every line has now had its chance to deliver.
    S.rushPending = false;

    /*
     * THE BARRACKS FEEDS THE TOWER BY ITSELF.
     *
     * Playtest: "I can't click fast enough to knock them back or stop them
     * destroying my wall." That was a design fault, not a difficulty one. Every
     * replacement defender needed its own click, so at high waves the game was
     * bounded by clicking speed rather than by judgement -- and no tower defense
     * is fun when it is a clicking exercise.
     *
     * The user's own spec said this from the start: "The tower keeps deploying a
     * garrison from the barracks." Reinforcement is automatic now, paced by
     * Barracks level, and the player's clicks go where decisions actually live:
     * sorties, fortifies, resurrections and upgrades.
     *
     * It also makes the balance model honest -- it always assumed a full
     * garrison, which by hand was unachievable.
     */
    S.prod.reinforce++;
    if (S.prod.reinforce >= reinforceRate()) {
      S.prod.reinforce = 0;
      if (S.reserve.length && S.garrison.length < garrisonCap()) {
        S.garrison.push(equip(S.reserve.shift()));
      }
      /*
       * THE QUARTERMASTER. The cache's missing consumer.
       *
       * Armor DEGRADES on every breach (S.garrison[best].a--) and nothing ever
       * replaced it, so a wall wore down to bare while the cache watched. On a
       * realm that arrives fully equipped this was the whole problem: equip()
       * only fills EMPTY slots, every soldier already had kit, and so a cache of
       * 159 weapons and 114 armor had literally nobody to go to -- the Armory
       * sat capped-out and idle for the entire run, and issuing gear could never
       * drain it because there were more pieces than there were soldiers.
       *
       * So the wall is re-kitted from the cache as it wears: worn armor is
       * replaced, and a guardian carrying worse than the cache holds trades up.
       * One piece per pass, on the reinforcement tick, so it is a steady draw
       * rather than a lump -- and it only ever fires when the cache genuinely
       * holds something better than what is being worn.
       */
      var worst = -1, worstA = Infinity;
      for (var g2 = 0; g2 < S.garrison.length; g2++) {
        if (S.garrison[g2].a < worstA) { worstA = S.garrison[g2].a; worst = g2; }
      }
      if (worst >= 0) upgradeFrom(S.garrison[worst], 'a', 'an', S.apool);
      var worstW = -1, worstWl = Infinity;
      for (var g3 = 0; g3 < S.garrison.length; g3++) {
        if (S.garrison[g3].w < worstWl) { worstWl = S.garrison[g3].w; worstW = g3; }
      }
      if (worstW >= 0) upgradeFrom(S.garrison[worstW], 'w', 'wn', S.wpool);
    }

    // The Tower fires on the closest foe still short of the wall.
    S.nextAttack--;
    if (S.nextAttack <= 0 && S.foes.length && S.garrison.length) {
      S.nextAttack = TOWER_EVERY;
      var target = S.foes[0];
      for (var i = 1; i < S.foes.length; i++) if (S.foes[i].pos < target.pos) target = S.foes[i];
      target.hp -= towerDamage();
      sfxVolley();
      /*
       * THE SHOT IS DRAWN WHERE THE SHOT HAPPENS, which is the whole
       * point of moving it here: the Tower fires continuously at whatever
       * is nearest, so the picture should show a continuous stream going
       * out to wherever that is -- not a single flash at a line.
       *
       * This also makes the volley legible without reading the source. A
       * Tower that is visibly firing all the time is a Tower whose damage
       * multiplier obviously does something all the time.
       *
       * ON-FIELD ONLY: the leader is always at or inside 100, but the
       * guard is cheap and firing at something nobody can see would be a
       * streak to nowhere.
       */
      if (target.pos <= 100) { tracer(target.pos); fpvFire(); }
      if (target.hp <= 0) { kill(target); }
    }

    /*
     * One guardian steps through the Portal at a time. Four ticks apart is
     * enough for the one ahead to have started moving, so a sortie arrives as a
     * file of individuals rather than a single stacked marker.
     */
    if (S.emerging.length) {
      S.portalOut = (S.portalOut || 0) + 1;
      if (S.portalOut >= 4) {
        S.portalOut = 0;
        S.sortied.push(S.emerging.shift());
      }
    }

    // Sortied guardians meet the horde in the open -- no tower behind them.
    for (var s = S.sortied.length - 1; s >= 0; s--) {
      var u = S.sortied[s];
      var near = null, bestd = 999;
      for (var k = 0; k < S.foes.length; k++) {
        var d = Math.abs(S.foes[k].pos - u.pos);
        if (d < bestd) { bestd = d; near = S.foes[k]; }
      }
      if (!near) { u.pos = Math.max(u.pos - 0.4, 2); continue; }
      if (bestd < 4) {
        near.hp -= soldierDamage(u);
        // A sortied guardian's own weapon, heard only when it connects.
        if (bestd < 4) sfxPlay(u.w > 0 ? (gearSfx(u.wn) || UNARMED_SFX[0]) : UNARMED_SFX[0], 0.09);
        u.hp -= near.tough ? 2 : 1;
        if (near.hp <= 0) kill(near);
        if (u.hp <= 0) {
          S.sortied.splice(s, 1); S.dead++; S.lostTotal++;
          log('A guardian falls in the open.', true);
          sfxPlay('death', 0.14);
        }
      } else {
        u.pos += (near.pos > u.pos) ? 0.5 : -0.5;
      }
    }

    // Advance, and resolve anything reaching the wall.
    for (var j = S.foes.length - 1; j >= 0; j--) {
      var f = S.foes[j];
      f.pos -= f.speed;
      /*
       * NO TRACER HERE ANY MORE, AND THAT WAS A LIE THE PICTURE TOLD.
       *
       * This used to draw one streak per attacker, edge-triggered on it
       * crossing the Portal, and called itself cosmetic. The trouble is
       * that it was the ONLY tower fire anybody ever saw, so the Portal
       * looked like the Tower's range -- the owner read it that way and
       * reasonably concluded a volley was wasted until something crossed
       * the line.
       *
       * The Tower actually fires every TOWER_EVERY ticks at the nearest
       * attacker, at ANY distance. On the wave of twenty-one this was
       * measured against, that was about sixty-two
       * shots against twenty-one streaks: you were watching a third of
       * the Tower's fire, all of it bunched on one arbitrary mark.
       *
       * The streak is drawn from the shot itself now. See the firing
       * block.
       */
      if (f.pos <= 0) {
        S.foes.splice(j, 1);
        var hpBefore = S.hp;
        /* ONE NUMBER FOR THE HIT, read by the wall, the shield and the
           armor alike. They used to carry three copies of `tough ? 12 : 5`
           between them, which is three chances for a change to land in two
           places. */
        var hit = Math.round((f.tough ? 12 : 5) * LEAK_MUL);
        S.hp -= hit;
        /* The tower view feels it: a red wash, and a jolt. Driven from the
           moment the wall actually loses health rather than from a guess
           at one, so the two views cannot disagree about when it happened. */
        fpvHit(!!f.tough);
        /*
         * ARMOR IS WHAT A GUARDIAN WALKS AWAY IN.
         *
         * A breach used to kill a defender outright. Now, if anyone on the wall
         * is armored, the armor takes it instead -- the piece is destroyed,
         * the guardian lives, and the Crypt stays empty. Weapons decide how hard
         * you hit; armor decides whether you survive being hit, which is
         * exactly the split Realms already makes between weapon_id and armor_id.
         *
         * Better armor absorbs more of the wall damage too, so a good cache is
         * felt twice.
         */
        /*
         * Double Rewards behaves here exactly as it does on a realm location:
         * a damage shield that absorbs the hit and is consumed doing it.
         */
        if (S.shield > 0) {
          S.shield--;
          S.hp += hit;   // fully absorbed
          log('The shield takes it. ' + escAttr(foeIdentity(f).name) + ' is thrown back.');
          sfxPlay('melee', 0.14);
        } else {
          // The best-armored guardian takes it, and their armor degrades a
          // level rather than the guardian dying. Higher tiers absorb more.
          var best = -1, bestA = 0;
          for (var q = 0; q < S.garrison.length; q++) {
            if (S.garrison[q].a > bestA) { bestA = S.garrison[q].a; best = q; }
          }
          if (best >= 0) {
            S.garrison[best].a--;
            /* ARMOR SCALES WITH THE HIT. Absorbing a flat 1+bestA out of a
               blow that is now twice as big would have quietly halved what
               every piece of armor in the game is worth -- a difficulty
               change nobody asked for, hidden inside a timing change. */
            S.hp += Math.min(hit, Math.round((1 + bestA) * LEAK_MUL));   // better armor, more absorbed
            log(escAttr(foeIdentity(f).name) + ' breaks against the armor.');
            sfxPlay('melee', 0.14);
          } else if (S.garrison.length) {
            S.garrison.shift();
            S.dead++; S.lostTotal++;
            log(escAttr(foeIdentity(f).name) + ' breaches the wall. A guardian falls.', true);
            sfxPlay('death', 0.16);
          }
        }
        /*
         * THE LAST STAND. It fires when the wall FALLS, in place of the run
         * ending -- once, and only once.
         *
         * This is the whole point of it: a straggler touching the wall is not a
         * last stand, it is a scratch. The moment worth spending a nuke on is
         * the moment you were about to lose, so it stands exactly where end()
         * would otherwise be called and takes its place.
         *
         * Anything still off screen is untouched, so it buys you the wall back
         * and a clear field, not the wave -- the horde beyond the edge is still
         * walking, and the second time the wall falls the run is over.
         *
         * Deterministic, which matters because it changes the simulation rather
         * than just decorating it: no rand(), and the trigger is a wall-health
         * check, so a server replaying the same inputs fires it on the same tick.
         */
        /*
         * Flash only when the wall NET lost health. A shield refunds the hit in
         * full and armor absorbs part of it, and flashing for those would cry
         * wolf for the two outcomes that are the system working.
         */
        if (S.hp < hpBefore) wallHit();
        if (S.hp <= 0) {
          // Who actually broke it. The horde is other stakers, so this is a
          // real person and the defeat post names them.
          var who = foeIdentity(f);
          S.breacher = who && who.name ? who.name : '';
          S.breacherId = who && who.did ? who.did : '';
          if (S.nuked) return end();
          S.nuked = true;
          lastStand();
          return;
        }
      }
    }

    if (!S.foes.length) {
      // The respite shrinks as the siege wears on. A fixed gap meant a strong
      // realm always had time to fully restock, which is the other half of why
      // it stopped being a fight.
      if (S.betweenWaves <= 0) {
        /* PACED TOO. "Shorter breaks... recover quicker during faster
           rests" -- a rest that is 64% as long and feeds a line that is 64%
           as slow hands back exactly what the old rest did. */
        S.betweenWaves = paced(Math.max(14, 45 - S.wave));
        // A LITERAL dash, not an entity: this is textContent, which does not
        // decode HTML -- "&mdash;" was being displayed verbatim in the HUD.
        // The log() line below can keep its entity, because log writes innerHTML.
        el.status.textContent = 'Wave held — regroup';
      }
      S.betweenWaves--;
      if (S.betweenWaves <= 0) startWave();
    }
    render();
    /* AFTER render(), so the snapshot is of the state the flat field has
       just been told to draw. The tower view then walks between this
       snapshot and the last one over exactly one tick, which is what
       `transition: left .1s linear` does below. */
    fpvStep(window.performance ? performance.now() : Date.now());
  }

  function kill(f) {
    var i = S.foes.indexOf(f);
    if (i >= 0) S.foes.splice(i, 1);
    /* PER BODY, not per tick -- so this one is paced by WAVE_BODIES rather
       than by PACE. Half as many attackers arrive, so each is worth twice as
       much and a wave pays out what it always did. */
    S.carbon += Math.round((f.tough ? 4 : 1) / WAVE_BODIES);
    sfxPlay('kill', 0.09);
  }

  function render() {
    // Fortify is otherwise invisible -- the wall glows and the HUD says so while
    // it is up, or the player has no way to know the item did anything.
    /*
     * toggle, not className =. This ran ten times a second and assigned the
     * whole attribute, so any transient class -- the damage flash below -- was
     * wiped within 100ms of being added. Toggling touches only the one class
     * it owns.
     */
    if (wallEl) wallEl.classList.toggle('rg-fortified', S.boostFor > 0 || S.shield > 0);
    /*
     * THE APPROACH. Past the Portal there is nothing between them and the wall,
     * and until now the field said nothing about it -- the only warning was
     * counting dots. The whole strip pulses while any attacker is inside that
     * line, so the danger is visible without reading anything.
     */
    var inside = false;
    for (var q2 = 0; q2 < S.foes.length; q2++) {
      if (S.foes[q2].pos <= PORTAL_X) { inside = true; break; }
    }
    if (fieldEl) fieldEl.classList.toggle('rg-breached', inside && S.running && !S.over);
    el.wave.textContent = S.wave;
    // Rounded HERE, not in the model: a +75% patch is 7.5 and truncating it
    // would quietly shave half a point off every use.
    el.hp.textContent = Math.max(0, Math.round(S.hp));
    el.carbon.textContent = S.carbon;
    el.reserve.textContent = S.reserve.length;
    el.weapons.textContent = S.wpool.length;
    el.armor.textContent = S.apool.length;
    el.dead.textContent = S.dead;
    el.garrison.textContent = S.garrison.length;
    el.armed.textContent = armedCount();
    el.armored.textContent = armoredCount();
    el.items.textContent = S.items.length;
    // Counts those still stepping through, or the number dips as they queue.
    el.sortied.textContent = S.sortied.length + S.emerging.length;
    el['garrison-cap'].textContent = garrisonCap();
    el['mine-rate'].textContent = '+' + L('mine') + ' per ' + (mineRate() / 10).toFixed(1) + 's';
    ['tower','barracks','armory','crypt','portal','factory','mine'].forEach(function (k) {
      el['lvl-' + k].textContent = S.lvl[k];
    });
    /*
     * A stalled bar says WHY. A bar sitting at full is only useful if the
     * caption underneath turns into the reason -- otherwise it reads as a
     * frozen game rather than a full cache, and the fix (the Upgrade button
     * directly below it) is not obvious.
     */
    function paintBar(key, cur, rate, blocked, idleText, blockedText) {
      el['bar-' + key].style.width = Math.round(Math.min(1, cur / rate) * 100) + '%';
      el['bar-' + key].className = blocked ? 'rg-bar-full' : '';
      var cap = el['cap-' + key];
      if (cap) cap.textContent = blocked ? blockedText : idleText;
    }
    /*
     * "Upgrade for room" ONLY when an upgrade would actually make room.
     *
     * A realm is a head start, and a big one arrives holding far more gear than
     * the in-game caps: 159 weapons and 114 armor against caps of 76 and 14.
     * Clearing those by upgrading would take 28 and 199 Armory levels. The bar
     * was right that nothing was being forged, and the caption was sending the
     * player to spend CARBON on the one thing that could not fix it.
     *
     * What DOES draw the cache down is issuing gear -- Deploy and Strike equip
     * guardians out of the pool -- so an over-full cache says that instead.
     * Held is still held either way; only the advice changes.
     */
    function heldText(len, capNow, capNext, what, drain) {
      return capNext > len
        ? what + ' full — upgrade for room'
        : what + ' full — ' + drain;
    }
    /*
     * A third state, and for a well-supplied realm it is the true one:
     * the cache is full of gear WORSE than what the wall is already wearing.
     *
     * Measured on the realm that reported this: 159 weapons topping out at
     * level 6 against guardians carrying 5 to 10, and every one of 93 living
     * soldiers already equipped. No amount of issuing drains that, because
     * there are more pieces than there are soldiers and none of them is an
     * upgrade. Saying "issue them" there sends the player after a fix that does
     * not exist -- the same mistake as "upgrade for room", one layer down.
     *
     * Armor still drains, because armor WEARS: a breach degrades it a level,
     * and once a guardian drops below what the cache holds the quartermaster
     * re-kits them. So the honest caption depends on whether the cache holds
     * anything better than what is actually being worn right now.
     */
    function gearHeld(what, len, capNext, pool, key) {
      if (capNext > len) return what + ' full — upgrade for room';
      var worn = Infinity;
      for (var i = 0; i < S.garrison.length; i++) {
        if (S.garrison[i][key] < worn) worn = S.garrison[i][key];
      }
      var best = 0;
      for (var j = 0; j < pool.length; j++) if (pool[j].lvl > best) best = pool[j].lvl;
      if (S.garrison.length && best > worn) return what + ' full — re-kitting the wall from it';
      return what + ' surplus — nothing in it beats what your guardians carry';
    }
    var aLvl = L('armory'), bLvl = L('barracks'), fLvl = L('factory');
    paintBar('barracks', S.prod.barracks, barracksRate(),
      S.reserve.length >= reserveCap(), 'training next guardian',
      heldText(S.reserve.length, reserveCap(), reserveCap(bLvl + 1), 'barracks', 'deploy some to the Tower'));
    paintBar('armory', S.prod.armory, armoryRate(),
      S.wpool.length >= weaponCap(), 'forging next weapon',
      gearHeld('weapon cache', S.wpool.length, weaponCap(aLvl + 1), S.wpool, 'w'));
    paintBar('forge', S.prod.forge, forgeRate(),
      S.apool.length >= armorCap(), 'forging next armor',
      gearHeld('armor cache', S.apool.length, armorCap(aLvl + 1), S.apool, 'a'));
    paintBar('factory', S.prod.factory, factoryRate(),
      S.items.length >= itemCap(), 'building next item',
      heldText(S.items.length, itemCap(), itemCap(fLvl + 1), 'shelf', 'spend one to restart it'));
    /*
     * THE MINE'S BAR MEASURES THE NEXT UPGRADE, NOT THE NEXT COIN.
     *
     * It used to show S.prod.mine against mineRate(), which at a developed Mine
     * is a payout every 0.6s -- a bar that sweeps twice a second and tells you
     * nothing you can act on. It was the clearest case of animation standing in
     * for information: CARBON was visibly arriving, but "am I close to
     * affording anything?" was the actual question and nothing answered it.
     *
     * Now it fills toward what the Mine's own next level costs, so full means
     * "you can buy this" -- and it moves DOWN when you spend on another
     * location, which is honest: that really did set the Mine back.
     *
     * The payout rate has not changed and is still stated in the line above the
     * bar ("CARBON · +19 per 0.6s"), so nothing was lost by taking it off here.
     */
    var mineCost = upgradeCost('mine');
    paintBar('mine', Math.min(S.carbon, mineCost), mineCost, false,
      S.carbon >= mineCost
        ? 'ready to upgrade the Mine'
        : (mineCost - S.carbon) + ' CARBON to the next Mine level',
      '');
    paintBar('portal', S.prod.portal, portalRate(), false, 'strike ready when full', '');
    /*
     * The Crypt holds unlimited dead, so it is never blocked by capacity. The
     * one thing that stops it is having nobody to bring back -- which is good
     * news, and the caption says it that way rather than as a fault.
     */
    paintBar('crypt', S.prod.crypt, cryptRate(), S.prod.crypt >= cryptRate() && S.dead === 0,
      S.prod.crypt >= cryptRate()
        ? 'rite ready — raises all ' + S.dead
        : (S.dead > 0 ? 'preparing the rite — ' + S.dead + ' waiting' : 'preparing the rite'),
      'rite ready — no one to raise');

    /*
     * REUSE THE NODES. Do not rebuild innerHTML.
     *
     * This ran ten times a second and threw away every <img> each time. The
     * browser re-decoded them on every frame, and in the gap before each one
     * painted you saw the div's own red background -- which reads exactly as
     * "placeholder icons, always flashing red". The avatars were fine; the DOM
     * was being destroyed under them.
     *
     * Now each foe owns one element for its whole life: created once, moved by
     * updating `left`, removed when it dies. No re-decode, no flicker, and far
     * less work per tick.
     */
    var seen = {};
    for (var i = 0; i < S.foes.length; i++) {
      var f = S.foes[i];
      if (f.pos > 100) continue;
      seen[f.id] = 1;
      var node = foeNodes[f.id];
      if (!node) {
        var who = foeIdentity(f);
        node = document.createElement('div');
        node.className = 'rg-foe' + (f.tough ? ' rg-tough' : '');
        node.title = who.name;
        if (who.img) {
          var fimg = document.createElement('img');
          fimg.alt = '';
          // Pre-verified, so this should never fire -- but hide rather than
          // show a placeholder if it somehow does.
          fimg.onerror = function () { this.style.display = 'none'; };
          fimg.src = who.img;
          node.appendChild(fimg);
        }
        node.appendChild(document.createElement('i'));
        foeNodes[f.id] = node;
        foesEl.appendChild(node);
      }
      node.style.left = f.pos + '%';
      // Percent of the circle, not pixels: the circle's size is a CSS variable
      // that doubles on a browser, and a hard-coded 20px would not follow it.
      node.lastChild.style.width = Math.max(0, Math.round(f.hp / f.max * 100)) + '%';
    }
    for (var id in foeNodes) {
      if (!seen[id]) { foesEl.removeChild(foeNodes[id]); delete foeNodes[id]; }
    }

    // Your guardians wear their own NFT art, with the weapon they carry badged
    // on top -- so the field reads as your skulls against their faces, and an
    // armed guardian is visibly armed.
    // Same node reuse as the horde: rebuilding these every tick re-decoded the NFT
    // art and made your own guardians strobe too.
    var useen = {};
    for (var u = 0; u < S.sortied.length; u++) {
      var un2 = S.sortied[u];
      useen[un2.slot] = 1;
      var unode = unitNodes[un2.slot];
      if (!unode) {
        var art2 = UNITS.length ? UNITS[un2.slot % UNITS.length] : null;
        unode = document.createElement('div');
        unode.className = 'rg-unit' + (un2.w > 0 ? ' rg-armed' : '') + (un2.a > 0 ? ' rg-prot' : '');
        /*
         * A GUARDIAN ALWAYS HAS A FACE. A guest has no enlisted NFTs, and so did
         * a member who has not enlisted any -- their guardians rendered as bare
         * coloured rings, which reads as the art failing to load rather than as
         * a conscript with no NFT behind them.
         *
         * icons/skull.png is the platform's own placeholder -- match3rpg,
         * skullswap and gallery all fall back to it -- rather than a new asset
         * invented here.
         *
         * NOT the same call as the horde, which deliberately shows nothing when
         * an avatar 404s: that one is a wall of OTHER people's faces where a
         * repeated placeholder would read as a bug, and it can pre-verify them.
         * This is your own side, where the placeholder IS the identity.
         */
        unode.title = art2 ? art2.name : 'A conscript';
        var uimg = document.createElement('img');
        uimg.alt = '';
        /*
         * One step down, then give up -- and never a loop: if the src that just
         * failed IS the fallback, there is nothing further to try.
         */
        uimg.onerror = function () {
          if (this.src.indexOf(UNIT_FALLBACK) === -1) { this.src = UNIT_FALLBACK; return; }
          this.onerror = null;
          this.style.display = 'none';
        };
        uimg.src = art2 && art2.img ? art2.img : UNIT_FALLBACK;
        unode.appendChild(uimg);
        // THEIR weapon and THEIR armor -- not the cache's best applied to
        // everyone, which is why the initial raiders were wearing gear they do
        // not carry.
        /*
         * `this.parentNode`, NOT the badge variable. These are declared with
         * var inside the render loop, so every handler closed over the SAME
         * binding -- one icon failing to load hid whichever guardian's badge
         * happened to be created last, not its own.
         */
        var wsrc = un2.w > 0 ? gearIcon(un2.wn) : '';
        if (wsrc) {
          var wb = document.createElement('b');
          var wi = document.createElement('img');
          wi.alt = ''; wi.title = un2.wn;
          wi.onerror = function () { if (this.parentNode) this.parentNode.style.display = 'none'; };
          wi.src = wsrc;
          wb.appendChild(wi); unode.appendChild(wb);
        }
        var asrc = un2.a > 0 ? gearIcon(un2.an) : '';
        if (asrc) {
          var ab = document.createElement('u');
          var ai = document.createElement('img');
          ai.alt = ''; ai.title = un2.an;
          ai.onerror = function () { if (this.parentNode) this.parentNode.style.display = 'none'; };
          ai.src = asrc;
          ab.appendChild(ai); unode.appendChild(ab);
        }
        /*
         * A life bar, the same as the horde's. Guardians in the open already
         * took damage and died -- nothing showed it, so a Strike looked like
         * units vanishing at random. It is also where armor becomes legible:
         * unitHp() is (weapon ? 6 : 4) + (armor ? 2 + level : 0), so a
         * well-armored guardian visibly outlasts a bare one.
         *
         * Held on the node rather than found with lastChild, because the badges
         * above are conditional -- lastChild is the weapon, the armor or the
         * bar depending on what this guardian happens to be carrying.
         */
        var ubar = document.createElement('i');
        unode.appendChild(ubar);
        unode._bar = ubar;
        unitNodes[un2.slot] = unode;
        sortieEl.appendChild(unode);
      }
      unode.style.left = un2.pos + '%';
      if (unode._bar) {
        unode._bar.style.width = Math.max(0, Math.round(un2.hp / (un2.max || un2.hp || 1) * 100)) + '%';
      }
    }
    for (var uid in unitNodes) {
      if (!useen[uid]) { sortieEl.removeChild(unitNodes[uid]); delete unitNodes[uid]; }
    }


    paintPause();
    paintRetreat();
    paintShelf();

    // Locked mid-siege: swapping baselines would rebuild the state under the
    // wave already walking at you.
    if (scratchBox) {
      /*
       * The toggle lives and dies WITH the Begin button. It is a choice about
       * the run you are about to start, so once a siege is under way it is not
       * merely unusable, it is irrelevant -- and hiding the button while
       * leaving its checkbox behind left an orphaned control floating in the
       * Mine panel. Mirroring beginBtn.hidden rather than re-deriving the
       * condition means the two cannot drift apart again, including when Begin
       * comes back as "Hold again" after a loss.
       */
      if (scratchWrap) scratchWrap.hidden = beginBtn.hidden;
      scratchBox.disabled = S.running;   // belt and braces if it is ever shown
    }

    document.querySelectorAll('.rg-act').forEach(function (b) {
      var a = b.dataset.act;
      if (a === 'deploy')       b.disabled = !(S.reserve.length && S.garrison.length < garrisonCap());
      else if (a === 'raise')   b.disabled = !(S.dead > 0 && S.prod.crypt >= cryptRate());
      else if (a === 'sortie')  b.disabled = !(S.reserve.length && S.prod.portal >= portalRate() && S.running);
      // No 'fortify' branch any more -- the items moved to their own shelf,
      // where each has a button of its own and paintShelf() maintains it.
      else {
        var k = a.slice(3);
        /* MAXED BEATS AFFORDABLE. A location that cannot be improved says so
           instead of quoting a price for nothing, and the card is marked as
           well as the button -- a greyed button alone reads as "you cannot
           afford this", which is the opposite of what is true here. */
        var maxed = locMaxed(k);
        b.disabled = maxed || S.carbon < upgradeCost(k);
        /*
         * THREE STATES, NOT TWO. A level that buys only room is not the
         * same as a level that buys output, and calling both of them
         * "Upgrade" is what made twenty-one Barracks levels feel like
         * nothing was happening.
         */
        var roomOnly = !maxed && locRateFloored(k);
        b.textContent = maxed ? 'Maxed'
                      : (roomOnly ? 'More room (' + upgradeCost(k) + ')'
                                  : 'Upgrade (' + upgradeCost(k) + ')');
        b.title = maxed
          ? 'This one is finished. More levels would change nothing.'
          : (roomOnly
             ? 'Output here is already at its fastest. This buys storage, not speed.'
             : '');
        b.classList.toggle('rg-up-maxed', maxed);
        var card = b.closest ? b.closest('.rg-loc') : null;
        if (card) card.classList.toggle('rg-loc-maxed', maxed);
      }
      // Greyed as well as inert while paused: act() already refuses, but a
      // button that looks live and does nothing reads as a broken game.
      if (S.paused) b.disabled = true;
    });
    if (S.paused) el.status.textContent = 'Paused — the horde waits';
  }

  function act(a) {
    /*
     * Nothing may be spent while paused. Pause is for putting the game DOWN,
     * not for an untimed planning window -- deciding under pressure is most of
     * the game, and a pause you can act inside would remove it. It also keeps
     * the action log honest: every entry lands on a tick the clock actually ran.
     */
    if (!S.running || S.over || S.paused) return;
    actionLog.push([S.tick, a]);   // what a server would replay
    /*
     * Deploy and Raise fill in ONE click rather than one guardian per click.
     * Clicking twelve times to refill a tower is not a decision, it is a
     * dexterity tax -- and it was what made the game unwinnable by hand at
     * higher waves. The choice worth making is "reinforce now or spend the
     * CARBON on an upgrade", and that survives batching intact.
     */
    if (a === 'deploy' && S.reserve.length && S.garrison.length < garrisonCap()) {
      var room = garrisonCap() - S.garrison.length, sent = 0;
      while (room-- > 0 && S.reserve.length) {
        S.garrison.push(equip(S.reserve.shift())); sent++;
      }
      log(sent + ' to the Tower.');
    } else if (a === 'raise' && S.dead > 0 && S.prod.crypt >= cryptRate()) {
      /*
       * The whole Crypt, in one rite, free. Deliberately NOT capped to the
       * reserve: reserveCap governs how many the Barracks will STOCKPILE, and
       * turning your own dead away at the door because the barracks is busy
       * would be a bewildering way to lose a run. The Barracks simply pauses
       * until the reserve falls back under its cap, which is self-correcting.
       */
      var raised = S.dead;
      S.prod.crypt = 0;
      // They come back without their kit -- it stayed where they fell.
      while (S.dead > 0) { S.dead--; S.reserve.push({ w:0, wn:'', a:0, an:'' }); }
      log('The Crypt gives ' + raised + ' back.' + (raised > 1 ? ' The wall fills again.' : ''));
    // Called STRIKE in the UI. The internal action id, the state and the CSS
    // ids stay 'sortie' -- renaming those would touch the field markup, the
    // stylesheet and the replay action log for a wording change, and the log
    // is the thing a server has to keep reading. One name, two spellings.
    } else if (a === 'sortie' && S.reserve.length && S.prod.portal >= portalRate()) {
      // Meet them in the open: they die before reaching the wall, but your
      // guardians fight with no tower behind them. The whole risk/reward beat.
      S.prod.portal = 0;
      /*
       * They QUEUE at the Portal rather than appearing as a stack.
       *
       * Spawning the whole sortie at PORTAL_X put every guardian on the same
       * pixel, so a group of five read as one. They now step through one at a
       * time (see the portal release in step()), and because each moves off
       * toward the nearest foe as soon as it lands, the group spreads itself
       * out -- which is what the old arbitrary offsets were faking.
       */
      var n = Math.min(sortieSize(), S.reserve.length);
      for (var i = 0; i < n; i++) {
        // They take their OWN kit, topped up from the cache if short. A sortie
        // has no tower behind it, so armor is felt most sharply here.
        var u = equip(S.reserve.shift());
        // slot picks which enlisted NFT this guardian is, and stays fixed for
        // its life so the face on the field doesn't change between renders.
        S.emerging.push({ pos:PORTAL_X, w:u.w, wn:u.wn, a:u.a, an:u.an, hp:unitHp(u), max:unitHp(u), slot:unitSeq++ });
      }
      log(n + ' guardian' + (n > 1 ? 's ride' : ' rides') + ' out through the Portal.');
    } else if (a.indexOf('item-') === 0) {
      /*
       * Spend THAT item, not whatever is on top. The inventory stays a single
       * array so the Factory's total cap keeps its meaning -- a shelf full of
       * Free Levels really does block the next shield -- but the player picks
       * which one leaves it.
       */
      var want = parseInt(a.slice(5), 10);
      for (var ii = 0; ii < S.items.length; ii++) {
        if (S.items[ii].id === want) { useItem(S.items.splice(ii, 1)[0]); break; }
      }
    } else if (a.indexOf('up-') === 0) {
      var k = a.slice(3);
      /* REFUSED, not just greyed. A disabled button is a picture; this is the
         rule. It is safe to refuse because being maxed is live state -- fill
         the cache and the location stops being maxed on the same frame. */
      if (locMaxed(k)) return;
      if (S.carbon >= upgradeCost(k)) { S.carbon -= upgradeCost(k); S.lvl[k]++; S.bought[k]++; log(k + ' raised to ' + S.lvl[k] + '.'); }
    }
    render();
  }

  function end() {
    S.over = true; S.running = false;
    S.paused = false;        // or the next run's board opens wearing the wash
    clearInterval(S.timer);
    musicStop();
    tracersClear();
    paintPause();
    /*
     * The only moment a score is written. The wave is claimed by the client and
     * the elapsed time is measured by the server against the started_at it
     * stamped at Begin, so neither can be forged without the other -- see
     * guardians-lib.php. Recording also clears the saved run, so a fallen siege
     * cannot be resumed.
     */
    SAVED = null;
    el.status.textContent = 'The wall is breached';
    log('The realm falls at wave ' + S.wave + '. Guardians lost: ' + S.lostTotal + '.', true);
    beginBtn.textContent = 'Hold again';
    beginBtn.hidden = false;
    showDefeat();
    /*
     * The only moment a score is written. The wave is claimed by the client and
     * the elapsed time is measured by the server against the started_at it
     * stamped at Begin, so neither can be forged without the other -- see
     * guardians-lib.php. Recording also clears the saved run, so a fallen siege
     * cannot be resumed.
     *
     * The modal is up BEFORE this resolves, so a slow round trip never delays
     * the send-off; whether it counted is filled in when the answer arrives.
     */
    /*
     * `secs` is the PLAYED time -- the same S.tick/10 the modal just printed,
     * which does not advance while paused. The server measures wall clock from
     * the started_at it stamped at Begin, and the two diverge badly now that a
     * run can be paused and resumed across sessions: a 46 minute siege left
     * open overnight reads as four hours. The server keeps its own number for
     * the anti-cheat bound and clamps this one against it, so this can only
     * ever report LESS time than really elapsed, never more.
     */
    /*
     * `carbon` is whatever the realm was still holding when the wall fell. It
     * goes to the member whose avatar broke through -- they take what is left.
     * Spend it all and they get nothing, which is the good ending for you and
     * the funnier line in the post.
     */
    post('defeat', { wave: S.wave, lost: S.lostTotal, secs: Math.round(S.tick / 10),
                     carbon: Math.max(0, Math.floor(S.carbon)),
                     breacher: S.breacher || '', breacher_id: S.breacherId || '' }).then(function (res) {
      var el2 = document.getElementById('rg-defeat-scored');
      if (!el2) return;
      if (!LOGGED_IN)        el2.textContent = 'Played as a guest, so this one is not recorded.';
      else if (res && res.scored) el2.textContent = 'Recorded on this month’s board.';
      else if (res)          el2.textContent = 'Not recorded — this run had no server-side start.';
      else                   el2.textContent = '';
    });
  }

  /*
   * WAVES HELD is the headline, not the wave reached. The wave you started on
   * was handed to you by your realm; the distance past it is the part you did,
   * which is also what the board ranks on -- the two should not tell different
   * stories about the same run.
   */
  function showDefeat() {
    var d = document.getElementById('rg-defeat');
    if (!d) return;
    var held = Math.max(0, S.wave - REALM.start);
    function put(id, v) { var e = document.getElementById(id); if (e) e.textContent = v; }
    put('rg-defeat-held',  held);
    put('rg-defeat-start', REALM.start);
    put('rg-defeat-wave',  S.wave);
    put('rg-defeat-lost',  S.lostTotal);
    // S.tick does not advance while paused, so this is time actually played
    // rather than time the tab was open.
    var secs = Math.round(S.tick / 10), mins = Math.floor(secs / 60);
    var heldFor = mins > 0 ? mins + 'm ' + (secs % 60) + 's' : secs + 's';
    put('rg-defeat-time', heldFor);
    put('rg-defeat-scored', '');
    /*
     * SHARE ON X, built here rather than through db.php's shareOnXButton()
     * because the result only exists on the client -- the same reason Skull
     * Swap, Monstrocity and the racer build theirs in JS. This is X's PUBLIC
     * Web Intent endpoint, NOT the paid API: no developer account, no OAuth, no
     * tokens, no per-post charge. (As of 2026 the API charges $0.015 a post, or
     * $0.20 when it contains a link -- see MAINTENANCE.md before anyone
     * "upgrades" this.)
     *
     * url= points at guardiansgame.php, the PUBLIC landing page, which carries
     * og:image AND twitter:card=summary_large_image -- so X fetches it and
     * renders the screenshot as a full-width card with nothing uploaded and no
     * image generated per run. It must stay outside skulliance.php's login
     * gate: X would follow the redirect to error.php and the card would
     * silently collapse to a bare link.
     *
     * WAVES HELD leads the stats because that is what the board ranks on, and
     * the wave it fell at is the headline because that is the story. @skulliance
     * is tagged so the main account can repost -- the whole point is reach that
     * isn't the official account talking to itself.
     *
     * No truncation, unlike shareOnXUrl(): every value is bounded (waves and
     * losses run to four digits at the absolute worst), so even counting the
     * t.co-wrapped URL as X's flat 24 and every emoji as 2, this lands near 170
     * of the 280 limit.
     *
     * Emoji are literal glyphs here, unlike the &#...; entities this file uses
     * in MARKUP -- an entity inside a JS string would post the characters
     * "&#127993;" rather than a shield. The file is already UTF-8, which is why
     * that is safe.
     */
    var share = document.getElementById('rg-share-x');
    if (share) {
      var body = 'The wall came down at wave ' + S.wave + ' in Realm Guardians '
          + '🛡️'                             // shield
        + '\n\n🌊 Waves Held: ' + held             // water wave
        + '\n💀 Guardians Lost: ' + S.lostTotal     // skull
        + '\n⏱️ Held For: ' + heldFor              // stopwatch
        + '\n\n@skulliance';
      share.href = 'https://x.com/intent/post?text=' + encodeURIComponent(body)
        + '&url=' + encodeURIComponent('https://skulliance.io/staking/guardiansgame.php');
    }
    d.hidden = false;
    var ok = document.getElementById('rg-defeat-ok');
    if (ok) ok.focus();

    /*
     * TRAIT DROP. Delayed so the defeat modal lands first -- a trait reveal on
     * top of the result steals the moment instead of adding to it.
     *
     * Waves held is both the qualifying value and the quality band, so a deep
     * hold rolls a far better table than one that scrapes the floor. Nothing
     * here decides whether a drop is owed; the server does, and a refusal
     * shows nothing.
     */
    if (window.DHC_DROP) DHC_DROP({ game: 'guardians', value: held, unit: 'waves held', delay: 1100 });
  }

  document.addEventListener('click', function (e) {
    // .rg-item carries data-act too, so the shelf goes through the same path
    // and lands in the same replay log as every other action.
    var b = e.target.closest('.rg-act, .rg-item');
    if (b && !b.disabled) act(b.dataset.act);
  });

  var soundBtn = document.getElementById('rg-sound');
  /*
   * Effects OFF by default on a phone.
   *
   * Reported: they slow the game down on mobile. Decoding and mixing several
   * overlapping clips per volley is real work on a handset, and a siege that
   * stutters is worse than a silent one. Music is untouched -- it is a single
   * stream and costs almost nothing.
   *
   * An explicit choice always wins: this only applies when nothing is stored, so
   * turning them on once on a phone sticks.
   */
  try {
    var stored = localStorage.getItem('rg-sound');
    if (stored === 'off') sfxOn = false;
    /*
     * THE PHONE TEST IS THE DEVICE, NOT THE VIEWPORT.
     *
     * This used to ask `(max-width:560px)` alone, which is a portrait
     * phone and nothing else. Turn the handset sideways -- which is
     * exactly what you do with a battlefield that runs left to right --
     * and an iPhone reports 900-odd pixels, reads as a desktop, and
     * gets the full sound bank: the thing that was killing the tab at
     * wave 25. A coarse pointer is the actual question being asked
     * ("is this a touch device"), and it does not rotate.
     *
     * STILL ONLY A DEFAULT. An explicit choice is stored and always
     * wins, so turning sound on once on a phone sticks.
     */
    else if (stored === null && window.matchMedia &&
             (window.matchMedia('(max-width:560px)').matches ||
              window.matchMedia('(pointer:coarse)').matches)) sfxOn = false;
  } catch (e) {}
  function paintSound() {
    soundBtn.innerHTML = sfxOn ? '&#128266;' : '&#128263;';
    soundBtn.title = sfxOn ? 'Mute' : 'Unmute';
    soundBtn.setAttribute('aria-pressed', sfxOn ? 'true' : 'false');
  }
  soundBtn.addEventListener('click', function () {
    sfxOn = !sfxOn;
    try { localStorage.setItem('rg-sound', sfxOn ? 'on' : 'off'); } catch (e) {}
    paintSound();
  });
  paintSound();

  /* ---- PAUSE ------------------------------------------------------------
   * A run reaches an hour and NOTHING is saved. Losing that to a phone call is
   * the worst failure this game has, and it is not a failure of play -- there
   * is nothing to learn from it, only an hour gone.
   *
   * Auto-pauses when the tab is hidden, which is the interruption that actually
   * happens: a call, an app switch, a locked screen. That case has to be handled
   * for a second reason too -- a backgrounded tab has its timers throttled hard,
   * so without this the game does not keep running so much as lurch, and the
   * player returns to a wall that fell while the page was frozen.
   *
   * Resuming is always manual. Coming back to a siege already in progress, with
   * a wave part-way across the field, is exactly the ambush being avoided.
   */
  /* ---- The Factory shelf -------------------------------------------------
   * Counts are DERIVED from the inventory each paint rather than kept as a
   * second tally that could drift out of step with it. Seven buttons is a
   * cheap loop and there is then exactly one source of truth for what you hold.
   *
   * Every button is always present, including the ones you have none of: the
   * shelf is how the items are learned, and a menu that rearranges itself
   * cannot be learned by position.
   */
  // Mirrors useItem()'s own table -- the shelf has to know a Volley's magnitude
  // to say whether pressing it would improve on what is already running.
  var VOLLEY_PCT = { 2:0.25, 4:0.50, 5:0.75, 7:1.00 };
  var shieldEl = document.getElementById('rg-wall-shields');
  var shelfEl = document.getElementById('rg-shelf');
  var shelfCountEl = document.getElementById('rg-shelf-count');
  var itemBtns = shelfEl ? shelfEl.querySelectorAll('.rg-item') : [];
  function paintShelf() {
    if (!shelfEl) return;
    // Always on screen, including before the first siege and including the
    // items you hold none of. It is the only place the seven are explained, and
    // a player who has just arrived should be able to read what they are before
    // needing one -- which was the whole complaint that produced this shelf.
    var held = {};
    for (var i = 0; i < S.items.length; i++) held[S.items[i].id] = (held[S.items[i].id] || 0) + 1;
    if (shelfCountEl) shelfCountEl.textContent = S.items.length + ' / ' + itemCap();
    for (var b = 0; b < itemBtns.length; b++) {
      var btn = itemBtns[b];
      var id = parseInt(btn.dataset.act.slice(5), 10);
      var n = held[id] || 0;
      var badge = btn.querySelector('b[data-count]');
      if (badge) badge.textContent = '(' + n + ')';
      btn.disabled = n === 0 || !S.running || S.over || S.paused;
      btn.classList.toggle('rg-item-have', n > 0);
      /*
       * The countdown, and why it exists: volleys do NOT stack. A second one
       * overwrites both the magnitude and the timer, so firing one while
       * another is running throws the remainder away. The bar drains across all
       * four, because any of them would do it.
       *
       * A press that would DOWNGRADE the running boost is marked separately --
       * +25% over a live +100% is the one that actually costs you something,
       * where +100% over a live +25% is an upgrade and perfectly fine.
       */
      var bar = btn.querySelector('.rg-item-boost');
      if (bar) {
        var live = S.boostFor > 0 && S.boostMax > 0;
        bar.style.width = live ? Math.round(S.boostFor / S.boostMax * 100) + '%' : '0';
        btn.classList.toggle('rg-item-worse', !!live && (VOLLEY_PCT[id] || 0) <= S.boost);
      }
    }
    // Shields are invisible otherwise -- the wall glows whether one is up or
    // five are. They stack and never expire, so the count is the whole point.
    if (shieldEl) {
      shieldEl.textContent = S.shield > 0 ? '\u26E8 ' + S.shield : '';
      shieldEl.hidden = !(S.shield > 0);
    }
  }

  var pauseBtn = document.getElementById('rg-pause');
  function paintPause() {
    if (!pauseBtn) return;
    pauseBtn.hidden = !S.running || S.over;
    pauseBtn.innerHTML = S.paused ? '&#9654;&#65039;' : '&#9208;&#65039;';
    pauseBtn.title = S.paused ? 'Resume the siege' : 'Pause the siege';
    pauseBtn.setAttribute('aria-pressed', S.paused ? 'true' : 'false');
    game.classList.toggle('rg-paused', !!S.paused);
  }
  function setPaused(p, quiet) {
    if (!S.running || S.over || S.paused === p) return;
    S.paused = p;
    if (p) { musicStop(); if (!quiet) log('Siege paused. The horde waits.'); }
    else   { if (musicOn) musicStart(); if (!quiet) log('Siege resumed.'); }
    paintPause();
    render();
  }

  /* ---- THE LAST STAND ---------------------------------------------------
   * One nuke, the first time anything reaches the wall.
   *
   * The siege is held while the modal is up, and quietly -- a player reading
   * why their wall just detonated should not be losing ground for it, and the
   * ordinary "Siege paused" line would be noise on top of the announcement.
   * Dismissing resumes.
   */
  /*
   * Looked up and wired HERE, in one place. Assigning these earlier and
   * declaring them here would have `var nukeEl = null` run AFTER the
   * assignment and quietly wipe it -- var initialisers execute where they are
   * written, however far the declaration hoists.
   */
  /*
   * One flash per hit, restarted if hits land back to back -- removing and
   * re-adding a class in the same frame does nothing without forcing a reflow
   * between, so a burst of breaches would show a single flash.
   */
  var wallEl = document.getElementById('rg-wall'), wallHitTimer = 0;
  function wallHit() {
    if (!wallEl) return;
    wallEl.classList.remove('rg-hit');
    void wallEl.offsetWidth;
    wallEl.classList.add('rg-hit');
    clearTimeout(wallHitTimer);
    wallHitTimer = setTimeout(function () { wallEl.classList.remove('rg-hit'); }, 400);
  }

  var nukeEl = document.getElementById('rg-nuke');
  var nukeOk = document.getElementById('rg-nuke-ok');
  if (nukeOk) {
    nukeOk.addEventListener('click', function () {
      nukeEl.hidden = true;
      setPaused(false, true);
      /*
       * AND THE HORIZON GOES UP, now that the player is looking at the
       * field again rather than at a card. The sound goes with it: it used
       * to play with the modal, which put the bang on the announcement and
       * left the picture of it, seconds later, silent.
       */
      sfxPlay('demolition', 0.34);
      fpvDetonate();
    });
  }
  /*
   * A QUARTER OF THE WALL BACK. The sweep alone would not be a reprieve: the
   * wall is at zero by the time this runs, so the very next attacker to arrive
   * would end the run anyway and the nuke would have bought a few seconds.
   * A quarter is enough to fight on and nowhere near enough to be safe --
   * and the horde that was off screen is still coming.
   */
  var LAST_STAND_HP = 25;
  function lastStand() {
    // Only what is ON the field. The horde still off screen keeps walking, so
    // this buys the wall back and a clear field, not the wave.
    var caught = 0;
    for (var i = S.foes.length - 1; i >= 0; i--) {
      if (S.foes[i].pos <= 100) { S.foes.splice(i, 1); caught++; }
    }
    S.hp = LAST_STAND_HP;
    // No CARBON: this is a desperation weapon, not a payday.
    log('THE WALL FALLS &mdash; and the last stand detonates. ' + caught +
        ' swept from the field, ' + LAST_STAND_HP + ' wall shored up.', true);
    if (nukeEl) {
      var n = document.getElementById('rg-nuke-count');
      if (n) n.textContent = caught;
      nukeEl.hidden = false;
      setPaused(true, true);
      if (nukeOk) nukeOk.focus();
    }
    render();
  }
  if (pauseBtn) pauseBtn.addEventListener('click', function () { setPaused(!S.paused); });

  /* ---- RETREAT ----------------------------------------------------------
   * Persistence created the need for this: before it, closing the tab was how
   * you abandoned a siege. Now a run follows you back, so there has to be a
   * deliberate way out of one.
   *
   * It does NOT start a new siege directly -- it puts the board back to its
   * pre-run state, which is where the "start from scratch" toggle lives. That
   * is one extra click and it makes "restart from scratch" fall out of the
   * existing controls rather than needing a second variant of Begin.
   *
   * Two clicks, because it throws away up to an hour, and the arm expires so a
   * stray first click cannot sit waiting to be completed by an unrelated one.
   * Not scored: abandoning is not defeat, and paying out for it would make
   * quitting a losing siege the correct play.
   */
  var retreatBtn = document.getElementById('rg-retreat');
  var confirmEl  = document.getElementById('rg-confirm');
  var confirmYes = document.getElementById('rg-confirm-yes');
  var confirmNo  = document.getElementById('rg-confirm-no');
  function paintRetreat() {
    if (retreatBtn) retreatBtn.hidden = !S.running || S.over;
  }
  /*
   * A real dialog, not a two-click arm. This throws away up to an hour, and a
   * quiet second click on an icon is not a confirmation anyone would remember
   * making. The siege is held while it is up -- quietly, and only if it was not
   * already paused, so cancelling puts the player back exactly as they were
   * rather than silently un-pausing a siege they had paused themselves.
   */
  var confirmPaused = false;
  function askRetreat() {
    if (!confirmEl || !S.running || S.over) return;
    confirmPaused = !S.paused;
    if (confirmPaused) setPaused(true, true);
    confirmEl.hidden = false;
    if (confirmNo) confirmNo.focus();
  }
  function closeRetreat(resume) {
    if (confirmEl) confirmEl.hidden = true;
    if (resume && confirmPaused) setPaused(false, true);
    confirmPaused = false;
  }
  // Dismissing the send-off just closes it: Begin is already back on the board
  // underneath, so this does not need to start anything itself.
  var defeatOk = document.getElementById('rg-defeat-ok');
  function closeDefeat(focusBegin) {
    var d = document.getElementById('rg-defeat');
    if (!d || d.hidden) return;
    d.hidden = true;
    /*
     * FOCUS GOES SOMEWHERE DELIBERATE. "Hold again" for somebody who
     * pressed Again, because that is what they are about to press; the
     * board itself for somebody who dismissed it, because they closed
     * this to LOOK at something and focus belongs out of the way.
     */
    if (focusBegin && beginBtn) beginBtn.focus();
  }
  if (defeatOk) defeatOk.addEventListener('click', function () { closeDefeat(true); });

  /*
   * -------------------------------------------------------------------
   * THREE WAYS OUT, not two buttons that both do something.
   * -------------------------------------------------------------------
   * REPORTED: "This should have the option to click outside and/or
   * close. Not everyone is going to want to play again or share. Some
   * may just want to close and review the aftermath of the game they
   * just toiled over for half an hour or more."
   *
   * Again and Share were the only exits, and neither of them is "let me
   * look at what just happened" -- which, after half an hour, is the
   * likeliest thing somebody wants. The modal is sitting on top of the
   * exact thing they want to read: the final garrison, the wall, where
   * every location ended up.
   *
   * NOTHING IS LOST BY CLOSING. The run is recorded before this appears
   * (see the post('defeat') above), the saved run is already cleared,
   * and beginBtn is already relabelled "Hold again" underneath. So all
   * three of these just put the result away.
   * -------------------------------------------------------------------
   */
  var defeatEl    = document.getElementById('rg-defeat');
  var defeatClose = document.getElementById('rg-defeat-close');
  if (defeatClose) defeatClose.addEventListener('click', function () { closeDefeat(false); });
  if (defeatEl) {
    /* The backdrop IS this element: it is fixed and inset:0 with the card
       as a flex child, so a click whose target is the container itself
       landed outside the card. Anything inside the card bubbles up with a
       different target and must not close it -- selecting the wave number
       to copy it is a click too. */
    defeatEl.addEventListener('click', function (e) {
      if (e.target === defeatEl) closeDefeat(false);
    });
  }
  /* Escape, last, and only when this is the thing on screen -- the
     retreat confirm has its own answer and must not be stolen from. */
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' && e.key !== 'Esc') return;
    if (!defeatEl || defeatEl.hidden) return;
    if (confirmEl && !confirmEl.hidden) return;
    closeDefeat(false);
  });

  if (retreatBtn) retreatBtn.addEventListener('click', askRetreat);
  if (confirmNo) confirmNo.addEventListener('click', function () { closeRetreat(true); });
  if (confirmYes) {
    confirmYes.addEventListener('click', function () {
      closeRetreat(false);
      clearInterval(S.timer);
      post('abandon', {});
      SAVED = null;
      musicStop();
      tracersClear();
      if (nukeEl) nukeEl.hidden = true;
      // Back to the pre-run board, which is where the "start from scratch"
      // toggle lives -- so restarting from scratch falls out of the controls
      // that already exist rather than needing a second variant of Begin.
      applyBaseline();
      beginBtn.hidden = false;
      beginBtn.textContent = 'Begin the Siege';
      if (resumeBtn) resumeBtn.hidden = true;
      paintPause();
      paintRetreat();
      log('The retreat is sounded. Nothing was scored.');
    });
  }
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) setPaused(true);
  });

  /*
   * THE SCRATCH TOGGLE. Swaps which baseline REALM points at and rebuilds the
   * board, so the choice is visible before you commit to it -- the roster, the
   * levels and the starting wave all change under you as you tick it.
   *
   * Locked while a siege is running: switching baselines mid-run would rebuild
   * the state under the wave that is already walking at you. Remembered, like
   * the sound choice, because someone who wants the hard version usually wants
   * it again next time.
   */
  var scratchBox = document.getElementById('rg-scratch');
  var scratchWrap = document.getElementById('rg-scratch-wrap');
  var blurbRealm = document.getElementById('rg-blurb-realm');
  var blurbScratch = document.getElementById('rg-blurb-scratch');
  function applyBaseline() {
    REALM = (scratchOn && HAS_REALM) ? SCRATCH : SNAPSHOT;
    if (blurbRealm)   blurbRealm.hidden   = scratchOn;
    if (blurbScratch) blurbScratch.hidden = !scratchOn;
    reset();
    render();
  }
  if (scratchBox) {
    try { scratchOn = localStorage.getItem('rg-scratch') === 'on'; } catch (e) {}
    scratchBox.checked = scratchOn;
    scratchBox.addEventListener('change', function () {
      if (S.running) { scratchBox.checked = scratchOn; return; }
      scratchOn = scratchBox.checked;
      try { localStorage.setItem('rg-scratch', scratchOn ? 'on' : 'off'); } catch (e) {}
      applyBaseline();
    });
  }

  var musicBtn = document.getElementById('rg-music');
  var trackSel = document.getElementById('rg-track');
  var volSlider = document.getElementById('rg-vol');
  if (musicBtn) {
    try {
      /*
       * OFF BY DEFAULT ON A PHONE, the same rule the sound effects
       * already follow and for a bigger reason.
       *
       * The tracks are 1.9MB to 4.4MB each and the playlist advances on
       * its own -- forty megabytes of audio in audio/tracks. The effects
       * were gated for phones; the music never was, so a handset on a
       * slow line downloaded and decoded a song nobody asked for while
       * the game was trying to start, and kept doing it track after
       * track for the length of a siege.
       *
       * A COARSE POINTER IS THE QUESTION, not viewport width -- a phone
       * held sideways reports 900-odd pixels and reads as a desktop,
       * which is the mistake the sfx gate had until this morning.
       *
       * STILL ONLY A DEFAULT. An explicit choice is stored and wins, so
       * turning music on once on a phone sticks.
       */
      var stored = localStorage.getItem('rg-music');
      if (stored === 'off') musicOn = false;
      else if (stored === null && window.matchMedia &&
               (window.matchMedia('(max-width:560px)').matches ||
                window.matchMedia('(pointer:coarse)').matches)) musicOn = false;
      var sv = parseInt(localStorage.getItem('rg-musicvol'), 10);
      if (!isNaN(sv)) { musicVol = Math.max(0, Math.min(1, sv / 100)); volSlider.value = sv; }
    } catch (e) {}
    function paintMusic() {
      musicBtn.innerHTML = musicOn ? '&#127925;' : '&#128263;';
      musicBtn.title = musicOn ? 'Mute music' : 'Unmute music';
      musicBtn.setAttribute('aria-pressed', musicOn ? 'true' : 'false');
    }
    musicBtn.addEventListener('click', function () {
      musicOn = !musicOn;
      try { localStorage.setItem('rg-music', musicOn ? 'on' : 'off'); } catch (e) {}
      if (musicOn) { if (S.running) musicStart(); } else { musicStop(); }
      paintMusic();
    });
    trackSel.addEventListener('change', function () { musicLoad(parseInt(this.value, 10) || 0); });
    volSlider.addEventListener('input', function () {
      musicVol = Math.max(0, Math.min(1, parseInt(this.value, 10) / 100));
      if (music) music.volume = musicVol;
      try { localStorage.setItem('rg-musicvol', String(this.value)); } catch (e) {}
    });
    paintMusic();
  }

  /* ---- PERSISTENCE ------------------------------------------------------
   * A siege runs half an hour and the long ones an hour. Losing that to a
   * closed tab is the same failure the pause button exists to prevent, one
   * step further out, so the run is snapshotted and can be picked up again.
   *
   * The server stores what it is told and never scores a snapshot -- the trust
   * boundary and the wall-clock bound on submitted scores are written out in
   * guardians-lib.php. Nothing here is load-bearing for the leaderboard.
   *
   * Every call is fire-and-forget with a swallowed rejection: a save that fails
   * must never interrupt a siege, and a player with a flaky connection should
   * lose the resume, not the game.
   */
  /*
   * -------------------------------------------------------------------
   * THE BLACK BOX.
   * -------------------------------------------------------------------
   * REPORTED all morning: "It keeps freezing and booting me... it kicks
   * me out after about 15 seconds every time", with Safari's own "A
   * problem repeatedly occurred" -- the tab being killed.
   *
   * Three real faults were found and fixed on the way here and none of
   * them was his. The last theory died when he said what he was holding:
   * an iPhone 17. That device does not fall over for a hundred megabytes
   * of pictures, and a run driven from this session at wave 75 -- harder
   * than his 25 -- sits flat at 60MB with no slow frames at all.
   *
   * So the measurements say healthy and his phone says otherwise, and
   * nobody can read a console on a phone -- least of all one whose tab
   * is being killed. This leaves a breadcrumb instead.
   *
   * sendBeacon SURVIVES THE PAGE GOING AWAY, which is the entire reason
   * the browser has it: a fetch started in pagehide is cancelled with
   * the document, a beacon is handed to the browser to deliver on its
   * own. It is also fire-and-forget, so a reporter cannot fail in a way
   * that takes the page down a second time -- which would be a sour way
   * to debug a crash.
   *
   * IT SENDS NOTHING ABOUT THE PLAYER, only about the run: the wave, the
   * tick, what the browser says about its own heap, and which of the
   * three heavy switches were on. The server attaches the id.
   */
  var RG_OPENED = Date.now();
  var rgSaidIt  = 0;
  function rgReport(why, note) {
    /* Twice per load at most, so a flapping visibilitychange cannot turn
       the black box into the thing filling the air. */
    if (rgSaidIt >= 2 || !navigator.sendBeacon) return;
    rgSaidIt++;
    try {
      var mem = (window.performance && performance.memory)
              ? Math.round(performance.memory.usedJSHeapSize / 1048576) : 0;
      var body = JSON.stringify({
        why: why, note: String(note || '').slice(0, 400),
        wave: (S && S.wave) || 0, tick: (S && S.tick) || 0,
        heap: mem, nodes: document.getElementsByTagName('*').length,
        imgs: document.images.length,
        secs: Math.round((Date.now() - RG_OPENED) / 1000),
        fpv: fpvOn ? 1 : 0, sfx: sfxOn ? 1 : 0, music: musicOn ? 1 : 0,
        vw: document.documentElement.clientWidth,
        vh: document.documentElement.clientHeight,
        dpr: String(window.devicePixelRatio || 1),
        ua: navigator.userAgent
      });
      navigator.sendBeacon('ajax/guardians-report.php',
        new Blob([body], {type: 'application/json'}));
    } catch (e) {}
  }
  /* A thrown error is the one thing worth hearing about immediately --
     a crash may never give us a pagehide at all. */
  window.addEventListener('error', function (e) {
    rgReport('error', (e && e.message ? e.message : 'error') + ' @'
           + (e && e.filename ? String(e.filename).split('/').pop() : '?')
           + ':' + (e && e.lineno ? e.lineno : 0));
  });
  window.addEventListener('unhandledrejection', function (e) {
    rgReport('reject', e && e.reason ? String(e.reason) : 'rejection');
  });
  /* And the ordinary way out, which is what a killed tab usually gives
     us: the last frame before it went. */
  document.addEventListener('visibilitychange', function () {
    if (document.hidden && S && S.running) rgReport('hidden', '');
  });

  var SAVE_EVERY = 100;                 // ticks -- 10s, cheap next to a run
  function post(action, extra) {
    // Nothing to save to, so do not ask. Resolves null, which every caller
    // already handles -- that is the same shape a failed request takes.
    if (!LOGGED_IN) return Promise.resolve(null);
    var body = 'action=' + encodeURIComponent(action);
    for (var k in extra) body += '&' + k + '=' + encodeURIComponent(extra[k]);
    return fetch('ajax/guardians-save.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body
    }).then(function (r) { return r.json(); }).catch(function () { return null; });
  }
  /*
   * S.timer is an interval id, not state -- serialising it would restore a
   * number that means nothing in a new page and, worse, read as a live timer.
   * Everything else in S is plain data by construction.
   */
  function snapshot() {
    var out = {};
    for (var k in S) if (k !== 'timer') out[k] = S[k];
    return JSON.stringify({ s: out, seed: SEED, scratch: scratchOn, unitSeq: unitSeq });
  }
  function saveRun() {
    if (!S.running || S.over) return;
    post('save', { state: snapshot(), wave: S.wave });
  }
  // The two moments a run is most likely to be abandoned: the tab going away,
  // and the player pausing to deal with something else.
  window.addEventListener('pagehide', saveRun);
  document.addEventListener('visibilitychange', function () { if (document.hidden) saveRun(); });

  function beginSiege(resumeState) {
    rand = mulberry32(SEED);
    actionLog = [];
    HORDE = VERIFIED.slice();   // frozen for the run: no reshuffling faces
    reset();

    if (resumeState) {
      /*
       * Restore over a freshly reset S rather than replacing it, so a snapshot
       * written by an older build cannot leave a key missing that this build
       * expects -- anything the save does not carry keeps the value reset()
       * just gave it.
       */
      for (var k in resumeState.s) S[k] = resumeState.s[k];
      if (typeof resumeState.unitSeq === 'number') unitSeq = resumeState.unitSeq;
      S.timer = 0;
    }

    S.running = true;
    S.paused = false;        // a fresh siege never opens paused
    S.over = false;
    logEl.innerHTML = '';
    tracersClear();          // no shots left over from the run that just fell
    beginBtn.hidden = true;
    if (resumeBtn) resumeBtn.hidden = true;
    paintPause();            // reveals the pause control, hidden until now
    if (resumeState) {
      log('The siege resumes at wave ' + S.wave + '.');
    } else {
      post('begin', { start_wave: REALM.start, scratch: scratchOn ? 1 : 0 });
      startWave();
    }
    musicStart();
    S.timer = setInterval(step, TICK);
  }

  var fpvLid = document.getElementById('rg-fpv-toggle');
  if (fpvCtx) {
    /* Read BEFORE fpvLoad(), which tears the note up as it reads it. */
    var fpvDied = fpvCrashed();
    fpvSet(fpvLoad());
    if (fpvDied) {
      /*
       * SAY IT, rather than quietly handing back a different game. A view
       * that closed itself and said nothing is indistinguishable from a
       * setting that did not stick, and the player would just open it
       * again and crash again.
       */
      log('The tower view was closed: the last siege on this device ended '
        + 'with the tab shutting down. Open it from the bar above if you want it back.');
    }
    if (fpvLid) fpvLid.addEventListener('click', function () { fpvSet(!fpvOn); });
  } else {
    /* No 2D context at all -- an ancient browser, or a canvas the device
       refused. Take the control away rather than offer a view that cannot
       be drawn. */
    fpvSet(false);
    if (fpvLid) fpvLid.hidden = true;
  }

  beginBtn.addEventListener('click', function () {
    // Pressing Begin on a board with a saved run abandons it. Not scored:
    // abandoning is not defeat, and paying for it would make quitting a losing
    // siege the correct play.
    if (SAVED) { post('abandon', {}); SAVED = null; }
    beginSiege(null);
  });

  var resumeBtn = document.getElementById('rg-resume');
  if (resumeBtn) {
    resumeBtn.addEventListener('click', function () {
      var st = SAVED;
      SAVED = null;
      resumeBtn.hidden = true;
      // The saved run keeps its own scratch flag: resuming must rebuild the
      // baseline it was PLAYED on, not whatever the toggle happens to say now.
      if (st && typeof st.scratch === 'boolean' && st.scratch !== scratchOn) {
        scratchOn = st.scratch;
        if (scratchBox) scratchBox.checked = scratchOn;
        REALM = (scratchOn && HAS_REALM) ? SCRATCH : SNAPSHOT;
      }
      beginSiege(st);
    });
  }

  // applyBaseline, not a bare reset: a remembered "from scratch" choice has to
  // be in force on the first paint, not only after the box is touched again.
  applyBaseline();
})();
</script>

</body>
<script type="text/javascript" src="skulliance.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php include 'dhc-dropmodal.php'; ?>
<?php
$conn->close();
?>
</html>
