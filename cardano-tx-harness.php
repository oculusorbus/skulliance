<?php
/*
 * cardano-tx-harness.php -- CLI only.
 *
 * THE ANVIL-FREE MINT, CHECKED WITHOUT A NODE.
 *
 * This is the half of the build that can be wrong while looking right. A
 * transaction that is malformed gets rejected and you find out; a transaction
 * that is well-formed and WRONG gets accepted, and the money is gone. So the
 * checks here are mostly arithmetic rather than shape:
 *
 *   VALUE IS CONSERVED. Inputs must equal outputs plus fee, exactly. Anything
 *   left unaccounted for is taken by the node as additional fee, silently --
 *   so a bug here does not fail, it just costs whatever it costs.
 *
 *   ASSETS ARE NEVER LEFT BEHIND. A chosen input may carry someone's other
 *   NFTs. Anything not placed in an output is DESTROYED by the ledger. This
 *   is the most expensive mistake available in the builder and it has no
 *   error message at all.
 *
 *   THE FEE MATCHES THE SIZE under the live formula, and is not generously
 *   over it -- "enough" means the difference is donated on every mint.
 *
 *   MIN-ADA IS SOLVED, not guessed, and the output carrying a datum needs
 *   more than the one that does not.
 *
 * Params and tip are STUBBED so the result is deterministic, with one live
 * check that Koios still answers -- a frozen fee rate is a test that passes
 * while the chain moves on.
 *
 * Usage: php cardano-tx-harness.php [--live]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/lib/cardano-tx-lib.php';

$fail = 0;
function ok($cond, $what) { global $fail; if (!$cond) { $fail++; echo "  FAIL  $what\n"; } }

/** Does any output of this transaction carry this unit (policy . nameHex)? */
function ctx_test_has_asset($txHex, $unit) {
	$policy = substr($unit, 0, 56);
	$name   = substr($unit, 56);
	$tx     = cbor_decode_hex($txHex);
	$body   = array();
	foreach ((array) $tx[0] as $pair) if (is_array($pair) && count($pair) === 2) $body[$pair[0]] = $pair[1];
	foreach ((array) ($body[1] ?? array()) as $out) {
		$m = array();
		foreach ((array) $out as $pair) if (is_array($pair) && count($pair) === 2) $m[$pair[0]] = $pair[1];
		$v = $m[1] ?? null;
		if (!is_array($v)) continue;
		foreach ((array) ($v[1] ?? array()) as $byPolicy) {
			if (!is_array($byPolicy) || (string) $byPolicy[0] !== $policy) continue;
			foreach ((array) $byPolicy[1] as $byName) {
				if ((string) $byName[0] === $name && (int) $byName[1] > 0) return true;
			}
		}
	}
	return false;
}

/* The live values at the time of writing, used as the stub so the numbers
   below are real ones rather than invented. */
$P = array('ok' => true, 'min_fee_a' => 44, 'min_fee_b' => 155381,
           'max_tx_size' => 16384, 'utxo_cost' => 4310, 'epoch' => 334);

$POLICY  = str_repeat('ab', 28);
$ADDR    = '00' . str_repeat('11', 28) . str_repeat('22', 28);   /* base address, 57 bytes */
$REFADDR = '60' . str_repeat('33', 28);                          /* enterprise, 29 bytes */

/* A CIP-30 UTxO, encoded the way a wallet hands one over. */
function utxo($hashByte, $index, $addrHex, $lovelace, $assets = array()) {
	$in  = cbor_array(array(cbor_hex(str_repeat($hashByte, 32)), cbor_uint($index)));
	$out = cbor_uint_map(array(0 => cbor_hex($addrHex), 1 => ctx_value($lovelace, $assets)));
	return bin2hex(cbor_array(array($in, $out)));
}

/* ---------------------------------------------------------------------------
 * The datum.
 * ------------------------------------------------------------------------- */
