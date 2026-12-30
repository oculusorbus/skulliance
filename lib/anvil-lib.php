<?php
/*
 * lib/anvil-lib.php -- the Anvil API, spoken from PHP.
 *
 * WHAT ANVIL IS, FOR THE NEXT PERSON. It builds Cardano transactions so
 * we do not have to. We hand it inputs, outputs and what to mint; it
 * hands back a CBOR transaction. We sign that with our own key (see
 * lib/cardano-lib.php) and hand it back to be submitted. The policy key
 * never leaves this server and the resulting assets are ordinary native
 * script NFTs, so nothing here is load-bearing for the collection's
 * future -- Anvil could be dropped for any other builder and the tokens
 * would be unaffected.
 *
 * IT IS tRPC, NOT REST, which is not documented anywhere public and is
 * the single most useful thing in this file. The published docs only
 * cover the JavaScript SDK; the wire format was read out of
 * @ada-anvil/sdk-server on npm. That means:
 *
 *   base     preprod.api.ada-anvil.app  or  prod.api.ada-anvil.app
 *   prefix   /v2/services
 *   auth     x-api-key: <key>, and the key is BOUND TO ITS HOST
 *   query    GET  <base>/v2/services/<router>.<procedure>?input=<json>
 *   mutation POST <base>/v2/services/<router>.<procedure>  body = <json>
 *   success  {"result":{"data":<payload>}}
 *   failure  {"error":{...}} from tRPC, or {"message":...} from the edge
 *
 * The network is ALSO a field on the calls that take one (`network`, or
 * a boolean `mainnet` on submit), and a missing one does not fail -- it
 * picks a default that is not preprod. So every wrapper here takes an
 * explicit $network and refuses to guess; see anvil_network_guard().
 *
 * NOTHING IN THIS FILE PRINTS. It loads an API key, so
 * credentials-harness.php sweeps it for live output. Errors come back
 * as arrays and go to error_log, never to the page.
 */

/*
 * ONE HOST PER NETWORK, which is the opposite of what the SDK suggests.
 *
 * @ada-anvil/sdk-server hard-codes prod.api.ada-anvil.app and exposes a
 * setBaseUrl() nobody documents, so the obvious reading is one host with
 * the network passed as a field. That is wrong, and the way it is wrong
 * is quiet: a preprod key against the prod host answers 403 with
 * orgId "Invalid Configuration", while the same key against the preprod
 * host resolves to the real org. The key is bound to the host.
 *
 * Found by probing both with both keys. The preprod key begins "test"
 * and the mainnet key "main", which is Anvil telling you the same thing
 * if you look.
 */
function anvil_base($network) {
	anvil_network_guard($network);
	return $network === 'mainnet'
		? 'https://prod.api.ada-anvil.app'
		: 'https://preprod.api.ada-anvil.app';
}

/*
 * AND THE PROCEDURES LIVE UNDER /v2/services/.
 *
 * The bare path and /trpc/ both answer a generic "Forbidden" because
 * they are not routes at all; /v2/services/ answers with a real
 * diagnostic naming the service and the org. A generic 403 and a
 * specific one look equally like an auth problem and only one of them
 * is.
 */
define('ANVIL_PREFIX', '/v2/services');

/** The networks we will talk to, and which one is real money. */
function anvil_networks() { return array('preprod', 'mainnet'); }

/*
 * A NETWORK HAS TO BE SAID OUT LOUD.
 *
 * Every function here takes one and this refuses anything else. There
 * is deliberately no default: the cost of defaulting wrong is a real
 * transaction on mainnet during a test, which is not a bug you get to
 * fix afterwards.
 */
function anvil_network_guard($network) {
	if (!in_array($network, anvil_networks(), true)) {
		throw new InvalidArgumentException('anvil: network must be preprod or mainnet');
	}
	return $network;
}

