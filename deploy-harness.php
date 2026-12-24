<?php
/**
 * deploy-harness.php -- CLI only. Runs real git against a throwaway repo.
 *
 * REQUESTED: a git pull from inside the admin, because the cPanel login is
 * several steps and its Git Version Control page keeps expiring.
 *
 * THIS IS THE ONE PAGE ON THE PLATFORM THAT RUNS A COMMAND, so what it
 * must never do matters more than what it does:
 *
 *   NOTHING FROM A REQUEST MAY REACH THE COMMAND LINE. Every argument is a
 *   word written in lib/deploy-lib.php. The moment one comes from $_POST
 *   this stops being a deploy button and becomes a shell, so that is
 *   checked as a property of the source and not left to review.
 *
 *   IT MUST NOT BE ABLE TO DESTROY WORK. --ff-only either applies or
 *   refuses; reset, checkout, clean and --force are the four words that
 *   would turn a refusal into data loss, and none of them may appear.
 *
 *   IT MUST NOT PRINT A TOKEN. cPanel stores credentials in the remote URL
 *   for a private repo and git echoes that URL in its errors, so a deploy
 *   screen is exactly where a personal access token leaks.
 *
 * The git parts are DRIVEN against a real repository built in a temp
 * directory -- a fast-forward, a diverged history that must be refused,
 * and a dirty tree -- because "did it refuse" is a property of what git
 * did, and the whole point of this page is that it is safe when things
 * are not normal.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/deploy-lib.php';

echo "a token never reaches the screen\n";
/*
 * Everything this page prints goes through dep_redact(). These are the
 * real shapes: a credential in the remote URL (what cPanel writes), and a
 * bare GitHub token, which can appear in a config dump or an error.
 */
ok(strpos(dep_redact('fatal: could not read from https://oculusorbus:ghp_AbCdEfGhIjKlMnOpQrSt@github.com/x.git'),
          'ghp_') === false,
   'a token embedded in the remote URL is printed to the browser. cPanel puts one there for '
 . 'a private repo and git quotes the URL in its errors, so this is the likeliest way a '
 . 'deploy screen leaks a credential');
ok(strpos(dep_redact('https://user:pass@github.com/x.git'), 'pass') === false,
   'a password in a remote URL survives redaction');
ok(strpos(dep_redact('remote: ghp_0123456789abcdefghij is not valid'), 'ghp_0') === false,
   'a bare GitHub token is printed');
ok(strpos(dep_redact('github_pat_11ABCDEFG0abcdefghijklmnop'), 'github_pat_11A') === false,
   'a fine-grained GitHub token is printed');
/* AND IT MUST NOT EAT ORDINARY OUTPUT. A redactor that swallows the
   message is a page that cannot say what went wrong. */
ok(dep_redact('Already up to date.') === 'Already up to date.',
   'ordinary git output is being mangled by the redactor');
ok(strpos(dep_redact('From https://github.com/oculusorbus/skulliance'), 'oculusorbus/skulliance') !== false,
   'a remote URL with no credentials in it was redacted anyway, so the page cannot say '
 . 'which repository it is talking to');

echo "\nnothing from a request can reach the command line\n";
$lib  = harness_strip_comments((string)@file_get_contents(__DIR__ . '/lib/deploy-lib.php'));
$page = harness_strip_comments((string)@file_get_contents(__DIR__ . '/admin-deploy.php'));
ok($lib !== '' && $page !== '', 'the deploy files could not be read');
/*
 * The argument lists are literal arrays of literal words. Anything from
 * the request in one of them is the whole security model gone.
 */
ok(preg_match('~dep_git\([^)]*\$_(GET|POST|REQUEST|COOKIE|SERVER)~', $page . $lib) === 0,
   'a value from the request is being passed to git. There is no field on this page for a '
 . 'reason: the moment one argument comes from outside, this is a shell');