echo "the CIP-68 datum\n";
$meta = array('name' => 'Red Reaper', 'image' => 'ipfs://QmcTom', 'mediaType' => 'image/png',
              'Weapon Front' => 'Annihilation Belt');
$d = ctx_cip68_datum($meta);
$hex = bin2hex($d);
ok(strpos($hex, 'd879') === 0, 'the datum is not constructor 0 (tag 121), which is what CIP-68 requires');

/*
 * KEYS ARE BYTE STRINGS, NOT TEXT STRINGS. The detail that breaks a first
 * implementation: they print identically and differ by one bit in the major
 * type, and a reader expecting 0x4x will not find 0x6x.
 */
ok(strpos($hex, bin2hex(cbor_bytes('name'))) !== false,
   'the key "name" is not encoded as a BYTE string, so a CIP-68 reader will not find it');
ok(strpos($hex, bin2hex(cbor_text('name'))) === false,
   'the key "name" is encoded as a TEXT string -- CIP-68 says bytes');
ok(strpos($hex, bin2hex(cbor_bytes('Annihilation Belt'))) !== false,
   'a trait value is not a byte string');
$dec = cbor_decode_hex($hex);
ok(is_array($dec) && ($dec['_tag'] ?? 0) === 121, 'the datum does not decode as tag 121');
/*
 * THREE FIELDS. CIP-68 is #6.121([metadata, version, extra_plutus_data]) and
 * the third is part of the shape even when empty. We wrote two until the
 * first preprod mint was compared against Apprentices -- live on mainnet,
 * CIP-68, three fields with an empty constr 0 as the third.
 */
ok(is_array($dec['value'] ?? null) && count($dec['value']) === 3,
   'the datum is not [metadata, version, extra] -- a reader destructuring three finds two');
ok(($dec['value'][1] ?? null) === 1, 'the datum version is not 1');
ok(is_array($dec['value'][2] ?? null) && ($dec['value'][2]['_tag'] ?? 0) === 121
   && $dec['value'][2]['value'] === array(),
   'the third field is not an empty constructor, which is what the spec and Apprentices use');

/* Long values chunk at 64 bytes, which is the Plutus byte-string limit. */
$long = str_repeat('x', 100);
$lv   = bin2hex(ctx_datum_value($long));
ok(strpos($lv, '82') === 0, 'a value over 64 bytes is not split into chunks, so the datum is invalid');
ok(strlen(ctx_datum_bytes(str_repeat('y', 64))) === 64 + 2,
   'exactly 64 bytes should still be a single byte string');

/*
 * AND A CHUNK NEVER CUTS A CHARACTER IN HALF. str_split() counts bytes, so a
 * two-byte character straddling byte 64 was split and BOTH chunks became
 * invalid UTF-8 -- mojibake in any viewer that decodes a chunk at a time.
 * The collection already has DOOM Mask with two multi-byte characters and a
 * Fighter name may be 48 of them.
 */
foreach (array(
	'a two-byte character across the boundary' => str_repeat('a', 63) . str_repeat("\xc3\x98", 5),
	'all multi-byte'                           => str_repeat("D\xc3\x98\xc3\x98M ", 10),
	'plain ASCII well over the limit'          => str_repeat('x', 200),
) as $what => $str) {
	$chunks = cbor_decode_hex(bin2hex(ctx_datum_value($str)));
	ok(is_array($chunks), "$what did not chunk at all");
	$rejoined = '';
	foreach ((array) $chunks as $c) {
		$raw = hex2bin($c);
		$rejoined .= $raw;
		ok(strlen($raw) <= 64, "$what produced a chunk over the 64-byte Plutus limit");
		ok(!function_exists('mb_check_encoding') || mb_check_encoding($raw, 'UTF-8'),
		   "$what cut a character in half -- the chunk is not valid UTF-8 on its own");
	}
	ok($rejoined === $str, "$what does not rejoin to the original string");
}

