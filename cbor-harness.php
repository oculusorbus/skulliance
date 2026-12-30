<?php
/*
 * cbor-harness.php -- CLI only.
 *
 * WHY THIS IS THE FIRST THING WRITTEN AND THE MOST THOROUGH.
 *
 * Everything in the Anvil-free mint path sits on this encoder. A transaction
 * is identified by the BLAKE2b-256 hash of its body BYTES, and the node
 * re-serialises what it receives to check that hash -- so an encoding that is
 * merely valid, rather than canonical and exact, produces a different
 * transaction id from the one we signed. The node then reports "invalid
 * witness", which reads as a key problem and is not one. That failure costs
 * an afternoon every time, and it is invisible until a real node sees it.
 *
 * So the encoder is checked against the RFC 8949 Appendix A vectors, which
 * are the published ground truth, rather than against my own expectations.
 *
 * Usage: php cbor-harness.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/lib/cbor-lib.php';
require_once __DIR__ . '/lib/cardano-lib.php';

$fail = 0;
function ok($cond, $what) { global $fail; if (!$cond) { $fail++; echo "  FAIL  $what\n"; } }
function enc($got, $wantHex, $what) {
	global $fail;
	$g = bin2hex($got);
	if ($g !== strtolower($wantHex)) { $fail++; echo "  FAIL  $what: got $g, want $wantHex\n"; }
}

/* ---------------------------------------------------------------------------
 * RFC 8949 Appendix A, the published vectors.
 * ------------------------------------------------------------------------- */
echo "unsigned integers (RFC 8949 A)\n";
foreach (array(
	0 => '00', 1 => '01', 10 => '0a', 23 => '17', 24 => '1818', 25 => '1819',
	100 => '1864', 1000 => '1903e8', 1000000 => '1a000f4240',
	1000000000000 => '1b000000e8d4a51000',
) as $n => $hex) enc(cbor_uint($n), $hex, "uint $n");

/* THE BOUNDARIES, which is where a shortest-form encoder goes wrong. Each
   pair straddles a width change: the first must still fit the smaller form
   and the second must grow. */
foreach (array(
	23 => '17', 24 => '1818', 255 => '18ff', 256 => '190100',
	65535 => '19ffff', 65536 => '1a00010000',
	4294967295 => '1affffffff', 4294967296 => '1b0000000100000000',
) as $n => $hex) enc(cbor_uint($n), $hex, "boundary $n");

/*
 * THE REASON THIS FILE EXISTS, stated as a check. lib/cardano-lib.php's
 * writer stops at pack('N'), so 2^32 lovelace -- 4,294 ADA -- was the most it
 * could express, and it wrapped rather than failing. A wallet holding more
 * than that is ordinary.
 */
enc(cbor_uint(5000 * 1000000), '1b000000012a05f200', '5000 ADA in lovelace');
ok(bin2hex(cbor_uint(4294967296)) !== bin2hex(cardano_cbor_head(0, 4294967296)),
   'the new encoder agrees with the old one above 2^32, so the old one did not actually overflow '
 . '-- re-check which writer the transaction builder uses');

echo "\nnegative integers\n";
foreach (array(-1 => '20', -10 => '29', -100 => '3863', -1000 => '3903e7') as $n => $hex)
	enc(cbor_int($n), $hex, "int $n");
enc(cbor_int(0), '00', 'int 0 is a uint');
enc(cbor_int(1000000), '1a000f4240', 'positive int uses major 0');

echo "\nstrings\n";
enc(cbor_text(''),      '60',         'empty text');
enc(cbor_text('a'),     '6161',       '"a"');
enc(cbor_text('IETF'),  '6449455446', '"IETF"');
enc(cbor_text('"\\'),   '62225c',     'escapes are not special to CBOR');
enc(cbor_bytes(''),             '40',         'empty bytes');
enc(cbor_bytes("\x01\x02\x03\x04"), '4401020304', 'h\'01020304\'');
enc(cbor_hex('01020304'),       '4401020304', 'the hex helper agrees');
/* A trait name with an apostrophe and a non-ASCII character -- both are in
   the collection (XLON's Code Attack, DOOM Mask) and both are just bytes. */
enc(cbor_text("XLON's"), '66584c4f4e2773', 'an apostrophe is one byte');
ok(strlen(cbor_text('DØØM')) === 1 + strlen('DØØM'), 'a multi-byte character is counted in BYTES, not characters');

echo "\narrays and maps\n";
enc(cbor_array(array()), '80', 'empty array');
enc(cbor_array(array(cbor_uint(1), cbor_uint(2), cbor_uint(3))), '83010203', '[1,2,3]');
enc(cbor_map(array()), 'a0', 'empty map');
enc(cbor_uint_map(array(1 => cbor_uint(2), 3 => cbor_uint(4))), 'a201020304', '{1:2,3:4}');
enc(cbor_map(array(array(cbor_text('a'), cbor_uint(1)), array(cbor_text('b'), cbor_array(array(cbor_uint(2), cbor_uint(3)))))),
    'a26161016162820203', '{"a":1,"b":[2,3]}');