ok(preg_match('~\$_(GET|POST|REQUEST|COOKIE)\[[^\]]*\][^;]*(escapeshell|proc_open|exec|shell_exec)~', $page . $lib) === 0,
   'request input reaches a process function');
/* The branch is the one git itself reported, not one that was asked for. */
/* THE PULL MOVED INTO dep_deploy(), shared by the button and the hook, so
   these properties are asserted where they now live. */
ok(strpos($lib, "array('pull', '--ff-only', '--no-rebase', 'origin', \$pre['branch'])") !== false,
   'the pull no longer takes its branch from what the checkout says it is on');
ok(preg_match("~\\\$_POST\\['branch'\\]|\\\$_GET\\['branch'\\]|name=[\"']branch~", $page) === 0,
   'the page offers a branch field, which is a ref the caller chooses and git will act on');

echo "\nand it cannot destroy anything\n";
/*
 * THE FOUR WORDS. Each of these turns "the pull was refused" into "the
 * server's state was overwritten", which is the difference between a
 * button that is safe to press twice and one that is not.
 */
foreach (array('reset', 'checkout', 'clean', 'stash') as $verb)
	ok(preg_match("~'" . $verb . "'~", $lib . $page) === 0,
	   "the deploy path can run `git $verb`, which can discard work on the server rather "
	 . 'than refusing and saying so');
ok(preg_match('~--hard|--force|-f\b~', $lib) === 0,
   'a forcing flag reached the deploy library');
ok(strpos($lib, "'--ff-only'") !== false,
   'the pull is not fast-forward only, so it can merge -- which can conflict, and leaves '
 . 'the live site on a commit that exists nowhere else');
ok(strpos($page, "\$_SERVER['REQUEST_METHOD'] === 'POST'") !== false,
   'the deploy runs on a GET, so a prefetch, a restored bookmark or a crawler deploys the '
 . 'site');
ok(strpos($page, 'admin_require();') !== false
   && strpos($page, 'admin_require();') < strpos($page, 'include \'header.php\''),
   'the admin gate is missing or runs after output has started');

echo "\nwhat this host allows is read, not assumed\n";
/*
 * function_exists() is NOT the question: a disabled function still exists.
 * And the web SAPI's disable_functions is not the CLI's, which is exactly
 * why the page reads it at runtime instead of this harness deciding.
 */
ok(dep_enabled('strlen', '') === true, 'a plainly available function reads as disabled');
ok(dep_enabled('this_function_does_not_exist_here', '') === false,
   'a function that does not exist reads as available');
/*
 * THE CASE THAT MATTERS AND CANNOT BE PRODUCED AT RUNTIME: a function that
 * EXISTS and is disabled. disable_functions is PHP_INI_SYSTEM, so the list
 * is a parameter and this drives it. Without this the checks could only
 * ever see the two easy answers -- mutation walked straight through
 * deleting the whole loop.
 */
ok(dep_enabled('strlen', 'foo, strlen ,bar') === false,
   'a function the host has DISABLED reads as available. function_exists() answers true for '
 . 'one, so the page would draw a button that always fails');
ok(dep_enabled('strlen', 'STRLEN') === false,
   'the disabled list is matched case-sensitively, and php.ini does not promise a case');
ok(dep_enabled('strlen', 'strlenx,xstrlen') === true,
   'a function whose name merely CONTAINS another disabled name reads as disabled');

echo "\nthe button refuses rather than overwriting\n";
/*
 * dep_plan() IS the safety behaviour, and it lives in the library for that
 * reason: disabling the refusal inside the page's if-chain changed nothing
 * any check could see, which mutation proved.
 */
ok(dep_plan(array('ok' => true), array()) === 'pull',
   'a clean checkout does not pull, so the button does nothing');
ok(dep_plan(array('ok' => true), array(' M db.php')) === 'blocked',
   'an edited tracked file does not stop the pull. A change made on the server would be '
 . 'overwritten by a deploy, silently, which is the one thing this page must never do');