/* ---------------------------------------------------------------------------
 * Min-ADA.
 * ------------------------------------------------------------------------- */
echo "\nmin-ADA\n";
$refUnit  = $POLICY . cardano_cip68_asset_name(100, 'DHC2F449');
$userUnit = $POLICY . cardano_cip68_asset_name(222, 'DHC2F449');

$refMin  = ctx_min_utxo_for($REFADDR, array($refUnit => 1), $d, $P['utxo_cost']);
$userMin = ctx_min_utxo_for($ADDR,    array($userUnit => 1), '', $P['utxo_cost']);
$bareMin = ctx_min_utxo_for($ADDR,    array(), '', $P['utxo_cost']);

ok($bareMin >= 850000 && $bareMin <= 1100000,
   "a bare output's min-ADA is $bareMin, which is outside the ~0.86-1.1 ADA the live parameters give");
ok($userMin > $bareMin, 'an output carrying a token does not need more than an empty one');
ok($refMin  > $userMin, 'the output carrying the DATUM does not need more than the one without it');
ok($refMin < 10000000, "the datum output wants $refMin lovelace, which is more than 10 ADA -- "
                     . 'the metadata is too large or the min-ADA solver is diverging');

/* The solver must reach a fixed point, not merely stop after 8 passes. */
$enc = ctx_output($REFADDR, $refMin, array($refUnit => 1), $d);
ok(ctx_min_utxo($enc, $P['utxo_cost']) <= $refMin,
   'the solved min-ADA does not actually satisfy the rule it solves');

printf("  bare %s, +token %s, +token+datum %s\n", ctx_ada($bareMin), ctx_ada($userMin), ctx_ada($refMin));

/* ---------------------------------------------------------------------------
 * A whole mint.
 * ------------------------------------------------------------------------- */
echo "\nbuilding a mint\n";
$cfg = array(
	'network'        => 'preprod',
	'params'         => $P,
	'tip_slot'       => 100000000,
	'policy_id'      => $POLICY,
	'policy_script'  => array('type' => 'all', 'scripts' => array(
	                      array('type' => 'sig', 'keyHash' => str_repeat('cd', 28)))),
	'asset_name'     => 'DHC2F449',
	'metadata'       => $meta,
	'ref_address'    => $REFADDR,
	'player_address' => $ADDR,
	'change_address' => $ADDR,
	'utxos'          => array(utxo('aa', 0, $ADDR, 20000000)),
);
$b = ctx_build_mint($cfg);
ok(!empty($b['ok']), 'the build failed: ' . ($b['error'] ?? ''));

