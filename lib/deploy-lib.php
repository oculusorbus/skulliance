<?php
/**
 * lib/deploy-lib.php -- running `git pull` on the live server from the admin.
 *
 * WHY THIS EXISTS: "Logging into the hosting cPanel is a multistep process
 * and then the git version control page expires all the time."
 *
 * WHAT IT IS NOT. There is no command here that a request can influence.
 * Every call below is a FIXED argument list -- `git`, then words written in
 * this file -- and nothing from $_GET, $_POST, a header or the database
 * ever reaches one. That is the whole security model, and it is why this is
 * a deploy button and not a shell.
 *
 * THE PULL IS --ff-only, ALWAYS. A fast-forward either applies cleanly or
 * refuses; it cannot merge, cannot conflict, and cannot leave the live
 * server on a commit that exists nowhere else. Nothing here resets,
 * checks out, cleans or forces -- if the working tree has been edited on
 * the server, this reports that and stops, because the alternative is a
 * button that silently throws away whatever was edited.
 *
 * WHETHER IT CAN RUN AT ALL IS A PROPERTY OF THE HOST. Shared hosting
 * routinely disables the process functions, and the web SAPI's
 * disable_functions is not the CLI's -- so this detects rather than
 * assumes, and the admin page says plainly when the answer is no.
 */

if (!defined('DEP_TIMEOUT')) define('DEP_TIMEOUT', 120);   // seconds, per command

/**
 * Is a function actually callable, or has the host disabled it?
 *
 * function_exists() is NOT enough: a disabled function still exists.
 */
function dep_enabled($fn, $off = null) {
	if (!function_exists($fn)) return false;
	/* THE LIST IS A PARAMETER so it can be driven. A function that exists
	   and is disabled is the only interesting case here, and it cannot be
	   produced at runtime -- disable_functions is PHP_INI_SYSTEM. Without
	   this the check could only ever see the two easy answers. */
	$off = (string) ($off === null ? @ini_get('disable_functions') : $off);
	if ($off === '') return true;
	foreach (explode(',', $off) as $d)
		if (strcasecmp(trim($d), $fn) === 0) return false;
	return true;
}

/**
 * Which way we can run a command, best first.
 *
 * proc_open leads because it takes an ARGUMENT ARRAY -- no shell, so no
 * quoting to get wrong -- and it is the only one that gives us the exit
 * code and stderr separately. '' means this host will not let PHP run
 * anything, which is an answer and not a failure.
 */
function dep_runner() {
	foreach (array('proc_open', 'exec', 'shell_exec') as $fn)
		if (dep_enabled($fn)) return $fn;
	return '';
}

/**
 * Where git is.
 *
 * The web user's PATH is not a login shell's, so a bare `git` can fail on
 * a host where it is perfectly well installed. The usual places are tried
 * first and the bare name last, which is what works when PATH is fine.
 */
function dep_git_bin() {
	foreach (array('/usr/bin/git', '/usr/local/bin/git', '/bin/git', '/opt/bin/git') as $p)
		if (@is_file($p) && @is_executable($p)) return $p;
	return 'git';
}

/**
 * The working tree this install is part of: the nearest directory at or
 * above the web root that has a .git in it.
 *
 * Walked rather than assumed, because a cPanel account can have the repo
 * at the account root with the docroot inside it, or the docroot IS the
 * repo. Returns '' when there is no checkout, which the page reports as
 * "this is not a git working tree" rather than running git somewhere
 * arbitrary.
 */
function dep_root($start = null) {
	$dir = $start !== null ? $start : dirname(__DIR__);
	for ($i = 0; $i < 6; $i++) {
		if (@is_dir($dir . '/.git') || @is_file($dir . '/.git')) return $dir;
		$up = dirname($dir);
		if ($up === $dir) break;
		$dir = $up;
	}
	return '';
}

/**
 * A URL can carry a token. Never print one.
 *
 * cPanel's own Git Version Control stores credentials in the remote URL
 * for a private repo, and git puts the remote URL in its error messages.
 * So everything this page shows goes through here first -- a deploy screen
 * that prints a personal access token into the browser is a worse problem
 * than the one it was built to solve.
 */
function dep_redact($text) {
	$text = (string) $text;
	/* https://user:token@host -> https://***@host, and the bare user form. */
	$text = preg_replace('~(https?://)[^/\s:@]+(?::[^/\s@]*)?@~i', '$1***@', $text);
	/* GitHub tokens are recognisable on their own, wherever they appear. */
	$text = preg_replace('~\b(gh[pousr]_[A-Za-z0-9]{16,})~', '***', $text);
	$text = preg_replace('~\bgithub_pat_[A-Za-z0-9_]{20,}~', '***', $text);
	return $text;
}

