<?php
/*
 * lib/cardano-lib.php -- enough Cardano to sign one transaction.
 *
 * WHY THIS EXISTS AT ALL. Anvil builds the transaction but cannot sign
 * for our policy: a native-script mint is only valid if the policy key
 * witnesses it, and that key stays on this server. So we need three
 * things and nothing else -- find the transaction body inside the CBOR,
 * hash it, and sign the hash. That is the whole job. This is not a
 * Cardano library and must not grow into one.
 *
 * THE CRYPTO IS NOT HAND-ROLLED. ext/sodium was enabled in the PHP
 * Selector on 2026-10-31 and lib/sodium_compat is vendored behind it
 * for the day a PHP version change resets the extension list -- the
 * same arrangement discord-interactions-doctor.php already relies on.
 * Both provide Ed25519 and BLAKE2b, which is exactly the pair Cardano
 * uses. Nothing here implements a primitive.
 *
 * A NOTE ON THE BODY HASH, because getting it wrong produces a
 * signature that verifies against nothing and an error message that
 * says "invalid witness". A Cardano transaction is a CBOR array
 * [body, witness_set, is_valid, auxiliary_data]. The thing that gets
 * signed is BLAKE2b-256 of the body's own CBOR bytes, exactly as they
 * appear -- not re-encoded, not canonicalised. So the body is located
 * by walking the CBOR and sliced out byte for byte.
 */

/* ------------------------------------------------------------------ *
 * Primitives, from whichever sodium is present.
 * ------------------------------------------------------------------ */

function cardano_sodium_ready() {
	if (function_exists('sodium_crypto_sign_detached')) return true;
	$f = __DIR__ . '/sodium_compat/autoload.php';
	if (is_file($f)) { require_once $f; }
	return function_exists('sodium_crypto_sign_detached')
	    || class_exists('ParagonIE_Sodium_Compat');
}

/** Which implementation is live, for the diagnostics page to say so. */
function cardano_sodium_kind() {
	if (extension_loaded('sodium')) return 'ext/sodium';
	if (cardano_sodium_ready())     return 'lib/sodium_compat';
	return 'none';
}

/** BLAKE2b with an explicit length. Cardano hashes are 32 or 28 bytes. */
function cardano_blake2b($bytes, $len = 32) {
	if (!cardano_sodium_ready()) throw new RuntimeException('no Ed25519/BLAKE2b implementation available');
	if (function_exists('sodium_crypto_generichash')) {
		return sodium_crypto_generichash($bytes, '', $len);
	}
	return ParagonIE_Sodium_Compat::crypto_generichash($bytes, '', $len);
}

function cardano_sign_detached($message, $secretKey64) {
	if (function_exists('sodium_crypto_sign_detached')) {
		return sodium_crypto_sign_detached($message, $secretKey64);
	}
	return ParagonIE_Sodium_Compat::crypto_sign_detached($message, $secretKey64);
}

/* ------------------------------------------------------------------ *
 * Just enough CBOR to find one item's extent.
 * ------------------------------------------------------------------ */

/*
 * Returns the byte length of the CBOR item starting at $i.
 *
 * It does not decode anything -- it only measures -- which is all that
 * is needed to slice the transaction body out, and keeps this immune to
 * whatever is inside the body. Indefinite-length items are handled
 * because Cardano tooling does emit them.
 */