ok(dep_plan(array('ok' => false), array()) === 'no-tree',
   'git could not read the checkout and the page tried to pull anyway');
ok(dep_plan(array('ok' => false), array(' M db.php')) === 'no-tree',
   'an unreadable checkout is reported as a dirty one');
ok(strpos($lib, 'dep_plan($pre, dep_blocking($pre[\'dirty\']))') !== false,
   'dep_deploy() no longer asks dep_plan() what to do, so the decision is back inline where '
 . 'nothing can drive it');
/*
 * AND IT HAS TO ACT ON THE ANSWER. Asking dep_plan() and then branching on
 * something else is the same bug one level up -- mutation replaced the
 * blocked branch with `false` and every other check here still passed.
 */
foreach (array('no-tree', 'blocked') as $verdict)
	ok(strpos($lib, "\$plan === '" . $verdict . "'") !== false,
	   'dep_deploy() does not branch on the "' . $verdict . '" verdict, so dep_plan() is '
	 . 'asked and its answer thrown away');
$pullAt = strpos($lib, "array('pull', '--ff-only'");
ok($pullAt !== false
   && $pullAt > strpos($lib, "\$plan === 'no-tree'")
   && $pullAt > strpos($lib, "\$plan === 'blocked'"),
   'the pull is reached before both refusals have been considered');
ok(in_array(dep_runner(), array('proc_open', 'exec', 'shell_exec', ''), true),
   'dep_runner() answered something that is not one of the three ways to run a command');
ok(strpos($page, 'does not let PHP run commands') !== false,
   'the page has nothing to say when the host forbids this, so it would draw a button that '
 . 'silently does nothing');

echo "\nthe checkout is found by walking up, not by guessing\n";
$tmp = sys_get_temp_dir() . '/skl-dep-' . getmypid();
@mkdir($tmp . '/a/b/c', 0775, true);
ok(dep_root($tmp . '/a/b/c') === '', 'a tree with no .git anywhere answered with a path');
@mkdir($tmp . '/a/.git', 0775, true);
ok(dep_root($tmp . '/a/b/c') === $tmp . '/a',
   'the checkout above the page was not found, so a cPanel account with the repo at the '
 . 'account root and the docroot inside it cannot deploy');

echo "\nand the real thing: a fast-forward, a divergence and a dirty tree\n";
/*
 * DRIVEN AGAINST REAL GIT. Whether a pull is refused is a property of what
 * git did with the history it was given, and no source check can see it.
 * Skipped rather than failed where git is not installed -- that is a fact
 * about the machine running the harness, not about this code.
 */
