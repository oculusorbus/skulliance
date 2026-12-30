<?php
/**
 * ajax/dhc-name-available.php
 *
 * Is this name free? Asked while the player types, so a unique-name rule is
 * something they are told as they choose rather than something the Save
 * button refuses after the traits are picked.
 *
 * ADVISORY, NOT THE RULE. dhcf_save_fighter() and dhcf_rename_fighter() both
 * check again inside the transaction, because two players can be typing the
 * same name at the same moment and this endpoint cannot see that. What it
 * prevents is the dead click, not the collision.
 */
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../dhcfighters-lib.php';
require_once __DIR__ . '/../dhc-json.php';

if (empty($_SESSION['userData']['user_id'])) { dhc_json(array('ok' => false)); exit; }

$name = dhcf_clean_name((string)($_POST['name'] ?? $_GET['name'] ?? ''));
/* Editing or renaming: the Fighter does not collide with itself. Ownership is
   not checked because nothing is written -- the worst this leaks about a
   Fighter you do not own is a name you would see in the Collection anyway. */
$id   = (int)($_POST['id'] ?? $_GET['id'] ?? 0);

if ($name === '') { $conn->close(); dhc_json(array('ok' => true, 'available' => true, 'message' => '')); exit; }

$held = dhcf_name_holder($conn, $name, $id);
$conn->close();

/*
 * TWO WORDINGS, and the short one is not laziness.
 *
 * The assembler shows this under the Save bar, which is a flex row the name
 * field sits in. A three-line message grows that row, and dhcfighters.php
 * carries a long comment about what moving layout under a focused field does
 * on iOS. One line is also all the live check has to say: which Fighter holds
 * it and what to do about it belong in the refusal, where the player has
 * actually committed to the name.
 */
dhc_json(array(
	'ok'        => true,
	'name'      => $name,
	'available' => $held === null,
	'short'     => $held === null ? '' : 'Taken by ' . dhcf_default_name((int)$held['serial']) . '. Pick another.',
	'message'   => $held === null ? '' : dhcf_name_taken_message($held),
));