function cardano_cbor_len($b, $i) {
	$n = strlen($b);
	if ($i >= $n) throw new RuntimeException('cbor: truncated');
	$ib    = ord($b[$i]);
	$major = $ib >> 5;
	$ai    = $ib & 0x1f;
	$p     = $i + 1;

	$count = 0;
	if ($ai < 24)        { $count = $ai; }
	else if ($ai == 24)  { $count = ord($b[$p]); $p += 1; }
	else if ($ai == 25)  { $count = unpack('n', substr($b, $p, 2))[1]; $p += 2; }
	else if ($ai == 26)  { $count = unpack('N', substr($b, $p, 4))[1]; $p += 4; }
	else if ($ai == 27)  {
		$hi = unpack('N', substr($b, $p, 4))[1]; $lo = unpack('N', substr($b, $p + 4, 4))[1];
		$count = $hi * 4294967296 + $lo; $p += 8;
	}
	else if ($ai == 31)  { $count = -1; }           /* indefinite */
	else throw new RuntimeException('cbor: reserved additional info ' . $ai);

	switch ($major) {
		case 0: case 1:                              /* uint, negint */
			return $p - $i;
		case 7:                                      /* simple, float */
			return $p - $i;
		case 2: case 3:                              /* bytes, text */
			if ($count < 0) {                        /* chunks until break */
				while (ord($b[$p]) !== 0xff) $p += cardano_cbor_len($b, $p);
				return ($p + 1) - $i;
			}
			return ($p + $count) - $i;
		case 4:                                      /* array */
			if ($count < 0) {
				while (ord($b[$p]) !== 0xff) $p += cardano_cbor_len($b, $p);
				return ($p + 1) - $i;
			}
			for ($k = 0; $k < $count; $k++) $p += cardano_cbor_len($b, $p);
			return $p - $i;
		case 5:                                      /* map */
			if ($count < 0) {
				while (ord($b[$p]) !== 0xff) $p += cardano_cbor_len($b, $p);
				return ($p + 1) - $i;
			}
			for ($k = 0; $k < $count; $k++) {
				$p += cardano_cbor_len($b, $p);      /* key   */
				$p += cardano_cbor_len($b, $p);      /* value */
			}
			return $p - $i;
		case 6:                                      /* tag: one item follows */
			return ($p + cardano_cbor_len($b, $p)) - $i;
	}
	throw new RuntimeException('cbor: unhandled major type ' . $major);
}

/** Minimal CBOR writers -- only the shapes a witness set needs. */
function cardano_cbor_head($major, $n) {
	if ($n < 24)         return chr(($major << 5) | $n);
	if ($n < 256)        return chr(($major << 5) | 24) . chr($n);
	if ($n < 65536)      return chr(($major << 5) | 25) . pack('n', $n);
	return chr(($major << 5) | 26) . pack('N', $n);
}
function cardano_cbor_bytes($s) { return cardano_cbor_head(2, strlen($s)) . $s; }
function cardano_cbor_array($items) {
	return cardano_cbor_head(4, count($items)) . implode('', $items);
}
function cardano_cbor_map($pairs) {
	$out = cardano_cbor_head(5, count($pairs));
	foreach ($pairs as $k => $v) $out .= cardano_cbor_head(0, $k) . $v;
	return $out;
}

/* ------------------------------------------------------------------ *
 * The transaction.
 * ------------------------------------------------------------------ */

/**
 * The raw bytes of the transaction body, given the whole transaction.
 *
 * $txHex is what Anvil's transaction.build returns.
 */
function cardano_tx_body_bytes($txHex) {
	$tx = @hex2bin(trim($txHex));
	if ($tx === false || $tx === '') throw new RuntimeException('transaction is not hex');
	$ib = ord($tx[0]);
	if (($ib >> 5) !== 4) throw new RuntimeException('transaction is not a CBOR array');
	/* Skip the array header, then the body is the first element. */
	$ai = $ib & 0x1f;
	$p  = 1;
	if ($ai == 24) $p += 1; else if ($ai == 25) $p += 2;
	else if ($ai == 26) $p += 4; else if ($ai == 27) $p += 8;
	else if ($ai == 31) { /* indefinite array, body starts immediately */ }
	else if ($ai > 27)  throw new RuntimeException('transaction: bad array header');
	$len = cardano_cbor_len($tx, $p);
	return substr($tx, $p, $len);
}

/** The transaction id: BLAKE2b-256 of the body, hex. */
function cardano_tx_id($txHex) {
	return bin2hex(cardano_blake2b(cardano_tx_body_bytes($txHex), 32));
}

/* ------------------------------------------------------------------ *
 * Keys and witnesses.
 * ------------------------------------------------------------------ */

