<?php
/**
 * ajax/mint-submit.php -- add our witness and send it.
 *
 * STEP THREE OF THREE, and the only irreversible one. The player's
 * wallet has signed with partialSign; we add the policy signature,
 * which is what makes a native-script mint valid, and submit.
 *
 * THE TRANSACTION SIGNED IS THE ONE WE BUILT. The client sends back a
 * witness, never a transaction -- the CBOR comes from our own row. A
 * client that could supply both would be a client that could get the
 * policy key to sign anything it liked, which is the entire collection.
 *
 * SUBMITTED IS TERMINAL. The row moves before the result is known,
 * because a timeout on a submitted transaction is not the same as a
 * failure and retrying it could mint twice.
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
if (!$row)                      dhc_json(array('ok' => false, 'error' => 'nothing built for this Fighter'));
if (dhcmint_already_done($row)) dhc_json(array('ok' => false, 'error' => 'already submitted', 'tx_hash' => $row['tx_hash']));
if ($row['state'] !== 'built' || (string) $row['tx_body'] === '') {
	dhc_json(array('ok' => false, 'error' => 'build this Fighter first'));
}
if ($witness === '' || !preg_match('/^[0-9a-fA-F]+$/', $witness)) {
	dhc_json(array('ok' => false, 'error' => 'your wallet did not return a signature'));
}

/* Terminal BEFORE the network call, so a timeout cannot become a
   second submission. A failure after this point is recorded as an
   error against a submitted row rather than reopening it. */
dhcmint_set_state($conn, $row['id'], 'submitted');

$res = dhcmint_submit($conn, (string) $row['tx_body'], $witness, $network);
if (!$res['ok']) {
	dhcmint_set_state($conn, $row['id'], 'failed', array(), 'submit failed: ' . $res['error']);
	dhc_json(array('ok' => false, 'error' => $res['error']));
}

dhcmint_set_state($conn, $row['id'], 'submitted', array('tx_hash' => $res['tx_hash']));
dhc_json(array('ok' => true, 'state' => 'submitted', 'tx_hash' => $res['tx_hash']));
