<?php
/**
 * verify-robinhood-harness.php -- Robinhood Chain reuses the EVM reader
 * without inheriting Polygon's identity.
 *
 * WHAT THIS IS GUARDING. verify-robinhood.php is thin on purpose: the
 * reading is verify-polygon.php's, because EVM is EVM and Multicall3 is at
 * the canonical address on both chains. That reuse is the whole value and
 * it is also the whole risk -- the two chain numbers are easy to confuse
 * and getting either wrong fails in a way nothing reports:
 *
 *   The EVM chain id (137 vs 4663) decides which NODE is accepted. Wrong,
 *   and a node for the other network answers perfectly well-formed owners
 *   for contracts that do not exist here, and the pass writes them.
 *
 *   Our blockchains.id (4 vs 5) decides which rows get stamped and which
 *   rows the nightly clear may zero. Wrong, and Robinhood holdings land as
 *   Polygon ones -- which Polygon's own clear then zeroes the same night,
 *   the exact failure processNFT()'s header warns about for Cardano.
 *
 * Neither is visible from a passing page. Both are checked here.
 *
 * NO NETWORK. Everything below is source and pure functions; the live
 * proof (the PERPs test mint, 200 tokens, 189 owners) is recorded in
 * robinhood-schema.md and was run by hand against the real chain.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/verify-robinhood.php';

echo "-- the two chain numbers are not the same number --\n";
ok(ROBINHOOD_CHAIN_ID === 5, 'our id for Robinhood Chain moved (' . ROBINHOOD_CHAIN_ID . ')');
ok(ROBINHOOD_EVM_CHAIN === 4663,
   'the EVM chain id is not 4663 (' . ROBINHOOD_EVM_CHAIN . ') -- verified live as 0x1237');
ok(ROBINHOOD_CHAIN_ID !== ROBINHOOD_EVM_CHAIN, 'the two ids collapsed into one');
ok(defined('POLYGON_CHAIN_ID') && ROBINHOOD_CHAIN_ID !== POLYGON_CHAIN_ID,
   'Robinhood and Polygon share our blockchains.id, so each would clear the other\'s rows');

echo "\n-- the pass is told both, every time --\n";
$opts = rh_opts(null, 60);
ok(isset($opts['evm_chain']) && (int)$opts['evm_chain'] === 4663,
   'the pass is not told which EVM chain to demand, so it would accept a Polygon node');
ok(isset($opts['chain_id']) && (int)$opts['chain_id'] === ROBINHOOD_CHAIN_ID,
   'the pass is not told which blockchains.id to stamp, so rows land as Polygon');
ok(isset($opts['nodes']) && in_array('https://rpc.mainnet.chain.robinhood.com', $opts['nodes'], true),
   'the Robinhood node list is not passed, so poly_nodes() would offer Polygon nodes');
ok(isset($opts['chain_name']) && stripos($opts['chain_name'], 'robinhood') !== false,
   'a failure on this chain would report itself as Polygon');

echo "\n-- the node check refuses the wrong network --\n";
/*
 * Driven through the real function with a stub transport, because this is
 * the guard that stops a well-formed wrong answer being written. A node
 * that reports the other chain must be refused even though it answers.
 */
function rhh_fetch_factory($chainHex) {
	return function ($url, $post) use ($chainHex) {
		return json_encode(array('jsonrpc' => '2.0', 'id' => 1, 'result' => $chainHex));
	};
}
$GLOBALS['rhh_right'] = rhh_fetch_factory('0x1237');   /* 4663 */
$GLOBALS['rhh_wrong'] = rhh_fetch_factory('0x89');     /* 137  */
function rhh_right($u, $p) { return $GLOBALS['rhh_right']($u, $p); }
function rhh_wrong($u, $p) { return $GLOBALS['rhh_wrong']($u, $p); }

ok(poly_pick_node('', 'rhh_right', ROBINHOOD_EVM_CHAIN, rh_nodes()) !== '',
   'a node answering 4663 is refused, so this chain can never be read');
ok(poly_pick_node('', 'rhh_wrong', ROBINHOOD_EVM_CHAIN, rh_nodes()) === '',
   'a node answering 137 is ACCEPTED for Robinhood -- it would return well-formed owners '
 . 'for contracts that do not exist here, and the pass would write them');
