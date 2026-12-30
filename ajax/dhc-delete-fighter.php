<?php
/**
 * ajax/dhc-delete-fighter.php
 * Disassembles a Fighter.
 *
 * Deleting the row IS the refund: availability is owned minus committed, so
 * with the row gone nothing counts those copies as in use. There is no
 * inventory write to get wrong, and no way for the two to disagree.
 *
 * The serial is RELEASED, not retired: with the row gone the number is free,
 * and dhcf_next_serial() hands out the lowest unused one. Disassembly used to
 * burn a number permanently, which mattered when it was also the only way to
 * change a Fighter -- editing covers that now, so deleting a character costs
 * the collection nothing.
 *
 * UNLESS IT HAS BEEN MINTED. Then the number is not ours to give away: DHC2F449
 * would be in somebody's wallet pointing at a character that no longer exists,
 * and the next Fighter built would become 449 and could never be minted. So
 * dhcf_delete_fighter() refuses one that reached the chain, and
 * dhcf_next_serial() skips every number that ever did. A refusal comes back as
 * ok:false with a reason, the same shape as any other.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../dhcfighters-lib.php';

require_once __DIR__ . '/../dhc-json.php';

if (empty($_SESSION['userData']['user_id'])) { dhc_json(array('ok' => false)); exit; }

$fid    = (int)($_POST['id'] ?? 0);
$locked = dhcf_minted_serial_locked($conn, $fid);
$ok     = $locked ? false : dhcf_delete_fighter($conn, (int)$_SESSION['userData']['user_id'], $fid);
$conn->close();

dhc_json(array('ok' => $ok, 'message' => $locked
	? 'This Fighter has been minted, so its number is permanent and it cannot be disassembled. Use Edit to change it.'
	: ($ok ? '' : 'Could not disassemble that Fighter.')));
