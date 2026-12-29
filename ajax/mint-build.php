<?php
/**
 * ajax/mint-build.php -- turn a pinned Fighter into an unsigned transaction.
 *
 * STEP TWO OF THREE. The browser has asked the player's wallet for its
 * UTxOs and change address over CIP-30 and sends them here; Anvil
 * builds a transaction that mints both halves of the CIP-68 pair and
 * the player pays for it. The result goes back for the wallet to sign.
 *
 * STILL NOTHING IS COMMITTED. A built transaction that is never
 * submitted costs nobody anything, which is why the row stays at
 * 'built' and can be rebuilt -- UTxOs go stale, wallets change, people
 * close tabs.
 *
 * THE ADDRESSES ARE NOT TAKEN ON TRUST FROM THE PAGE. The destination
 * for the user token is the change address the wallet reported, not
 * anything the caller chose, so a tampered request cannot redirect
 * somebody else's mint into its own wallet.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../dhcfighters-lib.php';
require_once __DIR__ . '/../dhc-json.php';
require_once __DIR__ . '/../lib/dhcmint-lib.php';

$user_id = (int) ($_SESSION['userData']['user_id'] ?? 0);
$id      = (int) ($_POST['fighter_id'] ?? 0);
$network = (string) ($_POST['network'] ?? '');
$change  = trim((string) ($_POST['change_address'] ?? ''));
$utxos   = $_POST['utxos'] ?? array();

$g = dhcmint_gate($conn, $user_id, $id, $network);
if (!$g['ok']) dhc_json(array('ok' => false, 'error' => $g['error']));

$fighter = $g['fighter'];
$row     = dhcmint_row($conn, $fighter['id'], $network);
if (!$row)                      dhc_json(array('ok' => false, 'error' => 'prepare this Fighter first'));
if (dhcmint_already_done($row)) dhc_json(array('ok' => false, 'error' => 'already minted', 'tx_hash' => $row['tx_hash']));
if ($row['image_cid'] === '')   dhc_json(array('ok' => false, 'error' => 'prepare this Fighter first'));

/* A wallet that reports nothing to spend cannot pay for a mint, and the
   error from Anvil for an empty UTxO set is not one a player could act on. */
if (is_string($utxos)) $utxos = array($utxos);
$utxos = array_values(array_filter(array_map('strval', (array) $utxos), function ($u) {
	return $u !== '' && preg_match('/^[0-9a-fA-F]+$/', $u);
}));
if (!$utxos)        dhc_json(array('ok' => false, 'error' => 'your wallet reported nothing to spend'));
if ($change === '') dhc_json(array('ok' => false, 'error' => 'your wallet reported no change address'));

/*
 * THE WALLET MUST BE ON THE NETWORK BEING MINTED ON.
 *
 * CIP-30 returns the change address as hex-encoded bytes, not bech32,
 * so a "starts with addr_test1" test would never fire at all -- the
 * guard that is supposed to stop a mainnet wallet minting on preprod
 * would silently pass everything. The network id is the low nibble of
 * the address's first byte; that is what gets checked, and the address
 * is normalised to bech32 before it goes anywhere near Anvil.
 */
$change = cardano_addr_bech32($change);
if ($change === '') dhc_json(array('ok' => false, 'error' => 'your wallet returned an address we could not read'));

$d = cardano_bech32_decode($change);
if (!$d || cardano_addr_network(bin2hex($d['bytes'])) !== $network) {
	dhc_json(array('ok' => false,
	               'error' => 'your wallet is on a different network from the one being minted'));
}

$built = dhcmint_build_mint($conn, $fighter, $g['traits'], $row['image_cid'],
                            $network, $change, $utxos, $change);
if (!$built['ok']) {
	dhcmint_set_state($conn, $row['id'], 'failed', array(), 'build failed: ' . $built['error']);
	dhc_json(array('ok' => false, 'error' => $built['error']));
}

dhcmint_set_state($conn, $row['id'], 'built', array(
	'tx_body'    => $built['transaction'],
	'dest_addr'  => $change,
	'policy_id'  => $built['policyId'],
	'asset_name' => $built['assetName'],
	'metadata'   => json_encode($built['metadata']),
));

dhc_json(array('ok' => true, 'state' => 'built',
               'transaction' => $built['transaction'],
               'asset_name'  => $built['assetName'],
               'policy_id'   => $built['policyId']));
