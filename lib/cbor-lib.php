<?php
/*
 * lib/cbor-lib.php -- enough CBOR to write a Cardano transaction.
 *
 * WHY A SECOND CBOR FILE. lib/cardano-lib.php has writers, and their header
 * says what they are: "Minimal CBOR writers -- only the shapes a witness set
 * needs." A witness set is a map of small integers to arrays of byte strings,
 * so those writers handle byte strings, arrays, and maps whose keys are
 * integers under 2^32. A transaction body needs more than that, and each gap
 * is a real one rather than a tidiness complaint:
 *
 *   NO 64-BIT INTEGERS. cardano_cbor_head() stops at pack('N'), four bytes.
 *   Lovelace is a uint64 and 2^32 lovelace is 4,294 ADA, so a wallet holding
 *   more than that could not have its own balance encoded. Silently: the
 *   amount would wrap, and the transaction would be wrong rather than
 *   rejected.
 *
 *   NO TEXT STRINGS. Metadata keys are text. Every trait label in a CIP-68
 *   datum is a text string.
 *
 *   NO NON-INTEGER MAP KEYS. cardano_cbor_map() writes its keys with
 *   cardano_cbor_head(0, $k), so a key is always a uint. A multiasset value
 *   is a map keyed by 28-byte policy id, and a datum's metadata is a map
 *   keyed by text.
 *
 * SO THIS FILE IS THE GENERAL ENCODER and cardano-lib keeps its specialised
 * ones, which are correct for what they do and are used by code that already
 * works. Nothing here replaces them; cardano-tx-lib.php uses these.
 *
 * CANONICAL ENCODING, ALWAYS. Every integer is written in the shortest form
 * that holds it, and every map's keys are sorted the way CBOR canonical
 * ordering requires. This is not style: a Cardano transaction is identified
 * by the BLAKE2b-256 hash of its body bytes, and the node re-serialises what
 * it receives to check it. Two encodings of the same value are two different
 * transaction ids, and the one the node computes is the one that counts.
 *
 * NOTHING IN THIS FILE PRINTS.
 */

/* ------------------------------------------------------------------ *
 * Integers.
 * ------------------------------------------------------------------ */

/**
 * A CBOR head: major type and argument, in the shortest form that fits.
 *
 * PHP's int is 64-bit signed on every platform this runs on, so a lovelace
 * amount up to 2^63-1 is exact. Anything above that is not a number this
 * platform will ever hold -- the total supply is 45e15 lovelace, which is
 * under 2^56 -- so it is refused rather than silently truncated.
 */
function cbor_head($major, $n) {
	if ($n < 0) throw new InvalidArgumentException('cbor: negative argument');
	if ($n < 24)          return chr(($major << 5) | $n);
	if ($n < 0x100)       return chr(($major << 5) | 24) . chr($n);
	if ($n < 0x10000)     return chr(($major << 5) | 25) . pack('n', $n);
	if ($n < 0x100000000) return chr(($major << 5) | 26) . pack('N', $n);
	/* pack('J') is 64-bit big-endian, and is why this file exists. */
	return chr(($major << 5) | 27) . pack('J', $n);
}

/** An unsigned integer. */
function cbor_uint($n) { return cbor_head(0, (int) $n); }

/**
 * A signed integer. Negatives are major type 1 encoding -1-n, which is how
 * CBOR avoids a sign bit.
 */
function cbor_int($n) {
	$n = (int) $n;
	return $n >= 0 ? cbor_head(0, $n) : cbor_head(1, -1 - $n);
}

/* ------------------------------------------------------------------ *
 * Strings, arrays, maps.
 * ------------------------------------------------------------------ */

/** A byte string. */
function cbor_bytes($s) { return cbor_head(2, strlen($s)) . $s; }

/** A byte string given as hex, which is how most Cardano values arrive. */
function cbor_hex($hex) {
	$b = @hex2bin((string) $hex);
	if ($b === false) throw new InvalidArgumentException('cbor: not hex');
	return cbor_bytes($b);
}

/** A UTF-8 text string. */
function cbor_text($s) { return cbor_head(3, strlen((string) $s)) . (string) $s; }

/** A definite-length array of already-encoded items. */
function cbor_array($items) {
	$items = array_values((array) $items);
	return cbor_head(4, count($items)) . implode('', $items);
}

/**
 * A definite-length map, from already-encoded key => already-encoded value
 * pairs given as a list of two-element arrays.
 *
 * SORTED, because canonical CBOR orders map keys by their encoded bytes:
 * shorter first, then bytewise. The node re-serialises the body to compute
 * the transaction id, so an unsorted map is a different id from the one we
 * signed -- which surfaces as "invalid witness", a message that sends you
 * looking at the key.
 *
 * Takes encoded keys rather than raw ones so a caller can use any key type,
 * and sorts on exactly the bytes that will be written.
 */
function cbor_map($pairs) {
	$pairs = array_values((array) $pairs);
	usort($pairs, function ($a, $b) {
		if (strlen($a[0]) !== strlen($b[0])) return strlen($a[0]) - strlen($b[0]);
		return strcmp($a[0], $b[0]);
	});
	$out = cbor_head(5, count($pairs));
	foreach ($pairs as $p) $out .= $p[0] . $p[1];
	return $out;
}

/**
 * A map whose keys are small unsigned integers, which is the shape of a
 * transaction body, a witness set and an output. Takes key => encoded value
 * and sorts numerically, which for uints under 24 is the same order
 * canonical CBOR wants.
 */
function cbor_uint_map($pairs) {
	$out = array();
	foreach ($pairs as $k => $v) $out[] = array(cbor_uint($k), $v);
	return cbor_map($out);
}