if (!empty($b['ok'])) {
	printf("  %d bytes, fee %s, change %s, %d input(s)\n",
	       strlen($b['transaction']) / 2, ctx_ada($b['fee']), ctx_ada($b['change']), $b['inputs']);

	/* THE FEE MATCHES THE SIZE, and is not padded. */
	$size = strlen(hex2bin($b['transaction']));
	$need = ctx_fee($size, $P);
	ok($b['fee'] >= $need, "the fee {$b['fee']} is BELOW what the size requires ($need) -- the node will refuse it");
	ok($b['fee'] - $need < 2000, "the fee {$b['fee']} is " . ($b['fee'] - $need)
	                           . " lovelace over what the size requires, which is donated on every mint");

	/* VALUE IS CONSERVED. The whole point. */
	ok(20000000 === $b['ref_min'] + $b['user_min'] + $b['fee'] + $b['change'],
	   sprintf('value is NOT conserved: in 20000000, out %d + %d + fee %d + change %d = %d',
	           $b['ref_min'], $b['user_min'], $b['fee'], $b['change'],
	           $b['ref_min'] + $b['user_min'] + $b['fee'] + $b['change']));

	/* The id is the hash of the body, which is what everyone signs. */
	ok($b['tx_id'] === bin2hex(cardano_blake2b(hex2bin($b['body']), 32)),
	   'the reported transaction id is not the hash of the body bytes');
	ok(cardano_tx_id($b['transaction']) === $b['tx_id'],
	   'the id read back out of the finished transaction disagrees with the one reported');

	/* Shape, read back rather than asserted from what we wrote. */
	$tx = cbor_decode_hex($b['transaction']);
	ok(is_array($tx) && count($tx) === 4, 'a transaction is [body, witnesses, is_valid, auxiliary]');
	ok(($tx[2] ?? null) === true, 'is_valid is not true');
	$body = array();
	foreach ((array) $tx[0] as $pair) if (is_array($pair) && count($pair) === 2) $body[$pair[0]] = $pair[1];
	ok(isset($body[0]) && count($body[0]) === 1, 'the body does not carry exactly the one input chosen');
	ok(isset($body[1]) && count($body[1]) === 3, 'the body does not carry three outputs (ref, player, change)');
	ok(isset($body[9]), 'the body carries no mint field');
	ok(isset($body[3]), 'the body carries no ttl, so the transaction never expires');

	/* BOTH tokens are minted, exactly one each. */
	$minted = array();
	foreach ((array) $body[9] as $byPolicy) {
		foreach ((array) $byPolicy[1] as $byName) $minted[$byName[0]] = $byName[1];
	}
	ok(count($minted) === 2, 'the mint field does not contain exactly two assets');
	ok(($minted[cardano_cip68_asset_name(100, 'DHC2F449')] ?? 0) === 1, 'the (100) reference token is not minted');
	ok(($minted[cardano_cip68_asset_name(222, 'DHC2F449')] ?? 0) === 1, 'the (222) user token is not minted');

	/* The datum rides on the REFERENCE output, which is the whole of CIP-68. */
	$withDatum = 0;
	foreach ((array) $body[1] as $out) {
		foreach ((array) $out as $pair) if (is_array($pair) && $pair[0] === 2) $withDatum++;
	}
	ok($withDatum === 1, "expected exactly one output with an inline datum, found $withDatum");
}

/* ---------------------------------------------------------------------------
 * The expensive mistake.
 * ------------------------------------------------------------------------- */
echo "\nassets on a spent input are never destroyed\n";
$other = str_repeat('ee', 28) . bin2hex('SomeOtherNFT');
$cfg2  = $cfg;
$cfg2['utxos'] = array(utxo('bb', 1, $ADDR, 20000000, array($other => 1)));
$b2 = ctx_build_mint($cfg2);
ok(!empty($b2['ok']), 'the build failed with a carried asset: ' . ($b2['error'] ?? ''));
if (!empty($b2['ok'])) {
	/*
	 * DECODED, NOT GREPPED. The first version of this looked for the unit
	 * string -- policy id followed by asset name -- in the transaction hex,
	 * and failed on a transaction that was perfectly correct: in CBOR the
	 * policy and the name are two separate byte strings with a header
	 * between them, so they are never adjacent. A check that fails on
	 * working code is worse than no check, because the next person deletes
	 * it rather than the bug.
	 */
	ok(ctx_test_has_asset($b2['transaction'], $other),
	   'an unrelated NFT on the spent input does NOT appear in any output -- the ledger would '
	 . 'destroy it, with no error and no way back');
	ok(!ctx_test_has_asset($b2['transaction'], $POLICY . 'deadbeef'),
	   'the asset search finds something that was never there, so the check above proves nothing');
}

/* And when there is not enough to cover it, it must refuse rather than
   quietly dropping the change output that the asset needs to live in. */
$cfg3 = $cfg;
$cfg3['utxos'] = array(utxo('cc', 0, $ADDR, 3000000, array($other => 1)));
$b3 = ctx_build_mint($cfg3);
ok(empty($b3['ok']), 'a wallet too poor to give the carried asset a home should be refused, not built');

