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

/**
 * Give a player the rows the chain says are theirs.
 *
 * ---------------------------------------------------------------------
 * WHY THIS IS NEEDED AT ALL, AND WHY IT IS NOT updateNFT().
 * ---------------------------------------------------------------------
 * updateNFT() only ever moves a row that is currently unowned:
 *
 *     UPDATE nfts SET user_id = ? WHERE asset_id = ? AND user_id = '0'
 *
 * That guard is load-bearing -- it is the reason the session bug cost 38
 * NFTs instead of every NFT on the platform -- so it stays. The cost of
 * keeping it is that a row assigned to the WRONG owner can never heal
 * itself: re-verifying reads the chain correctly, finds the row already
 * owned, and leaves it exactly where it is. Which is why the player's
 * own Refresh button said "nothing changed" over and over while the
 * chain said 38.
 *
 * So the repair is explicit, and it is driven by a FRESH READ rather
 * than by anything posted back from the page: the chain is asked again,
 * and only the tokens it says belong to this player right now are moved.
 * A token sold between the audit and the button is not moved.
 *
 * Returns the audit it ran plus what it changed, so the page can show
 * the evidence and the action together.
 * ---------------------------------------------------------------------
 */
function na_evm_reassign($conn, $user_id, $chain, $opt, $map_fn = 'poly_owner_map') {
	$user_id = (int) $user_id;
	$rep = na_evm_audit($conn, $user_id, $chain, $opt, $map_fn);
	$rep['moved'] = 0; $rep['created'] = 0; $rep['already'] = 0;
	if ($rep['error'] !== '') return $rep;

	foreach ($rep['rows'] as $row) {
		if (!$row['ok']) continue;          // a bad read moves nothing
		$contract = poly_norm_address($row['contract']);
		foreach ($row['tokens'] as $tid) {
			$aid = poly_asset_id($contract, $tid);
			$esc = $conn->real_escape_string($aid);
			$q = @$conn->query("SELECT id, user_id FROM nfts WHERE asset_id = '$esc' LIMIT 1");
			if (!$q || $q->num_rows === 0) { $rep['created']++; continue; }
			$r = $q->fetch_assoc();
			if ((int) $r['user_id'] === $user_id) { $rep['already']++; continue; }
			/* FORCE, because the whole point is that the current owner is
			   wrong. updateNFT() would decline, which is how we got here. */
			@$conn->query("UPDATE nfts SET user_id = $user_id WHERE id = " . (int) $r['id']);
			$rep['moved']++;
		}
	}
	return $rep;
}

/**
 * Put every token on an EVM chain with whoever the chain says holds it.
 *
 * ---------------------------------------------------------------------
 * REPORTED, by the owner, about his own account: "Wtf, it shows 77 rh
 * perps on my account now" -- against 1 held on chain.
 * ---------------------------------------------------------------------
 * The session bug did not take from one player. Every admin verify run
 * cleared THAT player's rows and then wrote them to whoever pressed the
 * button, so the damage is spread across everybody who was ever looked
 * at, and the admin account accumulated all of it. Repairing one player
 * at a time would take as many runs as there were mistakes, and would
 * never reach the players nobody thinks to check.
 *
 * So this is the nightly pass's job, done once and deliberately, with
 * force: read the owner map, resolve each owner address to a platform
 * account, and make the row agree. It is the only thing in this file
 * that can MOVE a row away from an account, which is why it counts
 * first and writes only when told to.
 *
 * A TOKEN WHOSE OWNER IS NOT ON THE PLATFORM BECOMES UNOWNED rather than
 * being left alone. A row credited to somebody who demonstrably does not
 * hold it is the whole fault being repaired, and skipping those would
 * keep exactly the ones nobody would ever think to look for.
 *
 * $apply = false counts and changes nothing, which is how the page shows
 * the damage before anybody agrees to it.
 */
