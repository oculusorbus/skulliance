<?php
/*
 * lib/dhcmint-lib.php -- minting a Fighter.
 *
 * Digital Hell Citizens 2: Skulliance Fighters. A player assembles a
 * Fighter out of traits they own; this puts that Fighter on chain as a
 * CIP-68 NFT whose metadata can be re-snapshotted when the Fighter
 * changes. It is a NEW policy and must never be conflated with the
 * existing 226-piece DHC2 collection (DHCF_POLICY), which this platform
 * only ever reads.
 *
 * WHY CIP-68 AND NOT CIP-25. A Fighter is not a static picture: traits
 * come off and go on. CIP-25 metadata is written in the minting
 * transaction and is effectively frozen, so a changed Fighter would
 * need a burn and a re-mint -- a new asset, a broken provenance and a
 * ruined rarity table. CIP-68 splits the token in two:
 *
 *   (100) the REFERENCE token, holding the metadata as a datum, which
 *         lives at an address we control and can be spent and re-sent
 *         with new metadata
 *   (222) the USER token, the NFT the player holds and trades
 *
 * Updating is therefore an ordinary transaction, not a re-mint, and the
 * asset the player owns never changes identity.
 *
 * WHY A NATIVE SCRIPT AND NOT A VALIDATOR. The policy is
 * {all: [{sig: <our key>}]} -- one signature, no Plutus. It keeps the
 * collection portable: anyone with the policy key can mint or update
 * from any tooling, forever, with no contract to maintain and no
 * Anvil-shaped dependency. The cost is that the policy never closes, so
 * nothing stops us minting more later. That is not a flaw to be fixed
 * with a time lock -- players mint on demand, so the policy MUST stay
 * open. The supply story is the DB's job, not the script's.
 *
 * THE TETHER, decided 2026-12-10. Holding the NFT is owning the Fighter
 * in game. Only the current holder can re-snapshot it. Trait changes to
 * a MINTED Fighter cannot be saved unless the on-chain update is paid
 * for in the same action, so the NFT always matches the Fighter a buyer
 * receives. The Fighter stays with its last confirmed owner -- listed,
 * lost or stolen, it stays playable -- and migrates only when the NFT
 * is positively seen in ANOTHER registered player's wallet. It must
 * NOT use verify's zero-on-absence path, which sets nfts.user_id = 0
 * when an asset is simply not seen this sweep.
 *
 * NOTHING IN THIS FILE PRINTS.
 */

require_once __DIR__ . '/anvil-lib.php';
require_once __DIR__ . '/cardano-lib.php';
require_once __DIR__ . '/cardano-tx-lib.php';
/*
 * AND IPFS, BECAUSE dhcmint_readiness() ASKS IT A QUESTION.
 *
 * It used to be left to the caller, which worked for every page that pins
 * something and failed for the ones that do not: ajax/mint-build.php never
 * touches IPFS, so it never loaded this -- and then readiness reported
 * "IPFS pinning (lib/ipfs-lib.php not loaded)" and dhcmint_gate() refused the
 * build as "the mint is not configured on preprod". A real rehearsal died on
 * a missing require in a file that had no reason to care.
 *
 * The dependency belongs to whoever has it. This file calls ipfs_configured()
 * and ipfs_why_not(), so this file loads them, and every caller is fixed at
 * once rather than four endpoints each having to remember.
 */
require_once __DIR__ . '/ipfs-lib.php';
/*
 * The measured gateway list. Required HERE rather than left to the caller,
 * for the second time in this file: dhcmint_public_image() called
 * ipfs_gateways() behind a function_exists() guard and nothing loaded the
 * file that defines it, so the guard did its job silently and every Discord
 * announcement fell back to ipfs.io -- which lib/ipfs-gateways.php records as
 * answering this server with 429. A guard that hides a missing dependency is
 * a guard that turns a fatal into a wrong answer.
 */
require_once __DIR__ . '/ipfs-gateways.php';

/*
 * The readers every other page uses -- settings, "is it open", the minted
 * map, the explorer URL. They live in their own file so the Collection can
 * answer "is this one on chain" without loading a transaction builder; this
 * file is the only one that needs both halves.
 */
require_once __DIR__ . '/dhcmint-state.php';

/*
 * AND THE THING THAT ACTUALLY POSTS TO DISCORD.
 *
 * THIRD TIME IN THIS FILE. dhcmint_announce() guarded skl_discordmsg() with
 * function_exists() and NOTHING ON ANY MINT PATH LOADED webhooks.php -- not
 * db.php, not skulliance.php, not the admin page, not the endpoints. So the
 * guard did its job perfectly and every announcement since the feature was
 * built returned false in silence. Not one has ever fired.
 *
 * The harness had a check for this and it was the wrong check: it asserted
 * the GUARD existed, which is the bug, not the fix. A function_exists() guard
 * over a dependency nobody loads does not prevent a failure -- it converts a
 * fatal into a silence, and silence is the one failure nobody reports.
 */
require_once __DIR__ . '/../webhooks.php';

/* ------------------------------------------------------------------ *
 * Configuration.
 * ------------------------------------------------------------------ */

/*
 * THE ASSET NAME IS THE FIGHTER'S NUMBER, SPELLED THE WAY THE PLATFORM
 * ALREADY SPELLS IT -- DHC2F421, not DHCF000421.
 *
 * WHY IT MATTERS AND WHY IT WAS WRONG. These Fighters continue the original
 * Digital Hell Citizens 2 collection rather than starting a new count:
 * DHCF_SERIAL_START is 421 and its comment has said "first number after the
 * collection's range" since the day it was written. The whole platform calls
 * them DHC2F421 -- the Collection, the Arena, the Discord embed, the
 * downloaded filename. Minting them as DHCF000421 would have made the chain
 * the one place using a different name for the same thing, and an asset name
 * cannot be corrected afterwards.
 *
 * SO IT DELEGATES rather than restating the format. Two functions that both
 * know how to spell a serial are two functions that can disagree, and this
 * one already had.
 *
 * ZERO PADDING IS A NO-OP in practice: DHCF_SERIAL_PAD is 3 and no serial is
 * below 421, so every name is the prefix and the bare number. Past 999 they
 * grow a digit, which is why DHC2F1000 sorts before DHC2F421 on a
 * marketplace that sorts by name -- a known, accepted cost of matching the
 * original collection instead of re-padding it.
 */
function dhcmint_asset_plain($serial) {
	$s = (int) $serial;
	if ($s <= 0 || $s > 99999999) throw new InvalidArgumentException('serial out of range');
	if (!function_exists('dhcf_default_name')) {
		/* lib/ is loaded by harnesses that do not pull in the game config. */
		require_once dirname(__DIR__) . '/dhcfighters-config.php';
		return DHCF_SERIAL_PREFIX . str_pad((string) $s, DHCF_SERIAL_PAD, '0', STR_PAD_LEFT);
	}
	return dhcf_default_name($s);
}

/** The collection, as it will read on chain and on every marketplace. */
function dhcmint_collection_name() { return 'Digital Hell Citizens 2: Skulliance Fighters'; }

/*
 * THE POLICY KEY, per network, from a credentials file outside the repo.
 *
 * credentials/dhcmint_credentials.php defines:
 *   $dhcmint_policy_seed_preprod = '<64 hex chars>';
 *   $dhcmint_policy_seed_mainnet = '<64 hex chars>';
 *   $dhcmint_ref_address_preprod = 'addr_test1...';
 *   $dhcmint_ref_address_mainnet = 'addr1...';
 *
 * The seed is 32 bytes of randomness and is the ONLY thing that can
 * ever mint under this policy. Losing it ends the collection; leaking
 * it hands the collection to someone else. It is not in the repo, not
 * in the database, and not recoverable from anything else here.
 */
function dhcmint_config($network) {
	anvil_network_guard($network);
	static $c = null;
	if ($c === null) {
		$c = array(
			'preprod' => array('seed' => '', 'ref' => ''),
			'mainnet' => array('seed' => '', 'ref' => ''),
		);
		$f = dirname(__DIR__) . '/credentials/dhcmint_credentials.php';
		if (is_file($f)) {
			$dhcmint_policy_seed_preprod = ''; $dhcmint_policy_seed_mainnet = '';
			$dhcmint_ref_address_preprod = ''; $dhcmint_ref_address_mainnet = '';
			include $f;
			$c['preprod'] = array('seed' => (string) $dhcmint_policy_seed_preprod,
			                      'ref'  => (string) $dhcmint_ref_address_preprod);
			$c['mainnet'] = array('seed' => (string) $dhcmint_policy_seed_mainnet,
			                      'ref'  => (string) $dhcmint_ref_address_mainnet);
		}
	}
	return $c[$network];
}

/** The policy key pair for a network, or null when not configured. */
function dhcmint_policy_key($network) {
	$cfg = dhcmint_config($network);
	if (!preg_match('/^[0-9a-f]{64}$/i', $cfg['seed'])) return null;
	return cardano_key_from_seed(hex2bin(strtolower($cfg['seed'])));
}

/** The native script. One signature, no time lock -- see the header. */
function dhcmint_policy_script($network) {
	$k = dhcmint_policy_key($network);
	if (!$k) return null;
	return array('type' => 'all', 'scripts' => array(
		array('type' => 'sig', 'keyHash' => $k['keyHash'])));
}

/*
 * WHERE THE REFERENCE TOKENS LIVE.
 *
 * DERIVED FROM THE POLICY KEY by default, rather than being an address
 * from somebody's wallet. That is not a shortcut -- it is the only
 * version that can actually perform an update.
 *
 * A CIP-68 metadata update SPENDS the reference token, so the
 * transaction needs a witness from whatever controls the address it
 * sits at. If that address belonged to a wallet, every re-snapshot
 * would need that wallet to sign, and the whole point of holding the
 * reference token ourselves is that it does not. Deriving the address
 * from the policy key means the ONE signature we already produce
 * covers minting and updating both, and there is one secret to keep
 * instead of two.
 *
 * A configured address still wins if one is set, for anyone who wants
 * the reference tokens somewhere specific -- but then updates need
 * that key, and nothing here can sign for it.
 */
function dhcmint_ref_address($network) {
	$cfg = dhcmint_config($network);
	if ($cfg['ref'] !== '') return $cfg['ref'];
	$k = dhcmint_policy_key($network);
	if (!$k) return '';
	return cardano_enterprise_address($k['keyHash'], $network);
}

/** Can we sign a spend from the reference address? Only if we derived it. */
function dhcmint_ref_is_ours($network) {
	$cfg = dhcmint_config($network);
	if ($cfg['ref'] === '') return true;
	$k = dhcmint_policy_key($network);
	return $k && strcasecmp($cfg['ref'], cardano_enterprise_address($k['keyHash'], $network)) === 0;
}

/*
 * The policy id, COMPUTED HERE and then cached in the database.
 *
 * It used to be asked of Anvil, which was the wrong shape and only
 * became obvious when their key refused the call: a policy id is a
 * BLAKE2b-224 hash of the script. It is not granted, it cannot be
 * revoked, and it is identical whoever computes it -- so the single
 * most fundamental value in the collection should not depend on a
 * third party being reachable, in funds, or willing.
 *
 * Cached anyway, because it must never be allowed to DRIFT. The stored
 * value is the one the collection is published under; if the computed
 * one stops matching it, the seed has changed underneath us and minting
 * must stop rather than quietly start a second collection.
 */
function dhcmint_policy_id($conn, $network, $refresh = false) {
	dhcmint_install($conn);
	$row = dhcmint_setting($conn, "policy_id_$network");
	if ($row !== '' && !$refresh) return $row;

	$script = dhcmint_policy_script($network);
	if (!$script) return '';
	try { $id = cardano_policy_id($script); }
	catch (Exception $e) { return ''; }
	if (!preg_match('/^[0-9a-f]{56}$/i', $id)) return '';

	if ($row === '') dhcmint_set_setting($conn, "policy_id_$network", $id);
	return $id;
}

/* ------------------------------------------------------------------ *
 * Storage.
 * ------------------------------------------------------------------ */

/*
 * THE COLUMNS dhc_mints MUST HAVE, and the reason this list exists separately
 * from the CREATE TABLE below.
 *
 * CREATE TABLE IF NOT EXISTS does nothing to a table that already exists, so a
 * row created under an older schema keeps that schema forever and every write
 * naming a newer column fails whole -- silently, because the write was
 * @-suppressed and its return ignored. Adding a column to the CREATE TABLE is
 * therefore only half a migration; it has to be added here too.
 */
function dhcmint_columns() {
	return array(
		'fighter_id' => 'INT UNSIGNED NOT NULL',
		'serial'     => 'INT UNSIGNED NOT NULL',
		'user_id'    => 'INT UNSIGNED NOT NULL DEFAULT 0',
		'network'    => "ENUM('preprod','mainnet') NOT NULL",
		'state'      => "ENUM('requested','rejected','approved','draft','pinned','built','submitted','confirmed','failed') NOT NULL DEFAULT 'draft'",
		'policy_id'  => "CHAR(56) NOT NULL DEFAULT ''",
		'asset_name' => "VARCHAR(64) NOT NULL DEFAULT ''",
		'image_cid'  => "VARCHAR(128) NOT NULL DEFAULT ''",
		'pinned_by'  => "VARCHAR(24) NOT NULL DEFAULT ''",
		'traits'     => 'TEXT NULL',
		'metadata'   => 'MEDIUMTEXT NULL',
		'dest_addr'  => "VARCHAR(140) NOT NULL DEFAULT ''",
		'tx_body'    => 'MEDIUMTEXT NULL',
		'tx_hash'    => "CHAR(64) NOT NULL DEFAULT ''",
		/* The datum update is a SECOND transaction against the same row, so it
		   needs its own body and hash -- reusing tx_body would overwrite the
		   mint, which is the one thing that must stay recoverable. */
		'update_body' => 'MEDIUMTEXT NULL',
		'update_tx'   => "CHAR(64) NOT NULL DEFAULT ''",
		'updated_cid' => "VARCHAR(128) NOT NULL DEFAULT ''",
		/* THE APPROVAL TRAIL. Who let this one through, when, and why one was
		   turned away -- a rejection with no reason is an argument later. */
		'requested_at' => 'DATETIME NULL',
		'approved_by'  => 'INT UNSIGNED NOT NULL DEFAULT 0',
		'approved_at'  => 'DATETIME NULL',
		/* TEXT, not VARCHAR(300). The reason is read by the player, and what
		   it has to carry is the conflict AND what will be done about it --
		   "the left arm draws over the weapon at full size; I am reordering
		   those two layers, try again after the next art drop" does not fit
		   in a tweet. */
		'reject_reason' => "TEXT NULL",
		/* When the last revise note was sent. The note itself lives in
		   reject_reason -- one field for "what I told them", whether it ended
		   in a revise or, for old rows, a refusal. */
		'revised_at'    => "DATETIME NULL",
		/*
		 * WHAT WAS APPROVED, not merely that something was.
		 *
		 * The gate used to accept any non-empty approved_at, so a player could
		 * ask, be approved, then rebuild the Fighter into something nobody had
		 * looked at and mint it on the old yes. Binding the approval to the
		 * trait set closes that: change one piece and the approval no longer
		 * matches, so it lapses and has to be asked for again.
		 */
		'approved_hash' => "CHAR(40) NOT NULL DEFAULT ''",
		/* What they chose to add on top, and where they sent it. Kept because
		   "what has the artist's fund actually received" has to stay
		   answerable, and a tip is indistinguishable from the price once both
		   are lovelace in the same output. */
		'tip_usd'       => "DECIMAL(10,2) NOT NULL DEFAULT 0",
		'tip_to'        => "VARCHAR(16) NOT NULL DEFAULT ''",
		'confirmed_at' => 'DATETIME NULL',
		/* The nfts row this became, so the platform and the chain agree. */
		'nft_id'       => 'INT UNSIGNED NOT NULL DEFAULT 0',
		/* WHO SPENT THE TRAITS. user_id follows the token when a Fighter is
		   sold; this does not. Minting consumes the builder's traits
		   permanently, so the ledger needs to remember whose they were long
		   after the Fighter belongs to somebody else. */
		'built_by'     => 'INT UNSIGNED NOT NULL DEFAULT 0',
		/* WHAT IT COST AND WHAT THAT WAS WORTH AT THE TIME. The price is set
		   in dollars and collected in ADA, so three numbers diverge from the
		   moment of the mint: what was charged, what was received, and what
		   that is worth now. Recording the rate is what makes "how much does
		   the artist's fund actually owe him" answerable later. */
		'price_usd'     => "DECIMAL(10,2) NOT NULL DEFAULT 0",
		'ada_rate'      => "DECIMAL(16,8) NOT NULL DEFAULT 0",
		'paid_treasury' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
		'paid_artist'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
		/* Set when a minted Fighter is re-kitted: the chain is now behind. */
		'datum_stale'  => 'TINYINT(1) NOT NULL DEFAULT 0',
		/* WHICH BUILD WE HAVE ALREADY ANNOUNCED AS NEEDING A LOOK.
		   A flag cannot carry this: datum_stale goes to 1 on the first
		   change and nothing ever clears it, so a second change would
		   never be announced. Holding the hash we told the channel
		   about means each distinct new build announces exactly once,
		   and a Fighter edited three times says so three times. */
		'told_hash'    => "CHAR(64) NOT NULL DEFAULT ''",
		'error'      => "VARCHAR(500) NOT NULL DEFAULT ''",
		'created_at' => 'DATETIME NOT NULL',
		'updated_at' => 'DATETIME NOT NULL',
	);
}

