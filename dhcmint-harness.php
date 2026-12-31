<?php
/**
 * dhcmint-harness.php -- the mint checks that need no key and no network.
 *
 * Run: php dhcmint-harness.php
 *
 * EVERYTHING HERE IS OFFLINE AND DETERMINISTIC. The parts that need a
 * key or a server answer live on admin-mint.php instead, because a CLI
 * probe cannot answer what the web SAPI has and because a harness that
 * needs the internet is a harness nobody runs.
 *
 * What it is actually protecting:
 *
 *   The CIP-67 label maths. Four constants with published values; get
 *   one wrong and every asset name is a different asset from the one
 *   intended, discovered after minting.
 *
 *   The CBOR body walk. Sign the wrong bytes and the signature is
 *   valid over nothing. The error a node returns says "invalid
 *   witness", which sounds like a key problem and is not.
 *
 *   That a network is never guessed. The cost of defaulting to the
 *   wrong one is a real transaction during a rehearsal.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/lib/cardano-lib.php';
require_once __DIR__ . '/lib/anvil-lib.php';
require_once __DIR__ . '/lib/ipfs-lib.php';
require_once __DIR__ . '/dhcfighters-config.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';

$fail = 0;

/**
 * The body of one function, by brace matching rather than by a fixed number
 * of characters.
 *
 * EVERY WINDOW IN THIS FILE WAS A GUESS, and twice today a correct change
 * failed a check for no reason except that a comment pushed the thing being
 * asserted past the end of a slice. Worse, widening the slices then broke the
 * checks that assert something is ABSENT -- a 12,000-character window around
 * dhcmint_cid_in_use() reaches into the next function, which legitimately
 * mentions the word it is supposed not to contain.
 *
 * So: presence checks tolerate a generous window and absence checks do not,
 * and the only window that is right for both is the function itself.
 */
/*
 * STRIP COMMENTS BEFORE LOOKING FOR CODE.
 *
 * Five checks in this file have now passed or failed on their own
 * explanation: a comment saying why Escape was removed contains "Escape", a
 * comment saying stale is tested before minted contains "minted", a require
 * that names the file it deliberately does NOT load matches a search for that
 * file. A substring search cannot tell an explanation from an instruction, so
 * anything asserting what the CODE does goes through here first.
 */
function nocomm($src) {
	return (string) preg_replace(array('~/\*.*?\*/~s', '~^\s*//.*$~m'), '', (string) $src);
}

function fn_body($src, $name) {
	$at = strpos($src, 'function ' . $name . '(');
	if ($at === false) return '';
	$open = strpos($src, '{', $at);
	if ($open === false) return '';
	$depth = 0; $len = strlen($src);
	for ($i = $open; $i < $len; $i++) {
		if ($src[$i] === '{') $depth++;
		else if ($src[$i] === '}') { $depth--; if ($depth === 0) return substr($src, $at, $i - $at + 1); }
	}
	return substr($src, $at);
}

function ok($cond, $what) {
	global $fail;
	if ($cond) { echo "  ok    $what\n"; return true; }
	$fail++; echo "  FAIL  $what\n"; return false;
}

/* ---------------------------------------------------------------- */
echo "CIP-67 asset name labels match the published constants\n";
foreach (array(100 => '000643b0', 222 => '000de140',
               333 => '0014df10', 444 => '001bc280') as $label => $want) {
	ok(cardano_cip68_label($label) === $want, "label $label is $want");
}
ok(cardano_cip68_asset_name(222, 'DHCF000001') === '000de140' . bin2hex('DHCF000001'),
   'a full asset name is label + hex name');

$tooLong = str_repeat('X', 29);
$threw = false;
try { cardano_cip68_asset_name(222, $tooLong); } catch (Exception $e) { $threw = true; }
ok($threw, 'an asset name past 32 bytes is refused rather than truncated');

/* ---------------------------------------------------------------- */
echo "\nthe transaction body is found byte for byte\n";
$body = cardano_cbor_map(array(
	0 => cardano_cbor_array(array(cardano_cbor_array(array(
		cardano_cbor_bytes(str_repeat("\x11", 32)), cardano_cbor_head(0, 1))))),
	1 => cardano_cbor_array(array(cardano_cbor_array(array(
		cardano_cbor_bytes(str_repeat("\x22", 57)), cardano_cbor_head(0, 1500000))))),
	2 => cardano_cbor_head(0, 180000),
	9 => cardano_cbor_map(array(0 => cardano_cbor_bytes(str_repeat("\x33", 300)))),
));
$definite   = cardano_cbor_array(array($body, cardano_cbor_map(array()), chr(0xf5), chr(0xf6)));
$indefinite = chr(0x9f) . $body . cardano_cbor_map(array()) . chr(0xf5) . chr(0xf6) . chr(0xff);

ok(cardano_tx_body_bytes(bin2hex($definite)) === $body,   'definite-length transaction');
ok(cardano_tx_body_bytes(bin2hex($indefinite)) === $body, 'indefinite-length transaction');
ok(strlen(cardano_tx_id(bin2hex($definite))) === 64,      'the transaction id is 32 bytes');

$threw = false;
try { cardano_tx_body_bytes('not hex at all'); } catch (Exception $e) { $threw = true; }
ok($threw, 'a transaction that is not hex is refused');

/* ---------------------------------------------------------------- */
echo "\nthe policy witness is a witness\n";
if (!ok(cardano_sodium_kind() !== 'none', 'Ed25519 is available (' . cardano_sodium_kind() . ')')) {
	echo "\n  skipping the signing checks\n";
} else {
	$k = cardano_key_from_seed(str_repeat("\x07", 32));
	ok(strlen(hex2bin($k['keyHash'])) === 28, 'the key hash is BLAKE2b-224');
	ok($k['keyHash'] === cardano_key_from_seed(str_repeat("\x07", 32))['keyHash'],
	   'the same seed always gives the same key hash');

	$wHex = cardano_witness(bin2hex($definite), $k['sk'], $k['vk']);
	$w    = hex2bin($wHex);
	ok(substr($w, 0, 3) === "\xa1\x00\x81", 'the witness set is {0: [ ... ]} as a wallet returns it');

	$sig  = substr($w, -64);
	$vk   = substr($w, -98, 32);
	$txid = cardano_blake2b(cardano_tx_body_bytes(bin2hex($definite)), 32);
	ok(bin2hex($vk) === $k['vk'], 'the witness carries our public key');
	$verify = function_exists('sodium_crypto_sign_verify_detached')
		? sodium_crypto_sign_verify_detached($sig, $txid, $vk)
		: ParagonIE_Sodium_Compat::crypto_sign_verify_detached($sig, $txid, $vk);
	ok($verify, 'the signature verifies against the BODY hash, not the whole transaction');

	/* The thing this is really for: signing the whole transaction
	   instead of the body produces a signature that verifies against
	   nothing a node will check. */
	$wrong = cardano_blake2b($definite, 32);
	$verifyWrong = function_exists('sodium_crypto_sign_verify_detached')
		? sodium_crypto_sign_verify_detached($sig, $wrong, $vk)
		: ParagonIE_Sodium_Compat::crypto_sign_verify_detached($sig, $wrong, $vk);
	ok(!$verifyWrong, 'and NOT against the hash of the whole transaction');
}

/* ---------------------------------------------------------------- */
echo "\na network is never guessed\n";
foreach (array('testnet', 'preview', '', 'MAINNET', 'prod') as $bad) {
	$threw = false;
	try { anvil_network_guard($bad); } catch (Exception $e) { $threw = true; }
	ok($threw, '"' . $bad . '" is refused');
}
ok(anvil_network_guard('preprod') === 'preprod' && anvil_network_guard('mainnet') === 'mainnet',
   'the two real networks are accepted');

/* ---------------------------------------------------------------- */
echo "\nnothing proceeds unconfigured\n";
$r = anvil_call('policy.generate', array(), 'mutation', 'preprod');
ok(!$r['ok'], 'an API call with no key fails rather than hanging');
$r = ipfs_pin(__FILE__);
ok(!$r['ok'], 'a pin with no provider configured fails');

$threw = false;
try { dhcmint_metadata(array('serial' => 1, 'name' => 'x'), array(), '', 'preprod'); }
catch (Exception $e) { $threw = true; }
ok($threw, 'metadata refuses to be built without a pinned image');

/* ---------------------------------------------------------------- */
echo "\nasset names are stable and bounded\n";
/* THE CHAIN AND THE PLATFORM MUST SPELL A FIGHTER THE SAME WAY. The asset
   name used to be its own format (DHCF000421) while every page said DHC2F421,
   and an asset name cannot be corrected after it is minted. */
ok(dhcmint_asset_plain(421) === 'DHC2F421', 'serial 421 is DHC2F421');
/* The platform's own speller, loaded here only so the two can be compared --
   dhcmint_asset_plain() reaches it through a function_exists guard, so a
   harness that never loaded it would be testing the fallback instead. */
require_once __DIR__ . '/dhcfighters-lib.php';
ok(dhcmint_asset_plain(421) === dhcf_default_name(421),
   'the asset name no longer matches what the platform calls the same Fighter');
/* PAD 3 IS NO PADDING HERE, and that is the decision rather than an accident:
   no serial is below DHCF_SERIAL_START (421), so str_pad never adds a zero and
   DHC2F449 is byte-identical to the original collection's own scheme. Past 999
   the name grows a digit -- an accepted, documented cost (see the constant),
   not a regression, so this asserts the growth rather than forbidding it. */
ok(dhcmint_asset_plain(1000) === 'DHC2F1000', 'a four-digit serial no longer grows naturally');
ok(dhcmint_asset_plain(421) === 'DHC2F' . 421,
   'a leading zero crept back in; the number is tacked onto the prefix as-is');
ok(strpos(file_get_contents(__DIR__ . '/lib/dhcmint-lib.php'), "'DHCF' . str_pad") === false,
   'dhcmint_asset_plain() restates the serial format again instead of delegating');
ok(strlen(cardano_cip68_asset_name(222, dhcmint_asset_plain(99999999))) <= 64,
   'the longest serial still fits in 32 bytes with its label');
$threw = false;
try { dhcmint_asset_plain(0); } catch (Exception $e) { $threw = true; }
ok($threw, 'serial 0 is refused');

/* ---------------------------------------------------------------- */
echo "\na policy id is a hash we compute, not a service we ask\n";
$sig = array('type' => 'sig', 'keyHash' => str_repeat('ab', 28));
$all = array('type' => 'all', 'scripts' => array($sig));
ok(bin2hex(cardano_native_script_cbor($sig)) === '8200581c' . str_repeat('ab', 28),
   'a sig script encodes as [0, keyhash]');
ok(bin2hex(cardano_native_script_cbor($all)) === '820181' . bin2hex(cardano_native_script_cbor($sig)),
   'an all script wraps it as [1, [script]]');
ok(preg_match('/^[0-9a-f]{56}$/', cardano_policy_id($all)) === 1, 'the policy id is 28 bytes');
ok(cardano_policy_id($all) === cardano_policy_id($all), 'and is deterministic');
ok(cardano_policy_id($all) !== cardano_policy_id($sig), 'wrapping in `all` changes it');
/* The script-type tag is the easiest thing to leave out, and leaving it
   out yields a plausible 28 bytes that is the policy id of nothing. */
ok(cardano_policy_id($all) !== bin2hex(cardano_blake2b(cardano_native_script_cbor($all), 28)),
   'the 0x00 native-script tag is included in the hash');
$threw = false;
try { cardano_policy_id(array('type' => 'sig', 'keyHash' => 'short')); } catch (Exception $e) { $threw = true; }
ok($threw, 'a malformed key hash is refused rather than hashed');

/* ---------------------------------------------------------------- */
echo "\naddresses are checked, not pattern-matched\n";
/*
 * Real address strings. Their checksums only hold under a correct
 * bech32 implementation, so accepting them is the proof -- and the
 * reason this is here rather than a round-trip against ourselves,
 * which a mirrored bug would pass.
 */
$addrs = array(
	'addr_test1qz2fxv2umyhttkxyxp8x0dlpdt3k6cwng5pxj3jhsydzer3n0d3vllmyqwsx5wktcd8cc3sq835lu7drv2xwl2wywfgs68faae' => 'preprod',
	'addr1qx2fxv2umyhttkxyxp8x0dlpdt3k6cwng5pxj3jhsydzer3n0d3vllmyqwsx5wktcd8cc3sq835lu7drv2xwl2wywfgse35a3x'      => 'mainnet',
);
foreach ($addrs as $a => $net) {
	$d = cardano_bech32_decode($a);
	ok($d !== null, "a real $net address passes its checksum");
	if (!$d) continue;
	ok(cardano_bech32_encode($d['hrp'], $d['bytes']) === $a, "and re-encodes to exactly itself");
	ok(cardano_addr_network(bin2hex($d['bytes'])) === $net, "and reports network $net from its header byte");
	ok(cardano_addr_bech32(bin2hex($d['bytes'])) === $a, 'hex from a CIP-30 wallet converts back to it');
}
$corrupt = substr_replace(array_keys($addrs)[0], 'q', 20, 1);
ok(cardano_bech32_decode($corrupt) === null, 'one changed character is refused');
ok(cardano_addr_bech32('hello') === '' && cardano_addr_bech32('') === '', 'nonsense is refused');

$sub = (string) @file_get_contents(__DIR__ . '/ajax/mint-build.php');
ok(strpos($sub, 'cardano_addr_network') !== false,
   'mint-build checks the network from the address header, not a string prefix');

/* ---------------------------------------------------------------- */
echo "\ntrait attributes carry names, not slugs\n";
/*
 * A Fighter wears two effects, in slots called effects1 and effects2,
 * but the trait index only has "effects". Looking the name up by SLOT
 * found nothing and silently fell back to printing the slug -- which
 * was live on the admin preview as "Effects1": "digital-fire" and
 * would have minted that way.
 */
$idx = json_decode((string) @file_get_contents(__DIR__ . '/dhc/web/trait-index.json'), true);
if (!is_array($idx) || empty($idx['effects'])) {
	echo "  (no trait index here, skipping)\n";
} else {
	$fx = array_keys($idx['effects']);
	$bg = array_keys($idx['background']);
	$meta = dhcmint_metadata(array('serial' => 1, 'name' => 'T'),
		array('background' => $bg[0], 'effects1' => $fx[0], 'effects2' => $fx[1]),
		'bafyTEST', 'preprod');

	/* BOTH NUMBERED. This asserted "Effects" and "Effects 2" until the
	   labels were unified with the builder's, which had always numbered both
	   -- the bare one read as THE effects slot beside a numbered second. */
	ok(isset($meta['Effects 1']) && isset($meta['Effects 2']),
	   'the two effects slots are not both numbered');
	ok(($meta['Effects 1'] ?? '') === $idx['effects'][$fx[0]]['name'],
	   'and carry the trait NAME, not the slug');
	ok(($meta['Background'] ?? '') === $idx['background'][$bg[0]]['name'],
	   'an unnumbered slot still resolves');
	$slugLike = 0;
	foreach ($meta as $k => $v) {
		if (in_array($k, array('name','image','mediaType','description','collection','serial','files'), true)) continue;
		if (is_string($v) && preg_match('/^[a-z0-9]+(-[a-z0-9]+)+$/', $v)) $slugLike++;
	}
	ok($slugLike === 0, 'no attribute value is still a slug');
}

/* ---------------------------------------------------------------- */
echo "\nthe new policy is not the old collection's\n";
ok(defined('DHCF_POLICY'), 'DHCF_POLICY (the existing 226) is defined');
if (defined('DHCF_POLICY')) {
	$seed = str_repeat("\x07", 32);
	$k = cardano_key_from_seed($seed);
	ok(strcasecmp($k['keyHash'], DHCF_POLICY) !== 0,
	   'a mint key hash is never the existing policy id');
}

