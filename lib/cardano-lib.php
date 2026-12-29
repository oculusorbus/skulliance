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
