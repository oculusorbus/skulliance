<?php
/**
 * verify-admin-harness.php -- CLI only. A fake mysqli, no network.
 *
 * THE TOOL EXISTS BECAUSE THE ANSWER WAS A GUESS. A player had no
 * fighters for a day and a count stuck at 17 of 26, and the only thing
 * available was "press Refresh and wait" plus a theory about the nightly
 * pass. This screen looks, acts and reports.
 *
 * WHAT MUST NOT GO WRONG, in order of how much it would cost:
 *
 *   1. The run CLEARS a player's rows before rebuilding them. Anything
 *      that stops it halfway empties the account, so the held ids are
 *      snapshotted first and put back if the rebuild does not finish.
 *      Nothing else here matters as much as that.
 *   2. A report that reads as success when a wallet could not be read.
 *      "Nothing changed" and "we could not look" are opposite answers
 *      and they produce the same numbers.
 *   3. A reading that is confidently wrong: somebody mid-pass looks
 *      exactly like somebody stranded, and the difference is a file.
 *
 * So va_run_user() is RUN here with its work injected, once per outcome.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/verify-admin-lib.php';

/**
 * A mysqli that answers the three questions va_run_user() asks: the
 * player's wallets, and the NFT ids they own before and after.
 */
/*
 * A RESULT THE LIBRARY WILL ACCEPT. va_wallets() and va_owned_ids() both
 * guard with `instanceof mysqli_result` -- which is right, because with
 * mysqli_report off a query naming a missing column returns false -- so a
 * plain stub class is silently skipped and every count comes back zero.
 * It has to subclass the real thing, and it must NOT declare $num_rows:
 * that is a real property on an unconstructed mysqli_result and
 * redeclaring it throws.
 */
class VaRes extends mysqli_result {
	private $rows;
	function __construct($rows) { $this->rows = $rows; }
	#[\ReturnTypeWillChange]
	function fetch_assoc() { return array_shift($this->rows); }
}
class VaConn extends mysqli {
	public $wallets = array('stake1aaa', 'stake1bbb');
	public $owned = array();         /* queue: one answer per nfts read */
	public $unowned = 26;            /* rows sitting at user_id = 0 */
	public $log = array();
	function __construct() {}
	#[\ReturnTypeWillChange]
	function query($sql, $mode = MYSQLI_STORE_RESULT) {
		$this->log[] = preg_replace('~\s+~', ' ', trim($sql));
		if (stripos($sql, 'FROM wallets') !== false) {
			$out = array();
			foreach ($this->wallets as $w) $out[] = array('stake_address' => $w);
			return new VaRes($out);
		}
		/* COUNT(*) of unowned rows, for va_restore_unowned(). Without an
		   answer here it returns 0 before reaching its UPDATE, and a
		   mutation that restored on the count would be unobservable. */
		if (stripos($sql, 'COUNT(*) AS n FROM nfts') !== false) {
			return new VaRes(array(array('n' => $this->unowned)));
		}
		if (stripos($sql, 'FROM nfts') !== false && stripos($sql, 'SELECT id') !== false) {
			$ids = array_shift($this->owned);
			$out = array();
			foreach ((array) $ids as $i) $out[] = array('id' => $i);
			return new VaRes($out);
		}
		return true;                 /* the UPDATE the restore would run */
	}
	#[\ReturnTypeWillChange]
	function real_escape_string($s) { return addslashes($s); }
	function said($needle) {
		foreach ($this->log as $q) if (strpos($q, $needle) !== false) return true;
		return false;
	}
}

echo "the numbers come from the database, not from the run\n";
$c = new VaConn();
$c->owned = array(array(1,2,3), array(1,2,3,4,5));     /* before, after */
$rep = va_run_user($c, 7, function ($conn, $addresses, &$failed) { /* a clean run */ });
ok($rep['ok'] === true, 'a clean run reported failure');
ok($rep['wallets'] === 2, 'the wallet count is wrong');
ok($rep['before'] === 3 && $rep['after'] === 5, 'the before/after counts are wrong');
ok($rep['gained'] === 2 && $rep['lost'] === 0,
   'two new NFTs were not reported as found, which is the whole thing somebody is waiting to '
 . 'hear when they say their purchase has not shown up');