if (dep_runner() === '' || !is_file('/usr/bin/git') && !is_file('/usr/local/bin/git')) {
	echo "  (skipped: no git, or this PHP cannot run commands)\n";
} else {
	$origin = $tmp . '/origin'; $work = $tmp . '/work';
	@mkdir($origin, 0775, true);
	$q = function ($dir, $args) { return dep_git($dir, $args); };
	dep_git($origin, array('init', '-q', '-b', 'main'));
	dep_git($origin, array('config', 'user.email', 'h@h'));
	dep_git($origin, array('config', 'user.name', 'Harness'));
	file_put_contents($origin . '/f.txt', "one\n");
	dep_git($origin, array('add', 'f.txt'));
	dep_git($origin, array('commit', '-qm', 'one'));
	$c = dep_git($tmp, array('clone', '-q', $origin, $work));
	ok($c['ok'] && is_dir($work . '/.git'), 'the throwaway clone could not be made');
	dep_git($work, array('config', 'user.email', 'h@h'));
	dep_git($work, array('config', 'user.name', 'Harness'));

	$st = dep_status($work);
	ok($st['ok'] && $st['branch'] === 'main',
	   'dep_status() read the branch as "' . $st['branch'] . '"');
	ok($st['head'] !== '' && $st['subject'] === 'one',
	   'dep_status() did not read the commit that is checked out');
	ok($st['dirty'] === array(), 'a clean checkout was reported as dirty');

	/* A FAST-FORWARD, which must apply. */
	file_put_contents($origin . '/f.txt', "two\n");
	dep_git($origin, array('commit', '-qam', 'two'));
	$p = dep_git($work, array('pull', '--ff-only', '--no-rebase', 'origin', 'main'));
	ok($p['ok'] && trim(@file_get_contents($work . '/f.txt')) === 'two',
	   'a clean fast-forward did not apply, so the button would not deploy anything');

	/* A DIVERGENCE, which must be REFUSED rather than merged. */
	file_put_contents($work . '/f.txt', "local\n");
	dep_git($work, array('commit', '-qam', 'local only'));
	file_put_contents($origin . '/f.txt', "three\n");
	dep_git($origin, array('commit', '-qam', 'three'));
	$d = dep_git($work, array('pull', '--ff-only', '--no-rebase', 'origin', 'main'));
	ok(!$d['ok'],
	   'a diverged history was pulled anyway. --ff-only is what makes this button safe to '
	 . 'press: it must refuse rather than merge, conflict, or leave the live site on a '
	 . 'commit that is nowhere else');
	ok(trim(@file_get_contents($work . '/f.txt')) === 'local',
	   'the refused pull still changed the working tree');

	/* A DIRTY TREE, which the page must hold on. */
	file_put_contents($work . '/f.txt', "edited on the server\n");
	$ds = dep_status($work);
	ok($ds['dirty'] !== array(), 'an edited tracked file was not reported');
	ok(dep_blocking($ds['dirty']) !== array(),
	   'an edited TRACKED file does not block the pull, so a change made on the server can '
	 . 'be silently overwritten');
	/* An untracked file is not a reason to wedge the deploy button. */
	dep_git($work, array('checkout', '--', 'f.txt'));
	file_put_contents($work . '/stray.log', "x\n");
	$us = dep_status($work);
	ok($us['dirty'] !== array(), 'an untracked file was not reported at all');
	ok(dep_blocking($us['dirty']) === array(),
	   'a stray untracked file blocks the pull, which wedges the deploy button for good over '
	 . 'something a fast-forward cannot touch');
}

/* Clean up the tree. */
if (dep_runner() !== '') dep_git($tmp, array('--version'));   /* no-op, keeps the path warm */
$rm = function ($d) use (&$rm) {
	foreach ((array)@scandir($d) as $f) {
		if ($f === '.' || $f === '..') continue;
		$p = $d . '/' . $f;
		is_dir($p) && !is_link($p) ? $rm($p) : @unlink($p);
	}
	@rmdir($d);
};
$rm($tmp);
ok(!is_dir($tmp), 'the throwaway repository was left behind in the temp directory');

echo "\nthe signature is the whole security boundary\n";
/*
 * REQUESTED: "set up some code mechanism that can't be exploited by a
 * third party." This is that mechanism, so every way of getting it wrong
 * is driven rather than read.
 *
 * A WEBHOOK RATHER THAN A TOKEN I HOLD. An endpoint with a bearer token
 * puts a permanent deploy credential somewhere a person or an agent can
 * read it, and anybody who ever sees it can deploy this site forever. The
 * secret here is known only to GitHub and the server, and what travels is
 * an HMAC of the body -- so the trigger becomes `git push`, which is
 * already authenticated and happens anyway.
 */
$secret = 'a-test-secret-not-the-real-one';
$body   = '{"ref":"refs/heads/main"}';
$good   = 'sha256=' . hash_hmac('sha256', $body, $secret);

ok(dep_hook_verify($body, $good, $secret) === true,
   'a correctly signed body is rejected, so the hook can never fire');