/**
 * Run git with a FIXED argument list. $args is written in this file; it is
 * never built from a request.
 *
 * @return array('ok' => bool, 'code' => int, 'out' => string)
 */
function dep_git($root, array $args) {
	$runner = dep_runner();
	$fail = function ($msg) { return array('ok' => false, 'code' => -1, 'out' => $msg); };
	if ($runner === '') return $fail('This host does not let PHP run commands.');
	if ($root === '' || !@is_dir($root)) return $fail('No git working tree found.');

	$bin = dep_git_bin();
	/*
	 * TERM and a few git knobs, so output is plain and nothing ever waits
	 * for input: a prompt on a web request is a hung request, and
	 * GIT_TERMINAL_PROMPT=0 is what turns "asking for a password" into an
	 * immediate error we can show.
	 */
	$env = array(
		'GIT_TERMINAL_PROMPT' => '0',
		'GIT_ASKPASS'         => 'echo',
		'HOME'                => $root,
		'LC_ALL'              => 'C',
		'PATH'                => '/usr/local/bin:/usr/bin:/bin',
	);

	if ($runner === 'proc_open') {
		/* AN ARRAY, NOT A STRING. No shell is involved, so there is no
		   quoting to get wrong and no way for an argument to become one. */
		$cmd = array_merge(array($bin), $args);
		$pipes = array();
		$p = @proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		                $pipes, $root, $env);
		if (!is_resource($p)) return $fail('Could not start git.');
		$out = (string) @stream_get_contents($pipes[1]);
		$err = (string) @stream_get_contents($pipes[2]);
		foreach ($pipes as $pipe) @fclose($pipe);
		$code = @proc_close($p);
		return array('ok' => $code === 0, 'code' => (int)$code,
		             'out' => dep_redact(trim($out . "\n" . $err)));
	}

	/* The shell fallback. Every argument is escaped, and they are still
	   only ever the words written at the call sites below. */
	$line = escapeshellcmd($bin);
	foreach ($args as $a) $line .= ' ' . escapeshellarg($a);
	$pre = '';
	foreach ($env as $k => $v) $pre .= $k . '=' . escapeshellarg($v) . ' ';
	$full = 'cd ' . escapeshellarg($root) . ' && ' . $pre . $line . ' 2>&1';
	$code = 0; $lines = array();
	if ($runner === 'exec') { @exec($full, $lines, $code); $out = implode("\n", $lines); }
	else { $out = (string) @shell_exec($full); $code = ($out === '') ? -1 : 0; }
	return array('ok' => $code === 0, 'code' => (int)$code, 'out' => dep_redact(trim($out)));
}

/**
 * What this checkout looks like right now. Read-only: nothing here changes
 * a thing, so the page can draw it on every load.
 */
function dep_status($root) {
	$out = array('root' => $root, 'runner' => dep_runner(), 'ok' => false,
	             'branch' => '', 'head' => '', 'subject' => '', 'when' => '',
	             'dirty' => array(), 'behind' => null, 'ahead' => null, 'error' => '');
	if ($out['runner'] === '') { $out['error'] = 'This host does not let PHP run commands.'; return $out; }
	if ($root === '')          { $out['error'] = 'No git working tree found above this page.'; return $out; }

	$b = dep_git($root, array('rev-parse', '--abbrev-ref', 'HEAD'));
	if (!$b['ok']) { $out['error'] = $b['out']; return $out; }
	$out['branch'] = trim($b['out']);
	$out['ok'] = true;

	$h = dep_git($root, array('log', '-1', '--format=%h%n%s%n%cr'));
	if ($h['ok']) {
		$parts = explode("\n", trim($h['out']));
		$out['head']    = isset($parts[0]) ? $parts[0] : '';
		$out['subject'] = isset($parts[1]) ? $parts[1] : '';
		$out['when']    = isset($parts[2]) ? $parts[2] : '';
	}
	/*
	 * PORCELAIN, so the shape is a contract rather than whatever the
	 * current git prints for humans. Untracked files are included: a
	 * stray file is not a reason to refuse a fast-forward, but it IS
	 * worth seeing on a deploy screen.
	 */
	$s = dep_git($root, array('status', '--porcelain'));
	if ($s['ok'] && trim($s['out']) !== '')
		$out['dirty'] = array_slice(array_filter(explode("\n", trim($s['out']))), 0, 40);
	return $out;
}

/**
 * What the button should do, given what the checkout looks like.
 *
 * SEPARATED FROM THE PAGE because this IS the safety behaviour -- whether
 * a dirty tree stops the pull is the decision, and a decision buried in a
 * template can only be reviewed, not driven. Mutation found exactly that:
 * disabling the refusal in the page changed nothing any check could see.
 *
 * @return string 'no-tree' | 'blocked' | 'pull'
 */