/** The key for one network, or '' when it is not configured. */
function anvil_key($network) {
	anvil_network_guard($network);
	static $loaded = null;
	if ($loaded === null) {
		$loaded = array('preprod' => '', 'mainnet' => '');
		$f = dirname(__DIR__) . '/credentials/anvil_credentials.php';
		if (is_file($f)) {
			$anvil_api_key_mainnet = '';
			$anvil_api_key_preprod = '';
			include $f;
			$loaded['mainnet'] = (string) $anvil_api_key_mainnet;
			$loaded['preprod'] = (string) $anvil_api_key_preprod;
		}
	}
	return $loaded[$network];
}

/** Is this network usable at all? Used by the admin page and the harness. */
function anvil_configured($network) { return anvil_key($network) !== ''; }

/*
 * ONE CALL.
 *
 * $proc is "router.procedure" exactly as the SDK names it -- the ones
 * this platform uses are listed in anvil_procedures() below. $kind is
 * 'query' or 'mutation' and it is not guessable from the name: wallet
 * .submit is a QUERY despite submitting a transaction, which is the
 * kind of thing that costs an afternoon.
 *
 * Returns array('ok'=>bool, 'data'=>mixed, 'error'=>string, 'status'=>int).
 * Never throws for a transport or API error -- a mint flow needs to
 * record a failure against a row, not unwind.
 */
function anvil_call($proc, $input, $kind, $network, $timeout = 60) {
	anvil_network_guard($network);
	$key = anvil_key($network);
	if ($key === '') {
		return array('ok' => false, 'data' => null, 'status' => 0,
		             'error' => "no Anvil API key configured for $network");
	}
	if (!preg_match('/^[a-zA-Z]+\.[a-zA-Z]+$/', $proc)) {
		return array('ok' => false, 'data' => null, 'status' => 0,
		             'error' => 'anvil: bad procedure name');
	}

	$url = anvil_base($network) . ANVIL_PREFIX . '/' . $proc;
	$ch  = curl_init();
	$headers = array('x-api-key: ' . $key, 'Accept: application/json');

	if ($kind === 'query') {
		$url .= '?input=' . rawurlencode(json_encode($input));
	} else {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($input));
		$headers[] = 'Content-Type: application/json';
	}

	curl_setopt_array($ch, array(
		CURLOPT_URL            => $url,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => (int) $timeout,
		CURLOPT_CONNECTTIMEOUT => 15,
		CURLOPT_HTTPHEADER     => $headers,
	));
	$body   = curl_exec($ch);
	$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$cerr   = curl_error($ch);
	curl_close($ch);

	if ($body === false) {
		error_log("anvil $proc: transport: $cerr");
		return array('ok' => false, 'data' => null, 'status' => 0, 'error' => 'network error');
	}

	$j = json_decode($body, true);
	if (!is_array($j)) {
		error_log("anvil $proc: unreadable response ($status)");
		return array('ok' => false, 'data' => null, 'status' => $status,
		             'error' => 'unreadable response');
	}

	/* tRPC puts the failure inside a 200 as often as not. */
	if (isset($j['error'])) {
		$msg = (string) ($j['error']['message'] ?? 'unknown error');
		error_log("anvil $proc: $msg");
		return array('ok' => false, 'data' => $j['error'], 'status' => $status, 'error' => $msg);
	}

	/*
	 * A REFUSAL AT THE EDGE IS NOT SHAPED LIKE A tRPC ERROR. It arrives
	 * as a bare {"message": ...}, sometimes with the service, the org and
	 * a requestId -- all of which are the useful part. Reporting "HTTP
	 * 403" and throwing that away is what sent me looking at the policy
	 * key when Anvil had already said the key lacked a permission.
	 */
	if ($status < 200 || $status >= 300) {
		$msg = (string) ($j['message'] ?? '');
		if ($msg !== '' && !empty($j['service'])) $msg .= ' [' . $j['service'] . ']';
		if ($msg !== '' && !empty($j['requestId'])) $msg .= ' requestId ' . $j['requestId'];
		return array('ok' => false, 'data' => $j, 'status' => $status,
		             'error' => $msg !== '' ? $msg : "HTTP $status");
	}

	return array('ok' => true, 'status' => $status, 'error' => '',
	             'data' => $j['result']['data'] ?? null);
}