/*
 * CANONICAL ORDERING IS NOT COSMETIC. Keys sort by encoded length first, then
 * bytewise. Handing the pairs in backwards must produce the same bytes as
 * handing them in forwards, or the transaction id depends on the order a PHP
 * array happened to be built in.
 */
$fwd = cbor_uint_map(array(0 => cbor_uint(10), 1 => cbor_uint(20), 2 => cbor_uint(30)));
$rev = cbor_uint_map(array(2 => cbor_uint(30), 0 => cbor_uint(10), 1 => cbor_uint(20)));
ok($fwd === $rev, 'map key order depends on insertion order, so the transaction id would too');
enc($fwd, 'a3000a011402181e', 'the sorted form is the canonical one');

/* Length before bytes: a one-byte key sorts before a two-byte key even when
   its value is numerically larger. */
$m = cbor_map(array(array(cbor_text('aa'), cbor_uint(1)), array(cbor_text('z'), cbor_uint(2))));
enc($m, 'a2617a0262616101', 'a shorter key sorts first even when bytewise later');

echo "\nPlutus constructors (CIP-68 datum shape)\n";
enc(cbor_constr(0, array()), 'd87980', 'constr 0 with no fields is tag 121');
enc(cbor_constr(0, array(cbor_uint(1))), 'd8798101', 'constr 0 [1]');
enc(cbor_constr(1, array()), 'd87a80', 'constr 1 is tag 122');
enc(cbor_constr(6, array()), 'd87f80', 'constr 6 is tag 127');
enc(cbor_constr(7, array()), 'd9050080', 'constr 7 moves to tag 1280');
enc(cbor_tag(24, cbor_bytes("\x01")), 'd8184101', 'tag 24 wraps CBOR in a byte string');

echo "\nreading back\n";
/* Round-trip, because the decoder is what takes a wallet's UTxOs apart and a
   decoder that disagrees with the encoder is worse than neither. */
foreach (array(0, 1, 23, 24, 255, 256, 65535, 65536, 4294967296, 5000000000) as $n)
	ok(cbor_decode_hex(bin2hex(cbor_uint($n))) === $n, "round-trip uint $n");
ok(cbor_decode_hex(bin2hex(cbor_int(-1000))) === -1000, 'round-trip -1000');
ok(cbor_decode_hex(bin2hex(cbor_text('IETF'))) === 'IETF', 'round-trip text');
ok(cbor_decode_hex(bin2hex(cbor_hex('deadbeef'))) === 'deadbeef', 'a byte string reads back as hex');
ok(cbor_decode_hex('83010203') === array(1, 2, 3), 'round-trip [1,2,3]');
$m = cbor_decode_hex('a201020304');
ok(is_array($m) && count($m) === 2 && $m[0] === array(1, 2) && $m[1] === array(3, 4),
   'a map reads back as key/value PAIRS, since CBOR keys can be byte strings and PHP keys cannot');
$t = cbor_decode_hex('d8184101');
ok(is_array($t) && ($t['_tag'] ?? null) === 24, 'a tag keeps its number rather than being unwrapped and forgotten');

/* Indefinite-length encodings are legal and a wallet may send them. */
ok(cbor_decode_hex('9f018202039f0405ffff') === array(1, array(2, 3), array(4, 5)),
   'indefinite-length arrays decode');
ok(cbor_decode_hex('5f42010243030405ff') === '0102030405', 'an indefinite byte string is its chunks joined');

$threw = false;
try { cbor_decode_hex('8301020300'); } catch (Exception $e) { $threw = true; }
ok($threw, 'trailing bytes after a value are refused rather than ignored');

echo "\nagainst the encoder that already works\n";
/*
 * lib/cardano-lib.php builds a native script by hand and its output is proven
 * -- the policy id computed from it is the one the chain uses. So it is
 * ground truth for this encoder on the one shape they both express.
 */
$kh = str_repeat('ab', 28);
$mine = cbor_array(array(cbor_uint(1), cbor_array(array(
	cbor_array(array(cbor_uint(0), cbor_hex($kh)))))));
$theirs = cardano_native_script_cbor(array('type' => 'all', 'scripts' => array(
	array('type' => 'sig', 'keyHash' => $kh))));
ok(bin2hex($mine) === bin2hex($theirs),
   'this encoder disagrees with cardano_native_script_cbor() on a script whose policy id is '
 . 'already proven against the chain: mine ' . bin2hex($mine) . ' theirs ' . bin2hex($theirs));

echo "\n" . ($fail ? "FAILED: $fail check(s)\n" : "all CBOR checks passed\n");
exit($fail ? 1 : 0);
