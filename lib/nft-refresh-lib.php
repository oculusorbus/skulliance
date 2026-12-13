<?php
/**
 * lib/nft-refresh-lib.php -- re-read an NFT's metadata and rewrite what we
 * stored from it.
 *
 * WHY THIS HAS TO EXIST. processNFT() writes nfts.name and nfts.ipfs exactly
 * once, at createNFT(), and nothing ever goes back for them except
 * updateNFTMetadata() -- which only triggers on a row whose image is EMPTY.
 * A row created while a collection is still PRE-REVEAL is not empty. It is
 * confidently wrong, and it stays wrong forever.
 *
 * PERPs is the case that prompted this and it is the clearest possible
 * example: on the day it sold out, all 6,000 tokens returned the SAME
 * tokenURI, whose document is
 *
 *     {"name":"PERPs","image":"ipfs://bafybeid6fr5zwgejxlu6llo3sa6n35ci3xthrdnst4bnktcatfhx2cfuzu"}
 *
 * -- one placeholder picture and a name with no token number in it. Verify
 * that collection before the reveal and every holder's NFT is called
 * "PERPs" and shows the same grey square, permanently. (poly_fallback_name()
 * does not rescue the name, because it only fires when the document gives
 * no name at all.)
 *
 * THERE IS NO IMAGE CACHE TO PURGE, and that is worth knowing before
 * anybody writes one: lib/my-nfts-lib.php keys both the saved original and
 * every thumbnail on md5(nfts.ipfs), so the moment that column changes the
 * old files are unreachable and the new CID has no cache entry. Fixing the
 * column fixes the pictures. The one case that would need a purge is a URI
 * whose BYTES change while the URI stays the same; nothing on the platform
 * does that today, and when something does, this is where to handle it.
 *
 * WHICH CHAINS. Only the ones whose metadata URI can actually change:
 *
 *   EVM (Polygon, Robinhood Chain)  tokenURI is whatever the contract says
 *                                   today, and a reveal is a setBaseURI
 *                                   call. This is the whole point.
 *   Solana                          the URI lives in the metadata account
 *                                   and the update authority can move it.
 *
 * Cardano CIP-25 is in the mint transaction and cannot change, and an XRPL
 * NFToken's URI is fixed at mint, so for those two there is nothing to
 * re-read -- a refresh would spend the gateways to write back what is
 * already there. CIP-68 is the exception to that and is not handled yet;
 * nft_refresh_supported() is where to say so when it is.
 */

require_once __DIR__ . '/nft-metadata-lib.php';

/* Per request, not per sweep. The documents are fetched over HTTP one per
   token once a collection is revealed, so 6,000 of them is not a web
   request -- the admin sweep is resumable and does this many at a time. */
if (!defined('NFT_REFRESH_BATCH')) define('NFT_REFRESH_BATCH', 120);
/* A single tile's button. One asset, so the ceiling is the gateway's. */
if (!defined('NFT_REFRESH_ONE_SECS')) define('NFT_REFRESH_ONE_SECS', 20);

/**
 * Can this chain's metadata move at all?
 *
 * Answering no is not a limitation here, it is the correct answer: see the
 * header. A caller that gets false should say "there is nothing to refresh"
 * rather than offer a button that spends gateway budget to rewrite the same
 * value.
 */
function nft_refresh_supported($blockchain_id) {
	$bid = (int)$blockchain_id;
	if (defined('POLYGON_CHAIN_ID')   && $bid === POLYGON_CHAIN_ID)   return true;
	if (defined('ROBINHOOD_CHAIN_ID') && $bid === ROBINHOOD_CHAIN_ID) return true;
	return false;
}

/** Every chain a refresh can be asked for, for a form to offer. */
function nft_refresh_chains() {
	$out = array();
	foreach (array('POLYGON_CHAIN_ID', 'ROBINHOOD_CHAIN_ID') as $c)
		if (defined($c)) $out[] = (int)constant($c);
	return $out;
}

/**
 * The EVM node for a chain, through the same picker the crawls use.
 *
 * NOT A SECOND LIST OF NODES. poly_pick_node() proves the node answers on
 * the chain id it is supposed to be, which is the check that stops a
 * Polygon node answering well-formed nonsense for a Robinhood contract.
 */
function nft_refresh_node($conn, $blockchain_id) {
	$bid = (int)$blockchain_id;
	require_once dirname(__DIR__) . '/verify-polygon.php';
	if (defined('ROBINHOOD_CHAIN_ID') && $bid === ROBINHOOD_CHAIN_ID) {
		require_once dirname(__DIR__) . '/verify-robinhood.php';
		return poly_pick_node(
			function_exists('getChainSetting') ? getChainSetting($conn, $bid, 'api_base', '') : '',
			'poly_http', ROBINHOOD_EVM_CHAIN, rh_nodes());
	}
	return poly_pick_node(
		function_exists('getChainSetting') ? getChainSetting($conn, $bid, 'api_base', '') : '',
		'poly_http', 137, poly_nodes());
}

/**
 * Re-read a set of tokens and rewrite name and ipfs where the document says
 * something different.
 *
 * $assets is asset_id => token_id, all on ONE contract. Returns counts and
 * the asset_ids that could not be read.
 *
 * NOTHING IS BLANKED. A document that will not resolve, or that comes back
 * with no name, leaves the row exactly as it was -- the old value is wrong
 * but a blank one is worse, and the gateways having a bad minute must not
 * cost a collection its names. This is the same rule verify-xrpl.php states
 * for ownership: a cleared-then-partially-rebuilt table is not a smaller
 * truth, it is a wrong one.
 */