ok(poly_pick_node('', 'rhh_right', 137, rh_nodes()) === '',
   'a node answering 4663 is accepted for Polygon, which is the same bug mirrored');

echo "\n-- Polygon is unchanged by any of it --\n";
$pv = harness_strip_comments(file_get_contents(__DIR__ . '/verify-polygon.php'));
ok(strpos($pv, "\$expect   = isset(\$opt['evm_chain']) ? (int)\$opt['evm_chain'] : 137;") !== false,
   'the EVM chain id no longer defaults to 137, so every existing Polygon caller changed '
 . 'behaviour');
ok(strpos($pv, "\$chain_id = isset(\$opt['chain_id'])  ? (int)\$opt['chain_id']  : POLYGON_CHAIN_ID;") !== false,
   'the stamped chain no longer defaults to Polygon');
ok(strpos($pv, 'function poly_pick_node($preferred = \'\', $fetch = \'poly_http\', $expect = 137') !== false,
   'poly_pick_node() lost its Polygon defaults');

echo "\n-- an EVM wallet counts on every EVM chain --\n";
/*
 * The decision: a Robinhood address IS a Polygon address, so a player who
 * linked MetaMask for Danketsu must not have to connect the identical
 * wallet again on mint day.
 */
$chains = rh_evm_chains();
ok(in_array(ROBINHOOD_CHAIN_ID, $chains, true), 'the EVM chain list omits Robinhood itself');
ok(in_array(POLYGON_CHAIN_ID, $chains, true),
   'a wallet linked for Polygon no longer counts on Robinhood, so every existing holder '
 . 'has to reconnect the same address');
$dbs = harness_strip_comments(file_get_contents(__DIR__ . '/db.php'));
ok(substr_count($dbs, 'w.blockchain_id IN ($bc)') === 3,
   'getAllAddresses() does not scope all three of its legs to the chain list ('
 . substr_count($dbs, 'w.blockchain_id IN ($bc)') . ' of 3)');
$link = harness_strip_comments(file_get_contents(__DIR__ . '/ajax/polygon-link.php'));
ok(strpos($link, 'rh_verify_user(') !== false,
   'linking an EVM wallet no longer verifies Robinhood, so a PERPs holder links their '
 . 'wallet and is told there is nothing in it');

echo "\n-- and it clears only its own rows --\n";
$rh = harness_strip_comments(file_get_contents(__DIR__ . '/verify-robinhood.php'));
ok(strpos($rh, 'removeUsers($conn, ROBINHOOD_CHAIN_ID)') !== false,
   'the nightly clear is unscoped or scoped to the wrong chain -- it would zero every '
 . 'Polygon row with nothing to restore them until the Polygon pass ran');
ok(strpos($rh, 'removeUser($conn, $user_id, ROBINHOOD_CHAIN_ID)') !== false,
   'the connect-time clear is not scoped to this chain');
ok(strpos($rh, 'skl_verify_window_close()') !== false,
   'the verification window is never closed, so Discord roles stay frozen until it expires');
/* Never throws: it runs inside the job that pays everybody. */
ok(substr_count($rh, 'catch (Throwable') >= 2,
   'a Robinhood failure can escape and take the nightly payout with it');

echo "\n-- the connect modal offers it, through the same door --\n";
/*
 * ONE EVM WALLET, TWO DOORS. The tile exists so a PERPs holder looking for
 * "Robinhood" finds it; it routes to the SAME step as Polygon because
 * there is only one wallet to connect and one address to link. Two
 * containers would mean two copies of the detection that fills #evm-btn,
 * and they would drift.
 *
 * DERIVED, NOT LISTED. Every tile is read out of the markup and matched
 * against the step registry and the containers, so a sixth chain added as
 * a tile with no step -- a dead click, and nothing else would say so --
 * fails here without this file being edited.
 */
$hdr = file_get_contents(__DIR__ . '/header.php');
preg_match_all('~walletStep\(\'([a-z]+)\'\)"~', $hdr, $m);
$tiles = array_values(array_unique($m[1]));
preg_match('~var WALLET_STEPS = \{(.*?)\};~s', $hdr, $w);
preg_match_all('~([a-z]+):\'([a-z-]+)\'~', isset($w[1]) ? $w[1] : '', $k);
$steps = ($k && $k[1]) ? array_combine($k[1], $k[2]) : array();

