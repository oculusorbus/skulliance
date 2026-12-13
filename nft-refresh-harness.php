<?php
/**
 * nft-refresh-harness.php -- re-reading an NFT's metadata after a reveal.
 *
 * THE BUG THIS GUARDS IS A ROW THAT IS CONFIDENTLY WRONG, which is why no
 * "missing image" check could ever find it. processNFT() writes nfts.name and
 * nfts.ipfs exactly once, at createNFT(), and the only repair in the platform
 * triggers on an EMPTY image. An NFT first verified while its collection was
 * still pre-reveal therefore keeps the placeholder name and the placeholder
 * picture forever.
 *
 * PERPs, on the day it sold out, is the case: all 6,000 tokens returned one
 * tokenURI whose document is
 * {"name":"PERPs","image":"ipfs://bafybeid6fr5...fuzu"} -- one grey square
 * and a name with no token number, for 2,967 holders.
 *
 * DRIVEN, not grepped. The library is run against a fake node and a fake
 * connection, because every claim below is about what gets WRITTEN: that a
 * changed document moves the row, that an unchanged one does not, and above
 * all that a document which cannot be read leaves the row alone instead of
 * blanking it. A refresh that empties a name on a bad gateway minute is
 * worse than the bug it fixes.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

/* The chain constants the library and the EVM reader name. An undefined
   constant is a fatal in PHP 8, and these come from db.php, which connects. */
if (!defined('XRPL_CHAIN_ID'))      define('XRPL_CHAIN_ID', 2);
if (!defined('SOLANA_CHAIN_ID'))    define('SOLANA_CHAIN_ID', 3);
if (!defined('POLYGON_CHAIN_ID'))   define('POLYGON_CHAIN_ID', 4);
if (!defined('ROBINHOOD_CHAIN_ID')) define('ROBINHOOD_CHAIN_ID', 5);

/* updateNFTMetadata() lives in db.php. Lifted rather than included, the way
   every other harness here lifts from it, and it is the REAL one: a stub
   would let the library write whatever it liked and still pass. */
function nfrh_lift($src, $sig) {
	$at = strpos($src, $sig);
	if ($at === false) return '';
	$i = strpos($src, '{', $at); $d = 0;
	for ($n = strlen($src); $i < $n; $i++) {
		if ($src[$i] === '{') $d++;
		elseif ($src[$i] === '}' && --$d === 0) return substr($src, $at, $i - $at + 1);
	}
	return '';
}
$dsrc = file_get_contents(__DIR__ . '/db.php');
eval(nfrh_lift($dsrc, 'function updateNFTMetadata('));
/* getChainSetting() is consulted for the gateway; the fake conn answers it. */
if (!function_exists('getChainSetting')) {
	function getChainSetting($conn, $bid, $key, $default = '') { return $default; }
}
require_once __DIR__ . '/lib/nft-refresh-lib.php';
/* The EVM reader, up front: the fake fetcher below encodes its replies with
   that file's own codec (poly_word, poly_sel), and the gateway list is what
   the fake documents are keyed on. The library requires it lazily, inside
   the one function that reads a chain. */
require_once __DIR__ . '/verify-polygon.php';

/* ---------------------------------------------------------------- *
 * A fake chain and a fake nfts table.
 * ---------------------------------------------------------------- */
$CONTRACT = '0x09d540a877a1bd07e4808e54e9de33e634cd5119';
$PRE      = 'bafybeid6fr5zwgejxlu6llo3sa6n35ci3xthrdnst4bnktcatfhx2cfuzu';
/*
 * FULL-LENGTH CIDs, and not as decoration. poly_resolve_many() DROPS an
 * image whose CID is under 46 characters -- the guard that stops a mangled
 * column reaching the gateways -- so short stand-ins like "QmArt1" are
 * silently discarded. Two assertions below passed while that was happening,
 * one of them by finding a row unchanged for entirely the wrong reason.
 */
function nfrh_cid($tag) { return 'bafybei' . str_pad($tag, 52, 'a'); }
$DIRC = str_pad('Qmdir', 46, 'a');

/* token_id => tokenURI, and uri => document, so a "reveal" is one
   assignment in a test rather than a different fake. */
$URIS = array(); $DOCS = array();

/* The fetcher the EVM reader calls. It answers eth_call for tokenURI out of
   $URIS and an http GET out of $DOCS -- the same two shapes poly_http
   handles against a real node. */
