<?php
/**
 * wallet-prompt-harness.php -- the connect-wallet modal greets a new account
 * exactly once, and never bothers anybody who already has a wallet.
 *
 * WHY IT EXISTS. Start Here on the Launchpad already carried a "Connect a
 * wallet" row and it was not enough: a new member "complained a lot about
 * not being able to find how to stake their assets". A row in a checklist is
 * something you have to notice. The modal is the thing that says what
 * connecting actually does.
 *
 * THE THREE WAYS THIS GOES WRONG, all silent:
 *
 *   1. It shows to somebody who already connected a wallet. That is the
 *      nagging the feature exists to avoid, and it would hit every long
 *      standing member on the platform.
 *   2. It shows again after being dismissed. The flag is set when the modal
 *      is RENDERED rather than when it is closed, so ignoring it, closing
 *      it, or wandering off all count the same -- there is nothing for a
 *      dismissal to fail to record.
 *   3. It opens with no way out that reads as a way out. A modal that
 *      appears unasked offering only an X reads as a fault, so the banner
 *      carries a real button.
 *
 * The condition is LIFTED AND RUN against sessions this file builds, because
 * "once" is a question about what a second call returns and no substring
 * match can see that.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';
$lp  = (string) @file_get_contents(__DIR__ . '/launchpad.php');
$lps = harness_strip_comments($lp);
$hdr = harness_strip_comments((string) @file_get_contents(__DIR__ . '/header.php'));
$js  = harness_strip_comments((string) @file_get_contents(__DIR__ . '/wallet.js'));
ok($lps !== '' && $hdr !== '', 'launchpad.php or header.php could not be read');

echo "-- 1. the decision, run --\n";
/* The two real lines, lifted. */
/* The condition grew a term when the admin preview arrived: the preview
   shows the modal so the newcomer view can be evaluated whole, and must not
   spend the admin's own one-time flag doing it. Both lines are lifted. */
if (!preg_match('~(\$lp_wallet_prompt = [\s\S]{0,200}?\$_SESSION\[\x27lp_wallet_seen\x27\] = 1;)~', $lps, $m)) {
	ok(false, 'the prompt decision could not be extracted, so nothing below ran against '
	 . 'the code the Launchpad uses');
} else {
	$src = $m[1];
	$decide = function ($wallets, array $session, $preview = false) use ($src) {
		$lp_wallets = $wallets; $_SESSION = $session; $lp_preview = $preview;
		$lp_wallet_prompt = null;
		eval($src);
		return array($lp_wallet_prompt, $_SESSION);
	};
	list($show, $sess) = $decide(0, array());
	ok($show === true, 'a brand new account with no wallet is not shown the modal, which is '
	 . 'the whole feature');
	ok(!empty($sess['lp_wallet_seen']),
	   'the session was not marked, so it opens again on the very next page load');

	list($again, ) = $decide(0, $sess);
	ok($again === false,
	   'IT SHOWS A SECOND TIME. The flag is set when the modal is rendered precisely so '
	 . 'that closing it, ignoring it, or navigating away all count -- if this fails the '
	 . 'feature is a nag');

	list($hasWallet, $s2) = $decide(1, array());
	ok($hasWallet === false,
	   'SOMEBODY WITH A WALLET ALREADY CONNECTED IS SHOWN THE CONNECT MODAL. That is every '
	 . 'established member on the platform, greeted by a popup they do not need');
	ok(empty($s2['lp_wallet_seen']),
	   'a member with a wallet burned the one-time flag, so if they later removed their '
	 . 'wallet they would never be prompted');

	list($many, ) = $decide(4, array());
	ok($many === false, 'four connected wallets still triggers the prompt');

	/* The admin preview shows the modal -- that is the point of the preview --
	   and must leave the admin's own one-time flag untouched. */
	list($pv, $ps) = $decide(3, array(), true);
	ok($pv === true, 'the newcomer preview does not show the connect modal, so the thing '
	 . 'being evaluated is missing from it');
	ok(empty($ps['lp_wallet_seen']),
	   'THE PREVIEW SPENT THE ADMIN\'S OWN PROMPT. One look and the real first visit can '
	 . 'never be seen again');
}

echo "\n-- 2. it is wired to the page --\n";
ok(strpos($lps, 'if ($lp_wallet_prompt):') !== false,
   'the script block is not gated on the decision, so it fires for everybody');
ok(preg_match('~openWalletModal~', $lps),
   'the Launchpad never actually opens the modal');
/* REVEALED, not merely referenced. The first version of this checked that
   the id appeared in the file at all, which stayed true when the reveal was
   turned into a hide -- mutation caught it and the check now reads the
   assignment. */
ok(preg_match('~wallet-firstrun[\s\S]{0,200}?style\.display = \'\'~', $lps),
   'the first-run banner is never SHOWN, so the modal appears unasked with no explanation '
 . 'of why it is there and no button out of it');

$i_js = strpos($lps, 'skulliance.js'); $i_open = strpos($lps, 'openWalletModal');
ok($i_js !== false && $i_open !== false && $i_open > $i_js,
   'the open call comes BEFORE the scripts that define it -- a silent no-op, which looks '
 . 'exactly like "the modal does not work for some people"');
ok(preg_match('~readyState|DOMContentLoaded~', $lps),
   'nothing waits for the document, so the call can land before the modal markup exists');

echo "\n-- 3. there is a way out, and it clears itself --\n";
ok(preg_match('~id="wallet-firstrun"[^>]*style="display:none"~', $hdr),
   'the banner is not hidden by default, so every ordinary open of the wallet modal shows '
 . 'the new-member pitch');
ok(preg_match('~wallet-firstrun-later[^>]*onclick="closeWalletModal\(\)"~s', $hdr)
   || preg_match('~class="wallet-firstrun-later"\s+onclick="closeWalletModal\(\)"~s', $hdr),
   'the Not now button does not close the modal');
ok(preg_match('~\.wallet-firstrun-later\{[^}]*cursor:pointer~', $hdr),
   'the dismiss control is not styled as a button');
ok(strpos($js, "getElementById('wallet-firstrun')") !== false,
   'closing the modal leaves the banner showing, so pressing the wallet icon afterwards '
 . 'reopens the first-run pitch');
ok(preg_match('~step !== \x27chain\x27\) fr0\.style\.display = \x27none\x27~', $hdr),
   'the banner stays up after a chain is picked, sitting above the wallet tiles somebody '
 . 'is trying to click');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