ok(in_array('robinhood', $tiles, true),
   'the Connect Wallet modal has no Robinhood tile, so a PERPs holder has to know it '
 . 'lives behind the Polygon one');
ok(isset($steps['robinhood']) && isset($steps['polygon'])
   && $steps['robinhood'] === $steps['polygon'],
   'the Robinhood tile no longer shares Polygon\'s step -- either it is a dead click, or '
 . 'the EVM detection has been duplicated into a second container');
foreach ($tiles as $t) {
	if ($t === 'chain') continue;
	ok(isset($steps[$t]), "the $t tile has no entry in WALLET_STEPS, so clicking it does nothing");
}
foreach ($steps as $key => $cid) {
	if ($key === 'chain') continue;
	ok(strpos($hdr, 'id="' . $cid . '"') !== false,
	   "WALLET_STEPS maps $key to #$cid, which is not in the markup");
}
/*
 * AND SHARING A CONTAINER MUST NOT MAKE THE TWO KEYS FIGHT.
 *
 * walletStep() loops every entry and shows or hides its container. Keyed
 * -- (k === step) -- the matching key showed the shared element and the
 * OTHER key hid it again, whichever came later in the object. Robinhood
 * worked and Polygon rendered empty: no MetaMask button, no notes, just
 * the refresh bar. Reported as "I don't see MetaMask in Polygon anymore",
 * and it was mine.
 *
 * The comparison is on the container now, so every key pointing at the
 * showing element agrees to show it.
 */
$stepFn = strpos($hdr, 'window.walletStep = function');
$stepBody = $stepFn === false ? '' : substr($hdr, $stepFn, 1400);
ok($stepBody !== '' && strpos($stepBody, "(WALLET_STEPS[k] === wantEl)") !== false,
   'walletStep() decides by KEY again -- two keys sharing one container will hide each '
 . 'other and one of the two steps renders empty');
ok($stepBody !== '' && strpos($stepBody, "(k === step) ? '' : 'none'") === false,
   'the keyed comparison is back in walletStep()');
/* The property, not just the spelling: no two keys may be left unable to
   show the container they both name. */
$shared = array_count_values($steps);
foreach ($shared as $cid => $n) {
	if ($n < 2) continue;
	ok(strpos($stepBody, 'wantEl') !== false,
	   "$n keys share #$cid and walletStep() has no container comparison, so one of them "
	 . 'blanks the other');
}

ok(strpos($hdr, "step === 'robinhood' ? 'Robinhood Chain Wallets'") !== false,
   'the shared step still titles itself Polygon when reached through the Robinhood tile');
/*
 * THE NAME IS A BRAND REQUIREMENT, NOT A PREFERENCE.
 *
 * Robinhood Chain's own guidelines say to refer to the network exclusively
 * as "Robinhood Chain" and prohibit the shorthand "Hood Chain". The tile
 * shipped as plain "Robinhood" for a day before anybody read the terms.
 * https://docs.robinhood.com/chain/brand-guidelines/
 */
ok(strpos($hdr, 'Robinhood Chain<small>') !== false,
   'the chain tile no longer carries the full name "Robinhood Chain", which its brand '
 . 'guidelines require');
/* WORD BOUNDARY, or the needle matches inside the CORRECT name: "Robin-
   hood Chain<" contains "hood Chain<", so a case-insensitive substring
   search failed on the very string it is meant to approve. */
ok(!preg_match('~(^|[^a-z])Hood Chain~i', strip_tags($hdr)),
   'the prohibited shorthand "Hood Chain" is on the page');

ok(strpos($hdr, 'id="evm-both-note"') !== false,
   'nothing on the EVM step says one wallet covers both chains, so a holder who already '
 . 'linked for Danketsu cannot tell they are already done');

