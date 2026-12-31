<?php
/*
 * lib/cardano-tx-lib.php -- build and submit a CIP-68 mint without Anvil.
 *
 * WHY THIS EXISTS. Anvil does two things for this platform: it builds the
 * transaction and it submits it. Everything that defines the collection is
 * already ours -- the policy script, the policy id, the signing key, the
 * witness, the datum, the artwork and its CID -- so Anvil was always a
 * convenience rather than a dependency. This file removes the convenience.
 *
 * Three reasons, and the first is the one that made it urgent:
 *
 *   THE KEYS RETURN 403 ON EVERY PROCEDURE, both networks, including plain
 *   reads, and their own documentation does not list a 403 at all. That is
 *   with their support and may take days over a holiday.
 *
 *   A MINT COSTS ADA THROUGH THEM. The free Builder plan is pay-per-use at
 *   roughly a fifth of an ADA per transaction and one ADA per mint, so a
 *   several-hundred-piece collection is several hundred ADA for something we
 *   can do ourselves.
 *
 *   AND A COLLECTION OUTLIVES A COMPANY. Minting on demand means the mint has
 *   to work in five years. A policy is forever; a vendor's funding round is
 *   not.
 *
 * SO THE SHAPE IS A SEAM, NOT A REPLACEMENT. lib/dhcmint-lib.php chooses a
 * builder at call time, Anvil or this, and the resulting tokens are
 * indistinguishable -- same policy, same asset names, same datum. If Anvil is
 * down, the switch is a setting. If Anvil is gone, nothing is lost.
 *
 * WHAT IT HAS TO GET RIGHT, and each of these is a way to lose real money
 * rather than a way to see an error:
 *
 *   THE TRANSACTION ID IS A HASH OF THE BODY'S BYTES. The node re-serialises
 *   what it receives, so an encoding that is valid but not canonical signs
 *   one transaction and submits another. It reports "invalid witness", which
 *   reads as a key fault. lib/cbor-lib.php is canonical by construction and
 *   is checked against the published RFC vectors.
 *
 *   THE FEE DEPENDS ON THE SIZE, AND THE SIZE DEPENDS ON THE FEE. Too low and
 *   the node rejects it; too high and the difference is simply gone. Solved
 *   by building the whole thing with correctly-sized dummy witnesses,
 *   measuring, and settling.
 *
 *   EVERY OUTPUT NEEDS ITS MIN-ADA. Below it the node refuses; well above it
 *   the surplus is locked in the output forever. Computed from the protocol
 *   parameters against the real serialised output rather than guessed.
 *
 *   THE INPUTS MUST COVER THE OUTPUTS EXACTLY. Anything unaccounted for is
 *   taken as fee by the node, silently.
 *
 * NOTHING IN THIS FILE PRINTS, and nothing in it signs with a key it was not
 * handed. credentials-harness.php sweeps it for live output.
 */

/*
 * The shared Koios client: the base URLs, the bearer token and
 * koios_headers(). Required HERE rather than left to whoever calls us --
 * ctx_koios() used to guard the token with function_exists() and nothing
 * loaded this file, so an unauthenticated free-tier request looked exactly
 * like a working one until it rate-limited.
 */
require_once __DIR__ . '/koios.php';

require_once __DIR__ . '/cbor-lib.php';
require_once __DIR__ . '/cardano-lib.php';

/* ------------------------------------------------------------------ *
 * The chain, read through Koios.
 *
 * We already hold a Koios token and already use it for wallet verification,
 * so this adds no credential and no new account. Koios is also a federated
 * set of community instances rather than one company, which is the point of
 * the exercise.
 * ------------------------------------------------------------------ */

/** Koios serves each network from its own host. */
function ctx_koios_base($network) {
	if ($network === 'mainnet') return 'https://api.koios.rest/api/v1';
	if ($network === 'preprod') return 'https://preprod.koios.rest/api/v1';
	if ($network === 'preview') return 'https://preview.koios.rest/api/v1';
	throw new InvalidArgumentException('ctx: unknown network ' . $network);
}

/**
 * One Koios call. Returns array('ok','data','error','status').
 *
 * Never throws for a transport or API failure: a mint flow records a failure
 * against a row, it does not unwind.
 */
function ctx_koios($network, $path, $post = null, $raw = null, $timeout = 25) {
	$url = ctx_koios_base($network) . $path;
	$ch  = curl_init($url);

	/*
	 * THE SHARED HEADERS, NOT A SECOND COPY OF THE TOKEN LOGIC.
	 *
	 * This built its own and guarded it with function_exists('koios_token'),
	 * while nothing required lib/koios.php -- so where that file had not been
	 * loaded the guard quietly skipped authorisation and every call went out
	 * on the FREE TIER. Nothing fails; it just rate-limits, which on a day
	 * when fifty people are submitting transactions is indistinguishable from
	 * the chain being slow.
	 *
	 * Same shape as ipfs_gateways() in dhcmint-lib: a function_exists guard
	 * over a dependency nobody loads does not prevent a failure, it converts
	 * a fatal into a wrong answer.
	 */
	$headers = koios_headers();

	if ($raw !== null) {
		/* submittx takes the transaction as raw CBOR, not as JSON -- so the
		   JSON content-type koios_headers() sets by default has to GO, not
		   merely be followed by another. Two content-type headers is not a
		   preference, it is a malformed request. */
		$headers = array_values(array_filter($headers, function ($h) {
			return stripos($h, 'content-type:') !== 0;
		}));
		$headers[] = 'content-type: application/cbor';
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
	} else if ($post !== null) {
		$headers[] = 'content-type: application/json';
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post));
	}

	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => (int) $timeout,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_HTTPHEADER     => $headers,
	));
	$body   = curl_exec($ch);
	$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$cerr   = curl_error($ch);
	/*
	 * NO curl_close(). It has done nothing since PHP 8.0 and is DEPRECATED in
	 * 8.5, which does not merely warn in a log -- it prints. This file is
	 * loaded by ajax/ endpoints that answer JSON, so a deprecation notice
	 * ahead of the response corrupts it, and the browser reports a parse
	 * error rather than anything resembling the cause. The handle is freed
	 * when it goes out of scope.
	 */
	unset($ch);

	if ($body === false) {
		error_log("ctx koios $path: transport: $cerr");
		return array('ok' => false, 'data' => null, 'status' => 0, 'error' => 'network error');
	}
	if ($status < 200 || $status >= 300) {
		/* Koios puts the useful part in the body, so it is reported rather
		   than replaced with the status -- the same lesson as Anvil's 403. */
		return array('ok' => false, 'data' => null, 'status' => $status,
		             'error' => trim(mb_substr((string) $body, 0, 300)) ?: ('HTTP ' . $status));
	}
	$j = json_decode($body, true);
	return array('ok' => true, 'status' => $status, 'error' => '',
	             'data' => $j === null ? trim((string) $body) : $j);
}

