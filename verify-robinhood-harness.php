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

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
