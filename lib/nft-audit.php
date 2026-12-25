<?php
/**
 * lib/nft-audit.php -- why does the chain say one number and we say another?
 *
 * REPORTED: "pigman has 38 nfts and it's showing 26. I did the verify
 * player thing on admin and it's saying nothing is different according
 * to the chain... I even logged in as him thru admin and refreshed his
 * wallet, still 26."
 *
 * ---------------------------------------------------------------------
 * WHY THE VERIFIER CANNOT ANSWER THIS.
 * ---------------------------------------------------------------------
 * verifyNFTs() is handed two filters before it starts: getPolicies(),
 * and getNFTAssetIDs(). An asset whose policy is not in `collections`
 * is never looked at, and the count it reports is its OWN before and
 * after -- so when it says "nothing is different" that is perfectly
 * true and perfectly useless: it is comparing what it counted with what
 * it counted, and the missing twelve were never in either number.
 *
 * This asks the chain the question WITHOUT those filters: everything in
 * the wallet, then one line per asset saying exactly where it falls out.
 *
 * ---------------------------------------------------------------------
 * IT WRITES NOTHING. No verification, no ownership change, no catalogue
 * row. It is a question, asked out loud.
 * ---------------------------------------------------------------------
 */

require_once __DIR__ . '/koios.php';

/* Where an on-chain asset ends up, worst first. */
define('NA_UNTRACKED',  'policy not in collections');
define('NA_MISSING',    'no row in the nfts catalogue');
define('NA_OTHER_OWNER','catalogue row belongs to somebody else');
define('NA_OK',         'counted');

/**
 * Every asset in a set of stake addresses, unfiltered.
 *
 * THE SAME CALL verifyNFTs() MAKES, deliberately -- same endpoint, same
 * headers, same body -- so this cannot disagree with it about what is in
 * the wallet. The one difference is that nothing is dropped for having
 * the wrong policy, which is the entire point.
 *
 * Returns array('assets' => array(policy => array(asset_name, ...)),
 *               'error' => string).
 */
function na_chain_assets($addresses) {
	$out = array('assets' => array(), 'error' => '', 'utxos' => 0);
	foreach ((array) $addresses as $address) {
		if (!is_string($address) || $address === '') continue;
		$ch = curl_init('https://api.koios.rest/api/v1/account_utxos'
		              . '?select=asset_list&asset_list=not.is.null');
		curl_setopt($ch, CURLOPT_HTTPHEADER, koios_headers());
		curl_setopt($ch, CURLOPT_POST, 1);
		curl_setopt($ch, CURLOPT_POSTFIELDS,
		            '{"_stake_addresses":["' . $address . '"],"_extended":true}');
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
		curl_setopt($ch, CURLOPT_HEADER, 0);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($ch, CURLOPT_TIMEOUT, 45);
		$raw  = curl_exec($ch);
		$code = ($raw === false) ? 0 : curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err  = ($raw === false) ? curl_error($ch) : '';
		curl_close($ch);

		$decoded = ($raw === false) ? null : json_decode($raw);
		if (!is_array($decoded)) {
			/*
			 * SAY SO RATHER THAN REPORTING AN EMPTY WALLET. A failed
			 * lookup that renders as "0 on chain" is the same lie the
			 * verifier told, one level down.
			 */
			$out['error'] = 'Koios did not answer for ' . substr($address, 0, 16) . '...'
			              . ' (HTTP ' . $code . ($err ? ', ' . $err : '') . ')';
			return $out;
		}
		foreach ($decoded as $utxo) {
			$out['utxos']++;
			if (!isset($utxo->asset_list) || !is_array($utxo->asset_list)) continue;
			foreach ($utxo->asset_list as $t) {
				if (!isset($t->policy_id)) continue;
				$p = (string) $t->policy_id;
				if (!isset($out['assets'][$p])) $out['assets'][$p] = array();
				$out['assets'][$p][] = isset($t->asset_name) ? (string) $t->asset_name : '';
			}
		}
	}
	return $out;
}

/**
 * Line up the chain against the catalogue.
 *
 * MATCHED ON policy + asset_name, NOT on the fingerprint, and that is
 * the one judgement call in here. The verifier matches on the
 * fingerprint, which it only learns by calling asset_info for every
 * asset in batches of 35 -- a second round of network calls that can
 * itself fail, which is exactly the sort of thing a diagnostic must not
 * depend on. `nfts.asset_name` and `nfts.collection_id` are already in
 * the database, so the join is free and offline.
 *
 * Returns one row per policy.
 */
