<?php
/**
 * ajax/mint-update-submit.php -- sign and submit the datum update.
 *
 * THE TRANSACTION COMES FROM THE DATABASE, NOT FROM THE BROWSER. The client
 * sends only its witness. Signing a transaction a client handed back would
 * let one substitute a transaction spending the reference token to itself,
 * and our policy key would authorise it -- the reference token is the
 * collection's metadata, so losing it is losing the collection.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../dhcfighters-lib.php';
require_once __DIR__ . '/../dhc-json.php';
require_once __DIR__ . '/../lib/dhcmint-lib.php';

$user_id = (int) ($_SESSION['userData']['user_id'] ?? 0);
$id      = (int) ($_POST['fighter_id'] ?? 0);
$network = (string) ($_POST['network'] ?? '');
$witness = trim((string) ($_POST['witness'] ?? ''));

$g = dhcmint_gate($conn, $user_id, $id, $network);
if (!$g['ok']) dhc_json(array('ok' => false, 'error' => $g['error']));

$row = dhcmint_row($conn, $g['fighter']['id'], $network);
if (!$row || trim((string) $row['update_body']) === '') {
	dhc_json(array('ok' => false, 'error' => 'build the update first'));
}
if ($witness !== '' && !preg_match('/^[0-9a-fA-F]+$/', $witness)) {
	dhc_json(array('ok' => false, 'error' => 'that witness is not hex'));
}

$res = dhcmint_submit_update((string) $row['update_body'], $witness, $network);
if (!$res['ok']) {
	dhcmint_set_state($conn, $row['id'], $row['state'], array(), 'update failed: ' . $res['error']);
	dhc_json(array('ok' => false, 'error' => $res['error']));
}

/* The mint's own tx_hash and state are left alone: this is a second
   transaction against the same token, not a replacement for the first. */
dhcmint_set_state($conn, $row['id'], $row['state'], array(
	'update_tx'   => $res['tx_hash'],
	'image_cid'   => (string) $row['updated_cid'] !== '' ? (string) $row['updated_cid'] : (string) $row['image_cid'],
	'update_body' => '',
));
$conn->close();

dhc_json(array('ok' => true, 'tx_hash' => $res['tx_hash']));
