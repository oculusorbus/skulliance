<?php
/**
 * verify-owner-harness.php -- CLI only. No database, no network.
 *
 * THE ADDRESS DECIDES WHO OWNS AN NFT. NEVER THE SESSION.
 *
 * verifyNFTs() and processNFT() both used to read:
 *
 *     if (isset($_SESSION['userData']['user_id'])) $user_id = $_SESSION...
 *     else                                         $user_id = getUserId($conn, $address);
 *
 * which is right in exactly one situation -- a player connecting their
 * own wallet -- and wrong in every other, because verifyNFTs() is handed
 * getAddresses(): EVERY registered wallet on the platform. The loop walks
 * strangers' addresses holding the logged-in user's id.
 *
 * updateNFT()'s `AND user_id = '0'` is what kept that from being a
 * catastrophe: only unowned rows can be captured, and the only zeroed
 * rows are normally the connecting user's own.
 *
 * ADMIN VERIFY BROKE THAT INVARIANT. It clears the PLAYER's rows, then
 * runs the pass under the ADMIN's session, so every row it had just
 * zeroed was written to the admin and every token with no row yet was
 * CREATED owned by the admin.
 *
 * REPORTED as "pigman has 38 nfts and it's showing 26". The audit found
 * all 38 of his PERPs filed under user 1 -- an account holding exactly
 * one of them on chain.
 *
 * So: drive it, with a session belonging to somebody else.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';

/* getUserId() is the one thing the helper leans on, and db.php cannot be
   loaded here (it connects). This is its shape: the wallets row wins. */
$GLOBALS['vo_wallets'] = array();
function getUserId($conn, $address) {
	return isset($GLOBALS['vo_wallets'][$address])
	     ? strval($GLOBALS['vo_wallets'][$address]) : null;
}

/* The helper, lifted and run rather than read. verify.php itself cannot
   be included -- it opens with platform includes -- so the function is
   taken out of the source, which also proves it is still in there. */
$raw = (string) @file_get_contents(__DIR__ . '/verify.php');
ok($raw !== '', 'verify.php could not be read');
$at  = strpos($raw, 'function skl_owner_of_address(');
ok($at !== false,
   'skl_owner_of_address() is gone. The two call sites then have to decide ownership '
 . 'for themselves, which is how they came to disagree in the first place');
if ($at !== false) {
	$end = strpos($raw, "\n}", $at);
	eval(substr($raw, $at, $end - $at + 2));
}

echo "the address decides, with a session that says otherwise\n";
$GLOBALS['vo_wallets'] = array('addr_pigman' => 101, 'addr_admin' => 1);
$_SESSION = array('userData' => array('user_id' => 1));   // an admin is logged in
$conn = new stdClass();

ok(skl_owner_of_address($conn, 'addr_pigman') === 101,
   'an address belonging to player 101 resolved to somebody else while an admin was '
 . 'logged in -- this is the bug that moved 38 NFTs into the admin account');
ok(skl_owner_of_address($conn, 'addr_admin') === 1,
   'an address that really is the admin\'s did not resolve to the admin');

echo "\nan unlinked address owns nothing, rather than belonging to whoever is logged in\n";
ok(skl_owner_of_address($conn, 'addr_nobody') === 0,
   'an address nobody has linked resolved to a user. Falling back to the session here is '
 . 'the same bug wearing a different hat: it hands a stranger\'s NFT to whoever happened '
 . 'to trigger the pass');
ok(skl_owner_of_address($conn, '') === 0, 'an empty address resolved to a user');

echo "\nand neither call site reads the session any more\n";
$src = harness_strip_comments($raw);

/* verifyNFTs()'s loop. */
$fnAt  = strpos($src, 'function verifyNFTs(');
$fnEnd = strpos($src, 'function processNFTMetadata(');
$fn = ($fnAt !== false && $fnEnd !== false) ? substr($src, $fnAt, $fnEnd - $fnAt) : '';
ok($fn !== '', 'verifyNFTs() could not be isolated, so nothing below is reading it');
ok(strpos($fn, "\$_SESSION['userData']['user_id']") === false,
   'verifyNFTs() reads the session again to decide ownership. It is handed EVERY wallet '
 . 'on the platform, so that assigns strangers\' NFTs to whoever is logged in');
ok(strpos($fn, 'skl_owner_of_address($conn, $address)') !== false,
   'verifyNFTs() no longer resolves the owner from the address it is processing');

/* processNFT(), which is what actually writes the row. */
$pnAt  = strpos($src, 'function processNFT($conn');
$pnEnd = strpos($src, 'function ', $pnAt + 10);
$pn = ($pnAt !== false) ? substr($src, $pnAt, ($pnEnd ?: strlen($src)) - $pnAt) : '';
ok($pn !== '', 'processNFT() could not be isolated');
ok(strpos($pn, "\$_SESSION['userData']['user_id']") === false,
   'processNFT() reads the session again to decide ownership -- it is the function that '
 . 'writes the row, so this is where a stranger\'s NFT actually changes hands');
ok(strpos($pn, 'skl_owner_of_address($conn, $address)') !== false,
   'processNFT() no longer resolves the owner from the address that holds the NFT');

/*
 * AND THE GUARD THAT LIMITED THE DAMAGE STAYS. updateNFT() only moves a
 * row that is currently unowned. That is what stopped the old bug taking
 * every NFT on the platform rather than the ones a pass had just zeroed,
 * and it is also why a wrongly-assigned row cannot heal itself on a
 * re-verify -- which is a separate problem, repaired deliberately rather
 * than by loosening this.
 */
$db = harness_strip_comments((string) @file_get_contents(__DIR__ . '/db.php'));
$upAt = strpos($db, 'function updateNFT($conn');
$up = $upAt !== false ? substr($db, $upAt, 400) : '';
ok($up !== '', 'updateNFT() could not be found');
ok(strpos($up, "user_id = '0'") !== false,
   'updateNFT() will now move a row away from its current owner. That guard is the only '
 . 'reason the session bug cost 38 NFTs instead of every NFT on the platform');

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
