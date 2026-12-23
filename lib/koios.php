<?php
/**
 * KOIOS REQUEST HEADERS, in one place, with an expired token left out.
 *
 * AN EXPIRED TOKEN IS WORSE THAN NO TOKEN. Koios answers an expired
 * subscription with HTTP 403 and a plain-text body, where an
 * unauthenticated request to the same endpoint answers 200. The caller then
 * does json_decode() on that sentence, gets null, fails is_array(), and
 * skips the whole block -- no error, no log, just no NFTs.
 *
 * That is exactly what dropship/dashboard.php did for about twenty-two
 * months: it carried a token that expired 2024-12-20, kept from before the
 * migration, while the rest of the platform had already moved to a current
 * one. It is why no Drop Ship reskin on the Koios path ever loaded a
 * soldier. Skulliance's own calls were never affected -- db.php, verify.php
 * and the rarity reports all used the good token.
 *
 * Measured, not assumed:
 *   with the expired bearer -> 403 "Subscription expired, Please renew..."
 *   with no bearer          -> 200
 *
 * SO THE TOKEN IS ONLY SENT WHILE IT IS VALID. Renewing it at
 * https://koios.rest/Profile.html and writing it into
 * credentials/koios_credentials.php as $koios_bearer_token turns the paid
 * tier back on with no other change; leaving it expired falls back to the
 * free tier, which works, rather than to nothing, which is what happened.
 *
 * ONE COPY, ON THE SERVER. Every Koios call on the platform goes through
 * koios_headers() below, and the token itself is read from the credentials
 * file -- so renewing it is one paste in one place that is not in the
 * repository. koios-token-harness.php fails if a second copy appears.
 */

/**
 * THE TOKEN LIVES ON THE SERVER, NOT IN THE REPO.
 *
 * It was pasted into seven files: here, db.php, verify.php twice, two
 * rarity reports and ajax/get-monstrocity-assets.php -- whose comment
 * asked whoever renewed it to "keep in sync with db.php / verify.php",
 * which is the problem written down. Renewing meant finding all seven,
 * and missing one is invisible: an expired bearer answers 403 with a
 * plain sentence, the caller json_decodes it to null, and that path
 * quietly returns nothing. dropship/dashboard.php sat on a stale copy
 * for twenty-two months exactly that way.
 *
 * It also meant a live credential sitting in the repository, in a file
 * anyone with a clone can read, with a new one needed every year.
 *
 * READ INSIDE A FUNCTION, never at file scope. The credentials files are
 * bare variables and db.php is included into every page, so a $token at
 * file scope would land in the including page's scope and overwrite
 * whatever lived under that name. lib/x-oauth.php reads its own the same
 * way, for the same reason.
 *
 * NO FILE MEANS NO TOKEN, WHICH MEANS THE FREE TIER -- never a fatal.
 * Every caller here already copes with an absent bearer, because that is
 * what the expiry check below does on its own.
 */
function koios_token() {
	static $token = null;
	if ($token !== null) return $token;
	$token = '';
	$path = __DIR__ . '/../credentials/koios_credentials.php';
	if (!is_file($path)) {
		error_log('koios: no credentials at ' . $path . ' -- falling back to the free tier');
		return $token;
	}
	include $path;
	if (empty($koios_bearer_token)) {
		error_log('koios: credentials file did not define $koios_bearer_token');
		return $token;
	}
	$token = (string)$koios_bearer_token;
	return $token;
}

/**
 * Seconds left on the token: positive while valid, <= 0 once expired, and
 * null when the expiry cannot be read at all (which is treated as expired,
 * because sending a token we cannot vouch for is the exact failure above).
 */