echo "\nand a wallet nobody could read is never reported as a clean run\n";
/*
 * THE WORST OUTCOME THIS CAN HAVE is telling the founder it worked when
 * Koios refused to answer -- "nothing changed" and "we could not look"
 * produce identical counts.
 */
$c = new VaConn();
$c->owned = array(array(1,2,3), array(1,2,3));
$rep = va_run_user($c, 7, function ($conn, $addresses, &$failed) {
	$failed = array('stake1bbb');
});
ok($rep['failed'] === array('stake1bbb'), 'the unread wallet did not come back in the report');
ok(stripos(va_says($rep), 'could not be read') !== false,
   'the sentence does not say a wallet went unread, so an incomplete run reads as a confirmed '
 . 'one -- the two have exactly the same numbers');
ok(stripos(va_says($rep), 'try again') !== false,
   'the report does not say what to do about an unread wallet');

echo "\nlosing rows is said out loud\n";
$c = new VaConn();
$c->owned = array(array(1,2,3,4), array(1,2));
$rep = va_run_user($c, 7, function ($conn, $addresses, &$failed) {});
ok($rep['lost'] === 2 && $rep['gained'] === 0, 'the lost rows were not counted');
ok(stripos(va_says($rep), 'no longer hold') !== false
   && stripos(va_says($rep), 'bad read') !== false,
   'a run that took NFTs off somebody reports it as a routine change. If they have not sold, '
 . 'that is the fault, and it has to read like one');

echo "\nnothing changed is its own answer\n";
$c = new VaConn();
$c->owned = array(array(1,2,3), array(1,2,3));
$rep = va_run_user($c, 7, function ($conn, $addresses, &$failed) {});
ok(stripos(va_says($rep), 'nothing changed') !== false,
   'a run that confirmed what we had does not say so, which is the answer that ends the '
 . 'conversation with the player');
ok(stripos(va_says($rep), 'could not be read') === false,
   'a clean run warns about unread wallets anyway');

echo "\na player with no wallet is refused before anything is cleared\n";
$c = new VaConn();
$c->wallets = array();
$c->owned = array(array(1,2,3));
$ran = false;
$rep = va_run_user($c, 7, function ($conn, $a, &$f) use (&$ran) { $ran = true; });
ok($rep['ok'] === false && $ran === false,
   'a player with no Cardano wallet still had their rows cleared and rebuilt from nothing, '
 . 'which is how you turn a question into an empty account');
ok(stripos($rep['why'], 'no cardano wallet') !== false, 'the refusal does not say why');
ok(va_says($rep) === $rep['why'], 'the refusal is not what the screen prints');

echo "\nand a run that throws puts the player back\n";
/*
 * The shutdown handler is what restores on a fatal, and a harness cannot
 * fire one -- but an exception takes the same path out of the function,
 * and what it must NOT do is report a cleared account as a result.
 */
$c = new VaConn();
/* A SECOND ANSWER IS QUEUED ON PURPOSE: without one, a function that
   wrongly read the table after the throw would still come back empty and
   the check below would pass on a fixture rather than on behaviour. */
$c->owned = array(array(1,2,3,4,5), array(9,9,9));
$rep = va_run_user($c, 7, function ($conn, $a, &$f) { throw new RuntimeException('Koios timed out'); });
ok($rep['ok'] === false, 'a run that threw was reported as a completed one');
ok(stripos($rep['why'], 'koios timed out') !== false,
   'the reason the run stopped is thrown away, so the screen says only that something went '
 . 'wrong');
ok($rep['after'] === 0 && $rep['gained'] === 0,
   'a run that never finished reported an after-count, which would be a reading of a table '
 . 'mid-clear');

