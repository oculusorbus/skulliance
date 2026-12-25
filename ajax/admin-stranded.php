<?php
/**
 * ajax/admin-stranded.php -- the stranded list, fetched after the page.
 *
 * REPORTED: "the admin menu loads on verify player, the content just
 * doesn't load on mobile. It loads on browser but takes a bit to
 * render."
 *
 * The list is the slow half of that page and the least urgent thing on
 * it -- somebody opens Verify Player to verify a player. So the page
 * renders without it and asks for it afterwards: the thing you came for
 * is on screen immediately, and the survey arrives when it arrives.
 *
 * The query itself got faster too (see va_stranded), but a page must not
 * depend on a survey of every account being quick. That is the part that
 * cannot be fixed by making it quicker.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../admin-lib.php';
admin_require();
require_once __DIR__ . '/../lib/verify-admin-lib.php';

header('Content-Type: application/json');

$as_chain = isset($_GET['chain']) ? (int) $_GET['chain'] : VA_CARDANO;
$as_all   = va_chains();
if (!isset($as_all[$as_chain])) $as_chain = VA_CARDANO;

echo json_encode(array(
	'chain' => $as_chain,
	'label' => $as_all[$as_chain]['label'],
	'rows'  => va_stranded($conn, $as_chain, 50),
));