function nfrh_fetch($url, $payload = null, $timeout = 0) {
	global $URIS, $DOCS, $CONTRACT, $NFRH_CALLS;
	$NFRH_CALLS++;
    if ($payload === null) return isset($DOCS[$url]) ? $DOCS[$url] : '';
	$j = json_decode($payload, true);
	$method = isset($j['method']) ? $j['method'] : '';
	if ($method === 'eth_chainId')
		return json_encode(array('result' => '0x' . dechex(4663)));
	if ($method !== 'eth_call') return '';
	$data = $j['params'][0]['data'] ?? '';
	/* aggregate3 against Multicall3, carrying one tokenURI call per token.
	   Decoded the cheap way: the selector plus the token id is the tail of
	   each inner call, and the ids come back in order. */
	$sel = substr(poly_sel('tokenURI'), 0, 8);
	$ids = array();
	$off = 0;
	while (($p = strpos($data, $sel, $off)) !== false) {
		$ids[] = (int)hexdec(substr($data, $p + 8, 64));
		$off = $p + 8;
	}
	if (!$ids) return '';
	$bodies = array();
	foreach ($ids as $id) {
		$uri = isset($URIS[$id]) ? $URIS[$id] : '';
		$bodies[] = $uri === '' ? null : nfrh_abi_string($uri);
	}
	return json_encode(array('result' => nfrh_agg3($bodies)));
}
/** One ABI-encoded dynamic string, offset included. */
function nfrh_abi_string($s) {
	$hex = bin2hex($s);
	$pad = str_pad($hex, (int)(ceil(strlen($hex) / 64) * 64), '0', STR_PAD_RIGHT);
	return poly_word(dechex(32)) . poly_word(dechex(strlen($s))) . $pad;
}
/** aggregate3's (bool,bytes)[] return, which is what poly_decode_aggregate3 reads. */
function nfrh_agg3($bodies) {
	$n = count($bodies);
	$heads = ''; $tails = ''; $base = $n * 32;
	foreach ($bodies as $b) {
		$ok   = ($b === null) ? 0 : 1;
		$data = ($b === null) ? '' : $b;
		$len  = strlen($data) / 2;
		$tail = poly_word(dechex($ok)) . poly_word(dechex(64)) . poly_word(dechex($len))
		      . str_pad($data, (int)(ceil(strlen($data) / 64) * 64), '0', STR_PAD_RIGHT);
		$heads .= poly_word(dechex($base + strlen($tails) / 2));
		$tails .= $tail;
	}
	return '0x' . poly_word(dechex(32)) . poly_word(dechex($n)) . $heads . $tails;
}

/*
 * EXTENDS mysqli_result, because nft_refresh_current() guards with `$r
 * instanceof mysqli_result` -- correctly, since a failed query returns false
 * with mysqli_report off. A plain stub failed that guard, the function read
 * the row as empty, and the pre-reveal no-op check failed for a reason that
 * had nothing to do with the code under test. The parent constructor is
 * never called and num_rows is not declared; only fetch_assoc() is used.
 */
class NfrhRes extends mysqli_result {
	private $r; private $i = 0;
	public function __construct($r) { $this->r = $r; }
	public function fetch_assoc(): array|false|null { return $this->r[$this->i++] ?? null; }
}
/* The rows, as the real table holds them: asset_id => name, ipfs, chain. */
class NfrhConn {
	public $rows = array();
	public $sql  = array();
	/* MODELLED, because the library counts by it: a successful UPDATE that
	   matched no row is exactly what a wrong chain in the WHERE produces,
	   and query() answers true for it. */
	public $affected_rows = 0;
	public function real_escape_string($s) { return addslashes((string)$s); }
	public function query($q) {
		$one = preg_replace('~\s+~', ' ', trim($q));
		$this->sql[] = $one;
		if (strpos($one, 'SELECT name, ipfs FROM nfts') === 0) {
			preg_match("~asset_id = '([^']*)'~", $one, $m);
			preg_match('~blockchain_id = (\d+)~', $one, $c);
			$a = stripslashes($m[1] ?? '');
			if (!isset($this->rows[$a]) || (int)$this->rows[$a]['chain'] !== (int)($c[1] ?? 0))
				return new NfrhRes(array());
			return new NfrhRes(array(array('name' => $this->rows[$a]['name'],
			                               'ipfs' => $this->rows[$a]['ipfs'])));
		}
		if (strpos($one, 'UPDATE nfts SET') === 0) {
			preg_match("~asset_id = '([^']*)'~", $one, $m);
			preg_match('~blockchain_id = (\d+)~', $one, $c);
			$a = stripslashes($m[1] ?? '');
			/* THE CHAIN IN THE WHERE DECIDES WHETHER A ROW IS TOUCHED, which
			   is the whole point of the fix this file also covers. */
			if (!isset($this->rows[$a]) || (int)$this->rows[$a]['chain'] !== (int)($c[1] ?? 0)) {
				$this->affected_rows = 0;          // mysqli: no error, no rows
				return true;
			}
			$this->affected_rows = 1;
			if (preg_match("~name = '((?:[^'\\\\]|\\\\.)*)'~", $one, $n))
				$this->rows[$a]['name'] = stripslashes($n[1]);
			if (preg_match("~ipfs = '((?:[^'\\\\]|\\\\.)*)'~", $one, $p))
				$this->rows[$a]['ipfs'] = stripslashes($p[1]);
			return true;
		}
		return new NfrhRes(array());
	}
}