echo "\nthe clear is never issued without a snapshot first\n";
$lib = harness_strip_comments((string) @file_get_contents(__DIR__ . '/lib/verify-admin-lib.php'));
ok($lib !== '', 'the library could not be read');
$snapAt  = strpos($lib, '$held = va_owned_ids(');
$guardAt = strpos($lib, 'register_shutdown_function');
$clearAt = strpos($lib, 'removeUser($conn, $user_id, VA_CARDANO)');
ok($snapAt !== false && $guardAt !== false && $clearAt !== false
   && $snapAt < $guardAt && $guardAt < $clearAt,
   'the rows are cleared before they are snapshotted or before the restore is armed -- a '
 . 'timeout in that gap empties the account with nothing to put back');
ok(strpos($lib, 'WHERE user_id = 0 AND id IN (') !== false,
   'the restore writes to rows that are not still at zero, so it could take a row verifyNFTs '
 . 'legitimately handed to somebody else');

echo "\na rebuild that comes back with nothing is refused\n";
/*
 * THIS COST A REAL PLAYER 26 NFTs. The Robinhood pass read his wallet,
 * returned zero, reported no failure, and the clear stood -- while the
 * report said in words "if they have not sold, that is a bad read
 * rather than a change". It said the right thing and did nothing.
 *
 * Going from something to EXACTLY nothing on a manual refresh is
 * overwhelmingly a chain that could not be read. Losing some is a
 * normal outcome and is left alone; losing all of it is put back.
 */
$c = new VaConn();
$c->owned = array(array(1,2,3,4,5), array(), array(1,2,3,4,5));  /* before, empty, restored */
$rep = va_run_user($c, 7, function ($conn, $a, &$f) { /* read fine, found nothing */ });
ok(isset($rep['restored']) && $rep['restored'] === 5,
   'a rebuild that returned nothing left the player holding nothing, which is how a manual '
 . 'refresh turns into a wipe');
ok($rep['after'] === 5,
   'the report says they hold ' . $rep['after'] . ' after a restore that put 5 back');
ok($rep['lost'] === 0, 'the restored NFTs are still being reported as lost');
ok(!empty($rep['failed']),
   'a run that had to put everything back reads as a clean run, so nobody would know the '
 . 'chain could not be read');
ok($c->said('UPDATE nfts SET user_id = 7'),
   'nothing was actually written back to the database');
/* LOSING SOME IS STILL A NORMAL OUTCOME. People do sell. */
$c2 = new VaConn();
$c2->owned = array(array(1,2,3,4,5), array(1,2));
$rep2 = va_run_user($c2, 7, function ($conn, $a, &$f) {});
ok(empty($rep2['restored']) && $rep2['lost'] === 3,
   'a player who genuinely sold three NFTs had them handed back, so the tool can never '
 . 'record a sale');

echo "\nand a wipe that already happened can be put back\n";
ok(function_exists('va_restore_unowned'),
   'there is no way to put back a wipe that happened before the refusal existed, and the '
 . 'rows are sitting at user_id = 0 with the snapshot long gone');
$c3 = new VaConn();
$n = va_restore_unowned($c3, 7, VA_ROBINHOOD, false);
ok($n === 26, 'the count of what could be restored came back as ' . $n . ', not 26');
ok(!$c3->said('UPDATE nfts SET user_id = 7'),
   'counting what could be restored writes to the database, so looking is the same as '
 . 'doing -- on the one operation that must not be accidental');
$c4 = new VaConn();
ok(va_restore_unowned($c4, 7, VA_ROBINHOOD, true) === 26
   && $c4->said('UPDATE nfts SET user_id = 7'),
   'asking for the restore does not actually write it');
$vpg = (string) file_get_contents(__DIR__ . '/admin-verify.php');
ok(strpos($vpg, "!empty(\$_POST['restore_confirm'])") !== false,
   'the restore applies on the first press, with no count shown and nothing confirmed');
ok(strpos($vpg, 'in_array($av_restore_chain, $av_chains, true)') !== false,
   'the restore runs for any chain the request names, including one the player has no '
 . 'wallet on');
ok(strpos($vpg, 'would hand you their NFTs as well') !== false,
   'the restore does not say that it hands over every unowned row on the chain, which is '
 . 'the one thing somebody pressing it needs to have weighed');