function koios_token_expires_in($token = null) {
	$t = $token === null ? koios_token() : $token;
	$parts = explode('.', $t);
	if (count($parts) < 2) return null;
	$pad = strlen($parts[1]) % 4;
	$b64 = strtr($parts[1], '-_', '+/') . ($pad ? str_repeat('=', 4 - $pad) : '');
	$claims = json_decode((string)base64_decode($b64), true);
	if (!is_array($claims) || !isset($claims['exp'])) return null;
	return (int)$claims['exp'] - time();
}

/**
 * Headers for a Koios call. Pass any extras the endpoint wants.
 *
 * Always asks for JSON; adds the bearer only while it is good for it.
 */
function koios_headers($extra = array()) {
	$h = array('Content-type: application/json', 'accept: application/json');
	foreach ((array)$extra as $x) $h[] = $x;
	$left = koios_token_expires_in();
	if ($left !== null && $left > 0) $h[] = 'authorization: Bearer ' . koios_token();
	return $h;
}

/**
 * Is this a stake address Koios will accept?
 *
 * ONE BAD ADDRESS POISONS THE WHOLE BATCH. account_utxos takes every
 * connected wallet in a single call, and Koios answers the entire request
 * with HTTP 500 -- "Failed to decode Bech32 string" -- if any one entry is
 * malformed. So a player with ten wallets and one bad row gets nothing from
 * any of them, and the 500 body is not JSON, so the caller's is_array()
 * check drops it silently. Measured: ten valid addresses 200, nine valid
 * plus one malformed 500, nine valid plus one empty string 500.
 *
 * Before the wallets were batched into one call this cost that wallet only;
 * batching is what made it cost all of them.
 *
 * Checks the shape, not the checksum: prefix, Bech32's own alphabet (no
 * 1, b, i or o) and a plausible length. That is enough to keep a malformed
 * row out of the request, which is the whole job -- a well-formed address
 * that simply holds nothing is answered normally by Koios.
 */
function koios_valid_stake_address($addr) {
	$a = trim((string)$addr);
	if ($a === '') return false;
	return (bool)preg_match('/^stake(_test)?1[qpzry9x8gf2tvdw0s3jn54khce6mua7l]{50,70}$/', $a);
}

/** Keep only the addresses Koios can read. Values, re-indexed for json_encode. */
function koios_filter_stake_addresses($addresses) {
	$ok = array();
	foreach ((array)$addresses as $a) if (koios_valid_stake_address($a)) $ok[] = trim((string)$a);
	return array_values(array_unique($ok));
}

/**
 * Apply the timeouts every Koios call needs. Returns the handle.
 *
 * NOT ONE OF THESE CALLS WAS BOUNDED. Four curl handles across Drop Ship,
 * none with CURLOPT_TIMEOUT, so a slow or rate-limited Koios held the page
 * render open until PHP's own max_execution_time -- the player sees the
 * dashboard hang. It went unnoticed for as long as it did because the
 * expired bearer made every call fail in milliseconds with a 403: fixing
 * the token is what turned a fast failure into a slow success, and the
 * missing timeout only started costing anything then.
 *
 * SHORT ON PURPOSE. Every caller already treats a non-array reply as
 * "nothing to sync" and carries on, which is exactly the right behaviour
 * for a timeout: the holdings refresh on the next load. A page that
 * renders without the sync beats a page that does not render.
 */
function koios_timeouts($ch, $seconds = 12) {
	curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
	curl_setopt($ch, CURLOPT_TIMEOUT, (int)$seconds);
	/* Belt and braces: a server that accepts the connection and then
	   dribbles bytes forever satisfies both of the above. */
	curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 64);
	curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, (int)$seconds);
	return $ch;
}

/* ------------------------------------------------------------------ *
 * THE EXPIRY ALARM
 *
 * MAKING THE FAILURE GRACEFUL REMOVED THE ONLY WARNING THERE WAS. An
 * expired bearer used to produce a 403 per attempt, four attempts per
 * wallet, every one of them DM'd to the owner -- ugly, but impossible to
 * miss, and it is how this renewal got noticed at all. koios_headers()
 * now leaves an expired token off and the calls simply answer 200 on the
 * free tier, so the next expiry would be silent: slower lookups, no
 * error, nothing to notice until somebody says their NFTs are gone.
 *
 * So the warning moves to before the event, on a ladder, and the ladder
 * is what keeps it from being nightly noise: one DM at 14 days, one at
 * 7, 3, 1, and one the day it goes. Five a year, each one actionable.
 * ------------------------------------------------------------------ */

