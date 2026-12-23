<?php
/**
 * verify-skip-harness.php -- CLI only. No database, no network.
 *
 * ONE UNREADABLE WALLET USED TO TAKE THE WHOLE PLATFORM WITH IT.
 *
 * The nightly pass opens with removeUsers(), which zeroes nfts.user_id
 * for every Cardano holder, and then relies on verifyNFTs() putting it
 * back one wallet at a time. Four exit() calls inside that loop ended the
 * PHP process the moment Koios could not answer for a single address --
 * so everybody it had not reached yet was left owning nothing. No roles,
 * no fighters, no rewards, because updateBalances() never ran either, and
 * the verify window never closed.
 *
 * During the Koios token lapse that was a 403 on the first wallet, every
 * night. A player reported being "out of fighters" for twenty-four hours
 * and his NFT count stuck at 17 of 26.
 *
 * THE exit() WAS NOT PARANOIA, which is why this file exists rather than
 * a one-line deletion. cleanupOrphanedProtectedNFTs() zeroes a protected
 * NFT when its owner's wallet was processed and the NFT did not come
 * back, so letting the pass continue past a wallet nobody could read
 * would read "not found" as "sold" and zero a Diamond Skull, booting
 * every NFT delegated to it. The guard has to survive; only the
 * collateral damage goes.
 *
 * So the properties below are the contract: skip the wallet, remember
 * which, keep it out of the cleanup, and finish the pass.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';

$raw  = (string) @file_get_contents(__DIR__ . '/verify.php');
$src  = harness_strip_comments($raw);
ok($src !== '', 'verify.php could not be read');

/** Just the body of verifyNFTs(), so nothing else in the file answers for it. */
$fnAt = strpos($src, 'function verifyNFTs(');
$fnEnd = strpos($src, 'function processNFTMetadata(');
$fn = ($fnAt !== false && $fnEnd !== false) ? substr($src, $fnAt, $fnEnd - $fnAt) : '';
ok($fn !== '', 'verifyNFTs() could not be isolated, so nothing below is reading it');

echo "a wallet that cannot be read is skipped, not fatal\n";
ok(strpos($fn, 'exit()') === false,
   'verifyNFTs() still ends the process on a failure. removeUsers() has already zeroed every '
 . 'holder by then, so that leaves everyone it had not reached owning nothing -- and it fires '
 . 'on the single-user path too, where the Refresh button kills its own request');
/*
 * FOUR FAILURE BRANCHES, and each one has to put the address on the
 * list before it leaves -- a skip that forgets which wallet it skipped
 * is worse than the exit(), because the caller then hands that wallet
 * to the cleanup as if it had been read.
 */
$branches = preg_split('~\$failed_addresses\[\] = \$address;~', $fn);
ok(count($branches) - 1 === 4,
   'there are ' . (count($branches) - 1) . ' places recording a failed wallet, not the 4 the '
 . 'loop has -- a branch that leaves without recording is one the cleanup will act on');
for ($i = 1; $i < count($branches); $i++) {
	ok(preg_match('~^[^}]{0,400}?\bcontinue\b~s', $branches[$i]) === 1,
	   'a failure branch records the wallet and then carries on into the code below it rather '
	 . 'than moving to the next address');
}

echo "\nand the skip lands on the next WALLET, not the next batch\n";
/*
 * RUN, NOT READ. `continue` and `continue 2` look identical in a diff
 * and mean completely different things here: one of these sites sits
 * two loops deep, and a bare continue there would carry on fetching
 * batches for a wallet whose data is already known to be incomplete.
 * The tokenizer answers it exactly, which no amount of grepping can.
 */