/**
 * The protocol parameters this build needs, from the current epoch.
 *
 * READ EVERY TIME RATHER THAN HARD-CODED. These change at epoch boundaries by
 * governance action, and a fee rate that is right today and stale in March
 * produces a transaction the node rejects -- or worse, one it accepts while
 * taking more than it should.
 */
function ctx_params($network) {
	$r = ctx_koios($network, '/epoch_params?limit=1');
	if (!$r['ok']) return array('ok' => false, 'error' => 'protocol parameters: ' . $r['error']);
	$p = is_array($r['data']) ? ($r['data'][0] ?? null) : null;
	if (!is_array($p)) return array('ok' => false, 'error' => 'protocol parameters: unreadable response');

	$need = array('min_fee_a', 'min_fee_b', 'max_tx_size', 'coins_per_utxo_size');
	foreach ($need as $k) {
		if (!isset($p[$k])) return array('ok' => false, 'error' => 'protocol parameters: no ' . $k);
	}
	return array(
		'ok'            => true, 'error' => '',
		'min_fee_a'     => (int) $p['min_fee_a'],
		'min_fee_b'     => (int) $p['min_fee_b'],
		'max_tx_size'   => (int) $p['max_tx_size'],
		'utxo_cost'     => (int) $p['coins_per_utxo_size'],
		'epoch'         => (int) ($p['epoch_no'] ?? 0),
	);
}

/** The current chain tip's slot, for a time-to-live. */
function ctx_tip_slot($network) {
	$r = ctx_koios($network, '/tip');
	if (!$r['ok']) return 0;
	$t = is_array($r['data']) ? ($r['data'][0] ?? null) : null;
	return is_array($t) ? (int) ($t['abs_slot'] ?? 0) : 0;
}

/**
 * An address as raw hex, given either raw hex or bech32.
 *
 * TAKING ONE SPELLING WAS THE BUG. CIP-30 hands addresses back as hex, so the
 * builder was written for hex -- but ajax/mint-build.php normalises to bech32
 * before calling it, because that is what Anvil wanted. The first real build
 * threw "cbor: not hex" out of the encoder as an uncaught PHP fatal, which
 * reached the browser as an HTML error page where JSON was expected.
 *
 * So it accepts both and converts, rather than documenting which one it wants
 * and being handed the other. The check is the leading "addr", which no hex
 * string can begin with.
 */
function ctx_address_hex($addr) {
	$addr = trim((string) $addr);
	if ($addr === '') return '';
	if (preg_match('/^[0-9a-fA-F]+$/', $addr) && strlen($addr) % 2 === 0) return strtolower($addr);
	$d = cardano_bech32_decode($addr);
	if (!$d || empty($d['bytes'])) return '';
	return bin2hex($d['bytes']);
}

/* ------------------------------------------------------------------ *
 * What a wallet hands us.
 * ------------------------------------------------------------------ */

/**
 * Take a CIP-30 UTxO apart.
 *
 * A wallet returns each UTxO as hex CBOR of [input, output]:
 *
 *   input  = [tx_hash(32 bytes), index]
 *   output = either the old array form [address, value]
 *            or the post-Alonzo map form {0: address, 1: value, ...}
 *
 * BOTH FORMS HAVE TO BE READ. Which one arrives depends on the wallet and on
 * the era the UTxO was created in, not on anything we control -- a wallet
 * with coins from before Babbage will hand back a mix. Supporting only the
 * modern form means a player's oldest coins are invisible and their balance
 * silently looks smaller than it is.
 *
 * Returns array('hash','index','address','lovelace','assets'=>unit=>qty).
 */
function ctx_parse_utxo($hex) {
	$u = cbor_decode_hex($hex);
	if (!is_array($u) || count($u) < 2) throw new RuntimeException('utxo: not a pair');

	$in = $u[0];
	if (!is_array($in) || count($in) < 2) throw new RuntimeException('utxo: bad input');
	$hash  = (string) $in[0];
	$index = (int) $in[1];

	$out = $u[1];
	$address = ''; $value = null;
	if (isset($out['_tag'])) $out = $out['value'];           /* set/tag wrapper */

	if (is_array($out) && isset($out[0]) && !is_array($out[0]) && count($out) >= 2 && !ctx_is_pairs($out)) {
		/* old array form: [address, value] */
		$address = (string) $out[0];
		$value   = $out[1];
	} else {
		/* map form: pairs of (key, value) */
		foreach ((array) $out as $pair) {
			if (!is_array($pair) || count($pair) !== 2) continue;
			if ($pair[0] === 0) $address = (string) $pair[1];
			if ($pair[0] === 1) $value   = $pair[1];
		}
	}
	if ($address === '' || $value === null) throw new RuntimeException('utxo: no address or value');

	list($lovelace, $assets) = ctx_parse_value($value);
	return array('hash' => $hash, 'index' => $index, 'address' => $address,
	             'lovelace' => $lovelace, 'assets' => $assets);
}

/** Does this decoded array look like a list of key/value pairs (a map)? */
function ctx_is_pairs($a) {
	if (!is_array($a) || !count($a)) return false;
	foreach ($a as $x) if (!is_array($x) || count($x) !== 2) return false;
	return true;
}

/**
 * A value is either a bare lovelace amount or [lovelace, multiasset].
 * Returns array(lovelace, unit => quantity) with unit = policy . assetNameHex.
 */