/* ---------------------------------------------------------------- */
echo "\nthe mint endpoints keep their guarantees\n";
$eps = array('mint-prepare', 'mint-build', 'mint-submit', 'mint-status');
foreach ($eps as $e) {
	$src = @file_get_contents(__DIR__ . "/ajax/$e.php");
	ok($src !== false, "ajax/$e.php exists");
	if ($src === false) continue;
	ok(strpos($src, "\$_SESSION['userData']['user_id']") !== false,
	   "$e checks who is asking");
}

/*
 * THE ONE THAT MATTERS MOST. mint-submit must take a WITNESS from the
 * client and never a transaction: the CBOR it signs comes from our own
 * row. A client that could supply both could get the policy key to
 * sign anything at all, which is the whole collection.
 */
$sub = (string) @file_get_contents(__DIR__ . '/ajax/mint-submit.php');
ok(strpos($sub, "\$_POST['witness']") !== false, 'mint-submit takes a witness from the client');
ok(!preg_match('~\$_(POST|GET|REQUEST)\[.(transaction|tx_body|tx).\]~', $sub),
   'mint-submit NEVER takes a transaction from the client');
ok(strpos($sub, "\$row['tx_body']") !== false, 'mint-submit signs the transaction it stored');

/* Prepare and build must both refuse a Fighter that is already gone. */
foreach (array('mint-prepare', 'mint-build', 'mint-submit') as $e) {
	$src = (string) @file_get_contents(__DIR__ . "/ajax/$e.php");
	ok(strpos($src, 'dhcmint_gate(') !== false, "$e goes through the one gate");
}

echo "\nevery minted picture stays reproducible\n";
$prep = (string) @file_get_contents(__DIR__ . '/ajax/mint-prepare.php');
ok(strpos($prep, "'traits'") !== false && strpos($prep, "json_encode(\$g['traits'])") !== false,
   'the exact trait slugs are frozen into the mint row');
ok(dhcmint_recipe(array('traits' => '{"head":"mk100"}')) === array('head' => 'mk100'),
   'and can be read back as a recipe');
ok(dhcmint_recipe(array()) === array() && dhcmint_recipe(array('traits' => 'rubbish')) === array(),
   'a missing or unreadable recipe reads as empty rather than throwing');

/*
 * The property the recovery story rests on. If this stops being true,
 * a re-render produces a different CID and every token would need an
 * on-chain update instead of a free re-pin.
 */
/* dhcmint_render() pulls dhcfighters-lib in itself, so do not gate this on
   dhcf_layers() already existing -- that is how this check silently did
   not run the first time, which is worse than not having it. */
if (is_file(__DIR__ . '/dhc/web/trait-index.json')) {
	$ti = json_decode((string) file_get_contents(__DIR__ . '/dhc/web/trait-index.json'), true);
	if (!empty($ti['head'])) {
		$tr = array('head' => array_keys($ti['head'])[0]);
		$a = sys_get_temp_dir() . '/dhcmint-det-a.png';
		$b = sys_get_temp_dir() . '/dhcmint-det-b.png';
		$ra = dhcmint_render($tr, 1, $a, 400);
		$rb = dhcmint_render($tr, 1, $b, 400);
		if ($ra['ok'] && $rb['ok']) {
			ok(hash_file('sha256', $a) === hash_file('sha256', $b),
			   'the same traits render byte-identically, so the CID is reproducible');
		} else {
			echo "  (no full-resolution art here, skipping the determinism check)\n";
		}
		@unlink($a); @unlink($b);
	}
}

echo "\nthe pinning cap is known before it arrives\n";
ok(ipfs_file_cap('pinata') === 500 && ipfs_file_cap('filebase') === 500,
   'the 500-file free-tier caps are written down');
ok(ipfs_file_cap('nftstorage') === 0, 'a provider with no published cap reads as 0');
ok(ipfs_file_cap('nonesuch') === 0, 'an unknown provider does not invent a cap');

echo "\nthe rehearsal page cannot reach mainnet\n";
$rh = (string) @file_get_contents(__DIR__ . '/admin-mint-rehearsal.php');
ok($rh !== '', 'admin-mint-rehearsal.php exists');
ok(strpos($rh, "'mainnet'") === false && strpos($rh, '"mainnet"') === false
   || !preg_match('~network[^\n]*mainnet~i', $rh),
   'it never names mainnet as a network to act on');
ok(preg_match("~\\\$rh_net\s*=\s*'preprod'~", $rh), 'the server half is pinned to preprod');
ok(preg_match("~var NET = 'preprod'~", $rh), 'the browser half is pinned to preprod');
ok(strpos($rh, 'admin_require()') !== false, 'and it is admin-only');

echo "\nthe gate control cannot be tripped by accident\n";
$mp = (string) @file_get_contents(__DIR__ . '/admin-mint.php');
ok(strpos($mp, "REQUEST_METHOD'] === 'POST'") !== false,
   'the gate only moves on a POST, so a prefetch cannot open it');
ok(strpos($mp, "!== 'MAINNET'") !== false,
   'opening mainnet requires typing MAINNET');
ok(strpos($mp, 'admin_require()') !== false, 'and the page is admin-only');
ok(strpos($mp, 'error_log(') !== false, 'every change to the gate leaves a log line');
/* A general SQL runner is exactly what this must not become. */
ok(!preg_match('~\$conn->query\(\s*\$_(POST|GET|REQUEST)~', $mp),
   'no request value ever reaches a query');

echo "\nthe gate is closed by default\n";
/*
 * lib/dhcmint-state.php, not dhcmint-lib.php: the readers every other page
 * uses moved into their own dependency-free file so the Collection can draw a
 * badge without loading a transaction builder. This check is pointed at
 * whichever file actually defines dhcmint_is_open(), found rather than
 * assumed -- a grep against the wrong file passes or fails for reasons that
 * have nothing to do with the rule it is checking.
 */
$state = (string) file_get_contents(__DIR__ . '/lib/dhcmint-state.php');
$lib   = (string) file_get_contents(__DIR__ . '/lib/dhcmint-lib.php');
$gate  = strpos($state, 'function dhcmint_is_open') !== false ? $state : $lib;
ok(preg_match("~open_\\\$network.*===\s*'yes'~", $gate),
   'minting is open only when a row explicitly says yes');
ok(strpos($gate, "!== 'mainnet' && \$network !== 'preprod'") !== false,
   'a misspelled network reads as a closed mint forever rather than saying so');
/*
 * Strip the comments before looking. The header NAMES anvil-lib and
 * cardano-lib to explain what it is avoiding, so a substring search for them
 * fails on the explanation -- the same comment-matching trap that let the
 * announcer check pass after the call it looked for had moved out.
 */
$state_code = (string) preg_replace(array('~/\*.*?\*/~s', '~^\s*//.*$~m'), '', $state);
ok(!preg_match('~require(_once)?\b~', $state_code),
   'the light-weight reader requires something, which was the whole reason it exists');
ok(!preg_match('~\b(anvil_|cardano_|ipfs_)\w*\s*\(~', $state_code),
   'the light-weight reader calls into a library it does not load, so it works only '
 . 'where the heavy file happens to have been loaded first');
ok(strpos($lib, "invalid = 0 AND disassembled_at IS NULL") !== false,
   'a disassembled or invalid Fighter can never be minted');
ok(dhcmint_already_done(array('state' => 'submitted')) && dhcmint_already_done(array('state' => 'confirmed')),
   'submitted and confirmed are terminal');
ok(!dhcmint_already_done(array('state' => 'built')) && !dhcmint_already_done(array('state' => 'failed')),
   'built and failed are not');

echo "\nnothing in the mint libraries prints\n";
foreach (array('lib/anvil-lib.php', 'lib/cardano-lib.php',
               'lib/dhcmint-lib.php', 'lib/ipfs-lib.php') as $f) {
	$src = file_get_contents(__DIR__ . '/' . $f);
	if (function_exists('harness_strip_comments')) $src = harness_strip_comments($src);
	else $src = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $src);
	preg_match_all('~^.*\b(echo|print_r|var_dump|printf)\b.*$~m', $src, $m);
	$live = array();
	foreach ($m[0] as $line) if (strpos(trim($line), 'function ') !== 0) $live[] = trim($line);
	ok(!$live, "$f prints " . count($live) . ' time(s)');
}


$fl_src   = (string) file_get_contents(__DIR__ . '/dhcfighters-lib.php');
$fp_src   = (string) file_get_contents(__DIR__ . '/dhcfighters.php');
$mint_src = (string) file_get_contents(__DIR__ . '/lib/dhcmint-lib.php');
/*
 * THE DISCOUNT RULES LIVE IN THE LIGHT FILE NOW, because the price poll shows
 * somebody their own discount and loading a transaction builder onto every
 * DHC page to work out a percentage is the trade that file exists to refuse.
 * Searched as one body rather than repointed check by check, so moving a
 * function between the two is not a harness change.
 */
$mint_all = $mint_src . "\n" . (string) file_get_contents(__DIR__ . '/lib/dhcmint-state.php');

/* ---------------------------------------------------------------------------
 * FIGHTER NAMES ARE UNIQUE
 *
 * They were not, for the whole life of the feature -- dhcf_rename_fighter()
 * trimmed to 48 characters and wrote, and nothing anywhere compared a name to
 * another. That was survivable while a name lived only in this database. It
 * stops being survivable at the mint: the name goes into the token's metadata
 * and cannot be edited afterwards, so two Fighters sharing one is two
 * permanent records claiming to be the same character.
 *
 * FOUR PLACES HAVE TO HOLD THE LINE and they are checked separately, because
 * a count over the whole file passes while one of them has lost it.
 * ------------------------------------------------------------------------- */
/* ---------------------------------------------------------------- */
echo "\nthe metadata says what the platform says\n";

/* ONE AUTHORITY FOR SLOT LABELS. The mint kept its own list and it had
   drifted: "Effects" where the builder says "Effects 1", "Weapon (Back)"
   where the builder said "Weapon (behind)". An attribute key is permanent. */
$asm_slots = (string) file_get_contents(__DIR__ . '/dhc-assembler.php');
preg_match('/\$dhc_slots = array\((.*?)\n\);/s', $asm_slots, $sm);
ok(!empty($sm[1]), 'could not read $dhc_slots out of the assembler');
ok(strpos((string)($sm[1] ?? ''), "'Weapon (behind)'") === false
   && preg_match("/=> array\('/", (string)($sm[1] ?? '')) !== 1,
   'the assembler writes its slot labels out again instead of taking them from dhcf_slot_label()');
ok(strpos($mint_src, '$special') === false,
   'dhcmint_slot_label() keeps its own label list again');

foreach (dhcf_slots() as $slot) {
	ok(dhcmint_slot_label($slot) === dhcf_slot_label($slot),
	   "the mint and the builder disagree about what to call $slot");
}
ok(dhcf_slot_label('effects1') === 'Effects 1' && dhcf_slot_label('effects2') === 'Effects 2',
   'the effects slots are not both numbered, so one reads as the effects slot');
ok(dhcf_slot_label('weapon') === 'Weapon Front' && dhcf_slot_label('weaponBack') === 'Weapon Back',
   'the weapon slots are not both qualified, so the bare one reads as THE weapon slot');

/* TWO SLOTS MUST NOT SHARE A LABEL. dhcmint_metadata() keys the map on it,
   so a collision silently drops one trait off a minted Fighter. */
$seen = array();
foreach (dhcf_slots() as $slot) $seen[] = dhcf_slot_label($slot);
ok(count($seen) === count(array_unique($seen)),
   'two slots share a metadata label, so one trait would overwrite the other');

/* A SLUG IS NEVER A VALUE. The lookup used to end in `?? $slug` and that is
   how "electric-morning-star" reached a rehearsal's metadata. */
/* The code, not the comment explaining why it is gone -- strip comments
   first or this check reports the postmortem as the bug. */
$mint_code = (string) preg_replace('!/\*.*?\*/!s', '', $mint_src);
ok(strpos($mint_code, '?? $slug') === false,
   'dhcmint_metadata() falls back to the slug again when a name does not resolve');
$threw = false;
try {
	dhcmint_metadata(array('serial' => 1, 'name' => 'x'),
		array('background' => 'not-a-real-trait'), 'QmTest', 'preprod');
} catch (Exception $e) { $threw = true; }
ok($threw, 'a trait with no name in the index mints as its slug instead of being refused');

/*
 * AND NOTHING ELSE IS IN THERE.
 *
 * Every key in this map is permanent and unremovable, so the guard is the
 * whole SET rather than the presence of the ones we want. A `recipe` key
 * holding the slugs and the rules version was added and removed on the
 * owner's call -- extraneous, since dhc_mints.traits already freezes the slugs
 * server-side -- and an exact-set check is what makes the next such addition a
 * decision instead of a drift.
 */
$md = dhcmint_metadata(array('serial' => 449, 'name' => 'Red Reaper'),
	array('torso' => 'dh-cop', 'effects1' => 'digital-bubbles-1'), 'QmTest', 'preprod');
ok($md['Torso'] === 'DH Cop #01', 'the attributes are not the display names');

$want = array('name', 'image', 'mediaType');
foreach (array('torso', 'effects1') as $slot) $want[] = dhcf_slot_label($slot);
$extra = array_diff(array_keys($md), $want);
$short = array_diff($want, array_keys($md));
ok(!$extra, 'the datum carries keys nobody argued for: ' . implode(', ', $extra));
ok(!$short, 'the datum has lost a key it needs: ' . implode(', ', $short));
/* FLAT. Every value is a string or an int -- `files` and `recipe` were both
   nested arrays and both are gone, so a nested value now means something
   crept back in. */
ok(!array_filter($md, 'is_array'), 'a nested structure is back in the datum');
/* And the two CIP-68 actually requires, named so a future trim cannot take
   them for redundant the way it took `collection`. */
ok(!empty($md['name']) && !empty($md['image']),
   'CIP-68 requires name and image on a 222 token and one of them is missing');
/*
 * AN UNNAMED FIGHTER DOES NOT MINT, owner's rule -- every piece in the
 * collection is named by whoever built it.
 *
 * THIS WENT THROUGH TWO WRONG ANSWERS FIRST, both of them fallbacks: "Fighter
 * #449", then DHC2F449 to match what the platform calls an unnamed Fighter.
 * Either one mints the Fighter and bypasses the rule quietly. It refuses now,
 * in dhcmint_gate() with a message the player can act on and in
 * dhcmint_metadata() as the backstop for any other caller.
 */
$threw = false;
try { dhcmint_metadata(array('serial' => 449, 'name' => ''), array('torso' => 'dh-cop'),
	'QmTest', 'preprod'); } catch (Exception $e) { $threw = true; }
ok($threw, 'an unnamed Fighter still builds metadata, so it can be minted without a name');
ok(strpos($mint_src, "return \$no('name this Fighter before minting it") !== false,
   'dhcmint_gate() lets an unnamed Fighter through to the mint');
$gate_src = substr($mint_src, strpos($mint_src, 'function dhcmint_gate('), 12000);
ok(strpos($gate_src, "trim((string) \$f['name']) === ''") < strpos($gate_src, 'dhcf_name_holder('),
   'the gate checks uniqueness before it checks there is a name at all, so an unnamed '
 . 'Fighter is told its name is taken');

/* ---------------------------------------------------------------- */
echo "\nthe mint does not depend on Anvil\n";