$NFRH_CALLS = 0;
function nfrh_run($conn, $assets, $chain = 5) {
	global $CONTRACT;
	return nft_refresh_evm($conn, $chain, $CONTRACT, $assets,
		array('node' => 'http://node.test', 'fetch' => 'nfrh_fetch',
		      'deadline' => time() + 60, 'gateway' => ''));
}
function nfrh_rows($pre, $chain = 5) {
	$r = array();
	foreach (array(1, 2, 3) as $t)
		$r[$GLOBALS['CONTRACT'] . ':' . $t] = array('name' => 'PERPs', 'ipfs' => $pre, 'chain' => $chain);
	return $r;
}
function nfrh_assets() {
	$a = array();
	foreach (array(1, 2, 3) as $t) $a[$GLOBALS['CONTRACT'] . ':' . $t] = $t;
	return $a;
}

echo "-- which chains can even change --\n";
ok(nft_refresh_supported(ROBINHOOD_CHAIN_ID), 'Robinhood Chain is not refreshable, and PERPs is on it');
ok(nft_refresh_supported(POLYGON_CHAIN_ID),   'Polygon is not refreshable');
ok(!nft_refresh_supported(1),
   'Cardano is offered a refresh -- CIP-25 metadata is in the mint transaction and cannot '
 . 'change, so this would spend the gateways to write back what is already stored');
ok(!nft_refresh_supported(XRPL_CHAIN_ID),
   "XRPL is offered a refresh -- an NFToken's URI is fixed at mint");
ok(nft_refresh_chains() === array(POLYGON_CHAIN_ID, ROBINHOOD_CHAIN_ID),
   'the refreshable chain list is ' . implode(',', nft_refresh_chains()));

echo "\n-- the pre-reveal state, which is what everybody's row looks like --\n";
$PREC = str_pad('Qmpre', 46, 'a');
$URIS = array(1 => 'ipfs://' . $PREC, 2 => 'ipfs://' . $PREC, 3 => 'ipfs://' . $PREC);
foreach (ipfs_gateways() as $g)
	$DOCS[$g . $PREC] = json_encode(array('name' => 'PERPs', 'image' => 'ipfs://' . $PRE));
$conn = new NfrhConn();
$conn->rows = nfrh_rows($PRE);
$res = nfrh_run($conn, nfrh_assets());
ok($res['ok'], 'the pre-reveal read failed outright');
ok($res['read'] === 3, 'only ' . $res['read'] . ' of 3 tokens were read');
ok($res['same'] === 3 && $res['changed'] === 0,
   'a collection that has not revealed reports ' . $res['changed'] . ' changed -- re-reading '
 . 'the same document must be a no-op, or every sweep rewrites every row');

echo "\n-- and after the reveal --\n";
/* The reveal: one document per token, each with its own picture. */
$URIS = array();
foreach (array(1, 2, 3) as $t) $URIS[$t] = 'ipfs://' . $DIRC . '/' . $t . '.json';
foreach (ipfs_gateways() as $g) foreach (array(1, 2, 3) as $t)
	$DOCS[$g . $DIRC . '/' . $t . '.json'] = json_encode(
		array('name' => 'PERP #' . $t, 'image' => 'ipfs://' . nfrh_cid('art' . $t),
		      'attributes' => array(array('trait_type' => 'Suit', 'value' => 'Grey'))));
$res = nfrh_run($conn, nfrh_assets());
ok($res['changed'] === 3,
   'the reveal moved only ' . $res['changed'] . ' of 3 rows');
ok($conn->rows[$CONTRACT . ':2']['ipfs'] === nfrh_cid('art2'),
   "token 2 still stores " . $conn->rows[$CONTRACT . ':2']['ipfs'] . ' -- the new image never '
 . 'reached the column, so the thumbnail key never changes and the placeholder is permanent');
ok($conn->rows[$CONTRACT . ':2']['name'] === 'PERP #2',
   'token 2 is still called ' . $conn->rows[$CONTRACT . ':2']['name']
 . ' -- 6,000 rows named "PERPs" is the other half of the bug');
/* THE SCHEME IS STRIPPED, because nfts.ipfs holds a bare CID and every
   reader builds gateway . value. */
ok(strpos($conn->rows[$CONTRACT . ':1']['ipfs'], 'ipfs://') !== 0,
   'the ipfs:// scheme was stored, so the cache builds gateway."ipfs://..." and fails forever');