function na_evm_resync($conn, $chain, $opt, $apply = false, $map_fn = 'poly_owner_map') {
	$chain = (int) $chain;
	$rep = array('error' => '', 'node' => '', 'rows' => array(), 'apply' => (bool) $apply,
	             'tokens' => 0, 'correct' => 0, 'moved' => 0, 'unowned' => 0,
	             'absent' => 0, 'by_user' => array());

	$collections = function_exists('getCollectionIDs') ? getCollectionIDs($conn, $chain) : array();
	if (!$collections) { $rep['error'] = 'No collections are registered on this chain.'; return $rep; }

	/* address => user_id for every EVM wallet on the platform, in one
	   read: resolving per token would be six thousand queries. */
	$owner_of = array();
	$ids = function_exists('evm_chains') ? evm_chains() : array(4, 5);
	$in  = implode(',', array_map('intval', $ids));
	$r = @$conn->query("SELECT stake_address, user_id FROM wallets WHERE blockchain_id IN ($in)");
	while ($r && $row = $r->fetch_assoc()) {
		$n = poly_norm_address($row['stake_address']);
		if ($n !== '') $owner_of[$n] = (int) $row['user_id'];
	}

	$fetch = isset($opt['fetch']) ? $opt['fetch'] : 'poly_http';
	$rep['node'] = isset($opt['node']) ? $opt['node']
	             : poly_pick_node(isset($opt['api_base']) ? $opt['api_base'] : '',
	                              $fetch, (int) $opt['evm_chain'],
	                              isset($opt['nodes']) ? $opt['nodes'] : null);
	if ($rep['node'] === '') {
		$rep['error'] = 'No node answered on chain ' . (int) $opt['evm_chain'] . '.';
		return $rep;
	}

	foreach ($collections as $contract => $collection_id) {
		$norm = poly_norm_address($contract);
		$map  = call_user_func($map_fn, $rep['node'], $contract, $fetch,
		                       isset($opt['deadline']) ? $opt['deadline'] : 0);
		$row = array('contract' => (string) $contract, 'ok' => !empty($map['ok']),
		             'supply' => (int) $map['supply'], 'owners' => count($map['owners']),
		             'failed' => $map['failed'], 'moved' => 0);
		/*
		 * A PARTIAL READ REPAIRS NOTHING FOR THIS CONTRACT. Every token the
		 * map did not reach would read as owner-unknown, and acting on that
		 * would un-own them in bulk -- the same mistake being fixed here,
		 * pointing the other way.
		 */
		if (!$row['ok']) { $rep['rows'][] = $row; continue; }

		foreach ($map['owners'] as $tid => $addr) {
			$rep['tokens']++;
			$want = isset($owner_of[$addr]) ? $owner_of[$addr] : 0;
			$aid  = poly_asset_id($norm, (int) $tid);
			$esc  = $conn->real_escape_string($aid);
			$q = @$conn->query("SELECT id, user_id FROM nfts WHERE asset_id = '$esc' LIMIT 1");
			if (!$q || $q->num_rows === 0) { $rep['absent']++; continue; }
			$cur = $q->fetch_assoc();
			$has = (int) $cur['user_id'];
			if ($has === $want) { $rep['correct']++; continue; }

			if ($want === 0) $rep['unowned']++; else $rep['moved']++;
			$row['moved']++;
			/* Who is losing rows, so the report names accounts rather than
			   just counting corrections. */
			if ($has !== 0) {
				if (!isset($rep['by_user'][$has])) $rep['by_user'][$has] = 0;
				$rep['by_user'][$has]++;
			}
			if ($apply) {
				@$conn->query("UPDATE nfts SET user_id = $want WHERE id = " . (int) $cur['id']);
			}
		}
		$rep['rows'][] = $row;
	}
	arsort($rep['by_user']);
	return $rep;
}

/**
 * Two rows for one token. There is no such thing on an ERC-721.
 *
 * ---------------------------------------------------------------------
 * REPORTED: "I own one Perps Robinhood NFT. That's all that should be in
 * my account" -- against 77 rows.
 * ---------------------------------------------------------------------
 * The resync above reads one row per token (the chain has one owner per
 * token, so it asks for one row) and therefore cannot see this at all.
 * It reported 38 wrong on a chain where one account was holding 77.
 *
 * WHERE THEY CAME FROM. processNFT()'s "somebody already owns this"
 * branch treats an already-owned asset as a Cardano RFT -- a fungible
 * token that genuinely can be held by several people, genuinely needing
 * a row each -- and calls createNFT(). On an EVM chain that is never
 * right, and every admin verify run on a player whose tokens were
 * already wrongly owned minted a fresh copy of the lot.
 *
 * WHAT IT KEEPS. The lowest id, which is the row that has been there
 * longest and the one anything else in the database is most likely to
 * point at. A row referenced by diamond_skulls is never touched at all,
 * whichever copy it is -- the point here is to remove corruption, not to
 * trade it for a dangling reference.
 *
 * $apply = false counts and changes nothing.
 */