/*
 * The procedures this platform uses, with their kind. Written down
 * because the kind is not inferable and getting it wrong returns a
 * confusing 404 rather than a useful error.
 */
function anvil_procedures() {
	return array(
		'policy.generate'          => 'mutation',   /* native script -> policy id */
		'transaction.build'        => 'mutation',   /* the self-served mint/update */
		'wallet.submit'            => 'query',      /* yes, a query */
		'transaction.getTxStatus'  => 'query',
		'wallet.getTxStatus'       => 'query',
		'wallet.getBalance'        => 'query',
		'wallet.getAccountAssets'  => 'query',
	);
}

function anvil_kind($proc) {
	$p = anvil_procedures();
	return $p[$proc] ?? 'mutation';
}

/* ------------------------------------------------------------------ *
 * The handful of calls the mint actually makes.
 * ------------------------------------------------------------------ */

/**
 * Turn a native script into its policy id.
 *
 * $script is the ordinary Cardano native-script JSON, e.g.
 *   array('type' => 'all', 'scripts' => array(
 *     array('type' => 'sig', 'keyHash' => '<28-byte hex>')))
 *
 * Deterministic: the same script always hashes to the same policy id,
 * so this is also the way to CHECK a stored policy id still matches the
 * script it claims to come from. The harness does exactly that.
 */
function anvil_policy_generate($script, $network) {
	return anvil_call('policy.generate', array('policyScript' => $script),
	                  anvil_kind('policy.generate'), $network);
}

/**
 * Build a transaction. $body is passed through as-is, so the caller owns
 * the shape; dhcmint_build_mint() in lib/dhcmint-lib.php is the one that
 * knows what a Fighter mint looks like.
 */
function anvil_build($body, $network) {
	return anvil_call('transaction.build', $body, anvil_kind('transaction.build'), $network);
}

/**
 * Submit a built transaction with our signature and, usually, the
 * player's.
 *
 * `signature` is OUR witness and `appendSigs` the others. Both are hex
 * CBOR witness sets -- the same thing a CIP-30 wallet returns from
 * signTx(partialSign: true), which is why the player's can be passed
 * straight through from the browser without being understood here.
 */
function anvil_submit($transaction, $signature, $appendSigs, $network) {
	anvil_network_guard($network);
	$input = array(
		'transaction' => $transaction,
		'signature'   => $signature,
		'mainnet'     => ($network === 'mainnet'),
	);
	if ($appendSigs) $input['appendSigs'] = array_values($appendSigs);
	return anvil_call('wallet.submit', $input, anvil_kind('wallet.submit'), $network);
}

/** Where a submitted transaction has got to. */
function anvil_tx_status($txHash, $network) {
	anvil_network_guard($network);
	return anvil_call('transaction.getTxStatus',
	                  array('transaction' => $txHash, 'network' => $network),
	                  anvil_kind('transaction.getTxStatus'), $network);
}

/*
 * A CHEAP CALL THAT PROVES THE KEY WORKS, for the admin page and the
 * harness. Deliberately a read: nothing here may create anything as a
 * side effect of someone loading a diagnostics page.
 *
 * policy.generate is a mutation by tRPC's reckoning but creates nothing
 * -- it is a hash function with an API in front of it -- so it is the
 * safe probe. The script below is a real one: our own policy script, if
 * a key hash is configured, else a throwaway all-zero hash which is
 * valid input and belongs to nobody.
 */
function anvil_ping($network, $keyHash = '') {
	$kh = preg_match('/^[0-9a-f]{56}$/i', $keyHash) ? strtolower($keyHash) : str_repeat('0', 56);
	$r = anvil_policy_generate(array('type' => 'all', 'scripts' => array(
		array('type' => 'sig', 'keyHash' => $kh))), $network);
	return $r;
}