/*
 * ANVIL IS A CHOICE, NOT A DEPENDENCY. Its keys answer 403 on every
 * procedure, it charges per mint, and a collection that mints on demand has
 * to keep working for longer than any company is guaranteed to exist. So the
 * builder is a seam with two sides and the native one is the default.
 */
ok(strpos($mint_src, "require_once __DIR__ . '/cardano-tx-lib.php'") !== false,
   'lib/dhcmint-lib.php does not load the native transaction builder');
ok(function_exists('ctx_build_mint') && function_exists('ctx_submit'),
   'the native builder is not reachable from the mint library');

$bf = substr($mint_src, strpos($mint_src, 'function dhcmint_builder('), 12000);
ok(strpos($bf, "=== 'anvil' ? 'anvil' : 'native'") !== false,
   'dhcmint_builder() no longer defaults to native -- defaulting to Anvil means defaulting '
 . 'to a path whose keys currently 403 on everything');

/* Both halves branch, and both are checked separately: a seam that routes the
   build natively and submits through Anvil is worse than either. */
foreach (array('dhcmint_build_mint' => 'builds', 'dhcmint_submit' => 'submits') as $fn => $what) {
	$body = substr($mint_src, strpos($mint_src, 'function ' . $fn . '('), 1200);
	ok(strpos($body, 'dhcmint_builder(') !== false,
	   "dhcmint_$what through Anvil regardless of the builder setting ($fn)");
}
ok(strpos($mint_src, 'function dhcmint_submit($conn,') !== false,
   'dhcmint_submit() cannot see the connection, so it cannot know which builder to use');
$sub_src = (string) file_get_contents(__DIR__ . '/ajax/mint-submit.php');
ok(strpos($sub_src, 'dhcmint_submit($conn,') !== false,
   'ajax/mint-submit.php still calls dhcmint_submit() without the connection');

/* The native submit must carry BOTH signatures and the script itself. */
$ns = substr($mint_src, strpos($mint_src, 'function dhcmint_submit_native('), 12000);
ok(strpos($ns, 'ctx_attach_witnesses(') !== false,
   'the native submit does not merge the wallet witness with ours -- one half would be lost');
ok(strpos($ns, 'cardano_native_script_cbor(') !== false,
   'the native submit does not include the policy script, so the node cannot check the mint');

/* Readiness must describe the builder actually in use. */
$rd = substr($mint_src, strpos($mint_src, 'function dhcmint_readiness('), 12000);
ok(strpos($rd, 'dhcmint_builder(') !== false,
   'readiness reports an Anvil key whatever the builder is, so removing that key would block '
 . 'a path that never calls Anvil');
ok(strpos($rd, 'ctx_params(') !== false,
   'readiness does not check that chain parameters are reachable on the native path');

/* And the switch exists where it can be reached in a hurry.
   NAMED FOR THE FILE IT HOLDS: $mint_page means dhcmint.php everywhere else
   in this harness, and pointing the same name at admin-mint.php for one
   check is how somebody later asserts the player page against the admin
   one and gets a green tick for it. */
$admin_page = (string) file_get_contents(__DIR__ . '/admin-mint.php');
ok(strpos($admin_page, "isset(\$_POST['builder'])") !== false,
   'admin-mint.php has no control to switch the builder, so a failover needs a deploy');

/* ---------------------------------------------------------------- */
echo "\nwhat a mint costs\n";

require_once __DIR__ . '/lib/adaprice-lib.php';

/*
 * PRICED IN DOLLARS, COLLECTED IN ADA. The artist converts on arrival and
 * cannot carry crypto risk, so his commissioning budget has to accrue in
 * predictable dollars. The treasury takes the other side on purpose: a USD
 * peg collects MORE ada while ADA is cheap, which is the right way round for
 * accumulating.
 */
ok(function_exists('adaprice_usd') && function_exists('adaprice_usd_to_lovelace'),
   'there is no price feed, so a dollar price cannot be charged');
ok(adaprice_usd_to_lovelace(20, 0.125) === 160000000, 'the USD to lovelace conversion is wrong');
ok(adaprice_usd_to_lovelace(20, 0) === 0, 'a zero rate must convert to zero, not divide by it');
ok(adaprice_usd_to_lovelace(20, 0.1243) % 1000000 === 0,
   'the price is not rounded to whole ADA, so the figure shown cannot be checked against a wallet');

/*
 * A STALE PRICE CHARGED TO A REAL PLAYER IS WORSE THAN A MINT THAT WAITS.
 * The fallback everybody reaches for -- "use the last price we saw" -- is
 * exactly how somebody pays half or double.
 */
$ap = (string) file_get_contents(__DIR__ . '/lib/adaprice-lib.php');
ok(strpos($ap, 'adaprice_ttl') !== false && strpos($ap, 'adaprice_tolerance') !== false,
   'the price has no freshness or sanity limit');
ok(strpos($ap, 'sources disagree') !== false,
   'two sources that disagree are not caught -- a source that is up and WRONG is the '
 . 'failure that costs money');

$pm = substr($mint_src, strpos($mint_src, 'function dhcmint_payments('), 12000);
ok(strpos($pm, 'we cannot price this right now') !== false,
   'the mint guesses a price when the rate is unavailable instead of refusing');
ok(strpos($pm, "\$aAddr !== ''") !== false && strpos($pm, "\$tAddr !== ''") !== false,
   'an unset payee address silently redirects its share to the other wallet');

/* The payments must be covered by the selection and must clear min-ADA. */
$tx = (string) file_get_contents(__DIR__ . '/lib/cardano-tx-lib.php');
ok(strpos($tx, '$payTotal') !== false,
   'the builder does not add the payments to what the inputs must cover, so the change '
 . 'would go negative or the fee would absorb them');
ok(strpos($tx, 'below the %s minimum an output must carry') !== false,
   'a payment below min-ADA is left for the node to refuse, with a number instead of a reason');

/* And the accrual has to be answerable later. Columns read here rather than
   from $cols, which is not set until further down -- a check that silently
   tests an empty array passes nothing. */
$priceCols = dhcmint_columns();
foreach (array('price_usd','ada_rate','paid_artist','paid_treasury') as $c) {
	ok(isset($priceCols[$c]), "dhc_mints has no $c, so what was charged cannot be reconciled later");
}
ok(function_exists('dhcmint_accrual') && function_exists('dhcmint_record_payout'),
   'there is no way to see what accrued or record what was paid');
$ac = substr($mint_src, strpos($mint_src, 'function dhcmint_accrual('), 12000);
ok(strpos($ac, "state = 'confirmed'") !== false,
   'accrual counts mints that have not confirmed, showing the artist money that can evaporate');
ok(strpos($ac, '$rate > 0 ?') !== false,
   'the dollar column uses one rate for everything rather than each mint\'s own');
$po = substr($mint_src, strpos($mint_src, 'function dhcmint_record_payout('), 12000);
ok(strpos($po, 'adaprice_usd()') !== false,
   'a payout records no rate, so it can never be reconciled against what was owed');

ok(is_file(__DIR__ . '/admin-mint-funds.php'), 'there is no page showing what the mint collected');

/*
 * AND THERE HAS TO BE SOMEWHERE TO SET IT. Every one of these settings was
 * readable and none of them was writable -- the funds page said "set these on
 * the Mint page" and the Mint page had no form.
 *
 * ADDRESSES ARE CHECKED, NOT JUST STORED. A payment to a mistyped Cardano
 * address is gone, so the checksum bech32 already carries is verified and the
 * network is compared -- an addr_test1 in the mainnet slot is the mistake that
 * actually happens, and it is silent until somebody pays into nothing.
 */
$mp = (string) @file_get_contents(__DIR__ . '/admin-mint.php');
ok(strpos($mp, "isset(\$_POST['money'])") !== false,
   'there is no way to set the price or the addresses, so none of it can be turned on');
ok(strpos($mp, 'cardano_bech32_decode(') !== false,
   'an address is stored without verifying its checksum - a mistyped one is money gone');
ok(strpos($mp, 'cardano_addr_network(') !== false,
   'an address is stored without checking it belongs to the network it is saved under');
foreach (array('price_usd_', 'artist_share_', 'approval_') as $k) {
	ok(strpos($mp, "'" . $k . "'") !== false, "the settings form never writes $k");
}
/* The two addresses are written through one loop, so the key is built rather
   than written out -- match what the code does, not what it would look like
   if it repeated itself. */
ok(strpos($mp, "\$k . '_address_' . \$net") !== false,
   'the settings form never writes the payee addresses');
ok(strpos($mp, "'treasury' => 'Treasury'") !== false && strpos($mp, "'artist' => 'Artist fund'") !== false,
   'the address loop no longer covers both payees');

/* ---------------------------------------------------------------- */
echo "\ndiscounts come out of the treasury, never the artist\n";

/*
 * THE ONE RULE EVERYTHING HANGS OFF. Discounts stack freely and the total is
 * floored at the treasury's whole share, so any number of schemes can be
 * added forever without reopening the arrangement with the artist -- and at
 * maximum discount the platform works for free while he is paid in full.
 *
 * The ceiling is not a number somebody picked. It is 100 minus the artist's
 * share, so it follows the split instead of being a constant that has to be
 * remembered alongside it.
 */
ok(function_exists('dhcmint_discount') && function_exists('dhcmint_skull_discount'),
   'the discount scheme is missing');
ok(dhcmint_skull_discount(0) === 0, 'no skulls should be no discount');
/*
 * ONE PER SKULL, FLAT, as given to the artist on 2026-12-31. It was 5 for
 * the first and 1 for each after, which made the first skull worth five
 * times the second and handed someone holding a single skull a better deal
 * than an Elite member -- the tier is what should reward commitment to the
 * platform, the skulls are a bonus on top.
 */
/*
 * TWO PER SKULL, AND INNER CIRCLE AT 15 TO MAKE ROOM FOR IT.
 *
 * The cap is the treasury's whole share, 25 -- not a number anybody picked.
 * Inner Circle at 20 left the skulls five points to share between them, so
 * every skull HAD to be worth a token 1% and the thing people actually
 * collect became the least valuable axis on the ladder. At 15 there are ten
 * points of headroom and two skulls are worth a whole membership tier.
 */
ok(dhcmint_skull_discount(1) === 5, 'a Diamond Skull is not worth 5%');
ok(dhcmint_skull_discount(6) === 30, 'the skull discount does not scale five per skull');
ok(dhcmint_tier_discount('member') === 5 && dhcmint_tier_discount('elite') === 10
   && dhcmint_tier_discount('innercircle') === 15, 'the tier ladder has changed');
/* Inner Circle plus five skulls is exactly the cap, by construction. */
ok(dhcmint_tier_discount('innercircle') + dhcmint_skull_discount(2) === 25,
   'Inner Circle plus two skulls no longer lands exactly on the 25% cap');
ok(dhcmint_skull_discount(5) === 25,
   'five Diamond Skulls alone no longer reach the cap without a tier');
/*
 * THE ORIGINAL COLLECTION, added 2026-12-31. Flat, not per piece: the Diamond
 * Skulls already provide the axis that rewards depth, and somebody with one
 * original is as much an early supporter as somebody with nine.
 */
/*
 * diamond_skulls IS A JOIN TABLE. diamond_skull_id is the skull, nft_id is
 * something delegated to it -- so COUNT(*) counts DELEGATIONS. It read 653
 * for the owner's twelve skulls, and the 25% cap hid that from the
 * arithmetic without hiding it from the sentence on screen.
 */
$dc = nocomm(fn_body($mint_all, 'dhcmint_diamond_count'));
ok(strpos($dc, 'COUNT(DISTINCT d.diamond_skull_id)') !== false,
   'the Diamond Skull count counts delegations rather than skulls, so a holder is told '
 . 'they have hundreds');
ok(strpos($dc, 'nfts s ON s.id = d.diamond_skull_id') !== false,
   'it joins on the delegated NFT rather than the skull, which answers "how many skulls '
 . 'are my NFTs attached to" -- you can delegate to somebody else\'s skull');
ok(function_exists('dhcmint_dhc2_discount') && dhcmint_dhc2_discount(1) === 5
   && dhcmint_dhc2_discount(9) === 5 && dhcmint_dhc2_discount(0) === 0,
   'holding the original DHC2 collection earns nothing, or scales per piece');
ok(strpos(nocomm(fn_body($mint_all, 'dhcmint_dhc2_count')), 'collections') !== false,
   'the original-collection count reads a policy column off nfts, which does not exist -- '
 . 'suppressed, that returns 0 for ever and every original holder silently gets nothing');
ok(strpos(nocomm(fn_body($mint_all, 'dhcmint_discount')), 'dhcmint_dhc2_count(') !== false,
   'the original-collection discount is defined and never applied');
ok(dhcmint_tier_discount('nonsense') === 0, 'an unknown role grants a discount');

/*
 * THE ROLE IDS ARE DUPLICATED FROM skulliance.php, which resolves them into
 * $member / $elite / $innercircle for every page. Two copies of a magic
 * number that nothing compares is how a tier quietly stops applying, so the
 * three here are checked against the three there.
 */
$sk_src = (string) @file_get_contents(__DIR__ . '/skulliance.php');
foreach (dhcmint_tier_roles() as $name => $id) {
	ok(strpos($sk_src, $id) !== false,
	   "the $name role id $id is not in skulliance.php, so the two disagree about who is in a tier");
}

/*
 * AND THE ARITHMETIC, which is the actual guarantee. Whatever the discount,
 * the artist's share of the list price must be IDENTICAL -- the obvious
 * implementation takes the discount off the top and then splits the
 * remainder, which would quietly make the artist fund every loyalty scheme.
 */
$list   = 161000000;      /* $20 at $0.1243 */
$share  = 75;
$artistAt = function ($disc) use ($list, $share) {
	$artist = (int) floor($list * $share / 100);
	$off    = (int) floor($list * min($disc, 100 - $share) / 100);
	return array($artist, max(0, $list - $artist - $off));
};
$base = $artistAt(0);
foreach (array(0, 5, 10, 15, 20, 25, 40, 75, 100) as $d) {
	list($a, $t) = $artistAt($d);
	ok($a === $base[0], "a $d% discount changed the artist's share from {$base[0]} to $a");
	ok($t >= 0, "a $d% discount drove the treasury share negative");
}
list($a25, $t25) = $artistAt(25);
ok($t25 === 0, 'at the cap the treasury should take exactly nothing, not a rounding remainder');

/* The cap must follow the split rather than being a constant. */
$dsrc = fn_body($mint_all, 'dhcmint_discount');
ok(strpos($dsrc, '100 - dhcmint_artist_share(') !== false,
   'the discount cap is hardcoded, so changing the split would silently start charging '
 . 'the discount to the artist');

/* And the payment builder must compute the artist share BEFORE the discount. */
$pm2 = fn_body($mint_src, 'dhcmint_payments');
ok(strpos($pm2, '$artist = (int) floor($total * $share / 100);') < strpos($pm2, '$off '),
   'the discount is applied before the artist share is taken, which splits the DISCOUNTED '
 . 'price and makes the artist pay for it');

/* ---------------------------------------------------------------- */
echo "\nnothing mints without a human saying yes\n";

$cols = dhcmint_columns();
foreach (array('requested_at','approved_by','approved_at','reject_reason',
               'confirmed_at','nft_id','datum_stale') as $c) {
	ok(isset($cols[$c]), "dhc_mints has no $c column");
}
ok(strpos($cols['state'], "'requested'") !== false && strpos($cols['state'], "'approved'") !== false
   && strpos($cols['state'], "'rejected'") !== false,
   'the state enum has no approval states, so a request cannot be held');

$gate = substr($mint_src, strpos($mint_src, 'function dhcmint_gate('), 12000);
ok(strpos($gate, 'dhcmint_approval_required(') !== false,
   'the gate does not check approval, so a player mints straight through');