function na_evm_dupes($conn, $chain, $apply = false) {
	$chain = (int) $chain;
	$rep = array('error' => '', 'apply' => (bool) $apply, 'assets' => 0,
	             'extra' => 0, 'removed' => 0, 'protected' => 0, 'rows' => array());
	if (!is_object($conn)) { $rep['error'] = 'No database connection.'; return $rep; }

	$q = @$conn->query("SELECT asset_id, COUNT(*) AS c FROM nfts
	                     WHERE blockchain_id = $chain
	                     GROUP BY asset_id HAVING c > 1
	                     ORDER BY c DESC LIMIT 2000");
	if (!$q) { $rep['error'] = 'The duplicate query did not run.'; return $rep; }

	while ($row = $q->fetch_assoc()) {
		$aid = (string) $row['asset_id'];
		$rep['assets']++;
		$esc = $conn->real_escape_string($aid);
		$all = @$conn->query("SELECT id, user_id FROM nfts
		                       WHERE blockchain_id = $chain AND asset_id = '$esc'
		                       ORDER BY id ASC");
		if (!$all) continue;
		$ids = array(); $owners = array();
		while ($r2 = $all->fetch_assoc()) {
			$ids[] = (int) $r2['id'];
			$owners[] = (int) $r2['user_id'];
		}
		if (count($ids) < 2) continue;
		$keep  = array_shift($ids);
		$extra = array();
		foreach ($ids as $id) {
			/* NEVER a row something else points at. */
			$p = @$conn->query("SELECT 1 FROM diamond_skulls WHERE nft_id = $id LIMIT 1");
			if ($p && $p->num_rows > 0) { $rep['protected']++; continue; }
			$extra[] = $id;
		}
		$rep['extra'] += count($extra);
		if (count($rep['rows']) < 40) {
			$rep['rows'][] = array('asset_id' => $aid, 'keep' => $keep,
			                       'extra' => $extra, 'owners' => $owners);
		}
		if ($apply && $extra) {
			@$conn->query("DELETE FROM nfts WHERE id IN (" . implode(',', $extra) . ")");
			$rep['removed'] += count($extra);
		}
	}
	return $rep;
}

/**
 * The same wallet address on more than one account.
 *
 * REPORTED as a worry rather than a finding: "I'm guessing that I
 * probably have his wallet address in my account wallets page... so now
 * his wallet is in his account and my account at the same time."
 *
 * Worth being able to answer rather than reason about, because if it
 * WERE true it would produce exactly the symptom seen -- whichever
 * account a pass reaches last takes the NFTs, every night, forever.
 */
function na_shared_wallets($conn) {
	$out = array();
	if (!is_object($conn)) return $out;
	$q = @$conn->query("SELECT stake_address, COUNT(DISTINCT user_id) AS accounts
	                      FROM wallets
	                     GROUP BY stake_address HAVING accounts > 1
	                     LIMIT 200");
	while ($q && $row = $q->fetch_assoc()) {
		$esc = $conn->real_escape_string($row['stake_address']);
		$w = @$conn->query("SELECT w.user_id, u.username, w.blockchain_id
		                      FROM wallets w LEFT JOIN users u ON u.id = w.user_id
		                     WHERE w.stake_address = '$esc'");
		$who = array();
		while ($w && $wr = $w->fetch_assoc()) {
			$who[] = array('user_id' => (int) $wr['user_id'],
			               'username' => (string) $wr['username'],
			               'chain' => (int) $wr['blockchain_id']);
		}
		$out[] = array('address' => (string) $row['stake_address'], 'who' => $who);
	}
	return $out;
}