echo "\nit verifies the PLAYER, not one chain\n";
/*
 * REPORTED: "pigman has 38 nfts and it's showing 26... verify player is
 * saying nothing is different according to the chain." Then: "his nfts
 * are on robinhood chain, not cardano."
 *
 * Which was the whole thing. This page ran the Cardano verifier and
 * nothing else, so for a player whose NFTs are elsewhere it faithfully
 * re-read a chain they hold nothing on, found it unchanged, and
 * reported no difference -- a true answer to a question nobody asked.
 * The worst kind of diagnostic: confidently correct and useless.
 */
$valib = (string) file_get_contents(__DIR__ . '/lib/verify-admin-lib.php');
$vpage = (string) file_get_contents(__DIR__ . '/admin-verify.php');
ok(function_exists('va_chains'), 'there is no list of chains a player can hold on');
$vc = va_chains();
ok(isset($vc[VA_CARDANO], $vc[VA_ROBINHOOD]),
   'Robinhood Chain is not one of the chains this page can verify, which is the chain the '
 . 'report that prompted this was about');
ok(count($vc) >= 3, 'only ' . count($vc) . ' chains can be verified here');
foreach ($vc as $vid => $vch) {
	ok(!empty($vch['label']), "chain $vid has no label, so its line would read as blank");
	if ($vch['run'] !== null) {
		ok(is_string($vch['run']) && $vch['run'] !== '',
		   "chain $vid has no runner and is not Cardano, so asking for it does nothing");
	}
}
ok(function_exists('va_player_chains'),
   'nothing works out which chains a player actually has a wallet on');
/* THE RUNNER TAKES A CHAIN, and every count inside it uses that chain. */
ok(strpos($valib, 'function va_run_user($conn, $user_id, $run = null, $chain = VA_CARDANO)') !== false,
   'va_run_user still verifies Cardano whatever it is asked for');
ok(substr_count($valib, 'va_owned_ids($conn, $user_id, VA_CARDANO)') === 0,
   'the before or after count is still hardwired to Cardano, so a Robinhood run would '
 . 'report the player\'s Cardano holdings as its result');
ok(strpos($valib, "\$addresses = va_wallets(\$conn, \$user_id, \$chain);") !== false,
   'the wallets are still read for Cardano whatever chain is being verified');
/* AND THE EVM CHAINS CALL THEIR OWN PASS rather than a copy of it. */
ok(strpos($valib, "'run' => 'rh_verify_user'") !== false,
   'Robinhood does not call rh_verify_user(), so the admin page and the player\'s own '
 . 'Refresh can come to different answers');
ok(strpos($valib, "'run' => 'poly_verify_user'") !== false,
   'Polygon does not call poly_verify_user()');
/* The page runs them all and labels each. */
ok(strpos($vpage, 'va_player_chains($conn, (int) $av_who[\'id\'])') !== false,
   'the page does not ask which chains the player holds on');
/*
 * ONE CHAIN PER REQUEST.
 *
 * REPORTED, immediately after the multi-chain fix: "Verify Player
 * doesn't load on mobile". Three chain passes in series is minutes of
 * held connection and a phone gives up long before PHP does --
 * set_time_limit() buys time from the wrong party. Looking a player up
 * is free now; each chain is its own short request.
 */
ok(strpos($vpage, "\$av_pick = isset(\$_POST['chain']) ? (int) \$_POST['chain'] : 0;") !== false,
   'the page does not take a chain from the request, so it either runs them all or runs '
 . 'the wrong one');
ok(strpos($vpage, 'va_run_user($conn, (int) $av_who[\'id\'], null, $av_pick)') !== false,
   'the page does not run the chain it was asked for');
ok(strpos($vpage, "in_array(\$av_pick, \$av_chains, true)") !== false,
   'the page runs whatever chain the request names, including one the player has no wallet '
 . 'on -- and a POST is not a menu');
ok(!preg_match('/foreach \(\$av_chains as \$av_c\) \{\s*\n\s*ob_start/', $vpage),
   'the page still runs every chain in one request, which is the thing that stopped it '
 . 'loading on a phone');
/* AND LOOKING SOMEBODY UP COSTS NOTHING. The chain list and the current
   counts are database reads; no verifier runs until a button is pressed. */