function ctx_parse_value($v) {
	if (!is_array($v)) return array((int) $v, array());
	$lovelace = (int) ($v[0] ?? 0);
	$assets   = array();
	$ma = $v[1] ?? array();
	foreach ((array) $ma as $byPolicy) {
		if (!is_array($byPolicy) || count($byPolicy) !== 2) continue;
		$policy = (string) $byPolicy[0];
		foreach ((array) $byPolicy[1] as $byName) {
			if (!is_array($byName) || count($byName) !== 2) continue;
			$assets[$policy . (string) $byName[0]] = (int) $byName[1];
		}
	}
	return array($lovelace, $assets);
}

/* ------------------------------------------------------------------ *
 * Writing a value, an output and a datum.
 * ------------------------------------------------------------------ */

/**
 * Encode a value. A bare integer when there are no assets, which is both
 * smaller and what every other builder emits for the common case.
 *
 * $assets is unit => quantity, where a unit is the 56-hex policy id followed
 * by the asset name in hex -- the same key shape ctx_parse_utxo returns.
 */
function ctx_value($lovelace, $assets = array()) {
	if (!$assets) return cbor_uint($lovelace);

	$byPolicy = array();
	foreach ($assets as $unit => $qty) {
		if ((int) $qty === 0) continue;                  /* a zero is not an asset */
		$policy = substr($unit, 0, 56);
		$name   = substr($unit, 56);
		$byPolicy[$policy][$name] = (int) $qty;
	}
	if (!$byPolicy) return cbor_uint($lovelace);

	$outer = array();
	foreach ($byPolicy as $policy => $names) {
		$inner = array();
		foreach ($names as $name => $qty) $inner[] = array(cbor_hex($name), cbor_uint($qty));
		$outer[] = array(cbor_hex($policy), cbor_map($inner));
	}
	return cbor_array(array(cbor_uint($lovelace), cbor_map($outer)));
}

/**
 * An output in the post-Alonzo map form.
 *
 * THE MAP FORM, NOT THE ARRAY FORM, because only the map form can carry an
 * INLINE DATUM -- and the inline datum is the whole of CIP-68. The old
 * [address, value] array has nowhere to put one.
 *
 * $inlineDatum is already-encoded Plutus data, or '' for none.
 */
function ctx_output($addressHex, $lovelace, $assets = array(), $inlineDatum = '') {
	$m = array(
		0 => cbor_hex($addressHex),
		1 => ctx_value($lovelace, $assets),
	);
	/* datum_option = [0, hash] for a hash, [1, #6.24(bytes)] for inline. */
	if ($inlineDatum !== '') {
		$m[2] = cbor_array(array(cbor_uint(1), cbor_tag(24, cbor_bytes($inlineDatum))));
	}
	return cbor_uint_map($m);
}

/**
 * The CIP-68 reference-token datum: constructor 0 of [metadata, version].
 *
 * THE KEYS AND THE STRING VALUES ARE BYTE STRINGS, NOT TEXT STRINGS, which is
 * the detail that breaks a first implementation. CIP-68 defines metadata as
 * { bytes => data }: the UTF-8 bytes of "Weapon Front" encoded as a byte
 * string, not as a CBOR text string. They look alike in a pretty-printer and
 * differ by one bit in the major type, and a reader expecting one will not
 * find the other.
 *
 * ANYTHING OVER 64 BYTES BECOMES A LIST OF CHUNKS, the same rule CIP-25 has,
 * because a Plutus byte string is capped at 64. None of our values reach it
 * today -- the longest is an ipfs:// URI at 53 -- but a 48-character Fighter
 * name in a script with multi-byte characters would, and silently producing
 * an invalid datum is not a thing to leave to luck.
 */
function ctx_cip68_datum($metadata, $version = 1) {
	$pairs = array();
	foreach ($metadata as $k => $v) {
		$pairs[] = array(cbor_bytes((string) $k), ctx_datum_value($v));
	}
	/*
	 * THREE FIELDS, NOT TWO. CIP-68 defines the datum as
	 * #6.121([metadata, version, extra_plutus_data]) and the third is not
	 * optional in the shape even when there is nothing to put in it -- an
	 * empty constructor is the placeholder.
	 *
	 * This wrote two and the first preprod mint carries two. Checked against
	 * the Apprentices collection, which is CIP-68 and live on mainnet: its
	 * datum is three fields with exactly this empty constr 0 as the third.
	 * A reader that destructures three and finds two sees a malformed datum,
	 * and the datum cannot be edited after minting -- so matching the spec
	 * and a shipping collection is worth three bytes.
	 */
	return cbor_constr(0, array(cbor_map($pairs), cbor_uint($version), cbor_constr(0, array())));
}

/** One metadata value: an integer, a chunked byte string, or a nested map. */
function ctx_datum_value($v) {
	if (is_int($v))  return cbor_uint($v);
	if (is_bool($v)) return cbor_uint($v ? 1 : 0);
	if (is_array($v)) {
		/* A list stays a list; an associative array becomes a map. */
		if (array_keys($v) === range(0, count($v) - 1)) {
			$items = array();
			foreach ($v as $x) $items[] = ctx_datum_value($x);
			return cbor_array($items);
		}
		$pairs = array();
		foreach ($v as $k => $x) $pairs[] = array(cbor_bytes((string) $k), ctx_datum_value($x));
		return cbor_map($pairs);
	}
	return ctx_datum_bytes((string) $v);
}

/**
 * A string as one byte string, or as a list of chunks if it exceeds 64 bytes.
 *
 * CHUNKED ON CHARACTER BOUNDARIES, NOT BYTE BOUNDARIES. str_split() counts
 * bytes, so a two-byte character straddling byte 64 is cut in half and BOTH
 * chunks become invalid UTF-8 -- a viewer that decodes each chunk separately
 * shows mojibake, and only one that concatenates first survives.
 *
 * Not hypothetical here: the collection already contains DOOM Mask with two
 * multi-byte characters, a Fighter name may be 48 characters, and 48
 * multi-byte characters is well past 64 bytes. Found by comparing against
 * Apprentices, whose description chunks at 62/63/56 rather than 64 -- word
 * boundaries, which avoids this by accident.
 *
 * The limit is 64 BYTES, which is what Plutus caps a byte string at, so each
 * chunk takes as many whole characters as fit under it.
 */
