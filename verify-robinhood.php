<?php
/**
 * verify-robinhood.php — Robinhood Chain (EVM) ownership, for PERPs.
 *
 * A SIBLING OF verify-polygon.php, NOT A COPY OF IT. Everything below that
 * file's node list is chain-agnostic -- the selectors, the ABI words,
 * Multicall3, the owner map, the two-phase read-then-write -- because EVM
 * is EVM. The only Polygon-specific facts were which nodes to ask and
 * which chain id proves you reached the right one, and both are arguments
 * now. This file supplies Robinhood's and nothing else.
 *
 * PROVED BEFORE IT WAS WRITTEN, against the live chain and the real
 * contract rather than from documentation:
 *
 *   eth_chainId                     0x1237 = 4663
 *   Multicall3 at 0xcA11...CA11     deployed, 3808 bytes
 *   PERPs test mint 0xe1045a0f...   supportsInterface(0x80ac58cd) = 1
 *                                   supportsInterface(0xd9b67a26) = 0
 *                                   totalSupply() = 200
 *   poly_owner_map() against it     200/200 tokens, 189 unique owners,
 *                                   439ms, zero failed chunks
 *
 * 189 is the number OpenSea reports for that collection, which is what
 * makes it a check rather than a well-formed guess. The team confirmed the
 * real mint is set up the same way; the only thing that was not knowable
 * in advance is the contract address, which goes in `collections` on the
 * day.
 *
 * AN EVM ADDRESS IS AN EVM ADDRESS. A wallet linked for Polygon is the
 * same keypair that will hold PERPs, so this pass reads wallets from every
 * EVM chain and stamps the rows it writes with ROBINHOOD_CHAIN_ID -- see
 * getAllAddresses()'s note on taking a list. Nobody reconnects a wallet
 * they have already connected.
 *
 * WHAT IT NEVER DOES, inherited unchanged: sign, send a transaction, hold
 * a key, or spend gas. Every call is eth_call at `latest`.
 */

require_once __DIR__ . '/verify-polygon.php';

if (!defined('ROBINHOOD_CHAIN_ID')) define('ROBINHOOD_CHAIN_ID', 5);

/* The chain's own id, as answered by eth_chainId. Not our blockchains.id,
   which is ROBINHOOD_CHAIN_ID above; confusing the two writes Robinhood
   holdings as Polygon ones and Polygon's nightly clear then zeroes them. */
if (!defined('ROBINHOOD_EVM_CHAIN')) define('ROBINHOOD_EVM_CHAIN', 4663);

/**
 * The nodes, best-first. blockchains.api_base goes in front of these at
 * the call site, for the reason that column exists: a node going bad is a
 * config change, not a deploy.
 *
 * ONE PUBLIC NODE TODAY. Robinhood documents rpc.mainnet.chain.robinhood.com
 * for wallet connectivity and getting started rather than production
 * traffic, and points heavy users at dedicated providers. That is fine for
 * what this does -- 6,000 tokens is 24 Multicall3 calls once a night -- but
 * it is the single point of failure on this chain, and the fix when it
 * becomes one is a provider URL in api_base, not a deploy.
 */
function rh_nodes() {
	return array(
		'https://rpc.mainnet.chain.robinhood.com',
	);
}

/** The same shape poly_check_schema() has, asked of this chain's id. */
function rh_check_schema($conn) {
	return poly_check_schema($conn);
}

/**
 * Every EVM chain whose wallets can hold a token on any other.
 *
 * One list, used by both the user path and the nightly pass, so the two
 * cannot disagree about whose wallets count.
 */
function rh_evm_chains() {
	/* The list lives in verify-polygon.php, which this file already
	   requires -- two copies of it would eventually disagree about whose
	   wallets count, and the symptom is a holder who reads as empty on
	   exactly one chain. */
	return function_exists('evm_chains') ? evm_chains() : array(ROBINHOOD_CHAIN_ID);
}

/** The options every Robinhood pass shares. */
function rh_opts($conn, $budget, $clear = null) {
	$o = array(
		'api_base'   => function_exists('getChainSetting')
		              ? getChainSetting($conn, ROBINHOOD_CHAIN_ID, 'api_base', '') : '',
		'gateway'    => function_exists('getChainSetting')
		              ? getChainSetting($conn, ROBINHOOD_CHAIN_ID, 'ipfs_gateway', '') : '',
		'deadline'   => time() + (int)$budget,
		'evm_chain'  => ROBINHOOD_EVM_CHAIN,
		'chain_id'   => ROBINHOOD_CHAIN_ID,
		'chain_name' => 'Robinhood Chain',
		'nodes'      => rh_nodes(),
	);
	if ($clear !== null) $o['clear'] = $clear;
	return $o;
}

