<?php
/**
 * ajax/mint-status.php -- where a submitted mint has got to.
 *
 * Confirmation on Cardano is minutes, not seconds, so the page polls
 * this. It is a READ with one write: the moment the chain says a
 * transaction is on it, the row becomes 'confirmed'. That write is
 * what the rest of the platform will watch for.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../dhcfighters-lib.php';
require_once __DIR__ . '/../dhc-json.php';
require_once __DIR__ . '/../lib/dhcmint-lib.php';

$user_id = (int) ($_SESSION['userData']['user_id'] ?? 0);
$id      = (int) ($_POST['fighter_id'] ?? $_GET['fighter_id'] ?? 0);
$network = (string) ($_POST['network'] ?? $_GET['network'] ?? '');

if ($user_id <= 0) dhc_json(array('ok' => false, 'error' => 'not signed in'));
try { anvil_network_guard($network); }
catch (Exception $e) { dhc_json(array('ok' => false, 'error' => 'unknown network')); }

$f = dhcmint_fighter_for_user($conn, $user_id, $id);
if (!$f) dhc_json(array('ok' => false, 'error' => 'no such Fighter, or it is not yours'));

$row = dhcmint_row($conn, $f['id'], $network);
if (!$row) dhc_json(array('ok' => true, 'state' => 'none'));

$out = array('ok' => true, 'state' => $row['state'], 'tx_hash' => $row['tx_hash'],
             'asset_name' => $row['asset_name'], 'policy_id' => $row['policy_id'],
             'image_cid' => $row['image_cid'], 'error' => $row['error']);

/*
 * CONFIRMATION GOES THROUGH dhcmint_refresh(), NOT THROUGH ITS OWN WRITE.
 *
 * This used to ask Anvil for a status and flip the row to 'confirmed' itself.
 * That is the same decision dhcmint_refresh() makes, made a second time and
 * made less: confirming is not one write, it is the state, the nfts row that
 * records who holds the token, and the announcement. A mint confirmed by the
 * PLAYER'S OWN BROWSER -- which is the normal case, because they sit on the
 * page watching -- got the state and neither of the other two. The platform
 * then believed the Fighter was minted while nothing linked it to an asset.
 *
 * It also asked Anvil on a path that no longer mints through Anvil.
 */
if ($row['state'] === 'submitted' && $row['tx_hash'] !== '') {
	$res = dhcmint_refresh($conn, $row);
	$out['state']         = (string) ($res['state'] ?? $row['state']);
	$out['confirmations'] = (int) ($res['confirmations'] ?? 0);
	if (empty($res['ok'])) $out['chain_error'] = (string) ($res['error'] ?? '');
}

dhc_json($out);