function dep_plan($status, $blocking) {
	if (empty($status['ok']))  return 'no-tree';
	if (!empty($blocking))     return 'blocked';
	return 'pull';
}

/**
 * Only MODIFIED tracked files block a pull. An untracked file cannot be
 * overwritten by a fast-forward unless the incoming commit adds that same
 * path, which git itself refuses -- so refusing on untracked files would
 * mean a stray log file wedges the deploy button for good.
 */
function dep_blocking($dirty) {
	$out = array();
	foreach ((array)$dirty as $line) {
		$line = (string)$line;
		if ($line === '' || substr($line, 0, 2) === '??') continue;
		$out[] = $line;
	}
	return $out;
}

/* ---------------------------------------------------------------------------
   DEPLOYING WITHOUT PRESSING THE BUTTON.
   ---------------------------------------------------------------------------

   REQUESTED: "can you deploy without clicking the button? Set up some code
   mechanism that can't be exploited by a third party."

   A GITHUB WEBHOOK, AND THE REASON IS WHO HOLDS WHAT. The obvious shape --
   an endpoint with a token that I call from my machine -- means the token
   exists somewhere a person or an agent can read it, and anybody who ever
   sees it can deploy this site forever. A webhook inverts that: the secret
   is known only to GitHub and this server, it NEVER TRAVELS (what travels
   is an HMAC of the body), and nothing outside those two can produce a
   signature that verifies. The trigger becomes `git push`, which is a
   thing I already do and which is already authenticated by GitHub.

   SO THE ANSWER TO "CAN YOU DEPLOY" IS YES, AND I STILL HOLD NO
   CREDENTIAL. Pushing is deploying.

   WHAT AN ATTACKER CAN DO WITH THIS ENDPOINT: nothing. Without the secret
   they cannot forge a signature, and every path below refuses before
   touching git. With the secret they could replay a real push payload --
   which runs `git pull --ff-only` again, on a repository they do not
   control, and a second fast-forward to the same commit is a no-op. There
   is no input anywhere that reaches a command line; the payload is read
   for ONE thing, the branch name, and that is COMPARED against what the
   server is on rather than passed to git.
*/

/** Where the shared secret lives. Gitignored, like every other credential. */
function dep_secret_file() { return dirname(__DIR__) . '/credentials/deploy_credentials.php'; }

/**
 * The webhook secret, or '' when it has not been set up.
 *
 * '' MUST MEAN REFUSE, never "allow because nothing is configured" -- an
 * unconfigured deploy endpoint that deploys is the whole vulnerability.
 */
function dep_hook_secret() {
	static $memo = null;
	if ($memo !== null) return $memo;
	$memo = '';
	$f = dep_secret_file();
	if (is_file($f)) {
		$deploy_hook_secret = '';
		include $f;
		$memo = trim((string) $deploy_hook_secret);
	}
	return $memo;
}

/**
 * Does this signature prove the body came from somebody holding the secret?
 *
 * OVER THE RAW BODY. Signing anything else -- a parsed array, a re-encoded
 * JSON -- means verifying something other than what arrived, and the gap
 * between the two is where a forgery lives.
 *
 * hash_equals, NOT ==. A normal comparison returns as soon as two bytes
 * differ, which leaks how much of a guess was right and makes the secret
 * recoverable one byte at a time.
 */
function dep_hook_verify($raw, $sig, $secret) {
	$secret = (string) $secret;
	if ($secret === '') return false;                 /* unconfigured refuses */
	$sig = (string) $sig;
	if (strpos($sig, 'sha256=') !== 0) return false;  /* sha1 is GitHub's old one; not accepted */
	$want = 'sha256=' . hash_hmac('sha256', (string) $raw, $secret);
	return hash_equals($want, $sig);
}

/** `refs/heads/main` -> `main`. Read to COMPARE, never to pass to git. */
function dep_ref_branch($ref) {
	$ref = (string) $ref;
	if (strpos($ref, 'refs/heads/') !== 0) return '';
	return substr($ref, strlen('refs/heads/'));
}

/**
 * Decide what a delivery means, without doing anything.
 *
 * Separated so every refusal can be driven. The order matters: the
 * signature is checked before the body is looked at, so an unsigned
 * payload never reaches a parser.
 *
 * @return string 'no-secret' | 'bad-sig' | 'ping' | 'ignore-event'
 *                | 'ignore-branch' | 'deploy'
 */
function dep_hook_plan($event, $raw, $sig, $secret, $branch_here) {
	if ((string) $secret === '')                return 'no-secret';
	if (!dep_hook_verify($raw, $sig, $secret))  return 'bad-sig';
	/* ping is GitHub's "Test delivery"; answering it is how he can confirm
	   the hook is wired without pushing anything. */
	if ($event === 'ping')                      return 'ping';
	if ($event !== 'push')                      return 'ignore-event';
	$body = json_decode((string) $raw, true);
	if (!is_array($body))                       return 'ignore-event';
	$branch = dep_ref_branch(isset($body['ref']) ? $body['ref'] : '');
	if ($branch === '' || $branch !== (string) $branch_here) return 'ignore-branch';
	return 'deploy';
}