/** Add any column dhc_mints is missing. Returns the ones it added. */
function dhcmint_reconcile_columns($conn) {
	$have = array(); $live = array();
	$r = @$conn->query('SHOW COLUMNS FROM dhc_mints');
	if (!$r) return array();
	while ($row = $r->fetch_assoc()) {
		$have[strtolower($row['Field'])] = true;
		$live[strtolower($row['Field'])] = (string) $row['Type'];
	}

	$added = array();
	foreach (dhcmint_columns() as $col => $def) {
		if (isset($have[$col])) continue;
		if (@$conn->query("ALTER TABLE dhc_mints ADD COLUMN `$col` $def")) $added[] = $col;
		else error_log("dhcmint: could not add dhc_mints.$col: " . $conn->error);
	}

	/*
	 * AND A COLUMN THAT EXISTS CAN STILL BE THE WRONG SHAPE.
	 *
	 * This only ever ADDED missing columns, which left the worse half of the
	 * same bug in place: `state` is an ENUM, the live table was created
	 * before 'requested', 'rejected' and 'approved' were values of it, and
	 * MySQL outside strict mode stores '' for an ENUM value it does not
	 * recognise and merely raises a warning.
	 *
	 * SO THE WRITE SUCCEEDS AND THE VALUE IS LOST. dhcmint_set_state() saw an
	 * UPDATE with no error, returned true, the endpoint answered ok, the page
	 * moved on to "waiting for review" -- and the queue, which asks for
	 * state IN ('requested'), found nothing. A player had asked and there was
	 * no record of it anywhere, with every layer reporting success.
	 *
	 * WIDENING AN ENUM ONLY, never narrowing: adding values cannot touch a
	 * stored row, where removing one would silently blank every row holding
	 * it -- which is the exact failure this is here to repair.
	 */
	$widened = array();

	/*
	 * A COLUMN CAN ALSO BE TOO SMALL RATHER THAN TOO NARROW. Same family as
	 * the ENUM below and the same rule: WIDENING ONLY. Growing a VARCHAR, or
	 * promoting one to TEXT, cannot lose a stored row; shrinking silently
	 * truncates every row that was longer, which is the damage this whole
	 * function exists to avoid causing.
	 */
	foreach (dhcmint_columns() as $col => $def) {
		if (!isset($live[$col])) continue;
		$wantText = stripos($def, 'text') === 0;
		$isText   = stripos($live[$col], 'text') !== false;
		$wantLen  = preg_match('~varchar\((\d+)\)~i', $def, $a1) ? (int) $a1[1] : 0;
		$haveLen  = preg_match('~varchar\((\d+)\)~i', $live[$col], $a2) ? (int) $a2[1] : 0;
		$grow = ($wantText && !$isText) || ($wantLen && $haveLen && $wantLen > $haveLen);
		if (!$grow) continue;
		if (@$conn->query("ALTER TABLE dhc_mints MODIFY `$col` $def")) {
			$widened[] = $col;
			error_log("dhcmint: widened dhc_mints.$col to $def");
		} else {
			error_log("dhcmint: could not widen dhc_mints.$col: " . $conn->error);
		}
	}

	foreach (dhcmint_columns() as $col => $def) {
		if (!isset($live[$col]) || stripos($def, 'enum(') !== 0) continue;
		$wantVals = dhcmint_enum_values($def);
		$haveVals = dhcmint_enum_values($live[$col]);
		if (!$wantVals || !array_diff($wantVals, $haveVals)) continue;
		/* Union, so a value only on the live table is never dropped. */
		$merged = array_values(array_unique(array_merge($haveVals, $wantVals)));
		$sql    = "ALTER TABLE dhc_mints MODIFY `$col` ENUM('" . implode("','", $merged) . "')"
		        . (stripos($def, 'not null') !== false ? ' NOT NULL' : '')
		        . (preg_match("~default\s+'([^']*)'~i", $def, $d) ? " DEFAULT '" . $d[1] . "'" : '');
		if (@$conn->query($sql)) {
			$widened[] = $col;
			error_log("dhcmint: widened dhc_mints.$col to " . implode(',', $merged));
		} else {
			error_log("dhcmint: could not widen dhc_mints.$col: " . $conn->error);
		}
	}

	return array_merge($added, $widened);
}

/** The values inside an ENUM(...) definition, lowercase-insensitive, in order. */
function dhcmint_enum_values($def) {
	if (!preg_match('~enum\s*\((.*?)\)~is', (string) $def, $m)) return array();
	preg_match_all("~'((?:[^']|'')*)'~", $m[1], $v);
	return array_map(function ($x) { return str_replace("''", "'", $x); }, $v[1]);
}