function ctx_datum_bytes($s) {
	if (strlen($s) <= 64) return cbor_bytes($s);

	$chunks = array(); $cur = '';
	$len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
	for ($i = 0; $i < $len; $i++) {
		$ch = function_exists('mb_substr') ? mb_substr($s, $i, 1, 'UTF-8') : $s[$i];
		if (strlen($cur) + strlen($ch) > 64) { $chunks[] = cbor_bytes($cur); $cur = ''; }
		$cur .= $ch;
	}
	if ($cur !== '') $chunks[] = cbor_bytes($cur);
	return cbor_array($chunks);
}

/* ------------------------------------------------------------------ *
 * The arithmetic that costs money when it is wrong.
 * ------------------------------------------------------------------ */

/**
 * The minimum lovelace an output must carry, from Babbage onward:
 *
 *     (160 + |serialised output|) * coinsPerUTxOByte
 *
 * The 160 is the fixed overhead the ledger charges for the entry itself. The
 * rest is measured against the REAL encoded output, which is why this takes
 * the bytes rather than a description of them -- an output holding a token
 * and an inline datum is far larger than a bare one, and guessing a constant
 * is how an output ends up refused on mainnet after passing on preprod.
 */
function ctx_min_utxo($encodedOutput, $coinsPerUtxoByte) {
	return (160 + strlen($encodedOutput)) * (int) $coinsPerUtxoByte;
}

/**
 * An output's min-ADA, solved rather than estimated.
 *
 * The amount is part of what is being measured, so raising it can lengthen
 * the encoding and raise the requirement again. Two or three passes settle
 * it; it is bounded because each pass adds at most a couple of bytes.
 */
function ctx_min_utxo_for($addressHex, $assets, $inlineDatum, $coinsPerUtxoByte) {
	$amount = 1000000;
	for ($i = 0; $i < 8; $i++) {
		$enc  = ctx_output($addressHex, $amount, $assets, $inlineDatum);
		$need = ctx_min_utxo($enc, $coinsPerUtxoByte);
		if ($need <= $amount) return $amount;
		$amount = $need;
	}
	return $amount;
}

/** The fee for a transaction of this size: a * size + b. */
function ctx_fee($size, $p) { return (int) ($p['min_fee_a'] * $size + $p['min_fee_b']); }

/* ------------------------------------------------------------------ *
 * Assembly.
 * ------------------------------------------------------------------ */

/**
 * The transaction body.
 *
 * Keys are the ledger's: 0 inputs, 1 outputs, 2 fee, 3 ttl, 9 mint.
 *
 * INPUTS ARE WRITTEN AS A PLAIN ARRAY rather than Conway's tag-258 set. Both
 * are accepted by current nodes and a plain array is what the long tail of
 * tooling reads, so a transaction built here can be inspected anywhere.
 */
function ctx_body($inputs, $outputs, $fee, $ttl, $mint = '') {
	$ins = array();
	foreach ($inputs as $u) {
		$ins[] = cbor_array(array(cbor_hex($u['hash']), cbor_uint($u['index'])));
	}
	$m = array(
		0 => cbor_array($ins),
		1 => cbor_array(array_values($outputs)),
		2 => cbor_uint($fee),
	);
	if ($ttl > 0)    $m[3] = cbor_uint($ttl);
	if ($mint !== '') $m[9] = $mint;
	return cbor_uint_map($m);
}

/** The mint field: policy => asset name => quantity, quantities signed. */
function ctx_mint($policyId, $assets) {
	$inner = array();
	foreach ($assets as $nameHex => $qty) $inner[] = array(cbor_hex($nameHex), cbor_int($qty));
	return cbor_map(array(array(cbor_hex($policyId), cbor_map($inner))));
}

/**
 * The witness set: 0 vkey witnesses, 1 native scripts.
 *
 * $witnesses is a list of array(vkeyHex, signatureHex).
 */
function ctx_witness_set($witnesses, $nativeScripts = array()) {
	$m = array();
	if ($witnesses) {
		$w = array();
		foreach ($witnesses as $pair) $w[] = cbor_array(array(cbor_hex($pair[0]), cbor_hex($pair[1])));
		$m[0] = cbor_array($w);
	}
	if ($nativeScripts) {
		$s = array();
		foreach ($nativeScripts as $script) $s[] = $script;
		$m[1] = cbor_array($s);
	}
	return cbor_uint_map($m);
}

/** [body, witness_set, is_valid, auxiliary_data] */
function ctx_transaction($body, $witnessSet, $auxiliary = null) {
	return cbor_array(array($body, $witnessSet, cbor_bool(true),
	                        $auxiliary === null ? cbor_null() : $auxiliary));
}

/**
 * A witness of the right SIZE but no meaning, for measuring.
 *
 * The fee depends on the size of the finished transaction, which includes
 * signatures that cannot exist until the fee is known. Every Ed25519 vkey is
 * 32 bytes and every signature 64, so a placeholder measures exactly right
 * and the settled fee is correct rather than padded.
 */
function ctx_dummy_witness() {
	return array(str_repeat('00', 32), str_repeat('00', 64));
}

/**
 * The same transaction, with the measuring witnesses taken back out.
 *
 * WHY IT CANNOT GO TO THE WALLET WITH THEM IN. The fee is settled against
 * two correctly-sized placeholder witnesses, and both are 32 zero bytes and
 * 64 zero bytes -- identical. Under Conway a transaction's vkey witnesses
 * are a SET, and Eternl 2.4.3.4 checks that before it will sign:
 *
 *   "Set-like collections must not contain duplicate elements"
 *   position: transaction.witness_set.vkey_witness[1]
 *
 * and it refuses the signature. Reported from both iOS and desktop, which is
 * what ruled out anything local to one machine.
 *
 * Dropping them changes nothing that matters: the transaction id is the hash
 * of the BODY, so the id everyone signs is the same either way, and the fee
 * stays correct because the two real signatures that replace them are
 * exactly the size the placeholders were. The script stays -- a native-script
 * mint is only valid with it, and it was measured too.
 */
function ctx_for_signing($body, $nativeScripts = array()) {
	return ctx_transaction($body, ctx_witness_set(array(), $nativeScripts));
}