/*
 * BARRING A COMBINATION IS GONE, and these checks go with it rather than
 * being left to pass against dead code. What goes wrong is two traits that do
 * not sit together; barring the exact nine-trait set punished the other seven
 * choices and did nothing about the same pair in any other set. If it returns
 * it is a PAIR rule, in the assembler, and it gets its own checks.
 */
ok(strpos($mint_src, 'dhcmint_combination_blocked') === false,
   'the combination blocker is back without the pair rule that was the actual problem');
ok(strpos((string) @file_get_contents(__DIR__ . '/admin-mint-queue.php'), 'reject_block') === false,
   'the bar-the-combination button is back on the review page');

/*
 * APPROVAL KEYS ON approved_at, NOT ON THE STATE. dhcmint_set_state()
 * overwrites state at every step, so an approved mint that then failed to pin
 * would lose its approval and need reviewing again -- punishing a player for
 * an IPFS timeout. The approval is a fact about the request, not a stage.
 */
ok(strpos($gate, "empty(\$row['approved_at'])") !== false,
   'approval is read from the state rather than approved_at, so a failed pin loses it');

/* A rejection has to say why, or it is an argument later. */
$rj = substr($mint_src, strpos($mint_src, 'function dhcmint_reject('), 12000);
ok(strpos($rj, 'reject_reason') !== false, 'a rejection records no reason');
ok(strpos($rj, "\$reason = 'not approved for minting'") !== false,
   'an empty rejection reason is stored empty rather than given a default');

/* Nothing is rendered or pinned until approved: a request is one row. */
$rq = substr($mint_src, strpos($mint_src, 'function dhcmint_request('), 12000);
ok(strpos($rq, 'dhcmint_render(') === false && strpos($rq, 'ipfs_pin(') === false,
   'a mint REQUEST renders or pins, so a refused request still spends a Pinata slot');

ok(is_file(__DIR__ . '/admin-mint-queue.php'), 'there is no page to review requests on');

/*
 * THE REVIEW MUST LOOK AT WHAT GETS MINTED. The queue stacked the 1000px web
 * art with CSS, which is the right picture drawn from the WRONG files -- the
 * mint composites from dhc/mint/masters, a separate set at full resolution.
 * A piece colliding only in the master would have been invisible in the
 * review that exists to catch exactly that.
 */
ok(is_file(__DIR__ . '/admin-mint-preview.php'),
   'there is no preview that runs the real render, so the review looks at different art');
$qp2 = (string) @file_get_contents(__DIR__ . '/admin-mint-queue.php');
ok(strpos($qp2, 'admin-mint-preview.php?fighter=') !== false,
   'the queue does not show the real composite');
ok(strpos($qp2, 'dhcf_layers(') === false,
   'the queue still stacks web art, which is not the art that gets minted');
$pv = (string) @file_get_contents(__DIR__ . '/admin-mint-preview.php');
ok(strpos($pv, 'dhcmint_render(') !== false, 'the preview does not use the mint renderer');
ok(strpos($pv, 'ipfs_pin') === false,
   'the preview pins, so reviewing a queue would spend the storage a refusal is meant to save');
ok(strpos($pv, 'admin_require()') !== false, 'the preview is not admin-only');

/*
 * A queue nobody is told about is a queue players wait in.
 *
 * This used to grep dhcmint_request for skl_discordmsg() and for the channel
 * name directly. Both moved into the shared announcer, and the first check
 * went on passing anyway -- a COMMENT in the function names skl_discordmsg(),
 * which is all a substring search ever wanted. The guard and the channel are
 * asserted where they now live, below; what belongs here is only that the
 * request reaches the announcer at all.
 */
$rqf = fn_body($mint_src, 'dhcmint_request');
ok(strpos($rqf, 'dhcmint_announce(') !== false,
   'nothing announces a mint request, so the review depends on somebody remembering to look');
$wh = (string) @file_get_contents(__DIR__ . '/webhooks.php');
ok(strpos($wh, '$channel == "mints"') !== false, 'webhooks.php has no mints channel');
ok(strpos($wh, "function_exists('getMintsWebhook')") !== false,
   'the mints webhook is called unguarded, so a request would error before the credential exists');

/*
 * THREE ANNOUNCEMENTS, ONE VOICE: asked, approved, minted. Through a single
 * function so they cannot drift into three different channels or three
 * different tones, and guarded because an announcement failing must never
 * fail the thing it announces -- all three have already happened by the time
 * it runs.
 */
ok(function_exists('dhcmint_announce'), 'there is no single place that announces a mint');
$an = fn_body($mint_src, 'dhcmint_announce');
/*
 * THE GUARD WAS THE BUG, NOT THE FIX, and this check used to assert it.
 *
 * dhcmint_announce() tested function_exists('skl_discordmsg') and NOTHING ON
 * ANY MINT PATH LOADED webhooks.php -- so the guard worked perfectly and
 * every announcement ever made returned false in silence. Not one fired. A
 * green check said the announcer was "guarded" the whole time.
 *
 * A function_exists guard over a dependency nobody loads does not prevent a
 * failure. It converts a fatal into a silence, and silence is the one failure
 * nobody reports. So what is asserted now is that the file is REQUIRED; the
 * guard may stay, but it is no longer evidence of anything.
 */
ok(preg_match('~require(_once)?[^;]*webhooks\.php~', $mint_code) === 1,
   'dhcmint-lib calls skl_discordmsg() without loading webhooks.php, so every '
 . 'announcement returns false in silence');
ok(strpos($an, "function_exists('skl_discordmsg')") !== false, 'the announcer is not guarded');
ok(strpos($an, 'error_log') !== false,
   'a missing webhook library fails silently rather than leaving a trace');

/*
 * AND A PING HAS TO ACTUALLY PING. Discord only notifies for a <@id> in the
 * message's top-level content field; the same mention inside an embed renders
 * as a highlighted name and tells nobody. A tag that does not notify is worse
 * than none: everyone can see you were tagged and nobody can see you were
 * never told.
 */
ok(strpos($an, "'<@' . \$mention . '>'") !== false,
   'the mention is not built as a Discord ping');
/*
 * THE POSITION, NOT THE SPELLING.
 *
 * This used to grep for `null, null, $content`, which was true only while
 * the two arguments before the content happened to be null. Passing an
 * embed author -- a face on the post, so a queue of near-identical embeds
 * can be told apart -- changed the eighth argument and this check started
 * failing on code that was correct. The FACT is that $content is the tenth
 * argument of skl_discordmsg(), which is the only one Discord notifies on,
 * and that is what gets asserted.
 */
$dm_args = null;
if (preg_match('~skl_discordmsg\((.*?)\);~s', $an, $m)) {
	/* Split the top level only: an argument can itself be a call. */
	$depth = 0; $cur = ''; $dm_args = array();
	for ($i = 0, $n = strlen($m[1]); $i < $n; $i++) {
		$c = $m[1][$i];
		if ($c === '(' || $c === '[') $depth++;
		else if ($c === ')' || $c === ']') $depth--;
		if ($c === ',' && $depth === 0) { $dm_args[] = trim($cur); $cur = ''; continue; }
		$cur .= $c;
	}
	if (trim($cur) !== '') $dm_args[] = trim($cur);
}
ok(is_array($dm_args) && isset($dm_args[9]) && $dm_args[9] === '$content',
   'the mention is passed somewhere other than the tenth argument, which is the '
 . 'content field, so it renders as a name and notifies nobody'
 . (is_array($dm_args) ? '  [arg 10 is ' . (isset($dm_args[9]) ? $dm_args[9] : 'missing') . ']' : ''));

/* The right person for each of the three. */
ok(strpos(fn_body($mint_src, 'dhcmint_request'), 'dhcmint_reviewer_id()') !== false,
   'a new request does not ping whoever reviews it, so it waits until somebody looks');
ok(strpos(fn_body($mint_src, 'dhcmint_approve'), "\$x['discord_id']") !== false,
   'an approval does not ping the player who asked, which is the one person waiting');
ok(strpos(fn_body($mint_src, 'dhcmint_refresh'), 'dhcmint_discord_id(') !== false,
   'a confirmed mint does not reach the player, who left the page minutes ago');
ok(strpos($an, "'mints'") !== false, 'announcements do not go to the mints channel');
foreach (array('dhcmint_request' => 'asked', 'dhcmint_approve' => 'approved') as $fn => $what) {
	ok(strpos(fn_body($mint_src, $fn), 'dhcmint_announce(') !== false,
	   "nothing announces when a Fighter is $what");
}

/*
 * REJECTIONS ARE NOT ANNOUNCED. "Your Fighter was turned down" is between the
 * player and whoever turned it down; posting it publicly turns a review into
 * a humiliation and stops people asking.
 */
ok(strpos(fn_body($mint_src, 'dhcmint_revise'), 'Hold on ') !== false
   && strpos(fn_body($mint_src, 'dhcmint_reject'), 'dhcmint_announce(') === false,
   'a rejection is announced publicly, which would stop people asking');

/* Minted means IN A BLOCK, not accepted by a node. */
$rf2 = fn_body($mint_src, 'dhcmint_refresh');
ok(strpos($rf2, 'dhcmint_announce(') !== false, 'nothing announces a confirmed mint');
ok(strpos($rf2, 'dhcmint_announce(') > strpos($rf2, "'confirmed'"),
   'the mint is announced before it is confirmed, so a transaction that never landed '
 . 'would still be celebrated');
$sb = fn_body($mint_src, 'dhcmint_submit_native');
ok(strpos($sb, 'dhcmint_announce(') === false, 'submitting announces, but submitted is not minted');

/*
 * AND A SILENT DISCORD MUST NOT REFUSE A PAID MINT. The webhook is on the
 * readiness page because the announcements are the visible half of a
 * community test -- but dhcmint_ready() is false if any row is false and it
 * gates the mint, so a row added for visibility alone would stop every mint
 * on the network the moment Discord went quiet.
 */
$rdy = fn_body($mint_src, 'dhcmint_readiness');
ok(strpos($rdy, 'getMintsWebhook') !== false,
   'readiness says nothing about the webhook, so a silent channel looks like a dead mint');
ok(preg_match("/getMintsWebhook.*?\n\s*true\);/s", $rdy) === 1,
   'the webhook row is not advisory, so a missing Discord webhook would block every mint');
ok(strpos(fn_body($mint_src, 'dhcmint_ready'), "advisory") !== false,
   'the gate does not skip advisory rows, so anything added for visibility refuses mints');
$amp = @file_get_contents(__DIR__ . '/admin-mint.php');
ok(strpos($amp, "empty(\$x['advisory'])") !== false,
   'the readiness banner ignores the advisory flag, so it would read "not ready" while the '
 . 'gate happily mints -- a diagnostics page disagreeing with the thing it diagnoses');

/*
 * THE BUTTON THAT GETS PLAYERS TO THE MINT PAGE.
 *
 * A dedicated page nothing links to is a page nobody finds. The Fighter panel
 * is the one surface that opens from everywhere, so it carries the entry
 * point -- a LINK to the page, not a mint flow of its own.
 */
$modal = (string) @file_get_contents(__DIR__ . '/dhc-fighter-modal.php');
ok(strpos($modal, "getElementById('dhcg-mint')") !== false,
   'the Fighter panel has no way to reach the mint page, so the page relies on the nav alone');
ok(strpos($modal, "'dhcmint.php?fighter=' + f.serial") !== false,
   'the panel does not deep-link to the Fighter, so a player who just clicked Mint on a '
 . 'specific one is dropped at the top of a grid to find it again');

/* BOTH payload sources, or the panel shows the mint control only when you
   reached it one of the two ways. */
foreach (array('dhcgallery.php', 'ajax/dhc-fighter.php') as $src) {
	$t = (string) @file_get_contents(__DIR__ . '/' . $src);
	ok(strpos($t, 'dhcmint_card_mint(') !== false,
	   "$src does not carry mint state, so the same panel shows the control on one page "
	 . 'and not the other');
	ok(strpos($t, "lib/dhcmint-state.php") !== false,
	   "$src calls dhcmint_card_mint() without loading it, which is a fatal, not a missing badge");
	/* Comments stripped: the require above NAMES dhcmint-lib to say it is
	   deliberately not the one being loaded, and a substring search cannot
	   tell an explanation from a require. Third time in this file. */
	$tc = (string) preg_replace(array('~/\*.*?\*/~s', '~^\s*//.*$~m'), '', $t);
	ok(!preg_match('~require(_once)?[^;]*dhcmint-lib~', $tc),
	   "$src loads the full mint library -- a transaction builder and an IPFS client on "
	 . 'every page view, to draw a badge');
}

/* ON CHAIN IS A MAINNET CLAIM. A preprod token is worth nothing and sits
   under a different policy; "on chain" on a public card for one would tell
   every visitor something untrue about the collection. */
$cm = fn_body((string) @file_get_contents(__DIR__ . '/lib/dhcmint-state.php'), 'dhcmint_card_mint');
ok(strpos($cm, "'mainnet'") !== false && strpos($cm, "dhcmint_minted_map(\$conn, 'mainnet')") !== false,
   'the on-chain badge is not pinned to mainnet, so a free test token would read as a collectible');
ok(strpos($cm, "'preprod'") !== false,
   'the button ignores preprod, so during the community test it would point nowhere');

/*
 * THE ORDER OF THE THREE STATES IS THE CORRECTNESS.
 *
 * Mainnet first and for everyone; then the owner's own test mint; then the
 * invitation. Both of the first two are gated on `mine` except mainnet, so a
 * visitor can follow a real token and never sees a free preprod one described
 * as being on chain -- and somebody who has already test-minted is not asked
 * to do it again, which the gate would refuse anyway.
 */
ok(preg_match('~if \(mi\.tx\).*?\} else if \(mine && mi\.test\).*?\} else if \(mine && mi\.open\)~s', $modal) === 1,
   'the three mint states are in the wrong order, so a Fighter already minted is offered '
 . 'the mint again, or a free test token is shown to visitors as being on chain');
ok(strpos($cm, "\$open === 'preprod'") !== false,
   'the preprod lookup is not gated on preprod being the open network, so test tokens '
 . 'would keep showing on cards after mainnet opens');

/*
 * A COLUMN THAT EXISTS CAN STILL BE THE WRONG SHAPE, and that is worse than
 * one that is missing. `state` is an ENUM; the live table predated the
 * approval values; MySQL outside strict mode stores '' for an unrecognised
 * ENUM value and only WARNS. So the write succeeded, every layer reported
 * success, and a player's mint request existed nowhere.
 */
$rc = fn_body($mint_src, 'dhcmint_reconcile_columns');
ok(strpos($rc, 'MODIFY') !== false,
   'the reconciler only adds missing columns, so a column whose definition drifted -- an '
 . 'ENUM short of a value -- silently stores nothing');
ok(strpos($rc, 'array_merge($haveVals, $wantVals)') !== false,
   'the enum is replaced rather than unioned, so a value only on the live table would be '
 . 'dropped and every row holding it blanked');
$ss = fn_body($mint_src, 'dhcmint_set_state');
ok(strpos($ss, 'SELECT state FROM dhc_mints') !== false,
   'the state is written without being read back, so an ENUM that silently refuses it '
 . 'reads as a successful write for ever');

/*
 * THE DISCOUNT SCHEME IS A PROMISE MADE TO THE ARTIST, so it is pinned.
 * 5 / 10 / 20 by tier and 1% per Diamond Skull, capped at the treasury's
 * whole share -- which is what makes "the artist is paid in full on every
 * mint" true rather than approximately true.
 */
ok(strpos($mint_all, "'innercircle' => 15") !== false,
   'the Inner Circle discount has moved off 15%, which is what leaves the Diamond Skulls '
 . 'room to be worth collecting');