/**
 * One player, at wallet-connect time.
 *
 * Mirrors poly_verify_user() -- same budget, same refusal when the chain
 * is not switched on yet, same silence about anything that is not this
 * player's problem.
 */
function rh_verify_user($conn, $user_id, $budget = 45) {
	try {
		$user_id = (int)$user_id;
		if ($user_id <= 0) return array('ok' => false, 'staked' => 0, 'message' => '');

		$schema = rh_check_schema($conn);
		if ($schema !== '') {
			error_log($schema);
			return array('ok' => false, 'staked' => 0,
				'message' => 'Wallet linked. Staking is not switched on for this '
				           . 'chain yet - nothing to do on your end.');
		}

		$collections = getCollectionIDs($conn, ROBINHOOD_CHAIN_ID);
		if (!$collections)
			return array('ok' => true, 'staked' => 0,
				'message' => 'Wallet linked. No Robinhood Chain collections are '
				           . 'registered yet.');

		/* THIS PLAYER'S EVM WALLETS, on any EVM chain -- the same address
		   links once and counts everywhere it can hold something. */
		$mine = array();
		$ids  = implode(',', array_map('intval', rh_evm_chains()));
		$r = @$conn->query("SELECT DISTINCT stake_address FROM wallets
		                     WHERE user_id = " . $user_id . " AND blockchain_id IN ($ids)");
		while ($r && $row = $r->fetch_assoc()) $mine[] = $row['stake_address'];
		if (!$mine) return array('ok' => true, 'staked' => 0, 'message' => '');

		$res = verifyNFTsPolygon($conn, $mine, $collections,
			getNFTAssetIDs($conn, ROBINHOOD_CHAIN_ID), array(),
			rh_opts($conn, $budget, function () use ($conn, $user_id) {
				/* OWNERSHIP IS IN FLIGHT. removeUser() opens the window
				   itself -- see lib/verify-window.php -- so a page load
				   mid-verify cannot read this player as holding nothing
				   and strip their Discord roles. */
				removeUser($conn, $user_id, ROBINHOOD_CHAIN_ID);
			}) + array('only' => $mine));

		skl_verify_window_close();

		if (!$res['ok'])
			return array('ok' => false, 'staked' => 0,
				'message' => 'Wallet linked. Robinhood Chain did not answer just now - '
				           . 'your NFTs will be picked up tonight.');

		return array('ok' => true, 'staked' => (int)$res['wrote'], 'message' => '');
	} catch (Throwable $e) {
		error_log('rh_verify_user: ' . $e->getMessage());
		return array('ok' => false, 'staked' => 0, 'message' => '');
	}
}

/**
 * The Robinhood phase, as the nightly job runs it.
 *
 * NEVER THROWS, for the reason poly_nightly() gives: this runs inside the
 * job that pays everybody, so a Robinhood problem must cost Robinhood
 * holders a night and cost nobody else anything.
 */
function rh_nightly($conn, $budget = 600) {
	try {
		if (!function_exists('getCollectionIDs') || !function_exists('getAllAddresses'))
			return 'robinhood: skipped (platform functions unavailable)';

		$schema = rh_check_schema($conn);
		if ($schema !== '') return 'robinhood: ' . $schema;

		$collections = getCollectionIDs($conn, ROBINHOOD_CHAIN_ID);
		$addresses   = getAllAddresses($conn, rh_evm_chains());
		if (!$collections || !$addresses)
			return sprintf('robinhood: nothing to do (%d addresses, %d collections)',
				count($addresses), count($collections));

		$res = verifyNFTsPolygon($conn, $addresses, $collections,
			getNFTAssetIDs($conn, ROBINHOOD_CHAIN_ID), array(),
			rh_opts($conn, $budget, function () use ($conn) {
				require_once __DIR__ . '/lib/verify-window.php';
				skl_verify_window_open();
				/* THIS CHAIN'S ROWS ONLY. Unscoped, a Robinhood pass would
				   zero every Polygon row and nothing would restore them
				   until the Polygon pass ran -- the hazard multichain.md
				   §5a is about, and the reason removeUsers() takes a chain
				   at all. */
				removeUsers($conn, ROBINHOOD_CHAIN_ID);
			}));

		/* Closed on the failure path too, or a chain that could not reach
		   its node would leave Discord roles frozen until the marker
		   expired. */
		skl_verify_window_close();

		if (!$res['ok']) {
			$msg = 'robinhood: SKIPPED WRITE - could not read ' . implode(', ', $res['failed'])
			     . '. Yesterday\'s rows stand.';
			error_log($msg);
			return $msg;
		}
		return sprintf('robinhood: %d tokens mapped, %d NFTs staked across %d collections',
			$res['read'], $res['wrote'], count($collections));
	} catch (Throwable $e) {
		error_log('rh_nightly: ' . $e->getMessage());
		return 'robinhood: failed (' . $e->getMessage() . ')';
	}
}