ok(dep_hook_verify($body, $good, 'the-wrong-secret') === false,
   'a body signed with a DIFFERENT secret verifies, which means the secret is not actually '
 . 'being used');
ok(dep_hook_verify($body . ' ', $good, $secret) === false,
   'the body can be changed without invalidating the signature');
ok(dep_hook_verify($body, '', $secret) === false, 'an unsigned delivery is accepted');
ok(dep_hook_verify($body, 'garbage', $secret) === false, 'a malformed signature is accepted');
/*
 * UNCONFIGURED MUST MEAN REFUSE. "No secret set, so allow it" is the whole
 * vulnerability -- the endpoint is live from the moment the file is
 * deployed, and the secret arrives later.
 */
ok(dep_hook_verify($body, $good, '') === false,
   'with NO secret configured the endpoint accepts a delivery. That is the vulnerability: '
 . 'the endpoint is live the moment the file lands and the secret is set afterwards');
ok(dep_hook_verify($body, 'sha256=' . hash_hmac('sha256', $body, ''), '') === false,
   'an empty secret can be signed against, so anybody who knows it is unconfigured can '
 . 'deploy');
/*
 * SHA-1 IS NOT ACCEPTED. GitHub still sends X-Hub-Signature (sha1)
 * alongside the sha256 one; taking either means the weaker is the real
 * bar.
 */
ok(dep_hook_verify($body, 'sha1=' . hash_hmac('sha1', $body, $secret), $secret) === false,
   'a sha1 signature is accepted. GitHub sends one for compatibility, and accepting it '
 . 'makes the weaker hash the actual security of this endpoint');
/* hash_equals, not ==: a byte-at-a-time comparison leaks how much of a
   guess was right and makes the secret recoverable. */
ok(strpos($lib, 'hash_equals(') !== false,
   'the signature is compared with == or strcmp, which returns as soon as two bytes differ '
 . '-- that leaks how much of a guess was correct, one byte at a time');

echo "\nand what a signed delivery is allowed to mean\n";
$plan = function ($event, $b, $sig, $sec = null, $here = 'main') use ($secret) {
	return dep_hook_plan($event, $b, $sig, $sec === null ? $secret : $sec, $here);
};
ok($plan('push', $body, $good) === 'deploy', 'a signed push to this branch does not deploy');
ok($plan('push', $body, $good, '') === 'no-secret', 'no secret did not refuse');
ok($plan('push', $body, 'sha256=00') === 'bad-sig', 'a bad signature did not refuse');
/*
 * THE SIGNATURE IS CHECKED BEFORE THE BODY IS PARSED. An unsigned payload
 * must never reach a JSON decoder.
 */
ok($plan('push', '{"ref":', 'sha256=00') === 'bad-sig',
   'an unsigned, malformed body was parsed before its signature was checked');
/* Only push, and only this branch. */
ok($plan('ping', $body, 'sha256=' . hash_hmac('sha256', $body, $secret)) === 'ping',
   'GitHub\'s test delivery is not answered, so there is no way to confirm the hook is '
 . 'wired without pushing something');
$prb = '{"action":"opened"}';
ok($plan('pull_request', $prb, 'sha256=' . hash_hmac('sha256', $prb, $secret)) === 'ignore-event',
   'an event other than a push deploys the site');
$other = '{"ref":"refs/heads/experiment"}';
ok($plan('push', $other, 'sha256=' . hash_hmac('sha256', $other, $secret)) === 'ignore-branch',
   'a push to ANY branch deploys the live site, so a throwaway branch goes straight to '
 . 'production');
$tag = '{"ref":"refs/tags/v1"}';
ok($plan('push', $tag, 'sha256=' . hash_hmac('sha256', $tag, $secret)) === 'ignore-branch',
   'a tag push is treated as a branch push');