/* ------------------------------------------------------------------ *
 * Tags and simple values.
 * ------------------------------------------------------------------ */

/** A tagged value, major type 6. Tag 24 wraps CBOR-in-a-byte-string. */
function cbor_tag($tag, $encoded) { return cbor_head(6, (int) $tag) . $encoded; }

/**
 * A Plutus constructor, which is how a CIP-68 datum is shaped.
 *
 * Constructors 0..6 are tags 121..127, 7..127 are 1280.., and anything
 * beyond uses tag 102 with the index written out. CIP-68 only ever uses
 * constructor 0, but writing the rule down costs nothing and stops the next
 * person assuming 121 is a magic number.
 */
function cbor_constr($index, $fields) {
	$index = (int) $index;
	$body  = cbor_array($fields);
	if ($index <= 6)   return cbor_tag(121 + $index, $body);
	if ($index <= 127) return cbor_tag(1280 + $index - 7, $body);
	return cbor_tag(102, cbor_array(array(cbor_uint($index), $body)));
}

/** true, false and null, for completeness of the simple values we might meet. */
function cbor_bool($b) { return chr((7 << 5) | ($b ? 21 : 20)); }
function cbor_null()   { return chr((7 << 5) | 22); }

/* ------------------------------------------------------------------ *
 * Reading.
 *
 * Only as much as is needed to take apart what a WALLET hands us: CIP-30
 * returns UTxOs as CBOR, and we have to know what is in them before we can
 * spend them. lib/cardano-lib.php's cardano_cbor_len() walks a value to find
 * its length; this decodes one into PHP values.
 * ------------------------------------------------------------------ */

/**
 * Decode one CBOR value at $i, advancing $i past it.
 *
 * Byte strings come back as hex, because every Cardano identifier we then
 * compare or re-encode is handled as hex everywhere else in this codebase,
 * and a raw binary string in a var_dump is unreadable when something is
 * wrong. Maps come back as a list of array(key, value) pairs rather than a
 * PHP array, because CBOR map keys can be byte strings and PHP array keys
 * cannot.
 */
function cbor_decode($b, &$i) {
	if ($i >= strlen($b)) throw new RuntimeException('cbor: ran off the end');
	$ib    = ord($b[$i++]);
	$major = $ib >> 5;
	$ai    = $ib & 0x1f;

	$n = 0;
	if ($ai < 24)       $n = $ai;
	else if ($ai == 24) $n = ord($b[$i++]);
	else if ($ai == 25) { $n = unpack('n', substr($b, $i, 2))[1]; $i += 2; }
	else if ($ai == 26) { $n = unpack('N', substr($b, $i, 4))[1]; $i += 4; }
	else if ($ai == 27) { $n = unpack('J', substr($b, $i, 8))[1]; $i += 8; }
	else if ($ai == 31) $n = -1;                       /* indefinite length */
	else throw new RuntimeException('cbor: reserved additional info ' . $ai);

	switch ($major) {
		case 0: return $n;
		case 1: return -1 - $n;
		case 2:
			if ($n < 0) return bin2hex(cbor_decode_indefinite_string($b, $i));
			$s = substr($b, $i, $n); $i += $n; return bin2hex($s);
		case 3:
			if ($n < 0) return cbor_decode_indefinite_string($b, $i);
			$s = substr($b, $i, $n); $i += $n; return $s;
		case 4:
			$out = array();
			if ($n < 0) { while (!cbor_at_break($b, $i)) $out[] = cbor_decode($b, $i); $i++; return $out; }
			for ($k = 0; $k < $n; $k++) $out[] = cbor_decode($b, $i);
			return $out;
		case 5:
			$out = array();
			if ($n < 0) {
				while (!cbor_at_break($b, $i)) { $k = cbor_decode($b, $i); $out[] = array($k, cbor_decode($b, $i)); }
				$i++; return $out;
			}
			for ($k = 0; $k < $n; $k++) { $kk = cbor_decode($b, $i); $out[] = array($kk, cbor_decode($b, $i)); }
			return $out;
		case 6:
			/* The tag number matters to us only for 24 and the constr range,
			   and both are handled by the caller -- so the value is returned
			   with its tag beside it rather than unwrapped and forgotten. */
			return array('_tag' => $n, 'value' => cbor_decode($b, $i));
		case 7:
			if ($ai == 20) return false;
			if ($ai == 21) return true;
			if ($ai == 22) return null;
			if ($ai == 31) throw new RuntimeException('cbor: unexpected break');
			return $n;
	}
	throw new RuntimeException('cbor: unhandled major type ' . $major);
}

function cbor_at_break($b, $i) { return $i < strlen($b) && ord($b[$i]) === 0xff; }

/** An indefinite-length string is its definite chunks, concatenated. */
function cbor_decode_indefinite_string($b, &$i) {
	$out = '';
	while (!cbor_at_break($b, $i)) {
		$chunk = cbor_decode($b, $i);
		/* chunks of a byte string come back hex from the case above */
		$out .= ctype_xdigit($chunk) && strlen($chunk) % 2 === 0 ? hex2bin($chunk) : $chunk;
	}
	$i++;
	return $out;
}

/** Decode a whole hex string, and insist nothing is left over. */
function cbor_decode_hex($hex) {
	$b = @hex2bin(trim((string) $hex));
	if ($b === false || $b === '') throw new InvalidArgumentException('cbor: not hex');
	$i = 0;
	$v = cbor_decode($b, $i);
	if ($i !== strlen($b)) throw new RuntimeException('cbor: trailing bytes after the value');
	return $v;
}