ok(strpos($mint_all, "'member' => 5, 'elite' => 10") !== false,
   'the member and elite discounts have moved from 5 and 10');
$sd = fn_body($mint_all, 'dhcmint_skull_discount');
ok(strpos($sd, 'return $n > 0 ? $n * 5 : 0;') !== false,
   'the skull discount tapers again, so the first skull is worth more than the rest');
ok(strpos(fn_body($mint_all, 'dhcmint_discount'), 'dhcmint_artist_share(') !== false,
   'the discount cap is not derived from the artist share, so the two can drift and a '
 . 'discount can start eating the artist\'s cut');

/*
 * ONE ACTION AT A TIME, DECIDED FROM THE FIGHTER'S OWN STATE.
 *
 * The page used to enable every button from "a Fighter is picked and a wallet
 * is connected", ignoring the state the server had already sent down on the
 * card -- so Prepare on an unapproved Fighter, or Sign before Build, was a
 * press the page invited and the gate refused. A refusal you were invited to
 * earn reads as the software being broken rather than as you being early.
 */
$mint_page = (string) @file_get_contents(__DIR__ . '/dhcmint.php');
/*
 * THE SAME FILE WITH COMMENTS STRIPPED, defined HERE rather than wherever it
 * was first needed.
 *
 * Checks that assert what the CODE does must look at this one: a comment
 * explaining why Escape was removed contains the word Escape, and a lazy
 * match from there ran eighteen thousand characters down to the Close
 * handler's own classList.remove. That has now happened five times in this
 * file.
 *
 * It sat below half the checks that use it, so those read an undefined
 * variable and failed against correct code -- the same ordering trap as
 * $mint_src. Both are now defined at the point the file is read.
 */
$page_code = (string) preg_replace(array('~/\*.*?\*/~s', '~^\s*//.*$~m'), '', $mint_page);
ok(strpos($mint_page, 'function stage()') !== false,
   'nothing decides which step the player is on, so the buttons are back to guessing');
ok(strpos($mint_page, 'function sync()') === false,
   'sync() is back -- that is the function that enabled every button at once');
foreach (array('data-approved', 'data-prepared', 'data-state') as $attr) {
	ok(strpos($mint_page, $attr . '=') !== false,
	   "the card does not carry $attr, so the page cannot know where the player is "
	 . 'without asking the server again');
}
/* The stage function must read all three, or it is guessing from a subset. */
$stg = fn_body($mint_page, 'stage');
ok(strpos($stg, 'dataset.approved') !== false && strpos($stg, 'dataset.prepared') !== false
   && strpos($stg, 'dataset.state') !== false,
   'the step is decided without reading the Fighter\'s own state, which is how a player '
 . 'gets offered a button the gate refuses');

/*
/*
 * EVERY CIP-30 WALLET IS OFFERED EQUALLY.
 *
 * The page used to sort Lace first and draw Eternl as a lesser choice with a
 * warning -- which steered people off a wallet they may already have a
 * Preprod setup in, and the warning was wrong about why: Eternl does not ask
 * for a seed phrase, it simply cannot switch an existing wallet to a testnet,
 * so a separate one has to be created. An inconvenience to mention, not a
 * reason to push somebody off their own wallet.
 */
ok(strpos($page_code, 'seed phrase') === false,
   'the page still claims Eternl asks for a seed phrase, which is not what it does');
ok(!preg_match('~WALLETS\.sort~', $page_code),
   'the wallet list is ranked again, which steers people off a wallet they may already '
 . 'have set up for Preprod');
ok(strpos($mint_page, 'Any Cardano wallet works') !== false,
   'the page does not say any wallet works, so people assume they need the one named');

/* Every step before the signature is reversible and says so. */
ok(substr_count($mint_page, 'Nothing is built or charged') >= 1
   && strpos($mint_page, 'cannot be undone') !== false,
   'the steps do not say what they will and will not do, which is the difference between '
 . 'a flow people finish and one they close');

/*
 * SHARE AT THE ONLY MOMENT ANYONE WILL. And the link has to be the gallery
 * page, which renders a card a crawler can unfurl -- a link to the mint page
 * unfurls nothing and sends a stranger to a login.
 */
ok(strpos($mint_page, 'x.com/intent/post') !== false,
   'there is no way to share a finished mint, at the one moment somebody wants to');
ok(strpos($mint_page, "dhcgallery.php?fighter=' + serial") !== false,
   'the share links to the mint page, which unfurls no card and needs a login');
ok(strpos(fn_body($mint_page, 'shareOn'), 'dhc-card.php?serial=') !== false,
   'the share card is not warmed before X asks for it, so the crawler caches a miss '
 . 'for everybody who sees the post');

/*
 * THE MOMENT IT LANDS. The one irreversible action on the platform used to
 * end in a line of log text. What matters in these checks is that the
 * reassurance is not given before it is true.
 */
$mint_page = (string) @file_get_contents(__DIR__ . '/dhcmint.php');
ok(strpos($mint_page, 'mintPending(') !== false && strpos($mint_page, 'mintLanded(') !== false,
   'there is one ending for submitted and confirmed, so a transaction that was merely '
 . 'accepted would be celebrated as being on chain');
ok(strpos($mint_page, "say('SENT.") !== false || strpos($mint_page, "'SENT. Transaction '") !== false,
   'the submit still reports MINTED, which is a claim the node has not made');
ok(strpos($mint_page, 'watchForBlock(') !== false,
   'nothing watches for the block, so the waiting state never resolves on its own');
/*
 * picked IS A FUNCTION. One call site kept passing it unreferenced, and
 * URLSearchParams stringified the function's own source into fighter_id --
 * the server read 0, answered "no such Fighter", and the watcher retried
 * that for three minutes while the transaction sat on chain with six
 * confirmations. Reported as a mint stuck on "Sent to the chain".
 */
ok(preg_match('~fighter_id:\s*picked\s*[,}]~', $mint_page) !== 1,
   'the fighter id is passed as the function rather than its result, so that request '
 . 'asks the server about Fighter 0');
ok(substr_count($mint_page, 'picked()') >= 5,
   'some call sites stopped using picked(), which is how one of them came to send '
 . 'a function where an id belongs');

/* The wait reports the chain's own answer rather than spinning. */
ok(strpos($mint_page, 'function watchSay(') !== false,
   'the waiting screen is a bare spinner, which after two minutes reads as a hang');
ok(strpos($mint_page, 'Koios') !== false && strpos($mint_page, 'confirmation') !== false,
   'the wait does not say who was asked or what they answered');
ok(strpos($mint_page, "tries >= 36") !== false,
   'the poll has no limit, so a transaction that never lands spins a ring for ever');
/*
 * The rAF loop must not be entered with a hand-made timestamp. frame(0) left
 * t0 at 0 -- falsy, so the `if (!t0)` guard never replaced it -- and frame
 * two arrived with a real document timestamp that blew past the budget
 * immediately. The celebration was one frame long and vanished.
 */
ok(strpos($mint_page, 'requestAnimationFrame(function frame') !== false
   && strpos($mint_page, 't0 === null') !== false,
   'the spark loop seeds its clock with a falsy timestamp, so it stops after one frame');
/*
 * A SLOW STEP MUST NOT LOOK LIKE A DEAD ONE. Reported live: "I just hit build
 * transaction and it has stalled." Nothing was broken -- the build is a round
 * trip to Koios with a 25s server budget -- but the page showed one static
 * line and a disabled button, which is indistinguishable from dead on the
 * screen right before a signature.
 */
ok(strpos($mint_page, 'function working(') !== false,
   'a slow step gives no sign of life, so waiting is indistinguishable from broken');
ok(substr_count($mint_page, 'working(') >= 3,
   'only one of the slow steps counts up; prepare and build both wait on a network');
ok(strpos($mint_page, "said(msg + (s >= 3") !== false,
   'the elapsed time is never shown, which is the whole point of the heartbeat');
ok(strpos($mint_page, 'Nothing has been charged and nothing is on chain') !== false,
   'a timeout does not say whether anything was charged, which is the first thing '
 . 'somebody wants to know when a mint appears to fail');
ok(strpos($mint_page, 'prefers-reduced-motion') !== false,
   'the celebration animates regardless of whether the viewer can stand it');
/* The art is cloned from the page, not fetched: a gateway that takes four
   seconds would put a grey box in the middle of the one screen that must
   feel certain. */
/*
 * THE CONFIRMATION SHOWED AN EMPTY FRAME. It cloned from '.dm-f.sel .dm-art'
 * and the rewrite that collapses the grid stopped setting that class, so the
 * query found nothing and the guard returned early -- a blank box at the one
 * moment the artwork is the entire point. Caught on a real mint, not here.
 *
 * It clones from the card ELEMENT now. A reference cannot fall out of step
 * with a class name, which is why this asserts the absence of that selector
 * as well as the presence of the right one.
 */
ok(strpos($page_code, 'cloneArt(') !== false,
   'the overlay does not show the Fighter they minted, which is the only image that '
 . 'means anything on that screen');
/*
 * AND THE BIG VIEWS USE THE 1000px ART. The grid is a hundred thumbnails and
 * 250 is right for them; the stage draws the same Fighter at up to 440 and
 * the confirmation at 340, so cloning the card's layers unchanged stretched
 * a 250px image to nearly twice its size on the two screens where somebody
 * is actually looking at the art -- one of them immediately before signing.
 */
ok(strpos($page_code, "replace('/250/', '/1000/')") !== false,
   'the stage and the confirmation upscale the 250px thumbnail, so the art is blurry on '
 . 'the two screens that exist to show it');
ok(substr_count($page_code, 'cloneArt(') >= 3,
   'only one of the two big views was moved to the full-size art');
ok(strpos($mint_page, "querySelector('.dm-f.sel .dm-art')") === false,
   'the artwork is found by a CSS class again, which is how it came to show nothing');
ok(strpos($mint_page, 'dhcmint_explorer_base(') !== false,
   'the explorer link is built in the page rather than from the one function that knows '
 . 'preprod and mainnet are different sites');

/* AND THE PLAYER'S OWN POLL MUST CONFIRM PROPERLY. The normal case is a
   browser sitting on the page watching -- if that path writes the state and
   skips reconciliation, the platform believes a Fighter is minted while
   nothing links it to an asset. */
$st_src = (string) @file_get_contents(__DIR__ . '/ajax/mint-status.php');
ok(strpos($st_src, 'dhcmint_refresh(') !== false,
   'mint-status confirms the row itself, skipping the nfts record and the announcement');
ok(!preg_match("~dhcmint_set_state\([^)]*'confirmed'~", $st_src),
   'mint-status still writes confirmed directly, which is the same decision made twice '
 . 'and made less');

/*
 * APPROVAL IS A YES TO A BUILD, NOT TO A ROW.
 *
 * Without binding it to the trait set, a player could ask, be approved,
 * rebuild the Fighter into something nobody has looked at, and mint it on the
 * old yes -- the review bypassed by using it first. Bound to traits_hash,
 * which is rewritten on every save, so an edit lapses the approval with no
 * window between the two and nothing to remember to invalidate.
 */
ok(strpos($mint_src, "'approved_hash'") !== false,
   'an approval does not record WHAT was approved, so it covers whatever the Fighter '
 . 'becomes next');
$gt = substr($mint_src, strpos($mint_src, 'function dhcmint_gate('), 14000);
ok(strpos($gt, 'hash_equals(') !== false,
   'the gate accepts any approval without checking it is still the same Fighter, so '
 . 'approve-then-change-then-mint walks straight through the review');
ok(strpos($gt, "\$approvedHash !== ''") !== false,
   'rows approved before this existed are refused, which un-approves finished work '
 . 'instead of closing a hole');
ok(strpos(fn_body($mint_src, 'dhcmint_approve'), 'traits_hash') !== false,
   'approving does not record the trait set it approved');

/*
 * IT IS A TEST AND THE PAGE SAYS SO MORE THAN ONCE. Somebody who skims and
 * comes away believing they minted a collectible has been misled by us.
 */
ok(strpos($mint_page, "'Test Mint a Fighter'") !== false,
   'the heading does not say this is a test');
ok(strpos($mint_page, "'Sign and test mint'") !== false,
   'the button that takes the signature does not say which chain it is on');
ok(strpos($mint_page, 'whether Skulliance exists or not') === false,
   'the page tells players their Fighter outlives the platform, which reads as the '
 . 'platform going away');

/*
 * THE TOKEN MUST NAME WHAT THE PICTURE SHOWS. Driven, not grepped.
 *
 * dhcf_layers() drops a headgear or companion the head refuses, so it never
 * appears in the art. dhcmint_metadata() walked the RAW stored traits and
 * named it anyway -- so a Fighter carrying a refused headgear would have
 * minted with that headgear in its permanent on-chain metadata and absent
 * from its own image. The reviewer could not have caught it: the composite
 * they approve is the correct one.
 *
 * This builds metadata for a pair the rules refuse and asserts the trait is
 * not in it. Verified by reverting the fix, which puts "Merged Mask" back.
 */
if (defined('DHCF_HEADGEAR_EXCLUDED_BY_HEAD')) {
	$x_block = DHCF_HEADGEAR_EXCLUDED_BY_HEAD;
	$x_head  = array_key_first($x_block);
	$x_gear  = $x_block[$x_head][0];
	$x_idx   = json_decode((string) @file_get_contents(__DIR__ . '/dhc/web/trait-index.json'), true) ?: array();
	$x_torso = !empty($x_idx['torso']) ? array_key_first($x_idx['torso']) : '';

	ok(function_exists('dhcf_effective_traits'),
	   'there is no single place that resolves what a Fighter actually wears, so the '
	 . 'picture and the token each decide for themselves');

	if ($x_torso !== '' && function_exists('dhcmint_metadata')) {
		$x_meta = array();
		try {
			$x_meta = dhcmint_metadata(array('serial' => 999, 'name' => 'Harness'),
				array('torso' => $x_torso, 'head' => $x_head, 'headgear' => $x_gear),
				'bafyHARNESS', 'preprod');
		} catch (Exception $e) { $x_meta = array('ERROR' => $e->getMessage()); }

		ok(!isset($x_meta['Headgear']),
		   'the token names a headgear the head refuses -- it is dropped from the picture '
		 . 'and written into permanent metadata, so the art and the token disagree for ever');
		ok(isset($x_meta['Head']),
		   'the resolver has removed more than the refused trait');
	}

	/* And the picture must still not draw it, or the fix moved the bug. */
	if (function_exists('dhcf_layers')) {
		$x_cats = array_map(function ($l) { return $l['cat']; },
			dhcf_layers(array('torso' => $x_torso, 'head' => $x_head, 'headgear' => $x_gear), __DIR__));
		ok(!in_array('headgear', $x_cats, true),
		   'the refused headgear is drawn after all, so the token is right and the art is wrong');
	}
}

/*
 * REVISE IS NOT A REFUSAL AND NOT A STATE CHANGE.
 *
 * The row stays 'requested' and stays on the review list, because what is
 * usually being waited on is OUR art -- two layers in the wrong order -- and
 * the Fighter is fine. Moving it to 'rejected' would drop it off the queue,
 * which is exactly where it has to stay: the queue is the to-do list and the
 * item is not done.
 */
ok(function_exists('dhcmint_revise'), 'there is no way to say "not yet" without refusing');
$rv = fn_body($mint_src, 'dhcmint_revise');
ok(strpos($rv, "'rejected'") === false,
   'a revise note rejects the Fighter, which drops it off the queue it needs to stay on');
ok(strpos($rv, "(string) \$row['state']") !== false,
   'the state is written as a literal rather than preserved, so a revise silently moves '
 . 'the row somewhere');