/* The branch is read to COMPARE, never to pass to git. */
ok(dep_ref_branch('refs/heads/main') === 'main', 'the branch name is not read from the ref');
ok(dep_ref_branch('refs/tags/v1') === '', 'a tag ref is read as a branch');
ok(dep_ref_branch('main') === '', 'a bare name is accepted as a ref');
ok(preg_match('~dep_git\([^)]*\$(body|payload|ref|branch_here)~', $lib) === 0,
   'something from the webhook payload is being passed to git');

echo "\nthe endpoint itself gives nothing away\n";
$hook = harness_strip_comments((string)@file_get_contents(__DIR__ . '/deploy-hook.php'));
ok($hook !== '', 'deploy-hook.php could not be read');
ok(strpos($hook, "REQUEST_METHOD'] ?? '') !== 'POST'") !== false,
   'the hook acts on a GET, so the URL deploys the site when it is crawled, prefetched or '
 . 'pasted into a chat');
ok(strpos($hook, "file_get_contents('php://input')") !== false,
   'the hook does not read the RAW body, so it is verifying something other than what '
 . 'arrived');
ok(strpos($hook, 'HTTP_X_HUB_SIGNATURE_256') !== false, 'the hook reads no signature header');
/*
 * NO DATABASE, NO SESSION. This is an unauthenticated POST: it must not
 * open a connection or run the login machinery before it has decided the
 * caller is genuine.
 */
ok(strpos($hook, "include 'db.php'") === false && strpos($hook, "include '../db.php'") === false,
   'the hook opens a database connection before verifying the signature, so an '
 . 'unauthenticated POST can make the site do work');
ok(strpos($hook, "skulliance.php") === false,
   'the hook runs the login machinery for a request that has no session');
/* git's output must not come back in the response: GitHub's delivery log
   is readable by anybody with repository access. */
ok(strpos($hook, "echo \$r['out']") === false && strpos($hook, 'echo $r["out"]') === false,
   'git output is echoed back to the caller, which puts it in GitHub\'s delivery log');
ok(strpos($hook, 'dep_deploy(') !== false,
   'the hook pulls by itself rather than through the shared routine, so it can drift from '
 . 'what the button does');

echo "\nthe secret file is written for him, and only a real one\n";
/*
 * THE PAGE WRITES IT because making the file by hand means cPanel's File
 * Manager or SSH -- the exact trip this feature exists to remove.
 */
ok(dep_secret_write('short') !== '', 'a too-short secret was accepted');
ok(dep_secret_write("ok-length-but-has-a-quote'-in-it-xxxxxxxxxxx") !== '',
   'a secret with a quote in it was accepted, and it is written into PHP source');
ok(dep_secret_write(str_repeat('a', 300)) !== '', 'an absurdly long secret was accepted');
$made = dep_secret_make();
ok(strlen($made) === 64 && preg_match('~^[0-9a-f]+$~', $made) === 1,
   'the generated secret is not 32 random bytes in hex');
ok($made !== dep_secret_make(), 'two generated secrets came out the same');
ok(strpos($lib, 'random_bytes(') !== false,
   'the secret is not from a cryptographic source');
ok(strpos($page, 'dep_secret_make()') !== false && strpos($page, 'dep_secret_write(') !== false,
   'the page cannot set the secret up, so this still needs a trip to the hosting panel');

echo "\nand one deploy at a time\n";
/* Two pushes a second apart would otherwise run two pulls over one
   working tree. */
ok(strpos($lib, 'LOCK_EX | LOCK_NB') !== false,
   'deploys are not serialised, so two pushes close together run two pulls over the same '
 . 'working tree at once');
ok(strpos($page, 'dep_deploy($dp_root)') !== false,
   'the button no longer runs the shared deploy routine, so the button and the hook can '
 . 'drift into pulling differently');

echo "\nthe tab is registered\n";
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['deploy']) && $tabs['deploy'][0] === 'admin-deploy.php',
   'the Deploy tab is not in the admin nav, so the page exists and nothing links to it');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
