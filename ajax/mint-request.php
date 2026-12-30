<?php
/**
 * ajax/mint-request.php -- ask for a Fighter to be reviewed for minting.
 *
 * DELIBERATELY THE CHEAPEST STEP IN THE WHOLE FLOW. It writes one row.
 * Nothing is rendered, nothing is pinned, nothing is built -- the 2500px
 * composite and the IPFS pin happen only after a human has said yes, because
 * the free pinning tier is finite and a refused request must not spend any of
 * it.
 *
 * THE GATE IS ASKED EVEN THOUGH APPROVAL IS THE POINT. Everything else it
 * checks still applies: minting has to be open, the Fighter has to be theirs,
 * it has to have a name, that name has to be unique, and the combination must
 * not be barred. A request for something that could never mint is a request
 * somebody has to read and reject by hand.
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

/*
 * THE GATE REFUSES AN UNAPPROVED FIGHTER, which is exactly what this endpoint
 * exists to fix -- so it is asked with approval set aside and every other rule
 * still in force. dhcmint_gate() is the only thing that knows those rules, and
 * re-implementing a subset here is how the two come to disagree.
 *
 * A PER-CALL FLAG, NOT A SETTING. The first version of this flipped the
 * approval setting off and back around the call, which would have let any
 * OTHER player mint unapproved during the window -- a race on the one control
 * that exists to stop that.
 */
$g = dhcmint_gate($conn, $user_id, $id, $network, true);

if (!$g['ok']) dhc_json(array('ok' => false, 'error' => $g['error']));

$res = dhcmint_request($conn, $g['fighter'], $network, $user_id);
$conn->close();

if (empty($res['ok'])) dhc_json(array('ok' => false, 'error' => $res['error']));
dhc_json(array('ok' => true, 'state' => $res['state']));