echo "\n-- a gateway having a bad minute must not cost a name --\n";
$DOCS = array();                                  // nothing resolves
$before = $conn->rows;
$res = nfrh_run($conn, nfrh_assets());
ok(count($res['failed']) === 3, 'an unreadable document was counted as read');
ok($conn->rows === $before,
   'a failed refresh rewrote the rows anyway: a blank name is worse than a stale one, and '
 . 'this is the rule verify-xrpl.php states as "a cleared-then-partially-rebuilt table is '
 . 'not a smaller truth, it is a wrong one"');

echo "\n-- a document with no name is not an answer either --\n";
foreach (ipfs_gateways() as $g) foreach (array(1, 2, 3) as $t)
	$DOCS[$g . $DIRC . '/' . $t . '.json'] = json_encode(
		array('image' => 'ipfs://' . nfrh_cid('later' . $t)));
$before = $conn->rows;
$res = nfrh_run($conn, nfrh_assets());
ok($conn->rows === $before,
   'a nameless document overwrote the stored name, which is how a collection ends up with '
 . 'blank titles');

echo "\n-- a write that matches no row is not a change --\n";
/*
 * mysqli::query() answers TRUE for an UPDATE that matched nothing, so a
 * counter built on the return value reports repairs that never happened --
 * which is how updateNFTMetadata()'s hardcoded chain survived a release.
 * The library counts affected_rows instead.
 */
$conn9 = new NfrhConn();
$conn9->rows = nfrh_rows($PRE, POLYGON_CHAIN_ID);       // rows are chain 4
$res = nfrh_run($conn9, nfrh_assets(), ROBINHOOD_CHAIN_ID);   // asked as chain 5
ok($res['changed'] === 0,
   'a refresh that matched no row reported ' . $res['changed'] . ' changed -- the counter is '
 . 'reading query()\'s return value again, which is true for an UPDATE that touched nothing');
ok(count($res['failed']) === 3,
   'a write that landed nowhere was not reported as a failure, so a sweep would walk a whole '
 . 'collection and claim success');

echo "\n-- the chain travels with the write --\n";
/* The same asset ids, recorded against POLYGON. A refresh asked for chain 5
   must not touch them -- updateNFTMetadata()'s WHERE is the only thing
   standing between the two chains' rows. */
foreach (ipfs_gateways() as $g) foreach (array(1, 2, 3) as $t)
	$DOCS[$g . $DIRC . '/' . $t . '.json'] = json_encode(
		array('name' => 'PERP #' . $t, 'image' => 'ipfs://' . nfrh_cid('art' . $t)));
$conn2 = new NfrhConn();
$conn2->rows = nfrh_rows($PRE, POLYGON_CHAIN_ID);
$res = nfrh_run($conn2, nfrh_assets(), ROBINHOOD_CHAIN_ID);
ok($conn2->rows[$CONTRACT . ':1']['ipfs'] === $PRE,
   "a refresh on chain 5 rewrote a chain 4 row, so the two chains' rows are not separated "
 . 'at all');

echo "\n-- one asset, the shape the My NFTs button needs --\n";
$conn3 = new NfrhConn();
$conn3->rows = nfrh_rows($PRE);
$row = array('asset_id' => $CONTRACT . ':2', 'blockchain_id' => ROBINHOOD_CHAIN_ID);
$one = nft_refresh_one($conn3, $row, array('node' => 'http://node.test', 'fetch' => 'nfrh_fetch'));
ok(!empty($one['ok']) && $one['changed'] === 1, 'one asset did not refresh on its own');
ok($conn3->rows[$CONTRACT . ':2']['ipfs'] === nfrh_cid('art2'), 'the single refresh wrote the wrong row');
ok($conn3->rows[$CONTRACT . ':1']['ipfs'] === $PRE,
   'refreshing one NFT rewrote its neighbours too, which is a sweep nobody asked for');
/* A CHAIN THAT CANNOT CHANGE IS REFUSED BY THE LIBRARY, not only hidden in
   the UI: the endpoint is reachable by anyone with a session. */
$one = nft_refresh_one($conn3, array('asset_id' => 'abc', 'blockchain_id' => 1));
ok(empty($one['ok']) && $one['why'] === 'nothing-to-refresh',
   'a Cardano asset was accepted for refresh by the library');
/* AND AN ASSET ID THAT IS NOT contract:tokenId. */
$one = nft_refresh_one($conn3, array('asset_id' => 'no-colon', 'blockchain_id' => ROBINHOOD_CHAIN_ID));
ok(empty($one['ok']) && $one['why'] === 'bad-asset-id', 'a malformed EVM asset id was accepted');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