$tokens = token_get_all($raw);
$stack = array(); $pending = null; $sites = array();
foreach ($tokens as $tok) {
	if (is_array($tok)) {
		if ($tok[0] === T_FOREACH || $tok[0] === T_FOR || $tok[0] === T_WHILE) $pending = $tok[2];
		if ($tok[0] === T_CONTINUE) {
			$loops = array();
			for ($i = count($stack) - 1; $i >= 0; $i--) if ($stack[$i] !== 0) $loops[] = $stack[$i];
			$sites[$tok[2]] = $loops;
		}
		continue;
	}
	if ($tok === '{') { $stack[] = $pending ? $pending : 0; $pending = null; }
	elseif ($tok === '}') { array_pop($stack); }
}
/* The address loop, found by its own header rather than by line number. */
$addrLine = 0;
foreach (explode("\n", $raw) as $n => $line) {
	if (strpos($line, 'foreach($addresses AS $index => $address){') !== false) { $addrLine = $n + 1; break; }
}
ok($addrLine > 0, 'the wallet loop could not be found, so the depth check below ran against nothing');

/* Every continue that belongs to a failure branch has to name that loop. */
$checked = 0;
foreach ($sites as $line => $loops) {
	$text = trim(explode("\n", $raw)[$line - 1]);
	if (strpos($text, 'continue') === false) continue;
	/* Only the ones this change added: they sit inside the wallet loop. */
	if (!in_array($addrLine, $loops, true)) continue;
	$want = array_search($addrLine, $loops, true) + 1;   /* 1-based level */
	$got  = preg_match('~continue\s+(\d+)~', $text, $m) ? (int) $m[1] : 1;
	if ($line < $addrLine) continue;
	$checked++;
	ok($got === $want,
	   'the skip on line ' . $line . ' says "continue ' . $got . '" where the wallet loop is '
	 . $want . ' levels up -- it carries on inside the same wallet instead of moving to the next');
}
ok($checked >= 4,
   'only ' . $checked . ' skips were checked for depth, so at least one failure branch is not '
 . 'inside the wallet loop at all and goes somewhere nobody has checked');

echo "\nthe caller keeps the Diamond Skull guard\n";
ok(strpos($src, '&$failed_out=null') !== false || strpos($src, '&$failed_out = null') !== false,
   'verifyNFTs() no longer hands back the wallets it could not read, so the caller cannot tell '
 . 'them from the ones it did');
ok(strpos($src, '$failed_out = array_values(array_unique($failed_addresses));') !== false,
   'the failed list is never written to the out-parameter, so it always comes back empty and '
 . 'every unread wallet is treated as read');
ok(preg_match('~verifyNFTs\(\$conn, \$addresses, \$policies, \$asset_ids, array\(\), 0, \$verify_failed\)~', $src) === 1,
   'the nightly pass does not ask which wallets failed');
ok(preg_match('~array_diff\(\$addresses, \$verify_failed\)~', $src) === 1,
   'the unread wallets are not subtracted before the cleanup. cleanupOrphanedProtectedNFTs() '
 . 'reads "processed and not found" as "sold", so a wallet Koios refused would zero a Diamond '
 . 'Skull and boot every NFT delegated to it -- the exact cascade the old exit() guarded');
ok(preg_match('~cleanupOrphanedProtectedNFTs\(\$conn, \$verify_read, \$nft_owners\)~', $src) === 1,
   'the cleanup is still handed the full address list');

echo "\nand the pass finishes\n";
$closeAt = strpos($src, 'skl_verify_window_close()');
$payAt   = strpos($src, 'updateBalances($conn,');
$cleanAt = strpos($src, 'cleanupOrphanedProtectedNFTs($conn, $verify_read');
ok($closeAt !== false && $cleanAt !== false && $closeAt > $cleanAt,
   'the verify window closes before ownership is settled, or not at all -- a window left open '
 . 'switches role reconciliation off until it expires');
ok($payAt !== false && $payAt > $closeAt,
   'the nightly payout no longer runs after the window closes. It was the quietest casualty of '
 . 'the old exit(): a pass that died on the first wallet paid nobody that night');

echo "\none report, not one per wallet\n";
ok(substr_count($fn, 'sendDM(') === 1,
   'verifyNFTs() DMs ' . substr_count($fn, 'sendDM(') . ' times. Every failure used to send its '
 . 'own paragraph, so a bad night arrived as the same message over and over');
ok(strpos($fn, 'error_log(') !== false,
   'the per-wallet detail is no longer logged, so the one summary DM is all anybody gets');
ok(stripos($fn, 'carried on') !== false,
   'the summary does not say the pass continued, which is the one thing that tells the reader '
 . 'whether everyone else was paid');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
