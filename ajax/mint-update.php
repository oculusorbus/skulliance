<?php
/**
 * ajax/mint-update.php -- rewrite a minted Fighter's datum to match it now.
 *
 * THE CAPABILITY CIP-68 EXISTS FOR. A Fighter's traits change when a player
 * re-kits it, and CIP-25 metadata is frozen at mint -- the chain would show
 * whatever it looked like on minting day, forever. This spends the reference
 * token and recreates it with current metadata. The (222) token in the
 * player's wallet is never touched: it finds its metadata by NAME, so it
 * follows on its own.
 *
 * THE ARTWORK FOLLOWS THE TRAITS. A changed build is a changed picture, so it
 * is re-rendered and re-pinned first. Rendering is byte-deterministic, so an
 * unchanged build produces the identical CID and nothing is pinned twice --
 * which is why this can simply always check rather than try to be clever
 * about when to.
 *
 * IT BUILDS ONLY. The transaction is kept HERE and submitted from here; the
 * browser gets a copy to sign and nothing else. Signing whatever a client
 * hands back would let one substitute a transaction that spends the
 * reference token to itself, and our policy key would authorise it.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../dhcfighters-lib.php';
require_once __DIR__ . '/../dhc-json.php';
require_once __DIR__ . '/../lib/ipfs-lib.php';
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

/* The opposite test from the mint: this one REQUIRES that it reached the
   chain, because there is no reference token to update until it has. */
if (!$row || !dhcmint_already_done($row)) {
	dhc_json(array('ok' => false,
	               'error' => 'this Fighter has not been minted on ' . $network . ' yet'));
}

if (is_string($utxos)) $utxos = array($utxos);
$utxos = array_values(array_filter(array_map('strval', (array) $utxos), function ($u) {
	return $u !== '' && preg_match('/^[0-9a-fA-F]+$/', $u);
}));
if (!$utxos)        dhc_json(array('ok' => false, 'error' => 'your wallet reported nothing to spend'));

/*
 * A CHANGED FIGHTER GETS LOOKED AT BEFORE THE TOKEN FOLLOWS IT.
 *
 * An update rewrites the artwork as well as the words, so it can introduce
 * exactly the layer collisions the mint review exists to catch -- and it can
 * do it to a token that is already out in the world. Asked for in as many
 * words: "shouldn't there be an approval process for updates in case the
 * trait changes create issues?"
 *
 * It reuses approved_hash rather than inventing a second approval. That
 * column already records WHAT was approved, so "has somebody looked at this
 * exact build" is one comparison, and the same answer gates a first mint and
 * an update. Nothing to keep in step.
 */
if (dhcmint_approval_required($conn, $network)) {
	$liveHash = (string) ($g['fighter']['traits_hash'] ?? '');
	$okHash   = (string) ($row['approved_hash'] ?? '');
	if ($liveHash !== '' && ($okHash === '' || !hash_equals($okHash, $liveHash))) {
		dhc_json(array('ok' => false, 'needs_review' => true,
			'error' => 'this build has not been looked at yet - it is in the queue, and you '
			         . 'will be told the moment it is cleared'));
	}
}
if ($change === '') dhc_json(array('ok' => false, 'error' => 'your wallet reported no change address'));

$change = cardano_addr_bech32($change);
$d = $change === '' ? null : cardano_bech32_decode($change);
if (!$d || cardano_addr_network(bin2hex($d['bytes'])) !== $network) {
	dhc_json(array('ok' => false,
	               'error' => 'your wallet is on a different network from the one being updated'));
}

/*
 * RE-RENDER AND RE-PIN, ALWAYS. Deterministic rendering makes this cheap when
 * nothing changed -- same traits, same bytes, same CID, and the pin list is
 * keyed by CID so it counts once.
 */
$cid = (string) $row['image_cid'];
$sameTraits = json_encode($g['traits']) === (string) $row['traits'];
if (!$sameTraits || $cid === '') {
	$tmp = sys_get_temp_dir() . '/dhcupd-' . (int) $fighter['id'] . '-' . bin2hex(random_bytes(4)) . '.webp';
	$r   = dhcmint_render($g['traits'], (int) $fighter['serial'], $tmp, 2500);
	if (!$r['ok']) {
		@unlink($tmp);
		dhc_json(array('ok' => false, 'error' => 'some of this Fighter has no full-resolution artwork',
		               'missing' => $r['missing']));
	}
	$pinName = dhcmint_asset_plain($fighter['serial'])
	         . ($network === 'preprod' ? '-PREPROD-TEST' : '') . '.webp';
	$pin = ipfs_pin($tmp, $pinName);
	@unlink($tmp);
	if (!$pin['ok']) dhc_json(array('ok' => false, 'error' => 'could not pin the new artwork: ' . $pin['error']));
	$cid = $pin['cid'];
}

$built = dhcmint_build_update($conn, $fighter, $g['traits'], $cid, $network, $utxos, $change);
if (!$built['ok']) dhc_json(array('ok' => false, 'error' => $built['error']));

$wrote = dhcmint_set_state($conn, $row['id'], $row['state'], array(
	'update_body' => $built['transaction'],
	'updated_cid' => $cid,
	'traits'      => json_encode($g['traits']),
	'metadata'    => json_encode($built['metadata']),
));
if (!$wrote) {
	dhc_json(array('ok' => false,
	               'error' => 'built the update but could not record it: ' . dhcmint_db_error($conn)));
}
$conn->close();

dhc_json(array('ok' => true, 'transaction' => $built['transaction'],
               'image_cid' => $cid, 'traits_changed' => !$sameTraits,
               'fee' => $built['fee'] ?? null, 'ref_input' => $built['ref_input'] ?? '',
               'metadata' => $built['metadata']));
