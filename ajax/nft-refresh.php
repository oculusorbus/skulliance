<?php
/**
 * ajax/nft-refresh.php -- re-read one NFT's metadata, on its owner's say-so.
 *
 * THE CASE THIS EXISTS FOR. nfts.name and nfts.ipfs are written once, at
 * createNFT(), so an NFT first verified while its collection is still
 * pre-reveal keeps the placeholder name and the placeholder picture after
 * the reveal -- forever, because the only repair path in the platform
 * triggers on an EMPTY image and a placeholder is not empty. PERPs made it
 * concrete: on the day it sold out, all 6,000 tokens shared one tokenURI
 * whose document is {"name":"PERPs","image":"ipfs://bafybei...fuzu"}.
 *
 * THE COLLECTION-WIDE SWEEP IS THE REAL FIX (admin-nft-refresh.php): a
 * reveal is one event for every holder, including the ones who never open
 * this page. This button is for the holder who looks before the sweep has
 * run and wants their own card right now.
 *
 * WHAT IS CHECKED, AND WHERE. The chain and the contract come from the ROW,
 * never from the request -- the only thing posted is an nft_id. Ownership is
 * required, because a refresh spends gateway budget and writes to a row.
 */
ob_start();
ini_set('display_errors', 0);
register_shutdown_function(function () {
	$err = error_get_last();
	if ($err && ($err['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) {
		while (ob_get_level() > 0) ob_end_clean();
		if (!headers_sent()) header('Content-Type: application/json');
		echo json_encode(array('success' => false,
			'message' => 'Fatal: ' . $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')'));
	}
});

include '../db.php';
require_once __DIR__ . '/../lib/nft-refresh-lib.php';

header('Content-Type: application/json');

function nfr_out($ok, $msg, $extra = array()) {
	ob_clean();
	echo json_encode(array_merge(array('success' => $ok, 'message' => $msg), $extra));
	exit;
}

/* Restore the session the same way the wallet endpoint does -- a holder who
   has been reading their collection for a while is exactly who presses
   this. Merge, never assign: see skulliance.php's own note. */
if (!isset($_SESSION['logged_in']) && isset($_COOKIE['SessionCookie'])) {
	$c = json_decode($_COOKIE['SessionCookie'], true);
	if (is_array($c)) $_SESSION = array_merge((array)$_SESSION, $c);
}
$me = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;
if ($me < 1) nfr_out(false, 'Sign in to refresh artwork.');

$nft_id = (int)($_POST['nft_id'] ?? 0);
if ($nft_id < 1) nfr_out(false, 'Missing nft_id.');

$r = $conn->query("SELECT n.id, n.asset_id, n.name, n.ipfs, n.user_id, n.blockchain_id,
                          n.collection_id, c.project_id
                     FROM nfts n
                     INNER JOIN collections c ON c.id = n.collection_id
                    WHERE n.id = $nft_id LIMIT 1");
if (!$r || !$r->num_rows) nfr_out(false, 'No such NFT.');
$row = $r->fetch_assoc();

/* OWNERSHIP, not visibility. Reading somebody's dossier is public when they
   allow it; rewriting their row is not. */
if ((int)$row['user_id'] !== $me)
	nfr_out(false, 'That NFT is not in your wallet.');

if (!nft_refresh_supported((int)$row['blockchain_id']))
	nfr_out(false, 'This collection\'s artwork cannot change. Cardano and XRPL metadata is '
	             . 'fixed when the NFT is minted, so there is nothing to re-read.');

/*
 * RATE LIMITED IN THE SESSION, which is enough for what this is.
 *
 * A refresh costs a tokenURI call and a document fetch through the public
 * gateways, and the cost is per press. Two limits: the same NFT cannot be
 * re-read every few seconds, and one visitor cannot walk a whole collection
 * doing it. No new column -- the sweep is what a whole collection goes
 * through, and anybody determined enough to defeat a session is better
 * served by that anyway.
 */
$now  = time();
$seen = isset($_SESSION['nfr_seen']) && is_array($_SESSION['nfr_seen']) ? $_SESSION['nfr_seen'] : array();
foreach ($seen as $k => $t) if ($t < $now - 3600) unset($seen[$k]);
if (isset($seen[$nft_id]) && $seen[$nft_id] > $now - 120)
	nfr_out(false, 'Just refreshed. Give it a minute and try again.');
if (count($seen) >= 40)
	nfr_out(false, 'That is a lot of refreshing. Try again in an hour, or ask an admin to '
	             . 'refresh the whole collection at once.');
$seen[$nft_id] = $now;
$_SESSION['nfr_seen'] = $seen;

$was = array('name' => (string)$row['name'], 'ipfs' => (string)$row['ipfs']);
$res = nft_refresh_one($conn, $row);

if (empty($res['ok'])) {
	$why = isset($res['why']) ? $res['why'] : 'unreadable';
	nfr_out(false, $why === 'nothing-to-refresh'
		? 'There is nothing to re-read for this chain.'
		: 'The metadata could not be read just now. The gateways are often slow for a '
		. 'few minutes after a reveal - try again shortly.');
}

/* Read back, so what is reported is what is stored rather than what was
   intended. */
$now_row = nft_refresh_current($conn, $row['asset_id'], (int)$row['blockchain_id']);
$changed = ($now_row['ipfs'] !== $was['ipfs'] || $now_row['name'] !== $was['name']);

/* The picture as the grid would resolve it, cache-busted: the <img> on the
   page is already showing the old one under this NFT's URL. */
$img = getIPFS($now_row['ipfs'], (int)$row['collection_id'], (int)$row['project_id']);
if ($img !== '' && strpos($img, 'data:') !== 0)
	$img .= (strpos($img, '?') === false ? '?' : '&') . 'r=' . $now;

nfr_out(true, $changed
	? 'Artwork refreshed.'
	: 'Already up to date - the collection is still serving the same artwork.',
	array('changed' => $changed, 'image' => $img, 'name' => $now_row['name']));
