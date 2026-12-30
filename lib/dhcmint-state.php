<?php
/*
 * lib/dhcmint-state.php -- what a page that is NOT a mint page may ask about
 * minting.
 *
 * WHY THIS IS A SEPARATE FILE. lib/dhcmint-lib.php pulls in anvil-lib,
 * cardano-lib, cardano-tx-lib and ipfs-lib -- a transaction builder, a bech32
 * implementation and an IPFS client. The Collection wants to draw a badge and
 * a button. Loading four libraries on every gallery page view to answer "is
 * this one on chain" is a cost paid by thousands of page loads for the
 * benefit of none of them.
 *
 * SO THE READERS LIVE HERE AND THE BUILDER REQUIRES THEM, rather than the
 * other way round or -- the real trap -- the gallery growing its own little
 * query against dhc_mints. Three pages each deciding for themselves what
 * "minted" means is how a badge ends up appearing over a transaction that was
 * submitted and never landed.
 *
 * NOTHING HERE WRITES, BUILDS OR SIGNS. It reads two tables.
 */

if (!function_exists('dhcmint_setting')) {

/** One row of dhc_mint_settings, '' if absent. */
function dhcmint_setting($conn, $k) {
	$r = @$conn->query(sprintf("SELECT v FROM dhc_mint_settings WHERE k='%s'",
		$conn->real_escape_string($k)));
	$row = $r ? $r->fetch_assoc() : null;
	return $row ? (string) $row['v'] : '';
}

function dhcmint_set_setting($conn, $k, $v) {
	return (bool) @$conn->query(sprintf(
		"INSERT INTO dhc_mint_settings (k,v) VALUES ('%s','%s')
		 ON DUPLICATE KEY UPDATE v = VALUES(v)",
		$conn->real_escape_string($k), $conn->real_escape_string($v)));
}

/**
 * Is minting open on this network?
 *
 * DEFAULT CLOSED. An absent setting reads as no, so a fresh database, a
 * dropped row or a typo in the key leaves the mint shut rather than open --
 * the failure that costs nothing instead of the one that mints.
 */
function dhcmint_is_open($conn, $network) {
	/*
	 * THE NETWORK NAME IS CHECKED HERE, not by anvil_network_guard() -- this
	 * file deliberately has no dependencies, and the guard lives in anvil-lib.
	 * It is checked at all because "open_mainet" would otherwise read as a
	 * closed mint forever, which looks exactly like a working closed mint and
	 * would be found by somebody wondering why the button never appeared.
	 */
	if ($network !== 'mainnet' && $network !== 'preprod') {
		error_log("dhcmint_is_open: unknown network '$network'");
		return false;
	}
	return dhcmint_setting($conn, "open_$network") === 'yes';
}

/**
 * Where to look a transaction up. Cardanoscan, because it is the explorer
 * every Cardano holder already has open and it resolves CIP-68 pairs.
 *
 * THE NETWORK IS IN THE HOSTNAME, not a query parameter -- preprod.cardanoscan
 * and cardanoscan are separate sites, and a mainnet link to a preprod hash
 * renders a "not found" page, which reads as a failed mint.
 */
function dhcmint_explorer_tx($hash, $network = 'mainnet') {
	$hash = preg_replace('/[^0-9a-fA-F]/', '', (string) $hash);
	if ($hash === '') return '';
	return dhcmint_explorer_base($network) . $hash;
}

/**
 * The same URL without a hash, for a page that appends one in JavaScript.
 *
 * It exists because the first version of that page got the base by passing a
 * placeholder through dhcmint_explorer_tx() and stripping it back out -- and
 * the placeholder was not hex, so the hex filter above removed it and the
 * whole URL came back as an empty string. A function that needs a trick to
 * call is a function missing a second entry point.
 */
function dhcmint_explorer_base($network = 'mainnet') {
	$host = $network === 'mainnet' ? 'cardanoscan.io' : 'preprod.cardanoscan.io';
	return 'https://' . $host . '/transaction/';
}

/**
 * serial => array('tx','asset') for every CONFIRMED mint on one network.
 *
 * ONE QUERY FOR A WHOLE PAGE. The Collection draws sixty cards; asking per
 * card is sixty queries for a badge. Memoised per request because the gallery
 * builds its payload in a loop.
 *
 * CONFIRMED ONLY. A submitted transaction is one a node accepted, which is
 * not the same as one in a block -- and a badge reading "minted" over a
 * transaction that never landed is the single lie this file exists to stop.
 */
function dhcmint_minted_map($conn, $network = 'mainnet') {
	static $memo = array();
	if (isset($memo[$network])) return $memo[$network];

	$map = array();
	$r = @$conn->query(sprintf(
		"SELECT f.serial, m.tx_hash, m.asset_name
		   FROM dhc_mints m
		   INNER JOIN dhc_fighters f ON f.id = m.fighter_id
		  WHERE m.network = '%s' AND m.state = 'confirmed' AND m.tx_hash <> ''",
		$conn->real_escape_string($network)));
	if ($r) while ($x = $r->fetch_assoc()) {
		$map[(int) $x['serial']] = array('tx' => (string) $x['tx_hash'],
		                                 'asset' => (string) $x['asset_name']);
	}

	return $memo[$network] = $map;
}

/**
 * The mint facts for one Fighter, for a card payload: array('tx','asset','open').
 *
 * FACTS, NOT A DECISION. It deliberately does not say whether to draw a
 * button, because the two pages that feed the Fighter panel disagree about
 * what they know: the Collection has the session, ajax/dhc-fighter.php does
 * not. The panel already works out who is looking from ME and ownerId, so
 * ownership is decided in exactly one place and this stays answerable from
 * both.
 *
 * `tx` IS MAINNET ONLY. A preprod token is worth nothing and is minted under
 * a different policy; putting "on chain" on a public card for one would be
 * telling every visitor something untrue about the collection. `open` is
 * whichever network a player could actually mint on today, which during the
 * community test is preprod -- so the badge stays honest while the button
 * still goes somewhere useful.
 */
function dhcmint_card_mint($conn, $serial) {
	$s    = (int) $serial;
	$live = dhcmint_minted_map($conn, 'mainnet');
	$open = dhcmint_is_open($conn, 'mainnet') ? 'mainnet'
	      : (dhcmint_is_open($conn, 'preprod') ? 'preprod' : '');

	/*
	 * `test` IS SEPARATE FROM `tx` AND IS FOR THE OWNER'S EYES.
	 *
	 * Pinning the badge to mainnet keeps public cards honest, but it left the
	 * owner of a Fighter they had just test-minted still being offered "Test
	 * mint" -- an invitation to do a thing the gate then refuses. The panel
	 * shows this one only to the person who owns it, so a visitor never sees
	 * a free token described as being on chain, and the owner is never asked
	 * to mint what they have already minted.
	 *
	 * Only looked up while preprod is the open network. Once mainnet opens,
	 * the test tokens are history nobody needs on a card.
	 */
	$test = '';
	if ($open === 'preprod') {
		$pre = dhcmint_minted_map($conn, 'preprod');
		if (isset($pre[$s])) $test = dhcmint_explorer_tx($pre[$s]['tx'], 'preprod');
	}

	return array(
		'tx'    => isset($live[$s]) ? dhcmint_explorer_tx($live[$s]['tx'], 'mainnet') : '',
		'asset' => isset($live[$s]) ? $live[$s]['asset'] : '',
		'test'  => $test,
		'open'  => $open,
	);
}

/* ------------------------------------------------------------------ *
 * WHAT A MINT COSTS THIS PERSON
 *
 * Moved here from dhcmint-lib.php so a page that is not a mint page can ask.
 * The price poll shows somebody their own discount as they drag the slider --
 * an Inner Circle holder with Diamond Skulls answers differently when they
 * can see they are paying 25% less -- and loading a transaction builder onto
 * every DHC page to work out a percentage is the trade this file exists to
 * refuse.
 *
 * None of it needed the heavy half: a session role, one count query, and a
 * setting this file already reads.
 * ------------------------------------------------------------------ */

function dhcmint_artist_share($conn, $network) {
	$v = dhcmint_setting($conn, 'artist_share_' . $network);
	return $v === '' ? 75 : max(0, min(100, (int) $v));
}

/*
 * The Discord roles that grant a tier. THESE ARE DUPLICATED FROM
 * skulliance.php, which resolves them into $member / $elite / $innercircle
 * for every page -- and the harness asserts the three ids here are the same
 * three ids there, because two copies of a magic number that nothing
 * compares is how a tier quietly stops applying.
 *
 * Read from the session rather than from those globals so this works in an
 * ajax endpoint regardless of include order.
 */
function dhcmint_tier_roles() {
	return array(
		'innercircle' => '949930529841635348',
		'elite'       => '949930360681140274',
		'member'      => '949930195584954378',
	);
}

function dhcmint_tier() {
	$roles = (array) ($_SESSION['userData']['roles'] ?? array());
	if (!$roles) return '';
	/* Ordered best first, and only the best one counts -- somebody in the
	   inner circle is also a member, and adding both would pay them twice
	   for one thing. */
	foreach (dhcmint_tier_roles() as $name => $id) {
		if (in_array($id, $roles, true) || in_array($id, array_map('strval', $roles), true)) return $name;
	}
	return '';
}

function dhcmint_tier_discount($tier) {
	/*
	 * 5 / 10 / 15, AND THE REASON IS THE HEADROOM.
	 *
	 * Inner Circle sat at 20, and with the cap at 25 -- which is the
	 * treasury's whole share, not a number anybody picked -- that left the
	 * Diamond Skulls five points to share between them. Every skull HAD to
	 * be worth a token 1%, which made the thing people actually collect the
	 * least valuable axis on the ladder.
	 *
	 * At 15 there are ten points of headroom, and at 5% a skull is worth a
	 * membership tier on its own -- the right order, since a role is granted
	 * and a skull was bought. Inner Circle plus two skulls lands exactly on
	 * the cap, and five skulls reach it with no tier at all.
	 */
	$v = array('member' => 5, 'elite' => 10, 'innercircle' => 15);
	return isset($v[$tier]) ? $v[$tier] : 0;
}

/*
 * What Diamond Skulls are worth: 5% for the first, 1% for each one after.
 *
 * THE TAPER IS BECAUSE INNER CIRCLE ALREADY REQUIRES ONE. A flat 5% each
 * would put every Inner Circle member on the 25% ceiling at two skulls, and a
 * ladder everyone is already standing on top of is not a ladder. Tapered, an
 * Inner Circle member starts at 20% and reaches the cap at six -- so there is
 * still a reason to hold a third, a fourth and a fifth.
 */
function dhcmint_skull_discount($n) {
	/*
	 * FIVE PER SKULL, FLAT.
	 *
	 * Three versions got here. 5 for the first and 1 after made the first
	 * skull worth five times the second. A flat 1% was honest and worth so
	 * little against a 20% tier that collecting them barely registered. 2%
	 * was better and still made a skull the junior partner to a Discord role.
	 *
	 * At 5% a Diamond Skull is worth a membership tier on its own, which is
	 * the right order: a role is granted, a skull was bought. Five of them
	 * reach the cap with no tier at all, and most of the people who hold four
	 * or five are the ones who have been here since the beginning -- which is
	 * who this is meant to reach.
	 *
	 * AND 5% IS CALIBRATED ON WHAT THE ORIGINAL MINT ALLOWED: two skulls per
	 * person. Everybody started with the same two, and some sold one. Two
	 * held is 10%, which is Elite without the role -- so the reward lands
	 * exactly on the decision not to sell, which is the behaviour worth
	 * paying for. A number chosen without knowing that would have been
	 * arbitrary at precisely the point it matters most.
	 *
	 * Flat rather than tapering: every skull counts the same, and the cap is
	 * what stops the top end running away.
	 */
	$n = (int) $n;
	return $n > 0 ? $n * 5 : 0;
}

/**
 * How many of the ORIGINAL Digital Hell Citizens 2 collection they hold.
 *
 * They paid for the collection this one grows out of, before any of it
 * existed to be judged on. Recognising that is the cheapest goodwill on the
 * table, and it costs the artist nothing -- like every discount here, it
 * comes out of the treasury's share.
 *
 * Counted off the nfts table by policy, which is how every other holding on
 * the platform is counted, rather than by a collection row that somebody
 * could rename.
 */
function dhcmint_dhc2_count($conn, $userId) {
	if ((int) $userId <= 0 || !defined('DHCF_POLICY')) return 0;
	/*
	 * THE POLICY IS ON collections, NOT ON nfts.
	 *
	 * The first version of this read nfts.policy_id, which does not exist --
	 * and with the error suppressed it would have returned 0 for ever, so
	 * every original holder would have quietly got no discount and nobody
	 * would ever have seen an error about it. Joined the way the rest of the
	 * platform counts a holding.
	 */
	$r = @$conn->query(sprintf(
		"SELECT COUNT(*) n FROM nfts n
		   INNER JOIN collections c ON c.id = n.collection_id
		  WHERE n.user_id = %d AND c.policy = '%s'",
		(int) $userId, $conn->real_escape_string(DHCF_POLICY)));
	if (!$r || !$r->num_rows) return 0;
	return (int) $r->fetch_assoc()['n'];
}

/**
 * What holding the original collection is worth.
 *
 * FLAT, not per piece. The Diamond Skulls already provide the axis that
 * rewards depth; this one is recognition of having been there, and somebody
 * with one original is as much an early supporter as somebody with nine.
 */
function dhcmint_dhc2_discount($n) {
	return ((int) $n) > 0 ? 5 : 0;
}

function dhcmint_diamond_count($conn, $userId) {
	/*
	 * COUNT(DISTINCT diamond_skull_id), NOT COUNT(*).
	 *
	 * diamond_skulls is a JOIN table: diamond_skull_id is the skull (itself
	 * an nfts.id) and nft_id is an NFT delegated to it. Counting rows counts
	 * DELEGATIONS -- which for the owner showed "653 Diamond Skulls 653%"
	 * against the twelve he actually holds. The 25% cap hid the damage from
	 * the arithmetic and not from the sentence.
	 *
	 * AND THE JOIN IS ON THE SKULL'S OWNER, not the delegated NFT's. Joining
	 * nfts to d.nft_id answers "how many skulls are MY NFTs attached to",
	 * which is a real question and the wrong one -- you can delegate to
	 * somebody else's skull, so it read 70 for the same twelve. The skull is
	 * itself an nfts row; its user_id is who holds it.
	 */
	$r = @$conn->query(sprintf(
		"SELECT COUNT(DISTINCT d.diamond_skull_id) n
		   FROM diamond_skulls d
		   INNER JOIN nfts s ON s.id = d.diamond_skull_id
		  WHERE s.user_id = %d", (int) $userId));
	if (!$r || !$r->num_rows) return 0;
	$row = $r->fetch_assoc();
	return (int) $row['n'];
}

/**
 * Everything this player is owed off the price, and why.
 *
 * Returns the parts as well as the total, because a discount nobody can see
 * the reasoning for reads as an arbitrary number -- and "5% for each of your
 * 2 Diamond Skulls" is the part that makes somebody want a third.
 */
function dhcmint_discount($conn, $userId, $network) {
	$parts = array();

	$tier = dhcmint_tier();
	$tp   = dhcmint_tier_discount($tier);
	if ($tp > 0) {
		$parts[] = array('label' => ucwords(preg_replace('/([a-z])([A-Z])/', '$1 $2',
		                      $tier === 'innercircle' ? 'Inner Circle' : $tier)),
		                 'percent' => $tp);
	}

	$skulls = dhcmint_diamond_count($conn, $userId);
	if ($skulls > 0) {
		$parts[] = array('label' => $skulls . ' Diamond Skull' . ($skulls === 1 ? '' : 's'),
		                 'percent' => dhcmint_skull_discount($skulls));
	}

	/* The original collection. Added 2026-12-31: they backed the thing this
	   one grows out of, before there was anything to judge it on. */
	$dhc2 = dhcmint_dhc2_count($conn, $userId);
	if ($dhc2 > 0) {
		$parts[] = array('label' => 'Original DHC2 holder',
		                 'percent' => dhcmint_dhc2_discount($dhc2));
	}

	$raw = 0;
	foreach ($parts as $p) $raw += $p['percent'];

	/*
	 * FLOORED AT THE TREASURY'S SHARE, which is what makes the artist's
	 * number a guarantee rather than an estimate. 100 - artist share is the
	 * treasury's, so the cap follows the split instead of being a constant
	 * somebody has to remember to change alongside it.
	 */
	$cap     = 100 - dhcmint_artist_share($conn, $network);
	$applied = min($raw, $cap);

	return array('percent' => $applied, 'raw' => $raw, 'cap' => $cap,
	             'capped' => $raw > $cap, 'parts' => $parts, 'skulls' => $skulls, 'tier' => $tier);
}

}