/* ------------------------------------------------------------------ *
 * The mint.
 * ------------------------------------------------------------------ */

/**
 * Choose inputs, largest first, until they cover the target.
 *
 * LARGEST FIRST, deliberately. It reaches the target in the fewest inputs,
 * and every input added is ~40 more bytes of body and therefore more fee --
 * so the cheapest selection is usually the shortest one. It also leaves the
 * player's small UTxOs alone, which matters: a wallet ground down into dust
 * by a mint is a wallet that cannot mint again.
 *
 * EVERY ASSET ON A CHOSEN INPUT IS CARRIED OUT AGAIN. A player's UTxO may
 * hold other NFTs; anything not placed in an output is DESTROYED by the
 * ledger, not returned. This is the single most expensive mistake available
 * in this file, so the assets ride along in $carry and the caller must put
 * them in the change output.
 */
function ctx_select_inputs($utxos, $target) {
	usort($utxos, function ($a, $b) { return $b['lovelace'] - $a['lovelace']; });
	$chosen = array(); $total = 0; $carry = array();
	foreach ($utxos as $u) {
		$chosen[] = $u;
		$total   += $u['lovelace'];
		foreach ($u['assets'] as $unit => $qty) {
			$carry[$unit] = ($carry[$unit] ?? 0) + $qty;
		}
		if ($total >= $target) break;
	}
	return array('ok' => $total >= $target, 'inputs' => $chosen,
	             'total' => $total, 'carry' => $carry);
}

/**
 * Build an unsigned CIP-68 mint, ready for the wallet and then for us.
 *
 * $cfg needs: network, policy_id, policy_script (the JSON native script),
 * asset_name (plain, e.g. DHC2F449), metadata (the datum map), ref_address
 * and player_address and change_address (all hex, as CIP-30 returns them),
 * and utxos (an array of CIP-30 hex strings).
 *
 * Returns array('ok','transaction','tx_id','fee','error', ...).
 *
 * THE FEE IS SETTLED, NOT ESTIMATED. The body is assembled with placeholder
 * witnesses of the exact size the real ones will be, measured, priced, and
 * reassembled with the new fee -- which changes the size again, by a byte or
 * two, so it repeats until it stops moving. A fee that is merely "enough"
 * means the difference is handed to the node for nothing on every mint.
 */
function ctx_build_mint($cfg) {
	/*
	 * NOTHING ESCAPES AS AN EXCEPTION. This is called from an ajax endpoint
	 * that answers JSON, and an uncaught throw is a PHP fatal printed as HTML
	 * -- which reaches the browser as "Unexpected token '<'", a message about
	 * JSON parsing that says nothing about addresses or CBOR. A builder that
	 * can throw is a builder whose failures are unreadable.
	 */
	try { return ctx_build_mint_inner($cfg); }
	catch (Throwable $e) { return array('ok' => false, 'error' => 'build: ' . $e->getMessage()); }
}