/**
 * A policy key pair from 32 bytes of seed.
 *
 * Deliberately a RAW Ed25519 key rather than a CIP-1852 derived one.
 * The policy key signs mints and nothing else -- it holds no funds and
 * sits on no derivation path -- so a plain seed is simpler to store, to
 * back up and to reason about, and there is nothing a wallet would need
 * to re-derive it from a mnemonic for.
 *
 * Returns array('seed','sk','vk','keyHash') with everything but seed as
 * hex. keyHash is BLAKE2b-224 of the public key, which is what a native
 * script's "sig" means.
 */
function cardano_key_from_seed($seed32) {
	if (strlen($seed32) !== 32) throw new InvalidArgumentException('seed must be 32 bytes');
	if (!cardano_sodium_ready()) throw new RuntimeException('no Ed25519 implementation available');

	if (function_exists('sodium_crypto_sign_seed_keypair')) {
		$kp = sodium_crypto_sign_seed_keypair($seed32);
		$sk = sodium_crypto_sign_secretkey($kp);
		$vk = sodium_crypto_sign_publickey($kp);
	} else {
		$kp = ParagonIE_Sodium_Compat::crypto_sign_seed_keypair($seed32);
		$sk = ParagonIE_Sodium_Compat::crypto_sign_secretkey($kp);
		$vk = ParagonIE_Sodium_Compat::crypto_sign_publickey($kp);
	}
	return array(
		'seed'    => $seed32,
		'sk'      => bin2hex($sk),
		'vk'      => bin2hex($vk),
		'keyHash' => bin2hex(cardano_blake2b($vk, 28)),
	);
}

/** A fresh seed. Uses the CSPRNG and nothing else. */
function cardano_new_seed() { return random_bytes(32); }

/**
 * Our witness over a built transaction, as the hex CBOR witness set
 * Anvil's wallet.submit expects in `signature`.
 *
 * The shape is the same one a CIP-30 wallet returns:
 *   { 0: [ [ vkey(32 bytes), signature(64 bytes) ] ] }
 * which is why the player's witness can be passed through untouched
 * alongside this one.
 */
function cardano_witness($txHex, $skHex, $vkHex) {
	$sk = @hex2bin($skHex); $vk = @hex2bin($vkHex);
	if ($sk === false || strlen($sk) !== 64) throw new RuntimeException('bad secret key');
	if ($vk === false || strlen($vk) !== 32) throw new RuntimeException('bad public key');

	$txid = cardano_blake2b(cardano_tx_body_bytes($txHex), 32);
	$sig  = cardano_sign_detached($txid, $sk);

	$vkeywitness = cardano_cbor_array(array(
		cardano_cbor_bytes($vk),
		cardano_cbor_bytes($sig),
	));
	$witnessSet = cardano_cbor_map(array(
		0 => cardano_cbor_array(array($vkeywitness)),
	));
	return bin2hex($witnessSet);
}

/* ------------------------------------------------------------------ *
 * Asset names.
 * ------------------------------------------------------------------ */

/*
 * CIP-68 puts a four-byte label on the front of the asset name, so one
 * on-chain "asset" is really a pair that share a name:
 *
 *   (100) the REFERENCE token, which carries the metadata datum
 *   (222) the USER token, the NFT a player actually holds
 *
 * The label is (0000 | label<<4 | crc8 | 0000) packed into 4 bytes --
 * a 20-bit middle with an 8-bit CRC over the label, so a malformed
 * label is detectable rather than silently a different asset.
 */
function cardano_cip68_crc8($bytes) {
	$crc = 0;
	for ($i = 0; $i < strlen($bytes); $i++) {
		$crc ^= ord($bytes[$i]);
		for ($b = 0; $b < 8; $b++) {
			$crc = ($crc & 0x80) ? ((($crc << 1) ^ 0x07) & 0xff) : (($crc << 1) & 0xff);
		}
	}
	return $crc;
}

/** The 4-byte CIP-68 label prefix, hex. 100 -> "000643b0", 222 -> "000de140". */
function cardano_cip68_label($label) {
	$label = (int) $label;
	if ($label < 1 || $label > 65535) throw new InvalidArgumentException('cip68 label out of range');
	$crc = cardano_cip68_crc8(pack('n', $label));
	/* 32 bits laid out as [0000][label:16][crc:8][0000], which is one
	   zero byte followed by label<<12 | crc<<4 in the low three. */
	$v = ((($label & 0xffff) << 12) | ($crc << 4)) & 0xffffff;
	return sprintf('00%06x', $v);
}