echo "\nnot enough ADA\n";
$cfg4 = $cfg;
$cfg4['utxos'] = array(utxo('dd', 0, $ADDR, 2000000));
$b4 = ctx_build_mint($cfg4);
ok(empty($b4['ok']), 'a wallet with 2 ADA should not be able to build this mint');
ok(strpos((string) ($b4['error'] ?? ''), 'ADA') !== false,
   'the refusal does not say the wallet is short of ADA: ' . ($b4['error'] ?? ''));

echo "\nmany small UTxOs\n";
$many = array();
for ($i = 0; $i < 12; $i++) $many[] = utxo('0' . ($i % 10), $i, $ADDR, 1800000);
$cfg5 = $cfg; $cfg5['utxos'] = $many;
$b5 = ctx_build_mint($cfg5);
ok(!empty($b5['ok']), 'could not build from many small UTxOs: ' . ($b5['error'] ?? ''));
if (!empty($b5['ok'])) {
	ok($b5['inputs'] > 1, 'expected several inputs to be needed');
	$in = $b5['inputs'] * 1800000;
	ok($in === $b5['ref_min'] + $b5['user_min'] + $b5['fee'] + $b5['change'],
	   'value is not conserved across a multi-input selection');
	printf("  %d inputs, fee %s\n", $b5['inputs'], ctx_ada($b5['fee']));
}

/* ---------------------------------------------------------------------------
 * Determinism, and the live check.
 * ------------------------------------------------------------------------- */
echo "\naddresses in either spelling, and no exceptions\n";
/*
 * THE FIRST REAL BUILD DIED HERE. ajax/mint-build.php normalises the player's
 * address to bech32 before calling, because that is what Anvil wanted, while
 * this builder was written for the hex CIP-30 returns. "cbor: not hex" came
 * out as an uncaught PHP fatal and reached the browser as an HTML page where
 * JSON was expected -- so the visible symptom was a JSON parse error that
 * mentioned neither addresses nor CBOR.
 */
$bech = cardano_addr_bech32($ADDR);
ok($bech !== '', 'could not produce a bech32 address to test with');
ok(ctx_address_hex($bech) === strtolower($ADDR), 'bech32 does not convert back to the same hex');
ok(ctx_address_hex($ADDR) === strtolower($ADDR), 'hex should pass through unchanged');
ok(ctx_address_hex('') === '' && ctx_address_hex('nonsense') === '', 'rubbish should convert to nothing');

$cfgB = $cfg;
$cfgB['player_address'] = $bech;
$cfgB['change_address'] = $bech;
$cfgB['ref_address']    = cardano_addr_bech32($REFADDR);
$bB = ctx_build_mint($cfgB);
ok(!empty($bB['ok']), 'a build with BECH32 addresses failed: ' . ($bB['error'] ?? ''));
ok(!empty($bB['ok']) && $bB['transaction'] === $b['transaction'],
   'the same addresses in bech32 and hex produce different transactions');

/* And nothing throws out of the builder, whatever it is handed. */
foreach (array(
	'a bad address'   => array('player_address' => 'addr_test1nonsense'),
	'an empty policy' => array('policy_id' => ''),
	'rubbish utxos'   => array('utxos' => array('zzzz', '')),
	'no metadata'     => array('metadata' => array()),
) as $what => $override) {
	$c = array_merge($cfg, $override);
	$threw = false;
	try { $r = ctx_build_mint($c); } catch (Throwable $e) { $threw = true; }
	ok(!$threw, "ctx_build_mint() threw on $what -- an ajax endpoint would answer HTML, not JSON");
	ok(isset($r['ok']), "ctx_build_mint() returned nothing usable for $what");
}

echo "\nreading a datum back\n";
/*
 * THE AUTHORITATIVE VIEW. Wallets disagree about CIP-68 -- Eternl decodes the
 * byte strings to text, Lace prints their raw CBOR as hex -- so neither is
 * evidence about whether a token is correct. The decoder is, and it is the
 * exact inverse of the writer.
 */