ok(strpos($rv, "\$note === ''") !== false,
   'a revise note can be sent empty, and a delay with no explanation is just a delay');
ok(strpos($rv, "\$x['discord_id']") !== false,
   'the player is not told, so the note exists only on a page they have no reason to open');
ok(strpos((string) @file_get_contents(__DIR__ . '/admin-mint-queue.php'), "value=\"revise\"") !== false,
   'the review page has no revise button');

/*
 * THE PICTURE IS THE POST. The request and approval announcements fire while
 * there is deliberately no pinned image -- nothing is rendered or pinned
 * until a human says yes -- so they fell back to the default skull on the one
 * post whose entire purpose is showing somebody some art.
 */
ok(function_exists('dhcmint_card_url'), 'there is no picture for an announcement made before pinning');
foreach (array('dhcmint_request', 'dhcmint_approve', 'dhcmint_revise') as $fn) {
	ok(strpos(fn_body($mint_src, $fn), 'dhcmint_card_url(') !== false,
	   "$fn announces without a picture of the Fighter it is about");
}
/* dhc-card.php, not a second renderer: it already draws the 1200x630
   composite for link unfurls and caches on traits_hash, so an edited Fighter
   gets a new picture with nothing to remember. */
ok(strpos(fn_body($mint_src, 'dhcmint_card_url'), 'dhc-card.php') !== false,
   'the announcement renders its own card rather than reusing the one that already '
 . 'exists and already handles the edited-Fighter case');
ok(strpos($mint_page, "warm.src = 'dhc-card.php?serial='") !== false,
   'the card is not warmed before the announcement, so Discord can fetch it mid-render '
 . 'and cache the miss for everyone who sees the post');

/*
 * THE SORT VOCABULARY IS SHARED WITH THE ROSTER. "Deadliest" meaning POW
 * alone on one page and maxHp x power on another is a bug this codebase has
 * already had once.
 */
ok(strpos($mint_page, "deadliest:") !== false
   && preg_match("~deadliest:.*?snum\(b, 'hp'\) \* snum\(b, 'pow'\)~s", $mint_page) === 1,
   'Deadliest does not mean hp x pow here, so one word means two things across the platform');
ok(strpos($mint_page, "hardest:") !== false && strpos($mint_page, "toughest:") !== false,
   'the picker is missing axes the roster offers, so sorting means something different '
 . 'depending on which page you came from');

/* Minting is not a game. */
$hdr = (string) @file_get_contents(__DIR__ . '/header.php');
ok(strpos($hdr, 'dhcmint.php') !== false, 'the mint has fallen out of the nav entirely');
$playAt = strpos($hdr, 'dhcfighters.php');
$nftAt  = strpos($hdr, 'my-nfts.php');
ok(strpos($hdr, 'dhcmint.php') > $nftAt,
   'the mint is back under Play, which tells people they are about to play something '
 . 'rather than buy something');

/*
 * THE CONFIRMATION CLOSES ON A CLICK AND NOTHING ELSE.
 *
 * It had an Escape handler on the usual reasoning. Escape is also what you
 * press to dismiss a wallet popup, and that press lands here a moment later
 * -- the owner lost the screen mid-share. What goes with it exists nowhere
 * else at that moment: the hash, the explorer link and the Share button.
 */
ok(strpos($page_code, 'Escape') === false,
   'Escape still closes the confirmation, and Escape is what dismisses a wallet popup');
ok(strpos($mint_page, "doneEl.querySelector('.shut').onclick") !== false,
   'there is no way to close the confirmation at all');

/*
 * WALLETS IS DISCOVERED BEFORE ANYTHING RENDERS.
 *
 * It was declared below render() and below the ?fighter= deep-link that calls
 * it. `var` hoists the name and not the value, so landing on a Fighter whose
 * next step was the wallet -- every deep-link from the Fighter panel onto an
 * approved build, and every Fighter whose token is behind -- read .length off
 * undefined, threw, and took the rest of the script with it. No buttons, and
 * nothing after that line ever ran. Found on the live page, in the console,
 * not here.
 */
ok(strpos($page_code, 'var WALLETS') < strpos($page_code, 'function render()'),
   'the wallet list is declared after the function that reads it, so a deep-link to a '
 . 'Fighter needing a wallet throws before drawing a single button');

/*
 * EVERY ANNOUNCEMENT, AUDITED AS A SET rather than fixed one report at a
 * time. Five of them: asked, approved, held, minted, and changed after
 * minting. Each must reach the mints channel, ping the one person who is
 * waiting, and carry a picture. The count below is derived from this list,
 * so adding a path here is the whole job -- a number typed in two places is
 * a number that disagrees with itself.
 */
$ann_paths = array(
	'dhcmint_request' => 'dhcmint_reviewer_id()',   /* whoever reviews is waiting */
	'dhcmint_approve' => "\$x['discord_id']",        /* the player is waiting */
	'dhcmint_revise'  => "\$x['discord_id']",
	'dhcmint_refresh' => 'dhcmint_discord_id(',
	/* A minted Fighter changed after the fact: the reviewer is the one
	   waiting, because nothing can be updated until it is looked at. */
	'dhcmint_announce_stale' => 'dhcmint_reviewer_id()',
);
/* Every announcement names WHOSE Fighter it is. The request post did not,
   and with several people minting the reviewer could not tell a first-timer
   from somebody on their fifth, nor chase the right person about a build. */
foreach (array('dhcmint_request', 'dhcmint_approve', 'dhcmint_revise') as $fn) {
	ok(strpos(nocomm(fn_body($mint_src, $fn)), 'username') !== false,
	   "$fn announces without saying whose Fighter it is");
}
foreach ($ann_paths as $fn => $who) {
	$bodyf = nocomm(fn_body($mint_src, $fn));
	ok(strpos($bodyf, 'dhcmint_announce(') !== false, "$fn does not announce at all");
	ok(strpos($bodyf, $who) !== false,
	   "$fn announces without pinging the person who is actually waiting on it");
}
ok(substr_count(nocomm($mint_src), 'dhcmint_announce(') === count($ann_paths) + 1,
   'an announcement path has been added or lost without this audit noticing'
 . ' -- ' . substr_count(nocomm($mint_src), 'dhcmint_announce(') . ' calls against '
 . (count($ann_paths) + 1) . ' audited (the paths above, plus the function itself)');

/*
 * AND A CONFIRMATION CAN ONLY BE CLAIMED ONCE.
 *
 * Two things call dhcmint_refresh() and neither knows about the other: the
 * site-wide sweep, and the minting player's browser polling mint-status.
 * Both read 'submitted', both ask Koios, both get a confirmation -- and
 * before the conditional write, both announced. Two "Minted" posts for one
 * token, and eventually two payouts of the mainnet reward.
 */
$rf3 = nocomm(fn_body($mint_src, 'dhcmint_refresh'));
ok(strpos($rf3, "WHERE id=%d AND state='submitted'") !== false,
   'the confirmation is written unconditionally, so two callers racing both announce '
 . 'the same mint');
ok(strpos($rf3, 'affected_rows !== 1') !== false,
   'nothing checks which caller won the race, so the guard decides nothing');
ok(strpos($rf3, 'affected_rows') < strpos($rf3, 'dhcmint_announce('),
   'the announcement fires before the row is claimed, which is the race it is meant '
 . 'to prevent');

/*
 * THE SAME DECISION ANNOUNCES ONCE, and a dynamic image URL never uploads a
 * script.
 */
$ap3 = nocomm(fn_body($mint_src, 'dhcmint_approve'));
ok(strpos($ap3, 'hash_equals($was, $hash)') !== false,
   'approving the same build twice announces twice, pinging the player for one decision');
ok(strpos($ap3, '$isUpdate') !== false,
   'an already-minted Fighter is told it is "cleared to mint", which sends its owner '
 . 'looking for a mint button that is not there');
$wh_src = nocomm((string) @file_get_contents(__DIR__ . '/webhooks.php'));
ok(strpos($wh_src, "PATHINFO_EXTENSION") !== false,
   'skl_local_image_path() uploads whatever file a URL path lands on -- parse_url drops '
 . 'the query string, so dhc-card.php?serial=1 posted the PHP SOURCE as the image');

/*
 * AND THE REVIEW IT WAITS FOR HAS TO EXIST.
 *
 * The server refused an unapproved update with "it is in the queue, and you
 * will be told the moment it is cleared" -- while the admin page listed those
 * Fighters in a read-only alarm table headed "should always be empty", with
 * nothing to press. The refusal promised a queue that could not clear it.
 */
$q_src = (string) @file_get_contents(__DIR__ . '/admin-mint-queue.php');
ok(strpos($q_src, 'should always be empty') === false,
   'changed Fighters are still filed as an alarm, so the message telling the player they '
 . 'are in a queue is not true');
ok(preg_match('~mq_stale.*?value="approve"~s', $q_src) === 1,
   'a changed Fighter cannot be approved from the review page, so nothing can ever clear '
 . 'it and the player waits for ever');
/*
 * ONE DEFINITION OF "BEHIND", used by the player's page and the review list
 * alike. They disagreed once -- the page offered an update and the queue said
 * zero -- because the queue asked SQL a proxy question (a flag, or a
 * mismatched approved_hash) about a row that had neither.
 */
ok(strpos(nocomm(fn_body($mint_src, 'dhcmint_stale_list')), 'dhcmint_datum_behind(') !== false,
   'the review list decides staleness differently from the page that sends people to it');
/*
 * AND IT SEPARATES "NEEDS A HUMAN" FROM "TOKEN IS BEHIND".
 *
 * Those are different questions with different answers: the token stays
 * behind until the owner pushes the update, but the review is done the
 * moment it is approved. Answering both with one list meant approving
 * changed nothing on screen -- reported as "I hit looks right but it won't
 * clear the queue".
 */
ok(strpos(nocomm(fn_body($mint_src, 'dhcmint_stale_list')), 'needs_review') !== false,
   'the list cannot tell a Fighter waiting on a reviewer from one waiting on its owner, '
 . 'so approving one leaves it sitting there and reads as a dead button');
ok(strpos($q_src, 'needs_review') !== false && strpos($q_src, 'mq_cleared') !== false,
   'the review page does not act on that split, so approving still changes nothing '
 . 'visible');
ok(preg_match('~mq_stale.*?mq-zoom~s', $q_src) === 1,
   'the changed build cannot be inspected, which is the one thing the reviewer needs to '
 . 'see before clearing it');

/* And the player is told to wait rather than handed a button that refuses. */
ok(strpos($page_code, "'stale-wait'") !== false,
   'the page offers Update before the new build has been looked at, so the only way to '
 . 'learn it is not approved is to press it and collect a refusal');
ok(strpos($page_code, "approved_hash") !== false || strpos($mint_page, 'approved_hash') !== false,
   'the card does not know whether THIS build was approved, only that something once was');

/*
 * AN UPDATE GOES THROUGH THE SAME REVIEW AS A MINT. It rewrites the artwork
 * as well as the words, so it can introduce exactly the layer collisions the
 * queue exists to catch -- to a token that is already out in the world.
 *
 * It reuses approved_hash rather than inventing a second approval: that
 * column already records WHAT was approved, so one comparison answers it for
 * a first mint and an update alike, and there is nothing to keep in step.
 */
$up_src = (string) @file_get_contents(__DIR__ . '/ajax/mint-update.php');
ok(strpos($up_src, 'dhcmint_approval_required(') !== false,
   'an update skips the review, so a changed Fighter can rewrite a live token with art '
 . 'nobody has looked at');
ok(strpos($up_src, 'approved_hash') !== false,
   'the update invents its own approval rather than reusing the one that records what '
 . 'was approved');
/* Approving a minted Fighter must not rewind it out of its minted state. */
$ap2 = nocomm(fn_body($mint_src, 'dhcmint_approve'));
ok(strpos($ap2, "array('submitted', 'confirmed')") !== false,
   'approving a changed mint writes "approved" over "confirmed", which un-mints it and '
 . 'offers the Fighter for minting a second time');
/* And the player must send what the server needs to build with. */
ok(strpos($page_code, 'mint-update.php') !== false
   && preg_match('~getUtxos\(\).*?mint-update\.php~s', $page_code) === 1,
   'the update posts no UTxOs, so the server answers "your wallet reported nothing to '
 . 'spend" at a wallet that is full');

/*
 * THE OPTIONAL TIP.
 *
 * One price has to serve everybody, and some people would give more --
 * mostly because the artist's share is what commissions the next traits.
 * Asking lets the price stay low without losing them. It is not a second
 * price: off by default, named before signing, and it says where it goes.
 */
ok(function_exists('dhcmint_tip_max') && dhcmint_tip_max() > 0,
   'a tip has no ceiling, so a stray keystroke or a tampered request builds a '
 . 'transaction asking for somebody\'s whole wallet');
$pm = nocomm(fn_body($mint_src, 'dhcmint_payments'));
ok(strpos($pm, 'min((float) $tipUsd, (float) dhcmint_tip_max())') !== false,
   'the tip is not clamped where it is understood, so every caller has to remember to');
ok(strpos($pm, "in_array(\$tipTo, dhcmint_tip_destinations(), true)") !== false,
   'a destination nobody offers is accepted');
/*
 * ADDED AFTER THE DISCOUNT AND NEVER DISCOUNTED. A discount reduces what WE
 * ask for; shaving 25% off a gift because the giver holds a Diamond Skull is
 * spending their generosity on their own discount.
 */
ok(strpos($pm, '$tipLov') > strpos($pm, "\$off     = (int) floor"),
   'the tip is folded in before the discount, so a holder\'s tip is quietly reduced');
ok(strpos($pm, "\$tipArtist = (int) floor(\$tipLov * \$share / 100)") !== false,
   'a split tip does not follow the same split the mint uses');

/* Offered at the build step, off by default, and only where it can land. */
ok(strpos($page_code, 'function tipUi(') !== false, 'there is no way to add a tip');
ok(strpos($page_code, 'TIPPING') !== false,
   'the tip is offered even where no payout address is configured, which is an offer to '
 . 'send somebody\'s money nowhere');
ok(strpos($page_code, "tipUsd = 0") !== false,
   'the tip does not start at nothing, and a tip that is on by default is not a tip');
ok(strpos($page_code, 'tip_usd: tipUsd') !== false,
   'the chosen tip never reaches the build, so it is collected and ignored');
ok(strpos($page_code, 'Includes your $') !== false,
   'the confirmation does not name the tip, so nobody can check the extra they chose is '
 . 'in the number they are about to sign');

/* And the share survives losing that screen, because a reload still will. */
ok(substr_count($page_code, 'shareUrl(') >= 3,
   'sharing exists only on the confirmation overlay, so losing that screen loses the '
 . 'only route to posting it');
/*
 * A SHARE WITH NO TAGS IS A POST NOBODY CAN FOLLOW BACK -- the artist gets no
 * credit and the project gets no reach, which are the two reasons to post it.
 * The first mint shared from this page went out with neither.
 */
ok(strpos($mint_page, '@MMAXI404') !== false,
   'the share does not credit the artist whose work is in the picture');
ok(strpos($mint_page, '@skulliance') !== false,
   'the share does not tag the project, so it reaches nobody who is not already here');
/*
 * ALWAYS TAGGED, with no exception for the owner. The showcase variant in
 * dhc-fighter-modal.php is for user 1 sharing SOMEBODY ELSE'S Fighter; on
 * this page you can only mint your own, so it cannot arise -- and gating it
 * on "is user 1" sent the owner's first share out tagging nobody, because
 * being user 1 here is not the same as posting as the project on X.
 */