/** A full CIP-68 asset name (hex) for one label and one plain name. */
function cardano_cip68_asset_name($label, $plainName) {
	$hex = cardano_cip68_label($label) . bin2hex($plainName);
	/* An asset name is at most 32 bytes on chain; the label eats 4. */
	if (strlen($hex) > 64) throw new InvalidArgumentException('asset name too long for CIP-68');
	return $hex;
}

/** policyId + assetNameHex, which is how a token is addressed everywhere. */
function cardano_unit($policyId, $assetNameHex) { return strtolower($policyId . $assetNameHex); }

/* ------------------------------------------------------------------ *
 * Addresses.
 * ------------------------------------------------------------------ */

/*
 * CIP-30 HANDS BACK HEX, NOT BECH32.
 *
 * getChangeAddress() returns the raw address bytes hex-encoded, which
 * is not what an API or a human expects to see. Worse, a string test
 * like "does it start with addr_test1" silently passes nothing at all
 * on hex input -- so the network guard that is supposed to stop a
 * mainnet wallet minting on preprod would just never fire.
 *
 * The network is in the FIRST BYTE: the low nibble of the header is
 * the network id, 0 for every testnet and 1 for mainnet. That is the
 * authoritative check and it needs no decoding at all.
 */
function cardano_addr_network($addrHex) {
	$b = @hex2bin(trim($addrHex));
	if ($b === false || $b === '') return '';
	$net = ord($b[0]) & 0x0f;
	if ($net === 1) return 'mainnet';
	/*
	 * EVERY TESTNET SHARES NETWORK ID 0, so this cannot distinguish preprod
	 * from preview and does not pretend to -- it answers 'preprod' because
	 * that is the testnet this platform uses. A PREVIEW wallet therefore
	 * passes every network check on the way in and fails at Build or Submit
	 * instead, because its UTxOs do not exist on preprod. There is no fix
	 * from the address alone; admin-mint-rehearsal.php says so where someone
	 * is about to connect one.
	 */
	if ($net === 0) return 'preprod';
	return '';
}

/** The human-readable prefix an address of this kind should carry. */
function cardano_addr_prefix($addrHex) {
	$b = @hex2bin(trim($addrHex));
	if ($b === false || $b === '') return '';
	$header = ord($b[0]);
	$type   = $header >> 4;
	$net    = $header & 0x0f;
	/* Types 14 and 15 are stake addresses; everything else is a payment one. */
	$base = ($type === 14 || $type === 15) ? 'stake' : 'addr';
	return $net === 1 ? $base : $base . '_test';
}

/*
 * BECH32 (BIP-173), which is what Cardano addresses are written in.
 *
 * Implemented here rather than pulled in because it is sixty lines of
 * fully specified arithmetic with published test vectors, and because
 * the alternative is passing hex to an API and hoping.
 */
function cardano_bech32_polymod($values) {
	$gen = array(0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3);
	$chk = 1;
	foreach ($values as $v) {
		$top = $chk >> 25;
		$chk = (($chk & 0x1ffffff) << 5) ^ $v;
		for ($i = 0; $i < 5; $i++) if (($top >> $i) & 1) $chk ^= $gen[$i];
	}
	return $chk;
}

function cardano_bech32_hrp_expand($hrp) {
	$out = array();
	for ($i = 0; $i < strlen($hrp); $i++) $out[] = ord($hrp[$i]) >> 5;
	$out[] = 0;
	for ($i = 0; $i < strlen($hrp); $i++) $out[] = ord($hrp[$i]) & 31;
	return $out;
}