$rt = array('name' => 'Skulliance', 'Arms' => 'Silver Cyborg',
            'Effects 1' => "XLON's Code Attack", 'Headgear' => "D\xc3\x98\xc3\x98M Mask",
            'image' => 'ipfs://QmcTomAfFcGbJSQk8FWsC24S1mAZUDu5gT1dLFgL1YbGn6');
$back = ctx_decode_cip68_datum(bin2hex(ctx_cip68_datum($rt)));
ok(!empty($back['ok']), 'a datum we just wrote does not decode: ' . ($back['error'] ?? ''));
$a1 = $rt; $b1 = $back['metadata'] ?? array(); ksort($a1); ksort($b1);
ok($a1 === $b1, 'the datum does not round-trip through the decoder');
ok(($back['version'] ?? null) === 1 && ($back['fields'] ?? 0) === 3,
   'the decoder reports the wrong version or field count');

/* A long value chunks on the way in and must rejoin on the way out. */
$long = str_repeat('Reaper ', 20);
$lr   = ctx_decode_cip68_datum(bin2hex(ctx_cip68_datum(array('d' => $long))));
ok(($lr['metadata']['d'] ?? '') === $long, 'a chunked value does not rejoin when decoded');

/* Binary that is not text stays hex rather than being mangled into
   nonsense -- Apprentices stores a DNA hash exactly like that. */
$bin = ctx_decode_cip68_datum(bin2hex(ctx_cip68_datum(array('dna' => "\x00\x01\x02\xff"))));
ok(($bin['metadata']['dna'] ?? '') === '000102ff',
   'binary that is not valid text was mangled instead of being left as hex');

/* And it refuses what is not a CIP-68 datum, rather than inventing one. */
$bad = ctx_decode_cip68_datum(bin2hex(cbor_array(array(cbor_uint(1)))));
ok(empty($bad['ok']), 'a plain array decoded as if it were a CIP-68 datum');

echo "\ndeterminism\n";
$again = ctx_build_mint($cfg);
ok(!empty($again['ok']) && $again['transaction'] === $b['transaction'],
   'the same inputs produce a DIFFERENT transaction, so the bytes depend on something unstated');

echo "\nnothing in the libraries prints\n";
foreach (array('lib/cbor-lib.php', 'lib/cardano-tx-lib.php') as $f) {
	$src = (string) file_get_contents(__DIR__ . '/' . $f);
	$src = preg_replace('!/\*.*?\*/!s', '', $src);
	$n = preg_match_all('/\b(echo|print|var_dump|printf|print_r)\s*\(?/', $src);
	ok($n === 0, "$f prints $n time(s) -- it is loaded by ajax endpoints that answer JSON");
	ok(strpos($src, 'curl_close') === false,
	   "$f calls curl_close(), which is deprecated in PHP 8.5 and PRINTS, corrupting a JSON response");
}

if (in_array('--live', $argv, true)) {
	echo "\nlive: Koios answers on both networks\n";
	foreach (array('preprod', 'mainnet') as $net) {
		$lp = ctx_params($net);
		ok(!empty($lp['ok']), "$net protocol parameters: " . ($lp['error'] ?? ''));
		if (!empty($lp['ok'])) {
			ok($lp['min_fee_a'] > 0 && $lp['min_fee_b'] > 0, "$net returned a zero fee rate");
			ok($lp['utxo_cost'] > 0, "$net returned a zero utxo cost");
			ok(ctx_tip_slot($net) > 0, "$net has no chain tip");
			printf("  %-8s epoch %d, fee %d/%d, utxo cost %d\n",
			       $net, $lp['epoch'], $lp['min_fee_a'], $lp['min_fee_b'], $lp['utxo_cost']);
		}
	}
} else {
	echo "\n  (run with --live to check Koios as well)\n";
}

echo "\n" . ($fail ? "FAILED: $fail check(s)\n" : "all transaction checks passed\n");
exit($fail ? 1 : 0);