function na_audit($conn, $user_id, $addresses, $chain = null) {
	$user_id = (int) $user_id;
	/*
	 * THE FETCH IS A SEAM. Handing in a prepared chain is how the
	 * harness drives every verdict without a network, and the comparison
	 * -- which is where all the judgement lives -- is then the same code
	 * the page runs rather than a re-implementation of it.
	 */
	if ($chain === null) $chain = na_chain_assets($addresses);
	$rep = array('error' => $chain['error'], 'rows' => array(),
	             'on_chain' => 0, 'counted' => 0, 'missing' => 0);
	if ($chain['error']) return $rep;

	/* policy => collection id, for everything the platform tracks. */
	$tracked = array();
	$r = $conn->query("SELECT id, policy, name FROM collections");
	if ($r) while ($c = $r->fetch_assoc()) {
		$tracked[(string) $c['policy']] = array('id' => (int) $c['id'],
		                                        'name' => (string) $c['name']);
	}

	foreach ($chain['assets'] as $policy => $names) {
		$rep['on_chain'] += count($names);
		$row = array('policy' => $policy, 'on_chain' => count($names),
		             'collection' => '', 'tracked' => false,
		             'mine' => 0, 'theirs' => 0, 'absent' => 0,
		             'examples' => array());
		if (!isset($tracked[$policy])) {
			$row['verdict'] = NA_UNTRACKED;
			$row['absent']  = count($names);
			$row['examples'] = array_slice($names, 0, 4);
			$rep['missing'] += count($names);
			$rep['rows'][] = $row;
			continue;
		}
		$row['tracked']    = true;
		$row['collection'] = $tracked[$policy]['name'];
		$cid = $tracked[$policy]['id'];

		foreach ($names as $hexName) {
			/*
			 * asset_name arrives hex-encoded from Koios. The catalogue
			 * stores the readable name, so try both -- a collection
			 * seeded either way still lines up.
			 */
			$plain = @hex2bin($hexName);
			$cands = array($hexName);
			if (is_string($plain) && $plain !== '') $cands[] = $plain;
			$owner = null;
			foreach ($cands as $cand) {
				$esc = $conn->real_escape_string($cand);
				$q = $conn->query("SELECT user_id FROM nfts
				                   WHERE collection_id = $cid AND asset_name = '$esc'
				                   LIMIT 1");
				if ($q && $q->num_rows > 0) { $owner = (int) $q->fetch_assoc()['user_id']; break; }
			}
			if ($owner === null) {
				$row['absent']++;
				if (count($row['examples']) < 4) $row['examples'][] = $hexName;
			} else if ($owner === $user_id) {
				$row['mine']++;
			} else {
				$row['theirs']++;
				if (count($row['examples']) < 4) $row['examples'][] = $hexName;
			}
		}
		$rep['counted'] += $row['mine'];
		$rep['missing'] += $row['absent'] + $row['theirs'];
		$row['verdict'] = $row['absent'] > 0 ? NA_MISSING
		                : ($row['theirs'] > 0 ? NA_OTHER_OWNER : NA_OK);
		$rep['rows'][] = $row;
	}
	/* Worst first: a policy nobody tracks is the biggest single answer. */
	usort($rep['rows'], function ($a, $b) {
		return ($b['absent'] + $b['theirs']) - ($a['absent'] + $a['theirs']);
	});
	return $rep;
}

/* ---------------------------------------------------------------------
 * THE EVM HALF.
 * ---------------------------------------------------------------------
 * REPORTED, after the Cardano half had already cleared him: "He loaded
 * in 26 nfts. He now has 38. We need to retrieve his new nfts. That goes
 * for every player that buys more nfts and refreshes their wallet on any
 * chain."
 *
 * The Cardano audit above asks Koios what a stake address holds. There
 * is no such question on an EVM chain: an ERC-721 contract cannot list
 * what an address owns unless it implements Enumerable, and PERPs does
 * not -- tokenOfOwnerByIndex reverts. The only way to know is to read
 * ownerOf for every token and keep the ones that match, which is exactly
 * what the verifier does.
 *
 * So this does not re-ask the chain a different way. It runs the SAME
 * read the verifier runs and prints every intermediate between the chain
 * and the row: which wallets were found and under which chain id, which
 * contracts were asked, what the owner map came back with, how many of
 * those owners matched, and what the catalogue says afterwards. A pass
 * that reports "nothing changed" while the chain says 38 is lying at
 * exactly one of those joins, and this is the list of joins.
 *
 * IT WRITES NOTHING, like the half above.
 * --------------------------------------------------------------------- */

/**
 * A player's EVM wallets AS STORED, with the chain each is filed under.
 *
 * NOT FILTERED BY CHAIN, deliberately. One keypair holds on every EVM
 * chain, so a wallet linked while connecting for Polygon is the wallet
 * that holds PERPs on Robinhood -- and the first version of this whole
 * investigation went wrong because a row filed under one id was invisible
 * to a pass looking for the other. Showing the id it is filed under is
 * the point.
 */
function na_evm_wallets($conn, $user_id) {
	$out = array();
	if (!is_object($conn)) return $out;
	$user_id = (int) $user_id;
	$ids = function_exists('evm_chains') ? evm_chains() : array(4, 5);
	$in  = implode(',', array_map('intval', $ids));
	$r = @$conn->query("SELECT stake_address, blockchain_id FROM wallets
	                     WHERE user_id = $user_id AND blockchain_id IN ($in)");
	while ($r && $row = $r->fetch_assoc()) {
		$out[] = array('address' => (string) $row['stake_address'],
		               'chain'   => (int) $row['blockchain_id']);
	}
	return $out;
}

/**
 * Run the verifier's own read and report every join it passes through.
 *
 * $map_fn is the seam: handed one, this never touches the network, which
 * is how the harness drives a chain that answers 38 and a catalogue that
 * records none of them.
 */
function na_evm_audit($conn, $user_id, $chain, $opt, $map_fn = 'poly_owner_map') {
	$user_id = (int) $user_id;
	$chain   = (int) $chain;
	$rep = array('error' => '', 'wallets' => array(), 'mine' => array(),
	             'collections' => array(), 'node' => '', 'rows' => array(),
	             'on_chain' => 0, 'in_catalogue' => 0, 'unowned' => 0,
	             'owned_by_others' => 0, 'absent' => 0, 'others' => array());

	$rep['wallets'] = na_evm_wallets($conn, $user_id);
	foreach ($rep['wallets'] as $w) {
		$n = poly_norm_address($w['address']);
		if ($n !== '') $rep['mine'][$n] = 1;
	}
	if (!$rep['mine']) {
		$rep['error'] = 'No EVM wallet is linked to this player at all.';
		return $rep;
	}

	$rep['collections'] = function_exists('getCollectionIDs')
	                    ? getCollectionIDs($conn, $chain) : array();
	if (!$rep['collections']) {
		$rep['error'] = 'No collections are registered on this chain, so the verifier '
		              . 'returns before it reads anything.';
		return $rep;
	}

	$fetch = isset($opt['fetch']) ? $opt['fetch'] : 'poly_http';
	$rep['node'] = isset($opt['node']) ? $opt['node']
	             : poly_pick_node(isset($opt['api_base']) ? $opt['api_base'] : '',
	                              $fetch, (int) $opt['evm_chain'],
	                              isset($opt['nodes']) ? $opt['nodes'] : null);
	if ($rep['node'] === '') {
		$rep['error'] = 'No node answered on chain ' . (int) $opt['evm_chain']
		              . '. The verifier stops here and changes nothing.';
		return $rep;
	}

	foreach ($rep['collections'] as $contract => $collection_id) {
		$row = array('contract' => (string) $contract, 'collection_id' => (int) $collection_id,
		             'ok' => false, 'supply' => 0, 'owners' => 0, 'failed' => array(),
		             'mine' => 0, 'tokens' => array());
		$map = call_user_func($map_fn, $rep['node'], $contract, $fetch,
		                      isset($opt['deadline']) ? $opt['deadline'] : 0);
		$row['ok']     = !empty($map['ok']);
		$row['supply'] = (int) $map['supply'];
		$row['owners'] = count($map['owners']);
		$row['failed'] = $map['failed'];
		foreach ($map['owners'] as $tid => $own) {
			if (!isset($rep['mine'][$own])) continue;
			$row['mine']++;
			$row['tokens'][] = (int) $tid;
		}
		$rep['on_chain'] += $row['mine'];

		/*
		 * AND WHAT THE CATALOGUE SAYS ABOUT EACH OF THOSE TOKENS. This is
		 * the join the verifier's own report cannot show: it counts its
		 * before against its after, so a token that is on the chain, in
		 * the catalogue, and owned by nobody reads as "nothing changed".
		 */
		foreach ($row['tokens'] as $tid) {
			$aid = poly_asset_id(poly_norm_address($contract), $tid);
			$esc = $conn->real_escape_string($aid);
			$q = @$conn->query("SELECT user_id FROM nfts WHERE asset_id = '$esc' LIMIT 1");
			if (!$q || $q->num_rows === 0) { $rep['absent']++; continue; }
			$rep['in_catalogue']++;
			$own = (int) $q->fetch_assoc()['user_id'];
			if ($own === 0) { $rep['unowned']++; continue; }
			if ($own === $user_id) continue;
			/*
			 * NAME THE OTHER ACCOUNT. "Owned by somebody else" is where
			 * this landed for the reported player -- all 38 of them -- and
			 * a count alone cannot tell apart the two causes: a previous
			 * owner whose rows were never reassigned, or a second platform
			 * account with the SAME EVM address linked, which is the one
			 * that keeps coming back every night.
			 */
			$rep['owned_by_others']++;
			if (!isset($rep['others'][$own])) {
				$u = @$conn->query("SELECT username FROM users WHERE id = $own LIMIT 1");
				$nm = ($u && $u->num_rows) ? (string) $u->fetch_assoc()['username'] : '';
				$w = @$conn->query("SELECT stake_address, blockchain_id FROM wallets
				                     WHERE user_id = $own");
				$addrs = array();
				while ($w && $wr = $w->fetch_assoc()) {
					$addrs[] = $wr['stake_address'] . ' (chain ' . (int) $wr['blockchain_id'] . ')';
				}
				$rep['others'][$own] = array('username' => $nm, 'count' => 0,
				                             'wallets' => $addrs);
			}
			$rep['others'][$own]['count']++;
		}
		$rep['rows'][] = $row;
	}
	return $rep;
}