/** 8-bit bytes to 5-bit groups, as bech32 payloads are written. */
function cardano_convert_bits($data, $from, $to, $pad = true) {
	$acc = 0; $bits = 0; $ret = array();
	$maxv = (1 << $to) - 1;
	foreach ($data as $value) {
		if ($value < 0 || ($value >> $from) !== 0) return null;
		$acc = ($acc << $from) | $value;
		$bits += $from;
		while ($bits >= $to) { $bits -= $to; $ret[] = ($acc >> $bits) & $maxv; }
	}
	if ($pad) { if ($bits > 0) $ret[] = ($acc << ($to - $bits)) & $maxv; }
	else if ($bits >= $from || (($acc << ($to - $bits)) & $maxv)) return null;
	return $ret;
}

function cardano_bech32_encode($hrp, $bytes) {
	$charset = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
	$data = cardano_convert_bits(array_values(unpack('C*', $bytes)), 8, 5, true);
	if ($data === null) return '';
	$values = array_merge(cardano_bech32_hrp_expand($hrp), $data);
	$polymod = cardano_bech32_polymod(array_merge($values, array(0, 0, 0, 0, 0, 0))) ^ 1;
	$checksum = array();
	for ($i = 0; $i < 6; $i++) $checksum[] = ($polymod >> (5 * (5 - $i))) & 31;
	$out = $hrp . '1';
	foreach (array_merge($data, $checksum) as $d) $out .= $charset[$d];
	return $out;
}

/**
 * A CIP-30 hex address as bech32, or '' if it is not an address.
 *
 * Already-bech32 input is returned untouched, so callers can take
 * whatever a wallet or a person gives them.
 */
function cardano_addr_bech32($addr) {
	$addr = trim($addr);
	if ($addr === '') return '';
	if (preg_match('/^(addr|addr_test|stake|stake_test)1[0-9a-z]+$/', $addr)) return $addr;
	if (!preg_match('/^[0-9a-fA-F]+$/', $addr) || strlen($addr) % 2) return '';
	$prefix = cardano_addr_prefix($addr);
	if ($prefix === '') return '';
	return cardano_bech32_encode($prefix, hex2bin($addr));
}

/**
 * Bech32 back to bytes, or null if the checksum does not hold.
 *
 * Mostly here so an address can be CHECKED rather than assumed -- a
 * mistyped address that still decodes is impossible, which is the
 * whole point of the checksum. It also lets the harness prove the
 * encoder against a real address string rather than against itself.
 */
function cardano_bech32_decode($s) {
	$s = trim($s);
	if ($s === '' || strlen($s) > 200) return null;
	if (strtolower($s) !== $s && strtoupper($s) !== $s) return null;   /* no mixed case */
	$s = strtolower($s);
	$pos = strrpos($s, '1');
	if ($pos === false || $pos < 1 || $pos + 7 > strlen($s)) return null;

	$hrp  = substr($s, 0, $pos);
	$data = substr($s, $pos + 1);
	$charset = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

	$values = array();
	for ($i = 0; $i < strlen($data); $i++) {
		$v = strpos($charset, $data[$i]);
		if ($v === false) return null;
		$values[] = $v;
	}
	if (cardano_bech32_polymod(array_merge(cardano_bech32_hrp_expand($hrp), $values)) !== 1) return null;

	$payload = array_slice($values, 0, -6);
	$bytes   = cardano_convert_bits($payload, 5, 8, false);
	if ($bytes === null) return null;
	return array('hrp' => $hrp, 'bytes' => implode('', array_map('chr', $bytes)));
}

/**
 * An ENTERPRISE address for a key hash: a payment credential and no
 * staking part. Type 6 in CIP-19, so the header is 0x6<network>.
 *
 * Enterprise rather than a base address because this is for holding
 * tokens, not ADA that anyone wants to stake, and a base address would
 * mean a second key to keep for no benefit.
 */
function cardano_enterprise_address($keyHashHex, $network) {
	if (!preg_match('/^[0-9a-f]{56}$/i', $keyHashHex)) return '';
	$net    = ($network === 'mainnet') ? 1 : 0;
	$header = chr((6 << 4) | $net);
	$hrp    = $net === 1 ? 'addr' : 'addr_test';
	return cardano_bech32_encode($hrp, $header . hex2bin(strtolower($keyHashHex)));
}

