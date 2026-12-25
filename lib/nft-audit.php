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