/** The warning steps, widest first. */
function koios_expiry_steps() { return array(14, 7, 3, 1, 0); }

/**
 * Which step a given number of days falls into, or null for "nothing to
 * say yet". 20 days is null; 14 and 13 are both the 14 step; 0 and
 * anything negative are the 0 step, because a token that expired three
 * days ago still needs saying once.
 */
function koios_expiry_step($days) {
	if (!is_numeric($days)) return null;
	$d = (int) $days;
	/*
	 * THE STEP IS THE NARROWEST ONE ALREADY CROSSED, which is the
	 * smallest step value still at or above the days left. 13 days has
	 * crossed 14 and not 7, so it is the 14 step and says nothing new.
	 * The first version read it the other way round and filed 13 days
	 * under the 7 step, which would have sent the week's warning a week
	 * early and then skipped the real one.
	 */
	$found = null;
	foreach (koios_expiry_steps() as $s) if ($d <= $s) $found = $s;   /* descending */
	return $found;
}

/** Where the last warning is remembered. Beside the other cached state. */
function koios_warned_file() { return sys_get_temp_dir() . '/sk-koios-warned.txt'; }

/** The step last warned about, or null if none. */
function koios_warned_step() {
	$raw = @file_get_contents(koios_warned_file());
	if ($raw === false || trim($raw) === '') return null;
	return (int) trim($raw);
}

/** Days left on the token as a whole number, or null if there is none. */
function koios_days_left() {
	if (koios_token() === '') return null;
	$left = koios_token_expires_in();
	if ($left === null) return null;
	return (int) floor($left / 86400);
}

/**
 * Say so, once per step. Returns the message sent, or '' for nothing.
 *
 * $send is injected so the harness can run the whole decision without a
 * Discord call; callers pass sendDM.
 *
 * RENEWING CLEARS THE LADDER. A new token puts the days back above the
 * widest step, which is what resets the stamp -- so next December starts
 * from 14 again rather than from wherever it stopped.
 */
function koios_expiry_watch($send = null) {
	$days = koios_days_left();
	/* A FAST PATH, NOT THE GUARD. koios_expiry_step() rejects a non-number
	   on its own, so removing this line changes nothing -- mutation says
	   so. It is here to make "no token configured is not an alarm" legible
	   at the top of the function rather than two calls away. */
	if ($days === null) return '';            /* free tier, or unreadable: not this alarm */
	$step = koios_expiry_step($days);
	if ($step === null) {                     /* comfortably valid */
		/* Only touch the disk when there is something to clear: this runs
		   on an included file, so "nothing to say" has to cost nothing. */
		if (file_exists(koios_warned_file())) @unlink(koios_warned_file());
		return '';
	}
	$was = koios_warned_step();
	/* Steps descend, so only a NARROWER one is news. */
	if ($was !== null && $was <= $step) return '';
	@file_put_contents(koios_warned_file(), (string) $step, LOCK_EX);

	$msg = $days > 0
		? "Koios token expires in " . $days . " day" . ($days === 1 ? '' : 's') . ".\n"
		: "Koios token HAS EXPIRED.\n";
	$msg .= "Renew it at https://koios.rest/Profile.html and put it in "
	      . "credentials/koios_credentials.php as \$koios_bearer_token.\n"
	      . "Nothing breaks meanwhile: an expired token is not sent, so every lookup "
	      . "falls back to the free tier, which is slower and rate-limited.";
	if (is_callable($send)) $send($msg);
	return $msg;
}