/* ------------------------------------------------------------------ *
 * Policy ids.
 * ------------------------------------------------------------------ */

/*
 * A NATIVE SCRIPT, IN THE CBOR THE LEDGER DEFINES.
 *
 *   [0, keyhash]            require this key
 *   [1, [scripts]]          all of
 *   [2, [scripts]]          any of
 *   [3, n, [scripts]]       at least n of
 *   [4, slot]               invalid before
 *   [5, slot]               invalid hereafter
 *
 * Takes the same JSON shape Anvil and cardano-cli use, so one script
 * definition serves both.
 */
function cardano_native_script_cbor($s) {
	if (!is_array($s) || empty($s['type'])) throw new InvalidArgumentException('not a native script');
	switch ($s['type']) {
		case 'sig':
			if (!preg_match('/^[0-9a-f]{56}$/i', (string) ($s['keyHash'] ?? ''))) {
				throw new InvalidArgumentException('sig needs a 28-byte keyHash');
			}
			return cardano_cbor_array(array(cardano_cbor_head(0, 0),
			                                cardano_cbor_bytes(hex2bin(strtolower($s['keyHash'])))));
		case 'all': case 'any':
			$tag  = $s['type'] === 'all' ? 1 : 2;
			$subs = array();
			foreach ((array) ($s['scripts'] ?? array()) as $c) $subs[] = cardano_native_script_cbor($c);
			return cardano_cbor_array(array(cardano_cbor_head(0, $tag), cardano_cbor_array($subs)));
		case 'atLeast':
			$subs = array();
			foreach ((array) ($s['scripts'] ?? array()) as $c) $subs[] = cardano_native_script_cbor($c);
			return cardano_cbor_array(array(cardano_cbor_head(0, 3),
			                                cardano_cbor_head(0, (int) $s['required']),
			                                cardano_cbor_array($subs)));
		case 'before':   /* cardano-cli calls this invalidHereafter */
			return cardano_cbor_array(array(cardano_cbor_head(0, 5), cardano_cbor_head(0, (int) $s['slot'])));
		case 'after':    /* ...and this invalidBefore */
			return cardano_cbor_array(array(cardano_cbor_head(0, 4), cardano_cbor_head(0, (int) $s['slot'])));
	}
	throw new InvalidArgumentException('unknown native script type: ' . $s['type']);
}

/**
 * The policy id of a native script: BLAKE2b-224 of a type tag and the
 * script's CBOR.
 *
 * WHY THIS IS LOCAL AND NOT ASKED OF A SERVICE. A policy id is a hash.
 * It is not granted, it cannot be revoked, and it is identical whoever
 * computes it -- so depending on a third party for the single most
 * fundamental value in the collection was the wrong shape, and Anvil
 * refusing the call on a key with no permission toggles is what made
 * that obvious rather than merely true.
 *
 * The leading 0x00 is the script-type tag: native scripts are 0,
 * Plutus V1 is 1, V2 is 2. Hashing the CBOR without it produces a
 * plausible-looking 28 bytes that is not the policy id of anything.
 */
function cardano_policy_id($script) {
	$cbor = cardano_native_script_cbor($script);
	return bin2hex(cardano_blake2b("\x00" . $cbor, 28));
}

/*
 * CIP-14 ASSET FINGERPRINT -- asset1..., the short name the platform keys
 * nfts.asset_id on.
 *
 * NOT policy+name hex, which is what "asset id" means almost everywhere
 * else. The platform's nfts table has always stored the fingerprint, so a
 * minted Fighter inserted with policy+name would be invisible to every
 * existing query and the collection would look empty to the staking sweep.
 *
 * It is bech32 "asset" over BLAKE2b-160 of policy bytes followed by asset
 * name bytes.
 */
function cardano_asset_fingerprint($policyIdHex, $assetNameHex) {
	$raw = @hex2bin(strtolower(trim($policyIdHex)) . strtolower(trim($assetNameHex)));
	if ($raw === false) throw new InvalidArgumentException('fingerprint: not hex');
	return cardano_bech32_encode('asset', cardano_blake2b($raw, 20));
}