ok(strpos($vpage, 'count(va_owned_ids($conn, (int) $av_who[\'id\'], $av_c))') !== false,
   'the page does not show what each chain currently holds, so there is nothing to read '
 . 'before deciding which one to run');
ok(strpos($vpage, "\$av_rep['label']") !== false,
   'the result does not say which chain it is about, so two lines of "nothing is '
 . 'different" are indistinguishable');

echo "\nthe screen is registered, guarded, and honest\n";
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['verifynow']) && $tabs['verifynow'][0] === 'admin-verify.php',
   'the page is not in the admin nav');
$pg = harness_strip_comments((string) @file_get_contents(__DIR__ . '/admin-verify.php'));
/* Prose on this page is wrapped across lines, so the sentence checks run
   against a whitespace-flattened copy -- the first version failed on a
   line break in the middle of its own needle. */
$pgFlat = preg_replace('~\s+~', ' ', $pg);
ok($pg !== '', 'the page could not be read');
ok(strpos($pg, 'admin_require()') !== false, 'the page is not behind the admin check');
/*
 * INCLUDING verify.php MUST NOT FIRE A PASS. It only runs one when it is
 * the requested script ($verify_entry), which an include is not -- but
 * the page has to pull it in for verifyNFTs(), so the property is worth
 * pinning: if that guard ever loosens, every load of this page would
 * start a platform-wide re-verification.
 */
$vf = harness_strip_comments((string) @file_get_contents(__DIR__ . '/verify.php'));
ok(strpos($vf, '$verify_entry = is_string($verify_self) && is_string($verify_asked)') !== false,
   'verify.php no longer gates its pass on being the requested script, and this page includes '
 . 'it -- every admin visit would start a full re-verification');
ok(strpos($pg, 'skl_verify_window_active()') !== false,
   'the page does not say whether a pass is running, so somebody mid-pass reads as stranded '
 . 'and gets a manual run fighting the nightly one');
/*
 * THE LIST IS STILL THERE, it is just no longer in the way.
 *
 * REPORTED: "the admin menu loads on verify player, the content just
 * doesn't load on mobile." The list was the slow half of the page and
 * the least urgent thing on it, and it ran AFTER the header was flushed
 * -- so a stall always looked like a page that half-arrives. It is
 * fetched now, and the page must not block on it.
 */
ok(strpos($pg, 'ajax/admin-stranded.php') !== false,
   'there is no list of who looks stranded');
ok(strpos($pg, 'va_stranded(') === false,
   'the page still builds the stranded list before it renders, so it blocks on a survey of '
 . 'every account that has ever connected a wallet');
$stray = (string) file_get_contents(__DIR__ . '/ajax/admin-stranded.php');
ok(strpos($stray, 'admin_require()') !== false,
   'the stranded endpoint is not behind the admin gate, so anybody can enumerate players');
ok(strpos($stray, 'va_stranded($conn, $as_chain, 50)') !== false,
   'the endpoint does not return the stranded list');
ok(strpos($pg, 'The list could not be loaded') !== false,
   'a list that fails to load renders as nothing, which reads as "nobody is stranded" -- '
 . 'the most misleading thing this page could say');
/* AND THE QUERY ITSELF STOPPED AGGREGATING THE WHOLE TABLE. */
ok(strpos($valib, 'WHERE NOT EXISTS (') !== false,
   'the stranded query still LEFT JOINs the whole of nfts and groups every user before the '
 . 'LIMIT can take fifty of them, so the limit buys nothing');
ok(strpos($valib, 'HAVING COUNT(n.id) = 0') === false,
   'the old aggregate-then-discard shape is still there');
ok(stripos($pgFlat, 'place to look rather than a list of faults') !== false,
   'the stranded list is presented as a fault list, and somebody who sold up looks identical');
ok(stripos($pgFlat, 'no "re-verify everybody" button') !== false,
   'the page does not say why there is no run-everything button, which is the first thing '
 . 'somebody will look for and the one thing that must not be a web request');
ok(strpos($pg, 'ob_start()') !== false && strpos($pg, 'ob_end_clean()') !== false,
   'verifyNFTs() echoes its progress and nothing is catching it, so the run prints down the '
 . 'middle of the page');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