echo "\n-- the links point at Robinhood Chain, not at Cardano --\n";
/*
 * THE CHAIN ROW'S OWN TEMPLATE WAS WRONG AND NOTHING SAID SO.
 * blockchains.explorer_nft for chain 5 is '.../token/%s', which is the
 * COLLECTION page, and nfts.asset_id on an EVM chain is 'contract:tokenId'
 * -- so every PERPs token linked to .../token/0xabc%3A12, a dead page made
 * out of a URL-encoded colon. A one-placeholder column cannot address a
 * two-part id at all, which is why the built-in now wins for both EVM
 * chains rather than deferring to it.
 *
 * And accountExplorerUrl() had no branch for chain 5, so a holder's own
 * wallet link went to pool.pm -- the Cardano fall-through that function's
 * header warns about, which reads as the platform having lost the wallet.
 *
 * Lifted out of db.php rather than included, the same way
 * verify-polygon-harness.php does it: db.php connects.
 */
function rhlift($src, $sig, $what) {
	$at = strpos($src, $sig);
	if ($at === false) { echo "FAIL  cannot find $what in db.php\n"; return 'function _x(){}'; }
	$i = strpos($src, '{', $at); $depth = 0; $end = $i;
	for ($n = strlen($src); $i < $n; $i++) {
		if ($src[$i] === '{') $depth++;
		elseif ($src[$i] === '}') { $depth--; if ($depth === 0) { $end = $i; break; } }
	}
	return substr($src, $at, $end - $at + 1);
}
$dsrc = file_get_contents(__DIR__ . '/db.php');
if (!defined('XRPL_CHAIN_ID'))   define('XRPL_CHAIN_ID', 2);
if (!defined('SOLANA_CHAIN_ID')) define('SOLANA_CHAIN_ID', 3);
foreach (array('collectionMarketUrl(', 'accountExplorerUrl(', 'nftExplorerUrl(') as $fn) {
	if (!function_exists(rtrim($fn, '('))) eval(rhlift($dsrc, 'function ' . $fn, $fn));
}

$PERPS = '0x1111111111111111111111111111111111111111';
/* A fake conn whose query() answers the blockchains lookup with the row
   that is really there -- the wrong-shaped template. The link must be
   right DESPITE it, which is the whole point. */
class RhFakeRes { private $n = 0;
	public function fetch_assoc() {
		return $this->n++ ? null
			: array('id' => 5, 'explorer_nft' => 'https://robinhoodchain.blockscout.com/token/%s');
	}
}
class RhFakeConn { public function query($q) { return new RhFakeRes(); } }
$fc = new RhFakeConn();

$tok = nftExplorerUrl($fc, $PERPS . ':4312', ROBINHOOD_CHAIN_ID);
ok($tok === 'https://robinhoodchain.blockscout.com/token/' . $PERPS . '/instance/4312',
   'a Robinhood token links to ' . ($tok === '' ? '(nothing)' : $tok) . ' -- it must be '
 . "Blockscout's two-part instance URL, not the collection page with an encoded colon");
ok(strpos($tok, '%3A') === false,
   'the contract and token id are still being substituted into one placeholder');
ok(nftExplorerUrl($fc, 'no-colon', ROBINHOOD_CHAIN_ID) === '',
   'a malformed Robinhood asset id produces a link -- and the fall-through is pool.pm');

$acct = accountExplorerUrl('0xAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', ROBINHOOD_CHAIN_ID);
ok(strpos($acct, 'robinhoodchain.blockscout.com/address/') !== false,
   'a Robinhood wallet links to ' . $acct . ' -- pool.pm given an EVM address renders '
 . '"not found", which reads as the platform having lost the wallet');

ok(collectionMarketUrl($PERPS, ROBINHOOD_CHAIN_ID, 'perps-test-mint')
   === 'https://opensea.io/collection/perps-test-mint',
   'a Robinhood collection with a slug no longer reaches OpenSea, which does list this '
 . 'chain -- the PERPs test mint is there');
ok(collectionMarketUrl($PERPS, ROBINHOOD_CHAIN_ID)
   === 'https://robinhoodchain.blockscout.com/token/' . $PERPS,
   'with no slug a Robinhood collection has no link at all -- Blockscout addresses one '
 . 'by contract, and Rarible (the Polygon fallback) does not index this chain');
ok(collectionMarketUrl('not-an-address', ROBINHOOD_CHAIN_ID) === '',
   'a non-contract reaches Blockscout as if it were one');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
