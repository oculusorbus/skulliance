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

}