function ctx_build_mint_inner($cfg) {
	$no = function ($why) { return array('ok' => false, 'error' => $why); };

	foreach (array('network','policy_id','policy_script','asset_name','metadata',
	               'ref_address','player_address','change_address') as $k) {
		if (empty($cfg[$k])) return $no('build: missing ' . $k);
	}
	if (empty($cfg['utxos'])) return $no('the wallet returned no UTxOs to spend');

	/* Either spelling, converted once, here -- see ctx_address_hex(). */
	foreach (array('ref_address', 'player_address', 'change_address') as $k) {
		$cfg[$k] = ctx_address_hex($cfg[$k]);
		if ($cfg[$k] === '') return $no('build: ' . $k . ' is not a readable address');
	}

	/*
	 * Parameters may be supplied, which is how the harness builds the same
	 * transaction twice and gets the same bytes. Live by default: a fee rate
	 * frozen into a test is a test that passes while the chain moves on.
	 */
	$p = isset($cfg['params']) ? $cfg['params'] : ctx_params($cfg['network']);
	if (empty($p['ok'])) return $no($p['error'] ?? 'no protocol parameters');

	/* The two CIP-68 asset names: (100) reference and (222) user. */
	$refName  = cardano_cip68_asset_name(100, $cfg['asset_name']);
	$userName = cardano_cip68_asset_name(222, $cfg['asset_name']);
	$refUnit  = $cfg['policy_id'] . $refName;
	$userUnit = $cfg['policy_id'] . $userName;

	$utxos = array();
	foreach ($cfg['utxos'] as $hex) {
		try { $utxos[] = ctx_parse_utxo($hex); }
		catch (Exception $e) { /* one unreadable UTxO must not sink the mint */ }
	}
	if (!$utxos) return $no('none of the wallet\'s UTxOs could be read');

	$datum  = ctx_cip68_datum($cfg['metadata']);
	$script = cardano_native_script_cbor($cfg['policy_script']);

	/* What each output must carry before anything else is decided. */
	$refMin  = ctx_min_utxo_for($cfg['ref_address'],    array($refUnit => 1),  $datum, $p['utxo_cost']);
	$userMin = ctx_min_utxo_for($cfg['player_address'], array($userUnit => 1), '',     $p['utxo_cost']);

	$ttl = isset($cfg['tip_slot']) ? (int) $cfg['tip_slot'] : ctx_tip_slot($cfg['network']);
	if ($ttl > 0) $ttl += 7200;            /* two hours: long enough to sign, short enough to expire */

	$mint = ctx_mint($cfg['policy_id'], array($refName => 1, $userName => 1));

	/*
	 * SETTLE. Start with a fee high enough that selection does not come up
	 * short on the first pass, then let the measurement bring it down.
	 */
	$fee  = 500000;
	$last = null;
	for ($pass = 0; $pass < 8; $pass++) {
		$payTotal = 0;
		foreach ((array) ($cfg['payments'] ?? array()) as $pay) $payTotal += (int) ($pay['lovelace'] ?? 0);

		$sel = ctx_select_inputs($utxos, $refMin + $userMin + $payTotal + $fee + 1000000);
		if (!$sel['ok']) {
			return $no(sprintf('not enough ADA in the wallet: it holds %s and this mint needs about %s',
				ctx_ada($sel['total']), ctx_ada($refMin + $userMin + $payTotal + $fee + 1000000)));
		}

		$change = $sel['total'] - $refMin - $userMin - $payTotal - $fee;
		if ($change < 0) { $fee += 200000; continue; }

		/* Everything the inputs carried, minus nothing -- the minted tokens
		   are new and go to their own outputs, so change keeps the rest. */
		$changeAssets = $sel['carry'];

		$outputs = array(
			ctx_output($cfg['ref_address'],    $refMin,  array($refUnit => 1),  $datum),
			ctx_output($cfg['player_address'], $userMin, array($userUnit => 1), ''),
		);

		/*
		 * WHAT THE MINT COSTS, PAID IN THE SAME TRANSACTION.
		 *
		 * No separate payment, no invoice, no trusting anybody to forward
		 * anything: the player signs one transaction that mints the token and
		 * pays for it, and every recipient is visible in the bytes they
		 * signed. A second output is about forty bytes -- roughly two
		 * hundredths of an ADA in fee -- so splitting on chain costs
		 * essentially nothing and is self-evidencing.
		 *
		 * Each payment must clear its own min-ADA or the ledger refuses the
		 * whole transaction, which at these amounts it comfortably does; a
		 * payment configured absurdly small is refused here with a reason
		 * rather than by the node with a number.
		 */
		$paid = 0;
		foreach ((array) ($cfg['payments'] ?? array()) as $pay) {
			$to  = ctx_address_hex($pay['address'] ?? '');
			$amt = (int) ($pay['lovelace'] ?? 0);
			if ($to === '' || $amt <= 0) continue;
			$enc  = ctx_output($to, $amt, array(), '');
			$need = ctx_min_utxo($enc, $p['utxo_cost']);
			if ($amt < $need) {
				return $no(sprintf('the %s payment of %s is below the %s minimum an output must carry',
					(string) ($pay['label'] ?? 'mint'), ctx_ada($amt), ctx_ada($need)));
			}
			$outputs[] = $enc;
			$paid += $amt;
		}
		/* A change output below its own min-ADA cannot exist. Rather than
		   produce an invalid transaction, fold it into the fee -- which is
		   what every builder does, and is still the player's ADA going to
		   the chain rather than to us. */
		$changeOut = ctx_output($cfg['change_address'], $change, $changeAssets, '');
		$changeMin = ctx_min_utxo($changeOut, $p['utxo_cost']);
		if ($change < $changeMin) {
			if ($changeAssets) { $fee += 200000; continue; }   /* assets MUST have a home */
			$fee += $change; $change = 0;
		} else {
			$outputs[] = $changeOut;
		}

		$body = ctx_body($sel['inputs'], $outputs, $fee, $ttl, $mint);
		/* Two signatures: the player's, and the policy key's. */
		$wits = ctx_witness_set(array(ctx_dummy_witness(), ctx_dummy_witness()), array($script));
		$tx   = ctx_transaction($body, $wits);

		$size = strlen($tx);
		if ($size > $p['max_tx_size']) return $no('the transaction is too large (' . $size . ' bytes)');

		$want = ctx_fee($size, $p);
		if ($want <= $fee && $fee - $want < 2000) {
			/* Settled: the fee covers the size and is not wastefully over it. */
			return array(
				'ok'          => true, 'error' => '',
				/* Measured with placeholders, handed over without them --
				   see ctx_for_signing(). */
				'transaction' => bin2hex(ctx_for_signing($body, array($script))),
				'body'        => bin2hex($body),
				'tx_id'       => bin2hex(cardano_blake2b($body, 32)),
				'fee'         => $fee,
				'change'      => $change,
				'inputs'      => count($sel['inputs']),
				'ref_min'     => $refMin,
				'user_min'    => $userMin,
				'paid'        => $paid,
				'ttl'         => $ttl,
				'asset_name'  => $cfg['asset_name'],
				'policy_id'   => $cfg['policy_id'],
			);
		}
		$last = $want;
		$fee  = $want + 500;              /* a little headroom, settled next pass */
	}
	return $no('could not settle on a fee (last estimate ' . (int) $last . ' lovelace)');
}

/** Lovelace as a readable ADA string, for messages a player sees. */
function ctx_ada($lovelace) {
	return number_format($lovelace / 1000000, 2) . ' ADA';
}

/**
 * Put our signatures into a transaction the wallet has already signed.
 *
 * The wallet returns a witness SET, not a transaction, because it signs
 * partially -- so the two sets have to be merged rather than one replacing
 * the other. Dropping the wallet's witness leaves the inputs unauthorised;
 * dropping ours leaves the mint unauthorised. The node reports both as
 * "missing witness", so the error does not say which half was lost.
 */
function ctx_attach_witnesses($txHex, $walletWitnessHex, $ourWitnesses, $nativeScripts) {
	$all = array();

	/* Whatever the wallet signed, kept verbatim. */
	if ($walletWitnessHex !== '') {
		$ws = cbor_decode_hex($walletWitnessHex);
		foreach ((array) $ws as $pair) {
			if (!is_array($pair) || count($pair) !== 2) continue;
			if ($pair[0] !== 0) continue;                    /* key 0 = vkey witnesses */
			foreach ((array) $pair[1] as $w) {
				if (is_array($w) && count($w) >= 2) $all[] = array((string) $w[0], (string) $w[1]);
			}
		}
	}
	foreach ($ourWitnesses as $w) $all[] = $w;

	$tx = cbor_decode_hex($txHex);
	if (!is_array($tx) || count($tx) < 2) throw new RuntimeException('transaction: not an array');

	/* The body is re-encoded from the original bytes, never from the decoded
	   form -- a round trip through the decoder could reorder a map and change
	   the transaction id, which is the thing everyone just signed. */
	$body = cardano_tx_body_bytes($txHex);
	return bin2hex(ctx_transaction($body, ctx_witness_set($all, $nativeScripts)));
}

/**
 * Submit. Koios takes the raw CBOR and answers with the transaction id.
 *
 * NO ANVIL ANYWHERE IN THIS PATH. Koios is a federation of community
 * instances rather than one company, and we already hold a token for it, so
 * this adds no account and no single point of failure.
 */