function nft_refresh_evm($conn, $blockchain_id, $contract, $assets, $opt = array()) {
	$bid = (int)$blockchain_id;
	$out = array('ok' => false, 'read' => 0, 'changed' => 0, 'same' => 0,
	             'failed' => array(), 'node' => '');
	if (!$assets) { $out['ok'] = true; return $out; }

	/*
	 * HERE, NOT ONLY IN nft_refresh_node(). The reader was required lazily
	 * by the node picker, so a caller that supplied its own node -- which
	 * the harness does, and any future queue would -- skipped the require
	 * and fataled on poly_token_uris(). Not at the top of the file: the
	 * dossier endpoint includes this library to ask one boolean and should
	 * not drag the EVM reader in with it.
	 */
	require_once dirname(__DIR__) . '/verify-polygon.php';

	$node = isset($opt['node']) && $opt['node'] !== ''
		? $opt['node'] : nft_refresh_node($conn, $bid);
	if ($node === '') {
		$out['failed'] = array_keys($assets);
		return $out;
	}
	$out['node'] = $node;

	$fetch    = isset($opt['fetch']) ? $opt['fetch'] : 'poly_http';
	$deadline = isset($opt['deadline']) ? (int)$opt['deadline'] : time() + 120;
	$gateway  = isset($opt['gateway']) ? $opt['gateway']
		: (function_exists('getChainSetting') ? getChainSetting($conn, $bid, 'ipfs_gateway', '') : '');

	$uris = poly_token_uris($node, $contract, array_values($assets), $fetch, $deadline);
	/* Keyed by TOKEN ID here, unlike the crawl -- one contract at a time, so
	   two tokens cannot collide the way they can across contracts. */
	$want = array();
	foreach ($assets as $aid => $tid) if (isset($uris[$tid])) $want[$tid] = $uris[$tid];
	$metas = poly_resolve_many($want, $fetch,
		isset($opt['fetch_many']) ? $opt['fetch_many'] : null, $deadline, $gateway);

	foreach ($assets as $aid => $tid) {
		if (!isset($metas[$tid]) || (string)$metas[$tid]['name'] === '') {
			$out['failed'][] = $aid;
			continue;
		}
		$meta = $metas[$tid];
		$out['read']++;
		$col = nft_image_column($meta['image']);
		$was = nft_refresh_current($conn, $aid, $bid);
		if ($col !== '' && $col === $was['ipfs'] && (string)$meta['name'] === $was['name']) {
			$out['same']++;
		} else {
			/*
			 * COUNTED BY ROWS, NOT BY RETURN VALUE. mysqli::query() answers
			 * true for a successful UPDATE that matched NOTHING, so a
			 * counter built on it reports a repair that did not happen --
			 * which is precisely how updateNFTMetadata()'s hardcoded chain
			 * went unnoticed for a release: three crawls logged repairs
			 * they never made. affected_rows is 0 only when the WHERE
			 * missed, because an identical write is already handled above.
			 */
			$wrote = updateNFTMetadata($conn, $aid, $meta['name'], $meta['image'], $bid);
			$rows  = ($wrote && property_exists($conn, 'affected_rows'))
				? (int)$conn->affected_rows : ($wrote ? 1 : 0);
			if ($rows > 0) $out['changed']++;
			else $out['failed'][] = $aid;
		}
		/* The document itself, for traits and the dossier. Strictly
		   additive and never a reason to fail a refresh. */
		if (!empty($meta['doc']) && function_exists('nft_metadata_store'))
			nft_metadata_store($conn, $aid, $meta['doc']);
	}
	$out['ok'] = true;
	return $out;
}

/** What is stored for one asset right now, so a refresh can report what moved. */
function nft_refresh_current($conn, $asset_id, $blockchain_id) {
	$a = $conn->real_escape_string((string)$asset_id);
	$r = @$conn->query("SELECT name, ipfs FROM nfts
	                     WHERE asset_id = '$a' AND blockchain_id = " . (int)$blockchain_id
	                  . " LIMIT 1");
	if ($r instanceof mysqli_result && ($row = $r->fetch_assoc()))
		return array('name' => (string)$row['name'], 'ipfs' => (string)$row['ipfs']);
	return array('name' => '', 'ipfs' => '');
}

/**
 * One asset, by its row. The shape the My NFTs button needs.
 *
 * The chain and the contract come from the ROW, never from the request: a
 * posted contract is a posted contract, and this reads a chain and writes a
 * name by it.
 */
function nft_refresh_one($conn, $row, $opt = array()) {
	$bid = (int)$row['blockchain_id'];
	if (!nft_refresh_supported($bid))
		return array('ok' => false, 'why' => 'nothing-to-refresh');
	$aid = (string)$row['asset_id'];
	/* contract:tokenId, which poly_asset_id() built. */
	if (strpos($aid, ':') === false)
		return array('ok' => false, 'why' => 'bad-asset-id');
	list($contract, $tid) = explode(':', $aid, 2);
	$res = nft_refresh_evm($conn, $bid, $contract, array($aid => (int)$tid),
		array_merge(array('deadline' => time() + NFT_REFRESH_ONE_SECS), $opt));
	if (empty($res['ok']) || $res['failed'])
		return array('ok' => false, 'why' => 'unreadable', 'detail' => $res);
	return array('ok' => true, 'changed' => (int)$res['changed'], 'detail' => $res);
}
