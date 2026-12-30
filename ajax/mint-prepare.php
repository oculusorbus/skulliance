<?php
/**
 * ajax/mint-prepare.php -- render a Fighter at full size and pin it.
 *
 * STEP ONE OF THREE, and the only one that costs anything before the
 * player has committed: it renders 2500px of PNG and uploads it. It is
 * therefore idempotent on purpose -- a Fighter already pinned returns
 * the CID it already has rather than pinning a second copy, so a
 * double-tap costs nothing and a retry after a failed build does not
 * re-upload.
 *
 * NOTHING HERE TOUCHES A CHAIN. No transaction is built, nothing is
 * signed, no fee is incurred. The player has not yet seen a wallet
 * prompt at this point and may still walk away.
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

$g = dhcmint_gate($conn, $user_id, $id, $network);
if (!$g['ok']) dhc_json(array('ok' => false, 'error' => $g['error']));

$fighter = $g['fighter'];
$row     = dhcmint_ensure_row($conn, $fighter, $network, $user_id);
if (!$row) dhc_json(array('ok' => false, 'error' => 'could not open a mint record'));

if (dhcmint_already_done($row)) {
	dhc_json(array('ok' => false, 'error' => 'this Fighter has already been minted on ' . $network,
	               'state' => $row['state'], 'tx_hash' => $row['tx_hash']));
}

/* Already pinned: hand back what we have. */
if ($row['image_cid'] !== '') {
	dhc_json(array('ok' => true, 'state' => $row['state'], 'image_cid' => $row['image_cid'],
	               'asset_name' => $row['asset_name'],
	               'metadata' => json_decode((string) $row['metadata'], true)));
}

/*
 * The render goes to a temporary file rather than the vault, because a
 * file is only worth keeping once it has a CID to be named by -- and
 * ipfs_pin() does that copy itself on success.
 */
$tmp = sys_get_temp_dir() . '/dhcmint-' . (int) $fighter['id'] . '-' . bin2hex(random_bytes(4)) . '.webp';
$r   = dhcmint_render($g['traits'], (int) $fighter['serial'], $tmp, 2500);
if (!$r['ok']) {
	@unlink($tmp);
	dhcmint_set_state($conn, $row['id'], 'failed', array(),
		'full-resolution art missing: ' . implode(', ', $r['missing']));
	dhc_json(array('ok' => false,
	               'error' => 'some of this Fighter has no full-resolution artwork',
	               'missing' => $r['missing']));
}

$bytes = filesize($tmp);
/*
 * THE PIN'S NAME SAYS WHICH NETWORK IT WAS FOR.
 *
 * Pinata has no idea Cardano has networks, so a preprod rehearsal
 * consumes a slot from the same 500-file free tier as a real mint and
 * sits in the same list looking identical to one. Naming it means a
 * clear-out later is reading a list rather than cross-referencing
 * serials against what was only ever a test.
 *
 * Repeat rehearsals are free regardless: the render is deterministic,
 * so the same Fighter produces the same bytes and therefore the same
 * CID, and a pin list keyed by CID counts that once.
 */
$pinName = dhcmint_asset_plain($fighter['serial'])
         . ($network === 'preprod' ? '-PREPROD-TEST' : '') . '.webp';
$pin   = ipfs_pin($tmp, $pinName);
@unlink($tmp);

if (!$pin['ok']) {
	dhcmint_set_state($conn, $row['id'], 'failed', array(), 'pin failed: ' . $pin['error']);
	dhc_json(array('ok' => false, 'error' => 'could not pin the artwork'));
}

/*
 * CONFIRM THE PROVIDER ACTUALLY KEPT IT. This is the gate: an upload
 * that returns 200 and stores nothing would otherwise produce a token
 * pointing at a void, found by whoever buys it.
 */
$held = ipfs_pin_exists($pin['cid']);
if ($held['known'] && !$held['ok']) {
	dhcmint_set_state($conn, $row['id'], 'failed', array(), 'provider does not hold it: ' . $held['error']);
	dhc_json(array('ok' => false, 'error' => 'the upload was accepted but the provider is not holding it'));
}

/*
 * A third-party gateway fetch is ADVISORY. A CID pinned seconds ago is
 * not on another gateway yet -- it has to go and find it first -- so a
 * failure here means "not yet", and blocking a mint on it was blocking
 * perfectly good mints. Recorded either way.
 */
$v = ipfs_verify($pin['cid'], $bytes);
if (!$v['ok']) error_log('ipfs: fresh pin not yet on a gateway: ' . $v['error']);

try {
	$meta = dhcmint_metadata($fighter, $g['traits'], $pin['cid'], $network);
} catch (Exception $e) {
	dhcmint_set_state($conn, $row['id'], 'failed', array(), $e->getMessage());
	dhc_json(array('ok' => false, 'error' => 'could not build the metadata'));
}

/*
 * AND THE WRITE IS CHECKED. This return was ignored, so a failed UPDATE left
 * the row saying 'failed' from an old attempt while this endpoint answered
 * {"ok":true,"state":"pinned"} -- and Build then refused with "prepare this
 * Fighter first" about a Fighter that had just been prepared twice. Reporting
 * a success we did not achieve is worse than failing.
 */
$wrote = dhcmint_set_state($conn, $row['id'], 'pinned', array(
	'image_cid'  => $pin['cid'],
	'pinned_by'  => (string) ($pin['provider'] ?? ipfs_provider()),
	/* The slugs that made this picture, frozen. dhc_fighters.traits is
	   the live build and moves when the player re-kits; this must not. */
	'traits'     => json_encode($g['traits']),
	'asset_name' => dhcmint_asset_plain($fighter['serial']),
	'policy_id'  => dhcmint_policy_id($conn, $network),
	'metadata'   => json_encode($meta),
));
if (!$wrote) {
	dhc_json(array('ok' => false,
		'error' => 'the artwork pinned but the mint row could not be written: '
		         . dhcmint_db_error($conn),
		'image_cid' => $pin['cid']));
}

dhc_json(array('ok' => true, 'state' => 'pinned', 'image_cid' => $pin['cid'],
               'asset_name' => dhcmint_asset_plain($fighter['serial']),
               'provider_holds_it' => $held['ok'],
               'gateway' => $v['ok'] ? $v['gateway'] : ('not yet: ' . implode(' ', $v['tried'])),
               'metadata' => $meta));
