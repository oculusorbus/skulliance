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

if ($row['state'] === 'submitted' && $row['tx_hash'] !== '') {
	$st = anvil_tx_status($row['tx_hash'], $network);
	if ($st['ok']) {
		$status = strtoupper((string) ($st['data']['status'] ?? ''));
		$out['chain'] = $status;
		if ($status === 'CONFIRMED' || $status === 'ONCHAIN') {
			dhcmint_set_state($conn, $row['id'], 'confirmed', array('tx_hash' => $row['tx_hash']));
			$out['state'] = 'confirmed';
		}
	}
}

dhc_json($out);