function dhcmint_install($conn) {
	static $done = false;
	if ($done) return true;
	$done = true;

	@$conn->query(
		"CREATE TABLE IF NOT EXISTS dhc_mint_settings (
			k  VARCHAR(64) NOT NULL,
			v  VARCHAR(255) NOT NULL DEFAULT '',
			PRIMARY KEY (k)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	/*
	 * ONE ROW PER FIGHTER PER NETWORK. The unique key is what stops a
	 * double mint: two presses of the button race to INSERT and the
	 * second one loses, rather than both reaching Anvil. Preprod and
	 * mainnet are separate rows deliberately, so a Fighter can be
	 * rehearsed on preprod and still minted for real afterwards.
	 */
	@$conn->query(
		"CREATE TABLE IF NOT EXISTS dhc_mints (
			id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
			fighter_id  INT UNSIGNED NOT NULL,
			serial      INT UNSIGNED NOT NULL,
			user_id     INT UNSIGNED NOT NULL DEFAULT 0,
			network     ENUM('preprod','mainnet') NOT NULL,
			state       ENUM('requested','rejected','approved','draft','pinned','built','submitted','confirmed','failed')
			              NOT NULL DEFAULT 'draft',
			policy_id   CHAR(56)     NOT NULL DEFAULT '',
			asset_name  VARCHAR(64)  NOT NULL DEFAULT '',
			image_cid   VARCHAR(128) NOT NULL DEFAULT '',
			pinned_by   VARCHAR(24)  NOT NULL DEFAULT '',
			traits      TEXT         NULL,
			metadata    MEDIUMTEXT   NULL,
			dest_addr   VARCHAR(140) NOT NULL DEFAULT '',
			tx_body     MEDIUMTEXT   NULL,
			tx_hash     CHAR(64)     NOT NULL DEFAULT '',
			update_body MEDIUMTEXT   NULL,
			update_tx   CHAR(64)     NOT NULL DEFAULT '',
			updated_cid VARCHAR(128) NOT NULL DEFAULT '',
			requested_at  DATETIME NULL,
			approved_by   INT UNSIGNED NOT NULL DEFAULT 0,
			approved_at   DATETIME NULL,
			reject_reason TEXT         NULL,
			revised_at    DATETIME     NULL,
			approved_hash CHAR(40)     NOT NULL DEFAULT '',
			tip_usd       DECIMAL(10,2) NOT NULL DEFAULT 0,
			tip_to        VARCHAR(16)  NOT NULL DEFAULT '',
			confirmed_at  DATETIME NULL,
			nft_id        INT UNSIGNED NOT NULL DEFAULT 0,
			built_by      INT UNSIGNED NOT NULL DEFAULT 0,
			price_usd     DECIMAL(10,2) NOT NULL DEFAULT 0,
			ada_rate      DECIMAL(16,8) NOT NULL DEFAULT 0,
			paid_treasury BIGINT UNSIGNED NOT NULL DEFAULT 0,
			paid_artist   BIGINT UNSIGNED NOT NULL DEFAULT 0,
			datum_stale   TINYINT(1) NOT NULL DEFAULT 0,
			error       VARCHAR(500) NOT NULL DEFAULT '',
			created_at  DATETIME     NOT NULL,
			updated_at  DATETIME     NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY one_per_network (fighter_id, network),
			KEY by_state (network, state),
			KEY by_user (user_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

	/* And bring an older table up to that shape -- see dhcmint_columns(). */
	dhcmint_reconcile_columns($conn);
	return true;
}

function dhcmint_row($conn, $fighterId, $network) {
	dhcmint_install($conn);
	$r = @$conn->query(sprintf(
		"SELECT * FROM dhc_mints WHERE fighter_id=%d AND network='%s'",
		(int) $fighterId, $conn->real_escape_string($network)));
	return $r ? $r->fetch_assoc() : null;
}

/** Move a row on, recording why if it failed. Returns false if nothing changed. */
function dhcmint_set_state($conn, $id, $state, $fields = array(), $error = '') {
	$sets = array("state='" . $conn->real_escape_string($state) . "'",
	              "error='" . $conn->real_escape_string(mb_substr($error, 0, 500)) . "'",
	              "updated_at=NOW()");
	foreach ($fields as $k => $v) {
		if (!preg_match('/^[a-z_]+$/', $k)) continue;
		$sets[] = "$k='" . $conn->real_escape_string((string) $v) . "'";
	}
	$sql = 'UPDATE dhc_mints SET ' . implode(',', $sets) . ' WHERE id=' . (int) $id;
	$ok  = (bool) @$conn->query($sql);

	/*
	 * AN UPDATE THAT SUCCEEDS IS NOT A VALUE THAT STORED.
	 *
	 * `state` is an ENUM, and MySQL outside strict mode answers an
	 * unrecognised ENUM value by storing '' and raising a WARNING -- not an
	 * error. query() returns true, $conn->error is empty, and the row now
	 * holds nothing. That is how a player's mint request vanished with every
	 * layer above it reporting success: the endpoint said ok, the page moved
	 * to "waiting for review", and the queue asking for state='requested'
	 * found an empty table.
	 *
	 * So the value is READ BACK. One cheap SELECT against a write that only
	 * happens a handful of times per mint, in exchange for the one failure
	 * mode that cannot be seen from any log.
	 */
	if ($ok && $state !== '') {
		$chk = @$conn->query('SELECT state FROM dhc_mints WHERE id=' . (int) $id . ' LIMIT 1');
		$got = $chk && $chk->num_rows ? (string) $chk->fetch_assoc()['state'] : null;
		if ($got !== null && $got !== $state) {
			error_log('dhcmint_set_state(' . (int) $id . ' -> ' . $state . '): the column kept "'
			        . $got . '" instead. The state ENUM is probably missing that value -- '
			        . 'dhcmint_reconcile_columns() widens it.');
			$ok = false;
		}
	}
	/*
	 * A FAILED WRITE HAS TO BE AUDIBLE. Every caller ignored this return, so
	 * ajax/mint-prepare.php reported {"ok":true,"state":"pinned"} while the
	 * row still said 'failed' from an old attempt -- and Build then refused
	 * with "prepare this Fighter first" about a Fighter that had just been
	 * prepared twice. The page and the database disagreed and nothing said so.
	 */
	if (!$ok) error_log('dhcmint_set_state(' . (int) $id . ' -> ' . $state . '): ' . $conn->error);
	return $ok;
}

/** Why the last dhcmint_set_state() failed, for an endpoint that wants to say. */
function dhcmint_db_error($conn) { return (string) $conn->error; }

/* ------------------------------------------------------------------ *
 * The picture.
 * ------------------------------------------------------------------ */

/*
 * A FIGHTER AT FULL RESOLUTION.
 *
 * dhcf_render_fighter() already composites a Fighter, and deliberately
 * caps at 1000px because that is the size of the web art it draws from.
 * That is right for the platform and wrong for a mint: the masters are
 * 2500px and what goes on chain should be the real thing.
 *
 * So this walks the SAME layer list -- dhcf_layers(), which is the one
 * place that knows about armless torsos, single-sided arms and two-part
 * companions -- and resolves each layer to its 2500px original instead.
 * Reusing that function rather than reimplementing the order is the
 * whole point: the minted picture must be the picture the player built.
 *
 * Returns array('ok','path','missing') -- `missing` lists any layer
 * with no full-resolution source, and ok is false if there are any. A
 * mint image that quietly fell back to 1000px art would be the kind of
 * mistake nobody notices until it is immutable.
 */
/*
 * LOAD A LAYER WHATEVER IT IS.
 *
 * The web art is PNG throughout, so the first version of this assumed
 * the masters were too. They are not: 42 of the 45 BACKGROUNDS are
 * full-resolution JPEG, which is the right call for opaque art and
 * silently returned false here. Everything with transparency -- every
 * body part -- is PNG, and must stay PNG.
 */
function dhcmint_load_image($file) {
	$info = @getimagesize($file);
	if (!$info) return null;
	switch ($info[2]) {
		case IMAGETYPE_PNG:  $im = @imagecreatefrompng($file);  break;
		case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($file); break;
		case IMAGETYPE_WEBP: $im = @imagecreatefromwebp($file); break;
		case IMAGETYPE_GIF:  $im = @imagecreatefromgif($file);  break;
		default: return null;
	}
	if (!$im) return null;
	imagealphablending($im, true);
	imagesavealpha($im, true);
	return $im;
}

function dhcmint_render($traits, $serial, $outPath, $size = 2500) {
	$root = dirname(__DIR__) . '/dhc';
	if (!function_exists('dhcf_layers')) {
		$lib = dirname(__DIR__) . '/dhcfighters-lib.php';
		if (is_file($lib)) @require_once $lib;
	}
	if (!function_exists('dhcf_layers')) {
		return array('ok' => false, 'path' => '', 'missing' => array('dhcf_layers() unavailable'));
	}

	$idx = json_decode(@file_get_contents($root . '/web/trait-index.json'), true) ?: array();

	/*
	 * THE WEBROOT MATTERS. dhcf_layers() only emits the neckfill layer
	 * when it is given one and can see the file -- and without it a
	 * minted Fighter has a HOLE AT THE NECK with the background showing
	 * through, because the neck socket is a gap that one flat shape
	 * behind the torso closes. Calling it with no webroot silently
	 * dropped that layer.
	 */
	$webroot = $root . '/web';

	/* Where a 2500px source lives, by category. Torso-noarms comes from
	   the mint folder armless-stamp.php writes; everything else from the
	   original delivery folders, category first (Heads and Torsos share
	   filenames -- see armless-stamp.php). */
	$dirsFor = function ($cat) use ($root) {
		$pref = array(
			'torso' => array('_originals/Torsos'), 'head' => array('_originals/Heads'),
			'headgear' => array('_originals/Headpieces'), 'arms' => array('_originals/Augmented Arms'),
			'weapon' => array('_originals/Weapons'), 'companion' => array('_originals/Pets'),
			'companion-front' => array('_originals/Pets'),
			'effects' => array('_originals/Effects'), 'background' => array('_originals/Backgrounds'),
			'torso-noarms' => array('mint/torso-noarms'),
		);
		$fall = array('DHC New traits', 'Missing Traits', 'New traits Nov 29',
		              '_originals/Torsos', '_originals/Heads', '_originals/Headpieces',
		              '_originals/Augmented Arms', '_originals/Weapons', '_originals/Pets',
		              '_originals/Effects', '_originals/Backgrounds');
		$out = array();
		foreach (array_merge($pref[$cat] ?? array(), $fall) as $d) $out[] = "$root/$d";
		return $out;
	};

	$im = imagecreatetruecolor($size, $size);
	imagealphablending($im, false);
	imagesavealpha($im, true);
	imagefilledrectangle($im, 0, 0, $size - 1, $size - 1, imagecolorallocatealpha($im, 0, 0, 0, 127));
	imagealphablending($im, true);

	$missing = array();
	foreach (dhcf_layers($traits, $webroot) as $L) {
		$cat = $L['cat']; $slug = $L['slug'];
		/* The source filename comes from the index for a real slot; the
		   derived directories reuse the filename of the trait they mirror. */
		/*
		 * ONE FLAT FOLDER FIRST. dhc/collect-masters.php consolidates
		 * every master into mint/masters/<category>/<slug>.<ext>, which
		 * is the same shape as web/1000 and puts the CATEGORY IN THE
		 * PATH -- so C73.png being both a head and a torso stops being a
		 * trap instead of being worked around. It is also the one folder
		 * that gets uploaded to the server.
		 *
		 * The old five-directory search stays as a fallback so a working
		 * copy that has not run the collector still renders.
		 */
		$file = '';
		foreach (array('png', 'PNG', 'jpg', 'JPG', 'jpeg', 'webp') as $ext) {
			$try = "$root/mint/masters/$cat/$slug.$ext";
			if (is_file($try)) { $file = $try; break; }
		}

		if ($file === '') {
			$lookupCat = ($cat === 'torso-noarms') ? 'torso'
			           : (($cat === 'companion-front') ? 'companion' : $cat);
			$src = (string) ($idx[$lookupCat][$slug]['source'] ?? '');
			if ($src !== '') {
				foreach ($dirsFor($cat) as $d) {
					if (!is_dir($d)) continue;
					foreach (scandir($d) as $f) if (strcasecmp($f, $src) === 0) { $file = "$d/$f"; break 2; }
				}
			}
		}
		if ($file === '') { $missing[] = "$cat/$slug"; continue; }

		$layer = dhcmint_load_image($file);
		if (!$layer) { $missing[] = "$cat/$slug (unreadable)"; continue; }
		$lw = imagesx($layer); $lh = imagesy($layer);

		/* A single-sided arm restores half of the normal torso. The clip is
		   a percentage of width, the same DHCF_ONE_ARM_SPLIT the canvas and
		   the Discord render use, so all three agree. */
		$sx = 0; $sw = $lw;
		if (!empty($L['clip'])) {
			$cut = (int) round($lw * (defined('DHCF_ONE_ARM_SPLIT') ? DHCF_ONE_ARM_SPLIT : 50) / 100);
			if ($L['clip'] === 'right') { $sx = $cut; $sw = $lw - $cut; }
			else                        { $sx = 0;    $sw = $cut; }
		}
		$dx = (int) round($sx * $size / $lw);
		$dw = (int) round($sw * $size / $lw);
		/*
		 * NUDGE IS A PERCENTAGE OF HEIGHT, not a per-mille. dhcf_layers()
		 * returns DHCF_NUDGE's pixels-of-1000 already divided by ten, and
		 * the sandbox applies it as translateY(n%). Dividing by 1000 here
		 * made every nudge a tenth of what the platform draws -- 6px where
		 * the canvas moves 57 -- so a minted Fighter would not have matched
		 * the one the player built. Invisible until a per-torso weapon
		 * offset made the numbers big enough to notice.
		 */
		$dy = (int) round(((float) ($L['nudge'] ?? 0) / 100) * $size);

		imagecopyresampled($im, $layer, $dx, $dy, $sx, 0, $dw, $size, $sw, $lh);
	}

	if ($missing) return array('ok' => false, 'path' => '', 'missing' => $missing);

	@mkdir(dirname($outPath), 0775, true);

	/*
	 * LOSSLESS WEBP, NOT PNG, AND NOT LOSSY WEBP.
	 *
	 * MEASURED ON A REAL FIGHTER at 2500px: PNG 4.44 MB, WebP lossless
	 * 2.33 MB -- 48% smaller and PIXEL-IDENTICAL, which is a guarantee of the
	 * format rather than a judgement about how it looks. That nearly doubles
	 * what fits in the IPFS allowance: storage, not file count, is what binds,
	 * and 1 GB holds 225 PNGs against 428 of these. The platform already has
	 * more than 400 Fighters, so PNG could not have minted even the ones that
	 * exist.
	 *
	 * LOSSY WAS OFFERED AND REFUSED, correctly. q90 is 0.73 MB and the mean
	 * error is only 1.05/255 -- but the WORST single channel moved by 100,
	 * and this art is hard-edged line work where that lands exactly on the
	 * edges. An average is the wrong statistic for a picture.
	 *
	 * THE FORMAT IS PERMANENT PER TOKEN, so this changes nothing already
	 * minted. The preprod rehearsal token keeps its PNG, which is what a
	 * rehearsal is for.
	 */
	if (!function_exists('imagewebp') || !defined('IMG_WEBP_LOSSLESS')) {
		return array('ok' => false, 'path' => '', 'missing' => array(),
		             'error' => 'this PHP build cannot write lossless WebP');
	}
	$ok = imagewebp($im, $outPath, IMG_WEBP_LOSSLESS);
	return array('ok' => (bool) $ok, 'path' => $ok ? $outPath : '', 'missing' => array());
}

/* ------------------------------------------------------------------ *
 * The metadata.
 * ------------------------------------------------------------------ */

/*
 * CIP-68 datum for the (100) reference token.
 *
 * Anvil wraps this into the on-chain datum; what we supply is the
 * metadata map. The field names are the CIP-25 ones because every
 * marketplace already reads them, and the traits go in as top-level
 * keys so they show as attributes rather than as a blob.
 *
 * `image` is an ipfs:// URI. It is REQUIRED -- a mint with no pinned
 * image is a token pointing at nothing, so this throws rather than
 * emitting a placeholder.
 */
function dhcmint_metadata($fighter, $traits, $imageCid, $network) {
	if ($imageCid === '') throw new InvalidArgumentException('no image CID: refusing to build metadata');

	$serial = (int) $fighter['serial'];
	$name   = trim((string) ($fighter['name'] ?? ''));
	/*
	 * AN UNNAMED FIGHTER DOES NOT MINT. Owner's rule: every piece in this
	 * collection has a name its builder chose, which is most of what makes a
	 * collection of assembled characters worth looking at.
	 *
	 * SO THIS REFUSES RATHER THAN FALLING BACK. It briefly derived a name from
	 * the serial -- first "Fighter #449", then DHC2F449 to match what the
	 * platform calls an unnamed Fighter -- and both are the wrong shape of
	 * answer once naming is required: a Fighter minting under its own number
	 * is the rule being bypassed quietly rather than enforced. Same reasoning
	 * as the missing image CID above and the unresolvable trait name below.
	 *
	 * dhcmint_gate() refuses it first, with a message the player can act on.
	 * This is the backstop for any other caller.
	 */
	if ($name === '') {
		throw new InvalidArgumentException('that Fighter has no name: refusing to mint it unnamed');
	}

	/*
	 * ONLY WHAT IS NECESSARY. Three fields and the traits, and every one of
	 * them had to earn its place, because a key here is permanent.
	 *
	 * CIP-68 requires `name` and `image` for a 222 token and makes
	 * mediaType, description and files optional. mediaType stays because a
	 * wallet needs to know how to render the thing.
	 *
	 * WHAT WAS CUT AND WHY:
	 *
	 *   description  Held the collection name, which is not a description of
	 *                anything. Duplicated `collection` exactly.
	 *   collection   Not a CIP-68 field. Marketplaces group by POLICY ID and
	 *                carry their own verified name for it, so this was a
	 *                string nobody reads.
	 *   files        A single PNG already fully described by `image` and
	 *                `mediaType`. The array exists for assets with several
	 *                media or a high-resolution variant; ours has one file,
	 *                so it restated the two fields above and the name.
	 *   recipe       The slugs and the layering rules version. Re-rendering a
	 *                lapsed pin does need them, but dhc_mints.traits already
	 *                freezes them at Prepare, so the chain was insurance
	 *                against losing the database as well.
	 *   serial       THE ASSET NAME IS THE SERIAL. DHC2F449 contains 449, and
	 *                nothing can read this datum without knowing the asset name
	 *                it hung off, so the field restated the token's own
	 *                identity. Kept for one turn on the argument that an
	 *                unpadded name sorts wrongly past 999 and a numeric field
	 *                fixes it -- which does not survive contact with an actual
	 *                marketplace, since they sort by price, rarity rank and
	 *                name, not by arbitrary numeric attributes. An unnamed
	 *                Fighter still carries its number in `name` by the fallback
	 *                above ("Fighter #449").
	 *
	 * The key set is asserted in dhcmint-harness.php. Adding to it is a
	 * decision, not a convenience.
	 */
	$meta = array(
		'name'      => $name,
		'image'     => 'ipfs://' . $imageCid,
		'mediaType' => 'image/webp',
	);

	/*
	 * Traits as attributes, using the trait NAMES rather than the slugs.
	 * The slug is an implementation detail; the name is the thing the
	 * trait audit has been settling and the thing a marketplace shows.
	 *
	 * SLOTS ARE NOT CATEGORIES. A Fighter wears two effects, in slots
	 * called effects1 and effects2, but the trait index only has
	 * "effects" -- so looking the name up by slot silently found nothing
	 * and fell back to printing the slug. That was live on the admin
	 * preview as "Effects1": "digital-fire" and would have minted that
	 * way.
	 */
	/*
	 * THE SAME TRAITS THE PICTURE WAS DRAWN FROM, not the raw stored list.
	 *
	 * A headgear or companion the head refuses is dropped by dhcf_layers(),
	 * so it is not in the image -- and this used to walk the stored array and
	 * name it anyway. The token would have carried a trait its own artwork
	 * does not show, permanently, and the reviewer could not have caught it
	 * because the composite they approve is the correct one.
	 */
	if (function_exists('dhcf_effective_traits')) $traits = dhcf_effective_traits($traits);

	$idx = json_decode(@file_get_contents(dirname(__DIR__) . '/dhc/web/trait-index.json'), true) ?: array();
	foreach ($traits as $slot => $slug) {
		if ($slug === '' || $slug === null) continue;

		/*
		 * dhcf_slot_category() IS THE MAPPING. Hand-rolling it caught
		 * effects1 and effects2 by stripping digits and then missed
		 * weaponBack entirely, which minted as "electric-morning-star"
		 * -- a slug, in the one place a slug must never appear. The
		 * platform already knows that weaponBack and weapon are both
		 * the weapon category; asking it is the whole fix.
		 */
		$cat = function_exists('dhcf_slot_category') ? dhcf_slot_category($slot) : $slot;
		if (!isset($idx[$cat])) $cat = rtrim($slot, '0123456789');
		if (!isset($idx[$cat])) $cat = $slot;

		/*
		 * AND IT REFUSES RATHER THAN FALLING BACK TO THE SLUG.
		 *
		 * This line used to end in `?? $slug`, which is how
		 * "electric-morning-star" reached a rehearsal's metadata: the slot
		 * lookup missed, nothing said so, and a slug went in the one place a
		 * slug must never appear. A metadata key is permanent, so the
		 * failure has to be loud at build time and not visible for the first
		 * time on a marketplace.
		 *
		 * It throws for the same reason the missing image CID does, two
		 * dozen lines up: there is no useful partial answer here.
		 */
		$label = dhcmint_slot_label($slot);
		if (!isset($idx[$cat][$slug]['name']) || trim((string) $idx[$cat][$slug]['name']) === '') {
			throw new RuntimeException("no trait name for $slot/$slug"
				. " (looked in '$cat'): refusing to mint a slug as $label");
		}
		$meta[$label] = (string) $idx[$cat][$slug]['name'];
	}

	/*
	 * AND NOTHING ELSE. A `recipe` key carrying the slugs and
	 * DHCF_RULES_VERSION was added here and removed: re-rendering a lapsed pin
	 * byte-identically does need the slugs, but dhc_mints.traits already
	 * freezes them server-side at Prepare ("the slugs that made this picture"),
	 * so the chain was only insurance against losing the database as well. That
	 * is not worth a nested map of slugs in a record whose whole point this
	 * week has been that it reads in clean display names.
	 *
	 * The key set above is asserted in dhcmint-harness.php. Anything new here
	 * is permanent and unremovable, so it has to be argued for, not added
	 * because it was cheap.
	 */
	return $meta;
}

/**
 * What a slot is called in the metadata a marketplace shows.
 *
 * The slot names are internal -- weaponBack, effects1, effects2 -- and
 * a buyer should never see one. Second effects slot reads as "Effects
 * 2"; the first is just "Effects", because "Effects 1" implies a set
 * where there is only sometimes one.
 */
/*
 * WHAT A SLOT IS CALLED IN THE METADATA, which is dhcf_slot_label() and
 * nothing of its own.
 *
 * IT HAD ITS OWN LIST AND THE LIST WAS WRONG. It said "Effects" where the
 * builder says "Effects 1", and "Weapon (Back)" where the builder said
 * "Weapon (behind)". A minted Fighter's traits would have been filed under
 * names no page on this platform uses -- permanently, because an attribute
 * key cannot be corrected after it is minted. The same shape of mistake as
 * dhcmint_asset_plain() spelling its own serial, found the same way.
 *
 * The fallback is kept for a slot added to the renderer and not yet to the
 * label table; dhcf_slot_label() has the same one, so this is only reachable
 * when the config is not loaded at all.
 */
function dhcmint_slot_label($slot) {
	if (function_exists('dhcf_slot_label')) return dhcf_slot_label($slot);
	$s = preg_replace('/([a-z])([A-Z])/', '$1 $2', $slot);
	return ucwords(str_replace('-', ' ', $s));
}

/* ------------------------------------------------------------------ *
 * Building and submitting.
 * ------------------------------------------------------------------ */

/*
 * The mint transaction: both halves of the CIP-68 pair, in one build.
 *
 * The (100) reference token goes to an address WE control, because
 * whoever can spend it can rewrite the metadata. The (222) user token
 * goes to the player. Quantity is 1 for each and the policy script is
 * passed alongside so Anvil can put the right witness slot in.
 *
 * `utxos` and `changeAddress` come from the player's wallet via CIP-30
 * in the browser -- the player pays the fee and the min-ADA for both
 * outputs, which is also what makes the mint self-serving: nothing
 * drains a hot wallet of ours.
 */
/*
 * WHICH BUILDER. 'native' builds and submits here, through Koios; 'anvil'
 * hands both to Anvil.
 *
 * NATIVE IS THE DEFAULT, and that is a change of position rather than a
 * preference. Anvil's keys answer 403 on every procedure including plain
 * reads, so the Anvil path currently cannot mint at all -- defaulting to it
 * would mean defaulting to broken. Beyond that: Anvil charges roughly a
 * fifth of an ADA per transaction and an ADA per mint, the native path has
 * no per-mint cost beyond the chain's own fee, and a collection that mints
 * on demand has to keep working for longer than a company is guaranteed to
 * exist.
 *
 * THE SETTING STAYS so the choice is reversible without a deploy. Both
 * produce the same tokens -- same policy, same asset names, same datum -- so
 * switching mid-collection changes nothing a holder could detect.
 */
function dhcmint_builder($conn, $network) {
	$v = (string) dhcmint_setting($conn, 'builder_' . $network);
	return $v === 'anvil' ? 'anvil' : 'native';
}

/**
 * Our own witness as a raw (vkey, signature) pair.
 *
 * dhcmint_sign() returns a complete witness SET, which is the shape Anvil's
 * submit wants. The native path merges our witness with the wallet's into one
 * set, so it needs the pair rather than a set to unwrap again.
 */
function dhcmint_sign_pair($bodyBytes, $network) {
	$k = dhcmint_policy_key($network);
	if (!$k) throw new RuntimeException('policy key not configured for ' . $network);
	$sk = @hex2bin($k['sk']);
	if ($sk === false || strlen($sk) !== 64) throw new RuntimeException('bad policy secret key');
	$sig = cardano_sign_detached(cardano_blake2b($bodyBytes, 32), $sk);
	return array($k['vk'], bin2hex($sig));
}

/**
 * Build the mint here rather than at Anvil. Same arguments, same return.
 *
 * The caller does not know or care which one ran; dhcmint_builder() decides.
 */
function dhcmint_build_native($conn, $fighter, $traits, $imageCid, $network, $playerAddr, $utxos, $changeAddr,
                             $tipUsd = 0, $tipTo = 'artist') {
	$policyId = dhcmint_policy_id($conn, $network);
	$script   = dhcmint_policy_script($network);
	$ref      = dhcmint_ref_address($network);
	if ($policyId === '' || !$script) return array('ok' => false, 'error' => 'policy not configured');
	if ($ref === '')                  return array('ok' => false, 'error' => 'no reference address');

	try { $meta = dhcmint_metadata($fighter, $traits, $imageCid, $network); }
	catch (Exception $e) { return array('ok' => false, 'error' => $e->getMessage()); }

	/*
	 * ADDRESSES GO STRAIGHT THROUGH, in whichever spelling they arrived in.
	 *
	 * This used to decode the reference address here, with a comment saying a
	 * builder taking two spellings would one day be given the wrong one. It
	 * was given the wrong one on the first real build: ajax/mint-build.php
	 * normalises the player's address to BECH32 before calling, because that
	 * is what Anvil wanted, while the builder was written for the hex CIP-30
	 * returns. ctx_address_hex() now takes either, so the knowledge lives in
	 * one place instead of at every call site.
	 */
	/* What it costs, at today's rate. Refuses if the price is set and no
	   current rate can be had -- see dhcmint_payments(). */
	$pay = dhcmint_payments($conn, $network, null, (int) ($fighter['user_id'] ?? 0), $tipUsd, $tipTo);
	if (empty($pay['ok'])) return array('ok' => false, 'error' => $pay['error']);

	$r = ctx_build_mint(array(
		'network'        => $network,
		'policy_id'      => $policyId,
		'policy_script'  => $script,
		'asset_name'     => dhcmint_asset_plain($fighter['serial']),
		'metadata'       => $meta,
		'ref_address'    => $ref,
		'player_address' => $playerAddr,
		'change_address' => $changeAddr !== '' ? $changeAddr : $playerAddr,
		'utxos'          => array_values((array) $utxos),
		'payments'       => $pay['payments'],
	));
	if (empty($r['ok'])) return array('ok' => false, 'error' => $r['error']);

	return array('ok' => true, 'transaction' => $r['transaction'], 'metadata' => $meta,
	             'assetName' => $r['asset_name'], 'policyId' => $r['policy_id'],
	             'fee' => $r['fee'], 'txId' => $r['tx_id'], 'builder' => 'native',
	             'price_usd' => $pay['usd'], 'ada_rate' => $pay['rate'],
	             'discount' => $pay['discount'], 'saved' => (int) $pay['saved'],
	             'list_total' => (int) $pay['list'],
	             'paid_artist' => (int) ($pay['artist'] ?? 0),
	             'paid_treasury' => (int) ($pay['treasury'] ?? 0),
	             'tip' => (float) ($pay['tip'] ?? 0), 'tip_to' => (string) ($pay['tip_to'] ?? ''),
	             'paid_total' => (int) ($pay['total'] ?? 0));
}

function dhcmint_build_mint($conn, $fighter, $traits, $imageCid, $network, $playerAddr, $utxos, $changeAddr,
                           $tipUsd = 0, $tipTo = 'artist') {
	if (dhcmint_builder($conn, $network) === 'native') {
		return dhcmint_build_native($conn, $fighter, $traits, $imageCid, $network,
		                            $playerAddr, $utxos, $changeAddr, $tipUsd, $tipTo);
	}
	$policyId = dhcmint_policy_id($conn, $network);
	$script   = dhcmint_policy_script($network);
	$cfg      = dhcmint_config($network);
	$ref = dhcmint_ref_address($network);
	if ($policyId === '' || !$script) return array('ok' => false, 'error' => 'policy not configured');
	if ($ref === '')                  return array('ok' => false, 'error' => 'no reference address');

	$plain = dhcmint_asset_plain($fighter['serial']);
	$meta  = dhcmint_metadata($fighter, $traits, $imageCid, $network);

	$body = array(
		'changeAddress' => $changeAddr,
		'utxos'         => array_values($utxos),
		'mint'          => array(
			'policyScripts' => array($policyId => $script),
			'assets' => array(
				array(
					'version'     => 'cip68',
					'label'       => 100,
					'assetName'   => $plain,
					'policyId'    => $policyId,
					'quantity'    => 1,
					'metadata'    => $meta,
					'destAddress' => $ref,
				),
				array(
					'version'     => 'cip68',
					'label'       => 222,
					'assetName'   => $plain,
					'policyId'    => $policyId,
					'quantity'    => 1,
					'destAddress' => $playerAddr,
				),
			),
		),
	);

	$r = anvil_build($body, $network);
	if (!$r['ok']) return array('ok' => false, 'error' => $r['error']);
	$tx = is_string($r['data']) ? $r['data'] : (string) ($r['data']['transaction'] ?? '');
	if ($tx === '') return array('ok' => false, 'error' => 'no transaction returned');
	return array('ok' => true, 'transaction' => $tx, 'metadata' => $meta,
	             'assetName' => $plain, 'policyId' => $policyId);
}

/*
 * A re-snapshot: new metadata onto an existing reference token.
 *
 * This is the whole reason for CIP-68 and it is an ordinary spend, not
 * a mint, so the policy key is not strictly required -- but the
 * reference token lives at our address, so our signature is. The player
 * pays, as with the mint.
 */
function dhcmint_build_update($conn, $fighter, $traits, $imageCid, $network, $utxos, $changeAddr) {
	/* Same seam as the mint: see dhcmint_builder(). */
	if (dhcmint_builder($conn, $network) === 'native') {
		return dhcmint_build_update_native($conn, $fighter, $traits, $imageCid,
		                                   $network, $utxos, $changeAddr);
	}
	$policyId = dhcmint_policy_id($conn, $network);
	$cfg      = dhcmint_config($network);
	if ($policyId === '') return array('ok' => false, 'error' => 'policy not configured');

	$plain = dhcmint_asset_plain($fighter['serial']);
	$unit  = cardano_unit($policyId, cardano_cip68_asset_name(100, $plain));
	$meta  = dhcmint_metadata($fighter, $traits, $imageCid, $network);

	$r = anvil_build(array(
		'changeAddress' => $changeAddr,
		'utxos'         => array_values($utxos),
		'cip68Updates'  => array(array(
			'unit'        => $unit,
			'action'      => 'update',
			'metadata'    => $meta,
			'destAddress' => dhcmint_ref_address($network),
		)),
	), $network);

	if (!$r['ok']) return array('ok' => false, 'error' => $r['error']);
	$tx = is_string($r['data']) ? $r['data'] : (string) ($r['data']['transaction'] ?? '');
	if ($tx === '') return array('ok' => false, 'error' => 'no transaction returned');
	return array('ok' => true, 'transaction' => $tx, 'metadata' => $meta, 'unit' => $unit);
}

/**
 * Our witness over a built transaction. The player's comes from their
 * wallet and is appended at submit time.
 */
function dhcmint_sign($txHex, $network) {
	$k = dhcmint_policy_key($network);
	if (!$k) throw new RuntimeException('policy key not configured for ' . $network);
	return cardano_witness($txHex, $k['sk'], $k['vk']);
}

/** Sign and submit, returning the transaction hash. */
function dhcmint_submit($conn, $txHex, $playerWitness, $network) {
	if (dhcmint_builder($conn, $network) === 'native') {
		return dhcmint_submit_native($txHex, $playerWitness, $network);
	}
	try {
		$ours = dhcmint_sign($txHex, $network);
	} catch (Exception $e) {
		return array('ok' => false, 'error' => $e->getMessage());
	}
	$r = anvil_submit($txHex, $ours, $playerWitness ? array($playerWitness) : array(), $network);
	if (!$r['ok']) return array('ok' => false, 'error' => $r['error']);
	$hash = (string) ($r['data']['transactionHash'] ?? '');
	if ($hash === '') return array('ok' => false, 'error' => 'no transaction hash returned');
	return array('ok' => true, 'tx_hash' => $hash);
}

/**
 * Rewrite a minted Fighter's datum to match what it looks like NOW.
 *
 * THE CAPABILITY CIP-68 WAS CHOSEN FOR. A Fighter's traits change when a
 * player re-kits it; CIP-25 would have frozen the chain's idea of it at the
 * moment of minting. This spends the reference token and recreates it with
 * fresh metadata, and the (222) token in the player's wallet is untouched --
 * it finds its metadata by NAME, so it follows automatically.
 *
 * THE ARTWORK FOLLOWS THE TRAITS. If the build changed, the picture changed,
 * so it is re-rendered and re-pinned before the datum is written. Rendering
 * is byte-deterministic, so an UNCHANGED build produces the identical CID and
 * nothing is pinned twice -- which is why this can simply always check.
 */
function dhcmint_build_update_native($conn, $fighter, $traits, $imageCid, $network, $utxos, $changeAddr) {
	$policyId = dhcmint_policy_id($conn, $network);
	if ($policyId === '') return array('ok' => false, 'error' => 'policy not configured');

	try { $meta = dhcmint_metadata($fighter, $traits, $imageCid, $network); }
	catch (Exception $e) { return array('ok' => false, 'error' => $e->getMessage()); }

	$r = ctx_build_update(array(
		'network'        => $network,
		'policy_id'      => $policyId,
		'asset_name'     => dhcmint_asset_plain($fighter['serial']),
		'metadata'       => $meta,
		'change_address' => $changeAddr,
		'utxos'          => array_values((array) $utxos),
	));
	if (empty($r['ok'])) return array('ok' => false, 'error' => $r['error']);
	$r['metadata'] = $meta;
	return $r;
}

/**
 * Submit an update. Our key alone authorises the reference input, and the
 * wallet's authorises whatever it put in to pay the fee.
 *
 * NO NATIVE SCRIPT. Nothing is minted, and the reference token sits at an
 * enterprise address whose payment credential is the policy key hash -- so
 * spending it is an ordinary key witness. Including the script would not be
 * wrong, only larger, but saying why it is absent is worth more than the
 * bytes.
 */
function dhcmint_submit_update($txHex, $walletWitness, $network) {
	try {
		$body = cardano_tx_body_bytes($txHex);
		$ours = dhcmint_sign_pair($body, $network);
		$full = ctx_attach_witnesses($txHex, (string) $walletWitness, array($ours), array());
	} catch (Exception $e) {
		return array('ok' => false, 'error' => $e->getMessage());
	}
	return ctx_submit($full, $network);
}

/**
 * Sign, merge and submit, without Anvil anywhere in the path.
 *
 * TWO SIGNATURES, MERGED INTO ONE SET. The wallet signs partially and hands
 * back a witness set of its own; ours authorises the mint. Both have to end
 * up in the same set -- drop the wallet's and the inputs are unauthorised,
 * drop ours and the mint is. The node calls both "missing witness", so the
 * error does not say which half was lost.
 *
 * THE NATIVE SCRIPT TRAVELS WITH IT. A native-script mint is only valid if
 * the script itself is in the witness set: the policy id is its hash, so the
 * node has no other way to know what the policy requires.
 */
function dhcmint_submit_native($txHex, $playerWitness, $network) {
	try {
		$script = dhcmint_policy_script($network);
		if (!$script) return array('ok' => false, 'error' => 'policy not configured');
		$body = cardano_tx_body_bytes($txHex);
		$ours = dhcmint_sign_pair($body, $network);
		$full = ctx_attach_witnesses($txHex, (string) $playerWitness, array($ours),
		                             array(cardano_native_script_cbor($script)));
	} catch (Exception $e) {
		return array('ok' => false, 'error' => $e->getMessage());
	}
	$r = ctx_submit($full, $network);
	if (!$r['ok']) return array('ok' => false, 'error' => $r['error']);
	return array('ok' => true, 'tx_hash' => $r['tx_hash'], 'builder' => 'native');
}

/*
 * THE RECIPE FOR THE PICTURE, FROZEN AT MINT TIME.
 *
 * The render is byte-deterministic: the same trait slugs produce the
 * same PNG and therefore the same CID, on the same stack. That is the
 * real disaster recovery -- if every pinning service vanished, we
 * re-render, get the identical CID back, re-pin it anywhere, and every
 * token that already exists resolves again with no transaction and no
 * involvement from holders.
 *
 * But that only works if the SLUGS survive, and they nearly did not.
 * dhc_fighters.traits is the LIVE build and changes the moment a player
 * re-kits; the metadata stores trait NAMES, which the trait audit is
 * actively rewriting. So the row records the exact slugs it minted,
 * here, at the time, and never updates them. Without it a re-kitted
 * Fighter's earlier snapshot would be unreproducible -- the picture
 * would exist on chain with nothing left that could rebuild it.
 */
function dhcmint_recipe($row) {
	$t = json_decode((string) ($row['traits'] ?? ''), true);
	return is_array($t) ? $t : array();
}

/*
 * HOW CLOSE THE PINNING TIER IS TO ITS LIMIT.
 *
 * Counts DISTINCT CIDs rather than rows, because that is what a
 * provider counts. Two Fighters with identical traits produce an
 * identical image and therefore the same CID -- pinning it twice costs
 * one file, and a Fighter reverting to an earlier look reuses the file
 * it had before, for free. Content addressing paying rent back.
 */
function dhcmint_pin_usage($conn) {
	dhcmint_install($conn);
	$out = array('total' => 0, 'by_provider' => array());
	$r = @$conn->query("SELECT pinned_by, COUNT(DISTINCT image_cid) n
	                      FROM dhc_mints WHERE image_cid <> '' GROUP BY pinned_by");
	if ($r) while ($row = $r->fetch_assoc()) {
		$p = $row['pinned_by'] !== '' ? $row['pinned_by'] : '(unrecorded)';
		$out['by_provider'][$p] = (int) $row['n'];
		$out['total'] += (int) $row['n'];
	}
	return $out;
}

/**
 * Is the current provider close to its cap? Returns array('cap','used',
 * 'left','warn'), with cap 0 meaning there is no published limit.
 */
/**
 * How much room is left, measured against BOTH limits and the whole account.
 *
 * THIS WAS WRONG IN TWO WAYS AND BOTH WERE QUIET.
 *
 * It counted only our own mint images, from our own rows, and called that the
 * account's usage -- while sixteen files and 24.68 MB of other things sat in
 * the same account unnoticed. Measuring your own contribution and treating it
 * as the total is how a quota gets exhausted by something nobody was
 * counting.
 *
 * And it measured FILE COUNT, which is not the limit that binds. Pinata's
 * free tier is 500 files AND 1 GB; at the mint's old 4.44 MB the gigabyte ran
 * out after 225 mints with 275 file slots still reading as free. The warning
 * would have fired long after the mint had already started failing.
 *
 * So it asks the provider, and reports whichever limit is closest. It falls
 * back to counting our own rows when the key cannot read usage -- a wrong
 * number with a flag on it beats no number, as long as the flag is there.
 */
/**
 * How many pin slots to keep back, so running out is a decision rather than
 * an accident. Settable, because the right number depends on how fast mints
 * arrive and how long a provider migration takes.
 */
function dhcmint_pin_reserve($conn) {
	$v = (string) dhcmint_setting($conn, 'pin_reserve');
	return $v === '' ? 10 : max(0, (int) $v);
}

function dhcmint_pin_headroom($conn) {
	$fileCap = function_exists('ipfs_file_cap') ? ipfs_file_cap() : 0;
	$byteCap = function_exists('ipfs_byte_cap') ? ipfs_byte_cap() : 0;

	$acct = function_exists('ipfs_account_usage') ? ipfs_account_usage() : array('ok' => false);
	if (!empty($acct['ok'])) {
		$files = (int) $acct['files'];
		$bytes = (int) $acct['bytes'];
		$exact = true;
	} else {
		/* Our own rows only -- an undercount, and flagged as one. */
		$use   = dhcmint_pin_usage($conn);
		$files = (int) ($use['by_provider'][ipfs_provider()] ?? 0);
		$bytes = 0;
		$exact = false;
	}

	$fileFrac = $fileCap > 0 ? $files / $fileCap : 0;
	$byteFrac = $byteCap > 0 && $bytes > 0 ? $bytes / $byteCap : 0;
	$frac     = max($fileFrac, $byteFrac);

	/* What will actually stop us: whichever runs out first at today's size. */
	$per  = $files > 0 && $bytes > 0 ? $bytes / $files : 0;
	$left = $fileCap > 0 ? max(0, $fileCap - $files) : 0;
	if ($per > 0 && $byteCap > 0) {
		$left = (int) min($left, floor(max(0, $byteCap - $bytes) / $per));
	}

	return array(
		'cap'      => $fileCap,
		'used'     => $files,
		'bytes'    => $bytes,
		'byte_cap' => $byteCap,
		'left'     => $left,
		'exact'    => $exact,
		'binds'    => $byteFrac > $fileFrac ? 'storage' : 'file count',
		'error'    => $exact ? '' : (string) ($acct['error'] ?? 'counted from our own records only'),
		/* Warn at four fifths of whichever limit is closest. */
		'warn'     => $frac >= 0.8,
	);
}

/* ------------------------------------------------------------------ *
 * Gates.
 * ------------------------------------------------------------------ */

/*
 * A KILL SWITCH PER NETWORK, DEFAULT CLOSED.
 *
 * Readiness says the machinery works. This says we meant it. They are
 * separate on purpose: the day mainnet finally has a key and an address
 * is not automatically the day the public may start minting, and the
 * gap between those two is exactly where an accident lives.
 *
 * Opened from the database (dhc_mint_settings), never from code, so
 * opening it is a deliberate act that leaves a row behind.
 */
/* dhcmint_is_open() is in lib/dhcmint-state.php -- see the note at the require. */

/**
 * The Fighter, if this user owns it and it is mintable at all.
 *
 * Ownership is the WHERE clause, as everywhere else that touches
 * dhc_fighters. A disassembled or invalid Fighter is not a thing that
 * exists any more and must never reach a chain.
 */
function dhcmint_fighter_for_user($conn, $userId, $fighterId) {
	$r = @$conn->query(sprintf(
		"SELECT id, serial, name, traits, traits_hash, user_id FROM dhc_fighters
		  WHERE id = %d AND user_id = %d AND invalid = 0 AND disassembled_at IS NULL",
		(int) $fighterId, (int) $userId));
	return $r ? $r->fetch_assoc() : null;
}

/**
 * Everything every mint endpoint has to agree on before doing anything.
 *
 * One function so three endpoints cannot drift about what "allowed"
 * means. Returns array('ok','error','fighter','traits').
 */
function dhcmint_gate($conn, $userId, $fighterId, $network, $skipApproval = false) {
	$no = function ($why) { return array('ok' => false, 'error' => $why,
	                                     'fighter' => null, 'traits' => array()); };
	if ($userId <= 0)                     return $no('not signed in');
	try { anvil_network_guard($network); } catch (Exception $e) { return $no('unknown network'); }
	if (!dhcmint_is_open($conn, $network)) return $no('minting is not open on ' . $network);
	/*
	 * AND IT SAYS WHICH ROW. "the mint is not configured on preprod" is a
	 * dead end: readiness is ten checks and the message named none of them,
	 * so the next move was to go and load another page. Four times this week
	 * a null result has cost an hour by not saying which stage ran out.
	 */
	if (!dhcmint_ready($conn, $network)) {
		$bad = array();
		foreach (dhcmint_readiness($conn, $network) as $r) {
			if (!$r['ok']) $bad[] = $r['label'] . ($r['detail'] !== '' ? ' (' . $r['detail'] . ')' : '');
		}
		return $no('the mint is not configured on ' . $network . ': ' . implode('; ', $bad));
	}

	$f = dhcmint_fighter_for_user($conn, $userId, $fighterId);
	if (!$f) return $no('no such Fighter, or it is not yours');

	$traits = json_decode((string) $f['traits'], true);
	if (!is_array($traits) || !$traits) return $no('that Fighter has no traits');

	/*
	 * IT HAS TO HAVE A NAME. Owner's rule: every Fighter in this collection
	 * is named by whoever built it, so an unnamed one is refused here rather
	 * than minted under its serial. Checked before uniqueness because "give
	 * it a name" and "that name is taken" are different jobs for the player,
	 * and the first one is not a correction.
	 */
	if (trim((string) $f['name']) === '') {
		return $no('name this Fighter before minting it - every Fighter in the collection has one');
	}

	/*
	 * AND THE NAME IS STILL ITS OWN. Checked here as well as at the two
	 * points a name is chosen, because this is the one that is permanent:
	 * the name goes into the token's metadata and cannot be edited
	 * afterwards, so two Fighters sharing one would be two permanent
	 * records claiming to be the same character.
	 *
	 * It can only fire for a name that predates the uniqueness rule --
	 * dhcf_save_fighter() and dhcf_rename_fighter() refuse a duplicate
	 * outright now. Which is exactly why it is here: those two cover every
	 * name chosen from this point on, and this covers the ones already in
	 * the table. admin-dhc-names.php lists them.
	 */
	if (function_exists('dhcf_name_holder') && trim((string) $f['name']) !== '') {
		$held = dhcf_name_holder($conn, $f['name'], (int) $f['id']);
		if ($held) return $no('another Fighter is already called "' . trim((string) $f['name'])
			. '" - rename this one before minting it');
	}

	/*
	 * STORAGE RUNS OUT BEFORE ANYONE NOTICES, SO THE MINT STOPS ITSELF.
	 *
	 * A warning needs somebody to be looking at it. This refuses, with a
	 * reserve still unspent, so there is room to move to another provider
	 * rather than a wall arrived at mid-mint -- the failure that would
	 * otherwise happen is a player paying a fee for a transaction whose
	 * artwork never pinned.
	 *
	 * The reserve matters more than the cap: a few slots left is the
	 * difference between an afternoon's migration and an outage.
	 */
	$head = dhcmint_pin_headroom($conn);
	if ($head['cap'] > 0 && $head['left'] <= dhcmint_pin_reserve($conn)) {
		error_log(sprintf('dhcmint: minting paused on %s, %d slot(s) left (%s binds)%s',
			$network, (int) $head['left'], $head['binds'],
			$head['exact'] ? '' : ' [estimated: ' . $head['error'] . ']'));
		return $no('minting is paused while we make room for more artwork - it will be back shortly');
	}

	/*
	 * AND A HUMAN HAS TO HAVE SAID YES.
	 *
	 * KEYED ON approved_at, NOT ON THE STATE. dhcmint_set_state() overwrites
	 * state on every step, so an approved mint that then failed to pin would
	 * lose its approval and need reviewing again -- punishing a player for an
	 * IPFS timeout. The approval is a fact about the request, not a stage of
	 * it.
	 */
	/*
	 * $skipApproval is for ajax/mint-request.php and nothing else: the act of
	 * ASKING for approval cannot require approval. Every other rule in this
	 * function still applies, which is the point of passing a flag rather
	 * than letting that endpoint re-check a subset by hand.
	 *
	 * The first version of this toggled the approval SETTING around the call
	 * -- which would have let any other player mint unapproved during the
	 * window. A global switch is the wrong tool for a per-call exemption.
	 */
	if (!$skipApproval && dhcmint_approval_required($conn, $network)) {
		$row = dhcmint_row($conn, $f['id'], $network);
		$state = (string) ($row['state'] ?? '');
		if ($state === 'rejected') {
			$r = trim((string) ($row['reject_reason'] ?? ''));
			return $no($r !== '' ? $r : 'this Fighter was not approved for minting');
		}
		if (!$row || empty($row['approved_at'])) {
			return $no($state === 'requested'
				? 'this Fighter is waiting to be approved for minting'
				: 'ask to mint this Fighter first - it needs approving before it can be built');
		}

		/*
		 * AND IT MUST STILL BE THE FIGHTER THAT WAS APPROVED.
		 *
		 * Without this the approval is a yes to a ROW, not to a build: ask,
		 * get approved, rebuild into something nobody has looked at, mint it
		 * on the old yes. The whole review is bypassed by using it first.
		 *
		 * Compared against the Fighter's live traits_hash, which is rewritten
		 * on every save, so changing one piece lapses the approval
		 * automatically -- there is nothing to remember to invalidate, and no
		 * window between the edit and the invalidation.
		 *
		 * An EMPTY approved_hash is accepted: those are rows approved before
		 * this existed, and refusing them would silently un-approve work
		 * already done rather than closing a hole.
		 */
		$approvedHash = (string) ($row['approved_hash'] ?? '');
		$liveHash     = (string) ($f['traits_hash'] ?? '');
		if ($approvedHash !== '' && $liveHash !== '' && !hash_equals($approvedHash, $liveHash)) {
			return $no('this Fighter has changed since it was approved, so it needs another '
			         . 'look - ask to mint it again');
		}
	}

	return array('ok' => true, 'error' => '', 'fighter' => $f, 'traits' => $traits);
}

/**
 * The row for a Fighter on a network, created if this is the first
 * time. The UNIQUE key is what makes this safe against two presses:
 * the second INSERT loses and we read back the winner.
 */
function dhcmint_ensure_row($conn, $fighter, $network, $userId) {
	dhcmint_install($conn);
	@$conn->query(sprintf(
		"INSERT IGNORE INTO dhc_mints (fighter_id, serial, user_id, built_by, network, state, created_at, updated_at)
		 VALUES (%d, %d, %d, %d, '%s', 'draft', NOW(), NOW())",
		(int) $fighter['id'], (int) $fighter['serial'], (int) $userId, (int) $userId,
		$conn->real_escape_string($network)));
	return dhcmint_row($conn, $fighter['id'], $network);
}

/*
 * A row that has gone past a point of no return must not be redone.
 * Submitted and confirmed are terminal for the mint path -- a second
 * mint of the same Fighter would be a second asset with the same name.
 */
function dhcmint_already_done($row) {
	return $row && in_array($row['state'], array('submitted', 'confirmed'), true);
}

/* ------------------------------------------------------------------ *
 * Readiness.
 * ------------------------------------------------------------------ */

/*
 * Everything that has to be true before a network can mint, as a list
 * of array(label, ok, detail). The admin page renders it and the
 * harness asserts it. One function so the two cannot disagree about
 * what "ready" means.
 */
/**
 * Are the 2500px masters here at all?
 *
 * Counts rather than verifies: a full check would stat 250 files on
 * every page load. The question being answered is "did anyone upload
 * the art", which a directory that does not exist answers on its own.
 */
function dhcmint_masters_present() {
	$root = dirname(__DIR__) . '/dhc';
	/* companion-front was absent from this list, so the whole directory could
	   have gone missing and the check would still have passed -- it holds the
	   Demon's claws, which draw OVER the face, so losing it is visible on
	   every Fighter wearing one. Found by the count disagreeing with the
	   directory by exactly one file. */
	$dirs = array('background', 'torso', 'torso-noarms', 'arms', 'head',
	              'headgear', 'weapon', 'companion', 'companion-front', 'effects', 'neckfill');
	$files = 0; $absent = array();
	foreach ($dirs as $d) {
		$g = @glob("$root/mint/masters/$d/*.{png,PNG,jpg,JPG,jpeg,webp}", GLOB_BRACE);
		if (!$g) { $absent[] = $d; continue; }
		$files += count($g);
	}
	if ($absent) {
		return array('ok' => false, 'files' => $files, 'missing' => array(),
		             'detail' => 'dhc/mint/masters/ is missing ' . implode(', ', $absent)
		                       . ' -- build it with `php dhc/collect-masters.php` and upload it;'
		                       . ' dhc/ is gitignored, so it does not arrive by pushing');
	}

	/*
	 * AND WHICH ONES, not just how many.
	 *
	 * This counted files and compared nothing. The server reported 262 against
	 * 263 locally, which says a file is missing and not a word about which --
	 * and a missing master is not an error until somebody mints the one
	 * Fighter that needs it, by which point they have paid a fee.
	 *
	 * The index names every trait; the derived layers (armless plates, the
	 * companion front, neckfill) are not in it and are found by looking, the
	 * same way dhc-assembler.php finds them.
	 */
	$missing = array();
	$idx = json_decode(@file_get_contents($root . '/web/trait-index.json'), true);
	if (is_array($idx)) {
		foreach ($idx as $cat => $items) {
			if (!is_array($items)) continue;
			foreach ($items as $slug => $v) {
				if (!@glob("$root/mint/masters/$cat/$slug.{png,PNG,jpg,JPG,jpeg,JPEG,webp}", GLOB_BRACE)) {
					$missing[] = "$cat/$slug";
				}
			}
		}
	}
	/* The derived layers, which no index lists. */
	foreach (array('torso-noarms', 'companion-front') as $d) {
		foreach (@glob("$root/web/1000/$d/*.png") ?: array() as $f) {
			$slug = basename($f, '.png');
			if (!@glob("$root/mint/masters/$d/$slug.{png,PNG,jpg,JPG,jpeg,JPEG,webp}", GLOB_BRACE)) {
				$missing[] = "$d/$slug";
			}
		}
	}

	if ($missing) {
		return array('ok' => false, 'files' => $files, 'missing' => $missing,
		             'detail' => count($missing) . ' master(s) missing: ' . implode(', ', array_slice($missing, 0, 8))
		                       . (count($missing) > 8 ? ' and ' . (count($missing) - 8) . ' more' : '')
		                       . ' -- upload them to dhc/mint/masters/, which is gitignored');
	}
	return array('ok' => true, 'files' => $files, 'missing' => array(),
	             'detail' => $files . ' files in dhc/mint/masters/, every trait accounted for');
}

function dhcmint_readiness($conn, $network) {
	$out = array();
	/*
	 * ADVISORY ROWS DO NOT BLOCK A MINT.
	 *
	 * dhcmint_ready() is false if ANY row is false, and it gates the mint --
	 * so a row added here for visibility alone would stop every mint on the
	 * network the moment the thing it watches went quiet. A Discord webhook
	 * is the example: worth seeing on the page, never worth refusing a paid
	 * mint over. Advisory rows are reported and ignored by the gate.
	 */
	$add = function ($label, $ok, $detail = '', $advisory = false) use (&$out) {
		$out[] = array('label' => $label, 'ok' => (bool) $ok, 'detail' => $detail,
		               'advisory' => (bool) $advisory);
	};

	$add('Ed25519 and BLAKE2b available', cardano_sodium_kind() !== 'none', cardano_sodium_kind());

	/*
	 * THE ROW FOLLOWS THE BUILDER. Reporting "Anvil API key: set" while the
	 * native builder is doing the work is a readiness page describing a
	 * dependency nothing uses -- and worse, it would go red and block minting
	 * if the Anvil key were removed, on a path that never calls Anvil.
	 */
	$builder = dhcmint_builder($conn, $network);
	if ($builder === 'native') {
		$p = ctx_params($network);
		$add('Transaction builder', true, 'native -- built here, submitted through Koios');
		$add('Chain parameters (Koios)', !empty($p['ok']),
		     !empty($p['ok'])
		       ? sprintf('epoch %d, fee %d/%d, utxo cost %d',
		                 $p['epoch'], $p['min_fee_a'], $p['min_fee_b'], $p['utxo_cost'])
		       : (string) ($p['error'] ?? 'unreachable'));
	} else {
		$add('Transaction builder', true, 'anvil');
		$add('Anvil API key', anvil_configured($network), anvil_configured($network) ? 'set' : 'missing');
	}

	$k = dhcmint_policy_key($network);
	$add('Policy key', (bool) $k, $k ? 'keyHash ' . substr($k['keyHash'], 0, 12) . '...' : 'missing or malformed seed');

	/*
	 * CHECKSUM, NOT PREFIX. "Starts with addr_test1" passes for a
	 * mistyped address and fails for a perfectly good hex one. Bech32
	 * carries a checksum precisely so this can be answered properly.
	 */
	$cfg   = dhcmint_config($network);
	$ref   = dhcmint_ref_address($network);
	$refOk = false; $refWhy = 'needs a policy key first';
	if ($ref !== '') {
		$d = cardano_bech32_decode($ref);
		if (!$d)                                             $refWhy = 'not a valid address (checksum failed)';
		else if (cardano_addr_network(bin2hex($d['bytes'])) !== $network)
		                                                     $refWhy = 'a ' . cardano_addr_network(bin2hex($d['bytes'])) . ' address, on ' . $network;
		else {
			$refOk  = true;
			$refWhy = ($cfg['ref'] === '' ? 'derived from the policy key: ' : 'configured: ')
			        . substr($ref, 0, 24) . '...';
		}
	}
	$add('Reference-token address', $refOk, $refWhy);

	/* A configured address we cannot sign for mints fine and can never
	   be updated, which is the whole reason for CIP-68. */
	$add('Metadata can be updated later', dhcmint_ref_is_ours($network),
	     dhcmint_ref_is_ours($network)
	       ? 'the policy key can spend the reference token'
	       : 'the configured address is not ours, so re-snapshots cannot be signed here');

	/*
	 * THE POLICY ID COMES FROM ANVIL, so this is the first row that can
	 * fail for a reason outside this server. "not resolved" on its own
	 * sent me looking at the key, which was fine -- so the API's own
	 * words are reported instead. A diagnostics page that hides the
	 * error is a page that makes you guess.
	 */
	$pid = $k ? dhcmint_policy_id($conn, $network) : '';
	$add('Policy id', $pid !== '', $pid !== '' ? $pid : 'needs a policy key first');

	/*
	 * THE STORED ID MUST STILL MATCH THE KEY. Recomputed from the script
	 * every time this page loads, because the failure it guards against
	 * is a changed seed -- which would quietly start a SECOND collection
	 * under a different policy while everything else looked fine.
	 */
	if ($pid !== '' && $k) {
		try { $live = cardano_policy_id(dhcmint_policy_script($network)); }
		catch (Exception $e) { $live = ''; }
		$add('Policy id still matches the key', $live !== '' && strcasecmp($live, $pid) === 0,
		     $live === '' ? 'could not re-derive'
		       : ($live === $pid ? 'recomputed from the script and identical'
		                         : "STORED $pid vs COMPUTED $live -- the seed has changed"));
	}

	/*
	 * THE FULL-RESOLUTION ART HAS TO BE ON THIS MACHINE.
	 *
	 * dhc/ is gitignored -- the masters have never been in the repo and
	 * do not arrive by pushing. Found by loading the admin page on the
	 * live server, where every layer of the preview Fighter reported
	 * missing while the same render worked locally. Without them the
	 * mint cannot produce the picture at all.
	 */
	/*
	 * THE SERVER'S GD MUST BE ABLE TO WRITE LOSSLESS WEBP. My shell PHP can
	 * and the web PHP is a different build entirely, so this is checked where
	 * the mint actually runs rather than where it was written.
	 */
	$webp = function_exists('imagewebp') && defined('IMG_WEBP_LOSSLESS');
	$add('GD can write lossless WebP', $webp,
	     $webp ? 'yes - the minted image is lossless WebP, half the size of PNG and identical'
	           : 'this PHP build cannot write WebP, so nothing can be rendered for a mint');

	$have = dhcmint_masters_present();
	$add('Full-resolution masters on this server', $have['ok'],
	     $have['ok'] ? $have['files'] . ' files' : $have['detail']);

	$add('IPFS pinning', function_exists('ipfs_configured') && ipfs_configured(),
	     !function_exists('ipfs_configured') ? 'lib/ipfs-lib.php not loaded'
	       : (ipfs_configured() ? ipfs_provider() : ipfs_why_not()));

	/*
	 * WHETHER ANYONE WILL HEAR ABOUT IT. Advisory: a silent Discord must
	 * never refuse a mint. It is on the page because the announcements are
	 * the visible half of a community test -- if the webhook is missing, the
	 * mints still work and nobody watching knows they happened, which looks
	 * exactly like nothing working.
	 */
	/*
	 * THE TABLE CAN ACCEPT EVERY STATE THE CODE WRITES.
	 *
	 * Not advisory. A mint request was lost to exactly this: `state` is an
	 * ENUM, the live table predated the approval values, and MySQL outside
	 * strict mode stores '' for a value it does not know and only warns -- so
	 * the write succeeded, the player was told "waiting for review", and the
	 * queue found nothing. dhcmint_reconcile_columns() widens it on install;
	 * this row is how anybody can see that it did, because the symptom is
	 * invisible everywhere else.
	 */
	$want = dhcmint_enum_values(dhcmint_columns()['state']);
	$liveEnum = array(); $sr = @$conn->query('SHOW COLUMNS FROM dhc_mints LIKE \'state\'');
	if ($sr && $sr->num_rows) $liveEnum = dhcmint_enum_values((string) $sr->fetch_assoc()['Type']);
	$missing = array_diff($want, $liveEnum);
	$add('Mint table accepts every state', $liveEnum && !$missing,
	     !$liveEnum ? 'could not read the column'
	       : ($missing ? 'MISSING ' . implode(', ', $missing)
	                   . ' -- those writes store nothing and the request disappears'
	                   : count($liveEnum) . ' states, including the approval ones'));

	$hook = function_exists('getMintsWebhook') ? trim((string) getMintsWebhook()) : '';
	$add('Mint announcements (Discord)', $hook !== '',
	     !function_exists('getMintsWebhook')
	       ? 'getMintsWebhook() is not defined in credentials/webhooks_credentials.php'
	       : ($hook !== '' ? 'posting to the mints channel'
	                       : 'defined but empty, so announcements go nowhere'),
	     true);

	return $out;
}

function dhcmint_ready($conn, $network) {
	foreach (dhcmint_readiness($conn, $network) as $r) {
		if (!empty($r['advisory'])) continue;
		if (!$r['ok']) return false;
	}
	return true;
}

/* ================================================================== *
 * APPROVAL, RECONCILIATION AND OWNERSHIP
 *
 * Everything between "a player asks" and "the platform and the chain
 * agree about who owns what". Built before the mint opens rather than
 * after, because every one of these is cheap now and expensive once
 * there are tokens in the world.
 * ================================================================== */

/** Does this network hold mints for review before they are built? */
function dhcmint_approval_required($conn, $network) {
	return dhcmint_setting($conn, 'approval_' . $network) !== 'no';
}

/*
 * COMBINATIONS THAT MAY NEVER BE MINTED.
 *
 * Some builds are wrong in a way the assembler cannot see -- art that
 * collides at full resolution, a pairing that reads as something it should
 * not. Rejecting the request handles one Fighter; this handles the
 * combination, so the next player to assemble it is told before they get
 * attached to it rather than after they ask.
 *
 * Keyed on the TRAIT HASH, not the Fighter, because the Fighter is one
 * instance of a combination that anybody could build.
 */
/*
 * BARRING A WHOLE COMBINATION IS GONE, AND THE SHAPE OF THE PROBLEM IS WHY.
 *
 * There used to be a "turn down AND bar the combination" button here, which
 * blocked an exact nine-trait set for everybody. Removed 2026-12-31 as
 * disproportionate: what actually goes wrong is TWO TRAITS that do not sit
 * together -- a weapon through an arm, a headgear over the wrong head -- and
 * barring the whole set punishes the other seven choices while doing nothing
 * about the same pair appearing in any of the thousands of other sets that
 * contain it. It barred one Fighter and called it a rule.
 *
 * If this comes back it should be a PAIR rule, keyed on two trait slugs, and
 * it belongs in the assembler where the pair is chosen rather than at the
 * mint where it is too late to do anything but refuse.
 *
 * The dhc_mint_blocked table is left alone rather than dropped: nothing reads
 * it now, and an empty unused table costs less than a migration that throws
 * away the record of anything that was barred while the button existed.
 */

/**
 * A player asks to mint. Nothing is built, rendered or pinned yet.
 *
 * DELIBERATELY CHEAP. A request costs one row, so a queue of them costs
 * nothing and a rejection wastes nothing -- the 2500px render and the IPFS
 * pin only happen once a human has said yes. The alternative, rendering
 * first so the reviewer has something to look at, spends a Pinata slot on
 * every request including the ones that are refused.
 */
function dhcmint_request($conn, $fighter, $network, $userId) {
	$row = dhcmint_ensure_row($conn, $fighter, $network, $userId);
	if (!$row) return array('ok' => false, 'error' => 'could not open a mint record');

	if (dhcmint_already_done($row)) {
		return array('ok' => false, 'error' => 'this Fighter has already been minted on ' . $network);
	}
	if (in_array($row['state'], array('requested', 'approved'), true)) {
		return array('ok' => true, 'state' => $row['state'], 'row' => $row, 'error' => '');
	}
	$ok = dhcmint_set_state($conn, $row['id'], 'requested', array(
		'requested_at'  => date('Y-m-d H:i:s'),
		'reject_reason' => '',
	));
	if (!$ok) return array('ok' => false, 'error' => 'could not record the request: ' . dhcmint_db_error($conn));

	/*
	 * TELL SOMEBODY. A review queue nobody is told about is a queue players
	 * wait in -- and the whole reason for the queue is catching art that
	 * collides, which cannot happen if nobody looks. Deferred by
	 * skl_discordmsg(), so the player's request does not wait on Discord.
	 *
	 * Guarded, because the mint library must work on a platform where
	 * webhooks.php has not been loaded.
	 */
	$who = trim((string) ($fighter['name'] ?? '')) ?: dhcf_default_name((int) $fighter['serial']);

	/*
	 * AND WHOSE IT IS. The post said what was waiting and not who asked --
	 * "I have no clue who requested these approvals" -- which matters the
	 * moment more than one person is minting: the reviewer cannot tell a
	 * first-time player from somebody on their fifth, cannot answer a
	 * question about it in the channel, and cannot chase the right person if
	 * something is wrong with the build.
	 *
	 * Read here rather than passed in, because every caller already has the
	 * user id and none of them has the name.
	 */
	$asker = '';
	$ur = @$conn->query('SELECT username FROM users WHERE id = ' . (int) $userId . ' LIMIT 1');
	if ($ur && $ur->num_rows) $asker = trim((string) $ur->fetch_assoc()['username']);

	/* THE REVIEWER IS PINGED, not the channel. A request sitting unseen is a
	   player waiting, and the whole queue is one person's attention. */
	dhcmint_announce('Mint request: ' . $who . ($asker !== '' ? ' - ' . $asker : ''),
		'**' . $who . '** (' . dhcmint_asset_plain((int) $fighter['serial']) . ')'
		. ($asker !== '' ? ' for **' . $asker . '**' : '') . ' is waiting on '
		. 'a look before it mints on ' . $network . '.' . "\n"
		. 'Check the full-resolution composite - that is the picture that gets minted, and '
		. 'the only chance to catch layers that collide.', '', $network,
		dhcmint_reviewer_id(), dhcmint_card_url((int) $fighter['serial']),
		dhcmint_author($conn, $userId));

	return array('ok' => true, 'state' => 'requested', 'row' => dhcmint_row($conn, $fighter['id'], $network), 'error' => '');
}

function dhcmint_approve($conn, $rowId, $adminId) {
	/*
	 * THE APPROVAL IS BOUND TO WHAT WAS LOOKED AT. Read first, because once
	 * the state is written the chance to record what it applied to is gone --
	 * and an approval that does not say what it approved is an approval that
	 * covers whatever the Fighter becomes next.
	 */
	$h = @$conn->query(sprintf(
		"SELECT f.traits_hash FROM dhc_mints m
		   INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		  WHERE m.id = %d LIMIT 1", (int) $rowId));
	$hash = $h && $h->num_rows ? (string) $h->fetch_assoc()['traits_hash'] : '';

	/*
	 * AN ALREADY-MINTED FIGHTER KEEPS ITS STATE.
	 *
	 * Approving a CHANGED mint is the same act -- somebody looked at the art
	 * and said yes -- but writing 'approved' over 'confirmed' would un-mint
	 * it as far as this database is concerned: the token would stop reading
	 * as on chain, the stale check would stop matching, and the Fighter would
	 * be offered for minting a second time.
	 */
	$cur = @$conn->query('SELECT state, approved_hash FROM dhc_mints WHERE id = ' . (int) $rowId . ' LIMIT 1');
	$cur = $cur && $cur->num_rows ? $cur->fetch_assoc() : array();
	$was = (string) ($cur['approved_hash'] ?? '');
	$st  = (string) ($cur['state'] ?? '');

	/*
	 * APPROVING THE SAME BUILD TWICE ANNOUNCES ONCE.
	 *
	 * Two identical "Approved: MK Ultra" posts, a second apart, from two
	 * presses of a button that gives no sign it did anything. The write is
	 * harmless -- same hash, same timestamp -- but the announcement is not:
	 * it pings the player twice for one decision and makes the channel read
	 * as broken.
	 *
	 * Compared against the hash rather than guarded by a flag, so it is the
	 * BUILD that was already approved, not the row. Approve, let them change
	 * it, approve again, and the second one is a real decision that should
	 * announce.
	 */
	$already = ($was !== '' && $hash !== '' && hash_equals($was, $hash));
	$to      = in_array($st, array('submitted', 'confirmed'), true) ? $st : 'approved';

	$ok = dhcmint_set_state($conn, $rowId, $to, array(
		'approved_by'   => (int) $adminId,
		'approved_at'   => date('Y-m-d H:i:s'),
		'approved_hash' => $hash,
		'reject_reason' => '',
	));
	if (!$ok) return false;

	$r = @$conn->query(sprintf(
		"SELECT m.network, m.asset_name, m.user_id, f.name, f.serial, u.username, u.discord_id
		   FROM dhc_mints m
		   INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		   LEFT  JOIN users u ON u.id = m.user_id
		  WHERE m.id = %d LIMIT 1", (int) $rowId));
	if ($r && $r->num_rows) {
		$x   = $r->fetch_assoc();
		$who = trim((string) $x['name']) ?: dhcf_default_name((int) $x['serial']);
		/*
		 * MINT OR UPDATE, in the words that match what they are about to do.
		 * An already-minted Fighter is being cleared to push a new datum, and
		 * telling its owner it is "cleared to mint" invites them to look for
		 * a mint button that is not there.
		 */
		$isUpdate = in_array($st, array('submitted', 'confirmed'), true);
		/* THE PLAYER IS PINGED, not the reviewer. They are the one waiting,
		   and an approval nobody is told about is a queue that still feels
		   stuck from the only side that matters. */
		if (!$already) dhcmint_announce($isUpdate ? 'Cleared to update: ' . $who
		                                          : 'Approved: ' . $who,
			'**' . $who . '** has had its look and is cleared to '
			. ($isUpdate ? 'update' : 'mint')
			. (!empty($x['username']) ? ' for **' . $x['username'] . '**' : '') . '.'
			/* WITH THE DOOR, NOT JUST THE NEWS. "Go and mint it" with nothing to
			   press means finding the page again from a Discord message, and
			   the first tester who got one of these came back to ask whether
			   he was meant to be waiting for something else. */
			. "\n" . ($isUpdate
				? 'Push the update whenever you like - the token catches up, artwork and all: '
				: 'Go and mint it whenever you like: ')
			. 'https://skulliance.io/staking/dhcmint.php', '', (string) $x['network'],
			preg_replace('/[^0-9]/', '', (string) $x['discord_id']),
			dhcmint_card_url((int) $x['serial']),
			dhcmint_author($conn, (int) $x['user_id']));
	}
	return true;
}

/**
 * Turn one down, with a reason the player can read.
 *
 * A REJECTION WITH NO REASON IS AN ARGUMENT LATER, so the reason is a
 * required argument rather than an optional field nobody fills in.
 */
/**
 * Tell the player what has to be sorted out first, and KEEP IT IN THE QUEUE.
 *
 * THIS IS NOT A REFUSAL AND IT IS NOT A STATE CHANGE. The row stays
 * 'requested', because the thing being waited on is usually US -- two layers
 * of ours drawn in the wrong order -- and the Fighter is fine. Moving it to
 * 'rejected' would drop it off the review list, which is exactly where it
 * needs to stay: the queue is the to-do list, and the item is not done.
 *
 * So the player gets an explanation and a timeframe, the note is recorded
 * against the row, and it sits in the queue until whoever reviews it has
 * fixed the art and can approve it. It can be sent more than once; the latest
 * note replaces the last.
 */
function dhcmint_revise($conn, $rowId, $adminId, $note) {
	$note = trim((string) $note);
	if ($note === '') return false;   /* a delay with no explanation is just a delay */

	$row = @$conn->query('SELECT * FROM dhc_mints WHERE id = ' . (int) $rowId . ' LIMIT 1');
	$row = $row && $row->num_rows ? $row->fetch_assoc() : null;
	if (!$row) return false;

	/* State deliberately unchanged -- re-stated rather than omitted, so the
	   next person to read this cannot mistake it for an oversight. */
	$ok = dhcmint_set_state($conn, $rowId, (string) $row['state'], array(
		'reject_reason' => $note,
		'revised_at'    => date('Y-m-d H:i:s'),
		'approved_by'   => (int) $adminId,
	));
	if (!$ok) return false;

	$r = @$conn->query(sprintf(
		"SELECT f.name, f.serial, u.username, u.discord_id
		   FROM dhc_mints m
		   INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		   LEFT  JOIN users u ON u.id = m.user_id
		  WHERE m.id = %d LIMIT 1", (int) $rowId));
	if ($r && $r->num_rows) {
		$x   = $r->fetch_assoc();
		$who = trim((string) $x['name']) ?: dhcf_default_name((int) $x['serial']);
		dhcmint_announce('Hold on ' . $who,
			'**' . $who . '** is not refused - there is something to sort out first, '
			. 'and it is probably at our end.' . "\n\n" . $note . "\n\n"
			. 'It stays in the queue. You will be pinged again the moment it is cleared.',
			'', (string) $row['network'],
			preg_replace('/[^0-9]/', '', (string) $x['discord_id']),
			dhcmint_card_url((int) $x['serial']));
	}
	return true;
}

function dhcmint_reject($conn, $rowId, $adminId, $reason) {
	$reason = trim((string) $reason);
	if ($reason === '') $reason = 'not approved for minting';
	return dhcmint_set_state($conn, $rowId, 'rejected', array(
		'approved_by'   => (int) $adminId,
		'approved_at'   => date('Y-m-d H:i:s'),
		'reject_reason' => $reason,
	), $reason);
}

/** Everything waiting on a human, newest first. */
function dhcmint_queue($conn, $network, $states = null) {
	$states = $states ?: array('requested');
	$in = array();
	foreach ($states as $st) $in[] = "'" . $conn->real_escape_string($st) . "'";
	$out = array();
	$r = @$conn->query(sprintf(
		"SELECT m.*, f.name AS fighter_name, f.traits AS live_traits, f.traits_hash,
		        u.username, u.discord_id, u.avatar
		 FROM dhc_mints m
		 INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		 LEFT  JOIN users u ON u.id = m.user_id
		 WHERE m.network = '%s' AND m.state IN (%s)
		 ORDER BY m.requested_at ASC, m.id ASC LIMIT 200",
		$conn->real_escape_string($network), implode(',', $in)));
	if ($r) while ($row = $r->fetch_assoc()) $out[] = $row;
	return $out;
}

/* ------------------------------------------------------------------ *
 * Reconciliation: the chain and the platform describing one thing.
 * ------------------------------------------------------------------ */

/**
 * The collections row for this policy, created on first need.
 *
 * WHY THIS IS THE WHOLE RECONCILIATION. The platform already knows how to
 * track an NFT: the wallet sweep reads every registered wallet, matches
 * assets against collections.policy, and keeps nfts.user_id current. Giving
 * our policy a collections row and each minted Fighter an nfts row means all
 * of that machinery starts working on this collection for free -- staking,
 * the Collection page, ownership.
 *
 * It also means we do NOT write our own ownership tracker, which would be a
 * second thing that can disagree with the first.
 */
function dhcmint_collection_id($conn, $network) {
	$policy = dhcmint_policy_id($conn, $network);
	if ($policy === '') return 0;

	$r = @$conn->query(sprintf("SELECT id FROM collections WHERE policy = '%s' LIMIT 1",
		$conn->real_escape_string($policy)));
	if ($r && $r->num_rows) { $row = $r->fetch_assoc(); return (int) $row['id']; }

	/* Preprod rehearsals must not create a mainnet-looking collection. */
	$name = dhcmint_collection_name() . ($network === 'preprod' ? ' (preprod test)' : '');
	$ok = @$conn->query(sprintf(
		"INSERT INTO collections (name, policy) VALUES ('%s','%s')",
		$conn->real_escape_string($name), $conn->real_escape_string($policy)));
	if (!$ok) { error_log('dhcmint: could not create the collections row: ' . $conn->error); return 0; }
	return (int) $conn->insert_id;
}

/**
 * Give a confirmed mint its nfts row, so the platform can see it.
 *
 * THE ASSET ID IS A CIP-14 FINGERPRINT, not policy+name. nfts.asset_id has
 * always held the fingerprint, so a row inserted with policy+name would be
 * invisible to every existing query -- the collection would look empty to
 * the staking sweep and to the player's own page, with nothing erroring.
 *
 * It is the (222) USER token that is recorded. The (100) reference token is
 * ours, sits at our address, and is not a thing anybody owns or stakes.
 */
function dhcmint_reconcile($conn, $row) {
	if ((int) ($row['nft_id'] ?? 0) > 0) return (int) $row['nft_id'];

	$network = (string) $row['network'];
	$policy  = (string) $row['policy_id'];
	$plain   = (string) $row['asset_name'];
	if ($policy === '' || $plain === '') return 0;

	$collectionId = dhcmint_collection_id($conn, $network);
	if ($collectionId <= 0) return 0;

	$userName = cardano_cip68_asset_name(222, $plain);
	try { $fingerprint = cardano_asset_fingerprint($policy, $userName); }
	catch (Exception $e) { error_log('dhcmint: fingerprint: ' . $e->getMessage()); return 0; }

	/* Already there from a wallet sweep? Adopt it rather than making a second. */
	$r = @$conn->query(sprintf("SELECT id FROM nfts WHERE asset_id = '%s' LIMIT 1",
		$conn->real_escape_string($fingerprint)));
	if ($r && $r->num_rows) {
		$ex = $r->fetch_assoc();
		dhcmint_set_state($conn, $row['id'], $row['state'], array('nft_id' => (int) $ex['id']));
		return (int) $ex['id'];
	}

	$meta  = json_decode((string) $row['metadata'], true);
	$label = is_array($meta) && !empty($meta['name']) ? (string) $meta['name'] : $plain;

	$id = function_exists('createNFT')
	    ? createNFT($conn, $fingerprint, $plain, $label, (string) $row['image_cid'],
	                $collectionId, (int) $row['user_id'], 1)
	    : 0;
	if (!$id) { error_log('dhcmint: createNFT failed for ' . $plain); return 0; }

	dhcmint_set_state($conn, $row['id'], $row['state'], array('nft_id' => (int) $id));
	return (int) $id;
}

/**
 * Move a Fighter to whoever now holds its NFT.
 *
 * THE RULE IS POSITIVE SIGHTING ONLY. The Fighter follows the token when the
 * token is SEEN in another registered player's wallet -- never when it is
 * merely absent from the seller's. verify's sweep sets nfts.user_id = 0 for
 * an asset it did not see this pass, and an asset can go unseen for reasons
 * that have nothing to do with ownership: a wallet unregistered, an API
 * timeout, a hardware wallet not connected. Treating absence as a sale would
 * take a Fighter off a player who still owns it.
 *
 * SO A SOLD FIGHTER KEEPS WORKING FOR ITS OLD OWNER until the buyer registers
 * the wallet holding it, and that is the right trade: the cost of being slow
 * is someone plays a Fighter they sold for a while, and the cost of being
 * fast is someone loses one they did not.
 *
 * Returns a list of what moved, for the admin page and the log.
 */
function dhcmint_follow_owners($conn, $network) {
	$moved = array();
	$sql = sprintf(
		"SELECT m.id, m.fighter_id, m.user_id AS mint_user, m.asset_name,
		        n.user_id AS holder, f.user_id AS fighter_user, f.serial, f.name
		 FROM dhc_mints m
		 INNER JOIN nfts n ON n.id = m.nft_id
		 INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		 WHERE m.network = '%s' AND m.state = 'confirmed' AND m.nft_id > 0
		   AND n.user_id > 0 AND n.user_id <> f.user_id",
		$conn->real_escape_string($network));
	$r = @$conn->query($sql);
	if (!$r) return $moved;

	while ($row = $r->fetch_assoc()) {
		$to = (int) $row['holder'];
		$ok = @$conn->query(sprintf(
			"UPDATE dhc_fighters SET user_id = %d, updated_at = NOW() WHERE id = %d",
			$to, (int) $row['fighter_id']));
		if (!$ok) continue;
		/* The mint record follows too, so "whose mint was this" stays answerable. */
		/* user_id follows the token. built_by never does -- it records who
		   spent the traits, which a sale does not change. */
		@$conn->query(sprintf("UPDATE dhc_mints SET user_id = %d, updated_at = NOW() WHERE id = %d",
			$to, (int) $row['id']));
		$moved[] = array('serial' => (int) $row['serial'], 'name' => (string) $row['name'],
		                 'from' => (int) $row['fighter_user'], 'to' => $to);
		error_log(sprintf('dhcmint: Fighter %d followed its NFT from user %d to user %d',
			(int) $row['serial'], (int) $row['fighter_user'], $to));
	}
	return $moved;
}

/**
 * Ask the chain whether a submitted mint landed, and finish it if it did.
 *
 * SUBMITTED IS NOT MINTED. The node accepting a transaction means it is
 * valid, not that it is in a block -- so a row left at 'submitted' is a
 * question nobody is asking. This asks it, and on a yes does the two things
 * that only make sense once it is true: records the confirmation, and gives
 * the asset its nfts row.
 */
function dhcmint_refresh($conn, $row) {
	if (($row['state'] ?? '') !== 'submitted' || empty($row['tx_hash'])) {
		return array('ok' => true, 'state' => (string) ($row['state'] ?? ''), 'changed' => false);
	}
	$network = (string) $row['network'];
	$r = ctx_koios($network, '/tx_status', array('_tx_hashes' => array((string) $row['tx_hash'])));
	if (!$r['ok']) return array('ok' => false, 'error' => $r['error'], 'changed' => false);

	$t = is_array($r['data']) ? ($r['data'][0] ?? null) : null;
	$conf = is_array($t) ? (int) ($t['num_confirmations'] ?? 0) : 0;
	if ($conf < 1) return array('ok' => true, 'state' => 'submitted', 'changed' => false, 'confirmations' => 0);

	/*
	 * THE CONFIRM IS A CONDITIONAL UPDATE, AND THAT IS THE LOCK.
	 *
	 * Two things call this now and neither knows about the other: the
	 * site-wide sweep in dhcmint_tick(), and the minting player's own browser
	 * polling ajax/mint-status.php. Both read the row as 'submitted', both
	 * ask Koios, both get a confirmation -- and before this, both wrote the
	 * state and both announced. Two "Minted" posts for one token.
	 *
	 * Writing WHERE state='submitted' means exactly one of them changes a
	 * row, and affected_rows says which. Everything below -- the nfts record,
	 * the announcement, and eventually the mainnet reward -- hangs off that
	 * one, so none of it can happen twice. Same shape as dhca_finish()'s
	 * guard against two clients ending one battle.
	 */
	$claimed = @$conn->query(sprintf(
		"UPDATE dhc_mints SET state='confirmed', confirmed_at=NOW(), updated_at=NOW()
		 WHERE id=%d AND state='submitted'", (int) $row['id']));
	if (!$claimed || $conn->affected_rows !== 1) {
		/* Somebody else got there first. Not an error -- the row is confirmed
		   either way, and it is their job to announce it. */
		return array('ok' => true, 'state' => 'confirmed', 'changed' => false,
		             'confirmations' => $conf);
	}
	$row['state'] = 'confirmed';
	$nftId = dhcmint_reconcile($conn, $row);

	/*
	 * ANNOUNCED ON CONFIRMATION, NOT ON SUBMISSION. A node accepting a
	 * transaction means it is valid, not that it is in a block -- announcing
	 * at submit would occasionally celebrate something that never landed.
	 */
	/*
	 * TODO, MAINNET ONLY: REWARD THE MINTER HERE.
	 *
	 * Somebody has just parted with real money for a token, and the platform
	 * gives them nothing back but the token. Points, items, weapons, armour,
	 * traits -- whatever makes it obvious the mint is appreciated and feeds
	 * the games rather than sitting beside them. Decided 2026-12-31; what and
	 * how much is not designed yet.
	 *
	 * NOT ON PREPROD. A test mint costs nothing, so paying rewards for one is
	 * a free faucet, and the public test would quietly become an economy
	 * exploit. Gate it on $network === 'mainnet'.
	 *
	 * AND IT GOES HERE, on confirmation, for the same reason the announcement
	 * does -- a node accepting a transaction is not a transaction in a block.
	 * It must be idempotent per mint row: dhcmint_refresh_all() sweeps every
	 * 'submitted' row and a retry must not pay twice.
	 */
	$meta = json_decode((string) $row['metadata'], true);
	$name = is_array($meta) && !empty($meta['name']) ? (string) $meta['name'] : (string) $row['asset_name'];
	/* And the player again on the way out: this is the good news, and it
	   arrives minutes after they walked away from the page. */
	dhcmint_announce('Minted: ' . $name,
		'**' . $name . '** is on chain as `' . $row['asset_name'] . '`.'
		. "\nTransaction `" . substr((string) $row['tx_hash'], 0, 16) . '...`',
		(string) $row['image_cid'], $network,
		dhcmint_discord_id($conn, (int) $row['user_id']));
	return array('ok' => true, 'state' => 'confirmed', 'changed' => true,
	             'confirmations' => $conf, 'nft_id' => $nftId);
}

/** Every submitted row on a network, asked at once. For the admin page or a cron. */
/**
 * Advance any mint still sitting at 'submitted', at most once a minute.
 *
 * NOTHING WAS CALLING dhcmint_refresh_all(). The only thing that ever moved a
 * row to 'confirmed' was the minting player's own browser polling while the
 * overlay was open -- so closing the tab, or a poll that failed, left a token
 * that is ON CHAIN recorded here as merely submitted. No nfts row, no
 * ownership follow, no "Minted" announcement, and -- once updates existed --
 * no way to mark it stale either, because that only matched confirmed rows.
 *
 * It was found exactly that way: a Fighter minted with six confirmations on
 * chain, still 'submitted' here, and therefore refusing to offer an update
 * after its traits changed.
 *
 * THROTTLED BY A CONDITIONAL UPDATE, which is also the lock. Several page
 * loads at once all read the same old timestamp; only the one whose UPDATE
 * matches it does the work. The same shape as dhcat_tick(), and for the same
 * reason -- there is no cron here, so the work has to ride on page loads
 * without every load paying for it.
 */
function dhcmint_tick($conn, $network, $everySeconds = 60) {
	dhcmint_install($conn);
	$key  = 'tick_' . $network;
	$now  = time();
	$last = (int) dhcmint_setting($conn, $key);
	if ($last > 0 && ($now - $last) < $everySeconds) return array('skipped' => true);

	/* INSERT IGNORE first so the conditional UPDATE below has a row to match
	   against the very first time this ever runs. */
	@$conn->query(sprintf("INSERT IGNORE INTO dhc_mint_settings (k,v) VALUES ('%s','0')",
		$conn->real_escape_string($key)));
	@$conn->query(sprintf("UPDATE dhc_mint_settings SET v='%d' WHERE k='%s' AND v='%s'",
		$now, $conn->real_escape_string($key), $conn->real_escape_string((string) $last)));
	if (!$conn->affected_rows) return array('skipped' => true);   /* somebody else has it */

	return dhcmint_refresh_all($conn, $network);
}

function dhcmint_refresh_all($conn, $network) {
	$out = array('checked' => 0, 'confirmed' => 0, 'errors' => array());
	$r = @$conn->query(sprintf(
		"SELECT * FROM dhc_mints WHERE network = '%s' AND state = 'submitted' LIMIT 100",
		$conn->real_escape_string($network)));
	if (!$r) return $out;
	while ($row = $r->fetch_assoc()) {
		$out['checked']++;
		$res = dhcmint_refresh($conn, $row);
		if (!empty($res['changed'])) $out['confirmed']++;
		if (empty($res['ok'])) $out['errors'][] = $row['asset_name'] . ': ' . $res['error'];
	}
	if ($out['confirmed'] > 0) $out['moved'] = dhcmint_follow_owners($conn, $network);
	return $out;
}

/**
 * Is this Fighter minted and confirmed on any network?
 *
 * Asked by the assembler before it will save a change, which is the whole of
 * the owner's rule: a minted Fighter's traits and its on-chain record change
 * together or not at all.
 */
function dhcmint_is_minted($conn, $fighterId) {
	$r = @$conn->query(sprintf(
		"SELECT network, asset_name FROM dhc_mints
		 WHERE fighter_id = %d AND state = 'confirmed' LIMIT 1", (int) $fighterId));
	if (!$r || !$r->num_rows) return null;
	return $r->fetch_assoc();
}

/**
 * Does this player actually hold the NFT right now?
 *
 * LISTING IT PUTS IT IN A CONTRACT, NOT A WALLET. On jpg.store the token
 * moves to a script address, so it is in nobody's wallet -- our ownership
 * follow correctly leaves the Fighter with the seller, which means the seller
 * could still change it while a buyer is looking at the listing. The buyer
 * would be bidding on one Fighter and receiving another.
 *
 * And the reference token is at OUR address, so being listed does not stop us
 * writing a new datum. Nothing else would have caught this.
 */
function dhcmint_holds_nft($conn, $userId, $fighterId) {
	$r = @$conn->query(sprintf(
		"SELECT n.user_id FROM dhc_mints m
		 INNER JOIN nfts n ON n.id = m.nft_id
		 WHERE m.fighter_id = %d AND m.state = 'confirmed' AND m.nft_id > 0 LIMIT 1",
		(int) $fighterId));
	if (!$r || !$r->num_rows) return false;
	$row = $r->fetch_assoc();
	return (int) $row['user_id'] === (int) $userId;
}

/**
 * Mark a minted Fighter's datum as behind the Fighter.
 *
 * A CANARY, NOT A WORKFLOW. dhcf_update_fighter() refuses to save a change to
 * a minted Fighter at all -- the traits and the datum move together or not at
 * all -- so this should never fire through the normal path and
 * admin-mint-queue.php's list of stale Fighters should stay empty forever.
 *
 * Kept precisely because of that: if anything ever does appear there, a route
 * exists that bypasses the rule, and an empty alarm costs nothing to leave
 * armed.
 */
/**
 * Is this token's datum behind the Fighter? DERIVED, not trusted.
 *
 * datum_stale is a flag somebody has to remember to set, and the first time
 * it mattered it was not set: dhcmint_mark_stale() only matched rows in state
 * 'confirmed', the row in question said 'submitted' because nothing had ever
 * swept it, and so a Fighter whose head had been changed offered no update at
 * all. A flag that is wrong is worse than no flag, because everything
 * downstream believes it.
 *
 * The mint row already stores the traits that were minted -- prepare writes
 * them, and so does an update. Comparing that against the Fighter's live
 * hash answers the question from the data instead of from a reminder, and
 * repairs itself the moment anything looks.
 *
 * The flag stays as a cheap index for the admin list; this is the truth.
 */
function dhcmint_datum_behind($mintedTraitsJson, $liveHash) {
	$minted = json_decode((string) $mintedTraitsJson, true);
	if (!is_array($minted) || !$minted) return false;   /* never prepared: nothing to be behind */
	if (trim((string) $liveHash) === '')  return false;
	if (!function_exists('dhcf_traits_hash')) return false;
	return !hash_equals(dhcf_traits_hash($minted), (string) $liveHash);
}

function dhcmint_mark_stale($conn, $fighterId) {
	$fid = (int) $fighterId;
	$ok = (bool) @$conn->query(sprintf(
		"UPDATE dhc_mints SET datum_stale = 1, updated_at = NOW()
		 WHERE fighter_id = %d AND state IN ('submitted','confirmed')", $fid));
	dhcmint_announce_stale($conn, $fid);
	return $ok;
}

/**
 * Tell the channel that a minted Fighter has been changed and is waiting
 * for a look.
 *
 * WHY THIS EXISTS. A first mint announces: the player presses Ask to mint
 * and the request goes to #dhc-mints where everybody, including the
 * reviewer, can see it. An UPDATE did none of that. Changing a minted
 * Fighter simply made it appear in an admin list nobody is watching, with
 * no ping to the reviewer and nothing at all for the player -- "oh I see
 * it's in a queue that we don't see? maybe post the update requests to the
 * #dhc-mints channel too so we can see that they were sent?" (fomz).
 *
 * He is right, and it is worse than invisible: the player's page says the
 * new build "is waiting for a look", which is a promise that somebody has
 * been told. Nobody had been.
 *
 * ONCE PER BUILD, keyed on the Fighter's own traits hash rather than on a
 * flag. datum_stale goes to 1 on the first change and nothing ever clears
 * it, so a flag-guard would announce the first edit and swallow every one
 * after it. Comparing against told_hash means each distinct build is
 * announced exactly once however many times it is edited back and forth.
 */
function dhcmint_announce_stale($conn, $fighterId) {
	$fid = (int) $fighterId;
	if ($fid <= 0) return;
	/* told_hash is new, and a SELECT naming a column that is not there
	   fails SILENTLY through the @ -- which would be this feature doing
	   nothing, forever, with no error anywhere. install() is static-guarded
	   and reconciles the columns, so it costs one call per request. */
	dhcmint_install($conn);

	$r = @$conn->query(sprintf(
		"SELECT m.id, m.network, m.asset_name, m.user_id, m.told_hash, m.approved_hash,
		        f.name, f.serial, f.traits_hash, u.username, u.discord_id
		   FROM dhc_mints m
		   INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		   LEFT  JOIN users u ON u.id = m.user_id
		  WHERE m.fighter_id = %d AND m.state IN ('submitted','confirmed')", $fid));
	if (!$r) return;

	while ($x = $r->fetch_assoc()) {
		$live = trim((string) $x['traits_hash']);
		if ($live === '') continue;
		/* Already told them about THIS build. */
		if (hash_equals((string) $x['told_hash'], $live)) continue;
		/* Already approved for this exact build -- there is nothing to
		   review and nothing to say. */
		if (hash_equals((string) $x['approved_hash'], $live)) continue;

		@$conn->query(sprintf("UPDATE dhc_mints SET told_hash = '%s' WHERE id = %d",
			$conn->real_escape_string($live), (int) $x['id']));

		$who = trim((string) $x['name']) ?: dhcf_default_name((int) $x['serial']);
		dhcmint_announce('Update requested: ' . $who
			. (!empty($x['username']) ? ' - ' . $x['username'] : ''),
			'**' . $who . '** (' . dhcmint_asset_plain((int) $x['serial']) . ')'
			. (!empty($x['username']) ? ' was changed by **' . $x['username'] . '**' : ' was changed')
			. ' after minting, so the token no longer describes it.' . "\n"
			. 'It needs a look before the datum can be updated - the artwork changed '
			. 'too, and that is what gets checked. Nothing is at risk while it waits: '
			. 'the token still says exactly what it said before.',
			'', (string) $x['network'], dhcmint_reviewer_id(),
			dhcmint_card_url((int) $x['serial']),
			dhcmint_author($conn, (int) $x['user_id']));
	}
}

/** Minted Fighters whose on-chain datum no longer matches the Fighter. */
function dhcmint_stale_list($conn, $network) {
	$out = array();
	$r = @$conn->query(sprintf(
		"SELECT m.*, f.name AS fighter_name, f.serial, f.traits_hash, f.id AS fid,
		        u.username, u.discord_id, u.avatar
		 FROM dhc_mints m
		 INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		 LEFT  JOIN users u ON u.id = m.user_id
		 WHERE m.network = '%s' AND m.state IN ('submitted','confirmed')
		 ORDER BY m.updated_at ASC LIMIT 500", $conn->real_escape_string($network)));

	/*
	 * FILTERED IN PHP, BY THE SAME COMPARISON THE PLAYER'S PAGE USES.
	 *
	 * The first version asked SQL for datum_stale = 1 or a mismatched
	 * approved_hash, and found nothing -- because the Fighter it was supposed
	 * to find had neither. Its flag was never set (the row still said
	 * 'submitted' when it was edited, and mark_stale only matched confirmed)
	 * and it was approved before approved_hash existed, so that column is
	 * empty. The player's page listed it and this one said zero.
	 *
	 * dhcmint_datum_behind() is the definition. It hashes the traits the mint
	 * actually recorded and compares them to the Fighter's live hash, which
	 * SQL cannot do -- and which is why the two disagreed in the first place:
	 * one of them was asking a proxy question.
	 */
	/*
	 * TWO QUESTIONS, AND THE LIST USED TO ANSWER BOTH AT ONCE.
	 *
	 *   Is the token behind?      -- true until the owner pushes the update.
	 *   Does this need MY review? -- false the moment it is approved.
	 *
	 * Approving left the Fighter sitting in the list, because the token was
	 * still behind, and that read as the button not working: "I hit looks
	 * right but it won't clear the queue." Each row now says which of the two
	 * it is, and the page shows the ones that want a human and counts the
	 * rest.
	 */
	if ($r) while ($row = $r->fetch_assoc()) {
		if (empty($row['datum_stale'])
		    && !dhcmint_datum_behind($row['traits'] ?? '', $row['traits_hash'] ?? '')) continue;
		$ok = (string) ($row['approved_hash'] ?? '');
		$row['needs_review'] = ($ok === '' || $ok !== (string) ($row['traits_hash'] ?? ''));
		$out[] = $row;
	}
	return $out;
}

/**
 * Is this CID still the artwork of anything we minted?
 *
 * THE GUARD THAT MAKES UNPINNING SAFE, and it has to look across EVERY
 * network, which is the part that is not obvious. A CID is a hash of the
 * bytes, and rendering is deterministic -- so the same Fighter rendered for a
 * preprod rehearsal and for a mainnet mint produces the IDENTICAL image and
 * therefore the identical CID. Pinata holds one file. Unpinning it after a
 * preprod update would delete the artwork of a live mainnet NFT, and the only
 * way back is re-uploading bytes we might no longer be able to reproduce.
 *
 * It also catches the subtler case: deterministic rendering means a player
 * who reverts a Fighter to an earlier build brings an old CID back to life.
 * "Superseded" is never permanent, so the question is always "is anything
 * pointing at it NOW", never "did we replace it once".
 */
function dhcmint_cid_in_use($conn, $cid, $exceptRowId = 0) {
	$cid = trim((string) $cid);
	if ($cid === '') return true;          /* refuse to act on nothing */
	$r = @$conn->query(sprintf(
		"SELECT id FROM dhc_mints
		 WHERE (image_cid = '%s' OR updated_cid = '%s')%s LIMIT 1",
		$conn->real_escape_string($cid), $conn->real_escape_string($cid),
		$exceptRowId ? ' AND id <> ' . (int) $exceptRowId : ''));
	/* A query that failed is not evidence of absence. */
	if (!$r) return true;
	return $r->num_rows > 0;
}

/**
 * Drop a superseded image, if and only if nothing still points at it.
 *
 * Returns array('ok','freed','error'). A refusal is a normal outcome, not a
 * failure: most of the time the old CID is still in use somewhere and the
 * right answer is to leave it alone.
 */
function dhcmint_release_cid($conn, $cid, $exceptRowId = 0) {
	if (trim((string) $cid) === '') return array('ok' => true, 'freed' => false, 'error' => '');
	if (dhcmint_cid_in_use($conn, $cid, $exceptRowId)) {
		return array('ok' => true, 'freed' => false, 'error' => 'still in use');
	}
	if (!function_exists('ipfs_unpin')) return array('ok' => false, 'freed' => false, 'error' => 'no unpin');

	$r = ipfs_unpin($cid);
	if (!$r['ok']) return array('ok' => false, 'freed' => false, 'error' => $r['error']);
	error_log('dhcmint: released superseded image ' . $cid);
	return array('ok' => true, 'freed' => true, 'error' => '');
}

/* ================================================================== *
 * WHAT A MINT COSTS
 *
 * Priced in DOLLARS and collected in ADA. The artist is a working artist
 * who converts on arrival and cannot carry crypto risk, so his
 * commissioning budget has to accrue in predictable dollars. The treasury
 * takes the other side of that on purpose: a USD peg collects MORE ada
 * while ADA is cheap and less while it is dear, which is the right way
 * round for accumulating.
 *
 * TWO WALLETS, BOTH OURS. The treasury funds the platform; the artist fund
 * accrues against trait batches and is paid out on delivery. Holding the
 * artist's share rather than sending it straight to him is the whole lever
 * -- money already paid cannot buy anything -- and giving him the address
 * means he can watch it fill, which makes the lever visible rather than a
 * matter of trust.
 * ================================================================== */

/** The mint price in USD, or 0 while it is unset and nothing is charged. */
function dhcmint_price_usd($conn, $network) {
	return (float) dhcmint_setting($conn, 'price_usd_' . $network);
}

/** What an UPDATE costs: far less, because it buys storage and not art. */
function dhcmint_update_price_usd($conn, $network) {
	return (float) dhcmint_setting($conn, 'update_price_usd_' . $network);
}

/** Where the money goes. Either may be unset, in which case it is not paid. */
function dhcmint_payee($conn, $network, $which) {
	return trim((string) dhcmint_setting($conn, $which . '_address_' . $network));
}

/** The artist's share of the mint price, as a percentage. */


/**
 * Work out the payments for one mint, at today's rate.
 *
 * REFUSES RATHER THAN GUESSES. If the price is set and no current rate can
 * be had, this fails and the build fails with it -- a stale rate charged to
 * a real player is worse than a mint that waits five minutes, and the
 * fallback everybody reaches for ("use the last price we saw") is exactly
 * how somebody pays half or double.
 *
 * Returns array('ok','payments'=>[],'usd','rate','error').
 */
/**
 * What a tip is allowed to be. Generous, but not a typo.
 *
 * A CEILING AT ALL because the number arrives from a browser and ends up in a
 * transaction the player signs. Without one, a stray keystroke or a tampered
 * request builds a transaction asking for their whole wallet. They would see
 * it in the wallet prompt and refuse -- but a flow whose only safeguard is
 * somebody reading carefully at the last second is not a safeguard.
 */
function dhcmint_tip_max() { return 500; }

/** Where a tip may go. Anything else is treated as no destination at all. */
function dhcmint_tip_destinations() {
	return array('artist', 'treasury', 'split');
}

function dhcmint_payments($conn, $network, $usd = null, $userId = 0,
                          $tipUsd = 0, $tipTo = 'artist') {
	if (!function_exists('adaprice_usd')) {
		require_once __DIR__ . '/adaprice-lib.php';
	}
	$usd = $usd === null ? dhcmint_price_usd($conn, $network) : (float) $usd;

	/*
	 * THE TIP IS CLEANED HERE, not at the edge, because this is the only
	 * function that knows what it means -- and every caller that builds a
	 * transaction comes through it. Negative is not a discount, and a
	 * destination nobody offers is not a destination.
	 */
	$tipUsd = max(0, min((float) $tipUsd, (float) dhcmint_tip_max()));
	if (!in_array($tipTo, dhcmint_tip_destinations(), true)) $tipTo = 'artist';
	if ($tipUsd <= 0) $tipTo = '';

	/* No price AND no tip: minting is free and nothing is collected. A free
	   mint WITH a tip on it is still a transaction worth building. */
	if ($usd <= 0 && $tipUsd <= 0) {
		return array('ok' => true, 'payments' => array(), 'usd' => 0, 'rate' => 0,
		             'tip' => 0, 'tip_to' => '', 'error' => '');
	}

	$p = adaprice_usd();
	if (empty($p['ok']) || $p['usd'] <= 0) {
		return array('ok' => false, 'payments' => array(), 'usd' => $usd, 'rate' => 0,
		             'error' => 'we cannot price this right now - please try again shortly');
	}

	$total  = $usd > 0 ? adaprice_usd_to_lovelace($usd, $p['usd']) : 0;
	$share  = dhcmint_artist_share($conn, $network);

	/*
	 * THE ARTIST'S SHARE IS COMPUTED FROM THE FULL PRICE AND NEVER TOUCHED.
	 * The discount is then taken entirely out of what is left, which is the
	 * treasury's -- so a discount reduces what the PLATFORM earns and what
	 * the PLAYER pays, and changes the artist's number by nothing at all.
	 *
	 * That ordering is the whole guarantee. Taking the discount off the top
	 * and then splitting the remainder would be the obvious implementation
	 * and would quietly make the artist fund every loyalty scheme.
	 */
	$artist = (int) floor($total * $share / 100);

	$disc    = $userId > 0 ? dhcmint_discount($conn, $userId, $network)
	                       : array('percent' => 0, 'parts' => array(), 'raw' => 0, 'cap' => 0, 'capped' => false);
	$off     = (int) floor($total * $disc['percent'] / 100);
	$treas   = max(0, $total - $artist - $off);
	$charged = $artist + $treas;

	/*
	 * THE TIP IS ADDED AFTER THE DISCOUNT, and is never discounted itself.
	 *
	 * A discount reduces what we ask for. A tip is what somebody chose to
	 * give on top, and quietly shaving 25% off it because they hold a Diamond
	 * Skull would be spending their generosity on their own discount. It also
	 * goes where THEY said rather than where the split says, which is the
	 * entire point of asking.
	 */
	$tipLov = $tipUsd > 0 ? adaprice_usd_to_lovelace($tipUsd, $p['usd']) : 0;
	if ($tipLov > 0) {
		if ($tipTo === 'artist')        { $artist += $tipLov; }
		else if ($tipTo === 'treasury') { $treas  += $tipLov; }
		else {
			/* The same split the mint itself uses, so "split it the way the
			   mint does" means exactly that and follows the setting. */
			$tipArtist = (int) floor($tipLov * $share / 100);
			$artist += $tipArtist;
			$treas  += $tipLov - $tipArtist;
		}
		$charged += $tipLov;
	}

	$out = array();
	$aAddr = dhcmint_payee($conn, $network, 'artist');
	$tAddr = dhcmint_payee($conn, $network, 'treasury');

	/*
	 * AN UNSET ADDRESS DOES NOT SILENTLY REDIRECT ITS SHARE. If the artist
	 * fund has no address the artist's share is not collected at all, rather
	 * than quietly going to the treasury -- money arriving somewhere nobody
	 * decided on is the kind of thing found months later.
	 */
	if ($aAddr !== '' && $artist > 0) $out[] = array('label' => 'artist fund', 'address' => $aAddr, 'lovelace' => $artist);
	if ($tAddr !== '' && $treas  > 0) $out[] = array('label' => 'treasury',    'address' => $tAddr, 'lovelace' => $treas);

	return array('ok' => true, 'payments' => $out, 'usd' => $usd, 'rate' => $p['usd'],
	             'artist' => $aAddr !== '' ? $artist : 0, 'treasury' => $tAddr !== '' ? $treas : 0,
	             'total' => $charged, 'list' => $total, 'discount' => $disc,
	             'saved' => $off, 'tip' => $tipUsd, 'tip_to' => $tipTo,
	             'tip_lovelace' => $tipLov, 'error' => '');
}

/** The payout log. Created on demand, like the rest of the mint tables. */
function dhcmint_payouts_install($conn) {
	static $done = false;
	if ($done) return true;
	$done = true;
	@$conn->query(
		"CREATE TABLE IF NOT EXISTS dhc_mint_payouts (
			id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
			network    ENUM('preprod','mainnet') NOT NULL,
			ada        DECIMAL(18,6) NOT NULL DEFAULT 0,
			usd_then   DECIMAL(12,2) NOT NULL DEFAULT 0,
			ada_rate   DECIMAL(16,8) NOT NULL DEFAULT 0,
			note       VARCHAR(300)  NOT NULL DEFAULT '',
			tx_hash    VARCHAR(64)   NOT NULL DEFAULT '',
			paid_by    INT UNSIGNED  NOT NULL DEFAULT 0,
			created_at DATETIME      NOT NULL,
			PRIMARY KEY (id),
			KEY by_network (network, created_at)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	return true;
}

/**
 * Record a payment to the artist, with what it was worth when it left.
 *
 * THE RATE IS TAKEN NOW, not looked up later. The whole arrangement is
 * dollars accrued against ADA held, so a payment recorded without the rate of
 * the day it was sent cannot be reconciled against what was owed -- and the
 * rate of the day is not recoverable six months on without more work than
 * anyone will do.
 */
function dhcmint_record_payout($conn, $network, $ada, $note, $txHash, $byUserId) {
	dhcmint_payouts_install($conn);
	if (!function_exists('adaprice_usd')) require_once __DIR__ . '/adaprice-lib.php';

	$p    = adaprice_usd();
	$rate = !empty($p['ok']) ? (float) $p['usd'] : 0;
	$usd  = $rate > 0 ? ((float) $ada) * $rate : 0;

	return (bool) @$conn->query(sprintf(
		"INSERT INTO dhc_mint_payouts (network, ada, usd_then, ada_rate, note, tx_hash, paid_by, created_at)
		 VALUES ('%s', %f, %f, %f, '%s', '%s', %d, NOW())",
		$conn->real_escape_string($network), (float) $ada, $usd, $rate,
		$conn->real_escape_string(mb_substr((string) $note, 0, 300)),
		$conn->real_escape_string(preg_match('/^[0-9a-f]{64}$/i', (string) $txHash) ? $txHash : ''),
		(int) $byUserId));
}

function dhcmint_payouts($conn, $network) {
	dhcmint_payouts_install($conn);
	$out = array();
	$r = @$conn->query(sprintf(
		"SELECT * FROM dhc_mint_payouts WHERE network = '%s' ORDER BY created_at DESC LIMIT 200",
		$conn->real_escape_string($network)));
	if ($r) while ($row = $r->fetch_assoc()) $out[] = $row;
	return $out;
}

/**
 * What each wallet has taken in, in ADA and in the dollars it represented.
 *
 * COUNTED FROM CONFIRMED MINTS ONLY. A built-but-unsubmitted transaction has
 * paid nobody, and treating it as income would show the artist a figure that
 * can still evaporate.
 *
 * The dollar column is the sum of what each mint CHARGED, at the rate of its
 * own moment -- not today's rate applied to the total. Those are different
 * numbers and only the first one is what was owed.
 */
function dhcmint_accrual($conn, $network) {
	$out = array('mints' => 0,
	             'artist'   => array('ada' => 0.0, 'usd_then' => 0.0),
	             'treasury' => array('ada' => 0.0, 'usd_then' => 0.0));
	$r = @$conn->query(sprintf(
		"SELECT paid_artist, paid_treasury, ada_rate, price_usd FROM dhc_mints
		 WHERE network = '%s' AND state = 'confirmed'", $conn->real_escape_string($network)));
	if (!$r) return $out;

	while ($row = $r->fetch_assoc()) {
		$rate = (float) $row['ada_rate'];
		$a    = (int) $row['paid_artist'];
		$t    = (int) $row['paid_treasury'];
		if ($a === 0 && $t === 0) continue;       /* a free mint collected nothing */
		$out['mints']++;
		$out['artist']['ada']        += $a / 1000000;
		$out['treasury']['ada']      += $t / 1000000;
		$out['artist']['usd_then']   += $rate > 0 ? ($a / 1000000) * $rate : 0;
		$out['treasury']['usd_then'] += $rate > 0 ? ($t / 1000000) * $rate : 0;
	}
	return $out;
}

/* ================================================================== *
 * DISCOUNTS
 *
 * THE ONE RULE EVERYTHING ELSE HANGS OFF: the treasury absorbs every
 * discount and the artist's share is never reduced. The total is floored
 * at whatever percentage the treasury takes, so any number of schemes can
 * be added forever without reopening the arrangement with the artist --
 * and at maximum discount the platform works for free while he is paid in
 * full. That is a thing worth being able to say plainly to both him and
 * the people getting the discount.
 *
 * The ceiling is therefore not a number somebody picked. It is the
 * treasury's share, and it moves if that does.
 * ================================================================== */



/** The highest tier this session holds, or '' for none. */


/** What each tier is worth, as a percentage. */


/** How many Diamond Skulls this player holds. */






/**
 * A public URL for a pinned image, for somewhere that fetches it itself.
 *
 * NOT OUR OWN GATEWAY. The dedicated Pinata gateway answers 403 to the
 * outside world, and our own vault sits behind the deliberate 403 on
 * dhc/mint. Discord fetches this itself and caches it, so it needs a gateway
 * that answers anybody -- the first of the measured list, which is ordered by
 * what actually worked from here.
 */
function dhcmint_public_image($cid) {
	if (trim((string) $cid) === '') return '';
	return dhcmint_gateway_base() . rawurlencode($cid);
}

/**
 * The gateway base, with its trailing slash, for a caller that appends its
 * own CID -- the mint page builds the URL in JavaScript.
 *
 * BEST-FIRST FROM THE MEASURED LIST. Not ipfs.io, which that file records as
 * answering this server with 429; the first entry is whatever actually
 * responded when the gateways were last probed.
 */
function dhcmint_gateway_base() {
	$g    = function_exists('ipfs_gateways') ? array_values(ipfs_gateways()) : array();
	$base = !empty($g[0]) ? rtrim((string) $g[0], '/') : 'https://ipfs.filebase.io/ipfs';
	if (substr($base, -5) !== '/ipfs') $base .= '/ipfs';
	return $base . '/';
}

/**
 * Tell the channel something happened to a mint.
 *
 * ONE PLACE, so the three announcements cannot drift into three different
 * voices or three different channels. Guarded, because the mint library has
 * to work where webhooks.php was never loaded -- and because an announcement
 * failing must never fail the thing it is announcing, which has already
 * happened by the time this runs.
 *
 * REJECTIONS ARE NOT ANNOUNCED. "Your Fighter was turned down" is between the
 * player and whoever turned it down; posting it publicly would make a review
 * into a humiliation and would stop people asking.
 */
/**
 * Announce something in the mints channel, optionally pinging one person.
 *
 * $mention IS A DISCORD ID AND IT GOES IN $content, NOT IN THE EMBED. Discord
 * only delivers an actual notification for a <@id> written in the message's
 * top-level content field; the same mention inside a title or description
 * renders as a highlighted name and notifies nobody -- see the note at the
 * top of webhooks.php. A ping that does not ping is worse than none, because
 * everybody can see you were tagged and nobody can see that you were not told.
 */
/**
 * A picture of the Fighter for an announcement made BEFORE anything is pinned.
 *
 * The request and approval posts happen while there is deliberately no IPFS
 * image -- nothing is rendered or pinned until a human says yes, because the
 * free tier is finite and a refused request must not spend any of it. So
 * those two had no image and Discord fell back to the default skull, on the
 * one post whose whole purpose is to show somebody some art.
 *
 * dhc-card.php IS THE ANSWER AND NOT A SECOND RENDERER. It already draws a
 * 1200x630 composite for link unfurls, is public, and caches to disk keyed on
 * the Fighter's traits_hash -- so an edited Fighter gets a new picture
 * automatically. Re-deriving that cache key here to point at the file
 * directly would be a second copy of an identity rule that already exists,
 * and the kind that goes stale silently.
 */
function dhcmint_card_url($serial) {
	$serial = (int) $serial;
	if ($serial <= 0) return '';
	/*
	 * THE LAYER RULES ARE IN THE URL, not just in the server's cache key.
	 *
	 * Discord caches the image it fetched by URL and does not come back,
	 * so rebuilding the card on this end changes nothing for the people
	 * the post was for -- "the discord image on the notification was
	 * still showing the problematic trait layering". A new URL is the
	 * only thing that makes a CDN look again.
	 *
	 * Required rather than guarded: a card URL that silently loses its
	 * version is a stale picture nobody can explain.
	 */
	require_once dirname(__DIR__) . '/dhcfighters-config.php';
	return 'https://skulliance.io/staking/dhc-card.php?serial=' . $serial
	     . '&v=' . dhcf_rules_version();
}

function dhcmint_announce($title, $body, $imageCid = '', $network = 'preprod', $mention = '',
                          $imageUrl = '', $author = null) {
	if (!function_exists('skl_discordmsg')) {
		error_log('dhcmint_announce: webhooks.php is not loaded, so nothing was posted');
		return false;
	}
	$mention = preg_replace('/[^0-9]/', '', (string) $mention);
	$content = $mention !== '' ? '<@' . $mention . '>' : '';
	/* The pinned artwork once there is one, the rendered card before then. */
	$img = $imageCid !== '' ? dhcmint_public_image($imageCid) : (string) $imageUrl;
	skl_discordmsg($title, $body, $img,
		'https://skulliance.io/staking/dhcmint.php', 'mints', '', '00c8a0',
		$author, null, $content);
	return true;
}

/**
 * WHOSE POST THIS IS, as an embed author line with their avatar.
 *
 * THREE REQUESTS ARRIVED TOGETHER AND WERE READ AS ONE PERSON'S. The name was
 * in the post, in the middle of a sentence, and a channel of near-identical
 * embeds is skimmed rather than read -- so two other players' Fighters were
 * approved in a reply that told one of them they were all his. He had to
 * correct it himself.
 *
 * A face at the top-left of the embed is the thing that cannot be skimmed
 * past, and it is the same face Discord puts beside everything else they say
 * in the channel, so the identification costs no reading at all.
 *
 * Falls back to the name alone when there is no usable avatar hash, and to
 * null when there is not even a name -- an author block with an empty name is
 * a blank bar across the top of the embed.
 */
function dhcmint_author($conn, $userId) {
	if ((int) $userId <= 0) return null;
	$r = @$conn->query('SELECT username, discord_id, avatar FROM users WHERE id = '
	                   . (int) $userId . ' LIMIT 1');
	if (!$r || !$r->num_rows) return null;
	$u    = $r->fetch_assoc();
	$name = trim((string) $u['username']);
	if ($name === '') return null;

	$out = array('name' => $name);
	require_once dirname(__DIR__) . '/avatar-lib.php';
	$icon = avatar_url((string) $u['discord_id'], (string) $u['avatar'], 128);
	/* avatar_url() returns a RELATIVE placeholder path when there is nothing
	   to show, and Discord needs an absolute URL or it drops the whole author
	   block -- name included. So only a CDN URL is passed on. */
	if (strpos($icon, 'https://') === 0) $out['icon_url'] = $icon;
	return $out;
}

/** The Discord id of whoever owns this platform account, or ''. */
function dhcmint_discord_id($conn, $userId) {
	if ((int) $userId <= 0) return '';
	$r = @$conn->query('SELECT discord_id FROM users WHERE id = ' . (int) $userId . ' LIMIT 1');
	if (!$r || !$r->num_rows) return '';
	return preg_replace('/[^0-9]/', '', (string) $r->fetch_assoc()['discord_id']);
}

/**
 * Whoever reviews the queue -- the person a new request has to reach.
 *
 * From the credentials file rather than a role lookup: this is one person,
 * the file already defines them for alertAdmin(), and a second way of
 * answering the same question is a second thing to keep in step.
 */
function dhcmint_reviewer_id() {
	global $discordid_oculusorbus;
	return isset($discordid_oculusorbus) ? preg_replace('/[^0-9]/', '', (string) $discordid_oculusorbus) : '';
}
