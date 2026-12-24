<?php
/**
 * deploy-hook.php -- GitHub pushes here, and the server pulls itself.
 *
 * REQUESTED: "can you deploy without clicking the button? Set up some code
 * mechanism that can't be exploited by a third party."
 *
 * WHO HOLDS WHAT IS THE WHOLE DESIGN. The obvious shape -- an endpoint
 * with a token I call from my machine -- puts a permanent deploy
 * credential somewhere a person or an agent can read, and anybody who
 * ever sees it can deploy this site forever. A webhook inverts that: the
 * secret is known only to GitHub and this server, it never travels (what
 * travels is an HMAC of the body), and the trigger is `git push`, which
 * is already authenticated by GitHub and is a thing that happens anyway.
 *
 * WHAT A THIRD PARTY CAN DO HERE: nothing. Without the secret they cannot
 * produce a signature that verifies, and every branch below refuses
 * before git is touched. With the secret -- which would mean they already
 * had the server or the repository -- they could replay a genuine push
 * payload, which runs a fast-forward to a commit that is already the
 * head: a no-op.
 *
 * NO INPUT REACHES A COMMAND. The payload is read for exactly one thing,
 * the branch name, and that is COMPARED against the branch the server is
 * on. It is never passed to git. The pull itself is the same
 * dep_deploy() the admin button runs.
 *
 * ROOT LEVEL, NOT ajax/, because the URL is pasted into GitHub's settings
 * by hand and a short one is easier to get right:
 *   https://www.skulliance.io/staking/deploy-hook.php
 *
 * DELIBERATELY NO db.php AND NO skulliance.php. This is not a visitor, it
 * has no session, and it must answer in milliseconds whatever state the
 * site is in -- an unauthenticated POST should not open a database
 * connection or run the login machinery.
 */
require_once __DIR__ . '/lib/deploy-lib.php';

header('Content-Type: text/plain; charset=utf-8');

/* POST only. There is nothing to GET here, and a URL that deploys on a
   visit deploys when it is crawled, prefetched or pasted into a chat. */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
	http_response_code(405);
	echo "POST only.\n";
	exit;
}

/*
 * THE RAW BODY, AND THE SIGNATURE IS OVER EXACTLY THIS. Verifying a
 * re-encoded version of the payload means verifying something other than
 * what arrived, and the gap between the two is where a forgery lives.
 */
$raw   = (string) @file_get_contents('php://input');
$sig   = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$event = (string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '');

$root   = dep_root();
$status = dep_status($root);
$plan   = dep_hook_plan($event, $raw, $sig, dep_hook_secret(),
                        isset($status['branch']) ? $status['branch'] : '');

/*
 * EVERY REFUSAL SAYS AS LITTLE AS POSSIBLE. A caller who cannot sign has
 * no business learning which branch this is on, whether a secret is set,
 * or what git would have said.
 */
if ($plan === 'no-secret') {
	dep_log('refused: no webhook secret configured');
	http_response_code(503);
	echo "Not configured.\n";
	exit;
}
if ($plan === 'bad-sig') {
	/* Not logged with any detail: an attacker must not be able to fill the
	   log, and there is nothing here worth recording beyond the count. */
	dep_log('refused: signature did not verify');
	http_response_code(401);
	echo "No.\n";
	exit;
}
if ($plan === 'ping') {
	dep_log('ping accepted (GitHub test delivery)');
	echo "pong\n";
	exit;
}
if ($plan === 'ignore-event' || $plan === 'ignore-branch') {
	/* A signed delivery this site does not act on -- a tag, a different
	   branch, a pull-request event. Accepted so GitHub does not mark the
	   hook as failing, and recorded so the admin page can show it. */
	dep_log('ignored: ' . ($plan === 'ignore-branch' ? 'push to another branch' : $event . ' event'));
	http_response_code(202);
	echo "Ignored.\n";
	exit;
}

/*
 * THE RESPONSE IS NOT THE PLACE FOR git's OUTPUT. GitHub shows it in the
 * delivery log, which is readable by anybody with repository access; the
 * detail goes to the server-side log the admin page reads instead.
 */
$r = dep_deploy($root);
dep_log(($r['ok'] ? 'deployed: ' : 'FAILED: ') . $r['msg']
      . ($r['out'] !== '' ? ' | ' . str_replace("\n", ' ', $r['out']) : ''));
http_response_code($r['ok'] ? 200 : 500);
echo ($r['ok'] ? "Deployed.\n" : "Failed.\n");
