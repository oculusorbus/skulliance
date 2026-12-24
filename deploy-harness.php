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
ok(strpos($page, "array('pull', '--ff-only', '--no-rebase', 'origin', \$pre['branch'])") !== false,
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
ok(strpos($page, "'--ff-only'") !== false,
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
ok(strpos($page, "dep_plan(\$pre, \$blocking)") !== false,
   'the page no longer asks dep_plan() what to do, so the decision is back in a template '
 . 'where nothing can drive it');
/*
 * AND IT HAS TO ACT ON THE ANSWER. Asking dep_plan() and then branching on
 * something else is the same bug one level up -- mutation replaced the
 * blocked branch with `false` and every other check here still passed.
 */
foreach (array('no-tree', 'blocked') as $verdict)
	ok(strpos($page, "\$plan === '" . $verdict . "'") !== false,
	   'the page does not branch on the "' . $verdict . '" verdict, so dep_plan() is asked '
	 . 'and its answer thrown away');
$pullAt = strpos($page, "array('pull', '--ff-only'");
ok($pullAt !== false
   && $pullAt > strpos($page, "\$plan === 'no-tree'")
   && $pullAt > strpos($page, "\$plan === 'blocked'"),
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

echo "\nthe tab is registered\n";
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['deploy']) && $tabs['deploy'][0] === 'admin-deploy.php',
   'the Deploy tab is not in the admin nav, so the page exists and nothing links to it');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