function ctx_submit($txHex, $network) {
	$raw = @hex2bin(trim($txHex));
	if ($raw === false || $raw === '') return array('ok' => false, 'error' => 'transaction is not hex');

	$r = ctx_koios($network, '/submittx', null, $raw, 60);
	if (!$r['ok']) return array('ok' => false, 'error' => 'submit refused: ' . $r['error']);

	$id = is_string($r['data']) ? trim($r['data'], " \t\n\r\"") : '';
	if (!preg_match('/^[0-9a-f]{64}$/i', $id)) {
		return array('ok' => false, 'error' => 'submitted, but the response was not a transaction id: '
		                                     . mb_substr((string) $r['data'], 0, 200));
	}
	return array('ok' => true, 'error' => '', 'tx_hash' => strtolower($id));
}

/* ------------------------------------------------------------------ *
 * The update.
 *
 * THE REASON CIP-68 WAS CHOSEN. A Fighter's traits change when a player
 * re-kits it, and CIP-25 metadata is frozen at mint -- so the chain would
 * have shown whatever the Fighter looked like on the day it was minted,
 * forever. CIP-68 keeps the metadata in a DATUM on the reference token,
 * which can be spent and recreated with new contents.
 *
 * WHAT MAKES IT OURS TO DO. dhcmint_ref_address() derives an enterprise
 * address from the policy KEY, so the reference token sits behind the same
 * credential that signs mints. One key, one backup, and no second thing to
 * lose -- and spending it needs only a vkey witness, no script, because
 * nothing is being minted.
 * ------------------------------------------------------------------ */

/**
 * Find the UTxO holding a reference token, as an input we can spend.
 *
 * Returned in the same shape as ctx_parse_utxo(), so the builder does not
 * care that one input came from a wallet and the other from a chain query.
 */
function ctx_find_asset_utxo($network, $policyId, $assetNameHex) {
	$r = ctx_koios($network, '/asset_utxos',
		array('_asset_list' => array(array($policyId, $assetNameHex)), '_extended' => true));
	if (!$r['ok']) return array('ok' => false, 'error' => 'looking for the reference token: ' . $r['error']);

	$u = is_array($r['data']) ? ($r['data'][0] ?? null) : null;
	if (!is_array($u) || empty($u['tx_hash'])) {
		return array('ok' => false, 'error' => 'no UTxO holds that reference token - has it been minted?');
	}
	$assets = array();
	foreach ((array) ($u['asset_list'] ?? array()) as $a) {
		$assets[$a['policy_id'] . $a['asset_name']] = (int) $a['quantity'];
	}
	return array('ok' => true, 'error' => '', 'utxo' => array(
		'hash'     => (string) $u['tx_hash'],
		'index'    => (int) $u['tx_index'],
		'address'  => (string) $u['address'],
		'lovelace' => (int) $u['value'],
		'assets'   => $assets,
	));
}

/**
 * Rewrite a reference token's datum.
 *
 * Spends the UTxO holding the (100) token and recreates it at the same
 * address with the same token and new metadata. Nothing is minted, nothing
 * moves to a player, and the (222) token in their wallet is untouched -- it
 * points at the reference token by NAME, so it follows automatically.
 *
 * IT NEEDS A FUNDING INPUT. The reference UTxO carries only its own min-ADA,
 * so after a fee it can no longer meet that minimum -- an update funded
 * purely from it would shrink the output below what the ledger allows, every
 * time, until it could not be updated at all. So a wallet pays, and gets its
 * change back.
 */
function ctx_build_update($cfg) {
	try { return ctx_build_update_inner($cfg); }
	catch (Throwable $e) { return array('ok' => false, 'error' => 'update: ' . $e->getMessage()); }
}