/** Where the last delivery's outcome is recorded, for the admin page. */
function dep_log_file() { return sys_get_temp_dir() . '/sk-deploy-last.txt'; }

function dep_log($line) {
	@file_put_contents(dep_log_file(),
		gmdate('Y-m-d H:i:s') . " UTC  " . dep_redact($line) . "\n", LOCK_EX);
}
function dep_log_read() {
	$t = @file_get_contents(dep_log_file());
	return $t === false ? '' : trim((string) $t);
}

/**
 * Fetch and fast-forward. THE ONE ROUTINE, shared by the button and the
 * hook, so the two can never drift into deploying differently.
 *
 * ONE AT A TIME. Two pushes a second apart would otherwise run two pulls
 * over the same working tree; the second waits, finds itself already up to
 * date, and does nothing. Non-blocking, so a stuck one cannot pile up
 * requests behind it.
 *
 * @return array('ok' => bool, 'msg' => string, 'out' => string)
 */
function dep_deploy($root) {
	$lock = @fopen(sys_get_temp_dir() . '/sk-deploy.lock', 'c');
	if ($lock && !@flock($lock, LOCK_EX | LOCK_NB)) {
		@fclose($lock);
		return array('ok' => false, 'msg' => 'A deploy is already running.', 'out' => '');
	}
	$done = function ($ok, $msg, $out) use ($lock) {
		if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
		return array('ok' => $ok, 'msg' => $msg, 'out' => $out);
	};

	$pre  = dep_status($root);
	$plan = dep_plan($pre, dep_blocking($pre['dirty']));
	if ($plan === 'no-tree')
		return $done(false, $pre['error'] !== '' ? $pre['error'] : 'Could not read the checkout.', '');
	if ($plan === 'blocked')
		return $done(false, 'Tracked files have been edited on the server, so nothing was pulled.',
		             implode("\n", dep_blocking($pre['dirty'])));

	$f = dep_git($root, array('fetch', '--prune', 'origin'));
	if (!$f['ok']) return $done(false, 'Could not reach the remote.', $f['out']);

	$p = dep_git($root, array('pull', '--ff-only', '--no-rebase', 'origin', $pre['branch']));
	return $done($p['ok'],
		$p['ok'] ? 'Pulled.'
		         : 'The pull was refused. A fast-forward was not possible, which means the '
		         . 'server is on a commit that is not in the remote history.',
		$p['out']);
}

/**
 * Write the webhook secret, from the admin page.
 *
 * THE PAGE DOES THIS SO HE DOES NOT HAVE TO. Creating the file by hand
 * means cPanel's File Manager or SSH, which is precisely the trip this
 * whole feature exists to remove -- a setup step that sends you back to
 * the thing you were escaping is not a setup step anybody completes.
 *
 * ATOMIC: written to a temp name in the same directory and renamed, so a
 * request that reads this file while it is being replaced gets the old
 * one or the new one and never half of either.
 *
 * NO CLOSING TAG, deliberately, for the reason koios_credentials.php
 * records: a stray newline after one is output, and this file is read
 * mid-request.
 */
function dep_secret_write($secret) {
	$secret = trim((string) $secret);
	if (!preg_match('~^[A-Za-z0-9_\-]{32,128}$~', $secret))
		return 'That does not look like a secret this would have generated.';
	$f   = dep_secret_file();
	$dir = dirname($f);
	if (!@is_dir($dir)) return 'There is no credentials folder at ' . $dir . '.';
	if (!@is_writable($dir)) return 'The credentials folder is not writable by the web user.';
	$body = "<?php\n"
	      . "/* DHC deploy webhook secret. Written by admin-deploy.php.\n"
	      . "   The same string is set on the GitHub webhook; it is never sent anywhere --\n"
	      . "   what travels is an HMAC of the request body. Delete this file to turn\n"
	      . "   auto-deploy off: with no secret the endpoint refuses everything. */\n"
	      . "\$deploy_hook_secret = '" . $secret . "';\n";
	$tmp = $f . '.' . getmypid() . '.tmp';
	if (@file_put_contents($tmp, $body, LOCK_EX) === false) return 'Could not write the file.';
	@chmod($tmp, 0600);
	if (!@rename($tmp, $f)) { @unlink($tmp); return 'Could not replace the existing file.'; }
	return '';
}

/** A secret worth having: 32 random bytes, hex, no characters to escape. */
function dep_secret_make() { return bin2hex(random_bytes(32)); }