ok(strpos($page_code, 'SHARE_TAIL') !== false
   && strpos($page_code, 'Join @skulliance') !== false,
   'the share tail is conditional again, so somebody posts without tagging the project');
ok(preg_match('~SHARE_TAIL[^;]*\?~s', $page_code) !== 1,
   'the tail has a branch in it, and the branch is how the tags went missing');
/* One builder, because two copies of the wording is how one loses the tags. */
ok(substr_count($page_code, 'x.com/intent/post') === 1,
   'the post is assembled in more than one place, which is how the tags went missing '
 . 'from one of them');

/*
 * A MINTED FIGHTER CAN CHANGE, AND THEN THE TOKEN OWES AN UPDATE.
 *
 * dhcf_update_fighter() used to refuse outright and tell the player to "use
 * Update on the mint page" -- a page with no Update on it. The only route was
 * the admin rehearsal page, so the advice was a loop with no exit, and
 * dhcmint_mark_stale() sat below a return that could never be passed.
 */
$fl2 = (string) @file_get_contents(__DIR__ . '/dhcfighters-lib.php');
ok(strpos($fl2, 'changing it means rewriting its record') === false,
   'a minted Fighter still cannot be changed, so the CIP-68 update path is unreachable');
ok(strpos($fl2, 'dhcmint_holds_nft(') !== false,
   'anyone can change a minted Fighter, not only whoever holds the token');
ok(strpos($mint_page, "=== 'stale'") !== false || strpos($mint_page, "'stale'") !== false,
   'the mint page has no state for a Fighter whose token is behind');
ok(strpos($page_code, 'mint-update.php') !== false
   && strpos($page_code, 'mint-update-submit.php') !== false,
   'the player cannot build or submit an update, so only an admin can ever exercise '
 . 'the one capability CIP-68 was chosen for');
/* Stale is MORE specific than minted, so it has to be tested first. */
$stg2 = nocomm(fn_body($mint_page, 'stage'));
ok(strpos($stg2, "'stale'") < strpos($stg2, "'minted'"),
   'a stale Fighter reads as merely minted, so it offers an explorer link to a datum '
 . 'that is out of date and nothing to do about it');
/* And the flag has to clear, or it offers Update for ever. */
ok(strpos((string) @file_get_contents(__DIR__ . '/ajax/mint-update-submit.php'), "'datum_stale' => 0") !== false,
   'a successful update leaves the Fighter marked stale, so it keeps asking to be '
 . 'updated and never leaves the admin alarm list');

/* The artwork has to come from a gateway that answers the outside world. */
$pi = fn_body($mint_src, 'dhcmint_public_image') . fn_body($mint_src, 'dhcmint_gateway_base');
ok(strpos($pi, 'ipfs_gateways()') !== false,
   'the announced image uses a hardcoded gateway rather than the measured list');
/*
 * AND THE FILE THAT DEFINES ipfs_gateways() IS ACTUALLY LOADED.
 *
 * Second time in this library. The call sits behind a function_exists()
 * guard, nothing required lib/ipfs-gateways.php, and so the guard did its job
 * silently and every announcement fell back to ipfs.io -- which that same
 * file records as answering this server with 429. A guard over a missing
 * dependency does not prevent a failure, it converts a fatal into a wrong
 * answer, which is the harder one to notice.
 */
$mint_code = (string) preg_replace(array('~/\*.*?\*/~s', '~^\s*//.*$~m'), '', $mint_src);
ok(preg_match('~require(_once)?[^;]*ipfs-gateways~', $mint_code) === 1,
   'dhcmint-lib calls ipfs_gateways() without loading the file that defines it, so the '
 . 'guard silently falls back to a gateway measured as refusing this server');
ok(strpos($pi, 'ipfs.io') === false && strpos(fn_body($mint_src, 'dhcmint_gateway_base'), "'https://ipfs.io") === false,
   'ipfs.io is the fallback, and lib/ipfs-gateways.php records it as 429 to this server');

ok(strpos($pi, 'mypinata.cloud') === false,
   'the announced image points at our dedicated gateway, which answers 403 to everybody else');

/*
 * ASKING FOR APPROVAL CANNOT REQUIRE APPROVAL, and the exemption must be a
 * per-call flag rather than a setting. The first version toggled the approval
 * setting off and back around the call, which would have let any OTHER player
 * mint unapproved during the window -- a race on the one control that exists
 * to stop that.
 */
$rq_src = (string) @file_get_contents(__DIR__ . '/ajax/mint-request.php');
ok($rq_src !== '', 'ajax/mint-request.php is missing, so a player cannot ask');
ok(strpos($rq_src, "dhcmint_set_setting(\$conn, 'approval_") === false,
   'the request endpoint toggles the approval setting, which exempts everybody else too');
ok(strpos($rq_src, 'dhcmint_gate($conn, $user_id, $id, $network, true)') !== false,
   'the request endpoint does not use the per-call approval exemption');
ok(strpos($rq_src, 'dhcmint_render(') === false && strpos($rq_src, 'ipfs_pin(') === false,
   'asking renders or pins, so a refused request spends a slot of a finite tier');
ok(strpos((string) @file_get_contents(__DIR__ . '/admin-lib.php'), "'mintqueue'") !== false,
   'the mint queue is not in the admin nav, so nobody will find it');

/* ---------------------------------------------------------------- */
echo "\nthe chain and the platform agree about ownership\n";

/* CIP-14, against the published vector. nfts.asset_id has always held the
   fingerprint, so policy+name would be invisible to every existing query. */
ok(cardano_asset_fingerprint('7eae28af2208be856f7a119668ae52a49b73725e326dc16579dcc373', '')
   === 'asset1rjklcrnsdzqp65wjgrg55sy9723kw09mlgvlc3',
   'cardano_asset_fingerprint() disagrees with the published CIP-14 test vector');

$rc = substr($mint_src, strpos($mint_src, 'function dhcmint_reconcile('), 12000);
ok(strpos($rc, 'cardano_asset_fingerprint(') !== false,
   'the nfts row is keyed on something other than a CIP-14 fingerprint, so nothing will find it');
ok(strpos($rc, 'cardano_cip68_asset_name(222') !== false,
   'reconciliation records the wrong token -- the (100) reference is ours, the (222) is owned');
ok(strpos($rc, 'createNFT(') !== false, 'reconciliation does not create an nfts row');

/*
 * POSITIVE SIGHTING ONLY. verify's sweep sets nfts.user_id = 0 for an asset
 * it did not see this pass, and an asset goes unseen for reasons that have
 * nothing to do with ownership. Treating absence as a sale would take a
 * Fighter off somebody who still owns it.
 */
$fo = substr($mint_src, strpos($mint_src, 'function dhcmint_follow_owners('), 12000);
ok(strpos($fo, 'n.user_id > 0') !== false,
   'the ownership follow acts on absence, so an unseen asset would strip its owner');
ok(strpos($fo, 'n.user_id <> f.user_id') !== false,
   'the ownership follow does not compare holder against the Fighter owner');
ok(strpos($fo, "state = 'confirmed'") !== false,
   'the ownership follow acts on mints that have not confirmed');

/* submitted is not minted. */
$rf = substr($mint_src, strpos($mint_src, 'function dhcmint_refresh('), 12000);
ok(strpos($rf, 'tx_status') !== false, 'nothing asks the chain whether a submitted mint landed');
ok(strpos($rf, 'dhcmint_reconcile(') !== false,
   'a confirmed mint never gets its nfts row, so the platform cannot see it');

/* And a re-kitted Fighter leaves the chain behind. */
/*
 * THE STALE FLAG IS A SAFETY NET AND IS NOW UNREACHABLE BY DESIGN -- the
 * minted check returns before the transaction, so an edit that could make a
 * datum stale never gets as far as committing. It stays wired because if that
 * early return is ever removed, this is what catches the consequence.
 *
 * The window is sized generously on purpose: this check failed once for no
 * reason except that the minted check added thirty lines above it and pushed
 * it out of a 6000-character slice. A check that fails on an unrelated edit
 * teaches you to ignore the file.
 */
ok(strpos($fl_src, 'dhcmint_mark_stale(') !== false,
   'the stale-datum safety net is gone from dhcfighters-lib.php');
/* Comments stripped: the refusal block above the save now EXPLAINS that
   dhcmint_mark_stale() runs below, and the explanation sits before the
   commit -- so a raw search found the comment, not the call. */
$uf = nocomm(substr($fl_src, strpos($fl_src, 'function dhcf_update_fighter('), 12000));
ok(strpos($uf, 'dhcmint_mark_stale(') > strpos($uf, '$conn->commit()'),
   'the datum is flagged stale before the edit commits, so a rollback leaves a false flag');

/* ---------------------------------------------------------------- */
echo "\nthe mint stops itself before storage runs out\n";

/*
 * TWO THINGS WERE WRONG AND BOTH WERE QUIET. Headroom counted only OUR OWN
 * mint images and called it the account's usage, while sixteen files and
 * 24.68 MB of other things sat in the same account. And it measured FILE
 * COUNT, which is not the limit that binds: the free tier is 500 files AND
 * 1 GB, and at 4.44 MB per image the gigabyte ran out after 225 mints with
 * 275 file slots still reading as free.
 */
ok(function_exists('ipfs_byte_cap') && ipfs_byte_cap('pinata') > 0,
   'there is no byte cap recorded, so headroom cannot measure the limit that binds');
ok(function_exists('ipfs_account_usage'),
   'nothing asks the provider what is actually pinned, so other files go uncounted');
$hr = substr($mint_src, strpos($mint_src, 'function dhcmint_pin_headroom('), 12000);
ok(strpos($hr, 'ipfs_account_usage(') !== false,
   'headroom still counts only our own rows, missing everything else in the account');
ok(strpos($hr, 'byteCap') !== false && strpos($hr, 'fileFrac') !== false,
   'headroom measures one limit, not both');
ok(strpos($hr, "'exact'") !== false,
   'an estimated headroom is not flagged as one, so an undercount reads as fact');

/* And the gate stops, rather than warning somebody who may not be looking. */
$gate2 = substr($mint_src, strpos($mint_src, 'function dhcmint_gate('), 12000);
ok(strpos($gate2, 'dhcmint_pin_headroom(') !== false,
   'the mint does not check storage, so it would fail mid-mint with a paid fee and no artwork');
ok(strpos($gate2, 'dhcmint_pin_reserve(') !== false,
   'there is no reserve, so the mint runs to the wall instead of stopping with room to migrate');
ok(function_exists('dhcmint_pin_reserve'), 'dhcmint_pin_reserve() is missing');

/* ---------------------------------------------------------------- */
echo "\nrunning out of one provider is not running out\n";

/*
 * A CID IS A HASH OF THE BYTES, so the same image pinned anywhere produces
 * the same ipfs:// URI. Moving to another provider changes nothing about any
 * token already minted -- no datum to rewrite, nobody to tell. That is what
 * makes a fallback safe rather than a migration.
 */
ok(function_exists('ipfs_provider_chain'), 'there is no provider chain, so one full account is a wall');
$ip = (string) file_get_contents(__DIR__ . '/lib/ipfs-lib.php');
$pf = substr($ip, strpos($ip, 'function ipfs_pin('), 12000);
ok(strpos($pf, 'foreach (ipfs_provider_chain()') !== false,
   'ipfs_pin() still asks one provider and gives up if it says no');
ok(strpos($pf, "\$r['provider'] = \$p") !== false,
   'the pin does not record WHICH provider took it, so nothing knows where the artwork lives');

/*
 * THE VAULT IS WHAT MAKES SWITCHING TRUE. Every pinned file is kept by CID,
 * so a provider going away costs an upload rather than the artwork -- and it
 * hard-coded .png, which was correct until the mint moved to WebP. Insurance
 * that mislabels what it stores does not pay out.
 */
ok(strpos($pf, "ipfs_vault() . '/' . \$r['cid'] . '.png'") === false,
   'the vault still names every file .png regardless of what it is');
ok(strpos($pf, 'PATHINFO_EXTENSION') !== false,
   'the vault does not keep the real extension');

/* ---------------------------------------------------------------- */
echo "\nthe minted image is lossless\n";

/*
 * MEASURED ON A REAL FIGHTER at 2500px: PNG 4.44 MB, WebP lossless 2.33 MB --
 * 48% smaller and pixel-identical. Storage, not file count, is what binds the
 * free IPFS tier, so that is 225 mints against 428, and the platform already
 * has more than 400 Fighters.
 *
 * LOSSY WAS OFFERED AND REFUSED. q90 is 0.73 MB with a mean error of
 * 1.05/255, but the worst single channel moved by 100 -- and this is
 * hard-edged line art, where that lands on the edges. An average is the wrong
 * statistic for a picture.
 */
$rd = substr($mint_src, strpos($mint_src, 'function dhcmint_render('), 12000);
ok(strpos($rd, 'IMG_WEBP_LOSSLESS') !== false,
   'the minted image is not written as LOSSLESS WebP');
ok(strpos($rd, 'imagepng(') === false,
   'the mint still writes PNG, which is twice the size for an identical picture');
ok(strpos($mint_src, "'mediaType' => 'image/webp'") !== false,
   'the datum still declares image/png while the bytes are WebP');

/* The pin must declare what it is actually holding. */
$ipfs_src = (string) file_get_contents(__DIR__ . '/lib/ipfs-lib.php');
ok(strpos($ipfs_src, 'ipfs_media_type($path)') !== false,
   'the pin hard-codes image/png, so a gateway would serve WebP bytes as a PNG');
ok(ipfs_media_type('/tmp/x.webp') === 'image/webp' && ipfs_media_type('/tmp/x.png') === 'image/png',
   'ipfs_media_type() does not map extensions correctly');

/* And nothing may still ask for a .png temp file or pin name. */
foreach (array('mint-prepare', 'mint-update') as $ep) {
	$src = (string) @file_get_contents(__DIR__ . '/ajax/' . $ep . '.php');
	ok(strpos($src, "'.png'") === false,
	   "ajax/$ep.php still names its file .png, so the pin is labelled wrongly");
}

/* The server's GD is a different build from the shell's -- checked where the
   mint runs, not where it was written. */
ok(strpos($mint_src, 'GD can write lossless WebP') !== false,
   'readiness does not check the server can write WebP at all');

/* ---------------------------------------------------------------- */
echo "\na superseded image is only dropped when nothing points at it\n";

/*
 * THE TRAP THIS GUARDS. A CID is a hash of the bytes and rendering is
 * deterministic, so the same Fighter rendered for a preprod rehearsal and for
 * a mainnet mint produces the IDENTICAL image and therefore one file at
 * Pinata. Unpinning after a preprod update would delete the artwork of a live
 * mainnet NFT, and the only way back is re-uploading bytes we may no longer
 * be able to reproduce.
 */
ok(function_exists('ipfs_unpin'), 'there is no way to unpin, so updates leak a slot each');
$cu = fn_body($mint_src, 'dhcmint_cid_in_use');
ok(strpos($cu, 'network') === false,
   'the in-use check is scoped to one network -- preprod and mainnet share a CID for the '
 . 'same Fighter, so this would delete live mainnet artwork');
ok(strpos($cu, 'updated_cid') !== false,
   'the in-use check ignores updated_cid, so an image queued for an update could be dropped');
ok(strpos($cu, 'if (!$r) return true;') !== false,
   'a failed query reads as "not in use", so a database blip would start deleting artwork');
ok(strpos($cu, "if (\$cid === '') return true;") !== false,
   'an empty CID is not refused, so a blank value could be acted on');

/* The release must happen after the new CID is recorded, or it can never fire. */
$us = (string) @file_get_contents(__DIR__ . '/ajax/mint-update-submit.php');
ok(strpos($us, 'dhcmint_release_cid(') > strpos($us, "'image_cid'   => \$newCid"),
   'the old image is released before the new one is recorded, so the row still points at it '
 . 'and nothing is ever freed');