function ctx_build_update_inner($cfg) {
	$no = function ($why) { return array('ok' => false, 'error' => $why); };

	foreach (array('network','policy_id','asset_name','metadata','change_address') as $k) {
		if (empty($cfg[$k])) return $no('update: missing ' . $k);
	}
	if (empty($cfg['utxos'])) return $no('the wallet returned no UTxOs to pay the fee with');

	$cfg['change_address'] = ctx_address_hex($cfg['change_address']);
	if ($cfg['change_address'] === '') return $no('update: change_address is not a readable address');

	$p = isset($cfg['params']) ? $cfg['params'] : ctx_params($cfg['network']);
	if (empty($p['ok'])) return $no($p['error'] ?? 'no protocol parameters');

	$refName = cardano_cip68_asset_name(100, $cfg['asset_name']);
	$refUnit = $cfg['policy_id'] . $refName;

	/* Where the reference token is now. Asked of the chain rather than
	   remembered, because an update is not necessarily the first one. */
	$found = isset($cfg['ref_utxo'])
	       ? array('ok' => true, 'utxo' => $cfg['ref_utxo'])
	       : ctx_find_asset_utxo($cfg['network'], $cfg['policy_id'], $refName);
	if (empty($found['ok'])) return $no($found['error']);
	$refIn = $found['utxo'];

	if (($refIn['assets'][$refUnit] ?? 0) < 1) {
		return $no('the UTxO found does not actually hold the reference token');
	}
	$refAddrHex = ctx_address_hex($refIn['address']);
	if ($refAddrHex === '') return $no('update: the reference token sits at an address we cannot read');

	$wallet = array();
	foreach ($cfg['utxos'] as $hex) {
		try { $wallet[] = ctx_parse_utxo($hex); } catch (Exception $e) { /* skip */ }
	}
	if (!$wallet) return $no('none of the wallet\'s UTxOs could be read');

	$datum = ctx_cip68_datum($cfg['metadata']);
	$ttl   = isset($cfg['tip_slot']) ? (int) $cfg['tip_slot'] : ctx_tip_slot($cfg['network']);
	if ($ttl > 0) $ttl += 7200;

	/* The recreated reference output, and what it must carry. */
	$refMin = ctx_min_utxo_for($refAddrHex, array($refUnit => 1), $datum, $p['utxo_cost']);

	$fee = 400000;
	for ($pass = 0; $pass < 8; $pass++) {
		/*
		 * The reference UTxO's own ADA counts towards the new output, so the
		 * wallet only covers the shortfall and the fee.
		 */
		$needFromWallet = max(0, $refMin - $refIn['lovelace']) + $fee + 1000000;
		$sel = ctx_select_inputs($wallet, $needFromWallet);
		if (!$sel['ok']) {
			return $no(sprintf('not enough ADA to pay for the update: the wallet holds %s and about %s is needed',
				ctx_ada($sel['total']), ctx_ada($needFromWallet)));
		}

		$totalIn = $refIn['lovelace'] + $sel['total'];
		$change  = $totalIn - $refMin - $fee;
		if ($change < 0) { $fee += 200000; continue; }

		/* Everything the wallet's inputs carried, plus the reference token's
		   own UTxO minus the reference token itself, which is re-output. */
		$changeAssets = $sel['carry'];
		foreach ($refIn['assets'] as $unit => $qty) {
			if ($unit === $refUnit) continue;
			$changeAssets[$unit] = ($changeAssets[$unit] ?? 0) + $qty;
		}

		$outputs = array(ctx_output($refAddrHex, $refMin, array($refUnit => 1), $datum));
		$changeOut = ctx_output($cfg['change_address'], $change, $changeAssets, '');
		$changeMin = ctx_min_utxo($changeOut, $p['utxo_cost']);
		if ($change < $changeMin) {
			if ($changeAssets) { $fee += 200000; continue; }
			$fee += $change; $change = 0;
		} else {
			$outputs[] = $changeOut;
		}

		/* The reference input first, so its position is predictable in a log. */
		$inputs = array_merge(array($refIn), $sel['inputs']);
		$body   = ctx_body($inputs, $outputs, $fee, $ttl, '');

		/*
		 * TWO SIGNATURES AND NO SCRIPT. The reference token sits at an
		 * enterprise address whose payment credential is the policy key hash,
		 * so spending it is an ordinary key witness -- the native script is
		 * only needed when something is being MINTED, and nothing here is.
		 */
		$wits = ctx_witness_set(array(ctx_dummy_witness(), ctx_dummy_witness()), array());
		$tx   = ctx_transaction($body, $wits);

		$size = strlen($tx);
		if ($size > $p['max_tx_size']) return $no('the update is too large (' . $size . ' bytes)');

		$want = ctx_fee($size, $p);
		if ($want <= $fee && $fee - $want < 2000) {
			return array(
				'ok'          => true, 'error' => '',
				/* Without the placeholders -- see ctx_for_signing(). No
				   script on this one: nothing is being minted. */
				'transaction' => bin2hex(ctx_for_signing($body, array())),
				'body'        => bin2hex($body),
				'tx_id'       => bin2hex(cardano_blake2b($body, 32)),
				'fee'         => $fee,
				'change'      => $change,
				'ref_min'     => $refMin,
				'ref_input'   => $refIn['hash'] . '#' . $refIn['index'],
				'inputs'      => count($inputs),
				'asset_name'  => $cfg['asset_name'],
				'policy_id'   => $cfg['policy_id'],
			);
		}
		$fee = $want + 500;
	}
	return $no('could not settle on a fee for the update');
}

/**
 * Read a CIP-68 datum back into something a person can check.
 *
 * WHY THIS IS THE AUTHORITATIVE VIEW. Wallets disagree about CIP-68: Eternl
 * decodes the byte strings and shows text, Lace prints their raw CBOR as hex.
 * Neither is evidence about whether a token is correct, and chasing one
 * wallet's rendering is chasing something we do not control. This decodes the
 * datum the way the standard defines it, so "what does the chain actually
 * say" has an answer that does not depend on anyone's client.
 *
 * It is the inverse of ctx_cip68_datum() and is checked against it, and
 * against two real on-chain datums -- our own and the Apprentices collection.
 *
 * Returns array('ok','metadata'=>k=>v,'version','fields','error').
 */
function ctx_decode_cip68_datum($hex) {
	try { $d = cbor_decode_hex($hex); }
	catch (Throwable $e) { return array('ok' => false, 'error' => 'not readable CBOR: ' . $e->getMessage()); }

	if (!is_array($d) || !isset($d['_tag']) || !isset($d['value'])) {
		return array('ok' => false, 'error' => 'not a Plutus constructor');
	}
	if ((int) $d['_tag'] !== 121) {
		return array('ok' => false, 'error' => 'constructor is tag ' . $d['_tag'] . ', CIP-68 wants 121');
	}
	$f = (array) $d['value'];
	if (!count($f)) return array('ok' => false, 'error' => 'the constructor is empty');

	$out = array();
	foreach ((array) $f[0] as $pair) {
		if (!is_array($pair) || count($pair) !== 2) continue;
		$out[ctx_decode_datum_text($pair[0])] = ctx_decode_datum_text($pair[1]);
	}
	return array('ok' => true, 'error' => '', 'metadata' => $out,
	             'version' => $f[1] ?? null, 'fields' => count($f),
	             'extra' => isset($f[2]));
}

/**
 * One decoded datum value as text.
 *
 * Byte strings come out of the decoder as hex, which is the right default for
 * data that may be binary -- a DNA hash, say. Here it is turned back into
 * text when it IS text, and left as hex when it is not, so a value that
 * cannot be read is visibly unreadable rather than quietly mangled. Chunked
 * values are rejoined, which is what a reader is supposed to do with them.
 */
function ctx_decode_datum_text($v) {
	if (is_int($v) || is_bool($v) || $v === null) return $v;
	if (is_array($v)) {
		/* a chunked string, or a nested structure */
		$joined = '';
		foreach ($v as $c) {
			if (!is_string($c)) return $v;
			$joined .= (string) ctx_decode_datum_text($c);
		}
		return $joined;
	}
	$s = (string) $v;
	if (!ctype_xdigit($s) || strlen($s) % 2 !== 0) return $s;
	$raw = @hex2bin($s);
	if ($raw === false) return $s;
	if (function_exists('mb_check_encoding') && !mb_check_encoding($raw, 'UTF-8')) return $s;
	/* Printable, or it is binary that happens to decode -- keep the hex. */
	return preg_match('/[\x00-\x08\x0e-\x1f\x7f]/', $raw) ? $s : $raw;
}