ok(strpos($us, "\$oldCid !== \$newCid") !== false,
   'an unchanged image would be unpinned -- the common case, since an unchanged build '
 . 'renders to the same CID');

echo "\nminting spends the traits, and selling does not give them back\n";

/*
 * THE HOLE THIS CLOSES. dhcf_committed() counted only Fighters the user
 * CURRENTLY owns, which was right until a Fighter could be sold. The moment
 * ownership follows a token to a buyer, the seller's Fighter leaves that
 * query and their nine traits free up on their own -- no edit, no
 * disassembly, nothing to catch. Build, mint, sell, and the same nine traits
 * mint again, indefinitely.
 */
ok(isset($cols['built_by']), 'dhc_mints has no built_by, so nothing remembers whose traits were spent');
$cm = substr($fl_src, strpos($fl_src, 'function dhcf_committed('), 12000);
ok(strpos($cm, 'dhc_mints') !== false,
   'dhcf_committed() ignores minted Fighters, so selling one refunds its traits to the seller');
ok(strpos($cm, 'm.built_by') !== false,
   'the spent-trait count follows user_id rather than built_by, so a sale still refunds');
ok(strpos($cm, "m.state = 'confirmed'") !== false,
   'traits are counted as spent before the mint has confirmed');
ok(strpos($cm, 'f.user_id <> ') !== false,
   'a Fighter the builder still owns is counted twice, so their own traits read as doubly spent');

/* built_by must never follow a sale -- that is the whole point of it. */
$fo2 = substr($mint_src, strpos($mint_src, 'function dhcmint_follow_owners('), 12000);
ok(strpos($fo2, 'built_by') === false || strpos($fo2, 'SET user_id = %d, updated_at') !== false,
   'the ownership follow rewrites built_by, which would hand the traits back on every sale');

echo "\na minted Fighter changes on chain or not at all\n";

/*
 * THE OWNER'S RULE, and it is better than the prohibition it replaced.
 * Stripping a Fighter before listing is not forbidden -- it is made
 * self-defeating, because saving the change rewrites the datum and
 * re-renders the art, so the listing shows the gutted Fighter the buyer
 * would actually receive.
 */
ok(function_exists('dhcmint_is_minted') && function_exists('dhcmint_holds_nft'),
   'the checks the assembler needs before saving a minted Fighter are missing');
$uf2 = substr($fl_src, strpos($fl_src, 'function dhcf_update_fighter('), 12000);
ok(strpos($uf2, 'dhcmint_is_minted(') !== false,
   'a minted Fighter can be re-kitted without its on-chain record following, so the datum '
 . 'and the Fighter drift apart');
ok(strpos($uf2, 'dhcmint_holds_nft(') !== false,
   'a seller with a live marketplace listing can still change the Fighter under the buyer');
ok(strpos($uf2, 'dhcmint_is_minted(') < strpos($uf2, '$conn->begin_transaction()'),
   'the minted check runs inside the transaction, after traits have been committed');

/*
 * THE STALE LIST IS A TO-DO LIST NOW, AND THAT IS A REVERSAL.
 *
 * It used to be an alarm that should never fire, because a minted Fighter
 * could not be changed at all -- the database and the chain were kept in step
 * by refusing the edit. That was abandoned deliberately: CIP-68 exists so a
 * token can follow its subject, and refusing the edit threw away the one
 * capability the standard was chosen for.
 *
 * So the list is now where changed Fighters wait for a look, and it must
 * carry the actions that clear them. This check is kept, inverted, rather
 * than deleted: the wording it guards against is how somebody reading that
 * page would conclude a full list means something is broken.
 */
$qp = (string) @file_get_contents(__DIR__ . '/admin-mint-queue.php');
ok(strpos($qp, 'should always be empty') === false,
   'the changed-Fighter list still calls itself an alarm, so a queue working normally '
 . 'reads as a fault');

/* ---------------------------------------------------------------- */
echo "\nthe datum can be rewritten after minting\n";

/*
 * THE REASON FOR CIP-68. A Fighter's traits change when a player re-kits it;
 * CIP-25 freezes at mint, so the chain would show the build from minting day
 * forever. The update spends the reference token and recreates it.
 */
ok(function_exists('ctx_build_update') && function_exists('ctx_find_asset_utxo'),
   'the native update builder is missing');
ok(strpos($mint_src, 'function dhcmint_build_update_native(') !== false,
   'there is no native update path, so an update needs Anvil even when the mint does not');
$bu = substr($mint_src, strpos($mint_src, 'function dhcmint_build_update('), 12000);
ok(strpos($bu, 'dhcmint_builder(') !== false, 'the update ignores the builder setting');

/* An update is a SECOND transaction against the same row. Reusing tx_body
   would overwrite the mint, which is the one thing that must stay
   recoverable. */
$cols = dhcmint_columns();
foreach (array('update_body', 'update_tx', 'updated_cid') as $c) {
	ok(isset($cols[$c]), "dhc_mints has no $c column, so an update would overwrite the mint's own record");
}

/*
 * THE TRANSACTION IS NEVER TAKEN FROM THE BROWSER. Signing whatever a client
 * hands back would let one substitute a transaction spending the reference
 * token to itself -- and our policy key would authorise it. The reference
 * token IS the collection's metadata.
 */
$us = (string) @file_get_contents(__DIR__ . '/ajax/mint-update-submit.php');
ok($us !== '', 'ajax/mint-update-submit.php is missing');
ok(strpos($us, "\$row['update_body']") !== false,
   'the update submit does not read the transaction from the database');
ok(strpos($us, "\$_POST['transaction']") === false,
   'the update submit accepts a transaction from the browser, which our policy key would then sign');

/* And it must refuse to update something that was never minted. */
$ub = (string) @file_get_contents(__DIR__ . '/ajax/mint-update.php');
ok(strpos($ub, 'dhcmint_already_done($row)') !== false,
   'the update does not check the Fighter was actually minted, so there is no token to update');
ok(strpos($ub, 'ipfs_pin(') !== false,
   'the update never re-pins, so a Fighter whose build changed would point at the old picture');

/* No script on an update: nothing is minted and the reference token sits at
   an address with a KEY credential. */
$su = fn_body($mint_src, 'dhcmint_submit_update');
ok(strpos($su, 'ctx_attach_witnesses(') !== false, 'the update submit does not merge witnesses');
ok(strpos($su, 'cardano_native_script_cbor') === false,
   'the update includes the policy script, which is only needed when minting');

/* ---------------------------------------------------------------- */
echo "\nevery mint endpoint can answer readiness\n";

/*
 * THE BUG THIS HARNESS COULD NOT SEE, AND WHY.
 *
 * dhcmint_readiness() calls ipfs_configured(). lib/dhcmint-lib.php did not
 * load lib/ipfs-lib.php -- it was left to the caller, which worked for every
 * page that pins something and failed for ajax/mint-build.php, which never
 * touches IPFS and so never loaded it. Readiness then reported "IPFS pinning
 * (lib/ipfs-lib.php not loaded)" and the gate refused a live rehearsal as
 * "the mint is not configured on preprod".
 *
 * THIS FILE REQUIRES ipfs-lib ITSELF, at the top, so every check in it ran
 * against a process where the function existed. A harness that supplies the
 * dependency can never detect a caller that forgets it. So the assertion is
 * on the SOURCE: dhcmint-lib must pull in what dhcmint-lib uses.
 */
ok(strpos($mint_src, "require_once __DIR__ . '/ipfs-lib.php'") !== false,
   'lib/dhcmint-lib.php calls ipfs_configured() but does not load lib/ipfs-lib.php, so any '
 . 'caller that does not pin fails readiness on a library it has no reason to know about');

/* And the readiness row that reports it must still be reachable, rather than
   the require being there while the row was quietly dropped. */
ok(function_exists('ipfs_configured') && function_exists('ipfs_why_not'),
   'the functions dhcmint_readiness() asks about are gone');

/* Each endpoint, in a FRESH process that loads only what the endpoint loads.
   Done by inspection of the requires rather than by running them, because
   they need a session and a database -- but the question here is only
   whether the library graph closes. */
foreach (array('mint-prepare', 'mint-build', 'mint-submit', 'mint-status') as $ep) {
	$f = __DIR__ . '/ajax/' . $ep . '.php';
	if (!is_file($f)) { ok(false, "ajax/$ep.php is missing"); continue; }
	$src = (string) file_get_contents($f);
	ok(strpos($src, 'dhcmint-lib.php') !== false,
	   "ajax/$ep.php does not load lib/dhcmint-lib.php");
}

/* ---------------------------------------------------------------- */
echo "\na minted number is permanent\n";

/*
 * THE SERIAL USED TO BE RELEASED ON DISASSEMBLY AND THAT WAS CORRECT. The
 * comment on ajax/dhc-delete-fighter.php still explains why -- editing
 * replaced disassembly as the way to change a Fighter, so burning a number
 * cost the collection nothing. Minting makes it false: dhcf_next_serial()
 * hands out the lowest unused number, so freeing 449 means the next Fighter
 * anyone builds becomes 449 while DHC2F449 sits in somebody's wallet. Two
 * characters, one asset name, and the second can never be minted.
 */
$del_src = (string) file_get_contents(__DIR__ . '/ajax/dhc-delete-fighter.php');

ok(strpos($fl_src, 'function dhcf_minted_serial_locked(') !== false,
   'dhcf_minted_serial_locked() is gone, so nothing knows a number is on chain');
$df = substr($fl_src, strpos($fl_src, 'function dhcf_delete_fighter('), 12000);
ok(strpos($df, 'dhcf_minted_serial_locked(') !== false,
   'dhcf_delete_fighter() will disassemble a minted Fighter and release its number');
ok(strpos($df, 'dhcf_minted_serial_locked(') < strpos($df, 'DELETE FROM dhc_fighters'),
   'dhcf_delete_fighter() checks after deleting, which is not a check');

/* AND THE NUMBER IS GUARDED SEPARATELY FROM THE ROW. The guard above covers
   one route; an admin deletion or a restored backup leaves dhc_fighters with
   no memory that 449 was minted. dhc_mints keeps the serial and has no
   cascade, so it is the authority. */
$ns = substr($fl_src, strpos($fl_src, 'function dhcf_next_serial('), 12000);
ok(strpos($ns, 'dhc_mints') !== false,
   'dhcf_next_serial() can reissue a number that is already on chain');
ok(strpos($ns, "network = 'mainnet'") !== false,
   'dhcf_next_serial() burns real numbers for preprod rehearsals');
foreach (array('dhcf_next_serial', 'dhcf_minted_serial_locked') as $fn) {
	$b = substr($fl_src, strpos($fl_src, 'function ' . $fn . '('), 2000);
	ok(strpos($b, "'submitted','confirmed'") !== false,
	   "$fn() counts a draft or failed mint as on chain, stranding a Fighter that minted nothing");
}

/* A refusal the player cannot see is the same as a button that does nothing. */
ok(strpos($del_src, 'dhcf_minted_serial_locked(') !== false
   && strpos($del_src, "'message'") !== false,
   'the disassemble endpoint refuses silently, so the button looks broken rather than refused');
ok(strpos($fp_src, "\$f_minted = !empty(\$f['minted'])") !== false
   && strpos($fp_src, "echo 'disabled data-minted=\"1\" '") !== false,
   'the card does not grey Disassemble on a minted Fighter, so the refusal arrives after the click');
ok(strpos($fl_src, 'function dhcf_minted_ids(') !== false
   && strpos($fl_src, "\$row['minted']  = isset(\$minted[") !== false,
   'the roster no longer carries mint state, so the card cannot know');

echo "\nfighter names are unique";

/* The canonical form is what makes a plain case-insensitive comparison
   sufficient. If it stops collapsing whitespace, "Red  Reaper" becomes a
   second "Red Reaper" and every check below still passes. */
ok(dhcf_clean_name('  Red   Reaper  ') === 'Red Reaper',
   'dhcf_clean_name() no longer collapses whitespace, so spacing defeats the rule');
ok(dhcf_clean_name("Red\tReaper") === 'Red Reaper',
   'a tab is not collapsed, so a pasted name can shadow a typed one');
ok(mb_strlen(dhcf_clean_name(str_repeat('x', 80))) === 48,
   'the 48-character cap is gone');
ok(dhcf_clean_name('') === '' && dhcf_clean_name('   ') === '',
   'whitespace alone is not treated as a name');

foreach (array(
	'dhcf_save_fighter'   => 'the assembler can commit a name another Fighter holds',
	'dhcf_rename_fighter' => 'the rename prompt can take a name another Fighter holds',
) as $fn => $why) {
	$at   = strpos($fl_src, 'function ' . $fn . '(');
	$body = $at === false ? '' : substr($fl_src, $at, 6000);
	ok($at !== false, "found $fn() in dhcfighters-lib.php");
	ok(strpos($body, 'dhcf_name_holder(') !== false, $why);
}
/* Inside the transaction, for the same reason the trait-combination check is:
   two players naming a Fighter the same thing in the same second must not
   both be told yes. A check before begin_transaction() is a race with a
   friendly-looking outcome. */
$sf = substr($fl_src, strpos($fl_src, 'function dhcf_save_fighter('), 12000);
ok(strpos($sf, 'dhcf_name_holder(') > strpos($sf, 'begin_transaction()'),
   'dhcf_save_fighter() checks the name outside its transaction, which is a race');

/* And the mint, which is the only one of the four that is permanent -- and
   the only one that can still fire, since it is the one covering names
   chosen before the rule existed. */
$gate = substr($mint_src, strpos($mint_src, 'function dhcmint_gate('), 12000);
ok(strpos($gate, 'dhcf_name_holder(') !== false,
   'dhcmint_gate() will mint a Fighter whose name another live Fighter also holds');

/* A refusal the player never sees is the same as no rule. The endpoint used
   to return a bare ok with no reason, and the page ignored it. */
$ren_src = (string) file_get_contents(__DIR__ . '/ajax/dhc-rename-fighter.php');
ok(strpos($ren_src, 'list($ok, $why) = dhcf_rename_fighter(') !== false,
   'the rename endpoint ignores the refusal reason again');
ok(strpos($ren_src, "'message'") !== false,
   'the rename endpoint sends no message, so a refused rename looks like a silent one');
ok(preg_match('~renameFighter\(card, name, d\.message~', $fp_src) === 1,
   'a refused rename no longer reopens the prompt with what was typed');

/* The live check is advisory -- both writers check again -- but without it the
   player picks nine traits and names the Fighter before being told. */
ok(is_file(__DIR__ . '/ajax/dhc-name-available.php'),
   'ajax/dhc-name-available.php is gone, so a taken name is only found at the save');
ok(strpos($fp_src, "fetch('ajax/dhc-name-available.php'") !== false,
   'the assembler no longer asks whether the name is free');
ok(preg_match('~saveBtn\.disabled = .*nameTaken !== .{2}~', $fp_src) === 1,
   'Save is still clickable with a name the server will refuse');
/*
 * AND THE NOTE IT WRITES IS ONE LINE. dhcfighters.php carries a long comment
 * about what moving layout under a focused field does on iOS; the Save bar is
 * a flex row the name field sits in, so the three-line refusal belongs in the
 * refusal and not here.
 */
ok(strpos($fp_src, 'nameTaken = (d && d.ok && !d.available) ? d.short') !== false,
   'the live check shows the long refusal under the save bar, which grows the row the name field is in');


echo "\n" . ($fail ? "$fail check(s) FAILED\n" : "all checks passed\n");
exit($fail ? 1 : 0);
